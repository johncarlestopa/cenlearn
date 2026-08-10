<?php
// Set system timezone to ensure strict date & time synchronization across servers
date_default_timezone_set('Asia/Manila');

// Ensure upload directories exist with writable permissions
$baseUploadDir = dirname(__DIR__) . '/uploads';
foreach (['modules', 'submissions'] as $subDir) {
    $targetDir = $baseUploadDir . '/' . $subDir;
    if (!is_dir($targetDir)) {
        @mkdir($targetDir, 0755, true);
    }
}

if(!defined('DB_HOST')){
    if(file_exists(__DIR__ . '/db_config.php')){
        include_once __DIR__ . '/db_config.php';
    }
}

if(!defined('DB_HOST')){
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $isLocal = strpos($host,'localhost')!==false || strpos($host,'127.0.0.1')!==false;

    if($isLocal){
        // ── LOCAL (XAMPP) ─────────────────────────────────────────────────
        define('DB_HOST', 'localhost');
        define('DB_USER', 'root');
        define('DB_PASS', '');
        define('DB_NAME', 'cenlearn_db');
    } else {
        // ── LIVE SERVER — load from .env file outside webroot ─────────────
        // Try both 3 levels and 2 levels above /system
        $envFile = dirname(__DIR__, 3) . '/.cenlearn.env';
        if(!file_exists($envFile)) {
            $envFile = dirname(__DIR__, 2) . '/.cenlearn.env';
        }
        if(file_exists($envFile)){
            foreach(file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line){
                if(strpos(trim($line),'#') === 0) continue; // skip comments
                [$k,$v] = explode('=', $line, 2) + ['',''];
                putenv(trim($k).'='.trim($v));
            }
        }
        define('DB_HOST', getenv('DB_HOST') ?: 'localhost');
        define('DB_USER', getenv('DB_USER') ?: 'u520834156_usrCenLrn');
        define('DB_PASS', getenv('DB_PASS') ?: 'h+JWyp9X9D1');
        define('DB_NAME', getenv('DB_NAME') ?: 'u520834156_dbCenLearn26');
    }
}

