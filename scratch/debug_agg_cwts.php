<?php
define('CENLEARN_SYNC_LIB_ONLY', true);
require __DIR__ . '/../system/teacher/sync_subjects.php';
require __DIR__ . '/../system/includes/conn.php';
$ay = '2026-2027';
$sem = '1';
$url = TECHNOPAL_API_URL . '?' . http_build_query([
    'action' => 'teacher_schedule_students', 'token' => TECHNOPAL_API_TOKEN,
    'user_code' => 'p005', 'ay' => $ay, 'sem' => $sem,
]);
$ch = curl_init($url);
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_TIMEOUT => 45]);
$data = json_decode(trim(curl_exec($ch)), true);
curl_close($ch);
foreach ($data['groups'] ?? [] as $g) {
    if (stripos($g['subject_description'] ?? '', 'CWTS') === false && stripos($g['subject_code'] ?? '', 'NSTP') === false) continue;
    echo json_encode([
        'subj' => $g['subject_code'],
        'name' => $g['subject_description'],
        'yl' => $g['year_level'],
        'sec' => $g['section_name'],
        'sc' => $g['section_code'],
        'sched' => $g['schedule_codes'],
        'n' => count($g['students'] ?? []),
        'students' => array_column($g['students'] ?? [], 'user_code'),
    ], JSON_UNESCAPED_UNICODE) . "\n";
}
