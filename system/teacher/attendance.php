<?php
include '../includes/session.php';
include '../includes/conn.php';
include '../includes/programs.php';

if(!in_array(strtoupper($user['user_group'] ?? ''), ['TEACHER', 'ADMIN'])){
    header('Location: ' . cenlearn_base_url() . '/dashboard'); exit;
}

$tc = $conn->real_escape_string($user['user_code']);
$initials = $user['initials'] ?? 'TC';
$displayName = $user['display_name'] ?? 'Teacher';

$action = $_POST['action'] ?? $_GET['action'] ?? '';

if (!function_exists('cenlearn_get_exact_subject_code')) {
    function cenlearn_get_exact_subject_code($c) {
        $rawSubj   = trim(preg_replace('/\s+/', ' ', (string)($c['subject'] ?? '')));
        $className = trim((string)($c['class_name'] ?? ''));
        $catSubj   = trim(preg_replace('/\s+/', ' ', (string)($c['cat_subject'] ?? '')));
        $catCode   = trim((string)($c['cat_class_code'] ?? ''));

        if (!empty($rawSubj) && strcasecmp($rawSubj, $className) !== 0) {
            return $rawSubj;
        }
        if (!empty($catSubj) && strcasecmp($catSubj, $className) !== 0) {
            return $catSubj;
        }
        if (!empty($catCode)) {
            return $catCode;
        }
        $base = preg_replace('/-[A-Za-z0-9]+$/', '', (string)($c['class_code'] ?? ''));
        return !empty($base) ? $base : ($c['class_code'] ?? '');
    }
}

