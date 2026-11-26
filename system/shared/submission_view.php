<?php
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../includes/conn.php';

if (empty($_SESSION['user'])) {
    header('Location: ' . cenlearn_base_url() . '/');
    exit;
}

$user = $_SESSION['user'];
$uc   = $conn->real_escape_string($user['user_code'] ?? '');
$role = strtoupper($user['user_group'] ?? '');
$dept = $conn->real_escape_string($user['department'] ?? '');

$id       = intval($_GET['id'] ?? 0);
$raw      = intval($_GET['raw'] ?? 0);
$embedded = intval($_GET['embedded'] ?? 0);

if (!$id) {
    die('Invalid submission ID');
}

// Fetch submission details with assignment, student, and class info
$q = $conn->query("
    SELECT s.*, 
           a.title AS assignment_title, 
           a.points AS assignment_points, 
           a.class_id, 
           a.teacher_code,
           u.first_name, 
           u.last_name, 
           u.program_code, 
           u.section,
           c.class_name, 
           c.class_code,
           c.subject
    FROM assignment_submissions s
    JOIN assignments a ON s.assignment_id = a.id
    LEFT JOIN users u ON s.student_code = u.user_code
    LEFT JOIN classes c ON a.class_id = c.id
    WHERE s.id = $id
    LIMIT 1
");

if (!$q || $q->num_rows === 0) {
    die('Submission not found');
}

$sub = $q->fetch_assoc();

// Check Authorization:
$hasAccess = false;
$isTeacherOrHead = false;

if ($sub['student_code'] === $user['user_code']) {
    $hasAccess = true;
}
if ($sub['teacher_code'] === $user['user_code']) {
    $hasAccess = true;
    $isTeacherOrHead = true;
}
if (in_array($role, ['ADMIN', 'SUPERADMIN'])) {
    $hasAccess = true;
    $isTeacherOrHead = true;
}
if (!$hasAccess && (in_array($role, ['HEAD', 'DEPT_HEAD']) || $role === 'ADMIN')) {
    if (!empty($sub['teacher_code'])) {
        $tDeptQ = $conn->query("SELECT department FROM users WHERE user_code='{$sub['teacher_code']}' LIMIT 1");
        if ($tDeptQ && $tRow = $tDeptQ->fetch_assoc()) {
            if (!empty($tRow['department']) && $tRow['department'] === $user['department']) {
                $hasAccess = true;
                $isTeacherOrHead = true;
            }
        }
    }
    if (!$hasAccess && !empty($sub['class_id'])) {
        $cDeptQ = $conn->query("SELECT c.id FROM classes c JOIN users u ON c.teacher_code=u.user_code WHERE c.id={$sub['class_id']} AND u.department='$dept' LIMIT 1");
        if ($cDeptQ && $cDeptQ->num_rows > 0) {
            $hasAccess = true;
            $isTeacherOrHead = true;
        }
    }
}
if (!$hasAccess && !empty($sub['class_id'])) {
    $cTeachQ = $conn->query("SELECT id FROM classes WHERE id={$sub['class_id']} AND teacher_code='$uc' LIMIT 1");
    if ($cTeachQ && $cTeachQ->num_rows > 0) {
        $hasAccess = true;
        $isTeacherOrHead = true;
    }
}

if (!$hasAccess) {
    die('Access denied: You do not have permission to view this submission.');
}

if (empty($sub['file_name'])) {
    die('No file was attached to this submission.');
}

$filepath = __DIR__ . '/../uploads/submissions/' . $sub['file_name'];
if (!file_exists($filepath)) {
    die('Submission file not found on the server.');
}

$filename = !empty($sub['original_name']) ? $sub['original_name'] : $sub['file_name'];
$ext      = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

function formatSizeUnits($bytes) {
    if ($bytes >= 1073741824) return number_format($bytes / 1073741824, 2) . ' GB';
    elseif ($bytes >= 1048576) return number_format($bytes / 1048576, 2) . ' MB';
    elseif ($bytes >= 1024) return number_format($bytes / 1024, 1) . ' KB';
    elseif ($bytes > 0) return $bytes . ' B';
    return '0 B';
}

$fileSizeBytes = file_exists($filepath) ? filesize($filepath) : 0;
$fileSizeFormatted = formatSizeUnits($fileSizeBytes);

// Comprehensive MIME Type Registry
$mimeTypes = [
    'pdf'   => 'application/pdf',
    'docx'  => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'doc'   => 'application/msword',
    'pptx'  => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
    'ppt'   => 'application/vnd.ms-powerpoint',
    'xlsx'  => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    'xls'   => 'application/vnd.ms-excel',
    'csv'   => 'text/csv; charset=UTF-8',
    'png'   => 'image/png',
    'jpg'   => 'image/jpeg',
    'jpeg'  => 'image/jpeg',
    'gif'   => 'image/gif',
    'webp'  => 'image/webp',
    'svg'   => 'image/svg+xml',
    'bmp'   => 'image/bmp',
    'ico'   => 'image/x-icon',
    'mp4'   => 'video/mp4',
    'webm'  => 'video/webm',
    'ogv'   => 'video/ogg',
    'mp3'   => 'audio/mpeg',
    'wav'   => 'audio/wav',
    'ogg'   => 'audio/ogg',
    'txt'   => 'text/plain; charset=UTF-8',
    'md'    => 'text/markdown; charset=UTF-8',
    'html'  => 'text/html; charset=UTF-8',
    'css'   => 'text/css; charset=UTF-8',
    'js'    => 'application/javascript; charset=UTF-8',
    'json'  => 'application/json; charset=UTF-8',
    'sql'   => 'text/plain; charset=UTF-8',
    'py'    => 'text/plain; charset=UTF-8',
    'java'  => 'text/plain; charset=UTF-8',
    'c'     => 'text/plain; charset=UTF-8',
    'cpp'   => 'text/plain; charset=UTF-8',
    'zip'   => 'application/zip',
];

$mime = $mimeTypes[$ext] ?? 'application/octet-stream';

// Stream raw content inline if raw=1 is requested
if ($raw) {
    if (ob_get_level()) ob_clean();
    header('Content-Type: ' . $mime);
    header('Content-Disposition: inline; filename="' . addslashes($filename) . '"');
    header('Content-Length: ' . filesize($filepath));
    header('Cache-Control: public, max-age=3600');
    readfile($filepath);
    exit;
}

$rawUrl = cenlearn_base_url() . "/submission_view?id=$id&raw=1";
$dlUrl  = cenlearn_base_url() . "/submission_download?id=$id";
$studentFullName = trim(($sub['first_name'] ?? '') . ' ' . ($sub['last_name'] ?? ''));
if ($studentFullName === '') $studentFullName = $sub['student_code'];

$isImage = in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'webp', 'svg', 'bmp']);
$isPdf   = ($ext === 'pdf');
$isDocx  = in_array($ext, ['docx', 'doc']);
$isSheet = in_array($ext, ['xlsx', 'xls', 'csv']);
$isMedia = in_array($ext, ['mp4', 'webm', 'mp3', 'wav']);
$isText  = in_array($ext, ['txt', 'md', 'html', 'css', 'js', 'json', 'sql', 'py', 'java', 'c', 'cpp']);

