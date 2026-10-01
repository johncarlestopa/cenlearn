<?php
include __DIR__ . '/../system/includes/conn.php';
$q = $conn->query("
    SELECT COUNT(*) c FROM (
      SELECT cm.user_code
      FROM class_members cm
      JOIN classes c ON c.id = cm.class_id
      JOIN users u ON u.user_code = cm.user_code AND u.user_group='STUDENT'
      WHERE (c.is_archived=0 OR c.is_archived IS NULL)
        AND (c.is_subject_only=0 OR c.is_subject_only IS NULL)
        AND c.school_year='2026-2027'
      GROUP BY cm.user_code
      HAVING COUNT(DISTINCT c.id) > 1
    ) t
");
$multi = $q->fetch_assoc()['c'];
$q2 = $conn->query("
    SELECT u.user_code, COUNT(DISTINCT CONCAT(c.year_level,'|',c.program_code,'|',c.section)) combos, COUNT(*) classes
    FROM class_members cm
    JOIN classes c ON c.id = cm.class_id
    JOIN users u ON u.user_code = cm.user_code AND u.user_group='STUDENT'
    WHERE (c.is_archived=0 OR c.is_archived IS NULL)
      AND (c.is_subject_only=0 OR c.is_subject_only IS NULL)
      AND c.school_year='2026-2027'
    GROUP BY u.user_code
    HAVING combos > 1
    LIMIT 5
");
$samples = [];
while ($q2 && ($r = $q2->fetch_assoc())) $samples[] = $r;
file_put_contents(dirname(__DIR__) . '/debug-ad624f.log', json_encode([
    'sessionId' => 'ad624f',
    'runId' => 'repro',
    'hypothesisId' => 'F',
    'location' => 'scratch/debug_multi.php',
    'message' => 'Students enrolled in more than one year-course-section',
    'data' => ['multi_class_students' => (int)$multi, 'mixed_identity' => $samples],
    'timestamp' => (int)round(microtime(true) * 1000),
]) . PHP_EOL, FILE_APPEND);
echo "multi=$multi mixed=" . count($samples) . "\n";
