<?php
include __DIR__ . '/../system/includes/conn.php';
$q = $conn->query("
    SELECT teacher_code, school_year, is_archived, COUNT(*) c
    FROM classes
    WHERE (is_subject_only = 0 OR is_subject_only IS NULL)
    GROUP BY teacher_code, school_year, is_archived
    ORDER BY teacher_code, school_year
");
$rows = [];
while ($q && ($r = $q->fetch_assoc())) $rows[] = $r;
$visible = [];
$q = $conn->query("
    SELECT id, teacher_code, class_code, subject, class_name, year_level, program_code, section, school_year
    FROM classes
    WHERE (is_subject_only = 0 OR is_subject_only IS NULL)
      AND (is_archived = 0 OR is_archived IS NULL)
    ORDER BY teacher_code, class_name, year_level, section
");
while ($q && ($r = $q->fetch_assoc())) {
    $visible[] = $r['teacher_code'] . ' | ' . $r['subject'] . ' | Y' . $r['year_level'] . ' ' . $r['program_code'] . '-' . $r['section'] . ' | sy=' . ($r['school_year'] ?: 'NULL') . ' | code=' . $r['class_code'];
}
file_put_contents(dirname(__DIR__) . '/debug-ad624f.log', json_encode([
    'sessionId' => 'ad624f',
    'runId' => 'repro2',
    'hypothesisId' => 'I',
    'location' => 'scratch/debug_visible_classes.php',
    'message' => 'Classes the teacher page still shows',
    'data' => ['by_year' => $rows, 'visible' => $visible],
    'timestamp' => (int)round(microtime(true) * 1000),
], JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND);
echo "visible=" . count($visible) . "\n";
foreach ($visible as $line) echo $line, "\n";
