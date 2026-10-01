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
$want = [
    17 => ['DM  107', '2', 'IS', 'B'],
    19 => ['NSTP       1', '2', 'ABH', 'C'],
    48 => ['GEC  104', '1', 'IS', 'A'],
];
$report = [];
foreach ($want as $id => [$subj, $year, $course, $sec]) {
    $api = [];
    foreach ($data['groups'] as $g) {
        if (trim(preg_replace('/\s+/', ' ', $g['subject_code'])) === trim(preg_replace('/\s+/', ' ', $subj))
            && (string)$g['year_level'] === $year
            && $g['course_code'] === $course
            && $g['section_name'] === $sec) {
            foreach ($g['students'] as $st) $api[$st['user_code']] = 1;
        }
    }
    $db = [];
    $q = $conn->query("SELECT cm.user_code FROM class_members cm JOIN users u ON u.user_code=cm.user_code WHERE cm.class_id=$id AND u.user_group='STUDENT'");
    while ($r = $q->fetch_assoc()) $db[$r['user_code']] = 1;
    $missing = array_values(array_diff(array_keys($api), array_keys($db)));
    $extra = array_values(array_diff(array_keys($db), array_keys($api)));
    $report[] = [
        'id' => $id,
        'api' => count($api),
        'db' => count($db),
        'missing' => count($missing),
        'extra' => count($extra),
    ];
}
file_put_contents(dirname(__DIR__) . '/debug-ad624f.log', json_encode([
    'sessionId' => 'ad624f',
    'runId' => 'repro9',
    'hypothesisId' => 'BB',
    'location' => 'scratch/debug_thin_diff.php',
    'message' => 'Student codes in the three opened classes versus TechnoPal',
    'data' => $report,
    'timestamp' => (int)round(microtime(true) * 1000),
], JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND);
echo json_encode($report, JSON_PRETTY_PRINT), PHP_EOL;
