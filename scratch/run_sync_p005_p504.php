<?php
define('CENLEARN_SYNC_LIB_ONLY', true);
require __DIR__ . '/../system/includes/conn.php';
require_once __DIR__ . '/../system/teacher/sync_subjects.php';

$ay = '2026-2027';
$sem = '1';
foreach (['p005', 'P504'] as $tc) {
    echo "Sync $tc...\n";
    $r = cenlearn_sync_single_teacher($conn, $tc, $ay, $sem, 0);
    echo ($r['success'] ? 'OK' : 'FAIL') . ' ' . ($r['msg'] ?? '') . "\n";
    if (!empty($r['details'])) {
        foreach (array_slice($r['details'], 0, 15) as $d) {
            echo "  {$d['subject']} | {$d['section']} | stu={$d['students']} enrolled={$d['enrolled']}\n";
        }
    }
}
