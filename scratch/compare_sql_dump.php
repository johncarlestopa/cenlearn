<?php
require_once __DIR__ . '/../system/includes/conn.php';

echo "=== TABLES IN LIVE cenlearn_db DATABASE ===\n";
$res = $conn->query("SHOW TABLES");
$liveTables = [];
while ($r = $res->fetch_array()) {
    $liveTables[] = $r[0];
}
sort($liveTables);
foreach ($liveTables as $t) {
    $countRes = $conn->query("SELECT COUNT(*) FROM `$t`");
    $cnt = $countRes ? $countRes->fetch_row()[0] : 'err';
    echo "  - $t ($cnt rows)\n";
}

echo "\n=== TABLES IN database/cenlearn_db.sql ===\n";
$sqlContent = file_get_contents(__DIR__ . '/../database/cenlearn_db.sql');
preg_match_all('/CREATE TABLE [`"]?([a-zA-Z0-9_]+)[`"]?/i', $sqlContent, $matches);
$dumpTables = array_unique($matches[1]);
sort($dumpTables);
foreach ($dumpTables as $t) {
    echo "  - $t\n";
}

echo "\n=== TABLES IN LIVE DB BUT MISSING FROM cenlearn_db.sql ===\n";
$missingInSql = array_diff($liveTables, $dumpTables);
foreach ($missingInSql as $t) {
    echo "  MISSING: $t\n";
}

echo "\n=== TABLES IN cenlearn_db.sql BUT NOT IN LIVE DB ===\n";
$extraInSql = array_diff($dumpTables, $liveTables);
foreach ($extraInSql as $t) {
    echo "  EXTRA: $t\n";
}
