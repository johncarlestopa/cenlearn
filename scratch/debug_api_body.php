<?php
include __DIR__ . '/../system/includes/conn.php';
$url = TECHNOPAL_API_URL . '?' . http_build_query([
    'action' => 'actions',
    'token' => TECHNOPAL_API_TOKEN,
    'user_code' => 'p005',
]);
$ch = curl_init($url);
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => false, CURLOPT_TIMEOUT => 15]);
$raw = curl_exec($ch);
curl_close($ch);
$raw = preg_replace('/eyJ[A-Za-z0-9_\-\.]+/', '[token]', (string)$raw);
file_put_contents(dirname(__DIR__) . '/debug-ad624f.log', json_encode([
    'sessionId' => 'ad624f',
    'runId' => 'repro6',
    'hypothesisId' => 'R',
    'location' => 'scratch/debug_api_body.php',
    'message' => 'Unknown action response body',
    'data' => ['body' => substr($raw, 0, 500)],
    'timestamp' => (int)round(microtime(true) * 1000),
]) . PHP_EOL, FILE_APPEND);
echo $raw, PHP_EOL;
