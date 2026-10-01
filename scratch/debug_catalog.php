<?php
include __DIR__ . '/../system/includes/conn.php';
$q = $conn->query("SELECT teacher_code, class_code, subject, class_name, program_code, year_level, section FROM classes WHERE is_subject_only=1 ORDER BY teacher_code, subject");
$cats = [];
while ($q && ($r = $q->fetch_assoc())) $cats[] = $r;
$live = [];
$q = $conn->query("SELECT teacher_code, subject, program_code, year_level, section, COUNT(*) c FROM classes WHERE (is_subject_only=0 OR is_subject_only IS NULL) AND (is_archived=0 OR is_archived IS NULL) AND school_year='2026-2027' GROUP BY teacher_code, subject, program_code, year_level, section");
while ($q && ($r = $q->fetch_assoc())) $live[] = $r['teacher_code'].' '.$r['subject'].' Y'.$r['year_level'].' '.$r['program_code'].'-'.$r['section'];
file_put_contents(dirname(__DIR__) . '/debug-ad624f.log', json_encode([
    'sessionId' => 'ad624f',
    'runId' => 'repro',
    'hypothesisId' => 'H',
    'location' => 'scratch/debug_catalog.php',
    'message' => 'Catalog subject codes versus live classes',
    'data' => ['catalog' => $cats, 'live' => $live],
    'timestamp' => (int)round(microtime(true) * 1000),
], JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND);
echo "catalog=" . count($cats) . " live=" . count($live) . "\n";
