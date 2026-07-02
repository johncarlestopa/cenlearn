<?php
session_start();
include '../includes/conn.php';
header('Content-Type: application/json');

if(empty($_SESSION['user'])){ echo json_encode(['success'=>false,'msg'=>'Not logged in']); exit; }
$user = $_SESSION['user'];
$conn->query("CREATE TABLE IF NOT EXISTS `assignments` (`id` int(11) NOT NULL AUTO_INCREMENT,`class_id` int(11) NOT NULL,`teacher_code` varchar(50) NOT NULL,`title` varchar(200) NOT NULL,`instructions` text DEFAULT NULL,`points` int(11) DEFAULT 100,`due_date` datetime DEFAULT NULL,`created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$conn->query("CREATE TABLE IF NOT EXISTS `assignment_submissions` (`id` int(11) NOT NULL AUTO_INCREMENT,`assignment_id` int(11) NOT NULL,`student_code` varchar(50) NOT NULL,`file_name` varchar(255) DEFAULT NULL,`original_name` varchar(255) DEFAULT NULL,`file_size` int(11) DEFAULT NULL,`remarks` text DEFAULT NULL,`grade` decimal(5,2) DEFAULT NULL,`submitted_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY (`id`),UNIQUE KEY `assign_student` (`assignment_id`,`student_code`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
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
    $dd = $due_date ? "'".$conn->real_escape_string($due_date)."'" : 'NULL';

    $conn->query("INSERT INTO assignments (class_id,teacher_code,title,instructions,points,due_date)
                  VALUES ($class_id,'$uc','$t','$ins',$points,$dd)");
    echo json_encode(['success'=>true,'msg'=>'Assignment created','id'=>$conn->insert_id]);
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
    $conn->query("DELETE FROM assignments WHERE id=$id");
    echo json_encode(['success'=>true]);
    exit;
}

// ── Teacher: Grade Submission ─────────────────────────────────────────────
if($action === 'grade' && $role === 'TEACHER'){
    $sub_id = intval($_POST['sub_id'] ?? 0);
    $grade  = floatval($_POST['grade'] ?? 0);
    $conn->query("UPDATE assignment_submissions SET grade=$grade WHERE id=$sub_id");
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
