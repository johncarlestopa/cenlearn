<?php
include '../includes/session.php';
include '../includes/conn.php';
include_once '../includes/programs.php';

// STRICT SECURITY CHECK: Teachers, department heads, admins, and students can access the meeting room.
$role = strtoupper($user['user_group'] ?? '');
if (!in_array($role, ['TEACHER', 'ADMIN', 'SUPERADMIN', 'HEAD', 'DEPT_HEAD', 'STUDENT'])) {
    header('Location: ' . cenlearn_base_url() . '/dashboard');
    exit;
}
$isStudent = ($role === 'STUDENT');

$tc = $conn->real_escape_string($user['user_code'] ?? '');
$isDeptHead = in_array($role, ['ADMIN', 'SUPERADMIN', 'HEAD', 'DEPT_HEAD']);
$userDept = $conn->real_escape_string($user['department'] ?? ($user['program_code'] ?? ($isStudent ? 'Student' : 'Faculty')));
$initials = $user['initials'] ?? (strtoupper(substr($user['first_name'] ?? ($isStudent ? 'S' : 'T'),0,1).substr($user['last_name'] ?? 'U',0,1)) ?: ($isStudent ? 'ST' : 'TC'));
$displayName = $user['display_name'] ?? (trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')) ?: ($isStudent ? 'Student' : 'Teacher'));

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

// Self-healing Meeting Attendance table to track all educators/participants who join meetings
@$conn->query("
    CREATE TABLE IF NOT EXISTS `teacher_meeting_attendance` (
        `id` int(11) NOT NULL AUTO_INCREMENT,
        `meeting_code` varchar(64) NOT NULL,
        `meeting_title` varchar(255) DEFAULT '',
        `user_code` varchar(50) NOT NULL,
        `name` varchar(150) NOT NULL,
        `department` varchar(100) DEFAULT '',
        `role` varchar(50) DEFAULT 'TEACHER',
        `joined_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `left_at` datetime DEFAULT NULL,
        `duration_minutes` int(11) DEFAULT 0,
        `last_seen` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        KEY `idx_mcode` (`meeting_code`),
        KEY `idx_user` (`user_code`),
        KEY `idx_joined` (`joined_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

// Backfill hosts from existing teacher_meetings if attendance table is empty
$chkAttCount = $conn->query("SELECT COUNT(*) AS c FROM teacher_meeting_attendance");
if ($chkAttCount && intval($chkAttCount->fetch_assoc()['c'] ?? 0) === 0) {
    @$conn->query("
        INSERT INTO teacher_meeting_attendance (meeting_code, meeting_title, user_code, name, department, role, joined_at, left_at, duration_minutes, last_seen)
        SELECT meeting_code, title, host_teacher_code, host_name, department, 'HOST', created_at, DATE_ADD(created_at, INTERVAL 20 MINUTE), 20, DATE_ADD(created_at, INTERVAL 20 MINUTE)
        FROM teacher_meetings
        WHERE host_teacher_code != ''
    ");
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
        $title = trim($_POST['title'] ?? '') ?: (($isStudent ? 'Study Session - ' : 'Faculty Meeting - ') . date('M j, Y g:i A'));
        $dept = trim($_POST['department'] ?? '') ?: ($userDept ?: ($isStudent ? 'Student' : 'General Faculty'));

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

        // Strict schedule: If scheduled time is in the future, status MUST be 'scheduled'
        if (!empty($sched) && strtotime($sched) > time()) {
            $status = 'scheduled';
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
            // Mark end time for remaining open attendance records
            $conn->query("UPDATE teacher_meeting_attendance SET left_at=IF(left_at IS NULL, NOW(), left_at), duration_minutes=GREATEST(1, TIMESTAMPDIFF(MINUTE, joined_at, IF(left_at IS NULL, NOW(), left_at))) WHERE meeting_code='" . $conn->real_escape_string($code) . "' AND left_at IS NULL");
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

            // Track attendance in teacher_meeting_attendance
            $userRole = strtoupper(trim($user['user_group'] ?? 'TEACHER'));
            $mTitle = '';
            $tq = $conn->query("SELECT title, host_teacher_code FROM teacher_meetings WHERE meeting_code='$code' LIMIT 1");
            if ($tq && $tq->num_rows > 0) {
                $tRow = $tq->fetch_assoc();
                $mTitle = $conn->real_escape_string($tRow['title'] ?? '');
                if (strcasecmp($tRow['host_teacher_code'] ?? '', $tc) === 0) {
                    $userRole = 'HOST';
                }
            }
            $chkAtt = $conn->query("SELECT id, joined_at FROM teacher_meeting_attendance WHERE meeting_code='$code' AND user_code='$tc' AND (left_at IS NULL OR joined_at > (NOW() - INTERVAL 12 HOUR)) ORDER BY id DESC LIMIT 1");
            if ($chkAtt && $chkAtt->num_rows > 0) {
                $attRow = $chkAtt->fetch_assoc();
                $attId = intval($attRow['id']);
                $conn->query("UPDATE teacher_meeting_attendance SET last_seen=NOW(), left_at=NULL, duration_minutes=GREATEST(1, TIMESTAMPDIFF(MINUTE, joined_at, NOW())) WHERE id=$attId");
            } else {
                $conn->query("INSERT INTO teacher_meeting_attendance (meeting_code, meeting_title, user_code, name, department, role, joined_at, last_seen) VALUES ('$code', '$mTitle', '$tc', '$pName', '$pDept', '$userRole', NOW(), NOW())");
            }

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
            // Purge peers inactive for more than 35 seconds
            $conn->query("DELETE FROM teacher_meeting_peers WHERE meeting_code='$code' AND last_seen < (NOW() - INTERVAL 35 SECOND)");

            // Auto-end meeting if no active peers remain (0 participants, 35s grace period)
            $conn->query("
                UPDATE teacher_meetings tm 
                SET tm.status = 'ended' 
                WHERE tm.meeting_code = '$code' 
                  AND tm.status = 'active' 
                  AND tm.created_at < (NOW() - INTERVAL 35 SECOND) 
                  AND NOT EXISTS (
                      SELECT 1 FROM teacher_meeting_peers tmp 
                      WHERE tmp.meeting_code = tm.meeting_code 
                        AND tmp.last_seen >= (NOW() - INTERVAL 35 SECOND)
                  )
            ");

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

            // Update attendance duration and last seen
            $conn->query("UPDATE teacher_meeting_attendance SET last_seen=NOW(), duration_minutes=GREATEST(1, TIMESTAMPDIFF(MINUTE, joined_at, NOW())) WHERE meeting_code='$code' AND user_code='$tc' AND (left_at IS NULL OR joined_at > (NOW() - INTERVAL 12 HOUR)) ORDER BY id DESC LIMIT 1");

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
            // Update leave time in attendance
            $conn->query("UPDATE teacher_meeting_attendance SET left_at=NOW(), last_seen=NOW(), duration_minutes=GREATEST(1, TIMESTAMPDIFF(MINUTE, joined_at, NOW())) WHERE meeting_code='$code' AND user_code='$tc' AND left_at IS NULL ORDER BY id DESC LIMIT 1");

            // Purge stale peers
            $conn->query("DELETE FROM teacher_meeting_peers WHERE meeting_code='$code' AND last_seen < (NOW() - INTERVAL 35 SECOND)");
            // If no active peers remain in this room, automatically end the meeting immediately
            $chkRemain = $conn->query("SELECT COUNT(*) AS c FROM teacher_meeting_peers WHERE meeting_code='$code'");
            $remRow = $chkRemain ? $chkRemain->fetch_assoc() : null;
            if (!$remRow || intval($remRow['c']) === 0) {
                $conn->query("UPDATE teacher_meetings SET status='ended' WHERE meeting_code='$code'");
                $conn->query("UPDATE teacher_meeting_attendance SET left_at=IF(left_at IS NULL, NOW(), left_at), duration_minutes=GREATEST(1, TIMESTAMPDIFF(MINUTE, joined_at, IF(left_at IS NULL, NOW(), left_at))) WHERE meeting_code='$code' AND left_at IS NULL");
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
                $insertedId = $stmt->insert_id;
                $stmt->close();
                echo json_encode(['success' => true, 'id' => $insertedId]);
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

    // ── WebRTC: Dynamic STUN / TURN ICE Servers with Cross-Network Relays ──
    if ($apiAction === 'get_ice_servers') {
        $ice = cenlearn_get_live_ice_servers() ?: [];
        $ice[] = [
            'urls' => [
                'turn:openrelay.metered.ca:80',
                'turn:openrelay.metered.ca:443',
                'turn:openrelay.metered.ca:443?transport=tcp',
                'turns:openrelay.metered.ca:443?transport=tcp'
            ],
            'username' => 'openrelay',
            'credential' => 'openrelay'
        ];
        echo json_encode(['success' => true, 'iceServers' => $ice]);
        exit;
    }

    // ── Attendance: Retrieve meeting attendance records & participants ──
    if ($apiAction === 'get_meeting_attendance') {
        $code = $conn->real_escape_string(trim($_GET['meeting_code'] ?? ''));
        $where = "";
        if ($code) {
            $chkUserAtt = $conn->query("SELECT 1 FROM teacher_meeting_attendance WHERE meeting_code = '$code' AND UPPER(TRIM(user_code)) = UPPER(TRIM('$tc')) LIMIT 1");
            if (!$chkUserAtt || $chkUserAtt->num_rows === 0) {
                echo json_encode(['success' => false, 'msg' => 'You can only view attendance records for meetings you attended.', 'attendance' => []]);
                exit;
            }
            $where = "WHERE a.meeting_code = '$code'";
        } else {
            $where = "WHERE EXISTS (SELECT 1 FROM teacher_meeting_attendance ua WHERE ua.meeting_code = a.meeting_code AND UPPER(TRIM(ua.user_code)) = UPPER(TRIM('$tc')))";
        }

        $res = $conn->query("
            SELECT a.*, 
                   COALESCE(NULLIF(a.meeting_title, ''), m.title, CONCAT('Meeting ', a.meeting_code)) AS display_title,
                   m.host_name, m.status AS meeting_status
            FROM teacher_meeting_attendance a
            LEFT JOIN teacher_meetings m ON a.meeting_code = m.meeting_code
            $where
            ORDER BY a.joined_at DESC
            LIMIT 300
        ");

        $list = [];
        if ($res) {
            while ($r = $res->fetch_assoc()) {
                $dur = (int)$r['duration_minutes'];
                if ($dur <= 0 && !empty($r['joined_at'])) {
                    $endTs = !empty($r['left_at']) ? strtotime($r['left_at']) : strtotime($r['last_seen'] ?? 'now');
                    $dur = max(1, round(($endTs - strtotime($r['joined_at'])) / 60));
                }
                $list[] = [
                    'id'               => (int)$r['id'],
                    'meeting_code'     => $r['meeting_code'],
                    'meeting_title'    => $r['display_title'],
                    'host_name'        => $r['host_name'] ?? '',
                    'user_code'        => $r['user_code'],
                    'name'             => $r['name'],
                    'department'       => $r['department'],
                    'role'             => $r['role'],
                    'joined_at'        => $r['joined_at'],
                    'left_at'          => $r['left_at'],
                    'duration_minutes' => $dur,
                    'status'           => $r['meeting_status'] ?? ''
                ];
            }
        }
        echo json_encode(['success' => true, 'attendance' => $list]);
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
        // Strict schedule check: If scheduled for future time, cannot start or join before schedule
        if (!empty($activeMeeting['scheduled_at'])) {
            $schedTs = strtotime($activeMeeting['scheduled_at']);
            if ($schedTs > time()) {
                header("Location: " . cenlearn_base_url() . "/meeting_room?err=early&sched=" . urlencode(date('M d, Y • g:i A', $schedTs)) . "&title=" . urlencode($activeMeeting['title']));
                exit;
            }
        }
        // If scheduled and scheduled time has arrived, activating the room
        if ($activeMeeting['status'] === 'scheduled') {
            $conn->query("UPDATE teacher_meetings SET status='active' WHERE id=" . intval($activeMeeting['id']));
            $activeMeeting['status'] = 'active';
        }
    } else {
        $endedQ = $conn->query("SELECT * FROM teacher_meetings WHERE meeting_code='$escCode' AND status='ended' LIMIT 1");
        if ($endedQ && $endedQ->num_rows > 0) {
            header("Location: " . cenlearn_base_url() . "/meeting_room?ended=1");
            exit;
        } else {
            if (!preg_match('/^\d{6}$/', $currentRoomCode)) {
                header("Location: " . cenlearn_base_url() . "/meeting_room?invalid=1");
                exit;
            }
            $conn->query("DELETE FROM teacher_meetings WHERE meeting_code='$escCode' AND status='ended'");
            $autoTitle = ($isStudent ? 'Meeting Room (' : 'Faculty Room (') . htmlspecialchars($currentRoomCode) . ')';
            $autoDept = $userDept ?: ($isStudent ? 'Student' : 'General Faculty');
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

    if ($activeMeeting) {
        // Record current user in teacher_meeting_attendance immediately upon entering room
        $escActCode = $conn->real_escape_string($activeMeeting['meeting_code']);
        $mTitleEsc = $conn->real_escape_string($activeMeeting['title'] ?? '');
        $pNameEsc = $conn->real_escape_string($displayName);
        $pDeptEsc = $conn->real_escape_string($userDept ?: 'Faculty');
        $uRole = strtoupper(trim($user['user_group'] ?? 'TEACHER'));
        if (strcasecmp($activeMeeting['host_teacher_code'] ?? '', $tc) === 0) {
            $uRole = 'HOST';
        }
        $chkAttInit = $conn->query("SELECT id FROM teacher_meeting_attendance WHERE meeting_code='$escActCode' AND user_code='$tc' AND (left_at IS NULL OR joined_at > (NOW() - INTERVAL 12 HOUR)) LIMIT 1");
        if (!$chkAttInit || $chkAttInit->num_rows === 0) {
            $conn->query("INSERT INTO teacher_meeting_attendance (meeting_code, meeting_title, user_code, name, department, role, joined_at, last_seen) VALUES ('$escActCode', '$mTitleEsc', '$tc', '$pNameEsc', '$pDeptEsc', '$uRole', NOW(), NOW())");
        } else {
            $conn->query("UPDATE teacher_meeting_attendance SET last_seen=NOW(), left_at=NULL WHERE meeting_code='$escActCode' AND user_code='$tc' AND (left_at IS NULL OR joined_at > (NOW() - INTERVAL 12 HOUR))");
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

// 1. Any active meeting with future scheduled_at must stay 'scheduled'
@$conn->query("UPDATE teacher_meetings SET status='scheduled' WHERE status='active' AND scheduled_at IS NOT NULL AND scheduled_at > NOW()");

// 2. Purge peers inactive for more than 35 seconds
@$conn->query("DELETE FROM teacher_meeting_peers WHERE last_seen < (NOW() - INTERVAL 35 SECOND)");

// 3. Auto-end active meetings if no one is inside (0 active peers, grace period 35s after start)
@$conn->query("
    UPDATE teacher_meetings tm 
    SET tm.status = 'ended' 
    WHERE tm.status = 'active' 
      AND tm.created_at < (NOW() - INTERVAL 35 SECOND) 
      AND NOT EXISTS (
          SELECT 1 FROM teacher_meeting_peers tmp 
          WHERE tmp.meeting_code = tm.meeting_code 
            AND tmp.last_seen >= (NOW() - INTERVAL 35 SECOND)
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

// ── Query Meeting Attendance Records Summary for Lobby Hub ──
$myAttendedCodes = [];
$myAttQ = $conn->query("SELECT DISTINCT meeting_code FROM teacher_meeting_attendance WHERE UPPER(TRIM(user_code)) = UPPER(TRIM('$tc'))");
if ($myAttQ) {
    while ($ar = $myAttQ->fetch_assoc()) {
        $myAttendedCodes[$ar['meeting_code']] = true;
    }
}

$meetingAttendanceSummary = [];
$meetingSummaryWhere = "WHERE EXISTS (SELECT 1 FROM teacher_meeting_attendance ua WHERE ua.meeting_code = m.meeting_code AND UPPER(TRIM(ua.user_code)) = UPPER(TRIM('$tc')))";
$meetingSummaryQ = $conn->query("
    SELECT m.meeting_code, 
           COALESCE(NULLIF(m.title, ''), CONCAT('Meeting ', m.meeting_code)) AS title,
           m.status, m.host_teacher_code, m.host_name, m.department, m.created_at, m.scheduled_at,
           COUNT(DISTINCT a.user_code) AS attendee_count,
           GROUP_CONCAT(DISTINCT a.name ORDER BY a.joined_at SEPARATOR ', ') AS attendee_names
    FROM teacher_meetings m
    LEFT JOIN teacher_meeting_attendance a ON m.meeting_code = a.meeting_code
    $meetingSummaryWhere
    GROUP BY m.id
    ORDER BY m.created_at DESC
    LIMIT 30
");
if ($meetingSummaryQ) {
    while ($ms = $meetingSummaryQ->fetch_assoc()) {
        $meetingAttendanceSummary[] = $ms;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <title>CenLearn — Bago City College</title>
  <link rel="icon" type="image/png" sizes="32x32" href="<?php echo cenlearn_base_url(); ?>/dist/img/favicon-32x32.png">
  <link rel="icon" type="image/png" sizes="16x16" href="<?php echo cenlearn_base_url(); ?>/dist/img/favicon-16x16.png">
  <link rel="shortcut icon" href="<?php echo cenlearn_base_url(); ?>/dist/img/favicon.ico">
  <link rel="apple-touch-icon" href="<?php echo cenlearn_base_url(); ?>/dist/img/favicon.png">
  <link rel="stylesheet" href="<?php echo cenlearn_base_url(); ?>/bower_components/bootstrap/dist/css/bootstrap.min.css">
  <link rel="stylesheet" href="<?php echo cenlearn_base_url(); ?>/bower_components/font-awesome/css/font-awesome.min.css">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="<?php echo cenlearn_base_url(); ?>/dist/css/cenlearn.css">
  <link rel="stylesheet" href="<?php echo cenlearn_base_url(); ?>/dist/css/cenlearn-teacher-ui.css?v=<?php echo file_exists(__DIR__ . '/../dist/css/cenlearn-teacher-ui.css') ? filemtime(__DIR__ . '/../dist/css/cenlearn-teacher-ui.css') : '3.2'; ?>">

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

    /* ── Screen share / PowerPoint presentation mode layout (Online Class Style) ── */
    #videoGrid.screen-mode {
      display: flex !important;
      flex-direction: row !important;
      gap: 12px !important;
      padding: 12px 14px !important;
      overflow: hidden !important;
      align-items: stretch !important;
      justify-content: stretch !important;
      width: 100% !important;
      height: calc(100vh - 56px) !important;
      max-width: 100% !important;
    }
    
    /* Screen / PowerPoint Main Stage Container */
    .screen-stage-wrap {
      flex: 1 1 0% !important;
      height: 100% !important;
      display: flex !important;
      flex-direction: column !important;
      position: relative !important;
      min-width: 0 !important;
      overflow: hidden !important;
      border-radius: 14px !important;
      transition: flex 0.25s cubic-bezier(0.25, 1, 0.5, 1), width 0.25s cubic-bezier(0.25, 1, 0.5, 1);
      touch-action: pan-y pinch-zoom;
      user-select: none;
      -webkit-user-select: none;
    }

    /* Floating Expand / Theater Mode Button at Top-Center (Matches Picture 1!) */
    .stage-theater-btn {
      position: absolute;
      top: 12px;
      left: 50%;
      transform: translateX(-50%);
      z-index: 25;
      background: rgba(15, 23, 42, 0.85);
      backdrop-filter: blur(12px);
      -webkit-backdrop-filter: blur(12px);
      border: 1px solid rgba(255, 255, 255, 0.16);
      color: #f1f5f9;
      width: 38px;
      height: 38px;
      border-radius: 10px;
      display: flex;
      align-items: center;
      justify-content: center;
      cursor: pointer;
      font-size: 14px;
      box-shadow: 0 4px 16px rgba(0, 0, 0, 0.5);
      transition: all 0.2s cubic-bezier(0.4, 0, 0.2, 1);
    }
    .stage-theater-btn:hover {
      background: rgba(30, 41, 59, 0.95);
      border-color: rgba(56, 189, 248, 0.5);
      color: #38bdf8;
      transform: translateX(-50%) scale(1.08);
    }
    .stage-theater-btn:active {
      transform: translateX(-50%) scale(0.95);
    }

    /* Smooth swipe cue indicator (Centered, never blocking buttons) */
    .swipe-indicator-cue {
      position: absolute;
      top: 16px;
      left: 50%;
      transform: translateX(-50%) translateY(-10px);
      background: rgba(15, 23, 42, 0.92);
      backdrop-filter: blur(14px);
      -webkit-backdrop-filter: blur(14px);
      border: 1px solid rgba(56, 189, 248, 0.45);
      color: #38bdf8;
      padding: 7px 20px;
      border-radius: 99px;
      font-size: 13px;
      font-weight: 700;
      pointer-events: none;
      z-index: 45;
      opacity: 0;
      transition: all 0.22s cubic-bezier(0.22, 1, 0.36, 1);
      box-shadow: 0 6px 24px rgba(0,0,0,0.6);
      display: flex;
      align-items: center;
      gap: 8px;
    }
    .swipe-indicator-cue.show {
      opacity: 1;
      transform: translateX(-50%) translateY(0);
    }

    /* Theater Mode: full stage 100% */
    #videoGrid.screen-mode.theater-mode .screen-students-wrap {
      display: none !important;
      width: 0 !important;
      opacity: 0 !important;
      pointer-events: none !important;
    }
    #videoGrid.screen-mode.theater-mode .screen-stage-wrap {
      flex: 1 1 100% !important;
      width: 100% !important;
      max-width: 100% !important;
    }
    
    /* Screen tile styling inside stage wrapper - Fixed sleek subtle border for PowerPoint presentation */
    #videoGrid.screen-mode .screen-tile,
    .screen-stage-wrap .video-tile.screen-tile,
    .video-tile.screen-tile {
      width: 100% !important;
      height: 100% !important;
      max-height: 100% !important;
      aspect-ratio: auto !important;
      border: 1px solid rgba(255, 255, 255, 0.12) !important; /* Clean subtle border, NO bright green outline */
      background: #060a14 !important;
      box-shadow: 0 10px 30px rgba(0, 0, 0, 0.65) !important;
      border-radius: 14px !important;
      flex: 1 1 100% !important;
      position: relative !important;
      overflow: hidden !important;
      will-change: transform;
      transform: translate3d(0, 0, 0);
      transition: transform 0.25s cubic-bezier(0.25, 1, 0.5, 1);
    }

    /* Presentation streams preserve full 16:9 slide without cropping */
    #videoGrid.screen-mode .video-tile.screen-tile video,
    .screen-stage-wrap .video-tile.screen-tile video,
    #localTile.screen-tile #localVideo,
    #localVideo.is-screen,
    .video-tile.screen-tile video,
    .screen-stage-wrap video {
      transform: none !important;
      -webkit-transform: none !important;
      object-fit: contain !important;
      background: #050811 !important;
      width: 100% !important;
      height: 100% !important;
      border-radius: 12px !important;
      pointer-events: auto !important;
    }
    
    /* Faculty Participant Videos Side Column (Supports 50+ Teachers Seamlessly) */
    .screen-students-wrap {
      flex: 0 0 240px !important;
      width: 240px !important;
      height: 100% !important;
      overflow-y: auto !important;
      overflow-x: hidden !important;
      -webkit-overflow-scrolling: touch !important;
      display: flex !important;
      flex-direction: column !important;
      gap: 10px !important;
      padding-right: 4px !important;
      min-width: 180px !important;
      transition: all 0.2s ease;
    }
    .screen-students-wrap::-webkit-scrollbar {
      width: 6px;
    }
    .screen-students-wrap::-webkit-scrollbar-track {
      background: rgba(15, 23, 42, 0.5);
      border-radius: 4px;
    }
    .screen-students-wrap::-webkit-scrollbar-thumb {
      background: rgba(255, 255, 255, 0.2);
      border-radius: 4px;
    }
    .screen-students-wrap::-webkit-scrollbar-thumb:hover {
      background: rgba(56, 189, 248, 0.5);
    }
    .screen-students-wrap:empty {
      display: none !important;
      width: 0 !important;
      padding: 0 !important;
      margin: 0 !important;
    }
    .screen-students-wrap .video-tile {
      width: 100% !important;
      height: 135px !important;
      min-height: 135px !important;
      aspect-ratio: 16 / 9 !important;
      flex-shrink: 0 !important;
      border-radius: 10px !important;
      border: 1px solid rgba(255, 255, 255, 0.12) !important;
      background: #0b1120 !important;
      transition: transform 0.2s ease, box-shadow 0.2s ease;
    }
    .screen-students-wrap .video-tile:hover {
      border-color: rgba(56, 189, 248, 0.4) !important;
      transform: translateY(-1px);
    }

    /* Presentation header badges and controls - screen presenter badge erased so only slide counter is shown */
    .screen-badge {
      display: none !important;
    }
    .screen-stop-btn {
      position: absolute; top: 12px; right: 14px; z-index: 10;
      background: rgba(239, 68, 68, 0.92); color: #fff;
      padding: 6px 14px; border-radius: 99px; font-size: 12px; font-weight: 700;
      border: 1px solid rgba(255, 255, 255, 0.2); cursor: pointer;
      display: flex; align-items: center; gap: 6px;
      backdrop-filter: blur(8px); transition: all .15s;
      box-shadow: 0 4px 14px rgba(0,0,0,.45);
    }
    .screen-stop-btn:hover { background: #dc2626; transform: scale(1.04); }

    /* Presenter Slide Navigation Arrows (Only active and visible for the presenter) */
    .stage-slide-nav-btn {
      position: absolute;
      top: 50%;
      transform: translateY(-50%);
      z-index: 35 !important;
      background: rgba(15, 23, 42, 0.85) !important;
      backdrop-filter: blur(14px) !important;
      -webkit-backdrop-filter: blur(14px) !important;
      border: 1px solid rgba(255, 255, 255, 0.25) !important;
      color: #38bdf8 !important;
      width: 48px !important;
      height: 74px !important;
      border-radius: 14px !important;
      display: flex !important;
      align-items: center !important;
      justify-content: center !important;
      cursor: pointer !important;
      font-size: 22px !important;
      box-shadow: 0 6px 24px rgba(0, 0, 0, 0.65) !important;
      opacity: 0.88 !important;
      pointer-events: auto !important;
      transition: all 0.2s cubic-bezier(0.4, 0, 0.2, 1) !important;
      user-select: none !important;
      -webkit-user-select: none !important;
    }
    .stage-slide-nav-btn:hover {
      opacity: 1 !important;
      background: rgba(2, 132, 199, 0.95) !important;
      border-color: #38bdf8 !important;
      color: #ffffff !important;
      transform: translateY(-50%) scale(1.1) !important;
      box-shadow: 0 8px 28px rgba(56, 189, 248, 0.5) !important;
    }
    .stage-slide-nav-btn:active {
      transform: translateY(-50%) scale(0.95) !important;
    }
    .stage-slide-nav-btn.nav-prev { left: 16px !important; }
    .stage-slide-nav-btn.nav-next { right: 16px !important; }

    /* Stage PowerPoint Controls & Slide Counter (Open PowerPoint hidden per user request) */
    .stage-ppt-open-btn {
      display: none !important;
    }
    .stage-slide-counter {
      position: absolute;
      top: 12px;
      left: 14px;
      z-index: 36 !important;
      background: rgba(15, 23, 42, 0.9) !important;
      border: 1px solid rgba(56, 189, 248, 0.45) !important;
      color: #38bdf8 !important;
      padding: 6px 14px !important;
      border-radius: 99px !important;
      font-size: 12px !important;
      font-weight: 700 !important;
      display: none !important;
      align-items: center !important;
      gap: 6px !important;
      backdrop-filter: blur(10px) !important;
      box-shadow: 0 4px 14px rgba(0,0,0,.45) !important;
      user-select: none !important;
    }
    .stage-slide-counter.show {
      display: flex !important;
    }
    .stage-ppt-prompt {
      position: absolute;
      bottom: 22px;
      left: 50%;
      transform: translateX(-50%) translateY(20px);
      z-index: 40 !important;
      background: rgba(15, 23, 42, 0.95);
      border: 1px solid rgba(249, 115, 22, 0.5);
      color: #fed7aa;
      padding: 8px 16px;
      border-radius: 12px;
      font-size: 12px;
      font-weight: 600;
      box-shadow: 0 10px 30px rgba(0,0,0,0.7);
      backdrop-filter: blur(12px);
      pointer-events: auto;
      opacity: 0;
      visibility: hidden;
      transition: all 0.25s cubic-bezier(0.22, 1, 0.36, 1);
    }
    .stage-ppt-prompt.show {
      opacity: 1 !important;
      visibility: visible !important;
      transform: translateX(-50%) translateY(0) !important;
    }
    .ppt-interactive-layer {
      position: absolute;
      inset: 0;
      width: 100%;
      height: 100%;
      z-index: 5;
      display: none;
      background-size: contain;
      background-repeat: no-repeat;
      background-position: center;
      background-color: #050811;
      overflow: hidden;
      cursor: pointer;
    }
    .ppt-interactive-layer.active {
      display: block;
    }


    /* Locked Screen Share Button when another faculty member is presenting */
    #btnScreen.locked-by-peer {
      opacity: 0.45 !important;
      cursor: not-allowed !important;
      position: relative;
    }
    #btnScreen.locked-by-peer::after {
      content: '\f023';
      font-family: FontAwesome;
      position: absolute;
      top: -3px;
      right: -3px;
      background: #f59e0b;
      color: #0f172a;
      font-size: 9px;
      width: 16px;
      height: 16px;
      border-radius: 50%;
      display: flex;
      align-items: center;
      justify-content: center;
      font-weight: 900;
      box-shadow: 0 2px 6px rgba(0,0,0,0.5);
    }

    /* Hide any floating meeting code / Faculty Room badge when in screen share mode */
    body.in-call .floating-meeting-code.screen-hidden,
    #videoGrid.screen-mode ~ .floating-meeting-code {
      display: none !important;
    }

    /* Responsive Mobile & Tablet (< 900px) */
    @media (max-width: 900px) {
      #videoGrid.screen-mode {
        flex-direction: column !important;
        gap: 8px !important;
        padding: 8px !important;
      }
      .screen-stage-wrap {
        flex: 1 1 72% !important;
        width: 100% !important;
        min-height: 220px !important;
      }
      .screen-students-wrap {
        flex: 0 0 95px !important;
        width: 100% !important;
        height: 95px !important;
        flex-direction: row !important;
        overflow-x: auto !important;
        overflow-y: hidden !important;
        padding-right: 0 !important;
        min-width: 0 !important;
      }
      .screen-students-wrap .video-tile {
        width: 145px !important;
        height: 100% !important;
        flex-shrink: 0 !important;
      }
    }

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
    /* All camera videos (local self-view and all remote participants) are automatically mirrored for a natural, consistent selfie mirror perspective like Live Class */
    .video-tile:not(.screen-tile) video,
    #localVideo {
      transform: scaleX(-1) translateZ(0) !important;
      -webkit-transform: scaleX(-1) translateZ(0) !important;
      transition: transform 0.2s ease;
    }
    /* Presentation, screen shares, and PowerPoint slides MUST NEVER be mirrored so text and slides remain 100% readable */
    #videoGrid.screen-mode .video-tile.screen-tile video,
    #localTile.screen-tile #localVideo,
    #localVideo.is-screen,
    .video-tile.screen-tile video,
    .screen-stage-wrap video,
    .ppt-canvas-wrap canvas,
    #pptCanvas,
    #pptStreamingCanvas {
      transform: none !important;
      -webkit-transform: none !important;
      object-fit: contain !important;
      background: #050811 !important;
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
    /* Automatically hide bottom name badge (picture 2) when camera is off for teachers and students */
    .video-tile.cam-off-state .tile-label { display: none !important; }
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

    /* ── Tile Loading / Reconnecting Overlay (CenLearn Branded Vision) ── */
    .tile-reconnecting {
      position: absolute; inset: 0;
      display: none; align-items: center; justify-content: center; flex-direction: column; gap: 4px;
      background: rgba(10, 15, 30, .88); backdrop-filter: blur(8px); -webkit-backdrop-filter: blur(8px);
      z-index: 8; color: #ffffff; font-size: 11px; font-weight: 700;
      pointer-events: none; padding: 8px; text-align: center; border-radius: inherit;
    }
    .tile-reconnecting.show { display: flex !important; }
    .cl-tile-loader-brand {
      font-size: 15px; font-weight: 800; letter-spacing: -0.3px; user-select: none;
      text-shadow: 0 2px 10px rgba(0, 0, 0, 0.95); margin-bottom: 2px;
    }
    .cl-tile-loader-brand .brand-cen { color: #38bdf8; }
    .cl-tile-loader-brand .brand-learn { color: #ffffff; }
    .cl-tile-loader-spinner-wrap {
      position: relative; width: 56px; height: 56px;
      display: flex; align-items: center; justify-content: center; margin: 3px 0;
    }
    .cl-tile-loader-ring {
      position: absolute; inset: 0;
      border: 3px solid rgba(56, 189, 248, 0.25);
      border-top-color: #38bdf8; border-right-color: #60a5fa;
      border-radius: 50%; animation: clTileSpin 0.9s linear infinite;
      box-shadow: 0 0 16px rgba(56, 189, 248, 0.45);
    }
    .cl-tile-loader-logo {
      width: 38px; height: 38px; object-fit: contain; border-radius: 50%;
      background-color: #ffffff; padding: 2px;
      box-shadow: 0 2px 8px rgba(0, 0, 0, 0.6); display: block;
    }
    .cl-tile-loader-text {
      font-size: 13px; color: #ffffff; font-weight: 800; letter-spacing: 0.3px;
      text-shadow: 0 2px 8px rgba(0, 0, 0, 0.95); text-align: center;
      display: flex; flex-direction: column; align-items: center; gap: 2px;
    }
    .cl-tile-loader-sub {
      font-size: 10px; font-weight: 600; color: #f59e0b;
      text-shadow: 0 1px 4px rgba(0, 0, 0, 0.85);
    }
    .cl-tile-dots::after {
      content: '...'; display: inline-block; width: 14px; text-align: left;
      animation: clTileDots 1.4s infinite steps(1);
    }
    @keyframes clTileSpin {
      0% { transform: rotate(0deg); }
      100% { transform: rotate(360deg); }
    }
    @keyframes clTileDots {
      0%, 20% { content: '.'; }
      40% { content: '..'; }
      60%, 100% { content: '...'; }
    }
    .video-tile.tile-sm .cl-tile-loader-brand { font-size: 11px; }
    .video-tile.tile-sm .cl-tile-loader-spinner-wrap { width: 38px; height: 38px; margin: 1px 0; }
    .video-tile.tile-sm .cl-tile-loader-logo { width: 26px; height: 26px; padding: 1.5px; }
    .video-tile.tile-sm .cl-tile-loader-text { font-size: 10px; }
    .video-tile.tile-sm .cl-tile-loader-sub { font-size: 8px; }
    .video-tile.tile-md .cl-tile-loader-brand { font-size: 13px; }
    .video-tile.tile-md .cl-tile-loader-spinner-wrap { width: 48px; height: 48px; }
    .video-tile.tile-md .cl-tile-loader-logo { width: 32px; height: 32px; }
    .video-tile.tile-md .cl-tile-loader-text { font-size: 11.5px; }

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
    .sb-brand {
      padding: 18px 16px 14px;
      border-bottom: 1px solid rgba(255,255,255,.08);
      display: block;
    }
    body.tch-ui .sb-logo,
    .sb-logo {
      width: 38px !important;
      height: 38px !important;
      border-radius: 50% !important;
      background: transparent !important;
      border: none !important;
      outline: none !important;
      box-shadow: none !important;
      display: inline-flex !important;
      align-items: center !important;
      justify-content: center !important;
      margin: 0 !important;
      padding: 0 !important;
      flex-shrink: 0 !important;
    }
    body.tch-ui .sb-logo img,
    .sb-logo img {
      width: 100% !important;
      height: 100% !important;
      max-width: 38px !important;
      max-height: 38px !important;
      object-fit: contain !important;
      border-radius: 50% !important;
      display: block !important;
      background: transparent !important;
      border: none !important;
      outline: none !important;
      box-shadow: none !important;
    }
    .sb-logo i { color: #fff; font-size: 16px; }
    .sb-brand h2 {
      color: #fff !important;
      font-size: 20px !important;
      font-weight: 800 !important;
      margin: 0 !important;
      line-height: 1 !important;
      letter-spacing: -0.3px !important;
    }
    .sb-brand h2 span { color: #2ee59d !important; }
    .sb-brand p {
      color: rgba(255,255,255,.45) !important;
      font-size: 10px !important;
      margin: 8px 0 0 !important;
      line-height: 1.2 !important;
      letter-spacing: 0.5px !important;
      text-transform: uppercase !important;
    }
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
  <?php $isHostOrHead = ($isDeptHead || strcasecmp($activeMeeting['host_teacher_code'] ?? '', $tc) === 0); ?>
  <?php if($isHostOrHead): ?>
  <div class="floating-meeting-code" id="floatingMeetingCodePill" onclick="copyMeetingCode('<?php echo htmlspecialchars($activeMeeting['meeting_code']); ?>')" title="Click to copy 6-digit meeting code">
    <i class="fa fa-key"></i>
    <span class="code-num"><?php echo htmlspecialchars($activeMeeting['meeting_code']); ?></span>
    <span class="code-copy-btn"><i class="fa fa-clone"></i> Copy Code</span>
  </div>
  <?php endif; ?>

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
        <div class="tile-reconnecting" id="recon_localTile">
          <div class="cl-tile-loader-brand"><span class="brand-cen">Cen</span><span class="brand-learn">Learn</span></div>
          <div class="cl-tile-loader-spinner-wrap">
            <div class="cl-tile-loader-ring"></div>
            <img src="<?php echo cenlearn_base_url(); ?>/dist/img/bcc_logo.jpg" alt="BCC" class="cl-tile-logo cl-tile-loader-logo">
          </div>
          <div class="cl-tile-loader-text">
            <span class="recon-main-text">Loading<span class="cl-tile-dots"></span></span>
            <span class="cl-tile-loader-sub recon-sub-text">Signal Unstable</span>
          </div>
        </div>
        <div class="tile-label">
          <span class="user-name"><?php echo htmlspecialchars($displayName); ?> (You)</span>
          <span class="tile-speaking-wave"><span></span><span></span><span></span></span>
        </div>
        <div class="tile-mic-off" id="localMicOffBadge"><i class="fa fa-microphone-slash"></i></div>
      </div>
    </div>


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
        <?php if($isHostOrHead): ?>
        <button type="button" class="ctrl-btn" id="btnCopyCode" onclick="copyMeetingLink('<?php echo htmlspecialchars($activeMeeting['meeting_code']); ?>')" title="Copy Meeting Link">
          <i class="fa fa-link" style="color:#a78bfa;"></i>
        </button>
        <?php endif; ?>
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
          <span>Meeting Chat: Messages are visible to participants in this session.</span>
        </div>
        <div class="lc-chat-messages" id="chatMessagesContainer">
          <div class="lc-chat-empty" id="chatEmptyState">
            <div class="lc-chat-empty-icon"><i class="fa fa-commenting-o"></i></div>
            <h4>No messages yet</h4>
            <p>Send a message to collaborate with participants!</p>
          </div>
        </div>
        <div class="lc-chat-footer">
          <form id="chatForm" onsubmit="submitChatMessage(event)" style="display:flex;gap:8px;align-items:flex-end;width:100%;margin:0;">
            <div class="lc-chat-input-wrap">
              <textarea id="chatInput" rows="1" placeholder="Send a message to meeting..." onkeydown="handleChatKeyDown(event)"></textarea>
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

  <!-- PowerPoint / Presentation Share Chooser Modal -->
  <div class="modal fade" id="presentationChoiceModal" tabindex="-1" role="dialog" style="z-index: 10005;">
    <div class="modal-dialog" style="max-width: 480px; margin-top: 12vh;">
      <div class="modal-content" style="background: #0f172a; border: 1px solid #334155; border-radius: 16px; color: #f8fafc; overflow: hidden; box-shadow: 0 20px 45px rgba(0,0,0,0.85);">
        <div class="modal-header" style="border-bottom: 1px solid #1e293b; padding: 16px 20px; display:flex; align-items:center; justify-content:space-between;">
          <h5 class="modal-title" style="font-size: 15px; font-weight: 700; color: #f8fafc; margin: 0; display:flex; align-items:center; gap: 8px;">
            <i class="fa fa-television" style="color: #38bdf8;"></i> Present in Faculty Room
          </h5>
          <button type="button" class="close" data-dismiss="modal" style="color: #94a3b8; font-size: 22px; opacity: 0.8; outline:none; background:none; border:none; cursor:pointer;">&times;</button>
        </div>
        <div class="modal-body" style="padding: 20px; display: flex; flex-direction: column; gap: 14px;">
          <!-- Option 1: PowerPoint Slides File (Interactive) -->
          <div onclick="$('#presentationChoiceModal').modal('hide'); openPresentationFilePicker();" style="background: linear-gradient(135deg, rgba(234,88,12,0.14), rgba(249,115,22,0.08)); border: 1.5px solid rgba(249,115,22,0.45); border-radius: 12px; padding: 16px; cursor: pointer; transition: all 0.2s;" onmouseover="this.style.borderColor='#f97316'; this.style.transform='translateY(-2px)'" onmouseout="this.style.borderColor='rgba(249,115,22,0.45)'; this.style.transform='none'">
            <div style="display: flex; align-items: center; gap: 14px;">
              <div style="width: 44px; height: 44px; border-radius: 10px; background: rgba(249,115,22,0.25); color: #f97316; display: flex; align-items: center; justify-content: center; font-size: 22px; flex-shrink: 0;">
                <i class="fa fa-file-powerpoint-o"></i>
              </div>
              <div style="flex: 1; min-width: 0;">
                <div style="font-size: 13.5px; font-weight: 700; color: #fed7aa; display:flex; align-items:center; gap:6px;">
                  Open PowerPoint (.pptx / .pdf) <span style="font-size: 9.5px; background: #ea580c; color:#fff; padding: 1px 6px; border-radius: 4px; font-weight:800;">INTERACTIVE</span>
                </div>
                <div style="font-size: 11px; color: #cbd5e1; margin-top: 3px; line-height: 1.4;">
                  Direct slide control: Click Next/Previous, swipe slides, and move smoothly with 100% responsiveness!
                </div>
              </div>
              <i class="fa fa-chevron-right" style="color: #ea580c; font-size: 14px;"></i>
            </div>
          </div>

          <!-- Option 2: Live Screen / Window Share -->
          <div onclick="$('#presentationChoiceModal').modal('hide'); startLiveScreenShare();" style="background: rgba(30, 41, 59, 0.7); border: 1.5px solid #334155; border-radius: 12px; padding: 16px; cursor: pointer; transition: all 0.2s;" onmouseover="this.style.borderColor='#38bdf8'; this.style.transform='translateY(-2px)'" onmouseout="this.style.borderColor='#334155'; this.style.transform='none'">
            <div style="display: flex; align-items: center; gap: 14px;">
              <div style="width: 44px; height: 44px; border-radius: 10px; background: rgba(56,189,248,0.15); color: #38bdf8; display: flex; align-items: center; justify-content: center; font-size: 22px; flex-shrink: 0;">
                <i class="fa fa-desktop"></i>
              </div>
              <div style="flex: 1; min-width: 0;">
                <div style="font-size: 13.5px; font-weight: 700; color: #e0f2fe;">Share Screen or Window</div>
                <div style="font-size: 11px; color: #94a3b8; margin-top: 3px; line-height: 1.4;">
                  Stream your entire desktop monitor, application window, or browser tab.
                </div>
              </div>
              <i class="fa fa-chevron-right" style="color: #64748b; font-size: 14px;"></i>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>

  <!-- Hidden Presentation File Input -->
  <input type="file" id="meetingPptInput" accept=".pptx,.ppt,.pdf" style="display:none;" onchange="handlePresentationFileSelected(this)">

  <script src="<?php echo cenlearn_base_url(); ?>/bower_components/jquery/dist/jquery.min.js"></script>
  <script src="<?php echo cenlearn_base_url(); ?>/bower_components/bootstrap/dist/js/bootstrap.min.js"></script>
  <!-- JSZip for Native PowerPoint (.pptx) Parsing & Slide Rendering -->
  <script src="<?php echo cenlearn_base_url(); ?>/plugins/doc_viewer/jszip.min.js"></script>
  <!-- PDF.js for Slide Presentation Support -->
  <script src="<?php echo cenlearn_base_url(); ?>/plugins/pdf.min.js"></script>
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

  var ICE_SERVERS = <?php 
    $liveIce = cenlearn_get_live_ice_servers() ?: [];
    // Inject high-availability TURN relay servers for cross-network (different ISP / 4G / 5G / NAT) traversal
    $liveIce[] = [
      'urls' => [
        'turn:openrelay.metered.ca:80',
        'turn:openrelay.metered.ca:443',
        'turn:openrelay.metered.ca:443?transport=tcp',
        'turns:openrelay.metered.ca:443?transport=tcp'
      ],
      'username' => 'openrelay',
      'credential' => 'openrelay'
    ];
    echo json_encode($liveIce);
  ?>;
  if(!ICE_SERVERS || !ICE_SERVERS.length){
    ICE_SERVERS = [
      { urls: ['stun:stun.l.google.com:19302', 'stun:stun1.l.google.com:19302', 'stun:stun2.l.google.com:19302', 'stun:stun3.l.google.com:19302'] },
      { urls: ['stun:stun.cloudflare.com:3478', 'stun:global.stun.twilio.com:3478'] },
      {
        urls: [
          'turn:openrelay.metered.ca:80',
          'turn:openrelay.metered.ca:443',
          'turn:openrelay.metered.ca:443?transport=tcp',
          'turns:openrelay.metered.ca:443?transport=tcp'
        ],
        username: 'openrelay',
        credential: 'openrelay'
      }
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
  var renderedMsgKeys = {};
  var activePresenterPeerId = null;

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

  // Tile Loading & Signal Vision Synchronizer (Notifies other users of loading / weak signal)
  function setTileLoadingState(tileSafeIdOrPeerId, show, mainText, subText){
    var reconId = (tileSafeIdOrPeerId === 'local' || tileSafeIdOrPeerId === MY_PEER_ID || tileSafeIdOrPeerId === 'localTile') ? 'recon_localTile' :
      (String(tileSafeIdOrPeerId).indexOf('recon_') === 0 ? tileSafeIdOrPeerId :
      (String(tileSafeIdOrPeerId).indexOf('tile_') === 0 ? ('recon_' + tileSafeIdOrPeerId) : ('recon_tile_' + String(tileSafeIdOrPeerId).replace(/[^a-zA-Z0-9_-]/g, '_'))));
    var el = document.getElementById(reconId);
    if(!el) return;
    if(show){
      if(mainText !== undefined){
        var m = el.querySelector('.recon-main-text');
        if(m) m.innerHTML = (mainText || 'Loading') + '<span class="cl-tile-dots"></span>';
      }
      if(subText !== undefined){
        var s = el.querySelector('.recon-sub-text');
        if(s) s.textContent = subText;
      }
      el.classList.add('show');
    } else {
      el.classList.remove('show');
    }
  }

  // Robust Camera State Synchronizer (Smoothly Toggles Avatar & Video)
  function setPeerCamState(peerId, isOn){
    var safeId = (peerId === 'local' || peerId === MY_PEER_ID) ? 'localTile' : ('tile_' + peerId.replace(/[^a-zA-Z0-9_-]/g, '_'));
    var tile = document.getElementById(safeId);
    if(!tile) return;

    var isPresentingStage = tile.classList.contains('screen-tile') ||
                            tile.classList.contains('presenter-tile') ||
                            (safeId === 'localTile' && ((activePptDeck && activePptDeck.active) || isSharingScreen)) ||
                            (activePresenterPeerId && (activePresenterPeerId === peerId || ('tile_' + String(activePresenterPeerId).replace(/[^a-zA-Z0-9_-]/g, '_')) === safeId));

    if(isPresentingStage){
      tile.classList.remove('cam-off-state');
      var av = tile.querySelector('.tile-avatar');
      if(av) av.style.display = 'none';
      var vid = tile.querySelector('video');
      if(vid){
        vid.style.display = 'block';
        vid.style.visibility = 'visible';
        vid.style.opacity = '1';
        vid.style.pointerEvents = 'auto';
        if(vid.srcObject && vid.paused){
          vid.play().catch(function(){});
        }
      }
      return;
    }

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

  // WebRTC Bitrate and Media Track Optimizer (Crisp Opus Voice + Adaptive HD Video for Any Network)
  function optimizePeerCall(call){
    if(!call || !call.peerConnection) return;
    var pc = call.peerConnection;
    try {
      if(pc.getSenders){
        pc.getSenders().forEach(function(sender){
          if(sender.track && sender.track.kind === 'video'){
            try {
              var params = sender.getParameters();
              if(!params.encodings || !params.encodings.length) params.encodings = [{}];
              // 950 kbps adaptive HD: crystal-clear resolution without network buffer-bloat across different ISPs
              params.encodings[0].maxBitrate = 950000;
              params.encodings[0].networkPriority = 'high';
              params.encodings[0].degradationPreference = 'balanced';
              sender.setParameters(params).catch(function(){});
            } catch(e){}
          } else if(sender.track && sender.track.kind === 'audio'){
            try {
              var params = sender.getParameters();
              if(!params.encodings || !params.encodings.length) params.encodings = [{}];
              params.encodings[0].maxBitrate = 48000; // 48 kbps clear studio Opus speech
              params.encodings[0].priority = 'high';
              params.encodings[0].networkPriority = 'high';
              sender.setParameters(params).catch(function(){});
            } catch(e){}
          }
        });
      }
    } catch(e){}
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
          if(!data) return;
          if(data.type === 'media_state' || data.type === 'sync_media'){
            handleRemoteMediaState(data);
          } else if(data.type === 'screen_share_state'){
            setScreenShareMode((data.is_screen_on === 1 || data.is_screen_on === true), data.presenter_peer_id, data.presenter_name);
          } else if(data.type === 'slide_nav'){
            handleRemoteSlideNav(data.direction);
          } else if(data.type === 'ppt_slide_nav'){
            handleRemotePptSlideNav(data);
          } else if(data.type === 'chat_msg'){
            appendChatMessage(data, data.user_code === MY_TC);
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
            if(isSharingScreen){
              dc.send(JSON.stringify({
                type: 'screen_share_state',
                is_screen_on: 1,
                presenter_peer_id: MY_PEER_ID,
                presenter_name: MY_NAME
              }));
            }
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

  // Real-time Peer DataConnection setup for 0ms instantaneous camera/mic/chat/screen sync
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
          if(isSharingScreen){
            conn.send({
              type: 'screen_share_state',
              is_screen_on: 1,
              presenter_peer_id: MY_PEER_ID,
              presenter_name: MY_NAME
            });
          }
        }
      } catch(e){}
    };

    conn.on('open', sendInitial);
    if(conn.open) sendInitial();

    conn.on('data', function(data){
      try {
        if(!data) return;
        if(typeof data === 'string' && (data.charAt(0) === '{' || data.charAt(0) === '[')){
          try { data = JSON.parse(data); } catch(e){}
        }
        if(data.type === 'media_state' || data.type === 'sync_media'){
          handleRemoteMediaState(data);
        } else if(data.type === 'screen_share_state'){
          setScreenShareMode((data.is_screen_on === 1 || data.is_screen_on === true), data.presenter_peer_id, data.presenter_name);
        } else if(data.type === 'slide_nav'){
          handleRemoteSlideNav(data.direction);
        } else if(data.type === 'ppt_slide_nav'){
          handleRemotePptSlideNav(data);
        } else if(data.type === 'chat_msg'){
          appendChatMessage(data, data.user_code === MY_TC);
        }
      } catch(err){}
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

  // Instant broadcast of screen sharing state across all peer data channels
  function broadcastScreenState(isOn, presenterId, presenterName){
    var payload = {
      type: 'screen_share_state',
      is_screen_on: isOn ? 1 : 0,
      presenter_peer_id: presenterId,
      presenter_name: presenterName
    };
    var jsonStr = JSON.stringify(payload);
    for(var pid in dataConnections){
      try {
        var c = dataConnections[pid];
        if(!c) continue;
        if(c.readyState === 'open'){
          c.send(jsonStr);
        } else if(c.open && typeof c.send === 'function'){
          c.send(payload);
        }
      } catch(e){}
    }
  }

  // Instant 0ms broadcast of chat message to all connected faculty peers
  function broadcastChatMessage(msgObj){
    var jsonStr = JSON.stringify(msgObj);
    for(var pid in dataConnections){
      try {
        var c = dataConnections[pid];
        if(!c) continue;
        if(c.readyState === 'open'){
          c.send(jsonStr);
        } else if(c.open && typeof c.send === 'function'){
          c.send(msgObj);
        }
      } catch(e){}
    }
  }

  // Get active outbound stream (camera stream or screen share + voice)
  function getActiveOutboundStream(){
    if(isSharingScreen && screenStream && screenStream.getVideoTracks().length > 0){
      var combined = new MediaStream();
      combined.addTrack(screenStream.getVideoTracks()[0]);
      if(localStream && localStream.getAudioTracks().length > 0){
        combined.addTrack(localStream.getAudioTracks()[0]);
      }
      return combined;
    }
    return localStream;
  }

  function handleRemoteMediaState(data){
    if(!data || !data.peer_id) return;
    var pid = data.peer_id;
    var isCamActive = (data.is_video_on === 1 || data.is_video_on === true);
    var isMicActive = (data.is_audio_on === 1 || data.is_audio_on === true);

    _peerMediaStates[pid] = _peerMediaStates[pid] || {};
    _peerMediaStates[pid].cam = isCamActive;
    _peerMediaStates[pid].mic = isMicActive;

    if(typeof data.is_screen_on !== 'undefined'){
      var isScreenActive = (data.is_screen_on === 1 || data.is_screen_on === true);
      _peerMediaStates[pid].screen = isScreenActive;
      if(isScreenActive){
        var pMeta = knownPeers[pid] || {};
        setScreenShareMode(true, pid, pMeta.name || 'Faculty Member');
      } else if(activePresenterPeerId === pid){
        setScreenShareMode(false, pid);
      }
    }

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
      var isPresenter = (activePresenterPeerId === peerId || (peerMeta && (peerMeta.is_screen_on == 1 || peerMeta.is_screen_on === true)));
      var tile = document.createElement('div');
      tile.className = 'video-tile tile-entering' + (isPresenter ? ' screen-tile presenter-tile' : (isCamActive ? '' : ' cam-off-state'));
      tile.id = safeId;
      tile.setAttribute('data-peer', peerId);

      tile.innerHTML = '<video autoplay playsinline' + (isPresenter ? ' class="is-screen"' : '') + '></video>' +
        '<div class="tile-avatar">' +
          '<div class="av-ring">' + initials + '</div>' +
          '<div class="av-name">' + name + '</div>' +
          '<div class="av-camoff"><i class="fa fa-video-camera"></i> Camera Off</div>' +
        '</div>' +
        '<div class="tile-reconnecting" id="recon_' + safeId + '">' +
          '<div class="cl-tile-loader-brand"><span class="brand-cen">Cen</span><span class="brand-learn">Learn</span></div>' +
          '<div class="cl-tile-loader-spinner-wrap">' +
            '<div class="cl-tile-loader-ring"></div>' +
            '<img src="<?php echo cenlearn_base_url(); ?>/dist/img/bcc_logo.jpg" alt="BCC" class="cl-tile-logo cl-tile-loader-logo">' +
          '</div>' +
          '<div class="cl-tile-loader-text">' +
            '<span class="recon-main-text">Loading<span class="cl-tile-dots"></span></span>' +
            '<span class="cl-tile-loader-sub recon-sub-text">Signal Unstable</span>' +
          '</div>' +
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
      if(grid.classList.contains('screen-mode') || isPresenter){
        _updateScreenLayout();
      } else {
        updateGridDimensions();
      }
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
      if(vid && !vid._reconBound){
        vid._reconBound = true;
        var bufferTimer = null;
        vid.addEventListener('waiting', function(){
          if(tile.classList.contains('cam-off-state')) return;
          if(bufferTimer) clearTimeout(bufferTimer);
          bufferTimer = setTimeout(function(){
            if(tile.classList.contains('cam-off-state')) return;
            setTileLoadingState(safeId, true, 'Loading', 'Signal Unstable');
          }, 450);
        });
        var clearRecon = function(){
          if(bufferTimer){ clearTimeout(bufferTimer); bufferTimer = null; }
          var c = activeCalls[peerId];
          var ice = (c && c.peerConnection) ? c.peerConnection.iceConnectionState : 'connected';
          if(ice !== 'disconnected' && ice !== 'failed'){
            setTileLoadingState(safeId, false);
          }
        };
        vid.addEventListener('playing', clearRecon);
        vid.addEventListener('canplay', clearRecon);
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
        if(state === 'connected' || state === 'completed'){
          setTileLoadingState(remotePeerId, false);
        } else if(state === 'disconnected'){
          setTileLoadingState(remotePeerId, true, 'Reconnecting', 'Signal Unstable');
        } else if(state === 'failed'){
          setTileLoadingState(remotePeerId, true, 'Reconnecting', 'Signal Lost');
          setTimeout(function(){
            var cur = activeCalls[remotePeerId];
            if(cur && cur.peerConnection && cur.peerConnection.iceConnectionState === 'failed'){
              try { cur.close(); } catch(e){}
              delete activeCalls[remotePeerId];
            }
          }, 3500);
        } else if(state === 'checking'){
          setTileLoadingState(remotePeerId, true, 'Loading', 'Connecting Signal');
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
    if(activePresenterPeerId === peerId){
      setScreenShareMode(false, peerId);
    }
    var safeId = 'tile_' + peerId.replace(/[^a-zA-Z0-9_-]/g, '_');
    var tile = document.getElementById(safeId);
    if(tile){
      tile.classList.add('tile-leaving');
      setTimeout(function(){
        tile.remove();
        var grid = document.getElementById('videoGrid');
        if(grid && grid.classList.contains('screen-mode')){
          _updateScreenLayout();
        } else {
          updateGridDimensions();
        }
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
          var isScreenActive = (parseInt(p.is_screen_on, 10) === 1 || p.is_screen_on === 1 || p.is_screen_on === true);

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
          _peerMediaStates[p.peer_id].screen = isScreenActive;

          // GUARANTEE the tile is rendered in videoGrid immediately BEFORE screen mode calculations!
          ensureRemotePeerTile(p);

          if(isScreenActive && !activePresenterPeerId){
            setScreenShareMode(true, p.peer_id, p.name);
          } else if(!isScreenActive && activePresenterPeerId === p.peer_id){
            setScreenShareMode(false, p.peer_id);
          }

          // Deterministic mesh calling with auto-retry fallback
          var existingCall = activeCalls[p.peer_id];
          var shouldCall = false;

          if(!existingCall){
            if(MY_PEER_ID > p.peer_id){
              shouldCall = true;
            } else {
              if(!peerFirstSeen[p.peer_id]){
                peerFirstSeen[p.peer_id] = Date.now();
              } else if(Date.now() - peerFirstSeen[p.peer_id] > 4000){
                // Fallback: If lower peer has waited > 4s without incoming call, initiate call
                shouldCall = true;
              }
            }
          } else {
            var pc = existingCall.peerConnection;
            if(pc && (pc.iceConnectionState === 'failed' || pc.iceConnectionState === 'closed')){
              try { existingCall.close(); } catch(e){}
              delete activeCalls[p.peer_id];
              shouldCall = true;
            }
          }

          if(shouldCall && MY_PEER_ID && peer && !peer.destroyed && !peer.disconnected){
            try {
              var outboundStream = getActiveOutboundStream();
              var call = peer.call(p.peer_id, outboundStream, {
                metadata: {
                  user_code: MY_TC,
                  name: MY_NAME,
                  department: MY_DEPT,
                  is_video_on: isCamOn ? 1 : 0,
                  is_audio_on: isMicOn ? 1 : 0,
                  is_screen_on: isSharingScreen ? 1 : 0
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
    var isPresenting = !!((activePptDeck && activePptDeck.active) || isSharingScreen);

    if(!isPresenting){
      setPeerCamState('local', isCamOn);
    } else {
      var lVid = document.getElementById('localVideo');
      if(lVid){
        lVid.style.display = 'block';
        lVid.style.visibility = 'visible';
        lVid.style.opacity = '1';
        if(lVid.srcObject && lVid.paused) lVid.play().catch(function(){});
      }
      var lAv = document.querySelector('#localTile .tile-avatar');
      if(lAv) lAv.style.display = 'none';
      if(typeof _pumpPptStreamFrames === 'function') _pumpPptStreamFrames(5);
    }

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

  // ── ACTIVE PRESENTATION DECK STATE & INTERACTIVE SLIDE CONTROLLER ──
  var activePptDeck = {
    active: false,
    title: '',
    slides: [],
    currentIndex: 0,
    totalSlides: 0,
    ratio: 16 / 9,
    canvasStream: null,
    pdfDoc: null
  };

  function isCurrentUserPresenter(){
    return (activePresenterPeerId === 'local' || activePresenterPeerId === MY_PEER_ID || (isSharingScreen && !!screenStream) || (activePptDeck && activePptDeck.active));
  }

  // Open file picker for presentation files (.pptx, .ppt, .pdf)
  function openPresentationFilePicker(){
    // Strict check: if another teacher is presenting, reject
    if(activePresenterPeerId && activePresenterPeerId !== 'local' && activePresenterPeerId !== MY_PEER_ID){
      var curPresenterName = (knownPeers[activePresenterPeerId] ? knownPeers[activePresenterPeerId].name : 'Another faculty member');
      showToast(curPresenterName + ' is currently presenting. Only one presentation can run at a time.', 'red');
      return;
    }
    var input = document.getElementById('meetingPptInput');
    if(input){
      input.value = '';
      input.click();
    }
  }

  // Handle selected presentation file (.pptx or .pdf)
  function handlePresentationFileSelected(input){
    if(!input || !input.files || !input.files.length) return;
    var file = input.files[0];
    var fileName = file.name.toLowerCase();

    showToast('Loading presentation: ' + file.name + '...', 'blue');

    if(fileName.endsWith('.pdf')){
      loadPdfPresentationFile(file);
    } else {
      loadPptxPresentationFile(file);
    }
  }

  // Parse and load PowerPoint (.pptx) file via JSZip
  function loadPptxPresentationFile(file){
    if(typeof JSZip === 'undefined'){
      console.warn('JSZip not loaded, falling back to screen share');
      startLiveScreenShare();
      return;
    }
    var reader = new FileReader();
    reader.onload = function(e){
      var ab = e.target.result;
      JSZip.loadAsync(ab).then(async function(zip){
        // 1. Determine slide aspect ratio
        var slideW = 18288000, slideH = 10287000;
        try {
          var presXml = await zip.file('ppt/presentation.xml')?.async('string');
          if(presXml){
            var szM = presXml.match(/<p:sldSz[^>]+cx="(\d+)"[^>]+cy="(\d+)"/);
            if(szM){
              slideW = parseInt(szM[1]);
              slideH = parseInt(szM[2]);
            }
          }
        } catch(err){}
        var slideRatio = (slideW && slideH) ? (slideW / slideH) : (16 / 9);

        // 2. Extract media/images
        var mediaMap = {};
        var mediaPromises = [];
        zip.forEach(function(path, entry){
          if(path.startsWith('ppt/media/')){
            var baseName = path.replace('ppt/media/', '');
            var ext = baseName.split('.').pop().toLowerCase();
            var mime = (ext === 'png') ? 'image/png' : ((ext === 'svg') ? 'image/svg+xml' : 'image/jpeg');
            mediaPromises.push(
              entry.async('base64').then(function(b64){
                mediaMap[baseName] = 'data:' + mime + ';base64,' + b64;
              }).catch(function(){})
            );
          }
        });
        await Promise.all(mediaPromises);

        // 3. Find all slide XML files sorted by number
        var slidePaths = [];
        zip.forEach(function(path){
          if(path.match(/^ppt\/slides\/slide\d+\.xml$/i)){
            slidePaths.push(path);
          }
        });
        slidePaths.sort(function(a, b){
          var na = parseInt((a.match(/\d+/) || [0])[0]);
          var nb = parseInt((b.match(/\d+/) || [0])[0]);
          return na - nb;
        });

        if(!slidePaths.length){
          throw new Error('No slides found in PowerPoint presentation.');
        }

        // 4. Parse each slide
        var parsedSlides = [];
        for(var i = 0; i < slidePaths.length; i++){
          var sPath = slidePaths[i];
          var sNum = i + 1;
          var xmlStr = await zip.file(sPath).async('string');
          var relsPath = sPath.replace('ppt/slides/', 'ppt/slides/_rels/') + '.rels';
          var relsFile = zip.file(relsPath);
          var relsStr = relsFile ? await relsFile.async('string') : null;

          var relMap = {};
          if(relsStr){
            try {
              var rDoc = new DOMParser().parseFromString(relsStr, 'application/xml');
              var relNodes = rDoc.getElementsByTagName('Relationship');
              for(var r = 0; r < relNodes.length; r++){
                var rel = relNodes[r];
                var rId = rel.getAttribute('Id');
                var target = rel.getAttribute('Target') || '';
                var tFile = target.split('/').pop();
                if(mediaMap[tFile]) relMap[rId] = mediaMap[tFile];
              }
            } catch(e){}
          }

          var sDoc = new DOMParser().parseFromString(xmlStr, 'application/xml');
          var bgImage = null;
          var elements = [];

          // Background check via <p:bg>
          var bgNode = sDoc.getElementsByTagName('p:bg')[0];
          if(bgNode){
            var bgBlip = bgNode.getElementsByTagName('a:blip')[0];
            if(bgBlip){
              var embedId = bgBlip.getAttribute('r:embed');
              if(embedId && relMap[embedId]) bgImage = relMap[embedId];
            }
          }

          // Parse shapes
          var shapes = Array.from(sDoc.getElementsByTagName('p:sp')).concat(Array.from(sDoc.getElementsByTagName('p:pic')));
          shapes.forEach(function(sp){
            var off = sp.getElementsByTagName('a:off')[0];
            var extEl = sp.getElementsByTagName('a:ext')[0];
            var blip = sp.getElementsByTagName('a:blip')[0];

            var x = off ? parseInt(off.getAttribute('x') || '0') : 0;
            var y = off ? parseInt(off.getAttribute('y') || '0') : 0;
            var cx = extEl ? parseInt(extEl.getAttribute('cx') || '0') : 0;
            var cy = extEl ? parseInt(extEl.getAttribute('cy') || '0') : 0;

            var leftPct = (x / slideW) * 100;
            var topPct = (y / slideH) * 100;
            var widthPct = (cx / slideW) * 100;
            var heightPct = (cy / slideH) * 100;

            if(blip){
              var bEmbedId = blip.getAttribute('r:embed');
              var imgSrc = relMap[bEmbedId];
              if(imgSrc){
                if((cx >= slideW * 0.65 && cy >= slideH * 0.65) && !bgImage){
                  bgImage = imgSrc;
                } else {
                  elements.push({ type: 'image', src: imgSrc, left: leftPct, top: topPct, width: widthPct, height: heightPct });
                }
              }
            }

            var pNodes = Array.from(sp.getElementsByTagName('a:p'));
            var paragraphs = [];
            pNodes.forEach(function(p){
              var pPr = p.getElementsByTagName('a:pPr')[0];
              var align = 'left';
              if(pPr){
                var algn = pPr.getAttribute('algn');
                if(algn === 'ctr') align = 'center';
                else if(algn === 'r') align = 'right';
              }
              var rNodes = Array.from(p.getElementsByTagName('a:r'));
              var runs = [];
              rNodes.forEach(function(r){
                var tNode = r.getElementsByTagName('a:t')[0];
                if(!tNode || !tNode.textContent) return;
                var rPr = r.getElementsByTagName('a:rPr')[0];
                var color = null;
                if(rPr){
                  var clrNode = rPr.getElementsByTagName('a:srgbClr')[0];
                  if(clrNode && clrNode.getAttribute('val')) color = '#' + clrNode.getAttribute('val');
                }
                runs.push({ text: tNode.textContent, color: color });
              });
              if(runs.length) paragraphs.push({ align: align, runs: runs });
            });
            if(paragraphs.length){
              elements.push({ type: 'text', left: leftPct, top: topPct, width: widthPct, height: heightPct, paragraphs: paragraphs });
            }
          });

          // Fallback background image if first element is a prominent image
          if(!bgImage && elements.length > 0 && elements[0].type === 'image'){
            bgImage = elements[0].src;
          }

          parsedSlides.push({
            num: sNum,
            bgImage: bgImage,
            elements: elements
          });
        }

        startPptPresentationDeck(file.name, parsedSlides, slideRatio);
      }).catch(function(err){
        console.error('PPTX parse error:', err);
        showToast('Could not parse PowerPoint file directly. Opening screen share...', 'red');
        startLiveScreenShare();
      });
    };
    reader.readAsArrayBuffer(file);
  }

  // Parse and load PDF presentation file via PDF.js
  function loadPdfPresentationFile(file){
    if(typeof pdfjsLib === 'undefined'){
      console.warn('PDF.js not available, falling back to screen share');
      startLiveScreenShare();
      return;
    }
    try {
      pdfjsLib.GlobalWorkerOptions.workerSrc = BASE_URL + '/plugins/pdf.worker.min.js';
    } catch(e){}
    var url = URL.createObjectURL(file);
    pdfjsLib.getDocument(url).promise.then(function(pdfDoc){
      activePptDeck.pdfDoc = pdfDoc;
      var total = pdfDoc.numPages;
      var slides = [];
      for(var i = 1; i <= total; i++){
        slides.push({ num: i, isPdf: true });
      }
      startPptPresentationDeck(file.name, slides, 16 / 9);
    }).catch(function(err){
      console.error('PDF error:', err);
      startLiveScreenShare();
    });
  }

  // Start PowerPoint presentation deck with live WebRTC canvas streaming
  function startPptPresentationDeck(title, slides, ratio){
    activePptDeck.active = true;
    activePptDeck.title = title || 'PowerPoint Presentation';
    activePptDeck.slides = slides;
    activePptDeck.currentIndex = 0;
    activePptDeck.totalSlides = slides.length;
    activePptDeck.ratio = ratio || (16 / 9);

    isSharingScreen = true;

    // Create or reuse hidden HD streaming canvas (1920x1080)
    var canvas = document.getElementById('pptStreamingCanvas');
    if(!canvas){
      canvas = document.createElement('canvas');
      canvas.id = 'pptStreamingCanvas';
      canvas.width = 1920;
      canvas.height = 1080;
      canvas.style.position = 'fixed';
      canvas.style.left = '-9999px';
      canvas.style.top = '-9999px';
      canvas.style.width = '1280px';
      canvas.style.height = '720px';
      canvas.style.opacity = '0.001';
      canvas.style.pointerEvents = 'none';
      canvas.style.zIndex = '-9999';
      document.body.appendChild(canvas);
    } else {
      canvas.style.position = 'fixed';
      canvas.style.left = '-9999px';
      canvas.style.top = '-9999px';
      canvas.style.width = '1280px';
      canvas.style.height = '720px';
      canvas.style.opacity = '0.001';
      canvas.style.pointerEvents = 'none';
      canvas.style.zIndex = '-9999';
      canvas.style.display = '';
    }

    if(canvas.captureStream){
      var stream = canvas.captureStream(30);
      screenStream = stream;
      activePptDeck.canvasStream = stream;
      var track = stream.getVideoTracks()[0];
      if(track){
        for(var pid in activeCalls){
          var pc = activeCalls[pid].peerConnection;
          if(pc && pc.getSenders){
            var sender = pc.getSenders().find(function(s){ return s.track && s.track.kind === 'video'; });
            if(!sender){
              sender = pc.getSenders().find(function(s){ return !s.track || s.track.kind !== 'audio'; });
            }
            if(!sender && pc.getTransceivers){
              var trans = pc.getTransceivers().find(function(t){
                return (t.sender && t.sender.track && t.sender.track.kind === 'video') ||
                       (t.receiver && t.receiver.track && t.receiver.track.kind === 'video');
              });
              if(trans && trans.sender) sender = trans.sender;
            }
            if(sender) sender.replaceTrack(track).catch(function(){});
          }
        }
      }
      var localVid = document.getElementById('localVideo');
      if(localVid){
        localVid.srcObject = stream;
        localVid.classList.add('is-screen');
        localVid.style.display = 'block';
        localVid.style.visibility = 'visible';
        localVid.style.opacity = '1';
        if(localVid.paused) localVid.play().catch(function(){});
      }
    }
    _startPptKeepalive();

    $('#localTile').removeClass('cam-off-state').addClass('screen-tile presenter-tile');
    var localAv = document.querySelector('#localTile .tile-avatar');
    if(localAv) localAv.style.display = 'none';
    $('#btnScreen').addClass('on').attr('title', 'Stop PowerPoint Presentation');

    setScreenShareMode(true, 'local', MY_NAME);
    renderPptSlideToStage(0, 'next');

    broadcastScreenState(true, MY_PEER_ID, MY_NAME);
    broadcastPptSlideChange(0, slides.length, 'next');
    broadcastMediaState();
    sendHeartbeat();

    showToast('PowerPoint presentation started: ' + slides.length + ' slides loaded!', 'green');
  }

  var _pptKeepaliveInterval = null;
  function _pumpPptStreamFrames(count){
    var c = count || 10;
    var interval = setInterval(function(){
      var sCanvas = document.getElementById('pptStreamingCanvas');
      var stream = (typeof activePptDeck !== 'undefined' && activePptDeck && activePptDeck.canvasStream) || (typeof screenStream !== 'undefined' && screenStream);
      if(!stream || !sCanvas){
        clearInterval(interval);
        return;
      }
      var track = stream.getVideoTracks()[0];
      if(track && track.requestFrame){
        try { track.requestFrame(); } catch(e){}
      }
      try {
        var ctx = sCanvas.getContext('2d');
        var px = ctx.getImageData(0, 0, 1, 1);
        ctx.putImageData(px, 0, 0);
      } catch(e){}
      c--;
      if(c <= 0) clearInterval(interval);
    }, 40);
  }

  function _startPptKeepalive(){
    if(_pptKeepaliveInterval) clearInterval(_pptKeepaliveInterval);
    _pptKeepaliveInterval = setInterval(function(){
      if(!activePptDeck || !activePptDeck.active || !activePptDeck.canvasStream){
        clearInterval(_pptKeepaliveInterval);
        _pptKeepaliveInterval = null;
        return;
      }
      var track = activePptDeck.canvasStream.getVideoTracks()[0];
      if(track && track.requestFrame){
        try { track.requestFrame(); } catch(e){}
      }
    }, 180);
  }

  // Draw slide content onto streaming canvas with full image preloading
  function drawSlideToCanvas(slide, canvas, callback){
    if(!canvas) return;
    var ctx = canvas.getContext('2d');
    var cw = canvas.width, ch = canvas.height;
    ctx.fillStyle = '#050811';
    ctx.fillRect(0, 0, cw, ch);

    if(slide.isPdf && activePptDeck.pdfDoc){
      activePptDeck.pdfDoc.getPage(slide.num).then(function(page){
        var vp = page.getViewport({ scale: 1.0 });
        var scale = Math.min(cw / vp.width, ch / vp.height);
        var scaledVp = page.getViewport({ scale: scale });
        var renderX = Math.round((cw - scaledVp.width) / 2);
        var renderY = Math.round((ch - scaledVp.height) / 2);
        ctx.save();
        ctx.translate(renderX, renderY);
        page.render({ canvasContext: ctx, viewport: scaledVp }).promise.then(function(){
          ctx.restore();
          if(callback) callback();
        }).catch(function(){ ctx.restore(); if(callback) callback(); });
      }).catch(function(){ if(callback) callback(); });
      return;
    }

    var pendingImages = [];
    var bgImg = null;
    if(slide.bgImage){
      var b = new Image();
      pendingImages.push(new Promise(function(resolve){
        b.onload = function(){ bgImg = b; resolve(); };
        b.onerror = function(){ resolve(); };
        b.src = slide.bgImage;
      }));
    }

    var elementImages = {};
    if(slide.elements && slide.elements.length){
      slide.elements.forEach(function(el, idx){
        if(el.type === 'image' && el.src){
          var img = new Image();
          pendingImages.push(new Promise(function(resolve){
            img.onload = function(){ elementImages[idx] = img; resolve(); };
            img.onerror = function(){ resolve(); };
            img.src = el.src;
          }));
        }
      });
    }

    Promise.all(pendingImages).then(function(){
      if(bgImg){
        try { ctx.drawImage(bgImg, 0, 0, cw, ch); } catch(e){}
      } else {
        ctx.fillStyle = '#ffffff';
        ctx.fillRect(0, 0, cw, ch);
      }

      if(slide.elements && slide.elements.length){
        slide.elements.forEach(function(el, idx){
          var x = (el.left / 100) * cw;
          var y = (el.top / 100) * ch;
          var w = (el.width / 100) * cw;
          var h = (el.height / 100) * ch;

          if(el.type === 'image' && elementImages[idx]){
            try { ctx.drawImage(elementImages[idx], x, y, w, h); } catch(e){}
          } else if(el.type === 'text' && el.paragraphs){
            var curY = y;
            el.paragraphs.forEach(function(p){
              var line = '';
              p.runs.forEach(function(r){ line += (r.text || ''); });
              if(line.trim()){
                ctx.fillStyle = (p.runs[0] && p.runs[0].color) ? p.runs[0].color : '#1e293b';
                ctx.font = 'bold ' + Math.max(16, Math.round(ch * 0.038)) + 'px sans-serif';
                ctx.textAlign = p.align === 'center' ? 'center' : (p.align === 'right' ? 'right' : 'left');
                var drawX = (p.align === 'center') ? (x + w / 2) : ((p.align === 'right') ? (x + w) : x);
                ctx.fillText(line.trim(), drawX, curY + 28);
                curY += 34;
              }
            });
          }
        });
      }

      if(callback) callback();
    });
  }

  // Render current slide to local stage & streaming canvas with smooth transitions
  function renderPptSlideToStage(index, dir){
    if(!activePptDeck || !activePptDeck.active) return;
    if(index < 0 || index >= activePptDeck.totalSlides) return;
    activePptDeck.currentIndex = index;

    var slide = activePptDeck.slides[index];
    var isNext = (dir === 'next' || dir === undefined || dir > 0);

    // Update slide counter
    var counterText = 'Slide ' + (index + 1) + ' / ' + activePptDeck.totalSlides;
    $('.stage-slide-counter').text(counterText).addClass('show');

    // Update streaming canvas
    var canvas = document.getElementById('pptStreamingCanvas');
    if(canvas){
      drawSlideToCanvas(slide, canvas, function(){
        if(canvas.captureStream && activePptDeck.canvasStream){
          var track = activePptDeck.canvasStream.getVideoTracks()[0];
          if(track && track.requestFrame) track.requestFrame();
        }
        _pumpPptStreamFrames(10);
      });
    }

    // Update DOM layer in presenter tile
    var presenterTile = document.getElementById('localTile') || document.querySelector('.presenter-tile');
    if(presenterTile){
      var layer = presenterTile.querySelector('.ppt-interactive-layer');
      if(!layer){
        layer = document.createElement('div');
        layer.className = 'ppt-interactive-layer active';
        layer.id = 'pptInteractiveLayer';
        presenterTile.appendChild(layer);
        layer.onclick = function(e){
          e.stopPropagation();
          var rect = layer.getBoundingClientRect();
          var clickX = e.clientX - rect.left;
          if(clickX > rect.width * 0.35){
            advancePresentationSlide(1);
          } else {
            advancePresentationSlide(-1);
          }
        };
      }
      layer.classList.add('active');
      if(slide.bgImage){
        layer.style.backgroundImage = "url('" + slide.bgImage + "')";
        layer.style.backgroundColor = '#050811';
      } else {
        layer.style.backgroundImage = 'none';
        layer.style.backgroundColor = '#ffffff';
      }

      // Smooth horizontal slide transition animation
      var outOffset = isNext ? 45 : -45;
      layer.style.transition = 'none';
      layer.style.transform = 'translate3d(' + outOffset + 'px, 0, 0)';
      layer.style.opacity = '0.65';
      void layer.offsetWidth;
      layer.style.transition = 'transform 0.22s cubic-bezier(0.22, 1, 0.36, 1), opacity 0.22s ease';
      layer.style.transform = 'translate3d(0, 0, 0)';
      layer.style.opacity = '1';
    }

    showSwipeCue(isNext ? 'next' : 'prev');
    broadcastSlideNav(isNext ? 'next' : 'prev');
    broadcastPptSlideChange(index, activePptDeck.totalSlides, isNext ? 'next' : 'prev');
  }

  // Advance presentation slide forward (+1) or backward (-1)
  function advancePresentationSlide(direction){
    if(!isCurrentUserPresenter()) return;

    if(activePptDeck && activePptDeck.active && activePptDeck.slides.length > 0){
      var newIdx = activePptDeck.currentIndex + direction;
      if(newIdx >= 0 && newIdx < activePptDeck.totalSlides){
        renderPptSlideToStage(newIdx, direction > 0 ? 'next' : 'prev');
      } else {
        showToast(direction > 0 ? 'Last slide reached' : 'First slide reached', 'blue');
      }
      return;
    }

    // In live screen share mode without loaded presentation file
    var isNext = (direction > 0);
    triggerPresenterSlideMove(isNext ? 'next' : 'prev');
    showPptFilePrompt();
  }

  function broadcastPptSlideChange(index, total, dir){
    var payload = { type: 'ppt_slide_nav', slideIndex: index, total: total, dir: dir };
    var jsonStr = JSON.stringify(payload);
    for(var pid in dataConnections){
      try {
        var c = dataConnections[pid];
        if(!c) continue;
        if(c.readyState === 'open'){ c.send(jsonStr); }
        else if(c.open && typeof c.send === 'function'){ c.send(payload); }
      } catch(e){}
    }
  }

  function handleRemotePptSlideNav(data){
    var counter = document.querySelector('.stage-slide-counter');
    if(counter && data.slideIndex !== undefined && data.total){
      counter.textContent = 'Slide ' + (data.slideIndex + 1) + ' / ' + data.total;
      counter.classList.add('show');
    }
    handleRemoteSlideNav(data.dir || 'next');
  }

  function showPptFilePrompt(){
    var stage = document.getElementById('screenStageWrap');
    if(!stage) return;
    var promptEl = stage.querySelector('.stage-ppt-prompt');
    if(!promptEl){
      promptEl = document.createElement('div');
      promptEl.className = 'stage-ppt-prompt';
      promptEl.innerHTML = '<div style="display:flex;align-items:center;gap:10px;"><i class="fa fa-file-powerpoint-o" style="color:#f97316;font-size:16px;"></i><span>Open PowerPoint (.pptx / .pdf) for direct on-screen slide clicks &amp; swipes</span><button type="button" class="btn btn-xs btn-warning" onclick="openPresentationFilePicker()" style="font-weight:700;border-radius:6px;padding:3px 9px;margin-left:4px;">Select File</button></div>';
      stage.appendChild(promptEl);
    }
    promptEl.classList.add('show');
    clearTimeout(promptEl._timer);
    promptEl._timer = setTimeout(function(){
      promptEl.classList.remove('show');
    }, 4500);
  }

  // Trigger presenter slide move with smooth transition animation & peer sync
  function triggerPresenterSlideMove(direction){
    if(!isCurrentUserPresenter()) return;
    var stageWrap = document.getElementById('screenStageWrap');
    if(!stageWrap) return;

    var tile = stageWrap.querySelector('.video-tile.screen-tile') || stageWrap;
    var slide = tile.querySelector('video') || tile;

    var isNext = (direction === 'next' || direction === 'right');
    showSwipeCue(isNext ? 'next' : 'prev');

    // Smooth PowerPoint slide transition on the slide content (no frame shaking)
    var outOffset = isNext ? -65 : 65;
    var inOffset = isNext ? 55 : -55;

    slide.style.transition = 'transform 0.15s cubic-bezier(0.25, 0.1, 0.25, 1), opacity 0.15s ease';
    slide.style.transform = 'translate3d(' + outOffset + 'px, 0, 0)';
    slide.style.opacity = '0.55';

    setTimeout(function(){
      slide.style.transition = 'none';
      slide.style.transform = 'translate3d(' + inOffset + 'px, 0, 0)';
      void slide.offsetWidth; // Force reflow
      slide.style.transition = 'transform 0.25s cubic-bezier(0.22, 1, 0.36, 1), opacity 0.25s ease';
      slide.style.transform = 'translate3d(0, 0, 0)';
      slide.style.opacity = '1';
    }, 150);

    broadcastSlideNav(isNext ? 'next' : 'prev');
  }

  function broadcastSlideNav(direction){
    var payload = { type: 'slide_nav', direction: direction };
    var jsonStr = JSON.stringify(payload);
    for(var pid in dataConnections){
      try {
        var c = dataConnections[pid];
        if(!c) continue;
        if(c.readyState === 'open'){ c.send(jsonStr); }
        else if(c.open && typeof c.send === 'function'){ c.send(payload); }
      } catch(e){}
    }
  }

  function handleRemoteSlideNav(direction){
    var stageWrap = document.getElementById('screenStageWrap');
    if(!stageWrap) return;
    var tile = stageWrap.querySelector('.video-tile.screen-tile') || stageWrap;
    var slide = tile.querySelector('video') || tile;
    var isNext = (direction === 'next' || direction === 'right');
    showSwipeCue(isNext ? 'next' : 'prev');

    var inOffset = isNext ? 30 : -30;
    slide.style.transition = 'transform 0.14s ease-out, opacity 0.14s ease';
    slide.style.transform = 'translate3d(' + (-inOffset) + 'px, 0, 0)';
    slide.style.opacity = '0.7';

    setTimeout(function(){
      slide.style.transition = 'transform 0.22s cubic-bezier(0.22, 1, 0.36, 1), opacity 0.22s ease';
      slide.style.transform = 'translate3d(0, 0, 0)';
      slide.style.opacity = '1';
    }, 140);
  }

  // Touch & Swipe Gestures on presentation stage — ONLY the presenter can swipe/move, NOT viewers!
  function attachStageTouchGestures(stageWrap){
    if(!stageWrap || stageWrap._hasTouchGestures) return;
    stageWrap._hasTouchGestures = true;

    var startX = 0;
    var startY = 0;
    var currentX = 0;
    var isDragging = false;
    var lastTapTime = 0;

    var getSlideEl = function(){
      var tile = stageWrap.querySelector('.video-tile.screen-tile');
      return (tile && (tile.querySelector('.ppt-interactive-layer') || tile.querySelector('video'))) || tile || stageWrap;
    };

    stageWrap.addEventListener('touchstart', function(e){
      // Don't drag slide if tapping control buttons (Next, Prev, Theater, Stop Share, Open PPT)
      if(e.target.closest('.stage-slide-nav-btn') || e.target.closest('.stage-theater-btn') || e.target.closest('.screen-stop-btn') || e.target.closest('.stage-ppt-open-btn')){
        return;
      }
      // STRICT: ONLY the user presenting PowerPoint can swipe/move, NOT viewers!
      if(!isCurrentUserPresenter()) return;

      if(e.touches.length === 1){
        var touch = e.touches[0];
        startX = touch.clientX;
        startY = touch.clientY;
        currentX = touch.clientX;
        isDragging = true;
        var slide = getSlideEl();
        if(slide) slide.style.transition = 'none'; // Instant 0ms response during finger drag
      }
    }, { passive: true });

    stageWrap.addEventListener('touchmove', function(e){
      if(!isDragging || !isCurrentUserPresenter() || e.touches.length !== 1) return;
      var touch = e.touches[0];
      var diffX = touch.clientX - startX;
      var diffY = touch.clientY - startY;

      // Handle horizontal swipe if horizontal motion exceeds vertical
      if(Math.abs(diffX) > Math.abs(diffY) && Math.abs(diffX) > 8){
        currentX = touch.clientX;
        var slide = getSlideEl();
        if(slide){
          var damp = diffX * 0.45; // Smooth responsive finger drag
          slide.style.transform = 'translate3d(' + damp + 'px, 0, 0)';
        }
      }
    }, { passive: true });

    var onTouchEnd = function(){
      if(!isDragging || !isCurrentUserPresenter()) return;
      isDragging = false;
      var slide = getSlideEl();
      var diffX = currentX - startX;

      if(slide){
        slide.style.transition = 'transform 0.25s cubic-bezier(0.22, 1, 0.36, 1)';
        slide.style.transform = 'translate3d(0, 0, 0)';
      }

      // Detect swipe gesture threshold (> 40px) to move presentation slide
      if(Math.abs(diffX) > 40){
        var dir = (diffX < 0) ? 1 : -1; // Swiping left advances to next slide (+1)
        advancePresentationSlide(dir);
      }

      // Responsive double-tap detection to toggle Theater Mode (< 320ms)
      var now = Date.now();
      if(now - lastTapTime < 320 && Math.abs(diffX) < 15){
        toggleTheaterMode();
      }
      lastTapTime = now;
    };

    stageWrap.addEventListener('touchend', onTouchEnd, { passive: true });
    stageWrap.addEventListener('touchcancel', onTouchEnd, { passive: true });

    // Presenter Keyboard Navigation (Left/Right arrow keys, PageUp/PageDown, Space)
    if(!window._hasPresenterKeyNav){
      window._hasPresenterKeyNav = true;
      window.addEventListener('keydown', function(e){
        if(!isCurrentUserPresenter()) return;
        var tag = (document.activeElement && document.activeElement.tagName) ? document.activeElement.tagName.toLowerCase() : '';
        if(tag === 'input' || tag === 'textarea' || (document.activeElement && document.activeElement.isContentEditable)){
          return; // Do not intercept typing in chat
        }
        if(e.key === 'ArrowRight' || e.key === 'PageDown' || e.key === ' '){
          e.preventDefault();
          advancePresentationSlide(1);
        } else if(e.key === 'ArrowLeft' || e.key === 'PageUp'){
          e.preventDefault();
          advancePresentationSlide(-1);
        }
      });
    }
  }

  function showSwipeCue(dir){
    var stage = document.getElementById('screenStageWrap');
    if(!stage) return;
    var cue = stage.querySelector('.swipe-indicator-cue');
    if(!cue){
      cue = document.createElement('div');
      cue.className = 'swipe-indicator-cue';
      stage.appendChild(cue);
    }
    var isNext = (dir === 'next' || dir === 'right' || dir > 0);
    cue.className = 'swipe-indicator-cue show';
    cue.innerHTML = isNext ? 'Next Slide &nbsp;<i class="fa fa-chevron-right"></i>' : '<i class="fa fa-chevron-left"></i>&nbsp; Previous Slide';
    clearTimeout(cue._timer);
    cue._timer = setTimeout(function(){
      cue.classList.remove('show');
    }, 600);
  }

  function toggleTheaterMode(){
    var grid = document.getElementById('videoGrid');
    if(!grid || !grid.classList.contains('screen-mode')) return;
    var isTheater = grid.classList.toggle('theater-mode');
    var btn = document.querySelector('.stage-theater-btn');
    if(btn){
      btn.innerHTML = isTheater ? '<i class="fa fa-compress"></i>' : '<i class="fa fa-expand"></i>';
      btn.title = isTheater ? 'Exit Full Stage' : 'Expand Full Stage';
    }
    _updateScreenLayout();
  }

  // Dynamic Screen Share Stage & Participant Sidebar Layout (Online Class Style)
  function _updateScreenLayout(){
    var grid = document.getElementById('videoGrid');
    if(!grid) return;

    var hasActiveShare = !!(isSharingScreen || (activePptDeck && activePptDeck.active) || activePresenterPeerId || grid.querySelector('.screen-tile'));
    if(grid.classList.contains('screen-mode') && !hasActiveShare){
      grid.classList.remove('screen-mode', 'theater-mode');
    }

    var isScreen = grid.classList.contains('screen-mode');
    if(isScreen){
      grid.style.gridTemplateColumns = '';
      grid.style.gridAutoRows = '';
      grid.style.justifyContent = '';
      grid.style.alignContent = '';
      grid.style.overflowY = 'hidden';

      var stageWrap = document.getElementById('screenStageWrap');
      if(!stageWrap){
        stageWrap = document.createElement('div');
        stageWrap.className = 'screen-stage-wrap';
        stageWrap.id = 'screenStageWrap';
        grid.appendChild(stageWrap);
        attachStageTouchGestures(stageWrap);
      } else {
        attachStageTouchGestures(stageWrap);
      }

      // Add top-center floating expand / theater toggle button (Matches Picture 1!)
      var theaterBtn = stageWrap.querySelector('.stage-theater-btn');
      if(!theaterBtn){
        theaterBtn = document.createElement('button');
        theaterBtn.type = 'button';
        theaterBtn.className = 'stage-theater-btn';
        theaterBtn.title = 'Toggle Full Stage View';
        theaterBtn.innerHTML = grid.classList.contains('theater-mode') ? '<i class="fa fa-compress"></i>' : '<i class="fa fa-expand"></i>';
        theaterBtn.onclick = function(e){
          e.stopPropagation();
          toggleTheaterMode();
        };
        stageWrap.appendChild(theaterBtn);
      }

      // Identify the presenter tile (whether local teacher or remote teacher presenting)
      var isLocalPresenter = (activePresenterPeerId === 'local' || activePresenterPeerId === MY_PEER_ID || (isSharingScreen && screenStream) || (activePptDeck && activePptDeck.active));

      // Slide Counter Badge (top-left on stage)
      var slideCounter = stageWrap.querySelector('.stage-slide-counter');
      if(!slideCounter){
        slideCounter = document.createElement('div');
        slideCounter.className = 'stage-slide-counter';
        stageWrap.appendChild(slideCounter);
      }
      if(activePptDeck && activePptDeck.active){
        slideCounter.textContent = 'Slide ' + (activePptDeck.currentIndex + 1) + ' / ' + activePptDeck.totalSlides;
        slideCounter.classList.add('show');
      } else {
        slideCounter.classList.remove('show');
      }

      // Open PowerPoint button hidden per user request
      var openPptBtn = stageWrap.querySelector('.stage-ppt-open-btn');
      if(openPptBtn) openPptBtn.remove();

      // Presenter Slide Navigation Arrows (ONLY visible and usable for the presenter!)
      var prevBtn = stageWrap.querySelector('.stage-slide-nav-btn.nav-prev');
      var nextBtn = stageWrap.querySelector('.stage-slide-nav-btn.nav-next');
      if(isLocalPresenter){
        if(!prevBtn){
          prevBtn = document.createElement('button');
          prevBtn.type = 'button';
          prevBtn.className = 'stage-slide-nav-btn nav-prev';
          prevBtn.title = 'Previous Slide (Left Arrow)';
          prevBtn.innerHTML = '<i class="fa fa-chevron-left"></i>';
          prevBtn.onclick = function(e){
            e.preventDefault();
            e.stopPropagation();
            advancePresentationSlide(-1);
          };
          stageWrap.appendChild(prevBtn);
        } else {
          prevBtn.onclick = function(e){
            e.preventDefault();
            e.stopPropagation();
            advancePresentationSlide(-1);
          };
        }
        if(!nextBtn){
          nextBtn = document.createElement('button');
          nextBtn.type = 'button';
          nextBtn.className = 'stage-slide-nav-btn nav-next';
          nextBtn.title = 'Next Slide (Right Arrow)';
          nextBtn.innerHTML = '<i class="fa fa-chevron-right"></i>';
          nextBtn.onclick = function(e){
            e.preventDefault();
            e.stopPropagation();
            advancePresentationSlide(1);
          };
          stageWrap.appendChild(nextBtn);
        } else {
          nextBtn.onclick = function(e){
            e.preventDefault();
            e.stopPropagation();
            advancePresentationSlide(1);
          };
        }
        prevBtn.style.display = 'flex';
        nextBtn.style.display = 'flex';
      } else {
        if(prevBtn) prevBtn.style.display = 'none';
        if(nextBtn) nextBtn.style.display = 'none';
      }

      var studentsWrap = document.getElementById('screenStudentsWrap');
      if(!studentsWrap){
        studentsWrap = document.createElement('div');
        studentsWrap.className = 'screen-students-wrap';
        studentsWrap.id = 'screenStudentsWrap';
        grid.appendChild(studentsWrap);
      }

      var presenterTile = null;

      if(isLocalPresenter){
        presenterTile = document.getElementById('localTile');
      } else if(activePresenterPeerId){
        var safePid = String(activePresenterPeerId).replace(/[^a-zA-Z0-9_-]/g, '_');
        presenterTile = document.getElementById('tile_' + safePid) || document.querySelector('[data-peer="' + activePresenterPeerId + '"]');
        if(!presenterTile){
          ensureRemotePeerTile(knownPeers[activePresenterPeerId] || { peer_id: activePresenterPeerId, is_screen_on: 1 });
          presenterTile = document.getElementById('tile_' + safePid);
        }
      } else {
        presenterTile = grid.querySelector('.screen-tile');
      }

      if(presenterTile){
        presenterTile.classList.add('screen-tile', 'presenter-tile');
        presenterTile.classList.remove('cam-off-state');
        var pVid = presenterTile.querySelector('video');
        if(pVid){
          pVid.classList.add('is-screen');
          pVid.style.display = 'block';
          pVid.style.visibility = 'visible';
          pVid.style.opacity = '1';
          if(pVid.srcObject && pVid.paused) pVid.play().catch(function(){});
        }
        var pAv = presenterTile.querySelector('.tile-avatar');
        if(pAv) pAv.style.display = 'none';
        if(presenterTile.parentElement !== stageWrap){
          stageWrap.appendChild(presenterTile);
        }
        // Always guarantee stage controls (nav buttons, counter, open PPT, theater button) stay in front of the presentation tile
        if(slideCounter && slideCounter.parentElement === stageWrap) stageWrap.appendChild(slideCounter);
        if(openPptBtn && openPptBtn.parentElement === stageWrap) stageWrap.appendChild(openPptBtn);
        if(prevBtn && prevBtn.parentElement === stageWrap) stageWrap.appendChild(prevBtn);
        if(nextBtn && nextBtn.parentElement === stageWrap) stageWrap.appendChild(nextBtn);
        if(theaterBtn && theaterBtn.parentElement === stageWrap) stageWrap.appendChild(theaterBtn);
        presenterTile.style.width = '100%';
        presenterTile.style.height = '100%';
      }

      // Move ALL OTHER TILES into studentsWrap (including #localTile when viewer, and all remote teachers)
      var allTiles = grid.querySelectorAll('.video-tile');
      allTiles.forEach(function(tile){
        if(tile === presenterTile) return;
        tile.classList.remove('screen-tile', 'presenter-tile');
        var tVid = tile.querySelector('video');
        if(tVid) tVid.classList.remove('is-screen');
        if(tile.parentElement !== studentsWrap){
          studentsWrap.appendChild(tile);
        }
        tile.style.width = '';
        tile.style.height = '';
      });

      // Also clean up any tiles remaining direct children of grid
      Array.from(grid.children).forEach(function(child){
        if(child !== stageWrap && child !== studentsWrap && child.classList && child.classList.contains('video-tile')){
          if(child === presenterTile){
            stageWrap.appendChild(child);
          } else {
            studentsWrap.appendChild(child);
          }
        }
      });

      // Update sidebar visibility and stage width
      var sideCount = studentsWrap.querySelectorAll('.video-tile').length;
      if(sideCount === 0 || grid.classList.contains('theater-mode')){
        studentsWrap.style.display = 'none';
        stageWrap.style.flex = '1 1 100%';
        stageWrap.style.width = '100%';
      } else {
        studentsWrap.style.display = 'flex';
        stageWrap.style.flex = '1 1 calc(100% - 252px)';
        stageWrap.style.width = '';
      }
    } else {
      // Exiting screen mode: unpack tiles back to main videoGrid
      var sWrap = document.getElementById('screenStageWrap');
      var stWrap = document.getElementById('screenStudentsWrap');

      if(stWrap){
        Array.from(stWrap.children).forEach(function(tile){
          grid.appendChild(tile);
          tile.style.width = '';
          tile.style.height = '';
        });
        stWrap.remove();
      }
      if(sWrap){
        Array.from(sWrap.children).forEach(function(tile){
          if(tile.classList && tile.classList.contains('video-tile')){
            grid.appendChild(tile);
            tile.style.width = '';
            tile.style.height = '';
          }
        });
        sWrap.remove();
      }
      grid.classList.remove('theater-mode');
      updateGridDimensions();
    }
  }

  // Spotlight Screen Share Presentation Mode (Online Class Style)
  function setScreenShareMode(isOn, presenterId, presenterName){
    var grid = document.getElementById('videoGrid');
    if(!grid) return;

    if(isOn){
      activePresenterPeerId = presenterId;
      grid.classList.add('screen-mode');
      $('.floating-meeting-code').addClass('screen-hidden');

      // Clear previous presenter markings
      $('.video-tile').removeClass('screen-tile presenter-tile');
      $('.video-tile video').removeClass('is-screen');
      $('.screen-badge').remove();
      $('.screen-stop-btn').remove();

      var isLocal = (presenterId === 'local' || presenterId === MY_PEER_ID);
      var targetTileId = isLocal ? 'localTile' : ('tile_' + String(presenterId).replace(/[^a-zA-Z0-9_-]/g, '_'));
      var targetTile = document.getElementById(targetTileId);

      // If remote presenter tile does not exist yet in DOM, render it immediately!
      if(!targetTile && !isLocal && presenterId){
        var meta = knownPeers[presenterId] || { peer_id: presenterId, name: presenterName, is_screen_on: 1 };
        ensureRemotePeerTile(meta);
        targetTile = document.getElementById(targetTileId);
      }

      var dName = isLocal ? 'You are' : (presenterName || (knownPeers[presenterId] ? knownPeers[presenterId].name : 'Faculty'));

      // If another teacher is presenting, lock the screen share button for everyone else!
      if(!isLocal){
        $('#btnScreen').addClass('locked-by-peer').attr('title', dName + ' is currently presenting. Wait until share ends.');
      } else {
        $('#btnScreen').removeClass('locked-by-peer');
      }

      if(targetTile){
        targetTile.classList.add('screen-tile', 'presenter-tile');
        targetTile.classList.remove('cam-off-state');
        var vid = targetTile.querySelector('video');
        if(vid) vid.classList.add('is-screen');

        // Presenter name badge erased per user request - only slide counter is shown!

        if(isLocal){
          var stopBtn = document.createElement('button');
          stopBtn.type = 'button';
          stopBtn.className = 'screen-stop-btn';
          stopBtn.innerHTML = '<i class="fa fa-stop"></i> Stop Share';
          stopBtn.onclick = function(e){ e.stopPropagation(); stopScreenShare(); };
          targetTile.appendChild(stopBtn);
        }
      }
      _updateScreenLayout();
    } else {
      if(activePresenterPeerId === presenterId || !presenterId || presenterId === 'local' || presenterId === MY_PEER_ID){
        activePresenterPeerId = null;
        grid.classList.remove('screen-mode', 'theater-mode');
        $('.floating-meeting-code').removeClass('screen-hidden');
        $('#btnScreen').removeClass('locked-by-peer on').attr('title', 'Share Screen');
        $('.video-tile').removeClass('screen-tile presenter-tile');
        $('.video-tile video').removeClass('is-screen');
        $('.screen-badge').remove();
        $('.screen-stop-btn').remove();
        _updateScreenLayout();
      }
    }
  }

  // Toggle Presentation / Screen Share
  function toggleScreenShare(){
    if(isSharingScreen || (activePptDeck && activePptDeck.active)){
      stopScreenShare();
      return;
    }
    // STRICT CHECK: Only ONE teacher can use screen share / PowerPoint presentation at a time!
    if(activePresenterPeerId && activePresenterPeerId !== 'local' && activePresenterPeerId !== MY_PEER_ID){
      var curPresenterName = (knownPeers[activePresenterPeerId] ? knownPeers[activePresenterPeerId].name : 'Another faculty member');
      showToast(curPresenterName + ' is currently presenting. Only one presentation can run at a time.', 'red');
      return;
    }

    // Open choice modal (PowerPoint File or Live Screen)
    if($('#presentationChoiceModal').length){
      $('#presentationChoiceModal').modal('show');
    } else {
      startLiveScreenShare();
    }
  }

  // Start live screen / application window capture
  function startLiveScreenShare(){
    if(!navigator.mediaDevices || !navigator.mediaDevices.getDisplayMedia){
      alert('Screen sharing is not supported on this browser or device.');
      return;
    }

    var startSharing = function(stream){
      screenStream = stream;
      isSharingScreen = true;
      var screenTrack = stream.getVideoTracks()[0];

      // Replace video track in all active peer calls
      for(var pid in activeCalls){
        var pc = activeCalls[pid].peerConnection;
        if(pc && pc.getSenders){
          var senders = pc.getSenders();
          var sender = senders.find(function(s){ return s.track && s.track.kind === 'video'; });
          if(sender){
            sender.replaceTrack(screenTrack).catch(function(e){ console.warn('replaceTrack err:', e); });
          }
        }
      }

      var localVid = document.getElementById('localVideo');
      if(localVid){
        localVid.srcObject = stream;
        localVid.classList.add('is-screen');
      }
      $('#localTile').removeClass('cam-off-state').addClass('screen-tile presenter-tile');
      $('#btnScreen').addClass('on').attr('title', 'Stop Sharing Screen');

      setScreenShareMode(true, 'local', MY_NAME);

      screenTrack.onended = function(){ stopScreenShare(); };
      broadcastScreenState(true, MY_PEER_ID, MY_NAME);
      broadcastMediaState();
      sendHeartbeat();
      showToast('Screen sharing started', 'green');
    };

    // Attempt with audio first; if rejected/unsupported, fall back to video-only
    navigator.mediaDevices.getDisplayMedia({ video: { cursor: 'always' }, audio: true })
      .then(startSharing)
      .catch(function(err){
        if(err && err.name === 'NotAllowedError'){
          return;
        }
        navigator.mediaDevices.getDisplayMedia({ video: { cursor: 'always' }, audio: false })
          .then(startSharing)
          .catch(function(err2){
            if(err2 && err2.name !== 'NotAllowedError'){
              console.warn('Screen share error:', err2);
              alert('Could not start screen sharing: ' + (err2.message || 'Permission denied'));
            }
          });
      });
  }

  function stopScreenShare(){
    if(screenStream){
      try {
        screenStream.getTracks().forEach(function(t){ t.stop(); });
      } catch(e){}
      screenStream = null;
    }

    // Teardown active PPT deck if running
    if(activePptDeck && activePptDeck.active){
      activePptDeck.active = false;
      activePptDeck.slides = [];
      activePptDeck.currentIndex = 0;
      activePptDeck.totalSlides = 0;
      if(_pptKeepaliveInterval){
        clearInterval(_pptKeepaliveInterval);
        _pptKeepaliveInterval = null;
      }
      if(activePptDeck.canvasStream){
        try {
          activePptDeck.canvasStream.getTracks().forEach(function(t){ t.stop(); });
        } catch(e){}
        activePptDeck.canvasStream = null;
      }
      $('.ppt-interactive-layer').removeClass('active').empty();
      $('.stage-slide-counter').removeClass('show');
    }

    isSharingScreen = false;
    $('#btnScreen').removeClass('on').attr('title', 'Share Screen');

    var camTrack = (localStream && localStream.getVideoTracks().length > 0) ? localStream.getVideoTracks()[0] : null;
    if(camTrack){
      for(var pid in activeCalls){
        var pc = activeCalls[pid].peerConnection;
        if(pc && pc.getSenders){
          var senders = pc.getSenders();
          var sender = senders.find(function(s){ return s.track && s.track.kind === 'video'; });
          if(sender){
            sender.replaceTrack(camTrack).catch(function(e){ console.warn('revert replaceTrack err:', e); });
          }
        }
      }
    }

    var localVid = document.getElementById('localVideo');
    if(localVid){
      localVid.classList.remove('is-screen');
      localVid.srcObject = localStream;
    }
    $('#localTile').removeClass('screen-tile presenter-tile');
    if(!isCamOn) $('#localTile').addClass('cam-off-state');

    setScreenShareMode(false, 'local');
    broadcastScreenState(false, MY_PEER_ID, MY_NAME);
    broadcastMediaState();
    sendHeartbeat();
    showToast('Presentation stopped', 'green');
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

  // Append Chat Message with 0ms Optimistic Rendering and De-duplication
  function appendChatMessage(m, isMine){
    if(!m || !m.message) return;
    var dbId = m.id ? parseInt(m.id, 10) : 0;
    if(dbId > 0 && dbId > lastMessageId){
      lastMessageId = dbId;
    }

    // Deduplication check
    if(dbId > 0 && renderedMsgKeys['db_' + dbId]) return;
    if(m.temp_id && renderedMsgKeys['temp_' + m.temp_id]) return;

    var fpKey = 'fp_' + (m.user_code || '') + '_' + String(m.message).trim() + '_' + (m.msg_time || '');
    if(renderedMsgKeys[fpKey]) return;

    if(dbId > 0) renderedMsgKeys['db_' + dbId] = true;
    if(m.temp_id) renderedMsgKeys['temp_' + m.temp_id] = true;
    renderedMsgKeys[fpKey] = true;

    $('#chatEmptyState').hide();
    var container = document.getElementById('chatMessagesContainer');
    if(!container) return;

    var wasNearBottom = (container.scrollHeight - container.scrollTop - container.clientHeight < 70);

    var row = document.createElement('div');
    row.className = 'lc-msg-row ' + (isMine ? 'self' : 'other');

    var senderDiv = document.createElement('div');
    senderDiv.className = 'lc-msg-sender';
    senderDiv.textContent = isMine ? 'You' : (m.sender_name || 'Faculty Member');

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

    if(wasNearBottom || isMine || $('#lcChatDrawer').hasClass('open')){
      container.scrollTop = container.scrollHeight;
    }
  }

  // Instant Chat Message Submission (0ms delivery via WebRTC + optimistic render + async DB backup)
  function submitChatMessage(e){
    if(e) e.preventDefault();
    var input = document.getElementById('chatInput');
    var text = (input.value || '').trim();
    if(!text) return;
    input.value = '';

    var now = new Date();
    var timeStr = now.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit', hour12: true });
    var tempId = 'cmsg_' + Date.now() + '_' + Math.floor(Math.random() * 100000);

    var msgObj = {
      type: 'chat_msg',
      temp_id: tempId,
      meeting_code: MEETING_CODE,
      user_code: MY_TC,
      sender_name: MY_NAME,
      message: text,
      msg_time: timeStr
    };

    // 1. Instant local render (0ms feedback!)
    appendChatMessage(msgObj, true);

    // 2. Instant WebRTC DataChannel delivery to all connected teachers (0ms delivery!)
    broadcastChatMessage(msgObj);

    // 3. Asynchronous DB persistence in background
    $.ajax({
      url: BASE_URL + '/meeting_room?api=send_message',
      method: 'POST',
      data: { meeting_code: MEETING_CODE, message: text },
      dataType: 'json',
      success: function(res){
        if(res && res.id){
          renderedMsgKeys['db_' + res.id] = true;
          if(res.id > lastMessageId) lastMessageId = res.id;
        }
      }
    });
  }

  function handleChatKeyDown(e){
    if(e.key === 'Enter' && !e.shiftKey){
      e.preventDefault();
      submitChatMessage();
    }
  }

  // Poll Chat Messages (Background sync for message history and late arrivals)
  function pollChatMessages(){
    $.ajax({
      url: BASE_URL + '/meeting_room?api=get_messages&meeting_code=' + encodeURIComponent(MEETING_CODE) + '&last_id=' + lastMessageId,
      method: 'GET',
      dataType: 'json',
      success: function(res){
        if(res.success && res.messages && res.messages.length > 0){
          res.messages.forEach(function(m){
            appendChatMessage(m, m.user_code === MY_TC);
          });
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

  // Initialize Session: Adaptive HD Video + Studio Clear Voice for Any Hardware & Connection
  $(document).ready(function(){
    // Unlock autoplay audio on any user interaction in document
    var unlockAutoplay = function(){
      $('video').each(function(){
        if(this.srcObject && this.paused){
          this.play().catch(function(){});
        }
      });
      document.removeEventListener('click', unlockAutoplay);
      document.removeEventListener('touchstart', unlockAutoplay);
    };
    document.addEventListener('click', unlockAutoplay, { once: true });
    document.addEventListener('touchstart', unlockAutoplay, { once: true });

    navigator.mediaDevices.getUserMedia({
      video: {
        width: { ideal: 1280 },
        height: { ideal: 720 },
        frameRate: { ideal: 30, max: 30 }
      },
      audio: {
        echoCancellation: true,
        noiseSuppression: true,
        autoGainControl: true,
        channelCount: 1,
        sampleRate: 48000,
        googEchoCancellation: true,
        googNoiseSuppression: true,
        googHighpassFilter: false,
        googAutoGainControl: true,
        googAutoGainControl2: true
      }
    }).then(function(stream){
      localStream = stream;
      var vid = document.getElementById('localVideo');
      if(vid){ vid.srcObject = stream; vid.play().catch(function(){}); }
      setupSpeakingDetection(stream, 'localTile');
      initPeerJS();
    }).catch(function(err){
      console.warn('Standard constraints failed, trying relaxed getUserMedia fallback:', err);
      navigator.mediaDevices.getUserMedia({ video: true, audio: true })
      .then(function(stream){
        localStream = stream;
        var vid = document.getElementById('localVideo');
        if(vid){ vid.srcObject = stream; vid.play().catch(function(){}); }
        setupSpeakingDetection(stream, 'localTile');
        initPeerJS();
      }).catch(function(err2){
        console.warn('Camera/mic access failed, using fallback stream:', err2);
        localStream = createFallbackStream();
        var vid = document.getElementById('localVideo');
        if(vid){ vid.srcObject = localStream; }
        $('#localTile').addClass('cam-off-state');
        isCamOn = false;
        $('#btnCam').removeClass('on').addClass('danger-off');
        initPeerJS();
      });
    });

    function initPeerJS(){
      if(peer){
        try { peer.destroy(); } catch(e){}
        peer = null;
      }
      MY_PEER_ID = 'CL-' + MEETING_CODE + '-' + MY_TC.replace(/[^a-zA-Z0-9]/g, '') + '-' + Math.floor(100 + Math.random() * 900);
      try {
        peer = new Peer(MY_PEER_ID, {
          debug: 0,
          config: {
            iceServers: ICE_SERVERS,
            iceTransportPolicy: 'all',
            iceCandidatePoolSize: 2,
            bundlePolicy: 'max-bundle',
            rtcpMuxPolicy: 'require'
          }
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
            if(!peerDiscoveryTimer) peerDiscoveryTimer = setInterval(pollActivePeers, 1500);
            if(!heartbeatTimer) heartbeatTimer = setInterval(sendHeartbeat, 3000);
            pollChatMessages();
            if(!chatPollTimer) chatPollTimer = setInterval(pollChatMessages, 1500);
          }
        });
      });

      peer.on('call', function(call){
        var pid = call.peer;
        if(call.metadata){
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
          if(typeof call.metadata.is_screen_on !== 'undefined'){
            var scrState = (parseInt(call.metadata.is_screen_on, 10) === 1 || call.metadata.is_screen_on === 1 || call.metadata.is_screen_on === true);
            if(scrState){
              setScreenShareMode(true, pid, call.metadata.name || 'Faculty Member');
            }
          }
        }

        // Clean up superseded call to same peer
        if(activeCalls[pid] && activeCalls[pid] !== call){
          try { activeCalls[pid].close(); } catch(e){}
          delete activeCalls[pid];
        }

        var outboundStream = getActiveOutboundStream();
        call.answer(outboundStream);
        setupPeerCall(call);
      });

      peer.on('connection', function(conn){
        setupDataConnection(conn);
      });

      peer.on('disconnected', function(){
        console.warn('Signaling disconnected, reconnecting...');
        if(peer && !peer.destroyed){
          try { peer.reconnect(); } catch(e){}
        }
      });

      peer.on('error', function(err){
        console.warn('Peer error:', err);
        if(err.type === 'unavailable-id'){
          setTimeout(initPeerJS, 600);
        } else if(err.type === 'disconnected' || err.type === 'network' || err.type === 'server-error'){
          if(peer && !peer.destroyed){
            try { peer.reconnect(); } catch(e){}
          }
        }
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
  <div class="sb-brand" style="padding:18px 16px 14px;border-bottom:1px solid rgba(255,255,255,.08);display:block;">
    <div style="display:flex;align-items:center;gap:10px;">
      <div class="sb-logo" style="width:38px;height:38px;border-radius:50%;background:transparent !important;box-shadow:none !important;border:none !important;outline:none !important;padding:0 !important;margin:0 !important;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0;">
        <img src="<?php echo cenlearn_base_url(); ?>/dist/img/cenlearn_logo.png?v=<?php echo file_exists(__DIR__ . '/../dist/img/cenlearn_logo.png') ? filemtime(__DIR__ . '/../dist/img/cenlearn_logo.png') : '3.5'; ?>" alt="CenLearn Logo" style="width:100%;height:100%;max-width:38px;max-height:38px;object-fit:contain;border-radius:50%;display:block;background:transparent !important;border:none !important;outline:none !important;box-shadow:none !important;">
      </div>
      <h2 style="margin:0;font-size:20px;font-weight:800;color:#fff;line-height:1;letter-spacing:-0.3px;">Cen<span style="color:#2ee59d;">Learn</span></h2>
    </div>
    <p style="margin:8px 0 0;font-size:10px;color:rgba(255,255,255,0.45);letter-spacing:0.5px;text-transform:uppercase;">Learning Management System</p>
  </div>
  <nav class="sb-nav">
    <div class="sb-section"><?php echo $isStudent ? 'Student Menu' : 'Teacher Menu'; ?></div>
    <ul>
      <?php if($isStudent): ?>
      <li><a href="<?php echo cenlearn_base_url(); ?>/dashboard"><i class="fa fa-th-large"></i> Dashboard</a></li>
      <li><a href="<?php echo cenlearn_base_url(); ?>/classes"><i class="fa fa-book"></i> My Classes</a></li>
      <li class="active"><a href="<?php echo cenlearn_base_url(); ?>/meeting_room"><i class="fa fa-video-camera"></i> Meeting Room</a></li>
      <li><a href="<?php echo cenlearn_base_url(); ?>/quizzes"><i class="fa fa-question-circle"></i> My Quizzes</a></li>
      <li><a href="<?php echo cenlearn_base_url(); ?>/study_plan_history"><i class="fa fa-history"></i> Study Plan History</a></li>
      <li><a href="<?php echo cenlearn_base_url(); ?>/grades"><i class="fa fa-bar-chart"></i> Grades</a></li>
      <?php else: ?>
      <li><a href="<?php echo cenlearn_base_url(); ?>/dashboard"><i class="fa fa-th-large"></i> Dashboard</a></li>
      <li><a href="<?php echo cenlearn_base_url(); ?>/classes"><i class="fa fa-book"></i> Classes</a></li>
      <li><a href="<?php echo cenlearn_base_url(); ?>/quizzes"><i class="fa fa-question-circle"></i> Quizzes</a></li>
      <li><a href="<?php echo cenlearn_base_url(); ?>/question_bank"><i class="fa fa-cubes"></i> Question Bank</a></li>
      <li><a href="<?php echo cenlearn_base_url(); ?>/assignments"><i class="fa fa-database"></i> Assignments</a></li>
      <li><a href="<?php echo cenlearn_base_url(); ?>/attendance"><i class="fa fa-calendar-check-o"></i> Attendance</a></li>
      <li><a href="<?php echo cenlearn_base_url(); ?>/class_record"><i class="fa fa-table"></i> Class Record</a></li>
      <li><a href="<?php echo cenlearn_base_url(); ?>/subject_repository"><i class="fa fa-archive"></i> Subject Repository</a></li>
      <li class="active"><a href="<?php echo cenlearn_base_url(); ?>/meeting_room"><i class="fa fa-video-camera"></i> Meeting Room</a></li>
      <?php endif; ?>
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
        <span><?php echo $isStudent ? 'Student' : ((strtoupper($user['user_group'] ?? '') === 'ADMIN') ? 'Department Head' : 'Teacher'); ?></span>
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
        <h3><i class="fa fa-video-camera text-success"></i> <?php echo $isStudent ? 'Student Meeting Room' : 'Faculty Meeting Room'; ?></h3>
        <p><?php echo $isStudent ? 'Virtual collaboration and study room session — No AI, pure meeting space' : 'Private virtual conference space — Teachers &amp; Faculty Staff only'; ?></p>
      </div>
    </div>
    <div style="display:flex;align-items:center;gap:10px;">
      <span class="badge" style="background:#dcfce7;color:#166534;font-size:11px;font-weight:700;padding:5px 10px;border-radius:99px;">
        <i class="fa fa-video-camera"></i> <?php echo $isStudent ? 'Meeting Room • Direct Session' : 'Faculty Only • No Students'; ?>
      </span>
      <button type="button" class="btn-green-sm" onclick="startInstantMeeting()">
        <i class="fa fa-bolt"></i> Instant Meeting
      </button>
    </div>
  </header>

  <div class="td-content">

    <?php if($isStudent): ?>
    <div class="fm-privacy-notice" style="background:#f0fdf4;border-color:#bbf7d0;color:#166534;">
      <i class="fa fa-users" style="color:#16a34a;"></i>
      <div>
        <strong>Virtual Meeting Room Session:</strong> Create an instant room or enter a 6-digit meeting code to collaborate with your classmates and teachers. This session is pure video, audio, screen share, and PowerPoint with <strong>zero AI detection</strong>.
      </div>
    </div>
    <?php else: ?>
    <!-- Security Isolation Notice -->
    <div class="fm-privacy-notice">
      <i class="fa fa-shield"></i>
      <div>
        <strong>Private Faculty Collaboration Area:</strong> This meeting room is exclusive to teachers, instructors, and department heads. Students cannot see this page, receive invitations, or join any meeting hosted here.
      </div>
    </div>
    <?php endif; ?>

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

    <?php if(isset($_GET['err']) && $_GET['err'] === 'early'): ?>
    <div class="alert alert-warning" style="border-radius:10px;background:#fef3c7;color:#92400e;border:1.5px solid #fde68a;padding:12px 18px;margin-bottom:18px;display:flex;align-items:center;gap:12px;">
      <i class="fa fa-clock-o" style="font-size:22px;color:#d97706;"></i>
      <div>
        <strong>Schedule Restricted:</strong> This session is scheduled for <strong><?php echo htmlspecialchars($_GET['sched'] ?? 'a future time'); ?></strong><?php if(!empty($_GET['title'])): ?> (<em><?php echo htmlspecialchars($_GET['title']); ?></em>)<?php endif; ?>. You cannot start or join this meeting before the scheduled time.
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
      <div class="fm-hero-badge"><i class="fa fa-users"></i> <?php echo $isStudent ? 'Student Collaboration &amp; Study' : 'Faculty &amp; Staff Only'; ?></div>
      <h2><?php echo $isStudent ? 'Student Meeting Room &amp; Study Lounge' : 'Faculty Video Conference &amp; Lounge'; ?></h2>
      <p><?php echo $isStudent ? 'Start an instant video meeting with classmates, practice presentations, hold study groups, or join scheduled sessions with zero AI surveillance.' : 'Host instant video meetings with fellow educators, hold department planning sessions, or collaborate on curriculum without student interruptions.'; ?></p>
      
      <div class="fm-hero-actions">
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
        <p>Click "Instant Meeting" in the top bar or "Schedule Faculty Meeting" above to start a collaboration session with your colleagues.</p>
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
            <span class="fm-card-code" title="Host Meeting Code"><i class="fa fa-key"></i> <?php echo htmlspecialchars($lm['meeting_code']); ?></span>
            <?php else: ?>
            <span class="fm-card-code" style="color:#64748b;background:#f8fafc;border:1px dashed #cbd5e1;" title="Passcode required to join"><i class="fa fa-lock text-warning"></i> Code Protected</span>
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
            <?php if($isMyMeeting): ?>
            <a href="<?php echo cenlearn_base_url(); ?>/meeting_room?code=<?php echo urlencode($lm['meeting_code']); ?>" class="btn-join-room">
              <i class="fa fa-video-camera"></i> Join Meeting
            </a>
            <button type="button" class="btn btn-default btn-sm" onclick="copyMeetingCode('<?php echo htmlspecialchars($lm['meeting_code']); ?>')" title="Copy Code" style="padding:7px 11px;">
              <i class="fa fa-clone"></i>
            </button>
            <button type="button" class="btn btn-default btn-sm" onclick="copyMeetingLink('<?php echo htmlspecialchars($lm['meeting_code']); ?>')" title="Copy Link" style="padding:7px 11px;">
              <i class="fa fa-link"></i>
            </button>
            <?php if($isDeptHead || !empty($myAttendedCodes[$lm['meeting_code']])): ?>
            <button type="button" class="btn btn-default btn-sm" onclick="viewMeetingAttendance('<?php echo htmlspecialchars($lm['meeting_code']); ?>', '<?php echo htmlspecialchars(addslashes($lm['title'])); ?>')" title="Attendance Records" style="padding:7px 11px;color:#059669;">
              <i class="fa fa-list-alt"></i>
            </button>
            <?php endif; ?>
            <button class="btn-end-room" onclick="endThisMeeting('<?php echo htmlspecialchars($lm['meeting_code']); ?>')" title="End meeting for all participants">
              <i class="fa fa-stop-circle"></i> End
            </button>
            <?php else: ?>
            <button type="button" class="btn-join-room" onclick="openJoinCodeModal('<?php echo htmlspecialchars(addslashes($lm['title'])); ?>', '<?php echo htmlspecialchars(addslashes($lm['host_name'])); ?>', '<?php echo htmlspecialchars($lm['meeting_code']); ?>')">
              <i class="fa fa-key"></i> Enter Code to Join
            </button>
            <?php if(!empty($myAttendedCodes[$lm['meeting_code']])): ?>
            <button type="button" class="btn btn-default btn-sm" onclick="viewMeetingAttendance('<?php echo htmlspecialchars($lm['meeting_code']); ?>', '<?php echo htmlspecialchars(addslashes($lm['title'])); ?>')" title="Attendance Records" style="padding:7px 11px;color:#059669;">
              <i class="fa fa-list-alt"></i>
            </button>
            <?php endif; ?>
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
            <span class="fm-card-code" title="Host Meeting Code"><i class="fa fa-key"></i> <?php echo htmlspecialchars($sm['meeting_code']); ?></span>
            <?php else: ?>
            <span class="fm-card-code" style="color:#64748b;background:#f8fafc;border:1px dashed #cbd5e1;" title="Passcode required to join"><i class="fa fa-lock text-warning"></i> Code Protected</span>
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
            <?php 
              $isFuture = (!empty($sm['scheduled_at']) && strtotime($sm['scheduled_at']) > time());
            ?>
            <?php if($isMyMeeting): ?>
              <?php if($isFuture): ?>
              <button type="button" class="btn btn-default btn-sm" disabled style="background:#f1f5f9;color:#64748b;border:1px solid #cbd5e1;cursor:not-allowed;font-weight:700;padding:8px 14px;" title="Cannot start before scheduled time">
                <i class="fa fa-lock text-muted"></i> Starts <?php echo date('g:i A', strtotime($sm['scheduled_at'])); ?>
              </button>
              <?php else: ?>
              <a href="<?php echo cenlearn_base_url(); ?>/meeting_room?code=<?php echo urlencode($sm['meeting_code']); ?>" class="btn-join-room">
                <i class="fa fa-play"></i> Start Session
              </a>
              <?php endif; ?>
              <button type="button" class="btn btn-default btn-sm" onclick="copyMeetingCode('<?php echo htmlspecialchars($sm['meeting_code']); ?>')" title="Copy Code" style="padding:7px 11px;">
                <i class="fa fa-clone"></i>
              </button>
              <button type="button" class="btn btn-default btn-sm" onclick="copyMeetingLink('<?php echo htmlspecialchars($sm['meeting_code']); ?>')" title="Copy Link" style="padding:7px 11px;">
                <i class="fa fa-link"></i>
              </button>
              <?php if($isDeptHead || !empty($myAttendedCodes[$sm['meeting_code']])): ?>
              <button type="button" class="btn btn-default btn-sm" onclick="viewMeetingAttendance('<?php echo htmlspecialchars($sm['meeting_code']); ?>', '<?php echo htmlspecialchars(addslashes($sm['title'])); ?>')" title="Attendance Records" style="padding:7px 11px;color:#059669;">
                <i class="fa fa-list-alt"></i>
              </button>
              <?php endif; ?>
              <button class="btn btn-default btn-sm text-danger" onclick="deleteThisMeeting('<?php echo htmlspecialchars($sm['meeting_code']); ?>')" title="Cancel / Delete" style="padding:7px 11px;">
                <i class="fa fa-trash"></i>
              </button>
            <?php else: ?>
              <?php if($isFuture): ?>
              <button type="button" class="btn btn-default btn-sm" disabled style="background:#f1f5f9;color:#64748b;border:1px solid #cbd5e1;cursor:not-allowed;font-weight:700;padding:8px 14px;" title="Cannot join before scheduled time">
                <i class="fa fa-lock text-muted"></i> Starts <?php echo date('g:i A', strtotime($sm['scheduled_at'])); ?>
              </button>
              <?php else: ?>
              <button type="button" class="btn-join-room" style="background:linear-gradient(135deg,#0284c7,#0369a1);" onclick="openJoinCodeModal('<?php echo htmlspecialchars(addslashes($sm['title'])); ?>', '<?php echo htmlspecialchars(addslashes($sm['host_name'])); ?>', '<?php echo htmlspecialchars($sm['meeting_code']); ?>')">
                <i class="fa fa-key"></i> Enter Code to Join
              </button>
              <?php endif; ?>
              <?php if(!empty($myAttendedCodes[$sm['meeting_code']])): ?>
              <button type="button" class="btn btn-default btn-sm" onclick="viewMeetingAttendance('<?php echo htmlspecialchars($sm['meeting_code']); ?>', '<?php echo htmlspecialchars(addslashes($sm['title'])); ?>')" title="Attendance Records" style="padding:7px 11px;color:#059669;">
                <i class="fa fa-list-alt"></i>
              </button>
              <?php endif; ?>
            <?php endif; ?>
          </div>
        </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>

    <?php if($isDeptHead || !empty($meetingAttendanceSummary)): ?>
    <!-- ══════════════════════════════════════════════════════════════════════
         MEETING ATTENDANCE RECORDS SECTION
    ══════════════════════════════════════════════════════════════════════ -->
    <div class="fm-section-title" style="margin-top:28px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;">
      <span style="display:inline-flex;align-items:center;gap:8px;">
        <i class="fa fa-list-alt text-success"></i> 
        Meeting Attendance Records (<?php echo count($meetingAttendanceSummary); ?>)
      </span>
      <div style="display:flex;align-items:center;gap:8px;">
        <button type="button" class="btn btn-sm" onclick="exportAllMeetingAttendanceCSV()" style="font-size:12px;font-weight:700;display:inline-flex;align-items:center;gap:6px;border-radius:8px;background:#f0fdf4;color:#15803d;border:1px solid #bbf7d0;padding:6px 14px;cursor:pointer;transition:all .15s;box-shadow:0 1px 3px rgba(0,0,0,.04);">
          <i class="fa fa-download"></i> Export CSV
        </button>
      </div>
    </div>

    <?php if(empty($meetingAttendanceSummary)): ?>
      <div class="fm-empty">
        <i class="fa fa-users"></i>
        <h4>No Meeting Attendance Records Yet</h4>
        <p>Attendance is automatically recorded whenever educators or participants join an active video conference.</p>
      </div>
    <?php else: ?>
      <div class="table-responsive" style="background:#fff;border-radius:12px;border:1px solid #e2e8f0;box-shadow:0 1px 3px rgba(0,0,0,.03);overflow:hidden;">
        <table class="table table-hover" style="margin:0;font-size:12.5px;" id="meetingAttSummaryTable">
          <thead>
            <tr style="background:#f8fafc;color:#475569;border-bottom:1.5px solid #e2e8f0;">
              <th style="padding:12px 16px;">Meeting / Session</th>
              <th style="padding:12px 16px;">Host</th>
              <th style="padding:12px 16px;">Date &amp; Time</th>
              <th style="padding:12px 16px;">Status</th>
              <th style="padding:12px 16px;">Attendees Joined</th>
              <th style="padding:12px 16px;text-align:right;">Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach($meetingAttendanceSummary as $ma): 
              $isAct = ($ma['status'] === 'active');
              $isSch = ($ma['status'] === 'scheduled');
              $statusPill = $isAct 
                ? '<span class="fm-live-pill"><span class="fm-live-dot"></span> LIVE NOW</span>' 
                : ($isSch 
                    ? '<span class="fm-sched-pill"><i class="fa fa-clock-o"></i> SCHEDULED</span>' 
                    : '<span style="background:#f1f5f9;color:#64748b;padding:2px 8px;border-radius:99px;font-size:10px;font-weight:700;">ENDED</span>');
              $attCnt = intval($ma['attendee_count']);
            ?>
            <tr>
              <td style="padding:12px 16px;vertical-align:middle;">
                <div style="font-weight:700;color:#0f172a;font-size:13px;"><?php echo htmlspecialchars($ma['title']); ?></div>
                <div style="display:inline-flex;align-items:center;gap:6px;margin-top:3px;">
                  <span class="fm-card-code" title="Meeting Code"><i class="fa fa-key"></i> <?php echo htmlspecialchars($ma['meeting_code']); ?></span>
                </div>
              </td>
              <td style="padding:12px 16px;vertical-align:middle;">
                <div style="font-weight:600;color:#334155;"><i class="fa fa-user-circle text-muted"></i> <?php echo htmlspecialchars($ma['host_name'] ?: 'Host'); ?></div>
                <small style="color:#64748b;"><?php echo htmlspecialchars($ma['department'] ?: 'Faculty'); ?></small>
              </td>
              <td style="padding:12px 16px;vertical-align:middle;color:#475569;white-space:nowrap;">
                <i class="fa fa-calendar-o text-muted"></i> <?php echo date('M j, Y • g:i A', strtotime($ma['created_at'])); ?>
              </td>
              <td style="padding:12px 16px;vertical-align:middle;">
                <?php echo $statusPill; ?>
              </td>
              <td style="padding:12px 16px;vertical-align:middle;">
                <span style="background:<?php echo $attCnt > 0 ? '#e0f2fe' : '#f1f5f9'; ?>;color:<?php echo $attCnt > 0 ? '#0284c7' : '#64748b'; ?>;border:1px solid <?php echo $attCnt > 0 ? '#bae6fd' : '#e2e8f0'; ?>;padding:3px 10px;border-radius:99px;font-weight:700;font-size:11.5px;display:inline-flex;align-items:center;gap:5px;">
                  <i class="fa fa-users"></i> <?php echo $attCnt; ?> <?php echo $attCnt === 1 ? 'Attendee' : 'Attendees'; ?>
                </span>
                <?php if(!empty($ma['attendee_names'])): ?>
                <div style="font-size:11px;color:#64748b;margin-top:3px;max-width:240px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;" title="<?php echo htmlspecialchars($ma['attendee_names']); ?>">
                  <?php echo htmlspecialchars($ma['attendee_names']); ?>
                </div>
                <?php endif; ?>
              </td>
              <td style="padding:12px 16px;vertical-align:middle;text-align:right;white-space:nowrap;">
                <button type="button" class="btn btn-default btn-sm" onclick="viewMeetingAttendance('<?php echo htmlspecialchars($ma['meeting_code']); ?>', '<?php echo htmlspecialchars(addslashes($ma['title'])); ?>')" style="border-radius:6px;font-size:11.5px;font-weight:600;padding:5px 11px;color:#0369a1;background:#f0f9ff;border-color:#bae6fd;margin-right:4px;">
                  <i class="fa fa-users"></i> View Attendees
                </button>
                <button type="button" class="btn btn-default btn-sm" onclick="exportSingleMeetingCSV('<?php echo htmlspecialchars($ma['meeting_code']); ?>', '<?php echo htmlspecialchars(addslashes($ma['title'])); ?>')" title="Export attendance for this meeting" style="border-radius:6px;font-size:11.5px;font-weight:600;padding:5px 11px;color:#15803d;background:#f0fdf4;border-color:#bbf7d0;">
                  <i class="fa fa-download"></i> CSV
                </button>
              </td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
    <?php endif; ?>

  </div>
</div>

<!-- MODAL: SCHEDULE FACULTY MEETING (WITH TEACHER SELECTION) -->
<!-- MODAL: MEETING ATTENDANCE DETAIL -->
<div class="modal fade" id="meetingAttendanceModal" tabindex="-1" role="dialog" aria-hidden="true" style="z-index:99999;">
  <div class="modal-dialog" role="document" style="max-width:720px;margin-top:35px;">
    <div class="modal-content" style="border-radius:14px;overflow:hidden;border:none;box-shadow:0 18px 45px rgba(0,0,0,.25);">
      <div class="modal-header" style="background:linear-gradient(135deg,#064e3b,#047857);padding:14px 20px;border-bottom:none;display:flex;align-items:center;justify-content:space-between;">
        <h4 class="modal-title" style="color:#fff;margin:0;font-size:15px;font-weight:700;display:flex;align-items:center;gap:8px;">
          <i class="fa fa-list-alt"></i> <span id="mAttModalTitle">Meeting Attendance</span>
        </h4>
        <button type="button" class="close" data-dismiss="modal" aria-label="Close" style="color:#fff;opacity:.9;background:rgba(255,255,255,.2);width:28px;height:28px;border-radius:6px;display:inline-flex;align-items:center;justify-content:center;text-shadow:none;border:none;font-size:18px;margin:0;outline:none;cursor:pointer;">&times;</button>
      </div>
      <div class="modal-body" id="mAttModalBody" style="padding:20px;max-height:480px;overflow-y:auto;background:#fff;">
        <div style="text-align:center;padding:32px;color:#64748b;">
          <i class="fa fa-spinner fa-spin fa-2x"></i>
          <p style="margin-top:10px;font-size:13px;">Loading meeting attendance...</p>
        </div>
      </div>
      <div class="modal-footer" style="padding:12px 20px;background:#f8fafc;border-top:1px solid #e2e8f0;display:flex;align-items:center;justify-content:flex-end;">
        <button type="button" class="btn btn-default" data-dismiss="modal" style="border-radius:8px;font-size:13px;font-weight:600;padding:7px 18px;">Close</button>
      </div>
    </div>
  </div>
</div>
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

          <div class="cl-grid-2" style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:14px;">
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
            <button type="button" class="btn" id="btnStartFacultyNow" onclick="submitFacultySchedule(true)" style="background:#059669;color:#fff;border-radius:8px;font-size:12.5px;font-weight:700;padding:8px 16px;border:none;cursor:pointer;display:none;align-items:center;gap:6px;">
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

var _expectedMeetingCode = '';

function openJoinCodeModal(title, hostName, expectedCode){
  _expectedMeetingCode = expectedCode ? String(expectedCode).trim() : '';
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
  if(_expectedMeetingCode && entered !== _expectedMeetingCode){
    $('#joinModalAlert').text('Incorrect meeting code for this session. Please enter the valid 6-digit code provided by the meeting host.').show();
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

  if(startImmediately){
    var schedMs = new Date(dayVal + 'T' + timeVal).getTime();
    if(schedMs > (Date.now() + 60000)){
      $('#schedMeetingAlert').removeClass('alert-success').addClass('alert-danger').css({
        'background': '#fee2e2', 'color': '#dc2626', 'border': '1px solid #fecaca', 'display': 'block'
      }).text('This meeting is scheduled for a future time. Sessions cannot be started before the scheduled time. Please click "Save Schedule" instead.').show();
      return;
    }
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

// ── Meeting Attendance & Export CSV Functions ──
var _currentModalMeetingCode = '';
var _currentModalMeetingTitle = '';
var _currentModalAttendanceList = [];

function viewMeetingAttendance(code, title){
  _currentModalMeetingCode = code || '';
  _currentModalMeetingTitle = title || '';
  _currentModalAttendanceList = [];

  $('#mAttModalTitle').text(title ? ('Meeting Attendance: ' + title + ' (' + code + ')') : ('Meeting Attendance (' + code + ')'));
  $('#btnExportModalMeetingAtt').prop('disabled', true).css('opacity', '0.5');
  $('#mAttModalBody').html('<div style="text-align:center;padding:32px;color:#64748b;"><i class="fa fa-spinner fa-spin fa-2x"></i><p style="margin-top:10px;font-size:13px;">Loading meeting attendance...</p></div>');
  $('#meetingAttendanceModal').modal('show');

  $.get(BASE_URL + '/meeting_room?api=get_meeting_attendance&meeting_code=' + encodeURIComponent(code), function(res){
    if(!res || !res.success){
      $('#mAttModalBody').html('<div style="text-align:center;padding:24px;color:#ef4444;"><i class="fa fa-exclamation-triangle fa-2x"></i><p style="margin-top:8px;">' + ((res && res.msg) || 'Failed to load meeting attendance.') + '</p></div>');
      return;
    }
    var list = res.attendance || [];
    _currentModalAttendanceList = list;
    if(!list.length){
      $('#mAttModalBody').html('<div style="text-align:center;padding:32px;color:#94a3b8;"><i class="fa fa-users fa-2x" style="opacity:.4;"></i><p style="margin-top:8px;font-size:13px;">No attendance recorded yet for this meeting.<br>Attendees will appear here as soon as they join.</p></div>');
      return;
    }

    $('#btnExportModalMeetingAtt').prop('disabled', false).css('opacity', '1');
    var html = '<div class="table-responsive"><table class="table table-bordered table-striped" style="margin:0;font-size:12px;">';
    html += '<thead><tr style="background:#f1f5f9;color:#475569;"><th>#</th><th>Attendee</th><th>User Code</th><th>Department</th><th>Role</th><th>Joined At</th><th>Left At</th><th>Duration</th></tr></thead><tbody>';

    list.forEach(function(a, idx){
      var joined = a.joined_at ? new Date(a.joined_at.replace(/-/g, '/')).toLocaleTimeString([], {hour:'2-digit', minute:'2-digit'}) : '--';
      var left = a.left_at ? new Date(a.left_at.replace(/-/g, '/')).toLocaleTimeString([], {hour:'2-digit', minute:'2-digit'}) : '<span class="text-success font-weight-bold">In Meeting</span>';
      var dur = a.duration_minutes ? (a.duration_minutes + ' min') : '--';
      var roleBadge = (a.role === 'HOST') 
        ? '<span style="background:#dcfce7;color:#15803d;padding:2px 7px;border-radius:4px;font-weight:700;font-size:10.5px;">HOST</span>'
        : '<span style="background:#f1f5f9;color:#475569;padding:2px 7px;border-radius:4px;font-weight:600;font-size:10.5px;">' + (a.role || 'PARTICIPANT') + '</span>';

      html += '<tr>';
      html += '<td>' + (idx + 1) + '</td>';
      html += '<td><strong>' + (a.name || a.user_code) + '</strong></td>';
      html += '<td><code style="color:#0369a1;background:#e0f2fe;padding:2px 6px;border-radius:4px;">' + a.user_code + '</code></td>';
      html += '<td>' + (a.department || 'Faculty') + '</td>';
      html += '<td>' + roleBadge + '</td>';
      html += '<td>' + joined + '</td>';
      html += '<td>' + left + '</td>';
      html += '<td>' + dur + '</td>';
      html += '</tr>';
    });

    html += '</tbody></table></div>';
    $('#mAttModalBody').html(html);
  }, 'json').fail(function(){
    $('#mAttModalBody').html('<div style="text-align:center;padding:24px;color:#ef4444;"><i class="fa fa-exclamation-triangle fa-2x"></i><p style="margin-top:8px;">Network error loading meeting attendance.</p></div>');
  });
}

function exportCurrentMeetingModalCSV(){
  if(!_currentModalAttendanceList || !_currentModalAttendanceList.length){
    alert('No attendance records available to export.');
    return;
  }
  var code = _currentModalMeetingCode || 'Meeting';
  var title = _currentModalMeetingTitle || 'Meeting';
  downloadMeetingAttendanceCSV('Attendance_Meeting_' + code + '.csv', _currentModalAttendanceList, title, code);
}

function exportSingleMeetingCSV(code, title){
  $.get(BASE_URL + '/meeting_room?api=get_meeting_attendance&meeting_code=' + encodeURIComponent(code), function(res){
    if(!res || !res.success || !res.attendance || !res.attendance.length){
      alert('No attendance records found to export for meeting ' + code + '.');
      return;
    }
    downloadMeetingAttendanceCSV('Attendance_Meeting_' + code + '.csv', res.attendance, title, code);
  }, 'json').fail(function(){
    alert('Network error downloading meeting attendance.');
  });
}

function exportAllMeetingAttendanceCSV(){
  $.get(BASE_URL + '/meeting_room?api=get_meeting_attendance', function(res){
    if(!res || !res.success || !res.attendance || !res.attendance.length){
      alert('No meeting attendance records found to export.');
      return;
    }
    var rows = [];
    rows.push(['#', 'Meeting Code', 'Meeting Title', 'Host', 'Attendee Name', 'User Code', 'Department', 'Role', 'Joined At', 'Left At', 'Duration (Min)']);

    res.attendance.forEach(function(a, idx){
      var joined = a.joined_at ? new Date(a.joined_at.replace(/-/g, '/')).toLocaleString() : '--';
      var left = a.left_at ? new Date(a.left_at.replace(/-/g, '/')).toLocaleString() : 'In Meeting';
      rows.push([
        idx + 1,
        a.meeting_code || '',
        a.meeting_title || '',
        a.host_name || '',
        a.name || '',
        a.user_code || '',
        a.department || 'Faculty',
        a.role || 'PARTICIPANT',
        joined,
        left,
        a.duration_minutes || 0
      ]);
    });

    var csvContent = rows.map(function(row){
      return row.map(function(val){
        var s = String(val == null ? '' : val);
        if(/[",\n\r]/.test(s)){
          return '"' + s.replace(/"/g, '""') + '"';
        }
        return s;
      }).join(',');
    }).join('\r\n');

    var filename = 'Faculty_Meeting_Attendance_All_' + (new Date().toISOString().slice(0,10)) + '.csv';
    var blob = new Blob(['\uFEFF' + csvContent], {type: 'text/csv;charset=utf-8;'});
    var link = document.createElement('a');
    link.href = URL.createObjectURL(blob);
    link.download = filename;
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
    setTimeout(function(){ URL.revokeObjectURL(link.href); }, 1000);
  }, 'json').fail(function(){
    alert('Network error downloading meeting attendance.');
  });
}

function downloadMeetingAttendanceCSV(filename, list, title, code){
  var rows = [];
  rows.push(['#', 'Meeting Code', 'Meeting Title', 'Attendee Name', 'User Code', 'Department', 'Role', 'Joined At', 'Left At', 'Duration (Min)']);

  list.forEach(function(a, idx){
    var joined = a.joined_at ? new Date(a.joined_at.replace(/-/g, '/')).toLocaleString() : '--';
    var left = a.left_at ? new Date(a.left_at.replace(/-/g, '/')).toLocaleString() : 'In Meeting';
    rows.push([
      idx + 1,
      a.meeting_code || code || '',
      a.meeting_title || title || '',
      a.name || '',
      a.user_code || '',
      a.department || 'Faculty',
      a.role || 'PARTICIPANT',
      joined,
      left,
      a.duration_minutes || 0
    ]);
  });

  var csvContent = rows.map(function(row){
    return row.map(function(val){
      var s = String(val == null ? '' : val);
      if(/[",\n\r]/.test(s)){
        return '"' + s.replace(/"/g, '""') + '"';
      }
      return s;
    }).join(',');
  }).join('\r\n');

  var blob = new Blob(['\uFEFF' + csvContent], {type: 'text/csv;charset=utf-8;'});
  var link = document.createElement('a');
  link.href = URL.createObjectURL(blob);
  link.download = filename;
  document.body.appendChild(link);
  link.click();
  document.body.removeChild(link);
  setTimeout(function(){ URL.revokeObjectURL(link.href); }, 1000);
}
</script>
</body>
<?php endif; ?>

</html>
