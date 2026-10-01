<?php
include_once __DIR__ . '/../includes/session.php';
include_once __DIR__ . '/../includes/conn.php';
require_once __DIR__ . '/grading_engine.php';


$class_id = intval($_GET['id'] ?? 0);
$tc       = $conn->real_escape_string($user['user_code']);
$role     = strtoupper($user['user_group']);

if (!in_array($role, ['TEACHER', 'ADMIN', 'SUPERADMIN'])) {
    if ($role === 'STUDENT' && $class_id > 0) {
        header('Location: ' . cenlearn_base_url() . '/class_record?id=' . $class_id);
        exit;
    }
    header('Location: ' . cenlearn_base_url() . '/dashboard');
    exit;
}
if (!$class_id) {
    header('Location: ' . cenlearn_base_url() . '/classes');
    exit;
}

if ($role === 'SUPERADMIN') {
    $cq = $conn->query("SELECT c.*, u.first_name AS tf, u.last_name AS tl FROM classes c LEFT JOIN users u ON UPPER(TRIM(c.teacher_code)) = UPPER(TRIM(u.user_code)) WHERE c.id=$class_id");
} elseif ($role === 'ADMIN') {
    $dept = $conn->real_escape_string($user['department'] ?? '');
    $cq = $conn->query("SELECT c.*, u.first_name AS tf, u.last_name AS tl FROM classes c LEFT JOIN users u ON UPPER(TRIM(c.teacher_code)) = UPPER(TRIM(u.user_code)) WHERE c.id=$class_id AND (UPPER(TRIM(c.teacher_code))=UPPER(TRIM('$tc')) OR u.department='$dept' OR c.program_code='$dept' OR EXISTS (SELECT 1 FROM class_members WHERE class_id=$class_id AND UPPER(TRIM(user_code))=UPPER(TRIM('$tc'))))");
} else {
    $cq = $conn->query("SELECT c.*, u.first_name AS tf, u.last_name AS tl FROM classes c LEFT JOIN users u ON UPPER(TRIM(c.teacher_code)) = UPPER(TRIM(u.user_code)) WHERE c.id=$class_id AND c.teacher_code='$tc'");
}
if (!$cq || $cq->num_rows === 0) { die('Access denied.'); }
$class = $cq->fetch_assoc();
$classTeacher = $conn->real_escape_string($class['teacher_code'] ?? $tc);
$isOwner = (strcasecmp(trim($class['teacher_code'] ?? ''), trim($tc)) === 0);
$isReadOnly = (isset($_GET['readonly']) && $_GET['readonly'] == '1')
           || (isset($_GET['view']) && $_GET['view'] === 'readonly')
           || ($role === 'ADMIN' && !$isOwner);

$initials = $user['initials'] ?? 'TC';
$displayName = $user['display_name'] ?? 'Teacher';

