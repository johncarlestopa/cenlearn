<?php
require_once __DIR__ . '/../system/includes/conn.php';

$res = $conn->query("SELECT id, user_code, first_name, last_name, user_group, department FROM users WHERE user_group != 'STUDENT'");
while ($r = $res->fetch_assoc()) {
    echo "ID: {$r['id']} | Code: {$r['user_code']} | Name: {$r['first_name']} {$r['last_name']} | Group: {$r['user_group']} | Dept: {$r['department']}\n";
}
