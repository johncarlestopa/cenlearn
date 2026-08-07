<?php
session_start();
include '../includes/conn.php';

if (empty($_SESSION['user'])) {
    header('location: ../index.php');
    exit;
}

$user = $_SESSION['user'];
$uc   = $conn->real_escape_string($user['user_code']);
$role = strtoupper($user['user_group'] ?? '');

$repo_id = intval($_GET['repo_id'] ?? 0);
$id      = intval($_GET['id']      ?? 0);
$raw     = intval($_GET['raw']     ?? 0);

if ($repo_id) {
    $q = $conn->query("SELECT * FROM material_repository WHERE id=$repo_id AND teacher_code='$uc'");
    if (!$q || $q->num_rows === 0) { die('File not found or access denied'); }
    $mod = $q->fetch_assoc();
} elseif ($id) {
    $q = $conn->query("SELECT * FROM class_modules WHERE id=$id");
    if (!$q || $q->num_rows === 0) { die('File not found'); }
    $mod = $q->fetch_assoc();
    
    $cid = intval($mod['class_id']);
    $isTeacher = in_array($role, ['TEACHER', 'ADMIN', 'SUPERADMIN']);
    
    if (!$isTeacher) {
        $chk = $conn->query("SELECT id FROM class_members WHERE class_id=$cid AND user_code='$uc'");
        if (!$chk || $chk->num_rows === 0) { die('Access denied'); }
    }
} else {
    die('Invalid request');
}

$filepath = __DIR__ . '/../uploads/modules/' . $mod['filename'];
if (!file_exists($filepath)) { die('File not found on server'); }

$filename = $mod['original_name'] ?? $mod['filename'];
$ext      = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

// Detect MIME type
$mimeTypes = [
    'pdf'  => 'application/pdf',
    'png'  => 'image/png',
    'jpg'  => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'gif'  => 'image/gif',
    'webp' => 'image/webp',
    'svg'  => 'image/svg+xml',
    'mp4'  => 'video/mp4',
    'webm' => 'video/webm',
    'mp3'  => 'audio/mpeg',
    'wav'  => 'audio/wav',
    'txt'  => 'text/plain',
    'html' => 'text/html',
    'css'  => 'text/css',
    'js'   => 'application/javascript',
    'json' => 'application/json',
];

$mime = $mimeTypes[$ext] ?? 'application/octet-stream';

// Stream raw content if raw=1 is set
if ($raw) {
    header('Content-Type: ' . $mime);
    header('Content-Disposition: inline; filename="' . addslashes($filename) . '"');
    header('Content-Length: ' . filesize($filepath));
    header('Cache-Control: public, max-age=3600');
    readfile($filepath);
    exit;
}