$badgeConfig = [
    'png'  => ['icon' => 'fa-file-image-o', 'color' => '#0284c7', 'label' => 'PNG Image'],
    'jpg'  => ['icon' => 'fa-file-image-o', 'color' => '#0284c7', 'label' => 'JPEG Image'],
    'jpeg' => ['icon' => 'fa-file-image-o', 'color' => '#0284c7', 'label' => 'JPEG Image'],
    'gif'  => ['icon' => 'fa-file-image-o', 'color' => '#0284c7', 'label' => 'GIF Image'],
    'webp' => ['icon' => 'fa-file-image-o', 'color' => '#0284c7', 'label' => 'WEBP Image'],
    'svg'  => ['icon' => 'fa-file-image-o', 'color' => '#0284c7', 'label' => 'SVG Vector'],
    'pdf'  => ['icon' => 'fa-file-pdf-o',   'color' => '#ef4444', 'label' => 'PDF Document'],
    'docx' => ['icon' => 'fa-file-word-o',  'color' => '#2563eb', 'label' => 'Word Document'],
    'doc'  => ['icon' => 'fa-file-word-o',  'color' => '#2563eb', 'label' => 'Word Document'],
    'xlsx' => ['icon' => 'fa-file-excel-o', 'color' => '#10b981', 'label' => 'Excel Sheet'],
    'xls'  => ['icon' => 'fa-file-excel-o', 'color' => '#10b981', 'label' => 'Excel Sheet'],
    'csv'  => ['icon' => 'fa-table',        'color' => '#10b981', 'label' => 'CSV Data'],
    'pptx' => ['icon' => 'fa-file-powerpoint-o', 'color' => '#f97316', 'label' => 'Presentation'],
    'ppt'  => ['icon' => 'fa-file-powerpoint-o', 'color' => '#f97316', 'label' => 'Presentation'],
    'mp4'  => ['icon' => 'fa-file-video-o', 'color' => '#ec4899', 'label' => 'Video File'],
    'txt'  => ['icon' => 'fa-file-text-o',  'color' => '#64748b', 'label' => 'Text File'],
    'zip'  => ['icon' => 'fa-file-archive-o', 'color' => '#d97706', 'label' => 'Archive'],
];
$badge = $badgeConfig[$ext] ?? ['icon' => 'fa-file-o', 'color' => '#0284c7', 'label' => strtoupper($ext) . ' File'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>CenLearn — Bago City College</title>
  <link rel="icon" type="image/png" sizes="32x32" href="<?php echo cenlearn_base_url(); ?>/dist/img/favicon-32x32.png">
  <link rel="icon" type="image/png" sizes="16x16" href="<?php echo cenlearn_base_url(); ?>/dist/img/favicon-16x16.png">
  <link rel="shortcut icon" href="<?php echo cenlearn_base_url(); ?>/dist/img/favicon.ico">
  <link rel="apple-touch-icon" href="<?php echo cenlearn_base_url(); ?>/dist/img/favicon.png">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=JetBrains+Mono:wght@400;500&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="<?php echo cenlearn_base_url(); ?>/system/bower_components/font-awesome/css/font-awesome.min.css">

  <!-- Document Viewers -->
  <script src="<?php echo cenlearn_base_url(); ?>/system/plugins/doc_viewer/jszip.min.js"></script>
  <script src="<?php echo cenlearn_base_url(); ?>/system/plugins/doc_viewer/docx-preview.min.js"></script>
  <script src="<?php echo cenlearn_base_url(); ?>/system/plugins/doc_viewer/mammoth.browser.min.js"></script>
  <script src="<?php echo cenlearn_base_url(); ?>/system/plugins/doc_viewer/xlsx.full.min.js"></script>
  <script src="<?php echo cenlearn_base_url(); ?>/system/plugins/doc_viewer/marked.min.js"></script>

  <style>
    * { box-sizing: border-box; }
    html, body {
      margin: 0; padding: 0; width: 100%; height: 100%;
      font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
      background: #090d16; color: #f8fafc;
      overflow: hidden; display: flex; flex-direction: column;
    }

    /* ── Single Unified Header ── */
    .hdr {
      background: #111827;
      border-bottom: 1px solid #1f2937;
      min-height: 52px;
      padding: 6px 14px;
      display: flex;
      align-items: center;
      justify-content: space-between;
      flex-shrink: 0;
      z-index: 100;
      gap: 10px;
      flex-wrap: wrap;
    }
    .hdr-left {
      display: flex;
      align-items: center;
      gap: 10px;
      min-width: 0;
    }
    .btn-back {
      background: rgba(255,255,255,0.08);
      color: #f1f5f9;
      border: 1px solid rgba(255,255,255,0.15);
      border-radius: 7px;
      padding: 6px 12px;
      font-size: 12px;
      font-weight: 700;
      cursor: pointer;
      display: inline-flex;
      align-items: center;
      gap: 6px;
      transition: all 0.15s;
    }
    .btn-back:hover {
      background: rgba(255,255,255,0.18);
      color: #fff;
    }
    .hdr-icon {
      width: 34px; height: 34px; border-radius: 8px;
      background: rgba(255,255,255,0.06);
      border: 1px solid rgba(255,255,255,0.1);
      display: flex; align-items: center; justify-content: center;
      font-size: 16px; color: <?php echo $badge['color']; ?>;
      flex-shrink: 0;
    }
    .hdr-info {
      min-width: 0;
    }
    .hdr-title {
      font-size: 13.5px; font-weight: 700; color: #fff;
      display: flex; align-items: center; gap: 6px;
      white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
      max-width: 320px;
    }
    .hdr-badge {
      font-size: 9.5px; font-weight: 700; text-transform: uppercase;
      padding: 2px 6px; border-radius: 4px;
      background: <?php echo $badge['color']; ?>22;
      color: <?php echo $badge['color']; ?>;
      border: 1px solid <?php echo $badge['color']; ?>55;
      letter-spacing: 0.5px;
    }
    .hdr-sub {
      font-size: 11px; color: #94a3b8; margin-top: 1px;
      white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
    }
    .hdr-sub strong { color: #f1f5f9; }

    /* ── Middle Controls & Toolbar (Auto-Fit, Resize, Zoom) ── */
    .hdr-mid {
      display: flex;
      align-items: center;
      gap: 4px;
      background: rgba(15, 23, 42, 0.85);
      border: 1px solid #334155;
      padding: 3px 6px;
      border-radius: 8px;
    }
    .tool-btn {
      background: transparent; border: none; color: #cbd5e1;
      padding: 5px 8px; border-radius: 5px; cursor: pointer;
      font-size: 12px; font-weight: 600;
      display: inline-flex; align-items: center; gap: 5px;
      transition: all 0.15s;
    }
    .tool-btn:hover {
      background: rgba(255,255,255,0.12); color: #fff;
    }
    .tool-btn:active { transform: scale(0.96); }
    .tool-btn.btn-fit {
      background: rgba(2, 132, 199, 0.2);
      color: #38bdf8;
      border: 1px solid rgba(2, 132, 199, 0.4);
      font-weight: 700;
    }
    .tool-btn.btn-fit:hover {
      background: #0284c7;
      color: #fff;
    }
    .tool-divider {
      width: 1px; height: 16px; background: #334155; margin: 0 2px;
    }
    .zoom-text {
      font-size: 11px; font-weight: 700; color: #38bdf8;
      min-width: 48px; text-align: center;
      font-family: 'JetBrains Mono', monospace;
    }

    /* ── Right Actions & Grading ── */
    .hdr-right {
      display: flex;
      align-items: center;
      gap: 8px;
      flex-shrink: 0;
    }
    .grade-bar {
      display: flex;
      align-items: center;
      gap: 5px;
      background: rgba(255,255,255,0.06);
      padding: 3px 7px;
      border-radius: 7px;
      border: 1px solid rgba(255,255,255,0.12);
    }
    .grade-label {
      font-size: 11px; font-weight: 700; color: #cbd5e1; text-transform: uppercase;
    }
    .grade-input {
      width: 58px; height: 26px;
      background: #0f172a; border: 1px solid #475569;
      border-radius: 5px; color: #fff; font-size: 12px; font-weight: 700;
      text-align: center; outline: none;
    }
    .grade-input:focus { border-color: #10b981; box-shadow: 0 0 6px rgba(16,185,129,0.3); }
    .btn-grade-save {
      background: #10b981; border: none; color: #fff;
      padding: 4px 10px; border-radius: 5px; font-size: 11.5px; font-weight: 700;
      cursor: pointer; transition: all 0.15s;
    }
    .btn-grade-save:hover { background: #059669; }

    .btn-action {
      display: inline-flex; align-items: center; gap: 5px;
      padding: 5px 11px; border-radius: 6px; font-size: 11.5px; font-weight: 600;
      text-decoration: none; cursor: pointer; border: none; transition: all 0.15s;
    }
    .btn-dl {
      background: #0284c7; color: #fff;
    }
    .btn-dl:hover { background: #0369a1; }
    .btn-close-x {
      background: transparent; border: none; color: #94a3b8; font-size: 18px;
      cursor: pointer; padding: 2px 6px; border-radius: 4px;
    }
    .btn-close-x:hover { color: #fff; background: rgba(255,255,255,0.1); }

    /* ── Compact Remarks Pill ── */
    .remarks-pill-bar {
      background: #1e293b;
      border-bottom: 1px solid #334155;
      padding: 4px 16px;
      font-size: 11.5px;
      color: #cbd5e1;
      display: flex;
      align-items: center;
      gap: 8px;
      flex-shrink: 0;
    }
    .remarks-tag {
      background: #f59e0b22; color: #fbbf24; border: 1px solid #f59e0b44;
      font-weight: 700; font-size: 9.5px; text-transform: uppercase;
      padding: 1px 6px; border-radius: 4px;
    }

    /* ── Main Canvas & Viewport ── */
    .canvas-container {
      flex: 1 1 auto;
      position: relative;
      background: radial-gradient(circle at center, #111a2e 0%, #070b14 100%);
      overflow: hidden;
      display: flex;
      flex-direction: column;
      min-height: 0;
      width: 100%;
      height: 100%;
    }

    /* Responsive, Auto-Fitting Image Stage */
    .image-stage {
      flex: 1 1 auto;
      width: 100%;
      height: 100%;
      min-height: 0;
      overflow: auto;
      display: flex;
      padding: 16px;
      box-sizing: border-box;
      position: relative;
      user-select: none;
    }
    .image-viewport {
      margin: auto;
      display: flex;
      align-items: center;
      justify-content: center;
      position: relative;
      max-width: 100%;
      max-height: 100%;
    }
    #previewImg {
      display: block;
      margin: auto;
      border-radius: 8px;
      box-shadow: 0 12px 40px rgba(0,0,0,0.7);
      transition: transform 0.12s ease-out;
      cursor: grab;
      user-select: none;
      -webkit-user-drag: none;
      transform-origin: center center;
    }
    #previewImg.is-fit {
      max-width: 100%;
      max-height: calc(100vh - 100px);
      width: auto;
      height: auto;
      object-fit: contain;
      cursor: zoom-in;
    }
    #previewImg.is-dragging {
      cursor: grabbing !important;
      transition: none !important;
    }

    /* PDF / Iframe Viewer */
    .pdf-stage {
      width: 100%;
      height: 100%;
      border: none;
      background: #1e293b;
    }

    /* Document / Sheet Scroll Container */
    .doc-stage {
      flex: 1 1 auto;
      overflow: auto;
      padding: 24px 16px 50px;
      display: flex;
      flex-direction: column;
      align-items: center;
      min-height: 0;
    }

    /* DOCX Wrapper */
    .docx-card {
      background: #ffffff !important;
      color: #1e293b !important;
      border-radius: 6px;
      box-shadow: 0 16px 40px rgba(0,0,0,0.5);
      padding: 50px 60px;
      max-width: 880px;
      width: 100%;
      min-height: 800px;
      font-family: 'Segoe UI', Arial, sans-serif;
      line-height: 1.6;
      font-size: 14.5px;
      box-sizing: border-box;
      transition: transform 0.15s ease;
      transform-origin: top center;
    }
    .docx-card * { max-width: 100%; }

    /* Spreadsheet Table */
    .sheet-card {
      width: 100%;
      height: 100%;
      display: flex;
      flex-direction: column;
      background: #ffffff;
      color: #0f172a;
      overflow: hidden;
      min-height: 0;
    }
    .sheet-table-wrap {
      flex: 1 1 auto;
      overflow: auto;
      position: relative;
    }
    .sheet-table-wrap table {
      width: 100%;
      border-collapse: collapse;
      font-size: 12.5px;
    }
    .sheet-table-wrap th, .sheet-table-wrap td {
      border: 1px solid #e2e8f0;
      padding: 7px 12px;
      white-space: nowrap;
    }
    .sheet-table-wrap tr:first-child th, .sheet-table-wrap tr:first-child td {
      background: #f1f5f9; font-weight: 700; position: sticky; top: 0; z-index: 5;
    }
    .sheet-table-wrap tr:nth-child(even) td { background: #f8fafc; }

    /* Text & Code */
    .code-card {
      background: #0f172a;
      border: 1px solid #1e293b;
      border-radius: 10px;
      max-width: 900px;
      width: 100%;
      padding: 24px;
      box-shadow: 0 12px 30px rgba(0,0,0,0.5);
    }
    .code-card pre {
      margin: 0;
      font-family: 'JetBrains Mono', monospace;
      font-size: 13px;
      line-height: 1.6;
      color: #e2e8f0;
      white-space: pre-wrap;
      word-break: break-word;
    }

    /* Fallback Box */
    .fallback-box {
      margin: auto;
      background: #1e293b;
      border: 1px solid #334155;
      border-radius: 14px;
      padding: 36px 40px;
      text-align: center;
      max-width: 480px;
      width: 100%;
      box-shadow: 0 10px 30px rgba(0,0,0,0.5);
    }

    @media (max-width: 768px) {
      .hdr {
        padding: 8px 10px;
        gap: 8px;
      }
      .hdr-left {
        flex: 1 1 100%;
        gap: 8px;
      }
      .hdr-title {
        max-width: 100%;
        font-size: 13px;
      }
      .hdr-mid {
        flex: 1 1 auto;
        justify-content: center;
        overflow-x: auto;
        max-width: 100%;
      }
      .hdr-right {
        flex: 1 1 auto;
        flex-wrap: wrap;
        justify-content: flex-end;
        gap: 6px;
      }
      .grade-bar {
        flex-wrap: nowrap;
      }
      .doc-stage {
        padding: 14px 10px 36px;
      }
      .docx-card {
        padding: 22px 18px;
        min-height: auto;
        font-size: 13.5px;
      }
      .code-card {
        padding: 14px;
      }
      .fallback-box {
        padding: 24px 18px;
      }
      .image-stage {
        padding: 10px;
      }
    }

    @media (max-width: 480px) {
      .btn-back {
        padding: 6px 9px;
        font-size: 11.5px;
      }
      .hdr-icon {
        width: 28px;
        height: 28px;
        font-size: 13px;
      }
      .tool-btn {
        padding: 4px 6px;
        font-size: 11px;
      }
      .grade-input {
        width: 50px;
      }
      .btn-action {
        padding: 5px 8px;
        font-size: 11px;
      }
      .docx-card {
        padding: 16px 12px;
      }
    }
  </style>
</head>
<body>

  <!-- Single Unified Header -->
  <div class="hdr">
    <div class="hdr-left">
      <button type="button" class="btn-back" onclick="closeViewer()" title="Back to Submissions">
        <i class="fa fa-arrow-left"></i> Back to Submissions
      </button>
      <div class="hdr-icon">
        <i class="fa <?php echo $badge['icon']; ?>"></i>
      </div>
      <div class="hdr-info">
        <div class="hdr-title" title="<?php echo htmlspecialchars($filename); ?>">
          <?php echo htmlspecialchars($filename); ?>
          <span class="hdr-badge"><?php echo $badge['label']; ?></span>
        </div>
        <div class="hdr-sub">
          Student: <strong><?php echo htmlspecialchars($studentFullName); ?></strong> 
          (<?php echo htmlspecialchars($sub['student_code']); ?>)
          &bull; <?php echo htmlspecialchars($sub['assignment_title']); ?>
          &bull; <span><?php echo $fileSizeFormatted; ?></span>
        </div>
      </div>
    </div>

    <!-- Zoom, Auto-Fit & Resize Toolbar -->
    <div class="hdr-mid">
      <?php if ($isImage || $isDocx): ?>
        <button type="button" class="tool-btn btn-fit" onclick="zoomFit()" title="Auto-Fit to Screen">
          <i class="fa fa-arrows-alt"></i> Auto-Fit
        </button>
        <div class="tool-divider"></div>
        <button type="button" class="tool-btn" onclick="zoomChange(-0.15)" title="Zoom Out (Small Resize)"><i class="fa fa-search-minus"></i></button>
        <span class="zoom-text" id="zoomVal">Auto-Fit</span>
        <button type="button" class="tool-btn" onclick="zoomChange(0.15)" title="Zoom In"><i class="fa fa-search-plus"></i></button>
        <button type="button" class="tool-btn" onclick="zoomActual()" title="100% Actual Size"><i class="fa fa-dot-circle-o"></i> 100%</button>
        <div class="tool-divider"></div>
        <?php if ($isImage): ?>
          <button type="button" class="tool-btn" onclick="rotateImage()" title="Rotate 90°"><i class="fa fa-repeat"></i></button>
          <div class="tool-divider"></div>
        <?php endif; ?>
      <?php endif; ?>

      <button type="button" class="tool-btn" onclick="toggleScreenFullscreen()" id="btnFs" title="Toggle Fullscreen">
        <i class="fa fa-expand" id="fsIcon"></i> <span id="fsText">Fullscreen</span>
      </button>
    </div>

    <!-- Right Controls: Grading, Download & Close -->
    <div class="hdr-right">
      <?php if ($isTeacherOrHead): ?>
        <div class="grade-bar">
          <span class="grade-label">Grade:</span>
          <input type="number" step="0.5" id="submissionGradeInput" class="grade-input" value="<?php echo ($sub['grade'] !== null ? htmlspecialchars($sub['grade']) : ''); ?>" placeholder="Score" min="0">
          <?php if (!empty($sub['assignment_points']) && $sub['assignment_points'] > 0): ?>
            <span style="font-size:11px;color:#94a3b8;">/ <?php echo floatval($sub['assignment_points']); ?></span>
          <?php endif; ?>
          <button type="button" class="btn-grade-save" onclick="saveSubmissionGrade(<?php echo $sub['id']; ?>)">
            <i class="fa fa-check"></i> Save
          </button>
        </div>
      <?php endif; ?>

      <a href="<?php echo $dlUrl; ?>" class="btn-action btn-dl" title="Download file">
        <i class="fa fa-download"></i> Download
      </a>

      <button type="button" class="btn-close-x" onclick="closeViewer()" title="Close Viewer">
        <i class="fa fa-times"></i>
      </button>
    </div>
  </div>

  <!-- Student Remarks Strip (if provided) -->
  <?php if (!empty($sub['remarks'])): ?>
    <div class="remarks-pill-bar">
      <span class="remarks-tag"><i class="fa fa-commenting-o"></i> Student Note</span>
      <span style="color:#f1f5f9;"><?php echo htmlspecialchars($sub['remarks']); ?></span>
      <span style="margin-left:auto;color:#94a3b8;font-size:10.5px;">
        Submitted: <?php echo date('M d, Y g:i A', strtotime($sub['submitted_at'])); ?>
      </span>
    </div>
  <?php endif; ?>

  <!-- Viewer Canvas -->
  <div class="canvas-container" id="canvasContainer">
    <?php if ($isImage): ?>
      <!-- Image Viewer with Auto-Fit and Smooth Zoom -->
      <div class="image-stage" id="imageStage">
        <div class="image-viewport" id="imageViewport">
          <img src="<?php echo $rawUrl; ?>" id="previewImg" class="is-fit" alt="<?php echo htmlspecialchars($filename); ?>">
        </div>
      </div>

    <?php elseif ($isPdf): ?>
      <!-- PDF Embedded Viewer -->
      <iframe src="<?php echo $rawUrl; ?>#toolbar=1&navpanes=0&scrollbar=1" class="pdf-stage" title="PDF Document Viewer"></iframe>

    <?php elseif ($isDocx): ?>
      <!-- Word Document Viewer -->
      <div class="doc-stage">
        <div id="docxContainer" class="docx-card">
          <div style="text-align:center;padding:40px;color:#64748b;">
            <i class="fa fa-spinner fa-spin fa-2x"></i>
            <p style="margin-top:10px;">Rendering Word document...</p>
          </div>
        </div>
      </div>

    <?php elseif ($isSheet): ?>
      <!-- Spreadsheet Viewer -->
      <div class="sheet-card">
        <div class="sheet-table-wrap" id="sheetContainer">
          <div style="text-align:center;padding:40px;color:#64748b;">
            <i class="fa fa-spinner fa-spin fa-2x"></i>
            <p style="margin-top:10px;">Loading spreadsheet data...</p>
          </div>
        </div>
      </div>

    <?php elseif ($isText): ?>
      <!-- Plain Text & Source Code -->
      <div class="doc-stage">
        <div class="code-card">
          <pre><code><?php echo htmlspecialchars(file_get_contents($filepath)); ?></code></pre>
        </div>
      </div>

    <?php elseif ($isMedia): ?>
      <!-- Video / Audio Player -->
      <div class="image-stage">
        <?php if ($ext === 'mp4' || $ext === 'webm'): ?>
          <video controls autoplay style="max-width:95%;max-height:calc(100vh - 120px);border-radius:10px;box-shadow:0 12px 36px rgba(0,0,0,0.6);margin:auto;">
            <source src="<?php echo $rawUrl; ?>" type="<?php echo $mime; ?>">
            Your browser does not support HTML5 video.
          </video>
        <?php else: ?>
          <div style="background:#1e293b;padding:24px 18px;border-radius:12px;text-align:center;margin:auto;width:100%;max-width:420px;">
            <i class="fa fa-music fa-3x" style="color:#f59e0b;margin-bottom:16px;"></i>
            <br>
            <audio controls style="width:100%;max-width:360px;">
              <source src="<?php echo $rawUrl; ?>" type="<?php echo $mime; ?>">
              Your browser does not support HTML5 audio.
            </audio>
          </div>
        <?php endif; ?>
      </div>

    <?php else: ?>
      <!-- Generic Fallback Card -->
      <div class="fallback-box">
        <i class="fa <?php echo $badge['icon']; ?> fa-4x" style="color:<?php echo $badge['color']; ?>;margin-bottom:16px;"></i>
        <h3 style="margin:0 0 10px;color:#fff;"><?php echo htmlspecialchars($filename); ?></h3>
        <p style="color:#94a3b8;font-size:13px;line-height:1.6;margin-bottom:20px;">
          This file format (<strong>.<?php echo htmlspecialchars($ext); ?></strong>) can be reviewed by downloading a local copy.
        </p>
        <a href="<?php echo $dlUrl; ?>" class="btn-action btn-dl" style="padding:10px 22px;font-size:13px;font-weight:700;">
          <i class="fa fa-download"></i> Download File (<?php echo $fileSizeFormatted; ?>)
        </a>
      </div>
    <?php endif; ?>
  </div>

  <script src="<?php echo cenlearn_base_url(); ?>/system/bower_components/jquery/dist/jquery.min.js"></script>
  <script>
    var isFitMode = true;
    var currentZoom = 1.0;
    var currentRotation = 0;

    var img = document.getElementById('previewImg');
    var stage = document.getElementById('imageStage');

    function closeViewer() {
      if (window.parent && window.parent !== window && typeof window.parent.closeSubmissionPreviewModal === 'function') {
        window.parent.closeSubmissionPreviewModal();
      } else if (window.history.length > 1) {
        window.history.back();
      } else {
        window.close();
      }
    }

    function initImageFit() {
      if (!img) return;
      isFitMode = true;
      currentZoom = 1.0;
      img.classList.add('is-fit');
      img.style.transform = 'rotate(' + currentRotation + 'deg)';
      var zoomValEl = document.getElementById('zoomVal');
      if (zoomValEl) zoomValEl.textContent = 'Auto-Fit';
    }

    function zoomFit() {
      initImageFit();
      if (stage) { stage.scrollTop = 0; stage.scrollLeft = 0; }
    }

    function zoomActual() {
      if (!img) return;
      isFitMode = false;
      currentZoom = 1.0;
      img.classList.remove('is-fit');
      applyTransform();
    }

    function zoomChange(delta) {
      if (!img) return;
      if (isFitMode) {
        isFitMode = false;
        img.classList.remove('is-fit');
        var naturalW = img.naturalWidth || 1000;
        var currentW = img.clientWidth || naturalW;
        currentZoom = Math.max(0.2, Math.min(3.5, currentW / naturalW));
      }
      currentZoom = Math.min(3.5, Math.max(0.15, currentZoom + delta));
      applyTransform();
    }

    function rotateImage() {
      currentRotation = (currentRotation + 90) % 360;
      applyTransform();
    }

    function applyTransform() {
      var zoomValEl = document.getElementById('zoomVal');
      if (isFitMode) {
        if (zoomValEl) zoomValEl.textContent = 'Auto-Fit';
        if (img) {
          img.classList.add('is-fit');
          img.style.transform = 'rotate(' + currentRotation + 'deg)';
        }
      } else {
        var pct = Math.round(currentZoom * 100) + '%';
        if (zoomValEl) zoomValEl.textContent = pct;
        if (img) {
          img.classList.remove('is-fit');
          img.style.transform = 'scale(' + currentZoom + ') rotate(' + currentRotation + 'deg)';
        }
      }
      var docx = document.getElementById('docxContainer');
      if (docx) {
        docx.style.transform = 'scale(' + currentZoom + ')';
      }
    }

    // Fullscreen API toggle
    function toggleScreenFullscreen() {
      if (!document.fullscreenElement) {
        document.documentElement.requestFullscreen().catch(function(err){
          console.warn('Fullscreen error:', err);
        });
      } else {
        if (document.exitFullscreen) {
          document.exitFullscreen();
        }
      }
    }

    document.addEventListener('fullscreenchange', function() {
      var isFs = !!document.fullscreenElement;
      var icon = document.getElementById('fsIcon');
      var text = document.getElementById('fsText');
      if (icon) icon.className = isFs ? 'fa fa-compress' : 'fa fa-expand';
      if (text) text.textContent = isFs ? ' Windowed' : ' Fullscreen';
    });

    // Save Grade via AJAX
    function saveSubmissionGrade(subId) {
      var gradeVal = $('#submissionGradeInput').val();
      if (gradeVal === '' || isNaN(gradeVal)) {
        alert('Please enter a valid numeric grade.');
        return;
      }
      var btn = $('.btn-grade-save');
      btn.prop('disabled', true).html('<i class="fa fa-spinner fa-spin"></i> Saving...');

      var handlerUrl = '<?php echo cenlearn_base_url(); ?>/system/shared/assignment_handler.php';
      $.post(handlerUrl, {
        action: 'grade',
        sub_id: subId,
        grade: gradeVal
      }, function(res) {
        btn.prop('disabled', false).html('<i class="fa fa-check"></i> Save');
        if (res && res.success) {
          alert('Grade saved successfully!');
          if (window.parent && window.parent !== window) {
            try {
              var parentInput = window.parent.document.getElementById('grade_' + subId);
              if (parentInput) parentInput.value = gradeVal;
              var parentInput2 = window.parent.document.getElementById('grade_input_' + subId);
              if (parentInput2) parentInput2.value = gradeVal;
            } catch(e){}
          }
        } else {
          alert(res && res.msg ? res.msg : 'Failed to save grade.');
        }
      }, 'json').fail(function() {
        btn.prop('disabled', false).html('<i class="fa fa-check"></i> Save');
        alert('Network error while saving grade.');
      });
    }

    // Image stage interactions (Wheel Zoom, Drag to Pan, Double Click)
    if (stage && img) {
      stage.addEventListener('wheel', function(e) {
        e.preventDefault();
        var delta = e.deltaY < 0 ? 0.12 : -0.12;
        zoomChange(delta);
      }, { passive: false });

      img.addEventListener('dblclick', function(e) {
        e.preventDefault();
        if (isFitMode) {
          zoomActual();
        } else {
          zoomFit();
        }
      });

      var isDragging = false;
      var startX, startY, scrollLeft, scrollTop;

      stage.addEventListener('mousedown', function(e) {
        if (isFitMode) return;
        isDragging = true;
        img.classList.add('is-dragging');
        startX = e.pageX - stage.offsetLeft;
        startY = e.pageY - stage.offsetTop;
        scrollLeft = stage.scrollLeft;
        scrollTop = stage.scrollTop;
      });

      window.addEventListener('mouseup', function() {
        isDragging = false;
        if (img) img.classList.remove('is-dragging');
      });

      stage.addEventListener('mousemove', function(e) {
        if (!isDragging) return;
        e.preventDefault();
        var x = e.pageX - stage.offsetLeft;
        var y = e.pageY - stage.offsetTop;
        var walkX = (x - startX) * 1.4;
        var walkY = (y - startY) * 1.4;
        stage.scrollLeft = scrollLeft - walkX;
        stage.scrollTop = scrollTop - walkY;
      });
    }

    window.addEventListener('resize', function() {
      if (isFitMode) {
        initImageFit();
      }
    });

    // Render DOCX if present
    <?php if ($isDocx): ?>
    $(document).ready(function() {
      var docxUrl = '<?php echo $rawUrl; ?>';
      fetch(docxUrl)
        .then(function(res) { return res.blob(); })
        .then(function(blob) {
          var container = document.getElementById('docxContainer');
          container.innerHTML = '';
          if (typeof docx !== 'undefined' && docx.renderAsync) {
            docx.renderAsync(blob, container)
              .catch(function(err) {
                renderDocxWithMammoth(blob);
              });
          } else {
            renderDocxWithMammoth(blob);
          }
        })
        .catch(function(err) {
          document.getElementById('docxContainer').innerHTML = '<div style="color:#ef4444;text-align:center;padding:30px;"><i class="fa fa-exclamation-circle fa-2x mb-2"></i><p>Failed to load Word document for preview.</p></div>';
        });

      function renderDocxWithMammoth(blob) {
        var reader = new FileReader();
        reader.onload = function(loadEvent) {
          var arrayBuffer = loadEvent.target.result;
          if (typeof mammoth !== 'undefined') {
            mammoth.convertToHtml({ arrayBuffer: arrayBuffer })
              .then(function(result) {
                document.getElementById('docxContainer').innerHTML = result.value;
              })
              .catch(function(err) {
                document.getElementById('docxContainer').innerHTML = '<p style="color:#ef4444;">Unable to render document preview.</p>';
              });
          }
        };
        reader.readAsArrayBuffer(blob);
      }
    });
    <?php endif; ?>

    // Render Excel / Spreadsheet if present
    <?php if ($isSheet): ?>
    $(document).ready(function() {
      var sheetUrl = '<?php echo $rawUrl; ?>';
      fetch(sheetUrl)
        .then(function(res) { return res.arrayBuffer(); })
        .then(function(data) {
          if (typeof XLSX === 'undefined') {
            document.getElementById('sheetContainer').innerHTML = '<p style="color:#ef4444;text-align:center;padding:30px;">Sheet viewer library not available.</p>';
            return;
          }
          var workbook = XLSX.read(data, { type: 'array' });
          var firstSheetName = workbook.SheetNames[0];
          var worksheet = workbook.Sheets[firstSheetName];
          var html = XLSX.utils.sheet_to_html(worksheet);
          document.getElementById('sheetContainer').innerHTML = html;
        })
        .catch(function(err) {
          document.getElementById('sheetContainer').innerHTML = '<p style="color:#ef4444;text-align:center;padding:30px;">Failed to parse spreadsheet data.</p>';
        });
    });
    <?php endif; ?>
  </script>
</body>
</html>
