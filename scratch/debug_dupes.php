<?php
include __DIR__ . '/../system/includes/conn.php';
$q = $conn->query("
    SELECT teacher_code, subject, year_level, program_code, section, COUNT(*) c,
           GROUP_CONCAT(id) ids, GROUP_CONCAT(class_code) codes
    FROM classes
    WHERE (is_archived=0 OR is_archived IS NULL)
      AND (is_subject_only=0 OR is_subject_only IS NULL)
    GROUP BY teacher_code, subject, year_level, program_code, section
    HAVING c > 1
");
$dupes = [];
while ($q && ($r = $q->fetch_assoc())) $dupes[] = $r;
$active = (int)$conn->query("SELECT COUNT(*) c FROM classes WHERE (is_archived=0 OR is_archived IS NULL) AND (is_subject_only=0 OR is_subject_only IS NULL)")->fetch_assoc()['c'];
file_put_contents(dirname(__DIR__) . '/debug-ad624f.log', json_encode([
    'sessionId' => 'ad624f',
    'runId' => 'repro4',
    'hypothesisId' => 'O',
    'location' => 'scratch/debug_dupes.php',
    'message' => 'Duplicate visible classes',
    'data' => ['active' => $active, 'dupes' => $dupes],
    'timestamp' => (int)round(microtime(true) * 1000),
], JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND);
echo "active=$active dupes=" . count($dupes) . "\n";
echo json_encode($dupes), "\n";
