<?php
include __DIR__ . '/../system/includes/conn.php';
$logPath = dirname(__DIR__) . '/debug-ad624f.log';
function dbg($id, $message, $data) {
    global $logPath;
    file_put_contents($logPath, json_encode([
        'sessionId' => 'ad624f',
        'runId' => 'pre-fix-all',
        'hypothesisId' => $id,
        'location' => 'scratch/debug_all_teachers.php',
        'message' => $message,
        'data' => $data,
        'timestamp' => (int)round(microtime(true) * 1000),
    ], JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND);
}

$teachers = [];
$q = $conn->query("SELECT user_code, user_group, department FROM users WHERE user_group IN ('TEACHER','ADMIN') AND user_code <> '' ORDER BY user_code");
while ($q && ($row = $q->fetch_assoc())) $teachers[] = $row;

$local = [];
$cq = $conn->query("
    SELECT c.teacher_code, c.id, c.subject, c.class_name, c.section, c.year_level, c.program_code, c.school_year,
           c.schedule_json, c.is_archived, c.is_subject_only,
           (SELECT COUNT(*) FROM class_members cm JOIN users u ON u.user_code = cm.user_code
             WHERE cm.class_id = c.id AND u.user_group = 'STUDENT') AS students
    FROM classes c
    WHERE (c.is_subject_only = 0 OR c.is_subject_only IS NULL)
      AND (c.is_archived = 0 OR c.is_archived IS NULL)
");
while ($cq && ($row = $cq->fetch_assoc())) {
    $sched = json_decode($row['schedule_json'] ?? '', true);
    $local[$row['teacher_code']][] = [
        'id' => (int)$row['id'],
        'subject' => preg_replace('/\s+/', ' ', trim((string)$row['subject'])),
        'section' => trim((string)$row['section']),
        'year' => (int)$row['year_level'],
        'course' => trim((string)$row['program_code']),
        'sy' => $row['school_year'],
        'students' => (int)$row['students'],
        'section_code' => is_array($sched) ? ($sched['section_code'] ?? '') : '',
        'sched' => is_array($sched) ? ($sched['technopal_schedule_codes'] ?? []) : [],
    ];
}

$missingTrack = 0;
$byTeacher = [];
foreach ($local as $tc => $rows) {
    $noCode = 0;
    foreach ($rows as $r) if ($r['section_code'] === '' && $r['sy'] === '2026-2027') $noCode++;
    if ($noCode) $missingTrack++;
    $byTeacher[$tc] = ['classes' => count($rows), 'current_without_section_code' => $noCode];
}
dbg('A', 'Local current classes missing TechnoPal section_code', [
    'teachers_in_users' => count($teachers),
    'teachers_with_active_classes' => count($local),
    'teachers_missing_section_code' => $missingTrack,
    'sample' => array_slice($byTeacher, 0, 40, true),
]);

$ay = '2026-2027';
$sem = '1';
$compared = [];
$limit = 12;
$n = 0;
foreach ($teachers as $t) {
    if ($n >= $limit) break;
    $tc = $t['user_code'];
    $url = TECHNOPAL_API_URL . '?' . http_build_query([
        'action' => 'teacher_schedule_students',
        'token' => TECHNOPAL_API_TOKEN,
        'user_code' => $tc,
        'ay' => $ay,
        'sem' => $sem,
    ]);
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => false, CURLOPT_TIMEOUT => 25, CURLOPT_CONNECTTIMEOUT => 10]);
    $raw = curl_exec($ch);
    $err = curl_error($ch);
    $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $data = json_decode(trim((string)$raw), true);
    $groups = is_array($data['groups'] ?? null) ? $data['groups'] : [];
    if (!$groups) {
        $compared[] = ['teacher' => $tc, 'http' => $http, 'curl' => $err, 'groups' => 0, 'skipped' => true];
        continue;
    }
    $n++;
    $apiKeys = [];
    $sameLetterDifferentYear = 0;
    $letterBuckets = [];
    foreach ($groups as $g) {
        $subj = preg_replace('/\s+/', ' ', trim((string)($g['subject_code'] ?? '')));
        $course = trim((string)($g['course_code'] ?? ''));
        $sec = trim((string)($g['section_name'] ?? ''));
        $secCode = trim((string)($g['section_code'] ?? ''));
        $year = (int)($g['year_level'] ?? 0);
        $key = strtoupper($subj . '|' . $year . '|' . $course . '|' . $sec . '|' . $secCode);
        $apiKeys[$key] = [
            'subject' => $subj,
            'year' => $year,
            'course' => $course,
            'section' => $sec,
            'section_code' => $secCode,
            'students' => count($g['students'] ?? []),
        ];
        $letter = strtoupper($subj . '|' . $course . '|' . $sec);
        $letterBuckets[$letter][$year . ':' . $secCode] = true;
    }
    foreach ($letterBuckets as $bucket) {
        if (count($bucket) > 1) $sameLetterDifferentYear++;
    }
    $localRows = $local[$tc] ?? [];
    $localKeys = [];
    foreach ($localRows as $r) {
        if ($r['sy'] !== '2026-2027') continue;
        $lk = strtoupper($r['subject'] . '|' . $r['year'] . '|' . $r['course'] . '|' . $r['section'] . '|' . $r['section_code']);
        $localKeys[$lk] = $r['students'];
    }
    $missing = [];
    $countOff = [];
    foreach ($apiKeys as $k => $info) {
        if (!isset($localKeys[$k])) $missing[] = $info['subject'] . ' Y' . $info['year'] . ' ' . $info['course'] . '-' . $info['section'] . ' #' . $info['section_code'] . ' n=' . $info['students'];
    }
    $extra = [];
    foreach ($localRows as $r) {
        if ($r['sy'] !== '2026-2027') continue;
        $lk = strtoupper($r['subject'] . '|' . $r['year'] . '|' . $r['course'] . '|' . $r['section'] . '|' . $r['section_code']);
        if (!isset($apiKeys[$lk])) $extra[] = $r['subject'] . ' Y' . $r['year'] . ' ' . $r['course'] . '-' . $r['section'] . ' #' . $r['section_code'] . ' n=' . $r['students'];
    }
    $compared[] = [
        'teacher' => $tc,
        'api_groups' => count($groups),
        'api_exact_keys' => count($apiKeys),
        'local_current' => count($localKeys),
        'same_letter_split' => $sameLetterDifferentYear,
        'missing_in_db' => array_slice($missing, 0, 8),
        'missing_count' => count($missing),
        'extra_in_db' => array_slice($extra, 0, 8),
        'extra_count' => count($extra),
    ];
}
dbg('B', 'API vs local exact subject-year-course-section', ['compared' => $compared]);
echo "teachers=" . count($teachers) . " compared=$n\n";
