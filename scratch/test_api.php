<?php
define('TECHNOPAL_API_URL', 'https://s1.bagocitycollege.com/bccweb/api/index.php');
define('TECHNOPAL_API_TOKEN', 'eyJ1YyI6IlRDLVRFU1QiLCJ1biI6InRlc3R0ZWFjaGVyIiwiZm4iOiJUZXN0IiwibG4iOiJUZWFjaGVyIn0.NbmQf-y3hQ8zalOtplUEKW3e2TjSFxNaGBiv_aZVKzI');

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
    CURLOPT_TIMEOUT        => 10,
]);

$res = curl_exec($ch);
$err = curl_error($ch);
curl_close($ch);

if ($err) {
    echo "cURL error: $err\n";
} else {
    $data = json_decode($res, true);
    if (!$data) {
        echo "Raw: " . substr($res, 0, 500) . "\n";
    } else {
        echo "OK: " . (!empty($data['ok']) ? 'yes' : 'no') . "\n";
        if (!empty($data['groups'])) {
            foreach (array_slice($data['groups'], 0, 10) as $g) {
                echo "subject_code: '" . ($g['subject_code'] ?? '') . "' | subject_description: '" . ($g['subject_description'] ?? '') . "' | course_code: '" . ($g['course_code'] ?? '') . "' | section: '" . ($g['section_name'] ?? '') . "'\n";
                if (!empty($g['schedule_codes'])) {
                    echo "  schedule_codes: " . json_encode($g['schedule_codes']) . "\n";
                }
            }
        } else {
            echo "Groups empty. Error: " . ($data['error'] ?? 'none') . "\n";
            echo json_encode($data, JSON_PRETTY_PRINT);
        }
    }
}
