<?php
if(session_status() === PHP_SESSION_NONE) session_start();
include '../includes/conn.php';
include '../includes/session.php';

$role   = strtoupper($user['user_group'] ?? '');
$myDept = strtoupper(trim($user['department'] ?? ''));

// Only Department Heads (ADMIN) or SUPERADMIN with assigned department can access
if(!in_array($role, ['ADMIN', 'SUPERADMIN']) || empty($myDept)){
    header('Location: ' . cenlearn_base_url() . '/dashboard'); exit;
}

include_once '../includes/programs.php';

$DEPT_NAMES = [
    'IS'   => 'Information Systems Department',
    'CRIM' => 'Criminology Department',
    'EDUC' => 'Teacher Education Department',
    'ART'  => 'Arts & Sciences Department'
];

$deptTitle   = $DEPT_NAMES[$myDept] ?? "$myDept Department";
$deptCourses = function_exists('get_programs_for_department') ? get_programs_for_department($myDept) : [$myDept];
if(!empty($user['program_description'])){
    $customCourses = array_filter(array_map('trim', explode(',', $user['program_description'])));
    if(!empty($customCourses)) $deptCourses = array_unique(array_merge($deptCourses, $customCourses));
}

$deptEsc = $conn->real_escape_string($myDept);

// 1. Department Faculty Count
$qFaculty = $conn->query("SELECT COUNT(*) AS c FROM users WHERE department='$deptEsc' AND user_group IN ('TEACHER','ADMIN')");
$facultyCount = (int)($qFaculty ? $qFaculty->fetch_assoc()['c'] : 0);

// 2. Department Students Count (across department programs)
$courseInSql = "'" . implode("','", array_map(function($c) use ($conn){ return $conn->real_escape_string($c); }, $deptCourses)) . "'";
$qStudents = $conn->query("SELECT COUNT(DISTINCT user_code) AS c FROM users WHERE user_group='STUDENT' AND (department='$deptEsc' OR program_code IN ($courseInSql))");
$studentCount = (int)($qStudents ? $qStudents->fetch_assoc()['c'] : 0);

