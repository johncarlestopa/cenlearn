<?php
if(session_status() === PHP_SESSION_NONE) session_start();
include '../includes/conn.php';
include '../includes/session.php';

$role   = strtoupper($user['user_group'] ?? '');
$myDept = strtoupper(trim($user['department'] ?? ''));

if(!in_array($role, ['ADMIN', 'SUPERADMIN']) || empty($myDept)){
    header('Location: ' . cenlearn_base_url() . '/dashboard'); exit;
}

$deptEsc = $conn->real_escape_string($myDept);

include_once '../includes/programs.php';

// Get programs mapped to this department
$assignedPrograms = function_exists('get_programs_for_department') ? get_programs_for_department($myDept) : [$myDept];
if(!empty($user['program_description'])) {
    $dbProgs = array_filter(array_map('trim', explode(',', $user['program_description'])));
    if(!empty($dbProgs)) {
        $assignedPrograms = array_unique(array_merge($assignedPrograms, $dbProgs));
    }
}

$deptNames = [
    'IS'   => 'Information Systems / Technology',
    'CRIM' => 'Criminology & Criminal Justice',
    'EDUC' => 'Teacher Education & Pedagogy',
    'ART'  => 'Arts, Sciences & Office Administration'
];
$deptFullName = $deptNames[$myDept] ?? ($myDept . ' Department');

// Filter by program if selected
$selectedProg = isset($_GET['program']) ? trim($_GET['program']) : 'ALL';
$selectedProgEsc = $conn->real_escape_string($selectedProg);

// Build program condition for classes
$progEscList = array_map(function($p) use ($conn) { return "'" . $conn->real_escape_string($p) . "'"; }, $assignedPrograms);
$progCondition = !empty($progEscList) ? "(c.program_code IN (" . implode(',', $progEscList) . ") OR u.department = '$deptEsc')" : "u.department = '$deptEsc'";

// 1. Overall stats and class list for Department
$classesQuery = "
    SELECT c.id, c.class_name, c.subject, c.section, c.year_level, c.program_code, c.teacher_code,
           u.first_name, u.last_name, u.email_address,
           (SELECT COUNT(DISTINCT cm.user_code) FROM class_members cm WHERE cm.class_id = c.id) AS enrolled_count,
           (SELECT COUNT(*) FROM quizzes q WHERE q.class_id = c.id) AS quiz_count,
           (SELECT COUNT(*) FROM quiz_submissions qs JOIN quizzes q ON qs.quiz_id = q.id WHERE q.class_id = c.id) AS quiz_attempts_count,
           (SELECT COUNT(*) FROM assignments a WHERE a.class_id = c.id) AS assignment_count,
           (SELECT COUNT(*) FROM assignment_submissions asub JOIN assignments a ON asub.assignment_id = a.id WHERE a.class_id = c.id) AS assignment_sub_count
    FROM classes c
    JOIN users u ON c.teacher_code = u.user_code
    WHERE $progCondition
      AND (c.is_archived = 0 OR c.is_archived IS NULL)
      AND (c.is_subject_only = 0 OR c.is_subject_only IS NULL)
";

if($selectedProg !== 'ALL' && !empty($selectedProg)) {
    $classesQuery .= " AND (c.program_code = '$selectedProgEsc' OR c.section LIKE '%$selectedProgEsc%') ";
}

$classesQuery .= " ORDER BY CAST(NULLIF(c.year_level, '') AS UNSIGNED) DESC, c.year_level DESC, c.section ASC, c.class_name ASC";
$classesRes = $conn->query($classesQuery);

$classList = [];
$totalClasses = 0;
$totalEnrolledStudents = 0;
$totalQuizzes = 0;
$totalQuizAttempts = 0;
$totalAssignments = 0;
$totalAssignmentSubmissions = 0;

if($classesRes){
    while($row = $classesRes->fetch_assoc()){
        $classList[] = $row;
        $totalClasses++;
        $totalEnrolledStudents += intval($row['enrolled_count']);
        $totalQuizzes += intval($row['quiz_count']);
        $totalQuizAttempts += intval($row['quiz_attempts_count']);
        $totalAssignments += intval($row['assignment_count']);
        $totalAssignmentSubmissions += intval($row['assignment_sub_count']);
    }
}