if(!isset($conn)){
    mysqli_report(MYSQLI_REPORT_OFF);
    $errMsg = null;
    try {
        $conn = @new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
    } catch (\Throwable $e) {
        $conn = null;
        $errMsg = $e->getMessage();
    }

    if(!$conn || $conn->connect_error){
        $isLocal = strpos(($_SERVER['HTTP_HOST']??''),'localhost')!==false
                || strpos(($_SERVER['HTTP_HOST']??''),'127.0.0.1')!==false;
        $errDetail = ($conn && $conn->connect_error) ? $conn->connect_error : ($errMsg ?? 'Connection refused');

        $isJson = (isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false)
               || (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest');

        if($isJson){
            header('Content-Type: application/json');
            http_response_code(503);
            die(json_encode(['is_valid'=>false,'err_msg'=>'DB_CONNECTION_ERROR: '.$errDetail]));
        } else {
            http_response_code(503);
            die('
            <!DOCTYPE html>
            <html>
            <head><title>Database Connection Error — CenLearn</title>
            <style>body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;background:#0f172a;color:#f8fafc;display:flex;align-items:center;justify-content:center;height:100vh;margin:0;}
            .card{background:#1e293b;border:1px solid #334155;border-radius:16px;padding:32px;max-width:500px;text-align:center;box-shadow:0 20px 40px rgba(0,0,0,0.4);}
            h2{color:#ef4444;margin-top:0;}p{color:#94a3b8;font-size:14px;line-height:1.6;}
            .code{background:#090d16;color:#38bdf8;padding:12px;border-radius:8px;font-family:monospace;font-size:12px;margin:16px 0;word-break:break-all;text-align:left;}
            .btn{display:inline-block;padding:10px 20px;background:#10b981;color:#fff;border-radius:8px;text-decoration:none;font-weight:600;margin-top:10px;cursor:pointer;}
            </style></head>
            <body>
            <div class="card">
                <h2>⚠️ MySQL Database Offline</h2>
                <p>Could not connect to MySQL database <strong>'.DB_NAME.'</strong>.</p>
                <p>If you are running locally, please open <strong>XAMPP Control Panel</strong> and click <strong>Start</strong> next to <strong>MySQL</strong>.</p>
                <div class="code">Error: '.htmlspecialchars($errDetail).'</div>
                <a href="javascript:location.reload()" class="btn">🔄 Retry Connection</a>
            </div>
            </body>
            </html>
            ');
        }
    }
    $conn->set_charset('utf8mb4');
}

// ── Global Helper for safe dynamic column addition ────────────────────────
if (!function_exists('safeAddColumns')) {
    function safeAddColumns($conn, $table, $columns) {
        try {
            $tblCheck = $conn->query("SHOW TABLES LIKE '$table'");
            if (!$tblCheck || $tblCheck->num_rows === 0) {
                return;
            }
            foreach ($columns as $column => $definition) {
                $check = $conn->query("SHOW COLUMNS FROM `$table` LIKE '$column'");
                if ($check && $check->num_rows === 0) {
                    $conn->query("ALTER TABLE `$table` ADD COLUMN `$column` $definition");
                }
            }
        } catch (\Throwable $e) {
            error_log("safeAddColumns error on table $table: " . $e->getMessage());
        }
    }
}

// ── Ensure Core Tables for Dashboard existence ─────────────────────────────
if (isset($conn)) {
    $conn->query("CREATE TABLE IF NOT EXISTS `assignments` (
      `id` int(11) NOT NULL AUTO_INCREMENT,
      `class_id` int(11) NOT NULL,
      `teacher_code` varchar(50) NOT NULL,
      `title` varchar(200) NOT NULL,
      `instructions` text DEFAULT NULL,
      `points` int(11) DEFAULT 100,
      `due_date` datetime DEFAULT NULL,
      `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
      `term` varchar(20) NOT NULL DEFAULT 'midterm',
      PRIMARY KEY (`id`),
      KEY `class_id` (`class_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $conn->query("CREATE TABLE IF NOT EXISTS `assignment_submissions` (
      `id` int(11) NOT NULL AUTO_INCREMENT,
      `assignment_id` int(11) NOT NULL,
      `student_code` varchar(50) NOT NULL,
      `file_name` varchar(255) DEFAULT NULL,
      `original_name` varchar(255) DEFAULT NULL,
      `file_size` int(11) DEFAULT NULL,
      `remarks` text DEFAULT NULL,
      `grade` decimal(5,2) DEFAULT NULL,
      `submitted_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (`id`),
      UNIQUE KEY `assign_student` (`assignment_id`,`student_code`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $conn->query("CREATE TABLE IF NOT EXISTS `quizzes` (
      `id` int(11) NOT NULL AUTO_INCREMENT,
      `class_id` int(11) NOT NULL,
      `teacher_code` varchar(50) NOT NULL,
      `title` varchar(200) NOT NULL,
      `instructions` text DEFAULT NULL,
      `time_limit` int(11) DEFAULT NULL,
      `due_date` datetime DEFAULT NULL,
      `is_active` tinyint(1) DEFAULT 1,
      `shuffle_questions` tinyint(1) DEFAULT 0,
      `shuffle_answers` tinyint(1) DEFAULT 0,
      `term` varchar(20) NOT NULL DEFAULT 'midterm',
      `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $conn->query("CREATE TABLE IF NOT EXISTS `quiz_submissions` (
      `id` int(11) NOT NULL AUTO_INCREMENT,
      `quiz_id` int(11) NOT NULL,
      `student_code` varchar(50) NOT NULL,
      `answers` text DEFAULT NULL,
      `score` decimal(5,2) DEFAULT NULL,
      `total_points` int(11) DEFAULT NULL,
      `tab_switches` int(11) DEFAULT 0,
      `fullscreen_exits` int(11) DEFAULT 0,
      `submitted_at` datetime DEFAULT NULL,
      PRIMARY KEY (`id`),
      UNIQUE KEY `quiz_student` (`quiz_id`,`student_code`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $conn->query("CREATE TABLE IF NOT EXISTS `live_sessions` (
      `id` int(11) NOT NULL AUTO_INCREMENT,
      `class_id` int(11) NOT NULL,
      `teacher_code` varchar(50) NOT NULL,
      `room_id` varchar(100) NOT NULL,
      `title` varchar(200) DEFAULT NULL,
      `scheduled_at` datetime DEFAULT NULL,
      `started_at` datetime DEFAULT NULL,
      `ended_at` datetime DEFAULT NULL,
      `status` enum('scheduled','live','ended') NOT NULL DEFAULT 'scheduled',
      `term` varchar(20) NOT NULL DEFAULT 'midterm',
      `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (`id`),
      KEY `class_id` (`class_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $conn->query("CREATE TABLE IF NOT EXISTS `class_confirmations` (
      `id` int(11) NOT NULL AUTO_INCREMENT,
      `class_id` int(11) NOT NULL,
      `student_code` varchar(50) NOT NULL,
      `status` enum('pending','accepted','declined') NOT NULL DEFAULT 'pending',
      `responded_at` datetime DEFAULT NULL,
      `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (`id`),
      UNIQUE KEY `class_student` (`class_id`,`student_code`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    safeAddColumns($conn, 'classes', [
        'schedule_json' => 'text DEFAULT NULL',
        'schedule_room' => 'varchar(50) DEFAULT NULL',
        'school_year'   => 'varchar(20) DEFAULT NULL',
        'is_archived'   => 'tinyint(1) NOT NULL DEFAULT 0',
        'archived_at'   => 'datetime DEFAULT NULL',
        'is_subject_only' => 'tinyint(1) NOT NULL DEFAULT 0'
    ]);

    safeAddColumns($conn, 'users', [
        'graduated_at'   => 'datetime DEFAULT NULL',
        'user_status'    => 'varchar(20) DEFAULT NULL',
        'session_token'  => 'varchar(64) DEFAULT NULL',
        'api_cached_at'  => 'datetime DEFAULT NULL',
        'admin_override' => 'tinyint(1) DEFAULT 0',
        'department'     => 'varchar(20) DEFAULT NULL'
    ]);
}

