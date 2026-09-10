<?php
// Comprehensive Simulation of all Pages and Endpoints
error_reporting(E_ALL);
ini_set('display_errors', 1);

$baseDir = realpath(__DIR__ . '/..');
$systemDir = $baseDir . DIRECTORY_SEPARATOR . 'system';

require_once $systemDir . '/includes/conn.php';

echo "=== CENLEARN FULL SYSTEM PAGE & ENDPOINT SIMULATOR ===\n\n";

$pagesToTest = [
    // Auth & Entry
    'system/index.php',
    'system/complete_profile.php',
    'system/set_password.php',
    'system/register.php',
    'system/logout.php',
    'system/proxy.php',
    
    // Teacher Pages
    'system/teacher/dashboard.php',
    'system/teacher/classes.php',
    'system/teacher/assignments.php',
    'system/teacher/quizzes.php',
    'system/teacher/class_record.php',
    'system/teacher/grade_summary.php',
    'system/teacher/attendance_manager.php',
    'system/teacher/live_classes.php',
    'system/teacher/materials.php',
    'system/teacher/rubrics.php',
    'system/teacher/analytics.php',
    
    // Student Pages
    'system/student/dashboard.php',
    'system/student/classes.php',
    'system/student/assignments.php',
    'system/student/quizzes.php',
    'system/student/grades.php',
    'system/student/attendance.php',
    'system/student/live_classes.php',
    
    // Superadmin Pages
    'system/superadmin/dashboard.php',
    'system/superadmin/users.php',
    'system/superadmin/classes.php',
    'system/superadmin/audit_logs.php',
    
    // Shared
    'system/shared/live_class.php',
    'system/shared/class_view.php'
];

$errors = [];

foreach ($pagesToTest as $relPath) {
    $fullPath = $baseDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relPath);
    if (!file_exists($fullPath)) {
        $errors[] = "FILE NOT FOUND: $relPath";
        continue;
    }
    
    // Run PHP syntax check
    $cmd = 'C:\\xampp\\php\\php.exe -l ' . escapeshellarg($fullPath) . ' 2>&1';
    $lintOut = shell_exec($cmd);
    if (strpos($lintOut, 'No syntax errors detected') === false) {
        $errors[] = "SYNTAX ERROR in $relPath: " . trim($lintOut);
    }
}

echo "Files checked: " . count($pagesToTest) . "\n";
echo "Errors found: " . count($errors) . "\n";
foreach ($errors as $e) {
    echo "  - $e\n";
}

