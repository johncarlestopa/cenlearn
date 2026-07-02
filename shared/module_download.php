<?php
session_start();
include '../includes/conn.php';

if(empty($_SESSION['user'])){
    header('location: index.php'); exit;
}

$user = $_SESSION['user'];
$id   = intval($_GET['id'] ?? 0);

if(!$id){ die('Invalid request'); }

// Get module info
$q = $conn->query("SELECT * FROM class_modules WHERE id=$id");
if($q->num_rows === 0){ die('File not found'); }
$mod = $q->fetch_assoc();

// Check user is a member of this class
$uc  = $conn->real_escape_string($user['user_code']);
$cid = intval($mod['class_id']);
$chk = $conn->query("SELECT id FROM class_members WHERE class_id=$cid AND user_code='$uc'");
if($chk->num_rows === 0){ die('Access denied'); }

$filepath = __DIR__.'/../uploads/modules/'.$mod['filename'];
if(!file_exists($filepath)){ die('File not found on server'); }

header('Content-Description: File Transfer');
header('Content-Type: application/octet-stream');
header('Content-Disposition: attachment; filename="'.addslashes($mod['original_name']).'"');
header('Content-Length: '.filesize($filepath));
header('Pragma: no-cache');
readfile($filepath);
exit;
?>
