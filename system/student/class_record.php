<?php
include_once __DIR__ . '/../includes/session.php';
include_once __DIR__ . '/../includes/conn.php';
require_once __DIR__ . '/../shared/grading_engine.php';


if(strtoupper($user['user_group']) !== 'STUDENT'){
    header('Location: ' . cenlearn_base_url() . '/dashboard'); exit;
}

$class_id = intval($_GET['id'] ?? 0);
$uc = $conn->real_escape_string($user['user_code']);
if(!$class_id){ header('Location: ' . cenlearn_base_url() . '/classes'); exit; }

// Validate enrollment
$memQ = $conn->query("SELECT 1 FROM class_members WHERE class_id=$class_id AND user_code='$uc'");
if($memQ->num_rows === 0){ die('Access denied.'); }

// Fetch class
$cq = $conn->query("SELECT c.*, u.first_name AS tf, u.last_name AS tl FROM classes c LEFT JOIN users u ON UPPER(TRIM(c.teacher_code)) = UPPER(TRIM(u.user_code)) WHERE c.id=$class_id");
if($cq->num_rows === 0){ die('Class not found.'); }
$class = $cq->fetch_assoc();
$teacherName = trim($class['tf'].' '.$class['tl']);

$reqTerm = isset($_GET['term']) ? trim((string)$_GET['term']) : '';
if (in_array($reqTerm, ['midterm', 'final', 'general'], true)) {
    $term = $reqTerm;
} else {
    $term = function_exists('cenlearn_get_class_term')
        ? cenlearn_get_class_term($conn, $class_id)
        : 'midterm';
}

// Load weights
$wq = $conn->query("SELECT * FROM class_record_weights WHERE class_id=$class_id");
$weights = $wq->num_rows > 0 ? array_merge(GradingEngine::DEFAULT_WEIGHTS, $wq->fetch_assoc()) : GradingEngine::DEFAULT_WEIGHTS;
if(!isset($weights['extra_weights'])) $weights['extra_weights'] = '[]';
$extraWeightsList = json_decode($weights['extra_weights'] ?? '[]', true) ?: [];

// Load columns & scores for both terms
$allColsQ = $conn->query("SELECT * FROM class_record_columns WHERE class_id=$class_id ORDER BY component,sort_order,id");
$allColumns = [];
while($r = $allColsQ->fetch_assoc()) $allColumns[] = $r;

// Separate columns by term
$midtermCols = array_filter($allColumns, fn($c) => $c['term'] === 'midterm');
$finalCols = array_filter($allColumns, fn($c) => $c['term'] === 'final');
$columns = $term === 'midterm' ? $midtermCols : $finalCols;

$scoresQ = $conn->query("SELECT * FROM class_record_scores WHERE class_id=$class_id AND student_code='$uc'");
$scores = [];
$myScores = [];
while($r = $scoresQ->fetch_assoc()) {
    $scores[$r['column_id']][$r['student_code']] = $r['score'];
    $myScores[$r['column_id']] = $r['score'];
}

// Organize columns by component for current term
$colsByComp = ['written'=>[],'performance'=>[],'exam'=>[],'deportment'=>[],'attendance'=>[]];
foreach($columns as $col) {
    if($col['component'] === 'deportment') {
        $colsByComp['deportment'][] = $col;
    } elseif(!empty($col['session_id']) || $col['component'] === 'attendance') {
        $colsByComp['attendance'][] = $col;
    } else {
        $compKey = $col['component'];
        if(!isset($colsByComp[$compKey])) $colsByComp[$compKey] = [];
        $colsByComp[$compKey][] = $col;
    }
}

// Organize columns by component for both terms
$midtermColsByComp = ['written'=>[],'performance'=>[],'exam'=>[],'deportment'=>[],'attendance'=>[]];
foreach($midtermCols as $col) {
    if($col['component'] === 'deportment') {
        $midtermColsByComp['deportment'][] = $col;
    } elseif(!empty($col['session_id']) || $col['component'] === 'attendance') {
        $midtermColsByComp['attendance'][] = $col;
    } else {
        $compKey = $col['component'];
        if(!isset($midtermColsByComp[$compKey])) $midtermColsByComp[$compKey] = [];
        $midtermColsByComp[$compKey][] = $col;
    }
}

// Organize columns by component for both terms
$finalColsByComp = ['written'=>[],'performance'=>[],'exam'=>[],'deportment'=>[],'attendance'=>[]];
foreach($finalCols as $col) {
    if($col['component'] === 'deportment') {
        $finalColsByComp['deportment'][] = $col;
    } elseif(!empty($col['session_id']) || $col['component'] === 'attendance') {
        $finalColsByComp['attendance'][] = $col;
    } else {
        $compKey = $col['component'];
        if(!isset($finalColsByComp[$compKey])) $finalColsByComp[$compKey] = [];
        $finalColsByComp[$compKey][] = $col;
    }
}

// Compute grades
function computeStudentGrade($studentCode, $colsByComp, $scores, $weights) {
    return GradingEngine::computeStudentGrade($studentCode, $colsByComp, $scores, $weights);
}

$myGrade = computeStudentGrade($uc, $colsByComp, $scores, $weights);
$myMidtermGrade = computeStudentGrade($uc, $midtermColsByComp, $scores, $weights);
$myFinalGrade = computeStudentGrade($uc, $finalColsByComp, $scores, $weights);

$midPct = floatval($weights['midterm_weight'] ?? 40) / 100;
$finPct = floatval($weights['final_weight'] ?? 60) / 100;

// Calculate overall grade using custom term weights
$midVal = $myMidtermGrade['final'];
$finVal = $myFinalGrade['final'];

if ($midVal !== null && $finVal !== null) {
    $myOverallGrade = round(($midVal * $midPct) + ($finVal * $finPct), 2);
} elseif ($midVal !== null) {
    $myOverallGrade = $midVal;
} elseif ($finVal !== null) {
    $myOverallGrade = $finVal;
} else {
    $myOverallGrade = null;
}

// Fetch published term grade if any
$pubQ = $conn->query("SELECT * FROM published_grades WHERE class_id=$class_id AND term='$term' AND student_code='$uc'");
$publishedGrade = $pubQ->num_rows > 0 ? $pubQ->fetch_assoc() : null;

$allPubQ = $conn->query("SELECT * FROM published_grades WHERE class_id=$class_id AND student_code='$uc'");
$pubMidterm = null;
$pubFinal = null;
if ($allPubQ) {
    while($pr = $allPubQ->fetch_assoc()) {
        if ($pr['term'] === 'midterm') $pubMidterm = $pr;
        if ($pr['term'] === 'final') $pubFinal = $pr;
    }
}

$officialOverallGrade = null;
if ($pubMidterm !== null && $pubFinal !== null) {
    $officialOverallGrade = round((floatval($pubMidterm['grade']) * $midPct) + (floatval($pubFinal['grade']) * $finPct), 2);
} elseif ($pubFinal !== null) {
    $officialOverallGrade = floatval($pubFinal['grade']);
}

