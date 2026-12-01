<?php
require_once __DIR__ . '/security.php';

// Disable PCRE JIT to prevent Windows security restriction warnings
ini_set('pcre.jit', '0');

// Set system timezone to ensure strict date & time synchronization across servers
date_default_timezone_set('Asia/Manila');

// Enable transparent gzip/deflate compression for dynamic HTML & JSON payloads (70-85% bandwidth reduction on slow/mobile connections)
if (php_sapi_name() !== 'cli' && !headers_sent() && extension_loaded('zlib')) {
    if (!ini_get('zlib.output_compression')) {
        @ini_set('zlib.output_compression', '1');
        @ini_set('zlib.output_compression_level', '5');
    }
}

// Ensure all required upload directories exist with writable permissions
$baseUploadDir = dirname(__DIR__) . '/uploads';
foreach (['modules', 'submissions', 'materials', 'avatars', 'temp', 'quizzes'] as $subDir) {
    $targetDir = $baseUploadDir . '/' . $subDir;
    if (!is_dir($targetDir)) {
        @mkdir($targetDir, 0755, true);
    }
}

// ── 1. Check db_config.php in multiple possible deployment paths ─────────────
if (!defined('DB_HOST')) {
    $configCandidates = [
        __DIR__ . '/db_config.php',
        dirname(__DIR__) . '/db_config.php',
        dirname(__DIR__, 2) . '/db_config.php',
    ];
    foreach ($configCandidates as $cfgPath) {
        if (file_exists($cfgPath)) {
            include_once $cfgPath;
            break;
        }
    }
}

// ── 2. Check .env / .cenlearn.env files ──────────────────────────────────────
if (!defined('DB_HOST')) {
    $envCandidates = [
        __DIR__ . '/.env',
        dirname(__DIR__) . '/.env',
        dirname(__DIR__, 2) . '/.env',
        dirname(__DIR__, 3) . '/.env',
        dirname(__DIR__, 2) . '/.cenlearn.env',
        dirname(__DIR__, 3) . '/.cenlearn.env',
    ];
    foreach ($envCandidates as $envFile) {
        if (file_exists($envFile)) {
            $lines = @file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if (is_array($lines)) {
                foreach ($lines as $line) {
                    $trimLine = trim($line);
                    if ($trimLine === '' || strpos($trimLine, '#') === 0) continue;
                    $parts = explode('=', $trimLine, 2);
                    if (count($parts) === 2) {
                        $k = trim($parts[0]);
                        $v = trim($parts[1], " \t\n\r\0\x0B\"'");
                        putenv("$k=$v");
                        $_ENV[$k] = $v;
                        $_SERVER[$k] = $v;
                    }
                }
            }
            break;
        }
    }
}

// ── 3. Parse DATABASE_URL / CLEARDB_DATABASE_URL if available ───────────────
if (!defined('DB_HOST')) {
    $dbUrl = getenv('DATABASE_URL') ?: (getenv('CLEARDB_DATABASE_URL') ?: ($_ENV['DATABASE_URL'] ?? ($_SERVER['DATABASE_URL'] ?? null)));
    if ($dbUrl) {
        $parsed = parse_url($dbUrl);
        if ($parsed && isset($parsed['host'])) {
            define('DB_HOST', $parsed['host'] . (isset($parsed['port']) ? ':' . $parsed['port'] : ''));
            define('DB_USER', $parsed['user'] ?? 'root');
            define('DB_PASS', $parsed['pass'] ?? '');
            define('DB_NAME', ltrim($parsed['path'] ?? '', '/'));
        }
    }
}

