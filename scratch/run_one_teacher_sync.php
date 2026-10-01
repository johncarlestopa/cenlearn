<?php
$teacher = $argv[1] ?? '';
if ($teacher === '') {
    fwrite(STDERR, "teacher required\n");
    exit(1);
}
session_start();
$_SESSION['user'] = [
    'user_code' => $teacher,
    'user_group' => 'TEACHER',
    'department' => 'IS',
];
$_POST['ay'] = '2026-2027';
$_POST['sem'] = '1';
$_POST['archive_old'] = '0';
$_POST['teacher_code'] = $teacher;
include __DIR__ . '/../system/teacher/sync_subjects.php';
