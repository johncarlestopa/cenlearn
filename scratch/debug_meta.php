<?php
include __DIR__ . '/../system/includes/conn.php';
$url = TECHNOPAL_API_URL . '?' . http_build_query([
    'action' => 'teacher_schedule_students',
    'token' => TECHNOPAL_API_TOKEN,
    'user_code' => 'p005',
    'ay' => '2026-2027',
    'sem' => '1',
]);
$ch = curl_init($url);
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => false, CURLOPT_TIMEOUT => 25, CURLOPT_CONNECTTIMEOUT => 10]);
$raw = curl_exec($ch);
curl_close($ch);
$data = json_decode(trim((string)$raw), true);
$needles = ['VTF', '620', 'room', 'Monday', 'TTH', 'AM', 'PM', 'schedule'];
$hits = [];
foreach ($needles as $n) $hits[$n] = substr_count((string)$raw, $n);
$g = $data['groups'][0] ?? [];
unset($g['students']);
file_put_contents(dirname(__DIR__) . '/debug-ad624f.log', json_encode([
    'sessionId' => 'ad624f',
    'runId' => 'repro3',
    'hypothesisId' => 'N',
    'location' => 'scratch/debug_meta.php',
    'message' => 'TechnoPal meta and schedule text',
    'data' => [
        'hits' => $hits,
        'meta' => $data['meta'] ?? null,
        'group_without_students' => $g,
    ],
    'timestamp' => (int)round(microtime(true) * 1000),
], JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND);
echo json_encode(['hits' => $hits, 'meta' => $data['meta'] ?? null, 'group_keys' => array_keys($data['groups'][0] ?? [])]), PHP_EOL;
