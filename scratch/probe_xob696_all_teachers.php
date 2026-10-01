<?php
require __DIR__ . '/../system/includes/conn.php';

$student = '2025228476';
$ay = '2026-2027';
$sem = '1';

$teachers = [];
$q = $conn->query("
  SELECT DISTINCT c.teacher_code
  FROM classes c
  WHERE UPPER(c.program_code)='IS' AND c.year_level=2 AND UPPER(c.section)='A'
    AND c.schedule_json LIKE '%technopal%'
    AND (c.is_archived=0 OR c.is_archived IS NULL)
    AND (c.is_subject_only=0 OR c.is_subject_only IS NULL)
");
while ($r = $q->fetch_assoc()) {
    $teachers[] = $r['teacher_code'];
}

$expected = [];
foreach ($teachers as $teacher) {
    $url = TECHNOPAL_API_URL . '?' . http_build_query([
        'action' => 'teacher_schedule_students',
        'token' => TECHNOPAL_API_TOKEN,
        'user_code' => $teacher,
        'ay' => $ay,
        'sem' => $sem,
    ]);
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_TIMEOUT => 25]);
    $data = json_decode(trim(curl_exec($ch)), true);
    curl_close($ch);
    if (empty($data['ok'])) continue;

    foreach ($data['groups'] ?? [] as $g) {
        foreach ($g['students'] ?? [] as $st) {
            if (strcasecmp(trim($st['user_code'] ?? ''), $student) !== 0) continue;
            $key = ($g['subject_description'] ?? '') . '|' . ($g['subject_code'] ?? '');
            $expected[$key] = [
                'teacher' => $teacher,
                'subj' => $g['subject_description'] ?? '',
                'code' => $g['subject_code'] ?? '',
                'yl' => $g['year_level'] ?? '',
                'sec' => $g['section_name'] ?? '',
                'sec_code' => $g['section_code'] ?? '',
                'sched' => implode(',', $g['schedule_codes'] ?? []),
            ];
        }
    }
}

echo "TechnoPal groups containing $student (" . count($expected) . "):\n";
foreach ($expected as $e) {
    echo "- {$e['subj']} | {$e['code']} | teacher={$e['teacher']} | Y{$e['yl']} {$e['sec']} sec={$e['sec_code']} | {$e['sched']}\n";
}

echo "\nDB enrollments:\n";
$q = $conn->query("
  SELECT c.class_name, c.teacher_code
  FROM class_members cm JOIN classes c ON cm.class_id=c.id
  WHERE cm.user_code='$student' AND (c.is_archived=0 OR c.is_archived IS NULL) AND (c.is_subject_only=0 OR c.is_subject_only IS NULL)
  ORDER BY c.class_name
");
$db = [];
while ($r = $q->fetch_assoc()) {
    $db[] = $r['class_name'];
    echo "- {$r['class_name']} ({$r['teacher_code']})\n";
}

echo "\nMissing from DB (in API not DB):\n";
foreach ($expected as $e) {
    $found = false;
    foreach ($db as $name) {
        if (strcasecmp(trim($name), trim($e['subj'])) === 0) {
            $found = true;
            break;
        }
    }
    if (!$found) {
        echo "- {$e['subj']} teacher={$e['teacher']}\n";
    }
}
