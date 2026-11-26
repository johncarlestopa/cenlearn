<?php
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/../includes/conn.php';

if (empty($_SESSION['user'])) {
    header('Location: ' . cenlearn_base_url() . '/');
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

// Format bytes
function formatSizeUnits($bytes) {
    if ($bytes >= 1073741824) {
        return number_format($bytes / 1073741824, 2) . ' GB';
    } elseif ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 2) . ' MB';
    } elseif ($bytes >= 1024) {
        return number_format($bytes / 1024, 1) . ' KB';
    } elseif ($bytes > 1) {
        return $bytes . ' B';
    } elseif ($bytes == 1) {
        return $bytes . ' B';
    } else {
        return '0 B';
    }
}

$fileSizeBytes = file_exists($filepath) ? filesize($filepath) : 0;
$fileSizeFormatted = formatSizeUnits($fileSizeBytes);

// Detect MIME type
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
    'm4a'   => 'audio/mp4',
    'aac'   => 'audio/aac',
    'txt'   => 'text/plain; charset=UTF-8',
    'md'    => 'text/markdown; charset=UTF-8',
    'html'  => 'text/html; charset=UTF-8',
    'htm'   => 'text/html; charset=UTF-8',
    'css'   => 'text/css; charset=UTF-8',
    'js'    => 'application/javascript; charset=UTF-8',
    'json'  => 'application/json; charset=UTF-8',
    'xml'   => 'application/xml; charset=UTF-8',
    'sql'   => 'text/plain; charset=UTF-8',
    'php'   => 'text/plain; charset=UTF-8',
    'py'    => 'text/plain; charset=UTF-8',
    'java'  => 'text/plain; charset=UTF-8',
    'c'     => 'text/plain; charset=UTF-8',
    'cpp'   => 'text/plain; charset=UTF-8',
    'zip'   => 'application/zip',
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
$dashLink  = isset($cid) ? cenlearn_base_url() . "/class_view?id=$cid&tab=materials" : ($isTeacher ? cenlearn_base_url() . '/dashboard' : cenlearn_base_url() . '/dashboard');
$rawUrl    = cenlearn_base_url() . "/module_view?" . ($id ? "id=$id" : "repo_id=$repo_id") . "&raw=1";
$dlUrl     = cenlearn_base_url() . "/module_download?" . ($id ? "id=$id" : "repo_id=$repo_id");

// Icon & Color mapping
$fileIcons = [
    'docx' => ['icon' => 'fa-file-word-o', 'color' => '#3b82f6', 'label' => 'DOCX Document'],
    'doc'  => ['icon' => 'fa-file-word-o', 'color' => '#3b82f6', 'label' => 'Word Document'],
    'xlsx' => ['icon' => 'fa-file-excel-o', 'color' => '#10b981', 'label' => 'Excel Spreadsheet'],
    'xls'  => ['icon' => 'fa-file-excel-o', 'color' => '#10b981', 'label' => 'Excel Spreadsheet'],
    'csv'  => ['icon' => 'fa-table', 'color' => '#10b981', 'label' => 'CSV Spreadsheet'],
    'pptx' => ['icon' => 'fa-file-powerpoint-o', 'color' => '#f97316', 'label' => 'PowerPoint Presentation'],
    'ppt'  => ['icon' => 'fa-file-powerpoint-o', 'color' => '#f97316', 'label' => 'PowerPoint Presentation'],
    'pdf'  => ['icon' => 'fa-file-pdf-o', 'color' => '#ef4444', 'label' => 'PDF Document'],
    'txt'  => ['icon' => 'fa-file-text-o', 'color' => '#06b6d4', 'label' => 'Text Document'],
    'md'   => ['icon' => 'fa-file-code-o', 'color' => '#8b5cf6', 'label' => 'Markdown Document'],
    'json' => ['icon' => 'fa-code', 'color' => '#eab308', 'label' => 'JSON File'],
    'sql'  => ['icon' => 'fa-database', 'color' => '#06b6d4', 'label' => 'SQL File'],
    'zip'  => ['icon' => 'fa-file-archive-o', 'color' => '#eab308', 'label' => 'ZIP Archive'],
    'mp4'  => ['icon' => 'fa-file-video-o', 'color' => '#ec4899', 'label' => 'Video File'],
    'webm' => ['icon' => 'fa-file-video-o', 'color' => '#ec4899', 'label' => 'Video File'],
    'mp3'  => ['icon' => 'fa-file-audio-o', 'color' => '#f59e0b', 'label' => 'Audio File'],
    'wav'  => ['icon' => 'fa-file-audio-o', 'color' => '#f59e0b', 'label' => 'Audio File'],
];

