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
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => false, CURLOPT_TIMEOUT => 25]);
$raw = curl_exec($ch);
curl_close($ch);
$data = json_decode(trim((string)$raw), true);
$rootKeys = array_keys($data ?: []);
$groups = $data['groups'] ?? [];
$sample = [];
foreach ($groups as $g) {
    $students = $g['students'] ?? [];
    $sample[] = [
        'keys' => array_keys($g),
        'subject_code' => $g['subject_code'] ?? null,
        'year_level' => $g['year_level'] ?? null,
        'course_code' => $g['course_code'] ?? null,
        'section_name' => $g['section_name'] ?? null,
        'section_code' => $g['section_code'] ?? null,
        'schedule_codes' => $g['schedule_codes'] ?? null,
        'students' => count($students),
        'student_keys' => isset($students[0]) ? array_keys($students[0]) : [],
    ];
}
$payload = [
    'sessionId' => 'ad624f',
    'runId' => 'repro7',
    'hypothesisId' => 'S',
    'location' => 'scratch/debug_group_keys.php',
    'message' => 'Every field TechnoPal returns on a class',
    'data' => ['root' => $rootKeys, 'groups' => $sample],
    'timestamp' => (int)round(microtime(true) * 1000),
];
file_put_contents(dirname(__DIR__) . '/debug-ad624f.log', json_encode($payload, JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND);
echo json_encode($payload['data'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), PHP_EOL;
