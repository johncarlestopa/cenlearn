<?php
include __DIR__ . '/../system/includes/conn.php';
$logPath = dirname(__DIR__) . '/debug-ad624f.log';
$url = TECHNOPAL_API_URL . '?' . http_build_query([
    'action' => 'teacher_schedule_students',
    'token' => TECHNOPAL_API_TOKEN,
    'user_code' => 'p005',
    'ay' => '2026-2027',
    'sem' => '1',
]);
$ch = curl_init($url);
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => false, CURLOPT_TIMEOUT => 25]);
$raw = curl_exec($ch);
curl_close($ch);
$hits = [];
foreach (['VTF', '620', 'vtf', 'schedule_day', 'time_from', 'room'] as $needle) {
    $hits[$needle] = substr_count($raw, $needle);
}
$pos = stripos($raw, 'VTF');
$snippet = $pos === false ? '' : substr($raw, max(0, $pos - 80), 200);
file_put_contents($logPath, json_encode([
    'sessionId' => 'ad624f',
    'runId' => 'pre-fix',
    'hypothesisId' => 'D',
    'location' => 'scratch/debug_vtf_search.php',
    'message' => 'Search raw API for VTF620 and schedule fields',
    'data' => ['hits' => $hits, 'snippet' => $snippet, 'top_keys' => array_keys(json_decode($raw, true) ?: [])],
    'timestamp' => (int)round(microtime(true) * 1000),
], JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND);

$local = [];
$lq = $conn->query("SELECT u.user_code FROM class_members cm JOIN users u ON u.user_code=cm.user_code WHERE cm.class_id=21 AND u.user_group='STUDENT'");
while ($lq && ($row = $lq->fetch_assoc())) $local[] = $row['user_code'];
$data = json_decode($raw, true);
$apiA2 = [];
$apiA1 = [];
foreach ($data['groups'] as $g) {
    if (trim($g['subject_code']) !== 'GEC  104') continue;
    if (($g['section_name'] ?? '') !== 'A') continue;
    $bucket = ((int)$g['year_level'] === 1) ? 'y1' : 'y2';
    foreach ($g['students'] as $st) {
        if ($bucket === 'y1') $apiA1[] = $st['user_code'];
        else $apiA2[] = $st['user_code'];
    }
}
$localSet = array_flip($local);
$missingFromLocal = array_values(array_filter(array_merge($apiA1, $apiA2), function ($id) use ($localSet) { return !isset($localSet[$id]); }));
$extra = array_values(array_filter($local, function ($id) use ($apiA1, $apiA2) { return !in_array($id, $apiA1, true) && !in_array($id, $apiA2, true); }));
$mergedIrregulars = array_values(array_filter($apiA1, function ($id) use ($localSet) { return isset($localSet[$id]); }));
file_put_contents($logPath, json_encode([
    'sessionId' => 'ad624f',
    'runId' => 'pre-fix',
    'hypothesisId' => 'A',
    'location' => 'scratch/debug_vtf_search.php',
    'message' => 'GEC104 section A merge check',
    'data' => [
        'api_year2_section_code_057' => count($apiA2),
        'api_year1_section_code_058' => count($apiA1),
        'local_class_21' => count($local),
        'year1_students_inside_year2_class' => $mergedIrregulars,
        'missing_from_local' => $missingFromLocal,
        'extra_in_local' => $extra,
    ],
    'timestamp' => (int)round(microtime(true) * 1000),
], JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND);
echo "ok\n";
