<?php
require_once __DIR__ . '/../system/includes/conn.php';
require_once __DIR__ . '/../system/includes/programs.php';

$res = $conn->query("SELECT id, user_code, first_name, last_name, user_group, department FROM users WHERE user_group IN ('TEACHER', 'ADMIN') ORDER BY department, user_code");
echo "=== FACULTY IN USERS TABLE (" . $res->num_rows . ") ===\n";
while ($r = $res->fetch_assoc()) {
    echo "ID: {$r['id']} | Code: {$r['user_code']} | Name: {$r['first_name']} {$r['last_name']} | Dept: '{$r['department']}'\n";
}
