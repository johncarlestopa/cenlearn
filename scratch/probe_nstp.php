<?php
require __DIR__ . '/../system/includes/conn.php';
$student = '2025228476';
$teachers = ['p005','P501','P504','P530','p085','p490'];
foreach ($teachers as $teacher) {
    $url = TECHNOPAL_API_URL . '?' . http_build_query([
        'action' => 'teacher_schedule_students',
        'token' => TECHNOPAL_API_TOKEN,
        'user_code' => $teacher,
        'ay' => '2026-2027',
        'sem' => '1',
    ]);
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_TIMEOUT => 25]);
    $data = json_decode(trim(curl_exec($ch)), true);
    curl_close($ch);
    foreach ($data['groups'] ?? [] as $g) {
        $has = false;
        foreach ($g['students'] ?? [] as $st) {
            if (strcasecmp(trim($st['user_code'] ?? ''), $student) === 0) $has = true;
        }
        if (!$has) continue;
        $subj = $g['subject_description'] ?? '';
        if (stripos($subj, 'NSTP') !== false || stripos($subj, 'CWTS') !== false || stripos($subj, 'PE') !== false) {
            echo "$teacher: $subj\n";
        }
    }
}
