<?php
require __DIR__ . '/../system/includes/conn.php';

$student = '2025228476';
$teacher = 'p005';
$ay = '2026-2027';
$sem = '1';

$url = TECHNOPAL_API_URL . '?' . http_build_query([
    'action' => 'teacher_schedule_students',
    'token' => TECHNOPAL_API_TOKEN,
    'user_code' => $teacher,
    'ay' => $ay,
    'sem' => $sem,
]);
$raw = file_get_contents(str_replace(' ', '%20', $url)); // fallback
$ch = curl_init($url);
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_TIMEOUT => 30]);
$data = json_decode(trim(curl_exec($ch)), true);
curl_close($ch);

foreach ($data['groups'] ?? [] as $g) {
    $subj = $g['subject_description'] ?? '';
    if (stripos($subj, 'ELECTRON') === false && stripos($g['subject_code'] ?? '', 'DM') === false) {
        continue;
    }
    $codes = implode(',', $g['schedule_codes'] ?? []);
    $cnt = count($g['students'] ?? []);
    $has = false;
    foreach ($g['students'] ?? [] as $st) {
        if (strcasecmp(trim($st['user_code'] ?? ''), $student) === 0) {
            $has = true;
            break;
        }
    }
    echo "SUBJ: $subj | {$g['subject_code']} | Y{$g['year_level']} {$g['section_name']} sec={$g['section_code']} | stu=$cnt | has_student=" . ($has ? 'YES' : 'NO') . "\n";
    echo "  sched: $codes\n";
}

echo "\nAll p005 Y2 groups:\n";
foreach ($data['groups'] ?? [] as $g) {
    if ((int)($g['year_level'] ?? 0) !== 2) continue;
    $cnt = count($g['students'] ?? []);
    echo "- {$g['subject_description']} | {$g['subject_code']} | {$g['section_name']} | n=$cnt\n";
}

$c = $conn->query("SELECT schedule_json FROM classes WHERE teacher_code='p005' AND class_name LIKE '%ELECTRON%' LIMIT 1")->fetch_assoc();
echo "\nDB schedule_json electronics:\n" . ($c['schedule_json'] ?? 'none') . "\n";