// 3. Department Active Classes Count
$qClasses = $conn->query("
    SELECT COUNT(DISTINCT c.id) AS c 
    FROM classes c 
    JOIN users u ON c.teacher_code = u.user_code 
    WHERE (u.department='$deptEsc' OR c.program_code IN ($courseInSql)) 
      AND (c.is_archived=0 OR c.is_archived IS NULL) 
      AND (c.is_subject_only=0 OR c.is_subject_only IS NULL)
");
$deptClassesCount = (int)($qClasses ? $qClasses->fetch_assoc()['c'] : 0);

// 4. Department Quizzes & Assignments Count
$qAssign = $conn->query("
    SELECT COUNT(DISTINCT a.id) AS c 
    FROM assignments a 
    JOIN classes c ON a.class_id = c.id 
    JOIN users u ON c.teacher_code = u.user_code 
    WHERE (u.department='$deptEsc' OR c.program_code IN ($courseInSql))
");
$deptAssignCount = (int)($qAssign ? $qAssign->fetch_assoc()['c'] : 0);

$qQuizzes = $conn->query("
    SELECT COUNT(DISTINCT q.id) AS c 
    FROM quizzes q 
    JOIN classes c ON q.class_id = c.id 
    JOIN users u ON c.teacher_code = u.user_code 
    WHERE (u.department='$deptEsc' OR c.program_code IN ($courseInSql))
");
$deptQuizCount = (int)($qQuizzes ? $qQuizzes->fetch_assoc()['c'] : 0);

// 5. Recent Department Class Submissions
$recentDeptSubs = $conn->query("
    SELECT s.submitted_at, s.grade, u.first_name, u.last_name, u.user_code AS student_id,
           a.title AS task_title, c.class_name, t.first_name AS t_fn, t.last_name AS t_ln
    FROM assignment_submissions s 
    JOIN assignments a ON s.assignment_id = a.id 
    JOIN classes c ON a.class_id = c.id 
    JOIN users u ON s.student_code = u.user_code 
    JOIN users t ON c.teacher_code = t.user_code
    WHERE (t.department='$deptEsc' OR c.program_code IN ($courseInSql))
    ORDER BY s.submitted_at DESC LIMIT 6
");
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>CenLearn — Department Head Overview</title>
  <link rel="stylesheet" href="bower_components/bootstrap/dist/css/bootstrap.min.css">
  <link rel="stylesheet" href="bower_components/font-awesome/css/font-awesome.min.css">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="dist/css/cenlearn.css">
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

    /* Dept Hero */
    .dept-hero {
      background: linear-gradient(135deg, #1e293b 0%, #0f172a 60%, #1e1b4b 100%);
      border-radius: 20px; padding: 28px 32px; color: #fff; margin-bottom: 24px;
      position: relative; overflow: hidden; box-shadow: 0 10px 25px rgba(15,23,42,.15);
    }
    .dept-hero::before {
      content: ''; position: absolute; top: -60px; right: -60px; width: 220px; height: 220px;
      border-radius: 50%; background: radial-gradient(circle, rgba(245,158,11,.25), transparent 70%);
      pointer-events: none;
    }
    .dept-hero-inner { position: relative; z-index: 1; display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 20px; }
    .dept-hero-info h2 { font-size: 22px; font-weight: 800; margin: 0 0 6px; display: flex; align-items: center; gap: 10px; }
    .dept-hero-info p { font-size: 13.5px; color: #94a3b8; margin: 0 0 14px; }
    .dept-pills { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
    .dept-pill {
      background: rgba(255,255,255,.1); backdrop-filter: blur(4px); padding: 5px 12px;
      border-radius: 99px; font-size: 11.5px; font-weight: 700; color: #f8fafc; border: 1px solid rgba(255,255,255,.15);
    }
    .dept-pill.amber { background: rgba(245,158,11,.25); color: #fde68a; border-color: rgba(245,158,11,.4); }

    /* Stats Grid */
    .stat-grid {
      display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
      gap: 16px; margin-bottom: 24px;
    }
    .stat-card {
      background: #fff; border-radius: 16px; border: 1px solid #e2e8f0;
      padding: 20px; display: flex; align-items: center; gap: 14px;
      box-shadow: 0 1px 4px rgba(0,0,0,.04); transition: transform .2s, box-shadow .2s;
    }
    .stat-card:hover { transform: translateY(-2px); box-shadow: 0 6px 16px rgba(0,0,0,.06); }
    .stat-icon {
      width: 48px; height: 48px; border-radius: 12px;
      display: flex; align-items: center; justify-content: center; flex-shrink: 0;
    }
    .stat-icon i { font-size: 20px; color: #fff; }
    .stat-info strong { display: block; font-size: 24px; font-weight: 800; color: #0f172a; line-height: 1; }
    .stat-info span { font-size: 12px; color: #64748b; font-weight: 600; margin-top: 4px; display: block; }

    /* Quick Cards Grid */
    .action-cards {
      display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
      gap: 16px; margin-bottom: 24px;
    }
    .act-box {
      background: #fff; border: 1px solid #e2e8f0; border-radius: 16px; padding: 22px;
      display: flex; flex-direction: column; justify-content: space-between; gap: 14px;
      text-decoration: none; color: inherit; transition: all .2s;
    }
    .act-box:hover { transform: translateY(-3px); border-color: #cbd5e1; box-shadow: 0 8px 20px rgba(0,0,0,.06); }
    .act-box h4 { margin: 0 0 6px; font-size: 15px; font-weight: 700; color: #0f172a; display: flex; align-items: center; gap: 8px; }
    .act-box p { margin: 0; font-size: 12.5px; color: #64748b; line-height: 1.5; }
    .act-box .box-link { font-size: 12px; font-weight: 700; color: #2563eb; display: inline-flex; align-items: center; gap: 5px; }

    .feed-card { background: #fff; border-radius: 16px; border: 1px solid #e2e8f0; padding: 20px 24px; }
    .feed-hdr { display: flex; align-items: center; justify-content: space-between; margin-bottom: 16px; padding-bottom: 12px; border-bottom: 1px solid #f1f5f9; }
    .feed-hdr h4 { margin: 0; font-size: 15px; font-weight: 700; color: #0f172a; }

    .feed-item { display: flex; align-items: center; justify-content: space-between; padding: 12px 0; border-bottom: 1px solid #f8fafc; }
    .feed-item:last-child { border-bottom: none; }
    .feed-left { display: flex; align-items: center; gap: 12px; }
    .feed-icon { width: 36px; height: 36px; border-radius: 10px; background: #eff6ff; color: #2563eb; display: flex; align-items: center; justify-content: center; font-size: 14px; flex-shrink: 0; }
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
      <li class="active"><a href="dept_overview"><i class="fa fa-tachometer"></i> Department Overview</a></li>
      <li><a href="dept_classes"><i class="fa fa-folder-open"></i> Records of Classes</a></li>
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
        <h3><?php echo htmlspecialchars($deptTitle); ?></h3>
        <p>Department Head Supervision &amp; Academic Management</p>
      </div>
    </div>
    <div style="display:flex;align-items:center;gap:10px;">
      <span class="badge-cl badge-amber"><i class="fa fa-shield"></i> Dept Head: <?php echo htmlspecialchars($myDept); ?></span>
    </div>
  </header>

  <div class="td-content">

    <!-- Dept Hero -->
    <div class="dept-hero">
      <div class="dept-hero-inner">
        <div class="dept-hero-info">
          <h2>
            <i class="fa fa-university" style="color:#f59e0b;"></i>
            <?php echo htmlspecialchars($deptTitle); ?>
          </h2>
          <p>Supervising department faculty, monitoring active student rosters, and reviewing curriculum performance.</p>
          <div class="dept-pills">
            <span class="dept-pill amber"><i class="fa fa-shield"></i> Department Code: <strong><?php echo htmlspecialchars($myDept); ?></strong></span>
            <span class="dept-pill"><i class="fa fa-book"></i> Programs: <strong><?php echo htmlspecialchars(implode(', ', $deptCourses)); ?></strong></span>
            <span class="dept-pill"><i class="fa fa-user"></i> Head: <strong><?php echo htmlspecialchars($displayName); ?></strong></span>
          </div>
        </div>
      </div>
    </div>

    <!-- Stats Grid -->
    <div class="stat-grid">
      <div class="stat-card">
        <div class="stat-icon" style="background:linear-gradient(135deg,#3b82f6,#1d4ed8);">
          <i class="fa fa-users"></i>
        </div>
        <div class="stat-info">
          <strong><?php echo $facultyCount; ?></strong>
          <span>Department Faculty</span>
        </div>
      </div>
      <div class="stat-card">
        <div class="stat-icon" style="background:linear-gradient(135deg,#10b981,#059669);">
          <i class="fa fa-graduation-cap"></i>
        </div>
        <div class="stat-info">
          <strong><?php echo $studentCount; ?></strong>
          <span>Enrolled Students</span>
        </div>
      </div>
      <div class="stat-card">
        <div class="stat-icon" style="background:linear-gradient(135deg,#8b5cf6,#6d28d9);">
          <i class="fa fa-book"></i>
        </div>
        <div class="stat-info">
          <strong><?php echo $deptClassesCount; ?></strong>
          <span>Active Classes</span>
        </div>
      </div>
      <div class="stat-card">
        <div class="stat-icon" style="background:linear-gradient(135deg,#f59e0b,#d97706);">
          <i class="fa fa-tasks"></i>
        </div>
        <div class="stat-info">
          <strong><?php echo $deptAssignCount + $deptQuizCount; ?></strong>
          <span>Assessments &amp; Quizzes</span>
        </div>
      </div>
    </div>

    <!-- Action Boxes -->
    <div class="action-cards">
      <a href="dept_classes" class="act-box">
        <div>
          <h4><i class="fa fa-folder-open" style="color:#f59e0b;"></i> Records of Classes</h4>
          <p>Inspect academic class records, student rosters, grading sheets, and schedules for all department courses.</p>
        </div>
        <span class="box-link">View Class Records <i class="fa fa-arrow-right"></i></span>
      </a>

      <a href="dept_teachers" class="act-box">
        <div>
          <h4><i class="fa fa-users" style="color:#3b82f6;"></i> Department Teachers</h4>
          <p>Monitor assigned faculty in your department, their active subject loads, attendance tracking, and student counts.</p>
        </div>
        <span class="box-link">Manage Faculty <i class="fa fa-arrow-right"></i></span>
      </a>

      <a href="dept_students" class="act-box">
        <div>
          <h4><i class="fa fa-graduation-cap" style="color:#10b981;"></i> Department Students</h4>
          <p>View student directory across your department's programs (<?php echo htmlspecialchars(implode(', ', $deptCourses)); ?>).</p>
        </div>
        <span class="box-link">View Student Directory <i class="fa fa-arrow-right"></i></span>
      </a>

      <a href="dept_reports" class="act-box">
        <div>
          <h4><i class="fa fa-bar-chart" style="color:#8b5cf6;"></i> Academic Reports</h4>
          <p>Review grade distributions, passing rates, and assignment/quiz completion statistics for department classes.</p>
        </div>
        <span class="box-link">Open Analytics <i class="fa fa-arrow-right"></i></span>
      </a>
    </div>

    <!-- Recent Submissions Feed -->
    <div class="feed-card">
      <div class="feed-hdr">
        <h4><i class="fa fa-history" style="color:#f59e0b;"></i> Recent Department Submissions</h4>
        <span class="badge-cl badge-slate"><?php echo htmlspecialchars($myDept); ?> Department</span>
      </div>
      <?php if(!$recentDeptSubs || $recentDeptSubs->num_rows === 0): ?>
        <p style="color:#94a3b8;font-size:13px;margin:12px 0;">No student submissions recorded for this department yet.</p>
      <?php else: ?>
        <?php while($sub = $recentDeptSubs->fetch_assoc()): ?>
          <div class="feed-item">
            <div class="feed-left">
              <div class="feed-icon"><i class="fa fa-file-text-o"></i></div>
              <div>
                <strong style="font-size:13.5px;color:#0f172a;display:block;">
                  <?php echo htmlspecialchars(trim(($sub['last_name'] ?? '') . (!empty($sub['last_name']) && !empty($sub['first_name']) ? ', ' : '') . ($sub['first_name'] ?? ''))); ?>
                </strong>
                <span style="font-size:12px;color:#64748b;">
                  Task: <strong><?php echo htmlspecialchars($sub['task_title']); ?></strong> &bull; Class: <?php echo htmlspecialchars($sub['class_name']); ?> (Instructor: <?php echo htmlspecialchars($sub['t_fn'].' '.$sub['t_ln']); ?>)
                </span>
              </div>
            </div>
            <div style="font-size:12px;color:#94a3b8;font-weight:600;">
              <?php echo date('M d, Y h:i A', strtotime($sub['submitted_at'])); ?>
            </div>
          </div>
        <?php endwhile; ?>
      <?php endif; ?>
    </div>

  </div>
  <footer class="cl-footer">CenLearn — Department Head Supervision</footer>
</div>

<script src="bower_components/jquery/dist/jquery.min.js"></script>
<script src="bower_components/bootstrap/dist/js/bootstrap.min.js"></script>
<script>
function openSidebar(){ document.getElementById('sidebar').classList.add('open'); document.getElementById('sidebarOverlay').classList.add('active'); }
function closeSidebar(){ document.getElementById('sidebar').classList.remove('open'); document.getElementById('sidebarOverlay').classList.remove('active'); }
</script>
</body>
</html>