// ── 4. Host-based and Environment Detection ──────────────────────────────────
if (!defined('DB_HOST')) {
    $rawHost = $_SERVER['HTTP_HOST'] ?? ($_SERVER['SERVER_NAME'] ?? '');
    $host = strtolower(preg_replace('/:\d+$/', '', trim($rawHost)));

    $isLocal = ($host === 'localhost' || $host === '127.0.0.1' || $host === '::1' || $host === '')
            || (strpos($host, '192.168.') === 0)
            || (strpos($host, '10.') === 0)
            || (preg_match('/^172\.(1[6-9]|2[0-9]|3[0-1])\./', $host) === 1)
            || (substr($host, -6) === '.local' || substr($host, -5) === '.test' || substr($host, -4) === '.lan' || substr($host, -9) === '.internal')
            || (strpos($host, '.') === false)
            || (getenv('APP_ENV') === 'local');

    if ($isLocal && !getenv('DB_HOST')) {
        // Local XAMPP default
        define('DB_HOST', 'localhost');
        define('DB_USER', 'root');
        define('DB_PASS', '');
        define('DB_NAME', 'cenlearn');
    } else {
        // Production fallback (Hostinger / cPanel / Cloud)
        define('DB_HOST', getenv('DB_HOST') ?: ($_ENV['DB_HOST'] ?? ($_SERVER['DB_HOST'] ?? 'localhost')));
        define('DB_USER', getenv('DB_USER') ?: ($_ENV['DB_USER'] ?? ($_SERVER['DB_USER'] ?? 'u520834156_usrCenLrn')));
        define('DB_PASS', getenv('DB_PASS') ?: ($_ENV['DB_PASS'] ?? ($_SERVER['DB_PASS'] ?? 'h+JWyp9X9D1')));
        define('DB_NAME', getenv('DB_NAME') ?: ($_ENV['DB_NAME'] ?? ($_SERVER['DB_NAME'] ?? 'u520834156_dbCenLearn26')));
    }
}

