<?php
require_once __DIR__ . '/../system/includes/conn.php';

$res = $conn->query("SHOW TABLES");
$tables = [];
while ($r = $res->fetch_array()) {
    $tables[] = $r[0];
}
sort($tables);

$allCreateStatements = [];
foreach ($tables as $t) {
    $cRes = $conn->query("SHOW CREATE TABLE `$t`");
    if ($cRes && $row = $cRes->fetch_assoc()) {
        $createSql = $row['Create Table'] ?? ($row['Create View'] ?? '');
        $allCreateStatements[$t] = $createSql;
    }
}

file_put_contents(__DIR__ . '/all_create_tables.json', json_encode($allCreateStatements, JSON_PRETTY_PRINT));
echo "Successfully exported " . count($allCreateStatements) . " table schemas to all_create_tables.json\n";
