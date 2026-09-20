<?php
if(session_status() === PHP_SESSION_NONE) session_start();
include '../includes/conn.php';
include '../includes/session.php';

$role   = strtoupper($user['user_group'] ?? '');
$myDept = strtoupper(trim($user['department'] ?? ''));

if(!in_array($role, ['ADMIN', 'SUPERADMIN']) || empty($myDept)){
    header('location: dashboard.php'); exit;
}

$deptEsc = $conn->real_escape_string($myDept);

// Get programs mapped to this department
$deptCoursesMap = [
    'IS'   => ['IS'],
    'CRIM' => ['CRIM'],
    'EDUC' => ['BSED-FILIPINO', 'BSED-MATHEMATICS', 'BSED-SOCIAL STUDIES', 'BPED', 'BEED'],
    'ART'  => ['BSOA', 'AB HISTORY', 'AB ENGLISH']
];
$assignedPrograms = $deptCoursesMap[$myDept] ?? [];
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

$classesQuery .= " ORDER BY c.class_name ASC, c.section ASC";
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
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>CenLearn — Department Academic Reports</title>
  <link rel="stylesheet" href="bower_components/bootstrap/dist/css/bootstrap.min.css">
  <link rel="stylesheet" href="bower_components/font-awesome/css/font-awesome.min.css">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="dist/css/cenlearn.css">
  <link rel="stylesheet" href="bower_components/datatables.net-bs/css/dataTables.bootstrap.min.css">
  <style>
    * { box-sizing: border-box; }
    body { font-family: 'Inter', sans-serif; background: #f0f4f8; }

    .td-sidebar {
      position: fixed; top: 0; left: 0; width: 240px; height: 100vh;
      background: linear-gradient(180deg, #0a1f0f 0%, #0d3320 55%, #065f46 100%);
      display: flex; flex-direction: column; z-index: 200;
      transition: transform .25s cubic-bezier(.4,0,.2,1); transform: translateX(-240px);
    }
    .td-sidebar.open { transform: translateX(0); }
    @media(min-width:901px){ .td-sidebar { transform: translateX(0); } }

    .sb-brand { padding: 24px 20px 18px; border-bottom: 1px solid rgba(255,255,255,.08); display: flex; align-items: center; gap: 12px; }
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

    .td-main { margin-left: 0; min-height: 100vh; display: flex; flex-direction: column; transition: margin-left .25s cubic-bezier(.4,0,.2,1); }
    @media(min-width:901px){ .td-main { margin-left: 240px; } }

    .td-topbar { background: #fff; border-bottom: 1px solid #e2e8f0; padding: 14px 28px; display: flex; align-items: center; justify-content: space-between; position: sticky; top: 0; z-index: 100; }
    .td-topbar-title h3 { margin: 0; font-size: 18px; font-weight: 800; color: #0f172a; }
    .td-topbar-title p { margin: 2px 0 0; font-size: 12px; color: #64748b; }
    .cl-hamburger { background: none; border: none; font-size: 20px; color: #334155; cursor: pointer; padding: 4px 8px; border-radius: 6px; margin-right: 4px; display: inline-flex; align-items: center; justify-content: center; }
    @media(min-width:901px){ .cl-hamburger { display: none; } }

    .td-content { padding: 24px 28px; flex: 1; }

    /* Header banner */
    .report-banner {
      background: linear-gradient(135deg, #1e293b 0%, #0f172a 60%, #1e1b4b 100%);
      border-radius: 20px; padding: 24px 28px; color: #fff; margin-bottom: 24px;
      display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 16px;
    }
    .report-banner h2 { font-size: 20px; font-weight: 800; margin: 0 0 6px; }
    .report-banner p { font-size: 13px; color: #94a3b8; margin: 0; }

    /* Filter Toolbar */
    .filter-bar {
      background: #fff; border-radius: 14px; border: 1px solid #e2e8f0;
      padding: 14px 20px; margin-bottom: 24px; display: flex; align-items: center;
      justify-content: space-between; flex-wrap: wrap; gap: 12px;
    }
    .filter-group { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
    .filter-select { padding: 7px 12px; border-radius: 8px; border: 1.5px solid #cbd5e1; font-size: 13px; font-weight: 600; color: #334155; background: #f8fafc; }
    .btn-print { display: inline-flex; align-items: center; gap: 6px; padding: 8px 16px; border-radius: 8px; font-size: 12.5px; font-weight: 700; background: #f1f5f9; color: #334155; border: 1px solid #cbd5e1; cursor: pointer; transition: all .15s; }
    .btn-print:hover { background: #e2e8f0; color: #0f172a; text-decoration: none; }

    /* Stat Cards */
    .stat-grid {
      display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
      gap: 16px; margin-bottom: 24px;
    }
    .stat-card {
      background: #fff; border-radius: 16px; border: 1px solid #e2e8f0;
      padding: 18px 20px; display: flex; align-items: center; gap: 14px;
      box-shadow: 0 1px 3px rgba(0,0,0,.04);
    }
    .stat-icon {
      width: 44px; height: 44px; border-radius: 12px;
      display: flex; align-items: center; justify-content: center; flex-shrink: 0;
    }
    .stat-icon i { font-size: 18px; color: #fff; }
    .stat-info strong { display: block; font-size: 22px; font-weight: 800; color: #0f172a; line-height: 1; }
    .stat-info span { font-size: 11.5px; color: #64748b; font-weight: 600; margin-top: 4px; display: block; }

    /* Tables */
    .panel-card { background: #fff; border-radius: 16px; border: 1px solid #e2e8f0; padding: 22px 24px; margin-bottom: 24px; box-shadow: 0 1px 4px rgba(0,0,0,.03); }
    .panel-card-hdr { display: flex; align-items: center; justify-content: space-between; margin-bottom: 18px; padding-bottom: 12px; border-bottom: 1px solid #f1f5f9; }
    .panel-card-hdr h4 { margin: 0; font-size: 16px; font-weight: 800; color: #0f172a; display: flex; align-items: center; gap: 8px; }

    .table-modern { width: 100%; border-collapse: collapse; font-size: 13px; }
    .table-modern th { background: #f8fafc; color: #475569; font-weight: 700; text-transform: uppercase; font-size: 11px; letter-spacing: .5px; padding: 12px 14px; border-bottom: 2px solid #e2e8f0; }
    .table-modern td { padding: 12px 14px; border-bottom: 1px solid #f1f5f9; vertical-align: middle; color: #1e293b; }
    .table-modern tr:hover td { background: #f8fafc; }

    .badge-sub { display: inline-flex; align-items: center; padding: 3px 8px; border-radius: 6px; font-size: 11px; font-weight: 700; background: #e0e7ff; color: #4338ca; }
    .badge-prog { display: inline-flex; align-items: center; padding: 3px 8px; border-radius: 6px; font-size: 11px; font-weight: 700; background: #fef3c7; color: #92400e; }

    @media print {
      .td-sidebar, .td-topbar, .filter-bar, .btn-print, .cl-hamburger, .sb-footer { display: none !important; }
      .td-main { margin-left: 0 !important; }
      .td-content { padding: 0 !important; }
      .panel-card { border: none !important; box-shadow: none !important; }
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
      <li><a href="quizzes"><i class="fa fa-question-circle"></i> Quizzes</a></li>
      <li><a href="assignments"><i class="fa fa-tasks"></i> Assignments</a></li>
      <li><a href="attendance"><i class="fa fa-calendar-check-o"></i> Attendance</a></li>
      <li><a href="class_record"><i class="fa fa-table"></i> Class Record</a></li>
      <li><a href="analytics"><i class="fa fa-line-chart"></i> Performance &amp; Analytics</a></li>
      <li><a href="subject_repository"><i class="fa fa-archive"></i> Past Subject Repository</a></li>
    </ul>

    <div class="sb-section" style="margin-top:16px;color:#fcd34d;"><i class="fa fa-shield"></i> Department Head</div>
    <ul>
      <li><a href="dept_overview"><i class="fa fa-tachometer"></i> Department Overview</a></li>
      <li><a href="dept_teachers"><i class="fa fa-users"></i> Department Teachers</a></li>
      <li><a href="dept_students"><i class="fa fa-graduation-cap"></i> Department Students</a></li>
      <li class="active"><a href="dept_reports"><i class="fa fa-bar-chart"></i> Academic Reports</a></li>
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
        <h3>Academic Analytics &amp; Reports</h3>
        <p><?php echo htmlspecialchars($deptFullName); ?> &bull; Generated <?php echo date('F j, Y'); ?></p>
      </div>
    </div>
    <button onclick="window.print()" class="btn-print"><i class="fa fa-print"></i> Print / Save PDF</button>
  </header>

  <div class="td-content">

    <!-- Report Banner -->
    <div class="report-banner">
      <div>
        <h2><i class="fa fa-line-chart" style="color:#f59e0b;margin-right:8px;"></i> <?php echo htmlspecialchars($myDept); ?> Academic Engagement &amp; Assessment Report</h2>
        <p>Comprehensive overview of teaching activities, assessments deployed, and student engagement across department courses.</p>
      </div>
      <div>
        <span style="display:inline-block;padding:6px 14px;border-radius:99px;background:rgba(245,158,11,.2);color:#fde68a;font-weight:700;font-size:12px;border:1px solid rgba(245,158,11,.4);">
          <i class="fa fa-building-o"></i> <?php echo htmlspecialchars($myDept); ?> Department
        </span>
      </div>
    </div>

    <!-- Filter Bar -->
    <div class="filter-bar">
      <form method="GET" class="filter-group">
        <label style="margin:0;font-size:12.5px;font-weight:700;color:#475569;">Program / Course Filter:</label>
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

    <!-- High-level Metric Cards -->
    <div class="stat-grid">
      <div class="stat-card">
        <div class="stat-icon" style="background:linear-gradient(135deg,#3b82f6,#1d4ed8);"><i class="fa fa-book"></i></div>
        <div class="stat-info">
          <strong><?php echo number_format($totalClasses); ?></strong>
          <span>Active Classes</span>
        </div>
      </div>
      <div class="stat-card">
        <div class="stat-icon" style="background:linear-gradient(135deg,#10b981,#047857);"><i class="fa fa-users"></i></div>
        <div class="stat-info">
          <strong><?php echo number_format($totalEnrolledStudents); ?></strong>
          <span>Total Enrollments</span>
        </div>
      </div>
      <div class="stat-card">
        <div class="stat-icon" style="background:linear-gradient(135deg,#8b5cf6,#6d28d9);"><i class="fa fa-question-circle"></i></div>
        <div class="stat-info">
          <strong><?php echo number_format($totalQuizzes); ?></strong>
          <span>Quizzes Created</span>
        </div>
      </div>
      <div class="stat-card">
        <div class="stat-icon" style="background:linear-gradient(135deg,#ec4899,#be185d);"><i class="fa fa-pencil-square-o"></i></div>
        <div class="stat-info">
          <strong><?php echo number_format($totalQuizAttempts); ?></strong>
          <span>Quiz Submissions</span>
        </div>
      </div>
      <div class="stat-card">
        <div class="stat-icon" style="background:linear-gradient(135deg,#f59e0b,#b45309);"><i class="fa fa-tasks"></i></div>
        <div class="stat-info">
          <strong><?php echo number_format($totalAssignments); ?></strong>
          <span>Assignments</span>
        </div>
      </div>
      <div class="stat-card">
        <div class="stat-icon" style="background:linear-gradient(135deg,#06b6d4,#0e7490);"><i class="fa fa-check-circle"></i></div>
        <div class="stat-info">
          <strong><?php echo number_format($totalAssignmentSubmissions); ?></strong>
          <span>Assignment Returns</span>
        </div>
      </div>
    </div>

    <!-- Classes Performance Table -->
    <div class="panel-card">
      <div class="panel-card-hdr">
        <h4><i class="fa fa-table" style="color:#3b82f6;"></i> Subject Class Performance &amp; Assessment Breakdown</h4>
      </div>
      <div class="table-responsive">
        <table class="table-modern" id="classesTable">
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
                    <span style="display:inline-block;padding:3px 10px;border-radius:99px;background:#dcfce7;color:#15803d;font-size:11px;font-weight:700;">
                      Active (<?php echo $activityCount; ?> items)
                    </span>
                  <?php else: ?>
                    <span style="display:inline-block;padding:3px 10px;border-radius:99px;background:#f1f5f9;color:#64748b;font-size:11px;font-weight:600;">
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

    <!-- Faculty Teaching Output Table -->
    <div class="panel-card">
      <div class="panel-card-hdr">
        <h4><i class="fa fa-users" style="color:#10b981;"></i> Department Faculty Productivity &amp; Assessment Output</h4>
      </div>
      <div class="table-responsive">
        <table class="table-modern">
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

<script src="bower_components/jquery/dist/jquery.min.js"></script>
<script src="bower_components/bootstrap/dist/js/bootstrap.min.js"></script>
<script src="bower_components/datatables.net/js/jquery.dataTables.min.js"></script>
<script src="bower_components/datatables.net-bs/js/dataTables.bootstrap.min.js"></script>
<script>
  function openSidebar(){
    document.getElementById('sidebar').classList.add('open');
    document.getElementById('sidebarOverlay').classList.add('open');
  }
  function closeSidebar(){
    document.getElementById('sidebar').classList.remove('open');
    document.getElementById('sidebarOverlay').classList.remove('open');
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
