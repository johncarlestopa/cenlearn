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
  <title>CenLearn — Bago City College</title>
  <link rel="icon" type="image/png" sizes="32x32" href="<?php echo cenlearn_base_url(); ?>/dist/img/favicon-32x32.png">
  <link rel="icon" type="image/png" sizes="16x16" href="<?php echo cenlearn_base_url(); ?>/dist/img/favicon-16x16.png">
  <link rel="shortcut icon" href="<?php echo cenlearn_base_url(); ?>/dist/img/favicon.ico">
  <link rel="apple-touch-icon" href="<?php echo cenlearn_base_url(); ?>/dist/img/favicon.png">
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

    /* Floating Copy Toast Notification */
    .qb-toast {
      position: fixed;
      bottom: 28px;
      right: 28px;
      background: #064e3b;
      color: #fff;
      padding: 12px 20px;
      border-radius: 10px;
      font-size: 13px;
      font-weight: 600;
      box-shadow: 0 10px 25px -5px rgba(0,0,0,0.35);
      display: flex;
      align-items: center;
      gap: 10px;
      z-index: 999999;
      opacity: 0;
      transform: translateY(20px);
      transition: all 0.25s cubic-bezier(0.16, 1, 0.3, 1);
      pointer-events: none;
    }
    .qb-toast.show {
      opacity: 1;
      transform: translateY(0);
      pointer-events: auto;
    }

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

<!-- ============== TEACHER SIDEBAR ============== -->
<aside class="td-sidebar" id="sidebar">
  <div class="sb-brand" style="padding:18px 16px 14px;border-bottom:1px solid rgba(255,255,255,.08);display:block;">
    <div style="display:flex;align-items:center;gap:10px;">
      <div class="sb-logo" style="width:38px;height:38px;border-radius:50%;background:transparent !important;box-shadow:none !important;border:none !important;outline:none !important;padding:0 !important;margin:0 !important;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0;">
        <img src="<?php echo cenlearn_base_url(); ?>/dist/img/cenlearn_logo.png?v=3.5" alt="CenLearn Logo" style="width:100%;height:100%;max-width:38px;max-height:38px;object-fit:contain;border-radius:50%;display:block;background:transparent !important;border:none !important;outline:none !important;box-shadow:none !important;">
      </div>
      <h2 style="margin:0;font-size:20px;font-weight:800;color:#fff;line-height:1;letter-spacing:-0.3px;">Cen<span style="color:#2ee59d;">Learn</span></h2>
    </div>
    <p style="margin:8px 0 0;font-size:10px;color:rgba(255,255,255,0.45);letter-spacing:0.5px;text-transform:uppercase;">Learning Management System</p>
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

<!-- ============== MAIN CONTENT ============== -->
<div class="t-main">
  <header class="t-topbar">
    <div style="display:flex;align-items:center;gap:12px;min-width:0;">
      <button class="cl-hamburger" onclick="openSidebar()" aria-label="Menu"><i class="fa fa-bars"></i></button>
      <div style="min-width:0;">
        <h3 id="qbPageTitle">AI Question Bank</h3>
        <p id="qbPageSubtitle">Store, classify, analyze, and copy past question bank questions and answers by subject and quiz</p>
      </div>
    </div>
    <div style="display:flex;align-items:center;gap:8px;">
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
        <p>Past questions are automatically cataloged across subjects and classified as <strong>Easy</strong>, <strong>Medium</strong>, or <strong>Hard</strong> based on student performance. Identify commonly missed questions and seamlessly copy question bank question and answer for new assessments.</p>
      </div>
      <div class="qb-hero-actions">
        <button type="button" class="btn-hero-ai" onclick="copyBatchQuestionsAndAnswers(this)">
          <i class="fa fa-copy"></i> Copy Question Bank Question and Answer (<span id="bannerSelectedCount">0</span>)
        </button>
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
        <button type="button" class="btn-reuse-action" onclick="copyBatchQuestionsAndAnswers(this)">
          <i class="fa fa-copy"></i> Copy Question Bank Question and Answer
        </button>
        <button type="button" class="btn-repo btn-repo-secondary" onclick="clearSelectedQuestions()" style="padding:6px 12px;border-radius:7px;font-size:11.5px;color:#fff;background:rgba(255,255,255,.15);border:none;cursor:pointer;">
          Clear
        </button>
      </div>
    </div>

    <!-- ============== TAB 1 & 2: QUESTIONS LIST CONTAINER ============== -->
    <div id="questionsContainerView">
      <div id="questionsList">
        <div style="text-align:center;padding:50px;color:#94a3b8;">
          <i class="fa fa-spinner fa-spin fa-2x"></i>
          <p style="margin-top:10px;font-size:13px;">Analyzing and retrieving question bank...</p>
        </div>
      </div>
    </div>

    <!-- ============== TAB 3: AI ASSESSMENT SUMMARY VIEW ============== -->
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

