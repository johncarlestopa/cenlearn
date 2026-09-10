<?php
require_once __DIR__ . '/../system/includes/conn.php';

echo "Generating pristine, complete database/cenlearn_db.sql...\n";

$sql = "-- CenLearn Production Database Schema & Seed Data\n";
$sql .= "-- Generated: " . date('Y-m-d H:i:s') . "\n";
$sql .= "-- Target: MySQL / MariaDB (utf8mb4)\n\n";

$sql .= "/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;\n";
$sql .= "/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;\n";
$sql .= "/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;\n";
$sql .= "/*!40101 SET NAMES utf8mb4 */;\n";
$sql .= "/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;\n";
$sql .= "/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;\n";
$sql .= "/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;\n";
$sql .= "/*!40111 SET @OLD_SQL_NOTES=@@SQL_NOTES, SQL_NOTES=0 */;\n\n";

$res = $conn->query("SHOW TABLES");
$tables = [];
while ($r = $res->fetch_array()) {
    $tables[] = $r[0];
}
sort($tables);

foreach ($tables as $t) {
    $sql .= "-- --------------------------------------------------------\n";
    $sql .= "-- Table structure for `$t`\n";
    $sql .= "-- --------------------------------------------------------\n\n";
    $sql .= "DROP TABLE IF EXISTS `$t`;\n";
    
    $cRes = $conn->query("SHOW CREATE TABLE `$t`");
    if ($cRes && $row = $cRes->fetch_assoc()) {
        $createSql = $row['Create Table'] ?? ($row['Create View'] ?? '');
        $sql .= $createSql . ";\n\n";
    }
    
    // Dump data for key tables: users, classes, class_members, system_meta, class_record_weights, etc.
    $dataRes = $conn->query("SELECT * FROM `$t`");
    if ($dataRes && $dataRes->num_rows > 0) {
        $sql .= "-- Dumping data for table `$t`\n";
        $sql .= "LOCK TABLES `$t` WRITE;\n";
        $sql .= "/*!40000 ALTER TABLE `$t` DISABLE KEYS */;\n";
        
        $colNames = [];
        $fields = $dataRes->fetch_fields();
        foreach ($fields as $f) {
            $colNames[] = "`" . $f->name . "`";
        }
        $colListStr = implode(", ", $colNames);
        
        $rows = [];
        while ($row = $dataRes->fetch_assoc()) {
            $vals = [];
            foreach ($row as $k => $v) {
                if ($v === null) {
                    $vals[] = "NULL";
                } else {
                    $vals[] = "'" . $conn->real_escape_string($v) . "'";
                }
            }
            $rows[] = "(" . implode(", ", $vals) . ")";
        }
        
        // chunk in blocks of 50
        $chunks = array_chunk($rows, 50);
        foreach ($chunks as $chunk) {
            $sql .= "INSERT INTO `$t` ($colListStr) VALUES\n" . implode(",\n", $chunk) . ";\n";
        }
        
        $sql .= "/*!40000 ALTER TABLE `$t` ENABLE KEYS */;\n";
        $sql .= "UNLOCK TABLES;\n\n";
    }
}

// Resequence procedure stub
$sql .= "-- --------------------------------------------------------\n";
$sql .= "-- Stored Procedure sp_resequence_all_ids\n";
$sql .= "-- --------------------------------------------------------\n\n";
$sql .= "DROP PROCEDURE IF EXISTS `sp_resequence_all_ids`;\n";
$sql .= "DELIMITER ;;\n";
$sql .= "CREATE PROCEDURE `sp_resequence_all_ids`()\n";
$sql .= "BEGIN\n";
$sql .= "    SELECT 'Resequence aborted: Primary keys cannot be safely renumbered without cascading foreign keys.' AS `status`;\n";
$sql .= "END ;;\n";
$sql .= "DELIMITER ;\n\n";

$sql .= "/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;\n";
$sql .= "/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;\n";
$sql .= "/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;\n";
$sql .= "/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;\n";
$sql .= "/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;\n";
$sql .= "/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;\n";
$sql .= "/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;\n";

$targetSqlPath = realpath(__DIR__ . '/../database') . DIRECTORY_SEPARATOR . 'cenlearn_db.sql';
file_put_contents($targetSqlPath, $sql);
echo "Done! Wrote " . strlen($sql) . " bytes to database/cenlearn_db.sql\n";
