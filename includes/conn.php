<?php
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
        // Create /home/<user>/.cenlearn.env with key=value pairs.
        // Fallback to environment variables (set in Hostinger's PHP config).
        $envFile = dirname(__DIR__, 3) . '/.cenlearn.env'; // 3 levels above /system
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
    $conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
    if($conn->connect_error){
        // Never expose the raw error in production
        $isLocal = strpos(($_SERVER['HTTP_HOST']??''),'localhost')!==false
                || strpos(($_SERVER['HTTP_HOST']??''),'127.0.0.1')!==false;
        $errDetail = $isLocal ? ': '.$conn->connect_error : '';
        header('Content-Type: application/json');
        http_response_code(503);
        die(json_encode(['is_valid'=>false,'err_msg'=>'DB_CONNECTION_ERROR'.$errDetail]));
    }
    $conn->set_charset('utf8mb4');
}
