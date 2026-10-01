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

$mismatches = [];

foreach ($teachers as $tc) {
    $url = TECHNOPAL_API_URL . '?' . http_build_query([
        'action' => 'teacher_schedule_students',
        'token' => TECHNOPAL_API_TOKEN,
        'user_code' => $tc,
        'ay' => '2026-2027',
        'sem' => '1',
    ]);
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => false, CURLOPT_TIMEOUT => 6]);
    $raw = curl_exec($ch);
    curl_close($ch);
    $data = json_decode($raw, true);
    if (!is_array($data) || empty($data['groups'])) continue;

    foreach ($data['groups'] as $g) {
        $groupYear = intval($g['year_level'] ?? 0);
        $subj = trim($g['subject_code'] ?? '');
        foreach ($g['students'] ?? [] as $st) {
            $sc = trim($st['user_code'] ?? '');
            if (isset($allDbStudents[$sc])) {
                $stuYear = intval($allDbStudents[$sc]['year_level'] ?? 0);
                if ($stuYear > 0 && $groupYear > 0 && $groupYear < $stuYear) {
                    $mismatches[] = [
                        'student' => $sc,
                        'student_year' => $stuYear,
                        'group_year' => $groupYear,
                        'teacher' => $tc,
                        'subject' => $subj,
                        'section_code' => $g['section_code'] ?? '',
                    ];
                }
            }
        }
    }
}

echo "Total student enrollments where group year_level < student year_level: " . count($mismatches) . "\n";
if (!empty($mismatches)) {
    echo "Sample:\n";
    print_r(array_slice($mismatches, 0, 10));
}
