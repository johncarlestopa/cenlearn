<?php
if (session_status() === PHP_SESSION_NONE) session_start();
include '../includes/conn.php';
require_once __DIR__ . '/grading_engine.php';

// Run migrations
safeAddColumns($conn, 'class_record_columns', [
    'term' => "varchar(20) NOT NULL DEFAULT 'midterm'",
    'is_f2f' => 'tinyint(1) NOT NULL DEFAULT 0'
]);
safeAddColumns($conn, 'class_record_weights', [
    'attendance_pct' => 'int(11) NOT NULL DEFAULT 10',
    'deportment_pct' => 'int(11) NOT NULL DEFAULT 10',
    'grading_method' => "varchar(20) NOT NULL DEFAULT 'sum_of_points'",
    'base_grade' => 'int(11) NOT NULL DEFAULT 0',
    'midterm_weight' => 'int(11) NOT NULL DEFAULT 40',
    'final_weight' => 'int(11) NOT NULL DEFAULT 60'
]);
$conn->query("CREATE TABLE IF NOT EXISTS `published_grades` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `class_id` int(11) NOT NULL,
  `term` varchar(20) NOT NULL,
  `student_code` varchar(50) NOT NULL,
  `grade` decimal(6,2) DEFAULT NULL,
  `transmuted` varchar(10) DEFAULT NULL,
  `remarks` varchar(20) DEFAULT NULL,
  `published_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `class_term_student` (`class_id`,`term`,`student_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

header('Content-Type: application/json');

if(empty($_SESSION['user'])){ echo json_encode(['success'=>false,'msg'=>'Not logged in']); exit; }
$user = $_SESSION['user'];
$tc   = $conn->real_escape_string($user['user_code']);
$role = strtoupper($user['user_group'] ?? '');
if(!in_array($role, ['TEACHER', 'ADMIN', 'SUPERADMIN'])){ echo json_encode(['success'=>false,'msg'=>'Unauthorized']); exit; }

$action   = $_POST['action'] ?? $_GET['action'] ?? '';
$class_id = intval($_POST['class_id'] ?? $_GET['class_id'] ?? 0);

// Verify ownership / authorization
if($class_id){
    if ($role === 'SUPERADMIN') {
        $chk = $conn->query("SELECT id FROM classes WHERE id=$class_id");
    } elseif ($role === 'ADMIN') {
        $dept = $conn->real_escape_string($user['department'] ?? '');
        $chk = $conn->query("SELECT c.id, c.teacher_code FROM classes c LEFT JOIN users u ON UPPER(TRIM(c.teacher_code)) = UPPER(TRIM(u.user_code)) WHERE c.id=$class_id AND (c.teacher_code='$tc' OR u.department='$dept' OR c.program_code='$dept')");
    } else {
        $chk = $conn->query("SELECT id FROM classes WHERE id=$class_id AND teacher_code='$tc'");
    }
    if(!$chk || $chk->num_rows === 0){ echo json_encode(['success'=>false,'msg'=>'Unauthorized']); exit; }

    if ($role === 'ADMIN') {
        $cRow = $chk->fetch_assoc();
        if (strcasecmp(trim($cRow['teacher_code'] ?? ''), trim($tc)) !== 0) {
            echo json_encode(['success'=>false,'msg'=>'Class record is in read-only mode for Department Head.']);
            exit;
        }
    }
}

// ── Add column ────────────────────────────────────────────────────────────
if($action === 'add_column'){
    $comp      = $conn->real_escape_string($_POST['component'] ?? 'written');
    $title     = $conn->real_escape_string(trim($_POST['title'] ?? ''));
    $max_score = floatval($_POST['max_score'] ?? 100);
    if($max_score <= 0) $max_score = 100; // Bug 8 fix: prevent division-by-zero in grade calculation
    $term      = $conn->real_escape_string($_POST['term'] ?? 'midterm');
    if(!in_array($term, ['midterm', 'final'])) $term = 'midterm';
    if (function_exists('cenlearn_set_class_term')) {
        cenlearn_set_class_term($conn, $class_id, $term, (string)($user['user_code'] ?? ''));
    }
    if(!$title){ echo json_encode(['success'=>false,'msg'=>'Title required']); exit; }
    $conn->query("INSERT INTO class_record_columns (class_id,component,title,max_score,term) VALUES ($class_id,'$comp','$title',$max_score,'$term')");
    echo json_encode(['success'=>true,'id'=>$conn->insert_id]);
    exit;
}

// ── Add F2F column ────────────────────────────────────────────────────────
if($action === 'add_f2f_column'){
    $title     = $conn->real_escape_string(trim($_POST['title'] ?? ''));
    $term      = $conn->real_escape_string($_POST['term'] ?? 'midterm');
    $date      = $conn->real_escape_string($_POST['date'] ?? date('Y-m-d'));
    if(!in_array($term, ['midterm', 'final'])) $term = 'midterm';
    if (function_exists('cenlearn_set_class_term')) {
        cenlearn_set_class_term($conn, $class_id, $term, (string)($user['user_code'] ?? ''));
    }
    if(!$title){ echo json_encode(['success'=>false,'msg'=>'Title required']); exit; }
    
    $created_at = $date . ' ' . date('H:i:s');
    $displayTitle = date('M d', strtotime($date));
    
    // Also create in class_attendance_sessions to maintain exact date connection
    $conn->query("INSERT INTO class_attendance_sessions (class_id, teacher_code, title, attendance_date, term)
                  VALUES ($class_id, '$tc', '$title', '$date', '$term')");
    $att_sess_id = $conn->insert_id;
    
    $conn->query("INSERT INTO class_record_columns (class_id, component, title, max_score, term, session_id, attendance_session_id, is_f2f, created_at)
                  VALUES ($class_id, 'attendance', '$displayTitle', 2.00, '$term', $att_sess_id, $att_sess_id, 1, '$created_at')");
    echo json_encode(['success'=>true,'id'=>$conn->insert_id]);
    exit;
}

// ── Update Column Max Score ───────────────────────────────────────────────
if($action === 'update_max_score'){
    $col_id = intval($_POST['col_id'] ?? 0);
    $max_score = floatval($_POST['max_score'] ?? 100);
    if($max_score <= 0) $max_score = 100;

    $colQ = $conn->query("SELECT id, max_score, component, quiz_id, assignment_id FROM class_record_columns WHERE id=$col_id AND class_id=$class_id LIMIT 1");
    if(!$colQ || $colQ->num_rows === 0){
        echo json_encode(['success'=>false, 'msg'=>'Column not found']);
        exit;
    }
    $colRow = $colQ->fetch_assoc();
    $old_max = floatval($colRow['max_score'] ?? 0);
    $quiz_id = intval($colRow['quiz_id'] ?? 0);
    $assignment_id = intval($colRow['assignment_id'] ?? 0);

    // Update column max score
    $conn->query("UPDATE class_record_columns SET max_score=$max_score WHERE id=$col_id AND class_id=$class_id");

    if($quiz_id > 0){
        // Rescale quiz submissions to new column max score
        $subsQ = $conn->query("SELECT student_code, score, total_points FROM quiz_submissions WHERE quiz_id=$quiz_id");
        if($subsQ && $subsQ->num_rows > 0){
            while($sub = $subsQ->fetch_assoc()){
                $sub_uc = $conn->real_escape_string($sub['student_code']);
                $sub_score = floatval($sub['score']);
                $sub_total = floatval($sub['total_points']);
                $scaled = ($sub_total > 0 && $max_score > 0) ? round(($sub_score / $sub_total) * $max_score, 2) : $sub_score;
                if($scaled > $max_score) $scaled = $max_score;
                $conn->query("INSERT INTO class_record_scores (column_id, class_id, student_code, score)
                              VALUES ($col_id, $class_id, '$sub_uc', $scaled)
                              ON DUPLICATE KEY UPDATE score = $scaled");
            }
        } elseif($old_max > 0 && $old_max != $max_score){
            $conn->query("UPDATE class_record_scores 
                          SET score = LEAST($max_score, GREATEST(0, ROUND((score / $old_max) * $max_score, 2))) 
                          WHERE column_id = $col_id AND score IS NOT NULL");
        }
    } elseif($assignment_id > 0){
        // Rescale assignment submissions to new column max score
        $asInfo = $conn->query("SELECT points FROM assignments WHERE id=$assignment_id LIMIT 1")->fetch_assoc();
        $asPoints = floatval($asInfo['points'] ?? 0);
        $subsQ = $conn->query("SELECT student_code, grade FROM assignment_submissions WHERE assignment_id=$assignment_id AND grade IS NOT NULL");
        if($subsQ && $subsQ->num_rows > 0){
            while($sub = $subsQ->fetch_assoc()){
                $sub_uc = $conn->real_escape_string($sub['student_code']);
                $sub_grade = floatval($sub['grade']);
                $scaled = ($asPoints > 0 && $max_score > 0) ? round(($sub_grade / $asPoints) * $max_score, 2) : $sub_grade;
                if($scaled > $max_score) $scaled = $max_score;
                $conn->query("INSERT INTO class_record_scores (column_id, class_id, student_code, score)
                              VALUES ($col_id, $class_id, '$sub_uc', $scaled)
                              ON DUPLICATE KEY UPDATE score = $scaled");
            }
        } elseif($old_max > 0 && $old_max != $max_score){
            $conn->query("UPDATE class_record_scores 
                          SET score = LEAST($max_score, GREATEST(0, ROUND((score / $old_max) * $max_score, 2))) 
                          WHERE column_id = $col_id AND score IS NOT NULL");
        }
    } else {
        // Manual Performance Task, Exam, Quiz, Deportment, or Custom Component:
        // Proportionally rescale all existing scores when max_score changes!
        if($old_max > 0 && $old_max != $max_score){
            $conn->query("UPDATE class_record_scores 
                          SET score = LEAST($max_score, GREATEST(0, ROUND((score / $old_max) * $max_score, 2))) 
                          WHERE column_id = $col_id AND score IS NOT NULL");
        }
    }

    // Safety clamp: strictly ensure no scores exceed new max_score
    $conn->query("UPDATE class_record_scores SET score=$max_score WHERE column_id=$col_id AND score > $max_score");

    echo json_encode(['success'=>true, 'max_score'=>$max_score]);
    exit;
}

// ── Delete column ─────────────────────────────────────────────────────────
if($action === 'delete_column'){
    $col_id = intval($_POST['col_id'] ?? 0);
    $colRow = $conn->query("SELECT attendance_session_id, session_id, is_f2f FROM class_record_columns WHERE id=$col_id AND class_id=$class_id LIMIT 1")->fetch_assoc();
    $asid = intval($colRow['attendance_session_id'] ?? ($colRow['is_f2f'] ? $colRow['session_id'] : 0));
    if($asid > 0){
        $conn->query("DELETE FROM class_attendance_records WHERE session_id=$asid");
        $conn->query("DELETE FROM class_attendance_sessions WHERE id=$asid AND class_id=$class_id");
    }
    $conn->query("DELETE FROM class_record_scores WHERE column_id=$col_id");
    $conn->query("DELETE FROM class_record_columns WHERE id=$col_id AND class_id=$class_id");
    echo json_encode(['success'=>true]);
    exit;
}

// ── Save score ────────────────────────────────────────────────────────────
if($action === 'save_score'){
    $col_id  = intval($_POST['col_id'] ?? 0);
    $stu     = $conn->real_escape_string($_POST['student_code'] ?? '');
    $rawScore = $_POST['score'] ?? '';
    $statusParam = strtolower(trim($_POST['status'] ?? ''));

    // Fetch column details and max_score to prevent over-grading
    $colRow = $conn->query("SELECT max_score, attendance_session_id, session_id, is_f2f FROM class_record_columns WHERE id=$col_id AND class_id=$class_id LIMIT 1")->fetch_assoc();
    $colMax = floatval($colRow['max_score'] ?? 100);
    if($colMax <= 0) $colMax = 100;

    if($rawScore === '' || $rawScore === null){
        $score = 'NULL';
    } else {
        $numScore = floatval($rawScore);
        if($numScore < 0) $numScore = 0.00;
        if($numScore > $colMax) $numScore = $colMax; // Strictly clamp to column max score
        $score = $numScore;
    }

    // Bug 2 fix: class_id was missing — caused silent INSERT failure since column is NOT NULL
    $conn->query("INSERT INTO class_record_scores (column_id,class_id,student_code,score) VALUES ($col_id,$class_id,'$stu',$score)
                  ON DUPLICATE KEY UPDATE score=$score");
    $asid = intval($colRow['attendance_session_id'] ?? ($colRow['is_f2f'] ? $colRow['session_id'] : 0));
    $liveSid = intval(!empty($colRow['is_f2f']) ? 0 : ($colRow['session_id'] ?? 0));
    if($asid > 0 && $score !== 'NULL'){
        if(in_array($statusParam, ['present', 'late', 'absent', 'excused'])) {
            $status = $statusParam;
        } else {
            $status = ($score >= 1.50) ? 'present' : (($score >= 0.50) ? 'late' : 'absent');
        }
        $conn->query("INSERT INTO class_attendance_records (session_id, class_id, student_code, status)
                      VALUES ($asid, $class_id, '$stu', '$status')
                      ON DUPLICATE KEY UPDATE status='$status'");

        if(!$liveSid) {
            $liveCheck = $conn->query("SELECT live_session_id FROM class_attendance_sessions WHERE id=$asid LIMIT 1");
            if($liveCheck && $lcRow = $liveCheck->fetch_assoc()){
                $liveSid = intval($lcRow['live_session_id'] ?? 0);
            }
        }
    }

    // Sync to live_attendance if linked to an online class
    if($liveSid > 0 && $score !== 'NULL'){
        $liveStatus = in_array($statusParam, ['present', 'late', 'absent']) ? $statusParam : (($score >= 1.50) ? 'present' : (($score >= 0.50) ? 'late' : 'absent'));
        $scoreNum = floatval($score);
        $conn->query("INSERT INTO live_attendance (session_id, student_code, status, score)
                      VALUES ($liveSid, '$stu', '$liveStatus', $scoreNum)
                      ON DUPLICATE KEY UPDATE status='$liveStatus', score=$scoreNum");
    }

    // Return updated real-time calculations for this student
    $term = trim($_POST['term'] ?? 'midterm');
    if(!in_array($term, ['midterm', 'final'])) $term = 'midterm';

    // Weights
    $wq = $conn->query("SELECT * FROM class_record_weights WHERE class_id=$class_id");
    $weights = $wq->num_rows > 0 ? array_merge(GradingEngine::DEFAULT_WEIGHTS, $wq->fetch_assoc()) : GradingEngine::DEFAULT_WEIGHTS;

    // Load columns for both terms
    $allColsQ = $conn->query("SELECT * FROM class_record_columns WHERE class_id=$class_id ORDER BY component, sort_order, id");
    $midColsByComp = ['written'=>[],'performance'=>[],'exam'=>[],'deportment'=>[],'attendance'=>[]];
    $finColsByComp = ['written'=>[],'performance'=>[],'exam'=>[],'deportment'=>[],'attendance'=>[]];
    while($col = $allColsQ->fetch_assoc()) {
        $cTerm = $col['term'] === 'final' ? 'final' : 'midterm';
        $comp = $col['component'];
        if($cTerm === 'final') {
            if($comp === 'deportment') $finColsByComp['deportment'][] = $col;
            elseif(!empty($col['session_id']) || $comp === 'attendance') $finColsByComp['attendance'][] = $col;
            else {
                if(!isset($finColsByComp[$comp])) $finColsByComp[$comp] = [];
                $finColsByComp[$comp][] = $col;
            }
        } else {
            if($comp === 'deportment') $midColsByComp['deportment'][] = $col;
            elseif(!empty($col['session_id']) || $comp === 'attendance') $midColsByComp['attendance'][] = $col;
            else {
                if(!isset($midColsByComp[$comp])) $midColsByComp[$comp] = [];
                $midColsByComp[$comp][] = $col;
            }
        }
    }

    // Fetch scores for this student
    $scoresQ = $conn->query("SELECT column_id, score FROM class_record_scores WHERE class_id=$class_id AND student_code='$stu'");
    $stuScores = [];
    while($sr = $scoresQ->fetch_assoc()) $stuScores[$sr['column_id']][$stu] = $sr['score'];

    $activeColsByComp = ($term === 'midterm') ? $midColsByComp : $finColsByComp;
    $gradeResult = GradingEngine::computeStudentGrade($stu, $activeColsByComp, $stuScores, $weights);
    $midGrade = GradingEngine::computeStudentGrade($stu, $midColsByComp, $stuScores, $weights);
    $finGrade = GradingEngine::computeStudentGrade($stu, $finColsByComp, $stuScores, $weights);

    $midVal = $midGrade['final'];
    $finVal = $finGrade['final'];
    $midPct = floatval($weights['midterm_weight'] ?? 40) / 100;
    $finPct = floatval($weights['final_weight'] ?? 60) / 100;
    $overall = null;
    if ($midVal !== null && $finVal !== null) $overall = round(($midVal * $midPct) + ($finVal * $finPct), 2);
    elseif ($midVal !== null) $overall = $midVal;
    elseif ($finVal !== null) $overall = $finVal;

    $effectiveGrade = ($term === 'midterm') ? $gradeResult['final'] : $overall;
    $transmutedScale = '—';
    if($effectiveGrade !== null) {
        $rVal = round(floatval($effectiveGrade));
        if($rVal >= 98) $transmutedScale = '1.00'; elseif($rVal >= 95) $transmutedScale = '1.25'; elseif($rVal >= 92) $transmutedScale = '1.50';
        elseif($rVal >= 89) $transmutedScale = '1.75'; elseif($rVal >= 86) $transmutedScale = '2.00'; elseif($rVal >= 83) $transmutedScale = '2.25';
        elseif($rVal >= 80) $transmutedScale = '2.50'; elseif($rVal >= 77) $transmutedScale = '2.75'; elseif($rVal >= 75) $transmutedScale = '3.00';
        else $transmutedScale = '5.00';
    }

    $remarks = ($effectiveGrade !== null) ? ($effectiveGrade >= 75 ? 'Passed' : 'Failed') : '—';
    $remarksColor = ($effectiveGrade !== null && $effectiveGrade >= 75) ? '#166534' : '#991b1b';
    $remarksBg = ($effectiveGrade !== null && $effectiveGrade >= 75) ? '#dcfce7' : '#fee2e2';

    // Return transmuted component grades for real-time display
    $compAverages = [];
    foreach(['written', 'performance', 'exam', 'deportment', 'attendance'] as $ck) {
        $compAverages[$ck] = $gradeResult['transmuted'][$ck] ?? null;
    }

    echo json_encode([
        'success'        => true,
        'student_code'   => $stu,
        'term_grade'     => $gradeResult['final'],
        'overall_grade'  => $overall,
        'transmuted'     => $transmutedScale,
        'remarks'        => $remarks,
        'remarks_color'  => $remarksColor,
        'remarks_bg'     => $remarksBg,
        'comp_averages'  => $compAverages,
        'components'     => $gradeResult['components']
    ]);
    exit;
}

// ── Save weights ──────────────────────────────────────────────────────────
if($action === 'save_weights'){
    $a  = intval($_POST['attendance_pct']  ?? 10);
    $w  = intval($_POST['written_pct']     ?? 20);
    $p  = intval($_POST['performance_pct'] ?? 20);
    $e  = intval($_POST['exam_pct']        ?? 40);
    $d  = intval($_POST['deportment_pct']  ?? 10);
    $method = $conn->real_escape_string($_POST['grading_method'] ?? 'sum_of_points');
    $base   = intval($_POST['base_grade'] ?? 50);
    $mid    = intval($_POST['midterm_weight'] ?? 40);
    $fin    = intval($_POST['final_weight'] ?? 60);

    $extraRaw = $_POST['extra_weights'] ?? '[]';
    $extras = json_decode($extraRaw, true);
    if(!is_array($extras)) $extras = [];
    $extraSum = array_sum(array_column($extras, 'pct'));
    if($a+$w+$p+$e+$d+$extraSum !== 100){ echo json_encode(['success'=>false,'msg'=>'Weights must total exactly 100%']); exit; }
    if($mid + $fin !== 100){ echo json_encode(['success'=>false,'msg'=>'Term weights must total exactly 100%']); exit; }

    $extraJson = $conn->real_escape_string(json_encode($extras));
    $conn->query("INSERT INTO class_record_weights (class_id,attendance_pct,written_pct,performance_pct,exam_pct,deportment_pct,extra_weights,grading_method,base_grade,midterm_weight,final_weight)
                  VALUES ($class_id,$a,$w,$p,$e,$d,'$extraJson','$method',$base,$mid,$fin)
                  ON DUPLICATE KEY UPDATE attendance_pct=$a,written_pct=$w,performance_pct=$p,exam_pct=$e,deportment_pct=$d,extra_weights='$extraJson',grading_method='$method',base_grade=$base,midterm_weight=$mid,final_weight=$fin");
    echo json_encode(['success'=>true]);
    exit;
}

// ── Hide / Unpublish Grades ───────────────────────────────────────────────
if($action === 'hide_grades' || $action === 'unpublish_grades'){
    $term = $conn->real_escape_string($_POST['term'] ?? 'midterm');
    if($term === 'general'){
        $conn->query("DELETE FROM published_grades WHERE class_id=$class_id");
    } else {
        if(!in_array($term, ['midterm', 'final'])) $term = 'midterm';
        $conn->query("DELETE FROM published_grades WHERE class_id=$class_id AND term='$term'");
    }
    echo json_encode(['success'=>true, 'msg'=>'Grades successfully hidden from students.']);
    exit;
}

// ── Publish Grades ────────────────────────────────────────────────────────
if($action === 'publish_grades'){
    $term = $conn->real_escape_string($_POST['term'] ?? 'midterm');
    if(!in_array($term, ['midterm', 'final', 'general'])) $term = 'midterm';

    // Fetch weights
    $wq = $conn->query("SELECT * FROM class_record_weights WHERE class_id=$class_id");
    $weights = $wq->num_rows > 0 ? array_merge(GradingEngine::DEFAULT_WEIGHTS, $wq->fetch_assoc()) : GradingEngine::DEFAULT_WEIGHTS;
    if(!isset($weights['midterm_weight'])) $weights['midterm_weight'] = 40;
    if(!isset($weights['final_weight'])) $weights['final_weight'] = 60;
    if(!isset($weights['extra_weights'])) $weights['extra_weights'] = '[]';

    // Fetch all columns
    $colsQ = $conn->query("SELECT * FROM class_record_columns WHERE class_id=$class_id ORDER BY component,sort_order,id");
    $columns = [];
    while($r = $colsQ->fetch_assoc()) $columns[] = $r;
    
    $midtermCols = array_filter($columns, fn($c) => $c['term'] === 'midterm');
    $finalCols   = array_filter($columns, fn($c) => $c['term'] === 'final');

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

    // Fetch scores
    $scoresQ = $conn->query("SELECT s.* FROM class_record_scores s JOIN class_record_columns col ON s.column_id=col.id WHERE col.class_id=$class_id");
    $scores = [];
    while($r = $scoresQ->fetch_assoc()) $scores[$r['column_id']][$r['student_code']] = $r['score'];

    // Fetch students safely including all enrolled members
    $students = $conn->query("
        SELECT cm.user_code,
               COALESCE(u.first_name, '') AS first_name,
               COALESCE(u.last_name, '') AS last_name
        FROM class_members cm
        LEFT JOIN users u ON cm.user_code = u.user_code AND (u.user_group = 'STUDENT' OR u.user_group IS NULL OR u.user_group = '')
        WHERE cm.class_id = $class_id AND cm.user_code != '$tc'
        GROUP BY cm.user_code
    ");

    if (!function_exists('_transmute')) {
        function _transmute($grade) {
            if($grade === null) return '—';
            $r = round(floatval($grade));
            if($r >= 98) return '1.00'; if($r >= 95) return '1.25'; if($r >= 92) return '1.50';
            if($r >= 89) return '1.75'; if($r >= 86) return '2.00'; if($r >= 83) return '2.25';
            if($r >= 80) return '2.50'; if($r >= 77) return '2.75'; if($r >= 75) return '3.00';
            return '5.00';
        }
    }

    if (!function_exists('_computeGrade')) {
        function _computeGrade($studentCode, $colsByComp, $scores, $weights) {
            $res = GradingEngine::computeStudentGrade($studentCode, $colsByComp, $scores, $weights);
            return $res['final'];
        }
    }

    $midPct = floatval($weights['midterm_weight'] ?? 40) / 100;
    $finPct = floatval($weights['final_weight'] ?? 60) / 100;

    $termsToPublish = ($term === 'general') ? ['midterm', 'final'] : [$term];

    while($s = $students->fetch_assoc()){
        $sc = $s['user_code'];
        $midVal = _computeGrade($sc, $midtermColsByComp, $scores, $weights);
        $finVal = _computeGrade($sc, $finalColsByComp, $scores, $weights);

        foreach($termsToPublish as $pubT) {
            if($pubT === 'midterm') {
                $gradeVal = $midVal;
            } else {
                if ($midVal !== null && $finVal !== null) {
                    $gradeVal = round(($midVal * $midPct) + ($finVal * $finPct), 2);
                } elseif ($midVal !== null) {
                    $gradeVal = $midVal;
                } elseif ($finVal !== null) {
                    $gradeVal = $finVal;
                } else {
                    $gradeVal = null;
                }
            }

            if($gradeVal !== null){
                $trans = _transmute($gradeVal);
                $rem   = round(floatval($gradeVal)) >= 75 ? 'Passed' : 'Failed';
                $conn->query("INSERT INTO published_grades (class_id,term,student_code,grade,transmuted,remarks,published_at)
                              VALUES ($class_id,'$pubT','$sc',$gradeVal,'$trans','$rem',NOW())
                              ON DUPLICATE KEY UPDATE grade=$gradeVal,transmuted='$trans',remarks='$rem',published_at=NOW()");
            }
        }
    }

    echo json_encode(['success'=>true]);
    exit;
}

echo json_encode(['success'=>false,'msg'=>'Invalid action']);
?>
