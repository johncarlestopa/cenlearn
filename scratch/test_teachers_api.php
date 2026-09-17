<?php
include __DIR__ . '/../system/includes/conn.php';

$teachers = ['p005', 'p008', 'P504', 'TEACHER001'];
foreach ($teachers as $tc) {
    $apiUrl = TECHNOPAL_API_URL . '?' . http_build_query([
        'action'    => 'teacher_schedule_students',
        'token'     => TECHNOPAL_API_TOKEN,
        'user_code' => $tc,
        'ay'        => '2026-2027',
        'sem'       => '1',
    ]);
    $ch = curl_init($apiUrl);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_TIMEOUT => 10]);
    $res = curl_exec($ch);
    curl_close($ch);
    $data = json_decode($res, true);
    $count = count($data['groups'] ?? []);
    echo "Teacher [$tc]: OK=" . ($data['ok'] ?? '0') . " | Groups count: $count\n";
}
