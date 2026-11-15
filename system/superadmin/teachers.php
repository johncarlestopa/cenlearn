<?php
if(session_status() === PHP_SESSION_NONE) session_start();
include '../includes/conn.php';
include '../includes/session.php';

if(empty($user) || $user['user_group'] !== 'SUPERADMIN'){
    header('Location: ' . cenlearn_base_url() . '/'); exit;
}

if(function_exists('safeAddColumns')){
    safeAddColumns($conn, 'users', [
        'department'          => 'varchar(20) DEFAULT NULL',
        'program_description' => 'text DEFAULT NULL',
        'middle_name'         => 'varchar(50) DEFAULT NULL',
        'cp_number'           => 'varchar(20) DEFAULT NULL',
        'is_active'           => 'tinyint(1) NOT NULL DEFAULT 1'
    ]);
}

$DEPARTMENTS = [
    'IS'   => 'Information Systems',
    'CRIM' => 'Criminology',
    'EDUC' => 'Education',
    'ART'  => 'Arts & Sciences'
];

$DEPT_COURSES = [
    'IS'   => ['IS'],
    'CRIM' => ['CRIM'],
    'EDUC' => ['BSED-FILIPINO','BSED-MATHEMATICS','BSED-SOCIAL STUDIES','BPED','BEED'],
    'ART'  => ['BSOA','AB HISTORY','AB ENGLISH']
];

