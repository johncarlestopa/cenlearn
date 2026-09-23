<?php
if(session_status() === PHP_SESSION_NONE) session_start();
include_once __DIR__ . '/../includes/conn.php';
header('Content-Type: application/json');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

if(empty($_SESSION['user'])){ echo json_encode(['success'=>false,'msg'=>'Not logged in']); exit; }
$user = $_SESSION['user'];
$uc   = $conn->real_escape_string($user['user_code']);
$role = strtoupper($user['user_group']);

// BUG 17 FIX: resolve accent colors here so sessions_list HTML builder can use them
// (live_class.php has these too, but this file is a separate request)
$_isTeacherRole = in_array($role, ['TEACHER', 'ADMIN', 'SUPERADMIN']);
$_accent   = $_isTeacherRole ? '#10b981' : '#1792bb';
$_accentDk = $_isTeacherRole ? '#059669' : '#0f5f80';

// ── Auto-ensure live class tables & columns exist on online database ──────
function _ensureLiveTablesExist($conn) {
    static $ensured = false;
    if ($ensured) return;
    $ensured = true;

    $conn->query("CREATE TABLE IF NOT EXISTS `live_sessions` (
      `id` int(11) NOT NULL AUTO_INCREMENT,
      `class_id` int(11) NOT NULL,
      `teacher_code` varchar(50) NOT NULL,
      `room_id` varchar(100) NOT NULL,
      `title` varchar(200) DEFAULT NULL,
      `scheduled_at` datetime DEFAULT NULL,
      `started_at` datetime DEFAULT NULL,
      `ended_at` datetime DEFAULT NULL,
      `status` enum('scheduled','live','ended') NOT NULL DEFAULT 'scheduled',
      `term` varchar(20) NOT NULL DEFAULT 'midterm',
      `present_threshold` int(11) NOT NULL DEFAULT 70,
      `late_threshold` int(11) NOT NULL DEFAULT 30,
      `created_at` datetime NOT NULL DEFAULT current_timestamp(),
      PRIMARY KEY (`id`),
      KEY `class_id` (`class_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $c1 = $conn->query("SHOW COLUMNS FROM `live_sessions` LIKE 'present_threshold'");
    if($c1 && $c1->num_rows === 0){
        @$conn->query("ALTER TABLE `live_sessions` ADD COLUMN `present_threshold` int(11) NOT NULL DEFAULT 70 AFTER `term`");
    }
    $c2 = $conn->query("SHOW COLUMNS FROM `live_sessions` LIKE 'late_threshold'");
    if($c2 && $c2->num_rows === 0){
        @$conn->query("ALTER TABLE `live_sessions` ADD COLUMN `late_threshold` int(11) NOT NULL DEFAULT 30 AFTER `present_threshold`");
    }

    $conn->query("CREATE TABLE IF NOT EXISTS `live_attendance` (
      `id` int(11) NOT NULL AUTO_INCREMENT,
      `session_id` int(11) NOT NULL,
      `student_code` varchar(50) NOT NULL,
      `joined_at` datetime NOT NULL DEFAULT current_timestamp(),
      `left_at` datetime DEFAULT NULL,
      `duration_minutes` int(11) DEFAULT 0,
      `duration_seconds` int(11) DEFAULT 0,
      `participation_percent` decimal(5,2) DEFAULT 0.00,
      `status` varchar(20) NOT NULL DEFAULT 'present',
      `score` decimal(4,2) DEFAULT 2.00,
      PRIMARY KEY (`id`),
      UNIQUE KEY `session_student_att` (`session_id`,`student_code`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $conn->query("CREATE TABLE IF NOT EXISTS `live_peers` (
      `id` int(11) NOT NULL AUTO_INCREMENT,
      `session_id` int(11) NOT NULL,
      `user_code` varchar(50) NOT NULL,
      `peer_id` varchar(120) NOT NULL,
      `name` varchar(120) NOT NULL,
      `role` varchar(20) NOT NULL DEFAULT 'STUDENT',
      `registered_at` datetime NOT NULL DEFAULT current_timestamp(),
      `last_seen` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
      `is_video_on` tinyint(1) NOT NULL DEFAULT 1,
      `is_audio_on` tinyint(1) NOT NULL DEFAULT 1,
      `is_screen_on` tinyint(1) NOT NULL DEFAULT 0,
      `is_hand_raised` tinyint(1) NOT NULL DEFAULT 0,
      `last_heartbeat` datetime NOT NULL DEFAULT current_timestamp(),
      PRIMARY KEY (`id`),
      UNIQUE KEY `session_user` (`session_id`,`user_code`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $conn->query("CREATE TABLE IF NOT EXISTS `live_admission` (
      `id` int(11) NOT NULL AUTO_INCREMENT,
      `session_id` int(11) NOT NULL,
      `student_code` varchar(50) NOT NULL,
      `status` enum('waiting','admitted','denied') NOT NULL DEFAULT 'waiting',
      `requested_at` datetime NOT NULL DEFAULT current_timestamp(),
      `admitted_at` datetime DEFAULT NULL,
      PRIMARY KEY (`id`),
      UNIQUE KEY `session_student` (`session_id`,`student_code`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

$action = $_POST['action'] ?? $_GET['action'] ?? '';

// ── Teacher / Dept Head: Schedule a session ─────────────────────────────────
if($action === 'schedule' && $_isTeacherRole){
    _ensureLiveTablesExist($conn);
    $class_id    = intval($_POST['class_id'] ?? 0);
    $title       = $conn->real_escape_string(trim($_POST['title'] ?? ''));
    if(!$title)  $title = $conn->real_escape_string('Online Class: ' . date('M d, g:i A'));
    $scheduled   = trim($_POST['scheduled_at'] ?? '');
    $room_id     = $conn->real_escape_string('cenlearn_'.md5($uc.'_'.$class_id));
    $term        = $conn->real_escape_string(trim($_POST['term'] ?? 'midterm'));
    if(!in_array($term, ['midterm', 'final'])) $term = 'midterm';
    $present_thresh = isset($_POST['present_threshold']) ? max(1, min(100, intval($_POST['present_threshold']))) : 70;
    $late_thresh    = isset($_POST['late_threshold']) ? max(0, min(99, intval($_POST['late_threshold']))) : 30;

    $q = $conn->query("SELECT id FROM classes WHERE id=$class_id AND (teacher_code='$uc' OR '$role'='SUPERADMIN')");
    if($q->num_rows === 0){ echo json_encode(['success'=>false,'msg'=>'Unauthorized']); exit; }

    // Use NULL if no date provided, otherwise escape it
    $scheduledSql = $scheduled ? "'".$conn->real_escape_string($scheduled)."'" : 'NULL';

    $ins = $conn->query("INSERT INTO live_sessions (class_id,teacher_code,room_id,title,scheduled_at,status,term,present_threshold,late_threshold)
                  VALUES ($class_id,'$uc','$room_id','$title',$scheduledSql,'scheduled','$term',$present_thresh,$late_thresh)");
    if(!$ins){
        $ins = $conn->query("INSERT INTO live_sessions (class_id,teacher_code,room_id,title,scheduled_at,status,term)
                      VALUES ($class_id,'$uc','$room_id','$title',$scheduledSql,'scheduled','$term')");
    }
    if($ins){
        echo json_encode(['success'=>true,'id'=>$conn->insert_id]);
    } else {
        echo json_encode(['success'=>false,'msg'=>'Database error: '.$conn->error]);
    }
    exit;
}

// ── Teacher / Dept Head: Start session ──────────────────────────────────────
if($action === 'start' && $_isTeacherRole){
    $session_id = intval($_POST['session_id'] ?? 0);
    // Get the class_id and room_id for this session
    $sr = $conn->query("SELECT class_id, room_id FROM live_sessions WHERE id=$session_id AND (teacher_code='$uc' OR '$role'='SUPERADMIN')");
    if($sr->num_rows === 0){ echo json_encode(['success'=>false,'msg'=>'Session not found']); exit; }
    $sRow = $sr->fetch_assoc();
    $class_id_for_session = intval($sRow['class_id']);
    $room_id = $sRow['room_id'];
    // End any currently live session for this class
    $conn->query("UPDATE live_sessions SET status='ended', ended_at=NOW()
                  WHERE class_id=$class_id_for_session AND status='live' AND teacher_code='$uc' AND id != $session_id");
    $conn->query("UPDATE live_sessions SET status='live', started_at=NOW()
                  WHERE id=$session_id AND teacher_code='$uc'");
    echo json_encode(['success'=>true, 'room_id'=>$room_id, 'session_id'=>$session_id]);
    exit;
}

require_once __DIR__ . '/live_attendance_bridge.php';

// ── Teacher / Dept Head: End session ────────────────────────────────────────
if($action === 'end' && $_isTeacherRole){
    $session_id = intval($_POST['session_id'] ?? $_GET['session_id'] ?? 0);
    $conn->query("UPDATE live_sessions SET status='ended', ended_at=NOW()
                  WHERE id=$session_id AND (teacher_code='$uc' OR '$role'='SUPERADMIN')");
    // Mark all waiting/admitted as denied, close attendance
    $conn->query("UPDATE live_admission SET status='denied' WHERE session_id=$session_id AND status='waiting'");
    $conn->query("UPDATE live_attendance SET left_at=NOW() WHERE session_id=$session_id AND left_at IS NULL");
    $conn->query("DELETE FROM live_peers WHERE session_id=$session_id");
    calculateSessionParticipation($conn, $session_id);
    echo json_encode(['success'=>true]);
    exit;
}

// ── Teacher / Dept Head: Delete scheduled session ───────────────────────────
if($action === 'delete_session' && $_isTeacherRole){
    $session_id = intval($_POST['session_id'] ?? $_GET['session_id'] ?? 0);
    $own = $conn->query("SELECT id FROM live_sessions WHERE id=$session_id AND (teacher_code='$uc' OR '$role'='SUPERADMIN') AND status='scheduled'");
    if(!$own || $own->num_rows === 0){ echo json_encode(['success'=>false,'msg'=>'Unauthorized or session not found']); exit; }
    $conn->query("DELETE FROM live_admission WHERE session_id=$session_id");
    $conn->query("DELETE FROM live_attendance WHERE session_id=$session_id");
    $conn->query("DELETE FROM live_peers WHERE session_id=$session_id");
    $conn->query("DELETE FROM live_sessions WHERE id=$session_id AND (teacher_code='$uc' OR '$role'='SUPERADMIN') AND status='scheduled'");
    echo json_encode(['success'=>true]);
    exit;
}

// ── Student: Record attendance on join ───────────────────────────────────
if($action === 'record_attendance' && $role === 'STUDENT'){
    $session_id = intval($_POST['session_id'] ?? $_GET['session_id'] ?? 0);

    // Verify session is scheduled or live and get class_id
    $sq = $conn->query("SELECT ls.id, ls.class_id, ls.title, ls.term, COALESCE(ls.started_at, ls.scheduled_at, NOW()) AS started_at, ls.status
                        FROM live_sessions ls
                        WHERE ls.id=$session_id AND ls.status IN ('live','scheduled')");
    if($sq->num_rows === 0){ echo json_encode(['success'=>true]); exit; }
    $sess = $sq->fetch_assoc();
    $class_id = intval($sess['class_id']);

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
    $class_id = intval($_GET['class_id'] ?? 0);
    $session_id = intval($_GET['session_id'] ?? 0);
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    if($session_id > 0){
        $sq = $conn->query("SELECT id, status, title, scheduled_at, started_at, room_id, teacher_code
                            FROM live_sessions WHERE id=$session_id LIMIT 1");
    } else {
        $sq = $conn->query("SELECT id, status, title, scheduled_at, started_at, room_id, teacher_code
                            FROM live_sessions WHERE class_id=$class_id AND status IN ('live','scheduled')
                            ORDER BY FIELD(status,'live','scheduled'), scheduled_at ASC LIMIT 1");
    }
    if(!$sq || $sq->num_rows === 0){ echo json_encode(['status'=>'none']); exit; }
    $s = $sq->fetch_assoc();

    // Auto-detect abandoned live session (teacher disconnected / closed tab without explicit end)
    if($s['status'] === 'live' && !empty($s['started_at'])){
        $startedTime = strtotime($s['started_at']);
        // Allow a 35-second initial startup grace period
        if(time() - $startedTime > 35){
            $sessId = intval($s['id']);
            $tCode = $conn->real_escape_string($s['teacher_code']);
            $tCheck = $conn->query("SELECT id FROM live_peers
                                    WHERE session_id=$sessId AND role='TEACHER'
                                      AND last_seen > DATE_SUB(NOW(), INTERVAL 35 SECOND) LIMIT 1");
            if(!$tCheck || $tCheck->num_rows === 0){
                // Teacher has been absent for more than 35s — automatically end session
                $conn->query("UPDATE live_sessions SET status='ended', ended_at=NOW() WHERE id=$sessId");
                $conn->query("UPDATE live_admission SET status='denied' WHERE session_id=$sessId AND status='waiting'");
                $conn->query("UPDATE live_attendance SET left_at=NOW() WHERE session_id=$sessId AND left_at IS NULL");
                $conn->query("DELETE FROM live_peers WHERE session_id=$sessId");
                calculateSessionParticipation($conn, $sessId);
                $s['status'] = 'ended';
            }
        }
    }

    echo json_encode(['status'=>$s['status'],'session_id'=>$s['id'],'title'=>$s['title'],
                      'scheduled_at'=>$s['scheduled_at'],'started_at'=>$s['started_at'],'room_id'=>$s['room_id']]);
    exit;
}

// ── Get attendance for a session ──────────────────────────────────────────
if($action === 'attendance' && $_isTeacherRole){
    $session_id = intval($_GET['session_id'] ?? 0);
    $list = calculateSessionParticipation($conn, $session_id);
    echo json_encode(['success'=>true, 'attendance'=>$list]);
    exit;
}

// ── Get all sessions for a class ──────────────────────────────────────────
if($action === 'get_sessions'){
    $class_id = intval($_GET['class_id'] ?? 0);
    $res = $conn->query("SELECT s.*,
                         (SELECT COUNT(*) FROM live_attendance WHERE session_id=s.id) AS attendee_count
                         FROM live_sessions s WHERE s.class_id=$class_id
                         ORDER BY s.created_at DESC");
    $list = [];
    while($r = $res->fetch_assoc()) $list[] = $r;
    echo json_encode(['success'=>true,'sessions'=>$list]);
    exit;
}

// ── Student / Participant: Leave (record left_at) ─────────────────────────
if($action === 'leave'){
    $session_id = intval($_POST['session_id'] ?? $_GET['session_id'] ?? 0);
    if($session_id > 0 && !empty($uc)){
        $conn->query("UPDATE live_attendance SET left_at=NOW()
                      WHERE session_id=$session_id AND student_code='$uc' AND left_at IS NULL");
        $conn->query("DELETE FROM live_peers WHERE session_id=$session_id AND user_code='$uc'");
        calculateSessionParticipation($conn, $session_id, $uc);
    }
    echo json_encode(['success'=>true]);
    exit;
}

// ── Ping (connectivity check) ─────────────────────────────────────────────
// Ping (connectivity check)
if($action === 'ping'){
    echo json_encode(['ok'=>true,'ts'=>time()]);
    exit;
}

// Peer registry: register this user's PeerJS ID
if($action === 'register_peer'){
    $session_id = intval($_POST['session_id'] ?? 0);
    $peer_id    = $conn->real_escape_string(trim($_POST['peer_id'] ?? ''));
    $name       = $conn->real_escape_string(trim($_POST['name'] ?? ''));
    $reqRole    = trim($_POST['role'] ?? '');
    if(!$session_id || !$peer_id){ echo json_encode(['success'=>false]); exit; }
    $r = ($_isTeacherRole || strtoupper($reqRole) === 'TEACHER') ? 'TEACHER' : 'STUDENT';
    $conn->query("INSERT INTO live_peers (session_id,user_code,peer_id,name,role)
                  VALUES ($session_id,'$uc','$peer_id','$name','$r')
                  ON DUPLICATE KEY UPDATE peer_id='$peer_id', name='$name', role='$r', last_seen=NOW()");
    
    if($r === 'TEACHER'){
        $conn->query("UPDATE live_sessions SET room_id='$peer_id' WHERE id=$session_id AND teacher_code='$uc'");
    }
    echo json_encode(['success'=>true]);
    exit;
}

// Peer registry: get all active peers in a session
if($action === 'get_peers'){
    $session_id = intval($_GET['session_id'] ?? 0);
    if(!$session_id){ echo json_encode(['success'=>false,'peers'=>[]]); exit; }
    $res = $conn->query("SELECT peer_id, name, role, user_code, COALESCE(is_screen_on, 0) AS is_screen_on FROM live_peers
                         WHERE session_id=$session_id
                           AND last_seen > DATE_SUB(NOW(), INTERVAL 45 SECOND)
                           AND user_code != '$uc'");
    $peerList = [];
    while($row = $res->fetch_assoc()) $peerList[] = $row;
    echo json_encode(['success'=>true,'peers'=>$peerList]);
    exit;
}

// Presenter registry: update presenter / screen share status
if($action === 'set_presenter'){
    $session_id    = intval($_POST['session_id'] ?? 0);
    $is_presenting = intval($_POST['is_presenting'] ?? 0);
    if($session_id){
        $conn->query("UPDATE live_peers SET is_screen_on=$is_presenting, last_seen=NOW()
                      WHERE session_id=$session_id AND user_code='$uc'");
    }
    echo json_encode(['success'=>true]);
    exit;
}

// Peer registry: heartbeat to keep registration fresh
if($action === 'peer_heartbeat'){
    $session_id = intval($_POST['session_id'] ?? 0);
    if($session_id){
        $conn->query("UPDATE live_peers SET last_seen=NOW()
                      WHERE session_id=$session_id AND user_code='$uc'");
    }
    echo json_encode(['ok'=>true]);
    exit;
}
if($action === 'sessions_list'){
    $class_id = intval($_GET['class_id'] ?? 0);
    // BUG 17 FIX: use $role already set at top — don't re-declare and shadow it
    $uc2  = $conn->real_escape_string($user['user_code']);

    // Verify access
    $cq = $conn->query("SELECT * FROM classes WHERE id=$class_id AND (teacher_code='$uc2' OR EXISTS (SELECT 1 FROM class_members WHERE class_id=$class_id AND user_code='$uc2'))");
    if(!$cq || $cq->num_rows === 0){ echo json_encode(['success'=>false]); exit; }
    $class = $cq->fetch_assoc();
    $isTeacher = (in_array($role, ['TEACHER', 'ADMIN', 'SUPERADMIN']) || strcasecmp($class['teacher_code'] ?? '', $user['user_code'] ?? '') === 0);

    $sessQ = $conn->query("SELECT * FROM live_sessions WHERE class_id=$class_id ORDER BY created_at DESC");
    $sessions = [];
    while($s = $sessQ->fetch_assoc()) $sessions[] = $s;

    if(empty($sessions)){
        $html = '<div class="empty-state"><i class="fa fa-video-camera"></i>'
              . ($isTeacher ? 'No sessions yet. Schedule your first live class.' : 'No live sessions scheduled yet.')
              . '</div>';
    } else {
        $html = '';
        foreach($sessions as $s){
            $statusLabel = ['scheduled'=>'Scheduled','live'=>'LIVE','ended'=>'Ended'][$s['status']];
            $attQ = $conn->query("SELECT COUNT(*) AS c FROM live_attendance WHERE session_id={$s['id']}");
            $attCount = $attQ->fetch_assoc()['c'];
            $dotClass = htmlspecialchars($s['status']);
            $title = htmlspecialchars($s['title'] ?: 'Live Class');
            $html .= '<div class="sess-card">';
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
                    $html .= '<button class="btn-lc accent sm" onclick="startSession('.$s['id'].',\''.$roomIdAttr.'\')"><i class="fa fa-play"></i> Start</button>';
                    $html .= '<button class="btn-lc ghost sm" onclick="deleteSession('.$s['id'].')"><i class="fa fa-trash"></i></button>';
                } elseif($s['status']==='live'){
                    $html .= '<button class="btn-lc accent sm" onclick="joinCall('.$s['id'].',\''.$roomIdAttr.'\')"><i class="fa fa-video-camera"></i> Join</button>';
                    $html .= '<button class="btn-lc red sm" onclick="endSession('.$s['id'].')"><i class="fa fa-stop"></i> End</button>';
                }
                if($s['status']==='ended' || $s['status']==='live'){
                    $html .= '<button class="btn-lc blue sm" onclick="viewAttendance('.$s['id'].',\''.htmlspecialchars(addslashes($s['title']?:'Live Class')).'\')"><i class="fa fa-list"></i> Attendance</button>';
                }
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

echo json_encode(['success'=>false,'msg'=>'Invalid action']);