<?php
include __DIR__ . '/../system/includes/conn.php';
$out = [];
foreach ([13, 15] as $id) {
    $c = $conn->query("SELECT id, class_name, subject, program_code, year_level, section, schedule_room, schedule_json FROM classes WHERE id=$id")->fetch_assoc();
    $sched = json_decode($c['schedule_json'] ?? '', true);
    $mem = $conn->query("
        SELECT u.user_code, u.user_group, u.year_level, u.program_code, u.section
        FROM class_members cm
        JOIN users u ON u.user_code = cm.user_code
        WHERE cm.class_id = $id
    ");
    $students = 0;
    $others = 0;
    $profileOff = 0;
    $off = [];
    while ($r = $mem->fetch_assoc()) {
        if (strtoupper((string)$r['user_group']) !== 'STUDENT') {
            $others++;
            continue;
        }
        $students++;
        $yearOk = (string)$r['year_level'] === (string)$c['year_level'];
        $secOk = strcasecmp((string)$r['section'], (string)$c['section']) === 0;
        $course = $r['program_code'];
        $courseOk = strcasecmp((string)$course, (string)$c['program_code']) === 0;
        if (!$yearOk || !$secOk || !$courseOk) {
            $profileOff++;
            if (count($off) < 8) {
                $off[] = [
                    'year' => $r['year_level'],
                    'course' => $course,
                    'section' => $r['section'],
                ];
            }
        }
    }
    $out[] = [
        'id' => $id,
        'subject' => $c['subject'],
        'name' => $c['class_name'],
        'year' => $c['year_level'],
        'course' => $c['program_code'],
        'section' => $c['section'],
        'schedule_room' => $c['schedule_room'],
        'schedule_codes' => $sched['technopal_schedule_codes'] ?? [],
        'students' => $students,
        'non_students' => $others,
        'profile_mismatch' => $profileOff,
        'mismatch_sample' => $off,
    ];
}
file_put_contents(dirname(__DIR__) . '/debug-ad624f.log', json_encode([
    'sessionId' => 'ad624f',
    'runId' => 'repro8',
    'hypothesisId' => 'X',
    'location' => 'scratch/debug_opened_classes.php',
    'message' => 'Students inside the two opened classes',
    'data' => $out,
    'timestamp' => (int)round(microtime(true) * 1000),
], JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND);
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), PHP_EOL;
