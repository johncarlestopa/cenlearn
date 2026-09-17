<?php
include __DIR__ . '/../system/includes/conn.php';

echo "=== TEACHERS IN DB ===\n";
$tq = $conn->query("SELECT id, user_code, first_name, last_name, user_group FROM users WHERE user_group IN ('TEACHER', 'ADMIN', 'SUPERADMIN')");
while ($t = $tq->fetch_assoc()) {
    $tc = $t['user_code'];
    $cq = $conn->query("SELECT COUNT(*) AS c FROM classes WHERE teacher_code = '$tc' AND (is_subject_only=0 OR is_subject_only IS NULL)");
    $cc = $cq->fetch_assoc()['c'];
    echo "Teacher: [{$t['user_code']}] {$t['first_name']} {$t['last_name']} ({$t['user_group']}) -> $cc classes\n";
}

echo "\n=== ALL CLASSES IN DB ===\n";
$cq = $conn->query("
    SELECT c.id, c.class_code, c.class_name, c.subject, c.program_code, c.year_level, c.section, c.school_year, c.teacher_code, c.is_archived, c.is_subject_only,
           COUNT(DISTINCT cm.user_code) AS student_count
    FROM classes c
    LEFT JOIN class_members cm ON cm.class_id = c.id
    GROUP BY c.id
    ORDER BY c.is_archived ASC, c.teacher_code, c.id DESC
");

while ($c = $cq->fetch_assoc()) {
    $arch = $c['is_archived'] ? 'ARCHIVED' : 'ACTIVE';
    $subjOnly = $c['is_subject_only'] ? 'CATALOG_ONLY' : 'REGULAR_CLASS';
    echo "ID: {$c['id']} | [{$c['teacher_code']}] {$c['class_name']} ({$c['subject']}) | Course: {$c['program_code']} | Y: {$c['year_level']} | Sec: {$c['section']} | SY: {$c['school_year']} | Students: {$c['student_count']} | $arch | $subjOnly\n";
}

echo "\n=== STUDENTS WITH 0 CLASSES ===\n";
$sq = $conn->query("
    SELECT u.id, u.user_code, u.first_name, u.last_name, u.program_code, u.year_level, u.section,
           COUNT(cm.class_id) AS enrolled_classes
    FROM users u
    LEFT JOIN class_members cm ON cm.user_code = u.user_code
    WHERE u.user_group = 'STUDENT'
    GROUP BY u.id
    HAVING enrolled_classes = 0
    LIMIT 20
");
$unattachedCount = 0;
while ($s = $sq->fetch_assoc()) {
    $unattachedCount++;
    echo "Student: [{$s['user_code']}] {$s['first_name']} {$s['last_name']} | Prog: {$s['program_code']} | Y: {$s['year_level']} | Sec: {$s['section']}\n";
}
echo "Sample unattached students count: $unattachedCount\n";
