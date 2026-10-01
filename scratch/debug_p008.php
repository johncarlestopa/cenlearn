<?php
include __DIR__ . '/../system/includes/conn.php';
$logPath = dirname(__DIR__) . '/debug-ad624f.log';
function dbg($id, $message, $data) {
    global $logPath;
    file_put_contents($logPath, json_encode([
        'sessionId' => 'ad624f',
        'runId' => 'pre-fix-all',
        'hypothesisId' => $id,
        'location' => 'scratch/debug_p008.php',
        'message' => $message,
        'data' => $data,
        'timestamp' => (int)round(microtime(true) * 1000),
    ], JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND);
}

function apiGroups($tc) {
    $url = TECHNOPAL_API_URL . '?' . http_build_query([
        'action' => 'teacher_schedule_students',
        'token' => TECHNOPAL_API_TOKEN,
        'user_code' => $tc,
        'ay' => '2026-2027',
        'sem' => '1',
    ]);
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => false, CURLOPT_TIMEOUT => 25, CURLOPT_CONNECTTIMEOUT => 10]);
    $raw = curl_exec($ch);
    curl_close($ch);
    $data = json_decode(trim((string)$raw), true);
    return is_array($data['groups'] ?? null) ? $data['groups'] : [];
}

$tc = 'p008';
$groups = apiGroups($tc);
$api = [];
foreach ($groups as $g) {
    $subj = preg_replace('/\s+/', ' ', trim($g['subject_code'] ?? ''));
    $ids = [];
    foreach ($g['students'] ?? [] as $st) $ids[] = $st['user_code'];
    sort($ids);
    $api[] = [
        'subject' => $subj,
        'name' => preg_replace('/\s+/', ' ', trim($g['subject_description'] ?? '')),
        'year' => (int)($g['year_level'] ?? 0),
        'course' => trim($g['course_code'] ?? ''),
        'section' => trim($g['section_name'] ?? ''),
        'section_code' => trim($g['section_code'] ?? ''),
        'students' => $ids,
    ];
}

$local = [];
$esc = $conn->real_escape_string($tc);
$q = $conn->query("SELECT id, class_code, subject, class_name, section, year_level, program_code, school_year, schedule_json, is_subject_only FROM classes WHERE teacher_code='$esc' AND (is_archived=0 OR is_archived IS NULL)");
while ($q && ($row = $q->fetch_assoc())) {
    $ids = [];
    $id = (int)$row['id'];
    $mq = $conn->query("SELECT cm.user_code FROM class_members cm JOIN users u ON u.user_code=cm.user_code WHERE cm.class_id=$id AND u.user_group='STUDENT'");
    while ($mq && ($m = $mq->fetch_assoc())) $ids[] = $m['user_code'];
    sort($ids);
    $local[] = [
        'id' => $id,
        'code' => $row['class_code'],
        'subject' => preg_replace('/\s+/', ' ', trim($row['subject'] ?? '')),
        'name' => $row['class_name'],
        'year' => (int)$row['year_level'],
        'course' => trim($row['program_code'] ?? ''),
        'section' => trim($row['section'] ?? ''),
        'sy' => $row['school_year'],
        'catalog' => (int)$row['is_subject_only'],
        'sched' => $row['schedule_json'],
        'students' => $ids,
    ];
}

$diffs = [];
foreach ($api as $g) {
    $match = null;
    foreach ($local as $c) {
        if ($c['catalog']) continue;
        if (strcasecmp($c['subject'], $g['subject']) === 0 && (int)$c['year'] === $g['year'] && strcasecmp($c['course'], $g['course']) === 0 && strcasecmp($c['section'], $g['section']) === 0) {
            $match = $c;
            break;
        }
    }
    if (!$match) {
        $diffs[] = ['type' => 'missing_class', 'subject' => $g['subject'], 'year' => $g['year'], 'course' => $g['course'], 'section' => $g['section'], 'n' => count($g['students'])];
        continue;
    }
    $missingStudents = array_values(array_diff($g['students'], $match['students']));
    $extraStudents = array_values(array_diff($match['students'], $g['students']));
    if ($missingStudents || $extraStudents || $match['sched'] === null || strpos((string)$match['sched'], 'section_code') === false) {
        $diffs[] = [
            'type' => 'roster_or_track',
            'class_id' => $match['id'],
            'subject' => $g['subject'],
            'year' => $g['year'],
            'course' => $g['course'],
            'section' => $g['section'],
            'section_code' => $g['section_code'],
            'missing_students' => count($missingStudents),
            'extra_students' => count($extraStudents),
            'has_section_code' => strpos((string)$match['sched'], 'section_code') !== false,
        ];
    }
}
$apiKeys = [];
foreach ($api as $g) $apiKeys[strtoupper($g['subject'].'|'.$g['year'].'|'.$g['course'].'|'.$g['section'])] = true;
$leftover = [];
foreach ($local as $c) {
    if ($c['catalog'] || $c['sy'] !== '2026-2027') continue;
    $k = strtoupper($c['subject'].'|'.$c['year'].'|'.$c['course'].'|'.$c['section']);
    if (!isset($apiKeys[$k])) $leftover[] = ['id' => $c['id'], 'code' => $c['code'], 'subject' => $c['subject'], 'year' => $c['year'], 'course' => $c['course'], 'section' => $c['section'], 'students' => count($c['students'])];
}
dbg('C', 'p008 roster versus TechnoPal', ['api' => count($api), 'diffs' => $diffs, 'leftover_current_classes' => $leftover]);
echo "diffs=" . count($diffs) . " leftover=" . count($leftover) . "\n";
