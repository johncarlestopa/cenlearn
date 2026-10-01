<?php
include __DIR__ . '/../system/includes/conn.php';
$uc = $argv[1] ?? '2025228476';
$ucEsc = $conn->real_escape_string($uc);
$q = $conn->query("
    SELECT c.id, c.subject, c.section, c.year_level, c.class_name
    FROM class_members cm
    JOIN classes c ON c.id = cm.class_id
    WHERE cm.user_code = '$ucEsc' AND c.teacher_code = 'p005'
      AND (c.is_archived = 0 OR c.is_archived IS NULL)
    ORDER BY c.subject
");
while ($q && ($r = $q->fetch_assoc())) {
    echo implode(' | ', $r) . "\n";
}