$isTeacher = (in_array($role, ['TEACHER', 'ADMIN', 'SUPERADMIN']));
$accent    = $isTeacher ? '#10b981' : '#1792bb';
$accentDk  = $isTeacher ? '#059669' : '#0f5f80';
$dashLink  = isset($cid) ? "class_view.php?id=$cid&tab=materials" : ($isTeacher ? '../teacher/dashboard.php' : '../student/dashboard.php');
$rawUrl    = "module_view.php?" . ($id ? "id=$id" : "repo_id=$repo_id") . "&raw=1";
$dlUrl     = "module_download.php?" . ($id ? "id=$id" : "repo_id=$repo_id");
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Module Viewer — <?php echo htmlspecialchars($filename); ?></title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="../bower_components/font-awesome/css/font-awesome.min.css">
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; padding: 0; font-family: 'Inter', sans-serif; background: #0f172a; color: #f8fafc; height: 100vh; display: flex; flex-direction: column; overflow: hidden; }
        .hdr { background: #1e293b; border-bottom: 1px solid #334155; height: 60px; padding: 0 24px; display: flex; align-items: center; justify-content: space-between; flex-shrink: 0; }
        .hdr-left { display: flex; align-items: center; gap: 14px; min-width: 0; }
        .hdr-icon { width: 38px; height: 38px; border-radius: 10px; background: rgba(255,255,255,0.08); display: flex; align-items: center; justify-content: center; flex-shrink: 0; color: <?php echo $accent; ?>; font-size: 18px; }
        .hdr-title { font-size: 15px; font-weight: 700; color: #fff; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .hdr-sub { font-size: 11px; color: #94a3b8; margin-top: 2px; }
        .hdr-right { display: flex; align-items: center; gap: 10px; flex-shrink: 0; }
        .btn { display: inline-flex; align-items: center; gap: 8px; padding: 8px 16px; border-radius: 8px; font-size: 13px; font-weight: 600; text-decoration: none; cursor: pointer; border: none; transition: background 0.15s; }
        .btn-ghost { background: rgba(255,255,255,0.08); color: #e2e8f0; }
        .btn-ghost:hover { background: rgba(255,255,255,0.16); color: #fff; }
        .btn-accent { background: <?php echo $accent; ?>; color: #fff; }
        .btn-accent:hover { opacity: 0.9; color: #fff; }
        .view-container { flex: 1; position: relative; background: #090d16; display: flex; align-items: center; justify-content: center; overflow: hidden; }
        iframe { width: 100%; height: 100%; border: none; background: #fff; }
        img { max-width: 95%; max-height: 95%; object-fit: contain; border-radius: 8px; box-shadow: 0 10px 30px rgba(0,0,0,0.5); }
        video, audio { max-width: 90%; max-height: 90%; border-radius: 8px; }
        .office-fallback { text-align: center; max-width: 480px; padding: 40px; background: #1e293b; border-radius: 16px; border: 1px solid #334155; }
        .office-fallback i { font-size: 48px; color: <?php echo $accent; ?>; margin-bottom: 16px; }
        .office-fallback h3 { font-size: 18px; margin: 0 0 8px; }
        .office-fallback p { font-size: 13px; color: #94a3b8; margin-bottom: 24px; line-height: 1.5; }
    </style>
</head>
<body>
    <div class="hdr">
        <div class="hdr-left">
            <div class="hdr-icon"><i class="fa fa-file-text-o"></i></div>
            <div>
                <div class="hdr-title"><?php echo htmlspecialchars($mod['title'] ?? $filename); ?></div>
                <div class="hdr-sub"><?php echo htmlspecialchars($filename); ?> &bull; <?php echo strtoupper($ext); ?></div>
            </div>
        </div>
        <div class="hdr-right">
            <a href="<?php echo $dashLink; ?>" class="btn btn-ghost"><i class="fa fa-arrow-left"></i> Back</a>
            <a href="<?php echo $rawUrl; ?>" target="_blank" class="btn btn-ghost"><i class="fa fa-external-link"></i> Open Direct</a>
            <a href="<?php echo $dlUrl; ?>" class="btn btn-accent"><i class="fa fa-download"></i> Download</a>
        </div>
    </div>

    <div class="view-container">
        <?php if ($ext === 'pdf'): ?>
            <iframe src="<?php echo $rawUrl; ?>"></iframe>
        <?php elseif (in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'webp', 'svg'])): ?>
            <img src="<?php echo $rawUrl; ?>" alt="Module Preview">
        <?php elseif (in_array($ext, ['mp4', 'webm'])): ?>
            <video controls autoplay src="<?php echo $rawUrl; ?>"></video>
        <?php elseif (in_array($ext, ['mp3', 'wav'])): ?>
            <audio controls src="<?php echo $rawUrl; ?>"></audio>
        <?php elseif (in_array($ext, ['txt', 'html', 'json', 'css', 'js'])): ?>
            <iframe src="<?php echo $rawUrl; ?>"></iframe>
        <?php else: ?>
            <div class="office-fallback">
                <i class="fa fa-file-word-o"></i>
                <h3>Preview Document</h3>
                <p>This file type (<strong>.<?php echo htmlspecialchars($ext); ?></strong>) can be opened in Office or downloaded directly to your device.</p>
                <div style="display:flex;gap:10px;justify-content:center;">
                    <a href="<?php echo $rawUrl; ?>" target="_blank" class="btn btn-ghost"><i class="fa fa-eye"></i> Try Browser View</a>
                    <a href="<?php echo $dlUrl; ?>" class="btn btn-accent"><i class="fa fa-download"></i> Download File</a>
                </div>
            </div>
        <?php endif; ?>
    </div>
</body>
</html>
