<?php
require_once __DIR__ . '/../system/includes/conn.php';

echo "=== STUDENT ACTIVE CLASSES VERIFICATION ===\n";

$studentsQ = $conn->query("
    SELECT u.user_code, u.first_name, u.last_name, u.program_code, u.year_level, u.section,
           COUNT(c.id) as active_class_count
    FROM users u
    LEFT JOIN class_members cm ON cm.user_code = u.user_code
    LEFT JOIN classes c ON c.id = cm.class_id AND (c.is_archived = 0 OR c.is_archived IS NULL) AND (c.is_subject_only = 0 OR c.is_subject_only IS NULL)
    WHERE u.user_group = 'STUDENT'
    GROUP BY u.user_code
");

$zeroClasses = [];
$classDist = [];
$totalStudents = 0;

while ($s = $studentsQ->fetch_assoc()) {
    $totalStudents++;
    $cnt = (int)$s['active_class_count'];
    $classDist[$cnt] = ($classDist[$cnt] ?? 0) + 1;
    if ($cnt === 0) {
        $zeroClasses[] = "{$s['user_code']} ({$s['first_name']} {$s['last_name']}, {$s['program_code']} {$s['year_level']}-{$s['section']})";
    }
}

ksort($classDist);
echo "Total students: $totalStudents\n";
echo "Class count distribution:\n";
foreach ($classDist as $classes => $students) {
    echo "  $classes active classes: $students students\n";
}

if (!empty($zeroClasses)) {
    echo "\nStudents with 0 active classes (" . count($zeroClasses) . "):\n";
    foreach ($zeroClasses as $zc) echo "  - $zc\n";
} else {
    echo "\nALL STUDENTS HAVE ACTIVE CLASSES!\n";
}

echo "\n=== CLASSES SUMMARY ===\n";
$classesSummary = $conn->query("
    SELECT is_subject_only, is_archived, school_year, COUNT(*) as cnt 
    FROM classes 
    GROUP BY is_subject_only, is_archived, school_year
");
while ($cs = $classesSummary->fetch_assoc()) {
    $t = $cs['is_subject_only'] ? 'Catalog' : ($cs['is_archived'] ? 'Archived' : 'Active');
    echo "$t (SY: {$cs['school_year']}): {$cs['cnt']} classes\n";
}

echo "\n=== TEACHER ACTIVE OFFERINGS IN DB ===\n";
$tSummary = $conn->query("
    SELECT c.teacher_code, u.first_name, u.last_name, u.department, COUNT(c.id) as active_classes,
           (SELECT COUNT(DISTINCT cm.user_code) FROM class_members cm JOIN users su ON su.user_code = cm.user_code WHERE cm.class_id IN (SELECT id FROM classes WHERE teacher_code = c.teacher_code AND (is_archived = 0 OR is_archived IS NULL) AND (is_subject_only = 0 OR is_subject_only IS NULL)) AND su.user_group = 'STUDENT') as total_students
    FROM classes c
    LEFT JOIN users u ON u.user_code = c.teacher_code
    WHERE (c.is_archived = 0 OR c.is_archived IS NULL) AND (c.is_subject_only = 0 OR c.is_subject_only IS NULL)
    GROUP BY c.teacher_code
    ORDER BY u.department, c.teacher_code
");
while ($ts = $tSummary->fetch_assoc()) {
    echo "Teacher: {$ts['teacher_code']} ({$ts['first_name']} {$ts['last_name']}, Dept: {$ts['department']}) => {$ts['active_classes']} active classes | {$ts['total_students']} unique students\n";
}
