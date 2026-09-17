<?php
if (session_status() === PHP_SESSION_NONE) session_start();
include __DIR__ . '/../system/includes/conn.php';

$teachers = ['p005', 'p008', 'P504'];

foreach ($teachers as $tc) {
    echo "==================================================\n";
    echo "SYNCING FOR TEACHER: $tc\n";
    echo "==================================================\n";
    $_SESSION['user'] = [
        'user_code'  => $tc,
        'user_group' => 'TEACHER',
        'first_name' => 'Faculty',
        'last_name'  => $tc
    ];
    $_POST['teacher_code'] = $tc;
    $_POST['ay'] = '2026-2027';
    $_POST['sem'] = '1';
    $_POST['archive_old'] = 1;

    ob_start();
    include __DIR__ . '/../system/teacher/sync_subjects.php';
    $output = ob_get_clean();
    echo $output . "\n";
}

echo "\n==================================================\n";
echo "DATABASE SUMMARY ACROSS ALL TEACHERS\n";
echo "==================================================\n";

$res = $conn->query("
    SELECT c.id, c.teacher_code, c.class_name, c.subject, c.program_code, c.year_level, c.section, c.school_year, c.is_archived,
           COUNT(DISTINCT cm.user_code) AS total_members
    FROM classes c
    LEFT JOIN class_members cm ON cm.class_id = c.id
    WHERE (c.is_subject_only = 0 OR c.is_subject_only IS NULL)
    GROUP BY c.id
    ORDER BY c.teacher_code, c.class_name, c.section
");

while ($row = $res->fetch_assoc()) {
    echo sprintf(
        "ID: %-3d | Teacher: %-6s | %-30s | Subj: %-10s | %s %d-%s | SY: %-9s | Members: %-2d | %s\n",
        $row['id'],
        $row['teacher_code'],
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