// Self-heal any student names in users table that contain concatenated email or section markers
$corrCheck = $conn->query("
    SELECT u.id, u.first_name, u.last_name 
    FROM class_members cm 
    JOIN users u ON cm.user_code = u.user_code 
    WHERE cm.class_id = $class_id 
      AND u.user_group = 'STUDENT' 
      AND (u.first_name LIKE '%@%' OR u.last_name LIKE '%@%' OR u.first_name REGEXP 'IS-[0-9]' OR u.last_name REGEXP 'IS-[0-9]' OR u.first_name LIKE '%Is-%' OR u.last_name LIKE '%Is-%')
");
if ($corrCheck && $corrCheck->num_rows > 0) {
    if (!function_exists('cleanStudentNameField')) {
        function cleanStudentNameField($str) {
            if (empty($str)) return '';
            $str = preg_replace('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/i', '', $str);
            $str = preg_replace('/\b\S+@\S*\b/i', '', $str);
            $str = preg_replace('/\b(?:BSIS|BSIT|BEED|BSED|BSCRIM|ARTS|BSOA|ACT|BLIS|BTVTED|BSNE|CS|IT)[-\s]?\d?[-\s]?[A-Z0-9]*\b/i', '', $str);
            $str = preg_replace('/\bIS[-\s]?\d*[-A-Z0-9]*\b/i', '', $str);
            $str = preg_replace('/\bIs-?\d*[-A-Z0-9]*\b/i', '', $str);
            $str = preg_replace('/\bSec(?:tion)?[-\s]?[A-Z0-9]+\b/i', '', $str);
            $str = preg_replace('/\bYr(?:ear)?[-\s]?\d+\b/i', '', $str);
            $str = preg_replace('/\bIs-?\b/i', '', $str);
            $str = preg_replace('/\bI\b$/i', '', $str);
            return trim(preg_replace('/\s+/', ' ', $str), " \t\n\r\0\x0B,-");
        }
    }
    while ($cRow = $corrCheck->fetch_assoc()) {
        $cid = (int)$cRow['id'];
        $cleanFn = cleanStudentNameField($cRow['first_name']);
        $cleanLn = cleanStudentNameField($cRow['last_name']);
        if (!empty($cleanFn) || !empty($cleanLn)) {
            $fnEsc = $conn->real_escape_string($cleanFn);
            $lnEsc = $conn->real_escape_string($cleanLn);
            $conn->query("UPDATE users SET first_name='$fnEsc', last_name='$lnEsc' WHERE id=$cid");
        }
    }
}

// Self-heal any scores in class_record_scores that exceed the column max_score
$conn->query("
    UPDATE class_record_scores s
    JOIN class_record_columns col ON s.column_id = col.id
    SET s.score = col.max_score
    WHERE s.score > col.max_score AND col.class_id = $class_id
");

$students = $conn->query("
    SELECT cm.user_code,
           COALESCE(u.first_name, '') AS first_name,
           COALESCE(u.middle_name, '') AS middle_name,
           COALESCE(u.last_name, '') AS last_name,
           u.year_level,
           u.section,
           u.program_code
    FROM class_members cm
    LEFT JOIN users u ON cm.user_code = u.user_code AND (u.user_group = 'STUDENT' OR u.user_group IS NULL OR u.user_group = '')
    WHERE cm.class_id = $class_id AND cm.user_code != '$classTeacher'
    GROUP BY cm.user_code
    ORDER BY (COALESCE(u.last_name, '') = ''), u.last_name, u.first_name, cm.user_code
");
$studentRows = [];
while($s = $students->fetch_assoc()) $studentRows[] = $s;

// ── Automatic Sync: Reconcile Quizzes, Assignments, Live Class Attendance ──
// 1. Sync Quizzes
$qzList = $conn->query("SELECT id, title, term FROM quizzes WHERE class_id=$class_id AND term != 'none'");
if ($qzList) {
    while ($qz = $qzList->fetch_assoc()) {
        $qid = intval($qz['id']);
        $qtitle = $conn->real_escape_string($qz['title']);
        $qterm = $conn->real_escape_string($qz['term']);
        
        // Compute max points
        $qptsQ = $conn->query("SELECT SUM(points) AS total FROM quiz_questions WHERE quiz_id=$qid");
        $qptsRow = $qptsQ ? $qptsQ->fetch_assoc() : null;
        $qmax = floatval($qptsRow['total'] ?? 0);
        if ($qmax <= 0) $qmax = 100;
        
        $isExam = (strpos($qterm, 'exam') !== false || $qterm === 'exam');
        $comp = $isExam ? 'exam' : 'written';
        $actualTerm = (strpos($qterm, 'final') !== false) ? 'final' : 'midterm';
        
        // Ensure column exists
        $colCheck = $conn->query("SELECT id, max_score FROM class_record_columns WHERE class_id=$class_id AND quiz_id=$qid LIMIT 1");
        if (!$colCheck || $colCheck->num_rows === 0) {
            $conn->query("INSERT INTO class_record_columns (class_id, component, title, max_score, sort_order, term, quiz_id)
                          VALUES ($class_id, '$comp', '$qtitle', $qmax, 0, '$actualTerm', $qid)");
            $col_id = $conn->insert_id;
            $effectiveMax = $qmax;
        } else {
            $colData = $colCheck->fetch_assoc();
            $col_id = intval($colData['id']);
            $existingMax = floatval($colData['max_score'] ?? 0);
            $effectiveMax = ($existingMax > 0) ? $existingMax : $qmax;
            $conn->query("UPDATE class_record_columns SET component='$comp', title='$qtitle', term='$actualTerm' WHERE id=$col_id");
        }
        
        // Sync student submissions for this quiz
        $subsQ = $conn->query("SELECT student_code, score, total_points FROM quiz_submissions WHERE quiz_id=$qid");
        if ($subsQ) {
            while ($sub = $subsQ->fetch_assoc()) {
                $sub_uc = $conn->real_escape_string($sub['student_code']);
                $sub_score = floatval($sub['score']);
                $sub_total = floatval($sub['total_points']);
                $scaledScore = ($sub_total > 0 && $effectiveMax > 0) ? round(($sub_score / $sub_total) * $effectiveMax, 2) : $sub_score;
                if ($scaledScore > $effectiveMax) $scaledScore = $effectiveMax;
                $conn->query("INSERT INTO class_record_scores (column_id, class_id, student_code, score)
                              VALUES ($col_id, $class_id, '$sub_uc', $scaledScore)
                              ON DUPLICATE KEY UPDATE score = $scaledScore");
            }
        }
    }
}

// 2. Sync Assignments
$asList = $conn->query("SELECT id, title, points, term FROM assignments WHERE class_id=$class_id AND term != 'none'");
if ($asList) {
    while ($as = $asList->fetch_assoc()) {
        $aid = intval($as['id']);
        $atitle = $conn->real_escape_string($as['title']);
        $aterm = $conn->real_escape_string($as['term']);
        $amax = floatval($as['points']);
        if ($amax <= 0) $amax = 100;
        
        // Ensure column exists
        $colCheck = $conn->query("SELECT id, max_score FROM class_record_columns WHERE class_id=$class_id AND assignment_id=$aid LIMIT 1");
        if (!$colCheck || $colCheck->num_rows === 0) {
            $conn->query("INSERT INTO class_record_columns (class_id, component, title, max_score, sort_order, term, assignment_id)
                          VALUES ($class_id, 'performance', '$atitle', $amax, 0, '$aterm', $aid)");
            $col_id = $conn->insert_id;
            $effectiveMax = $amax;
        } else {
            $colData = $colCheck->fetch_assoc();
            $col_id = intval($colData['id']);
            $existingMax = floatval($colData['max_score'] ?? 0);
            $effectiveMax = ($existingMax > 0) ? $existingMax : $amax;
            $conn->query("UPDATE class_record_columns SET title='$atitle', term='$aterm' WHERE id=$col_id");
        }
        
        // Sync student submissions for this assignment (graded only) - scale proportionally just like Quiz
        $subsQ = $conn->query("SELECT student_code, grade FROM assignment_submissions WHERE assignment_id=$aid AND grade IS NOT NULL");
        if ($subsQ) {
            while ($sub = $subsQ->fetch_assoc()) {
                $sub_uc = $conn->real_escape_string($sub['student_code']);
                $sub_grade = floatval($sub['grade']);
                $scaledScore = ($amax > 0 && $effectiveMax > 0) ? round(($sub_grade / $amax) * $effectiveMax, 2) : $sub_grade;
                if ($scaledScore > $effectiveMax) $scaledScore = $effectiveMax;
                $conn->query("INSERT INTO class_record_scores (column_id, class_id, student_code, score)
                              VALUES ($col_id, $class_id, '$sub_uc', $scaledScore)
                              ON DUPLICATE KEY UPDATE score = $scaledScore");
            }
        }
    }
}

// 3. Sync Live Sessions (Unified Online Class Participation Bridge)
require_once __DIR__ . '/live_attendance_bridge.php';
$lsList = $conn->query("SELECT id FROM live_sessions WHERE class_id=$class_id");
if ($lsList) {
    while ($ls = $lsList->fetch_assoc()) {
        $sid = intval($ls['id']);
        calculateSessionParticipation($conn, $sid);
    }
}

// Clean up any duplicate attendance columns pointing to the same session
$conn->query("DELETE c1 FROM class_record_columns c1
              JOIN class_record_columns c2 
              ON c1.class_id = c2.class_id 
              AND c1.component = 'attendance' 
              AND c2.component = 'attendance' 
              AND c1.term = c2.term
              AND c1.id > c2.id
              AND (
                  (c1.attendance_session_id > 0 AND c1.attendance_session_id = c2.attendance_session_id)
                  OR (c1.session_id > 0 AND c1.session_id = c2.session_id AND c1.is_f2f = c2.is_f2f)
              )");

// 4. Sync Attendance Sessions (Calendar & Matrix F2F Attendance)
$casList = $conn->query("SELECT id, title, attendance_date, term FROM class_attendance_sessions WHERE class_id=$class_id AND (session_type = 'f2f' OR session_type IS NULL OR session_type = '') AND (live_session_id IS NULL OR live_session_id = 0)");
if ($casList) {
    while ($cas = $casList->fetch_assoc()) {
        $cas_id = intval($cas['id']);
        $cas_term = $conn->real_escape_string($cas['term'] ?: 'midterm');
        $cas_date = $cas['attendance_date'];
        $cas_created = $cas_date . ' 00:00:00';
        $dateStr = date('M d', strtotime($cas_date));
        $castitle = $conn->real_escape_string($dateStr);
        
        // Ensure column exists in class_record_columns
        $colCheck = $conn->query("SELECT id FROM class_record_columns WHERE class_id=$class_id AND (attendance_session_id=$cas_id OR (is_f2f=1 AND session_id=$cas_id) OR (is_f2f=1 AND created_at LIKE '$cas_date%')) LIMIT 1");
        if (!$colCheck || $colCheck->num_rows === 0) {
            $conn->query("INSERT INTO class_record_columns (class_id, component, title, max_score, sort_order, term, session_id, attendance_session_id, is_f2f, created_at)
                          VALUES ($class_id, 'attendance', '$castitle', 2.00, 0, '$cas_term', $cas_id, $cas_id, 1, '$cas_created')");
            $col_id = $conn->insert_id;
        } else {
            $col_id = intval($colCheck->fetch_assoc()['id']);
            $conn->query("UPDATE class_record_columns SET title='$castitle', term='$cas_term', max_score = 2.00, session_id=$cas_id, attendance_session_id=$cas_id, is_f2f=1, created_at='$cas_created' WHERE id=$col_id");
        }
        
        // Sync individual records
        $recsQ = $conn->query("SELECT student_code, status FROM class_attendance_records WHERE session_id=$cas_id");
        if ($recsQ) {
            while ($rec = $recsQ->fetch_assoc()) {
                $rec_uc = $conn->real_escape_string($rec['student_code']);
                $st = strtolower($rec['status']);
                $score = 2.00;
                if ($st === 'late') $score = 1.00;
                if ($st === 'absent') $score = 0.00;
                if ($st === 'excused') $score = 2.00;
                
                $conn->query("INSERT INTO class_record_scores (column_id, class_id, student_code, score)
                              VALUES ($col_id, $class_id, '$rec_uc', $score)
                              ON DUPLICATE KEY UPDATE score = $score");
            }
        }
    }
}

$term = $_GET['term'] ?? 'midterm';
if(!in_array($term, ['midterm', 'final', 'general'])) $term = 'midterm';

if ($term === 'general') {
    $pubCountQ = $conn->query("SELECT COUNT(*) AS c FROM published_grades WHERE class_id=$class_id");
} else {
    $pubCountQ = $conn->query("SELECT COUNT(*) AS c FROM published_grades WHERE class_id=$class_id AND term='$term'");
}
$isGradesPublished = ($pubCountQ && ($pubCountQ->fetch_assoc()['c'] ?? 0) > 0);

// Load all columns for both terms
$allColsQ = $conn->query("SELECT col.*,
       q.created_at AS quiz_created,
       a.created_at AS assign_created,
       ls.started_at AS session_started,
       ls.scheduled_at AS session_scheduled,
       ls.title AS session_title,
       cas.attendance_date AS attendance_date,
       cas.session_type AS cas_session_type
FROM class_record_columns col
LEFT JOIN quizzes q ON col.quiz_id = q.id
LEFT JOIN assignments a ON col.assignment_id = a.id
LEFT JOIN live_sessions ls ON (col.session_id = ls.id AND (col.is_f2f = 0 OR col.is_f2f IS NULL))
LEFT JOIN class_attendance_sessions cas ON (col.attendance_session_id = cas.id OR (col.is_f2f = 1 AND col.session_id = cas.id))
WHERE col.class_id=$class_id
ORDER BY col.component, col.sort_order, col.id");
$allColumns = [];
while($r = $allColsQ->fetch_assoc()) $allColumns[] = $r;

// Separate columns by term
$midtermCols = array_filter($allColumns, fn($c) => $c['term'] === 'midterm');
$finalCols = array_filter($allColumns, fn($c) => $c['term'] === 'final');
$columns = $term === 'midterm' ? $midtermCols : $finalCols;

$scoresQ = $conn->query("SELECT s.* FROM class_record_scores s JOIN class_record_columns col ON s.column_id=col.id WHERE col.class_id=$class_id");
$scores = [];
while($r = $scoresQ->fetch_assoc()) $scores[$r['column_id']][$r['student_code']] = $r['score'];

$wq = $conn->query("SELECT * FROM class_record_weights WHERE class_id=$class_id");
$weights = $wq->num_rows > 0 ? array_merge(GradingEngine::DEFAULT_WEIGHTS, $wq->fetch_assoc()) : GradingEngine::DEFAULT_WEIGHTS;
// Normalize column name differences between old and new schema
if(!isset($weights['written_pct']) && isset($weights['written_works_pct']))   $weights['written_pct'] = $weights['written_works_pct'];
if(!isset($weights['exam_pct'])    && isset($weights['term_exam_pct']))        $weights['exam_pct']    = $weights['term_exam_pct'];
if(!isset($weights['extra_weights'])) $weights['extra_weights'] = '[]';

$extraWeightsList = [];
if (!empty($weights['extra_weights'])) {
    $extraWeightsList = is_array($weights['extra_weights']) ? $weights['extra_weights'] : json_decode($weights['extra_weights'], true);
    if (!is_array($extraWeightsList)) $extraWeightsList = [];
}

$customColors = [
    ['bg' => '#ecfeff', 'text' => '#0e7490', 'border' => '#06b6d4', 'btn' => '#06b6d4'],
    ['bg' => '#fdf4ff', 'text' => '#a21caf', 'border' => '#d946ef', 'btn' => '#d946ef'],
    ['bg' => '#f0fdfa', 'text' => '#0f766e', 'border' => '#14b8a6', 'btn' => '#14b8a6'],
    ['bg' => '#fff1f2', 'text' => '#be123c', 'border' => '#f43f5e', 'btn' => '#f43f5e'],
    ['bg' => '#f5f3ff', 'text' => '#5b21b6', 'border' => '#8b5cf6', 'btn' => '#8b5cf6'],
];

// Organize columns by component for current term
$colsByComp = ['written'=>[],'performance'=>[],'exam'=>[],'deportment'=>[],'attendance'=>[]];
foreach($columns as $col) {
    if($col['component'] === 'deportment') {
        $colsByComp['deportment'][] = $col;
    } elseif(!empty($col['session_id']) || $col['component'] === 'attendance') {
        $colsByComp['attendance'][] = $col;
    } else {
        $compKey = $col['component'];
        if(!isset($colsByComp[$compKey])) $colsByComp[$compKey] = [];
        $colsByComp[$compKey][] = $col;
    }
}

// Organize columns by component for both terms
$midtermColsByComp = ['written'=>[],'performance'=>[],'exam'=>[],'deportment'=>[],'attendance'=>[]];
foreach($midtermCols as $col) {
    if($col['component'] === 'deportment') {
        $midtermColsByComp['deportment'][] = $col;
    } elseif(!empty($col['session_id']) || $col['component'] === 'attendance') {
        $midtermColsByComp['attendance'][] = $col;
    } else {
        $compKey = $col['component'];
        if(!isset($midtermColsByComp[$compKey])) $midtermColsByComp[$compKey] = [];
        $midtermColsByComp[$compKey][] = $col;
    }
}

$finalColsByComp = ['written'=>[],'performance'=>[],'exam'=>[],'deportment'=>[],'attendance'=>[]];
foreach($finalCols as $col) {
    if($col['component'] === 'deportment') {
        $finalColsByComp['deportment'][] = $col;
    } elseif(!empty($col['session_id']) || $col['component'] === 'attendance') {
        $finalColsByComp['attendance'][] = $col;
    } else {
        $compKey = $col['component'];
        if(!isset($finalColsByComp[$compKey])) $finalColsByComp[$compKey] = [];
        $finalColsByComp[$compKey][] = $col;
    }
}

if(!function_exists('computeGrade')):
function computeGrade($studentCode, $colsByComp, $scores, $weights) {
    return GradingEngine::computeStudentGrade($studentCode, $colsByComp, $scores, $weights);
}
endif;

$studentGrades = [];
$studentMidtermGrades = [];
$studentFinalGrades = [];
$studentOverallGrades = [];

$midPct = floatval($weights['midterm_weight'] ?? 40) / 100;
$finPct = floatval($weights['final_weight'] ?? 60) / 100;

foreach($studentRows as $s) {
    $studentGrades[$s['user_code']] = computeGrade($s['user_code'], $colsByComp, $scores, $weights);
    $studentMidtermGrades[$s['user_code']] = computeGrade($s['user_code'], $midtermColsByComp, $scores, $weights);
    $studentFinalGrades[$s['user_code']] = computeGrade($s['user_code'], $finalColsByComp, $scores, $weights);
    
    // Calculate overall grade using custom term weights
    $midVal = $studentMidtermGrades[$s['user_code']]['final'];
    $finVal = $studentFinalGrades[$s['user_code']]['final'];
    
    if ($midVal !== null && $finVal !== null) {
        $studentOverallGrades[$s['user_code']] = round(($midVal * $midPct) + ($finVal * $finPct), 2);
    } elseif ($midVal !== null) {
        $studentOverallGrades[$s['user_code']] = $midVal;
    } elseif ($finVal !== null) {
        $studentOverallGrades[$s['user_code']] = $finVal;
    } else {
        $studentOverallGrades[$s['user_code']] = null;
    }
}

if(!function_exists('transmute')):
function transmute($grade) {
    if($grade === null) return '—';
    $r = round(floatval($grade));
    if($r >= 98) return '1.00'; if($r >= 95) return '1.25'; if($r >= 92) return '1.50';
    if($r >= 89) return '1.75'; if($r >= 86) return '2.00'; if($r >= 83) return '2.25';
    if($r >= 80) return '2.50'; if($r >= 77) return '2.75'; if($r >= 75) return '3.00';
    return '5.00';
}
endif;
if(!function_exists('gradeStatus')):
function gradeStatus($grade) {
    if($grade === null) return ['—','#94a3b8','#f1f5f9'];
    if(round(floatval($grade)) >= 75) return ['Passed','#166534','#dcfce7'];
    return ['Failed','#991b1b','#fee2e2'];
}
endif;

// KPI cards reflect active term grades or overall fallback
if($term === 'general') {
    $activeTermGradesArr = array_filter($studentOverallGrades, fn($v) => $v !== null);
} else {
    $activeTermGradesMap = $term === 'midterm' ? $studentMidtermGrades : $studentFinalGrades;
    $activeTermGradesArr = [];
    foreach($activeTermGradesMap as $uc => $gData) {
        if(isset($gData['final']) && $gData['final'] !== null) {
            $activeTermGradesArr[] = $gData['final'];
        }
    }
}
$finals   = !empty($activeTermGradesArr) ? $activeTermGradesArr : array_filter($studentOverallGrades, fn($v) => $v !== null);
$classAvg = count($finals) ? round(array_sum($finals)/count($finals),1) : null;
$passing  = count(array_filter($finals, fn($v) => $v >= 75));
$failing  = count(array_filter($finals, fn($v) => $v < 75));
$topScore = count($finals) ? max($finals) : null;
$lowScore = count($finals) ? min($finals) : null;

// Attendance from live sessions
$attendanceData = [];
$sessionsQ = $conn->query("SELECT ls.id, ls.title, ls.started_at FROM live_sessions ls WHERE ls.class_id=$class_id AND ls.status='ended' ORDER BY ls.started_at ASC");
$liveSessions = [];
while($ls = $sessionsQ->fetch_assoc()) $liveSessions[] = $ls;
foreach($liveSessions as $ls) {
    $attQ = $conn->query("SELECT student_code FROM live_attendance WHERE session_id={$ls['id']}");
    while($a = $attQ->fetch_assoc()) $attendanceData[$ls['id']][$a['student_code']] = true;
}

// Attendance statuses from class_attendance_records
$attStatuses = [];
$attStatusQ = $conn->query("SELECT session_id, student_code, status FROM class_attendance_records WHERE class_id=$class_id");
if($attStatusQ) {
    while($asRow = $attStatusQ->fetch_assoc()) {
        $attStatuses[intval($asRow['session_id'])][$asRow['student_code']] = strtolower($asRow['status']);
    }
}

// Quiz scores
$quizzesQ = $conn->query("SELECT q.id, q.title, q.due_date FROM quizzes q WHERE q.class_id=$class_id ORDER BY q.created_at ASC");
$quizList = [];
while($q = $quizzesQ->fetch_assoc()) $quizList[] = $q;
$quizScores = [];
foreach($quizList as $qz) {
    $subQ = $conn->query("SELECT student_code, score, total_points FROM quiz_submissions WHERE quiz_id={$qz['id']}");
    while($s = $subQ->fetch_assoc()) $quizScores[$qz['id']][$s['student_code']] = $s;
}

// Assignment scores
$assignQ = $conn->query("SELECT a.id, a.title, a.points, a.due_date FROM assignments a WHERE a.class_id=$class_id ORDER BY a.created_at ASC");
$assignList = [];
while($a = $assignQ->fetch_assoc()) $assignList[] = $a;
$assignScores = [];
foreach($assignList as $as) {
    $subQ = $conn->query("SELECT student_code, grade FROM assignment_submissions WHERE assignment_id={$as['id']}");
    while($s = $subQ->fetch_assoc()) $assignScores[$as['id']][$s['student_code']] = $s['grade'];
}

// Categorize columns for active term
$termAttendanceCols = [];
$termDeportmentCols = [];
$termQuizCols = [];
$termAssignCols = [];
$termExamCols = [];
foreach($columns as $col) {
    if($col['component'] === 'deportment') {
        $termDeportmentCols[] = $col;
    } elseif(!empty($col['session_id']) || $col['component'] === 'attendance') {
        $termAttendanceCols[] = $col;
    } elseif($col['component'] === 'written') {
        $termQuizCols[] = $col;
    } elseif($col['component'] === 'performance') {
        $termAssignCols[] = $col;
    } elseif($col['component'] === 'exam') {
        $termExamCols[] = $col;
    }
}

// Pre-compute Attendance KPIs based on active term attendance columns
$totalSessions = count($termAttendanceCols);
$attPcts = [];
$perfectAtt = 0;
foreach($studentRows as $s) {
    $uc = $s['user_code'];
    $attAvg = $studentGrades[$uc]['components']['attendance'] ?? null;
    if($attAvg !== null) {
        $attPcts[] = $attAvg;
        if($attAvg >= 100) $perfectAtt++;
    }
}
$avgAttPct = count($attPcts) ? round(array_sum($attPcts)/count($attPcts),1) : null;

// Pre-compute quiz KPIs
$totalQuizzes = count($quizList);
$quizAvgPcts = [];
foreach($studentRows as $s) {
    $uc = $s['user_code']; $pcts = [];
    foreach($quizList as $qz) {
        $sub = $quizScores[$qz['id']][$uc] ?? null;
        if($sub && $sub['total_points'] > 0) $pcts[] = $sub['score']/$sub['total_points']*100;
    }
    if(count($pcts)) $quizAvgPcts[] = round(array_sum($pcts)/count($pcts),1);
}
$avgQuizPct = count($quizAvgPcts) ? round(array_sum($quizAvgPcts)/count($quizAvgPcts),1) : null;

// Pre-compute assignment KPIs
$totalAssignments = count($assignList);
$assignAvgPcts = [];
foreach($studentRows as $s) {
    $uc = $s['user_code']; $pcts = [];
    foreach($assignList as $as) {
        $grade = $assignScores[$as['id']][$uc] ?? null;
        if($grade !== null && $as['points'] > 0) $pcts[] = $grade/$as['points']*100;
    }
    if(count($pcts)) $assignAvgPcts[] = round(array_sum($pcts)/count($pcts),1);
}
$avgAssignPct = count($assignAvgPcts) ? round(array_sum($assignAvgPcts)/count($assignAvgPcts),1) : null;
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Class Record — <?php echo htmlspecialchars($class['class_name']); ?></title>
  <link rel="stylesheet" href="<?php echo cenlearn_base_url(); ?>/bower_components/bootstrap/dist/css/bootstrap.min.css">
  <link rel="stylesheet" href="<?php echo cenlearn_base_url(); ?>/bower_components/font-awesome/css/font-awesome.min.css">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="<?php echo cenlearn_base_url(); ?>/dist/css/cenlearn.css">
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="<?php echo cenlearn_base_url(); ?>/dist/css/cenlearn-teacher-ui.css?v=1.2">
  <style>
    *{box-sizing:border-box;}
    .t-sidebar{position:fixed;top:0;left:0;width:240px;height:100vh;background:linear-gradient(180deg,#0f2027 0%,#203a43 55%,#2c5364 100%);display:flex;flex-direction:column;z-index:200;transition:transform .25s cubic-bezier(.4,0,.2,1);transform:translateX(-240px);}
    .t-sidebar.open{transform:translateX(0);}
    @media(min-width: 901px) { .t-sidebar{transform:translateX(0);} }
    .sb-brand{padding:18px 18px 14px;border-bottom:1px solid rgba(255,255,255,.07);}
    .sb-logo{width:34px;height:34px;border-radius:8px;background:linear-gradient(135deg,#10b981,#059669);display:inline-flex;align-items:center;justify-content:center;margin-bottom:6px;box-shadow:0 3px 10px rgba(16,185,129,.35);}
    .sb-logo i{color:#fff;font-size:15px;}
    .sb-brand h2{color:#fff;font-size:16px;font-weight:800;margin:0;}
    .sb-brand h2 span{color:#10b981;}
    .sb-brand p{color:rgba(255,255,255,.3);font-size:9.5px;margin:2px 0 0;}
    .sb-nav{flex:1;padding:10px 0;overflow-y:auto;}
    .sb-nav-sec{padding:8px 18px 4px;font-size:9px;font-weight:700;color:rgba(255,255,255,.22);letter-spacing:1.5px;text-transform:uppercase;}
    .sb-nav ul{list-style:none;margin:0;padding:0;}
    .sb-nav li a{display:flex;align-items:center;gap:10px;padding:9px 18px;color:rgba(255,255,255,.55);text-decoration:none;font-size:12.5px;font-weight:500;transition:all .18s;border-left:3px solid transparent;}
    .sb-nav li a:hover{background:rgba(255,255,255,.06);color:#fff;}
    .sb-nav li.active a{background:rgba(16,185,129,.15);color:#fff;border-left-color:#10b981;font-weight:600;}
    .sb-nav li a i{width:16px;text-align:center;font-size:13px;}
    .sb-footer{padding:12px 18px;border-top:1px solid rgba(255,255,255,.07);}
    .sb-user{display:flex;align-items:center;gap:10px;margin-bottom:8px;}
    .sb-av{width:32px;height:32px;border-radius:8px;background:linear-gradient(135deg,#10b981,#059669);display:flex;align-items:center;justify-content:center;font-size:12px;font-weight:800;color:#fff;flex-shrink:0;}
    .sb-meta strong{display:block;color:#fff;font-size:11.5px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:140px;}
    .sb-meta span{color:rgba(255,255,255,.38);font-size:9.5px;}
    .sb-out{display:flex;align-items:center;justify-content:center;gap:6px;padding:7px;width:100%;background:rgba(255,255,255,.06);color:rgba(255,255,255,.55);border:1px solid rgba(255,255,255,.1);border-radius:6px;font-size:11.5px;font-weight:500;text-decoration:none;transition:all .18s;}
    .sb-out:hover{background:rgba(255,255,255,.12);color:#fff;}
    .sb-submenu{list-style:none;padding:0;margin:0;background:rgba(0,0,0,0.15);border-left:3px solid rgba(16,185,129,0.3);}
    .sb-submenu li a{padding:7px 16px 7px 34px !important;font-size:11.5px !important;color:rgba(255,255,255,0.6) !important;border-left:none !important;}
    .sb-submenu li a:hover{color:#fff !important;background:rgba(255,255,255,0.05) !important;}
    .sb-submenu li.active a{color:#fff !important;background:rgba(16,185,129,0.15) !important;font-weight:700;}
    @media(min-width: 901px) { .cr-wrap{margin-left:240px !important;} }
    html,body{margin:0;padding:0;overflow-x:hidden;}
    body{font-family:'Inter',sans-serif;background:#f0f4f8;margin:0;color:#1e293b;}
    .cr-wrap{margin-left:0;min-height:100vh;display:flex;flex-direction:column;transition:margin 0s;}
    @media(min-width: 901px) {
      .cr-wrap{margin-left:240px;}
    }
    .cr-topbar{background:#fff;padding:0 20px;height:60px;display:flex;align-items:center;justify-content:space-between;border-bottom:1px solid #e2e8f0;position:sticky;top:0;z-index:50;box-shadow:0 1px 4px rgba(0,0,0,.04);gap:10px;flex-wrap:wrap;}
    .cr-topbar h3{font-size:14px;font-weight:700;color:#0f172a;margin:0;}
    .cr-topbar p{font-size:11px;color:#64748b;margin:0;}
    .cr-back-btn{display:inline-flex;align-items:center;gap:7px;padding:7px 13px;background:#f8fafc;border:1.5px solid #e2e8f0;border-radius:9px;color:#475569;font-size:12px;font-weight:700;text-decoration:none;transition:all .15s ease;white-space:nowrap;flex-shrink:0;}
    .cr-back-btn:hover{background:#f1f5f9;border-color:#cbd5e1;color:#0f172a;text-decoration:none;transform:translateX(-1px);}
    @media(max-width:600px){.cr-back-btn span{display:none;}.cr-back-btn{padding:7px 10px;}}
    .cr-content{padding:16px 20px 40px;flex:1;}

    /* Tab switcher */
    .tab-switcher{display:flex;gap:4px;background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:5px;margin-bottom:16px;overflow-x:auto;flex-shrink:0;}
    .tab-btn{display:inline-flex;align-items:center;gap:6px;padding:8px 16px;border:none;background:transparent;border-radius:8px;font-size:12px;font-weight:600;color:#64748b;cursor:pointer;font-family:'Inter',sans-serif;white-space:nowrap;transition:all .15s;}
    .tab-btn:hover{background:#f1f5f9;color:#0f172a;}
    .tab-btn.active{background:linear-gradient(135deg,#10b981,#059669);color:#fff;box-shadow:0 2px 8px rgba(16,185,129,.35);}
    .tab-btn i{font-size:13px;}
    .tab-panel{display:none;}
    .tab-panel.active{display:block;}

    /* KPI */
    .kpi-row{display:grid;grid-template-columns:repeat(5,1fr);gap:10px;margin-bottom:16px;}
    .kpi-row-4{grid-template-columns:repeat(4,1fr);}
    .kpi-card{background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:12px 14px;text-align:center;min-height:80px;}
    .kpi-card strong{display:block;font-size:20px;font-weight:800;line-height:1;margin-bottom:2px;}
    .kpi-card span{font-size:10px;color:#64748b;font-weight:600;text-transform:uppercase;letter-spacing:.4px;}

    /* Weights */
    .weights-bar{background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:12px 18px;margin-bottom:16px;display:flex;align-items:center;gap:14px;flex-wrap:wrap;min-height:56px;}
    .weights-bar label{font-size:12px;font-weight:600;color:#374151;display:flex;align-items:center;gap:6px;}
    .weights-bar input[type=number]{width:56px;padding:5px 7px;border:1.5px solid #e2e8f0;border-radius:7px;font-size:13px;font-family:'Inter',sans-serif;text-align:center;}
    .weights-bar input[type=number]:focus{outline:none;border-color:#10b981;}

    /* Table shared */
    .cr-table-wrap{background:#fff;border:1px solid #e2e8f0;border-radius:14px;overflow:hidden;}
    .cr-table-scroll{overflow-x:auto;-webkit-overflow-scrolling:touch;position:relative;}
    table.cr-table{border-collapse:collapse;min-width:100%;font-size:12px;}
    .cr-table th,.cr-table td{border:1px solid #e8edf2;padding:0;white-space:nowrap;}
    .cr-table th{background:#f8fafc;font-size:10px;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:.4px;padding:7px 9px;text-align:center;position:sticky;top:0;z-index:2;}
    .cr-table td{padding:5px 7px;text-align:center;color:#334155;}
    .cr-table tbody tr:hover td{background:#f8fafc;}
    .col-no{width:32px;min-width:32px;}
    .col-name{min-width:170px;text-align:left !important;font-weight:600;color:#0f172a;padding-left:10px !important;position:sticky;left:0;z-index:3;background:#fff;}
    .cr-table th.col-name{z-index:4;background:#f8fafc;}
    .cr-table tbody tr:hover td.col-name{background:#f8fafc;}
    .comp-hdr-written{background:#dbeafe;color:#1d4ed8;}
    .comp-hdr-performance{background:#dcfce7;color:#166534;}
    .comp-hdr-exam{background:#ede9fe;color:#5b21b6;}
    .comp-hdr-grade{background:#fef3c7;color:#92400e;}
    .score-input{width:52px;height:28px;box-sizing:border-box;border:1px solid transparent;border-radius:4px;background:transparent;text-align:center;font-size:12px;font-family:'Inter',sans-serif;color:#0f172a;padding:2px 4px;transition:border-color 0.15s ease,box-shadow 0.15s ease;}
    .score-input:hover{border-color:#cbd5e1;background:#f8fafc;}
    .score-input:focus{outline:none;border-color:#10b981;background:#ffffff;box-shadow:0 0 0 2px rgba(16,185,129,0.15);}
    .grade-cell{font-weight:700;font-size:12px;}
    .grade-pass{color:#166534;} .grade-fail{color:#991b1b;}

    /* Attendance cells */
    .att-present{background:#dcfce7;color:#166534;font-weight:700;font-size:13px;}
    .att-absent{background:#fee2e2;color:#991b1b;font-weight:700;font-size:13px;}
    .att-pct-high{color:#166534;font-weight:700;}
    .att-pct-low{color:#991b1b;font-weight:700;}

    /* Quiz/Assignment cells */
    .score-high{background:#dcfce7;color:#166534;font-weight:600;}
    .score-low{background:#fee2e2;color:#991b1b;font-weight:600;}
    .score-none{background:#f1f5f9;color:#94a3b8;font-style:italic;}

    /* Buttons */
    .btn-add-col{display:inline-flex;align-items:center;gap:4px;padding:4px 9px;border:1.5px dashed #10b981;background:transparent;color:#10b981;border-radius:7px;font-size:11px;font-weight:700;cursor:pointer;font-family:'Inter',sans-serif;white-space:nowrap;}
    .btn-add-col:hover{background:#f0fdf4;}
    .btn-del-col{background:none;border:none;color:#ef4444;cursor:pointer;font-size:10px;padding:1px 3px;opacity:.5;}
    .btn-del-col:hover{opacity:1;}
    .btn-green{display:inline-flex;align-items:center;gap:5px;padding:7px 13px;background:linear-gradient(135deg,#10b981,#059669);color:#fff;border:none;border-radius:8px;font-size:12px;font-weight:600;font-family:'Inter',sans-serif;cursor:pointer;transition:opacity .2s;}
    .btn-green:hover{opacity:.88;}
    .btn-ghost-sm{display:inline-flex;align-items:center;gap:4px;padding:6px 11px;background:#f1f5f9;color:#475569;border:none;border-radius:8px;font-size:11px;font-weight:600;font-family:'Inter',sans-serif;cursor:pointer;}
    .btn-ghost-sm:hover{background:#e2e8f0;}
    .btn-export{display:inline-flex;align-items:center;gap:5px;padding:7px 13px;background:#fff;color:#475569;border:1.5px solid #e2e8f0;border-radius:8px;font-size:12px;font-weight:600;font-family:'Inter',sans-serif;cursor:pointer;transition:all .15s;}
    .btn-export:hover{border-color:#10b981;color:#10b981;}

    /* Tab toolbar */
    .tab-toolbar{display:flex;align-items:center;justify-content:space-between;margin-bottom:12px;flex-wrap:wrap;gap:8px;}
    .tab-toolbar-left{display:flex;align-items:center;gap:6px;flex-wrap:wrap;}

    /* Empty state */
    .empty-state{text-align:center;padding:48px;color:#94a3b8;}
    .empty-state i{font-size:36px;display:block;margin-bottom:12px;opacity:.4;}
    .empty-state p{margin:0;font-size:14px;}

    .cr-section-title {
      font-size: 13px;
      font-weight: 700;
      color: #0f172a;
      margin: 24px 0 10px 0;
      display: flex;
      align-items: center;
      justify-content: space-between;
      border-bottom: 2px solid #e2e8f0;
      padding-bottom: 6px;
    }
    .cr-section-title i {
      margin-right: 6px;
    }
    .btn-f2f {
      border: none;
      border-radius: 6px;
      padding: 3px 8px;
      font-size: 11px;
      font-weight: 600;
      cursor: pointer;
      transition: all 0.15s ease;
      display: inline-flex;
      align-items: center;
      gap: 4px;
      margin: 2px 0;
    }
    .btn-f2f.present {
      background-color: #dcfce7;
      color: #15803d;
    }
    .btn-f2f.present:hover {
      background-color: #bbf7d0;
    }
    .btn-f2f.absent {
      background-color: #fee2e2;
      color: #b91c1c;
    }
    .btn-f2f.absent:hover {
      background-color: #fecaca;
    }
    .btn-f2f.unrecorded {
      background-color: #f1f5f9;
      color: #64748b;
    }
    .btn-f2f.unrecorded:hover {
      background-color: #e2e8f0;
    }
    .btn-att-icon {
      width: 28px;
      height: 28px;
      min-width: 28px;
      border-radius: 8px;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      font-size: 13px;
      border: 1.5px solid transparent;
      cursor: pointer;
      transition: all 0.18s cubic-bezier(0.4, 0, 0.2, 1);
      background: transparent;
      padding: 0;
      box-shadow: 0 1px 3px rgba(0,0,0,0.06);
      margin: 2px auto;
    }
    .btn-att-icon:hover {
      transform: scale(1.15);
      box-shadow: 0 4px 10px rgba(0,0,0,0.12);
    }
    .btn-att-icon.present { background: #dcfce7; color: #15803d; border-color: #86efac; }
    .btn-att-icon.present:hover { background: #bbf7d0; }
    .btn-att-icon.late { background: #fffbeb; color: #b45309; border-color: #fde68a; }
    .btn-att-icon.late:hover { background: #fef3c7; }
    .btn-att-icon.excused { background: #e0f2fe; color: #0284c7; border-color: #bae6fd; }
    .btn-att-icon.excused:hover { background: #bae6fd; }
    .btn-att-icon.absent { background: #fee2e2; color: #dc2626; border-color: #fca5a5; }
    .btn-att-icon.absent:hover { background: #fecaca; }

    .btn-att-status {
      display: inline-flex;
      align-items: center;
      gap: 4px;
      padding: 3px 8px;
      border-radius: 6px;
      font-size: 11px;
      font-weight: 700;
      border: 1px solid transparent;
      cursor: pointer;
      transition: all 0.15s ease;
      white-space: nowrap;
      font-family: inherit;
    }
    .btn-att-status.present { background: #dcfce7; color: #15803d; border-color: #bbf7d0; }
    .btn-att-status.present:hover { background: #bbf7d0; transform: translateY(-1px); }
    .btn-att-status.late { background: #fffbeb; color: #b45309; border-color: #fde68a; }
    .btn-att-status.late:hover { background: #fef3c7; transform: translateY(-1px); }
    .btn-att-status.absent { background: #fef2f2; color: #b91c1c; border-color: #fecaca; }
    .btn-att-status.absent:hover { background: #fee2e2; transform: translateY(-1px); }


    /* Modal */
    .cr-modal-overlay{position:fixed;inset:0;background:rgba(15,23,42,.55);display:flex;align-items:center;justify-content:center;z-index:1000;opacity:0;pointer-events:none;transition:opacity .2s;backdrop-filter:blur(4px);}
    .cr-modal-overlay.open{opacity:1;pointer-events:all;}
    .cr-modal{background:#fff;border-radius:16px;width:100%;max-width:380px;margin:16px;box-shadow:0 24px 64px rgba(0,0,0,.2);transform:translateY(16px);transition:transform .2s;overflow:hidden;}
    .cr-modal-overlay.open .cr-modal{transform:translateY(0);}
    .cr-modal-head{padding:14px 18px;display:flex;align-items:center;justify-content:space-between;background:linear-gradient(135deg,#10b981,#059669);}
    .cr-modal-head h4{color:#fff;font-size:14px;font-weight:700;margin:0;}
    .cr-modal-x{width:26px;height:26px;border-radius:7px;border:none;cursor:pointer;background:rgba(255,255,255,.2);color:#fff;font-size:14px;display:flex;align-items:center;justify-content:center;}
    .cr-modal-body{padding:18px;}
    .cr-field{margin-bottom:12px;}
    .cr-field label{display:block;font-size:12px;font-weight:600;color:#374151;margin-bottom:4px;}
    .cr-fc{width:100%;padding:9px 11px;border:1.5px solid #e2e8f0;border-radius:8px;font-size:13px;font-family:'Inter',sans-serif;background:#f9fafb;}
    .cr-fc:focus{outline:none;border-color:#10b981;}
    .cr-modal-foot{padding:12px 18px;border-top:1px solid #f1f5f9;display:flex;justify-content:flex-end;gap:8px;}

    /* Modern Confirm / Alert Dialog */
    .dialog-overlay {
      position: fixed;
      inset: 0;
      background: rgba(15, 23, 42, 0.65);
      backdrop-filter: blur(8px);
      -webkit-backdrop-filter: blur(8px);
      display: flex;
      align-items: center;
      justify-content: center;
      z-index: 99999;
      opacity: 0;
      pointer-events: none;
      transition: opacity 0.25s cubic-bezier(0.16, 1, 0.3, 1);
      padding: 16px;
    }
    .dialog-overlay.open {
      opacity: 1;
      pointer-events: all;
    }
    .dialog-box {
      background: #ffffff;
      border-radius: 20px;
      width: 100%;
      max-width: 440px;
      padding: 30px 26px 26px;
      box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.28), 0 0 0 1px rgba(0, 0, 0, 0.04);
      text-align: center;
      transform: scale(0.92) translateY(12px);
      transition: transform 0.25s cubic-bezier(0.34, 1.56, 0.64, 1);
      position: relative;
    }
    .dialog-overlay.open .dialog-box {
      transform: scale(1) translateY(0);
    }
    .dialog-icon-wrap {
      width: 72px;
      height: 72px;
      border-radius: 50%;
      margin: 0 auto 20px;
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 30px;
      position: relative;
      transition: all 0.3s ease;
    }
    .dialog-icon-wrap.publish {
      background: linear-gradient(135deg, #dbeafe 0%, #eff6ff 100%);
      color: #2563eb;
      box-shadow: 0 0 0 8px rgba(37, 99, 235, 0.12);
    }
    .dialog-icon-wrap.hide {
      background: linear-gradient(135deg, #fee2e2 0%, #fef2f2 100%);
      color: #dc2626;
      box-shadow: 0 0 0 8px rgba(220, 38, 38, 0.12);
    }
    .dialog-icon-wrap.success {
      background: linear-gradient(135deg, #dcfce7 0%, #f0fdf4 100%);
      color: #16a34a;
      box-shadow: 0 0 0 8px rgba(22, 163, 74, 0.12);
    }
    .dialog-icon-wrap.error {
      background: linear-gradient(135deg, #fee2e2 0%, #fef2f2 100%);
      color: #dc2626;
      box-shadow: 0 0 0 8px rgba(220, 38, 38, 0.12);
    }
    .dialog-title {
      font-size: 20px;
      font-weight: 800;
      color: #0f172a;
      margin: 0 0 10px;
      letter-spacing: -0.02em;
    }
    .dialog-desc {
      font-size: 14px;
      line-height: 1.6;
      color: #64748b;
      margin: 0 0 24px;
    }
    .dialog-desc strong {
      color: #1e293b;
      font-weight: 700;
    }
    .dialog-actions {
      display: flex;
      align-items: center;
      justify-content: center;
      gap: 12px;
    }
    .dialog-btn {
      flex: 1;
      padding: 11px 18px;
      border-radius: 12px;
      font-size: 14px;
      font-weight: 700;
      font-family: 'Inter', sans-serif;
      cursor: pointer;
      border: none;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      gap: 8px;
      transition: all 0.18s ease;
    }
    .dialog-btn:active {
      transform: scale(0.98);
    }
    .dialog-btn-cancel {
      background: #f1f5f9;
      color: #475569;
      border: 1px solid #e2e8f0;
    }
    .dialog-btn-cancel:hover {
      background: #e2e8f0;
      color: #0f172a;
    }
    .dialog-btn-confirm-publish {
      background: linear-gradient(135deg, #3b82f6, #1d4ed8);
      color: #ffffff;
      box-shadow: 0 4px 14px rgba(37, 99, 235, 0.35);
    }
    .dialog-btn-confirm-publish:hover {
      background: linear-gradient(135deg, #2563eb, #1e40af);
      box-shadow: 0 6px 18px rgba(37, 99, 235, 0.45);
    }
    .dialog-btn-confirm-hide {
      background: linear-gradient(135deg, #ef4444, #dc2626);
      color: #ffffff;
      box-shadow: 0 4px 14px rgba(239, 68, 68, 0.35);
    }
    .dialog-btn-confirm-hide:hover {
      background: linear-gradient(135deg, #dc2626, #b91c1c);
      box-shadow: 0 6px 18px rgba(239, 68, 68, 0.45);
    }
    .dialog-btn-success {
      background: linear-gradient(135deg, #10b981, #059669);
      color: #ffffff;
      box-shadow: 0 4px 14px rgba(16, 185, 129, 0.35);
    }
    .dialog-btn-success:hover {
      background: linear-gradient(135deg, #059669, #047857);
      box-shadow: 0 6px 18px rgba(16, 185, 129, 0.45);
    }

    /* Responsive */
    @media(max-width:1200px){
      .kpi-row, .kpi-row-4{grid-template-columns:repeat(3,1fr);}
    }
    @media(max-width:768px){
      .cr-wrap{margin-left:0;}
      .cr-content{padding:10px 12px 36px;}
      .kpi-row, .kpi-row-4{grid-template-columns:repeat(2,1fr); gap:8px;}
      .weights-bar{flex-direction:column; align-items:flex-start; gap:10px;}
      .cr-topbar{height:auto;padding:10px 12px;}
      .cr-topbar-actions{flex-wrap:wrap;gap:6px;}
      .tab-switcher{border-radius:8px;}
    }
    @media(max-width:480px){
      .kpi-row, .kpi-row-4{grid-template-columns:1fr;}
      .kpi-card{padding:10px;}
      .weights-bar input[type=number]{width:100%;}
    }
  </style>
</head>
<body class="tch-ui">
<div class="cl-sidebar-overlay" id="sidebarOverlay" onclick="closeSidebar()"></div>
<?php 
  $initials = strtoupper(substr($user['first_name'],0,1).substr($user['last_name'],0,1));
?>
<aside class="t-sidebar" id="sidebar">
  <div class="sb-brand">
    <div class="sb-logo"><i class="fa fa-graduation-cap"></i></div>
    <h2>Cen<span>Learn</span></h2>
    <p>Learning Management System</p>
  </div>
  <nav class="sb-nav">
    <div class="sb-section">Teacher Menu</div>
    <ul>
      <li><a href="dashboard"><i class="fa fa-th-large"></i> Dashboard</a></li>
      <li class="active"><a href="classes"><i class="fa fa-book"></i> Classes</a></li>
      <li><a href="quizzes"><i class="fa fa-question-circle"></i> Quizzes</a></li>
      <li><a href="assignments"><i class="fa fa-database"></i> Assignments</a></li>
      <li><a href="attendance"><i class="fa fa-calendar-check-o"></i> Attendance</a></li>
      <li><a href="class_record"><i class="fa fa-table"></i> Class Record</a></li>
      <li><a href="subject_repository"><i class="fa fa-archive"></i> Past Subject Repository</a></li>
    </ul>
    <?php if(strtoupper($user['user_group'] ?? '') === 'ADMIN'): ?>
    <div class="sb-section" style="margin-top:16px;color:#fcd34d;"><i class="fa fa-shield"></i> Department Head</div>
    <ul>
      <li><a href="dept_overview"><i class="fa fa-tachometer"></i> Department Overview</a></li>
      <li><a href="dept_classes"><i class="fa fa-folder-open"></i> Records of Classes</a></li>
      <li><a href="dept_teachers"><i class="fa fa-users"></i> Department Teachers</a></li>
      <li><a href="dept_students"><i class="fa fa-graduation-cap"></i> Department Students</a></li>
      <li><a href="dept_reports"><i class="fa fa-bar-chart"></i> Academic Reports</a></li>
    </ul>
    <?php endif; ?>
  </nav>
  <div class="sb-footer">
    <div class="sb-user">
      <div class="sb-av"><?php echo htmlspecialchars($initials); ?></div>
      <div class="sb-meta">
        <strong><?php echo htmlspecialchars($displayName); ?></strong>
        <span><?php echo (strtoupper($user['user_group'] ?? '') === 'ADMIN') ? ('Dept Head (' . htmlspecialchars($user['department'] ?? '') . ')') : 'Teacher'; ?></span>
      </div>
    </div>
    <a href="logout" class="sb-out" title="Sign Out"><i class="fa fa-sign-out"></i></a>
  </div>
</aside>

<div class="cr-wrap">
  <?php $tchActiveTab = 'record'; include __DIR__ . '/../includes/teacher_class_shell.php'; ?>
  <header class="cr-topbar">
    <div style="display:flex;align-items:center;gap:12px;min-width:0;">
      <button class="cl-hamburger" onclick="openSidebar()" aria-label="Menu"><i class="fa fa-bars"></i></button>
      <?php $backUrl = ($role === 'ADMIN' ? 'dept_classes' : 'classes'); ?>
      <a href="<?php echo $backUrl; ?>" class="cr-back-btn" title="Back">
        <i class="fa fa-arrow-left"></i> <span>Back to <?php echo ($role === 'ADMIN' ? 'Records of Classes' : 'Classes'); ?></span>
      </a>
      <div style="min-width:0;">
        <h3><?php echo htmlspecialchars($class['class_name']); ?> &mdash; <?php echo ($term === 'general' ? 'Student Grades' : 'Class Record'); ?><?php if($isReadOnly): ?> <span style="font-size:12px;font-weight:600;color:#64748b;">(Read-Only)</span><?php endif; ?></h3>
        <?php $cleanSubj = trim(preg_replace('/\s+/', ' ', (string)($class['subject'] ?? ''))); ?>
        <p><?php echo htmlspecialchars($cleanSubj ?: ($class['class_code'] ?? '')); ?><?php if($class['section']): ?> &bull; Sec <?php echo htmlspecialchars($class['section']); ?><?php endif; ?> &bull; <?php echo count($studentRows); ?> students</p>
      </div>
    </div>
    <div class="cr-topbar-actions" style="display:flex;align-items:center;gap:8px;flex-shrink:0;">
      <?php if ($isReadOnly): ?>
        <span style="display:inline-flex;align-items:center;gap:6px;background:#f8fafc;color:#475569;border:1px solid #cbd5e1;padding:7px 14px;border-radius:10px;font-size:12px;font-weight:700;">
          <i class="fa fa-lock" style="color:#64748b;"></i> Read-Only View
        </span>
      <?php else: ?>
        <button class="btn-green" style="background:linear-gradient(135deg,#10b981,#059669);box-shadow:0 2px 8px rgba(16,185,129,.35);" onclick="openFormulaModal()"><i class="fa fa-calculator"></i> Configure Grading Formula</button>
        <?php if($isGradesPublished): ?>
          <button class="btn-green" style="background:linear-gradient(135deg,#ef4444,#dc2626);box-shadow:0 2px 8px rgba(239,68,68,.35);" onclick="togglePublishGrades(false)"><i class="fa fa-eye-slash"></i> Hide Grades</button>
        <?php else: ?>
          <button class="btn-green" style="background:linear-gradient(135deg,#3b82f6,#1d4ed8);box-shadow:0 2px 8px rgba(59,130,246,.35);" onclick="togglePublishGrades(true)"><i class="fa fa-paper-plane"></i> Send Grades to Students</button>
        <?php endif; ?>
      <?php endif; ?>
    </div>
  </header>

  <div class="cr-content">

    <!-- Tab Switcher -->
    <div class="tab-switcher">
      <button class="tab-btn active" onclick="switchTab('tab-record',this)"><i class="fa fa-table"></i> Class Record</button>
    </div>

    <!-- ===== TAB 1: CLASS RECORD ===== -->
    <div class="tab-panel active" id="tab-record">

      <!-- Term Toggle Row -->
      <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:16px;flex-wrap:wrap;gap:12px;">
        <div style="display:flex;gap:4px;background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:4px;">
          <a href="?id=<?php echo $class_id; ?>&term=midterm<?php echo $isReadOnly ? '&view=readonly' : ''; ?>" class="tab-btn <?php echo $term==='midterm'?'active':''; ?>" style="<?php echo $term==='midterm'?'background:linear-gradient(135deg,#10b981,#059669);color:#fff;box-shadow:0 2px 6px rgba(16,185,129,.3);':''; ?>padding:6px 14px;font-size:12px;font-weight:700;border-radius:8px;text-decoration:none;"><i class="fa fa-clock-o"></i> Midterm Term</a>
          <a href="?id=<?php echo $class_id; ?>&term=final<?php echo $isReadOnly ? '&view=readonly' : ''; ?>" class="tab-btn <?php echo $term==='final'?'active':''; ?>" style="<?php echo $term==='final'?'background:linear-gradient(135deg,#10b981,#059669);color:#fff;box-shadow:0 2px 6px rgba(16,185,129,.3);':''; ?>padding:6px 14px;font-size:12px;font-weight:700;border-radius:8px;text-decoration:none;"><i class="fa fa-clock-o"></i> Final Term</a>
          <a href="?id=<?php echo $class_id; ?>&term=general<?php echo $isReadOnly ? '&view=readonly' : ''; ?>" class="tab-btn <?php echo $term==='general'?'active':''; ?>" style="<?php echo $term==='general'?'background:linear-gradient(135deg,#10b981,#059669);color:#fff;box-shadow:0 2px 6px rgba(16,185,129,.3);':''; ?>padding:6px 14px;font-size:12px;font-weight:700;border-radius:8px;text-decoration:none;"><i class="fa fa-graduation-cap"></i> General Grades</a>
        </div>
        <div style="font-size:12px;color:#64748b;font-weight:600;display:flex;align-items:center;gap:6px;background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:8px 14px;">
          <span style="width:8px;height:8px;border-radius:50%;background:#10b981;display:inline-block;"></span>
          Active Period: <strong><?php echo $term === 'general' ? 'General Grades (Semestral Overall)' : ucfirst($term) . ' grading'; ?></strong>
        </div>
      </div>

      <!-- KPI Row -->
      <div class="kpi-row" style="margin-bottom: 20px;">
        <div class="kpi-card"><strong style="color:#10b981;"><?php echo $classAvg !== null ? $classAvg.'%' : '—'; ?></strong><span>Class Avg</span></div>
        <div class="kpi-card"><strong style="color:#1d4ed8;"><?php echo $topScore !== null ? $topScore.'%' : '—'; ?></strong><span>Top Score</span></div>
        <div class="kpi-card"><strong style="color:#ef4444;"><?php echo $lowScore !== null ? $lowScore.'%' : '—'; ?></strong><span>Lowest</span></div>
        <div class="kpi-card"><strong style="color:#166534;"><?php echo $passing; ?></strong><span>Passing</span></div>
        <div class="kpi-card"><strong style="color:#991b1b;"><?php echo $failing; ?></strong><span>Failing</span></div>
      </div>

      <!-- Consolidated Spreadsheet Table Section -->
      <?php if(empty($studentRows)): ?>
      <div class="empty-state"><i class="fa fa-users"></i><p>No students enrolled yet.</p></div>
      <?php else: ?>
      <div class="tab-toolbar" style="display:flex;align-items:center;justify-content:space-between;margin-bottom:12px;flex-wrap:wrap;gap:8px;">
        <div class="tab-toolbar-left" style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
          <span style="font-size:12px;color:#64748b;font-weight:600;"><i class="fa fa-table" style="color:#10b981;"></i> Consolidated Grade Book</span>
          <?php if(!$isReadOnly): ?>
          <button type="button" class="btn-ghost-sm" onclick="openFormulaModal()" style="border: 1.5px solid #10b981; color: #10b981; background: #fff; padding: 5px 12px; font-size: 11.5px; display: inline-flex; align-items: center; gap: 5px; border-radius: 8px; font-weight: 700; cursor: pointer; font-family: 'Inter', sans-serif; box-shadow: 0 1px 3px rgba(0,0,0,0.04);">
            <i class="fa fa-calculator"></i> Configure Grading Formula
          </button>
          <?php endif; ?>
        </div>
        <button class="btn-export" onclick="exportCSV('tableUnifiedRecord','class_record')"><i class="fa fa-download"></i> Export CSV</button>
      </div>

      <?php if($term === 'general'): ?>
      <div class="cr-table-wrap" style="margin-bottom: 24px;">
        <div class="cr-table-scroll">
          <table class="cr-table" id="tableUnifiedRecord">
            <thead>
              <tr>
                <th rowspan="2" class="col-no">#</th>
                <th rowspan="2" class="col-name" style="text-align:left;">Student Name</th>
                <th colspan="2" style="background:#eff6ff;color:#1d4ed8;border-bottom:2px solid #3b82f6;font-weight:700;">
                  MIDTERM (<?php echo $weights['midterm_weight'] ?? 40; ?>%)
                </th>
                <th colspan="2" style="background:#faf5ff;color:#6b21a8;border-bottom:2px solid #7c3aed;font-weight:700;">
                  FINAL TERM (<?php echo $weights['final_weight'] ?? 60; ?>%)
                </th>
                <th colspan="3" style="background:#fef3c7;color:#92400e;border-bottom:2px solid #fbbf24;font-weight:700;">
                  GENERAL SEMESTRAL GRADE
                </th>
              </tr>
              <tr>
                <th style="min-width:95px;background:#eff6ff;color:#1d4ed8;font-weight:700;">Midterm %</th>
                <th style="min-width:75px;background:#eff6ff;color:#1d4ed8;font-weight:700;">Trans.</th>
                <th style="min-width:95px;background:#faf5ff;color:#6b21a8;font-weight:700;">Final %</th>
                <th style="min-width:75px;background:#faf5ff;color:#6b21a8;font-weight:700;">Trans.</th>
                <th style="min-width:110px;background:#fef3c7;color:#92400e;font-weight:700;">General Grade%</th>
                <th style="min-width:75px;background:#fef3c7;color:#92400e;font-weight:700;">Trans.</th>
                <th style="min-width:90px;background:#fef3c7;color:#92400e;font-weight:700;">Remarks</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach($studentRows as $i => $s):
                $uc = $s['user_code'];
                $midG = $studentMidtermGrades[$uc]['final'] ?? null;
                $finG = $studentFinalGrades[$uc]['final'] ?? null;
                $genG = $studentOverallGrades[$uc] ?? null;
                [$genStatus, $genSClr, $genSBg] = gradeStatus($genG);
                $initials = (!empty($s['first_name']) || !empty($s['last_name']))
                  ? strtoupper(substr($s['first_name']?:$s['last_name'],0,1).substr($s['last_name']?:$s['first_name'],0,1))
                  : 'ST';
                $nameDisplay = trim($s['last_name'] . ($s['last_name'] !== '' && $s['first_name'] !== '' ? ', ' : '') . $s['first_name']);
                if ($nameDisplay === '') $nameDisplay = 'Student ' . ($i + 1);
              ?>
              <tr data-student="<?php echo htmlspecialchars($uc); ?>">
                <td style="color:#94a3b8;font-size:11px;"><?php echo $i+1; ?></td>
                <td class="col-name">
                  <div style="display:flex;align-items:center;gap:7px;">
                    <div style="width:26px;height:26px;border-radius:6px;background:linear-gradient(135deg,#1e293b,#0f172a);display:flex;align-items:center;justify-content:center;font-size:9px;font-weight:800;color:#fff;flex-shrink:0;"><?php echo $initials; ?></div>
                    <div>
                      <div style="font-size:12px;font-weight:700;color:#0f172a;"><?php echo htmlspecialchars($nameDisplay); ?></div>
                    </div>
                  </div>
                </td>
                <td class="grade-cell" style="background:#eff6ff;color:<?php echo $midG!==null&&$midG>=75?'#166534':'#991b1b'; ?>;font-weight:700;text-align:center;">
                  <?php echo $midG !== null ? $midG.'%' : '—'; ?>
                </td>
                <td style="background:#eff6ff;font-weight:700;color:#1e40af;text-align:center;">
                  <?php echo transmute($midG); ?>
                </td>
                <td class="grade-cell" style="background:#faf5ff;color:<?php echo $finG!==null&&$finG>=75?'#6b21a8':'#991b1b'; ?>;font-weight:700;text-align:center;">
                  <?php echo $finG !== null ? $finG.'%' : '—'; ?>
                </td>
                <td style="background:#faf5ff;font-weight:700;color:#6b21a8;text-align:center;">
                  <?php echo transmute($finG); ?>
                </td>
                <td class="grade-cell cell-overall-grade" style="background:#fef3c7;color:<?php echo $genG!==null&&$genG>=75?'#92400e':'#7f1d1d'; ?>;font-weight:800;font-size:13px;text-align:center;">
                  <?php echo $genG !== null ? $genG.'%' : '—'; ?>
                </td>
                <td class="cell-transmuted" style="background:#fef3c7;font-weight:800;color:#5b21b6;text-align:center;font-size:13px;"><?php echo transmute($genG); ?></td>
                <td style="background:#fef3c7;text-align:center;">
                  <span class="cell-remarks-badge" style="background:<?php echo $genSBg; ?>;color:<?php echo $genSClr; ?>;padding:3px 8px;border-radius:5px;font-size:11px;font-weight:700;">
                    <?php echo $genStatus; ?>
                  </span>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
      <?php else: ?>
      <div class="cr-table-wrap" style="margin-bottom: 24px;">
        <div class="cr-table-scroll">
          <table class="cr-table" id="tableUnifiedRecord">
            <thead>
              <tr>
                <th rowspan="2" class="col-no">#</th>
                <th rowspan="2" class="col-name" style="text-align:left;">Student Name</th>
                <th colspan="<?php echo count($termAttendanceCols) + 1; ?>" style="background:#eff6ff;color:#1d4ed8;border-bottom:2px solid #3b82f6;font-weight:700;">
                  <div style="display:inline-flex;align-items:center;justify-content:center;gap:6px;">
                    <span><i class="fa fa-calendar-check-o"></i> ATTENDANCE</span>
                  </div>
                </th>
                <th colspan="<?php echo count($termDeportmentCols) + 1; ?>" style="background:#f0f9ff;color:#0369a1;border-bottom:2px solid #0284c7;font-weight:700;">
                  <div style="display:inline-flex;align-items:center;justify-content:center;gap:6px;">
                    <span><i class="fa fa-smile-o"></i> DEPORTMENT</span>
                    <?php if(!$isReadOnly): ?>
                    <button type="button" class="btn-ghost-sm" style="border: 1.5px dashed #0284c7; color: #0284c7; background: #ffffff; width: 22px; height: 22px; padding: 0; font-size: 11px; border-radius: 50%; cursor: pointer; font-weight: 800; display: inline-flex; align-items: center; justify-content: center; box-shadow: 0 1px 3px rgba(0,0,0,0.06); transition: all .15s;" title="Add Deportment Column" onclick="quickAddDeportment(this)">
                      <i class="fa fa-plus"></i>
                    </button>
                    <?php endif; ?>
                  </div>
                </th>
                <th colspan="<?php echo count($termQuizCols) + 1; ?>" style="background:#f0fdf4;color:#15803d;border-bottom:2px solid #10b981;font-weight:700;">
                  <div style="display:inline-flex;align-items:center;justify-content:center;gap:6px;">
                    <span>QUIZ</span>
                    <?php if(!$isReadOnly): ?>
                    <button type="button" class="btn-ghost-sm" style="border: 1.5px dashed #10b981; color: #10b981; background: #ffffff; width: 22px; height: 22px; padding: 0; font-size: 11px; border-radius: 50%; cursor: pointer; font-weight: 800; display: inline-flex; align-items: center; justify-content: center; box-shadow: 0 1px 3px rgba(0,0,0,0.06); transition: all .15s;" title="Add Quiz Column" onclick="quickAddColumn('written', this)">
                      <i class="fa fa-plus"></i>
                    </button>
                    <?php endif; ?>
                  </div>
                </th>
                <th colspan="<?php echo count($termAssignCols) + 1; ?>" style="background:#fffbeb;color:#b45309;border-bottom:2px solid #f59e0b;font-weight:700;">
                  <div style="display:inline-flex;align-items:center;justify-content:center;gap:6px;">
                    <span>PERFORMANCE TASK</span>
                    <?php if(!$isReadOnly): ?>
                    <button type="button" class="btn-ghost-sm" style="border: 1.5px dashed #f59e0b; color: #f59e0b; background: #ffffff; width: 22px; height: 22px; padding: 0; font-size: 11px; border-radius: 50%; cursor: pointer; font-weight: 800; display: inline-flex; align-items: center; justify-content: center; box-shadow: 0 1px 3px rgba(0,0,0,0.06); transition: all .15s;" title="Add Performance Task Column" onclick="quickAddColumn('performance', this)">
                      <i class="fa fa-plus"></i>
                    </button>
                    <?php endif; ?>
                  </div>
                </th>
                <th colspan="<?php echo count($termExamCols) + 1; ?>" style="background:#faf5ff;color:#6b21a8;border-bottom:2px solid #7c3aed;font-weight:700;">
                  <div style="display:inline-flex;align-items:center;justify-content:center;gap:6px;">
                    <span>EXAM</span>
                    <?php if(!$isReadOnly): ?>
                    <button type="button" class="btn-ghost-sm" style="border: 1.5px dashed #7c3aed; color: #7c3aed; background: #ffffff; width: 22px; height: 22px; padding: 0; font-size: 11px; border-radius: 50%; cursor: pointer; font-weight: 800; display: inline-flex; align-items: center; justify-content: center; box-shadow: 0 1px 3px rgba(0,0,0,0.06); transition: all .15s;" title="Add Exam Column" onclick="quickAddColumn('exam', this)">
                      <i class="fa fa-plus"></i>
                    </button>
                    <?php endif; ?>
                  </div>
                </th>
                <!-- Dynamic Custom Component Group Headers -->
                <?php foreach($extraWeightsList as $ewIdx => $ew):
                    $cName = trim($ew['name'] ?? '');
                    if($cName === '') continue;
                    $cKey = strtolower(preg_replace('/[^a-zA-Z0-9_]/', '_', $cName));
                    $customCols = $colsByComp[$cKey] ?? ($colsByComp[$cName] ?? []);
                    $cTheme = $customColors[$ewIdx % count($customColors)];
                ?>
                <th colspan="<?php echo count($customCols) + 1; ?>" style="background:<?php echo $cTheme['bg']; ?>;color:<?php echo $cTheme['text']; ?>;border-bottom:2px solid <?php echo $cTheme['border']; ?>;font-weight:700;">
                  <div style="display:inline-flex;align-items:center;justify-content:center;gap:6px;">
                    <span><?php echo strtoupper(htmlspecialchars($cName)); ?> (<?php echo (int)($ew['pct'] ?? 0); ?>%)</span>
                    <?php if(!$isReadOnly): ?>
                    <button type="button" class="btn-ghost-sm" style="border: 1.5px dashed <?php echo $cTheme['btn']; ?>; color: <?php echo $cTheme['btn']; ?>; background: #ffffff; width: 22px; height: 22px; padding: 0; font-size: 11px; border-radius: 50%; cursor: pointer; font-weight: 800; display: inline-flex; align-items: center; justify-content: center; box-shadow: 0 1px 3px rgba(0,0,0,0.06); transition: all .15s;" title="Add <?php echo htmlspecialchars($cName); ?> Column" onclick="quickAddColumn('<?php echo addslashes($cKey); ?>', this, '<?php echo addslashes($cName); ?>')">
                      <i class="fa fa-plus"></i>
                    </button>
                    <?php endif; ?>
                  </div>
                </th>
                <?php endforeach; ?>
                <th colspan="<?php echo $term === 'midterm' ? 3 : 4; ?>" style="background:#fef3c7;color:#92400e;border-bottom:2px solid #fbbf24;font-weight:700;"><?php echo $term === 'midterm' ? 'Midterm Grades' : 'Final Grades'; ?></th>
              </tr>
              <tr>
                <!-- Attendance Header Columns -->
                <?php foreach($termAttendanceCols as $col): 
                   $displayTitle = trim($col['title'] ?? '');
                   $sessionDateStr = '';
                   $isOnlineSession = (empty($col['is_f2f']) && (!empty($col['session_id']) || ($col['cas_session_type'] ?? '') === 'online'));
                   if (!empty($col['session_id'])) {
                       $rawDate = !empty($col['session_started']) ? $col['session_started'] : (!empty($col['session_scheduled']) ? $col['session_scheduled'] : null);
                       if ($rawDate) {
                           $sessionDateStr = date('M d', strtotime($rawDate));
                       } elseif (!empty($displayTitle) && strtotime($displayTitle)) {
                           $sessionDateStr = date('M d', strtotime($displayTitle));
                       }
                       if (empty($displayTitle) || strtotime($displayTitle)) {
                           $displayTitle = $sessionDateStr ?: date('M d', strtotime($displayTitle ?: 'now'));
                           $subDate = '';
                       } else {
                           $subDate = $sessionDateStr;
                       }
                   } else {
                       if (!empty($displayTitle) && strtotime($displayTitle)) {
                           $displayTitle = date('M d', strtotime($displayTitle));
                       }
                       $subDate = '';
                   }
                ?>
                <th style="min-width:62px;text-align:center;background:#f8fafc;">
                  <div style="margin-bottom:3px;">
                    <?php if($isOnlineSession): ?>
                      <span style="display:inline-flex;align-items:center;gap:3px;padding:1px 5px;border-radius:4px;font-size:8.5px;font-weight:800;background:#e0f2fe;color:#0284c7;border:1px solid #bae6fd;" title="Online Class Attendance"><i class="fa fa-video-camera"></i> ONLINE</span>
                    <?php else: ?>
                      <span style="display:inline-flex;align-items:center;gap:3px;padding:1px 5px;border-radius:4px;font-size:8.5px;font-weight:800;background:#f0fdf4;color:#166534;border:1px solid #bbf7d0;" title="Face-to-Face Class Attendance"><i class="fa fa-users"></i> F2F</span>
                    <?php endif; ?>
                  </div>
                  <span style="font-weight:700;font-size:11.5px;color:#1e40af;"><?php echo htmlspecialchars(strtoupper($displayTitle)); ?></span>
                  <?php if(!empty($subDate) && strcasecmp(trim($displayTitle), trim($subDate)) !== 0): ?>
                    <span style="font-size:10px;font-weight:600;color:#64748b;display:block;"><?php echo strtoupper($subDate); ?></span>
                  <?php endif; ?>
                </th>
                <?php endforeach; ?>
                <th style="min-width:65px;background:#eff6ff;color:#1d4ed8;font-weight:700;">Att %</th>

                <!-- Deportment Header Columns -->
                <?php foreach($termDeportmentCols as $depIdx => $col): 
                   $colDate = !empty($col['created_at']) ? date('M d', strtotime($col['created_at'])) : '';
                   $rawTitle = trim($col['title'] ?? '');
                   $cleanTitle = preg_replace('/^deportment\s*/i', '', $rawTitle);
                   if ($cleanTitle === '' || strtolower($rawTitle) === 'deportment') {
                       $cleanTitle = ($depIdx + 1);
                   }
                ?>
                <th style="min-width:65px;background:#f0f9ff;">
                  <span style="font-weight:700;font-size:12px;color:#0369a1;"><?php echo htmlspecialchars($cleanTitle); ?></span><br>
                  <?php if($isReadOnly): ?>
                    <span style="font-size:11px;font-weight:700;color:#64748b;display:inline-block;margin:2px 0;">/ <?php echo (int)$col['max_score']; ?></span>
                  <?php else: ?>
                    <div style="display:inline-flex;align-items:center;justify-content:center;margin:2px 0;">
                      <input type="number" tabindex="-1" min="1" max="1000" 
                        value="<?php echo (int)$col['max_score']; ?>" 
                        style="width:38px;height:18px;font-size:10.5px;font-weight:700;color:#334155;background:#fff;border:1px solid #cbd5e1;border-radius:4px;text-align:center;padding:0;outline:none;" 
                        title="Adjust max score"
                        onchange="updateColMaxScore(<?php echo $col['id']; ?>, this.value)"
                        onkeydown="if(event.key==='Enter'){this.blur();}"
                        onclick="this.select()">
                    </div>
                  <?php endif; ?>
                  <?php if($colDate): ?>
                    <span style="font-size:10px;font-weight:600;color:#64748b;display:block;"><?php echo $colDate; ?></span>
                  <?php endif; ?>
                  <?php if(!$isReadOnly): ?>
                  <button type="button" tabindex="-1" class="btn-del-col" onclick="deleteCol(<?php echo $col['id']; ?>)" title="Delete"><i class="fa fa-times"></i></button>
                  <?php endif; ?>
                </th>
                <?php endforeach; ?>
                <th style="min-width:65px;background:#f0f9ff;color:#0369a1;font-weight:700;">Dep %</th>

                <!-- Quizzes Header Columns -->
                <?php foreach($termQuizCols as $qIdx => $col): 
                   $colDate = '';
                   if(!empty($col['quiz_id']) && !empty($col['quiz_created'])){
                       $colDate = date('M d', strtotime($col['quiz_created']));
                   } elseif(!empty($col['created_at'])){
                       $colDate = date('M d', strtotime($col['created_at']));
                   }
                   $rawTitle = trim($col['title'] ?? '');
                   $cleanTitle = preg_replace('/^quiz\s*/i', '', $rawTitle);
                   if ($cleanTitle === '' || strtolower($rawTitle) === 'quiz') {
                       $cleanTitle = ($qIdx + 1);
                   }
                ?>
                <th style="min-width:65px;background:#f9fbf9;">
                  <span style="font-weight:700;font-size:12px;color:#15803d;"><?php echo htmlspecialchars($cleanTitle); ?></span><br>
                  <?php if($isReadOnly): ?>
                    <span style="font-size:11px;font-weight:700;color:#64748b;display:inline-block;margin:2px 0;">/ <?php echo (int)$col['max_score']; ?></span>
                  <?php else: ?>
                    <div style="display:inline-flex;align-items:center;justify-content:center;margin:2px 0;">
                      <input type="number" tabindex="-1" min="1" max="1000" 
                        value="<?php echo (int)$col['max_score']; ?>" 
                        style="width:38px;height:18px;font-size:10.5px;font-weight:700;color:#334155;background:#fff;border:1px solid #cbd5e1;border-radius:4px;text-align:center;padding:0;outline:none;" 
                        title="Adjust max score"
                        onchange="updateColMaxScore(<?php echo $col['id']; ?>, this.value)"
                        onkeydown="if(event.key==='Enter'){this.blur();}"
                        onclick="this.select()">
                    </div>
                  <?php endif; ?>
                  <?php if($colDate): ?>
                    <span style="font-size:10px;font-weight:600;color:#64748b;display:block;"><?php echo $colDate; ?></span>
                  <?php endif; ?>
                  <?php if(!$isReadOnly): ?>
                  <button type="button" tabindex="-1" class="btn-del-col" onclick="deleteCol(<?php echo $col['id']; ?>)" title="Delete"><i class="fa fa-times"></i></button>
                  <?php endif; ?>
                </th>
                <?php endforeach; ?>
                <th style="min-width:65px;background:#f0fdf4;color:#15803d;font-weight:700;">Avg %</th>

                <!-- Performance Task Header Columns -->
                <?php foreach($termAssignCols as $aIdx => $col): 
                   $colDate = '';
                   if(!empty($col['assignment_id']) && !empty($col['assign_created'])){
                       $colDate = date('M d', strtotime($col['assign_created']));
                   } elseif(!empty($col['created_at'])){
                       $colDate = date('M d', strtotime($col['created_at']));
                   }
                   $rawTitle = trim($col['title'] ?? '');
                   $cleanTitle = preg_replace('/^(performance\s*task|assignment|pt)\s*/i', '', $rawTitle);
                   if ($cleanTitle === '' || strtolower($rawTitle) === 'performance task' || strtolower($rawTitle) === 'assignment') {
                       $cleanTitle = ($aIdx + 1);
                   }
                ?>
                <th style="min-width:65px;background:#fffdfa;">
                  <span style="font-weight:700;font-size:12px;color:#b45309;"><?php echo htmlspecialchars($cleanTitle); ?></span><br>
                  <?php if($isReadOnly): ?>
                    <span style="font-size:11px;font-weight:700;color:#64748b;display:inline-block;margin:2px 0;">/ <?php echo (int)$col['max_score']; ?></span>
                  <?php else: ?>
                    <div style="display:inline-flex;align-items:center;justify-content:center;margin:2px 0;">
                      <input type="number" tabindex="-1" min="1" max="1000" 
                        value="<?php echo (int)$col['max_score']; ?>" 
                        style="width:38px;height:18px;font-size:10.5px;font-weight:700;color:#334155;background:#fff;border:1px solid #cbd5e1;border-radius:4px;text-align:center;padding:0;outline:none;" 
                        title="Adjust max score"
                        onchange="updateColMaxScore(<?php echo $col['id']; ?>, this.value)"
                        onkeydown="if(event.key==='Enter'){this.blur();}"
                        onclick="this.select()">
                    </div>
                  <?php endif; ?>
                  <?php if($colDate): ?>
                    <span style="font-size:10px;font-weight:600;color:#64748b;display:block;"><?php echo $colDate; ?></span>
                  <?php endif; ?>
                  <?php if(!$isReadOnly): ?>
                  <button type="button" tabindex="-1" class="btn-del-col" onclick="deleteCol(<?php echo $col['id']; ?>)" title="Delete"><i class="fa fa-times"></i></button>
                  <?php endif; ?>
                </th>
                <?php endforeach; ?>
                <th style="min-width:65px;background:#fffdfa;color:#b45309;font-weight:700;">Avg %</th>

                <!-- Quarterly Exams Header Columns -->
                <?php foreach($termExamCols as $eIdx => $col): 
                   $colDate = '';
                   if(!empty($col['quiz_id']) && !empty($col['quiz_created'])){
                       $colDate = date('M d', strtotime($col['quiz_created']));
                   } elseif(!empty($col['assignment_id']) && !empty($col['assign_created'])){
                       $colDate = date('M d', strtotime($col['assign_created']));
                   } elseif(!empty($col['created_at'])){
                       $colDate = date('M d', strtotime($col['created_at']));
                   }
                   $rawTitle = trim($col['title'] ?? '');
                   $cleanTitle = preg_replace('/^exam\s*/i', '', $rawTitle);
                   if ($cleanTitle === '' || strtolower($rawTitle) === 'exam') {
                       $cleanTitle = ($eIdx + 1);
                   }
                ?>
                <th style="min-width:65px;background:#fdfbfe;">
                  <span style="font-weight:700;font-size:12px;color:#6b21a8;"><?php echo htmlspecialchars($cleanTitle); ?></span><br>
                  <?php if($isReadOnly): ?>
                    <span style="font-size:11px;font-weight:700;color:#64748b;display:inline-block;margin:2px 0;">/ <?php echo (int)$col['max_score']; ?></span>
                  <?php else: ?>
                    <div style="display:inline-flex;align-items:center;justify-content:center;margin:2px 0;">
                      <input type="number" tabindex="-1" min="1" max="1000" 
                        value="<?php echo (int)$col['max_score']; ?>" 
                        style="width:38px;height:18px;font-size:10.5px;font-weight:700;color:#334155;background:#fff;border:1px solid #cbd5e1;border-radius:4px;text-align:center;padding:0;outline:none;" 
                        title="Adjust max score"
                        onchange="updateColMaxScore(<?php echo $col['id']; ?>, this.value)"
                        onkeydown="if(event.key==='Enter'){this.blur();}"
                        onclick="this.select()">
                    </div>
                  <?php endif; ?>
                  <?php if($colDate): ?>
                    <span style="font-size:10px;font-weight:600;color:#64748b;display:block;"><?php echo $colDate; ?></span>
                  <?php endif; ?>
                  <?php if(!$isReadOnly): ?>
                  <button type="button" tabindex="-1" class="btn-del-col" onclick="deleteCol(<?php echo $col['id']; ?>)" title="Delete"><i class="fa fa-times"></i></button>
                  <?php endif; ?>
                </th>
                <?php endforeach; ?>
                <th style="min-width:65px;background:#fdfbfe;color:#6b21a8;font-weight:700;">Avg %</th>

                <!-- Dynamic Custom Component Subheaders -->
                <?php foreach($extraWeightsList as $ewIdx => $ew):
                    $cName = trim($ew['name'] ?? '');
                    if($cName === '') continue;
                    $cKey = strtolower(preg_replace('/[^a-zA-Z0-9_]/', '_', $cName));
                    $customCols = $colsByComp[$cKey] ?? ($colsByComp[$cName] ?? []);
                    $cTheme = $customColors[$ewIdx % count($customColors)];
                    foreach($customCols as $cIdx => $col):
                        $colDate = !empty($col['created_at']) ? date('M d', strtotime($col['created_at'])) : '';
                        $rawTitle = trim($col['title'] ?? '');
                        $cleanTitle = preg_replace('/^'.preg_quote($cName, '/').'\s*/i', '', $rawTitle);
                        if ($cleanTitle === '' || strtolower($rawTitle) === strtolower($cName)) {
                            $cleanTitle = ($cIdx + 1);
                        }
                ?>
                <th style="min-width:65px;background:#f8fafc;">
                  <span style="font-weight:700;font-size:12px;color:<?php echo $cTheme['text']; ?>;"><?php echo htmlspecialchars($cleanTitle); ?></span><br>
                  <?php if($isReadOnly): ?>
                    <span style="font-size:11px;font-weight:700;color:#64748b;display:inline-block;margin:2px 0;">/ <?php echo (int)$col['max_score']; ?></span>
                  <?php else: ?>
                    <div style="display:inline-flex;align-items:center;justify-content:center;margin:2px 0;">
                      <input type="number" tabindex="-1" min="1" max="1000" 
                        value="<?php echo (int)$col['max_score']; ?>" 
                        style="width:38px;height:18px;font-size:10.5px;font-weight:700;color:#334155;background:#fff;border:1px solid #cbd5e1;border-radius:4px;text-align:center;padding:0;outline:none;" 
                        title="Adjust max score"
                        onchange="updateColMaxScore(<?php echo $col['id']; ?>, this.value)"
                        onkeydown="if(event.key==='Enter'){this.blur();}"
                        onclick="this.select()">
                    </div>
                  <?php endif; ?>
                  <?php if($colDate): ?>
                    <span style="font-size:10px;font-weight:600;color:#64748b;display:block;"><?php echo $colDate; ?></span>
                  <?php endif; ?>
                  <?php if(!$isReadOnly): ?>
                  <button type="button" tabindex="-1" class="btn-del-col" onclick="deleteCol(<?php echo $col['id']; ?>)" title="Delete"><i class="fa fa-times"></i></button>
                  <?php endif; ?>
                </th>
                <?php endforeach; ?>
                <th style="min-width:65px;background:<?php echo $cTheme['bg']; ?>;color:<?php echo $cTheme['text']; ?>;font-weight:700;">Avg %</th>
                <?php endforeach; ?>

                <!-- Consolidated Grades Header Columns -->
                <th style="min-width:85px;background:#fef3c7;color:#92400e;font-weight:700;">Term Grade%</th>
                <?php if($term !== 'midterm'): ?>
                <th style="min-width:90px;background:#fef3c7;color:#92400e;font-weight:700;">Overall Grade%</th>
                <?php endif; ?>
                <th style="min-width:65px;background:#fef3c7;color:#92400e;font-weight:700;">Trans.</th>
                <th style="min-width:80px;background:#fef3c7;color:#92400e;font-weight:700;">Remarks</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach($studentRows as $i => $s):
                $uc = $s['user_code'];
                $g  = $studentGrades[$uc];
                $overallGrade = $studentOverallGrades[$uc];
                [$overallStatus,$overallSClr,$overallSBg] = gradeStatus($overallGrade);
                $initials = (!empty($s['first_name']) || !empty($s['last_name']))
                  ? strtoupper(substr($s['first_name']?:$s['last_name'],0,1).substr($s['last_name']?:$s['first_name'],0,1))
                  : 'ST';
                $nameDisplay = trim($s['last_name'] . ($s['last_name'] !== '' && $s['first_name'] !== '' ? ', ' : '') . $s['first_name']);
                if ($nameDisplay === '') $nameDisplay = 'Student ' . ($i + 1);
              ?>
              <tr data-student="<?php echo htmlspecialchars($uc); ?>">
                <td style="color:#94a3b8;font-size:11px;"><?php echo $i+1; ?></td>
                <td class="col-name">
                  <div style="display:flex;align-items:center;gap:7px;">
                    <div style="width:26px;height:26px;border-radius:6px;background:linear-gradient(135deg,#1e293b,#0f172a);display:flex;align-items:center;justify-content:center;font-size:9px;font-weight:800;color:#fff;flex-shrink:0;"><?php echo $initials; ?></div>
                    <div>
                      <div style="font-size:12px;font-weight:700;color:#0f172a;"><?php echo htmlspecialchars($nameDisplay); ?></div>
                    </div>
                  </div>
                </td>

                <!-- Attendance Values -->
                <?php 
                $attTotalEarned = 0;
                $attTotalMax = 0;
                foreach($termAttendanceCols as $col) {
                    $attTotalMax += floatval($col['max_score'] ?: 2.00);
                }
                foreach($termAttendanceCols as $col):
                  $colId = $col['id'];
                  $sc = $scores[$colId][$uc] ?? '';
                  $maxScore = floatval($col['max_score'] ?: 2.00);
                  $hasScore = ($sc !== '' && $sc !== null);
                  $scVal = $hasScore ? floatval($sc) : 0.00;
                  $sessionId = intval($col['attendance_session_id'] ?: ($col['session_id'] ?? 0));
                  $recStatus = $attStatuses[$sessionId][$uc] ?? '';
                  if ($hasScore) {
                      $attTotalEarned += $scVal;
                  } elseif ($recStatus === 'present' || $recStatus === 'excused') {
                      $attTotalEarned += 2.00;
                  } elseif ($recStatus === 'late') {
                      $attTotalEarned += 1.00;
                  }
                  $pct = ($maxScore > 0) ? ($scVal / $maxScore) * 100 : 0;
                ?>
                <td style="text-align:center;padding:4px 6px;">
                  <?php if($isReadOnly): ?>
                    <?php if($recStatus === 'excused'): ?>
                      <span class="btn-att-icon excused" style="cursor:default;pointer-events:none;" title="Excused (2 pts)"><i class="fa fa-shield"></i></span>
                    <?php elseif($recStatus === 'late' || ($hasScore && $scVal >= 0.5 && $scVal < 1.5)): ?>
                      <span class="btn-att-icon late" style="cursor:default;pointer-events:none;" title="Late (1 pt)"><i class="fa fa-clock-o"></i></span>
                    <?php elseif($recStatus === 'present' || ($hasScore && $scVal >= 1.5)): ?>
                      <span class="btn-att-icon present" style="cursor:default;pointer-events:none;" title="Present (2 pts)"><i class="fa fa-check"></i></span>
                    <?php else: ?>
                      <span class="btn-att-icon absent" style="cursor:default;pointer-events:none;" title="Absent (0 pts)"><i class="fa fa-times"></i></span>
                    <?php endif; ?>
                  <?php else: ?>
                    <?php if($recStatus === 'excused'): ?>
                      <button type="button" tabindex="-1" class="btn-att-icon excused" onclick="cycleAttendanceScore(<?php echo $colId; ?>,'<?php echo addslashes($uc); ?>', 0.00, 'absent', this)" title="Excused (2 pts) — Click to mark Absent">
                        <i class="fa fa-shield"></i>
                      </button>
                    <?php elseif($recStatus === 'late' || ($hasScore && $scVal >= 0.5 && $scVal < 1.5)): ?>
                      <button type="button" tabindex="-1" class="btn-att-icon late" onclick="cycleAttendanceScore(<?php echo $colId; ?>,'<?php echo addslashes($uc); ?>', 0.00, 'absent', this)" title="Late (1 pt) — Click to mark Absent">
                        <i class="fa fa-clock-o"></i>
                      </button>
                    <?php elseif($recStatus === 'present' || ($hasScore && $scVal >= 1.5)): ?>
                      <button type="button" tabindex="-1" class="btn-att-icon present" onclick="cycleAttendanceScore(<?php echo $colId; ?>,'<?php echo addslashes($uc); ?>', 1.00, 'late', this)" title="Present (2 pts) — Click to mark Late">
                        <i class="fa fa-check"></i>
                      </button>
                    <?php else: ?>
                      <button type="button" tabindex="-1" class="btn-att-icon absent" onclick="cycleAttendanceScore(<?php echo $colId; ?>,'<?php echo addslashes($uc); ?>', 2.00, 'present', this)" title="Absent (0 pts) — Click to mark Present">
                        <i class="fa fa-times"></i>
                      </button>
                    <?php endif; ?>
                  <?php endif; ?>
                </td>
                <?php endforeach; ?>
                <td class="grade-cell cell-att-pct <?php echo ($attTotalMax > 0 && ($attTotalEarned/$attTotalMax)>=0.75) ? 'grade-pass' : 'grade-fail'; ?>" style="background:#eff6ff;color:#1d4ed8;font-weight:800;">
                  <?php echo $attTotalMax > 0 ? round(($attTotalEarned / $attTotalMax) * 100, 1) . '%' : '—'; ?>
                </td>

                <!-- Deportment Values (Graded Score Input) -->
                <?php foreach($termDeportmentCols as $col):
                  $sc = $scores[$col['id']][$uc] ?? '';
                ?>
                <td>
                  <?php if($isReadOnly): ?>
                    <span style="display:inline-block;font-size:12px;font-weight:600;color:<?php echo $sc !== '' ? '#0f172a' : '#94a3b8'; ?>;"><?php echo $sc !== '' ? htmlspecialchars($sc) : '—'; ?></span>
                  <?php else: ?>
                    <input type="number" class="score-input" min="0" max="<?php echo $col['max_score']; ?>"
                      value="<?php echo $sc !== '' ? htmlspecialchars($sc) : ''; ?>"
                      placeholder="—"
                      data-col-id="<?php echo $col['id']; ?>"
                      data-student="<?php echo htmlspecialchars($uc); ?>"
                      onclick="this.select()"
                      onfocus="this.select()"
                      onchange="saveScore(<?php echo $col['id']; ?>,'<?php echo addslashes($uc); ?>',this.value, this)">
                  <?php endif; ?>
                </td>
                <?php endforeach; ?>
                <td class="grade-cell cell-dep-pct <?php echo $g['components']['deportment']!==null&&$g['components']['deportment']>=75?'grade-pass':'grade-fail'; ?>" style="background:#f0f9ff;color:#0369a1;font-weight:800;">
                  <?php echo $g['components']['deportment'] !== null ? $g['components']['deportment'] . '%' : '—'; ?>
                </td>

                <!-- Quiz Values -->
                <?php foreach($termQuizCols as $col):
                  $sc = $scores[$col['id']][$uc] ?? '';
                ?>
                <td>
                  <?php if(!empty($col['quiz_id'])): ?>
                    <?php if($sc !== ''): ?>
                      <span style="display:inline-block;padding:3px 7px;background:#ede9fe;color:#5b21b6;border-radius:6px;font-size:12px;font-weight:700;" title="Auto-synced"><?php echo htmlspecialchars($sc); ?></span>
                    <?php else: ?>
                      <span style="color:#cbd5e1;font-size:12px;">—</span>
                    <?php endif; ?>
                  <?php elseif($isReadOnly): ?>
                    <span style="display:inline-block;font-size:12px;font-weight:600;color:<?php echo $sc !== '' ? '#0f172a' : '#94a3b8'; ?>;"><?php echo $sc !== '' ? htmlspecialchars($sc) : '—'; ?></span>
                  <?php else: ?>
                    <input type="number" class="score-input" min="0" max="<?php echo $col['max_score']; ?>"
                      value="<?php echo $sc !== '' ? htmlspecialchars($sc) : ''; ?>"
                      placeholder="—"
                      data-col-id="<?php echo $col['id']; ?>"
                      data-student="<?php echo htmlspecialchars($uc); ?>"
                      onclick="this.select()"
                      onfocus="this.select()"
                      onchange="saveScore(<?php echo $col['id']; ?>,'<?php echo addslashes($uc); ?>',this.value, this)">
                  <?php endif; ?>
                </td>
                <?php endforeach; ?>
                <td class="grade-cell cell-quiz-pct <?php echo $g['components']['written']!==null&&$g['components']['written']>=75?'grade-pass':'grade-fail'; ?>" style="background:#f9fbf9;">
                  <?php echo $g['components']['written'] !== null ? $g['components']['written'].'%' : '—'; ?>
                </td>

                <!-- Assignment Values -->
                <?php foreach($termAssignCols as $col):
                  $sc = $scores[$col['id']][$uc] ?? '';
                ?>
                <td>
                  <?php if(!empty($col['assignment_id'])): ?>
                    <?php if($sc !== ''): ?>
                      <span style="display:inline-block;padding:3px 7px;background:#fef3c7;color:#d97706;border-radius:6px;font-size:12px;font-weight:700;" title="Auto-synced"><?php echo htmlspecialchars($sc); ?></span>
                    <?php else: ?>
                      <span style="color:#cbd5e1;font-size:12px;">—</span>
                    <?php endif; ?>
                  <?php elseif($isReadOnly): ?>
                    <span style="display:inline-block;font-size:12px;font-weight:600;color:<?php echo $sc !== '' ? '#0f172a' : '#94a3b8'; ?>;"><?php echo $sc !== '' ? htmlspecialchars($sc) : '—'; ?></span>
                  <?php else: ?>
                    <input type="number" class="score-input" min="0" max="<?php echo $col['max_score']; ?>"
                      value="<?php echo $sc !== '' ? htmlspecialchars($sc) : ''; ?>"
                      placeholder="—"
                      data-col-id="<?php echo $col['id']; ?>"
                      data-student="<?php echo htmlspecialchars($uc); ?>"
                      onclick="this.select()"
                      onfocus="this.select()"
                      onchange="saveScore(<?php echo $col['id']; ?>,'<?php echo addslashes($uc); ?>',this.value, this)">
                  <?php endif; ?>
                </td>
                <?php endforeach; ?>
                <td class="grade-cell cell-perf-pct <?php echo $g['components']['performance']!==null&&$g['components']['performance']>=75?'grade-pass':'grade-fail'; ?>" style="background:#fffdfa;">
                  <?php echo $g['components']['performance'] !== null ? $g['components']['performance'].'%' : '—'; ?>
                </td>

                <!-- Quarterly Exam Values -->
                <?php foreach($termExamCols as $col):
                  $sc = $scores[$col['id']][$uc] ?? '';
                ?>
                <td>
                  <?php if(!empty($col['quiz_id'])): ?>
                    <?php if($sc !== ''): ?>
                      <span style="display:inline-block;padding:3px 7px;background:#f3e8ff;color:#7e22ce;border-radius:6px;font-size:12px;font-weight:700;" title="Auto-synced"><?php echo htmlspecialchars($sc); ?></span>
                    <?php else: ?>
                      <span style="color:#cbd5e1;font-size:12px;">—</span>
                    <?php endif; ?>
                  <?php elseif(!empty($col['assignment_id'])): ?>
                    <?php if($sc !== ''): ?>
                      <span style="display:inline-block;padding:3px 7px;background:#fef3c7;color:#d97706;border-radius:6px;font-size:12px;font-weight:700;" title="Auto-synced"><?php echo htmlspecialchars($sc); ?></span>
                    <?php else: ?>
                      <span style="color:#cbd5e1;font-size:12px;">—</span>
                    <?php endif; ?>
                  <?php elseif($isReadOnly): ?>
                    <span style="display:inline-block;font-size:12px;font-weight:600;color:<?php echo $sc !== '' ? '#0f172a' : '#94a3b8'; ?>;"><?php echo $sc !== '' ? htmlspecialchars($sc) : '—'; ?></span>
                  <?php else: ?>
                    <input type="number" class="score-input" min="0" max="<?php echo $col['max_score']; ?>"
                      value="<?php echo $sc !== '' ? htmlspecialchars($sc) : ''; ?>"
                      placeholder="—"
                      data-col-id="<?php echo $col['id']; ?>"
                      data-student="<?php echo htmlspecialchars($uc); ?>"
                      onclick="this.select()"
                      onfocus="this.select()"
                      onchange="saveScore(<?php echo $col['id']; ?>,'<?php echo addslashes($uc); ?>',this.value, this)">
                  <?php endif; ?>
                </td>
                <?php endforeach; ?>
                <td class="grade-cell cell-exam-pct <?php echo $g['components']['exam']!==null&&$g['components']['exam']>=75?'grade-pass':'grade-fail'; ?>" style="background:#fdfbfe;">
                  <?php echo $g['components']['exam'] !== null ? $g['components']['exam'].'%' : '—'; ?>
                </td>

                <!-- Dynamic Custom Component Student Values -->
                <?php foreach($extraWeightsList as $ewIdx => $ew):
                    $cName = trim($ew['name'] ?? '');
                    if($cName === '') continue;
                    $cKey = strtolower(preg_replace('/[^a-zA-Z0-9_]/', '_', $cName));
                    $customCols = $colsByComp[$cKey] ?? ($colsByComp[$cName] ?? []);
                    $cTheme = $customColors[$ewIdx % count($customColors)];
                    foreach($customCols as $col):
                        $sc = $scores[$col['id']][$uc] ?? '';
                ?>
                <td>
                  <?php if($isReadOnly): ?>
                    <span style="display:inline-block;font-size:12px;font-weight:600;color:<?php echo $sc !== '' ? '#0f172a' : '#94a3b8'; ?>;"><?php echo $sc !== '' ? htmlspecialchars($sc) : '—'; ?></span>
                  <?php else: ?>
                    <input type="number" class="score-input" min="0" max="<?php echo $col['max_score']; ?>"
                      value="<?php echo $sc !== '' ? htmlspecialchars($sc) : ''; ?>"
                      placeholder="—"
                      data-col-id="<?php echo $col['id']; ?>"
                      data-student="<?php echo htmlspecialchars($uc); ?>"
                      onclick="this.select()"
                      onfocus="this.select()"
                      onchange="saveScore(<?php echo $col['id']; ?>,'<?php echo addslashes($uc); ?>',this.value, this)">
                  <?php endif; ?>
                </td>
                <?php endforeach; ?>
                <?php 
                  $customCompVal = $g['components'][$cKey] ?? ($g['components'][$cName] ?? null);
                ?>
                <td class="grade-cell cell-custom-pct-<?php echo $cKey; ?> <?php echo $customCompVal!==null&&$customCompVal>=75?'grade-pass':'grade-fail'; ?>" style="background:<?php echo $cTheme['bg']; ?>;color:<?php echo $cTheme['text']; ?>;font-weight:700;">
                  <?php echo $customCompVal !== null ? $customCompVal.'%' : '—'; ?>
                </td>
                <?php endforeach; ?>

                <!-- Final Consolidated Values -->
                <td class="grade-cell cell-term-grade" style="color:<?php echo $g['final']!==null&&$g['final']>=75?'#166534':'#991b1b'; ?>;">
                  <?php echo $g['final'] !== null ? $g['final'].'%' : '—'; ?>
                </td>
                <?php if($term !== 'midterm'): ?>
                <td class="grade-cell cell-overall-grade" style="background:#fef3c7;color:<?php echo $overallGrade!==null&&$overallGrade>=75?'#92400e':'#7f1d1d'; ?>;">
                  <?php echo $overallGrade !== null ? $overallGrade.'%' : '—'; ?>
                </td>
                <?php endif; ?>
                <td class="cell-transmuted" style="font-weight:700;color:#5b21b6;"><?php echo transmute($term === 'midterm' ? $g['final'] : $overallGrade); ?></td>
                <td>
                  <?php
                    $displayGrade = ($term === 'midterm') ? $g['final'] : $overallGrade;
                    [$termStatus, $termSClr, $termSBg] = gradeStatus($displayGrade);
                  ?>
                  <span class="cell-remarks-badge" style="background:<?php echo $termSBg; ?>;color:<?php echo $termSClr; ?>;padding:2px 7px;border-radius:5px;font-size:10px;font-weight:700;">
                    <?php echo $termStatus; ?>
                  </span>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
      <?php endif; ?>
      <?php endif; ?>

    </div><!-- /tab-record -->


    <!-- ===== TAB 2: ATTENDANCE ===== -->
    <div class="tab-panel" id="tab-attendance">
      <!-- Section 1: Attendance Table -->
      <div class="cr-section-title">
        <span><i class="fa fa-calendar-check-o" style="color:#10b981;"></i> Attendance Record (<?php echo $weights['attendance_pct'] ?? 10; ?>%)</span>
        <?php if(!$isReadOnly): ?>
        <button type="button" class="btn-add-col" style="border-color:#10b981;color:#10b981;" onclick="openModal('addF2FModal')">
          <i class="fa fa-plus"></i> Add Attendance Session
        </button>
        <?php endif; ?>
      </div>
      <?php if(empty($termAttendanceCols)): ?>
      <div class="empty-state"><i class="fa fa-calendar-times-o"></i><p>No attendance sessions recorded yet for this term.</p></div>
      <?php else: ?>
      <div class="cr-table-wrap" style="margin-bottom: 24px;">
        <div class="cr-table-scroll">
          <table class="cr-table" id="tableAttendance">
            <thead>
              <tr>
                <th class="col-no">#</th>
                <th class="col-name" style="text-align:left;">Student Name</th>
                <?php foreach($termAttendanceCols as $col): 
                   $rawDate = !empty($col['attendance_date']) ? $col['attendance_date'] : (!empty($col['created_at']) ? $col['created_at'] : null);
                   $displayTitle = trim($col['title'] ?? '');
                   $colDate = '';
                   if ($rawDate) {
                       $colDate = date('M d', strtotime($rawDate));
                   }
                   if (empty($displayTitle) || strtotime($displayTitle)) {
                       $displayTitle = $colDate ?: date('M d', strtotime($displayTitle ?: 'now'));
                       $colDate = '';
                   }
                ?>
                <th style="min-width:90px;">
                  <span style="display:inline-flex;align-items:center;gap:2px;background:#dcfce7;color:#15803d;padding:1px 5px;border-radius:4px;font-size:9px;font-weight:700;">SESSION (2 pts)</span><br>
                  <span style="font-weight:700;"><?php echo htmlspecialchars(strtoupper($displayTitle)); ?></span>
                  <?php if($colDate && strcasecmp(trim($displayTitle), trim($colDate)) !== 0): ?>
                    <span style="font-size:10px;font-weight:600;color:#64748b;display:block;"><?php echo strtoupper($colDate); ?></span>
                  <?php endif; ?>
                </th>
                <?php endforeach; ?>
                <th style="min-width:70px;">Earned Pts</th>
                <th style="min-width:65px;">Att %</th>
              </tr>
            </thead>
            <tbody>
              <?php 
              $termAttMaxTotal = count($termAttendanceCols) * 2.0;
              foreach($studentRows as $i => $s):
                $uc = $s['user_code'];
                $earnedPoints = 0;
                foreach($termAttendanceCols as $col) {
                  $sc = $scores[$col['id']][$uc] ?? null;
                  $sessionId = intval($col['attendance_session_id'] ?: ($col['session_id'] ?? 0));
                  $recStatus = $attStatuses[$sessionId][$uc] ?? '';
                  if($sc !== null && $sc !== '') {
                      $earnedPoints += floatval($sc);
                  } elseif ($recStatus === 'present' || $recStatus === 'excused') {
                      $earnedPoints += 2.00;
                  } elseif ($recStatus === 'late') {
                      $earnedPoints += 1.00;
                  }
                }
                $attPct = ($termAttMaxTotal > 0) ? round(($earnedPoints / $termAttMaxTotal) * 100, 1) : null;
                $initials = (!empty($s['first_name']) || !empty($s['last_name']))
                  ? strtoupper(substr($s['first_name']?:$s['last_name'],0,1).substr($s['last_name']?:$s['first_name'],0,1))
                  : 'ST';
                $nameDisplay = trim($s['last_name'] . ($s['last_name'] !== '' && $s['first_name'] !== '' ? ', ' : '') . $s['first_name']);
                if ($nameDisplay === '') $nameDisplay = 'Student ' . ($i + 1);
              ?>
              <tr>
                <td style="color:#94a3b8;font-size:11px;"><?php echo $i+1; ?></td>
                <td class="col-name">
                  <div style="display:flex;align-items:center;gap:7px;">
                    <div style="width:26px;height:26px;border-radius:6px;background:linear-gradient(135deg,#10b981,#059669);display:flex;align-items:center;justify-content:center;font-size:9px;font-weight:800;color:#fff;flex-shrink:0;"><?php echo $initials; ?></div>
                    <div>
                      <div style="font-size:12px;font-weight:700;color:#0f172a;"><?php echo htmlspecialchars($nameDisplay); ?></div>
                    </div>
                  </div>
                </td>
                <?php foreach($termAttendanceCols as $col): ?>
                <?php 
                  $colId = $col['id'];
                  $sc = $scores[$colId][$uc] ?? null; 
                  $scVal = ($sc !== null) ? floatval($sc) : 0.00;
                  $hasScore = ($sc !== null && $sc !== '');
                  $sessionId = intval($col['attendance_session_id'] ?: ($col['session_id'] ?? 0));
                  $recStatus = $attStatuses[$sessionId][$uc] ?? '';
                ?>
                <td style="text-align:center;padding:4px 6px;">
                  <?php if($isReadOnly): ?>
                    <?php if($recStatus === 'excused'): ?>
                      <span class="btn-att-icon excused" style="cursor:default;pointer-events:none;" title="Excused (2 pts)"><i class="fa fa-shield"></i></span>
                    <?php elseif($recStatus === 'late' || ($hasScore && $scVal >= 0.5 && $scVal < 1.5)): ?>
                      <span class="btn-att-icon late" style="cursor:default;pointer-events:none;" title="Late (1 pt)"><i class="fa fa-clock-o"></i></span>
                    <?php elseif($recStatus === 'present' || ($hasScore && $scVal >= 1.5)): ?>
                      <span class="btn-att-icon present" style="cursor:default;pointer-events:none;" title="Present (2 pts)"><i class="fa fa-check"></i></span>
                    <?php else: ?>
                      <span class="btn-att-icon absent" style="cursor:default;pointer-events:none;" title="Absent (0 pts)"><i class="fa fa-times"></i></span>
                    <?php endif; ?>
                  <?php else: ?>
                    <?php if($recStatus === 'excused'): ?>
                      <button type="button" tabindex="-1" class="btn-att-icon excused" onclick="cycleAttendanceScore(<?php echo $colId; ?>,'<?php echo addslashes($uc); ?>', 0.00, 'absent', this)" title="Excused (2 pts) — Click to mark Absent">
                        <i class="fa fa-shield"></i>
                      </button>
                    <?php elseif($recStatus === 'late' || ($hasScore && $scVal >= 0.5 && $scVal < 1.5)): ?>
                      <button type="button" tabindex="-1" class="btn-att-icon late" onclick="cycleAttendanceScore(<?php echo $colId; ?>,'<?php echo addslashes($uc); ?>', 0.00, 'absent', this)" title="Late (1 pt) — Click to mark Absent">
                        <i class="fa fa-clock-o"></i>
                      </button>
                    <?php elseif($recStatus === 'present' || ($hasScore && $scVal >= 1.5)): ?>
                      <button type="button" tabindex="-1" class="btn-att-icon present" onclick="cycleAttendanceScore(<?php echo $colId; ?>,'<?php echo addslashes($uc); ?>', 1.00, 'late', this)" title="Present (2 pts) — Click to mark Late">
                        <i class="fa fa-check"></i>
                      </button>
                    <?php else: ?>
                      <button type="button" tabindex="-1" class="btn-att-icon absent" onclick="cycleAttendanceScore(<?php echo $colId; ?>,'<?php echo addslashes($uc); ?>', 2.00, 'present', this)" title="Absent (0 pts) — Click to mark Present">
                        <i class="fa fa-times"></i>
                      </button>
                    <?php endif; ?>
                  <?php endif; ?>
                </td>
                <?php endforeach; ?>
                <td style="font-weight:700;color:#0f172a;"><?php echo $earnedPoints; ?> / <?php echo $termAttMaxTotal; ?></td>
                <td class="<?php echo ($attPct !== null && $attPct >= 75) ? 'att-pct-high' : 'att-pct-low'; ?>" style="font-weight:800;">
                  <?php echo $attPct !== null ? $attPct.'%' : '—'; ?>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
      <?php endif; ?>

    </div><!-- /tab-attendance -->


    <!-- ===== TAB 3: QUIZ SCORES ===== -->
    <div class="tab-panel" id="tab-quizzes">

      <!-- KPI -->
      <div class="kpi-row kpi-row-4">
        <div class="kpi-card"><strong style="color:#10b981;"><?php echo $totalQuizzes; ?></strong><span>Total Quizzes</span></div>
        <div class="kpi-card"><strong style="color:#1d4ed8;"><?php echo $avgQuizPct !== null ? $avgQuizPct.'%' : '—'; ?></strong><span>Class Avg Score</span></div>
        <div class="kpi-card"><strong style="color:#166534;"><?php
          $quizPassing = 0;
          foreach($studentRows as $s) {
            $pcts = [];
            foreach($quizList as $qz) {
              $sub = $quizScores[$qz['id']][$s['user_code']] ?? null;
              if($sub && $sub['total_points'] > 0) $pcts[] = $sub['score']/$sub['total_points']*100;
            }
            if(count($pcts) && round(array_sum($pcts)/count($pcts),1) >= 75) $quizPassing++;
          }
          echo $quizPassing;
        ?></strong><span>Students ≥75%</span></div>
        <div class="kpi-card"><strong style="color:#991b1b;"><?php
          $quizFailing = 0;
          foreach($studentRows as $s) {
            $pcts = [];
            foreach($quizList as $qz) {
              $sub = $quizScores[$qz['id']][$s['user_code']] ?? null;
              if($sub && $sub['total_points'] > 0) $pcts[] = $sub['score']/$sub['total_points']*100;
            }
            if(count($pcts) && round(array_sum($pcts)/count($pcts),1) < 75) $quizFailing++;
          }
          echo $quizFailing;
        ?></strong><span>Students &lt;75%</span></div>
      </div>

      <div class="tab-toolbar">
        <div class="tab-toolbar-left">
          <span style="font-size:12px;color:#64748b;font-weight:600;"><i class="fa fa-pencil-square-o" style="color:#10b981;"></i> Quiz Performance</span>
          <span style="font-size:11px;color:#94a3b8;">Green ≥75% &bull; Red &lt;75% &bull; Gray = not submitted</span>
        </div>
        <button class="btn-export" onclick="exportCSV('tableQuizzes','quiz_scores')"><i class="fa fa-download"></i> Export CSV</button>
      </div>

      <?php if(empty($quizList)): ?>
      <div class="empty-state"><i class="fa fa-pencil-square-o"></i><p>No quizzes found for this class.</p></div>
      <?php else: ?>
      <div class="cr-table-wrap">
        <div class="cr-table-scroll">
          <table class="cr-table" id="tableQuizzes">
            <thead>
              <tr>
                <th class="col-no">#</th>
                <th class="col-name" style="text-align:left;">Student Name</th>
                <?php foreach($quizList as $qz): ?>
                <th style="min-width:90px;">
                  <?php echo htmlspecialchars($qz['title']); ?><br>
                  <?php if($qz['due_date']): ?>
                  <span style="font-weight:400;color:#94a3b8;font-size:9px;"><?php echo date('M d', strtotime($qz['due_date'])); ?></span>
                  <?php endif; ?>
                </th>
                <?php endforeach; ?>
                <th style="min-width:65px;">Avg %</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach($studentRows as $i => $s):
                $uc = $s['user_code'];
                $pcts = [];
                foreach($quizList as $qz) {
                  $sub = $quizScores[$qz['id']][$uc] ?? null;
                  if($sub && $sub['total_points'] > 0) $pcts[] = $sub['score']/$sub['total_points']*100;
                }
                $avgPct = count($pcts) ? round(array_sum($pcts)/count($pcts),1) : null;
                $initials = (!empty($s['first_name']) || !empty($s['last_name']))
                  ? strtoupper(substr($s['first_name']?:$s['last_name'],0,1).substr($s['last_name']?:$s['first_name'],0,1))
                  : 'ST';
                $nameDisplay = trim($s['last_name'] . ($s['last_name'] !== '' && $s['first_name'] !== '' ? ', ' : '') . $s['first_name']);
                if ($nameDisplay === '') $nameDisplay = 'Student ' . ($i + 1);
              ?>
              <tr>
                <td style="color:#94a3b8;font-size:11px;"><?php echo $i+1; ?></td>
                <td class="col-name">
                  <div style="display:flex;align-items:center;gap:7px;">
                    <div style="width:26px;height:26px;border-radius:6px;background:linear-gradient(135deg,#10b981,#059669);display:flex;align-items:center;justify-content:center;font-size:9px;font-weight:800;color:#fff;flex-shrink:0;"><?php echo $initials; ?></div>
                    <div>
                      <div style="font-size:12px;font-weight:700;color:#0f172a;"><?php echo htmlspecialchars($nameDisplay); ?></div>
                    </div>
                  </div>
                </td>
                <?php foreach($quizList as $qz):
                  // Bug 3 fix: reset variables each iteration so a student with no
                  // submission doesn't accidentally inherit the previous quiz's values.
                  $sub = null; $pct = null; $cls = null; $display = null;
                  $sub = $quizScores[$qz['id']][$uc] ?? null;
                  if($sub) {
                    $pct = $sub['total_points'] > 0 ? round($sub['score']/$sub['total_points']*100,1) : 0;
                    $cls = $pct >= 75 ? 'score-high' : 'score-low';
                    $display = $sub['score'].'/'.$sub['total_points'];
                  }
                ?>
                <td class="<?php echo $sub ? $cls : 'score-none'; ?>">
                  <?php if($sub): ?>
                    <?php echo $display; ?><br>
                    <span style="font-size:10px;">(<?php echo $pct; ?>%)</span>
                  <?php else: ?>
                    —
                  <?php endif; ?>
                </td>
                <?php endforeach; ?>
                <td class="grade-cell <?php echo $avgPct !== null ? ($avgPct >= 75 ? 'grade-pass' : 'grade-fail') : ''; ?>">
                  <?php echo $avgPct !== null ? $avgPct.'%' : '—'; ?>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
      <?php endif; ?>

    </div><!-- /tab-quizzes -->


    <!-- ===== TAB 4: ASSIGNMENT SCORES ===== -->
    <div class="tab-panel" id="tab-assignments">

      <!-- KPI -->
      <div class="kpi-row kpi-row-4">
        <div class="kpi-card"><strong style="color:#10b981;"><?php echo $totalAssignments; ?></strong><span>Total Assignments</span></div>
        <div class="kpi-card"><strong style="color:#1d4ed8;"><?php echo $avgAssignPct !== null ? $avgAssignPct.'%' : '—'; ?></strong><span>Class Avg Score</span></div>
        <div class="kpi-card"><strong style="color:#166534;"><?php
          $assignPassing = 0;
          foreach($studentRows as $s) {
            $pcts = [];
            foreach($assignList as $as) {
              $grade = $assignScores[$as['id']][$s['user_code']] ?? null;
              if($grade !== null && $as['points'] > 0) $pcts[] = $grade/$as['points']*100;
            }
            if(count($pcts) && round(array_sum($pcts)/count($pcts),1) >= 75) $assignPassing++;
          }
          echo $assignPassing;
        ?></strong><span>Students ≥75%</span></div>
        <div class="kpi-card"><strong style="color:#991b1b;"><?php
          $assignFailing = 0;
          foreach($studentRows as $s) {
            $pcts = [];
            foreach($assignList as $as) {
              $grade = $assignScores[$as['id']][$s['user_code']] ?? null;
              if($grade !== null && $as['points'] > 0) $pcts[] = $grade/$as['points']*100;
            }
            if(count($pcts) && round(array_sum($pcts)/count($pcts),1) < 75) $assignFailing++;
          }
          echo $assignFailing;
        ?></strong><span>Students &lt;75%</span></div>
      </div>

      <div class="tab-toolbar">
        <div class="tab-toolbar-left">
          <span style="font-size:12px;color:#64748b;font-weight:600;"><i class="fa fa-file-text-o" style="color:#10b981;"></i> Assignment Performance</span>
          <span style="font-size:11px;color:#94a3b8;">Green ≥75% &bull; Red &lt;75% &bull; Gray = not submitted</span>
        </div>
        <button class="btn-export" onclick="exportCSV('tableAssignments','assignment_scores')"><i class="fa fa-download"></i> Export CSV</button>
      </div>

      <?php if(empty($assignList)): ?>
      <div class="empty-state"><i class="fa fa-file-text-o"></i><p>No assignments found for this class.</p></div>
      <?php else: ?>
      <div class="cr-table-wrap">
        <div class="cr-table-scroll">
          <table class="cr-table" id="tableAssignments">
            <thead>
              <tr>
                <th class="col-no">#</th>
                <th class="col-name" style="text-align:left;">Student Name</th>
                <?php foreach($assignList as $as): ?>
                <th style="min-width:100px;">
                  <?php echo htmlspecialchars($as['title']); ?><br>
                  <span style="font-weight:400;color:#94a3b8;font-size:9px;">
                    /<?php echo (int)$as['points']; ?> pts
                    <?php if($as['due_date']): ?>&bull; <?php echo date('M d', strtotime($as['due_date'])); ?><?php endif; ?>
                  </span>
                </th>
                <?php endforeach; ?>
                <th style="min-width:65px;">Avg %</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach($studentRows as $i => $s):
                $uc = $s['user_code'];
                $pcts = [];
                foreach($assignList as $as) {
                  $grade = $assignScores[$as['id']][$uc] ?? null;
                  if($grade !== null && $as['points'] > 0) $pcts[] = $grade/$as['points']*100;
                }
                $avgPct = count($pcts) ? round(array_sum($pcts)/count($pcts),1) : null;
                $initials = (!empty($s['first_name']) || !empty($s['last_name']))
                  ? strtoupper(substr($s['first_name']?:$s['last_name'],0,1).substr($s['last_name']?:$s['first_name'],0,1))
                  : 'ST';
                $nameDisplay = trim($s['last_name'] . ($s['last_name'] !== '' && $s['first_name'] !== '' ? ', ' : '') . $s['first_name']);
                if ($nameDisplay === '') $nameDisplay = 'Student ' . ($i + 1);
              ?>
              <tr>
                <td style="color:#94a3b8;font-size:11px;"><?php echo $i+1; ?></td>
                <td class="col-name">
                  <div style="display:flex;align-items:center;gap:7px;">
                     <div style="width:26px;height:26px;border-radius:6px;background:linear-gradient(135deg,#10b981,#059669);display:flex;align-items:center;justify-content:center;font-size:9px;font-weight:800;color:#fff;flex-shrink:0;"><?php echo $initials; ?></div>
                     <div>
                       <div style="font-size:12px;font-weight:700;color:#0f172a;"><?php echo htmlspecialchars($nameDisplay); ?></div>
                     </div>
                  </div>
                </td>
                <?php foreach($assignList as $as):
                  // Bug 3 fix: reset variables each iteration
                  $grade = null; $pct = null; $cls = null;
                  $grade = $assignScores[$as['id']][$uc] ?? null;
                  if($grade !== null) {
                    $pct = $as['points'] > 0 ? round($grade/$as['points']*100,1) : 0;
                    $cls = $pct >= 75 ? 'score-high' : 'score-low';
                  }
                ?>
                <td class="<?php echo $grade !== null ? $cls : 'score-none'; ?>">
                  <?php if($grade !== null): ?>
                    <?php echo $grade; ?>/<?php echo (int)$as['points']; ?><br>
                    <span style="font-size:10px;">(<?php echo $pct; ?>%)</span>
                  <?php else: ?>
                    —
                  <?php endif; ?>
                </td>
                <?php endforeach; ?>
                <td class="grade-cell <?php echo $avgPct !== null ? ($avgPct >= 75 ? 'grade-pass' : 'grade-fail') : ''; ?>">
                  <?php echo $avgPct !== null ? $avgPct.'%' : '—'; ?>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
      <?php endif; ?>

    </div><!-- /tab-assignments -->

  </div><!-- /cr-content -->
  <footer class="cl-footer">CenLearn</footer>
</div>



<!-- Grading Formula Modal -->
<div class="cr-modal-overlay" id="gradingFormulaModal">
  <div class="cr-modal" style="max-width: 520px; border-radius:14px; overflow:hidden; box-shadow:0 20px 25px -5px rgba(0,0,0,0.2), 0 10px 10px -5px rgba(0,0,0,0.04);">
    <div class="cr-modal-head" style="background: linear-gradient(135deg, #059669, #047857); padding:16px 20px; display:flex; justify-content:space-between; align-items:center;">
      <div>
        <h4 style="margin:0; font-size:16px; font-weight:700; color:#fff; display:flex; align-items:center; gap:8px;">
          <i class="fa fa-calculator"></i> Grading Formula & Weights
        </h4>
        <div style="font-size:11px; color:#d1fae5; margin-top:2px;">Weights & formula are configured here with real-time auto-save</div>
      </div>
      <button class="cr-modal-x" onclick="closeFormulaModal()" style="color:#fff; font-size:22px; opacity:0.85; background:none; border:none; cursor:pointer;" title="Close">&times;</button>
    </div>
    <div class="cr-modal-body" style="max-height: 72vh; overflow-y: auto; padding: 20px;">
      
      <!-- Real-time Status Banner -->
      <div id="modalRealtimeBanner" style="display:flex; align-items:center; justify-content:space-between; background:#f0fdf4; border:1px solid #bbf7d0; border-radius:8px; padding:9px 13px; margin-bottom:16px; font-size:12px; color:#166534; transition:all 0.2s ease;">
        <span id="modalRealtimeStatus" style="font-weight:600; display:flex; align-items:center; gap:6px;">
          <i class="fa fa-check-circle" style="color:#10b981;"></i> Real-time auto-save active
        </span>
        <span id="modalRealtimeTime" style="font-size:11px; color:#64748b;">Ready</span>
      </div>

      <?php
      $extraWeightsList = [];
      if (!empty($weights['extra_weights'])) {
          $extraWeightsList = is_array($weights['extra_weights']) ? $weights['extra_weights'] : json_decode($weights['extra_weights'], true);
          if (!is_array($extraWeightsList)) $extraWeightsList = [];
      }
      ?>
      <!-- 1. Component Weights -->
      <div style="display:flex; justify-content:space-between; align-items:center; border-bottom:1px solid #e2e8f0; padding-bottom:6px; margin-bottom:12px;">
        <h5 style="font-weight:700; font-size:13px; color:#0f172a; margin:0;">1. Component Weights</h5>
        <div style="display:flex; align-items:center; gap:8px;">
          <button type="button" class="btn-ghost-sm" onclick="addCustomComponentRow('', 0)" style="border:1.5px dashed #10b981; color:#059669; background:#f0fdf4; padding:3px 9px; font-size:11px; font-weight:700; border-radius:6px; cursor:pointer;">
            <i class="fa fa-plus-circle"></i> Add Component
          </button>
          <span id="modalWeightsTotalBadge" style="font-size:11.5px; font-weight:700; padding:2px 8px; border-radius:12px; background:#dcfce7; color:#15803d; transition:all 0.2s ease;">
            Total: <span id="modalWeightsTotalLabel">100%</span>
          </span>
        </div>
      </div>

      <!-- Core Standard Components -->
      <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(130px, 1fr)); gap:10px; margin-bottom:12px;">
        <div class="cr-field">
          <label style="font-size:11px; font-weight:600; color:#475569;">Attendance (%)</label>
          <input type="number" id="modalWAttendance" class="cr-fc modal-formula-input" value="<?php echo $weights['attendance_pct'] ?? 10; ?>" min="0" max="100" oninput="triggerRealtimeFormulaSave()">
        </div>
        <div class="cr-field">
          <label style="font-size:11px; font-weight:600; color:#475569;">Quiz (%)</label>
          <input type="number" id="modalWWritten" class="cr-fc modal-formula-input" value="<?php echo $weights['written_pct']; ?>" min="0" max="100" oninput="triggerRealtimeFormulaSave()">
        </div>
        <div class="cr-field">
          <label style="font-size:11px; font-weight:600; color:#475569;">Performance Task (%)</label>
          <input type="number" id="modalWPerformance" class="cr-fc modal-formula-input" value="<?php echo $weights['performance_pct']; ?>" min="0" max="100" oninput="triggerRealtimeFormulaSave()">
        </div>
        <div class="cr-field">
          <label style="font-size:11px; font-weight:600; color:#475569;">Exam (%)</label>
          <input type="number" id="modalWExam" class="cr-fc modal-formula-input" value="<?php echo $weights['exam_pct']; ?>" min="0" max="100" oninput="triggerRealtimeFormulaSave()">
        </div>
        <div class="cr-field">
          <label style="font-size:11px; font-weight:600; color:#475569;">Deportment (%)</label>
          <input type="number" id="modalWDeportment" class="cr-fc modal-formula-input" value="<?php echo $weights['deportment_pct'] ?? 10; ?>" min="0" max="100" oninput="triggerRealtimeFormulaSave()">
        </div>
      </div>

      <!-- Additional Custom Components List -->
      <div id="customComponentsContainer" style="margin-bottom:10px;">
        <div style="font-size:11px; font-weight:700; color:#64748b; margin-bottom:6px; display:flex; align-items:center; justify-content:space-between;">
          <span><i class="fa fa-cubes" style="color:#10b981;"></i> Custom Components</span>
        </div>
        <div id="customComponentsList" style="display:flex; flex-direction:column; gap:8px;">
          <?php foreach($extraWeightsList as $idx => $ew): ?>
          <div class="custom-comp-row" style="display:flex; align-items:center; gap:8px; background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:8px 10px;">
            <div style="flex:1;">
              <input type="text" class="cr-fc modal-custom-name" placeholder="Component Name (e.g. Project, Recitation)" value="<?php echo htmlspecialchars($ew['name'] ?? ''); ?>" style="font-size:12px; padding:6px 10px;" oninput="triggerRealtimeFormulaSave()">
            </div>
            <div style="width:90px; display:flex; align-items:center; gap:4px;">
              <input type="number" class="cr-fc modal-formula-input modal-custom-pct" placeholder="0" min="0" max="100" value="<?php echo (int)($ew['pct'] ?? 0); ?>" style="font-size:12px; padding:6px 8px; text-align:center;" oninput="triggerRealtimeFormulaSave()">
              <span style="font-size:12px; font-weight:700; color:#64748b;">%</span>
            </div>
            <button type="button" class="btn-remove-custom" onclick="removeCustomComponent(this)" style="background:#fee2e2; color:#dc2626; border:1px solid #fecaca; border-radius:6px; width:30px; height:32px; display:inline-flex; align-items:center; justify-content:center; cursor:pointer; font-size:12px;" title="Remove component">
              <i class="fa fa-trash"></i>
            </button>
          </div>
          <?php endforeach; ?>
        </div>
      </div>

      <div style="margin-bottom:12px;">
        <button type="button" onclick="addCustomComponentRow('', 0)" style="width:100%; border:1.5px dashed #cbd5e1; background:#f8fafc; color:#475569; padding:8px; border-radius:8px; font-size:12px; font-weight:600; cursor:pointer; transition:all 0.2s;" onmouseover="this.style.borderColor='#10b981';this.style.color='#059669';this.style.background='#f0fdf4';" onmouseout="this.style.borderColor='#cbd5e1';this.style.color='#475569';this.style.background='#f8fafc';">
          <i class="fa fa-plus"></i> Add New Component
        </button>
      </div>
      <div id="modalWeightsAlert" style="display:none; padding:7px 11px; background:#fef2f2; color:#991b1b; border:1px solid #fecaca; border-radius:6px; font-size:11.5px; margin-bottom:14px; font-weight:600;"></div>

      <!-- 2. Grading Base -->
      <h5 style="font-weight:700; font-size:13px; color:#0f172a; border-bottom:1px solid #e2e8f0; padding-bottom:6px; margin-top:16px; margin-bottom:12px;">2. Grading Base (Passing Score Formula)</h5>
      <div class="cr-field" style="margin-bottom:10px;">
        <label style="font-size:11px; font-weight:600; color:#475569;">Base Grade Formula</label>
        <select id="modalBaseGradeSelect" class="cr-fc modal-formula-input" onchange="toggleModalCustomBase(this.value)">
          <option value="0" <?php echo (int)$weights['base_grade'] === 0 ? 'selected' : ''; ?>>Standard (Base 0) &mdash; (raw score / total items) &times; 100</option>
          <option value="50" <?php echo (int)$weights['base_grade'] === 50 ? 'selected' : ''; ?>>Adjusted Grade (Base 50) &mdash; (raw score / total items) &times; 50 + 50</option>
          <option value="60" <?php echo (int)$weights['base_grade'] === 60 ? 'selected' : ''; ?>>Base 60 &mdash; (raw score / total items) &times; 40 + 60</option>
          <option value="custom" <?php echo !in_array((int)$weights['base_grade'], [0, 50, 60]) ? 'selected' : ''; ?>>Custom Base Grade</option>
        </select>
      </div>
      <div class="cr-field" id="modalCustomBaseWrapper" style="display: <?php echo !in_array((int)$weights['base_grade'], [0, 50, 60]) ? 'block' : 'none'; ?>; margin-bottom:10px;">
        <label style="font-size:11px; font-weight:600; color:#475569;">Custom Base Grade value (0 &ndash; 99)</label>
        <input type="number" id="modalBaseGradeVal" class="cr-fc modal-formula-input" value="<?php echo $weights['base_grade']; ?>" min="0" max="99">
      </div>
      <div style="background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:9px 12px; font-size:11.5px; color:#475569; margin-bottom:16px; line-height:1.4;">
        <i class="fa fa-info-circle" style="color:#3b82f6;"></i> Math Formula: <code id="formulaExplanation" style="background:#e2e8f0; padding:2px 6px; border-radius:4px; font-weight:600; color:#1e293b;">Grade = (raw score / total items) &times; 100</code>
      </div>

      <!-- 3. Term Weights -->
      <div style="display:flex; justify-content:space-between; align-items:center; border-bottom:1px solid #e2e8f0; padding-bottom:6px; margin-top:16px; margin-bottom:12px;">
        <h5 style="font-weight:700; font-size:13px; color:#0f172a; margin:0;">3. Term Weighting (Overall Final Grade)</h5>
        <span id="modalTermWeightsTotalBadge" style="font-size:11.5px; font-weight:700; padding:2px 8px; border-radius:12px; background:#dcfce7; color:#15803d; transition:all 0.2s ease;">
          Total: <span id="modalTermWeightsTotalLabel">100%</span>
        </span>
      </div>
      <div style="display:grid; grid-template-columns:1fr 1fr; gap:10px; margin-bottom:8px;">
        <div class="cr-field">
          <label style="font-size:11px; font-weight:600; color:#475569;">Midterm Weight (%)</label>
          <input type="number" id="modalTermMidterm" class="cr-fc modal-formula-input" value="<?php echo $weights['midterm_weight'] ?? 40; ?>" min="0" max="100">
        </div>
        <div class="cr-field">
          <label style="font-size:11px; font-weight:600; color:#475569;">Final Weight (%)</label>
          <input type="number" id="modalTermFinal" class="cr-fc modal-formula-input" value="<?php echo $weights['final_weight'] ?? 60; ?>" min="0" max="100">
        </div>
      </div>
      <div id="modalTermWeightsAlert" style="display:none; padding:7px 11px; background:#fef2f2; color:#991b1b; border:1px solid #fecaca; border-radius:6px; font-size:11.5px; margin-bottom:8px; font-weight:600;"></div>

    </div>
    <div class="cr-modal-foot" style="display:flex; justify-content:space-between; align-items:center; background:#f8fafc; padding:12px 20px; border-top:1px solid #e2e8f0;">
      <span id="modalFootStatus" style="font-size:11.5px; color:#64748b;">
        <i class="fa fa-bolt" style="color:#10b981;"></i> Changes save automatically in real time
      </span>
      <div style="display:flex; gap:8px;">
        <button class="btn-ghost-sm" onclick="closeFormulaModal()">Close</button>
        <button class="btn-green" id="btnSaveModalWeights" onclick="forceSaveAndCloseFormula()"><i class="fa fa-check"></i> Apply & Done</button>
      </div>
    </div>
  </div>
</div>

<!-- Add Attendance Session Modal -->
<div class="cr-modal-overlay" id="addF2FModal">
  <div class="cr-modal" style="max-width: 440px;">
    <div class="cr-modal-head" style="background: linear-gradient(135deg, #10b981, #059669);">
      <h4 style="color:#fff;margin:0;font-size:15px;display:flex;align-items:center;gap:8px;">
        <i class="fa fa-calendar-plus-o"></i> Add Attendance Session
      </h4>
      <button class="cr-modal-x" onclick="closeModal('addF2FModal')">&times;</button>
    </div>
    <div class="cr-modal-body" style="padding: 20px;">
      <div style="margin-bottom: 14px;">
        <label style="display:block;font-size:12px;font-weight:700;color:#334155;margin-bottom:5px;">Session Title / Date</label>
        <input type="text" id="addF2FTitle" class="form-control" placeholder="e.g. Session 1, Aug 25" style="border-radius:8px;font-size:13px;" value="<?php echo date('M d'); ?>">
      </div>
      <div style="margin-bottom: 14px;">
        <label style="display:block;font-size:12px;font-weight:700;color:#334155;margin-bottom:5px;">Term</label>
        <select id="addF2FTerm" class="form-control" style="border-radius:8px;font-size:13px;">
          <option value="midterm" <?php echo $term==='midterm'?'selected':''; ?>>Midterm</option>
          <option value="final" <?php echo $term==='final'?'selected':''; ?>>Final Term</option>
        </select>
      </div>
      <div style="margin-bottom: 14px;">
        <label style="display:block;font-size:12px;font-weight:700;color:#334155;margin-bottom:5px;">Date</label>
        <input type="date" id="addF2FDate" class="form-control" value="<?php echo date('Y-m-d'); ?>" style="border-radius:8px;font-size:13px;">
      </div>
      <div style="background:#f0fdf4;border:1px solid #bbf7d0;border-radius:8px;padding:10px;font-size:11.5px;color:#166534;">
        <i class="fa fa-info-circle"></i> Attendance sessions are scored out of <strong>2.00 points</strong>:
        <ul style="margin:4px 0 0;padding-left:16px;">
          <li><strong>Present:</strong> 2.00 points</li>
          <li><strong>Late:</strong> 1.00 point</li>
          <li><strong>Absent:</strong> 0.00 points</li>
        </ul>
      </div>
      <div id="addF2FAlert" style="display:none;margin-top:10px;padding:8px 12px;background:#fef2f2;border:1px solid #fecaca;color:#991b1b;border-radius:8px;font-size:12px;"></div>
    </div>
    <div class="cr-modal-foot">
      <button class="btn-ghost-sm" onclick="closeModal('addF2FModal')">Cancel</button>
      <button class="btn-green" id="btnSubmitF2F" onclick="submitAddF2F()"><i class="fa fa-plus"></i> Create Session</button>
    </div>
  </div>
</div>

<!-- Modern Interactive Dialog Modal -->
<div class="dialog-overlay" id="customDialogOverlay" role="dialog" aria-modal="true">
  <div class="dialog-box">
    <div class="dialog-icon-wrap" id="dialogIconWrap">
      <i id="dialogIcon" class="fa fa-paper-plane"></i>
    </div>
    <h3 class="dialog-title" id="dialogTitle">Send Grades to Students?</h3>
    <p class="dialog-desc" id="dialogDesc">This will send all calculated Midterm grades to the students in this class.</p>
    <div class="dialog-actions" id="dialogActions">
      <button type="button" class="dialog-btn dialog-btn-cancel" id="dialogCancelBtn" onclick="closeCustomDialog()">Cancel</button>
      <button type="button" class="dialog-btn dialog-btn-confirm-publish" id="dialogConfirmBtn"><i class="fa fa-paper-plane"></i> <span>Yes, Send Grades</span></button>
    </div>
  </div>
</div>

<script src="<?php echo cenlearn_base_url(); ?>/bower_components/jquery/dist/jquery.min.js"></script>
<script src="<?php echo cenlearn_base_url(); ?>/bower_components/bootstrap/dist/js/bootstrap.min.js"></script>
<script src="<?php echo cenlearn_base_url(); ?>/dist/js/grading_engine.js"></script>
<script src="<?php echo cenlearn_base_url(); ?>/dist/js/cenlearn-dialog.js?v=2.6"></script>
<script>
var CLASS_ID     = <?php echo $class_id; ?>;
var CURRENT_TERM = '<?php echo $term; ?>';
var QUIZ_COUNT   = <?php echo count($termQuizCols); ?>;
var PERF_COUNT   = <?php echo count($termAssignCols); ?>;
var EXAM_COUNT   = <?php echo count($termExamCols); ?>;
var DEP_COUNT    = <?php echo count($termDeportmentCols); ?>;
var IS_READ_ONLY = <?php echo $isReadOnly ? 'true' : 'false'; ?>;

// Automatic One-Click Column Inserter (No modal required)
function quickAddColumn(comp, btn, customTitle){
  if(IS_READ_ONLY) return false;
  if(btn) btn.disabled = true;
  var titles = {
    written: 'Quiz ' + (QUIZ_COUNT + 1),
    performance: 'PT ' + (PERF_COUNT + 1),
    exam: 'Exam ' + (EXAM_COUNT + 1)
  };
  var colCount = (document.querySelectorAll('input.score-input[data-col-comp="' + comp + '"]').length > 0 ? 2 : 1);
  var title = titles[comp] || (customTitle ? customTitle + ' 1' : 'Item 1');
  $.post('class_record_handler.php', {
    action: 'add_column',
    class_id: CLASS_ID,
    component: comp,
    title: title,
    max_score: 100,
    term: CURRENT_TERM
  }, function(r){
    if(r && r.success){
      location.reload();
    } else {
      if(btn) btn.disabled = false;
      alert(r && r.msg ? r.msg : 'Failed to add column');
    }
  }, 'json').fail(function(){
    if(btn) btn.disabled = false;
    alert('Network error adding column');
  });
}

// Inline Adjustable Max Score Inserter
function updateColMaxScore(colId, newMax){
  if(IS_READ_ONLY) return false;
  var val = parseFloat(newMax);
  if(isNaN(val) || val <= 0){
    alert('Please enter a valid max score greater than 0.');
    location.reload();
    return;
  }
  $.post('class_record_handler.php', {
    action: 'update_max_score',
    class_id: CLASS_ID,
    col_id: colId,
    max_score: val
  }, function(r){
    if(r && r.success){
      location.reload();
    } else {
      alert(r && r.msg ? r.msg : 'Failed to update max score');
      location.reload();
    }
  }, 'json').fail(function(){
    alert('Network error updating max score');
    location.reload();
  });
}

// Automatic One-Click Deportment Inserter (Graded Column, No modal required)
function quickAddDeportment(btn){
  if(IS_READ_ONLY) return false;
  if(btn) btn.disabled = true;
  var title = '' + (DEP_COUNT + 1);
  $.post('class_record_handler.php', {
    action: 'add_column',
    class_id: CLASS_ID,
    component: 'deportment',
    title: title,
    max_score: 10,
    term: CURRENT_TERM
  }, function(r){
    if(r && r.success){
      location.reload();
    } else {
      if(btn) btn.disabled = false;
      alert(r && r.msg ? r.msg : 'Failed to add deportment column');
    }
  }, 'json').fail(function(){
    if(btn) btn.disabled = false;
    alert('Network error adding deportment column');
  });
}

// Interactive Attendance Cycling (2 pts Present -> 1 pt Late -> 0 pts Absent -> 2 pts Present)
function cycleAttendanceScore(colId, studentCode, nextScore, nextStatus, btnEl) {
  if(IS_READ_ONLY) return false;
  $.post('class_record_handler.php', {
    action: 'save_score',
    class_id: CLASS_ID,
    col_id: colId,
    student_code: studentCode,
    score: nextScore,
    status: nextStatus || '',
    term: CURRENT_TERM
  }, function(r) {
    if(r && r.success) {
      if(btnEl) {
        btnEl.classList.remove('present', 'late', 'absent', 'excused');
        btnEl.classList.add(nextStatus);
        var icons = {
          present: '<i class="fa fa-check"></i>',
          late: '<i class="fa fa-clock-o"></i>',
          excused: '<i class="fa fa-shield"></i>',
          absent: '<i class="fa fa-times"></i>'
        };
        btnEl.innerHTML = icons[nextStatus] || icons.absent;

        var nextCycle = {
          present: {score: 1.00, status: 'late', title: 'Late (1 pt)'},
          late: {score: 0.00, status: 'absent', title: 'Absent (0 pts)'},
          excused: {score: 0.00, status: 'absent', title: 'Absent (0 pts)'},
          absent: {score: 2.00, status: 'present', title: 'Present (2 pts)'}
        };
        var nxt = nextCycle[nextStatus] || nextCycle.absent;
        btnEl.setAttribute('onclick', 'cycleAttendanceScore(' + colId + ',\'' + studentCode + '\',' + nxt.score + ',\'' + nxt.status + '\', this)');
        btnEl.setAttribute('title', (nextStatus.charAt(0).toUpperCase() + nextStatus.slice(1)) + ' — Click to mark ' + nxt.title);
      }
      if(typeof updateStudentRowDOM === 'function') {
        updateStudentRowDOM(studentCode, r);
      }
    } else {
      alert(r && r.msg ? r.msg : 'Failed to save attendance');
    }
  }, 'json').fail(function(){
    alert('Network error saving attendance.');
  });
}

function toggleF2F(colId, studentCode, currentScore) {
  if(IS_READ_ONLY) return false;
  var next = 2.00;
  if(currentScore >= 1.5) next = 1.00;
  else if(currentScore >= 0.5) next = 0.00;
  else next = 2.00;
  cycleAttendanceScore(colId, studentCode, next);
}

// Add F2F modal submit
function submitAddF2F() {
  if(IS_READ_ONLY) return false;
  var title = document.getElementById('addF2FTitle').value.trim();
  var term  = document.getElementById('addF2FTerm').value;
  var date  = document.getElementById('addF2FDate').value;
  if(!title){ document.getElementById('addF2FAlert').textContent='Title is required.'; document.getElementById('addF2FAlert').style.display='block'; return; }
  document.getElementById('btnSubmitF2F').disabled = true;
  $.post('class_record_handler.php', {
    action: 'add_f2f_column',
    class_id: CLASS_ID,
    title: title,
    term: term,
    date: date
  }, function(r){
    document.getElementById('btnSubmitF2F').disabled = false;
    if(r.success){ closeModal('addF2FModal'); location.reload(); }
    else{ document.getElementById('addF2FAlert').textContent=r.msg||'Failed'; document.getElementById('addF2FAlert').style.display='block'; }
  },'json');
}

// Tab switching
function switchTab(tabId, btn) {
  document.querySelectorAll('.tab-panel').forEach(function(p){ p.classList.remove('active'); });
  document.querySelectorAll('.tab-btn').forEach(function(b){ b.classList.remove('active'); });
  document.getElementById(tabId).classList.add('active');
  btn.classList.add('active');
  // Show/hide topbar add-column buttons only on record tab
  var isRecord = tabId === 'tab-record';
  // Bug 6 fix: querySelector only found first .btn-green; use querySelectorAll for both
  document.querySelectorAll('.cr-topbar-actions .btn-ghost-sm').forEach(function(b){ b.style.display = isRecord ? '' : 'none'; });
  document.querySelectorAll('.cr-topbar-actions .btn-green').forEach(function(b){ b.style.display = isRecord ? '' : 'none'; });
}

// Modal helpers
function openModal(id){ document.getElementById(id).classList.add('open'); }
function closeModal(id){ document.getElementById(id).classList.remove('open'); }
document.querySelectorAll('.cr-modal-overlay').forEach(function(el){
  el.addEventListener('click', function(e){
    if(e.target===el){
      if(el.id === 'gradingFormulaModal' && typeof hasSavedFormulaChanges !== 'undefined' && hasSavedFormulaChanges) {
        location.reload();
      } else {
        el.classList.remove('open');
      }
    }
  });
});

function openAddCol(comp){
  if(IS_READ_ONLY) return false;
  var labels = {written:'Quiz',performance:'Performance Task',exam:'Exam'};
  document.getElementById('addColComp').value = comp;
  document.getElementById('addColModalTitle').innerHTML = '<i class="fa fa-plus-circle"></i> Add '+labels[comp];
  document.getElementById('addColTitle').value = '';
  document.getElementById('addColMax').value = 100;
  document.getElementById('addColAlert').style.display = 'none';
  openModal('addColModal');
  setTimeout(function(){ document.getElementById('addColTitle').focus(); }, 200);
}

function submitAddCol(){
  if(IS_READ_ONLY) return false;
  var title = document.getElementById('addColTitle').value.trim();
  var max   = document.getElementById('addColMax').value;
  var comp  = document.getElementById('addColComp').value;
  var term  = document.getElementById('addColTerm').value;
  if(!title){ document.getElementById('addColAlert').textContent='Title is required.'; document.getElementById('addColAlert').style.display='block'; return; }
  document.getElementById('btnAddCol').disabled = true;
  $.post('class_record_handler.php',{action:'add_column',class_id:CLASS_ID,component:comp,title:title,max_score:max,term:term},function(r){
    document.getElementById('btnAddCol').disabled = false;
    if(r.success){ closeModal('addColModal'); location.reload(); }
    else{ document.getElementById('addColAlert').textContent=r.msg||'Failed'; document.getElementById('addColAlert').style.display='block'; }
  },'json');
}

function deleteCol(colId){
  if(IS_READ_ONLY) return false;
  showModernConfirm({
    type: 'hide',
    icon: 'fa-trash',
    title: 'Delete Column?',
    desc: 'Are you sure you want to delete this column and all its recorded scores? <strong>This action cannot be undone.</strong>',
    confirmText: 'Yes, Delete',
    confirmClass: 'dialog-btn-confirm-hide',
    confirmIcon: 'fa-trash',
    onConfirm: function(done) {
      $.post('class_record_handler.php', {action:'delete_column', class_id:CLASS_ID, col_id:colId}, function(r){
        done();
        if(r.success) {
          location.reload();
        } else {
          showModernAlert({
            type: 'error',
            title: 'Failed to Delete',
            desc: r.msg || 'An error occurred while deleting the column.',
            confirmText: 'Close'
          });
        }
      },'json').fail(function() {
        done();
        showModernAlert({
          type: 'error',
          title: 'Network Error',
          desc: 'Failed to connect to the server.',
          confirmText: 'Close'
        });
      });
    }
  });
}

// Smooth in-place auto-save: No page reload, zero screen blink / motion flicker
var _saveTimer = {};
function saveScore(colId, stuCode, val, inputEl, immediate){
  if(IS_READ_ONLY) return false;
  var key = colId + '_' + stuCode;
  clearTimeout(_saveTimer[key]);

  // Restrict score within [0, max_score]
  if (inputEl) {
    var maxVal = parseFloat(inputEl.getAttribute('max'));
    var minVal = parseFloat(inputEl.getAttribute('min')) || 0;
    if (val !== '' && val !== null && !isNaN(parseFloat(val))) {
      var numVal = parseFloat(val);
      if (!isNaN(maxVal) && numVal > maxVal) {
        numVal = maxVal;
        inputEl.value = numVal;
        val = numVal;
      } else if (numVal < minVal) {
        numVal = minVal;
        inputEl.value = numVal;
        val = numVal;
      }
    }
  }

  var doSave = function(){
    delete _saveTimer[key];
    $.post('class_record_handler.php', {
      action: 'save_score',
      class_id: CLASS_ID,
      col_id: colId,
      student_code: stuCode,
      score: val,
      term: CURRENT_TERM
    }, function(r){
      if(r && r.success){
        updateStudentRowDOM(stuCode, r);
      }
    }, 'json').fail(function(){
      if(inputEl) inputEl.style.borderColor = '#ef4444';
    });
  };

  if(immediate){
    doSave();
  } else {
    _saveTimer[key] = setTimeout(doSave, 350);
  }
}

// Real-time clamping on typing, paste, and arrow adjustments
$(document).on('input', '.score-input', function() {
  var maxVal = parseFloat($(this).attr('max'));
  var minVal = parseFloat($(this).attr('min')) || 0;
  var raw = $(this).val();
  if (raw !== '' && !isNaN(parseFloat(raw))) {
    var num = parseFloat(raw);
    if (!isNaN(maxVal) && num > maxVal) {
      $(this).val(maxVal);
    } else if (num < minVal) {
      $(this).val(minVal);
    }
  }
});

function updateStudentRowDOM(stuCode, data) {
  if(!data) return;
  var row = document.querySelector('tr[data-student="' + stuCode + '"]');
  if(!row) return;

  var compData = data.components || data.comp_averages;
  if(compData) {
    var attCell = row.querySelector('.cell-att-pct');
    if(attCell && compData.attendance !== null && compData.attendance !== undefined) {
      attCell.textContent = compData.attendance + '%';
      attCell.className = 'grade-cell cell-att-pct ' + (compData.attendance >= 75 ? 'grade-pass' : 'grade-fail');
    }

    var depCell = row.querySelector('.cell-dep-pct');
    if(depCell && compData.deportment !== null && compData.deportment !== undefined) {
      depCell.textContent = compData.deportment + '%';
      depCell.className = 'grade-cell cell-dep-pct ' + (compData.deportment >= 75 ? 'grade-pass' : 'grade-fail');
    }

    var quizCell = row.querySelector('.cell-quiz-pct');
    if(quizCell && compData.written !== null && compData.written !== undefined) {
      quizCell.textContent = compData.written + '%';
      quizCell.className = 'grade-cell cell-quiz-pct ' + (compData.written >= 75 ? 'grade-pass' : 'grade-fail');
    }

    var perfCell = row.querySelector('.cell-perf-pct');
    if(perfCell && compData.performance !== null && compData.performance !== undefined) {
      perfCell.textContent = compData.performance + '%';
      perfCell.className = 'grade-cell cell-perf-pct ' + (compData.performance >= 75 ? 'grade-pass' : 'grade-fail');
    }

    var examCell = row.querySelector('.cell-exam-pct');
    if(examCell && compData.exam !== null && compData.exam !== undefined) {
      examCell.textContent = compData.exam + '%';
      examCell.className = 'grade-cell cell-exam-pct ' + (compData.exam >= 75 ? 'grade-pass' : 'grade-fail');
    }

    // Dynamic custom component live DOM updates
    for(var k in compData) {
      var cCell = row.querySelector('.cell-custom-pct-' + k);
      if(cCell && compData[k] !== null && compData[k] !== undefined) {
        cCell.textContent = compData[k] + '%';
        cCell.className = 'grade-cell cell-custom-pct-' + k + ' ' + (compData[k] >= 75 ? 'grade-pass' : 'grade-fail');
      }
    }
  }

  var termCell = row.querySelector('.cell-term-grade');
  if(termCell) {
    termCell.textContent = data.term_grade !== null ? data.term_grade + '%' : '—';
    termCell.style.color = (data.term_grade !== null && data.term_grade >= 75) ? '#166534' : '#991b1b';
  }

  var overallCell = row.querySelector('.cell-overall-grade');
  if(overallCell) {
    overallCell.textContent = data.overall_grade !== null ? data.overall_grade + '%' : '—';
    overallCell.style.color = (data.overall_grade !== null && data.overall_grade >= 75) ? '#92400e' : '#7f1d1d';
  }

  var transCell = row.querySelector('.cell-transmuted');
  if(transCell && data.transmuted) {
    transCell.textContent = data.transmuted;
  }

  var remarkBadge = row.querySelector('.cell-remarks-badge');
  if(remarkBadge && data.remarks) {
    remarkBadge.textContent = data.remarks;
    remarkBadge.style.color = data.remarks_color;
    remarkBadge.style.backgroundColor = data.remarks_bg;
  }
}

// Rapid grading keyboard navigation:
// Enter / Tab: move to next student in the same column (skips attendance entirely!)
// Shift+Enter / Shift+Tab: move to previous student in the same column
// ArrowDown / ArrowUp: navigate vertically between students
// ArrowLeft / ArrowRight: navigate horizontally between score columns for that student
$(document).on('keydown', '.score-input', function(e) {
  var key = e.key;
  if(key !== 'Enter' && key !== 'Tab' && key !== 'ArrowDown' && key !== 'ArrowUp' && key !== 'ArrowRight' && key !== 'ArrowLeft') {
    return;
  }

  var currentInput = this;
  var colId = currentInput.getAttribute('data-col-id');
  var stuCode = currentInput.getAttribute('data-student');
  var table = document.getElementById('tableUnifiedRecord');
  if(!table) return;

  function getScoreColumnIds() {
    var cIds = [];
    table.querySelectorAll('tbody input.score-input').forEach(function(inp) {
      var cid = inp.getAttribute('data-col-id');
      if(cid && cIds.indexOf(cid) === -1) {
        cIds.push(cid);
      }
    });
    return cIds;
  }

  if(key === 'Enter' || key === 'Tab') {
    e.preventDefault();

    // Flush/save score immediately without debounce delay
    if(colId && stuCode) {
      saveScore(colId, stuCode, currentInput.value, currentInput, true);
    }

    var colInputs = Array.from(table.querySelectorAll('tbody input.score-input[data-col-id="' + colId + '"]'));
    var currIdx = colInputs.indexOf(currentInput);

    if(e.shiftKey) {
      // Move UP to previous student in this column
      if(currIdx > 0) {
        var target = colInputs[currIdx - 1];
        target.focus();
        target.select();
        target.scrollIntoView({ block: 'nearest', inline: 'nearest' });
      } else {
        // At top student: navigate to bottom of previous score column if any
        var allCols = getScoreColumnIds();
        var colIdx = allCols.indexOf(colId);
        if(colIdx > 0) {
          var prevColInputs = Array.from(table.querySelectorAll('tbody input.score-input[data-col-id="' + allCols[colIdx - 1] + '"]'));
          if(prevColInputs.length > 0) {
            var target = prevColInputs[prevColInputs.length - 1];
            target.focus();
            target.select();
            target.scrollIntoView({ block: 'nearest', inline: 'nearest' });
          }
        }
      }
    } else {
      // Move DOWN to next student in this column
      if(currIdx !== -1 && currIdx < colInputs.length - 1) {
        var target = colInputs[currIdx + 1];
        target.focus();
        target.select();
        target.scrollIntoView({ block: 'nearest', inline: 'nearest' });
      } else if(currIdx === colInputs.length - 1) {
        // At bottom student: navigate to first student of the NEXT score column!
        var allCols = getScoreColumnIds();
        var colIdx = allCols.indexOf(colId);
        if(colIdx !== -1 && colIdx < allCols.length - 1) {
          var nextColInputs = Array.from(table.querySelectorAll('tbody input.score-input[data-col-id="' + allCols[colIdx + 1] + '"]'));
          if(nextColInputs.length > 0) {
            var target = nextColInputs[0];
            target.focus();
            target.select();
            target.scrollIntoView({ block: 'nearest', inline: 'nearest' });
          }
        }
      }
    }
  } else if(key === 'ArrowDown') {
    e.preventDefault();
    var colInputs = Array.from(table.querySelectorAll('tbody input.score-input[data-col-id="' + colId + '"]'));
    var currIdx = colInputs.indexOf(currentInput);
    if(currIdx !== -1 && currIdx < colInputs.length - 1) {
      var target = colInputs[currIdx + 1];
      target.focus();
      target.select();
      target.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    }
  } else if(key === 'ArrowUp') {
    e.preventDefault();
    var colInputs = Array.from(table.querySelectorAll('tbody input.score-input[data-col-id="' + colId + '"]'));
    var currIdx = colInputs.indexOf(currentInput);
    if(currIdx > 0) {
      var target = colInputs[currIdx - 1];
      target.focus();
      target.select();
      target.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    }
  } else if(key === 'ArrowRight') {
    var row = currentInput.closest('tr');
    if(row) {
      var rowInputs = Array.from(row.querySelectorAll('input.score-input'));
      var rIdx = rowInputs.indexOf(currentInput);
      if(rIdx !== -1 && rIdx < rowInputs.length - 1) {
        e.preventDefault();
        var target = rowInputs[rIdx + 1];
        target.focus();
        target.select();
        target.scrollIntoView({ block: 'nearest', inline: 'nearest' });
      }
    }
  } else if(key === 'ArrowLeft') {
    var row = currentInput.closest('tr');
    if(row) {
      var rowInputs = Array.from(row.querySelectorAll('input.score-input'));
      var rIdx = rowInputs.indexOf(currentInput);
      if(rIdx > 0) {
        e.preventDefault();
        var target = rowInputs[rIdx - 1];
        target.focus();
        target.select();
        target.scrollIntoView({ block: 'nearest', inline: 'nearest' });
      }
    }
  }
});

// ==========================================
// Grading Formula & Weights Real-Time Save
// ==========================================
var formulaSaveTimer = null;
var hasSavedFormulaChanges = false;
var isSavingFormula = false;

function openFormulaModal() {
  if (IS_READ_ONLY) return false;
  hasSavedFormulaChanges = false;
  openModal('gradingFormulaModal');
  updateModalWeightsValidation();
  updateFormulaExplanation();
}

function closeFormulaModal() {
  if (hasSavedFormulaChanges) {
    location.reload();
  } else {
    closeModal('gradingFormulaModal');
  }
}

function toggleModalCustomBase(val) {
  var el = document.getElementById('modalCustomBaseWrapper');
  if (el) el.style.display = val === 'custom' ? 'block' : 'none';
  updateFormulaExplanation();
  triggerRealtimeFormulaSave();
}

function updateFormulaExplanation() {
  var selectEl = document.getElementById('modalBaseGradeSelect');
  if (!selectEl) return;
  var selectVal = selectEl.value;
  var customVal = parseInt(document.getElementById('modalBaseGradeVal').value) || 0;
  var base = selectVal === 'custom' ? customVal : parseInt(selectVal);
  var formulaLabel = document.getElementById('formulaExplanation');
  if (!formulaLabel) return;
  if (base === 0) {
    formulaLabel.textContent = "Grade = (raw score / total items) \u00d7 100";
  } else if (base === 50) {
    formulaLabel.textContent = "Grade = (raw score / total items) \u00d7 50 + 50";
  } else {
    var scale = 100 - base;
    formulaLabel.textContent = "Grade = (raw score / total items) \u00d7 " + scale + " + " + base;
  }
}

function addCustomComponentRow(name, pct) {
  var list = document.getElementById('customComponentsList');
  if(!list) return;
  var row = document.createElement('div');
  row.className = 'custom-comp-row';
  row.style.cssText = 'display:flex; align-items:center; gap:8px; background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:8px 10px;';
  row.innerHTML = `
    <div style="flex:1;">
      <input type="text" class="cr-fc modal-custom-name" placeholder="Component Name (e.g. Project, Recitation)" value="${escapeHtml(name || '')}" style="font-size:12px; padding:6px 10px;" oninput="triggerRealtimeFormulaSave()">
    </div>
    <div style="width:90px; display:flex; align-items:center; gap:4px;">
      <input type="number" class="cr-fc modal-formula-input modal-custom-pct" placeholder="0" min="0" max="100" value="${parseInt(pct) || 0}" style="font-size:12px; padding:6px 8px; text-align:center;" oninput="triggerRealtimeFormulaSave()">
      <span style="font-size:12px; font-weight:700; color:#64748b;">%</span>
    </div>
    <button type="button" class="btn-remove-custom" onclick="removeCustomComponent(this)" style="background:#fee2e2; color:#dc2626; border:1px solid #fecaca; border-radius:6px; width:30px; height:32px; display:inline-flex; align-items:center; justify-content:center; cursor:pointer; font-size:12px;" title="Remove component">
      <i class="fa fa-trash"></i>
    </button>
  `;
  list.appendChild(row);
  var nameInput = row.querySelector('.modal-custom-name');
  if(nameInput && !name) {
    nameInput.focus();
  }
  updateModalWeightsValidation();
  triggerRealtimeFormulaSave();
}

function removeCustomComponent(btn) {
  var row = btn.closest('.custom-comp-row');
  if(row) {
    row.remove();
    updateModalWeightsValidation();
    triggerRealtimeFormulaSave();
  }
}

function updateModalWeightsValidation() {
  var aEl = document.getElementById('modalWAttendance');
  var wEl = document.getElementById('modalWWritten');
  var pEl = document.getElementById('modalWPerformance');
  var eEl = document.getElementById('modalWExam');
  var dEl = document.getElementById('modalWDeportment');
  if (!aEl || !wEl || !pEl || !eEl || !dEl) return false;

  var a = Math.min(100, Math.max(0, parseInt(aEl.value) || 0));
  var w = Math.min(100, Math.max(0, parseInt(wEl.value) || 0));
  var p = Math.min(100, Math.max(0, parseInt(pEl.value) || 0));
  var e = Math.min(100, Math.max(0, parseInt(eEl.value) || 0));
  var d = Math.min(100, Math.max(0, parseInt(dEl.value) || 0));

  var customSum = 0;
  document.querySelectorAll('.custom-comp-row').forEach(function(r) {
    var pctEl = r.querySelector('.modal-custom-pct');
    if(pctEl) {
      customSum += Math.min(100, Math.max(0, parseInt(pctEl.value) || 0));
    }
  });

  var compTotal = a + w + p + e + d + customSum;

  var midEl = document.getElementById('modalTermMidterm');
  var finEl = document.getElementById('modalTermFinal');
  var mid = midEl ? Math.min(100, Math.max(0, parseInt(midEl.value) || 0)) : 40;
  var fin = finEl ? Math.min(100, Math.max(0, parseInt(finEl.value) || 0)) : 60;
  var termTotal = mid + fin;

  var compBadge = document.getElementById('modalWeightsTotalBadge');
  var compLabel = document.getElementById('modalWeightsTotalLabel');
  var compAlert = document.getElementById('modalWeightsAlert');

  if (compLabel) compLabel.textContent = compTotal + '%';

  var isCompValid = (compTotal === 100);
  if (compBadge && compAlert) {
    if (isCompValid) {
      compBadge.style.background = '#dcfce7';
      compBadge.style.color = '#15803d';
      compAlert.style.display = 'none';
    } else {
      compBadge.style.background = '#fee2e2';
      compBadge.style.color = '#b91c1c';
      var diff = 100 - compTotal;
      var diffText = diff > 0 ? '(need +' + diff + '%)' : '(over by ' + Math.abs(diff) + '%)';
      compAlert.textContent = 'Component weights sum to ' + compTotal + '% ' + diffText + '. They must equal exactly 100%.';
      compAlert.style.display = 'block';
    }
  }

  var termBadge = document.getElementById('modalTermWeightsTotalBadge');
  var termLabel = document.getElementById('modalTermWeightsTotalLabel');
  var termAlert = document.getElementById('modalTermWeightsAlert');

  if (termLabel) termLabel.textContent = termTotal + '%';

  var isTermValid = (termTotal === 100);
  if (termBadge && termAlert) {
    if (isTermValid) {
      termBadge.style.background = '#dcfce7';
      termBadge.style.color = '#15803d';
      termAlert.style.display = 'none';
    } else {
      termBadge.style.background = '#fee2e2';
      termBadge.style.color = '#b91c1c';
      var tDiff = 100 - termTotal;
      var tDiffText = tDiff > 0 ? '(need +' + tDiff + '%)' : '(over by ' + Math.abs(tDiff) + '%)';
      termAlert.textContent = 'Term weights sum to ' + termTotal + '% ' + tDiffText + '. Midterm + Final must equal exactly 100%.';
      termAlert.style.display = 'block';
    }
  }

  var isValid = isCompValid && isTermValid;
  var applyBtn = document.getElementById('btnSaveModalWeights');
  if (applyBtn) applyBtn.disabled = !isValid;

  var footStatus = document.getElementById('modalFootStatus');
  var banner = document.getElementById('modalRealtimeBanner');
  var realtimeStatus = document.getElementById('modalRealtimeStatus');

  if (!isValid) {
    if (footStatus) {
      footStatus.innerHTML = '<span style="color:#ef4444;"><i class="fa fa-exclamation-triangle"></i> Sum must equal 100% to save</span>';
    }
    if (banner && realtimeStatus) {
      banner.style.background = '#fffbeb';
      banner.style.borderColor = '#fde68a';
      realtimeStatus.innerHTML = '<i class="fa fa-exclamation-circle" style="color:#d97706;"></i> Waiting for valid 100% total...';
      realtimeStatus.style.color = '#92400e';
    }
  } else if (!isSavingFormula) {
    if (banner && realtimeStatus) {
      banner.style.background = '#f0fdf4';
      banner.style.borderColor = '#bbf7d0';
      realtimeStatus.innerHTML = '<i class="fa fa-check-circle" style="color:#10b981;"></i> Formula valid';
      realtimeStatus.style.color = '#166534';
    }
  }

  return isValid;
}

function triggerRealtimeFormulaSave() {
  var isValid = updateModalWeightsValidation();
  if (formulaSaveTimer) clearTimeout(formulaSaveTimer);

  if (!isValid) return;

  var footStatus = document.getElementById('modalFootStatus');
  var banner = document.getElementById('modalRealtimeBanner');
  var realtimeStatus = document.getElementById('modalRealtimeStatus');
  if (footStatus) {
    footStatus.innerHTML = '<span style="color:#2563eb;"><i class="fa fa-spinner fa-spin"></i> Saving changes in real time...</span>';
  }
  if (banner && realtimeStatus) {
    banner.style.background = '#eff6ff';
    banner.style.borderColor = '#bfdbfe';
    realtimeStatus.innerHTML = '<i class="fa fa-spinner fa-spin" style="color:#2563eb;"></i> Saving changes in real time...';
    realtimeStatus.style.color = '#1d4ed8';
  }

  formulaSaveTimer = setTimeout(function() {
    executeSaveFormula(false);
  }, 400);
}

function escapeHtml(text) {
  return String(text)
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;")
      .replace(/'/g, "&#039;");
}

function executeSaveFormula(isManualClose) {
  var a = document.getElementById('modalWAttendance').value;
  var w = document.getElementById('modalWWritten').value;
  var p = document.getElementById('modalWPerformance').value;
  var e = document.getElementById('modalWExam').value;
  var d = document.getElementById('modalWDeportment').value;

  var customWeights = [];
  var customSum = 0;
  document.querySelectorAll('.custom-comp-row').forEach(function(r) {
    var nameEl = r.querySelector('.modal-custom-name');
    var pctEl = r.querySelector('.modal-custom-pct');
    var cName = nameEl ? nameEl.value.trim() : '';
    var cPct = pctEl ? (parseInt(pctEl.value) || 0) : 0;
    if(cName !== '') {
      customWeights.push({ name: cName, pct: cPct });
      customSum += cPct;
    }
  });

  var method = 'sum_of_points';
  var baseSelect = document.getElementById('modalBaseGradeSelect').value;
  var baseVal = baseSelect === 'custom' ? parseInt(document.getElementById('modalBaseGradeVal').value) || 0 : parseInt(baseSelect);

  var mid = parseInt(document.getElementById('modalTermMidterm').value) || 0;
  var fin = parseInt(document.getElementById('modalTermFinal').value) || 0;

  var compSum = (parseInt(a)||0) + (parseInt(w)||0) + (parseInt(p)||0) + (parseInt(e)||0) + (parseInt(d)||0) + customSum;
  var termSum = mid + fin;

  if (compSum !== 100 || termSum !== 100) {
    updateModalWeightsValidation();
    if (isManualClose) {
      alert('Weights must total exactly 100% before saving.');
    }
    return;
  }

  isSavingFormula = true;
  var applyBtn = document.getElementById('btnSaveModalWeights');
  if (applyBtn) applyBtn.disabled = true;

  $.post('class_record_handler.php', {
    action: 'save_weights',
    class_id: CLASS_ID,
    attendance_pct: a,
    written_pct: w,
    performance_pct: p,
    exam_pct: e,
    deportment_pct: d,
    grading_method: method,
    base_grade: baseVal,
    midterm_weight: mid,
    final_weight: fin,
    extra_weights: JSON.stringify(customWeights)
  }, function(r) {
    isSavingFormula = false;
    if (applyBtn) applyBtn.disabled = false;

    if (r.success) {
      hasSavedFormulaChanges = true;
      var now = new Date();
      var timeStr = now.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' });

      var footStatus = document.getElementById('modalFootStatus');
      var banner = document.getElementById('modalRealtimeBanner');
      var realtimeStatus = document.getElementById('modalRealtimeStatus');
      var realtimeTime = document.getElementById('modalRealtimeTime');

      if (footStatus) {
        footStatus.innerHTML = '<span style="color:#166534;"><i class="fa fa-check-circle" style="color:#10b981;"></i> Saved in real time (' + timeStr + ')</span>';
      }
      if (banner && realtimeStatus) {
        banner.style.background = '#f0fdf4';
        banner.style.borderColor = '#bbf7d0';
        realtimeStatus.innerHTML = '<i class="fa fa-check-circle" style="color:#10b981;"></i> Saved in real time';
        realtimeStatus.style.color = '#166534';
      }
      if (realtimeTime) {
        realtimeTime.textContent = timeStr;
      }

      if (isManualClose) {
        location.reload();
      }
    } else {
      var err = r.msg || 'Failed to save formula';
      var footStatus = document.getElementById('modalFootStatus');
      if (footStatus) {
        footStatus.innerHTML = '<span style="color:#dc2626;"><i class="fa fa-times-circle"></i> ' + escapeHtml(err) + '</span>';
      }
      if (isManualClose) {
        alert(err);
      }
    }
  }, 'json').fail(function() {
    isSavingFormula = false;
    if (applyBtn) applyBtn.disabled = false;
    var footStatus = document.getElementById('modalFootStatus');
    if (footStatus) {
      footStatus.innerHTML = '<span style="color:#dc2626;"><i class="fa fa-times-circle"></i> Network error saving formula</span>';
    }
    if (isManualClose) {
      alert('Network error saving formula');
    }
  });
}

function forceSaveAndCloseFormula() {
  if (formulaSaveTimer) clearTimeout(formulaSaveTimer);
  executeSaveFormula(true);
}

// Bind real-time input listeners to all formula fields
['modalWAttendance','modalWWritten','modalWPerformance','modalWExam','modalWDeportment','modalBaseGradeVal','modalTermMidterm','modalTermFinal'].forEach(function(id) {
  var el = document.getElementById(id);
  if (el) {
    el.addEventListener('input', function() {
      if (this.type === 'number') {
        if (parseInt(this.value) > 100) this.value = 100;
        if (parseInt(this.value) < 0) this.value = 0;
      }
      if (id === 'modalBaseGradeVal') {
        updateFormulaExplanation();
      }
      triggerRealtimeFormulaSave();
    });
    el.addEventListener('change', function() {
      triggerRealtimeFormulaSave();
    });
  }
});

// Bug 10 fix: exportCSV used col.innerText which returns empty for <input> elements.
// Now reads input.value when available so score cells export correctly.
function exportCSV(tableId, filename) {
  var table = document.getElementById(tableId);
  if(!table) return;
  var rows = table.querySelectorAll('tr');
  var csv = [];
  rows.forEach(function(row) {
    var cols = row.querySelectorAll('th, td');
    var rowData = [];
    cols.forEach(function(col) {
      var inp = col.querySelector('input.score-input');
      var text = inp
        ? (inp.value !== '' ? inp.value : '')
        : col.innerText.replace(/\n/g,' ').trim();
      text = text.replace(/,/g,';');
      rowData.push('"' + text + '"');
    });
    csv.push(rowData.join(','));
  });
  var blob = new Blob([csv.join('\n')], {type:'text/csv'});
  var a = document.createElement('a');
  a.href = URL.createObjectURL(blob);
  a.download = filename + '_<?php echo $class_id; ?>.csv';
  a.click();
}

var ACTIVE_TERM = '<?php echo $term; ?>';
var IS_PUBLISHED = <?php echo $isGradesPublished ? 'true' : 'false'; ?>;

var _dialogCallback = null;

function showModernConfirm(opts) {
  var overlay = document.getElementById('customDialogOverlay');
  var iconWrap = document.getElementById('dialogIconWrap');
  var icon = document.getElementById('dialogIcon');
  var title = document.getElementById('dialogTitle');
  var desc = document.getElementById('dialogDesc');
  var cancelBtn = document.getElementById('dialogCancelBtn');
  var confirmBtn = document.getElementById('dialogConfirmBtn');

  iconWrap.className = 'dialog-icon-wrap ' + (opts.type || 'publish');
  icon.className = 'fa ' + (opts.icon || 'fa-paper-plane');
  title.textContent = opts.title || 'Confirm Action';
  desc.innerHTML = opts.desc || '';

  cancelBtn.style.display = opts.hideCancel ? 'none' : 'inline-flex';
  cancelBtn.textContent = opts.cancelText || 'Cancel';
  
  confirmBtn.className = 'dialog-btn ' + (opts.confirmClass || 'dialog-btn-confirm-publish');
  confirmBtn.innerHTML = (opts.confirmIcon ? '<i class="fa ' + opts.confirmIcon + '"></i> ' : '') + '<span>' + (opts.confirmText || 'Proceed') + '</span>';
  confirmBtn.disabled = false;

  _dialogCallback = opts.onConfirm;

  confirmBtn.onclick = function() {
    if (typeof _dialogCallback === 'function') {
      confirmBtn.disabled = true;
      confirmBtn.innerHTML = '<i class="fa fa-spinner fa-spin"></i> <span>Processing...</span>';
      _dialogCallback(function close() {
        closeCustomDialog();
      });
    } else {
      closeCustomDialog();
    }
  };

  overlay.classList.add('open');
}

function showModernAlert(opts) {
  showModernConfirm({
    type: opts.type || 'success',
    icon: opts.icon || (opts.type === 'error' ? 'fa-times' : 'fa-check'),
    title: opts.title || 'Notification',
    desc: opts.desc || '',
    confirmText: opts.confirmText || 'OK',
    confirmClass: opts.type === 'error' ? 'dialog-btn-confirm-hide' : 'dialog-btn-success',
    confirmIcon: 'fa-check',
    hideCancel: true,
    onConfirm: function(done) {
      done();
      if (typeof opts.onOk === 'function') opts.onOk();
    }
  });
}

function closeCustomDialog() {
  var overlay = document.getElementById('customDialogOverlay');
  if (overlay) overlay.classList.remove('open');
}

document.addEventListener('DOMContentLoaded', function() {
  var dlg = document.getElementById('customDialogOverlay');
  if (dlg) {
    dlg.addEventListener('click', function(e) {
      if (e.target === this) {
        closeCustomDialog();
      }
    });
  }
});

function togglePublishGrades(shouldPublish) {
  if (IS_READ_ONLY) return false;
  var termLabel = (ACTIVE_TERM === 'midterm' ? 'Midterm' : (ACTIVE_TERM === 'final' ? 'Final' : 'Semestral / General'));
  
  if (shouldPublish) {
    showModernConfirm({
      type: 'publish',
      icon: 'fa-paper-plane',
      title: 'Send ' + termLabel + ' Grades?',
      desc: 'This will send all calculated <strong>' + termLabel + '</strong> grades to the students in this class. Students will immediately be able to view their official grades in their portal.',
      confirmText: 'Yes, Send Grades',
      confirmClass: 'dialog-btn-confirm-publish',
      confirmIcon: 'fa-paper-plane',
      onConfirm: function(done) {
        $.post('class_record_handler.php', {
          action: 'publish_grades',
          class_id: CLASS_ID,
          term: ACTIVE_TERM
        }, function(r) {
          done();
          if (r.success) {
            showModernAlert({
              type: 'success',
              title: 'Grades Sent Successfully!',
              desc: 'Official ' + termLabel + ' grades have been published and are now visible to your students.',
              confirmText: 'Done',
              onOk: function() {
                location.reload();
              }
            });
          } else {
            showModernAlert({
              type: 'error',
              title: 'Failed to Send Grades',
              desc: r.msg || 'An error occurred while publishing grades. Please try again.',
              confirmText: 'Close'
            });
          }
        }, 'json').fail(function() {
          done();
          showModernAlert({
            type: 'error',
            title: 'Network Error',
            desc: 'Failed to connect to the server. Please check your connection and try again.',
            confirmText: 'Close'
          });
        });
      }
    });
  } else {
    showModernConfirm({
      type: 'hide',
      icon: 'fa-eye-slash',
      title: 'Hide ' + termLabel + ' Grades?',
      desc: 'This will unpublish and hide <strong>' + termLabel + '</strong> grades from the students in this class. Students will no longer see their published grade summary.',
      confirmText: 'Yes, Hide Grades',
      confirmClass: 'dialog-btn-confirm-hide',
      confirmIcon: 'fa-eye-slash',
      onConfirm: function(done) {
        $.post('class_record_handler.php', {
          action: 'hide_grades',
          class_id: CLASS_ID,
          term: ACTIVE_TERM
        }, function(r) {
          done();
          if (r.success) {
            showModernAlert({
              type: 'success',
              title: 'Grades Hidden',
              desc: termLabel + ' grades have been successfully hidden from the students.',
              confirmText: 'Done',
              onOk: function() {
                location.reload();
              }
            });
          } else {
            showModernAlert({
              type: 'error',
              title: 'Failed to Hide Grades',
              desc: r.msg || 'An error occurred while hiding grades. Please try again.',
              confirmText: 'Close'
            });
          }
        }, 'json').fail(function() {
          done();
          showModernAlert({
            type: 'error',
            title: 'Network Error',
            desc: 'Failed to connect to the server. Please check your connection and try again.',
            confirmText: 'Close'
          });
        });
      }
    });
  }
}

function publishTermGrades(){
  togglePublishGrades(!IS_PUBLISHED);
}

function openSidebar(){ document.getElementById('sidebar').classList.add('open'); document.getElementById('sidebarOverlay').classList.add('active'); }
function closeSidebar(){ document.getElementById('sidebar').classList.remove('open'); document.getElementById('sidebarOverlay').classList.remove('active'); }
</script>
</body>
</html>