if (!isset($conn)) {
    mysqli_report(MYSQLI_REPORT_OFF);
    $errMsg = null;
    try {
        $conn = @new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);
    } catch (\Throwable $e) {
        $conn = null;
        $errMsg = $e->getMessage();
    }

    if (!$conn || $conn->connect_error) {
        $errDetail = ($conn && $conn->connect_error) ? $conn->connect_error : ($errMsg ?? 'Connection refused');

        $isJson = (isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false)
               || (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest');

        if ($isJson) {
            header('Content-Type: application/json');
            http_response_code(503);
            die(json_encode(['is_valid' => false, 'err_msg' => 'DB_CONNECTION_ERROR: ' . $errDetail]));
        } else {
            http_response_code(503);
            die('
            <!DOCTYPE html>
            <html lang="en">
            <head>
                <meta charset="utf-8">
                <meta name="viewport" content="width=device-width, initial-scale=1">
                <title>Database Connection Error — CenLearn</title>
                <style>
                    body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;background:#0f172a;color:#f8fafc;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;padding:20px;box-sizing:border-box;}
                    .card{background:#1e293b;border:1px solid #334155;border-radius:16px;padding:32px;max-width:500px;width:100%;text-align:center;box-shadow:0 20px 40px rgba(0,0,0,0.4);}
                    h2{color:#ef4444;margin-top:0;font-size:22px;}p{color:#94a3b8;font-size:14px;line-height:1.6;}
                    .code{background:#090d16;color:#38bdf8;padding:12px;border-radius:8px;font-family:monospace;font-size:12px;margin:16px 0;word-break:break-all;text-align:left;}
                    .btn{display:inline-block;padding:11px 22px;background:#10b981;color:#fff;border-radius:8px;text-decoration:none;font-weight:600;margin-top:10px;cursor:pointer;transition:background .2s;}
                    .btn:hover{background:#059669;}
                </style>
            </head>
            <body>
            <div class="card">
                <h2>⚠️ MySQL Database Offline</h2>
                <p>Could not connect to MySQL database <strong>' . htmlspecialchars(DB_NAME) . '</strong> on host <strong>' . htmlspecialchars(DB_HOST) . '</strong>.</p>
                <p>Please check your database credentials in <code>includes/db_config.php</code> or environment variables.</p>
                <div class="code">Error: ' . htmlspecialchars($errDetail) . '</div>
                <a href="javascript:location.reload()" class="btn">🔄 Retry Connection</a>
            </div>
            </body>
            </html>
            ');
        }
    }
    $conn->set_charset('utf8mb4');
    @$conn->query("SET SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION'");
}

// Enforce Super Admin feature maintenance toggles for direct PHP endpoint access
if (php_sapi_name() !== 'cli' && isset($conn) && $conn && !empty($_SESSION['user']['user_group'])) {
    $_maintScript = strtolower(basename($_SERVER['SCRIPT_FILENAME'] ?? ''));
    if (
        in_array($_maintScript, ['live_class.php', 'live_handler.php', 'quizzes.php', 'quiz_creator.php', 'quiz_handler.php', 'meeting_room.php'], true)
        || ($_maintScript === 'class_view.php' && strtolower(trim((string)($_GET['tab'] ?? ''))) === 'online')
    ) {
        require_once __DIR__ . '/maintenance.php';
        cenlearn_enforce_route_maintenance($conn, pathinfo($_maintScript, PATHINFO_FILENAME), strtoupper($_SESSION['user']['user_group']));
    }
}

// ── Global Helper for dynamic base URL resolution across web & clean routing ──
if (!function_exists('cenlearn_base_url')) {
    function cenlearn_base_url() {
        if (defined('CENLEARN_BASE_URL')) {
            return rtrim(CENLEARN_BASE_URL, '/');
        }
        $scriptName = $_SERVER['SCRIPT_NAME'] ?? '';
        if (empty($scriptName) || php_sapi_name() === 'cli') {
            return '/cenlearn';
        }
        $dir = rtrim(str_replace('\\', '/', dirname($scriptName)), '/');
        $dir = preg_replace('/(\/system|\/teacher|\/student|\/superadmin|\/shared).*$/i', '', $dir);
        return $dir ?: '';
    }
}

// ── Global Helper for safe dynamic column addition (cached & protected) ──────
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

// ── Lazy / Once-Only Schema Sync ─────────────────────────────────────────────
// Replaces 20+ per-request DDL checks with a smart version-cached manager.
// This makes page reloads and API responses execute with 0ms schema overhead.
if (isset($conn) && $conn) {
    $forceSync = isset($_GET['migrate']) && ($_GET['migrate'] === '1' || $_GET['migrate'] === 'force');
    $needsSync = $forceSync || empty($_SESSION['cenlearn_schema_synced_v']) || $_SESSION['cenlearn_schema_synced_v'] < 22;

    if ($needsSync) {
        // Critical self-heal: guarantee essential columns exist on any database state
        safeAddColumns($conn, 'classes', [
            'is_subject_only' => 'tinyint(1) NOT NULL DEFAULT 0',
            'is_archived'     => 'tinyint(1) NOT NULL DEFAULT 0',
            'school_year'     => 'varchar(20) DEFAULT NULL',
            'schedule_json'   => 'text DEFAULT NULL'
        ]);
        safeAddColumns($conn, 'users', [
            'is_department_head'  => 'tinyint(1) NOT NULL DEFAULT 0',
            'dept_head_course'    => 'varchar(50) DEFAULT NULL',
            'program_description' => 'varchar(200) DEFAULT NULL',
            'department'          => 'varchar(20) DEFAULT NULL'
        ]);
        safeAddColumns($conn, 'quizzes', [
            'scores_released' => 'tinyint(1) NOT NULL DEFAULT 0'
        ]);
        safeAddColumns($conn, 'quiz_submissions', [
            'is_released' => 'tinyint(1) NOT NULL DEFAULT 0',
            'released_at' => 'datetime DEFAULT NULL'
        ]);

        include_once __DIR__ . '/schema_sync.php';
        cenlearn_sync_schema($conn, $forceSync);
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION['cenlearn_schema_synced_v'] = 21;
        }
    }
}

// ── TechnoPal Integration API Configuration ────────────────────────────────
if (!defined('TECHNOPAL_API_URL')) {
    define('TECHNOPAL_API_URL', 'https://s1.bagocitycollege.com/bccweb/api/index.php');
}
if (!defined('TECHNOPAL_API_TOKEN')) {
    define('TECHNOPAL_API_TOKEN', 'eyJ1YyI6IlRDLVRFU1QiLCJ1biI6InRlc3R0ZWFjaGVyIiwiZm4iOiJUZXN0IiwibG4iOiJUZWFjaGVyIn0.NbmQf-y3hQ8zalOtplUEKW3e2TjSFxNaGBiv_aZVKzI');
}
// TechnoPal Login API (verifies teacher & student accounts from TechnoPal)
if (!defined('TECHNOPAL_LOGIN_API_URL')) {
    define('TECHNOPAL_LOGIN_API_URL', 'https://web.bagocitycollege.com/BCCWeb/TPLoginAPI');
}

/**
 * Dynamic ICE/TURN configuration generator with cross-network relay capabilities.
 * Traverses symmetric NATs, cellular data (4G/5G), and restrictive ISP firewalls.
 */
if (!function_exists('cenlearn_get_live_ice_servers')) {
    function cenlearn_get_live_ice_servers() {
        $cacheFile = sys_get_temp_dir() . '/cenlearn_live_ice_servers.json';
        $cacheTtl  = 1200; // 20 minutes (token lives ~28 mins)

        if (file_exists($cacheFile) && (time() - filemtime($cacheFile) < $cacheTtl)) {
            $cached = json_decode(@file_get_contents($cacheFile), true);
            if (!empty($cached) && is_array($cached)) {
                return $cached;
            }
        }

        // Baseline robust STUN servers (always available)
        $iceServers = [
            ['urls' => [
                'stun:stun.l.google.com:19302',
                'stun:stun1.l.google.com:19302',
                'stun:stun2.l.google.com:19302',
                'stun:stun3.l.google.com:19302',
                'stun:stun4.l.google.com:19302'
            ]],
            ['urls' => [
                'stun:stun.cloudflare.com:3478',
                'stun:global.stun.twilio.com:3478',
                'stun:stun.services.mozilla.com:3478'
            ]]
        ];

        // Request active dynamic authenticated TURN credentials (UDP + TCP)
        $ctx = stream_context_create([
            'http' => [
                'method'  => 'POST',
                'timeout' => 3,
                'header'  => "Content-Type: application/x-www-form-urlencoded\r\n"
            ],
            'ssl' => [
                'verify_peer'      => false,
                'verify_peer_name' => false
            ]
        ]);

        $res = @file_get_contents('https://turn.elixir-webrtc.org/?service=turn&username=cenlearn', false, $ctx);
        if ($res) {
            $data = json_decode($res, true);
            if (!empty($data['uris']) && !empty($data['username']) && !empty($data['password'])) {
                $udpUrls = (array)$data['uris'];
                $tcpUrls = [];
                foreach ($udpUrls as $u) {
                    $tcpUrls[] = str_replace('?transport=udp', '?transport=tcp', $u);
                }
                $allUrls = array_values(array_unique(array_merge($udpUrls, $tcpUrls)));

                // Add dynamic authenticated TURN relay entry
                $iceServers[] = [
                    'urls'       => $allUrls,
                    'username'   => $data['username'],
                    'credential' => $data['password']
                ];

                @file_put_contents($cacheFile, json_encode($iceServers));
                return $iceServers;
            }
        }

        // If live fetch timed out or offline, try using existing cached file even if slightly expired
        if (file_exists($cacheFile)) {
            $stale = json_decode(@file_get_contents($cacheFile), true);
            if (!empty($stale) && is_array($stale)) {
                return $stale;
            }
        }

        // Cache baseline STUN servers so future requests never freeze or lag
        @file_put_contents($cacheFile, json_encode($iceServers));
        return $iceServers;
    }
}

require_once __DIR__ . '/term_sync.php';