if ($term === 'general') {
    if ($officialOverallGrade !== null) {
        $publishedGrade = [
            'grade' => $officialOverallGrade,
            'term' => 'General / Overall',
            'remarks' => $officialOverallGrade >= 75 ? 'Passed' : 'Failed',
            'transmuted' => transmuteGrade($officialOverallGrade),
            'published_at' => $pubFinal['published_at'] ?? ($pubMidterm['published_at'] ?? date('Y-m-d H:i:s'))
        ];
    } elseif ($pubMidterm !== null) {
        $publishedGrade = [
            'grade' => floatval($pubMidterm['grade']),
            'term' => 'Midterm (Interim)',
            'remarks' => $pubMidterm['remarks'] ?? 'In Progress',
            'transmuted' => $pubMidterm['transmuted'],
            'published_at' => $pubMidterm['published_at']
        ];
    }
}

$isTermPublished = ($term === 'general') ? ($publishedGrade !== null) : (($term === 'midterm') ? ($pubMidterm !== null) : ($pubFinal !== null));

// Helper transmutation
function transmuteGrade($grade) {
    if($grade === null) return '—';
    $r = round(floatval($grade));
    if($r >= 98) return '1.00'; if($r >= 95) return '1.25'; if($r >= 92) return '1.50';
    if($r >= 89) return '1.75'; if($r >= 86) return '2.00'; if($r >= 83) return '2.25';
    if($r >= 80) return '2.50'; if($r >= 77) return '2.75'; if($r >= 75) return '3.00';
    return '5.00';
}

// Unified attendance sessions log
$attLogs = [];
foreach(($colsByComp['attendance'] ?? []) as $col) {
    $colId = (int)$col['id'];
    $title = trim($col['title'] ?? 'Attendance Session');
    $max = floatval($col['max_score'] ?: 2.00);
    $sc = $myScores[$colId] ?? null;
    $scVal = ($sc !== null && $sc !== '') ? floatval($sc) : null;
    
    $sessDate = !empty($col['created_at']) ? date('M d, Y', strtotime($col['created_at'])) : '—';
    $statusText = 'Unrecorded';
    $statusClass = 'badge-pending';
    $pointsText = '—';
    
    if ($scVal !== null) {
        $pointsText = $scVal . ' / ' . $max . ' pts';
        if ($scVal >= 1.5) {
            $statusText = 'Present (2 pts)';
            $statusClass = 'badge-pass';
        } elseif ($scVal >= 0.5) {
            $statusText = 'Late (1 pt)';
            $statusClass = 'badge-pending';
        } else {
            $statusText = 'Absent (0 pts)';
            $statusClass = 'badge-fail';
        }
    }
    
    $attLogs[] = [
        'title' => $title,
        'date' => $sessDate,
        'status_text' => $statusText,
        'status_class' => $statusClass,
        'points' => $pointsText
    ];
}
$attPct = $myGrade['components']['attendance'] ?? null;

$initials = strtoupper(substr($user['first_name'],0,1).substr($user['last_name'],0,1));

