<?php
require_once __DIR__ . '/../system/includes/conn.php';

// Let's test Technopal API with different actions and parameters!
$testStudent = '2023119489'; // JANICA JADE SUMAGAYSAY
$testTeacher = 'p005';

$actions = [
    'student_schedule',
    'student_classes',
    'student_subjects',
    'student_load',
    'student_grades',
    'student_info',
    'schedule',
    'teacher_schedule_students',
    'get_student',
    'students',
    'classes'
];

echo "=== TESTING TECHNOPAL API ACTIONS ===\n";
foreach ($actions as $act) {
    // Test with student
    $url = TECHNOPAL_API_URL . '?' . http_build_query([
        'action' => $act,
        'token' => TECHNOPAL_API_TOKEN,
        'user_code' => $testStudent,
        'ay' => '2026-2027',
        'sem' => '1',
    ]);
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => false, CURLOPT_TIMEOUT => 5]);
    $resp = curl_exec($ch);
    $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $d = json_decode($resp, true);
    $ok = is_array($d) && !empty($d['ok']) ? 'OK' : 'ERR/FALSE';
    $err = is_array($d) ? ($d['error'] ?? $d['msg'] ?? json_encode(array_keys($d))) : substr($resp, 0, 50);
    echo "Student ($testStudent) | Action: $act => HTTP $http | $ok | Info: $err\n";
}
