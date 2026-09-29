<?php
if (session_status() === PHP_SESSION_NONE) session_start();
include '../includes/conn.php';
include '../includes/session.php';

$role   = strtoupper($user['user_group'] ?? '');
$myDept = strtoupper(trim($user['department'] ?? ''));

// Only Department Heads (ADMIN) or SUPERADMIN with assigned department can access
if (!in_array($role, ['ADMIN', 'SUPERADMIN']) || empty($myDept)) {
    header('Location: ' . cenlearn_base_url() . '/dashboard');
    exit;
}

$deptEsc = $conn->real_escape_string($myDept);
include_once '../includes/programs.php';

// Get programs mapped to this department
$assignedPrograms = function_exists('get_programs_for_department') ? get_programs_for_department($myDept) : [$myDept];
if (!empty($user['program_description'])) {
    $dbProgs = array_filter(array_map('trim', explode(',', $user['program_description'])));
    if (!empty($dbProgs)) {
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

// Fetch all classes under this Department (Active & Archived)
$classesSql = "
    SELECT c.*,
           COALESCE(cm.student_count, 0) AS student_count,
           u.first_name AS teacher_first,
           u.last_name AS teacher_last,
           u.email_address AS teacher_email,
           (SELECT COUNT(DISTINCT a.id) FROM assignments a WHERE a.class_id = c.id) AS total_assignments,
           (SELECT COUNT(DISTINCT q.id) FROM quizzes q WHERE q.class_id = c.id) AS total_quizzes
    FROM classes c
    JOIN users u ON c.teacher_code = u.user_code
    LEFT JOIN (
        SELECT cm.class_id, COUNT(DISTINCT cm.user_code) AS student_count
        FROM class_members cm
        JOIN users u2 ON cm.user_code = u2.user_code
        WHERE (u2.user_group = 'STUDENT' OR u2.user_group IS NULL OR u2.user_group = '')
        GROUP BY cm.class_id
    ) cm ON cm.class_id = c.id
    WHERE (u.department = '$deptEsc' OR c.program_code IN ($inProgs))
      AND (c.is_subject_only = 0 OR c.is_subject_only IS NULL)
    ORDER BY c.is_archived ASC, CAST(NULLIF(c.year_level, '') AS UNSIGNED) ASC, c.year_level ASC, c.section ASC, c.class_name ASC
";
$classesRes = $conn->query($classesSql);

$activeClasses = [];
$archivedClasses = [];
$deptTeachers = [];
$totalStudentsCount = 0;
$totalAssessmentsCount = 0;

if ($classesRes) {
    while ($r = $classesRes->fetch_assoc()) {
        $tCode = $r['teacher_code'];
        $tName = trim(($r['teacher_first'] ?? '') . ' ' . ($r['teacher_last'] ?? '')) ?: $tCode;
        if ($tCode && !isset($deptTeachers[$tCode])) {
            $deptTeachers[$tCode] = $tName;
        }

        $totalAssessmentsCount += (int)$r['total_assignments'] + (int)$r['total_quizzes'];

        if (!empty($r['is_archived'])) {
            $archivedClasses[] = $r;
        } else {
            $activeClasses[] = $r;
            $totalStudentsCount += (int)$r['student_count'];
        }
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
  <title>CenLearn — Department Records of Classes</title>
  <link rel="stylesheet" href="bower_components/bootstrap/dist/css/bootstrap.min.css">
  <link rel="stylesheet" href="bower_components/font-awesome/css/font-awesome.min.css">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="dist/css/cenlearn.css">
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

    /* Page Hero */
    .page-hero {
      background: linear-gradient(135deg, #1e293b 0%, #0f172a 60%, #1e1b4b 100%);
      border-radius: 20px; padding: 26px 30px; color: #fff; margin-bottom: 24px;
      display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 16px;
      box-shadow: 0 10px 25px rgba(15,23,42,.15);
    }
    .page-hero h2 { font-size: 22px; font-weight: 800; margin: 0 0 6px; }
    .page-hero p { font-size: 13.5px; color: #94a3b8; margin: 0; }
    .dept-chip {
      background: rgba(245,158,11,.2); border: 1px solid rgba(245,158,11,.4);
      color: #fde68a; padding: 6px 14px; border-radius: 99px; font-size: 12px; font-weight: 700;
    }

    /* Stats Grid */
    .stat-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 16px; margin-bottom: 24px; }
    .stat-card {
      background: #fff; border-radius: 16px; border: 1px solid #e2e8f0; padding: 20px;
      display: flex; align-items: center; gap: 14px; box-shadow: 0 1px 4px rgba(0,0,0,.04);
    }
    .stat-icon { width: 48px; height: 48px; border-radius: 12px; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
    .stat-icon i { font-size: 20px; color: #fff; }
    .stat-info strong { display: block; font-size: 24px; font-weight: 800; color: #0f172a; line-height: 1; }
    .stat-info span { font-size: 12px; color: #64748b; font-weight: 600; margin-top: 4px; display: block; }

    /* Filter Controls Card */
    .filter-card {
      background: #fff; border: 1px solid #e2e8f0; border-radius: 16px; padding: 18px 22px; margin-bottom: 20px;
      display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 14px;
      box-shadow: 0 1px 3px rgba(0,0,0,.02);
    }
    .filter-group { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; flex: 1; }
    .filter-select, .filter-input {
      padding: 8px 12px; border: 1.5px solid #cbd5e1; border-radius: 9px; font-size: 12.5px;
      color: #334155; background: #fff; outline: none; transition: border-color .15s; font-family: inherit;
    }
    .filter-select:focus, .filter-input:focus { border-color: #3b82f6; }
    .filter-input { min-width: 220px; }

    /* Nav Tabs */
    .dept-tabs { display: flex; gap: 8px; border-bottom: 2px solid #e2e8f0; margin-bottom: 20px; }
    .dept-tab-btn {
      padding: 10px 18px; border: none; background: none; font-size: 13.5px; font-weight: 700;
      color: #64748b; cursor: pointer; border-bottom: 3px solid transparent; margin-bottom: -2px;
      transition: all .15s; display: inline-flex; align-items: center; gap: 8px;
    }
    .dept-tab-btn:hover { color: #0f172a; }
    .dept-tab-btn.active { color: #d97706; border-bottom-color: #d97706; }
    .tab-badge { font-size: 11px; padding: 2px 8px; border-radius: 99px; background: #f1f5f9; color: #475569; }
    .dept-tab-btn.active .tab-badge { background: #fef3c7; color: #92400e; }

    /* Class Cards Grid */
    .classes-grid {
      display: grid; grid-template-columns: repeat(auto-fill, minmax(320px, 1fr)); gap: 18px;
    }
    .class-card {
      background: #fff; border: 1px solid #e2e8f0; border-radius: 16px; overflow: hidden;
      display: flex; flex-direction: column; justify-content: space-between;
      box-shadow: 0 2px 6px rgba(0,0,0,.03); transition: transform .2s, box-shadow .2s, border-color .2s;
    }
    .class-card:hover { transform: translateY(-3px); box-shadow: 0 10px 24px rgba(0,0,0,.07); border-color: #cbd5e1; }
    .class-card-hdr { padding: 18px 20px 14px; border-bottom: 1px solid #f1f5f9; }
    .class-badges { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; margin-bottom: 10px; }
    .badge-subject { background: #ede9fe; color: #6d28d9; padding: 3px 9px; border-radius: 6px; font-size: 11px; font-weight: 800; font-family: monospace; }
    .badge-section { background: #e0f2fe; color: #0369a1; padding: 3px 9px; border-radius: 6px; font-size: 11px; font-weight: 700; }
    .badge-year { background: #f1f5f9; color: #475569; padding: 3px 8px; border-radius: 6px; font-size: 11px; font-weight: 600; }
    .class-title { margin: 0; font-size: 16px; font-weight: 800; color: #0f172a; line-height: 1.35; }

    .class-card-body { padding: 16px 20px; flex: 1; display: flex; flex-direction: column; gap: 12px; }
    .teacher-info { display: flex; align-items: center; gap: 10px; }
    .t-avatar { width: 34px; height: 34px; border-radius: 8px; background: #3b82f6; color: #fff; display: flex; align-items: center; justify-content: center; font-size: 12px; font-weight: 800; flex-shrink: 0; }
    .t-details strong { display: block; font-size: 12.5px; font-weight: 700; color: #1e293b; }
    .t-details span { font-size: 11px; color: #64748b; }

    .metrics-bar {
      display: grid; grid-template-columns: 1fr 1fr; gap: 8px; background: #f8fafc;
      padding: 10px 12px; border-radius: 10px; border: 1px solid #e2e8f0;
    }
    .metric-item strong { display: block; font-size: 14px; font-weight: 800; color: #0f172a; }
    .metric-item span { font-size: 10.5px; color: #64748b; font-weight: 600; }

    .class-card-actions {
      padding: 14px 20px; background: #f8fafc; border-top: 1px solid #f1f5f9;
      display: flex; align-items: center; justify-content: space-between; gap: 8px;
    }
    .btn-record {
      flex: 1; padding: 8px 14px; background: #059669; color: #fff; border: none; border-radius: 9px;
      font-size: 12px; font-weight: 700; cursor: pointer; text-decoration: none; text-align: center;
      display: inline-flex; align-items: center; justify-content: center; gap: 6px; transition: background .15s;
    }
    .btn-record:hover { background: #047857; color: #fff; text-decoration: none; }
    .btn-view-class {
      padding: 8px 12px; background: #fff; color: #475569; border: 1.5px solid #cbd5e1; border-radius: 9px;
      font-size: 12px; font-weight: 600; cursor: pointer; text-decoration: none; text-align: center;
      display: inline-flex; align-items: center; justify-content: center; gap: 5px; transition: all .15s;
    }
    .btn-view-class:hover { background: #f1f5f9; color: #0f172a; text-decoration: none; border-color: #94a3b8; }

    .empty-state {
      text-align: center; padding: 60px 20px; background: #fff; border-radius: 16px; border: 1px solid #e2e8f0; grid-column: 1 / -1;
    }
    .empty-state i { font-size: 48px; color: #cbd5e1; margin-bottom: 14px; display: block; }
    .empty-state h4 { margin: 0 0 6px; font-size: 17px; font-weight: 700; color: #334155; }
    .empty-state p { margin: 0; font-size: 13px; color: #64748b; }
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
      <li class="active"><a href="dept_classes"><i class="fa fa-folder-open"></i> Records of Classes</a></li>
      <li><a href="dept_teachers"><i class="fa fa-users"></i> Department Teachers</a></li>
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
        <h3>Department Records of Classes</h3>
        <p><?php echo htmlspecialchars($deptFullName); ?></p>
      </div>
    </div>
    <div>
      <span class="badge-role-head" style="background:#fef3c7;color:#92400e;padding:6px 14px;border-radius:99px;font-size:12px;font-weight:700;border:1px solid #fde68a;">
        <i class="fa fa-shield"></i> Dept Head: <?php echo htmlspecialchars($myDept); ?>
      </span>
    </div>
  </header>

  <div class="td-content">

    <!-- Page Hero -->
    <div class="page-hero">
      <div>
        <h2><i class="fa fa-folder-open" style="color:#f59e0b;"></i> Department Class Records &amp; Schedules</h2>
        <p>Comprehensive academic records, grade sheets, student rosters, and assessments for all <?php echo htmlspecialchars($deptFullName); ?> classes.</p>
      </div>
      <div>
        <span class="dept-chip">
          <i class="fa fa-book"></i> Programs: <?php echo htmlspecialchars(implode(', ', $assignedPrograms)); ?>
        </span>
      </div>
    </div>

    <!-- Stats Grid -->
    <div class="stat-grid">
      <div class="stat-card">
        <div class="stat-icon" style="background:linear-gradient(135deg,#3b82f6,#1d4ed8);"><i class="fa fa-book"></i></div>
        <div class="stat-info">
          <strong><?php echo count($activeClasses); ?></strong>
          <span>Active Department Classes</span>
        </div>
      </div>
      <div class="stat-card">
        <div class="stat-icon" style="background:linear-gradient(135deg,#10b981,#059669);"><i class="fa fa-users"></i></div>
        <div class="stat-info">
          <strong><?php echo number_format($totalStudentsCount); ?></strong>
          <span>Enrolled Students</span>
        </div>
      </div>
      <div class="stat-card">
        <div class="stat-icon" style="background:linear-gradient(135deg,#8b5cf6,#6d28d9);"><i class="fa fa-graduation-cap"></i></div>
        <div class="stat-info">
          <strong><?php echo count($deptTeachers); ?></strong>
          <span>Instructors Teaching</span>
        </div>
      </div>
      <div class="stat-card">
        <div class="stat-icon" style="background:linear-gradient(135deg,#f59e0b,#d97706);"><i class="fa fa-tasks"></i></div>
        <div class="stat-info">
          <strong><?php echo number_format($totalAssessmentsCount); ?></strong>
          <span>Assessments Recorded</span>
        </div>
      </div>
    </div>

    <!-- Filter Bar -->
    <div class="filter-card">
      <div class="filter-group">
        <input type="text" id="classSearchInput" class="filter-input" placeholder="🔍 Search class title, subject code, or section...">
        
        <select id="programFilter" class="filter-select">
          <option value="">All Programs</option>
          <?php foreach ($assignedPrograms as $p): ?>
            <option value="<?php echo htmlspecialchars($p); ?>"><?php echo htmlspecialchars($p); ?></option>
          <?php endforeach; ?>
        </select>

        <select id="yearFilter" class="filter-select">
          <option value="">All Year Levels</option>
          <option value="1">1st Year</option>
          <option value="2">2nd Year</option>
          <option value="3">3rd Year</option>
          <option value="4">4th Year</option>
        </select>

        <select id="teacherFilter" class="filter-select">
          <option value="">All Faculty Teachers</option>
          <?php foreach ($deptTeachers as $code => $tName): ?>
            <option value="<?php echo htmlspecialchars($code); ?>"><?php echo htmlspecialchars($tName); ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div>
        <a href="class_record?tab=dept-classes" class="btn btn-sm btn-default" style="font-weight:700;border-radius:8px;">
          <i class="fa fa-table"></i> Tabular Sheet View
        </a>
      </div>
    </div>

    <!-- Tabs Navigation -->
    <div class="dept-tabs">
      <button class="dept-tab-btn active" onclick="switchClassTab('active')">
        <i class="fa fa-folder-open"></i> Active Classes
        <span class="tab-badge"><?php echo count($activeClasses); ?></span>
      </button>
      <button class="dept-tab-btn" onclick="switchClassTab('archived')">
        <i class="fa fa-archive"></i> Archived Records
        <span class="tab-badge"><?php echo count($archivedClasses); ?></span>
      </button>
    </div>

    <!-- Active Classes Container -->
    <div id="activeClassesGrid" class="classes-grid tab-content-grid">
      <?php if (empty($activeClasses)): ?>
        <div class="empty-state">
          <i class="fa fa-folder-open-o"></i>
          <h4>No Active Classes Found</h4>
          <p>There are currently no active classes recorded under this department's courses.</p>
        </div>
      <?php else: ?>
        <?php foreach ($activeClasses as $cl): 
          $cProg = strtoupper(trim($cl['program_code'] ?? ''));
          $cYear = trim((string)($cl['year_level'] ?? ''));
          $cSec  = trim((string)($cl['section'] ?? ''));
          $tCode = $cl['teacher_code'] ?? '';
          $tName = trim(($cl['teacher_first'] ?? '') . ' ' . ($cl['teacher_last'] ?? '')) ?: $tCode;
          $tInit = strtoupper(($cl['teacher_first'] ? substr($cl['teacher_first'],0,1) : '') . ($cl['teacher_last'] ? substr($cl['teacher_last'],0,1) : '')) ?: 'TC';
          $subjCode = !empty($cl['subject']) ? $cl['subject'] : ($cl['class_code'] ?? 'SUBJ');
        ?>
        <div class="class-card" data-program="<?php echo htmlspecialchars($cProg); ?>" data-year="<?php echo htmlspecialchars($cYear); ?>" data-teacher="<?php echo htmlspecialchars($tCode); ?>" data-title="<?php echo htmlspecialchars(strtolower($cl['class_name'] . ' ' . $subjCode . ' ' . $cSec)); ?>">
          <div class="class-card-hdr">
            <div class="class-badges">
              <span class="badge-subject"><?php echo htmlspecialchars($subjCode); ?></span>
              <?php if ($cProg): ?><span class="badge-year"><?php echo htmlspecialchars($cProg); ?></span><?php endif; ?>
              <?php if ($cYear): ?><span class="badge-year"><?php echo htmlspecialchars($cYear); ?> Yr</span><?php endif; ?>
              <?php if ($cSec): ?><span class="badge-section">Sec <?php echo htmlspecialchars($cSec); ?></span><?php endif; ?>
            </div>
            <h4 class="class-title"><?php echo htmlspecialchars($cl['class_name']); ?></h4>
          </div>

          <div class="class-card-body">
            <div class="teacher-info">
              <div class="t-avatar"><?php echo $tInit; ?></div>
              <div class="t-details">
                <strong><?php echo htmlspecialchars($tName); ?></strong>
                <span>Faculty Instructor &bull; <?php echo htmlspecialchars($tCode); ?></span>
              </div>
            </div>

            <div class="metrics-bar">
              <div class="metric-item">
                <strong><i class="fa fa-users" style="color:#3b82f6;"></i> <?php echo (int)$cl['student_count']; ?></strong>
                <span>Enrolled Students</span>
              </div>
              <div class="metric-item">
                <strong><i class="fa fa-tasks" style="color:#10b981;"></i> <?php echo (int)$cl['total_assignments'] + (int)$cl['total_quizzes']; ?></strong>
                <span>Class Assessments</span>
              </div>
            </div>
          </div>

          <div class="class-card-actions">
            <a href="class_record_detail?id=<?php echo $cl['id']; ?>" class="btn-record" title="Open complete grade sheet &amp; student records">
              <i class="fa fa-table"></i> Class Record
            </a>
            <a href="class_view?id=<?php echo $cl['id']; ?>" class="btn-view-class" title="View class stream &amp; materials">
              <i class="fa fa-external-link"></i> View Class
            </a>
          </div>
        </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>

    <!-- Archived Classes Container (Initially hidden) -->
    <div id="archivedClassesGrid" class="classes-grid tab-content-grid" style="display:none;">
      <?php if (empty($archivedClasses)): ?>
        <div class="empty-state">
          <i class="fa fa-archive"></i>
          <h4>No Archived Class Records</h4>
          <p>No past or archived classes found for this department.</p>
        </div>
      <?php else: ?>
        <?php foreach ($archivedClasses as $cl): 
          $cProg = strtoupper(trim($cl['program_code'] ?? ''));
          $cYear = trim((string)($cl['year_level'] ?? ''));
          $cSec  = trim((string)($cl['section'] ?? ''));
          $tCode = $cl['teacher_code'] ?? '';
          $tName = trim(($cl['teacher_first'] ?? '') . ' ' . ($cl['teacher_last'] ?? '')) ?: $tCode;
          $tInit = strtoupper(($cl['teacher_first'] ? substr($cl['teacher_first'],0,1) : '') . ($cl['teacher_last'] ? substr($cl['teacher_last'],0,1) : '')) ?: 'TC';
          $subjCode = !empty($cl['subject']) ? $cl['subject'] : ($cl['class_code'] ?? 'SUBJ');
        ?>
        <div class="class-card" style="opacity:0.9;" data-program="<?php echo htmlspecialchars($cProg); ?>" data-year="<?php echo htmlspecialchars($cYear); ?>" data-teacher="<?php echo htmlspecialchars($tCode); ?>" data-title="<?php echo htmlspecialchars(strtolower($cl['class_name'] . ' ' . $subjCode . ' ' . $cSec)); ?>">
          <div class="class-card-hdr">
            <div class="class-badges">
              <span class="badge-subject" style="background:#f1f5f9;color:#64748b;"><?php echo htmlspecialchars($subjCode); ?></span>
              <span class="badge-year" style="background:#fee2e2;color:#991b1b;"><i class="fa fa-archive"></i> Archived</span>
              <?php if ($cProg): ?><span class="badge-year"><?php echo htmlspecialchars($cProg); ?></span><?php endif; ?>
              <?php if ($cYear): ?><span class="badge-year"><?php echo htmlspecialchars($cYear); ?> Yr</span><?php endif; ?>
              <?php if ($cSec): ?><span class="badge-section">Sec <?php echo htmlspecialchars($cSec); ?></span><?php endif; ?>
            </div>
            <h4 class="class-title"><?php echo htmlspecialchars($cl['class_name']); ?></h4>
          </div>

          <div class="class-card-body">
            <div class="teacher-info">
              <div class="t-avatar" style="background:#64748b;"><?php echo $tInit; ?></div>
              <div class="t-details">
                <strong><?php echo htmlspecialchars($tName); ?></strong>
                <span>Past Instructor &bull; <?php echo htmlspecialchars($tCode); ?></span>
              </div>
            </div>

            <div class="metrics-bar">
              <div class="metric-item">
                <strong><i class="fa fa-users" style="color:#64748b;"></i> <?php echo (int)$cl['student_count']; ?></strong>
                <span>Final Enrolled</span>
              </div>
              <div class="metric-item">
                <strong><i class="fa fa-tasks" style="color:#64748b;"></i> <?php echo (int)$cl['total_assignments'] + (int)$cl['total_quizzes']; ?></strong>
                <span>Assessments</span>
              </div>
            </div>
          </div>

          <div class="class-card-actions">
            <a href="class_record_detail?id=<?php echo $cl['id']; ?>" class="btn-record" style="background:#475569;" title="View archived final class record">
              <i class="fa fa-history"></i> Archived Record
            </a>
            <a href="class_view?id=<?php echo $cl['id']; ?>" class="btn-view-class" title="View class archive">
              <i class="fa fa-external-link"></i> View Class
            </a>
          </div>
        </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>

  </div>

  <footer class="td-footer" style="text-align:center;padding:16px;font-size:12px;color:#94a3b8;border-top:1px solid #e2e8f0;background:#fff;margin-top:auto;">
    CenLearn &bull; Department Head Academic Supervision &amp; Class Records
  </footer>
</div>

<script src="bower_components/jquery/dist/jquery.min.js"></script>
<script src="bower_components/bootstrap/dist/js/bootstrap.min.js"></script>
<script>
function openSidebar(){ document.getElementById('sidebar').classList.add('open'); document.getElementById('sidebarOverlay').classList.add('active'); }
function closeSidebar(){ document.getElementById('sidebar').classList.remove('open'); document.getElementById('sidebarOverlay').classList.remove('active'); }

function switchClassTab(tab) {
  $('.dept-tab-btn').removeClass('active');
  if (tab === 'active') {
    $('.dept-tab-btn:first').addClass('active');
    $('#activeClassesGrid').show();
    $('#archivedClassesGrid').hide();
  } else {
    $('.dept-tab-btn:last').addClass('active');
    $('#activeClassesGrid').hide();
    $('#archivedClassesGrid').show();
  }
  applyFilters();
}

function applyFilters() {
  var searchVal  = ($('#classSearchInput').val() || '').toLowerCase().trim();
  var progVal    = ($('#programFilter').val() || '').toUpperCase().trim();
  var yearVal    = ($('#yearFilter').val() || '').trim();
  var teacherVal = ($('#teacherFilter').val() || '').trim();

  var currentGrid = $('.tab-content-grid:visible');
  currentGrid.find('.class-card').each(function() {
    var $card = $(this);
    var title = $card.attr('data-title') || '';
    var prog  = $card.attr('data-program') || '';
    var year  = $card.attr('data-year') || '';
    var teach = $card.attr('data-teacher') || '';

    var matchSearch  = !searchVal || title.indexOf(searchVal) !== -1;
    var matchProg    = !progVal || prog === progVal;
    var matchYear    = !yearVal || year === yearVal;
    var matchTeacher = !teacherVal || teach === teacherVal;

    if (matchSearch && matchProg && matchYear && matchTeacher) {
      $card.show();
    } else {
      $card.hide();
    }
  });
}

$('#classSearchInput').on('input', applyFilters);
$('#programFilter, #yearFilter, #teacherFilter').on('change', applyFilters);
</script>
</body>
</html>
