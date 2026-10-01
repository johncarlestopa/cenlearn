<?php
define('CENLEARN_SYNC_LIB_ONLY', true);
$_POST = ['ay' => '2026-2027', 'sem' => '1', 'archive_old' => 0];
require __DIR__ . '/../system/teacher/sync_subjects.php';

$res = cenlearn_sync_single_teacher($conn, 'p005', '2026-2027', '1', 0, false);
echo json_encode($res, JSON_PRETTY_PRINT) . "\n";

// DM 107 IS 2A vs GEC104 roster sizes
foreach (['DM 107', 'GEC 104', 'DM107'] as $needle) {
    $n = $conn->real_escape_string($needle);
    $q = $conn->query("
        SELECT c.id, c.subject, c.class_name, c.section, c.year_level,
               (SELECT COUNT(*) FROM class_members cm JOIN users u ON u.user_code=cm.user_code AND u.user_group='STUDENT' WHERE cm.class_id=c.id) AS n
        FROM classes c
        WHERE c.teacher_code='p005' AND (c.is_archived=0 OR c.is_archived IS NULL)
          AND (c.is_subject_only=0 OR c.is_subject_only IS NULL)
          AND (c.subject LIKE '%$n%' OR c.class_name LIKE '%$n%')
        ORDER BY c.id
    ");
    echo "\n--- match $needle ---\n";
    while ($q && ($r = $q->fetch_assoc())) {
        echo json_encode($r) . "\n";
    }
}
