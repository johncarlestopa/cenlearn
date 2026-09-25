<?php
if (session_status() === PHP_SESSION_NONE) session_start();
include '../includes/conn.php';
if(empty($_SESSION['user'])){ header('Location: ' . cenlearn_base_url() . '/'); exit; }
$user = $_SESSION['user'];
$uc   = $conn->real_escape_string($user['user_code']);
$id   = intval($_GET['id'] ?? 0);
if(!$id) die('Invalid');

$q = $conn->query("SELECT s.*, a.class_id, a.teacher_code FROM assignment_submissions s JOIN assignments a ON s.assignment_id=a.id WHERE s.id=$id");
if($q->num_rows === 0) die('Not found');
$sub = $q->fetch_assoc();

$role = strtoupper($user['user_group'] ?? '');
$dept = $conn->real_escape_string($user['department'] ?? '');

// Permission check
$hasAccess = false;
if ($sub['student_code'] === $user['user_code']) {
    $hasAccess = true;
}
if ($sub['teacher_code'] === $user['user_code']) {
    $hasAccess = true;
}
if (in_array($role, ['ADMIN', 'SUPERADMIN'])) {
    $hasAccess = true;
}
if (!$hasAccess && (in_array($role, ['HEAD', 'DEPT_HEAD']) || $role === 'ADMIN')) {
    if (!empty($sub['teacher_code'])) {
        $tDeptQ = $conn->query("SELECT department FROM users WHERE user_code='{$sub['teacher_code']}' LIMIT 1");
        if ($tDeptQ && $tRow = $tDeptQ->fetch_assoc()) {
            if (!empty($tRow['department']) && $tRow['department'] === $user['department']) {
                $hasAccess = true;
            }
        }
    }
    if (!$hasAccess && !empty($sub['class_id'])) {
        $cDeptQ = $conn->query("SELECT c.id FROM classes c JOIN users u ON c.teacher_code=u.user_code WHERE c.id={$sub['class_id']} AND u.department='$dept' LIMIT 1");
        if ($cDeptQ && $cDeptQ->num_rows > 0) {
            $hasAccess = true;
        }
    }
}
if (!$hasAccess && !empty($sub['class_id'])) {
    $cTeachQ = $conn->query("SELECT id FROM classes WHERE id={$sub['class_id']} AND teacher_code='$uc' LIMIT 1");
    if ($cTeachQ && $cTeachQ->num_rows > 0) {
        $hasAccess = true;
    }
}

if (!$hasAccess) die('Access denied');
if (!$sub['file_name']) die('No file attached');

$path = __DIR__.'/../uploads/submissions/'.$sub['file_name'];
if (!file_exists($path)) die('File not found on server');

$ext = strtolower(pathinfo($sub['original_name'] ?: $sub['file_name'], PATHINFO_EXTENSION));
$inline = !empty($_GET['inline']) || !empty($_GET['view']);

$mimeTypes = [
    'pdf'  => 'application/pdf',
    'png'  => 'image/png',
    'jpg'  => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'gif'  => 'image/gif',
    'webp' => 'image/webp',
    'svg'  => 'image/svg+xml',
    'txt'  => 'text/plain; charset=UTF-8',
    'mp4'  => 'video/mp4',
    'webm' => 'video/webm',
    'mp3'  => 'audio/mpeg',
    'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
];
$mime = $mimeTypes[$ext] ?? 'application/octet-stream';

header('Content-Type: ' . $mime);
header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . addslashes($sub['original_name']) . '"');
header('Content-Length: ' . filesize($path));
header('Pragma: no-cache');
readfile($path);
exit;
