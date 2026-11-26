<?php
/**
 * CenLearn Unified Clean URL Router & Dispatcher
 * =========================================================
 * Maps clean URLs (e.g. /cenlearn/dashboard, /cenlearn/classes)
 * to their respective system portal scripts without exposing
 * /system/, /teacher/, /student/, or .php extensions in the URL bar.
 */

// Disable PCRE JIT to prevent Windows security restriction warnings
ini_set('pcre.jit', '0');

// Enable transparent gzip/deflate output compression for fast transmission over mobile and slow connections
if (php_sapi_name() !== 'cli' && !headers_sent() && extension_loaded('zlib')) {
    if (!ini_get('zlib.output_compression')) {
        @ini_set('zlib.output_compression', '1');
        @ini_set('zlib.output_compression_level', '5');
    }
}

require_once __DIR__ . '/system/includes/security.php';
cenlearn_start_session();

// Restore persistent device session if cookie exists
if (empty($_SESSION['user']) || empty($_SESSION['user']['is_valid'])) {
    require_once __DIR__ . '/system/includes/conn.php';
    if (function_exists('cenlearn_try_device_autologin')) {
        cenlearn_try_device_autologin($conn);
    }
}

$requestUri = $_SERVER['REQUEST_URI'] ?? '/';
$scriptName = $_SERVER['SCRIPT_NAME'] ?? '/index.php';
$baseFolder = rtrim(str_replace('\\', '/', dirname($scriptName)), '/');

// Extract URL path without base folder and query string
$parsedPath = parse_url($requestUri, PHP_URL_PATH);
if ($baseFolder !== '' && strpos($parsedPath, $baseFolder) === 0) {
    $cleanPath = substr($parsedPath, strlen($baseFolder));
} else {
    $cleanPath = $parsedPath;
}

$cleanPath = trim($cleanPath, '/');

// ── Static Asset Passthrough (fallback if Apache delegates to router.php) ──
if (preg_match('/^(dist|bower_components|plugins|uploads|vendor)\/(.+)$/i', $cleanPath, $assetMatch)) {
    $staticFilePath = __DIR__ . '/system/' . $cleanPath;
    if (file_exists($staticFilePath) && is_file($staticFilePath)) {
        $ext = strtolower(pathinfo($staticFilePath, PATHINFO_EXTENSION));
        $mimeTypes = [
            'css'   => 'text/css',
            'js'    => 'application/javascript',
            'png'   => 'image/png',
            'jpg'   => 'image/jpeg',
            'jpeg'  => 'image/jpeg',
            'gif'   => 'image/gif',
            'svg'   => 'image/svg+xml',
            'woff'  => 'font/woff',
            'woff2' => 'font/woff2',
            'ttf'   => 'font/ttf',
            'eot'   => 'application/vnd.ms-fontobject',
            'otf'   => 'font/otf',
            'json'  => 'application/json',
            'pdf'   => 'application/pdf',
            'mp4'   => 'video/mp4',
            'webm'  => 'video/webm',
            'ico'   => 'image/x-icon',
            'webp'  => 'image/webp'
        ];
        $contentType = $mimeTypes[$ext] ?? 'application/octet-stream';
        $mtime = filemtime($staticFilePath);
        $size  = filesize($staticFilePath);
        $etag  = '"' . dechex($mtime) . '-' . dechex($size) . '"';

        header('Content-Type: ' . $contentType);
        header('Cache-Control: public, max-age=604800, stale-while-revalidate=86400');
        header('ETag: ' . $etag);
        header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');

        // Check 304 Not Modified to eliminate data transfer on slow/mobile connections
        $ifNoneMatch = $_SERVER['HTTP_IF_NONE_MATCH'] ?? '';
        $ifModifiedSince = $_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? '';
        if (($ifNoneMatch && trim($ifNoneMatch) === $etag) ||
            ($ifModifiedSince && strtotime($ifModifiedSince) >= $mtime)) {
            http_response_code(304);
            exit;
        }

        header('Content-Length: ' . $size);
        readfile($staticFilePath);
        exit;
    }
}

// Strip .php extension if requested explicitly
$cleanPath = preg_replace('/\.php$/i', '', $cleanPath);

// ── Root System Routes ──
$rootRoutes = [
    ''                 => 'system/index.php',
    'index'            => 'system/index.php',
    'login'            => 'system/index.php',
    'logout'           => 'system/logout.php',
    'proxy'            => 'system/proxy.php',
    'session_check'    => 'system/includes/session_check.php'
];

