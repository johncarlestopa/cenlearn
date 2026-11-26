<?php
include '../includes/session.php';
include '../includes/conn.php';
require_once __DIR__ . '/../shared/grading_engine.php';

if (strtoupper($user['user_group'] ?? '') !== 'STUDENT') {
    header('Location: ' . cenlearn_base_url() . '/dashboard');
    exit;
}

$uc = $conn->real_escape_string($user['user_code']);

// Ensure fresh profile details
$uq = $conn->query("SELECT * FROM users WHERE user_code='$uc'");
if ($uq && $uq->num_rows > 0) {
    $user = array_merge($user, $uq->fetch_assoc());
}
$user['program_code'] = $user['program_code'] ?? '';
$user['section']      = $user['section'] ?? '';
$user['year_level']   = $user['year_level'] ?? '';

$initials = strtoupper(substr($user['first_name'] ?? 'S', 0, 1) . substr($user['last_name'] ?? 'T', 0, 1));
$fullName = trim(($user['first_name'] ?? '') . ' ' . (!empty($user['middle_name']) ? $user['middle_name'][0].'. ' : '') . ($user['last_name'] ?? ''));

// Transmutation helper (Standard Philippine Collegiate Scale: 1.00 - 5.00)
function transmuteGradePoint($grade) {
    if ($grade === null || $grade === '' || !is_numeric($grade)) {
        return ['pt' => '—', 'desc' => 'No Grade Yet', 'color' => '#94a3b8', 'badge' => 'bg-slate'];
    }
    $g = round(floatval($grade), 2);
    if ($g >= 98) return ['pt' => '1.00', 'desc' => 'Excellent', 'color' => '#10b981', 'badge' => 'bg-emerald'];
    if ($g >= 95) return ['pt' => '1.25', 'desc' => 'Superior', 'color' => '#10b981', 'badge' => 'bg-emerald'];
    if ($g >= 92) return ['pt' => '1.50', 'desc' => 'Very Good', 'color' => '#059669', 'badge' => 'bg-emerald'];
    if ($g >= 89) return ['pt' => '1.75', 'desc' => 'Good', 'color' => '#059669', 'badge' => 'bg-teal'];
    if ($g >= 86) return ['pt' => '2.00', 'desc' => 'Very Satisfactory', 'color' => '#2563eb', 'badge' => 'bg-blue'];
    if ($g >= 83) return ['pt' => '2.25', 'desc' => 'Satisfactory', 'color' => '#2563eb', 'badge' => 'bg-blue'];
    if ($g >= 80) return ['pt' => '2.50', 'desc' => 'Fair', 'color' => '#0284c7', 'badge' => 'bg-cyan'];
    if ($g >= 77) return ['pt' => '2.75', 'desc' => 'Passing', 'color' => '#d97706', 'badge' => 'bg-amber'];
    if ($g >= 75) return ['pt' => '3.00', 'desc' => 'Passing', 'color' => '#d97706', 'badge' => 'bg-amber'];
    return ['pt' => '5.00', 'desc' => 'Failed', 'color' => '#ef4444', 'badge' => 'bg-rose'];
}

