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
    $has = false;
    foreach ($g['students'] ?? [] as $st) {
        if (strcasecmp(trim($st['user_code'] ?? ''), $student) === 0) $has = true;
    }
    if (!$has) continue;
    echo ($g['subject_description'] ?? '') . " | sched=" . implode(',', $g['schedule_codes'] ?? []) . "\n";
}

echo "\nDB p005 active classes IS y2:\n";
$q = $conn->query("SELECT id, class_name, year_level, section FROM classes WHERE teacher_code='p005' AND (is_archived=0 OR is_archived IS NULL) AND (is_subject_only=0 OR is_subject_only IS NULL) ORDER BY class_name");
while ($r = $q->fetch_assoc()) {
    $has = (int)$conn->query("SELECT 1 FROM class_members WHERE class_id={$r['id']} AND user_code='$student'")->num_rows;
    echo "{$r['class_name']} Y{$r['year_level']} {$r['section']} enrolled=$has\n";
}
