<?php
session_start();
include '../includes/conn.php';

if(empty($_SESSION['user'])){ header('location: ../index.php'); exit; }

$user     = $_SESSION['user'];
$id       = intval($_GET['id'] ?? 0);
$class_id = intval($_GET['class_id'] ?? 0);

if(!$id){ header('location: ../teacher/dashboard.php'); exit; }

$uc = $conn->real_escape_string($user['user_code']);
$q  = $conn->query("SELECT m.*, c.teacher_code FROM class_modules m JOIN classes c ON m.class_id=c.id WHERE m.id=$id");

if($q->num_rows > 0){
    $m = $q->fetch_assoc();
    if($m['teacher_code'] === $user['user_code']){
        @unlink(__DIR__.'/../uploads/modules/'.$m['filename']);
        $conn->query("DELETE FROM class_modules WHERE id=$id");
    }
}

header('location: class_view.php?id='.$class_id);
exit;
?>
