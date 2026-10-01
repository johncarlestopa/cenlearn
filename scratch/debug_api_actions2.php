<?php
include __DIR__ . '/../system/includes/conn.php';
$actions = [
    'faculty_schedule','teacher_schedule','teacher_load','class_schedule','room_schedule',
    'schedule','get_schedule','faculty_load','teacher_classes','section_schedule',
    'schedule_list','timetable','teacher_timetable','subject_schedule','offering_schedule',
];
$log = [];
foreach ($actions as $action) {
    $url = TECHNOPAL_API_URL . '?' . http_build_query([
        'action' => $action,
        'token' => TECHNOPAL_API_TOKEN,
        'user_code' => 'p005',
        'ay' => '2026-2027',
        'sem' => '1',
    ]);
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => false, CURLOPT_TIMEOUT => 12, CURLOPT_CONNECTTIMEOUT => 6]);
    $raw = curl_exec($ch);
    $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $data = json_decode(trim((string)$raw), true);
    $log[] = [
        'action' => $action,
        'http' => $http,
        'bytes' => strlen((string)$raw),
        'keys' => is_array($data) ? array_keys($data) : [],
        'VTF' => substr_count((string)$raw, 'VTF'),
        'room' => substr_count(strtolower((string)$raw), 'room'),
        'groups' => is_array($data['groups'] ?? null) ? count($data['groups']) : null,
        'stub' => isset($data['student']['user_code']) ? $data['student']['user_code'] : null,
    ];
}
file_put_contents(dirname(__DIR__) . '/debug-ad624f.log', json_encode([
    'sessionId' => 'ad624f',
    'runId' => 'repro8',
    'hypothesisId' => 'Y',
    'location' => 'scratch/debug_api_actions2.php',
    'message' => 'Other TechnoPal actions checked for a room schedule',
    'data' => $log,
    'timestamp' => (int)round(microtime(true) * 1000),
], JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND);
echo json_encode($log, JSON_PRETTY_PRINT), PHP_EOL;
