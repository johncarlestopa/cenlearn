<?php
include __DIR__ . '/../includes/session.php';
include __DIR__ . '/../includes/conn.php';


$tc = $conn->real_escape_string($user['user_code']);

$curYear = (int)date('Y');
$curMonth = (int)date('n');
$baseStart = ($curMonth >= 7) ? $curYear : ($curYear - 1);
$currentAy = $conn->real_escape_string($baseStart . '-' . ($baseStart + 1));
$hasPast = $conn->query("SELECT id FROM classes WHERE teacher_code='$tc' AND is_archived=1 AND school_year IS NOT NULL AND school_year != '' AND school_year != '$currentAy' AND (is_subject_only=0 OR is_subject_only IS NULL) LIMIT 1");
$hasTechnoPal = $conn->query("SELECT id FROM classes WHERE teacher_code='$tc' AND schedule_json LIKE '%technopal_schedule_codes%' LIMIT 1");
$historyKey = strtoupper($user['user_code'] ?? '');
if ((!$hasPast || $hasPast->num_rows === 0)
    && $hasTechnoPal && $hasTechnoPal->num_rows > 0
    && empty($_SESSION['cenlearn_history_imported'][$historyKey])
    && in_array(strtoupper($user['user_group'] ?? ''), ['TEACHER', 'ADMIN'], true)) {
    if (!defined('CENLEARN_SYNC_LIB_ONLY')) define('CENLEARN_SYNC_LIB_ONLY', true);
    include_once __DIR__ . '/sync_subjects.php';
    if (function_exists('cenlearn_import_past_subject_history')) {
        cenlearn_import_past_subject_history($conn, $user['user_code']);
        $_SESSION['cenlearn_history_imported'][$historyKey] = 1;
    }
}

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

