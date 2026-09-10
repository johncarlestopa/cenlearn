<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);

require_once __DIR__ . '/../system/includes/conn.php';

echo "=== DEEP CODEBASE SQL AUDITOR ===\n\n";

// 1. Fetch all current tables and their exact columns
$dbStructure = [];
$res = $conn->query("SHOW TABLES");
while ($r = $res->fetch_array()) {
    $tbl = $r[0];
    $dbStructure[$tbl] = [];
    $colRes = $conn->query("SHOW COLUMNS FROM `$tbl`");
    while ($c = $colRes->fetch_assoc()) {
        $dbStructure[$tbl][strtolower($c['Field'])] = $c['Field'];
    }
}

echo "Current DB Tables (" . count($dbStructure) . "):\n";
foreach ($dbStructure as $tbl => $cols) {
    echo " - $tbl (" . count($cols) . " columns)\n";
}
echo "\n";

// 2. Scan all PHP files for all SELECT, INSERT, UPDATE, DELETE queries
function scanDirPhp($dir) {
    $files = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir));
    foreach ($it as $f) {
        if ($f->isFile() && $f->getExtension() === 'php' && strpos($f->getPathname(), 'scratch') === false) {
            $files[] = $f->getPathname();
        }
    }
    return $files;
}

$allFiles = scanDirPhp(__DIR__ . '/../system');
$baseDir = realpath(__DIR__ . '/..');

$missingTables = [];
$missingColumns = [];

foreach ($allFiles as $file) {
    $relFile = str_replace($baseDir, '', $file);
    $code = file_get_contents($file);
    
    // Check for queries
    // Match strings containing SELECT ... FROM table, INSERT INTO table, UPDATE table, DELETE FROM table
    if (preg_match_all('/(?:SELECT\s+.*?\s+FROM|INSERT\s+INTO|UPDATE|DELETE\s+FROM)\s+[`]?([a-zA-Z0-9_]+)[`]?/is', $code, $qMatches)) {
        foreach ($qMatches[1] as $tbl) {
            $tblLower = strtolower($tbl);
            if (in_array($tblLower, ['select', 'where', 'set', 'values', 'if', 'exists', 'duplicate', 'key', 'order', 'group', 'limit', 'as', 'on', 'null', 'table', 'innodb', 'utf8mb4', 'primary', 'unique', 'foreign', 'index', 'show', 'columns', 'tables'])) {
                continue;
            }
            if (!isset($dbStructure[$tblLower])) {
                $missingTables[$tblLower][] = $relFile;
            }
        }
    }
    
    // Check specific column queries like UPDATE table SET col1 = ..., col2 = ...
    if (preg_match_all('/UPDATE\s+[`]?([a-zA-Z0-9_]+)[`]?\s+SET\s+([^;]+?)(?:WHERE|\$|;)/is', $code, $upMatches, PREG_SET_ORDER)) {
        foreach ($upMatches as $up) {
            $tblName = strtolower($up[1]);
            $setClause = $up[2];
            if (isset($dbStructure[$tblName])) {
                if (preg_match_all('/[`]?([a-zA-Z0-9_]+)[`]?\s*=\s*/', $setClause, $colMatches)) {
                    foreach ($colMatches[1] as $col) {
                        $colLower = strtolower($col);
                        if (in_array($colLower, ['case', 'when', 'then', 'else', 'end', 'if', 'now', 'null', 'and', 'or', 'concat', 'date', 'current_timestamp'])) continue;
                        if (!isset($dbStructure[$tblName][$colLower])) {
                            $missingColumns["$tblName.$colLower"][] = $relFile;
                        }
                    }
                }
            }
        }
    }
    
    // Check INSERT INTO table (col1, col2)
    if (preg_match_all('/INSERT\s+INTO\s+[`]?([a-zA-Z0-9_]+)[`]?\s*\(([^)]+)\)/is', $code, $insMatches, PREG_SET_ORDER)) {
        foreach ($insMatches as $ins) {
            $tblName = strtolower($ins[1]);
            $colList = $ins[2];
            if (isset($dbStructure[$tblName])) {
                $cols = explode(',', $colList);
                foreach ($cols as $col) {
                    $cleanCol = strtolower(trim(str_replace(['`', "'", '"', ' '], '', $col)));
                    if (empty($cleanCol) || is_numeric($cleanCol)) continue;
                    if (!isset($dbStructure[$tblName][$cleanCol])) {
                        $missingColumns["$tblName.$cleanCol"][] = $relFile;
                    }
                }
            }
        }
    }
}

echo "\n=== MISSING TABLES REFERENCED IN SYSTEM CODE ===\n";
if (empty($missingTables)) {
    echo "None! All referenced tables exist.\n";
} else {
    foreach ($missingTables as $tbl => $locations) {
        echo "TABLE `$tbl` is MISSING, referenced in:\n";
        foreach (array_unique($locations) as $loc) {
            echo "   - $loc\n";
        }
    }
}

echo "\n=== MISSING COLUMNS REFERENCED IN SYSTEM CODE ===\n";
if (empty($missingColumns)) {
    echo "None! All referenced columns exist in their respective tables.\n";
} else {
    foreach ($missingColumns as $col => $locations) {
        echo "COLUMN `$col` is MISSING, referenced in:\n";
        foreach (array_unique($locations) as $loc) {
            echo "   - $loc\n";
        }
    }
}