// Query all teachers and department admins
$teachersQuery = $conn->query("
    SELECT u.*, 
           (SELECT COUNT(*) FROM classes c WHERE c.teacher_code = u.user_code AND (c.is_subject_only=0 OR c.is_subject_only IS NULL)) AS total_classes
    FROM users u 
    WHERE u.user_group IN ('TEACHER', 'ADMIN') 
    ORDER BY u.user_group ASC, u.last_name ASC, u.first_name ASC
");

$teacherRows = [];
$totalTeachers = 0;
$totalAdmins = 0;
$totalActive = 0;
$totalInactive = 0;

if($teachersQuery){
    while($row = $teachersQuery->fetch_assoc()){
        $teacherRows[] = $row;
        if($row['user_group'] === 'ADMIN') $totalAdmins++;
        else $totalTeachers++;

        if($row['is_active'] == 1) $totalActive++;
        else $totalInactive++;
    }
}
$totalAll = count($teacherRows);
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
  <link rel="stylesheet" href="bower_components/datatables.net-bs/css/dataTables.bootstrap.min.css">
  <style>
    * { box-sizing: border-box; }
    body { font-family: 'Inter', sans-serif; background: #f0f4f8; }

    .dataTables_wrapper .dataTables_filter input {
      border: 1.5px solid #e2e8f0; border-radius: 8px; padding: 6px 12px;
      font-family: 'Inter', sans-serif; font-size: 13px;
    }
    .dataTables_wrapper .dataTables_filter input:focus {
      outline: none; border-color: #ef4444; box-shadow: 0 0 0 3px rgba(239,68,68,.12);
    }
    .dataTables_wrapper .dataTables_length select {
      border: 1.5px solid #e2e8f0; border-radius: 8px; padding: 4px 8px;
    }
    .dataTables_wrapper .dataTables_info, .dataTables_wrapper .dataTables_paginate {
      font-size: 13px; color: #64748b;
    }
    .dataTables_wrapper { padding: 0 24px 16px; }

    /* Stats Grid */
    .stat-grid {
      display: grid;
      grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
      gap: 16px; margin-bottom: 24px;
    }
    .stat-card {
      background: #fff; border-radius: 16px; border: 1px solid #e2e8f0;
      padding: 20px; display: flex; align-items: center; gap: 14px;
      box-shadow: 0 1px 4px rgba(0,0,0,.04); transition: transform .2s, box-shadow .2s;
    }
    .stat-card:hover {
      transform: translateY(-2px); box-shadow: 0 6px 16px rgba(0,0,0,.06);
    }
    .stat-icon {
      width: 48px; height: 48px; border-radius: 12px;
      display: flex; align-items: center; justify-content: center; flex-shrink: 0;
    }
    .stat-icon i { font-size: 20px; color: #fff; }
    .stat-info strong { display: block; font-size: 24px; font-weight: 800; color: #0f172a; line-height: 1; }
    .stat-info span { font-size: 12px; color: #64748b; font-weight: 500; margin-top: 4px; display: block; }

    /* Teacher Avatar */
    .teacher-avatar-cell { display: flex; align-items: center; gap: 12px; }
    .t-avatar {
      width: 38px; height: 38px; border-radius: 10px;
      background: linear-gradient(135deg, #3b82f6, #1d4ed8);
      color: #fff; display: flex; align-items: center; justify-content: center;
      font-size: 13px; font-weight: 700; flex-shrink: 0;
      box-shadow: 0 2px 6px rgba(59,130,246,.25);
    }
    .t-avatar.admin-avatar {
      background: linear-gradient(135deg, #f59e0b, #d97706);
      box-shadow: 0 2px 6px rgba(245,158,11,.25);
    }
    .t-name { font-weight: 700; color: #0f172a; font-size: 13.5px; display: block; }
    .t-email { font-size: 12px; color: #64748b; }

    /* Badges */
    .badge-dept {
      padding: 4px 10px; border-radius: 6px; font-size: 11px; font-weight: 700;
      background: #f1f5f9; color: #334155; border: 1px solid #e2e8f0; display: inline-block; margin-bottom: 3px;
    }
    .badge-course-tag {
      display: inline-block; font-size: 10.5px; font-weight: 700; padding: 2px 7px;
      border-radius: 5px; background: #e0f2fe; color: #0369a1; border: 1px solid #bae6fd; margin: 2px 2px 0 0;
    }
    .badge-active { background: #dcfce7; color: #166534; padding: 3px 10px; border-radius: 99px; font-size: 11px; font-weight: 800; }
    .badge-inactive { background: #fef2f2; color: #991b1b; padding: 3px 10px; border-radius: 99px; font-size: 11px; font-weight: 800; }
    .badge-role-teacher { background: #dbeafe; color: #1e40af; padding: 3px 10px; border-radius: 99px; font-size: 11px; font-weight: 800; }
    .badge-role-admin { background: #fef3c7; color: #92400e; padding: 3px 10px; border-radius: 99px; font-size: 11px; font-weight: 800; }

    /* Filter tabs */
    .filter-bar {
      display: flex; align-items: center; gap: 8px; flex-wrap: wrap; margin-bottom: 16px;
    }
    .filter-btn {
      padding: 6px 14px; border-radius: 8px; border: 1px solid #e2e8f0; background: #fff;
      font-size: 12.5px; font-weight: 600; color: #64748b; cursor: pointer; transition: all .15s;
    }
    .filter-btn:hover { background: #f8fafc; color: #0f172a; border-color: #cbd5e1; }
    .filter-btn.active {
      background: #ef4444; color: #fff; border-color: #ef4444;
      box-shadow: 0 2px 8px rgba(239,68,68,.25);
    }

    /* Action buttons */
    .action-btn-group { display: flex; align-items: center; gap: 6px; }
    .btn-act {
      width: 32px; height: 32px; border-radius: 8px; border: 1px solid #e2e8f0;
      background: #fff; color: #475569; display: inline-flex; align-items: center;
      justify-content: center; font-size: 12px; cursor: pointer; transition: all .15s;
    }
    .btn-act:hover { background: #f1f5f9; color: #0f172a; border-color: #cbd5e1; }
    .btn-act.edit:hover { background: #eff6ff; color: #2563eb; border-color: #bfdbfe; }
    .btn-act.toggle:hover { background: #f0fdf4; color: #16a34a; border-color: #bbf7d0; }
    .btn-act.promote:hover { background: #fef3c7; color: #d97706; border-color: #fde68a; }
    .btn-act.demote:hover { background: #fee2e2; color: #dc2626; border-color: #fecaca; }
    .btn-act.delete:hover { background: #fee2e2; color: #dc2626; border-color: #fecaca; }

    /* Custom Modal */
    .cl-modal {
      position: fixed; inset: 0; background: rgba(15,23,42,.6); backdrop-filter: blur(4px);
      z-index: 9999; display: none; align-items: center; justify-content: center; padding: 20px;
    }
    .cl-modal.open { display: flex; }
    .cl-modal-card {
      background: #fff; border-radius: 20px; width: 100%; max-width: 540px;
      box-shadow: 0 25px 60px rgba(0,0,0,.3); overflow: hidden;
      animation: modalPop .25s cubic-bezier(0.16, 1, 0.3, 1);
    }
    @keyframes modalPop {
      from { transform: scale(0.95); opacity: 0; }
      to { transform: scale(1); opacity: 1; }
    }
    .cl-modal-header {
      padding: 20px 24px; border-bottom: 1px solid #f1f5f9;
      display: flex; align-items: center; justify-content: space-between;
      background: #f8fafc;
    }
    .cl-modal-header h4 { margin: 0; font-size: 16px; font-weight: 700; color: #0f172a; display: flex; align-items: center; gap: 8px; }
    .cl-modal-header .btn-close-modal {
      background: none; border: none; font-size: 18px; color: #94a3b8; cursor: pointer;
    }
    .cl-modal-header .btn-close-modal:hover { color: #0f172a; }
    .cl-modal-body { padding: 24px; max-height: 75vh; overflow-y: auto; }
    .cl-modal-footer {
      padding: 16px 24px; border-top: 1px solid #f1f5f9; background: #f8fafc;
      display: flex; align-items: center; justify-content: flex-end; gap: 10px;
    }

    .form-group-cl { margin-bottom: 16px; }
    .form-group-cl label { display: block; font-size: 12.5px; font-weight: 600; color: #334155; margin-bottom: 6px; }
    .form-control-cl {
      width: 100%; padding: 10px 14px; border: 1.5px solid #e2e8f0; border-radius: 10px;
      font-size: 13.5px; font-family: 'Inter', sans-serif; color: #0f172a; transition: border-color .15s;
    }
    .form-control-cl:focus { outline: none; border-color: #ef4444; box-shadow: 0 0 0 3px rgba(239,68,68,.12); }
    .form-row-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }

    /* Course Checkbox Grid */
    .course-chk-grid {
      display: flex; flex-wrap: wrap; gap: 8px; margin-top: 8px; padding: 12px;
      background: #f8fafc; border: 1.5px solid #e2e8f0; border-radius: 12px;
    }
    .course-chk-label {
      display: inline-flex; align-items: center; gap: 7px; font-size: 12.5px; font-weight: 600;
      color: #334155; padding: 6px 12px; background: #fff; border: 1.5px solid #cbd5e1;
      border-radius: 8px; cursor: pointer; transition: all .15s; user-select: none;
    }
    .course-chk-label:hover { border-color: #ef4444; color: #0f172a; }
    .course-chk-label input[type=checkbox] { accent-color: #ef4444; width: 16px; height: 16px; margin: 0; }

    /* Role switch pills */
    .role-switch-wrap {
      display: flex; gap: 10px; margin-bottom: 16px;
    }
    .role-radio-label {
      flex: 1; display: flex; align-items: center; justify-content: center; gap: 8px;
      padding: 10px 14px; border: 1.5px solid #e2e8f0; border-radius: 10px; cursor: pointer;
      font-size: 13px; font-weight: 700; color: #64748b; background: #fff; transition: all .15s;
    }
    .role-radio-label.active-teacher { border-color: #3b82f6; background: #eff6ff; color: #1d4ed8; }
    .role-radio-label.active-admin { border-color: #f59e0b; background: #fffbeb; color: #b45309; }
    .role-radio-label input { display: none; }

    @media(max-width:600px){
      .dataTables_wrapper { padding: 0 12px 12px; }
      .form-row-2 { grid-template-columns: 1fr; }
    }
  </style>
</head>
<body>

<div class="cl-sidebar-overlay" id="sidebarOverlay" onclick="closeSidebar()"></div>

<aside class="cl-sidebar theme-red" id="sidebar">
  <div class="sidebar-brand">
    <div class="logo-icon" style="background:transparent;box-shadow:none;"><img src="<?php echo cenlearn_base_url(); ?>/dist/img/cenlearn_logo.png" alt="CenLearn Logo" style="width:100%;height:100%;object-fit:contain;border-radius:50%;display:block;"></div>
    <h2>Cen<span style="color:#fca5a5">Learn</span></h2>
    <p>Super Admin Panel</p>
  </div>
  <nav class="sidebar-nav">
    <div class="nav-section">Admin Menu</div>
    <ul style="list-style:none;margin:0;padding:0;">
      <li class="nav-item">
        <a href="dashboard"><i class="fa fa-th-large"></i> Dashboard</a>
      </li>
      <li class="nav-item active">
        <a href="teachers"><i class="fa fa-users"></i> Teacher Management</a>
      </li>
      <li class="nav-item">
        <a href="students"><i class="fa fa-graduation-cap"></i> Student Management</a>
      </li>
    </ul>
  </nav>
  <div class="sb-footer">
    <div class="sb-user">
      <div class="sb-av" style="background:linear-gradient(135deg,#ef4444,#dc2626);">
        <?php echo htmlspecialchars($initials ?? 'SA'); ?>
      </div>
      <div class="sb-meta">
        <strong><?php echo htmlspecialchars($displayName ?? ($user['first_name'].' '.$user['last_name'])); ?></strong>
        <span style="color:#fca5a5;">Super Admin</span>
      </div>
    </div>
    <a href="logout" class="sb-out" title="Sign Out"><i class="fa fa-sign-out"></i></a>
  </div>
</aside>

<div class="cl-main">
  <header class="cl-topbar">
    <div style="display:flex;align-items:center;gap:12px;">
      <button class="cl-hamburger" onclick="openSidebar()" aria-label="Menu"><i class="fa fa-bars"></i></button>
      <div class="topbar-title">
        <h1>Teacher Management</h1>
        <p>Faculty directory, department assignments, and course administration</p>
      </div>
    </div>
    <div class="topbar-right">
      <button class="btn-cl btn-red sm" onclick="openAddTeacherModal()">
        <i class="fa fa-user-plus"></i> Add New Teacher
      </button>
    </div>
  </header>

  <div class="cl-content">

    <!-- Stats -->
    <div class="stat-grid">
      <div class="stat-card">
        <div class="stat-icon" style="background:linear-gradient(135deg,#3b82f6,#1d4ed8);">
          <i class="fa fa-users"></i>
        </div>
        <div class="stat-info">
          <strong><?php echo $totalTeachers; ?></strong>
          <span>Teachers</span>
        </div>
      </div>
      <div class="stat-card">
        <div class="stat-icon" style="background:linear-gradient(135deg,#f59e0b,#d97706);">
          <i class="fa fa-shield"></i>
        </div>
        <div class="stat-info">
          <strong><?php echo $totalAdmins; ?></strong>
          <span>Dept Admins (Heads)</span>
        </div>
      </div>
      <div class="stat-card">
        <div class="stat-icon" style="background:linear-gradient(135deg,#22c55e,#16a34a);">
          <i class="fa fa-check-circle"></i>
        </div>
        <div class="stat-info">
          <strong><?php echo $totalActive; ?></strong>
          <span>Active</span>
        </div>
      </div>
      <div class="stat-card">
        <div class="stat-icon" style="background:linear-gradient(135deg,#ef4444,#dc2626);">
          <i class="fa fa-ban"></i>
        </div>
        <div class="stat-info">
          <strong><?php echo $totalInactive; ?></strong>
          <span>Inactive</span>
        </div>
      </div>
    </div>

    <!-- Filter Buttons -->
    <div class="filter-bar">
      <button class="filter-btn active" onclick="filterRole('')">All (<?php echo $totalAll; ?>)</button>
      <button class="filter-btn" onclick="filterRole('TEACHER')"><i class="fa fa-user"></i> Teachers (<?php echo $totalTeachers; ?>)</button>
      <button class="filter-btn" onclick="filterRole('ADMIN')"><i class="fa fa-shield"></i> Dept Admins (<?php echo $totalAdmins; ?>)</button>
      <button class="filter-btn" onclick="filterStatus('Active')"><i class="fa fa-check"></i> Active (<?php echo $totalActive; ?>)</button>
      <button class="filter-btn" onclick="filterStatus('Inactive')"><i class="fa fa-ban"></i> Inactive (<?php echo $totalInactive; ?>)</button>
    </div>

    <!-- Teachers Table -->
    <div class="cl-card">
      <div class="cl-card-header">
        <h3><i class="fa fa-users"></i> Faculty Directory</h3>
        <span class="badge-cl badge-blue"><?php echo $totalAll; ?> Total Faculty</span>
      </div>
      <div class="cl-card-body no-pad" style="padding-top:16px;">
        <div style="overflow-x:auto;">
          <table class="cl-table" id="teachersTable" style="width:100%;">
            <thead>
              <tr>
                <th>#</th>
                <th>Teacher ID</th>
                <th>Faculty Name</th>
                <th>Role</th>
                <th>Department &amp; Courses</th>
                <th>Contact</th>
                <th>Classes</th>
                <th>Status</th>
                <th style="text-align:center;">Actions</th>
              </tr>
            </thead>
            <tbody>
              <?php
              $i = 1;
              foreach($teacherRows as $t):
                $fn = $t['first_name'] ?? '';
                $mn = $t['middle_name'] ?? '';
                $ln = $t['last_name'] ?? '';
                $uc = $t['user_code'] ?? '';
                $fullName = trim("$ln, $fn $mn");
                $initials = strtoupper(($fn ? substr($fn,0,1) : '') . ($ln ? substr($ln,0,1) : ''));
                $deptCode = strtoupper(trim($t['department'] ?? ''));
                $deptName = $DEPARTMENTS[$deptCode] ?? ($deptCode ?: '—');
                $progDesc = trim($t['program_description'] ?? '');
                $programsArr = array_filter(array_map('trim', explode(',', $progDesc)));
                $isAdmin  = ($t['user_group'] === 'ADMIN');
                $isActive = ($t['is_active'] == 1);
              ?>
              <tr data-user-code="<?php echo htmlspecialchars($uc); ?>" 
                  data-role="<?php echo htmlspecialchars($t['user_group']); ?>"
                  data-status="<?php echo $isActive ? 'Active' : 'Inactive'; ?>"
                  data-dept="<?php echo htmlspecialchars($deptCode); ?>"
                  data-programs="<?php echo htmlspecialchars($progDesc); ?>"
                  data-first="<?php echo htmlspecialchars($fn); ?>"
                  data-middle="<?php echo htmlspecialchars($mn); ?>"
                  data-last="<?php echo htmlspecialchars($ln); ?>"
                  data-email="<?php echo htmlspecialchars($t['email_address'] ?? ''); ?>"
                  data-cp="<?php echo htmlspecialchars($t['cp_number'] ?? ''); ?>"
                  data-active="<?php echo $t['is_active']; ?>">
                <td style="color:#94a3b8;"><?php echo $i++; ?></td>
                <td style="font-family:monospace;font-weight:700;color:#0f172a;"><?php echo htmlspecialchars($uc); ?></td>
                <td>
                  <div class="teacher-avatar-cell">
                    <div class="t-avatar <?php echo $isAdmin ? 'admin-avatar' : ''; ?>">
                      <?php echo $initials ?: 'TC'; ?>
                    </div>
                    <div>
                      <span class="t-name"><?php echo htmlspecialchars($fullName ?: $uc); ?></span>
                      <span class="t-email"><?php echo htmlspecialchars($t['email_address'] ?: 'No email set'); ?></span>
                    </div>
                  </div>
                </td>
                <td>
                  <span class="<?php echo $isAdmin ? 'badge-role-admin' : 'badge-role-teacher'; ?>">
                    <?php echo $isAdmin ? '<i class="fa fa-shield"></i> DEPT HEAD' : '<i class="fa fa-user"></i> TEACHER'; ?>
                  </span>
                </td>
                <td>
                  <?php if($deptCode): ?>
                    <span class="badge-dept" title="<?php echo htmlspecialchars($deptName); ?>">
                      <strong><?php echo htmlspecialchars($deptCode); ?></strong> — <?php echo htmlspecialchars($deptName); ?>
                    </span>
                    <?php if(!empty($programsArr)): ?>
                      <div>
                        <?php foreach($programsArr as $p): ?>
                          <span class="badge-course-tag"><?php echo htmlspecialchars($p); ?></span>
                        <?php endforeach; ?>
                      </div>
                    <?php endif; ?>
                  <?php else: ?>
                    <span style="color:#94a3b8;font-size:12px;">Not Assigned</span>
                  <?php endif; ?>
                </td>
                <td style="font-size:12.5px;color:#475569;">
                  <?php echo htmlspecialchars($t['cp_number'] ?: '—'); ?>
                </td>
                <td>
                  <span class="badge-cl badge-slate">
                    <i class="fa fa-book"></i> <?php echo (int)($t['total_classes'] ?? 0); ?>
                  </span>
                </td>
                <td>
                  <span class="status-badge <?php echo $isActive ? 'badge-active' : 'badge-inactive'; ?>">
                    <?php echo $isActive ? 'Active' : 'Inactive'; ?>
                  </span>
                </td>
                <td style="text-align:center;">
                  <div class="action-btn-group" style="justify-content:center;">
                    <!-- Edit Details / Promote -->
                    <button class="btn-act edit" title="Edit Teacher Details &amp; Department" onclick="openEditTeacherModal('<?php echo htmlspecialchars($uc); ?>')">
                      <i class="fa fa-pencil"></i>
                    </button>
                    <!-- Toggle Status -->
                    <button class="btn-act toggle" title="Toggle Active / Inactive" onclick="toggleTeacherStatus('<?php echo htmlspecialchars($uc); ?>')">
                      <i class="fa <?php echo $isActive ? 'fa-toggle-on' : 'fa-toggle-off'; ?>" style="<?php echo $isActive ? 'color:#16a34a;' : 'color:#94a3b8;'; ?>"></i>
                    </button>
                    <!-- Promote / Unpromote -->
                    <?php if(!$isAdmin): ?>
                      <button class="btn-act promote" title="Promote to Department Head" onclick="openPromoteModal(this)">
                        <i class="fa fa-level-up"></i>
                      </button>
                    <?php else: ?>
                      <button class="btn-act demote" title="Unpromote to Regular Teacher" onclick="unpromoteAdmin(this)">
                        <i class="fa fa-level-down"></i>
                      </button>
                    <?php endif; ?>
                  </div>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>

  </div>
  <footer class="cl-footer">CenLearn — Super Admin</footer>
</div>

<!-- ══ MODAL: ADD TEACHER ══ -->
<div class="cl-modal" id="addTeacherModal">
  <div class="cl-modal-card">
    <div class="cl-modal-header">
      <h4><i class="fa fa-user-plus" style="color:#ef4444;"></i> Add New Teacher / Department Head</h4>
      <button class="btn-close-modal" onclick="closeModal('addTeacherModal')">&times;</button>
    </div>
    <form id="addTeacherForm">
      <div class="cl-modal-body">
        
        <div class="form-group-cl">
          <label>Role / Designation</label>
          <div class="role-switch-wrap">
            <label class="role-radio-label active-teacher" id="lblAddTeacher">
              <input type="radio" name="role" value="TEACHER" checked onchange="onAddRoleChange('TEACHER')">
              <i class="fa fa-user"></i> Regular Teacher
            </label>
            <label class="role-radio-label" id="lblAddAdmin">
              <input type="radio" name="role" value="ADMIN" onchange="onAddRoleChange('ADMIN')">
              <i class="fa fa-shield"></i> Department Head
            </label>
          </div>
        </div>

        <div class="form-group-cl">
          <label>Teacher ID / Username <span style="color:#ef4444;">*</span></label>
          <input type="text" name="user_code" class="form-control-cl" placeholder="e.g. p005, T-2024-001" required>
        </div>
        <div class="form-row-2">
          <div class="form-group-cl">
            <label>First Name <span style="color:#ef4444;">*</span></label>
            <input type="text" name="first_name" class="form-control-cl" placeholder="First Name" required>
          </div>
          <div class="form-group-cl">
            <label>Middle Name</label>
            <input type="text" name="middle_name" class="form-control-cl" placeholder="Middle Name">
          </div>
        </div>
        <div class="form-group-cl">
          <label>Last Name <span style="color:#ef4444;">*</span></label>
          <input type="text" name="last_name" class="form-control-cl" placeholder="Last Name" required>
        </div>
        <div class="form-row-2">
          <div class="form-group-cl">
            <label>Email Address</label>
            <input type="email" name="email" class="form-control-cl" placeholder="teacher@bagocitycollege.edu.ph">
          </div>
          <div class="form-group-cl">
            <label>Mobile Number</label>
            <input type="text" name="cp_number" class="form-control-cl" placeholder="09xxxxxxxxx">
          </div>
        </div>

        <div class="form-group-cl">
          <label>Department</label>
          <select name="department" id="add_dept_select" class="form-control-cl" onchange="renderAddCourses()">
            <option value="">— Select Department —</option>
            <option value="IS">Information Systems (IS)</option>
            <option value="CRIM">Criminology (CRIM)</option>
            <option value="EDUC">Education (EDUC)</option>
            <option value="ART">Arts &amp; Sciences (ART)</option>
          </select>
        </div>

        <div class="form-group-cl" id="add_courses_group" style="display:none;">
          <label>Assigned Course(s) / Program(s) for Department Head</label>
          <div class="course-chk-grid" id="add_courses_boxes"></div>
        </div>

        <div class="form-row-2">
          <div class="form-group-cl">
            <label>Password <span style="color:#ef4444;">*</span></label>
            <input type="password" name="password" id="add_password" class="form-control-cl" placeholder="Min. 6 characters" required>
          </div>
          <div class="form-group-cl">
            <label>Confirm Password <span style="color:#ef4444;">*</span></label>
            <input type="password" id="add_confirm_password" class="form-control-cl" placeholder="Repeat password" required>
          </div>
        </div>
      </div>
      <div class="cl-modal-footer">
        <button type="button" class="btn-cl btn-ghost sm" onclick="closeModal('addTeacherModal')">Cancel</button>
        <button type="submit" class="btn-cl btn-red sm" id="btnAddTeacherSubmit">
          <i class="fa fa-check"></i> Save Account
        </button>
      </div>
    </form>
  </div>
</div>

<!-- ══ MODAL: EDIT TEACHER & PROMOTE/ASSIGN DEPARTMENT ══ -->
<div class="cl-modal" id="editTeacherModal">
  <div class="cl-modal-card">
    <div class="cl-modal-header">
      <h4><i class="fa fa-pencil-square-o" style="color:#3b82f6;"></i> Manage Role &amp; Department Head</h4>
      <button class="btn-close-modal" onclick="closeModal('editTeacherModal')">&times;</button>
    </div>
    <form id="editTeacherForm">
      <input type="hidden" name="user_code" id="edit_user_code">
      <div class="cl-modal-body">
        
        <!-- Teacher Profile Card (Synced from TechnoPal API) -->
        <div style="background:#f8fafc;border:1.5px solid #e2e8f0;border-radius:12px;padding:14px 16px;margin-bottom:18px;display:flex;align-items:center;justify-content:space-between;gap:12px;">
          <div style="display:flex;align-items:center;gap:12px;">
            <div class="t-avatar" id="edit_avatar_display" style="width:42px;height:42px;font-size:14px;">TC</div>
            <div>
              <strong id="edit_name_display" style="font-size:15px;color:#0f172a;display:block;">—</strong>
              <span id="edit_code_display" style="font-family:monospace;font-size:12.5px;font-weight:700;color:#64748b;">—</span>
            </div>
          </div>
          <span style="background:#e0f2fe;color:#0369a1;border:1px solid #bae6fd;padding:4px 10px;border-radius:99px;font-size:11px;font-weight:700;display:inline-flex;align-items:center;gap:5px;flex-shrink:0;">
            <i class="fa fa-lock"></i> TechnoPal Synced
          </span>
        </div>

        <div class="form-group-cl">
          <label>Role / Designation</label>
          <div class="role-switch-wrap">
            <label class="role-radio-label" id="lblEditTeacher">
              <input type="radio" name="role" id="role_teacher" value="TEACHER" onchange="onEditRoleChange('TEACHER')">
              <i class="fa fa-user"></i> Regular Teacher
            </label>
            <label class="role-radio-label" id="lblEditAdmin">
              <input type="radio" name="role" id="role_admin" value="ADMIN" onchange="onEditRoleChange('ADMIN')">
              <i class="fa fa-shield"></i> Department Head
            </label>
          </div>
        </div>

        <div class="form-group-cl">
          <label id="edit_dept_label">Department</label>
          <select name="department" id="edit_dept" class="form-control-cl" onchange="renderEditCourses()">
            <option value="">— Select Department —</option>
            <option value="IS">Information Systems (IS)</option>
            <option value="CRIM">Criminology (CRIM)</option>
            <option value="EDUC">Education (EDUC)</option>
            <option value="ART">Arts &amp; Sciences (ART)</option>
          </select>
        </div>

        <!-- Assigned Course Checkboxes for Department Head -->
        <div class="form-group-cl" id="edit_courses_group" style="display:none;">
          <label>Assigned Course(s) / Program(s)</label>
          <div class="course-chk-grid" id="edit_courses_boxes"></div>
        </div>

        <div class="form-group-cl">
          <label style="display:flex;align-items:center;gap:8px;cursor:pointer;user-select:none;">
            <input type="checkbox" name="is_active" id="edit_is_active" value="1" style="width:16px;height:16px;accent-color:#ef4444;">
            <span style="font-size:13.5px;font-weight:600;color:#0f172a;">Active Account</span>
          </label>
        </div>
      </div>
      <div class="cl-modal-footer">
        <button type="button" class="btn-cl btn-ghost sm" onclick="closeModal('editTeacherModal')">Cancel</button>
        <button type="submit" class="btn-cl btn-blue sm" id="btnEditTeacherSubmit">
          <i class="fa fa-save"></i> Save Changes
        </button>
      </div>
    </form>
  </div>
</div>

<!-- ══ MODAL: PROMOTE TO DEPARTMENT HEAD ══ -->
<div class="cl-modal" id="promoteModal">
  <div class="cl-modal-card">
    <div class="cl-modal-header">
      <h4><i class="fa fa-level-up" style="color:#f59e0b;"></i> Promote to Department Head</h4>
      <button class="btn-close-modal" onclick="closeModal('promoteModal')">&times;</button>
    </div>
    <form id="promoteForm">
      <input type="hidden" name="user_code" id="promote_user_code">
      <div class="cl-modal-body">
        <div style="background:#fffbeb;border:1px solid #fde68a;border-radius:10px;padding:12px 16px;margin-bottom:16px;">
          <p style="font-size:13px;color:#92400e;margin:0;">
            Promoting <strong id="promote_name_display" style="color:#78350f;"></strong> (<span id="promote_code_display" style="font-family:monospace;font-weight:700;"></span>) to <strong>Department Head (Admin)</strong>.
          </p>
        </div>

        <div class="form-group-cl">
          <label>Select Department <span style="color:#ef4444;">*</span></label>
          <select name="department" id="promote_dept" class="form-control-cl" required onchange="renderPromoteCourses()">
            <option value="">— Select Department —</option>
            <option value="IS">Information Systems (IS)</option>
            <option value="CRIM">Criminology (CRIM)</option>
            <option value="EDUC">Education (EDUC)</option>
            <option value="ART">Arts &amp; Sciences (ART)</option>
          </select>
        </div>

        <div class="form-group-cl" id="promote_courses_group" style="display:none;">
          <label>Select Courses / Programs Under This Department Head <span style="color:#ef4444;">*</span></label>
          <div class="course-chk-grid" id="promote_courses_boxes"></div>
        </div>
      </div>
      <div class="cl-modal-footer">
        <button type="button" class="btn-cl btn-ghost sm" onclick="closeModal('promoteModal')">Cancel</button>
        <button type="submit" class="btn-cl btn-amber sm" id="btnPromoteSubmit">
          <i class="fa fa-level-up"></i> Confirm Promotion
        </button>
      </div>
    </form>
  </div>
</div>

<script src="bower_components/jquery/dist/jquery.min.js"></script>
<script src="bower_components/bootstrap/dist/js/bootstrap.min.js"></script>
<script src="bower_components/datatables.net/js/jquery.dataTables.min.js"></script>
<script src="bower_components/datatables.net-bs/js/dataTables.bootstrap.min.js"></script>
<script src="dist/js/cenlearn-dialog.js?v=2.6"></script>
<script>
var dataTable;
var DEPT_COURSES = {
  'IS':   ['IS'],
  'CRIM': ['CRIM'],
  'EDUC': ['BSED-FILIPINO','BSED-MATHEMATICS','BSED-SOCIAL STUDIES','BPED','BEED'],
  'ART':  ['BSOA','AB HISTORY','AB ENGLISH']
};

$(document).ready(function(){
  dataTable = $('#teachersTable').DataTable({
    autoWidth: false,
    scrollX: true,
    pageLength: 25,
    language: {
      search: "_INPUT_",
      searchPlaceholder: "Search faculty..."
    }
  });
});

function openSidebar(){ document.getElementById('sidebar').classList.add('open'); document.getElementById('sidebarOverlay').classList.add('active'); }
function closeSidebar(){ document.getElementById('sidebar').classList.remove('open'); document.getElementById('sidebarOverlay').classList.remove('active'); }

function closeModal(modalId){
  document.getElementById(modalId).classList.remove('open');
}

// ── Filters ────────────────────────────────────────────────────────────────
function filterRole(role){
  $('.filter-bar .filter-btn').removeClass('active');
  $(event.target).closest('.filter-btn').addClass('active');
  dataTable.column(3).search(role).draw();
}

function filterStatus(status){
  $('.filter-bar .filter-btn').removeClass('active');
  $(event.target).closest('.filter-btn').addClass('active');
  dataTable.column(7).search(status).draw();
}

// ── Role switch styling helpers ────────────────────────────────────────────
function onAddRoleChange(role){
  if(role === 'ADMIN'){
    $('#lblAddTeacher').removeClass('active-teacher');
    $('#lblAddAdmin').addClass('active-admin');
    $('#add_courses_group').show();
    renderAddCourses();
  } else {
    $('#lblAddAdmin').removeClass('active-admin');
    $('#lblAddTeacher').addClass('active-teacher');
    $('#add_courses_group').hide();
  }
}

function onEditRoleChange(role){
  if(role === 'ADMIN'){
    $('#lblEditTeacher').removeClass('active-teacher');
    $('#lblEditAdmin').addClass('active-admin');
    $('#edit_dept_label').html('Department <strong style="color:#f59e0b;">(Department Head)</strong>');
    $('#edit_courses_group').show();
    renderEditCourses();
  } else {
    $('#lblEditAdmin').removeClass('active-admin');
    $('#lblEditTeacher').addClass('active-teacher');
    $('#edit_dept_label').text('Department');
  }
}

// ── Course Checkbox Renderers ──────────────────────────────────────────────
function renderCourseCheckboxes(dept, containerId, selectedCourses){
  var box = document.getElementById(containerId);
  if(!box) return;
  box.innerHTML = '';
  if(!dept || !DEPT_COURSES[dept]){ return; }

  var list = DEPT_COURSES[dept] || [];
  var selectedArr = [];
  if(selectedCourses && typeof selectedCourses === 'string' && selectedCourses.trim().length > 0){
    selectedArr = selectedCourses.split(',').map(function(s){ return s.trim().toUpperCase(); }).filter(Boolean);
  }
  var hasExistingSelection = selectedArr.length > 0;

  list.forEach(function(c){
    // If no existing courses set, check all by default. Otherwise, check only those in selectedArr.
    var isChecked = !hasExistingSelection || (selectedArr.indexOf(c.toUpperCase()) !== -1);
    var chkHtml = '<label class="course-chk-label">'
      + '<input type="checkbox" value="' + c + '" ' + (isChecked ? 'checked' : '') + '> '
      + c
      + '</label>';
    box.innerHTML += chkHtml;
  });
}

function renderAddCourses(){
  var dept = $('#add_dept_select').val();
  var isHead = $('input[name="role"]:checked', '#addTeacherForm').val() === 'ADMIN';
  if(dept && isHead){
    $('#add_courses_group').show();
    renderCourseCheckboxes(dept, 'add_courses_boxes', '');
  } else {
    $('#add_courses_group').hide();
  }
}

function renderEditCourses(){
  var dept = $('#edit_dept').val();
  if(dept){
    $('#edit_courses_group').show();
    var existingPrograms = $('#editTeacherModal').data('current-programs') || '';
    renderCourseCheckboxes(dept, 'edit_courses_boxes', existingPrograms);
  } else {
    $('#edit_courses_group').hide();
  }
}

function renderPromoteCourses(){
  var dept = $('#promote_dept').val();
  if(dept){
    $('#promote_courses_group').show();
    var existingPrograms = $('#promoteModal').data('current-programs') || '';
    renderCourseCheckboxes(dept, 'promote_courses_boxes', existingPrograms);
  } else {
    $('#promote_courses_group').hide();
    $('#promote_courses_boxes').empty();
  }
}

// ── Add Teacher ────────────────────────────────────────────────────────────
function openAddTeacherModal(){
  $('#addTeacherForm')[0].reset();
  onAddRoleChange('TEACHER');
  $('#add_courses_boxes').empty();
  $('#add_courses_group').hide();
  document.getElementById('addTeacherModal').classList.add('open');
}

$('#addTeacherForm').on('submit', function(e){
  e.preventDefault();
  var p1 = $('#add_password').val();
  var p2 = $('#add_confirm_password').val();
  if(p1.length < 6){
    CenDialog.alert({ title:'Invalid Password', message:'Password must be at least 6 characters long.', type:'warning' });
    return;
  }
  if(p1 !== p2){
    CenDialog.alert({ title:'Mismatch', message:'Passwords do not match.', type:'warning' });
    return;
  }

  var selectedCourses = [];
  $('#add_courses_boxes input[type=checkbox]:checked').each(function(){ selectedCourses.push($(this).val()); });

  var btn = $('#btnAddTeacherSubmit');
  var orig = btn.html();
  btn.html('<i class="fa fa-spinner fa-spin"></i> Saving...').prop('disabled', true);

  var formData = $(this).serialize() + '&action=create_teacher&programs=' + encodeURIComponent(selectedCourses.join(', '));

  $.ajax({
    url: 'manage_user.php', method: 'POST', dataType: 'json', data: formData,
    success: function(res){
      if(res.success){
        CenDialog.alert({
          title: 'Success',
          message: res.msg,
          type: 'success',
          onConfirm: function(){ location.reload(); }
        });
        closeModal('addTeacherModal');
      } else {
        CenDialog.alert({ title: 'Error', message: res.msg, type: 'error' });
      }
    },
    error: function(){
      CenDialog.alert({ title: 'Server Error', message: 'Failed to create teacher account. Please try again.', type: 'error' });
    },
    complete: function(){
      btn.html(orig).prop('disabled', false);
    }
  });
});

// ── Edit Teacher Details ───────────────────────────────────────────────────
function openEditTeacherModal(userCode){
  var row = $('tr[data-user-code="'+userCode+'"]');
  if(!row.length) return;

  var role     = row.attr('data-role') || 'TEACHER';
  var dept     = row.attr('data-dept') || '';
  var programs = row.attr('data-programs') || '';
  var first    = row.attr('data-first') || '';
  var middle   = row.attr('data-middle') || '';
  var last     = row.attr('data-last') || '';
  var fullName = (last ? last + ', ' : '') + first + (middle ? ' ' + middle : '');
  if(!fullName.trim()) fullName = userCode;
  var initials = ((first ? first.charAt(0) : '') + (last ? last.charAt(0) : '')).toUpperCase() || 'TC';

  $('#editTeacherModal').data('current-programs', programs);

  $('#edit_user_code').val(userCode);
  $('#edit_name_display').text(fullName);
  $('#edit_code_display').text(userCode);
  $('#edit_avatar_display').text(initials).attr('class', 't-avatar ' + (role === 'ADMIN' ? 'admin-avatar' : ''));
  $('#edit_dept').val(dept);
  $('#edit_is_active').prop('checked', row.attr('data-active') == '1');

  if(role === 'ADMIN'){
    $('#role_admin').prop('checked', true);
    onEditRoleChange('ADMIN');
  } else {
    $('#role_teacher').prop('checked', true);
    onEditRoleChange('TEACHER');
  }

  if(dept){
    renderCourseCheckboxes(dept, 'edit_courses_boxes', programs);
    $('#edit_courses_group').show();
  } else {
    $('#edit_courses_group').hide();
  }

  document.getElementById('editTeacherModal').classList.add('open');
}

$('#editTeacherForm').on('submit', function(e){
  e.preventDefault();
  var selectedCourses = [];
  $('#edit_courses_boxes input[type=checkbox]:checked').each(function(){ selectedCourses.push($(this).val()); });

  var btn = $('#btnEditTeacherSubmit');
  var orig = btn.html();
  btn.html('<i class="fa fa-spinner fa-spin"></i> Saving...').prop('disabled', true);

  var formData = $(this).serialize() + '&action=edit_teacher&programs=' + encodeURIComponent(selectedCourses.join(', '));

  $.ajax({
    url: 'manage_user.php', method: 'POST', dataType: 'json', data: formData,
    success: function(res){
      if(res.success){
        CenDialog.alert({
          title: 'Updated',
          message: res.msg,
          type: 'success',
          onConfirm: function(){ location.reload(); }
        });
        closeModal('editTeacherModal');
      } else {
        CenDialog.alert({ title: 'Error', message: res.msg, type: 'error' });
      }
    },
    error: function(){
      CenDialog.alert({ title: 'Server Error', message: 'Failed to update teacher. Please try again.', type: 'error' });
    },
    complete: function(){
      btn.html(orig).prop('disabled', false);
    }
  });
});

// ── Promote Modal ──────────────────────────────────────────────────────────
function openPromoteModal(target, nameParam, deptParam){
  var userCode = '', fullName = '', currentDept = '', currentProg = '';

  if(typeof target === 'object'){
    var row = $(target).closest('tr');
    userCode = row.attr('data-user-code');
    fullName = row.find('.t-name').text().trim() || userCode;
    currentDept = row.attr('data-dept') || '';
    currentProg = row.attr('data-programs') || '';
  } else {
    userCode = target;
    fullName = nameParam || userCode;
    currentDept = deptParam || '';
    var row = $('tr[data-user-code="'+userCode+'"]');
    if(row.length) currentProg = row.attr('data-programs') || '';
  }

  $('#promoteModal').data('current-programs', currentProg);
  $('#promote_user_code').val(userCode);
  $('#promote_name_display').text(fullName);
  $('#promote_code_display').text(userCode);
  $('#promote_dept').val(currentDept || '');
  
  if(currentDept){
    $('#promote_courses_group').show();
    renderCourseCheckboxes(currentDept, 'promote_courses_boxes', currentProg);
  } else {
    $('#promote_courses_group').hide();
    $('#promote_courses_boxes').empty();
  }
  
  document.getElementById('promoteModal').classList.add('open');
}

$('#promoteForm').on('submit', function(e){
  e.preventDefault();
  var selectedCourses = [];
  $('#promote_courses_boxes input[type=checkbox]:checked').each(function(){ selectedCourses.push($(this).val()); });

  var deptVal = $('#promote_dept').val();
  if(!deptVal){
    CenDialog.alert({ title:'Department Required', message:'Please select a department for this Department Head.', type:'warning' });
    return;
  }

  var btn = $('#btnPromoteSubmit');
  var orig = btn.html();
  btn.html('<i class="fa fa-spinner fa-spin"></i> Promoting...').prop('disabled', true);

  var formData = $(this).serialize() + '&action=promote&programs=' + encodeURIComponent(selectedCourses.join(', '));

  $.ajax({
    url: 'manage_user.php', method: 'POST', dataType: 'json', data: formData,
    success: function(res){
      if(res.success){
        CenDialog.alert({
          title: 'Promoted',
          message: res.msg,
          type: 'success',
          onConfirm: function(){ location.reload(); }
        });
        closeModal('promoteModal');
      } else {
        CenDialog.alert({ title: 'Error', message: res.msg, type: 'error' });
      }
    },
    error: function(){
      CenDialog.alert({ title: 'Server Error', message: 'Promotion request failed. Please try again.', type: 'error' });
    },
    complete: function(){
      btn.html(orig).prop('disabled', false);
    }
  });
});

// ── Toggle Active Status ───────────────────────────────────────────────────
function toggleTeacherStatus(userCode){
  $.ajax({
    url: 'manage_user.php', method: 'POST', dataType: 'json',
    data: { action: 'toggle_status', user_code: userCode },
    success: function(res){
      if(res.success){
        location.reload();
      } else {
        CenDialog.alert({ title: 'Error', message: res.msg, type: 'error' });
      }
    },
    error: function(){
      CenDialog.alert({ title: 'Error', message: 'Failed to update status.', type: 'error' });
    }
  });
}

// ── Demote / Unpromote Admin to Teacher ────────────────────────────────────
function unpromoteAdmin(target, nameParam){
  var userCode = '', fullName = '';

  if(typeof target === 'object'){
    var row = $(target).closest('tr');
    userCode = row.attr('data-user-code');
    fullName = row.find('.t-name').text().trim() || userCode;
  } else {
    userCode = target;
    fullName = nameParam || userCode;
  }

  CenDialog.confirm({
    title: 'Unpromote Department Head',
    message: 'Are you sure you want to unpromote <strong>' + fullName + ' (' + userCode + ')</strong> back to regular Teacher?<br><small style="color:#64748b;">Their Department Head privileges and course administration will be removed.</small>',
    confirmText: 'Unpromote to Teacher',
    type: 'warning',
    onConfirm: function(){
      $.ajax({
        url: 'manage_user.php', method: 'POST', dataType: 'json',
        data: { action: 'unpromote', user_code: userCode },
        success: function(res){
          if(res.success){
            CenDialog.alert({
              title: 'Unpromoted',
              message: res.msg,
              type: 'success',
              onConfirm: function(){ location.reload(); }
            });
          } else {
            CenDialog.alert({ title: 'Error', message: res.msg, type: 'error' });
          }
        },
        error: function(){
          CenDialog.alert({ title: 'Server Error', message: 'Failed to unpromote teacher.', type: 'error' });
        }
      });
    }
  });
}
var demoteAdmin = unpromoteAdmin; // Backward compatibility alias


</script>
</body>
</html>