$iconInfo = $fileIcons[$ext] ?? [
    'icon' => 'fa-file-o',
    'color' => $accent,
    'label' => strtoupper($ext) . ' File'
];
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
    <link rel="stylesheet" href="<?php echo cenlearn_base_url(); ?>/bower_components/font-awesome/css/font-awesome.min.css">
    
    <!-- Document Viewers: JSZip, Docx-Preview, Mammoth, SheetJS, Marked -->
    <script src="<?php echo cenlearn_base_url(); ?>/plugins/doc_viewer/jszip.min.js"></script>
    <script src="<?php echo cenlearn_base_url(); ?>/plugins/doc_viewer/docx-preview.min.js"></script>
    <script src="<?php echo cenlearn_base_url(); ?>/plugins/doc_viewer/mammoth.browser.min.js"></script>
    <script src="<?php echo cenlearn_base_url(); ?>/plugins/doc_viewer/xlsx.full.min.js"></script>
    <script src="<?php echo cenlearn_base_url(); ?>/plugins/doc_viewer/marked.min.js"></script>
    
    <!-- CDN Fallback in case local files are missing -->
    <script>
        if (typeof JSZip === 'undefined') {
            document.write('<script src="<?php echo cenlearn_base_url(); ?>/plugins/doc_viewer/jszip.min.js"><\/script>');
        }
    </script>
    <script>
        if (typeof docx === 'undefined') {
            document.write('<script src="<?php echo cenlearn_base_url(); ?>/plugins/doc_viewer/docx-preview.min.js"><\/script>');
        }
    </script>
    <script>
        if (typeof mammoth === 'undefined') {
            document.write('<script src="<?php echo cenlearn_base_url(); ?>/plugins/doc_viewer/mammoth.browser.min.js"><\/script>');
        }
    </script>
    <script>
        if (typeof XLSX === 'undefined') {
            document.write('<script src="<?php echo cenlearn_base_url(); ?>/plugins/doc_viewer/xlsx.full.min.js"><\/script>');
        }
    </script>
    <script>
        if (typeof marked === 'undefined') {
            document.write('<script src="<?php echo cenlearn_base_url(); ?>/plugins/doc_viewer/marked.min.js"><\/script>');
        }
    </script>

    <style>
        * { box-sizing: border-box; }
        html, body { margin: 0; padding: 0; height: 100%; width: 100%; font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif; background: #0b1120; color: #f8fafc; overflow: hidden; display: flex; flex-direction: column; }
        
        /* Header */
        .hdr {
            background: #1e293b;
            border-bottom: 1px solid #334155;
            height: 62px;
            padding: 0 20px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-shrink: 0;
            z-index: 50;
            box-shadow: 0 4px 12px rgba(0,0,0,0.25);
        }
        .hdr-left {
            display: flex;
            align-items: center;
            gap: 14px;
            min-width: 0;
        }
        .hdr-icon {
            width: 40px;
            height: 40px;
            border-radius: 10px;
            background: rgba(255,255,255,0.06);
            border: 1px solid rgba(255,255,255,0.1);
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            font-size: 20px;
            color: <?php echo $iconInfo['color']; ?>;
        }
        .hdr-meta {
            min-width: 0;
        }
        .hdr-title {
            font-size: 15px;
            font-weight: 700;
            color: #fff;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            max-width: 450px;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .hdr-badge {
            font-size: 10px;
            font-weight: 700;
            text-transform: uppercase;
            padding: 2px 7px;
            border-radius: 6px;
            background: <?php echo $iconInfo['color']; ?>22;
            color: <?php echo $iconInfo['color']; ?>;
            border: 1px solid <?php echo $iconInfo['color']; ?>44;
            letter-spacing: 0.5px;
        }
        .hdr-sub {
            font-size: 12px;
            color: #94a3b8;
            margin-top: 2px;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        
        /* Middle Toolbar Controls */
        .hdr-toolbar {
            display: flex;
            align-items: center;
            gap: 6px;
            background: rgba(15, 23, 42, 0.7);
            border: 1px solid #334155;
            padding: 4px 8px;
            border-radius: 10px;
        }
        .tool-btn {
            background: transparent;
            border: none;
            color: #cbd5e1;
            padding: 6px 10px;
            border-radius: 6px;
            cursor: pointer;
            font-size: 13px;
            font-weight: 600;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            transition: all 0.15s;
        }
        .tool-btn:hover {
            background: rgba(255,255,255,0.1);
            color: #fff;
        }
        .tool-btn:active {
            transform: scale(0.96);
        }
        .tool-divider {
            width: 1px;
            height: 18px;
            background: #334155;
            margin: 0 4px;
        }
        .zoom-indicator {
            font-size: 12px;
            font-weight: 700;
            color: #94a3b8;
            min-width: 48px;
            text-align: center;
            font-family: 'JetBrains Mono', monospace;
        }

        /* Right Actions */
        .hdr-right {
            display: flex;
            align-items: center;
            gap: 10px;
            flex-shrink: 0;
        }
        .btn {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 8px 16px;
            border-radius: 8px;
            font-size: 13px;
            font-weight: 600;
            text-decoration: none;
            cursor: pointer;
            border: none;
            transition: all 0.15s;
        }
        .btn-ghost {
            background: rgba(255,255,255,0.08);
            color: #e2e8f0;
            border: 1px solid rgba(255,255,255,0.1);
        }
        .btn-ghost:hover {
            background: rgba(255,255,255,0.16);
            color: #fff;
        }
        .btn-accent {
            background: <?php echo $accent; ?>;
            color: #fff;
            box-shadow: 0 2px 8px <?php echo $accent; ?>44;
        }
        .btn-accent:hover {
            opacity: 0.92;
            color: #fff;
            box-shadow: 0 4px 12px <?php echo $accent; ?>66;
        }

        /* Main View Container */
        .view-container {
            flex: 1;
            position: relative;
            background: #090d16;
            overflow: hidden;
            display: flex;
            flex-direction: column;
        }

        /* Scroll Area for Document Types */
        .doc-scroll-area {
            flex: 1;
            overflow: auto;
            position: relative;
            display: flex;
            flex-direction: column;
            align-items: center;
            padding: 24px 20px 60px;
            background: #090d16;
            scroll-behavior: smooth;
        }
        
        /* Modern Scrollbars */
        .doc-scroll-area::-webkit-scrollbar,
        .custom-scroll::-webkit-scrollbar {
            width: 10px;
            height: 10px;
        }
        .doc-scroll-area::-webkit-scrollbar-track,
        .custom-scroll::-webkit-scrollbar-track {
            background: #090d16;
        }
        .doc-scroll-area::-webkit-scrollbar-thumb,
        .custom-scroll::-webkit-scrollbar-thumb {
            background: #334155;
            border-radius: 6px;
            border: 2px solid #090d16;
        }
        .doc-scroll-area::-webkit-scrollbar-thumb:hover,
        .custom-scroll::-webkit-scrollbar-thumb:hover {
            background: #475569;
        }

        /* Loading Spinner */
        .viewer-loading {
            position: absolute;
            top: 50%;
            left: 50%;
            transform: translate(-50%, -50%);
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 16px;
            text-align: center;
            z-index: 20;
        }
        .spinner {
            width: 44px;
            height: 44px;
            border: 4px solid rgba(255,255,255,0.1);
            border-top-color: <?php echo $iconInfo['color']; ?>;
            border-radius: 50%;
            animation: spin 0.8s linear infinite;
        }
        @keyframes spin {
            to { transform: rotate(360deg); }
        }
        .loading-text {
            font-size: 14px;
            color: #94a3b8;
        }

        /* Error Box */
        .render-error {
            background: #1e293b;
            border: 1px solid #334155;
            border-radius: 16px;
            padding: 36px 40px;
            text-align: center;
            max-width: 460px;
            box-shadow: 0 10px 30px rgba(0,0,0,0.5);
            margin: auto;
        }
        .render-error h3 {
            font-size: 17px;
            margin: 0 0 8px;
            color: #f1f5f9;
        }

        /* ----------------------------------------------------
           DOCX VIEWER STYLES
           ---------------------------------------------------- */
        .docx-wrapper-container {
            width: 100%;
            display: flex;
            flex-direction: column;
            align-items: center;
            transition: transform 0.15s cubic-bezier(0.4, 0, 0.2, 1);
            transform-origin: top center;
        }
        .docx-wrapper-container .docx-wrapper {
            background: transparent !important;
            padding: 0 !important;
            display: flex;
            flex-direction: column;
            align-items: center;
            width: 100%;
        }
        .docx-wrapper-container .docx-wrapper > section {
            background: #ffffff !important;
            color: #1e293b !important;
            box-shadow: 0 12px 36px rgba(0,0,0,0.5), 0 2px 6px rgba(0,0,0,0.2) !important;
            border-radius: 4px !important;
            margin: 0 auto 30px auto !important;
            padding: 60px 70px !important;
            box-sizing: border-box;
            max-width: 860px;
            width: 100%;
            min-height: 1100px;
            font-family: 'Segoe UI', Arial, sans-serif !important;
        }
        .docx-wrapper-container .docx-wrapper > section * {
            max-width: 100%;
        }

        /* Fallback Mammoth Rendered Doc */
        .mammoth-doc-card {
            background: #ffffff;
            color: #1e293b;
            box-shadow: 0 12px 36px rgba(0,0,0,0.5);
            border-radius: 6px;
            margin: 0 auto 30px;
            padding: 60px 70px;
            max-width: 860px;
            width: 100%;
            font-family: 'Segoe UI', Arial, sans-serif;
            font-size: 15px;
            line-height: 1.7;
        }
        .mammoth-doc-card h1, .mammoth-doc-card h2, .mammoth-doc-card h3 {
            color: #0f172a;
            margin-top: 1.5em;
            margin-bottom: 0.5em;
        }
        .mammoth-doc-card table {
            width: 100%;
            border-collapse: collapse;
            margin: 16px 0;
        }
        .mammoth-doc-card th, .mammoth-doc-card td {
            border: 1px solid #cbd5e1;
            padding: 8px 12px;
        }
        .mammoth-doc-card img {
            max-width: 100%;
            height: auto;
            border-radius: 4px;
        }

        /* ----------------------------------------------------
           SPREADSHEET (EXCEL/CSV) VIEWER STYLES
           ---------------------------------------------------- */
        .sheet-container {
            width: 100%;
            height: 100%;
            display: flex;
            flex-direction: column;
            background: #0f172a;
        }
        .sheet-toolbar-sub {
            height: 44px;
            background: #1e293b;
            border-bottom: 1px solid #334155;
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0 16px;
            flex-shrink: 0;
        }
        .sheet-search-input {
            background: #0f172a;
            border: 1px solid #334155;
            border-radius: 6px;
            padding: 5px 12px;
            color: #fff;
            font-size: 12px;
            outline: none;
            width: 220px;
        }
        .sheet-search-input:focus {
            border-color: #10b981;
        }
        .sheet-table-wrap {
            flex: 1;
            overflow: auto;
            background: #ffffff;
            color: #0f172a;
            padding: 0;
            position: relative;
        }
        .sheet-table-wrap table {
            border-collapse: collapse;
            width: 100%;
            font-size: 13px;
            font-family: 'Segoe UI', Arial, sans-serif;
            table-layout: auto;
        }
        .sheet-table-wrap th, .sheet-table-wrap td {
            border: 1px solid #e2e8f0;
            padding: 8px 14px;
            white-space: nowrap;
            text-align: left;
        }
        .sheet-table-wrap tr:first-child th, 
        .sheet-table-wrap tr:first-child td {
            background: #f1f5f9;
            font-weight: 700;
            position: sticky;
            top: 0;
            z-index: 10;
            border-bottom: 2px solid #cbd5e1;
            color: #0f172a;
        }
        .sheet-table-wrap tr:nth-child(even) td {
            background: #f8fafc;
        }
        .sheet-table-wrap tr:hover td {
            background: #e0f2fe !important;
        }
        .sheet-tabs-bar {
            height: 42px;
            background: #1e293b;
            border-top: 1px solid #334155;
            display: flex;
            align-items: center;
            padding: 0 12px;
            gap: 6px;
            overflow-x: auto;
            flex-shrink: 0;
        }
        .sheet-tab-btn {
            background: rgba(255,255,255,0.06);
            border: 1px solid #334155;
            color: #94a3b8;
            padding: 6px 14px;
            border-radius: 6px;
            font-size: 12px;
            font-weight: 600;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            white-space: nowrap;
            transition: all 0.15s;
        }
        .sheet-tab-btn:hover {
            background: rgba(255,255,255,0.12);
            color: #fff;
        }
        .sheet-tab-btn.active {
            background: #10b981;
            border-color: #10b981;
            color: #ffffff;
            box-shadow: 0 2px 6px rgba(16, 185, 129, 0.3);
        }

        /* ----------------------------------------------------
           PRESENTATION (POWERPOINT) VIEWER STYLES
           ---------------------------------------------------- */
        .pptx-container {
            width: 100%;
            height: 100%;
            display: flex;
            background: #090d16;
            position: relative;
            overflow: hidden;
        }
        
        /* Thumbnails Sidebar */
        .pptx-sidebar {
            width: 250px;
            background: #0f172a;
            border-right: 1px solid #1e293b;
            display: flex;
            flex-direction: column;
            flex-shrink: 0;
            transition: width 0.22s cubic-bezier(0.4, 0, 0.2, 1), transform 0.22s ease;
            z-index: 20;
            overflow: hidden;
        }
        .pptx-sidebar.collapsed {
            width: 0;
            border-right: none;
        }
        .pptx-sidebar-hdr {
            padding: 12px 14px;
            border-bottom: 1px solid #1e293b;
            display: flex;
            align-items: center;
            justify-content: space-between;
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: #94a3b8;
            background: #131d31;
            flex-shrink: 0;
        }
        .pptx-thumb-list {
            flex: 1;
            overflow-y: auto;
            padding: 12px 10px;
            display: flex;
            flex-direction: column;
            gap: 10px;
        }
        .pptx-thumb-item {
            display: flex;
            flex-direction: column;
            gap: 6px;
            padding: 8px;
            border-radius: 8px;
            background: rgba(255,255,255,0.03);
            border: 2px solid transparent;
            cursor: pointer;
            transition: all 0.15s ease;
            text-align: left;
        }
        .pptx-thumb-item:hover {
            background: rgba(255,255,255,0.08);
            transform: translateY(-1px);
        }
        .pptx-thumb-item.active {
            background: rgba(249, 115, 22, 0.12);
            border-color: #f97316;
            box-shadow: 0 0 12px rgba(249, 115, 22, 0.25);
        }
        .pptx-thumb-preview {
            width: 100%;
            aspect-ratio: 16 / 9;
            background: #1e293b;
            background-size: cover;
            background-position: center;
            border-radius: 4px;
            position: relative;
            overflow: hidden;
            border: 1px solid rgba(255,255,255,0.08);
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .pptx-thumb-preview img {
            width: 100%;
            height: 100%;
            object-fit: cover;
        }
        .pptx-thumb-num {
            position: absolute;
            top: 4px;
            left: 4px;
            background: rgba(0,0,0,0.75);
            color: #fff;
            font-size: 10px;
            font-weight: 700;
            padding: 1px 6px;
            border-radius: 4px;
            font-family: 'JetBrains Mono', monospace;
            backdrop-filter: blur(4px);
        }
        .pptx-thumb-meta {
            font-size: 11px;
            font-weight: 600;
            color: #cbd5e1;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        /* Main Presentation Canvas Area */
        .pptx-main {
            flex: 1;
            display: flex;
            flex-direction: column;
            min-width: 0;
            height: 100%;
            position: relative;
            background: radial-gradient(circle at center, #141f33 0%, #070c14 100%);
        }
        .pptx-subbar {
            height: 44px;
            background: rgba(15, 23, 42, 0.9);
            backdrop-filter: blur(8px);
            border-bottom: 1px solid #1e293b;
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0 16px;
            flex-shrink: 0;
            z-index: 10;
        }
        .pptx-stage {
            flex: 1;
            overflow: hidden;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 18px;
            position: relative;
            min-width: 0;
            min-height: 0;
            width: 100%;
            height: 100%;
            box-sizing: border-box;
        }
        .pptx-slide-canvas-wrap {
            width: 100%;
            height: 100%;
            display: flex;
            align-items: center;
            justify-content: center;
            position: relative;
            min-width: 0;
            min-height: 0;
            transition: transform 0.15s ease-out;
        }
        .pptx-slide-canvas {
            position: relative;
            background: #ffffff;
            border-radius: 10px;
            box-shadow: 0 20px 50px rgba(0, 0, 0, 0.8), 0 0 0 1px rgba(255,255,255,0.08);
            overflow: hidden;
            color: #0f172a;
            user-select: text;
            container-type: inline-size;
            margin: auto;
            flex-shrink: 0;
            transform-origin: center center;
            will-change: width, height;
        }
        .pptx-slide-bg {
            position: absolute;
            inset: 0;
            background-size: 100% 100%;
            background-position: center;
            background-repeat: no-repeat;
            pointer-events: none;
            z-index: 1;
        }
        .pptx-slide-layer {
            position: absolute;
            inset: 0;
            z-index: 2;
            pointer-events: none;
        }
        .pptx-shape-elem {
            position: absolute;
            pointer-events: auto;
            box-sizing: border-box;
            display: flex;
            flex-direction: column;
        }
        .pptx-shape-elem.img-elem img {
            width: 100%;
            height: 100%;
            object-fit: contain;
            display: block;
        }
        .pptx-shape-elem.txt-elem {
            line-height: 1.25;
            word-break: break-word;
            overflow-wrap: break-word;
            overflow: hidden;
        }
        .pptx-p {
            margin: 0;
            padding: 0;
        }

        /* Backdrop overlay for mobile sidebar */
        .pptx-backdrop {
            display: none;
            position: absolute;
            inset: 0;
            background: rgba(0, 0, 0, 0.65);
            backdrop-filter: blur(2px);
            z-index: 40;
        }
        .pptx-backdrop.open {
            display: block;
        }

        /* Outline / Notes View */
        .pptx-outline-view {
            width: 100%;
            max-width: 860px;
            background: #1e293b;
            border: 1px solid #334155;
            border-radius: 14px;
            padding: 36px 44px;
            color: #f1f5f9;
            box-shadow: 0 15px 40px rgba(0,0,0,0.5);
            margin: 0 auto;
        }
        .pptx-outline-view h2 {
            color: #38bdf8;
            margin-top: 0;
            margin-bottom: 20px;
            font-size: 24px;
            border-bottom: 2px solid #334155;
            padding-bottom: 12px;
        }
        .pptx-outline-view ul {
            padding-left: 24px;
            line-height: 1.8;
            font-size: 15px;
            color: #cbd5e1;
        }
        .pptx-outline-view li {
            margin-bottom: 10px;
        }
        .pptx-outline-img-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(min(100%, 200px), 1fr));
            gap: 16px;
            margin-top: 20px;
        }
        .pptx-outline-img-grid img {
            width: 100%;
            border-radius: 8px;
            border: 1px solid #334155;
            background: #0f172a;
        }

        /* Bottom Navigation Bar */
        .pptx-nav-bar {
            height: 52px;
            background: #1e293b;
            border-top: 1px solid #334155;
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0 20px;
            flex-shrink: 0;
            z-index: 10;
        }
        .pptx-progress-track {
            height: 3px;
            background: rgba(255,255,255,0.08);
            width: 100%;
            position: relative;
        }
        .pptx-progress-fill {
            height: 100%;
            background: linear-gradient(90deg, #f97316, #fb923c);
            transition: width 0.2s ease;
        }

        /* Fullscreen Presentation Slideshow Mode */
        .slideshow-active .hdr,
        .slideshow-active .pptx-sidebar,
        .slideshow-active .pptx-subbar,
        .slideshow-active .pptx-nav-bar {
            display: none !important;
        }
        .slideshow-active .pptx-container,
        .slideshow-active .pptx-main,
        .slideshow-active .pptx-stage {
            background: #000000 !important;
            padding: 0 !important;
        }
        .slideshow-active .pptx-slide-canvas-wrap {
            max-width: 100vw;
            height: 100vh;
        }
        .slideshow-active .pptx-slide-canvas {
            border-radius: 0 !important;
            box-shadow: none !important;
            max-height: 100vh;
            max-width: 177.77vh; /* 16:9 ratio */
        }
        .pptx-float-controls {
            position: fixed;
            bottom: 24px;
            left: 50%;
            transform: translateX(-50%);
            background: rgba(15, 23, 42, 0.92);
            backdrop-filter: blur(12px);
            border: 1px solid rgba(255,255,255,0.15);
            border-radius: 30px;
            padding: 6px 18px;
            display: none;
            align-items: center;
            gap: 14px;
            z-index: 1000;
            box-shadow: 0 10px 30px rgba(0,0,0,0.8);
        }
        .slideshow-active .pptx-float-controls {
            display: flex;
        }

        /* ----------------------------------------------------
           PDF & EMBED VIEWER STYLES
           ---------------------------------------------------- */
        .full-frame {
            width: 100%;
            height: 100%;
            border: none;
            background: #1e293b;
            display: block;
        }

        /* ----------------------------------------------------
           CODE, TEXT, MARKDOWN VIEWER STYLES
           ---------------------------------------------------- */
        .text-doc-card {
            background: #1e293b;
            border: 1px solid #334155;
            border-radius: 12px;
            box-shadow: 0 10px 30px rgba(0,0,0,0.5);
            max-width: 900px;
            width: 100%;
            margin: 0 auto 30px;
            overflow: hidden;
        }
        .text-doc-header {
            background: #0f172a;
            border-bottom: 1px solid #334155;
            padding: 10px 18px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            font-size: 12px;
            color: #94a3b8;
        }
        .text-doc-content {
            padding: 24px 28px;
            font-family: 'JetBrains Mono', monospace;
            font-size: 13px;
            line-height: 1.7;
            color: #e2e8f0;
            white-space: pre-wrap;
            word-break: break-word;
            overflow-x: auto;
        }
        .md-doc-card {
            background: #1e293b;
            border: 1px solid #334155;
            border-radius: 12px;
            box-shadow: 0 10px 30px rgba(0,0,0,0.5);
            max-width: 860px;
            width: 100%;
            margin: 0 auto 30px;
            padding: 48px 56px;
            color: #f1f5f9;
            line-height: 1.7;
            font-size: 15px;
        }
        .md-doc-card h1, .md-doc-card h2, .md-doc-card h3 {
            color: #38bdf8;
            margin-top: 1.5em;
            margin-bottom: 0.5em;
            border-bottom: 1px solid #334155;
            padding-bottom: 8px;
        }
        .md-doc-card code {
            background: #0f172a;
            padding: 2px 6px;
            border-radius: 4px;
            color: #f43f5e;
            font-family: 'JetBrains Mono', monospace;
            font-size: 13px;
        }
        .md-doc-card pre {
            background: #0f172a;
            border: 1px solid #334155;
            border-radius: 8px;
            padding: 16px;
            overflow-x: auto;
        }
        .md-doc-card pre code {
            background: transparent;
            padding: 0;
            color: #e2e8f0;
        }
        .md-doc-card table {
            width: 100%;
            border-collapse: collapse;
            margin: 16px 0;
        }
        .md-doc-card th, .md-doc-card td {
            border: 1px solid #334155;
            padding: 8px 12px;
        }
        .md-doc-card th {
            background: #0f172a;
        }

        /* ----------------------------------------------------
           IMAGE & MEDIA VIEWER STYLES
           ---------------------------------------------------- */
        .media-viewer-wrap {
            flex: 1;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
            overflow: auto;
            position: relative;
        }
        .media-img {
            max-width: 92%;
            max-height: 88vh;
            object-fit: contain;
            border-radius: 8px;
            box-shadow: 0 15px 40px rgba(0,0,0,0.6);
            transition: transform 0.2s cubic-bezier(0.4, 0, 0.2, 1);
        }
        .media-video {
            max-width: 90%;
            max-height: 85vh;
            border-radius: 12px;
            box-shadow: 0 15px 40px rgba(0,0,0,0.6);
            outline: none;
            background: #000;
        }
        .media-audio-card {
            background: #1e293b;
            border: 1px solid #334155;
            border-radius: 20px;
            padding: 40px;
            text-align: center;
            box-shadow: 0 15px 40px rgba(0,0,0,0.5);
            max-width: 480px;
            width: 100%;
        }
        .media-audio-card audio {
            width: 100%;
            margin-top: 24px;
            outline: none;
        }

        /* ----------------------------------------------------
           ZIP ARCHIVE VIEWER STYLES
           ---------------------------------------------------- */
        .zip-card {
            background: #1e293b;
            border: 1px solid #334155;
            border-radius: 12px;
            box-shadow: 0 10px 30px rgba(0,0,0,0.5);
            max-width: 800px;
            width: 100%;
            margin: 0 auto;
            overflow: hidden;
        }
        .zip-item {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 12px 18px;
            border-bottom: 1px solid #334155;
            font-size: 13px;
        }
        .zip-item:last-child {
            border-bottom: none;
        }
        .zip-item:hover {
            background: rgba(255,255,255,0.03);
        }

        /* Full Frame Iframe for PDF and direct embeds */
        .full-frame {
            width: 100%;
            height: 100%;
            border: none;
            display: block;
            flex: 1;
        }

        /* Responsive Breakpoints */
        @media (max-width: 992px) {
            .hdr-title {
                max-width: 260px;
            }
        }

        @media (max-width: 768px) {
            .hdr {
                padding: 6px 10px;
                gap: 6px;
                height: 52px;
            }
            .hdr-icon {
                width: 32px;
                height: 32px;
                font-size: 16px;
                border-radius: 8px;
            }
            .hdr-title {
                font-size: 13px;
                max-width: 160px;
            }
            .hdr-sub {
                display: none;
            }
            .hdr-toolbar {
                padding: 2px 4px;
                gap: 2px;
            }
            .tool-btn {
                padding: 5px 7px;
                font-size: 11px;
            }
            .btn {
                padding: 6px 10px;
                font-size: 12px;
            }
            .hide-mobile {
                display: none !important;
            }
            .pptx-sidebar {
                position: absolute;
                top: 0;
                bottom: 0;
                left: 0;
                width: 250px;
                z-index: 50;
                box-shadow: 8px 0 30px rgba(0,0,0,0.85);
                transform: translateX(-100%);
                transition: transform 0.25s cubic-bezier(0.4, 0, 0.2, 1);
            }
            .pptx-sidebar.open-mobile {
                transform: translateX(0);
            }
            .pptx-stage {
                padding: 6px;
            }
            .pptx-subbar {
                height: 38px;
                padding: 0 8px;
                font-size: 11px;
            }
            .pptx-nav-bar {
                height: 46px;
                padding: 0 8px;
                gap: 6px;
            }
            .pptx-slide-canvas {
                border-radius: 6px;
            }
            #pptx-slide-select {
                max-width: 140px;
                font-size: 11px;
                padding: 4px 6px;
            }
            .doc-scroll-area {
                padding: 10px 6px;
            }
            .docx-wrapper-container .docx-wrapper > section,
            .mammoth-doc-card {
                padding: 16px 10px !important;
                border-radius: 6px;
                font-size: 13px;
                max-width: 100% !important;
            }
            .docx-page {
                max-width: 100% !important;
                padding: 12px !important;
            }
        }

        @media (max-width: 480px) {
            .hdr {
                height: 48px;
                padding: 4px 8px;
            }
            .hdr-title {
                font-size: 12px;
                max-width: 110px;
            }
            .hdr-badge {
                display: none;
            }
            .hdr-icon {
                display: none;
            }
            .tool-btn {
                padding: 4px 6px;
                font-size: 10px;
            }
            .btn {
                padding: 5px 8px;
            }
            .pptx-subbar {
                height: 34px;
                padding: 0 6px;
            }
            .pptx-nav-bar {
                height: 42px;
                padding: 0 6px;
            }
            #pptx-slide-select {
                max-width: 110px;
            }
        }

        /* Print styles */
        @media print {
            body { background: #fff !important; color: #000 !important; }
            .hdr { display: none !important; }
            .doc-scroll-area { padding: 0 !important; overflow: visible !important; }
            .docx-wrapper-container .docx-wrapper > section,
            .mammoth-doc-card {
                box-shadow: none !important;
                padding: 0 !important;
                margin: 0 !important;
                max-width: 100% !important;
            }
        }
    </style>
</head>
<body>

    <!-- Header Navigation & Controls -->
    <div class="hdr">
        <div class="hdr-left">
            <a href="<?php echo $dashLink; ?>" class="btn btn-ghost" title="Return to Materials" style="padding: 7px 12px; gap: 6px;">
                <i class="fa fa-arrow-left"></i> <span style="font-size:12px;">Back</span>
            </a>
            <div class="hdr-icon">
                <i class="fa <?php echo $iconInfo['icon']; ?>"></i>
            </div>
            <div class="hdr-meta">
                <div class="hdr-title" title="<?php echo htmlspecialchars($mod['title'] ?? $filename); ?>">
                    <?php echo htmlspecialchars($mod['title'] ?? $filename); ?>
                    <span class="hdr-badge"><?php echo strtoupper($ext); ?></span>
                </div>
                <div class="hdr-sub" title="<?php echo htmlspecialchars($filename); ?>">
                    <?php echo htmlspecialchars($filename); ?> &bull; <?php echo $fileSizeFormatted; ?>
                </div>
            </div>
        </div>

        <!-- Dynamic Toolbar for Documents, Spreadsheets, Images -->
        <div class="hdr-toolbar" id="top-toolbar">
            <?php if (in_array($ext, ['pptx', 'ppt'])): ?>
                <button class="tool-btn" id="pptx-sidebar-btn" onclick="toggleSidebar()" title="Toggle Slides Sidebar">
                    <i class="fa fa-th-list"></i> <span class="hide-mobile">Slides</span>
                </button>
                <div class="tool-divider"></div>
                <button class="tool-btn" id="pptx-mode-btn" onclick="toggleViewMode()" title="Toggle Slide / Notes Mode">
                    <i class="fa fa-align-left"></i> <span class="hide-mobile">Notes View</span>
                </button>
                <div class="tool-divider"></div>
                <button class="tool-btn" onclick="startSlideshow()" title="Start Fullscreen Slideshow" style="color: #f97316; font-weight: 700;">
                    <i class="fa fa-play"></i> <span class="hide-mobile">Present</span>
                </button>
                <div class="tool-divider"></div>
            <?php endif; ?>

            <?php if (in_array($ext, ['docx', 'doc', 'xlsx', 'xls', 'csv', 'md', 'txt', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'svg'])): ?>
                <button class="tool-btn" onclick="zoomOut()" title="Zoom Out"><i class="fa fa-search-minus"></i></button>
                <span class="zoom-indicator" id="zoom-val">100%</span>
                <button class="tool-btn" onclick="zoomIn()" title="Zoom In"><i class="fa fa-search-plus"></i></button>
                <button class="tool-btn" onclick="zoomReset()" title="Reset Zoom"><i class="fa fa-arrows-alt"></i> <span class="hide-mobile">Fit</span></button>
                <div class="tool-divider"></div>
            <?php endif; ?>

            <?php if (in_array($ext, ['docx', 'doc', 'md', 'txt', 'html'])): ?>
                <button class="tool-btn" onclick="window.print()" title="Print Document"><i class="fa fa-print"></i> <span class="hide-mobile">Print</span></button>
                <div class="tool-divider"></div>
            <?php endif; ?>

            <button class="tool-btn" onclick="toggleFullScreen()" title="Toggle Fullscreen" id="fs-btn">
                <i class="fa fa-expand"></i> <span class="hide-mobile">Fullscreen</span>
            </button>
        </div>

        <div class="hdr-right">
            <a href="<?php echo $dlUrl; ?>" class="btn btn-accent" download title="Download File">
                <i class="fa fa-download"></i> <span class="hide-mobile">Download</span>
            </a>
        </div>
    </div>

    <!-- Viewer Canvas -->
    <div class="view-container">

        <!-- 1. WORD DOCUMENT (.docx, .doc) -->
        <?php if (in_array($ext, ['docx', 'doc'])): ?>
            <div class="doc-scroll-area custom-scroll" id="doc-scroll-wrap">
                <div id="viewer-loading" class="viewer-loading">
                    <div class="spinner"></div>
                    <div class="loading-text">Rendering <strong><?php echo htmlspecialchars($filename); ?></strong>...</div>
                </div>
                <div id="docx-container" class="docx-wrapper-container" style="display:none;"></div>
            </div>

            <script>
                (function() {
                    const rawUrl = <?php echo json_encode($rawUrl); ?>;
                    const docContainer = document.getElementById('docx-container');
                    const loadingEl = document.getElementById('viewer-loading');
                    let currentZoom = 100;

                    window.zoomIn = function() {
                        if (currentZoom < 180) {
                            currentZoom += 10;
                            updateDocZoom();
                        }
                    };

                    window.zoomOut = function() {
                        if (currentZoom > 60) {
                            currentZoom -= 10;
                            updateDocZoom();
                        }
                    };

                    window.zoomReset = function() {
                        currentZoom = 100;
                        updateDocZoom();
                    };

                    function updateDocZoom() {
                        const zv = document.getElementById('zoom-val');
                        if (zv) zv.innerText = currentZoom + '%';
                        if (docContainer) {
                            docContainer.style.transform = `scale(${currentZoom / 100})`;
                        }
                    }

                    // Fetch and render DOCX directly
                    fetch(rawUrl)
                        .then(res => {
                            if (!res.ok) throw new Error('HTTP error ' + res.status);
                            return res.blob();
                        })
                        .then(blob => {
                            if (typeof docx !== 'undefined' && docx.renderAsync) {
                                return docx.renderAsync(blob, docContainer, null, {
                                    className: 'docx-page',
                                    inWrapper: true,
                                    ignoreWidth: false,
                                    ignoreHeight: false,
                                    ignoreFonts: false,
                                    breakPages: true,
                                    useBase64URL: true,
                                    renderHeaders: true,
                                    renderFooters: true,
                                    renderFootnotes: true,
                                    renderEndnotes: true
                                }).then(() => {
                                    if (loadingEl) loadingEl.style.display = 'none';
                                    docContainer.style.display = 'flex';
                                });
                            } else if (typeof mammoth !== 'undefined') {
                                return blob.arrayBuffer().then(ab => mammoth.convertToHtml({arrayBuffer: ab})).then(result => {
                                    docContainer.innerHTML = '<div class="mammoth-doc-card">' + result.value + '</div>';
                                    if (loadingEl) loadingEl.style.display = 'none';
                                    docContainer.style.display = 'flex';
                                });
                            } else {
                                throw new Error('DOCX rendering library not available');
                            }
                        })
                        .catch(err => {
                            console.warn('Primary DOCX renderer encountered an issue, trying Mammoth HTML fallback:', err);
                            fetch(rawUrl)
                                .then(r => r.arrayBuffer())
                                .then(ab => {
                                    if (typeof mammoth !== 'undefined') {
                                        return mammoth.convertToHtml({arrayBuffer: ab});
                                    }
                                    throw new Error('Mammoth fallback unavailable');
                                })
                                .then(result => {
                                    docContainer.innerHTML = '<div class="mammoth-doc-card">' + (result.value || '<p>Document loaded.</p>') + '</div>';
                                    if (loadingEl) loadingEl.style.display = 'none';
                                    docContainer.style.display = 'flex';
                                })
                                .catch(e => {
                                    console.error('All docx renderers failed:', e);
                                    if (loadingEl) {
                                        loadingEl.innerHTML = `
                                            <div class="render-error">
                                                <i class="fa fa-file-word-o" style="font-size:48px;color:#3b82f6;margin-bottom:14px;display:block;"></i>
                                                <h3>Unable to render Word Document directly</h3>
                                                <p style="color:#94a3b8;font-size:13px;margin-bottom:16px;">This document format can be downloaded or opened directly.</p>
                                                <a href="<?php echo $dlUrl; ?>" class="btn btn-accent" download><i class="fa fa-download"></i> Download File</a>
                                            </div>
                                        `;
                                    }
                                });
                        });
                })();
            </script>

        <!-- 2. SPREADSHEET (.xlsx, .xls, .csv) -->
        <?php elseif (in_array($ext, ['xlsx', 'xls', 'csv'])): ?>
            <div class="sheet-container" id="sheet-container">
                <div class="sheet-toolbar-sub">
                    <div style="display:flex;align-items:center;gap:8px;">
                        <i class="fa fa-search" style="color:#94a3b8;font-size:12px;"></i>
                        <input type="text" id="sheet-filter" class="sheet-search-input" placeholder="Search in spreadsheet..." onkeyup="filterSheetRows()">
                    </div>
                    <div id="sheet-row-count" style="font-size:12px;color:#94a3b8;">Loading rows...</div>
                </div>
                <div class="sheet-table-wrap custom-scroll" id="sheet-table-wrap">
                    <div id="viewer-loading" class="viewer-loading">
                        <div class="spinner"></div>
                        <div class="loading-text">Parsing spreadsheet...</div>
                    </div>
                </div>
                <div class="sheet-tabs-bar" id="sheet-tabs-bar"></div>
            </div>

            <script>
                (function() {
                    const rawUrl = <?php echo json_encode($rawUrl); ?>;
                    const tableWrap = document.getElementById('sheet-table-wrap');
                    const tabsBar = document.getElementById('sheet-tabs-bar');
                    let workbook = null;
                    let currentSheetIndex = 0;
                    let currentZoom = 100;

                    window.zoomIn = function() {
                        if (currentZoom < 180) {
                            currentZoom += 10;
                            tableWrap.style.zoom = currentZoom + '%';
                            document.getElementById('zoom-val').innerText = currentZoom + '%';
                        }
                    };
                    window.zoomOut = function() {
                        if (currentZoom > 60) {
                            currentZoom -= 10;
                            tableWrap.style.zoom = currentZoom + '%';
                            document.getElementById('zoom-val').innerText = currentZoom + '%';
                        }
                    };
                    window.zoomReset = function() {
                        currentZoom = 100;
                        tableWrap.style.zoom = '100%';
                        document.getElementById('zoom-val').innerText = '100%';
                    };

                    fetch(rawUrl)
                        .then(r => r.arrayBuffer())
                        .then(ab => {
                            if (typeof XLSX === 'undefined') throw new Error('SheetJS XLSX not found');
                            workbook = XLSX.read(ab, {type: 'array', cellDates: true});
                            if (!workbook.SheetNames || workbook.SheetNames.length === 0) throw new Error('No sheets found');

                            tabsBar.innerHTML = workbook.SheetNames.map((name, i) => `
                                <button class="sheet-tab-btn ${i === 0 ? 'active' : ''}" onclick="switchSheet(${i})">
                                    <i class="fa fa-table"></i> ${escapeHtml(name)}
                                </button>
                            `).join('');

                            switchSheet(0);
                        })
                        .catch(err => {
                            console.error('XLSX error:', err);
                            tableWrap.innerHTML = `
                                <div class="render-error" style="margin-top:60px;">
                                    <i class="fa fa-file-excel-o" style="font-size:48px;color:#10b981;margin-bottom:14px;display:block;"></i>
                                    <h3>Unable to parse spreadsheet</h3>
                                    <p style="color:#94a3b8;font-size:13px;margin-bottom:16px;">This spreadsheet could not be converted to table view.</p>
                                    <a href="<?php echo $dlUrl; ?>" class="btn btn-accent" download><i class="fa fa-download"></i> Download Spreadsheet</a>
                                </div>
                            `;
                        });

                    window.switchSheet = function(idx) {
                        currentSheetIndex = idx;
                        document.querySelectorAll('.sheet-tab-btn').forEach((btn, i) => {
                            if (i === idx) btn.classList.add('active');
                            else btn.classList.remove('active');
                        });
                        const name = workbook.SheetNames[idx];
                        const sheet = workbook.Sheets[name];
                        const html = XLSX.utils.sheet_to_html(sheet, {header: '', footer: ''});
                        tableWrap.innerHTML = html;

                        const rows = tableWrap.querySelectorAll('tr');
                        const rowCountEl = document.getElementById('sheet-row-count');
                        if (rowCountEl) rowCountEl.innerText = (rows.length ? rows.length - 1 : 0) + ' rows';
                    };

                    window.filterSheetRows = function() {
                        const filter = document.getElementById('sheet-filter').value.toLowerCase();
                        const rows = tableWrap.querySelectorAll('tbody tr, table tr');
                        let visible = 0;
                        rows.forEach((row, i) => {
                            if (i === 0) return; // Keep header
                            const text = row.innerText.toLowerCase();
                            if (!filter || text.includes(filter)) {
                                row.style.display = '';
                                visible++;
                            } else {
                                row.style.display = 'none';
                            }
                        });
                        const rowCountEl = document.getElementById('sheet-row-count');
                        if (rowCountEl) rowCountEl.innerText = visible + ' matching rows';
                    };

                    function escapeHtml(str) {
                        return (str || '').replace(/[&<>"']/g, m => ({ '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;' })[m]);
                    }
                })();
            </script>

        <!-- 3. POWERPOINT (.pptx, .ppt) -->
        <?php elseif (in_array($ext, ['pptx', 'ppt'])): ?>
            <div class="pptx-container" id="pptx-container">
                <!-- Left Slide Thumbnails Sidebar -->
                <div class="pptx-sidebar" id="pptx-sidebar">
                    <div class="pptx-sidebar-hdr">
                        <span><i class="fa fa-th-large" style="color:#f97316;"></i> Slides (<span id="pptx-slide-total-badge">0</span>)</span>
                        <button class="tool-btn" onclick="toggleSidebar()" title="Collapse Sidebar" style="padding: 2px 6px; font-size: 11px;">
                            <i class="fa fa-angle-left"></i>
                        </button>
                    </div>
                    <div class="pptx-thumb-list custom-scroll" id="pptx-thumb-list">
                        <!-- Thumbnails injected dynamically -->
                    </div>
                </div>

                <!-- Backdrop Overlay for Mobile Sidebar -->
                <div class="pptx-backdrop" id="pptx-backdrop" onclick="toggleSidebar()"></div>

                <!-- Main Stage & Navigation -->
                <div class="pptx-main" id="pptx-main">
                    <!-- Top Subbar (Controls & Jump) -->
                    <div class="pptx-subbar" id="pptx-subbar">
                        <div style="display:flex;align-items:center;gap:10px;">
                            <button class="tool-btn" id="pptx-sidebar-open-btn" onclick="toggleSidebar()" title="Show Slides Sidebar" style="display:none;">
                                <i class="fa fa-th-list"></i>
                            </button>
                            <span id="pptx-stage-counter" style="font-size:13px;font-weight:700;color:#cbd5e1;font-family:'JetBrains Mono',monospace;">Slide 1 of 1</span>
                        </div>
                        <div style="display:flex;align-items:center;gap:8px;">
                            <button class="tool-btn" onclick="zoomSlide(-10)" title="Zoom Out"><i class="fa fa-search-minus"></i></button>
                            <span class="zoom-indicator" id="pptx-zoom-val">100%</span>
                            <button class="tool-btn" onclick="zoomSlide(10)" title="Zoom In"><i class="fa fa-search-plus"></i></button>
                            <button class="tool-btn" onclick="resetSlideZoom()" title="Fit Slide"><i class="fa fa-arrows-alt"></i> <span class="hide-mobile">Fit</span></button>
                            <div class="tool-divider"></div>
                            <button class="tool-btn" onclick="startSlideshow()" title="Present Slideshow" style="color:#f97316;font-weight:700;">
                                <i class="fa fa-play"></i> <span class="hide-mobile">Present</span>
                            </button>
                        </div>
                    </div>

                    <!-- Progress bar -->
                    <div class="pptx-progress-track">
                        <div class="pptx-progress-fill" id="pptx-progress-fill" style="width: 0%;"></div>
                    </div>

                    <!-- Stage (Slide Display) -->
                    <div class="pptx-stage custom-scroll" id="pptx-stage">
                        <div id="viewer-loading" class="viewer-loading">
                            <div class="spinner"></div>
                            <div class="loading-text">Rendering presentation slides...</div>
                        </div>

                        <!-- Graphical Slide View Container -->
                        <div class="pptx-slide-canvas-wrap" id="pptx-slide-canvas-wrap" style="display:none;">
                            <div class="pptx-slide-canvas" id="pptx-slide-canvas">
                                <!-- Background Image / Color Layer -->
                                <div class="pptx-slide-bg" id="pptx-slide-bg"></div>
                                <!-- Positioned Content & Elements Layer -->
                                <div class="pptx-slide-layer" id="pptx-slide-layer"></div>
                            </div>
                        </div>

                        <!-- Text / Outline Reading View Container (Hidden by default) -->
                        <div class="pptx-outline-view custom-scroll" id="pptx-outline-view" style="display:none;">
                            <h2 id="pptx-outline-title">Slide Title</h2>
                            <ul id="pptx-outline-body"></ul>
                            <div class="pptx-outline-img-grid" id="pptx-outline-imgs"></div>
                        </div>
                    </div>

                    <!-- Bottom Nav Bar -->
                    <div class="pptx-nav-bar" id="pptx-nav-bar">
                        <div style="display:flex;align-items:center;gap:10px;">
                            <button class="tool-btn" onclick="prevSlide()" id="pptx-prev-btn" title="Previous Slide (Left Arrow)"><i class="fa fa-chevron-left"></i> <span class="hide-mobile">Previous</span></button>
                            <select id="pptx-slide-select" onchange="goToSlide(parseInt(this.value))" style="background:#0f172a;border:1px solid #334155;color:#f8fafc;padding:5px 10px;border-radius:6px;font-size:12px;font-weight:600;outline:none;cursor:pointer;">
                            </select>
                            <button class="tool-btn" onclick="nextSlide()" id="pptx-next-btn" title="Next Slide (Right Arrow or Space)"><span class="hide-mobile">Next </span><i class="fa fa-chevron-right"></i></button>
                        </div>
                        <div style="display:flex;align-items:center;gap:12px;font-size:12px;color:#94a3b8;">
                            <span class="hide-mobile"><i class="fa fa-keyboard-o"></i> Use &larr; &rarr; or Spacebar to navigate</span>
                            <div class="tool-divider hide-mobile"></div>
                            <button class="tool-btn" onclick="toggleViewMode()" id="pptx-subbar-mode-btn">
                                <i class="fa fa-align-left"></i> <span class="hide-mobile">Notes View</span>
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Floating Controls during Fullscreen Slideshow -->
                <div class="pptx-float-controls" id="pptx-float-controls">
                    <button class="tool-btn" onclick="prevSlide()" title="Previous Slide"><i class="fa fa-chevron-left"></i></button>
                    <span id="pptx-float-counter" style="font-size:13px;font-weight:700;color:#fff;font-family:'JetBrains Mono',monospace;">1 / 1</span>
                    <button class="tool-btn" onclick="nextSlide()" title="Next Slide"><i class="fa fa-chevron-right"></i></button>
                    <div class="tool-divider"></div>
                    <button class="tool-btn" onclick="exitSlideshow()" title="Exit Slideshow (ESC)"><i class="fa fa-times"></i> Exit</button>
                </div>
            </div>

            <script>
                (function() {
                    const rawUrl = <?php echo json_encode($rawUrl); ?>;
                    const loadingEl = document.getElementById('viewer-loading');
                    const canvasWrap = document.getElementById('pptx-slide-canvas-wrap');
                    const slideCanvas = document.getElementById('pptx-slide-canvas');
                    const slideBg = document.getElementById('pptx-slide-bg');
                    const slideLayer = document.getElementById('pptx-slide-layer');
                    const outlineView = document.getElementById('pptx-outline-view');
                    const outlineTitle = document.getElementById('pptx-outline-title');
                    const outlineBody = document.getElementById('pptx-outline-body');
                    const outlineImgs = document.getElementById('pptx-outline-imgs');
                    
                    const stageCounter = document.getElementById('pptx-stage-counter');
                    const floatCounter = document.getElementById('pptx-float-counter');
                    const slideSelect = document.getElementById('pptx-slide-select');
                    const progressFill = document.getElementById('pptx-progress-fill');
                    const totalBadge = document.getElementById('pptx-slide-total-badge');
                    const thumbList = document.getElementById('pptx-thumb-list');

                    let slidesData = [];
                    let currentSlide = 0;
                    let currentZoom = 100;
                    let isOutlineMode = false;
                    let slideRatio = 16 / 9;

                    // Load & Parse PPTX using JSZip
                    fetch(rawUrl)
                        .then(r => {
                            if (!r.ok) throw new Error('HTTP ' + r.status + ': Could not fetch presentation file');
                            return r.arrayBuffer();
                        })
                        .then(ab => JSZip.loadAsync(ab))
                        .then(async zip => {
                            // 1. Determine slide aspect ratio from ppt/presentation.xml
                            let slideW = 18288000, slideH = 10287000;
                            try {
                                const presXml = await zip.file('ppt/presentation.xml')?.async('string');
                                if (presXml) {
                                    const szM = presXml.match(/<p:sldSz[^>]+cx="(\d+)"[^>]+cy="(\d+)"/);
                                    if (szM) {
                                        slideW = parseInt(szM[1]);
                                        slideH = parseInt(szM[2]);
                                        if (slideW && slideH) slideRatio = slideW / slideH;
                                    }
                                }
                            } catch(e) {
                                console.warn('Could not read slide size, defaulting to 16:9', e);
                            }
                            slideCanvas.style.aspectRatio = slideRatio.toFixed(4);

                            // 2. Pre-extract all images from ppt/media/* into Data URLs
                            const mediaMap = {};
                            const mediaPromises = [];
                            zip.forEach((path, file) => {
                                if (path.startsWith('ppt/media/')) {
                                    const baseName = path.replace('ppt/media/', '');
                                    const ext = baseName.split('.').pop().toLowerCase();
                                    const mime = (ext === 'png') ? 'image/png' : ((ext === 'svg') ? 'image/svg+xml' : 'image/jpeg');
                                    mediaPromises.push(
                                        file.async('base64').then(b64 => {
                                            mediaMap[baseName] = `data:${mime};base64,${b64}`;
                                        }).catch(err => console.warn('Failed extracting media:', path, err))
                                    );
                                }
                            });
                            await Promise.all(mediaPromises);

                            // 3. Find and sort all slide XML files
                            const slidePaths = [];
                            zip.forEach((path) => {
                                if (path.match(/^ppt\/slides\/slide\d+\.xml$/i)) {
                                    slidePaths.push(path);
                                }
                            });
                            slidePaths.sort((a, b) => {
                                const na = parseInt((a.match(/\d+/) || [0])[0]);
                                const nb = parseInt((b.match(/\d+/) || [0])[0]);
                                return na - nb;
                            });

                            if (slidePaths.length === 0) throw new Error('No presentation slides found');

                            // 4. Parse each slide XML and its relationship file
                            const parsedSlides = [];
                            for (let i = 0; i < slidePaths.length; i++) {
                                const sPath = slidePaths[i];
                                const sNum = i + 1;
                                const xmlStr = await zip.file(sPath).async('string');
                                const relsPath = sPath.replace('ppt/slides/', 'ppt/slides/_rels/') + '.rels';
                                const relsFile = zip.file(relsPath);
                                const relsStr = relsFile ? await relsFile.async('string') : null;

                                // Parse Relationships for image targets
                                const relMap = {};
                                if (relsStr) {
                                    try {
                                        const rDoc = new DOMParser().parseFromString(relsStr, 'application/xml');
                                        const relNodes = rDoc.getElementsByTagName('Relationship');
                                        for (let r = 0; r < relNodes.length; r++) {
                                            const rel = relNodes[r];
                                            const rId = rel.getAttribute('Id');
                                            const target = rel.getAttribute('Target') || '';
                                            const tFile = target.split('/').pop();
                                            if (mediaMap[tFile]) {
                                                relMap[rId] = mediaMap[tFile];
                                            }
                                        }
                                    } catch(re) {
                                        console.warn('Error parsing rels for slide ' + sNum, re);
                                    }
                                }

                                // Parse Slide XML
                                const sDoc = new DOMParser().parseFromString(xmlStr, 'application/xml');
                                let bgImage = null;
                                const elements = [];
                                const outlineTexts = [];
                                const outlineImages = [];
                                let primaryTitle = '';

                                // Parse all shapes (<p:sp>, <p:pic>)
                                const shapes = Array.from(sDoc.getElementsByTagName('p:sp')).concat(Array.from(sDoc.getElementsByTagName('p:pic')));

                                shapes.forEach(sp => {
                                    const off = sp.getElementsByTagName('a:off')[0];
                                    const extEl = sp.getElementsByTagName('a:ext')[0];
                                    const blip = sp.getElementsByTagName('a:blip')[0];

                                    const x = off ? parseInt(off.getAttribute('x') || '0') : 0;
                                    const y = off ? parseInt(off.getAttribute('y') || '0') : 0;
                                    const cx = extEl ? parseInt(extEl.getAttribute('cx') || '0') : 0;
                                    const cy = extEl ? parseInt(extEl.getAttribute('cy') || '0') : 0;

                                    const leftPct = (x / slideW) * 100;
                                    const topPct = (y / slideH) * 100;
                                    const widthPct = (cx / slideW) * 100;
                                    const heightPct = (cy / slideH) * 100;

                                    // Check if shape is an image
                                    if (blip) {
                                        const embedId = blip.getAttribute('r:embed');
                                        const imgSrc = relMap[embedId];
                                        if (imgSrc) {
                                            // Check if it's the slide background (covers >= 75% of slide)
                                            if (cx >= slideW * 0.75 && cy >= slideH * 0.75 && !bgImage) {
                                                bgImage = imgSrc;
                                            } else {
                                                elements.push({
                                                    type: 'image',
                                                    src: imgSrc,
                                                    left: Math.max(0, leftPct),
                                                    top: Math.max(0, topPct),
                                                    width: Math.min(100, widthPct),
                                                    height: Math.min(100, heightPct)
                                                });
                                                outlineImages.push(imgSrc);
                                            }
                                        }
                                    }

                                    // Parse text inside shape
                                    const pNodes = Array.from(sp.getElementsByTagName('a:p'));
                                    const paragraphs = [];

                                    pNodes.forEach(p => {
                                        const pPr = p.getElementsByTagName('a:pPr')[0];
                                        let align = 'left';
                                        if (pPr) {
                                            const algnAttr = pPr.getAttribute('algn');
                                            if (algnAttr === 'ctr') align = 'center';
                                            else if (algnAttr === 'r') align = 'right';
                                            else if (algnAttr === 'just') align = 'justify';
                                        }

                                        const rNodes = Array.from(p.getElementsByTagName('a:r'));
                                        const runs = [];
                                        rNodes.forEach(r => {
                                            const tNode = r.getElementsByTagName('a:t')[0];
                                            if (!tNode) return;
                                            const text = tNode.textContent || '';
                                            if (!text) return;

                                            const rPr = r.getElementsByTagName('a:rPr')[0];
                                            let sz = 1400; // default 14pt
                                            let bold = false;
                                            let italic = false;
                                            let color = null;

                                            if (rPr) {
                                                const szAttr = rPr.getAttribute('sz');
                                                if (szAttr) sz = parseInt(szAttr);
                                                bold = rPr.getAttribute('b') === '1' || rPr.getAttribute('b') === 'true';
                                                italic = rPr.getAttribute('i') === '1' || rPr.getAttribute('i') === 'true';
                                                
                                                const clrNode = rPr.getElementsByTagName('a:srgbClr')[0];
                                                if (clrNode) {
                                                    const hex = clrNode.getAttribute('val');
                                                    if (hex) color = '#' + hex;
                                                }
                                            }

                                            runs.push({
                                                text: text,
                                                sz: sz,
                                                bold: bold,
                                                italic: italic,
                                                color: color
                                            });
                                        });

                                        if (runs.length > 0) {
                                            const fullPText = runs.map(r => r.text).join('').trim();
                                            if (fullPText) {
                                                paragraphs.push({ align: align, runs: runs, fullText: fullPText });
                                                outlineTexts.push(fullPText);
                                                if (!primaryTitle && fullPText.length < 90) {
                                                    primaryTitle = fullPText;
                                                }
                                            }
                                        }
                                    });

                                    if (paragraphs.length > 0) {
                                        elements.push({
                                            type: 'text',
                                            left: Math.max(0, leftPct),
                                            top: Math.max(0, topPct),
                                            width: Math.min(100, Math.max(10, widthPct)),
                                            height: Math.min(100, Math.max(5, heightPct)),
                                            paragraphs: paragraphs
                                        });
                                    }
                                });

                                parsedSlides.push({
                                    num: sNum,
                                    title: primaryTitle || `Slide ${sNum}`,
                                    bgImage: bgImage,
                                    elements: elements,
                                    outlineTexts: outlineTexts,
                                    outlineImages: outlineImages
                                });
                            }

                            slidesData = parsedSlides;

                            // 5. Initialize Presentation UI
                            if (loadingEl) loadingEl.style.display = 'none';
                            canvasWrap.style.display = 'flex';
                            totalBadge.innerText = slidesData.length;

                            // Build slide select options
                            slideSelect.innerHTML = slidesData.map((s, idx) => 
                                `<option value="${idx}">Slide ${s.num}: ${escapeHtml(s.title.substring(0, 32))}${s.title.length > 32 ? '...' : ''}</option>`
                            ).join('');

                            // Build sidebar thumbnails
                            thumbList.innerHTML = slidesData.map((s, idx) => `
                                <div class="pptx-thumb-item ${idx === 0 ? 'active' : ''}" id="thumb-item-${idx}" onclick="goToSlide(${idx})">
                                    <div class="pptx-thumb-preview" style="${s.bgImage ? `background-image: url('${s.bgImage}');` : 'background: #1e293b;'}">
                                        <span class="pptx-thumb-num">${s.num}</span>
                                        ${!s.bgImage ? `<i class="fa fa-file-powerpoint-o" style="color:#f97316;font-size:20px;opacity:0.6;"></i>` : ''}
                                    </div>
                                    <div class="pptx-thumb-meta" title="${escapeHtml(s.title)}">
                                        ${escapeHtml(s.title)}
                                    </div>
                                </div>
                            `).join('');

                            // Check if mobile on initial load
                            if (window.innerWidth <= 768) {
                                const sb = document.getElementById('pptx-sidebar');
                                const openBtn = document.getElementById('pptx-sidebar-open-btn');
                                if (sb) sb.classList.add('collapsed');
                                if (openBtn) openBtn.style.display = 'inline-flex';
                            }

                            // Render first slide and auto-fit
                            renderSlide(0);
                            scheduleAutoFit();
                            setTimeout(scheduleAutoFit, 50);

                            // Setup ResizeObserver for smooth auto-resize
                            const stageEl = document.getElementById('pptx-stage');
                            if (window.ResizeObserver && stageEl) {
                                new ResizeObserver(() => {
                                    scheduleAutoFit();
                                }).observe(stageEl);
                            }

                            // Mobile touch swipe gestures
                            if (stageEl) {
                                let touchStartX = 0;
                                let touchStartY = 0;
                                stageEl.addEventListener('touchstart', e => {
                                    if (e.touches.length === 1) {
                                        touchStartX = e.touches[0].clientX;
                                        touchStartY = e.touches[0].clientY;
                                    }
                                }, { passive: true });

                                stageEl.addEventListener('touchend', e => {
                                    if (e.changedTouches.length === 1) {
                                        const diffX = e.changedTouches[0].clientX - touchStartX;
                                        const diffY = e.changedTouches[0].clientY - touchStartY;
                                        if (Math.abs(diffX) > 45 && Math.abs(diffX) > Math.abs(diffY) * 1.4) {
                                            if (diffX < 0) nextSlide();
                                            else prevSlide();
                                        }
                                    }
                                }, { passive: true });
                            }
                        })
                        .catch(err => {
                            console.error('Presentation viewer load error:', err);
                            if (loadingEl) {
                                loadingEl.innerHTML = `
                                    <div class="render-error">
                                        <i class="fa fa-file-powerpoint-o" style="font-size:48px;color:#f97316;margin-bottom:14px;display:block;"></i>
                                        <h3>Presentation File Ready</h3>
                                        <p style="color:#94a3b8;font-size:13px;margin-bottom:16px;">The presentation can be opened directly or downloaded to your device.</p>
                                        <div style="display:flex;gap:10px;justify-content:center;">
                                            <a href="<?php echo $dlUrl; ?>" class="btn btn-accent" download><i class="fa fa-download"></i> Download Presentation</a>
                                            <button class="btn btn-ghost" onclick="toggleIframeFallback()"><i class="fa fa-external-link"></i> Web Viewer</button>
                                        </div>
                                    </div>
                                `;
                            }
                        });

                    // RequestAnimationFrame throttled auto-fit scheduler
                    let resizeRaf = null;
                    function scheduleAutoFit() {
                        if (resizeRaf) cancelAnimationFrame(resizeRaf);
                        resizeRaf = requestAnimationFrame(() => {
                            autoFitSlide();
                        });
                    }

                    // Auto-fit & auto-resize engine: fits the slide canvas perfectly to available viewport area
                    window.autoFitSlide = function() {
                        const stage = document.getElementById('pptx-stage');
                        if (!stage || !slideCanvas || isOutlineMode) return;

                        // Dynamically compute exact available inner space
                        const stageStyle = window.getComputedStyle(stage);
                        const padX = (parseFloat(stageStyle.paddingLeft) || 0) + (parseFloat(stageStyle.paddingRight) || 0);
                        const padY = (parseFloat(stageStyle.paddingTop) || 0) + (parseFloat(stageStyle.paddingBottom) || 0);

                        const availW = Math.max(60, stage.clientWidth - padX);
                        const availH = Math.max(60, stage.clientHeight - padY);

                        const r = slideRatio || (16 / 9);
                        let baseW, baseH;

                        // Calculate constrained dimensions preserving exact aspect ratio
                        if (availW / availH > r) {
                            // Stage is wider than slide -> height constrained
                            baseH = availH;
                            baseW = baseH * r;
                        } else {
                            // Stage is taller than slide -> width constrained
                            baseW = availW;
                            baseH = baseW / r;
                        }

                        // Apply current zoom multiplier
                        const zoomMultiplier = currentZoom / 100;
                        const finalW = Math.round(baseW * zoomMultiplier);
                        const finalH = Math.round(baseH * zoomMultiplier);

                        slideCanvas.style.width = finalW + 'px';
                        slideCanvas.style.height = finalH + 'px';
                        slideCanvas.style.setProperty('--slide-w', finalW + 'px');
                        slideCanvas.style.setProperty('--slide-h', finalH + 'px');

                        // Manage overflow: keep hidden and centered unless zoomed beyond available stage
                        if (finalW > stage.clientWidth || finalH > stage.clientHeight) {
                            stage.style.overflow = 'auto';
                        } else {
                            stage.style.overflow = 'hidden';
                        }
                    };

                    // Render Slide
                    function renderSlide(idx) {
                        if (!slidesData || slidesData.length === 0) return;
                        currentSlide = idx;
                        const s = slidesData[idx];

                        // 1. Background layer
                        if (s.bgImage) {
                            slideBg.style.backgroundImage = `url('${s.bgImage}')`;
                            slideCanvas.style.background = '#000000';
                        } else {
                            slideBg.style.backgroundImage = 'none';
                            slideCanvas.style.background = '#ffffff';
                        }

                        // 2. Positioned Elements layer
                        slideLayer.innerHTML = '';
                        s.elements.forEach(el => {
                            const elemDiv = document.createElement('div');
                            elemDiv.className = 'pptx-shape-elem ' + (el.type === 'image' ? 'img-elem' : 'txt-elem');
                            elemDiv.style.left = el.left + '%';
                            elemDiv.style.top = el.top + '%';
                            elemDiv.style.width = el.width + '%';
                            elemDiv.style.height = el.height + '%';

                            if (el.type === 'image') {
                                elemDiv.innerHTML = `<img src="${el.src}" alt="Graphic">`;
                            } else if (el.type === 'text') {
                                let html = '';
                                el.paragraphs.forEach(p => {
                                    let pContent = '';
                                    p.runs.forEach(r => {
                                        // Proportional and flexible font sizing with Container Queries and CSS variable fallback
                                        const ptSize = Math.max(9, Math.round(r.sz / 100));
                                        const cqwSize = (ptSize / 9.6).toFixed(4);
                                        const scaleRatio = (ptSize / 960).toFixed(5);
                                        const minPx = Math.max(8, Math.round(ptSize * 0.45));
                                        const fontSize = `clamp(${minPx}px, ${cqwSize}cqw, calc(var(--slide-w, 960px) * ${scaleRatio}))`;
                                        const weight = r.bold ? '700' : '400';
                                        const style = r.italic ? 'italic' : 'normal';
                                        const color = r.color || (s.bgImage ? '#ffffff' : '#0f172a');
                                        const textShadow = s.bgImage ? '0 1px 3px rgba(0,0,0,0.85), 0 0 2px rgba(0,0,0,0.9)' : 'none';

                                        pContent += `<span style="font-size:${fontSize};font-weight:${weight};font-style:${style};color:${color};text-shadow:${textShadow};">${escapeHtml(r.text)}</span>`;
                                    });
                                    html += `<p class="pptx-p" style="text-align:${p.align};margin-bottom:4px;">${pContent}</p>`;
                                });
                                elemDiv.innerHTML = html;
                            }
                            slideLayer.appendChild(elemDiv);
                        });

                        // 3. Outline view update
                        outlineTitle.innerText = `Slide ${s.num}: ${s.title}`;
                        if (s.outlineTexts && s.outlineTexts.length > 0) {
                            outlineBody.innerHTML = s.outlineTexts.map(t => `<li>${escapeHtml(t)}</li>`).join('');
                        } else {
                            outlineBody.innerHTML = '<li style="color:#94a3b8;font-style:italic;">No textual content extracted for this slide.</li>';
                        }

                        if (s.outlineImages && s.outlineImages.length > 0) {
                            outlineImgs.innerHTML = s.outlineImages.map(src => `<img src="${src}" alt="Slide Diagram">`).join('');
                            outlineImgs.style.display = 'grid';
                        } else {
                            outlineImgs.innerHTML = '';
                            outlineImgs.style.display = 'none';
                        }

                        // 4. UI Counters & Nav update
                        stageCounter.innerText = `Slide ${s.num} of ${slidesData.length}`;
                        floatCounter.innerText = `${s.num} / ${slidesData.length}`;
                        slideSelect.value = idx;
                        progressFill.style.width = (((idx + 1) / slidesData.length) * 100) + '%';

                        document.getElementById('pptx-prev-btn').disabled = (currentSlide === 0);
                        document.getElementById('pptx-next-btn').disabled = (currentSlide === slidesData.length - 1);

                        // 5. Active thumbnail highlight & scroll
                        document.querySelectorAll('.pptx-thumb-item').forEach((item, i) => {
                            if (i === idx) {
                                item.classList.add('active');
                                item.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                            } else {
                                item.classList.remove('active');
                            }
                        });

                        // 6. Ensure auto-fit is updated for current slide
                        scheduleAutoFit();
                    }

                    // Navigation Functions
                    window.goToSlide = function(idx) {
                        if (idx >= 0 && idx < slidesData.length) {
                            renderSlide(idx);
                            // On mobile, auto-close sidebar drawer after selecting
                            if (window.innerWidth <= 768) {
                                const sb = document.getElementById('pptx-sidebar');
                                const backdrop = document.getElementById('pptx-backdrop');
                                if (sb) sb.classList.remove('open-mobile');
                                if (backdrop) backdrop.classList.remove('open');
                            }
                        }
                    };

                    window.prevSlide = function() {
                        if (currentSlide > 0) renderSlide(currentSlide - 1);
                    };

                    window.nextSlide = function() {
                        if (currentSlide < slidesData.length - 1) renderSlide(currentSlide + 1);
                    };

                    // Zoom Functions
                    window.zoomSlide = function(delta) {
                        currentZoom = Math.max(60, Math.min(220, currentZoom + delta));
                        scheduleAutoFit();
                        const zv = document.getElementById('pptx-zoom-val');
                        if (zv) zv.innerText = currentZoom + '%';
                    };

                    window.resetSlideZoom = function() {
                        currentZoom = 100;
                        scheduleAutoFit();
                        const zv = document.getElementById('pptx-zoom-val');
                        if (zv) zv.innerText = 'Fit';
                    };

                    // Sidebar Toggle with Responsive Mobile Drawer support
                    window.toggleSidebar = function() {
                        const sb = document.getElementById('pptx-sidebar');
                        const backdrop = document.getElementById('pptx-backdrop');
                        const openBtn = document.getElementById('pptx-sidebar-open-btn');
                        const isMobile = window.innerWidth <= 768;

                        if (sb) {
                            if (isMobile) {
                                sb.classList.toggle('open-mobile');
                                if (backdrop) backdrop.classList.toggle('open', sb.classList.contains('open-mobile'));
                            } else {
                                sb.classList.toggle('collapsed');
                                if (openBtn) {
                                    openBtn.style.display = sb.classList.contains('collapsed') ? 'inline-flex' : 'none';
                                }
                            }
                            scheduleAutoFit();
                            const startTime = Date.now();
                            const animInterval = setInterval(() => {
                                scheduleAutoFit();
                                if (Date.now() - startTime > 260) clearInterval(animInterval);
                            }, 30);
                        }
                    };

                    // View Mode Toggle (Slide Deck vs Outline Notes)
                    window.toggleViewMode = function() {
                        isOutlineMode = !isOutlineMode;
                        const topModeBtn = document.getElementById('pptx-mode-btn');
                        const subbarModeBtn = document.getElementById('pptx-subbar-mode-btn');
                        
                        if (isOutlineMode) {
                            canvasWrap.style.display = 'none';
                            outlineView.style.display = 'block';
                            if (topModeBtn) topModeBtn.innerHTML = '<i class="fa fa-television"></i> <span class="hide-mobile">Slide View</span>';
                            if (subbarModeBtn) subbarModeBtn.innerHTML = '<i class="fa fa-television"></i> <span class="hide-mobile">Slide View</span>';
                        } else {
                            outlineView.style.display = 'none';
                            canvasWrap.style.display = 'flex';
                            if (topModeBtn) topModeBtn.innerHTML = '<i class="fa fa-align-left"></i> <span class="hide-mobile">Notes View</span>';
                            if (subbarModeBtn) subbarModeBtn.innerHTML = '<i class="fa fa-align-left"></i> <span class="hide-mobile">Notes View</span>';
                            setTimeout(scheduleAutoFit, 50);
                        }
                    };

                    // Slideshow Mode
                    window.startSlideshow = function() {
                        // Ensure slide canvas is visible
                        if (isOutlineMode) toggleViewMode();
                        resetSlideZoom();
                        document.body.classList.add('slideshow-active');
                        if (document.documentElement.requestFullscreen) {
                            document.documentElement.requestFullscreen().catch(err => console.log(err));
                        }
                        scheduleAutoFit();
                        setTimeout(scheduleAutoFit, 100);
                    };

                    window.exitSlideshow = function() {
                        document.body.classList.remove('slideshow-active');
                        if (document.fullscreenElement && document.exitFullscreen) {
                            document.exitFullscreen().catch(err => console.log(err));
                        }
                        scheduleAutoFit();
                        setTimeout(scheduleAutoFit, 100);
                    };

                    // Listen for ESC or fullscreen exit
                    document.addEventListener('fullscreenchange', () => {
                        if (!document.fullscreenElement) {
                            document.body.classList.remove('slideshow-active');
                        }
                        scheduleAutoFit();
                        setTimeout(scheduleAutoFit, 100);
                    });

                    // Window resize listener
                    window.addEventListener('resize', () => {
                        scheduleAutoFit();
                    });
                    window.addEventListener('orientationchange', () => {
                        setTimeout(scheduleAutoFit, 100);
                        setTimeout(scheduleAutoFit, 300);
                    });

                    // Online Iframe fallback
                    window.toggleIframeFallback = function() {
                        const stage = document.getElementById('pptx-stage');
                        const officeUrl = `https://view.officeapps.live.com/op/embed.aspx?src=${encodeURIComponent(window.location.origin + '/' + rawUrl)}`;
                        stage.innerHTML = `<iframe src="${officeUrl}" style="width:100%;height:100%;border:none;"></iframe>`;
                    };

                    function escapeHtml(str) {
                        return (str || '').replace(/[&<>"']/g, m => ({ '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;' })[m]);
                    }

                    // Keyboard Navigation
                    window.addEventListener('keydown', e => {
                        if (e.target.tagName === 'INPUT' || e.target.tagName === 'SELECT') return;
                        if (e.key === 'ArrowRight' || e.key === 'PageDown' || e.key === ' ') {
                            e.preventDefault();
                            nextSlide();
                        } else if (e.key === 'ArrowLeft' || e.key === 'PageUp' || e.key === 'Backspace') {
                            e.preventDefault();
                            prevSlide();
                        } else if (e.key === 'Home') {
                            e.preventDefault();
                            goToSlide(0);
                        } else if (e.key === 'End') {
                            e.preventDefault();
                            if (slidesData.length > 0) goToSlide(slidesData.length - 1);
                        } else if (e.key === 'Escape') {
                            if (document.body.classList.contains('slideshow-active')) {
                                exitSlideshow();
                            }
                        } else if (e.key.toLowerCase() === 'f') {
                            if (!document.body.classList.contains('slideshow-active')) {
                                startSlideshow();
                            } else {
                                exitSlideshow();
                            }
                        }
                    });
                })();
            </script>

        <!-- 4. PDF DOCUMENT (.pdf) -->
        <?php elseif ($ext === 'pdf'): ?>
            <iframe src="<?php echo $rawUrl; ?>" class="full-frame" type="application/pdf"></iframe>

        <!-- 5. MARKDOWN DOCUMENT (.md) -->
        <?php elseif ($ext === 'md'): ?>
            <div class="doc-scroll-area custom-scroll">
                <div id="viewer-loading" class="viewer-loading">
                    <div class="spinner"></div>
                    <div class="loading-text">Rendering Markdown...</div>
                </div>
                <div class="md-doc-card" id="md-content" style="display:none;"></div>
            </div>

            <script>
                fetch(<?php echo json_encode($rawUrl); ?>)
                    .then(r => r.text())
                    .then(txt => {
                        document.getElementById('viewer-loading').style.display = 'none';
                        const mdCard = document.getElementById('md-content');
                        mdCard.innerHTML = (typeof marked !== 'undefined') ? marked.parse(txt) : txt;
                        mdCard.style.display = 'block';
                    });
            </script>

        <!-- 6. CODE & TEXT DOCUMENTS (.txt, .json, .sql, .html, .css, .js, .py, .php, etc.) -->
        <?php elseif (in_array($ext, ['txt', 'json', 'sql', 'html', 'htm', 'css', 'js', 'py', 'php', 'java', 'c', 'cpp', 'xml'])): ?>
            <div class="doc-scroll-area custom-scroll">
                <div id="viewer-loading" class="viewer-loading">
                    <div class="spinner"></div>
                    <div class="loading-text">Loading file contents...</div>
                </div>
                <div class="text-doc-card" id="text-card" style="display:none;">
                    <div class="text-doc-header">
                        <span><i class="fa fa-code"></i> Source Code / Text View</span>
                        <button class="tool-btn" onclick="copyTextContent()"><i class="fa fa-copy"></i> Copy</button>
                    </div>
                    <pre class="text-doc-content" id="text-content"></pre>
                </div>
            </div>

            <script>
                fetch(<?php echo json_encode($rawUrl); ?>)
                    .then(r => r.text())
                    .then(txt => {
                        document.getElementById('viewer-loading').style.display = 'none';
                        const textCard = document.getElementById('text-card');
                        document.getElementById('text-content').innerText = txt;
                        textCard.style.display = 'block';
                    });

                window.copyTextContent = function() {
                    const text = document.getElementById('text-content').innerText;
                    navigator.clipboard.writeText(text).then(() => {
                        alert('Copied to clipboard!');
                    });
                };
            </script>

        <!-- 7. IMAGES (.png, .jpg, .jpeg, .gif, .webp, .svg, .bmp) -->
        <?php elseif (in_array($ext, ['png', 'jpg', 'jpeg', 'gif', 'webp', 'svg', 'bmp', 'ico'])): ?>
            <div class="media-viewer-wrap custom-scroll">
                <img src="<?php echo $rawUrl; ?>" alt="Module Preview" class="media-img" id="media-img">
            </div>

            <script>
                let imgZoom = 100;
                const img = document.getElementById('media-img');
                window.zoomIn = function() {
                    if (imgZoom < 250) {
                        imgZoom += 15;
                        img.style.transform = `scale(${imgZoom / 100})`;
                        document.getElementById('zoom-val').innerText = imgZoom + '%';
                    }
                };
                window.zoomOut = function() {
                    if (imgZoom > 40) {
                        imgZoom -= 15;
                        img.style.transform = `scale(${imgZoom / 100})`;
                        document.getElementById('zoom-val').innerText = imgZoom + '%';
                    }
                };
                window.zoomReset = function() {
                    imgZoom = 100;
                    img.style.transform = 'scale(1)';
                    document.getElementById('zoom-val').innerText = '100%';
                };
            </script>

        <!-- 8. VIDEO (.mp4, .webm, .ogv) -->
        <?php elseif (in_array($ext, ['mp4', 'webm', 'ogv'])): ?>
            <div class="media-viewer-wrap">
                <video controls autoplay src="<?php echo $rawUrl; ?>" class="media-video"></video>
            </div>

        <!-- 9. AUDIO (.mp3, .wav, .ogg, .m4a, .aac) -->
        <?php elseif (in_array($ext, ['mp3', 'wav', 'ogg', 'm4a', 'aac'])): ?>
            <div class="media-viewer-wrap">
                <div class="media-audio-card">
                    <i class="fa fa-music" style="font-size:48px;color:#f59e0b;margin-bottom:12px;display:block;"></i>
                    <h3 style="margin:0 0 6px;color:#fff;font-size:18px;"><?php echo htmlspecialchars($filename); ?></h3>
                    <p style="color:#94a3b8;font-size:13px;margin:0;"><?php echo $fileSizeFormatted; ?> &bull; Audio Track</p>
                    <audio controls autoplay src="<?php echo $rawUrl; ?>"></audio>
                </div>
            </div>

        <!-- 10. ZIP ARCHIVE (.zip) -->
        <?php elseif ($ext === 'zip'): ?>
            <div class="doc-scroll-area custom-scroll">
                <div id="viewer-loading" class="viewer-loading">
                    <div class="spinner"></div>
                    <div class="loading-text">Reading archive structure...</div>
                </div>
                <div class="zip-card" id="zip-card" style="display:none;">
                    <div class="text-doc-header">
                        <span><i class="fa fa-archive"></i> Archive File Contents</span>
                        <a href="<?php echo $dlUrl; ?>" class="btn btn-accent" download><i class="fa fa-download"></i> Download All</a>
                    </div>
                    <div id="zip-list"></div>
                </div>
            </div>

            <script>
                fetch(<?php echo json_encode($rawUrl); ?>)
                    .then(r => r.arrayBuffer())
                    .then(ab => JSZip.loadAsync(ab))
                    .then(zip => {
                        document.getElementById('viewer-loading').style.display = 'none';
                        const zipList = document.getElementById('zip-list');
                        const entries = [];
                        zip.forEach((relativePath, zipEntry) => {
                            entries.push(zipEntry);
                        });
                        
                        zipList.innerHTML = entries.map(entry => `
                            <div class="zip-item">
                                <div style="display:flex;align-items:center;gap:10px;">
                                    <i class="fa ${entry.dir ? 'fa-folder-o' : 'fa-file-o'}" style="color:${entry.dir ? '#eab308' : '#94a3b8'}"></i>
                                    <span>${escapeHtml(entry.name)}</span>
                                </div>
                                <span style="font-size:11px;color:#64748b;">${entry.dir ? 'Folder' : (entry._data ? formatBytes(entry._data.uncompressedSize || 0) : 'File')}</span>
                            </div>
                        `).join('');
                        
                        document.getElementById('zip-card').style.display = 'block';
                    })
                    .catch(err => {
                        console.error('ZIP error:', err);
                    });

                function formatBytes(bytes) {
                    if (!bytes) return '0 B';
                    const k = 1024;
                    const sizes = ['B', 'KB', 'MB', 'GB'];
                    const i = Math.floor(Math.log(bytes) / Math.log(k));
                    return parseFloat((bytes / Math.pow(k, i)).toFixed(1)) + ' ' + sizes[i];
                }
                function escapeHtml(str) {
                    return (str || '').replace(/[&<>"']/g, m => ({ '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;' })[m]);
                }
            </script>

        <!-- 11. ANY OTHER EXTENSION FALLBACK (DIRECT EMBED / DOWNLOAD) -->
        <?php else: ?>
            <iframe src="<?php echo $rawUrl; ?>" class="full-frame"></iframe>
        <?php endif; ?>

    </div>

    <!-- Fullscreen script -->
    <script>
        function toggleFullScreen() {
            if (!document.fullscreenElement) {
                document.documentElement.requestFullscreen().then(() => {
                    const fsBtn = document.getElementById('fs-btn');
                    if (fsBtn) fsBtn.innerHTML = '<i class="fa fa-compress"></i> Exit';
                }).catch(err => console.log(err));
            } else {
                if (document.exitFullscreen) {
                    document.exitFullscreen().then(() => {
                        const fsBtn = document.getElementById('fs-btn');
                        if (fsBtn) fsBtn.innerHTML = '<i class="fa fa-expand"></i> Fullscreen';
                    });
                }
            }
        }
    </script>
</body>
</html>
