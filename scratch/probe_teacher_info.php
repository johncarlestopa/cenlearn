<?php
require_once __DIR__ . '/../system/includes/conn.php';

$testTeachers = ['p005', 'p060', 'p085', 'P504'];
$actions = [
    'teacher_profile', 'teacher_info', 'teacher', 'get_teacher', 'teachers',
    'faculty', 'faculty_profile', 'faculty_info', 'faculty_load', 'teacher_load',
    'employee', 'profile', 'user_info', 'user_profile', 'user', 'whoami',
    'schedule_meta', 'sections', 'section_list', 'teacher_schedule', 'schedule'
];

foreach ($actions as $act) {
    $url = TECHNOPAL_API_URL . '?' . http_build_query([
        'action' => $act,
        'token' => TECHNOPAL_API_TOKEN,
        'user_code' => 'p005',
        'teacher_code' => 'p005',
        'ay' => '2026-2027',
        'sem' => '1',
    ]);
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => false, CURLOPT_TIMEOUT => 4]);
    $raw = curl_exec($ch);
    $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $data = json_decode($raw, true);
    if ($http == 200 && is_array($data) && (!isset($data['error']) || $data['error'] === '')) {
        $keys = implode(',', array_keys($data));
        echo "Action '$act' returned 200! Keys: $keys\n";
        if (stripos($raw, 'ALBERTO') !== false || stripos($raw, 'ALVAREZ') !== false) {
            echo "   -> FOUND ALBERTO ALVAREZ in $act response!\n";
        }
    }
}
