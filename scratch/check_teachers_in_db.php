<?php
require_once __DIR__ . '/../system/includes/conn.php';

$res = $conn->query("SELECT * FROM users WHERE user_code IN ('p005', 'p008', 'P504', 'p060')");
while ($r = $res->fetch_assoc()) {
    echo "User: {$r['user_code']} | Name: {$r['first_name']} {$r['last_name']} | Group: {$r['user_group']} | Dept: {$r['department']} | Cached: {$r['api_cached_at']} | Created: " . ($r['created_at'] ?? 'N/A') . "\n";
}
