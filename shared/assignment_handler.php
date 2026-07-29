<?php
session_start();
include '../includes/conn.php';
header('Content-Type: application/json');

if(empty($_SESSION['user'])){ echo json_encode(['success'=>false,'msg'=>'Not logged in']); exit; }
$user = $_SESSION['user'];
$conn->query("CREATE TABLE IF NOT EXISTS `assignments` (`id` int(11) NOT NULL AUTO_INCREMENT,`class_id` int(11) NOT NULL,`teacher_code` varchar(50) NOT NULL,`title` varchar(200) NOT NULL,`instructions` text DEFAULT NULL,`points` int(11) DEFAULT 100,`due_date` datetime DEFAULT NULL,`created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,`term` varchar(20) NOT NULL DEFAULT 'midterm',PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
safeAddColumns($conn, 'assignments', ['term' => "varchar(20) NOT NULL DEFAULT 'midterm'"]);

$conn->query("CREATE TABLE IF NOT EXISTS `assignment_submissions` (`id` int(11) NOT NULL AUTO_INCREMENT,`assignment_id` int(11) NOT NULL,`student_code` varchar(50) NOT NULL,`file_name` varchar(255) DEFAULT NULL,`original_name` varchar(255) DEFAULT NULL,`file_size` int(11) DEFAULT NULL,`remarks` text DEFAULT NULL,`grade` decimal(5,2) DEFAULT NULL,`submitted_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY (`id`),UNIQUE KEY `assign_student` (`assignment_id`,`student_code`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$conn->query("CREATE TABLE IF NOT EXISTS `class_record_columns` (`id` int(11) NOT NULL AUTO_INCREMENT,`class_id` int(11) NOT NULL,`component` enum('written','performance','exam') NOT NULL,`title` varchar(100) NOT NULL,`max_score` decimal(6,2) NOT NULL DEFAULT 100,`sort_order` int(11) DEFAULT 0,`created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,`session_id` int(11) DEFAULT NULL,`term` varchar(20) NOT NULL DEFAULT 'midterm',`quiz_id` int(11) DEFAULT NULL,`assignment_id` int(11) DEFAULT NULL,PRIMARY KEY (`id`),KEY `class_id` (`class_id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
safeAddColumns($conn, 'class_record_columns', [
    'assignment_id' => "int(11) DEFAULT NULL",
    'term' => "varchar(20) NOT NULL DEFAULT 'midterm'"
]);
$conn->query("CREATE TABLE IF NOT EXISTS `class_record_scores` (`id` int(11) NOT NULL AUTO_INCREMENT,`column_id` int(11) NOT NULL,`class_id` int(11) NOT NULL,`student_code` varchar(50) NOT NULL,`score` decimal(6,2) DEFAULT NULL,PRIMARY KEY (`id`),UNIQUE KEY `col_student` (`column_id`,`student_code`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$uc     = $conn->real_escape_string($user['user_code']);
$role   = strtoupper($user['user_group']);
$action = $_POST['action'] ?? $_GET['action'] ?? '';

// ── Teacher: Create Assignment ────────────────────────────────────────────
if($action === 'create' && $role === 'TEACHER'){
    $class_id    = intval($_POST['class_id'] ?? 0);
    $title       = trim($_POST['title'] ?? '');
    $instructions= trim($_POST['instructions'] ?? '');
    $points      = intval($_POST['points'] ?? 100);
    $due_date    = trim($_POST['due_date'] ?? '');

    if(!$class_id || !$title){ echo json_encode(['success'=>false,'msg'=>'Title is required']); exit; }

    // Verify ownership
    $q = $conn->query("SELECT id FROM classes WHERE id=$class_id AND teacher_code='$uc'");
    if($q->num_rows === 0){ echo json_encode(['success'=>false,'msg'=>'Unauthorized']); exit; }

    $t  = $conn->real_escape_string($title);
    $ins= $conn->real_escape_string($instructions);
    $due_clean = str_replace('T', ' ', $due_date);
    $due_ts    = strtotime($due_clean);
    $dd = ($due_ts !== false && !empty($due_date)) ? "'".date('Y-m-d H:i:s', $due_ts)."'" : 'NULL';
    $term = $conn->real_escape_string(trim($_POST['term'] ?? 'midterm'));
    if(!in_array($term, ['midterm','final','none'])) $term = 'midterm';

    $conn->query("INSERT INTO assignments (class_id,teacher_code,title,instructions,points,due_date,term)
                  VALUES ($class_id,'$uc','$t','$ins',$points,$dd,'$term')");
    $assignment_id = $conn->insert_id;

    // Auto-create a class_record_columns entry for this assignment (if term is not 'none')
    // Component = 'performance' (assignments are performance tasks)
    if($term !== 'none'){
        $asColTitle = $conn->real_escape_string($title);
        $colCheck = $conn->query("SELECT id FROM class_record_columns WHERE class_id=$class_id AND assignment_id=$assignment_id LIMIT 1");
        if(!$colCheck || $colCheck->num_rows === 0){
            $conn->query("INSERT INTO class_record_columns (class_id, component, title, max_score, sort_order, term, assignment_id)
                          VALUES ($class_id, 'performance', '$asColTitle', $points, 0, '$term', $assignment_id)");
        }
    }

    echo json_encode(['success'=>true,'msg'=>'Assignment created','id'=>$assignment_id]);
    exit;
}

// ── Teacher: Delete Assignment ────────────────────────────────────────────
if($action === 'delete' && $role === 'TEACHER'){
    $id = intval($_POST['id'] ?? 0);
    $q  = $conn->query("SELECT id FROM assignments WHERE id=$id AND teacher_code='$uc'");
    if($q->num_rows === 0){ echo json_encode(['success'=>false,'msg'=>'Not found']); exit; }
    // Delete submission files
    $subs = $conn->query("SELECT file_name FROM assignment_submissions WHERE assignment_id=$id");
    while($s = $subs->fetch_assoc()){
        if($s['file_name']) @unlink(__DIR__.'/../uploads/submissions/'.$s['file_name']);
    }
    $conn->query("DELETE FROM assignment_submissions WHERE assignment_id=$id");
    
    // Clean up class record columns and scores
    $colQ = $conn->query("SELECT id FROM class_record_columns WHERE assignment_id=$id");
    if($colQ && $colQ->num_rows > 0) {
        $colId = intval($colQ->fetch_assoc()['id']);
        $conn->query("DELETE FROM class_record_scores WHERE column_id=$colId");
        $conn->query("DELETE FROM class_record_columns WHERE id=$colId");
    }

    $conn->query("DELETE FROM assignments WHERE id=$id");
    echo json_encode(['success'=>true]);
    exit;
}

// ── Teacher: Get Assignment Submissions ────────────────────────────────────
if(($action === 'get_submissions' || $action === 'get_submissions_json') && $role === 'TEACHER'){
    $assignment_id = intval($_GET['assignment_id'] ?? $_POST['assignment_id'] ?? 0);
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
    echo json_encode(['success'=>true, 'submissions'=>$subs]);
    exit;
}

// ── Teacher: Grade Submission ─────────────────────────────────────────────
if($action === 'grade' && $role === 'TEACHER'){
    $sub_id = intval($_POST['sub_id'] ?? 0);
    $grade  = floatval($_POST['grade'] ?? 0);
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

    echo json_encode(['success'=>true]);
    exit;
}

// ── Student: Submit Assignment ────────────────────────────────────────────
if($action === 'submit' && $role === 'STUDENT'){
    $assign_id = intval($_POST['assignment_id'] ?? 0);
    $remarks   = trim($_POST['remarks'] ?? '');

    if(!$assign_id){ echo json_encode(['success'=>false,'msg'=>'Invalid assignment']); exit; }

    // Check already submitted
    $chk = $conn->query("SELECT id FROM assignment_submissions WHERE assignment_id=$assign_id AND student_code='$uc'");
    if($chk->num_rows > 0){ echo json_encode(['success'=>false,'msg'=>'Already submitted']); exit; }

    $file_name = null; $orig_name = null; $file_size = 0;

    if(!empty($_FILES['file']['name'])){
        $allowed = ['pdf','doc','docx','ppt','pptx','xls','xlsx','txt','zip','png','jpg','jpeg'];
        $orig    = $_FILES['file']['name'];
        $ext     = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
        if(!in_array($ext, $allowed)){ echo json_encode(['success'=>false,'msg'=>'File type not allowed']); exit; }
        if($_FILES['file']['size'] > 20*1024*1024){ echo json_encode(['success'=>false,'msg'=>'Max 20MB']); exit; }
        $file_name = uniqid('sub_').'.'.$ext;
        $uploadDir = __DIR__.'/../uploads/submissions/';
        if(!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);
        if(!move_uploaded_file($_FILES['file']['tmp_name'], $uploadDir.$file_name)){
            echo json_encode(['success'=>false,'msg'=>'Upload failed']); exit;
        }
        $orig_name = $orig;
        $file_size = intval($_FILES['file']['size']);
    }

    $fn  = $file_name ? "'".$conn->real_escape_string($file_name)."'" : 'NULL';
    $on  = $orig_name ? "'".$conn->real_escape_string($orig_name)."'" : 'NULL';
    $rem = $conn->real_escape_string($remarks);

    $conn->query("INSERT INTO assignment_submissions (assignment_id,student_code,file_name,original_name,file_size,remarks)
                  VALUES ($assign_id,'$uc',$fn,$on,$file_size,'$rem')");
    echo json_encode(['success'=>true,'msg'=>'Assignment submitted successfully']);
    exit;
}

echo json_encode(['success'=>false,'msg'=>'Invalid action']);
