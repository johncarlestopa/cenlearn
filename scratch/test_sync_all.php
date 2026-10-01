<?php
define('CENLEARN_SYNC_LIB_ONLY', true);
if (session_status() === PHP_SESSION_NONE) session_start();
$_SESSION['user'] = ['user_code' => 'SUPERADMIN', 'user_group' => 'SUPERADMIN', 'department' => 'IS'];
require_once __DIR__ . '/../system/includes/conn.php';
require_once __DIR__ . '/../system/includes/programs.php';
require_once __DIR__ . '/../system/teacher/sync_subjects.php';

// Teacher list
$teachers = [
    'p005', 'p008', 'p060', 'p079', 'p085',
    'p121', 'p191', 'p228', 'p299', 'p301',
    'p325', 'p338', 'p359', 'p389', 'p421',
    'p428', 'p435', 'p473', 'p478', 'p488',
    'p490', 'P501', 'P503', 'P504', 'P514',
    'P521', 'P522', 'P525', 'P526', 'P530',
    'P545', 'P551', 'P553', 'P561'
];

echo "=== TESTING SYNC FOR " . count($teachers) . " TEACHERS ===\n";
$ay = '2026-2027';
$sem = '1';

$totalCreated = 0;
$totalUpdated = 0;
$totalEnrolled = 0;
$results = [];

foreach ($teachers as $tc) {
    // Ensure teacher exists in users table
    $tc_esc = $conn->real_escape_string($tc);
    $checkTeacher = $conn->query("SELECT id, user_code, department FROM users WHERE UPPER(TRIM(user_code)) = UPPER(TRIM('$tc_esc')) LIMIT 1");
    if (!$checkTeacher || $checkTeacher->num_rows === 0) {
        $defaultPw = $conn->real_escape_string(password_hash($tc, PASSWORD_DEFAULT));
        $conn->query("
            INSERT INTO users 
            (user_code, password_hash, first_name, last_name, user_group, is_active, api_cached_at)
            VALUES 
            ('$tc_esc', '$defaultPw', 'Faculty', '$tc_esc', 'TEACHER', 1, NOW())
        ");
    }

    $res = cenlearn_sync_single_teacher($conn, $tc, $ay, $sem, 0);
    $results[$tc] = $res;
    if (!empty($res['success'])) {
        $created = $res['created_classes'] ?? 0;
        $updated = $res['updated_classes'] ?? 0;
        $enrolled = $res['total_enrolled'] ?? 0;
        $totalCreated += $created;
        $totalUpdated += $updated;
        $totalEnrolled += $enrolled;
        echo "Teacher $tc: Created: $created | Updated: $updated | Enrolled: $enrolled\n";
    } else {
        echo "Teacher $tc: FAILED: " . ($res['msg'] ?? 'Unknown error') . "\n";
    }
}

echo "\n=== TOTALS ===\n";
echo "Total created: $totalCreated\n";
echo "Total updated: $totalUpdated\n";
echo "Total enrolled: $totalEnrolled\n";
