<?php
session_start();
include '../includes/conn.php';
header('Content-Type: application/json');

if(empty($_SESSION['user'])){
    echo json_encode(['success'=>false,'msg'=>'Not logged in']); exit;
}

$user = $_SESSION['user'];

if(strtoupper($user['user_group']) !== 'TEACHER'){
    echo json_encode(['success'=>false,'msg'=>'Only teachers can upload modules']); exit;
}

// Ensure table exists
$conn->query("CREATE TABLE IF NOT EXISTS `class_modules` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `class_id` int(11) NOT NULL,
    `uploaded_by` varchar(50) NOT NULL,
    `title` varchar(200) NOT NULL,
    `filename` varchar(255) NOT NULL,
    `original_name` varchar(255) NOT NULL,
    `file_size` int(11) DEFAULT 0,
    `topic` varchar(200) DEFAULT NULL,
    `uploaded_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `class_id` (`class_id`),
    KEY `topic` (`topic`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
safeAddColumns($conn, 'class_modules', ['topic' => 'varchar(200) DEFAULT NULL AFTER `original_name`']);

$class_id = intval($_POST['class_id'] ?? 0);
$title    = trim($_POST['title'] ?? '');
$topic    = trim($_POST['topic'] ?? '');

if(!$class_id || !$title){
    echo json_encode(['success'=>false,'msg'=>'Class and title are required']); exit;
}

// Verify teacher owns this class
$tc = $conn->real_escape_string($user['user_code']);
$q  = $conn->query("SELECT id FROM classes WHERE id=$class_id AND teacher_code='$tc'");
if($q->num_rows === 0){
    echo json_encode(['success'=>false,'msg'=>'Unauthorized']); exit;
}

if(empty($_FILES['file']['name'])){
    echo json_encode(['success'=>false,'msg'=>'No file selected']); exit;
}

$allowed = ['pdf','doc','docx','ppt','pptx','xls','xlsx','txt','zip','png','jpg','jpeg'];
$orig    = $_FILES['file']['name'];
$ext     = strtolower(pathinfo($orig, PATHINFO_EXTENSION));

if(!in_array($ext, $allowed)){
    echo json_encode(['success'=>false,'msg'=>'File type not allowed']); exit;
}

if($_FILES['file']['size'] > 20 * 1024 * 1024){
    echo json_encode(['success'=>false,'msg'=>'File too large (max 20MB)']); exit;
}

$filename = uniqid('mod_').'.'.$ext;
$uploadDir = __DIR__.'/../uploads/modules/';
if(!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);
$dest = $uploadDir.$filename;

if(!move_uploaded_file($_FILES['file']['tmp_name'], $dest)){
    echo json_encode(['success'=>false,'msg'=>'Upload failed. Check server permissions.']); exit;
}

$t  = $conn->real_escape_string($title);
$fn = $conn->real_escape_string($filename);
$on = $conn->real_escape_string($orig);
$sz = intval($_FILES['file']['size']);

$topic_escaped = $conn->real_escape_string($topic);

$conn->query("INSERT INTO class_modules (class_id,uploaded_by,title,filename,original_name,file_size,topic)
              VALUES ($class_id,'$tc','$t','$fn','$on',$sz,'$topic_escaped')");
$module_id = $conn->insert_id;

// Trigger AI material concept extraction
require_once __DIR__.'/material_analyzer.php';
analyzeAndStoreMaterialContent($conn, $class_id, $module_id, $t, $fn, $dest);

// Auto-sync into class_syllabus (deduplicated)
require_once __DIR__.'/syllabus_handler.php';
syncClassMaterialsToSyllabus($conn, $class_id, $tc);

echo json_encode(['success'=>true,'msg'=>'Module uploaded and AI-analyzed successfully']);
?>
