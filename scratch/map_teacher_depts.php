<?php
require_once __DIR__ . '/../system/includes/conn.php';
require_once __DIR__ . '/../system/includes/programs.php';

$teachers = [
    'p005', 'p008', 'p060', 'p079', 'p085',
    'p121', 'p191', 'p228', 'p299', 'p301',
    'p325', 'p338', 'p359', 'p389', 'p421',
    'p428', 'p435', 'p473', 'p478', 'p488',
    'p490', 'P501', 'P503', 'P504', 'P514',
    'P521', 'P522', 'P525', 'P526', 'P530',
    'P545', 'P551', 'P553', 'P561'
];

$teacherInfo = [];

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
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => false, CURLOPT_TIMEOUT => 8]);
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

        $courses = [];
        $subjects = [];
        foreach ($data['groups'] as $g) {
            $c = trim($g['course_code'] ?? '');
            if ($c !== '') $courses[] = $c;
            $s = trim($g['subject_code'] ?? '');
            if ($s !== '') $subjects[] = $s;
        }
        $courses = array_unique($courses);
        $depts = [];
        foreach ($courses as $c) {
            $d = get_department_for_program($c);
            if ($d !== '') $depts[] = $d;
        }
        $depts = array_unique($depts);
        $primaryDept = !empty($depts) ? $depts[0] : '';
        // If teaches IS, prioritize IS dept
        if (in_array('IS', $depts)) $primaryDept = 'IS';
        elseif (in_array('EDUC', $depts)) $primaryDept = 'EDUC';

        $teacherInfo[$code] = [
            'department' => $primaryDept,
            'all_depts' => $depts,
            'courses' => $courses,
            'subjects' => array_unique($subjects),
        ];
    }
    curl_multi_close($mh);
}

echo "=== TEACHER DEPARTMENT MAPPING ===\n";
foreach ($teacherInfo as $code => $info) {
    echo "Teacher $code => Dept: {$info['department']} (Courses: " . implode(',', $info['courses']) . ")\n";
}
