<?php
include __DIR__ . '/../system/includes/conn.php';
$ids = [17, 19, 48, 15, 24, 25];
$out = [];
foreach ($ids as $id) {
    $c = $conn->query("SELECT id, subject, class_name, program_code, year_level, section FROM classes WHERE id=$id")->fetch_assoc();
    $mem = $conn->query("
        SELECT u.user_group, u.year_level, u.program_code, u.section
        FROM class_members cm
        JOIN users u ON u.user_code = cm.user_code
        WHERE cm.class_id = $id AND u.user_group = 'STUDENT'
    ");
    $n = 0;
    $off = 0;
    $profiles = [];
    while ($r = $mem->fetch_assoc()) {
        $n++;
        $key = $r['year_level'] . '|' . $r['program_code'] . '|' . $r['section'];
        $profiles[$key] = ($profiles[$key] ?? 0) + 1;
        if ((string)$r['year_level'] !== (string)$c['year_level']
            || strcasecmp((string)$r['program_code'], (string)$c['program_code']) !== 0
            || strcasecmp((string)$r['section'], (string)$c['section']) !== 0) {
            $off++;
        }
    }
    $out[] = [
        'id' => $id,
        'subject' => $c['subject'],
        'year' => $c['year_level'],
        'course' => $c['program_code'],
        'section' => $c['section'],
        'students' => $n,
        'profile_off' => $off,
        'profiles' => $profiles,
    ];
}
file_put_contents(dirname(__DIR__) . '/debug-ad624f.log', json_encode([
    'sessionId' => 'ad624f',
    'runId' => 'repro9',
    'hypothesisId' => 'Z',
    'location' => 'scratch/debug_thin_classes.php',
    'message' => 'Profile year course section inside the opened thin classes',
    'data' => $out,
    'timestamp' => (int)round(microtime(true) * 1000),
], JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND);
echo json_encode($out, JSON_PRETTY_PRINT), PHP_EOL;
