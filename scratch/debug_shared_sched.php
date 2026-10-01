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
$by = [];
foreach ($data['groups'] ?? [] as $g) {
    foreach ($g['schedule_codes'] ?? [] as $sc) {
        $by[$sc][] = preg_replace('/\s+/', ' ', trim($g['subject_code'])) . ' Y' . (int)$g['year_level'] . ' ' . trim($g['course_code']) . '-' . trim($g['section_name']) . ' n=' . count($g['students'] ?? []) . ' sec#' . trim($g['section_code']);
    }
}
$shared = [];
foreach ($by as $sc => $labels) if (count($labels) > 1) $shared[$sc] = $labels;
file_put_contents(dirname(__DIR__) . '/debug-ad624f.log', json_encode([
    'sessionId' => 'ad624f',
    'runId' => 'repro5',
    'hypothesisId' => 'Q',
    'location' => 'scratch/debug_shared_sched.php',
    'message' => 'Schedule codes shared by more than one section',
    'data' => ['shared' => $shared, 'vtf' => substr_count((string)$raw, 'VTF'), '620' => substr_count((string)$raw, '620')],
    'timestamp' => (int)round(microtime(true) * 1000),
], JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND);
echo json_encode($shared, JSON_PRETTY_PRINT), PHP_EOL;
