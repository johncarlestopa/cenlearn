<?php
if(session_status() === PHP_SESSION_NONE) session_start();
include '../includes/conn.php';
include '../includes/session.php';
include_once '../includes/programs.php';

$role   = strtoupper($user['user_group'] ?? '');
$myDept = strtoupper(trim($user['department'] ?? ''));

if(!in_array($role, ['ADMIN', 'SUPERADMIN']) || empty($myDept)){
    header('Location: ' . cenlearn_base_url() . '/dashboard'); exit;
}

$displayName = trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? ''));
if(empty($displayName)) $displayName = $user['username'] ?? 'Department Head';
$initials = strtoupper(substr($user['first_name'] ?? 'D', 0, 1) . substr($user['last_name'] ?? 'H', 0, 1));

$deptCourses = get_programs_for_department($myDept);
if(!empty($user['program_description'])){
    $customCourses = array_filter(array_map('trim', explode(',', $user['program_description'])));
    if(!empty($customCourses)) $deptCourses = array_unique(array_merge($deptCourses, $customCourses));
}

$deptEsc = $conn->real_escape_string($myDept);
$courseInSql = "'" . implode("','", array_map(function($c) use ($conn){ return $conn->real_escape_string($c); }, $deptCourses)) . "'";

// Fetch all students in this department's programs
$studentsQ = $conn->query("
    SELECT u.*, 
           (SELECT COUNT(DISTINCT cm.class_id) FROM class_members cm JOIN classes c ON cm.class_id = c.id WHERE cm.user_code = u.user_code AND (c.is_archived=0 OR c.is_archived IS NULL)) AS enrolled_classes
    FROM users u 
    WHERE u.user_group = 'STUDENT' AND (u.department = '$deptEsc' OR u.program_code IN ($courseInSql))
    ORDER BY u.program_code ASC, u.year_level ASC, u.last_name ASC, u.first_name ASC
");

$studentRows = [];
$totalStudents = 0;
$activeStudents = 0;
if($studentsQ){
    while($r = $studentsQ->fetch_assoc()){
        $studentRows[] = $r;
        $totalStudents++;
        if($r['is_active'] == 1) $activeStudents++;
    }
}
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

    .btn-sync-t {
      display: inline-flex; align-items: center; gap: 7px; padding: 9px 18px;
      background: linear-gradient(135deg, #10b981, #059669); color: #fff;
      border: none; border-radius: 10px; font-size: 13px; font-weight: 700;
      cursor: pointer; transition: all .18s ease; box-shadow: 0 4px 14px rgba(16,185,129,.25);
    }
    .btn-sync-t:hover { opacity: .92; transform: translateY(-1px); color: #fff; text-decoration: none; }

    .yl-pill { padding: 4px 10px; border-radius: 99px; font-size: 11px; font-weight: 700; display: inline-block; }
    .yl-1 { background: #dbeafe; color: #1e40af; }
    .yl-2 { background: #dcfce7; color: #166534; }
    .yl-3 { background: #fef9c3; color: #92400e; }
    .yl-4 { background: #fce7f3; color: #9d174d; }

    /* DataTables Enhancements */
    .dataTables_wrapper .dataTables_filter input {
      border: 1.5px solid #e2e8f0; border-radius: 8px; padding: 6px 12px; font-size: 13px;
    }
    .dataTables_wrapper .dataTables_filter input:focus {
      outline: none; border-color: #10b981; box-shadow: 0 0 0 3px rgba(16,185,129,.15);
    }
    .dataTables_wrapper .dataTables_length select {
      border: 1.5px solid #e2e8f0; border-radius: 8px; padding: 5px 8px; font-size: 13px;
    }
    .dataTables_wrapper { padding: 0 8px 12px; }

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
      .td-card { border-radius: 14px; margin-bottom: 16px; }
      .td-card-header { padding: 12px 14px; flex-direction: column; align-items: flex-start; gap: 8px; }
      .td-card-body { padding: 12px 8px; }
      .btn-sync-t { width: 100%; justify-content: center; padding: 8px 12px; font-size: 12px; }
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
      <li class="active"><a href="<?php echo cenlearn_base_url(); ?>/dept_students"><i class="fa fa-graduation-cap"></i> Department Students</a></li>
      <li><a href="<?php echo cenlearn_base_url(); ?>/dept_reports"><i class="fa fa-bar-chart"></i> Academic Reports</a></li>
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
        <h3>Department Student Directory</h3>
        <p>Enrolled students under <?php echo htmlspecialchars($myDept); ?> Department programs</p>
      </div>
    </div>
    <div class="td-topbar-actions" style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
      <span class="badge-cl badge-amber hidden-xs"><i class="fa fa-shield"></i> Programs: <?php echo htmlspecialchars(implode(', ', $deptCourses)); ?></span>
      <button class="btn-sync-t" onclick="openDeptSyncModal()"><i class="fa fa-refresh" id="deptSyncIcon"></i> Sync from TechnoPal</button>
    </div>
  </header>

  <div class="td-content">

    <!-- Profile Hero matching Teacher Dashboard -->
    <div class="profile-hero">
      <div class="ph-top">
        <div class="ph-avatar"><?php echo htmlspecialchars($initials); ?></div>
        <div class="ph-info">
          <h2>Department Student Directory</h2>
          <p>Supervise and track all enrolled student rosters across academic programs under <?php echo htmlspecialchars($myDept); ?> Department.</p>
          <div class="ph-badges">
            <span class="ph-badge"><i class="fa fa-shield"></i> Department Head</span>
            <span class="ph-badge"><i class="fa fa-building-o"></i> <?php echo htmlspecialchars($myDept); ?> Dept</span>
            <span class="ph-badge"><i class="fa fa-book"></i> <?php echo count($deptCourses); ?> Academic Programs</span>
          </div>
        </div>
      </div>
      <div class="ph-stats">
        <div class="ph-stat">
          <div class="ph-stat-num"><?php echo number_format($totalStudents); ?></div>
          <div class="ph-stat-lbl">Total Students</div>
        </div>
        <div class="ph-stat">
          <div class="ph-stat-num"><?php echo number_format($activeStudents); ?></div>
          <div class="ph-stat-lbl">Active Students</div>
        </div>
        <div class="ph-stat">
          <div class="ph-stat-num"><?php echo count($deptCourses); ?></div>
          <div class="ph-stat-lbl">Academic Programs</div>
        </div>
        <div class="ph-stat">
          <div class="ph-stat-num"><?php echo number_format($totalStudents - $activeStudents); ?></div>
          <div class="ph-stat-lbl">Inactive / Pending</div>
        </div>
      </div>
    </div>

    <!-- Students Table Card -->
    <div class="td-card">
      <div class="td-card-header">
        <h3><i class="fa fa-users" style="color:#10b981;"></i> Department Students Roster</h3>
        <span class="badge-cl badge-blue" style="font-weight:700;font-size:12px;padding:5px 12px;"><?php echo number_format($totalStudents); ?> Registered Students</span>
      </div>
      <div class="td-card-body" style="padding:16px 8px;">
        <div class="table-responsive" style="overflow-x:auto;width:100%;border:none;margin-bottom:0;">
          <table class="cl-table" id="studentsTable" style="width:100%;">
            <thead>
              <tr>
                <th style="width:40px;">#</th>
                <th>Student ID</th>
                <th>Student Name</th>
                <th>Program</th>
                <th>Year Level</th>
                <th>Section</th>
                <th>Enrolled Classes</th>
                <th>Status</th>
              </tr>
            </thead>
            <tbody>
              <?php
              $i = 1;
              $ylClass = [1=>'yl-1', 2=>'yl-2', 3=>'yl-3', 4=>'yl-4'];
              $ylLabel = [1=>'1st Year', 2=>'2nd Year', 3=>'3rd Year', 4=>'4th Year'];
              foreach($studentRows as $s):
                $fn = $s['first_name'] ?? '';
                $ln = $s['last_name'] ?? '';
                $fullName = trim("$ln, $fn");
                $yl = (int)($s['year_level'] ?? 0);
              ?>
              <tr>
                <td style="color:#94a3b8;font-weight:600;"><?php echo $i++; ?></td>
                <td style="font-family:monospace;font-weight:700;color:#0f172a;"><?php echo htmlspecialchars($s['user_code']); ?></td>
                <td>
                  <strong style="color:#0f172a;font-size:13.5px;"><?php echo htmlspecialchars($fullName ?: 'Student'); ?></strong>
                  <span style="display:block;font-size:11.5px;color:#64748b;margin-top:2px;"><?php echo htmlspecialchars($s['email_address'] ?: 'No email'); ?></span>
                </td>
                <td>
                  <span class="badge-cl badge-blue" style="font-weight:700;"><?php echo htmlspecialchars($s['program_code'] ?: '—'); ?></span>
                </td>
                <td>
                  <?php if($yl && isset($ylLabel[$yl])): ?>
                    <span class="yl-pill <?php echo $ylClass[$yl] ?? 'yl-1'; ?>"><?php echo $ylLabel[$yl]; ?></span>
                  <?php else: ?>
                    <span style="color:#94a3b8;">—</span>
                  <?php endif; ?>
                </td>
                <td><strong style="color:#334155;"><?php echo htmlspecialchars($s['section'] ?: '—'); ?></strong></td>
                <td>
                  <span class="badge-cl badge-slate"><i class="fa fa-book"></i> <?php echo (int)$s['enrolled_classes']; ?> classes</span>
                </td>
                <td>
                  <span class="<?php echo $s['is_active']==1 ? 'badge-cl badge-green' : 'badge-cl badge-red'; ?>">
                    <?php echo $s['is_active']==1 ? 'Active' : 'Inactive'; ?>
                  </span>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>

  </div>
  <footer class="cl-footer">CenLearn &bull; Department Head Supervision</footer>
</div>

<!-- Department Sync Modal -->
<div class="modal fade" id="deptSyncModal" tabindex="-1">
  <div class="modal-dialog modal-dialog-centered" style="max-width:520px;">
    <div class="modal-content" style="border-radius:18px;border:none;box-shadow:0 25px 50px -12px rgba(0,0,0,.25);overflow:hidden;">
      <div style="background:linear-gradient(135deg,#0a1f0f,#065f46);padding:24px 28px;color:#fff;">
        <div style="display:flex;align-items:center;justify-content:space-between;">
          <h4 style="margin:0;font-size:18px;font-weight:800;display:flex;align-items:center;gap:10px;">
            <i class="fa fa-refresh"></i> Sync Department from TechnoPal
          </h4>
          <button type="button" class="close" data-dismiss="modal" style="color:#fff;opacity:.8;font-size:22px;font-weight:300;">&times;</button>
        </div>
        <p style="margin:8px 0 0;font-size:12.5px;color:rgba(255,255,255,.8);line-height:1.5;">
          Synchronize subjects, class rosters, and detailed student enrollments for all faculty under the <strong><?php echo htmlspecialchars($myDept); ?> Department</strong>.
        </p>
      </div>
      <div style="padding:24px 28px;">
        <div id="deptSyncAlert" style="display:none;padding:12px 16px;border-radius:10px;font-size:13px;font-weight:500;margin-bottom:18px;"></div>
        
        <div class="form-group" style="margin-bottom:16px;">
          <label style="display:block;font-size:12.5px;font-weight:700;color:#334155;margin-bottom:6px;">Academic Year</label>
          <select id="dept_sync_ay" class="form-control" style="border-radius:9px;border:1.5px solid #e2e8f0;padding:8px 12px;font-size:13.5px;height:auto;">
            <?php
            $academicYears = get_academic_years($conn);
            foreach ($academicYears as $ayItem):
            ?>
              <option value="<?php echo htmlspecialchars($ayItem['year']); ?>" <?php echo $ayItem['is_current'] ? 'selected' : ''; ?>>
                <?php echo htmlspecialchars($ayItem['label']); ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>

        <div class="form-group" style="margin-bottom:20px;">
          <label style="display:block;font-size:12.5px;font-weight:700;color:#334155;margin-bottom:6px;">Semester</label>
          <select id="dept_sync_sem" class="form-control" style="border-radius:9px;border:1.5px solid #e2e8f0;padding:8px 12px;font-size:13.5px;height:auto;">
            <option value="1" selected>1st Semester</option>
            <option value="2">2nd Semester</option>
            <option value="Summer">Summer / Midyear</option>
          </select>
        </div>

        <div style="display:flex;align-items:center;justify-content:flex-end;gap:10px;margin-top:20px;">
          <button type="button" class="btn btn-default" data-dismiss="modal" style="border-radius:9px;font-weight:600;padding:8px 18px;font-size:13px;">Cancel</button>
          <button type="button" id="btnStartDeptSync" onclick="performDeptSync()" style="display:inline-flex;align-items:center;gap:7px;padding:9px 20px;background:linear-gradient(135deg,#10b981,#059669);color:#fff;border:none;border-radius:9px;font-size:13px;font-weight:600;cursor:pointer;box-shadow:0 3px 10px rgba(16,185,129,.25);">
            <i class="fa fa-cloud-download"></i> Start Department Sync
          </button>
        </div>
      </div>
    </div>
  </div>
</div>

<script src="<?php echo cenlearn_base_url(); ?>/bower_components/jquery/dist/jquery.min.js"></script>
<script src="<?php echo cenlearn_base_url(); ?>/bower_components/bootstrap/dist/js/bootstrap.min.js"></script>
<script src="<?php echo cenlearn_base_url(); ?>/bower_components/datatables.net/js/jquery.dataTables.min.js"></script>
<script src="<?php echo cenlearn_base_url(); ?>/bower_components/datatables.net-bs/js/dataTables.bootstrap.min.js"></script>
<script>
$(document).ready(function(){
  $('#studentsTable').DataTable({ autoWidth:false, scrollX:true, pageLength:25 });
});

function openDeptSyncModal(){
  $('#deptSyncAlert').hide();
  $('#btnStartDeptSync').prop('disabled', false).html('<i class="fa fa-cloud-download"></i> Start Department Sync');
  $('#deptSyncModal').modal('show');
}

function performDeptSync(){
  var ay = $('#dept_sync_ay').val();
  var sem = $('#dept_sync_sem').val();
  var btn = $('#btnStartDeptSync');
  var alertBox = $('#deptSyncAlert');

  btn.prop('disabled', true).html('<i class="fa fa-spinner fa-spin"></i> Syncing with TechnoPal...');
  var syncUrl = '<?php echo cenlearn_base_url(); ?>/sync_subjects';

  $.ajax({
    url: syncUrl,
    type: 'POST',
    data: { ay: ay, sem: sem, sync_dept: 1, archive_old: 1 },
    dataType: 'json',
    timeout: 120000,
    success: function(res){
      if(res.success){
        alertBox.css('background', '#f0fdf4').css('color', '#166534').css('border', '1px solid #bbf7d0').html('<i class="fa fa-check-circle"></i> ' + res.msg).show();
        btn.html('<i class="fa fa-check"></i> Synced!').css('background', '#10b981');
        setTimeout(function(){
          $('#deptSyncModal').modal('hide');
          location.reload();
        }, 1500);
      } else {
        btn.prop('disabled', false).html('<i class="fa fa-cloud-download"></i> Start Department Sync');
        alertBox.css('background', '#fef2f2').css('color', '#991b1b').css('border', '1px solid #fecaca').html('<i class="fa fa-exclamation-circle"></i> ' + (res.msg || 'Sync failed.')).show();
      }
    },
    error: function(xhr, status, err){
      btn.prop('disabled', false).html('<i class="fa fa-cloud-download"></i> Start Department Sync');
      var errMsg = 'Synchronization failed. Please check network connection.';
      if (status === 'timeout') {
        errMsg = 'Sync timed out. TechnoPal is taking longer than expected to respond. Please try again.';
      } else if (xhr && xhr.responseJSON && xhr.responseJSON.msg) {
        errMsg = xhr.responseJSON.msg;
      }
      alertBox.css('background', '#fef2f2').css('color', '#991b1b').css('border', '1px solid #fecaca').html('<i class="fa fa-exclamation-circle"></i> ' + errMsg).show();
    }
  });
}

function openSidebar(){ document.getElementById('sidebar').classList.add('open'); document.getElementById('sidebarOverlay').classList.add('active'); }
function closeSidebar(){ document.getElementById('sidebar').classList.remove('open'); document.getElementById('sidebarOverlay').classList.remove('active'); }
</script>
</body>
</html>
