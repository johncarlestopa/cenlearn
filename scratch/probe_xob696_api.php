<?php
require __DIR__ . '/../system/includes/conn.php';

$student = '2025228476';
$teacher = 'p005';
$ay = '2026-2027';
$sem = '1';

function tp($params) {
    $url = TECHNOPAL_API_URL . '?' . http_build_query(array_merge([
        'token' => TECHNOPAL_API_TOKEN,
    ], $params));
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_TIMEOUT => 25,
    ]);
    $raw = curl_exec($ch);
    curl_close($ch);
    return json_decode(trim((string)$raw), true);
}

echo "=== student_schedule for $student ===\n";
$data = tp(['action' => 'student_schedule', 'user_code' => $student, 'ay' => $ay, 'sem' => $sem]);
if (empty($data['ok'])) {
    print_r($data);
} else {
    $items = $data['schedule'] ?? $data['subjects'] ?? $data['data'] ?? [];
    if (is_array($items)) {
        $i = 0;
        foreach ($items as $row) {
            $i++;
            if (is_string($row)) {
                echo "$i. $row\n";
                continue;
            }
            $name = $row['subject_description'] ?? $row['subject'] ?? $row['class_name'] ?? json_encode($row);
            $code = $row['subject_code'] ?? $row['schedule_code'] ?? '';
            $fac = $row['teacher_code'] ?? $row['faculty_code'] ?? '';
            echo "$i. $name | $code | teacher=$fac\n";
        }
        echo "Count: $i\n";
    } else {
        echo json_encode($data, JSON_PRETTY_PRINT) . "\n";
    }
}

echo "\n=== p005 groups containing $student ===\n";
$data = tp(['action' => 'teacher_schedule_students', 'user_code' => $teacher, 'ay' => $ay, 'sem' => $sem]);
if (empty($data['ok'])) {
    print_r($data);
    exit;
}
$found = [];
foreach ($data['groups'] ?? [] as $g) {
    foreach ($g['students'] ?? [] as $st) {
        if (strcasecmp(trim($st['user_code'] ?? ''), $student) === 0) {
            $found[] = $g;
            break;
        }
    }
}
echo "Found in " . count($found) . " groups:\n";
foreach ($found as $g) {
    echo "- " . ($g['subject_description'] ?? '') . " | " . ($g['subject_code'] ?? '') .
         " | Y" . ($g['year_level'] ?? '') . " " . ($g['section_name'] ?? '') .
         " sec_code=" . ($g['section_code'] ?? '') . "\n";
    echo "  sched: " . implode(', ', $g['schedule_codes'] ?? []) . "\n";
}

echo "\n=== p005 IS Y2 A classes in DB ===\n";
$q = $conn->query("
  SELECT id, class_name, class_code, year_level, section, program_code,
    (SELECT COUNT(*) FROM class_members cm WHERE cm.class_id=c.id AND cm.user_code='$student') AS has_stu
  FROM classes c
  WHERE teacher_code='p005' AND year_level=2 AND UPPER(section)='A'
    AND (is_archived=0 OR is_archived IS NULL) AND (is_subject_only=0 OR is_subject_only IS NULL)
  ORDER BY class_name
");
while ($r = $q->fetch_assoc()) {
    echo "{$r['class_name']} | {$r['class_code']} | enrolled={$r['has_stu']}\n";
}
