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

// Pre-load available academic years with subject & student counts
$initialAyMap = [];
$ayQ = $conn->query("
    SELECT c.school_year, c.year_level, 
           COUNT(DISTINCT c.id) AS subjects_count,
           COUNT(DISTINCT cm.user_code) AS students_count
    FROM classes c
    LEFT JOIN class_members cm ON c.id = cm.class_id
    WHERE c.school_year IS NOT NULL AND TRIM(c.school_year) != ''
      AND (c.is_subject_only = 0 OR c.is_subject_only IS NULL)
    GROUP BY c.school_year, c.year_level
    ORDER BY c.school_year DESC, c.year_level ASC
");

if ($ayQ) {
    while ($r = $ayQ->fetch_assoc()) {
        $sy = trim($r['school_year']);
        $yl = intval($r['year_level']);
        if (!isset($initialAyMap[$sy])) {
            $initialAyMap[$sy] = [
                'school_year'    => $sy,
                'total_subjects' => 0,
                'total_students' => 0,
                'year_levels'    => [
                    1 => ['subjects' => 0, 'students' => 0],
                    2 => ['subjects' => 0, 'students' => 0],
                    3 => ['subjects' => 0, 'students' => 0],
                    4 => ['subjects' => 0, 'students' => 0],
                ]
            ];
        }
        if ($yl >= 1 && $yl <= 4) {
            $initialAyMap[$sy]['year_levels'][$yl]['subjects'] = intval($r['subjects_count']);
            $initialAyMap[$sy]['year_levels'][$yl]['students'] = intval($r['students_count']);
        }
        $initialAyMap[$sy]['total_subjects'] += intval($r['subjects_count']);
    }
}

// Compute total distinct students per academic year
foreach ($initialAyMap as $sy => &$data) {
    $syEsc = $conn->real_escape_string($sy);
    $stTotQ = $conn->query("
        SELECT COUNT(DISTINCT cm.user_code) AS total_students
        FROM classes c
        JOIN class_members cm ON c.id = cm.class_id
        WHERE c.school_year = '$syEsc'
          AND (c.is_subject_only = 0 OR c.is_subject_only IS NULL)
    ");
    $data['total_students'] = $stTotQ ? intval($stTotQ->fetch_assoc()['total_students'] ?? 0) : 0;
}
unset($data);

// Summary Institutional Statistics
$globalStatsQ = $conn->query("
    SELECT 
        COUNT(DISTINCT c.id) AS total_subjects,
        COUNT(DISTINCT cm.user_code) AS total_students,
        COUNT(DISTINCT c.teacher_code) AS total_faculty,
        COUNT(DISTINCT CASE WHEN c.school_year IS NOT NULL AND TRIM(c.school_year)!='' THEN c.school_year END) AS total_academic_years
    FROM classes c
    LEFT JOIN class_members cm ON c.id = cm.class_id
    WHERE (c.is_subject_only = 0 OR c.is_subject_only IS NULL)
");
$globalStats = $globalStatsQ ? $globalStatsQ->fetch_assoc() : [];
$statTotalSubs    = intval($globalStats['total_subjects'] ?? 0);
$statTotalStus    = intval($globalStats['total_students'] ?? 0);
$statTotalFaculty = intval($globalStats['total_faculty'] ?? 0);
$statTotalAYs     = intval($globalStats['total_academic_years'] ?? count($initialAyMap));

$academicYearsList = array_values($initialAyMap);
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

    /* Main Layout */
    .t-main{margin-left:0;min-height:100vh;display:flex;flex-direction:column;}
    @media(min-width:901px){.t-main{margin-left:240px;}}
    .t-topbar{background:#fff;padding:0 28px;height:62px;display:flex;align-items:center;justify-content:space-between;border-bottom:1px solid #e2e8f0;position:sticky;top:0;z-index:50;box-shadow:0 1px 4px rgba(0,0,0,.04);gap:12px;flex-wrap:wrap;}
    .t-topbar h3{font-size:16px;font-weight:700;color:#0f172a;margin:0;}
    .t-topbar p{font-size:12px;color:#64748b;margin:0;}
    .t-content{padding:24px 28px 52px;flex:1;max-width:1380px;margin:0 auto;width:100%;box-sizing:border-box;}

    /* Top Stats */
    .top-stats-card{background:#fff;border:1.5px solid #e2e8f0;border-radius:12px;padding:12px 18px;display:grid;grid-template-columns:repeat(4,1fr);margin-bottom:18px;box-shadow:0 3px 14px rgba(0,0,0,.02);gap:8px;}
    .stat-item{display:flex;align-items:center;gap:12px;min-width:0;}
    .stat-item:not(:last-child){border-right:1px solid #f1f5f9;padding-right:14px;}
    .stat-item:not(:first-child){padding-left:14px;}
    .stat-circle{width:38px;height:38px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:15px;flex-shrink:0;}
    .stat-info span{display:block;font-size:11.5px;font-weight:600;color:#64748b;}
    .stat-info strong{font-size:18px;font-weight:800;line-height:1.2;}

    /* ══════ ACADEMIC YEAR SELECTOR TOOLBAR ══════ */
    .ay-selector-card{
      background:#fff;
      border:1.5px solid #e2e8f0;
      border-radius:14px;
      padding:16px 20px;
      margin-bottom:20px;
      box-shadow:0 2px 10px rgba(15,23,42,.02);
    }
    .ay-selector-header{
      display:flex;
      align-items:center;
      justify-content:space-between;
      margin-bottom:12px;
      flex-wrap:wrap;
      gap:8px;
    }
    .ay-selector-title{
      display:flex;
      align-items:center;
      gap:8px;
      font-size:14px;
      font-weight:800;
      color:#0f172a;
    }
    .ay-selector-title i{
      color:#10b981;
      font-size:15px;
    }
    .ay-dropdown-wrap{
      display:flex;
      align-items:center;
      gap:14px;
      flex-wrap:wrap;
    }
    .ay-select-box{
      position:relative;
      flex:1;
      max-width:540px;
      min-width:280px;
    }
    .ay-select-box i.ay-select-icon{
      position:absolute;
      left:14px;
      top:50%;
      transform:translateY(-50%);
      color:#059669;
      font-size:15px;
      pointer-events:none;
      z-index:2;
    }
    .ay-select-dropdown{
      width:100%;
      padding:11px 40px 11px 42px;
      border:2px solid #cbd5e1;
      border-radius:12px;
      font-size:13.5px;
      font-weight:700;
      font-family:'Inter',sans-serif;
      color:#0f172a;
      background:#fff;
      appearance:none;
      -webkit-appearance:none;
      -moz-appearance:none;
      cursor:pointer;
      transition:all .18s ease;
      box-shadow:0 2px 6px rgba(15,23,42,.02);
    }
    .ay-select-dropdown:hover{
      border-color:#10b981;
    }
    .ay-select-dropdown:focus{
      outline:none;
      border-color:#10b981;
      box-shadow:0 0 0 4px rgba(16,185,129,.15);
    }
    .ay-select-box::after{
      content:'\f078';
      font-family:'FontAwesome';
      position:absolute;
      right:16px;
      top:50%;
      transform:translateY(-50%);
      color:#64748b;
      font-size:12px;
      pointer-events:none;
      z-index:2;
    }
    .ay-dropdown-stats-badge{
      display:inline-flex;
      align-items:center;
      gap:8px;
      background:#ecfdf5;
      color:#065f46;
      border:1.5px solid #a7f3d0;
      padding:10px 16px;
      border-radius:11px;
      font-size:12.5px;
      font-weight:700;
    }

    /* ══════ 4 UNIFORM YEAR LEVEL SECTIONS ══════ */
    .year-levels-wrap{
      margin-bottom:24px;
    }
    .year-levels-banner{
      background:linear-gradient(135deg,#064e3b 0%,#065f46 50%,#047857 100%);
      color:#fff;
      border-radius:14px;
      padding:16px 22px;
      margin-bottom:16px;
      display:flex;
      align-items:center;
      justify-content:space-between;
      flex-wrap:wrap;
      gap:12px;
      box-shadow:0 4px 18px rgba(6,78,59,.15);
    }
    .year-levels-banner h4{
      margin:0 0 4px;
      font-size:17px;
      font-weight:800;
      color:#fff;
      display:flex;
      align-items:center;
      gap:8px;
    }
    .year-levels-banner p{
      margin:0;
      font-size:12px;
      opacity:.85;
    }
    .yl-banner-badges{
      display:flex;
      align-items:center;
      gap:8px;
      flex-wrap:wrap;
    }
    .yl-banner-pill{
      background:rgba(255,255,255,.16);
      backdrop-filter:blur(4px);
      padding:5px 12px;
      border-radius:8px;
      font-size:11.5px;
      font-weight:700;
      color:#fff;
      display:inline-flex;
      align-items:center;
      gap:6px;
    }

    /* 4 Uniform Grid Cards */
    .uniform-year-grid{
      display:grid;
      grid-template-columns:repeat(4,1fr);
      gap:14px;
    }
    .uniform-year-card{
      background:#fff;
      border:2px solid #e2e8f0;
      border-radius:14px;
      padding:16px 16px 14px;
      cursor:pointer;
      position:relative;
      transition:all .22s cubic-bezier(.4,0,.2,1);
      box-shadow:0 2px 6px rgba(15,23,42,.02);
      display:flex;
      flex-direction:column;
      justify-content:space-between;
      user-select:none;
      text-decoration:none;
      color:inherit;
    }
    .uniform-year-card:hover{
      transform:translateY(-3px);
      border-color:#10b981;
      box-shadow:0 8px 20px -2px rgba(16,185,129,.12);
    }
    .uniform-year-card.active{
      border-color:#10b981;
      background:linear-gradient(180deg,#f0fdf4 0%,#ffffff 100%);
      box-shadow:0 8px 24px -2px rgba(16,185,129,.22);
      transform:translateY(-3px);
    }
    .uyc-top{
      display:flex;
      align-items:center;
      justify-content:space-between;
      margin-bottom:10px;
    }
    .uyc-num-badge{
      width:36px;
      height:36px;
      border-radius:10px;
      background:#ecfdf5;
      color:#059669;
      font-size:16px;
      font-weight:800;
      display:inline-flex;
      align-items:center;
      justify-content:center;
      transition:all .2s;
    }
    .uniform-year-card.active .uyc-num-badge{
      background:linear-gradient(135deg,#10b981,#059669);
      color:#fff;
      box-shadow:0 3px 8px rgba(16,185,129,.35);
    }
    .uyc-active-pill{
      display:none;
      font-size:10px;
      font-weight:800;
      text-transform:uppercase;
      letter-spacing:.5px;
      padding:3px 8px;
      border-radius:6px;
      background:#10b981;
      color:#fff;
    }
    .uniform-year-card.active .uyc-active-pill{
      display:inline-block;
    }
    .uyc-title{
      font-size:16px;
      font-weight:800;
      color:#0f172a;
      margin:0 0 6px;
      line-height:1.2;
    }
    .uyc-metrics{
      display:flex;
      align-items:center;
      gap:6px;
      flex-wrap:wrap;
      margin-bottom:12px;
    }
    .uyc-metric-tag{
      font-size:11px;
      font-weight:700;
      padding:3px 8px;
      border-radius:6px;
      display:inline-flex;
      align-items:center;
      gap:4px;
    }
    .uyc-metric-tag.subjects{
      background:#eff6ff;
      color:#1d4ed8;
      border:1px solid #dbeafe;
    }
    .uyc-metric-tag.students{
      background:#f0fdf4;
      color:#15803d;
      border:1px solid #bbf7d0;
    }
    .uyc-footer-prompt{
      font-size:11px;
      font-weight:600;
      color:#64748b;
      display:flex;
      align-items:center;
      justify-content:space-between;
      border-top:1px solid #f1f5f9;
      padding-top:8px;
      margin-top:auto;
    }
    .uniform-year-card.active .uyc-footer-prompt{
      color:#059669;
      font-weight:700;
      border-top-color:#e2e8f0;
    }
    .uniform-year-card.active::after{
      content:'';
      position:absolute;
      bottom:-10px;
      left:50%;
      transform:translateX(-50%);
      width:0;
      height:0;
      border-left:8px solid transparent;
      border-right:8px solid transparent;
      border-top:8px solid #10b981;
    }

    /* ══════ ENROLLED STUDENTS + SUBJECTS CONTENT CONTAINER ══════ */
    .year-content-container{
      background:#fff;
      border:1.5px solid #e2e8f0;
      border-radius:14px;
      box-shadow:0 3px 14px rgba(15,23,42,.03);
      padding:20px 22px;
      margin-bottom:30px;
    }
    .ycc-header{
      display:flex;
      align-items:center;
      justify-content:space-between;
      margin-bottom:18px;
      padding-bottom:14px;
      border-bottom:1.5px solid #f1f5f9;
      flex-wrap:wrap;
      gap:12px;
    }
    .ycc-breadcrumb{
      display:flex;
      align-items:center;
      gap:8px;
      font-size:14px;
      font-weight:700;
      color:#0f172a;
    }
    .ycc-badge-ay{
      background:#ecfdf5;
      color:#047857;
      border:1px solid #a7f3d0;
      padding:3px 10px;
      border-radius:7px;
      font-size:12px;
      font-weight:800;
    }
    .ycc-badge-yl{
      background:linear-gradient(135deg,#10b981,#059669);
      color:#fff;
      padding:3px 10px;
      border-radius:7px;
      font-size:12px;
      font-weight:800;
    }

    /* Tab switcher for Subjects vs Students vs Both */
    .ycc-view-tabs{
      display:inline-flex;
      background:#f1f5f9;
      padding:3px;
      border-radius:10px;
      gap:3px;
    }
    .ycc-tab-btn{
      border:none;
      background:transparent;
      padding:7px 14px;
      font-size:12px;
      font-weight:700;
      color:#64748b;
      border-radius:8px;
      cursor:pointer;
      transition:all .15s;
      outline:none;
      display:inline-flex;
      align-items:center;
      gap:6px;
    }
    .ycc-tab-btn:hover{
      color:#0f172a;
    }
    .ycc-tab-btn.active{
      background:#fff;
      color:#0f172a;
      box-shadow:0 1px 4px rgba(0,0,0,.08);
    }
    .ycc-tab-btn.active i{
      color:#10b981;
    }
    .ycc-tab-btn .tab-count-badge{
      background:#e2e8f0;
      color:#334155;
      font-size:10px;
      font-weight:700;
      padding:2px 7px;
      border-radius:99px;
      margin-left:4px;
    }
    .ycc-tab-btn.active .tab-count-badge{
      background:#ecfdf5;
      color:#065f46;
    }

    /* ══════ REPOSITORY PAGE NAVIGATION BAR ══════ */
    .repo-page-nav-bar{
      display:flex;
      align-items:center;
      justify-content:space-between;
      margin-bottom:16px;
      background:#fff;
      border:1.5px solid #e2e8f0;
      border-radius:12px;
      padding:10px 16px;
      gap:12px;
      flex-wrap:wrap;
      box-shadow:0 1px 4px rgba(0,0,0,.02);
    }
    .btn-back-to-hub{
      display:inline-flex;
      align-items:center;
      gap:8px;
      background:#f8fafc;
      color:#0f172a;
      border:1.5px solid #cbd5e1;
      padding:8px 16px;
      border-radius:9px;
      font-size:13px;
      font-weight:700;
      cursor:pointer;
      transition:all .18s;
      text-decoration:none;
      user-select:none;
    }
    .btn-back-to-hub:hover{
      background:#ecfdf5;
      color:#047857;
      border-color:#10b981;
    }
    .repo-page-quick-switch{
      display:flex;
      align-items:center;
      gap:8px;
      flex-wrap:wrap;
    }
    .repo-page-quick-switch .switch-title{
      font-size:12.5px;
      font-weight:700;
      color:#64748b;
    }
    .btn-switch-yl{
      background:#f8fafc;
      border:1.5px solid #e2e8f0;
      color:#475569;
      font-size:12px;
      font-weight:700;
      padding:6px 14px;
      border-radius:8px;
      cursor:pointer;
      transition:all .15s;
      outline:none;
    }
    .btn-switch-yl:hover{
      border-color:#10b981;
      color:#047857;
      background:#f0fdf4;
    }
    .btn-switch-yl.active{
      background:linear-gradient(135deg,#10b981,#059669);
      color:#fff;
      border-color:#059669;
      box-shadow:0 2px 8px rgba(16,185,129,.35);
    }

    /* Filter Bar inside Content */
    .ycc-filters-bar{
      display:flex;
      align-items:center;
      justify-content:space-between;
      gap:12px;
      margin-bottom:18px;
      flex-wrap:wrap;
    }
    .search-box-modern{
      position:relative;
      flex:1;
      min-width:240px;
    }
    .search-box-modern input{
      width:100%;
      padding:10px 14px 10px 38px;
      border:1.5px solid #e2e8f0;
      border-radius:10px;
      font-size:12.5px;
      font-family:'Inter',sans-serif;
      background:#fff;
      color:#1e293b;
      outline:none;
      transition:border-color .15s;
    }
    .search-box-modern input:focus{
      border-color:#10b981;
      box-shadow:0 0 0 3px rgba(16,185,129,.12);
    }
    .search-box-modern i{
      position:absolute;
      left:12px;
      top:50%;
      transform:translateY(-50%);
      color:#94a3b8;
      font-size:13px;
    }
    .fc-sm{
      padding:8px 12px;
      min-height:38px;
      border:1.5px solid #e2e8f0;
      border-radius:10px;
      font-size:12px;
      font-family:'Inter',sans-serif;
      color:#1e293b;
      background:#fff;
      outline:none;
      cursor:pointer;
    }
    .fc-sm:focus{
      border-color:#10b981;
    }

    /* ══════ SUBJECT CARDS ══════ */
    .class-row-card{
      background:#fff;
      border:1px solid #e2e8f0;
      border-radius:12px;
      padding:12px 18px;
      margin-bottom:10px;
      display:flex;
      align-items:center;
      justify-content:space-between;
      gap:16px;
      box-shadow:0 1px 4px rgba(15,23,42,.02);
      transition:all .18s;
    }
    .class-row-card:hover{
      transform:translateY(-2px);
      box-shadow:0 6px 18px rgba(15,23,42,.06);
      border-color:#cbd5e1;
    }
    .crc-left{
      display:flex;
      align-items:center;
      gap:14px;
      min-width:0;
      flex:1;
    }
    .crc-icon{
      width:40px;
      height:40px;
      min-width:40px;
      border-radius:10px;
      background:#ecfdf5;
      color:#059669;
      border:1.5px solid #a7f3d0;
      display:flex;
      align-items:center;
      justify-content:center;
      font-size:16px;
      flex-shrink:0;
    }
    .crc-info{
      min-width:0;
      flex:1;
    }
    .crc-title{
      font-size:14.5px;
      font-weight:800;
      color:#0f2744;
      margin:0 0 5px;
      line-height:1.25;
      overflow:hidden;
      text-overflow:ellipsis;
      white-space:nowrap;
    }
    .crc-subline{
      font-size:12px;
      font-weight:600;
      color:#64748b;
      margin:0 0 6px;
      line-height:1.35;
    }
    .crc-meta-row{
      display:flex;
      align-items:center;
      gap:10px;
      flex-wrap:wrap;
    }
    .pill-students-green{
      background:#ecfdf5;
      color:#047857;
      border:1px solid #a7f3d0;
      font-size:11.5px;
      font-weight:700;
      padding:3px 10px;
      border-radius:6px;
      display:inline-flex;
      align-items:center;
      gap:5px;
    }
    .pill-students-blue{
      background:#eff6ff;
      color:#1d4ed8;
      font-size:11.5px;
      font-weight:700;
      padding:3px 10px;
      border-radius:6px;
      border:1px solid #bfdbfe;
      display:inline-flex;
      align-items:center;
      gap:5px;
    }
    .pill-status-arch{
      background:#fef3c7;
      color:#92400e;
      border:1px solid #fde68a;
      font-size:11px;
      font-weight:700;
      padding:3px 8px;
      border-radius:6px;
      display:inline-flex;
      align-items:center;
      gap:4px;
    }
    .pill-status-active{
      background:#f0fdf4;
      color:#166534;
      border:1px solid #bbf7d0;
      font-size:11px;
      font-weight:700;
      padding:3px 8px;
      border-radius:6px;
      display:inline-flex;
      align-items:center;
      gap:4px;
    }
    .crc-actions{
      display:flex;
      align-items:center;
      gap:8px;
      flex-shrink:0;
      flex-wrap:wrap;
    }
    .crc-btn{
      display:inline-flex;
      align-items:center;
      justify-content:center;
      gap:6px;
      padding:7px 13px;
      border-radius:8px;
      font-size:12px;
      font-weight:700;
      font-family:'Inter',sans-serif;
      text-decoration:none;
      cursor:pointer;
      border:none;
      min-height:34px;
      transition:all .15s;
    }
    .crc-btn.open-btn{
      background:#047857;
      color:#fff;
      box-shadow:0 2px 6px rgba(4,120,87,.2);
    }
    .crc-btn.open-btn:hover{
      background:#065f46;
      color:#fff;
      text-decoration:none;
    }
    .crc-btn.record-btn{
      background:#047857;
      color:#fff;
      box-shadow:0 2px 6px rgba(4,120,87,.2);
    }
    .crc-btn.record-btn:hover{
      background:#065f46;
      color:#fff;
    }

    /* ══════ ENROLLED STUDENTS TABLE & CARDS ══════ */
    .students-table-wrap{
      border:1px solid #e2e8f0;
      border-radius:12px;
      overflow:hidden;
      background:#fff;
      box-shadow:0 1px 3px rgba(0,0,0,.02);
    }
    .repo-students-table{
      width:100%;
      border-collapse:collapse;
      font-size:12.5px;
    }
    .repo-students-table th{
      background:#f8fafc;
      padding:11px 16px;
      font-weight:700;
      color:#475569;
      border-bottom:1.5px solid #e2e8f0;
      text-align:left;
      font-size:11.5px;
      text-transform:uppercase;
      letter-spacing:.4px;
    }
    .repo-students-table td{
      padding:12px 16px;
      border-bottom:1px solid #f1f5f9;
      vertical-align:middle;
      color:#1e293b;
    }
    .repo-students-table tr:hover td{
      background:#f8fafc;
    }
    .stu-profile{
      display:flex;
      align-items:center;
      gap:10px;
    }
    .stu-avatar{
      width:32px;
      height:32px;
      border-radius:50%;
      background:linear-gradient(135deg,#0284c7,#0369a1);
      color:#fff;
      display:inline-flex;
      align-items:center;
      justify-content:center;
      font-size:11px;
      font-weight:800;
      flex-shrink:0;
    }
    .stu-name-box strong{
      display:block;
      font-size:13px;
      font-weight:700;
      color:#0f172a;
    }
    .stu-name-box span{
      font-size:11px;
      color:#64748b;
    }
    .stu-code-badge{
      font-family:monospace;
      font-size:12px;
      font-weight:700;
      background:#f1f5f9;
      padding:3px 8px;
      border-radius:6px;
      color:#334155;
      border:1px solid #e2e8f0;
    }
    .stu-prog-badge{
      font-size:11.5px;
      font-weight:700;
      background:#ecfdf5;
      color:#065f46;
      padding:3px 9px;
      border-radius:6px;
      border:1px solid #a7f3d0;
      display:inline-flex;
      align-items:center;
      gap:4px;
    }
    .stu-subjects-tags{
      display:flex;
      flex-wrap:wrap;
      gap:4px;
      max-width:420px;
    }
    .stu-sub-tag{
      font-size:10px;
      font-weight:600;
      background:#f8fafc;
      border:1px solid #e2e8f0;
      padding:2px 7px;
      border-radius:5px;
      color:#475569;
      white-space:nowrap;
      overflow:hidden;
      text-overflow:ellipsis;
      max-width:200px;
    }

    /* Empty states */
    .an-empty{
      text-align:center;
      padding:40px 16px;
      color:#94a3b8;
      background:#fff;
      border-radius:12px;
      border:1px dashed #cbd5e1;
      margin:10px 0;
    }
    .an-empty i{
      font-size:32px;
      opacity:.35;
      display:block;
      margin-bottom:8px;
    }
    .an-empty h5{
      font-size:14px;
      font-weight:700;
      color:#475569;
      margin:0 0 4px;
    }
    .an-empty p{
      font-size:12px;
      color:#64748b;
      margin:0;
    }

    /* Modal Styling */
    .btn-repo{display:inline-flex;align-items:center;justify-content:center;gap:4px;padding:8px 14px;border-radius:9px;font-size:12px;font-weight:600;font-family:'Inter',sans-serif;cursor:pointer;border:1px solid transparent;transition:all .15s;}
    .btn-repo-primary{background:linear-gradient(135deg,#10b981,#059669);color:#fff;}
    .btn-repo-secondary{background:#f1f5f9;border-color:#e2e8f0;color:#475569;}
    .q-item{background:#f8fafc;border:1px solid #e2e8f0;border-radius:7px;padding:7px 9px;margin-bottom:5px;}
    .q-item-hdr{display:flex;align-items:center;justify-content:space-between;margin-bottom:2px;font-size:10px;font-weight:700;color:#64748b;}
    .q-text{font-size:11.5px;font-weight:600;color:#0f172a;margin-bottom:4px;}
    .q-opt{font-size:10.5px;padding:3px 6px;border-radius:4px;margin-bottom:2px;background:#fff;border:1px solid #e2e8f0;}
    .q-opt.correct{background:#dcfce7;border-color:#86efac;color:#166534;font-weight:700;}

    footer.repo-footer{text-align:center;padding:12px;font-size:11px;color:#94a3b8;border-top:1px solid #e2e8f0;background:#fff;margin-top:auto;}

    @media(max-width:960px){
      .uniform-year-grid{grid-template-columns:repeat(2,1fr);}
      .t-content{padding:16px 14px 40px;}
      .top-stats-card{grid-template-columns:repeat(2,1fr);}
    }
    @media(max-width:640px){
      .uniform-year-grid{grid-template-columns:1fr;}
      .class-row-card{flex-direction:column;align-items:flex-start;}
      .crc-left{width:100%;}
      .crc-actions{width:100%;}
      .crc-btn{flex:1;}
      .ycc-header{flex-direction:column;align-items:flex-start;}
      .ycc-filters-bar{flex-direction:column;align-items:stretch;}
    }
  </style>
</head>
<body class="tch-ui">
<div class="cl-sidebar-overlay" id="sidebarOverlay" onclick="closeSidebar()"></div>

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
      <li><a href="question_bank"><i class="fa fa-cubes"></i> Question Bank</a></li>
      <li><a href="assignments"><i class="fa fa-database"></i> Assignments</a></li>
      <li><a href="attendance"><i class="fa fa-calendar-check-o"></i> Attendance</a></li>
      <li><a href="class_record"><i class="fa fa-table"></i> Class Record</a></li>
      <li class="active"><a href="subject_repository"><i class="fa fa-archive"></i> Subject Repository</a></li>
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

<div class="t-main">
  <header class="t-topbar">
    <div style="display:flex;align-items:center;gap:12px;min-width:0;">
      <button class="cl-hamburger" onclick="openSidebar()" aria-label="Menu"><i class="fa fa-bars"></i></button>
      <div style="min-width:0;">
        <h3 id="pageTopTitle">Subject &amp; Student Repository</h3>
        <p id="pageTopSub">Browse enrolled students and subjects by academic year and year level</p>
      </div>
    </div>
    <button type="button" class="btn-repo btn-repo-secondary" onclick="reloadCurrentRepository()" style="flex:none;">
      <i class="fa fa-refresh"></i> Refresh
    </button>
  </header>

  <div class="t-content">

    <!-- ══════════════ VIEW 1: REPOSITORY HUB VIEW (Academic Year Dropdown + 4 Year Cards) ══════════════ -->
    <div id="repoHubView">

      <!-- Institutional Stats Overview -->
      <div class="top-stats-card">
        <div class="stat-item">
          <div class="stat-circle" style="background:#f1f5f9;color:#0f172a;"><i class="fa fa-book"></i></div>
          <div class="stat-info"><span>Total Subjects</span><strong id="statTotalSubs" style="color:#0f172a;"><?php echo number_format($statTotalSubs); ?></strong></div>
        </div>
        <div class="stat-item">
          <div class="stat-circle" style="background:#ecfdf5;color:#059669;"><i class="fa fa-users"></i></div>
          <div class="stat-info"><span>Enrolled Students</span><strong id="statTotalStudents" style="color:#059669;"><?php echo number_format($statTotalStus); ?></strong></div>
        </div>
        <div class="stat-item">
          <div class="stat-circle" style="background:#ede9fe;color:#7c3aed;"><i class="fa fa-user"></i></div>
          <div class="stat-info"><span>Faculty Members</span><strong id="statTotalFaculty" style="color:#7c3aed;"><?php echo number_format($statTotalFaculty); ?></strong></div>
        </div>
        <div class="stat-item">
          <div class="stat-circle" style="background:#ffedd5;color:#f59e0b;"><i class="fa fa-calendar"></i></div>
          <div class="stat-info"><span>Academic Years</span><strong id="statAcademicYears" style="color:#f59e0b;"><?php echo number_format($statTotalAYs); ?></strong></div>
        </div>
      </div>

      <!-- 1. ACADEMIC YEAR SELECTOR DROPDOWN -->
      <div class="ay-selector-card">
        <div class="ay-selector-header">
          <div class="ay-selector-title">
            <i class="fa fa-calendar-check-o"></i> Select Academic Year:
          </div>
          <span style="font-size:12px;color:#64748b;font-weight:500;">
            Select an academic year to load its year-level sections
          </span>
        </div>
        <div class="ay-dropdown-wrap">
          <div class="ay-select-box">
            <i class="fa fa-calendar ay-select-icon"></i>
            <select id="academicYearSelect" class="ay-select-dropdown" onchange="handleAcademicYearDropdownChange(this.value)">
              <?php foreach($academicYearsList as $ay): 
                $subCount = $ay['total_subjects'] ?? 0;
                $stuCount = $ay['total_students'] ?? 0;
              ?>
                <option value="<?php echo htmlspecialchars($ay['school_year']); ?>">
                  Academic Year <?php echo htmlspecialchars($ay['school_year']); ?> (<?php echo $subCount; ?> Subjects &bull; <?php echo number_format($stuCount); ?> Students)
                </option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="ay-dropdown-stats-badge" id="ayDropdownStatsBadge">
            <i class="fa fa-info-circle text-emerald-600"></i>
            <span id="ayDropdownStatsText">Loading academic year stats...</span>
          </div>
        </div>
      </div>

      <!-- 2. FOUR UNIFORM SECTIONS: YEAR LEVELS -->
      <div class="year-levels-wrap" id="yearLevelsWrap">
        <div class="year-levels-banner">
          <div>
            <h4>
              <i class="fa fa-calendar"></i>
              <span id="currentAyLabel">Academic Year 2024–2025</span>
            </h4>
            <p id="currentAySub">Showing enrolled students and subjects for this academic year. Select a year level below.</p>
          </div>
          <div class="yl-banner-badges">
            <div class="yl-banner-pill" id="ayTotalSubsPill"><i class="fa fa-book"></i> 0 Subjects</div>
            <div class="yl-banner-pill" id="ayTotalStusPill"><i class="fa fa-users"></i> 0 Enrolled Students</div>
          </div>
        </div>

        <!-- Four Uniform Year Level Cards -->
        <div class="uniform-year-grid" id="uniformYearGrid">
          <!-- 1st Year -->
          <div class="uniform-year-card active" id="card_yl_1" onclick="openYearLevelPage(1)">
            <div class="uyc-top">
              <div class="uyc-num-badge">1</div>
              <span class="uyc-active-pill">Selected</span>
            </div>
            <h5 class="uyc-title">1st Year</h5>
            <div class="uyc-metrics">
              <span class="uyc-metric-tag subjects" id="yl_sub_count_1"><i class="fa fa-book"></i> 0 Subjects</span>
              <span class="uyc-metric-tag students" id="yl_stu_count_1"><i class="fa fa-users"></i> 0 Students</span>
            </div>
            <div class="uyc-footer-prompt">
              <span>Enrolled Roster &amp; Subjects</span>
              <i class="fa fa-angle-right"></i>
            </div>
          </div>

          <!-- 2nd Year -->
          <div class="uniform-year-card" id="card_yl_2" onclick="openYearLevelPage(2)">
            <div class="uyc-top">
              <div class="uyc-num-badge">2</div>
              <span class="uyc-active-pill">Selected</span>
            </div>
            <h5 class="uyc-title">2nd Year</h5>
            <div class="uyc-metrics">
              <span class="uyc-metric-tag subjects" id="yl_sub_count_2"><i class="fa fa-book"></i> 0 Subjects</span>
              <span class="uyc-metric-tag students" id="yl_stu_count_2"><i class="fa fa-users"></i> 0 Students</span>
            </div>
            <div class="uyc-footer-prompt">
              <span>Enrolled Roster &amp; Subjects</span>
              <i class="fa fa-angle-right"></i>
            </div>
          </div>

          <!-- 3rd Year -->
          <div class="uniform-year-card" id="card_yl_3" onclick="openYearLevelPage(3)">
            <div class="uyc-top">
              <div class="uyc-num-badge">3</div>
              <span class="uyc-active-pill">Selected</span>
            </div>
            <h5 class="uyc-title">3rd Year</h5>
            <div class="uyc-metrics">
              <span class="uyc-metric-tag subjects" id="yl_sub_count_3"><i class="fa fa-book"></i> 0 Subjects</span>
              <span class="uyc-metric-tag students" id="yl_stu_count_3"><i class="fa fa-users"></i> 0 Students</span>
            </div>
            <div class="uyc-footer-prompt">
              <span>Enrolled Roster &amp; Subjects</span>
              <i class="fa fa-angle-right"></i>
            </div>
          </div>

          <!-- 4th Year -->
          <div class="uniform-year-card" id="card_yl_4" onclick="openYearLevelPage(4)">
            <div class="uyc-top">
              <div class="uyc-num-badge">4</div>
              <span class="uyc-active-pill">Selected</span>
            </div>
            <h5 class="uyc-title">4th Year</h5>
            <div class="uyc-metrics">
              <span class="uyc-metric-tag subjects" id="yl_sub_count_4"><i class="fa fa-book"></i> 0 Subjects</span>
              <span class="uyc-metric-tag students" id="yl_stu_count_4"><i class="fa fa-users"></i> 0 Students</span>
            </div>
            <div class="uyc-footer-prompt">
              <span>Enrolled Roster &amp; Subjects</span>
              <i class="fa fa-angle-right"></i>
            </div>
          </div>
        </div>
      </div>

    </div>
    <!-- /#repoHubView -->

    <!-- ══════════════ VIEW 2: DEDICATED YEAR LEVEL PAGE VIEW (Image 2) ══════════════ -->
    <div id="repoDetailView" style="display:none;">

      <!-- Top Toolbar: Back to Year Levels & Quick Year Level Switch -->
      <div class="repo-page-nav-bar">
        <button type="button" class="btn-back-to-hub" onclick="backToYearLevels()">
          <i class="fa fa-arrow-left"></i> Back to Year Levels
        </button>
        <div class="repo-page-quick-switch">
          <span class="switch-title"><i class="fa fa-calendar"></i> <span id="navAyLabel">AY 2024–2025</span> &bull; Year:</span>
          <button type="button" class="btn-switch-yl" id="btnSwitch_1" onclick="openYearLevelPage(1)">1st Year</button>
          <button type="button" class="btn-switch-yl" id="btnSwitch_2" onclick="openYearLevelPage(2)">2nd Year</button>
          <button type="button" class="btn-switch-yl" id="btnSwitch_3" onclick="openYearLevelPage(3)">3rd Year</button>
          <button type="button" class="btn-switch-yl" id="btnSwitch_4" onclick="openYearLevelPage(4)">4th Year</button>
        </div>
      </div>

      <!-- Enrolled Students + Subjects Content Container (Image 2) -->
      <div class="year-content-container" id="yearContentContainer">
        <div class="ycc-header">
          <div class="ycc-breadcrumb">
            <i class="fa fa-folder-open ycc-folder-icon"></i>
            <span class="ycc-badge-ay" id="contentAyBadge">AY 2024–2025</span>
            <i class="fa fa-angle-right text-muted" style="font-size:12px;"></i>
            <span class="ycc-badge-yl" id="contentYlBadge">1st Year</span>
          </div>

          <!-- Tab switches: Subjects vs Students vs Both -->
          <div class="ycc-view-tabs">
            <button type="button" class="ycc-tab-btn active" id="tabBtnSubjects" onclick="switchViewMode('subjects')">
              <i class="fa fa-book" style="color:#059669;"></i> Subjects <span class="tab-count-badge" id="tabSubjectsBadge">0</span>
            </button>
            <button type="button" class="ycc-tab-btn" id="tabBtnStudents" onclick="switchViewMode('students')">
              <i class="fa fa-users"></i> Enrolled Students <span class="tab-count-badge" id="tabStudentsBadge">0</span>
            </button>
            <button type="button" class="ycc-tab-btn" id="tabBtnBoth" onclick="switchViewMode('both')">
              <i class="fa fa-th-large"></i> View Both
            </button>
          </div>
        </div>

        <!-- Filters & Live Search -->
        <div class="ycc-filters-bar">
          <div class="search-box-modern">
            <i class="fa fa-search"></i>
            <input type="text" id="repoSearchInput" placeholder="Search subjects or enrolled students..." onkeyup="handleSearchInput()">
          </div>
          <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
            <select id="programFilterSelect" class="fc-sm" onchange="handleFilterChange()">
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

            <select id="statusFilterSelect" class="fc-sm" onchange="handleFilterChange()">
              <option value="all">All Statuses</option>
              <option value="active">Active Only</option>
              <option value="archived">Past / Archived</option>
            </select>
          </div>
        </div>

        <!-- Subjects Panel -->
        <div id="subjectsSectionPanel">
          <div class="sec-hdr" style="margin-bottom:12px;display:flex;align-items:center;justify-content:space-between;">
            <h5 style="font-size:14px;font-weight:800;color:#0f172a;margin:0;display:flex;align-items:center;gap:8px;">
              <i class="fa fa-book text-emerald-600"></i> Enrolled Subjects
            </h5>
            <span id="subjectsCountText" style="font-size:12px;color:#64748b;font-weight:600;">Loading subjects...</span>
          </div>
          <div id="subjectsListContainer">
            <div style="text-align:center;padding:30px;color:#94a3b8;"><i class="fa fa-spinner fa-spin fa-2x"></i></div>
          </div>
        </div>

        <!-- Enrolled Students Panel -->
        <div id="studentsSectionPanel" style="display:none;margin-top:20px;">
          <div class="sec-hdr" style="margin-bottom:12px;display:flex;align-items:center;justify-content:space-between;">
            <h5 style="font-size:14px;font-weight:800;color:#0f172a;margin:0;display:flex;align-items:center;gap:8px;">
              <i class="fa fa-users text-emerald-600"></i> Enrolled Students
            </h5>
            <span id="studentsCountText" style="font-size:12px;color:#64748b;font-weight:600;">Loading students...</span>
          </div>
          <div id="studentsListContainer">
            <div style="text-align:center;padding:30px;color:#94a3b8;"><i class="fa fa-spinner fa-spin fa-2x"></i></div>
          </div>
        </div>

      </div>

    </div>
    <!-- /#repoDetailView -->

  </div>
  <footer class="repo-footer">CenLearn LMS &bull; Subject &amp; Academic Year Repository</footer>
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

// Initial preloaded data from PHP
var INITIAL_ACADEMIC_YEARS = <?php echo json_encode($academicYearsList ?: []); ?>;

var academicYears = INITIAL_ACADEMIC_YEARS;
var currentAcademicYear = '2024-2025'; // Default or will match first available
var currentYearLevel = 1; // 1, 2, 3, or 4
var currentViewMode = 'subjects'; // 'subjects', 'students', 'both'

var currentSubjects = [];
var currentStudents = [];
var myActiveClasses = [];
var currentSubjectQuizzes = {};
var currentPreviewQuizId = 0;

function openSidebar(){ document.getElementById('sidebar').classList.add('open'); document.getElementById('sidebarOverlay').classList.add('active'); }
function closeSidebar(){ document.getElementById('sidebar').classList.remove('open'); document.getElementById('sidebarOverlay').classList.remove('active'); }

$(document).ready(function(){
  // Determine starting Academic Year & Year Level from URL if provided
  var urlParams = new URLSearchParams(window.location.search);
  var paramAy = urlParams.get('ay');
  var paramYear = urlParams.get('year');

  if(paramAy && academicYears.some(function(a){ return a.school_year === paramAy; })){
    currentAcademicYear = paramAy;
  } else if(academicYears.length > 0){
    var found2024 = academicYears.find(function(a){ return a.school_year === '2024-2025'; });
    if(found2024){
      currentAcademicYear = '2024-2025';
    } else {
      currentAcademicYear = academicYears[0].school_year;
    }
  }

  renderAcademicYearDropdown();
  updateYearLevelCardsMetrics();
  loadMyClasses();

  if(paramYear && parseInt(paramYear, 10) >= 1 && parseInt(paramYear, 10) <= 4){
    openYearLevelPage(parseInt(paramYear, 10), false);
  } else {
    backToYearLevels(false);
  }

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

// Open Dedicated Year Level Page (Image 2)
function openYearLevelPage(yl, pushHistory){
  if(typeof pushHistory === 'undefined') pushHistory = true;
  currentYearLevel = parseInt(yl, 10);

  // Update active state across all 4 uniform cards & switcher buttons
  for(var y = 1; y <= 4; y++){
    if(y === currentYearLevel){
      $('#card_yl_' + y).addClass('active');
      $('#btnSwitch_' + y).addClass('active');
    } else {
      $('#card_yl_' + y).removeClass('active');
      $('#btnSwitch_' + y).removeClass('active');
    }
  }

  // Display Dedicated Year Level Page View
  $('#repoHubView').hide();
  $('#repoDetailView').show();

  var ord = getYearLevelOrdinal(currentYearLevel);
  $('#navAyLabel').text('AY ' + currentAcademicYear);
  $('#pageTopTitle').text(ord + ' — Enrolled Subjects & Students');
  $('#pageTopSub').text('Academic Year ' + currentAcademicYear + ' • Enrolled subjects, learning materials, quizzes, and student roster');

  if(pushHistory){
    var url = 'subject_repository?ay=' + encodeURIComponent(currentAcademicYear) + '&year=' + currentYearLevel;
    history.pushState({ view: 'detail', ay: currentAcademicYear, year: currentYearLevel }, '', url);
  }

  loadYearLevelData();
  window.scrollTo({ top: 0, behavior: 'smooth' });
}

// Back to 4 Year Level Sections (Hub)
function backToYearLevels(pushHistory){
  if(typeof pushHistory === 'undefined') pushHistory = true;

  $('#repoDetailView').hide();
  $('#repoHubView').show();

  $('#pageTopTitle').text('Subject & Student Repository');
  $('#pageTopSub').text('Browse enrolled students and subjects by academic year and year level');

  updateYearLevelCardsMetrics();

  if(pushHistory){
    var url = 'subject_repository?ay=' + encodeURIComponent(currentAcademicYear);
    history.pushState({ view: 'hub', ay: currentAcademicYear }, '', url);
  }
  window.scrollTo({ top: 0, behavior: 'smooth' });
}

// Clicking a year level card in Hub opens the dedicated year level page view
function selectYearLevel(yl){
  openYearLevelPage(yl, true);
}

// Handle Browser Back / Forward buttons
window.addEventListener('popstate', function(e){
  var params = new URLSearchParams(window.location.search);
  var sy = params.get('ay');
  var yl = params.get('year');

  if(sy && sy !== currentAcademicYear){
    currentAcademicYear = sy;
    $('#academicYearSelect').val(sy);
    updateAcademicYearStatsBadge();
    updateYearLevelCardsMetrics();
  }

  if(yl && parseInt(yl, 10) >= 1 && parseInt(yl, 10) <= 4){
    openYearLevelPage(parseInt(yl, 10), false);
  } else {
    backToYearLevels(false);
  }
});

// Render the Academic Year Dropdown Options
function renderAcademicYearDropdown(){
  var sel = $('#academicYearSelect');
  sel.empty();

  if(!academicYears || academicYears.length === 0){
    sel.append('<option value="">No academic years recorded</option>');
    return;
  }

  academicYears.forEach(function(ay){
    var isSel = (ay.school_year === currentAcademicYear);
    var subCount = ay.total_subjects || 0;
    var stuCount = ay.total_students || 0;
    var label = 'Academic Year ' + ay.school_year + ' (' + subCount + ' Subjects • ' + Number(stuCount).toLocaleString() + ' Students)';
    var opt = $('<option>').val(ay.school_year).text(label);
    if(isSel) opt.prop('selected', true);
    sel.append(opt);
  });

  sel.val(currentAcademicYear);
  updateAcademicYearStatsBadge();
}

function handleAcademicYearDropdownChange(sy){
  selectAcademicYear(sy);
}

// Select an Academic Year (e.g. user selects 2024–2025 from dropdown)
function selectAcademicYear(sy){
  if(!sy) return;
  currentAcademicYear = sy;
  $('#academicYearSelect').val(sy);

  updateAcademicYearStatsBadge();
  updateYearLevelCardsMetrics();

  if($('#repoDetailView').is(':visible')){
    $('#navAyLabel').text('AY ' + currentAcademicYear);
    $('#pageTopSub').text('Academic Year ' + currentAcademicYear + ' • Enrolled subjects, learning materials, quizzes, and student roster');
    history.replaceState({ view: 'detail', ay: currentAcademicYear, year: currentYearLevel }, '', 'subject_repository?ay=' + encodeURIComponent(currentAcademicYear) + '&year=' + currentYearLevel);
    loadYearLevelData();
  } else {
    history.replaceState({ view: 'hub', ay: currentAcademicYear }, '', 'subject_repository?ay=' + encodeURIComponent(currentAcademicYear));
  }
}

function updateAcademicYearStatsBadge(){
  var ayData = academicYears.find(function(a){ return a.school_year === currentAcademicYear; });
  if(ayData){
    var subCount = ayData.total_subjects || 0;
    var stuCount = ayData.total_students || 0;
    $('#ayDropdownStatsText').html(subCount + ' Subjects &bull; ' + Number(stuCount).toLocaleString() + ' Enrolled Students');
  }
}

// Update the 4 Uniform Year Level Cards with counts for currentAcademicYear
function updateYearLevelCardsMetrics(){
  var currentAyData = academicYears.find(function(a){ return a.school_year === currentAcademicYear; }) || {
    school_year: currentAcademicYear,
    total_subjects: 0,
    total_students: 0,
    year_levels: { 1:{subjects:0,students:0}, 2:{subjects:0,students:0}, 3:{subjects:0,students:0}, 4:{subjects:0,students:0} }
  };

  // Update Banner info
  $('#currentAyLabel').text('Academic Year ' + currentAcademicYear);
  $('#currentAySub').text('Showing enrolled students and subjects for ' + currentAcademicYear + '. Select a year level below.');
  $('#ayTotalSubsPill').html('<i class="fa fa-book"></i> ' + (currentAyData.total_subjects || 0) + ' Subjects');
  $('#ayTotalStusPill').html('<i class="fa fa-users"></i> ' + (currentAyData.total_students || 0) + ' Enrolled Students');

  // Update each of the 4 uniform cards
  for(var y = 1; y <= 4; y++){
    var yData = (currentAyData.year_levels && currentAyData.year_levels[y]) ? currentAyData.year_levels[y] : { subjects: 0, students: 0 };
    $('#yl_sub_count_' + y).html('<i class="fa fa-book"></i> ' + (yData.subjects || 0) + ' Subject' + (yData.subjects === 1 ? '' : 's'));
    $('#yl_stu_count_' + y).html('<i class="fa fa-users"></i> ' + (yData.students || 0) + ' Student' + (yData.students === 1 ? '' : 's'));
  }
}

function getYearLevelOrdinal(yl){
  var n = parseInt(yl, 10);
  if(n === 1) return '1st Year';
  if(n === 2) return '2nd Year';
  if(n === 3) return '3rd Year';
  if(n === 4) return '4th Year';
  return 'Year ' + n;
}

// Switch view mode: 'subjects', 'students', 'both'
function switchViewMode(mode){
  currentViewMode = mode;
  $('.ycc-tab-btn').removeClass('active');

  if(mode === 'subjects'){
    $('#tabBtnSubjects').addClass('active');
    $('#subjectsSectionPanel').show();
    $('#studentsSectionPanel').hide();
  } else if(mode === 'students'){
    $('#tabBtnStudents').addClass('active');
    $('#subjectsSectionPanel').hide();
    $('#studentsSectionPanel').show();
  } else {
    $('#tabBtnBoth').addClass('active');
    $('#subjectsSectionPanel').show();
    $('#studentsSectionPanel').show();
  }
}

// Load Students + Subjects for (currentAcademicYear + currentYearLevel)
function loadYearLevelData(){
  var ord = getYearLevelOrdinal(currentYearLevel);

  // Update Breadcrumb
  $('#contentAyBadge').text('AY ' + currentAcademicYear);
  $('#contentYlBadge').text(ord);

  // Set loading state in containers
  $('#subjectsListContainer').html('<div style="text-align:center;padding:30px;color:#94a3b8;"><i class="fa fa-spinner fa-spin fa-2x"></i><p style="margin-top:8px;font-size:12px;">Loading subjects...</p></div>');
  $('#studentsListContainer').html('<div style="text-align:center;padding:30px;color:#94a3b8;"><i class="fa fa-spinner fa-spin fa-2x"></i><p style="margin-top:8px;font-size:12px;">Loading enrolled students...</p></div>');

  var commonParams = {
    school_year: currentAcademicYear,
    year_level: currentYearLevel,
    program_code: $('#programFilterSelect').val(),
    status: $('#statusFilterSelect').val()
  };

  // 1. Fetch Subjects for this Academic Year & Year Level
  var p1 = $.get(REPOSITORY_HANDLER_URL, Object.assign({}, commonParams, { action: 'get_subjects' }));

  // 2. Fetch Enrolled Students for this Academic Year & Year Level
  var p2 = $.get(REPOSITORY_HANDLER_URL, Object.assign({}, commonParams, { action: 'get_year_students' }));

  $.when(p1, p2).done(function(resSubjects, resStudents){
    var sData = resSubjects[0];
    var stData = resStudents[0];

    currentSubjects = (sData && sData.success) ? (sData.subjects || []) : [];
    currentStudents = (stData && stData.success) ? (stData.students || []) : [];

    // Update Counts on Tabs and Meta
    var subCount = currentSubjects.length;
    var stuCount = currentStudents.length;

    $('#tabSubjectsBadge').text(subCount);
    $('#tabStudentsBadge').text(stuCount);
    $('#subjectsCountText').text(subCount + ' Subject' + (subCount === 1 ? '' : 's'));
    $('#studentsCountText').text(stuCount + ' Enrolled Student' + (stuCount === 1 ? '' : 's'));

    renderSubjectsList(currentSubjects);
    renderStudentsList(currentStudents);
  }).fail(function(){
    $('#subjectsListContainer').html('<div class="an-empty"><h5>Failed to load subjects</h5><p>Please try refreshing the page.</p></div>');
    $('#studentsListContainer').html('<div class="an-empty"><h5>Failed to load students</h5><p>Please try refreshing the page.</p></div>');
  });
}

// Render the Subjects list for the active Year Level
function renderSubjectsList(list){
  var container = $('#subjectsListContainer');
  container.empty();

  if(!list || list.length === 0){
    var ord = getYearLevelOrdinal(currentYearLevel);
    container.html(
      '<div class="an-empty">' +
        '<i class="fa fa-folder-open-o"></i>' +
        '<h5>No Enrolled Subjects Found</h5>' +
        '<p>There are no subjects enrolled for <strong>' + escapeHtml(ord) + '</strong> during <strong>' + escapeHtml(currentAcademicYear) + '</strong>.</p>' +
      '</div>'
    );
    return;
  }

  var html = '';
  list.forEach(function(s){
    var isArch = (s.is_archived == 1);
    var cardClass = 'class-row-card' + (isArch ? ' archived' : '');
    var statusPill = isArch
      ? '<span class="pill-status-arch"><i class="fa fa-history"></i> Past</span>'
      : '<span class="pill-status-active"><i class="fa fa-check-circle"></i> Active</span>';

    var title = escapeHtml(s.class_name || s.subject || 'Subject');
    var code = escapeHtml(s.class_code || s.subject || '—');
    var prog = escapeHtml(s.program_code || 'General');
    var yrSec = 'Year ' + escapeHtml(s.year_level || currentYearLevel) + ' &bull; Sec ' + escapeHtml(s.section || '—');
    var qz = parseInt(s.quiz_count || 0, 10);
    var stuCnt = parseInt(s.student_count || 0, 10);
    var tName = (s.teacher_first_name || '') + ' ' + (s.teacher_last_name || '');
    var instructorText = tName.trim() ? ('Instructor: ' + escapeHtml(tName)) : '';

    var subline = prog + ' &bull; ' + yrSec + ' &bull; Code: ' + code;
    if(instructorText) subline += ' &bull; ' + instructorText;

    html += '<div class="' + cardClass + '">' +
      '<div class="crc-left">' +
        '<div class="crc-icon"><i class="fa fa-book"></i></div>' +
        '<div class="crc-info">' +
          '<h5 class="crc-title">' + title + '</h5>' +
          '<p class="crc-subline">' + subline + '</p>' +
          '<div class="crc-meta-row">' +
            statusPill +
            '<span class="pill-students-green"><i class="fa fa-users"></i> ' + stuCnt + ' Students</span>' +
          '</div>' +
        '</div>' +
      '</div>' +
      '<div class="crc-actions">' +
        '<button type="button" class="crc-btn open-btn" onclick="openSubjectDetails(' + s.id + ')"><i class="fa fa-folder"></i> Materials</button>' +
        '<button type="button" class="crc-btn record-btn" onclick="openSubjectQuizzes(' + s.id + ')"><i class="fa fa-question-circle"></i> Quizzes (' + qz + ')</button>' +
      '</div>' +
    '</div>';
  });

  container.html(html);
}

// Render the Enrolled Students roster for the active Year Level
function renderStudentsList(list){
  var container = $('#studentsListContainer');
  container.empty();

  if(!list || list.length === 0){
    var ord = getYearLevelOrdinal(currentYearLevel);
    container.html(
      '<div class="an-empty">' +
        '<i class="fa fa-users"></i>' +
        '<h5>No Enrolled Students Found</h5>' +
        '<p>There are no students enrolled in <strong>' + escapeHtml(ord) + '</strong> during <strong>' + escapeHtml(currentAcademicYear) + '</strong>.</p>' +
      '</div>'
    );
    return;
  }

  var html = '<div class="students-table-wrap">' +
    '<table class="repo-students-table">' +
      '<thead>' +
        '<tr>' +
          '<th>Student Details</th>' +
          '<th>Student ID</th>' +
          '<th>Program &amp; Section</th>' +
          '<th>Year Level</th>' +
          '<th>Enrolled Subjects in this Year</th>' +
        '</tr>' +
      '</thead>' +
      '<tbody>';

  list.forEach(function(st){
    var fName = st.first_name || '';
    var lName = st.last_name || '';
    var fullName = (lName + ', ' + fName).trim() || 'Student';
    var initials = ((fName.charAt(0) || 'S') + (lName.charAt(0) || 'T')).toUpperCase();
    var email = st.email_address ? escapeHtml(st.email_address) : '';
    var uCode = escapeHtml(st.user_code || '—');
    var prog = escapeHtml(st.program_code || 'General');
    var sec = escapeHtml(st.section || '—');
    var subCnt = parseInt(st.enrolled_subjects_count || 1, 10);

    // Enrolled subject tags
    var subTagsHtml = '';
    if(st.subjects_enrolled){
      var subList = st.subjects_enrolled.split(' • ');
      subList.forEach(function(subName){
        subTagsHtml += '<span class="stu-sub-tag" title="' + escapeHtml(subName) + '"><i class="fa fa-book text-emerald-600"></i> ' + escapeHtml(subName) + '</span>';
      });
    }

    html += '<tr>' +
      '<td>' +
        '<div class="stu-profile">' +
          '<div class="stu-avatar">' + initials + '</div>' +
          '<div class="stu-name-box">' +
            '<strong>' + escapeHtml(fullName) + '</strong>' +
            (email ? ('<span>' + email + '</span>') : '') +
          '</div>' +
        '</div>' +
      '</td>' +
      '<td><span class="stu-code-badge">' + uCode + '</span></td>' +
      '<td>' +
        '<span class="stu-prog-badge">' + prog + '</span>' +
        '<span style="font-size:11.5px;color:#64748b;font-weight:600;margin-left:5px;">Sec ' + sec + '</span>' +
      '</td>' +
      '<td><strong style="color:#0f172a;font-size:12px;">' + getYearLevelOrdinal(currentYearLevel) + '</strong></td>' +
      '<td>' +
        '<div style="font-size:11.5px;font-weight:700;color:#059669;margin-bottom:3px;">' +
          '<i class="fa fa-check-circle"></i> ' + subCnt + ' Enrolled Subject' + (subCnt === 1 ? '' : 's') +
        '</div>' +
        '<div class="stu-subjects-tags">' + subTagsHtml + '</div>' +
      '</td>' +
    '</tr>';
  });

  html += '</tbody></table></div>';
  container.html(html);
}

// Live search handler
function handleSearchInput(){
  var q = ($('#repoSearchInput').val() || '').toLowerCase().trim();

  if(!q){
    renderSubjectsList(currentSubjects);
    renderStudentsList(currentStudents);
    return;
  }

  // Filter subjects
  var filteredSubjects = currentSubjects.filter(function(s){
    var name = (s.class_name || '').toLowerCase();
    var subj = (s.subject || '').toLowerCase();
    var code = (s.class_code || '').toLowerCase();
    var tName = ((s.teacher_first_name || '') + ' ' + (s.teacher_last_name || '')).toLowerCase();
    return name.indexOf(q) !== -1 || subj.indexOf(q) !== -1 || code.indexOf(q) !== -1 || tName.indexOf(q) !== -1;
  });
  renderSubjectsList(filteredSubjects);

  // Filter students
  var filteredStudents = currentStudents.filter(function(st){
    var name = ((st.first_name || '') + ' ' + (st.last_name || '')).toLowerCase();
    var revName = ((st.last_name || '') + ' ' + (st.first_name || '')).toLowerCase();
    var code = (st.user_code || '').toLowerCase();
    var prog = (st.program_code || '').toLowerCase();
    var sec = (st.section || '').toLowerCase();
    var subs = (st.subjects_enrolled || '').toLowerCase();
    return name.indexOf(q) !== -1 || revName.indexOf(q) !== -1 || code.indexOf(q) !== -1 || prog.indexOf(q) !== -1 || sec.indexOf(q) !== -1 || subs.indexOf(q) !== -1;
  });
  renderStudentsList(filteredStudents);
}

function handleFilterChange(){
  loadYearLevelData();
}

function reloadCurrentRepository(){
  $.get(REPOSITORY_HANDLER_URL, { action: 'get_academic_years' }, function(r){
    if(r.success && r.academic_years){
      academicYears = r.academic_years;
      renderAcademicYearDropdown();
      updateYearLevelCardsMetrics();
    }
    loadYearLevelData();
  }, 'json');
}

// ── Modals & Quiz Operations ──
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
