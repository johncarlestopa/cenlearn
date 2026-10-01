<?php
include __DIR__ . '/../system/includes/conn.php';
$r = $conn->query("SELECT user_code, username, user_group, department FROM users WHERE user_group='ADMIN' LIMIT 5");
if(!$r) { echo "Error: " . $conn->error . "\n"; exit; }
while($row = $r->fetch_assoc()){
    print_r($row);
}
