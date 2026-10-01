<?php
require_once __DIR__ . '/../system/includes/conn.php';

echo "=== STUDENTS BY PROGRAM AND YEAR LEVEL ===\n";
$res = $conn->query("
    SELECT program_code, year_level, section, COUNT(*) as student_count 
    FROM users 
    WHERE user_group = 'STUDENT' 
    GROUP BY program_code, year_level, section 
    ORDER BY program_code, year_level, section
");
while ($r = $res->fetch_assoc()) {
    echo "Prog: {$r['program_code']} | Year: {$r['year_level']} | Sec: {$r['section']} | Students: {$r['student_count']}\n";
}

echo "\n=== STUDENT CLASS ENROLLMENT DISTRIBUTION ===\n";
$res2 = $conn->query("
    SELECT class_count, COUNT(*) as num_students FROM (
        SELECT u.user_code, COUNT(c.id) as class_count
        FROM users u
        LEFT JOIN class_members cm ON cm.user_code = u.user_code
        LEFT JOIN classes c ON c.id = cm.class_id AND (c.is_archived = 0 OR c.is_archived IS NULL) AND (c.is_subject_only = 0 OR c.is_subject_only IS NULL)
        WHERE u.user_group = 'STUDENT'
        GROUP BY u.user_code
    ) t GROUP BY class_count ORDER BY class_count
");
while ($r = $res2->fetch_assoc()) {
    echo "Enrolled in {$r['class_count']} active classes: {$r['num_students']} students\n";
}

echo "\n=== CLASSES IN DB BY PROGRAM, YEAR LEVEL, SECTION, TEACHER ===\n";
$cRes = $conn->query("
    SELECT c.id, c.class_code, c.subject, c.class_name, c.program_code, c.year_level, c.section, c.teacher_code, c.school_year, c.is_archived, c.is_subject_only,
           (SELECT COUNT(*) FROM class_members cm JOIN users u ON u.user_code = cm.user_code WHERE cm.class_id = c.id AND u.user_group = 'STUDENT') as student_count
    FROM classes c
    ORDER BY c.is_subject_only, c.is_archived, c.program_code, c.year_level, c.section
");
while ($r = $cRes->fetch_assoc()) {
    $type = $r['is_subject_only'] ? '[CATALOG]' : ($r['is_archived'] ? '[ARCHIVED]' : '[ACTIVE]');
    echo "$type ID: {$r['id']} | Code: {$r['class_code']} | Subj: {$r['subject']} | Name: {$r['class_name']} | Prog: {$r['program_code']} | YL: {$r['year_level']} | Sec: {$r['section']} | Teacher: {$r['teacher_code']} | SY: {$r['school_year']} | Enrolled: {$r['student_count']}\n";
}
