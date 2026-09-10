<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);

require_once __DIR__ . '/../system/includes/conn.php';

echo "=== DEEP AUDIT OF ALL ACTUAL FILES ===\n\n";

$allFiles = [
    'system/index.php',
    'system/complete_profile.php',
    'system/save_profile.php',
    'system/set_password.php',
    'system/register.php',
    'system/logout.php',
    'system/proxy.php',
    'system/test_login.php',
    'system/includes/conn.php',
    'system/includes/session.php',
    'system/includes/header.php',
    'system/includes/scripts.php',
    'system/includes/security.php',
    'system/includes/programs.php',
    'system/includes/schema_sync.php',
    'system/student/dashboard.php',
    'system/student/classes.php',
    'system/student/class_record.php',
    'system/student/quizzes.php',
    'system/student/graduated.php',
    'system/student/program.php',
    'system/student/study_plan_history.php',
    'system/teacher/dashboard.php',
    'system/teacher/classes.php',
    'system/teacher/class_record.php',
    'system/teacher/assignments.php',
    'system/teacher/quizzes.php',
    'system/teacher/quiz_creator.php',
    'system/teacher/attendance.php',
    'system/teacher/attendance_handler.php',
    'system/teacher/analytics.php',
    'system/teacher/subject_repository.php',
    'system/teacher/sync_subjects.php',
    'system/teacher/register.php',
    'system/teacher/register_process.php',
    'system/superadmin/dashboard.php',
    'system/superadmin/manage_user.php',
    'system/superadmin/students.php',
    'system/superadmin/refresh_all_students.php',
    'system/superadmin/refresh_student.php',
    'system/superadmin/register.php',
    'system/superadmin/register_process.php',
    'system/shared/class_view.php',
    'system/shared/live_class.php',
    'system/shared/class_archive.php',
    'system/shared/class_delete.php',
    'system/shared/class_save.php',
    'system/shared/class_students.php',
    'system/shared/classwork_data.php',
    'system/shared/class_record_detail.php',
    'system/shared/class_record_handler.php',
    'system/shared/grading_engine.php',
    'system/shared/folder_handler.php',
    'system/shared/module_upload.php',
    'system/shared/module_view.php',
    'system/shared/module_download.php',
    'system/shared/module_delete.php',
    'system/shared/assignment_handler.php',
    'system/shared/submission_download.php',
    'system/shared/quiz_handler.php',
    'system/shared/quiz_relevance_engine.php',
    'system/shared/repository_handler.php',
    'system/shared/student_record_data.php',
    'system/shared/topic_analytics_handler.php',
    'system/shared/live_attendance_bridge.php',
    'system/shared/live_handler.php',
    'system/shared/material_analyzer.php',
    'system/shared/analytics_engine.php'
];

$baseDir = realpath(__DIR__ . '/..');
$issues = [];

// 1. Check all SQL table references in all files against live DB tables
$dbTables = [];
$res = $conn->query("SHOW TABLES");
while ($r = $res->fetch_array()) {
    $dbTables[strtolower($r[0])] = $r[0];
}

echo "Live tables in DB: " . implode(', ', array_keys($dbTables)) . "\n\n";

foreach ($allFiles as $rel) {
    $full = $baseDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
    if (!file_exists($full)) {
        $issues[] = "MISSING FILE: $rel";
        continue;
    }
    
    $code = file_get_contents($full);
    
    // Find FROM / INTO / UPDATE / JOIN table names
    if (preg_match_all('/(?:FROM|JOIN|INTO|UPDATE|TABLE)\s+[`]?([a-zA-Z0-9_]+)[`]?/i', $code, $tblMatches)) {
        foreach ($tblMatches[1] as $tbl) {
            $tblLower = strtolower($tbl);
            // filter out SQL keywords or common false matches
            if (in_array($tblLower, ['select', 'where', 'set', 'values', 'if', 'exists', 'duplicate', 'key', 'order', 'group', 'limit', 'as', 'on', 'current_timestamp', 'null', 'default', 'char', 'int', 'decimal', 'varchar', 'text', 'datetime', 'date', 'enum', 'innodb', 'utf8mb4', 'collate', 'primary', 'unique', 'foreign', 'index', 'view', 'procedure', 'function', 'trigger', 'temporary', 'schema', 'show', 'columns', 'tables'])) {
                continue;
            }
            if (!isset($dbTables[$tblLower])) {
                $issues[] = "TABLE NOT FOUND IN DB: `$tbl` referenced in $rel";
            }
        }
    }
}

echo "SQL Table References check complete.\n";
echo "Issues found: " . count($issues) . "\n";
foreach ($issues as $iss) {
    echo "  - $iss\n";
}
