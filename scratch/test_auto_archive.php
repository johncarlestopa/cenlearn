<?php
if (session_status() === PHP_SESSION_NONE) session_start();
include __DIR__ . '/../system/includes/conn.php';

echo "=== TESTING AUTO-ARCHIVE BEHAVIOR ON NEW SYNC ===\n";

// 1. Simulate teacher p005 syncing a future semester / year (2027-2028)
$_SESSION['user'] = [
    'user_code'  => 'p005',
    'user_group' => 'TEACHER',
    'first_name' => 'Faculty',
    'last_name'  => 'p005'
];
$_POST['teacher_code'] = 'p005';
$_POST['ay'] = '2027-2028';
$_POST['sem'] = '1';
$_POST['archive_old'] = 1;

ob_start();
include __DIR__ . '/../system/teacher/sync_subjects.php';
$out = ob_get_clean();
echo "Sync response: " . $out . "\n\n";

// 2. Check archived classes for p005
$archRes = $conn->query("
    SELECT id, class_name, subject, program_code, section, school_year, is_archived, archived_at
    FROM classes
    WHERE teacher_code = 'p005' AND is_archived = 1 AND (is_subject_only = 0 OR is_subject_only IS NULL)
");

echo "Archived classes count: " . ($archRes ? $archRes->num_rows : 0) . "\n";
while ($r = $archRes->fetch_assoc()) {
    echo "  - Archived Class ID " . $r['id'] . ": " . $r['class_name'] . " (" . $r['program_code'] . " " . $r['section'] . ") S.Y. " . $r['school_year'] . " | Archived At: " . $r['archived_at'] . "\n";
}

// 3. Now re-sync current academic year (2026-2027) to keep active classes fresh
echo "\n=== RE-SYNCING 2026-2027 TO RESTORE ACTIVE CLASSES ===\n";
$_POST['ay'] = '2026-2027';
$_POST['sem'] = '1';
$_POST['archive_old'] = 0; // Don't archive 2026-2027

// First mark current classes back to 2026-2027 active
$conn->query("UPDATE classes SET is_archived = 0, archived_at = NULL, school_year = '2026-2027' WHERE teacher_code = 'p005' AND (is_subject_only = 0 OR is_subject_only IS NULL)");

ob_start();
include __DIR__ . '/../system/teacher/sync_subjects.php';
$out2 = ob_get_clean();
echo "Re-sync response: " . $out2 . "\n";

echo "\nTest complete!\n";
