<?php
include '../includes/session.php';
include '../includes/conn.php';
include '../includes/programs.php';

if (!in_array(strtoupper($user['user_group'] ?? ''), ['TEACHER', 'ADMIN'])) {
    header('Location: ' . cenlearn_base_url() . '/');
    exit;
}

$tc = $conn->real_escape_string($user['user_code']);
$initials = $user['initials'] ?? 'TC';
$displayName = $user['display_name'] ?? 'Teacher';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>CenLearn — Subject &amp; Past Quiz Repository</title>
  <link rel="stylesheet" href="bower_components/bootstrap/dist/css/bootstrap.min.css">
  <link rel="stylesheet" href="bower_components/font-awesome/css/font-awesome.min.css">
  <link rel="stylesheet" href="dist/css/cenlearn.css">
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="dist/css/cenlearn-teacher-ui.css?v=2.2">
  <style>
    *,*::before,*::after{box-sizing:border-box;}
    body{font-family:'Inter',sans-serif;background:#f0f4f8;margin:0;color:#1e293b;-webkit-font-smoothing:antialiased;}

    /* Erase dark screen / backdrop for past subject repository materials and quizzes */
    .modal-backdrop,
    .modal-backdrop.in,
    .modal-backdrop.fade.in {
      display: none !important;
      opacity: 0 !important;
      visibility: hidden !important;
      background: transparent !important;
      pointer-events: none !important;
    }
    .modal {
      background: transparent !important;
    }

    /* Sidebar */
    .td-sidebar{position:fixed;top:0;left:0;width:240px;height:100vh;background:linear-gradient(180deg,#0a1f0f 0%,#0d3320 55%,#065f46 100%);display:flex;flex-direction:column;z-index:200;transition:transform .25s cubic-bezier(.4,0,.2,1);transform:translateX(-240px);}
    .td-sidebar.open{transform:translateX(0);}
    @media(min-width:901px){.td-sidebar{transform:translateX(0);}}
    .sb-brand{padding:14px 16px 12px;border-bottom:1px solid rgba(255,255,255,.08);}
    .sb-logo{width:30px;height:30px;border-radius:7px;background:linear-gradient(135deg,#10b981,#059669);display:inline-flex;align-items:center;justify-content:center;margin-bottom:4px;box-shadow:0 2px 8px rgba(16,185,129,.35);}
    .sb-logo i{color:#fff;font-size:13px;}
    .sb-brand h2{color:#fff;font-size:15px;font-weight:800;margin:0;}
    .sb-brand h2 span{color:#34d399;}
    .sb-brand p{color:rgba(255,255,255,.35);font-size:9px;margin:1px 0 0;}
    .sb-nav{flex:1;padding:8px 0;overflow-y:auto;}
    .sb-section{padding:6px 16px 3px;font-size:8.5px;font-weight:700;color:rgba(255,255,255,.25);letter-spacing:1.3px;text-transform:uppercase;}
    .sb-nav ul{list-style:none;margin:0;padding:0;}
    .sb-nav li a{display:flex;align-items:center;gap:9px;padding:8px 16px;color:rgba(255,255,255,.6);text-decoration:none;font-size:12px;font-weight:500;transition:all .18s;border-left:3px solid transparent;}
    .sb-nav li a:hover{background:rgba(255,255,255,.07);color:#fff;}
    .sb-nav li.active a{background:rgba(52,211,153,.12);color:#fff;border-left-color:#34d399;}
    .sb-nav li a i{width:16px;text-align:center;font-size:13px;}
    .sb-footer{padding:10px 16px;border-top:1px solid rgba(255,255,255,.07);}
    .sb-user{display:flex;align-items:center;gap:8px;margin-bottom:6px;}
    .sb-av{width:28px;height:28px;border-radius:7px;background:linear-gradient(135deg,#10b981,#059669);display:flex;align-items:center;justify-content:center;font-size:11px;font-weight:800;color:#fff;flex-shrink:0;}
    .sb-meta strong{display:block;color:#fff;font-size:11px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:140px;}
    .sb-meta span{color:rgba(255,255,255,.4);font-size:9px;}
    .sb-out{display:flex;align-items:center;justify-content:center;gap:5px;padding:6px;width:100%;background:rgba(255,255,255,.07);color:rgba(255,255,255,.6);border:1px solid rgba(255,255,255,.1);border-radius:6px;font-size:11px;font-weight:500;text-decoration:none;transition:background .2s;}
    .sb-out:hover{background:rgba(255,255,255,.13);color:#fff;}

    /* Main Layout (aligned with Classes page) */
    .t-main{margin-left:0;min-height:100vh;display:flex;flex-direction:column;}
    @media(min-width:901px){.t-main{margin-left:240px;}}
    .t-topbar{background:#fff;padding:0 28px;height:62px;display:flex;align-items:center;justify-content:space-between;border-bottom:1px solid #e2e8f0;position:sticky;top:0;z-index:50;box-shadow:0 1px 4px rgba(0,0,0,.04);gap:12px;flex-wrap:wrap;}
    .t-topbar h3{font-size:16px;font-weight:700;color:#0f172a;margin:0;}
    .t-topbar p{font-size:12px;color:#64748b;margin:0;}
    .t-content{padding:26px 28px 52px;flex:1;max-width:1380px;margin:0 auto;width:100%;box-sizing:border-box;}

    .top-stats-card{background:#fff;border:1.5px solid #e2e8f0;border-radius:12px;padding:12px 18px;display:grid;grid-template-columns:repeat(4,1fr);margin-bottom:18px;box-shadow:0 3px 14px rgba(0,0,0,.02);gap:8px;}
    .stat-item{display:flex;align-items:center;gap:12px;min-width:0;}
    .stat-item:not(:last-child){border-right:1px solid #f1f5f9;padding-right:14px;}
    .stat-item:not(:first-child){padding-left:14px;}
    .stat-circle{width:38px;height:38px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:15px;flex-shrink:0;}
    .stat-info span{display:block;font-size:11.5px;font-weight:600;color:#64748b;}
    .stat-info strong{font-size:18px;font-weight:800;line-height:1.2;}

    .filter-tabs-row{display:flex;align-items:center;justify-content:space-between;gap:16px;margin-bottom:20px;flex-wrap:wrap;}
    .search-box-modern{position:relative;flex:1;min-width:220px;}
    .search-box-modern input{width:100%;padding:11px 16px 11px 42px;border:1.5px solid #e2e8f0;border-radius:11px;font-size:13px;font-family:'Inter',sans-serif;background:#fff;color:#1e293b;box-shadow:0 2px 6px rgba(0,0,0,.02);}
    .search-box-modern input:focus{outline:none;border-color:#10b981;box-shadow:0 0 0 3px rgba(16,185,129,.12);}
    .search-box-modern i{position:absolute;left:15px;top:50%;transform:translateY(-50%);color:#94a3b8;font-size:14px;}
    .repo-filter-selects{display:flex;align-items:center;gap:8px;flex-wrap:wrap;}
    .fc-sm{padding:10px 12px;min-height:42px;border:1.5px solid #e2e8f0;border-radius:11px;font-size:12.5px;font-family:'Inter',sans-serif;color:#1e293b;background:#fff;outline:none;cursor:pointer;}
    .fc-sm:focus{border-color:#10b981;}

    .class-row-card{background:#fff;border:1px solid #e2e8f0;border-radius:14px;padding:12px 18px;margin-bottom:10px;display:flex;align-items:center;justify-content:space-between;gap:16px;box-shadow:0 2px 8px rgba(15,23,42,.03);transition:all .18s;}
    .class-row-card:hover{transform:translateY(-2px);box-shadow:0 8px 24px rgba(37,99,235,.08);border-color:#cbd5e1;}
    .class-row-card.archived{opacity:.92;}
    .crc-left{display:flex;align-items:center;gap:16px;min-width:0;flex:1;}
    .crc-icon{width:48px;height:48px;min-width:48px;border-radius:12px;background:linear-gradient(135deg,#7c3aed,#8b5cf6);display:flex;align-items:center;justify-content:center;color:#fff;font-size:20px;flex-shrink:0;}
    .crc-info{min-width:0;flex:1;}
    .crc-title{font-size:15px;font-weight:800;color:#0f2744;margin:0 0 6px;line-height:1.25;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;}
    .crc-meta-row{display:flex;align-items:center;gap:12px;flex-wrap:wrap;row-gap:6px;}
    .meta-item-box{display:inline-flex;align-items:center;gap:8px;}
    .meta-text-stack{display:flex;flex-direction:column;}
    .meta-text-stack .meta-val{font-weight:800;font-size:12.5px;color:#0f172a;line-height:1.15;}
    .meta-text-stack .meta-sub{font-size:10px;font-weight:500;color:#64748b;}
    .meta-v-divider{width:1px;height:22px;background:#e2e8f0;flex-shrink:0;}
    .pill-students-blue,.student-badge-blue{background:#eff6ff;color:#1d4ed8;font-size:12px;font-weight:700;padding:5px 12px;border-radius:8px;border:1px solid #bfdbfe;display:inline-flex;align-items:center;gap:6px;}
    .pill-code-green,.code-badge-green{background:#ecfdf5;color:#047857;font-size:12px;font-weight:700;padding:5px 12px;border-radius:8px;border:1px solid #a7f3d0;display:inline-flex;align-items:center;gap:6px;}
    .pill-status-arch{background:#fef3c7;color:#92400e;border:1px solid #fde68a;font-size:11px;font-weight:700;padding:4px 10px;border-radius:8px;display:inline-flex;align-items:center;gap:4px;}
    .pill-status-active{background:#f0fdf4;color:#166534;border:1px solid #bbf7d0;font-size:11px;font-weight:700;padding:4px 10px;border-radius:8px;display:inline-flex;align-items:center;gap:4px;}
    .crc-actions{display:flex;align-items:center;gap:8px;flex-shrink:0;flex-wrap:wrap;}
    .crc-btn{display:inline-flex;align-items:center;justify-content:center;gap:6px;padding:8px 14px;border-radius:9px;font-size:12.5px;font-weight:600;font-family:'Inter',sans-serif;text-decoration:none;cursor:pointer;border:none;min-height:36px;transition:all .15s;}
    .crc-btn.open-btn{background:#0284c7;color:#fff;box-shadow:0 3px 10px rgba(2,132,199,.25);}
    .crc-btn.open-btn:hover{background:#0369a1;color:#fff;text-decoration:none;}
    .crc-btn.record-btn{background:#059669;color:#fff;box-shadow:0 3px 10px rgba(5,150,105,.25);}
    .crc-btn.record-btn:hover{background:#047857;color:#fff;}
    .sec-hdr{display:flex;align-items:center;justify-content:space-between;margin-bottom:12px;flex-wrap:wrap;gap:8px;}
    .repo-ay-block{margin-bottom:22px;}
    .repo-ay-hdr{display:flex;align-items:center;justify-content:space-between;padding:10px 14px;background:#fff;border:1px solid #e2e8f0;border-left:4px solid #10b981;border-radius:12px;margin-bottom:10px;box-shadow:0 1px 3px rgba(0,0,0,.02);flex-wrap:wrap;gap:8px;}
    .repo-ay-badge{display:inline-flex;align-items:center;gap:6px;font-size:13px;font-weight:800;color:#0f172a;}
    .repo-ay-badge i{color:#10b981;}
    .repo-ay-count{font-size:12px;font-weight:600;color:#64748b;background:#f8fafc;border:1px solid #e2e8f0;padding:3px 10px;border-radius:8px;}
    .crc-subline{font-size:12px;font-weight:600;color:#64748b;margin:0 0 8px;line-height:1.4;word-wrap:break-word;}
    .crc-meta-row.compact{gap:8px;}
    .repo-ay-block .crc-title{white-space:normal;text-transform:none;font-size:14px;}

    .btn-repo{display:inline-flex;align-items:center;justify-content:center;gap:4px;padding:8px 14px;border-radius:9px;font-size:12px;font-weight:600;font-family:'Inter',sans-serif;cursor:pointer;border:1px solid transparent;transition:all .15s;}
    .btn-repo-primary{background:linear-gradient(135deg,#10b981,#059669);color:#fff;}
    .btn-repo-secondary{background:#f1f5f9;border-color:#e2e8f0;color:#475569;}

    /* Modals */
    .q-item{background:#f8fafc;border:1px solid #e2e8f0;border-radius:7px;padding:7px 9px;margin-bottom:5px;}
    .q-item-hdr{display:flex;align-items:center;justify-content:space-between;margin-bottom:2px;font-size:10px;font-weight:700;color:#64748b;}
    .q-text{font-size:11.5px;font-weight:600;color:#0f172a;margin-bottom:4px;}
    .q-opt{font-size:10.5px;padding:3px 6px;border-radius:4px;margin-bottom:2px;background:#fff;border:1px solid #e2e8f0;}
    .q-opt.correct{background:#dcfce7;border-color:#86efac;color:#166534;font-weight:700;}

    .an-empty{text-align:center;padding:30px 14px;color:#94a3b8;}
    .an-empty i{font-size:24px;opacity:.35;display:block;margin-bottom:6px;}
    .an-empty p{font-size:11.5px;margin:0;}
    footer.repo-footer{text-align:center;padding:10px;font-size:10.5px;color:#94a3b8;border-top:1px solid #e2e8f0;background:#fff;margin-top:auto;}

    @media(max-width:900px){
      .t-topbar{padding:0 12px;height:auto;min-height:52px;}
      .t-content{padding:16px 12px 36px;}
      .top-stats-card{grid-template-columns:repeat(2,1fr);}
      .stat-item:not(:last-child){border-right:none;padding-right:0;}
      .stat-item:not(:first-child){padding-left:0;}
    }
    @media(max-width:620px){
      .class-row-card{flex-direction:column;align-items:flex-start;}
      .crc-left{width:100%;}
      .crc-actions{width:100%;}
      .crc-btn{flex:1;}
      .repo-filter-selects{width:100%;}
      .fc-sm{width:100%;}
      .meta-v-divider{display:none;}
    }
  </style>
</head>
<body class="tch-ui">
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
      <li><a href="quizzes"><i class="fa fa-question-circle"></i> Quizzes</a></li>
      <li><a href="assignments"><i class="fa fa-database"></i> Assignments</a></li>
      <li><a href="attendance"><i class="fa fa-calendar-check-o"></i> Attendance</a></li>
      <li><a href="class_record"><i class="fa fa-table"></i> Class Record</a></li>
      <li class="active"><a href="subject_repository"><i class="fa fa-archive"></i> Past Subject Repository</a></li>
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

<div class="t-main">
  <header class="t-topbar">
    <div style="display:flex;align-items:center;gap:12px;min-width:0;">
      <button class="cl-hamburger" onclick="openSidebar()" aria-label="Menu"><i class="fa fa-bars"></i></button>
      <div style="min-width:0;">
        <h3>Past Subject Repository</h3>
        <p>Browse archived subjects, materials, and quiz banks</p>
      </div>
    </div>
    <button type="button" class="btn-repo btn-repo-secondary" onclick="loadSubjects()" style="flex:none;">
      <i class="fa fa-refresh"></i> Refresh
    </button>
  </header>

  <div class="t-content">

    <div class="top-stats-card">
      <div class="stat-item">
        <div class="stat-circle" style="background:#f1f5f9;color:#0f172a;"><i class="fa fa-book"></i></div>
        <div class="stat-info"><span>Subjects</span><strong id="statTotalSubs" style="color:#0f172a;">-</strong></div>
      </div>
      <div class="stat-item">
        <div class="stat-circle" style="background:#ede9fe;color:#7c3aed;"><i class="fa fa-question-circle"></i></div>
        <div class="stat-info"><span>Quizzes</span><strong id="statTotalQuizzes" style="color:#7c3aed;">-</strong></div>
      </div>
      <div class="stat-item">
        <div class="stat-circle" style="background:#dcfce7;color:#10b981;"><i class="fa fa-user"></i></div>
        <div class="stat-info"><span>Faculty</span><strong id="statTotalFaculty" style="color:#10b981;">-</strong></div>
      </div>
      <div class="stat-item">
        <div class="stat-circle" style="background:#ffedd5;color:#f59e0b;"><i class="fa fa-archive"></i></div>
        <div class="stat-info"><span>Archived</span><strong id="statArchived" style="color:#f59e0b;">-</strong></div>
      </div>
    </div>

    <div class="filter-tabs-row">
      <div class="search-box-modern">
        <i class="fa fa-search"></i>
        <input type="text" id="searchInput" placeholder="Search subject, code, or instructor..." onkeyup="filterSubjects()">
      </div>
      <div class="repo-filter-selects">
        <select id="programSelect" class="fc-sm" onchange="loadSubjects()">
          <option value="">All Programs</option>
          <?php if(!empty($BCC_PROGRAMS)): ?>
            <?php foreach($BCC_PROGRAMS as $p): ?>
              <option value="<?php echo htmlspecialchars($p['code']); ?>"><?php echo htmlspecialchars($p['code'].' — '.$p['desc']); ?></option>
            <?php endforeach; ?>
          <?php else: ?>
            <option value="IS">IS — Information Systems</option>
            <option value="CRIM">CRIM — Criminology</option>
            <option value="ARTS">ARTS — Arts (BSOA, AB)</option>
            <option value="EDUCATION">EDUCATION — Education</option>
          <?php endif; ?>
        </select>
        <select id="statusSelect" class="fc-sm" onchange="loadSubjects()">
          <option value="archived">Past / Archived</option>
          <option value="all">All Subjects</option>
          <option value="active">Active Only</option>
        </select>
      </div>
    </div>

    <div class="sec-hdr">
      <h4 style="font-size:15px;font-weight:700;color:#0f172a;margin:0;display:flex;align-items:center;gap:8px;">
        <i class="fa fa-archive" style="color:#10b981;"></i> Repository Subjects
      </h4>
      <span id="repoVisibleCount" style="font-size:13px;color:#64748b;font-weight:500;">Loading...</span>
    </div>

    <div id="subjectsContainer">
      <div style="text-align:center;padding:30px;color:#94a3b8;"><i class="fa fa-spinner fa-spin fa-2x"></i></div>
    </div>

  </div>
  <footer class="repo-footer">CenLearn</footer>
</div>

<!-- Modal: Subject Details & Learning Materials -->
<div class="modal fade" id="subjectDetailModal" tabindex="-1" data-backdrop="false">
  <div class="modal-dialog modal-lg">
    <div class="modal-content" style="border:none;border-radius:12px;overflow:hidden;box-shadow:0 20px 40px -10px rgba(0,0,0,0.22), 0 0 0 1px rgba(0,0,0,0.08);">
      <div style="padding:10px 14px;background:linear-gradient(135deg,#0a1f0f,#059669);display:flex;align-items:center;justify-content:space-between;color:#fff;">
        <h4 id="sdModalTitle" style="font-size:13px;font-weight:700;margin:0;color:#fff;"><i class="fa fa-book"></i> Subject Details</h4>
        <button type="button" class="close" data-dismiss="modal" style="color:#fff;opacity:.8;">&times;</button>
      </div>
      <div class="modal-body" style="padding:12px 14px;" id="sdModalBody">
        <div style="text-align:center;padding:20px;"><i class="fa fa-spinner fa-spin fa-2x"></i></div>
      </div>
    </div>
  </div>
</div>

<!-- Modal: Past Quizzes of Subject -->
<div class="modal fade" id="pastQuizzesModal" tabindex="-1" data-backdrop="false">
  <div class="modal-dialog modal-lg">
    <div class="modal-content" style="border:none;border-radius:12px;overflow:hidden;box-shadow:0 20px 40px -10px rgba(0,0,0,0.22), 0 0 0 1px rgba(0,0,0,0.08);">
      <div style="padding:10px 14px;background:linear-gradient(135deg,#6d28d9,#8b5cf6);display:flex;align-items:center;justify-content:space-between;color:#fff;">
        <h4 id="pqModalTitle" style="font-size:13px;font-weight:700;margin:0;color:#fff;"><i class="fa fa-question-circle"></i> Subject Quizzes</h4>
        <button type="button" class="close" data-dismiss="modal" style="color:#fff;opacity:.8;">&times;</button>
      </div>
      <div class="modal-body" style="padding:12px 14px;" id="pqModalBody">
        <div style="text-align:center;padding:20px;"><i class="fa fa-spinner fa-spin fa-2x"></i></div>
      </div>
    </div>
  </div>
</div>

<!-- Modal: Preview Quiz Questions -->
<div class="modal fade" id="previewQuizModal" tabindex="-1" data-backdrop="false">
  <div class="modal-dialog modal-lg">
    <div class="modal-content" style="border:none;border-radius:12px;overflow:hidden;box-shadow:0 20px 40px -10px rgba(0,0,0,0.22), 0 0 0 1px rgba(0,0,0,0.08);">
      <div style="padding:10px 14px;background:linear-gradient(135deg,#0284c7,#0369a1);display:flex;align-items:center;justify-content:space-between;color:#fff;">
        <div>
          <h4 id="prevQuizTitle" style="font-size:13px;font-weight:700;margin:0;color:#fff;"><i class="fa fa-eye"></i> Question Bank Preview</h4>
          <span id="prevQuizMeta" style="font-size:10px;opacity:.85;"></span>
        </div>
        <button type="button" class="close" data-dismiss="modal" style="color:#fff;opacity:.8;">&times;</button>
      </div>
      <div class="modal-body" style="padding:12px 14px;max-height:70vh;overflow-y:auto;" id="prevQuizBody">
        <div style="text-align:center;padding:20px;"><i class="fa fa-spinner fa-spin fa-2x"></i></div>
      </div>
      <div class="modal-footer" style="padding:8px 14px;background:#fafbfc;border-top:1px solid #f1f5f9;display:flex;align-items:center;justify-content:space-between;">
        <span id="prevQuizFooterInfo" style="font-size:10.5px;color:#64748b;"></span>
        <button type="button" id="btnCloneFromPreview" class="btn-repo btn-repo-primary" style="padding:5px 12px;height:28px;flex:none;">
          <i class="fa fa-clone"></i> Clone This Quiz to My Class
        </button>
      </div>
    </div>
  </div>
</div>

<!-- Modal: Clone Quiz to My Active Class -->
<div class="modal fade" id="cloneQuizModal" tabindex="-1" data-backdrop="false">
  <div class="modal-dialog">
    <div class="modal-content" style="border:none;border-radius:12px;overflow:hidden;box-shadow:0 20px 40px -10px rgba(0,0,0,0.22), 0 0 0 1px rgba(0,0,0,0.08);">
      <div style="padding:10px 14px;background:linear-gradient(135deg,#10b981,#059669);display:flex;align-items:center;justify-content:space-between;color:#fff;">
        <h4 style="font-size:13px;font-weight:700;margin:0;color:#fff;"><i class="fa fa-clone"></i> Clone Quiz to My Class</h4>
        <button type="button" class="close" data-dismiss="modal" style="color:#fff;opacity:.8;">&times;</button>
      </div>
      <div class="modal-body" style="padding:14px;">
        <input type="hidden" id="clone_source_quiz_id">
        <div style="margin-bottom:10px;">
          <label style="font-size:11px;font-weight:700;color:#374151;display:block;margin-bottom:3px;">Original Quiz Title:</label>
          <div id="clone_orig_title" style="font-size:11.5px;padding:6px 8px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:6px;color:#0f172a;font-weight:600;"></div>
        </div>
        <div style="margin-bottom:10px;">
          <label style="font-size:11px;font-weight:700;color:#374151;display:block;margin-bottom:3px;">New Quiz Title in My Class:</label>
          <input type="text" id="clone_new_title" class="fc-sm" style="width:100%;" placeholder="Enter title...">
        </div>
        <div style="margin-bottom:12px;">
          <label style="font-size:11px;font-weight:700;color:#374151;display:block;margin-bottom:3px;">Select Destination Class <span style="color:#ef4444;">*</span>:</label>
          <select id="clone_target_class" class="fc-sm" style="width:100%;">
            <option value="">— Loading your active classes —</option>
          </select>
        </div>
        <div id="cloneAlert" style="display:none;font-size:11.5px;padding:7px 10px;border-radius:6px;"></div>
      </div>
      <div class="modal-footer" style="padding:10px 14px;border-top:1px solid #f1f5f9;">
        <button type="button" class="btn-repo btn-repo-secondary" data-dismiss="modal">Cancel</button>
        <button type="button" id="btnSubmitClone" class="btn-repo btn-repo-primary" onclick="submitCloneQuiz()"><i class="fa fa-check"></i> Clone Quiz</button>
      </div>
    </div>
  </div>
</div>

<script src="bower_components/jquery/dist/jquery.min.js"></script>
<script src="bower_components/bootstrap/dist/js/bootstrap.min.js"></script>
<script src="dist/js/cenlearn-dialog.js?v=2.6"></script>
<script>
const CENLEARN_BASE_URL = '<?php echo cenlearn_base_url(); ?>';
const REPOSITORY_HANDLER_URL = CENLEARN_BASE_URL + '/system/shared/repository_handler.php';

var rawSubjects = [];
var myActiveClasses = [];
var currentSubjectQuizzes = {};
var currentPreviewQuizId = 0;

function openSidebar(){ document.getElementById('sidebar').classList.add('open'); document.getElementById('sidebarOverlay').classList.add('active'); }
function closeSidebar(){ document.getElementById('sidebar').classList.remove('open'); document.getElementById('sidebarOverlay').classList.remove('active'); }

$(document).ready(function(){
  loadSubjects();
  loadMyClasses();

  // Erase dark screen / backdrop for past subject repository materials and quizzes
  $('.modal').on('show.bs.modal shown.bs.modal', function(){
    $('.modal-backdrop').remove();
    $('body').removeClass('modal-open').css('padding-right', '');
  });
  $('.modal').on('click', function(e){
    if ($(e.target).hasClass('modal')) {
      $(this).modal('hide');
    }
  });
});

function loadMyClasses(){
  $.get(REPOSITORY_HANDLER_URL, { action:'get_my_active_classes' }, function(r){
    if(r.success){
      myActiveClasses = r.classes || [];
      var sel = $('#clone_target_class');
      sel.empty();
      if(myActiveClasses.length === 0){
        sel.append('<option value="">⚠️ No active classes found. Create a class first.</option>');
      } else {
        sel.append('<option value="">— Select destination class —</option>');
        var grouped = {};
        myActiveClasses.forEach(function(c){
          var yr = (c.year_level || '').toString().trim();
          var yKey = (yr && yr !== '0') ? yr : 'Other';
          if (!grouped[yKey]) grouped[yKey] = [];
          grouped[yKey].push(c);
        });

        Object.keys(grouped).forEach(function(yKey){
          var isNum = !isNaN(parseInt(yKey));
          var grpLabel = isNum ? (yKey + (yKey === '1' ? 'st' : (yKey === '2' ? 'nd' : (yKey === '3' ? 'rd' : 'th'))) + ' Year Classes') : 'Other Classes';
          var optGroup = $('<optgroup>').attr('label', grpLabel);
          grouped[yKey].forEach(function(c){
            var sec = c.section ? ' (Sec ' + c.section + ')' : '';
            var prog = c.program_code ? ' [' + c.program_code + ']' : '';
            optGroup.append('<option value="'+c.id+'">'+escapeHtml(c.class_name + sec + prog)+'</option>');
          });
          sel.append(optGroup);
        });
      }
    }
  }, 'json');
}

function loadSubjects(){
  $('#subjectsContainer').html('<div style="text-align:center;padding:30px;color:#94a3b8;"><i class="fa fa-spinner fa-spin fa-2x"></i></div>');
  
  var params = {
    action: 'get_subjects',
    program_code: $('#programSelect').val(),
    status: $('#statusSelect').val(),
    search: $('#searchInput').val().trim()
  };

  $.get(REPOSITORY_HANDLER_URL, params, function(r){
    if(!r.success){
      $('#subjectsContainer').html('<div class="an-empty"><p style="color:#ef4444;">'+escapeHtml(r.msg||'Failed to load subjects')+'</p></div>');
      return;
    }

    rawSubjects = r.subjects || [];

    // Populate stats
    if(r.stats){
      $('#statTotalSubs').text(r.stats.total_subjects ?? 0);
      $('#statTotalQuizzes').text(r.stats.total_quizzes ?? 0);
      $('#statTotalFaculty').text(r.stats.total_faculty ?? 0);
      $('#statArchived').text(r.stats.archived_count ?? 0);
    }

    renderSubjects(rawSubjects);
  }, 'json');
}

function filterSubjects(){
  var q = ($('#searchInput').val() || '').toLowerCase().trim();
  if(!q){
    renderSubjects(rawSubjects);
    return;
  }
  var filtered = rawSubjects.filter(function(s){
    var name = (s.class_name || '').toLowerCase();
    var subj = (s.subject || '').toLowerCase();
    var code = (s.class_code || '').toLowerCase();
    var tName = ((s.teacher_first_name || '') + ' ' + (s.teacher_last_name || '')).toLowerCase();
    return name.indexOf(q) !== -1 || subj.indexOf(q) !== -1 || code.indexOf(q) !== -1 || tName.indexOf(q) !== -1;
  });
  renderSubjects(filtered);
}

function renderSubjects(list){
  var countEl = document.getElementById('repoVisibleCount');
  if(countEl){
    var n = list ? list.length : 0;
    countEl.textContent = n + ' subject' + (n === 1 ? '' : 's');
  }

  if(!list || list.length === 0){
    var isArchFilter = ($('#statusSelect').val() === 'archived');
    var emptyMsg = isArchFilter
      ? '<p style="font-size:13px;margin:0 0 12px;color:#64748b;">No past or archived subjects found.</p><button type="button" class="btn-repo btn-repo-primary" onclick="$(\'#statusSelect\').val(\'all\'); loadSubjects();"><i class="fa fa-th-list"></i> View All Subjects</button>'
      : '<p style="font-size:13px;margin:0;color:#64748b;">No subjects match your search or filters.</p>';
    $('#subjectsContainer').html('<div class="an-empty" style="background:#fff;border-radius:14px;border:1px solid #e2e8f0;padding:40px 20px;"><i class="fa fa-inbox"></i>' + emptyMsg + '</div>');
    return;
  }

  var groups = {};
  list.forEach(function(s){
    var ay = (s.school_year || '').trim();
    if(!ay) ay = 'Unassigned School Year';
    if(!groups[ay]) groups[ay] = [];
    groups[ay].push(s);
  });

  var ayKeys = Object.keys(groups).sort(function(a, b){
    if(a === 'Unassigned School Year') return 1;
    if(b === 'Unassigned School Year') return -1;
    return b.localeCompare(a);
  });

  var html = '';
  ayKeys.forEach(function(ay){
    var items = groups[ay].slice().sort(function(a, b){
      var ya = parseInt(a.year_level, 10) || 0;
      var yb = parseInt(b.year_level, 10) || 0;
      if(yb !== ya) return yb - ya;
      return (a.class_name || '').localeCompare(b.class_name || '');
    });
    html += '<div class="repo-ay-block">' +
      '<div class="repo-ay-hdr">' +
        '<span class="repo-ay-badge"><i class="fa fa-calendar"></i> Academic Year ' + escapeHtml(ay) + '</span>' +
        '<span class="repo-ay-count">' + items.length + ' subject' + (items.length === 1 ? '' : 's') + '</span>' +
      '</div>';

    items.forEach(function(s){
      var isArch = s.is_archived == 1;
      var cardClass = 'class-row-card' + (isArch ? ' archived' : '');
      var statusPill = isArch
        ? '<span class="pill-status-arch"><i class="fa fa-history"></i> Past</span>'
        : '<span class="pill-status-active"><i class="fa fa-check-circle"></i> Active</span>';

      var title = escapeHtml(s.class_name || s.subject || 'Subject');
      var code = escapeHtml(s.class_code || s.subject || '—');
      var prog = escapeHtml(s.program_code || 'N/A');
      var yrSec = 'Year ' + escapeHtml(s.year_level || '—') + ' · Sec ' + escapeHtml(s.section || '—');
      var qz = parseInt(s.quiz_count || 0, 10);
      var subline = prog + ' · ' + yrSec + ' · ' + code;

      html += '<div class="' + cardClass + '">' +
        '<div class="crc-left">' +
          '<div class="crc-icon"><i class="fa fa-book"></i></div>' +
          '<div class="crc-info">' +
            '<h5 class="crc-title">' + title + '</h5>' +
            '<p class="crc-subline">' + subline + '</p>' +
            '<div class="crc-meta-row compact">' + statusPill + '</div>' +
          '</div>' +
        '</div>' +
        '<div class="crc-actions">' +
          '<button type="button" class="crc-btn open-btn" onclick="openSubjectDetails(' + s.id + ')"><i class="fa fa-folder-open"></i> Materials</button>' +
          '<button type="button" class="crc-btn record-btn" onclick="openSubjectQuizzes(' + s.id + ')"><i class="fa fa-question-circle"></i> Quizzes (' + qz + ')</button>' +
        '</div>' +
      '</div>';
    });

    html += '</div>';
  });

  $('#subjectsContainer').html(html);
}

function openSubjectDetails(classId){
  $('#sdModalTitle').html('<i class="fa fa-spinner fa-spin"></i> Loading Subject Details...');
  $('#sdModalBody').html('<div style="text-align:center;padding:24px;"><i class="fa fa-spinner fa-spin fa-2x"></i></div>');
  $('#subjectDetailModal').modal('show');

  $.get(REPOSITORY_HANDLER_URL, { action:'get_subject_details', class_id:classId }, function(r){
    if(!r.success){
      $('#sdModalBody').html('<p style="color:#ef4444;">'+escapeHtml(r.msg||'Failed to load subject details')+'</p>');
      return;
    }
    var c = r.class;
    $('#sdModalTitle').html('<i class="fa fa-book"></i> ' + escapeHtml(c.class_name || c.subject) + ' &mdash; Materials &amp; Content');

    var html = '<div style="margin-bottom:10px;padding:8px 10px;background:#f8fafc;border-radius:6px;font-size:11.5px;display:flex;justify-content:space-between;flex-wrap:wrap;gap:6px;">' +
               '  <div><strong>Instructor:</strong> '+(escapeHtml(c.teacher_first_name||''))+' '+(escapeHtml(c.teacher_last_name||''))+' ('+escapeHtml(c.teacher_code)+')</div>' +
               '  <div><strong>Program:</strong> '+(escapeHtml(c.program_code||'General'))+' | <strong>Year/Sec:</strong> '+(escapeHtml(c.year_level||'-'))+'/'+(escapeHtml(c.section||'-'))+'</div>' +
               '</div>';
    html += '<h5 style="font-size:12px;font-weight:700;color:#0f172a;margin:10px 0 6px;"><i class="fa fa-folder-open" style="color:#3b82f6;"></i> Learning Modules &amp; Materials ('+(r.modules ? r.modules.length : 0)+')</h5>';
    if(!r.modules || r.modules.length === 0){
      html += '<p style="font-size:11px;color:#94a3b8;font-style:italic;">No modules uploaded for this class.</p>';
    } else {
      html += '<div style="display:grid;grid-template-columns:1fr;gap:5px;margin-bottom:10px;">';
      r.modules.forEach(function(m){
        var topicTag = m.topic ? '<span style="background:#eff6ff;color:#1d4ed8;padding:1px 5px;border-radius:3px;font-size:9.5px;font-weight:600;margin-left:4px;"><i class="fa fa-tag"></i> '+escapeHtml(m.topic)+'</span>' : '';
        var fname = m.filename || m.file_name || '';
        var dlUrl  = CENLEARN_BASE_URL + '/system/shared/module_download.php?id='+encodeURIComponent(m.id);
        var ext    = fname.split('.').pop().toLowerCase();
        var canView = ['pdf','jpg','jpeg','png','gif','webp'].indexOf(ext) !== -1;
        var viewBtn = canView
          ? '<a href="'+dlUrl+'&view=1" target="_blank" class="btn-repo btn-repo-secondary" style="padding:3px 7px;font-size:10px;height:24px;flex:none;"><i class="fa fa-eye"></i> View</a>'
          : '';
        html += '<div style="padding:6px 10px;background:#fff;border:1px solid #e2e8f0;border-radius:6px;display:flex;align-items:center;justify-content:space-between;font-size:11.5px;">' +
                '  <div><strong>'+escapeHtml(m.title)+'</strong> '+topicTag+'<div style="font-size:10px;color:#64748b;">'+escapeHtml(m.original_name||fname||'')+'</div></div>' +
                '  <div style="display:flex;gap:4px;flex:none;">'+(viewBtn)+'<a href="'+dlUrl+'" class="btn-repo btn-repo-primary" style="padding:3px 7px;font-size:10px;height:24px;flex:none;"><i class="fa fa-download"></i> Download</a></div>' +
                '</div>';
      });
      html += '</div>';
    }

    $('#sdModalBody').html(html);
  }, 'json');
}

function openSubjectQuizzes(classId){
  $('#pqModalTitle').html('<i class="fa fa-spinner fa-spin"></i> Loading Subject Quizzes...');
  $('#pqModalBody').html('<div style="text-align:center;padding:24px;"><i class="fa fa-spinner fa-spin fa-2x"></i></div>');
  $('#pastQuizzesModal').modal('show');

  $.get(REPOSITORY_HANDLER_URL, { action:'get_subject_details', class_id:classId }, function(r){
    if(!r.success){
      $('#pqModalBody').html('<p style="color:#ef4444;">'+escapeHtml(r.msg||'Failed to load quizzes')+'</p>');
      return;
    }
    var c = r.class;
    $('#pqModalTitle').html('<i class="fa fa-question-circle"></i> ' + escapeHtml(c.class_name || c.subject) + ' &mdash; Past Quizzes');

    currentSubjectQuizzes = {};
    if(!r.quizzes || r.quizzes.length === 0){
      $('#pqModalBody').html('<div class="an-empty" style="padding:16px;"><i class="fa fa-question-circle"></i><p>No quizzes have been created under this subject yet.</p></div>');
      return;
    }

    var html = '<div style="display:grid;grid-template-columns:1fr;gap:6px;">';
    r.quizzes.forEach(function(q){
      currentSubjectQuizzes[q.id] = q;
      var termBadge = '<span style="background:#f1f5f9;color:#475569;padding:1px 6px;border-radius:99px;font-size:9px;font-weight:700;text-transform:uppercase;">'+escapeHtml(q.term||'Midterm')+'</span>';
      html += '<div style="padding:8px 12px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;">' +
              '  <div>' +
              '    <div style="font-size:12px;font-weight:700;color:#0f172a;">'+escapeHtml(q.title)+' '+termBadge+'</div>' +
              '    <div style="font-size:10.5px;color:#64748b;margin-top:1px;">' +
              '      <strong>'+parseInt(q.question_count||0)+'</strong> questions &bull; <strong>'+parseInt(q.total_points||0)+'</strong> total pts' +
              (q.time_limit ? ' &bull; ' + parseInt(q.time_limit) + ' mins' : '') +
              '    </div>' +
              '  </div>' +
              '  <div style="display:flex;align-items:center;gap:5px;">' +
              '    <button class="btn-repo btn-repo-secondary" onclick="previewQuizQuestions('+q.id+')" style="padding:3px 8px;font-size:10.5px;height:24px;"><i class="fa fa-eye"></i> Preview</button>' +
              '    <button class="btn-repo btn-repo-primary" onclick="openCloneModal('+q.id+')" style="padding:3px 8px;font-size:10.5px;height:24px;"><i class="fa fa-clone"></i> Clone</button>' +
              '  </div>' +
              '</div>';
    });
    html += '</div>';

    $('#pqModalBody').html(html);
  }, 'json');
}

function previewQuizQuestions(quizId){
  currentPreviewQuizId = quizId;
  $('#prevQuizTitle').html('<i class="fa fa-spinner fa-spin"></i> Loading Questions...');
  $('#prevQuizBody').html('<div style="text-align:center;padding:24px;"><i class="fa fa-spinner fa-spin fa-2x"></i></div>');
  $('#previewQuizModal').modal('show');

  $.get(REPOSITORY_HANDLER_URL, { action:'preview_quiz', quiz_id:quizId }, function(r){
    if(!r.success){
      $('#prevQuizBody').html('<p style="color:#ef4444;">'+escapeHtml(r.msg||'Failed to preview quiz')+'</p>');
      return;
    }
    var qz = r.quiz;
    $('#prevQuizTitle').html('<i class="fa fa-eye"></i> ' + escapeHtml(qz.title));
    $('#prevQuizMeta').text('Created by ' + (qz.teacher_first_name||'') + ' ' + (qz.teacher_last_name||'') + ' for ' + (qz.class_name||qz.subject||''));
    $('#prevQuizFooterInfo').text((r.questions ? r.questions.length : 0) + ' questions in question bank');

    $('#btnCloneFromPreview').off('click').on('click', function(){
      $('#previewQuizModal').modal('hide');
      openCloneModal(qz.id, qz.title);
    });

    if(!r.questions || r.questions.length === 0){
      $('#prevQuizBody').html('<div class="an-empty" style="padding:16px;"><i class="fa fa-inbox"></i><p>No questions found in this quiz.</p></div>');
      return;
    }

    var html = '';
    r.questions.forEach(function(q, i){
      var topicBadge = q.topic ? '<span style="background:#eff6ff;color:#1d4ed8;padding:1px 5px;border-radius:3px;font-size:9.5px;font-weight:600;margin-left:4px;"><i class="fa fa-tag"></i> '+escapeHtml(q.topic)+'</span>' : '';
      var typeLbl = q.question_type ? q.question_type.replace('_',' ') : 'multiple choice';

      html += '<div class="q-item">' +
              '  <div class="q-item-hdr">' +
              '    <span>Q' + (i+1) + ' &bull; ' + escapeHtml(typeLbl.toUpperCase()) + ' ' + topicBadge + '</span>' +
              '    <span>' + (q.points || 1) + ' pt' + ((q.points!=1)?'s':'') + '</span>' +
              '  </div>' +
              '  <div class="q-text">' + escapeHtml(q.question_text) + '</div>';

      if(q.options && q.options.length > 0){
        html += '<div style="margin-top:3px;">';
        q.options.forEach(function(opt){
          var isCorrect = (String(opt).trim().toLowerCase() === String(q.correct_answer).trim().toLowerCase());
          var cls = isCorrect ? 'q-opt correct' : 'q-opt';
          var check = isCorrect ? '<i class="fa fa-check-circle" style="color:#166534;margin-right:3px;"></i>' : '';
          html += '<div class="'+cls+'">'+check+escapeHtml(opt)+'</div>';
        });
        html += '</div>';
      } else if(q.correct_answer) {
        html += '<div style="font-size:10.5px;margin-top:3px;color:#166534;font-weight:700;"><i class="fa fa-check"></i> Correct Answer: ' + escapeHtml(q.correct_answer) + '</div>';
      }

      html += '</div>';
    });

    $('#prevQuizBody').html(html);
  }, 'json');
}

function openCloneModal(quizId, quizTitle){
  if(!quizTitle && currentSubjectQuizzes[quizId]){
    quizTitle = currentSubjectQuizzes[quizId].title;
  }
  quizTitle = quizTitle || 'Quiz #' + quizId;
  $('#clone_source_quiz_id').val(quizId);
  $('#clone_orig_title').text(quizTitle);
  $('#clone_new_title').val(quizTitle + ' (Imported)');
  $('#cloneAlert').hide();
  $('#cloneQuizModal').modal('show');
}

function submitCloneQuiz(){
  var srcId   = $('#clone_source_quiz_id').val();
  var trgId   = $('#clone_target_class').val();
  var title   = $('#clone_new_title').val().trim();

  if(!trgId){
    $('#cloneAlert').attr('class','alert alert-danger').text('Please select a destination class from your active classes.').show();
    return;
  }

  $('#btnSubmitClone').prop('disabled', true).html('<i class="fa fa-spinner fa-spin"></i> Cloning...');

  $.post(REPOSITORY_HANDLER_URL, {
    action: 'clone_quiz',
    source_quiz_id: srcId,
    target_class_id: trgId,
    title: title
  }, function(res){
    $('#btnSubmitClone').prop('disabled', false).html('<i class="fa fa-check"></i> Clone Quiz');
    if(res.success){
      $('#cloneAlert').attr('class','alert alert-success').html('<i class="fa fa-check-circle"></i> ' + escapeHtml(res.msg)).show();
      setTimeout(function(){
        $('#cloneQuizModal').modal('hide');
      }, 1800);
    } else {
      $('#cloneAlert').attr('class','alert alert-danger').text(res.msg || 'Failed to clone quiz.').show();
    }
  }, 'json');
}

function escapeHtml(text) {
  if(text === null || text === undefined) return '';
  var map = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' };
  return String(text).replace(/[&<>"']/g, function(m) { return map[m]; });
}
</script>
</body>
</html>
