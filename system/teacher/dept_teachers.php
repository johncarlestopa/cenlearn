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
    .filter-tabs-row .search-box-modern{flex:1 1 auto;min-width:0;width:100%;max-width:none;}
    .search-box-modern{position:relative;flex:1;min-width:220px;width:100%;}
    .search-box-modern input{width:100%;}
    .search-box-modern i{position:absolute;left:13px;top:50%;transform:translateY(-50%);color:#94a3b8;}
    body.tch-ui .filter-tabs-row .search-box-modern{flex:1 1 auto !important;width:100% !important;max-width:none !important;min-width:0 !important;}
    body.tch-ui .search-box-modern input{width:100% !important;}
    .crc-actions{justify-content:flex-end;}
    .sec-hdr{display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;margin:0 0 14px;}
    .class-row-card{display:flex;align-items:center;justify-content:space-between;gap:16px;}
    .crc-left{display:flex;align-items:center;min-width:0;flex:1;}
    .crc-icon{display:flex;align-items:center;justify-content:center;flex-shrink:0;font-size:12px;font-weight:800;letter-spacing:.2px;}
    .crc-info{min-width:0;flex:1;}
    .crc-title{margin:0 0 6px;font-size:13.5px;font-weight:800;line-height:1.25;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
    .crc-meta-row{display:flex;align-items:center;flex-wrap:wrap;}
    .crc-actions{display:flex;align-items:center;flex-shrink:0;flex-wrap:wrap;gap:8px;}
    .code-badge-green,.student-badge-blue{display:inline-flex;align-items:center;gap:6px;}
    .badge-role-head{display:inline-flex;align-items:center;gap:4px;background:#fef3c7;color:#92400e;padding:3px 9px;border-radius:99px;font-size:10.5px;font-weight:800;border:1px solid #fde68a;white-space:nowrap;}
    .badge-role-teacher{display:inline-flex;align-items:center;gap:4px;background:#e0f2fe;color:#0369a1;padding:3px 9px;border-radius:99px;font-size:10.5px;font-weight:800;border:1px solid #bae6fd;white-space:nowrap;}
    .badge-prog-tag{display:inline-block;padding:2px 7px;border-radius:6px;font-size:11px;font-weight:700;background:#eff6ff;color:#1d4ed8;border:1px solid #bfdbfe;margin-right:3px;}
    .status-pill{display:inline-flex;align-items:center;gap:4px;padding:2px 8px;border-radius:99px;font-size:11px;font-weight:700;}
    .status-pill.active{background:#dcfce7;color:#15803d;}
    .status-pill.inactive{background:#fee2e2;color:#b91c1c;}
    .btn-transfer-head{background:linear-gradient(135deg,#f59e0b,#d97706);color:#fff;border:none;border-radius:8px;padding:7px 12px;font-size:11.5px;font-weight:700;cursor:pointer;display:inline-flex;align-items:center;gap:5px;min-height:34px;}
    .btn-transfer-head:hover{background:linear-gradient(135deg,#d97706,#b45309);color:#fff;}
    .head-now{display:inline-flex;align-items:center;gap:5px;font-size:11.5px;color:#0d9488;font-weight:700;background:#f0fdfa;border:1px solid #ccfbf1;padding:6px 10px;border-radius:8px;}
    .empty-state{text-align:center;padding:36px 18px;background:#fff;border-radius:12px;border:1px solid #e2e8f0;}
    footer.td-footer{text-align:center;padding:12px;font-size:11px;color:#94a3b8;border-top:1px solid #e2e8f0;background:#fff;margin-top:auto;}
    #facultyGrid{display:flex;flex-direction:column;gap:10px;}
    @media(max-width:768px){
      body.tch-ui .top-stats-card .stat-item{flex-direction:column !important;text-align:center !important;gap:4px !important;}
      .stat-circle{margin:0 auto;}
      .search-box-modern{min-width:100%;width:100%;}
    }
    @media(max-width:540px){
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
      <li><a href="<?php echo cenlearn_base_url(); ?>/dept_overview"><i class="fa fa-tachometer"></i> Department Overview</a></li>
      <li><a href="<?php echo cenlearn_base_url(); ?>/dept_classes"><i class="fa fa-folder-open"></i> Records of Classes</a></li>
      <li class="active"><a href="<?php echo cenlearn_base_url(); ?>/dept_teachers"><i class="fa fa-users"></i> Department Teachers</a></li>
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
        <h3>Department Teachers</h3>
        <p><?php echo htmlspecialchars($deptFullName); ?></p>
      </div>
    </div>
  </header>
  <div class="td-content">

    <div class="top-stats-card">
      <div class="stat-item">
        <div class="stat-circle" style="background:#dcfce7;color:#10b981;"><i class="fa fa-users"></i></div>
        <div class="stat-info">
          <span>Assigned Faculty</span>
          <strong style="color:#10b981;"><?php echo $totalFaculty; ?></strong>
        </div>
      </div>
      <div class="stat-item">
        <div class="stat-circle" style="background:#dbeafe;color:#3b82f6;"><i class="fa fa-book"></i></div>
        <div class="stat-info">
          <span>Classes Handled</span>
          <strong style="color:#3b82f6;"><?php echo $totalClassesAll; ?></strong>
        </div>
      </div>
      <div class="stat-item">
        <div class="stat-circle" style="background:#ffedd5;color:#f59e0b;"><i class="fa fa-graduation-cap"></i></div>
        <div class="stat-info">
          <span>Student Reach</span>
          <strong style="color:#f59e0b;"><?php echo number_format($totalStudentsAll); ?></strong>
        </div>
      </div>
    </div>

    <div class="filter-tabs-row">
      <div class="search-box-modern">
        <i class="fa fa-search"></i>
        <input type="text" id="facultySearch" placeholder="Search faculty member..." oninput="filterFaculty()">
      </div>
    </div>

    <div class="sec-hdr">
      <h4 style="font-size:15px;font-weight:700;color:#0f172a;margin:0;display:flex;align-items:center;gap:8px;">
        <i class="fa fa-users" style="color:#10b981;"></i> Department Faculty
      </h4>
      <span style="font-size:13px;color:#64748b;font-weight:500;"><?php echo (int)$totalFaculty; ?> member<?php echo (int)$totalFaculty!==1?'s':''; ?></span>
    </div>

    <div id="facultyGrid">
      <?php if (empty($facultyRows)): ?>
        <div class="empty-state">
          <i class="fa fa-users" style="font-size:28px;color:#cbd5e1;display:block;margin-bottom:8px;"></i>
          <h4 style="margin:0 0 4px;font-size:14px;font-weight:700;color:#334155;">No faculty found</h4>
          <p style="margin:0;font-size:12px;color:#64748b;">No faculty members found teaching classes in this department.</p>
        </div>
            <?php else: ?>
        <?php foreach ($facultyRows as $f):
          $fn = trim($f['first_name'] ?? '');
          $mn = trim($f['middle_name'] ?? '');
          $ln = trim($f['last_name'] ?? '');
          $uc = trim($f['user_code'] ?? '');
          if (strcasecmp($fn, 'Faculty') === 0 || ($fn === '' && $ln === '')) {
            $fullName = $uc !== '' ? $uc : 'Faculty Member';
            $init = strtoupper(substr($uc, 0, 2)) ?: 'TC';
          } else {
            $fullName = trim($ln . ($ln !== '' && $fn !== '' ? ', ' : '') . $fn . ($mn !== '' ? ' ' . $mn : ''));
            $init = strtoupper(($fn !== '' ? substr($fn, 0, 1) : '') . ($ln !== '' ? substr($ln, 0, 1) : '')) ?: 'TC';
          }
                $isHead = ($f['user_group'] === 'ADMIN');
                $progsTaught = array_filter(array_map('trim', explode(',', $f['taught_programs'] ?? '')));
          $assess = (int)$f['total_assignments'] + (int)$f['total_quizzes'];
          $searchName = strtolower($fullName . ' ' . ($f['user_code'] ?? '') . ' ' . ($f['taught_programs'] ?? ''));
        ?>
        <div class="class-row-card faculty-row" data-name="<?php echo htmlspecialchars($searchName); ?>">
          <div class="crc-left">
            <div class="crc-icon" style="<?php echo $isHead ? 'background:#fef3c7;border-color:#fde68a;color:#92400e;' : ''; ?>">
              <?php echo htmlspecialchars($init); ?>
                    </div>
            <div class="crc-info">
              <h5 class="crc-title"><?php echo htmlspecialchars($fullName ?: 'Faculty Member'); ?></h5>
              <div class="crc-meta-row">
                  <span class="<?php echo $isHead ? 'badge-role-head' : 'badge-role-teacher'; ?>">
                    <?php echo $isHead ? '<i class="fa fa-shield"></i> Dept Head' : '<i class="fa fa-user"></i> Faculty Teacher'; ?>
                  </span>
                <?php if (!empty($progsTaught)): foreach ($progsTaught as $pt): ?>
                      <span class="badge-prog-tag"><?php echo htmlspecialchars($pt); ?></span>
                <?php endforeach; else: ?>
                    <span class="badge-prog-tag"><?php echo htmlspecialchars($myDept); ?></span>
                  <?php endif; ?>
                <span class="code-badge-green"><i class="fa fa-book"></i> <?php echo (int)$f['total_classes']; ?> classes</span>
                <span class="student-badge-blue"><i class="fa fa-users"></i> <?php echo (int)$f['total_students']; ?> students</span>
                  <span class="status-pill <?php echo $f['is_active']==1 ? 'active' : 'inactive'; ?>">
                    <i class="fa fa-circle" style="font-size:7px;"></i>
                    <?php echo $f['is_active']==1 ? 'Active' : 'Inactive'; ?>
                  </span>
              </div>
            </div>
          </div>
          <div class="crc-actions">
                  <?php if ($isHead): ?>
              <span class="head-now"><i class="fa fa-check-circle"></i> Current Head</span>
                  <?php else: ?>
                    <button type="button" class="btn-transfer-head" onclick="openTransferHeadModal('<?php echo htmlspecialchars($f['user_code'], ENT_QUOTES); ?>', '<?php echo htmlspecialchars(addslashes($fullName ?: 'Faculty Member'), ENT_QUOTES); ?>')">
                      <i class="fa fa-exchange"></i> Transfer Leadership
                    </button>
                  <?php endif; ?>
          </div>
        </div>
              <?php endforeach; ?>
            <?php endif; ?>
    </div>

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
  <footer class="td-footer">CenLearn</footer>
</div>
<script src="<?php echo cenlearn_base_url(); ?>/bower_components/jquery/dist/jquery.min.js"></script>
<script src="<?php echo cenlearn_base_url(); ?>/bower_components/bootstrap/dist/js/bootstrap.min.js"></script>
<script>
function filterFaculty(){
  var q = ((document.getElementById('facultySearch') || {}).value || '').toLowerCase().trim();
  document.querySelectorAll('.faculty-row').forEach(function(row){
    var name = (row.getAttribute('data-name') || '');
    row.style.display = (!q || name.indexOf(q) !== -1) ? 'flex' : 'none';
  });
}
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
    error: function() {
      $btn.prop('disabled', false).html('<i class="fa fa-check"></i> Transfer Leadership Now');
      $('#transferErrorMsg').text('Network or server error while transferring leadership.').show();
    }
  });
});
function openSidebar(){ document.getElementById('sidebar').classList.add('open'); document.getElementById('sidebarOverlay').classList.add('active'); }
function closeSidebar(){ document.getElementById('sidebar').classList.remove('open'); document.getElementById('sidebarOverlay').classList.remove('active'); }
// #region agent log
(function(){function cs(sel){var el=document.querySelector(sel);if(!el)return null;var s=getComputedStyle(el);var b=el.getBoundingClientRect();return {display:s.display,pos:s.position,fd:s.flexDirection,t:Math.round(b.top),w:Math.round(b.width),h:Math.round(b.height)};}fetch('http://127.0.0.1:7737/ingest/f9b89d07-49f6-48f6-8eae-2306da468630',{method:'POST',headers:{'Content-Type':'application/json','X-Debug-Session-Id':'ad624f'},body:JSON.stringify({sessionId:'ad624f',runId:'post-fix-4',hypothesisId:'UI6',location:'dept_teachers.php',message:'dept ui layout',data:{w:innerWidth,sidebar:cs('.td-sidebar'),stats:cs('.top-stats-card'),statItem:cs('.stat-item'),search:cs('.search-box-modern input'),filter:cs('.filter-tabs-row'),card:cs('.class-row-card')},timestamp:Date.now()})}).catch(function(){});})();
// #endregion
</script>
</body>
</html>
