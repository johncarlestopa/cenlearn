<?php
require_once __DIR__ . '/security.php';
cenlearn_start_session();
if (!headers_sent()) {
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Cache-Control: post-check=0, pre-check=0', false);
    header('Pragma: no-cache');
    header('Expires: Sat, 01 Jan 2000 00:00:00 GMT');
}

// Helper: dynamic base path resolver
if (!function_exists('cenlearn_base_url')) {
    function cenlearn_base_url() {
        $scriptDir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');
        $base = preg_replace('#/(?:system|student|teacher|superadmin|shared|admin).*$#i', '', $scriptDir);
        return $base ?: '';
    }
}

// Helper: redirect to login at the correct clean URL
if (!function_exists('redirectToLogin')) {
    function redirectToLogin(){
        $query = (isset($_GET['from']) && $_GET['from'] === 'admin') ? '?from=admin' : '';
        $target = cenlearn_base_url() . '/' . $query;
        if (!headers_sent()) {
            header('Location: ' . $target);
        } else {
            echo "<script>window.location.href='" . htmlspecialchars($target, ENT_QUOTES) . "';</script>";
        }
        exit;
    }
}

// ── 1. Basic session check ────────────────────────────────────────────────
if(empty($_SESSION['user']) || !$_SESSION['user']['is_valid']){
    include_once __DIR__ . '/conn.php';
    if(function_exists('cenlearn_try_device_autologin') && cenlearn_try_device_autologin($conn)){
        // Successfully restored persistent session from device cookie!
    } else {
        redirectToLogin();
    }
}

// ── 2. Single-device enforcement — validate session token against DB ──────
include_once __DIR__ . '/conn.php';

$uc    = $conn->real_escape_string($_SESSION['user']['user_code'] ?? '');
$token = $_SESSION['user']['session_token'] ?? '';

if($uc){
    $tq = $conn->query("SELECT session_token, user_group, department, program_description, first_name, last_name, email_address, cp_number FROM users WHERE user_code='$uc' LIMIT 1");
    if($tq && $tq->num_rows > 0){
        $dbUser = $tq->fetch_assoc();
        $dbToken = $dbUser['session_token'] ?? '';

        // If another device logged in and acquired a new token, kill this device's session immediately
        if(!empty($dbToken) && $dbToken !== $token){
            $_SESSION = [];
            if(ini_get('session.use_cookies')){
                $p = session_get_cookie_params();
                setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
            }
            if (function_exists('cenlearn_clear_device_auth_cookie')) {
                cenlearn_clear_device_auth_cookie();
            } else {
                setcookie('cenlearn_device_auth', '', time() - 42000, '/', '', false, true);
            }
            session_destroy();

            $isAjax = (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
                || (isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false);
            if ($isAjax) {
                if (!headers_sent()) {
                    header('Content-Type: application/json; charset=utf-8');
                    http_response_code(401);
                }
                echo json_encode([
                    'success'  => false,
                    'kicked'   => true,
                    'msg'      => 'Your account was signed in on another device. You have been logged out.',
                    'redirect' => cenlearn_base_url() . '/?kicked=1'
                ]);
                exit;
            }

            $redirectTarget = cenlearn_base_url() . '/?kicked=1';
            if (!headers_sent()) {
                header('Location: ' . $redirectTarget);
            } else {
                echo "<script>window.location.href='" . htmlspecialchars($redirectTarget, ENT_QUOTES) . "';</script>";
            }
            exit;
        }

        // Initialize session token if currently empty on this active device
        if(empty($token) && empty($dbToken)){
            $newToken = bin2hex(random_bytes(32));
            $conn->query("UPDATE users SET session_token='$newToken' WHERE user_code='$uc'");
            $_SESSION['user']['session_token'] = $newToken;
            $token = $newToken;
        }

        // Rolling cookie refresh on this device (30 days persistent)
        if (ini_get('session.use_cookies') && !headers_sent()) {
            $p = session_get_cookie_params();
            $lifetime = 2592000;
            setcookie(session_name(), session_id(), time() + $lifetime, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
            if (function_exists('cenlearn_set_device_auth_cookie') && !empty($token)) {
                cenlearn_set_device_auth_cookie($uc, $token);
            }
        }

        // Keep role, department, and metadata 100% in sync with database in real time
        $_SESSION['user']['user_group']          = $dbUser['user_group'];
        $_SESSION['user']['department']          = $dbUser['department'];
        $_SESSION['user']['program_description'] = $dbUser['program_description'];
        if(!empty($dbUser['first_name'])) $_SESSION['user']['first_name'] = $dbUser['first_name'];
        if(!empty($dbUser['last_name']))  $_SESSION['user']['last_name']  = $dbUser['last_name'];
        if(!empty($dbUser['email_address'])) $_SESSION['user']['email_address'] = $dbUser['email_address'];
        if(!empty($dbUser['cp_number']))     $_SESSION['user']['cp_number']     = $dbUser['cp_number'];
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

require_once __DIR__ . '/term_sync.php';

// ── 3. High-Concurrency Performance & Network Adaptation ────────────────────
// Release session lock for GET requests so concurrent requests & asset loads never serialize/block
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

// Automatic Adaptive Performance & Network Injection for all authenticated portal views
$maintBannerHtml = '';
if (php_sapi_name() !== 'cli' && !headers_sent() && isset($conn) && $conn && !empty($user['user_group'])) {
    require_once __DIR__ . '/maintenance.php';
    $maintBannerHtml = cenlearn_maintenance_banner_html($conn, (string)$user['user_group']);
}

if (php_sapi_name() !== 'cli' && !headers_sent()) {
    ob_start(function($buffer) use ($maintBannerHtml) {
        // Only inject into full HTML documents (avoid modifying JSON, XML, or file streams)
        if (stripos($buffer, '</head>') !== false && stripos($buffer, 'cenlearn-responsive.css') === false) {
            $cssHref = cenlearn_base_url() . '/dist/css/cenlearn-responsive.css?v=1.6';
            $buffer = preg_replace('~</head>~i', '<link rel="stylesheet" href="' . $cssHref . '">' . "\n</head>", $buffer, 1);
        }
        if (stripos($buffer, '</body>') !== false) {
            $extra = '';
            if ($maintBannerHtml !== '' && stripos($buffer, 'cl-maint-toast') === false) {
                $extra .= $maintBannerHtml;
            }
            if (stripos($buffer, 'cenlearn-network.js') === false) {
                $prefix = cenlearn_base_url() . '/';
                $extra .= "\n<!-- CenLearn Adaptive Connection & Network Optimizer -->\n" .
                    '<script src="' . $prefix . 'dist/js/cenlearn-network.js?v=3.6" defer></script>' . "\n";
            }
            if ($extra !== '') {
                return str_ireplace('</body>', $extra . '</body>', $buffer);
            }
        }
        return $buffer;
    });
}