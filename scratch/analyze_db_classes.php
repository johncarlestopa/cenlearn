<?php
require_once __DIR__ . '/../system/includes/conn.php';

echo "=== DATABASE STATS ===\n";
// Total users by group
$res = $conn->query("SELECT user_group, COUNT(*) as cnt FROM users GROUP BY user_group");
while ($r = $res->fetch_assoc()) {
    echo "User group {$r['user_group']}: {$r['cnt']}\n";
}

// Total classes
$cRes = $conn->query("SELECT is_subject_only, is_archived, school_year, COUNT(*) as cnt FROM classes GROUP BY is_subject_only, is_archived, school_year");
echo "\n=== CLASSES SUMMARY ===\n";
while ($r = $cRes->fetch_assoc()) {
    echo "SubjectOnly: {$r['is_subject_only']}, Archived: {$r['is_archived']}, SY: {$r['school_year']} => {$r['cnt']}\n";
}

// Students with classes vs without classes
$stuWithClasses = $conn->query("
    SELECT COUNT(DISTINCT u.user_code) as cnt 
    FROM users u 
    JOIN class_members cm ON u.user_code = cm.user_code 
    JOIN classes c ON cm.class_id = c.id 
    WHERE u.user_group = 'STUDENT' AND (c.is_archived = 0 OR c.is_archived IS NULL) AND (c.is_subject_only = 0 OR c.is_subject_only IS NULL)
")->fetch_assoc()['cnt'];

$totalStudents = $conn->query("SELECT COUNT(*) as cnt FROM users WHERE user_group = 'STUDENT'")->fetch_assoc()['cnt'];

echo "\n=== STUDENT ENROLLMENT ===\n";
echo "Total students: $totalStudents\n";
echo "Students in active classes: $stuWithClasses\n";
echo "Students WITHOUT active classes: " . ($totalStudents - $stuWithClasses) . "\n";

// Sample of students without classes
echo "\nSample students without classes:\n";
$noClassQ = $conn->query("
    SELECT u.user_code, u.first_name, u.last_name, u.year_level, u.section, u.program_code, u.department
    FROM users u
    WHERE u.user_group = 'STUDENT'
      AND NOT EXISTS (
          SELECT 1 FROM class_members cm 
          JOIN classes c ON cm.class_id = c.id 
          WHERE cm.user_code = u.user_code 
            AND (c.is_archived = 0 OR c.is_archived IS NULL) 
            AND (c.is_subject_only = 0 OR c.is_subject_only IS NULL)
      )
    LIMIT 15
");
while ($r = $noClassQ->fetch_assoc()) {
    echo "{$r['user_code']} | {$r['first_name']} {$r['last_name']} | YL: {$r['year_level']} | Sec: {$r['section']} | Prog: {$r['program_code']} | Dept: {$r['department']}\n";
}

// Sample of students WITH classes
echo "\nSample students WITH classes:\n";
$withClassQ = $conn->query("
    SELECT u.user_code, u.first_name, u.last_name, u.year_level, u.section, u.program_code, COUNT(c.id) as class_count
    FROM users u
    JOIN class_members cm ON cm.user_code = u.user_code
    JOIN classes c ON c.id = cm.class_id AND (c.is_archived = 0 OR c.is_archived IS NULL) AND (c.is_subject_only = 0 OR c.is_subject_only IS NULL)
    WHERE u.user_group = 'STUDENT'
    GROUP BY u.user_code
    LIMIT 10
");
while ($r = $withClassQ->fetch_assoc()) {
    echo "{$r['user_code']} | {$r['first_name']} {$r['last_name']} | YL: {$r['year_level']} | Sec: {$r['section']} | Prog: {$r['program_code']} | Classes: {$r['class_count']}\n";
}

// Sample teachers
echo "\n=== TEACHERS SUMMARY ===\n";
$tQ = $conn->query("
    SELECT u.user_code, u.first_name, u.last_name, u.department,
           (SELECT COUNT(*) FROM classes c WHERE c.teacher_code = u.user_code AND (c.is_subject_only = 0 OR c.is_subject_only IS NULL) AND (c.is_archived = 0 OR c.is_archived IS NULL)) as active_classes
    FROM users u
    WHERE u.user_group IN ('TEACHER', 'ADMIN')
");
while ($r = $tQ->fetch_assoc()) {
    echo "Teacher {$r['user_code']} | {$r['first_name']} {$r['last_name']} | Dept: {$r['department']} | Active Classes: {$r['active_classes']}\n";
}
