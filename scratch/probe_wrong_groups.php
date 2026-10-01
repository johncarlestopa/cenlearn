<?php
$url = (require __DIR__ . '/../system/includes/conn.php') ? '' : '';
require __DIR__ . '/../system/includes/conn.php';
$ay = '2026-2027'; $sem = '1';
$url = TECHNOPAL_API_URL . '?' . http_build_query([
    'action' => 'teacher_schedule_students', 'token' => TECHNOPAL_API_TOKEN,
    'user_code' => 'p005', 'ay' => $ay, 'sem' => $sem,
]);
$ch = curl_init($url);
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_TIMEOUT => 45]);
$data = json_decode(trim(curl_exec($ch)), true);
curl_close($ch);
foreach ($data['groups'] ?? [] as $g) {
    $sched = json_encode($g['schedule_codes'] ?? []);
    $n = count($g['students'] ?? []);
    if ($n > 5) continue;
    if (strpos($sched, '043056GEC') !== false || strpos($sched, '043057DM') !== false || (strpos($sched, '043063NSTP') !== false && $n <= 2)) {
        echo json_encode([
            'subj' => $g['subject_code'], 'name' => $g['subject_description'],
            'course' => $g['course_code'], 'yl' => $g['year_level'], 'sec' => $g['section_name'], 'sc' => $g['section_code'],
            'sched' => $g['schedule_codes'], 'n' => $n,
            'students' => array_column($g['students'] ?? [], 'user_code'),
        ], JSON_UNESCAPED_UNICODE) . "\n";
    }
}
