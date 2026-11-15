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

$initials = $user['initials'] ?? (strtoupper(substr($user['first_name'] ?? 'T',0,1).substr($user['last_name'] ?? 'U',0,1)) ?: 'DH');
$displayName = $user['display_name'] ?? (trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')) ?: 'Department Head');
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>CenLearn — Bago City College</title>
  <link rel="icon" type="image/png" sizes="32x32" href="<?php echo cenlearn_base_url(); ?>/dist/img/favicon-32x32.png">
  <link rel="icon" type="image/png" sizes="16x16" href="<?php echo cenlearn_base_url(); ?>/dist/img/favicon-16x16.png">
  <link rel="shortcut icon" href="<?php echo cenlearn_base_url(); ?>/dist/img/favicon.ico">
  <link rel="apple-touch-icon" href="<?php echo cenlearn_base_url(); ?>/dist/img/favicon.png">
  <link rel="stylesheet" href="<?php echo cenlearn_base_url(); ?>/bower_components/bootstrap/dist/css/bootstrap.min.css">
  <link rel="stylesheet" href="<?php echo cenlearn_base_url(); ?>/bower_components/font-awesome/css/font-awesome.min.css">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="<?php echo cenlearn_base_url(); ?>/dist/css/cenlearn.css">
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="<?php echo cenlearn_base_url(); ?>/dist/css/cenlearn-teacher-ui.css?v=2.8">
  <style>
    *{box-sizing:border-box;}
    html,body{margin:0;padding:0;overflow-x:hidden;}
    body{font-family:'Inter',sans-serif;background:#f0f4f8;color:#1e293b;}
    .td-sidebar{position:fixed;top:0;left:0;height:100vh;overflow:hidden;z-index:200;transform:translateX(-240px);transition:transform .25s cubic-bezier(.4,0,.2,1);}
    .td-sidebar.open{transform:translateX(0);}
    @media(min-width:901px){.td-sidebar{transform:translateX(0);}}
    .td-main{margin-left:0;min-height:100vh;display:flex;flex-direction:column;}
    @media(min-width:901px){.td-main{margin-left:240px;}}
    .td-topbar{background:#fff;padding:8px 18px;min-height:52px;display:flex;align-items:center;justify-content:space-between;border-bottom:1px solid #e2e8f0;position:sticky;top:0;z-index:50;flex-wrap:wrap;gap:8px;}
    .td-topbar-title h3{font-size:15px;font-weight:700;color:#0f172a;margin:0;}
    .td-topbar-title p{font-size:11px;color:#64748b;margin:0;}
    .cl-hamburger{background:none;border:none;font-size:18px;color:#334155;cursor:pointer;padding:6px 10px;border-radius:8px;display:inline-flex;align-items:center;justify-content:center;min-height:38px;min-width:38px;}
    @media(min-width:901px){.cl-hamburger{display:none;}}
    .td-content{padding:16px 18px 36px;flex:1;}
    .profile-hero{background:linear-gradient(135deg,#0a1f0f 0%,#10b981 100%);border-radius:14px;overflow:hidden;margin-bottom:16px;position:relative;}
    .ph-dots{position:absolute;inset:0;opacity:.06;background-image:radial-gradient(circle,#fff 1.5px,transparent 1.5px);background-size:24px 24px;pointer-events:none;}
    .ph-inner{position:relative;z-index:1;padding:16px 20px;display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap;}
    .ph-info{flex:1;min-width:180px;}
    .ph-info h2{font-size:18px;font-weight:800;color:#fff;margin:0 0 3px;text-shadow:0 2px 6px rgba(0,0,0,.18);}
    .ph-pills{display:flex;flex-wrap:wrap;gap:6px;}
    .phpill{display:inline-flex;align-items:center;gap:5px;background:rgba(255,255,255,.15);color:rgba(255,255,255,.92);padding:3px 10px;border-radius:99px;font-size:10.5px;font-weight:600;border:1px solid rgba(255,255,255,.2);}
    .phpill.amber{background:rgba(245,158,11,.3);border-color:rgba(245,158,11,.5);color:#fef08a;}
    .phpill i{font-size:9.5px;opacity:.85;}
    .ph-stats{display:grid;grid-template-columns:repeat(4,1fr);gap:8px;flex-shrink:0;}
    .phstat{text-align:center;background:rgba(255,255,255,.12);border:1px solid rgba(255,255,255,.18);border-radius:10px;padding:8px 12px;min-width:70px;}
    .phstat strong{display:block;font-size:17px;font-weight:800;color:#fff;line-height:1;}
    .phstat span{font-size:9px;color:rgba(255,255,255,.7);font-weight:600;text-transform:uppercase;letter-spacing:.4px;}
    .td-grid{display:grid;grid-template-columns:1fr 1fr;gap:10px;}
    .td-card{background:#fff;border-radius:10px;border:1px solid #e2e8f0;overflow:hidden;box-shadow:0 1px 3px rgba(0,0,0,.02);}
    .td-card-hdr{padding:8px 14px;border-bottom:1px solid #f1f5f9;display:flex;align-items:center;justify-content:space-between;}
    .td-card-hdr h4{font-size:12px;font-weight:700;color:#0f172a;margin:0;display:flex;align-items:center;gap:6px;}
    .qa-grid{display:grid;grid-template-columns:1fr 1fr;gap:8px;padding:12px 14px;}
    .qa-btn{display:flex;align-items:center;gap:8px;padding:10px 12px;border-radius:9px;border:1.5px solid #e2e8f0;background:#f8fafc;text-decoration:none;color:#374151;font-size:12px;font-weight:600;transition:all .15s;font-family:'Inter',sans-serif;}
    .qa-btn:hover{border-color:#10b981;background:#f0fdf4;color:#059669;text-decoration:none;}
    .qa-btn i{font-size:15px;}
    .act-row{display:flex;align-items:center;gap:8px;padding:7px 12px;border-bottom:1px solid #f8fafc;}
    .act-row:last-child{border-bottom:none;}
    .act-row:hover{background:#f8fafc;}
    .act-ico{width:26px;height:26px;border-radius:6px;flex-shrink:0;display:flex;align-items:center;justify-content:center;background:linear-gradient(135deg,#f59e0b,#d97706);}
    .act-ico i{font-size:11px;color:#fff;}
    .act-body{flex:1;min-width:0;}
    .act-body strong{display:block;font-size:12px;font-weight:600;color:#0f172a;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
    .act-body span{font-size:10px;color:#94a3b8;}
    .act-time{font-size:10px;color:#94a3b8;white-space:nowrap;flex-shrink:0;}
    .empty-msg{text-align:center;padding:14px 12px;color:#94a3b8;font-size:11.5px;}
    .empty-msg i{display:block;font-size:16px;margin-bottom:4px;opacity:.4;}
    footer.td-footer{text-align:center;padding:12px;font-size:11px;color:#94a3b8;border-top:1px solid #e2e8f0;background:#fff;margin-top:auto;}
    @media(max-width:900px){
      .td-grid{grid-template-columns:1fr;}
      .ph-inner{flex-direction:column;align-items:flex-start;}
      .ph-stats{width:100%;margin-top:4px;grid-template-columns:repeat(4,1fr);}
    }
    @media(max-width:540px){
      .ph-inner{padding:14px;}
      .ph-info h2{font-size:16px;}
      .ph-stats{grid-template-columns:repeat(2,1fr);gap:6px;}
      .qa-grid{grid-template-columns:1fr;}
      .td-topbar{padding:6px 12px;}
      .td-content{padding:12px 12px 30px;}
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
      <li class="active"><a href="<?php echo cenlearn_base_url(); ?>/dept_overview"><i class="fa fa-tachometer"></i> Department Overview</a></li>
      <li><a href="<?php echo cenlearn_base_url(); ?>/dept_classes"><i class="fa fa-folder-open"></i> Records of Classes</a></li>
      <li><a href="<?php echo cenlearn_base_url(); ?>/dept_teachers"><i class="fa fa-users"></i> Department Teachers</a></li>
      <li><a href="<?php echo cenlearn_base_url(); ?>/dept_students"><i class="fa fa-graduation-cap"></i> Department Students</a></li>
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
    <a href="<?php echo cenlearn_base_url(); ?>/logout" class="sb-out" title="Sign Out"><i class="fa fa-sign-out"></i></a>
  </div>
</aside>

<div class="td-main">
  <header class="td-topbar">
    <div style="display:flex;align-items:center;gap:10px;">
      <button class="cl-hamburger" onclick="openSidebar()" aria-label="Menu"><i class="fa fa-bars"></i></button>
      <div class="td-topbar-title">
        <h3><?php echo htmlspecialchars($deptTitle); ?></h3>
        <p><?php echo date('l, F j, Y'); ?> &bull; Department Head Supervision</p>
      </div>
    </div>
  </header>

  <div class="td-content">

    <!-- Profile Hero matching Teacher Dashboard -->
    <div class="profile-hero">
      <div class="ph-dots"></div>
      <div class="ph-inner">
        <div class="ph-info">
          <h2><?php echo htmlspecialchars($deptTitle); ?></h2>
          <div class="ph-pills">
            <span class="phpill amber"><i class="fa fa-shield"></i> Dept Head (<?php echo htmlspecialchars($myDept); ?>)</span>
            <span class="phpill"><i class="fa fa-user"></i> <?php echo htmlspecialchars($displayName); ?></span>
            <span class="phpill"><i class="fa fa-book"></i> <?php echo count($deptCourses); ?> Program<?php echo count($deptCourses)!==1?'s':''; ?></span>
            <span class="phpill"><i class="fa fa-circle" style="color:#4ade80;font-size:7px;"></i> Active</span>
          </div>
        </div>
        <div class="ph-stats">
          <div class="phstat"><strong><?php echo $facultyCount; ?></strong><span>Faculty</span></div>
          <div class="phstat"><strong><?php echo $studentCount; ?></strong><span>Students</span></div>
          <div class="phstat"><strong><?php echo $deptClassesCount; ?></strong><span>Classes</span></div>
          <div class="phstat"><strong><?php echo $deptAssignCount + $deptQuizCount; ?></strong><span>Assessments</span></div>
        </div>
      </div>
    </div>

    <!-- Main Grid: Features & Recent Submissions -->
    <div class="td-grid">
      <!-- Quick Action Cards -->
      <div class="td-card">
        <div class="td-card-hdr">
          <h4><i class="fa fa-bolt" style="color:#f59e0b;"></i> Quick Actions</h4>
        </div>
        <div class="qa-grid">
          <a href="<?php echo cenlearn_base_url(); ?>/dept_classes" class="qa-btn"><i class="fa fa-folder-open" style="color:#10b981;"></i> Records of Classes</a>
          <a href="<?php echo cenlearn_base_url(); ?>/dept_teachers" class="qa-btn"><i class="fa fa-users" style="color:#3b82f6;"></i> Department Teachers</a>
          <a href="<?php echo cenlearn_base_url(); ?>/dept_students" class="qa-btn"><i class="fa fa-graduation-cap" style="color:#8b5cf6;"></i> Department Students</a>
          <a href="<?php echo cenlearn_base_url(); ?>/dept_reports" class="qa-btn"><i class="fa fa-bar-chart" style="color:#f59e0b;"></i> Academic Reports</a>
        </div>
      </div>

      <!-- Recent Department Submissions Feed -->
      <div class="td-card">
        <div class="td-card-hdr">
          <h4><i class="fa fa-history" style="color:#10b981;"></i> Recent Student Submissions</h4>
          <span style="font-size:11px;color:#64748b;font-weight:600;"><?php echo htmlspecialchars($myDept); ?> Dept</span>
        </div>
        <div>
          <?php if(!$recentDeptSubs || $recentDeptSubs->num_rows === 0): ?>
            <div class="empty-msg">
              <i class="fa fa-inbox"></i>
              No student submissions recorded for this department yet.
      </div>
      <?php else: ?>
        <?php while($sub = $recentDeptSubs->fetch_assoc()): ?>
              <div class="act-row">
                <div class="act-ico"><i class="fa fa-upload"></i></div>
                <div class="act-body">
                  <strong><?php echo htmlspecialchars(trim(($sub['last_name'] ?? '') . (!empty($sub['last_name']) && !empty($sub['first_name']) ? ', ' : '') . ($sub['first_name'] ?? ''))); ?></strong>
                  <span><?php echo htmlspecialchars($sub['task_title']); ?> &bull; <?php echo htmlspecialchars($sub['class_name']); ?></span>
                </div>
                <div class="act-time"><?php echo date('M d', strtotime($sub['submitted_at'])); ?></div>
              </div>
            <?php endwhile; ?>
          <?php endif; ?>
            </div>
          </div>
    </div>

  </div>
  <footer class="td-footer">CenLearn LMS &bull; Department Head Academic Supervision</footer>
</div>

<script src="<?php echo cenlearn_base_url(); ?>/bower_components/jquery/dist/jquery.min.js"></script>
<script src="<?php echo cenlearn_base_url(); ?>/bower_components/bootstrap/dist/js/bootstrap.min.js"></script>
<script>
function openSidebar(){ document.getElementById('sidebar').classList.add('open'); document.getElementById('sidebarOverlay').classList.add('active'); }
function closeSidebar(){ document.getElementById('sidebar').classList.remove('open'); document.getElementById('sidebarOverlay').classList.remove('active'); }
// #region agent log
(function(){function cs(sel){var el=document.querySelector(sel);if(!el)return null;var s=getComputedStyle(el);var b=el.getBoundingClientRect();return {display:s.display,pos:s.position,t:Math.round(b.top),h:Math.round(b.height)};}fetch('http://127.0.0.1:7737/ingest/f9b89d07-49f6-48f6-8eae-2306da468630',{method:'POST',headers:{'Content-Type':'application/json','X-Debug-Session-Id':'ad624f'},body:JSON.stringify({sessionId:'ad624f',runId:'post-fix',hypothesisId:'UI1',location:'dept_overview.php',message:'dept ui layout',data:{w:innerWidth,sidebar:cs('.td-sidebar'),main:cs('.td-main'),hero:cs('.profile-hero'),grid:cs('.td-grid')},timestamp:Date.now()})}).catch(function(){});})();
// #endregion
</script>
</body>
</html>
