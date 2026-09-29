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

// ── AJAX Action: Transfer Department Leadership / Promote Teacher ───────────
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'transfer_dept_head') {
    header('Content-Type: application/json');

    $targetUc = trim($_POST['target_user_code'] ?? ($_POST['new_head_code'] ?? ''));
    if (!$targetUc) {
        echo json_encode(['success' => false, 'message' => 'Please select a valid teacher to promote.']);
        exit;
    }

    if ($targetUc === $user['user_code']) {
        echo json_encode(['success' => false, 'message' => 'You are already the Department Head for this department.']);
        exit;
    }

    $targetEsc = $conn->real_escape_string($targetUc);
    $chkQ = $conn->query("SELECT user_code, first_name, last_name, user_group FROM users WHERE user_code='$targetEsc' AND is_active=1 LIMIT 1");
    if (!$chkQ || $chkQ->num_rows === 0) {
        echo json_encode(['success' => false, 'message' => 'Teacher account not found or is currently inactive.']);
        exit;
    }
    $targetRow = $chkQ->fetch_assoc();
    $targetName = trim(($targetRow['first_name'] ?? '') . ' ' . ($targetRow['last_name'] ?? '')) ?: $targetUc;

    // Execute atomic role transfer: strictly 1 Department Head per department/course
    $conn->begin_transaction();
    try {
        $curUcEsc = $conn->real_escape_string($user['user_code']);

        // 1. Demote any current ADMIN(s) in this department back to TEACHER
        $conn->query("UPDATE users SET user_group='TEACHER' WHERE department='$deptEsc' AND user_group='ADMIN'");

        // 2. Demote the acting department head to TEACHER (if they were ADMIN)
        if ($role !== 'SUPERADMIN') {
            $conn->query("UPDATE users SET user_group='TEACHER' WHERE user_code='$curUcEsc'");
        }

        // 3. Promote target teacher to ADMIN and assign this department
        $conn->query("UPDATE users SET user_group='ADMIN', department='$deptEsc' WHERE user_code='$targetEsc'");

        $conn->commit();

        // Update session for the current user
        if ($role !== 'SUPERADMIN') {
            $_SESSION['user']['user_group'] = 'TEACHER';
        }

        echo json_encode([
            'success'  => true,
            'redirect' => 'dashboard',
            'message'  => "Department leadership has been successfully transferred to {$targetName}. You have been transitioned to Faculty Teacher."
        ]);
        exit;
    } catch (\Throwable $e) {
        $conn->rollback();
        echo json_encode(['success' => false, 'message' => 'Failed to transfer leadership: ' . $e->getMessage()]);
        exit;
    }
}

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

$progEscList = array_map(function($p) use ($conn) { return "'" . $conn->real_escape_string($p) . "'"; }, $assignedPrograms);
$inProgs = !empty($progEscList) ? implode(',', $progEscList) : "'$deptEsc'";

