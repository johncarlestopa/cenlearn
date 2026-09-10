<?php
include 'system/includes/conn.php';
$q = $conn->query('SELECT filename, original_name FROM class_modules LIMIT 10');
if ($q) {
    while ($r = $q->fetch_assoc()) {
        echo $r['filename'] . ' | ' . $r['original_name'] . PHP_EOL;
    }
} else {
    echo "Query failed or table empty\n";
}
