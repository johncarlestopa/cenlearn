<?php
require_once __DIR__ . '/../system/includes/conn.php';

$q = $conn->query("SELECT * FROM users WHERE user_code='p008'");
$u = $q->fetch_assoc();
echo "User p008 record:\n";
print_r($u);
