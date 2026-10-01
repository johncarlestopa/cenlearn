<?php
require_once __DIR__ . '/../system/includes/conn.php';

$candidates = [];
for ($i = 1; $i <= 100; $i++) {
    $candidates[] = 'p' . str_pad($i, 3, '0', STR_PAD_LEFT);
}
for ($i = 500; $i <= 550; $i++) {
    $candidates[] = 'P' . $i;
}

$candidates = array_unique($candidates);
echo "Testing " . count($candidates) . " candidate teacher codes...\n";

// Batch in chunks of 30
$chunks = array_chunk($candidates, 30);
$found = [];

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
            CURLOPT_TIMEOUT => 6,
            CURLOPT_CONNECTTIMEOUT => 3,
        ]);
        curl_multi_add_handle($mh, $ch);
        $curls[$code] = $ch;
    }

    $running = null;
    do {
        curl_multi_exec($mh, $running);
        curl_multi_select($mh);
    } while ($running > 0);

    foreach ($curls as $code => $ch) {
        $raw = curl_multi_getcontent($ch);
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
        $data = json_decode($raw, true);
        if (is_array($data) && !empty($data['groups'])) {
            $totalStudents = 0;
            $courses = [];
            foreach ($data['groups'] as $g) {
                $totalStudents += count($g['students'] ?? []);
                $courses[] = $g['course_code'] ?? '';
            }
            $found[$code] = [
                'teacher_code' => $data['teacher_code'] ?? $code,
                'groups' => count($data['groups']),
                'total_students' => $totalStudents,
                'courses' => array_unique(array_filter($courses)),
                'subjects' => array_unique(array_map(function($g){ return trim($g['subject_code'] ?? ''); }, $data['groups'])),
            ];
        }
    }
    curl_multi_close($mh);
}

echo "=== ALL DISCOVERED TEACHERS WITH ACTIVE OFFERINGS IN TECHNOPAL ===\n";
foreach ($found as $code => $info) {
    echo "Teacher: $code | Groups: {$info['groups']} | Students: {$info['total_students']} | Courses: " . implode(',', $info['courses']) . " | Subjs: " . implode(', ', $info['subjects']) . "\n";
}
