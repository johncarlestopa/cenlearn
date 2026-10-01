<?php
require_once __DIR__ . '/../system/includes/conn.php';
$r = $conn->query("SELECT first_name, last_name FROM users WHERE user_code='p008'")->fetch_assoc();
var_dump($r);
$conn->query("UPDATE users SET first_name='Faculty', last_name='p008' WHERE user_code='p008'");
echo "Updated: " . $conn->affected_rows . "\n";