?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>CenLearn — Bago City College</title>
  <link rel="icon" type="image/png" sizes="32x32" href="<?php echo cenlearn_base_url(); ?>/dist/img/favicon-32x32.png">
  <link rel="icon" type="image/png" sizes="16x16" href="<?php echo cenlearn_base_url(); ?>/dist/img/favicon-16x16.png">
  <link rel="shortcut icon" href="<?php echo cenlearn_base_url(); ?>/dist/img/favicon.ico">
  <link rel="apple-touch-icon" href="<?php echo cenlearn_base_url(); ?>/dist/img/favicon.png">
  <link rel="stylesheet" href="bower_components/bootstrap/dist/css/bootstrap.min.css">
  <link rel="stylesheet" href="bower_components/font-awesome/css/font-awesome.min.css">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="dist/css/cenlearn.css?v=3.0">
  <style>
    *{box-sizing:border-box;}
    body{font-family:'Inter',sans-serif;background:#f0f4f8;margin:0;color:#1e293b;}

    /* ── Sidebar ── */
    .s-sidebar{position:fixed;top:0;left:0;width:260px;height:100vh;background:linear-gradient(180deg,#0c1a2e 0%,#0f2d4a 55%,#0f5f80 100%);display:flex;flex-direction:column;z-index:200;transition:transform .3s;}
    .sb-brand{padding:26px 22px 18px;border-bottom:1px solid rgba(255,255,255,.08);}
    .sb-logo{width:40px;height:40px;border-radius:10px;background:linear-gradient(135deg,#1792bb,#0f5f80);display:inline-flex;align-items:center;justify-content:center;margin-bottom:10px;box-shadow:0 4px 12px rgba(23,146,187,.4);}
    .sb-logo i{color:#fff;font-size:17px;}
    .sb-brand h2{color:#fff;font-size:19px;font-weight:800;margin:0;}
    .sb-brand h2 span{color:#38bdf8;}
    .sb-brand p{color:rgba(255,255,255,.35);font-size:10px;margin:2px 0 0;}
    .sb-nav{flex:1;padding:14px 0;overflow-y:auto;}
    .sb-section{padding:8px 22px 4px;font-size:9px;font-weight:700;color:rgba(255,255,255,.25);letter-spacing:1.4px;text-transform:uppercase;}
    .sb-nav ul{list-style:none;margin:0;padding:0;}
    .sb-nav li a{display:flex;align-items:center;gap:11px;padding:10px 22px;color:rgba(255,255,255,.6);text-decoration:none;font-size:13px;font-weight:500;transition:all .2s;border-left:3px solid transparent;}
    .sb-nav li a:hover{background:rgba(255,255,255,.07);color:#fff;}
    .sb-nav li.active a{background:rgba(56,189,248,.12);color:#fff;border-left-color:#38bdf8;}
    .sb-nav li a i{width:17px;text-align:center;font-size:14px;}

    /* ── Main Layout ── */
    .sd-main{margin-left:260px;min-height:100vh;display:flex;flex-direction:column;}
    .sd-topbar{background:#fff;padding:0 28px;height:60px;display:flex;align-items:center;justify-content:space-between;border-bottom:1px solid #e2e8f0;position:sticky;top:0;z-index:50;box-shadow:0 1px 4px rgba(0,0,0,.04);}
    .sd-topbar-title h3{font-size:16px;font-weight:700;color:#0f172a;margin:0;}
    .sd-topbar-title p{font-size:12px;color:#64748b;margin:0;}
    .sd-content{padding:24px 28px 40px;flex:1;}

    /* ── Hero Card ── */
    .record-hero{background:linear-gradient(135deg,#0c1a2e 0%,#0f2d4a 60%,#0f5f80 100%);border-radius:20px;padding:28px 32px;color:#fff;margin-bottom:24px;position:relative;overflow:hidden;box-shadow:0 10px 25px rgba(12,26,46,0.15);}
    .record-hero::before{content:'';position:absolute;top:-40px;right:-40px;width:200px;height:200px;border-radius:50%;background:rgba(255,255,255,.04);pointer-events:none;}
    .record-hero-inner{position:relative;z-index:1;display:flex;align-items:center;justify-content:space-between;gap:20px;flex-wrap:wrap;}
    .record-hero h2{font-size:22px;font-weight:800;margin:0 0 6px;}
    .record-hero p{color:rgba(255,255,255,.7);font-size:13px;margin:0;}

    /* ── KPIs ── */
    .kpi-row{display:grid;grid-template-columns:repeat(4,1fr);gap:16px;margin-bottom:24px;}
    .kpi-card{background:#fff;border:1px solid #e2e8f0;border-radius:16px;padding:16px 20px;text-align:center;box-shadow:0 2px 8px rgba(0,0,0,.02);transition:transform .15s;}
    .kpi-card:hover{transform:translateY(-2px);}
    .kpi-card strong{display:block;font-size:26px;font-weight:800;line-height:1.1;margin-bottom:4px;}
    .kpi-card span{font-size:11px;color:#64748b;font-weight:600;text-transform:uppercase;letter-spacing:.5px;}

    /* ── Tab Switcher ── */
    .tab-bar{display:flex;gap:4px;background:#fff;border:1px solid #e2e8f0;border-radius:14px;padding:5px;margin-bottom:20px;overflow-x:auto;}
    .tab-btn{display:inline-flex;align-items:center;gap:8px;padding:9px 18px;border:none;background:transparent;border-radius:10px;font-size:13px;font-weight:600;color:#64748b;cursor:pointer;font-family:'Inter',sans-serif;transition:all .15s;white-space:nowrap;text-decoration:none !important;}
    .tab-btn:hover{background:#f1f5f9;color:#0f172a;}
    .tab-btn.active{background:linear-gradient(135deg,#1792bb,#0f5f80);color:#fff;box-shadow:0 4px 12px rgba(23,146,187,.25);}
    .tab-panel{display:none;}
    .tab-panel.active{display:block;}

    /* ── Cards & Lists ── */
    .record-card{background:#fff;border-radius:16px;border:1px solid #e2e8f0;padding:24px;box-shadow:0 1px 4px rgba(0,0,0,.03);margin-bottom:20px;}
    .record-card-title{font-size:14px;font-weight:700;color:#0f172a;margin:0 0 16px;display:flex;align-items:center;gap:8px;border-bottom:1px solid #f1f5f9;padding-bottom:12px;}
    
    /* ── Table style ── */
    .custom-table{width:100%;border-collapse:collapse;font-size:13px;}
    .custom-table th,.custom-table td{padding:10px 12px;text-align:left;border-bottom:1px solid #e2e8f0;}
    .custom-table th{background:#f8fafc;color:#64748b;font-weight:700;text-transform:uppercase;font-size:11px;letter-spacing:0.5px;}
    .custom-table tr:hover td{background:#f8fafc;}

    /* Badges */
    .term-badge{font-size:11px;font-weight:700;padding:4px 10px;border-radius:6px;text-transform:uppercase;display:inline-block;}
    .status-badge{font-size:11px;font-weight:700;padding:3px 8px;border-radius:5px;display:inline-flex;align-items:center;gap:4px;}
    .badge-pass{background:#dcfce7;color:#166534;}
    .badge-fail{background:#fee2e2;color:#991b1b;}
    .badge-pending{background:#fef3c7;color:#92400e;}

    /* Progress bar */
    .grade-bar-wrap{background:#f1f5f9;border-radius:99px;height:8px;width:100%;overflow:hidden;margin-top:4px;}
    .grade-bar{height:100%;border-radius:99px;transition:width 0.4s ease-out;}

    @media (max-width: 768px) {
      .sd-main{margin-left:0;}
      .sd-content{padding:16px 14px;}
      .kpi-row{grid-template-columns:repeat(2,1fr);gap:10px;}
    }
  </style>
</head>
<body>
<div class="cl-sidebar-overlay" id="sidebarOverlay" onclick="closeSidebar()"></div>

<aside class="s-sidebar" id="sidebar">
  <div class="sb-brand">
    <div class="sb-logo" style="background:transparent;box-shadow:none;"><img src="<?php echo cenlearn_base_url(); ?>/dist/img/cenlearn_logo.png" alt="CenLearn Logo" style="width:100%;height:100%;object-fit:contain;border-radius:50%;display:block;"></div>
    <h2>Cen<span>Learn</span></h2>
    <p>Learning Management System</p>
  </div>
  <nav class="sb-nav">
    <div class="sb-section">Student Menu</div>
    <ul>
      <li><a href="dashboard"><i class="fa fa-th-large"></i> Dashboard</a></li>
      <li class="active"><a href="classes"><i class="fa fa-book"></i> My Classes</a></li>
      <li><a href="meeting_room"><i class="fa fa-video-camera"></i> Meeting Room</a></li>
      <li><a href="quizzes"><i class="fa fa-question-circle"></i> My Quizzes</a></li>
      <li><a href="study_plan_history"><i class="fa fa-history"></i> Study Plan History</a></li>
      <li><a href="grades"><i class="fa fa-bar-chart"></i> Grades</a></li>
    </ul>
  </nav>
  <div class="sb-footer">
    <div class="sb-user">
      <div class="sb-av"><?php echo $initials; ?></div>
      <div class="sb-meta">
        <strong><?php echo htmlspecialchars($user['first_name'].' '.$user['last_name']); ?></strong>
        <span>Student</span>
      </div>
    </div>
    <a href="logout" class="sb-out" title="Sign Out"><i class="fa fa-sign-out"></i></a>
  </div>
</aside>

<div class="sd-main">
  <header class="sd-topbar">
    <div style="display:flex;align-items:center;gap:12px;">
      <button class="cl-hamburger" onclick="openSidebar()" aria-label="Menu"><i class="fa fa-bars"></i></button>
      <a href="classes" class="btn-primary-sm" style="background:#fff;color:#475569;border:1.5px solid #e2e8f0;display:inline-flex;align-items:center;gap:6px;padding:7px 13px;border-radius:9px;font-size:12px;font-weight:700;text-decoration:none;white-space:nowrap;flex-shrink:0;">
        <i class="fa fa-arrow-left"></i> Back to Classes
      </a>
      <div class="sd-topbar-title">
        <h3>My Grades</h3>
        <p><?php echo htmlspecialchars($class['class_name']); ?> &bull; Prof. <?php echo htmlspecialchars($teacherName); ?></p>
      </div>
    </div>
  </header>

  <div class="sd-content">

    <!-- Record Hero Banner -->
    <div class="record-hero">
      <div class="record-hero-inner">
        <div>
          <h2><?php echo htmlspecialchars($class['class_name']); ?> Grades</h2>
          <p><?php echo htmlspecialchars($class['subject']?:'Detailed Grade Breakdown & Attendance Record'); ?></p>
        </div>
        <!-- Term selector sliding tabs -->
        <div style="display:flex;gap:4px;background:rgba(255,255,255,0.12);border:1px solid rgba(255,255,255,0.15);border-radius:12px;padding:4px;">
          <a href="?id=<?php echo $class_id; ?>&term=midterm" class="btn btn-sm <?php echo $term==='midterm'?'btn-primary':''; ?>" style="<?php echo $term==='midterm'?'background:#10b981;border:none;box-shadow:0 2px 6px rgba(16,185,129,0.3);':'color:#fff;'; ?> font-weight:700; border-radius:8px; font-size:11px; padding:6px 14px;"><i class="fa fa-clock-o"></i> Midterm Grade</a>
          <a href="?id=<?php echo $class_id; ?>&term=final" class="btn btn-sm <?php echo $term==='final'?'btn-primary':''; ?>" style="<?php echo $term==='final'?'background:#10b981;border:none;box-shadow:0 2px 6px rgba(16,185,129,0.3);':'color:#fff;'; ?> font-weight:700; border-radius:8px; font-size:11px; padding:6px 14px;"><i class="fa fa-clock-o"></i> Final Grade</a>
          <a href="?id=<?php echo $class_id; ?>&term=general" class="btn btn-sm <?php echo $term==='general'?'btn-primary':''; ?>" style="<?php echo $term==='general'?'background:#10b981;border:none;box-shadow:0 2px 6px rgba(16,185,129,0.3);':'color:#fff;'; ?> font-weight:700; border-radius:8px; font-size:11px; padding:6px 14px;"><i class="fa fa-graduation-cap"></i> General Grade</a>
        </div>
      </div>
    </div>

    <!-- KPIs Metric Cards -->
    <div class="kpi-row">
      <div class="kpi-card">
        <?php if($publishedGrade): ?>
          <strong style="color:#0f5f80;"><?php echo number_format($publishedGrade['grade'], 2); ?>%</strong>
          <span>Official <?php echo ($term === 'midterm') ? 'Midterm Grade' : (($term === 'final') ? 'Final Grade' : 'General Grade'); ?></span>
        <?php else: ?>
          <strong style="color:#f59e0b; font-size:16px;"><i class="fa fa-clock-o"></i> Pending</strong>
          <span><?php echo ($term === 'midterm') ? 'Midterm Grade' : (($term === 'final') ? 'Final Grade' : 'General Grade'); ?> (Awaiting Release)</span>
        <?php endif; ?>
      </div>
      <div class="kpi-card">
        <?php if($officialOverallGrade !== null): ?>
          <strong style="color:#92400e;"><?php echo number_format($officialOverallGrade, 2); ?>%</strong>
          <span>Overall General Grade</span>
        <?php else: ?>
          <strong style="color:#f59e0b; font-size:16px;"><i class="fa fa-clock-o"></i> Pending</strong>
          <span>Overall General Grade</span>
        <?php endif; ?>
      </div>
      <div class="kpi-card">
        <?php if($publishedGrade): ?>
          <strong style="color:#5b21b6;"><?php echo htmlspecialchars($publishedGrade['transmuted']); ?></strong>
          <span>Transmuted Grade</span>
        <?php else: ?>
          <strong style="color:#f59e0b; font-size:16px;"><i class="fa fa-clock-o"></i> Pending</strong>
          <span>Transmuted Grade</span>
        <?php endif; ?>
      </div>
      <div class="kpi-card">
        <strong style="color:#10b981;"><?php echo $attPct !== null ? $attPct.'%' : '—'; ?></strong>
        <span>Attendance Rate</span>
      </div>
    </div>

    <!-- Tab Switching Menu -->
    <div class="tab-bar">
      <button class="tab-btn active" onclick="switchTab('tab-summary',this)"><i class="fa fa-pie-chart"></i> Weighted Summary</button>
      <button class="tab-btn" onclick="switchTab('tab-written',this)"><i class="fa fa-pencil"></i> Quiz</button>
      <button class="tab-btn" onclick="switchTab('tab-performance',this)"><i class="fa fa-tasks"></i> Performance Task</button>
      <button class="tab-btn" onclick="switchTab('tab-exam',this)"><i class="fa fa-graduation-cap"></i> Exam</button>
      <button class="tab-btn" onclick="switchTab('tab-deportment',this)"><i class="fa fa-smile-o"></i> Deportment</button>
      <button class="tab-btn" onclick="switchTab('tab-attendance',this)"><i class="fa fa-calendar-check-o"></i> Attendance Log</button>
      <?php foreach($extraWeightsList as $ewIdx => $ew): 
        $cName = trim($ew['name'] ?? '');
        if($cName === '') continue;
        $cKey = strtolower(preg_replace('/[^a-zA-Z0-9_]/', '_', $cName));
      ?>
      <button class="tab-btn" onclick="switchTab('tab-custom-<?php echo $cKey; ?>',this)"><i class="fa fa-folder-open-o"></i> <?php echo htmlspecialchars($cName); ?></button>
      <?php endforeach; ?>
    </div>

    <!-- ===== TAB 1: SUMMARY ===== -->
    <div class="tab-panel active" id="tab-summary">
      <div class="row">
        <div class="col-md-7">
          <div class="record-card">
            <?php if(!$publishedGrade): ?>
            <div style="background:#fffbeb; border:1px solid #fde68a; border-left:4px solid #f59e0b; border-radius:10px; padding:14px 18px; margin-bottom:18px; display:flex; align-items:center; gap:12px;">
              <i class="fa fa-clock-o fa-2x" style="color:#f59e0b; flex-shrink:0;"></i>
              <div>
                <strong style="color:#92400e; font-size:13px; display:block;">Grades Pending Teacher Submission</strong>
                <span style="color:#b45309; font-size:12px;">Your instructor has not officially submitted or released grades for <strong><?php echo ucfirst($term); ?></strong> yet. Final evaluations and transmuted scores will appear here once sent by your teacher.</span>
              </div>
            </div>
            <?php endif; ?>
            <?php if($term === 'general'): ?>
            <!-- ================= GENERAL / OVERALL COMPARISON BREAKDOWN ================= -->
            <h4 class="record-card-title"><i class="fa fa-pie-chart" style="color:#1792bb;"></i> General Grade Component Breakdown (Midterm &amp; Final Overview)</h4>
            <div class="table-responsive">
              <table class="custom-table">
                <thead>
                  <tr>
                    <th style="min-width:140px;">Component Name</th>
                    <th style="width:70px;text-align:center;">Weight</th>
                    <th style="min-width:110px;text-align:center;">Midterm (<?php echo intval($weights['midterm_weight'] ?? 40); ?>%)</th>
                    <th style="min-width:110px;text-align:center;">Final (<?php echo intval($weights['final_weight'] ?? 60); ?>%)</th>
                    <th style="min-width:120px;text-align:center;background:#f0f9ff;color:#0369a1;">General Grade</th>
                  </tr>
                </thead>
                <tbody>
                  <?php
                  $componentsList = [
                      'performance' => ['label' => 'Performance Task', 'key' => 'performance', 'weight' => floatval($weights['performance_pct'] ?? 20)],
                      'exam'        => ['label' => 'Exam',             'key' => 'exam',        'weight' => floatval($weights['exam_pct'] ?? 40)],
                      'written'     => ['label' => 'Quiz',             'key' => 'written',     'weight' => floatval($weights['written_pct'] ?? 20)],
                      'deportment'  => ['label' => 'Deportment',       'key' => 'deportment',  'weight' => floatval($weights['deportment_pct'] ?? 10)],
                      'attendance'  => ['label' => 'Attendance',       'key' => 'attendance',  'weight' => floatval($weights['attendance_pct'] ?? 10)]
                  ];

                  $extraWeightsList = json_decode($weights['extra_weights'] ?? '[]', true) ?: [];
                  foreach ($extraWeightsList as $ew) {
                      $cName = trim($ew['name'] ?? '');
                      if ($cName === '') continue;
                      $cKey = strtolower(preg_replace('/[^a-zA-Z0-9_]/', '_', $cName));
                      $componentsList[$cKey] = [
                          'label'  => $cName,
                          'key'    => $cKey,
                          'weight' => floatval($ew['pct'] ?? 0)
                      ];
                  }

                  foreach($componentsList as $comp => $cInfo):
                    $label   = $cInfo['label'];
                    $weight  = $cInfo['weight'];
                    $compKey = $cInfo['key'];

                    $midTrans = $myMidtermGrade['transmuted'][$compKey] ?? ($myMidtermGrade['components'][$compKey] ?? null);
                    $finTrans = $myFinalGrade['transmuted'][$compKey] ?? ($myFinalGrade['components'][$compKey] ?? null);

                    $compGeneral = null;
                    if ($midTrans !== null && $finTrans !== null) {
                        $compGeneral = round(($midTrans * $midPct) + ($finTrans * $finPct), 2);
                    } elseif ($finTrans !== null) {
                        $compGeneral = $finTrans;
                    } elseif ($midTrans !== null) {
                        $compGeneral = $midTrans;
                    }
                  ?>
                  <tr>
                    <td><strong><?php echo htmlspecialchars($label); ?></strong></td>
                    <td style="text-align:center;font-weight:600;color:#475569;"><?php echo $weight; ?>%</td>
                    <td style="text-align:center;">
                      <?php if($pubMidterm): ?>
                        <span style="font-weight:700; color:<?php echo ($midTrans !== null && $midTrans >= 75) ? '#166534' : '#991b1b'; ?>;">
                          <?php echo $midTrans !== null ? number_format($midTrans, 2).'%' : '—'; ?>
                        </span>
                      <?php else: ?>
                        <span style="color:#94a3b8; font-size:11px; font-weight:normal;">Pending release</span>
                      <?php endif; ?>
                    </td>
                    <td style="text-align:center;">
                      <?php if($pubFinal): ?>
                        <span style="font-weight:700; color:<?php echo ($finTrans !== null && $finTrans >= 75) ? '#166534' : '#991b1b'; ?>;">
                          <?php echo $finTrans !== null ? number_format($finTrans, 2).'%' : '—'; ?>
                        </span>
                      <?php else: ?>
                        <span style="color:#94a3b8; font-size:11px; font-weight:normal;">Pending release</span>
                      <?php endif; ?>
                    </td>
                    <td style="text-align:center;background:#f8fafc;">
                      <?php if($pubMidterm && $pubFinal): ?>
                        <span style="font-weight:800; color:<?php echo ($compGeneral !== null && $compGeneral >= 75) ? '#0369a1' : '#991b1b'; ?>;">
                          <?php echo $compGeneral !== null ? number_format($compGeneral, 2).'%' : '—'; ?>
                        </span>
                      <?php elseif($pubMidterm): ?>
                        <span style="font-weight:700; color:<?php echo ($midTrans !== null && $midTrans >= 75) ? '#0369a1' : '#991b1b'; ?>;">
                          <?php echo $midTrans !== null ? number_format($midTrans, 2).'%' : '—'; ?>
                        </span>
                      <?php else: ?>
                        <span style="color:#94a3b8; font-size:11px; font-weight:normal;">Pending release</span>
                      <?php endif; ?>
                    </td>
                  </tr>
                  <?php endforeach; ?>
                </tbody>
                <tfoot style="background:#f8fafc; border-top:2px solid #cbd5e1;">
                  <tr style="font-weight:800;">
                    <td style="color:#0f172a;">Total Term Grade</td>
                    <td style="text-align:center; color:#475569;">100%</td>
                    <td style="text-align:center; color:<?php echo $pubMidterm ? '#166534' : '#94a3b8'; ?>;">
                      <?php if($pubMidterm): ?>
                        <span style="font-size:13.5px;"><?php echo number_format($pubMidterm['grade'], 2); ?>%</span>
                      <?php else: ?>
                        <span style="color:#94a3b8; font-size:11px; font-weight:normal;">Pending release</span>
                      <?php endif; ?>
                    </td>
                    <td style="text-align:center; color:<?php echo $pubFinal ? '#166534' : '#94a3b8'; ?>;">
                      <?php if($pubFinal): ?>
                        <span style="font-size:13.5px;"><?php echo number_format($pubFinal['grade'], 2); ?>%</span>
                      <?php else: ?>
                        <span style="color:#94a3b8; font-size:11px; font-weight:normal;">Pending release</span>
                      <?php endif; ?>
                    </td>
                    <td style="text-align:center; background:#eff6ff; color:<?php echo $officialOverallGrade !== null ? '#1d4ed8' : ($pubMidterm ? '#1d4ed8' : '#94a3b8'); ?>;">
                      <?php if($officialOverallGrade !== null): ?>
                        <span style="font-size:14px; font-weight:800;"><?php echo number_format($officialOverallGrade, 2); ?>%</span>
                      <?php elseif($pubMidterm): ?>
                        <span style="font-size:13px; font-weight:700; color:#1d4ed8;"><?php echo number_format($pubMidterm['grade'], 2); ?>% <small style="font-weight:normal;color:#64748b;">(Mid)</small></span>
                      <?php else: ?>
                        <span style="color:#94a3b8; font-size:11px; font-weight:normal;">Pending release</span>
                      <?php endif; ?>
                    </td>
                  </tr>
                  <tr style="font-size:11.5px; font-weight:700; color:#64748b;">
                    <td>Transmuted Scale</td>
                    <td style="text-align:center;">1.00 &ndash; 5.00</td>
                    <td style="text-align:center; color:<?php echo $pubMidterm ? '#5b21b6' : '#94a3b8'; ?>;">
                      <?php echo $pubMidterm ? htmlspecialchars($pubMidterm['transmuted'] . ' (' . ($pubMidterm['remarks'] ?? '') . ')') : '—'; ?>
                    </td>
                    <td style="text-align:center; color:<?php echo $pubFinal ? '#5b21b6' : '#94a3b8'; ?>;">
                      <?php echo $pubFinal ? htmlspecialchars($pubFinal['transmuted'] . ' (' . ($pubFinal['remarks'] ?? '') . ')') : '—'; ?>
                    </td>
                    <td style="text-align:center; background:#eff6ff; color:<?php echo $officialOverallGrade !== null ? '#5b21b6' : ($pubMidterm ? '#5b21b6' : '#94a3b8'); ?>;">
                      <?php 
                      if ($officialOverallGrade !== null) {
                          echo transmuteGrade($officialOverallGrade) . ' (' . ($officialOverallGrade >= 75 ? 'Passed' : 'Failed') . ')';
                      } elseif ($pubMidterm) {
                          echo htmlspecialchars($pubMidterm['transmuted'] . ' (' . ($pubMidterm['remarks'] ?? '') . ')');
                      } else {
                          echo '—';
                      }
                      ?>
                    </td>
                  </tr>
                </tfoot>
              </table>
            </div>

            <?php else: ?>
            <!-- ================= TERM-SPECIFIC BREAKDOWN (MIDTERM / FINAL) ================= -->
            <h4 class="record-card-title"><i class="fa fa-pie-chart" style="color:#1792bb;"></i> Weighted <?php echo ($term === 'midterm') ? 'Midterm' : 'Final'; ?> Grade Breakdown</h4>
            <div class="table-responsive">
              <table class="custom-table">
                <thead>
                  <tr>
                    <th style="min-width:140px;">Component Name</th>
                    <th style="width:70px;text-align:center;">Weight</th>
                    <th style="min-width:95px;text-align:center;">Raw Score</th>
                    <th style="min-width:140px;text-align:center;background:#f0fdf4;color:#166534;"><?php echo ($term === 'midterm') ? 'Midterm' : 'Final'; ?></th>
                  </tr>
                </thead>
                <tbody>
                  <?php
                  $componentsList = [
                      'performance' => ['label' => 'Performance Task', 'key' => 'performance', 'weight' => floatval($weights['performance_pct'] ?? 20)],
                      'exam'        => ['label' => 'Exam',             'key' => 'exam',        'weight' => floatval($weights['exam_pct'] ?? 40)],
                      'written'     => ['label' => 'Quiz',             'key' => 'written',     'weight' => floatval($weights['written_pct'] ?? 20)],
                      'deportment'  => ['label' => 'Deportment',       'key' => 'deportment',  'weight' => floatval($weights['deportment_pct'] ?? 10)],
                      'attendance'  => ['label' => 'Attendance',       'key' => 'attendance',  'weight' => floatval($weights['attendance_pct'] ?? 10)]
                  ];

                  $extraWeightsList = json_decode($weights['extra_weights'] ?? '[]', true) ?: [];
                  foreach ($extraWeightsList as $ew) {
                      $cName = trim($ew['name'] ?? '');
                      if ($cName === '') continue;
                      $cKey = strtolower(preg_replace('/[^a-zA-Z0-9_]/', '_', $cName));
                      $componentsList[$cKey] = [
                          'label'  => $cName,
                          'key'    => $cKey,
                          'weight' => floatval($ew['pct'] ?? 0)
                      ];
                  }

                  $termGradeData = ($term === 'midterm') ? $myMidtermGrade : $myFinalGrade;
                  $termPubData   = ($term === 'midterm') ? $pubMidterm : $pubFinal;
                  $termNameLabel = ($term === 'midterm') ? 'Midterm Grade' : 'Final Grade';

                  foreach($componentsList as $comp => $cInfo):
                    $label   = $cInfo['label'];
                    $weight  = $cInfo['weight'];
                    $compKey = $cInfo['key'];

                    $raw     = $termGradeData['raw'][$compKey] ?? null;
                    $total   = $termGradeData['total_items'][$compKey] ?? 0;
                    $trans   = $termGradeData['transmuted'][$compKey] ?? null;
                    $contrib = $termGradeData['weighted'][$compKey] ?? null;
                  ?>
                  <tr>
                    <td><strong><?php echo htmlspecialchars($label); ?></strong></td>
                    <td style="text-align:center;font-weight:600;color:#475569;"><?php echo $weight; ?>%</td>
                    <td style="text-align:center;">
                      <?php if($termPubData): ?>
                        <?php echo ($raw !== null && $total > 0) ? ($raw . ' / ' . $total) : '—'; ?>
                      <?php else: ?>
                        <span style="color:#94a3b8; font-size:11px; font-weight:normal;">Pending release</span>
                      <?php endif; ?>
                    </td>
                    <td style="text-align:center;background:#fcfdfd;">
                      <?php if($termPubData): ?>
                        <div style="display:inline-flex;align-items:center;justify-content:center;gap:6px;flex-wrap:wrap;">
                          <span style="font-weight:700; color:<?php echo ($trans !== null && $trans >= 75) ? '#166534' : '#991b1b'; ?>; font-size:13px;">
                            <?php echo $trans !== null ? number_format($trans, 2).'%' : '—'; ?>
                          </span>
                          <?php if($contrib !== null && $trans !== null): ?>
                            <span style="font-size:11px; font-weight:700; color:#0f766e; background:#f0fdfa; border:1px solid #99f6e4; padding:2px 7px; border-radius:5px;" title="Weighted Contribution">
                              <?php echo number_format($contrib, 2); ?>% pts
                            </span>
                          <?php endif; ?>
                        </div>
                      <?php else: ?>
                        <span style="color:#94a3b8; font-size:11px; font-weight:normal;">Pending release</span>
                      <?php endif; ?>
                    </td>
                  </tr>
                  <?php endforeach; ?>
                </tbody>
                <tfoot style="background:#f8fafc; border-top:2px solid #cbd5e1;">
                  <tr style="font-weight:800;">
                    <td style="color:#0f172a;">Total <?php echo $termNameLabel; ?></td>
                    <td style="text-align:center; color:#475569;">100%</td>
                    <td style="text-align:center; color:#64748b;">—</td>
                    <td style="text-align:center; background:#f0fdf4; color:<?php echo $termPubData ? '#166534' : '#94a3b8'; ?>;">
                      <?php if($termPubData): ?>
                        <span style="font-size:14px; font-weight:800; color:#166534;"><?php echo number_format($termPubData['grade'], 2); ?>%</span>
                      <?php else: ?>
                        <span style="color:#94a3b8; font-size:11px; font-weight:normal;">Pending release</span>
                      <?php endif; ?>
                    </td>
                  </tr>
                  <tr style="font-size:11.5px; font-weight:700; color:#64748b;">
                    <td>Transmuted Scale</td>
                    <td style="text-align:center;">1.00 &ndash; 5.00</td>
                    <td style="text-align:center; color:#64748b;">—</td>
                    <td style="text-align:center; background:#f0fdf4; color:<?php echo $termPubData ? '#5b21b6' : '#94a3b8'; ?>;">
                      <?php echo $termPubData ? htmlspecialchars($termPubData['transmuted'] . ' (' . ($termPubData['remarks'] ?? '') . ')') : 'Pending release'; ?>
                    </td>
                  </tr>
                </tfoot>
              </table>
            </div>
            <?php endif; ?>
          </div>
        </div>

        <div class="col-md-5">
          <!-- Official Released Card -->
          <div class="record-card" style="background: linear-gradient(135deg, #1e293b, #0f172a); color:#fff; text-shadow:0 1px 3px rgba(0,0,0,0.3);">
            <h4 class="record-card-title" style="color:#fff; border-color: rgba(255,255,255,0.1);"><i class="fa fa-check-circle" style="color:#10b981;"></i> Official Released Status</h4>
            <?php if($publishedGrade): ?>
              <div style="text-align:center; padding:10px 0;">
                <div style="font-size:11px; color:#cbd5e1; text-transform:uppercase; letter-spacing:1px;">Officially Published Grade</div>
                <div style="font-size:38px; font-weight:800; color:#10b981; margin:5px 0;"><?php echo number_format($publishedGrade['grade'], 2); ?>%</div>
                <div style="display:inline-flex; align-items:center; gap:8px; margin-bottom:12px;">
                  <span class="term-badge" style="background:#e0e7ff; color:#3730a3;"><?php echo htmlspecialchars($publishedGrade['term']); ?></span>
                  <span class="term-badge <?php echo $publishedGrade['remarks']==='Passed'?'badge-pass':'badge-fail'; ?>"><?php echo htmlspecialchars($publishedGrade['remarks']); ?></span>
                </div>
                <div style="font-size:14px; font-weight:700; color:#c084fc;">Transmuted Grade: <?php echo htmlspecialchars($publishedGrade['transmuted']); ?></div>
                <div style="font-size:11px; color:#94a3b8; margin-top:14px;"><i class="fa fa-calendar"></i> Released: <?php echo date('M d, Y g:i A', strtotime($publishedGrade['published_at'])); ?></div>
              </div>
            <?php else: ?>
              <div style="text-align:center; padding:32px 16px;">
                <i class="fa fa-clock-o fa-3x" style="color:#f59e0b; margin-bottom:12px; display:block; opacity:0.8;"></i>
                <strong style="font-size:15px; display:block; color:#f59e0b; margin-bottom:4px;">Pending Teacher Release</strong>
                <p style="font-size:12px; color:#94a3b8; margin:0; line-height:1.4;">Your teacher has not officially submitted this term's grades yet. All grades and transmuted evaluations will appear here once your teacher sends them.</p>
              </div>
            <?php endif; ?>
          </div>
        </div>
      </div>
    </div>

    <!-- ===== TAB 2: QUIZ ===== -->
    <div class="tab-panel" id="tab-written">
      <div class="record-card">
        <h4 class="record-card-title"><i class="fa fa-pencil" style="color:#3b82f6;"></i> Scored Quizzes</h4>
        <div class="table-responsive">
          <table class="custom-table">
            <thead>
              <tr>
                <th>Column Title</th>
                <th>Score Ratio</th>
                <th>Percentage</th>
                <th>Status</th>
              </tr>
            </thead>
            <tbody>
              <?php
              $writtenCols = array_filter($colsByComp['written'], fn($c) => empty($c['session_id']));
              if(empty($writtenCols)):
              ?>
              <tr><td colspan="4" style="text-align:center; color:#94a3b8; padding:32px;">No quiz scores recorded yet.</td></tr>
              <?php else: ?>
              <?php foreach($writtenCols as $col):
                $sc = $myScores[$col['id']] ?? null;
                $pct = ($sc !== null && $col['max_score'] > 0) ? round($sc / $col['max_score'] * 100, 1) : null;
              ?>
              <tr>
                <td><strong><?php echo htmlspecialchars($col['title']); ?></strong></td>
                <td>
                  <?php if($isTermPublished): ?>
                    <?php echo $sc !== null ? $sc : '—'; ?> / <?php echo (int)$col['max_score']; ?>
                  <?php else: ?>
                    <span style="color:#94a3b8; font-size:11px; font-weight:normal;">Pending release</span>
                  <?php endif; ?>
                </td>
                <td style="font-weight:700;">
                  <?php if($isTermPublished): ?>
                    <?php echo $pct !== null ? $pct.'%' : '—'; ?>
                  <?php else: ?>
                    <span style="color:#94a3b8; font-size:11px; font-weight:normal;">Pending release</span>
                  <?php endif; ?>
                </td>
                <td>
                  <?php if(!$isTermPublished): ?>
                    <span class="status-badge badge-pending">Pending Release</span>
                  <?php elseif($pct === null): ?>
                    <span class="status-badge badge-pending">Pending Score</span>
                  <?php else: ?>
                    <span class="status-badge <?php echo $pct>=75?'badge-pass':'badge-fail'; ?>"><?php echo $pct>=75?'Passed':'Failed'; ?></span>
                  <?php endif; ?>
                </td>
              </tr>
              <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>

    <!-- ===== TAB 3: PERFORMANCE TASK ===== -->
    <div class="tab-panel" id="tab-performance">
      <div class="record-card">
        <h4 class="record-card-title"><i class="fa fa-tasks" style="color:#10b981;"></i> Scored Performance Tasks</h4>
        <div class="table-responsive">
          <table class="custom-table">
            <thead>
              <tr>
                <th>Column Title</th>
                <th>Score Ratio</th>
                <th>Percentage</th>
                <th>Status</th>
              </tr>
            </thead>
            <tbody>
              <?php if(empty($colsByComp['performance'])): ?>
              <tr><td colspan="4" style="text-align:center; color:#94a3b8; padding:32px;">No performance task scores recorded yet.</td></tr>
              <?php else: ?>
              <?php foreach($colsByComp['performance'] as $col):
                $sc = $myScores[$col['id']] ?? null;
                $pct = ($sc !== null && $col['max_score'] > 0) ? round($sc / $col['max_score'] * 100, 1) : null;
              ?>
              <tr>
                <td><strong><?php echo htmlspecialchars($col['title']); ?></strong></td>
                <td>
                  <?php if($isTermPublished): ?>
                    <?php echo $sc !== null ? $sc : '—'; ?> / <?php echo (int)$col['max_score']; ?>
                  <?php else: ?>
                    <span style="color:#94a3b8; font-size:11px; font-weight:normal;">Pending release</span>
                  <?php endif; ?>
                </td>
                <td style="font-weight:700;">
                  <?php if($isTermPublished): ?>
                    <?php echo $pct !== null ? $pct.'%' : '—'; ?>
                  <?php else: ?>
                    <span style="color:#94a3b8; font-size:11px; font-weight:normal;">Pending release</span>
                  <?php endif; ?>
                </td>
                <td>
                  <?php if(!$isTermPublished): ?>
                    <span class="status-badge badge-pending">Pending Release</span>
                  <?php elseif($pct === null): ?>
                    <span class="status-badge badge-pending">Pending Score</span>
                  <?php else: ?>
                    <span class="status-badge <?php echo $pct>=75?'badge-pass':'badge-fail'; ?>"><?php echo $pct>=75?'Passed':'Failed'; ?></span>
                  <?php endif; ?>
                </td>
              </tr>
              <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>

    <!-- ===== TAB 4: EXAM ===== -->
    <div class="tab-panel" id="tab-exam">
      <div class="record-card">
        <h4 class="record-card-title"><i class="fa fa-graduation-cap" style="color:#8b5cf6;"></i> Term Exam</h4>
        <div class="table-responsive">
          <table class="custom-table">
            <thead>
              <tr>
                <th>Exam Title</th>
                <th>Score Ratio</th>
                <th>Percentage</th>
                <th>Status</th>
              </tr>
            </thead>
            <tbody>
              <?php if(empty($colsByComp['exam'])): ?>
              <tr><td colspan="4" style="text-align:center; color:#94a3b8; padding:32px;">No exam scores recorded yet.</td></tr>
              <?php else: ?>
              <?php foreach($colsByComp['exam'] as $col):
                $sc = $myScores[$col['id']] ?? null;
                $pct = ($sc !== null && $col['max_score'] > 0) ? round($sc / $col['max_score'] * 100, 1) : null;
              ?>
              <tr>
                <td><strong><?php echo htmlspecialchars($col['title']); ?></strong></td>
                <td>
                  <?php if($isTermPublished): ?>
                    <?php echo $sc !== null ? $sc : '—'; ?> / <?php echo (int)$col['max_score']; ?>
                  <?php else: ?>
                    <span style="color:#94a3b8; font-size:11px; font-weight:normal;">Pending release</span>
                  <?php endif; ?>
                </td>
                <td style="font-weight:700;">
                  <?php if($isTermPublished): ?>
                    <?php echo $pct !== null ? $pct.'%' : '—'; ?>
                  <?php else: ?>
                    <span style="color:#94a3b8; font-size:11px; font-weight:normal;">Pending release</span>
                  <?php endif; ?>
                </td>
                <td>
                  <?php if(!$isTermPublished): ?>
                    <span class="status-badge badge-pending">Pending Release</span>
                  <?php elseif($pct === null): ?>
                    <span class="status-badge badge-pending">Pending Score</span>
                  <?php else: ?>
                    <span class="status-badge <?php echo $pct>=75?'badge-pass':'badge-fail'; ?>"><?php echo $pct>=75?'Passed':'Failed'; ?></span>
                  <?php endif; ?>
                </td>
              </tr>
              <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>

    <!-- ===== TAB 5: DEPORTMENT ===== -->
    <div class="tab-panel" id="tab-deportment">
      <div class="record-card">
        <h4 class="record-card-title"><i class="fa fa-smile-o" style="color:#1d4ed8;"></i> Deportment Grades</h4>
        <div class="table-responsive">
          <table class="custom-table">
            <thead>
              <tr>
                <th>Deportment Title</th>
                <th>Date</th>
                <th style="text-align:center;">Score</th>
                <th style="text-align:center;">Status</th>
              </tr>
            </thead>
            <tbody>
              <?php 
              $myDepCols = array_filter($columns, fn($c) => ($c['component'] === 'deportment'));
              if(empty($myDepCols)): ?>
              <tr><td colspan="4" style="text-align:center; color:#94a3b8; padding:32px;">No deportment grades recorded yet.</td></tr>
              <?php else: ?>
              <?php foreach($myDepCols as $col): 
                $sc = $myScores[$col['id']] ?? null;
                $colMax = floatval($col['max_score'] ?? 10);
              ?>
              <tr>
                <td><strong><?php echo htmlspecialchars($col['title']); ?></strong></td>
                <td><?php echo date('M d, Y', strtotime($col['created_at'])); ?></td>
                <td style="text-align:center; font-weight:700;">
                  <?php if($isTermPublished): ?>
                    <?php echo $sc !== null ? ($sc . ' / ' . $colMax) : '—'; ?>
                  <?php else: ?>
                    <span style="color:#94a3b8; font-size:11px; font-weight:normal;">Pending release</span>
                  <?php endif; ?>
                </td>
                <td style="text-align:center;">
                  <?php if(!$isTermPublished): ?>
                    <span class="status-badge badge-pending">Pending Release</span>
                  <?php elseif($sc !== null): 
                    $pct = ($colMax > 0) ? ($sc / $colMax) * 100 : 0;
                  ?>
                    <span class="status-badge <?php echo $pct >= 75 ? 'badge-pass' : 'badge-fail'; ?>">
                      <?php echo round($pct, 1); ?>%
                    </span>
                  <?php else: ?>
                    <span class="status-badge badge-pending">Unrecorded</span>
                  <?php endif; ?>
                </td>
              </tr>
              <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>

    <!-- ===== TAB 6: ATTENDANCE ===== -->
    <div class="tab-panel" id="tab-attendance">
      <div class="record-card">
        <h4 class="record-card-title"><i class="fa fa-calendar-check-o" style="color:#f59e0b;"></i> Attendance Log</h4>
        <div class="table-responsive">
          <table class="custom-table">
            <thead>
              <tr>
                <th>Session Title</th>
                <th>Session Date</th>
                <th>Attended At</th>
                <th>Status</th>
              </tr>
            </thead>
            <tbody>
              <?php if(empty($attLogs)): ?>
              <tr><td colspan="4" style="text-align:center; color:#94a3b8; padding:32px;">No attendance sessions recorded yet.</td></tr>
              <?php else: ?>
              <?php foreach($attLogs as $alog): ?>
              <tr>
                <td><strong><?php echo htmlspecialchars($alog['title']); ?></strong></td>
                <td><?php echo htmlspecialchars($alog['date']); ?></td>
                <td><span style="font-weight:700;"><?php echo htmlspecialchars($alog['points']); ?></span></td>
                <td>
                  <span class="status-badge <?php echo $alog['status_class']; ?>"><?php echo htmlspecialchars($alog['status_text']); ?></span>
                </td>
              </tr>
              <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>

    <!-- ===== DYNAMIC CUSTOM COMPONENT TABS ===== -->
    <?php foreach($extraWeightsList as $ewIdx => $ew):
      $cName = trim($ew['name'] ?? '');
      if($cName === '') continue;
      $cKey = strtolower(preg_replace('/[^a-zA-Z0-9_]/', '_', $cName));
      $customCols = $colsByComp[$cKey] ?? ($colsByComp[$cName] ?? []);
    ?>
    <div class="tab-panel" id="tab-custom-<?php echo $cKey; ?>">
      <div class="record-card">
        <h4 class="record-card-title"><i class="fa fa-folder-open-o" style="color:#0ea5e9;"></i> <?php echo htmlspecialchars($cName); ?> Items</h4>
        <div class="table-responsive">
          <table class="custom-table">
            <thead>
              <tr>
                <th>Item Title</th>
                <th>Score Ratio</th>
                <th>Percentage</th>
                <th>Status</th>
              </tr>
            </thead>
            <tbody>
              <?php if(empty($customCols)): ?>
              <tr><td colspan="4" style="text-align:center; color:#94a3b8; padding:32px;">No scores recorded for <?php echo htmlspecialchars($cName); ?> yet.</td></tr>
              <?php else: ?>
              <?php foreach($customCols as $col):
                $sc = $myScores[$col['id']] ?? null;
                $pct = ($sc !== null && $col['max_score'] > 0) ? round($sc / $col['max_score'] * 100, 1) : null;
              ?>
              <tr>
                <td><strong><?php echo htmlspecialchars($col['title']); ?></strong></td>
                <td>
                  <?php if($isTermPublished): ?>
                    <?php echo $sc !== null ? $sc : '—'; ?> / <?php echo (int)$col['max_score']; ?>
                  <?php else: ?>
                    <span style="color:#94a3b8; font-size:11px; font-weight:normal;">Pending release</span>
                  <?php endif; ?>
                </td>
                <td style="font-weight:700;">
                  <?php if($isTermPublished): ?>
                    <?php echo $pct !== null ? $pct.'%' : '—'; ?>
                  <?php else: ?>
                    <span style="color:#94a3b8; font-size:11px; font-weight:normal;">Pending release</span>
                  <?php endif; ?>
                </td>
                <td>
                  <?php if(!$isTermPublished): ?>
                    <span class="status-badge badge-pending">Pending Release</span>
                  <?php elseif($pct === null): ?>
                    <span class="status-badge badge-pending">Pending Score</span>
                  <?php else: ?>
                    <span class="status-badge <?php echo $pct>=75?'badge-pass':'badge-fail'; ?>"><?php echo $pct>=75?'Passed':'Failed'; ?></span>
                  <?php endif; ?>
                </td>
              </tr>
              <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>
    <?php endforeach; ?>

  </div>
  <footer class="sd-footer" style="text-align:center; padding:16px; border-top:1px solid #e2e8f0; font-size:11px; color:#94a3b8; background:#fff; margin-top:40px;">CenLearn</footer>
</div>

<script src="bower_components/jquery/dist/jquery.min.js"></script>
<script src="bower_components/bootstrap/dist/js/bootstrap.min.js"></script>
<script src="dist/js/cenlearn-dialog.js?v=2.6"></script>
<script>
function switchTab(tabId, btn) {
  document.querySelectorAll('.tab-panel').forEach(function(p){ p.classList.remove('active'); });
  document.querySelectorAll('.tab-btn').forEach(function(b){ b.classList.remove('active'); });
  document.getElementById(tabId).classList.add('active');
  btn.classList.add('active');
}
function openSidebar(){ document.getElementById('sidebar').classList.add('open'); document.getElementById('sidebarOverlay').classList.add('active'); }
function closeSidebar(){ document.getElementById('sidebar').classList.remove('open'); document.getElementById('sidebarOverlay').classList.remove('active'); }
</script>
</body>
</html>
