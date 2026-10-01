<?php
require __DIR__ . '/../system/includes/conn.php';
$url = TECHNOPAL_API_URL . '?' . http_build_query([
    'action' => 'teacher_schedule_students',
    'token' => TECHNOPAL_API_TOKEN,
    'user_code' => 'p005',
    'ay' => '2026-2027',
    'sem' => '1',
]);
$ch = curl_init($url);
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_TIMEOUT => 30]);
$data = json_decode(trim(curl_exec($ch)), true);
curl_close($ch);
foreach ($data['groups'] ?? [] as $g) {
    $sched = implode(',', $g['schedule_codes'] ?? []);
    if (strpos($sched, '057') === false) continue;
    echo ($g['subject_description'] ?? '') . " | Y{$g['year_level']} {$g['section_name']} | $sched | n=" . count($g['students'] ?? []) . "\n";
}
