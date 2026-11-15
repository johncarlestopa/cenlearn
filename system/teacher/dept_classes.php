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
        $tFn = trim($r['teacher_first'] ?? '');
        $tLn = trim($r['teacher_last'] ?? '');
        if (strcasecmp($tFn, 'Faculty') === 0 || ($tFn === '' && $tLn === '')) {
            $tName = $tCode ?: 'Faculty';
        } else {
            $tName = trim($tFn . ' ' . $tLn) ?: $tCode;
        }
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
// #region agent log
$__deptCards = [];
foreach ($activeClasses as $__r) {
    $__deptCards[] = [
        'id' => (int)$__r['id'],
        'teacher' => $__r['teacher_code'] ?? '',
        'subject' => $__r['subject'] ?? '',
        'year' => $__r['year_level'] ?? '',
        'course' => $__r['program_code'] ?? '',
        'section' => $__r['section'] ?? '',
        'students' => (int)($__r['student_count'] ?? 0),
        'school_year' => $__r['school_year'] ?? '',
    ];
}
file_put_contents(dirname(__DIR__, 2) . '/debug-ad624f.log', json_encode([
    'sessionId' => 'ad624f',
    'runId' => 'repro8',
    'hypothesisId' => 'V',
    'location' => 'system/teacher/dept_classes.php',
    'message' => 'Department classes page rendered',
    'data' => [
        'user_code' => $user['user_code'] ?? '',
        'department' => $myDept,
        'active' => count($activeClasses),
        'archived' => count($archivedClasses),
        'cards' => $__deptCards,
    ],
    'timestamp' => (int)round(microtime(true) * 1000),
], JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND);
// #endregion

$groupDeptByYear = function($rows) {
    $by = [];
    foreach ($rows as $r) {
        $yl = trim((string)($r['year_level'] ?? ''));
        $key = ($yl !== '' && $yl !== '0') ? $yl : 'Other';
        $by[$key][] = $r;
    }
    uksort($by, function($a, $b) {
        $numA = is_numeric($a) ? (int)$a : -1;
        $numB = is_numeric($b) ? (int)$b : -1;
        if ($numA === $numB) return strcmp($a, $b);
        return $numB - $numA;
    });
    return $by;
};
$activeByYear = $groupDeptByYear($activeClasses);
$archivedByYear = $groupDeptByYear($archivedClasses);

if (!function_exists('cenlearn_dept_class_card')) {
    function cenlearn_dept_class_card($cl, $archived = false) {
        $cProg = strtoupper(trim($cl['program_code'] ?? ''));
        $cYear = trim((string)($cl['year_level'] ?? ''));
        $cSec  = trim((string)($cl['section'] ?? ''));
        $tCode = $cl['teacher_code'] ?? '';
        $tFn = trim($cl['teacher_first'] ?? '');
        $tLn = trim($cl['teacher_last'] ?? '');
        if (strcasecmp($tFn, 'Faculty') === 0 || ($tFn === '' && $tLn === '')) {
            $tName = $tCode ?: 'Faculty';
        } else {
            $tName = trim($tFn . ' ' . $tLn) ?: $tCode;
        }
        $subjCode = !empty($cl['subject']) ? $cl['subject'] : ($cl['class_code'] ?? 'SUBJ');
        $sc = (int)($cl['student_count'] ?? 0);
        $nameAttr = strtolower($cl['class_name'] . ' ' . $subjCode . ' ' . $cProg . ' ' . $cSec . ' ' . $tName . ' year ' . $cYear);
        ob_start();
        ?>
        <div class="class-row-card" data-year="<?php echo htmlspecialchars($cYear); ?>" data-program="<?php echo htmlspecialchars($cProg); ?>" data-teacher="<?php echo htmlspecialchars($tCode); ?>" data-name="<?php echo htmlspecialchars($nameAttr); ?>"<?php echo $archived ? ' style="opacity:0.92;"' : ''; ?>>
          <div class="crc-left">
            <div class="crc-icon"<?php echo $archived ? ' style="background:#f1f5f9;border-color:#e2e8f0;color:#64748b;"' : ''; ?>>
              <i class="fa <?php echo $archived ? 'fa-archive' : 'fa-book'; ?>"></i>
            </div>
            <div class="crc-info">
              <h5 class="crc-title"><?php echo htmlspecialchars($cl['class_name']); ?></h5>
              <div class="crc-meta-row">
                <div class="meta-item-box">
                  <i class="fa fa-graduation-cap" style="color:#2563eb;"></i>
                  <div class="meta-text-stack">
                    <span class="meta-val"><?php echo htmlspecialchars($cProg ?: 'N/A'); ?></span>
                    <span class="meta-sub">Course</span>
                  </div>
                </div>
                <div class="meta-item-box">
                  <i class="fa fa-calendar-o" style="color:#475569;"></i>
                  <div class="meta-text-stack">
                    <span class="meta-val">Year <?php echo $cYear ?: '1'; ?> - Sec <?php echo htmlspecialchars($cSec ?: 'A'); ?></span>
                    <span class="meta-sub">Year &amp; Section</span>
                  </div>
                </div>
                <?php if ($subjCode !== ''): ?>
                <span class="code-badge-green"><i class="fa fa-book"></i> Subject Code: <?php echo htmlspecialchars($subjCode); ?></span>
                <?php endif; ?>
                <span class="student-badge-blue"><i class="fa fa-users"></i> <?php echo $sc; ?> student<?php echo $sc !== 1 ? 's' : ''; ?></span>
                <?php if ($tName !== ''): ?>
                <span class="student-badge-blue"><i class="fa fa-user"></i> <?php echo htmlspecialchars($tName); ?></span>
                <?php endif; ?>
              </div>
            </div>
          </div>
          <div class="crc-actions">
            <a href="class_record_detail?id=<?php echo (int)$cl['id']; ?>&term=general&view=readonly" class="crc-btn ghost-btn" title="View Student Grades">
              <i class="fa fa-bar-chart" style="color:#2563eb;"></i> View Grades
            </a>
          </div>
        </div>
        <?php
        return ob_get_clean();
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
    .top-stats-card{display:grid;grid-template-columns:1fr 1fr 1fr;}
    .stat-item{display:flex;align-items:center;gap:12px;}
    .stat-circle{display:flex;align-items:center;justify-content:center;}
    .filter-tabs-row{display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;}
    .search-box-modern{position:relative;flex:1;min-width:220px;}
    .search-box-modern input{width:100%;}
    .search-box-modern i{position:absolute;left:13px;top:50%;transform:translateY(-50%);color:#94a3b8;}
    body.tch-ui .search-box-modern input{width:100% !important;}
    .tabs-wrapper{display:flex;}
    .tab-btn-modern{display:inline-flex;align-items:center;gap:8px;border:none;cursor:pointer;}
    .class-row-card{display:flex;align-items:center;justify-content:space-between;gap:16px;}
    .crc-left{display:flex;align-items:center;min-width:0;flex:1;}
    .crc-icon{display:flex;align-items:center;justify-content:center;flex-shrink:0;}
    .crc-info{min-width:0;flex:1;}
    .crc-title{margin:0 0 6px;font-size:13.5px;font-weight:800;line-height:1.25;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
    .crc-meta-row{display:flex;align-items:center;flex-wrap:wrap;}
    .meta-item-box{display:inline-flex;align-items:center;gap:7px;}
    .meta-text-stack{display:flex;flex-direction:column;}
    .meta-text-stack .meta-val{line-height:1.15;}
    .meta-text-stack .meta-sub{line-height:1.1;margin-top:1px;}
    .crc-actions{display:flex;align-items:center;flex-shrink:0;}
    .crc-btn{display:inline-flex;align-items:center;justify-content:center;gap:6px;text-decoration:none;}
    .year-filter-bar{display:flex;align-items:center;gap:8px;overflow-x:auto;scrollbar-width:none;}
    .year-filter-bar::-webkit-scrollbar{display:none;}
    .year-pill-btn{display:inline-flex;align-items:center;gap:7px;white-space:nowrap;cursor:pointer;}
    .year-level-block,#classesGrid,#archiveGrid{display:flex;flex-direction:column;gap:10px;}
    .code-badge-green,.student-badge-blue{display:inline-flex;align-items:center;gap:6px;}
    .dept-extra-filters{display:flex;flex-wrap:wrap;gap:8px;margin:0 0 14px;}
    .dept-extra-filters .filter-select{padding:6px 12px;border:1px solid #e2e8f0;border-radius:99px;font-size:12px;font-weight:700;color:#475569;background:#fff;font-family:inherit;min-height:34px;}
    .sec-hdr{display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;margin:0 0 14px;}
    .crc-btn.ghost-btn{background:#fff;border:1px solid #e2e8f0;color:#475569;border-radius:8px;padding:7px 14px;min-height:34px;font-size:12.5px;font-weight:700;text-decoration:none;display:inline-flex;align-items:center;gap:5px;}
    .crc-btn.ghost-btn:hover{background:#f8fafc;color:#0f172a;text-decoration:none;}
    .crc-btn.icon-only{width:34px;height:34px;min-height:34px;padding:0;justify-content:center;}
    .filter-tabs-row .dept-extra-filters{margin:0;}
    .empty-state{text-align:center;padding:36px 18px;background:#fff;border-radius:12px;border:1px solid #e2e8f0;}
    .empty-state i{font-size:28px;color:#cbd5e1;margin-bottom:8px;display:block;}
    .empty-state h4{margin:0 0 4px;font-size:14px;font-weight:700;color:#334155;}
    .empty-state p{margin:0;font-size:12px;color:#64748b;}
    footer.td-footer{text-align:center;padding:12px;font-size:11px;color:#94a3b8;border-top:1px solid #e2e8f0;background:#fff;margin-top:auto;}
    .tab-panel{display:none;}
    .tab-panel.active{display:block;}
    .phpill{display:inline-flex;align-items:center;gap:5px;background:rgba(245,158,11,.3);color:#92400e;padding:4px 10px;border-radius:99px;font-size:11px;font-weight:600;border:1px solid rgba(245,158,11,.45);}
    @media(max-width:768px){
      body.tch-ui .top-stats-card .stat-item{flex-direction:column !important;text-align:center !important;gap:4px !important;}
      .stat-circle{margin:0 auto;}
      .search-box-modern{min-width:100%;width:100%;}
      .crc-btn.ghost-btn:not(.icon-only){flex:1;justify-content:center;}
    }
    @media(max-width:540px){
      .td-topbar{padding:6px 12px;}
      .td-content{padding:12px 12px 30px;}
      .dept-extra-filters .filter-select{flex:0 1 auto;max-width:100%;}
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
      <li class="active"><a href="<?php echo cenlearn_base_url(); ?>/dept_classes"><i class="fa fa-folder-open"></i> Records of Classes</a></li>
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
    <div style="display:flex;align-items:center;gap:12px;">
      <button class="cl-hamburger" onclick="openSidebar()" aria-label="Menu"><i class="fa fa-bars"></i></button>
      <div class="td-topbar-title">
        <h3>Records of Classes</h3>
        <p><?php echo htmlspecialchars($deptFullName); ?></p>
      </div>
    </div>
  </header>
  <div class="td-content">

    <div class="top-stats-card">
      <div class="stat-item">
        <div class="stat-circle" style="background:#dcfce7;color:#10b981;"><i class="fa fa-book"></i></div>
        <div class="stat-info">
          <span>Active Classes</span>
          <strong style="color:#10b981;"><?php echo count($activeClasses); ?></strong>
        </div>
      </div>
      <div class="stat-item">
        <div class="stat-circle" style="background:#dbeafe;color:#3b82f6;"><i class="fa fa-users"></i></div>
        <div class="stat-info">
          <span>Total Students</span>
          <strong style="color:#3b82f6;"><?php echo number_format($totalStudentsCount); ?></strong>
        </div>
      </div>
      <div class="stat-item">
        <div class="stat-circle" style="background:#ffedd5;color:#f59e0b;"><i class="fa fa-archive"></i></div>
        <div class="stat-info">
          <span>Archived Classes</span>
          <strong style="color:#f59e0b;"><?php echo count($archivedClasses); ?></strong>
        </div>
      </div>
    </div>

    <div class="filter-tabs-row">
      <div class="search-box-modern">
        <i class="fa fa-search"></i>
        <input type="text" id="classSearch" placeholder="Search classes by name or subject..." oninput="filterCards()">
      </div>
      <div class="dept-extra-filters">
        <select id="programFilter" class="filter-select" onchange="filterCards()">
          <option value="">All Programs</option>
          <?php foreach ($assignedPrograms as $p): ?>
            <option value="<?php echo htmlspecialchars($p); ?>"><?php echo htmlspecialchars($p); ?></option>
          <?php endforeach; ?>
        </select>
        <select id="teacherFilter" class="filter-select" onchange="filterCards()">
          <option value="">All Faculty</option>
          <?php foreach ($deptTeachers as $code => $tName): ?>
            <option value="<?php echo htmlspecialchars($code); ?>"><?php echo htmlspecialchars($tName); ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="tabs-wrapper">
        <button type="button" class="tab-btn-modern active" onclick="switchTab('tab-active',this)">
          Active Classes
          <span class="badge-num"><?php echo count($activeClasses); ?></span>
        </button>
        <button type="button" class="tab-btn-modern" onclick="switchTab('tab-history',this)">
          Archived
          <span class="badge-num"><?php echo count($archivedClasses); ?></span>
        </button>
      </div>
    </div>

    <div class="tab-panel active" id="tab-active">
      <?php if (empty($activeClasses)): ?>
        <div class="empty-state">
          <i class="fa fa-folder-open-o"></i>
          <h4>No Active Classes Found</h4>
          <p>There are currently no active classes recorded under this department's courses.</p>
        </div>
      <?php else: ?>
        <div class="year-filter-bar">
          <button type="button" class="year-pill-btn active" data-year="all" onclick="selectYearFilter('all', this)">
            <i class="fa fa-th-large"></i> All Year Levels
            <span class="count-badge"><?php echo count($activeClasses); ?></span>
          </button>
          <?php foreach ($activeByYear as $yKey => $yClasses):
            $yLabel = is_numeric($yKey) ? ($yKey . ($yKey == 1 ? 'st' : ($yKey == 2 ? 'nd' : ($yKey == 3 ? 'rd' : 'th'))) . ' Year') : $yKey;
          ?>
          <button type="button" class="year-pill-btn" data-year="<?php echo htmlspecialchars($yKey); ?>" onclick="selectYearFilter('<?php echo htmlspecialchars($yKey); ?>', this)">
            <i class="fa fa-graduation-cap"></i> <?php echo htmlspecialchars($yLabel); ?>
            <span class="count-badge"><?php echo count($yClasses); ?></span>
          </button>
          <?php endforeach; ?>
            </div>
        <div class="sec-hdr">
          <h4 style="font-size:15px;font-weight:700;color:#0f172a;margin:0;display:flex;align-items:center;gap:8px;">
            <i class="fa fa-book" style="color:#10b981;"></i> Department Classes
          </h4>
          <span style="font-size:13px;color:#64748b;font-weight:500;"><?php echo count($activeClasses); ?> class<?php echo count($activeClasses)!==1?'es':''; ?></span>
          </div>
        <div id="classesGrid">
          <?php foreach ($activeByYear as $yKey => $yClasses): ?>
          <div class="year-level-block" data-year-block="<?php echo htmlspecialchars($yKey); ?>">
            <?php foreach ($yClasses as $cl): echo cenlearn_dept_class_card($cl, false); endforeach; ?>
          </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>

    <div class="tab-panel" id="tab-history">
      <?php if (empty($archivedClasses)): ?>
        <div class="empty-state">
          <i class="fa fa-archive"></i>
          <h4>No Archived Class Records</h4>
          <p>No past or archived classes found for this department.</p>
        </div>
      <?php else: ?>
        <div id="archiveGrid">
          <?php foreach ($archivedByYear as $yKey => $yClasses): ?>
          <div class="year-level-block" data-year-block="<?php echo htmlspecialchars($yKey); ?>">
            <?php foreach ($yClasses as $cl): echo cenlearn_dept_class_card($cl, true); endforeach; ?>
          </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>

  </div>
  <footer class="td-footer">CenLearn</footer>
</div>
<script src="<?php echo cenlearn_base_url(); ?>/bower_components/jquery/dist/jquery.min.js"></script>
<script src="<?php echo cenlearn_base_url(); ?>/bower_components/bootstrap/dist/js/bootstrap.min.js"></script>
<script>
function openSidebar(){ document.getElementById('sidebar').classList.add('open'); document.getElementById('sidebarOverlay').classList.add('active'); }
function closeSidebar(){ document.getElementById('sidebar').classList.remove('open'); document.getElementById('sidebarOverlay').classList.remove('active'); }
function switchTab(tabId, btn){
  document.querySelectorAll('.tab-panel').forEach(function(p){ p.classList.remove('active'); });
  document.querySelectorAll('.tab-btn-modern').forEach(function(b){ b.classList.remove('active'); });
  document.getElementById(tabId).classList.add('active');
  btn.classList.add('active');
  filterCards();
}
var currentYearFilter = 'all';
function selectYearFilter(year, btn){
  currentYearFilter = (year || 'all').toString().trim();
  document.querySelectorAll('.year-pill-btn').forEach(function(b){ b.classList.remove('active'); });
  if (btn) btn.classList.add('active');
  filterCards();
}
function filterCards(){
  var q = ((document.getElementById('classSearch') || {}).value || '').toLowerCase().trim();
  var progVal = ((document.getElementById('programFilter') || {}).value || '').toUpperCase().trim();
  var teacherVal = ((document.getElementById('teacherFilter') || {}).value || '').trim();
  var panel = document.querySelector('.tab-panel.active');
  if (!panel) return;
  panel.querySelectorAll('.year-level-block').forEach(function(block){
    var blockYear = (block.getAttribute('data-year-block') || '').toString().trim();
    var yearMatch = (currentYearFilter === 'all' || currentYearFilter === blockYear);
    var blockVisible = 0;
    block.querySelectorAll('.class-row-card').forEach(function(c){
      var nameMatch = !q || (c.dataset.name && c.dataset.name.indexOf(q) !== -1);
      var progMatch = !progVal || (c.getAttribute('data-program') || '') === progVal;
      var teachMatch = !teacherVal || (c.getAttribute('data-teacher') || '') === teacherVal;
      if (yearMatch && nameMatch && progMatch && teachMatch) {
        c.style.display = 'flex';
        blockVisible++;
    } else {
        c.style.display = 'none';
      }
    });
    block.style.display = blockVisible > 0 ? '' : 'none';
  });
}
// #region agent log
(function(){function cs(sel){var el=document.querySelector(sel);if(!el)return null;var s=getComputedStyle(el);var b=el.getBoundingClientRect();return {display:s.display,pos:s.position,fd:s.flexDirection,t:Math.round(b.top),w:Math.round(b.width),h:Math.round(b.height)};}var title=document.querySelector('.crc-title');fetch('http://127.0.0.1:7737/ingest/f9b89d07-49f6-48f6-8eae-2306da468630',{method:'POST',headers:{'Content-Type':'application/json','X-Debug-Session-Id':'ad624f'},body:JSON.stringify({sessionId:'ad624f',runId:'post-fix-4',hypothesisId:'UI14',location:'dept_classes.php',message:'dept ui layout',data:{w:innerWidth,sidebar:cs('.td-sidebar'),stats:cs('.top-stats-card'),statItem:cs('.stat-item'),search:cs('.search-box-modern input'),filter:cs('.filter-tabs-row'),card:cs('.class-row-card'),titleMargin:title?getComputedStyle(title).margin:'',titleH:title?Math.round(title.getBoundingClientRect().height):0},timestamp:Date.now()})}).catch(function(){});})();
// #endregion
</script>
</body>
</html>