// 2. Faculty Performance Summary
$facultySummaryQ = $conn->query("
    SELECT u.user_code, u.first_name, u.last_name, u.email_address,
           COUNT(DISTINCT c.id) AS active_classes,
           COUNT(DISTINCT cm.user_code) AS unique_students,
           (SELECT COUNT(*) FROM quizzes q JOIN classes cl ON q.class_id = cl.id WHERE cl.teacher_code = u.user_code AND (cl.is_archived=0 OR cl.is_archived IS NULL) AND (cl.is_subject_only=0 OR cl.is_subject_only IS NULL)) AS dept_quizzes,
           (SELECT COUNT(*) FROM assignments a JOIN classes cl ON a.class_id = cl.id WHERE cl.teacher_code = u.user_code AND (cl.is_archived=0 OR cl.is_archived IS NULL) AND (cl.is_subject_only=0 OR cl.is_subject_only IS NULL)) AS dept_assignments,
           (SELECT COUNT(*) FROM quiz_submissions qs JOIN quizzes q ON qs.quiz_id = q.id JOIN classes cl ON q.class_id = cl.id WHERE cl.teacher_code = u.user_code AND (cl.is_archived=0 OR cl.is_archived IS NULL) AND (cl.is_subject_only=0 OR cl.is_subject_only IS NULL)) AS student_quiz_subs,
           (SELECT COUNT(*) FROM assignment_submissions asub JOIN assignments a ON asub.assignment_id = a.id JOIN classes cl ON a.class_id = cl.id WHERE cl.teacher_code = u.user_code AND (cl.is_archived=0 OR cl.is_archived IS NULL) AND (cl.is_subject_only=0 OR cl.is_subject_only IS NULL)) AS student_assign_subs
    FROM users u
    LEFT JOIN classes c ON u.user_code = c.teacher_code AND (c.is_archived=0 OR c.is_archived IS NULL) AND (c.is_subject_only=0 OR c.is_subject_only IS NULL)
    LEFT JOIN class_members cm ON c.id = cm.class_id
    WHERE u.department = '$deptEsc' AND u.user_group IN ('TEACHER', 'ADMIN')
    GROUP BY u.user_code
    ORDER BY u.last_name ASC, u.first_name ASC
");

$facultyStats = [];
if($facultySummaryQ){
    while($fr = $facultySummaryQ->fetch_assoc()){
        $facultyStats[] = $fr;
    }
}

$initials = $user['initials'] ?? (strtoupper(substr($user['first_name'] ?? 'T',0,1).substr($user['last_name'] ?? 'U',0,1)) ?: 'DH');
$displayName = $user['display_name'] ?? (trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')) ?: ($user['user_code'] ?? 'Dept Head'));
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no">
  <title>CenLearn — Bago City College</title>
  <link rel="icon" type="image/png" sizes="32x32" href="<?php echo cenlearn_base_url(); ?>/dist/img/favicon-32x32.png">
  <link rel="icon" type="image/png" sizes="16x16" href="<?php echo cenlearn_base_url(); ?>/dist/img/favicon-16x16.png">
  <link rel="shortcut icon" href="<?php echo cenlearn_base_url(); ?>/dist/img/favicon.ico">
  <link rel="apple-touch-icon" href="<?php echo cenlearn_base_url(); ?>/dist/img/favicon.png">
  <link rel="stylesheet" href="<?php echo cenlearn_base_url(); ?>/bower_components/bootstrap/dist/css/bootstrap.min.css">
  <link rel="stylesheet" href="<?php echo cenlearn_base_url(); ?>/bower_components/font-awesome/css/font-awesome.min.css">
  <link rel="stylesheet" href="<?php echo cenlearn_base_url(); ?>/dist/css/cenlearn.css">
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="<?php echo cenlearn_base_url(); ?>/dist/css/cenlearn-teacher-ui.css?v=2.8">
  <link rel="stylesheet" href="<?php echo cenlearn_base_url(); ?>/bower_components/datatables.net-bs/css/dataTables.bootstrap.min.css">
  <style>
    *, *::before, *::after { box-sizing: border-box; }
    html, body {
      font-family: 'Plus Jakarta Sans', 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
      background: #f8fafc;
      color: #0f172a;
      overflow-x: hidden;
      width: 100%;
      max-width: 100vw;
    }

    .td-sidebar {
      position: fixed; top: 0; left: 0; width: 240px; height: 100vh;
      background: linear-gradient(180deg, #0a1f0f 0%, #0d3320 55%, #065f46 100%);
      display: flex; flex-direction: column; z-index: 1050;
      transition: transform .25s cubic-bezier(.4,0,.2,1); transform: translateX(-240px);
      box-shadow: 4px 0 24px rgba(0,0,0,.15);
    }
    .td-sidebar.open { transform: translateX(0); }
    @media(min-width:901px){ .td-sidebar { transform: translateX(0); } }

    .sb-brand { padding: 22px 20px 18px; border-bottom: 1px solid rgba(255,255,255,.08); display: flex; align-items: center; gap: 12px; }
    .sb-logo { width: 40px; height: 40px; border-radius: 12px; background: linear-gradient(135deg, #10b981, #059669); display: flex; align-items: center; justify-content: center; color: #fff; font-size: 19px; box-shadow: 0 4px 14px rgba(16,185,129,.35); flex-shrink: 0; }
    .sb-brand h2 { font-size: 17px; font-weight: 800; color: #fff; margin: 0; line-height: 1.2; letter-spacing: -0.2px; }
    .sb-brand h2 span { color: #6ee7b7; }
    .sb-brand p { font-size: 11px; color: rgba(255,255,255,.5); margin: 3px 0 0; }

    .sb-nav { flex: 1; padding: 16px 12px; overflow-y: auto; }
    .sb-section { font-size: 10.5px; font-weight: 700; text-transform: uppercase; letter-spacing: .8px; color: rgba(255,255,255,.4); padding: 0 10px 8px; margin-top: 10px; }
    .sb-nav ul { list-style: none; padding: 0; margin: 0; }
    .sb-nav li a { display: flex; align-items: center; gap: 11px; padding: 10px 14px; border-radius: 10px; color: rgba(255,255,255,.75); font-size: 13px; font-weight: 600; text-decoration: none; transition: all .18s; margin-bottom: 3px; }
    .sb-nav li a:hover { background: rgba(255,255,255,.09); color: #fff; transform: translateX(2px); }
    .sb-nav li.active a { background: linear-gradient(135deg, #10b981, #059669); color: #fff; box-shadow: 0 4px 12px rgba(16,185,129,.35); font-weight: 700; }

    .sb-footer {
      padding: 14px 16px;
      border-top: 1px solid rgba(255,255,255,.08);
      display: flex;
      flex-direction: column;
      gap: 12px;
      background: rgba(0,0,0,.15);
    }
    .sb-user { display: flex; align-items: center; gap: 10px; width: 100%; min-width: 0; }
    .sb-av {
      width: 38px; height: 38px; border-radius: 10px;
      background: linear-gradient(135deg, #10b981, #059669);
      color: #fff; font-size: 13px; font-weight: 800;
      display: flex; align-items: center; justify-content: center; flex-shrink: 0;
    }
    .sb-meta { min-width: 0; flex: 1; }
    .sb-meta strong { display: block; font-size: 13px; font-weight: 700; color: #fff; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .sb-meta span { font-size: 11px; color: #6ee7b7; font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; display: block; }
    
    .sb-out {
      display: flex !important;
      align-items: center;
      justify-content: center;
      gap: 8px;
      width: 100%;
      padding: 10px 14px;
      border-radius: 9px;
      background: rgba(239, 68, 68, 0.15);
      border: 1px solid rgba(239, 68, 68, 0.3);
      color: #fca5a5 !important;
      font-size: 13px;
      font-weight: 700;
      text-decoration: none !important;
      transition: all .2s ease;
      cursor: pointer;
    }
    .sb-out::after { display: none !important; }
    .sb-out:hover {
      background: rgba(239, 68, 68, 0.3) !important;
      color: #ffffff !important;
      border-color: rgba(239, 68, 68, 0.5);
    }
    .sb-out span { color: #f87171 !important; font-weight: 700 !important; }
    .sb-out:hover span { color: #ffffff !important; }

    .td-main {
      margin-left: 0;
      min-height: 100vh;
      display: flex;
      flex-direction: column;
      transition: margin-left .25s cubic-bezier(.4,0,.2,1);
      width: 100%;
      max-width: 100vw;
      overflow-x: hidden;
    }
    @media(min-width:901px){ .td-main { margin-left: 240px; width: calc(100% - 240px); } }

    .td-topbar {
      background: #fff;
      border-bottom: 1px solid #e2e8f0;
      padding: 14px 28px;
      display: flex;
      align-items: center;
      justify-content: space-between;
      position: sticky;
      top: 0;
      z-index: 100;
      box-shadow: 0 1px 3px rgba(0,0,0,.03);
    }
    .td-topbar-title h3 { margin: 0; font-size: 18px; font-weight: 800; color: #0f172a; letter-spacing: -0.3px; }
    .td-topbar-title p { margin: 2px 0 0; font-size: 12px; color: #64748b; }
    .cl-hamburger {
      background: #f1f5f9; border: 1px solid #e2e8f0; font-size: 16px; color: #1e293b;
      cursor: pointer; padding: 8px 12px; border-radius: 9px; margin-right: 8px;
      display: inline-flex; align-items: center; justify-content: center;
    }
    @media(min-width:901px){ .cl-hamburger { display: none; } }

    .td-content { padding: 24px 28px; flex: 1; width: 100%; max-width: 100%; }

    /* Emerald Profile Hero */
    .profile-hero {
      background: linear-gradient(135deg, #0a1f0f 0%, #0d3320 50%, #10b981 100%);
      border-radius: 20px;
      padding: 24px 28px;
      color: #fff;
      margin-bottom: 24px;
      position: relative;
      overflow: hidden;
      box-shadow: 0 10px 25px -5px rgba(16,185,129,.25), 0 8px 10px -6px rgba(16,185,129,.2);
    }
    .profile-hero::before {
      content: '';
      position: absolute;
      top: -50px;
      right: -50px;
      width: 220px;
      height: 220px;
      background: radial-gradient(circle, rgba(255,255,255,.12) 0%, transparent 70%);
      border-radius: 50%;
      pointer-events: none;
    }
    .ph-top {
      display: flex;
      align-items: center;
      gap: 20px;
      position: relative;
      z-index: 1;
      flex-wrap: wrap;
    }
    .ph-avatar {
      width: 64px;
      height: 64px;
      border-radius: 18px;
      background: rgba(255,255,255,.15);
      backdrop-filter: blur(8px);
      border: 2px solid rgba(255,255,255,.3);
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 24px;
      font-weight: 800;
      color: #fff;
      box-shadow: 0 4px 15px rgba(0,0,0,.2);
      flex-shrink: 0;
    }
    .ph-info { flex: 1; min-width: 220px; }
    .ph-info h2 {
      font-size: 22px;
      font-weight: 800;
      color: #fff;
      margin: 0 0 6px;
      letter-spacing: -0.3px;
    }
    .ph-info p {
      font-size: 13px;
      color: rgba(255,255,255,.85);
      margin: 0 0 10px;
      line-height: 1.4;
    }
    .ph-badges {
      display: flex;
      flex-wrap: wrap;
      gap: 8px;
      align-items: center;
    }
    .ph-badge {
      display: inline-flex;
      align-items: center;
      gap: 6px;
      padding: 4px 12px;
      border-radius: 99px;
      background: rgba(255,255,255,.15);
      border: 1px solid rgba(255,255,255,.25);
      font-size: 11.5px;
      font-weight: 600;
      color: #fff;
      backdrop-filter: blur(4px);
    }
    .ph-stats {
      display: grid;
      grid-template-columns: repeat(4, 1fr);
      gap: 12px;
      margin-top: 20px;
      padding-top: 20px;
      border-top: 1px solid rgba(255,255,255,.12);
      position: relative;
      z-index: 1;
    }
    .ph-stat {
      background: rgba(255,255,255,.1);
      backdrop-filter: blur(6px);
      border: 1px solid rgba(255,255,255,.15);
      border-radius: 12px;
      padding: 12px 14px;
      text-align: center;
      transition: transform .2s;
    }
    .ph-stat:hover { transform: translateY(-2px); background: rgba(255,255,255,.15); }
    .ph-stat-num { font-size: 22px; font-weight: 800; color: #fff; line-height: 1.1; }
    .ph-stat-lbl { font-size: 11px; color: rgba(255,255,255,.8); font-weight: 600; margin-top: 4px; }

    /* Modern Filter Bar */
    .filter-bar {
      background: #fff; border-radius: 16px; border: 1px solid #e2e8f0;
      padding: 14px 20px; margin-bottom: 24px; display: flex; align-items: center;
      justify-content: space-between; flex-wrap: wrap; gap: 12px;
      box-shadow: 0 2px 10px rgba(0,0,0,.03);
    }
    .filter-group { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
    .filter-select {
      padding: 8px 14px; border-radius: 9px; border: 1.5px solid #cbd5e1;
      font-size: 13px; font-weight: 600; color: #334155; background: #f8fafc;
    }
    .filter-select:focus { outline: none; border-color: #10b981; }
    
    .btn-print {
      display: inline-flex; align-items: center; gap: 7px;
      padding: 8px 16px; border-radius: 9px; font-size: 13px; font-weight: 700;
      background: #f1f5f9; color: #334155; border: 1.5px solid #cbd5e1;
      cursor: pointer; transition: all .15s ease;
    }
    .btn-print:hover { background: #e2e8f0; color: #0f172a; text-decoration: none; }

    /* Modern Card Layout */
    .td-card {
      background: #fff;
      border-radius: 18px;
      border: 1px solid #e2e8f0;
      box-shadow: 0 4px 20px -2px rgba(0,0,0,.05);
      overflow: hidden;
      margin-bottom: 24px;
    }
    .td-card-header {
      padding: 18px 24px;
      border-bottom: 1px solid #f1f5f9;
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 14px;
      flex-wrap: wrap;
    }
    .td-card-header h3 {
      margin: 0;
      font-size: 16px;
      font-weight: 800;
      color: #0f172a;
      display: flex;
      align-items: center;
      gap: 8px;
    }
    .td-card-body { padding: 20px 24px; }

    .table-modern { width: 100%; border-collapse: collapse; font-size: 13px; }
    .table-modern th { background: #f8fafc; color: #475569; font-weight: 700; text-transform: uppercase; font-size: 11px; letter-spacing: .5px; padding: 12px 14px; border-bottom: 2px solid #e2e8f0; }
    .table-modern td { padding: 12px 14px; border-bottom: 1px solid #f1f5f9; vertical-align: middle; color: #1e293b; }
    .table-modern tr:hover td { background: #f8fafc; }

    .badge-sub { display: inline-flex; align-items: center; padding: 3px 8px; border-radius: 6px; font-size: 11px; font-weight: 700; background: #e0e7ff; color: #4338ca; }
    .badge-prog { display: inline-flex; align-items: center; padding: 3px 8px; border-radius: 6px; font-size: 11px; font-weight: 700; background: #fef3c7; color: #92400e; }

    /* Mobile Responsiveness & Auto Small Resize */
    @media(max-width: 900px) {
      .td-content { padding: 18px 16px; }
      .td-topbar { padding: 12px 18px; }
      .profile-hero { padding: 20px 20px; }
    }

    @media(max-width: 540px) {
      .td-topbar {
        padding: 10px 14px;
        flex-direction: column;
        align-items: flex-start;
        gap: 10px;
      }
      .td-topbar-actions {
        width: 100%;
        display: flex;
        justify-content: space-between;
        align-items: center;
      }
      .td-content { padding: 12px 10px; }
      .profile-hero {
        padding: 16px 14px;
        border-radius: 14px;
        margin-bottom: 16px;
      }
      .ph-top { gap: 12px; }
      .ph-avatar { width: 46px; height: 46px; border-radius: 12px; font-size: 17px; }
      .ph-info h2 { font-size: 17px; }
      .ph-info p { font-size: 11.5px; }
      .ph-badges { gap: 6px; }
      .ph-badge { font-size: 10.5px; padding: 3px 8px; }
      .ph-stats {
        grid-template-columns: repeat(2, 1fr);
        gap: 8px;
        margin-top: 14px;
        padding-top: 14px;
      }
      .ph-stat { padding: 8px 6px; border-radius: 9px; }
      .ph-stat-num { font-size: 17px; }
      .ph-stat-lbl { font-size: 9.5px; }
      .filter-bar { padding: 12px 14px; flex-direction: column; align-items: stretch; gap: 10px; }
      .filter-group { flex-direction: column; align-items: stretch; }
      .filter-select { width: 100%; }
      .btn-print { width: 100%; justify-content: center; }
      .td-card { border-radius: 14px; margin-bottom: 16px; }
      .td-card-header { padding: 12px 14px; flex-direction: column; align-items: flex-start; gap: 8px; }
      .td-card-body { padding: 12px 8px; }
    }

    @media print {
      .td-sidebar, .td-topbar, .filter-bar, .btn-print, .cl-hamburger, .sb-footer, .cl-sidebar-overlay { display: none !important; }
      .td-main { margin-left: 0 !important; width: 100% !important; }
      .td-content { padding: 0 !important; }
      .td-card { border: none !important; box-shadow: none !important; }
      .profile-hero { box-shadow: none !important; }
    }
  </style>
</head>
<body class="tch-ui">

<div class="cl-sidebar-overlay" id="sidebarOverlay" onclick="closeSidebar()"></div>

<aside class="td-sidebar" id="sidebar">
  <div class="sb-brand" style="padding:18px 16px 14px;border-bottom:1px solid rgba(255,255,255,.08);display:block;">
    <div style="display:flex;align-items:center;gap:10px;">
      <div class="sb-logo" style="width:38px;height:38px;border-radius:50%;background:transparent !important;box-shadow:none !important;border:none !important;outline:none !important;padding:0 !important;margin:0 !important;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0;">
        <img src="<?php echo cenlearn_base_url(); ?>/dist/img/cenlearn_logo.png?v=3.5" alt="CenLearn Logo" style="width:100%;height:100%;max-width:38px;max-height:38px;object-fit:contain;border-radius:50%;display:block;background:transparent !important;border:none !important;outline:none !important;box-shadow:none !important;">
      </div>
      <h2 style="margin:0;font-size:20px;font-weight:800;color:#fff;line-height:1;letter-spacing:-0.3px;">Cen<span style="color:#2ee59d;">Learn</span></h2>
    </div>
    <p style="margin:8px 0 0;font-size:10px;color:rgba(255,255,255,0.45);letter-spacing:0.5px;text-transform:uppercase;">Learning Management System</p>
  </div>
  <nav class="sb-nav">
    <div class="sb-section">Teacher Menu</div>
    <ul>
      <li><a href="<?php echo cenlearn_base_url(); ?>/dashboard"><i class="fa fa-th-large"></i> Dashboard</a></li>
      <li><a href="<?php echo cenlearn_base_url(); ?>/classes"><i class="fa fa-book"></i> Classes</a></li>
      <li><a href="<?php echo cenlearn_base_url(); ?>/quizzes"><i class="fa fa-question-circle"></i> Quizzes</a></li>
      <li><a href="<?php echo cenlearn_base_url(); ?>/question_bank"><i class="fa fa-cubes"></i> Question Bank</a></li>
      <li><a href="<?php echo cenlearn_base_url(); ?>/assignments"><i class="fa fa-database"></i> Assignments</a></li>
      <li><a href="<?php echo cenlearn_base_url(); ?>/attendance"><i class="fa fa-calendar-check-o"></i> Attendance</a></li>
      <li><a href="<?php echo cenlearn_base_url(); ?>/class_record"><i class="fa fa-table"></i> Class Record</a></li>
      <li><a href="<?php echo cenlearn_base_url(); ?>/subject_repository"><i class="fa fa-archive"></i> Subject Repository</a></li>
      <li><a href="<?php echo cenlearn_base_url(); ?>/meeting_room"><i class="fa fa-video-camera"></i> Meeting Room</a></li>
    </ul>

    <div class="sb-section" style="margin-top:16px;color:#fcd34d;"><i class="fa fa-shield"></i> Department Head</div>
    <ul>
      <li><a href="<?php echo cenlearn_base_url(); ?>/dept_overview"><i class="fa fa-tachometer"></i> Department Overview</a></li>
      <li><a href="<?php echo cenlearn_base_url(); ?>/dept_classes"><i class="fa fa-folder-open"></i> Records of Classes</a></li>
      <li><a href="<?php echo cenlearn_base_url(); ?>/dept_teachers"><i class="fa fa-users"></i> Department Teachers</a></li>
      <li><a href="<?php echo cenlearn_base_url(); ?>/dept_students"><i class="fa fa-graduation-cap"></i> Department Students</a></li>
      <li class="active"><a href="<?php echo cenlearn_base_url(); ?>/dept_reports"><i class="fa fa-bar-chart"></i> Academic Reports</a></li>
    </ul>
  </nav>
  <div class="sb-footer">
    <div class="sb-user">
      <div class="sb-av"><?php echo htmlspecialchars($initials); ?></div>
      <div class="sb-meta">
        <strong><?php echo htmlspecialchars($displayName); ?></strong>
        <span>Dept Head (<?php echo htmlspecialchars($myDept); ?>)</span>
      </div>
    </div>
    <a href="<?php echo cenlearn_base_url(); ?>/logout" class="sb-out" title="Sign Out">
      <i class="fa fa-sign-out"></i> <span>Log Out</span>
    </a>
  </div>
</aside>

<div class="td-main">
  <header class="td-topbar">
    <div style="display:flex;align-items:center;gap:12px;">
      <button class="cl-hamburger" onclick="openSidebar()" aria-label="Menu"><i class="fa fa-bars"></i></button>
      <div class="td-topbar-title">
        <h3>Academic Analytics &amp; Reports</h3>
        <p><?php echo htmlspecialchars($deptFullName); ?> &bull; Generated <?php echo date('F j, Y'); ?></p>
      </div>
    </div>
    <div class="td-topbar-actions">
      <button onclick="window.print()" class="btn-print"><i class="fa fa-print"></i> Print / Save PDF</button>
    </div>
  </header>

  <div class="td-content">

    <!-- Profile Hero matching Teacher Dashboard -->
    <div class="profile-hero">
      <div class="ph-top">
        <div class="ph-avatar"><?php echo htmlspecialchars($initials); ?></div>
        <div class="ph-info">
          <h2><?php echo htmlspecialchars($myDept); ?> Academic Engagement &amp; Assessment Report</h2>
          <p>Comprehensive analytical overview of teaching activities, assessments deployed, and student engagement across department courses.</p>
          <div class="ph-badges">
            <span class="ph-badge"><i class="fa fa-shield"></i> Department Head</span>
            <span class="ph-badge"><i class="fa fa-building-o"></i> <?php echo htmlspecialchars($myDept); ?> Dept</span>
            <span class="ph-badge"><i class="fa fa-calendar"></i> <?php echo date('M j, Y'); ?></span>
          </div>
        </div>
      </div>
      <div class="ph-stats">
        <div class="ph-stat">
          <div class="ph-stat-num"><?php echo number_format($totalClasses); ?></div>
          <div class="ph-stat-lbl">Active Classes</div>
        </div>
        <div class="ph-stat">
          <div class="ph-stat-num"><?php echo number_format($totalEnrolledStudents); ?></div>
          <div class="ph-stat-lbl">Total Enrollments</div>
        </div>
        <div class="ph-stat">
          <div class="ph-stat-num"><?php echo number_format($totalQuizzes); ?></div>
          <div class="ph-stat-lbl">Quizzes (<?php echo number_format($totalQuizAttempts); ?> Subs)</div>
        </div>
        <div class="ph-stat">
          <div class="ph-stat-num"><?php echo number_format($totalAssignments); ?></div>
          <div class="ph-stat-lbl">Assignments (<?php echo number_format($totalAssignmentSubmissions); ?> Subs)</div>
        </div>
      </div>
    </div>

    <!-- Filter Bar -->
    <div class="filter-bar">
      <form method="GET" class="filter-group">
        <label style="margin:0;font-size:12.5px;font-weight:700;color:#475569;"><i class="fa fa-filter" style="color:#10b981;"></i> Program / Course Filter:</label>
        <select name="program" class="filter-select" onchange="this.form.submit()">
          <option value="ALL" <?php echo ($selectedProg === 'ALL') ? 'selected' : ''; ?>>All Department Programs</option>
          <?php foreach($assignedPrograms as $p): ?>
            <option value="<?php echo htmlspecialchars($p); ?>" <?php echo ($selectedProg === $p) ? 'selected' : ''; ?>>
              <?php echo htmlspecialchars($p); ?>
            </option>
          <?php endforeach; ?>
        </select>
      </form>
      <div style="font-size:12px;color:#64748b;font-weight:600;">
        Showing <strong><?php echo $totalClasses; ?></strong> Active Subject Classes
      </div>
    </div>

    <!-- Classes Performance Card -->
    <div class="td-card">
      <div class="td-card-header">
        <h3><i class="fa fa-table" style="color:#10b981;"></i> Subject Class Performance &amp; Assessment Breakdown</h3>
        <span class="badge-cl badge-blue" style="font-weight:700;font-size:12px;padding:5px 12px;"><?php echo number_format($totalClasses); ?> Classes</span>
      </div>
      <div class="td-card-body" style="padding:16px 8px;">
        <div class="table-responsive" style="overflow-x:auto;width:100%;border:none;margin-bottom:0;">
          <table class="table-modern" id="classesTable" style="width:100%;">
            <thead>
              <tr>
                <th>Subject / Course</th>
                <th>Year &amp; Section</th>
                <th>Program</th>
                <th>Assigned Teacher</th>
                <th style="text-align:center;">Students</th>
                <th style="text-align:center;">Quizzes (Attempts)</th>
                <th style="text-align:center;">Assignments (Returns)</th>
                <th style="text-align:center;">Status</th>
              </tr>
            </thead>
            <tbody>
              <?php if(empty($classList)): ?>
                <tr><td colspan="8" style="text-align:center;color:#94a3b8;padding:24px;">No class records found for the selected filter.</td></tr>
              <?php else: ?>
                <?php foreach($classList as $c): 
                  $tName = trim(($c['first_name'] ?? '') . ' ' . ($c['last_name'] ?? '')) ?: $c['teacher_code'];
                  $activityCount = intval($c['quiz_count']) + intval($c['assignment_count']);
                  $subTotal = intval($c['quiz_attempts_count']) + intval($c['assignment_sub_count']);
                  $secText = '';
                  if(!empty($c['year_level']) && !empty($c['section'])){
                    $secText = 'Year ' . $c['year_level'] . ' - Sec ' . $c['section'];
                  } elseif(!empty($c['section'])){
                    $secText = 'Sec ' . $c['section'];
                  } else {
                    $secText = 'Section N/A';
                  }
                ?>
                <tr>
                  <td>
                    <strong style="color:#0f172a;"><?php echo htmlspecialchars($c['class_name'] ?: $c['subject']); ?></strong>
                    <?php if(!empty($c['subject']) && $c['subject'] !== $c['class_name']): ?>
                      <div style="font-size:11px;color:#64748b;font-weight:600;"><?php echo htmlspecialchars($c['subject']); ?></div>
                    <?php endif; ?>
                  </td>
                  <td>
                    <span style="font-size:12.5px;font-weight:600;color:#334155;"><?php echo htmlspecialchars($secText); ?></span>
                  </td>
                  <td>
                    <span class="badge-prog"><?php echo htmlspecialchars($c['program_code'] ?: 'GEN'); ?></span>
                  </td>
                  <td>
                    <div style="font-weight:700;color:#0f172a;"><?php echo htmlspecialchars($tName); ?></div>
                  </td>
                  <td style="text-align:center;">
                    <strong style="color:#0f172a;"><?php echo number_format($c['enrolled_count']); ?></strong>
                  </td>
                  <td style="text-align:center;">
                    <span class="badge-sub"><?php echo number_format($c['quiz_count']); ?></span>
                    <span style="font-size:11.5px;color:#64748b;margin-left:4px;">(<?php echo number_format($c['quiz_attempts_count']); ?>)</span>
                  </td>
                  <td style="text-align:center;">
                    <span class="badge-sub" style="background:#fef3c7;color:#92400e;"><?php echo number_format($c['assignment_count']); ?></span>
                    <span style="font-size:11.5px;color:#64748b;margin-left:4px;">(<?php echo number_format($c['assignment_sub_count']); ?>)</span>
                  </td>
                  <td style="text-align:center;">
                    <?php if($activityCount > 0): ?>
                      <span style="display:inline-block;padding:4px 10px;border-radius:99px;background:#dcfce7;color:#15803d;font-size:11px;font-weight:700;">
                        Active (<?php echo $activityCount; ?> items)
                      </span>
                    <?php else: ?>
                      <span style="display:inline-block;padding:4px 10px;border-radius:99px;background:#f1f5f9;color:#64748b;font-size:11px;font-weight:600;">
                        Pending Setup
                      </span>
                    <?php endif; ?>
                  </td>
                </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>

    <!-- Faculty Teaching Output Card -->
    <div class="td-card">
      <div class="td-card-header">
        <h3><i class="fa fa-users" style="color:#10b981;"></i> Department Faculty Productivity &amp; Assessment Output</h3>
        <span class="badge-cl badge-blue" style="font-weight:700;font-size:12px;padding:5px 12px;"><?php echo count($facultyStats); ?> Faculty Members</span>
      </div>
      <div class="td-card-body" style="padding:16px 8px;">
        <div class="table-responsive" style="overflow-x:auto;width:100%;border:none;margin-bottom:0;">
          <table class="table-modern" style="width:100%;">
            <thead>
              <tr>
                <th>Faculty Member</th>
                <th style="text-align:center;">Active Classes</th>
                <th style="text-align:center;">Total Students</th>
                <th style="text-align:center;">Quizzes Deployed</th>
                <th style="text-align:center;">Quiz Attempts</th>
                <th style="text-align:center;">Assignments</th>
                <th style="text-align:center;">Assignment Returns</th>
              </tr>
            </thead>
            <tbody>
              <?php if(empty($facultyStats)): ?>
                <tr><td colspan="7" style="text-align:center;color:#94a3b8;padding:24px;">No faculty records found in this department.</td></tr>
              <?php else: ?>
                <?php foreach($facultyStats as $f): 
                  $fName = trim(($f['first_name'] ?? '') . ' ' . ($f['last_name'] ?? '')) ?: 'Faculty Member';
                ?>
                <tr>
                  <td>
                    <strong style="color:#0f172a;font-size:13.5px;"><?php echo htmlspecialchars($fName); ?></strong>
                    <?php if(!empty($f['email_address'])): ?>
                      <div style="font-size:11.5px;color:#64748b;"><?php echo htmlspecialchars($f['email_address']); ?></div>
                    <?php endif; ?>
                  </td>
                  <td style="text-align:center;">
                    <strong style="color:#2563eb;"><?php echo number_format($f['active_classes']); ?></strong>
                  </td>
                  <td style="text-align:center;">
                    <strong style="color:#0f172a;"><?php echo number_format($f['unique_students']); ?></strong>
                  </td>
                  <td style="text-align:center;">
                    <span class="badge-sub"><?php echo number_format($f['dept_quizzes']); ?></span>
                  </td>
                  <td style="text-align:center;">
                    <?php echo number_format($f['student_quiz_subs']); ?>
                  </td>
                  <td style="text-align:center;">
                    <span class="badge-sub" style="background:#fef3c7;color:#92400e;"><?php echo number_format($f['dept_assignments']); ?></span>
                  </td>
                  <td style="text-align:center;">
                    <?php echo number_format($f['student_assign_subs']); ?>
                  </td>
                </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>

  </div>
  <footer class="cl-footer">CenLearn &bull; Department Head Supervision</footer>
</div>

<script src="<?php echo cenlearn_base_url(); ?>/bower_components/jquery/dist/jquery.min.js"></script>
<script src="<?php echo cenlearn_base_url(); ?>/bower_components/bootstrap/dist/js/bootstrap.min.js"></script>
<script src="<?php echo cenlearn_base_url(); ?>/bower_components/datatables.net/js/jquery.dataTables.min.js"></script>
<script src="<?php echo cenlearn_base_url(); ?>/bower_components/datatables.net-bs/js/dataTables.bootstrap.min.js"></script>
<script>
  function openSidebar(){
    document.getElementById('sidebar').classList.add('open');
    document.getElementById('sidebarOverlay').classList.add('active');
  }
  function closeSidebar(){
    document.getElementById('sidebar').classList.remove('open');
    document.getElementById('sidebarOverlay').classList.remove('active');
  }

  $(document).ready(function(){
    $('#classesTable').DataTable({
      "paging": true,
      "lengthChange": true,
      "searching": true,
      "ordering": true,
      "info": true,
      "autoWidth": false,
      "pageLength": 10
    });
  });
</script>
</body>
</html>
