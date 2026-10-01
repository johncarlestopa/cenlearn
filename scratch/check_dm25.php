<?php
require __DIR__ . '/../system/includes/conn.php';
$q = $conn->query("SELECT id, class_name, year_level, section, is_archived, schedule_json FROM classes WHERE teacher_code='p005' AND class_name LIKE '%ELECTRON%'");
while ($r = $q->fetch_assoc()) print_r($r);
