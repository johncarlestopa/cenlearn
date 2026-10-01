<?php
require_once __DIR__ . '/../system/includes/conn.php';

$allDbStudents = [];
$res = $conn->query("SELECT user_code, program_code, year_level, section FROM users WHERE user_group='STUDENT'");
while ($r = $res->fetch_assoc()) $allDbStudents[$r['user_code']] = $r;

$teachers = [
    'p005', 'p008', 'p060', 'p079', 'p085',
    'p121', 'p191', 'p228', 'p299', 'p301',
    'p325', 'p338', 'p359', 'p389', 'p421',
    'p428', 'p435', 'p473', 'p478', 'p488',
    'p490', 'P501', 'P503', 'P504', 'P514',
    'P521', 'P522', 'P525', 'P526', 'P530',
    'P545', 'P551', 'P553', 'P561'
];

$teachers = array_unique($teachers);
echo "Testing " . count($teachers) . " teachers...\n";

$studentSchedules = []; // student_code => [ [teacher, subject_code, subject_description, course, year, section, section_code], ... ]
$teacherSubjectMap = [];

$chunks = array_chunk($teachers, 15);
foreach ($chunks as $chunk) {
    $mh = curl_multi_init();
    $curls = [];
    foreach ($chunk as $code) {
        $url = TECHNOPAL_API_URL . '?' . http_build_query([
            'action' => 'teacher_schedule_students',
            'token' => TECHNOPAL_API_TOKEN,
            'user_code' => $code,
            'ay' => '2026-2027',
            'sem' => '1',
        ]);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_CONNECTTIMEOUT => 4,
        ]);
        curl_multi_add_handle($mh, $ch);
        $curls[$code] = $ch;
    }
    $running = null;
    do { curl_multi_exec($mh, $running); curl_multi_select($mh); } while ($running > 0);

    foreach ($curls as $code => $ch) {
        $raw = curl_multi_getcontent($ch);
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
        $data = json_decode($raw, true);
        if (!is_array($data) || empty($data['groups'])) continue;

        foreach ($data['groups'] as $g) {
            $subjCode = preg_replace('/\s+/', ' ', trim($g['subject_code'] ?? ''));
            $subjDesc = preg_replace('/\s+/', ' ', trim($g['subject_description'] ?? ''));
            $course = trim($g['course_code'] ?? '');
            $year = intval($g['year_level'] ?? 0);
            $sec = trim($g['section_name'] ?? '');
            $secCode = trim($g['section_code'] ?? '');

            $teacherSubjectMap[$code][] = [
                'code' => $subjCode,
                'name' => $subjDesc,
                'course' => $course,
                'year' => $year,
                'section' => $sec,
                'section_code' => $secCode,
                'students' => count($g['students'] ?? [])
            ];

            foreach ($g['students'] ?? [] as $st) {
                $sc = trim($st['user_code'] ?? '');
                if (isset($allDbStudents[$sc])) {
                    $studentSchedules[$sc][] = [
                        'teacher' => $code,
                        'subject_code' => $subjCode,
                        'subject_name' => $subjDesc,
                        'course' => $course,
                        'year' => $year,
                        'section' => $sec,
                        'section_code' => $secCode,
                    ];
                }
            }
        }
    }
    curl_multi_close($mh);
}

echo "=== RESULTS ===\n";
echo "Total DB students: " . count($allDbStudents) . "\n";
echo "Students matched: " . count($studentSchedules) . "\n";

// Breakdown by program and year
$progYearCoverage = [];
foreach ($allDbStudents as $sc => $s) {
    $py = "{$s['program_code']} YL:{$s['year_level']}-{$s['section']}";
    $classes = count($studentSchedules[$sc] ?? []);
    if (!isset($progYearCoverage[$py])) {
        $progYearCoverage[$py] = ['total' => 0, 'min_classes' => 999, 'max_classes' => 0, 'sample_subjects' => []];
    }
    $progYearCoverage[$py]['total']++;
    if ($classes < $progYearCoverage[$py]['min_classes']) $progYearCoverage[$py]['min_classes'] = $classes;
    if ($classes > $progYearCoverage[$py]['max_classes']) $progYearCoverage[$py]['max_classes'] = $classes;

    if (empty($progYearCoverage[$py]['sample_subjects']) && !empty($studentSchedules[$sc])) {
        foreach ($studentSchedules[$sc] as $item) {
            $progYearCoverage[$py]['sample_subjects'][] = "{$item['subject_code']} ({$item['teacher']})";
        }
    }
}

foreach ($progYearCoverage as $py => $info) {
    $subjs = implode(', ', array_unique($info['sample_subjects']));
    echo "$py (Students: {$info['total']}) => Classes range: {$info['min_classes']} to {$info['max_classes']} | Subjects: $subjs\n";
}
