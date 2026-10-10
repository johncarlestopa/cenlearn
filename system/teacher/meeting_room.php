<?php
include '../includes/session.php';
include '../includes/conn.php';
include_once '../includes/programs.php';

// STRICT SECURITY CHECK: Only teachers, department heads, and admins can access this page.
// Students are completely blocked and redirected away.
$role = strtoupper($user['user_group'] ?? '');
if (!in_array($role, ['TEACHER', 'ADMIN', 'SUPERADMIN', 'HEAD', 'DEPT_HEAD'])) {
    header('Location: ' . cenlearn_base_url() . '/dashboard');
    exit;
}

$tc = $conn->real_escape_string($user['user_code'] ?? '');
$isDeptHead = in_array($role, ['ADMIN', 'SUPERADMIN', 'HEAD', 'DEPT_HEAD']);
$userDept = $conn->real_escape_string($user['department'] ?? '');
$initials = $user['initials'] ?? (strtoupper(substr($user['first_name'] ?? 'T',0,1).substr($user['last_name'] ?? 'U',0,1)) ?: 'TC');
$displayName = $user['display_name'] ?? (trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')) ?: 'Teacher');

// Auto-create teacher_meetings table if it does not exist (Self-healing & non-intrusive)
@$conn->query("
    CREATE TABLE IF NOT EXISTS `teacher_meetings` (
        `id` int(11) NOT NULL AUTO_INCREMENT,
        `meeting_code` varchar(64) NOT NULL,
        `title` varchar(255) NOT NULL,
        `description` text DEFAULT NULL,
        `host_teacher_code` varchar(50) NOT NULL,
        `host_name` varchar(150) NOT NULL,
        `department` varchar(100) DEFAULT NULL,
        `invited_teachers` text DEFAULT NULL,
        `scheduled_at` datetime DEFAULT NULL,
        `status` enum('scheduled','active','ended') NOT NULL DEFAULT 'active',
        `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        UNIQUE KEY `meeting_code` (`meeting_code`),
        KEY `host_teacher_code` (`host_teacher_code`),
        KEY `status` (`status`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

// Self-heal: ensure invited_teachers column exists
$chkCol = $conn->query("SHOW COLUMNS FROM teacher_meetings LIKE 'invited_teachers'");
if ($chkCol && $chkCol->num_rows === 0) {
    @$conn->query("ALTER TABLE teacher_meetings ADD COLUMN `invited_teachers` TEXT DEFAULT NULL AFTER `department`");
}

// Self-healing WebRTC peers table for faculty meeting room (Strictly Teachers Only)
@$conn->query("
    CREATE TABLE IF NOT EXISTS `teacher_meeting_peers` (
        `id` int(11) NOT NULL AUTO_INCREMENT,
        `meeting_code` varchar(64) NOT NULL,
        `user_code` varchar(50) NOT NULL,
        `peer_id` varchar(100) NOT NULL,
        `name` varchar(150) NOT NULL,
        `department` varchar(100) DEFAULT '',
        `is_video_on` tinyint(1) NOT NULL DEFAULT 1,
        `is_audio_on` tinyint(1) NOT NULL DEFAULT 1,
        `is_screen_on` tinyint(1) NOT NULL DEFAULT 0,
        `last_seen` datetime NOT NULL,
        `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        UNIQUE KEY `uq_tpeer` (`meeting_code`, `peer_id`),
        KEY `idx_tpeer_seen` (`meeting_code`, `last_seen`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

// Self-heal: ensure uq_tpeer indexes (meeting_code, peer_id)
$chkIdx = $conn->query("SHOW INDEX FROM teacher_meeting_peers WHERE Key_name = 'uq_tpeer'");
if ($chkIdx && $chkIdx->num_rows > 0) {
    $idxRow = $chkIdx->fetch_assoc();
    if (($idxRow['Column_name'] ?? '') === 'user_code') {
        @$conn->query("ALTER TABLE teacher_meeting_peers DROP INDEX `uq_tpeer`");
        @$conn->query("ALTER TABLE teacher_meeting_peers ADD UNIQUE KEY `uq_tpeer` (`meeting_code`, `peer_id`)");
    }
}

// Self-healing Faculty Chat table for in-meeting messages
@$conn->query("
    CREATE TABLE IF NOT EXISTS `teacher_meeting_messages` (
        `id` int(11) NOT NULL AUTO_INCREMENT,
        `meeting_code` varchar(64) NOT NULL,
        `user_code` varchar(50) NOT NULL,
        `sender_name` varchar(150) NOT NULL,
        `message` text NOT NULL,
        `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        KEY `idx_tmsg_meeting` (`meeting_code`, `id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

// ── AJAX API HANDLERS ──
if (isset($_GET['api'])) {
    header('Content-Type: application/json; charset=utf-8');
    $apiAction = $_GET['api'];

    if ($apiAction === 'create_instant') {
        if (!$isDeptHead) {
            echo json_encode(['success' => false, 'msg' => 'Teachers cannot start meeting sessions. Only Department Heads can start meetings.']);
            exit;
        }
        $title = trim($_POST['title'] ?? '') ?: 'Faculty Meeting - ' . date('M j, Y g:i A');
        $dept = trim($_POST['department'] ?? '') ?: ($user['department'] ?? 'General Faculty');

        // Pick an unused 6-digit numeric code
        $code = '';
        for ($i = 0; $i < 50; $i++) {
            $cand = str_pad((string)mt_rand(100000, 999999), 6, '0', STR_PAD_LEFT);
            $chk = $conn->query("SELECT id FROM teacher_meetings WHERE meeting_code='$cand' AND status IN ('active','scheduled') LIMIT 1");
            if (!$chk || $chk->num_rows === 0) {
                $code = $cand;
                break;
            }
        }
        if (!$code) {
            $code = str_pad((string)mt_rand(100000, 999999), 6, '0', STR_PAD_LEFT);
        }

        // If an ended meeting previously used this code, clear old record so code can be reused
        $conn->query("DELETE FROM teacher_meetings WHERE meeting_code='$code' AND status='ended'");
        $conn->query("DELETE FROM teacher_meeting_peers WHERE meeting_code='$code'");

        $stmt = $conn->prepare("INSERT INTO teacher_meetings (meeting_code, title, host_teacher_code, host_name, department, status, created_at) VALUES (?, ?, ?, ?, ?, 'active', NOW())");
        if ($stmt) {
            $stmt->bind_param("sssss", $code, $title, $tc, $displayName, $dept);
            $stmt->execute();
            $stmt->close();
            echo json_encode(['success' => true, 'code' => $code]);
        } else {
            echo json_encode(['success' => false, 'msg' => 'Failed to prepare meeting statement']);
        }
        exit;
    }

    if ($apiAction === 'schedule') {
        // If this individual teacher already has a scheduled meeting, cannot create multiple scheduled meetings
        $existingSched = $conn->query("SELECT id, title, scheduled_at FROM teacher_meetings WHERE host_teacher_code='$tc' AND status='scheduled' LIMIT 1");
        if ($existingSched && $existingSched->num_rows > 0) {
            $exRow = $existingSched->fetch_assoc();
            $exTime = $exRow['scheduled_at'] ? date('M j, Y g:i A', strtotime($exRow['scheduled_at'])) : 'an upcoming time';
            echo json_encode([
                'success' => false,
                'msg' => "You already have a scheduled faculty meeting session (\"" . ($exRow['title'] ?: 'Faculty Meeting') . "\" at {$exTime}). You cannot create multiple scheduled sessions. You must delete or end that session before scheduling a new one."
            ]);
            exit;
        }

        // Regular teachers cannot start immediately with status='active'
        if (!$isDeptHead && (isset($_POST['status']) && $_POST['status'] === 'active')) {
            echo json_encode(['success' => false, 'msg' => 'Teachers cannot start meeting sessions immediately. Teachers can only schedule meetings for later.']);
            exit;
        }
        $title = trim($_POST['title'] ?? '');
        $desc = trim($_POST['description'] ?? '');
        $dept = trim($_POST['department'] ?? '') ?: ($user['department'] ?? 'General Faculty');
        $sched = trim($_POST['scheduled_at'] ?? '');
        $status = (isset($_POST['status']) && $_POST['status'] === 'active') ? 'active' : 'scheduled';
        $reqCode = trim($_POST['meeting_code'] ?? ($_POST['code'] ?? ''));

        // Handle invited teachers selection
        $invitedRaw = $_POST['invited_teachers'] ?? '';
        $invitedVal = '[]';
        if (is_array($invitedRaw)) {
            $invitedVal = json_encode(array_values(array_filter($invitedRaw)));
        } elseif (is_string($invitedRaw) && !empty($invitedRaw)) {
            $invitedVal = $invitedRaw;
        }

        if (empty($title)) {
            $title = 'Faculty Meeting - ' . date('M j, Y g:i A');
        }

        if (empty($sched) && $status === 'scheduled') {
            echo json_encode(['success' => false, 'msg' => 'Please select both a scheduled date and time.']);
            exit;
        }

        // Strict 6-digit validation
        if (!preg_match('/^\d{6}$/', $reqCode)) {
            echo json_encode(['success' => false, 'msg' => 'Meeting code must be exactly 6 digits (numbers only, e.g. 583921).']);
            exit;
        }

        $escCode = $conn->real_escape_string($reqCode);

        // Check if code is currently in use by another active or scheduled meeting
        $inUseQ = $conn->query("SELECT id, status, host_name FROM teacher_meetings WHERE meeting_code='$escCode' AND status IN ('active','scheduled') LIMIT 1");
        if ($inUseQ && $inUseQ->num_rows > 0) {
            $row = $inUseQ->fetch_assoc();
            $stateDesc = ($row['status'] === 'active') ? 'an ongoing active' : 'a scheduled';
            echo json_encode([
                'success' => false,
                'msg' => "Meeting code {$reqCode} is currently in use by {$stateDesc} meeting. Another teacher cannot use this code until that meeting ends."
            ]);
            exit;
        }

        // If the code was previously used by an ended meeting, allow reuse by clearing the ended record
        $conn->query("DELETE FROM teacher_meetings WHERE meeting_code='$escCode' AND status='ended'");
        $conn->query("DELETE FROM teacher_meeting_peers WHERE meeting_code='$escCode'");

        $code = $reqCode;
        $stmt = $conn->prepare("INSERT INTO teacher_meetings (meeting_code, title, description, host_teacher_code, host_name, department, invited_teachers, scheduled_at, status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())");
        if ($stmt) {
            $stmt->bind_param("sssssssss", $code, $title, $desc, $tc, $displayName, $dept, $invitedVal, $sched, $status);
            $stmt->execute();
            $stmt->close();
            echo json_encode(['success' => true, 'code' => $code]);
        } else {
            echo json_encode(['success' => false, 'msg' => 'Database error while scheduling meeting.']);
        }
        exit;
    }

    if ($apiAction === 'end_meeting') {
        $code = trim($_POST['code'] ?? '');
        if ($code) {
            $cond = $isDeptHead ? "" : " AND host_teacher_code='$tc'";
            $conn->query("UPDATE teacher_meetings SET status='ended' WHERE meeting_code='" . $conn->real_escape_string($code) . "' $cond");
            $conn->query("DELETE FROM teacher_meeting_peers WHERE meeting_code='" . $conn->real_escape_string($code) . "'");
            echo json_encode(['success' => true]);
        } else {
            echo json_encode(['success' => false, 'msg' => 'Missing meeting code']);
        }
        exit;
    }

    if ($apiAction === 'delete_meeting') {
        $code = trim($_POST['code'] ?? '');
        if ($code) {
            $cond = $isDeptHead ? "" : " AND host_teacher_code='$tc'";
            $conn->query("DELETE FROM teacher_meetings WHERE meeting_code='" . $conn->real_escape_string($code) . "' $cond");
            $conn->query("DELETE FROM teacher_meeting_peers WHERE meeting_code='" . $conn->real_escape_string($code) . "'");
            echo json_encode(['success' => true]);
        } else {
            echo json_encode(['success' => false, 'msg' => 'Missing meeting code']);
        }
        exit;
    }

    // ── WebRTC Signaling: Register peer presence in meeting ──
    if ($apiAction === 'register_peer') {
        $code = $conn->real_escape_string(trim($_POST['meeting_code'] ?? ''));
        $peerId = $conn->real_escape_string(trim($_POST['peer_id'] ?? ''));
        $pName = $conn->real_escape_string(trim($_POST['name'] ?? $displayName));
        $pDept = $conn->real_escape_string(trim($_POST['department'] ?? ($user['department'] ?? 'Faculty')));
        $vOn = isset($_POST['is_video_on']) ? intval($_POST['is_video_on']) : 1;
        $aOn = isset($_POST['is_audio_on']) ? intval($_POST['is_audio_on']) : 1;
        $sOn = isset($_POST['is_screen_on']) ? intval($_POST['is_screen_on']) : 0;

        if ($code && $peerId) {
            $conn->query("
                INSERT INTO teacher_meeting_peers (meeting_code, user_code, peer_id, name, department, is_video_on, is_audio_on, is_screen_on, last_seen)
                VALUES ('$code', '$tc', '$peerId', '$pName', '$pDept', $vOn, $aOn, $sOn, NOW())
                ON DUPLICATE KEY UPDATE user_code='$tc', name='$pName', department='$pDept', is_video_on=$vOn, is_audio_on=$aOn, is_screen_on=$sOn, last_seen=NOW()
            ");
            echo json_encode(['success' => true]);
        } else {
            echo json_encode(['success' => false, 'msg' => 'Missing meeting code or peer id']);
        }
        exit;
    }

    // ── WebRTC Signaling: Retrieve active faculty peers ──
    if ($apiAction === 'get_peers') {
        $code = $conn->real_escape_string(trim($_GET['meeting_code'] ?? ''));
        $myPeerId = $conn->real_escape_string(trim($_GET['peer_id'] ?? ''));
        if ($code) {
            // Purge peers inactive for more than 15 seconds
            $conn->query("DELETE FROM teacher_meeting_peers WHERE meeting_code='$code' AND last_seen < (NOW() - INTERVAL 15 SECOND)");

            // Auto-end meeting if no active teachers remain in meeting (after initial 25s grace period)
            $remQ = $conn->query("SELECT COUNT(*) AS c FROM teacher_meeting_peers WHERE meeting_code='$code'");
            $remC = ($remQ) ? intval($remQ->fetch_assoc()['c'] ?? 0) : 0;
            if ($remC === 0) {
                $conn->query("UPDATE teacher_meetings SET status='ended' WHERE meeting_code='$code' AND status='active' AND created_at < (NOW() - INTERVAL 25 SECOND)");
            }

            $mChk = $conn->query("SELECT status FROM teacher_meetings WHERE meeting_code='$code' LIMIT 1");
            $mRow = $mChk ? $mChk->fetch_assoc() : null;
            $isEnded = ($mRow && $mRow['status'] === 'ended');

            $cond = $myPeerId ? "AND peer_id != '$myPeerId'" : "AND user_code != '$tc'";
            $q = $conn->query("SELECT user_code, peer_id, name, department, is_video_on, is_audio_on, is_screen_on 
                               FROM teacher_meeting_peers 
                               WHERE meeting_code='$code' $cond
                               ORDER BY id ASC");
            $peers = [];
            if ($q) {
                while ($r = $q->fetch_assoc()) {
                    // Strictly cast status flags to integer so JavaScript never misinterprets string "0" as truthy!
                    $r['is_video_on'] = intval($r['is_video_on']);
                    $r['is_audio_on'] = intval($r['is_audio_on']);
                    $r['is_screen_on'] = intval($r['is_screen_on']);
                    $peers[] = $r;
                }
            }

            echo json_encode(['success' => true, 'is_ended' => $isEnded, 'peers' => $peers]);
        } else {
            echo json_encode(['success' => false, 'peers' => []]);
        }
        exit;
    }

    // ── WebRTC Signaling: Heartbeat and state synchronization ──
    if ($apiAction === 'peer_heartbeat') {
        $code = $conn->real_escape_string(trim($_POST['meeting_code'] ?? ''));
        $myPeerId = $conn->real_escape_string(trim($_POST['peer_id'] ?? ''));
        if ($code) {
            $sets = ["last_seen=NOW()"];
            if (isset($_POST['is_video_on']))  $sets[] = "is_video_on=" . intval($_POST['is_video_on']);
            if (isset($_POST['is_audio_on']))  $sets[] = "is_audio_on=" . intval($_POST['is_audio_on']);
            if (isset($_POST['is_screen_on'])) $sets[] = "is_screen_on=" . intval($_POST['is_screen_on']);
            $cond = $myPeerId ? "meeting_code='$code' AND peer_id='$myPeerId'" : "meeting_code='$code' AND user_code='$tc'";
            $conn->query("UPDATE teacher_meeting_peers SET " . implode(', ', $sets) . " WHERE $cond");

            // Auto-end meeting if no active teachers remain in meeting (after initial 25s grace period)
            $remQ = $conn->query("SELECT COUNT(*) AS c FROM teacher_meeting_peers WHERE meeting_code='$code'");
            $remC = ($remQ) ? intval($remQ->fetch_assoc()['c'] ?? 0) : 0;
            if ($remC === 0) {
                $conn->query("UPDATE teacher_meetings SET status='ended' WHERE meeting_code='$code' AND status='active' AND created_at < (NOW() - INTERVAL 25 SECOND)");
            }

            $mChk = $conn->query("SELECT status FROM teacher_meetings WHERE meeting_code='$code' LIMIT 1");
            $mRow = $mChk ? $mChk->fetch_assoc() : null;
            $isEnded = ($mRow && $mRow['status'] === 'ended');

            echo json_encode(['success' => true, 'is_ended' => $isEnded]);
        } else {
            echo json_encode(['success' => false]);
        }
        exit;
    }

    // ── WebRTC Signaling: Leave meeting ──
    if ($apiAction === 'leave_meeting') {
        $code = $conn->real_escape_string(trim($_POST['meeting_code'] ?? ''));
        $myPeerId = $conn->real_escape_string(trim($_POST['peer_id'] ?? ''));
        if ($code) {
            $cond = $myPeerId ? "meeting_code='$code' AND peer_id='$myPeerId'" : "meeting_code='$code' AND user_code='$tc'";
            $conn->query("DELETE FROM teacher_meeting_peers WHERE $cond");

            // Auto-end meeting immediately if all teachers have left the session
            $remQ = $conn->query("SELECT COUNT(*) AS c FROM teacher_meeting_peers WHERE meeting_code='$code'");
            $remC = ($remQ) ? intval($remQ->fetch_assoc()['c'] ?? 0) : 0;
            if ($remC === 0) {
                $conn->query("UPDATE teacher_meetings SET status='ended' WHERE meeting_code='$code' AND status='active'");
            }
        }
        echo json_encode(['success' => true]);
        exit;
    }

    // ── Chat: Send text message to faculty meeting room ──
    if ($apiAction === 'send_message') {
        $code = $conn->real_escape_string(trim($_POST['meeting_code'] ?? ''));
        $msg = trim($_POST['message'] ?? '');
        if ($code && $msg) {
            $stmt = $conn->prepare("INSERT INTO teacher_meeting_messages (meeting_code, user_code, sender_name, message, created_at) VALUES (?, ?, ?, ?, NOW())");
            if ($stmt) {
                $stmt->bind_param("ssss", $code, $tc, $displayName, $msg);
                $stmt->execute();
                $stmt->close();
                echo json_encode(['success' => true]);
            } else {
                echo json_encode(['success' => false, 'msg' => 'Could not save message']);
            }
        } else {
            echo json_encode(['success' => false, 'msg' => 'Message is empty']);
        }
        exit;
    }

    // ── Chat: Retrieve messages ──
    if ($apiAction === 'get_messages') {
        $code = $conn->real_escape_string(trim($_GET['meeting_code'] ?? ''));
        $lastId = intval($_GET['last_id'] ?? 0);
        if ($code) {
            $q = $conn->query("SELECT id, user_code, sender_name, message, DATE_FORMAT(created_at, '%l:%i %p') AS msg_time 
                               FROM teacher_meeting_messages 
                               WHERE meeting_code='$code' AND id > $lastId 
                               ORDER BY id ASC LIMIT 60");
            $messages = [];
            if ($q) while ($r = $q->fetch_assoc()) $messages[] = $r;
            echo json_encode(['success' => true, 'messages' => $messages]);
        } else {
            echo json_encode(['success' => false, 'messages' => []]);
        }
        exit;
    }

    // ── WebRTC: Dynamic STUN / TURN ICE Servers ──
    if ($apiAction === 'get_ice_servers') {
        $ice = cenlearn_get_live_ice_servers();
        echo json_encode(['success' => true, 'iceServers' => $ice]);
        exit;
    }

    echo json_encode(['success' => false, 'msg' => 'Unknown API action']);
    exit;
}

// ── Check if currently joining/entering a meeting room ──
$currentRoomCode = (!isset($_GET['ended']) && !isset($_GET['invalid'])) ? trim($_GET['code'] ?? ($_GET['room'] ?? '')) : '';
$activeMeeting = null;

if (!empty($currentRoomCode)) {
    $escCode = $conn->real_escape_string($currentRoomCode);
    $q = $conn->query("SELECT * FROM teacher_meetings WHERE meeting_code='$escCode' AND status IN ('active','scheduled') LIMIT 1");
    if ($q && $q->num_rows > 0) {
        $activeMeeting = $q->fetch_assoc();
        if ($activeMeeting['status'] === 'scheduled') {
            if ($isDeptHead || strcasecmp($activeMeeting['host_teacher_code'] ?? '', $tc) === 0) {
                $conn->query("UPDATE teacher_meetings SET status='active' WHERE id=" . intval($activeMeeting['id']));
                $activeMeeting['status'] = 'active';
            } else {
                header("Location: " . cenlearn_base_url() . "/meeting_room?notstarted=" . urlencode($currentRoomCode));
                exit;
            }
        }
    } else {
        $endedQ = $conn->query("SELECT * FROM teacher_meetings WHERE meeting_code='$escCode' AND status='ended' LIMIT 1");
        if ($endedQ && $endedQ->num_rows > 0) {
            header("Location: " . cenlearn_base_url() . "/meeting_room?ended=" . urlencode($currentRoomCode));
            exit;
        } else {
            if (!$isDeptHead) {
                header("Location: " . cenlearn_base_url() . "/meeting_room?notfound=" . urlencode($currentRoomCode));
                exit;
            }
            if (!preg_match('/^\d{6}$/', $currentRoomCode)) {
                header("Location: " . cenlearn_base_url() . "/meeting_room?invalid=1");
                exit;
            }
            $conn->query("DELETE FROM teacher_meetings WHERE meeting_code='$escCode' AND status='ended'");
            $autoTitle = 'Faculty Room (' . htmlspecialchars($currentRoomCode) . ')';
            $autoDept = $user['department'] ?? 'General Faculty';
            $stmt = $conn->prepare("INSERT INTO teacher_meetings (meeting_code, title, host_teacher_code, host_name, department, status, created_at) VALUES (?, ?, ?, ?, ?, 'active', NOW())");
            if ($stmt) {
                $stmt->bind_param("sssss", $escCode, $autoTitle, $tc, $displayName, $autoDept);
                $stmt->execute();
                $stmt->close();
            }
            $activeMeeting = [
                'meeting_code' => $currentRoomCode,
                'title' => $autoTitle,
                'host_teacher_code' => $tc,
                'host_name' => $displayName,
                'department' => $autoDept,
                'status' => 'active'
            ];
        }
    }
}

// ── Query Teachers for Schedule Invitation Selector ──
$allTeachers = [];
$tQ = $conn->query("
    SELECT user_code, first_name, last_name, department, user_group 
    FROM users 
    WHERE user_group IN ('TEACHER', 'ADMIN', 'HEAD', 'DEPT_HEAD')
      AND user_group != 'SUPERADMIN'
      AND user_code != '$tc'
      AND is_active = 1
    ORDER BY first_name ASC, last_name ASC
");
if ($tQ) {
    while ($tr = $tQ->fetch_assoc()) $allTeachers[] = $tr;
}

// ── Query Meetings for Hub View ──
$liveMeetings = [];
$scheduledMeetings = [];
$recentMeetings = [];

// Auto-end active meetings if no teachers remain connected (grace period 25s)
@$conn->query("
    UPDATE teacher_meetings tm 
    SET tm.status = 'ended' 
    WHERE tm.status = 'active' 
      AND tm.created_at < (NOW() - INTERVAL 25 SECOND) 
      AND NOT EXISTS (
          SELECT 1 FROM teacher_meeting_peers tmp 
          WHERE tmp.meeting_code = tm.meeting_code 
            AND tmp.last_seen >= (NOW() - INTERVAL 15 SECOND)
      )
");

$liveQ = $conn->query("SELECT * FROM teacher_meetings WHERE status='active' ORDER BY created_at DESC LIMIT 20");
if ($liveQ) while ($m = $liveQ->fetch_assoc()) $liveMeetings[] = $m;

$schedQ = $conn->query("SELECT * FROM teacher_meetings WHERE status='scheduled' ORDER BY scheduled_at ASC LIMIT 20");
if ($schedQ) while ($m = $schedQ->fetch_assoc()) $scheduledMeetings[] = $m;

$hasMyScheduled = false;
$myScheduledInfo = null;
foreach ($scheduledMeetings as $sm) {
    if (strcasecmp($sm['host_teacher_code'] ?? '', $tc) === 0) {
        $hasMyScheduled = true;
        $myScheduledInfo = $sm;
        break;
    }
}

$pastQ = $conn->query("SELECT * FROM teacher_meetings WHERE status='ended' ORDER BY created_at DESC LIMIT 10");
if ($pastQ) while ($m = $pastQ->fetch_assoc()) $recentMeetings[] = $m;
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <title>CenLearn — <?php echo $activeMeeting ? htmlspecialchars($activeMeeting['title']) : 'Teacher Meeting Room'; ?></title>
  <link rel="stylesheet" href="<?php echo cenlearn_base_url(); ?>/bower_components/bootstrap/dist/css/bootstrap.min.css">
  <link rel="stylesheet" href="<?php echo cenlearn_base_url(); ?>/bower_components/font-awesome/css/font-awesome.min.css">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="<?php echo cenlearn_base_url(); ?>/dist/css/cenlearn.css">
  <link rel="stylesheet" href="<?php echo cenlearn_base_url(); ?>/dist/css/cenlearn-teacher-ui.css?v=2.8">

  <style>
    /* ══════════════════════════════════════════════════════════════════════
       GLOBAL & RESET
    ══════════════════════════════════════════════════════════════════════ */
    *, *::before, *::after { box-sizing: border-box; }
    html, body { margin: 0; padding: 0; }

    /* ══════════════════════════════════════════════════════════════════════
       IN-CALL MEETING STYLES (TRUE FULL-SCREEN HD STAGE — NO CLUTTER TOPBAR)
    ══════════════════════════════════════════════════════════════════════ */
    body.in-call {
      background: #0a0f1e !important;
      overflow: hidden !important;
      font-family: 'Inter', sans-serif !important;
      color: #f1f5f9;
    }

    /* Floating Meeting Code Pill for Teachers to Join & Copy (Top-Left) */
    .floating-meeting-code {
      position: fixed;
      top: 14px;
      left: 18px;
      z-index: 1000;
      background: rgba(15, 23, 42, 0.88);
      backdrop-filter: blur(14px);
      border: 1px solid rgba(56, 189, 248, 0.35);
      color: #38bdf8;
      padding: 6px 14px;
      border-radius: 99px;
      font-size: 13px;
      font-weight: 700;
      display: inline-flex;
      align-items: center;
      gap: 8px;
      cursor: pointer;
      box-shadow: 0 4px 18px rgba(0,0,0,0.5);
      transition: all 0.2s cubic-bezier(0.4, 0, 0.2, 1);
      font-family: 'Inter', sans-serif;
    }
    .floating-meeting-code:hover {
      background: rgba(56, 189, 248, 0.2);
      border-color: #38bdf8;
      color: #fff;
      transform: translateY(-1px);
      box-shadow: 0 6px 22px rgba(56, 189, 248, 0.35);
    }
    .floating-meeting-code .code-num {
      font-family: monospace;
      font-size: 14px;
      letter-spacing: 1px;
      color: #fff;
    }
    .floating-meeting-code .code-copy-btn {
      font-size: 11px;
      color: #94a3b8;
      background: rgba(255,255,255,0.08);
      padding: 2px 7px;
      border-radius: 6px;
    }

    /* Main In-Call Container */
    .lc-main {
      position: fixed; top: 0; left: 0; right: 0; bottom: 0;
      background: #0a0f1e; overflow: hidden;
      display: flex; flex-direction: column;
    }

    /* Video Grid (Full Viewport Stage — Edge-to-Edge HD Tiles) */
    #videoGrid {
      position: fixed; top: 0; left: 0; right: 0; bottom: 56px;
      gap: 12px; padding: 14px; overflow: hidden;
      display: grid; align-content: center; justify-content: center;
      transition: all .25s ease-out;
      margin: 0 auto; width: 100%;
    }

    /* Screen Share Mode */
    #videoGrid.screen-mode {
      display: flex !important;
      flex-direction: row !important;
      gap: 10px !important;
      padding: 12px !important;
      align-items: stretch !important;
      justify-content: stretch !important;
    }
    .screen-stage-wrap {
      flex: 1 1 76%; height: 100%; display: flex; flex-direction: column;
      position: relative; min-width: 300px;
    }
    .screen-stage-wrap .video-tile.screen-tile {
      width: 100% !important; height: 100% !important;
      border-color: #10b981 !important; border-radius: 14px;
      box-shadow: 0 8px 30px rgba(0,0,0,.6); flex: 1;
    }
    .screen-stage-wrap video {
      object-fit: contain !important; background: #050811 !important;
      transform: none !important; -webkit-transform: none !important;
    }
    .screen-students-wrap {
      flex: 0 0 240px; height: 100%; overflow-y: auto;
      display: flex; flex-direction: column; gap: 10px;
    }
    .screen-students-wrap .video-tile {
      width: 100% !important; height: auto !important;
      aspect-ratio: 16/9 !important; flex-shrink: 0;
    }
    .screen-badge {
      position: absolute; top: 10px; left: 12px; z-index: 5;
      background: rgba(16,185,129,.9); color: #fff;
      padding: 4px 10px; border-radius: 99px; font-size: 11px; font-weight: 700;
      display: flex; align-items: center; gap: 6px; backdrop-filter: blur(6px);
    }
    .screen-stop-btn {
      position: absolute; top: 10px; right: 12px; z-index: 5;
      background: rgba(239,68,68,.9); color: #fff;
      padding: 4px 11px; border-radius: 99px; font-size: 11px; font-weight: 700;
      border: none; cursor: pointer; display: flex; align-items: center; gap: 5px;
      backdrop-filter: blur(6px); transition: background .15s;
    }
    .screen-stop-btn:hover { background: #ef4444; }

    /* Video Tile */
    .video-tile {
      position: relative;
      background: #0b1120;
      border-radius: 14px;
      overflow: hidden;
      min-height: 0;
      border: 2px solid rgba(255, 255, 255, 0.08);
      width: 100%;
      height: 100%;
      aspect-ratio: 16 / 9;
      max-height: 100%;
      display: flex;
      align-items: center;
      justify-content: center;
      transform: scale(1);
      opacity: 1;
      touch-action: manipulation;
      transition: width 0.3s cubic-bezier(0.4, 0, 0.2, 1),
                  height 0.3s cubic-bezier(0.4, 0, 0.2, 1),
                  transform 0.3s cubic-bezier(0.4, 0, 0.2, 1),
                  opacity 0.3s cubic-bezier(0.4, 0, 0.2, 1),
                  border-color .2s,
                  box-shadow .2s;
    }
    .video-tile.tile-entering { transform: scale(0.65); opacity: 0; }
    .video-tile.tile-leaving { transform: scale(0.65); opacity: 0; pointer-events: none; }

    /* Crystal-Clear HD Video Rendering & Natural Selfie Mirror Perspective */
    .video-tile video {
      position: absolute; inset: 0; width: 100%; height: 100%;
      object-fit: cover; object-position: center center;
      display: block;
      transform: translateZ(0);
      -webkit-transform: translateZ(0);
      backface-visibility: hidden; -webkit-backface-visibility: hidden;
      will-change: transform;
      background: #060a12;
      image-rendering: -webkit-optimize-contrast;
      image-rendering: high-quality;
      transition: opacity 0.25s cubic-bezier(0.4, 0, 0.2, 1);
    }
    #localVideo {
      transform: scaleX(-1) translateZ(0) !important;
      -webkit-transform: scaleX(-1) translateZ(0) !important;
    }
    .video-tile.screen-tile video,
    .screen-stage-wrap video {
      transform: none !important;
      -webkit-transform: none !important;
      object-fit: contain !important;
    }

    /* Highly Accurate Speaking Indicator (Cyan Glowing Border & Pulse) */
    .video-tile.speaking {
      border-color: #06b6d4 !important;
      box-shadow: 0 0 0 3px #06b6d4, 0 0 24px rgba(6, 182, 212, 0.55) !important;
    }
    .video-tile.speaking .tile-avatar .av-ring {
      box-shadow: 0 0 0 3px #06b6d4, 0 0 20px rgba(6, 182, 212, 0.6) !important;
    }
    .tile-speaking-wave {
      display: none; align-items: center; gap: 2px; height: 12px; margin-left: 5px;
    }
    .video-tile.speaking .tile-speaking-wave { display: inline-flex; }
    .tile-speaking-wave span {
      display: inline-block; width: 2.5px; background: #22d3ee; border-radius: 2px;
      animation: speakAnim 0.65s ease-in-out infinite alternate;
    }
    .tile-speaking-wave span:nth-child(1) { height: 4px; animation-delay: 0.1s; }
    .tile-speaking-wave span:nth-child(2) { height: 11px; animation-delay: 0.25s; }
    .tile-speaking-wave span:nth-child(3) { height: 6px; animation-delay: 0.4s; }
    @keyframes speakAnim { 0% { height: 3px; opacity: .5; } 100% { height: 11px; opacity: 1; } }

    /* Camera Off HD Avatar Overlay */
    .tile-avatar {
      position: absolute; inset: 0; display: none; flex-direction: column;
      align-items: center; justify-content: center; gap: 10px;
      background: radial-gradient(circle at center, #1e293b 0%, #0a0f1d 100%);
      z-index: 5;
      border-radius: inherit;
      transition: opacity 0.25s cubic-bezier(0.4, 0, 0.2, 1);
    }
    .video-tile.cam-off-state .tile-avatar { display: flex !important; }
    .video-tile.cam-off-state video { display: none !important; opacity: 0; pointer-events: none; }
    .tile-avatar .av-ring {
      width: 72px; height: 72px; border-radius: 50%;
      background: linear-gradient(135deg, #10b981, #059669);
      display: flex; align-items: center; justify-content: center;
      font-size: 26px; font-weight: 800; color: #fff;
      box-shadow: 0 6px 22px rgba(16,185,129,.45);
      transition: box-shadow 0.2s ease;
    }
    .tile-avatar .av-name {
      font-size: 13px; font-weight: 700; color: rgba(255,255,255,.85);
      max-width: 80%; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
    }
    .tile-avatar .av-camoff {
      font-size: 11px; font-weight: 700; color: #fecaca;
      background: rgba(185, 28, 28, 0.65); padding: 3px 11px; border-radius: 99px;
      border: 1px solid rgba(239, 68, 68, 0.4);
    }

    /* Dynamic Scaling for Multi-Teacher Performance (Up to 50 Teachers) */
    .video-tile.tile-lg { border-radius: 14px; }
    .video-tile.tile-md { border-radius: 10px; }
    .video-tile.tile-md .tile-avatar .av-ring { width: 48px; height: 48px; font-size: 17px; }
    .video-tile.tile-md .tile-label { font-size: 10.5px; padding: 2px 7px; bottom: 6px; left: 6px; }

    .video-tile.tile-sm { border-radius: 8px; }
    .video-tile.tile-sm .tile-avatar .av-ring { width: 36px; height: 36px; font-size: 13px; }
    .video-tile.tile-sm .tile-avatar .av-name { font-size: 9.5px; }
    .video-tile.tile-sm .tile-label { font-size: 9px; padding: 2px 5px; bottom: 4px; left: 4px; }
    .video-tile.tile-sm .tile-mic-off { font-size: 8px; padding: 2px 5px; bottom: 4px; right: 4px; }

    /* Tile Badges & Labels */
    .tile-label {
      position: absolute; bottom: 8px; left: 8px; z-index: 6;
      background: rgba(0,0,0,.68); color: #fff; padding: 3px 10px;
      border-radius: 99px; font-size: 11px; font-weight: 600;
      backdrop-filter: blur(5px); display: flex; align-items: center; gap: 5px;
    }
    .tile-mic-off {
      position: absolute; bottom: 8px; right: 8px; z-index: 6;
      background: rgba(239,68,68,.9); color: #fff; padding: 2px 7px;
      border-radius: 99px; font-size: 9px; font-weight: 700;
      display: none; align-items: center; gap: 3px; backdrop-filter: blur(4px);
    }
    .tile-mic-off.show { display: flex; }

    /* Controls Dock Bar (56px fixed bottom) */
    #lcControls {
      display: none; position: fixed; bottom: 0; left: 0; right: 0;
      height: 56px; background: rgba(10, 15, 30, .98);
      border-top: 1px solid rgba(255, 255, 255, .08);
      backdrop-filter: blur(14px); z-index: 99999 !important;
    }
    #lcControls.show { display: flex; align-items: center; justify-content: center; }
    .ctrl-btns-wrap {
      display: flex; align-items: center; gap: 10px; justify-content: center; padding: 0 8px;
    }
    .ctrl-btn {
      display: inline-flex; align-items: center; justify-content: center;
      width: 40px; height: 40px; min-width: 40px; border-radius: 50%;
      background: rgba(255,255,255,.08); border: 1px solid rgba(255,255,255,.12);
      cursor: pointer; color: #cbd5e1; font-size: 14.5px;
      transition: all .18s cubic-bezier(0.4, 0, 0.2, 1);
      flex-shrink: 0; padding: 0;
    }
    .ctrl-btn:hover {
      background: rgba(255,255,255,.16); transform: scale(1.08); color: #fff;
      box-shadow: 0 4px 14px rgba(0,0,0,.4);
    }
    .ctrl-btn:active { transform: scale(0.95); }
    .ctrl-btn.on {
      background: rgba(16,185,129,.2); border-color: #10b981; color: #10b981;
      box-shadow: 0 0 12px rgba(16,185,129,.25);
    }
    .ctrl-btn.on:hover { background: rgba(16,185,129,.32); color: #fff; }
    .ctrl-btn.danger-off {
      background: rgba(239,68,68,.2); border-color: #ef4444; color: #ef4444;
    }
    .ctrl-btn.end {
      background: rgba(239,68,68,.18); border-color: rgba(239,68,68,.5); color: #ef4444;
      width: 46px; border-radius: 20px;
    }
    .ctrl-btn.end:hover {
      background: #ef4444; border-color: #ef4444; color: #fff;
      box-shadow: 0 4px 16px rgba(239,68,68,.5);
    }

    /* Buttons inside drawer & general */
    .btn-lc {
      display: inline-flex; align-items: center; gap: 6px;
      padding: 7px 14px; border-radius: 8px; font-size: 12px; font-weight: 700;
      border: none; cursor: pointer; transition: opacity .15s, transform .1s;
      white-space: nowrap; text-decoration: none;
    }
    .btn-lc:hover { opacity: .88; transform: translateY(-1px); }
    .btn-lc.accent { background: linear-gradient(135deg, #10b981, #059669); color: #fff; }
    .btn-lc.red    { background: linear-gradient(135deg, #ef4444, #dc2626); color: #fff; }
    .btn-lc.ghost  { background: rgba(255,255,255,.08); color: #94a3b8; border: 1px solid rgba(255,255,255,.12); }
    .btn-lc.ghost:hover { background: rgba(255,255,255,.14); color: #fff; }
    .btn-lc.sm     { padding: 5px 11px; font-size: 11px; }

    /* Slide-out Chat & Roster Drawer */
    .lc-chat-drawer {
      position: fixed; top: 0; right: 0; bottom: 56px;
      width: 360px; max-width: 92vw;
      background: rgba(15, 23, 42, 0.96);
      backdrop-filter: blur(24px);
      border-left: 1px solid rgba(255, 255, 255, 0.12);
      box-shadow: -10px 0 35px rgba(0, 0, 0, 0.6);
      z-index: 250;
      transform: translateX(100%);
      transition: transform 0.28s cubic-bezier(0.16, 1, 0.3, 1);
      display: flex; flex-direction: column;
      border-bottom-left-radius: 16px;
      overflow: hidden;
    }
    .lc-chat-drawer.open { transform: translateX(0); }
    .lc-chat-header {
      padding: 14px 18px; background: rgba(30, 41, 59, 0.7);
      border-bottom: 1px solid rgba(255, 255, 255, 0.08);
      display: flex; align-items: center; justify-content: space-between;
    }
    .lc-chat-header-title {
      display: flex; align-items: center; gap: 8px; font-size: 14px; font-weight: 700; color: #f8fafc;
    }
    .lc-chat-close-btn {
      background: transparent; border: none; color: #94a3b8; font-size: 18px;
      cursor: pointer; padding: 2px 6px; border-radius: 6px;
    }
    .lc-chat-close-btn:hover { background: rgba(255,255,255,.1); color: #fff; }
    .lc-chat-banner {
      padding: 8px 14px; background: rgba(16,185,129,.1);
      border-bottom: 1px solid rgba(16,185,129,.2);
      color: #6ee7b7; font-size: 11px; display: flex; align-items: center; gap: 6px;
    }
    .lc-chat-messages {
      flex: 1; overflow-y: auto; padding: 14px;
      display: flex; flex-direction: column; gap: 10px; scroll-behavior: smooth;
    }
    .lc-chat-empty {
      display: flex; flex-direction: column; align-items: center; justify-content: center;
      text-align: center; height: 100%; color: #64748b; padding: 20px;
    }
    .lc-chat-empty-icon { font-size: 38px; color: #334155; margin-bottom: 8px; }
    .lc-chat-empty h4 { font-size: 13.5px; font-weight: 700; color: #94a3b8; margin: 0 0 4px; }
    .lc-chat-empty p { font-size: 11.5px; color: #64748b; margin: 0; }
    .lc-msg-row { display: flex; flex-direction: column; max-width: 86%; animation: msgPop 0.2s ease-out; }
    @keyframes msgPop { from { opacity:0; transform:translateY(6px); } to { opacity:1; transform:translateY(0); } }
    .lc-msg-row.self { align-self: flex-end; align-items: flex-end; }
    .lc-msg-row.other { align-self: flex-start; align-items: flex-start; }
    .lc-msg-sender { font-size: 10.5px; font-weight: 700; color: #94a3b8; margin-bottom: 2px; }
    .lc-msg-bubble {
      padding: 8px 12px; font-size: 12.5px; line-height: 1.4; word-break: break-word; white-space: pre-wrap;
    }
    .lc-msg-row.self .lc-msg-bubble {
      background: linear-gradient(135deg, #059669, #047857); color: #fff;
      border-radius: 14px 14px 2px 14px; box-shadow: 0 2px 8px rgba(5,150,105,.3);
    }
    .lc-msg-row.other .lc-msg-bubble {
      background: rgba(30, 41, 59, 0.95); border: 1px solid rgba(255,255,255,.08); color: #f1f5f9;
      border-radius: 14px 14px 14px 2px;
    }
    .lc-msg-time { font-size: 9px; color: #64748b; margin-top: 2px; }
    .lc-chat-footer {
      padding: 10px 12px; background: rgba(30, 41, 59, 0.7);
      border-top: 1px solid rgba(255, 255, 255, 0.08);
    }
    .lc-chat-input-wrap {
      flex: 1; background: rgba(15, 23, 42, 0.8);
      border: 1px solid rgba(255, 255, 255, 0.14); border-radius: 20px;
      display: flex; align-items: center; padding: 4px 10px;
    }
    .lc-chat-input-wrap textarea {
      flex: 1; background: transparent; border: none; outline: none;
      color: #f8fafc; font-size: 12.5px; resize: none; max-height: 80px;
      line-height: 1.3; padding: 3px 0; font-family: inherit;
    }
    .lc-chat-send-btn {
      width: 34px; height: 34px; border-radius: 50%;
      background: linear-gradient(135deg, #10b981, #059669);
      border: none; color: #fff; display: flex; align-items: center; justify-content: center;
      font-size: 13px; cursor: pointer; flex-shrink: 0;
      box-shadow: 0 2px 8px rgba(16,185,129,.4); transition: transform .15s;
    }
    .lc-chat-send-btn:hover { transform: scale(1.08); }

    /* Roster Items inside Drawer */
    .roster-card {
      display: flex; align-items: center; justify-content: space-between;
      padding: 9px 12px; background: rgba(30,41,59,.6); border-radius: 10px;
      border: 1px solid rgba(255,255,255,.05);
    }
    .roster-card-left { display: flex; align-items: center; gap: 9px; }
    .roster-av {
      width: 32px; height: 32px; border-radius: 50%;
      background: linear-gradient(135deg, #10b981, #059669);
      display: flex; align-items: center; justify-content: center;
      font-size: 12px; font-weight: 800; color: #fff; flex-shrink: 0;
    }
    .roster-name { font-size: 12px; font-weight: 700; color: #f1f5f9; }
    .roster-dept { font-size: 10px; color: #94a3b8; }
    .roster-card-right { display: flex; align-items: center; gap: 8px; font-size: 13px; }

    /* Toast notification */
    #lcToast {
      position: fixed; bottom: 76px; left: 50%; transform: translateX(-50%) translateY(16px);
      padding: 9px 20px; border-radius: 10px; font-size: 12.5px; font-weight: 600;
      color: #fff; z-index: 999999; opacity: 0; pointer-events: none;
      transition: opacity .25s, transform .25s; box-shadow: 0 4px 20px rgba(0,0,0,.5);
    }
    #lcToast.show { opacity: 1; transform: translateX(-50%) translateY(0); }
    #lcToast.green { background: rgba(16,185,129,.95); }
    #lcToast.red   { background: rgba(239,68,68,.95); }

    /* ══════════════════════════════════════════════════════════════════════
       MEETING HUB STYLES (WHEN NOT IN ACTIVE CALL)
    ══════════════════════════════════════════════════════════════════════ */
    body:not(.in-call) {
      font-family: 'Inter', sans-serif;
      background: #f0f4f8;
      color: #1e293b;
    }
    .td-sidebar {
      position: fixed; top: 0; left: 0; width: 240px; height: 100vh;
      background: linear-gradient(180deg,#0a1f0f 0%,#0d3320 55%,#065f46 100%);
      display: flex; flex-direction: column; z-index: 200;
      transition: transform .25s cubic-bezier(.4,0,.2,1); transform: translateX(-240px);
    }
    .td-sidebar.open { transform: translateX(0); }
    @media(min-width: 901px) { .td-sidebar { transform: translateX(0); } }
    .sb-brand { padding: 18px 18px 14px; border-bottom: 1px solid rgba(255,255,255,.08); }
    .sb-logo {
      width: 34px; height: 34px; border-radius: 8px;
      background: linear-gradient(135deg,#10b981,#059669);
      display: inline-flex; align-items: center; justify-content: center;
      margin-bottom: 6px; box-shadow: 0 3px 10px rgba(16,185,129,.35);
    }
    .sb-logo i { color: #fff; font-size: 15px; }
    .sb-brand h2 { color: #fff; font-size: 16px; font-weight: 800; margin: 0; }
    .sb-brand h2 span { color: #34d399; }
    .sb-brand p { color: rgba(255,255,255,.35); font-size: 9.5px; margin: 2px 0 0; }
    .sb-nav { flex: 1; padding: 10px 0; overflow-y: auto; }
    .sb-section { padding: 8px 18px 4px; font-size: 9px; font-weight: 700; color: rgba(255,255,255,.25); letter-spacing: 1.4px; text-transform: uppercase; }
    .sb-nav ul { list-style: none; margin: 0; padding: 0; }
    .sb-nav li a {
      display: flex; align-items: center; gap: 10px; padding: 9px 18px;
      color: rgba(255,255,255,.6); text-decoration: none; font-size: 12.5px;
      font-weight: 500; transition: all .18s; border-left: 3px solid transparent;
    }
    .sb-nav li a:hover { background: rgba(255,255,255,.07); color: #fff; }
    .sb-nav li.active a { background: rgba(52,211,153,.12); color: #fff; border-left-color: #34d399; }
    .sb-nav li a i { width: 17px; text-align: center; font-size: 14px; }
    .sb-footer { padding: 12px 18px; border-top: 1px solid rgba(255,255,255,.07); }
    .sb-user { display: flex; align-items: center; gap: 10px; margin-bottom: 8px; }
    .sb-av {
      width: 32px; height: 32px; border-radius: 8px;
      background: linear-gradient(135deg,#10b981,#059669);
      display: flex; align-items: center; justify-content: center;
      font-size: 12px; font-weight: 800; color: #fff; flex-shrink: 0;
    }
    .sb-meta strong { display: block; color: #fff; font-size: 11.5px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 140px; }
    .sb-meta span { color: rgba(255,255,255,.4); font-size: 9.5px; }
    .sb-out {
      display: flex; align-items: center; justify-content: center; gap: 6px; padding: 7px;
      width: 100%; background: rgba(255,255,255,.07); color: rgba(255,255,255,.6);
      border: 1px solid rgba(255,255,255,.1); border-radius: 6px; font-size: 11.5px;
      font-weight: 500; text-decoration: none; transition: background .2s;
    }
    .sb-out:hover { background: rgba(255,255,255,.13); color: #fff; }

    .td-main { margin-left: 0; min-height: 100vh; display: flex; flex-direction: column; }
    @media(min-width: 901px) { .td-main { margin-left: 240px; } }
    .td-topbar {
      background: #fff; padding: 8px 18px; min-height: 52px;
      display: flex; align-items: center; justify-content: space-between;
      border-bottom: 1px solid #e2e8f0; position: sticky; top: 0; z-index: 50;
      box-shadow: 0 1px 4px rgba(0,0,0,.04); flex-wrap: wrap; gap: 8px;
    }
    .td-topbar-title h3 { font-size: 15px; font-weight: 700; color: #0f172a; margin: 0; }
    .td-topbar-title p { font-size: 11px; color: #64748b; margin: 0; }
    .td-content { padding: 18px 20px 40px; flex: 1; }

    .fm-hero {
      background: linear-gradient(135deg,#064e3b 0%,#065f46 45%,#047857 100%);
      border-radius: 14px; padding: 24px 28px; color: #fff; margin-bottom: 22px;
      position: relative; overflow: hidden; box-shadow: 0 4px 20px rgba(6,78,59,.15);
    }
    .fm-hero-bg { position: absolute; right: -20px; bottom: -30px; opacity: .08; font-size: 180px; pointer-events: none; }
    .fm-hero-badge {
      display: inline-flex; align-items: center; gap: 6px;
      background: rgba(255,255,255,.18); border: 1px solid rgba(255,255,255,.25);
      padding: 4px 12px; border-radius: 99px; font-size: 11px; font-weight: 600;
      margin-bottom: 12px; text-transform: uppercase; letter-spacing: .5px;
    }
    .fm-hero h2 { font-size: 22px; font-weight: 800; margin: 0 0 6px; }
    .fm-hero p { font-size: 13px; color: rgba(255,255,255,.85); max-width: 620px; margin: 0 0 18px; line-height: 1.5; }
    .fm-hero-actions { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; }
    .btn-fm-primary {
      background: #10b981; color: #fff; border: none; border-radius: 8px;
      padding: 9px 18px; font-size: 12.5px; font-weight: 700;
      display: inline-flex; align-items: center; gap: 8px; cursor: pointer;
      box-shadow: 0 3px 12px rgba(16,185,129,.35); text-decoration: none;
    }
    .btn-fm-primary:hover { background: #059669; color: #fff; }
    .btn-fm-outline {
      background: rgba(255,255,255,.12); color: #fff; border: 1px solid rgba(255,255,255,.3);
      border-radius: 8px; padding: 9px 16px; font-size: 12.5px; font-weight: 600;
      display: inline-flex; align-items: center; gap: 8px; cursor: pointer; text-decoration: none;
    }
    .btn-fm-outline:hover { background: rgba(255,255,255,.22); color: #fff; }
    .fm-join-box {
      display: flex; align-items: center; background: #fff; border-radius: 8px;
      padding: 3px; box-shadow: 0 2px 8px rgba(0,0,0,.08); margin-left: auto;
    }
    .fm-join-input {
      border: none; padding: 7px 12px; font-size: 12px; font-family: monospace;
      letter-spacing: .8px; color: #0f172a; outline: none; width: 150px; text-transform: uppercase;
    }
    .fm-join-btn {
      background: #0f766e; color: #fff; border: none; border-radius: 6px;
      padding: 7px 14px; font-size: 11.5px; font-weight: 700; cursor: pointer;
    }
    .fm-join-btn:hover { background: #115e59; }

    .fm-privacy-notice {
      background: #ecfdf5; border: 1px solid #a7f3d0; border-radius: 10px;
      padding: 12px 16px; display: flex; align-items: center; gap: 12px;
      margin-bottom: 18px; font-size: 12px; color: #065f46;
    }
    .fm-privacy-notice i { font-size: 18px; color: #059669; flex-shrink: 0; }

    .fm-section-title {
      font-size: 14px; font-weight: 800; color: #0f172a; margin: 20px 0 12px;
      display: flex; align-items: center; justify-content: space-between;
    }
    .fm-card-grid { display: grid; grid-template-columns: repeat(auto-fill,minmax(310px,1fr)); gap: 14px; }
    .fm-card {
      background: #fff; border-radius: 12px; border: 1px solid #e2e8f0;
      padding: 16px; box-shadow: 0 1px 3px rgba(0,0,0,.03);
      position: relative; display: flex; flex-direction: column; transition: transform .2s, box-shadow .2s;
    }
    .fm-card:hover { box-shadow: 0 4px 14px rgba(0,0,0,.06); transform: translateY(-1px); }
    .fm-card-top { display: flex; align-items: flex-start; justify-content: space-between; gap: 8px; margin-bottom: 10px; }
    .fm-live-pill {
      display: inline-flex; align-items: center; gap: 6px; background: #fef2f2;
      color: #dc2626; border: 1px solid #fecaca; padding: 2px 9px;
      border-radius: 99px; font-size: 10px; font-weight: 700;
    }
    .fm-live-dot { width: 7px; height: 7px; border-radius: 50%; background: #ef4444; animation: pulseLive 1.4s infinite; }
    @keyframes pulseLive { 0%{opacity:1;transform:scale(1);} 50%{opacity:.4;transform:scale(1.2);} 100%{opacity:1;transform:scale(1);} }
    .fm-sched-pill {
      display: inline-flex; align-items: center; gap: 5px; background: #f0fdf4;
      color: #166534; border: 1px solid #bbf7d0; padding: 2px 9px;
      border-radius: 99px; font-size: 10px; font-weight: 700;
    }
    .fm-card-code { font-family: monospace; font-size: 11px; background: #f1f5f9; color: #475569; padding: 3px 7px; border-radius: 6px; font-weight: 600; }
    .fm-card-title { font-size: 14px; font-weight: 700; color: #0f172a; margin: 0 0 6px; line-height: 1.3; }
    .fm-card-desc { font-size: 11.5px; color: #64748b; margin: 0 0 12px; line-height: 1.4; flex: 1; }
    .fm-card-meta {
      display: flex; align-items: center; gap: 12px; font-size: 11px; color: #64748b;
      margin-bottom: 14px; padding-top: 10px; border-top: 1px solid #f1f5f9; flex-wrap: wrap;
    }
    .fm-card-meta span { display: inline-flex; align-items: center; gap: 4px; }
    .fm-card-actions { display: flex; align-items: center; gap: 8px; margin-top: auto; }
    .btn-join-room {
      flex: 1; background: linear-gradient(135deg,#10b981,#059669); color: #fff;
      border: none; border-radius: 8px; padding: 8px 14px; font-size: 11.5px;
      font-weight: 700; text-align: center; text-decoration: none;
      display: inline-flex; align-items: center; justify-content: center; gap: 6px; cursor: pointer;
    }
    .btn-join-room:hover { color: #fff; opacity: .9; }
    .fm-empty {
      background: #fff; border-radius: 12px; border: 1px dashed #cbd5e1;
      padding: 36px 20px; text-align: center; color: #64748b;
    }
    .fm-empty i { font-size: 36px; color: #cbd5e1; margin-bottom: 10px; display: block; }
    .fm-empty h4 { font-size: 13.5px; font-weight: 700; color: #334155; margin: 0 0 4px; }
    .fm-empty p { font-size: 12px; margin: 0; }
  </style>
</head>

<?php if($activeMeeting): ?>
<!-- ════════════════════════════════════════════════════════════════════════ -->
<!-- IN-CALL STANDALONE VIEW (EDGE-TO-EDGE HD VIDEO — 0 MEDIAPIPE FACE AI)    -->
<!-- ════════════════════════════════════════════════════════════════════════ -->
<body class="tch-ui in-call">

  <div id="lcToast"></div>

  <!-- Floating Meeting Code Pill for Teachers to Join & Copy (Top-Left) -->
  <div class="floating-meeting-code" onclick="copyMeetingCode('<?php echo htmlspecialchars($activeMeeting['meeting_code']); ?>')" title="Click to copy 6-digit meeting code">
    <i class="fa fa-key"></i>
    <span class="code-num"><?php echo htmlspecialchars($activeMeeting['meeting_code']); ?></span>
    <span class="code-copy-btn"><i class="fa fa-clone"></i> Copy Code</span>
  </div>

  <!-- In-Call Main Area (Full Viewport Height) -->
  <div class="lc-main" id="lcMain">

    <!-- Video Grid (Supports up to 50 Teachers Smoothly with HD Video) -->
    <div id="videoGrid" class="in-call">
      <!-- Local Teacher Video Tile -->
      <div class="video-tile" id="localTile" data-peer="<?php echo htmlspecialchars($tc); ?>">
        <video id="localVideo" autoplay playsinline muted></video>
        <div class="tile-avatar" id="localAvatar">
          <div class="av-ring"><?php echo htmlspecialchars($initials); ?></div>
          <div class="av-name"><?php echo htmlspecialchars($displayName); ?> (You)</div>
          <div class="av-camoff"><i class="fa fa-video-camera"></i> Camera Off</div>
        </div>
        <div class="tile-label">
          <span class="user-name"><?php echo htmlspecialchars($displayName); ?> (You)</span>
          <span class="tile-speaking-wave"><span></span><span></span><span></span></span>
        </div>
        <div class="tile-mic-off" id="localMicOffBadge"><i class="fa fa-microphone-slash"></i></div>
      </div>
    </div>

    <!-- Screen Share Stage Structure (Used in screen-mode) -->
    <div id="screenStageWrap" class="screen-stage-wrap" style="display:none;">
      <div class="video-tile screen-tile" id="screenTile">
        <video id="screenVideo" autoplay playsinline></video>
        <div class="screen-badge"><i class="fa fa-desktop"></i> Screen Share</div>
        <button type="button" class="screen-stop-btn" onclick="stopScreenShare()"><i class="fa fa-stop"></i> Stop Share</button>
      </div>
    </div>
    <div id="screenParticipantsWrap" class="screen-students-wrap" style="display:none;"></div>

    <!-- Bottom Controls Dock Bar -->
    <div id="lcControls" class="show">
      <div class="ctrl-btns-wrap">
        <button type="button" class="ctrl-btn on" id="btnMic" onclick="toggleLocalMic()" title="Toggle Microphone">
          <i class="fa fa-microphone" id="micIcon"></i>
        </button>
        <button type="button" class="ctrl-btn on" id="btnCam" onclick="toggleLocalCam()" title="Toggle Camera">
          <i class="fa fa-video-camera" id="camIcon"></i>
        </button>
        <button type="button" class="ctrl-btn" id="btnScreen" onclick="toggleScreenShare()" title="Share Screen">
          <i class="fa fa-desktop"></i>
        </button>
        <button type="button" class="ctrl-btn" id="btnToggleChat" onclick="toggleChatDrawer()" title="Meeting Chat" style="position:relative;">
          <i class="fa fa-commenting" style="color:#38bdf8;"></i>
          <span id="chatUnreadBadge" style="position:absolute;top:-4px;right:-4px;background:#ef4444;color:#fff;font-size:9px;font-weight:800;min-width:16px;height:16px;line-height:16px;text-align:center;border-radius:10px;padding:0 3px;display:none;box-shadow:0 2px 6px rgba(0,0,0,.5);">0</span>
        </button>
        <button type="button" class="ctrl-btn" id="btnToggleRoster" onclick="toggleRosterDrawer()" title="Faculty Roster" style="position:relative;">
          <i class="fa fa-users" style="color:#34d399;"></i>
          <span id="rosterCountBadge" style="position:absolute;top:-4px;right:-4px;background:#059669;color:#fff;font-size:9px;font-weight:800;min-width:16px;height:16px;line-height:16px;text-align:center;border-radius:10px;padding:0 3px;">1</span>
        </button>
        <button type="button" class="ctrl-btn" id="btnCopyCode" onclick="copyMeetingLink('<?php echo htmlspecialchars($activeMeeting['meeting_code']); ?>')" title="Copy Meeting Link">
          <i class="fa fa-link" style="color:#a78bfa;"></i>
        </button>
        <button type="button" class="ctrl-btn end" id="btnLeave" onclick="leaveFacultyMeeting()" title="Leave Meeting">
          <i class="fa fa-phone" style="font-size:15px;"></i>
        </button>
        <?php if($isDeptHead || strcasecmp($activeMeeting['host_teacher_code'] ?? '', $tc) === 0): ?>
        <button type="button" class="ctrl-btn end" id="btnEnd" onclick="endThisMeeting('<?php echo htmlspecialchars($activeMeeting['meeting_code']); ?>')" title="End Session for Everyone" style="background:#7f1d1d;border-color:#ef4444;width:auto;padding:0 12px;border-radius:18px;font-size:11px;font-weight:700;color:#fecaca;gap:5px;">
          <i class="fa fa-stop-circle"></i> <span>End</span>
        </button>
        <?php endif; ?>
      </div>
    </div>

    <!-- In-Call Slide-Out Drawer (Chat & Faculty Roster) -->
    <div id="lcChatDrawer" class="lc-chat-drawer">
      <div class="lc-chat-header">
        <div class="lc-chat-header-title">
          <i class="fa fa-comments" id="drawerHeaderIcon" style="color:#38bdf8;font-size:16px;"></i>
          <span id="drawerHeaderTitle">Meeting Chat</span>
        </div>
        <div style="display:flex;align-items:center;gap:6px;">
          <button type="button" class="btn-lc ghost sm" id="drawerModeToggleBtn" onclick="switchDrawerMode()" style="padding:4px 9px;font-size:11px;">
            <i class="fa fa-users"></i> <span id="drawerToggleText">Faculty List</span>
          </button>
          <button type="button" class="lc-chat-close-btn" onclick="closeChatDrawer()">&times;</button>
        </div>
      </div>

      <!-- Chat Pane -->
      <div id="drawerChatPane" style="display:flex;flex-direction:column;flex:1;overflow:hidden;">
        <div class="lc-chat-banner">
          <i class="fa fa-lock"></i>
          <span>Faculty Only: Messages are private to teachers in this session.</span>
        </div>
        <div class="lc-chat-messages" id="chatMessagesContainer">
          <div class="lc-chat-empty" id="chatEmptyState">
            <div class="lc-chat-empty-icon"><i class="fa fa-commenting-o"></i></div>
            <h4>No messages yet</h4>
            <p>Send a message to collaborate with fellow teachers!</p>
          </div>
        </div>
        <div class="lc-chat-footer">
          <form id="chatForm" onsubmit="submitChatMessage(event)" style="display:flex;gap:8px;align-items:flex-end;width:100%;margin:0;">
            <div class="lc-chat-input-wrap">
              <textarea id="chatInput" rows="1" placeholder="Send a message to faculty..." onkeydown="handleChatKeyDown(event)"></textarea>
            </div>
            <button type="submit" class="lc-chat-send-btn" id="btnSendChat" title="Send message">
              <i class="fa fa-paper-plane"></i>
            </button>
          </form>
        </div>
      </div>

      <!-- Roster Pane -->
      <div id="drawerRosterPane" style="display:none;flex-direction:column;flex:1;overflow:hidden;padding:12px;">
        <div style="font-size:12px;font-weight:700;color:#94a3b8;margin-bottom:10px;display:flex;align-items:center;justify-content:space-between;">
          <span>CONNECTED TEACHERS</span>
          <span class="badge" id="rosterCountPill" style="background:#059669;color:#fff;">1</span>
        </div>
        <div id="rosterList" style="flex:1;overflow-y:auto;display:flex;flex-direction:column;gap:6px;">
          <!-- Rendered dynamically -->
        </div>
      </div>
    </div>

  </div><!-- /.lc-main -->

  <script src="<?php echo cenlearn_base_url(); ?>/bower_components/jquery/dist/jquery.min.js"></script>
  <script src="<?php echo cenlearn_base_url(); ?>/bower_components/bootstrap/dist/js/bootstrap.min.js"></script>
  <!-- PeerJS for WebRTC Teacher Video Conferencing (Self-hosted WebRTC, No MediaPipe AI) -->
  <script src="<?php echo cenlearn_base_url(); ?>/bower_components/peerjs/peerjs.min.js"></script>
  <script>
  if(typeof Peer === 'undefined'){
    document.write('<script src="https://unpkg.com/peerjs@1.5.4/dist/peerjs.min.js"><\/script>');
  }
  </script>

  <script>
  // ══════════════════════════════════════════════════════════════════════════════
  // IN-CALL WEBRTC ENGINE: ACCURATE VOICE DETECTOR, CLEAR AUDIO & HD VIDEO
  // ══════════════════════════════════════════════════════════════════════════════
  var BASE_URL = '<?php echo cenlearn_base_url(); ?>';
  var MEETING_CODE = <?php echo json_encode($activeMeeting['meeting_code']); ?>;
  var HOST_TEACHER_CODE = <?php echo json_encode($activeMeeting['host_teacher_code'] ?? ''); ?>;
  var MY_TC = <?php echo json_encode($tc); ?>;
  var MY_NAME = <?php echo json_encode($displayName); ?>;
  var MY_DEPT = <?php echo json_encode($user['department'] ?? 'Faculty'); ?>;
  var MY_INITIALS = <?php echo json_encode($initials); ?>;
  var IS_HOST = (MY_TC.toUpperCase() === HOST_TEACHER_CODE.toUpperCase());

  var ICE_SERVERS = <?php echo json_encode(cenlearn_get_live_ice_servers() ?: []); ?>;
  if(!ICE_SERVERS || !ICE_SERVERS.length){
    ICE_SERVERS = [
      { urls: ['stun:stun.l.google.com:19302', 'stun:stun1.l.google.com:19302', 'stun:stun2.l.google.com:19302'] },
      { urls: ['stun:stun.cloudflare.com:3478'] }
    ];
  }

  var peer = null;
  var MY_PEER_ID = '';
  var localStream = null;
  var screenStream = null;
  var isMicOn = true;
  var isCamOn = true;
  var isSharingScreen = false;
  var activeCalls = {};
  var dataConnections = {}; // peer_id => DataConnection for instant real-time state sync
  var _peerMediaStates = {}; // peer_id => { cam: boolean, mic: boolean }
  var knownPeers = {};
  var peerStreams = {}; // peer_id => MediaStream
  var peerFirstSeen = {}; // peer_id => timestamp
  var peerDiscoveryTimer = null;
  var heartbeatTimer = null;
  var chatPollTimer = null;
  var lastMessageId = 0;
  var unreadChatCount = 0;
  var currentDrawerMode = 'chat';

  // Toast notification
  function showToast(msg, type){
    var t = $('#lcToast');
    t.text(msg).removeClass('green red').addClass(type || 'green').addClass('show');
    setTimeout(function(){ t.removeClass('show'); }, 3000);
  }

  // Copy code / link
  function copyMeetingCode(code){
    navigator.clipboard.writeText(code).then(function(){
      showToast('Meeting Code (' + code + ') copied to clipboard!', 'green');
    }).catch(function(){
      prompt('Copy code:', code);
    });
  }

  function copyMeetingLink(code){
    var link = window.location.origin + BASE_URL + '/meeting_room?code=' + encodeURIComponent(code);
    navigator.clipboard.writeText(link).then(function(){
      showToast('Faculty Meeting Link copied to clipboard!', 'green');
    }).catch(function(){
      prompt('Copy meeting link:', link);
    });
  }

  // Fallback stream if camera/mic is denied
  function createFallbackStream(){
    try {
      var canvas = document.createElement('canvas');
      canvas.width = 1280; canvas.height = 720;
      var ctx = canvas.getContext('2d');
      if(ctx){ ctx.fillStyle = '#060a12'; ctx.fillRect(0, 0, 1280, 720); }
      var stream = canvas.captureStream ? canvas.captureStream(10) : new MediaStream();
      try {
        var AC = window.AudioContext || window.webkitAudioContext;
        if(AC){
          var ac = new AC();
          var osc = ac.createOscillator();
          var dst = ac.createMediaStreamDestination();
          var gain = ac.createGain();
          gain.gain.value = 0;
          osc.connect(gain);
          gain.connect(dst);
          osc.start();
          dst.stream.getAudioTracks().forEach(function(t){ t.enabled = false; stream.addTrack(t); });
        }
      } catch(e){}
      return stream;
    } catch(e){
      return new MediaStream();
    }
  }

  // Highly Accurate Human Voice Activity Detection (Filters Background Rumble & Hiss)
  function setupSpeakingDetection(stream, tileId){
    try {
      var audioTracks = stream.getAudioTracks();
      if(!audioTracks || !audioTracks.length) return;
      var AC = window.AudioContext || window.webkitAudioContext;
      if(!AC) return;
      var audioCtx = new AC();
      var source = audioCtx.createMediaStreamSource(stream);
      var analyser = audioCtx.createAnalyser();
      analyser.fftSize = 512;
      analyser.smoothingTimeConstant = 0.35;
      source.connect(analyser);

      var sampleRate = audioCtx.sampleRate || 48000;
      var binSize = sampleRate / analyser.fftSize;
      // Focus strictly on human vocal formant range: 120Hz to 3200Hz
      var minBin = Math.max(1, Math.floor(120 / binSize));
      var maxBin = Math.min(analyser.frequencyBinCount - 1, Math.ceil(3200 / binSize));

      var dataArray = new Uint8Array(analyser.frequencyBinCount);
      var lastVoiceTime = 0;

      var checkInterval = setInterval(function(){
        var tile = document.getElementById(tileId);
        if(!tile){
          clearInterval(checkInterval);
          try { audioCtx.close(); } catch(e){}
          return;
        }
        analyser.getByteFrequencyData(dataArray);

        var speechSum = 0;
        var count = 0;
        for(var i = minBin; i <= maxBin; i++){
          speechSum += dataArray[i];
          count++;
        }
        var speechEnergy = count > 0 ? (speechSum / count) : 0;

        if(speechEnergy > 20){
          lastVoiceTime = Date.now();
          tile.classList.add('speaking');
        } else {
          if(Date.now() - lastVoiceTime > 260){
            tile.classList.remove('speaking');
          }
        }
      }, 90);
    } catch(e){}
  }

  // Robust Camera State Synchronizer (Smoothly Toggles Avatar & Video)
  function setPeerCamState(peerId, isOn){
    var safeId = (peerId === 'local' || peerId === MY_PEER_ID) ? 'localTile' : ('tile_' + peerId.replace(/[^a-zA-Z0-9_-]/g, '_'));
    var tile = document.getElementById(safeId);
    if(!tile) return;
    tile.classList.toggle('cam-off-state', !isOn);
    var vid = tile.querySelector('video');
    var av  = tile.querySelector('.tile-avatar');
    if(isOn){
      if(av) av.style.display = 'none';
      if(vid){
        vid.style.display = 'block';
        vid.style.visibility = 'visible';
        vid.style.opacity = '1';
        vid.style.pointerEvents = 'auto';
        if(vid.srcObject && vid.paused){
          vid.play().catch(function(){});
        }
      }
    } else {
      if(vid){
        vid.style.display = 'none';
        vid.style.visibility = 'hidden';
        vid.style.opacity = '0';
        vid.style.pointerEvents = 'none';
      }
      if(av){
        av.style.display = 'flex';
      }
    }
  }

  // WebRTC Bitrate and Media Track Optimizer (Clear Opus Voice + HD 720p/1080p Video)
  function optimizePeerCall(call){
    if(!call || !call.peerConnection) return;
    var pc = call.peerConnection;
    if(pc.getSenders){
      pc.getSenders().forEach(function(sender){
        if(sender.track && sender.track.kind === 'video'){
          try {
            var params = sender.getParameters();
            if(!params.encodings) params.encodings = [{}];
            params.encodings[0].maxBitrate = 2500000; // 2.5 Mbps pristine HD video
            params.encodings[0].networkPriority = 'high';
            params.encodings[0].degradationPreference = 'maintain-resolution';
            sender.setParameters(params).catch(function(){});
          } catch(e){}
        } else if(sender.track && sender.track.kind === 'audio'){
          try {
            var params = sender.getParameters();
            if(!params.encodings) params.encodings = [{}];
            params.encodings[0].maxBitrate = 64000; // 64 kbps studio Opus speech
            params.encodings[0].priority = 'high';
            params.encodings[0].networkPriority = 'high';
            sender.setParameters(params).catch(function(){});
          } catch(e){}
        }
      });
    }
  }

  // Setup direct RTC DataChannel on call connection for instant 0ms state transmission
  function setupPeerDataChannel(call, remotePeerId){
    if(!call || !call.peerConnection) return;
    var pc = call.peerConnection;
    var isCaller = (MY_PEER_ID < remotePeerId);

    var bindDc = function(dc){
      if(!dc) return;
      dataConnections[remotePeerId] = dc;
      dc.onmessage = function(e){
        try {
          var data = (typeof e.data === 'string') ? JSON.parse(e.data) : e.data;
          if(data && (data.type === 'media_state' || data.type === 'sync_media')){
            handleRemoteMediaState(data);
          }
        } catch(err){}
      };
      var sendSync = function(){
        try {
          if(dc.readyState === 'open'){
            dc.send(JSON.stringify({
              type: 'media_state',
              peer_id: MY_PEER_ID,
              is_video_on: isCamOn ? 1 : 0,
              is_audio_on: isMicOn ? 1 : 0,
              is_screen_on: isSharingScreen ? 1 : 0
            }));
          }
        } catch(err){}
      };
      dc.onopen = sendSync;
      if(dc.readyState === 'open') sendSync();
      dc.onclose = function(){ delete dataConnections[remotePeerId]; };
      dc.onerror = function(){ delete dataConnections[remotePeerId]; };
    };

    if(isCaller){
      try {
        var dc = pc.createDataChannel('meet_state_' + remotePeerId);
        bindDc(dc);
      } catch(e){}
    } else {
      pc.ondatachannel = function(e){
        bindDc(e.channel);
      };
    }
  }

  // Real-time Peer DataConnection setup for 0ms instantaneous camera/mic state sync
  function setupDataConnection(conn){
    var pid = conn.peer;
    dataConnections[pid] = conn;

    var sendInitial = function(){
      try {
        if(conn.open){
          conn.send({
            type: 'media_state',
            peer_id: MY_PEER_ID,
            is_video_on: isCamOn ? 1 : 0,
            is_audio_on: isMicOn ? 1 : 0,
            is_screen_on: isSharingScreen ? 1 : 0
          });
        }
      } catch(e){}
    };

    conn.on('open', sendInitial);
    if(conn.open) sendInitial();

    conn.on('data', function(data){
      if(data && (data.type === 'media_state' || data.type === 'sync_media')){
        handleRemoteMediaState(data);
      }
    });

    conn.on('close', function(){
      delete dataConnections[pid];
    });

    conn.on('error', function(){
      delete dataConnections[pid];
    });
  }

  function broadcastMediaState(){
    var stateObj = {
      type: 'media_state',
      peer_id: MY_PEER_ID,
      is_video_on: isCamOn ? 1 : 0,
      is_audio_on: isMicOn ? 1 : 0,
      is_screen_on: isSharingScreen ? 1 : 0
    };
    var jsonStr = JSON.stringify(stateObj);

    for(var pid in dataConnections){
      try {
        var c = dataConnections[pid];
        if(!c) continue;
        if(c.readyState === 'open'){
          c.send(jsonStr);
        } else if(c.open && typeof c.send === 'function'){
          c.send(stateObj);
        }
      } catch(e){}
    }
  }

  function handleRemoteMediaState(data){
    if(!data || !data.peer_id) return;
    var pid = data.peer_id;
    var isCamActive = (data.is_video_on === 1 || data.is_video_on === true);
    var isMicActive = (data.is_audio_on === 1 || data.is_audio_on === true);

    _peerMediaStates[pid] = _peerMediaStates[pid] || {};
    _peerMediaStates[pid].cam = isCamActive;
    _peerMediaStates[pid].mic = isMicActive;

    setPeerCamState(pid, isCamActive);

    var safeId = 'tile_' + pid.replace(/[^a-zA-Z0-9_-]/g, '_');
    var tile = document.getElementById(safeId);
    if(tile){
      var micOff = tile.querySelector('.tile-mic-off');
      if(micOff){
        if(isMicActive){ micOff.classList.remove('show'); } else { micOff.classList.add('show'); }
      }
    }
  }

  // Dynamic Tile Scaling for Up to 50 Teachers
  function updateGridDimensions(){
    var grid = document.getElementById('videoGrid');
    if(!grid || grid.classList.contains('screen-mode')) return;
    var tiles = grid.querySelectorAll('.video-tile:not(.screen-tile)');
    var count = tiles.length;
    if(!count) return;

    tiles.forEach(function(t){ t.classList.remove('tile-lg', 'tile-md', 'tile-sm'); });

    var cols = 1;
    if (count === 1) {
      cols = 1;
      tiles.forEach(function(t){ t.classList.add('tile-lg'); });
      grid.style.maxWidth = '960px';
    } else if (count === 2) {
      cols = 2;
      tiles.forEach(function(t){ t.classList.add('tile-lg'); });
      grid.style.maxWidth = '1260px';
    } else if (count <= 4) {
      cols = 2;
      tiles.forEach(function(t){ t.classList.add('tile-md'); });
      grid.style.maxWidth = '1180px';
    } else if (count <= 6) {
      cols = 3;
      tiles.forEach(function(t){ t.classList.add('tile-md'); });
      grid.style.maxWidth = '1380px';
    } else if (count <= 9) {
      cols = 3;
      tiles.forEach(function(t){ t.classList.add('tile-md'); });
      grid.style.maxWidth = '100%';
    } else if (count <= 16) {
      cols = 4;
      tiles.forEach(function(t){ t.classList.add('tile-sm'); });
      grid.style.maxWidth = '100%';
    } else if (count <= 25) {
      cols = 5;
      tiles.forEach(function(t){ t.classList.add('tile-sm'); });
      grid.style.maxWidth = '100%';
    } else if (count <= 36) {
      cols = 6;
      tiles.forEach(function(t){ t.classList.add('tile-sm'); });
      grid.style.maxWidth = '100%';
    } else {
      cols = 7;
      tiles.forEach(function(t){ t.classList.add('tile-sm'); });
      grid.style.maxWidth = '100%';
    }

    grid.style.gridTemplateColumns = 'repeat(' + cols + ', minmax(0, 1fr))';
  }

  // Ensure remote teacher tile is rendered immediately in the meeting grid
  function ensureRemotePeerTile(peerMeta){
    if(!peerMeta || !peerMeta.peer_id) return;
    var peerId = peerMeta.peer_id;
    var safeId = 'tile_' + peerId.replace(/[^a-zA-Z0-9_-]/g, '_');
    var existingTile = document.getElementById(safeId);

    var name = peerMeta.name || 'Faculty Member';
    var initials = (name || 'TC').split(' ').map(function(w){ return w.charAt(0); }).join('').substring(0, 2).toUpperCase();
    if(!initials) initials = 'TC';

    var isCamActive = true;
    if(_peerMediaStates[peerId] && typeof _peerMediaStates[peerId].cam !== 'undefined'){
      isCamActive = _peerMediaStates[peerId].cam;
    } else if(typeof peerMeta.is_video_on !== 'undefined'){
      isCamActive = (parseInt(peerMeta.is_video_on, 10) === 1 || peerMeta.is_video_on === 1 || peerMeta.is_video_on === true);
    }

    var isMicActive = true;
    if(_peerMediaStates[peerId] && typeof _peerMediaStates[peerId].mic !== 'undefined'){
      isMicActive = _peerMediaStates[peerId].mic;
    } else if(typeof peerMeta.is_audio_on !== 'undefined'){
      isMicActive = (parseInt(peerMeta.is_audio_on, 10) === 1 || peerMeta.is_audio_on === 1 || peerMeta.is_audio_on === true);
    }

    if(!existingTile){
      var grid = document.getElementById('videoGrid');
      if(!grid) return;
      var tile = document.createElement('div');
      tile.className = 'video-tile tile-entering' + (isCamActive ? '' : ' cam-off-state');
      tile.id = safeId;
      tile.setAttribute('data-peer', peerId);

      tile.innerHTML = '<video autoplay playsinline></video>' +
        '<div class="tile-avatar">' +
          '<div class="av-ring">' + initials + '</div>' +
          '<div class="av-name">' + name + '</div>' +
          '<div class="av-camoff"><i class="fa fa-video-camera"></i> Camera Off</div>' +
        '</div>' +
        '<div class="tile-label">' +
          '<span class="user-name">' + name + '</span>' +
          '<span class="tile-speaking-wave"><span></span><span></span><span></span></span>' +
        '</div>' +
        '<div class="tile-mic-off' + (isMicActive ? '' : ' show') + '"><i class="fa fa-microphone-slash"></i></div>';

      grid.appendChild(tile);
      existingTile = tile;

      setTimeout(function(){ tile.classList.remove('tile-entering'); }, 20);

      // If remote media stream is already known, attach it immediately
      if(peerStreams[peerId]){
        attachRemoteStream(peerId, peerStreams[peerId]);
      }
      updateGridDimensions();
    } else {
      var uname = existingTile.querySelector('.user-name');
      if(uname && uname.textContent !== name) uname.textContent = name;
      var micOff = existingTile.querySelector('.tile-mic-off');
      if(micOff){
        if(isMicActive){ micOff.classList.remove('show'); } else { micOff.classList.add('show'); }
      }
    }

    setPeerCamState(peerId, isCamActive);
  }

  // Attach remote stream to peer tile with speech detection and track state listeners
  function attachRemoteStream(peerId, remoteStream){
    if(!remoteStream) return;
    peerStreams[peerId] = remoteStream;
    var safeId = 'tile_' + peerId.replace(/[^a-zA-Z0-9_-]/g, '_');
    var tile = document.getElementById(safeId);
    if(!tile){
      ensureRemotePeerTile(knownPeers[peerId] || { peer_id: peerId });
      tile = document.getElementById(safeId);
    }
    if(tile){
      var vid = tile.querySelector('video');
      if(vid && vid.srcObject !== remoteStream){
        vid.srcObject = remoteStream;
        vid.play().catch(function(){});
      }
      setupSpeakingDetection(remoteStream, safeId);

      if(remoteStream.getVideoTracks().length > 0){
        remoteStream.getVideoTracks().forEach(function(vTrack){
          vTrack.onmute = function(){ setPeerCamState(peerId, false); };
          vTrack.onunmute = function(){ setPeerCamState(peerId, true); };
        });
      }
    }
  }

  // Setup Peer Call
  function setupPeerCall(call){
    var remotePeerId = call.peer;
    activeCalls[remotePeerId] = call;

    // Immediately guarantee peer tile is visible to user
    ensureRemotePeerTile(knownPeers[remotePeerId] || { peer_id: remotePeerId });

    optimizePeerCall(call);
    setupPeerDataChannel(call, remotePeerId);

    var onStreamReceived = function(remoteStream){
      attachRemoteStream(remotePeerId, remoteStream);
    };

    call.on('stream', onStreamReceived);

    if(call.peerConnection){
      call.peerConnection.ontrack = function(event){
        if(event.streams && event.streams[0]){
          onStreamReceived(event.streams[0]);
        } else if(event.track){
          var s = peerStreams[remotePeerId] || new MediaStream();
          s.addTrack(event.track);
          onStreamReceived(s);
        }
      };

      call.peerConnection.oniceconnectionstatechange = function(){
        var state = call.peerConnection.iceConnectionState;
        if(state === 'failed' || state === 'disconnected' || state === 'closed'){
          delete activeCalls[remotePeerId];
        }
      };
    }

    call.on('close', function(){
      removeRemotePeerTile(remotePeerId);
      delete activeCalls[remotePeerId];
      delete dataConnections[remotePeerId];
      delete peerStreams[remotePeerId];
      delete peerFirstSeen[remotePeerId];
    });

    call.on('error', function(err){
      console.warn('Call error with peer ' + remotePeerId, err);
      delete activeCalls[remotePeerId];
    });
  }

  // Render Remote Teacher Tile with HD quality & instant Camera-Off support
  function renderRemotePeerTile(peerId, remoteStream){
    attachRemoteStream(peerId, remoteStream);
  }

  // Remove Remote Peer Tile
  function removeRemotePeerTile(peerId){
    var safeId = 'tile_' + peerId.replace(/[^a-zA-Z0-9_-]/g, '_');
    var tile = document.getElementById(safeId);
    if(tile){
      tile.classList.add('tile-leaving');
      setTimeout(function(){
        tile.remove();
        updateGridDimensions();
      }, 300);
    }
    delete _peerMediaStates[peerId];
    delete dataConnections[peerId];
    delete peerStreams[peerId];
    delete peerFirstSeen[peerId];
  }

  // Poll Active Peers (Mesh Signaling)
  function pollActivePeers(){
    if(!MY_PEER_ID) return;
    $.ajax({
      url: BASE_URL + '/meeting_room?api=get_peers&meeting_code=' + encodeURIComponent(MEETING_CODE) + '&peer_id=' + encodeURIComponent(MY_PEER_ID),
      method: 'GET',
      dataType: 'json',
      success: function(res){
        if(!res.success) return;

        if(res.is_ended){
          clearInterval(peerDiscoveryTimer);
          clearInterval(heartbeatTimer);
          clearInterval(chatPollTimer);
          alert('This faculty meeting has ended.');
          window.location.href = BASE_URL + '/meeting_room';
          return;
        }

        var currentPeerIds = {};
        var activePeersList = res.peers || [];

        var totalCount = activePeersList.length + 1;
        $('#rosterCountBadge').text(totalCount);
        $('#rosterCountPill').text(totalCount);

        // Build Faculty Roster List
        var rosterHtml = '<div class="roster-card">' +
          '<div class="roster-card-left">' +
            '<div class="roster-av">' + MY_INITIALS + '</div>' +
            '<div><div class="roster-name">' + MY_NAME + ' (You)</div><div class="roster-dept">' + MY_DEPT + '</div></div>' +
          '</div>' +
          '<div class="roster-card-right">' +
            '<i class="fa fa-' + (isMicOn ? 'microphone text-success' : 'microphone-slash text-danger') + '"></i>' +
            '<i class="fa fa-' + (isCamOn ? 'video-camera text-success' : 'eye-slash text-muted') + '"></i>' +
          '</div>' +
        '</div>';

        activePeersList.forEach(function(p){
          currentPeerIds[p.peer_id] = true;
          knownPeers[p.peer_id] = p;

          var initials = (p.name || 'TC').split(' ').map(function(w){ return w.charAt(0); }).join('').substring(0, 2).toUpperCase();
          var isCamActive = (parseInt(p.is_video_on, 10) === 1 || p.is_video_on === 1 || p.is_video_on === true);
          var isMicActive = (parseInt(p.is_audio_on, 10) === 1 || p.is_audio_on === 1 || p.is_audio_on === true);

          rosterHtml += '<div class="roster-card">' +
            '<div class="roster-card-left">' +
              '<div class="roster-av">' + initials + '</div>' +
              '<div><div class="roster-name">' + p.name + '</div><div class="roster-dept">' + (p.department || 'Faculty') + '</div></div>' +
            '</div>' +
            '<div class="roster-card-right">' +
              '<i class="fa fa-' + (isMicActive ? 'microphone text-success' : 'microphone-slash text-danger') + '"></i>' +
              '<i class="fa fa-' + (isCamActive ? 'video-camera text-success' : 'eye-slash text-muted') + '"></i>' +
            '</div>' +
          '</div>';

          // Update media state dictionary & synchronize tile camera-off state
          _peerMediaStates[p.peer_id] = _peerMediaStates[p.peer_id] || {};
          _peerMediaStates[p.peer_id].cam = isCamActive;
          _peerMediaStates[p.peer_id].mic = isMicActive;

          // GUARANTEE the tile is rendered in videoGrid immediately!
          ensureRemotePeerTile(p);

          // Deterministic mesh calling with auto-retry fallback
          var existingCall = activeCalls[p.peer_id];
          var shouldCall = false;

          if(!existingCall){
            if(MY_PEER_ID > p.peer_id){
              shouldCall = true;
            } else {
              if(!peerFirstSeen[p.peer_id]){
                peerFirstSeen[p.peer_id] = Date.now();
              } else if(Date.now() - peerFirstSeen[p.peer_id] > 3500){
                // Fallback: If lower peer has waited > 3.5s without incoming call, initiate call
                shouldCall = true;
              }
            }
          } else {
            var pc = existingCall.peerConnection;
            if(pc && (pc.iceConnectionState === 'failed' || pc.iceConnectionState === 'disconnected' || pc.iceConnectionState === 'closed')){
              try { existingCall.close(); } catch(e){}
              delete activeCalls[p.peer_id];
              shouldCall = true;
            }
          }

          if(shouldCall && MY_PEER_ID && peer && !peer.destroyed){
            try {
              var call = peer.call(p.peer_id, localStream, {
                metadata: {
                  user_code: MY_TC,
                  name: MY_NAME,
                  department: MY_DEPT,
                  is_video_on: isCamOn ? 1 : 0,
                  is_audio_on: isMicOn ? 1 : 0
                }
              });
              if(call) setupPeerCall(call);

              if(!dataConnections[p.peer_id]){
                var conn = peer.connect(p.peer_id);
                if(conn) setupDataConnection(conn);
              }
            } catch(e){
              console.warn('Call attempt failed to peer ' + p.peer_id, e);
            }
          }
        });

        document.getElementById('rosterList').innerHTML = rosterHtml;

        // Cleanup disconnected peers
        for(var pid in activeCalls){
          if(!currentPeerIds[pid]){
            if(activeCalls[pid] && activeCalls[pid].close) activeCalls[pid].close();
            delete activeCalls[pid];
            removeRemotePeerTile(pid);
          }
        }
      }
    });
  }

  // Presence Heartbeat
  function sendHeartbeat(){
    if(!MY_PEER_ID) return;
    $.ajax({
      url: BASE_URL + '/meeting_room?api=peer_heartbeat',
      method: 'POST',
      data: {
        meeting_code: MEETING_CODE,
        peer_id: MY_PEER_ID,
        is_video_on: isCamOn ? 1 : 0,
        is_audio_on: isMicOn ? 1 : 0,
        is_screen_on: isSharingScreen ? 1 : 0
      },
      dataType: 'json',
      success: function(res){
        if(res && res.is_ended){
          clearInterval(peerDiscoveryTimer);
          clearInterval(heartbeatTimer);
          clearInterval(chatPollTimer);
          alert('This faculty meeting has ended.');
          window.location.href = BASE_URL + '/meeting_room';
        }
      }
    });
  }

  // Toggle Local Microphone
  function toggleLocalMic(){
    if(!localStream) return;
    isMicOn = !isMicOn;
    localStream.getAudioTracks().forEach(function(t){ t.enabled = isMicOn; });

    var btn = $('#btnMic');
    var badge = $('#localMicOffBadge');
    if(isMicOn){
      btn.removeClass('danger-off').addClass('on');
      btn.html('<i class="fa fa-microphone" id="micIcon"></i>');
      badge.removeClass('show');
      showToast('Microphone unmuted', 'green');
    } else {
      btn.removeClass('on').addClass('danger-off');
      btn.html('<i class="fa fa-microphone-slash" id="micIcon"></i>');
      badge.addClass('show');
      showToast('Microphone muted', 'red');
    }
    broadcastMediaState();
    sendHeartbeat();
  }

  // Toggle Local Camera
  function toggleLocalCam(){
    if(!localStream) return;
    isCamOn = !isCamOn;
    localStream.getVideoTracks().forEach(function(t){ t.enabled = isCamOn; });

    var btn = $('#btnCam');
    setPeerCamState('local', isCamOn);

    if(isCamOn){
      btn.removeClass('danger-off').addClass('on');
      btn.html('<i class="fa fa-video-camera" id="camIcon"></i>');
      showToast('Camera turned on', 'green');
    } else {
      btn.removeClass('on').addClass('danger-off');
      btn.html('<i class="fa fa-eye-slash" id="camIcon"></i>');
      showToast('Camera turned off', 'red');
    }

    // Instant data broadcast to all peers so other teachers see camera off immediately!
    broadcastMediaState();
    sendHeartbeat();
  }

  // Toggle Screen Share
  function toggleScreenShare(){
    if(!isSharingScreen){
      if(!navigator.mediaDevices || !navigator.mediaDevices.getDisplayMedia){
        alert('Screen sharing is not supported on this browser/device.');
        return;
      }
      navigator.mediaDevices.getDisplayMedia({ video: { cursor: 'always' }, audio: false }).then(function(stream){
        screenStream = stream;
        isSharingScreen = true;
        var screenTrack = stream.getVideoTracks()[0];

        // Replace track in active peer calls
        for(var pid in activeCalls){
          var pc = activeCalls[pid].peerConnection;
          if(pc && pc.getSenders){
            var sender = pc.getSenders().find(function(s){ return s.track && s.track.kind === 'video'; });
            if(sender) sender.replaceTrack(screenTrack);
          }
        }

        var localVid = document.getElementById('localVideo');
        if(localVid) localVid.srcObject = stream;
        $('#localTile').removeClass('cam-off-state');
        $('#btnScreen').addClass('on');

        screenTrack.onended = function(){ stopScreenShare(); };
        broadcastMediaState();
        sendHeartbeat();
        showToast('Screen sharing started', 'green');
      }).catch(function(err){
        console.log('Screen sharing cancelled', err);
      });
    } else {
      stopScreenShare();
    }
  }

  function stopScreenShare(){
    if(screenStream){
      screenStream.getTracks().forEach(function(t){ t.stop(); });
      screenStream = null;
    }
    isSharingScreen = false;
    $('#btnScreen').removeClass('on');

    var camTrack = localStream ? localStream.getVideoTracks()[0] : null;
    if(camTrack){
      for(var pid in activeCalls){
        var pc = activeCalls[pid].peerConnection;
        if(pc && pc.getSenders){
          var sender = pc.getSenders().find(function(s){ return s.track && s.track.kind === 'video'; });
          if(sender) sender.replaceTrack(camTrack);
        }
      }
    }

    var localVid = document.getElementById('localVideo');
    if(localVid) localVid.srcObject = localStream;
    if(!isCamOn) $('#localTile').addClass('cam-off-state');

    broadcastMediaState();
    sendHeartbeat();
    showToast('Screen sharing stopped', 'green');
  }

  // Drawer Controls
  function toggleChatDrawer(){
    var drawer = $('#lcChatDrawer');
    if(drawer.hasClass('open') && currentDrawerMode === 'chat'){
      drawer.removeClass('open');
    } else {
      currentDrawerMode = 'chat';
      $('#drawerChatPane').show();
      $('#drawerRosterPane').hide();
      $('#drawerHeaderTitle').text('Meeting Chat');
      $('#drawerHeaderIcon').removeClass().addClass('fa fa-comments');
      $('#drawerToggleText').text('Faculty List');
      unreadChatCount = 0;
      $('#chatUnreadBadge').hide().text('0');
      drawer.addClass('open');
      setTimeout(function(){ $('#chatInput').focus(); }, 150);
    }
  }

  function toggleRosterDrawer(){
    var drawer = $('#lcChatDrawer');
    if(drawer.hasClass('open') && currentDrawerMode === 'roster'){
      drawer.removeClass('open');
    } else {
      currentDrawerMode = 'roster';
      $('#drawerChatPane').hide();
      $('#drawerRosterPane').show();
      $('#drawerHeaderTitle').text('Faculty Participants');
      $('#drawerHeaderIcon').removeClass().addClass('fa fa-users');
      $('#drawerToggleText').text('Chat');
      drawer.addClass('open');
    }
  }

  function switchDrawerMode(){
    if(currentDrawerMode === 'chat'){
      toggleRosterDrawer();
    } else {
      toggleChatDrawer();
    }
  }

  function closeChatDrawer(){
    $('#lcChatDrawer').removeClass('open');
  }

  // Chat message submission
  function submitChatMessage(e){
    if(e) e.preventDefault();
    var input = document.getElementById('chatInput');
    var text = (input.value || '').trim();
    if(!text) return;
    input.value = '';

    $.ajax({
      url: BASE_URL + '/meeting_room?api=send_message',
      method: 'POST',
      data: { meeting_code: MEETING_CODE, message: text },
      dataType: 'json',
      success: function(res){
        if(res.success){ pollChatMessages(); }
      }
    });
  }

  function handleChatKeyDown(e){
    if(e.key === 'Enter' && !e.shiftKey){
      e.preventDefault();
      submitChatMessage();
    }
  }

  // Poll Chat Messages
  function pollChatMessages(){
    $.ajax({
      url: BASE_URL + '/meeting_room?api=get_messages&meeting_code=' + encodeURIComponent(MEETING_CODE) + '&last_id=' + lastMessageId,
      method: 'GET',
      dataType: 'json',
      success: function(res){
        if(res.success && res.messages && res.messages.length > 0){
          $('#chatEmptyState').hide();
          var container = document.getElementById('chatMessagesContainer');
          var wasNearBottom = (container.scrollHeight - container.scrollTop - container.clientHeight < 60);

          res.messages.forEach(function(m){
            if(m.id > lastMessageId) lastMessageId = m.id;
            var isMine = (m.user_code === MY_TC);

            var row = document.createElement('div');
            row.className = 'lc-msg-row ' + (isMine ? 'self' : 'other');

            var senderDiv = document.createElement('div');
            senderDiv.className = 'lc-msg-sender';
            senderDiv.textContent = isMine ? 'You' : m.sender_name;

            var bubble = document.createElement('div');
            bubble.className = 'lc-msg-bubble';
            bubble.textContent = m.message;

            var timeDiv = document.createElement('div');
            timeDiv.className = 'lc-msg-time';
            timeDiv.textContent = m.msg_time || '';

            row.appendChild(senderDiv);
            row.appendChild(bubble);
            row.appendChild(timeDiv);

            container.appendChild(row);

            if(!isMine && !$('#lcChatDrawer').hasClass('open')){
              unreadChatCount++;
              $('#chatUnreadBadge').text(unreadChatCount).show();
            }
          });

          if(wasNearBottom || $('#lcChatDrawer').hasClass('open')){
            container.scrollTop = container.scrollHeight;
          }
        }
      }
    });
  }

  // Leave Meeting
  function leaveFacultyMeeting(){
    if(!confirm('Leave this faculty meeting?')) return;
    if(localStream){ localStream.getTracks().forEach(function(t){ t.stop(); }); }
    if(screenStream){ screenStream.getTracks().forEach(function(t){ t.stop(); }); }
    if(peer){ try { peer.destroy(); } catch(e){} }

    $.ajax({
      url: BASE_URL + '/meeting_room?api=leave_meeting',
      method: 'POST',
      data: { meeting_code: MEETING_CODE, peer_id: MY_PEER_ID },
      dataType: 'json',
      complete: function(){
        window.location.href = BASE_URL + '/meeting_room';
      }
    });
  }

  // Handle tab closing or navigation: immediately deregister peer and auto-end meeting if no teachers remain
  window.addEventListener('beforeunload', function(){
    if(MY_PEER_ID && MEETING_CODE){
      var fd = new FormData();
      fd.append('meeting_code', MEETING_CODE);
      fd.append('peer_id', MY_PEER_ID);
      if(navigator.sendBeacon){
        navigator.sendBeacon(BASE_URL + '/meeting_room?api=leave_meeting', fd);
      }
    }
  });

  // End Meeting for All
  function endThisMeeting(code){
    if(!confirm('End this faculty meeting for all participants?')) return;
    $.ajax({
      url: BASE_URL + '/meeting_room?api=end_meeting',
      method: 'POST',
      data: { code: code },
      dataType: 'json',
      success: function(res){
        window.location.href = BASE_URL + '/meeting_room';
      }
    });
  }

  // Initialize Session: HD Video + Studio Clear Voice
  $(document).ready(function(){
    navigator.mediaDevices.getUserMedia({
      video: {
        width: { ideal: 1280, min: 1024 },
        height: { ideal: 720, min: 576 },
        frameRate: { ideal: 30, min: 24 }
      },
      audio: {
        echoCancellation: true,
        noiseSuppression: true,
        autoGainControl: true,
        channelCount: 1,
        sampleRate: 48000
      }
    }).then(function(stream){
      localStream = stream;
      var vid = document.getElementById('localVideo');
      if(vid){ vid.srcObject = stream; vid.play().catch(function(){}); }
      setupSpeakingDetection(stream, 'localTile');
      initPeerJS();
    }).catch(function(err){
      console.warn('Fallback stream used (cam/mic denied):', err);
      localStream = createFallbackStream();
      var vid = document.getElementById('localVideo');
      if(vid){ vid.srcObject = localStream; }
      $('#localTile').addClass('cam-off-state');
      isCamOn = false;
      $('#btnCam').removeClass('on').addClass('danger-off');
      initPeerJS();
    });

    function initPeerJS(){
      MY_PEER_ID = 'CL-' + MEETING_CODE + '-' + MY_TC.replace(/[^a-zA-Z0-9]/g, '') + '-' + Math.floor(100 + Math.random() * 900);
      try {
        peer = new Peer(MY_PEER_ID, {
          debug: 0,
          config: { iceServers: ICE_SERVERS, iceTransportPolicy: 'all', bundlePolicy: 'max-bundle', rtcpMuxPolicy: 'require' }
        });
      } catch(err){
        console.error('Peer init error:', err);
        return;
      }

      peer.on('open', function(id){
        MY_PEER_ID = id;
        $.ajax({
          url: BASE_URL + '/meeting_room?api=register_peer',
          method: 'POST',
          data: {
            meeting_code: MEETING_CODE,
            peer_id: MY_PEER_ID,
            name: MY_NAME,
            department: MY_DEPT,
            is_video_on: isCamOn ? 1 : 0,
            is_audio_on: isMicOn ? 1 : 0,
            is_screen_on: 0
          },
          dataType: 'json',
          success: function(){
            pollActivePeers();
            peerDiscoveryTimer = setInterval(pollActivePeers, 1500);
            heartbeatTimer = setInterval(sendHeartbeat, 3000);
            pollChatMessages();
            chatPollTimer = setInterval(pollChatMessages, 2500);
          }
        });
      });

      peer.on('call', function(call){
        if(call.metadata){
          var pid = call.peer;
          knownPeers[pid] = knownPeers[pid] || {};
          if(call.metadata.name) knownPeers[pid].name = call.metadata.name;
          if(call.metadata.department) knownPeers[pid].department = call.metadata.department;
          if(typeof call.metadata.is_video_on !== 'undefined'){
            var camState = (parseInt(call.metadata.is_video_on, 10) === 1 || call.metadata.is_video_on === 1 || call.metadata.is_video_on === true);
            knownPeers[pid].is_video_on = camState ? 1 : 0;
            _peerMediaStates[pid] = _peerMediaStates[pid] || {};
            _peerMediaStates[pid].cam = camState;
          }
          if(typeof call.metadata.is_audio_on !== 'undefined'){
            var micState = (parseInt(call.metadata.is_audio_on, 10) === 1 || call.metadata.is_audio_on === 1 || call.metadata.is_audio_on === true);
            knownPeers[pid].is_audio_on = micState ? 1 : 0;
            _peerMediaStates[pid] = _peerMediaStates[pid] || {};
            _peerMediaStates[pid].mic = micState;
          }
        }
        call.answer(localStream);
        setupPeerCall(call);
      });

      peer.on('connection', function(conn){
        setupDataConnection(conn);
      });

      peer.on('error', function(err){
        console.warn('Peer error:', err);
      });
    }

    updateGridDimensions();
    $(window).on('resize', updateGridDimensions);
  });
  </script>
</body>

<?php else: ?>
<!-- ════════════════════════════════════════════════════════════════════════ -->
<!-- FACULTY MEETING HUB VIEW (DASHBOARD & CARDS)                             -->
<!-- ════════════════════════════════════════════════════════════════════════ -->
<body class="tch-ui">
<div class="cl-sidebar-overlay" id="sidebarOverlay" onclick="closeSidebar()"></div>

<!-- SIDEBAR -->
<aside class="td-sidebar" id="sidebar">
  <div class="sb-brand">
    <div class="sb-logo"><i class="fa fa-graduation-cap"></i></div>
    <h2>Cen<span>Learn</span></h2>
    <p>Learning Management System</p>
  </div>
  <nav class="sb-nav">
    <div class="sb-section">Teacher Menu</div>
    <ul>
      <li><a href="<?php echo cenlearn_base_url(); ?>/dashboard"><i class="fa fa-th-large"></i> Dashboard</a></li>
      <li><a href="<?php echo cenlearn_base_url(); ?>/classes"><i class="fa fa-book"></i> Classes</a></li>
      <li><a href="<?php echo cenlearn_base_url(); ?>/quizzes"><i class="fa fa-question-circle"></i> Quizzes</a></li>
      <li><a href="<?php echo cenlearn_base_url(); ?>/question_bank"><i class="fa fa-cubes"></i> Question Bank</a></li>
      <li><a href="<?php echo cenlearn_base_url(); ?>/assignments"><i class="fa fa-database"></i> Assignments</a></li>
      <li><a href="<?php echo cenlearn_base_url(); ?>/attendance"><i class="fa fa-calendar-check-o"></i> Attendance</a></li>
      <li><a href="<?php echo cenlearn_base_url(); ?>/class_record"><i class="fa fa-table"></i> Class Record</a></li>
      <li><a href="<?php echo cenlearn_base_url(); ?>/subject_repository"><i class="fa fa-archive"></i> Subject Repository</a></li>
      <li class="active"><a href="<?php echo cenlearn_base_url(); ?>/meeting_room"><i class="fa fa-video-camera"></i> Meeting Room</a></li>
    </ul>
    <?php if(strtoupper($user['user_group'] ?? '') === 'ADMIN'): ?>
    <div class="sb-section" style="margin-top:16px;color:#fcd34d;"><i class="fa fa-shield"></i> Department Head</div>
    <ul>
      <li><a href="<?php echo cenlearn_base_url(); ?>/dept_overview"><i class="fa fa-tachometer"></i> Department Overview</a></li>
      <li><a href="<?php echo cenlearn_base_url(); ?>/dept_classes"><i class="fa fa-folder-open"></i> Records of Classes</a></li>
      <li><a href="<?php echo cenlearn_base_url(); ?>/dept_teachers"><i class="fa fa-users"></i> Department Teachers</a></li>
      <li><a href="<?php echo cenlearn_base_url(); ?>/dept_students"><i class="fa fa-graduation-cap"></i> Department Students</a></li>
      <li><a href="<?php echo cenlearn_base_url(); ?>/dept_reports"><i class="fa fa-bar-chart"></i> Academic Reports</a></li>
    </ul>
    <?php endif; ?>
  </nav>
  <div class="sb-footer">
    <div class="sb-user">
      <div class="sb-av"><?php echo htmlspecialchars($initials); ?></div>
      <div class="sb-meta">
        <strong><?php echo htmlspecialchars($displayName); ?></strong>
        <span><?php echo (strtoupper($user['user_group'] ?? '') === 'ADMIN') ? 'Department Head' : 'Teacher'; ?></span>
      </div>
    </div>
    <a href="<?php echo cenlearn_base_url(); ?>/logout" class="sb-out" title="Sign Out"><i class="fa fa-sign-out"></i></a>
  </div>
</aside>

<!-- MAIN CONTENT -->
<div class="td-main">
  <!-- Topbar -->
  <header class="td-topbar">
    <div style="display:flex;align-items:center;gap:12px;">
      <button class="cl-hamburger d-md-none" onclick="openSidebar()" aria-label="Open menu" style="background:none;border:none;font-size:18px;cursor:pointer;color:#334155;">
        <i class="fa fa-bars"></i>
      </button>
      <div class="td-topbar-title">
        <h3><i class="fa fa-video-camera text-success"></i> Faculty Meeting Room</h3>
        <p>Private virtual conference space — Teachers &amp; Faculty Staff only</p>
      </div>
    </div>
    <div style="display:flex;align-items:center;gap:10px;">
      <span class="badge" style="background:#dcfce7;color:#166534;font-size:11px;font-weight:700;padding:5px 10px;border-radius:99px;">
        <i class="fa fa-lock"></i> Faculty Only • No Students
      </span>
      <?php if($isDeptHead): ?>
      <button type="button" class="btn-green-sm" onclick="startInstantMeeting()">
        <i class="fa fa-bolt"></i> Instant Meeting
      </button>
      <?php endif; ?>
    </div>
  </header>

  <div class="td-content">

    <!-- Security Isolation Notice -->
    <div class="fm-privacy-notice">
      <i class="fa fa-shield"></i>
      <div>
        <strong>Private Faculty Collaboration Area:</strong> This meeting room is exclusive to teachers, instructors, and department heads. Students cannot see this page, receive invitations, or join any meeting hosted here.
      </div>
    </div>

    <?php 
    $endedParam = trim($_GET['ended'] ?? '');
    $endedDisplayCode = ($endedParam !== '1' && $endedParam !== '') ? $endedParam : trim($_GET['code'] ?? '');
    if(!empty($endedParam)): 
    ?>
    <div class="alert alert-info" style="border-radius:10px;background:#e0f2fe;color:#0369a1;border:1px solid #bae6fd;padding:12px 18px;margin-bottom:18px;display:flex;align-items:center;gap:12px;">
      <i class="fa fa-info-circle" style="font-size:20px;"></i>
      <div>
        <strong>Meeting Session Ended:</strong> The faculty meeting for code <strong><?php echo htmlspecialchars($endedDisplayCode); ?></strong> has ended. This 6-digit code has been released and is now available to be scheduled or used again.
      </div>
    </div>
    <?php endif; ?>

    <?php if(isset($_GET['notstarted'])): ?>
    <div class="alert alert-warning" style="border-radius:10px;background:#fffbeb;color:#b45309;border:1px solid #fde68a;padding:12px 18px;margin-bottom:18px;display:flex;align-items:center;gap:12px;">
      <i class="fa fa-clock-o" style="font-size:20px;"></i>
      <div>
        <strong>Meeting Not Started:</strong> The faculty meeting for code <strong><?php echo htmlspecialchars(trim($_GET['notstarted'])); ?></strong> has not been started yet by the Department Head. Teachers can only join once the meeting is started.
      </div>
    </div>
    <?php endif; ?>

    <?php if(isset($_GET['notfound'])): ?>
    <div class="alert alert-danger" style="border-radius:10px;background:#fee2e2;color:#dc2626;border:1px solid #fecaca;padding:12px 18px;margin-bottom:18px;display:flex;align-items:center;gap:12px;">
      <i class="fa fa-exclamation-triangle" style="font-size:20px;"></i>
      <div>
        <strong>Meeting Not Found:</strong> No active meeting was found for code <strong><?php echo htmlspecialchars(trim($_GET['notfound'])); ?></strong>. Teachers can only join existing active meetings.
      </div>
    </div>
    <?php endif; ?>

    <?php if(isset($_GET['invalid'])): ?>
    <div class="alert alert-danger" style="border-radius:10px;background:#fee2e2;color:#dc2626;border:1px solid #fecaca;padding:12px 18px;margin-bottom:18px;display:flex;align-items:center;gap:12px;">
      <i class="fa fa-exclamation-triangle" style="font-size:20px;"></i>
      <div>
        <strong>Invalid Meeting Code:</strong> Faculty meeting codes must consist of exactly 6 digits (numbers only).
      </div>
    </div>
    <?php endif; ?>

    <!-- Hero Card -->
    <div class="fm-hero">
      <i class="fa fa-video-camera fm-hero-bg"></i>
      <div class="fm-hero-badge"><i class="fa fa-lock"></i> Faculty &amp; Staff Only</div>
      <h2>Faculty Video Conference &amp; Lounge</h2>
      <p>Host instant video meetings with fellow educators, hold department planning sessions, or collaborate on curriculum without student interruptions.</p>
      
      <div class="fm-hero-actions">
        <?php if($isDeptHead): ?>
        <button type="button" class="btn-fm-primary" onclick="startInstantMeeting()">
          <i class="fa fa-bolt"></i> Start Instant Meeting
        </button>
        <?php endif; ?>

        <?php if($hasMyScheduled): ?>
        <button type="button" class="btn-fm-outline" onclick="alertAlreadyScheduled()" style="background:rgba(255,255,255,.12);border-color:rgba(255,255,255,.35);color:#fff;" title="You already have an active scheduled meeting. You must delete or end it before scheduling a new one.">
          <i class="fa fa-calendar-check-o"></i> You Have a Scheduled Meeting
        </button>
        <?php else: ?>
        <button type="button" class="btn-fm-outline" data-toggle="modal" data-target="#scheduleModal">
          <i class="fa fa-calendar-plus-o"></i> Schedule Faculty Meeting
        </button>
        <?php endif; ?>

        <form class="fm-join-box" onsubmit="handleJoinByCode(event)">
          <input type="text" class="fm-join-input" id="joinCodeInput" placeholder="ENTER 6-DIGIT CODE" maxlength="6" pattern="[0-9]{6}" oninput="this.value=this.value.replace(/[^0-9]/g,'').slice(0,6)" required>
          <button type="submit" class="fm-join-btn"><i class="fa fa-arrow-right"></i> Join</button>
        </form>
      </div>
    </div>

    <!-- Active Meetings Section -->
    <div class="fm-section-title">
      <span><i class="fa fa-dot-circle-o text-danger"></i> Active Faculty Meetings (<?php echo count($liveMeetings); ?>)</span>
      <button class="btn btn-xs btn-default" onclick="location.reload()" style="font-size:11px;font-weight:600;"><i class="fa fa-refresh"></i> Refresh</button>
    </div>

    <?php if(empty($liveMeetings)): ?>
      <div class="fm-empty">
        <i class="fa fa-video-camera"></i>
        <h4>No Active Faculty Meetings Right Now</h4>
        <p>Click "Start Instant Meeting" above to start an instant collaboration session with your colleagues.</p>
      </div>
    <?php else: ?>
      <div class="fm-card-grid">
        <?php foreach($liveMeetings as $lm): 
          $isMyMeeting = (strcasecmp($lm['host_teacher_code'] ?? '', $tc) === 0 || $isDeptHead);
          $invArr = !empty($lm['invited_teachers']) ? (json_decode($lm['invited_teachers'], true) ?: []) : [];
          $invCount = count($invArr);
        ?>
        <div class="fm-card">
          <div class="fm-card-top">
            <span class="fm-live-pill"><span class="fm-live-dot"></span> LIVE NOW</span>
            <?php if($isMyMeeting): ?>
            <span class="fm-card-code"><?php echo htmlspecialchars($lm['meeting_code']); ?></span>
            <?php endif; ?>
          </div>
          <h4 class="fm-card-title"><?php echo htmlspecialchars($lm['title']); ?></h4>
          <p class="fm-card-desc"><?php echo htmlspecialchars($lm['description'] ?: 'Teacher-only discussion and collaboration room.'); ?></p>
          <div class="fm-card-meta">
            <span><i class="fa fa-user"></i> <?php echo htmlspecialchars($lm['host_name']); ?></span>
            <span><i class="fa fa-building-o"></i> <?php echo htmlspecialchars($lm['department'] ?: 'Faculty'); ?></span>
            <?php if($invCount > 0): ?>
            <span><i class="fa fa-users text-success"></i> <?php echo $invCount; ?> Teachers Invited</span>
            <?php endif; ?>
          </div>
          <div class="fm-card-actions">
            <button type="button" class="btn-join-room" onclick="openJoinCodeModal('<?php echo htmlspecialchars(addslashes($lm['title'])); ?>', '<?php echo htmlspecialchars(addslashes($lm['host_name'])); ?>')">
              <i class="fa fa-key"></i> Enter Code to Join
            </button>
            <?php if($isMyMeeting): ?>
            <button class="btn btn-default btn-sm" onclick="copyMeetingLink('<?php echo htmlspecialchars($lm['meeting_code']); ?>')" title="Copy Link" style="padding:7px 11px;">
              <i class="fa fa-copy"></i>
            </button>
            <button class="btn-end-room" onclick="endThisMeeting('<?php echo htmlspecialchars($lm['meeting_code']); ?>')" title="End meeting for all participants">
              <i class="fa fa-stop-circle"></i> End
            </button>
            <?php endif; ?>
          </div>
        </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>

    <!-- Scheduled Meetings Section -->
    <div class="fm-section-title" style="margin-top:28px;">
      <span><i class="fa fa-calendar text-primary"></i> Scheduled Faculty Meetings (<?php echo count($scheduledMeetings); ?>)</span>
    </div>

    <?php if(empty($scheduledMeetings)): ?>
      <div class="fm-empty">
        <i class="fa fa-calendar-o"></i>
        <h4>No Scheduled Meetings</h4>
        <p>Plan ahead by clicking "Schedule Faculty Meeting" to set up department conferences or committee reviews.</p>
      </div>
    <?php else: ?>
      <div class="fm-card-grid">
        <?php foreach($scheduledMeetings as $sm): 
          $isMyMeeting = (strcasecmp($sm['host_teacher_code'] ?? '', $tc) === 0 || $isDeptHead);
          $schedTimeStr = $sm['scheduled_at'] ? date('M j, Y • g:i A', strtotime($sm['scheduled_at'])) : 'Upcoming';
          $invArr = !empty($sm['invited_teachers']) ? (json_decode($sm['invited_teachers'], true) ?: []) : [];
          $invCount = count($invArr);
        ?>
        <div class="fm-card">
          <div class="fm-card-top">
            <span class="fm-sched-pill"><i class="fa fa-clock-o"></i> <?php echo $schedTimeStr; ?></span>
            <?php if($isMyMeeting): ?>
            <span class="fm-card-code"><?php echo htmlspecialchars($sm['meeting_code']); ?></span>
            <?php endif; ?>
          </div>
          <h4 class="fm-card-title"><?php echo htmlspecialchars($sm['title']); ?></h4>
          <p class="fm-card-desc"><?php echo htmlspecialchars($sm['description'] ?: 'Scheduled faculty meeting.'); ?></p>
          <div class="fm-card-meta">
            <span><i class="fa fa-user"></i> <?php echo htmlspecialchars($sm['host_name']); ?></span>
            <span><i class="fa fa-building-o"></i> <?php echo htmlspecialchars($sm['department'] ?: 'Faculty'); ?></span>
            <?php if($invCount > 0): ?>
            <span><i class="fa fa-users text-success"></i> <?php echo $invCount; ?> Teachers Invited</span>
            <?php endif; ?>
          </div>
          <div class="fm-card-actions">
            <?php if($isMyMeeting): ?>
            <a href="<?php echo cenlearn_base_url(); ?>/meeting_room?code=<?php echo urlencode($sm['meeting_code']); ?>" class="btn-join-room">
              <i class="fa fa-play"></i> Start Session
            </a>
            <button class="btn btn-default btn-sm" onclick="copyMeetingLink('<?php echo htmlspecialchars($sm['meeting_code']); ?>')" title="Copy Link" style="padding:7px 11px;">
              <i class="fa fa-copy"></i>
            </button>
            <button class="btn btn-default btn-sm text-danger" onclick="deleteThisMeeting('<?php echo htmlspecialchars($sm['meeting_code']); ?>')" title="Cancel / Delete" style="padding:7px 11px;">
              <i class="fa fa-trash"></i>
            </button>
            <?php else: ?>
            <button type="button" class="btn btn-sm btn-default disabled" style="cursor:not-allowed;color:#64748b;background:#f1f5f9;border-color:#e2e8f0;padding:8px 14px;border-radius:8px;font-weight:600;" title="Waiting for Department Head or host to start this session">
              <i class="fa fa-clock-o"></i> Waiting for Host to Start
            </button>
            <?php endif; ?>
          </div>
        </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>

  </div>
</div>

<!-- MODAL: SCHEDULE FACULTY MEETING (WITH TEACHER SELECTION) -->
<div class="modal fade" id="scheduleModal" tabindex="-1" role="dialog" aria-hidden="true" style="z-index:99999;">
  <div class="modal-dialog" role="document" style="max-width:560px;margin-top:40px;">
    <div class="modal-content" style="border-radius:12px;overflow:hidden;border:none;box-shadow:0 12px 35px rgba(0,0,0,.25);">
      <div class="modal-header" style="background:linear-gradient(135deg,#059669,#10b981);padding:14px 20px;border-bottom:none;display:flex;align-items:center;justify-content:space-between;">
        <h4 class="modal-title" style="color:#fff;margin:0;font-size:15px;font-weight:700;display:flex;align-items:center;gap:8px;">
          <i class="fa fa-video-camera"></i> Schedule Faculty Meeting Session
        </h4>
        <button type="button" class="close" data-dismiss="modal" aria-label="Close" style="color:#fff;opacity:.9;background:rgba(255,255,255,.2);width:26px;height:26px;border-radius:6px;display:inline-flex;align-items:center;justify-content:center;text-shadow:none;border:none;font-size:18px;margin:0;outline:none;cursor:pointer;">&times;</button>
      </div>
      <form id="scheduleMeetingForm" onsubmit="return false;">
        <div class="modal-body" style="padding:22px;background:#f8fafc;">
          <div id="schedMeetingAlert" style="display:none;margin-bottom:14px;padding:10px 14px;border-radius:8px;font-size:12.5px;font-weight:600;"></div>

          <div class="form-group" style="margin-bottom:14px;">
            <label style="display:flex;align-items:center;gap:6px;font-size:12px;color:#475569;font-weight:700;margin-bottom:6px;">
              <i class="fa fa-tag" style="color:#10b981;"></i> Session Title (Optional)
            </label>
            <input type="text" id="schedTitle" name="title" class="form-control" placeholder="e.g. Faculty Meeting &amp; Discussion" style="border-radius:8px;font-size:13px;padding:9px 12px;border:1.5px solid #cbd5e1;height:42px;">
          </div>

          <div class="form-group" style="margin-bottom:14px;">
            <label style="display:flex;align-items:center;justify-content:space-between;font-size:12px;color:#475569;font-weight:700;margin-bottom:6px;">
              <span style="display:flex;align-items:center;gap:6px;">
                <i class="fa fa-key" style="color:#10b981;"></i> Meeting Code (6 Digits) <span style="color:#ef4444;">*</span>
              </span>
              <button type="button" onclick="generateRandom6DigitCode()" class="btn btn-link" style="padding:0;font-size:11.5px;font-weight:700;color:#059669;text-decoration:none;">
                <i class="fa fa-refresh"></i> Generate New Code
              </button>
            </label>
            <input type="text" id="schedCode" name="meeting_code" required maxlength="6" pattern="[0-9]{6}" placeholder="e.g. 583921" oninput="this.value=this.value.replace(/[^0-9]/g,'').slice(0,6)" style="border-radius:8px;font-size:15px;padding:9px 12px;border:1.5px solid #cbd5e1;height:42px;font-family:monospace;letter-spacing:4px;font-weight:700;color:#0f172a;background:#fff;">
            <small style="font-size:11px;color:#64748b;margin-top:4px;display:block;">Must be exactly 6 digits (numbers only). If another meeting is currently using this code, it cannot be used, but once that meeting ends it becomes available again.</small>
          </div>

          <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:14px;">
            <div class="form-group" style="margin-bottom:0;">
              <label style="display:flex;align-items:center;gap:6px;font-size:12px;color:#475569;font-weight:700;margin-bottom:6px;">
                <i class="fa fa-calendar" style="color:#10b981;"></i> Date <span style="color:#ef4444;">*</span>
              </label>
              <input type="date" id="schedDate" name="sched_date" required class="form-control" style="border-radius:8px;font-size:13px;padding:9px 12px;border:1.5px solid #cbd5e1;height:42px;">
            </div>
            <div class="form-group" style="margin-bottom:0;">
              <label style="display:flex;align-items:center;gap:6px;font-size:12px;color:#475569;font-weight:700;margin-bottom:6px;">
                <i class="fa fa-clock-o" style="color:#10b981;"></i> Time <span style="color:#ef4444;">*</span>
              </label>
              <input type="time" id="schedTime" name="sched_time" required class="form-control" style="border-radius:8px;font-size:13px;padding:9px 12px;border:1.5px solid #cbd5e1;height:42px;">
            </div>
          </div>

          <!-- Add Teachers / Faculty Members Section -->
          <div class="form-group" style="margin-bottom:6px;">
            <label style="display:flex;align-items:center;justify-content:space-between;font-size:12px;color:#475569;font-weight:700;margin-bottom:6px;">
              <span style="display:flex;align-items:center;gap:6px;">
                <i class="fa fa-users" style="color:#10b981;"></i> Add Teachers / Faculty to this Session
              </span>
              <span style="display:inline-flex;gap:8px;">
                <button type="button" onclick="selectAllTeachers(true)" class="btn btn-link" style="padding:0;font-size:11px;font-weight:700;color:#059669;text-decoration:none;">Select All</button>
                <span style="color:#cbd5e1;">|</span>
                <button type="button" onclick="selectAllTeachers(false)" class="btn btn-link" style="padding:0;font-size:11px;font-weight:700;color:#64748b;text-decoration:none;">Clear</button>
              </span>
            </label>

            <div style="margin-bottom:6px;">
              <input type="text" id="teacherSearchInput" oninput="filterTeacherSelection(this.value)" placeholder="Search teachers by name or department..." class="form-control" style="font-size:12px;padding:6px 10px;height:34px;border-radius:6px;border:1px solid #cbd5e1;">
            </div>

            <div id="teacherSelectBox" style="max-height:160px;overflow-y:auto;border:1.5px solid #cbd5e1;border-radius:8px;background:#fff;padding:6px 8px;display:flex;flex-direction:column;gap:4px;">
              <?php if(empty($allTeachers)): ?>
                <div style="font-size:12px;color:#94a3b8;text-align:center;padding:12px 0;">No other teachers found in system.</div>
              <?php else: ?>
                <?php foreach($allTeachers as $tchr): 
                  $tInit = strtoupper(substr($tchr['first_name'] ?? 'T',0,1).substr($tchr['last_name'] ?? 'C',0,1));
                  $tFullName = trim(($tchr['first_name'] ?? '') . ' ' . ($tchr['last_name'] ?? ''));
                  $tDept = $tchr['department'] ?: 'Faculty';
                ?>
                <label class="teacher-select-row" data-name="<?php echo htmlspecialchars(strtolower($tFullName.' '.$tDept)); ?>" style="display:flex;align-items:center;gap:9px;padding:6px 8px;border-radius:6px;margin:0;cursor:pointer;transition:background .15s;font-size:12px;font-weight:500;color:#1e293b;">
                  <input type="checkbox" name="invited_teachers[]" value="<?php echo htmlspecialchars($tchr['user_code']); ?>" class="teacher-invite-chk" style="cursor:pointer;accent-color:#10b981;">
                  <div style="width:26px;height:26px;border-radius:50%;background:linear-gradient(135deg,#10b981,#059669);color:#fff;font-size:10px;font-weight:800;display:flex;align-items:center;justify-content:center;flex-shrink:0;">
                    <?php echo $tInit; ?>
                  </div>
                  <span style="flex:1;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;"><?php echo htmlspecialchars($tFullName); ?></span>
                  <span class="badge" style="background:#f1f5f9;color:#64748b;font-size:10px;font-weight:600;padding:2px 6px;"><?php echo htmlspecialchars($tDept); ?></span>
                </label>
                <?php endforeach; ?>
              <?php endif; ?>
            </div>
            <small style="font-size:11px;color:#64748b;margin-top:4px;display:block;">Teachers selected here will be added and invited to this faculty meeting.</small>
          </div>

        </div>
        <div class="modal-footer" style="padding:14px 22px;background:#fff;border-top:1px solid #e2e8f0;display:flex;align-items:center;justify-content:space-between;">
          <button type="button" class="btn btn-default" data-dismiss="modal" style="border-radius:8px;font-size:13px;font-weight:600;padding:8px 16px;">Cancel</button>
          <div style="display:inline-flex;gap:8px;">
            <button type="button" class="btn" id="btnSaveFacultySched" onclick="submitFacultySchedule(false)" style="background:#0284c7;color:#fff;border-radius:8px;font-size:12.5px;font-weight:700;padding:8px 16px;border:none;cursor:pointer;display:inline-flex;align-items:center;gap:6px;">
              <i class="fa fa-calendar-check-o"></i> Save Schedule
            </button>
            <?php if($isDeptHead): ?>
            <button type="button" class="btn" id="btnStartFacultyNow" onclick="submitFacultySchedule(true)" style="background:#059669;color:#fff;border-radius:8px;font-size:12.5px;font-weight:700;padding:8px 16px;border:none;cursor:pointer;display:inline-flex;align-items:center;gap:6px;">
              <i class="fa fa-play"></i> Start Meeting Now
            </button>
            <?php endif; ?>
          </div>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- MODAL: ENTER CODE BEFORE JOINING MEETING -->
<div class="modal fade" id="joinCodeModal" tabindex="-1" role="dialog" aria-hidden="true" style="z-index:99999;">
  <div class="modal-dialog" role="document" style="max-width:440px;margin-top:70px;">
    <div class="modal-content" style="border-radius:14px;overflow:hidden;border:none;box-shadow:0 12px 35px rgba(0,0,0,.25);">
      <div class="modal-header" style="background:linear-gradient(135deg,#059669,#10b981);padding:14px 20px;border-bottom:none;display:flex;align-items:center;justify-content:space-between;">
        <h4 class="modal-title" style="color:#fff;margin:0;font-size:15px;font-weight:700;display:flex;align-items:center;gap:8px;">
          <i class="fa fa-key"></i> Enter Code to Join Meeting
        </h4>
        <button type="button" class="close" data-dismiss="modal" aria-label="Close" style="color:#fff;opacity:.9;background:rgba(255,255,255,.2);width:26px;height:26px;border-radius:6px;display:inline-flex;align-items:center;justify-content:center;text-shadow:none;border:none;font-size:18px;margin:0;outline:none;cursor:pointer;">&times;</button>
      </div>
      <div class="modal-body" style="padding:22px;background:#f8fafc;">
        <div id="joinModalTargetInfo" style="background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:12px 14px;margin-bottom:16px;">
          <div id="joinModalTitle" style="font-weight:700;color:#1e293b;font-size:14px;margin-bottom:4px;">Faculty Meeting</div>
          <div id="joinModalHost" style="font-size:12px;color:#64748b;"></div>
        </div>

        <div id="joinModalAlert" style="display:none;margin-bottom:14px;padding:10px 14px;border-radius:8px;font-size:12.5px;font-weight:600;background:#fee2e2;color:#dc2626;border:1px solid #fecaca;"></div>

        <div class="form-group" style="margin-bottom:18px;">
          <label style="display:flex;align-items:center;gap:6px;font-size:12.5px;color:#334155;font-weight:700;margin-bottom:8px;">
            <i class="fa fa-lock text-success"></i> Enter 6-Digit Meeting Code:
          </label>
          <input type="text" id="modalInputCode" class="form-control" placeholder="000000" maxlength="6" pattern="[0-9]{6}" style="text-align:center;font-size:24px;font-weight:800;letter-spacing:6px;height:52px;border-radius:10px;border:2px solid #cbd5e1;" oninput="this.value=this.value.replace(/[^0-9]/g,'').slice(0,6)" onkeydown="if(event.key==='Enter'){event.preventDefault();submitJoinModal();}">
          <p style="font-size:11.5px;color:#64748b;margin:6px 0 0;text-align:center;">Please enter the 6-digit code for this meeting session to verify and join.</p>
        </div>

        <button type="button" class="btn btn-success btn-block" onclick="submitJoinModal()" style="height:44px;font-weight:700;font-size:14px;border-radius:10px;background:#059669;border-color:#059669;box-shadow:0 4px 12px rgba(5,150,105,.3);">
          <i class="fa fa-video-camera"></i> Join Meeting Session
        </button>
      </div>
    </div>
  </div>
</div>

<script src="<?php echo cenlearn_base_url(); ?>/bower_components/jquery/dist/jquery.min.js"></script>
<script src="<?php echo cenlearn_base_url(); ?>/bower_components/bootstrap/dist/js/bootstrap.min.js"></script>

<script>
var BASE_URL = '<?php echo cenlearn_base_url(); ?>';

function openSidebar(){
  document.getElementById('sidebar').classList.add('open');
  document.getElementById('sidebarOverlay').classList.add('active');
}
function closeSidebar(){
  document.getElementById('sidebar').classList.remove('open');
  document.getElementById('sidebarOverlay').classList.remove('active');
}

function startInstantMeeting(){
  var title = prompt("Enter meeting title (or leave blank for default):", "Faculty Meeting - " + new Date().toLocaleTimeString([], {hour: '2-digit', minute:'2-digit'}));
  if (title === null) return;

  $.ajax({
    url: BASE_URL + '/meeting_room?api=create_instant',
    method: 'POST',
    data: { title: title },
    dataType: 'json',
    success: function(res){
      if(res.success && res.code){
        window.location.href = BASE_URL + '/meeting_room?code=' + encodeURIComponent(res.code);
      } else {
        alert(res.msg || 'Failed to start instant meeting.');
      }
    },
    error: function(){
      alert('Network error while starting instant meeting.');
    }
  });
}

function openJoinCodeModal(title, hostName){
  $('#joinModalTitle').text(title || 'Faculty Meeting');
  $('#joinModalHost').html('<i class="fa fa-user"></i> Host: ' + (hostName || 'Faculty Host'));
  $('#modalInputCode').val('');
  $('#joinModalAlert').hide();
  $('#joinCodeModal').modal('show');
  setTimeout(function(){ $('#modalInputCode').focus(); }, 400);
}

function submitJoinModal(){
  var entered = $('#modalInputCode').val().trim();
  if(!entered || !/^\d{6}$/.test(entered)){
    $('#joinModalAlert').text('Please enter a valid 6-digit meeting code.').show();
    $('#modalInputCode').focus();
    return;
  }
  window.location.href = BASE_URL + '/meeting_room?code=' + encodeURIComponent(entered);
}

function alertAlreadyScheduled(){
  alert('You already have an active scheduled faculty meeting session. Each teacher can have only one scheduled meeting at a time. Please delete or start & end your current session before scheduling a new one.');
}

function handleJoinByCode(e){
  e.preventDefault();
  var code = document.getElementById('joinCodeInput').value.trim();
  if(!code) return;
  if(!/^\d{6}$/.test(code)){
    alert('Please enter a valid 6-digit meeting code (numbers only, e.g. 583921).');
    return;
  }
  window.location.href = BASE_URL + '/meeting_room?code=' + encodeURIComponent(code);
}

function generateRandom6DigitCode(){
  var random6 = Math.floor(100000 + Math.random() * 900000).toString();
  $('#schedCode').val(random6);
}

function filterTeacherSelection(query){
  query = (query || '').toLowerCase().trim();
  $('.teacher-select-row').each(function(){
    var name = $(this).data('name') || '';
    if(!query || name.indexOf(query) !== -1){
      $(this).show();
    } else {
      $(this).hide();
    }
  });
}

function selectAllTeachers(select){
  $('.teacher-invite-chk').prop('checked', select);
}

$('#scheduleModal').on('show.bs.modal', function(){
  var now = new Date();
  var yyyy = now.getFullYear();
  var mm = String(now.getMonth() + 1).padStart(2, '0');
  var dd = String(now.getDate()).padStart(2, '0');
  var hh = String(now.getHours()).padStart(2, '0');
  var min = String(now.getMinutes()).padStart(2, '0');

  if(!$('#schedDate').val()){
    $('#schedDate').val(yyyy + '-' + mm + '-' + dd);
  }
  $('#schedDate').attr('min', yyyy + '-' + mm + '-' + dd);
  if(!$('#schedTime').val()){
    $('#schedTime').val(hh + ':' + min);
  }
  $('#schedTitle').val('');
  $('#teacherSearchInput').val('');
  $('.teacher-select-row').show();
  $('.teacher-invite-chk').prop('checked', false);
  generateRandom6DigitCode();
  $('#schedMeetingAlert').hide();
  $('#btnSaveFacultySched').prop('disabled', false).html('<i class="fa fa-calendar-check-o"></i> Save Schedule');
  $('#btnStartFacultyNow').prop('disabled', false).html('<i class="fa fa-play"></i> Start Meeting Now');
});

function submitFacultySchedule(startImmediately){
  var title = ($('#schedTitle').val() || '').trim();
  var codeVal = ($('#schedCode').val() || '').trim();
  var dayVal = $('#schedDate').val();
  var timeVal = $('#schedTime').val();

  if(!/^\d{6}$/.test(codeVal)){
    $('#schedMeetingAlert').removeClass('alert-success').addClass('alert-danger').css({
      'background': '#fee2e2', 'color': '#dc2626', 'border': '1px solid #fecaca', 'display': 'block'
    }).text('Meeting Code must be exactly 6 digits (numbers only, e.g. 583921).').show();
    $('#schedCode').focus();
    return;
  }

  if(!dayVal || !timeVal){
    $('#schedMeetingAlert').removeClass('alert-success').addClass('alert-danger').css({
      'background': '#fee2e2', 'color': '#dc2626', 'border': '1px solid #fecaca', 'display': 'block'
    }).text('Please select both a scheduled date and time.').show();
    return;
  }

  var selectedTeachers = [];
  $('.teacher-invite-chk:checked').each(function(){
    selectedTeachers.push($(this).val());
  });

  var combinedDate = dayVal + 'T' + timeVal;
  if(!title){
    var d = new Date(combinedDate);
    var options = { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit', hour12: true };
    title = 'Faculty Meeting: ' + d.toLocaleString('en-US', options);
  }

  var postBtn = startImmediately ? $('#btnStartFacultyNow') : $('#btnSaveFacultySched');
  postBtn.prop('disabled', true).html('<i class="fa fa-spinner fa-spin"></i> Processing...');

  $.ajax({
    url: BASE_URL + '/meeting_room?api=schedule',
    method: 'POST',
    data: {
      title: title,
      meeting_code: codeVal,
      scheduled_at: combinedDate,
      invited_teachers: JSON.stringify(selectedTeachers),
      status: startImmediately ? 'active' : 'scheduled'
    },
    dataType: 'json',
    success: function(res){
      if(res.success && res.code){
        if(startImmediately){
          window.location.href = BASE_URL + '/meeting_room?code=' + encodeURIComponent(res.code);
        } else {
          $('#scheduleModal').modal('hide');
          location.reload();
        }
      } else {
        postBtn.prop('disabled', false).html(startImmediately ? '<i class="fa fa-play"></i> Start Meeting Now' : '<i class="fa fa-calendar-check-o"></i> Save Schedule');
        $('#schedMeetingAlert').removeClass('alert-success').addClass('alert-danger').css({
          'background': '#fee2e2', 'color': '#dc2626', 'border': '1px solid #fecaca', 'display': 'block'
        }).text(res.msg || 'Could not schedule meeting.').show();
      }
    },
    error: function(){
      postBtn.prop('disabled', false).html(startImmediately ? '<i class="fa fa-play"></i> Start Meeting Now' : '<i class="fa fa-calendar-check-o"></i> Save Schedule');
      $('#schedMeetingAlert').removeClass('alert-success').addClass('alert-danger').css({
        'background': '#fee2e2', 'color': '#dc2626', 'border': '1px solid #fecaca', 'display': 'block'
      }).text('Server error while scheduling meeting.').show();
    }
  });
}

function endThisMeeting(code){
  if(!confirm('Are you sure you want to end this faculty meeting for all participants?')) return;
  $.ajax({
    url: BASE_URL + '/meeting_room?api=end_meeting',
    method: 'POST',
    data: { code: code },
    dataType: 'json',
    success: function(res){
      if(res.success){
        window.location.href = BASE_URL + '/meeting_room';
      } else {
        alert(res.msg || 'Could not end meeting.');
      }
    }
  });
}

function deleteThisMeeting(code){
  if(!confirm('Delete this scheduled meeting?')) return;
  $.ajax({
    url: BASE_URL + '/meeting_room?api=delete_meeting',
    method: 'POST',
    data: { code: code },
    dataType: 'json',
    success: function(res){
      if(res.success){
        location.reload();
      } else {
        alert(res.msg || 'Could not delete meeting.');
      }
    }
  });
}

function copyMeetingLink(code){
  var link = window.location.origin + BASE_URL + '/meeting_room?code=' + encodeURIComponent(code);
  navigator.clipboard.writeText(link).then(function(){
    alert('Faculty Meeting Link copied to clipboard!\nShare this with other teachers.');
  }).catch(function(){
    prompt('Copy meeting link:', link);
  });
}
</script>
</body>
<?php endif; ?>

</html>
