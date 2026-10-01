<?php
require_once __DIR__ . '/../system/includes/conn.php';

echo "=== CHECKING RAW GROUPS FROM TECHNOPAL FOR EXISTING TEACHERS ===\n";
$teachers = ['p005', 'p008', 'P504'];
foreach ($teachers as $tc) {
    $url = TECHNOPAL_API_URL . '?' . http_build_query([
        'action' => 'teacher_schedule_students',
        'token' => TECHNOPAL_API_TOKEN,
        'user_code' => $tc,
        'ay' => '2026-2027',
        'sem' => '1',
    ]);
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => false, CURLOPT_TIMEOUT => 20]);
    $raw = curl_exec($ch);
    curl_close($ch);
    $data = json_decode($raw, true);
    $groups = $data['groups'] ?? [];
    echo "\n--- Teacher: $tc (Total groups in API: " . count($groups) . ") ---\n";
    foreach ($groups as $i => $g) {
        $stCount = count($g['students'] ?? []);
        $scheds = implode(',', $g['schedule_codes'] ?? []);
        echo "Group #$i: Subj: [{$g['subject_code']}] {$g['subject_description']} | Course: {$g['course_code']} | YL: {$g['year_level']} | Sec: {$g['section_name']} | SecCode: {$g['section_code']} | SchedCodes: [$scheds] | Students: $stCount\n";
    }
}
