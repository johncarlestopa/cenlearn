<?php
include __DIR__ . '/../system/includes/conn.php';
$q = $conn->query("
    SELECT c.teacher_code, c.subject, c.year_level, c.program_code, c.section,
           COUNT(*) members,
           SUM(u.user_group = 'STUDENT') students,
           SUM(u.user_group IS NULL OR u.user_group = '') blanks,
           SUM(u.user_group NOT IN ('STUDENT') AND u.user_group IS NOT NULL AND u.user_group != '') others
    FROM class_members cm
    JOIN classes c ON c.id = cm.class_id
    LEFT JOIN users u ON u.user_code = cm.user_code
    WHERE (c.is_archived=0 OR c.is_archived IS NULL)
      AND (c.is_subject_only=0 OR c.is_subject_only IS NULL)
      AND c.school_year='2026-2027'
    GROUP BY c.id
    HAVING blanks > 0 OR others > 0 OR members != students
");
$rows = [];
while ($q && ($r = $q->fetch_assoc())) $rows[] = $r;
file_put_contents(dirname(__DIR__) . '/debug-ad624f.log', json_encode([
    'sessionId' => 'ad624f',
    'runId' => 'repro2',
    'hypothesisId' => 'L',
    'location' => 'scratch/debug_member_groups.php',
    'message' => 'Class member rows that are not students',
    'data' => ['mismatch_classes' => $rows],
    'timestamp' => (int)round(microtime(true) * 1000),
], JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND);
echo 'mismatch_classes=' . count($rows) . PHP_EOL;
echo json_encode($rows), PHP_EOL;