// 1. Fetch Enrolled Active Classes
$classesQ = $conn->query("
    SELECT c.*, u.first_name AS teacher_first, u.last_name AS teacher_last
    FROM classes c
    JOIN class_members cm ON cm.class_id = c.id
    LEFT JOIN users u ON c.teacher_code = u.user_code
    WHERE cm.user_code = '$uc'
      AND (c.is_archived = 0 OR c.is_archived IS NULL)
      AND (c.is_subject_only = 0 OR c.is_subject_only IS NULL)
    ORDER BY c.class_name ASC
");

$enrolledClasses = [];
$classIds = [];
if ($classesQ) {
    while ($row = $classesQ->fetch_assoc()) {
        $enrolledClasses[] = $row;
        $classIds[] = intval($row['id']);
    }
}

// 2. Fetch Officially Published Grades
$publishedGradesMap = [];
$allPublishedGrades = [];
if (!empty($classIds)) {
    $cIdsStr = implode(',', $classIds);
    $pubQ = $conn->query("
        SELECT pg.*, c.class_name, c.subject, u.first_name AS teacher_first, u.last_name AS teacher_last
        FROM published_grades pg
        JOIN classes c ON pg.class_id = c.id
        LEFT JOIN users u ON c.teacher_code = u.user_code
        WHERE pg.student_code = '$uc' AND pg.class_id IN ($cIdsStr)
        ORDER BY pg.published_at DESC
    ");
    if ($pubQ) {
        while ($row = $pubQ->fetch_assoc()) {
            $publishedGradesMap[$row['class_id']][$row['term']] = $row;
            $allPublishedGrades[] = $row;
        }
    }
}

// 3. Process Class Records & Compute Grades for each class
$classGradesData = [];
$totalGradedScores = 0;
$sumGradedPercentage = 0;
$passedClassesCount = 0;

foreach ($enrolledClasses as $c) {
    $cid = intval($c['id']);
    
    // Weights
    $wq = $conn->query("SELECT * FROM class_record_weights WHERE class_id = $cid");
    $weights = ($wq && $wq->num_rows > 0) ? array_merge(GradingEngine::DEFAULT_WEIGHTS, $wq->fetch_assoc()) : GradingEngine::DEFAULT_WEIGHTS;
    if (!isset($weights['extra_weights'])) $weights['extra_weights'] = '[]';
    
    // Columns
    $allColsQ = $conn->query("SELECT * FROM class_record_columns WHERE class_id = $cid ORDER BY component, sort_order, id");
    $allColumns = [];
    if ($allColsQ) {
        while ($r = $allColsQ->fetch_assoc()) $allColumns[] = $r;
    }
    
    $midtermCols = array_filter($allColumns, fn($col) => $col['term'] === 'midterm');
    $finalCols   = array_filter($allColumns, fn($col) => $col['term'] === 'final');
    
    // Scores
    $scoresQ = $conn->query("SELECT * FROM class_record_scores WHERE class_id = $cid AND student_code = '$uc'");
    $scores = [];
    if ($scoresQ) {
        while ($r = $scoresQ->fetch_assoc()) {
            $scores[$r['column_id']][$r['student_code']] = $r['score'];
        }
    }
    
    // Organize by component
    $organizeCols = function($colList) {
        $res = ['written'=>[], 'performance'=>[], 'exam'=>[], 'deportment'=>[], 'attendance'=>[]];
        foreach ($colList as $col) {
            if ($col['component'] === 'deportment') {
                $res['deportment'][] = $col;
            } elseif (!empty($col['session_id']) || $col['component'] === 'attendance') {
                $res['attendance'][] = $col;
            } else {
                $k = $col['component'];
                if (!isset($res[$k])) $res[$k] = [];
                $res[$k][] = $col;
            }
        }
        return $res;
    };
    
    $midtermColsByComp = $organizeCols($midtermCols);
    $finalColsByComp   = $organizeCols($finalCols);
    
    $midtermComputed = GradingEngine::computeStudentGrade($uc, $midtermColsByComp, $scores, $weights);
    $finalComputed   = GradingEngine::computeStudentGrade($uc, $finalColsByComp, $scores, $weights);
    
    // ONLY show grades after the teacher sends / publishes them!
    $pubMidterm = $publishedGradesMap[$cid]['midterm'] ?? null;
    $pubFinal   = $publishedGradesMap[$cid]['final'] ?? null;
    
    $midGradeVal = ($pubMidterm !== null) ? floatval($pubMidterm['grade']) : null;
    $finGradeVal = ($pubFinal !== null)   ? floatval($pubFinal['grade'])   : null;
    
    // Term weights
    $midPct = floatval($weights['midterm_weight'] ?? 40) / 100.0;
    $finPct = floatval($weights['final_weight'] ?? 60) / 100.0;
    
    $overallVal = null;
    if ($midGradeVal !== null && $finGradeVal !== null) {
        $overallVal = round(($midGradeVal * $midPct) + ($finGradeVal * $finPct), 2);
    } elseif ($finGradeVal !== null) {
        $overallVal = $finGradeVal;
    }
    
    // Status - strictly based on teacher submission
    if ($overallVal !== null) {
        $totalGradedScores++;
        $sumGradedPercentage += $overallVal;
        if ($overallVal >= 75.0) {
            $status = 'Passed (Official)';
            $statusColor = '#10b981';
            $passedClassesCount++;
        } else {
            $status = 'Failed (Official)';
            $statusColor = '#ef4444';
        }
    } elseif ($midGradeVal !== null) {
        $status = 'Midterm Released';
        $statusColor = ($midGradeVal >= 75.0) ? '#10b981' : '#0284c7';
    } else {
        $status = 'Pending Teacher Release';
        $statusColor = '#f59e0b';
    }
    
    $classGradesData[] = [
        'class'           => $c,
        'weights'         => $weights,
        'pubMidterm'      => $pubMidterm,
        'pubFinal'        => $pubFinal,
        'midGradeVal'     => $midGradeVal,
        'finGradeVal'     => $finGradeVal,
        'overallVal'      => $overallVal,
        'midTransmute'    => ($midGradeVal !== null) ? transmuteGradePoint($midGradeVal) : null,
        'finTransmute'    => ($finGradeVal !== null) ? transmuteGradePoint($finGradeVal) : null,
        'overallTransmute'=> ($overallVal !== null) ? transmuteGradePoint($overallVal) : null,
        'status'          => $status,
        'statusColor'     => $statusColor,
        'hasOfficial'     => ($pubMidterm !== null || $pubFinal !== null)
    ];
}

// Calculate GWA ONLY from officially released teacher grades
$gwaPercentage = ($totalGradedScores > 0) ? round($sumGradedPercentage / $totalGradedScores, 2) : null;
$gwaTransmute  = ($gwaPercentage !== null) ? transmuteGradePoint($gwaPercentage) : ['pt' => '—', 'desc' => 'Pending Release', 'color' => '#94a3b8'];

// Academic standing
if ($gwaPercentage !== null) {
    if ($gwaPercentage >= 92.0) {
        $academicStanding = "Dean's List Standing 🏆";
        $standingColor = '#10b981';
    } elseif ($gwaPercentage >= 83.0) {
        $academicStanding = "Good Academic Standing 🌟";
        $standingColor = '#2563eb';
    } elseif ($gwaPercentage >= 75.0) {
        $academicStanding = "Regular Passing Standing 👍";
        $standingColor = '#0284c7';
    } else {
        $academicStanding = "Academic Alert / Needs Assistance ⚠️";
        $standingColor = '#ef4444';
    }
} else {
    $academicStanding = 'Pending Teacher Submission ⏳';
    $standingColor = '#f59e0b';
}

// 4. Fetch Recent Graded Activity (Quizzes & Assignments)
$recentQuizzes = $conn->query("
    SELECT qs.score, qs.total_score, qs.submitted_at, qs.essay_feedback, q.title, q.id AS quiz_id, c.class_name
    FROM quiz_submissions qs
    JOIN quizzes q ON qs.quiz_id = q.id
    JOIN classes c ON q.class_id = c.id
    WHERE qs.student_code = '$uc'
    ORDER BY qs.submitted_at DESC LIMIT 5
");

$recentAssignments = $conn->query("
    SELECT s.grade, s.submitted_at, a.title, a.points, c.class_name
    FROM assignment_submissions s
    JOIN assignments a ON s.assignment_id = a.id
    JOIN classes c ON a.class_id = c.id
    WHERE s.student_code = '$uc' AND s.grade IS NOT NULL
    ORDER BY s.submitted_at DESC LIMIT 5
");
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
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800;900&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="dist/css/cenlearn.css?v=3.0">
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="dist/css/cenlearn-student-ui.css?v=1.2">
  <style>
    * { box-sizing: border-box; }
    html, body { margin: 0; padding: 0; overflow-x: hidden; font-family: 'Inter', sans-serif; background: #f0f4f8; color: #1e293b; }

    /* Sidebar */
    .sd-sidebar {
      position: fixed; top: 0; left: 0; width: 260px; height: 100vh;
      background: linear-gradient(180deg, #0c1a2e 0%, #0f2d4a 55%, #0f5f80 100%);
      display: flex; flex-direction: column; z-index: 200;
      transition: transform .3s cubic-bezier(.4,0,.2,1);
      transform: translateX(-260px);
    }
    .sd-sidebar.open { transform: translateX(0); }
    @media(min-width:901px){ .sd-sidebar { transform: translateX(0); } }
    .sb-brand { padding: 26px 22px 18px; border-bottom: 1px solid rgba(255,255,255,.08); }
    .sb-logo { width: 40px; height: 40px; border-radius: 10px; background: linear-gradient(135deg, #1792bb, #0f5f80); display: inline-flex; align-items: center; justify-content: center; margin-bottom: 10px; box-shadow: 0 4px 12px rgba(23,146,187,.4); }
    .sb-logo i { color: #fff; font-size: 17px; }
    .sb-brand h2 { color: #fff; font-size: 19px; font-weight: 800; margin: 0; }
    .sb-brand h2 span { color: #38bdf8; }
    .sb-brand p { color: rgba(255,255,255,.35); font-size: 10px; margin: 2px 0 0; }
    .sb-nav { flex: 1; padding: 14px 0; overflow-y: auto; }
    .sb-section { padding: 8px 22px 4px; font-size: 9px; font-weight: 700; color: rgba(255,255,255,.25); letter-spacing: 1.4px; text-transform: uppercase; }
    .sb-nav ul { list-style: none; margin: 0; padding: 0; }
    .sb-nav li a { display: flex; align-items: center; gap: 11px; padding: 10px 22px; color: rgba(255,255,255,.6); text-decoration: none; font-size: 13px; font-weight: 500; transition: all .2s; border-left: 3px solid transparent; }
    .sb-nav li a:hover { background: rgba(255,255,255,.07); color: #fff; }
    .sb-nav li.active a { background: rgba(56,189,248,.12); color: #fff; border-left-color: #38bdf8; }
    .sb-nav li a i { width: 17px; text-align: center; font-size: 14px; }

    /* Main Area */
    .sd-main { margin-left: 0; min-height: 100vh; display: flex; flex-direction: column; }
    @media(min-width:901px){ .sd-main { margin-left: 260px; } }
    .sd-topbar { background: #fff; padding: 0 28px; height: 64px; display: flex; align-items: center; justify-content: space-between; border-bottom: 1px solid #e2e8f0; position: sticky; top: 0; z-index: 50; box-shadow: 0 1px 4px rgba(0,0,0,.04); }
    .sd-topbar-title h3 { font-size: 16px; font-weight: 800; color: #0f172a; margin: 0; }
    .sd-topbar-title p { font-size: 12px; color: #64748b; margin: 0; }
    .sd-content { padding: 24px 28px 48px; flex: 1; }

    /* Hero Banner */
    .grades-hero {
      background: linear-gradient(135deg, #0c1a2e 0%, #0f375c 40%, #1792bb 100%);
      border-radius: 18px; padding: 28px 32px; color: #fff; margin-bottom: 24px;
      box-shadow: 0 10px 25px -5px rgba(15, 55, 92, 0.3);
      display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 20px;
      position: relative; overflow: hidden;
    }
    .grades-hero::after {
      content: ''; position: absolute; right: -50px; bottom: -50px; width: 220px; height: 220px;
      background: radial-gradient(circle, rgba(56,189,248,0.2) 0%, transparent 70%);
      pointer-events: none;
    }
    .hero-gwa-card {
      background: rgba(255, 255, 255, 0.12);
      border: 1px solid rgba(255, 255, 255, 0.25);
      backdrop-filter: blur(10px);
      padding: 16px 22px; border-radius: 14px; text-align: right;
      display: flex; flex-direction: column; align-items: flex-end;
    }
    .hero-gwa-val { font-size: 32px; font-weight: 900; line-height: 1; color: #fff; }
    .hero-gwa-pt { font-size: 14px; font-weight: 700; color: #38bdf8; margin-top: 4px; }
    .hero-standing-pill {
      margin-top: 8px; font-size: 11px; font-weight: 700; padding: 4px 10px; border-radius: 20px;
      background: rgba(255, 255, 255, 0.2); color: #fff;
    }

    /* Metric Grid */
    .metric-grid {
      display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 16px; margin-bottom: 24px;
    }
    .metric-card {
      background: #fff; border-radius: 14px; border: 1px solid #e2e8f0; padding: 18px 20px;
      display: flex; align-items: center; gap: 16px; box-shadow: 0 1px 3px rgba(0,0,0,0.04);
      transition: transform .2s, box-shadow .2s;
    }
    .metric-card:hover { transform: translateY(-2px); box-shadow: 0 4px 12px rgba(0,0,0,0.06); }
    .metric-icon {
      width: 48px; height: 48px; border-radius: 12px; display: flex; align-items: center; justify-content: center;
      font-size: 20px; color: #fff; flex-shrink: 0;
    }
    .metric-data h4 { font-size: 22px; font-weight: 800; margin: 0 0 2px; color: #0f172a; }
    .metric-data span { font-size: 12px; font-weight: 600; color: #64748b; }

    /* Filter & Controls */
    .controls-bar {
      background: #fff; border-radius: 14px; border: 1px solid #e2e8f0; padding: 14px 18px; margin-bottom: 24px;
      display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 14px;
      box-shadow: 0 1px 3px rgba(0,0,0,0.03);
    }
    .search-box {
      position: relative; width: 280px; max-width: 100%;
    }
    .search-box input {
      width: 100%; padding: 8px 14px 8px 34px; font-size: 13px; border-radius: 8px; border: 1px solid #cbd5e1;
      outline: none; transition: border-color .2s;
    }
    .search-box input:focus { border-color: #1792bb; }
    .search-box i { position: absolute; left: 12px; top: 11px; color: #94a3b8; font-size: 13px; }

    .term-pill-group {
      display: inline-flex; background: #f1f5f9; border-radius: 10px; padding: 3px; gap: 4px;
    }
    .term-pill {
      padding: 6px 14px; border-radius: 8px; font-size: 12px; font-weight: 600; color: #64748b;
      cursor: pointer; border: none; background: transparent; transition: all .2s;
    }
    .term-pill.active { background: #fff; color: #0f172a; box-shadow: 0 1px 3px rgba(0,0,0,0.08); }

    /* Class Grade Card */
    .class-grade-card {
      background: #fff; border-radius: 16px; border: 1px solid #e2e8f0; margin-bottom: 20px;
      overflow: hidden; box-shadow: 0 2px 6px rgba(0,0,0,0.03); transition: box-shadow .2s;
    }
    .class-grade-card:hover { box-shadow: 0 6px 16px rgba(0,0,0,0.06); }
    .card-top {
      padding: 18px 24px; border-bottom: 1px solid #f1f5f9; display: flex; align-items: center;
      justify-content: space-between; flex-wrap: wrap; gap: 12px; background: #fafbfc;
    }
    .class-info-wrap h4 { font-size: 16px; font-weight: 800; color: #0f172a; margin: 0 0 4px; }
    .class-info-wrap p { font-size: 12px; color: #64748b; margin: 0; font-weight: 500; }
    .card-grades-body { padding: 22px 24px; }

    .grade-term-cols {
      display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 16px; margin-bottom: 20px;
    }
    .term-grade-box {
      background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 12px; padding: 14px 16px;
      position: relative;
    }
    .term-grade-box.highlight {
      background: linear-gradient(135deg, #f0fdf4 0%, #e0f2fe 100%);
      border-color: #bae6fd;
    }
    .term-label { font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px; color: #64748b; margin-bottom: 8px; display: flex; align-items: center; justify-content: space-between; }
    .term-score-val { font-size: 22px; font-weight: 900; color: #0f172a; line-height: 1.1; }
    .term-score-pt { font-size: 13px; font-weight: 700; margin-top: 4px; display: flex; align-items: center; gap: 6px; }

    /* Components Bar */
    .comp-bar-container {
      background: #f8fafc; border-radius: 10px; padding: 14px 16px; border: 1px solid #e2e8f0;
      margin-top: 14px;
    }
    .comp-title { font-size: 11px; font-weight: 700; text-transform: uppercase; color: #64748b; margin-bottom: 8px; }
    .comp-chips { display: flex; flex-wrap: wrap; gap: 8px; }
    .comp-chip {
      background: #fff; border: 1px solid #cbd5e1; border-radius: 6px; padding: 4px 10px; font-size: 11px;
      font-weight: 600; color: #334155; display: inline-flex; align-items: center; gap: 5px;
    }
    .comp-chip strong { color: #0f172a; }

    .btn-cenlearn {
      background: linear-gradient(135deg, #1792bb, #0f5f80); color: #fff; font-size: 12px; font-weight: 600;
      padding: 8px 16px; border-radius: 8px; border: none; text-decoration: none; display: inline-flex;
      align-items: center; gap: 6px; transition: all .2s;
    }
    .btn-cenlearn:hover { color: #fff; opacity: .92; transform: translateY(-1px); }

    .btn-outline-cenlearn {
      background: #fff; border: 1px solid #cbd5e1; color: #334155; font-size: 12px; font-weight: 600;
      padding: 7px 14px; border-radius: 8px; text-decoration: none; display: inline-flex; align-items: center;
      gap: 6px; transition: all .2s;
    }
    .btn-outline-cenlearn:hover { background: #f8fafc; border-color: #94a3b8; color: #0f172a; }

    @media (max-width: 768px) {
      .grades-hero-inner {
        flex-direction: column !important;
        align-items: flex-start !important;
        gap: 16px !important;
        padding: 20px 18px !important;
      }
      .hero-gwa-card {
        width: 100% !important;
        text-align: left !important;
        align-items: flex-start !important;
      }
      .metric-grid {
        grid-template-columns: repeat(2, 1fr) !important;
        gap: 10px !important;
      }
      .card-top {
        padding: 14px 16px !important;
      }
      .card-grades-body {
        padding: 16px 14px !important;
      }
      .controls-bar {
        padding: 12px 14px !important;
      }
      .search-box {
        width: 100% !important;
      }
    }
    @media (max-width: 480px) {
      .metric-grid {
        grid-template-columns: 1fr !important;
      }
      .grade-term-cols {
        grid-template-columns: 1fr !important;
        gap: 10px !important;
      }
      .term-pill-group {
        width: 100% !important;
      }
      .term-pill {
        flex: 1 !important;
        text-align: center !important;
      }
    }

    /* Print Styles */
    @media print {
      .sd-sidebar, .sd-topbar, .no-print, .controls-bar { display: none !important; }
      .sd-main { margin-left: 0 !important; }
      .sd-content { padding: 0 !important; }
      .class-grade-card { break-inside: avoid; border: 1px solid #bbb !important; box-shadow: none !important; }
      .grades-hero { background: #0c1a2e !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    }
  </style>
</head>
<body class="stu-ui">

<div class="cl-sidebar-overlay" id="sidebarOverlay" onclick="closeSidebar()"></div>

<aside class="stu-sb" id="sidebar">
  <div class="stu-sb-brand">
    <div class="stu-sb-logo" style="background:transparent;box-shadow:none;"><img src="<?php echo cenlearn_base_url(); ?>/dist/img/cenlearn_logo.png" alt="CenLearn Logo" style="width:100%;height:100%;object-fit:contain;border-radius:50%;display:block;"></div>
    <h2>Cen<span>Learn</span></h2>
  </div>
  <p class="stu-sb-tag">Learning Management System</p>
  <nav class="stu-sb-nav">
    <div class="stu-sb-sec">Student Menu</div>
    <ul>
      <li><a href="dashboard"><i class="fa fa-th-large"></i> Dashboard</a></li>
      <li><a href="classes"><i class="fa fa-book"></i> My Classes</a></li>
      <li><a href="meeting_room"><i class="fa fa-video-camera"></i> Meeting Room</a></li>
      <li><a href="quizzes"><i class="fa fa-question-circle"></i> My Quizzes</a></li>
      <li><a href="study_plan_history"><i class="fa fa-history"></i> Study Plan History</a></li>
      <li class="active"><a href="grades"><i class="fa fa-bar-chart"></i> Grades</a></li>
    </ul>
  </nav>
  <div class="stu-sb-foot">
    <div class="stu-sb-user">
      <div class="stu-sb-av"><?php echo htmlspecialchars($initials); ?></div>
      <div class="stu-sb-meta">
        <strong><?php echo htmlspecialchars($user['first_name'].' '.$user['last_name']); ?></strong>
        <span>Student</span>
      </div>
    </div>
    <a href="logout" class="stu-sb-out"><i class="fa fa-sign-out"></i> Sign Out</a>
  </div>
</aside>

<div class="sd-main">
  <header class="sd-topbar">
    <div style="display:flex;align-items:center;gap:12px;">
      <button class="cl-hamburger" onclick="openSidebar()" aria-label="Menu"><i class="fa fa-bars"></i></button>
      <div class="sd-topbar-title">
        <h3>Grades</h3>
        <p>Comprehensive academic records & official term evaluation</p>
      </div>
    </div>
    <div class="no-print" style="display:flex;align-items:center;gap:10px;">
      <button class="btn-outline-cenlearn" onclick="window.print()">
        <i class="fa fa-print"></i> Print Grade Slip
      </button>
      <button class="btn-outline-cenlearn" data-toggle="modal" data-target="#scaleModal">
        <i class="fa fa-info-circle"></i> Grading Scale
      </button>
    </div>
  </header>

  <div class="sd-content">

    <!-- Hero Banner -->
    <div class="grades-hero">
      <div>
        <div style="display:inline-flex;align-items:center;gap:6px;background:rgba(255,255,255,0.15);padding:4px 12px;border-radius:20px;font-size:11px;font-weight:700;letter-spacing:0.5px;text-transform:uppercase;margin-bottom:10px;">
          <i class="fa fa-id-card-o"></i> Student Academic Record
        </div>
        <h2 style="font-size:24px;font-weight:900;margin:0 0 6px;color:#fff;">
          <?php echo htmlspecialchars($fullName); ?>
        </h2>
        <p style="font-size:13px;color:rgba(255,255,255,0.85);margin:0;max-width:560px;line-height:1.5;">
          Student ID: <strong><?php echo htmlspecialchars($uc); ?></strong> &bull;
          Program: <strong><?php echo htmlspecialchars($user['program_code'] ?: 'Enrolled Student'); ?></strong> &bull;
          <?php echo date('F j, Y'); ?>
        </p>
      </div>

      <div class="hero-gwa-card">
        <div style="font-size:11px;font-weight:700;letter-spacing:0.8px;text-transform:uppercase;color:rgba(255,255,255,0.75);">General Weighted Avg</div>
        <div class="hero-gwa-val"><?php echo ($gwaPercentage !== null) ? number_format($gwaPercentage, 2).'%' : '—'; ?></div>
        <div class="hero-gwa-pt">
          <?php if($gwaPercentage !== null): ?>
            Transmuted: <?php echo $gwaTransmute['pt']; ?> (<?php echo $gwaTransmute['desc']; ?>)
          <?php else: ?>
            Awaiting Teacher Release
          <?php endif; ?>
        </div>
        <div class="hero-standing-pill"><?php echo $academicStanding; ?></div>
      </div>
    </div>

    <!-- Quick Metric Cards -->
    <div class="metric-grid">
      <div class="metric-card">
        <div class="metric-icon" style="background:linear-gradient(135deg, #10b981, #059669);"><i class="fa fa-graduation-cap"></i></div>
        <div class="metric-data">
          <h4><?php echo ($gwaPercentage !== null) ? $gwaTransmute['pt'] : '—'; ?></h4>
          <span>College GWA Rating</span>
        </div>
      </div>
      <div class="metric-card">
        <div class="metric-icon" style="background:linear-gradient(135deg, #2563eb, #1d4ed8);"><i class="fa fa-book"></i></div>
        <div class="metric-data">
          <h4><?php echo count($enrolledClasses); ?></h4>
          <span>Enrolled Subjects</span>
        </div>
      </div>
      <div class="metric-card">
        <div class="metric-icon" style="background:linear-gradient(135deg, #0284c7, #0369a1);"><i class="fa fa-check-circle"></i></div>
        <div class="metric-data">
          <h4><?php echo $passedClassesCount; ?> / <?php echo max(1, count($enrolledClasses)); ?></h4>
          <span>Subjects Passed / In Good Standing</span>
        </div>
      </div>
      <div class="metric-card">
        <div class="metric-icon" style="background:linear-gradient(135deg, #8b5cf6, #6d28d9);"><i class="fa fa-certificate"></i></div>
        <div class="metric-data">
          <h4><?php echo count($allPublishedGrades); ?></h4>
          <span>Official Released Term Grades</span>
        </div>
      </div>
    </div>

    <!-- Filter & Search Controls Bar -->
    <div class="controls-bar no-print">
      <div class="search-box">
        <i class="fa fa-search"></i>
        <input type="text" id="classSearchInput" placeholder="Search class or professor..." onkeyup="filterClassCards()">
      </div>

      <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
        <span style="font-size:12px;font-weight:700;color:#64748b;">Filter Term:</span>
        <div class="term-pill-group">
          <button class="term-pill active" onclick="setTermFilter('all', this)">All Terms</button>
          <button class="term-pill" onclick="setTermFilter('midterm', this)">Midterm</button>
          <button class="term-pill" onclick="setTermFilter('final', this)">Final Term</button>
        </div>
      </div>
    </div>

    <?php if(empty($classGradesData)): ?>
    <div class="class-grade-card" style="padding:48px 24px;text-align:center;">
      <i class="fa fa-folder-open-o fa-3x" style="color:#94a3b8;margin-bottom:12px;display:block;"></i>
      <h4 style="font-weight:800;color:#0f172a;margin:0 0 6px;">No Active Enrolled Classes</h4>
      <p style="font-size:13px;color:#64748b;margin:0 auto 18px;max-width:420px;">You are not currently enrolled in any active class records. Once enrolled, your grades and subject performance will display here.</p>
      <a href="classes" class="btn-cenlearn"><i class="fa fa-book"></i> View Available Classes</a>
    </div>
    <?php else: ?>

    <!-- Enrolled Classes Grade Cards List -->
    <div id="classCardsContainer">
      <?php foreach($classGradesData as $item):
        $c = $item['class'];
        $cid = $c['id'];
        $teacherName = trim(($c['teacher_first'] ?? '').' '.($c['teacher_last'] ?? ''));
        if(!$teacherName) $teacherName = 'Assigned Instructor';
      ?>
      <div class="class-grade-card item-card" data-title="<?php echo strtolower(htmlspecialchars($c['class_name'].' '.$c['subject'].' '.$teacherName)); ?>">
        
        <div class="card-top">
          <div class="class-info-wrap">
            <h4>
              <a href="class_view?id=<?php echo $cid; ?>" style="color:#0f172a;text-decoration:none;">
                <?php echo htmlspecialchars($c['class_name']); ?>
              </a>
            </h4>
            <p>
              <i class="fa fa-bookmark" style="color:#1792bb;"></i> <?php echo htmlspecialchars($c['subject'] ?: 'Subject'); ?>
              &bull; <i class="fa fa-user" style="color:#64748b;"></i> Prof. <?php echo htmlspecialchars($teacherName); ?>
            </p>
          </div>

          <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
            <span style="font-size:11px;font-weight:700;padding:4px 10px;border-radius:6px;background:<?php echo $item['statusColor']; ?>18;color:<?php echo $item['statusColor']; ?>;border:1px solid <?php echo $item['statusColor']; ?>40;">
              <?php echo $item['status']; ?>
            </span>
            <a href="class_record?id=<?php echo $cid; ?>" class="btn-outline-cenlearn">
              <i class="fa fa-table"></i> View Grades
            </a>
          </div>
        </div>

        <div class="card-grades-body">
          <div class="grade-term-cols">
            
            <!-- Midterm Box -->
            <div class="term-grade-box col-midterm">
              <div class="term-label">
                <span>Midterm Term</span>
                <?php if($item['pubMidterm']): ?>
                  <span style="background:#dcfce7;color:#15803d;padding:2px 8px;border-radius:4px;font-size:10px;font-weight:700;"><i class="fa fa-check-circle"></i> Officially Sent</span>
                <?php else: ?>
                  <span style="background:#fef3c7;color:#b45309;padding:2px 8px;border-radius:4px;font-size:10px;font-weight:700;"><i class="fa fa-clock-o"></i> Not Sent Yet</span>
                <?php endif; ?>
              </div>
              <?php if($item['pubMidterm']): ?>
                <div class="term-score-val">
                  <?php echo number_format($item['midGradeVal'], 2); ?>%
                </div>
                <div class="term-score-pt" style="color:<?php echo $item['midTransmute']['color']; ?>;">
                  <?php echo $item['midTransmute']['pt']; ?> &bull; <?php echo $item['midTransmute']['desc']; ?>
                </div>
                <div style="font-size:11px;color:#64748b;margin-top:6px;">
                  <i class="fa fa-calendar-check-o"></i> Sent: <?php echo date('M d, Y', strtotime($item['pubMidterm']['published_at'])); ?>
                </div>
              <?php else: ?>
                <div class="term-score-val" style="color:#f59e0b;font-size:15px;font-weight:700;padding:6px 0;">
                  <i class="fa fa-hourglass-half"></i> Pending Teacher Release
                </div>
                <div class="term-score-pt" style="color:#94a3b8;font-size:11px;font-weight:500;">
                  Grades will display once submitted by instructor
                </div>
              <?php endif; ?>
            </div>

            <!-- Final Box -->
            <div class="term-grade-box col-final">
              <div class="term-label">
                <span>Final Term</span>
                <?php if($item['pubFinal']): ?>
                  <span style="background:#dcfce7;color:#15803d;padding:2px 8px;border-radius:4px;font-size:10px;font-weight:700;"><i class="fa fa-check-circle"></i> Officially Sent</span>
                <?php else: ?>
                  <span style="background:#fef3c7;color:#b45309;padding:2px 8px;border-radius:4px;font-size:10px;font-weight:700;"><i class="fa fa-clock-o"></i> Not Sent Yet</span>
                <?php endif; ?>
              </div>
              <?php if($item['pubFinal']): ?>
                <div class="term-score-val">
                  <?php echo number_format($item['finGradeVal'], 2); ?>%
                </div>
                <div class="term-score-pt" style="color:<?php echo $item['finTransmute']['color']; ?>;">
                  <?php echo $item['finTransmute']['pt']; ?> &bull; <?php echo $item['finTransmute']['desc']; ?>
                </div>
                <div style="font-size:11px;color:#64748b;margin-top:6px;">
                  <i class="fa fa-calendar-check-o"></i> Sent: <?php echo date('M d, Y', strtotime($item['pubFinal']['published_at'])); ?>
                </div>
              <?php else: ?>
                <div class="term-score-val" style="color:#f59e0b;font-size:15px;font-weight:700;padding:6px 0;">
                  <i class="fa fa-hourglass-half"></i> Pending Teacher Release
                </div>
                <div class="term-score-pt" style="color:#94a3b8;font-size:11px;font-weight:500;">
                  Grades will display once submitted by instructor
                </div>
              <?php endif; ?>
            </div>

            <!-- Overall Subject Grade Box -->
            <div class="term-grade-box highlight">
              <div class="term-label">
                <span style="color:#0369a1;font-weight:800;">Overall Subject Grade</span>
                <span style="color:#0284c7;font-size:10px;font-weight:700;">
                  <?php echo $item['weights']['midterm_weight'] ?? 40; ?>% Mid / <?php echo $item['weights']['final_weight'] ?? 60; ?>% Fin
                </span>
              </div>
              <?php if($item['overallVal'] !== null): ?>
                <div class="term-score-val" style="color:#0c4a6e;">
                  <?php echo number_format($item['overallVal'], 2); ?>%
                </div>
                <div class="term-score-pt" style="color:<?php echo $item['overallTransmute']['color']; ?>;font-weight:800;">
                  <?php echo $item['overallTransmute']['pt']; ?> &bull; <?php echo $item['overallTransmute']['desc']; ?>
                </div>
                <div style="font-size:11px;color:#0284c7;margin-top:6px;font-weight:700;">
                  <i class="fa fa-check-circle"></i> Officially Finalized
                </div>
              <?php else: ?>
                <div class="term-score-val" style="color:#f59e0b;font-size:15px;font-weight:700;padding:6px 0;">
                  <i class="fa fa-hourglass-half"></i> Pending Teacher Release
                </div>
                <div class="term-score-pt" style="color:#94a3b8;font-size:11px;font-weight:500;">
                  Awaiting official submission of required terms
                </div>
              <?php endif; ?>
            </div>

          </div>

          <!-- Component Weights Summary -->
          <div class="comp-bar-container">
            <div class="comp-title">Assessment Weights Configured by Instructor:</div>
            <div class="comp-chips">
              <span class="comp-chip"><i class="fa fa-pencil-square-o" style="color:#2563eb;"></i> Quizzes / Written: <strong><?php echo $item['weights']['written_pct'] ?? 20; ?>%</strong></span>
              <span class="comp-chip"><i class="fa fa-laptop" style="color:#10b981;"></i> Performance: <strong><?php echo $item['weights']['performance_pct'] ?? 20; ?>%</strong></span>
              <span class="comp-chip"><i class="fa fa-file-text-o" style="color:#8b5cf6;"></i> Term Exam: <strong><?php echo $item['weights']['exam_pct'] ?? 40; ?>%</strong></span>
              <span class="comp-chip"><i class="fa fa-smile-o" style="color:#f59e0b;"></i> Deportment: <strong><?php echo $item['weights']['deportment_pct'] ?? 10; ?>%</strong></span>
              <span class="comp-chip"><i class="fa fa-calendar-check-o" style="color:#06b6d4;"></i> Attendance: <strong><?php echo $item['weights']['attendance_pct'] ?? 10; ?>%</strong></span>
            </div>
          </div>

        </div>

      </div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <!-- Officially Released Term Grades Table Card -->
    <?php if(!empty($allPublishedGrades)): ?>
    <div class="class-grade-card" style="margin-top:30px;">
      <div class="card-top" style="background:linear-gradient(135deg, #0c1a2e, #1792bb);color:#fff;">
        <div>
          <h4 style="color:#fff;margin:0 0 4px;"><i class="fa fa-graduation-cap"></i> Officially Released Term Records</h4>
          <p style="color:rgba(255,255,255,0.85);margin:0;font-size:12px;">Official grade submissions posted and approved by class instructors</p>
        </div>
      </div>
      <div style="padding:16px;overflow-x:auto;">
        <table class="table table-hover" style="font-size:13px;margin:0;border-collapse:collapse;width:100%;">
          <thead>
            <tr style="color:#64748b;font-weight:700;text-transform:uppercase;font-size:11px;border-bottom:2px solid #e2e8f0;text-align:left;">
              <th style="padding:10px 8px;">Subject & Class</th>
              <th style="padding:10px 8px;">Instructor</th>
              <th style="padding:10px 8px;">Term</th>
              <th style="padding:10px 8px;">Grade %</th>
              <th style="padding:10px 8px;">College Transmuted</th>
              <th style="padding:10px 8px;">Status</th>
              <th style="padding:10px 8px;">Release Date</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach($allPublishedGrades as $pg):
              $tBadge = $pg['term'] === 'midterm' ? 'background:#d1fae5;color:#065f46;' : 'background:#e0e7ff;color:#3730a3;';
              $remBadge = $pg['remarks'] === 'Passed' ? 'background:#dcfce7;color:#166534;' : 'background:#fee2e2;color:#991b1b;';
            ?>
            <tr style="border-bottom:1px solid #f1f5f9;">
              <td style="padding:12px 8px;">
                <strong style="color:#0f172a;"><?php echo htmlspecialchars($pg['class_name']); ?></strong>
                <span style="font-size:11px;color:#64748b;display:block;"><?php echo htmlspecialchars($pg['subject'] ?: 'Subject'); ?></span>
              </td>
              <td style="padding:12px 8px;vertical-align:middle;color:#475569;font-size:12px;">
                Prof. <?php echo htmlspecialchars(($pg['teacher_first'] ?? '').' '.($pg['teacher_last'] ?? '')); ?>
              </td>
              <td style="padding:12px 8px;vertical-align:middle;">
                <span style="padding:3px 8px;border-radius:6px;font-weight:700;font-size:10px;text-transform:uppercase;<?php echo $tBadge; ?>"><?php echo htmlspecialchars($pg['term']); ?></span>
              </td>
              <td style="padding:12px 8px;vertical-align:middle;font-weight:800;font-size:14px;color:#0f172a;">
                <?php echo number_format($pg['grade'], 2); ?>%
              </td>
              <td style="padding:12px 8px;vertical-align:middle;font-weight:800;color:#5b21b6;">
                <?php echo htmlspecialchars($pg['transmuted']); ?>
              </td>
              <td style="padding:12px 8px;vertical-align:middle;">
                <span style="padding:3px 8px;border-radius:6px;font-weight:700;font-size:10px;<?php echo $remBadge; ?>"><?php echo htmlspecialchars($pg['remarks']); ?></span>
              </td>
              <td style="padding:12px 8px;vertical-align:middle;color:#64748b;font-size:11px;">
                <?php echo date('M d, Y g:i A', strtotime($pg['published_at'])); ?>
              </td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
    <?php endif; ?>

    <!-- Recent Graded Work Section (Quizzes & Assignments) -->
    <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(min(100%, 280px), 1fr));gap:20px;margin-top:30px;">
      
      <!-- Recent Quizzes -->
      <div class="class-grade-card" style="margin-bottom:0;">
        <div class="card-top">
          <div class="class-info-wrap">
            <h4><i class="fa fa-question-circle" style="color:#1792bb;"></i> Recent Quiz Results</h4>
          </div>
          <a href="quizzes" class="btn-outline-cenlearn" style="font-size:11px;padding:4px 10px;">View All Quizzes</a>
        </div>
        <div style="padding:16px;">
          <?php if(!$recentQuizzes || $recentQuizzes->num_rows === 0): ?>
            <div style="text-align:center;padding:24px;color:#94a3b8;font-size:12px;">No quiz submissions recorded yet.</div>
          <?php else: ?>
            <?php while($rq = $recentQuizzes->fetch_assoc()):
              $qPct = ($rq['total_score'] > 0) ? round(($rq['score'] / $rq['total_score']) * 100) : 0;
              $qClr = ($qPct >= 75) ? '#10b981' : (($qPct >= 50) ? '#f59e0b' : '#ef4444');
            ?>
            <div style="display:flex;align-items:center;justify-content:space-between;padding:10px 0;border-bottom:1px solid #f1f5f9;gap:10px;">
              <div style="flex:1;min-width:0;">
                <strong style="display:block;font-size:13px;color:#0f172a;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;"><?php echo htmlspecialchars($rq['title']); ?></strong>
                <span style="font-size:11px;color:#64748b;"><?php echo htmlspecialchars($rq['class_name']); ?> &bull; <?php echo date('M d', strtotime($rq['submitted_at'])); ?></span>
              </div>
              <div style="text-align:right;">
                <span style="font-weight:800;font-size:13px;color:<?php echo $qClr; ?>;"><?php echo $rq['score']; ?> / <?php echo $rq['total_score']; ?></span>
                <span style="display:block;font-size:11px;color:#64748b;"><?php echo $qPct; ?>%</span>
              </div>
            </div>
            <?php endwhile; ?>
          <?php endif; ?>
        </div>
      </div>

      <!-- Recent Assignments -->
      <div class="class-grade-card" style="margin-bottom:0;">
        <div class="card-top">
          <div class="class-info-wrap">
            <h4><i class="fa fa-tasks" style="color:#10b981;"></i> Recent Assignment Scores</h4>
          </div>
          <a href="dashboard" class="btn-outline-cenlearn" style="font-size:11px;padding:4px 10px;">View Dashboard</a>
        </div>
        <div style="padding:16px;">
          <?php if(!$recentAssignments || $recentAssignments->num_rows === 0): ?>
            <div style="text-align:center;padding:24px;color:#94a3b8;font-size:12px;">No graded assignment submissions yet.</div>
          <?php else: ?>
            <?php while($ra = $recentAssignments->fetch_assoc()):
              $aPct = ($ra['points'] > 0) ? round(($ra['grade'] / $ra['points']) * 100) : 0;
              $aClr = ($aPct >= 75) ? '#10b981' : (($aPct >= 50) ? '#f59e0b' : '#ef4444');
            ?>
            <div style="display:flex;align-items:center;justify-content:space-between;padding:10px 0;border-bottom:1px solid #f1f5f9;gap:10px;">
              <div style="flex:1;min-width:0;">
                <strong style="display:block;font-size:13px;color:#0f172a;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;"><?php echo htmlspecialchars($ra['title']); ?></strong>
                <span style="font-size:11px;color:#64748b;"><?php echo htmlspecialchars($ra['class_name']); ?> &bull; <?php echo date('M d', strtotime($ra['submitted_at'])); ?></span>
              </div>
              <div style="text-align:right;">
                <span style="font-weight:800;font-size:13px;color:<?php echo $aClr; ?>;"><?php echo $ra['grade']; ?> / <?php echo $ra['points']; ?></span>
                <span style="display:block;font-size:11px;color:#64748b;"><?php echo $aPct; ?>%</span>
              </div>
            </div>
            <?php endwhile; ?>
          <?php endif; ?>
        </div>
      </div>

    </div>

  </div>
  <footer class="stu-footer">&copy; <?php echo date('Y'); ?> CenLearn LMS. All rights reserved.</footer>
</div>

<!-- Modal: Institutional Grading Scale Reference -->
<div class="modal fade" id="scaleModal" tabindex="-1" role="dialog" aria-labelledby="scaleModalLabel" aria-hidden="true">
  <div class="modal-dialog" role="document" style="max-width:560px;">
    <div class="modal-content" style="border-radius:16px;overflow:hidden;border:none;box-shadow:0 10px 30px rgba(0,0,0,0.2);">
      <div class="modal-header" style="background:linear-gradient(135deg,#0c1a2e,#1792bb);color:#fff;padding:16px 20px;">
        <h5 class="modal-title" id="scaleModalLabel" style="font-weight:800;color:#fff;display:flex;align-items:center;gap:8px;margin:0;">
          <i class="fa fa-table"></i> Institutional Grading Scale Reference
        </h5>
        <button type="button" class="close" data-dismiss="modal" aria-label="Close" style="color:#fff;opacity:0.8;font-size:24px;line-height:1;">
          <span aria-hidden="true">&times;</span>
        </button>
      </div>
      <div class="modal-body" style="padding:20px;">
        <p style="font-size:12px;color:#64748b;margin-bottom:14px;">
          CenLearn utilizes the standardized Philippine Collegiate grading transmutation scale with <strong>75.0%</strong> passing base:
        </p>
        <div class="table-responsive" style="margin:0;">
          <table class="table table-bordered table-striped" style="font-size:12px;margin:0;text-align:center;">
            <thead>
              <tr style="background:#f8fafc;color:#475569;font-weight:700;">
                <th style="text-align:center;">Raw Percentage</th>
                <th style="text-align:center;">Grade Point</th>
                <th style="text-align:center;">Equivalent Descriptor</th>
              </tr>
            </thead>
            <tbody>
              <tr><td>98.00% – 100.0%</td><td><strong style="color:#10b981;">1.00</strong></td><td><span class="badge" style="background:#dcfce7;color:#15803d;">Excellent</span></td></tr>
              <tr><td>95.00% – 97.99%</td><td><strong style="color:#10b981;">1.25</strong></td><td><span class="badge" style="background:#dcfce7;color:#15803d;">Superior</span></td></tr>
              <tr><td>92.00% – 94.99%</td><td><strong style="color:#059669;">1.50</strong></td><td><span class="badge" style="background:#dcfce7;color:#15803d;">Very Good</span></td></tr>
              <tr><td>89.00% – 91.99%</td><td><strong style="color:#059669;">1.75</strong></td><td><span class="badge" style="background:#ccfbf1;color:#0f766e;">Good</span></td></tr>
              <tr><td>86.00% – 88.99%</td><td><strong style="color:#2563eb;">2.00</strong></td><td><span class="badge" style="background:#dbeafe;color:#1e40af;">Very Satisfactory</span></td></tr>
              <tr><td>83.00% – 85.99%</td><td><strong style="color:#2563eb;">2.25</strong></td><td><span class="badge" style="background:#dbeafe;color:#1e40af;">Satisfactory</span></td></tr>
              <tr><td>80.00% – 82.99%</td><td><strong style="color:#0284c7;">2.50</strong></td><td><span class="badge" style="background:#e0f2fe;color:#0369a1;">Fair</span></td></tr>
              <tr><td>77.00% – 79.99%</td><td><strong style="color:#d97706;">2.75</strong></td><td><span class="badge" style="background:#fef3c7;color:#92400e;">Passing</span></td></tr>
              <tr><td>75.00% – 76.99%</td><td><strong style="color:#d97706;">3.00</strong></td><td><span class="badge" style="background:#fef3c7;color:#92400e;">Passing</span></td></tr>
              <tr style="background:#fef2f2;"><td>Below 75.00%</td><td><strong style="color:#ef4444;">5.00</strong></td><td><span class="badge" style="background:#fee2e2;color:#991b1b;">Failed</span></td></tr>
            </tbody>
          </table>
        </div>
      </div>
      <div class="modal-footer" style="padding:12px 20px;background:#fafbfc;">
        <button type="button" class="btn btn-default btn-sm" data-dismiss="modal">Close</button>
      </div>
    </div>
  </div>
</div>

<script src="bower_components/jquery/dist/jquery.min.js"></script>
<script src="bower_components/bootstrap/dist/js/bootstrap.min.js"></script>
<script src="dist/js/cenlearn-dialog.js?v=2.6"></script>
<script>
  function openSidebar() {
    document.getElementById('sidebar').classList.add('open');
    document.getElementById('sidebarOverlay').classList.add('open', 'active');
  }
  function closeSidebar() {
    document.getElementById('sidebar').classList.remove('open');
    document.getElementById('sidebarOverlay').classList.remove('open', 'active');
  }

  function filterClassCards() {
    const q = document.getElementById('classSearchInput').value.toLowerCase().trim();
    const cards = document.querySelectorAll('.item-card');
    cards.forEach(card => {
      const title = card.getAttribute('data-title') || '';
      if (!q || title.indexOf(q) !== -1) {
        card.style.display = '';
      } else {
        card.style.display = 'none';
      }
    });
  }

  function setTermFilter(term, btn) {
    document.querySelectorAll('.term-pill').forEach(p => p.classList.remove('active'));
    btn.classList.add('active');

    const midCols = document.querySelectorAll('.col-midterm');
    const finCols = document.querySelectorAll('.col-final');

    if (term === 'midterm') {
      midCols.forEach(el => el.style.display = '');
      finCols.forEach(el => el.style.display = 'none');
    } else if (term === 'final') {
      midCols.forEach(el => el.style.display = 'none');
      finCols.forEach(el => el.style.display = '');
    } else {
      midCols.forEach(el => el.style.display = '');
      finCols.forEach(el => el.style.display = '');
    }
  }
</script>
</body>
</html>
