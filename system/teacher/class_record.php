<?php
include_once __DIR__ . '/../includes/session.php';
include_once __DIR__ . '/../includes/conn.php';
include_once __DIR__ . '/../includes/programs.php';

// Authentication & Role check
if (!in_array(strtoupper($user['user_group'] ?? ''), ['TEACHER', 'ADMIN', 'HEAD', 'DEPT_HEAD', 'SUPERADMIN'])) {
    header('Location: ' . cenlearn_base_url() . '/dashboard');
    exit;
}

$tc = $conn->real_escape_string($user['user_code']);
$role = strtoupper($user['user_group'] ?? '');
$myDept = strtoupper(trim($user['department'] ?? ''));
$isDeptHead = in_array($role, ['ADMIN', 'HEAD', 'DEPT_HEAD', 'SUPERADMIN']) && !empty($myDept);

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

if (!function_exists('cenlearn_group_classes_by_year')) {
    function cenlearn_group_classes_by_year($rows) {
        $grouped = [];
        if (!empty($rows)) {
            foreach ($rows as $r) {
                $yl = trim((string)($r['year_level'] ?? ''));
                $key = ($yl !== '' && $yl !== '0') ? $yl : 'Other';
                if (!isset($grouped[$key])) {
                    $grouped[$key] = [];
                }
                $grouped[$key][] = $r;
            }
            uksort($grouped, function($a, $b) {
                $numA = is_numeric($a) ? (int)$a : -1;
                $numB = is_numeric($b) ? (int)$b : -1;
                if ($numA === $numB) return strcmp($a, $b);
                return $numB - $numA;
            });
        }
        return $grouped;
    }
}