// Fetch teachers who teach department course classes OR have students from this department in their class schedule
$teachersQ = $conn->query("
    SELECT u.*, 
           COUNT(DISTINCT c.id) AS total_classes,
           COUNT(DISTINCT cm.user_code) AS total_students,
           (SELECT COUNT(DISTINCT a.id) FROM assignments a JOIN classes cl ON a.class_id = cl.id WHERE cl.teacher_code = u.user_code AND (cl.program_code IN ($inProgs) OR cl.teacher_code = u.user_code)) AS total_assignments,
           (SELECT COUNT(DISTINCT q.id) FROM quizzes q JOIN classes cl ON q.class_id = cl.id WHERE cl.teacher_code = u.user_code AND (cl.program_code IN ($inProgs) OR cl.teacher_code = u.user_code)) AS total_quizzes,
           GROUP_CONCAT(DISTINCT c.program_code ORDER BY c.program_code SEPARATOR ', ') AS taught_programs
    FROM users u 
    JOIN classes c ON c.teacher_code = u.user_code AND (c.is_archived = 0 OR c.is_archived IS NULL) AND (c.is_subject_only = 0 OR c.is_subject_only IS NULL)
    LEFT JOIN class_members cm ON c.id = cm.class_id
    LEFT JOIN users stu ON cm.user_code = stu.user_code
    WHERE u.user_group IN ('TEACHER', 'ADMIN')
      AND (
          c.program_code IN ($inProgs)
          OR stu.program_code IN ($inProgs)
          OR EXISTS (
              SELECT 1 FROM class_members cm2 
              JOIN users stu2 ON cm2.user_code = stu2.user_code 
              WHERE cm2.class_id = c.id AND stu2.program_code IN ($inProgs)
          )
          OR u.department = '$deptEsc'
      )
    GROUP BY u.user_code
    ORDER BY u.last_name ASC, u.first_name ASC
");

$facultyRows = [];
$totalFaculty = 0;
$activeFaculty = 0;
$totalClassesAll = 0;
$totalStudentsAll = 0;
if($teachersQ){
    while($r = $teachersQ->fetch_assoc()){
        $facultyRows[] = $r;
        $totalFaculty++;
        if($r['is_active'] == 1) $activeFaculty++;
        $totalClassesAll += intval($r['total_classes']);
        $totalStudentsAll += intval($r['total_students']);
    }
}

$initials = $user['initials'] ?? (strtoupper(substr($user['first_name'] ?? 'T',0,1).substr($user['last_name'] ?? 'U',0,1)) ?: 'DH');
$displayName = $user['display_name'] ?? (trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')) ?: ($user['user_code'] ?? 'Dept Head'));
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>CenLearn — Department Teachers</title>
  <link rel="stylesheet" href="bower_components/bootstrap/dist/css/bootstrap.min.css">
  <link rel="stylesheet" href="bower_components/font-awesome/css/font-awesome.min.css">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="dist/css/cenlearn.css">
  <link rel="stylesheet" href="bower_components/datatables.net-bs/css/dataTables.bootstrap.min.css">
  <style>
    * { box-sizing: border-box; }
    body { font-family: 'Inter', sans-serif; background: #f0f4f8; color: #1e293b; }

    /* Navigation Sidebar */
    .td-sidebar {
      position: fixed; top: 0; left: 0; width: 240px; height: 100vh;
      background: linear-gradient(180deg, #0a1f0f 0%, #0d3320 55%, #065f46 100%);
      display: flex; flex-direction: column; z-index: 200;
      transition: transform .25s cubic-bezier(.4,0,.2,1); transform: translateX(-240px);
    }
    .td-sidebar.open { transform: translateX(0); }
    @media(min-width:901px){ .td-sidebar { transform: translateX(0); } }

    .sb-brand { padding: 22px 20px 18px; border-bottom: 1px solid rgba(255,255,255,.08); display: flex; align-items: center; gap: 12px; }
    .sb-logo { width: 38px; height: 38px; border-radius: 10px; background: linear-gradient(135deg, #10b981, #059669); display: flex; align-items: center; justify-content: center; color: #fff; font-size: 18px; box-shadow: 0 4px 12px rgba(16,185,129,.35); }
    .sb-brand h2 { font-size: 17px; font-weight: 800; color: #fff; margin: 0; line-height: 1.2; }
    .sb-brand h2 span { color: #6ee7b7; }
    .sb-brand p { font-size: 11px; color: rgba(255,255,255,.5); margin: 2px 0 0; }

    .sb-nav { flex: 1; padding: 16px 12px; overflow-y: auto; }
    .sb-section { font-size: 10.5px; font-weight: 700; text-transform: uppercase; letter-spacing: .7px; color: rgba(255,255,255,.4); padding: 0 10px 8px; }
    .sb-nav ul { list-style: none; padding: 0; margin: 0; }
    .sb-nav li a { display: flex; align-items: center; gap: 10px; padding: 9px 12px; border-radius: 9px; color: rgba(255,255,255,.75); font-size: 13px; font-weight: 600; text-decoration: none; transition: all .15s; margin-bottom: 2px; }
    .sb-nav li a:hover { background: rgba(255,255,255,.09); color: #fff; }
    .sb-nav li.active a { background: linear-gradient(135deg, #f59e0b, #d97706); color: #fff; box-shadow: 0 3px 10px rgba(245,158,11,.3); }

    .sb-footer { padding: 14px 16px; border-top: 1px solid rgba(255,255,255,.08); display: flex; align-items: center; justify-content: space-between; gap: 8px; }
    .sb-user { display: flex; align-items: center; gap: 9px; min-width: 0; }
    .sb-av { width: 34px; height: 34px; border-radius: 9px; background: linear-gradient(135deg, #f59e0b, #d97706); color: #fff; font-size: 12px; font-weight: 700; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
    .sb-meta { min-width: 0; }
    .sb-meta strong { display: block; font-size: 12px; font-weight: 700; color: #fff; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .sb-meta span { font-size: 10.5px; color: #fcd34d; font-weight: 600; }
    .sb-out { color: rgba(255,255,255,.5); font-size: 15px; text-decoration: none; padding: 6px; border-radius: 6px; transition: color .15s; }
    .sb-out:hover { color: #ef4444; }

    /* Layout Main */
    .td-main { margin-left: 0; min-height: 100vh; display: flex; flex-direction: column; transition: margin-left .25s cubic-bezier(.4,0,.2,1); }
    @media(min-width:901px){ .td-main { margin-left: 240px; } }

    .td-topbar { background: #fff; border-bottom: 1px solid #e2e8f0; padding: 14px 28px; display: flex; align-items: center; justify-content: space-between; position: sticky; top: 0; z-index: 100; }
    .td-topbar-title h3 { margin: 0; font-size: 18px; font-weight: 800; color: #0f172a; }
    .td-topbar-title p { margin: 2px 0 0; font-size: 12px; color: #64748b; }
    .cl-hamburger { background: none; border: none; font-size: 20px; color: #334155; cursor: pointer; padding: 4px 8px; border-radius: 6px; margin-right: 4px; display: inline-flex; align-items: center; justify-content: center; }
    @media(min-width:901px){ .cl-hamburger { display: none; } }

    .td-content { padding: 24px 28px; flex: 1; }

    /* Hero Banner */
    .page-hero {
      background: linear-gradient(135deg, #1e293b 0%, #0f172a 60%, #1e1b4b 100%);
      border-radius: 20px; padding: 26px 32px; color: #fff; margin-bottom: 24px;
      display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 16px;
      box-shadow: 0 10px 25px rgba(15,23,42,.12); position: relative; overflow: hidden;
    }
    .page-hero::before {
      content: ''; position: absolute; top: -50px; right: -50px; width: 200px; height: 200px;
      border-radius: 50%; background: radial-gradient(circle, rgba(245,158,11,.2), transparent 70%);
      pointer-events: none;
    }
    .page-hero h2 { font-size: 21px; font-weight: 800; margin: 0 0 6px; display: flex; align-items: center; gap: 10px; }
    .page-hero p { font-size: 13px; color: #94a3b8; margin: 0; max-width: 650px; line-height: 1.5; }
    .dept-chip {
      background: rgba(245,158,11,.2); color: #fde68a; border: 1px solid rgba(245,158,11,.35);
      padding: 6px 14px; border-radius: 99px; font-size: 12px; font-weight: 700;
      display: inline-flex; align-items: center; gap: 6px;
    }

    /* Stat Cards */
    .stat-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 16px; margin-bottom: 24px; }
    .stat-card {
      background: #fff; border-radius: 16px; border: 1px solid #e2e8f0;
      padding: 18px 22px; display: flex; align-items: center; gap: 14px;
      box-shadow: 0 1px 3px rgba(0,0,0,.03); transition: transform .2s, box-shadow .2s;
    }
    .stat-card:hover { transform: translateY(-2px); box-shadow: 0 6px 16px rgba(0,0,0,.06); }
    .stat-icon { width: 46px; height: 46px; border-radius: 12px; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
    .stat-icon i { font-size: 20px; color: #fff; }
    .stat-info strong { display: block; font-size: 22px; font-weight: 800; color: #0f172a; line-height: 1; }
    .stat-info span { font-size: 12px; color: #64748b; font-weight: 600; margin-top: 4px; display: block; }

    /* Modern Table Card */
    .table-card {
      background: #fff; border-radius: 18px; border: 1px solid #e2e8f0;
      padding: 24px; box-shadow: 0 1px 4px rgba(0,0,0,.03);
    }
    .table-card-hdr {
      display: flex; align-items: center; justify-content: space-between;
      margin-bottom: 20px; padding-bottom: 14px; border-bottom: 1px solid #f1f5f9; flex-wrap: wrap; gap: 12px;
    }
    .table-card-hdr h4 { margin: 0; font-size: 16px; font-weight: 800; color: #0f172a; display: flex; align-items: center; gap: 8px; }

    .dataTables_wrapper { padding: 0 !important; }
    .dataTables_wrapper .dataTables_filter { margin-bottom: 14px; }
    .dataTables_wrapper .dataTables_filter input {
      border: 1.5px solid #cbd5e1; border-radius: 10px; padding: 7px 14px; font-size: 13px; font-family: 'Inter', sans-serif;
    }
    .dataTables_wrapper .dataTables_filter input:focus { outline: none; border-color: #f59e0b; box-shadow: 0 0 0 3px rgba(245,158,11,.15); }
    .dataTables_wrapper .dataTables_length select { border: 1.5px solid #cbd5e1; border-radius: 8px; padding: 5px 10px; font-size: 12.5px; }

    .cl-table { width: 100%; border-collapse: collapse; font-size: 13px; }
    .cl-table th {
      background: #f8fafc; color: #475569; font-weight: 700; text-transform: uppercase;
      font-size: 11px; letter-spacing: .6px; padding: 13px 16px; border-bottom: 2px solid #e2e8f0;
    }
    .cl-table td { padding: 14px 16px; border-bottom: 1px solid #f1f5f9; vertical-align: middle; }
    .cl-table tr:hover td { background: #f8fafc; }

    /* Teacher Cell */
    .teacher-cell { display: flex; align-items: center; gap: 12px; }
    .t-avatar {
      width: 40px; height: 40px; border-radius: 10px;
      background: linear-gradient(135deg,#3b82f6,#1d4ed8);
      color: #fff; display: flex; align-items: center; justify-content: center;
      font-size: 13px; font-weight: 800; flex-shrink: 0; box-shadow: 0 2px 6px rgba(37,99,235,.2);
    }
    .t-avatar.head-av { background: linear-gradient(135deg,#f59e0b,#d97706); box-shadow: 0 2px 6px rgba(245,158,11,.25); }
    .t-meta-name { font-size: 14px; font-weight: 700; color: #0f172a; display: block; line-height: 1.25; }
    .t-meta-sub { font-size: 12px; color: #64748b; margin-top: 2px; display: block; }

    /* Badges */
    .badge-role-head { display: inline-flex; align-items: center; gap: 5px; background: #fef3c7; color: #92400e; padding: 4px 11px; border-radius: 99px; font-size: 11px; font-weight: 800; border: 1px solid #fde68a; }
    .badge-role-teacher { display: inline-flex; align-items: center; gap: 5px; background: #e0f2fe; color: #0369a1; padding: 4px 11px; border-radius: 99px; font-size: 11px; font-weight: 800; border: 1px solid #bae6fd; }
    .badge-prog-tag { display: inline-block; padding: 3px 9px; border-radius: 7px; font-size: 11.5px; font-weight: 700; background: #eff6ff; color: #1d4ed8; border: 1px solid #bfdbfe; margin-right: 4px; }
    .metric-pill { display: inline-flex; align-items: center; gap: 6px; padding: 4px 10px; border-radius: 8px; font-size: 12px; font-weight: 700; }
    .metric-pill.blue { background: #eff6ff; color: #1e40af; }
    .metric-pill.purple { background: #f5f3ff; color: #6d28d9; }
    .metric-pill.amber { background: #fffbeb; color: #b45309; }
    .status-pill { display: inline-flex; align-items: center; gap: 5px; padding: 3px 9px; border-radius: 99px; font-size: 11.5px; font-weight: 700; }
    .status-pill.active { background: #dcfce7; color: #15803d; }
    .status-pill.inactive { background: #fee2e2; color: #b91c1c; }

    .btn-transfer-head {
      background: linear-gradient(135deg, #f59e0b, #d97706);
      color: #fff;
      border: none;
      border-radius: 8px;
      padding: 6px 12px;
      font-size: 11.5px;
      font-weight: 700;
      cursor: pointer;
      display: inline-flex;
      align-items: center;
      gap: 6px;
      transition: all 0.2s ease;
      box-shadow: 0 2px 6px rgba(217, 119, 6, 0.25);
      white-space: nowrap;
    }
    .btn-transfer-head:hover {
      background: linear-gradient(135deg, #d97706, #b45309);
      transform: translateY(-1px);
      color: #fff;
    }
  </style>
</head>
<body>

<div class="cl-sidebar-overlay" id="sidebarOverlay" onclick="closeSidebar()"></div>

<aside class="td-sidebar" id="sidebar">
  <div class="sb-brand">
    <div class="sb-logo"><i class="fa fa-graduation-cap"></i></div>
    <h2>Cen<span>Learn</span></h2>
    <p>Learning Management System</p>
  </div>
  <nav class="sb-nav">
    <div class="sb-section">Teacher Menu</div>
    <ul>
      <li><a href="dashboard"><i class="fa fa-th-large"></i> Dashboard</a></li>
      <li><a href="classes"><i class="fa fa-book"></i> Classes</a></li>
      <li><a href="class_record"><i class="fa fa-table"></i> Class Record</a></li>
      <li><a href="quizzes"><i class="fa fa-question-circle"></i> Quizzes</a></li>
      <li><a href="assignments"><i class="fa fa-tasks"></i> Assignments</a></li>
      <li><a href="attendance"><i class="fa fa-calendar-check-o"></i> Attendance</a></li>
      <li><a href="subject_repository"><i class="fa fa-archive"></i> Past Subject Repository</a></li>
    </ul>

    <div class="sb-section" style="margin-top:16px;color:#fcd34d;"><i class="fa fa-shield"></i> Department Head</div>
    <ul>
      <li><a href="dept_overview"><i class="fa fa-tachometer"></i> Department Overview</a></li>
      <li><a href="dept_classes"><i class="fa fa-folder-open"></i> Records of Classes</a></li>
      <li class="active"><a href="dept_teachers"><i class="fa fa-users"></i> Department Teachers</a></li>
      <li><a href="dept_students"><i class="fa fa-graduation-cap"></i> Department Students</a></li>
      <li><a href="dept_reports"><i class="fa fa-bar-chart"></i> Academic Reports</a></li>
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
    <a href="logout" class="sb-out" title="Sign Out"><i class="fa fa-sign-out"></i></a>
  </div>
</aside>

<div class="td-main">
  <header class="td-topbar">
    <div style="display:flex;align-items:center;gap:12px;">
      <button class="cl-hamburger" onclick="openSidebar()" aria-label="Menu"><i class="fa fa-bars"></i></button>
      <div class="td-topbar-title">
        <h3>Department Faculty Management</h3>
        <p><?php echo htmlspecialchars($deptFullName); ?></p>
      </div>
    </div>
    <div>
      <span class="badge-role-head"><i class="fa fa-shield"></i> <?php echo htmlspecialchars($myDept); ?> Department</span>
    </div>
  </header>

  <div class="td-content">

    <!-- Page Hero -->
    <div class="page-hero">
      <div>
        <h2><i class="fa fa-users" style="color:#f59e0b;"></i> <?php echo htmlspecialchars($myDept); ?> Department Faculty</h2>
        <p>Faculty members actively teaching courses and managing students under <?php echo htmlspecialchars($deptFullName); ?>.</p>
      </div>
      <div>
        <span class="dept-chip">
          <i class="fa fa-book"></i> <?php echo htmlspecialchars(implode(', ', $assignedPrograms)); ?>
        </span>
      </div>
    </div>

    <!-- Stats -->
    <div class="stat-grid">
      <div class="stat-card">
        <div class="stat-icon" style="background:linear-gradient(135deg,#3b82f6,#1d4ed8);"><i class="fa fa-users"></i></div>
        <div class="stat-info">
          <strong><?php echo $totalFaculty; ?></strong>
          <span>Assigned Faculty</span>
        </div>
      </div>
      <div class="stat-card">
        <div class="stat-icon" style="background:linear-gradient(135deg,#10b981,#059669);"><i class="fa fa-check-circle"></i></div>
        <div class="stat-info">
          <strong><?php echo $activeFaculty; ?></strong>
          <span>Active Teachers</span>
        </div>
      </div>
      <div class="stat-card">
        <div class="stat-icon" style="background:linear-gradient(135deg,#8b5cf6,#6d28d9);"><i class="fa fa-book"></i></div>
        <div class="stat-info">
          <strong><?php echo $totalClassesAll; ?></strong>
          <span>Classes Handled</span>
        </div>
      </div>
      <div class="stat-card">
        <div class="stat-icon" style="background:linear-gradient(135deg,#f59e0b,#d97706);"><i class="fa fa-graduation-cap"></i></div>
        <div class="stat-info">
          <strong><?php echo number_format($totalStudentsAll); ?></strong>
          <span>Total Student Reach</span>
        </div>
      </div>
    </div>

    <!-- Faculty Table Card -->
    <div class="table-card">
      <div class="table-card-hdr">
        <h4><i class="fa fa-list" style="color:#3b82f6;"></i> Faculty Roster &amp; Teaching Load</h4>
        <span style="font-size:12px;color:#64748b;font-weight:600;">Showing <?php echo $totalFaculty; ?> Department Instructors</span>
      </div>
      <div class="table-responsive">
        <table class="cl-table" id="facultyTable" style="width:100%;">
          <thead>
            <tr>
              <th>Faculty Member</th>
              <th>Role / Position</th>
              <th>Courses Taught</th>
              <th>Contact Details</th>
              <th style="text-align:center;">Active Classes</th>
              <th style="text-align:center;">Enrolled Students</th>
              <th style="text-align:center;">Assessments</th>
              <th style="text-align:center;">Status</th>
              <th style="text-align:center;">Leadership</th>
            </tr>
          </thead>
          <tbody>
            <?php if(empty($facultyRows)): ?>
              <tr><td colspan="9" style="text-align:center;padding:28px;color:#94a3b8;">No faculty members found teaching classes in this department.</td></tr>
            <?php else: ?>
              <?php
              foreach($facultyRows as $f):
                $fn = $f['first_name'] ?? '';
                $mn = $f['middle_name'] ?? '';
                $ln = $f['last_name'] ?? '';
                $fullName = trim("$ln, $fn $mn");
                $init = strtoupper(($fn ? substr($fn,0,1) : '') . ($ln ? substr($ln,0,1) : '')) ?: 'TC';
                $isHead = ($f['user_group'] === 'ADMIN');
                $progsTaught = array_filter(array_map('trim', explode(',', $f['taught_programs'] ?? '')));
              ?>
              <tr>
                <td>
                  <div class="teacher-cell">
                    <div class="t-avatar <?php echo $isHead ? 'head-av' : ''; ?>"><?php echo $init; ?></div>
                    <div>
                      <strong class="t-meta-name"><?php echo htmlspecialchars($fullName ?: 'Faculty Member'); ?></strong>
                      <span class="t-meta-sub"><?php echo htmlspecialchars($f['email_address'] ?: 'No email registered'); ?></span>
                    </div>
                  </div>
                </td>
                <td>
                  <span class="<?php echo $isHead ? 'badge-role-head' : 'badge-role-teacher'; ?>">
                    <?php echo $isHead ? '<i class="fa fa-shield"></i> Dept Head' : '<i class="fa fa-user"></i> Faculty Teacher'; ?>
                  </span>
                </td>
                <td>
                  <?php if(!empty($progsTaught)): ?>
                    <?php foreach($progsTaught as $pt): ?>
                      <span class="badge-prog-tag"><?php echo htmlspecialchars($pt); ?></span>
                    <?php endforeach; ?>
                  <?php else: ?>
                    <span class="badge-prog-tag"><?php echo htmlspecialchars($myDept); ?></span>
                  <?php endif; ?>
                </td>
                <td>
                  <div style="font-size:12.5px;color:#334155;font-weight:600;">
                    <i class="fa fa-phone" style="color:#94a3b8;margin-right:4px;"></i>
                    <?php echo htmlspecialchars($f['cp_number'] ?: '—'); ?>
                  </div>
                </td>
                <td style="text-align:center;">
                  <span class="metric-pill blue"><i class="fa fa-book"></i> <?php echo (int)$f['total_classes']; ?> classes</span>
                </td>
                <td style="text-align:center;">
                  <span class="metric-pill purple"><i class="fa fa-users"></i> <?php echo (int)$f['total_students']; ?> students</span>
                </td>
                <td style="text-align:center;">
                  <span class="metric-pill amber"><i class="fa fa-tasks"></i> <?php echo (int)$f['total_assignments'] + (int)$f['total_quizzes']; ?> items</span>
                </td>
                <td style="text-align:center;">
                  <span class="status-pill <?php echo $f['is_active']==1 ? 'active' : 'inactive'; ?>">
                    <i class="fa fa-circle" style="font-size:7px;"></i>
                    <?php echo $f['is_active']==1 ? 'Active' : 'Inactive'; ?>
                  </span>
                </td>
                <td style="text-align:center;white-space:nowrap;">
                  <?php if ($isHead): ?>
                    <span style="display:inline-flex;align-items:center;gap:5px;font-size:11.5px;color:#0d9488;font-weight:700;background:#f0fdfa;border:1px solid #ccfbf1;padding:5px 10px;border-radius:20px;">
                      <i class="fa fa-check-circle"></i> Current Head
                    </span>
                  <?php else: ?>
                    <button type="button" class="btn-transfer-head" onclick="openTransferHeadModal('<?php echo htmlspecialchars($f['user_code'], ENT_QUOTES); ?>', '<?php echo htmlspecialchars(addslashes($fullName ?: 'Faculty Member'), ENT_QUOTES); ?>')">
                      <i class="fa fa-exchange"></i> Transfer Leadership
                    </button>
                  <?php endif; ?>
                </td>
              </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Transfer Leadership Modal -->
    <div class="modal fade" id="transferHeadModal" tabindex="-1" role="dialog" aria-labelledby="transferHeadModalLabel" aria-hidden="true">
      <div class="modal-dialog" role="document" style="max-width:520px;margin-top:70px;">
        <div class="modal-content" style="border-radius:16px;border:none;box-shadow:0 20px 40px rgba(0,0,0,0.18);overflow:hidden;">
          <div class="modal-header" style="background:linear-gradient(135deg, #0d9488 0%, #0f766e 100%);color:#fff;padding:20px 24px;border:none;">
            <button type="button" class="close" data-dismiss="modal" aria-label="Close" style="color:#fff;opacity:0.8;font-size:24px;margin-top:-6px;"><span aria-hidden="true">&times;</span></button>
            <h4 class="modal-title" id="transferHeadModalLabel" style="font-weight:700;display:flex;align-items:center;gap:10px;font-size:18px;margin:0;">
              <i class="fa fa-exchange"></i> Transfer Department Leadership
            </h4>
          </div>
          <div class="modal-body" style="padding:24px;background:#f8fafc;">
            <div style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:16px;margin-bottom:18px;">
              <p style="font-size:13.5px;color:#334155;margin-bottom:8px;line-height:1.5;">
                You are about to transfer the <strong>Department Head</strong> leadership for <strong><?php echo htmlspecialchars($myDept); ?></strong> to:
              </p>
              <div style="font-size:16px;font-weight:700;color:#0f766e;padding:10px 14px;background:#f0fdfa;border-radius:8px;border:1px solid #ccfbf1;" id="modalTargetTeacherName">
                Teacher Name
              </div>
            </div>

            <div style="background:#fffbeb;border:1px solid #fef3c7;border-left:4px solid #f59e0b;padding:14px;border-radius:8px;margin-bottom:18px;font-size:12.5px;color:#92400e;line-height:1.5;">
              <strong><i class="fa fa-exclamation-triangle"></i> Important Department Head Rule:</strong><br>
              Only <strong>1 Department Head</strong> is permitted per course/department.
              When this transfer is completed:
              <ul style="margin:6px 0 0 18px;padding:0;">
                <li>The selected faculty member will be promoted to <strong>Department Head</strong>.</li>
                <li>Your account will revert to <strong>Faculty Teacher</strong> status.</li>
                <li>You will be redirected to the faculty dashboard.</li>
              </ul>
            </div>

            <div class="form-group" style="margin-bottom:0;">
              <label style="display:flex;align-items:flex-start;gap:10px;cursor:pointer;font-weight:500;font-size:13px;color:#475569;">
                <input type="checkbox" id="confirmTransferCheck" style="margin-top:3px;transform:scale(1.15);">
                <span>I confirm that I want to transfer Department Head leadership to this faculty member and relinquish my Department Head role.</span>
              </label>
            </div>
            <div id="transferErrorMsg" style="display:none;margin-top:12px;padding:10px;border-radius:8px;background:#fef2f2;color:#b91c1c;font-size:12.5px;border:1px solid #fecaca;"></div>
          </div>
          <div class="modal-footer" style="background:#fff;border-top:1px solid #e2e8f0;padding:16px 24px;display:flex;justify-content:flex-end;gap:10px;">
            <button type="button" class="btn btn-default" data-dismiss="modal" style="border-radius:8px;font-weight:600;padding:8px 16px;">Cancel</button>
            <button type="button" class="btn btn-primary" id="btnConfirmTransfer" disabled style="background:#0d9488;border-color:#0d9488;border-radius:8px;font-weight:600;padding:8px 18px;">
              <i class="fa fa-check"></i> Transfer Leadership Now
            </button>
          </div>
        </div>
      </div>
    </div>

  </div>
  <footer class="td-footer" style="text-align:center;padding:16px;font-size:12px;color:#94a3b8;border-top:1px solid #e2e8f0;background:#fff;margin-top:auto;">
    CenLearn &bull; Department Head Faculty Supervision
  </footer>
</div>

<script src="bower_components/jquery/dist/jquery.min.js"></script>
<script src="bower_components/bootstrap/dist/js/bootstrap.min.js"></script>
<script src="bower_components/datatables.net/js/jquery.dataTables.min.js"></script>
<script src="bower_components/datatables.net-bs/js/dataTables.bootstrap.min.js"></script>
<script>
$(document).ready(function(){
  $('#facultyTable').DataTable({
    autoWidth: false,
    pageLength: 20,
    language: {
      search: "_INPUT_",
      searchPlaceholder: "Search faculty member..."
    }
  });
});

var selectedTransferTeacherCode = '';

function openTransferHeadModal(userCode, teacherName) {
  selectedTransferTeacherCode = userCode;
  $('#modalTargetTeacherName').text(teacherName);
  $('#confirmTransferCheck').prop('checked', false);
  $('#btnConfirmTransfer').prop('disabled', true).html('<i class="fa fa-check"></i> Transfer Leadership Now');
  $('#transferErrorMsg').hide().text('');
  $('#transferHeadModal').modal('show');
}

$('#confirmTransferCheck').on('change', function() {
  $('#btnConfirmTransfer').prop('disabled', !this.checked);
});

$('#btnConfirmTransfer').on('click', function() {
  if (!selectedTransferTeacherCode) return;
  var $btn = $(this);
  $btn.prop('disabled', true).html('<i class="fa fa-spinner fa-spin"></i> Processing...');
  $('#transferErrorMsg').hide();

  $.ajax({
    url: 'dept_teachers',
    type: 'POST',
    dataType: 'json',
    data: {
      action: 'transfer_dept_head',
      target_user_code: selectedTransferTeacherCode,
      new_head_code: selectedTransferTeacherCode
    },
    success: function(resp) {
      if (resp && (resp.success === true || resp.status === 'success')) {
        $btn.html('<i class="fa fa-check-circle"></i> Transferred!');
        alert(resp.message || 'Department Head leadership successfully transferred. You are now a faculty teacher.');
        window.location.href = resp.redirect || 'dashboard';
      } else {
        $btn.prop('disabled', false).html('<i class="fa fa-check"></i> Transfer Leadership Now');
        $('#transferErrorMsg').text(resp.message || 'Failed to transfer leadership. Please try again.').show();
      }
    },
    error: function(xhr, status, error) {
      $btn.prop('disabled', false).html('<i class="fa fa-check"></i> Transfer Leadership Now');
      $('#transferErrorMsg').text('Network or server error while transferring leadership.').show();
    }
  });
});

function openSidebar(){ document.getElementById('sidebar').classList.add('open'); document.getElementById('sidebarOverlay').classList.add('active'); }
function closeSidebar(){ document.getElementById('sidebar').classList.remove('open'); document.getElementById('sidebarOverlay').classList.remove('active'); }
</script>
</body>
</html>
