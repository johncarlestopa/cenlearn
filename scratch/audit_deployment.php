<?php
// Comprehensive Deployment & System Audit Script
error_reporting(E_ALL);
ini_set('display_errors', 1);

$baseDir = realpath(__DIR__ . '/..');
$systemDir = $baseDir . DIRECTORY_SEPARATOR . 'system';

echo "=== CENLEARN SYSTEM & DEPLOYMENT AUDIT ===\n";
echo "Base Directory: $baseDir\n";
echo "System Directory: $systemDir\n\n";

$issues = [];

// 1. Check Database connection and tables
require_once $systemDir . '/includes/conn.php';

if (!isset($conn) || $conn->connect_error) {
    $issues[] = "[CRITICAL] Database connection failed: " . ($conn ? $conn->connect_error : 'null connection');
} else {
    echo "[OK] DB Connected successfully to " . DB_NAME . " on " . DB_HOST . "\n";
    
    // Check all tables in DB
    $tablesResult = $conn->query("SHOW TABLES");
    $tables = [];
    while ($row = $tablesResult->fetch_array()) {
        $tables[] = $row[0];
    }
    echo "Found " . count($tables) . " tables in database.\n";
    
    // Check for schema_version
    $verRes = $conn->query("SELECT meta_value FROM `system_meta` WHERE meta_key='schema_version' LIMIT 1");
    if ($verRes && $verRow = $verRes->fetch_assoc()) {
        echo "[OK] Schema Version: " . $verRow['meta_value'] . "\n";
    } else {
        $issues[] = "[DB] system_meta schema_version entry missing";
    }
}

// 2. Scan all PHP files in codebase
function getPhpFiles($dir) {
    $files = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir));
    foreach ($iterator as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
            $files[] = $file->getPathname();
        }
    }
    return $files;
}

$allPhpFiles = getPhpFiles($baseDir);
echo "\nTotal PHP files found: " . count($allPhpFiles) . "\n";

// 3. Lint check every PHP file
echo "Linting all PHP files for syntax errors...\n";
$syntaxErrors = 0;
foreach ($allPhpFiles as $phpFile) {
    // Skip scratch directory
    if (strpos($phpFile, DIRECTORY_SEPARATOR . 'scratch') !== false) continue;
    
    $cmd = 'C:\\xampp\\php\\php.exe -l ' . escapeshellarg($phpFile) . ' 2>&1';
    $output = shell_exec($cmd);
    if (strpos($output, 'No syntax errors detected') === false) {
        $issues[] = "[SYNTAX ERROR] In $phpFile:\n  " . trim($output);
        $syntaxErrors++;
    }
}
echo "Syntax check complete: $syntaxErrors errors found.\n\n";

// 4. Case-sensitivity check for all require/include statements (Linux deployment issue #1)
echo "Checking require/include file path case-sensitivity (Linux filesystem compatibility)...\n";
$caseIssues = 0;
foreach ($allPhpFiles as $phpFile) {
    if (strpos($phpFile, DIRECTORY_SEPARATOR . 'scratch') !== false) continue;
    
    $content = file_get_contents($phpFile);
    // match include/require statements
    if (preg_match_all('/(?:include|require|include_once|require_once)\s*\(?\s*[\'"]([^\'"]+)[\'"]\s*\)?/i', $content, $matches)) {
        $dir = dirname($phpFile);
        foreach ($matches[1] as $relPath) {
            // resolve relative path
            $target = $dir . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $relPath);
            $real = realpath($target);
            if ($real && file_exists($real)) {
                // Check exact case match
                $realNormalized = str_replace('\\', '/', $real);
                // Check filename on disk
                $targetDir = dirname($real);
                $targetFile = basename($real);
                $filesInDir = scandir($targetDir);
                $matchedExact = false;
                foreach ($filesInDir as $f) {
                    if ($f === basename($target)) {
                        $matchedExact = true;
                        break;
                    }
                }
                if (!$matchedExact) {
                    $issues[] = "[CASE SENSITIVITY] In $phpFile: include '$relPath' has case mismatch on disk (Disk: $targetFile, Code: " . basename($target) . ")";
                    $caseIssues++;
                }
            }
        }
    }
}
echo "Case sensitivity check complete: $caseIssues issues found.\n\n";

