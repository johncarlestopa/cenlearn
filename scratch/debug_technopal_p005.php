<?php
include __DIR__ . '/../system/includes/conn.php';

$logPath = dirname(__DIR__) . '/debug-ad624f.log';
function dbg($hypothesis, $location, $message, $data) {
    global $logPath;
    $line = json_encode([
        'sessionId' => 'ad624f',
        'runId' => 'pre-fix',
        'hypothesisId' => $hypothesis,
        'location' => $location,
        'message' => $message,
        'data' => $data,
        'timestamp' => (int)round(microtime(true) * 1000),
    ], JSON_UNESCAPED_UNICODE);
    file_put_contents($logPath, $line . PHP_EOL, FILE_APPEND);
}

$ay = ((int)date('n') >= 8) ? date('Y') . '-' . ((int)date('Y') + 1) : ((int)date('Y') - 1) . '-' . date('Y');
$teacher = 'p005';

$dbClasses = [];
$q = $conn->query("SELECT id, class_code, class_name, subject, section, year_level, program_code, school_year, is_archived, is_subject_only, schedule_json, schedule_room FROM classes WHERE teacher_code = 'p005' ORDER BY is_archived, class_code");
while ($q && ($row = $q->fetch_assoc())) {
    $members = 0;
    $mq = $conn->query("SELECT COUNT(*) c FROM class_members cm JOIN users u ON u.user_code = cm.user_code WHERE cm.class_id = " . (int)$row['id'] . " AND u.user_group = 'STUDENT'");
    if ($mq && ($mr = $mq->fetch_assoc())) $members = (int)$mr['c'];
    $row['student_members'] = $members;
    $row['schedule_json'] = $row['schedule_json'] ? json_decode($row['schedule_json'], true) : null;
    $dbClasses[] = $row;
}
dbg('A', 'scratch/debug_technopal_p005.php:db', 'Local classes for p005', [
    'ay_assumed' => $ay,
    'count' => count($dbClasses),
    'classes' => array_map(function ($c) {
        return [
            'id' => $c['id'],
            'code' => $c['class_code'],
            'name' => $c['class_name'],
            'subject' => $c['subject'],
            'section' => $c['section'],
            'year' => $c['year_level'],
            'program' => $c['program_code'],
            'sy' => $c['school_year'],
            'archived' => $c['is_archived'],
            'catalog' => $c['is_subject_only'],
            'students' => $c['student_members'],
            'sched' => $c['schedule_json'],
            'room' => $c['schedule_room'],
        ];
    }, $dbClasses),
]);

$vtf = null;
foreach ($dbClasses as $c) {
    if (strcasecmp($c['class_code'], 'VTF620') === 0 || stripos((string)$c['section'], 'VTF') !== false || stripos((string)$c['class_name'], 'VTF620') !== false) {
        $vtf = $c;
        break;
    }
}
$vtfStudents = [];
if ($vtf) {
    $sq = $conn->query("SELECT u.user_code, u.first_name, u.last_name, u.section, u.year_level, u.program_code FROM class_members cm JOIN users u ON u.user_code = cm.user_code WHERE cm.class_id = " . (int)$vtf['id'] . " AND u.user_group = 'STUDENT' ORDER BY u.last_name");
    while ($sq && ($sr = $sq->fetch_assoc())) $vtfStudents[] = $sr;
}
dbg('C', 'scratch/debug_technopal_p005.php:vtf', 'VTF620 local roster', [
    'found' => (bool)$vtf,
    'class' => $vtf ? ['id' => $vtf['id'], 'code' => $vtf['class_code'], 'name' => $vtf['class_name'], 'subject' => $vtf['subject'], 'section' => $vtf['section'], 'program' => $vtf['program_code'], 'year' => $vtf['year_level'], 'sy' => $vtf['school_year'], 'sched' => $vtf['schedule_json']] : null,
    'student_count' => count($vtfStudents),
    'students' => array_map(function ($s) {
        return $s['user_code'] . '|' . $s['section'] . '|' . $s['year_level'] . '|' . $s['program_code'];
    }, $vtfStudents),
]);

function fetch_tp($ay, $sem, $teacher) {
    $url = TECHNOPAL_API_URL . '?' . http_build_query([
        'action' => 'teacher_schedule_students',
        'token' => TECHNOPAL_API_TOKEN,
        'user_code' => $teacher,
        'ay' => $ay,
        'sem' => $sem,
    ]);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_CONNECTTIMEOUT => 8,
    ]);
    $raw = curl_exec($ch);
    $err = curl_error($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $data = json_decode(trim((string)$raw), true);
    return [$code, $err, is_array($data) ? $data : null, strlen((string)$raw)];
}

$attempts = [];
foreach (['2025-2026', '2026-2027', $ay] as $tryAy) {
    foreach (['1', '2'] as $sem) {
        [$code, $err, $data, $len] = fetch_tp($tryAy, $sem, $teacher);
        $groups = is_array($data) ? ($data['groups'] ?? []) : [];
        $keys = [];
        if (!empty($groups[0]) && is_array($groups[0])) $keys = array_keys($groups[0]);
        $summary = [];
        foreach ($groups as $g) {
            $summary[] = [
                'subject' => trim(($g['subject_code'] ?? '') . ' ' . ($g['subject_description'] ?? '')),
                'course' => $g['course_code'] ?? '',
                'year' => $g['year_level'] ?? '',
                'section' => $g['section_name'] ?? '',
                'students' => is_array($g['students'] ?? null) ? count($g['students']) : 0,
                'schedule_codes' => $g['schedule_codes'] ?? null,
                'schedule' => $g['schedule'] ?? ($g['schedules'] ?? ($g['schedule_text'] ?? null)),
                'room' => $g['room'] ?? ($g['schedule_room'] ?? null),
                'day' => $g['day'] ?? ($g['days'] ?? null),
                'time' => $g['time'] ?? ($g['time_start'] ?? null),
            ];
        }
        $attempts[] = [
            'ay' => $tryAy,
            'sem' => $sem,
            'http' => $code,
            'curl' => $err,
            'ok' => is_array($data) ? ($data['ok'] ?? null) : null,
            'error' => is_array($data) ? ($data['error'] ?? null) : null,
            'bytes' => $len,
            'group_count' => count($groups),
            'sample_keys' => $keys,
            'groups' => $summary,
        ];
    }
}
dbg('B', 'scratch/debug_technopal_p005.php:api', 'TechnoPal groups for p005', ['attempts' => $attempts]);

echo "logged\n";