// Fetch active classes for this teacher with master catalog details
$classesQ = $conn->query("
    SELECT c.*,
           COUNT(DISTINCT CASE WHEN u.user_group='STUDENT' THEN cm.user_code END) AS student_count,
           cat.subject AS cat_subject,
           cat.class_code AS cat_class_code
    FROM classes c
    LEFT JOIN class_members cm ON c.id = cm.class_id
    LEFT JOIN users u ON cm.user_code = u.user_code
    LEFT JOIN classes cat ON cat.is_subject_only = 1 
                         AND cat.teacher_code = c.teacher_code 
                         AND (
                             UPPER(TRIM(cat.class_name)) = UPPER(TRIM(c.class_name))
                             OR (c.subject IS NOT NULL AND c.subject != '' AND UPPER(TRIM(cat.subject)) = UPPER(TRIM(c.subject)))
                             OR (c.subject IS NOT NULL AND c.subject != '' AND UPPER(TRIM(cat.class_code)) = UPPER(TRIM(c.subject)))
                             OR UPPER(TRIM(c.class_code)) LIKE CONCAT(UPPER(TRIM(cat.class_code)), '%')
                         )
    WHERE c.teacher_code = '$tc' AND (c.is_archived = 0 OR c.is_archived IS NULL) AND (c.is_subject_only = 0 OR c.is_subject_only IS NULL)
    GROUP BY c.id ORDER BY CAST(NULLIF(c.year_level, '') AS UNSIGNED) DESC, c.year_level DESC, c.section ASC, c.class_name ASC
");
$classes = [];
if($classesQ) while($r = $classesQ->fetch_assoc()) $classes[] = $r;

// Active selected class (remembered per teacher so saving or revisiting Attendance stays on the chosen class)
$attUserKey     = strtoupper(trim($user['user_code'] ?? ''));
$attClassCookie = 'cenlearn_att_cls_' . substr(md5($attUserKey), 0, 12);
$attTermCookie  = 'cenlearn_att_trm_' . substr(md5($attUserKey), 0, 12);
$validClassIds  = [];
foreach($classes as $c){
    $validClassIds[(int)$c['id']] = true;
}

$requestedClassId = isset($_GET['class_id']) ? intval($_GET['class_id']) : 0;
$sessionClassId   = intval($_SESSION['cenlearn_att_last_class'][$attUserKey] ?? 0);
$cookieClassId    = intval($_COOKIE[$attClassCookie] ?? 0);

if ($requestedClassId > 0 && isset($validClassIds[$requestedClassId])) {
    $selected_class_id = $requestedClassId;
} elseif ($sessionClassId > 0 && isset($validClassIds[$sessionClassId])) {
    $selected_class_id = $sessionClassId;
} elseif ($cookieClassId > 0 && isset($validClassIds[$cookieClassId])) {
    $selected_class_id = $cookieClassId;
} else {
    $selected_class_id = intval($classes[0]['id'] ?? 0);
}

$requestedTerm = isset($_GET['term']) ? trim((string)$_GET['term']) : '';
if (in_array($requestedTerm, ['midterm', 'final'], true)) {
    $active_term = $requestedTerm;
    if (function_exists('cenlearn_set_class_term') && $selected_class_id > 0) {
        cenlearn_set_class_term($conn, $selected_class_id, $active_term, $attUserKey);
    } elseif (function_exists('cenlearn_set_active_term') && $attUserKey !== '') {
        cenlearn_set_active_term($conn, $attUserKey, $active_term);
    }
    if ($selected_class_id > 0 && $attUserKey !== '') {
        $_SESSION['cenlearn_att_last_class'][$attUserKey] = $selected_class_id;
        $_SESSION['cenlearn_att_last_term'][$attUserKey]  = $active_term;
        if (!headers_sent()) {
            $attCookieOpts = ['expires' => time() + (86400 * 30), 'path' => '/', 'samesite' => 'Lax'];
            @setcookie($attClassCookie, (string)$selected_class_id, $attCookieOpts);
            @setcookie($attTermCookie, $active_term, $attCookieOpts);
        }
    }
    // Redirect cleanly without ?term= so refreshes/Back navigation always stay synced with Class Record
    if (!headers_sent()) {
        header('Location: ' . ($selected_class_id > 0 ? ('?class_id=' . $selected_class_id) : 'attendance'));
        exit;
    }
} else {
    $active_term = (function_exists('cenlearn_get_class_term') && $selected_class_id > 0)
        ? cenlearn_get_class_term($conn, $selected_class_id, $attUserKey)
        : (function_exists('cenlearn_get_active_term') ? cenlearn_get_active_term($conn, $attUserKey) : 'midterm');
}

if ($selected_class_id > 0 && $attUserKey !== '') {
    $_SESSION['cenlearn_att_last_class'][$attUserKey] = $selected_class_id;
    $_SESSION['cenlearn_att_last_term'][$attUserKey]  = $active_term;
    if (!headers_sent()) {
        $attCookieOpts = ['expires' => time() + (86400 * 30), 'path' => '/', 'samesite' => 'Lax'];
        @setcookie($attClassCookie, (string)$selected_class_id, $attCookieOpts);
        @setcookie($attTermCookie, $active_term, $attCookieOpts);
    }
}

$currentClass = null;
foreach($classes as $c){
    if((int)$c['id'] === $selected_class_id){
        $currentClass = $c;
        break;
    }
}

// Fetch enrolled students for selected class
$studentRows = [];
if($selected_class_id){
    $stQ = $conn->query("
        SELECT u.user_code, u.first_name, u.middle_name, u.last_name, u.year_level, u.section, u.program_code
        FROM class_members cm
        JOIN users u ON cm.user_code = u.user_code
        WHERE cm.class_id = $selected_class_id AND u.user_group = 'STUDENT'
        ORDER BY u.last_name, u.first_name
    ");
    while($s = $stQ->fetch_assoc()) $studentRows[] = $s;
}

// Auto-sync any live sessions for this class (ended or having recorded live attendance)
if($selected_class_id){
    require_once __DIR__ . '/../shared/live_attendance_bridge.php';
    $unlinkedLiveQ = $conn->query("
        SELECT DISTINCT ls.id 
        FROM live_sessions ls
        LEFT JOIN class_attendance_sessions cas ON cas.live_session_id = ls.id
        WHERE ls.class_id = $selected_class_id 
          AND (
              ls.status = 'ended' 
              OR EXISTS (SELECT 1 FROM live_attendance la WHERE la.session_id = ls.id)
          )
          AND (
              cas.id IS NULL 
              OR NOT EXISTS (SELECT 1 FROM class_attendance_records car WHERE car.session_id = cas.id)
              OR EXISTS (
                  SELECT 1 FROM live_attendance la 
                  WHERE la.session_id = ls.id 
                    AND NOT EXISTS (
                        SELECT 1 FROM class_attendance_records car 
                        WHERE car.session_id = cas.id AND car.student_code = la.student_code
                    )
              )
          )
    ");
    if($unlinkedLiveQ){
        while($uls = $unlinkedLiveQ->fetch_assoc()){
            calculateSessionParticipation($conn, intval($uls['id']));
        }
    }

    // Merge then remove duplicate online rows (same live_session_id) for matrix/calendar
    $conn->query("
        UPDATE class_attendance_records r
        INNER JOIN class_attendance_sessions cas_dup ON r.session_id = cas_dup.id
        INNER JOIN class_attendance_sessions cas_keep
            ON cas_keep.class_id = cas_dup.class_id
            AND cas_keep.term = cas_dup.term
            AND cas_keep.live_session_id = cas_dup.live_session_id
            AND cas_keep.live_session_id > 0
            AND cas_keep.id < cas_dup.id
        SET r.session_id = cas_keep.id
        WHERE cas_dup.class_id = $selected_class_id AND cas_dup.term = '$active_term'
    ");
    $conn->query("
        DELETE cas_dup FROM class_attendance_sessions cas_dup
        INNER JOIN class_attendance_sessions cas_keep
            ON cas_keep.class_id = cas_dup.class_id
            AND cas_keep.term = cas_dup.term
            AND cas_keep.live_session_id = cas_dup.live_session_id
            AND cas_keep.live_session_id > 0
            AND cas_keep.id < cas_dup.id
        WHERE cas_dup.class_id = $selected_class_id AND cas_dup.term = '$active_term'
    ");
}

// Fetch attendance sessions for selected class & active term
$sessions = [];
if($selected_class_id){
    $sessQ = $conn->query("
        SELECT cas.*,
               ls.started_at AS live_started_at,
               ls.scheduled_at AS live_scheduled_at,
               ls.title AS live_title
        FROM class_attendance_sessions cas
        LEFT JOIN live_sessions ls ON ls.id = cas.live_session_id AND cas.live_session_id > 0
        WHERE cas.class_id = $selected_class_id AND cas.term = '$active_term'
        ORDER BY cas.attendance_date ASC,
                 COALESCE(ls.started_at, ls.scheduled_at, CONCAT(cas.attendance_date, ' 00:00:00')) ASC,
                 cas.id ASC
    ");
    while($s = $sessQ->fetch_assoc()) $sessions[] = $s;

    // Display guard: one column per linked online live class
    $dedupedSessions = [];
    $seenLiveSessionIds = [];
    foreach($sessions as $s){
        $liveSid = intval($s['live_session_id'] ?? 0);
        if($liveSid > 0){
            if(isset($seenLiveSessionIds[$liveSid])) continue;
            $seenLiveSessionIds[$liveSid] = true;
        }
        $dedupedSessions[] = $s;
    }
    $sessions = $dedupedSessions;
}

// Fetch student attendance records map: [session_id][student_code] => status
$attMap = [];
$attRemarksMap = [];
if($selected_class_id && !empty($sessions)){
    $sessIds = implode(',', array_column($sessions, 'id'));
    $recQ = $conn->query("
        SELECT session_id, student_code, status, remarks
        FROM class_attendance_records
        WHERE session_id IN ($sessIds)
    ");
    while($r = $recQ->fetch_assoc()){
        $attMap[$r['session_id']][$r['student_code']] = $r['status'];
        $attRemarksMap[$r['session_id']][$r['student_code']] = $r['remarks'] ?? '';
    }
}

// Compute overview statistics
$totalStudentsCount = count($studentRows);
$totalSessionsCount = count($sessions);
$presentCountTotal  = 0;
$lateCountTotal     = 0;
$absentCountTotal   = 0;
$excusedCountTotal  = 0;
$totalMarksPossible = $totalStudentsCount * $totalSessionsCount;

foreach($sessions as $sess){
    $sid = $sess['id'];
    foreach($studentRows as $st){
        $stCode = $st['user_code'];
        $stStatus = $attMap[$sid][$stCode] ?? null;
        if($stStatus === 'present') $presentCountTotal++;
        elseif($stStatus === 'late') $lateCountTotal++;
        elseif($stStatus === 'absent') $absentCountTotal++;
        elseif($stStatus === 'excused') $excusedCountTotal++;
    }
}

$presentPctTotal = $totalMarksPossible > 0 ? round(($presentCountTotal / $totalMarksPossible) * 100, 1) : 0;
$latePctTotal    = $totalMarksPossible > 0 ? round(($lateCountTotal / $totalMarksPossible) * 100, 1) : 0;
$absentPctTotal  = $totalMarksPossible > 0 ? round(($absentCountTotal / $totalMarksPossible) * 100, 1) : 0;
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
  <link rel="stylesheet" href="dist/css/cenlearn.css">
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="dist/css/cenlearn-teacher-ui.css?v=2.8">
  <style>
    *, *::before, *::after { box-sizing: border-box; }
    body { font-family: 'Inter', sans-serif; background: #f0f4f8; margin: 0; color: #1e293b; }

    /* Sidebar */
    .td-sidebar { position: fixed; top: 0; left: 0; width: 240px; height: 100vh; background: linear-gradient(180deg,#0a1f0f 0%,#0d3320 55%,#065f46 100%); display: flex; flex-direction: column; z-index: 200; transition: transform .25s; transform: translateX(-240px); }
    .td-sidebar.open { transform: translateX(0); }
    @media(min-width: 901px) { .td-sidebar { transform: translateX(0); } }
    .sb-brand { padding: 18px 18px 14px; border-bottom: 1px solid rgba(255,255,255,.08); }
    .sb-logo { width: 34px; height: 34px; border-radius: 8px; background: linear-gradient(135deg,#10b981,#059669); display: inline-flex; align-items: center; justify-content: center; margin-bottom: 6px; box-shadow: 0 3px 10px rgba(16,185,129,.35); }
    .sb-logo i { color: #fff; font-size: 15px; }
    .sb-brand h2 { color: #fff; font-size: 16px; font-weight: 800; margin: 0; }
    .sb-brand h2 span { color: #34d399; }
    .sb-brand p { color: rgba(255,255,255,.35); font-size: 9.5px; margin: 2px 0 0; }
    .sb-nav { flex: 1; padding: 10px 0; overflow-y: auto; scrollbar-width: none; -ms-overflow-style: none; }
    .sb-nav::-webkit-scrollbar { display: none; width: 0; height: 0; }
    .sb-av { display: none !important; }
    .sb-section { padding: 8px 18px 4px; font-size: 9px; font-weight: 700; color: rgba(255,255,255,.25); letter-spacing: 1.4px; text-transform: uppercase; }
    .sb-nav ul { list-style: none; margin: 0; padding: 0; }
    .sb-nav li a { display: flex; align-items: center; gap: 10px; padding: 9px 18px; color: rgba(255,255,255,.6); text-decoration: none; font-size: 12.5px; font-weight: 500; transition: all .18s; border-left: 3px solid transparent; }
    .sb-nav li a:hover { background: rgba(255,255,255,.07); color: #fff; }
    .sb-nav li.active a { background: rgba(52,211,153,.12); color: #fff; border-left-color: #34d399; }
    .sb-nav li a i { width: 17px; text-align: center; font-size: 14px; }
    .sb-footer { padding: 12px 18px; border-top: 1px solid rgba(255,255,255,.07); }
    .sb-user { display: flex; flex-direction: column; align-items: center; gap: 4px; margin-bottom: 8px; text-align: center; width: 100%; }
    .sb-meta { text-align: center; width: 100%; }
    .sb-meta strong, .sb-meta span { text-align: center; white-space: normal; max-width: 100%; }
    .sb-meta strong { display: block; color: #fff; font-size: 11.5px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 140px; }
    .sb-meta span { color: rgba(255,255,255,.4); font-size: 9.5px; }
    .sb-out { display: flex; align-items: center; justify-content: center; gap: 6px; padding: 7px; width: 100%; background: rgba(255,255,255,.07); color: rgba(255,255,255,.6); border: 1px solid rgba(255,255,255,.1); border-radius: 6px; font-size: 11.5px; font-weight: 500; text-decoration: none; transition: background .2s; }
    .sb-out:hover { background: rgba(255,255,255,.13); color: #fff; }

    /* Main Layout */
    .td-main { margin-left: 0; min-height: 100vh; display: flex; flex-direction: column; }
    @media(min-width: 901px) { .td-main { margin-left: 240px; } }
    .td-topbar { background: #fff; padding: 8px 18px; height: auto; min-height: 52px; display: flex; align-items: center; justify-content: space-between; border-bottom: 1px solid #e2e8f0; position: sticky; top: 0; z-index: 50; box-shadow: 0 1px 4px rgba(0,0,0,.04); flex-wrap: wrap; gap: 8px; }
    .td-topbar h3 { font-size: 15px; font-weight: 700; color: #0f172a; margin: 0; }
    .td-topbar p { font-size: 11px; color: #64748b; margin: 0; }
    .td-content { padding: 18px 20px 40px; flex: 1; }

    /* Page Hero */
    .page-hero { background: linear-gradient(135deg,#0a1f0f 0%,#10b981 100%); border-radius: 12px; padding: 14px 18px; margin-bottom: 14px; position: relative; overflow: hidden; }
    .page-hero::before { content: ''; position: absolute; inset: 0; opacity: .05; background-image: radial-gradient(circle,#fff 1.5px,transparent 1.5px); background-size: 24px 24px; pointer-events: none; }
    .page-hero-inner { position: relative; z-index: 1; display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px; }
    .page-hero h2 { font-size: 16px; font-weight: 800; color: #fff; margin: 0 0 2px; }
    .page-hero p { font-size: 11px; color: rgba(255,255,255,.8); margin: 0; }
    .page-hero .ph-meta-row { display: flex; align-items: center; flex-wrap: wrap; gap: 6px; margin-top: 6px; }
    .page-hero .ph-meta-pill { display: inline-flex; align-items: center; gap: 5px; padding: 3px 9px; border-radius: 999px; background: rgba(255,255,255,.14); border: 1px solid rgba(255,255,255,.22); color: #fff; font-size: 11px; font-weight: 600; line-height: 1.3; }
    .page-hero .ph-meta-pill i { opacity: .88; font-size: 11px; }

    /* Formal Executive Class Banner (Compact & Auto-fit) */
    .formal-class-banner {
      background: #ffffff;
      border: 1px solid #e2e8f0;
      border-radius: 12px;
      padding: 10px 14px;
      margin-bottom: 12px;
      display: flex;
      align-items: center;
      justify-content: space-between;
      flex-wrap: wrap;
      gap: 10px 14px;
      box-shadow: 0 1px 6px rgba(0,0,0,.03);
    }
    .fcb-main-info {
      display: flex;
      align-items: flex-start;
      gap: 10px;
      flex: 1 1 280px;
      min-width: 0;
    }
    .fcb-icon-wrap {
      width: 38px;
      height: 38px;
      border-radius: 9px;
      background: linear-gradient(135deg, #10b981 0%, #059669 100%);
      color: #fff;
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 15px;
      flex-shrink: 0;
      box-shadow: 0 3px 8px rgba(16, 185, 129, 0.22);
    }
    .fcb-text-wrap {
      flex: 1;
      min-width: 0;
    }
    .fcb-title-row {
      display: flex;
      align-items: center;
      gap: 8px;
      flex-wrap: wrap;
      margin-bottom: 3px;
    }
    .fcb-class-title {
      font-size: 14px;
      font-weight: 800;
      color: #0f172a;
      margin: 0;
      line-height: 1.25;
      letter-spacing: -0.15px;
    }
    .fcb-change-btn {
      display: inline-flex;
      align-items: center;
      gap: 5px;
      padding: 3px 9px;
      height: 26px;
      background: #f1f5f9;
      border: 1px solid #cbd5e1;
      border-radius: 6px;
      color: #334155;
      font-size: 11px;
      font-weight: 700;
      cursor: pointer;
      font-family: 'Inter', sans-serif;
      transition: all .15s;
      white-space: nowrap;
    }
    .fcb-change-btn:hover {
      background: #e2e8f0;
      color: #0f172a;
      border-color: #94a3b8;
    }
    .fcb-meta-tags {
      display: flex;
      align-items: center;
      gap: 5px;
      flex-wrap: wrap;
    }
    .fcb-action-row {
      margin-top: 7px;
      display: flex;
      align-items: center;
    }
    .fcb-tag {
      display: inline-flex;
      align-items: center;
      gap: 4px;
      padding: 2px 7px;
      border-radius: 5px;
      font-size: 10.5px;
      font-weight: 600;
      line-height: 1.3;
    }
    .fcb-tag-code {
      background: #f8fafc;
      border: 1px solid #cbd5e1;
      color: #0f172a;
      font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
      font-weight: 700;
    }
    .fcb-tag-prog {
      background: #eff6ff;
      border: 1px solid #bfdbfe;
      color: #1d4ed8;
    }
    .fcb-tag-sec {
      background: #f0fdf4;
      border: 1px solid #bbf7d0;
      color: #15803d;
    }
    .fcb-tag-students {
      background: #fef3c7;
      border: 1px solid #fde68a;
      color: #92400e;
    }
    .fcb-tag-muted {
      background: #f1f5f9;
      border: 1px solid #e2e8f0;
      color: #64748b;
    }
    .fcb-controls-group {
      display: flex;
      align-items: center;
      gap: 6px;
      flex-wrap: wrap;
      justify-content: flex-end;
    }
    .fcb-term-toggle {
      display: inline-flex;
      align-items: center;
      gap: 5px;
      background: #f8fafc;
      padding: 2px 4px;
      border: 1px solid #e2e8f0;
      border-radius: 7px;
      height: 28px;
    }
    .fcb-term-lbl {
      font-size: 10.5px;
      font-weight: 700;
      color: #475569;
      display: inline-flex;
      align-items: center;
      gap: 3px;
      padding-left: 3px;
    }
    .term-toggle-pills {
      display: inline-flex;
      align-items: center;
      gap: 2px;
      background: #e2e8f0;
      border-radius: 5px;
      padding: 1.5px;
    }
    .term-pill-btn {
      border: none;
      background: transparent;
      padding: 3px 8px;
      border-radius: 4px;
      font-size: 10.5px;
      font-weight: 700;
      color: #64748b;
      cursor: pointer;
      font-family: 'Inter', sans-serif;
      transition: all .15s;
      line-height: 1.2;
    }
    .term-pill-btn.active {
      background: #ffffff;
      color: #10b981;
      box-shadow: 0 1px 3px rgba(0,0,0,.08);
    }
    .term-pill-btn:hover:not(.active) {
      color: #1e293b;
    }

    /* Modal Compact Styling */
    .cr-modal.cr-modal-compact {
      width: min(780px, 95vw) !important;
      height: auto !important;
      max-height: 85vh !important;
      border-radius: 12px !important;
      box-shadow: 0 20px 60px rgba(0,0,0,.25) !important;
    }
    .cp-formal-table th {
      padding: 8px 11px;
      font-weight: 700;
      font-size: 10px;
      text-transform: uppercase;
      letter-spacing: .5px;
      color: #475569;
      background: #f8fafc;
      border-bottom: 1.5px solid #e2e8f0;
    }
    .cp-formal-table td {
      padding: 8px 11px;
      border-bottom: 1px solid #f1f5f9;
      vertical-align: middle;
      font-size: 11.5px;
    }
    .cp-row {
      transition: background .15s ease;
    }
    .cp-row:hover {
      background: #f8fafc !important;
    }
    .cp-row-current {
      background: #f0fdf4 !important;
    }
    .btn-select-cp {
      display: inline-flex;
      align-items: center;
      gap: 3px;
      padding: 4px 10px;
      height: 25px;
      background: #10b981;
      color: #fff;
      border: none;
      border-radius: 5px;
      font-size: 11px;
      font-weight: 700;
      font-family: 'Inter', sans-serif;
      cursor: pointer;
      transition: background .15s;
      white-space: nowrap;
    }
    .btn-select-cp:hover {
      background: #059669;
    }

    /* View Switcher */
    .view-switcher { display: inline-flex; align-items: center; gap: 2px; background: #f1f5f9; border-radius: 6px; padding: 2px; border: 1px solid #e2e8f0; height: 28px; }
    .view-tab-btn { border: none; background: transparent; height: 100%; padding: 0 8px; border-radius: 4px; font-size: 10.5px; font-weight: 700; color: #64748b; cursor: pointer; transition: all .15s; display: inline-flex; align-items: center; gap: 3px; font-family: 'Inter',sans-serif; white-space: nowrap; }
    .view-tab-btn.active { background: #fff; color: #10b981; box-shadow: 0 1px 3px rgba(0,0,0,.08); }

    /* KPI Grid (Auto-Fit Responsive) */
    .kpi-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(115px, 1fr)); gap: 8px; margin-bottom: 12px; }
    .kpi-box { background: #fff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 8px 10px; text-align: center; box-shadow: 0 1px 4px rgba(0,0,0,.02); }
    .kpi-box strong { display: block; font-size: 15px; font-weight: 800; line-height: 1.1; margin-bottom: 2px; }
    .kpi-box span { font-size: 8.5px; font-weight: 700; color: #64748b; text-transform: uppercase; letter-spacing: .4px; }

    @media(max-width: 820px) {
      .formal-class-banner { flex-direction: column !important; align-items: stretch !important; padding: 10px 12px !important; }
      .fcb-main-info { flex: 1 1 auto !important; width: 100% !important; }
      .fcb-controls-group { justify-content: flex-start !important; width: 100% !important; gap: 6px !important; }
      .fcb-controls-group > * { flex: 1 1 auto !important; }
      .fcb-term-toggle { justify-content: space-between !important; }
      .term-toggle-pills, .view-switcher { flex: 1 !important; display: flex !important; }
      .term-pill-btn, .view-tab-btn { flex: 1 !important; text-align: center !important; justify-content: center !important; }
      .btn-outline, .btn-green { height: 28px !important; font-size: 10.5px !important; padding: 0 8px !important; }
      .kpi-grid { grid-template-columns: repeat(auto-fit, minmax(90px, 1fr)) !important; gap: 6px !important; margin-bottom: 10px !important; }
      .kpi-box { padding: 6px 4px !important; border-radius: 7px !important; }
      .kpi-box strong { font-size: 13.5px !important; }
      .kpi-box span { font-size: 8px !important; }
      .calendar-card { padding: 10px !important; border-radius: 10px !important; }
      .cal-day-cell { min-height: 52px !important; padding: 4px !important; }
      .cal-day-num { font-size: 11px !important; }
    }

    /* Slightly larger controls for dual phone, tablet, laptop, and desktop (mobile <= 540px untouched) */
    @media(min-width: 541px) {
      .fcb-controls-group { gap: 8px !important; }
      .fcb-controls-group .fcb-term-toggle { height: 38px !important; padding: 3px 6px !important; border-radius: 9px !important; gap: 7px !important; }
      .fcb-controls-group .fcb-term-lbl { font-size: 12.5px !important; padding-left: 4px !important; gap: 5px !important; }
      .fcb-controls-group .term-toggle-pills { height: 30px !important; padding: 2px !important; border-radius: 7px !important; }
      .fcb-controls-group .term-pill-btn { height: 100% !important; padding: 0 12px !important; font-size: 12.5px !important; border-radius: 5px !important; display: inline-flex; align-items: center; justify-content: center; }
      .fcb-controls-group .view-switcher { height: 38px !important; padding: 3px !important; border-radius: 9px !important; gap: 3px !important; }
      .fcb-controls-group .view-tab-btn { padding: 0 13px !important; font-size: 12.5px !important; border-radius: 6px !important; gap: 6px !important; }
      .fcb-controls-group .btn-outline { height: 38px !important; padding: 0 14px !important; font-size: 12.5px !important; border-radius: 9px !important; gap: 6px !important; }
    }

    /* Calendar Grid Component */
    .calendar-card { background: #fff; border: 1px solid #e2e8f0; border-radius: 16px; padding: 16px; box-shadow: 0 4px 18px rgba(0,0,0,.03); margin-bottom: 22px; }
    .calendar-header { padding: 12px 16px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 12px; display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px; margin-bottom: 14px; }
    .calendar-header h4 { font-size: 14px; font-weight: 800; color: #0f172a; margin: 0; display: flex; align-items: center; gap: 8px; }
    .cal-nav-btn { width: 30px; height: 30px; border-radius: 7px; border: 1px solid #cbd5e1; background: #fff; color: #334155; font-size: 12px; cursor: pointer; display: inline-flex; align-items: center; justify-content: center; transition: all .15s; }
    .cal-nav-btn:hover { background: #10b981; color: #fff; border-color: #10b981; }

    .calendar-body-wrapper { border: 1.5px solid #e2e8f0; border-radius: 14px; overflow: hidden; background: #f8fafc; padding: 6px; box-shadow: 0 2px 8px rgba(0,0,0,.02); }

    .calendar-grid { display: grid; grid-template-columns: repeat(7, 1fr); gap: 4px; }
    .cal-day-hdr { background: #fff; padding: 8px 4px; text-align: center; font-size: 10.5px; font-weight: 800; color: #475569; text-transform: uppercase; letter-spacing: .4px; border-radius: 6px; border: 1px solid #e2e8f0; }

    .cal-day-cell { min-height: 70px; padding: 6px; border: 1.5px solid #e2e8f0; border-radius: 10px; background: #fff; position: relative; cursor: pointer; transition: all .15s ease; display: flex; flex-direction: column; }
    .cal-day-cell:hover { background: #fff; border-color: #10b981; box-shadow: 0 4px 12px rgba(16,185,129,.12); transform: translateY(-1px); }
    .cal-day-cell.other-month { background: #f9fafb; opacity: .55; border-color: #f1f5f9; cursor: pointer; }
    .cal-day-cell.other-month:hover { opacity: 1; background: #fff; border-color: #cbd5e1; }
    .cal-day-cell.today { background: #f0fdf4; border: 2px solid #10b981; box-shadow: 0 2px 8px rgba(16,185,129,.15); }
    
    .cal-day-num { font-size: 12px; font-weight: 800; color: #0f172a; margin: 2px 2px 6px 2px; display: flex; align-items: center; justify-content: space-between; }
    .cal-day-num .today-badge { font-size: 7.5px; font-weight: 800; background: #10b981; color: #fff; padding: 2px 5px; border-radius: 5px; text-transform: uppercase; }

    .cal-event-pill { margin-top: auto; padding: 4px 6px; border-radius: 6px; font-size: 10px; font-weight: 700; display: flex; align-items: center; justify-content: space-between; gap: 4px; border: 1px solid transparent; }
    .cal-event-pill.has-att { background: #dcfce7; color: #15803d; border-color: #bbf7d0; box-shadow: 0 1px 3px rgba(16,185,129,.15); }
    .cal-event-pill.online-pill { background: #e0f2fe; color: #0369a1; border-color: #bae6fd; box-shadow: 0 1px 3px rgba(2,132,199,.15); }
    .cal-add-prompt { display: none; margin-top: auto; font-size: 9px; font-weight: 700; color: #10b981; text-align: center; border: 1px dashed #10b981; border-radius: 5px; padding: 3px; background: #f0fdf4; }
    .cal-day-cell:hover .cal-add-prompt { display: block; }

    /* Attendance Matrix Table */
    .table-card { background: #fff; border: 1px solid #e2e8f0; border-radius: 14px; overflow: hidden; box-shadow: 0 2px 10px rgba(0,0,0,.03); margin-bottom: 20px; }
    .table-header { padding: 12px 16px; background: #f8fafc; border-bottom: 1px solid #e2e8f0; display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px; }
    .table-header h4 { font-size: 13.5px; font-weight: 800; color: #0f172a; margin: 0; display: flex; align-items: center; gap: 6px; }

    .table-responsive-custom { overflow-x: auto; -webkit-overflow-scrolling: touch; }
    table.att-table { width: max-content; min-width: 100%; border-collapse: collapse; font-size: 11.5px; table-layout: auto; }
    table.att-table th, table.att-table td { border: 1px solid #e8edf2; padding: 7px 9px; text-align: center; white-space: nowrap; }
    table.att-table th { background: #f8fafc; font-size: 9.5px; font-weight: 700; color: #64748b; text-transform: uppercase; letter-spacing: .4px; position: sticky; top: 0; z-index: 2; }
    table.att-table td.col-name { text-align: center; position: sticky; left: 0; background: #fff; z-index: 3; font-weight: 600; color: #0f172a; min-width: 100px; max-width: min(240px, 42vw); white-space: normal; word-wrap: break-word; overflow-wrap: anywhere; padding: 6px 10px; }
    table.att-table th.col-name { position: sticky; left: 0; z-index: 4; background: #f8fafc; text-transform: none; letter-spacing: 0; text-align: center; }
    .col-name-text { font-size: 12px; font-weight: 700; color: #0f172a; line-height: 1.35; text-align: center; }
    .roster-table thead th:nth-child(2), .roster-table tbody td:nth-child(2) { text-align: center; }
    @media (max-width: 768px) {
      table.att-table td.col-name { max-width: min(180px, 50vw); }
      .col-name-text { font-size: 11px; }
      .status-radio-group { flex-wrap: wrap; justify-content: center; max-width: 100%; }
    }

    /* Status Pills & Buttons */
    .status-pill { display: inline-flex; align-items: center; justify-content: center; gap: 3px; padding: 3px 8px; border-radius: 5px; font-size: 10.5px; font-weight: 700; border: none; cursor: pointer; transition: all .15s; }
    .status-pill.present { background: #dcfce7; color: #15803d; border: 1px solid #bbf7d0; }
    .status-pill.late { background: #fef3c7; color: #b45309; border: 1px solid #fde68a; }
    .status-pill.absent { background: #fee2e2; color: #b91c1c; border: 1px solid #fecaca; }
    .status-pill.excused { background: #e0f2fe; color: #0369a1; border: 1px solid #bae6fd; }
    .status-pill.unrecorded { background: #f1f5f9; color: #64748b; border: 1px solid #e2e8f0; }

    /* Matrix attendance icons (compact — details in tooltip / edit modal) */
    .btn-att-icon {
      display: inline-flex; align-items: center; justify-content: center;
      width: 28px; height: 28px; border-radius: 7px; border: 1px solid transparent;
      font-size: 13px; cursor: pointer; transition: all .15s; padding: 0; background: #f8fafc;
    }
    .btn-att-icon.present { background: #dcfce7; color: #15803d; border-color: #86efac; }
    .btn-att-icon.late { background: #fffbeb; color: #b45309; border-color: #fde68a; }
    .btn-att-icon.excused { background: #e0f2fe; color: #0284c7; border-color: #bae6fd; }
    .btn-att-icon.absent { background: #fee2e2; color: #dc2626; border-color: #fca5a5; }
    .btn-att-icon.unrecorded { background: #f1f5f9; color: #94a3b8; border-color: #e2e8f0; cursor: pointer; }

    /* Action Buttons */
    .btn-green { display: inline-flex; align-items: center; justify-content: center; gap: 5px; height: 32px; padding: 0 12px; background: linear-gradient(135deg,#10b981,#059669); color: #fff; border: none; border-radius: 7px; font-size: 11px; font-weight: 700; font-family: 'Inter',sans-serif; cursor: pointer; text-decoration: none; transition: opacity .2s; white-space: nowrap; }
    .btn-green:hover { opacity: .9; color: #fff; text-decoration: none; }
    .btn-outline { display: inline-flex; align-items: center; justify-content: center; gap: 5px; height: 32px; padding: 0 11px; background: #fff; color: #475569; border: 1.5px solid #cbd5e1; border-radius: 7px; font-size: 11px; font-weight: 600; font-family: 'Inter',sans-serif; cursor: pointer; transition: all .15s; text-decoration: none; white-space: nowrap; }
    .btn-outline:hover { border-color: #10b981; color: #10b981; text-decoration: none; }

    /* FULL-SCREEN SPACIOUS ATTENDANCE MODAL */
    .cr-modal-overlay { 
      position: fixed; 
      inset: 0; 
      top: 0; 
      left: 0; 
      width: 100vw; 
      height: 100vh; 
      background: rgba(15, 23, 42, 0.68); 
      display: flex; 
      align-items: center; 
      justify-content: center; 
      z-index: 100000 !important; 
      opacity: 0; 
      pointer-events: none; 
      transition: opacity .2s ease; 
      backdrop-filter: blur(5px); 
      -webkit-backdrop-filter: blur(5px); 
      padding: 16px; 
      box-sizing: border-box; 
    }
    .cr-modal-overlay.open { 
      opacity: 1; 
      pointer-events: all; 
    }
    
    .cr-modal { 
      background: #fff; 
      border-radius: 14px; 
      width: min(960px, 94vw); 
      height: auto;
      max-height: 90vh; 
      margin: auto; 
      box-shadow: 0 25px 70px rgba(0,0,0,.35); 
      transform: translateY(6px); 
      transition: transform .25s ease-in-out, width .2s ease, height .2s ease, border-radius .2s ease; 
      overflow: hidden; 
      display: flex; 
      flex-direction: column; 
    }
    .cr-modal.is-fullscreen {
      width: 100vw !important;
      height: 100vh !important;
      max-width: 100vw !important;
      max-height: 100vh !important;
      border-radius: 0 !important;
      margin: 0 !important;
      border: none !important;
      box-shadow: none !important;
      transform: none !important;
    }
    .cr-modal-overlay:has(.is-fullscreen),
    .cr-modal-overlay.has-fs {
      padding: 0 !important;
    }
    .cr-modal-overlay.open .cr-modal { transform: translateY(0); }
    .cr-modal-overlay.open .cr-modal.is-fullscreen { transform: none !important; }
    
    .cr-modal-body { padding: 12px 18px; overflow-y: auto; flex: 1; display: flex; flex-direction: column; min-height: 0; }
    .cr-modal-foot { padding: 10px 18px; border-top: 1px solid #e2e8f0; display: flex; justify-content: flex-end; gap: 10px; background: #f8fafc; flex-shrink: 0; }
    .cr-field { margin-bottom: 4px; }
    .cr-field label { display: block; font-size: 11px; font-weight: 700; color: #374151; margin-bottom: 2px; }
    .cr-fc { width: 100%; padding: 6px 10px; border: 1.5px solid #cbd5e1; border-radius: 8px; font-size: 12px; font-family: 'Inter',sans-serif; background: #fff; font-weight: 600; color: #0f172a; }
    .cr-fc:focus { outline: none; border-color: #10b981; }

    /* Student Roster Table in Modal (Single 1-Column Full-Width Roster Layout) */
    .roster-container { 
      flex: 1; 
      overflow-y: auto; 
      border: 1px solid #e2e8f0; 
      border-radius: 12px; 
      margin-top: 6px; 
      background: #fff; 
      box-shadow: 0 2px 10px rgba(15, 23, 42, 0.02);
    }
    .roster-table { width: 100%; border-collapse: collapse; font-size: 12px; }
    .roster-table th, .roster-table td { border-bottom: 1px solid #f1f5f9; padding: 8px 16px; text-align: left; vertical-align: middle; }
    .roster-table th { 
      background: #f8fafc; 
      font-size: 11px; 
      font-weight: 800; 
      color: #475569; 
      text-transform: uppercase; 
      letter-spacing: .6px; 
      position: sticky; 
      top: 0; 
      z-index: 10; 
      border-bottom: 2px solid #e2e8f0; 
      padding: 10px 16px; 
    }
    .roster-table tr { transition: background 0.15s ease; }
    .roster-table tbody tr:nth-child(even) { background: #fafafa; }
    .roster-table tbody tr:hover { background: #f0fdf4 !important; }

    .status-radio-group { 
      display: inline-flex; 
      align-items: center; 
      gap: 4px; 
      background: #f1f5f9; 
      padding: 3px; 
      border-radius: 9px; 
      border: 1px solid #e2e8f0; 
      white-space: nowrap; 
      flex-wrap: nowrap; 
      margin: 1px 0; 
    }
    .status-radio-item { 
      display: inline-flex; 
      align-items: center; 
      justify-content: center;
      gap: 5px; 
      padding: 5px 10px; 
      border-radius: 7px; 
      font-size: 13px; 
      font-weight: 700; 
      cursor: pointer; 
      user-select: none; 
      transition: all .15s ease; 
      border: 1px solid transparent; 
      white-space: nowrap; 
      background: #fff;
      color: #475569;
    }
    .status-radio-item input[type=radio] { cursor: pointer; width: 13px; height: 13px; margin: 0; flex-shrink: 0; }
    
    .status-radio-item.opt-present { color: #15803d; border-color: #bbf7d0; background: #f0fdf4; }
    .status-radio-item.opt-present input[type=radio] { accent-color: #166534; }
    .status-radio-item.opt-present:has(input:checked) { background: #dcfce7; border-color: #16a34a; box-shadow: 0 0 0 1px rgba(22,163,74,.25); }
    .status-radio-item.opt-late { color: #b45309; border-color: #fde68a; background: #fffbeb; }
    .status-radio-item.opt-late input[type=radio] { accent-color: #b45309; }
    .status-radio-item.opt-late:has(input:checked) { background: #fef3c7; border-color: #d97706; box-shadow: 0 0 0 1px rgba(217,119,6,.25); }
    .status-radio-item.opt-absent { color: #b91c1c; border-color: #fecaca; background: #fef2f2; }
    .status-radio-item.opt-absent input[type=radio] { accent-color: #b91c1c; }
    .status-radio-item.opt-absent:has(input:checked) { background: #fee2e2; border-color: #dc2626; box-shadow: 0 0 0 1px rgba(220,38,38,.25); }
    .status-radio-item.opt-excused { color: #0369a1; border-color: #bae6fd; background: #f0f9ff; }
    .status-radio-item.opt-excused input[type=radio] { accent-color: #0369a1; }
    .status-radio-item.opt-excused:has(input:checked) { background: #e0f2fe; border-color: #0284c7; box-shadow: 0 0 0 1px rgba(2,132,199,.25); }
    
    .status-radio-item:hover { transform: translateY(-1px); box-shadow: 0 2px 6px rgba(0,0,0,.06); }

    @media(max-width: 900px){
      .td-main { margin-left: 0; }
      .td-sidebar { transform: translateX(-100%); }
      .td-sidebar.open { transform: translateX(0); }
      .filter-card { padding: 10px; gap: 8px; }
      .filter-group, .filter-actions { width: 100%; justify-content: flex-start; }
      .filter-item { flex: 1 1 auto; min-width: 140px; }
      .select-custom { width: 100%; max-width: 100%; }
      .kpi-grid { grid-template-columns: repeat(2, 1fr); }
      .cal-day-cell { min-height: 58px; padding: 4px; }
      .cal-day-num { font-size: 11px; }
      .cal-event-pill { font-size: 9px; padding: 2px 4px; }
      .cal-add-prompt { font-size: 8.5px; padding: 2px; }
      .cr-modal { width: 100vw; height: 100vh; max-width: 100vw; max-height: 100vh; margin: 0; border-radius: 0; }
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
      <li class="active"><a href="attendance"><i class="fa fa-calendar-check-o"></i> Attendance</a></li>
      <li><a href="class_record"><i class="fa fa-table"></i> Class Record</a></li>
      <li><a href="subject_repository"><i class="fa fa-archive"></i> Subject Repository</a></li>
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

<div class="td-main">
  <header class="td-topbar">
    <div style="display:flex;align-items:center;gap:12px;">
      <button class="cl-hamburger" onclick="openSidebar()"><i class="fa fa-bars"></i></button>
      <div>
        <h3>Teacher Attendance Dashboard</h3>
        <p>Record, manage, and auto-sync student attendance to Class Records</p>
      </div>
    </div>
  </header>

  <div class="td-content">

    <!-- Page Hero -->
    <?php
      $heroTitle    = $currentClass ? trim((string)($currentClass['class_name'] ?? '')) : '';
      $heroSubjCode = $currentClass ? cenlearn_get_exact_subject_code($currentClass) : '';
      $heroCourse   = $currentClass ? trim((string)($currentClass['program_code'] ?? '')) : '';
      $heroYr       = $currentClass ? trim((string)($currentClass['year_level'] ?? '')) : '';
      $heroSec      = $currentClass ? trim((string)($currentClass['section'] ?? '')) : '';
      $heroYrSec    = ($heroYr !== '' ? ('Year ' . $heroYr) : '') . ($heroSec !== '' ? (' - Sec ' . $heroSec) : '');
      $heroRoom     = $currentClass ? trim((string)($currentClass['schedule_room'] ?? '')) : '';
      $heroSchedStr = '';
      if ($currentClass) {
          $schedData = json_decode((string)($currentClass['schedule_json'] ?? ''), true);
          if (is_array($schedData)) {
              $slotParts = [];
              foreach ($schedData as $slot) {
                  if (is_array($slot) && (!empty($slot['day']) || !empty($slot['start']))) {
                      $dStr = trim((string)($slot['day'] ?? ''));
                      $tStart = trim((string)($slot['start'] ?? ''));
                      $tEnd   = trim((string)($slot['end'] ?? ''));
                      $tRange = ($tStart !== '' && $tEnd !== '') ? ($tStart . '-' . $tEnd) : ($tStart ?: $tEnd);
                      $slotParts[] = trim($dStr . ' ' . $tRange);
                  }
              }
              if (!empty($slotParts)) {
                  $heroSchedStr = implode(' / ', $slotParts);
              } else {
                  $ayVal  = trim((string)($schedData['academic_year'] ?? ($currentClass['school_year'] ?? '')));
                  $semMap = ['1' => 'First Semester', '2' => 'Second Semester', '3' => 'Summer'];
                  $semVal = $semMap[(string)($schedData['semester'] ?? '')] ?? '';
                  $termBits = [];
                  if ($ayVal !== '')  $termBits[] = 'A.Y. ' . $ayVal;
                  if ($semVal !== '') $termBits[] = $semVal;
                  $heroSchedStr = implode(' • ', $termBits);
              }
          } elseif (!empty($currentClass['school_year'])) {
              $heroSchedStr = 'A.Y. ' . trim((string)$currentClass['school_year']);
          }
          if ($heroRoom !== '') {
              $heroSchedStr = ($heroSchedStr !== '' ? ($heroSchedStr . ' • ') : '') . 'Room ' . $heroRoom;
          }
      }
    ?>
    <div class="page-hero">
      <div class="page-hero-inner">
        <div>
          <h2><i class="fa fa-calendar-check-o" style="margin-right:8px;opacity:.9;"></i><?php echo htmlspecialchars($heroTitle !== '' ? $heroTitle : 'Class Attendance Tracking & Calendar'); ?></h2>
          <?php if ($currentClass): ?>
            <div class="ph-meta-row">
              <?php if ($heroSchedStr !== ''): ?>
                <span class="ph-meta-pill"><i class="fa fa-calendar"></i> Schedule: <?php echo htmlspecialchars($heroSchedStr); ?></span>
              <?php endif; ?>
              <?php if ($heroSubjCode !== ''): ?>
                <span class="ph-meta-pill"><i class="fa fa-tag"></i> <?php echo htmlspecialchars($heroSubjCode); ?></span>
              <?php endif; ?>
              <?php if ($heroCourse !== ''): ?>
                <span class="ph-meta-pill"><i class="fa fa-graduation-cap"></i> Course: <?php echo htmlspecialchars($heroCourse); ?></span>
              <?php endif; ?>
              <?php if ($heroYrSec !== ''): ?>
                <span class="ph-meta-pill"><i class="fa fa-users"></i> <?php echo htmlspecialchars($heroYrSec); ?></span>
              <?php endif; ?>
            </div>
          <?php else: ?>
            <p>Select a class below to view its schedule, course, year &amp; section, and record attendance.</p>
          <?php endif; ?>
        </div>
      </div>
    </div>

    <!-- Formal Active Class Banner & Controls -->
    <div class="formal-class-banner">
      <div class="fcb-main-info">
        <div class="fcb-icon-wrap">
          <i class="fa fa-book"></i>
        </div>
        <div class="fcb-text-wrap">
          <div class="fcb-title-row">
            <h3 class="fcb-class-title"><?php echo htmlspecialchars($currentClass['class_name'] ?? 'Select Class'); ?></h3>
          </div>
          <div class="fcb-meta-tags">
            <?php if($currentClass): ?>
              <span class="fcb-tag fcb-tag-code" title="Subject Code" style="display:none;"><i class="fa fa-barcode"></i> <?php echo htmlspecialchars(cenlearn_get_exact_subject_code($currentClass)); ?></span>
              <?php if(!empty($currentClass['program_code'])): ?>
                <span class="fcb-tag fcb-tag-prog" title="Program"><i class="fa fa-graduation-cap"></i> <?php echo htmlspecialchars($currentClass['program_code']); ?></span>
              <?php endif; ?>
              <?php 
                $yr = trim($currentClass['year_level'] ?? '');
                $sec = trim($currentClass['section'] ?? '');
                $yrSec = ($yr !== '' ? ('Year ' . $yr) : '') . ($sec !== '' ? (' - Sec ' . $sec) : '');
                if(!empty($yrSec)):
              ?>
                <span class="fcb-tag fcb-tag-sec" title="Year & Section"><i class="fa fa-users"></i> <?php echo htmlspecialchars($yrSec); ?></span>
              <?php endif; ?>
            <?php else: ?>
              <span class="fcb-tag fcb-tag-muted">No active class selected</span>
            <?php endif; ?>
          </div>
          <div class="fcb-action-row">
            <button type="button" class="fcb-change-btn" onclick="openClassPickerModal()" title="Choose another class">
              <i class="fa fa-exchange"></i> Select / Change Class
            </button>
          </div>
        </div>
      </div>

      <div class="fcb-controls-group">
        <!-- Term Switcher -->
        <div class="fcb-term-toggle">
          <span class="fcb-term-lbl"><i class="fa fa-clock-o" style="color:#10b981;"></i> Term:</span>
          <div class="term-toggle-pills">
            <button type="button" class="term-pill-btn <?php echo $active_term === 'midterm' ? 'active' : ''; ?>" onclick="switchTerm('midterm')">Midterm</button>
            <button type="button" class="term-pill-btn <?php echo $active_term === 'final' ? 'active' : ''; ?>" onclick="switchTerm('final')">Final</button>
          </div>
        </div>

        <!-- View Switcher -->
        <div class="view-switcher">
          <button type="button" class="view-tab-btn active" id="btnTabCalendar" onclick="switchView('calendar')"><i class="fa fa-calendar"></i> Calendar View</button>
          <button type="button" class="view-tab-btn" id="btnTabMatrix" onclick="switchView('matrix')"><i class="fa fa-table"></i> Matrix Sheet</button>
        </div>

        <!-- Quick Actions -->
        <?php if($selected_class_id): ?>
          <a href="class_record_detail?id=<?php echo $selected_class_id; ?>" class="btn-outline">
            <i class="fa fa-file-text-o" style="color:#10b981;"></i> Class Record
          </a>
        <?php endif; ?>
        <button type="button" class="btn-outline" onclick="exportAttendanceCSV()"><i class="fa fa-download"></i> Export CSV</button>
      </div>
    </div>

    <!-- KPI Row -->
    <div class="kpi-grid">
      <div class="kpi-box">
        <strong style="color:#0f172a;"><?php echo $totalStudentsCount; ?></strong>
        <span>Enrolled Students</span>
      </div>
      <div class="kpi-box">
        <strong style="color:#10b981;"><?php echo $totalSessionsCount; ?></strong>
        <span>Sessions Logged</span>
      </div>
      <div class="kpi-box">
        <strong style="color:#166534;"><?php echo $presentPctTotal; ?>%</strong>
        <span>Present Average</span>
      </div>
      <div class="kpi-box">
        <strong style="color:#b45309;"><?php echo $latePctTotal; ?>%</strong>
        <span>Late Average</span>
      </div>
      <div class="kpi-box">
        <strong style="color:#b91c1c;"><?php echo $absentPctTotal; ?>%</strong>
        <span>Absent Average</span>
      </div>
    </div>

    <!-- VIEW 1: INTERACTIVE ATTENDANCE CALENDAR -->
    <div id="viewCalendar">
      <div class="calendar-card">
        <div class="calendar-header">
          <h4><i class="fa fa-calendar-check-o" style="color:#10b981;"></i> Attendance Calendar</h4>
          <div style="display:flex;align-items:center;gap:10px;">
            <button class="cal-nav-btn" onclick="prevCalMonth()"><i class="fa fa-chevron-left"></i></button>
            <span id="calMonthYearLabel" style="font-size:14px;font-weight:800;color:#0f172a;min-width:140px;text-align:center;"></span>
            <button class="cal-nav-btn" onclick="nextCalMonth()"><i class="fa fa-chevron-right"></i></button>
            <button class="btn-outline" style="padding:4px 10px;font-size:11px;" onclick="todayCalMonth()">Today</button>
          </div>
        </div>

        <div class="calendar-body-wrapper">
          <div class="calendar-grid">
            <div class="cal-day-hdr">Sun</div>
            <div class="cal-day-hdr">Mon</div>
            <div class="cal-day-hdr">Tue</div>
            <div class="cal-day-hdr">Wed</div>
            <div class="cal-day-hdr">Thu</div>
            <div class="cal-day-hdr">Fri</div>
            <div class="cal-day-hdr">Sat</div>
          </div>

          <div class="calendar-grid" id="calGridBody">
            <!-- Calendar Days Rendered Dynamically via JS -->
          </div>
        </div>
      </div>
    </div>

    <!-- VIEW 2: ATTENDANCE MATRIX SHEET -->
    <div id="viewMatrix" style="display:none;">
      <div class="table-card">
        <div class="table-header">
          <h4><i class="fa fa-th-list" style="color:#10b981;"></i> Attendance Matrix Sheet &bull; <?php echo ucfirst($active_term); ?> Term</h4>
          <span style="font-size:11px;color:#64748b;font-weight:600;">
            <span style="color:#15803d;">● Present (2 pts)</span> &bull;
            <span style="color:#b45309;">● Late (1 pt)</span> &bull;
            <span style="color:#b91c1c;">● Absent (0 pts)</span>
          </span>
        </div>

        <?php if(empty($studentRows)): ?>
          <div style="text-align:center;padding:48px 20px;color:#94a3b8;">
            <i class="fa fa-users" style="font-size:36px;margin-bottom:10px;opacity:.5;"></i>
            <p style="margin:0;">No students enrolled in this class yet.</p>
          </div>
        <?php elseif(empty($sessions)): ?>
          <div style="text-align:center;padding:48px 20px;color:#94a3b8;">
            <i class="fa fa-calendar-check-o" style="font-size:36px;margin-bottom:10px;opacity:.5;"></i>
            <p style="margin:0;font-size:14px;font-weight:600;color:#334155;">No attendance sessions created yet for <?php echo ucfirst($active_term); ?> term.</p>
            <p style="margin:4px 0;font-size:12px;">Select today's date in the Calendar to record class attendance.</p>
          </div>
        <?php else: ?>
          <div class="table-responsive-custom">
            <table class="att-table" id="matrixAttTable">
              <thead>
                <tr>
                  <th style="width:36px;">#</th>
                  <th class="col-name">Student Name</th>
                  <?php foreach($sessions as $sess): 
                    $isOnline = ($sess['session_type'] ?? '') === 'online' || intval($sess['live_session_id'] ?? 0) > 0;
                    $hdrDate = date('M d, Y', strtotime($sess['attendance_date']));
                  ?>
                    <th style="min-width:62px;text-align:center;">
                      <div style="margin-bottom:3px;">
                        <?php if($isOnline): ?>
                          <span style="display:inline-flex;align-items:center;gap:3px;padding:1px 5px;border-radius:4px;font-size:8.5px;font-weight:800;background:#e0f2fe;color:#0284c7;border:1px solid #bae6fd;" title="Online Class"><i class="fa fa-video-camera"></i> ONLINE</span>
                        <?php else: ?>
                          <span style="display:inline-flex;align-items:center;gap:3px;padding:1px 5px;border-radius:4px;font-size:8.5px;font-weight:800;background:#f0fdf4;color:#166534;border:1px solid #bbf7d0;" title="Face-to-Face"><i class="fa fa-users"></i> F2F</span>
                        <?php endif; ?>
                      </div>
                      <span style="font-weight:700;color:#0f172a;font-size:11px;line-height:1.2;display:block;text-transform:none;letter-spacing:0;"><?php echo htmlspecialchars($hdrDate); ?></span>
                      <button style="border:none;background:none;color:#ef4444;font-size:10px;cursor:pointer;opacity:.6;margin-top:2px;" onclick="deleteSession(<?php echo (int)$sess['id']; ?>)" title="Delete session"><i class="fa fa-trash"></i></button>
                    </th>
                  <?php endforeach; ?>
                  <th style="min-width:65px;background:#f0fdf4;color:#166534;">Present</th>
                  <th style="min-width:65px;background:#fffbeb;color:#b45309;">Late</th>
                  <th style="min-width:65px;background:#fef2f2;color:#991b1b;">Absent</th>
                  <th style="min-width:75px;background:#eff6ff;color:#1d4ed8;">Att %</th>
                </tr>
              </thead>
              <tbody>
                <?php foreach($studentRows as $idx => $st):
                  $uc = $st['user_code'];
                  $stPresent = 0; $stLate = 0; $stAbsent = 0; $stExcused = 0;
                  foreach($sessions as $sess){
                    $stStatus = $attMap[$sess['id']][$uc] ?? null;
                    if($stStatus === 'present') $stPresent++;
                    elseif($stStatus === 'late') $stLate++;
                    elseif($stStatus === 'absent') $stAbsent++;
                    elseif($stStatus === 'excused') $stExcused++;
                  }
                  $stTotalEarned = ($stPresent * 2.0) + ($stLate * 1.0) + ($stExcused * 2.0);
                  $stTotalMax    = count($sessions) * 2.0;
                  $stPct         = $stTotalMax > 0 ? round(($stTotalEarned / $stTotalMax) * 100, 1) : 0;
                ?>
                <tr data-student-code="<?php echo htmlspecialchars($uc, ENT_QUOTES); ?>" data-session-count="<?php echo count($sessions); ?>">
                  <td style="color:#94a3b8;font-size:11px;"><?php echo $idx + 1; ?></td>
                  <td class="col-name">
                    <div class="col-name-text"><?php echo htmlspecialchars($st['last_name'].', '.$st['first_name']); ?></div>
                  </td>

                  <?php foreach($sessions as $sess):
                    $sid = $sess['id'];
                    $status = $attMap[$sid][$uc] ?? 'unrecorded';
                    $rem = $attRemarksMap[$sid][$uc] ?? '';
                    $tipParts = [];
                    if($status === 'present') $tipParts[] = 'Present (2 pts)';
                    elseif($status === 'late') $tipParts[] = 'Late (1 pt)';
                    elseif($status === 'absent') $tipParts[] = 'Absent (0 pts)';
                    elseif($status === 'excused') $tipParts[] = 'Excused (2 pts)';
                    else $tipParts[] = 'Not recorded — click to mark';
                    if($rem !== '') $tipParts[] = $rem;
                    $cellTitle = htmlspecialchars(implode(' · ', $tipParts), ENT_QUOTES, 'UTF-8');
                    $iconClass = in_array($status, ['present','late','absent','excused'], true) ? $status : 'unrecorded';
                  ?>
                  <td style="text-align:center;padding:4px 5px;" data-sess-id="<?php echo (int)$sid; ?>">
                    <button type="button" class="btn-att-icon <?php echo $iconClass; ?>" data-status="<?php echo htmlspecialchars($status); ?>" onclick="cycleStatus(<?php echo (int)$sid; ?>, '<?php echo addslashes($uc); ?>', this)" title="<?php echo $cellTitle; ?>">
                      <?php if($status === 'excused'): ?><i class="fa fa-shield"></i>
                      <?php elseif($status === 'late'): ?><i class="fa fa-clock-o"></i>
                      <?php elseif($status === 'present'): ?><i class="fa fa-check"></i>
                      <?php elseif($status === 'absent'): ?><i class="fa fa-times"></i>
                      <?php else: ?><i class="fa fa-minus" style="font-size:11px;"></i>
                      <?php endif; ?>
                    </button>
                  </td>
                  <?php endforeach; ?>

                  <td class="st-present-cell" style="font-weight:700;color:#166534;background:#f0fdf4;"><?php echo $stPresent; ?></td>
                  <td class="st-late-cell" style="font-weight:700;color:#b45309;background:#fffbeb;"><?php echo $stLate; ?></td>
                  <td class="st-absent-cell" style="font-weight:700;color:#991b1b;background:#fef2f2;"><?php echo $stAbsent; ?></td>
                  <td class="st-pct-cell" style="font-weight:800;color:<?php echo $stPct >= 75 ? '#166534' : '#991b1b'; ?>;background:#eff6ff;">
                    <?php echo $stPct; ?>%
                  </td>
                </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </div>
    </div>

  </div>
</div>

<!-- Modal: Take / Edit Attendance Session -->
<div class="cr-modal-overlay" id="takeAttModal">
  <div class="cr-modal" id="takeAttModalContainer">
    <div class="cr-modal-body">
      <input type="hidden" id="attModalSessionId" value="0">
      <input type="hidden" id="attModalTerm" value="<?php echo $active_term; ?>">
      
      <div style="display:flex;align-items:center;justify-content:space-between;border-bottom:1px solid #e2e8f0;padding-bottom:10px;margin-bottom:14px;">
        <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
          <h4 id="attModalHeaderTitle" style="margin:0;font-size:16px;font-weight:700;color:#0f172a;display:flex;align-items:center;gap:6px;">
            <i class="fa fa-calendar-check-o" style="color:#10b981;"></i> Record Attendance
          </h4>
          <span id="attModalSessionBadge" style="display:none;"></span>
        </div>
        <div style="display:flex;align-items:center;gap:6px;">
          <button type="button" class="btn-outline" style="padding:4px 8px;font-size:12px;" onclick="toggleModalFullscreen()" title="Toggle Fullscreen"><i class="fa fa-expand" id="modalFsIcon"></i></button>
          <button type="button" class="btn-outline" style="padding:4px 8px;font-size:12px;" onclick="closeModal('takeAttModal')" title="Close"><i class="fa fa-times"></i></button>
        </div>
      </div>

      <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:10px 14px;margin-bottom:14px;display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">
        <div style="display:flex;align-items:center;gap:8px;">
          <i class="fa fa-calendar" style="color:#10b981;font-size:16px;"></i>
          <label for="attModalDate" style="font-size:12.5px;font-weight:700;color:#1e293b;margin:0;">Attendance Date:</label>
        </div>
        <input type="date" id="attModalDate" value="<?php echo date('Y-m-d'); ?>" max="<?php echo date('Y-m-d'); ?>" onchange="onModalDateChange(this.value)" style="padding:6px 12px;border:1.5px solid #cbd5e1;border-radius:8px;font-size:13px;font-weight:600;color:#0f172a;background:#ffffff;outline:none;font-family:'Inter',sans-serif;">
      </div>

      <div style="display:flex;align-items:center;justify-content:space-between;margin:4px 0 12px;flex-wrap:wrap;gap:8px;">
        <strong style="font-size:14px;color:#0f172a;"><i class="fa fa-users" style="color:#10b981;"></i> Enrolled Student Roster (<?php echo count($studentRows); ?>)</strong>
        <div style="display:flex;align-items:center;gap:6px;">
          <button type="button" class="btn-outline" style="font-size:11.5px;padding:3px 8px;border-radius:6px;" onclick="markAllRoster('present')"><i class="fa fa-check" style="color:#10b981;"></i> All Present</button>
          <button type="button" class="btn-outline" style="font-size:11.5px;padding:3px 8px;border-radius:6px;" onclick="markAllRoster('absent')"><i class="fa fa-times" style="color:#ef4444;"></i> All Absent</button>
          <button type="button" class="btn-outline" style="font-size:11.5px;padding:3px 8px;border-radius:6px;" onclick="clearAllRoster()"><i class="fa fa-eraser" style="color:#64748b;"></i> Clear</button>
        </div>
      </div>

      <!-- Single 1-Column Full-Width Roster Layout -->
      <div class="roster-container">
        <table class="roster-table">
          <thead>
            <tr>
              <th style="width:40px;text-align:center;">#</th>
              <th>STUDENT NAME</th>
              <th style="text-align:center;">ATTENDANCE STATUS</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach($studentRows as $i => $st): ?>
              <tr>
                <td style="color:#94a3b8;font-weight:700;text-align:center;font-size:11.5px;"><?php echo $i + 1; ?></td>
                <td>
                  <div class="col-name-text"><?php echo htmlspecialchars($st['last_name'].', '.$st['first_name']); ?></div>
                  <div id="roster_rem_<?php echo $st['user_code']; ?>" style="font-size:11px;color:#0284c7;font-weight:600;margin-top:2px;display:none;"></div>
                </td>
                <td style="text-align:center;">
                  <div class="status-radio-group">
                    <label class="status-radio-item opt-present" title="Present (2 pts)" aria-label="Present (2 pts)">
                      <input type="radio" name="roster_status_<?php echo $st['user_code']; ?>" value="present">
                      <i class="fa fa-check" aria-hidden="true"></i>
                    </label>
                    <label class="status-radio-item opt-late" title="Late (1 pt)" aria-label="Late (1 pt)">
                      <input type="radio" name="roster_status_<?php echo $st['user_code']; ?>" value="late">
                      <i class="fa fa-clock-o" aria-hidden="true"></i>
                    </label>
                    <label class="status-radio-item opt-absent" title="Absent (0 pts)" aria-label="Absent (0 pts)">
                      <input type="radio" name="roster_status_<?php echo $st['user_code']; ?>" value="absent">
                      <i class="fa fa-times" aria-hidden="true"></i>
                    </label>
                    <label class="status-radio-item opt-excused" title="Excused (2 pts)" aria-label="Excused (2 pts)">
                      <input type="radio" name="roster_status_<?php echo $st['user_code']; ?>" value="excused">
                      <i class="fa fa-shield" aria-hidden="true"></i>
                    </label>
                  </div>
                </td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>

      <div id="attModalAlert" style="display:none;margin-top:10px;padding:8px 12px;background:#fef2f2;border:1px solid #fecaca;color:#991b1b;border-radius:8px;font-size:12px;"></div>
    </div>

    <div class="cr-modal-foot">
      <button class="btn-outline" onclick="closeModal('takeAttModal')">Cancel</button>
      <button class="btn-green" id="btnSubmitAttendance" onclick="submitAttendanceSession()"><i class="fa fa-save"></i> Save & Auto-Sync to Class Record</button>
    </div>
  </div>
</div>

<!-- Formal Class Picker Modal (Compact & Responsive) -->
<div class="cr-modal-overlay" id="classPickerModal">
  <div class="cr-modal cr-modal-compact">
    <div class="cr-modal-head" style="padding: 12px 16px; border-bottom: 1px solid #e2e8f0; display: flex; align-items: center; justify-content: space-between; background: #f8fafc; border-radius: 12px 12px 0 0;">
      <div>
        <h4 style="margin:0;font-size:14px;font-weight:800;color:#0f172a;display:flex;align-items:center;gap:6px;">
          <i class="fa fa-th-list" style="color:#10b981;"></i> Select Class for Attendance
        </h4>
        <p style="margin:2px 0 0;font-size:11px;color:#64748b;">Choose a class from your assigned subjects to view and track attendance.</p>
      </div>
      <button type="button" class="btn-outline" style="padding:3px 7px;font-size:11px;height:24px;" onclick="closeModal('classPickerModal')" title="Close"><i class="fa fa-times"></i></button>
    </div>

    <div class="cr-modal-body" style="padding: 12px 16px;">
      <!-- Search Filter Bar -->
      <div style="margin-bottom: 10px; position: relative;">
        <i class="fa fa-search" style="position:absolute;left:10px;top:9px;color:#94a3b8;font-size:12px;"></i>
        <input type="text" id="cpSearchInput" onkeyup="filterClassPickerRows()" placeholder="Quick search by subject, code, program, or year & section..." style="width:100%;height:32px;padding:0 10px 0 30px;border:1.5px solid #cbd5e1;border-radius:7px;font-size:11.5px;font-family:'Inter',sans-serif;outline:none;transition:border-color .18s;">
      </div>

      <!-- Formal Class List Table -->
      <div style="border: 1px solid #e2e8f0; border-radius: 8px; overflow: hidden; max-height: 380px; overflow-y: auto; -webkit-overflow-scrolling: touch;">
        <table class="cp-formal-table" style="width:100%; border-collapse: collapse; text-align: left; font-size: 12.5px;">
          <thead>
            <tr>
              <th style="padding: 11px 16px;">Subject / Class Name</th>
              <th style="padding: 11px 14px;">Subject Code</th>
              <th style="padding: 11px 14px;">Program</th>
              <th style="padding: 11px 14px;">Year &amp; Section</th>
              <th style="padding: 11px 14px; text-align:center;">Students</th>
              <th style="padding: 11px 16px; text-align:right;">Action</th>
            </tr>
          </thead>
          <tbody id="cpTableBody">
            <?php foreach($classes as $c): 
              $cId = (int)$c['id'];
              $isCurrent = ($cId === $selected_class_id);
              $cSubjCode = cenlearn_get_exact_subject_code($c);
              $cName = trim($c['class_name'] ?? '');
              $cProg = trim($c['program_code'] ?? '—');
              $cYr = trim($c['year_level'] ?? '');
              $cSec = trim($c['section'] ?? '');
              $yrSecStr = ($cYr !== '' ? ('Year ' . $cYr) : '') . ($cSec !== '' ? (' - Sec ' . $cSec) : '');
              if(empty($yrSecStr)) $yrSecStr = '—';
              $stCount = intval($c['student_count'] ?? 0);
            ?>
              <tr class="cp-row <?php echo $isCurrent ? 'cp-row-current' : ''; ?>" data-search="<?php echo htmlspecialchars(strtolower($cName . ' ' . $cSubjCode . ' ' . $cProg . ' ' . $yrSecStr)); ?>" style="border-bottom: 1px solid #f1f5f9; cursor: pointer;" onclick="selectClassAndReload(<?php echo $cId; ?>)">
                <td style="padding: 12px 16px; font-weight: 700; color: #0f172a;">
                  <div style="display:flex;align-items:center;gap:10px;">
                    <div style="width:32px;height:32px;border-radius:8px;background:<?php echo $isCurrent ? 'linear-gradient(135deg,#10b981,#059669)' : '#f1f5f9'; ?>;color:<?php echo $isCurrent ? '#fff' : '#475569'; ?>;display:flex;align-items:center;justify-content:center;font-size:13px;flex-shrink:0;">
                      <i class="fa fa-book"></i>
                    </div>
                    <span><?php echo htmlspecialchars($cName); ?></span>
                  </div>
                </td>
                <td style="padding: 12px 14px;">
                  <span style="display:inline-block;padding:3px 8px;border-radius:6px;background:#f8fafc;color:#1e293b;font-weight:700;font-size:11px;border:1px solid #cbd5e1;font-family:ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;">
                    <?php echo htmlspecialchars($cSubjCode); ?>
                  </span>
                </td>
                <td style="padding: 12px 14px; color: #1d4ed8; font-weight: 600;">
                  <?php echo htmlspecialchars($cProg); ?>
                </td>
                <td style="padding: 12px 14px; color: #475569; font-weight: 600;">
                  <?php echo htmlspecialchars($yrSecStr); ?>
                </td>
                <td style="padding: 12px 14px; text-align: center;">
                  <span style="display:inline-flex;align-items:center;gap:4px;padding:2px 8px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;font-size:11px;font-weight:600;color:#64748b;">
                    <i class="fa fa-user" style="font-size:10px;"></i> <?php echo $stCount; ?>
                  </span>
                </td>
                <td style="padding: 12px 16px; text-align: right;">
                  <?php if($isCurrent): ?>
                    <span style="display:inline-flex;align-items:center;gap:5px;padding:5px 12px;background:#ecfdf5;color:#059669;border:1px solid #a7f3d0;border-radius:7px;font-size:11.5px;font-weight:700;">
                      <i class="fa fa-check-circle"></i> Active
                    </span>
                  <?php else: ?>
                    <button type="button" class="btn-select-cp" onclick="event.stopPropagation(); selectClassAndReload(<?php echo $cId; ?>)">
                      Select <i class="fa fa-arrow-right" style="font-size:10px;margin-left:4px;"></i>
                    </button>
                  <?php endif; ?>
                </td>
              </tr>
            <?php endforeach; ?>
            <tr id="cpNoResultsRow" style="display:none;">
              <td colspan="6" style="text-align:center;padding:32px 16px;color:#94a3b8;">
                <i class="fa fa-search" style="font-size:24px;display:block;margin-bottom:8px;opacity:.5;"></i>
                No matching classes found.
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <div class="cr-modal-foot" style="padding:12px 20px;background:#f8fafc;border-top:1px solid #e2e8f0;display:flex;justify-content:flex-end;">
      <button type="button" class="btn-outline" onclick="closeModal('classPickerModal')">Close</button>
    </div>
  </div>
</div>

<script src="bower_components/jquery/dist/jquery.min.js"></script>
<script src="bower_components/bootstrap/dist/js/bootstrap.min.js"></script>
<script src="dist/js/cenlearn-dialog.js?v=2.6"></script>
<script>
var CLASS_ID = <?php echo $selected_class_id; ?>;
var ACTIVE_TERM = <?php echo json_encode($active_term); ?>;
var TERM_SYNC_STORAGE_KEY = 'cenlearn_term_sync_' + <?php echo json_encode($attUserKey); ?>;
try {
  if (ACTIVE_TERM === 'midterm' || ACTIVE_TERM === 'final') {
    localStorage.setItem(TERM_SYNC_STORAGE_KEY, ACTIVE_TERM);
  }
} catch (e) {}
window.addEventListener('storage', function(ev) {
  if (ev.key === TERM_SYNC_STORAGE_KEY && (ev.newValue === 'midterm' || ev.newValue === 'final') && ev.newValue !== ACTIVE_TERM) {
    window.location.replace(CLASS_ID ? ('?class_id=' + CLASS_ID) : 'attendance');
  }
});
var STUDENTS = <?php echo json_encode(array_column($studentRows, 'user_code')); ?>;
var SESSIONS_LIST = <?php echo json_encode($sessions); ?>;
var ATT_MAP = <?php echo json_encode($attMap); ?>;
var ATT_REMARKS_MAP = <?php echo json_encode($attRemarksMap); ?>;

var currentCalDate = new Date();

function escapeHtml(text) {
  return text
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;")
      .replace(/'/g, "&#039;");
}

function switchTerm(term) {
  if (term === ACTIVE_TERM) return;
  var targetUrl = '?class_id=' + CLASS_ID + '&term=' + term;
  var isFinal = (term === 'final');
  var title = isFinal ? 'Proceed to Final Term?' : 'Back to Midterm Term?';
  var msg = isFinal
    ? 'Do you want to proceed to the Final Term for this class?\n\nClass Record, Attendance, Online Class, Quizzes, and Assignments for this class will follow the Final Term.'
    : 'Do you want to go back to the Midterm Term for this class?\n\nClass Record, Attendance, Online Class, Quizzes, and Assignments for this class will return to Midterm Term.';
  if (window.CenDialog && typeof window.CenDialog.confirm === 'function') {
    window.CenDialog.confirm(msg, function() {
      window.location.href = targetUrl;
    }, null, {
      title: title,
      type: isFinal ? 'info' : 'warning',
      confirmText: isFinal ? 'Yes, Proceed to Final' : 'Yes, Back to Midterm',
      cancelText: 'Cancel',
      confirmIcon: isFinal ? 'fa-arrow-right' : 'fa-undo'
    });
  } else if (window.confirm(msg)) {
    window.location.href = targetUrl;
  }
}

function selectClassAndReload(cid) {
  window.location.href = '?class_id=' + cid;
}

function openClassPickerModal() {
  var input = document.getElementById('cpSearchInput');
  if(input) input.value = '';
  filterClassPickerRows();
  openModal('classPickerModal');
  setTimeout(function(){
    var inp = document.getElementById('cpSearchInput');
    if(inp) inp.focus();
  }, 100);
}

function filterClassPickerRows() {
  var q = (document.getElementById('cpSearchInput').value || '').toLowerCase().trim();
  var rows = document.querySelectorAll('.cp-row');
  var visibleCount = 0;
  rows.forEach(function(row){
    var searchText = row.getAttribute('data-search') || '';
    if(!q || searchText.indexOf(q) !== -1) {
      row.style.display = '';
      visibleCount++;
    } else {
      row.style.display = 'none';
    }
  });
  var noRes = document.getElementById('cpNoResultsRow');
  if(noRes) {
    noRes.style.display = (visibleCount === 0) ? '' : 'none';
  }
}

function changeFilters() {
  var elC = document.getElementById('selectClassFilter');
  var elT = document.getElementById('selectTermFilter');
  var cid = elC ? elC.value : CLASS_ID;
  var term = elT ? elT.value : ACTIVE_TERM;
  window.location.href = '?class_id=' + cid + '&term=' + term;
}

function switchView(view) {
  if(view === 'calendar') {
    document.getElementById('viewCalendar').style.display = 'block';
    document.getElementById('viewMatrix').style.display = 'none';
    document.getElementById('btnTabCalendar').classList.add('active');
    document.getElementById('btnTabMatrix').classList.remove('active');
  } else {
    document.getElementById('viewCalendar').style.display = 'none';
    document.getElementById('viewMatrix').style.display = 'block';
    document.getElementById('btnTabCalendar').classList.remove('active');
    document.getElementById('btnTabMatrix').classList.add('active');
  }
}

function openModal(id){ 
  var el = document.getElementById(id);
  if(el) el.classList.add('open'); 
}
function closeModal(id){ 
  var el = document.getElementById(id);
  if(el) {
    el.classList.remove('open'); 
    el.classList.remove('has-fs');
    var container = el.querySelector('.cr-modal');
    if(container) container.classList.remove('is-fullscreen');
    var icon = document.getElementById('modalFsIcon');
    if(icon) icon.className = 'fa fa-expand';
  }
}

function toggleModalFullscreen() {
  var el = document.getElementById('takeAttModalContainer');
  var icon = document.getElementById('modalFsIcon');
  var overlay = document.getElementById('takeAttModal');
  if(!el) return;
  if(el.classList.contains('is-fullscreen')) {
    el.classList.remove('is-fullscreen');
    if(overlay) overlay.classList.remove('has-fs');
    if(icon) icon.className = 'fa fa-expand';
  } else {
    el.classList.add('is-fullscreen');
    if(overlay) overlay.classList.add('has-fs');
    if(icon) icon.className = 'fa fa-compress';
  }
}

function formatDateTitle(dateStr) {
  if(!dateStr) return '';
  var parts = dateStr.split('-');
  var monthNames = ["January","February","March","April","May","June","July","August","September","October","November","December"];
  if(parts.length === 3) {
    var mIndex = parseInt(parts[1], 10) - 1;
    var day = parseInt(parts[2], 10);
    return monthNames[mIndex] + ' ' + day + ', ' + parts[0];
  }
  return dateStr;
}

function onModalDateChange(newDate) {
  var formatted = formatDateTitle(newDate);
  var titleEl = document.getElementById('attModalHeaderTitle');
  if (titleEl) titleEl.innerHTML = '<i class="fa fa-calendar-check-o"></i> Record Attendance for ' + formatted;
}

function openTakeAttendanceModal(){
  if(!CLASS_ID){ alert('Please select a class first.'); return; }
  document.getElementById('attModalSessionId').value = 0;
  var todayVal = document.getElementById('attModalDate').value;
  onModalDateChange(todayVal);
  document.getElementById('attModalAlert').style.display = 'none';
  openModal('takeAttModal');
}

function clearAllRoster() {
  STUDENTS.forEach(function(code){
    var radios = document.getElementsByName('roster_status_' + code);
    for(var i=0; i<radios.length; i++){
      radios[i].checked = false;
    }
  });
}

function openTakeAttendanceModalWithDate(dateStr, defaultTitle, sessionId) {
  if(!CLASS_ID){ alert('Please select a class first.'); return; }

  document.getElementById('attModalSessionId').value = sessionId || 0;
  document.getElementById('attModalDate').value = dateStr;
  onModalDateChange(dateStr);
  document.getElementById('attModalAlert').style.display = 'none';

  var badgeEl = document.getElementById('attModalSessionBadge');
  var titleEl = document.getElementById('attModalHeaderTitle');

  if(sessionId > 0) {
    var curSess = null;
    for(var s=0; s<SESSIONS_LIST.length; s++){
      if(String(SESSIONS_LIST[s].id) === String(sessionId)){
        curSess = SESSIONS_LIST[s];
        break;
      }
    }
    var isOnline = curSess && (curSess.session_type === 'online');

    if(titleEl) {
      titleEl.innerHTML = (isOnline ? '<i class="fa fa-video-camera" style="color:#0284c7;"></i> Edit Online Class Attendance for ' : '<i class="fa fa-pencil-square-o" style="color:#10b981;"></i> Edit Attendance for ') + formatDateTitle(dateStr);
    }
    if(badgeEl) {
      if(isOnline){
        badgeEl.innerHTML = '<span style="display:inline-flex;align-items:center;gap:4px;padding:2px 8px;background:#e0f2fe;color:#0369a1;border:1px solid #bae6fd;border-radius:6px;font-size:11px;font-weight:700;"><i class="fa fa-video-camera"></i> Online Class</span>';
        badgeEl.style.display = 'inline-block';
      } else {
        badgeEl.innerHTML = '<span style="display:inline-flex;align-items:center;gap:4px;padding:2px 8px;background:#f0fdf4;color:#166534;border:1px solid #bbf7d0;border-radius:6px;font-size:11px;font-weight:700;"><i class="fa fa-users"></i> F2F Class</span>';
        badgeEl.style.display = 'inline-block';
      }
    }

    var sessRecs = ATT_MAP[sessionId] || {};
    var sessRemarks = ATT_REMARKS_MAP[sessionId] || {};

    STUDENTS.forEach(function(code){
      var stStatus = sessRecs[code] || '';
      var radios = document.getElementsByName('roster_status_' + code);
      for(var i=0; i<radios.length; i++){
        radios[i].checked = (radios[i].value === stStatus);
      }

      var remEl = document.getElementById('roster_rem_' + code);
      if(remEl) {
        var remText = sessRemarks[code] || '';
        if(remText) {
          remEl.innerHTML = '<i class="fa fa-info-circle"></i> ' + escapeHtml(remText);
          remEl.style.display = 'block';
        } else {
          remEl.innerHTML = '';
          remEl.style.display = 'none';
        }
      }
    });
  } else {
    if(titleEl) {
      titleEl.innerHTML = '<i class="fa fa-calendar-check-o" style="color:#10b981;"></i> Record Attendance for ' + formatDateTitle(dateStr);
    }
    if(badgeEl) {
      badgeEl.innerHTML = '<span style="display:inline-flex;align-items:center;gap:4px;padding:2px 8px;background:#f0fdf4;color:#166534;border:1px solid #bbf7d0;border-radius:6px;font-size:11px;font-weight:700;"><i class="fa fa-users"></i> F2F Class</span>';
      badgeEl.style.display = 'inline-block';
    }
    STUDENTS.forEach(function(code){
      var remEl = document.getElementById('roster_rem_' + code);
      if(remEl) {
        remEl.innerHTML = '';
        remEl.style.display = 'none';
      }
    });
    // Clear all radio choices so NO student is auto-marked Present by default
    clearAllRoster();
  }

  openModal('takeAttModal');
}

// ── Render Monthly Calendar ───────────────────────────────────────────────────
function renderCalendar() {
  var year = currentCalDate.getFullYear();
  var month = currentCalDate.getMonth();

  var monthNames = ["January","February","March","April","May","June","July","August","September","October","November","December"];
  document.getElementById('calMonthYearLabel').textContent = monthNames[month] + " " + year;

  var firstDay = new Date(year, month, 1).getDay();
  var daysInMonth = new Date(year, month + 1, 0).getDate();
  var prevMonthDays = new Date(year, month, 0).getDate();

  var container = document.getElementById('calGridBody');
  if(!container) return;
  container.innerHTML = '';

  var now = new Date();
  var todayStr = now.getFullYear() + '-' + String(now.getMonth() + 1).padStart(2, '0') + '-' + String(now.getDate()).padStart(2, '0');

  // Map sessions by date (array per date to support both F2F and Online sessions on same day)
  var sessMapByDate = {};
  SESSIONS_LIST.forEach(function(s){
    if(!sessMapByDate[s.attendance_date]) sessMapByDate[s.attendance_date] = [];
    sessMapByDate[s.attendance_date].push(s);
  });

  function buildPillsHtml(sList, dStr) {
    if(!sList || sList.length === 0) return '';
    var phtml = '';
    sList.forEach(function(sObj){
      var isOnline = (sObj.session_type === 'online') || (parseInt(sObj.live_session_id, 10) > 0);
      var pillClass = isOnline ? 'cal-event-pill online-pill' : 'cal-event-pill has-att';
      var icon = isOnline ? 'fa-video-camera' : 'fa-check-circle';
      var pillLabel = isOnline ? 'Online' : formatDateTitle(dStr);
      phtml += '<div class="' + pillClass + '" style="margin-bottom:3px;cursor:pointer;" onclick="event.stopPropagation(); openTakeAttendanceModalWithDate(\'' + dStr + '\', \'\', ' + sObj.id + ');"><span style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"><i class="fa ' + icon + '"></i> ' + escapeHtml(pillLabel) + '</span></div>';
    });
    return phtml;
  }

  // Previous month trailing days
  var prevMonth = month === 0 ? 11 : month - 1;
  var prevYear  = month === 0 ? year - 1 : year;

  for (var i = firstDay - 1; i >= 0; i--) {
    var d = prevMonthDays - i;
    var monthStrP = String(prevMonth + 1).padStart(2, '0');
    var dayStrP = String(d).padStart(2, '0');
    var dateStrP = prevYear + '-' + monthStrP + '-' + dayStrP;

    var cell = document.createElement('div');
    cell.className = 'cal-day-cell other-month';

    var sessListP = sessMapByDate[dateStrP] || [];
    var htmlP = '<div class="cal-day-num"><span>' + d + '</span></div>';
    htmlP += buildPillsHtml(sessListP, dateStrP);

    cell.innerHTML = htmlP;

    (function(dStr, sList) {
      cell.onclick = function(e) {
        if(e.target.closest('.cal-event-pill')) return;
        if (sList && sList.length === 1) {
          openTakeAttendanceModalWithDate(dStr, sList[0].title, sList[0].id);
        } else if (dStr <= todayStr) {
          openTakeAttendanceModalWithDate(dStr, '', 0);
        } else {
          alert('Attendance cannot be recorded for future dates.');
        }
      };
    })(dateStrP, sessListP);

    container.appendChild(cell);
  }

  // Current month days
  for (var day = 1; day <= daysInMonth; day++) {
    var monthStr = String(month + 1).padStart(2, '0');
    var dayStr = String(day).padStart(2, '0');
    var dateStr = year + '-' + monthStr + '-' + dayStr;

    var cell = document.createElement('div');
    var isToday = (dateStr === todayStr);
    cell.className = 'cal-day-cell' + (isToday ? ' today' : '');

    var sessList = sessMapByDate[dateStr] || [];

    var html = '<div class="cal-day-num"><span>' + day + '</span>' + (isToday ? '<span class="today-badge">TODAY</span>' : '') + '</div>';

    if (sessList.length > 0) {
      html += buildPillsHtml(sessList, dateStr);
    } else if (dateStr <= todayStr) {
      html += '<div class="cal-add-prompt"><i class="fa fa-plus"></i> Record Attendance</div>';
    }

    cell.innerHTML = html;

    (function(dStr, sList) {
      cell.onclick = function(e) {
        if(e.target.closest('.cal-event-pill')) return;
        if (sList && sList.length === 1) {
          openTakeAttendanceModalWithDate(dStr, sList[0].title, sList[0].id);
        } else if (dStr <= todayStr) {
          openTakeAttendanceModalWithDate(dStr, '', 0);
        } else {
          alert('Attendance cannot be recorded for future dates.');
        }
      };
    })(dateStr, sessList);

    container.appendChild(cell);
  }

  // Next month leading days
  var nextMonth = month === 11 ? 0 : month + 1;
  var nextYear  = month === 11 ? year + 1 : year;

  var totalCells = firstDay + daysInMonth;
  var trailingCells = (7 - (totalCells % 7)) % 7;
  for (var nextDay = 1; nextDay <= trailingCells; nextDay++) {
    var monthStrN = String(nextMonth + 1).padStart(2, '0');
    var dayStrN = String(nextDay).padStart(2, '0');
    var dateStrN = nextYear + '-' + monthStrN + '-' + dayStrN;

    var cell = document.createElement('div');
    cell.className = 'cal-day-cell other-month';

    var sessListN = sessMapByDate[dateStrN] || [];
    var htmlN = '<div class="cal-day-num"><span>' + nextDay + '</span></div>';
    htmlN += buildPillsHtml(sessListN, dateStrN);

    cell.innerHTML = htmlN;

    (function(dStr, sList) {
      cell.onclick = function(e) {
        if(e.target.closest('.cal-event-pill')) return;
        if (sList && sList.length === 1) {
          openTakeAttendanceModalWithDate(dStr, sList[0].title, sList[0].id);
        } else if (dStr <= todayStr) {
          openTakeAttendanceModalWithDate(dStr, '', 0);
        } else {
          alert('Attendance cannot be recorded for future dates.');
        }
      };
    })(dateStrN, sessListN);

    container.appendChild(cell);
  }
}

function prevCalMonth() {
  currentCalDate.setMonth(currentCalDate.getMonth() - 1);
  renderCalendar();
}
function nextCalMonth() {
  currentCalDate.setMonth(currentCalDate.getMonth() + 1);
  renderCalendar();
}
function todayCalMonth() {
  currentCalDate = new Date();
  renderCalendar();
}

function markAllRoster(status) {
  STUDENTS.forEach(function(code){
    var radios = document.getElementsByName('roster_status_' + code);
    for(var i=0; i<radios.length; i++){
      if(radios[i].value === status){
        radios[i].checked = true;
      }
    }
  });
}

function submitAttendanceSession(){
  var sessionId = document.getElementById('attModalSessionId').value || 0;
  var date      = document.getElementById('attModalDate').value;
  var term      = document.getElementById('attModalTerm').value;

  if(!date){
    document.getElementById('attModalAlert').textContent = 'Attendance date is required.';
    document.getElementById('attModalAlert').style.display = 'block';
    return;
  }

  // Auto-generate title directly from selected Date (e.g. "Aug 06, 2026")
  var title = formatDateTitle(date);

  var records = [];
  STUDENTS.forEach(function(code){
    var selectedVal = 'absent';
    var radios = document.getElementsByName('roster_status_' + code);
    for(var i=0; i<radios.length; i++){
      if(radios[i].checked){
        selectedVal = radios[i].value;
        break;
      }
    }
    records.push({ student_code: code, status: selectedVal });
  });

  document.getElementById('btnSubmitAttendance').disabled = true;

  $.post('attendance_handler.php', {
    action: 'save_attendance',
    class_id: CLASS_ID,
    session_id: sessionId,
    title: title,
    date: date,
    term: term,
    records: JSON.stringify(records)
  }, function(r){
    document.getElementById('btnSubmitAttendance').disabled = false;
    if(r.success){
      closeModal('takeAttModal');
      window.location.replace('?class_id=' + CLASS_ID);
    } else {
      document.getElementById('attModalAlert').textContent = r.msg || 'Failed to save attendance.';
      document.getElementById('attModalAlert').style.display = 'block';
    }
  }, 'json').fail(function(){
    document.getElementById('btnSubmitAttendance').disabled = false;
    document.getElementById('attModalAlert').textContent = 'Network or server error while saving attendance.';
    document.getElementById('attModalAlert').style.display = 'block';
  });
}

function cycleStatus(sessionId, studentCode, btnEl) {
  var currentStatus = btnEl.getAttribute('data-status') || 'unrecorded';
  var nextStatus = 'present';
  if(currentStatus === 'present') nextStatus = 'late';
  else if(currentStatus === 'late') nextStatus = 'absent';
  else if(currentStatus === 'absent') nextStatus = 'excused';
  else if(currentStatus === 'excused') nextStatus = 'present';
  else nextStatus = 'present';

  // Disable button while saving to prevent double-clicks
  btnEl.disabled = true;

  $.post('attendance_handler.php', {
    action: 'update_student_status',
    class_id: CLASS_ID,
    session_id: sessionId,
    student_code: studentCode,
    status: nextStatus
  }, function(r){
    btnEl.disabled = false;
    if(r.success){
      // --- Update button in-place (no page reload, no scroll, no view switch) ---
      var iconMap = {
        'present':    'fa fa-check',
        'late':       'fa fa-clock-o',
        'absent':     'fa fa-times',
        'excused':    'fa fa-shield',
        'unrecorded': 'fa fa-minus'
      };
      var tipMap = {
        'present':    'Present (2 pts)',
        'late':       'Late (1 pt)',
        'absent':     'Absent (0 pts)',
        'excused':    'Excused (2 pts)',
        'unrecorded': 'Not recorded — click to mark'
      };
      var allClasses = ['present','late','absent','excused','unrecorded'];
      allClasses.forEach(function(c){ btnEl.classList.remove(c); });
      btnEl.classList.add(nextStatus);
      btnEl.setAttribute('data-status', nextStatus);
      btnEl.setAttribute('onclick', 'cycleStatus(' + sessionId + ', \'' + studentCode + '\', this)');
      btnEl.title = tipMap[nextStatus] || nextStatus;
      var iconEl = btnEl.querySelector('i');
      if(iconEl) {
        iconEl.className = iconMap[nextStatus] || 'fa fa-minus';
        if(nextStatus === 'unrecorded') iconEl.style.fontSize = '11px';
        else iconEl.style.fontSize = '';
      }

      // Flash animation on the cell
      var td = btnEl.closest('td');
      if(td) {
        td.style.transition = 'background 0.15s';
        td.style.background = '#d1fae5';
        setTimeout(function(){ td.style.background = ''; }, 380);
      }

      // Recalculate row stats in-place
      var row = btnEl.closest('tr');
      if(row) {
        var sessionCount = parseInt(row.getAttribute('data-session-count') || '0', 10);
        var allBtns = row.querySelectorAll('button.btn-att-icon');
        var p = 0, l = 0, ab = 0, ex = 0;
        allBtns.forEach(function(b){
          var s = b.getAttribute('data-status') || 'unrecorded';
          if(s === 'present') p++;
          else if(s === 'late') l++;
          else if(s === 'absent') ab++;
          else if(s === 'excused') ex++;
        });
        var earned = (p * 2.0) + (l * 1.0) + (ex * 2.0);
        var maxPts = sessionCount * 2.0;
        var pct = maxPts > 0 ? Math.round((earned / maxPts) * 1000) / 10 : 0;

        var pcEl  = row.querySelector('.st-present-cell');
        var lcEl  = row.querySelector('.st-late-cell');
        var abEl  = row.querySelector('.st-absent-cell');
        var ptEl  = row.querySelector('.st-pct-cell');
        if(pcEl) pcEl.textContent = p;
        if(lcEl) lcEl.textContent = l;
        if(abEl) abEl.textContent = ab;
        if(ptEl) {
          ptEl.textContent = pct + '%';
          ptEl.style.color = pct >= 75 ? '#166534' : '#991b1b';
        }
      }
    } else {
      alert(r.msg || 'Failed to update status');
    }
  }, 'json').fail(function(){
    btnEl.disabled = false;
    alert('Network or server error while updating status.');
  });
}

function deleteSession(sessionId) {
  if(!confirm('Are you sure you want to delete this attendance session? This will also remove its column from the Class Record.')) return;

  $.post('attendance_handler.php', {
    action: 'delete_session',
    class_id: CLASS_ID,
    session_id: sessionId
  }, function(r){
    if(r.success) window.location.replace('?class_id=' + CLASS_ID);
    else alert(r.msg || 'Failed to delete session');
  }, 'json').fail(function(){
    alert('Network or server error while deleting session.');
  });
}

function cenlearnExportCsvCellText(col) {
  var inp = col.querySelector('input.score-input');
  if (inp) {
    return inp.value !== '' ? inp.value : '';
  }
  var attBtn = col.querySelector('button.btn-att-icon');
  if (attBtn) {
    var st = (attBtn.getAttribute('data-status') || 'unrecorded').toLowerCase();
    if (st === 'unrecorded' || st === '') return '—';
    return st.charAt(0).toUpperCase() + st.slice(1);
  }
  var pill = col.querySelector('button.status-pill');
  if (pill) {
    var pst = (pill.getAttribute('data-status') || pill.innerText || '').trim().toLowerCase();
    if (pst === 'unrecorded' || pst === '' || pst === '—') return '—';
    if (pst === 'present' || pst === 'late' || pst === 'absent' || pst === 'excused') {
      return pst.charAt(0).toUpperCase() + pst.slice(1);
    }
    return pill.innerText.replace(/\n/g, ' ').trim();
  }
  var clone = col.cloneNode(true);
  if (clone.querySelectorAll) {
    clone.querySelectorAll('button,.btn-del-col,.btn-ghost-sm').forEach(function(el){ el.remove(); });
  }
  return clone.innerText.replace(/\s+/g, ' ').trim();
}

function cenlearnCsvEscape(text) {
  text = String(text == null ? '' : text);
  if (/[",\n\r]/.test(text)) {
    return '"' + text.replace(/"/g, '""') + '"';
  }
  return text;
}

function cenlearnBuildTableExportGrid(table) {
  var grid = [];
  var trs = table.querySelectorAll('tr');
  for (var rowIdx = 0; rowIdx < trs.length; rowIdx++) {
    if (!grid[rowIdx]) grid[rowIdx] = [];
    var colIdx = 0;
    var cells = trs[rowIdx].cells;
    for (var i = 0; i < cells.length; i++) {
      while (grid[rowIdx][colIdx] != null) colIdx++;
      var cell = cells[i];
      var rs = parseInt(cell.getAttribute('rowspan') || '1', 10);
      var cs = parseInt(cell.getAttribute('colspan') || '1', 10);
      if (!rs || rs < 1) rs = 1;
      if (!cs || cs < 1) cs = 1;
      var text = cenlearnExportCsvCellText(cell);
      for (var r = 0; r < rs; r++) {
        for (var c = 0; c < cs; c++) {
          var tr = rowIdx + r;
          var tc = colIdx + c;
          if (!grid[tr]) grid[tr] = [];
          if (r === 0 && c === 0) grid[tr][tc] = text;
          else if (grid[tr][tc] == null) grid[tr][tc] = '';
        }
      }
      colIdx += cs;
    }
  }
  var maxCols = 0;
  grid.forEach(function(row){ maxCols = Math.max(maxCols, row.length); });
  grid.forEach(function(row){
    for (var c = 0; c < maxCols; c++) {
      if (row[c] == null) row[c] = '';
    }
  });
  return grid;
}

function cenlearnDownloadCsvFile(filename, grid) {
  var lines = grid.map(function(row){
    return row.map(function(cell){ return cenlearnCsvEscape(cell); }).join(',');
  });
  var blob = new Blob(['\uFEFF' + lines.join('\r\n')], {type:'text/csv;charset=utf-8;'});
  var a = document.createElement('a');
  a.href = URL.createObjectURL(blob);
  a.download = filename;
  a.click();
  setTimeout(function(){ URL.revokeObjectURL(a.href); }, 500);
}

function exportAttendanceCSV() {
  var table = document.getElementById('matrixAttTable');
  if(!table) return;
  var grid = cenlearnBuildTableExportGrid(table);
  var currentTermVal = (document.getElementById('selectTermFilter') ? document.getElementById('selectTermFilter').value : '') || ACTIVE_TERM;
  cenlearnDownloadCsvFile('Attendance_Class_' + CLASS_ID + '_' + currentTermVal + '.csv', grid);
}

function openSidebar(){ document.getElementById('sidebar').classList.add('open'); document.getElementById('sidebarOverlay').classList.add('active'); }
function closeSidebar(){ document.getElementById('sidebar').classList.remove('open'); document.getElementById('sidebarOverlay').classList.remove('active'); }

// Initialize calendar on page load
$(document).ready(function(){
  renderCalendar();
});
</script>
</body>
</html>
