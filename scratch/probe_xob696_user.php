<?php
require __DIR__ . '/../system/includes/conn.php';
foreach (['XOB696', '2025228476', 'xob696'] as $k) {
    $k = $conn->real_escape_string($k);
    $q = $conn->query("SELECT user_code, username, rfid FROM users WHERE user_code='$k' OR username='$k' OR rfid='$k' LIMIT 3");
    echo "lookup $k:\n";
    while ($r = $q->fetch_assoc()) print_r($r);
}
