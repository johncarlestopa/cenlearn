<?php
include __DIR__ . '/../system/includes/conn.php';
$rows = [];
$res = $conn->query("
    SELECT c.teacher_code, u.user_group, u.department,
           COUNT(*) AS classes,
           SUM(c.schedule_json LIKE '%\"section_code\"%') AS with_section_code,
           SUM(c.year_level IS NULL OR c.year_level='') AS blank_year,
           SUM(c.program_code IS NULL OR c.program_code='') AS blank_course,
           SUM(c.section IS NULL OR c.section='') AS blank_section,
           SUM(c.subject IS NULL OR c.subject='') AS blank_subject,
           SUM(CHAR_LENGTH(c.class_code) <= 10 AND c.class_code NOT LIKE '%-%-%') AS short_code
    FROM classes c
    LEFT JOIN users u ON u.user_code = c.teacher_code
    WHERE (c.is_archived=0 OR c.is_archived IS NULL)
      AND (c.is_subject_only=0 OR c.is_subject_only IS NULL)
    GROUP BY c.teacher_code, u.user_group, u.department
");
while ($r = $res->fetch_assoc()) $rows[] = $r;
file_put_contents(dirname(__DIR__) . '/debug-ad624f.log', json_encode([
    'sessionId' => 'ad624f',
    'runId' => 'repro7',
    'hypothesisId' => 'U',
    'location' => 'scratch/debug_other_teachers.php',
    'message' => 'Active classes still missing year, course, section, or section code',
    'data' => $rows,
    'timestamp' => (int)round(microtime(true) * 1000),
], JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND);
echo json_encode($rows, JSON_PRETTY_PRINT), PHP_EOL;
