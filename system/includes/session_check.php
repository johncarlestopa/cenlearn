<?php
/**
 * CenLearn Single-Device Session Validation Endpoint
 * ====================================================
 * Verifies if the active device session token still matches the database.
 * If another device has logged in, this device's session is killed immediately
 * and returns kicked: true so the client can redirect to the login screen.
 */

require_once __DIR__ . '/security.php';
cenlearn_start_session();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

if (empty($_SESSION['user']) || empty($_SESSION['user']['is_valid'])) {
    echo json_encode(['logged_in' => false, 'kicked' => false]);
    exit;
}

$user  = $_SESSION['user'];
$uc    = $user['user_code'] ?? '';
$token = $user['session_token'] ?? '';

if (!$uc) {
    echo json_encode(['logged_in' => false, 'kicked' => false]);
    exit;
}

require_once __DIR__ . '/conn.php';
$ucEsc = $conn->real_escape_string($uc);
$q = $conn->query("SELECT session_token FROM users WHERE user_code='$ucEsc' LIMIT 1");

if ($q && $row = $q->fetch_assoc()) {
    $dbToken = $row['session_token'] ?? '';
    // If database has a token that is different from this device's token, this device has been superseded
    if (!empty($dbToken) && $dbToken !== $token) {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
        }
        if (function_exists('cenlearn_clear_device_auth_cookie')) {
            cenlearn_clear_device_auth_cookie();
        } else {
            setcookie('cenlearn_device_auth', '', time() - 42000, '/', '', false, true);
        }
        session_destroy();

        echo json_encode([
            'logged_in' => false,
            'kicked'    => true,
            'redirect'  => cenlearn_base_url() . '/?kicked=1'
        ]);
        exit;
    }
}

echo json_encode(['logged_in' => true, 'kicked' => false]);
exit;
