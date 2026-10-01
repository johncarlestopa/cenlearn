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
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => false, CURLOPT_TIMEOUT => 40, CURLOPT_CONNECTTIMEOUT => 15]);
$raw = curl_exec($ch);
$err = curl_error($ch);
$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
$data = json_decode(trim((string)$raw), true);
file_put_contents(dirname(__DIR__) . '/debug-ad624f.log', json_encode([
    'sessionId' => 'ad624f',
    'runId' => 'post-fix',
    'hypothesisId' => 'B',
    'location' => 'scratch/debug_group_count.php',
    'message' => 'API group count on retry',
    'data' => ['http' => $code, 'curl' => $err, 'bytes' => strlen((string)$raw), 'ok' => $data['ok'] ?? null, 'groups' => is_array($data['groups'] ?? null) ? count($data['groups']) : 0],
    'timestamp' => (int)round(microtime(true) * 1000),
]) . PHP_EOL, FILE_APPEND);
echo "groups=" . (is_array($data['groups'] ?? null) ? count($data['groups']) : 0) . " http=$code err=$err\n";
