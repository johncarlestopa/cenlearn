<?php
include __DIR__ . '/../system/includes/conn.php';
$logPath = dirname(__DIR__) . '/debug-ad624f.log';
function dbg($hypothesis, $message, $data) {
    global $logPath;
    file_put_contents($logPath, json_encode([
        'sessionId' => 'ad624f',
        'runId' => 'pre-fix',
        'hypothesisId' => $hypothesis,
        'location' => 'scratch/debug_vtf620.php',
        'message' => $message,
        'data' => $data,
        'timestamp' => (int)round(microtime(true) * 1000),
    ], JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND);
}

$r = $conn->query("SELECT id, class_code, class_name, subject, section, teacher_code, program_code, year_level, school_year FROM classes WHERE class_code LIKE '%VTF%' OR section LIKE '%VTF%' OR class_name LIKE '%VTF%' OR schedule_json LIKE '%VTF%'");
$rows = [];
while ($r && ($row = $r->fetch_assoc())) $rows[] = $row;
dbg('D', 'DB rows matching VTF', ['count' => count($rows), 'rows' => $rows]);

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
$data = json_decode($raw, true);
$groups = $data['groups'] ?? [];
$brief = [];
foreach ($groups as $g) {
    $codes = $g['schedule_codes'] ?? [];
    $hit = false;
    foreach ($codes as $c) {
        if (stripos((string)$c, 'VTF') !== false || stripos((string)$c, '620') !== false) $hit = true;
    }
    $secCode = (string)($g['section_code'] ?? '');
    if ($hit || stripos($secCode, 'VTF') !== false || stripos(json_encode($g['students'][0] ?? []), 'VTF') !== false) {
        $brief[] = ['match' => true, 'section_code' => $secCode, 'section_name' => $g['section_name'] ?? '', 'subject' => $g['subject_code'] ?? '', 'sched' => $codes];
    }
    $brief[] = [
        'section_code' => $g['section_code'] ?? null,
        'section_name' => $g['section_name'] ?? null,
        'year' => $g['year_level'] ?? null,
        'course' => $g['course_code'] ?? null,
        'subject' => trim(($g['subject_code'] ?? '') . ' ' . ($g['subject_description'] ?? '')),
        'students' => count($g['students'] ?? []),
        'sched' => $codes,
        'student_keys' => array_keys($g['students'][0] ?? []),
    ];
}
dbg('E', 'API section_code vs schedule for p005 2026-2027 sem 1', ['groups' => $brief]);

$g104 = [];
foreach ($groups as $g) {
    if (stripos((string)($g['subject_code'] ?? ''), '104') === false) continue;
    $ids = [];
    foreach ($g['students'] ?? [] as $st) $ids[] = $st['user_code'] ?? '';
    $g104[] = [
        'section_code' => $g['section_code'] ?? null,
        'section_name' => $g['section_name'] ?? null,
        'year' => $g['year_level'] ?? null,
        'sched' => $g['schedule_codes'] ?? [],
        'students' => $ids,
    ];
}
$local = [];
$lq = $conn->query("SELECT u.user_code FROM class_members cm JOIN users u ON u.user_code=cm.user_code WHERE cm.class_id=21 AND u.user_group='STUDENT'");
while ($lq && ($row = $lq->fetch_assoc())) $local[] = $row['user_code'];
dbg('A', 'GEC 104 groups vs local class 21', ['api_groups' => $g104, 'local_class_21_count' => count($local), 'local_ids' => $local]);
echo "ok\n";