// If already logged in on this device, auto-redirect root/login visitors to dashboard
if (($cleanPath === '' || $cleanPath === 'index' || $cleanPath === 'login') && empty($_GET['kicked']) && empty($_GET['logout'])) {
    if (!empty($_SESSION['user']) && !empty($_SESSION['user']['is_valid'])) {
        require_once __DIR__ . '/system/includes/conn.php';
        $ucEsc = $conn->real_escape_string($_SESSION['user']['user_code'] ?? '');
        $token = $_SESSION['user']['session_token'] ?? '';
        $tq = $conn->query("SELECT session_token FROM users WHERE user_code='$ucEsc' LIMIT 1");
        if ($tq && $row = $tq->fetch_assoc()) {
            $dbToken = $row['session_token'] ?? '';
            if (!empty($token) && !empty($dbToken) && hash_equals($dbToken, $token)) {
                header('Location: ' . ($baseFolder ?: '') . '/dashboard');
                exit;
            }
        }
    }
}

if (isset($rootRoutes[$cleanPath])) {
    $targetFile = __DIR__ . '/' . $rootRoutes[$cleanPath];
    if (file_exists($targetFile)) {
        chdir(dirname($targetFile));
        require $targetFile;
        exit;
    }
}

// Current logged in user context
$user = $_SESSION['user'] ?? null;
$role = strtoupper($user['user_group'] ?? '');

// Enforce Super Admin feature maintenance toggles (Online Class, Quiz, Meeting Room)
if ($role !== '' && $role !== 'SUPERADMIN' && (
    in_array($cleanPath, ['live_class', 'live_handler', 'quizzes', 'quiz_creator', 'quiz_handler', 'meeting_room', 'teacher_meeting'], true)
    || ($cleanPath === 'class_view' && strtolower(trim((string)($_GET['tab'] ?? ''))) === 'online')
)) {
    require_once __DIR__ . '/system/includes/conn.php';
    require_once __DIR__ . '/system/includes/maintenance.php';
    cenlearn_enforce_route_maintenance($conn, $cleanPath, $role);
}

// ── Shared Portal Views & API Handlers ──
$sharedRoutes = [
    'class_view'              => 'system/shared/class_view.php',
    'live_class'              => 'system/shared/live_class.php',
    'class_record_detail'     => 'system/shared/class_record_detail.php',
    'class_record_handler'    => 'system/shared/class_record_handler.php',
    'classwork_data'          => 'system/shared/classwork_data.php',
    'live_handler'            => 'system/shared/live_handler.php',
    'live_attendance_bridge'  => 'system/shared/live_attendance_bridge.php',
    'grading_engine'          => 'system/shared/grading_engine.php',
    'module_view'             => 'system/shared/module_view.php',
    'module_download'         => 'system/shared/module_download.php',
    'module_upload'           => 'system/shared/module_upload.php',
    'module_delete'           => 'system/shared/module_delete.php',
    'submission_view'         => 'system/shared/submission_view.php',
    'submission_download'     => 'system/shared/submission_download.php',
    'class_students'          => 'system/shared/class_students.php',
    'class_save'              => 'system/shared/class_save.php',
    'class_archive'           => 'system/shared/class_archive.php',
    'class_delete'            => 'system/shared/class_delete.php',
    'assignment_handler'      => 'system/shared/assignment_handler.php',
    'quiz_handler'            => 'system/shared/quiz_handler.php',
    'quiz_relevance_engine'   => 'system/shared/quiz_relevance_engine.php',
    'folder_handler'          => 'system/shared/folder_handler.php',
    'material_analyzer'       => 'system/shared/material_analyzer.php',
    'repository_handler'      => 'system/shared/repository_handler.php',
    'student_record_data'     => 'system/shared/student_record_data.php',
    'topic_analytics_handler' => 'system/shared/topic_analytics_handler.php',
    'analytics_engine'        => 'system/shared/analytics_engine.php',
    'question_bank_handler'   => 'system/shared/question_bank_handler.php',
    'meeting_room'            => 'system/teacher/meeting_room.php',
    'teacher_meeting'         => 'system/teacher/meeting_room.php'
];

if (isset($sharedRoutes[$cleanPath])) {
    $targetFile = __DIR__ . '/' . $sharedRoutes[$cleanPath];
    if (file_exists($targetFile)) {
        chdir(dirname($targetFile));
        require $targetFile;
        exit;
    }
}

// ── Super Admin Exclusive Routes ──
$superadminRoutes = [
    'superadmin'                      => 'system/superadmin/dashboard.php',
    'superadmin/dashboard'            => 'system/superadmin/dashboard.php',
    'admin_dashboard'                 => 'system/superadmin/dashboard.php',
    'teachers'                        => 'system/superadmin/teachers.php',
    'superadmin/teachers'             => 'system/superadmin/teachers.php',
    'students'                        => 'system/superadmin/students.php',
    'superadmin/students'             => 'system/superadmin/students.php',
    'manage_user'                     => 'system/superadmin/manage_user.php',
    'superadmin/manage_user'          => 'system/superadmin/manage_user.php',
    'refresh_student'                 => 'system/superadmin/refresh_student.php',
    'superadmin/refresh_student'      => 'system/superadmin/refresh_student.php',
    'refresh_all_students'            => 'system/superadmin/refresh_all_students.php',
    'superadmin/refresh_all_students' => 'system/superadmin/refresh_all_students.php',
    'maintenance'                     => 'system/superadmin/maintenance.php',
    'superadmin/maintenance'          => 'system/superadmin/maintenance.php'
];

