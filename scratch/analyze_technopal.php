<?php
include __DIR__ . '/../system/includes/conn.php';

$apiUrl = TECHNOPAL_API_URL . '?' . http_build_query([
    'action'    => 'teacher_schedule_students',
    'token'     => TECHNOPAL_API_TOKEN,
    'user_code' => 'p005',
    'ay'        => '2026-2027',
    'sem'       => '1',
]);

$ch = curl_init($apiUrl);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_SSL_VERIFYPEER => false,
    CURLOPT_SSL_VERIFYHOST => false,
    CURLOPT_TIMEOUT        => 15,
]);
$res = curl_exec($ch);
curl_close($ch);

$data = json_decode($res, true);
echo "API OK: " . (!empty($data['ok']) ? 'yes' : 'no') . "\n";
echo "Total Groups: " . count($data['groups'] ?? []) . "\n\n";

if (!empty($data['groups'])) {
    foreach ($data['groups'] as $i => $g) {
        $stCount = count($g['students'] ?? []);
        echo "Group #$i: \n";
        echo "  subject_code: " . ($g['subject_code'] ?? 'NULL') . "\n";
        echo "  subject_description: " . ($g['subject_description'] ?? 'NULL') . "\n";
        echo "  course_code: " . ($g['course_code'] ?? 'NULL') . "\n";
        echo "  year_level: " . ($g['year_level'] ?? 'NULL') . "\n";
        echo "  section_name: " . ($g['section_name'] ?? 'NULL') . "\n";
        echo "  schedule_codes: " . json_encode($g['schedule_codes'] ?? []) . "\n";
        echo "  total_students: " . $stCount . "\n";
        if ($stCount > 0) {
            $sample = $g['students'][0];
            echo "  sample_student: " . json_encode($sample) . "\n";
        }
        echo "------------------------------------\n";
    }
}
