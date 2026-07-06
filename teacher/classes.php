<?php
include '../includes/session.php';
include '../includes/conn.php';

$tc = $conn->real_escape_string($user['user_code']);

// Auto-migrate history columns
$conn->query("ALTER TABLE `classes`
    ADD COLUMN IF NOT EXISTS `schedule_json` text        DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS `schedule_room` varchar(50) DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS `school_year`   varchar(20) DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS `is_archived`   tinyint(1)  NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS `archived_at`   datetime    DEFAULT NULL");

// Active classes
$classes = $conn->query("
    SELECT c.*, COUNT(cm.id)-1 AS student_count
    FROM classes c LEFT JOIN class_members cm ON c.id=cm.class_id
    WHERE c.teacher_code='$tc' AND (c.is_archived=0 OR c.is_archived IS NULL)
    GROUP BY c.id ORDER BY c.created_at DESC
");
$totalClasses = $classes->num_rows;
$classRows = [];
while($r = $classes->fetch_assoc()) $classRows[] = $r;
$totalStudents = array_sum(array_map(fn($r) => max(0,(int)$r['student_count']), $classRows));

// Archived classes
$archived = $conn->query("
    SELECT c.*, COUNT(cm.id)-1 AS student_count
    FROM classes c LEFT JOIN class_members cm ON c.id=cm.class_id
    WHERE c.teacher_code='$tc' AND c.is_archived=1
    GROUP BY c.id ORDER BY c.archived_at DESC
");
$archivedRows = [];
while($r = $archived->fetch_assoc()) $archivedRows[] = $r;

include '../includes/programs.php';

$sectionsQ = $conn->query("SELECT DISTINCT section FROM users WHERE section!='' AND section IS NOT NULL AND user_group='STUDENT' ORDER BY section");
$sections = [];
while($s = $sectionsQ->fetch_assoc()) $sections[] = $s['section'];

$initials = strtoupper(substr($user['first_name'],0,1).substr($user['last_name'],0,1));
$palette  = [
  'linear-gradient(135deg,#10b981,#059669)',
  'linear-gradient(135deg,#1792bb,#0f5f80)',
  'linear-gradient(135deg,#8b5cf6,#6d28d9)',
  'linear-gradient(135deg,#f59e0b,#d97706)',
  'linear-gradient(135deg,#ef4444,#dc2626)',
  'linear-gradient(135deg,#06b6d4,#0891b2)',
  'linear-gradient(135deg,#ec4899,#db2777)',
];
$icons = ['fa-calculator','fa-flask','fa-book','fa-globe','fa-code','fa-pencil','fa-music'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>CenLearn - My Classes</title>
  <link rel="stylesheet" href="../bower_components/bootstrap/dist/css/bootstrap.min.css">
  <link rel="stylesheet" href="../bower_components/font-awesome/css/font-awesome.min.css">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="../dist/css/cenlearn.css">
  <style>
    *,*::before,*::after{box-sizing:border-box;}
    html,body{margin:0;padding:0;overflow-x:hidden;}
    body{font-family:'Inter',sans-serif;background:#f0f4f8;color:#1e293b;}
    .t-sidebar{position:fixed;top:0;left:0;width:260px;height:100vh;background:linear-gradient(180deg,#0f2027 0%,#203a43 55%,#2c5364 100%);display:flex;flex-direction:column;z-index:200;transition:transform .3s cubic-bezier(.4,0,.2,1);transform:translateX(-260px);}
    .t-sidebar.open{transform:translateX(0);}
    @media(min-width: 901px) { .t-sidebar{transform:translateX(0);} }
    .sb-brand{padding:22px 20px 16px;border-bottom:1px solid rgba(255,255,255,.07);}
    .sb-logo{width:40px;height:40px;border-radius:10px;background:linear-gradient(135deg,#10b981,#059669);display:inline-flex;align-items:center;justify-content:center;margin-bottom:8px;box-shadow:0 4px 14px rgba(16,185,129,.4);}
    .sb-logo i{color:#fff;font-size:17px;}
    .sb-brand h2{color:#fff;font-size:18px;font-weight:800;margin:0;}
    .sb-brand h2 span{color:#10b981;}
    .sb-brand p{color:rgba(255,255,255,.3);font-size:10px;margin:2px 0 0;}
    .sb-nav{flex:1;padding:10px 0;overflow-y:auto;}
    .sb-nav-sec{padding:10px 20px 4px;font-size:9px;font-weight:700;color:rgba(255,255,255,.22);letter-spacing:1.5px;text-transform:uppercase;}
    .sb-nav ul{list-style:none;margin:0;padding:0;}
    .sb-nav li a{display:flex;align-items:center;gap:10px;padding:10px 20px;color:rgba(255,255,255,.55);text-decoration:none;font-size:13px;font-weight:500;transition:all .18s;border-left:3px solid transparent;}
    .sb-nav li a:hover{background:rgba(255,255,255,.06);color:#fff;}
    .sb-nav li.active a{background:rgba(16,185,129,.15);color:#fff;border-left-color:#10b981;}
    .sb-nav li a i{width:16px;text-align:center;font-size:13px;}
    .sb-footer{padding:14px 20px;border-top:1px solid rgba(255,255,255,.07);}
    .sb-user{display:flex;align-items:center;gap:10px;margin-bottom:10px;}
    .sb-av{width:36px;height:36px;border-radius:9px;background:linear-gradient(135deg,#10b981,#059669);display:flex;align-items:center;justify-content:center;font-size:13px;font-weight:800;color:#fff;flex-shrink:0;}
    .sb-meta strong{display:block;color:#fff;font-size:12px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:160px;}
    .sb-meta span{color:rgba(255,255,255,.38);font-size:10px;}
    .sb-out{display:flex;align-items:center;justify-content:center;gap:6px;padding:8px;width:100%;background:rgba(255,255,255,.06);color:rgba(255,255,255,.55);border:1px solid rgba(255,255,255,.1);border-radius:8px;font-size:12px;font-weight:500;text-decoration:none;transition:all .18s;}
    .sb-out:hover{background:rgba(255,255,255,.12);color:#fff;}
    .t-main{margin-left:0;min-height:100vh;display:flex;flex-direction:column;transition:margin 0s;}
    @media(min-width: 901px) { .t-main{margin-left:260px;} }
    .t-topbar{background:#fff;padding:0 28px;height:62px;display:flex;align-items:center;justify-content:space-between;border-bottom:1px solid #e2e8f0;position:sticky;top:0;z-index:50;box-shadow:0 1px 4px rgba(0,0,0,.04);}
    .t-topbar h3{font-size:16px;font-weight:700;color:#0f172a;margin:0;}
    .t-topbar p{font-size:12px;color:#64748b;margin:0;}
    .t-content{padding:26px 28px 52px;flex:1;}
    .stats-strip{display:flex;gap:14px;margin-bottom:24px;flex-wrap:wrap;}
    .stat-pill{display:flex;align-items:center;gap:10px;background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:12px 18px;flex:1;min-width:130px;}
    .sp-icon{width:38px;height:38px;border-radius:10px;display:flex;align-items:center;justify-content:center;flex-shrink:0;}
    .sp-icon i{font-size:16px;}
    .stat-pill strong{display:block;font-size:22px;font-weight:800;color:#0f172a;line-height:1;}
    .stat-pill span{font-size:11px;color:#64748b;font-weight:500;}
    .search-row{display:flex;align-items:center;gap:10px;margin-bottom:20px;}
    .search-box{position:relative;flex:1;}
    .search-box input{width:100%;padding:10px 14px 10px 40px;border:1.5px solid #e2e8f0;border-radius:11px;font-size:13px;font-family:'Inter',sans-serif;background:#fff;color:#1e293b;transition:border-color .2s,box-shadow .2s;}
    .search-box input:focus{outline:none;border-color:#10b981;box-shadow:0 0 0 3px rgba(16,185,129,.1);}
    .search-box i{position:absolute;left:13px;top:50%;transform:translateY(-50%);color:#94a3b8;font-size:13px;}
    .sec-hdr{display:flex;align-items:center;justify-content:space-between;margin-bottom:16px;}
    .sec-hdr h4{font-size:14px;font-weight:700;color:#0f172a;margin:0;display:flex;align-items:center;gap:7px;}
    .badge-count{background:#f1f5f9;color:#64748b;padding:2px 9px;border-radius:99px;font-size:11px;font-weight:600;}
    .classes-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(290px,1fr));gap:18px;}
    .cc{background:#fff;border-radius:18px;border:1px solid #e8edf2;overflow:hidden;display:flex;flex-direction:column;transition:box-shadow .22s,transform .22s;}
    .cc:hover{box-shadow:0 12px 36px rgba(0,0,0,.1);transform:translateY(-3px);}
    .cc-banner{height:96px;position:relative;overflow:hidden;display:flex;align-items:flex-end;padding:14px 18px;}
    .cc-banner::before{content:'';position:absolute;inset:0;background:radial-gradient(circle at 80% 20%,rgba(255,255,255,.18) 0%,transparent 60%);}
    .cc-dots{position:absolute;inset:0;opacity:.1;background-image:radial-gradient(circle,#fff 1px,transparent 1px);background-size:16px 16px;}
    .cc-icon{position:absolute;top:14px;right:16px;width:38px;height:38px;border-radius:10px;background:rgba(255,255,255,.22);backdrop-filter:blur(6px);display:flex;align-items:center;justify-content:center;}
    .cc-icon i{color:#fff;font-size:16px;}
    .cc-title{position:relative;z-index:1;padding-right:52px;}
    .cc-title h5{color:#fff;font-size:16px;font-weight:800;margin:0;line-height:1.25;text-shadow:0 1px 8px rgba(0,0,0,.25);}
    .cc-title p{color:rgba(255,255,255,.8);font-size:11px;margin:3px 0 0;}
    .cc-body{padding:14px 18px 10px;flex:1;}
    .cc-chips{display:flex;flex-wrap:wrap;gap:6px;}
    .chip{display:inline-flex;align-items:center;gap:4px;padding:3px 9px;border-radius:99px;font-size:11px;font-weight:600;}
    .chip i{font-size:9px;}
    .chip-prog{background:#f0fdf4;color:#166534;}
    .chip-year{background:#fef3c7;color:#92400e;}
    .chip-sec{background:#fdf4ff;color:#7e22ce;}
    .chip-stu{background:#eff6ff;color:#1d4ed8;}
    .chip-date{background:#f8fafc;color:#64748b;}
    .cc-footer{padding:12px 18px;border-top:1px solid #f1f5f9;display:flex;gap:8px;align-items:center;}
    .btn-cc{display:inline-flex;align-items:center;gap:6px;padding:8px 14px;border-radius:9px;font-size:12px;font-weight:600;font-family:'Inter',sans-serif;text-decoration:none;cursor:pointer;border:none;transition:all .18s;}
    .btn-cc:hover{text-decoration:none;transform:translateY(-1px);}
    .btn-cc.teal{background:#f0fdf4;color:#059669;}
    .btn-cc.teal:hover{background:#dcfce7;}
    .btn-cc.indigo{background:#eef2ff;color:#4338ca;}
    .btn-cc.indigo:hover{background:#e0e7ff;}
    .btn-cc.danger{background:#fef2f2;color:#991b1b;margin-left:auto;}
    .btn-cc.danger:hover{background:#fee2e2;}
    .btn-cc.amber{background:#fffbeb;color:#92400e;}
    .btn-cc.amber:hover{background:#fef3c7;}
    /* ── Tab switcher ── */
    .tab-bar{display:flex;gap:4px;background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:5px;margin-bottom:20px;}
    .tab-btn{display:inline-flex;align-items:center;gap:6px;padding:8px 18px;border:none;background:transparent;border-radius:8px;font-size:13px;font-weight:600;color:#64748b;cursor:pointer;font-family:'Inter',sans-serif;transition:all .15s;white-space:nowrap;}
    .tab-btn:hover{background:#f1f5f9;color:#0f172a;}
    .tab-btn.active{background:linear-gradient(135deg,#10b981,#059669);color:#fff;box-shadow:0 2px 8px rgba(16,185,129,.3);}
    .tab-btn .tab-badge{background:rgba(255,255,255,.25);color:#fff;padding:1px 7px;border-radius:99px;font-size:10px;font-weight:700;}
    .tab-btn:not(.active) .tab-badge{background:#f1f5f9;color:#64748b;}
    .tab-panel{display:none;}
    .tab-panel.active{display:block;}
    /* ── Archived card overlay ── */
    .cc.archived{opacity:.85;}
    .cc.archived .cc-banner::after{content:'ARCHIVED';position:absolute;top:10px;left:12px;background:rgba(0,0,0,.55);color:#fff;font-size:9px;font-weight:800;letter-spacing:1.5px;padding:3px 8px;border-radius:5px;backdrop-filter:blur(4px);}
    .chip-archive{background:#fef3c7;color:#92400e;}
    .btn-primary-t{display:inline-flex;align-items:center;gap:7px;padding:9px 18px;background:linear-gradient(135deg,#10b981,#059669);color:#fff;border:none;border-radius:10px;font-size:13px;font-weight:600;font-family:'Inter',sans-serif;cursor:pointer;transition:opacity .18s;}
    .btn-primary-t:hover{opacity:.88;color:#fff;}
    .empty-state{text-align:center;padding:72px 24px;background:#fff;border-radius:18px;border:1px solid #e2e8f0;}
    .empty-icon{width:80px;height:80px;border-radius:50%;background:linear-gradient(135deg,rgba(16,185,129,.08),rgba(16,185,129,.03));border:2px dashed rgba(16,185,129,.22);display:flex;align-items:center;justify-content:center;margin:0 auto 20px;}
    .empty-icon i{font-size:32px;color:rgba(16,185,129,.45);}
    .empty-state h5{font-size:17px;font-weight:700;color:#374151;margin:0 0 8px;}
    .empty-state p{font-size:13px;color:#94a3b8;margin:0 0 20px;}
    .m-alert{padding:10px 14px;border-radius:9px;font-size:13px;display:flex;align-items:flex-start;gap:8px;margin-top:12px;}
    .m-alert.success{background:#f0fdf4;color:#166534;border:1px solid #bbf7d0;}
    .m-alert.danger{background:#fef2f2;color:#991b1b;border:1px solid #fecaca;}
    footer.t-footer{text-align:center;padding:14px;font-size:11px;color:#94a3b8;border-top:1px solid #e2e8f0;background:#fff;}
    @media(max-width:960px){
      .stats-strip{gap:10px;}
      .stat-pill{min-width:100px;}
    }
    @media(max-width:540px){
      .t-topbar{padding:0 14px;flex-direction:column;gap:8px;height:auto;padding:10px 14px;}
      .t-content{padding:16px 14px 40px;}
      .tab-bar{overflow-x:auto;padding:6px;}
      .classes-grid{grid-template-columns:1fr;}
      .search-row{flex-direction:column;}
      .stats-strip{grid-template-columns:1fr 1fr;display:grid;}
      .stat-pill{padding:10px 12px;}
      .cc-footer{flex-wrap:wrap;}
      .btn-cc{flex:1;justify-content:center;}
    }
  </style>
</head>
<body>
<div class="cl-sidebar-overlay" id="sidebarOverlay" onclick="closeSidebar()"></div>
<aside class="t-sidebar" id="sidebar">
  <div class="sb-brand">
    <div class="sb-logo"><i class="fa fa-graduation-cap"></i></div>
    <h2>Cen<span>Learn</span></h2>
    <p>Learning Management System</p>
  </div>
  <nav class="sb-nav">
    <div class="sb-nav-sec">Main</div>
    <ul>
      <li><a href="dashboard.php"><i class="fa fa-th-large"></i> Dashboard</a></li>
      <li class="active"><a href="classes.php"><i class="fa fa-book"></i> My Classes</a></li>
      <li><a href="class_record.php"><i class="fa fa-table"></i> Class Record</a></li>
      <li><a href="inbox.php"><i class="fa fa-inbox"></i> Inbox</a></li>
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
<div class="t-main">
  <header class="t-topbar">
    <div style="display:flex;align-items:center;gap:12px;">
      <button class="cl-hamburger" onclick="openSidebar()" aria-label="Menu"><i class="fa fa-bars"></i></button>
      <div>
        <h3>My Classes</h3>
        <p><?php echo $totalClasses; ?> class<?php echo $totalClasses!==1?'es':''; ?> &bull; <?php echo $totalStudents; ?> student<?php echo $totalStudents!==1?'s':''; ?> total</p>
      </div>
    </div>
    <button class="btn-primary-t" data-toggle="modal" data-target="#createClassModal"><i class="fa fa-plus"></i> New Class</button>
  </header>
  <div class="t-content">
    <div class="stats-strip">
      <div class="stat-pill">
        <div class="sp-icon" style="background:#f0fdf4;"><i class="fa fa-book" style="color:#10b981;"></i></div>
        <div><strong><?php echo $totalClasses; ?></strong><span>Active Classes</span></div>
      </div>
      <div class="stat-pill">
        <div class="sp-icon" style="background:#eff6ff;"><i class="fa fa-users" style="color:#1792bb;"></i></div>
        <div><strong><?php echo $totalStudents; ?></strong><span>Total Students</span></div>
      </div>
      <div class="stat-pill">
        <div class="sp-icon" style="background:#fef3c7;"><i class="fa fa-archive" style="color:#92400e;"></i></div>
        <div><strong><?php echo count($archivedRows); ?></strong><span>Archived</span></div>
      </div>
    </div>

    <!-- Tab bar -->
    <div class="tab-bar">
      <button class="tab-btn active" onclick="switchTab('tab-active',this)">
        <i class="fa fa-book"></i> Active Classes
        <span class="tab-badge"><?php echo $totalClasses; ?></span>
      </button>
      <button class="tab-btn" onclick="switchTab('tab-history',this)">
        <i class="fa fa-history"></i> History / Archive
        <span class="tab-badge"><?php echo count($archivedRows); ?></span>
      </button>
    </div>

    <!-- ── ACTIVE CLASSES TAB ── -->
    <div class="tab-panel active" id="tab-active">
      <?php if(!empty($classRows)): ?>
      <div class="search-row">
        <div class="search-box">
          <i class="fa fa-search"></i>
          <input type="text" id="classSearch" placeholder="Search classes by name or subject..." oninput="filterCards()">
        </div>
      </div>
      <div class="sec-hdr">
        <h4><i class="fa fa-book" style="color:#10b981;"></i> Your Classes</h4>
        <span class="badge-count" id="visibleCount"><?php echo $totalClasses; ?> classes</span>
      </div>
      <div class="classes-grid" id="classesGrid">
        <?php foreach($classRows as $i => $c):
          $grad = $palette[$i % count($palette)];
          $icon = $icons[$i % count($icons)];
          $sc   = max(0,(int)$c['student_count']);
        ?>
        <div class="cc" data-name="<?php echo strtolower(htmlspecialchars($c['class_name'].' '.$c['subject'])); ?>">
          <div class="cc-banner" style="background:<?php echo $grad; ?>;">
            <div class="cc-dots"></div>
            <div class="cc-icon"><i class="fa <?php echo $icon; ?>"></i></div>
            <div class="cc-title">
              <h5><?php echo htmlspecialchars($c['class_name']); ?></h5>
              <?php if($c['subject']): ?><p><?php echo htmlspecialchars($c['subject']); ?></p><?php endif; ?>
            </div>
          </div>
          <div class="cc-body">
            <div class="cc-chips">
              <?php if($c['program_code']): ?><span class="chip chip-prog"><i class="fa fa-university"></i><?php echo htmlspecialchars($c['program_code']); ?></span><?php endif; ?>
              <?php if($c['year_level']): ?><span class="chip chip-year"><i class="fa fa-calendar"></i>Year <?php echo $c['year_level']; ?></span><?php endif; ?>
              <?php if($c['section']): ?><span class="chip chip-sec"><i class="fa fa-tag"></i>Sec <?php echo htmlspecialchars($c['section']); ?></span><?php endif; ?>
              <span class="chip chip-stu"><i class="fa fa-users"></i><?php echo $sc; ?> student<?php echo $sc!==1?'s':''; ?></span>
              <span class="chip chip-date"><i class="fa fa-calendar-o"></i><?php echo date('M d, Y', strtotime($c['created_at'])); ?></span>
              <?php
              $schedArr = !empty($c['schedule_json']) ? json_decode($c['schedule_json'], true) : [];
              if(!empty($schedArr)): foreach($schedArr as $s):
                $ts = date('g:i A', strtotime($s['start']));
                $te = date('g:i A', strtotime($s['end']));
              ?>
              <span class="chip" style="background:#fff7ed;color:#c2410c;"><i class="fa fa-clock-o"></i><?php echo htmlspecialchars($s['day']); ?> <?php echo $ts; ?>–<?php echo $te; ?></span>
              <?php endforeach; endif; ?>
              <?php if(!empty($c['schedule_room'])): ?>
              <span class="chip" style="background:#f0f9ff;color:#0369a1;"><i class="fa fa-map-marker"></i><?php echo htmlspecialchars($c['schedule_room']); ?></span>
              <?php endif; ?>
            </div>
          </div>
          <div class="cc-footer">
            <a href="../shared/class_view.php?id=<?php echo $c['id']; ?>" class="btn-cc teal"><i class="fa fa-folder-open"></i> Open</a>
            <a href="../shared/class_record_detail.php?id=<?php echo $c['id']; ?>" class="btn-cc indigo"><i class="fa fa-users"></i> Record</a>
            <button class="btn-cc amber" onclick="openArchiveModal(<?php echo $c['id']; ?>,'<?php echo htmlspecialchars(addslashes($c['class_name'])); ?>')" title="Move to History"><i class="fa fa-archive"></i></button>
            <button class="btn-cc danger" onclick="confirmDelete(<?php echo $c['id']; ?>,'<?php echo htmlspecialchars(addslashes($c['class_name'])); ?>')"><i class="fa fa-trash"></i></button>
          </div>
        </div>
        <?php endforeach; ?>
      </div>
      <?php else: ?>
      <div class="empty-state">
        <div class="empty-icon"><i class="fa fa-folder-open-o"></i></div>
        <h5>No active classes</h5>
        <p>Create your first class to start managing students and materials.</p>
        <button class="btn-primary-t" data-toggle="modal" data-target="#createClassModal"><i class="fa fa-plus"></i> Create First Class</button>
      </div>
      <?php endif; ?>
    </div>

    <!-- ── HISTORY / ARCHIVE TAB ── -->
    <div class="tab-panel" id="tab-history">
      <?php if(!empty($archivedRows)): ?>
      <div class="search-row">
        <div class="search-box">
          <i class="fa fa-search"></i>
          <input type="text" id="archiveSearch" placeholder="Search archived classes..." oninput="filterArchive()">
        </div>
      </div>
      <div class="sec-hdr">
        <h4><i class="fa fa-history" style="color:#92400e;"></i> Archived Classes</h4>
        <span class="badge-count"><?php echo count($archivedRows); ?> archived</span>
      </div>
      <div class="classes-grid" id="archiveGrid">
        <?php foreach($archivedRows as $i => $c):
          $grad = $palette[$i % count($palette)];
          $icon = $icons[$i % count($icons)];
          $sc   = max(0,(int)$c['student_count']);
        ?>
        <div class="cc archived" data-name="<?php echo strtolower(htmlspecialchars($c['class_name'].' '.$c['subject'].' '.($c['school_year']??''))); ?>">
          <div class="cc-banner" style="background:<?php echo $grad; ?>;filter:grayscale(30%);">
            <div class="cc-dots"></div>
            <div class="cc-icon"><i class="fa <?php echo $icon; ?>"></i></div>
            <div class="cc-title">
              <h5><?php echo htmlspecialchars($c['class_name']); ?></h5>
              <?php if($c['subject']): ?><p><?php echo htmlspecialchars($c['subject']); ?></p><?php endif; ?>
            </div>
          </div>
          <div class="cc-body">
            <div class="cc-chips">
              <?php if($c['school_year']): ?><span class="chip chip-archive"><i class="fa fa-calendar"></i>S.Y. <?php echo htmlspecialchars($c['school_year']); ?></span><?php endif; ?>
              <?php if($c['program_code']): ?><span class="chip chip-prog"><i class="fa fa-university"></i><?php echo htmlspecialchars($c['program_code']); ?></span><?php endif; ?>
              <?php if($c['year_level']): ?><span class="chip chip-year"><i class="fa fa-calendar"></i>Year <?php echo $c['year_level']; ?></span><?php endif; ?>
              <?php if($c['section']): ?><span class="chip chip-sec"><i class="fa fa-tag"></i>Sec <?php echo htmlspecialchars($c['section']); ?></span><?php endif; ?>
              <span class="chip chip-stu"><i class="fa fa-users"></i><?php echo $sc; ?> student<?php echo $sc!==1?'s':''; ?></span>
              <?php if($c['archived_at']): ?><span class="chip chip-date"><i class="fa fa-archive"></i>Archived <?php echo date('M d, Y', strtotime($c['archived_at'])); ?></span><?php endif; ?>
            </div>
          </div>
          <div class="cc-footer">
            <a href="../shared/class_view.php?id=<?php echo $c['id']; ?>" class="btn-cc teal"><i class="fa fa-eye"></i> View</a>
            <a href="../shared/class_record_detail.php?id=<?php echo $c['id']; ?>" class="btn-cc indigo"><i class="fa fa-users"></i> Record</a>
            <button class="btn-cc amber" onclick="unarchiveClass(<?php echo $c['id']; ?>,'<?php echo htmlspecialchars(addslashes($c['class_name'])); ?>')" title="Restore to Active"><i class="fa fa-undo"></i> Restore</button>
          </div>
        </div>
        <?php endforeach; ?>
      </div>
      <?php else: ?>
      <div class="empty-state">
        <div class="empty-icon" style="border-color:rgba(245,158,11,.22);background:linear-gradient(135deg,rgba(245,158,11,.08),rgba(245,158,11,.03));"><i class="fa fa-history" style="color:rgba(245,158,11,.5);"></i></div>
        <h5>No archived classes</h5>
        <p>Classes you archive will appear here. Use the archive button on any active class to move it to history.</p>
      </div>
      <?php endif; ?>
    </div>

  </div>
  <footer class="t-footer">CenLearn &mdash; Powered by TechnoPal</footer>
</div>
<!-- Create Class Modal -->
<div class="modal fade" id="createClassModal" tabindex="-1">
  <div class="modal-dialog modal-lg">
    <div class="modal-content" style="border:none;border-radius:16px;overflow:hidden;box-shadow:0 24px 64px rgba(0,0,0,.18);">
      <div style="padding:18px 22px;display:flex;align-items:center;justify-content:space-between;background:linear-gradient(135deg,#10b981,#059669);">
        <h4 style="color:#fff;font-size:15px;font-weight:700;margin:0;display:flex;align-items:center;gap:8px;"><i class="fa fa-plus-circle"></i> Create New Class</h4>
        <button type="button" class="close" data-dismiss="modal" style="color:#fff;opacity:.8;font-size:20px;background:none;border:none;">&times;</button>
      </div>
      <div class="modal-body" style="padding:22px 24px;">

        <!-- Subject -->
        <div style="margin-bottom:16px;">
          <label style="display:block;font-size:12px;font-weight:600;color:#374151;margin-bottom:5px;">Subject Name <span style="color:#ef4444;">*</span></label>
          <input type="text" id="create_subject" style="width:100%;padding:10px 13px;border:1.5px solid #e2e8f0;border-radius:9px;font-size:13px;font-family:'Inter',sans-serif;background:#f9fafb;" placeholder="e.g. Introduction to Programming">
        </div>

        <!-- Schedule section -->
        <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:16px;margin-bottom:16px;">
          <div style="font-size:10px;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:1px;margin-bottom:14px;display:flex;align-items:center;gap:6px;">
            <i class="fa fa-clock-o" style="color:#10b981;font-size:12px;"></i> Schedule <span style="color:#ef4444;font-size:11px;font-weight:700;text-transform:none;letter-spacing:0;">*</span>
          </div>

          <!-- Day pills -->
          <div style="margin-bottom:14px;">
            <label style="display:block;font-size:12px;font-weight:600;color:#374151;margin-bottom:8px;">Select Days <span style="color:#ef4444;">*</span></label>
            <div style="display:flex;flex-wrap:wrap;gap:8px;" id="dayCheckboxes">
              <?php foreach(['Mon','Tue','Wed','Thu','Fri','Sat'] as $day): ?>
              <label style="display:inline-flex;align-items:center;gap:5px;padding:5px 14px;border:1.5px solid #e2e8f0;border-radius:8px;cursor:pointer;font-size:12px;font-weight:600;color:#475569;background:#fff;transition:all .15s;user-select:none;" class="day-lbl" data-day="<?php echo $day; ?>">
                <input type="checkbox" class="day-cb" value="<?php echo $day; ?>" style="display:none;"><?php echo $day; ?>
              </label>
              <?php endforeach; ?>
            </div>
          </div>

          <!-- Per-day time rows (populated by JS) -->
          <div id="dayTimeRows" style="display:flex;flex-direction:column;gap:10px;"></div>

          <!-- Room -->
          <div style="margin-top:14px;">
            <label style="display:block;font-size:12px;font-weight:600;color:#374151;margin-bottom:5px;">Room / Location <span style="font-weight:400;color:#94a3b8;font-size:11px;">(optional)</span></label>
            <input type="text" id="create_room" style="width:100%;padding:9px 11px;border:1.5px solid #e2e8f0;border-radius:9px;font-size:13px;font-family:'Inter',sans-serif;background:#fff;" placeholder="e.g. Room 201, Online, Lab 3">
          </div>
        </div>

        <!-- Enrollment Target: Course / Year / Section -->
        <div style="background:#f0fdf4;border:1.5px solid #bbf7d0;border-radius:12px;padding:16px;">
          <div style="font-size:10px;font-weight:700;color:#065f46;text-transform:uppercase;letter-spacing:1px;margin-bottom:14px;display:flex;align-items:center;gap:6px;">
            <i class="fa fa-users" style="color:#10b981;font-size:13px;"></i> Enrollment Target <span style="color:#ef4444;font-size:11px;font-weight:700;text-transform:none;letter-spacing:0;">*</span>
          </div>
          <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:12px;">
            <!-- Course / Program -->
            <div>
              <label style="display:block;font-size:12px;font-weight:600;color:#374151;margin-bottom:5px;">Course <span style="color:#ef4444;">*</span></label>
              <select id="create_program" style="width:100%;padding:9px 11px;border:1.5px solid #bbf7d0;border-radius:9px;font-size:12px;font-family:'Inter',sans-serif;background:#fff;">
                <option value="">— Select course —</option>
                <?php foreach($BCC_PROGRAMS as $p): ?>
                <option value="<?php echo htmlspecialchars($p['code']); ?>"><?php echo htmlspecialchars($p['code']); ?> &mdash; <?php echo htmlspecialchars($p['desc']); ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <!-- Year Level -->
            <div>
              <label style="display:block;font-size:12px;font-weight:600;color:#374151;margin-bottom:5px;">Year Level <span style="color:#ef4444;">*</span></label>
              <select id="create_year" style="width:100%;padding:9px 11px;border:1.5px solid #bbf7d0;border-radius:9px;font-size:12px;font-family:'Inter',sans-serif;background:#fff;">
                <option value="">— Select year —</option>
                <option value="1">Year 1</option>
                <option value="2">Year 2</option>
                <option value="3">Year 3</option>
                <option value="4">Year 4</option>
              </select>
            </div>
            <!-- Section -->
            <div>
              <label style="display:block;font-size:12px;font-weight:600;color:#374151;margin-bottom:5px;">Section <span style="color:#ef4444;">*</span></label>
              <input type="text" id="create_section" list="sectionSuggestions"
                style="width:100%;padding:9px 11px;border:1.5px solid #bbf7d0;border-radius:9px;font-size:12px;font-family:'Inter',sans-serif;background:#fff;text-transform:uppercase;"
                placeholder="e.g. A, B, 1A, BSED-A" autocomplete="off">
              <datalist id="sectionSuggestions">
                <?php foreach($sections as $sec): ?>
                <option value="<?php echo htmlspecialchars($sec); ?>">
                <?php endforeach; ?>
              </datalist>
            </div>
          </div>
          <div style="margin-top:10px;padding:8px 11px;background:#dcfce7;border:1px solid #86efac;border-radius:8px;font-size:11px;color:#166534;display:flex;align-items:center;gap:6px;">
            <i class="fa fa-info-circle"></i> Students matching <strong>all three</strong> criteria will be auto-enrolled into this class.
          </div>
        </div>


        <div id="createAlert" style="display:none;margin-top:12px;"></div>
      </div>
      <div style="padding:14px 22px;border-top:1px solid #f1f5f9;display:flex;justify-content:flex-end;gap:10px;">
        <button type="button" style="padding:9px 18px;background:#f1f5f9;color:#475569;border:none;border-radius:9px;font-size:13px;font-weight:600;font-family:'Inter',sans-serif;cursor:pointer;" data-dismiss="modal">Cancel</button>
        <button type="button" id="btnCreate" style="padding:9px 20px;background:linear-gradient(135deg,#10b981,#059669);color:#fff;border:none;border-radius:9px;font-size:13px;font-weight:600;font-family:'Inter',sans-serif;cursor:pointer;display:inline-flex;align-items:center;gap:7px;"><i class="fa fa-save"></i> Create Class</button>
      </div>
    </div>
  </div>
</div>
<!-- Delete Modal -->
<div class="modal fade" id="deleteClassModal" tabindex="-1">
  <div class="modal-dialog modal-sm">
    <div class="modal-content" style="border:none;border-radius:16px;overflow:hidden;box-shadow:0 24px 64px rgba(0,0,0,.18);">
      <div style="padding:18px 22px;display:flex;align-items:center;justify-content:space-between;background:linear-gradient(135deg,#ef4444,#dc2626);">
        <h4 style="color:#fff;font-size:15px;font-weight:700;margin:0;"><i class="fa fa-trash"></i> Delete Class</h4>
        <button type="button" class="close" data-dismiss="modal" style="color:#fff;opacity:.8;font-size:20px;background:none;border:none;">&times;</button>
      </div>
      <div class="modal-body" style="padding:22px;">
        <p style="font-size:13px;color:#374151;margin:0 0 5px;">You are about to delete:</p>
        <p style="font-size:15px;font-weight:700;color:#0f172a;margin:0 0 14px;" id="deleteClassName"></p>
        <div class="m-alert danger" style="margin:0;"><i class="fa fa-exclamation-triangle"></i><span>This permanently removes the class, all students, and all materials.</span></div>
        <div id="deleteAlert" style="display:none;margin-top:10px;"></div>
      </div>
      <div style="padding:14px 22px;border-top:1px solid #f1f5f9;display:flex;justify-content:flex-end;gap:10px;">
        <button type="button" style="padding:9px 18px;background:#f1f5f9;color:#475569;border:none;border-radius:9px;font-size:13px;font-weight:600;font-family:'Inter',sans-serif;cursor:pointer;" data-dismiss="modal">Cancel</button>
        <button type="button" id="btnDeleteConfirm" style="padding:9px 20px;background:linear-gradient(135deg,#ef4444,#dc2626);color:#fff;border:none;border-radius:9px;font-size:13px;font-weight:600;font-family:'Inter',sans-serif;cursor:pointer;display:inline-flex;align-items:center;gap:7px;"><i class="fa fa-trash"></i> Delete</button>
      </div>
    </div>
  </div>
</div>

<!-- Archive Modal -->
<div class="modal fade" id="archiveModal" tabindex="-1">
  <div class="modal-dialog modal-sm">
    <div class="modal-content" style="border:none;border-radius:16px;overflow:hidden;box-shadow:0 24px 64px rgba(0,0,0,.18);">
      <div style="padding:18px 22px;display:flex;align-items:center;justify-content:space-between;background:linear-gradient(135deg,#f59e0b,#d97706);">
        <h4 style="color:#fff;font-size:15px;font-weight:700;margin:0;"><i class="fa fa-archive"></i> Move to History</h4>
        <button type="button" class="close" data-dismiss="modal" style="color:#fff;opacity:.8;font-size:20px;background:none;border:none;">&times;</button>
      </div>
      <div class="modal-body" style="padding:22px;">
        <p style="font-size:13px;color:#374151;margin:0 0 5px;">Archive this class:</p>
        <p style="font-size:15px;font-weight:700;color:#0f172a;margin:0 0 16px;" id="archiveClassName"></p>
        <label style="display:block;font-size:12px;font-weight:600;color:#374151;margin-bottom:6px;">School Year <span style="color:#ef4444;">*</span></label>
        <input type="text" id="archiveYear" style="width:100%;padding:10px 13px;border:1.5px solid #e2e8f0;border-radius:9px;font-size:13px;font-family:'Inter',sans-serif;background:#f9fafb;" placeholder="e.g. 2024-2025">
        <p style="font-size:11px;color:#94a3b8;margin:8px 0 0;"><i class="fa fa-info-circle"></i> The class will be moved to History. Students can still view their records.</p>
      </div>
      <div style="padding:14px 22px;border-top:1px solid #f1f5f9;display:flex;justify-content:flex-end;gap:10px;">
        <button type="button" style="padding:9px 18px;background:#f1f5f9;color:#475569;border:none;border-radius:9px;font-size:13px;font-weight:600;font-family:'Inter',sans-serif;cursor:pointer;" data-dismiss="modal">Cancel</button>
        <button type="button" id="btnArchiveConfirm" style="padding:9px 20px;background:linear-gradient(135deg,#f59e0b,#d97706);color:#fff;border:none;border-radius:9px;font-size:13px;font-weight:600;font-family:'Inter',sans-serif;cursor:pointer;display:inline-flex;align-items:center;gap:7px;"><i class="fa fa-archive"></i> Archive</button>
      </div>
    </div>
  </div>
</div>
<?php include '../includes/scripts.php'; ?>
<script>
// ── Tab switching ──────────────────────────────────────────────────────────
function switchTab(tabId, btn){
  document.querySelectorAll('.tab-panel').forEach(function(p){ p.classList.remove('active'); });
  document.querySelectorAll('.tab-btn').forEach(function(b){ b.classList.remove('active'); });
  document.getElementById(tabId).classList.add('active');
  btn.classList.add('active');
}

function filterCards(){
  var q=document.getElementById('classSearch').value.toLowerCase();
  var cards=document.querySelectorAll('#classesGrid .cc');
  var visible=0;
  cards.forEach(function(c){var match=c.dataset.name.includes(q);c.style.display=match?'':'none';if(match)visible++;});
  var el=document.getElementById('visibleCount');
  if(el) el.textContent=visible+' class'+(visible!==1?'es':'');
}

function filterArchive(){
  var q=document.getElementById('archiveSearch').value.toLowerCase();
  document.querySelectorAll('#archiveGrid .cc').forEach(function(c){
    c.style.display=c.dataset.name.includes(q)?'':'none';
  });
}

// ── Archive modal ──────────────────────────────────────────────────────────
var _archiveId = null;
function openArchiveModal(id, name){
  _archiveId = id;
  document.getElementById('archiveClassName').textContent = name;
  // Auto-fill school year
  var y = new Date().getFullYear();
  var m = new Date().getMonth()+1;
  document.getElementById('archiveYear').value = m >= 6 ? y+'-'+(y+1) : (y-1)+'-'+y;
  $('#archiveModal').modal('show');
}
$('#btnArchiveConfirm').on('click', function(){
  if(!_archiveId) return;
  var sy = $('#archiveYear').val().trim();
  $(this).prop('disabled',true).html('<i class="fa fa-spinner fa-spin"></i>');
  $.post('../shared/class_archive.php',{action:'archive',class_id:_archiveId,school_year:sy},function(res){
    $('#btnArchiveConfirm').prop('disabled',false).html('<i class="fa fa-archive"></i> Archive');
    if(res.success){ $('#archiveModal').modal('hide'); location.reload(); }
    else alert(res.msg||'Failed to archive.');
  },'json');
});

// ── Unarchive ──────────────────────────────────────────────────────────────
function unarchiveClass(id, name){
  if(!confirm('Restore "'+name+'" to active classes?')) return;
  $.post('../shared/class_archive.php',{action:'unarchive',class_id:id},function(res){
    if(res.success) location.reload();
    else alert(res.msg||'Failed to restore.');
  },'json');
}
$('#btnCreate').on('click',function(){
  var subject=$('#create_subject').val().trim();
  if(!subject){showAlert('#createAlert','danger','Subject name is required.');return;}
  var program=$('#create_program').val();
  var year=$('#create_year').val();
  var section=$('#create_section').val().trim().toUpperCase();
  if(!program){showAlert('#createAlert','danger','Course is required.');return;}
  if(!year){showAlert('#createAlert','danger','Year level is required.');return;}
  if(!section){showAlert('#createAlert','danger','Section is required (e.g. A, B, 1A).');return;}
  // Collect per-day schedule
  var schedRows=document.querySelectorAll('.day-time-row');
  if(schedRows.length===0){showAlert('#createAlert','danger','Please select at least one day.');return;}
  var scheduleJson=[];
  var valid=true;
  schedRows.forEach(function(row){
    var day=row.dataset.day;
    var ts=row.querySelector('.row-ts').value;
    var te=row.querySelector('.row-te').value;
    if(!ts){showAlert('#createAlert','danger',day+': Start time is required.');valid=false;return;}
    if(!te){showAlert('#createAlert','danger',day+': End time is required.');valid=false;return;}
    if(te<=ts){showAlert('#createAlert','danger',day+': End time must be after start time.');valid=false;return;}
    scheduleJson.push({day:day,start:ts,end:te});
  });
  if(!valid)return;
  var room=$('#create_room').val().trim();
  $(this).prop('disabled',true).html('<i class="fa fa-spinner fa-spin"></i> Creating...');
  $.post('../shared/class_save.php',{
    action:'create',subject:subject,
    program_code:program,year_level:year,section:section,
    schedule_json:JSON.stringify(scheduleJson),
    schedule_room:room
  },function(res){
    $('#btnCreate').prop('disabled',false).html('<i class="fa fa-save"></i> Create Class');
    if(res.success){showAlert('#createAlert','success','Class created!'+(res.auto_enrolled>0?' &mdash; <b>'+res.auto_enrolled+'</b> student'+(res.auto_enrolled!==1?'s':'')+' auto-enrolled':''));setTimeout(function(){location.reload();},1600);}
    else showAlert('#createAlert','danger',res.msg);
  },'json');
});
function showAlert(el,type,msg){$(el).attr('class','m-alert '+type).html('<i class="fa fa-'+(type==='success'?'check-circle':'exclamation-circle')+'"></i> <span>'+msg+'</span>').show();}


// Day checkbox toggle — adds/removes a per-day time row
var DAY_ORDER=['Mon','Tue','Wed','Thu','Fri','Sat'];
document.querySelectorAll('.day-lbl').forEach(function(lbl){
  lbl.addEventListener('click',function(){
    var cb=this.querySelector('.day-cb');
    cb.checked=!cb.checked;
    var day=this.dataset.day;
    if(cb.checked){
      this.style.background='#f0fdf4';this.style.borderColor='#10b981';this.style.color='#059669';
      addDayRow(day);
    } else {
      this.style.background='#fff';this.style.borderColor='#e2e8f0';this.style.color='#475569';
      removeDayRow(day);
    }
  });
});

function addDayRow(day){
  // Check if row already exists
  if(document.querySelector('.day-time-row[data-day="'+day+'"]')) return;
  
  var container=document.getElementById('dayTimeRows');
  var row=document.createElement('div');
  row.className='day-time-row';row.dataset.day=day;
  row.style.cssText='display:grid;grid-template-columns:64px 1fr 1fr;align-items:center;gap:10px;background:#fff;border:1.5px solid #e2e8f0;border-radius:9px;padding:9px 12px;';
  row.innerHTML='<span style="font-size:12px;font-weight:700;color:#059669;background:#f0fdf4;padding:3px 8px;border-radius:6px;text-align:center;">'+day+'</span>'
    +'<div><label style="display:block;font-size:10px;font-weight:600;color:#94a3b8;margin-bottom:3px;">Start Time</label><input type="time" class="row-ts" style="width:100%;padding:7px 9px;border:1.5px solid #e2e8f0;border-radius:7px;font-size:13px;font-family:Inter,sans-serif;"></div>'
    +'<div><label style="display:block;font-size:10px;font-weight:600;color:#94a3b8;margin-bottom:3px;">End Time</label><input type="time" class="row-te" style="width:100%;padding:7px 9px;border:1.5px solid #e2e8f0;border-radius:7px;font-size:13px;font-family:Inter,sans-serif;"></div>';
  // Insert in day order
  var rows=container.querySelectorAll('.day-time-row');
  var inserted=false;
  rows.forEach(function(r){
    if(!inserted && DAY_ORDER.indexOf(r.dataset.day)>DAY_ORDER.indexOf(day)){
      container.insertBefore(row,r);inserted=true;
    }
  });
  if(!inserted) container.appendChild(row);
}

function removeDayRow(day){
  var row=document.querySelector('.day-time-row[data-day="'+day+'"]');
  if(row) row.remove();
}

$('#createClassModal').on('hidden.bs.modal',function(){
  $('#create_subject').val('');
  $('#create_room').val('');
  $('#create_program').val('');
  $('#create_year').val('');
  $('#create_section').val('');
  document.getElementById('dayTimeRows').innerHTML='';
  document.querySelectorAll('.day-cb').forEach(function(cb){
    cb.checked=false;
    var lbl=cb.closest('.day-lbl');
    lbl.style.background='#fff';lbl.style.borderColor='#e2e8f0';lbl.style.color='#475569';
  });
  $('#createAlert').hide();
});
var _deleteId=null;
function confirmDelete(id,name){_deleteId=id;$('#deleteClassName').text(name);$('#deleteAlert').hide();$('#btnDeleteConfirm').prop('disabled',false).html('<i class="fa fa-trash"></i> Delete');$('#deleteClassModal').modal('show');}
$('#btnDeleteConfirm').on('click',function(){
  if(!_deleteId)return;
  $(this).prop('disabled',true).html('<i class="fa fa-spinner fa-spin"></i> Deleting...');
  $.post('../shared/class_delete.php',{class_id:_deleteId},function(res){
    if(res.success){$('#deleteClassModal').modal('hide');setTimeout(function(){location.reload();},400);}
    else{$('#btnDeleteConfirm').prop('disabled',false).html('<i class="fa fa-trash"></i> Delete');showAlert('#deleteAlert','danger',res.msg);}
  },'json');
});
function openSidebar(){document.getElementById('sidebar').classList.add('open');document.getElementById('sidebarOverlay').classList.add('active');}
function closeSidebar(){document.getElementById('sidebar').classList.remove('open');document.getElementById('sidebarOverlay').classList.remove('active');}
</script>
</body>
</html>
