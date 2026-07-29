<?php
include '../includes/session.php';
include '../includes/conn.php';

if(strtoupper($user['user_group']) !== 'TEACHER'){
    header('location: ../index.php'); exit;
}

// Auto-migrate tables if needed
$conn->query("CREATE TABLE IF NOT EXISTS `assignments` (`id` int(11) NOT NULL AUTO_INCREMENT,`class_id` int(11) NOT NULL,`teacher_code` varchar(50) NOT NULL,`title` varchar(200) NOT NULL,`instructions` text DEFAULT NULL,`points` int(11) DEFAULT 100,`due_date` datetime DEFAULT NULL,`created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,`term` varchar(20) NOT NULL DEFAULT 'midterm',PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
safeAddColumns($conn, 'assignments', ['term' => "varchar(20) NOT NULL DEFAULT 'midterm'"]);

$conn->query("CREATE TABLE IF NOT EXISTS `assignment_submissions` (`id` int(11) NOT NULL AUTO_INCREMENT,`assignment_id` int(11) NOT NULL,`student_code` varchar(50) NOT NULL,`file_name` varchar(255) DEFAULT NULL,`original_name` varchar(255) DEFAULT NULL,`file_size` int(11) DEFAULT NULL,`remarks` text DEFAULT NULL,`grade` decimal(5,2) DEFAULT NULL,`submitted_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY (`id`),UNIQUE KEY `assign_student` (`assignment_id`,`student_code`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$conn->query("CREATE TABLE IF NOT EXISTS `class_record_columns` (`id` int(11) NOT NULL AUTO_INCREMENT,`class_id` int(11) NOT NULL,`component` enum('written','performance','exam') NOT NULL,`title` varchar(100) NOT NULL,`max_score` decimal(6,2) NOT NULL DEFAULT 100,`sort_order` int(11) DEFAULT 0,`created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,`session_id` int(11) DEFAULT NULL,`term` varchar(20) NOT NULL DEFAULT 'midterm',`quiz_id` int(11) DEFAULT NULL,`assignment_id` int(11) DEFAULT NULL,PRIMARY KEY (`id`),KEY `class_id` (`class_id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
safeAddColumns($conn, 'class_record_columns', [
    'assignment_id' => "int(11) DEFAULT NULL",
    'term' => "varchar(20) NOT NULL DEFAULT 'midterm'"
]);
$conn->query("CREATE TABLE IF NOT EXISTS `class_record_scores` (`id` int(11) NOT NULL AUTO_INCREMENT,`column_id` int(11) NOT NULL,`class_id` int(11) NOT NULL,`student_code` varchar(50) NOT NULL,`score` decimal(6,2) DEFAULT NULL,PRIMARY KEY (`id`),UNIQUE KEY `col_student` (`column_id`,`student_code`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$tc = $conn->real_escape_string($user['user_code']);
$initials = strtoupper(substr($user['first_name'] ?? 'T', 0, 1) . substr($user['last_name'] ?? 'U', 0, 1));

// Fetch teacher's active classes for filter and modal dropdowns
$classesQ = $conn->query("
    SELECT id, class_name, subject, section, program_code
    FROM classes
    WHERE teacher_code = '$tc' AND (is_archived = 0 OR is_archived IS NULL) AND (is_subject_only = 0 OR is_subject_only IS NULL)
    ORDER BY class_name ASC
");
$classes = [];
if($classesQ){
    while($r = $classesQ->fetch_assoc()) $classes[] = $r;
}

// Filters
$classFilter  = intval($_GET['class_id'] ?? 0);
$termFilter   = trim($_GET['term'] ?? '');

$whereConds = ["c.teacher_code = '$tc'", "(c.is_archived = 0 OR c.is_archived IS NULL)", "(c.is_subject_only = 0 OR c.is_subject_only IS NULL)"];
if($classFilter > 0)  $whereConds[] = "a.class_id = $classFilter";
if(in_array($termFilter, ['midterm','final','none'])) $whereConds[] = "a.term = '$termFilter'";

$whereSql = implode(' AND ', $whereConds);

// Fetch assignments
$assignmentsQ = $conn->query("
    SELECT a.*, c.class_name, c.subject, c.section,
           (SELECT COUNT(*) FROM assignment_submissions WHERE assignment_id = a.id) AS submission_count,
           (SELECT AVG(grade / NULLIF(a.points,0)*100) FROM assignment_submissions WHERE assignment_id = a.id AND grade IS NOT NULL) AS avg_grade_pct
    FROM assignments a
    JOIN classes c ON a.class_id = c.id
    WHERE $whereSql
    ORDER BY a.created_at DESC
");

$assignments = [];
$totalAssignments = 0;
$totalSubmissions = 0;

if($assignmentsQ){
    while($row = $assignmentsQ->fetch_assoc()){
        $assignments[] = $row;
        $totalAssignments++;
        $totalSubmissions += intval($row['submission_count']);
    }
}

// Calculate teacher overall average grade percentage
$overallAvgQ = $conn->query("
    SELECT AVG(s.grade / NULLIF(a.points,0)*100) AS overall_avg
    FROM assignment_submissions s
    JOIN assignments a ON s.assignment_id = a.id
    JOIN classes c ON a.class_id = c.id
    WHERE c.teacher_code = '$tc' AND s.grade IS NOT NULL
");
$overallAvgPct = 0;
if($overallAvgQ && $r = $overallAvgQ->fetch_assoc()){
    $overallAvgPct = round(floatval($r['overall_avg'] ?? 0), 1);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>CenLearn &mdash; Assignment Dashboard</title>
  <link rel="stylesheet" href="../bower_components/bootstrap/dist/css/bootstrap.min.css">
  <link rel="stylesheet" href="../bower_components/font-awesome/css/font-awesome.min.css">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="../dist/css/cenlearn.css">
  <style>
    *, *::before, *::after { box-sizing: border-box; }
    html, body { margin: 0; padding: 0; overflow-x: hidden; }
    body { font-family: 'Inter', sans-serif; background: #f0f4f8; color: #1e293b; }

    /* ── Sidebar Styling ── */
    .td-sidebar { position: fixed; top: 0; left: 0; width: 260px; height: 100vh; background: linear-gradient(180deg, #0c1a2e 0%, #0f2d4a 55%, #0f5f80 100%); display: flex; flex-direction: column; z-index: 200; transition: transform .3s cubic-bezier(.4,0,.2,1); transform: translateX(-260px); }
    .td-sidebar.open { transform: translateX(0); }
    @media(min-width: 901px) { .td-sidebar { transform: translateX(0); } }
    .sb-brand { padding: 24px 20px 16px; border-bottom: 1px solid rgba(255,255,255,.08); }
    .sb-logo { width: 40px; height: 40px; border-radius: 10px; background: linear-gradient(135deg, #10b981, #059669); display: inline-flex; align-items: center; justify-content: center; margin-bottom: 8px; box-shadow: 0 4px 12px rgba(16,185,129,.4); }
    .sb-logo i { color: #fff; font-size: 18px; }
    .sb-brand h2 { color: #fff; font-size: 18px; font-weight: 800; margin: 0; }
    .sb-brand h2 span { color: #34d399; }
    .sb-brand p { color: rgba(255,255,255,.35); font-size: 10px; margin: 2px 0 0; }
    .sb-nav { flex: 1; padding: 14px 0; overflow-y: auto; }
    .sb-section { padding: 8px 20px 4px; font-size: 9px; font-weight: 700; color: rgba(255,255,255,.25); letter-spacing: 1.4px; text-transform: uppercase; }
    .sb-nav ul { list-style: none; margin: 0; padding: 0; }
    .sb-nav li a { display: flex; align-items: center; gap: 11px; padding: 10px 20px; color: rgba(255,255,255,.6); text-decoration: none; font-size: 13px; font-weight: 500; transition: all .2s; border-left: 3px solid transparent; }
    .sb-nav li a:hover { background: rgba(255,255,255,.07); color: #fff; }
    .sb-nav li.active a { background: rgba(16,185,129,.15); color: #fff; border-left-color: #10b981; }
    .sb-nav li a i { width: 17px; text-align: center; font-size: 14px; }
    .sb-footer { padding: 14px 20px; border-top: 1px solid rgba(255,255,255,.08); }
    .sb-user { display: flex; align-items: center; gap: 10px; margin-bottom: 10px; }
    .sb-av { width: 36px; height: 36px; border-radius: 9px; background: linear-gradient(135deg, #10b981, #059669); display: flex; align-items: center; justify-content: center; font-size: 13px; font-weight: 800; color: #fff; flex-shrink: 0; }
    .sb-meta strong { display: block; color: #fff; font-size: 12px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .sb-meta span { color: rgba(255,255,255,.35); font-size: 10px; }
    .sb-out { display: flex; align-items: center; justify-content: center; gap: 6px; padding: 8px; width: 100%; background: rgba(255,255,255,.07); color: rgba(255,255,255,.6); border: 1px solid rgba(255,255,255,.1); border-radius: 8px; font-size: 12px; font-weight: 500; text-decoration: none; transition: background .2s; }
    .sb-out:hover { background: rgba(255,255,255,.13); color: #fff; }

    /* ── Main Layout ── */
    .td-main { margin-left: 0; min-height: 100vh; display: flex; flex-direction: column; transition: margin 0s; }
    @media(min-width: 901px) { .td-main { margin-left: 260px; } }

    .td-topbar { background: #fff; padding: 0 28px; height: 64px; display: flex; align-items: center; justify-content: space-between; border-bottom: 1px solid #e2e8f0; position: sticky; top: 0; z-index: 50; box-shadow: 0 1px 4px rgba(0,0,0,.04); }
    .td-topbar-title h3 { font-size: 17px; font-weight: 800; color: #0f172a; margin: 0; }
    .td-topbar-title p { font-size: 12px; color: #64748b; margin: 0; }
    .td-content { padding: 24px 28px 40px; flex: 1; }

    /* ── Overview Stat Cards ── */
    .qz-stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 16px; margin-bottom: 24px; }
    .qz-stat-card { background: #fff; border: 1.5px solid #e2e8f0; border-radius: 14px; padding: 16px 20px; display: flex; align-items: center; gap: 16px; box-shadow: 0 4px 16px rgba(0,0,0,.03); transition: transform .2s, box-shadow .2s; }
    .qz-stat-card:hover { transform: translateY(-2px); box-shadow: 0 8px 24px rgba(0,0,0,.06); }
    .stat-icon { width: 46px; height: 46px; border-radius: 12px; display: flex; align-items: center; justify-content: center; font-size: 20px; flex-shrink: 0; }
    .stat-purple { background: #f3e8ff; color: #9333ea; }
    .stat-green { background: #dcfce7; color: #15803d; }
    .stat-blue { background: #dbeafe; color: #1d4ed8; }
    .stat-amber { background: #fef3c7; color: #b45309; }
    .stat-meta strong { display: block; font-size: 22px; font-weight: 800; color: #0f172a; line-height: 1.1; }
    .stat-meta span { font-size: 12px; color: #64748b; font-weight: 500; }

    /* ── Filter & Search Controls ── */
    .qz-controls { display: flex; align-items: center; justify-content: space-between; gap: 16px; margin-bottom: 24px; flex-wrap: wrap; }
    .qz-filter-group { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
    .qz-select { padding: 9px 14px; border: 1.5px solid #e2e8f0; border-radius: 10px; font-size: 13px; font-family: 'Inter', sans-serif; background: #fff; color: #1e293b; font-weight: 500; cursor: pointer; outline: none; transition: border-color .15s; }
    .qz-select:focus { border-color: #10b981; }
    .qz-search-box { position: relative; flex: 1; max-width: 320px; min-width: 200px; }
    .qz-search-box i { position: absolute; left: 14px; top: 50%; transform: translateY(-50%); color: #94a3b8; font-size: 14px; }
    .qz-search-input { width: 100%; padding: 9px 14px 9px 38px; border: 1.5px solid #e2e8f0; border-radius: 10px; font-size: 13px; font-family: 'Inter', sans-serif; background: #fff; outline: none; transition: border-color .15s; }
    .qz-search-input:focus { border-color: #10b981; }

    /* ── Assignments Cards Grid ── */
    .qz-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(320px, 1fr)); gap: 20px; }
    .qz-card { background: #fff; border: 1.5px solid #e2e8f0; border-radius: 16px; overflow: hidden; display: flex; flex-direction: column; justify-content: space-between; box-shadow: 0 4px 16px rgba(0,0,0,.03); transition: transform .2s, box-shadow .2s, border-color .2s; }
    .qz-card:hover { transform: translateY(-3px); box-shadow: 0 12px 30px rgba(0,0,0,.07); border-color: #10b981; }
    .qz-card-head { padding: 20px; border-bottom: 1px solid #f1f5f9; }
    .qz-badge-row { display: flex; align-items: center; justify-content: space-between; margin-bottom: 12px; gap: 8px; }
    .qz-class-tag { background: #f0fdf4; color: #166534; font-size: 11px; font-weight: 700; padding: 4px 10px; border-radius: 6px; border: 1px solid #bbf7d0; display: inline-flex; align-items: center; gap: 5px; }
    .qz-term-badge { font-size: 10px; font-weight: 800; padding: 3px 8px; border-radius: 5px; text-transform: uppercase; letter-spacing: 0.5px; }
    .qz-term-midterm { background: #e0f2fe; color: #0369a1; }
    .qz-term-final { background: #fef3c7; color: #b45309; }
    .qz-term-none { background: #f1f5f9; color: #64748b; }
    .qz-card-title { font-size: 16px; font-weight: 700; color: #0f172a; margin: 0 0 6px; line-height: 1.35; }
    .qz-card-desc { font-size: 12px; color: #64748b; margin: 0; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; height: 34px; line-height: 1.4; }

    .qz-card-body { padding: 14px 20px; background: #f8fafc; display: grid; grid-template-columns: 1fr 1fr; gap: 10px; border-bottom: 1px solid #f1f5f9; }
    .qz-meta-item { font-size: 12px; color: #64748b; display: flex; align-items: center; gap: 6px; }
    .qz-meta-item i { color: #10b981; font-size: 13px; width: 14px; text-align: center; }

    .qz-card-foot { padding: 12px 20px; display: flex; align-items: center; justify-content: space-between; background: #fff; }
    .qz-actions { display: flex; align-items: center; gap: 6px; }
    .qz-act-btn { width: 34px; height: 34px; border-radius: 8px; border: 1.5px solid #e2e8f0; background: #fff; color: #475569; display: inline-flex; align-items: center; justify-content: center; cursor: pointer; transition: all .15s; font-size: 13px; }
    .qz-act-btn:hover { background: #f1f5f9; color: #0f172a; border-color: #cbd5e1; }
    .qz-act-btn.btn-danger:hover { background: #fef2f2; color: #dc2626; border-color: #fecaca; }

    .btn-create-quiz { padding: 9px 18px; background: linear-gradient(135deg, #10b981, #059669); color: #fff; border: none; border-radius: 10px; font-size: 13px; font-weight: 600; font-family: 'Inter', sans-serif; cursor: pointer; display: inline-flex; align-items: center; gap: 7px; box-shadow: 0 4px 12px rgba(16,185,129,.25); transition: opacity .15s; }
    .btn-create-quiz:hover { opacity: .9; color: #fff; text-decoration: none; }

    .qz-empty { grid-column: 1 / -1; text-align: center; padding: 60px 20px; background: #fff; border-radius: 16px; border: 1.5px dashed #cbd5e1; }
    .qz-empty i { font-size: 42px; color: #94a3b8; margin-bottom: 12px; }
    .qz-empty h4 { font-size: 17px; font-weight: 700; color: #334155; margin: 0 0 6px; }
    .qz-empty p { font-size: 13px; color: #64748b; margin: 0 0 16px; }

    /* Modal inputs */
    .form-control-custom { width: 100%; padding: 10px 14px; border: 1.5px solid #e2e8f0; border-radius: 9px; font-size: 13px; font-family: 'Inter', sans-serif; background: #fff; color: #1e293b; outline: none; transition: border-color .15s; }
    .form-control-custom:focus { border-color: #10b981; }

    footer.td-footer { text-align: center; padding: 16px; font-size: 11px; color: #94a3b8; border-top: 1px solid #e2e8f0; background: #fff; }
  </style>
</head>
<body>

<!-- Sidebar -->
<aside class="td-sidebar" id="sidebar">
  <div class="sb-brand">
    <div class="sb-logo"><i class="fa fa-graduation-cap"></i></div>
    <h2>Cen<span>Learn</span></h2>
    <p>Learning Management System</p>
  </div>
  <nav class="sb-nav">
    <div class="sb-section">Teacher Menu</div>
    <ul>
      <li><a href="dashboard.php"><i class="fa fa-th-large"></i> Dashboard</a></li>
      <li><a href="classes.php"><i class="fa fa-book"></i> Classes</a></li>
      <li><a href="quizzes.php"><i class="fa fa-question-circle"></i> Quizzes</a></li>
      <li class="active"><a href="assignments.php"><i class="fa fa-tasks"></i> Assignments</a></li>
      <li><a href="logbook.php"><i class="fa fa-pencil-square-o"></i> Manage Subject</a></li>
      <li><a href="class_record.php"><i class="fa fa-table"></i> Class Record</a></li>
    </ul>
  </nav>
  <div class="sb-footer">
    <div class="sb-user">
      <div class="sb-av"><?php echo $initials; ?></div>
      <div class="sb-meta">
        <strong><?php echo htmlspecialchars($user['first_name'].' '.$user['last_name']); ?></strong>
        <span>Teacher</span>
      </div>
    </div>
    <a href="../logout.php" class="sb-out"><i class="fa fa-sign-out"></i> Sign Out</a>
  </div>
</aside>

<!-- Main Container -->
<div class="td-main">
  <header class="td-topbar">
    <div style="display:flex;align-items:center;gap:12px;">
      <button class="cl-hamburger" onclick="toggleSidebar()"><i class="fa fa-bars"></i></button>
      <div class="td-topbar-title">
        <h3>Assignment Management Dashboard</h3>
        <p><?php echo date('l, F j, Y'); ?></p>
      </div>
    </div>
    <div style="display:flex;align-items:center;gap:8px;">
      <button class="btn-create-quiz" onclick="openCreateAssignmentModal()"><i class="fa fa-plus-circle"></i> Create New Assignment</button>
    </div>
  </header>

  <div class="td-content">

    <!-- Overview Stat Cards -->
    <div class="qz-stats-grid">
      <div class="qz-stat-card">
        <div class="stat-icon stat-purple"><i class="fa fa-tasks"></i></div>
        <div class="stat-meta">
          <strong><?php echo $totalAssignments; ?></strong>
          <span>Total Assignments</span>
        </div>
      </div>
      <div class="qz-stat-card">
        <div class="stat-icon stat-green"><i class="fa fa-paper-plane-o"></i></div>
        <div class="stat-meta">
          <strong><?php echo $totalSubmissions; ?></strong>
          <span>Submissions Received</span>
        </div>
      </div>
      <div class="qz-stat-card">
        <div class="stat-icon stat-blue"><i class="fa fa-graduation-cap"></i></div>
        <div class="stat-meta">
          <strong><?php echo count($classes); ?></strong>
          <span>Active Classes</span>
        </div>
      </div>
      <div class="qz-stat-card">
        <div class="stat-icon stat-amber"><i class="fa fa-pie-chart"></i></div>
        <div class="stat-meta">
          <strong><?php echo $overallAvgPct; ?>%</strong>
          <span>Overall Class Avg Grade</span>
        </div>
      </div>
    </div>

    <!-- Controls / Filters -->
    <div class="qz-controls">
      <div class="qz-filter-group">
        <select class="qz-select" onchange="applyFilters()" id="filterClass">
          <option value="0">All Classes</option>
          <?php foreach($classes as $c): ?>
            <option value="<?php echo $c['id']; ?>" <?php echo $c['id'] === $classFilter ? 'selected' : ''; ?>>
              <?php echo htmlspecialchars($c['class_name'].' ('.$c['subject'].')'); ?>
            </option>
          <?php endforeach; ?>
        </select>

        <select class="qz-select" onchange="applyFilters()" id="filterTerm">
          <option value="">All Terms</option>
          <option value="midterm" <?php echo $termFilter === 'midterm' ? 'selected' : ''; ?>>Midterm</option>
          <option value="final" <?php echo $termFilter === 'final' ? 'selected' : ''; ?>>Final</option>
        </select>
      </div>

      <div class="qz-search-box">
        <i class="fa fa-search"></i>
        <input type="text" class="qz-search-input" id="searchAssignment" placeholder="Search assignment title..." onkeyup="filterBySearch()">
      </div>
    </div>

    <!-- Assignments Grid -->
    <div class="qz-grid" id="assignmentsGrid">
      <?php if(empty($assignments)): ?>
        <div class="qz-empty">
          <i class="fa fa-folder-open-o"></i>
          <h4>No Assignments Found</h4>
          <p>You haven't created any assignments for the selected filters yet.</p>
          <button class="btn-create-quiz" onclick="openCreateAssignmentModal()"><i class="fa fa-plus"></i> Create Assignment Now</button>
        </div>
      <?php else: ?>
        <?php foreach($assignments as $a):
          $avgGrade = $a['avg_grade_pct'] !== null ? round(floatval($a['avg_grade_pct']), 1).'%' : 'N/A';
          $termClass = 'qz-term-'.$a['term'];
          $dueDateFormatted = !empty($a['due_date']) ? date('M d, Y g:i A', strtotime($a['due_date'])) : 'No due date';
        ?>
          <div class="qz-card" data-title="<?php echo htmlspecialchars(strtolower($a['title'])); ?>">
            <div class="qz-card-head">
              <div class="qz-badge-row">
                <span class="qz-class-tag"><i class="fa fa-book"></i> <?php echo htmlspecialchars($a['class_name']); ?></span>
                <span class="qz-term-badge <?php echo $termClass; ?>"><?php echo strtoupper($a['term']); ?></span>
              </div>
              <h4 class="qz-card-title"><?php echo htmlspecialchars($a['title']); ?></h4>
              <p class="qz-card-desc"><?php echo htmlspecialchars($a['instructions'] ?: 'No instructions provided.'); ?></p>
            </div>

            <div class="qz-card-body">
              <div class="qz-meta-item">
                <i class="fa fa-tasks"></i>
                <span>Max: <strong><?php echo $a['points']; ?></strong> Pts</span>
              </div>
              <div class="qz-meta-item">
                <i class="fa fa-calendar"></i>
                <span>Due: <strong><?php echo $dueDateFormatted; ?></strong></span>
              </div>
              <div class="qz-meta-item">
                <i class="fa fa-paper-plane-o"></i>
                <span>Submitted: <strong><?php echo $a['submission_count']; ?></strong></span>
              </div>
              <div class="qz-meta-item">
                <i class="fa fa-bar-chart"></i>
                <span>Avg Grade: <strong><?php echo $avgGrade; ?></strong></span>
              </div>
            </div>

            <div class="qz-card-foot">
              <span style="font-size:11px; font-weight:600; color:#10b981;"><i class="fa fa-check-circle"></i> Active</span>

              <div class="qz-actions">
                <button class="qz-act-btn" title="View Submissions & Grade" onclick="viewSubmissions(<?php echo $a['id']; ?>, '<?php echo addslashes($a['title']); ?>')">
                  <i class="fa fa-eye" style="color:#0284c7;"></i>
                </button>
                <button class="qz-act-btn btn-danger" title="Delete Assignment" onclick="deleteAssignment(<?php echo $a['id']; ?>)">
                  <i class="fa fa-trash-o"></i>
                </button>
              </div>
            </div>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>

  </div>
  <footer class="td-footer">CenLearn &mdash; Powered by TechnoPal</footer>
</div>

<!-- ── Create Assignment Modal ── -->
<div class="modal fade" id="createAssignmentModal" tabindex="-1" role="dialog">
  <div class="modal-dialog modal-md" role="document">
    <div class="modal-content" style="border-radius:16px; border:none; overflow:hidden;">
      <div class="modal-header" style="background:linear-gradient(135deg,#10b981,#059669); color:#fff; padding:18px 22px;">
        <h5 class="modal-title" style="font-weight:700; color:#fff; display:flex; align-items:center; gap:8px;"><i class="fa fa-plus-circle"></i> Create New Assignment</h5>
        <button type="button" class="close" data-dismiss="modal" style="color:#fff; opacity:.8;">&times;</button>
      </div>
      <div class="modal-body" style="padding:22px 24px;">
        <form id="createAssignmentForm" onsubmit="event.preventDefault(); submitCreateAssignment();">
          <div class="form-group mb-3">
            <label style="font-weight:600; font-size:13px;">Course / Program</label>
            <select class="form-control-custom" id="asProgramCode" onchange="filterAssignmentClassesByProgram()">
              <option value="">— All Courses / Programs —</option>
              <option value="IS">IS</option>
              <option value="CRIM">CRIM</option>
              <option value="ARTS">ARTS (BSOA, AB)</option>
              <option value="EDUCATION">EDUCATION (BEED, BSED, BPED)</option>
            </select>
          </div>

          <div class="form-group mb-3">
            <label style="font-weight:600; font-size:13px;">Target Class <span class="text-danger">*</span></label>
            <select class="form-control-custom" id="asClassId" required>
              <option value="">— Select Target Class —</option>
              <?php foreach($classes as $c): ?>
                <option value="<?php echo $c['id']; ?>" data-prog="<?php echo htmlspecialchars($c['program_code'] ?? ''); ?>"><?php echo htmlspecialchars($c['class_name'].' ('.$c['subject'].')'); ?></option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="form-group mb-3">
            <label style="font-weight:600; font-size:13px;">Assignment Title <span class="text-danger">*</span></label>
            <input type="text" class="form-control-custom" id="asTitle" placeholder="e.g. Research Proposal, Lab Report 1" required>
          </div>

          <div class="form-group mb-3">
            <label style="font-weight:600; font-size:13px;">Instructions / Directions</label>
            <textarea class="form-control-custom" id="asInstructions" rows="3" placeholder="Enter assignment instructions for students..."></textarea>
          </div>

          <div class="row">
            <div class="col-md-4 form-group mb-3">
              <label style="font-weight:600; font-size:13px;">Max Points <span class="text-danger">*</span></label>
              <input type="number" class="form-control-custom" id="asPoints" value="100" min="1" required>
            </div>
            <div class="col-md-4 form-group mb-3">
              <label style="font-weight:600; font-size:13px;">Grading Term <span class="text-danger">*</span></label>
              <select class="form-control-custom" id="asTerm" required>
                <option value="midterm">Midterm</option>
                <option value="final">Final</option>
                <option value="none">None (Practice)</option>
              </select>
            </div>
            <div class="col-md-4 form-group mb-3">
              <label style="font-weight:600; font-size:13px;">Due Date & Time</label>
              <input type="datetime-local" class="form-control-custom" id="asDueDate">
            </div>
          </div>
        </form>
      </div>
      <div class="modal-footer" style="background:#f8fafc; border-top:1px solid #e2e8f0;">
        <button type="button" class="btn btn-default" data-dismiss="modal">Cancel</button>
        <button type="button" class="btn btn-primary" id="btnSaveAssignment" onclick="submitCreateAssignment()" style="background:linear-gradient(135deg,#10b981,#059669); border:none; padding:8px 20px; font-weight:600;"><i class="fa fa-save"></i> Save Assignment</button>
      </div>
    </div>
  </div>
</div>

<!-- ── View Submissions & Grade Modal ── -->
<div class="modal fade" id="submissionsModal" tabindex="-1" role="dialog">
  <div class="modal-dialog modal-lg" role="document">
    <div class="modal-content" style="border-radius:16px; border:none; overflow:hidden;">
      <div class="modal-header" style="background:#0f172a; color:#fff; padding:18px 22px;">
        <h5 class="modal-title" style="font-weight:700; color:#fff; display:flex; align-items:center; gap:8px;"><i class="fa fa-paper-plane"></i> Submissions & Grading: <span id="subModalTitle"></span></h5>
        <button type="button" class="close" data-dismiss="modal" style="color:#fff; opacity:.8;">&times;</button>
      </div>
      <div class="modal-body" style="padding:20px 24px; max-height:70vh; overflow-y:auto;">
        <div id="submissionsLoading" class="text-center py-4" style="display:none;">
          <i class="fa fa-spinner fa-spin fa-2x text-primary"></i>
          <p class="mt-2 text-muted">Loading student submissions...</p>
        </div>
        <div id="submissionsContainer"></div>
      </div>
      <div class="modal-footer" style="background:#f8fafc; border-top:1px solid #e2e8f0;">
        <button type="button" class="btn btn-default" data-dismiss="modal">Close</button>
      </div>
    </div>
  </div>
</div>

<script src="../bower_components/jquery/dist/jquery.min.js"></script>
<script src="../bower_components/bootstrap/dist/js/bootstrap.min.js"></script>
<script>
function toggleSidebar() {
  document.getElementById('sidebar').classList.toggle('open');
}

function applyFilters() {
  var classId = $('#filterClass').val();
  var term    = $('#filterTerm').val();
  var url = 'assignments.php?class_id=' + classId + '&term=' + term;
  window.location.href = url;
}

function filterBySearch() {
  var q = $('#searchAssignment').val().toLowerCase();
  $('.qz-card').each(function(){
    var title = $(this).data('title');
    if(title.indexOf(q) !== -1){
      $(this).show();
    } else {
      $(this).hide();
    }
  });
}

function filterAssignmentClassesByProgram() {
  var prog = $('#asProgramCode').val();
  $('#asClassId option').each(function(){
    var optProg = $(this).data('prog');
    if(!prog || !optProg || optProg === prog || $(this).val() === '') {
      $(this).show();
    } else {
      $(this).hide();
    }
  });
  $('#asClassId').val('');
}

function openCreateAssignmentModal() {
  $('#createAssignmentForm')[0].reset();
  filterAssignmentClassesByProgram();
  $('#createAssignmentModal').modal('show');
}

function submitCreateAssignment() {
  var class_id = $('#asClassId').val();
  var title = $('#asTitle').val().trim();
  var instructions = $('#asInstructions').val().trim();
  var points = $('#asPoints').val();
  var term = $('#asTerm').val();
  var due_date = $('#asDueDate').val();

  if(!class_id) { alert('Please select a target class.'); return; }
  if(!title) { alert('Please enter an assignment title.'); return; }

  $('#btnSaveAssignment').prop('disabled', true).html('<i class="fa fa-spinner fa-spin"></i> Saving...');

  $.post('../shared/assignment_handler.php', {
    action: 'create',
    class_id: class_id,
    title: title,
    instructions: instructions,
    points: points,
    term: term,
    due_date: due_date
  }, function(res){
    $('#btnSaveAssignment').prop('disabled', false).html('<i class="fa fa-save"></i> Save Assignment');
    if(res.success){
      alert('Assignment created successfully!');
      location.reload();
    } else {
      alert(res.msg || 'Error creating assignment.');
    }
  }, 'json').fail(function(xhr, status, error){
    $('#btnSaveAssignment').prop('disabled', false).html('<i class="fa fa-save"></i> Save Assignment');
    console.error('Create assignment failed:', xhr.responseText);
    var msg = 'Failed to create assignment.';
    try {
      var json = JSON.parse(xhr.responseText);
      if(json && json.msg) msg = json.msg;
    } catch(e) {
      if(xhr.responseText) msg += '\nServer response: ' + xhr.responseText.substring(0, 150);
    }
    alert(msg);
  });
}

function deleteAssignment(id) {
  if(!confirm('Are you sure you want to delete this assignment and all its student submissions?')) return;
  $.post('../shared/assignment_handler.php', { action: 'delete', id: id }, function(res){
    if(res.success){
      location.reload();
    } else {
      alert(res.msg || 'Error deleting assignment.');
    }
  }, 'json');
}

function viewSubmissions(assignmentId, title) {
  $('#subModalTitle').text(title);
  $('#submissionsContainer').empty();
  $('#submissionsLoading').show();
  $('#submissionsModal').modal('show');

  $.get('../shared/assignment_handler.php', { action: 'get_submissions', assignment_id: assignmentId }, function(res){
    $('#submissionsLoading').hide();
    if(res.success) {
      renderSubmissionsList(res.submissions);
    } else {
      $('#submissionsContainer').html('<div class="alert alert-danger">'+(res.msg||'Failed to load submissions.')+'</div>');
    }
  }, 'json');
}

function renderSubmissionsList(subs) {
  var container = $('#submissionsContainer');
  container.empty();

  if(!subs || subs.length === 0) {
    container.html('<div class="text-center py-4 text-muted"><i class="fa fa-folder-open-o fa-2x mb-2"></i><p>No student submissions received yet.</p></div>');
    return;
  }

  var html = '<table class="table table-hover align-middle" style="font-size:13px;">';
  html += '<thead><tr style="background:#f8fafc;"><th>Student</th><th>Submission Date</th><th>File</th><th>Remarks</th><th style="width:140px;">Grade</th></tr></thead><tbody>';

  subs.forEach(function(s){
    var studentName = s.first_name + ' ' + s.last_name + ' (' + s.student_code + ')';
    var fileLink = s.file_name ? '<a href="../uploads/submissions/'+s.file_name+'" target="_blank" class="btn btn-xs btn-outline-info"><i class="fa fa-download"></i> '+ (s.original_name || 'View File') +'</a>' : '<span class="text-muted">No File</span>';
    var gradeVal = s.grade !== null ? s.grade : '';

    html += '<tr>';
    html += '<td><strong>' + escapeHtml(studentName) + '</strong><br><small class="text-muted">' + (s.program_code || '') + ' ' + (s.section || '') + '</small></td>';
    html += '<td>' + s.submitted_at + '</td>';
    html += '<td>' + fileLink + '</td>';
    html += '<td><small class="text-muted">' + (s.remarks ? escapeHtml(s.remarks) : 'None') + '</small></td>';
    html += '<td>';
    html += '<div class="input-group input-group-sm">';
    html += '<input type="number" step="0.5" class="form-control" id="grade_input_' + s.id + '" value="' + gradeVal + '" placeholder="Score">';
    html += '<span class="input-group-btn">';
    html += '<button class="btn btn-success" type="button" onclick="saveGrade(' + s.id + ')"><i class="fa fa-check"></i></button>';
    html += '</span>';
    html += '</div>';
    html += '</td>';
    html += '</tr>';
  });

  html += '</tbody></table>';
  container.html(html);
}

function saveGrade(subId) {
  var gradeVal = $('#grade_input_' + subId).val();
  if(gradeVal === '') { alert('Please enter a grade score.'); return; }

  $.post('../shared/assignment_handler.php', { action: 'grade', sub_id: subId, grade: gradeVal }, function(res){
    if(res.success){
      alert('Grade saved successfully!');
    } else {
      alert(res.msg || 'Failed to save grade.');
    }
  }, 'json');
}

function escapeHtml(text) {
  if (!text) return '';
  return text.replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;").replace(/'/g, "&#039;");
}
</script>
</body>
</html>
