<?php
/**
 * CenLearn - Live Attendance & Class Record Synchronization Bridge
 *
 * Unifies Online Class Attendance with Teacher Attendance Dashboard
 * and Class Record.
 *
 * Rules:
 *   >= 70% participation -> Present (2.00 pts)
 *   >= 30% participation (including 50%) -> Late (1.00 pt)
 *   < 30% participation -> Absent (0.00 pts)
 *   Unjoined enrolled students -> Absent (0.00 pts)
 */

if (!function_exists('calculateSessionParticipation')) {
    function calculateSessionParticipation($conn, $session_id, $student_code = null) {
        $sq = $conn->query("SELECT id, class_id, status, started_at, scheduled_at, ended_at, term, title, teacher_code, present_threshold, late_threshold FROM live_sessions WHERE id=$session_id LIMIT 1");
        if (!$sq || $sq->num_rows === 0) return [];
        $sess = $sq->fetch_assoc();

        $presentThresh = (isset($sess['present_threshold']) && intval($sess['present_threshold']) > 0) ? floatval($sess['present_threshold']) : 70.0;
        $lateThresh    = (isset($sess['late_threshold']) && intval($sess['late_threshold']) >= 0) ? floatval($sess['late_threshold']) : 30.0;

        $class_id    = intval($sess['class_id']);
        $sessStart   = $sess['started_at'] ?: $sess['scheduled_at'] ?: null;
        $startedTs   = ($sessStart && strtotime($sessStart) !== false) ? strtotime($sessStart) : time();
        $teacherCode = $conn->real_escape_string($sess['teacher_code'] ?? '');
        if (!$teacherCode) {
            $tq = $conn->query("SELECT teacher_code FROM classes WHERE id=$class_id LIMIT 1");
            if ($tq && $tq->num_rows > 0) $teacherCode = $tq->fetch_assoc()['teacher_code'];
        }

        if (!empty($sess['ended_at'])) {
            $endedTs = strtotime($sess['ended_at']);
        } elseif ($sess['status'] === 'ended') {
            $endedTs = time();
        } else {
            $endedTs = time();
        }

        $sessionSecs = max(1, $endedTs - $startedTs);
        $sessDate    = date('Y-m-d', $startedTs ?: time());
        $sessTitle   = $conn->real_escape_string($sess['title'] ?: ('Online Class: ' . date('M d, g:i A', $startedTs ?: time())));
        $termToUse   = (!empty($sess['term']) && in_array($sess['term'], ['midterm','final'])) ? $sess['term'] : 'midterm';

        // 1. Ensure linked row exists in class_attendance_sessions
        $casId = 0;
        $casQ = $conn->query("SELECT id FROM class_attendance_sessions WHERE live_session_id=$session_id LIMIT 1");
        if ($casQ && $casQ->num_rows > 0) {
            $casId = intval($casQ->fetch_assoc()['id']);
            $conn->query("UPDATE class_attendance_sessions SET title='$sessTitle', attendance_date='$sessDate', term='$termToUse', session_type='online' WHERE id=$casId");
        } else {
            $conn->query("INSERT INTO class_attendance_sessions (class_id, teacher_code, title, attendance_date, term, remarks, session_type, live_session_id)
                          VALUES ($class_id, '$teacherCode', '$sessTitle', '$sessDate', '$termToUse', 'Online Class Session', 'online', $session_id)");
            $casId = $conn->insert_id;
        }

        // 2. Ensure class_record_columns row exists and links both IDs
        $colId = 0;
        $colQ = $conn->query("SELECT id FROM class_record_columns WHERE class_id=$class_id AND (session_id=$session_id OR (attendance_session_id=$casId AND attendance_session_id > 0)) AND (is_f2f=0 OR is_f2f IS NULL) LIMIT 1");
        if ($colQ && $colQ->num_rows > 0) {
            $colId = intval($colQ->fetch_assoc()['id']);
            $conn->query("UPDATE class_record_columns SET session_id=$session_id, attendance_session_id=$casId, is_f2f=0, max_score=2.00, term='$termToUse' WHERE id=$colId");
        } else {
            $dateStr = date('M d', $startedTs ?: time());
            $attTitle = $conn->real_escape_string($dateStr);
            $conn->query("INSERT INTO class_record_columns (class_id, component, title, max_score, sort_order, session_id, attendance_session_id, is_f2f, term)
                          VALUES ($class_id, 'attendance', '$attTitle', 2.00, 0, $session_id, $casId, 0, '$termToUse')");
            $colId = $conn->insert_id;
        }

        $whereStu = $student_code ? "AND a.student_code='" . $conn->real_escape_string($student_code) . "'" : "";
        $res = $conn->query("SELECT a.id AS att_id, a.student_code, a.joined_at, a.left_at,
                                    u.first_name, u.last_name, u.year_level, u.section
                             FROM live_attendance a
                             LEFT JOIN users u ON a.student_code=u.user_code
                             WHERE a.session_id=$session_id $whereStu
                             ORDER BY a.joined_at ASC");

        $results = [];
        $attendedCodes = [];
        if ($res) {
            while ($r = $res->fetch_assoc()) {
                $st_code  = $r['student_code'];
                $st_code_esc = $conn->real_escape_string($st_code);
                $attendedCodes[$st_code] = true;

                $joinedTs = strtotime($r['joined_at']);
                $leftTs   = !empty($r['left_at']) ? strtotime($r['left_at']) : $endedTs;

                $effStart = max($startedTs, $joinedTs);
                $effEnd   = min($endedTs, $leftTs);
                $durSecs  = max(0, $effEnd - $effStart);
                $durMins  = round($durSecs / 60);

                $pct = ($sessionSecs > 0) ? min(100.0, round(($durSecs / $sessionSecs) * 100, 1)) : 100.0;

                if ($pct >= $presentThresh) {
                    $status = 'present';
                    $score  = 2.00;
                    $status_label = 'Present (2 pts)';
                } elseif ($pct >= $lateThresh) {
                    $status = 'late';
                    $score  = 1.00;
                    $status_label = 'Late (1 pt)';
                } else {
                    $status = 'absent';
                    $score  = 0.00;
                    $status_label = 'Absent (0 pts)';
                }

                // Update live_attendance
                $conn->query("UPDATE live_attendance SET
                                duration_minutes=$durMins,
                                duration_seconds=$durSecs,
                                participation_percent=$pct,
                                status='$status',
                                score=$score
                              WHERE id={$r['att_id']}");

                // Sync to class_record_scores
                if ($colId > 0) {
                    $conn->query("INSERT INTO class_record_scores (column_id, class_id, student_code, score)
                                  VALUES ($colId, $class_id, '$st_code_esc', $score)
                                  ON DUPLICATE KEY UPDATE score = $score");
                }

                // Sync to class_attendance_records
                if ($casId > 0) {
                    $rem = $conn->real_escape_string("Online: {$pct}% ({$durMins} mins)");
                    $conn->query("INSERT INTO class_attendance_records (session_id, class_id, student_code, status, remarks)
                                  VALUES ($casId, $class_id, '$st_code_esc', '$status', '$rem')
                                  ON DUPLICATE KEY UPDATE status='$status', remarks='$rem'");
                }

                $r['duration_minutes']      = $durMins;
                $r['duration_seconds']      = $durSecs;
                $r['participation_percent'] = $pct;
                $r['status']                = $status;
                $r['score']                 = $score;
                $r['status_label']          = $status_label;
                $results[] = $r;
            }
        }

        // Record absence for enrolled students who did not join the online session
        if (!$student_code && $sess['status'] === 'ended') {
            if ($casId > 0) {
                $conn->query("
                    INSERT INTO class_attendance_records (session_id, class_id, student_code, status, remarks)
                    SELECT $casId, $class_id, cm.user_code, 'absent', 'Did not join online session'
                    FROM class_members cm
                    WHERE cm.class_id = $class_id
                      AND cm.user_code NOT IN (
                          SELECT student_code FROM live_attendance WHERE session_id = $session_id
                      )
                    ON DUPLICATE KEY UPDATE status = IF(status IS NULL, 'absent', status)
                ");
            }
            if ($colId > 0) {
                $conn->query("
                    INSERT INTO class_record_scores (column_id, class_id, student_code, score)
                    SELECT $colId, $class_id, cm.user_code, 0.00
                    FROM class_members cm
                    WHERE cm.class_id = $class_id
                      AND cm.user_code NOT IN (
                          SELECT student_code FROM live_attendance WHERE session_id = $session_id
                      )
                    ON DUPLICATE KEY UPDATE score = COALESCE(score, 0.00)
                ");
            }
        }

        return $results;
    }
}
