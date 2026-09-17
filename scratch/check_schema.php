<?php
include __DIR__ . '/../system/includes/conn.php';

echo "=== CLASSES TABLE SCHEMA ===\n";
$res = $conn->query("DESCRIBE classes");
while ($r = $res->fetch_assoc()) {
    echo "{$r['Field']} | {$r['Type']} | Null: {$r['Null']} | Def: {$r['Default']}\n";
}

echo "\n=== CLASS_MEMBERS TABLE SCHEMA ===\n";
$res = $conn->query("DESCRIBE class_members");
while ($r = $res->fetch_assoc()) {
    echo "{$r['Field']} | {$r['Type']} | Null: {$r['Null']} | Def: {$r['Default']}\n";
}

echo "\n=== USERS TABLE SCHEMA ===\n";
$res = $conn->query("DESCRIBE users");
while ($r = $res->fetch_assoc()) {
    echo "{$r['Field']} | {$r['Type']} | Null: {$r['Null']} | Def: {$r['Default']}\n";
}
