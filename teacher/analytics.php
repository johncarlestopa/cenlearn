<?php
include '../includes/session.php';
include '../includes/conn.php';
include '../shared/analytics_engine.php';

if(strtoupper($user['user_group']) !== 'TEACHER') {
    header('location: ../student/dashboard.php'); exit;
}

$tc = $conn->real_escape_string($user['user_code']);

// Get teacher's classes
$classesQ = $conn->query("
    SELECT c.id, c.class_name, c.subject, c.section, c.year_level, c.program_code,
           (SELECT COUNT(*) FROM class_members cm WHERE cm.class_id=c.id AND cm.user_code!=c.teacher_code) AS student_count
    FROM classes c
    WHERE c.teacher_code='$tc' AND (c.is_archived=0 OR c.is_archived IS NULL)
    ORDER BY c.created_at DESC
");
$classes = [];
while($c = $classesQ->fetch_assoc()) $classes[] = $c;

// Selected class
$selectedId = intval($_GET['class_id'] ?? ($classes[0]['id'] ?? 0));
$selectedClass = null;
foreach($classes as $c) { if((int)$c['id'] === $selectedId) { $selectedClass = $c; break; } }

// Compute analytics for selected class
$students = $selectedId ? cenlearn_class_analytics($conn, $selectedId) : [];

// Summary counts
$onTrack   = count(array_filter($students, fn($s) => $s['level']==='on_track'));
$attention = count(array_filter($students, fn($s) => $s['level']==='attention'));
$atRisk    = count(array_filter($students, fn($s) => $s['level']==='at_risk'));
$highRisk  = count(array_filter($students, fn($s) => $s['level']==='high_risk'));
$total     = count($students);
$avgScore  = $total > 0 ? round(array_sum(array_column($students,'score')) / $total) : 0;

// Pending inbox badge
$pendingBadge = $conn->query("SELECT COUNT(*) AS c FROM class_confirmations cc JOIN classes c ON cc.class_id=c.id WHERE c.teacher_code='$tc' AND cc.status='pending' AND (c.is_archived=0 OR c.is_archived IS NULL)");
$pendingBadgeCount = $pendingBadge ? (int)$pendingBadge->fetch_assoc()['c'] : 0;

$initials = strtoupper(substr($user['first_name'],0,1).substr($user['last_name'],0,1));
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>CenLearn — Predictive Analytics</title>
  <link rel="stylesheet" href="../bower_components/bootstrap/dist/css/bootstrap.min.css">
  <link rel="stylesheet" href="../bower_components/font-awesome/css/font-awesome.min.css">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="../dist/css/cenlearn.css">
  <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
  <style>
    *,*::before,*::after{box-sizing:border-box;}
    body{font-family:'Inter',sans-serif;background:#f0f4f8;margin:0;color:#1e293b;}
    /* Sidebar */
    .td-sidebar{position:fixed;top:0;left:0;width:260px;height:100vh;background:linear-gradient(180deg,#0a1f0f 0%,#0d3320 55%,#065f46 100%);display:flex;flex-direction:column;z-index:200;transition:transform .3s;}
    .sb-brand{padding:22px 20px 16px;border-bottom:1px solid rgba(255,255,255,.07);}
    .sb-logo{width:40px;height:40px;border-radius:10px;background:linear-gradient(135deg,#10b981,#059669);display:inline-flex;align-items:center;justify-content:center;margin-bottom:8px;box-shadow:0 4px 14px rgba(16,185,129,.4);}
    .sb-logo i{color:#fff;font-size:17px;}
    .sb-brand h2{color:#fff;font-size:18px;font-weight:800;margin:0;}
    .sb-brand h2 span{color:#34d399;}
    .sb-brand p{color:rgba(255,255,255,.3);font-size:10px;margin:2px 0 0;}
    .sb-nav{flex:1;padding:10px 0;overflow-y:auto;}
    .sb-section{padding:10px 20px 4px;font-size:9px;font-weight:700;color:rgba(255,255,255,.22);letter-spacing:1.5px;text-transform:uppercase;}
    .sb-nav ul{list-style:none;margin:0;padding:0;}
    .sb-nav li a{display:flex;align-items:center;gap:10px;padding:10px 20px;color:rgba(255,255,255,.55);text-decoration:none;font-size:13px;font-weight:500;transition:all .18s;border-left:3px solid transparent;}
    .sb-nav li a:hover{background:rgba(255,255,255,.06);color:#fff;}
    .sb-nav li.active a{background:rgba(52,211,153,.12);color:#fff;border-left-color:#34d399;}
    .sb-nav li a i{width:16px;text-align:center;font-size:13px;}
    .sb-footer{padding:14px 20px;border-top:1px solid rgba(255,255,255,.07);}
    .sb-user{display:flex;align-items:center;gap:10px;margin-bottom:10px;}
    .sb-av{width:36px;height:36px;border-radius:9px;background:linear-gradient(135deg,#10b981,#059669);display:flex;align-items:center;justify-content:center;font-size:13px;font-weight:800;color:#fff;flex-shrink:0;}
    .sb-meta strong{display:block;color:#fff;font-size:12px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:160px;}
    .sb-meta span{color:rgba(255,255,255,.38);font-size:10px;}
    .sb-out{display:flex;align-items:center;justify-content:center;gap:6px;padding:8px;width:100%;background:rgba(255,255,255,.06);color:rgba(255,255,255,.55);border:1px solid rgba(255,255,255,.1);border-radius:8px;font-size:12px;font-weight:500;text-decoration:none;transition:all .18s;}
    .sb-out:hover{background:rgba(255,255,255,.12);color:#fff;}
    /* Layout */
    .an-main{margin-left:260px;min-height:100vh;display:flex;flex-direction:column;}
    .an-topbar{background:#fff;padding:0 28px;height:62px;display:flex;align-items:center;justify-content:space-between;border-bottom:1px solid #e2e8f0;position:sticky;top:0;z-index:50;box-shadow:0 1px 4px rgba(0,0,0,.04);}
    .an-topbar h3{font-size:16px;font-weight:700;color:#0f172a;margin:0;}
    .an-topbar p{font-size:12px;color:#64748b;margin:0;}
    .an-content{padding:26px 28px 60px;flex:1;}
    /* Hero */
    .an-hero{background:linear-gradient(135deg,#0a1f0f 0%,#10b981 100%);border-radius:20px;padding:26px 32px;margin-bottom:26px;position:relative;overflow:hidden;display:flex;align-items:center;justify-content:space-between;gap:20px;}
    .an-hero::before{content:'';position:absolute;top:-50px;right:-50px;width:220px;height:220px;border-radius:50%;background:rgba(255,255,255,.05);}
    .an-hero::after{content:'';position:absolute;bottom:-60px;right:100px;width:160px;height:160px;border-radius:50%;background:rgba(255,255,255,.04);}
    .an-hero-text h2{color:#fff;font-size:22px;font-weight:800;margin:0 0 6px;}
    .an-hero-text p{color:rgba(255,255,255,.65);font-size:13px;margin:0;}
    .an-hero-icon{width:64px;height:64px;border-radius:18px;background:rgba(255,255,255,.12);display:flex;align-items:center;justify-content:center;flex-shrink:0;position:relative;z-index:1;}
    .an-hero-icon i{font-size:26px;color:#fff;}
    /* Class selector */
    .class-selector{background:#fff;border:1px solid #e2e8f0;border-radius:14px;padding:16px 20px;margin-bottom:24px;display:flex;align-items:center;gap:14px;flex-wrap:wrap;}
    .class-selector label{font-size:12px;font-weight:700;color:#374151;white-space:nowrap;}
    .class-selector select{flex:1;min-width:200px;padding:9px 13px;border:1.5px solid #e2e8f0;border-radius:9px;font-size:13px;font-family:'Inter',sans-serif;color:#1e293b;background:#f9fafb;cursor:pointer;}
    .class-selector select:focus{outline:none;border-color:#10b981;}
    /* Summary cards */
    .summary-grid{display:grid;grid-template-columns:repeat(5,1fr);gap:14px;margin-bottom:26px;}
    .sum-card{background:#fff;border:1px solid #e2e8f0;border-radius:16px;padding:18px 16px;text-align:center;transition:box-shadow .2s,transform .2s;}
    .sum-card:hover{box-shadow:0 6px 20px rgba(0,0,0,.08);transform:translateY(-2px);}
    .sum-card .sc-num{font-size:32px;font-weight:800;line-height:1;margin-bottom:4px;}
    .sum-card .sc-lbl{font-size:11px;font-weight:600;color:#64748b;text-transform:uppercase;letter-spacing:.5px;}
    .sum-card .sc-bar{height:4px;border-radius:99px;margin-top:10px;}
    /* Main grid */
    .an-grid{display:grid;grid-template-columns:1fr 340px;gap:20px;align-items:start;}
    .an-card{background:#fff;border:1px solid #e2e8f0;border-radius:18px;overflow:hidden;}
    .an-card-hdr{padding:16px 20px;border-bottom:1px solid #f1f5f9;display:flex;align-items:center;justify-content:space-between;}
    .an-card-hdr h4{font-size:14px;font-weight:700;color:#0f172a;margin:0;display:flex;align-items:center;gap:8px;}
    /* Student table */
    .stu-table{width:100%;border-collapse:collapse;}
    .stu-table th{padding:10px 16px;font-size:11px;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:.5px;border-bottom:1px solid #f1f5f9;text-align:left;background:#fafbfc;}
    .stu-table td{padding:12px 16px;border-bottom:1px solid #f8fafc;font-size:13px;vertical-align:middle;}
    .stu-table tr:last-child td{border-bottom:none;}
    .stu-table tr:hover td{background:#f8fafc;}
    .stu-name{font-weight:600;color:#0f172a;}
    .stu-id{font-size:11px;color:#94a3b8;font-family:monospace;}
    /* Risk badge */
    .risk-badge{display:inline-flex;align-items:center;gap:5px;padding:4px 11px;border-radius:99px;font-size:11px;font-weight:700;}
    /* Score bar */
    .score-wrap{display:flex;align-items:center;gap:8px;}
    .score-bar-bg{flex:1;height:6px;background:#f1f5f9;border-radius:99px;overflow:hidden;min-width:60px;}
    .score-bar-fill{height:100%;border-radius:99px;transition:width .5s;}
    .score-num{font-size:12px;font-weight:700;min-width:28px;text-align:right;}
    /* Breakdown tooltip trigger */
    .detail-btn{background:none;border:none;color:#94a3b8;cursor:pointer;padding:4px 6px;border-radius:6px;font-size:12px;transition:all .15s;}
    .detail-btn:hover{background:#f1f5f9;color:#1792bb;}
    /* Breakdown panel */
    .breakdown-panel{display:none;background:#f8fafc;border-top:1px solid #f1f5f9;padding:14px 16px;}
    .breakdown-panel.open{display:block;}
    .bd-row{display:flex;align-items:center;gap:10px;margin-bottom:8px;}
    .bd-row:last-child{margin-bottom:0;}
    .bd-label{font-size:11px;font-weight:600;color:#475569;min-width:140px;}
    .bd-bar-bg{flex:1;height:5px;background:#e2e8f0;border-radius:99px;overflow:hidden;}
    .bd-bar-fill{height:100%;border-radius:99px;}
    .bd-val{font-size:11px;font-weight:700;min-width:36px;text-align:right;}
    /* Chart card */
    .chart-wrap{padding:20px;}
    /* Empty */
    .an-empty{text-align:center;padding:60px 24px;color:#94a3b8;}
    .an-empty i{font-size:36px;opacity:.3;display:block;margin-bottom:12px;}
    .an-empty p{font-size:13px;margin:0;}
    footer.an-footer{text-align:center;padding:14px;font-size:11px;color:#94a3b8;border-top:1px solid #e2e8f0;background:#fff;}
    @media(max-width:1100px){.an-grid{grid-template-columns:1fr;}.summary-grid{grid-template-columns:repeat(3,1fr);}}
    @media(max-width:768px){.an-main{margin-left:0;}.an-content{padding:16px 14px 48px;}.summary-grid{grid-template-columns:1fr 1fr;}}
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
      <li><a href="dashboard.php"><i class="fa fa-th-large"></i> Dashboard</a></li>
      <li><a href="classes.php"><i class="fa fa-book"></i> My Classes</a></li>
      <li class="active"><a href="analytics.php"><i class="fa fa-line-chart"></i> Analytics</a></li>
      <li><a href="class_record.php"><i class="fa fa-table"></i> Class Record</a></li>
      <li><a href="inbox.php"><i class="fa fa-inbox"></i> Inbox
        <?php if($pendingBadgeCount > 0): ?><span style="background:#ef4444;color:#fff;border-radius:99px;padding:1px 7px;font-size:10px;font-weight:700;margin-left:auto;"><?php echo $pendingBadgeCount; ?></span><?php endif; ?>
      </a></li>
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

<div class="an-main">
  <header class="an-topbar">
    <div style="display:flex;align-items:center;gap:12px;">
      <button class="cl-hamburger" onclick="openSidebar()" aria-label="Menu"><i class="fa fa-bars"></i></button>
      <div>
        <h3>Predictive Analytics</h3>
        <p>Student risk assessment &amp; performance forecasting</p>
      </div>
    </div>
    <?php if($selectedClass && ($atRisk + $highRisk) > 0): ?>
    <span style="background:#fee2e2;color:#991b1b;padding:6px 14px;border-radius:99px;font-size:12px;font-weight:700;border:1px solid #fecaca;">
      <i class="fa fa-exclamation-triangle"></i> <?php echo $atRisk + $highRisk; ?> student<?php echo ($atRisk+$highRisk)!==1?'s':''; ?> need attention
    </span>
    <?php endif; ?>
  </header>

  <div class="an-content">

    <!-- Hero -->
    <div class="an-hero">
      <div class="an-hero-text">
        <h2>Student Risk Forecasting</h2>
        <p>Identifies students likely to struggle based on quiz scores, assignment grades, attendance, and submission behavior.</p>
        <?php
          $mlActive = !empty($students) && $students[0]['ml_active'];
        ?>
        <div style="margin-top:10px;">
          <?php if($mlActive): ?>
          <span style="display:inline-flex;align-items:center;gap:6px;background:rgba(255,255,255,.15);color:#fff;padding:5px 12px;border-radius:99px;font-size:11px;font-weight:600;">
            <i class="fa fa-magic"></i> ML Model Active — Hybrid scoring enabled
          </span>
          <?php else: ?>
          <span style="display:inline-flex;align-items:center;gap:6px;background:rgba(255,255,255,.1);color:rgba(255,255,255,.55);padding:5px 12px;border-radius:99px;font-size:11px;font-weight:600;">
            <i class="fa fa-circle-o"></i> Rule-based only — Run ml_api/app.py to enable ML
          </span>
          <?php endif; ?>
        </div>
      </div>
      <div class="an-hero-icon"><i class="fa fa-line-chart"></i></div>
    </div>

    <!-- Class selector -->
    <?php if(empty($classes)): ?>
    <div class="an-empty" style="background:#fff;border-radius:18px;border:1px solid #e2e8f0;">
      <i class="fa fa-book"></i>
      <p>No classes found. Create a class first to see analytics.</p>
    </div>
    <?php else: ?>
    <div class="class-selector">
      <label><i class="fa fa-book" style="color:#10b981;margin-right:5px;"></i> Select Class</label>
      <select onchange="location.href='analytics.php?class_id='+this.value">
        <?php foreach($classes as $c): ?>
        <option value="<?php echo $c['id']; ?>" <?php echo (int)$c['id']===$selectedId?'selected':''; ?>>
          <?php echo htmlspecialchars($c['class_name']); ?>
          <?php if($c['subject']): ?> — <?php echo htmlspecialchars($c['subject']); ?><?php endif; ?>
          (<?php echo $c['student_count']; ?> students)
        </option>
        <?php endforeach; ?>
      </select>
      <?php if($selectedClass): ?>
      <span style="font-size:12px;color:#64748b;white-space:nowrap;">
        <?php if($selectedClass['program_code']): ?><span style="background:#f0fdf4;color:#166534;padding:3px 9px;border-radius:99px;font-size:11px;font-weight:600;margin-right:4px;"><?php echo htmlspecialchars($selectedClass['program_code']); ?></span><?php endif; ?>
        <?php if($selectedClass['year_level']): ?><span style="background:#fef3c7;color:#92400e;padding:3px 9px;border-radius:99px;font-size:11px;font-weight:600;margin-right:4px;">Year <?php echo $selectedClass['year_level']; ?></span><?php endif; ?>
        <?php if($selectedClass['section']): ?><span style="background:#fdf4ff;color:#7e22ce;padding:3px 9px;border-radius:99px;font-size:11px;font-weight:600;">Sec <?php echo htmlspecialchars($selectedClass['section']); ?></span><?php endif; ?>
      </span>
      <?php endif; ?>
    </div>

    <!-- Summary cards -->
    <div class="summary-grid">
      <div class="sum-card">
        <div class="sc-num" style="color:#0f172a;"><?php echo $total; ?></div>
        <div class="sc-lbl">Total Students</div>
        <div class="sc-bar" style="background:#e2e8f0;"></div>
      </div>
      <div class="sum-card">
        <div class="sc-num" style="color:#10b981;"><?php echo $onTrack; ?></div>
        <div class="sc-lbl">On Track</div>
        <div class="sc-bar" style="background:#10b981;width:<?php echo $total>0?round($onTrack/$total*100):0; ?>%;"></div>
      </div>
      <div class="sum-card">
        <div class="sc-num" style="color:#f59e0b;"><?php echo $attention; ?></div>
        <div class="sc-lbl">Needs Attention</div>
        <div class="sc-bar" style="background:#f59e0b;width:<?php echo $total>0?round($attention/$total*100):0; ?>%;"></div>
      </div>
      <div class="sum-card">
        <div class="sc-num" style="color:#f97316;"><?php echo $atRisk; ?></div>
        <div class="sc-lbl">At Risk</div>
        <div class="sc-bar" style="background:#f97316;width:<?php echo $total>0?round($atRisk/$total*100):0; ?>%;"></div>
      </div>
      <div class="sum-card">
        <div class="sc-num" style="color:#ef4444;"><?php echo $highRisk; ?></div>
        <div class="sc-lbl">High Risk</div>
        <div class="sc-bar" style="background:#ef4444;width:<?php echo $total>0?round($highRisk/$total*100):0; ?>%;"></div>
      </div>
    </div>

    <!-- Main grid: table + chart -->
    <div class="an-grid">

      <!-- Student risk table -->
      <div class="an-card">
        <div class="an-card-hdr">
          <h4><i class="fa fa-users" style="color:#10b981;"></i> Student Risk Assessment</h4>
          <span style="font-size:12px;color:#64748b;">Avg risk score: <strong style="color:#0f172a;"><?php echo $avgScore; ?>/100</strong></span>
        </div>
        <?php if(empty($students)): ?>
        <div class="an-empty"><i class="fa fa-users"></i><p>No students enrolled in this class yet.</p></div>
        <?php else: ?>
        <div style="overflow-x:auto;">
        <table class="stu-table">
          <thead>
            <tr>
              <th>Student</th>
              <th>Risk Level</th>
              <th style="min-width:140px;">Risk Score</th>
              <th>ML Prediction</th>
              <th>Details</th>
            </tr>
          </thead>
          <tbody>
          <?php foreach($students as $idx => $s): ?>
          <tr>
            <td>
              <div class="stu-name"><?php echo htmlspecialchars($s['first_name'].' '.$s['last_name']); ?></div>
              <div class="stu-id"><?php echo htmlspecialchars($s['user_code']); ?></div>
            </td>
            <td>
              <span class="risk-badge" style="background:<?php echo $s['bg']; ?>;color:<?php echo $s['textColor']; ?>;">
                <?php echo $s['label']; ?>
              </span>
            </td>
            <td>
              <div class="score-wrap">
                <div class="score-bar-bg">
                  <div class="score-bar-fill" style="width:<?php echo $s['score']; ?>%;background:<?php echo $s['color']; ?>;"></div>
                </div>
                <div class="score-num" style="color:<?php echo $s['color']; ?>;"><?php echo $s['score']; ?></div>
              </div>
            </td>
            <td>
              <?php if($s['ml_active']): ?>
              <span title="ML confidence: <?php echo round($s['ml_confidence']*100); ?>%"
                    style="display:inline-flex;align-items:center;gap:4px;padding:3px 9px;border-radius:99px;font-size:11px;font-weight:700;background:#eff6ff;color:#1d4ed8;border:1px solid #bfdbfe;cursor:default;">
                <i class="fa fa-magic" style="font-size:9px;"></i>
                <?php echo htmlspecialchars($s['ml_label']); ?>
                <span style="opacity:.6;font-weight:500;"><?php echo round($s['ml_confidence']*100); ?>%</span>
              </span>
              <?php else: ?>
              <span style="font-size:11px;color:#cbd5e1;" title="Start ml_api/app.py to enable ML predictions">
                <i class="fa fa-circle-o" style="font-size:9px;"></i> Rule-based
              </span>
              <?php endif; ?>
            </td>
            <td>
              <button class="detail-btn" onclick="toggleBreakdown(<?php echo $idx; ?>)" title="View breakdown">
                <i class="fa fa-chevron-down" id="chevron-<?php echo $idx; ?>"></i>
              </button>
            </td>
          </tr>
          <tr id="bd-<?php echo $idx; ?>" style="display:none;">
            <td colspan="5" style="padding:0;">
              <div class="breakdown-panel open">
                <?php foreach($s['breakdown'] as $key => $bd): ?>
                <?php
                  $bdColor = $bd['status']==='good'?'#10b981':($bd['status']==='warn'?'#f59e0b':($bd['status']==='bad'?'#ef4444':'#94a3b8'));
                  $bdPct   = $bd['max'] > 0 ? round($bd['penalty']/$bd['max']*100) : 0;
                ?>
                <div class="bd-row">
                  <div class="bd-label"><i class="fa fa-circle" style="font-size:7px;color:<?php echo $bdColor; ?>;margin-right:5px;"></i><?php echo $bd['label']; ?></div>
                  <div class="bd-bar-bg"><div class="bd-bar-fill" style="width:<?php echo $bdPct; ?>%;background:<?php echo $bdColor; ?>;"></div></div>
                  <div class="bd-val" style="color:<?php echo $bdColor; ?>;"><?php echo htmlspecialchars($bd['value']); ?></div>
                </div>
                <?php endforeach; ?>
              </div>
            </td>
          </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        </div>
        <?php endif; ?>
      </div>

      <!-- Right column: chart + legend -->
      <div style="display:flex;flex-direction:column;gap:16px;">

        <!-- Donut chart -->
        <div class="an-card">
          <div class="an-card-hdr"><h4><i class="fa fa-pie-chart" style="color:#8b5cf6;"></i> Risk Distribution</h4></div>
          <div class="chart-wrap">
            <?php if($total > 0): ?>
            <canvas id="riskChart" height="220"></canvas>
            <?php else: ?>
            <div class="an-empty"><i class="fa fa-pie-chart"></i><p>No data yet.</p></div>
            <?php endif; ?>
          </div>
        </div>

        <!-- Legend / scoring guide -->
        <div class="an-card">
          <div class="an-card-hdr"><h4><i class="fa fa-info-circle" style="color:#1792bb;"></i> Scoring Guide</h4></div>
          <div style="padding:16px 18px;">
            <?php
            $factors = [
              ['Quiz Performance','30 pts','Avg quiz score below 60% adds penalty'],
              ['Assignment Grades','25 pts','Avg assignment grade below 60%'],
              ['Missed Assignments','20 pts','5 pts per missed past-due assignment'],
              ['Live Attendance','15 pts','Attendance rate below 50%'],
              ['Late Submissions','10 pts','More than 50% of submissions late'],
            ];
            foreach($factors as $f): ?>
            <div style="display:flex;align-items:flex-start;gap:10px;margin-bottom:12px;">
              <div style="width:36px;height:36px;border-radius:9px;background:#f0fdf4;display:flex;align-items:center;justify-content:center;flex-shrink:0;">
                <i class="fa fa-check" style="color:#10b981;font-size:12px;"></i>
              </div>
              <div>
                <div style="font-size:12px;font-weight:700;color:#0f172a;"><?php echo $f[0]; ?> <span style="background:#f1f5f9;color:#64748b;padding:1px 7px;border-radius:99px;font-size:10px;font-weight:600;"><?php echo $f[1]; ?></span></div>
                <div style="font-size:11px;color:#94a3b8;margin-top:2px;"><?php echo $f[2]; ?></div>
              </div>
            </div>
            <?php endforeach; ?>
            <div style="border-top:1px solid #f1f5f9;padding-top:12px;margin-top:4px;">
              <div style="font-size:11px;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:.5px;margin-bottom:8px;">Risk Levels</div>
              <?php foreach([['0–30','On Track','#10b981','#dcfce7'],['31–55','Needs Attention','#f59e0b','#fef3c7'],['56–75','At Risk','#f97316','#ffedd5'],['76–100','High Risk','#ef4444','#fee2e2']] as $rl): ?>
              <div style="display:flex;align-items:center;gap:8px;margin-bottom:6px;">
                <span style="background:<?php echo $rl[3]; ?>;color:<?php echo $rl[2]; ?>;padding:2px 9px;border-radius:99px;font-size:11px;font-weight:700;"><?php echo $rl[1]; ?></span>
                <span style="font-size:11px;color:#94a3b8;">Score <?php echo $rl[0]; ?></span>
              </div>
              <?php endforeach; ?>
            </div>
          </div>
        </div>

      </div>
    </div>
    <?php endif; ?>

  </div>
  <footer class="an-footer">CenLearn &mdash; Powered by TechnoPal</footer>
</div>

<script src="../bower_components/jquery/dist/jquery.min.js"></script>
<script src="../bower_components/bootstrap/dist/js/bootstrap.min.js"></script>
<script>
<?php if($total > 0): ?>
(function(){
  var ctx = document.getElementById('riskChart').getContext('2d');
  new Chart(ctx, {
    type: 'doughnut',
    data: {
      labels: ['On Track','Needs Attention','At Risk','High Risk'],
      datasets:[{
        data: [<?php echo $onTrack; ?>, <?php echo $attention; ?>, <?php echo $atRisk; ?>, <?php echo $highRisk; ?>],
        backgroundColor: ['#10b981','#f59e0b','#f97316','#ef4444'],
        borderWidth: 3,
        borderColor: '#fff',
        hoverOffset: 6
      }]
    },
    options: {
      cutout: '68%',
      plugins: {
        legend: { position: 'bottom', labels: { font: { family: 'Inter', size: 12 }, padding: 14, usePointStyle: true } },
        tooltip: { callbacks: { label: function(c){ return ' '+c.label+': '+c.raw+' student'+(c.raw!==1?'s':''); } } }
      }
    }
  });
})();
<?php endif; ?>

function toggleBreakdown(idx){
  var row = document.getElementById('bd-'+idx);
  var chev = document.getElementById('chevron-'+idx);
  var open = row.style.display !== 'none';
  row.style.display = open ? 'none' : 'table-row';
  chev.className = open ? 'fa fa-chevron-down' : 'fa fa-chevron-up';
}
function openSidebar(){ document.getElementById('sidebar').classList.add('open'); document.getElementById('sidebarOverlay').classList.add('active'); }
function closeSidebar(){ document.getElementById('sidebar').classList.remove('open'); document.getElementById('sidebarOverlay').classList.remove('active'); }
</script>
</body>
</html>
