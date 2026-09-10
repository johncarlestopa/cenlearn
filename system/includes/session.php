<?php
if(session_status() === PHP_SESSION_NONE) session_start();
if (!headers_sent()) {
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Cache-Control: post-check=0, pre-check=0', false);
    header('Pragma: no-cache');
    header('Expires: Sat, 01 Jan 2000 00:00:00 GMT');
}

// Helper: redirect to login at the correct depth
if (!function_exists('redirectToLogin')) {
    function redirectToLogin(){
        $callerDir = str_replace('\\', '/', realpath(dirname($_SERVER['SCRIPT_FILENAME'])));
        $systemDir = str_replace('\\', '/', realpath(__DIR__ . '/..'));
        $rel       = ltrim(str_replace($systemDir, '', $callerDir), '/');
        $depth     = ($rel === '') ? 0 : (substr_count($rel, '/') + 1);
        $prefix    = str_repeat('../', $depth);
        $query     = (strpos($callerDir, '/admin') !== false) ? '?from=admin' : '';
        if (!headers_sent()) {
            header('location: ' . $prefix . 'index.php' . $query);
        } else {
            echo "<script>window.location.href='" . $prefix . "index.php" . $query . "';</script>";
        }
        exit;
    }
}

// ── 1. Basic session check ────────────────────────────────────────────────
if(empty($_SESSION['user']) || !$_SESSION['user']['is_valid']){
    redirectToLogin();
}

// ── 2. Single-device enforcement — validate session token against DB ──────
include_once __DIR__ . '/conn.php';

$uc    = $conn->real_escape_string($_SESSION['user']['user_code'] ?? '');
$token = $_SESSION['user']['session_token'] ?? '';

if($uc && $token){
    $tq = $conn->query("SELECT session_token FROM users WHERE user_code='$uc' LIMIT 1");
    if($tq && $tq->num_rows > 0){
        $dbToken = $tq->fetch_assoc()['session_token'];
        if($dbToken !== $token){
            // Token mismatch — another device logged in, kill this session
            $_SESSION = [];
            if(ini_get('session.use_cookies')){
                $p = session_get_cookie_params();
                setcookie(session_name(), '', time()-42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
            }
            session_destroy();
            // Redirect with a message flag
            $callerDir = str_replace('\\', '/', realpath(dirname($_SERVER['SCRIPT_FILENAME'])));
            $systemDir = str_replace('\\', '/', realpath(__DIR__ . '/..'));
            $rel       = ltrim(str_replace($systemDir, '', $callerDir), '/');
            $depth     = ($rel === '') ? 0 : (substr_count($rel, '/') + 1);
            $prefix    = str_repeat('../', $depth);
            header('location: ' . $prefix . 'index.php?kicked=1');
            exit;
        }
    }
}

$user = $_SESSION['user'];

$fn = trim($user['first_name'] ?? '');
$ln = trim($user['last_name'] ?? '');
$uc = trim($user['user_code'] ?? '');
$fullName = trim("$fn $ln");

if (empty($user['display_name']) || $user['display_name'] === 'Teacher' || $user['display_name'] === 'Student') {
    $user['display_name'] = $fullName ?: ($uc ?: 'User');
}
if (empty($user['initials']) || $user['initials'] === 'TC') {
    $init1 = $fn !== '' ? substr($fn, 0, 1) : substr($uc, 0, 1);
    $init2 = $ln !== '' ? substr($ln, 0, 1) : (strlen($uc) > 1 ? substr($uc, 1, 1) : '');
    $calcInit = strtoupper($init1 . $init2);
    $user['initials'] = $calcInit ?: 'TC';
}

$_SESSION['user'] = $user;
$displayName = $user['display_name'];
$initials    = $user['initials'];
?>
