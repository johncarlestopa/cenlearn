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
$snippets = [];
$offset = 0;
while (($pos = stripos($raw, 'AM', $offset)) !== false && count($snippets) < 8) {
    $snippets[] = substr($raw, max(0, $pos - 60), 140);
    $offset = $pos + 2;
}
file_put_contents(dirname(__DIR__) . '/debug-ad624f.log', json_encode([
    'sessionId' => 'ad624f',
    'runId' => 'repro3',
    'hypothesisId' => 'N',
    'location' => 'scratch/debug_am.php',
    'message' => 'Context around AM in TechnoPal payload',
    'data' => ['snippets' => $snippets],
    'timestamp' => (int)round(microtime(true) * 1000),
], JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND);
echo json_encode($snippets, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), PHP_EOL;
