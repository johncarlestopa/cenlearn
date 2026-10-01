<?php
include __DIR__ . '/../system/includes/conn.php';
$log = [];
foreach ([['2025-2026','1'],['2025-2026','2'],['2026-2027','1'],['2024-2025','1'],['2024-2025','2']] as [$ay,$sem]) {
    $url = TECHNOPAL_API_URL . '?' . http_build_query([
        'action' => 'teacher_schedule_students',
        'token' => TECHNOPAL_API_TOKEN,
        'user_code' => 'p005',
        'ay' => $ay,
        'sem' => $sem,
    ]);
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => false, CURLOPT_TIMEOUT => 25, CURLOPT_CONNECTTIMEOUT => 10]);
    $raw = curl_exec($ch);
    $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $data = json_decode(trim((string)$raw), true);
    $log[] = [
        'ay' => $ay,
        'sem' => $sem,
        'http' => $http,
        'groups' => is_array($data['groups'] ?? null) ? count($data['groups']) : 0,
        'error' => $data['error'] ?? $data['msg'] ?? null,
        'VTF' => substr_count((string)$raw, 'VTF'),
        '620' => substr_count((string)$raw, '620'),
        'room' => substr_count(strtolower((string)$raw), 'room'),
    ];
}
file_put_contents(dirname(__DIR__) . '/debug-ad624f.log', json_encode([
    'sessionId' => 'ad624f',
    'runId' => 'repro7',
    'hypothesisId' => 'S',
    'location' => 'scratch/debug_vtf_years.php',
    'message' => 'Search every term for VTF620',
    'data' => $log,
    'timestamp' => (int)round(microtime(true) * 1000),
], JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND);
echo json_encode($log, JSON_PRETTY_PRINT), PHP_EOL;
