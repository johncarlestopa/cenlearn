<?php
/**
 * CenLearn System Maintenance / Feature Toggle Helper
 * ---------------------------------------------------
 * Stores Able (enabled) / Unable (disabled) maintenance states in `system_meta`
 * for: Online Class, Quiz, and Meeting Room.
 * Super Admin accounts are never blocked.
 */

if (!function_exists('cenlearn_maintenance_features')) {
    function cenlearn_maintenance_features(): array {
        return [
            'online_class' => [
                'meta_key' => 'maintenance_online_class',
                'label'    => 'Online Class',
                'desc'     => 'Live video classes, live sessions, and live attendance.',
                'icon'     => 'fa-video-camera',
            ],
            'quiz' => [
                'meta_key' => 'maintenance_quiz',
                'label'    => 'Quiz',
                'desc'     => 'Quizzes, quiz creator, and quiz submissions.',
                'icon'     => 'fa-question-circle',
            ],
            'meeting_room' => [
                'meta_key' => 'maintenance_meeting_room',
                'label'    => 'Meeting Room',
                'desc'     => 'Faculty and student virtual meeting rooms.',
                'icon'     => 'fa-users',
            ],
        ];
    }
}

if (!function_exists('cenlearn_ensure_maintenance_table')) {
    function cenlearn_ensure_maintenance_table($conn): void {
        if (!$conn) return;
        @$conn->query("CREATE TABLE IF NOT EXISTS `system_meta` (
            `meta_key` varchar(50) NOT NULL,
            `meta_value` varchar(255) DEFAULT NULL,
            `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`meta_key`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
}

if (!function_exists('cenlearn_get_maintenance_status')) {
    /**
     * Returns ['online_class' => bool, 'quiz' => bool, 'meeting_room' => bool]
     * true = Able (enabled), false = Unable (disabled / under maintenance)
     */
    function cenlearn_get_maintenance_status($conn): array {
        $features = cenlearn_maintenance_features();
        $status = [];
        foreach ($features as $k => $info) {
            $status[$k] = true; // default: Able / Enabled
        }
        if (!$conn) return $status;

        cenlearn_ensure_maintenance_table($conn);
        $q = @$conn->query("SELECT meta_key, meta_value FROM `system_meta` WHERE meta_key IN ('maintenance_online_class','maintenance_quiz','maintenance_meeting_room')");
        if ($q) {
            while ($r = $q->fetch_assoc()) {
                $val = strtolower(trim((string)($r['meta_value'] ?? 'enabled')));
                $isEnabled = ($val !== 'disabled' && $val !== '0' && $val !== 'unable');
                foreach ($features as $k => $info) {
                    if ($info['meta_key'] === $r['meta_key']) {
                        $status[$k] = $isEnabled;
                        break;
                    }
                }
            }
        }
        return $status;
    }
}

if (!function_exists('cenlearn_set_maintenance_status')) {
    function cenlearn_set_maintenance_status($conn, string $feature, bool $enabled): bool {
        $features = cenlearn_maintenance_features();
        if (!$conn || !isset($features[$feature])) return false;

        cenlearn_ensure_maintenance_table($conn);
        $metaKey = $conn->real_escape_string($features[$feature]['meta_key']);
        $metaVal = $enabled ? 'enabled' : 'disabled';
        $ok = @$conn->query("INSERT INTO `system_meta` (`meta_key`, `meta_value`) VALUES ('$metaKey', '$metaVal') ON DUPLICATE KEY UPDATE `meta_value` = '$metaVal'");
        return (bool)$ok;
    }
}

if (!function_exists('cenlearn_enforce_route_maintenance')) {
    function cenlearn_enforce_route_maintenance($conn, string $routeKey, string $role = ''): void {
        $role = strtoupper(trim($role));
        // Super Admin and unauthenticated visitors (handled by normal login redirect) are never blocked here
        if ($role === 'SUPERADMIN' || $role === '') return;

        $routeKey = strtolower(trim($routeKey));
        $routeMap = [
            'live_class'      => 'online_class',
            'live_handler'    => 'online_class',
            'quizzes'         => 'quiz',
            'quiz_creator'    => 'quiz',
            'quiz_handler'    => 'quiz',
            'meeting_room'    => 'meeting_room',
            'teacher_meeting' => 'meeting_room',
        ];
        if ($routeKey === 'class_view' && strtolower(trim((string)($_GET['tab'] ?? ''))) === 'online') {
            $routeMap['class_view'] = 'online_class';
        }
        if (!isset($routeMap[$routeKey])) return;

        $feature = $routeMap[$routeKey];
        $status  = cenlearn_get_maintenance_status($conn);
        if (!empty($status[$feature])) return; // Enabled (Able)

        $features = cenlearn_maintenance_features();
        $label    = $features[$feature]['label'] ?? 'This Feature';
        $message  = $label . ' is currently under maintenance. Please try again later.';

        $isJsonEndpoint = in_array($routeKey, ['live_handler', 'quiz_handler'], true)
            || ($routeKey === 'meeting_room' && isset($_GET['api']))
            || (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
            || (isset($_SERVER['HTTP_ACCEPT']) && stripos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false);

        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
        http_response_code(503);

        if ($isJsonEndpoint) {
            if (!headers_sent()) {
                header('Content-Type: application/json; charset=utf-8');
            }
            echo json_encode([
                'success'     => false,
                'maintenance' => true,
                'feature'     => $feature,
                'msg'         => $message,
            ]);
            exit;
        }

        $baseUrl = function_exists('cenlearn_base_url') ? cenlearn_base_url() : '';
        $backUrl = ($baseUrl ?: '') . '/dashboard';
        $backLbl = 'Back to Dashboard';
        if ($routeKey === 'class_view' && !empty($_GET['id'])) {
            $backUrl = ($baseUrl ?: '') . '/class_view?id=' . intval($_GET['id']) . '&tab=materials';
            $backLbl = 'Back to Class';
        }
        $safeLabel = htmlspecialchars($label, ENT_QUOTES, 'UTF-8');
        $safeMsg   = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
        $safeBack  = htmlspecialchars($backUrl, ENT_QUOTES, 'UTF-8');
        $safeBLbl  = htmlspecialchars($backLbl, ENT_QUOTES, 'UTF-8');

        if (!headers_sent()) {
            header('Content-Type: text/html; charset=utf-8');
        }
        echo '<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>' . $safeLabel . ' — Under Maintenance | CenLearn</title>
  <link rel="stylesheet" href="' . htmlspecialchars(($baseUrl ?: '') . '/bower_components/font-awesome/css/font-awesome.min.css', ENT_QUOTES, 'UTF-8') . '">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700;800&display=swap" rel="stylesheet">
  <style>
    *{box-sizing:border-box;margin:0;padding:0;}
    body{font-family:"Inter",sans-serif;background:linear-gradient(135deg,#0f172a 0%,#1e293b 100%);color:#f8fafc;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px;}
    .m-card{background:#ffffff;color:#0f172a;border-radius:20px;max-width:480px;width:100%;padding:38px 32px;text-align:center;box-shadow:0 24px 60px rgba(0,0,0,.35);}
    .m-icon{width:72px;height:72px;border-radius:18px;background:linear-gradient(135deg,#fef2f2,#fee2e2);color:#dc2626;display:inline-flex;align-items:center;justify-content:center;font-size:32px;margin-bottom:18px;border:1px solid #fecaca;}
    .m-pill{display:inline-flex;align-items:center;gap:6px;background:#fef2f2;color:#b91c1c;border:1px solid #fecaca;padding:5px 14px;border-radius:99px;font-size:11.5px;font-weight:700;letter-spacing:.3px;text-transform:uppercase;margin-bottom:14px;}
    h1{font-size:22px;font-weight:800;color:#0f172a;margin-bottom:10px;}
    p{font-size:14px;color:#475569;line-height:1.65;margin-bottom:24px;}
    .m-btn{display:inline-flex;align-items:center;gap:8px;padding:11px 22px;background:linear-gradient(135deg,#10b981,#059669);color:#fff;text-decoration:none;border-radius:10px;font-size:13.5px;font-weight:700;box-shadow:0 6px 18px rgba(16,185,129,.3);transition:transform .15s,opacity .15s;}
    .m-btn:hover{opacity:.92;transform:translateY(-1px);}
    @media(max-width:480px){body{padding:14px;}.m-card{padding:26px 18px;border-radius:16px;}.m-icon{width:58px;height:58px;font-size:26px;margin-bottom:14px;}h1{font-size:19px;}p{font-size:13px;margin-bottom:20px;}.m-btn{width:100%;justify-content:center;}}
  </style>
</head>
<body>
  <div class="m-card">
    <div class="m-icon"><i class="fa fa-wrench"></i></div>
    <div><span class="m-pill"><i class="fa fa-exclamation-triangle"></i> Under Maintenance</span></div>
    <h1>' . $safeLabel . ' Unavailable</h1>
    <p>' . $safeMsg . '</p>
    <a href="' . $safeBack . '" class="m-btn"><i class="fa fa-arrow-left"></i> ' . $safeBLbl . '</a>
  </div>
</body>
</html>';
        exit;
    }
}

if (!function_exists('cenlearn_maintenance_banner_html')) {
    /**
     * Marks ONLY the specific disabled module links/tabs with a Maintenance badge
     * and shows a notification if a disabled module AJAX action is triggered,
     * without displaying any banner on other active systems/pages.
     */
    function cenlearn_maintenance_banner_html($conn, string $role = ''): string {
        $role = strtoupper(trim($role));
        if ($role === '' || $role === 'SUPERADMIN') return '';

        $status = cenlearn_get_maintenance_status($conn);
        $features = cenlearn_maintenance_features();
        $disabledKeys = [];
        foreach ($features as $key => $info) {
            if (empty($status[$key])) {
                $disabledKeys[] = $key;
            }
        }
        if (empty($disabledKeys)) return '';

        $keysJson = json_encode($disabledKeys);

        return "\n<!-- CenLearn Scoped Module Maintenance Indicators -->\n"
            . '<style>'
            . '.cl-maint-tag{display:inline-block;margin-left:6px;padding:2px 6px;border-radius:99px;background:#fee2e2;color:#b91c1c;border:1px solid #fecaca;font-size:9.5px;font-weight:800;text-transform:uppercase;letter-spacing:.3px;line-height:1.2;flex-shrink:0;}'
            . 'a.cv-tab-item.cl-has-maint{display:inline-flex!important;flex-direction:column!important;align-items:center!important;justify-content:center!important;gap:3px!important;padding:8px 4px 7px!important;line-height:1.2!important;}'
            . 'a.cv-tab-item.cl-has-maint .cl-maint-row{display:inline-flex;align-items:center;gap:8px;}'
            . 'a.cv-tab-item.cl-has-maint .cl-maint-tag{margin:0!important;font-size:8.5px;padding:1px 7px;line-height:1.25;}'
            . '#cl-maint-toast{position:fixed;top:16px;left:50%;transform:translateX(-50%);z-index:99995;max-width:min(520px,calc(100vw - 24px));background:linear-gradient(135deg,#991b1b,#dc2626);color:#fff;border:1px solid rgba(255,255,255,.22);border-radius:12px;padding:12px 16px;box-shadow:0 12px 32px rgba(153,27,27,.4);display:none;align-items:center;gap:10px;font-family:"Inter",sans-serif;font-size:13px;}'
            . '#cl-maint-toast .cl-mt-close{background:rgba(255,255,255,.18);border:none;color:#fff;width:24px;height:24px;border-radius:6px;cursor:pointer;font-size:15px;margin-left:auto;flex-shrink:0;}'
            . '</style>'
            . '<div id="cl-maint-toast" role="alert"><i class="fa fa-wrench"></i><span id="cl-maint-toast-msg"></span><button type="button" class="cl-mt-close" onclick="document.getElementById(\'cl-maint-toast\').style.display=\'none\'">&times;</button></div>'
            . '<script>(function(){try{var d=' . $keysJson . ';'
            . 'function showMaintToast(msg){var t=document.getElementById("cl-maint-toast"),m=document.getElementById("cl-maint-toast-msg");if(!t||!m)return;m.textContent=msg||"This module is currently under maintenance.";t.style.display="flex";clearTimeout(t._tm);t._tm=setTimeout(function(){t.style.display="none";},5000);}'
            . 'function tagLinks(sel){document.querySelectorAll(sel).forEach(function(a){if(a.querySelector(".cl-maint-tag"))return;a.classList.add("cl-has-maint");if(a.classList.contains("cv-tab-item")){var row=document.createElement("span");row.className="cl-maint-row";while(a.firstChild){row.appendChild(a.firstChild);}a.appendChild(row);}var s=document.createElement("span");s.className="cl-maint-tag";s.textContent="Maintenance";a.appendChild(s);});}'
            . 'if(d.indexOf("quiz")!==-1){tagLinks("a[href*=\"quizzes\"],a[href*=\"quiz_creator\"]");}'
            . 'if(d.indexOf("meeting_room")!==-1){tagLinks("a[href*=\"meeting_room\"],a[href*=\"teacher_meeting\"]");}'
            . 'if(d.indexOf("online_class")!==-1){tagLinks("a[href*=\"live_class\"],a.cv-tab-item[href*=\"tab=online\"]");}'
            . 'if(window.jQuery){window.jQuery(document).ajaxError(function(e,xhr){try{var r=xhr&&xhr.responseText?JSON.parse(xhr.responseText):null;if(r&&r.maintenance){showMaintToast(r.msg);}}catch(ex){}});}'
            . '}catch(e){}})();</script>' . "\n";
    }
}
