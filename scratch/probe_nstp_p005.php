<?php
require __DIR__ . '/../system/includes/conn.php';
$student = '2025228476';
$url = TECHNOPAL_API_URL . '?' . http_build_query([
    'action' => 'teacher_schedule_students',
    'token' => TECHNOPAL_API_TOKEN,
    'user_code' => 'p005',
    'ay' => '2026-2027',
    'sem' => '1',
]);
$ch = curl_init($url);
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_TIMEOUT => 30]);
$data = json_decode(trim(curl_exec($ch)), true);
curl_close($ch);
foreach ($data['groups'] ?? [] as $g) {
    if (stripos($g['subject_description'] ?? '', 'NSTP') === false && stripos($g['subject_description'] ?? '', 'CWTS') === false) continue;
    $has = false;
    foreach ($g['students'] ?? [] as $st) {
        if (strcasecmp(trim($st['user_code'] ?? ''), $student) === 0) $has = true;
    }
    echo ($g['subject_description'] ?? '') . " Y{$g['year_level']} {$g['section_name']} sec={$g['section_code']} | " . implode(',', $g['schedule_codes'] ?? []) . " | n=" . count($g['students'] ?? []) . " | student=" . ($has ? 'YES' : 'no') . "\n";
}

$q = $conn->query("SELECT id, class_name, year_level, section, schedule_json FROM classes WHERE teacher_code='p005' AND (class_name LIKE '%CWTS%' OR class_name LIKE '%NSTP%') AND (is_archived=0 OR is_archived IS NULL)");
while ($r = $q->fetch_assoc()) {
    echo "DB: {$r['class_name']} Y{$r['year_level']} {$r['section']} {$r['schedule_json']}\n";
}
