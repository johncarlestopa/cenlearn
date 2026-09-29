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
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>CenLearn — Department Students</title>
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

    .dataTables_wrapper .dataTables_filter input { border: 1.5px solid #e2e8f0; border-radius: 8px; padding: 6px 12px; font-size: 13px; }
    .dataTables_wrapper .dataTables_filter input:focus { outline: none; border-color: #f59e0b; box-shadow: 0 0 0 3px rgba(245,158,11,.15); }
    .dataTables_wrapper .dataTables_length select { border: 1.5px solid #e2e8f0; border-radius: 8px; padding: 4px 8px; }
    .dataTables_wrapper { padding: 0 24px 16px; }

    .stat-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 16px; margin-bottom: 24px; }
    .stat-card { background: #fff; border-radius: 16px; border: 1px solid #e2e8f0; padding: 18px 20px; display: flex; align-items: center; gap: 14px; box-shadow: 0 1px 4px rgba(0,0,0,.04); }
    .stat-icon { width: 44px; height: 44px; border-radius: 12px; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
    .stat-icon i { font-size: 18px; color: #fff; }
    .stat-info strong { display: block; font-size: 22px; font-weight: 800; color: #0f172a; line-height: 1; }
    .stat-info span { font-size: 12px; color: #64748b; font-weight: 600; margin-top: 3px; display: block; }

    .yl-pill { padding: 3px 9px; border-radius: 99px; font-size: 11px; font-weight: 700; }
    .yl-1 { background: #dbeafe; color: #1e40af; }
    .yl-2 { background: #dcfce7; color: #166534; }
    .yl-3 { background: #fef9c3; color: #92400e; }
    .yl-4 { background: #fce7f3; color: #9d174d; }

    .btn-sync-t {
      display: inline-flex; align-items: center; gap: 7px; padding: 8px 16px;
      background: linear-gradient(135deg, #10b981, #059669); color: #fff;
      border: none; border-radius: 10px; font-size: 13px; font-weight: 600;
      cursor: pointer; transition: opacity .18s; box-shadow: 0 4px 12px rgba(16,185,129,.25);
    }
    .btn-sync-t:hover { opacity: .9; }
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
      <li><a href="dept_teachers"><i class="fa fa-users"></i> Department Teachers</a></li>
      <li class="active"><a href="dept_students"><i class="fa fa-graduation-cap"></i> Department Students</a></li>
      <li><a href="dept_reports"><i class="fa fa-bar-chart"></i> Academic Reports</a></li>
    </ul>
  </nav>
  <div class="sb-footer">
    <div class="sb-user">
      <div class="sb-av"><?php echo htmlspecialchars($initials ?? 'DH'); ?></div>
      <div class="sb-meta">
        <strong><?php echo htmlspecialchars($displayName ?? 'Dept Head'); ?></strong>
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
        <h3>Department Student Directory</h3>
        <p>Enrolled students under <?php echo htmlspecialchars($myDept); ?> Department programs</p>
      </div>
    </div>
    <div style="display:flex;align-items:center;gap:10px;">
      <span class="badge-cl badge-amber"><i class="fa fa-shield"></i> Programs: <?php echo htmlspecialchars(implode(', ', $deptCourses)); ?></span>
      <button class="btn-sync-t" onclick="openDeptSyncModal()"><i class="fa fa-refresh" id="deptSyncIcon"></i> Sync from TechnoPal</button>
    </div>
  </header>

  <div class="td-content">

    <!-- Stats -->
    <div class="stat-grid">
      <div class="stat-card">
        <div class="stat-icon" style="background:linear-gradient(135deg,#10b981,#059669);"><i class="fa fa-graduation-cap"></i></div>
        <div class="stat-info">
          <strong><?php echo $totalStudents; ?></strong>
          <span>Total Department Students</span>
        </div>
      </div>
      <div class="stat-card">
        <div class="stat-icon" style="background:linear-gradient(135deg,#3b82f6,#1d4ed8);"><i class="fa fa-check-circle"></i></div>
        <div class="stat-info">
          <strong><?php echo $activeStudents; ?></strong>
          <span>Active Students</span>
        </div>
      </div>
      <div class="stat-card">
        <div class="stat-icon" style="background:linear-gradient(135deg,#8b5cf6,#6d28d9);"><i class="fa fa-book"></i></div>
        <div class="stat-info">
          <strong><?php echo count($deptCourses); ?></strong>
          <span>Academic Programs</span>
        </div>
      </div>
    </div>

    <!-- Students Table -->
    <div class="cl-card">
      <div class="cl-card-header">
        <h3><i class="fa fa-users"></i> Department Students List</h3>
        <span class="badge-cl badge-blue"><?php echo $totalStudents; ?> Students</span>
      </div>
      <div class="cl-card-body no-pad" style="padding-top:16px;">
        <div style="overflow-x:auto;">
          <table class="cl-table" id="studentsTable" style="width:100%;">
            <thead>
              <tr>
                <th>#</th>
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
                <td style="color:#94a3b8;"><?php echo $i++; ?></td>
                <td style="font-family:monospace;font-weight:700;"><?php echo htmlspecialchars($s['user_code']); ?></td>
                <td>
                  <strong style="color:#0f172a;"><?php echo htmlspecialchars($fullName ?: 'Student'); ?></strong>
                  <span style="display:block;font-size:11.5px;color:#64748b;"><?php echo htmlspecialchars($s['email_address'] ?: 'No email'); ?></span>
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
                <td><?php echo htmlspecialchars($s['section'] ?: '—'); ?></td>
                <td>
                  <span class="badge-cl badge-slate"><i class="fa fa-book"></i> <?php echo (int)$s['enrolled_classes']; ?></span>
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
  <footer class="cl-footer">CenLearn — Department Head Supervision</footer>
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

<script src="bower_components/jquery/dist/jquery.min.js"></script>
<script src="bower_components/bootstrap/dist/js/bootstrap.min.js"></script>
<script src="bower_components/datatables.net/js/jquery.dataTables.min.js"></script>
<script src="bower_components/datatables.net-bs/js/dataTables.bootstrap.min.js"></script>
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
  alertBox.css('background', '#eff6ff').css('color', '#1e40af').css('border', '1px solid #bfdbfe').html('<i class="fa fa-spinner fa-spin"></i> Synchronizing department faculty & student rosters for ' + ay + '...').show();

  $.ajax({
    url: 'sync_subjects.php',
    type: 'POST',
    data: { ay: ay, sem: sem, sync_dept: 1, archive_old: 1 },
    dataType: 'json',
    timeout: 60000,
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
        alertBox.css('background', '#fef2f2').css('color', '#991b1b').css('border', '1px solid #fecaca').html('<i class="fa fa-exclamation-circle"></i> ' + res.msg).show();
      }
    },
    error: function(){
      btn.prop('disabled', false).html('<i class="fa fa-cloud-download"></i> Start Department Sync');
      alertBox.css('background', '#fef2f2').css('color', '#991b1b').css('border', '1px solid #fecaca').html('<i class="fa fa-exclamation-circle"></i> Synchronization failed. Please check network connection.').show();
    }
  });
}

function openSidebar(){ document.getElementById('sidebar').classList.add('open'); document.getElementById('sidebarOverlay').classList.add('active'); }
function closeSidebar(){ document.getElementById('sidebar').classList.remove('open'); document.getElementById('sidebarOverlay').classList.remove('active'); }
</script>
</body>
</html>