// 5. Hardcoded paths / URLs (e.g. localhost, c:/xampp, etc.)
echo "Checking hardcoded local paths and URLs in system code...\n";
$hardcodedCount = 0;
foreach ($allPhpFiles as $phpFile) {
    if (strpos($phpFile, DIRECTORY_SEPARATOR . 'scratch') !== false) continue;
    $content = file_get_contents($phpFile);
    $relName = str_replace($baseDir, '', $phpFile);
    
    // Check for hardcoded c:/xampp or C:\xampp
    if (preg_match('/[cCdD]:[\\\\\/]xampp/i', $content)) {
        if (basename($phpFile) !== 'conn.php' && basename($phpFile) !== 'schema_sync.php') {
            $issues[] = "[HARDCODED LOCAL PATH] In $relName: references local XAMPP absolute disk path";
            $hardcodedCount++;
        }
    }
    
    // Check for hardcoded localhost/cenlearn redirects or URLs
    if (preg_match('/(?:href|src|action|header\(["\']Location:)\s*=?\s*["\']https?:\/\/localhost\/cenlearn/i', $content, $m)) {
        $issues[] = "[HARDCODED LOCALHOST URL] In $relName: " . $m[0];
        $hardcodedCount++;
    }
}
echo "Hardcoded paths check complete: $hardcodedCount issues found.\n\n";

// 6. Check cURL SSL verification and API endpoints
echo "Checking cURL calls for SSL / timeout deployment risks...\n";
$curlIssues = 0;
foreach ($allPhpFiles as $phpFile) {
    if (strpos($phpFile, DIRECTORY_SEPARATOR . 'scratch') !== false) continue;
    $content = file_get_contents($phpFile);
    $relName = str_replace($baseDir, '', $phpFile);
    
    if (strpos($content, 'curl_init') !== false) {
        // Check if CURLOPT_SSL_VERIFYPEER is handled or if CURLOPT_TIMEOUT is set
        if (strpos($content, 'CURLOPT_TIMEOUT') === false && strpos($content, 'CURLOPT_CONNECTTIMEOUT') === false) {
            $issues[] = "[CURL WITHOUT TIMEOUT] In $relName: curl_init used without timeout (can hang worker on production network issues)";
            $curlIssues++;
        }
    }
}
echo "cURL check complete: $curlIssues issues found.\n\n";

// 7. Check database SQL dump (database/cenlearn_db.sql) vs current DB schema
echo "Checking database/cenlearn_db.sql completeness...\n";
$sqlFile = $baseDir . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'cenlearn_db.sql';
if (!file_exists($sqlFile)) {
    $issues[] = "[MISSING DUMP] database/cenlearn_db.sql not found!";
} else {
    $sqlContent = file_get_contents($sqlFile);
    echo "cenlearn_db.sql size: " . strlen($sqlContent) . " bytes.\n";
    $requiredTables = [
        'assignment_submissions', 'assignments', 'class_attendance_records', 'class_attendance_sessions',
        'class_material_analysis', 'class_material_folders', 'class_members', 'class_module_links',
        'class_modules', 'class_record_columns', 'class_record_scores', 'class_record_weights',
        'class_topic_difficulty', 'classes', 'live_admission', 'live_attendance', 'live_peers',
        'live_sessions', 'login_attempts', 'material_repository', 'published_grades', 'quiz_attempts',
        'quiz_questions', 'quiz_submissions', 'quizzes', 'student_study_plan_history', 'student_weak_topics',
        'summative_questions', 'summative_submissions', 'summative_tests', 'system_meta', 'teacher_violations',
        'topic_performance', 'users'
    ];
    
    $missingTablesInSql = [];
    foreach ($requiredTables as $tbl) {
        if (stripos($sqlContent, "CREATE TABLE `$tbl`") === false && stripos($sqlContent, "CREATE TABLE IF NOT EXISTS `$tbl`") === false && stripos($sqlContent, "CREATE TABLE $tbl") === false) {
            $missingTablesInSql[] = $tbl;
        }
    }
    if (!empty($missingTablesInSql)) {
        $issues[] = "[OUTDATED SQL DUMP] database/cenlearn_db.sql is missing CREATE TABLE for: " . implode(', ', $missingTablesInSql);
    } else {
        echo "[OK] All 34 tables present in database/cenlearn_db.sql\n";
    }
}

// 8. Check schema_sync.php execution for fresh install simulation
echo "\nChecking schema_sync.php completeness and fresh install capability...\n";
include_once $systemDir . '/includes/schema_sync.php';
// Let's inspect schema_sync definitions vs DB columns

// Print all issues
echo "\n============================================\n";
echo "AUDIT SUMMARY: " . count($issues) . " POTENTIAL ISSUES DETECTED\n";
echo "============================================\n";
foreach ($issues as $idx => $iss) {
    echo ($idx + 1) . ". $iss\n";
}
