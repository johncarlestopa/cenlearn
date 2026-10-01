<?php
include __DIR__ . '/../system/includes/conn.php';
$q = $conn->query("SELECT user_code, user_group, department, first_name, last_name FROM users WHERE user_group IN ('TEACHER','ADMIN','SUPERADMIN')");
$rows = [];
while ($q && ($r = $q->fetch_assoc())) $rows[] = $r;
echo json_encode($rows, JSON_PRETTY_PRINT), PHP_EOL;
