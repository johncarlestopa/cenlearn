<?php
include '../includes/session.php';
include '../includes/conn.php';
include '../shared/analytics_engine.php';

$uc = $conn->real_escape_string($user['user_code']);

// Ensure user profile details
$uq = $conn->query("SELECT * FROM users WHERE user_code='$uc'");
if ($uq && $uq->num_rows > 0) {
    $user = array_merge($user, $uq->fetch_assoc());
}
$user['program_code'] = $user['program_code'] ?? '';
$user['section']      = $user['section'] ?? '';
$user['year_level']   = $user['year_level'] ?? '';

// Load historical study plan snapshots
$studyPlanHistory = cenlearn_get_study_plan_history($conn, $uc);
$historyCount     = count($studyPlanHistory);


// Load all enrolled active classes for class switcher
$enrolledClasses = [];
$ecQ = $conn->query("
    SELECT c.id, c.class_name, c.subject
    FROM class_members cm
    JOIN classes c ON cm.class_id = c.id
    WHERE cm.user_code = '$uc' AND (c.is_archived = 0 OR c.is_archived IS NULL)
    ORDER BY c.class_name ASC
");
if ($ecQ) {
    while ($ec = $ecQ->fetch_assoc()) $enrolledClasses[] = $ec;
}

// Load active AI study plan (scoped by class_id if provided)
$studentClassId = intval($_GET['class_id'] ?? 0);
if (!$studentClassId && !empty($enrolledClasses)) {
    // Prefer class with active study plan record
    $activePlanClassQ = $conn->query("
        SELECT class_id FROM study_plan_records 
        WHERE student_code='$uc' AND status IN ('NOT_STARTED', 'IN_PROGRESS') 
        ORDER BY id DESC LIMIT 1
    ");
    if ($activePlanClassQ && ($apcRow = $activePlanClassQ->fetch_assoc())) {
        $studentClassId = intval($apcRow['class_id']);
    } else {
        $studentClassId = intval($enrolledClasses[0]['id']);
    }
}
$activeAiStudyPlan = $studentClassId ? cenlearn_get_ai_study_plan($conn, $studentClassId, $uc) : null;

// Also fetch current topic performance for longitudinal comparison (active classes only)
$currentTopicsRes = $conn->query("
    SELECT tp.topic,
           ROUND((tp.total_points_earned / NULLIF(tp.total_points_available,0)) * 100, 1) AS current_pct,
           tp.attempts
    FROM topic_performance tp
    JOIN classes c ON tp.class_id = c.id
    WHERE tp.student_code = '$uc' AND tp.total_points_available > 0
      AND (c.is_archived = 0 OR c.is_archived IS NULL)
");
$currentScores = [];
if ($currentTopicsRes) {
    while ($ctr = $currentTopicsRes->fetch_assoc()) {
        $currentScores[strtolower(trim($ctr['topic']))] = [
            'score'    => floatval($ctr['current_pct']),
            'attempts' => intval($ctr['attempts'])
        ];
    }
}

$initials = strtoupper(substr($user['first_name'],0,1).substr($user['last_name'],0,1));
$fullName = trim($user['first_name'].' '.($user['middle_name']?$user['middle_name'][0].'. ':'').$user['last_name']);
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
  <link rel="stylesheet" href="dist/css/cenlearn.css?v=3.0">
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="dist/css/cenlearn-student-ui.css?v=1.2">
  <style>
    * { box-sizing: border-box; }
    html, body { margin: 0; padding: 0; overflow-x: hidden; font-family: 'Inter', sans-serif; background: #f0f4f8; color: #1e293b; }
    
    /* Sidebar */
    .sd-sidebar {
      position: fixed; top: 0; left: 0; width: 260px; height: 100vh;
      background: linear-gradient(180deg, #0c1a2e 0%, #0f2d4a 55%, #0f5f80 100%);
      display: flex; flex-direction: column; z-index: 200;
      transition: transform .3s cubic-bezier(.4,0,.2,1);
      transform: translateX(-260px);
    }
    .sd-sidebar.open { transform: translateX(0); }
    @media(min-width:901px){ .sd-sidebar { transform: translateX(0); } }
    .sb-brand { padding: 26px 22px 18px; border-bottom: 1px solid rgba(255,255,255,.08); }
    .sb-logo { width: 40px; height: 40px; border-radius: 10px; background: linear-gradient(135deg, #1792bb, #0f5f80); display: inline-flex; align-items: center; justify-content: center; margin-bottom: 10px; box-shadow: 0 4px 12px rgba(23,146,187,.4); }
    .sb-logo i { color: #fff; font-size: 17px; }
    .sb-brand h2 { color: #fff; font-size: 19px; font-weight: 800; margin: 0; }
    .sb-brand h2 span { color: #38bdf8; }
    .sb-brand p { color: rgba(255,255,255,.35); font-size: 10px; margin: 2px 0 0; }
    .sb-nav { flex: 1; padding: 14px 0; overflow-y: auto; }
    .sb-section { padding: 8px 22px 4px; font-size: 9px; font-weight: 700; color: rgba(255,255,255,.25); letter-spacing: 1.4px; text-transform: uppercase; }
    .sb-nav ul { list-style: none; margin: 0; padding: 0; }
    .sb-nav li a { display: flex; align-items: center; gap: 11px; padding: 10px 22px; color: rgba(255,255,255,.6); text-decoration: none; font-size: 13px; font-weight: 500; transition: all .2s; border-left: 3px solid transparent; }
    .sb-nav li a:hover { background: rgba(255,255,255,.07); color: #fff; }
    .sb-nav li.active a { background: rgba(56,189,248,.12); color: #fff; border-left-color: #38bdf8; }
    .sb-nav li a i { width: 17px; text-align: center; font-size: 14px; }

    /* Main Area */
    .sd-main { margin-left: 0; min-height: 100vh; display: flex; flex-direction: column; }
    @media(min-width:901px){ .sd-main { margin-left: 260px; } }
    .sd-topbar { background: #fff; padding: 0 28px; height: 64px; display: flex; align-items: center; justify-content: space-between; border-bottom: 1px solid #e2e8f0; position: sticky; top: 0; z-index: 50; box-shadow: 0 1px 4px rgba(0,0,0,.04); }
    .sd-topbar-title h3 { font-size: 16px; font-weight: 800; color: #0f172a; margin: 0; }
    .sd-topbar-title p { font-size: 12px; color: #64748b; margin: 0; }
    .btn-primary-sm { display: inline-flex; align-items: center; gap: 6px; padding: 7px 14px; background: linear-gradient(135deg, #1792bb, #0f5f80); color: #fff; border: none; border-radius: 8px; font-size: 12px; font-weight: 600; cursor: pointer; text-decoration: none; transition: all .2s; }
    .btn-primary-sm:hover { opacity: .9; color: #fff; transform: translateY(-1px); }

    .sd-content { padding: 24px 28px 40px; flex: 1; }

    /* Hero Banner */
    .hero-banner {
      background: linear-gradient(135deg, #4f46e5 0%, #3b82f6 100%);
      border-radius: 16px; padding: 24px 28px; color: #fff; margin-bottom: 24px;
      box-shadow: 0 4px 16px rgba(79,70,229,0.18); display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 16px;
    }
    .hero-banner h2 { font-size: 20px; font-weight: 800; margin: 0 0 6px; color: #fff; }
    .hero-banner p { font-size: 13px; color: rgba(255,255,255,0.88); margin: 0; max-width: 620px; line-height: 1.5; }

    /* Snapshot Card */
    .history-card {
      background: #fff; border-radius: 16px; border: 1px solid #e2e8f0;
      margin-bottom: 20px; overflow: hidden; box-shadow: 0 2px 8px rgba(0,0,0,0.03);
      transition: box-shadow 0.2s;
    }
    .history-card:hover { box-shadow: 0 6px 16px rgba(0,0,0,0.06); }
    .history-header {
      padding: 16px 20px; background: #fff; border-bottom: 1px solid #f1f5f9;
      display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px;
    }
    .history-body { padding: 20px; }

    @media print {
      .sd-sidebar, .sd-topbar, .no-print { display: none !important; }
      .sd-main { margin-left: 0 !important; }
      .history-card { break-inside: avoid; border: 1px solid #ccc !important; }
    }
  </style>
</head>
<body class="stu-ui">

<div class="cl-sidebar-overlay" id="sidebarOverlay" onclick="closeSidebar()"></div>

<aside class="stu-sb" id="sidebar">
  <div class="stu-sb-brand">
    <div class="stu-sb-logo" style="background:transparent;box-shadow:none;"><img src="<?php echo cenlearn_base_url(); ?>/dist/img/cenlearn_logo.png" alt="CenLearn Logo" style="width:100%;height:100%;object-fit:contain;border-radius:50%;display:block;"></div>
    <h2>Cen<span>Learn</span></h2>
  </div>
  <p class="stu-sb-tag">Learning Management System</p>
  <nav class="stu-sb-nav">
    <div class="stu-sb-sec">Student Menu</div>
    <ul>
      <li><a href="dashboard"><i class="fa fa-th-large"></i> Dashboard</a></li>
      <li><a href="classes"><i class="fa fa-book"></i> My Classes</a></li>
      <li><a href="meeting_room"><i class="fa fa-video-camera"></i> Meeting Room</a></li>
      <li><a href="quizzes"><i class="fa fa-question-circle"></i> My Quizzes</a></li>
      <li class="active"><a href="study_plan_history"><i class="fa fa-history"></i> Study Plan History</a></li>
      <li><a href="grades"><i class="fa fa-bar-chart"></i> Grades</a></li>
    </ul>
  </nav>
  <div class="stu-sb-foot">
    <div class="stu-sb-user">
      <div class="stu-sb-av"><?php echo $initials; ?></div>
      <div class="stu-sb-meta">
        <strong><?php echo htmlspecialchars($fullName); ?></strong>
        <span>Student</span>
      </div>
    </div>
    <a href="logout" class="stu-sb-out"><i class="fa fa-sign-out"></i> Sign Out</a>
  </div>
</aside>

<div class="sd-main">
  <header class="sd-topbar">
    <div style="display:flex;align-items:center;gap:12px;">
      <button class="cl-hamburger" onclick="openSidebar()" aria-label="Menu"><i class="fa fa-bars"></i></button>
      <div class="sd-topbar-title">
        <h3>Study Plan &amp; Recommendations History</h3>
        <p>Student Code: <?php echo htmlspecialchars($uc); ?> &bull; <?php echo htmlspecialchars($fullName); ?></p>
      </div>
    </div>
    <div style="display:flex;align-items:center;gap:8px;">
      <a href="dashboard" class="btn-primary-sm" style="background:#fff;color:#4f46e5;border:1.5px solid #c7d2fe;">
        <i class="fa fa-arrow-left"></i> Dashboard
      </a>
      <button type="button" class="btn-primary-sm" onclick="window.print()" style="background:linear-gradient(135deg,#4f46e5,#3b82f6);">
        <i class="fa fa-print"></i> Print Report
      </button>
    </div>
  </header>

  <div class="sd-content">

    <!-- Hero Banner -->
    <div class="hero-banner">
      <div>
        <h2><i class="fa fa-history" style="margin-right:8px;"></i> Historical Study Plans &amp; Learning Guidance</h2>
        <p>
          CenLearn automatically captures diagnostic snapshots as you complete assessments, quizzes, and learning modules. 
          Use this archive to evaluate your progress, verify topic remediation, and maintain your academic trajectory.
        </p>
      </div>
      <div style="background:rgba(255,255,255,0.18);padding:10px 18px;border-radius:12px;backdrop-filter:blur(6px);text-align:center;">
        <span style="font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:0.5px;opacity:0.9;">Total Snapshots</span>
        <strong style="display:block;font-size:24px;font-weight:800;"><?php echo $historyCount; ?></strong>
      </div>
    </div>

    <!-- ── CLASS SELECTOR / SWITCHER ── -->
    <?php if(count($enrolledClasses) > 1): ?>
    <div style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:12px 18px;margin-bottom:20px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;box-shadow:0 2px 6px rgba(0,0,0,0.02);">
      <div style="display:flex;align-items:center;gap:10px;">
        <div style="width:34px;height:34px;border-radius:8px;background:#eef2ff;color:#4f46e5;display:flex;align-items:center;justify-content:center;font-size:15px;flex-shrink:0;">
          <i class="fa fa-book"></i>
        </div>
        <div>
          <div style="font-size:10px;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:0.5px;">Enrolled Class</div>
          <div style="font-size:13.5px;font-weight:800;color:#0f172a;">Select Class to View Study Plan &amp; Recommendations</div>
        </div>
      </div>
      <div>
        <select onchange="location.href='study_plan_history?class_id='+this.value" style="padding:8px 14px;border-radius:8px;border:1.5px solid #cbd5e1;font-size:13px;font-weight:700;color:#0f172a;background:#fff;cursor:pointer;outline:none;">
          <?php foreach($enrolledClasses as $ec): ?>
            <option value="<?php echo $ec['id']; ?>" <?php echo ($ec['id'] == $studentClassId) ? 'selected' : ''; ?>>
              <?php echo htmlspecialchars($ec['class_name'] . ($ec['subject'] ? ' (' . $ec['subject'] . ')' : '')); ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
    </div>
    <?php endif; ?>

    <!-- ── ACTIVE PERSONALIZED STUDY PLAN ── -->
    <?php if(!empty($activeAiStudyPlan)):
      $asp = $activeAiStudyPlan;
      $aspPri = strtoupper($asp['priority'] ?? 'MEDIUM');
      $aspPriClr = $aspPri === 'HIGH' ? '#dc2626' : ($aspPri === 'MEDIUM' ? '#d97706' : '#16a34a');
      $aspPriBg = $aspPri === 'HIGH' ? '#fef2f2' : ($aspPri === 'MEDIUM' ? '#fffbeb' : '#f0fdf4');
      $aspPriBorder = $aspPri === 'HIGH' ? '#fecaca' : ($aspPri === 'MEDIUM' ? '#fde68a' : '#bbf7d0');
      $tRev = $asp['teacher_review'] ?? [];
      $isTeacherApproved = !empty($tRev['teacher_action']) && in_array($tRev['teacher_action'], ['approved', 'modified']);
      $whyText = !empty($tRev['teacher_remarks'])
        ? htmlspecialchars($tRev['teacher_remarks'])
        : "Your recent performance indicates that this topic needs additional practice.";
    ?>
    <div style="border-radius:14px;border:1.5px solid <?php echo $aspPriBorder; ?>;background:<?php echo $aspPriBg; ?>;padding:18px 20px;margin-bottom:24px;box-shadow:0 4px 14px rgba(0,0,0,0.03);">
      <div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:10px;margin-bottom:12px;">
        <div>
          <div style="font-size:10.5px;font-weight:800;color:<?php echo $aspPriClr; ?>;letter-spacing:1px;text-transform:uppercase;">
            <i class="fa fa-graduation-cap"></i> ACTIVE PERSONALIZED STUDY PLAN
          </div>
          <h3 style="margin:4px 0 0;font-size:18px;font-weight:800;color:#0f172a;">
            Focus Topic: <?php echo htmlspecialchars($asp['focus_topic'] ?? 'General Concepts'); ?>
          </h3>
        </div>
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
          <span style="background:#fff;color:<?php echo $aspPriClr; ?>;border:1.5px solid <?php echo $aspPriBorder; ?>;padding:3px 12px;border-radius:99px;font-size:11px;font-weight:800;letter-spacing:.5px;">
            Priority: <?php echo $aspPri; ?>
          </span>
          <?php if($isTeacherApproved): ?>
          <span style="background:#166534;color:#fff;padding:3px 10px;border-radius:99px;font-size:11px;font-weight:700;">
            <i class="fa fa-check-circle"></i> Teacher-Approved
          </span>
          <?php else: ?>
          <span style="background:#e0e7ff;color:#3730a3;padding:3px 10px;border-radius:99px;font-size:11px;font-weight:700;">
            <i class="fa fa-magic"></i> AI Baseline Recommendation
          </span>
          <?php endif; ?>
        </div>
      </div>

      <!-- ML Recommendation Contribution & CHED Alignment Indicator -->
      <?php
        $mlUsed = !empty($asp['ml_used']) || (isset($asp['model_version']) && strtolower((string)$asp['model_version']) !== 'quiz-diagnosis' && strtolower((string)$asp['model_version']) !== '');
        $mlPct = isset($asp['ml_contribution_pct']) ? floatval($asp['ml_contribution_pct']) : ($mlUsed ? (function_exists('cenlearn_compute_individual_ml_contribution') ? cenlearn_compute_individual_ml_contribution($asp) : 85.0) : 0.0);
        if ($mlPct == 50.0 && function_exists('cenlearn_compute_individual_ml_contribution')) {
            $mlPct = cenlearn_compute_individual_ml_contribution($asp);
        }
        if ($mlPct > 0) {
            $mlUsed = true;
        }
        $mConf = isset($asp['model_confidence']) && $asp['model_confidence'] !== null ? (floatval($asp['model_confidence']) <= 1.0 ? round(floatval($asp['model_confidence']) * 100, 1) : round(floatval($asp['model_confidence']), 1)) : null;
        $mAcc = isset($asp['model_accuracy_benchmark']) && $asp['model_accuracy_benchmark'] !== null ? floatval($asp['model_accuracy_benchmark']) : null;
        $ched = $asp['ched_alignment'] ?? null;
        $hasChed = !empty($ched) && !empty($ched['matched']);
        $resSource = $asp['resource_source'] ?? ($hasChed ? 'ched_verified' : (!empty($asp['connected_module']) ? 'class_module' : 'fallback'));
      ?>
      <div style="background:#ffffff;border:1px solid #e2e8f0;border-left:4px solid #4f46e5;border-radius:10px;padding:12px 16px;margin-bottom:14px;">
        <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;margin-bottom:8px;">
          <div style="font-size:11.5px;font-weight:800;color:#0f172a;display:flex;align-items:center;gap:6px;">
            <i class="fa fa-cogs" style="color:#4f46e5;"></i> RECOMMENDATION INTELLIGENCE ATTRIBUTION
          </div>
          <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
            <?php if($mlUsed && $mlPct > 0): ?>
              <span style="background:#eef2ff;color:#3730a3;border:1px solid #c7d2fe;padding:2px 8px;border-radius:6px;font-size:11px;font-weight:700;">
                ML-Assisted Recommendation
              </span>
              <span style="background:#ede9fe;color:#5b21b6;border:1px solid #ddd6fe;padding:2px 8px;border-radius:6px;font-size:11px;font-weight:700;">
                ML Contribution: <?php echo $mlPct; ?>%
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
            
            <?php if(!empty($asp['connected_module']) || $resSource === 'class_module'): ?>
              <span style="background:#f0fdf4;color:#166534;border:1px solid #bbf7d0;padding:2px 8px;border-radius:6px;font-size:11px;font-weight:700;">
                Class Module Matched
              </span>
            <?php endif; ?>
          </div>
        </div>

        <!-- Green Progress Bar for Machine Learning Contribution -->
        <?php if($mlUsed && $mlPct > 0): ?>
        <div style="margin: 8px 0 10px; padding: 10px 14px; background: #f0fdf4; border: 1px solid #bbf7d0; border-radius: 8px;">
          <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom: 6px; flex-wrap:wrap; gap:6px;">
            <span style="font-size: 11.5px; font-weight: 800; color: #166534; letter-spacing: 0.3px;">
              MACHINE LEARNING CONTRIBUTION: <span style="font-size: 13px; color: #047857;"><?php echo $mlPct; ?>%</span>
            </span>
            <span style="font-size: 11px; color: #15803d; font-weight: 600;">
              Decision weight: <?php echo $mlPct; ?>% Supervised ML + <?php echo round(max(0, 100.0 - $mlPct), 1); ?>% Authentic LMS Quiz Evidence
            </span>
          </div>
          <div style="width: 100%; height: 8px; background: #dcfce7; border-radius: 99px; overflow: hidden;">
            <div style="width: <?php echo min(100, $mlPct); ?>%; height: 100%; background: linear-gradient(90deg, #10b981 0%, #059669 100%); border-radius: 99px;"></div>
          </div>
        </div>
        <?php else: ?>
        <div style="margin: 8px 0 10px; padding: 8px 12px; background: #f8fafc; border: 1px solid #cbd5e1; border-radius: 8px; font-size: 11.5px; color: #475569;">
          <strong>Recommendation Pipeline:</strong> Rule-Based Diagnostic Fallback (0% ML). The ML service is currently offline or the plan was synthesized purely via deterministic quiz heuristics.
        </div>
        <?php endif; ?>

        <div style="font-size:12px;color:#334155;line-height:1.45;">
          <?php echo cenlearn_format_evidence_basis($asp['reason'] ?? $asp['why_low'] ?? 'Based on authentic student quiz performance.'); ?>
        </div>
      </div>

      <div style="font-size:12.5px;color:#334155;line-height:1.5;margin-bottom:14px;">
        <strong>Why:</strong> <?php echo $whyText; ?>
      </div>

      <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(200px, 1fr));gap:12px;margin-bottom:14px;">
        <div style="background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:10px 14px;">
          <div style="font-size:10.5px;font-weight:700;color:#64748b;text-transform:uppercase;"><i class="fa fa-clock-o"></i> Study Schedule</div>
          <div style="font-size:14px;font-weight:800;color:#0f172a;margin-top:2px;"><?php echo htmlspecialchars($asp['schedule'] ?? '2.5 hours/day, 4 days/week'); ?></div>
        </div>
        <div style="background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:10px 14px;">
          <div style="font-size:10.5px;font-weight:700;color:#64748b;text-transform:uppercase;"><i class="fa fa-bullseye"></i> Expected Objective</div>
          <div style="font-size:12px;font-weight:700;color:#0f172a;margin-top:2px;"><?php echo htmlspecialchars($asp['objective'] ?? 'Improve mastery of the identified weak topic.'); ?></div>
        </div>
      </div>

      <div style="background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:12px 16px;">
        <div style="font-size:11px;font-weight:800;color:#475569;text-transform:uppercase;letter-spacing:.5px;margin-bottom:8px;">
          <i class="fa fa-list-ol" style="color:#6366f1;"></i> Activities Sequence: Review &rarr; Practice &rarr; Quiz &rarr; Review Mistakes
        </div>
        <ol style="margin:0;padding-left:20px;font-size:12px;color:#334155;line-height:1.6;">
          <?php foreach(($asp['study_plan'] ?? []) as $step): ?>
            <li><?php echo htmlspecialchars($step); ?></li>
          <?php endforeach; ?>
        </ol>
      </div>
    </div>
    <?php endif; ?>

    <?php if(empty($studyPlanHistory)): ?>
    <div style="text-align:center;padding:56px 20px;background:#fff;border-radius:16px;border:1px solid #e2e8f0;">
      <div style="width:64px;height:64px;border-radius:50%;background:#ede9fe;color:#6366f1;display:inline-flex;align-items:center;justify-content:center;font-size:26px;margin-bottom:14px;">
        <i class="fa fa-calendar-o"></i>
      </div>
      <h4 style="font-size:17px;font-weight:700;color:#0f172a;margin-bottom:6px;">No Historical Study Plans Recorded</h4>
      <p style="font-size:13px;color:#64748b;max-width:460px;margin:0 auto 16px;">
        Once you take quizzes and engage with subject modules, your personalized study plan snapshots will be automatically archived here.
      </p>
      <a href="dashboard" class="btn-primary-sm" style="background:#4f46e5;color:#fff;">
        <i class="fa fa-th-large"></i> Go to Dashboard
      </a>
    </div>
    <?php else: ?>

    <!-- Timeline of Historical Snapshots -->
    <div style="display:flex;flex-direction:column;gap:20px;">
      <?php foreach($studyPlanHistory as $idx => $record):
        $rDate = date('F j, Y \a\t g:i A', strtotime($record['created_at']));
        $rRisk = $record['overall_risk'] ?: 'on_track';
        $rScore = intval($record['risk_score']);
        $riskBadge = [
          'on_track'  => ['bg'=>'#dcfce7','color'=>'#166534','border'=>'#bbf7d0','label'=>'On Track'],
          'attention' => ['bg'=>'#fef3c7','color'=>'#92400e','border'=>'#fde68a','label'=>'Needs Attention'],
          'at_risk'   => ['bg'=>'#ffedd5','color'=>'#9a3412','border'=>'#fed7aa','label'=>'At Risk'],
          'high_risk' => ['bg'=>'#fee2e2','color'=>'#991b1b','border'=>'#fecaca','label'=>'High Risk'],
        ][$rRisk] ?? ['bg'=>'#f1f5f9','color'=>'#475569','border'=>'#e2e8f0','label'=>ucwords($rRisk)];

        $quote = $record['quote'] ?? null;
        $items = $record['topic_items'] ?? [];
      ?>
      <div class="history-card">
        
        <!-- Snapshot Header Bar -->
        <div class="history-header">
          <div style="display:flex;align-items:center;gap:12px;">
            <div style="width:34px;height:34px;border-radius:10px;background:#e0e7ff;color:#4f46e5;display:flex;align-items:center;justify-content:center;font-size:13px;font-weight:800;">
              #<?php echo $historyCount - $idx; ?>
            </div>
            <div>
              <div style="font-size:14px;font-weight:800;color:#0f172a;display:flex;align-items:center;gap:8px;">
                <i class="fa fa-calendar" style="color:#6366f1;"></i> <?php echo $rDate; ?>
                <?php if($idx === 0): ?>
                <span style="background:#dcfce7;color:#166534;font-size:10px;font-weight:800;padding:2px 8px;border-radius:6px;text-transform:uppercase;">
                  Latest Active Plan
                </span>
                <?php endif; ?>
              </div>
              <div style="font-size:11.5px;color:#64748b;margin-top:2px;">
                Archived Study Plan Snapshot &bull; <?php echo count($items); ?> Focus Recommendation<?php echo count($items)!==1?'s':''; ?>
              </div>
            </div>
          </div>

          <div style="display:flex;align-items:center;gap:10px;">
            <span style="background:<?php echo $riskBadge['bg']; ?>;color:<?php echo $riskBadge['color']; ?>;border:1px solid <?php echo $riskBadge['border']; ?>;padding:4px 12px;border-radius:99px;font-size:12px;font-weight:700;">
              <i class="fa fa-shield"></i> <?php echo $riskBadge['label']; ?> (Risk Score: <?php echo $rScore; ?>/100)
            </span>
          </div>
        </div>

        <!-- Snapshot Content Body -->
        <div class="history-body">
          
          <!-- Historical AI Coach Guidance Message -->
          <?php if(!empty($quote)): ?>
          <div style="background:<?php echo $quote['bg'] ?? '#fffbeb'; ?>;border:1px solid <?php echo $quote['border'] ?? '#fde68a'; ?>;border-left:4px solid <?php echo $quote['color'] ?? '#f59e0b'; ?>;border-radius:12px;padding:14px 18px;margin-bottom:18px;display:flex;align-items:flex-start;gap:12px;">
            <i class="fa <?php echo $quote['icon'] ?? 'fa-graduation-cap'; ?>" style="color:<?php echo $quote['color'] ?? '#f59e0b'; ?>;font-size:18px;margin-top:2px;"></i>
            <div style="flex:1;">
              <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;margin-bottom:5px;">
                <strong style="font-size:13px;color:#0f172a;"><?php echo $quote['title'] ?? 'AI Diagnostic Coach'; ?></strong>
                <span style="font-size:11px;font-weight:800;color:<?php echo $quote['color'] ?? '#f59e0b'; ?>;background:#fff;padding:2px 8px;border-radius:99px;border:1px solid <?php echo $quote['border'] ?? '#fde68a'; ?>;">
                  <?php echo htmlspecialchars($quote['badge'] ?? ''); ?>
                </span>
              </div>
              <div style="font-size:12.5px;color:#334155;line-height:1.5;">
                <?php echo $quote['message'] ?? ''; ?>
              </div>
              <?php if(!empty($quote['action'])): ?>
              <div style="font-size:11.5px;color:#475569;margin-top:6px;font-weight:600;">
                <i class="fa fa-arrow-circle-right" style="color:<?php echo $quote['color'] ?? '#f59e0b'; ?>;"></i> <?php echo $quote['action']; ?>
              </div>
              <?php endif; ?>
            </div>
          </div>
          <?php endif; ?>

          <!-- Recommendations list -->
          <?php if(!empty($items)): ?>
          <div style="display:flex;flex-direction:column;gap:14px;">
            <?php foreach($items as $iIdx => $item):
              $iScore = $item['score_pct'] ?? null;
              $iTopic = $item['topic'] ?? '';
              $iSubj  = $item['subject'] ?? ($item['class_name'] ?? '');
              $iTitle = $item['title'] ?? ($iTopic ? 'Improve: '.$iTopic : 'Study Recommendation');
              $iDesc  = $item['desc'] ?? '';
              $iStd   = $item['standard_ref'] ?? null;
              $primaryMod = $item['primary_module'] ?? (!empty($item['modules'][0]) ? $item['modules'][0] : null);

              // Compare with current topic performance if available
              $currData = !empty($iTopic) ? ($currentScores[strtolower(trim($iTopic))] ?? null) : null;
            ?>
            <div style="background:#f8fafc;border:1px solid #e2e8f0;border-left:4px solid #6366f1;border-radius:12px;padding:16px 18px;">
              
              <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;margin-bottom:8px;">
                <div style="font-size:14px;font-weight:800;color:#0f172a;">
                  <?php echo $iTitle; ?>
                </div>
                <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                  <?php if($iScore !== null): ?>
                  <span style="font-size:11.5px;font-weight:800;background:<?php echo $iScore < 50 ? '#fee2e2' : ($iScore < 75 ? '#fef3c7' : '#dcfce7'); ?>;color:<?php echo $iScore < 50 ? '#991b1b' : ($iScore < 75 ? '#92400e' : '#166534'); ?>;padding:3px 10px;border-radius:99px;">
                    Snapshot Score: <?php echo $iScore; ?>% <?php echo $iScore < 75 ? '(Developing)' : '(Mastered)'; ?>
                  </span>
                  <?php endif; ?>

                  <?php if($currData !== null): ?>
                  <span style="font-size:11.5px;font-weight:700;background:#ede9fe;color:#5b21b6;padding:3px 10px;border-radius:99px;border:1px solid #c4b5fd;">
                    <i class="fa fa-line-chart"></i> Latest Performance: <?php echo $currData['score']; ?>% (<?php echo $currData['attempts']; ?> attempts)
                  </span>
                  <?php endif; ?>
                </div>
              </div>

              <?php if(!empty($item['situational_quote'])): ?>
              <div style="background:#fff;border-left:3px solid #6366f1;border-radius:6px;padding:6px 12px;margin-bottom:8px;font-size:11.5px;color:#4338ca;font-style:italic;">
                <i class="fa fa-quote-left" style="font-size:10px;opacity:0.6;"></i> <?php echo htmlspecialchars($item['situational_quote']); ?> <i class="fa fa-quote-right" style="font-size:10px;opacity:0.6;"></i>
              </div>
              <?php endif; ?>

              <!-- Archived Missed Quiz Questions Breakdown -->
              <?php if(!empty($item['missed_quiz_items'])):
                $hMissed = $item['missed_quiz_items'];
              ?>
              <div style="background:#fff;border:1px solid #fed7aa;border-left:3.5px solid #f97316;border-radius:8px;padding:8px 12px;margin-bottom:10px;">
                <div style="font-size:11px;font-weight:800;color:#9a3412;text-transform:uppercase;margin-bottom:5px;">
                  <i class="fa fa-list-alt"></i> Inside Quiz Take: Questions &amp; Concepts to Improve (<?php echo count($hMissed); ?> items):
                </div>
                <div style="display:flex;flex-direction:column;gap:5px;">
                  <?php foreach(array_slice($hMissed, 0, 3) as $hm): ?>
                  <div style="font-size:11px;color:#334155;">
                    <strong>Q<?php echo $hm['q_num']; ?>. <?php echo htmlspecialchars($hm['question_text']); ?></strong>
                    <span style="color:#b45309;margin-left:4px;">You selected <?php echo htmlspecialchars($hm['student_choice'] ?? 'no answer'); ?>.</span>
                    <span style="color:#15803d;margin-left:4px;">&rarr; Correct: <em><?php echo htmlspecialchars($hm['correct_answer_text'] ?? ($hm['correct_concept'] ?? '')); ?></em></span>
                  </div>
                  <?php endforeach; ?>
                </div>
              </div>
              <?php endif; ?>

              <p style="font-size:12.5px;color:#475569;margin-bottom:12px;line-height:1.5;">
                <?php echo $iDesc; ?>
              </p>

              <!-- Phased Guidance Breakdown -->
              <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(200px, 1fr));gap:10px;margin-top:10px;">
                <div style="background:#fff;border:1px solid #e2e8f0;border-radius:9px;padding:10px 12px;">
                  <strong style="color:#4f46e5;font-size:10.5px;text-transform:uppercase;letter-spacing:0.4px;display:block;margin-bottom:4px;">
                    <i class="fa fa-book"></i> Phase 1: Module Study
                  </strong>
                  <div style="font-size:11.5px;color:#334155;line-height:1.4;">
                    <?php if($primaryMod): ?>
                      Module: <strong><?php echo htmlspecialchars($primaryMod['title']); ?></strong>
                    <?php else: ?>
                      Teacher learning module review
                    <?php endif; ?>
                  </div>
                </div>

                <div style="background:#fff;border:1px solid #e2e8f0;border-radius:9px;padding:10px 12px;">
                  <strong style="color:#d97706;font-size:10.5px;text-transform:uppercase;letter-spacing:0.4px;display:block;margin-bottom:4px;">
                    <i class="fa fa-pencil"></i> Phase 2: Practice Retake
                  </strong>
                  <div style="font-size:11.5px;color:#334155;line-height:1.4;">
                    Analyze error patterns &amp; retake assessment
                  </div>
                </div>

                <div style="background:#fff;border:1px solid #e2e8f0;border-radius:9px;padding:10px 12px;">
                  <strong style="color:#10b981;font-size:10.5px;text-transform:uppercase;letter-spacing:0.4px;display:block;margin-bottom:4px;">
                    <i class="fa fa-bullseye"></i> Phase 3: Mastery Target
                  </strong>
                  <div style="font-size:11.5px;color:#334155;line-height:1.4;">
                    Attain &ge; 75% standard proficiency
                  </div>
                </div>
              </div>

              <!-- Action Steps Roadmap if available -->
              <?php if(!empty($item['action_steps'])): ?>
              <div style="background:#fff;border:1px solid #e2e8f0;border-radius:8px;padding:10px 12px;margin-top:10px;">
                <div style="font-size:10px;font-weight:800;color:#0f172a;text-transform:uppercase;margin-bottom:5px;">
                  <i class="fa fa-road" style="color:#6366f1;"></i> Recommended Action Steps:
                </div>
                <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(180px, 1fr));gap:6px;">
                  <?php foreach($item['action_steps'] as $ast): ?>
                  <div style="font-size:11px;color:#334155;background:#f8fafc;padding:5px 8px;border-radius:5px;border:1px solid #e2e8f0;">
                    <strong>Step <?php echo $ast['step']; ?>:</strong> <?php echo htmlspecialchars($ast['title']); ?>
                  </div>
                  <?php endforeach; ?>
                </div>
              </div>
              <?php endif; ?>

              <?php if(!empty($iStd) && !empty($iStd['bloom_level'])): ?>
              <div style="margin-top:10px;font-size:11px;color:#6366f1;background:#ede9fe;padding:5px 10px;border-radius:7px;display:inline-flex;align-items:center;gap:6px;">
                <i class="fa fa-bookmark"></i> Standard Aligned: <strong><?php echo htmlspecialchars($iStd['bloom_level']); ?></strong> &bull; <?php echo htmlspecialchars($iStd['standard_code'] ?? ''); ?>
              </div>
              <?php endif; ?>

            </div>
            <?php endforeach; ?>
          </div>
          <?php endif; ?>

        </div>
      </div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>

  </div>
  <footer class="stu-footer">&copy; <?php echo date('Y'); ?> CenLearn LMS. All rights reserved.</footer>
</div>

<script src="bower_components/jquery/dist/jquery.min.js"></script>
<script src="bower_components/bootstrap/dist/js/bootstrap.min.js"></script>
<script>
function openSidebar(){ document.getElementById('sidebar').classList.add('open'); document.getElementById('sidebarOverlay').classList.add('active'); }
function closeSidebar(){ document.getElementById('sidebar').classList.remove('open'); document.getElementById('sidebarOverlay').classList.remove('active'); }
</script>
</body>
</html>
