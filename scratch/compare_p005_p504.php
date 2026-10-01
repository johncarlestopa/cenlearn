<?php
require __DIR__ . '/../system/includes/conn.php';

$teachers = ['p005', 'P504'];
$ay = '2026-2027';
$sem = '1';

foreach ($teachers as $teacher) {
    echo "\n========== TEACHER $teacher ==========\n";
    $tc = $conn->real_escape_string($teacher);
    $classes = $conn->query("
        SELECT c.id, c.class_name, c.class_code, c.year_level, c.section, c.program_code, c.schedule_json,
          (SELECT COUNT(*) FROM class_members cm JOIN users u ON cm.user_code=u.user_code WHERE cm.class_id=c.id AND u.user_group='STUDENT') AS stu_n
        FROM classes c
        WHERE UPPER(TRIM(c.teacher_code))=UPPER(TRIM('$tc'))
          AND (c.is_archived=0 OR c.is_archived IS NULL)
          AND (c.is_subject_only=0 OR c.is_subject_only IS NULL)
        ORDER BY c.year_level, c.section, c.class_name
    ");
    echo "DB active classes: " . ($classes ? $classes->num_rows : 0) . "\n";
    while ($c = $classes->fetch_assoc()) {
        $sj = json_decode($c['schedule_json'] ?? '', true);
        $codes = is_array($sj) ? implode(',', $sj['technopal_schedule_codes'] ?? []) : '';
        echo "  [{$c['id']}] {$c['class_name']} Y{$c['year_level']} {$c['section']} | DB_stu={$c['stu_n']} | sched=$codes\n";
    }

    $url = TECHNOPAL_API_URL . '?' . http_build_query([
        'action' => 'teacher_schedule_students',
        'token' => TECHNOPAL_API_TOKEN,
        'user_code' => $teacher,
        'ay' => $ay,
        'sem' => $sem,
    ]);
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_TIMEOUT => 45]);
    $data = json_decode(trim(curl_exec($ch)), true);
    curl_close($ch);
    if (empty($data['ok'])) {
        echo "API FAIL: " . json_encode($data) . "\n";
        continue;
    }
    $groups = $data['groups'] ?? [];
    echo "API groups: " . count($groups) . "\n";
    $apiStudents = [];
    foreach ($groups as $g) {
        $n = count($g['students'] ?? []);
        $sched = implode(',', $g['schedule_codes'] ?? []);
        echo "  - {$g['subject_description']} Y{$g['year_level']} {$g['section_name']} sec={$g['section_code']} | API_stu=$n | $sched\n";
        foreach ($g['students'] ?? [] as $st) {
            $uc = trim($st['user_code'] ?? '');
            if ($uc !== '') $apiStudents[$uc] = true;
        }
    }
    echo "Unique students in API (all groups): " . count($apiStudents) . "\n";

    $dbStudents = [];
    $dq = $conn->query("
        SELECT DISTINCT cm.user_code
        FROM class_members cm
        JOIN classes c ON cm.class_id=c.id
        JOIN users u ON cm.user_code=u.user_code
        WHERE UPPER(TRIM(c.teacher_code))=UPPER(TRIM('$tc'))
          AND u.user_group='STUDENT'
          AND (c.is_archived=0 OR c.is_archived IS NULL)
          AND (c.is_subject_only=0 OR c.is_subject_only IS NULL)
    ");
    while ($r = $dq->fetch_assoc()) $dbStudents[$r['user_code']] = true;
    echo "Unique students in DB (any class): " . count($dbStudents) . "\n";
}