// ── 1. Fetch Teacher Active Classes ──
$myClassesQ = $conn->query("
    SELECT c.*, 
           COALESCE(cm.student_count, 0) AS student_count,
           cat.subject AS cat_subject,
           cat.class_code AS cat_class_code,
           u.first_name AS teacher_first,
           u.last_name AS teacher_last
    FROM classes c
    JOIN users u ON c.teacher_code = u.user_code
    LEFT JOIN (
        SELECT cm.class_id, COUNT(DISTINCT cm.user_code) AS student_count 
        FROM class_members cm
        JOIN users u2 ON cm.user_code = u2.user_code
        WHERE (u2.user_group = 'STUDENT' OR u2.user_group IS NULL OR u2.user_group = '')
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
$myClassRows = [];
if ($myClassesQ) {
    while ($r = $myClassesQ->fetch_assoc()) $myClassRows[] = $r;
}
$totalMyClasses = count($myClassRows);
$totalMyStudents = (int)($conn->query("
    SELECT COUNT(DISTINCT cm.user_code) AS c 
    FROM class_members cm 
    JOIN classes c ON cm.class_id = c.id 
    LEFT JOIN users u ON cm.user_code = u.user_code 
    WHERE c.teacher_code = '$tc' 
      AND (u.user_group = 'STUDENT' OR u.user_group IS NULL OR u.user_group = '') 
      AND cm.user_code != c.teacher_code 
      AND (c.is_archived = 0 OR c.is_archived IS NULL) 
      AND (c.is_subject_only = 0 OR c.is_subject_only IS NULL)
")->fetch_assoc()['c'] ?? 0);

// ── 2. Fetch Teacher Archived Classes ──
$myArchivedQ = $conn->query("
    SELECT c.*, 
           COALESCE(cm.student_count, 0) AS student_count,
           cat.subject AS cat_subject,
           cat.class_code AS cat_class_code,
           u.first_name AS teacher_first,
           u.last_name AS teacher_last
    FROM classes c
    JOIN users u ON c.teacher_code = u.user_code
    LEFT JOIN (
        SELECT cm.class_id, COUNT(DISTINCT cm.user_code) AS student_count 
        FROM class_members cm
        JOIN users u2 ON cm.user_code = u2.user_code
        WHERE (u2.user_group = 'STUDENT' OR u2.user_group IS NULL OR u2.user_group = '')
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
      AND c.is_archived = 1 
      AND (c.is_subject_only = 0 OR c.is_subject_only IS NULL)
    GROUP BY c.id 
    ORDER BY CAST(NULLIF(c.year_level, '') AS UNSIGNED) DESC, c.year_level DESC, c.section ASC, c.class_name ASC
");
$myArchivedRows = [];
if ($myArchivedQ) {
    while ($r = $myArchivedQ->fetch_assoc()) $myArchivedRows[] = $r;
}

// ── 3. If Department Head: Fetch Department Active and Archived Classes ──
$deptClassRows = [];
$deptArchivedRows = [];
$deptTeachers = [];
$totalDeptStudents = 0;

if ($isDeptHead) {
    $assignedPrograms = function_exists('get_programs_for_department') ? get_programs_for_department($myDept) : [$myDept];
    if (!empty($user['program_description'])) {
        $dbProgs = array_filter(array_map('trim', explode(',', $user['program_description'])));
        if (!empty($dbProgs)) {
            $assignedPrograms = array_unique(array_merge($assignedPrograms, $dbProgs));
        }
    }
    $deptEsc = $conn->real_escape_string($myDept);
    $progEscList = array_map(function($p) use ($conn) { return "'" . $conn->real_escape_string($p) . "'"; }, $assignedPrograms);
    $inProgs = !empty($progEscList) ? implode(',', $progEscList) : "'$deptEsc'";

    $deptQ = $conn->query("
        SELECT c.*, 
               COALESCE(cm.student_count, 0) AS student_count,
               cat.subject AS cat_subject,
               cat.class_code AS cat_class_code,
               u.first_name AS teacher_first,
               u.last_name AS teacher_last
        FROM classes c
        JOIN users u ON c.teacher_code = u.user_code
        LEFT JOIN (
            SELECT cm.class_id, COUNT(DISTINCT cm.user_code) AS student_count 
            FROM class_members cm
            JOIN users u2 ON cm.user_code = u2.user_code
            WHERE (u2.user_group = 'STUDENT' OR u2.user_group IS NULL OR u2.user_group = '')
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
        WHERE (u.department = '$deptEsc' OR c.program_code IN ($inProgs))
          AND (c.is_archived = 0 OR c.is_archived IS NULL)
          AND (c.is_subject_only = 0 OR c.is_subject_only IS NULL)
        GROUP BY c.id
        ORDER BY CAST(NULLIF(c.year_level, '') AS UNSIGNED) DESC, c.year_level DESC, c.section ASC, c.class_name ASC
    ");
    if ($deptQ) {
        while ($r = $deptQ->fetch_assoc()) {
            $deptClassRows[] = $r;
            $tCode = $r['teacher_code'] ?? '';
            $tName = trim(($r['teacher_first'] ?? '') . ' ' . ($r['teacher_last'] ?? '')) ?: $tCode;
            if ($tCode) {
                if (!isset($deptTeachers[$tCode])) {
                    $deptTeachers[$tCode] = ['name' => $tName, 'count' => 0];
                }
                $deptTeachers[$tCode]['count']++;
            }
        }
    }

    $totalDeptStudents = (int)($conn->query("
        SELECT COUNT(DISTINCT cm.user_code) AS c 
        FROM class_members cm 
        JOIN classes c ON cm.class_id = c.id 
        JOIN users u ON c.teacher_code = u.user_code
        LEFT JOIN users stu ON cm.user_code = stu.user_code 
        WHERE (u.department = '$deptEsc' OR c.program_code IN ($inProgs))
          AND (stu.user_group = 'STUDENT' OR stu.user_group IS NULL OR stu.user_group = '') 
          AND cm.user_code != c.teacher_code 
          AND (c.is_archived = 0 OR c.is_archived IS NULL) 
          AND (c.is_subject_only = 0 OR c.is_subject_only IS NULL)
    ")->fetch_assoc()['c'] ?? 0);

    $deptArchivedQ = $conn->query("
        SELECT c.*, 
               COALESCE(cm.student_count, 0) AS student_count,
               cat.subject AS cat_subject,
               cat.class_code AS cat_class_code,
               u.first_name AS teacher_first,
               u.last_name AS teacher_last
        FROM classes c
        JOIN users u ON c.teacher_code = u.user_code
        LEFT JOIN (
            SELECT cm.class_id, COUNT(DISTINCT cm.user_code) AS student_count 
            FROM class_members cm
            JOIN users u2 ON cm.user_code = u2.user_code
            WHERE (u2.user_group = 'STUDENT' OR u2.user_group IS NULL OR u2.user_group = '')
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
        WHERE (u.department = '$deptEsc' OR c.program_code IN ($inProgs))
          AND c.is_archived = 1 
          AND (c.is_subject_only = 0 OR c.is_subject_only IS NULL)
        GROUP BY c.id 
        ORDER BY CAST(NULLIF(c.year_level, '') AS UNSIGNED) DESC, c.year_level DESC, c.section ASC, c.class_name ASC
    ");
    $deptArchivedTeachers = [];
    if ($deptArchivedQ) {
        while ($r = $deptArchivedQ->fetch_assoc()) {
            $deptArchivedRows[] = $r;
            $tCode = $r['teacher_code'] ?? '';
            $tName = trim(($r['teacher_first'] ?? '') . ' ' . ($r['teacher_last'] ?? '')) ?: $tCode;
            if ($tCode) {
                if (!isset($deptArchivedTeachers[$tCode])) {
                    $deptArchivedTeachers[$tCode] = ['name' => $tName, 'count' => 0];
                }
                $deptArchivedTeachers[$tCode]['count']++;
            }
        }
    }
}
$totalDeptClasses = count($deptClassRows);

// ── 4. Batch Pre-fetch Column Counts ──
$allIds = array_unique(array_filter(array_merge(
    array_column($myClassRows, 'id'),
    array_column($myArchivedRows, 'id'),
    array_column($deptClassRows, 'id'),
    array_column($deptArchivedRows, 'id')
)));

$classSummary = [];
$totalGradedCols = 0;
if (!empty($allIds)) {
    $idList = implode(',', array_map('intval', $allIds));
    $colQ = $conn->query("SELECT class_id, COUNT(*) AS n FROM class_record_columns WHERE class_id IN ($idList) GROUP BY class_id");
    if ($colQ) {
        while ($row = $colQ->fetch_assoc()) {
            $classSummary[(int)$row['class_id']] = ['columns' => (int)$row['n']];
            $totalGradedCols += (int)$row['n'];
        }
    }
}

// ── 5. Group by Year Level (4th Year -> 1st Year Descending) ──
$myClassesByYear = cenlearn_group_classes_by_year($myClassRows);
$myArchivedByYear = cenlearn_group_classes_by_year($myArchivedRows);
$deptClassesByYear = $isDeptHead ? cenlearn_group_classes_by_year($deptClassRows) : [];
$deptArchivedByYear = $isDeptHead ? cenlearn_group_classes_by_year($deptArchivedRows) : [];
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
  <link rel="stylesheet" href="<?php echo cenlearn_base_url(); ?>/bower_components/bootstrap/dist/css/bootstrap.min.css">
  <link rel="stylesheet" href="<?php echo cenlearn_base_url(); ?>/bower_components/font-awesome/css/font-awesome.min.css">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="<?php echo cenlearn_base_url(); ?>/dist/css/cenlearn.css">
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="<?php echo cenlearn_base_url(); ?>/dist/css/cenlearn-teacher-ui.css?v=2.8">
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
    .t-content { padding: 26px 28px 52px; flex: 1; }

    /* ── Top Stats Card ── */
    .top-stats-card {
      background: #ffffff;
      border: 1.5px solid #e2e8f0;
      border-radius: 12px;
      padding: 12px 18px;
      display: grid;
      grid-template-columns: <?php echo $isDeptHead ? '1fr 1fr 1fr 1fr' : '1fr 1fr 1fr'; ?>;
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

    /* ── Filter & Tab Bar Row ── */
    .filter-tabs-row {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 16px;
      margin-bottom: 22px;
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
    .tab-btn-modern:hover { color: #0f172a; }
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

    /* ── Year Level Filter Pills ── */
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

    /* ── Department Faculty Filter Bar ── */
    .dept-faculty-bar {
      margin-bottom: 16px;
      display: flex;
      align-items: center;
      gap: 12px;
      background: #ffffff;
      border: 1px solid #e2e8f0;
      padding: 10px 16px;
      border-radius: 12px;
      box-shadow: 0 1px 3px rgba(0,0,0,0.02);
    }

    /* ── Year Level Group Section Block ── */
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

    /* ── Horizontal Class Row Cards ── */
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
      box-shadow: 0 8px 24px rgba(16, 185, 129, 0.12), 0 2px 6px rgba(15, 23, 42, 0.04);
      border-color: #a7f3d0;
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
      background: linear-gradient(135deg, #059669 0%, #10b981 100%);
      display: flex;
      align-items: center;
      justify-content: center;
      color: #ffffff;
      font-size: 20px;
      flex-shrink: 0;
      box-shadow: 0 4px 12px rgba(16, 185, 129, 0.25);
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
    .meta-item-box i { font-size: 14px; }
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
    .code-badge-green {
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
    .code-badge-green:hover {
      background: #d1fae5;
      border-color: #6ee7b7;
      color: #065f46;
      transform: translateY(-1px);
    }
    .student-badge-blue {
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
    }
    .score-badge-purple {
      background: #f5f3ff;
      color: #6d28d9;
      font-size: 12px;
      font-weight: 700;
      padding: 5px 12px;
      border-radius: 8px;
      border: 1px solid #ddd6fe;
      display: inline-flex;
      align-items: center;
      gap: 6px;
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
      padding: 8px 16px;
      border-radius: 9px;
      font-size: 13px;
      font-weight: 700;
      font-family: 'Inter', sans-serif;
      text-decoration: none;
      cursor: pointer;
      transition: all 0.15s ease-in-out;
      border: none;
      min-height: 36px;
      white-space: nowrap;
    }
    .crc-btn:hover { text-decoration: none; transform: translateY(-1px); }
    .crc-btn.record-btn {
      background: #059669;
      color: #ffffff;
      box-shadow: 0 3px 10px rgba(5, 150, 105, 0.25);
    }
    .crc-btn.record-btn:hover {
      background: #047857;
      box-shadow: 0 5px 15px rgba(5, 150, 105, 0.35);
      color: #ffffff;
    }
    .crc-btn.view-btn {
      border: 1.5px solid #e2e8f0;
      background: #f8fafc;
      color: #475569;
      font-weight: 600;
      padding: 8px 14px;
    }
    .crc-btn.view-btn:hover {
      background: #f1f5f9;
      color: #0f172a;
      border-color: #cbd5e1;
    }

    .tab-panel { display: none; }
    .tab-panel.active { display: block; }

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
      background: linear-gradient(135deg, rgba(16,185,129,.1), rgba(16,185,129,.03));
      border: 2px dashed rgba(16,185,129,.3);
      display: flex; align-items: center; justify-content: center;
      margin: 0 auto 16px;
    }
    .empty-icon i { font-size: 28px; color: #10b981; }
    .empty-state h5 { font-size: 16px; font-weight: 700; color: #1e293b; margin: 0 0 6px; }
    .empty-state p { font-size: 13px; color: #64748b; margin: 0 0 18px; }

    footer.t-footer {
      text-align: center; padding: 16px; font-size: 11px;
      color: #94a3b8; border-top: 1px solid #e2e8f0; background: #fff;
    }

    /* ── Responsive Layout ── */
    @media (max-width: 860px) {
      .top-stats-card {
        grid-template-columns: repeat(2, 1fr) !important;
        gap: 12px !important;
      }
      .stat-item:nth-child(2) {
        border-right: none !important;
      }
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
      .crc-title { font-size: 14px; }
      .meta-v-divider { display: none; }
    }
    @media (max-width: 620px) {
      .t-content { padding: 16px 14px 44px; }
      .top-stats-card { grid-template-columns: 1fr !important; }
      .stat-item:not(:last-child) { border-right: none !important; border-bottom: 1px solid #f1f5f9; padding-bottom: 10px; }
      .stat-item:not(:first-child) { padding-left: 0 !important; padding-top: 10px; }
      .class-row-card {
        flex-direction: column;
        align-items: flex-start;
        gap: 12px;
      }
      .crc-left { width: 100%; align-items: flex-start; }
      .crc-actions {
        width: 100%;
        border-top: 1px dashed #f1f5f9;
        padding-top: 10px;
        margin-top: 2px;
      }
      .crc-btn.record-btn, .crc-btn.view-btn {
        flex: 1;
        justify-content: center;
      }
    }
  </style>
</head>
<body class="tch-ui">
<div class="cl-sidebar-overlay" id="sidebarOverlay" onclick="closeSidebar()"></div>

<aside class="t-sidebar" id="sidebar">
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
      <li class="active"><a href="class_record"><i class="fa fa-table"></i> Class Record</a></li>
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
      <li><a href="class_record?tab=dept-archived"><i class="fa fa-history"></i> Dept Records History</a></li>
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

<div class="t-main">
  <header class="t-topbar">
    <div style="display:flex;align-items:center;gap:12px;">
      <button class="cl-hamburger" onclick="openSidebar()" aria-label="Menu"><i class="fa fa-bars"></i></button>
      <div>
        <h3>Subject Class Records</h3>
        <p>View, grade, and record attendance and scores across classes</p>
      </div>
    </div>
    <div style="display:flex;align-items:center;gap:8px;">
      <a href="classes" style="display:inline-flex;align-items:center;gap:7px;padding:9px 16px;background:#ffffff;border:1.5px solid #e2e8f0;border-radius:10px;font-size:13px;font-weight:600;color:#475569;text-decoration:none;transition:all .18s;box-shadow:0 1px 3px rgba(0,0,0,0.03);">
        <i class="fa fa-book" style="color:#10b981;"></i> Go to Classes
      </a>
    </div>
  </header>

  <div class="t-content">
    <!-- ── TOP STATS CARD ── -->
    <div class="top-stats-card">
      <?php if($isDeptHead): ?>
      <div class="stat-item">
        <div class="stat-circle" style="background:#dcfce7; color:#10b981;"><i class="fa fa-table"></i></div>
        <div class="stat-info">
          <span>My Classes</span>
          <strong style="color:#10b981;"><?php echo $totalMyClasses; ?></strong>
        </div>
      </div>
      <div class="stat-item">
        <div class="stat-circle" style="background:#ccfbf1; color:#0d9488;"><i class="fa fa-cubes"></i></div>
        <div class="stat-info">
          <span>Dept Classes</span>
          <strong style="color:#0d9488;"><?php echo $totalDeptClasses; ?></strong>
        </div>
      </div>
      <div class="stat-item">
        <div class="stat-circle" style="background:#dbeafe; color:#3b82f6;"><i class="fa fa-graduation-cap"></i></div>
        <div class="stat-info">
          <span>Dept Students</span>
          <strong style="color:#3b82f6;"><?php echo $totalDeptStudents; ?></strong>
        </div>
      </div>
      <div class="stat-item">
        <div class="stat-circle" style="background:#f3e8ff; color:#8b5cf6;"><i class="fa fa-check-square-o"></i></div>
        <div class="stat-info">
          <span>Graded Columns</span>
          <strong style="color:#8b5cf6;"><?php echo $totalGradedCols; ?></strong>
        </div>
      </div>
      <?php else: ?>
      <div class="stat-item">
        <div class="stat-circle" style="background:#dcfce7; color:#10b981;"><i class="fa fa-table"></i></div>
        <div class="stat-info">
          <span>Active Records</span>
          <strong style="color:#10b981;"><?php echo $totalMyClasses; ?></strong>
        </div>
      </div>
      <div class="stat-item">
        <div class="stat-circle" style="background:#dbeafe; color:#3b82f6;"><i class="fa fa-users"></i></div>
        <div class="stat-info">
          <span>Total Students</span>
          <strong style="color:#3b82f6;"><?php echo $totalMyStudents; ?></strong>
        </div>
      </div>
      <div class="stat-item">
        <div class="stat-circle" style="background:#f3e8ff; color:#8b5cf6;"><i class="fa fa-check-square-o"></i></div>
        <div class="stat-info">
          <span>Graded Columns</span>
          <strong style="color:#8b5cf6;"><?php echo $totalGradedCols; ?></strong>
        </div>
      </div>
      <?php endif; ?>
    </div>

    <!-- ── FILTER & TAB BAR ROW ── -->
    <div class="filter-tabs-row">
      <div class="search-box-modern">
        <i class="fa fa-search"></i>
        <input type="text" id="crSearch" placeholder="Search class records by name, subject, course, or instructor..." oninput="filterCards()">
      </div>

      <div class="tabs-wrapper">
        <button class="tab-btn-modern active" onclick="switchTab('tab-my', this)">
          <i class="fa fa-table"></i> <?php echo $isDeptHead ? 'My Classes' : 'Active Classes'; ?>
          <span class="badge-num"><?php echo $totalMyClasses; ?></span>
        </button>
        <?php if($isDeptHead): ?>
        <button class="tab-btn-modern" onclick="switchTab('tab-dept', this)">
          <i class="fa fa-cubes"></i> Department Classes
          <span class="badge-num"><?php echo $totalDeptClasses; ?></span>
        </button>
        <?php endif; ?>
        <button class="tab-btn-modern" onclick="switchTab('tab-archived', this)" style="display:none;">
          <i class="fa fa-history"></i> <?php echo $isDeptHead ? 'My Past Records' : 'Past Records History'; ?>
          <span class="badge-num"><?php echo count($myArchivedRows); ?></span>
        </button>
        <?php if($isDeptHead): ?>
        <button class="tab-btn-modern" onclick="switchTab('tab-dept-archived', this)" style="display:none;">
          <i class="fa fa-history"></i> Dept Past Records History
          <span class="badge-num"><?php echo count($deptArchivedRows); ?></span>
        </button>
        <?php endif; ?>
      </div>
    </div>

    <!-- ── TAB: MY CLASSES (OR ACTIVE CLASSES FOR TEACHER) ── -->
    <div class="tab-panel active" id="tab-my">
      <?php if(!empty($myClassRows)): ?>
        <!-- Year Level Quick Filter Pills -->
        <div class="year-filter-bar">
          <button type="button" class="year-pill-btn active" data-year="all" onclick="selectYearFilter('all', this)">
            <i class="fa fa-th-large"></i> All Year Levels
            <span class="count-badge"><?php echo $totalMyClasses; ?></span>
          </button>
          <?php foreach($myClassesByYear as $yKey => $yClasses): 
            $yLabel = is_numeric($yKey) ? ($yKey . ($yKey == 1 ? 'st' : ($yKey == 2 ? 'nd' : ($yKey == 3 ? 'rd' : 'th'))) . ' Year') : $yKey;
          ?>
          <button type="button" class="year-pill-btn" data-year="<?php echo htmlspecialchars($yKey); ?>" onclick="selectYearFilter('<?php echo htmlspecialchars($yKey); ?>', this)">
            <i class="fa fa-graduation-cap"></i> <?php echo htmlspecialchars($yLabel); ?>
            <span class="count-badge"><?php echo count($yClasses); ?></span>
          </button>
          <?php endforeach; ?>
        </div>

        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:16px;">
          <h4 style="font-size:15px; font-weight:700; color:#0f172a; margin:0; display:flex; align-items:center; gap:8px;">
            <i class="fa fa-table" style="color:#10b981;"></i> <?php echo $isDeptHead ? 'Your Assigned Class Records' : 'Your Class Records'; ?>
          </h4>
          <span style="font-size:13px; color:#64748b; font-weight:500;" class="visible-count"><?php echo $totalMyClasses; ?> record<?php echo $totalMyClasses!==1?'s':''; ?></span>
        </div>

        <div class="classes-container">
          <?php foreach($myClassesByYear as $yKey => $yClasses): 
            $isNum = is_numeric($yKey);
            $yNum = $isNum ? (int)$yKey : 0;
            $yBadgeClass = $isNum && in_array($yNum, [1,2,3,4]) ? ('yl-badge-' . $yNum) : 'yl-badge-other';
            $yHdrClass = $isNum && in_array($yNum, [1,2,3,4]) ? ('yl-' . $yNum) : 'yl-other';
            $yShortTitle = $isNum ? ($yKey . ($yKey == 1 ? 'st' : ($yKey == 2 ? 'nd' : ($yKey == 3 ? 'rd' : 'th'))) . ' Year') : $yKey;
            $ySubTitle = $yNum === 4 ? 'Senior Year Class Records' : ($yNum === 3 ? 'Junior Year Class Records' : ($yNum === 2 ? 'Sophomore Year Class Records' : ($yNum === 1 ? 'Freshman Year Class Records' : 'General Class Records')));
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
                <span class="ylh-count"><i class="fa fa-table"></i> <?php echo count($yClasses); ?> record<?php echo count($yClasses)!==1?'s':''; ?></span>
              </div>
            </div>

            <div class="classes-year-cards">
              <?php foreach($yClasses as $c): 
                $sc = max(0, (int)$c['student_count']);
                $cid = (int)$c['id'];
                $exactSubjCode = cenlearn_get_exact_subject_code($c);
                $colCount = (int)($classSummary[$cid]['columns'] ?? 0);
              ?>
              <div class="class-row-card" data-year="<?php echo htmlspecialchars($yKey); ?>" data-teacher="<?php echo htmlspecialchars($c['teacher_code'] ?? ''); ?>" data-name="<?php echo strtolower(htmlspecialchars($c['class_name'].' '.$exactSubjCode.' '.$c['class_code'].' '.($c['program_code']??'').' '.($c['section']??'').' year '.($c['year_level']??''))); ?>">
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

                      <?php if($colCount > 0): ?>
                      <span class="meta-v-divider"></span>
                      <span class="score-badge-purple">
                        <i class="fa fa-check-circle"></i> <?php echo $colCount; ?> graded column<?php echo $colCount!==1?'s':''; ?>
                      </span>
                      <?php endif; ?>

                      <?php
                        $savedClassTerm = function_exists('cenlearn_get_class_term') ? cenlearn_get_class_term($conn, $cid) : 'midterm';
                        $isFinalTerm = ($savedClassTerm === 'final');
                      ?>
                      <span class="meta-v-divider"></span>
                      <span style="background:<?php echo $isFinalTerm ? '#fef3c7' : '#ecfdf5'; ?>;color:<?php echo $isFinalTerm ? '#92400e' : '#047857'; ?>;border:1px solid <?php echo $isFinalTerm ? '#fde68a' : '#a7f3d0'; ?>;font-size:12px;font-weight:700;padding:5px 12px;border-radius:8px;display:inline-flex;align-items:center;gap:6px;">
                        <i class="fa fa-clock-o"></i> <?php echo ucfirst($savedClassTerm); ?> Term
                      </span>
                    </div>
                  </div>
                </div>

                <div class="crc-actions">
                  <a href="class_record_detail?id=<?php echo $cid; ?>" class="crc-btn record-btn">
                    <i class="fa fa-table"></i> Open Record <i class="fa fa-chevron-right" style="font-size:10px;margin-left:2px;"></i>
                  </a>
                  <a href="class_view?id=<?php echo $cid; ?>" class="crc-btn view-btn">
                    <i class="fa fa-folder-open"></i> Class
                  </a>
                </div>
              </div>
              <?php endforeach; ?>
            </div>
          </div>
          <?php endforeach; ?>
        </div>
      <?php else: ?>
        <div class="empty-state">
          <div class="empty-icon"><i class="fa fa-table"></i></div>
          <h5>No active class records</h5>
          <p>Sync your classes from TechnoPal in the Classes page to start recording scores and attendance.</p>
          <a href="classes" style="display:inline-flex;align-items:center;gap:7px;padding:9px 20px;background:linear-gradient(135deg,#10b981,#059669);color:#fff;border-radius:10px;font-size:13px;font-weight:600;text-decoration:none;box-shadow:0 3px 10px rgba(16,185,129,.25);">
            <i class="fa fa-book"></i> Go to Classes
          </a>
        </div>
      <?php endif; ?>
    </div>

    <!-- ── TAB: DEPARTMENT CLASSES (DEPARTMENT HEAD ONLY) ── -->
    <?php if($isDeptHead): ?>
    <div class="tab-panel" id="tab-dept">
      <?php if(!empty($deptClassRows)): ?>
        <!-- Faculty Filter Bar -->
        <div class="dept-faculty-bar">
          <i class="fa fa-users" style="color:#059669; font-size:15px;"></i>
          <span style="font-size:13px; font-weight:700; color:#1e293b;">Department Faculty Filter:</span>
          <select id="facultyFilter" onchange="filterCards()" style="padding:6px 14px; border:1.5px solid #cbd5e1; border-radius:8px; font-size:12.5px; font-family:'Inter',sans-serif; color:#0f172a; background:#f8fafc; outline:none; cursor:pointer;">
            <option value="all">All Department Faculty (<?php echo count($deptClassRows); ?> classes)</option>
            <?php foreach($deptTeachers as $tCode => $tData): ?>
              <option value="<?php echo htmlspecialchars($tCode); ?>">
                <?php echo htmlspecialchars($tData['name']); ?> (<?php echo $tData['count']; ?> classes)
              </option>
            <?php endforeach; ?>
          </select>
        </div>

        <!-- Year Level Quick Filter Pills -->
        <div class="year-filter-bar">
          <button type="button" class="year-pill-btn active" data-year="all" onclick="selectYearFilter('all', this)">
            <i class="fa fa-th-large"></i> All Year Levels
            <span class="count-badge"><?php echo $totalDeptClasses; ?></span>
          </button>
          <?php foreach($deptClassesByYear as $yKey => $yClasses): 
            $yLabel = is_numeric($yKey) ? ($yKey . ($yKey == 1 ? 'st' : ($yKey == 2 ? 'nd' : ($yKey == 3 ? 'rd' : 'th'))) . ' Year') : $yKey;
          ?>
          <button type="button" class="year-pill-btn" data-year="<?php echo htmlspecialchars($yKey); ?>" onclick="selectYearFilter('<?php echo htmlspecialchars($yKey); ?>', this)">
            <i class="fa fa-graduation-cap"></i> <?php echo htmlspecialchars($yLabel); ?>
            <span class="count-badge"><?php echo count($yClasses); ?></span>
          </button>
          <?php endforeach; ?>
        </div>

        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:16px;">
          <h4 style="font-size:15px; font-weight:700; color:#0f172a; margin:0; display:flex; align-items:center; gap:8px;">
            <i class="fa fa-cubes" style="color:#0d9488;"></i> Department Class Records (<?php echo htmlspecialchars($myDept); ?> Department)
          </h4>
          <span style="font-size:13px; color:#64748b; font-weight:500;" class="visible-count"><?php echo $totalDeptClasses; ?> record<?php echo $totalDeptClasses!==1?'s':''; ?></span>
        </div>

        <div class="classes-container">
          <?php foreach($deptClassesByYear as $yKey => $yClasses): 
            $isNum = is_numeric($yKey);
            $yNum = $isNum ? (int)$yKey : 0;
            $yBadgeClass = $isNum && in_array($yNum, [1,2,3,4]) ? ('yl-badge-' . $yNum) : 'yl-badge-other';
            $yHdrClass = $isNum && in_array($yNum, [1,2,3,4]) ? ('yl-' . $yNum) : 'yl-other';
            $yShortTitle = $isNum ? ($yKey . ($yKey == 1 ? 'st' : ($yKey == 2 ? 'nd' : ($yKey == 3 ? 'rd' : 'th'))) . ' Year') : $yKey;
            $ySubTitle = $yNum === 4 ? 'Senior Year Department Records' : ($yNum === 3 ? 'Junior Year Department Records' : ($yNum === 2 ? 'Sophomore Year Department Records' : ($yNum === 1 ? 'Freshman Year Department Records' : 'General Department Records')));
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
                <span class="ylh-count"><i class="fa fa-table"></i> <?php echo count($yClasses); ?> record<?php echo count($yClasses)!==1?'s':''; ?></span>
              </div>
            </div>

            <div class="classes-year-cards">
              <?php foreach($yClasses as $c): 
                $sc = max(0, (int)$c['student_count']);
                $cid = (int)$c['id'];
                $exactSubjCode = cenlearn_get_exact_subject_code($c);
                $colCount = (int)($classSummary[$cid]['columns'] ?? 0);
                $teacherName = trim(($c['teacher_first'] ?? '') . ' ' . ($c['teacher_last'] ?? '')) ?: ($c['teacher_code'] ?? 'Faculty');
              ?>
              <div class="class-row-card" data-year="<?php echo htmlspecialchars($yKey); ?>" data-teacher="<?php echo htmlspecialchars($c['teacher_code'] ?? ''); ?>" data-name="<?php echo strtolower(htmlspecialchars($c['class_name'].' '.$exactSubjCode.' '.$c['class_code'].' '.($c['program_code']??'').' '.($c['section']??'').' '.$teacherName.' year '.($c['year_level']??''))); ?>">
                <div class="crc-left">
                  <div class="crc-icon" style="background: linear-gradient(135deg, #0d9488 0%, #14b8a6 100%); box-shadow: 0 4px 12px rgba(13, 148, 136, 0.25);">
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

                      <span class="meta-v-divider"></span>
                      <div class="meta-item-box">
                        <i class="fa fa-user-circle-o" style="color:#059669;"></i>
                        <div class="meta-text-stack">
                          <span class="meta-val"><?php echo htmlspecialchars($teacherName); ?></span>
                          <span class="meta-sub">Instructor</span>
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

                      <?php if($colCount > 0): ?>
                      <span class="meta-v-divider"></span>
                      <span class="score-badge-purple">
                        <i class="fa fa-check-circle"></i> <?php echo $colCount; ?> graded column<?php echo $colCount!==1?'s':''; ?>
                      </span>
                      <?php endif; ?>

                      <?php
                        $savedClassTerm = function_exists('cenlearn_get_class_term') ? cenlearn_get_class_term($conn, $cid) : 'midterm';
                        $isFinalTerm = ($savedClassTerm === 'final');
                      ?>
                      <span class="meta-v-divider"></span>
                      <span style="background:<?php echo $isFinalTerm ? '#fef3c7' : '#ecfdf5'; ?>;color:<?php echo $isFinalTerm ? '#92400e' : '#047857'; ?>;border:1px solid <?php echo $isFinalTerm ? '#fde68a' : '#a7f3d0'; ?>;font-size:12px;font-weight:700;padding:5px 12px;border-radius:8px;display:inline-flex;align-items:center;gap:6px;">
                        <i class="fa fa-clock-o"></i> <?php echo ucfirst($savedClassTerm); ?> Term
                      </span>
                    </div>
                  </div>
                </div>

                <div class="crc-actions">
                  <a href="class_record_detail?id=<?php echo $cid; ?>" class="crc-btn record-btn">
                    <i class="fa fa-table"></i> Open Record <i class="fa fa-chevron-right" style="font-size:10px;margin-left:2px;"></i>
                  </a>
                  <a href="class_view?id=<?php echo $cid; ?>" class="crc-btn view-btn">
                    <i class="fa fa-folder-open"></i> Class
                  </a>
                </div>
              </div>
              <?php endforeach; ?>
            </div>
          </div>
          <?php endforeach; ?>
        </div>
      <?php else: ?>
        <div class="empty-state">
          <div class="empty-icon"><i class="fa fa-cubes"></i></div>
          <h5>No department class records found</h5>
          <p>There are no active classes registered under the <?php echo htmlspecialchars($myDept); ?> Department.</p>
        </div>
      <?php endif; ?>
    </div>
    <?php endif; ?>

    <!-- ── TAB: ARCHIVED RECORDS ── -->
    <div class="tab-panel" id="tab-archived">
      <?php if(!empty($myArchivedRows)): ?>
        <!-- Year Level Quick Filter Pills -->
        <div class="year-filter-bar">
          <button type="button" class="year-pill-btn active" data-year="all" onclick="selectYearFilter('all', this)">
            <i class="fa fa-th-large"></i> All Year Levels
            <span class="count-badge"><?php echo count($myArchivedRows); ?></span>
          </button>
          <?php foreach($myArchivedByYear as $yKey => $yClasses): 
            $yLabel = is_numeric($yKey) ? ($yKey . ($yKey == 1 ? 'st' : ($yKey == 2 ? 'nd' : ($yKey == 3 ? 'rd' : 'th'))) . ' Year') : $yKey;
          ?>
          <button type="button" class="year-pill-btn" data-year="<?php echo htmlspecialchars($yKey); ?>" onclick="selectYearFilter('<?php echo htmlspecialchars($yKey); ?>', this)">
            <i class="fa fa-graduation-cap"></i> <?php echo htmlspecialchars($yLabel); ?>
            <span class="count-badge"><?php echo count($yClasses); ?></span>
          </button>
          <?php endforeach; ?>
        </div>

        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:16px;">
          <h4 style="font-size:15px; font-weight:700; color:#0f172a; margin:0; display:flex; align-items:center; gap:8px;">
            <i class="fa fa-history" style="color:#f59e0b;"></i> <?php echo $isDeptHead ? 'My Past Class Records (History)' : 'Past Class Records History'; ?>
          </h4>
          <span style="font-size:13px; color:#64748b; font-weight:500;" class="visible-count"><?php echo count($myArchivedRows); ?> past record<?php echo count($myArchivedRows)!==1?'s':''; ?></span>
        </div>

        <div class="classes-container">
          <?php foreach($myArchivedByYear as $yKey => $yClasses): 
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
                  <i class="fa fa-graduation-cap"></i> <?php echo htmlspecialchars($yShortTitle); ?>
                </span>
                <span class="ylh-title">Archived Class Records</span>
              </div>
              <div class="ylh-right">
                <span class="ylh-count"><i class="fa fa-archive"></i> <?php echo count($yClasses); ?> archived</span>
              </div>
            </div>

            <div class="classes-year-cards">
              <?php foreach($yClasses as $c): 
                $sc = max(0, (int)$c['student_count']);
                $cid = (int)$c['id'];
                $exactSubjCode = cenlearn_get_exact_subject_code($c);
                $colCount = (int)($classSummary[$cid]['columns'] ?? 0);
              ?>
              <div class="class-row-card" style="opacity: 0.9;" data-year="<?php echo htmlspecialchars($yKey); ?>" data-teacher="<?php echo htmlspecialchars($c['teacher_code'] ?? ''); ?>" data-name="<?php echo strtolower(htmlspecialchars($c['class_name'].' '.$exactSubjCode.' '.$c['class_code'].' '.($c['program_code']??'').' '.($c['section']??'').' year '.($c['year_level']??''))); ?>">
                <div class="crc-left">
                  <div class="crc-icon" style="background: linear-gradient(135deg, #64748b 0%, #475569 100%); box-shadow: 0 4px 12px rgba(100, 116, 139, 0.25);">
                    <i class="fa fa-archive"></i>
                  </div>
                  <div class="crc-info">
                    <h5 class="crc-title"><?php echo htmlspecialchars($c['class_name']); ?> <span style="font-size:10px; font-weight:700; color:#b45309; background:#fef3c7; border:1px solid #fde68a; padding:2px 8px; border-radius:99px; vertical-align:middle; text-transform:uppercase;">Archived</span></h5>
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

                      <?php if($colCount > 0): ?>
                      <span class="meta-v-divider"></span>
                      <span class="score-badge-purple">
                        <i class="fa fa-check-circle"></i> <?php echo $colCount; ?> graded column<?php echo $colCount!==1?'s':''; ?>
                      </span>
                      <?php endif; ?>
                    </div>
                  </div>
                </div>

                <div class="crc-actions">
                  <a href="class_record_detail?id=<?php echo $cid; ?>" class="crc-btn record-btn" style="background:#475569;">
                    <i class="fa fa-table"></i> Open Record <i class="fa fa-chevron-right" style="font-size:10px;margin-left:2px;"></i>
                  </a>
                  <a href="class_view?id=<?php echo $cid; ?>" class="crc-btn view-btn">
                    <i class="fa fa-folder-open"></i> Class
                  </a>
                </div>
              </div>
              <?php endforeach; ?>
            </div>
          </div>
          <?php endforeach; ?>
        </div>
      <?php else: ?>
        <div class="empty-state">
          <div class="empty-icon" style="background:rgba(245,158,11,.1); border-color:rgba(245,158,11,.3);"><i class="fa fa-history" style="color:#f59e0b;"></i></div>
          <h5>No past class records</h5>
          <p>Past class records from previous semesters and terms will appear here.</p>
        </div>
      <?php endif; ?>
    </div>

    <!-- ── TAB: DEPARTMENT PAST CLASS RECORDS HISTORY ── -->
    <?php if($isDeptHead): ?>
    <div class="tab-panel" id="tab-dept-archived">
      <?php if(!empty($deptArchivedRows)): ?>
        <!-- Faculty Filter Bar -->
        <div class="dept-faculty-bar">
          <i class="fa fa-history" style="color:#d97706; font-size:15px;"></i>
          <span style="font-size:13px; font-weight:700; color:#1e293b;">Department Faculty Filter:</span>
          <select id="deptArchivedFacultyFilter" onchange="filterCards()" style="padding:6px 14px; border:1.5px solid #cbd5e1; border-radius:8px; font-size:12.5px; font-family:'Inter',sans-serif; color:#0f172a; background:#f8fafc; outline:none; cursor:pointer;">
            <option value="all">All Department Faculty (<?php echo count($deptArchivedRows); ?> past classes)</option>
            <?php foreach($deptArchivedTeachers as $tCode => $tData): ?>
              <option value="<?php echo htmlspecialchars($tCode); ?>">
                <?php echo htmlspecialchars($tData['name']); ?> (<?php echo $tData['count']; ?> past classes)
              </option>
            <?php endforeach; ?>
          </select>
        </div>

        <!-- Year Level Quick Filter Pills -->
        <div class="year-filter-bar">
          <button type="button" class="year-pill-btn active" data-year="all" onclick="selectYearFilter('all', this)">
            <i class="fa fa-th-large"></i> All Year Levels
            <span class="count-badge"><?php echo count($deptArchivedRows); ?></span>
          </button>
          <?php foreach($deptArchivedByYear as $yKey => $yClasses): 
            $yLabel = is_numeric($yKey) ? ($yKey . ($yKey == 1 ? 'st' : ($yKey == 2 ? 'nd' : ($yKey == 3 ? 'rd' : 'th'))) . ' Year') : $yKey;
          ?>
          <button type="button" class="year-pill-btn" data-year="<?php echo htmlspecialchars($yKey); ?>" onclick="selectYearFilter('<?php echo htmlspecialchars($yKey); ?>', this)">
            <i class="fa fa-graduation-cap"></i> <?php echo htmlspecialchars($yLabel); ?>
            <span class="count-badge"><?php echo count($yClasses); ?></span>
          </button>
          <?php endforeach; ?>
        </div>

        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:16px;">
          <h4 style="font-size:15px; font-weight:700; color:#0f172a; margin:0; display:flex; align-items:center; gap:8px;">
            <i class="fa fa-history" style="color:#d97706;"></i> Department Past Class Records History (<?php echo htmlspecialchars($myDept); ?> Department)
          </h4>
          <span style="font-size:13px; color:#64748b; font-weight:500;" class="visible-count"><?php echo count($deptArchivedRows); ?> past record<?php echo count($deptArchivedRows)!==1?'s':''; ?></span>
        </div>

        <div class="classes-container">
          <?php foreach($deptArchivedByYear as $yKey => $yClasses): 
            $isNum = is_numeric($yKey);
            $yNum = $isNum ? (int)$yKey : 0;
            $yBadgeClass = $isNum && in_array($yNum, [1,2,3,4]) ? ('yl-badge-' . $yNum) : 'yl-badge-other';
            $yHdrClass = $isNum && in_array($yNum, [1,2,3,4]) ? ('yl-' . $yNum) : 'yl-other';
            $yShortTitle = $isNum ? ($yKey . ($yKey == 1 ? 'st' : ($yKey == 2 ? 'nd' : ($yKey == 3 ? 'rd' : 'th'))) . ' Year') : $yKey;
            $ySubTitle = $yNum === 4 ? 'Senior Year Past Class Records' : ($yNum === 3 ? 'Junior Year Past Class Records' : ($yNum === 2 ? 'Sophomore Year Past Class Records' : ($yNum === 1 ? 'Freshman Year Past Class Records' : 'General Past Class Records')));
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
                <span class="ylh-count"><i class="fa fa-history"></i> <?php echo count($yClasses); ?> past record<?php echo count($yClasses)!==1?'s':''; ?></span>
              </div>
            </div>

            <div class="classes-year-cards">
              <?php foreach($yClasses as $c): 
                $sc = max(0, (int)$c['student_count']);
                $cid = (int)$c['id'];
                $exactSubjCode = cenlearn_get_exact_subject_code($c);
                $colCount = (int)($classSummary[$cid]['columns'] ?? 0);
                $teacherName = trim(($c['teacher_first'] ?? '') . ' ' . ($c['teacher_last'] ?? '')) ?: ($c['teacher_code'] ?? 'Faculty');
              ?>
              <div class="class-row-card" style="opacity:0.92;" data-year="<?php echo htmlspecialchars($yKey); ?>" data-teacher="<?php echo htmlspecialchars($c['teacher_code'] ?? ''); ?>" data-name="<?php echo strtolower(htmlspecialchars($c['class_name'].' '.$exactSubjCode.' '.$c['class_code'].' '.($c['program_code']??'').' '.($c['section']??'').' '.$teacherName.' year '.($c['year_level']??''))); ?>">
                <div class="crc-left">
                  <div class="crc-icon" style="background: linear-gradient(135deg, #d97706 0%, #b45309 100%); box-shadow: 0 4px 12px rgba(217, 119, 6, 0.25);">
                    <i class="fa fa-history"></i>
                  </div>
                  <div class="crc-info">
                    <h5 class="crc-title"><?php echo htmlspecialchars($c['class_name']); ?> <span style="font-size:10px; font-weight:700; color:#b45309; background:#fef3c7; border:1px solid #fde68a; padding:2px 8px; border-radius:99px; vertical-align:middle; text-transform:uppercase;">Past Record</span></h5>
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

                      <span class="meta-v-divider"></span>
                      <div class="meta-item-box">
                        <i class="fa fa-user-circle-o" style="color:#059669;"></i>
                        <div class="meta-text-stack">
                          <span class="meta-val"><?php echo htmlspecialchars($teacherName); ?></span>
                          <span class="meta-sub">Instructor</span>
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

                      <?php if($colCount > 0): ?>
                      <span class="meta-v-divider"></span>
                      <span class="score-badge-purple">
                        <i class="fa fa-check-circle"></i> <?php echo $colCount; ?> graded column<?php echo $colCount!==1?'s':''; ?>
                      </span>
                      <?php endif; ?>
                    </div>
                  </div>
                </div>

                <div class="crc-actions">
                  <a href="class_record_detail?id=<?php echo $cid; ?>" class="crc-btn record-btn" style="background:#475569;">
                    <i class="fa fa-table"></i> Open Record <i class="fa fa-chevron-right" style="font-size:10px;margin-left:2px;"></i>
                  </a>
                  <a href="class_view?id=<?php echo $cid; ?>" class="crc-btn view-btn">
                    <i class="fa fa-folder-open"></i> Class
                  </a>
                </div>
              </div>
              <?php endforeach; ?>
            </div>
          </div>
          <?php endforeach; ?>
        </div>
      <?php else: ?>
        <div class="empty-state">
          <div class="empty-icon" style="background:rgba(217,119,6,.1); border-color:rgba(217,119,6,.3);"><i class="fa fa-history" style="color:#d97706;"></i></div>
          <h5>No past department class records</h5>
          <p>Past class records from previous semesters and terms for the <?php echo htmlspecialchars($myDept); ?> Department will appear here.</p>
        </div>
      <?php endif; ?>
    </div>
    <?php endif; ?>

  </div>
  <footer class="t-footer">CenLearn LMS</footer>
</div>

<script src="<?php echo cenlearn_base_url(); ?>/bower_components/jquery/dist/jquery.min.js"></script>
<script src="<?php echo cenlearn_base_url(); ?>/bower_components/bootstrap/dist/js/bootstrap.min.js"></script>
<script>
var currentTab = 'tab-my';
var currentYearFilter = 'all';

function switchTab(tabId, btn) {
  currentTab = tabId;
  document.querySelectorAll('.tab-panel').forEach(function(p){ p.classList.remove('active'); });
  document.querySelectorAll('.tab-btn-modern').forEach(function(b){ b.classList.remove('active'); });
  var target = document.getElementById(tabId);
  if (target) target.classList.add('active');
  if (btn) btn.classList.add('active');

  // Synchronize year filter in the newly active tab
  var activePanel = document.querySelector('.tab-panel.active');
  if (activePanel) {
    var matchingPill = activePanel.querySelector('.year-pill-btn[data-year="' + currentYearFilter + '"]');
    if (!matchingPill) {
      currentYearFilter = 'all';
      matchingPill = activePanel.querySelector('.year-pill-btn[data-year="all"]');
    }
    activePanel.querySelectorAll('.year-pill-btn').forEach(function(b){ b.classList.remove('active'); });
    if (matchingPill) matchingPill.classList.add('active');
  }

  filterCards();
}

function selectYearFilter(year, btn) {
  currentYearFilter = (year || 'all').toString().trim();
  var activePanel = document.querySelector('.tab-panel.active');
  if (activePanel) {
    activePanel.querySelectorAll('.year-pill-btn').forEach(function(b){ b.classList.remove('active'); });
  }
  if (btn) btn.classList.add('active');
  filterCards();
}

function filterCards() {
  var q = (document.getElementById('crSearch').value || '').toLowerCase().trim();
  var faculty = 'all';
  if (currentTab === 'tab-dept') {
    var facultyEl = document.getElementById('facultyFilter');
    if (facultyEl) faculty = facultyEl.value;
  } else if (currentTab === 'tab-dept-archived') {
    var archFacultyEl = document.getElementById('deptArchivedFacultyFilter');
    if (archFacultyEl) faculty = archFacultyEl.value;
  }

  var activePanel = document.querySelector('.tab-panel.active');
  if (!activePanel) return;

  var blocks = activePanel.querySelectorAll('.year-level-block');
  var totalVisible = 0;

  blocks.forEach(function(block){
    var blockYear = (block.getAttribute('data-year-block') || '').toString().trim();
    var yearMatch = (currentYearFilter === 'all' || currentYearFilter === blockYear);
    var cards = block.querySelectorAll('.class-row-card');
    var blockVisible = 0;

    cards.forEach(function(c){
      var nameMatch = !q || (c.dataset.name && c.dataset.name.includes(q));
      var teacherMatch = (faculty === 'all' || c.dataset.teacher === faculty);

      if (yearMatch && nameMatch && teacherMatch) {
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

  var el = activePanel.querySelector('.visible-count');
  if (el) {
    var isArchivedTab = (currentTab === 'tab-archived' || currentTab === 'tab-dept-archived');
    el.textContent = totalVisible + (isArchivedTab ? ' past record' : ' record') + (totalVisible !== 1 ? 's' : '');
  }
}

function openSidebar() {
  document.getElementById('sidebar').classList.add('open');
  document.getElementById('sidebarOverlay').classList.add('active');
}
function closeSidebar() {
  document.getElementById('sidebar').classList.remove('open');
  document.getElementById('sidebarOverlay').classList.remove('active');
}

// Support opening history or specific tab via URL parameter (?tab=dept-archived, ?tab=archived, or ?history=1)
$(document).ready(function(){
  var urlParams = new URLSearchParams(window.location.search);
  var tabParam = urlParams.get('tab') || (urlParams.get('history') === '1' ? 'tab-archived' : '');
  if (tabParam) {
    if (tabParam === 'history' || tabParam === 'archived') tabParam = 'tab-archived';
    if (tabParam === 'dept_history' || tabParam === 'dept-archived') tabParam = 'tab-dept-archived';
    var targetBtn = document.querySelector('button[onclick*="' + tabParam + '"]');
    if (targetBtn) {
      switchTab(tabParam, targetBtn);
    }
  }
});
</script>
</body>
</html>
