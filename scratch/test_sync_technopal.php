<?php
if (session_status() === PHP_SESSION_NONE) session_start();
include __DIR__ . '/../system/includes/conn.php';

// Mock teacher session for p005
$_SESSION['user'] = [
    'user_code'  => 'p005',
    'user_group' => 'TEACHER',
    'first_name' => 'Faculty',
    'last_name'  => 'Tester'
];
$_POST['teacher_code'] = 'p005';
$_POST['ay'] = '2026-2027';
$_POST['sem'] = '1';
$_POST['archive_old'] = 1;

ob_start();
include __DIR__ . '/../system/teacher/sync_subjects.php';
$output = ob_get_clean();

echo "=== SYNC RESULT (p005) ===\n";
echo $output . "\n\n";

$res = $conn->query("
    SELECT c.id, c.teacher_code, c.class_name, c.subject, c.program_code, c.year_level, c.section, c.school_year, c.is_archived,
           COUNT(DISTINCT cm.user_code) AS total_members
    FROM classes c
    LEFT JOIN class_members cm ON cm.class_id = c.id
    WHERE c.teacher_code = 'p005' AND (c.is_subject_only = 0 OR c.is_subject_only IS NULL)
    GROUP BY c.id
    ORDER BY c.class_name, c.section, c.year_level
");

echo "=== ACTIVE CLASSES FOR p005 ===\n";
while ($row = $res->fetch_assoc()) {
    echo sprintf(
        "ID: %-3d | %-30s | Subj: %-10s | %s %d-%s | SY: %-9s | Members: %-2d | %s\n",
        $row['id'],
        substr($row['class_name'], 0, 30),
        $row['subject'],
        $row['program_code'],
        $row['year_level'],
        $row['section'],
        $row['school_year'] ?: 'NONE',
        $row['total_members'],
        $row['is_archived'] ? 'ARCHIVED' : 'ACTIVE'
    );
}
