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
$ch = curl_init($url);
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_TIMEOUT => 30]);
$data = json_decode(trim(curl_exec($ch)), true);
curl_close($ch);

foreach ($data['groups'] ?? [] as $g) {
    if (stripos($g['subject_description'] ?? '', 'ELECTRON') === false) continue;
    $sched = implode(',', $g['schedule_codes'] ?? []);
    echo "=== {$g['subject_description']} | Y{$g['year_level']} {$g['section_name']} sec={$g['section_code']} | $sched ===\n";
    foreach ($g['students'] ?? [] as $st) {
        $uc = $st['user_code'] ?? '';
        $mark = (strcasecmp($uc, $student) === 0) ? ' <<<' : '';
        $ln = $st['last_name'] ?? '';
        echo "  $uc $ln{$mark}\n";
    }
}

// All teachers for IS Y2 A classes missing from student
echo "\n=== Teachers with technopal classes Y2 A IS ===\n";
$q = $conn->query("
  SELECT DISTINCT c.teacher_code, c.class_name
  FROM classes c
  WHERE UPPER(c.program_code)='IS' AND c.year_level=2 AND UPPER(c.section)='A'
    AND c.schedule_json LIKE '%technopal%'
    AND (c.is_archived=0 OR c.is_archived IS NULL)
  ORDER BY c.class_name
");
while ($r = $q->fetch_assoc()) {
    $tn = $conn->real_escape_string($r['teacher_code']);
    $has = (int)$conn->query("SELECT 1 FROM class_members cm JOIN classes c ON cm.class_id=c.id WHERE cm.user_code='$student' AND c.teacher_code='$tn' AND UPPER(c.class_name)=UPPER('{$conn->real_escape_string($r['class_name'])}')")->num_rows;
    echo "{$r['class_name']} | {$r['teacher_code']} | enrolled=$has\n";
}
