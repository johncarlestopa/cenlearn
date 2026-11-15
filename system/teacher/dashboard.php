<?php
include '../includes/session.php';
include '../includes/conn.php';
include '../includes/programs.php';

// TechnoPal auto-sync (background, throttled every 30 min)
include_once __DIR__ . '/../includes/technopal_autosync.php';
if (in_array(strtoupper($user['user_group'] ?? ''), ['TEACHER', 'ADMIN'], true) && function_exists('cenlearn_tp_autosync_trigger')) {
    cenlearn_tp_autosync_trigger($conn, $user['user_code'] ?? '');
}

// Auto-heal missing columns if running on an older database
if (function_exists('safeAddColumns')) {
    safeAddColumns($conn, 'classes', [
        'is_subject_only' => 'tinyint(1) NOT NULL DEFAULT 0',
        'is_archived'     => 'tinyint(1) NOT NULL DEFAULT 0',
        'school_year'     => 'varchar(20) DEFAULT NULL',
        'schedule_json'   => 'text DEFAULT NULL'
    ]);
}

$tc = $conn->real_escape_string($user['user_code'] ?? '');

$fetchCount = function($sql) use ($conn) {
    try {
        $r = $conn->query($sql);
        if ($r && ($row = $r->fetch_assoc())) {
            return (int)($row['c'] ?? 0);
        }
    } catch (\Throwable $e) {}
    return 0;
};

// Classes: active only (not archived, not subject-only) — matches what classes.php shows
$totalClasses  = $fetchCount("SELECT COUNT(*) AS c FROM classes WHERE teacher_code='$tc' AND (is_archived=0 OR is_archived IS NULL) AND (is_subject_only=0 OR is_subject_only IS NULL)");
// Students: distinct students enrolled in ACTIVE classes only (avoids inflation from archived classes)
$totalStudents = $fetchCount("SELECT COUNT(DISTINCT cm.user_code) AS c FROM class_members cm JOIN classes c ON cm.class_id=c.id JOIN users u ON cm.user_code=u.user_code WHERE c.teacher_code='$tc' AND u.user_group='STUDENT' AND (c.is_archived=0 OR c.is_archived IS NULL) AND (c.is_subject_only=0 OR c.is_subject_only IS NULL)");
// Assignments: LEFT JOIN so teacher_code on assignment is also matched; active non-subject-only classes
$totalAssign   = $fetchCount("SELECT COUNT(DISTINCT a.id) AS c FROM assignments a LEFT JOIN classes c ON a.class_id=c.id WHERE (a.teacher_code='$tc' OR c.teacher_code='$tc') AND (c.is_archived=0 OR c.is_archived IS NULL) AND (c.is_subject_only=0 OR c.is_subject_only IS NULL)");
// Quizzes: LEFT JOIN on class so standalone quizzes (class_id=0/NULL) are counted; active non-subject-only only
$totalQuizzes  = $fetchCount("SELECT COUNT(DISTINCT q.id) AS c FROM quizzes q LEFT JOIN classes c ON q.class_id=c.id AND q.class_id > 0 WHERE q.teacher_code='$tc' AND (q.class_id IS NULL OR q.class_id=0 OR ((c.is_archived=0 OR c.is_archived IS NULL) AND (c.is_subject_only=0 OR c.is_subject_only IS NULL)))");


