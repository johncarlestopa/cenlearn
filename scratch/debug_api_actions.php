<?php
include __DIR__ . '/../system/includes/conn.php';
$actions = ['teacher_schedule', 'faculty_schedule', 'schedule', 'teacher_load', 'class_list', 'subjects', 'help', ''];
$out = [];
foreach ($actions as $action) {
    $url = TECHNOPAL_API_URL . '?' . http_build_query([
        'action' => $action,
        'token' => TECHNOPAL_API_TOKEN,
        'user_code' => 'p005',
        'ay' => '2026-2027',
        'sem' => '1',
    ]);
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => false, CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 8]);
    $raw = curl_exec($ch);
    $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $data = json_decode(trim((string)$raw), true);
    $out[] = [
        'action' => $action === '' ? '(empty)' : $action,
        'http' => $http,
        'ok' => $data['ok'] ?? null,
        'error' => $data['error'] ?? $data['msg'] ?? null,
        'keys' => is_array($data) ? array_keys($data) : [],
        'bytes' => strlen((string)$raw),
    ];
}
file_put_contents(dirname(__DIR__) . '/debug-ad624f.log', json_encode([
    'sessionId' => 'ad624f',
    'runId' => 'repro2',
    'hypothesisId' => 'J',
    'location' => 'scratch/debug_api_actions.php',
    'message' => 'Other TechnoPal actions',
    'data' => $out,
    'timestamp' => (int)round(microtime(true) * 1000),
], JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND);
echo json_encode($out, JSON_PRETTY_PRINT), PHP_EOL;
