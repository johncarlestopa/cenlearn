<?php
include __DIR__ . '/../system/includes/conn.php';

$res = $conn->query("SELECT id, class_code, class_name, subject, section, program_code, is_subject_only, is_archived, schedule_json FROM classes ORDER BY id DESC LIMIT 20");
$rows = [];
while ($r = $res->fetch_assoc()) {
    $rows[] = $r;
}
echo json_encode($rows, JSON_PRETTY_PRINT);
