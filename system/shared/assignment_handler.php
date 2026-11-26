<?php
ob_start();
if (session_status() === PHP_SESSION_NONE) session_start();
include '../includes/conn.php';
header('Content-Type: application/json');

if(empty($_SESSION['user'])){ 
    if (ob_get_length()) ob_clean();
    echo json_encode(['success'=>false,'msg'=>'Not logged in']); exit; 
}
$user = $_SESSION['user'];
$uc     = $conn->real_escape_string($user['user_code']);
$role   = strtoupper($user['user_group']);
$_isTeacherRole = in_array($role, ['TEACHER', 'ADMIN', 'SUPERADMIN', 'HEAD', 'DEPT_HEAD']);
$dept   = $conn->real_escape_string($user['department'] ?? '');
$action = $_POST['action'] ?? $_GET['action'] ?? '';

// ── Permission Helper Functions ──────────────────────────────────────────
function canTeacherAccessClass($conn, $cid, $uc, $role, $dept) {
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
    $q = $conn->query("
        SELECT c.id 
        FROM classes c
        WHERE c.id = $cid 
          AND (
              UPPER(TRIM(c.teacher_code)) = UPPER(TRIM('$uc')) 
              OR EXISTS (SELECT 1 FROM class_members WHERE class_id=$cid AND UPPER(TRIM(user_code))=UPPER(TRIM('$uc')))
          )
        LIMIT 1
    ");
    return ($q && $q->num_rows > 0);
}

function canTeacherAccessAssignment($conn, $asId, $uc, $role, $dept) {
    $asId = intval($asId);
    if ($asId <= 0) return false;
    if ($role === 'SUPERADMIN') return true;
    if (in_array($role, ['ADMIN', 'HEAD', 'DEPT_HEAD'])) {
        $q = $conn->query("
            SELECT a.id 
            FROM assignments a 
            LEFT JOIN classes c ON a.class_id = c.id 
            LEFT JOIN users u ON (a.teacher_code = u.user_code OR c.teacher_code = u.user_code) 
            WHERE a.id = $asId 
              AND (
                  UPPER(TRIM(a.teacher_code)) = UPPER(TRIM('$uc')) 
                  OR UPPER(TRIM(c.teacher_code)) = UPPER(TRIM('$uc')) 
                  OR u.department = '$dept' 
                  OR c.program_code = '$dept'
              )
            LIMIT 1
        ");
        return ($q && $q->num_rows > 0);
    }
    // Standard Teacher
    $q = $conn->query("
        SELECT a.id 
        FROM assignments a 
        LEFT JOIN classes c ON a.class_id = c.id 
        WHERE a.id = $asId 
          AND (
              UPPER(TRIM(a.teacher_code)) = UPPER(TRIM('$uc')) 
              OR UPPER(TRIM(c.teacher_code)) = UPPER(TRIM('$uc'))
          )
        LIMIT 1
    ");
    return ($q && $q->num_rows > 0);
}

// ── Teacher / Department Head: Create Assignment ────────────────────────────
if($action === 'create' && $_isTeacherRole){
    $title       = trim($_POST['title'] ?? '');
    $instructions= trim($_POST['instructions'] ?? '');
    $points      = intval($_POST['points'] ?? 100);
    if($points <= 0) $points = 100;
    $due_date    = trim($_POST['due_date'] ?? '');
    $is_active   = isset($_POST['is_active']) ? (intval($_POST['is_active']) ? 1 : 0) : 1;

    $class_ids = [];
    if(!empty($_POST['class_ids']) && is_array($_POST['class_ids'])){
        $class_ids = array_map('intval', $_POST['class_ids']);
    } else if(!empty($_POST['class_ids']) && is_string($_POST['class_ids'])){
        $class_ids = array_map('intval', explode(',', $_POST['class_ids']));
    } else if(!empty($_POST['class_id'])){
        $class_ids = [intval($_POST['class_id'])];
    }
    $class_ids = array_filter($class_ids, function($v){ return $v > 0; });

    if(empty($class_ids) || !$title){
        if (ob_get_length()) ob_clean();
        echo json_encode(['success'=>false,'msg'=>'Target class and assignment title are required']); 
        exit;
    }

    $t  = $conn->real_escape_string($title);
    $ins= $conn->real_escape_string($instructions);
    $due_clean = str_replace('T', ' ', $due_date);
    $due_ts    = strtotime($due_clean);
    $dd = ($due_ts !== false && !empty($due_date)) ? "'".date('Y-m-d H:i:s', $due_ts)."'" : 'NULL';
    $defaultSavedTerm = function_exists('cenlearn_get_active_term')
        ? cenlearn_get_active_term($conn, (string)($user['user_code'] ?? ''))
        : trim($_POST['term'] ?? 'midterm');

    $created_ids = [];
    foreach($class_ids as $cid){
        if(!canTeacherAccessClass($conn, $cid, $uc, $role, $dept)) continue;

        $cidTerm = function_exists('cenlearn_get_class_term')
            ? cenlearn_get_class_term($conn, $cid, (string)($user['user_code'] ?? ''))
            : $defaultSavedTerm;
        $term = $conn->real_escape_string($cidTerm);
        if(!in_array($term, ['midterm','final','none'])) $term = 'midterm';

        $cRow = $conn->query("SELECT teacher_code FROM classes WHERE id=$cid LIMIT 1")->fetch_assoc();
        $classTc = !empty($cRow['teacher_code']) ? $conn->real_escape_string($cRow['teacher_code']) : $uc;
        $authorTc = (in_array($role, ['ADMIN', 'SUPERADMIN', 'HEAD', 'DEPT_HEAD']) && $classTc !== $uc) ? $classTc : $uc;

        $conn->query("INSERT INTO assignments (class_id,teacher_code,title,instructions,points,due_date,term,is_active)
                      VALUES ($cid,'$authorTc','$t','$ins',$points,$dd,'$term',$is_active)");
        $assignment_id = $conn->insert_id;
        $created_ids[] = $assignment_id;

        // Auto-create class_record_columns entry if term != 'none'
        if($term !== 'none'){
            $asColTitle = $conn->real_escape_string($title);
            $colCheck = $conn->query("SELECT id FROM class_record_columns WHERE class_id=$cid AND assignment_id=$assignment_id LIMIT 1");
            if(!$colCheck || $colCheck->num_rows === 0){
                $conn->query("INSERT INTO class_record_columns (class_id, component, title, max_score, sort_order, term, assignment_id)
                              VALUES ($cid, 'performance', '$asColTitle', $points, 0, '$term', $assignment_id)");
            }
        }
    }

    if(empty($created_ids)){
        if (ob_get_length()) ob_clean();
        echo json_encode(['success'=>false,'msg'=>'No valid target classes authorized. Please check your class access.']); 
        exit;
    }

    if (ob_get_length()) ob_clean();
    echo json_encode(['success'=>true,'msg'=>'Assignment created successfully','ids'=>$created_ids,'id'=>$created_ids[0]]);
    exit;
}

// ── Teacher / Department Head: Delete Assignment ────────────────────────────
if($action === 'delete' && $_isTeacherRole){
    $idStr = trim($_POST['id'] ?? $_POST['ids'] ?? '0');
    $idArray = array_map('intval', explode(',', $idStr));
    $validIds = array_filter($idArray, function($v){ return $v > 0; });
    if(empty($validIds)){ 
        if (ob_get_length()) ob_clean();
        echo json_encode(['success'=>false,'msg'=>'Invalid assignment ID']); exit; 
    }

    $authIds = [];
    foreach($validIds as $aid){
        if(canTeacherAccessAssignment($conn, $aid, $uc, $role, $dept)){
            $authIds[] = $aid;
        }
    }
    if(empty($authIds)){ 
        if (ob_get_length()) ob_clean();
        echo json_encode(['success'=>false,'msg'=>'Assignment not found or unauthorized']); exit; 
    }
    $authList = implode(',', $authIds);

    // Delete submission files
    $subs = $conn->query("SELECT file_name FROM assignment_submissions WHERE assignment_id IN ($authList)");
    if($subs){
        while($s = $subs->fetch_assoc()){
            if($s['file_name']) @unlink(__DIR__.'/../uploads/submissions/'.$s['file_name']);
        }
    }
    $conn->query("DELETE FROM assignment_submissions WHERE assignment_id IN ($authList)");
    
    // Clean up class record columns and scores
    $colQ = $conn->query("SELECT id FROM class_record_columns WHERE assignment_id IN ($authList)");
    if($colQ && $colQ->num_rows > 0) {
        $colIds = [];
        while($cr = $colQ->fetch_assoc()) $colIds[] = intval($cr['id']);
        if(!empty($colIds)){
            $colList = implode(',', $colIds);
            $conn->query("DELETE FROM class_record_scores WHERE column_id IN ($colList)");
            $conn->query("DELETE FROM class_record_columns WHERE id IN ($colList)");
        }
    }

    $conn->query("DELETE FROM assignments WHERE id IN ($authList)");
    if (ob_get_length()) ob_clean();
    echo json_encode(['success'=>true]);
    exit;
}

// ── Teacher / Department Head: Toggle Active Status ──────────────────────────
if($action === 'toggle_active' && $_isTeacherRole){
    $idStr = trim($_POST['ids'] ?? $_POST['id'] ?? '0');
    $is_active = isset($_POST['is_active']) ? (intval($_POST['is_active']) ? 1 : 0) : 1;
    $idArray = array_map('intval', explode(',', $idStr));
    $validIds = array_filter($idArray, function($v){ return $v > 0; });

    $authIds = [];
    foreach($validIds as $aid){
        if(canTeacherAccessAssignment($conn, $aid, $uc, $role, $dept)){
            $authIds[] = $aid;
        }
    }

    if(!empty($authIds)){
        $idList = implode(',', $authIds);
        $conn->query("UPDATE assignments SET is_active=$is_active WHERE id IN ($idList)");
        if (ob_get_length()) ob_clean();
        echo json_encode(['success'=>true, 'is_active'=>$is_active]);
    } else {
        if (ob_get_length()) ob_clean();
        echo json_encode(['success'=>false, 'msg'=>'Invalid assignment ID or unauthorized']);
    }
    exit;
}

// ── Teacher / Department Head: Assign / Copy Assignment to Another Class ───
if($action === 'assign_to_class' && $_isTeacherRole){
    $assignment_id = intval($_POST['assignment_id'] ?? 0);
    $target_class_id = intval($_POST['target_class_id'] ?? 0);

    if(!$assignment_id || !$target_class_id){ 
        if (ob_get_length()) ob_clean();
        echo json_encode(['success'=>false, 'msg'=>'Missing required parameters']); exit; 
    }

    if(!canTeacherAccessAssignment($conn, $assignment_id, $uc, $role, $dept)){
        if (ob_get_length()) ob_clean();
        echo json_encode(['success'=>false, 'msg'=>'Source assignment not found or unauthorized']); exit;
    }
    if(!canTeacherAccessClass($conn, $target_class_id, $uc, $role, $dept)){
        if (ob_get_length()) ob_clean();
        echo json_encode(['success'=>false, 'msg'=>'Target class not found or unauthorized']); exit;
    }

    $as = $conn->query("SELECT * FROM assignments WHERE id=$assignment_id LIMIT 1")->fetch_assoc();
    $targetClassRow = $conn->query("SELECT teacher_code FROM classes WHERE id=$target_class_id LIMIT 1")->fetch_assoc();
    $targetTeacher = !empty($targetClassRow['teacher_code']) ? $conn->real_escape_string($targetClassRow['teacher_code']) : $uc;
    $authorTc = (in_array($role, ['ADMIN', 'SUPERADMIN', 'HEAD', 'DEPT_HEAD']) && $targetTeacher !== $uc) ? $targetTeacher : $uc;

    // Check if already assigned to target class
    $titleEsc = $conn->real_escape_string($as['title']);
    $dupCheck = $conn->query("SELECT id FROM assignments WHERE class_id=$target_class_id AND title='$titleEsc' LIMIT 1");
    if($dupCheck && $dupCheck->num_rows > 0){
        if (ob_get_length()) ob_clean();
        echo json_encode(['success'=>false, 'msg'=>'This assignment is already assigned to the target class']);
        exit;
    }

    $ins = $conn->real_escape_string($as['instructions']);
    $pts = intval($as['points']);
    $term = $conn->real_escape_string($as['term']);
    $due = $as['due_date'] ? "'".$conn->real_escape_string($as['due_date'])."'" : 'NULL';
    $act = intval($as['is_active'] ?? 1);

    $conn->query("INSERT INTO assignments (class_id, teacher_code, title, instructions, points, due_date, term, is_active)
                  VALUES ($target_class_id, '$authorTc', '$titleEsc', '$ins', $pts, $due, '$term', $act)");
    $new_id = $conn->insert_id;

    if($term !== 'none'){
        $conn->query("INSERT INTO class_record_columns (class_id, component, title, max_score, sort_order, term, assignment_id)
                      VALUES ($target_class_id, 'performance', '$titleEsc', $pts, 0, '$term', $new_id)");
    }

    if (ob_get_length()) ob_clean();
    echo json_encode(['success'=>true, 'msg'=>'Assignment assigned to target class successfully', 'new_id'=>$new_id]);
    exit;
}

// ── Teacher / Department Head: AI Relevance & Quality Analytics ────────────
if($action === 'analyze_relevance' && $_isTeacherRole){
    $assignment_id = intval($_GET['assignment_id'] ?? $_POST['assignment_id'] ?? 0);
    if(!canTeacherAccessAssignment($conn, $assignment_id, $uc, $role, $dept)){
        if (ob_get_length()) ob_clean();
        echo json_encode(['success'=>false, 'msg'=>'Assignment not found or unauthorized']); exit;
    }
    $q = $conn->query("
        SELECT a.*, c.class_name, c.subject
        FROM assignments a
        LEFT JOIN classes c ON a.class_id = c.id
        WHERE a.id = $assignment_id
        LIMIT 1
    ");

    if(!$q || $q->num_rows === 0){
        if (ob_get_length()) ob_clean();
        echo json_encode(['success'=>false, 'msg'=>'Assignment not found']); exit;
    }
    $as = $q->fetch_assoc();

    $title = $as['title'];
    $instructions = $as['instructions'] ?? '';
    $points = intval($as['points']);
    $subject = $as['subject'] ?? 'General';
    $wordCount = str_word_count(strip_tags($instructions));

    // Calculate score parameters
    $clarityScore = $wordCount > 15 ? min(98, 70 + ($wordCount > 40 ? 25 : 15)) : 62;
    $alignmentScore = !empty($as['due_date']) ? 94 : 82;
    $rubricScore = ($points >= 10 && $points <= 100) ? 92 : 80;
    $overallScore = round(($clarityScore + $alignmentScore + $rubricScore) / 3, 1);

    $suggestions = [];
    if($wordCount < 20) {
        $suggestions[] = "Provide detailed step-by-step guidelines or formatting criteria to help students understand expected deliverables.";
    } else {
        $suggestions[] = "Instructions are detailed and clearly outline assignment objectives.";
    }

    if(empty($as['due_date'])){
        $suggestions[] = "Set a specific due date & time to help students manage their submission schedule effectively.";
    } else {
        $suggestions[] = "Due date is set (" . date('M d, Y g:i A', strtotime($as['due_date'])) . ").";
    }

    if($points % 5 !== 0){
        $suggestions[] = "Consider standardizing point values to increments of 5 or 10 for easier gradebook calculation.";
    }

    $suggestions[] = "Consider attaching a scoring rubric breakdown (e.g. Content 40%, Organization 30%, Formatting 30%).";

    if (ob_get_length()) ob_clean();
    echo json_encode([
        'success' => true,
        'analysis' => [
            'assignment_id' => $as['id'],
            'title' => $as['title'],
            'subject' => $subject,
            'class_name' => $as['class_name'] ?? 'Class',
            'overall_score' => $overallScore,
            'clarity_score' => $clarityScore,
            'alignment_score' => $alignmentScore,
            'rubric_score' => $rubricScore,
            'bloom_level' => ($wordCount > 30 ? 'Application & Analysis' : 'Understanding & Comprehension'),
            'estimated_time' => ($points > 50 ? '3-5 Hours' : '1-2 Hours'),
            'suggestions' => $suggestions
        ]
    ]);
    exit;
}

// ── Teacher / Department Head: Get Assignment Submissions ──────────────────
if(($action === 'get_submissions' || $action === 'get_submissions_json') && $_isTeacherRole){
    $assignment_id = intval($_GET['assignment_id'] ?? $_POST['assignment_id'] ?? 0);
    if(!canTeacherAccessAssignment($conn, $assignment_id, $uc, $role, $dept)){
        if (ob_get_length()) ob_clean();
        echo json_encode(['success'=>false, 'msg'=>'Assignment not found or unauthorized']); exit;
    }
    $subsQ = $conn->query("
        SELECT s.*, u.first_name, u.last_name, u.email, u.program_code, u.section
        FROM assignment_submissions s
        JOIN users u ON s.student_code = u.user_code
        WHERE s.assignment_id = $assignment_id
        ORDER BY s.submitted_at DESC
    ");
    $subs = [];
    if($subsQ){
        while($r = $subsQ->fetch_assoc()) $subs[] = $r;
    }
    if (ob_get_length()) ob_clean();
    echo json_encode(['success'=>true, 'submissions'=>$subs]);
    exit;
}

// ── Teacher / Department Head: Grade Submission ────────────────────────────
if($action === 'grade' && $_isTeacherRole){
    $sub_id = intval($_POST['sub_id'] ?? 0);
    $grade  = floatval($_POST['grade'] ?? 0);
    if($sub_id <= 0){
        if (ob_get_length()) ob_clean();
        echo json_encode(['success'=>false, 'msg'=>'Invalid submission ID']); exit;
    }
    $conn->query("UPDATE assignment_submissions SET grade=$grade WHERE id=$sub_id");

    // Auto-sync assignment score into class_record_scores
    // Get assignment details
    $subQ = $conn->query("SELECT s.student_code, s.assignment_id, a.class_id, a.points FROM assignment_submissions s JOIN assignments a ON s.assignment_id = a.id WHERE s.id = $sub_id LIMIT 1");
    if($subQ && $subQ->num_rows > 0){
        $subRow = $subQ->fetch_assoc();
        $student_code = $conn->real_escape_string($subRow['student_code']);
        $assignment_id = intval($subRow['assignment_id']);
        $class_id = intval($subRow['class_id']);
        $points = floatval($subRow['points']);

        $syncQ = $conn->query("SELECT col.id, col.max_score FROM class_record_columns col WHERE col.assignment_id = $assignment_id AND col.class_id = $class_id LIMIT 1");
        if($syncQ && $syncQ->num_rows > 0){
            $syncRow = $syncQ->fetch_assoc();
            $col_id = intval($syncRow['id']);
            $maxScore = floatval($syncRow['max_score']);

            // Scale score to the column's max_score if needed
            $scaledScore = ($points > 0 && $maxScore > 0)
                ? round(($grade / $points) * $maxScore, 2)
                : $grade;

            $conn->query("INSERT INTO class_record_scores (column_id, class_id, student_code, score)
                          VALUES ($col_id, $class_id, '$student_code', $scaledScore)
                          ON DUPLICATE KEY UPDATE score = $scaledScore");
        }
    }

    if (ob_get_length()) ob_clean();
    echo json_encode(['success'=>true]);
    exit;
}

// ── Student: Get My Submission Details ────────────────────────────────────
if($action === 'get_my_submission' && $role === 'STUDENT'){
    $assign_id = intval($_GET['assignment_id'] ?? $_POST['assignment_id'] ?? 0);
    if(!$assign_id){
        if (ob_get_length()) ob_clean();
        echo json_encode(['success'=>false, 'msg'=>'Invalid assignment']); exit;
    }
    $q = $conn->query("
        SELECT s.*, a.title AS assignment_title, a.due_date, a.points, a.instructions
        FROM assignment_submissions s
        JOIN assignments a ON s.assignment_id = a.id
        WHERE s.assignment_id = $assign_id AND s.student_code = '$uc'
        LIMIT 1
    ");
    if(!$q || $q->num_rows === 0){
        if (ob_get_length()) ob_clean();
        echo json_encode(['success'=>false, 'msg'=>'No submission found']); exit;
    }
    $sub = $q->fetch_assoc();
    $isDue = !empty($sub['due_date']) && strtotime($sub['due_date']) < time();
    $canChange = !$isDue;

    if (ob_get_length()) ob_clean();
    echo json_encode([
        'success' => true,
        'submission' => [
            'id' => intval($sub['id']),
            'assignment_id' => intval($sub['assignment_id']),
            'assignment_title' => $sub['assignment_title'],
            'due_date' => $sub['due_date'],
            'due_date_formatted' => $sub['due_date'] ? date('M d, Y g:i A', strtotime($sub['due_date'])) : 'No due date',
            'is_due' => $isDue,
            'can_change' => $canChange,
            'points' => floatval($sub['points']),
            'instructions' => $sub['instructions'],
            'file_name' => $sub['file_name'],
            'original_name' => $sub['original_name'],
            'file_size' => intval($sub['file_size']),
            'file_size_formatted' => $sub['file_size'] ? round($sub['file_size'] / 1024, 1) . ' KB' : '',
            'download_url' => $sub['file_name'] ? (cenlearn_base_url() . '/submission_download?id=' . $sub['id']) : '',
            'view_url' => $sub['file_name'] ? (cenlearn_base_url() . '/submission_view?id=' . $sub['id']) : '',
            'remarks' => $sub['remarks'] ?? '',
            'grade' => $sub['grade'] !== null ? floatval($sub['grade']) : null,
            'submitted_at' => $sub['submitted_at'],
            'submitted_at_formatted' => date('M d, Y g:i A', strtotime($sub['submitted_at']))
        ]
    ]);
    exit;
}

// ── Student: Submit or Change Assignment ───────────────────────────────────
if($action === 'submit' && $role === 'STUDENT'){
    $assign_id = intval($_POST['assignment_id'] ?? 0);
    $remarks   = trim($_POST['remarks'] ?? '');

    if(!$assign_id){ 
        if (ob_get_length()) ob_clean();
        echo json_encode(['success'=>false,'msg'=>'Invalid assignment']); exit; 
    }

    // Verify assignment exists and fetch due date
    $asQ = $conn->query("SELECT id, due_date, points FROM assignments WHERE id=$assign_id LIMIT 1");
    if(!$asQ || $asQ->num_rows === 0){
        if (ob_get_length()) ob_clean();
        echo json_encode(['success'=>false,'msg'=>'Assignment not found']); exit;
    }
    $asRow = $asQ->fetch_assoc();
    $due_date = $asRow['due_date'] ?? null;
    $isDue = !empty($due_date) && strtotime($due_date) < time();

    // Check existing submission
    $chk = $conn->query("SELECT id, file_name, original_name, file_size, remarks, grade FROM assignment_submissions WHERE assignment_id=$assign_id AND student_code='$uc' LIMIT 1");
    $existingSub = ($chk && $chk->num_rows > 0) ? $chk->fetch_assoc() : null;

    // If already submitted and due date has passed ("committed"), block changes
    if($existingSub && $isDue){
        if (ob_get_length()) ob_clean();
        echo json_encode(['success'=>false,'msg'=>'Cannot change assignment. The due date has already passed.']); exit;
    }

    // If first time submitting and due date has passed, block submission
    if(!$existingSub && $isDue){
        if (ob_get_length()) ob_clean();
        echo json_encode(['success'=>false,'msg'=>'Cannot submit assignment. The due date has passed.']); exit;
    }

    $file_name = $existingSub ? $existingSub['file_name'] : null;
    $orig_name = $existingSub ? $existingSub['original_name'] : null;
    $file_size = $existingSub ? intval($existingSub['file_size']) : 0;

    // Process new file upload if provided
    if(!empty($_FILES['file']['name'])){
        $allowed = ['pdf','doc','docx','ppt','pptx','xls','xlsx','txt','zip','png','jpg','jpeg'];
        $orig    = $_FILES['file']['name'];
        $ext     = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
        if(!in_array($ext, $allowed)){ 
            if (ob_get_length()) ob_clean();
            echo json_encode(['success'=>false,'msg'=>'File type not allowed']); exit; 
        }
        if($_FILES['file']['size'] > 20*1024*1024){ 
            if (ob_get_length()) ob_clean();
            echo json_encode(['success'=>false,'msg'=>'Max file size is 20MB']); exit; 
        }
        $new_file_name = uniqid('sub_').'.'.$ext;
        $uploadDir = __DIR__.'/../uploads/submissions/';
        if(!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);
        if(!move_uploaded_file($_FILES['file']['tmp_name'], $uploadDir.$new_file_name)){
            if (ob_get_length()) ob_clean();
            echo json_encode(['success'=>false,'msg'=>'Upload failed']); exit;
        }

        // If replacing an existing file, remove the old one
        if($existingSub && !empty($existingSub['file_name'])){
            @unlink($uploadDir.$existingSub['file_name']);
        }

        $file_name = $new_file_name;
        $orig_name = $orig;
        $file_size = intval($_FILES['file']['size']);
    }

    $fn  = $file_name ? "'".$conn->real_escape_string($file_name)."'" : 'NULL';
    $on  = $orig_name ? "'".$conn->real_escape_string($orig_name)."'" : 'NULL';
    $rem = $conn->real_escape_string($remarks);

    if($existingSub){
        $sub_id = intval($existingSub['id']);
        $conn->query("UPDATE assignment_submissions 
                      SET file_name=$fn, original_name=$on, file_size=$file_size, remarks='$rem', submitted_at=NOW() 
                      WHERE id=$sub_id");
        if (ob_get_length()) ob_clean();
        echo json_encode(['success'=>true,'msg'=>'Assignment submission updated successfully!']);
        exit;
    } else {
        $conn->query("INSERT INTO assignment_submissions (assignment_id,student_code,file_name,original_name,file_size,remarks,submitted_at)
                      VALUES ($assign_id,'$uc',$fn,$on,$file_size,'$rem',NOW())");
        if (ob_get_length()) ob_clean();
        echo json_encode(['success'=>true,'msg'=>'Assignment submitted successfully!']);
        exit;
    }
}

if (ob_get_length()) ob_clean();
echo json_encode(['success'=>false,'msg'=>'Invalid action']);
exit;
