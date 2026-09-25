<?php
// Comprehensive Diagnostic Audit Script for CenLearn LMS
error_reporting(E_ALL);
ini_set('display_errors', 1);

$baseDir = realpath(__DIR__ . '/..');
$systemDir = $baseDir . DIRECTORY_SEPARATOR . 'system';

require_once $systemDir . '/includes/conn.php';

echo "====================================================\n";
echo "   CENLEARN LMS COMPREHENSIVE PRE-DEPLOYMENT AUDIT   \n";
echo "====================================================\n\n";

// 1. Audit Router Mappings
echo "--- 1. AUDITING ROUTER MAPS ---\n";
// Inspect router mappings by parsing file contents
$routerContent = file_get_contents($baseDir . '/router.php');

$mappings = [];
if (preg_match_all("/'([a-zA-Z0-9_\-\/]+)'\s*=>\s*'([^']+)'/", $routerContent, $matches, PREG_SET_ORDER)) {
    foreach ($matches as $m) {
        $mappings[$m[1]] = $m[2];
    }
}

$missingTargets = [];
foreach ($mappings as $route => $target) {
    $full = $baseDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $target);
    if (!file_exists($full)) {
        $missingTargets[] = "Route '$route' points to missing file: $target";
    }
}

if (empty($missingTargets)) {
    echo "✓ All " . count($mappings) . " router routes map to existing files on disk!\n";
} else {
    echo "✗ Router issues found:\n";
    foreach ($missingTargets as $mt) echo "  - $mt\n";
}

// 2. Syntax Check Every Single PHP File
echo "\n--- 2. LINTING ALL PHP FILES ---\n";
$allPhpFiles = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($systemDir, RecursiveDirectoryIterator::SKIP_DOTS)
);

$lintErrors = [];
$totalFiles = 0;
foreach ($allPhpFiles as $file) {
    if ($file->getExtension() === 'php') {
        $totalFiles++;
        $cmd = 'C:\\xampp\\php\\php.exe -l ' . escapeshellarg($file->getRealPath()) . ' 2>&1';
        $res = shell_exec($cmd);
        if (strpos($res, 'No syntax errors detected') === false) {
            $lintErrors[] = $file->getRealPath() . ": " . trim($res);
        }
    }
}

echo "Total PHP files linted: $totalFiles\n";
if (empty($lintErrors)) {
    echo "✓ 100% of PHP files passed syntax check with 0 errors!\n";
} else {
    echo "✗ Syntax errors found:\n";
    foreach ($lintErrors as $le) echo "  - $le\n";
}

// 3. Database Schema Verification
echo "\n--- 3. VERIFYING DATABASE INTEGRITY ---\n";
$tablesRes = $conn->query("SHOW TABLES");
$dbTables = [];
while ($row = $tablesRes->fetch_array()) {
    $dbTables[] = $row[0];
}
echo "Active tables in cenlearn_db: " . count($dbTables) . " tables.\n";

$criticalTables = [
    'users', 'classes', 'class_members', 'assignments', 'assignment_submissions',
    'quizzes', 'quiz_questions', 'quiz_submissions', 'quiz_attempts',
    'class_modules', 'class_material_folders', 'class_material_analysis',
    'live_sessions', 'live_peers', 'live_admission', 'live_attendance',
    'class_attendance_records', 'class_attendance_sessions',
    'topic_performance', 'student_weak_topics', 'student_study_plan_history',
    'material_repository'
];

$missingTables = array_diff($criticalTables, $dbTables);
if (empty($missingTables)) {
    echo "✓ All " . count($criticalTables) . " critical system tables exist in the database!\n";
} else {
    echo "✗ Missing tables:\n";
    foreach ($missingTables as $mt) echo "  - $mt\n";
}

echo "\n--- AUDIT COMPLETE ---\n";
