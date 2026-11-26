<?php
include '../includes/session.php';
include '../includes/conn.php';

if(!in_array(strtoupper($user['user_group'] ?? ''), ['TEACHER', 'ADMIN'])){
    header('Location: ' . cenlearn_base_url() . '/'); exit;
}

$tc = $conn->real_escape_string($user['user_code']);
$initials = $user['initials'] ?? 'TC';
$displayName = $user['display_name'] ?? 'Teacher';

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

// Fetch teacher's active created classes for filter and modal dropdowns (excluding Manage Subject templates)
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
    WHERE c.teacher_code = '$tc' 
      AND (c.is_archived = 0 OR c.is_archived IS NULL)
      AND (c.is_subject_only = 0 OR c.is_subject_only IS NULL)
    GROUP BY c.id
    ORDER BY CAST(NULLIF(c.year_level, '') AS UNSIGNED) DESC, c.year_level DESC, c.section ASC, c.class_name ASC
");
$classes = [];
if($classesQ) while($r = $classesQ->fetch_assoc()) $classes[] = $r;

// Fetch teacher's uploaded learning modules for AI Quiz Generator
$modulesQ = $conn->query("SELECT m.id, m.title, m.filename, m.topic, m.class_id, COALESCE(c.class_name, 'General') AS class_name FROM class_modules m LEFT JOIN classes c ON m.class_id=c.id WHERE (m.teacher_code = '$tc' OR c.teacher_code = '$tc') ORDER BY m.id DESC");
$teacherModules = [];
if($modulesQ) while($mr = $modulesQ->fetch_assoc()) $teacherModules[] = $mr;

// Filters
$classFilter  = intval($_GET['class_id'] ?? 0);
$termFilter   = trim($_GET['term'] ?? '');
$activeSyncTerm = function_exists('cenlearn_get_active_term')
    ? cenlearn_get_active_term($conn, (string)($user['user_code'] ?? ''))
    : 'midterm';
$statusFilter = isset($_GET['status']) && $_GET['status'] !== '' ? intval($_GET['status']) : -1;

$whereConds = ["(q.teacher_code = '$tc' OR c.teacher_code = '$tc')", "(c.is_archived = 0 OR c.is_archived IS NULL)"];
if($classFilter > 0)  $whereConds[] = "q.class_id = $classFilter";
if(in_array($termFilter, ['midterm','final','midterm_exam','final_exam','exam','none'])) $whereConds[] = "q.term = '$termFilter'";
if($statusFilter === 1 || $statusFilter === 0) $whereConds[] = "q.is_active = $statusFilter";

$whereSql = implode(' AND ', $whereConds);

// High-speed Single Pass Join Query (50x Faster Execution)
$quizzesQ = $conn->query("
    SELECT q.*, 
           COALESCE(c.class_name, 'Unassigned Template') AS class_name, 
           COALESCE(c.subject, 'General') AS subject, 
           COALESCE(c.section, '') AS section,
           COALESCE(c.year_level, '') AS year_level,
           COALESCE(
             (SELECT class_code FROM classes s WHERE (s.class_name = c.class_name OR s.subject = c.class_name OR s.class_name = c.subject) AND s.teacher_code = q.teacher_code AND s.is_subject_only = 1 LIMIT 1),
             c.class_code,
             c.subject
           ) AS display_code,
           COALESCE(qq.question_count, 0) AS question_count,
           COALESCE(qq.calculated_points, 0) AS calculated_points,
           COALESCE(qs.submission_count, 0) AS submission_count,
           COALESCE(qs.avg_score_pct, 0) AS avg_score_pct,
           COALESCE(qs.anti_cheat_alerts, 0) AS anti_cheat_alerts
    FROM quizzes q
    LEFT JOIN classes c ON q.class_id = c.id
    LEFT JOIN (
        SELECT quiz_id, 
               COUNT(*) AS question_count, 
               SUM(points) AS calculated_points
        FROM quiz_questions
        GROUP BY quiz_id
    ) qq ON qq.quiz_id = q.id
    LEFT JOIN (
        SELECT s.quiz_id, 
               COUNT(DISTINCT s.student_code) AS submission_count, 
               AVG(s.score / NULLIF(s.total_points,0)*100) AS avg_score_pct,
               SUM(CASE WHEN s.tab_switches > 0 OR s.fullscreen_exits > 0 THEN 1 ELSE 0 END) AS anti_cheat_alerts
        FROM quiz_submissions s
        JOIN quizzes q2 ON s.quiz_id = q2.id
        LEFT JOIN class_members cm ON cm.user_code = s.student_code AND cm.class_id = q2.class_id
        WHERE (q2.class_id IS NULL OR q2.class_id = 0 OR cm.id IS NOT NULL)
        GROUP BY s.quiz_id
    ) qs ON qs.quiz_id = q.id
    WHERE $whereSql
    ORDER BY q.id DESC
");

$rawQuizzes = [];
if($quizzesQ){
    while($row = $quizzesQ->fetch_assoc()){
        $rawQuizzes[] = $row;
    }
}

$groupedQuizzes = [];
foreach($rawQuizzes as $row){
    $titleKey = trim(strtolower($row['title']));
    if(!isset($groupedQuizzes[$titleKey])){
        $groupedQuizzes[$titleKey] = [
            'id' => $row['id'],
            'ids' => [$row['id']],
            'title' => $row['title'],
            'term' => $row['term'],
            'time_limit' => $row['time_limit'],
            'start_date' => $row['start_date'] ?? null,
            'due_date' => $row['due_date'] ?? null,
            'is_active' => $row['is_active'],
            'question_count' => intval($row['question_count']),
            'calculated_points' => intval($row['calculated_points']),
            'submission_count' => intval($row['submission_count']),
            'avg_score_pct_sum' => floatval($row['avg_score_pct']) * intval($row['submission_count']),
            'anti_cheat_alerts' => intval($row['anti_cheat_alerts']),
            'subjects' => []
        ];
    } else {
        $groupedQuizzes[$titleKey]['ids'][] = $row['id'];
        $groupedQuizzes[$titleKey]['question_count'] = max($groupedQuizzes[$titleKey]['question_count'], intval($row['question_count']));
        $groupedQuizzes[$titleKey]['calculated_points'] = max($groupedQuizzes[$titleKey]['calculated_points'], intval($row['calculated_points']));
        $groupedQuizzes[$titleKey]['submission_count'] += intval($row['submission_count']);
        $groupedQuizzes[$titleKey]['avg_score_pct_sum'] += floatval($row['avg_score_pct']) * intval($row['submission_count']);
        $groupedQuizzes[$titleKey]['anti_cheat_alerts'] += intval($row['anti_cheat_alerts']);
        if($row['is_active'] == 1) $groupedQuizzes[$titleKey]['is_active'] = 1;
        if(empty($groupedQuizzes[$titleKey]['start_date']) && !empty($row['start_date'])) $groupedQuizzes[$titleKey]['start_date'] = $row['start_date'];
        if(empty($groupedQuizzes[$titleKey]['due_date']) && !empty($row['due_date'])) $groupedQuizzes[$titleKey]['due_date'] = $row['due_date'];
    }

    $cid = intval($row['class_id'] ?? 0);
    if($cid > 0){
        $dispCode = trim($row['display_code'] ?? '');
        if(empty($dispCode) || $dispCode === $row['class_name']) {
            $dispCode = trim($row['subject'] ?? '');
        }
        $cName = trim($row['class_name'] ?? '');
        
        $subKey = $dispCode . '___' . $cName . '___' . $cid;
        if(!isset($groupedQuizzes[$titleKey]['subjects'][$subKey])){
            $groupedQuizzes[$titleKey]['subjects'][$subKey] = [
                'quiz_id' => intval($row['id']),
                'class_id' => $cid,
                'code' => $dispCode,
                'name' => $cName,
                'year_level' => trim($row['year_level'] ?? ''),
                'section' => trim($row['section'] ?? '')
            ];
        }
    }
}

$quizzes = [];
$totalQuizzes = count($groupedQuizzes);
$activeQuizzes = 0;
$totalSubmissions = 0;
$sumAvgPct = 0;
$quizzesWithSubmissions = 0;

foreach($groupedQuizzes as $gq){
    $subCount = $gq['submission_count'];
    $avgPct = $subCount > 0 ? round($gq['avg_score_pct_sum'] / $subCount, 1) : null;
    $gq['avg_score_pct'] = $avgPct;
    $gq['all_ids'] = implode(',', $gq['ids']);
    $quizzes[] = $gq;

    if($gq['is_active'] == 1) $activeQuizzes++;
    $totalSubmissions += $subCount;
    if($subCount > 0 && $avgPct !== null){
        $sumAvgPct += $avgPct;
        $quizzesWithSubmissions++;
    }
}

$overallAvgPct = $quizzesWithSubmissions > 0 ? round($sumAvgPct / $quizzesWithSubmissions, 1) : 0;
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
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="dist/css/cenlearn-teacher-ui.css?v=2.8">
  <style>
    *, *::before, *::after { box-sizing: border-box; }
    html, body { margin: 0; padding: 0; overflow-x: hidden; }
    body { font-family: 'Inter', sans-serif; background: #f0f4f8; color: #1e293b; }

    /* Erase dark screen / backdrop for teachers questions key answer & answers review */
    #submissionsModal ~ .modal-backdrop,
    #studentAnswersModal ~ .modal-backdrop,
    body.no-dark-backdrop .modal-backdrop {
      display: none !important;
      opacity: 0 !important;
      visibility: hidden !important;
      background: transparent !important;
      pointer-events: none !important;
    }
    #submissionsModal.in,
    #studentAnswersModal.in {
      background: transparent !important;
    }

    /* ── Sidebar Styling ── */
    /* ── Sidebar Styling ── */
    .td-sidebar { position: fixed; top: 0; left: 0; width: 240px; height: 100vh; background: linear-gradient(180deg, #0c1a2e 0%, #0f2d4a 55%, #0f5f80 100%); display: flex; flex-direction: column; z-index: 200; transition: transform .25s cubic-bezier(.4,0,.2,1); transform: translateX(-240px); }
    .td-sidebar.open { transform: translateX(0); }
    @media(min-width: 901px) { .td-sidebar { transform: translateX(0); } }
    .sb-brand { padding: 18px 18px 14px; border-bottom: 1px solid rgba(255,255,255,.08); }
    .sb-logo { width: 34px; height: 34px; border-radius: 8px; background: linear-gradient(135deg, #1792bb, #0f5f80); display: inline-flex; align-items: center; justify-content: center; margin-bottom: 6px; box-shadow: 0 3px 10px rgba(23,146,187,.35); }
    .sb-logo i { color: #fff; font-size: 15px; }
    .sb-brand h2 { color: #fff; font-size: 16px; font-weight: 800; margin: 0; }
    .sb-brand h2 span { color: #38bdf8; }
    .sb-brand p { color: rgba(255,255,255,.35); font-size: 9.5px; margin: 2px 0 0; }
    .sb-nav { flex: 1; padding: 10px 0; overflow-y: auto; }
    .sb-section { padding: 8px 18px 4px; font-size: 9px; font-weight: 700; color: rgba(255,255,255,.25); letter-spacing: 1.4px; text-transform: uppercase; }
    .sb-nav ul { list-style: none; margin: 0; padding: 0; }
    .sb-nav li a { display: flex; align-items: center; gap: 10px; padding: 9px 18px; color: rgba(255,255,255,.6); text-decoration: none; font-size: 12.5px; font-weight: 500; transition: all .18s; border-left: 3px solid transparent; }
    .sb-nav li a:hover, .sb-nav li.active a { color: #fff; background: rgba(255,255,255,.07); border-left-color: #38bdf8; }
    .sb-footer { padding: 12px 18px; border-top: 1px solid rgba(255,255,255,.08); background: rgba(0,0,0,.15); }
    .sb-user { display: flex; align-items: center; gap: 10px; margin-bottom: 8px; }
    .sb-av { width: 32px; height: 32px; border-radius: 50%; background: #38bdf8; color: #0c1a2e; font-weight: 700; display: flex; align-items: center; justify-content: center; font-size: 12px; }
    .sb-meta strong { display: block; color: #fff; font-size: 11.5px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 140px; }
    .sb-meta span { color: rgba(255,255,255,.4); font-size: 9.5px; }
    .sb-out { display: block; width: 100%; text-align: center; padding: 6px; border-radius: 6px; background: rgba(239,68,68,.15); color: #fca5a5; font-size: 11px; text-decoration: none; font-weight: 600; border: 1px solid rgba(239,68,68,.3); }
    .sb-out:hover { background: #ef4444; color: #fff; text-decoration: none; }

    /* ── Main Layout ── */
    .td-main { margin-left: 0; min-height: 100vh; display: flex; flex-direction: column; transition: margin-left 0s; }
    @media(min-width: 901px) { .td-main { margin-left: 240px; } }

    .td-topbar { height: auto; min-height: 52px; background: #fff; border-bottom: 1px solid #e2e8f0; display: flex; align-items: center; justify-content: space-between; padding: 8px 18px; position: sticky; top: 0; z-index: 100; box-shadow: 0 1px 3px rgba(0,0,0,.03); flex-wrap: wrap; gap: 8px; }
    .td-topbar-title h3 { margin: 0; font-size: 15px; font-weight: 700; color: #0f172a; }
    .td-topbar-title p { margin: 0; font-size: 11px; color: #64748b; }
    .cl-hamburger { background: none; border: none; font-size: 18px; color: #334155; cursor: pointer; display: none; }
    @media(max-width: 900px) { .cl-hamburger { display: inline-block; } }

    .td-content { padding: 18px 20px 40px; flex: 1; }

    /* ── Header Banner ── */
    .qz-banner { background: linear-gradient(135deg, #0c1a2e 0%, #0f4c75 50%, #1792bb 100%); border-radius: 14px; padding: 18px 22px; color: #fff; margin-bottom: 18px; box-shadow: 0 6px 20px -5px rgba(15,76,117,.25); position: relative; overflow: hidden; display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px; }
    .qz-banner::before { content: ''; position: absolute; top: -50%; right: -10%; width: 250px; height: 250px; background: radial-gradient(circle, rgba(255,255,255,.1) 0%, transparent 70%); border-radius: 50%; pointer-events: none; }
    .qz-banner-info h2 { font-size: 18px; font-weight: 800; margin: 0 0 4px; display: flex; align-items: center; gap: 8px; }
    .qz-banner-info p { margin: 0; color: rgba(255,255,255,.78); font-size: 12px; max-width: 500px; line-height: 1.45; }

    .btn-create-quiz { background: #38bdf8; color: #0c1a2e; border: none; padding: 8px 16px; border-radius: 9px; font-weight: 700; font-size: 12px; display: inline-flex; align-items: center; gap: 6px; cursor: pointer; transition: all .18s cubic-bezier(.4,0,.2,1); box-shadow: 0 3px 12px rgba(56,189,248,.35); min-height: 34px; }
    .btn-create-quiz:hover { background: #7dd3fc; transform: translateY(-1px); box-shadow: 0 5px 16px rgba(56,189,248,.45); }

    /* ── Stat Cards ── */
    .qz-stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 12px; margin-bottom: 18px; }
    .qz-stat-card { background: #fff; border-radius: 12px; padding: 12px 16px; border: 1px solid #e2e8f0; box-shadow: 0 1px 3px rgba(0,0,0,.02); display: flex; align-items: center; gap: 12px; transition: transform .18s, box-shadow .18s; }
    .qz-stat-card:hover { transform: translateY(-1px); box-shadow: 0 4px 12px rgba(0,0,0,.05); }
    .stat-icon { width: 38px; height: 38px; border-radius: 10px; display: flex; align-items: center; justify-content: center; font-size: 16px; flex-shrink: 0; }
    .stat-purple { background: #f3e8ff; color: #9333ea; }
    .stat-green { background: #dcfce7; color: #16a34a; }
    .stat-blue { background: #e0f2fe; color: #0284c7; }
    .stat-amber { background: #fef3c7; color: #d97706; }
    .stat-meta strong { display: block; font-size: 18px; font-weight: 800; color: #0f172a; line-height: 1.1; }
    .stat-meta span { font-size: 10px; font-weight: 600; color: #64748b; text-transform: uppercase; letter-spacing: .5px; }

    /* ── Filters & Search ── */
    .qz-controls { background: #fff; border-radius: 12px; padding: 10px 14px; border: 1px solid #e2e8f0; margin-bottom: 18px; display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px; box-shadow: 0 1px 3px rgba(0,0,0,.02); }
    .qz-filter-group { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
    .qz-select { padding: 6px 10px; border: 1.5px solid #cbd5e1; border-radius: 7px; font-size: 11.5px; font-family: 'Inter', sans-serif; background: #f8fafc; color: #334155; outline: none; transition: border-color .18s; }
    .qz-select:focus { border-color: #0284c7; background: #fff; }
    .qz-search-box { position: relative; min-width: 200px; }
    .qz-search-box i { position: absolute; left: 10px; top: 50%; transform: translateY(-50%); color: #94a3b8; font-size: 12px; }
    .qz-search-input { width: 100%; padding: 6px 10px 6px 30px; border: 1.5px solid #cbd5e1; border-radius: 7px; font-size: 11.5px; font-family: 'Inter', sans-serif; background: #f8fafc; outline: none; transition: border-color .18s; }
    .qz-search-input:focus { border-color: #0284c7; background: #fff; }

    /* ── Horizontal Quiz Row Cards matching classes design ── */
    .qz-list { display: flex; flex-direction: column; gap: 8px; }
    .quiz-row-card {
      background: #ffffff;
      border: 1px solid #e2e8f0;
      border-radius: 10px;
      padding: 10px 14px;
      display: flex;
      align-items: center;
      justify-content: space-between;
      box-shadow: 0 2px 6px rgba(0, 0, 0, 0.02);
      transition: all 0.18s cubic-bezier(0.4, 0, 0.2, 1);
    }
    .quiz-row-card:hover {
      transform: translateY(-1px);
      box-shadow: 0 6px 16px rgba(0, 0, 0, 0.05);
      border-color: #cbd5e1;
    }
    .qrc-left {
      display: flex;
      align-items: center;
      gap: 10px;
      flex-wrap: wrap;
      min-width: 0;
      flex: 1;
    }
    .qrc-icon {
      width: 34px;
      height: 34px;
      border-radius: 8px;
      background: linear-gradient(135deg, #1792bb, #0f5f80);
      display: flex;
      align-items: center;
      justify-content: center;
      color: #ffffff;
      font-size: 15px;
      flex-shrink: 0;
      box-shadow: 0 2px 6px rgba(23, 146, 187, 0.25);
    }
    .qrc-info {
      display: flex;
      align-items: center;
      gap: 8px;
      flex-wrap: wrap;
    }
    .qrc-title {
      font-size: 14px;
      font-weight: 700;
      color: #0f172a;
      margin: 0;
      letter-spacing: -0.2px;
    }
    .qz-class-badge {
      font-size: 10px;
      font-weight: 700;
      color: #0284c7;
      background: #e0f2fe;
      padding: 2px 7px;
      border-radius: 5px;
      border: 1px solid #bae6fd;
      display: inline-flex;
      align-items: center;
      gap: 4px;
    }
    .badge-code-green {
      font-size: 10px;
      font-weight: 800;
      color: #059669;
      background: #d1fae5;
      padding: 2px 7px;
      border-radius: 5px;
      border: 1px solid #a7f3d0;
      display: inline-flex;
      align-items: center;
      gap: 4px;
      text-transform: uppercase;
    }
    .qz-term-badge { font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: .5px; padding: 2px 7px; border-radius: 5px; }
    .qz-term-midterm { background: #fef3c7; color: #b45309; border: 1px solid #fde68a; }
    .qz-term-final { background: #fae8ff; color: #86198f; border: 1px solid #f5d0fe; }
    .qz-term-midterm_exam, .qz-term-final_exam, .qz-term-exam { background: #faf5ff; color: #6b21a8; border: 1.5px solid #d8b4fe; font-weight: 800; }
    .qz-term-none { background: #f1f5f9; color: #475569; border: 1px solid #e2e8f0; }

    .qrc-meta {
      font-size: 11px;
      color: #64748b;
      font-weight: 500;
      display: flex;
      align-items: center;
      gap: 6px;
      flex-wrap: wrap;
    }
    .qz-pill {
      display: inline-flex;
      align-items: center;
      gap: 4px;
      padding: 3px 9px;
      border-radius: 6px;
      font-size: 11px;
      font-weight: 500;
      background: #f8fafc;
      border: 1px solid #e2e8f0;
      color: #475569;
      transition: all 0.15s;
    }
    .qz-pill-sub {
      background: #eff6ff;
      color: #1d4ed8;
      border: 1px solid #bfdbfe;
      cursor: pointer;
      font-weight: 700;
    }
    .qz-pill-sub:hover {
      background: #dbeafe !important;
      transform: translateY(-1px);
    }
    .qz-pill-alert {
      background: #fef2f2;
      color: #dc2626;
      border: 1px solid #fecaca;
      cursor: pointer;
      font-weight: 700;
    }
    .qz-pill-alert:hover {
      background: #fee2e2 !important;
      transform: translateY(-1px);
    }
    .qrc-right {
      display: flex;
      align-items: center;
      gap: 12px;
    }

    .qz-status-toggle { display: flex; align-items: center; gap: 8px; font-size: 12px; font-weight: 600; cursor: pointer; user-select: none; }
    .qz-switch { position: relative; display: inline-block; width: 36px; height: 20px; }
    .qz-switch input { opacity: 0; width: 0; height: 0; }
    .qz-slider { position: absolute; cursor: pointer; top: 0; left: 0; right: 0; bottom: 0; background-color: #cbd5e1; transition: .3s; border-radius: 20px; }
    .qz-slider:before { position: absolute; content: ""; height: 14px; width: 14px; left: 3px; bottom: 3px; background-color: white; transition: .3s; border-radius: 50%; }
    input:checked + .qz-slider { background-color: #10b981; }
    input:checked + .qz-slider:before { transform: translateX(16px); }

    .qz-actions { display: flex; align-items: center; gap: 6px; }
    .qz-act-btn { width: 30px; height: 30px; border-radius: 7px; border: 1.5px solid #cbd5e1; background: #fff; color: #475569; display: inline-flex; align-items: center; justify-content: center; font-size: 13px; cursor: pointer; transition: all .15s; text-decoration: none; }
    .qz-act-btn:hover { background: #0284c7; color: #fff; border-color: #0284c7; }
    .qz-act-btn.btn-danger:hover { background: #ef4444; color: #fff; border-color: #ef4444; }

    @media (max-width: 768px) {
      .quiz-row-card {
        flex-direction: column !important;
        align-items: flex-start !important;
        padding: 12px 14px !important;
        gap: 12px !important;
      }
      .qrc-left {
        width: 100% !important;
        gap: 10px !important;
      }
      .qrc-info {
        width: 100% !important;
      }
      .qrc-title {
        font-size: 13.5px !important;
        word-break: break-word !important;
      }
      .qrc-right {
        width: 100% !important;
        justify-content: space-between !important;
        padding-top: 10px !important;
        border-top: 1px solid #f1f5f9 !important;
        flex-wrap: wrap !important;
        gap: 8px !important;
      }
      .qz-actions {
        margin-left: auto !important;
      }
    }

    /* Empty state */
    .qz-empty { text-align: center; padding: 60px 20px; background: #fff; border-radius: 16px; border: 1.5px dashed #cbd5e1; grid-column: 1 / -1; }
    .qz-empty i { font-size: 48px; color: #cbd5e1; margin-bottom: 14px; }
    .qz-empty h4 { font-size: 16px; font-weight: 700; color: #334155; margin: 0 0 6px; }
    .qz-empty p { font-size: 13px; color: #64748b; margin: 0 0 16px; }

    /* ── Modal Customizations ── */
    .modal-content { border-radius: 16px; border: none; box-shadow: 0 20px 40px rgba(0,0,0,.15); overflow: hidden; }
    .modal-header { background: linear-gradient(135deg, #0c1a2e, #0f4c75); color: #fff; border: none; padding: 18px 24px; }
    .modal-header .modal-title { font-weight: 700; font-size: 16px; display: flex; align-items: center; gap: 8px; }
    .modal-header .close { color: #fff; opacity: .8; text-shadow: none; font-size: 22px; }
    .modal-body { padding: 24px; }

    .q-item-box { background: #f8fafc; border: 1.5px solid #e2e8f0; border-radius: 12px; padding: 16px; margin-bottom: 14px; position: relative; }
    .q-item-header { display: flex; align-items: center; justify-content: space-between; margin-bottom: 12px; }
    .q-item-header strong { font-size: 13px; color: #0284c7; }

    .badge-alert { background: #fef2f2; color: #dc2626; border: 1px solid #fecaca; font-size: 10px; font-weight: 700; padding: 2px 6px; border-radius: 4px; }

    /* ── Create New Quiz Responsive & Resizable Modal Styles (Reference UI) ── */
    #createQuizModal .modal-dialog { max-width: 100vw; width: 100vw; height: 100vh; margin: 0; padding: 0; }
    .cq-modal-content { border-radius: 0; border: none; background: #f8fafc; box-shadow: none; overflow: hidden; font-family: 'Inter', sans-serif; height: 100vh; display: flex; flex-direction: column; }
    .cq-modal-header { padding: 8px 18px; display: flex; align-items: center; justify-content: space-between; border-bottom: 1px solid #e2e8f0; background: #ffffff; flex-shrink: 0; z-index: 11; flex-wrap: wrap; gap: 8px; }
    .cq-header-title { display: flex; align-items: center; gap: 8px; }
    .cq-title-icon { width: 28px; height: 28px; border-radius: 50%; background: #0e8a5f; color: #ffffff; display: inline-flex; align-items: center; justify-content: center; font-size: 12.5px; font-weight: 700; box-shadow: none; flex-shrink: 0; }
    .cq-header-title h2 { font-size: 14.5px; font-weight: 800; color: #0f172a; margin: 0; }
    .cq-fs-toggle-btn { background: #ffffff; border: 1px solid #e2e8f0; font-size: 11.5px; color: #0f172a; cursor: pointer; padding: 4px 10px; border-radius: 6px; font-weight: 600; display: inline-flex; align-items: center; justify-content: center; gap: 5px; height: 28px; transition: all .15s; white-space: nowrap; }
    .cq-fs-toggle-btn:hover { background: #f8fafc; color: #0f172a; }
    .cq-close-btn { background: none; border: none; font-size: 20px; color: #64748b; cursor: pointer; padding: 0 4px; line-height: 1; transition: opacity .15s; display: inline-flex; align-items: center; justify-content: center; }
    .cq-close-btn:hover { opacity: 0.6; color: #0f172a; }

    /* Windowed Mode Override */
    #createQuizModal .modal-dialog.cq-modal-windowed { max-width: 1240px; width: 94%; height: auto; margin: 20px auto; }
    #createQuizModal .modal-dialog.cq-modal-windowed .cq-modal-content { height: 90vh; max-height: 900px; border-radius: 20px; border: 1px solid #e2e8f0; box-shadow: 0 25px 60px rgba(0,0,0,0.18); }

    /* Top Config Card Compact (Small Resize) */
    .cq-config-strip { background: #ffffff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 10px 18px; margin: 12px 20px 0; flex-shrink: 0; box-shadow: none; }
    .cq-config-grid { display: grid; grid-template-columns: 2fr 1.6fr 1fr 1.1fr; gap: 12px; align-items: end; }
    @media(max-width: 900px) { .cq-config-grid { grid-template-columns: 1fr 1fr; } }
    @media(max-width: 600px) { .cq-config-grid { grid-template-columns: 1fr; } }

    .cq-label { font-size: 11px; font-weight: 700; color: #0f172a; margin-bottom: 4px; display: flex; align-items: center; gap: 5px; }
    .cq-input-icon-wrapper { position: relative; width: 100%; }
    .cq-input-icon { position: absolute; left: 10px; top: 50%; transform: translateY(-50%); color: #0e8a5f; font-size: 12px; pointer-events: none; }
    .cq-input-field { width: 100%; padding: 6px 10px; border: 1px solid #e2e8f0; border-radius: 8px; font-size: 12px; background: #ffffff; color: #0f172a; outline: none; transition: all .2s; font-family: 'Inter', sans-serif; }
    .cq-input-field.has-icon { padding-left: 30px; }
    .cq-input-field:focus { border-color: #0e8a5f; background: #ffffff; box-shadow: 0 0 0 2px rgba(14, 138, 95, 0.2); }
    .cq-input-field::placeholder { color: #888888; }

    .cq-modal-body { padding: 14px 20px 16px; background: #ffffff; flex: 1; min-height: 0; overflow: hidden; display: flex; flex-direction: column; }
    .cq-main-row { display: flex; flex-wrap: nowrap; gap: 16px; flex: 1; min-height: 0; height: 100%; overflow: hidden; transition: all .3s ease; }
    .cq-main-row.cq-row-swapped { flex-direction: row-reverse; }
    .cq-left-pane { flex: 1 1 50%; width: 50%; min-width: 0; height: 100%; max-height: 100%; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 16px 18px; box-shadow: none; display: flex; flex-direction: column; overflow-y: auto; overflow-x: hidden; box-sizing: border-box; }
    .cq-right-pane { flex: 1 1 50%; width: 50%; min-width: 0; height: 100%; max-height: 100%; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 16px 18px; box-shadow: none; display: flex; flex-direction: column; overflow: hidden; box-sizing: border-box; }

    @media(max-width: 991px) {
      .cq-modal-body { overflow-y: auto; height: auto; }
      .cq-main-row { flex-direction: column; flex-wrap: wrap; height: auto; overflow: visible; }
      .cq-main-row.cq-row-swapped { flex-direction: column-reverse; }
      .cq-left-pane, .cq-right-pane { width: 100%; max-width: 100%; flex: 1 1 100%; height: auto; max-height: none; overflow: visible; }
      .cq-cards-list { max-height: 520px; overflow-y: auto; }
      .cq-modal-body { padding: 14px; }
      .cq-config-strip { margin: 12px 12px 0; padding: 12px 14px; }
    }
    @media(max-width: 600px) {
      .cq-modal-header { padding: 8px 12px; gap: 6px; }
      .cq-header-title { gap: 6px; }
      .cq-title-icon { width: 28px; height: 28px; font-size: 13px; flex-shrink: 0; }
      .cq-header-title h2 { font-size: 13.5px; white-space: nowrap; }
      .cq-fs-toggle-btn { padding: 4px 8px; font-size: 10px; gap: 3px; border-radius: 6px; }
      .cq-close-btn { font-size: 20px; padding: 0 2px; }
      .cq-config-strip { margin: 8px 8px 0; padding: 8px 10px; }
      .cq-config-grid { gap: 6px; }
      .cq-label { font-size: 10px; margin-bottom: 2px; }
      .cq-input-field { padding: 5px 8px; font-size: 11.5px; }
      .cq-modal-footer { padding: 8px 12px; gap: 8px; }
      .cq-btn-cancel { padding: 6px 14px; font-size: 11.5px; height: 32px; border-radius: 8px; white-space: nowrap; }
      .cq-btn-create { padding: 6px 14px; font-size: 11.5px; height: 32px; border-radius: 8px; white-space: nowrap; }
    }

    .cq-tabs { display: flex; gap: 8px; border-bottom: 1px solid #e2e8f0; padding-bottom: 8px; margin-bottom: 10px; flex-wrap: wrap; }
    .cq-tab-btn { padding: 6px 14px; border-radius: 6px; font-size: 12px; font-weight: 700; border: 1px solid #e2e8f0; background: #ffffff; color: #0f172a; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; transition: all .15s; }
    .cq-tab-btn i { color: inherit; }
    .cq-tab-btn:hover { background: #f8fafc; color: #0f172a; }
    .cq-tab-btn.active { background: #0e8a5f !important; color: #ffffff !important; border-color: #0b7350 !important; }
    .cq-tab-btn.active i { color: #ffffff !important; }

    .cq-shortcuts-section { margin-bottom: 10px; }
    .cq-shortcuts-title { font-size: 10px; font-weight: 800; color: #0f172a; text-transform: uppercase; letter-spacing: 0.8px; margin-bottom: 6px; display: block; }
    .cq-shortcuts-pills { display: flex; gap: 5px; flex-wrap: wrap; }
    .cq-pill { padding: 4px 10px; border-radius: 6px; font-size: 11px; font-weight: 700; border: 1px solid #e2e8f0; background: #ffffff; color: #0f172a; cursor: pointer; display: inline-flex; align-items: center; gap: 4px; transition: transform .15s, opacity .15s; white-space: nowrap; }
    .cq-pill:hover { background: #f8fafc; }

    .pill-mc { background: #ffffff; color: #0f172a; border: 1px solid #e2e8f0; }
    .pill-tf { background: #ffffff; color: #0f172a; border: 1px solid #e2e8f0; }
    .pill-id { background: #ffffff; color: #0f172a; border: 1px solid #e2e8f0; }
    .pill-enum { background: #ffffff; color: #0f172a; border: 1px solid #e2e8f0; }
    .pill-mtf { background: #ffffff; color: #0f172a; border: 1px solid #e2e8f0; }
    .pill-essay { background: #ffffff; color: #0f172a; border: 1px solid #e2e8f0; }

    #cqTabContentPaste { display: flex; flex-direction: column; flex: 1; min-height: 0; }
    .cq-editor-label { font-size: 12px; font-weight: 700; color: #0f172a; margin-bottom: 6px; display: flex; align-items: center; gap: 6px; }
    .cq-editor-container { border: 1px solid #e2e8f0; border-radius: 8px; background: #ffffff; overflow: hidden; margin-bottom: 10px; box-shadow: none; flex: 1; display: flex; flex-direction: column; min-height: 280px; transition: border-color .2s; }
    .cq-editor-container:focus-within { border-color: #0e8a5f; box-shadow: 0 0 0 2px rgba(14, 138, 95, 0.2); }
    
    /* Resizable Spacious Editor Body */
    .cq-editor-body { display: flex; min-height: 220px; position: relative; flex: 1; overflow: hidden; }
    .cq-code-area { flex: 1; padding: 12px 14px; border: none; outline: none; font-family: 'Consolas', 'Monaco', monospace; font-size: 13px; line-height: 1.6; background: #ffffff; color: #0f172a; resize: none; height: 100%; width: 100%; white-space: pre-wrap; word-wrap: break-word; word-break: break-word; overflow-x: hidden; overflow-y: auto; box-sizing: border-box; }
    .cq-code-area::placeholder { color: #888888; }
    .cq-editor-footer { padding: 6px 12px; background: #ffffff; border-top: 1px solid #e2e8f0; display: flex; align-items: center; justify-content: space-between; font-size: 11px; color: #64748b; font-weight: 600; flex-shrink: 0; }

    .cq-info-box { background: #ffffff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 8px 12px; margin-bottom: 10px; display: flex; align-items: center; justify-content: space-between; gap: 8px; flex-wrap: wrap; flex-shrink: 0; }
    .cq-info-text { font-size: 11px; font-weight: 500; color: #0f172a; display: flex; align-items: center; gap: 5px; }
    .cq-btn-guide { padding: 4px 10px; border-radius: 6px; font-size: 11px; font-weight: 700; background: #ffffff; color: #0f172a; border: 1px solid #e2e8f0; cursor: pointer; transition: all .15s; }
    .cq-btn-guide:hover { background: #f8fafc; }

    .cq-left-actions { display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap; flex-shrink: 0; margin-top: auto; padding-top: 6px; }
    .cq-btn-clear { padding: 8px 16px; border-radius: 8px; font-size: 12.5px; font-weight: 600; background: #ffffff; color: #0f172a; border: 1px solid #e2e8f0; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; transition: all .15s; }
    .cq-btn-clear:hover { background: #f8fafc; }
    .cq-btn-parse { padding: 9px 20px; border-radius: 8px; font-size: 13px; font-weight: 700; background: #0e8a5f; color: #ffffff; border: 1px solid #0b7350; cursor: pointer; display: inline-flex; align-items: center; gap: 8px; box-shadow: none; transition: all .15s; }
    .cq-btn-parse:hover { background: #0b7350; }

    .cq-preview-header { display: flex; align-items: center; justify-content: space-between; padding-bottom: 10px; border-bottom: 1px solid #e2e8f0; margin-bottom: 12px; flex-shrink: 0; }
    .cq-preview-title { font-size: 14.5px; font-weight: 700; color: #0f172a; display: flex; align-items: center; gap: 8px; }
    .cq-detected-badge { background: #0e8a5f; color: #ffffff; font-size: 11px; font-weight: 700; padding: 4px 12px; border-radius: 99px; border: 1px solid #0b7350; }
    .cq-cards-list { flex: 1; min-height: 0; overflow-y: auto; overflow-x: hidden; padding-right: 6px; }

    /* Empty Preview State */
    .cq-empty-preview { text-align: center; padding: 60px 20px; display: flex; flex-direction: column; align-items: center; justify-content: center; height: 100%; min-height: 280px; }
    .cq-empty-icon { width: 64px; height: 64px; border-radius: 16px; background: #ffffff; border: 1px solid #e2e8f0; color: #0e8a5f; display: inline-flex; align-items: center; justify-content: center; font-size: 30px; margin-bottom: 16px; }
    .cq-empty-title { font-size: 16px; font-weight: 700; color: #0f172a; margin: 0 0 6px; }
    .cq-empty-desc { font-size: 13px; color: #64748b; margin: 0; max-width: 340px; line-height: 1.5; }

    .cq-q-card { background: #ffffff; border-radius: 8px; border: 1px solid #e2e8f0; border-left: 5px solid #0e8a5f; padding: 14px 16px; margin-bottom: 12px; box-shadow: none; position: relative; transition: transform .15s; }
    .cq-q-card:hover { transform: translateY(-1px); }
    .cq-q-header { display: flex; align-items: flex-start; gap: 10px; margin-bottom: 8px; }
    .cq-q-badge { width: 24px; height: 24px; border-radius: 50%; background: #0e8a5f; color: #ffffff; font-size: 11px; font-weight: 800; display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0; }
    .cq-q-text { font-weight: 700; font-size: 13px; color: #0f172a; flex: 1; line-height: 1.4; }
    .cq-type-tag { font-size: 10px; font-weight: 800; padding: 2px 7px; border-radius: 4px; text-transform: uppercase; background: #0f172a; color: #ffffff; }

    .cq-ans-box { background: #ffffff; border: 1px solid #0e8a5f; border-radius: 6px; padding: 8px 12px; margin-top: 8px; }
    .cq-ans-label { font-size: 9px; font-weight: 800; color: #0e8a5f; text-transform: uppercase; letter-spacing: .5px; margin-bottom: 2px; }
    .cq-ans-val { font-size: 13px; font-weight: 700; color: #0e8a5f; display: flex; align-items: center; gap: 6px; }

    .cq-q-foot { display: flex; align-items: center; justify-content: space-between; gap: 10px; margin-top: 10px; padding-top: 8px; border-top: 1px dashed #e2e8f0; font-size: 12px; flex-wrap: wrap; }
    .cq-meta-input { display: inline-flex; align-items: center; gap: 6px; color: #0f172a; font-size: 11px; font-weight: 600; }
    .cq-input-sm { padding: 3px 7px; border-radius: 4px; border: 1px solid #e2e8f0; font-size: 12px; background: #ffffff; color: #0f172a; }

    .cq-preview-banner { background: #ffffff; border: 1px solid #0e8a5f; border-radius: 8px; padding: 10px 14px; margin-top: 12px; font-size: 12px; font-weight: 600; color: #0e8a5f; display: flex; align-items: center; gap: 8px; flex-shrink: 0; }

    .cq-modal-footer { padding: 8px 18px; background: #ffffff; border-top: 1px solid #e2e8f0; display: flex; align-items: center; justify-content: flex-end; gap: 8px; flex-shrink: 0; position: sticky; bottom: 0; z-index: 10; box-shadow: none; flex-wrap: wrap; }
    .cq-btn-cancel { padding: 5px 14px; border-radius: 7px; font-size: 11.5px; font-weight: 600; background: #ffffff; color: #0f172a; border: 1px solid #e2e8f0; cursor: pointer; transition: all .15s; white-space: nowrap; height: 30px; display: inline-flex; align-items: center; justify-content: center; }
    .cq-btn-cancel:hover { background: #f8fafc; color: #0f172a; }
    .cq-btn-create { padding: 5px 16px; border-radius: 7px; font-size: 11.5px; font-weight: 700; background: #0e8a5f; color: #ffffff; border: 1px solid #0b7350; cursor: pointer; display: inline-flex; align-items: center; justify-content: center; gap: 5px; box-shadow: none; transition: all .15s; white-space: nowrap; height: 30px; }
    .cq-btn-create:hover { background: #0b7350; color: #ffffff; transform: translateY(-1px); }

    /* Formal Target Class Picker Table Styling (Matching Attendance Selector Modal) */
    .cp-formal-table { width: 100%; border-collapse: collapse; text-align: left; font-size: 12.5px; }
    .cp-formal-table th {
      padding: 11px 14px;
      font-weight: 700;
      font-size: 10.5px;
      text-transform: uppercase;
      letter-spacing: .5px;
      color: #475569;
      background: #f8fafc;
      border-bottom: 1.5px solid #e2e8f0;
    }
    .cp-formal-table td {
      padding: 10px 14px;
      border-bottom: 1px solid #f1f5f9;
      vertical-align: middle;
      font-size: 12px;
    }
    .cp-row {
      transition: background .15s ease;
      cursor: pointer;
    }
    .cp-row:hover:not(.is-assigned) {
      background: #f8fafc !important;
    }
    .cp-row.selected {
      background: #f0fdf4 !important;
    }
    .cp-row.is-assigned {
      opacity: 0.55;
      background: #f8fafc !important;
      cursor: not-allowed;
    }
    .cp-subject-icon {
      width: 32px;
      height: 32px;
      border-radius: 8px;
      background: #f1f5f9;
      color: #475569;
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 13px;
      flex-shrink: 0;
      transition: all .15s;
    }
    .cp-row.selected .cp-subject-icon {
      background: linear-gradient(135deg, #10b981, #059669);
      color: #fff;
    }
    .btn-select-cp {
      display: inline-flex;
      align-items: center;
      gap: 4px;
      padding: 5px 12px;
      height: 28px;
      background: #10b981;
      color: #fff;
      border: none;
      border-radius: 6px;
      font-size: 11.5px;
      font-weight: 700;
      font-family: 'Inter', sans-serif;
      cursor: pointer;
      transition: background .15s;
      white-space: nowrap;
    }
    .btn-select-cp:hover {
      background: #059669;
    }
    .badge-assigned {
      display: inline-flex;
      align-items: center;
      gap: 4px;
      padding: 5px 12px;
      background: #f1f5f9;
      color: #64748b;
      border: 1px solid #e2e8f0;
      border-radius: 6px;
      font-size: 11.5px;
      font-weight: 700;
      white-space: nowrap;
    }
    .badge-selected {
      display: inline-flex;
      align-items: center;
      gap: 4px;
      padding: 5px 12px;
      background: #ecfdf5;
      color: #059669;
      border: 1px solid #a7f3d0;
      border-radius: 6px;
      font-size: 11.5px;
      font-weight: 700;
      white-space: nowrap;
    }
    .st-count-badge {
      display: inline-flex;
      align-items: center;
      gap: 4px;
      padding: 2px 8px;
      background: #f8fafc;
      border: 1px solid #e2e8f0;
      border-radius: 12px;
      font-size: 11px;
      font-weight: 600;
      color: #64748b;
    }
    body.tch-ui #createQuizModal.modal { z-index: 100010 !important; }
    body.tch-ui #createQuizModal .modal-dialog { pointer-events: auto; position: relative; z-index: 1; }
    body.tch-ui #copyQuizModal.modal { z-index: 100020 !important; }
    body.tch-ui #copyQuizModal.modal.in .modal-dialog { transform: none !important; }
    body.tch-ui #copyQuizModal .modal-dialog,
    body.tch-ui #copyQuizModal .modal-content,
    body.tch-ui #copyQuizModal .cp-row,
    body.tch-ui #copyQuizModal .btn-select-cp { pointer-events: auto; position: relative; z-index: 1; }
    body.tch-ui #questionGuideModal.modal { z-index: 100030 !important; }
    body.tch-ui #questionGuideModal.modal.in .modal-dialog { transform: none !important; }
    body.tch-ui #questionGuideModal .modal-dialog,
    body.tch-ui #questionGuideModal .modal-content { pointer-events: auto; position: relative; z-index: 1; }
    body.tch-ui #cqQbModal.modal { z-index: 100040 !important; }
    body.tch-ui #cqQbModal.modal.in .modal-dialog { transform: none !important; }
    body.tch-ui #cqQbModal .modal-dialog,
    body.tch-ui #cqQbModal .modal-content { pointer-events: auto; position: relative; z-index: 1; }
    body.tch-ui #assignedClassesModal.modal { z-index: 100020 !important; }
    body.tch-ui #assignedClassesModal.modal.in .modal-dialog { transform: none !important; }
    body.tch-ui #assignedClassesModal .modal-dialog,
    body.tch-ui #assignedClassesModal .modal-content { pointer-events: auto; position: relative; z-index: 1; }
  </style>
</head>
<body class="tch-ui">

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
      <li class="active"><a href="quizzes"><i class="fa fa-question-circle"></i> Quizzes</a></li>
      <li><a href="question_bank"><i class="fa fa-cubes"></i> Question Bank</a></li>
      <li><a href="assignments"><i class="fa fa-database"></i> Assignments</a></li>
      <li><a href="attendance"><i class="fa fa-calendar-check-o"></i> Attendance</a></li>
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
      <button class="cl-hamburger" onclick="toggleSidebar()"><i class="fa fa-bars"></i></button>
      <div class="td-topbar-title">
        <h3>Quiz Management Dashboard</h3>
        <p><?php echo date('l, F j, Y'); ?></p>
      </div>
    </div>
    <div style="display:flex;align-items:center;gap:8px;">
      <button class="btn-create-quiz" onclick="openCreateQuizModal()" style="background:linear-gradient(135deg,#8b5cf6,#6d28d9);color:#fff;border:none;"><i class="fa fa-plus-circle"></i> Create New Quiz</button>
    </div>
  </header>

  <div class="td-content">

    <!-- Overview Stat Cards -->
    <div class="qz-stats-grid">
      <div class="qz-stat-card">
        <div class="stat-icon stat-purple"><i class="fa fa-list-alt"></i></div>
        <div class="stat-meta">
          <strong><?php echo $totalQuizzes; ?></strong>
          <span>Total Quizzes</span>
        </div>
      </div>
      <div class="qz-stat-card">
        <div class="stat-icon stat-green"><i class="fa fa-check-circle"></i></div>
        <div class="stat-meta">
          <strong><?php echo $activeQuizzes; ?></strong>
          <span>Active Quizzes</span>
        </div>
      </div>
      <div class="qz-stat-card">
        <div class="stat-icon stat-blue"><i class="fa fa-paper-plane-o"></i></div>
        <div class="stat-meta">
          <strong><?php echo $totalSubmissions; ?></strong>
          <span>Submissions</span>
        </div>
      </div>
      <div class="qz-stat-card">
        <div class="stat-icon stat-amber"><i class="fa fa-pie-chart"></i></div>
        <div class="stat-meta">
          <strong><?php echo $overallAvgPct; ?>%</strong>
          <span>Class Avg Score</span>
        </div>
      </div>
    </div>

    <!-- Controls / Filters -->
    <div class="qz-controls">
      <div class="qz-filter-group">
        <select class="qz-select" onchange="applyFilters()" id="filterClass">
          <option value="0">All Classes</option>
          <?php 
          $filterClassesByYear = [];
          foreach($classes as $c) {
            $yr = trim($c['year_level'] ?? '');
            $yKey = ($yr !== '' && $yr !== '0') ? $yr : 'Other';
            $filterClassesByYear[$yKey][] = $c;
          }
          foreach($filterClassesByYear as $yKey => $cList):
            $grpTitle = is_numeric($yKey) ? ($yKey . ($yKey == 1 ? 'st' : ($yKey == 2 ? 'nd' : ($yKey == 3 ? 'rd' : 'th'))) . ' Year Classes') : 'Other Classes';
          ?>
            <optgroup label="<?php echo htmlspecialchars($grpTitle); ?>">
              <?php foreach($cList as $c): 
                $cName = trim($c['class_name'] ?? '');
                $course = trim($c['program_code'] ?? '');
                $yr = trim($c['year_level'] ?? '');
                $sec = trim($c['section'] ?? '');
                
                $parts = [];
                if ($course !== '') $parts[] = $course;
                if ($yr !== '' && $yr !== '0') $parts[] = 'Year ' . $yr;
                if ($sec !== '') $parts[] = 'Sec ' . $sec;
                
                $detailStr = implode(' - ', $parts);
                $displayLabel = $detailStr !== '' ? ($cName . ' (' . $detailStr . ')') : $cName;
              ?>
                <option value="<?php echo $c['id']; ?>" <?php echo $c['id'] === $classFilter ? 'selected' : ''; ?>>
                  <?php echo htmlspecialchars($displayLabel); ?>
                </option>
              <?php endforeach; ?>
            </optgroup>
          <?php endforeach; ?>
        </select>

        <select class="qz-select" onchange="applyFilters()" id="filterTerm">
          <option value="">All Terms</option>
          <option value="midterm" <?php echo $termFilter === 'midterm' ? 'selected' : ''; ?>>Midterm</option>
          <option value="final" <?php echo $termFilter === 'final' ? 'selected' : ''; ?>>Final</option>
          <option value="midterm_exam" <?php echo $termFilter === 'midterm_exam' ? 'selected' : ''; ?>>Midterm Exam</option>
          <option value="final_exam" <?php echo $termFilter === 'final_exam' ? 'selected' : ''; ?>>Final Exam</option>
          <option value="none" <?php echo $termFilter === 'none' ? 'selected' : ''; ?>>Practice</option>
        </select>

        <select class="qz-select" onchange="applyFilters()" id="filterStatus">
          <option value="-1">All Status</option>
          <option value="1" <?php echo $statusFilter === 1 ? 'selected' : ''; ?>>Active</option>
          <option value="0" <?php echo $statusFilter === 0 ? 'selected' : ''; ?>>Draft / Inactive</option>
        </select>
      </div>

      <div class="qz-search-box">
        <i class="fa fa-search"></i>
        <input type="text" class="qz-search-input" id="searchQuiz" placeholder="Search quiz title..." onkeyup="filterBySearch()">
      </div>
    </div>

    <!-- Quizzes Row List -->
    <div class="qz-list" id="quizzesGrid">
      <?php if(empty($quizzes)): ?>
        <div class="qz-empty">
          <i class="fa fa-folder-open-o"></i>
          <h4>No Quizzes Found</h4>
          <p>You haven't created any quizzes for the selected filters yet.</p>
          <button class="btn-create-quiz" onclick="openCreateQuizModal()" style="background:linear-gradient(135deg,#8b5cf6,#6d28d9);color:#fff;border:none;"><i class="fa fa-plus-circle"></i> Create New Quiz</button>
        </div>
      <?php else: ?>
        <?php foreach($quizzes as $q):
          $avgPct = $q['avg_score_pct'] !== null ? round(floatval($q['avg_score_pct']), 1).'%' : 'N/A';
          $termClass = 'qz-term-'.$q['term'];
          $allIds = $q['all_ids'];
        ?>
          <div class="quiz-row-card" data-title="<?php echo htmlspecialchars(strtolower($q['title'])); ?>">
            <div class="qrc-left">
              <div class="qrc-info">
                <h5 class="qrc-title"><?php echo htmlspecialchars($q['title']); ?></h5>
                <?php 
                  $classCount = count($q['subjects']);
                  $subjectsJson = htmlspecialchars(json_encode(array_values($q['subjects'])), ENT_QUOTES, 'UTF-8');
                  if($classCount > 1):
                ?>
                  <span class="qz-class-badge" style="cursor:pointer;" onclick="viewAssignedClasses('<?php echo addslashes($q['title']); ?>', <?php echo $subjectsJson; ?>)" title="Click to view all assigned classes">
                    <i class="fa fa-users"></i> <strong><?php echo $classCount; ?></strong> Classes Assigned <i class="fa fa-chevron-down" style="font-size:9px;margin-left:3px;"></i>
                  </span>
                <?php elseif($classCount === 1): 
                  $firstSub = reset($q['subjects']);
                  $sCode = trim($firstSub['code'] ?? '');
                  $sName = trim($firstSub['name'] ?? '');
                  $sLabel = (!empty($sCode) && strtolower($sCode) !== 'general' && strtolower($sCode) !== strtolower($sName))
                    ? '<strong>' . htmlspecialchars($sCode) . '</strong> : ' . htmlspecialchars($sName)
                    : htmlspecialchars($sName);
                ?>
                  <span class="qz-class-badge" style="cursor:pointer;" onclick="viewAssignedClasses('<?php echo addslashes($q['title']); ?>', <?php echo $subjectsJson; ?>)" title="Click to view class details">
                    <i class="fa fa-graduation-cap"></i> <?php echo $sLabel; ?>
                  </span>
                <?php else: ?>
                  <span class="qz-class-badge" style="background:#f1f5f9;color:#64748b;border-color:#e2e8f0;">
                    <i class="fa fa-file-text-o"></i> Unassigned Template
                  </span>
                <?php endif; ?>
                <span class="qz-term-badge <?php echo $termClass; ?>"><?php echo strtoupper(str_replace('_', ' ', $q['term'])); ?></span>
                <div class="qrc-meta">
                  <span class="qz-pill" title="Number of Questions"><i class="fa fa-question-circle" style="color:#6366f1;"></i> <strong><?php echo $q['question_count']; ?></strong> Questions</span>
                  <span class="qz-pill" title="Total Points"><i class="fa fa-trophy" style="color:#f59e0b;"></i> <strong><?php echo $q['calculated_points']; ?></strong> Pts</span>
                  <span class="qz-pill" title="Time Limit"><i class="fa fa-clock-o" style="color:#64748b;"></i> <strong><?php echo $q['time_limit'] ? $q['time_limit'].'m' : 'No limit'; ?></strong></span>
                </div>
              </div>
            </div>

            <div class="qrc-right">
              <label class="qz-status-toggle" title="Toggle Publish Status" style="margin:0;">
                <span class="qz-switch">
                  <input type="checkbox" <?php echo $q['is_active'] == 1 ? 'checked' : ''; ?> onchange="toggleActive('<?php echo $allIds; ?>', this.checked)">
                  <span class="qz-slider"></span>
                </span>
                <span style="font-size:11px;color:<?php echo $q['is_active']==1?'#10b981':'#64748b'; ?>;"><?php echo $q['is_active']==1?'Active':'Draft'; ?></span>
              </label>

              <div class="qz-actions">
                <button class="qz-act-btn" title="View Questions & Answer Key" onclick="viewSubmissions('<?php echo $allIds; ?>')">
                  <i class="fa fa-eye"></i>
                </button>
                <?php
                  $assignedClassIds = array_values(array_unique(array_filter(array_column($q['subjects'], 'class_id'))));
                  $assignedIdsJson = htmlspecialchars(json_encode($assignedClassIds), ENT_QUOTES, 'UTF-8');
                ?>
                <button class="qz-act-btn" title="Add Class / Assign to Class" onclick="openCopyModal(<?php echo $q['id']; ?>, '<?php echo addslashes($q['title']); ?>', '<?php echo !empty($q['start_date']) ? date('Y-m-d\TH:i', strtotime($q['start_date'])) : ''; ?>', '<?php echo !empty($q['due_date']) ? date('Y-m-d\TH:i', strtotime($q['due_date'])) : ''; ?>', <?php echo $assignedIdsJson; ?>)">
                  <i class="fa fa-plus-circle" style="color:#10b981;"></i>
                </button>
                <button class="qz-act-btn btn-danger" title="Delete Quiz" onclick="deleteQuiz('<?php echo $allIds; ?>')">
                  <i class="fa fa-trash-o"></i>
                </button>
              </div>
            </div>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>
  </div>
</div>



<!-- ── Assigned Classes Dashboard Modal ── -->
<div class="modal fade" id="assignedClassesModal" tabindex="-1" role="dialog" style="z-index: 1060;">
  <div class="modal-dialog" role="document" style="max-width:560px;">
    <div class="modal-content" style="border-radius:14px;overflow:hidden;box-shadow:0 10px 25px rgba(0,0,0,0.15);">
      <div class="modal-header" style="background:linear-gradient(135deg,#0284c7,#0369a1);color:#fff;padding:16px 20px;">
        <h5 class="modal-title" id="acModalTitle" style="font-weight:700;display:flex;align-items:center;gap:8px;margin:0;font-size:15px;">
          <i class="fa fa-users"></i> Assigned Classes Dashboard
        </h5>
        <button type="button" class="close" data-dismiss="modal" style="color:#fff;opacity:.9;margin-top:-2px;">&times;</button>
      </div>
      <div class="modal-body" id="acModalBody" style="padding:20px;background:#f8fafc;">
        <!-- Filled dynamically -->
      </div>
      <div class="modal-footer" style="background:#fff;border-top:1px solid #e2e8f0;padding:12px 20px;">
        <button type="button" class="btn btn-default" data-dismiss="modal" style="border-radius:8px;font-weight:600;">Close</button>
      </div>
    </div>
  </div>
</div>

<!-- ── View Quiz Questions & Answer Key / Submissions Modal ── -->
<div class="modal fade" id="submissionsModal" tabindex="-1" role="dialog" data-backdrop="false">
  <div class="modal-dialog modal-lg" role="document" style="max-width:920px;">
    <div class="modal-content" style="border-radius:16px;overflow:hidden;box-shadow:0 25px 50px -12px rgba(0,0,0,0.25), 0 0 0 1px rgba(0,0,0,0.08);">
      <div class="modal-header" style="background:linear-gradient(135deg,#0f2d4a,#1e3a5f);color:#fff;padding:16px 22px;display:flex;align-items:center;justify-content:space-between;">
        <h5 class="modal-title" id="subModalTitle" style="font-weight:700;display:flex;align-items:center;gap:8px;margin:0;font-size:15px;"><i class="fa fa-list-alt" style="color:#60a5fa;"></i> Quiz Questions & Answer Key</h5>
        <button type="button" class="close" data-dismiss="modal" style="color:#fff;opacity:.9;background:none;border:none;font-size:20px;">&times;</button>
      </div>

      <div class="modal-body" style="padding:20px 22px;background:#f8fafc;max-height:calc(85vh - 120px);overflow-y:auto;">
        <!-- Tab 1: Questions & Answer Key View -->
        <div id="tabQuestionsView">
          <div id="quizQuestionsStats" style="margin-bottom:16px;"></div>
          <div id="quizQuestionsContainer" style="display:flex;flex-direction:column;gap:12px;"></div>
        </div>
      </div>

      <div class="modal-footer" style="background:#fff;border-top:1px solid #e2e8f0;padding:12px 20px;">
        <button type="button" class="btn btn-default" data-dismiss="modal" style="border-radius:8px;font-weight:600;">Close</button>
      </div>
    </div>
  </div>
</div>

<!-- ── Detailed Student Answers Review Modal ── -->
<div class="modal fade" id="studentAnswersModal" tabindex="-1" role="dialog" data-backdrop="false">
  <div class="modal-dialog" role="document" style="max-width:96%;width:1200px;margin:20px auto;">
    <div class="modal-content" style="border-radius:16px;overflow:hidden;box-shadow:0 20px 40px rgba(0,0,0,0.18);display:flex;flex-direction:column;max-height:calc(96vh - 40px);">
      <div class="modal-header" style="background:linear-gradient(135deg,#4f46e5,#4338ca);color:#fff;padding:16px 24px;display:flex;align-items:center;justify-content:space-between;flex-shrink:0;">
        <h5 class="modal-title" id="saModalTitle" style="font-weight:700;display:flex;align-items:center;gap:8px;margin:0;font-size:16px;">
          <i class="fa fa-list-alt" style="color:#a5b4fc;"></i> Student Quiz Answers Review
        </h5>
        <button type="button" class="close" data-dismiss="modal" style="color:#fff;opacity:.9;background:none;border:none;font-size:22px;line-height:1;">&times;</button>
      </div>
      <div class="modal-body" style="padding:24px 28px;background:#f8fafc;flex:1;min-height:0;overflow-y:auto;">
        <!-- Student & Quiz Info Header Bar -->
        <div id="saStudentHeader" style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:14px 18px;margin-bottom:18px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;box-shadow:0 1px 3px rgba(0,0,0,0.03);">
          <!-- Filled dynamically -->
        </div>
        
        <!-- Question-by-Question List -->
        <div id="saQuestionsList" style="display:flex;flex-direction:column;gap:14px;">
          <!-- Filled dynamically -->
        </div>
      </div>
      <div class="modal-footer" style="background:#fff;border-top:1px solid #e2e8f0;padding:14px 24px;display:flex;justify-content:space-between;align-items:center;flex-shrink:0;">
        <button type="button" class="btn btn-default" onclick="$('#studentAnswersModal').modal('hide'); $('#submissionsModal').modal('show');" style="border-radius:8px;font-weight:600;padding:8px 18px;"><i class="fa fa-arrow-left"></i> Back to Submissions</button>
        <button type="button" class="btn btn-default" data-dismiss="modal" style="border-radius:8px;font-weight:600;padding:8px 20px;">Close</button>
      </div>
    </div>
  </div>
</div>

<!-- ── Copy / Add Class Modal ── -->
<div class="modal fade" id="copyQuizModal" tabindex="-1" role="dialog" style="z-index: 1060;">
  <div class="modal-dialog modal-lg" role="document" style="max-width:820px;width:min(820px,95vw);">
    <div class="modal-content" style="border-radius:14px;overflow:hidden;box-shadow:0 15px 35px rgba(0,0,0,0.18);">
      <div class="modal-header" style="background:#fff;border-bottom:1px solid #e2e8f0;padding:16px 20px;display:flex;align-items:center;justify-content:space-between;">
        <div>
          <h5 class="modal-title" id="copyQuizModalTitle" style="font-weight:800;color:#0f172a;display:flex;align-items:center;gap:8px;margin:0;font-size:16px;">
            <i class="fa fa-th-list" style="color:#10b981;"></i> Select Target Class to Assign
          </h5>
          <p style="margin:3px 0 0;font-size:12px;color:#64748b;">Choose an eligible class from your assigned subjects to assign or copy this quiz.</p>
        </div>
        <button type="button" class="close" data-dismiss="modal" style="font-size:22px;color:#94a3b8;opacity:1;outline:none;border:none;background:none;line-height:1;">&times;</button>
      </div>

      <div class="modal-body" style="padding:16px 20px;background:#ffffff;">
        <input type="hidden" id="copySourceId">
        <input type="hidden" id="copyTargetClassId" value="">

        <!-- Quick Search & Year Level Filter Chips -->
        <div style="display:flex;align-items:center;gap:10px;margin-bottom:12px;flex-wrap:wrap;">
          <div style="position:relative;flex:1;min-width:220px;">
            <i class="fa fa-search" style="position:absolute;left:14px;top:12px;color:#94a3b8;font-size:13px;"></i>
            <input type="text" id="copyTargetClassSearch" onkeyup="filterCopyTargetClasses()" placeholder="Quick search by subject, code, program, or year & section..." style="width:100%;height:38px;padding:0 14px 0 36px;border:1.5px solid #cbd5e1;border-radius:8px;font-size:12.5px;font-family:'Inter',sans-serif;outline:none;transition:border-color .15s;background:#fff;">
          </div>
          <div class="target-year-chips" style="display:inline-flex;align-items:center;gap:6px;overflow-x:auto;">
            <button type="button" class="btn-target-yr active" data-yfilter="all" onclick="selectCopyTargetYear('all', this)" style="padding:6px 12px;border-radius:20px;border:1px solid #0f172a;background:#0f172a;color:#fff;font-size:11.5px;font-weight:700;cursor:pointer;transition:all .15s;">All Years</button>
            <button type="button" class="btn-target-yr" data-yfilter="4" onclick="selectCopyTargetYear('4', this)" style="padding:6px 12px;border-radius:20px;border:1px solid #cbd5e1;background:#f8fafc;color:#334155;font-size:11.5px;font-weight:700;cursor:pointer;transition:all .15s;">4th Year</button>
            <button type="button" class="btn-target-yr" data-yfilter="3" onclick="selectCopyTargetYear('3', this)" style="padding:6px 12px;border-radius:20px;border:1px solid #cbd5e1;background:#f8fafc;color:#334155;font-size:11.5px;font-weight:700;cursor:pointer;transition:all .15s;">3rd Year</button>
            <button type="button" class="btn-target-yr" data-yfilter="2" onclick="selectCopyTargetYear('2', this)" style="padding:6px 12px;border-radius:20px;border:1px solid #cbd5e1;background:#f8fafc;color:#334155;font-size:11.5px;font-weight:700;cursor:pointer;transition:all .15s;">2nd Year</button>
            <button type="button" class="btn-target-yr" data-yfilter="1" onclick="selectCopyTargetYear('1', this)" style="padding:6px 12px;border-radius:20px;border:1px solid #cbd5e1;background:#f8fafc;color:#334155;font-size:11.5px;font-weight:700;cursor:pointer;transition:all .15s;">1st Year</button>
          </div>
        </div>

        <!-- Formal Class List Table (Grouped by Year Level: 4th Year -> 1st Year) -->
        <div style="border:1px solid #e2e8f0;border-radius:10px;overflow:hidden;max-height:340px;overflow-y:auto;background:#fff;box-shadow:0 1px 3px rgba(0,0,0,.02);">
          <table class="cp-formal-table" style="width:100%;border-collapse:collapse;text-align:left;">
            <thead>
              <tr style="background:#f8fafc;border-bottom:1.5px solid #e2e8f0;color:#475569;font-weight:700;font-size:10.5px;text-transform:uppercase;letter-spacing:.5px;">
                <th style="padding:11px 16px;">Subject / Class Name</th>
                <th style="padding:11px 14px;">Subject Code</th>
                <th style="padding:11px 14px;">Program</th>
                <th style="padding:11px 14px;">Year &amp; Section</th>
                <th style="padding:11px 14px;text-align:center;">Students</th>
                <th style="padding:11px 16px;text-align:right;">Action</th>
              </tr>
            </thead>
            <tbody id="copyTargetClassTableBody">
              <?php 
              $lastYearGroup = null;
              foreach($classes as $c): 
                $cId = (int)$c['id'];
                $cName = trim($c['class_name'] ?? '');
                $cSubjCode = cenlearn_get_exact_subject_code($c);
                $cProg = trim($c['program_code'] ?? '—');
                $cYr = trim($c['year_level'] ?? '');
                $cSec = trim($c['section'] ?? '');
                $yrSecStr = ($cYr !== '' ? ('Year ' . $cYr) : '') . ($cSec !== '' ? (' - Sec ' . $cSec) : '');
                if(empty($yrSecStr)) $yrSecStr = '—';
                $stCount = intval($c['student_count'] ?? 0);
                $yGroupKey = ($cYr !== '' && $cYr !== '0') ? $cYr : 'Other';

                if ($lastYearGroup !== $yGroupKey):
                  $lastYearGroup = $yGroupKey;
                  $isNum = is_numeric($yGroupKey);
                  $yTitle = $isNum ? ($yGroupKey . ($yGroupKey == 1 ? 'st' : ($yGroupKey == 2 ? 'nd' : ($yGroupKey == 3 ? 'rd' : 'th'))) . ' Year Classes') : 'Other Classes';
                  $yBadgeBg = $yGroupKey == '4' ? '#e0e7ff;color:#4338ca' : ($yGroupKey == '3' ? '#e0f2fe;color:#0369a1' : ($yGroupKey == '2' ? '#dcfce7;color:#15803d' : ($yGroupKey == '1' ? '#fef3c7;color:#b45309' : '#f1f5f9;color:#475569')));
              ?>
                <tr class="cp-year-header-row" data-year-group="<?php echo htmlspecialchars($yGroupKey); ?>" style="background:#f8fafc;border-top:1.5px solid #e2e8f0;border-bottom:1px solid #e2e8f0;">
                  <td colspan="6" style="padding:8px 16px;">
                    <div style="display:flex;align-items:center;justify-content:space-between;">
                      <span style="display:inline-flex;align-items:center;gap:8px;">
                        <span style="font-size:10.5px;font-weight:800;padding:2px 8px;border-radius:6px;background:<?php echo $yBadgeBg; ?>;text-transform:uppercase;letter-spacing:.3px;">
                          <?php echo htmlspecialchars($isNum ? ('Year ' . $yGroupKey) : 'General'); ?>
                        </span>
                        <strong style="font-size:12px;color:#0f172a;"><?php echo htmlspecialchars($yTitle); ?></strong>
                      </span>
                      <span class="cp-group-cnt" style="font-size:11px;color:#64748b;font-weight:600;"></span>
                    </div>
                  </td>
                </tr>
              <?php endif; ?>
                <tr class="cp-row" id="tcc_opt_<?php echo $cId; ?>" data-cid="<?php echo $cId; ?>" data-year="<?php echo htmlspecialchars($yGroupKey); ?>" data-search="<?php echo htmlspecialchars(strtolower($cName . ' ' . $cSubjCode . ' ' . $cProg . ' ' . $yrSecStr)); ?>" style="border-bottom:1px solid #f1f5f9;" onclick="selectCopyTargetClass(<?php echo $cId; ?>, '<?php echo addslashes($cName . (!empty($yrSecStr) && $yrSecStr !== '—' ? ' ('.$yrSecStr.')' : '')); ?>')">
                  <td style="padding:10px 16px;font-weight:700;color:#0f172a;">
                    <div style="display:flex;align-items:center;gap:10px;">
                      <div class="cp-subject-icon">
                        <i class="fa fa-book"></i>
                      </div>
                      <span><?php echo htmlspecialchars($cName); ?></span>
                    </div>
                  </td>
                  <td style="padding:10px 14px;">
                    <span style="display:inline-block;padding:3px 8px;border-radius:6px;background:#f8fafc;color:#1e293b;font-weight:700;font-size:11px;border:1px solid #cbd5e1;font-family:ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,monospace;">
                      <?php echo htmlspecialchars($cSubjCode); ?>
                    </span>
                  </td>
                  <td style="padding:10px 14px;color:#1d4ed8;font-weight:600;">
                    <?php echo htmlspecialchars($cProg); ?>
                  </td>
                  <td style="padding:10px 14px;color:#475569;font-weight:500;">
                    <?php echo htmlspecialchars($yrSecStr); ?>
                  </td>
                  <td style="padding:10px 14px;text-align:center;">
                    <span class="st-count-badge">
                      <i class="fa fa-user" style="font-size:10px;"></i> <?php echo $stCount; ?>
                    </span>
                  </td>
                  <td style="padding:10px 16px;text-align:right;">
                    <span class="badge-assigned" id="tcc_badge_<?php echo $cId; ?>" style="display:none;"><i class="fa fa-check"></i> Added</span>
                    <span class="badge-selected" id="tcc_selected_<?php echo $cId; ?>" style="display:none;"><i class="fa fa-check-circle"></i> Active</span>
                    <button type="button" class="btn-select-cp" id="tcc_btn_<?php echo $cId; ?>" onclick="event.stopPropagation(); selectCopyTargetClass(<?php echo $cId; ?>, '<?php echo addslashes($cName . (!empty($yrSecStr) && $yrSecStr !== '—' ? ' ('.$yrSecStr.')' : '')); ?>')">
                      Select <i class="fa fa-arrow-right" style="font-size:10px;margin-left:3px;"></i>
                    </button>
                  </td>
                </tr>
              <?php endforeach; ?>
              <tr id="copyTargetClassNoResults" style="display:none;">
                <td colspan="6" style="text-align:center;padding:28px 16px;color:#94a3b8;font-size:12px;">
                  <i class="fa fa-search" style="font-size:20px;display:block;margin-bottom:6px;opacity:.5;"></i>
                  No matching classes found.
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <div id="copySelectedClassSummary" style="display:none;margin-top:12px;padding:8px 14px;background:#ecfdf5;border:1px solid #a7f3d0;border-radius:8px;font-size:12px;color:#065f46;font-weight:700;"></div>

        <!-- Optional Schedule Controls -->
        <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:12px 16px;margin-top:12px;">
          <div class="row">
            <div class="col-xs-12 col-sm-6" style="margin-bottom:6px;">
              <label style="font-size:11.5px;font-weight:700;color:#1e293b;display:flex;align-items:center;gap:5px;margin-bottom:4px;">
                <i class="fa fa-clock-o text-success"></i> Time to Start (Optional)
              </label>
              <input type="datetime-local" class="form-control" id="copyStartDate" style="border-radius:7px;font-size:12px;height:34px;background:#fff;">
              <small class="text-muted" style="font-size:10px;display:block;margin-top:2px;">Available to students on or after this time.</small>
            </div>
            <div class="col-xs-12 col-sm-6" style="margin-bottom:6px;">
              <label style="font-size:11.5px;font-weight:700;color:#1e293b;display:flex;align-items:center;gap:5px;margin-bottom:4px;">
                <i class="fa fa-hourglass-end text-danger"></i> Time to End / Expire (Optional)
              </label>
              <input type="datetime-local" class="form-control" id="copyDueDate" style="border-radius:7px;font-size:12px;height:34px;background:#fff;">
              <small class="text-muted" style="font-size:10px;display:block;margin-top:2px;">Quiz closes and expires after this time.</small>
            </div>
          </div>
        </div>

        <div id="copyAlert" style="display:none;margin-top:10px;font-size:12px;padding:8px 12px;border-radius:8px;"></div>
      </div>
      <div class="modal-footer" style="background:#f8fafc;border-top:1px solid #e2e8f0;padding:12px 20px;display:flex;align-items:center;justify-content:space-between;">
        <button type="button" class="btn btn-default" data-dismiss="modal" style="border-radius:7px;font-weight:600;">Close</button>
        <button type="button" class="btn btn-success" id="btnSubmitCopy" onclick="submitCopyQuiz()" style="border-radius:7px;font-weight:700;background:linear-gradient(135deg,#10b981,#059669);border:none;box-shadow:0 3px 10px rgba(16,185,129,.25);padding:7px 18px;"><i class="fa fa-plus-circle"></i> Add Class to Quiz</button>
      </div>
    </div>
  </div>
</div>

<!-- ── AI Relevance & Predictive Analytics Modal ── -->
<div class="modal fade" id="aiRelevanceModal" tabindex="-1" role="dialog">
  <div class="modal-dialog modal-lg" role="document">
    <div class="modal-content">
      <div class="modal-header" style="background:linear-gradient(135deg,#0c1a2e,#0f4c75);color:#fff;">
        <h5 class="modal-title"><i class="fa fa-magic"></i> AI Quiz Relevance & Predictive Analytics</h5>
        <button type="button" class="close" data-dismiss="modal" style="color:#fff;">&times;</button>
      </div>
      <div class="modal-body" id="aiRelevanceBody">
        <div class="text-center py-4"><i class="fa fa-spinner fa-spin fa-2x text-info"></i><p class="mt-2 text-muted">Analyzing quiz against uploaded learning materials...</p></div>
      </div>
      <div class="modal-footer" id="aiRelevanceFooter">
        <button type="button" class="btn btn-default" data-dismiss="modal">Close</button>
      </div>
    </div>
  </div>
</div>

<!-- ── Create New Quiz Fullscreen Modal ── -->
<div class="modal" id="createQuizModal" tabindex="-1" role="dialog">
  <div class="modal-dialog" role="document">
    <div class="cq-modal-content">
      <div class="cq-modal-header">
        <div class="cq-header-title">
          <div class="cq-title-icon"><i class="fa fa-question"></i></div>
          <h2>Create New Quiz</h2>
        </div>
        <div style="display:flex;align-items:center;gap:8px;">
          <button type="button" class="cq-close-btn" data-dismiss="modal">&times;</button>
        </div>
      </div>

      <!-- Compact Responsive Config Strip -->
      <div style="background: #ffffff; border-bottom: 1px solid #e2e8f0; padding: 10px 18px 8px;">
        <div style="display: grid; grid-template-columns: 1.6fr 0.7fr; gap: 10px 14px; align-items: end;">
          <div>
            <label style="font-size: 11px; font-weight: 700; color: #0f172a; margin-bottom: 3px; display: block; white-space: nowrap;">Quiz Title <span class="text-danger">*</span></label>
            <input type="text" class="form-control" id="cqQuizTitle" placeholder="e.g. Chapter 1 Quiz" style="height: 32px; font-size: 12px; border-radius: 6px; border: 1px solid #e2e8f0; padding: 4px 10px; background:#ffffff; color:#0f172a;" required>
          </div>
          <div>
            <label style="font-size: 11px; font-weight: 700; color: #0f172a; margin-bottom: 3px; display: block; white-space: nowrap;"><i class="fa fa-clock-o" style="color:#0e8a5f;"></i> Time Limit (min)</label>
            <input type="number" class="form-control" id="cqQuizTimeLimit" placeholder="0" min="0" style="height: 32px; font-size: 12px; border-radius: 6px; border: 1px solid #e2e8f0; padding: 4px 10px; background:#ffffff; color:#0f172a;">
          </div>
          <div style="display:none;">
            <label style="font-size: 11px; font-weight: 700; color: #0f172a; margin-bottom: 3px; display: block; white-space: nowrap;"><i class="fa fa-graduation-cap" style="color:#0e8a5f;"></i> Term</label>
            <select class="form-control" id="cqQuizTerm" style="height: 32px; font-size: 11.5px; border-radius: 6px; border: 1px solid #e2e8f0; padding: 4px 8px; color: #0f172a; background:#ffffff;">
              <option value="midterm" <?php echo $activeSyncTerm === 'midterm' ? 'selected' : ''; ?>>Midterm</option>
              <option value="final" <?php echo $activeSyncTerm === 'final' ? 'selected' : ''; ?>>Final</option>
              <option value="midterm_exam">Midterm Exam</option>
              <option value="final_exam">Final Exam</option>
              <option value="none">Practice</option>
            </select>
          </div>
        </div>
        <input type="hidden" id="cqQuizClass" value="0">
        <input type="hidden" id="cqQuizModule" value="0">

        <!-- Shuffle Controls Row (Clean & Responsive) -->
        <div style="margin-top: 8px; padding-top: 6px; border-top: 1px solid #e2e8f0; display: flex; align-items: center; justify-content: flex-start; flex-wrap: wrap; gap: 10px 14px; font-size: 11px;">
          <span style="font-weight: 700; color: #0f172a; display: inline-flex; align-items: center; gap: 5px;">
            <i class="fa fa-random" style="color:#0e8a5f;"></i> Presentation Shuffle:
          </span>
          <label style="display: inline-flex; align-items: center; gap: 4px; cursor: pointer; margin: 0; font-weight: 600; color: #0f172a; user-select: none;">
            <input type="checkbox" id="cqShuffleQuestions" checked style="accent-color: #0e8a5f; cursor: pointer; margin: 0;"> Questions
          </label>
          <label style="display: inline-flex; align-items: center; gap: 4px; cursor: pointer; margin: 0; font-weight: 600; color: #0f172a; user-select: none;">
            <input type="checkbox" id="cqShuffleAnswers" checked style="accent-color: #0e8a5f; cursor: pointer; margin: 0;"> Choices
          </label>
          <label style="display: inline-flex; align-items: center; gap: 4px; cursor: pointer; margin: 0; font-weight: 600; color: #0f172a; user-select: none;">
            <input type="checkbox" id="cqShuffleMatching" checked style="accent-color: #0e8a5f; cursor: pointer; margin: 0;"> Matching
          </label>
          <label style="display: inline-flex; align-items: center; gap: 4px; cursor: pointer; margin: 0; font-weight: 600; color: #0f172a; user-select: none;">
            <input type="checkbox" id="cqShuffleTF" checked style="accent-color: #0e8a5f; cursor: pointer; margin: 0;"> True/False
          </label>
          <label style="display: inline-flex; align-items: center; gap: 4px; cursor: pointer; margin: 0; font-weight: 600; color: #0f172a; user-select: none;">
            <input type="checkbox" id="cqRandomizeStudent" checked style="accent-color: #0e8a5f; cursor: pointer; margin: 0;"> Randomize for Each Student
          </label>
        </div>
      </div>

      <div class="cq-modal-body">
        <div class="row cq-main-row">
          <!-- Left Column -->
          <div class="col-lg-6 col-md-12 cq-left-pane">
            <!-- Mode Switcher Tabs -->
            <div class="cq-tabs" style="display:flex; gap:8px; border-bottom:1px solid #e2e8f0; padding-bottom:8px; margin-bottom:10px; flex-wrap:wrap;">
              <button type="button" class="cq-tab-btn active" id="cqTabBtnPaste" onclick="switchCqTab('paste')">
                <i class="fa fa-keyboard-o"></i> Manual / Paste Editor
              </button>
              <button type="button" class="cq-tab-btn" id="cqTabBtnAi" onclick="switchCqTab('ai')">
                <i class="fa fa-magic"></i> Generate Quiz
              </button>
              <button type="button" class="cq-tab-btn" id="cqTabBtnQuestionBank" onclick="openCqQuestionBankModal()">
                <i class="fa fa-cubes"></i> Question Bank
              </button>
            </div>

            <div id="cqTabContentPaste">
              <div class="cq-shortcuts-section" style="margin-bottom: 8px;">
                <span class="cq-shortcuts-title" style="font-size: 10px; font-weight: 800; color: #0f172a; letter-spacing: 0.6px; text-transform: uppercase; margin-bottom: 5px; display: flex; align-items: center; gap: 5px;">
                  <i class="fa fa-book" style="color: #0e8a5f;"></i> View Format Guide / Question Types:
                </span>
                <div class="cq-shortcuts-pills" style="display: flex; flex-wrap: wrap; gap: 5px;">
                  <button type="button" class="cq-pill pill-mc" onclick="openQuestionGuide('mc')" style="padding: 3px 8px; font-size: 11px; border-radius: 4px; height: 26px; background:#ffffff; color:#0f172a; border:1px solid #e2e8f0;">
                    <i class="fa fa-eye" style="color:#0e8a5f;"></i> Single MCQ
                  </button>
                  <button type="button" class="cq-pill" style="padding: 3px 8px; font-size: 11px; border-radius: 4px; height: 26px; background: #ffffff; color: #0f172a; border: 1px solid #e2e8f0;" onclick="openQuestionGuide('msq')">
                    <i class="fa fa-eye" style="color:#0e8a5f;"></i> Multi-Select MCQ
                  </button>
                  <button type="button" class="cq-pill pill-tf" onclick="openQuestionGuide('tf')" style="padding: 3px 8px; font-size: 11px; border-radius: 4px; height: 26px; background:#ffffff; color:#0f172a; border:1px solid #e2e8f0;">
                    <i class="fa fa-eye" style="color:#0e8a5f;"></i> True / False
                  </button>
                  <button type="button" class="cq-pill pill-mtf" onclick="openQuestionGuide('mtf')" style="padding: 3px 8px; font-size: 11px; border-radius: 4px; height: 26px; background:#ffffff; color:#0f172a; border:1px solid #e2e8f0;">
                    <i class="fa fa-eye" style="color:#0e8a5f;"></i> Modified T/F
                  </button>
                  <button type="button" class="cq-pill pill-id" onclick="openQuestionGuide('id')" style="padding: 3px 8px; font-size: 11px; border-radius: 4px; height: 26px; background:#ffffff; color:#0f172a; border:1px solid #e2e8f0;">
                    <i class="fa fa-eye" style="color:#0e8a5f;"></i> Identification
                  </button>
                  <button type="button" class="cq-pill pill-enum" onclick="openQuestionGuide('enum')" style="padding: 3px 8px; font-size: 11px; border-radius: 4px; height: 26px; background:#ffffff; color:#0f172a; border:1px solid #e2e8f0;">
                    <i class="fa fa-eye" style="color:#0e8a5f;"></i> Enumeration
                  </button>
                  <button type="button" class="cq-pill" style="padding: 3px 8px; font-size: 11px; border-radius: 4px; height: 26px; background: #ffffff; color: #0f172a; border: 1px solid #e2e8f0;" onclick="openQuestionGuide('match')">
                    <i class="fa fa-eye" style="color:#0e8a5f;"></i> Matching
                  </button>
                  <button type="button" class="cq-pill pill-essay" onclick="openQuestionGuide('essay')" style="padding: 3px 8px; font-size: 11px; border-radius: 4px; height: 26px; background:#ffffff; color:#0f172a; border:1px solid #e2e8f0;">
                    <i class="fa fa-eye" style="color:#0e8a5f;"></i> Essay (Rubric)
                  </button>
                </div>
              </div>

              <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:6px;flex-wrap:wrap;gap:6px;">
                <div class="cq-editor-label" style="margin-bottom:0; color:#0f172a;">
                  <i class="fa fa-keyboard-o" style="color:#0e8a5f;"></i> Paste your questions here <span class="text-danger">*</span>
                </div>
              </div>

              <div class="cq-editor-container" style="border:1px solid #e2e8f0; border-radius:8px; background:#ffffff;">
                <div class="cq-editor-body">
                  <textarea class="cq-code-area" id="cqPasteArea" wrap="off" placeholder="1. Which organ pumps blood throughout the human body?&#10;A. Brain&#10;B. Lungs&#10;C. Heart&#10;D. Liver&#10;Answer: C. Heart&#10;points: 2&#10;&#10;2. The Earth revolves around the Sun.&#10;True / False&#10;Answer: True&#10;points: 2&#10;&#10;3. Photosynthesis occurs in the mitochondria of plant cells.&#10;Modified True or False&#10;Answer: False (Chloroplasts)&#10;points: 2" oninput="handleCqEditorInput()"></textarea>
                </div>
                <div class="cq-editor-footer" style="background:#ffffff; border-top:1px solid #e2e8f0; color:#64748b;">
                  <span id="cqEditorLines">Lines: 1</span>
                  <span id="cqEditorChars">Characters: 0</span>
                </div>
              </div>

              <div class="cq-left-actions">
                <button type="button" class="cq-btn-clear" onclick="clearCqArea()" style="background:#ffffff; color:#0f172a; border:1px solid #e2e8f0;">
                  <i class="fa fa-trash-o"></i> Clear
                </button>
                <button type="button" class="cq-btn-parse" onclick="parseAndPreviewCq()" style="background:#0e8a5f; color:#ffffff; border:1px solid #0b7350;">
                  <i class="fa fa-magic"></i> Parse & Preview Questions
                </button>
              </div>
            </div>

            <!-- AI Generate from Module Tab -->
            <div id="cqTabContentAi" style="display:none; flex-direction:column; flex:1; min-height:0; overflow-y:auto; padding-right:4px;">
              <!-- 1. Module Selector Section -->
              <div style="background:#ffffff; border:1px solid #e2e8f0; border-radius:8px; padding:12px; margin-bottom:12px;">
                <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:8px;">
                  <span style="font-size:12px; font-weight:800; color:#0f172a; display:inline-flex; align-items:center; gap:6px;">
                    <i class="fa fa-book" style="color:#0e8a5f;"></i> Select Source Learning Module <span class="text-danger">*</span>
                  </span>
                  <span style="font-size:10.5px; color:#64748b; font-weight:600;">Grounds questions strictly in content</span>
                </div>

                <div style="margin-bottom:8px;">
                  <label style="font-size:11px; font-weight:700; color:#0f172a; margin-bottom:3px; display:block;">Learning Module <span class="text-danger">*</span></label>
                  <select class="form-control" id="cqAiSelectModule" onchange="onAiModuleSelected(this.value)" style="height:34px; font-size:12px; border-radius:6px; border:1px solid #e2e8f0; padding:3px 10px; font-weight:600; color:#0f172a; width:100%; background:#ffffff;">
                    <option value="0">-- Choose a Learning Module --</option>
                    <?php if(!empty($teacherModules)): ?>
                      <?php foreach($teacherModules as $tm): ?>
                        <option value="<?php echo intval($tm['id']); ?>" data-class="<?php echo intval($tm['class_id'] ?? 0); ?>" data-title="<?php echo htmlspecialchars($tm['title'] ?? ''); ?>" data-topic="<?php echo htmlspecialchars($tm['topic'] ?? ''); ?>" data-file="<?php echo htmlspecialchars($tm['filename'] ?? ''); ?>">
                          <?php echo htmlspecialchars(($tm['title'] ?? 'Module') . ' [' . ($tm['class_name'] ?? 'General') . ']'); ?>
                        </option>
                      <?php endforeach; ?>
                    <?php else: ?>
                      <option value="0" disabled>No uploaded learning modules found</option>
                    <?php endif; ?>
                  </select>
                </div>

                <!-- Selected Module Details Badge -->
                <div id="cqAiModuleDetails" style="display:none; margin-top:8px; padding:8px 12px; background:#f8fafc; border:1px solid #e2e8f0; border-radius:6px; font-size:11.5px; color:#0f172a;">
                  <div style="display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:4px;">
                    <span><i class="fa fa-file-text-o"></i> <strong id="cqAiModTitleDisp">Selected Module</strong></span>
                    <span style="font-size:10.5px; background:#0e8a5f; color:#ffffff; padding:2px 8px; border-radius:4px; font-weight:700;" id="cqAiModTopicDisp">Topic</span>
                  </div>
                  <div style="font-size:10.5px; color:#64748b; margin-top:3px;">
                    Source File: <span id="cqAiModFileDisp" style="font-family:monospace;">module.pdf</span>
                  </div>
                </div>

                <!-- Custom Lecture Notes Toggle (Optional Fallback) -->
                <div style="margin-top:8px;">
                  <a href="javascript:void(0)" onclick="$('#cqAiCustomTextWrapper').slideToggle(180);" style="font-size:11px; font-weight:700; color:#0f172a; text-decoration:none; display:inline-flex; align-items:center; gap:4px;">
                    <i class="fa fa-pencil" style="color:#0e8a5f;"></i> Or paste custom lecture notes / summary text (optional)
                  </a>
                  <div id="cqAiCustomTextWrapper" style="display:none; margin-top:6px;">
                    <textarea class="form-control" id="cqAiCustomText" rows="3" placeholder="Paste extra lecture text, key definitions, or formulas to include as source knowledge..." style="font-size:11.5px; border-radius:6px; border:1px solid #e2e8f0; background:#ffffff; color:#0f172a;"></textarea>
                  </div>
                </div>
              </div>

              <!-- 2. Format Selection Section -->
              <div style="background:#ffffff; border:1px solid #e2e8f0; border-radius:8px; padding:12px; margin-bottom:12px;">
                <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:10px; flex-wrap:wrap; gap:8px;">
                  <span style="font-size:12px; font-weight:800; color:#0f172a; display:inline-flex; align-items:center; gap:6px;">
                    <i class="fa fa-th-list" style="color:#0e8a5f;"></i> Choose Question Formats to Generate
                  </span>
                  <!-- Presets -->
                  <div style="display:flex; gap:4px; flex-wrap:wrap;">
                    <button type="button" class="btn btn-xs" onclick="setAiFormatPreset('all')" style="background:#0e8a5f; color:#ffffff; font-size:10px; font-weight:700; border:1px solid #0b7350; border-radius:4px; padding:2px 8px; cursor:pointer;">All 8</button>
                    <button type="button" class="btn btn-xs" onclick="setAiFormatPreset('objective')" style="background:#ffffff; color:#0f172a; font-size:10px; font-weight:700; border:1px solid #e2e8f0; border-radius:4px; padding:2px 8px; cursor:pointer;">Objective Only</button>
                    <button type="button" class="btn btn-xs" onclick="setAiFormatPreset('higher')" style="background:#ffffff; color:#0f172a; font-size:10px; font-weight:700; border:1px solid #e2e8f0; border-radius:4px; padding:2px 8px; cursor:pointer;">Higher-Order</button>
                    <button type="button" class="btn btn-xs" onclick="setAiFormatPreset('none')" style="background:#ffffff; color:#64748b; font-size:10px; font-weight:700; border:1px solid #e2e8f0; border-radius:4px; padding:2px 8px; cursor:pointer;">Clear</button>
                  </div>
                </div>

                <div class="cq-format-grid" style="display:grid; grid-template-columns:1fr 1fr; gap:8px;">
                  <!-- MCQ -->
                  <div style="border:1px solid #e2e8f0; border-radius:6px; padding:8px 10px; background:#ffffff; display:flex; align-items:center; justify-content:space-between; gap:6px;">
                    <label style="display:inline-flex; align-items:center; gap:6px; margin:0; cursor:pointer; font-size:11.5px; font-weight:700; color:#0f172a; user-select:none;">
                      <input type="checkbox" id="aiTypeMC" checked style="accent-color:#0e8a5f; cursor:pointer;">
                      <span>Single MCQ</span>
                    </label>
                    <div style="display:inline-flex; align-items:center; gap:3px;">
                      <span style="font-size:10px; color:#64748b; font-weight:600;">Qty:</span>
                      <input type="number" id="aiCountMC" value="1" min="1" max="25" style="width:44px; height:24px; font-size:11px; text-align:center; border:1px solid #e2e8f0; border-radius:4px; font-weight:700; background:#ffffff; color:#0f172a;">
                    </div>
                  </div>

                  <!-- Multi-Select MCQ -->
                  <div style="border:1px solid #e2e8f0; border-radius:6px; padding:8px 10px; background:#ffffff; display:flex; align-items:center; justify-content:space-between; gap:6px;">
                    <label style="display:inline-flex; align-items:center; gap:6px; margin:0; cursor:pointer; font-size:11.5px; font-weight:700; color:#0f172a; user-select:none;">
                      <input type="checkbox" id="aiTypeMSQ" checked style="accent-color:#0e8a5f; cursor:pointer;">
                      <span>Multi-Select MCQ</span>
                    </label>
                    <div style="display:inline-flex; align-items:center; gap:3px;">
                      <span style="font-size:10px; color:#64748b; font-weight:600;">Qty:</span>
                      <input type="number" id="aiCountMSQ" value="1" min="1" max="15" style="width:44px; height:24px; font-size:11px; text-align:center; border:1px solid #e2e8f0; border-radius:4px; font-weight:700; background:#ffffff; color:#0f172a;">
                    </div>
                  </div>

                  <!-- True / False -->
                  <div style="border:1px solid #e2e8f0; border-radius:6px; padding:8px 10px; background:#ffffff; display:flex; align-items:center; justify-content:space-between; gap:6px;">
                    <label style="display:inline-flex; align-items:center; gap:6px; margin:0; cursor:pointer; font-size:11.5px; font-weight:700; color:#0f172a; user-select:none;">
                      <input type="checkbox" id="aiTypeTF" checked style="accent-color:#0e8a5f; cursor:pointer;">
                      <span>True / False</span>
                    </label>
                    <div style="display:inline-flex; align-items:center; gap:3px;">
                      <span style="font-size:10px; color:#64748b; font-weight:600;">Qty:</span>
                      <input type="number" id="aiCountTF" value="1" min="1" max="20" style="width:44px; height:24px; font-size:11px; text-align:center; border:1px solid #e2e8f0; border-radius:4px; font-weight:700; background:#ffffff; color:#0f172a;">
                    </div>
                  </div>

                  <!-- Modified True / False -->
                  <div style="border:1px solid #e2e8f0; border-radius:6px; padding:8px 10px; background:#ffffff; display:flex; align-items:center; justify-content:space-between; gap:6px;">
                    <label style="display:inline-flex; align-items:center; gap:6px; margin:0; cursor:pointer; font-size:11.5px; font-weight:700; color:#0f172a; user-select:none;">
                      <input type="checkbox" id="aiTypeMTF" checked style="accent-color:#0e8a5f; cursor:pointer;">
                      <span>Modified T/F</span>
                    </label>
                    <div style="display:inline-flex; align-items:center; gap:3px;">
                      <span style="font-size:10px; color:#64748b; font-weight:600;">Qty:</span>
                      <input type="number" id="aiCountMTF" value="1" min="1" max="15" style="width:44px; height:24px; font-size:11px; text-align:center; border:1px solid #e2e8f0; border-radius:4px; font-weight:700; background:#ffffff; color:#0f172a;">
                    </div>
                  </div>

                  <!-- Identification -->
                  <div style="border:1px solid #e2e8f0; border-radius:6px; padding:8px 10px; background:#ffffff; display:flex; align-items:center; justify-content:space-between; gap:6px;">
                    <label style="display:inline-flex; align-items:center; gap:6px; margin:0; cursor:pointer; font-size:11.5px; font-weight:700; color:#0f172a; user-select:none;">
                      <input type="checkbox" id="aiTypeID" checked style="accent-color:#0e8a5f; cursor:pointer;">
                      <span>Identification</span>
                    </label>
                    <div style="display:inline-flex; align-items:center; gap:3px;">
                      <span style="font-size:10px; color:#64748b; font-weight:600;">Qty:</span>
                      <input type="number" id="aiCountID" value="1" min="1" max="20" style="width:44px; height:24px; font-size:11px; text-align:center; border:1px solid #e2e8f0; border-radius:4px; font-weight:700; background:#ffffff; color:#0f172a;">
                    </div>
                  </div>

                  <!-- Enumeration -->
                  <div style="border:1px solid #e2e8f0; border-radius:6px; padding:8px 10px; background:#ffffff; display:flex; align-items:center; justify-content:space-between; gap:6px;">
                    <label style="display:inline-flex; align-items:center; gap:6px; margin:0; cursor:pointer; font-size:11.5px; font-weight:700; color:#0f172a; user-select:none;">
                      <input type="checkbox" id="aiTypeENUM" checked style="accent-color:#0e8a5f; cursor:pointer;">
                      <span>Enumeration</span>
                    </label>
                    <div style="display:inline-flex; align-items:center; gap:3px;">
                      <span style="font-size:10px; color:#64748b; font-weight:600;">Qty:</span>
                      <input type="number" id="aiCountENUM" value="1" min="1" max="10" style="width:44px; height:24px; font-size:11px; text-align:center; border:1px solid #e2e8f0; border-radius:4px; font-weight:700; background:#ffffff; color:#0f172a;">
                    </div>
                  </div>

                  <!-- Matching -->
                  <div style="border:1px solid #e2e8f0; border-radius:6px; padding:8px 10px; background:#ffffff; display:flex; align-items:center; justify-content:space-between; gap:6px;">
                    <label style="display:inline-flex; align-items:center; gap:6px; margin:0; cursor:pointer; font-size:11.5px; font-weight:700; color:#0f172a; user-select:none;">
                      <input type="checkbox" id="aiTypeMATCH" checked style="accent-color:#0e8a5f; cursor:pointer;">
                      <span>Matching Type</span>
                    </label>
                    <div style="display:inline-flex; align-items:center; gap:3px;">
                      <span style="font-size:10px; color:#64748b; font-weight:600;">Sets:</span>
                      <input type="number" id="aiCountMATCH" value="1" min="1" max="5" style="width:44px; height:24px; font-size:11px; text-align:center; border:1px solid #e2e8f0; border-radius:4px; font-weight:700; background:#ffffff; color:#0f172a;">
                    </div>
                  </div>

                  <!-- Essay -->
                  <div style="border:1px solid #e2e8f0; border-radius:6px; padding:8px 10px; background:#ffffff; display:flex; align-items:center; justify-content:space-between; gap:6px;">
                    <label style="display:inline-flex; align-items:center; gap:6px; margin:0; cursor:pointer; font-size:11.5px; font-weight:700; color:#0f172a; user-select:none;">
                      <input type="checkbox" id="aiTypeESSAY" checked style="accent-color:#0e8a5f; cursor:pointer;">
                      <span>Essay (Rubric)</span>
                    </label>
                    <div style="display:inline-flex; align-items:center; gap:3px;">
                      <span style="font-size:10px; color:#64748b; font-weight:600;">Qty:</span>
                      <input type="number" id="aiCountESSAY" value="1" min="1" max="5" style="width:44px; height:24px; font-size:11px; text-align:center; border:1px solid #e2e8f0; border-radius:4px; font-weight:700; background:#ffffff; color:#0f172a;">
                    </div>
                  </div>
                </div>

                <!-- Difficulty & Sync Options Bar -->
                <div style="display:flex; align-items:center; justify-content:space-between; margin-top:10px; padding-top:8px; border-top:1px solid #e5e7eb; flex-wrap:wrap; gap:8px;">
                  <div style="display:inline-flex; align-items:center; gap:6px;">
                    <span style="font-size:11px; font-weight:700; color:#0f172a;"><i class="fa fa-tachometer" style="color:#0e8a5f;"></i> Difficulty:</span>
                    <select class="form-control" id="aiDifficulty" style="height:28px; font-size:11px; border-radius:4px; border:1px solid #e2e8f0; padding:2px 8px; width:auto; font-weight:700; color:#0f172a; background:#ffffff;">
                      <option value="medium" selected>Medium / Average</option>
                    </select>
                  </div>
                </div>
              </div>

              <!-- 3. Generate Action Button -->
              <div style="margin-bottom:12px;">
                <button type="button" class="cq-btn-parse" id="btnRunAiGen" onclick="runAiQuizGeneration()" style="width:100%; justify-content:center; padding:10px 18px; font-size:13px; font-weight:700; border-radius:6px; background:#0e8a5f; color:#ffffff; border:1px solid #0b7350; box-shadow:none;">
                  <i class="fa fa-bolt"></i> Generate Questions &amp; Answers from Module
                </button>
              </div>

              <!-- 4. Paste your questions here (Auto-fit, auto resize, responsive & auto-saved) -->
              <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:6px;flex-wrap:wrap;gap:6px;">
                <div style="display:inline-flex; align-items:center; gap:8px;">
                  <div class="cq-editor-label" style="margin-bottom:0; color:#0f172a;">
                    <i class="fa fa-keyboard-o" style="color:#0e8a5f;"></i> Paste your questions here
                  </div>
                  <span id="cqAiAutoSaveStatus" style="font-size:10.5px; color:#0e8a5f; display:inline-flex; align-items:center; gap:4px; font-weight:700; background:#ecfdf5; border:1px solid #a7f3d0; padding:2px 8px; border-radius:12px; transition:all .2s ease;">
                    <i class="fa fa-check-circle"></i> Auto-saved
                  </span>
                </div>
                <div style="display:flex; align-items:center; gap:6px; flex-wrap:wrap;">
                  <button type="button" class="btn btn-xs" onclick="clearAiPasteArea()" style="background:#ffffff; color:#0f172a; border:1px solid #e2e8f0; padding:5px 10px; border-radius:6px; font-weight:600; cursor:pointer; font-size:11px;">
                    <i class="fa fa-trash-o"></i> Clear
                  </button>
                </div>
              </div>

              <div class="cq-editor-container" style="height:auto; min-height:220px; flex:none; margin-bottom:10px; border:1px solid #e2e8f0; border-radius:8px; background:#ffffff;">
                <div class="cq-editor-body" style="height:auto; min-height:200px; display:flex;">
                  <textarea class="cq-code-area" id="cqAiPasteArea" style="width:100%; min-height:200px; height:auto; overflow-y:hidden; resize:vertical; font-family:'Consolas','Monaco',monospace; font-size:12.5px; line-height:1.6; padding:12px 14px; border:none; outline:none; background:#ffffff; color:#0f172a; box-sizing:border-box;" placeholder="1. Which organ pumps blood throughout the human body?&#10;A. Brain&#10;B. Lungs&#10;C. Heart&#10;D. Liver&#10;Answer: C. Heart&#10;points: 2&#10;&#10;2. The Earth revolves around the Sun.&#10;True / False&#10;Answer: True&#10;points: 2&#10;&#10;3. Photosynthesis occurs in the mitochondria of plant cells.&#10;Modified True or False&#10;Answer: False (Chloroplasts)&#10;points: 2" oninput="handleAiPasteAreaInput(); autoResizeAiPasteArea();"></textarea>
                </div>
                <div class="cq-editor-footer" style="background:#ffffff; border-top:1px solid #e2e8f0; color:#64748b;">
                  <span id="cqAiEditorLines">Lines: 1</span>
                  <span id="cqAiEditorChars">Characters: 0</span>
                </div>
              </div>
            </div>
          </div>

          <!-- Right Column -->
          <div class="col-lg-6 col-md-12 cq-right-pane">
            <div class="cq-preview-header">
              <div class="cq-preview-title">
                <i class="fa fa-eye" style="color:#0e8a5f;"></i> Live Preview
              </div>
              <span class="cq-detected-badge" id="cqDetectedBadge">0 Questions Detected (0 pts)</span>
            </div>

            <div class="cq-cards-list" id="cqCardsContainer"></div>

            <div class="cq-preview-banner">
              <i class="fa fa-lightbulb-o" style="font-size:16px; color:#0e8a5f;"></i> Looks good! Click "Create Quiz" at the bottom right to finalize.
            </div>
          </div>
        </div>
      </div>

      <div class="cq-modal-footer">
        <button type="button" class="cq-btn-cancel" data-dismiss="modal">Cancel</button>
        <button type="button" class="cq-btn-create" id="cqBtnSubmit" onclick="submitCqQuiz()"><i class="fa fa-floppy-o"></i> Create Quiz</button>
      </div>
    </div>
  </div>
</div>

<!-- ── Question Type Format Guide Modal (Matching Picture) ── -->
<div class="modal fade" id="questionGuideModal" tabindex="-1" role="dialog" data-backdrop="false">
  <div class="modal-dialog" role="document" style="max-width: 560px; margin: 50px auto;">
    <div class="modal-content" style="border-radius: 14px; border: 1px solid #e2e8f0; box-shadow: 0 20px 45px -12px rgba(0,0,0,0.25); background: #ffffff; overflow: hidden;">
      <div class="modal-header" style="padding: 12px 18px; border-bottom: 1px solid #f1f5f9; display: flex; align-items: center; justify-content: space-between; background: #fff;">
        <h4 class="modal-title" style="font-size: 14px; font-weight: 800; color: #000000; display: flex; align-items: center; gap: 7px; margin: 0;">
          <i class="fa fa-book" style="color: #0e8a5f; font-size: 14px;"></i> <span id="qgModalTitle">Single MCQ Format Guide</span>
        </h4>
        <button type="button" class="close" data-dismiss="modal" style="font-size: 22px; color: #000000; opacity: 1; outline: none; border: none; background: none; line-height: 1;">&times;</button>
      </div>

      <div class="modal-body" style="padding: 16px 18px; background: #ffffff;">
        <div style="font-size: 11px; font-weight: 700; color: #000000; margin-bottom: 6px; text-transform: uppercase; letter-spacing: 0.5px;">
          Format Syntax:
        </div>
        <div style="background: #ffffff; border: 1px solid #000000; border-radius: 8px; padding: 14px 16px; box-shadow: none;">
          <pre id="qgFormatPreview" style="margin: 0; background: transparent; border: none; font-family: 'Courier New', Courier, monospace; font-size: 13px; color: #000000; line-height: 1.65; white-space: pre-wrap; word-break: break-word;"></pre>
        </div>
        <div id="qgFormatHint" style="margin-top: 10px; font-size: 11.5px; color: #555555; line-height: 1.45;"></div>
        <div id="qgAcademicBox" style="margin-top: 12px; display: none; background: #ffffff; border: 1px solid #0e8a5f; border-radius: 8px; padding: 10px 14px; font-size: 11.5px; color: #0e8a5f; line-height: 1.5;">
          <i class="fa fa-shield" style="color: #0e8a5f; margin-right: 4px;"></i> <span id="qgAcademicContent"></span>
        </div>
      </div>

      <div class="modal-footer" style="padding: 10px 18px; background: #ffffff; border-top: 1px solid #000000; display: flex; align-items: center; justify-content: flex-end; gap: 8px;">
        <button type="button" class="btn btn-default btn-sm" id="qgBtnCopy" onclick="copyGuideFormat()" style="border-radius: 6px; font-weight: 600; font-size: 12px; background: #ffffff; color: #000000; border: 1px solid #000000;">
          <i class="fa fa-clone"></i> Copy Format
        </button>
        <button type="button" class="btn btn-primary btn-sm" onclick="insertQuestionFromGuide()" style="border-radius: 6px; font-weight: 700; font-size: 12px; background: #0e8a5f; border-color: #0b7350; color: #ffffff;">
          <i class="fa fa-plus-circle"></i> Insert into Editor
        </button>
      </div>
    </div>
  </div>
</div>

<!-- ── Question Bank Finder & Copier Modal ── -->
<div class="modal fade" id="cqQbModal" tabindex="-1" role="dialog" data-backdrop="false">
  <div class="modal-dialog" role="document" style="max-width: 960px; width: 94%; margin: 30px auto;">
    <div class="modal-content" style="border-radius: 14px; border: 1.5px solid #cbd5e1; box-shadow: 0 25px 60px -10px rgba(0,0,0,0.3); background: #ffffff; overflow: hidden; display: flex; flex-direction: column; max-height: 88vh;">
      
      <!-- Header -->
      <div class="modal-header" style="padding: 14px 20px; border-bottom: 1px solid #e2e8f0; background: linear-gradient(135deg, #064e3b, #059669); color: #ffffff; display: flex; align-items: center; justify-content: space-between;">
        <div style="display: flex; align-items: center; gap: 10px;">
          <div style="width: 34px; height: 34px; border-radius: 8px; background: rgba(255,255,255,0.2); display: flex; align-items: center; justify-content: center; font-size: 16px;">
            <i class="fa fa-database"></i>
          </div>
          <div>
            <h4 class="modal-title" style="font-size: 15px; font-weight: 800; color: #fff; margin: 0; letter-spacing: -0.2px;">
              Teacher's Question Bank &mdash; Find &amp; Copy Questions
            </h4>
            <div style="font-size: 11.5px; opacity: 0.9; margin-top: 2px;">
              Search question bank, copy questions &amp; answers to clipboard, or insert them directly into your quiz.
            </div>
          </div>
        </div>
        <button type="button" class="close" data-dismiss="modal" style="font-size: 24px; color: #fff; opacity: 0.9; outline: none; border: none; background: none; line-height: 1;">&times;</button>
      </div>

      <!-- Filters Row -->
      <div style="padding: 12px 20px; background: #f8fafc; border-bottom: 1px solid #e2e8f0; display: flex; gap: 10px; flex-wrap: wrap; align-items: center;">
        <div style="flex: 1; min-width: 220px; position: relative;">
          <i class="fa fa-search" style="position: absolute; left: 12px; top: 50%; transform: translateY(-50%); color: #94a3b8; font-size: 12px;"></i>
          <input type="text" id="cqQbSearchInput" class="form-control input-sm" placeholder="Search by question text, topic, subject, or answer key..." style="padding-left: 32px; border-radius: 8px; border: 1.5px solid #cbd5e1; height: 34px; font-size: 12px;" oninput="handleCqQbFilter()">
        </div>
        <div style="width: 220px; min-width: 180px;">
          <select id="cqQbClassFilter" class="form-control input-sm" style="border-radius: 8px; border: 1.5px solid #cbd5e1; height: 34px; font-size: 12px;" onchange="handleCqQbFilter()">
            <option value="0">All Subjects &amp; Classes</option>
          </select>
        </div>
        <div style="width: 160px; min-width: 140px;">
          <select id="cqQbDiffFilter" class="form-control input-sm" style="border-radius: 8px; border: 1.5px solid #cbd5e1; height: 34px; font-size: 12px;" onchange="handleCqQbFilter()">
            <option value="all">All Difficulties</option>
            <option value="easy">Easy</option>
            <option value="medium">Medium</option>
            <option value="hard">Hard</option>
          </select>
        </div>
        <button type="button" class="btn btn-default btn-sm" onclick="loadCqQuestionBank()" title="Refresh Question Bank" style="border-radius: 8px; height: 34px; border: 1.5px solid #cbd5e1; font-weight: 700;">
          <i class="fa fa-refresh"></i>
        </button>
      </div>

      <!-- Selection & Summary Bar -->
      <div id="cqQbSelectionBar" style="padding: 8px 20px; background: #ecfdf5; border-bottom: 1px solid #a7f3d0; display: flex; align-items: center; justify-content: space-between; font-size: 12px; color: #065f46;">
        <div style="display: flex; align-items: center; gap: 12px;">
          <label style="cursor: pointer; margin: 0; display: inline-flex; align-items: center; gap: 6px; font-weight: 700;">
            <input type="checkbox" id="cqQbSelectAll" onchange="toggleCqQbSelectAll(this.checked)" style="accent-color: #059669; cursor: pointer;"> Select All
          </label>
          <span style="font-weight: 700;"><span id="cqQbSelectedCount">0</span> selected</span>
        </div>
        <div style="display: flex; align-items: center; gap: 8px;">
          <button type="button" class="btn btn-default btn-xs" onclick="copySelectedCqQbQuestions(this)" style="font-weight: 700; border-radius: 6px; padding: 4px 10px;">
            <i class="fa fa-copy"></i> Copy Selected to Clipboard
          </button>
          <button type="button" class="btn btn-success btn-xs" onclick="insertSelectedCqQbQuestions(this)" style="font-weight: 700; border-radius: 6px; padding: 4px 12px; background: #059669; border-color: #059669;">
            <i class="fa fa-plus-circle"></i> + Insert Selected into Quiz
          </button>
        </div>
      </div>

      <!-- Body / Questions List Container -->
      <div class="modal-body" style="padding: 16px 20px; background: #f1f5f9; overflow-y: auto; flex: 1;">
        <div id="cqQbQuestionsContainer" style="display: flex; flex-direction: column; gap: 10px;">
          <div style="text-align: center; padding: 40px; color: #94a3b8;">
            <i class="fa fa-spinner fa-spin fa-2x"></i>
            <p style="margin-top: 8px; font-size: 12.5px;">Loading question bank...</p>
          </div>
        </div>
      </div>

      <!-- Footer -->
      <div class="modal-footer" style="padding: 10px 20px; background: #ffffff; border-top: 1px solid #e2e8f0; display: flex; align-items: center; justify-content: space-between;">
        <div style="font-size: 12px; color: #64748b;">
          Total questions in bank: <strong id="cqQbTotalCount">0</strong>
        </div>
        <button type="button" class="btn btn-default btn-sm" data-dismiss="modal" style="border-radius: 7px; font-weight: 600;">Close</button>
      </div>

    </div>
  </div>
</div>

<script src="bower_components/jquery/dist/jquery.min.js"></script>
<script src="bower_components/bootstrap/dist/js/bootstrap.min.js"></script>
<script src="dist/js/cenlearn-dialog.js?v=2.6"></script>
<script>
const CENLEARN_BASE_URL = '<?php echo cenlearn_base_url(); ?>';
const QUIZ_HANDLER_URL = (typeof CENLEARN_BASE_URL !== 'undefined' && CENLEARN_BASE_URL !== null) ? (CENLEARN_BASE_URL + '/system/shared/quiz_handler.php') : '../shared/quiz_handler.php';
const QB_HANDLER_URL = (typeof CENLEARN_BASE_URL !== 'undefined' && CENLEARN_BASE_URL !== null) ? (CENLEARN_BASE_URL + '/system/shared/question_bank_handler.php') : '../shared/question_bank_handler.php';
let questionCounter = 0;
let pendingToggleId = null;

function toggleSidebar() {
  $('#sidebar').toggleClass('open');
}

function applyFilters() {
  const cid = $('#filterClass').val();
  const term = $('#filterTerm').val();
  const status = $('#filterStatus').val();
  window.location.href = `quizzes?class_id=${cid}&term=${term}&status=${status}`;
}

function filterBySearch() {
  const q = $('#searchQuiz').val().toLowerCase();
  $('.quiz-row-card').each(function() {
    const title = $(this).data('title');
    if(title.includes(q)) {
      $(this).show();
    } else {
      $(this).hide();
    }
  });
}

function toggleActive(id, isActive, classId = 1) {
  if(isActive && (!classId || parseInt(classId) <= 0)) {
    alert('Cannot publish quiz: No Target Class is assigned. Please assign a Target Class first using the Copy/Assign button (clone icon) so students in that class can access it.');
    location.reload();
    return;
  }

  $.post(QUIZ_HANDLER_URL, {
    action: 'toggle',
    id: id,
    is_active: isActive ? 1 : 0
  }, function(res) {
    if(res.success) {
      location.reload();
    } else {
      alert(res.msg || 'Failed to update quiz status');
      location.reload();
    }
  }, 'json');
}

function analyzeQuizRelevance(quizId, isPrePublishWarning = false) {
  pendingToggleId = quizId;
  $('#aiRelevanceBody').html('<div class="text-center py-4"><i class="fa fa-spinner fa-spin fa-2x text-info"></i><p class="mt-2 text-muted">Analyzing quiz against uploaded learning materials...</p></div>');
  $('#aiRelevanceModal').modal('show');

  $.post(QUIZ_HANDLER_URL, { action: 'analyze_relevance', quiz_id: quizId }, function(res) {
    if(!res.success || !res.analytics) {
      $('#aiRelevanceBody').html('<div class="alert alert-danger">Failed to evaluate quiz relevance.</div>');
      return;
    }
    const a = res.analytics;

    let warningBanner = '';
    if(isPrePublishWarning || a.relevance_score < 40) {
      warningBanner = `
        <div class="alert alert-warning mb-3" style="border-radius:10px;">
          <i class="fa fa-exclamation-triangle"></i> <strong>Pre-Publish Relevance Warning:</strong> Quiz relevance to uploaded materials is low (${a.relevance_score}%). Review off-topic questions or upload relevant materials before publishing.
        </div>
      `;
    }

    let unmatchedListHtml = '';
    if(a.unmatched_questions && a.unmatched_questions.length > 0) {
      unmatchedListHtml = `
        <div class="mb-3">
          <h5 style="font-weight:700;color:#dc2626;"><i class="fa fa-times-circle"></i> Off-Topic / Unmatched Questions (${a.unmatched_questions.length})</h5>
          <ul class="list-group" style="font-size:12px;">
            ${a.unmatched_questions.map(u => `<li class="list-group-item list-group-item-danger"><strong>Q#${u.index}:</strong> ${u.question_text} <br><small class="text-muted">${u.reason}</small></li>`).join('')}
          </ul>
        </div>
      `;
    }

    let untestedTopicsHtml = '';
    if(a.untested_topics && a.untested_topics.length > 0) {
      untestedTopicsHtml = `
        <div class="mb-3">
          <h5 style="font-weight:700;color:#d97706;"><i class="fa fa-exclamation-circle"></i> Untested Material Topics</h5>
          <div class="d-flex flex-wrap gap-2">
            ${a.untested_topics.map(t => `<span class="badge" style="background:#fef3c7;color:#b45309;padding:6px 10px;border-radius:6px;font-size:12px;margin-right:4px;">${t}</span>`).join('')}
          </div>
        </div>
      `;
    }

    let recsHtml = `
      <div class="mb-3">
        <h5 style="font-weight:700;color:#0284c7;"><i class="fa fa-lightbulb-o"></i> AI Recommendations</h5>
        <ul style="font-size:13px;padding-left:20px;">
          ${a.recommendations.map(r => `<li>${r}</li>`).join('')}
        </ul>
      </div>
    `;

    const bodyHtml = `
      ${warningBanner}
      <div class="row text-center mb-4">
        <div class="col-xs-6 col-md-3">
          <div class="well well-sm" style="background:#e0f2fe;border:none;border-radius:12px;">
            <strong style="font-size:24px;color:#0284c7;">${a.relevance_score}%</strong><br>
            <small style="font-weight:700;color:#0369a1;">Material Relevance</small>
          </div>
        </div>
        <div class="col-xs-6 col-md-3">
          <div class="well well-sm" style="background:#f3e8ff;border:none;border-radius:12px;">
            <strong style="font-size:24px;color:#9333ea;">${a.coverage_score}%</strong><br>
            <small style="font-weight:700;color:#7e22ce;">Syllabus Coverage</small>
          </div>
        </div>
        <div class="col-xs-6 col-md-3">
          <div class="well well-sm" style="background:#dcfce7;border:none;border-radius:12px;">
            <strong style="font-size:24px;color:#16a34a;">${a.quality_score} / 100</strong><br>
            <small style="font-weight:700;color:#15803d;">Quiz Quality Rating</small>
          </div>
        </div>
        <div class="col-xs-6 col-md-3">
          <div class="well well-sm" style="background:#fef3c7;border:none;border-radius:12px;">
            <strong style="font-size:24px;color:#d97706;">${a.predicted_pass_rate}%</strong><br>
            <small style="font-weight:700;color:#b45309;">Predicted Pass Rate</small>
          </div>
        </div>
      </div>
      ${unmatchedListHtml}
      ${untestedTopicsHtml}
      ${recsHtml}
    `;

    $('#aiRelevanceBody').html(bodyHtml);

    let footerHtml = '<button type="button" class="btn btn-default" data-dismiss="modal">Close</button>';
    if(isPrePublishWarning) {
      footerHtml += `<button type="button" class="btn btn-warning" onclick="forcePublishQuiz(${quizId})"><i class="fa fa-check"></i> Force Publish Anyway</button>`;
    }
    $('#aiRelevanceFooter').html(footerHtml);

  }, 'json');
}

function forcePublishQuiz(quizId) {
  toggleActive(quizId, true, 1);
  $('#aiRelevanceModal').modal('hide');
}

// ── Create New Quiz Modal JS Logic (Matching Screenshot UI) ────────────────
let cqQuestionsData = [];

function openCreateQuizModal() {
  requestAnimationFrame(function(){
    $('#createQuizModal').modal('show');
  });
}

$(document).ready(function() {
  if(window.location.search.includes('create=1')) {
    openCreateQuizModal();
  }

  const dropZone = document.getElementById('cqDropZone');
  if(dropZone){
    ['dragenter', 'dragover'].forEach(eventName => {
      dropZone.addEventListener(eventName, e => {
        e.preventDefault();
        e.stopPropagation();
        dropZone.style.borderColor = '#7c3aed';
        dropZone.style.background = '#f5f3ff';
      }, false);
    });

    ['dragleave', 'drop'].forEach(eventName => {
      dropZone.addEventListener(eventName, e => {
        e.preventDefault();
        e.stopPropagation();
        dropZone.style.borderColor = '#cbd5e1';
        dropZone.style.background = 'transparent';
      }, false);
    });

    dropZone.addEventListener('drop', e => {
      const dt = e.dataTransfer;
      const files = dt.files;
      handleCqFileSelect(files);
    }, false);
  }
});

function switchCqTab(tab, forceAiSync) {
  $('.cq-tab-btn').removeClass('active');
  if(tab === 'paste') {
    $('#cqTabBtnPaste').addClass('active');
    $('#cqTabContentPaste').show();
    $('#cqTabContentAi').hide();
    $('#cqTabContentUpload').hide();

    // Do NOT automatically copy from Generate Quiz to Manual/Paste editor.
    // Both editors remain independent so generated questions are not pasted into the manual editor.
    var curPasteVal = ($('#cqPasteArea').val() || '').trim();
    if(curPasteVal && cqQuestionsData.length === 0) {
      parseAndPreviewCq();
    }
  } else if(tab === 'ai') {
    $('#cqTabBtnAi').addClass('active');
    $('#cqTabContentPaste').hide();
    $('#cqTabContentAi').show();
    $('#cqTabContentUpload').hide();
    // Sync module select if already picked
    var curMod = $('#cqQuizModule').val();
    if(curMod && curMod != '0') {
      $('#cqAiSelectModule').val(curMod);
      onAiModuleSelected(curMod);
    }
    // Do NOT overwrite AI paste area with manual paste text.
    setTimeout(autoResizeAiPasteArea, 60);
  } else if(tab === 'upload') {
    $('#cqTabBtnUpload').addClass('active');
    $('#cqTabContentPaste').hide();
    $('#cqTabContentAi').hide();
    $('#cqTabContentUpload').show();
  }
}

function transferAiPasteToManualEditor(shouldSwitchTab) {
  var text = ($('#cqAiPasteArea').val() || '').trim();
  if(!text) {
    alert('Please enter or paste questions into the input area first, or generate questions from a module.');
    $('#cqAiPasteArea').focus();
    return;
  }
  $('#cqPasteArea').val($('#cqAiPasteArea').val());
  updateCqEditorStats();
  if(shouldSwitchTab) {
    switchCqTab('paste', true);
  }
  parseAndPreviewCq();
}

function parseAndPreviewAiPasteDirectly() {
  var text = ($('#cqAiPasteArea').val() || '').trim();
  if(!text) {
    alert('Please enter or paste questions into the input area first, or generate questions from a module.');
    $('#cqAiPasteArea').focus();
    return;
  }
  parseAndPreviewCq($('#cqAiPasteArea').val());
}

function filterAiModulesByClass(cid) {
  cid = parseInt(cid) || 0;
  $('#cqAiSelectModule option').each(function(){
    var val = $(this).val();
    if(!val || val === '0') return;
    var optClass = parseInt($(this).data('class')) || 0;
    if(cid === 0 || optClass === 0 || optClass === cid){
      $(this).show();
    } else {
      $(this).hide();
    }
  });
  if(cid > 0) {
    $('#cqQuizClass').val(cid);
  }
}

function onAiModuleSelected(modId) {
  modId = parseInt(modId) || 0;
  if(modId <= 0) {
    $('#cqAiModuleDetails').hide();
    return;
  }
  var opt = $('#cqAiSelectModule option:selected');
  var mTitle = opt.data('title') || opt.text() || '';
  var mTopic = opt.data('topic') || '';
  var mFile = opt.data('file') || '';
  var mClassId = parseInt(opt.data('class')) || 0;

  $('#cqAiModTitleDisp').text(mTitle);
  $('#cqAiModTopicDisp').text(mTopic ? mTopic : 'General Subject');
  $('#cqAiModFileDisp').text(mFile ? mFile : 'Document attached');
  $('#cqAiModuleDetails').show();

  if(mClassId > 0 && (!$('#cqQuizClass').val() || $('#cqQuizClass').val() === '0')) {
    $('#cqQuizClass').val(mClassId);
  }
}

function setAiFormatPreset(mode) {
  var allTypes = ['MC', 'MSQ', 'TF', 'MTF', 'ID', 'ENUM', 'MATCH', 'ESSAY'];
  if(mode === 'all') {
    allTypes.forEach(function(t) { $('#aiType' + t).prop('checked', true); });
  } else if(mode === 'objective') {
    allTypes.forEach(function(t) {
      var isObj = (t === 'MC' || t === 'MSQ' || t === 'TF' || t === 'ID');
      $('#aiType' + t).prop('checked', isObj);
    });
  } else if(mode === 'higher') {
    allTypes.forEach(function(t) {
      var isHigh = (t === 'MTF' || t === 'ENUM' || t === 'MATCH' || t === 'ESSAY');
      $('#aiType' + t).prop('checked', isHigh);
    });
  } else if(mode === 'none') {
    allTypes.forEach(function(t) { $('#aiType' + t).prop('checked', false); });
  }
  if(typeof triggerAiAutoSave === 'function') {
    triggerAiAutoSave();
  }
}

function formatQuestionsToEditorText(questions) {
  if(!questions || !questions.length) return '';
  var blocks = [];
  var lastType = '';

  questions.forEach(function(q, idx) {
    var qNum = idx + 1;
    var type = q.question_type;
    var lines = [];

    // Header if type changed
    if(type !== lastType) {
      if(type === 'multiple_choice') lines.push('Multiple Choice\n');
      else if(type === 'multi_select') lines.push('Multi-Select\n');
      else if(type === 'true_false') lines.push('True or False\n');
      else if(type === 'modified_true_false') lines.push('Modified True or False\n');
      else if(type === 'identification') lines.push('Identification\n');
      else if(type === 'enumeration') lines.push('Enumeration\n');
      else if(type === 'matching') lines.push('Matching\n');
      else if(type === 'essay') lines.push('Essay\n');
      lastType = type;
    }

    if(type === 'multiple_choice') {
      lines.push(qNum + '. ' + q.question_text);
      var corrLetter = 'A';
      if(q.options_data && q.options_data.length) {
        q.options_data.forEach(function(opt, oIdx) {
          var letter = String.fromCharCode(65 + oIdx);
          lines.push(letter + '. ' + opt.text);
          if(q.correct_option_ids && q.correct_option_ids.includes(opt.id)) {
            corrLetter = letter + '. ' + opt.text;
          }
        });
      }
      lines.push('Answer: ' + corrLetter);
      lines.push('points: ' + (q.points || 1));
    } else if(type === 'multi_select') {
      lines.push(qNum + '. ' + q.question_text);
      var corrLetters = [];
      if(q.options_data && q.options_data.length) {
        q.options_data.forEach(function(opt, oIdx) {
          var letter = String.fromCharCode(65 + oIdx);
          lines.push(letter + '. ' + opt.text);
          if(q.correct_option_ids && q.correct_option_ids.includes(opt.id)) {
            corrLetters.push(letter);
          }
        });
      }
      lines.push('Answer: ' + (corrLetters.join(', ') || 'A, B'));
      lines.push('points: ' + (q.points || 2));
    } else if(type === 'true_false') {
      lines.push(qNum + '. ' + q.question_text);
      var isT = (q.truth_value === 1 || q.truth_value === '1' || q.truth_value === true || String(q.correct_answer).toLowerCase() === 'true');
      lines.push('Answer: ' + (isT ? 'True' : 'False'));
      lines.push('points: ' + (q.points || 1));
    } else if(type === 'modified_true_false') {
      lines.push(qNum + '. ' + q.question_text);
      var isT = (q.truth_value === 1 || q.truth_value === '1' || q.truth_value === true || String(q.correct_answer).toLowerCase().trim() === 'true');
      if(isT) {
        lines.push('Answer: True');
      } else {
        var rep = q.correct_replacement || 'Correction';
        lines.push('Answer: False (' + rep + ')');
      }
      lines.push('points: ' + (q.points || 2));
    } else if(type === 'identification') {
      lines.push(qNum + '. ' + q.question_text);
      lines.push('Answer: ' + (q.correct_answer || (q.acceptable_answers ? q.acceptable_answers[0] : 'Answer')));
      lines.push('points: ' + (q.points || 1));
    } else if(type === 'enumeration') {
      lines.push(qNum + '. ' + q.question_text);
      var ansList = (q.expected_answers && q.expected_answers.length) ? q.expected_answers.join(', ') : (q.correct_answer || 'Item 1, Item 2');
      lines.push('Answer: ' + ansList);
      lines.push('points: ' + (q.points || (q.required_count || 2)));
    } else if(type === 'matching') {
      lines.push(qNum + '. ' + (q.question_text || 'Match Column A with Column B.'));
      lines.push('Column A:');
      var ansPairs = [];
      if(q.matching_pairs && q.matching_pairs.length) {
        q.matching_pairs.forEach(function(p, pIdx) {
          var num = pIdx + 1;
          lines.push(num + '. ' + p.col_a_text);
          ansPairs.push(num + '-' + String.fromCharCode(65 + pIdx));
        });
        lines.push('Column B:');
        q.matching_pairs.forEach(function(p, pIdx) {
          var letter = String.fromCharCode(65 + pIdx);
          lines.push(letter + '. ' + p.col_b_text);
        });
      }
      lines.push('Answer: ' + ansPairs.join(', '));
      lines.push('points: ' + (q.points || (q.matching_pairs ? q.matching_pairs.length : 3)));
    } else if(type === 'essay') {
      lines.push(qNum + '. ' + q.question_text);
      lines.push('Rubric: Understanding (4 pts), Accuracy (3 pts), Clarity (3 pts)');
      lines.push('points: ' + (q.points || 10));
    }

    blocks.push(lines.join('\n'));
  });

  return blocks.join('\n\n');
}

function onCqClassChange(cid) {
  cid = parseInt(cid) || 0;
  $('#cqQuizModule option').each(function(){
    var optClass = parseInt($(this).data('class')) || 0;
    if(cid === 0 || optClass === 0 || optClass === cid){
      $(this).show();
    } else {
      $(this).hide();
    }
  });
}

function runAiQuizGeneration() {
  var modId = parseInt($('#cqAiSelectModule').val() || $('#cqQuizModule').val()) || 0;
  var customText = $('#cqAiCustomText').val() ? $('#cqAiCustomText').val().trim() : '';

  if((!modId || modId <= 0) && (!customText || customText.length < 15)) {
    alert('Please select an uploaded Learning Module or enter lecture notes as the source material.');
    $('#cqAiSelectModule').focus();
    return;
  }

  var reqTypes = [];
  var counts = {};

  var formatMapping = [
    { cb: '#aiTypeMC',    cnt: '#aiCountMC',    type: 'multiple_choice',     def: 1 },
    { cb: '#aiTypeMSQ',   cnt: '#aiCountMSQ',   type: 'multi_select',        def: 1 },
    { cb: '#aiTypeTF',    cnt: '#aiCountTF',    type: 'true_false',          def: 1 },
    { cb: '#aiTypeMTF',   cnt: '#aiCountMTF',   type: 'modified_true_false', def: 1 },
    { cb: '#aiTypeID',    cnt: '#aiCountID',    type: 'identification',      def: 1 },
    { cb: '#aiTypeENUM',  cnt: '#aiCountENUM',  type: 'enumeration',         def: 1 },
    { cb: '#aiTypeMATCH', cnt: '#aiCountMATCH', type: 'matching',            def: 1 },
    { cb: '#aiTypeESSAY', cnt: '#aiCountESSAY', type: 'essay',               def: 1 }
  ];

  formatMapping.forEach(function(item) {
    if($(item.cb).is(':checked')) {
      var val = parseInt($(item.cnt).val());
      if(isNaN(val) || val <= 0) {
        val = item.def;
        $(item.cnt).val(val);
      }
      reqTypes.push(item.type);
      counts[item.type] = val;
    }
  });

  if(reqTypes.length === 0) {
    alert('Please check at least one question format to generate.');
    return;
  }

  var difficulty = $('#aiDifficulty').val() || 'medium';
  if(difficulty === '0' || !difficulty) difficulty = 'medium';
  var btn = $('#btnRunAiGen');
  btn.prop('disabled', true).html('<i class="fa fa-spinner fa-spin"></i> Analyzing Module & Generating Questions...');

  $.post(QUIZ_HANDLER_URL, {
    action: 'generate_quiz_from_module',
    module_id: modId,
    class_id: parseInt($('#cqQuizClass').val()) || 0,
    requested_types: JSON.stringify(reqTypes),
    question_counts: JSON.stringify(counts),
    difficulty: difficulty,
    custom_module_text: customText
  }, function(res) {
    btn.prop('disabled', false).html('<i class="fa fa-bolt"></i> Generate Questions & Answers from Module');
    if(typeof res === 'string') {
      var jsonMatch = res.match(/\{"success"\s*:\s*true\s*,\s*"questions"[\s\S]*\}$/);
      if(jsonMatch) {
        try { res = JSON.parse(jsonMatch[0]); } catch(e){}
      } else {
        try { res = JSON.parse(res.trim()); } catch(e){}
      }
    }
    if(!res || !res.success || !res.questions || res.questions.length === 0) {
      alert(res && res.msg ? res.msg : 'Failed to generate questions. Ensure module text is readable.');
      return;
    }

    if(modId > 0) $('#cqQuizModule').val(modId);

    // Format into text and put ONLY into Generate Quiz "Paste your questions here" area (not Live Preview or Manual/Paste)
    var formatted = formatQuestionsToEditorText(res.questions);
    if(formatted) {
      $('#cqAiPasteArea').val(formatted);
      var aiLines = formatted.split('\n').length;
      $('#cqAiEditorLines').text('Lines: ' + aiLines);
      $('#cqAiEditorChars').text('Characters: ' + formatted.length);
      setTimeout(autoResizeAiPasteArea, 60);
      if(typeof saveAiQuizDraft === 'function') {
        saveAiQuizDraft();
      }
    }
  }, 'json').fail(function(xhr, status, error){
    btn.prop('disabled', false).html('<i class="fa fa-bolt"></i> Generate Questions & Answers from Module');
    var raw = (xhr && xhr.responseText) ? xhr.responseText : '';
    var jsonMatch = raw.match(/\{"success"\s*:\s*true\s*,\s*"questions"[\s\S]*\}$/);
    if(jsonMatch) {
      try {
        var fallbackRes = JSON.parse(jsonMatch[0]);
        if(fallbackRes && fallbackRes.success && fallbackRes.questions && fallbackRes.questions.length > 0) {
          if(modId > 0) $('#cqQuizModule').val(modId);
          var formatted = formatQuestionsToEditorText(fallbackRes.questions);
          if(formatted) {
            $('#cqAiPasteArea').val(formatted);
            var aiLines = formatted.split('\n').length;
            $('#cqAiEditorLines').text('Lines: ' + aiLines);
            $('#cqAiEditorChars').text('Characters: ' + formatted.length);
            setTimeout(autoResizeAiPasteArea, 60);
            if(typeof saveAiQuizDraft === 'function') saveAiQuizDraft();
            return;
          }
        }
      } catch(e){}
    }
    alert('AI Generation request failed: ' + (xhr.responseText || error || 'Network error'));
  });
}

function copyAiGeneratedQuestions() {
  var text = $('#cqAiPasteArea').val() || '';
  if(!text.trim()) {
    alert('No questions and answers to copy yet. Generate questions first or type in the box.');
    return;
  }
  if(navigator.clipboard && navigator.clipboard.writeText) {
    navigator.clipboard.writeText(text).then(function() {
      var btn = $('#btnCopyAiQuestions');
      var origHtml = btn.html();
      btn.html('<i class="fa fa-check"></i> Copied Questions & Answers!');
      setTimeout(function() { btn.html(origHtml); }, 2200);
    }).catch(function() {
      fallbackCopyAiText();
    });
  } else {
    fallbackCopyAiText();
  }
}

function fallbackCopyAiText() {
  var el = document.getElementById('cqAiPasteArea');
  if(el) {
    el.select();
    try {
      document.execCommand('copy');
      var btn = $('#btnCopyAiQuestions');
      var origHtml = btn.html();
      btn.html('<i class="fa fa-check"></i> Copied Questions & Answers!');
      setTimeout(function() { btn.html(origHtml); }, 2200);
    } catch(e) {
      alert('Press Ctrl+C to copy selected questions.');
    }
  }
}

function autoResizeAiPasteArea() {
  var el = document.getElementById('cqAiPasteArea');
  if(!el) return;
  el.style.height = 'auto';
  var scrollH = el.scrollHeight;
  if(scrollH > 0) {
    el.style.height = Math.max(200, scrollH + 6) + 'px';
  }
}

function handleAiPasteAreaInput() {
  var text = $('#cqAiPasteArea').val() || '';
  var lines = text.split('\n').length;
  var chars = text.length;
  $('#cqAiEditorLines').text('Lines: ' + lines);
  $('#cqAiEditorChars').text('Characters: ' + chars);
  autoResizeAiPasteArea();
  if(typeof triggerAiAutoSave === 'function') {
    triggerAiAutoSave();
  }
}

function clearAiPasteArea() {
  if($('#cqAiPasteArea').val().trim() && !confirm('Are you sure you want to clear the questions and answers in this box?')) return;
  $('#cqAiPasteArea').val('');
  $('#cqAiEditorLines').text('Lines: 1');
  $('#cqAiEditorChars').text('Characters: 0');
  autoResizeAiPasteArea();
  if(typeof saveAiQuizDraft === 'function') {
    saveAiQuizDraft();
  }
}

const AI_DRAFT_KEY = 'cenlearn_ai_quiz_draft_v1';
var aiAutoSaveTimer = null;

function triggerAiAutoSave() {
  var statusEl = $('#cqAiAutoSaveStatus');
  if(statusEl.length) {
    statusEl.html('<i class="fa fa-refresh fa-spin"></i> Saving...').css('color', '#64748b').css('background', '#f1f5f9').css('border-color', '#cbd5e1');
  }
  clearTimeout(aiAutoSaveTimer);
  aiAutoSaveTimer = setTimeout(saveAiQuizDraft, 350);
}

function saveAiQuizDraft() {
  try {
    var draft = {
      pasteText: $('#cqAiPasteArea').val() || '',
      moduleId: $('#cqAiSelectModule').val() || '',
      difficulty: $('#aiDifficulty').val() || 'medium',
      formats: {
        mc: { checked: $('#aiTypeMC').is(':checked'), count: $('#aiCountMC').val() },
        msq: { checked: $('#aiTypeMSQ').is(':checked'), count: $('#aiCountMSQ').val() },
        tf: { checked: $('#aiTypeTF').is(':checked'), count: $('#aiCountTF').val() },
        mtf: { checked: $('#aiTypeMTF').is(':checked'), count: $('#aiCountMTF').val() },
        id: { checked: $('#aiTypeID').is(':checked'), count: $('#aiCountID').val() },
        enum: { checked: $('#aiTypeENUM').is(':checked'), count: $('#aiCountENUM').val() },
        match: { checked: $('#aiTypeMATCH').is(':checked'), count: $('#aiCountMATCH').val() },
        essay: { checked: $('#aiTypeESSAY').is(':checked'), count: $('#aiCountESSAY').val() }
      },
      savedAt: new Date().getTime()
    };
    localStorage.setItem(AI_DRAFT_KEY, JSON.stringify(draft));
    var statusEl = $('#cqAiAutoSaveStatus');
    if(statusEl.length) {
      statusEl.html('<i class="fa fa-check-circle"></i> Auto-saved').css('color', '#0e8a5f').css('background', '#ecfdf5').css('border-color', '#a7f3d0');
    }
  } catch(e) {}
}

function loadAiQuizDraft() {
  try {
    var raw = localStorage.getItem(AI_DRAFT_KEY);
    if(!raw) return;
    var draft = JSON.parse(raw);
    if(!draft) return;

    if(typeof draft.pasteText === 'string' && draft.pasteText.trim().length > 0) {
      if(!$('#cqAiPasteArea').val()) {
        $('#cqAiPasteArea').val(draft.pasteText);
        var lines = draft.pasteText.split('\n').length;
        $('#cqAiEditorLines').text('Lines: ' + lines);
        $('#cqAiEditorChars').text('Characters: ' + draft.pasteText.length);
        setTimeout(autoResizeAiPasteArea, 60);
      }
    }

    if(draft.moduleId && draft.moduleId !== '0') {
      if(!($('#cqAiSelectModule').val()) || $('#cqAiSelectModule').val() === '0') {
        $('#cqAiSelectModule').val(draft.moduleId);
        if(typeof onAiModuleSelected === 'function') {
          onAiModuleSelected(draft.moduleId);
        }
      }
    }

    if(draft.difficulty) {
      $('#aiDifficulty').val(draft.difficulty);
    }

    if(draft.formats) {
      if(draft.formats.mc) { $('#aiTypeMC').prop('checked', !!draft.formats.mc.checked); if(draft.formats.mc.count) $('#aiCountMC').val(draft.formats.mc.count); }
      if(draft.formats.msq) { $('#aiTypeMSQ').prop('checked', !!draft.formats.msq.checked); if(draft.formats.msq.count) $('#aiCountMSQ').val(draft.formats.msq.count); }
      if(draft.formats.tf) { $('#aiTypeTF').prop('checked', !!draft.formats.tf.checked); if(draft.formats.tf.count) $('#aiCountTF').val(draft.formats.tf.count); }
      if(draft.formats.mtf) { $('#aiTypeMTF').prop('checked', !!draft.formats.mtf.checked); if(draft.formats.mtf.count) $('#aiCountMTF').val(draft.formats.mtf.count); }
      if(draft.formats.id) { $('#aiTypeID').prop('checked', !!draft.formats.id.checked); if(draft.formats.id.count) $('#aiCountID').val(draft.formats.id.count); }
      if(draft.formats.enum) { $('#aiTypeENUM').prop('checked', !!draft.formats.enum.checked); if(draft.formats.enum.count) $('#aiCountENUM').val(draft.formats.enum.count); }
      if(draft.formats.match) { $('#aiTypeMATCH').prop('checked', !!draft.formats.match.checked); if(draft.formats.match.count) $('#aiCountMATCH').val(draft.formats.match.count); }
      if(draft.formats.essay) { $('#aiTypeESSAY').prop('checked', !!draft.formats.essay.checked); if(draft.formats.essay.count) $('#aiCountESSAY').val(draft.formats.essay.count); }
    }
  } catch(e) {}
}

let cqDebounceTimer = null;
function handleCqEditorInput() {
  updateCqEditorStats();
  clearTimeout(cqDebounceTimer);
  cqDebounceTimer = setTimeout(function() {
    parseAndPreviewCq();
  }, 350);
}

$(function() {
  $('#cqPasteArea').on('paste', function() {
    setTimeout(function() {
      handleCqEditorInput();
    }, 120);
  });
  $('#cqAiPasteArea').on('input paste', function() {
    setTimeout(function() {
      handleAiPasteAreaInput();
      autoResizeAiPasteArea();
    }, 60);
  });
  $('#cqAiSelectModule, #aiDifficulty').on('change', function() {
    triggerAiAutoSave();
  });
  $('#aiTypeMC, #aiTypeMSQ, #aiTypeTF, #aiTypeMTF, #aiTypeID, #aiTypeENUM, #aiTypeMATCH, #aiTypeESSAY').on('change', function() {
    triggerAiAutoSave();
  });
  $('#aiCountMC, #aiCountMSQ, #aiCountTF, #aiCountMTF, #aiCountID, #aiCountENUM, #aiCountMATCH, #aiCountESSAY').on('input change', function() {
    triggerAiAutoSave();
  });
  $('#createQuizModal').on('shown.bs.modal', function() {
    loadAiQuizDraft();
    if($('#cqTabContentAi').is(':visible')) {
      setTimeout(autoResizeAiPasteArea, 60);
    }
  });
  $(window).on('resize', function() {
    if($('#cqTabContentAi').is(':visible')) {
      autoResizeAiPasteArea();
    }
  });

  loadAiQuizDraft();
});

function updateCqEditorStats() {
  const text = $('#cqPasteArea').val() || '';
  const lines = text.split('\n');
  const lineCount = lines.length;
  const charCount = text.length;

  $('#cqEditorLines').text(`Lines: ${lineCount}`);
  $('#cqEditorChars').text(`Characters: ${charCount}`);
}

let currentGuideSnippet = '';

const guideFormats = {
  'mc': {
    title: 'Single MCQ Format Guide',
    snippet: `1. What is the main purpose of Quantitative Methods?\nA. To use opinions in decision-making\nB. To use mathematical, statistical, and analytical techniques to solve problems\nC. To avoid numerical information\nD. To replace research with personal experience\nAnswer: To use mathematical, statistical, and analytical techniques to solve problems\npoints: 2`,
    hint: 'List choices A through D on separate lines. Specify the full answer text or choice letter under <code>Answer:</code>.'
  },
  'msq': {
    title: 'Multi-Select MCQ Format Guide',
    snippet: `2. Which of the following are primary colors? (Select all correct answers)\nA. Red\nB. Green\nC. Blue\nD. Yellow\nAnswer: A, C, D\npoints: 2`,
    hint: 'Specify multiple letters separated by commas under <code>Answer:</code>.'
  },
  'tf': {
    title: 'True / False Format Guide',
    snippet: `3. Quantitative Methods help reduce uncertainty in decision-making.\nAnswer: TRUE\npoints: 2`,
    hint: 'Specify either <code>True</code> or <code>False</code> under <code>Answer:</code>.'
  },
  'mtf': {
    title: 'Modified True / False Format Guide',
    snippet: `Modified True or False\n\n1. Quantitative Methods are evidence-based.\nAnswer: TRUE\npoints: 2\n\n2. Descriptive Models forecast future events.\nAnswer: FALSE\nCorrect answer: Predictive Models\npoints: 2`,
    hint: 'If TRUE, write <code>Answer: TRUE</code>. If FALSE, specify <code>Answer: FALSE</code> with <code>Correct answer: [Replacement]</code> or write <code>Answer: False (Replacement)</code>.',
    academicNote: '<strong>Academic Assessment Standard (Teacher & Dept Head):</strong><br>&bull; <strong>If Statement is TRUE:</strong> Write <code>Answer: True</code>. The statement is factually correct and requires no modification. Full points are awarded when the student selects "True".<br>&bull; <strong>If Statement is FALSE:</strong> Write <code>Answer: False</code> followed by <code>Correct answer: [Concept]</code> (or <code>Answer: False (Concept)</code>). Student identifies False (50% points) and provides the replacement concept (50% points).'
  },
  'id': {
    title: 'Identification Format Guide',
    snippet: `5. It involves gathering numerical information.\nAnswer: Data Collection\npoints: 2`,
    hint: 'Provide the exact term or concept under <code>Answer:</code>.'
  },
  'enum': {
    title: 'Enumeration Format Guide',
    snippet: `6. Give five characteristics of Quantitative Methods.\nAnswer:\nObjective\nSystematic\nEvidence-based\nMeasurable\nReplicable\npoints: 5`,
    hint: 'List items on separate lines below <code>Answer:</code>, or separated by commas on the same line.'
  },
  'match': {
    title: 'Matching Type Format Guide',
    snippet: `Match Column A with Column B.\nColumn A\tColumn B\n11. Forecasting \tA. Identifies the best solution\n12. Optimization\tB. Predicts future outcomes\nAnswers:\n11. Forecasting → Predicts future outcomes\n12. Optimization → Identifies the best solution\npoints: 2`,
    hint: 'Columns can be tab-separated or separate blocks. Answer pairs can use arrows (<code>→</code>, <code>-></code>), hyphens, or colons.'
  },
  'essay': {
    title: 'Essay (Rubric) Format Guide',
    snippet: `13. Why are Quantitative Methods important in decision-making?\nRubric: Understanding (4 pts), Accuracy (3 pts), Clarity (3 pts)\npoints: 10`,
    hint: 'Include rubric criteria points in parentheses under <code>Rubric:</code>.'
  }
};

function openQuestionGuide(type) {
  const g = guideFormats[type] || guideFormats['mc'];
  currentGuideSnippet = g.snippet;
  $('#qgModalTitle').text(g.title);
  $('#qgFormatPreview').text(g.snippet);
  $('#qgFormatHint').html('<i class="fa fa-info-circle text-primary"></i> ' + g.hint);
  
  if(g.academicNote) {
    $('#qgAcademicContent').html(g.academicNote);
    $('#qgAcademicBox').show();
  } else {
    $('#qgAcademicBox').hide();
  }
  
  $('#qgBtnCopy').html('<i class="fa fa-clone"></i> Copy Format');
  $('#questionGuideModal').modal('show');
}

function copyGuideFormat() {
  if(!currentGuideSnippet) return;
  if(navigator.clipboard && navigator.clipboard.writeText) {
    navigator.clipboard.writeText(currentGuideSnippet).then(function() {
      $('#qgBtnCopy').html('<i class="fa fa-check text-success"></i> Copied!');
      setTimeout(function(){
        $('#qgBtnCopy').html('<i class="fa fa-clone"></i> Copy Format');
      }, 1500);
    });
  } else {
    const temp = $('<textarea>').val(currentGuideSnippet).appendTo('body').select();
    document.execCommand('copy');
    temp.remove();
    $('#qgBtnCopy').html('<i class="fa fa-check text-success"></i> Copied!');
    setTimeout(function(){
      $('#qgBtnCopy').html('<i class="fa fa-clone"></i> Copy Format');
    }, 1500);
  }
}

function insertQuestionFromGuide() {
  if(!currentGuideSnippet) return;
  const textarea = document.getElementById('cqPasteArea');
  const currentVal = textarea.value;
  textarea.value = currentVal ? (currentVal.trimEnd() + '\n\n' + currentGuideSnippet) : currentGuideSnippet;
  updateCqEditorStats();
  parseAndPreviewCq();
  $('#questionGuideModal').modal('hide');
}

function clearCqArea() {
  if($('#cqPasteArea').val().trim() && !confirm('Are you sure you want to clear the editor text?')) return;
  $('#cqPasteArea').val('');
  cqQuestionsData = [];
  updateCqEditorStats();
  renderCqCards();
}

// ── Question Bank Browser & Copier for Create Quiz ──
var cqQbAllQuestions = [];
var cqQbSelectedIds = new Set();
var cqQbClassesLoaded = false;

function openCqQuestionBankModal() {
  $('#cqQbModal').modal('show');
  if (cqQbAllQuestions.length === 0) {
    loadCqQuestionBank();
  }
}

function loadCqQuestionBank() {
  $('#cqQbQuestionsContainer').html('<div style="text-align:center;padding:40px;color:#94a3b8;"><i class="fa fa-spinner fa-spin fa-2x"></i><p style="margin-top:8px;font-size:12.5px;">Loading question bank...</p></div>');
  cqQbSelectedIds.clear();
  updateCqQbSelectionUI();

  $.get(QB_HANDLER_URL, { action: 'get_questions' }, function(res) {
    if (!res || !res.success) {
      $('#cqQbQuestionsContainer').html('<div style="text-align:center;padding:30px;color:#ef4444;"><i class="fa fa-exclamation-circle fa-2x"></i><p style="margin-top:8px;">Failed to load question bank.</p></div>');
      return;
    }

    cqQbAllQuestions = res.questions || [];
    $('#cqQbTotalCount').text(cqQbAllQuestions.length);

    if (!cqQbClassesLoaded) {
      var classMap = {};
      cqQbAllQuestions.forEach(function(q) {
        if (q.class_name && !classMap[q.class_name]) {
          classMap[q.class_name] = q.class_id;
        }
      });
      var select = $('#cqQbClassFilter');
      select.find('option:not(:first)').remove();
      Object.keys(classMap).sort().forEach(function(cName) {
        select.append($('<option>').val(cName).text(cName));
      });
      cqQbClassesLoaded = true;
    }

    renderCqQbQuestions();
  }, 'json').fail(function() {
    $('#cqQbQuestionsContainer').html('<div style="text-align:center;padding:30px;color:#ef4444;"><i class="fa fa-wifi fa-2x"></i><p style="margin-top:8px;">Unable to connect to question bank endpoint.</p></div>');
  });
}

function handleCqQbFilter() {
  renderCqQbQuestions();
}

function renderCqQbQuestions() {
  var search = ($('#cqQbSearchInput').val() || '').toLowerCase().trim();
  var classFilter = $('#cqQbClassFilter').val() || '0';
  var diffFilter = $('#cqQbDiffFilter').val() || 'all';

  var filtered = cqQbAllQuestions.filter(function(q) {
    if (classFilter !== '0' && q.class_name !== classFilter) return false;
    if (diffFilter !== 'all' && q.ai_difficulty && q.ai_difficulty.level.toLowerCase() !== diffFilter) return false;
    if (search) {
      var haystack = ((q.question_text || '') + ' ' + (q.topic || '') + ' ' + (q.class_name || '') + ' ' + (q.correct_answer || '')).toLowerCase();
      if (haystack.indexOf(search) === -1) return false;
    }
    return true;
  });

  if (filtered.length === 0) {
    $('#cqQbQuestionsContainer').html('<div style="text-align:center;padding:35px;color:#94a3b8;background:#fff;border-radius:10px;border:1.5px dashed #cbd5e1;"><i class="fa fa-search" style="font-size:26px;opacity:.5;margin-bottom:6px;"></i><p style="margin:0;font-size:13px;font-weight:600;">No matching questions found.</p></div>');
    return;
  }

  var html = '';
  filtered.forEach(function(q) {
    var isChecked = cqQbSelectedIds.has(q.id);
    var diffBadge = q.ai_difficulty ? '<span style="font-size:10.5px;font-weight:800;padding:2px 8px;border-radius:6px;text-transform:uppercase;background:' + q.ai_difficulty.bg_color + ';color:' + q.ai_difficulty.color + ';border:1px solid ' + q.ai_difficulty.border + ';"><i class="fa fa-bolt"></i> ' + q.ai_difficulty.level + '</span>' : '';
    var typeLabel = (q.question_type || 'multiple_choice').replace('_', ' ').toUpperCase();

    var optionsHtml = '';
    if (Array.isArray(q.options) && q.options.length > 0) {
      optionsHtml += '<div style="margin:6px 0 8px;display:grid;gap:4px;">';
      q.options.forEach(function(opt) {
        var isCorrect = String(opt).trim().toLowerCase() === String(q.correct_answer).trim().toLowerCase();
        optionsHtml += '<div style="font-size:11.5px;padding:4px 8px;border-radius:5px;background:' + (isCorrect ? '#ecfdf5' : '#fff') + ';border:1px solid ' + (isCorrect ? '#86efac' : '#e2e8f0') + ';color:' + (isCorrect ? '#166534' : '#334155') + ';display:flex;align-items:center;justify-content:space-between;">' +
                         '<span>' + escapeCqHtml(opt) + '</span>' +
                         (isCorrect ? '<span style="font-size:10px;font-weight:800;color:#166534;"><i class="fa fa-check"></i> Correct</span>' : '') +
                       '</div>';
      });
      optionsHtml += '</div>';
    } else if (q.correct_answer) {
      optionsHtml = '<div style="font-size:11.5px;color:#166534;font-weight:700;margin:4px 0 8px;"><i class="fa fa-check-circle"></i> Correct Answer: ' + escapeCqHtml(q.correct_answer) + '</div>';
    }

    html += '<div style="background:#fff;border:1.5px solid ' + (isChecked ? '#10b981' : '#e2e8f0') + ';border-radius:10px;padding:12px 14px;box-shadow:0 1px 3px rgba(0,0,0,0.03);transition:all .15s;" id="cqQbCard_' + q.id + '">' +
              '<div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:8px;flex-wrap:wrap;gap:6px;">' +
                '<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">' +
                  '<input type="checkbox" class="cq-qb-cb" data-id="' + q.id + '" ' + (isChecked ? 'checked' : '') + ' onchange="toggleCqQbSelect(' + q.id + ', this.checked)" style="width:16px;height:16px;accent-color:#059669;cursor:pointer;">' +
                  diffBadge +
                  '<span style="background:#f1f5f9;color:#475569;font-size:10.5px;font-weight:700;padding:2px 7px;border-radius:5px;">' + typeLabel + '</span>' +
                  '<span style="background:#eff6ff;color:#1d4ed8;font-size:10.5px;font-weight:700;padding:2px 7px;border-radius:5px;border:1px solid #dbeafe;">' + (q.points || 1) + ' Pt' + ((q.points || 1) === 1 ? '' : 's') + '</span>' +
                '</div>' +
                '<div style="font-size:11px;color:#047857;font-weight:700;">' +
                  '<i class="fa fa-tag"></i> ' + escapeCqHtml(q.topic) +
                '</div>' +
              '</div>' +
              '<div style="font-size:13px;font-weight:700;color:#0f172a;line-height:1.45;margin-bottom:6px;">' + escapeCqHtml(q.question_text) + '</div>' +
              optionsHtml +
              '<div style="display:flex;align-items:center;justify-content:space-between;padding-top:8px;border-top:1px solid #f1f5f9;flex-wrap:wrap;gap:8px;">' +
                '<div style="font-size:11px;color:#64748b;font-weight:600;">' +
                  '<span>Subject:</span> <span style="background:#ecfdf5;color:#047857;padding:1px 6px;border-radius:4px;border:1px solid #a7f3d0;font-weight:700;">' + escapeCqHtml(q.class_name) + '</span>' +
                  (q.class_subject ? ' &bull; <span>' + escapeCqHtml(q.class_subject) + '</span>' : '') +
                '</div>' +
                '<div style="display:flex;align-items:center;gap:6px;">' +
                  '<button type="button" class="btn btn-default btn-xs" onclick="copySingleCqQbQuestion(' + q.id + ', this)" style="border-radius:5px;font-weight:700;padding:3px 9px;">' +
                    '<i class="fa fa-copy"></i> Copy Question &amp; Answer' +
                  '</button>' +
                  '<button type="button" class="btn btn-success btn-xs" onclick="insertSingleCqQbQuestion(' + q.id + ', this)" style="border-radius:5px;font-weight:700;padding:3px 10px;background:#059669;border-color:#059669;">' +
                    '<i class="fa fa-plus-circle"></i> + Add into Quiz' +
                  '</button>' +
                '</div>' +
              '</div>' +
            '</div>';
  });

  $('#cqQbQuestionsContainer').html(html);
}

function toggleCqQbSelect(qid, checked) {
  if (checked) {
    cqQbSelectedIds.add(qid);
    $('#cqQbCard_' + qid).css('border-color', '#10b981');
  } else {
    cqQbSelectedIds.delete(qid);
    $('#cqQbCard_' + qid).css('border-color', '#e2e8f0');
  }
  updateCqQbSelectionUI();
}

function toggleCqQbSelectAll(checked) {
  $('.cq-qb-cb').each(function() {
    var id = parseInt($(this).data('id'));
    $(this).prop('checked', checked);
    if (checked) {
      cqQbSelectedIds.add(id);
      $('#cqQbCard_' + id).css('border-color', '#10b981');
    } else {
      cqQbSelectedIds.delete(id);
      $('#cqQbCard_' + id).css('border-color', '#e2e8f0');
    }
  });
  updateCqQbSelectionUI();
}

function updateCqQbSelectionUI() {
  $('#cqQbSelectedCount').text(cqQbSelectedIds.size);
}

function formatCqQbQuestionText(q, num) {
  var lines = [];
  var prefix = (typeof num === 'number' && num > 0) ? num + '. ' : '';
  lines.push(prefix + (q.question_text || '').trim());

  var qType = (q.question_type || '').toLowerCase();
  if (qType === 'true_false' || qType === 'tf' || qType === 'boolean') {
    lines.push('True / False');
  } else if (qType === 'modified_true_false' || qType === 'mtf') {
    lines.push('Modified True or False');
  } else if (qType === 'identification' || qType === 'id') {
    lines.push('Identification');
  } else if (qType === 'enumeration' || qType === 'enum') {
    lines.push('Enumeration');
  } else if (qType === 'matching' || qType === 'match') {
    lines.push('Matching');
  } else if (qType === 'essay') {
    lines.push('Essay');
  }

  if (Array.isArray(q.options) && q.options.length > 0 && qType !== 'true_false' && qType !== 'modified_true_false') {
    var letters = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'J'];
    q.options.forEach(function(opt, idx) {
      var optStr = String(opt || '').trim();
      if (!optStr) return;
      if (/^[A-Za-z][\.\)]\s*/.test(optStr)) {
        lines.push(optStr);
      } else {
        var letter = (idx < letters.length) ? letters[idx] : String(idx + 1);
        lines.push(letter + '. ' + optStr);
      }
    });
  }

  if (q.correct_answer && String(q.correct_answer).trim() !== '') {
    lines.push('Answer: ' + String(q.correct_answer).trim());
  }

  var pts = q.points ? parseInt(q.points) : 1;
  lines.push('points: ' + (pts > 0 ? pts : 1));

  if (q.explanation && String(q.explanation).trim() !== '') {
    lines.push('explanation: ' + String(q.explanation).trim());
  }

  return lines.join('\n');
}

function copySingleCqQbQuestion(qid, btn) {
  var q = cqQbAllQuestions.find(function(item){ return String(item.id) === String(qid); });
  if (!q) return;

  var text = formatCqQbQuestionText(q);
  copyCqQbClipboard(text, function() {
    if (btn) {
      var orig = btn.innerHTML;
      btn.innerHTML = '<i class="fa fa-check"></i> Copied!';
      btn.style.background = '#059669';
      btn.style.color = '#fff';
      setTimeout(function(){
        btn.innerHTML = orig;
        btn.style.background = '';
        btn.style.color = '';
      }, 2000);
    }
  });
}

function insertSingleCqQbQuestion(qid, btn) {
  var q = cqQbAllQuestions.find(function(item){ return String(item.id) === String(qid); });
  if (!q) return;

  var textarea = document.getElementById('cqPasteArea');
  var currentVal = (textarea.value || '').trim();
  var existingBlocks = currentVal ? currentVal.split(/\n\s*\n/).filter(function(b){ return b.trim() !== ''; }) : [];
  var nextNum = existingBlocks.length + 1;

  var qText = formatCqQbQuestionText(q, nextNum);
  textarea.value = currentVal ? (currentVal + '\n\n' + qText) : qText;
  updateCqEditorStats();
  parseAndPreviewCq();

  if (btn) {
    var orig = btn.innerHTML;
    btn.innerHTML = '<i class="fa fa-check"></i> Added into Quiz!';
    btn.style.background = '#059669';
    btn.style.color = '#fff';
    setTimeout(function(){
      btn.innerHTML = orig;
      btn.style.background = '';
      btn.style.color = '';
    }, 2000);
  }
}

function copySelectedCqQbQuestions(btn) {
  if (cqQbSelectedIds.size === 0) {
    alert('Please select at least one question first.');
    return;
  }

  var selectedList = [];
  cqQbSelectedIds.forEach(function(qid) {
    var found = cqQbAllQuestions.find(function(item){ return String(item.id) === String(qid); });
    if (found) selectedList.push(found);
  });

  var textParts = selectedList.map(function(q, idx) {
    return formatCqQbQuestionText(q, idx + 1);
  });
  var fullText = textParts.join('\n\n');

  copyCqQbClipboard(fullText, function() {
    if (btn) {
      var orig = btn.innerHTML;
      btn.innerHTML = '<i class="fa fa-check"></i> Copied ' + selectedList.length + ' Questions!';
      setTimeout(function(){ btn.innerHTML = orig; }, 2000);
    }
  });
}

function insertSelectedCqQbQuestions(btn) {
  if (cqQbSelectedIds.size === 0) {
    alert('Please select at least one question first.');
    return;
  }

  var textarea = document.getElementById('cqPasteArea');
  var currentVal = (textarea.value || '').trim();
  var existingBlocks = currentVal ? currentVal.split(/\n\s*\n/).filter(function(b){ return b.trim() !== ''; }) : [];
  var startNum = existingBlocks.length + 1;

  var selectedList = [];
  cqQbSelectedIds.forEach(function(qid) {
    var found = cqQbAllQuestions.find(function(item){ return String(item.id) === String(qid); });
    if (found) selectedList.push(found);
  });

  var textParts = selectedList.map(function(q, idx) {
    return formatCqQbQuestionText(q, startNum + idx);
  });
  var newQuestionsText = textParts.join('\n\n');
  textarea.value = currentVal ? (currentVal + '\n\n' + newQuestionsText) : newQuestionsText;

  updateCqEditorStats();
  parseAndPreviewCq();

  $('#cqQbModal').modal('hide');
}

function copyCqQbClipboard(text, onSuccess) {
  if (navigator.clipboard && window.isSecureContext) {
    navigator.clipboard.writeText(text).then(function() {
      if (typeof onSuccess === 'function') onSuccess();
    }).catch(function() {
      fallbackCqQbClipboard(text, onSuccess);
    });
  } else {
    fallbackCqQbClipboard(text, onSuccess);
  }
}

function fallbackCqQbClipboard(text, onSuccess) {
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
    document.body.appendChild(textArea);
    textArea.focus();
    textArea.select();
    var success = document.execCommand('copy');
    document.body.removeChild(textArea);
    if (success && typeof onSuccess === 'function') onSuccess();
  } catch (err) {}
}

function escapeCqHtml(text) {
  if (text === null || text === undefined) return '';
  var map = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' };
  return String(text).replace(/[&<>"']/g, function(m) { return map[m]; });
}

function copyCqSampleData() {
  const sampleText = `Multiple Choice

1. Which organ pumps blood throughout the human body?
A. Brain
B. Lungs
C. Heart
D. Liver
Answer: C. Heart
points: 1

Multi-Select

2. Which of the following are primary colors? (Select all correct answers)
A. Red
B. Green
C. Blue
D. Yellow
Answer: A, C, D
points: 2

True or False

3. The Earth revolves around the Sun.
Answer: True
points: 1

Modified True or False

4. Photosynthesis occurs in the mitochondria of plant cells.
Answer: False (Chloroplasts)
points: 2

5. The adult human body contains 206 bones in the skeletal system.
Answer: True
points: 2

Identification

6. It is the largest land mammal on Earth.
Answer: Elephant
points: 1

Enumeration

7. Name the three primary states of matter.
Answer: Solid, Liquid, Gas
points: 3

Matching

8. Match Column A terms with Column B definitions.
Column A:
1. Predictive Analytics
2. Descriptive Analytics
3. Prescriptive Analytics
Column B:
A. Recommends optimal actions
B. Predicts future outcomes
C. Explains historical events
Answer: 1-B, 2-C, 3-A
points: 3

Essay

9. Explain why photosynthesis is essential for life on Earth. (2–3 sentences)
Rubric: Understanding (4 pts), Accuracy (3 pts), Clarity (3 pts)
points: 10`;

  $('#cqPasteArea').val(sampleText);
  updateCqEditorStats();
  parseAndPreviewCq();
}

let cqParseWarnings = [];
let cqUnparsedBlocks = [];

function findMatchingOptionIndicesCq(options, correctAnswer) {
  if(!options || !options.length || !correctAnswer) return [];
  const cRaw = String(correctAnswer).trim();
  const cLower = cRaw.toLowerCase();

  // 1. Exact match with full option text (case-insensitive)
  for(let i = 0; i < options.length; i++) {
    const optText = String(options[i]).trim();
    const optLower = optText.toLowerCase();
    const cleanOpt = optLower.replace(/^[\(\[]?[a-z][\)\]\.\:\-\s]+/i, '').trim();
    if(optLower === cLower || cleanOpt === cLower) {
      return [i];
    }
  }

  // 2. Exact match with single letter (e.g. "B", "b", "Option B", "B.", "(B)", "[B]", "B)", "B:")
  const singleLetterMatch = cRaw.match(/^[\(\[]?\s*(?:option\s+)?([a-zA-Z])\s*[\)\]\.\:]?$/i);
  if(singleLetterMatch) {
    const lIdx = singleLetterMatch[1].toUpperCase().charCodeAt(0) - 65;
    if(lIdx >= 0 && lIdx < options.length) {
      return [lIdx];
    }
  }

  // 3. Answer starts with letter followed by text: "B. To use mathematical..." or "(B) To use..."
  const letterPlusMatch = cRaw.match(/^[\(\[]?([a-zA-Z])[\)\]\.\:\-\s]+(.+)/i);
  if(letterPlusMatch) {
    const lIdx = letterPlusMatch[1].toUpperCase().charCodeAt(0) - 65;
    const remainder = letterPlusMatch[2].trim().toLowerCase();
    if(lIdx >= 0 && lIdx < options.length) {
      return [lIdx];
    }
    for(let i = 0; i < options.length; i++) {
      const cleanOpt = String(options[i]).replace(/^[\(\[]?[a-z][\)\]\.\:\-\s]+/i, '').trim().toLowerCase();
      if(cleanOpt === remainder) return [i];
    }
  }

  // 4. Multi-answer splitting (commas, semicolons, '&', 'and')
  const parts = cRaw.split(/[,;&]|\band\b/i).map(s => s.trim().toLowerCase()).filter(Boolean);
  const matchedIndices = [];
  parts.forEach(p => {
    const pLetter = p.match(/^[\(\[]?\s*([a-zA-Z])\s*[\)\]\.\:]?$/i);
    if(pLetter) {
      const idx = pLetter[1].toUpperCase().charCodeAt(0) - 65;
      if(idx >= 0 && idx < options.length && !matchedIndices.includes(idx)) {
        matchedIndices.push(idx);
        return;
      }
    }
    options.forEach((optText, oIdx) => {
      const optLower = String(optText).trim().toLowerCase();
      const cleanOpt = optLower.replace(/^[\(\[]?[a-z][\)\]\.\:\-\s]+/i, '').trim();
      if((optLower === p || cleanOpt === p) && !matchedIndices.includes(oIdx)) {
        matchedIndices.push(oIdx);
      }
    });
  });

  return matchedIndices;
}

/** If the first line is a section title (not "1. ..."), set section and drop that line. */
function peelLeadingQuizSectionHeader(lines) {
  if (!lines.length || lines[0].match(/^(?:(?:question|q)\s*\d+|\d+)[\.\:\)]/i)) {
    return { section: null, lines: lines };
  }
  const h = lines[0].toLowerCase();
  let section = null;
  if (h.includes('modified true')) section = 'mtf';
  else if (h.includes('multi-select') || h.includes('multiple answers')) section = 'msq';
  else if (h.includes('multiple choice')) section = 'mc';
  else if (h.includes('true or false') || h.includes('true / false')) section = 'tf';
  else if (h.includes('identification')) section = 'id';
  else if (h.includes('enumeration')) section = 'enum';
  else if (h.includes('matching')) section = 'match';
  else if (h.includes('essay') || h.includes('short answer')) section = 'essay';
  if (section) {
    return { section: section, lines: lines.slice(1) };
  }
  return { section: null, lines: lines };
}

function parseAndPreviewCq(overrideText) {
  const text = (typeof overrideText === 'string') ? overrideText : $('#cqPasteArea').val();
  if(!text || !text.trim()) {
    cqQuestionsData = [];
    cqParseWarnings = [];
    cqUnparsedBlocks = [];
    renderCqCards();
    return;
  }

  cqQuestionsData = [];
  cqParseWarnings = [];
  cqUnparsedBlocks = [];
  let qCounter = 1;

  // Normalize line endings
  const normalized = text.replace(/\r\n/g, '\n').replace(/\r/g, '\n');

  // Insert boundary breaks between single-spaced questions if user didn't leave empty lines
  const rawLines = normalized.split('\n');
  const separatedLines = [];
  let blockHasAnswerOrChoices = false;

  for(let li = 0; li < rawLines.length; li++) {
    const lTrim = rawLines[li].trim();
    const isNewQPattern = /^(?:(?:question|q)\s*\d+|\b\d+[\.\)])(?:\s*[:\.]|\s+)/i.test(lTrim);
    const isSectionPattern = /^(?:multiple\s*choice|multi-select|true\s*(\/|or)\s*false|modified\s*true|identification|enumeration|matching|essay)\s*$/i.test(lTrim);

    if((isNewQPattern || isSectionPattern) && blockHasAnswerOrChoices && li > 0 && rawLines[li-1].trim() !== '') {
      separatedLines.push('');
      blockHasAnswerOrChoices = false;
    }

    if(/^(?:answers?|ans|key|correct\s*answers?|points?|pts?)\s*[:：\-]/i.test(lTrim) || /^(?:[\(\[]?[a-zA-Z][\)\]\.\:\-]\s*|\b[a-zA-Z][\.\)]\s+)/.test(lTrim)) {
      blockHasAnswerOrChoices = true;
    }
    separatedLines.push(rawLines[li]);
  }

  const rawBlocks = separatedLines.join('\n').split(/\n\s*\n/);
  let currentSection = '';

  rawBlocks.forEach((block, bIdx) => {
    let bLines = block.split('\n').map(l => l.trim()).filter(l => l !== '');
    if(bLines.length === 0) return;

    const peeled = peelLeadingQuizSectionHeader(bLines);
    if (peeled.section) currentSection = peeled.section;
    bLines = peeled.lines;
    if(bLines.length === 0) return;

    // Check for standalone section headers
    const firstLineLower = bLines[0].toLowerCase();
    if(bLines.length <= 2 && !bLines[0].match(/^(?:(?:question|q)\s*\d+|\d+)[\.\:\)]/i)) {
      if(firstLineLower.includes('multi-select') || firstLineLower.includes('multiple answers')) { currentSection = 'msq'; if(bLines.length === 1) return; }
      else if(firstLineLower.includes('multiple choice')) { currentSection = 'mc'; if(bLines.length === 1) return; }
      else if(firstLineLower.includes('modified true')) { currentSection = 'mtf'; if(bLines.length === 1) return; }
      else if(firstLineLower.includes('true or false') || firstLineLower.includes('true / false')) { currentSection = 'tf'; if(bLines.length === 1) return; }
      else if(firstLineLower.includes('identification')) { currentSection = 'id'; if(bLines.length === 1) return; }
      else if(firstLineLower.includes('enumeration')) { currentSection = 'enum'; if(bLines.length === 1) return; }
      else if(firstLineLower.includes('matching')) { currentSection = 'match'; if(bLines.length === 1) return; }
      else if(firstLineLower.includes('essay')) { currentSection = 'essay'; if(bLines.length === 1) return; }
    }

    const blockText = bLines.join('\n');
    const isMatchingBlock = currentSection === 'match' ||
      /matching/i.test(firstLineLower) ||
      (/column\s*a/i.test(blockText) && /column\s*b/i.test(blockText)) ||
      /answer[s]?\s*:\s*\d+.*[→\-\=\>\:]+[a-zA-Z]/i.test(blockText);

    let qStatement = '';
    let options = [];
    let correctAnswer = '';
    let points = 1;
    let topic = 'General';
    let matchingPairs = [];
    let rubricText = '';
    let rubricJson = [];
    let correctReplacement = '';
    let answerItems = [];
    let inAnswerBlock = false;
    let explanation = '';

    if(isMatchingBlock) {
      // ══ MATCHING TYPE PARSER ══
      let colAMap = {}; // key -> text
      let colBMap = {}; // key -> text
      let mainTitle = '';
      let answerPairsRaw = [];
      let inAnswersSection = false;

      bLines.forEach(l => {
        const lowerL = l.toLowerCase();
        if(lowerL === 'matching type' || lowerL === 'matching') return;

        if(lowerL.startsWith('points:') || lowerL.startsWith('point:') || lowerL.startsWith('pts:')) {
          points = parseFloat(l.replace(/^(?:points?|pts?)\s*[:：\-]\s*/i, '').trim()) || 1;
          inAnswersSection = false;
          return;
        }
        if(lowerL.startsWith('topic:')) {
          topic = l.substring(6).trim() || 'General';
          inAnswersSection = false;
          return;
        }
        if(lowerL.startsWith('answers:') || lowerL.startsWith('answer:')) {
          inAnswersSection = true;
          const inlineAns = l.replace(/^answers?\s*[:：\-]\s*/i, '').trim();
          if(inlineAns) answerPairsRaw.push(inlineAns);
          return;
        }
        if(inAnswersSection) {
          answerPairsRaw.push(l);
          return;
        }

        // Header like "Match Column A with Column B."
        if(lowerL.startsWith('match ') || lowerL.includes('column a with column b')) {
          mainTitle = l;
          return;
        }

        // Column header line: "Column A\tColumn B" or "Column A   Column B"
        if(/column\s*a/i.test(l) && /column\s*b/i.test(l)) {
          return;
        }

        // Line contains both Column A item and Column B item separated by tab or 2+ spaces
        let colAPart = '';
        let colBPart = '';
        if(l.includes('\t')) {
          const parts = l.split('\t').map(s => s.trim()).filter(Boolean);
          if(parts.length >= 2) {
            colAPart = parts[0];
            colBPart = parts[1];
          }
        } else {
          const dualMatch = l.match(/^(\d+[\.\)]\s*.+?)\s{2,}([a-zA-Z][\.\)]\s*.+)/);
          if(dualMatch) {
            colAPart = dualMatch[1].trim();
            colBPart = dualMatch[2].trim();
          }
        }

        if(colAPart && colBPart) {
          const mA = colAPart.match(/^(\d+)[\.\)]\s*(.+)/);
          if(mA) colAMap[mA[1]] = mA[2].trim();
          else colAMap[Object.keys(colAMap).length + 1] = colAPart.replace(/^\d+[\.\)]\s*/, '').trim();

          const mB = colBPart.match(/^([a-zA-Z])[\.\)]\s*(.+)/);
          if(mB) colBMap[mB[1].toUpperCase()] = mB[2].trim();
          else colBMap[String.fromCharCode(65 + Object.keys(colBMap).length)] = colBPart.replace(/^[a-zA-Z][\.\)]\s*/, '').trim();
          return;
        }

        // Column A item alone
        const singleA = l.match(/^(\d+)[\.\)]\s*(.+)/);
        if(singleA && !/^[a-zA-Z][\.\)]/.test(singleA[2])) {
          colAMap[singleA[1]] = singleA[2].trim();
          return;
        }

        // Column B item alone
        const singleB = l.match(/^([a-zA-Z])[\.\)]\s*(.+)/);
        if(singleB) {
          colBMap[singleB[1].toUpperCase()] = singleB[2].trim();
          return;
        }

        // Direct pair inline: e.g. "1. Term - A. Def"
        const directMatch = l.match(/^\d+[\.\)]\s*([^=\-\:→]+)\s*[\-\=\:→]\s*([a-zA-Z])[\.\)]\s*(.+)/i);
        if(directMatch) {
          const itemNum = Object.keys(colAMap).length + 1;
          const letter = directMatch[2].toUpperCase();
          colAMap[itemNum] = directMatch[1].trim();
          colBMap[letter] = directMatch[3].trim();
          answerPairsRaw.push(itemNum + ' → ' + letter);
          return;
        }

        const cleanL = l.replace(/^\d+[\.\)]\s*/, '').trim();
        if(cleanL && !cleanL.toLowerCase().startsWith('column a') && !cleanL.toLowerCase().startsWith('column b')) {
          mainTitle = mainTitle ? (mainTitle + ' ' + cleanL) : cleanL;
        }
      });

      qStatement = mainTitle || 'Match Column A terms with Column B definitions.';

      const aKeys = Object.keys(colAMap);
      const bKeys = Object.keys(colBMap);

      if(answerPairsRaw.length > 0) {
        answerPairsRaw.forEach(pairStr => {
          const arrowParts = pairStr.split(/[→\u2192\u21d2]|->|—|--|=(?!=)/);
          if(arrowParts.length >= 2) {
            const leftRaw = arrowParts[0].trim();
            const rightRaw = arrowParts[1].trim();

            const mNum = leftRaw.match(/^(\d+)[\.\)]?\s*(.*)/);
            const numPart = mNum ? mNum[1] : '';
            const leftText = mNum ? mNum[2].trim() : leftRaw;

            const mLet = rightRaw.match(/^([a-zA-Z])[\.\)]?\s*(.*)/);
            const letPart = mLet ? mLet[1].toUpperCase() : '';
            const rightText = mLet ? mLet[2].trim() : rightRaw;

            let aKey = numPart;
            let aText = colAMap[numPart] || leftText;

            let bKey = letPart;
            let bText = '';
            if(letPart && colBMap[letPart]) {
              bText = colBMap[letPart];
            } else {
              for(let k in colBMap) {
                if(colBMap[k].toLowerCase() === rightRaw.toLowerCase() || colBMap[k].toLowerCase().includes(rightRaw.toLowerCase()) || rightRaw.toLowerCase().includes(colBMap[k].toLowerCase())) {
                  bKey = k;
                  bText = colBMap[k];
                  break;
                }
              }
              if(!bText) bText = rightRaw;
            }

            matchingPairs.push({
              col_a_id: 'a-' + (aKey || (matchingPairs.length + 1)),
              col_a_text: aText,
              col_b_id: 'b-' + (bKey || String.fromCharCode(65 + matchingPairs.length)),
              col_b_text: bText
            });
          }
        });
      }

      if(matchingPairs.length === 0 && aKeys.length > 0) {
        aKeys.forEach((k, idx) => {
          const bKey = bKeys[idx] || String.fromCharCode(65 + idx);
          matchingPairs.push({
            col_a_id: 'a-' + k,
            col_a_text: colAMap[k],
            col_b_id: 'b-' + bKey,
            col_b_text: colBMap[bKey] || ('Definition ' + bKey)
          });
        });
      }

      if(matchingPairs.length > 0 && points <= 1) {
        points = matchingPairs.length * 2;
      }
    } else {
      // ══ STANDARD QUESTIONS (MCQ, MSQ, TF, MTF, ID, ENUM, ESSAY) ══
      bLines.forEach(l => {
        const lowerL = l.toLowerCase();
        if(lowerL === 'true or false' || lowerL === 'true / false' || lowerL === 'true/false' || lowerL === 'modified true or false' || lowerL === 'modified true / false' || lowerL === 'multiple choice' || lowerL === 'identification' || lowerL === 'enumeration' || lowerL === 'essay') return;

        // Points
        if(lowerL.startsWith('points:') || lowerL.startsWith('point:') || lowerL.startsWith('pts:')) {
          points = parseFloat(l.replace(/^(?:points?|pts?)\s*[:：\-]\s*/i, '').trim()) || 1;
          inAnswerBlock = false;
          return;
        }

        // Topic
        if(lowerL.startsWith('topic:')) {
          topic = l.substring(6).trim() || 'General';
          inAnswerBlock = false;
          return;
        }

        // Rubric / Rubrics line
        const rubricMatch = l.match(/^rubrics?\s*[:：\-]\s*(.+)/i);
        if(rubricMatch) {
          rubricText = rubricMatch[1].trim();
          inAnswerBlock = false;
          const criteriaParts = rubricText.split(/[,;]/);
          criteriaParts.forEach(cp => {
            const mCrit = cp.match(/(.+?)\s*[\(\[]\s*(\d+(?:\.\d+)?)\s*(?:pts?|points?)?\s*[\)\]]/i);
            if(mCrit) {
              rubricJson.push({
                criterion: mCrit[1].trim(),
                points: parseFloat(mCrit[2]) || 1
              });
            }
          });
          return;
        }

        // Explanation / Rationale line
        const explMatch = l.match(/^(?:explanations?|rationale|feedback|notes?)\s*[:：\-]\s*(.+)/i);
        if(explMatch) {
          explanation = explMatch[1].trim();
          inAnswerBlock = false;
          return;
        }

        // Answer line (Answer:, Ans:, Key:, Correct Answer:)
        const ansMatch = l.match(/^(?:correct\s*answers?|answers?|ans|key)\s*[:：\-]\s*(.+)/i);
        if(ansMatch) {
          const ansContent = ansMatch[1].trim();
          // Check if this is a Modified T/F correction (statement is False and this provides the replacement)
          if(correctAnswer && correctAnswer.toLowerCase().includes('false') && !ansContent.match(/^[a-hA-H]$/)) {
            correctReplacement = ansContent;
          } else if(!correctAnswer) {
            correctAnswer = ansContent;
          } else {
            correctAnswer += ', ' + ansContent;
          }
          inAnswerBlock = true;
          return;
        }

        // Explicit correction / replacement line for Modified T/F
        const repMatch = l.match(/^(?:correction|replacement|replace\s*with|should\s*be)\s*[:：\-]\s*(.+)/i);
        if(repMatch) {
          correctReplacement = repMatch[1].trim();
          inAnswerBlock = false;
          return;
        }

        // Options: e.g. "A. Option Text", "A) Option Text", "(A) Option Text", "[A] Option Text", "A: Option Text", "A - Option Text"
        const optMatch = l.match(/^(?:[\(\[]?([a-zA-Z])[\)\]\.\:\-]\s*|\b([a-zA-Z])[\.\)]\s+)(.+)/);
        if(optMatch && !inAnswerBlock) {
          const optText = optMatch[3].trim();
          if(optText) {
            options.push(optText);
            inAnswerBlock = false;
            return;
          }
        }

        // In Answer Block (Multi-line answers for Enumeration)
        if(inAnswerBlock) {
          const cleanItem = l.replace(/^(?:\d+[\.\)]|[\*\-\•])\s*/, '').trim();
          if(cleanItem) {
            answerItems.push(cleanItem);
          }
          return;
        }

        // Question Statement
        const cleanL = l.replace(/^(?:(?:Question|Q)\s*\d+|\d+)[\.\:\)]\s*/i, '').trim();
        if(cleanL) {
          qStatement = qStatement ? (qStatement + ' ' + cleanL) : cleanL;
        }
      });
    }

    if(!qStatement) {
      if(blockText.trim()) {
        cqUnparsedBlocks.push({ index: bIdx + 1, text: blockText.substring(0, 80) });
      }
      return;
    }

    // Check for explicit question tag at start of question (e.g. [MTF], [TF], [MC], [MSQ])
    const tagMatch = qStatement.match(/^\[(MC|MSQ|TF|MTF|ID|ENUM|MATCH|ESSAY|TRUE_FALSE|MODIFIED_TRUE_FALSE|IDENTIFICATION|ENUMERATION|MATCHING)\]\s*/i);
    let explicitTagType = '';
    if(tagMatch) {
      const tag = tagMatch[1].toUpperCase();
      qStatement = qStatement.substring(tagMatch[0].length).trim();
      if(tag === 'MTF' || tag === 'MODIFIED_TRUE_FALSE') explicitTagType = 'modified_true_false';
      else if(tag === 'TF' || tag === 'TRUE_FALSE') explicitTagType = 'true_false';
      else if(tag === 'MC') explicitTagType = 'multiple_choice';
      else if(tag === 'MSQ') explicitTagType = 'multi_select';
      else if(tag === 'ID' || tag === 'IDENTIFICATION') explicitTagType = 'identification';
      else if(tag === 'ENUM' || tag === 'ENUMERATION') explicitTagType = 'enumeration';
      else if(tag === 'MATCH' || tag === 'MATCHING') explicitTagType = 'matching';
      else if(tag === 'ESSAY') explicitTagType = 'essay';
    }

    if(answerItems.length > 0) {
      if(!correctAnswer) {
        correctAnswer = answerItems.join(', ');
      }
    }

    const lowerStmt = qStatement.toLowerCase();
    const lowerAns = correctAnswer.toLowerCase();

    const isTfAns = (lowerAns === 'true' || lowerAns === 'false' || lowerAns === 't' || lowerAns === 'f' || correctReplacement !== '' || (lowerAns.includes('(') && (lowerAns.includes('false') || lowerAns.includes('true'))));
    const isEnumPrompt = lowerStmt.startsWith('give ') || lowerStmt.startsWith('name ') || lowerStmt.startsWith('enumerate ') || lowerStmt.startsWith('list ') || lowerStmt.startsWith('state ') || lowerStmt.startsWith('provide ');
    const isEssayPrompt = rubricText !== '' || lowerStmt.startsWith('why ') || lowerStmt.startsWith('how ') || lowerStmt.startsWith('explain ') || lowerStmt.startsWith('describe ') || lowerStmt.startsWith('discuss ') || currentSection === 'essay';

    // ══ DETERMINE QUESTION TYPE ══
    let qType = 'multiple_choice';
    let matchedOptionIndices = [];

    if(explicitTagType) {
      qType = explicitTagType;
      if(qType === 'modified_true_false' && points < 2) points = 2;
    } else if(isMatchingBlock || matchingPairs.length > 0) {
      qType = 'matching';
      currentSection = '';
    } else if(options.length >= 2) {
      matchedOptionIndices = findMatchingOptionIndicesCq(options, correctAnswer);
      if(matchedOptionIndices.length > 1 || lowerStmt.includes('select all') || currentSection === 'msq') {
        qType = 'multi_select';
        if(points < 2) points = 2;
      } else {
        qType = 'multiple_choice';
      }
      currentSection = '';
    } else if(rubricText !== '' || (isEssayPrompt && !isTfAns && !isEnumPrompt && answerItems.length <= 1)) {
      qType = 'essay';
      if(points < 5) points = 10;
      currentSection = '';
    } else if(answerItems.length > 1 || (isEnumPrompt && !isTfAns) || currentSection === 'enum') {
      qType = 'enumeration';
      if(points < 2) points = (answerItems.length > 0 ? answerItems.length : 3);
      currentSection = '';
    } else if((currentSection === 'mtf' && isTfAns) || correctReplacement !== '' || lowerAns.startsWith('modified') || (lowerAns.includes('(') && (lowerAns.includes('false') || lowerAns.includes('true')))) {
      qType = 'modified_true_false';
      if(points < 2) points = 2;
    } else if(isTfAns && (currentSection === 'tf' || lowerAns === 'true' || lowerAns === 'false' || lowerAns === 't' || lowerAns === 'f')) {
      qType = 'true_false';
    } else {
      qType = 'identification';
      currentSection = '';
    }

    const qUid = (qType === 'multiple_choice' ? 'MCQ' : (qType === 'multi_select' ? 'MSQ' : (qType === 'true_false' ? 'TF' : (qType === 'modified_true_false' ? 'MTF' : (qType === 'identification' ? 'ID' : (qType === 'enumeration' ? 'ENUM' : (qType === 'matching' ? 'MATCH' : 'ESSAY'))))))) + '-' + String(qCounter).padStart(3, '0');
    qCounter++;

    // Generate options data and accurate correct option IDs
    let optionsData = [];
    let correctOptionIds = [];
    if(options.length > 0) {
      if(matchedOptionIndices.length === 0) {
        matchedOptionIndices = findMatchingOptionIndicesCq(options, correctAnswer);
      }
      options.forEach((optText, oIdx) => {
        const optId = 'opt-' + qUid.toLowerCase() + '-' + String(oIdx + 1).padStart(2, '0');
        optionsData.push({ id: optId, text: optText });
        if(matchedOptionIndices.includes(oIdx)) {
          correctOptionIds.push(optId);
        }
      });
    }

    let truthValue = null;
    let acceptableAnswers = [];

    if (qType === 'true_false') {
      truthValue = (lowerAns === 'true' || lowerAns === 't' || lowerAns === '1') ? 1 : 0;
    } else if (qType === 'modified_true_false') {
      const isAnsFalse = lowerAns.startsWith('false') || lowerAns.includes('false') || lowerAns.startsWith('modified') || correctReplacement !== '';
      if (isAnsFalse) {
        truthValue = 0;
        if(!correctReplacement) {
          const mtfMatch = correctAnswer.match(/(?:false|modified|replace)\s*[\(\—\-\:\,]\s*([^)]*)\)?/i) || correctAnswer.match(/\(([^)]+)\)/);
          if (mtfMatch) {
            correctReplacement = mtfMatch[1].trim();
          } else {
            correctReplacement = correctAnswer.replace(/^(?:false|modified|replace)[\s\:\-\—\.\,]*/i, '').trim();
          }
        }
        correctAnswer = 'False' + (correctReplacement ? (' (' + correctReplacement + ')') : '');
      } else {
        truthValue = 1;
        correctReplacement = '';
        correctAnswer = 'True';
      }
    } else if (qType === 'identification') {
      if(correctAnswer) acceptableAnswers.push(correctAnswer.trim());
      const altParts = (correctAnswer || '').split(/[\/\|]|\bor\b/i).map(s => s.trim()).filter(Boolean);
      altParts.forEach(ap => {
        if (!acceptableAnswers.includes(ap)) acceptableAnswers.push(ap);
      });
    } else if (qType === 'enumeration') {
      if(answerItems.length > 0) {
        acceptableAnswers = answerItems;
      } else if(correctAnswer) {
        acceptableAnswers = correctAnswer.split(/[,;\n\r]+/).map(s => s.trim()).filter(Boolean);
      }
    }

    // Validation & pedagogical review tracking
    let requiresReview = false;
    let reviewReason = '';

    if(qType === 'multiple_choice') {
      if(options.length < 2) {
        requiresReview = true;
        reviewReason = 'Multiple-choice question requires at least 2 choices.';
      } else if(correctOptionIds.length === 0) {
        requiresReview = true;
        reviewReason = 'Answer key is missing or not matched. Click a choice below to set it.';
      }
    } else if(qType === 'multi_select') {
      if(options.length < 2) {
        requiresReview = true;
        reviewReason = 'Multi-select question requires at least 2 choices.';
      } else if(correctOptionIds.length === 0) {
        requiresReview = true;
        reviewReason = 'Answer key is missing or not matched. Click choices below to set them.';
      }
    } else if(qType === 'true_false') {
      if(truthValue === null || truthValue === undefined) {
        requiresReview = true;
        reviewReason = 'Please specify True or False.';
      }
    } else if(qType === 'modified_true_false') {
      if(truthValue === 0 && !correctReplacement) {
        requiresReview = true;
        reviewReason = 'Statement is False, but missing replacement concept.';
      }
    } else if(qType === 'identification') {
      if(!correctAnswer && acceptableAnswers.length === 0) {
        requiresReview = true;
        reviewReason = 'Missing correct answer for identification.';
      }
    }

    if(requiresReview) {
      cqParseWarnings.push({ qNum: qCounter, text: qStatement, reason: reviewReason });
    }

    cqQuestionsData.push({
      id: Date.now() + Math.random(),
      question_uid: qUid,
      question_type: qType,
      question_text: qStatement,
      options: options,
      options_data: optionsData,
      correct_option_ids: correctOptionIds,
      matching_pairs: matchingPairs,
      correct_answer: correctAnswer || (qType === 'essay' ? 'Teacher Grading / Rubric' : ''),
      truth_value: truthValue,
      correct_replacement: correctReplacement,
      acceptable_answers: acceptableAnswers,
      rubric_text: rubricText,
      rubric_json: rubricJson,
      points: points,
      topic: topic,
      explanation: explanation,
      requires_review: requiresReview,
      review_reason: reviewReason
    });
  });

  renderCqCards();
}

function changeCqCardType(idx, newType) {
  if(!cqQuestionsData[idx]) return;
  const q = cqQuestionsData[idx];
  q.question_type = newType;

  if(newType === 'modified_true_false' && (!q.points || q.points < 2)) q.points = 2;
  if(newType === 'enumeration' && (!q.points || q.points < 2)) q.points = (q.acceptable_answers && q.acceptable_answers.length > 0) ? q.acceptable_answers.length : 3;
  if(newType === 'essay' && (!q.points || q.points < 5)) q.points = 10;

  if(newType === 'modified_true_false') {
    if(q.truth_value === null || q.truth_value === undefined) {
      q.truth_value = (q.correct_answer && q.correct_answer.toLowerCase().includes('false')) ? 0 : 1;
    }
    if(q.truth_value === 0 && !q.correct_replacement && q.correct_answer) {
      const m = q.correct_answer.match(/(?:false|modified)\s*[\(\—\-\:\,]\s*([^)]*)\)?/i);
      if(m) q.correct_replacement = m[1].trim();
    }
  } else if(newType === 'true_false') {
    if(q.truth_value === null || q.truth_value === undefined) {
      q.truth_value = (q.correct_answer && q.correct_answer.toLowerCase().includes('false')) ? 0 : 1;
    }
  }

  // Re-check review status
  if(newType === 'multiple_choice' || newType === 'multi_select') {
    q.requires_review = (!q.correct_option_ids || q.correct_option_ids.length === 0 || !q.options_data || q.options_data.length < 2);
  } else {
    q.requires_review = false;
  }

  renderCqCards();
}

function setCqCardCorrectOption(qIdx, optId) {
  if(!cqQuestionsData[qIdx]) return;
  const q = cqQuestionsData[qIdx];
  if(q.question_type === 'multi_select') {
    if(!q.correct_option_ids) q.correct_option_ids = [];
    const pos = q.correct_option_ids.indexOf(optId);
    if(pos >= 0) {
      q.correct_option_ids.splice(pos, 1);
    } else {
      q.correct_option_ids.push(optId);
    }
    const selTexts = (q.options_data || []).filter(o => q.correct_option_ids.includes(o.id)).map(o => o.text);
    q.correct_answer = selTexts.join(', ');
  } else {
    q.correct_option_ids = [optId];
    const found = (q.options_data || []).find(o => o.id === optId);
    if(found) q.correct_answer = found.text;
  }

  q.requires_review = (!q.correct_option_ids || q.correct_option_ids.length === 0);
  q.review_reason = q.requires_review ? 'Please select at least one correct answer.' : '';
  cqParseWarnings = cqQuestionsData.filter(item => item.requires_review).map((item, i) => ({ qNum: i+1, text: item.question_text, reason: item.review_reason }));

  renderCqCards();
}

function renderCqCards() {
  const container = $('#cqCardsContainer');
  container.empty();

  let totalPoints = 0;

  if(cqQuestionsData.length === 0) {
    container.html(`
      <div class="cq-empty-preview">
        <div class="cq-empty-icon"><i class="fa fa-inbox"></i></div>
        <h4 class="cq-empty-title">No questions parsed yet</h4>
        <p class="cq-empty-desc">Type or paste questions on the left, or use the "Generate Quiz" tab to generate questions automatically from a module.</p>
      </div>
    `);
    $('#cqDetectedBadge').text('0 Questions Detected (0 pts)');
    return;
  }

  // Notification Banners for questions requiring review or unparsed blocks
  const reviewCount = cqQuestionsData.filter(q => q.requires_review).length;
  if(reviewCount > 0) {
    container.append(`
      <div id="cqReviewBanner" style="background:#fffbeb; border:1px solid #fde68a; border-radius:8px; padding:10px 14px; margin-bottom:12px; color:#92400e; font-size:12px;">
        <div style="font-weight:800; display:flex; align-items:center; gap:6px;">
          <i class="fa fa-exclamation-triangle" style="color:#d97706;"></i>
          <span>${reviewCount} Question(s) Require Review</span>
        </div>
        <div style="font-size:11.5px; margin-top:4px; color:#b45309; line-height:1.4;">
          Some questions need an answer key. Click on any choice directly on the cards below to set it as correct, or edit the text on the left.
        </div>
      </div>
    `);
  }

  if(cqUnparsedBlocks && cqUnparsedBlocks.length > 0) {
    container.append(`
      <div id="cqUnparsedBanner" style="background:#f8fafc; border:1px solid #cbd5e1; border-radius:8px; padding:8px 12px; margin-bottom:12px; color:#334155; font-size:11.5px;">
        <i class="fa fa-info-circle" style="color:#0284c7;"></i> <strong>Note:</strong> ${cqUnparsedBlocks.length} text entry could not be parsed as a question. Your original text remains completely safe and preserved in the editor.
      </div>
    `);
  }

  const typeTags = {
    multiple_choice: { label: 'Single MCQ', class: 'tag-mc', color: '#0e8a5f' },
    multi_select: { label: 'Multi-Select MCQ', class: 'tag-msq', color: '#0e8a5f' },
    true_false: { label: 'True / False', class: 'tag-tf', color: '#0e8a5f' },
    modified_true_false: { label: 'Modified T/F', class: 'tag-mtf', color: '#0e8a5f' },
    identification: { label: 'Identification', class: 'tag-id', color: '#0e8a5f' },
    enumeration: { label: 'Enumeration', class: 'tag-enum', color: '#0e8a5f' },
    matching: { label: 'Matching', class: 'tag-match', color: '#0e8a5f' },
    essay: { label: 'Essay', class: 'tag-essay', color: '#0e8a5f' }
  };

  cqQuestionsData.forEach((q, idx) => {
    const pts = parseFloat(q.points || 1);
    totalPoints += pts;
    const typeInfo = typeTags[q.question_type] || { label: q.question_type, color: '#0e8a5f', class: 'tag-id' };
    const qUid = q.question_uid || ('Q-' + (idx + 1));
    const bColor = q.requires_review ? '#f59e0b' : typeInfo.color;

    let bodyHtml = '';
    if(q.options_data && q.options_data.length > 0) {
      bodyHtml = '<div style="display:flex;flex-direction:column;gap:4px;margin-top:8px;">';
      q.options_data.forEach((opt, oIdx) => {
        const isCorr = (q.correct_option_ids && q.correct_option_ids.includes(opt.id));
        bodyHtml += `
          <div onclick="setCqCardCorrectOption(${idx}, '${opt.id}')" title="Click to set/toggle as correct answer" style="font-size:12px;padding:6px 10px;border-radius:6px;background:${isCorr ? '#ecfdf5' : '#ffffff'};border:1.5px solid ${isCorr ? '#0e8a5f' : '#cbd5e1'};color:#0f172a;display:flex;align-items:center;justify-content:space-between;cursor:pointer;user-select:none;transition:all .15s ease;">
            <span><strong style="color:${isCorr ? '#0e8a5f' : '#475569'};">${String.fromCharCode(65 + oIdx)}.</strong> ${escapeCqHtml(opt.text)}</span>
            ${isCorr ? '<span style="font-size:10.5px;font-weight:700;color:#0e8a5f;background:#d1fae5;padding:1px 6px;border-radius:4px;"><i class="fa fa-check"></i> Correct</span>' : '<span style="font-size:10px;color:#94a3b8;"><i class="fa fa-circle-o"></i> Select</span>'}
          </div>
        `;
      });
      bodyHtml += '</div>';
    } else if(q.options && q.options.length > 0) {
      bodyHtml = '<div style="display:flex;flex-direction:column;gap:4px;margin-top:8px;">';
      q.options.forEach((opt, oIdx) => {
        bodyHtml += `<div style="font-size:12px;padding:5px 10px;border-radius:6px;background:#ffffff;border:1px solid #cbd5e1;color:#0f172a;"><strong>${String.fromCharCode(65 + oIdx)}.</strong> ${escapeCqHtml(opt)}</div>`;
      });
      bodyHtml += '</div>';
    } else if(q.question_type === 'modified_true_false') {
      const isTruth = (q.truth_value === 1 || q.truth_value === '1' || (q.correct_answer && q.correct_answer.toLowerCase().trim() === 'true'));
      const repWord = q.correct_replacement || '';
      bodyHtml = `
        <div style="margin-top:8px;padding:8px 12px;border-radius:8px;border:1px solid ${isTruth ? '#0e8a5f' : '#000000'};background:#ffffff;">
          <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:6px;">
            <span style="font-size:12px;font-weight:700;color:${isTruth ? '#0e8a5f' : '#000000'};">
              <i class="fa ${isTruth ? 'fa-check-circle' : 'fa-times-circle'}"></i> ${isTruth ? 'Statement is TRUE (No Correction Required)' : 'Statement is FALSE (Modified Concept)'}
            </span>
            <span style="font-size:10px;font-weight:800;background:${isTruth ? '#0e8a5f' : '#000000'};color:#ffffff;padding:2px 8px;border-radius:4px;">
              ${isTruth ? '100% pts on "True"' : '50% False + 50% Replacement'}
            </span>
          </div>
          ${!isTruth && repWord ? `
            <div style="margin-top:4px;font-size:11.5px;color:#000000;">
              Expected Replacement: <strong style="color:#0e8a5f;background:#ffffff;padding:1px 6px;border-radius:4px;border:1px solid #0e8a5f;">${escapeCqHtml(repWord)}</strong>
            </div>
            <div style="font-size:11px;color:#555555;margin-top:2px;">
              Student selects <strong>False</strong> (50%) and inputs <strong>"${escapeCqHtml(repWord)}"</strong> (50%).
            </div>
          ` : (isTruth ? `
            <div style="font-size:11px;color:#0e8a5f;margin-top:2px;">
              Factually correct statement. Student selects <strong>True</strong> for full credit (${pts} pts).
            </div>
          ` : '')}
        </div>
      `;
    } else if(q.question_type === 'enumeration') {
      const items = (q.acceptable_answers && q.acceptable_answers.length > 0) ? q.acceptable_answers : (q.correct_answer ? q.correct_answer.split(/[,;\n]+/).map(s=>s.trim()).filter(Boolean) : []);
      if(items.length > 0) {
        bodyHtml = '<div style="margin-top:8px;"><div style="font-size:11px;font-weight:700;color:#0e8a5f;margin-bottom:4px;"><i class="fa fa-list-ol"></i> Accepted Items (' + items.length + '):</div><div style="display:flex;flex-wrap:wrap;gap:4px;">';
        items.forEach((item) => {
          bodyHtml += `<span style="font-size:11.5px;font-weight:600;background:#ffffff;color:#0e8a5f;border:1px solid #0e8a5f;padding:2px 8px;border-radius:6px;"><i class="fa fa-check"></i> ${escapeCqHtml(item)}</span>`;
        });
        bodyHtml += '</div></div>';
      }
    } else if(q.question_type === 'essay') {
      bodyHtml = `
        <div style="background:#ffffff;border:1px solid #0e8a5f;border-radius:6px;padding:8px 10px;font-size:11.5px;color:#0e8a5f;margin-top:8px;">
          <i class="fa fa-pencil"></i> <strong>Semantic AI Essay Grading:</strong> Graded against module concepts and rubric criteria.
        </div>
      `;
      if(q.rubric_text) {
        bodyHtml += `
          <div style="margin-top:6px;background:#ffffff;border:1px solid #e2e8f0;border-radius:6px;padding:6px 10px;font-size:11.5px;color:#0f172a;">
            <strong style="color:#0f172a;"><i class="fa fa-th-list"></i> Rubric Criteria:</strong> ${escapeCqHtml(q.rubric_text)}
          </div>
        `;
      }
    } else if(q.question_type === 'matching' && q.matching_pairs) {
      bodyHtml = '<div style="margin-top:8px;font-size:12px;background:#ffffff;border:1px solid #e2e8f0;border-radius:8px;padding:8px 10px;">';
      bodyHtml += '<div style="font-size:11px;font-weight:700;color:#0e8a5f;margin-bottom:4px;"><i class="fa fa-exchange"></i> Matched Pairs:</div>';
      q.matching_pairs.forEach(mp => {
        bodyHtml += `<div style="padding:2px 0;color:#0f172a;font-size:12px;"><strong>${escapeCqHtml(mp.col_a_text)}</strong> &rarr; <span style="color:#0e8a5f;font-weight:600;">${escapeCqHtml(mp.col_b_text)}</span></div>`;
      });
      bodyHtml += '</div>';
    }

    let answerDisplay = '';
    if(q.correct_answer && q.question_type !== 'modified_true_false' && q.question_type !== 'essay' && q.question_type !== 'enumeration') {
      answerDisplay = `<div style="margin-top:6px;font-size:12px;color:#0e8a5f;background:#ffffff;border:1px solid #0e8a5f;padding:4px 8px;border-radius:6px;display:inline-block;"><i class="fa fa-check-circle"></i> Ans: <strong>${escapeCqHtml(q.correct_answer)}</strong></div>`;
    }

    if(q.explanation) {
      answerDisplay += `<div style="margin-top:4px;font-size:11px;color:#64748b;line-height:1.4;"><i class="fa fa-info-circle" style="color:#0e8a5f;"></i> ${escapeCqHtml(q.explanation)}</div>`;
    }

    let reviewNoticeCard = '';
    if(q.requires_review) {
      reviewNoticeCard = `<div style="margin-bottom:8px;padding:6px 10px;background:#fffbeb;border:1px solid #fde68a;border-radius:6px;color:#b45309;font-size:11.5px;font-weight:700;"><i class="fa fa-exclamation-triangle"></i> Review Required: ${escapeCqHtml(q.review_reason || 'Please verify answer choices')}</div>`;
    }

    container.append(`
      <div class="cq-preview-card" style="background:#ffffff;border:1px solid ${q.requires_review ? '#fde68a' : '#e2e8f0'};border-left:5px solid ${bColor};border-radius:8px;padding:12px 14px;margin-bottom:10px;box-shadow:none;">
        ${reviewNoticeCard}
        <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:6px;">
          <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
            <span style="font-size:11px;font-weight:800;background:#0f172a;color:#ffffff;padding:2px 6px;border-radius:4px;">${qUid}</span>
            <select onchange="changeCqCardType(${idx}, this.value)" style="font-size:10.5px;font-weight:700;background:#ffffff;color:#0f172a;border:1px solid #e2e8f0;padding:2px 6px;border-radius:4px;cursor:pointer;outline:none;">
              <option value="multiple_choice" ${q.question_type==='multiple_choice'?'selected':''}>Single MCQ</option>
              <option value="multi_select" ${q.question_type==='multi_select'?'selected':''}>Multi-Select MCQ</option>
              <option value="true_false" ${q.question_type==='true_false'?'selected':''}>True / False</option>
              <option value="modified_true_false" ${q.question_type==='modified_true_false'?'selected':''}>Modified T/F</option>
              <option value="identification" ${q.question_type==='identification'?'selected':''}>Identification</option>
              <option value="enumeration" ${q.question_type==='enumeration'?'selected':''}>Enumeration</option>
              <option value="matching" ${q.question_type==='matching'?'selected':''}>Matching</option>
              <option value="essay" ${q.question_type==='essay'?'selected':''}>Essay</option>
            </select>
            <span style="font-size:10px;color:#64748b;background:#ffffff;padding:2px 6px;border-radius:4px;border:1px solid #e2e8f0;"><i class="fa fa-tag" style="color:#0e8a5f;"></i> ${escapeCqHtml(q.topic || 'General')}</span>
          </div>
          <div style="display:flex;align-items:center;gap:8px;">
            <span style="font-size:11.5px;font-weight:700;color:#000000;">${pts} pt${pts !== 1 ? 's' : ''}</span>
            <button type="button" class="btn btn-xs btn-default" onclick="deleteCqCard(${idx})" title="Remove question" style="border:none;color:#000000;font-size:14px;padding:0 4px;background:none;cursor:pointer;"><i class="fa fa-times"></i></button>
          </div>
        </div>
        <div style="font-size:13px;font-weight:700;color:#000000;line-height:1.4;">${escapeCqHtml(q.question_text)}</div>
        ${bodyHtml}
        ${answerDisplay}
      </div>
    `);
  });

  $('#cqDetectedBadge').text(`${cqQuestionsData.length} Questions Detected (${totalPoints} pts)`);
}

function deleteCqCard(idx) {
  cqQuestionsData.splice(idx, 1);
  cqParseWarnings = cqQuestionsData.filter(item => item.requires_review).map((item, i) => ({ qNum: i+1, text: item.question_text, reason: item.review_reason }));
  renderCqCards();
}

function escapeCqHtml(str) { return (str || '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;'); }

function proctorViolationLabel(type) {
  var map = {
    tab_switch: 'Tab switch',
    blur: 'Alt-Tab / focus lost',
    alt_tab: 'Alt+Tab',
    fullscreen_exit: 'Left fullscreen',
    esc: 'Escape key',
    screenshot: 'Screenshot',
    devtools: 'Developer tools',
    shortcut: 'Blocked shortcut',
    reload: 'Reload attempt',
    fullscreen: 'F11 fullscreen'
  };
  var t = (type || '').toLowerCase();
  return map[t] || (t ? t.replace(/_/g, ' ') : 'Alert');
}

function renderProctorViolationLogHtml(logs, compact) {
  var list = Array.isArray(logs) ? logs : [];
  var ts = parseInt((arguments.length > 2 ? arguments[2] : 0), 10) || 0;
  var sw = parseInt((arguments.length > 3 ? arguments[3] : 0), 10) || 0;
  var fs = parseInt((arguments.length > 4 ? arguments[4] : 0), 10) || 0;
  if (!list.length && (ts > 0 || sw > 0 || fs > 0)) {
    var legacy = [];
    for (var i = 0; i < sw; i++) legacy.push({ violation_type: 'tab_switch', reason: 'Tab switch / focus lost (legacy count)' });
    for (var j = 0; j < fs; j++) legacy.push({ violation_type: 'fullscreen_exit', reason: 'Fullscreen exit (legacy count)' });
    list = legacy;
  }
  if (!list.length) {
    return compact
      ? '<span style="color:#94a3b8;font-size:11px;font-weight:600;">None</span>'
      : '';
  }
  if (compact) {
    var chips = list.map(function(v, idx) {
      var lbl = proctorViolationLabel(v.violation_type);
      return '<span title="' + escapeCqHtml(v.reason || lbl) + '" style="display:inline-flex;align-items:center;gap:4px;background:#fee2e2;color:#991b1b;border:1px solid #fca5a5;padding:2px 8px;border-radius:6px;font-size:10px;font-weight:700;margin:2px 4px 2px 0;white-space:nowrap;"><i class="fa fa-exclamation-circle"></i> ' + escapeCqHtml(lbl) + ' #' + (idx + 1) + '</span>';
    }).join('');
    return '<div style="max-width:220px;line-height:1.5;">' + chips + '</div>';
  }
  var rows = list.map(function(v, idx) {
    var lbl = proctorViolationLabel(v.violation_type);
    var when = v.created_at ? escapeCqHtml(String(v.created_at)) : '';
    return '<li style="margin-bottom:8px;font-size:12.5px;color:#334155;line-height:1.45;"><strong style="color:#991b1b;">' + (idx + 1) + '. ' + escapeCqHtml(lbl) + '</strong>'
      + (when ? ' <span style="color:#64748b;font-size:11px;">(' + when + ')</span>' : '')
      + '<div style="color:#475569;margin-top:2px;">' + escapeCqHtml(v.reason || lbl) + '</div></li>';
  }).join('');
  return '<div style="background:#fff5f5;border:1px solid #fecaca;border-radius:10px;padding:12px 14px;margin-top:10px;text-align:left;">'
    + '<div style="font-size:12px;font-weight:800;color:#991b1b;margin-bottom:8px;"><i class="fa fa-shield"></i> Anti-Cheat Log (' + list.length + ')</div>'
    + '<ul style="margin:0;padding-left:18px;">' + rows + '</ul></div>';
}

function handleCqFileSelect(files) {
  const file = files[0];
  if(!file) return;
  const reader = new FileReader();
  reader.onload = function(e) {
    $('#cqPasteArea').val(e.target.result);
    updateCqEditorStats();
    parseAndPreviewCq();
    switchCqTab('paste');
  };
  reader.readAsText(file);
}

function swapCqPanes() {
  $('.cq-main-row').toggleClass('cq-row-swapped');
}

function toggleCqFullscreenModal() {
  $('#createQuizModal .modal-dialog').toggleClass('cq-modal-windowed');
  const isWindowed = $('#createQuizModal .modal-dialog').hasClass('cq-modal-windowed');
  $('#cqFsIcon').attr('class', isWindowed ? 'fa fa-arrows-alt' : 'fa fa-compress');
}

function submitCqQuiz() {
  let title = $('#cqQuizTitle').val() ? $('#cqQuizTitle').val().trim() : '';
  const term = $('#cqQuizTerm').val() || 'midterm';
  const timeLimit = parseInt($('#cqQuizTimeLimit').val()) || 0;
  const classId = parseInt($('#cqQuizClass').val()) || 0;
  const moduleId = parseInt($('#cqQuizModule').val() || $('#cqAiSelectModule').val()) || 0;
  const sq = $('#cqShuffleQuestions').is(':checked') ? 1 : 0;
  const sa = ($('#cqShuffleAnswers').length === 0 || $('#cqShuffleAnswers').is(':checked')) ? 1 : 0;
  const sm = $('#cqShuffleMatching').is(':checked') ? 1 : 0;
  const stf = $('#cqShuffleTF').is(':checked') ? 1 : 0;
  const randStudent = $('#cqRandomizeStudent').is(':checked') ? 1 : 0;
  const msScoring = $('#cqMultiSelectScoring').val() || 'partial_credit';

  if(!title) {
    alert('Please enter a Quiz Title.');
    $('#cqQuizTitle').focus();
    return;
  }

  // Auto-parse textarea if questions array is currently empty
  if(cqQuestionsData.length === 0) {
    var rawText = ($('#cqPasteArea').val() || '').trim();
    if(!rawText && $('#cqAiPasteArea').val()) {
      rawText = ($('#cqAiPasteArea').val() || '').trim();
    }
    if(rawText) {
      parseAndPreviewCq(rawText);
    }
  }

  if(cqQuestionsData.length === 0) {
    alert('Please enter or paste at least one question in the editor, or click "Parse & Preview Questions".');
    return;
  }

  var unreviewed = cqQuestionsData.filter(function(q){ return q.requires_review; });
  if(unreviewed.length > 0) {
    var conf = confirm('Notice: ' + unreviewed.length + ' question(s) require review (e.g., missing answer key). Would you like to proceed and save anyway?');
    if(!conf) return;
  }

  const payload = {
    action: 'create',
    class_id: classId,
    module_id: moduleId,
    module_version: '1.0',
    title: title,
    instructions: '',
    time_limit: timeLimit,
    due_date: '',
    start_date: '',
    shuffle_questions: sq,
    shuffle_answers: sa,
    shuffle_matching: sm,
    shuffle_tf: stf,
    randomize_student: randStudent,
    multi_select_scoring_mode: msScoring,
    term: term,
    questions: JSON.stringify(cqQuestionsData)
  };

  const btn = $('#cqBtnSubmit');
  if(btn.length) btn.prop('disabled', true).html('<i class="fa fa-spinner fa-spin"></i> Saving Quiz...');

  $.post(QUIZ_HANDLER_URL, payload, function(res) {
    if(typeof res === 'string') {
      try { res = JSON.parse(res.trim()); } catch(e){}
    }
    if(res && res.success) {
      alert('Quiz created successfully with full AI, Seed Shuffle & Rubrics support!');
      location.reload();
    } else {
      alert(res && res.msg ? res.msg : 'Error saving quiz.');
      if(btn.length) btn.prop('disabled', false).html('<i class="fa fa-floppy-o"></i> Create Quiz');
    }
  }, 'json').fail(function(xhr, status, error){
    var rawText = xhr.responseText ? xhr.responseText.trim() : '';
    try {
      var parsed = JSON.parse(rawText);
      if(parsed && parsed.success) {
        alert('Quiz created successfully!');
        location.reload();
        return;
      } else if(parsed && parsed.msg) {
        alert(parsed.msg);
        if(btn.length) btn.prop('disabled', false).html('<i class="fa fa-floppy-o"></i> Create Quiz');
        return;
      }
    } catch(e){}
    alert('Request failed: ' + (rawText || error || 'Network error'));
    if(btn.length) btn.prop('disabled', false).html('<i class="fa fa-floppy-o"></i> Create Quiz');
  });
}

var currentActiveQuizId = 0;

// Global helper functions for resolving option choices & boolean answers
function normalizeChoice(val, opts, optsData){
  if(val === undefined || val === null) return { index: -1, letter: '', text: '' };
  var str = String(val).trim();
  if(!str) return { index: -1, letter: '', text: '' };
  var strLower = str.toLowerCase();

  // 1. Check options_data for exact or case-insensitive ID match (e.g. "opt-mcq-001-04")
  if(optsData && Array.isArray(optsData) && optsData.length){
    for(var d = 0; d < optsData.length; d++){
      var item = optsData[d];
      if(!item) continue;
      var dId = (typeof item === 'object' && item.id) ? String(item.id).trim() : '';
      var dText = (typeof item === 'object' && item.text !== undefined) ? String(item.text).trim() : (typeof item === 'string' ? item.trim() : '');
      if(dId && (dId === str || dId.toLowerCase() === strLower)){
        var optTxt = (opts && opts[d] !== undefined) ? opts[d] : dText;
        return { index: d, letter: String.fromCharCode(65 + d), text: optTxt };
      }
    }
  }

  // 2. Check if val matches positional format "opt-N" or "opt_N"
  var optNumMatch = str.match(/^opt[\-_](\d+)$/i);
  if(optNumMatch){
    var pIdx = parseInt(optNumMatch[1], 10);
    if(opts && opts[pIdx] !== undefined){
      return { index: pIdx, letter: String.fromCharCode(65 + pIdx), text: opts[pIdx] };
    }
    if(optsData && optsData[pIdx] !== undefined){
      var pText = (typeof optsData[pIdx] === 'object' && optsData[pIdx].text) ? optsData[pIdx].text : optsData[pIdx];
      return { index: pIdx, letter: String.fromCharCode(65 + pIdx), text: pText };
    }
  }

  // 3. If single letter A-Z
  if(str.length === 1 && /^[a-zA-Z]$/.test(str)){
    var idx = str.toUpperCase().charCodeAt(0) - 65;
    if(opts && opts[idx] !== undefined){
      return { index: idx, letter: str.toUpperCase(), text: opts[idx] };
    }
    if(optsData && optsData[idx] !== undefined){
      var oText = (typeof optsData[idx] === 'object' && optsData[idx].text) ? optsData[idx].text : optsData[idx];
      return { index: idx, letter: str.toUpperCase(), text: oText };
    }
  }

  // 4. If starts with letter prefix like "C. Heart", "C) Heart", "C: Heart", "C - Heart"
  var letterPrefixMatch = str.match(/^([a-zA-Z])[\.\)\:\-\s]+(.*)$/);
  if(letterPrefixMatch){
    var letChar = letterPrefixMatch[1].toUpperCase();
    var letIdx = letChar.charCodeAt(0) - 65;
    if(opts && opts[letIdx] !== undefined){
      return { index: letIdx, letter: letChar, text: opts[letIdx] };
    }
    if(optsData && optsData[letIdx] !== undefined){
      var lText = (typeof optsData[letIdx] === 'object' && optsData[letIdx].text) ? optsData[letIdx].text : optsData[letIdx];
      return { index: letIdx, letter: letChar, text: lText };
    }
  }

  // 5. If number 0, 1, 2... or 1, 2, 3...
  if(/^\d+$/.test(str)){
    var num = parseInt(str, 10);
    if(opts && opts[num] !== undefined){
      return { index: num, letter: String.fromCharCode(65 + num), text: opts[num] };
    }
    if(opts && opts[num - 1] !== undefined){
      return { index: num - 1, letter: String.fromCharCode(65 + num - 1), text: opts[num - 1] };
    }
  }

  // 6. Exact, trimmed, or stripped prefix match with option text or options_data text
  var cleanVal = strLower.replace(/^[a-zA-Z0-9][\.\)\:\-\s]+/i, '').trim();
  if(opts && opts.length){
    for(var i = 0; i < opts.length; i++){
      var optStr = String(opts[i]).trim().toLowerCase();
      var cleanOpt = optStr.replace(/^[a-zA-Z0-9][\.\)\:\-\s]+/i, '').trim();
      if(optStr === strLower || cleanOpt === cleanVal || cleanOpt === strLower || optStr === cleanVal){
        return { index: i, letter: String.fromCharCode(65 + i), text: opts[i] };
      }
    }
  }
  if(optsData && Array.isArray(optsData) && optsData.length){
    for(var j = 0; j < optsData.length; j++){
      var dText2 = (typeof optsData[j] === 'object' && optsData[j].text !== undefined) ? String(optsData[j].text).trim().toLowerCase() : '';
      var cleanDText = dText2.replace(/^[a-zA-Z0-9][\.\)\:\-\s]+/i, '').trim();
      if(dText2 && (dText2 === strLower || cleanDText === cleanVal || cleanDText === strLower || dText2 === cleanVal)){
        var optTxt2 = (opts && opts[j] !== undefined) ? opts[j] : (optsData[j].text || '');
        return { index: j, letter: String.fromCharCode(65 + j), text: optTxt2 };
      }
    }
  }

  return { index: -1, letter: '', text: str };
}

function switchSubModalTab(tab){
  if(tab === 'submissions'){
    $('#tabQuestionsView').hide();
    $('#tabSubmissionsView').show();
    $('#btnTabQuestions').css({ background:'#e2e8f0', color:'#475569' });
    $('#btnTabSubmissions').css({ background:'#4f46e5', color:'#fff' });
  } else {
    $('#tabSubmissionsView').hide();
    $('#tabQuestionsView').show();
    $('#btnTabSubmissions').css({ background:'#e2e8f0', color:'#475569' });
    $('#btnTabQuestions').css({ background:'#4f46e5', color:'#fff' });
  }
}

function allowStudentRetake(quizId, studentCode, studentName){
  var displayName = studentName || studentCode;
  if(!confirm('Allow ' + displayName + ' (' + studentCode + ') to retake this quiz?\n\nThis will reset ONLY this student\'s submission and attempt records so they can take the quiz again.\n(Other students will remain submitted.)')){
    return;
  }
  $.post(QUIZ_HANDLER_URL, { action: 'allow_retake', quiz_id: quizId, student_code: studentCode }, function(res){
    if(typeof res === 'string'){ try { res = JSON.parse(res.trim()); } catch(e){} }
    if(res && res.success){
      alert(res.msg || 'Quiz attempt has been reset for ' + displayName + '. Only this student can now retake the quiz.');
      if(currentActiveQuizId) viewSubmissions(currentActiveQuizId);
      $('#studentAnswersModal').modal('hide');
    } else {
      alert((res && res.msg) ? res.msg : 'Failed to reset quiz attempt.');
    }
  }, 'json').fail(function(){
    alert('Network error while resetting quiz attempt.');
  });
}

function normalizeBool(val){
  if(!val) return '';
  var s = String(val).trim().toLowerCase();
  if(s === 't' || s === 'true' || s === '1') return 'true';
  if(s === 'f' || s === 'false' || s === '0') return 'false';
  return s;
}

function viewSubmissions(quizId) {
  currentActiveQuizId = quizId;
  $('.modal-backdrop').remove();
  $('body').addClass('no-dark-backdrop');
  $('#quizQuestionsContainer').html('<div style="text-align:center;padding:40px;color:#94a3b8;"><i class="fa fa-spinner fa-spin fa-2x"></i><p style="margin-top:10px;font-size:13.5px;font-weight:600;">Loading questions & correct answers...</p></div>');
  $('#quizSubmissionsContainer').html('<div style="text-align:center;padding:40px;color:#94a3b8;"><i class="fa fa-spinner fa-spin fa-2x"></i><p style="margin-top:10px;font-size:13.5px;font-weight:600;">Loading submissions...</p></div>');
  $('#quizQuestionsStats').empty();
  switchSubModalTab('questions');
  $('#submissionsModal').modal('show');

  $.post(QUIZ_HANDLER_URL, { action: 'get_submissions', quiz_id: quizId }, function(res) {
    if(typeof res === 'string'){ try { res = JSON.parse(res.trim()); } catch(e){} }
    if(!res || !res.success) {
      $('#quizQuestionsContainer').html('<div class="alert alert-danger" style="margin:20px;">' + (res && res.msg ? res.msg : 'Failed to fetch quiz details') + '</div>');
      return;
    }
    var qTitle = (res.quiz && res.quiz.title) ? res.quiz.title : 'Quiz';
    $('#subModalTitle').html('<i class="fa fa-list-alt" style="color:#60a5fa;"></i> ' + escapeCqHtml(qTitle) + ' &bull; Questions & Answer Key');

    var questions = res.questions || [];
    var subs = res.submissions || [];
    $('#subCountBadge').text(subs.length);

    // ── RENDER QUESTIONS & CORRECT ANSWERS ──
    var totalPoints = 0;
    questions.forEach(function(q){ totalPoints += parseFloat(q.points || 1); });

    var qStatsHtml = `
      <div style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:14px 18px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;box-shadow:0 1px 3px rgba(0,0,0,0.03);">
        <div style="display:flex;align-items:center;gap:14px;flex-wrap:wrap;">
          <div><span style="font-size:11px;color:#64748b;text-transform:uppercase;font-weight:700;display:block;">Questions</span><strong style="font-size:18px;color:#0f172a;">${questions.length}</strong></div>
          <div style="width:1px;height:28px;background:#e2e8f0;"></div>
          <div><span style="font-size:11px;color:#64748b;text-transform:uppercase;font-weight:700;display:block;">Total Points</span><strong style="font-size:18px;color:#4f46e5;">${totalPoints} pts</strong></div>
        </div>
        <div>
          <span style="background:#dcfce7;color:#15803d;border:1px solid #86efac;padding:5px 12px;border-radius:8px;font-size:12px;font-weight:700;display:inline-flex;align-items:center;gap:5px;">
            <i class="fa fa-key"></i> Correct Answer Key
          </span>
        </div>
      </div>
    `;
    $('#quizQuestionsStats').html(qStatsHtml);

    var qListHtml = '';
    if(questions.length === 0){
      qListHtml = '<div class="alert alert-info" style="margin:10px 0;">No questions created for this quiz yet.</div>';
    } else {
      questions.forEach(function(q, idx){
        var typeFormatted = (q.question_type || 'multiple_choice').replace(/_/g, ' ').toUpperCase();
        var topicTag = (q.topic && q.topic !== 'General') ? `<span style="background:#e0f2fe;color:#0369a1;padding:2px 8px;border-radius:4px;font-size:10.5px;font-weight:700;"><i class="fa fa-tag"></i> ${escapeCqHtml(q.topic)}</span>` : '';
        var corr = q.correct_answer ? String(q.correct_answer).trim() : '';

        var answerBlock = '';
        if(q.question_type === 'multiple_choice' && q.options && q.options.length){
          var resC = normalizeChoice(corr, q.options, q.options_data);
          var corrOptIds = Array.isArray(q.correct_option_ids) ? q.correct_option_ids : [];
          var optDataList = q.options_data || [];
          answerBlock = '<div style="display:flex;flex-direction:column;gap:6px;margin-top:10px;">';
          q.options.forEach(function(opt, optIdx){
            var realOptId = (optDataList[optIdx] && optDataList[optIdx].id) ? String(optDataList[optIdx].id).trim() : ('opt-' + optIdx);
            var letter = String.fromCharCode(65 + optIdx);
            var cleanOpt = String(opt).trim().toLowerCase().replace(/^[a-zA-Z0-9][\.\)\:\-\s]+/i, '');
            var cleanCorr = corr.toLowerCase().replace(/^[a-zA-Z0-9][\.\)\:\-\s]+/i, '');
            var isCorrect = (
              resC.index === optIdx ||
              (realOptId && corrOptIds.indexOf(realOptId) !== -1) ||
              corrOptIds.indexOf('opt-' + optIdx) !== -1 ||
              corrOptIds.indexOf(String(optIdx)) !== -1 ||
              (resC.index === -1 && (cleanCorr === cleanOpt || corr.toLowerCase() === String(opt).trim().toLowerCase()))
            );

            var optStyle = isCorrect
              ? 'background:#f0fdf4;border:2px solid #22c55e;color:#14532d;font-weight:700;'
              : 'background:#f8fafc;border:1px solid #e2e8f0;color:#334155;';
            var optTag = isCorrect
              ? '<span style="color:#15803d;background:#dcfce7;border:1px solid #86efac;padding:3px 10px;border-radius:6px;font-size:11px;font-weight:800;margin-left:auto;"><i class="fa fa-check-circle"></i> Correct Answer</span>'
              : '';

            answerBlock += `
              <div style="${optStyle}padding:9px 14px;border-radius:8px;font-size:13px;display:flex;align-items:center;gap:8px;">
                <span style="font-weight:800;width:22px;color:#0f172a;">${letter}.</span>
                <span style="flex:1;">${escapeCqHtml(opt)}</span>
                ${optTag}
              </div>
            `;
          });
          answerBlock += '</div>';
        } else if(q.question_type === 'true_false'){
          var tfOpts = ['True', 'False'];
          var normC = normalizeBool(corr);

          answerBlock = '<div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-top:10px;">';
          tfOpts.forEach(function(opt){
            var isCorrect = (normC === opt.toLowerCase());
            var optStyle = isCorrect
              ? 'background:#f0fdf4;border:2px solid #22c55e;color:#14532d;font-weight:700;'
              : 'background:#f8fafc;border:1px solid #e2e8f0;color:#334155;';
            var tag = isCorrect
              ? '<div style="font-size:11px;font-weight:800;color:#15803d;margin-top:4px;"><i class="fa fa-check-circle"></i> Correct Answer</div>'
              : '';

            answerBlock += `
              <div style="${optStyle}padding:12px 14px;border-radius:8px;text-align:center;">
                <strong style="font-size:14px;display:block;">${opt}</strong>${tag}
              </div>
            `;
          });
          answerBlock += '</div>';
        } else if(q.question_type === 'modified_true_false'){
          var isTruth = (q.truth_value == 1 || (corr && corr.toLowerCase().trim() === 'true') || (!corr.toLowerCase().includes('false') && !q.correct_replacement));
          var repWord = q.correct_replacement || (corr.match(/(?:false|modified)\s*[\(\—\-\:\,]\s*([^)]*)\)?/i) ? corr.match(/(?:false|modified)\s*[\(\—\-\:\,]\s*([^)]*)\)?/i)[1].trim() : '');

          answerBlock = `
            <div style="margin-top:10px;background:${isTruth ? '#f0fdf4' : '#fff1f2'};border:1.5px solid ${isTruth ? '#22c55e' : '#f43f5e'};border-radius:8px;padding:12px 14px;font-size:13px;">
              <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;">
                <div style="display:flex;align-items:center;gap:8px;">
                  <i class="fa ${isTruth ? 'fa-check-circle' : 'fa-times-circle'}" style="color:${isTruth ? '#16a34a' : '#e11d48'};font-size:16px;"></i>
                  <span style="font-weight:800;color:${isTruth ? '#14532d' : '#881337'};">
                    ${isTruth ? 'Truth Value: TRUE (Statement is factually correct)' : 'Truth Value: FALSE (Statement is modified)'}
                  </span>
                </div>
                <span style="background:${isTruth ? '#22c55e' : '#e11d48'};color:#fff;padding:3px 10px;border-radius:6px;font-size:11px;font-weight:800;">
                  <i class="fa fa-key"></i> ${isTruth ? 'ANSWER: TRUE' : 'FALSE & CORRECTION'}
                </span>
              </div>
              ${!isTruth ? `
                <div style="margin-top:8px;padding-top:8px;border-top:1px solid #fecdd3;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:6px;font-size:12.5px;">
                  <div>
                    <strong style="color:#9f1239;">Correct Replacement Concept:</strong>
                    <span style="background:#fff;border:1.5px solid #fda4af;padding:3px 10px;border-radius:6px;color:#e11d48;font-weight:800;margin-left:4px;">${escapeCqHtml(repWord || corr)}</span>
                  </div>
                  <span style="font-size:11px;color:#9f1239;font-weight:600;"><i class="fa fa-balance-scale"></i> Split Scoring: 50% for "False" + 50% for exact replacement</span>
                </div>
              ` : `
                <div style="margin-top:6px;font-size:11.5px;color:#15803d;">
                  <i class="fa fa-info-circle"></i> Student receives full credit (${q.points} pts) by selecting <strong>True</strong>. No replacement word needed.
                </div>
              `}
            </div>
          `;
        } else if(q.question_type === 'essay'){
          answerBlock = `
            <div style="margin-top:10px;background:#fffbeb;border:1.5px solid #f59e0b;color:#92400e;padding:12px 14px;border-radius:8px;font-size:13px;">
              <i class="fa fa-pencil" style="margin-right:6px;"></i> <strong>Subjective / Essay Question</strong> &bull; Graded manually by teacher
            </div>
          `;
        } else if(q.question_type === 'matching' || (q.matching_pairs && q.matching_pairs.length > 0)){
          var pairs = q.matching_pairs || [];
          answerBlock = '<div style="margin-top:10px;display:flex;flex-direction:column;gap:6px;">';
          if(pairs.length > 0){
            pairs.forEach(function(p, pIdx){
              var aText = p.col_a_text || p.item_text || ('Item ' + (pIdx+1));
              var bText = p.col_b_text || p.target_text || ('Definition ' + (pIdx+1));
              answerBlock += `
                <div style="background:#f0fdf4;border:1px solid #86efac;padding:8px 12px;border-radius:8px;font-size:12.5px;display:flex;align-items:center;justify-content:space-between;gap:10px;">
                  <div>
                    <span style="font-weight:700;color:#0f172a;"><span style="color:#64748b;margin-right:4px;">${pIdx+1}.</span> ${escapeCqHtml(aText)}</span>
                  </div>
                  <div style="display:flex;align-items:center;gap:6px;">
                    <i class="fa fa-arrow-right" style="color:#10b981;font-size:11px;"></i>
                    <span style="background:#fff;border:1.5px solid #22c55e;color:#15803d;font-weight:800;padding:3px 12px;border-radius:6px;">${escapeCqHtml(bText)}</span>
                  </div>
                </div>
              `;
            });
          } else {
            answerBlock += `
              <div style="background:#f0fdf4;border:1.5px solid #22c55e;color:#15803d;padding:12px 14px;border-radius:8px;font-size:13px;display:flex;align-items:center;justify-content:space-between;">
                <div>
                  <i class="fa fa-check-circle" style="color:#16a34a;font-size:16px;margin-right:6px;"></i>
                  <strong style="color:#14532d;">Correct Pairs:</strong>
                  <span style="background:#fff;border:1px solid #86efac;padding:4px 12px;border-radius:6px;color:#15803d;font-weight:800;margin-left:6px;font-size:13.5px;">${escapeCqHtml(corr || '(None)')}</span>
                </div>
                <span style="background:#22c55e;color:#fff;padding:3px 10px;border-radius:6px;font-size:11px;font-weight:800;"><i class="fa fa-check"></i> ANSWER KEY</span>
              </div>
            `;
          }
          answerBlock += '</div>';
        } else {
          answerBlock = `
            <div style="margin-top:10px;background:#f0fdf4;border:1.5px solid #22c55e;color:#15803d;padding:12px 14px;border-radius:8px;font-size:13px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;">
              <div>
                <i class="fa fa-check-circle" style="color:#16a34a;font-size:16px;margin-right:6px;"></i>
                <strong style="color:#14532d;">Correct Answer:</strong>
                <span style="background:#fff;border:1px solid #86efac;padding:4px 12px;border-radius:6px;color:#15803d;font-weight:800;margin-left:6px;font-size:13.5px;">${escapeCqHtml(corr || '(None)')}</span>
              </div>
              <span style="background:#22c55e;color:#fff;padding:3px 10px;border-radius:6px;font-size:11px;font-weight:800;"><i class="fa fa-check"></i> ANSWER KEY</span>
            </div>
          `;
        }

        qListHtml += `
          <div style="background:#fff;border:1.5px solid #e2e8f0;border-left:5px solid #4f46e5;border-radius:12px;padding:16px;box-shadow:0 1px 3px rgba(0,0,0,0.03);">
            <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;margin-bottom:8px;">
              <div style="display:flex;align-items:center;gap:6px;">
                <span style="font-size:12px;font-weight:800;color:#0f172a;background:#f1f5f9;padding:2px 8px;border-radius:6px;">#${idx+1}</span>
                <span style="font-size:10px;font-weight:800;color:#4f46e5;background:#e0e7ff;padding:2px 8px;border-radius:4px;text-transform:uppercase;">${typeFormatted}</span>
                ${topicTag}
              </div>
              <span style="background:#f1f5f9;color:#334155;border:1px solid #e2e8f0;padding:2px 8px;border-radius:6px;font-size:11px;font-weight:700;">
                <i class="fa fa-trophy" style="color:#f59e0b;"></i> ${q.points} pt${parseFloat(q.points)!==1?'s':''}
              </span>
            </div>
            <div style="font-size:13.5px;font-weight:700;color:#0f172a;line-height:1.4;margin-bottom:6px;">
              ${escapeCqHtml(q.question_text)}
            </div>
            ${answerBlock}
          </div>
        `;
      });
    }
    $('#quizQuestionsContainer').html(qListHtml);

    // ── RENDER SUBMISSIONS TABLE ──
    var isAllReleased = parseInt(res.quiz.scores_released || 0) === 1;
    var releaseBtnHtml = isAllReleased 
      ? `<button type="button" class="btn btn-sm" onclick="toggleQuizScoresRelease('${quizId}', 1)" style="background:#f1f5f9;color:#475569;border:1.5px solid #cbd5e1;font-weight:700;border-radius:8px;padding:7px 14px;cursor:pointer;"><i class="fa fa-eye-slash"></i> Hide Scores from Students</button>`
      : `<button type="button" class="btn btn-sm" onclick="toggleQuizScoresRelease('${quizId}', 0)" style="background:linear-gradient(135deg,#059669,#10b981);color:#fff;border:none;font-weight:700;border-radius:8px;padding:7px 14px;cursor:pointer;box-shadow:0 3px 10px rgba(16,185,129,0.3);"><i class="fa fa-paper-plane"></i> Verify &amp; Release All Scores to Students</button>`;

    var releaseBannerHtml = `
      <div style="background:#fff;border:1.5px solid ${isAllReleased ? '#86efac' : '#fde68a'};border-radius:12px;padding:14px 18px;margin-bottom:14px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;box-shadow:0 1px 3px rgba(0,0,0,0.03);">
        <div>
          <div style="display:flex;align-items:center;gap:8px;">
            <strong style="font-size:13px;color:#0f172a;"><i class="fa fa-shield" style="color:#6366f1;"></i> Student Score Visibility:</strong>
            ${isAllReleased 
              ? '<span style="background:#dcfce7;color:#15803d;border:1px solid #86efac;padding:3px 10px;border-radius:6px;font-size:11.5px;font-weight:800;"><i class="fa fa-check-circle"></i> Scores &amp; AI Feedback Released to Students</span>' 
              : '<span style="background:#fffbeb;color:#b45309;border:1px solid #fde68a;padding:3px 10px;border-radius:6px;font-size:11.5px;font-weight:800;"><i class="fa fa-clock-o"></i> Scores Hidden (Pending Teacher Verification)</span>'}
          </div>
          <div style="font-size:11.5px;color:#64748b;margin-top:4px;">
            ${isAllReleased ? 'Students in this class can view their individual quiz scores and AI educational feedback.' : 'Students cannot see their quiz scores or AI tutor feedback until you verify and release them.'}
          </div>
        </div>
        <div>
          ${releaseBtnHtml}
        </div>
      </div>
    `;

    var subHtml = releaseBannerHtml;
    if(subs.length === 0){
      subHtml += '<div class="alert alert-info" style="margin:10px 0;"><i class="fa fa-info-circle"></i> No students have submitted this quiz yet.</div>';
    } else {
      subHtml += `
        <div class="table-responsive" style="border:1px solid #e2e8f0;border-radius:12px;overflow:hidden;box-shadow:0 1px 3px rgba(0,0,0,0.03);">
          <table class="table table-hover" style="margin:0;background:#fff;">
            <thead style="background:#f8fafc;color:#475569;font-weight:700;border-bottom:1px solid #e2e8f0;">
              <tr>
                <th style="padding:12px 14px;">Student Name</th>
                <th style="padding:12px 10px;">ID Number</th>
                <th style="padding:12px 10px;">Score</th>
                <th style="padding:12px 10px;text-align:center;">Percentage</th>
                <th style="padding:12px 10px;text-align:center;">Status</th>
                <th style="padding:12px 10px;min-width:180px;">Anti-Cheat Log</th>
                <th style="padding:12px 10px;">Submitted Date</th>
                <th style="padding:12px 14px;text-align:right;">Actions</th>
              </tr>
            </thead>
            <tbody>
      `;

      subs.forEach(function(s){
        var scoreVal = parseFloat(s.score || 0);
        var totalPts = parseFloat(s.total_points || 0);
        var pct = parseFloat(s.percentage || 0);
        var pctBg = (pct >= 75) ? '#dcfce7' : ((pct >= 60) ? '#fef3c7' : '#fee2e2');
        var pctColor = (pct >= 75) ? '#15803d' : ((pct >= 60) ? '#b45309' : '#dc2626');
        var sName = escapeCqHtml(s.first_name + ' ' + s.last_name);
        var sCode = escapeCqHtml(s.user_code || s.student_code);
        var isSubReleased = (parseInt(s.is_released || 0) === 1 || isAllReleased);
        var releaseBadge = isSubReleased 
          ? '<span style="background:#dcfce7;color:#15803d;padding:3px 8px;border-radius:6px;font-size:11px;font-weight:800;white-space:nowrap;"><i class="fa fa-check-circle"></i> Sent</span>'
          : '<span style="background:#fffbeb;color:#b45309;padding:3px 8px;border-radius:6px;font-size:11px;font-weight:800;white-space:nowrap;"><i class="fa fa-clock-o"></i> Pending</span>';

        var sendBtn = (!isSubReleased) 
          ? `<button type="button" class="btn btn-xs" onclick="releaseStudentScore('${quizId}','${escapeCqAttr(s.user_code || s.student_code)}')" style="background:#0284c7;color:#fff;border-radius:6px;font-weight:700;padding:5px 10px;border:none;" title="Verify and send score & feedback to this student"><i class="fa fa-paper-plane"></i> Send Score</button>`
          : '';
        var proctorHtml = renderProctorViolationLogHtml(s.violation_log || [], true, 0, parseInt(s.tab_switches || 0, 10), parseInt(s.fullscreen_exits || 0, 10));

        subHtml += `
          <tr style="border-bottom:1px solid #f1f5f9;">
            <td style="padding:12px 14px;font-weight:700;color:#0f172a;">
              <i class="fa fa-user-circle" style="color:#6366f1;margin-right:6px;"></i> ${sName}
            </td>
            <td style="padding:12px 10px;color:#64748b;font-weight:600;">${sCode}</td>
            <td style="padding:12px 10px;font-weight:700;color:#0f172a;">${scoreVal.toFixed(1)} / ${totalPts}</td>
            <td style="padding:12px 10px;text-align:center;">
              <span style="background:${pctBg};color:${pctColor};padding:3px 8px;border-radius:6px;font-size:11.5px;font-weight:800;">${pct}%</span>
            </td>
            <td style="padding:12px 10px;text-align:center;">
              ${releaseBadge}
            </td>
            <td style="padding:12px 10px;vertical-align:top;">${proctorHtml}</td>
            <td style="padding:12px 10px;color:#64748b;font-size:12px;">${escapeCqHtml(s.submitted_at)}</td>
            <td style="padding:12px 14px;text-align:right;">
              <div style="display:inline-flex;align-items:center;gap:6px;">
                ${sendBtn}
                <button type="button" class="btn btn-xs" onclick="viewStudentAnswers('${quizId}','${escapeCqAttr(s.user_code || s.student_code)}')" style="background:#4f46e5;color:#fff;border-radius:6px;font-weight:700;padding:5px 10px;border:none;">
                  <i class="fa fa-eye"></i> View Answers
                </button>
                <button type="button" class="btn btn-xs" onclick="allowStudentRetake('${quizId}','${escapeCqAttr(s.user_code || s.student_code)}','${escapeCqAttr(s.first_name + ' ' + s.last_name)}')" style="background:#d97706;color:#fff;border-radius:6px;font-weight:700;padding:5px 10px;border:none;" title="Allow ONLY this student to retake the quiz">
                  <i class="fa fa-refresh"></i> Allow Retake
                </button>
              </div>
            </td>
          </tr>
        `;
      });

      subHtml += '</tbody></table></div>';
    }
    $('#quizSubmissionsContainer').html(subHtml);
  }, 'json');
}

function viewStudentAnswers(quizId, studentCode) {
  $('#saQuestionsList').html('<div style="text-align:center;padding:40px;color:#64748b;"><i class="fa fa-spinner fa-spin fa-2x"></i><p style="margin-top:10px;">Loading student answers...</p></div>');
  $('#submissionsModal').modal('hide');
  $('#studentAnswersModal').modal('show');

  $.post(QUIZ_HANDLER_URL, {
    action: 'get_student_answers',
    quiz_id: quizId,
    student_code: studentCode
  }, function(res) {
    if(typeof res === 'string'){ try { res = JSON.parse(res.trim()); } catch(e){} }
    if(!res || !res.success) {
      $('#saQuestionsList').html('<div class="alert alert-danger" style="margin:20px;">' + (res && res.msg ? res.msg : 'Failed to load student answers') + '</div>');
      return;
    }

    const pct = parseFloat(res.percentage || 0);
    let pctBadge = 'label-success';
    if(pct < 60) pctBadge = 'label-danger';
    else if(pct < 75) pctBadge = 'label-warning';

    let acAlert = '';
    if((res.violation_log && res.violation_log.length) || res.tab_switches > 0 || res.fullscreen_exits > 0) {
      var logCount = (res.violation_log && res.violation_log.length) ? res.violation_log.length : (parseInt(res.tab_switches || 0, 10) + parseInt(res.fullscreen_exits || 0, 10));
      acAlert = `<span style="background:#fee2e2;color:#991b1b;border:1px solid #fca5a5;padding:4px 10px;border-radius:6px;font-size:11px;font-weight:700;"><i class="fa fa-exclamation-triangle"></i> ${logCount} anti-cheat event(s)</span>`;
    }
    var acLogBlock = renderProctorViolationLogHtml(res.violation_log || [], false, 0, parseInt(res.tab_switches || 0, 10), parseInt(res.fullscreen_exits || 0, 10));

    const qList = res.questions || [];
    let correctCount = 0, wrongCount = 0, manualCount = 0;
    qList.forEach(q => {
      if(q.is_correct === true) correctCount++;
      else if(q.is_correct === false) wrongCount++;
      else manualCount++;
    });

    $('#saStudentHeader').html(`
      <div>
        <h4 style="margin:0 0 4px 0;font-weight:800;color:#0f172a;font-size:15px;display:flex;align-items:center;gap:8px;">
          <i class="fa fa-user-circle" style="color:#4f46e5;font-size:18px;"></i> ${escapeCqHtml(res.student_name)}
        </h4>
        <span style="font-size:12px;color:#64748b;">ID: <strong style="color:#0f172a;">${escapeCqHtml(res.student_code)}</strong> &bull; Quiz: <strong style="color:#0f172a;">${escapeCqHtml(res.quiz_title)}</strong></span>
      </div>
      <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
        <div style="display:flex;align-items:center;gap:6px;">
          <span id="saCorrectCountBadge" style="background:#dcfce7;color:#15803d;border:1px solid #86efac;padding:4px 10px;border-radius:6px;font-size:12px;font-weight:800;"><i class="fa fa-check"></i> ${correctCount} Correct</span>
          <span id="saWrongCountBadge" style="background:#fee2e2;color:#991b1b;border:1px solid #fca5a5;padding:4px 10px;border-radius:6px;font-size:12px;font-weight:800;"><i class="fa fa-times"></i> ${wrongCount} Wrong</span>
        </div>
        ${acAlert}
        <span id="saScoreDisplay" class="label ${pctBadge}" style="font-size:13px;padding:6px 12px;border-radius:8px;">
          Score: <strong id="saTotalEarned">${res.score}</strong> / <span id="saTotalPossible">${res.total_points}</span> (<span id="saTotalPct">${pct}</span>%)
        </span>
        <button type="button" onclick="releaseStudentScore(currentActiveQuizId, '${escapeCqAttr(res.student_code)}')" style="background:#0284c7;color:#fff;border:none;border-radius:8px;padding:6px 12px;font-size:12px;font-weight:700;display:inline-flex;align-items:center;gap:6px;cursor:pointer;box-shadow:0 2px 4px rgba(2,132,199,0.25);" title="Verify and release score to this student">
          <i class="fa fa-paper-plane"></i> Send Score to Student
        </button>
        <button type="button" onclick="allowStudentRetake(currentActiveQuizId, '${escapeCqAttr(res.student_code)}', '${escapeCqAttr(res.student_name)}')" style="background:#d97706;color:#fff;border:none;border-radius:8px;padding:6px 12px;font-size:12px;font-weight:700;display:inline-flex;align-items:center;gap:6px;cursor:pointer;box-shadow:0 2px 4px rgba(217,119,6,0.25);" title="Reset ONLY this student's submission to allow retake">
          <i class="fa fa-refresh"></i> Allow Retake
        </button>
      </div>
      <div style="margin-top:10px;text-align:right;">
        <span style="font-size:11px;color:#64748b;background:#f1f5f9;border:1px solid #e2e8f0;padding:6px 10px;border-radius:8px;font-weight:600;">
          <i class="fa fa-calendar"></i> ${res.submitted_at}
        </span>
      </div>
      ${acLogBlock}
    `);

    // Helper functions for formatting answers
    function formatAnswerText(rawVal, options, type, pairs, optionsData){
      if(rawVal === undefined || rawVal === null || rawVal === '') return '(No answer submitted)';
      var optData = optionsData || [];

      // Multi-select: answer can be array OR object {"a-1":"opt-id","a-2":"opt-id"}
      if(type === 'multi_select' || type === 'multiple_answers'){
        var ids = [];
        if(Array.isArray(rawVal)){
          ids = rawVal;
        } else if(rawVal && typeof rawVal === 'object'){
          ids = Object.values(rawVal);
        } else if(typeof rawVal === 'string' && rawVal.trim()){
          try {
            var p = JSON.parse(rawVal.trim());
            if(Array.isArray(p)) ids = p;
            else if(p && typeof p === 'object') ids = Object.values(p);
          } catch(e){ ids = rawVal.split(',').map(function(s){ return s.trim(); }); }
        }
        if(ids.length === 0) return '(No answer submitted)';
        return ids.map(function(id){ return resolveOptId(id, options, optData); }).join(', ');
      }

      if(Array.isArray(rawVal)){
        if(rawVal.length === 0) return '(No answer submitted)';
        return rawVal.map(function(item){ return formatSingleAnswer(item, options, optData); }).join(', ');
      }

      if(typeof rawVal === 'string' && (rawVal.trim().startsWith('[') || rawVal.trim().startsWith('{'))){
        try {
          var parsed = JSON.parse(rawVal.trim());
          if(Array.isArray(parsed)){
            if(parsed.length === 0) return '(No answer submitted)';
            return parsed.map(function(item){ return formatSingleAnswer(item, options, optData); }).join(', ');
          }
          if(typeof parsed === 'object' && parsed !== null){
            // Modified true/false object
            if(parsed.truth !== undefined || parsed.correction !== undefined){
              var t = parsed.truth ? String(parsed.truth).toUpperCase() : '';
              var c = parsed.correction ? (' — ' + parsed.correction) : '';
              return t + c;
            }
            // Matching type object
            if(pairs && pairs.length){
              var pairOutputs = [];
              pairs.forEach(function(pair, pIdx){
                var aId = pair.col_a_id || ('a-' + (pIdx + 1));
                var aText = pair.col_a_text || ('Item ' + (pIdx + 1));
                var aNum = String(aId).replace('a-', '');
                var studentChoiceBId = parsed[aId] !== undefined ? parsed[aId] : (parsed[aNum] !== undefined ? parsed[aNum] : (parsed[pIdx] !== undefined ? parsed[pIdx] : ''));
                var bText = '';
                if(studentChoiceBId){
                  for(var k = 0; k < pairs.length; k++){
                    if(pairs[k].col_b_id === studentChoiceBId || ('b-' + pairs[k].col_b_id) === studentChoiceBId || pairs[k].col_b_text === studentChoiceBId || String.fromCharCode(65 + k) === studentChoiceBId){
                      bText = pairs[k].col_b_text;
                      break;
                    }
                  }
                  if(!bText) bText = studentChoiceBId;
                }
                pairOutputs.push((pIdx + 1) + '. ' + aText + ' → ' + (bText || '(No match)'));
              });
              if(pairOutputs.length > 0) return pairOutputs.join('\n');
            }
            var parts = Object.values(parsed);
            return parts.map(function(v){ return String(v); }).join(', ');
          }
        } catch(e){}
      }

      // Modified true/false stored as "True" or "False — correction"
      if(typeof rawVal === 'string'){
        return rawVal;
      }

      if(typeof rawVal === 'object' && rawVal !== null){
        // Object (not array) — extract values
        var vals = Object.values(rawVal);
        return vals.map(function(v){ return String(v); }).join(', ');
      }

      return formatSingleAnswer(rawVal, options, optData);
    }

    function resolveOptId(optId, options, optData){
      var s = String(optId || '').trim();
      if(!s) return '';
      // Try to find in options_data by ID
      if(optData && optData.length){
        for(var i=0; i<optData.length; i++){
          if(optData[i] && optData[i].id === s){
            return String.fromCharCode(65 + i) + '. ' + optData[i].text;
          }
        }
      }
      // Fallback to formatSingleAnswer
      return formatSingleAnswer(s, options, optData);
    }

    function formatSingleAnswer(val, options, optData){
      if(val === undefined || val === null || val === '') return '';
      var s = String(val).trim();
      // Try options_data first (real IDs like "opt-msq-001-01")
      if(optData && optData.length){
        for(var di=0; di<optData.length; di++){
          if(optData[di] && optData[di].id === s){
            return String.fromCharCode(65 + di) + '. ' + optData[di].text;
          }
        }
      }
      // Try positional match "opt-N"
      if(options && options.length){
        var match = s.match(/^opt-(\d+)$/i);
        if(match){
          var idx = parseInt(match[1]);
          if(options[idx] !== undefined){
            return String.fromCharCode(65 + idx) + '. ' + options[idx];
          }
        }
        for(var i=0; i<options.length; i++){
          if(options[i].toLowerCase() === s.toLowerCase()){
            return String.fromCharCode(65 + i) + '. ' + options[i];
          }
        }
      }
      return s;
    }

    function normChoice(val, opts, optsData){
      return normalizeChoice(val, opts, optsData);
    }

    function normBool(val){
      if(!val) return '';
      const s = String(val).trim().toLowerCase();
      if(s === 't' || s === 'true' || s === '1') return 'true';
      if(s === 'f' || s === 'false' || s === '0') return 'false';
      return s;
    }

    // Render Question Cards
    let qHtml = '';
    if(qList.length === 0) {
      qHtml = '<div class="alert alert-info">No questions found for this quiz.</div>';
    } else {
      qList.forEach((q, idx) => {
        const isCorrect = q.is_correct;
        const typeFormatted = (q.question_type || 'multiple_choice').replace(/_/g, ' ').toUpperCase();
        const given = formatAnswerText(q.given_answer, q.options, q.question_type, q.matching_pairs, q.options_data);
        const correct = q.correct_answer ? String(q.correct_answer).trim() : '';
        
        let statusBadge = '';
        let cardBorder = '#e2e8f0';
        let cardLeft = '5px solid #e2e8f0';
        if(isCorrect === true) {
          statusBadge = `<span style="background:#dcfce7;color:#15803d;border:1px solid #86efac;padding:4px 10px;border-radius:6px;font-size:11.5px;font-weight:800;display:inline-flex;align-items:center;gap:4px;"><i class="fa fa-check-circle" style="color:#16a34a;"></i> CORRECT (+${q.earned_points !== undefined ? q.earned_points : q.points}/${q.points} pts)</span>`;
          cardBorder = '#86efac';
          cardLeft = '5px solid #22c55e';
        } else if(isCorrect === false) {
          statusBadge = `<span style="background:#fee2e2;color:#991b1b;border:1px solid #fca5a5;padding:4px 10px;border-radius:6px;font-size:11.5px;font-weight:800;display:inline-flex;align-items:center;gap:4px;"><i class="fa fa-times-circle" style="color:#dc2626;"></i> WRONG (${q.earned_points !== undefined ? q.earned_points : 0}/${q.points} pts)</span>`;
          cardBorder = '#fca5a5';
          cardLeft = '5px solid #ef4444';
        } else {
          statusBadge = `<span style="background:#fef3c7;color:#92400e;border:1px solid #fde68a;padding:4px 10px;border-radius:6px;font-size:11.5px;font-weight:800;display:inline-flex;align-items:center;gap:4px;"><i class="fa fa-pencil"></i> MANUAL GRADING (${q.points} pts)</span>`;
          cardBorder = '#fde68a';
          cardLeft = '5px solid #f59e0b';
        }

        const topicTag = q.topic && q.topic !== 'General' ? `<span style="background:#e0f2fe;color:#0369a1;padding:2px 7px;border-radius:4px;font-size:10.5px;font-weight:600;"><i class="fa fa-tag"></i> ${escapeCqHtml(q.topic)}</span>` : '';

        let answerContent = '';
        if(q.question_type === 'multiple_choice' && ((q.options && q.options.length > 0) || (q.options_data && q.options_data.length > 0))) {
          const optsList = (q.options && q.options.length) ? q.options : (q.options_data ? q.options_data.map(o => (typeof o === 'object' && o.text) ? o.text : String(o)) : []);
          const optDataList = q.options_data || [];
          const corrOptIds = Array.isArray(q.correct_option_ids) ? q.correct_option_ids : [];

          // Unpack raw given answer
          let rawG = q.given_answer;
          if(Array.isArray(rawG)){
            rawG = rawG.length > 0 ? rawG[0] : '';
          } else if(rawG && typeof rawG === 'object'){
            const oVals = Object.values(rawG);
            rawG = oVals.length > 0 ? oVals[0] : '';
          } else if(typeof rawG === 'string' && (rawG.trim().startsWith('[') || rawG.trim().startsWith('{'))){
            try {
              const p = JSON.parse(rawG.trim());
              if(Array.isArray(p)) rawG = p.length > 0 ? p[0] : '';
              else if(p && typeof p === 'object'){ const pv = Object.values(p); rawG = pv.length > 0 ? pv[0] : ''; }
            } catch(e){}
          }

          const rawGStr = (rawG !== undefined && rawG !== null) ? String(rawG).trim() : '';
          const hasStudentAnswer = (rawGStr !== '');
          const resG = normalizeChoice(rawGStr, optsList, optDataList);
          const resC = normalizeChoice(correct, optsList, optDataList);
          const cleanRawG = rawGStr.toLowerCase().replace(/^[a-zA-Z0-9][\.\)\:\-\s]+/i, '').trim();
          const cleanCorr = correct.toLowerCase().replace(/^[a-zA-Z0-9][\.\)\:\-\s]+/i, '').trim();

          let anyStudentPickMatched = false;

          answerContent = '<div style="display:flex;flex-direction:column;gap:6px;margin-top:10px;">';
          optsList.forEach((opt, optIdx) => {
            const realOptId = (optDataList[optIdx] && optDataList[optIdx].id) ? String(optDataList[optIdx].id).trim() : ('opt-' + optIdx);
            const letter = String.fromCharCode(65 + optIdx);
            const optStr = String(opt).trim();
            const cleanOpt = optStr.toLowerCase().replace(/^[a-zA-Z0-9][\.\)\:\-\s]+/i, '').trim();

            let isStudentPick = false;
            if(hasStudentAnswer){
              if(resG.index === optIdx){
                isStudentPick = true;
              } else if(realOptId && (rawGStr.toLowerCase() === realOptId.toLowerCase())){
                isStudentPick = true;
              } else if(cleanRawG && cleanOpt && (cleanRawG === cleanOpt)){
                isStudentPick = true;
              } else if(rawGStr.toLowerCase() === optStr.toLowerCase()){
                isStudentPick = true;
              } else if(rawGStr.toLowerCase() === ('opt-' + optIdx) || rawGStr.toLowerCase() === ('opt_' + optIdx) || rawGStr === String(optIdx)){
                isStudentPick = true;
              }
            }
            if(isStudentPick) anyStudentPickMatched = true;

            let isCorrectPick = false;
            if(resC.index === optIdx){
              isCorrectPick = true;
            } else if(realOptId && corrOptIds.indexOf(realOptId) !== -1){
              isCorrectPick = true;
            } else if(corrOptIds.indexOf('opt-' + optIdx) !== -1 || corrOptIds.indexOf('opt_' + optIdx) !== -1 || corrOptIds.indexOf(String(optIdx)) !== -1){
              isCorrectPick = true;
            } else if(cleanCorr && cleanOpt && (cleanCorr === cleanOpt)){
              isCorrectPick = true;
            } else if(correct.toLowerCase() === optStr.toLowerCase()){
              isCorrectPick = true;
            }

            let optStyle = 'background:#f8fafc;border:1px solid #e2e8f0;color:#334155;';
            let optTag = '';

            if(isStudentPick && isCorrectPick) {
              optStyle = 'background:#f0fdf4;border:2px solid #22c55e;color:#14532d;font-weight:700;';
              optTag = '<span style="color:#15803d;background:#dcfce7;border:1px solid #86efac;padding:3px 8px;border-radius:6px;font-size:11px;font-weight:800;margin-left:auto;"><i class="fa fa-check-circle"></i> Student Answer (Correct)</span>';
            } else if(isStudentPick && !isCorrectPick) {
              optStyle = 'background:#fef2f2;border:2px solid #ef4444;color:#7f1d1d;font-weight:700;';
              optTag = '<span style="color:#991b1b;background:#fee2e2;border:1px solid #fca5a5;padding:3px 8px;border-radius:6px;font-size:11px;font-weight:800;margin-left:auto;"><i class="fa fa-times-circle"></i> Student Answer (Wrong)</span>';
            } else if(isCorrectPick) {
              optStyle = 'background:#f0fdf4;border:2px dashed #22c55e;color:#15803d;font-weight:700;';
              optTag = '<span style="color:#15803d;background:#dcfce7;border:1px solid #86efac;padding:3px 8px;border-radius:6px;font-size:11px;font-weight:800;margin-left:auto;"><i class="fa fa-check"></i> Correct Answer</span>';
            }

            answerContent += `
              <div style="${optStyle}padding:9px 14px;border-radius:8px;font-size:13px;display:flex;align-items:center;gap:8px;">
                <span style="font-weight:700;width:22px;color:#0f172a;">${letter}.</span>
                <span style="flex:1;">${escapeCqHtml(opt)}</span>
                ${optTag}
              </div>
            `;
          });
          answerContent += '</div>';

          if(!hasStudentAnswer){
            answerContent += '<div style="margin-top:6px;padding:6px 10px;border-radius:6px;background:#fef2f2;border:1px solid #fecaca;color:#991b1b;font-size:11.5px;font-weight:700;display:flex;align-items:center;gap:6px;"><i class="fa fa-exclamation-circle"></i> Student did not answer this question (No answer submitted)</div>';
          } else if(!anyStudentPickMatched){
            answerContent += `<div style="margin-top:6px;padding:6px 10px;border-radius:6px;background:#fffbeb;border:1px solid #fde68a;color:#92400e;font-size:11.5px;font-weight:700;display:flex;align-items:center;gap:6px;"><i class="fa fa-info-circle"></i> <strong>Student Submitted Answer:</strong> <span>${escapeCqHtml(given || rawGStr)}</span></div>`;
          }
        } else if((q.question_type === 'multi_select' || q.question_type === 'multiple_answers') && ((q.options && q.options.length > 0) || (q.options_data && q.options_data.length > 0))) {
          // Extract selected option IDs — handles both array format AND object format {"a-1":"opt-id",...}
          var selArr = [];
          if(Array.isArray(q.given_answer)){
            selArr = q.given_answer;
          } else if(q.given_answer && typeof q.given_answer === 'object'){
            selArr = Object.values(q.given_answer);
          } else if(typeof q.given_answer === 'string' && q.given_answer.trim()){
            try {
              var parsedG = JSON.parse(q.given_answer.trim());
              if(Array.isArray(parsedG)) selArr = parsedG;
              else if(parsedG && typeof parsedG === 'object') selArr = Object.values(parsedG);
              else selArr = [q.given_answer];
            } catch(e){ selArr = [q.given_answer]; }
          }
          var selArrLower = selArr.map(s => String(s).trim().toLowerCase());
          var hasSelections = selArr.length > 0;
          var corrOptIds = Array.isArray(q.correct_option_ids) ? q.correct_option_ids : [];
          var optDataList = q.options_data || [];
          var optsList = (q.options && q.options.length) ? q.options : optDataList.map(o => (typeof o === 'object' && o.text) ? o.text : String(o));

          // If corrOptIds is empty, check comma-separated correct_answer (e.g. "A, C, D" or "Red, Blue")
          var parsedCorrIds = corrOptIds.slice();
          if(parsedCorrIds.length === 0 && correct){
            var cParts = correct.split(',').map(s => s.trim());
            cParts.forEach(cp => {
              var nc = normalizeChoice(cp, optsList, optDataList);
              if(nc.index >= 0){
                var rId = (optDataList[nc.index] && optDataList[nc.index].id) ? optDataList[nc.index].id : ('opt-' + nc.index);
                if(parsedCorrIds.indexOf(rId) === -1) parsedCorrIds.push(rId);
              }
            });
          }

          answerContent = '<div style="display:flex;flex-direction:column;gap:6px;margin-top:10px;">';
          optsList.forEach(function(opt, optIdx){
            var realOptId = (optDataList[optIdx] && optDataList[optIdx].id) ? optDataList[optIdx].id : ('opt-' + optIdx);
            var letter = String.fromCharCode(65 + optIdx);
            var optStr = String(opt).trim();
            var cleanOpt = optStr.toLowerCase().replace(/^[a-zA-Z0-9][\.\)\:\-\s]+/i, '').trim();

            var isStudentPick = hasSelections && (
              selArrLower.indexOf(String(realOptId).toLowerCase()) !== -1 ||
              selArrLower.indexOf(('opt-' + optIdx).toLowerCase()) !== -1 ||
              selArrLower.indexOf(('opt_' + optIdx).toLowerCase()) !== -1 ||
              selArrLower.indexOf(String(optIdx)) !== -1 ||
              selArrLower.indexOf(optStr.toLowerCase()) !== -1 ||
              (cleanOpt && selArrLower.indexOf(cleanOpt) !== -1)
            );

            var isCorrectPick = (
              parsedCorrIds.indexOf(realOptId) !== -1 ||
              parsedCorrIds.indexOf('opt-' + optIdx) !== -1 ||
              parsedCorrIds.indexOf('opt_' + optIdx) !== -1 ||
              parsedCorrIds.indexOf(String(optIdx)) !== -1 ||
              parsedCorrIds.indexOf(optStr) !== -1 ||
              (cleanOpt && parsedCorrIds.indexOf(cleanOpt) !== -1)
            );

            var optStyle = 'background:#f8fafc;border:1px solid #e2e8f0;color:#334155;';
            var optTag = '';

            if(isStudentPick && isCorrectPick) {
              optStyle = 'background:#f0fdf4;border:2px solid #22c55e;color:#14532d;font-weight:700;';
              optTag = '<span style="color:#15803d;background:#dcfce7;border:1px solid #86efac;padding:3px 8px;border-radius:6px;font-size:11px;font-weight:800;margin-left:auto;"><i class="fa fa-check-square"></i> Selected (Correct)</span>';
            } else if(isStudentPick && !isCorrectPick) {
              optStyle = 'background:#fef2f2;border:2px solid #ef4444;color:#7f1d1d;font-weight:700;';
              optTag = '<span style="color:#991b1b;background:#fee2e2;border:1px solid #fca5a5;padding:3px 8px;border-radius:6px;font-size:11px;font-weight:800;margin-left:auto;"><i class="fa fa-times-circle"></i> Selected (Wrong)</span>';
            } else if(isCorrectPick) {
              optStyle = 'background:#f0fdf4;border:2px dashed #22c55e;color:#15803d;font-weight:700;';
              optTag = '<span style="color:#15803d;background:#dcfce7;border:1px solid #86efac;padding:3px 8px;border-radius:6px;font-size:11px;font-weight:800;margin-left:auto;"><i class="fa fa-check"></i> Expected Selection</span>';
            }

            answerContent += `
              <div style="${optStyle}padding:9px 14px;border-radius:8px;font-size:13px;display:flex;align-items:center;gap:8px;">
                <span style="font-weight:700;width:22px;color:#0f172a;">${letter}.</span>
                <span style="flex:1;">${escapeCqHtml(opt)}</span>
                ${optTag}
              </div>
            `;
          });
          answerContent += '</div>';

          if(!hasSelections){
            answerContent += '<div style="margin-top:6px;padding:6px 10px;border-radius:6px;background:#fef2f2;border:1px solid #fecaca;color:#991b1b;font-size:11.5px;font-weight:700;display:flex;align-items:center;gap:6px;"><i class="fa fa-exclamation-circle"></i> Student did not select any options (No answer submitted)</div>';
          }
        } else if(q.question_type === 'true_false') {
          const tfOpts = ['True', 'False'];
          const normG = normBool(q.given_answer);
          let normC = normBool(correct);
          if(!normC && q.truth_value !== undefined && q.truth_value !== null){
            normC = (q.truth_value === 1 || q.truth_value === '1') ? 'true' : 'false';
          }
          const hasTfAnswer = (normG === 'true' || normG === 'false');

          answerContent = '<div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-top:10px;">';
          tfOpts.forEach(opt => {
            const key = opt.toLowerCase();
            const isStudentPick = (normG === key);
            const isCorrectPick = (normC === key);

            let bg = '#f8fafc', clr = '#334155', bdr = '1px solid #e2e8f0', tag = '';
            if(isStudentPick && isCorrectPick) {
              bg = '#f0fdf4'; clr = '#14532d'; bdr = '2px solid #22c55e';
              tag = '<div style="font-size:11px;font-weight:800;color:#15803d;margin-top:4px;"><i class="fa fa-check-circle"></i> Student Answer (Correct)</div>';
            } else if(isStudentPick && !isCorrectPick) {
              bg = '#fef2f2'; clr = '#7f1d1d'; bdr = '2px solid #ef4444';
              tag = '<div style="font-size:11px;font-weight:800;color:#991b1b;margin-top:4px;"><i class="fa fa-times-circle"></i> Student Answer (Wrong)</div>';
            } else if(isCorrectPick) {
              bg = '#f0fdf4'; clr = '#15803d'; bdr = '2px dashed #22c55e';
              tag = '<div style="font-size:11px;font-weight:800;color:#15803d;margin-top:4px;"><i class="fa fa-check"></i> Correct Answer</div>';
            }

            answerContent += `
              <div style="padding:12px 14px;border-radius:8px;background:${bg};color:${clr};border:${bdr};text-align:center;">
                <strong style="font-size:14px;display:block;">${opt}</strong>${tag}
              </div>
            `;
          });
          answerContent += '</div>';

          if(!hasTfAnswer){
            answerContent += '<div style="margin-top:6px;padding:6px 10px;border-radius:6px;background:#fef2f2;border:1px solid #fecaca;color:#991b1b;font-size:11.5px;font-weight:700;display:flex;align-items:center;gap:6px;"><i class="fa fa-exclamation-circle"></i> Student did not answer this question (No answer submitted)</div>';
          }
        } else if(q.question_type === 'essay') {
          const aiScore = q.ai_score !== undefined ? q.ai_score : (q.earned_points || 0);
          const aiFb = q.ai_feedback || q.feedback || 'Evaluated against module learning concepts and rubric.';
          const tScore = (q.teacher_score !== null && q.teacher_score !== undefined) ? q.teacher_score : aiScore;
          const tFb = q.teacher_feedback || '';
          const hasOverride = (q.teacher_score !== null && q.teacher_score !== undefined);

          let rubricHtml = '';
          if(q.rubric_scores && typeof q.rubric_scores === 'object') {
            rubricHtml = '<div style="margin-top:8px;padding-top:8px;border-top:1px dashed #fde68a;"><div style="font-weight:700;font-size:11px;color:#92400e;margin-bottom:4px;text-transform:uppercase;">Rubric Breakdown:</div><div style="display:flex;flex-wrap:wrap;gap:6px;">';
            for(let crit in q.rubric_scores) {
              rubricHtml += `<span style="background:#fff;border:1px solid #fde68a;padding:2px 8px;border-radius:4px;font-size:11px;color:#78350f;"><strong>${escapeCqHtml(crit)}:</strong> ${q.rubric_scores[crit]} pts</span>`;
            }
            rubricHtml += '</div></div>';
          }

          answerContent = `
            <div style="margin-top:10px;background:#fffbeb;border:1.5px solid #f59e0b;color:#92400e;padding:14px;border-radius:10px;font-size:13px;">
              <div style="font-weight:700;margin-bottom:6px;"><i class="fa fa-pencil" style="margin-right:6px;"></i> Student Written Response:</div>
              <div style="background:#fff;border:1px solid #fde68a;padding:12px;border-radius:8px;white-space:pre-wrap;color:#1e293b;font-size:13px;line-height:1.5;margin-bottom:12px;">${escapeCqHtml(q.given_answer || '(No response submitted)')}</div>
              
              <div style="background:#eff6ff;border:1px solid #bfdbfe;border-radius:8px;padding:12px;margin-bottom:12px;">
                <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:4px;">
                  <strong style="color:#1e40af;font-size:12.5px;"><i class="fa fa-magic" style="color:#2563eb;"></i> AI Semantic Evaluation</strong>
                  <span style="background:#dbeafe;color:#1d4ed8;font-weight:800;padding:2px 8px;border-radius:6px;font-size:11.5px;">AI Score: ${aiScore} / ${q.points} pts</span>
                </div>
                <p style="margin:0;font-size:12px;color:#1e3a8a;line-height:1.4;">${escapeCqHtml(aiFb)}</p>
                ${rubricHtml}
              </div>

              <!-- Teacher Override Form -->
              <div style="background:#fff;border:1px solid #e2e8f0;border-radius:8px;padding:12px;">
                <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:8px;">
                  <strong style="color:#0f172a;font-size:12.5px;"><i class="fa fa-sliders" style="color:#7c3aed;"></i> Teacher Grade & Feedback Override</strong>
                  ${hasOverride ? '<span style="background:#dcfce7;color:#15803d;padding:2px 8px;border-radius:4px;font-size:10.5px;font-weight:700;"><i class="fa fa-check"></i> Teacher Overridden</span>' : '<span style="color:#64748b;font-size:11px;">(100% Teacher Authority)</span>'}
                </div>
                <div class="cl-override-grid" style="display:grid;grid-template-columns:120px 1fr auto;gap:10px;align-items:center;">
                  <div>
                    <label style="font-size:11px;color:#64748b;font-weight:700;display:block;margin-bottom:2px;">Final Score</label>
                    <input type="number" step="0.5" min="0" max="${q.points}" id="overrideScore_${q.id}" value="${tScore}" class="form-control input-sm" style="font-weight:800;font-size:13px;border-radius:6px;">
                  </div>
                  <div>
                    <label style="font-size:11px;color:#64748b;font-weight:700;display:block;margin-bottom:2px;">Teacher Feedback / Notes to Student</label>
                    <input type="text" id="overrideFb_${q.id}" value="${escapeCqAttr(tFb)}" placeholder="Add remarks or feedback..." class="form-control input-sm" style="border-radius:6px;font-size:12px;">
                  </div>
                  <div style="padding-top:16px;">
                    <button type="button" class="btn btn-sm btn-primary" style="background:#4f46e5;border:none;border-radius:6px;font-weight:700;" onclick="saveEssayOverride(${res.submission_id || 0}, ${q.id}, ${quizId}, '${studentCode}')">
                      <i class="fa fa-save"></i> Save Override
                    </button>
                  </div>
                </div>
              </div>
            </div>
          `;
        } else if(q.question_type === 'matching' || (q.matching_pairs && q.matching_pairs.length > 0)) {
          const pairs = q.matching_pairs || [];
          let givenMap = {};
          try {
            givenMap = (typeof q.given_answer === 'object' && q.given_answer !== null) ? q.given_answer : JSON.parse(q.given_answer || '{}');
          } catch(e){ givenMap = {}; }

          answerContent = '<div style="margin-top:10px;display:flex;flex-direction:column;gap:6px;">';
          if(pairs.length > 0) {
            pairs.forEach((p, pIdx) => {
              const aId = p.col_a_id || ('a-' + (pIdx+1));
              const aText = p.col_a_text || ('Item ' + (pIdx+1));
              const aNum = String(aId).replace('a-', '');
              const targetBId = p.col_b_id || '';
              const targetBIdClean = String(targetBId).replace(/^b\-/i, '').toLowerCase();
              const targetBText = p.col_b_text || ('Definition ' + (pIdx+1));
              const studentChoiceBId = givenMap[aId] !== undefined ? givenMap[aId] : (givenMap[aNum] !== undefined ? givenMap[aNum] : (givenMap[pIdx] !== undefined ? givenMap[pIdx] : ''));

              let studentChoiceBText = '';
              if(studentChoiceBId){
                for(var k = 0; k < pairs.length; k++){
                  if(pairs[k].col_b_id === studentChoiceBId || ('b-' + pairs[k].col_b_id) === studentChoiceBId || pairs[k].col_b_text === studentChoiceBId || String.fromCharCode(65 + k) === studentChoiceBId){
                    studentChoiceBText = pairs[k].col_b_text;
                    break;
                  }
                }
                if(!studentChoiceBText) studentChoiceBText = studentChoiceBId;
              }

              const studentChoiceClean = String(studentChoiceBId).replace(/^b\-/i, '').toLowerCase();
              let isPairMatch = false;
              if(targetBId && studentChoiceBId && (targetBId.toLowerCase() === studentChoiceBId.toLowerCase() || targetBIdClean === studentChoiceClean)){
                isPairMatch = true;
              } else if(studentChoiceBText && targetBText && (studentChoiceBText.toLowerCase() === targetBText.toLowerCase() || studentChoiceBText.toLowerCase().indexOf(targetBText.toLowerCase()) !== -1)){
                isPairMatch = true;
              }

              let pairBg = isPairMatch ? '#f0fdf4' : (studentChoiceBId ? '#fef2f2' : '#f8fafc');
              let pairBorder = isPairMatch ? '#86efac' : (studentChoiceBId ? '#fca5a5' : '#e2e8f0');

              answerContent += `
                <div style="background:${pairBg};border:1px solid ${pairBorder};padding:9px 14px;border-radius:8px;font-size:12.5px;display:flex;align-items:center;justify-content:space-between;gap:12px;">
                  <div style="flex:1;"><span style="color:#64748b;font-weight:700;">${pIdx+1}.</span> <strong>${escapeCqHtml(aText)}</strong></div>
                  <div style="display:flex;align-items:center;gap:8px;flex-shrink:0;">
                    <span style="font-size:11px;color:#64748b;">Chosen:</span>
                    <span style="background:#fff;border:1px solid ${pairBorder};padding:3px 10px;border-radius:6px;font-weight:700;color:${isPairMatch?'#15803d':'#991b1b'};">${escapeCqHtml(studentChoiceBText || '(No Answer)')}</span>
                    ${!isPairMatch ? `<span style="font-size:11px;color:#15803d;background:#dcfce7;border:1px solid #86efac;padding:3px 8px;border-radius:6px;font-weight:600;">Target: ${escapeCqHtml(targetBText)}</span>` : ''}
                    ${isPairMatch ? '<i class="fa fa-check-circle text-success" style="font-size:15px;"></i>' : (studentChoiceBId ? '<i class="fa fa-times-circle text-danger" style="font-size:15px;"></i>' : '<span style="font-size:10px;color:#94a3b8;">(Blank)</span>')}
                  </div>
                </div>
              `;
            });
          } else {
            answerContent += `
              <div style="background:#f0fdf4;border:1px solid #86efac;padding:10px 14px;border-radius:8px;color:#15803d;">
                <strong>Correct Key:</strong> ${escapeCqHtml(correct || '(None)')}
              </div>
              <div style="background:#f8fafc;border:1px solid #e2e8f0;padding:10px 14px;border-radius:8px;color:#334155;margin-top:6px;">
                <strong>Student Answer:</strong> ${escapeCqHtml(given)}
              </div>
            `;
          }
          answerContent += '</div>';
        } else if(q.question_type === 'modified_true_false') {
          var hasMtfAnswer = (q.given_answer !== undefined && q.given_answer !== null && String(q.given_answer).trim() !== '');
          var isTruthExpected = (q.truth_value == 1 || (correct && correct.toLowerCase().trim() === 'true') || (!correct.toLowerCase().includes('false') && !q.correct_replacement));
          var expRep = q.correct_replacement || (correct.match(/(?:false|modified)\s*[\(\—\-\:\,]\s*([^)]*)\)?/i) ? correct.match(/(?:false|modified)\s*[\(\—\-\:\,]\s*([^)]*)\)?/i)[1].trim() : '');

          var studentChoice = '';
          var studentCorrection = '';
          if(typeof q.given_answer === 'object' && q.given_answer !== null){
            studentChoice = q.given_answer.truth ? String(q.given_answer.truth).toLowerCase() : '';
            studentCorrection = q.given_answer.correction || q.given_answer.replacement || '';
          } else if(typeof q.given_answer === 'string' && q.given_answer.trim()){
            try {
              var pG = JSON.parse(q.given_answer.trim());
              if(typeof pG === 'object' && pG !== null){
                studentChoice = pG.truth ? String(pG.truth).toLowerCase() : '';
                studentCorrection = pG.correction || pG.replacement || '';
              }
            } catch(e){}
            if(!studentChoice){
              if(q.given_answer.toLowerCase().startsWith('false') || q.given_answer.toLowerCase().includes('false')){
                studentChoice = 'false';
                studentCorrection = q.given_answer.replace(/^(?:false|modified)\s*[\(\—\-\:\,]\s*/i, '').replace(/\)$/, '').trim();
              } else if(q.given_answer.toLowerCase().startsWith('true')){
                studentChoice = 'true';
              } else {
                studentChoice = q.given_answer.toLowerCase();
              }
            }
          }

          var choiceTag = studentChoice ? (studentChoice === 'true' ? '<span style="color:#16a34a;font-weight:800;">TRUE</span>' : '<span style="color:#e11d48;font-weight:800;">FALSE</span>') : '<em style="color:#94a3b8;">(None)</em>';
          var corrTag = studentCorrection ? `<span style="background:#fff;border:1px solid #fda4af;color:#e11d48;padding:1px 6px;border-radius:4px;font-weight:700;margin-left:4px;">"${escapeCqHtml(studentCorrection)}"</span>` : '';

          answerContent = `
            <div style="margin-top:10px;display:flex;flex-direction:column;gap:8px;">
              <div style="background:${isCorrect ? '#f0fdf4' : '#fef2f2'};border:1.5px solid ${isCorrect ? '#22c55e' : '#ef4444'};color:${isCorrect ? '#14532d' : '#991b1b'};padding:10px 14px;border-radius:8px;font-size:13px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;">
                <div>
                  <i class="fa ${isCorrect ? 'fa-check-circle' : 'fa-times-circle'}" style="color:${isCorrect ? '#16a34a' : '#dc2626'};font-size:16px;margin-right:6px;"></i>
                  <strong style="color:${isCorrect ? '#14532d' : '#7f1d1d'};">Student Selection:</strong> 
                  ${hasMtfAnswer ? (choiceTag + (studentChoice === 'false' && corrTag ? (' &bull; Replacement: ' + corrTag) : '')) : '<em style="color:#94a3b8;">(No answer submitted)</em>'}
                </div>
                <span style="background:${isCorrect ? '#22c55e' : '#ef4444'};color:#fff;padding:3px 10px;border-radius:6px;font-size:11px;font-weight:800;">
                  <i class="fa ${isCorrect ? 'fa-check' : 'fa-times'}"></i> ${isCorrect ? 'CORRECT' : 'WRONG'}
                </span>
              </div>
              <div style="background:#f0fdf4;border:1.5px solid #22c55e;color:#15803d;padding:10px 14px;border-radius:8px;font-size:13px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;">
                <div>
                  <i class="fa fa-check-circle" style="color:#16a34a;font-size:16px;margin-right:6px;"></i>
                  <strong style="color:#14532d;">Correct / Expected Answer:</strong> 
                  <span style="background:#fff;border:1px solid #86efac;padding:3px 10px;border-radius:6px;color:#15803d;font-weight:700;margin-left:4px;">
                    ${isTruthExpected ? 'TRUE (Statement is correct)' : ('FALSE &bull; Correction: ' + escapeCqHtml(expRep || correct))}
                  </span>
                </div>
                <span style="background:#dcfce7;color:#15803d;border:1px solid #86efac;padding:3px 10px;border-radius:6px;font-size:11px;font-weight:800;">
                  <i class="fa fa-check"></i> ${isTruthExpected ? 'TRUE' : 'FALSE & CORRECTION'}
                </span>
              </div>
            </div>
          `;
        } else {
          // Identification / Enumeration
          if(isCorrect === true) {
            answerContent = `
              <div style="margin-top:10px;background:#f0fdf4;border:1.5px solid #22c55e;color:#15803d;padding:10px 14px;border-radius:8px;font-size:13px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;">
                <div><i class="fa fa-check-circle" style="color:#16a34a;font-size:16px;margin-right:6px;"></i><strong style="color:#14532d;">Student Answer:</strong> <span style="background:#fff;border:1px solid #86efac;padding:3px 10px;border-radius:6px;color:#15803d;font-weight:700;margin-left:4px;">${escapeCqHtml(given)}</span></div>
                <span style="background:#22c55e;color:#fff;padding:3px 10px;border-radius:6px;font-size:11px;font-weight:800;"><i class="fa fa-check"></i> CORRECT</span>
              </div>
            `;
          } else {
            answerContent = `
              <div style="margin-top:10px;display:flex;flex-direction:column;gap:8px;">
                <div style="background:#fef2f2;border:1.5px solid #ef4444;color:#991b1b;padding:10px 14px;border-radius:8px;font-size:13px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;">
                  <div><i class="fa fa-times-circle" style="color:#dc2626;font-size:16px;margin-right:6px;"></i><strong style="color:#7f1d1d;">Student Answer:</strong> <span style="background:#fff;border:1px solid #fca5a5;padding:3px 10px;border-radius:6px;color:#991b1b;font-weight:700;margin-left:4px;">${escapeCqHtml(given)}</span></div>
                  <span style="background:#ef4444;color:#fff;padding:3px 10px;border-radius:6px;font-size:11px;font-weight:800;"><i class="fa fa-times"></i> WRONG</span>
                </div>
                ${correct ? `
                  <div style="background:#f0fdf4;border:1.5px solid #22c55e;color:#15803d;padding:10px 14px;border-radius:8px;font-size:13px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;">
                    <div><i class="fa fa-check-circle" style="color:#16a34a;font-size:16px;margin-right:6px;"></i><strong style="color:#14532d;">Correct / Expected Answer:</strong> <span style="background:#fff;border:1px solid #86efac;padding:3px 10px;border-radius:6px;color:#15803d;font-weight:700;margin-left:4px;">${escapeCqHtml(correct)}</span></div>
                    <span style="background:#dcfce7;color:#15803d;border:1px solid #86efac;padding:3px 10px;border-radius:6px;font-size:11px;font-weight:800;"><i class="fa fa-check"></i> CORRECT ANSWER</span>
                  </div>
                ` : ''}
              </div>
            `;
          }
        }

        let aiEduBox = '';
        const sf = q.structured_feedback;
        let well = sf ? sf.what_you_did_well : '';
        let improve = sf ? sf.what_to_improve : '';
        let tip = sf ? sf.learning_tip : '';
        let again = sf ? sf.try_again : '';
        let quote = sf ? sf.motivation : '';

        if(!well && q.ai_feedback){
          const fbText = String(q.ai_feedback);
          const wellM = fbText.match(/🌟\s*What You Did Well\s*[\r\n]+([\s\S]*?)(?=💡|\n\n|$)/i);
          const impM  = fbText.match(/💡\s*What to Improve\s*[\r\n]+([\s\S]*?)(?=📚|\n\n|$)/i);
          const tipM  = fbText.match(/📚\s*Learning Tip\s*[\r\n]+([\s\S]*?)(?=✍️|\n\n|$)/i);
          const agM   = fbText.match(/✍️\s*Try Again\s*[\r\n]+([\s\S]*?)(?=💬|\n\n|$)/i);
          const qM    = fbText.match(/💬\s*Motivation\s*[\r\n]+([\s\S]*?)$/i);
          if(wellM) well = wellM[1].trim();
          if(impM)  improve = impM[1].trim();
          if(tipM)  tip = tipM[1].trim();
          if(agM)   again = agM[1].trim();
          if(qM)    quote = qM[1].replace(/["“”]/g, '').trim();
        }

        if(well || improve || tip || again || quote) {
          aiEduBox += `
            <div style="margin-top:10px;background:#fcfdfd;border:1.5px solid #cbd5e1;border-radius:10px;padding:12px 14px;">
              <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:8px;">
                <strong style="color:#0369a1;font-size:12px;display:flex;align-items:center;gap:6px;"><i class="fa fa-graduation-cap" style="color:#0284c7;"></i> AI Educational Feedback Provided to Student</strong>
                <span style="font-size:11px;color:#64748b;">(Pedagogical Tutor Guidance)</span>
              </div>
              ${well ? `<div style="background:#f0fdf4;border:1px solid #bbf7d0;border-radius:6px;padding:8px 12px;margin-bottom:6px;font-size:12px;color:#166534;"><strong style="color:#15803d;display:flex;align-items:center;gap:4px;margin-bottom:2px;"><i class="fa fa-star" style="color:#eab308;"></i> 🌟 What You Did Well:</strong>${escapeCqHtml(well)}</div>` : ''}
              ${improve ? `<div style="background:#fffbeb;border:1px solid #fde68a;border-radius:6px;padding:8px 12px;margin-bottom:6px;font-size:12px;color:#92400e;"><strong style="color:#b45309;display:flex;align-items:center;gap:4px;margin-bottom:2px;"><i class="fa fa-lightbulb-o" style="color:#f59e0b;"></i> 💡 What to Improve:</strong>${escapeCqHtml(improve)}</div>` : ''}
              ${tip ? `<div style="background:#eff6ff;border:1px solid #bfdbfe;border-radius:6px;padding:8px 12px;margin-bottom:6px;font-size:12px;color:#1e40af;"><strong style="color:#2563eb;display:flex;align-items:center;gap:4px;margin-bottom:2px;"><i class="fa fa-book" style="color:#3b82f6;"></i> 📚 Learning Tip:</strong>${escapeCqHtml(tip)}</div>` : ''}
              ${again ? `<div style="background:#eef2ff;border:1px solid #c7d2fe;border-radius:6px;padding:8px 12px;margin-bottom:6px;font-size:12px;color:#3730a3;"><strong style="color:#4f46e5;display:flex;align-items:center;gap:4px;margin-bottom:2px;"><i class="fa fa-pencil" style="color:#6366f1;"></i> ✍️ Try Again Strategy:</strong>${escapeCqHtml(again)}</div>` : ''}
              ${quote ? `<div style="background:#faf5ff;border:1px solid #e9d5ff;border-radius:6px;padding:8px 12px;font-size:12px;color:#6b21a8;"><strong style="color:#7e22ce;display:flex;align-items:center;gap:4px;margin-bottom:2px;"><i class="fa fa-commenting-o" style="color:#a855f7;"></i> 💬 Motivation:</strong><em>&ldquo;${escapeCqHtml(quote)}&rdquo;</em></div>` : ''}
            </div>
          `;
        }

        if(q.grammar_feedback && q.grammar_feedback.has_grammar_issues) {
          const gf = q.grammar_feedback;
          aiEduBox += `
            <div style="margin-top:8px;background:#fdf4ff;border:1px solid #f0abfc;border-radius:8px;padding:10px 14px;font-size:12px;color:#701a75;">
              <strong style="color:#86198f;display:flex;align-items:center;gap:4px;margin-bottom:4px;"><i class="fa fa-font"></i> 📝 Writing &amp; Clarity Feedback (Ideas evaluated separately):</strong>
              <div style="margin-bottom:2px;"><strong>Student Idea:</strong> ${escapeCqHtml(gf.student_idea)}</div>
              <div style="margin-bottom:2px;"><strong>Writing Issue:</strong> ${escapeCqHtml(gf.needs_improvement)}</div>
              <div style="color:#15803d;background:#fff;padding:4px 8px;border-radius:4px;border:1px solid #e9d5ff;margin-top:4px;"><strong>Suggested Revision:</strong> ${escapeCqHtml(gf.how_to_improve)}</div>
            </div>
          `;
        }

        const halfPts = Math.round((q.points / 2.0) * 10) / 10;
        const curEarned = q.earned_points !== undefined ? q.earned_points : (isCorrect ? q.points : 0);

        const pointAdjustBar = `
          <div id="pointAdjustBar_${q.id}" style="margin-top:12px;padding:10px 14px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;">
            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
              <span style="font-size:12px;font-weight:700;color:#334155;display:flex;align-items:center;gap:5px;">
                <i class="fa fa-sliders" style="color:#6366f1;"></i> Adjust Points:
              </span>
              <button type="button" onclick="quickAdjustScore(${res.submission_id || 0}, ${q.id}, ${quizId}, '${escapeCqAttr(studentCode)}', ${q.points}, ${q.points})" style="background:#16a34a;color:#fff;border:none;border-radius:6px;padding:5px 12px;font-size:11.5px;font-weight:700;cursor:pointer;display:inline-flex;align-items:center;gap:5px;box-shadow:0 1px 2px rgba(22,163,74,0.2);" title="Mark Correct (Full Points)">
                <i class="fa fa-check"></i> Correct (+${q.points} pts)
              </button>
              ${q.points > 1 ? `
              <button type="button" onclick="quickAdjustScore(${res.submission_id || 0}, ${q.id}, ${quizId}, '${escapeCqAttr(studentCode)}', ${halfPts}, ${q.points})" style="background:#eab308;color:#fff;border:none;border-radius:6px;padding:5px 12px;font-size:11.5px;font-weight:700;cursor:pointer;display:inline-flex;align-items:center;gap:5px;box-shadow:0 1px 2px rgba(234,179,8,0.2);" title="Mark Half Points">
                <i class="fa fa-adjust"></i> Half (${halfPts} pts)
              </button>
              ` : ''}
              <button type="button" onclick="quickAdjustScore(${res.submission_id || 0}, ${q.id}, ${quizId}, '${escapeCqAttr(studentCode)}', 0, ${q.points})" style="background:#dc2626;color:#fff;border:none;border-radius:6px;padding:5px 12px;font-size:11.5px;font-weight:700;cursor:pointer;display:inline-flex;align-items:center;gap:5px;box-shadow:0 1px 2px rgba(220,38,38,0.2);" title="Mark Wrong (0 Points)">
                <i class="fa fa-times"></i> Wrong (0 pts)
              </button>
            </div>
            
            <div style="display:flex;align-items:center;gap:6px;">
              <span style="font-size:11.5px;color:#64748b;font-weight:600;">Custom:</span>
              <input type="number" id="customScore_${q.id}" value="${curEarned}" min="0" max="${q.points}" step="0.5" style="width:65px;padding:4px 6px;border:1.5px solid #cbd5e1;border-radius:6px;font-size:12px;font-weight:800;text-align:center;background:#fff;color:#0f172a;">
              <span style="font-size:11.5px;font-weight:700;color:#64748b;">/ ${q.points} pts</span>
              <button type="button" id="btnCustomScore_${q.id}" onclick="saveCustomScore(${res.submission_id || 0}, ${q.id}, ${quizId}, '${escapeCqAttr(studentCode)}', ${q.points})" style="background:#4f46e5;color:#fff;border:none;border-radius:6px;padding:5px 12px;font-size:11.5px;font-weight:700;cursor:pointer;display:inline-flex;align-items:center;gap:5px;box-shadow:0 1px 2px rgba(79,70,229,0.2);">
                <i class="fa fa-save"></i> Set Points
              </button>
            </div>
          </div>
        `;

        qHtml += `
          <div id="saQuestionCard_${q.id}" style="background:#fff;border:1.5px solid ${cardBorder};border-left:${cardLeft};border-radius:12px;padding:16px;margin-bottom:14px;box-shadow:0 1px 3px rgba(0,0,0,0.03);">
            <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;margin-bottom:8px;">
              <div style="display:flex;align-items:center;gap:6px;">
                <span style="font-size:12px;font-weight:800;color:#0f172a;background:#f1f5f9;padding:2px 8px;border-radius:6px;">#${idx+1}</span>
                <span style="font-size:10px;font-weight:700;color:#64748b;text-transform:uppercase;">${typeFormatted}</span>
                ${topicTag}
              </div>
              <div id="saStatusBadge_${q.id}">${statusBadge}</div>
            </div>
            <div style="font-size:13.5px;font-weight:700;color:#0f172a;line-height:1.4;margin-bottom:6px;">
              ${escapeCqHtml(q.question_text)}
            </div>
            ${answerContent}
            ${aiEduBox}
            ${pointAdjustBar}
          </div>
        `;
      });
    }


    $('#saQuestionsList').html(qHtml);
  }, 'json');
}

function quickAdjustScore(subId, qId, quizId, studentCode, scoreVal, maxPts) {
  $('#customScore_' + qId).val(scoreVal);
  saveCustomScore(subId, qId, quizId, studentCode, maxPts);
}

function saveCustomScore(subId, qId, quizId, studentCode, maxPts) {
  var scoreVal = parseFloat($('#customScore_' + qId).val());
  if(isNaN(scoreVal) || scoreVal < 0) scoreVal = 0;
  if(scoreVal > maxPts) scoreVal = maxPts;

  var btn = $('#btnCustomScore_' + qId);
  var origHtml = btn.html();
  btn.prop('disabled', true).html('<i class="fa fa-spinner fa-spin"></i> Saving...');

  $.ajax({
    url: QUIZ_HANDLER_URL,
    type: 'POST',
    data: {
      action: 'override_question_grade',
      quiz_id: quizId,
      student_code: studentCode,
      submission_id: subId,
      question_id: qId,
      teacher_score: scoreVal
    },
    dataType: 'text'
  }).done(function(rawText) {
    var res;
    try {
      var jsonStart = rawText.indexOf('{');
      var jsonEnd = rawText.lastIndexOf('}');
      if(jsonStart !== -1 && jsonEnd !== -1){
        res = JSON.parse(rawText.substring(jsonStart, jsonEnd + 1));
      } else {
        res = JSON.parse(rawText.trim());
      }
    } catch(e) {
      res = null;
    }

    btn.prop('disabled', false);
    if(res && res.success) {
      btn.html('<i class="fa fa-check"></i> Saved!').css('background', '#16a34a');
      setTimeout(function(){
        btn.html(origHtml).css('background', '#4f46e5');
      }, 1500);

      // Update question card visual state instantly
      var isCorr = res.is_correct;
      var earned = res.teacher_score;
      var cardBorder = isCorr ? '#86efac' : (earned > 0 ? '#fde68a' : '#fca5a5');
      var cardLeft = isCorr ? '5px solid #22c55e' : (earned > 0 ? '5px solid #f59e0b' : '5px solid #ef4444');

      var badgeHtml = '';
      if(isCorr) {
        badgeHtml = '<span style="background:#dcfce7;color:#15803d;border:1px solid #86efac;padding:4px 10px;border-radius:6px;font-size:11.5px;font-weight:800;display:inline-flex;align-items:center;gap:4px;"><i class="fa fa-check-circle" style="color:#16a34a;"></i> CORRECT (+' + earned + '/' + maxPts + ' pts)</span>';
      } else if(earned > 0) {
        badgeHtml = '<span style="background:#fef3c7;color:#92400e;border:1px solid #fde68a;padding:4px 10px;border-radius:6px;font-size:11.5px;font-weight:800;display:inline-flex;align-items:center;gap:4px;"><i class="fa fa-adjust" style="color:#d97706;"></i> PARTIAL (+' + earned + '/' + maxPts + ' pts)</span>';
      } else {
        badgeHtml = '<span style="background:#fee2e2;color:#991b1b;border:1px solid #fca5a5;padding:4px 10px;border-radius:6px;font-size:11.5px;font-weight:800;display:inline-flex;align-items:center;gap:4px;"><i class="fa fa-times-circle" style="color:#dc2626;"></i> WRONG (0/' + maxPts + ' pts)</span>';
      }

      $('#saQuestionCard_' + qId).css({
        'border-color': cardBorder,
        'border-left': cardLeft
      });
      $('#saStatusBadge_' + qId).html(badgeHtml);

      // Update header score displays
      if(res.new_score !== undefined) {
        $('#saTotalEarned').text(res.new_score);
        $('#saTotalPossible').text(res.total_points);
        $('#saTotalPct').text(res.percentage);

        var pct = parseFloat(res.percentage || 0);
        var scoreDisp = $('#saScoreDisplay');
        scoreDisp.removeClass('label-success label-warning label-danger');
        if(pct < 60) scoreDisp.addClass('label-danger');
        else if(pct < 75) scoreDisp.addClass('label-warning');
        else scoreDisp.addClass('label-success');
      }
      if(res.correct_count !== undefined) {
        $('#saCorrectCountBadge').html('<i class="fa fa-check"></i> ' + res.correct_count + ' Correct');
        $('#saWrongCountBadge').html('<i class="fa fa-times"></i> ' + res.wrong_count + ' Wrong');
      }
    } else {
      btn.html(origHtml);
      alert(res && res.msg ? res.msg : 'Failed to save score adjustment.');
    }
  }).fail(function(xhr, status, error){
    btn.prop('disabled', false).html(origHtml);
    alert('Request failed: ' + (xhr.responseText || error || 'Network error'));
  });
}

function saveEssayOverride(subId, qId, quizId, studentCode) {
  var score = parseFloat($('#overrideScore_' + qId).val()) || 0;
  var feedback = $('#overrideFb_' + qId).val() || '';

  $.post(QUIZ_HANDLER_URL, {
    action: 'override_essay_grade',
    quiz_id: quizId,
    student_code: studentCode,
    submission_id: subId,
    question_id: qId,
    teacher_score: score,
    teacher_feedback: feedback
  }, function(res) {
    if(typeof res === 'string') { try { res = JSON.parse(res.trim()); } catch(e){} }
    if(res && res.success) {
      alert('Teacher grade override and feedback saved successfully!');
      viewStudentAnswers(quizId, studentCode);
    } else {
      alert(res && res.msg ? res.msg : 'Failed to save grade override.');
    }
  }, 'json').fail(function(xhr, status, error){
    alert('Request failed: ' + (xhr.responseText || error || 'Network error'));
  });
}

function toggleQuizScoresRelease(quizId, currentStatus) {
  var actionName = currentStatus ? 'unrelease_all_scores' : 'release_all_scores';
  var confirmMsg = currentStatus 
    ? 'Are you sure you want to hide quiz scores and AI feedback from students?' 
    : 'Are you sure you want to verify and release all quiz scores and AI educational feedback to students in this class?';

  if(!confirm(confirmMsg)) return;

  $.post(QUIZ_HANDLER_URL, {
    action: actionName,
    quiz_id: quizId
  }, function(res){
    if(typeof res === 'string'){ try { res = JSON.parse(res.trim()); } catch(e){} }
    if(res && res.success){
      alert(res.msg || 'Score release status updated successfully!');
      viewSubmissions(quizId);
    } else {
      alert(res && res.msg ? res.msg : 'Failed to update score release status.');
    }
  }, 'json').fail(function(xhr, status, error){
    alert('Request failed: ' + (xhr.responseText || error || 'Network error'));
  });
}

function releaseStudentScore(quizId, studentCode) {
  if(!confirm('Verify and send this student\'s quiz score and AI feedback now?')) return;

  $.post(QUIZ_HANDLER_URL, {
    action: 'release_student_score',
    quiz_id: quizId,
    student_code: studentCode
  }, function(res){
    if(typeof res === 'string'){ try { res = JSON.parse(res.trim()); } catch(e){} }
    if(res && res.success){
      alert(res.msg || 'Score verified and sent to student!');
      viewSubmissions(quizId);
    } else {
      alert(res && res.msg ? res.msg : 'Failed to send score.');
    }
  }, 'json').fail(function(xhr, status, error){
    alert('Request failed: ' + (xhr.responseText || error || 'Network error'));
  });
}

function selectCopyTargetClass(cid, label) {
  var row = document.getElementById('tcc_opt_' + cid);
  if (!row || row.classList.contains('is-assigned')) return;

  $('#copyTargetClassTableBody .cp-row').removeClass('selected');
  $('#copyTargetClassTableBody .badge-selected').hide();
  $('#copyTargetClassTableBody .cp-row:not(.is-assigned) .btn-select-cp').show();

  $(row).addClass('selected');
  $('#tcc_btn_' + cid).hide();
  $('#tcc_selected_' + cid).show();

  $('#copyTargetClassId').val(cid);
  $('#copySelectedClassSummary').html('<i class="fa fa-check-circle"></i> Selected Target Class: <strong>' + escapeCqHtml(label) + '</strong>').show();
}

var copyTargetYearFilter = 'all';

function selectCopyTargetYear(year, btn) {
  copyTargetYearFilter = (year || 'all').toString().trim();
  document.querySelectorAll('.btn-target-yr').forEach(function(b){
    b.style.background = '#f8fafc';
    b.style.color = '#334155';
    b.style.borderColor = '#cbd5e1';
    b.classList.remove('active');
  });
  if (btn) {
    btn.style.background = '#0f172a';
    btn.style.color = '#fff';
    btn.style.borderColor = '#0f172a';
    btn.classList.add('active');
  }
  filterCopyTargetClasses();
}

function filterCopyTargetClasses() {
  var q = (document.getElementById('copyTargetClassSearch').value || '').toLowerCase().trim();
  var rows = document.querySelectorAll('#copyTargetClassTableBody .cp-row');
  var visibleCount = 0;
  var yearVisibleMap = {};

  rows.forEach(function(row){
    var searchText = row.getAttribute('data-search') || '';
    var rYear = (row.getAttribute('data-year') || '').toString().trim();
    var yearMatch = (copyTargetYearFilter === 'all' || copyTargetYearFilter === rYear);
    var textMatch = (!q || searchText.indexOf(q) !== -1);

    if (yearMatch && textMatch) {
      row.style.display = '';
      visibleCount++;
      yearVisibleMap[rYear] = (yearVisibleMap[rYear] || 0) + 1;
    } else {
      row.style.display = 'none';
    }
  });

  // Toggle year group headers based on visible child rows
  var headerRows = document.querySelectorAll('#copyTargetClassTableBody .cp-year-header-row');
  headerRows.forEach(function(hRow){
    var yGroup = (hRow.getAttribute('data-year-group') || '').toString().trim();
    var cnt = yearVisibleMap[yGroup] || 0;
    if (cnt > 0) {
      hRow.style.display = '';
      var cntBadge = hRow.querySelector('.cp-group-cnt');
      if (cntBadge) cntBadge.textContent = cnt + ' class' + (cnt !== 1 ? 'es' : '');
    } else {
      hRow.style.display = 'none';
    }
  });

  var noRes = document.getElementById('copyTargetClassNoResults');
  if (noRes) noRes.style.display = (visibleCount === 0) ? '' : 'none';
}

function openCopyModal(quizId, quizTitle, startDate, dueDate, assignedClassIds) {
  $('#copySourceId').val(quizId);
  $('#copyStartDate').val(startDate || '');
  $('#copyDueDate').val(dueDate || '');
  $('#copyAlert').hide();
  $('#copyTargetClassSearch').val('');
  $('#copySelectedClassSummary').hide().text('');
  $('#copyTargetClassId').val('');
  $('#copyTargetClassTableBody .cp-row').removeClass('selected');
  $('#copyQuizModalTitle').html('<i class="fa fa-th-list" style="color:#10b981;"></i> Select Target Class to Assign &bull; ' + escapeCqHtml(quizTitle));

  // Reset Year Filter to 'all'
  copyTargetYearFilter = 'all';
  document.querySelectorAll('.btn-target-yr').forEach(function(b){
    if (b.getAttribute('data-yfilter') === 'all') {
      b.style.background = '#0f172a';
      b.style.color = '#fff';
      b.style.borderColor = '#0f172a';
      b.classList.add('active');
    } else {
      b.style.background = '#f8fafc';
      b.style.color = '#334155';
      b.style.borderColor = '#cbd5e1';
      b.classList.remove('active');
    }
  });

  var assignedSet = {};
  if (Array.isArray(assignedClassIds)) {
    assignedClassIds.forEach(function(cid){
      assignedSet[parseInt(cid)] = true;
    });
  }

  var rows = document.querySelectorAll('#copyTargetClassTableBody .cp-row');
  var availableCount = 0;

  rows.forEach(function(row){
    var cid = parseInt(row.getAttribute('data-cid'));
    var badgeAssigned = document.getElementById('tcc_badge_' + cid);
    var badgeSelected = document.getElementById('tcc_selected_' + cid);
    var btn = document.getElementById('tcc_btn_' + cid);

    if (assignedSet[cid]) {
      row.classList.add('is-assigned');
      if (badgeAssigned) badgeAssigned.style.display = 'inline-flex';
      if (badgeSelected) badgeSelected.style.display = 'none';
      if (btn) btn.style.display = 'none';
    } else {
      row.classList.remove('is-assigned');
      if (badgeAssigned) badgeAssigned.style.display = 'none';
      if (badgeSelected) badgeSelected.style.display = 'none';
      if (btn) btn.style.display = 'inline-flex';
      availableCount++;
    }
  });

  filterCopyTargetClasses();

  if (availableCount === 0) {
    $('#copyAlert').attr('class', 'alert alert-info').html('<i class="fa fa-info-circle"></i> This quiz has already been assigned to all of your available classes.').show();
    $('#btnSubmitCopy').prop('disabled', true);
  } else {
    $('#btnSubmitCopy').prop('disabled', false).html('<i class="fa fa-check"></i> Assign to Class');
  }

  $('#copyQuizModal').modal('show');
}

function submitCopyQuiz() {
  const sourceId = $('#copySourceId').val();
  const targetId = $('#copyTargetClassId').val();
  const startDate = $('#copyStartDate').val();
  const dueDate = $('#copyDueDate').val();

  if(!targetId) {
    $('#copyAlert').attr('class','alert alert-danger').html('<i class="fa fa-exclamation-triangle"></i> Please select an eligible target class from the list above.').show();
    return;
  }

  var card = document.getElementById('tcc_opt_' + targetId);
  if(card && card.classList.contains('is-assigned')) {
    $('#copyAlert').attr('class','alert alert-danger').text('Please select an eligible target class that does not already have this quiz.').show();
    return;
  }

  if(startDate && dueDate && new Date(startDate) >= new Date(dueDate)) {
    $('#copyAlert').attr('class','alert alert-danger').text('Time to start must be earlier than the expiration / due date.').show();
    return;
  }

  $('#btnSubmitCopy').prop('disabled', true).html('<i class="fa fa-spinner fa-spin"></i> Adding Class...');

  $.post(QUIZ_HANDLER_URL, {
    action: 'copy',
    quiz_id: sourceId,
    target_class_id: targetId,
    start_date: startDate,
    due_date: dueDate
  }, function(res) {
    $('#btnSubmitCopy').prop('disabled', false).html('<i class="fa fa-plus"></i> Add Class');
    if(res.success) {
      $('#copyAlert').attr('class','alert alert-success').html('<i class="fa fa-check-circle"></i> ' + (res.msg || 'Quiz added to target class successfully!')).show();
      setTimeout(function(){
        location.reload();
      }, 1000);
    } else {
      $('#copyAlert').attr('class','alert alert-danger').text(res.msg || 'Failed to add quiz to target class.').show();
    }
  }, 'json').fail(function(){
    $('#btnSubmitCopy').prop('disabled', false).html('<i class="fa fa-plus"></i> Add Class');
    $('#copyAlert').attr('class','alert alert-danger').text('Server error while processing request.').show();
  });
}

function viewAssignedClasses(title, subjectsData) {
  $('#acModalTitle').html('<i class="fa fa-users"></i> ' + escapeCqHtml(title) + ' &bull; Assigned Classes');
  
  var realSubjects = (subjectsData || []).filter(function(s){
    return s && parseInt(s.class_id) > 0 && s.name !== 'Unassigned Template';
  });

  // Sort assigned classes from higher year level down to lower year level
  realSubjects.sort(function(a, b){
    var yA = parseInt(a.year_level) || 0;
    var yB = parseInt(b.year_level) || 0;
    if (yB !== yA) return yB - yA;
    return (a.name || '').localeCompare(b.name || '');
  });

  let html = '<div style="display:flex;flex-direction:column;gap:10px;">';
  if(realSubjects.length === 0){
    html += '<div style="text-align:center;padding:24px 16px;color:#64748b;"><i class="fa fa-info-circle" style="font-size:24px;color:#94a3b8;margin-bottom:8px;display:block;"></i><p style="margin:0;font-size:13.5px;font-weight:500;">No classes assigned to this quiz yet.<br><span style="font-size:12px;color:#94a3b8;">Use the green <strong>+ (Add Class)</strong> button on the quiz card to assign it to a class section.</span></p></div>';
  } else {
    realSubjects.forEach(function(s){
      let codeBadge = s.code ? `<span class="badge-code-green"><i class="fa fa-tag"></i> ${escapeCqHtml(s.code)}</span>` : '';
      let classUrl = `${CENLEARN_BASE_URL}/system/shared/class_view.php?id=${s.class_id}&tab=classwork`;
      let quizIdVal = parseInt(s.quiz_id || 0);

      let yr = (s.year_level || '').toString().trim();
      let sec = (s.section || '').toString().trim();
      let yrSecParts = [];
      if (yr && yr !== '0') {
        yrSecParts.push('Year ' + escapeCqHtml(yr));
      }
      if (sec) {
        yrSecParts.push('Section: <strong>' + escapeCqHtml(sec) + '</strong>');
      }
      let yrSecHtml = yrSecParts.join(' &bull; ');
      let classDetailLabel = (yr && yr !== '0' ? ('Year ' + yr + ' ') : '') + (sec ? ('Section ' + sec) : '');
      
      html += `
        <div style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:14px 16px;display:flex;align-items:center;justify-content:space-between;box-shadow:0 1px 3px rgba(0,0,0,0.03);gap:12px;">
          <div style="display:flex;align-items:center;gap:10px;min-width:0;">
            ${codeBadge}
            <div style="min-width:0;">
              <h6 style="margin:0 0 3px 0;font-weight:700;color:#0f172a;font-size:13px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">${escapeCqHtml(s.name)}</h6>
              ${yrSecHtml ? `<div style="font-size:11.5px;color:#64748b;display:flex;align-items:center;gap:4px;"><i class="fa fa-users" style="font-size:10px;color:#94a3b8;"></i> ${yrSecHtml}</div>` : ''}
            </div>
          </div>
          <div style="display:flex;align-items:center;gap:6px;flex-shrink:0;">
            <a href="${classUrl}" class="btn btn-xs btn-info" style="border-radius:6px;height:30px;font-weight:700;padding:0 12px;background:linear-gradient(135deg,#0284c7,#0369a1);border:none;box-shadow:0 2px 4px rgba(2,132,199,0.2);display:inline-flex;align-items:center;gap:5px;font-size:11.5px;"><i class="fa fa-external-link"></i> Open Class</a>
            <button type="button" class="btn btn-xs btn-danger" onclick="deleteAssignedClassQuiz(${quizIdVal}, '${escapeCqHtml(s.name)}', '${escapeCqHtml(classDetailLabel)}')" style="border-radius:6px;width:30px;height:30px;padding:0;display:inline-flex;align-items:center;justify-content:center;background:linear-gradient(135deg,#ef4444,#dc2626);border:none;box-shadow:0 2px 4px rgba(220,38,38,0.2);color:#fff;font-size:13px;" title="Delete quiz from this class"><i class="fa fa-trash-o"></i></button>
          </div>
        </div>
      `;
    });
  }
  html += '</div>';
  
  $('#acModalBody').html(html);
  $('#assignedClassesModal').modal('show');
}

function deleteAssignedClassQuiz(quizId, className, classDetail) {
  if (!quizId) {
    alert('Error: Quiz ID not found for this class assignment.');
    return;
  }
  var classLabel = className + (classDetail ? ' (' + classDetail + ')' : '');
  if (!confirm('Are you sure you want to delete this quiz from ' + classLabel + '?\n\nAll student submissions and grades for this class section will be permanently deleted.')) {
    return;
  }

  $.post(QUIZ_HANDLER_URL, { action: 'delete', id: quizId }, function(res) {
    if (res && res.success) {
      location.reload();
    } else {
      alert(res && res.msg ? res.msg : 'Failed to delete quiz from this class.');
    }
  }, 'json').fail(function(xhr, status, err) {
    alert('Server error while deleting quiz: ' + (xhr.responseText || err || 'Network error'));
  });
}

function deleteQuiz(quizId) {
  if(!confirm('Are you sure you want to delete this quiz across all assigned classes? All student submissions and scores will be permanently deleted.')) return;

  $.post(QUIZ_HANDLER_URL, { action: 'delete', id: quizId }, function(res) {
    if(res && res.success) {
      location.reload();
    } else {
      alert(res && res.msg ? res.msg : 'Failed to delete quiz.');
    }
  }, 'json').fail(function(xhr, status, err) {
    alert('Server error while deleting quiz: ' + (xhr.responseText || err || 'Network error'));
  });
}

// ── Erase dark screen / backdrop for teachers questions key answer ──
$(function(){
  $('#submissionsModal, #studentAnswersModal').on('show.bs.modal shown.bs.modal', function(){
    $('body').addClass('no-dark-backdrop');
    $('.modal-backdrop').remove();
  });
  $('#submissionsModal, #studentAnswersModal').on('hidden.bs.modal', function(){
    $('body').removeClass('no-dark-backdrop');
    $('.modal-backdrop').remove();
  });
  $('#submissionsModal, #studentAnswersModal').on('click', function(e){
    if($(e.target).hasClass('modal')){
      $(this).modal('hide');
    }
  });
});
</script>
</body>
</html>
