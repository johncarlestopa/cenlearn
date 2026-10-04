<?php
/**
 * One-click TechnoPal Refresh for the logged-in teacher.
 * Academic Year + Semester are detected automatically from TechnoPal (no manual input).
 */
if (session_status() === PHP_SESSION_NONE) session_start();
header('Content-Type: application/json; charset=utf-8');

if (empty($_SESSION['user'])) {
    echo json_encode(['success' => false, 'msg' => 'Authentication required. Please log in.']);
    exit;
}
$user = $_SESSION['user'];
if (!in_array(strtoupper($user['user_group'] ?? ''), ['TEACHER', 'ADMIN'], true)) {
    echo json_encode(['success' => false, 'msg' => 'Only TechnoPal faculty accounts can refresh classes.']);
    exit;
}

set_time_limit(180);
require_once __DIR__ . '/../includes/conn.php';
include_once __DIR__ . '/../includes/programs.php';
require_once __DIR__ . '/../includes/technopal_autosync.php';

$teacherCode = $user['user_code'] ?? '';
session_write_close(); // don't block other pages while syncing

$res = cenlearn_tp_autosync_teacher($conn, $teacherCode);

$ayName  = $res['academic_year_name'] ?? '';
$semName = $res['semester_name'] ?? '';
if (!empty($res['success'])) {
    $archived = (int)($res['archived_old_classes'] ?? 0) + (int)($res['archived_first_semester'] ?? 0);
    $res['msg'] = !empty($res['created_classes']) || !empty($res['updated_classes'])
        ? sprintf('Refreshed from TechnoPal (%s, %s): %d new, %d updated%s, %d student enrollments verified.',
            $ayName, $semName, (int)$res['created_classes'], (int)$res['updated_classes'],
            $archived ? ", $archived moved to archive" : '', (int)($res['total_enrolled'] ?? 0))
        : sprintf('No TechnoPal schedule found for your account in %s, %s.', $ayName, $semName);
}
echo json_encode($res);
