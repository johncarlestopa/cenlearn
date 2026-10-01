<?php
define('CENLEARN_SYNC_LIB_ONLY', true);
require __DIR__ . '/../system/teacher/sync_subjects.php';
require __DIR__ . '/../system/includes/conn.php';
$ay = '2026-2027'; $sem = '1';
$url = TECHNOPAL_API_URL . '?' . http_build_query([
    'action' => 'teacher_schedule_students', 'token' => TECHNOPAL_API_TOKEN,
    'user_code' => 'p005', 'ay' => $ay, 'sem' => $sem,
]);
$ch = curl_init($url);
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_TIMEOUT => 45]);
$data = json_decode(trim(curl_exec($ch)), true);
curl_close($ch);
$groups = $data['groups'] ?? [];
$sectionDict = [
    '058' => ['course_code' => 'IS', 'year_level' => 1, 'section_name' => 'A'],
    '063' => ['course_code' => 'IS', 'year_level' => 1, 'section_name' => 'B'],
    '057' => ['course_code' => 'IS', 'year_level' => 2, 'section_name' => 'A'],
    '056' => ['course_code' => 'IS', 'year_level' => 2, 'section_name' => 'B'],
];
foreach ($groups as $g) {
    $sc = trim($g['section_code'] ?? '');
    $yl = intval($g['year_level'] ?? 0);
    $stCount = count($g['students'] ?? []);
    if ($sc !== '' && $yl > 0 && $stCount > 5) {
        if (!isset($sectionDict[$sc]) || $stCount > ($sectionDict[$sc]['student_count'] ?? 0)) {
            $sectionDict[$sc] = ['course_code' => trim($g['course_code'] ?? ''), 'year_level' => $yl, 'section_name' => trim($g['section_name'] ?? ''), 'section_code' => $sc, 'student_count' => $stCount];
        }
    }
}
$aggregated = [];
foreach ($groups as $group) {
    $raw_subj_code = trim($group['subject_code'] ?? '');
    $raw_subj_name = trim($group['subject_description'] ?? '');
    $course_code = trim($group['course_code'] ?? '');
    $year_lvl = intval($group['year_level'] ?? 0);
    $sec_name = trim($group['section_name'] ?? '');
    $sec_code = trim($group['section_code'] ?? '');
    $students = $group['students'] ?? [];
    $sched_codes = $group['schedule_codes'] ?? [];
    if (empty($raw_subj_name) && empty($raw_subj_code)) continue;
    $norm_subj_code = preg_replace('/\s+/', ' ', $raw_subj_code ?: $raw_subj_name);
    $norm_subj_name = preg_replace('/\s+/', ' ', $raw_subj_name ?: $raw_subj_code);
    [$resolvedSecCode, $resolvedSecName, $resolvedYear, $resolvedCourse] = cenlearn_resolve_group_from_schedule_codes(
        $sched_codes, $sectionDict, $norm_subj_code, $course_code, $year_lvl, $sec_name, $sec_code
    );
    [$resolvedSecCode, $resolvedSecName, $resolvedYear, $resolvedCourse] = cenlearn_reconcile_technopal_group_metadata(
        $year_lvl, $sec_name, $sec_code, $resolvedSecCode, $resolvedSecName, $resolvedYear, $resolvedCourse, $course_code
    );
    $aggKey = strtoupper($norm_subj_code . '||' . $norm_subj_name . '||' . $resolvedYear . '||' . $resolvedCourse . '||' . $resolvedSecName . '||' . $resolvedSecCode);
    if (!isset($aggregated[$aggKey])) $aggregated[$aggKey] = ['n' => 0, 'sched' => []];
    $aggregated[$aggKey]['n'] += count($students);
    foreach ($sched_codes as $sc) if (!in_array($sc, $aggregated[$aggKey]['sched'])) $aggregated[$aggKey]['sched'][] = $sc;
}
foreach ($aggregated as $k => $v) {
    if (stripos($k, 'CWTS') !== false || stripos($k, 'GEC') !== false || stripos($k, 'DM') !== false) {
        echo "$k => {$v['n']} " . json_encode($v['sched']) . "\n";
    }
}