// Active classes (High-Speed Single Pass JOIN with Master Subject Catalog)
$classes = $conn->query("
    SELECT c.*, COALESCE(cm.student_count, 0) AS student_count,
           cat.subject AS cat_subject,
           cat.class_code AS cat_class_code
    FROM classes c 
    LEFT JOIN (
        SELECT cm.class_id, COUNT(DISTINCT cm.user_code) AS student_count 
        FROM class_members cm
        JOIN users u ON cm.user_code = u.user_code
        WHERE u.user_group = 'STUDENT'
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
    WHERE c.teacher_code='$tc' AND (c.is_archived=0 OR c.is_archived IS NULL) AND (c.is_subject_only=0 OR c.is_subject_only IS NULL)
    GROUP BY c.id
    ORDER BY CAST(NULLIF(c.year_level, '') AS UNSIGNED) DESC, c.year_level DESC, c.section ASC, c.class_name ASC
");
$totalClasses = $classes ? $classes->num_rows : 0;
$classRows = [];
if($classes) while($r = $classes->fetch_assoc()) $classRows[] = $r;
// #region agent log
$__dbgCards = [];
foreach ($classRows as $__r) {
    $__dbgCards[] = [
        'id' => (int)$__r['id'],
        'subject' => $__r['subject'] ?? '',
        'shown' => cenlearn_get_exact_subject_code($__r),
        'year' => $__r['year_level'] ?? '',
        'course' => $__r['program_code'] ?? '',
        'section' => $__r['section'] ?? '',
        'students' => (int)($__r['student_count'] ?? 0),
        'school_year' => $__r['school_year'] ?? '',
        'code' => $__r['class_code'] ?? '',
    ];
}
file_put_contents(dirname(__DIR__, 2) . '/debug-ad624f.log', json_encode([
    'sessionId' => 'ad624f',
    'runId' => 'repro8',
    'hypothesisId' => 'V',
    'location' => 'system/teacher/classes.php',
    'message' => 'Classes page rendered for this login',
    'data' => [
        'user_code' => $user['user_code'] ?? '',
        'user_group' => $user['user_group'] ?? '',
        'department' => $user['department'] ?? '',
        'cards' => $__dbgCards,
    ],
    'timestamp' => (int)round(microtime(true) * 1000),
], JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND);
// #endregion
$totalStudents = (int)($conn->query("SELECT COUNT(DISTINCT cm.user_code) AS c FROM class_members cm JOIN classes c ON cm.class_id=c.id JOIN users u ON cm.user_code=u.user_code WHERE c.teacher_code='$tc' AND u.user_group='STUDENT' AND (c.is_archived=0 OR c.is_archived IS NULL) AND (c.is_subject_only=0 OR c.is_subject_only IS NULL)")->fetch_assoc()['c'] ?? 0);

// Archived classes
$archived = $conn->query("
    SELECT c.*, COALESCE(cm.student_count, 0) AS student_count,
           cat.subject AS cat_subject,
           cat.class_code AS cat_class_code
    FROM classes c 
    LEFT JOIN (
        SELECT cm.class_id, COUNT(DISTINCT cm.user_code) AS student_count 
        FROM class_members cm
        JOIN users u ON cm.user_code = u.user_code
        WHERE u.user_group = 'STUDENT'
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
    WHERE c.teacher_code='$tc' AND c.is_archived=1 AND (c.is_subject_only=0 OR c.is_subject_only IS NULL)
    GROUP BY c.id
    ORDER BY CAST(NULLIF(c.year_level, '') AS UNSIGNED) DESC, c.year_level DESC, c.section ASC, c.class_name ASC
");
$archivedRows = [];
if($archived) while($r = $archived->fetch_assoc()) $archivedRows[] = $r;

// Group active classes by year level descending (4th Year -> 3rd Year -> 2nd Year -> 1st Year)
$classesByYear = [];
if (!empty($classRows)) {
    foreach ($classRows as $r) {
        $yl = trim((string)($r['year_level'] ?? ''));
        $key = ($yl !== '' && $yl !== '0') ? $yl : 'Other';
        if (!isset($classesByYear[$key])) {
            $classesByYear[$key] = [];
        }
        $classesByYear[$key][] = $r;
    }
    uksort($classesByYear, function($a, $b) {
        $numA = is_numeric($a) ? (int)$a : -1;
        $numB = is_numeric($b) ? (int)$b : -1;
        if ($numA === $numB) return strcmp($a, $b);
        return $numB - $numA;
    });
}

// Group archived classes by year level descending
$archivedByYear = [];
if (!empty($archivedRows)) {
    foreach ($archivedRows as $r) {
        $yl = trim((string)($r['year_level'] ?? ''));
        $key = ($yl !== '' && $yl !== '0') ? $yl : 'Other';
        if (!isset($archivedByYear[$key])) {
            $archivedByYear[$key] = [];
        }
        $archivedByYear[$key][] = $r;
    }
    uksort($archivedByYear, function($a, $b) {
        $numA = is_numeric($a) ? (int)$a : -1;
        $numB = is_numeric($b) ? (int)$b : -1;
        if ($numA === $numB) return strcmp($a, $b);
        return $numB - $numA;
    });
}

$subjects_query = $conn->query("
    SELECT id, class_code, subject, class_name, program_code FROM classes 
    WHERE teacher_code='$tc' AND is_subject_only=1 
    ORDER BY subject ASC
");
$managed_subjects = [];
if ($subjects_query) {
    while($row = $subjects_query->fetch_assoc()) {
        $managed_subjects[] = $row;
    }
}

include_once __DIR__ . '/../includes/programs.php';


$initials = $user['initials'] ?? 'TC';
$displayName = $user['display_name'] ?? 'Teacher';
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
  <title>CenLearn - Classes</title>
  <link rel="stylesheet" href="<?php echo cenlearn_base_url(); ?>/bower_components/bootstrap/dist/css/bootstrap.min.css">
  <link rel="stylesheet" href="<?php echo cenlearn_base_url(); ?>/bower_components/font-awesome/css/font-awesome.min.css">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="<?php echo cenlearn_base_url(); ?>/dist/css/cenlearn.css">
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <style>
    *,*::before,*::after{box-sizing:border-box;}
    html,body{margin:0;padding:0;overflow-x:hidden;}
    body{font-family:'Inter',sans-serif;background:#f0f4f8;color:#1e293b;}
    .t-sidebar{position:fixed;top:0;left:0;width:240px;height:100vh;background:linear-gradient(180deg,#0f2027 0%,#203a43 55%,#2c5364 100%);display:flex;flex-direction:column;z-index:200;transition:transform .25s cubic-bezier(.4,0,.2,1);transform:translateX(-240px);}
    .t-sidebar.open{transform:translateX(0);}
    @media(min-width: 901px) { .t-sidebar{transform:translateX(0);} }
    .sb-brand{padding:18px 18px 14px;border-bottom:1px solid rgba(255,255,255,.07);}
    .sb-logo{width:34px;height:34px;border-radius:8px;background:linear-gradient(135deg,#10b981,#059669);display:inline-flex;align-items:center;justify-content:center;margin-bottom:6px;box-shadow:0 3px 10px rgba(16,185,129,.35);}
    .sb-logo i{color:#fff;font-size:15px;}
    .sb-brand h2{color:#fff;font-size:16px;font-weight:800;margin:0;}
    .sb-brand h2 span{color:#10b981;}
    .sb-brand p{color:rgba(255,255,255,.3);font-size:9.5px;margin:2px 0 0;}
    .sb-nav{flex:1;padding:10px 0;overflow-y:auto;}
    .sb-nav-sec{padding:8px 18px 4px;font-size:9px;font-weight:700;color:rgba(255,255,255,.22);letter-spacing:1.5px;text-transform:uppercase;}
    .sb-nav ul{list-style:none;margin:0;padding:0;}
    .sb-nav li a{display:flex;align-items:center;gap:10px;padding:9px 18px;color:rgba(255,255,255,.55);text-decoration:none;font-size:12.5px;font-weight:500;transition:all .18s;border-left:3px solid transparent;}
    .sb-nav li a:hover{background:rgba(255,255,255,.06);color:#fff;}
    .sb-nav li.active a{background:rgba(16,185,129,.15);color:#fff;border-left-color:#10b981;}
    .sb-nav li a i{width:16px;text-align:center;font-size:13px;}
    .sb-submenu{list-style:none;padding:0;margin:0;background:rgba(0,0,0,0.15);border-left:3px solid rgba(16,185,129,0.3);}
    .sb-submenu li a{padding:7px 16px 7px 34px !important;font-size:11.5px !important;color:rgba(255,255,255,0.6) !important;border-left:none !important;}
    .sb-submenu li a:hover{color:#fff !important;background:rgba(255,255,255,0.05) !important;}
    .sb-submenu li.active a{color:#fff !important;background:rgba(16,185,129,0.15) !important;font-weight:700;}
    .sb-footer{padding:12px 18px;border-top:1px solid rgba(255,255,255,.07);}
    .sb-user{display:flex;align-items:center;gap:10px;margin-bottom:8px;}
    .sb-av{width:32px;height:32px;border-radius:8px;background:linear-gradient(135deg,#10b981,#059669);display:flex;align-items:center;justify-content:center;font-size:12px;font-weight:800;color:#fff;flex-shrink:0;}
    .sb-meta strong{display:block;color:#fff;font-size:11.5px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:140px;}
    .sb-meta span{color:rgba(255,255,255,.38);font-size:9.5px;}
    .sb-out{display:flex;align-items:center;justify-content:center;gap:6px;padding:7px;width:100%;background:rgba(255,255,255,.06);color:rgba(255,255,255,.55);border:1px solid rgba(255,255,255,.1);border-radius:6px;font-size:11.5px;font-weight:500;text-decoration:none;transition:all .18s;}
    .sb-out:hover{background:rgba(255,255,255,.12);color:#fff;}
    .t-main{margin-left:0;min-height:100vh;display:flex;flex-direction:column;transition:margin 0s;}
    @media(min-width: 901px) { .t-main{margin-left:240px;} }
    .t-topbar{background:#fff;padding:0 28px;height:62px;display:flex;align-items:center;justify-content:space-between;border-bottom:1px solid #e2e8f0;position:sticky;top:0;z-index:50;box-shadow:0 1px 4px rgba(0,0,0,.04);}
    .t-topbar h3{font-size:16px;font-weight:700;color:#0f172a;margin:0;}
    .t-topbar p{font-size:12px;color:#64748b;margin:0;}
    .t-content{padding:26px 28px 52px;flex:1;}
    .top-stats-card {
      background: #ffffff;
      border: 1.5px solid #e2e8f0;
      border-radius: 12px;
      padding: 12px 18px;
      display: grid;
      grid-template-columns: 1fr 1fr 1fr;
      margin-bottom: 18px;
      box-shadow: 0 3px 14px rgba(0, 0, 0, 0.02);
    }
    .stat-item {
      display: flex;
      align-items: center;
      gap: 12px;
    }
    .stat-item:not(:last-child) {
      border-right: 1px solid #f1f5f9;
      padding-right: 14px;
    }
    .stat-item:not(:first-child) {
      padding-left: 14px;
    }
    .stat-circle {
      width: 38px;
      height: 38px;
      border-radius: 50%;
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 15px;
      flex-shrink: 0;
    }
    .stat-info span {
      display: block;
      font-size: 11.5px;
      font-weight: 600;
      color: #64748b;
    }
    .stat-info strong {
      font-size: 18px;
      font-weight: 800;
      line-height: 1.2;
    }

    /* Filter & Tab bar container */
    .filter-tabs-row {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 16px;
      margin-bottom: 24px;
      flex-wrap: wrap;
    }
    .search-box-modern {
      position: relative;
      flex: 1;
      min-width: 280px;
    }
    .search-box-modern input {
      width: 100%;
      padding: 11px 16px 11px 42px;
      border: 1.5px solid #e2e8f0;
      border-radius: 11px;
      font-size: 13px;
      font-family: 'Inter', sans-serif;
      background: #ffffff;
      color: #1e293b;
      box-shadow: 0 2px 6px rgba(0,0,0,0.02);
      transition: all 0.2s;
    }
    .search-box-modern input:focus {
      outline: none;
      border-color: #10b981;
      box-shadow: 0 0 0 3px rgba(16, 185, 129, 0.12);
    }
    .search-box-modern i {
      position: absolute;
      left: 15px;
      top: 50%;
      transform: translateY(-50%);
      color: #94a3b8;
      font-size: 14px;
    }

    .tabs-wrapper {
      display: flex;
      background: #ffffff;
      border: 1.5px solid #e2e8f0;
      border-radius: 12px;
      padding: 4px;
      box-shadow: 0 2px 6px rgba(0,0,0,0.02);
    }
    .tab-btn-modern {
      display: inline-flex;
      align-items: center;
      gap: 8px;
      padding: 8px 18px;
      border: none;
      background: transparent;
      border-radius: 9px;
      font-size: 13px;
      font-weight: 600;
      color: #64748b;
      cursor: pointer;
      font-family: 'Inter', sans-serif;
      transition: all 0.15s;
    }
    .tab-btn-modern:hover {
      color: #0f172a;
    }
    .tab-btn-modern.active {
      color: #10b981;
      background: #ffffff;
      box-shadow: 0 2px 6px rgba(0,0,0,0.04);
      border-bottom: 2px solid #10b981;
    }
    .tab-btn-modern .badge-num {
      padding: 2px 8px;
      border-radius: 99px;
      font-size: 11px;
      font-weight: 700;
    }
    .tab-btn-modern.active .badge-num {
      background: #10b981;
      color: #ffffff;
    }
    .tab-btn-modern:not(.active) .badge-num {
      background: #e2e8f0;
      color: #64748b;
    }

    /* Horizontal Class Row Cards - Exact Match to Reference Design */
    .class-row-card {
      background: #ffffff;
      border: 1px solid #e2e8f0;
      border-radius: 14px;
      padding: 12px 18px;
      margin-bottom: 10px;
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
      width: 48px;
      height: 48px;
      min-width: 48px;
      border-radius: 12px;
      background: linear-gradient(135deg, #1d4ed8 0%, #3b82f6 100%);
      display: flex;
      align-items: center;
      justify-content: center;
      color: #ffffff;
      font-size: 20px;
      flex-shrink: 0;
      box-shadow: 0 4px 12px rgba(37, 99, 235, 0.25);
    }
    .crc-info {
      min-width: 0;
      flex: 1;
    }
    .crc-title {
      font-size: 15px;
      font-weight: 800;
      color: #0f2744;
      margin: 0 0 6px 0;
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
    .meta-item-box i {
      font-size: 14px;
    }
    .meta-text-stack {
      display: flex;
      flex-direction: column;
    }
    .meta-text-stack .meta-val {
      font-weight: 800;
      font-size: 12.5px;
      color: #0f172a;
      line-height: 1.15;
    }
    .meta-text-stack .meta-sub {
      font-size: 10px;
      font-weight: 500;
      color: #64748b;
      line-height: 1.1;
      margin-top: 1px;
    }
    .meta-v-divider {
      width: 1px;
      height: 22px;
      background: #e2e8f0;
      display: inline-block;
      flex-shrink: 0;
    }
    .code-badge-green, .pill-code-green {
      background: #ecfdf5;
      color: #047857;
      font-size: 12px;
      font-weight: 700;
      padding: 5px 12px;
      border-radius: 8px;
      font-family: 'Inter', sans-serif;
      cursor: pointer;
      border: 1px solid #a7f3d0;
      transition: all 0.15s ease;
      display: inline-flex;
      align-items: center;
      gap: 6px;
      line-height: 1.2;
    }
    .code-badge-green:hover, .pill-code-green:hover {
      background: #d1fae5;
      border-color: #6ee7b7;
      color: #065f46;
      transform: translateY(-1px);
    }
    .student-badge-blue, .pill-students-blue {
      background: #eff6ff;
      color: #1d4ed8;
      font-size: 12px;
      font-weight: 700;
      padding: 5px 12px;
      border-radius: 8px;
      border: 1px solid #bfdbfe;
      display: inline-flex;
      align-items: center;
      gap: 6px;
      line-height: 1.2;
      transition: all 0.15s ease;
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
      padding: 6px 14px;
      border-radius: 9px;
      font-size: 12.5px;
      font-weight: 600;
      font-family: 'Inter', sans-serif;
      text-decoration: none;
      cursor: pointer;
      transition: all 0.15s ease-in-out;
      border: none;
      min-height: 36px;
    }
    .crc-btn:hover {
      text-decoration: none;
      transform: translateY(-1px);
    }
    .crc-btn.icon-only {
      width: 34px;
      height: 34px;
      padding: 0;
      font-size: 12px;
      border-radius: 8px;
      min-height: 34px;
    }
    .crc-btn.open-btn {
      background: #0284c7;
      color: #ffffff;
      box-shadow: 0 3px 10px rgba(2, 132, 199, 0.25);
      font-weight: 700;
      padding: 8px 16px;
      font-size: 13px;
      border-radius: 9px;
    }
    .crc-btn.open-btn:hover {
      background: #0369a1;
      box-shadow: 0 5px 15px rgba(2, 132, 199, 0.35);
      color: #ffffff;
      text-decoration: none;
    }
    .crc-btn.record-btn {
      background: #059669;
      color: #ffffff;
      box-shadow: 0 3px 10px rgba(5, 150, 105, 0.25);
      font-weight: 700;
      padding: 8px 16px;
      font-size: 13px;
      border-radius: 9px;
      border: none;
    }
    .crc-btn.record-btn:hover {
      background: #047857;
      box-shadow: 0 5px 15px rgba(5, 150, 105, 0.35);
      color: #ffffff;
      text-decoration: none;
    }
    .crc-btn.leave-btn {
      border: 1px solid #fed7aa;
      background: #fff7ed;
      color: #ea580c;
    }
    .crc-btn.leave-btn:hover {
      background: #ffedd5;
      border-color: #fdba74;
    }
    .crc-btn.archive-btn {
      border: 1px solid #fde68a;
      background: #fffbeb;
      color: #d97706;
    }
    .crc-btn.archive-btn:hover {
      background: #fef3c7;
      border-color: #fcd34d;
    }
    .crc-btn.delete-btn {
      border: 1px solid #fecaca;
      background: #fef2f2;
      color: #dc2626;
    }
    .crc-btn.delete-btn:hover {
      background: #fee2e2;
      border-color: #fca5a5;
    }
    .tab-panel{display:none;}
    .tab-panel.active{display:block;}

    @media (max-width: 860px) {
      .class-row-card {
        padding: 12px 14px;
        gap: 12px;
      }
      .crc-icon {
        width: 42px;
        height: 42px;
        min-width: 42px;
        font-size: 18px;
      }
      .crc-title {
        font-size: 14px;
      }
      .meta-v-divider {
        display: none;
      }
    }
    @media (max-width: 620px) {
      .class-row-card {
        flex-direction: column;
        align-items: flex-start;
        gap: 12px;
        padding: 12px 14px;
      }
      .crc-left {
        width: 100%;
        align-items: flex-start;
      }
      .crc-actions {
        width: 100%;
      }
      .crc-btn.open-btn {
        width: 100%;
        justify-content: center;
      }
    }

    .btn-primary-t{display:inline-flex;align-items:center;gap:7px;padding:10px 20px;background:linear-gradient(135deg,#10b981,#059669);color:#fff;border:none;border-radius:10px;font-size:14px;font-weight:600;font-family:'Inter',sans-serif;cursor:pointer;transition:opacity .18s;box-shadow:0 4px 14px rgba(16,185,129,.25);}
    .btn-primary-t:hover{opacity:.88;color:#fff;}
    .empty-state{text-align:center;padding:72px 24px;background:#fff;border-radius:18px;border:1px solid #e2e8f0;box-shadow:0 4px 16px rgba(0,0,0,.03);}
    .empty-icon{width:80px;height:80px;border-radius:50%;background:linear-gradient(135deg,rgba(16,185,129,.08),rgba(16,185,129,.03));border:2px dashed rgba(16,185,129,.22);display:flex;align-items:center;justify-content:center;margin:0 auto 20px;}
    .empty-icon i{font-size:32px;color:rgba(16,185,129,.45);}
    .empty-state h5{font-size:17px;font-weight:700;color:#374151;margin:0 0 8px;}
    .empty-state p{font-size:13px;color:#94a3b8;margin:0 0 20px;}
    .m-alert{padding:10px 14px;border-radius:9px;font-size:13px;display:flex;align-items:flex-start;gap:8px;margin-top:12px;}
    .m-alert.success{background:#f0fdf4;color:#166534;border:1px solid #bbf7d0;}
    .m-alert.danger{background:#fef2f2;color:#991b1b;border:1px solid #fecaca;}
    footer.t-footer{text-align:center;padding:14px;font-size:11px;color:#94a3b8;border-top:1px solid #e2e8f0;background:#fff;}

    @media(max-width: 768px) {
      .t-topbar {
        padding: 8px 12px !important;
        height: auto !important;
        min-height: 52px !important;
        flex-wrap: wrap !important;
        gap: 8px !important;
      }
      .t-topbar p {
        display: none !important;
      }
      .t-topbar .btn-primary-t {
        padding: 6px 12px !important;
        font-size: 12px !important;
        min-height: 32px !important;
        gap: 4px !important;
      }
      .top-stats-card {
        grid-template-columns: repeat(3, 1fr) !important;
        gap: 6px !important;
        padding: 10px 8px !important;
        margin-bottom: 14px !important;
      }
      .stat-item {
        flex-direction: column !important;
        text-align: center !important;
        gap: 4px !important;
      }
      .stat-item:not(:last-child) {
        border-right: none !important;
        border-bottom: none !important;
        padding-right: 0 !important;
        padding-bottom: 0 !important;
      }
      .stat-item:not(:first-child) {
        padding-left: 0 !important;
      }
      .stat-circle {
        width: 32px !important;
        height: 32px !important;
        font-size: 13px !important;
        margin: 0 auto !important;
      }
      .stat-info span {
        font-size: 10px !important;
      }
      .stat-info strong {
        font-size: 15px !important;
      }
      .search-box-modern {
        min-width: 100% !important;
      }
      .tabs-wrapper {
        width: 100% !important;
      }
      .tab-btn-modern {
        flex: 1 !important;
        justify-content: center !important;
        padding: 7px 8px !important;
        font-size: 12px !important;
      }
      .class-row-card {
        flex-direction: column;
        align-items: flex-start;
        gap: 10px;
        padding: 10px 12px;
      }
      .crc-left {
        width: 100%;
      }
      .crc-actions {
        width: 100%;
        justify-content: flex-start;
        flex-wrap: wrap;
        gap: 6px;
        border-top: 1px dashed #f1f5f9;
        padding-top: 8px;
        margin-top: 2px;
      }
      .crc-btn.open-btn {
        flex: 1;
        justify-content: center;
      }
    }

    /* Year Level Filter Pills */
    .year-filter-bar {
      display: flex;
      align-items: center;
      gap: 8px;
      margin-bottom: 18px;
      overflow-x: auto;
      padding-bottom: 4px;
      scrollbar-width: none;
    }
    .year-filter-bar::-webkit-scrollbar { display: none; }
    .year-pill-btn {
      display: inline-flex;
      align-items: center;
      gap: 7px;
      padding: 6px 14px;
      border-radius: 999px;
      font-size: 12.5px;
      font-weight: 600;
      color: #475569;
      background: #f1f5f9;
      border: 1.5px solid #e2e8f0;
      cursor: pointer;
      white-space: nowrap;
      transition: all .15s ease;
      font-family: 'Inter', sans-serif;
    }
    .year-pill-btn:hover {
      background: #e2e8f0;
      color: #0f172a;
    }
    .year-pill-btn.active {
      background: #0f172a;
      color: #ffffff;
      border-color: #0f172a;
      box-shadow: 0 2px 8px rgba(15, 23, 42, 0.2);
    }
    .year-pill-btn .count-badge {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      padding: 2px 7px;
      border-radius: 999px;
      font-size: 11px;
      font-weight: 700;
      background: rgba(0,0,0,0.08);
      color: inherit;
    }
    .year-pill-btn.active .count-badge {
      background: rgba(255,255,255,0.22);
      color: #fff;
    }

    /* Year Level Group Section Block */
    .year-level-block {
      margin-bottom: 26px;
      transition: all .2s ease;
    }
    .year-level-hdr {
      display: flex;
      align-items: center;
      justify-content: space-between;
      padding: 11px 16px;
      background: #ffffff;
      border: 1px solid #e2e8f0;
      border-left: 4px solid #3b82f6;
      border-radius: 12px;
      margin-bottom: 12px;
      box-shadow: 0 1px 3px rgba(0,0,0,0.02);
    }
    .year-level-hdr.yl-4 { border-left-color: #6366f1; background: linear-gradient(90deg, #f5f3ff 0%, #ffffff 40%); }
    .year-level-hdr.yl-3 { border-left-color: #0ea5e9; background: linear-gradient(90deg, #f0f9ff 0%, #ffffff 40%); }
    .year-level-hdr.yl-2 { border-left-color: #10b981; background: linear-gradient(90deg, #f0fdf4 0%, #ffffff 40%); }
    .year-level-hdr.yl-1 { border-left-color: #f59e0b; background: linear-gradient(90deg, #fffbeb 0%, #ffffff 40%); }
    .year-level-hdr.yl-other { border-left-color: #94a3b8; background: linear-gradient(90deg, #f8fafc 0%, #ffffff 40%); }

    .ylh-left {
      display: flex;
      align-items: center;
      gap: 10px;
    }
    .ylh-badge {
      display: inline-flex;
      align-items: center;
      gap: 6px;
      padding: 4px 12px;
      border-radius: 8px;
      font-size: 12px;
      font-weight: 800;
      letter-spacing: .3px;
      text-transform: uppercase;
    }
    .yl-badge-4 { background: #e0e7ff; color: #4338ca; }
    .yl-badge-3 { background: #e0f2fe; color: #0369a1; }
    .yl-badge-2 { background: #dcfce7; color: #15803d; }
    .yl-badge-1 { background: #fef3c7; color: #b45309; }
    .yl-badge-other { background: #f1f5f9; color: #475569; }

    .ylh-title {
      font-size: 13.5px;
      font-weight: 700;
      color: #1e293b;
    }
    .ylh-right {
      display: flex;
      align-items: center;
      gap: 8px;
    }
    .ylh-count {
      font-size: 12px;
      font-weight: 600;
      color: #64748b;
      background: #f8fafc;
      padding: 3px 10px;
      border-radius: 6px;
      border: 1px solid #e2e8f0;
    }
    .classes-year-cards {
      display: flex;
      flex-direction: column;
      gap: 10px;
    }
  </style>
  <link rel="stylesheet" href="<?php echo cenlearn_base_url(); ?>/dist/css/cenlearn-teacher-ui.css?v=2.2">
  <style>
    body.tch-ui #syncTechnoPalModal.modal { z-index: 100010 !important; }
    body.tch-ui #syncTechnoPalModal .modal-dialog { pointer-events: auto; position: relative; z-index: 1; }
    body.tch-ui #createClassModal.modal { z-index: 100010 !important; }
    body.tch-ui #createClassModal .modal-dialog { pointer-events: auto; position: relative; z-index: 1; }
  </style>
</head>
<body class="tch-ui">
<div class="cl-sidebar-overlay" id="sidebarOverlay" onclick="closeSidebar()"></div>
<aside class="t-sidebar" id="sidebar">
  <div class="sb-brand">
    <div class="sb-logo"><i class="fa fa-graduation-cap"></i></div>
    <h2>Cen<span>Learn</span></h2>
    <p>Learning Management System</p>
  </div>
  <nav class="sb-nav">
    <div class="sb-section">Teacher Menu</div>
    <ul>
      <li><a href="dashboard"><i class="fa fa-th-large"></i> Dashboard</a></li>
      <li class="active"><a href="classes"><i class="fa fa-book"></i> Classes</a></li>
      <li><a href="quizzes"><i class="fa fa-question-circle"></i> Quizzes</a></li>
      <li><a href="assignments"><i class="fa fa-database"></i> Assignments</a></li>
      <li><a href="attendance"><i class="fa fa-calendar-check-o"></i> Attendance</a></li>
      <li><a href="class_record"><i class="fa fa-table"></i> Class Record</a></li>
      <li><a href="subject_repository"><i class="fa fa-archive"></i> Past Subject Repository</a></li>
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
    <div style="display:flex;align-items:center;gap:12px;">
      <button class="cl-hamburger" onclick="openSidebar()" aria-label="Menu"><i class="fa fa-bars"></i></button>
      <div>
        <h3>Classes</h3>
        <p>Manage and organize your classes</p>
      </div>
    </div>
    <div style="display:flex;align-items:center;gap:8px;">
      <button type="button" class="tch-btn-outline" onclick="$('#createClassModal').modal('show')">
        <i class="fa fa-plus"></i> Create Class
      </button>
      <button type="button" class="tch-btn-outline" onclick="openTechnoPalSyncModal()">
        <i class="fa fa-refresh" id="btnSyncSpinIcon"></i> Sync from TechnoPal
      </button>
    </div>
  </header>
  <div class="t-content">
    <div class="top-stats-card">
      <div class="stat-item">
        <div class="stat-circle" style="background:#dcfce7; color:#10b981;"><i class="fa fa-book"></i></div>
        <div class="stat-info">
          <span>Active Classes</span>
          <strong style="color:#10b981;"><?php echo $totalClasses; ?></strong>
        </div>
      </div>
      <div class="stat-item">
        <div class="stat-circle" style="background:#dbeafe; color:#3b82f6;"><i class="fa fa-users"></i></div>
        <div class="stat-info">
          <span>Total Students</span>
          <strong style="color:#3b82f6;"><?php echo $totalStudents; ?></strong>
        </div>
      </div>
      <div class="stat-item">
        <div class="stat-circle" style="background:#ffedd5; color:#f59e0b;"><i class="fa fa-archive"></i></div>
        <div class="stat-info">
          <span>Archived Classes</span>
          <strong style="color:#f59e0b;"><?php echo count($archivedRows); ?></strong>
        </div>
      </div>
    </div>

    <!-- Filter & Tab bar row -->
    <div class="filter-tabs-row">
      <div class="search-box-modern">
        <i class="fa fa-search"></i>
        <input type="text" id="classSearch" placeholder="Search classes by name or subject..." oninput="filterCards()">
      </div>

      <div class="tabs-wrapper">
        <button class="tab-btn-modern active" onclick="switchTab('tab-active',this)">
          Active Classes
          <span class="badge-num"><?php echo $totalClasses; ?></span>
        </button>
        <button class="tab-btn-modern" onclick="switchTab('tab-history',this)">
          Archived
          <span class="badge-num"><?php echo count($archivedRows); ?></span>
        </button>
      </div>
    </div>

    <!-- ── ACTIVE CLASSES TAB ── -->
    <div class="tab-panel active" id="tab-active">
      <?php if(!empty($classRows)): ?>
      
      <!-- Year Level Quick Filter Pills (Higher to Lower: 4th Year -> 1st Year) -->
      <div class="year-filter-bar">
        <button type="button" class="year-pill-btn active" data-year="all" onclick="selectYearFilter('all', this)">
          <i class="fa fa-th-large"></i> All Year Levels
          <span class="count-badge"><?php echo $totalClasses; ?></span>
        </button>
        <?php foreach($classesByYear as $yKey => $yClasses): 
          $yLabel = is_numeric($yKey) ? ($yKey . ($yKey == 1 ? 'st' : ($yKey == 2 ? 'nd' : ($yKey == 3 ? 'rd' : 'th'))) . ' Year') : $yKey;
        ?>
        <button type="button" class="year-pill-btn" data-year="<?php echo htmlspecialchars($yKey); ?>" onclick="selectYearFilter('<?php echo htmlspecialchars($yKey); ?>', this)">
          <i class="fa fa-graduation-cap"></i> <?php echo htmlspecialchars($yLabel); ?>
          <span class="count-badge"><?php echo count($yClasses); ?></span>
        </button>
        <?php endforeach; ?>
      </div>

      <div class="sec-hdr" style="margin-bottom:16px;">
        <h4 style="font-size:15px; font-weight:700; color:#0f172a; margin:0; display:flex; align-items:center; gap:8px;">
          <i class="fa fa-book" style="color:#10b981;"></i> Your Classes
        </h4>
        <span style="font-size:13px; color:#64748b; font-weight:500;" id="visibleCount"><?php echo $totalClasses; ?> class<?php echo $totalClasses!==1?'es':''; ?></span>
      </div>

      <div id="classesGrid">
        <?php foreach($classesByYear as $yKey => $yClasses): 
          $isNum = is_numeric($yKey);
          $yNum = $isNum ? (int)$yKey : 0;
          $yBadgeClass = $isNum && in_array($yNum, [1,2,3,4]) ? ('yl-badge-' . $yNum) : 'yl-badge-other';
          $yHdrClass = $isNum && in_array($yNum, [1,2,3,4]) ? ('yl-' . $yNum) : 'yl-other';
          $yShortTitle = $isNum ? ($yKey . ($yKey == 1 ? 'st' : ($yKey == 2 ? 'nd' : ($yKey == 3 ? 'rd' : 'th'))) . ' Year') : $yKey;
          $ySubTitle = $yNum === 4 ? 'Senior Year Classes' : ($yNum === 3 ? 'Junior Year Classes' : ($yNum === 2 ? 'Sophomore Year Classes' : ($yNum === 1 ? 'Freshman Year Classes' : 'Classes')));
        ?>
        <div class="year-level-block" data-year-block="<?php echo htmlspecialchars($yKey); ?>">
          <div class="year-level-hdr <?php echo $yHdrClass; ?>">
            <div class="ylh-left">
              <span class="ylh-badge <?php echo $yBadgeClass; ?>">
                <i class="fa fa-graduation-cap"></i> <?php echo htmlspecialchars($yShortTitle); ?>
              </span>
              <span class="ylh-title"><?php echo htmlspecialchars($ySubTitle); ?></span>
            </div>
            <div class="ylh-right">
              <span class="ylh-count"><i class="fa fa-book"></i> <?php echo count($yClasses); ?> class<?php echo count($yClasses)!==1?'es':''; ?></span>
            </div>
          </div>

          <div class="classes-year-cards">
            <?php foreach($yClasses as $c): 
              $sc = max(0,(int)$c['student_count']);
              $exactSubjCode = cenlearn_get_exact_subject_code($c);
            ?>
            <div class="class-row-card" data-year="<?php echo htmlspecialchars($yKey); ?>" data-name="<?php echo strtolower(htmlspecialchars($c['class_name'].' '.$exactSubjCode.' '.$c['class_code'].' '.($c['program_code']??'').' '.($c['section']??'').' year '.($c['year_level']??''))); ?>">
              <div class="crc-left">
                <div class="crc-icon">
                  <i class="fa fa-book"></i>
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
                  </div>
                </div>
              </div>

              <div class="crc-actions">
                <a href="class_view?id=<?php echo $c['id']; ?>&tab=materials" class="crc-btn open-btn">
                  <i class="fa fa-folder-open"></i> Open <i class="fa fa-chevron-right" style="font-size:10px;margin-left:2px;"></i>
                </a>
                <button onclick="confirmDelete(<?php echo $c['id']; ?>,'<?php echo htmlspecialchars(addslashes($c['class_name'])); ?>')" class="crc-btn delete-btn icon-only" title="Delete Class">
                  <i class="fa fa-trash"></i>
                </button>
              </div>
            </div>
            <?php endforeach; ?>
          </div>
        </div>
        <?php endforeach; ?>
      </div>
      <?php else: ?>
      <div class="empty-state">
        <div class="empty-icon"><i class="fa fa-folder-open-o"></i></div>
        <h5>No active classes</h5>
        <p>Sync your classes from TechnoPal to start managing students and materials.</p>
        <button class="btn-primary-t" onclick="openTechnoPalSyncModal()"><i class="fa fa-refresh"></i> Sync from TechnoPal</button>
      </div>
      <?php endif; ?>
    </div>

    <!-- ── HISTORY / ARCHIVE TAB ── -->
    <div class="tab-panel" id="tab-history">
      <?php if(!empty($archivedRows)): ?>
      <div class="sec-hdr" style="margin-bottom:16px;">
        <h4 style="font-size:15px; font-weight:700; color:#0f172a; margin:0; display:flex; align-items:center; gap:8px;">
          <i class="fa fa-history" style="color:#92400e;"></i> Archived Classes
        </h4>
        <span style="font-size:13px; color:#64748b; font-weight:500;" id="visibleArchiveCount"><?php echo count($archivedRows); ?> archived</span>
      </div>
      <div id="archiveGrid">
        <?php foreach($archivedByYear as $yKey => $yClasses): 
          $isNum = is_numeric($yKey);
          $yNum = $isNum ? (int)$yKey : 0;
          $yBadgeClass = $isNum && in_array($yNum, [1,2,3,4]) ? ('yl-badge-' . $yNum) : 'yl-badge-other';
          $yHdrClass = $isNum && in_array($yNum, [1,2,3,4]) ? ('yl-' . $yNum) : 'yl-other';
          $yShortTitle = $isNum ? ($yKey . ($yKey == 1 ? 'st' : ($yKey == 2 ? 'nd' : ($yKey == 3 ? 'rd' : 'th'))) . ' Year') : $yKey;
        ?>
        <div class="year-level-block" data-year-block="<?php echo htmlspecialchars($yKey); ?>">
          <div class="year-level-hdr <?php echo $yHdrClass; ?>">
            <div class="ylh-left">
              <span class="ylh-badge <?php echo $yBadgeClass; ?>">
                <i class="fa fa-archive"></i> <?php echo htmlspecialchars($yShortTitle); ?>
              </span>
              <span class="ylh-title">Archived Classes</span>
            </div>
            <div class="ylh-right">
              <span class="ylh-count"><?php echo count($yClasses); ?> archived</span>
            </div>
          </div>
          <div class="classes-year-cards">
            <?php foreach($yClasses as $c): 
              $sc = max(0,(int)$c['student_count']);
              $exactSubjCode = cenlearn_get_exact_subject_code($c);
            ?>
            <div class="class-row-card archived" data-year="<?php echo htmlspecialchars($yKey); ?>" data-name="<?php echo strtolower(htmlspecialchars($c['class_name'].' '.$exactSubjCode.' '.$c['class_code'].' '.($c['school_year']??'').' '.($c['program_code']??'').' '.($c['section']??'').' year '.($c['year_level']??''))); ?>" style="opacity:0.88;">
              <div class="crc-left">
                <div class="crc-icon" style="background:linear-gradient(135deg,#94a3b8,#64748b); box-shadow:0 4px 12px rgba(100,116,139,0.25);">
                  <i class="fa fa-archive"></i>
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

                    <?php if(!empty($c['school_year'])): ?>
                    <span class="meta-v-divider"></span>
                    <span style="background:#fef3c7; color:#92400e; font-size:11px; font-weight:700; padding:4px 9px; border-radius:6px; border:1px solid #fde68a;">
                      S.Y. <?php echo htmlspecialchars($c['school_year']); ?>
                    </span>
                    <?php endif; ?>
                  </div>
                </div>
              </div>

              <div class="crc-actions">
                <a href="class_view?id=<?php echo $c['id']; ?>&tab=materials" class="crc-btn open-btn">
                  <i class="fa fa-folder-open"></i> Open <i class="fa fa-chevron-right" style="font-size:10px;margin-left:2px;"></i>
                </a>
                <button onclick="unarchiveClass(<?php echo $c['id']; ?>,'<?php echo htmlspecialchars(addslashes($c['class_name'])); ?>')" class="crc-btn archive-btn icon-only" style="border-color:#10b981; background:#f0fdf4; color:#059669;" title="Restore to Active">
                  <i class="fa fa-undo"></i>
                </button>
                <button onclick="confirmDelete(<?php echo $c['id']; ?>,'<?php echo htmlspecialchars(addslashes($c['class_name'])); ?>')" class="crc-btn delete-btn icon-only" title="Delete Class">
                  <i class="fa fa-trash"></i>
                </button>
              </div>
            </div>
            <?php endforeach; ?>
          </div>
        </div>
        <?php endforeach; ?>
      </div>
      <?php else: ?>
      <div class="empty-state">
        <div class="empty-icon" style="border-color:rgba(245,158,11,.22);background:linear-gradient(135deg,rgba(245,158,11,.08),rgba(245,158,11,.03));"><i class="fa fa-history" style="color:rgba(245,158,11,.5);"></i></div>
        <h5>No archived classes</h5>
        <p>Past academic-year subjects move here automatically. You can also archive a current class to keep it in history.</p>
      </div>
      <?php endif; ?>
    </div>

  </div>
  <footer class="t-footer">CenLearn</footer>
</div>
<!-- Sync from TechnoPal Modal -->
<div class="modal fade" id="syncTechnoPalModal" tabindex="-1">
  <div class="modal-dialog">
    <div class="modal-content" style="border:none;border-radius:16px;overflow:hidden;box-shadow:0 24px 64px rgba(0,0,0,.18);">
      <div style="padding:18px 22px;display:flex;align-items:center;justify-content:space-between;background:linear-gradient(135deg,#0d9488,#0f766e);">
        <h4 style="color:#fff;font-size:15px;font-weight:700;margin:0;display:flex;align-items:center;gap:8px;">
          <i class="fa fa-refresh"></i> Sync Subjects from TechnoPal
        </h4>
        <button type="button" class="close" data-dismiss="modal" style="color:#fff;opacity:.8;font-size:20px;background:none;border:none;">&times;</button>
      </div>
      <div class="modal-body" style="padding:22px 24px;">
        <p style="font-size:13px;color:#64748b;margin-bottom:16px;line-height:1.5;">
          Import your officially assigned subjects, schedules, and sections from TechnoPal. Enrolled students will automatically be added to your class rosters.
        </p>

        <div style="margin-bottom:14px;">
          <label style="display:block;font-size:12px;font-weight:600;color:#374151;margin-bottom:5px;">Academic Year</label>
          <select id="sync_ay" onchange="toggleCustomAy(this.value)" style="width:100%;padding:10px 13px;border:1.5px solid #e2e8f0;border-radius:9px;font-size:13px;font-family:'Inter',sans-serif;background:#fff;">
            <?php
            $curYear   = (int)date('Y');
            $curMonth  = (int)date('n');
            // Academic year starts around July-August
            $baseAyStart = ($curMonth >= 7) ? $curYear : ($curYear - 1);
            for ($i = 0; $i <= 3; $i++):
              $syStart = $baseAyStart + $i;
              $syEnd   = $syStart + 1;
              $syVal   = "$syStart-$syEnd";
              $isDefault = ($i === 0);
              $label   = ($i === 0) ? "$syVal (Current Academic Year)" : "$syVal (Upcoming Future Year)";
            ?>
              <option value="<?php echo $syVal; ?>" <?php echo $isDefault ? 'selected' : ''; ?>>
                <?php echo $label; ?>
              </option>
            <?php endfor; ?>
            <option value="<?php echo ($baseAyStart - 1) . '-' . $baseAyStart; ?>"><?php echo ($baseAyStart - 1) . '-' . $baseAyStart . ' (Past Year)'; ?></option>
            <option value="custom">Custom Academic Year...</option>
          </select>
          <input type="text" id="sync_ay_custom" placeholder="e.g. 2026-2027" style="display:none;width:100%;margin-top:8px;padding:9px 13px;border:1.5px solid #e2e8f0;border-radius:9px;font-size:13px;font-family:'Inter',sans-serif;background:#fff;" />
        </div>

        <div style="margin-bottom:14px;">
          <label style="display:block;font-size:12px;font-weight:600;color:#374151;margin-bottom:5px;">Semester</label>
          <select id="sync_sem" style="width:100%;padding:10px 13px;border:1.5px solid #e2e8f0;border-radius:9px;font-size:13px;font-family:'Inter',sans-serif;background:#fff;">
            <option value="1" selected>First Semester</option>
            <option value="2">Second Semester</option>
          </select>
        </div>

        <div style="margin-bottom:18px;display:flex;align-items:flex-start;gap:9px;background:#f8fafc;border:1px solid #e2e8f0;padding:10px 12px;border-radius:9px;">
          <input type="checkbox" id="sync_archive_old" value="1" checked style="width:16px;height:16px;margin-top:2px;cursor:pointer;accent-color:#0d9488;">
          <label for="sync_archive_old" style="margin:0;font-size:12px;color:#334155;font-weight:500;cursor:pointer;line-height:1.4;">
            Archive previous academic year classes and move them to <strong>Past Subject Repository</strong>
          </label>
        </div>

        <div id="syncAlert" style="display:none;" class="m-alert"></div>
      </div>
      <div style="padding:14px 22px;background:#f8fafc;border-top:1px solid #f1f5f9;display:flex;justify-content:flex-end;gap:10px;">
        <button type="button" data-dismiss="modal" style="padding:9px 18px;border:1.5px solid #e2e8f0;border-radius:9px;background:#fff;color:#64748b;font-size:13px;font-weight:600;font-family:'Inter',sans-serif;cursor:pointer;">Cancel</button>
        <button type="button" id="btnStartSync" onclick="performTechnoPalSync()" style="display:inline-flex;align-items:center;gap:7px;padding:9px 20px;background:linear-gradient(135deg,#0d9488,#0f766e);color:#fff;border:none;border-radius:9px;font-size:13px;font-weight:600;font-family:'Inter',sans-serif;cursor:pointer;box-shadow:0 3px 10px rgba(13,148,136,.25);">
          <i class="fa fa-cloud-download"></i> Start Sync
        </button>
      </div>
    </div>
  </div>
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

        <!-- Creation Mode Switcher -->
        <div style="display:flex;gap:8px;margin-bottom:16px;background:#f1f5f9;padding:4px;border-radius:10px;">
          <button type="button" class="mode-tab-btn active" id="btnModeStandard" onclick="switchCreateMode('standard')" style="flex:1;padding:8px 12px;border:none;border-radius:8px;font-size:12px;font-weight:700;font-family:'Inter',sans-serif;cursor:pointer;background:#fff;color:#0f172a;box-shadow:0 2px 6px rgba(0,0,0,0.06);transition:all .15s;">
            <i class="fa fa-sliders"></i> Standard (Section Auto-Enroll)
          </button>
          <button type="button" class="mode-tab-btn" id="btnModeMasterList" onclick="switchCreateMode('masterlist')" style="flex:1;padding:8px 12px;border:none;border-radius:8px;font-size:12px;font-weight:700;font-family:'Inter',sans-serif;cursor:pointer;background:transparent;color:#64748b;transition:all .15s;">
            <i class="fa fa-file-text-o"></i> Create via Master List
          </button>
        </div>

        <!-- Program / Course -->
        <div style="margin-bottom:14px;">
          <label style="display:block;font-size:12px;font-weight:600;color:#374151;margin-bottom:5px;">Course / Program <span style="color:#ef4444;">*</span></label>
          <select id="create_program" style="width:100%;padding:10px 13px;border:1.5px solid #e2e8f0;border-radius:9px;font-size:13px;font-family:'Inter',sans-serif;background:#fff;">
            <option value="">— Select course / program —</option>
            <?php if (!empty($BCC_PROGRAMS)): ?>
              <?php foreach ($BCC_PROGRAMS as $p): ?>
                <option value="<?php echo htmlspecialchars($p['code']); ?>"><?php echo htmlspecialchars($p['code'] . ' — ' . ($p['desc'] ?? $p['code'])); ?></option>
              <?php endforeach; ?>
            <?php else: ?>
              <option value="IS">IS — Information Systems</option>
              <option value="CRIM">CRIM — Criminology</option>
              <option value="ARTS">ARTS — Arts (BSOA, AB)</option>
              <option value="EDUCATION">EDUCATION — Education (BEED, BSED, BPED)</option>
            <?php endif; ?>
          </select>
        </div>

        <!-- Subject -->
        <div style="margin-bottom:16px;">
          <label style="display:block;font-size:12px;font-weight:600;color:#374151;margin-bottom:5px;">Subject Name <span style="color:#ef4444;">*</span></label>
          <select id="create_subject" style="width:100%;padding:10px 13px;border:1.5px solid #e2e8f0;border-radius:9px;font-size:13px;font-family:'Inter',sans-serif;background:#fff;">
            <option value="">— Select subject —</option>
            <?php foreach($managed_subjects as $subj): ?>
            <option value="<?php echo htmlspecialchars($subj['subject']); ?>" data-code="<?php echo htmlspecialchars($subj['class_code'] ?? ''); ?>" data-program="<?php echo htmlspecialchars($subj['program_code'] ?? ''); ?>">
              <?php echo htmlspecialchars($subj['subject']); ?><?php if(!empty($subj['class_code'])): ?> (<?php echo htmlspecialchars($subj['class_code']); ?>)<?php endif; ?><?php if(!empty($subj['program_code'])): ?> [<?php echo htmlspecialchars($subj['program_code']); ?>]<?php endif; ?>
            </option>
            <?php endforeach; ?>
          </select>
          <?php if (empty($managed_subjects)): ?>
            <small style="display:block;color:#0d9488;margin-top:5px;font-size:11px;">
              <i class="fa fa-info-circle"></i> No subjects loaded. You can import your official subjects using <b><a href="javascript:void(0)" onclick="openTechnoPalSyncModal()" style="color:#0f766e;font-weight:600;text-decoration:underline;">Sync from TechnoPal</a></b>.
            </small>
          <?php endif; ?>
        </div>

        <!-- Year Level (Applies to both Standard & Master List modes) -->
        <div style="margin-bottom:16px;">
          <label style="display:block;font-size:12px;font-weight:600;color:#374151;margin-bottom:5px;">Year Level <span style="color:#ef4444;">*</span></label>
          <select id="create_year" style="width:100%;padding:10px 13px;border:1.5px solid #e2e8f0;border-radius:9px;font-size:13px;font-family:'Inter',sans-serif;background:#fff;">
            <option value="">— Select year level —</option>
            <option value="1">1st Year</option>
            <option value="2">2nd Year</option>
            <option value="3">3rd Year</option>
            <option value="4">4th Year</option>
          </select>
        </div>

        <!-- Enrollment Restrictions (Standard Mode) -->
        <div id="standardRestrictionContainer" style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:16px;">
          <div style="font-size:10px;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:1px;margin-bottom:14px;display:flex;align-items:center;gap:6px;">
            <i class="fa fa-filter" style="color:#1792bb;font-size:12px;"></i> Auto-Enrollment Restrictions
          </div>
          <div>
            <label style="display:block;font-size:12px;font-weight:600;color:#374151;margin-bottom:8px;">Select Sections <span style="color:#ef4444;">*</span></label>
            <div style="display:flex;flex-wrap:wrap;gap:8px;" id="sectionCheckboxes">
              <?php foreach(range('A', 'J') as $sec): ?>
              <label style="display:inline-flex;align-items:center;gap:6px;padding:5px 14px;border:1.5px solid #e2e8f0;border-radius:8px;cursor:pointer;font-size:12px;font-weight:600;color:#475569;background:#fff;transition:all .15s;user-select:none;" class="sec-lbl" data-sec="<?php echo $sec; ?>">
                <input type="checkbox" class="sec-cb" value="<?php echo $sec; ?>" style="display:none;">
                <i class="fa fa-check" style="display:none;color:#059669;font-size:10px;"></i>
                <span><?php echo $sec; ?></span>
              </label>
              <?php endforeach; ?>
            </div>
          </div>
          <div style="margin-top:10px;padding:8px 11px;background:#eff6ff;border:1px solid #bfdbfe;border-radius:8px;font-size:11px;color:#1d4ed8;display:flex;align-items:center;gap:6px;">
            <i class="fa fa-info-circle"></i> Only students matching course, year level, and selected sections will be auto-enrolled.
          </div>
        </div>

        <!-- Master List Container (Master List Mode) -->
        <div id="masterListContainer" style="display:none;background:#f8fafc;border:1.5px solid #cbd5e1;border-radius:12px;padding:16px;margin-top:14px;">
          <div style="font-size:12px;font-weight:700;color:#059669;text-transform:uppercase;letter-spacing:1px;margin-bottom:10px;display:flex;align-items:center;gap:6px;">
            <i class="fa fa-users" style="font-size:14px;"></i> Student Master List Roster
          </div>

          <div style="margin-bottom:12px;padding:10px 12px;background:#eff6ff;border:1px solid #bfdbfe;border-radius:8px;font-size:11.5px;color:#1e40af;line-height:1.5;">
            <i class="fa fa-info-circle"></i> <b>Required Format:</b> <code>Lastname, Firstname, Middle Name</code> (e.g. <i>Ablaza, John Paul, Esto</i>). CenLearn tracks and auto-enrolls all students without limits.
          </div>

          <!-- File Upload -->
          <div style="margin-bottom:12px;">
            <label style="display:block;font-size:12px;font-weight:600;color:#374151;margin-bottom:4px;">Upload Master List File (Excel / CSV / TXT)</label>
            <input type="file" id="master_list_file" accept=".csv,.txt,.xlsx,.xls" style="width:100%;padding:8px;border:1.5px dashed #cbd5e1;border-radius:8px;font-size:12px;background:#fff;">
          </div>

          <!-- Direct Paste Area -->
          <div style="margin-bottom:8px;">
            <label style="display:block;font-size:12px;font-weight:600;color:#374151;margin-bottom:4px;">Or Paste Student Names (One student per line)</label>
            <textarea id="master_list_text" rows="4" style="width:100%;padding:9px 12px;border:1.5px solid #e2e8f0;border-radius:8px;font-size:12px;font-family:monospace;background:#fff;resize:vertical;" placeholder="Ablaza, John Paul, Esto&#10;Alameda, Cris Rainier, Villares&#10;Alojado, Andrew, Villanueva" oninput="updateMasterListPreview()"></textarea>
            <small style="color:#64748b;font-size:11px;margin-top:2px;display:block;">You can copy-paste columns directly from Excel or Google Sheets.</small>
          </div>

          <!-- Live Preview & Counter -->
          <div id="mlPreviewCard" style="display:none;margin-top:10px;padding:10px 14px;background:#ecfdf5;border:1px solid #a7f3d0;border-radius:10px;">
            <div style="display:flex;align-items:center;justify-content:space-between;">
              <span id="mlCounterBadge" style="font-size:12px;font-weight:700;color:#065f46;"><i class="fa fa-check-circle"></i> <span id="mlCountNumber">0</span> students detected</span>
              <button type="button" id="mlToggleListBtn" onclick="$('#mlPreviewList').slideToggle(120);" style="font-size:11px;background:none;border:none;color:#059669;font-weight:600;text-decoration:underline;cursor:pointer;">View Detected Names</button>
            </div>
            <div id="mlPreviewList" style="display:none;max-height:140px;overflow-y:auto;margin-top:8px;padding-top:8px;border-top:1px dashed #a7f3d0;font-size:11.5px;color:#047857;"></div>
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

<!-- Delete Class Modal -->
<div class="modal fade" id="deleteClassModal" tabindex="-1">
  <div class="modal-dialog modal-sm">
    <div class="modal-content" style="border:none;border-radius:16px;overflow:hidden;box-shadow:0 24px 64px rgba(0,0,0,.18);">
      <div style="padding:18px 22px;display:flex;align-items:center;justify-content:space-between;background:linear-gradient(135deg,#ef4444,#dc2626);">
        <h4 style="color:#fff;font-size:15px;font-weight:700;margin:0;"><i class="fa fa-trash"></i> Delete Class</h4>
        <button type="button" class="close" data-dismiss="modal" style="color:#fff;opacity:.8;font-size:20px;background:none;border:none;">&times;</button>
      </div>
      <div class="modal-body" style="padding:22px;">
        <p style="font-size:13px;color:#374151;margin:0 0 6px;">Are you sure you want to permanently delete this class?</p>
        <p style="font-size:15px;font-weight:700;color:#dc2626;margin:0 0 12px;" id="deleteClassName"></p>
        <p style="font-size:11.5px;color:#64748b;margin:0 0 10px;line-height:1.45;">
          <i class="fa fa-exclamation-triangle" style="color:#ef4444;"></i> This will automatically delete the class and all its records (grades, attendance, quizzes, submissions, learning materials) from the database.
        </p>
        <p style="font-size:11.5px;color:#059669;margin:0;line-height:1.45;">
          <i class="fa fa-check-circle"></i> You can immediately create a new class using the same subject name.
        </p>
        <div id="deleteAlert" style="display:none;margin-top:12px;"></div>
      </div>
      <div style="padding:14px 22px;border-top:1px solid #f1f5f9;display:flex;justify-content:flex-end;gap:10px;">
        <button type="button" style="padding:9px 18px;background:#f1f5f9;color:#475569;border:none;border-radius:9px;font-size:13px;font-weight:600;font-family:'Inter',sans-serif;cursor:pointer;" data-dismiss="modal">Cancel</button>
        <button type="button" id="btnDeleteConfirm" style="padding:9px 20px;background:linear-gradient(135deg,#ef4444,#dc2626);color:#fff;border:none;border-radius:9px;font-size:13px;font-weight:600;font-family:'Inter',sans-serif;cursor:pointer;display:inline-flex;align-items:center;gap:7px;"><i class="fa fa-trash"></i> Delete Class</button>
      </div>
    </div>
  </div>
</div>
<?php include_once __DIR__ . '/../includes/scripts.php'; ?>

<script src="<?php echo cenlearn_base_url(); ?>/plugins/doc_viewer/xlsx.full.min.js"></script>
<script>
const CENLEARN_BASE_URL = '<?php echo cenlearn_base_url(); ?>';
// ── Tab switching ──────────────────────────────────────────────────────────
function switchTab(tabId, btn){
  document.querySelectorAll('.tab-panel').forEach(function(p){ p.classList.remove('active'); });
  document.querySelectorAll('.tab-btn-modern').forEach(function(b){ b.classList.remove('active'); });
  document.getElementById(tabId).classList.add('active');
  btn.classList.add('active');
}

var currentYearFilter = 'all';

function selectYearFilter(year, btn){
  currentYearFilter = (year || 'all').toString().trim();
  document.querySelectorAll('.year-pill-btn').forEach(function(b){ b.classList.remove('active'); });
  if (btn) {
    btn.classList.add('active');
  } else {
    var matching = document.querySelector('.year-pill-btn[data-year="' + currentYearFilter + '"]');
    if (matching) matching.classList.add('active');
  }
  filterCards();
}

function filterCards(){
  var q = (document.getElementById('classSearch').value || '').toLowerCase().trim();
  var blocks = document.querySelectorAll('#classesGrid .year-level-block');
  var totalVisible = 0;

  blocks.forEach(function(block){
    var blockYear = (block.getAttribute('data-year-block') || '').toString().trim();
    var yearMatch = (currentYearFilter === 'all' || currentYearFilter === blockYear);
    var cards = block.querySelectorAll('.class-row-card');
    var blockVisible = 0;

    cards.forEach(function(c){
      var nameMatch = !q || (c.dataset.name && c.dataset.name.includes(q));
      if (yearMatch && nameMatch) {
        c.style.display = 'flex';
        blockVisible++;
        totalVisible++;
      } else {
        c.style.display = 'none';
      }
    });

    if (blockVisible > 0) {
      block.style.display = '';
    } else {
      block.style.display = 'none';
    }
  });

  var el = document.getElementById('visibleCount');
  if(el) el.textContent = totalVisible + ' class' + (totalVisible !== 1 ? 'es' : '');

  filterArchive();
}

function filterArchive(){
  var q = (document.getElementById('classSearch').value || '').toLowerCase().trim();
  var blocks = document.querySelectorAll('#archiveGrid .year-level-block');
  var aVisible = 0;

  blocks.forEach(function(block){
    var blockYear = (block.getAttribute('data-year-block') || '').toString().trim();
    var yearMatch = (currentYearFilter === 'all' || currentYearFilter === blockYear);
    var cards = block.querySelectorAll('.class-row-card');
    var blockCount = 0;

    cards.forEach(function(c){
      var nameMatch = !q || (c.dataset.name && c.dataset.name.includes(q));
      if (yearMatch && nameMatch) {
        c.style.display = 'flex';
        blockCount++;
        aVisible++;
      } else {
        c.style.display = 'none';
      }
    });

    if (blockCount > 0) {
      block.style.display = '';
    } else {
      block.style.display = 'none';
    }
  });

  var aEl = document.getElementById('visibleArchiveCount');
  if(aEl) aEl.textContent = aVisible + ' archived';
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
  $.post(CENLEARN_BASE_URL + '/system/shared/class_archive.php',{action:'archive',class_id:_archiveId,school_year:sy},function(res){
    $('#btnArchiveConfirm').prop('disabled',false).html('<i class="fa fa-archive"></i> Archive');
    if(res.success){ $('#archiveModal').modal('hide'); location.reload(); }
    else alert(res.msg||'Failed to archive.');
  },'json');
});

// ── Unarchive ──────────────────────────────────────────────────────────────
function unarchiveClass(id, name){
  if(!confirm('Restore "'+name+'" to active classes?')) return;
  $.post(CENLEARN_BASE_URL + '/system/shared/class_archive.php',{action:'unarchive',class_id:id},function(res){
    if(res.success) location.reload();
    else alert(res.msg||'Failed to restore.');
  },'json');
}
var currentCreateMode = 'standard';

function switchCreateMode(mode) {
  currentCreateMode = mode;
  if (mode === 'masterlist') {
    $('#btnModeStandard').removeClass('active').css({ background: 'transparent', color: '#64748b', boxShadow: 'none' });
    $('#btnModeMasterList').addClass('active').css({ background: '#fff', color: '#0f172a', boxShadow: '0 2px 6px rgba(0,0,0,0.06)' });
    $('#standardRestrictionContainer').slideUp(150);
    $('#masterListContainer').slideDown(150);
  } else {
    $('#btnModeMasterList').removeClass('active').css({ background: 'transparent', color: '#64748b', boxShadow: 'none' });
    $('#btnModeStandard').addClass('active').css({ background: '#fff', color: '#0f172a', boxShadow: '0 2px 6px rgba(0,0,0,0.06)' });
    $('#masterListContainer').slideUp(150);
    $('#standardRestrictionContainer').slideDown(150);
  }
}

function escapeHtml(str) {
  return String(str || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}

function parseClientMasterLine(raw) {
  var line = (raw || '').trim();
  if (!line) return null;
  if (/^(no\.?|#|student\s*id|id\s*number|user\s*code|last\s*name|student\s*name|name)/i.test(line) && /(name|first|middle|course|program|section|year)/i.test(line)) return null;

  // strip email
  line = line.replace(/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/gi, ' ');
  line = line.replace(/\b\S+@\S*\b/gi, ' ');

  // extract student id
  var codeMatch = line.match(/\b\d{6,15}\b/);
  var code = codeMatch ? codeMatch[0] : '';
  if (code) line = line.replace(code, ' ');

  // strip section / course
  line = line.replace(/\b(?:BSIS|BSIT|BEED|BSED|BSCRIM|ARTS|BSOA|ACT|BLIS|BTVTED|BSNE|CS|IT)[-\s]?\d?[-\s]?[A-Z0-9]*\b/gi, ' ');
  line = line.replace(/\bIS[-\s]?\d*[-A-Z0-9]*\b/gi, ' ');
  line = line.replace(/\bIs-?\d*[-A-Z0-9]*\b/gi, ' ');
  line = line.replace(/\bSec(?:tion)?[-\s]?[A-Z0-9]+\b/gi, ' ');
  line = line.replace(/\bYr(?:ear)?[-\s]?\d+\b/gi, ' ');

  // strip leading row numbers (e.g. "1.", "2)", "3 -")
  line = line.replace(/^\s*#?\d{1,4}(?:[\.\)\:\-]\s*|\s+)/, '').trim();

  var cols = [];
  if (line.indexOf('\t') !== -1) cols = line.split('\t');
  else if (line.indexOf(';') !== -1) cols = line.split(';');
  else if (line.indexOf(',') !== -1) cols = line.split(',');
  else cols = [line];

  cols = cols.map(function(c){ return c.trim(); }).filter(function(c){ return c !== ''; });
  if (cols.length > 0 && /^\d{1,4}[\.\)]?$/.test(cols[0])) cols.shift();

  var ln = '', fn = '', mn = '';
  if (cols.length >= 3) {
    ln = cols[0];
    fn = cols[1];
    mn = cols[2];
  } else if (cols.length === 2) {
    ln = cols[0];
    var rest = cols[1].split(/\s+/);
    if (rest.length > 1) {
      var lastP = rest[rest.length - 1];
      if (/^[A-Z]\.?$/i.test(lastP) || rest.length >= 2) {
        mn = rest.pop().replace(/\.$/, '');
        fn = rest.join(' ');
      } else {
        fn = cols[1];
      }
    } else {
      fn = cols[1];
    }
  } else if (cols.length === 1) {
    var parts = cols[0].split(/\s+/);
    if (parts.length >= 3) {
      ln = parts.shift();
      mn = parts.pop().replace(/\.$/, '');
      fn = parts.join(' ');
    } else if (parts.length === 2) {
      ln = parts[0];
      fn = parts[1];
    } else {
      ln = cols[0];
    }
  }

  if (!ln && !fn) return null;
  return { last: ln, first: fn, middle: mn, code: code };
}

function updateMasterListPreview() {
  var text = $('#master_list_text').val() || '';
  var lines = text.split(/\r\n|\r|\n/);
  var valid = [];
  lines.forEach(function(l){
    var p = parseClientMasterLine(l);
    if (p) valid.push(p);
  });

  if (valid.length > 0) {
    $('#mlCountNumber').text(valid.length);
    var html = '<div style="display:flex;flex-direction:column;gap:3px;">';
    valid.forEach(function(s, idx){
      var nameStr = '<b>' + (idx+1) + '. ' + escapeHtml(s.last) + '</b>, ' + escapeHtml(s.first) + (s.middle ? ' ' + escapeHtml(s.middle) : '');
      var codeStr = s.code ? ' <span style="background:#e0f2fe;color:#0369a1;padding:1px 5px;border-radius:4px;font-size:10px;">ID: ' + escapeHtml(s.code) + '</span>' : '';
      html += '<div style="display:flex;align-items:center;justify-content:space-between;padding:2px 0;"><span>' + nameStr + '</span>' + codeStr + '</div>';
    });
    html += '</div>';
    $('#mlPreviewList').html(html);
    $('#mlPreviewCard').slideDown(150);
  } else {
    $('#mlPreviewCard').slideUp(150);
  }
}

// File change event for instant Excel / CSV reading
$('#master_list_file').on('change', function(e){
  var file = e.target.files[0];
  if (!file) return;

  var ext = file.name.split('.').pop().toLowerCase();
  if ((ext === 'xlsx' || ext === 'xls') && typeof XLSX !== 'undefined') {
    var reader = new FileReader();
    reader.onload = function(evt) {
      try {
        var data = new Uint8Array(evt.target.result);
        var workbook = XLSX.read(data, {type: 'array'});
        var firstSheet = workbook.Sheets[workbook.SheetNames[0]];
        var csv = XLSX.utils.sheet_to_csv(firstSheet);
        if (csv && csv.trim()) {
          $('#master_list_text').val(csv.trim());
          updateMasterListPreview();
        }
      } catch(err) {
        console.log('Client sheet parsing fallback to server:', err);
      }
    };
    reader.readAsArrayBuffer(file);
  } else {
    var reader = new FileReader();
    reader.onload = function(evt) {
      var content = evt.target.result;
      if (content && content.trim()) {
        $('#master_list_text').val(content.trim());
        updateMasterListPreview();
      }
    };
    reader.readAsText(file);
  }
});

$('#btnCreate').on('click',function(){
  var subject=$('#create_subject').val().trim();
  if(!subject){showAlert('#createAlert','danger','Subject name is required.');return;}
  var program=$('#create_program').val();
  var year=$('#create_year').val();
  var checkedSecs = [];
  document.querySelectorAll('#sectionCheckboxes .sec-cb:checked').forEach(function(cb){
    checkedSecs.push(cb.value);
  });
  var section = checkedSecs.join(',');
  if(!program){showAlert('#createAlert','danger','Program is required.');return;}

  if(currentCreateMode === 'standard') {
    if(!year){showAlert('#createAlert','danger','Year level is required.');return;}
    if(!section){showAlert('#createAlert','danger','Section is required.');return;}
  }

  var subjectCode = $('#create_subject option:selected').data('code') || '';

  var fd = new FormData();
  fd.append('action', 'create');
  fd.append('creation_type', currentCreateMode);
  fd.append('subject', subject);
  fd.append('subject_code', subjectCode);
  fd.append('program_code', program);
  fd.append('year_level', year || '1');
  fd.append('section', section || 'A');
  fd.append('schedule_json', '[]');
  fd.append('schedule_room', '');

  if (currentCreateMode === 'masterlist') {
    var mlFileInput = document.getElementById('master_list_file');
    var mlText = ($('#master_list_text').val() || '').trim();
    if (mlText) {
      fd.append('master_list_text', mlText);
    }
    if (mlFileInput && mlFileInput.files.length > 0) {
      fd.append('master_list_file', mlFileInput.files[0]);
    }
    if (!mlText && (!mlFileInput || mlFileInput.files.length === 0)) {
      showAlert('#createAlert', 'danger', 'Please upload a master list file or paste student names (Lastname, Firstname, Middle Name).');
      return;
    }
  }

  $('#btnCreate').prop('disabled', true).html('<i class="fa fa-spinner fa-spin"></i> Creating...');

  $.ajax({
    url: CENLEARN_BASE_URL + '/system/shared/class_save.php',
    type: 'POST',
    data: fd,
    processData: false,
    contentType: false,
    dataType: 'json',
    success: function(res) {
      $('#btnCreate').prop('disabled', false).html('<i class="fa fa-save"></i> Create Class');
      if(res.success){
        var enrollMsg = res.auto_enrolled > 0 ? ' &mdash; <b>' + res.auto_enrolled + '</b> student' + (res.auto_enrolled !== 1 ? 's' : '') + ' enrolled' : '';
        showAlert('#createAlert', 'success', 'Class created!' + enrollMsg);
        setTimeout(function(){ location.reload(); }, 600);
      } else {
        showAlert('#createAlert', 'danger', res.msg);
      }
    },
    error: function() {
      $('#btnCreate').prop('disabled', false).html('<i class="fa fa-save"></i> Create Class');
      showAlert('#createAlert', 'danger', 'Error processing request.');
    }
  });
});
function showAlert(el,type,msg){$(el).attr('class','m-alert '+type).html('<i class="fa fa-'+(type==='success'?'check-circle':'exclamation-circle')+'"></i> <span>'+msg+'</span>').show();}



// Section checkbox toggle
document.querySelectorAll('.sec-lbl').forEach(function(lbl){
  lbl.addEventListener('click',function(e){
    e.preventDefault();
    var cb=this.querySelector('.sec-cb');
    cb.checked=!cb.checked;
    var icon=this.querySelector('i');
    if(cb.checked){
      this.style.background='#f0fdf4';this.style.borderColor='#10b981';this.style.color='#059669';
      if(icon) icon.style.display='inline-block';
    } else {
      this.style.background='#fff';this.style.borderColor='#e2e8f0';this.style.color='#475569';
      if(icon) icon.style.display='none';
    }
  });
});



// ── Dynamic Subject Filter by Selected Program/Course ──────────────────────
var rawManagedSubjects = <?php echo json_encode($managed_subjects); ?>;

function filterSubjectsByProgram() {
  var selectedProg = ($('#create_program').val() || '').trim().toUpperCase();
  var subjectSelect = $('#create_subject');
  var currentVal = subjectSelect.val();

  subjectSelect.empty();
  subjectSelect.append('<option value="">— Select subject —</option>');

  var count = 0;
  rawManagedSubjects.forEach(function(s) {
    var sProg = (s.program_code || '').trim().toUpperCase();
    var isMatch = false;

    if (!selectedProg) {
      isMatch = true;
    } else if (sProg === selectedProg) {
      isMatch = true;
    } else if (selectedProg === 'ARTS' && ['ARTS', 'BSOA', 'AB ENGLISH', 'AB HISTORY', 'AB'].indexOf(sProg) !== -1) {
      isMatch = true;
    } else if (selectedProg === 'EDUCATION' && ['EDUCATION', 'BEED', 'BPED', 'BSED', 'BSED-FILIPINO', 'BSED-MATHEMATICS', 'BSED-SOCIAL STUDIES'].indexOf(sProg) !== -1) {
      isMatch = true;
    } else if ((sProg === 'ARTS' && ['BSOA', 'AB ENGLISH', 'AB HISTORY', 'AB'].indexOf(selectedProg) !== -1) ||
               (sProg === 'EDUCATION' && ['BEED', 'BPED', 'BSED', 'BSED-FILIPINO', 'BSED-MATHEMATICS', 'BSED-SOCIAL STUDIES'].indexOf(selectedProg) !== -1)) {
      isMatch = true;
    }

    if (isMatch) {
      var codeTag = s.class_code ? ' (' + s.class_code + ')' : '';
      var progTag = s.program_code ? ' [' + s.program_code + ']' : '';
      subjectSelect.append($('<option>', {
        value: s.subject,
        text: s.subject + codeTag + progTag,
        'data-program': s.program_code || ''
      }));
      count++;
    }
  });

  if (count === 0 && selectedProg) {
    subjectSelect.append($('<option>', {
      value: '',
      text: '⚠️ No subjects created for ' + selectedProg + ' yet',
      disabled: true
    }));
  } else if (currentVal) {
    subjectSelect.val(currentVal);
  }
}

$('#create_program').on('change', filterSubjectsByProgram);

$('#create_subject').on('change', function(){
  var selectedOpt = $(this).find('option:selected');
  var prog = selectedOpt.attr('data-program');
  if (prog && !$('#create_program').val()) {
    $('#create_program').val(prog);
    filterSubjectsByProgram();
    $(this).val(selectedOpt.val());
  }
});

$('#createClassModal').on('show.bs.modal', function(){
  filterSubjectsByProgram();
});

$('#createClassModal').on('hidden.bs.modal',function(){
  $('#create_subject').val('');
  $('#create_program').val('');
  filterSubjectsByProgram();
  $('#create_year').val('');
  $('#master_list_file').val('');
  $('#master_list_text').val('');
  $('#mlPreviewCard').hide();
  $('#mlPreviewList').empty().hide();
  document.querySelectorAll('.sec-cb').forEach(function(cb){
    cb.checked=false;
    var lbl=cb.closest('.sec-lbl');
    lbl.style.background='#fff';lbl.style.borderColor='#e2e8f0';lbl.style.color='#475569';
    var icon=lbl.querySelector('i');
    if(icon) icon.style.display='none';
  });
  $('#createAlert').hide();
});
var _deleteId=null;
function confirmDelete(id,name){_deleteId=id;$('#deleteClassName').text(name);$('#deleteAlert').hide();$('#btnDeleteConfirm').prop('disabled',false).html('<i class="fa fa-trash"></i> Delete');$('#deleteClassModal').modal('show');}
$('#btnDeleteConfirm').on('click',function(){
  if(!_deleteId)return;
  $(this).prop('disabled',true).html('<i class="fa fa-spinner fa-spin"></i> Deleting...');
  $.post(CENLEARN_BASE_URL + '/system/shared/class_delete.php',{class_id:_deleteId},function(res){
    if(res.success){$('#deleteClassModal').modal('hide');setTimeout(function(){location.reload();},400);}
    else{$('#btnDeleteConfirm').prop('disabled',false).html('<i class="fa fa-trash"></i> Delete');showAlert('#deleteAlert','danger',res.msg);}
  },'json');
});
function leaveClass(id, name){
  confirmDelete(id, name);
}
function archiveClass(id, name){
  if(!confirm('Are you sure you want to archive "' + name + '"?\nThis will move the class to your History / Past Subject Repository.')) return;
  $.post(CENLEARN_BASE_URL + '/system/shared/class_archive.php', { action: 'archive', class_id: id }, function(res){
    if(res.success){
      location.reload();
    } else {
      alert(res.msg || 'Could not archive class.');
    }
  }, 'json').fail(function(){
    alert('Failed to connect to server.');
  });
}
function unarchiveClass(id, name){
  if(!confirm('Restore "' + name + '" back to Active Classes?')) return;
  $.post(CENLEARN_BASE_URL + '/system/shared/class_archive.php', { action: 'unarchive', class_id: id }, function(res){
    if(res.success){
      location.reload();
    } else {
      alert(res.msg || 'Could not restore class.');
    }
  }, 'json').fail(function(){
    alert('Failed to connect to server.');
  });
}
var activeClassId = null;

function toggleSidebarClass(classId, btn) {
  var $btn = $(btn);
  var submenu = $('#classSubmenu');

  // If the same class is clicked, close it
  if (activeClassId === classId) {
    submenu.slideUp(200);
    $btn.removeClass('close-state');
    $btn.html('<i class="fa fa-folder-open"></i> <span class="lbl-text">Open</span> <i class="fa fa-chevron-right" style="font-size:10px;margin-left:2px;"></i>');
    activeClassId = null;
    return;
  }

  // Restore any previously opened class button
  if (activeClassId !== null) {
    var prevBtn = $('.toggle-class-btn[data-class-id="' + activeClassId + '"]');
    if (prevBtn.length) {
      prevBtn.removeClass('close-state');
      prevBtn.html('<i class="fa fa-folder-open"></i> <span class="lbl-text">Open</span> <i class="fa fa-chevron-right" style="font-size:10px;margin-left:2px;"></i>');
    }
  }

  // Update submenu URLs dynamically
  $('#subMaterials').attr('href', 'class_view?id=' + classId + '&tab=materials');
  $('#subClasswork').attr('href', 'class_view?id=' + classId + '&tab=classwork');
  $('#subLiveClass').attr('href', 'class_view?id=' + classId + '&tab=online');
  $('#subPerformance').attr('href', 'class_view?id=' + classId + '&tab=performance');
  $('#subRecord').attr('href', 'class_record_detail?id=' + classId);

  // Expand submenu
  submenu.slideDown(200);
  $btn.addClass('close-state');
  $btn.html('<i class="fa fa-times-circle"></i> <span class="lbl-text">Close</span>');
  activeClassId = classId;

  // If responsive viewport (mobile), trigger sidebar expansion
  if (window.innerWidth <= 900) {
    openSidebar();
  }
}

function toggleCustomAy(val){
  if(val === 'custom'){
    $('#sync_ay_custom').slideDown(150).focus();
  } else {
    $('#sync_ay_custom').slideUp(150);
  }
}

function openTechnoPalSyncModal(){
  $('#syncAlert').hide();
  $('#btnStartSync').prop('disabled', false).html('<i class="fa fa-cloud-download"></i> Start Sync');
  $('#syncTechnoPalModal').modal('show');
}

function performTechnoPalSync(){
  var ay = $('#sync_ay').val();
  if(ay === 'custom'){
    ay = $.trim($('#sync_ay_custom').val());
    if(!ay){
      $('#syncAlert').removeClass('success').addClass('m-alert danger').css('background', '#fef2f2').css('color', '#991b1b').css('borderColor', '#fecaca').html('<i class="fa fa-exclamation-circle"></i> Please enter an Academic Year (e.g. 2026-2027).').show();
      return;
    }
  }
  var sem = $('#sync_sem').val();
  var archiveOld = $('#sync_archive_old').is(':checked') ? 1 : 0;
  var btn = $('#btnStartSync');
  var alertBox = $('#syncAlert');

  btn.prop('disabled', true).html('<i class="fa fa-spinner fa-spin"></i> Syncing with TechnoPal...');
  alertBox.removeClass('danger success').addClass('m-alert').css('background', '#eff6ff').css('color', '#1e40af').css('borderColor', '#bfdbfe').html('<i class="fa fa-spinner fa-spin"></i> Connecting to TechnoPal API and syncing subjects & students for ' + ay + '...').show();

  var syncUrl = (typeof CENLEARN_BASE_URL !== 'undefined' && CENLEARN_BASE_URL) ? (CENLEARN_BASE_URL + '/sync_subjects') : 'sync_subjects.php';

  $.ajax({
    url: syncUrl,
    type: 'POST',
    data: { ay: ay, sem: sem, archive_old: archiveOld },
    dataType: 'json',
    timeout: 120000,
    success: function(res){
      if(res.success){
        alertBox.removeClass('danger').addClass('m-alert success').css('background', '#f0fdf4').css('color', '#166534').css('borderColor', '#bbf7d0').html('<i class="fa fa-check-circle"></i> ' + res.msg).show();
        btn.html('<i class="fa fa-check"></i> Synced!').css('background', '#10b981');
        setTimeout(function(){
          $('#syncTechnoPalModal').modal('hide');
          location.reload();
        }, 1400);
      } else {
        btn.prop('disabled', false).html('<i class="fa fa-cloud-download"></i> Start Sync');
        alertBox.removeClass('success').addClass('m-alert danger').css('background', '#fef2f2').css('color', '#991b1b').css('borderColor', '#fecaca').html('<i class="fa fa-exclamation-circle"></i> ' + (res.msg || 'Sync failed.')).show();
      }
    },
    error: function(xhr, status, err){
      btn.prop('disabled', false).html('<i class="fa fa-cloud-download"></i> Start Sync');
      var errMsg = 'Sync failed. Please verify network connection or TechnoPal server status.';
      if (status === 'timeout') {
        errMsg = 'Sync timed out. TechnoPal is taking longer than expected to respond. Please try again.';
      } else if (xhr && xhr.responseJSON && xhr.responseJSON.msg) {
        errMsg = xhr.responseJSON.msg;
      }
      alertBox.removeClass('success').addClass('m-alert danger').css('background', '#fef2f2').css('color', '#991b1b').css('borderColor', '#fecaca').html('<i class="fa fa-exclamation-circle"></i> ' + errMsg).show();
    }
  });
}

function openSidebar(){document.getElementById('sidebar').classList.add('open');document.getElementById('sidebarOverlay').classList.add('active');}
function closeSidebar(){document.getElementById('sidebar').classList.remove('open');document.getElementById('sidebarOverlay').classList.remove('active');}
</script>
</body>
</html>
