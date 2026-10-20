<?php
include '../includes/session.php';
include '../includes/conn.php';
include '../shared/analytics_engine.php';

// Only teachers/admins may access
if (!in_array(strtoupper($user['user_group'] ?? ''), ['TEACHER', 'ADMIN'])) {
    header('Location: ' . cenlearn_base_url() . '/dashboard'); exit;
}

$studentCode = $conn->real_escape_string(trim($_GET['student_code'] ?? ''));
$classId     = intval($_GET['class_id'] ?? 0);

if (empty($studentCode)) {
    header('Location: ' . cenlearn_base_url() . '/analytics'); exit;
}

// Load student info
$stuQ = $conn->query("SELECT * FROM users WHERE user_code = '$studentCode' AND user_group = 'STUDENT' LIMIT 1");
if (!$stuQ || $stuQ->num_rows === 0) {
    header('Location: ' . cenlearn_base_url() . '/analytics'); exit;
}
$student = $stuQ->fetch_assoc();
$stuName = trim(
    $student['first_name'] . ' ' .
    ($student['middle_name'] ? $student['middle_name'][0] . '. ' : '') .
    $student['last_name']
);
$stuInit = strtoupper(substr($student['first_name'], 0, 1) . substr($student['last_name'], 0, 1));

// Resolve class_id â€” fallback to first enrolled active class
if (!$classId) {
    $fcQ     = $conn->query("
        SELECT cm.class_id 
        FROM class_members cm 
        JOIN classes c ON cm.class_id = c.id 
        WHERE cm.user_code = '$studentCode' AND (c.is_archived = 0 OR c.is_archived IS NULL) 
        LIMIT 1
    ");
    $classId = ($fcQ && $fcQ->num_rows > 0) ? intval($fcQ->fetch_assoc()['class_id']) : 0;
}

// Load ALL enrolled classes for the class selector
$enrolledClasses = [];
$ecQ = $conn->query("
    SELECT c.id, c.class_name, c.subject
    FROM class_members cm
    JOIN classes c ON cm.class_id = c.id
    WHERE cm.user_code = '$studentCode' AND (c.is_archived = 0 OR c.is_archived IS NULL)
    ORDER BY c.class_name ASC
");
if ($ecQ) while ($ec = $ecQ->fetch_assoc()) $enrolledClasses[] = $ec;

// Load selected class info
$selectedClass = null;
if ($classId) {
    $clQ = $conn->query("SELECT * FROM classes WHERE id = $classId LIMIT 1");
    if ($clQ && $clQ->num_rows > 0) $selectedClass = $clQ->fetch_assoc();
}

// â”€â”€ Source 1: study_plan_history table (snapshot archive) â”€â”€
$studyPlanHistory = cenlearn_get_study_plan_history($conn, $studentCode);
$historyCount     = count($studyPlanHistory);

// â”€â”€ Source 2: study_plan_records â€” live active plans from DB â”€â”€
// This works even if the student never visited dashboard
$livePlans = [];
$liveQ = $conn->query("
    SELECT spr.id, spr.class_id, spr.topic_name, spr.baseline_score, spr.target_score,
           spr.learning_need, spr.priority, spr.recommended_hours, spr.recommended_days,
           spr.learning_objective, spr.reason, spr.model_version, spr.model_confidence,
           spr.status, spr.created_at,
           c.class_name, c.subject,
           spo.pre_score, spo.post_score, spo.improvement, spo.completion_rate,
           spo.target_achieved, spo.learning_gain, spo.evaluated_at,
           tsr.teacher_action, tsr.teacher_priority, tsr.teacher_learning_need,
           tsr.teacher_hours, tsr.teacher_days, tsr.teacher_remarks, tsr.reviewed_at
    FROM study_plan_records spr
    JOIN classes c ON spr.class_id = c.id
    LEFT JOIN study_plan_outcomes spo ON spr.id = spo.study_plan_id
    LEFT JOIN teacher_study_recommendations tsr
           ON tsr.class_id = spr.class_id
          AND tsr.student_code = spr.student_code
          AND LOWER(TRIM(tsr.topic)) = LOWER(TRIM(spr.topic_name))
    WHERE spr.student_code = '$studentCode'
      AND (c.is_archived = 0 OR c.is_archived IS NULL)
    " . ($classId ? "AND spr.class_id = $classId" : "") . "
    ORDER BY spr.created_at DESC
");
if ($liveQ) {
    while ($lp = $liveQ->fetch_assoc()) {
        // Count completed activities
        $actDone  = 0;
        $actTotal = 0;
        $actQ = $conn->query("SELECT COUNT(*) AS total, SUM(completed) AS done FROM study_plan_activities WHERE study_plan_id = " . intval($lp['id']));
        if ($actQ && ($actRow = $actQ->fetch_assoc())) {
            $actTotal = intval($actRow['total']);
            $actDone  = intval($actRow['done']);
        }
        $compRate = $actTotal > 0 ? round(($actDone / $actTotal) * 100, 1) : 0;
        $lp['activities_total']     = $actTotal;
        $lp['activities_completed'] = $actDone;
        $lp['completion_rate']      = $compRate;
        $livePlans[] = $lp;
    }
}

// â”€â”€ Source 3: topic_performance â€” current scores for all classes â”€â”€
// Used for comparison column
$currentScores = [];
$tpWhereClass  = $classId ? "AND tp.class_id = $classId" : "";
$tpQ = $conn->query("
    SELECT tp.topic, tp.class_id,
           ROUND((tp.total_points_earned / NULLIF(tp.total_points_available,0)) * 100, 1) AS current_pct,
           tp.attempts
    FROM topic_performance tp
    JOIN classes c ON tp.class_id = c.id
    WHERE tp.student_code = '$studentCode' AND tp.total_points_available > 0
      AND (c.is_archived = 0 OR c.is_archived IS NULL)
    $tpWhereClass
");
if ($tpQ) {
    while ($row = $tpQ->fetch_assoc()) {
        $key = strtolower(trim($row['topic']));
        $currentScores[$key] = [
            'score'    => floatval($row['current_pct']),
            'attempts' => intval($row['attempts']),
            'class_id' => intval($row['class_id']),
        ];
    }
}

// â”€â”€ Source 4: active AI study plan (real-time, for the "Active Plan" card) â”€â”€
$activeAiPlan = $classId ? cenlearn_get_ai_study_plan($conn, $classId, $studentCode) : [];

// Determine if we have ANY data to show
$hasAnyData = !empty($activeAiPlan['focus_topic']) || !empty($livePlans) || !empty($studyPlanHistory);

// Risk analytics for the student
$riskData = $classId ? cenlearn_risk_score($conn, $studentCode, $classId) : [];

// Teacher display info
$initials    = $user['initials'] ?? 'TC';
$displayName = $user['display_name'] ?? 'Teacher';
$backUrl     = $classId
    ? cenlearn_base_url() . '/analytics?class_id=' . $classId
    : cenlearn_base_url() . '/analytics';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Study Plan â€” <?php echo htmlspecialchars($stuName); ?> â€” CenLearn</title>
  <link rel="stylesheet" href="bower_components/bootstrap/dist/css/bootstrap.min.css">
  <link rel="stylesheet" href="bower_components/font-awesome/css/font-awesome.min.css">
  <link rel="stylesheet" href="dist/css/cenlearn.css">
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="dist/css/cenlearn-teacher-ui.css?v=2.8">
  <style>
    *,*::before,*::after{box-sizing:border-box;}
    body{font-family:'Inter',sans-serif;background:#f0f4f8;margin:0;color:#1e293b;-webkit-font-smoothing:antialiased;}

    /* â”€â”€ Sidebar (teacher green) â”€â”€ */
    .td-sidebar{position:fixed;top:0;left:0;width:240px;height:100vh;background:linear-gradient(180deg,#0a1f0f 0%,#0d3320 55%,#065f46 100%);display:flex;flex-direction:column;z-index:200;transition:transform .25s cubic-bezier(.4,0,.2,1);transform:translateX(-240px);}
    .td-sidebar.open{transform:translateX(0);}
    @media(min-width:901px){.td-sidebar{transform:translateX(0);}}
    .sb-brand{padding:18px 18px 14px;border-bottom:1px solid rgba(255,255,255,.07);}
    .sb-logo{width:34px;height:34px;border-radius:8px;background:linear-gradient(135deg,#10b981,#059669);display:inline-flex;align-items:center;justify-content:center;margin-bottom:6px;box-shadow:0 3px 10px rgba(16,185,129,.35);}
    .sb-logo i{color:#fff;font-size:15px;}
    .sb-brand h2{color:#fff;font-size:16px;font-weight:800;margin:0;}
    .sb-brand h2 span{color:#34d399;}
    .sb-brand p{color:rgba(255,255,255,.3);font-size:9.5px;margin:2px 0 0;}
    .sb-nav{flex:1;padding:10px 0;overflow-y:auto;}
    .sb-section{padding:8px 18px 4px;font-size:9px;font-weight:700;color:rgba(255,255,255,.22);letter-spacing:1.4px;text-transform:uppercase;}
    .sb-nav ul{list-style:none;margin:0;padding:0;}
    .sb-nav li a{display:flex;align-items:center;gap:10px;padding:9px 18px;color:rgba(255,255,255,.55);text-decoration:none;font-size:12.5px;font-weight:500;transition:all .18s;border-left:3px solid transparent;}
    .sb-nav li a:hover{background:rgba(255,255,255,.06);color:#fff;}
    .sb-nav li.active a{background:rgba(52,211,153,.12);color:#fff;border-left-color:#34d399;}
    .sb-nav li a i{width:16px;text-align:center;font-size:13px;}
    .sb-footer{padding:12px 18px;border-top:1px solid rgba(255,255,255,.07);}
    .sb-user{display:flex;align-items:center;gap:10px;margin-bottom:8px;}
    .sb-av{width:32px;height:32px;border-radius:8px;background:linear-gradient(135deg,#10b981,#059669);display:flex;align-items:center;justify-content:center;font-size:12px;font-weight:800;color:#fff;flex-shrink:0;}
    .sb-meta strong{display:block;color:#fff;font-size:11.5px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:140px;}
    .sb-meta span{color:rgba(255,255,255,.38);font-size:9.5px;}
    .sb-out{display:flex;align-items:center;justify-content:center;gap:6px;padding:7px;width:100%;background:rgba(255,255,255,.06);color:rgba(255,255,255,.55);border:1px solid rgba(255,255,255,.1);border-radius:6px;font-size:11.5px;font-weight:500;text-decoration:none;transition:all .18s;}
    .sb-out:hover{background:rgba(255,255,255,.12);color:#fff;}

    /* â”€â”€ Main Layout â”€â”€ */
    .sp-main{margin-left:0;min-height:100vh;display:flex;flex-direction:column;}
    @media(min-width:901px){.sp-main{margin-left:240px;}}
    .sp-topbar{background:#fff;padding:0 24px;height:58px;display:flex;align-items:center;justify-content:space-between;border-bottom:1px solid #e2e8f0;position:sticky;top:0;z-index:50;box-shadow:0 1px 4px rgba(0,0,0,.04);gap:10px;flex-wrap:wrap;}
    .sp-topbar-title h3{font-size:15px;font-weight:800;color:#0f172a;margin:0;}
    .sp-topbar-title p{font-size:11.5px;color:#64748b;margin:0;}
    .sp-content{padding:20px 24px 48px;flex:1;}

    /* â”€â”€ Student Profile Banner â”€â”€ */
    .stu-banner{background:linear-gradient(135deg,#0a1f0f 0%,#065f46 100%);border-radius:16px;padding:20px 24px;color:#fff;margin-bottom:20px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:14px;box-shadow:0 4px 16px rgba(6,95,70,.18);}
    .stu-av-lg{width:52px;height:52px;border-radius:14px;background:rgba(255,255,255,.15);display:flex;align-items:center;justify-content:center;font-size:20px;font-weight:800;color:#fff;flex-shrink:0;border:1.5px solid rgba(255,255,255,.2);}
    .stu-banner-info h2{font-size:18px;font-weight:800;margin:0 0 4px;color:#fff;}
    .stu-banner-info p{font-size:12px;color:rgba(255,255,255,.75);margin:0;}
    .stu-banner-stat{background:rgba(255,255,255,.14);border:1px solid rgba(255,255,255,.15);border-radius:12px;padding:10px 18px;text-align:center;}
    .stu-banner-stat span{display:block;font-size:10.5px;font-weight:700;text-transform:uppercase;letter-spacing:.5px;color:rgba(255,255,255,.8);}
    .stu-banner-stat strong{font-size:22px;font-weight:800;color:#fff;}

    /* â”€â”€ Cards â”€â”€ */
    .sp-card{background:#fff;border-radius:14px;border:1px solid #e2e8f0;margin-bottom:18px;overflow:hidden;box-shadow:0 2px 8px rgba(0,0,0,.03);}
    .sp-card-hdr{padding:14px 18px;border-bottom:1px solid #f1f5f9;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;}
    .sp-card-hdr h4{font-size:13px;font-weight:700;color:#0f172a;margin:0;display:flex;align-items:center;gap:6px;}
    .sp-card-body{padding:18px;}

    /* â”€â”€ History snapshot card â”€â”€ */
    .hist-card{background:#fff;border-radius:14px;border:1px solid #e2e8f0;margin-bottom:14px;overflow:hidden;box-shadow:0 2px 6px rgba(0,0,0,.03);transition:box-shadow .2s;}
    .hist-card:hover{box-shadow:0 6px 16px rgba(0,0,0,.06);}
    .hist-hdr{padding:14px 18px;background:#fff;border-bottom:1px solid #f1f5f9;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;}
    .hist-body{padding:18px;}

    /* â”€â”€ Buttons â”€â”€ */
    .btn-back{display:inline-flex;align-items:center;gap:6px;padding:7px 14px;background:#fff;color:#334155;border:1.5px solid #e2e8f0;border-radius:8px;font-size:12px;font-weight:600;cursor:pointer;text-decoration:none;transition:all .18s;}
    .btn-back:hover{background:#f1f5f9;color:#0f172a;}
    .btn-print{display:inline-flex;align-items:center;gap:6px;padding:7px 14px;background:linear-gradient(135deg,#10b981,#059669);color:#fff;border:none;border-radius:8px;font-size:12px;font-weight:600;cursor:pointer;transition:all .18s;text-decoration:none;}
    .btn-print:hover{opacity:.9;color:#fff;transform:translateY(-1px);}

    @media print{
      .td-sidebar,.sp-topbar,.no-print{display:none !important;}
      .sp-main{margin-left:0 !important;}
      .hist-card{break-inside:avoid;border:1px solid #ccc !important;}
    }
  </style>
</head>
<body class="tch-ui">

<div class="cl-sidebar-overlay" id="sidebarOverlay" onclick="closeSidebar()"></div>

<aside class="td-sidebar" id="sidebar">
  <div class="sb-brand">
    <div class="sb-logo" style="background:transparent;box-shadow:none;"><img src="<?php echo cenlearn_base_url(); ?>/dist/img/cenlearn_logo.png" alt="CenLearn Logo" style="width:100%;height:100%;object-fit:contain;border-radius:50%;display:block;"></div>
    <h2>Cen<span>Learn</span></h2>
    <p>Learning Management System</p>
  </div>
  <nav class="sb-nav">
    <div class="sb-section">Teacher Menu</div>
    <ul>
      <li><a href="dashboard"><i class="fa fa-th-large"></i> Dashboard</a></li>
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

<div class="sp-main">
  <header class="sp-topbar">
    <div style="display:flex;align-items:center;gap:12px;">
      <button class="cl-hamburger" onclick="openSidebar()" aria-label="Menu"><i class="fa fa-bars"></i></button>
      <div class="sp-topbar-title">
        <h3><i class="fa fa-history" style="color:#10b981;margin-right:6px;"></i>Student Study Plan</h3>
        <p><?php echo htmlspecialchars($stuName); ?> &bull; <?php echo htmlspecialchars($studentCode); ?></p>
      </div>
    </div>
    <div class="no-print" style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
      <a href="<?php echo htmlspecialchars($backUrl); ?>" class="btn-back">
        <i class="fa fa-arrow-left"></i> Back to Analytics
      </a>
      <button type="button" class="btn-print" onclick="window.print()">
        <i class="fa fa-print"></i> Print Report
      </button>
    </div>
  </header>

  <div class="sp-content">

    <!-- Student Profile Banner -->
    <div class="stu-banner">
      <div style="display:flex;align-items:center;gap:14px;">
        <div class="stu-av-lg"><?php echo $stuInit; ?></div>
        <div class="stu-banner-info">
          <h2><?php echo htmlspecialchars($stuName); ?></h2>
          <p>
            <i class="fa fa-id-card"></i> <?php echo htmlspecialchars($studentCode); ?>
            <?php if(!empty($student['program_code'])): ?>
            &bull; <i class="fa fa-graduation-cap"></i> <?php echo htmlspecialchars($student['program_code']); ?>
            <?php endif; ?>
            <?php if(!empty($student['year_level'])): ?>
            &bull; Year <?php echo htmlspecialchars($student['year_level']); ?>
            <?php endif; ?>
            <?php if(!empty($student['section'])): ?>
            &bull; Sec <?php echo htmlspecialchars($student['section']); ?>
            <?php endif; ?>
            <?php if($selectedClass): ?>
            &bull; <i class="fa fa-book"></i> <?php echo htmlspecialchars($selectedClass['class_name']); ?>
            <?php endif; ?>
          </p>
        </div>
      </div>
      <div style="display:flex;gap:10px;flex-wrap:wrap;">
        <div class="stu-banner-stat">
          <span>Active Plans</span>
          <strong><?php echo count($livePlans); ?></strong>
        </div>
        <div class="stu-banner-stat">
          <span>Topics Tracked</span>
          <strong><?php echo count($currentScores); ?></strong>
        </div>
        <?php if($historyCount > 0): ?>
        <div class="stu-banner-stat">
          <span>Snapshots</span>
          <strong><?php echo $historyCount; ?></strong>
        </div>
        <?php endif; ?>
      </div>
    </div>

    <!-- Class selector if enrolled in multiple -->
    <?php if(count($enrolledClasses) > 1): ?>
    <div style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:10px 16px;margin-bottom:16px;display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
      <span style="font-size:11.5px;font-weight:700;color:#374151;white-space:nowrap;"><i class="fa fa-book" style="color:#10b981;"></i> View Class:</span>
      <select onchange="location.href='student_study_plan?student_code=<?php echo urlencode($studentCode); ?>&class_id='+this.value"
              style="flex:1;min-width:220px;padding:6px 10px;border:1.5px solid #e2e8f0;border-radius:8px;font-size:12.5px;font-family:'Inter',sans-serif;color:#1e293b;background:#f8fafc;outline:none;">
        <option value="0">â€” All Classes â€”</option>
        <?php foreach($enrolledClasses as $ec): ?>
        <option value="<?php echo $ec['id']; ?>" <?php echo (int)$ec['id'] === $classId ? 'selected' : ''; ?>>
          <?php echo htmlspecialchars($ec['class_name']); ?><?php if($ec['subject']): ?> â€” <?php echo htmlspecialchars($ec['subject']); ?><?php endif; ?>
        </option>
        <?php endforeach; ?>
      </select>
    </div>
    <?php endif; ?>

    <!-- â”€â”€ ACTIVE AI STUDY PLAN â”€â”€ -->
    <?php if(!empty($activeAiPlan) && !empty($activeAiPlan['focus_topic'])):
      $asp    = $activeAiPlan;
      $aspPri = strtoupper($asp['priority'] ?? 'MEDIUM');
      $aspPriClr    = $aspPri === 'HIGH' ? '#dc2626' : ($aspPri === 'MEDIUM' ? '#d97706' : '#16a34a');
      $aspPriBg     = $aspPri === 'HIGH' ? '#fef2f2' : ($aspPri === 'MEDIUM' ? '#fffbeb' : '#f0fdf4');
      $aspPriBorder = $aspPri === 'HIGH' ? '#fecaca' : ($aspPri === 'MEDIUM' ? '#fde68a' : '#bbf7d0');
      $tRev              = $asp['teacher_review'] ?? [];
      $isTeacherApproved = !empty($tRev['teacher_action']) && in_array($tRev['teacher_action'], ['approved', 'modified']);
      $mlUsed            = !empty($asp['ml_used']) || (isset($asp['model_version']) && strtolower((string)$asp['model_version']) !== 'quiz-diagnosis' && strtolower((string)$asp['model_version']) !== '');
      $mlContrib         = isset($asp['ml_contribution_pct']) ? round(floatval($asp['ml_contribution_pct']), 1) : ($mlUsed ? 50.0 : 0.0);
      $mConf             = isset($asp['model_confidence']) && $asp['model_confidence'] !== null ? (floatval($asp['model_confidence']) <= 1.0 ? round(floatval($asp['model_confidence']) * 100, 1) : round(floatval($asp['model_confidence']), 1)) : null;
      $ched              = $asp['ched_alignment'] ?? null;
      $hasChed           = !empty($ched) && !empty($ched['matched']);
      $resSource         = $asp['resource_source'] ?? ($hasChed ? 'ched_verified' : (!empty($asp['connected_module']) ? 'class_module' : 'fallback'));
    ?>
    <div class="sp-card">
      <div class="sp-card-hdr">
        <h4><i class="fa fa-graduation-cap" style="color:#10b981;"></i> Active Personalized Study Plan</h4>
        <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
          <span style="background:<?php echo $aspPriBg; ?>;color:<?php echo $aspPriClr; ?>;border:1.5px solid <?php echo $aspPriBorder; ?>;padding:3px 10px;border-radius:99px;font-size:11px;font-weight:800;">
            Priority: <?php echo $aspPri; ?>
          </span>
          <?php if($isTeacherApproved): ?>
          <span style="background:#166534;color:#fff;padding:3px 10px;border-radius:99px;font-size:11px;font-weight:700;">
            <i class="fa fa-check-circle"></i> Teacher-Approved
          </span>
          <?php else: ?>
          <span style="background:#e0e7ff;color:#3730a3;padding:3px 10px;border-radius:99px;font-size:11px;font-weight:700;">
            <i class="fa fa-magic"></i> AI Baseline
          </span>
          <?php endif; ?>
          <?php if(!empty($asp['plan_status'])): ?>
          <span style="background:#f1f5f9;color:#475569;padding:3px 10px;border-radius:99px;font-size:10.5px;font-weight:700;border:1px solid #e2e8f0;">
            <?php echo ucwords(strtolower(str_replace('_', ' ', $asp['plan_status']))); ?>
          </span>
          <?php endif; ?>
        </div>
      </div>
      <div class="sp-card-body">
        <h3 style="font-size:17px;font-weight:800;color:#0f172a;margin:0 0 6px;">
          <i class="fa fa-bullseye" style="color:#10b981;margin-right:6px;"></i><?php echo htmlspecialchars($asp['focus_topic'] ?? 'General Concepts'); ?>
        </h3>

        <!-- ML Attribution & CHED Verification Box -->
        <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:12px 14px;margin-bottom:14px;">
          <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;margin-bottom:8px;">
            <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
              <?php if($mlUsed): ?>
                <span style="background:#e0e7ff;color:#3730a3;border:1px solid #c7d2fe;padding:2px 8px;border-radius:6px;font-size:11px;font-weight:700;">
                  Machine Learning Contribution: <?php echo $mlContrib; ?>%
                </span>
                <?php if($mConf !== null): ?>
                <span style="background:#ecfdf5;color:#065f46;border:1px solid #a7f3d0;padding:2px 8px;border-radius:6px;font-size:11px;font-weight:700;">
                  Model Confidence: <?php echo $mConf; ?>%
                </span>
                <?php endif; ?>
              <?php else: ?>
                <span style="background:#f1f5f9;color:#475569;border:1px solid #cbd5e1;padding:2px 8px;border-radius:6px;font-size:11px;font-weight:700;">
                  Rule-Based Diagnostic Fallback (0% ML)
                </span>
              <?php endif; ?>

              <?php if($resSource === 'ched_verified'): ?>
                <span style="background:#eff6ff;color:#1e40af;border:1px solid #bfdbfe;padding:2px 8px;border-radius:6px;font-size:11px;font-weight:700;">
                  Verified CHED Curriculum Matched
                </span>
              <?php elseif($resSource === 'class_module'): ?>
                <span style="background:#f0fdf4;color:#166534;border:1px solid #bbf7d0;padding:2px 8px;border-radius:6px;font-size:11px;font-weight:700;">
                  Class Module Matched
                </span>
              <?php else: ?>
                <span style="background:#fffbeb;color:#92400e;border:1px solid #fde68a;padding:2px 8px;border-radius:6px;font-size:11px;font-weight:700;">
                  Fallback Resource
                </span>
              <?php endif; ?>
            </div>
          </div>

          <!-- Green Progress Bar for Machine Learning Contribution -->
          <?php if($mlUsed && $mlContrib > 0): ?>
          <div style="margin: 8px 0 10px; padding: 10px 14px; background: #f0fdf4; border: 1px solid #bbf7d0; border-radius: 8px;">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom: 6px; flex-wrap:wrap; gap:6px;">
              <span style="font-size: 11.5px; font-weight: 800; color: #166534; letter-spacing: 0.3px;">
                MACHINE LEARNING CONTRIBUTION: <span style="font-size: 13px; color: #047857;"><?php echo $mlContrib; ?>%</span>
              </span>
              <span style="font-size: 11px; color: #15803d; font-weight: 600;">
                Decision weight: 50% Supervised ML + 50% Authentic LMS Quiz Evidence
              </span>
            </div>
            <div style="width: 100%; height: 8px; background: #dcfce7; border-radius: 99px; overflow: hidden;">
              <div style="width: <?php echo min(100, $mlContrib); ?>%; height: 100%; background: linear-gradient(90deg, #10b981 0%, #059669 100%); border-radius: 99px;"></div>
            </div>
          </div>
          <?php else: ?>
          <div style="margin: 8px 0 10px; padding: 8px 12px; background: #f8fafc; border: 1px solid #cbd5e1; border-radius: 8px; font-size: 11.5px; color: #475569;">
            <strong>Recommendation Pipeline:</strong> Rule-Based Diagnostic Fallback (0% ML). The ML service is currently offline or the plan was synthesized purely via deterministic quiz heuristics.
          </div>
          <?php endif; ?>

          <div style="font-size:12px;color:#334155;line-height:1.45;margin-bottom:6px;">
            <strong>Evidence Basis:</strong> <?php echo htmlspecialchars($whyText); ?>
          </div>

          <?php if($hasChed): ?>
          <div style="background:#ffffff;border:1px solid #e2e8f0;border-radius:8px;padding:8px 12px;margin-top:6px;font-size:11.5px;color:#334155;">
            <div style="font-weight:700;color:#1e3a8a;margin-bottom:2px;">
              <i class="fa fa-bookmark" style="color:#2563eb;"></i> CHED Curriculum Standard: <?php echo htmlspecialchars($ched['competency_code']); ?> &mdash; <?php echo htmlspecialchars($ched['competency_title'] ?? ''); ?>
            </div>
            <div style="color:#475569;line-height:1.4;">
              <strong>Learning Outcome:</strong> <?php echo htmlspecialchars($ched['learning_outcome'] ?? ''); ?>
            </div>
            <?php if(!empty($ched['primary_resource'])):
              $pres = $ched['primary_resource'];
            ?>
            <div style="margin-top:4px;color:#0f172a;">
              <strong>CHED Verified Resource:</strong> <?php echo htmlspecialchars($pres['resource_title'] ?? ''); ?>
              <span style="color:#64748b;">(<?php echo htmlspecialchars($pres['provider'] ?? ''); ?>)</span>
              <?php if(!empty($pres['recommended_practice'])): ?>
              &bull; <em>Action: <?php echo htmlspecialchars($pres['recommended_practice']); ?></em>
              <?php endif; ?>
            </div>
            <?php endif; ?>
          </div>
          <?php elseif(!empty($ched['fallback_note'])): ?>
          <div style="background:#ffffff;border:1px solid #e2e8f0;border-radius:8px;padding:6px 10px;margin-top:6px;font-size:11px;color:#64748b;">
            <i class="fa fa-info-circle"></i> <?php echo htmlspecialchars($ched['fallback_note']); ?>
          </div>
          <?php endif; ?>
        </div>

        <!-- Metrics grid -->
        <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(150px, 1fr));gap:10px;margin-bottom:14px;">
          <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:10px 14px;text-align:center;">
            <div style="font-size:10px;font-weight:700;color:#64748b;text-transform:uppercase;margin-bottom:4px;"><i class="fa fa-tachometer"></i> Current Mastery</div>
            <div style="font-size:22px;font-weight:800;color:<?php echo $aspPriClr; ?>;"><?php echo $asp['current_mastery'] ?? $asp['baseline_score'] ?? '--'; ?>%</div>
          </div>
          <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:10px 14px;text-align:center;">
            <div style="font-size:10px;font-weight:700;color:#64748b;text-transform:uppercase;margin-bottom:4px;"><i class="fa fa-flag-checkered"></i> Target Score</div>
            <div style="font-size:22px;font-weight:800;color:#10b981;"><?php echo $asp['target_score'] ?? 80; ?>%</div>
          </div>
          <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:10px 14px;text-align:center;">
            <div style="font-size:10px;font-weight:700;color:#64748b;text-transform:uppercase;margin-bottom:4px;"><i class="fa fa-clock-o"></i> Schedule</div>
            <div style="font-size:14px;font-weight:800;color:#0f172a;"><?php echo htmlspecialchars($asp['schedule'] ?? ($asp['recommended_hours'] ?? 2.5) . ' hrs/day, ' . ($asp['recommended_days'] ?? 4) . ' days'); ?></div>
          </div>
          <?php if(!empty($asp['completion_rate'])): ?>
          <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:10px 14px;text-align:center;">
            <div style="font-size:10px;font-weight:700;color:#64748b;text-transform:uppercase;margin-bottom:4px;"><i class="fa fa-check-circle"></i> Completed</div>
            <div style="font-size:22px;font-weight:800;color:#6366f1;"><?php echo $asp['completion_rate']; ?>%</div>
          </div>
          <?php endif; ?>
        </div>

        <!-- Connected Instructor Module Card -->
        <?php if(!empty($asp['connected_module'])): 
          $cMod = $asp['connected_module'];
        ?>
        <div style="background:#fff;border:1.5px solid #c7d2fe;border-radius:12px;padding:12px 16px;margin-bottom:14px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;">
          <div style="display:flex;align-items:center;gap:12px;flex:1;min-width:240px;">
            <div style="width:38px;height:38px;border-radius:10px;background:#ede9fe;color:#4f46e5;display:flex;align-items:center;justify-content:center;font-size:16px;flex-shrink:0;">
              <i class="fa fa-book"></i>
            </div>
            <div>
              <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                <span style="font-size:9.5px;font-weight:800;background:#4f46e5;color:#fff;padding:2px 7px;border-radius:4px;letter-spacing:0.5px;">CONNECTED INSTRUCTOR MODULE</span>
                <?php if(!empty($cMod['filename'])): ?>
                <span style="font-size:11px;color:#64748b;font-weight:600;"><i class="fa fa-file-text-o"></i> <?php echo htmlspecialchars($cMod['filename']); ?></span>
                <?php endif; ?>
              </div>
              <div style="font-size:13.5px;font-weight:800;color:#0f172a;margin-top:2px;">
                <?php echo htmlspecialchars($cMod['title']); ?>
              </div>
            </div>
          </div>
          <div>
            <a href="module_view?id=<?php echo $cMod['id']; ?>" target="_blank" class="btn-back" style="font-size:11.5px;padding:6px 12px;color:#4f46e5;border-color:#c7d2fe;">
              <i class="fa fa-external-link"></i> View Uploaded Material
            </a>
          </div>
        </div>
        <?php endif; ?>

        <!-- Diagnostic Quiz Weak Spot Tracker -->
        <?php if(!empty($asp['weak_spot_analysis'])): 
          $ws = $asp['weak_spot_analysis'];
        ?>
        <div style="background:#fff;border:1.5px solid #fed7aa;border-left:5px solid #f97316;border-radius:12px;padding:12px 16px;margin-bottom:14px;">
          <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;margin-bottom:6px;">
            <div style="display:flex;align-items:center;gap:8px;">
              <div style="width:26px;height:26px;border-radius:6px;background:#ffedd5;color:#ea580c;display:flex;align-items:center;justify-content:center;font-size:12px;"><i class="fa fa-crosshairs"></i></div>
              <span style="font-size:11px;font-weight:800;color:#9a3412;text-transform:uppercase;letter-spacing:0.5px;">Diagnostic Quiz Weak-Spot Tracker</span>
            </div>
            <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
              <span style="font-size:10.5px;font-weight:800;background:#ffedd5;color:#c2410c;padding:2px 8px;border-radius:99px;">Current: <?php echo $ws['score']; ?>%</span>
              <span style="font-size:10.5px;font-weight:800;background:#fef3c7;color:#b45309;padding:2px 8px;border-radius:99px;">Target: <?php echo $ws['target']; ?>%</span>
              <span style="font-size:10.5px;font-weight:800;background:#fee2e2;color:#b91c1c;padding:2px 8px;border-radius:99px;">Gap: <?php echo $ws['gap']; ?> pts</span>
            </div>
          </div>
          <div style="font-size:12px;color:#334155;line-height:1.5;">
            <?php echo htmlspecialchars($asp['why_low'] ?? $ws['summary']); ?>
          </div>
          <?php if(!empty($asp['missed_items'])): ?>
          <div style="margin-top:8px;display:flex;flex-direction:column;gap:6px;">
            <?php foreach(array_slice($asp['missed_items'], 0, 5) as $missedItem): ?>
            <div style="font-size:12px;color:#334155;line-height:1.45;">
              <strong><?php echo htmlspecialchars($missedItem['question_text'] ?? 'Question'); ?></strong><br>
              You selected <strong><?php echo htmlspecialchars($missedItem['student_choice'] ?? 'no answer'); ?></strong>.
              Correct answer: <strong><?php echo htmlspecialchars($missedItem['correct_answer_text'] ?? ($missedItem['correct_concept'] ?? '')); ?></strong>
            </div>
            <?php endforeach; ?>
          </div>
          <?php endif; ?>
          <?php if(!empty($ws['quiz_id'])): ?>
          <div style="margin-top:8px;padding-top:6px;border-top:1px dashed #fed7aa;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;">
            <span style="font-size:11px;color:#7c2d12;font-weight:700;"><i class="fa fa-question-circle"></i> Connected Assessment: <strong><?php echo htmlspecialchars($ws['quiz_title']); ?></strong></span>
            <a href="quiz_view?id=<?php echo $ws['quiz_id']; ?>" style="font-size:11px;font-weight:700;color:#c2410c;text-decoration:none;"><i class="fa fa-eye"></i> View Quiz Details &rarr;</a>
          </div>
          <?php endif; ?>
        </div>
        <?php endif; ?>

        <!-- ML Recommendation Steps -->
        <?php if(!empty($asp['day_by_day_plan'])): ?>
        <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:14px 16px;margin-bottom:12px;">
          <div style="font-size:11px;font-weight:800;color:#475569;text-transform:uppercase;letter-spacing:.4px;margin-bottom:10px;">
            <i class="fa fa-tasks" style="color:#10b981;"></i> ML Recommendation Steps (Connected to Uploaded Modules &amp; Quizzes)
          </div>
          <div style="display:flex;flex-direction:column;gap:8px;">
            <?php foreach($asp['day_by_day_plan'] as $idx => $act):
              $actType  = $act['activity_type'] ?? 'TARGETED_PRACTICE';
              $sBadge   = $act['step_badge'] ?? ('STEP ' . ($act['step_number'] ?? ($idx + 1)));
              $actColor = $actType === 'MODULE_REVIEW' ? '#4f46e5' : ($actType === 'REASSESSMENT' ? '#10b981' : '#d97706');
              $actBg    = $actType === 'MODULE_REVIEW' ? '#ede9fe' : ($actType === 'REASSESSMENT' ? '#dcfce7' : '#fffbeb');
              $actIcon  = $actType === 'MODULE_REVIEW' ? 'fa-book' : ($actType === 'REASSESSMENT' ? 'fa-bullseye' : 'fa-pencil');
              $isDone   = !empty($act['completed']);
            ?>
            <div style="display:flex;align-items:center;gap:10px;padding:10px 14px;background:<?php echo $isDone ? '#f0fdf4' : '#fff'; ?>;border:1px solid <?php echo $isDone ? '#bbf7d0' : '#e2e8f0'; ?>;border-radius:8px;">
              <div style="width:32px;height:32px;border-radius:8px;background:<?php echo $actBg; ?>;color:<?php echo $actColor; ?>;display:flex;align-items:center;justify-content:center;font-size:13px;flex-shrink:0;">
                <i class="fa <?php echo $actIcon; ?>"></i>
              </div>
              <div style="flex:1;min-width:0;">
                <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                  <strong style="font-size:12.5px;color:<?php echo $isDone ? '#166534' : '#0f172a'; ?>;<?php echo $isDone ? 'text-decoration:line-through;opacity:.7;' : ''; ?>">
                    <?php echo htmlspecialchars($act['title']); ?>
                  </strong>
                  <span style="font-size:9.5px;font-weight:800;background:<?php echo $actBg; ?>;color:<?php echo $actColor; ?>;padding:2px 6px;border-radius:4px;">
                    <?php echo htmlspecialchars($sBadge); ?>
                  </span>
                  <span style="font-size:10.5px;color:#64748b;"><i class="fa fa-clock-o"></i> ~<?php echo $act['estimated_minutes'] ?? 35; ?> mins</span>
                </div>
                <div style="font-size:11px;color:#475569;margin-top:2px;white-space:pre-wrap;">
                  <?php echo htmlspecialchars($act['description']); ?>
                </div>
              </div>
              <div style="display:flex;align-items:center;gap:6px;flex-shrink:0;">
                <?php if(!empty($act['module_id']) && ($act['activity_type'] ?? '') !== 'REASSESSMENT'): ?>
                <a href="module_view?id=<?php echo (int)$act['module_id']; ?>" target="_blank" style="font-size:10.5px;font-weight:700;color:#4f46e5;text-decoration:none;padding:3px 8px;background:#fff;border:1px solid #c7d2fe;border-radius:4px;"><i class="fa fa-book"></i> Module</a>
                <?php endif; ?>
                <?php if($isDone): ?>
                <span style="color:#16a34a;font-size:15px;" title="Completed"><i class="fa fa-check-circle"></i></span>
                <?php else: ?>
                <span style="color:#cbd5e1;font-size:15px;" title="Pending"><i class="fa fa-circle-o"></i></span>
                <?php endif; ?>
              </div>
            </div>
            <?php endforeach; ?>
          </div>
        </div>
        <?php endif; ?>

        <!-- Teacher Remarks -->
        <?php if($isTeacherApproved && !empty($tRev['teacher_remarks'])): ?>
        <div style="background:#f0fdf4;border:1px solid #bbf7d0;border-left:4px solid #10b981;border-radius:8px;padding:10px 14px;">
          <div style="font-size:10.5px;font-weight:800;color:#166534;text-transform:uppercase;margin-bottom:4px;"><i class="fa fa-comment"></i> Teacher Guidance</div>
          <div style="font-size:12px;color:#334155;"><?php echo htmlspecialchars($tRev['teacher_remarks']); ?></div>
        </div>
        <?php endif; ?>
      </div>
    </div>
    <?php endif; ?>

    <!-- â”€â”€ LIVE STUDY PLAN RECORDS (from DB) â”€â”€ -->
    <?php if(!empty($livePlans)): ?>
    <div style="margin-bottom:14px;">
      <h3 style="font-size:15px;font-weight:800;color:#0f172a;margin:0 0 4px;"><i class="fa fa-tasks" style="color:#10b981;margin-right:6px;"></i>Study Plan Records</h3>
      <p style="font-size:12px;color:#64748b;margin:0 0 12px;">All active and completed personalized learning plans from the system.</p>
      <div style="display:flex;flex-direction:column;gap:12px;">
        <?php foreach($livePlans as $lp):
          $lpPri    = strtoupper($lp['priority'] ?? 'MEDIUM');
          $lpNeed   = ucwords(strtolower(str_replace('_', ' ', $lp['learning_need'] ?? 'REINFORCEMENT')));
          $lpStatus = $lp['status'] ?? 'NOT_STARTED';
          $lpColor  = $lpPri === 'HIGH' ? '#dc2626' : ($lpPri === 'MEDIUM' ? '#d97706' : '#16a34a');
          $lpBg     = $lpPri === 'HIGH' ? '#fef2f2' : ($lpPri === 'MEDIUM' ? '#fffbeb' : '#f0fdf4');
          $lpBorder = $lpPri === 'HIGH' ? '#fecaca' : ($lpPri === 'MEDIUM' ? '#fde68a' : '#bbf7d0');
          $statusColor = $lpStatus === 'COMPLETED' ? '#166534' : ($lpStatus === 'IN_PROGRESS' ? '#4f46e5' : ($lpStatus === 'ABANDONED' ? '#991b1b' : '#475569'));
          $statusBg    = $lpStatus === 'COMPLETED' ? '#dcfce7' : ($lpStatus === 'IN_PROGRESS' ? '#ede9fe' : ($lpStatus === 'ABANDONED' ? '#fee2e2' : '#f1f5f9'));
          $currD = $currentScores[strtolower(trim($lp['topic_name']))] ?? null;
          $compRate = floatval($lp['completion_rate'] ?? 0);
          $teaApproved = !empty($lp['teacher_action']) && in_array($lp['teacher_action'], ['approved', 'modified']);
        ?>
        <div style="background:#fff;border-radius:14px;border:1px solid #e2e8f0;overflow:hidden;box-shadow:0 2px 6px rgba(0,0,0,.03);">
          <!-- Plan Header -->
          <div style="padding:12px 18px;border-bottom:1px solid #f1f5f9;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;">
            <div style="display:flex;align-items:center;gap:10px;">
              <div style="width:38px;height:38px;border-radius:10px;background:<?php echo $lpBg; ?>;color:<?php echo $lpColor; ?>;display:flex;align-items:center;justify-content:center;font-size:15px;flex-shrink:0;">
                <i class="fa fa-bullseye"></i>
              </div>
              <div>
                <div style="font-size:14px;font-weight:800;color:#0f172a;"><?php echo htmlspecialchars($lp['topic_name']); ?></div>
                <div style="font-size:11px;color:#64748b;margin-top:2px;">
                  <i class="fa fa-book"></i> <?php echo htmlspecialchars($lp['class_name']); ?>
                  <?php if($lp['subject']): ?> â€” <?php echo htmlspecialchars($lp['subject']); ?><?php endif; ?>
                  &bull; <i class="fa fa-calendar"></i> <?php echo date('M j, Y', strtotime($lp['created_at'])); ?>
                </div>
              </div>
            </div>
            <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
              <span style="background:<?php echo $lpBg; ?>;color:<?php echo $lpColor; ?>;border:1px solid <?php echo $lpBorder; ?>;padding:3px 9px;border-radius:99px;font-size:10.5px;font-weight:800;"><?php echo $lpPri; ?> PRIORITY</span>
              <span style="background:<?php echo $statusBg; ?>;color:<?php echo $statusColor; ?>;padding:3px 9px;border-radius:99px;font-size:10.5px;font-weight:700;"><?php echo ucwords(strtolower(str_replace('_', ' ', $lpStatus))); ?></span>
              <?php if($teaApproved): ?>
              <span style="background:#166534;color:#fff;padding:3px 9px;border-radius:99px;font-size:10.5px;font-weight:700;"><i class="fa fa-check"></i> <?php echo ucfirst($lp['teacher_action']); ?></span>
              <?php endif; ?>
            </div>
          </div>

          <!-- Plan Body -->
          <div style="padding:14px 18px;">
            <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(140px, 1fr));gap:10px;margin-bottom:12px;">
              <div style="text-align:center;background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:10px;">
                <div style="font-size:10px;font-weight:700;color:#64748b;text-transform:uppercase;margin-bottom:3px;">Baseline Score</div>
                <div style="font-size:20px;font-weight:800;color:<?php echo $lpColor; ?>;"><?php echo round($lp['baseline_score'] ?? 0, 1); ?>%</div>
              </div>
              <div style="text-align:center;background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:10px;">
                <div style="font-size:10px;font-weight:700;color:#64748b;text-transform:uppercase;margin-bottom:3px;">Target Score</div>
                <div style="font-size:20px;font-weight:800;color:#10b981;"><?php echo round($lp['target_score'] ?? 80, 1); ?>%</div>
              </div>
              <?php if($currD !== null): ?>
              <div style="text-align:center;background:#ede9fe;border:1px solid #c4b5fd;border-radius:10px;padding:10px;">
                <div style="font-size:10px;font-weight:700;color:#5b21b6;text-transform:uppercase;margin-bottom:3px;"><i class="fa fa-line-chart"></i> Current Score</div>
                <div style="font-size:20px;font-weight:800;color:#4f46e5;"><?php echo $currD['score']; ?>%</div>
              </div>
              <?php endif; ?>
              <div style="text-align:center;background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:10px;">
                <div style="font-size:10px;font-weight:700;color:#64748b;text-transform:uppercase;margin-bottom:3px;">Schedule</div>
                <div style="font-size:13px;font-weight:800;color:#0f172a;"><?php echo $lp['recommended_hours'] ?? 2.5; ?>h/day &times; <?php echo $lp['recommended_days'] ?? 4; ?>d</div>
              </div>
            </div>

            <!-- Progress bar -->
            <?php if($lp['activities_total'] > 0): ?>
            <div style="margin-bottom:10px;">
              <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:5px;">
                <span style="font-size:11px;font-weight:700;color:#334155;"><i class="fa fa-tasks"></i> Activity Completion</span>
                <span style="font-size:11px;font-weight:800;color:#4f46e5;"><?php echo $lp['activities_completed']; ?>/<?php echo $lp['activities_total']; ?> (<?php echo $compRate; ?>%)</span>
              </div>
              <div style="height:8px;background:#e2e8f0;border-radius:99px;overflow:hidden;">
                <div style="height:100%;background:linear-gradient(90deg,#6366f1,#10b981);border-radius:99px;width:<?php echo $compRate; ?>%;transition:width .4s;"></div>
              </div>
            </div>
            <?php endif; ?>

            <!-- Learning Need & Objective -->
            <div style="display:flex;flex-wrap:wrap;gap:8px;margin-bottom:10px;">
              <span style="background:#eff6ff;color:#1d4ed8;border:1px solid #bfdbfe;padding:3px 10px;border-radius:6px;font-size:11px;font-weight:700;">
                <i class="fa fa-book"></i> <?php echo $lpNeed; ?>
              </span>
              <?php if(!empty($lp['model_confidence'])): ?>
              <span style="background:#f0fdf4;color:#166534;border:1px solid #bbf7d0;padding:3px 10px;border-radius:6px;font-size:11px;font-weight:700;">
                <i class="fa fa-magic"></i> Confidence: <?php echo $lp['model_confidence']; ?>%
              </span>
              <?php endif; ?>
            </div>

            <?php if(!empty($lp['learning_objective'])): ?>
            <div style="font-size:11.5px;color:#334155;line-height:1.5;background:#f8fafc;border-left:3px solid #6366f1;padding:8px 12px;border-radius:4px;margin-bottom:8px;">
              <strong>Objective:</strong> <?php echo htmlspecialchars($lp['learning_objective']); ?>
            </div>
            <?php endif; ?>

            <!-- Teacher Decision -->
            <?php if($teaApproved && !empty($lp['teacher_remarks'])): ?>
            <div style="background:#f0fdf4;border:1px solid #bbf7d0;border-left:4px solid #10b981;border-radius:8px;padding:8px 12px;margin-bottom:8px;">
              <div style="font-size:10px;font-weight:800;color:#166534;text-transform:uppercase;margin-bottom:3px;"><i class="fa fa-comment"></i> Teacher Remarks</div>
              <div style="font-size:11.5px;color:#334155;"><?php echo htmlspecialchars($lp['teacher_remarks']); ?></div>
              <?php if(!empty($lp['reviewed_at'])): ?>
              <div style="font-size:10px;color:#64748b;margin-top:3px;"><i class="fa fa-clock-o"></i> Reviewed: <?php echo date('M j, Y \a\t g:i A', strtotime($lp['reviewed_at'])); ?></div>
              <?php endif; ?>
            </div>
            <?php endif; ?>

            <!-- Measured Outcome -->
            <?php if(!empty($lp['post_score'])): ?>
            <div style="background:#f0fdf4;border:1px solid #bbf7d0;border-radius:10px;padding:10px 14px;">
              <div style="font-size:10.5px;font-weight:800;color:#166534;text-transform:uppercase;margin-bottom:6px;"><i class="fa fa-bar-chart"></i> Measured Learning Outcome</div>
              <div style="display:flex;flex-wrap:wrap;gap:10px;">
                <span style="font-size:11.5px;color:#334155;"><strong>Pre-Score:</strong> <?php echo round($lp['pre_score'], 1); ?>%</span>
                <span style="font-size:11.5px;color:#334155;">&rarr;</span>
                <span style="font-size:11.5px;color:#166534;font-weight:800;"><strong>Post-Score:</strong> <?php echo round($lp['post_score'], 1); ?>%</span>
                <?php if(!empty($lp['improvement'])): ?>
                <span style="background:#dcfce7;color:#166534;padding:2px 8px;border-radius:5px;font-size:11px;font-weight:800;">+<?php echo round($lp['improvement'], 1); ?>% Improvement</span>
                <?php endif; ?>
                <?php if(!empty($lp['target_achieved'])): ?>
                <span style="background:#166534;color:#fff;padding:2px 8px;border-radius:5px;font-size:11px;font-weight:700;"><i class="fa fa-check"></i> Target Achieved</span>
                <?php endif; ?>
              </div>
            </div>
            <?php endif; ?>
          </div>
        </div>
        <?php endforeach; ?>
      </div>
    </div>
    <?php endif; ?>

    <!-- â”€â”€ CURRENT TOPIC PERFORMANCE â”€â”€ -->
    <?php if(!empty($currentScores)): ?>
    <div class="sp-card" style="margin-bottom:18px;">
      <div class="sp-card-hdr">
        <h4><i class="fa fa-bar-chart" style="color:#6366f1;"></i> Current Topic Performance</h4>
        <span style="font-size:11.5px;color:#64748b;"><?php echo count($currentScores); ?> topic<?php echo count($currentScores) !== 1 ? 's' : ''; ?> tracked</span>
      </div>
      <div class="sp-card-body" style="padding:14px 18px;">
        <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:10px;">
          <?php foreach($currentScores as $tKey => $td):
            $ts = $td['score'];
            $tClr = $ts < 50 ? '#dc2626' : ($ts < 75 ? '#d97706' : '#16a34a');
            $tBg  = $ts < 50 ? '#fef2f2' : ($ts < 75 ? '#fffbeb' : '#f0fdf4');
            $tLabel = $ts < 50 ? 'Critical' : ($ts < 65 ? 'Needs Help' : ($ts < 80 ? 'Developing' : 'Mastered'));
          ?>
          <div style="background:<?php echo $tBg; ?>;border:1px solid <?php echo $ts < 50 ? '#fecaca' : ($ts < 75 ? '#fde68a' : '#bbf7d0'); ?>;border-radius:10px;padding:10px 14px;">
            <div style="font-size:11.5px;font-weight:700;color:#0f172a;margin-bottom:6px;line-height:1.3;"><?php echo htmlspecialchars(ucwords($tKey)); ?></div>
            <div style="display:flex;align-items:center;justify-content:space-between;gap:6px;">
              <div>
                <div style="font-size:20px;font-weight:800;color:<?php echo $tClr; ?>;"><?php echo $ts; ?>%</div>
                <div style="font-size:10px;color:#64748b;"><?php echo $td['attempts']; ?> attempt<?php echo $td['attempts'] !== 1 ? 's' : ''; ?></div>
              </div>
              <span style="font-size:9.5px;font-weight:800;color:<?php echo $tClr; ?>;background:#fff;padding:2px 7px;border-radius:4px;border:1px solid <?php echo $ts < 50 ? '#fecaca' : ($ts < 75 ? '#fde68a' : '#bbf7d0'); ?>;"><?php echo $tLabel; ?></span>
            </div>
            <div style="height:5px;background:rgba(0,0,0,0.06);border-radius:99px;margin-top:7px;overflow:hidden;">
              <div style="height:100%;background:<?php echo $tClr; ?>;border-radius:99px;width:<?php echo min(100, $ts); ?>%;"></div>
            </div>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>
    <?php endif; ?>

    <!-- â”€â”€ HISTORY SNAPSHOTS (from student_study_plan_history) â”€â”€ -->
    <?php if(!empty($studyPlanHistory)): ?>
    <div style="margin-bottom:14px;">
      <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:12px;flex-wrap:wrap;gap:8px;">
        <div>
          <h3 style="font-size:15px;font-weight:800;color:#0f172a;margin:0;"><i class="fa fa-history" style="color:#6366f1;margin-right:6px;"></i>Historical Snapshots</h3>
          <p style="font-size:12px;color:#64748b;margin:2px 0 0;">Archived diagnostic snapshots from student dashboard visits.</p>
        </div>
        <span style="background:#ede9fe;color:#5b21b6;padding:4px 12px;border-radius:99px;font-size:12px;font-weight:700;"><?php echo $historyCount; ?> Snapshot<?php echo $historyCount !== 1 ? 's' : ''; ?></span>
      </div>
      <div style="display:flex;flex-direction:column;gap:14px;">
        <?php foreach($studyPlanHistory as $idx => $record):
          $rDate     = date('F j, Y \a\t g:i A', strtotime($record['created_at']));
          $rRisk     = $record['overall_risk'] ?: 'on_track';
          $rScore    = intval($record['risk_score']);
          $riskBadge = [
            'on_track'  => ['bg'=>'#dcfce7','color'=>'#166534','border'=>'#bbf7d0','label'=>'On Track'],
            'attention' => ['bg'=>'#fef3c7','color'=>'#92400e','border'=>'#fde68a','label'=>'Needs Attention'],
            'at_risk'   => ['bg'=>'#ffedd5','color'=>'#9a3412','border'=>'#fed7aa','label'=>'At Risk'],
            'high_risk' => ['bg'=>'#fee2e2','color'=>'#991b1b','border'=>'#fecaca','label'=>'High Risk'],
          ][$rRisk] ?? ['bg'=>'#f1f5f9','color'=>'#475569','border'=>'#e2e8f0','label'=>ucwords($rRisk)];
          $quote = $record['quote'] ?? null;
          $items = $record['topic_items'] ?? [];
        ?>
        <div class="hist-card">
          <div class="hist-hdr">
            <div style="display:flex;align-items:center;gap:10px;">
              <div style="width:32px;height:32px;border-radius:9px;background:#e0e7ff;color:#4f46e5;display:flex;align-items:center;justify-content:center;font-size:12px;font-weight:800;flex-shrink:0;">
                #<?php echo $historyCount - $idx; ?>
              </div>
              <div>
                <div style="font-size:13px;font-weight:800;color:#0f172a;display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                  <i class="fa fa-calendar" style="color:#6366f1;"></i> <?php echo $rDate; ?>
                  <?php if($idx === 0): ?>
                  <span style="background:#dcfce7;color:#166534;font-size:9px;font-weight:800;padding:2px 6px;border-radius:4px;text-transform:uppercase;">Latest</span>
                  <?php endif; ?>
                </div>
                <div style="font-size:11px;color:#64748b;margin-top:2px;">
                  <?php echo count($items); ?> Focus Recommendation<?php echo count($items) !== 1 ? 's' : ''; ?>
                </div>
              </div>
            </div>
            <span style="background:<?php echo $riskBadge['bg']; ?>;color:<?php echo $riskBadge['color']; ?>;border:1px solid <?php echo $riskBadge['border']; ?>;padding:4px 12px;border-radius:99px;font-size:11.5px;font-weight:700;">
              <i class="fa fa-shield"></i> <?php echo $riskBadge['label']; ?> &bull; Risk: <?php echo $rScore; ?>/100
            </span>
          </div>

          <div class="hist-body">
            <?php if(!empty($quote)): ?>
            <div style="background:<?php echo $quote['bg'] ?? '#fffbeb'; ?>;border:1px solid <?php echo $quote['border'] ?? '#fde68a'; ?>;border-left:4px solid <?php echo $quote['color'] ?? '#f59e0b'; ?>;border-radius:10px;padding:10px 14px;margin-bottom:12px;">
              <strong style="font-size:12px;color:#0f172a;"><?php echo $quote['title'] ?? 'AI Diagnostic Coach'; ?></strong>
              <div style="font-size:11.5px;color:#334155;margin-top:4px;line-height:1.5;"><?php echo $quote['message'] ?? ''; ?></div>
            </div>
            <?php endif; ?>

            <?php if(!empty($items)): ?>
            <div style="display:flex;flex-direction:column;gap:10px;">
              <?php foreach($items as $item):
                $iScore  = $item['score_pct'] ?? null;
                $iTopic  = $item['topic'] ?? '';
                $iTitle  = $item['title'] ?? ($iTopic ? 'Focus: ' . $iTopic : 'Study Recommendation');
                $currD2  = !empty($iTopic) ? ($currentScores[strtolower(trim($iTopic))] ?? null) : null;
              ?>
              <div style="background:#f8fafc;border:1px solid #e2e8f0;border-left:4px solid #6366f1;border-radius:8px;padding:12px 14px;">
                <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:6px;margin-bottom:6px;">
                  <strong style="font-size:13px;color:#0f172a;"><?php echo htmlspecialchars($iTitle); ?></strong>
                  <div style="display:flex;gap:5px;flex-wrap:wrap;">
                    <?php if($iScore !== null): ?>
                    <span style="font-size:11px;font-weight:800;background:<?php echo $iScore<50?'#fee2e2':($iScore<75?'#fef3c7':'#dcfce7'); ?>;color:<?php echo $iScore<50?'#991b1b':($iScore<75?'#92400e':'#166534'); ?>;padding:3px 8px;border-radius:99px;">
                      Snapshot: <?php echo $iScore; ?>%
                    </span>
                    <?php endif; ?>
                    <?php if($currD2 !== null): ?>
                    <span style="font-size:11px;font-weight:700;background:#ede9fe;color:#5b21b6;padding:3px 8px;border-radius:99px;border:1px solid #c4b5fd;">
                      <i class="fa fa-line-chart"></i> Now: <?php echo $currD2['score']; ?>%
                    </span>
                    <?php endif; ?>
                  </div>
                </div>
                <div style="display:grid;grid-template-columns:repeat(3,1fr);gap:6px;">
                  <div style="background:#fff;border:1px solid #e2e8f0;border-radius:6px;padding:6px 8px;text-align:center;font-size:10px;font-weight:700;color:#4f46e5;"><i class="fa fa-book"></i><br>Phase 1: Study</div>
                  <div style="background:#fff;border:1px solid #e2e8f0;border-radius:6px;padding:6px 8px;text-align:center;font-size:10px;font-weight:700;color:#d97706;"><i class="fa fa-pencil"></i><br>Phase 2: Practice</div>
                  <div style="background:#fff;border:1px solid #e2e8f0;border-radius:6px;padding:6px 8px;text-align:center;font-size:10px;font-weight:700;color:#10b981;"><i class="fa fa-bullseye"></i><br>Phase 3: Master</div>
                </div>
              </div>
              <?php endforeach; ?>
            </div>
            <?php else: ?>
            <p style="font-size:12px;color:#64748b;margin:0;">No specific topic recommendations recorded in this snapshot.</p>
            <?php endif; ?>
          </div>
        </div>
        <?php endforeach; ?>
      </div>
    </div>
    <?php endif; ?>

    <!-- â”€â”€ NO DATA STATE â”€â”€ Only shown if truly nothing exists -->
    <?php if(!$hasAnyData && empty($currentScores)): ?>
    <div style="text-align:center;padding:56px 20px;background:#fff;border-radius:16px;border:1px solid #e2e8f0;">
      <div style="width:60px;height:60px;border-radius:50%;background:#ede9fe;color:#6366f1;display:inline-flex;align-items:center;justify-content:center;font-size:24px;margin-bottom:14px;">
        <i class="fa fa-graduation-cap"></i>
      </div>
      <h4 style="font-size:16px;font-weight:700;color:#0f172a;margin-bottom:8px;">No Study Plan Data Yet</h4>
      <p style="font-size:13px;color:#64748b;max-width:480px;margin:0 auto 16px;">
        <?php echo htmlspecialchars($student['first_name']); ?>'s study plan will appear here once they take quizzes or complete assessments in their class.
      </p>
      <a href="<?php echo htmlspecialchars($backUrl); ?>" class="btn-back" style="display:inline-flex;">
        <i class="fa fa-arrow-left"></i> Back to Analytics
      </a>
    </div>
    <?php endif; ?>

  </div>
  <footer style="text-align:center;padding:14px;font-size:11px;color:#94a3b8;border-top:1px solid #e2e8f0;background:#fff;margin-top:auto;">
    CenLearn &mdash; Teacher Study Plan Viewer
  </footer>
</div>

<script src="bower_components/jquery/dist/jquery.min.js"></script>
<script src="bower_components/bootstrap/dist/js/bootstrap.min.js"></script>
<script>
function openSidebar(){ document.getElementById('sidebar').classList.add('open'); document.getElementById('sidebarOverlay').classList.add('active'); }
function closeSidebar(){ document.getElementById('sidebar').classList.remove('open'); document.getElementById('sidebarOverlay').classList.remove('active'); }
</script>
</body>
</html>
