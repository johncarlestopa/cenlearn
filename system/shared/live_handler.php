<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
include '../includes/conn.php';
require_once __DIR__ . '/../includes/term_sync.php';
header('Content-Type: application/json');

if(empty($_SESSION['user'])){ echo json_encode(['success'=>false,'msg'=>'Not logged in']); exit; }
$user = $_SESSION['user'];
$uc   = $conn->real_escape_string($user['user_code']);
$role = strtoupper($user['user_group']);
$dept = $conn->real_escape_string($user['department'] ?? '');

// Release the session lock immediately so concurrent polling requests (get_peers, peer_heartbeat, etc.) 
// and end-session calls do not block each other!
session_write_close();

// Multi-role support for Teacher, Department Head (ADMIN / HEAD / DEPT_HEAD), and Superadmin
$_isTeacherRole = in_array($role, ['TEACHER', 'ADMIN', 'HEAD', 'DEPT_HEAD', 'SUPERADMIN']);
$_accent   = $_isTeacherRole ? '#10b981' : '#1792bb';
$_accentDk = $_isTeacherRole ? '#059669' : '#0f5f80';

// Permission helper to verify if user can manage the class
function canUserManageLiveClass($conn, $cid, $uc, $role, $dept) {
    $cid = intval($cid);
    if ($cid <= 0) return false;
    if ($role === 'SUPERADMIN') return true;
    if (in_array($role, ['ADMIN', 'HEAD', 'DEPT_HEAD'])) {
        $q = $conn->query("
            SELECT c.id 
            FROM classes c
            LEFT JOIN users u ON c.teacher_code = u.user_code
            WHERE c.id = $cid 
              AND (
                  UPPER(TRIM(c.teacher_code)) = UPPER(TRIM('$uc')) 
                  OR c.program_code = '$dept' 
                  OR u.department = '$dept'
                  OR EXISTS (SELECT 1 FROM class_members WHERE class_id=$cid AND UPPER(TRIM(user_code))=UPPER(TRIM('$uc')))
              )
            LIMIT 1
        ");
        return ($q && $q->num_rows > 0);
    }
    // Standard Teacher
    $q = $conn->query("SELECT id FROM classes WHERE id=$cid AND UPPER(TRIM(teacher_code))=UPPER(TRIM('$uc')) LIMIT 1");
    return ($q && $q->num_rows > 0);
}

// Permission helper to verify if user can manage a specific live session
function canUserManageLiveSession($conn, $sessionId, $uc, $role, $dept) {
    $sessionId = intval($sessionId);
    if ($sessionId <= 0) return false;
    $sq = $conn->query("SELECT class_id, teacher_code FROM live_sessions WHERE id=$sessionId LIMIT 1");
    if (!$sq || $sq->num_rows === 0) return false;
    $sRow = $sq->fetch_assoc();
    if ($role === 'SUPERADMIN') return true;
    if (strcasecmp($sRow['teacher_code'] ?? '', $uc) === 0) return true;
    return canUserManageLiveClass($conn, $sRow['class_id'], $uc, $role, $dept);
}

// Permission helper to verify if a teacher OR enrolled student can access a class's live room
function canUserAccessLiveClass($conn, $cid, $uc, $role, $dept) {
    $cid = intval($cid);
    if ($cid <= 0) return false;
    if (canUserManageLiveClass($conn, $cid, $uc, $role, $dept)) return true;
    $q = $conn->query("SELECT 1 FROM class_members WHERE class_id=$cid AND UPPER(TRIM(user_code))=UPPER(TRIM('$uc')) LIMIT 1");
    return ($q && $q->num_rows > 0);
}

// Fetch a live session row only if the current user is authorized for its class
function getAuthorizedLiveSession($conn, $sessionId, $uc, $role, $dept) {
    $sessionId = intval($sessionId);
    if ($sessionId <= 0) return null;
    $sq = $conn->query("SELECT id, class_id, teacher_code, room_id, title, status, term, scheduled_at, started_at, ended_at FROM live_sessions WHERE id=$sessionId LIMIT 1");
    if (!$sq || $sq->num_rows === 0) return null;
    $sRow = $sq->fetch_assoc();
    if (!canUserAccessLiveClass($conn, intval($sRow['class_id']), $uc, $role, $dept)) return null;
    return $sRow;
}

$action = $_POST['action'] ?? $_GET['action'] ?? '';

// ── Teacher / Dept Head: Schedule a session ────────────────────────────────
if($action === 'schedule' && $_isTeacherRole){
    $class_id    = intval($_POST['class_id'] ?? 0);
    $title       = $conn->real_escape_string(trim($_POST['title'] ?? ''));
    if(!$title)  $title = $conn->real_escape_string('Online Class: ' . date('M d, g:i A'));
    $scheduled   = trim($_POST['scheduled_at'] ?? '');
    $randSuffix  = function_exists('random_bytes') ? bin2hex(random_bytes(5)) : substr(md5(uniqid((string)$class_id, true)), 0, 10);
    $room_id     = $conn->real_escape_string('cenlearn_' . $class_id . '_' . $randSuffix);
    $savedTerm   = function_exists('cenlearn_get_class_term')
        ? cenlearn_get_class_term($conn, $class_id, (string)($user['user_code'] ?? ''))
        : trim($_POST['term'] ?? 'midterm');
    $term        = $conn->real_escape_string($savedTerm);
    if(!in_array($term, ['midterm', 'final'])) $term = 'midterm';
    $present_thresh = isset($_POST['present_threshold']) ? max(1, min(100, intval($_POST['present_threshold']))) : 70;
    $late_thresh    = isset($_POST['late_threshold']) ? max(0, min(99, intval($_POST['late_threshold']))) : 30;

    if(!canUserManageLiveClass($conn, $class_id, $uc, $role, $dept)){
        echo json_encode(['success'=>false,'msg'=>'Unauthorized']); exit;
    }

    // Use NULL if no date provided, otherwise escape it
    $scheduledSql = $scheduled ? "'".$conn->real_escape_string($scheduled)."'" : 'NULL';

    $ok = $conn->query("INSERT INTO live_sessions (class_id,teacher_code,room_id,title,scheduled_at,status,term,present_threshold,late_threshold)
                  VALUES ($class_id,'$uc','$room_id','$title',$scheduledSql,'scheduled','$term',$present_thresh,$late_thresh)");
    if(!$ok){
        echo json_encode(['success'=>false,'msg'=>'Could not save the online class.']);
        exit;
    }
    echo json_encode(['success'=>true,'id'=>$conn->insert_id]);
    exit;
}

// ── Teacher / Dept Head: Start session ────────────────────────────────────
if($action === 'start' && $_isTeacherRole){
    $session_id = intval($_POST['session_id'] ?? 0);
    if(!canUserManageLiveSession($conn, $session_id, $uc, $role, $dept)){
        echo json_encode(['success'=>false,'msg'=>'Session not found or unauthorized']); exit;
    }
    // Get the class_id, room_id, status and scheduled_at for this session
    $sr = $conn->query("SELECT class_id, room_id, status, scheduled_at FROM live_sessions WHERE id=$session_id LIMIT 1");
    $sRow = $sr ? $sr->fetch_assoc() : null;
    if(!$sRow){
        echo json_encode(['success'=>false,'msg'=>'Session not found']); exit;
    }
    // STRICT SCHEDULE ENFORCEMENT: Cannot start online class before scheduled time
    if(!empty($sRow['scheduled_at']) && ($sRow['status'] ?? '') !== 'live'){
        $schedTs = strtotime($sRow['scheduled_at']);
        if($schedTs > time()){
            echo json_encode([
                'success'=>false,
                'msg'=>'Cannot start online class before the scheduled time (' . date('M d, Y • g:i A', $schedTs) . ').'
            ]);
            exit;
        }
    }
    $class_id_for_session = intval($sRow['class_id']);
    $room_id = $sRow['room_id'];
    // End any other live session for this class (do not reset started_at if already live)
    $conn->query("UPDATE live_sessions SET status='ended', ended_at=NOW()
                  WHERE class_id=$class_id_for_session AND status='live' AND id != $session_id");
    $conn->query("UPDATE live_sessions SET status='live', started_at=COALESCE(started_at, NOW()), ended_at=NULL
                  WHERE id=$session_id");
    echo json_encode(['success'=>true, 'room_id'=>$room_id, 'session_id'=>$session_id]);
    exit;
}

require_once __DIR__ . '/live_attendance_bridge.php';

// ── Automatic End Call Helper if Inside Online Class is Truly Abandoned ───
// Throttled across concurrent polls (15s cooldown) and uses a 180s grace window
// so teacher browser refreshes and brief network drops never kill an active class.
function cenlearn_auto_end_empty_live_sessions($conn, $target_session_id = 0, $force = false) {
    $throttleFile = sys_get_temp_dir() . '/cenlearn_live_cleanup_ts.txt';
    if (!$force && file_exists($throttleFile)) {
        $lastRun = intval(@file_get_contents($throttleFile));
        if ($lastRun > 0 && (time() - $lastRun) < 15) {
            return;
        }
    }
    @file_put_contents($throttleFile, (string)time(), LOCK_EX);

    // 1. Purge disconnected peers inactive for more than 65 seconds
    $conn->query("DELETE FROM live_peers WHERE last_seen < DATE_SUB(NOW(), INTERVAL 65 SECOND)");

    // 2. Identify active live sessions with 0 active peers for at least 180s since start
    $cond = ($target_session_id > 0) ? "AND s.id = " . intval($target_session_id) : "";
    $sql = "SELECT s.id FROM live_sessions s 
            WHERE s.status = 'live' 
              AND s.started_at < DATE_SUB(NOW(), INTERVAL 180 SECOND)
              $cond
              AND NOT EXISTS (
                  SELECT 1 FROM live_peers p WHERE p.session_id = s.id
              )";
    $res = $conn->query($sql);
    if ($res && $res->num_rows > 0) {
        while ($row = $res->fetch_assoc()) {
            $sid = intval($row['id']);
            $conn->query("UPDATE live_sessions SET status='ended', ended_at=NOW() WHERE id=$sid");
            $conn->query("UPDATE live_admission SET status='denied' WHERE session_id=$sid AND status='waiting'");
            $conn->query("UPDATE live_attendance SET left_at=NOW() WHERE session_id=$sid AND left_at IS NULL");
            $conn->query("DELETE FROM live_peers WHERE session_id=$sid");
            if (function_exists('calculateSessionParticipation')) {
                calculateSessionParticipation($conn, $sid);
            }
        }
    }
}

// ── Teacher / Dept Head: End session ──────────────────────────────────────
if($action === 'end' && $_isTeacherRole){
    $session_id = intval($_POST['session_id'] ?? 0);
    if(!canUserManageLiveSession($conn, $session_id, $uc, $role, $dept)){
        echo json_encode(['success'=>false,'msg'=>'Unauthorized']); exit;
    }
    // 1. Mark session ended immediately
    $conn->query("UPDATE live_sessions SET status='ended', ended_at=NOW()
                  WHERE id=$session_id");
    // 2. Mark all waiting/admitted as denied, close attendance & clean up live peers
    $conn->query("UPDATE live_admission SET status='denied' WHERE session_id=$session_id AND status='waiting'");
    $conn->query("UPDATE live_attendance SET left_at=NOW() WHERE session_id=$session_id AND left_at IS NULL");
    $conn->query("DELETE FROM live_peers WHERE session_id=$session_id");

    // 3. Fast participation calculation (runs in <2ms with optimized batch query)
    calculateSessionParticipation($conn, $session_id);

    echo json_encode(['success'=>true]);
    exit;
}

// ── Teacher / Dept Head: Delete session (automatic delete on database) ────
if($action === 'delete_session' && $_isTeacherRole){
    $session_id = intval($_POST['session_id'] ?? 0);
    if(!canUserManageLiveSession($conn, $session_id, $uc, $role, $dept)){
        echo json_encode(['success'=>false,'msg'=>'Unauthorized or session not found']); exit;
    }

    // Linked rows on Teacher Attendance (online sessions mirrored in class_attendance_sessions)
    $casIds = [];
    $casQ = $conn->query("SELECT id FROM class_attendance_sessions WHERE live_session_id=$session_id");
    if($casQ){
        while($casRow = $casQ->fetch_assoc()){
            $casIds[] = intval($casRow['id']);
        }
    }

    // Clean up associated column in class_record if any
    $colSql = "SELECT id FROM class_record_columns WHERE session_id=$session_id";
    if(!empty($casIds)){
        $colSql .= " OR attendance_session_id IN (" . implode(',', $casIds) . ")";
    }
    $colQ = $conn->query($colSql);
    if($colQ && $colQ->num_rows > 0){
        while($cRow = $colQ->fetch_assoc()){
            $colId = intval($cRow['id']);
            $conn->query("DELETE FROM class_record_scores WHERE column_id=$colId");
            $conn->query("DELETE FROM class_record_columns WHERE id=$colId");
        }
    }

    if(!empty($casIds)){
        $conn->query("DELETE FROM class_attendance_records WHERE session_id IN (" . implode(',', $casIds) . ")");
    }
    $conn->query("DELETE FROM class_attendance_sessions WHERE live_session_id=$session_id");

    $conn->query("DELETE FROM live_peers WHERE session_id=$session_id");
    $conn->query("DELETE FROM live_admission WHERE session_id=$session_id");
    $conn->query("DELETE FROM live_attendance WHERE session_id=$session_id");
    $conn->query("DELETE FROM live_sessions WHERE id=$session_id");
    echo json_encode(['success'=>true]);
    exit;
}

// ── Student: Record attendance on join ───────────────────────────────────
if($action === 'record_attendance' && $role === 'STUDENT'){
    $session_id = intval($_POST['session_id'] ?? 0);

    // Verify session is scheduled or live and verify student enrollment in its class
    $sq = $conn->query("SELECT ls.id, ls.class_id, ls.title, ls.term, COALESCE(ls.started_at, ls.scheduled_at, NOW()) AS started_at, ls.status
                        FROM live_sessions ls
                        WHERE ls.id=$session_id AND ls.status IN ('live','scheduled')");
    if(!$sq || $sq->num_rows === 0){ echo json_encode(['success'=>false,'msg'=>'Session is not active']); exit; }
    $sess = $sq->fetch_assoc();
    $class_id = intval($sess['class_id']);
    if(!canUserAccessLiveClass($conn, $class_id, $uc, $role, $dept)){
        echo json_encode(['success'=>false,'msg'=>'You are not enrolled in this class.']); exit;
    }
    $liveMax = 55;
    $cntQ = $conn->query("SELECT COUNT(*) AS c FROM live_attendance WHERE session_id=$session_id AND student_code<>'$uc'");
    $alreadyAtt = ($cntQ && ($crow = $cntQ->fetch_assoc())) ? intval($crow['c']) : 0;
    if($alreadyAtt >= $liveMax){
        echo json_encode(['success'=>false,'full'=>true,'msg'=>'This online class is full ('.$liveMax.' students).']);
        exit;
    }

    // 1. Record in live_attendance (rejoin sets left_at back to NULL)
    $conn->query("INSERT INTO live_attendance (session_id,student_code,joined_at,left_at,status,score)
                  VALUES ($session_id,'$uc',NOW(),NULL,'present',2.00)
                  ON DUPLICATE KEY UPDATE left_at=NULL");

    // 2. Ensure class_record_columns exists
    $dateStr = date('M d', strtotime($sess['started_at'] ?: 'now'));
    $attTitle = $conn->real_escape_string($dateStr);
    $colQ = $conn->query("SELECT id FROM class_record_columns
                          WHERE class_id=$class_id AND session_id=$session_id LIMIT 1");
    if($colQ->num_rows === 0){
        $termToUse = (!empty($sess['term']) && in_array($sess['term'], ['midterm', 'final'])) ? $sess['term'] : 'midterm';
        $conn->query("INSERT INTO class_record_columns
                      (class_id, component, title, max_score, sort_order, session_id, term)
                      VALUES ($class_id, 'attendance', '$attTitle', 2.00, 0, $session_id, '$termToUse')");
    } else {
        $col_id = intval($colQ->fetch_assoc()['id']);
        $conn->query("UPDATE class_record_columns SET component = 'attendance', max_score = 2.00 WHERE id = $col_id");
    }

    calculateSessionParticipation($conn, $session_id, $uc);

    echo json_encode(['success'=>true]);
    exit;
}

// ── Get session status (polling) ──────────────────────────────────────────
if($action === 'session_status'){
    $class_id = intval($_GET['class_id'] ?? ($_POST['class_id'] ?? 0));
    $session_id = intval($_GET['session_id'] ?? ($_POST['session_id'] ?? 0));
    header('Cache-Control: private, max-age=2');

    if($session_id > 0){
        $authSess = getAuthorizedLiveSession($conn, $session_id, $uc, $role, $dept);
        if(!$authSess){
            echo json_encode(['status'=>'none','unauthorized'=>true]); exit;
        }
        $class_id = intval($authSess['class_id']);
    } elseif($class_id > 0 && !canUserAccessLiveClass($conn, $class_id, $uc, $role, $dept)){
        echo json_encode(['status'=>'none','unauthorized'=>true]); exit;
    }

    // Run throttled empty-room cleanup check
    cenlearn_auto_end_empty_live_sessions($conn, $session_id);

    if($session_id > 0){
        $sq = $conn->query("SELECT id, status, title, scheduled_at, started_at, room_id
                            FROM live_sessions WHERE id=$session_id LIMIT 1");
        if($sq && $sq->num_rows > 0){
            $s = $sq->fetch_assoc();
            echo json_encode(['status'=>$s['status'],'session_id'=>$s['id'],'title'=>$s['title'],
                              'scheduled_at'=>$s['scheduled_at'],'started_at'=>$s['started_at'],'room_id'=>$s['room_id']]);
            exit;
        }
    }

    $sq = $conn->query("SELECT id, status, title, scheduled_at, started_at, room_id
                        FROM live_sessions WHERE class_id=$class_id AND status IN ('live','scheduled')
                        ORDER BY FIELD(status,'live','scheduled'), scheduled_at ASC LIMIT 1");
    if($sq->num_rows === 0){ echo json_encode(['status'=>'none']); exit; }
    $s = $sq->fetch_assoc();
    echo json_encode(['status'=>$s['status'],'session_id'=>$s['id'],'title'=>$s['title'],
                      'scheduled_at'=>$s['scheduled_at'],'started_at'=>$s['started_at'],'room_id'=>$s['room_id']]);
    exit;
}

// ── Get attendance for a session ──────────────────────────────────────────
if($action === 'attendance' && $_isTeacherRole){
    $session_id = intval($_GET['session_id'] ?? 0);
    if(!canUserManageLiveSession($conn, $session_id, $uc, $role, $dept)){
        echo json_encode(['success'=>false, 'msg'=>'Unauthorized']); exit;
    }
    // Synchronize latest participation calculations, durations and class records
    calculateSessionParticipation($conn, $session_id);
    $sq = $conn->query("SELECT started_at, scheduled_at, ended_at, status, present_threshold, late_threshold FROM live_sessions WHERE id=$session_id LIMIT 1");
    if(!$sq || $sq->num_rows === 0){
        echo json_encode(['success'=>false, 'msg'=>'Session not found']); exit;
    }
    $sess = $sq->fetch_assoc();
    $presentThresh = (isset($sess['present_threshold']) && intval($sess['present_threshold']) > 0) ? floatval($sess['present_threshold']) : 70.0;
    $lateThresh = (isset($sess['late_threshold']) && intval($sess['late_threshold']) >= 0) ? floatval($sess['late_threshold']) : 30.0;
    $startedTs = strtotime($sess['started_at'] ?: ($sess['scheduled_at'] ?: 'now'));
    $endedTs = !empty($sess['ended_at']) ? strtotime($sess['ended_at']) : time();
    $sessionSecs = max(1, $endedTs - $startedTs);
    $res = $conn->query("SELECT a.student_code, a.joined_at, a.left_at, a.duration_minutes, a.duration_seconds, a.participation_percent, a.status, a.score,
                                u.first_name, u.last_name
                         FROM live_attendance a
                         LEFT JOIN users u ON a.student_code=u.user_code
                         WHERE a.session_id=$session_id
                         ORDER BY a.joined_at ASC");
    $list = [];
    if($res){
        while($r = $res->fetch_assoc()){
            $joinedTs = strtotime($r['joined_at'] ?: 'now');
            $leftTs = !empty($r['left_at']) ? strtotime($r['left_at']) : $endedTs;
            $durSecs = max(0, min($endedTs, $leftTs) - max($startedTs, $joinedTs));
            $durMins = $r['duration_minutes'] ?: round($durSecs / 60);
            $pct = floatval($r['participation_percent'] ?: (($sessionSecs > 0) ? min(100.0, round(($durSecs / $sessionSecs) * 100, 1)) : 100.0));
            $status = !empty($r['status']) ? $r['status'] : (($pct >= $presentThresh) ? 'present' : (($pct >= $lateThresh) ? 'late' : 'absent'));
            $score = isset($r['score']) ? floatval($r['score']) : (($status === 'present') ? 2.00 : (($status === 'late') ? 1.00 : 0.00));
            $fullName = trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? ''));

            $list[] = [
                'student_code' => $r['student_code'],
                'student_name' => $fullName ?: $r['student_code'],
                'first_name' => $r['first_name'] ?? '',
                'last_name' => $r['last_name'] ?? '',
                'joined_at' => $r['joined_at'],
                'left_at' => $r['left_at'],
                'duration_minutes' => $durMins,
                'duration_seconds' => $durSecs,
                'participation_percent' => $pct,
                'status' => $status,
                'score' => $score
            ];
        }
    }
    echo json_encode(['success'=>true, 'attendance'=>$list]);
    exit;
}

// ── Get all sessions for a class ──────────────────────────────────────────
if($action === 'get_sessions'){
    $class_id = intval($_GET['class_id'] ?? 0);
    if(!canUserAccessLiveClass($conn, $class_id, $uc, $role, $dept)){
        echo json_encode(['success'=>false,'msg'=>'Unauthorized','sessions'=>[]]); exit;
    }
    $res = $conn->query("SELECT s.*,
                         (SELECT COUNT(*) FROM live_attendance WHERE session_id=s.id) AS attendee_count
                         FROM live_sessions s WHERE s.class_id=$class_id
                         ORDER BY s.created_at DESC");
    $list = [];
    while($r = $res->fetch_assoc()) $list[] = $r;
    echo json_encode(['success'=>true,'sessions'=>$list]);
    exit;
}

// ── Student / Teacher: Leave (record left_at & clean peer; never terminates active session) ──
if($action === 'leave'){
    $session_id = intval($_POST['session_id'] ?? 0);
    if($session_id){
        if($role === 'STUDENT'){
            $conn->query("UPDATE live_attendance SET left_at=NOW()
                          WHERE session_id=$session_id AND student_code='$uc' AND left_at IS NULL");
            calculateSessionParticipation($conn, $session_id, $uc);
        }
        $conn->query("DELETE FROM live_peers WHERE session_id=$session_id AND user_code='$uc'");
    }
    echo json_encode(['success'=>true]);
    exit;
}

// ── Ping (connectivity check) ─────────────────────────────────────────────
if($action === 'ping'){
    echo json_encode(['ok'=>true,'ts'=>time()]);
    exit;
}

// Peer registry: register this user's PeerJS ID (with strict enrollment + role authorization)
if($action === 'register_peer'){
    $session_id = intval($_POST['session_id'] ?? 0);
    $peer_id    = $conn->real_escape_string(trim($_POST['peer_id'] ?? ''));
    $name       = $conn->real_escape_string(trim($_POST['name'] ?? ''));
    $isVideoOn  = isset($_POST['is_video_on']) ? intval($_POST['is_video_on']) : 1;
    $isAudioOn  = isset($_POST['is_audio_on']) ? intval($_POST['is_audio_on']) : 1;
    if(!$session_id || !$peer_id){ echo json_encode(['success'=>false,'msg'=>'Missing session or peer ID']); exit; }

    $authSess = getAuthorizedLiveSession($conn, $session_id, $uc, $role, $dept);
    if(!$authSess){
        echo json_encode(['success'=>false,'unauthorized'=>true,'msg'=>'You are not authorized to join this class session.']); exit;
    }
    if(($authSess['status'] ?? '') === 'ended'){
        echo json_encode(['success'=>false,'ended'=>true,'msg'=>'This online class has already ended.']); exit;
    }

    // Derive role strictly from server-side authorization (never trust client-supplied role)
    $isClassManager = ($_isTeacherRole && canUserManageLiveClass($conn, intval($authSess['class_id']), $uc, $role, $dept));
    $r = $isClassManager ? 'TEACHER' : 'STUDENT';

    $liveMax = 55;
    if($r !== 'TEACHER'){
        $cntQ = $conn->query("SELECT COUNT(*) AS c FROM live_peers WHERE session_id=$session_id AND role<>'TEACHER' AND last_seen > DATE_SUB(NOW(), INTERVAL 65 SECOND) AND user_code<>'$uc'");
        $already = ($cntQ && ($crow = $cntQ->fetch_assoc())) ? intval($crow['c']) : 0;
        if($already >= $liveMax){
            echo json_encode(['success'=>false,'full'=>true,'msg'=>'This online class is full ('.$liveMax.' students).','attendee_count'=>$already]);
            exit;
        }
    }
    $conn->query("INSERT INTO live_peers (session_id,user_code,peer_id,name,role,is_video_on,is_audio_on,last_seen)
                  VALUES ($session_id,'$uc','$peer_id','$name','$r',$isVideoOn,$isAudioOn,NOW())
                  ON DUPLICATE KEY UPDATE peer_id='$peer_id', name='$name', role='$r', is_video_on=$isVideoOn, is_audio_on=$isAudioOn, last_seen=NOW()");
    
    if($r === 'TEACHER'){
        $conn->query("UPDATE live_sessions SET room_id='$peer_id' WHERE id=$session_id");
    }
    $cntAll = $conn->query("SELECT COUNT(*) AS c FROM live_peers WHERE session_id=$session_id AND last_seen > DATE_SUB(NOW(), INTERVAL 65 SECOND)");
    $attendeeCount = ($cntAll && ($ar = $cntAll->fetch_assoc())) ? intval($ar['c']) : 1;
    echo json_encode(['success'=>true,'attendee_count'=>$attendeeCount,'position'=>$attendeeCount,'role'=>$r]);
    exit;
}

// Peer registry: get all active peers in a session
if($action === 'get_peers'){
    $session_id = intval($_GET['session_id'] ?? 0);
    if(!$session_id){ echo json_encode(['success'=>false,'peers'=>[]]); exit; }
    $authSess = getAuthorizedLiveSession($conn, $session_id, $uc, $role, $dept);
    if(!$authSess){ echo json_encode(['success'=>false,'unauthorized'=>true,'peers'=>[]]); exit; }

    cenlearn_auto_end_empty_live_sessions($conn, $session_id);
    $res = $conn->query("SELECT peer_id, name, role, user_code,
                                COALESCE(is_screen_on, 0) AS is_screen_on,
                                COALESCE(is_video_on, 1) AS is_video_on,
                                COALESCE(is_audio_on, 1) AS is_audio_on,
                                UNIX_TIMESTAMP(last_seen) AS last_seen_ts
                         FROM live_peers
                         WHERE session_id=$session_id
                           AND last_seen > DATE_SUB(NOW(), INTERVAL 60 SECOND)
                           AND user_code != '$uc'");
    $peerList = [];
    if($res){
        while($row = $res->fetch_assoc()) $peerList[] = $row;
    }
    echo json_encode([
        'success'=>true,
        'status'=>$authSess['status'],
        'peers'=>$peerList,
        'attendee_count'=>count($peerList) + 1
    ]);
    exit;
}

// Presenter registry: update presenter / screen share status
if($action === 'set_presenter'){
    $session_id    = intval($_POST['session_id'] ?? 0);
    $is_presenting = intval($_POST['is_presenting'] ?? 0);
    if($session_id && getAuthorizedLiveSession($conn, $session_id, $uc, $role, $dept)){
        $conn->query("UPDATE live_peers SET is_screen_on=$is_presenting, last_seen=NOW()
                      WHERE session_id=$session_id AND user_code='$uc'");
    }
    echo json_encode(['success'=>true]);
    exit;
}

// Peer registry: consolidated heartbeat (refreshes peer presence + returns session/teacher/presenter state)
if($action === 'peer_heartbeat'){
    $session_id = intval($_POST['session_id'] ?? 0);
    if(!$session_id){ echo json_encode(['ok'=>false]); exit; }

    $authSess = getAuthorizedLiveSession($conn, $session_id, $uc, $role, $dept);
    if(!$authSess){ echo json_encode(['ok'=>false,'unauthorized'=>true]); exit; }

    $sets = ["last_seen=NOW()"];
    $isVid = isset($_POST['is_video_on']) ? intval($_POST['is_video_on']) : 1;
    $isAud = isset($_POST['is_audio_on']) ? intval($_POST['is_audio_on']) : 1;
    $isScr = isset($_POST['is_screen_on']) ? intval($_POST['is_screen_on']) : 0;
    if(isset($_POST['is_video_on']))  $sets[] = "is_video_on=$isVid";
    if(isset($_POST['is_audio_on']))  $sets[] = "is_audio_on=$isAud";
    if(isset($_POST['is_screen_on'])) $sets[] = "is_screen_on=$isScr";
    $peerIdPost = $conn->real_escape_string(trim($_POST['peer_id'] ?? ''));
    if($peerIdPost !== '') $sets[] = "peer_id='$peerIdPost'";

    $sqlSet = implode(', ', $sets);
    $conn->query("UPDATE live_peers SET $sqlSet WHERE session_id=$session_id AND user_code='$uc'");

    // Self-heal if this peer's row was pruned during a brief network drop while the session is still live
    if($conn->affected_rows === 0 && $peerIdPost !== '' && ($authSess['status'] ?? '') === 'live'){
        $isClassManager = ($_isTeacherRole && canUserManageLiveClass($conn, intval($authSess['class_id']), $uc, $role, $dept));
        $healRole = $isClassManager ? 'TEACHER' : 'STUDENT';
        $healName = $conn->real_escape_string(trim($_POST['name'] ?? ($user['display_name'] ?? trim(($user['first_name'] ?? '').' '.($user['last_name'] ?? '')))));
        $conn->query("INSERT INTO live_peers (session_id,user_code,peer_id,name,role,is_video_on,is_audio_on,is_screen_on,last_seen)
                      VALUES ($session_id,'$uc','$peerIdPost','$healName','$healRole',$isVid,$isAud,$isScr,NOW())
                      ON DUPLICATE KEY UPDATE peer_id='$peerIdPost', is_video_on=$isVid, is_audio_on=$isAud, is_screen_on=$isScr, last_seen=NOW()");
        if($healRole === 'TEACHER'){
            $conn->query("UPDATE live_sessions SET room_id='$peerIdPost' WHERE id=$session_id");
        }
    }

    // Fetch lightweight summary so clients avoid redundant get_peers/session_status polls
    $teacherPeerId = $authSess['room_id'] ?? '';
    $presenterPeerId = '';
    $presenterName = '';
    $presenterRole = '';
    $attCount = 1;
    $sumQ = $conn->query("SELECT peer_id, name, role, COALESCE(is_screen_on,0) AS is_screen_on
                          FROM live_peers
                          WHERE session_id=$session_id AND last_seen > DATE_SUB(NOW(), INTERVAL 60 SECOND)");
    if($sumQ){
        $attCount = $sumQ->num_rows;
        while($sr = $sumQ->fetch_assoc()){
            if($sr['role'] === 'TEACHER' && !empty($sr['peer_id'])){
                $teacherPeerId = $sr['peer_id'];
            }
            if(intval($sr['is_screen_on']) === 1){
                $presenterPeerId = $sr['peer_id'];
                $presenterName   = $sr['name'];
                $presenterRole   = $sr['role'];
            }
        }
    }

    echo json_encode([
        'ok'                => true,
        'status'            => $authSess['status'],
        'teacher_peer_id'   => $teacherPeerId,
        'presenter_peer_id' => $presenterPeerId,
        'presenter_name'    => $presenterName,
        'presenter_role'    => $presenterRole,
        'attendee_count'    => $attCount
    ]);
    exit;
}
if($action === 'sessions_list'){
    $class_id = intval($_GET['class_id'] ?? 0);
    $uc2  = $conn->real_escape_string($user['user_code']);

    // Verify access
    $hasAccess = canUserManageLiveClass($conn, $class_id, $uc, $role, $dept);
    if(!$hasAccess){
        $cq = $conn->query("SELECT * FROM classes WHERE id=$class_id AND (teacher_code='$uc2' OR EXISTS (SELECT 1 FROM class_members WHERE class_id=$class_id AND user_code='$uc2'))");
        $hasAccess = ($cq && $cq->num_rows > 0);
        $class = $hasAccess ? $cq->fetch_assoc() : null;
    } else {
        $cq = $conn->query("SELECT * FROM classes WHERE id=$class_id LIMIT 1");
        $class = $cq ? $cq->fetch_assoc() : null;
    }
    if(!$hasAccess || !$class){ echo json_encode(['success'=>false]); exit; }
    $isTeacher = ($_isTeacherRole || strcasecmp($class['teacher_code'] ?? '', $user['user_code'] ?? '') === 0);

    $sessQ = $conn->query("SELECT * FROM live_sessions WHERE class_id=$class_id ORDER BY created_at DESC");
    $sessions = [];
    while($s = $sessQ->fetch_assoc()) $sessions[] = $s;

    if(empty($sessions)){
        $html = '<div class="empty-state"><i class="fa fa-video-camera"></i>'
              . ($isTeacher ? 'No online classes yet. Schedule your first online class.' : 'No online classes scheduled yet.')
              . '</div>';
    } else {
        $html = '';
        foreach($sessions as $s){
            $statusLabel = ['scheduled'=>'Scheduled','live'=>'LIVE','ended'=>'Ended'][$s['status']];
            $attQ = $conn->query("SELECT COUNT(*) AS c FROM live_attendance WHERE session_id={$s['id']}");
            $attCount = $attQ->fetch_assoc()['c'];
            $dotClass = htmlspecialchars($s['status']);
            $title = htmlspecialchars(str_ireplace('Live Class', 'Online Class', $s['title'] ?: 'Online Class'));
            $html .= '<div class="sess-card" id="sessCard_'.$s['id'].'" data-session-id="'.$s['id'].'">';
            $html .= '<div class="sess-dot '.$dotClass.'"></div>';
            $html .= '<div class="sess-info"><div class="sess-title">'.$title.'</div>';
            $html .= '<div class="sess-meta"><span>'.$statusLabel.'</span>';
            if($s['scheduled_at']) $html .= '<span><i class="fa fa-calendar"></i>'.date('M d, Y g:i A', strtotime($s['scheduled_at'])).'</span>';
            if($s['started_at'])   $html .= '<span><i class="fa fa-play"></i>Started '.date('g:i A', strtotime($s['started_at'])).'</span>';
            $html .= '<span><i class="fa fa-users"></i>'.$attCount.' attended</span></div></div>';
            $html .= '<div class="sess-actions">';
            $roomIdAttr = htmlspecialchars(addslashes($s['room_id'] ?? ''));
            if($isTeacher){
                if($s['status']==='scheduled'){
                    $isFuture = (!empty($s['scheduled_at']) && strtotime($s['scheduled_at']) > time());
                    if($isFuture){
                        $html .= '<button class="btn-lc ghost sm" disabled style="opacity:0.6;cursor:not-allowed;" title="Cannot start online class before scheduled time"><i class="fa fa-clock-o"></i> Starts '.date('g:i A', strtotime($s['scheduled_at'])).'</button>';
                    } else {
                        $html .= '<button class="btn-lc accent sm" onclick="startSession('.$s['id'].',\''.$roomIdAttr.'\')"><i class="fa fa-play"></i> Start</button>';
                    }
                } elseif($s['status']==='live'){
                    $html .= '<button class="btn-lc accent sm" onclick="joinCall('.$s['id'].',\''.$roomIdAttr.'\')"><i class="fa fa-video-camera"></i> Join</button>';
                    $html .= '<button class="btn-lc red sm" onclick="endSession('.$s['id'].')"><i class="fa fa-stop"></i> End</button>';
                }
                if($s['status']==='ended' || $s['status']==='live'){
                    $html .= '<button class="btn-lc blue sm" onclick="viewAttendance('.$s['id'].',\''.htmlspecialchars(addslashes(str_ireplace('Live Class', 'Online Class', $s['title']?:'Online Class'))).'\')"><i class="fa fa-list"></i> Attendance</button>';
                }
                $html .= '<button class="btn-lc ghost sm" onclick="deleteSession('.$s['id'].', this)" title="Delete Session"><i class="fa fa-trash"></i></button>';
            } else {
                if($s['status']==='live'){
                    $html .= '<button class="btn-lc accent sm" onclick="joinAsStudent('.$s['id'].',\''.$roomIdAttr.'\')"><i class="fa fa-sign-in"></i> Join</button>';
                } elseif($s['status']==='scheduled'){
                    $html .= '<span style="font-size:11px;color:#f59e0b;font-weight:600;"><i class="fa fa-clock-o"></i> Upcoming</span>';
                } else {
                    $html .= '<span style="font-size:11px;color:#475569;font-weight:600;"><i class="fa fa-check"></i> Ended</span>';
                }
            }
            $html .= '</div></div>';
        }
    }
    echo json_encode(['success'=>true, 'html'=>$html]);
    exit;
}

// ── Get dynamic ICE servers (STUN + authenticated TURN) ──────────────────────
if($action === 'get_ice_servers'){
    $ice = cenlearn_get_live_ice_servers();
    echo json_encode(['success'=>true, 'iceServers'=>$ice]);
    exit;
}

echo json_encode(['success'=>false,'msg'=>'Invalid action']);