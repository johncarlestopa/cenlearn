<?php
include __DIR__ . '/../system/includes/conn.php';
$res = $conn->query("SELECT id, class_name, subject, program_code, year_level, section, class_code FROM classes WHERE teacher_code='p005' AND (is_archived=0 OR is_archived IS NULL) AND (is_subject_only=0 OR is_subject_only IS NULL) ORDER BY subject, year_level, section");
$rows = [];
while ($r = $res->fetch_assoc()) $rows[] = $r;
echo json_encode($rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), PHP_EOL;
