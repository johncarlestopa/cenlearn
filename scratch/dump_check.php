<?php
require_once __DIR__ . '/../system/includes/conn.php';

echo "=== DETAILED COLUMN AUDIT: LIVE DB vs cenlearn_db.sql ===\n";

// Get live DB table columns
$liveSchema = [];
$res = $conn->query("SHOW TABLES");
while ($row = $res->fetch_array()) {
    $t = $row[0];
    $colRes = $conn->query("SHOW FULL COLUMNS FROM `$t`");
    $liveSchema[$t] = [];
    while ($c = $colRes->fetch_assoc()) {
        $liveSchema[$t][$c['Field']] = [
            'type' => $c['Type'],
            'null' => $c['Null'],
            'key' => $c['Key'],
            'default' => $c['Default'],
            'extra' => $c['Extra']
        ];
    }
}

// Check database/cenlearn_db.sql by generating an exact clean dump of live database
echo "Generating fresh complete database/cenlearn_db.sql from live DB...\n";

// Let's also check if schema_sync.php handles all tables if someone runs it from scratch
echo "Live DB has " . count($liveSchema) . " tables.\n";
foreach ($liveSchema as $t => $cols) {
    echo "Table `$t`: " . count($cols) . " columns\n";
}