<!-- Floating Copy Toast Notification -->
<div id="qbToast" class="qb-toast">
  <i id="qbToastIcon" class="fa fa-check-circle" style="font-size:16px;color:#34d399;"></i>
  <span id="qbToastMsg">Question and answer copied to clipboard!</span>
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
              optsHtml +
              '<div class="qbc-footer">' +
                '<div class="qbc-footer-meta">' +
                  '<span>Subject:</span> <span class="tag-class">' + escapeHtml(q.class_name) + '</span>' +
                  '<span>&bull; Quiz:</span> <span class="tag-quiz">' + escapeHtml(q.quiz_title) + '</span>' +
                  '<span>&bull; ' + escapeHtml(q.school_year) + '</span>' +
                '</div>' +
                '<div class="qbc-footer-actions">' +
                  '<button type="button" class="btn-qbc-reuse" onclick="copyQuestionAndAnswer(' + q.id + ', this)"><i class="fa fa-copy"></i> Copy Question Bank Question and Answer</button>' +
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

    var html = '<div class="cl-grid-3" style="display:grid;grid-template-columns:repeat(3,1fr);gap:14px;margin-bottom:20px;">' +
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
            '<div style="border:1px solid #e2e8f0;border-radius:10px;overflow-x:auto;-webkit-overflow-scrolling:touch;margin-bottom:24px;">' +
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
    window.topMissedQuestionsMap = {};
    if(missed.length === 0){
      html += '<p style="font-size:12px;color:#64748b;font-style:italic;">No critical high-miss questions identified in this evaluation.</p>';
    } else {
      missed.forEach(function(mq, idx){
        window.topMissedQuestionsMap[mq.question_id] = mq;
        html += '<div style="background:#fff;border:1px solid #fecaca;border-left:4px solid #ef4444;border-radius:8px;padding:10px 14px;display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">' +
                  '<div style="flex:1;min-width:240px;">' +
                    '<span style="font-size:11px;font-weight:800;color:#ef4444;">#' + (idx+1) + ' &bull; ' + mq.miss_rate + '% Miss Rate (' + mq.miss_count + '/' + mq.attempts + ' students)</span>' +
                    '<div style="font-size:12.5px;font-weight:700;color:#0f172a;margin-top:2px;">' + escapeHtml(mq.question_text) + '</div>' +
                  '</div>' +
                  '<button type="button" class="btn-qbc-reuse" onclick="copyQuestionAndAnswer(' + mq.question_id + ', this)"><i class="fa fa-copy"></i> Copy Question Bank Question and Answer</button>' +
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

// -- Clipboard Copy System (Direct Question & Answer Copy) --

function copyTextToClipboard(text, onSuccess, onError){
  if (navigator.clipboard && window.isSecureContext) {
    navigator.clipboard.writeText(text).then(function(){
      if (typeof onSuccess === 'function') onSuccess();
    }).catch(function(){
      fallbackCopyText(text, onSuccess, onError);
    });
  } else {
    fallbackCopyText(text, onSuccess, onError);
  }
}

function fallbackCopyText(text, onSuccess, onError){
  try {
    var textArea = document.createElement("textarea");
    textArea.value = text;
    textArea.style.position = "fixed";
    textArea.style.top = "0";
    textArea.style.left = "0";
    textArea.style.width = "2em";
    textArea.style.height = "2em";
    textArea.style.padding = "0";
    textArea.style.border = "none";
    textArea.style.outline = "none";
    textArea.style.boxShadow = "none";
    textArea.style.background = "transparent";
    textArea.style.opacity = "0";
    document.body.appendChild(textArea);
    textArea.focus();
    textArea.select();
    var success = document.execCommand('copy');
    document.body.removeChild(textArea);
    if (success) {
      if (typeof onSuccess === 'function') onSuccess();
    } else {
      if (typeof onError === 'function') onError();
    }
  } catch (err) {
    if (typeof onError === 'function') onError(err);
  }
}

function showQbToast(msg, isSuccess){
  var toast = $('#qbToast');
  if(!toast.length){
    $('body').append('<div id="qbToast" class="qb-toast"><i id="qbToastIcon" class="fa fa-check-circle" style="font-size:16px;"></i> <span id="qbToastMsg"></span></div>');
    toast = $('#qbToast');
  }
  var icon = isSuccess === false ? 'fa-exclamation-circle' : 'fa-check-circle';
  var iconColor = isSuccess === false ? '#f87171' : '#34d399';
  $('#qbToastIcon').attr('class', 'fa ' + icon).css('color', iconColor);
  $('#qbToastMsg').text(msg);
  toast.addClass('show');

  if(window._qbToastTimer) clearTimeout(window._qbToastTimer);
  window._qbToastTimer = setTimeout(function(){
    toast.removeClass('show');
  }, 2800);
}

function formatQuestionForClipboard(q, num){
  var lines = [];
  var qNum = (typeof num === 'number' && num > 0) ? num + '. ' : '';
  lines.push(qNum + 'Question: ' + (q.question_text || '').trim());

  if (Array.isArray(q.options) && q.options.length > 0) {
    var letters = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'J'];
    q.options.forEach(function(opt, idx){
      var optStr = String(opt || '').trim();
      if (!optStr) return;
      if (/^[A-Za-z][\.\)]\s*/.test(optStr)) {
        lines.push('   ' + optStr);
      } else {
        var letter = (idx < letters.length) ? letters[idx] : String(idx + 1);
        lines.push('   ' + letter + '. ' + optStr);
      }
    });
  }

  if (q.correct_answer && String(q.correct_answer).trim() !== '') {
    lines.push('Answer: ' + String(q.correct_answer).trim());
  }

  if (q.explanation && String(q.explanation).trim() !== '') {
    lines.push('Explanation: ' + String(q.explanation).trim());
  }

  return lines.join('\n');
}

function copyQuestionAndAnswer(qid, btn){
  var q = allQuestions.find(function(item){ return String(item.id) === String(qid); });
  if(!q && window.topMissedQuestionsMap && window.topMissedQuestionsMap[qid]){
    q = window.topMissedQuestionsMap[qid];
  }
  if(!q){
    showQbToast('Question data not found.', false);
    return;
  }

  var formattedText = formatQuestionForClipboard(q);

  copyTextToClipboard(formattedText, function(){
    if(btn){
      var origHtml = btn.innerHTML;
      btn.innerHTML = '<i class="fa fa-check"></i> Copied!';
      btn.style.background = '#059669';
      btn.style.color = '#fff';
      setTimeout(function(){
        btn.innerHTML = origHtml;
        btn.style.background = '';
        btn.style.color = '';
      }, 2000);
    }
    showQbToast('Question and answer copied to clipboard! You can now paste (Ctrl+V) it anywhere.');
  }, function(){
    showQbToast('Failed to copy. Please allow clipboard permissions.', false);
  });
}

function copyBatchQuestionsAndAnswers(btn){
  if(selectedQuestionIds.size === 0){
    showQbToast('Please select at least one question using the checkboxes first.', false);
    return;
  }

  var selectedList = [];
  selectedQuestionIds.forEach(function(qid){
    var found = allQuestions.find(function(item){ return String(item.id) === String(qid); });
    if(found) selectedList.push(found);
  });

  if(selectedList.length === 0){
    showQbToast('No selected questions found.', false);
    return;
  }

  var textParts = selectedList.map(function(q, idx){
    return formatQuestionForClipboard(q, idx + 1);
  });

  var fullText = textParts.join('\n\n');

  copyTextToClipboard(fullText, function(){
    if(btn){
      var origHtml = btn.innerHTML;
      btn.innerHTML = '<i class="fa fa-check"></i> Copied ' + selectedList.length + ' Questions!';
      btn.style.background = '#059669';
      btn.style.color = '#fff';
      setTimeout(function(){
        btn.innerHTML = origHtml;
        btn.style.background = '';
        btn.style.color = '';
      }, 2000);
    }
    showQbToast('Copied ' + selectedList.length + ' question(s) & answers to clipboard! You can now paste (Ctrl+V) them.');
  }, function(){
    showQbToast('Failed to copy. Please allow clipboard permissions.', false);
  });
}

// Aliases for compatibility
function openReuseModalSingle(qid){
  copyQuestionAndAnswer(qid);
}

function openReuseModalBatch(){
  copyBatchQuestionsAndAnswers();
}

function escapeHtml(text) {
  if(text === null || text === undefined) return '';
  var map = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' };
  return String(text).replace(/[&<>"']/g, function(m) { return map[m]; });
}

</script>
</body>
</html>
