<?php
require_once __DIR__ . '/../system/includes/conn.php';
require_once __DIR__ . '/../system/includes/schema_sync.php';

cenlearn_sync_schema($conn, true);

$vq = $conn->query("SELECT meta_value FROM `system_meta` WHERE meta_key='schema_version'");
echo "Schema version in DB: " . ($vq ? $vq->fetch_assoc()['meta_value'] : 'not found') . "\n";

$res = $conn->query("SHOW TABLES");
$tables = [];
while ($r = $res->fetch_array()) {
    $tables[] = $r[0];
}
echo "Total tables in DB: " . count($tables) . "\n";
echo "Tables: " . implode(', ', $tables) . "\n";
