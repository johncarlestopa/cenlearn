<?php
/**
 * CenLearn — Security Helpers
 * ============================
 * Session hardening, CSRF, rate limiting, security headers, safe output helpers.
 */

if (!function_exists('cenlearn_is_https')) {
    function cenlearn_is_https(): bool {
        if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
            return true;
        }
        return (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
            || (($_SERVER['HTTP_X_FORWARDED_SSL'] ?? '') === 'on');
    }
}

if (!function_exists('cenlearn_configure_session')) {
    function cenlearn_configure_session(): void {
        if (session_status() !== PHP_SESSION_NONE) {
            return;
        }
        $lifetime = 2592000; // 30 days persistent login on current device
        @ini_set('session.gc_maxlifetime', (string)$lifetime);
        @ini_set('session.cookie_lifetime', (string)$lifetime);
        $secure = cenlearn_is_https();
        if (PHP_VERSION_ID >= 70300) {
            session_set_cookie_params([
                'lifetime' => $lifetime,
                'path'     => '/',
                'domain'   => '',
                'secure'   => $secure,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        } else {
            session_set_cookie_params($lifetime, '/; samesite=Lax', '', $secure, true);
        }
    }
}

if (!function_exists('cenlearn_start_session')) {
    function cenlearn_start_session(): void {
        cenlearn_configure_session();
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        // Rolling cookie refresh on this device (30 days)
        if (session_status() === PHP_SESSION_ACTIVE && ini_get('session.use_cookies') && !headers_sent()) {
            $p = session_get_cookie_params();
            $lifetime = 2592000;
            setcookie(session_name(), session_id(), time() + $lifetime, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
        }
    }
}

if (!function_exists('cenlearn_send_security_headers')) {
    function cenlearn_send_security_headers(): void {
        if (headers_sent()) {
            return;
        }
        header('X-Frame-Options: SAMEORIGIN');
        header('X-Content-Type-Options: nosniff');
        header('X-XSS-Protection: 1; mode=block');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('Permissions-Policy: camera=(self), microphone=(self), geolocation=()');
        if (cenlearn_is_https()) {
            header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
        }
    }
}

cenlearn_send_security_headers();

// ── CSRF Token ────────────────────────────────────────────────────────────
function csrf_token(): string {
    cenlearn_start_session();
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrf_verify(string $submitted): bool {
    cenlearn_start_session();
    $stored = $_SESSION['csrf_token'] ?? '';
    if (!$stored || !$submitted) {
        return false;
    }
    return hash_equals($stored, $submitted);
}

function csrf_guard(): void {
    $token = trim($_POST['_csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!csrf_verify($token)) {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }
        http_response_code(403);
        echo json_encode(['success' => false, 'msg' => 'Invalid or expired security token. Please refresh the page.', 'is_valid' => false, 'err_msg' => 'CSRF']);
        exit;
    }
}

function cenlearn_csrf_is_exempt_request(): bool {
    if (defined('CENLEARN_SKIP_CSRF') && CENLEARN_SKIP_CSRF) {
        return true;
    }
    $script = basename($_SERVER['SCRIPT_NAME'] ?? '');
    $exemptScripts = ['proxy.php', 'index.php'];
    if (in_array($script, $exemptScripts, true)) {
        return true;
    }
    // File uploads (multipart FormData / XHR) — session login is still required by each handler
    $uploadScripts = [
        'module_upload.php',
        'assignment_handler.php',
        'folder_handler.php',
        'repository_handler.php',
        'quiz_handler.php',
    ];
    if (in_array($script, $uploadScripts, true)) {
        return true;
    }
    $uri = strtolower($_SERVER['REQUEST_URI'] ?? '');
    if (strpos($uri, '/proxy') !== false || strpos($uri, 'proxy.php') !== false) {
        return true;
    }
    if (preg_match('#/(module_upload|assignment_handler|folder_handler|repository_handler|quiz_handler)(\.php)?(\?|$)#i', $uri)) {
        return true;
    }
    return false;
}

function cenlearn_csrf_guard_if_post(): void {
    if (php_sapi_name() === 'cli') {
        return;
    }
    if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        return;
    }
    if (cenlearn_csrf_is_exempt_request()) {
        return;
    }
    cenlearn_start_session();
    if (empty($_SESSION['user'])) {
        return;
    }
    csrf_guard();
}

// ── Login Rate Limiter ─────────────────────────────────────────────────────
function rate_limit_check($conn, string $identifier): bool {
    $id  = $conn->real_escape_string(substr($identifier, 0, 100));
    $now = date('Y-m-d H:i:s');

    $conn->query("CREATE TABLE IF NOT EXISTS `login_attempts` (
        `id`         int(11)     NOT NULL AUTO_INCREMENT,
        `identifier` varchar(150) NOT NULL,
        `attempted_at` datetime  NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        KEY `identifier` (`identifier`),
        KEY `attempted_at` (`attempted_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $conn->query("DELETE FROM login_attempts WHERE attempted_at < DATE_SUB(NOW(), INTERVAL 15 MINUTE)");

    $res = $conn->query("SELECT COUNT(*) AS cnt FROM login_attempts WHERE identifier='$id'");
    $cnt = ($res && $res instanceof mysqli_result) ? (int)($res->fetch_assoc()['cnt'] ?? 0) : 0;

    return $cnt >= 5;
}

function rate_limit_record($conn, string $identifier): void {
    $id = $conn->real_escape_string(substr($identifier, 0, 100));
    $conn->query("INSERT INTO login_attempts (identifier) VALUES ('$id')");
}

function rate_limit_clear($conn, string $identifier): void {
    $id = $conn->real_escape_string(substr($identifier, 0, 100));
    $conn->query("DELETE FROM login_attempts WHERE identifier='$id'");
}

function safe_download_header(string $filename): void {
    $ascii   = preg_replace('/[^\x20-\x7e]/', '_', $filename);
    $encoded = rawurlencode($filename);
    header("Content-Disposition: attachment; filename=\"{$ascii}\"; filename*=UTF-8''{$encoded}");
}

/**
 * Verify the current user may access a class (teacher owner, member, dept head, admin).
 */
function cenlearn_user_can_access_class(mysqli $conn, array $user, int $classId): bool {
    if ($classId <= 0) {
        return false;
    }
    $role = strtoupper(trim($user['user_group'] ?? ''));
    if ($role === 'SUPERADMIN') {
        return true;
    }
    $uc = $conn->real_escape_string(trim($user['user_code'] ?? ''));
    $dept = $conn->real_escape_string(trim($user['department'] ?? ''));
    $cid = (int)$classId;

    if (in_array($role, ['ADMIN', 'HEAD', 'DEPT_HEAD'], true) && $dept !== '') {
        $q = $conn->query("
            SELECT c.id FROM classes c
            LEFT JOIN users u ON c.teacher_code = u.user_code
            WHERE c.id = $cid AND (
                UPPER(TRIM(c.teacher_code)) = UPPER(TRIM('$uc'))
                OR c.program_code = '$dept'
                OR u.department = '$dept'
                OR EXISTS (SELECT 1 FROM class_members cm WHERE cm.class_id = $cid AND UPPER(TRIM(cm.user_code)) = UPPER(TRIM('$uc')))
            ) LIMIT 1
        ");
        return $q && $q->num_rows > 0;
    }
    if ($role === 'TEACHER') {
        $q = $conn->query("SELECT id FROM classes WHERE id = $cid AND UPPER(TRIM(teacher_code)) = UPPER(TRIM('$uc')) LIMIT 1");
        return $q && $q->num_rows > 0;
    }
    if ($role === 'STUDENT') {
        $q = $conn->query("SELECT 1 FROM class_members WHERE class_id = $cid AND UPPER(TRIM(user_code)) = UPPER(TRIM('$uc')) LIMIT 1");
        return $q && $q->num_rows > 0;
    }
    return false;
}
