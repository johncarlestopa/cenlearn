<?php
/**
 * TechnoPal Auto-Sync worker (CLI only)
 *
 *   php technopal_autosync.php TEACHER_CODE   -> sync one teacher
 *   php technopal_autosync.php                -> sync ALL teachers/admins
 *
 * Schedule with Windows Task Scheduler (e.g. every 30 min):
 *   C:\xampp\php\php.exe C:\xampp\htdocs\cenlearn\system\cron\technopal_autosync.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only'); }

set_time_limit(0);
ignore_user_abort(true);

require_once __DIR__ . '/../includes/conn.php';
include_once __DIR__ . '/../includes/programs.php';
require_once __DIR__ . '/../includes/technopal_autosync.php';

$teachers = [];
if (!empty($argv[1])) {
    $teachers[] = trim($argv[1]);
} else {
    $q = $conn->query("SELECT DISTINCT user_code FROM users WHERE user_group IN ('TEACHER','ADMIN') AND user_code != '' AND is_active = 1");
    while ($q && ($r = $q->fetch_assoc())) $teachers[] = $r['user_code'];
}

foreach ($teachers as $tc) {
    $res = cenlearn_tp_autosync_teacher($conn, $tc);
    echo date('Y-m-d H:i:s') . " [$tc] "
        . (!empty($res['success']) ? 'OK' : 'FAIL')
        . ' ' . ($res['academic_year_name'] ?? '') . ' ' . ($res['semester_name'] ?? '')
        . ' created=' . ($res['created_classes'] ?? 0)
        . ' updated=' . ($res['updated_classes'] ?? 0)
        . ' archived=' . (($res['archived_old_classes'] ?? 0) + ($res['archived_first_semester'] ?? 0))
        . ' enrolled=' . ($res['total_enrolled'] ?? 0)
        . (!empty($res['msg']) ? ' msg=' . $res['msg'] : '') . PHP_EOL;
}