$recentSubs = null;
try {
    $recentSubs = $conn->query("
        SELECT s.submitted_at, u.first_name, u.last_name, a.title AS assign_title, c.class_name
        FROM assignment_submissions s JOIN assignments a ON s.assignment_id=a.id
        JOIN classes c ON a.class_id=c.id JOIN users u ON s.student_code=u.user_code
        WHERE c.teacher_code='$tc' AND (c.is_subject_only=0 OR c.is_subject_only IS NULL) ORDER BY s.submitted_at DESC LIMIT 6
    ");
} catch (\Throwable $e) {}

$recentQuizSubs = null;
try {
    $recentQuizSubs = $conn->query("
        SELECT qs.submitted_at, qs.score, qs.total_points, u.first_name, u.last_name, q.title AS quiz_title, c.class_name
        FROM quiz_submissions qs JOIN quizzes q ON qs.quiz_id=q.id
        JOIN classes c ON q.class_id=c.id JOIN users u ON qs.student_code=u.user_code
        WHERE c.teacher_code='$tc' AND (c.is_subject_only=0 OR c.is_subject_only IS NULL) ORDER BY qs.submitted_at DESC LIMIT 6
    ");
} catch (\Throwable $e) {}

$liveSession = null;
try {
    $lsRes = $conn->query("
        SELECT ls.*, c.class_name FROM live_sessions ls JOIN classes c ON ls.class_id=c.id
        WHERE c.teacher_code='$tc' AND ls.status='live' AND (c.is_subject_only=0 OR c.is_subject_only IS NULL) LIMIT 1
    ");
    if ($lsRes && $lsRes->num_rows > 0) {
        $liveSession = $lsRes->fetch_assoc();
    }
} catch (\Throwable $e) {}

$sections = [];
try {
    $sectionsQ = $conn->query("SELECT DISTINCT section FROM users WHERE section!='' AND section IS NOT NULL AND user_group='STUDENT' ORDER BY section");
    if ($sectionsQ) {
        while($s = $sectionsQ->fetch_assoc()) {
            if (!empty($s['section'])) $sections[] = $s['section'];
        }
    }
} catch (\Throwable $e) {}

$managed_subjects = [];
try {
    $subjects_query = $conn->query("
        SELECT id, class_code, subject, class_name, program_code FROM classes 
        WHERE teacher_code='$tc' AND is_subject_only=1 
        ORDER BY subject ASC
    ");
    if ($subjects_query) {
        while($row = $subjects_query->fetch_assoc()) {
            $managed_subjects[] = $row;
        }
    }
} catch (\Throwable $e) {}

$initials = $user['initials'] ?? (strtoupper(substr($user['first_name'] ?? 'T',0,1).substr($user['last_name'] ?? 'U',0,1)) ?: 'TC');
$displayName = $user['display_name'] ?? (trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')) ?: ((strtoupper($user['user_group'] ?? '') === 'ADMIN') ? 'Department Head' : 'Teacher'));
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
  <link rel="stylesheet" href="bower_components/bootstrap/dist/css/bootstrap.min.css">
  <link rel="stylesheet" href="bower_components/font-awesome/css/font-awesome.min.css">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="dist/css/cenlearn.css">
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <style>
    *{box-sizing:border-box;}
    html,body{margin:0;padding:0;overflow-x:hidden;}
    body{font-family:'Inter',sans-serif;background:#f0f4f8;color:#1e293b;}
    
    /* Navigation Sidebar */
    .td-sidebar{position:fixed;top:0;left:0;width:240px;height:100vh;background:linear-gradient(180deg,#0a1f0f 0%,#0d3320 55%,#065f46 100%);display:flex;flex-direction:column;z-index:200;transition:transform .25s cubic-bezier(.4,0,.2,1);transform:translateX(-240px);}
    .td-sidebar.open{transform:translateX(0);}
    @media(min-width:901px){.td-sidebar{transform:translateX(0);}}
    .sb-brand{padding:18px 18px 14px;border-bottom:1px solid rgba(255,255,255,.08);}
    .sb-logo{width:34px;height:34px;border-radius:8px;background:linear-gradient(135deg,#10b981,#059669);display:inline-flex;align-items:center;justify-content:center;margin-bottom:6px;box-shadow:0 3px 10px rgba(16,185,129,.35);}
    .sb-logo i{color:#fff;font-size:15px;}
    .sb-brand h2{color:#fff;font-size:16px;font-weight:800;margin:0;}
    .sb-brand h2 span{color:#34d399;}
    .sb-brand p{color:rgba(255,255,255,.35);font-size:9.5px;margin:2px 0 0;}
    .sb-nav{flex:1;padding:10px 0;overflow-y:auto;}
    .sb-section{padding:8px 18px 4px;font-size:9px;font-weight:700;color:rgba(255,255,255,.25);letter-spacing:1.4px;text-transform:uppercase;}
    .sb-nav ul{list-style:none;margin:0;padding:0;}
    .sb-nav li a{display:flex;align-items:center;gap:10px;padding:9px 18px;color:rgba(255,255,255,.6);text-decoration:none;font-size:12.5px;font-weight:500;transition:all .18s;border-left:3px solid transparent;}
    .sb-nav li a:hover{background:rgba(255,255,255,.07);color:#fff;}
    .sb-nav li.active a{background:rgba(52,211,153,.12);color:#fff;border-left-color:#34d399;}
    .sb-nav li a i{width:17px;text-align:center;font-size:14px;}
    .sb-footer{padding:12px 18px;border-top:1px solid rgba(255,255,255,.07);}
    .sb-user{display:flex;align-items:center;gap:10px;margin-bottom:8px;}
    .sb-av{width:32px;height:32px;border-radius:8px;background:linear-gradient(135deg,#10b981,#059669);display:flex;align-items:center;justify-content:center;font-size:12px;font-weight:800;color:#fff;flex-shrink:0;}
    .sb-meta strong{display:block;color:#fff;font-size:11.5px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:140px;}
    .sb-meta span{color:rgba(255,255,255,.4);font-size:9.5px;}
    .sb-out{display:flex;align-items:center;justify-content:center;gap:6px;padding:7px;width:100%;background:rgba(255,255,255,.07);color:rgba(255,255,255,.6);border:1px solid rgba(255,255,255,.1);border-radius:6px;font-size:11.5px;font-weight:500;text-decoration:none;transition:background .2s;}
    .sb-out:hover{background:rgba(255,255,255,.13);color:#fff;}

    /* Layout Main */
    .td-main{margin-left:0;min-height:100vh;display:flex;flex-direction:column;transition:margin 0s;}
    @media(min-width:901px){.td-main{margin-left:240px;}}
    .td-topbar{background:#fff;padding:8px 18px;height:auto;min-height:52px;display:flex;align-items:center;justify-content:space-between;border-bottom:1px solid #e2e8f0;position:sticky;top:0;z-index:50;box-shadow:0 1px 4px rgba(0,0,0,.04);flex-wrap:wrap;gap:8px;}
    .td-topbar-title h3{font-size:15px;font-weight:700;color:#0f172a;margin:0;}
    .td-topbar-title p{font-size:11px;color:#64748b;margin:0;}
    .btn-green-sm{display:inline-flex;align-items:center;gap:6px;padding:6px 12px;background:linear-gradient(135deg,#10b981,#059669);color:#fff;border:none;border-radius:7px;font-size:11.5px;font-weight:600;font-family:'Inter',sans-serif;cursor:pointer;text-decoration:none;transition:opacity .2s;}
    .btn-green-sm:hover{opacity:.88;color:#fff;}
    .td-content{padding:16px 18px 36px;flex:1;}
    
    /* Compact Profile Hero */
    .profile-hero{background:linear-gradient(135deg,#0a1f0f 0%,#10b981 100%);border-radius:14px;overflow:hidden;margin-bottom:16px;position:relative;}
    .ph-dots{position:absolute;inset:0;opacity:.06;background-image:radial-gradient(circle,#fff 1.5px,transparent 1.5px);background-size:24px 24px;pointer-events:none;}
    .ph-inner{position:relative;z-index:1;padding:16px 20px;display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap;}
    .ph-av{width:54px;height:54px;border-radius:50%;background:rgba(255,255,255,.15);border:2.5px solid rgba(255,255,255,.3);display:flex;align-items:center;justify-content:center;font-size:20px;font-weight:800;color:#fff;flex-shrink:0;box-shadow:0 3px 12px rgba(0,0,0,.15);}
    .ph-info{flex:1;min-width:180px;}
    .ph-info h2{font-size:18px;font-weight:800;color:#fff;margin:0 0 3px;text-shadow:0 2px 6px rgba(0,0,0,.18);}
    .ph-info .uid{font-size:11px;color:rgba(255,255,255,.65);margin-bottom:6px;font-family:monospace;letter-spacing:.8px;}
    .ph-pills{display:flex;flex-wrap:wrap;gap:6px;}
    .phpill{display:inline-flex;align-items:center;gap:5px;background:rgba(255,255,255,.15);color:rgba(255,255,255,.92);padding:3px 10px;border-radius:99px;font-size:10.5px;font-weight:600;border:1px solid rgba(255,255,255,.2);}
    .phpill i{font-size:9.5px;opacity:.85;}
    .ph-stats{display:grid;grid-template-columns:repeat(4,1fr);gap:8px;flex-shrink:0;}
    .phstat{text-align:center;background:rgba(255,255,255,.12);border:1px solid rgba(255,255,255,.18);border-radius:10px;padding:8px 12px;min-width:70px;}
    .phstat strong{display:block;font-size:17px;font-weight:800;color:#fff;line-height:1;}
    .phstat span{font-size:9px;color:rgba(255,255,255,.7);font-weight:600;text-transform:uppercase;letter-spacing:.4px;}
    
    /* Live banner */
    .live-banner{background:linear-gradient(135deg,#ef4444,#dc2626);border-radius:10px;padding:10px 14px;margin-bottom:14px;display:flex;align-items:center;gap:10px;}
    .live-dot{width:8px;height:8px;border-radius:50%;background:#fff;animation:blink 1.4s infinite;flex-shrink:0;}
    @keyframes blink{0%,100%{opacity:1;}50%{opacity:.3;}}
    
    /* Grid Layout */
    .td-grid{display:grid;grid-template-columns:1fr 1fr;gap:10px;}
    .td-card{background:#fff;border-radius:10px;border:1px solid #e2e8f0;overflow:hidden;box-shadow:0 1px 3px rgba(0,0,0,.02);}
    .td-card-hdr{padding:8px 14px;border-bottom:1px solid #f1f5f9;display:flex;align-items:center;justify-content:space-between;}
    .td-card-hdr h4{font-size:12px;font-weight:700;color:#0f172a;margin:0;display:flex;align-items:center;gap:6px;}
    .act-row{display:flex;align-items:center;gap:8px;padding:7px 12px;border-bottom:1px solid #f8fafc;transition:background .15s;}
    .act-row:last-child{border-bottom:none;}
    .act-row:hover{background:#f8fafc;}
    .act-ico{width:26px;height:26px;border-radius:6px;flex-shrink:0;display:flex;align-items:center;justify-content:center;}
    .act-ico i{font-size:11px;color:#fff;}
    .act-body{flex:1;min-width:0;}
    .act-body strong{display:block;font-size:12px;font-weight:600;color:#0f172a;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
    .act-body span{font-size:10px;color:#94a3b8;}
    .act-time{font-size:10px;color:#94a3b8;white-space:nowrap;flex-shrink:0;}
    .act-score{font-size:11px;font-weight:700;white-space:nowrap;margin-left:4px;}
    .empty-msg{text-align:center;padding:14px 12px;color:#94a3b8;font-size:11.5px;}
    .empty-msg i{display:block;font-size:16px;margin-bottom:4px;opacity:.4;}
    
    /* Quick actions */
    .qa-grid{display:grid;grid-template-columns:1fr 1fr;gap:8px;padding:12px 14px;}
    .qa-btn{display:flex;align-items:center;gap:8px;padding:10px 12px;border-radius:9px;border:1.5px solid #e2e8f0;background:#f8fafc;text-decoration:none;color:#374151;font-size:12px;font-weight:600;transition:all .15s;cursor:pointer;font-family:'Inter',sans-serif;}
    .qa-btn:hover{border-color:#10b981;background:#f0fdf4;color:#059669;text-decoration:none;}
    .qa-btn i{font-size:15px;}
    /* Form fields */
    .fc{width:100%;padding:8px 11px;border:1.5px solid #e2e8f0;border-radius:8px;font-size:12px;font-family:'Inter',sans-serif;background:#f9fafb;color:#1e293b;transition:border-color .2s;}
    .fc:focus{outline:none;border-color:#10b981;background:#fff;}
    .fc option{padding:5px;}
    .m-alert{padding:8px 12px;border-radius:8px;font-size:12px;display:flex;align-items:flex-start;gap:8px;margin-top:10px;}
    .m-alert.success{background:#f0fdf4;color:#166534;border:1px solid #bbf7d0;}
    .m-alert.danger{background:#fef2f2;color:#991b1b;border:1px solid #fecaca;}
    footer.td-footer{text-align:center;padding:12px;font-size:11px;color:#94a3b8;border-top:1px solid #e2e8f0;background:#fff;}
    
    /* Responsive Media Breakpoints */
    @media(max-width:900px){
      .td-grid{grid-template-columns:1fr;}
      .ph-inner{flex-direction:column;align-items:flex-start;}
      .ph-stats{width:100%;margin-top:4px;grid-template-columns:repeat(4,1fr);}
    }
    @media(max-width:540px){
      .ph-inner{padding:14px 14px;}
      .ph-av{width:46px;height:46px;font-size:17px;}
      .ph-info h2{font-size:16px;}
      .ph-stats{grid-template-columns:repeat(2,1fr);gap:6px;}
      .qa-grid{grid-template-columns:1fr;}
      .td-topbar{padding:6px 12px;}
      .td-content{padding:12px 12px 30px;}
      .act-row{padding:8px 12px;}
      .hide-mobile{display:none !important;}
    }
  </style>
  <link rel="stylesheet" href="dist/css/cenlearn-teacher-ui.css?v=2.8">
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
      <li class="active"><a href="dashboard"><i class="fa fa-th-large"></i> Dashboard</a></li>
      <li><a href="classes"><i class="fa fa-book"></i> Classes</a></li>
      <li><a href="quizzes"><i class="fa fa-question-circle"></i> Quizzes</a></li>
      <li><a href="question_bank"><i class="fa fa-cubes"></i> Question Bank</a></li>
      <li><a href="assignments"><i class="fa fa-database"></i> Assignments</a></li>
      <li><a href="attendance"><i class="fa fa-calendar-check-o"></i> Attendance</a></li>
      <li><a href="class_record"><i class="fa fa-table"></i> Class Record</a></li>
      <li><a href="subject_repository"><i class="fa fa-archive"></i> Subject Repository</a></li>
      <li><a href="meeting_room"><i class="fa fa-video-camera"></i> Meeting Room</a></li>
    </ul>
    <?php if(strtoupper($user['user_group'] ?? '') === 'ADMIN'): ?>
    <div class="sb-section" style="margin-top:16px;color:#fcd34d;"><i class="fa fa-shield"></i> Department Head</div>
    <ul>
      <li><a href="dept_overview"><i class="fa fa-tachometer"></i> Department Overview</a></li>
      <li><a href="dept_classes"><i class="fa fa-folder-open"></i> Records of Classes</a></li>
      <li><a href="dept_teachers"><i class="fa fa-users"></i> Department Teachers</a></li>
      <li><a href="dept_students"><i class="fa fa-graduation-cap"></i> Department Students</a></li>
      <li><a href="dept_reports"><i class="fa fa-bar-chart"></i> Academic Reports</a></li>
    </ul>
    <?php endif; ?>
  </nav>
  <div class="sb-footer">
    <div class="sb-user">
      <div class="sb-av"><?php echo htmlspecialchars($initials); ?></div>
      <div class="sb-meta">
        <strong><?php echo htmlspecialchars($displayName); ?></strong>
        <span><?php echo (strtoupper($user['user_group'] ?? '') === 'ADMIN') ? ('Dept Head (' . htmlspecialchars($user['department'] ?? '') . ')') : 'Teacher'; ?></span>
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
        <h3>Dashboard</h3>
        <p><?php echo date('l, F j, Y'); ?></p>
      </div>
    </div>
  </header>
  <div class="td-content">

    <?php if($liveSession): ?>
    <div class="live-banner">
      <div class="live-dot"></div>
      <div style="flex:1;">
        <div style="font-size:13px;font-weight:700;color:#fff;">🔴 Live Session Active</div>
        <div style="font-size:12px;color:rgba(255,255,255,.85);"><?php echo htmlspecialchars($liveSession['title']?:'Live Class'); ?> &mdash; <?php echo htmlspecialchars($liveSession['class_name']); ?></div>
      </div>
      <a href="live_class?id=<?php echo $liveSession['class_id']; ?>" style="background:rgba(255,255,255,.2);color:#fff;padding:7px 16px;border-radius:8px;font-size:12px;font-weight:700;text-decoration:none;border:1px solid rgba(255,255,255,.3);"><i class="fa fa-video-camera"></i> Rejoin</a>
    </div>
    <?php endif; ?>

    <!-- Profile Hero -->
    <div class="profile-hero">
      <div class="ph-dots"></div>
      <div class="ph-inner">
        <div class="ph-info">
          <h2><?php echo htmlspecialchars($displayName); ?></h2>
          <div class="ph-pills">
            <?php if(strtoupper($user['user_group'] ?? '') === 'ADMIN'): ?>
            <span class="phpill" style="background:rgba(245,158,11,.3);border-color:rgba(245,158,11,.5);color:#fef08a;"><i class="fa fa-shield"></i> Dept Head (<?php echo htmlspecialchars($user['department'] ?? ''); ?>)</span>
            <?php endif; ?>
            <span class="phpill"><i class="fa fa-chalkboard-teacher"></i> Teacher</span>
            <?php if(!empty($user['email_address'])): ?>
            <span class="phpill"><i class="fa fa-envelope"></i><?php echo htmlspecialchars($user['email_address']); ?></span>
            <?php endif; ?>
            <span class="phpill"><i class="fa fa-circle" style="color:#4ade80;font-size:7px;"></i> Active</span>
          </div>
        </div>
        <div class="ph-stats">
          <div class="phstat"><strong><?php echo $totalClasses; ?></strong><span>Classes</span></div>
          <div class="phstat"><strong><?php echo $totalStudents; ?></strong><span>Students</span></div>
          <div class="phstat"><strong><?php echo $totalAssign; ?></strong><span>Assignments</span></div>
          <div class="phstat"><strong><?php echo $totalQuizzes; ?></strong><span>Quizzes</span></div>
        </div>
      </div>
    </div>

    <div class="td-grid">
      <!-- Quick Actions -->
      <div class="td-card">
        <div class="td-card-hdr"><h4><i class="fa fa-bolt" style="color:#f59e0b;"></i> Quick Actions</h4></div>
        <div class="qa-grid">
          <a href="classes" class="qa-btn"><i class="fa fa-book" style="color:#10b981;"></i> Classes</a>
          <a href="quizzes" class="qa-btn"><i class="fa fa-question-circle" style="color:#8b5cf6;"></i> Quizzes</a>
          <a href="assignments" class="qa-btn"><i class="fa fa-tasks" style="color:#f59e0b;"></i> Assignments</a>
          <a href="attendance" class="qa-btn"><i class="fa fa-calendar-check-o" style="color:#0ea5e9;"></i> Attendance</a>
        </div>
      </div>

      <!-- Recent Submissions -->
      <div class="td-card">
        <div class="td-card-hdr"><h4><i class="fa fa-upload" style="color:#f59e0b;"></i> Recent Submissions</h4></div>
        <?php if(!$recentSubs || $recentSubs->num_rows===0): ?>
        <div class="empty-msg"><i class="fa fa-inbox"></i>No submissions yet.</div>
        <?php else: ?>
        <?php while($s=$recentSubs->fetch_assoc()): ?>
        <div class="act-row">
          <div class="act-ico" style="background:linear-gradient(135deg,#f59e0b,#d97706);"><i class="fa fa-upload"></i></div>
          <div class="act-body">
            <strong><?php echo htmlspecialchars($s['first_name'].' '.$s['last_name']); ?></strong>
            <span><?php echo htmlspecialchars($s['assign_title']); ?> &bull; <?php echo htmlspecialchars($s['class_name']); ?></span>
          </div>
          <div class="act-time"><?php echo date('M d',strtotime($s['submitted_at'])); ?></div>
        </div>
        <?php endwhile; ?>
        <?php endif; ?>
      </div>

      <!-- Recent Quiz Results -->
      <div class="td-card" style="grid-column:1/-1;">
        <div class="td-card-hdr"><h4><i class="fa fa-question-circle" style="color:#8b5cf6;"></i> Recent Quiz Results</h4></div>
        <?php if(!$recentQuizSubs || $recentQuizSubs->num_rows===0): ?>
        <div class="empty-msg"><i class="fa fa-inbox"></i>No quiz submissions yet.</div>
        <?php else: ?>
        <?php while($s=$recentQuizSubs->fetch_assoc()):
          $pct=$s['total_points']>0?round(($s['score']/$s['total_points'])*100):0;
          $clr=$pct>=75?'#10b981':($pct>=50?'#f59e0b':'#ef4444');
        ?>
        <div class="act-row">
          <div class="act-ico" style="background:linear-gradient(135deg,#8b5cf6,#6d28d9);"><i class="fa fa-check"></i></div>
          <div class="act-body">
            <strong><?php echo htmlspecialchars($s['first_name'].' '.$s['last_name']); ?></strong>
            <span><?php echo htmlspecialchars($s['quiz_title']); ?> &bull; <?php echo htmlspecialchars($s['class_name']); ?></span>
          </div>
          <div class="act-score" style="color:<?php echo $clr;?>"><?php echo $s['score'].'/'.$s['total_points']; ?> (<?php echo $pct;?>%)</div>
          <div class="act-time" style="margin-left:8px;"><?php echo date('M d',strtotime($s['submitted_at'])); ?></div>
        </div>
        <?php endwhile; ?>
        <?php endif; ?>
      </div>

    </div>
  </div>
  <footer class="td-footer">CenLearn</footer>
</div>

<?php include_once __DIR__ . '/../includes/scripts.php'; ?>

<script>
function openSidebar(){ document.getElementById('sidebar').classList.add('open'); document.getElementById('sidebarOverlay').classList.add('active'); }
function closeSidebar(){ document.getElementById('sidebar').classList.remove('open'); document.getElementById('sidebarOverlay').classList.remove('active'); }
</script>
</body>
</html>
