<?php
include __DIR__ . '/../system/includes/conn.php';

$res = $conn->query("
    SELECT c.id, c.teacher_code, c.class_name, c.subject, c.program_code, c.year_level, c.section, c.school_year, c.is_archived, c.is_subject_only,
           COUNT(DISTINCT cm.user_code) AS total_members
    FROM classes c
    LEFT JOIN class_members cm ON cm.class_id = c.id
    GROUP BY c.id
    ORDER BY c.teacher_code, c.class_name, c.section, c.year_level
");

echo "=== DETAILED CLASS BREAKDOWN ===\n";
while ($row = $res->fetch_assoc()) {
    $subjClean = preg_replace('/\s+/', ' ', trim($row['subject']));
    echo sprintf(
        "ID: %-3d | Teacher: %-8s | %-30s | Subj: %-10s | %s %d-%s | SY: %-9s | Members: %-2d | %s | %s\n",
        $row['id'],
        $row['teacher_code'],
        substr($row['class_name'], 0, 30),
        $subjClean,
        $row['program_code'],
        $row['year_level'],
        $row['section'],
        $row['school_year'] ?: 'NONE',
        $row['total_members'],
        $row['is_archived'] ? 'ARCHIVED' : 'ACTIVE',
        $row['is_subject_only'] ? 'CATALOG' : 'REGULAR'
    );
}
