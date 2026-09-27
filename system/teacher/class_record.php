<?php
include_once __DIR__ . '/../includes/session.php';
include_once __DIR__ . '/../includes/conn.php';
include_once __DIR__ . '/../includes/programs.php';


if (!in_array(strtoupper($user['user_group'] ?? ''), ['TEACHER', 'ADMIN'])) {
    header('Location: ' . cenlearn_base_url() . '/dashboard');
    exit;
}

$tc = $conn->real_escape_string($user['user_code']);
$initials = $user['initials'] ?? (strtoupper(substr($user['first_name'] ?? 'T',0,1).substr($user['last_name'] ?? 'U',0,1)) ?: 'TC');
$displayName = $user['display_name'] ?? (trim(($user['first_name'] ?? '') . ' ' . ($user['last_name'] ?? '')) ?: ($user['user_code'] ?? 'Teacher'));

if (!function_exists('cenlearn_get_exact_subject_code')) {
    function cenlearn_get_exact_subject_code($c) {
        $rawSubj   = trim(preg_replace('/\s+/', ' ', (string)($c['subject'] ?? '')));
        $className = trim((string)($c['class_name'] ?? ''));
        $catSubj   = trim(preg_replace('/\s+/', ' ', (string)($c['cat_subject'] ?? '')));
        $catCode   = trim((string)($c['cat_class_code'] ?? ''));

        // 1. If subject column contains a distinct subject code (not matching class title)
        if (!empty($rawSubj) && strcasecmp($rawSubj, $className) !== 0) {
            return $rawSubj;
        }
        // 2. If master catalog subject exists and is not the class title
        if (!empty($catSubj) && strcasecmp($catSubj, $className) !== 0) {
            return $catSubj;
        }
        // 3. If master catalog has an official subject code (e.g. CAP02, ADV03, GEC109)
        if (!empty($catCode)) {
            return $catCode;
        }
        // 4. Fallback: strip section suffix (e.g. CAP02-A -> CAP02)
        $base = preg_replace('/-[A-Za-z0-9]+$/', '', (string)($c['class_code'] ?? ''));
        return !empty($base) ? $base : ($c['class_code'] ?? '');
    }
}

