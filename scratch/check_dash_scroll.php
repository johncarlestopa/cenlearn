<?php
include 'c:/xampp/htdocs/cenlearn/system/includes/conn.php';
$q = $conn->query("SELECT * FROM classes WHERE id=8");
$c = $q->fetch_assoc();
print_r($c);
$uq = $conn->query("SELECT user_code, first_name, last_name, user_group, is_department_head FROM users WHERE user_code='{$c['teacher_code']}'");
print_r($uq->fetch_assoc());
