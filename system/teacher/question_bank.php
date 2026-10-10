<?php
/**
 * CenLearn LMS — AI Question Bank
 * ========================================================
 * AI-powered Question Bank for teachers:
 * - Stores past questions organized by subject and quiz/test
 * - Classifies questions as Easy, Medium, or Hard based on student performance
 * - Displays question performance, miss rates, and commonly missed questions
 * - Generates comprehensive AI Assessment Summaries based on student results
 * - Allows teachers to select and reuse questions into existing or new quizzes
 */

include '../includes/session.php';
include '../includes/conn.php';
include '../includes/programs.php';

if (!in_array(strtoupper($user['user_group'] ?? ''), ['TEACHER', 'ADMIN'])) {
    header('Location: ' . cenlearn_base_url() . '/');
    exit;
}

$teacherCode = $conn->real_escape_string($user['user_code'] ?? '');
$initials    = $user['initials'] ?? 'TC';
$displayName = $user['display_name'] ?? 'Teacher';
$isDeptHead  = (strtoupper($user['user_group'] ?? '') === 'ADMIN');
$myDept      = $user['department'] ?? '';

// Pre-load classes for initial server-rendered select
$teacherClasses = [];
$cCond = $isDeptHead ? "1=1" : "(c.teacher_code = '$teacherCode' OR c.teacher_code IS NULL OR c.teacher_code = '')";
$cQ = $conn->query("
    SELECT c.id, c.class_name, c.subject, c.class_code, c.program_code, c.year_level, c.section, c.school_year
    FROM classes c
    WHERE $cCond AND (c.is_subject_only = 0 OR c.is_subject_only IS NULL)
    ORDER BY c.school_year DESC, c.class_name ASC
");
if ($cQ) {
    while ($r = $cQ->fetch_assoc()) {
        $teacherClasses[] = $r;
    }
}

// Pre-load quizzes for initial server-rendered select
$teacherQuizzes = [];
$qCond = $isDeptHead ? "1=1" : "(q.teacher_code = '$teacherCode' OR q.teacher_code IS NULL OR q.teacher_code = '')";
$qQ = $conn->query("
    SELECT q.id, q.title, q.class_id, q.term, q.is_active, c.class_name, c.subject
    FROM quizzes q
    LEFT JOIN classes c ON q.class_id = c.id
    WHERE $qCond
    ORDER BY q.id DESC
");
if ($qQ) {
    while ($rq = $qQ->fetch_assoc()) {
        $teacherQuizzes[] = $rq;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>CenLearn — AI Question Bank</title>
  <link rel="stylesheet" href="bower_components/bootstrap/dist/css/bootstrap.min.css">
  <link rel="stylesheet" href="bower_components/font-awesome/css/font-awesome.min.css">
  <link rel="stylesheet" href="dist/css/cenlearn.css">
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="dist/css/cenlearn-teacher-ui.css?v=2.8">
  <style>
    *, *::before, *::after { box-sizing: border-box; }
    body { font-family: 'Inter', sans-serif; background: #f0f4f8; margin: 0; color: #1e293b; -webkit-font-smoothing: antialiased; }

    /* Erase dark backdrop for modals */
    .modal-backdrop, .modal-backdrop.in, .modal-backdrop.fade.in {
      display: none !important;
      opacity: 0 !important;
      visibility: hidden !important;
      background: transparent !important;
      pointer-events: none !important;
    }
    .modal { background: transparent !important; }

    /* Sidebar */
    .td-sidebar { position: fixed; top: 0; left: 0; width: 240px; height: 100vh; background: linear-gradient(180deg, #0a1f0f 0%, #0d3320 55%, #065f46 100%); display: flex; flex-direction: column; z-index: 200; transition: transform .25s cubic-bezier(.4,0,.2,1); transform: translateX(-240px); }
    .td-sidebar.open { transform: translateX(0); }
    @media(min-width: 901px) { .td-sidebar { transform: translateX(0); } }
    .sb-brand { padding: 14px 16px 12px; border-bottom: 1px solid rgba(255,255,255,.08); }
    .sb-logo { width: 30px; height: 30px; border-radius: 7px; background: linear-gradient(135deg, #10b981, #059669); display: inline-flex; align-items: center; justify-content: center; margin-bottom: 4px; box-shadow: 0 2px 8px rgba(16,185,129,.35); }
    .sb-logo i { color: #fff; font-size: 13px; }
    .sb-brand h2 { color: #fff; font-size: 15px; font-weight: 800; margin: 0; }
    .sb-brand h2 span { color: #34d399; }
    .sb-brand p { color: rgba(255,255,255,.35); font-size: 9px; margin: 1px 0 0; }
    .sb-nav { flex: 1; padding: 8px 0; overflow-y: auto; }
    .sb-section { padding: 6px 16px 3px; font-size: 8.5px; font-weight: 700; color: rgba(255,255,255,.25); letter-spacing: 1.3px; text-transform: uppercase; }
    .sb-nav ul { list-style: none; margin: 0; padding: 0; }
    .sb-nav li a { display: flex; align-items: center; gap: 9px; padding: 8px 16px; color: rgba(255,255,255,.6); text-decoration: none; font-size: 12px; font-weight: 500; transition: all .18s; border-left: 3px solid transparent; }
    .sb-nav li a:hover { background: rgba(255,255,255,.07); color: #fff; }
    .sb-nav li.active a { background: rgba(52,211,153,.12); color: #fff; border-left-color: #34d399; }
    .sb-nav li a i { width: 16px; text-align: center; font-size: 13px; }
    .sb-footer { padding: 10px 16px; border-top: 1px solid rgba(255,255,255,.07); }
    .sb-user { display: flex; align-items: center; gap: 8px; margin-bottom: 6px; }
    .sb-av { width: 28px; height: 28px; border-radius: 7px; background: linear-gradient(135deg, #10b981, #059669); display: flex; align-items: center; justify-content: center; font-size: 11px; font-weight: 800; color: #fff; flex-shrink: 0; }
    .sb-meta strong { display: block; color: #fff; font-size: 11px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 140px; }
    .sb-meta span { color: rgba(255,255,255,.4); font-size: 9px; }
    .sb-out { display: flex; align-items: center; justify-content: center; gap: 5px; padding: 6px; width: 100%; background: rgba(255,255,255,.07); color: rgba(255,255,255,.6); border: 1px solid rgba(255,255,255,.1); border-radius: 6px; font-size: 11px; font-weight: 500; text-decoration: none; transition: background .2s; }
    .sb-out:hover { background: rgba(255,255,255,.13); color: #fff; }

    /* Main Layout */
    .t-main { margin-left: 0; min-height: 100vh; display: flex; flex-direction: column; }
    @media(min-width: 901px) { .t-main { margin-left: 240px; } }
    .t-topbar { background: #fff; padding: 0 28px; height: 62px; display: flex; align-items: center; justify-content: space-between; border-bottom: 1px solid #e2e8f0; position: sticky; top: 0; z-index: 50; box-shadow: 0 1px 4px rgba(0,0,0,.04); gap: 12px; flex-wrap: wrap; }
    .t-topbar h3 { font-size: 16px; font-weight: 700; color: #0f172a; margin: 0; }
    .t-topbar p { font-size: 12px; color: #64748b; margin: 0; }
    .t-content { padding: 22px 28px 60px; flex: 1; max-width: 1380px; margin: 0 auto; width: 100%; box-sizing: border-box; }

    /* Top Stats Grid */
    .qb-stats-grid { display: grid; grid-template-columns: repeat(5, 1fr); gap: 12px; margin-bottom: 20px; }
    .qb-stat-card { background: #fff; border: 1.5px solid #e2e8f0; border-radius: 12px; padding: 14px 16px; display: flex; align-items: center; gap: 12px; box-shadow: 0 2px 6px rgba(0,0,0,.02); transition: all .18s; }
    .qb-stat-card:hover { transform: translateY(-2px); box-shadow: 0 6px 14px rgba(0,0,0,.04); }
    .qb-stat-icon { width: 40px; height: 40px; border-radius: 10px; display: flex; align-items: center; justify-content: center; font-size: 17px; flex-shrink: 0; }
    .qb-stat-info { min-width: 0; flex: 1; }
    .qb-stat-info span { display: block; font-size: 11px; font-weight: 600; color: #64748b; margin-bottom: 2px; }
    .qb-stat-info strong { display: block; font-size: 19px; font-weight: 800; line-height: 1.1; }

    /* AI Hero Banner */
    .qb-hero-banner {
      background: linear-gradient(135deg, #064e3b 0%, #065f46 55%, #047857 100%);
      color: #fff;
      border-radius: 14px;
      padding: 18px 24px;
      margin-bottom: 20px;
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 16px;
      flex-wrap: wrap;
      box-shadow: 0 6px 20px rgba(6,78,59,.16);
    }
    .qb-hero-left h4 { margin: 0 0 5px; font-size: 17px; font-weight: 800; display: flex; align-items: center; gap: 8px; color: #fff; }
    .qb-hero-left p { margin: 0; font-size: 12px; opacity: .88; max-width: 680px; line-height: 1.4; }
    .qb-hero-actions { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
    .btn-hero-ai { background: #fff; color: #047857; font-size: 12.5px; font-weight: 800; padding: 9px 18px; border-radius: 10px; border: none; cursor: pointer; display: inline-flex; align-items: center; gap: 7px; transition: all .18s; box-shadow: 0 2px 8px rgba(0,0,0,.08); text-decoration: none; }
    .btn-hero-ai:hover { background: #f0fdf4; color: #064e3b; transform: translateY(-1px); }

    /* Filters Toolbar */
    .qb-toolbar-card {
      background: #fff;
      border: 1.5px solid #e2e8f0;
      border-radius: 14px;
      padding: 16px 20px;
      margin-bottom: 20px;
      box-shadow: 0 2px 8px rgba(15,23,42,.02);
    }
    .qb-filter-row { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; margin-bottom: 12px; }
    .qb-search-wrap { position: relative; flex: 1; min-width: 240px; }
    .qb-search-input { width: 100%; padding: 9px 14px 9px 36px; border: 1.5px solid #e2e8f0; border-radius: 10px; font-size: 12.5px; outline: none; background: #fff; transition: border-color .15s; font-family: 'Inter', sans-serif; }
    .qb-search-input:focus { border-color: #10b981; box-shadow: 0 0 0 3px rgba(16,185,129,.12); }
    .qb-search-wrap i { position: absolute; left: 12px; top: 50%; transform: translateY(-50%); color: #94a3b8; font-size: 13px; }
    .qb-select-sm { padding: 8px 12px; border: 1.5px solid #e2e8f0; border-radius: 10px; font-size: 12px; color: #1e293b; background: #fff; outline: none; cursor: pointer; font-family: 'Inter', sans-serif; min-height: 38px; }
    .qb-select-sm:focus { border-color: #10b981; }

    /* Tabs Bar */
    .qb-nav-tabs-wrap { display: flex; align-items: center; justify-content: space-between; border-top: 1px solid #f1f5f9; padding-top: 12px; flex-wrap: wrap; gap: 10px; }
    .qb-view-pills { display: inline-flex; background: #f1f5f9; padding: 3px; border-radius: 10px; gap: 3px; }
    .qb-pill-btn { border: none; background: transparent; padding: 7px 15px; font-size: 12px; font-weight: 700; color: #64748b; border-radius: 8px; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; transition: all .15s; outline: none; }
    .qb-pill-btn:hover { color: #0f172a; }
    .qb-pill-btn.active { background: #fff; color: #0f172a; box-shadow: 0 1px 4px rgba(0,0,0,.08); }
    .qb-pill-badge { font-size: 10px; padding: 1px 6px; border-radius: 99px; background: #e2e8f0; color: #334155; }
    .qb-pill-btn.active .qb-pill-badge { background: #ecfdf5; color: #065f46; }

    /* Selection Sticky Bar */
    .qb-selection-bar {
      position: sticky;
      top: 72px;
      z-index: 40;
      background: #0f172a;
      color: #fff;
      border-radius: 12px;
      padding: 10px 18px;
      margin-bottom: 16px;
      display: none;
      align-items: center;
      justify-content: space-between;
      gap: 12px;
      box-shadow: 0 10px 25px -5px rgba(15,23,42,.3);
      animation: fadeInDown .2s ease;
    }
    @keyframes fadeInDown {
      from { opacity: 0; transform: translateY(-8px); }
      to { opacity: 1; transform: translateY(0); }
    }
    .btn-reuse-action { background: linear-gradient(135deg, #10b981, #059669); color: #fff; border: none; padding: 7px 16px; border-radius: 8px; font-size: 12px; font-weight: 700; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; transition: all .15s; }
    .btn-reuse-action:hover { background: #059669; transform: translateY(-1px); }

    /* Question Cards */
    .qb-question-card {
      background: #fff;
      border: 1.5px solid #e2e8f0;
      border-radius: 14px;
      padding: 16px 20px;
      margin-bottom: 12px;
      box-shadow: 0 1px 4px rgba(15,23,42,.02);
      transition: all .18s;
      position: relative;
    }
    .qb-question-card:hover { transform: translateY(-2px); border-color: #cbd5e1; box-shadow: 0 6px 18px rgba(15,23,42,.05); }
    .qb-question-card.missed-alert { border-left: 4px solid #ef4444; }
    .qb-question-card.selected-card { border-color: #10b981; background: #fafffc; box-shadow: 0 4px 14px rgba(16,185,129,.12); }

    .qbc-header { display: flex; align-items: flex-start; justify-content: space-between; gap: 12px; margin-bottom: 10px; }
    .qbc-hdr-left { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
    .qbc-checkbox { width: 17px; height: 17px; cursor: pointer; accent-color: #059669; }

    /* Difficulty Badges */
    .qbc-diff-badge {
      font-size: 11px;
      font-weight: 800;
      padding: 3px 10px;
      border-radius: 7px;
      display: inline-flex;
      align-items: center;
      gap: 5px;
      letter-spacing: .3px;
      text-transform: uppercase;
    }
    .diff-easy { background: #ecfdf5; color: #047857; border: 1.5px solid #a7f3d0; }
    .diff-medium { background: #fffbeb; color: #b45309; border: 1.5px solid #fde68a; }
    .diff-hard { background: #fef2f2; color: #b91c1c; border: 1.5px solid #fecaca; }

    .qbc-type-pill { background: #f1f5f9; color: #475569; font-size: 10.5px; font-weight: 700; padding: 3px 8px; border-radius: 6px; text-transform: uppercase; letter-spacing: .4px; }
    .qbc-pts-pill { background: #eff6ff; color: #1d4ed8; font-size: 10.5px; font-weight: 700; padding: 3px 8px; border-radius: 6px; border: 1px solid #dbeafe; }
    .qbc-missed-pill { background: #fef2f2; color: #dc2626; border: 1px solid #fecaca; font-size: 10.5px; font-weight: 800; padding: 3px 9px; border-radius: 6px; display: inline-flex; align-items: center; gap: 4px; }

    .qbc-text { font-size: 14px; font-weight: 700; color: #0f172a; line-height: 1.4; margin: 0 0 10px; }

    /* Performance Progress Mini-bar */
    .qbc-perf-box {
      background: #f8fafc;
      border: 1px solid #e2e8f0;
      border-radius: 10px;
      padding: 10px 14px;
      margin-bottom: 12px;
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 14px;
      flex-wrap: wrap;
    }
    .qbc-perf-metrics { display: flex; align-items: center; gap: 14px; flex-wrap: wrap; font-size: 11.5px; font-weight: 600; color: #475569; }
    .qbc-perf-bar-wrap { width: 140px; height: 7px; background: #e2e8f0; border-radius: 99px; overflow: hidden; display: flex; }
    .qbc-perf-bar-fill { height: 100%; border-radius: 99px; }

    /* Common Errors & AI Diagnostics */
    .qbc-diagnostic-box {
      background: #fff8f8;
      border: 1px solid #fecaca;
      border-radius: 8px;
      padding: 8px 12px;
      font-size: 11.5px;
      color: #991b1b;
      margin-bottom: 10px;
      display: flex;
      align-items: flex-start;
      gap: 8px;
    }
    .qbc-diagnostic-box i { color: #dc2626; font-size: 13px; margin-top: 2px; }

    /* Options Drawer */
    .qbc-options-list { margin: 8px 0 12px; display: grid; grid-template-columns: 1fr; gap: 5px; }
    .qbc-opt-item { font-size: 12px; padding: 6px 10px; border-radius: 6px; background: #fff; border: 1px solid #e2e8f0; color: #334155; display: flex; align-items: center; justify-content: space-between; }
    .qbc-opt-item.is-correct { background: #ecfdf5; border-color: #86efac; color: #166534; font-weight: 700; }

    /* Card Footer Meta & Actions */
    .qbc-footer { display: flex; align-items: center; justify-content: space-between; padding-top: 10px; border-top: 1px solid #f1f5f9; gap: 10px; flex-wrap: wrap; }
    .qbc-footer-meta { font-size: 11px; color: #64748b; font-weight: 600; display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
    .qbc-footer-meta .tag-quiz { background: #f1f5f9; padding: 2px 7px; border-radius: 5px; color: #334155; }
    .qbc-footer-meta .tag-class { background: #ecfdf5; color: #047857; padding: 2px 7px; border-radius: 5px; border: 1px solid #a7f3d0; font-weight: 700; }
    .qbc-footer-actions { display: flex; align-items: center; gap: 6px; }
    .btn-qbc-reuse { background: #047857; color: #fff; font-size: 11.5px; font-weight: 700; padding: 6px 12px; border-radius: 7px; border: none; cursor: pointer; display: inline-flex; align-items: center; gap: 5px; transition: all .15s; }
    .btn-qbc-reuse:hover { background: #065f46; color: #fff; }

    /* AI Assessment Summary View */
    .ai-summary-card { background: #fff; border: 1.5px solid #e2e8f0; border-radius: 16px; padding: 24px; box-shadow: 0 4px 16px rgba(15,23,42,.03); margin-bottom: 24px; }
    .ai-summary-header { display: flex; align-items: center; justify-content: space-between; margin-bottom: 20px; padding-bottom: 14px; border-bottom: 1.5px solid #f1f5f9; flex-wrap: wrap; gap: 12px; }
    .ai-summary-header h4 { margin: 0; font-size: 18px; font-weight: 800; color: #0f172a; display: flex; align-items: center; gap: 8px; }
    .ai-rec-box { background: #f8fafc; border: 1.5px solid #e2e8f0; border-radius: 12px; padding: 14px 16px; margin-bottom: 10px; display: flex; align-items: flex-start; gap: 12px; }
    .ai-rec-icon { width: 34px; height: 34px; border-radius: 8px; display: flex; align-items: center; justify-content: center; font-size: 14px; flex-shrink: 0; }

    /* Empty state */
    .an-empty { text-align: center; padding: 48px 18px; color: #94a3b8; background: #fff; border-radius: 14px; border: 1.5px dashed #cbd5e1; }
    .an-empty i { font-size: 36px; opacity: .4; display: block; margin-bottom: 10px; }

    @media(max-width: 1100px) {
      .qb-stats-grid { grid-template-columns: repeat(3, 1fr); }
    }
    @media(max-width: 680px) {
      .qb-stats-grid { grid-template-columns: 1fr; }
      .t-content { padding: 16px 12px 50px; }
      .qb-filter-row { flex-direction: column; align-items: stretch; }
      .qb-search-wrap { width: 100%; }
    }
  </style>
</head>
<body class="tch-ui">
<div class="cl-sidebar-overlay" id="sidebarOverlay" onclick="closeSidebar()"></div>

<!-- ══════════════ TEACHER SIDEBAR ══════════════ -->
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
      <li class="active"><a href="question_bank"><i class="fa fa-cubes"></i> Question Bank</a></li>
      <li><a href="assignments"><i class="fa fa-database"></i> Assignments</a></li>
      <li><a href="attendance"><i class="fa fa-calendar-check-o"></i> Attendance</a></li>
      <li><a href="class_record"><i class="fa fa-table"></i> Class Record</a></li>
      <li><a href="subject_repository"><i class="fa fa-archive"></i> Subject Repository</a></li>
      <li><a href="meeting_room"><i class="fa fa-video-camera"></i> Meeting Room</a></li>
    </ul>
    <?php if($isDeptHead): ?>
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
        <span><?php echo $isDeptHead ? ('Dept Head (' . htmlspecialchars($myDept) . ')') : 'Teacher'; ?></span>
      </div>
    </div>
    <a href="logout" class="sb-out" title="Sign Out"><i class="fa fa-sign-out"></i></a>
  </div>
</aside>

<!-- ══════════════ MAIN CONTENT ══════════════ -->
<div class="t-main">
  <header class="t-topbar">
    <div style="display:flex;align-items:center;gap:12px;min-width:0;">
      <button class="cl-hamburger" onclick="openSidebar()" aria-label="Menu"><i class="fa fa-bars"></i></button>
      <div style="min-width:0;">
        <h3 id="qbPageTitle">AI Question Bank</h3>
        <p id="qbPageSubtitle">Store, classify, analyze, and reuse past questions by subject and quiz</p>
      </div>
    </div>
    <div style="display:flex;align-items:center;gap:8px;">
      <button type="button" class="btn-hero-ai" onclick="openInsertQuestionModal()" style="background:linear-gradient(135deg,#059669,#10b981);color:#fff;border:none;box-shadow:0 2px 6px rgba(5,150,105,0.3);">
        <i class="fa fa-plus-circle"></i> Insert Question
      </button>
      <button type="button" class="btn-hero-ai" onclick="openAiSummaryTab()">
        <i class="fa fa-magic"></i> AI Assessment Summary
      </button>
      <button type="button" class="btn-repo btn-repo-secondary" onclick="loadQuestionBankData()" style="padding:7px 12px;border-radius:9px;font-size:12px;font-weight:700;border:1px solid #cbd5e1;background:#fff;cursor:pointer;">
        <i class="fa fa-refresh"></i> Refresh
      </button>
    </div>
  </header>

  <div class="t-content">

    <!-- AI Hero Banner -->
    <div class="qb-hero-banner">
      <div class="qb-hero-left">
        <h4><i class="fa fa-lightbulb-o"></i> Intelligent Question Repository &amp; Diagnostics</h4>
        <p>Past questions are automatically cataloged across subjects and classified as <strong>Easy</strong>, <strong>Medium</strong>, or <strong>Hard</strong> based on student performance. Identify commonly missed questions and seamlessly reuse them for new assessments.</p>
      </div>
      <div class="qb-hero-actions">
        <button type="button" class="btn-hero-ai" onclick="openInsertQuestionModal()" style="background:#fff;color:#065f46;border:1px solid #a7f3d0;box-shadow:0 2px 6px rgba(0,0,0,0.06);">
          <i class="fa fa-plus-circle text-emerald-600"></i> Insert Question to Subject
        </button>
        <button type="button" class="btn-hero-ai" onclick="openReuseModalBatch()">
          <i class="fa fa-clone"></i> Reuse Selected (<span id="bannerSelectedCount">0</span>)
        </button>
      </div>
    </div>

    <!-- 5 Top Stats Cards -->
    <div class="qb-stats-grid">
      <div class="qb-stat-card">
        <div class="qb-stat-icon" style="background:#f1f5f9;color:#0f172a;"><i class="fa fa-database"></i></div>
        <div class="qb-stat-info">
          <span>Total Questions</span>
          <strong id="statTotalQ">0</strong>
        </div>
      </div>
      <div class="qb-stat-card">
        <div class="qb-stat-icon" style="background:#ecfdf5;color:#059669;"><i class="fa fa-smile-o"></i></div>
        <div class="qb-stat-info">
          <span>Easy (&ge;72% Acc.)</span>
          <strong id="statEasyQ" style="color:#059669;">0</strong>
        </div>
      </div>
      <div class="qb-stat-card">
        <div class="qb-stat-icon" style="background:#fffbeb;color:#d97706;"><i class="fa fa-meh-o"></i></div>
        <div class="qb-stat-info">
          <span>Medium (42–71%)</span>
          <strong id="statMediumQ" style="color:#d97706;">0</strong>
        </div>
      </div>
      <div class="qb-stat-card">
        <div class="qb-stat-icon" style="background:#fef2f2;color:#dc2626;"><i class="fa fa-frown-o"></i></div>
        <div class="qb-stat-info">
          <span>Hard (&lt;42% Acc.)</span>
          <strong id="statHardQ" style="color:#dc2626;">0</strong>
        </div>
      </div>
      <div class="qb-stat-card">
        <div class="qb-stat-icon" style="background:#fff1f2;color:#e11d48;"><i class="fa fa-exclamation-circle"></i></div>
        <div class="qb-stat-info">
          <span>Commonly Missed</span>
          <strong id="statMissedQ" style="color:#e11d48;">0</strong>
        </div>
      </div>
    </div>

    <!-- Filters & Live Search Toolbar -->
    <div class="qb-toolbar-card">
      <div class="qb-filter-row">
        <!-- Search -->
        <div class="qb-search-wrap">
          <i class="fa fa-search"></i>
          <input type="text" id="qbSearchInput" class="qb-search-input" placeholder="Search by question text, topic, quiz title, or correct answer..." onkeyup="handleFilterChange()">
        </div>

        <!-- Subject / Class Filter -->
        <select id="qbClassFilter" class="qb-select-sm" onchange="handleClassFilterChange()">
          <option value="0">All Subjects &amp; Classes</option>
          <?php foreach ($teacherClasses as $c): ?>
            <option value="<?php echo $c['id']; ?>">
              <?php echo htmlspecialchars(($c['class_name'] ?: $c['subject']) . ' (' . ($c['program_code'] ?: 'GEN') . ' Yr ' . ($c['year_level'] ?: '1') . ' Sec ' . ($c['section'] ?: 'A') . ')'); ?>
            </option>
          <?php endforeach; ?>
        </select>

        <!-- Quiz / Test Filter -->
        <select id="qbQuizFilter" class="qb-select-sm" onchange="handleFilterChange()">
          <option value="0">All Quizzes / Tests</option>
          <?php foreach ($teacherQuizzes as $q): ?>
            <option value="<?php echo $q['id']; ?>" data-class="<?php echo $q['class_id']; ?>">
              <?php echo htmlspecialchars($q['title'] . ' [' . ($q['term'] ?: 'Midterm') . ']'); ?>
            </option>
          <?php endforeach; ?>
        </select>

        <!-- Difficulty Filter -->
        <select id="qbDiffFilter" class="qb-select-sm" onchange="handleFilterChange()">
          <option value="all">All Difficulties</option>
          <option value="easy">Easy Only</option>
          <option value="medium">Medium Only</option>
          <option value="hard">Hard Only</option>
        </select>

        <!-- Question Type Filter -->
        <select id="qbTypeFilter" class="qb-select-sm" onchange="handleFilterChange()">
          <option value="all">All Types</option>
          <option value="multiple_choice">Multiple Choice</option>
          <option value="true_false">True / False</option>
          <option value="identification">Identification</option>
          <option value="essay">Essay / Rubric</option>
          <option value="matching">Matching Pairs</option>
        </select>
      </div>

      <!-- View Tabs: All, Commonly Missed, AI Assessment Summary -->
      <div class="qb-nav-tabs-wrap">
        <div class="qb-view-pills">
          <button type="button" class="qb-pill-btn active" id="tabBtnAll" onclick="switchMainTab('all')">
            <i class="fa fa-list-alt"></i> All Questions <span class="qb-pill-badge" id="tabBadgeAll">0</span>
          </button>
          <button type="button" class="qb-pill-btn" id="tabBtnMissed" onclick="switchMainTab('missed')">
            <i class="fa fa-exclamation-triangle" style="color:#ef4444;"></i> Commonly Missed <span class="qb-pill-badge" id="tabBadgeMissed">0</span>
          </button>
          <button type="button" class="qb-pill-btn" id="tabBtnSummary" onclick="switchMainTab('summary')">
            <i class="fa fa-magic" style="color:#10b981;"></i> AI Assessment Summary
          </button>
        </div>

        <div style="display:flex;align-items:center;gap:10px;">
          <button type="button" class="btn-repo btn-repo-primary" onclick="openInsertQuestionModal()" style="font-size:11.5px;padding:6px 14px;border-radius:8px;background:#059669;color:#fff;border:none;cursor:pointer;font-weight:700;">
            <i class="fa fa-plus-circle"></i> Insert Question
          </button>
          <button type="button" class="btn-repo btn-repo-secondary" onclick="toggleSelectAll()" style="font-size:11.5px;padding:6px 12px;border-radius:8px;border:1px solid #cbd5e1;background:#fff;cursor:pointer;">
            <i class="fa fa-check-square-o"></i> <span id="selectAllBtnText">Select All</span>
          </button>
        </div>
      </div>
    </div>

    <!-- Floating Selection Action Bar -->
    <div class="qb-selection-bar" id="qbSelectionBar">
      <div style="display:flex;align-items:center;gap:10px;">
        <i class="fa fa-check-circle text-emerald-400" style="font-size:16px;"></i>
        <span style="font-weight:700;font-size:13px;"><span id="selectedCountText">0</span> question(s) selected</span>
      </div>
      <div style="display:flex;align-items:center;gap:8px;">
        <button type="button" class="btn-reuse-action" onclick="openReuseModalBatch()">
          <i class="fa fa-clone"></i> Reuse Selected into Quiz
        </button>
        <button type="button" class="btn-repo btn-repo-secondary" onclick="clearSelectedQuestions()" style="padding:6px 12px;border-radius:7px;font-size:11.5px;color:#fff;background:rgba(255,255,255,.15);border:none;cursor:pointer;">
          Clear
        </button>
      </div>
    </div>

    <!-- ══════════════ TAB 1 & 2: QUESTIONS LIST CONTAINER ══════════════ -->
    <div id="questionsContainerView">
      <div id="questionsList">
        <div style="text-align:center;padding:50px;color:#94a3b8;">
          <i class="fa fa-spinner fa-spin fa-2x"></i>
          <p style="margin-top:10px;font-size:13px;">Analyzing and retrieving question bank...</p>
        </div>
      </div>
    </div>

    <!-- ══════════════ TAB 3: AI ASSESSMENT SUMMARY VIEW ══════════════ -->
    <div id="aiSummaryView" style="display:none;">
      <div class="ai-summary-card">
        <div class="ai-summary-header">
          <div>
            <h4><i class="fa fa-magic text-emerald-600"></i> AI Assessment Diagnostic Summary</h4>
            <p style="font-size:12px;color:#64748b;margin:3px 0 0;">Synthesized pedagogical analysis based on historical student attempts, error patterns, and cognitive breakdown.</p>
          </div>
          <button type="button" class="btn-hero-ai" onclick="loadAiAssessmentSummary()">
            <i class="fa fa-refresh"></i> Re-Analyze Results
          </button>
        </div>

        <div id="aiSummaryBody">
          <div style="text-align:center;padding:40px;color:#94a3b8;">
            <i class="fa fa-spinner fa-spin fa-2x"></i>
            <p style="margin-top:10px;font-size:13px;">Generating AI Assessment Diagnostic...</p>
          </div>
        </div>
      </div>
    </div>

  </div>
  <footer class="repo-footer" style="text-align:center;padding:14px;font-size:11px;color:#94a3b8;border-top:1px solid #e2e8f0;background:#fff;margin-top:auto;">
    CenLearn LMS &bull; AI-Powered Question Bank &amp; Adaptive Assessment Suite
  </footer>
</div>

<!-- ══════════════ MODAL: REUSE QUESTION(S) ══════════════ -->
<div class="modal fade" id="reuseModal" tabindex="-1" data-backdrop="false">
  <div class="modal-dialog">
    <div class="modal-content" style="border:none;border-radius:14px;overflow:hidden;box-shadow:0 20px 40px -10px rgba(0,0,0,0.25);">
      <div style="padding:12px 18px;background:linear-gradient(135deg,#064e3b,#059669);display:flex;align-items:center;justify-content:space-between;color:#fff;">
        <h4 style="font-size:14px;font-weight:700;margin:0;color:#fff;"><i class="fa fa-clone"></i> Reuse Selected Questions</h4>
        <button type="button" class="close" data-dismiss="modal" style="color:#fff;opacity:.8;">&times;</button>
      </div>
      <div class="modal-body" style="padding:18px;">
        <div style="background:#f0fdf4;border:1px solid #a7f3d0;border-radius:9px;padding:10px 14px;margin-bottom:14px;font-size:12px;color:#065f46;">
          <i class="fa fa-check-circle text-emerald-600"></i> <strong id="reuseModalQuestionCount">0 questions</strong> selected for import.
        </div>

        <!-- Mode selection -->
        <div style="margin-bottom:14px;">
          <label style="font-size:12px;font-weight:700;color:#334155;display:block;margin-bottom:6px;">Choose Action:</label>
          <div style="display:flex;gap:10px;">
            <label style="font-size:12px;cursor:pointer;display:flex;align-items:center;gap:6px;font-weight:600;">
              <input type="radio" name="reuseMode" value="existing" checked onchange="toggleReuseMode(this.value)"> Add to an Existing Quiz
            </label>
            <label style="font-size:12px;cursor:pointer;display:flex;align-items:center;gap:6px;font-weight:600;">
              <input type="radio" name="reuseMode" value="new" onchange="toggleReuseMode(this.value)"> Create a New Quiz
            </label>
          </div>
        </div>

        <!-- Option 1: Existing Quiz -->
        <div id="reuseExistingSection">
          <div style="margin-bottom:12px;">
            <label style="font-size:11.5px;font-weight:700;color:#334155;display:block;margin-bottom:4px;">Select Destination Quiz <span style="color:#ef4444;">*</span>:</label>
            <select id="reuseTargetQuizSelect" class="qb-select-sm" style="width:100%;">
              <option value="">— Select an active quiz —</option>
              <?php foreach ($teacherQuizzes as $q): ?>
                <option value="<?php echo $q['id']; ?>">
                  <?php echo htmlspecialchars($q['title'] . ' (' . ($q['class_name'] ?: 'Class #' . $q['class_id']) . ' • ' . ($q['term'] ?: 'Midterm') . ')'); ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>

        <!-- Option 2: New Quiz -->
        <div id="reuseNewSection" style="display:none;">
          <div style="margin-bottom:10px;">
            <label style="font-size:11.5px;font-weight:700;color:#334155;display:block;margin-bottom:3px;">Select Destination Class <span style="color:#ef4444;">*</span>:</label>
            <select id="reuseNewTargetClassSelect" class="qb-select-sm" style="width:100%;">
              <option value="">— Select class —</option>
              <?php foreach ($teacherClasses as $c): ?>
                <option value="<?php echo $c['id']; ?>">
                  <?php echo htmlspecialchars(($c['class_name'] ?: $c['subject']) . ' (' . ($c['program_code'] ?: 'GEN') . ' Yr ' . ($c['year_level'] ?: '1') . ' Sec ' . ($c['section'] ?: 'A') . ')'); ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>
          <div style="margin-bottom:10px;">
            <label style="font-size:11.5px;font-weight:700;color:#334155;display:block;margin-bottom:3px;">New Quiz Title <span style="color:#ef4444;">*</span>:</label>
            <input type="text" id="reuseNewQuizTitle" class="qb-search-input" style="padding-left:12px;" placeholder="e.g., Midterm Diagnostic Quiz 2">
          </div>
          <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-bottom:10px;">
            <div>
              <label style="font-size:11.5px;font-weight:700;color:#334155;display:block;margin-bottom:3px;">Term:</label>
              <select id="reuseNewTerm" class="qb-select-sm" style="width:100%;">
                <option value="Midterm">Midterm</option>
                <option value="Final">Final</option>
                <option value="Midterm Exam">Midterm Exam</option>
                <option value="Final Exam">Final Exam</option>
                <option value="None">Practice</option>
              </select>
            </div>
            <div>
              <label style="font-size:11.5px;font-weight:700;color:#334155;display:block;margin-bottom:3px;">Time Limit (Mins):</label>
              <input type="number" id="reuseNewTimeLimit" class="qb-search-input" style="padding-left:12px;" value="30" min="5" max="180">
            </div>
          </div>
        </div>

        <div id="reuseModalAlert" style="display:none;font-size:12px;padding:8px 12px;border-radius:7px;margin-top:10px;"></div>
      </div>
      <div class="modal-footer" style="padding:10px 16px;border-top:1px solid #f1f5f9;background:#fafbfc;">
        <button type="button" class="btn-repo btn-repo-secondary" data-dismiss="modal" style="padding:6px 14px;border-radius:7px;font-size:12px;font-weight:600;border:1px solid #cbd5e1;background:#fff;cursor:pointer;">Cancel</button>
        <button type="button" id="btnSubmitReuse" class="btn-reuse-action" onclick="submitReuseQuestions()">
          <i class="fa fa-check"></i> Import Questions Now
        </button>
      </div>
    </div>
  </div>
</div>

<!-- ══════════════ MODAL: INSERT QUESTION TO SUBJECT ══════════════ -->
<div class="modal fade" id="insertQuestionModal" tabindex="-1" data-backdrop="false">
  <div class="modal-dialog modal-lg">
    <div class="modal-content" style="border:none;border-radius:14px;overflow:hidden;box-shadow:0 20px 40px -10px rgba(0,0,0,0.25);">
      <div style="padding:14px 20px;background:linear-gradient(135deg,#064e3b,#059669);display:flex;align-items:center;justify-content:space-between;color:#fff;">
        <h4 style="font-size:15px;font-weight:700;margin:0;color:#fff;display:flex;align-items:center;gap:8px;">
          <i class="fa fa-plus-circle text-emerald-300"></i> Insert Question into Specific Subject
        </h4>
        <button type="button" class="close" data-dismiss="modal" style="color:#fff;opacity:.8;font-size:20px;">&times;</button>
      </div>

      <div class="modal-body" style="padding:20px;background:#f8fafc;max-height:calc(85vh - 120px);overflow-y:auto;">
        
        <!-- Target Subject Selection -->
        <div style="background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:16px;margin-bottom:14px;">
          <label style="font-size:12px;font-weight:800;color:#0f172a;display:block;margin-bottom:6px;text-transform:uppercase;letter-spacing:0.5px;">
            <i class="fa fa-book text-emerald-600"></i> Target Subject Name &amp; Class <span style="color:#ef4444;">*</span>
          </label>
          <select id="iqSubjectClass" class="form-control" style="border-radius:8px;font-size:13px;height:40px;border-color:#cbd5e1;" onchange="handleInsertModalSubjectChange()">
            <option value="">— Select Subject Name —</option>
            <?php foreach ($teacherClasses as $c): ?>
              <?php 
                $sName = $c['class_name'] ?: $c['subject'];
                $sCode = $c['subject'] ?: $c['class_code'];
                $sMeta = ($c['program_code'] ?: 'GEN') . ' Yr ' . ($c['year_level'] ?: '1') . ' Sec ' . ($c['section'] ?: 'A') . ($c['school_year'] ? ' • AY ' . $c['school_year'] : '');
              ?>
              <option value="<?php echo $c['id']; ?>" data-subject-name="<?php echo htmlspecialchars($sName); ?>" data-subject-code="<?php echo htmlspecialchars($sCode); ?>">
                <?php echo htmlspecialchars($sName . ' — ' . $sCode . ' (' . $sMeta . ')'); ?>
              </option>
            <?php endforeach; ?>
          </select>

          <div id="iqSubjectSelectedBadge" style="margin-top:8px;display:none;background:#ecfdf5;border:1px solid #a7f3d0;padding:6px 12px;border-radius:6px;font-size:12px;color:#065f46;">
            <i class="fa fa-check-circle text-emerald-600"></i> Selected Subject Name: <strong id="iqSubjectNameDisplay"></strong>
          </div>
        </div>

        <!-- Target Quiz / Assessment in this Subject -->
        <div style="background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:16px;margin-bottom:14px;">
          <label style="font-size:12px;font-weight:800;color:#0f172a;display:block;margin-bottom:6px;text-transform:uppercase;letter-spacing:0.5px;">
            <i class="fa fa-question-circle text-emerald-600"></i> Assessment / Quiz in this Subject <span style="color:#ef4444;">*</span>
          </label>
          <select id="iqQuizSelect" class="form-control" style="border-radius:8px;font-size:13px;height:40px;border-color:#cbd5e1;" onchange="handleInsertModalQuizChange()">
            <option value="auto_new">+ Create New Quiz / Question Bank Assessment for this Subject</option>
          </select>

          <!-- New Quiz info (shown if auto_new) -->
          <div id="iqNewQuizGroup" style="margin-top:12px;display:flex;gap:12px;flex-wrap:wrap;">
            <div style="flex:2;min-width:200px;">
              <label style="font-size:11px;font-weight:700;color:#64748b;margin-bottom:4px;display:block;">Quiz / Assessment Title:</label>
              <input type="text" id="iqNewQuizTitle" class="form-control" style="border-radius:8px;font-size:12.5px;" placeholder="e.g. IT Security Fundamentals - Question Bank">
            </div>
            <div style="flex:1;min-width:110px;">
              <label style="font-size:11px;font-weight:700;color:#64748b;margin-bottom:4px;display:block;">Grading Term:</label>
              <select id="iqTerm" class="form-control" style="border-radius:8px;font-size:12.5px;">
                <option value="Midterm">Midterm</option>
                <option value="Final">Final</option>
              </select>
            </div>
          </div>
        </div>

        <!-- Question Text & Topic -->
        <div style="background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:16px;margin-bottom:14px;">
          <div style="display:flex;gap:12px;margin-bottom:12px;flex-wrap:wrap;">
            <div style="flex:2;min-width:180px;">
              <label style="font-size:11.5px;font-weight:700;color:#334155;margin-bottom:4px;display:block;">Question Type <span style="color:#ef4444;">*</span>:</label>
              <select id="iqQuestionType" class="form-control" style="border-radius:8px;font-size:12.5px;" onchange="handleInsertModalTypeChange(this.value)">
                <option value="multiple_choice">Multiple Choice (4 Options)</option>
                <option value="true_false">True / False</option>
                <option value="identification">Identification / Fill in the Blank</option>
                <option value="essay">Essay / Rubric Response</option>
              </select>
            </div>
            <div style="flex:2;min-width:180px;">
              <label style="font-size:11.5px;font-weight:700;color:#334155;margin-bottom:4px;display:block;">Curriculum Topic / Unit (Optional):</label>
              <input type="text" id="iqTopic" class="form-control" style="border-radius:8px;font-size:12.5px;" placeholder="e.g. Module 1: Core Concepts, Cryptography">
            </div>
          </div>

          <div style="margin-bottom:12px;">
            <label style="font-size:11.5px;font-weight:700;color:#334155;margin-bottom:4px;display:block;">Question Content / Prompt <span style="color:#ef4444;">*</span>:</label>
            <textarea id="iqQuestionText" class="form-control" rows="3" style="border-radius:8px;font-size:13px;" placeholder="Enter your full question prompt or scenario here..."></textarea>
          </div>

          <!-- Multiple Choice Options -->
          <div id="iqSectionMCQ" style="display:block;margin-top:14px;background:#f8fafc;padding:12px 14px;border-radius:8px;border:1px solid #e2e8f0;">
            <div style="font-size:11.5px;font-weight:700;color:#334155;margin-bottom:8px;display:flex;align-items:center;justify-content:space-between;">
              <span>Multiple Choice Options:</span>
              <span style="font-size:11px;font-weight:600;color:#059669;"><i class="fa fa-info-circle"></i> Select radio for the correct answer</span>
            </div>

            <div style="display:grid;gap:8px;">
              <div style="display:flex;align-items:center;gap:10px;">
                <input type="radio" name="iq_mcq_correct" value="0" checked style="cursor:pointer;" title="Mark Option A as correct">
                <span style="font-weight:700;font-size:12px;color:#475569;width:20px;">A:</span>
                <input type="text" id="iq_mcq_opt_0" class="form-control input-sm" style="border-radius:6px;" placeholder="Choice A text">
              </div>
              <div style="display:flex;align-items:center;gap:10px;">
                <input type="radio" name="iq_mcq_correct" value="1" style="cursor:pointer;" title="Mark Option B as correct">
                <span style="font-weight:700;font-size:12px;color:#475569;width:20px;">B:</span>
                <input type="text" id="iq_mcq_opt_1" class="form-control input-sm" style="border-radius:6px;" placeholder="Choice B text">
              </div>
              <div style="display:flex;align-items:center;gap:10px;">
                <input type="radio" name="iq_mcq_correct" value="2" style="cursor:pointer;" title="Mark Option C as correct">
                <span style="font-weight:700;font-size:12px;color:#475569;width:20px;">C:</span>
                <input type="text" id="iq_mcq_opt_2" class="form-control input-sm" style="border-radius:6px;" placeholder="Choice C text">
              </div>
              <div style="display:flex;align-items:center;gap:10px;">
                <input type="radio" name="iq_mcq_correct" value="3" style="cursor:pointer;" title="Mark Option D as correct">
                <span style="font-weight:700;font-size:12px;color:#475569;width:20px;">D:</span>
                <input type="text" id="iq_mcq_opt_3" class="form-control input-sm" style="border-radius:6px;" placeholder="Choice D text">
              </div>
            </div>
          </div>

          <!-- True / False Options -->
          <div id="iqSectionTF" style="display:none;margin-top:14px;background:#f8fafc;padding:12px 14px;border-radius:8px;border:1px solid #e2e8f0;">
            <label style="font-size:11.5px;font-weight:700;color:#334155;margin-bottom:8px;display:block;">Correct True / False Key <span style="color:#ef4444;">*</span>:</label>
            <div style="display:flex;gap:20px;">
              <label style="font-size:13px;font-weight:600;color:#065f46;cursor:pointer;display:flex;align-items:center;gap:6px;">
                <input type="radio" name="iq_tf_correct" value="True" checked> <i class="fa fa-check text-green-600"></i> True
              </label>
              <label style="font-size:13px;font-weight:600;color:#991b1b;cursor:pointer;display:flex;align-items:center;gap:6px;">
                <input type="radio" name="iq_tf_correct" value="False"> <i class="fa fa-times text-rose-600"></i> False
              </label>
            </div>
          </div>

          <!-- Identification Answer -->
          <div id="iqSectionIdent" style="display:none;margin-top:14px;background:#f8fafc;padding:12px 14px;border-radius:8px;border:1px solid #e2e8f0;">
            <label style="font-size:11.5px;font-weight:700;color:#334155;margin-bottom:4px;display:block;">Correct Identification Key <span style="color:#ef4444;">*</span>:</label>
            <input type="text" id="iq_ident_answer" class="form-control" style="border-radius:6px;font-size:12.5px;" placeholder="Enter expected exact student answer...">
          </div>

          <!-- Essay Rubric -->
          <div id="iqSectionEssay" style="display:none;margin-top:14px;background:#f8fafc;padding:12px 14px;border-radius:8px;border:1px solid #e2e8f0;">
            <label style="font-size:11.5px;font-weight:700;color:#334155;margin-bottom:4px;display:block;">Rubric &amp; Key Concepts Expected:</label>
            <textarea id="iq_essay_rubric" class="form-control" rows="2" style="border-radius:6px;font-size:12.5px;" placeholder="Outline expected arguments, keywords, or scoring criteria..."></textarea>
          </div>
        </div>

        <!-- Points, Difficulty & Explanation -->
        <div style="background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:16px;">
          <div style="display:flex;gap:12px;margin-bottom:12px;flex-wrap:wrap;">
            <div style="flex:1;min-width:130px;">
              <label style="font-size:11.5px;font-weight:700;color:#334155;margin-bottom:4px;display:block;">Point Value:</label>
              <input type="number" id="iqPoints" class="form-control" style="border-radius:8px;font-size:12.5px;" value="1" min="1" max="100">
            </div>
            <div style="flex:1;min-width:160px;">
              <label style="font-size:11.5px;font-weight:700;color:#334155;margin-bottom:4px;display:block;">Difficulty Classification:</label>
              <select id="iqDifficulty" class="form-control" style="border-radius:8px;font-size:12.5px;">
                <option value="auto">✨ Auto-Classify (AI Bloom's Taxonomy)</option>
                <option value="easy">Easy (&ge;72% typical accuracy)</option>
                <option value="medium">Medium (42–71% typical accuracy)</option>
                <option value="hard">Hard (&lt;42% typical accuracy)</option>
              </select>
            </div>
          </div>

          <div>
            <label style="font-size:11.5px;font-weight:700;color:#334155;margin-bottom:4px;display:block;">Answer Explanation / Pedagogical Rationale (Optional):</label>
            <textarea id="iqExplanation" class="form-control" rows="2" style="border-radius:8px;font-size:12.5px;" placeholder="Provide clarification or reference note explaining why the answer is correct..."></textarea>
          </div>
        </div>

        <div id="iqModalAlert" style="display:none;margin-top:14px;padding:10px 14px;border-radius:8px;font-size:12px;"></div>

      </div>

      <div class="modal-footer" style="padding:12px 20px;border-top:1px solid #f1f5f9;background:#fafbfc;display:flex;justify-content:space-between;align-items:center;">
        <button type="button" class="btn-repo btn-repo-secondary" data-dismiss="modal" style="padding:7px 16px;border-radius:8px;font-size:12px;font-weight:600;border:1px solid #cbd5e1;background:#fff;cursor:pointer;">Cancel</button>
        <button type="button" id="btnSubmitInsertQ" class="btn-hero-ai" onclick="submitInsertQuestion()" style="padding:8px 18px;font-size:12.5px;background:linear-gradient(135deg,#059669,#10b981);color:#fff;border:none;">
          <i class="fa fa-save"></i> Insert Question into Subject
        </button>
      </div>
    </div>
  </div>
</div>

<script src="bower_components/jquery/dist/jquery.min.js"></script>
<script src="bower_components/bootstrap/dist/js/bootstrap.min.js"></script>
<script>
const CENLEARN_BASE_URL = '<?php echo cenlearn_base_url(); ?>';
const QB_HANDLER_URL = CENLEARN_BASE_URL + '/system/shared/question_bank_handler.php';

var allQuestions = [];
var selectedQuestionIds = new Set();
var currentMainTab = 'all'; // 'all', 'missed', 'summary'

function openSidebar(){ document.getElementById('sidebar').classList.add('open'); document.getElementById('sidebarOverlay').classList.add('active'); }
function closeSidebar(){ document.getElementById('sidebar').classList.remove('open'); document.getElementById('sidebarOverlay').classList.remove('active'); }

$(document).ready(function(){
  loadQuestionBankData();

  // Erase dark screen / backdrop for modals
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

// Load question bank from server
function loadQuestionBankData(){
  $('#questionsList').html('<div style="text-align:center;padding:50px;color:#94a3b8;"><i class="fa fa-spinner fa-spin fa-2x"></i><p style="margin-top:10px;font-size:13px;">Analyzing and retrieving question bank...</p></div>');

  var params = {
    action: 'get_questions',
    class_id: $('#qbClassFilter').val() || 0,
    quiz_id: $('#qbQuizFilter').val() || 0,
    difficulty: $('#qbDiffFilter').val() || 'all',
    type: $('#qbTypeFilter').val() || 'all',
    search: $('#qbSearchInput').val() || '',
    missed_only: (currentMainTab === 'missed') ? 1 : 0
  };

  $.get(QB_HANDLER_URL, params, function(res){
    if(!res || !res.success){
      $('#questionsList').html('<div class="an-empty"><i class="fa fa-exclamation-circle text-rose-500"></i><h5>Failed to Load Questions</h5><p>'+(res.msg || 'An error occurred while loading question bank.')+'</p></div>');
      return;
    }

    allQuestions = res.questions || [];
    var sum = res.summary || {};

    // Update Top Stat Cards
    $('#statTotalQ').text(Number(sum.total || 0).toLocaleString());
    $('#statEasyQ').text(Number(sum.easy || 0).toLocaleString());
    $('#statMediumQ').text(Number(sum.medium || 0).toLocaleString());
    $('#statHardQ').text(Number(sum.hard || 0).toLocaleString());
    $('#statMissedQ').text(Number(sum.missed || 0).toLocaleString());

    // Update Pill Badges
    $('#tabBadgeAll').text(sum.total || 0);
    $('#tabBadgeMissed').text(sum.missed || 0);

    renderQuestionsList(allQuestions);
  }, 'json').fail(function(){
    $('#questionsList').html('<div class="an-empty"><i class="fa fa-wifi"></i><h5>Connection Error</h5><p>Unable to connect to question bank endpoint. Please try refreshing.</p></div>');
  });
}

// Render questions cards
function renderQuestionsList(list){
  var container = $('#questionsList');
  container.empty();

  if(!list || list.length === 0){
    container.html(
      '<div class="an-empty">' +
        '<i class="fa fa-database"></i>' +
        '<h5>No Questions Found</h5>' +
        '<p>No questions matched your current filter criteria. Try adjusting your search or filters.</p>' +
      '</div>'
    );
    return;
  }

  var html = '';
  list.forEach(function(q){
    var isChecked = selectedQuestionIds.has(q.id);
    var cardClass = 'qb-question-card' + (q.is_commonly_missed ? ' missed-alert' : '') + (isChecked ? ' selected-card' : '');
    var diffBadge = '<span class="qbc-diff-badge ' + q.ai_difficulty.badge_class + '"><i class="fa fa-bolt"></i> ' + q.ai_difficulty.level + '</span>';
    var typeLbl = escapeHtml((q.question_type || 'multiple_choice').replace('_', ' '));

    // Performance bar
    var perfHtml = '';
    if(q.total_attempts > 0){
      var acc = q.accuracy_rate !== null ? q.accuracy_rate : 0;
      var barColor = acc >= 72 ? '#10b981' : (acc >= 42 ? '#f59e0b' : '#ef4444');
      perfHtml = '<div class="qbc-perf-box">' +
                   '<div class="qbc-perf-metrics">' +
                     '<span><i class="fa fa-users text-emerald-600"></i> <strong>' + q.total_attempts + '</strong> Student Attempt' + (q.total_attempts === 1 ? '' : 's') + '</span>' +
                     '<span><i class="fa fa-check text-green-600"></i> ' + q.correct_count + ' Correct (' + acc + '%)</span>' +
                     '<span><i class="fa fa-times text-rose-500"></i> ' + q.miss_count + ' Missed (' + q.miss_rate + '%)</span>' +
                   '</div>' +
                   '<div style="display:flex;align-items:center;gap:8px;">' +
                     '<span style="font-size:11px;font-weight:700;color:' + barColor + ';">' + acc + '% Success</span>' +
                     '<div class="qbc-perf-bar-wrap">' +
                       '<div class="qbc-perf-bar-fill" style="width:' + acc + '%;background:' + barColor + ';"></div>' +
                     '</div>' +
                   '</div>' +
                 '</div>';
    } else {
      perfHtml = '<div class="qbc-perf-box" style="padding:6px 12px;background:#fbfcfe;">' +
                   '<span style="font-size:11px;color:#94a3b8;font-style:italic;"><i class="fa fa-info-circle"></i> Unattempted &bull; ' + escapeHtml(q.ai_difficulty.source) + '</span>' +
                 '</div>';
    }

    // Diagnostic box if commonly missed
    var diagHtml = '';
    if(q.is_commonly_missed && q.ai_diagnostic){
      diagHtml = '<div class="qbc-diagnostic-box">' +
                   '<i class="fa fa-exclamation-triangle"></i>' +
                   '<div><strong>AI Diagnostic:</strong> ' + escapeHtml(q.ai_diagnostic) + '</div>' +
                 '</div>';
    }

    // Options breakdown
    var optsHtml = '';
    if(q.options && q.options.length > 0){
      optsHtml = '<div class="qbc-options-list">';
      q.options.forEach(function(opt){
        var isCorrect = (String(opt).trim().toLowerCase() === String(q.correct_answer).trim().toLowerCase());
        var optClass = isCorrect ? 'qbc-opt-item is-correct' : 'qbc-opt-item';
        var checkIcon = isCorrect ? '<span style="color:#166534;font-size:11px;font-weight:800;"><i class="fa fa-check-circle"></i> Correct Answer</span>' : '';
        optsHtml += '<div class="' + optClass + '"><span>' + escapeHtml(opt) + '</span>' + checkIcon + '</div>';
      });
      optsHtml += '</div>';
    } else if(q.correct_answer){
      optsHtml = '<div style="margin:4px 0 10px;font-size:11.5px;color:#166534;font-weight:700;">' +
                   '<i class="fa fa-check-circle"></i> Correct Key: ' + escapeHtml(q.correct_answer) +
                 '</div>';
    }

    var missedBadge = q.is_commonly_missed ? '<span class="qbc-missed-pill"><i class="fa fa-fire"></i> Commonly Missed</span>' : '';

    html += '<div class="' + cardClass + '" id="qcard_' + q.id + '">' +
              '<div class="qbc-header">' +
                '<div class="qbc-hdr-left">' +
                  '<input type="checkbox" class="qbc-checkbox" data-id="' + q.id + '" ' + (isChecked ? 'checked' : '') + ' onchange="toggleSelectQuestion(' + q.id + ', this.checked)">' +
                  diffBadge +
                  '<span class="qbc-type-pill">' + typeLbl + '</span>' +
                  '<span class="qbc-pts-pill">' + q.points + ' Pt' + (q.points === 1 ? '' : 's') + '</span>' +
                  missedBadge +
                '</div>' +
                '<div style="font-size:11px;color:#64748b;font-weight:600;">' +
                  '<i class="fa fa-tag text-emerald-600"></i> ' + escapeHtml(q.topic) +
                '</div>' +
              '</div>' +
              '<h5 class="qbc-text">' + escapeHtml(q.question_text) + '</h5>' +
              diagHtml +
              optsHtml +
              perfHtml +
              '<div class="qbc-footer">' +
                '<div class="qbc-footer-meta">' +
                  '<span>Subject:</span> <span class="tag-class">' + escapeHtml(q.class_name) + '</span>' +
                  '<span>&bull; Quiz:</span> <span class="tag-quiz">' + escapeHtml(q.quiz_title) + '</span>' +
                  '<span>&bull; ' + escapeHtml(q.school_year) + '</span>' +
                '</div>' +
                '<div class="qbc-footer-actions">' +
                  '<button type="button" class="btn-qbc-reuse" onclick="openReuseModalSingle(' + q.id + ')"><i class="fa fa-clone"></i> Reuse</button>' +
                '</div>' +
              '</div>' +
            '</div>';
  });

  container.html(html);
}

// Checkbox selection
function toggleSelectQuestion(qid, isChecked){
  if(isChecked){
    selectedQuestionIds.add(qid);
    $('#qcard_' + qid).addClass('selected-card');
  } else {
    selectedQuestionIds.delete(qid);
    $('#qcard_' + qid).removeClass('selected-card');
  }
  updateSelectionBar();
}

function updateSelectionBar(){
  var count = selectedQuestionIds.size;
  $('#selectedCountText').text(count);
  $('#bannerSelectedCount').text(count);

  if(count > 0){
    $('#qbSelectionBar').css('display', 'flex');
  } else {
    $('#qbSelectionBar').hide();
  }
}

function toggleSelectAll(){
  var visibleIds = allQuestions.map(function(q){ return q.id; });
  var allSelected = visibleIds.every(function(id){ return selectedQuestionIds.has(id); });

  if(allSelected){
    visibleIds.forEach(function(id){ selectedQuestionIds.delete(id); });
    $('#selectAllBtnText').text('Select All');
  } else {
    visibleIds.forEach(function(id){ selectedQuestionIds.add(id); });
    $('#selectAllBtnText').text('Deselect All');
  }

  renderQuestionsList(allQuestions);
  updateSelectionBar();
}

function clearSelectedQuestions(){
  selectedQuestionIds.clear();
  $('#selectAllBtnText').text('Select All');
  renderQuestionsList(allQuestions);
  updateSelectionBar();
}

// Switch main view tabs
function switchMainTab(tab){
  currentMainTab = tab;
  $('.qb-pill-btn').removeClass('active');

  if(tab === 'all'){
    $('#tabBtnAll').addClass('active');
    $('#questionsContainerView').show();
    $('#aiSummaryView').hide();
    loadQuestionBankData();
  } else if(tab === 'missed'){
    $('#tabBtnMissed').addClass('active');
    $('#questionsContainerView').show();
    $('#aiSummaryView').hide();
    loadQuestionBankData();
  } else if(tab === 'summary'){
    $('#tabBtnSummary').addClass('active');
    $('#questionsContainerView').hide();
    $('#aiSummaryView').show();
    loadAiAssessmentSummary();
  }
}

function openAiSummaryTab(){
  switchMainTab('summary');
}

// Dependent Quiz dropdown update when Class changes
function handleClassFilterChange(){
  var selectedClass = parseInt($('#qbClassFilter').val() || 0, 10);
  var quizSelect = $('#qbQuizFilter');
  quizSelect.val('0');

  if(selectedClass === 0){
    quizSelect.find('option').show();
  } else {
    quizSelect.find('option').each(function(){
      var cId = parseInt($(this).data('class') || 0, 10);
      if($(this).val() === '0' || cId === selectedClass){
        $(this).show();
      } else {
        $(this).hide();
      }
    });
  }

  handleFilterChange();
}

function handleFilterChange(){
  if(currentMainTab === 'summary'){
    loadAiAssessmentSummary();
  } else {
    loadQuestionBankData();
  }
}

// Load AI Assessment Summary
function loadAiAssessmentSummary(){
  $('#aiSummaryBody').html('<div style="text-align:center;padding:40px;color:#94a3b8;"><i class="fa fa-spinner fa-spin fa-2x"></i><p style="margin-top:10px;font-size:13px;">Analyzing student responses &amp; generating AI pedagogical assessment...</p></div>');

  var params = {
    action: 'get_ai_assessment_summary',
    class_id: $('#qbClassFilter').val() || 0,
    quiz_id: $('#qbQuizFilter').val() || 0
  };

  $.get(QB_HANDLER_URL, params, function(res){
    if(!res || !res.success){
      $('#aiSummaryBody').html('<div class="an-empty"><h5>Diagnostic Error</h5><p>Unable to generate AI summary at this moment.</p></div>');
      return;
    }

    var s = res.summary || {};
    var topics = res.topic_breakdown || [];
    var missed = res.most_missed_questions || [];
    var recs = res.ai_recommendations || [];

    var gradeBadge = s.mastery_level === 'Exemplary' ? 'background:#ecfdf5;color:#047857;border:1.5px solid #a7f3d0;' :
                    (s.mastery_level === 'Proficient' ? 'background:#eff6ff;color:#1d4ed8;border:1.5px solid #bfdbfe;' : 'background:#fef2f2;color:#b91c1c;border:1.5px solid #fecaca;');

    var html = '<div style="display:grid;grid-template-columns:repeat(3,1fr);gap:14px;margin-bottom:20px;">' +
                 '<div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:14px;">' +
                   '<span style="font-size:11px;color:#64748b;font-weight:700;text-transform:uppercase;">Overall Student Mastery</span>' +
                   '<div style="display:flex;align-items:center;gap:10px;margin-top:6px;">' +
                     '<strong style="font-size:22px;color:#0f172a;">' + s.overall_accuracy + '%</strong>' +
                     '<span style="font-size:11px;font-weight:800;padding:2px 8px;border-radius:6px;' + gradeBadge + '">' + s.mastery_level + '</span>' +
                   '</div>' +
                 '</div>' +
                 '<div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:14px;">' +
                   '<span style="font-size:11px;color:#64748b;font-weight:700;text-transform:uppercase;">Evaluated Student Responses</span>' +
                   '<div style="margin-top:6px;"><strong style="font-size:22px;color:#0f172a;">' + s.total_evaluated + '</strong></div>' +
                 '</div>' +
                 '<div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:14px;">' +
                   '<span style="font-size:11px;color:#64748b;font-weight:700;text-transform:uppercase;">Curriculum Topics Evaluated</span>' +
                   '<div style="margin-top:6px;"><strong style="font-size:22px;color:#0f172a;">' + s.total_topics + '</strong></div>' +
                 '</div>' +
               '</div>';

    // Topic breakdown table
    html += '<h5 style="font-size:14px;font-weight:800;color:#0f172a;margin:20px 0 10px;"><i class="fa fa-bar-chart text-emerald-600"></i> Topic Competency &amp; Mastery Breakdown</h5>' +
            '<div style="border:1px solid #e2e8f0;border-radius:10px;overflow:hidden;margin-bottom:24px;">' +
              '<table style="width:100%;border-collapse:collapse;font-size:12px;">' +
                '<thead><tr style="background:#f8fafc;border-bottom:1px solid #e2e8f0;color:#475569;font-weight:700;">' +
                  '<th style="padding:10px 14px;">Curriculum Topic</th>' +
                  '<th style="padding:10px 14px;">Total Attempts</th>' +
                  '<th style="padding:10px 14px;">Accuracy Rate</th>' +
                  '<th style="padding:10px 14px;">Competency Status</th>' +
                '</tr></thead><tbody>';

    if(topics.length === 0){
      html += '<tr><td colspan="4" style="text-align:center;padding:20px;color:#94a3b8;">No topic response data found for current filters.</td></tr>';
    } else {
      topics.forEach(function(tp){
        var badge = tp.status === 'Mastered' ? '<span style="background:#ecfdf5;color:#047857;padding:2px 8px;border-radius:5px;font-weight:700;">Mastered (&ge;75%)</span>' :
                    (tp.status === 'Proficient' ? '<span style="background:#eff6ff;color:#1d4ed8;padding:2px 8px;border-radius:5px;font-weight:700;">Proficient (50-74%)</span>' :
                    '<span style="background:#fef2f2;color:#b91c1c;padding:2px 8px;border-radius:5px;font-weight:700;">Needs Review (&lt;50%)</span>');
        html += '<tr style="border-bottom:1px solid #f1f5f9;">' +
                  '<td style="padding:10px 14px;font-weight:700;color:#0f172a;">' + escapeHtml(tp.topic) + '</td>' +
                  '<td style="padding:10px 14px;color:#64748b;">' + tp.total_answers + '</td>' +
                  '<td style="padding:10px 14px;"><strong>' + tp.accuracy + '%</strong></td>' +
                  '<td style="padding:10px 14px;">' + badge + '</td>' +
                '</tr>';
      });
    }
    html += '</tbody></table></div>';

    // Top Missed Questions
    html += '<h5 style="font-size:14px;font-weight:800;color:#0f172a;margin:20px 0 10px;"><i class="fa fa-exclamation-triangle text-rose-500"></i> Top Missed Questions (Immediate Attention Needed)</h5>' +
            '<div style="display:grid;gap:8px;margin-bottom:24px;">';
    if(missed.length === 0){
      html += '<p style="font-size:12px;color:#64748b;font-style:italic;">No critical high-miss questions identified in this evaluation.</p>';
    } else {
      missed.forEach(function(mq, idx){
        html += '<div style="background:#fff;border:1px solid #fecaca;border-left:4px solid #ef4444;border-radius:8px;padding:10px 14px;display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">' +
                  '<div style="flex:1;min-width:240px;">' +
                    '<span style="font-size:11px;font-weight:800;color:#ef4444;">#' + (idx+1) + ' &bull; ' + mq.miss_rate + '% Miss Rate (' + mq.miss_count + '/' + mq.attempts + ' students)</span>' +
                    '<div style="font-size:12.5px;font-weight:700;color:#0f172a;margin-top:2px;">' + escapeHtml(mq.question_text) + '</div>' +
                  '</div>' +
                  '<button type="button" class="btn-qbc-reuse" onclick="openReuseModalSingle(' + mq.question_id + ')"><i class="fa fa-clone"></i> Reuse for Remediation</button>' +
                '</div>';
      });
    }
    html += '</div>';

    // Actionable AI Recommendations
    html += '<h5 style="font-size:14px;font-weight:800;color:#0f172a;margin:20px 0 10px;"><i class="fa fa-lightbulb-o text-amber-500"></i> Actionable AI Instructional Recommendations</h5>';
    recs.forEach(function(rc){
      html += '<div class="ai-rec-box">' +
                '<div class="ai-rec-icon" style="background:#ecfdf5;color:' + rc.color + ';"><i class="fa ' + rc.icon + '"></i></div>' +
                '<div>' +
                  '<strong style="font-size:13px;color:#0f172a;display:block;margin-bottom:2px;">' + escapeHtml(rc.title) + '</strong>' +
                  '<span style="font-size:12px;color:#475569;line-height:1.4;">' + escapeHtml(rc.description) + '</span>' +
                '</div>' +
              '</div>';
    });

    $('#aiSummaryBody').html(html);
  }, 'json').fail(function(){
    $('#aiSummaryBody').html('<div class="an-empty"><h5>Diagnostic Error</h5><p>Unable to connect to diagnostic service. Please try again.</p></div>');
  });
}

// ── Reuse Modals & Submission ──
var currentReuseTargetIds = [];

function openReuseModalSingle(qid){
  currentReuseTargetIds = [qid];
  $('#reuseModalQuestionCount').text('1 question');
  $('#reuseModalAlert').hide();
  $('#reuseModal').modal('show');
}

function openReuseModalBatch(){
  if(selectedQuestionIds.size === 0){
    alert('Please select at least one question using the checkboxes first.');
    return;
  }
  currentReuseTargetIds = Array.from(selectedQuestionIds);
  $('#reuseModalQuestionCount').text(currentReuseTargetIds.length + ' questions');
  $('#reuseModalAlert').hide();
  $('#reuseModal').modal('show');
}

function toggleReuseMode(mode){
  if(mode === 'existing'){
    $('#reuseExistingSection').show();
    $('#reuseNewSection').hide();
  } else {
    $('#reuseExistingSection').hide();
    $('#reuseNewSection').show();
  }
}

function submitReuseQuestions(){
  if(currentReuseTargetIds.length === 0){
    alert('No questions selected.');
    return;
  }

  var mode = $('input[name="reuseMode"]:checked').val();
  var postData = {
    action: 'reuse_questions',
    question_ids: currentReuseTargetIds.join(','),
    create_new_quiz: (mode === 'new' ? 1 : 0)
  };

  if(mode === 'existing'){
    var targetQuizId = $('#reuseTargetQuizSelect').val();
    if(!targetQuizId){
      $('#reuseModalAlert').attr('class', 'alert alert-danger').text('Please select a destination quiz.').show();
      return;
    }
    postData.target_quiz_id = targetQuizId;
  } else {
    var targetClassId = $('#reuseNewTargetClassSelect').val();
    var newTitle = $('#reuseNewQuizTitle').val().trim();
    if(!targetClassId){
      $('#reuseModalAlert').attr('class', 'alert alert-danger').text('Please select a destination class.').show();
      return;
    }
    if(!newTitle){
      $('#reuseModalAlert').attr('class', 'alert alert-danger').text('Please enter a title for the new quiz.').show();
      return;
    }
    postData.target_class_id = targetClassId;
    postData.new_quiz_title = newTitle;
    postData.term = $('#reuseNewTerm').val();
    postData.time_limit = $('#reuseNewTimeLimit').val();
  }

  $('#btnSubmitReuse').prop('disabled', true).html('<i class="fa fa-spinner fa-spin"></i> Importing...');

  $.post(QB_HANDLER_URL, postData, function(res){
    $('#btnSubmitReuse').prop('disabled', false).html('<i class="fa fa-check"></i> Import Questions Now');
    if(res && res.success){
      $('#reuseModalAlert').attr('class', 'alert alert-success').html('<i class="fa fa-check-circle"></i> ' + escapeHtml(res.msg)).show();
      setTimeout(function(){
        $('#reuseModal').modal('hide');
        clearSelectedQuestions();
      }, 1800);
    } else {
      $('#reuseModalAlert').attr('class', 'alert alert-danger').text((res && res.msg) ? res.msg : 'Failed to reuse questions.').show();
    }
  }, 'json').fail(function(){
    $('#btnSubmitReuse').prop('disabled', false).html('<i class="fa fa-check"></i> Import Questions Now');
    $('#reuseModalAlert').attr('class', 'alert alert-danger').text('Connection error. Please try again.').show();
  });
}

function escapeHtml(text) {
  if(text === null || text === undefined) return '';
  var map = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' };
  return String(text).replace(/[&<>"']/g, function(m) { return map[m]; });
}

// ── Insert Question to Specific Subject ──
function openInsertQuestionModal(){
  $('#iqModalAlert').hide().removeClass('alert-success alert-danger');
  $('#btnSubmitInsertQ').prop('disabled', false).html('<i class="fa fa-save"></i> Insert Question into Subject');

  // Pre-select current filter class if chosen
  var currentClassFilter = $('#qbClassFilter').val();
  if(currentClassFilter && currentClassFilter !== '0'){
    $('#iqSubjectClass').val(currentClassFilter);
  }

  handleInsertModalSubjectChange();
  handleInsertModalTypeChange($('#iqQuestionType').val());
  $('#insertQuestionModal').modal('show');
}

function handleInsertModalSubjectChange(){
  var sel = $('#iqSubjectClass');
  var classId = parseInt(sel.val() || 0, 10);
  var opt = sel.find('option:selected');
  var subjName = opt.data('subject-name') || '';

  if(classId > 0 && subjName){
    $('#iqSubjectNameDisplay').text(subjName);
    $('#iqSubjectSelectedBadge').show();
    $('#iqNewQuizTitle').val(subjName + ' Question Bank Assessment');

    // Fetch existing quizzes for this specific subject
    $.get(QB_HANDLER_URL, { action: 'get_subject_quizzes', class_id: classId }, function(res){
      var qzSelect = $('#iqQuizSelect');
      qzSelect.empty();
      qzSelect.append('<option value="auto_new">+ Create New Quiz / Question Bank Assessment for this Subject</option>');

      if(res && res.success && res.quizzes && res.quizzes.length > 0){
        res.quizzes.forEach(function(qz){
          qzSelect.append('<option value="' + qz.id + '">' + escapeHtml(qz.title) + ' (' + (qz.term || 'Midterm') + ')</option>');
        });
      }
      handleInsertModalQuizChange();
    }, 'json');
  } else {
    $('#iqSubjectSelectedBadge').hide();
    $('#iqQuizSelect').html('<option value="auto_new">+ Create New Quiz / Question Bank Assessment for this Subject</option>');
    $('#iqNewQuizGroup').show();
  }
}

function handleInsertModalQuizChange(){
  var val = $('#iqQuizSelect').val();
  if(val === 'auto_new'){
    $('#iqNewQuizGroup').show();
  } else {
    $('#iqNewQuizGroup').hide();
  }
}

function handleInsertModalTypeChange(type){
  $('#iqSectionMCQ, #iqSectionTF, #iqSectionIdent, #iqSectionEssay').hide();
  if(type === 'multiple_choice'){
    $('#iqSectionMCQ').show();
  } else if(type === 'true_false'){
    $('#iqSectionTF').show();
  } else if(type === 'identification'){
    $('#iqSectionIdent').show();
  } else if(type === 'essay'){
    $('#iqSectionEssay').show();
  }
}

function submitInsertQuestion(){
  var classId = parseInt($('#iqSubjectClass').val() || 0, 10);
  if(classId <= 0){
    $('#iqModalAlert').attr('class', 'alert alert-danger').text('Please select a specific Subject Name / Class.').show();
    $('#iqSubjectClass').focus();
    return;
  }

  var qText = $('#iqQuestionText').val().trim();
  if(!qText){
    $('#iqModalAlert').attr('class', 'alert alert-danger').text('Please enter the Question Content / Prompt.').show();
    $('#iqQuestionText').focus();
    return;
  }

  var qType = $('#iqQuestionType').val();
  var postData = {
    action: 'insert_question',
    class_id: classId,
    quiz_id: $('#iqQuizSelect').val() || 'auto_new',
    new_quiz_title: $('#iqNewQuizTitle').val().trim(),
    term: $('#iqTerm').val() || 'Midterm',
    topic: $('#iqTopic').val().trim(),
    question_text: qText,
    question_type: qType,
    points: parseInt($('#iqPoints').val() || 1, 10),
    difficulty: $('#iqDifficulty').val() || 'auto',
    explanation: $('#iqExplanation').val().trim()
  };

  if(qType === 'multiple_choice'){
    var mcqOpts = [
      $('#iq_mcq_opt_0').val().trim(),
      $('#iq_mcq_opt_1').val().trim(),
      $('#iq_mcq_opt_2').val().trim(),
      $('#iq_mcq_opt_3').val().trim()
    ].filter(function(v){ return v !== ''; });

    if(mcqOpts.length < 2){
      $('#iqModalAlert').attr('class', 'alert alert-danger').text('Please enter at least 2 choices for Multiple Choice.').show();
      return;
    }
    postData.mcq_options = mcqOpts;
    postData.mcq_correct = parseInt($('input[name="iq_mcq_correct"]:checked').val() || 0, 10);
  } else if(qType === 'true_false'){
    postData.tf_correct = $('input[name="iq_tf_correct"]:checked').val() || 'True';
  } else if(qType === 'identification'){
    var ident = $('#iq_ident_answer').val().trim();
    if(!ident){
      $('#iqModalAlert').attr('class', 'alert alert-danger').text('Please enter the Correct Answer Key for Identification.').show();
      $('#iq_ident_answer').focus();
      return;
    }
    postData.ident_answer = ident;
  } else if(qType === 'essay'){
    postData.essay_rubric = $('#iq_essay_rubric').val().trim();
  }

  $('#btnSubmitInsertQ').prop('disabled', true).html('<i class="fa fa-spinner fa-spin"></i> Inserting Question...');
  $('#iqModalAlert').hide();

  $.post(QB_HANDLER_URL, postData, function(res){
    $('#btnSubmitInsertQ').prop('disabled', false).html('<i class="fa fa-save"></i> Insert Question into Subject');

    if(res && res.success){
      $('#iqModalAlert').attr('class', 'alert alert-success').html('<i class="fa fa-check-circle"></i> ' + escapeHtml(res.msg)).show();
      
      // Auto-set the subject filter to the subject we just added to, so the user sees it immediately
      $('#qbClassFilter').val(classId);
      handleClassFilterChange();

      setTimeout(function(){
        $('#insertQuestionModal').modal('hide');
        // Clear inputs
        $('#iqQuestionText').val('');
        $('#iqTopic').val('');
        $('#iq_mcq_opt_0').val('');
        $('#iq_mcq_opt_1').val('');
        $('#iq_mcq_opt_2').val('');
        $('#iq_mcq_opt_3').val('');
        $('#iq_ident_answer').val('');
        $('#iq_essay_rubric').val('');
        $('#iqExplanation').val('');
        loadQuestionBankData();
      }, 1200);
    } else {
      $('#iqModalAlert').attr('class', 'alert alert-danger').text((res && res.msg) ? res.msg : 'Failed to insert question.').show();
    }
  }, 'json').fail(function(){
    $('#btnSubmitInsertQ').prop('disabled', false).html('<i class="fa fa-save"></i> Insert Question into Subject');
    $('#iqModalAlert').attr('class', 'alert alert-danger').text('Connection error. Please try again.').show();
  });
}
</script>
</body>
</html>