// Fetch all active classes for this teacher with student counts and catalog details
$classesQ = $conn->query("
    SELECT c.*, 
           COALESCE(cm.student_count, 0) AS student_count,
           cat.subject AS cat_subject,
           cat.class_code AS cat_class_code
    FROM classes c
    LEFT JOIN (
        SELECT cm.class_id, COUNT(DISTINCT cm.user_code) AS student_count 
        FROM class_members cm
        JOIN users u ON cm.user_code = u.user_code
        WHERE (u.user_group = 'STUDENT' OR u.user_group IS NULL OR u.user_group = '')
          AND cm.user_code != '$tc'
        GROUP BY cm.class_id
    ) cm ON cm.class_id = c.id
    LEFT JOIN classes cat ON cat.is_subject_only = 1 
                         AND cat.teacher_code = c.teacher_code 
                         AND (
                             UPPER(TRIM(cat.class_name)) = UPPER(TRIM(c.class_name))
                             OR (c.subject IS NOT NULL AND c.subject != '' AND UPPER(TRIM(cat.subject)) = UPPER(TRIM(c.subject)))
                             OR (c.subject IS NOT NULL AND c.subject != '' AND UPPER(TRIM(cat.class_code)) = UPPER(TRIM(c.subject)))
                             OR UPPER(TRIM(c.class_code)) LIKE CONCAT(UPPER(TRIM(cat.class_code)), '%')
                         )
    WHERE c.teacher_code = '$tc' 
      AND (c.is_archived = 0 OR c.is_archived IS NULL) 
      AND (c.is_subject_only = 0 OR c.is_subject_only IS NULL)
    GROUP BY c.id 
    ORDER BY CAST(NULLIF(c.year_level, '') AS UNSIGNED) DESC, c.year_level DESC, c.section ASC, c.class_name ASC
");

$classRows = [];
if ($classesQ) {
    while ($r = $classesQ->fetch_assoc()) {
        $classRows[] = $r;
    }
}
$totalClasses = count($classRows);
$totalUniqueStudents = (int)($conn->query("SELECT COUNT(DISTINCT cm.user_code) AS c FROM class_members cm JOIN classes c ON cm.class_id=c.id LEFT JOIN users u ON cm.user_code=u.user_code WHERE c.teacher_code='$tc' AND (u.user_group='STUDENT' OR u.user_group IS NULL OR u.user_group='') AND cm.user_code != c.teacher_code AND (c.is_archived=0 OR c.is_archived IS NULL) AND (c.is_subject_only=0 OR c.is_subject_only IS NULL)")->fetch_assoc()['c'] ?? 0);

// Summary of columns/grades for each class
$classSummary = [];
$totalGradedCols = 0;
foreach ($classRows as $c) {
    $cid = (int)$c['id'];
    $colCount = (int)($conn->query("SELECT COUNT(*) AS n FROM class_record_columns WHERE class_id=$cid")->fetch_assoc()['n'] ?? 0);
    $scoredCount = (int)($conn->query("SELECT COUNT(DISTINCT s.student_code) AS n FROM class_record_scores s JOIN class_record_columns col ON s.column_id=col.id WHERE col.class_id=$cid AND s.score IS NOT NULL")->fetch_assoc()['n'] ?? 0);
    $classSummary[$cid] = ['columns' => $colCount, 'scored_students' => $scoredCount];
    $totalGradedCols += $colCount;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>CenLearn — Subject Class Records</title>
  <link rel="stylesheet" href="bower_components/bootstrap/dist/css/bootstrap.min.css">
  <link rel="stylesheet" href="bower_components/font-awesome/css/font-awesome.min.css">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="dist/css/cenlearn.css">
  <style>
    *, *::before, *::after { box-sizing: border-box; }
    html, body { margin: 0; padding: 0; overflow-x: hidden; }
    body { font-family: 'Inter', sans-serif; background: #f0f4f8; color: #1e293b; -webkit-font-smoothing: antialiased; }

    /* ── Sidebar ── */
    .t-sidebar {
      position: fixed; top: 0; left: 0; width: 240px; height: 100vh;
      background: linear-gradient(180deg, #0f2027 0%, #203a43 55%, #2c5364 100%);
      display: flex; flex-direction: column; z-index: 200;
      transition: transform .25s cubic-bezier(.4,0,.2,1);
      transform: translateX(-240px);
    }
    .t-sidebar.open { transform: translateX(0); }
    @media(min-width: 901px) { .t-sidebar { transform: translateX(0); } }

    .sb-brand { padding: 18px 18px 14px; border-bottom: 1px solid rgba(255,255,255,.07); }
    .sb-logo {
      width: 34px; height: 34px; border-radius: 8px;
      background: linear-gradient(135deg, #10b981, #059669);
      display: inline-flex; align-items: center; justify-content: center;
      margin-bottom: 6px; box-shadow: 0 3px 10px rgba(16,185,129,.35);
    }
    .sb-logo i { color: #fff; font-size: 15px; }
    .sb-brand h2 { color: #fff; font-size: 16px; font-weight: 800; margin: 0; }
    .sb-brand h2 span { color: #10b981; }
    .sb-brand p { color: rgba(255,255,255,.3); font-size: 9.5px; margin: 2px 0 0; }

    .sb-nav { flex: 1; padding: 10px 0; overflow-y: auto; }
    .sb-nav-sec { padding: 8px 18px 4px; font-size: 9px; font-weight: 700; color: rgba(255,255,255,.22); letter-spacing: 1.5px; text-transform: uppercase; }
    .sb-nav ul { list-style: none; margin: 0; padding: 0; }
    .sb-nav li a {
      display: flex; align-items: center; gap: 10px; padding: 9px 18px;
      color: rgba(255,255,255,.55); text-decoration: none; font-size: 12.5px; font-weight: 500;
      transition: all .18s; border-left: 3px solid transparent;
    }
    .sb-nav li a:hover { background: rgba(255,255,255,.06); color: #fff; }
    .sb-nav li.active a { background: rgba(16,185,129,.15); color: #fff; border-left-color: #10b981; font-weight: 600; }
    .sb-nav li a i { width: 16px; text-align: center; font-size: 13px; }

    .sb-footer { padding: 12px 18px; border-top: 1px solid rgba(255,255,255,.07); }
    .sb-user { display: flex; align-items: center; gap: 10px; margin-bottom: 8px; }
    .sb-av {
      width: 32px; height: 32px; border-radius: 8px;
      background: linear-gradient(135deg, #10b981, #059669);
      display: flex; align-items: center; justify-content: center;
      font-size: 12px; font-weight: 800; color: #fff; flex-shrink: 0;
    }
    .sb-meta strong { display: block; color: #fff; font-size: 11.5px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 140px; }
    .sb-meta span { color: rgba(255,255,255,.38); font-size: 9.5px; }
    .sb-out {
      display: flex; align-items: center; justify-content: center; gap: 6px;
      padding: 7px; width: 100%; background: rgba(255,255,255,.06);
      color: rgba(255,255,255,.55); border: 1px solid rgba(255,255,255,.1);
      border-radius: 6px; font-size: 11.5px; font-weight: 500; text-decoration: none; transition: all .18s;
    }
    .sb-out:hover { background: rgba(255,255,255,.12); color: #fff; }

    /* ── Main Layout ── */
    .t-main { margin-left: 0; min-height: 100vh; display: flex; flex-direction: column; transition: margin 0s; }
    @media(min-width: 901px) { .t-main { margin-left: 240px; } }

    .t-topbar {
      background: #fff; padding: 0 28px; height: 62px;
      display: flex; align-items: center; justify-content: space-between;
      border-bottom: 1px solid #e2e8f0; position: sticky; top: 0; z-index: 50;
      box-shadow: 0 1px 4px rgba(0,0,0,.04);
    }
    .t-topbar h3 { font-size: 16px; font-weight: 700; color: #0f172a; margin: 0; }
    .t-topbar p { font-size: 12px; color: #64748b; margin: 0; }
    .t-content { padding: 22px 28px 48px; flex: 1; }

    /* Top Stats Card - Small, auto-fit, 3 cols */
    .top-stats-card {
      background: #ffffff;
      border: 1.5px solid #e2e8f0;
      border-radius: 12px;
      padding: 12px 18px;
      display: grid;
      grid-template-columns: repeat(3, 1fr);
      margin-bottom: 16px;
      box-shadow: 0 3px 14px rgba(0, 0, 0, 0.02);
    }
    .stat-item {
      display: flex;
      align-items: center;
      gap: 12px;
    }
    .stat-item:not(:last-child) {
      border-right: 1px solid #f1f5f9;
      padding-right: 12px;
    }
    .stat-item:not(:first-child) {
      padding-left: 12px;
    }
    .stat-circle {
      width: 38px;
      height: 38px;
      border-radius: 10px;
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 16px;
      flex-shrink: 0;
    }
    .stat-info {
      display: flex;
      flex-direction: column;
    }
    .stat-info span {
      font-size: 11px;
      font-weight: 600;
      color: #64748b;
      text-transform: uppercase;
      letter-spacing: 0.3px;
    }
    .stat-info strong {
      font-size: 18px;
      font-weight: 800;
      line-height: 1.15;
    }

    /* Search & Filter Bar */
    .filter-bar-row {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 12px;
      margin-bottom: 16px;
      flex-wrap: wrap;
    }
    .search-box-modern {
      position: relative;
      flex: 1;
      min-width: 260px;
    }
    .search-box-modern i {
      position: absolute;
      left: 14px;
      top: 50%;
      transform: translateY(-50%);
      color: #94a3b8;
      font-size: 13px;
    }
    .search-box-modern input {
      width: 100%;
      height: 42px;
      padding: 8px 14px 8px 38px;
      border: 1.5px solid #e2e8f0;
      border-radius: 10px;
      font-size: 13px;
      font-family: 'Inter', sans-serif;
      background: #ffffff;
      color: #1e293b;
      outline: none;
      transition: all 0.15s ease;
    }
    .search-box-modern input:focus {
      border-color: #10b981;
      box-shadow: 0 0 0 3px rgba(16, 185, 129, 0.12);
    }

    /* ── Horizontal Class Row Cards (Auto-fit & Responsive) ── */
    .cr-list { display: flex; flex-direction: column; gap: 8px; }
    .class-row-card {
      background: #ffffff;
      border: 1px solid #e2e8f0;
      border-radius: 14px;
      padding: 12px 18px;
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 16px;
      box-shadow: 0 2px 8px rgba(15, 23, 42, 0.03);
      transition: all 0.18s cubic-bezier(0.4, 0, 0.2, 1);
    }
    .class-row-card:hover {
      transform: translateY(-2px);
      box-shadow: 0 8px 24px rgba(37, 99, 235, 0.08), 0 2px 6px rgba(15, 23, 42, 0.04);
      border-color: #cbd5e1;
    }
    .crc-left {
      display: flex;
      align-items: center;
      gap: 16px;
      min-width: 0;
      flex: 1;
    }
    .crc-icon {
      width: 46px;
      height: 46px;
      min-width: 46px;
      border-radius: 12px;
      background: linear-gradient(135deg, #1d4ed8 0%, #3b82f6 100%);
      display: flex;
      align-items: center;
      justify-content: center;
      color: #ffffff;
      font-size: 19px;
      flex-shrink: 0;
      box-shadow: 0 4px 12px rgba(37, 99, 235, 0.25);
    }
    .crc-info {
      min-width: 0;
      flex: 1;
    }
    .crc-title {
      font-size: 14.5px;
      font-weight: 800;
      color: #0f2744;
      margin: 0 0 5px 0;
      letter-spacing: -0.1px;
      line-height: 1.25;
      text-transform: uppercase;
      white-space: nowrap;
      overflow: hidden;
      text-overflow: ellipsis;
    }
    .crc-meta-row {
      display: flex;
      align-items: center;
      gap: 12px;
      flex-wrap: wrap;
      row-gap: 6px;
    }
    .meta-item-box {
      display: inline-flex;
      align-items: center;
      gap: 8px;
    }
    .meta-item-box i { font-size: 13.5px; }
    .meta-text-stack {
      display: flex;
      flex-direction: column;
    }
    .meta-text-stack .meta-val {
      font-weight: 800;
      font-size: 12px;
      color: #0f172a;
      line-height: 1.15;
    }
    .meta-text-stack .meta-sub {
      font-size: 9.5px;
      font-weight: 500;
      color: #64748b;
      line-height: 1.1;
      margin-top: 1px;
    }
    .meta-v-divider {
      width: 1px;
      height: 20px;
      background: #e2e8f0;
      display: inline-block;
      flex-shrink: 0;
    }
    .code-badge-green {
      background: #ecfdf5;
      color: #047857;
      font-size: 11.5px;
      font-weight: 700;
      padding: 4px 10px;
      border-radius: 7px;
      font-family: 'Inter', sans-serif;
      cursor: pointer;
      border: 1px solid #a7f3d0;
      transition: all 0.15s ease;
      display: inline-flex;
      align-items: center;
      gap: 5px;
      line-height: 1.2;
    }
    .code-badge-green:hover {
      background: #d1fae5;
      border-color: #6ee7b7;
      color: #065f46;
      transform: translateY(-1px);
    }
    .student-badge-blue {
      background: #eff6ff;
      color: #1d4ed8;
      font-size: 11.5px;
      font-weight: 700;
      padding: 4px 10px;
      border-radius: 7px;
      border: 1px solid #bfdbfe;
      display: inline-flex;
      align-items: center;
      gap: 5px;
      line-height: 1.2;
    }
    .score-badge-purple {
      background: #f5f3ff;
      color: #6d28d9;
      font-size: 11.5px;
      font-weight: 700;
      padding: 4px 10px;
      border-radius: 7px;
      border: 1px solid #ddd6fe;
      display: inline-flex;
      align-items: center;
      gap: 5px;
      line-height: 1.2;
    }

    .crc-actions {
      display: flex;
      align-items: center;
      gap: 8px;
      flex-shrink: 0;
    }
    .crc-btn {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      gap: 6px;
      padding: 7px 16px;
      border-radius: 8px;
      font-size: 12.5px;
      font-weight: 700;
      font-family: 'Inter', sans-serif;
      text-decoration: none;
      cursor: pointer;
      transition: all 0.15s ease-in-out;
      border: none;
      min-height: 34px;
      white-space: nowrap;
    }
    .crc-btn:hover { text-decoration: none; transform: translateY(-1px); }
    .crc-btn.open-btn {
      background: #059669;
      color: #ffffff;
      box-shadow: 0 3px 10px rgba(5, 150, 105, 0.25);
    }
    .crc-btn.open-btn:hover {
      background: #047857;
      box-shadow: 0 5px 15px rgba(5, 150, 105, 0.35);
      color: #ffffff;
    }
    .crc-btn.view-btn {
      border: 1px solid #e2e8f0;
      background: #f8fafc;
      color: #475569;
    }
    .crc-btn.view-btn:hover {
      background: #f1f5f9;
      color: #0f172a;
    }

    /* ── Empty State ── */
    .empty-state {
      text-align: center;
      padding: 60px 24px;
      background: #fff;
      border-radius: 16px;
      border: 1px solid #e2e8f0;
      box-shadow: 0 4px 16px rgba(0,0,0,.03);
    }
    .empty-icon {
      width: 70px; height: 70px; border-radius: 50%;
      background: linear-gradient(135deg, rgba(16,185,129,.08), rgba(16,185,129,.03));
      border: 2px dashed rgba(16,185,129,.22);
      display: flex; align-items: center; justify-content: center;
      margin: 0 auto 16px;
    }
    .empty-icon i { font-size: 28px; color: rgba(16,185,129,.5); }
    .empty-state h5 { font-size: 16px; font-weight: 700; color: #374151; margin: 0 0 6px; }
    .empty-state p { font-size: 12.5px; color: #94a3b8; margin: 0 0 18px; }

    footer.t-footer {
      text-align: center; padding: 14px; font-size: 11px;
      color: #94a3b8; border-top: 1px solid #e2e8f0; background: #fff;
    }

    /* ── Responsive Adjustments ── */
    @media (max-width: 860px) {
      .top-stats-card {
        grid-template-columns: repeat(3, 1fr) !important;
        gap: 6px !important;
        padding: 10px 8px !important;
      }
      .stat-item {
        flex-direction: column !important;
        text-align: center !important;
        gap: 4px !important;
        padding: 0 !important;
        border: none !important;
      }
      .stat-circle {
        width: 32px !important;
        height: 32px !important;
        font-size: 13px !important;
        margin: 0 auto !important;
      }
      .stat-info span { font-size: 9.5px !important; }
      .stat-info strong { font-size: 15px !important; }
      .class-row-card { padding: 12px 14px; gap: 12px; }
      .crc-icon { width: 40px; height: 40px; min-width: 40px; font-size: 17px; }
      .crc-title { font-size: 13.5px; }
      .meta-v-divider { display: none; }
    }

    @media (max-width: 620px) {
      .t-topbar { padding: 8px 14px !important; height: auto !important; min-height: 52px !important; }
      .t-content { padding: 14px 12px 40px !important; }
      .class-row-card {
        flex-direction: column;
        align-items: flex-start;
        gap: 12px;
        padding: 12px 14px;
      }
      .crc-left { width: 100%; align-items: flex-start; }
      .crc-actions {
        width: 100%;
        border-top: 1px dashed #f1f5f9;
        padding-top: 8px;
        margin-top: 2px;
      }
      .crc-btn.open-btn, .crc-btn.view-btn {
        flex: 1;
        justify-content: center;
      }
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
      <li><a href="dashboard"><i class="fa fa-th-large"></i> Dashboard</a></li>
      <li><a href="classes"><i class="fa fa-book"></i> Classes</a></li>
      <li class="active"><a href="class_record"><i class="fa fa-table"></i> Class Record</a></li>
      <li><a href="quizzes"><i class="fa fa-question-circle"></i> Quizzes</a></li>
      <li><a href="assignments"><i class="fa fa-tasks"></i> Assignments</a></li>
      <li><a href="attendance"><i class="fa fa-calendar-check-o"></i> Attendance</a></li>
      <li><a href="subject_repository"><i class="fa fa-archive"></i> Past Subject Repository</a></li>
    </ul>
    <?php if(strtoupper($user['user_group'] ?? '') === 'ADMIN'): ?>
    <div class="sb-nav-sec" style="margin-top:16px;color:#fcd34d;"><i class="fa fa-shield"></i> Department Head</div>
    <ul>
      <li><a href="dept_overview"><i class="fa fa-tachometer"></i> Department Overview</a></li>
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
    <div style="display:flex;align-items:center;gap:12px;">
      <button class="cl-hamburger" onclick="openSidebar()" aria-label="Menu"><i class="fa fa-bars"></i></button>
      <div>
        <h3>Subject Class Records</h3>
        <p>View, grade, and record attendance and scores across your classes</p>
      </div>
    </div>
    <div style="display:flex;align-items:center;gap:8px;">
      <a href="classes" style="display:inline-flex;align-items:center;gap:6px;padding:8px 14px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;font-size:12.5px;font-weight:600;color:#475569;text-decoration:none;">
        <i class="fa fa-arrow-left"></i> Back to Classes
      </a>
    </div>
  </header>

  <div class="t-content">
    <!-- Top Stats Card -->
    <div class="top-stats-card">
      <div class="stat-item">
        <div class="stat-circle" style="background:#dcfce7; color:#10b981;"><i class="fa fa-table"></i></div>
        <div class="stat-info">
          <span>Active Records</span>
          <strong style="color:#10b981;"><?php echo $totalClasses; ?></strong>
        </div>
      </div>
      <div class="stat-item">
        <div class="stat-circle" style="background:#dbeafe; color:#3b82f6;"><i class="fa fa-users"></i></div>
        <div class="stat-info">
          <span>Total Students</span>
          <strong style="color:#3b82f6;"><?php echo $totalUniqueStudents; ?></strong>
        </div>
      </div>
      <div class="stat-item">
        <div class="stat-circle" style="background:#f3e8ff; color:#8b5cf6;"><i class="fa fa-check-square-o"></i></div>
        <div class="stat-info">
          <span>Graded Columns</span>
          <strong style="color:#8b5cf6;"><?php echo $totalGradedCols; ?></strong>
        </div>
      </div>
    </div>

    <!-- Search / Filter Bar -->
    <div class="filter-bar-row">
      <div class="search-box-modern">
        <i class="fa fa-search"></i>
        <input type="text" id="crSearch" placeholder="Search class records by subject, code, or course..." oninput="filterCards()">
      </div>
      <span style="font-size:13px; color:#64748b; font-weight:500;" id="visibleCount"><?php echo $totalClasses; ?> record<?php echo $totalClasses!==1?'s':''; ?></span>
    </div>

    <!-- Class Record List -->
    <?php if(!empty($classRows)): ?>
    <div class="cr-list" id="crGrid">
      <?php foreach($classRows as $i => $c):
        $sc = max(0, (int)$c['student_count']);
        $cid = (int)$c['id'];
        $sum = $classSummary[$cid] ?? ['columns' => 0, 'scored_students' => 0];
        $exactSubjCode = cenlearn_get_exact_subject_code($c);
      ?>
      <div class="class-row-card" data-name="<?php echo strtolower(htmlspecialchars($c['class_name'].' '.$exactSubjCode.' '.$c['class_code'].' '.($c['program_code']??'').' '.($c['section']??''))); ?>">
        <div class="crc-left">
          <div class="crc-icon">
            <i class="fa fa-table"></i>
          </div>
          <div class="crc-info">
            <h5 class="crc-title"><?php echo htmlspecialchars($c['class_name']); ?></h5>
            <div class="crc-meta-row">
              <div class="meta-item-box">
                <i class="fa fa-graduation-cap" style="color:#2563eb;"></i>
                <div class="meta-text-stack">
                  <span class="meta-val"><?php echo htmlspecialchars($c['program_code'] ?: 'N/A'); ?></span>
                  <span class="meta-sub">Course</span>
                </div>
              </div>

              <span class="meta-v-divider"></span>

              <div class="meta-item-box">
                <i class="fa fa-calendar-o" style="color:#475569;"></i>
                <div class="meta-text-stack">
                  <span class="meta-val">Year <?php echo $c['year_level'] ?: '1'; ?> - Sec <?php echo htmlspecialchars($c['section'] ?: 'A'); ?></span>
                  <span class="meta-sub">Year &amp; Section</span>
                </div>
              </div>

              <?php if(!empty($exactSubjCode)): ?>
              <span class="meta-v-divider"></span>
              <span class="code-badge-green" onclick="navigator.clipboard.writeText('<?php echo htmlspecialchars(addslashes($exactSubjCode)); ?>'); alert('Subject code copied: <?php echo htmlspecialchars(addslashes($exactSubjCode)); ?>');" title="Click to copy exact subject code">
                <i class="fa fa-book"></i> Subject Code: <?php echo htmlspecialchars($exactSubjCode); ?>
              </span>
              <?php endif; ?>

              <span class="meta-v-divider"></span>
              <span class="student-badge-blue">
                <i class="fa fa-users"></i> <?php echo $sc; ?> student<?php echo $sc!==1?'s':''; ?>
              </span>

              <?php if($sum['columns'] > 0): ?>
              <span class="meta-v-divider"></span>
              <span class="score-badge-purple">
                <i class="fa fa-check-circle"></i> <?php echo $sum['columns']; ?> graded column<?php echo $sum['columns']!==1?'s':''; ?>
              </span>
              <?php endif; ?>
            </div>
          </div>
        </div>

        <div class="crc-actions">
          <a href="class_record_detail?id=<?php echo $cid; ?>" class="crc-btn open-btn">
            <i class="fa fa-table"></i> Open Record <i class="fa fa-chevron-right" style="font-size:10px;margin-left:2px;"></i>
          </a>
          <a href="class_view?id=<?php echo $cid; ?>" class="crc-btn view-btn">
            <i class="fa fa-folder-open"></i> Class
          </a>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
    <?php else: ?>
    <div class="empty-state">
      <div class="empty-icon"><i class="fa fa-table"></i></div>
      <h5>No active class records</h5>
      <p>Sync your classes from TechnoPal to start managing class records and grades.</p>
      <a href="classes" style="display:inline-flex;align-items:center;gap:7px;padding:9px 20px;background:linear-gradient(135deg,#10b981,#059669);color:#fff;border-radius:10px;font-size:13px;font-weight:600;text-decoration:none;box-shadow:0 3px 10px rgba(16,185,129,.25);">
        <i class="fa fa-book"></i> Go to Classes
      </a>
    </div>
    <?php endif; ?>

  </div>
  <footer class="t-footer">CenLearn</footer>
</div>

<script src="bower_components/jquery/dist/jquery.min.js"></script>
<script src="bower_components/bootstrap/dist/js/bootstrap.min.js"></script>
<script>
function filterCards() {
  var q = (document.getElementById('crSearch').value || '').toLowerCase().trim();
  var cards = document.querySelectorAll('#crGrid .class-row-card');
  var visible = 0;
  cards.forEach(function(card) {
    var match = !q || card.dataset.name.includes(q);
    card.style.display = match ? 'flex' : 'none';
    if (match) visible++;
  });
  var el = document.getElementById('visibleCount');
  if (el) el.textContent = visible + ' record' + (visible !== 1 ? 's' : '');
}

function openSidebar() {
  document.getElementById('sidebar').classList.add('open');
  document.getElementById('sidebarOverlay').classList.add('active');
}
function closeSidebar() {
  document.getElementById('sidebar').classList.remove('open');
  document.getElementById('sidebarOverlay').classList.remove('active');
}
</script>
</body>
</html>