if (isset($superadminRoutes[$cleanPath])) {
    $targetFile = __DIR__ . '/' . $superadminRoutes[$cleanPath];
    if (file_exists($targetFile)) {
        chdir(dirname($targetFile));
        require $targetFile;
        exit;
    }
}

// ── Department Head Exclusive Routes ──
$deptHeadRoutes = [
    'dept_overview' => 'system/teacher/dept_overview.php',
    'dept_classes'  => 'system/teacher/dept_classes.php',
    'dept_teachers' => 'system/teacher/dept_teachers.php',
    'dept_students' => 'system/teacher/dept_students.php',
    'dept_reports'  => 'system/teacher/dept_reports.php'
];

if (isset($deptHeadRoutes[$cleanPath])) {
    $targetFile = __DIR__ . '/' . $deptHeadRoutes[$cleanPath];
    if (file_exists($targetFile)) {
        chdir(dirname($targetFile));
        require $targetFile;
        exit;
    }
}

// ── Teacher-Exclusive Routes ──
$teacherOnlyRoutes = [
    'assignments'        => 'system/teacher/assignments.php',
    'attendance'         => 'system/teacher/attendance.php',
    'attendance_handler' => 'system/teacher/attendance_handler.php',
    'analytics'          => 'system/teacher/analytics.php',
    'subject_repository' => 'system/teacher/subject_repository.php',
    'quiz_creator'       => 'system/teacher/quiz_creator.php',
    'question_bank'      => 'system/teacher/question_bank.php',
    'sync_subjects'      => 'system/teacher/sync_subjects.php',
    'technopal_refresh'  => 'system/teacher/technopal_refresh.php',
    'student_study_plan' => 'system/teacher/student_study_plan.php'
];

if (isset($teacherOnlyRoutes[$cleanPath])) {
    $targetFile = __DIR__ . '/' . $teacherOnlyRoutes[$cleanPath];
    if (file_exists($targetFile)) {
        chdir(dirname($targetFile));
        require $targetFile;
        exit;
    }
}

// ── Student-Exclusive Routes ──
$studentOnlyRoutes = [
    'grades'             => 'system/student/grades.php',
    'program'            => 'system/student/program.php',
    'study_plan_history' => 'system/student/study_plan_history.php',
    'graduated'          => 'system/student/graduated.php'
];

if (isset($studentOnlyRoutes[$cleanPath])) {
    $targetFile = __DIR__ . '/' . $studentOnlyRoutes[$cleanPath];
    if (file_exists($targetFile)) {
        chdir(dirname($targetFile));
        require $targetFile;
        exit;
    }
}

// ── Role-Aware Dynamic Routes (dashboard, classes, quizzes, class_record) ──
$roleAwareRoutes = ['dashboard', 'classes', 'quizzes', 'class_record'];
if (in_array($cleanPath, $roleAwareRoutes)) {
    if ($role === 'SUPERADMIN') {
        $targetFile = ($cleanPath === 'dashboard') 
            ? __DIR__ . '/system/superadmin/dashboard.php' 
            : __DIR__ . '/system/teacher/' . $cleanPath . '.php';
    } elseif ($role === 'STUDENT') {
        $targetFile = __DIR__ . '/system/student/' . $cleanPath . '.php';
    } else {
        // TEACHER or ADMIN (Dept Head) or unauthenticated fallback
        $targetFile = __DIR__ . '/system/teacher/' . $cleanPath . '.php';
    }

    if (file_exists($targetFile)) {
        chdir(dirname($targetFile));
        require $targetFile;
        exit;
    }
}

// ── Direct legacy / relative script fallback ──
$directCandidate = __DIR__ . '/' . $cleanPath . '.php';
if (file_exists($directCandidate)) {
    chdir(dirname($directCandidate));
    require $directCandidate;
    exit;
}
$systemCandidate = __DIR__ . '/system/' . $cleanPath . '.php';
if (file_exists($systemCandidate)) {
    chdir(dirname($systemCandidate));
    require $systemCandidate;
    exit;
}

// 404 Fallback -> redirect to clean dashboard entry point
header('Location: ' . ($baseFolder ?: '') . '/dashboard');
exit;

