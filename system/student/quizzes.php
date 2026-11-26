<?php
include '../includes/session.php';
include '../includes/conn.php';

$uc = $conn->real_escape_string($user['user_code']);
$initials = strtoupper(substr($user['first_name'],0,1).substr($user['last_name'],0,1));


// Get student's enrolled classes
$studentYear = intval($user['year_level'] ?? 0);
$activeYearCond = ($studentYear > 0)
    ? "AND (c.year_level IS NULL OR c.year_level = '' OR c.year_level = 0 OR CAST(c.year_level AS UNSIGNED) >= $studentYear)"
    : "";

$enrolledClassesQ = $conn->query("
    SELECT c.id, c.class_name, c.subject, c.section
    FROM class_members cm
    JOIN classes c ON cm.class_id = c.id
    WHERE cm.user_code = '$uc' AND (c.is_archived = 0 OR c.is_archived IS NULL) AND (c.is_subject_only = 0 OR c.is_subject_only IS NULL) $activeYearCond
    ORDER BY c.class_name ASC
");
$classes = [];
if($enrolledClassesQ) while($r = $enrolledClassesQ->fetch_assoc()) $classes[] = $r;

$classIds = array_column($classes, 'id');
$classFilter = intval($_GET['class_id'] ?? 0);

// Fetch all quizzes across enrolled classes
$quizzes = [];
if(!empty($classIds)){
    $idsStr = implode(',', $classIds);
    $whereClass = $classFilter > 0 ? "AND q.class_id = $classFilter" : "AND q.class_id IN ($idsStr)";
    
    $res = $conn->query("
        SELECT q.*, c.class_name, c.subject,
               (SELECT COUNT(*) FROM quiz_questions WHERE quiz_id = q.id) AS q_count,
               qs.id AS sub_id,
               qs.score AS score,
               qs.total_points AS total_points,
               qs.submitted_at AS submitted_at,
               COALESCE(qs.is_released, q.scores_released, 0) AS is_released,
               (SELECT COUNT(*) FROM quiz_retake_permissions WHERE quiz_id = q.id AND student_code = '$uc' AND is_used = 0) AS retake_allowed
        FROM quizzes q
        JOIN classes c ON q.class_id = c.id
        LEFT JOIN quiz_submissions qs ON qs.quiz_id = q.id AND qs.student_code = '$uc'
        WHERE q.is_active = 1 $whereClass
        GROUP BY q.id
        ORDER BY q.created_at DESC
    ");
    if($res){
        while($r = $res->fetch_assoc()){
            $quizzes[] = $r;
        }
    }
}

// Stats calculation
$totalQuizzes = count($quizzes);
$availableQuizzes = 0;
$upcomingQuizzes = 0;
$completedQuizzes = 0;
$missedQuizzes = 0;
$totalScoreEarned = 0;
$totalScorePossible = 0;

foreach($quizzes as $qz){
    $isSubmitted = !empty($qz['sub_id']);
    $hasRetake = !empty($qz['retake_allowed']) && intval($qz['retake_allowed']) > 0;
    $isDue = $qz['due_date'] && strtotime($qz['due_date']) < time();
    $isUpcoming = !empty($qz['start_date']) && strtotime($qz['start_date']) > time();
    $isReleased = intval($qz['is_released'] ?? 0) === 1;
    
    if($isSubmitted && !$hasRetake){
        $completedQuizzes++;
        if($isReleased){
            $totalScoreEarned += floatval($qz['score']);
            $totalScorePossible += intval($qz['total_points']);
        }
    } elseif($hasRetake){
        $availableQuizzes++;
    } elseif($isDue){
        $missedQuizzes++;
    } elseif($isUpcoming){
        $upcomingQuizzes++;
    } else {
        $availableQuizzes++;
    }
}

$avgPct = $totalScorePossible > 0 ? round(($totalScoreEarned / $totalScorePossible) * 100) : 0;
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>CenLearn — Bago City College</title>
  <link rel="icon" type="image/png" sizes="32x32" href="<?php echo cenlearn_base_url(); ?>/dist/img/favicon-32x32.png">
  <link rel="icon" type="image/png" sizes="16x16" href="<?php echo cenlearn_base_url(); ?>/dist/img/favicon-16x16.png">
  <link rel="shortcut icon" href="<?php echo cenlearn_base_url(); ?>/dist/img/favicon.ico">
  <link rel="apple-touch-icon" href="<?php echo cenlearn_base_url(); ?>/dist/img/favicon.png">
  <link rel="stylesheet" href="bower_components/bootstrap/dist/css/bootstrap.min.css">
  <link rel="stylesheet" href="bower_components/font-awesome/css/font-awesome.min.css">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="dist/css/cenlearn.css?v=3.0">
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="dist/css/cenlearn-student-ui.css?v=1.6">
  <style>
    *, *::before, *::after { box-sizing: border-box; }
    html,body{margin:0;padding:0;overflow-x:hidden;}
    body { font-family: 'Inter', sans-serif; background: #f0f4f8; color: #1e293b; }

    /* ── Sidebar ── */
    .sd-sidebar{position:fixed;top:0;left:0;width:260px;height:100vh;background:linear-gradient(180deg,#0c1a2e 0%,#0f2d4a 55%,#0f5f80 100%);display:flex;flex-direction:column;z-index:200;transition:transform .3s cubic-bezier(.4,0,.2,1);transform:translateX(-260px);}
    .sd-sidebar.open{transform:translateX(0);}
    @media(min-width:901px){.sd-sidebar{transform:translateX(0);}}
    .sb-brand{padding:26px 22px 18px;border-bottom:1px solid rgba(255,255,255,.08);}
    .sb-logo{width:42px;height:42px;border-radius:11px;background:linear-gradient(135deg,#1792bb,#0f5f80);display:inline-flex;align-items:center;justify-content:center;margin-bottom:10px;box-shadow:0 4px 14px rgba(23,146,187,.45);}
    .sb-logo i{color:#fff;font-size:18px;}
    .sb-brand h2{color:#fff;font-size:19px;font-weight:800;margin:0;}
    .sb-brand h2 span{color:#38bdf8;}
    .sb-brand p{color:rgba(255,255,255,.35);font-size:10px;margin:2px 0 0;}
    .sb-nav{flex:1;padding:14px 0;overflow-y:auto;}
    .sb-section{padding:8px 22px 4px;font-size:9px;font-weight:700;color:rgba(255,255,255,.25);letter-spacing:1.4px;text-transform:uppercase;}
    .sb-nav ul{list-style:none;margin:0;padding:0;}
    .sb-nav li a{display:flex;align-items:center;gap:11px;padding:10px 22px;color:rgba(255,255,255,.6);text-decoration:none;font-size:13px;font-weight:500;transition:all .2s;border-left:3px solid transparent;}
    .sb-nav li a:hover{background:rgba(255,255,255,.07);color:#fff;}
    .sb-nav li.active a{background:rgba(56,189,248,.12);color:#fff;border-left-color:#38bdf8;}
    .sb-nav li a i{width:17px;text-align:center;font-size:14px;}

    /* ── Main layout ── */
    .sd-main{margin-left:0;min-height:100vh;display:flex;flex-direction:column;}
    @media(min-width:901px){.sd-main{margin-left:260px;}}
    .sd-topbar{background:#fff;padding:0 28px;height:62px;display:flex;align-items:center;justify-content:space-between;border-bottom:1px solid #e2e8f0;position:sticky;top:0;z-index:50;box-shadow:0 1px 4px rgba(0,0,0,.04);}
    .sd-topbar h3{font-size:16px;font-weight:700;color:#0f172a;margin:0;}
    .sd-topbar p{font-size:12px;color:#64748b;margin:0;}
    .sd-content{padding:24px 28px 48px;flex:1;}

    /* ── Stats Strip ── */
    .stats-strip{display:flex;gap:14px;margin-bottom:24px;flex-wrap:wrap;}
    .stat-pill{display:flex;align-items:center;gap:12px;background:#fff;border:1px solid #e2e8f0;border-radius:14px;padding:14px 18px;flex:1;min-width:140px;transition:box-shadow .2s;}
    .stat-pill:hover{box-shadow:0 4px 12px rgba(0,0,0,.05);}
    .sp-icon{width:42px;height:42px;border-radius:11px;display:flex;align-items:center;justify-content:center;flex-shrink:0;}
    .stat-pill strong{display:block;font-size:24px;font-weight:800;color:#0f172a;line-height:1;}
    .stat-pill span{font-size:11px;color:#64748b;font-weight:500;}

    /* ── Class Filter Selector ── */
    .class-filter-card{background:#fff;border:1px solid #e2e8f0;border-radius:16px;padding:16px 20px;margin-bottom:22px;box-shadow:0 1px 4px rgba(0,0,0,.03);}
    .class-filter-card h4{font-size:13px;font-weight:700;color:#0f172a;margin:0 0 12px;display:flex;align-items:center;gap:7px;}
    .class-pills{display:flex;flex-wrap:wrap;gap:8px;}
    .class-pill{display:inline-flex;align-items:center;gap:6px;padding:7px 14px;border-radius:10px;border:1.5px solid #e2e8f0;background:#f8fafc;font-size:12px;font-weight:600;color:#475569;cursor:pointer;text-decoration:none;transition:all .18s;}
    .class-pill:hover{border-color:#1792bb;background:#f0f9ff;color:#0369a1;text-decoration:none;}
    .class-pill.active{border-color:#1792bb;background:linear-gradient(135deg,#1792bb,#0f5f80);color:#fff;box-shadow:0 3px 12px rgba(23,146,187,.3);}

    /* ── Section Header & Tabs ── */
    .quiz-sec-header{display:flex;align-items:center;justify-content:space-between;margin-bottom:16px;flex-wrap:wrap;gap:12px;}
    .quiz-sec-header h3{font-size:15px;font-weight:800;color:#0f172a;margin:0;display:flex;align-items:center;gap:8px;}
    .quiz-tabs{display:flex;gap:6px;background:#e2e8f0;padding:3px;border-radius:10px;}
    .quiz-tab-btn{padding:6px 14px;border-radius:8px;font-size:12px;font-weight:700;color:#64748b;border:none;background:transparent;cursor:pointer;transition:all .15s;font-family:'Inter',sans-serif;}
    .quiz-tab-btn.active{background:#fff;color:#0f172a;box-shadow:0 1px 3px rgba(0,0,0,.1);}

    /* ── Quizzes Grid & Row Cards ── */
    .quiz-row-list{display:flex;flex-direction:column;gap:10px;}
    .quiz-row-card{background:#fff;border-radius:12px;border:1px solid #e2e8f0;padding:12px 18px;display:flex;align-items:center;justify-content:space-between;gap:16px;transition:all .18s;box-shadow:0 1px 3px rgba(0,0,0,.02);}
    .quiz-row-card:hover{border-color:#cbd5e1;box-shadow:0 4px 12px rgba(0,0,0,.05);}
    .qrc-left{display:flex;align-items:center;gap:14px;flex:1;min-width:0;}
    .qrc-info{display:flex;align-items:center;gap:10px;flex-wrap:wrap;flex:1;min-width:0;}
    .qrc-title{font-size:14px;font-weight:700;color:#0f172a;margin:0;margin-right:4px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
    .qz-class-badge{font-size:11px;font-weight:700;color:#0369a1;background:#e0f2fe;padding:2px 8px;border-radius:5px;border:1px solid #bae6fd;display:inline-flex;align-items:center;gap:4px;}
    .qrc-meta{display:flex;align-items:center;gap:6px;flex-wrap:wrap;}
    .qz-pill{font-size:11px;color:#475569;background:#f8fafc;border:1px solid #e2e8f0;padding:3px 9px;border-radius:6px;display:inline-flex;align-items:center;gap:5px;font-weight:500;}
    .qrc-right{display:flex;align-items:center;gap:12px;flex-shrink:0;}

    /* Status Pills */
    .status-pill{padding:4px 10px;border-radius:99px;font-size:11px;font-weight:700;display:inline-flex;align-items:center;gap:4px;}
    .status-open{background:#dcfce7;color:#166534;}
    .status-done{background:#e0f2fe;color:#0369a1;}
    .status-closed{background:#f1f5f9;color:#64748b;}
    .status-graded{background:#f0fdf4;color:#15803d;border:1px solid #bbf7d0;}

    /* Action Buttons */
    .btn-take-quiz{padding:8px 16px;background:linear-gradient(135deg,#8b5cf6,#6d28d9);color:#fff;border:none;border-radius:9px;font-size:12px;font-weight:700;cursor:pointer;display:inline-flex;align-items:center;gap:6px;box-shadow:0 3px 10px rgba(139,92,246,.3);font-family:'Inter',sans-serif;transition:opacity .15s;}
    .btn-take-quiz:hover{opacity:.9;}
    .btn-view-results{padding:7px 14px;background:#f5f3ff;color:#6d28d9;border:1.5px solid #ede9fe;border-radius:9px;font-size:12px;font-weight:700;cursor:pointer;display:inline-flex;align-items:center;gap:5px;font-family:'Inter',sans-serif;transition:background .15s;}
    .btn-view-results:hover{background:#ede9fe;}

    .qc-empty{text-align:center;padding:56px 20px;background:#fff;border-radius:18px;border:1px solid #e2e8f0;grid-column:1/-1;}
    .qc-empty i{font-size:36px;color:#cbd5e1;display:block;margin-bottom:12px;}
    .qc-empty h4{font-size:15px;font-weight:700;color:#64748b;margin:0 0 4px;}
    .qc-empty p{font-size:12px;color:#94a3b8;margin:0;}

    /* Take Quiz Modal Fullscreen */
    #quizViolationBar{display:none;background:#fef2f2;border-bottom:1px solid #fecaca;color:#991b1b;padding:8px 16px;font-size:12px;font-weight:600;align-items:center;gap:8px;}
    .quiz-q-block{background:#fff;border:1.5px solid #e2e8f0;border-radius:12px;padding:16px;margin-bottom:14px;}
    .quiz-q-text{font-size:14px;font-weight:700;color:#0f172a;line-height:1.5;}
    .quiz-q-pts{font-size:11px;color:#8b5cf6;font-weight:700;margin-top:2px;}
    .quiz-opt{padding:14px 18px;border:1.5px solid #e2e8f0;border-radius:12px;margin-top:10px;cursor:pointer;font-size:14.5px;color:#1e293b;display:flex;align-items:center;gap:14px;transition:all .18s ease;background:#fff;user-select:none;}
    .quiz-opt:hover{border-color:#8b5cf6;background:#f5f3ff;}
    .quiz-opt.selected{border-color:#8b5cf6 !important;background:#f5f3ff !important;color:#4c1d95 !important;font-weight:700;box-shadow:0 2px 10px rgba(139,92,246,0.12);}
    .quiz-opt .quiz-opt-box{width:24px;height:24px;border-radius:6px;border:2px solid #cbd5e1;background:#fff;color:transparent;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0;font-size:12.5px;font-weight:800;transition:all .15s ease;}
    .quiz-opt:hover .quiz-opt-box{border-color:#8b5cf6;}
    .quiz-opt.selected .quiz-opt-box{border-color:#8b5cf6 !important;background:#8b5cf6 !important;color:#fff !important;box-shadow:0 2px 6px rgba(139,92,246,0.35);}
    .quiz-opt.selected .quiz-opt-box i{color:#fff !important;opacity:1 !important;display:inline-block !important;}
    .quiz-opt .quiz-opt-circle{width:28px;height:28px;border-radius:50%;border:2px solid #cbd5e1;background:#fff;color:#64748b;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0;font-size:12.5px;font-weight:800;transition:all .15s ease;}
    .quiz-opt:hover .quiz-opt-circle{border-color:#8b5cf6;color:#8b5cf6;}
    .quiz-opt.selected .quiz-opt-circle{border-color:#8b5cf6 !important;background:#8b5cf6 !important;color:#fff !important;box-shadow:0 2px 6px rgba(139,92,246,0.35);}
    .quiz-id-input{width:100%;padding:12px 16px;border:1.5px solid #e2e8f0;border-radius:10px;font-size:14px;margin-top:8px;font-family:'Inter',sans-serif;outline:none;}
    .quiz-id-input:focus{border-color:#8b5cf6;}
    .quiz-tf{display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-top:10px;}

    /* ── High-Visibility Student Quiz Timer ── */
    #quizTimer {
      display: none;
      align-items: center;
      gap: 7px;
      padding: 6px 14px;
      border-radius: 30px;
      font-size: 15px;
      font-weight: 800;
      font-family: 'Inter', -apple-system, monospace;
      letter-spacing: 0.5px;
      background: #ffffff;
      color: #6d28d9;
      box-shadow: 0 4px 12px rgba(0, 0, 0, 0.18), 0 0 0 2px rgba(255, 255, 255, 0.4);
      transition: all 0.25s ease;
      white-space: nowrap;
      user-select: none;
    }
    #quizTimer .timer-icon {
      font-size: 15px;
      color: #7c3aed;
    }
    #quizTimer .timer-text {
      font-size: 16px;
      font-weight: 800;
      font-family: 'Consolas', 'Courier New', monospace;
      letter-spacing: 1px;
    }
    #quizTimer.timer-warning {
      background: #fffbeb !important;
      color: #b45309 !important;
      box-shadow: 0 4px 14px rgba(245, 158, 11, 0.35), 0 0 0 2px #f59e0b !important;
    }
    #quizTimer.timer-warning .timer-icon {
      color: #d97706 !important;
    }
    #quizTimer.timer-danger {
      background: #fef2f2 !important;
      color: #dc2626 !important;
      box-shadow: 0 4px 16px rgba(239, 68, 68, 0.45), 0 0 0 2px #ef4444 !important;
      animation: timerPulse 0.8s ease-in-out infinite;
    }
    #quizTimer.timer-danger .timer-icon {
      color: #dc2626 !important;
    }
    @keyframes timerPulse {
      0%, 100% { transform: scale(1); }
      50% { transform: scale(1.05); }
    }

    /* ── Fullscreen Quiz Modal Auto-Fit & Responsive ── */
    #takeQuizModal.cv-modal-overlay {
      position: fixed !important;
      inset: 0 !important;
      top: 0 !important;
      left: 0 !important;
      width: 100vw !important;
      height: 100vh !important;
      margin: 0 !important;
      padding: 0 !important;
      border: none !important;
      border-radius: 0 !important;
      background: #f8fafc !important;
      z-index: 999999 !important;
      display: none;
      flex-direction: column !important;
      align-items: stretch !important;
      justify-content: stretch !important;
    }
    #takeQuizModal .cv-modal {
      width: 100vw !important;
      max-width: 100vw !important;
      height: 100vh !important;
      max-height: 100vh !important;
      margin: 0 !important;
      padding: 0 !important;
      border-radius: 0 !important;
      border: none !important;
      display: flex !important;
      flex-direction: column !important;
      flex: 1 1 100% !important;
      background: #f8fafc !important;
      box-shadow: none !important;
    }
    #takeQuizModal .cv-modal-body {
      flex: 1 1 auto !important;
      overflow-y: auto !important;
      padding: 24px 20px !important;
      display: flex !important;
      flex-direction: column !important;
      align-items: center !important;
      width: 100% !important;
    }
    #takeQuizModal #quizQuestionCardArea {
      width: 100% !important;
      max-width: 980px !important;
      margin: 0 auto !important;
      position: relative !important;
      z-index: 10 !important;
    }
    .quiz-matching-tables-grid {
      display: grid !important;
      grid-template-columns: 1.25fr 1fr !important;
      gap: 18px !important;
      align-items: start !important;
      margin-top: 14px !important;
    }
    #quizTimer {
      background: #ffffff !important;
      color: #dc2626 !important;
      border: 2px solid #ef4444 !important;
      padding: 5px 18px !important;
      border-radius: 24px !important;
      font-size: 16px !important;
      font-weight: 800 !important;
      letter-spacing: 0.5px !important;
      box-shadow: 0 4px 14px rgba(220, 38, 38, 0.25) !important;
      display: inline-flex !important;
      align-items: center !important;
      gap: 7px !important;
    }
    #quizTimer .timer-icon {
      color: #dc2626 !important;
      font-size: 16px !important;
    }
    @media (max-width: 768px) {
      .quiz-matching-tables-grid {
        grid-template-columns: 1fr !important;
      }
      #takeQuizModal .cv-modal-body {
        padding: 14px 10px !important;
      }
      .quiz-single-card {
        padding: 16px 14px !important;
        border-radius: 12px !important;
      }
    }

    /* ── Single-Question Step-by-Step Layout ── */
    .quiz-stepper-header {
      background: #ffffff;
      border-bottom: 1px solid #e2e8f0;
      padding: 10px 24px;
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 14px;
      flex-wrap: wrap;
      z-index: 15;
    }
    .quiz-palette-wrap {
      display: flex;
      align-items: center;
      gap: 7px;
      overflow-x: auto;
      padding: 4px 2px;
      scrollbar-width: thin;
      flex: 1;
      max-width: 100%;
    }
    .quiz-palette-btn {
      width: 32px;
      height: 32px;
      border-radius: 8px;
      border: 1.5px solid #cbd5e1;
      background: #f8fafc;
      color: #475569;
      font-size: 11.5px;
      font-weight: 700;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      cursor: pointer;
      flex-shrink: 0;
      transition: all .15s;
      position: relative;
      font-family: 'Inter', sans-serif;
    }
    .quiz-palette-btn:hover {
      border-color: #8b5cf6;
      background: #f5f3ff;
      color: #6d28d9;
    }
    .quiz-palette-btn.current {
      border-color: #8b5cf6 !important;
      background: #8b5cf6 !important;
      color: #fff !important;
      box-shadow: 0 0 0 3px rgba(139, 92, 246, 0.35) !important;
      font-weight: 800;
    }
    .quiz-palette-btn.answered {
      border-color: #10b981;
      background: #ecfdf5;
      color: #059669;
    }
    .quiz-palette-btn.answered.current {
      border-color: #059669 !important;
      background: #059669 !important;
      color: #fff !important;
      box-shadow: 0 0 0 3px rgba(16, 185, 129, 0.35) !important;
    }
    .quiz-palette-btn.answered::after {
      content: '';
      position: absolute;
      bottom: 2px;
      right: 2px;
      width: 5px;
      height: 5px;
      border-radius: 50%;
      background: #10b981;
    }
    .quiz-palette-btn.current::after {
      background: #fff !important;
    }

    /* Single Question Card */
    .quiz-single-card {
      background: #ffffff;
      border: 1.5px solid #e2e8f0;
      border-radius: 18px;
      padding: 28px 32px;
      max-width: 860px;
      margin: 0 auto;
      box-shadow: 0 4px 20px rgba(0, 0, 0, 0.04);
      position: relative;
      animation: fadeInCard .22s ease-out;
    }
    @keyframes fadeInCard {
      from { opacity: 0; transform: translateY(6px); }
      to { opacity: 1; transform: translateY(0); }
    }
    .quiz-card-head {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 12px;
      padding-bottom: 18px;
      border-bottom: 1px solid #f1f5f9;
      margin-bottom: 20px;
      flex-wrap: wrap;
    }
    .quiz-card-qnum {
      display: inline-flex;
      align-items: center;
      gap: 8px;
      font-size: 15px;
      font-weight: 800;
      color: #0f172a;
    }
    .quiz-card-qnum-pill {
      background: linear-gradient(135deg,#8b5cf6,#6d28d9);
      color: #fff;
      padding: 4px 12px;
      border-radius: 20px;
      font-size: 12px;
      font-weight: 700;
    }
    .quiz-card-badges {
      display: flex;
      align-items: center;
      gap: 8px;
    }
    .quiz-card-pts {
      font-size: 12px;
      font-weight: 700;
      color: #7c3aed;
      background: #f5f3ff;
      border: 1px solid #ddd6fe;
      padding: 4px 10px;
      border-radius: 8px;
    }
    .quiz-card-status {
      font-size: 11.5px;
      font-weight: 700;
      padding: 4px 10px;
      border-radius: 8px;
    }
    .quiz-card-status.answered {
      background: #dcfce7;
      color: #15803d;
      border: 1px solid #bbf7d0;
    }
    .quiz-card-status.unanswered {
      background: #f1f5f9;
      color: #64748b;
      border: 1px solid #e2e8f0;
    }
    .quiz-card-text {
      font-size: 16.5px;
      font-weight: 700;
      color: #0f172a;
      line-height: 1.6;
      margin-bottom: 24px;
    }

    /* Single Question Options */
    .quiz-single-card .quiz-opt {
      padding: 14px 18px;
      font-size: 14.5px;
      border-radius: 12px;
      margin-top: 12px;
    }
    .quiz-single-card .quiz-opt span:first-child {
      width: 28px;
      height: 28px;
      font-size: 12px;
    }
    .quiz-single-card .quiz-id-input {
      padding: 14px 18px;
      font-size: 15px;
      border-radius: 12px;
    }

    /* Stepper Navigation Footer */
    .quiz-stepper-foot {
      padding: 14px 28px;
      background: #ffffff;
      border-top: 1px solid #e2e8f0;
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 16px;
      z-index: 20;
    }
    .btn-step-nav {
      padding: 10px 22px;
      border-radius: 10px;
      font-size: 13.5px;
      font-weight: 700;
      cursor: pointer;
      display: inline-flex;
      align-items: center;
      gap: 8px;
      transition: all .18s;
      border: 1.5px solid transparent;
      font-family: 'Inter', sans-serif;
    }
    .btn-step-prev {
      background: #f8fafc;
      border-color: #cbd5e1;
      color: #334155;
    }
    .btn-step-prev:hover:not(:disabled) {
      background: #e2e8f0;
      color: #0f172a;
    }
    .btn-step-prev:disabled {
      opacity: 0.4;
      cursor: not-allowed;
    }
    .btn-step-next {
      background: linear-gradient(135deg,#8b5cf6,#6d28d9);
      color: #fff;
      box-shadow: 0 3px 12px rgba(139, 92, 246, 0.35);
    }
    .btn-step-next:hover {
      opacity: 0.92;
      box-shadow: 0 4px 16px rgba(139, 92, 246, 0.45);
    }
    .btn-step-submit {
      background: linear-gradient(135deg,#10b981,#059669);
      color: #fff;
      box-shadow: 0 3px 12px rgba(16, 185, 129, 0.35);
    }
    .btn-step-submit:hover {
      opacity: 0.92;
      box-shadow: 0 4px 16px rgba(16, 185, 129, 0.45);
    }

    /* ── Anti-Cheat & Anti-Screenshot Protections (Student Quiz) ── */
    #takeQuizModal.proctor-active {
      -webkit-user-select: none !important;
      -moz-user-select: none !important;
      -ms-user-select: none !important;
      user-select: none !important;
    }
    #takeQuizModal.proctor-active input,
    #takeQuizModal.proctor-active textarea {
      -webkit-user-select: text !important;
      -moz-user-select: text !important;
      -ms-user-select: text !important;
      user-select: text !important;
    }
    #quizWatermarkLayer {
      pointer-events: none;
      position: absolute;
      inset: 0;
      z-index: 5;
      overflow: hidden;
      opacity: 0.055;
      display: flex;
      flex-wrap: wrap;
      align-content: space-around;
      justify-content: space-around;
      user-select: none;
    }
    #quizBlurShield {
      display: none;
      position: fixed;
      inset: 0;
      background: rgba(15, 23, 42, 0.98);
      backdrop-filter: blur(24px);
      -webkit-backdrop-filter: blur(24px);
      z-index: 999999;
      flex-direction: column;
      align-items: center;
      justify-content: center;
      color: #fff;
      text-align: center;
      padding: 24px;
      user-select: none;
    }
    @media print {
      body.proctoring-quiz * {
        display: none !important;
        visibility: hidden !important;
      }
      body.proctoring-quiz::after {
        content: "EXAM SECURITY VIOLATION: Printing or saving quiz content is strictly prohibited.";
        display: block !important;
        font-size: 24px;
        font-weight: 800;
        color: #ef4444;
        text-align: center;
        padding-top: 60px;
      }
    }

    footer.t-footer{text-align:center;padding:14px;font-size:11px;color:#94a3b8;border-top:1px solid #e2e8f0;background:#fff;}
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
      <li class="active"><a href="quizzes"><i class="fa fa-question-circle"></i> My Quizzes</a></li>
      <li><a href="study_plan_history"><i class="fa fa-history"></i> Study Plan History</a></li>
      <li><a href="grades"><i class="fa fa-bar-chart"></i> Grades</a></li>
    </ul>
  </nav>
  <div class="stu-sb-foot">
    <div class="stu-sb-user">
      <div class="stu-sb-av"><?php echo $initials; ?></div>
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
        <h3>My Quizzes</h3>
        <p>View and take quizzes across all your enrolled classes</p>
      </div>
    </div>
    <div>
      <a href="classes" class="stu-join-btn"><i class="fa fa-book"></i> My Classes</a>
    </div>
  </header>

  <div class="sd-content">

    <!-- Stats strip -->
    <div class="stats-strip">
      <div class="stat-pill">
        <div class="sp-icon" style="background:linear-gradient(135deg,rgba(139,92,246,.12),rgba(109,40,217,.06));"><i class="fa fa-question-circle" style="color:#8b5cf6;font-size:18px;"></i></div>
        <div><strong><?php echo $totalQuizzes; ?></strong><span>Total Quizzes</span></div>
      </div>
      <div class="stat-pill">
        <div class="sp-icon" style="background:linear-gradient(135deg,rgba(16,185,129,.12),rgba(5,150,105,.06));"><i class="fa fa-play-circle" style="color:#10b981;font-size:18px;"></i></div>
        <div><strong><?php echo $availableQuizzes; ?></strong><span>Available Now</span></div>
      </div>
      <div class="stat-pill">
        <div class="sp-icon" style="background:linear-gradient(135deg,rgba(23,146,187,.12),rgba(15,95,128,.06));"><i class="fa fa-check-circle" style="color:#1792bb;font-size:18px;"></i></div>
        <div><strong><?php echo $completedQuizzes; ?></strong><span>Completed</span></div>
      </div>
      <div class="stat-pill">
        <div class="sp-icon" style="background:linear-gradient(135deg,rgba(245,158,11,.12),rgba(217,119,6,.06));"><i class="fa fa-star" style="color:#d97706;font-size:18px;"></i></div>
        <div><strong><?php echo $avgPct; ?>%</strong><span>Avg Grade</span></div>
      </div>
    </div>

    <!-- Class Filter Pills -->
    <?php if(!empty($classes)): ?>
    <div class="class-filter-card">
      <h4><i class="fa fa-filter" style="color:#1792bb;"></i> Filter by Class</h4>
      <div class="class-pills">
        <a href="quizzes" class="class-pill <?php echo $classFilter===0?'active':''; ?>">
          <i class="fa fa-th-large"></i> All Classes
        </a>
        <?php foreach($classes as $c): ?>
        <a href="quizzes?class_id=<?php echo $c['id']; ?>" class="class-pill <?php echo $c['id']===$classFilter?'active':''; ?>">
          <i class="fa fa-book"></i> <?php echo htmlspecialchars($c['class_name']); ?>
        </a>
        <?php endforeach; ?>
      </div>
    </div>
    <?php endif; ?>

    <!-- Quizzes Dashboard Cards -->
    <div class="quiz-sec-header">
      <h3><i class="fa fa-list" style="color:#8b5cf6;"></i> Quizzes Overview</h3>
      <div class="quiz-tabs">
        <button class="quiz-tab-btn active" onclick="filterQuizCards('all', this)">All (<?php echo count($quizzes); ?>)</button>
        <button class="quiz-tab-btn" onclick="filterQuizCards('available', this)">Available (<?php echo $availableQuizzes; ?>)</button>
        <?php if($upcomingQuizzes > 0): ?>
        <button class="quiz-tab-btn" onclick="filterQuizCards('scheduled', this)">Upcoming (<?php echo $upcomingQuizzes; ?>)</button>
        <?php endif; ?>
        <button class="quiz-tab-btn" onclick="filterQuizCards('completed', this)">Completed (<?php echo $completedQuizzes; ?>)</button>
      </div>
    </div>

    <?php if(empty($quizzes)): ?>
    <div class="qc-empty">
      <i class="fa fa-inbox"></i>
      <h4>No quizzes available</h4>
      <p>Your teachers haven't posted any quizzes for your classes yet.</p>
    </div>
    <?php else: ?>

    <div class="quiz-row-list" id="quizCardsGrid">
      <?php foreach($quizzes as $qz):
        $isSubmitted = !empty($qz['sub_id']);
        $hasRetake = !empty($qz['retake_allowed']) && intval($qz['retake_allowed']) > 0;
        $isDue = $qz['due_date'] && strtotime($qz['due_date']) < time();
        $isUpcoming = !empty($qz['start_date']) && strtotime($qz['start_date']) > time();
        $cardCategory = ($isSubmitted && !$hasRetake) ? 'completed' : ($hasRetake ? 'available' : ($isDue ? 'closed' : ($isUpcoming ? 'scheduled' : 'available')));
      ?>
      <div class="quiz-row-card" data-category="<?php echo $cardCategory; ?>">
        <div class="qrc-left">
          <div class="qrc-info">
            <h5 class="qrc-title"><?php echo htmlspecialchars($qz['title']); ?></h5>
            <span class="qz-class-badge"><i class="fa fa-book"></i> <?php echo htmlspecialchars($qz['class_name']); ?></span>
            <div class="qrc-meta">
              <span class="qz-pill" title="Number of Questions"><i class="fa fa-question-circle" style="color:#6366f1;"></i> <strong><?php echo $qz['q_count']; ?></strong> Questions</span>
              <span class="qz-pill" title="Time Limit"><i class="fa fa-clock-o" style="color:#64748b;"></i> <strong><?php echo $qz['time_limit'] ? $qz['time_limit'].'m' : 'Unlimited'; ?></strong></span>
              <?php if(!empty($qz['start_date'])): ?>
                <span class="qz-pill" title="Start Time">
                  <i class="fa fa-clock-o" style="color:#0284c7;"></i>
                  Starts: <strong><?php echo date('M d, Y g:i A', strtotime($qz['start_date'])); ?></strong>
                </span>
              <?php endif; ?>
              <span class="qz-pill" title="Due / Expiration Date">
                <i class="fa fa-hourglass-end" style="color:#64748b;"></i>
                <?php if($qz['due_date']): ?>
                  Due: <strong style="color:<?php echo $isDue?'#ef4444':'#0f172a'; ?>;"><?php echo date('M d, Y g:i A', strtotime($qz['due_date'])); ?></strong>
                <?php else: ?>
                  No expiration
                <?php endif; ?>
              </span>
            </div>
          </div>
        </div>

        <div class="qrc-right">
          <?php if($isSubmitted && !$hasRetake): ?>
            <?php $isReleased = intval($qz['is_released'] ?? 0) === 1; ?>
            <?php if($isReleased): ?>
              <div style="text-align:right;margin-right:4px;">
                <div style="font-size:9px;color:#94a3b8;font-weight:700;text-transform:uppercase;">Score</div>
                <div style="font-size:14px;font-weight:800;color:#0369a1;"><?php echo $qz['score']; ?> / <?php echo $qz['total_points']; ?></div>
              </div>
              <span class="status-pill status-graded" style="font-weight:700;"><i class="fa fa-check-circle"></i> Completed</span>
              <button type="button" class="btn-take-quiz" style="background:linear-gradient(135deg,#0284c7,#0369a1);box-shadow:0 3px 10px rgba(2,132,199,0.3);padding:7px 13px;font-size:12px;" onclick="viewStudentQuizFeedback(<?php echo $qz['id']; ?>, <?php echo htmlspecialchars(json_encode($qz['title']), ENT_QUOTES, 'UTF-8'); ?>)"><i class="fa fa-lightbulb-o"></i> AI Feedback</button>
            <?php else: ?>
              <div style="text-align:right;margin-right:4px;">
                <div style="font-size:9px;color:#94a3b8;font-weight:700;text-transform:uppercase;">Score</div>
                <div style="font-size:12px;font-weight:700;color:#d97706;"><i class="fa fa-hourglass-half"></i> Pending Release</div>
              </div>
              <span class="status-pill" style="background:#fffbeb;color:#b45309;border:1px solid #fde68a;font-weight:700;"><i class="fa fa-clock-o"></i> Under Review</span>
              <button type="button" class="btn-take-quiz" style="background:linear-gradient(135deg,#f59e0b,#d97706);box-shadow:0 3px 10px rgba(217,119,6,0.25);padding:7px 13px;font-size:12px;" onclick="showPendingReleaseNotice(<?php echo htmlspecialchars(json_encode($qz['title']), ENT_QUOTES, 'UTF-8'); ?>)"><i class="fa fa-info-circle"></i> Status Info</button>
            <?php endif; ?>
          <?php elseif($isUpcoming && !$hasRetake): ?>
            <span class="status-pill" style="background:#eff6ff;color:#1d4ed8;border:1.5px solid #bfdbfe;font-weight:700;"><i class="fa fa-lock"></i> Opens <?php echo date('M d, g:i A', strtotime($qz['start_date'])); ?></span>
          <?php elseif($hasRetake): ?>
            <span class="status-pill" style="background:#fef3c7;color:#92400e;border:1.5px solid #fcd34d;font-weight:700;"><i class="fa fa-refresh"></i> Retake Allowed</span>
            <button type="button" class="btn-take-quiz" style="background:linear-gradient(135deg,#f59e0b,#d97706);box-shadow:0 3px 10px rgba(245,158,11,0.3);cursor:pointer;" onclick="takeQuiz(<?php echo $qz['id']; ?>)"><i class="fa fa-refresh"></i> Retake Quiz</button>
          <?php elseif(!$isDue): ?>
            <?php 
              $isDueSoon = $qz['due_date'] && (strtotime($qz['due_date']) - time() <= 172800);
            ?>
            <?php if($isDueSoon): ?>
              <span class="status-pill" style="background:#fffbeb;color:#b45309;border:1.5px solid #fde68a;font-weight:700;"><i class="fa fa-clock-o"></i> Due Soon</span>
            <?php else: ?>
              <span class="status-pill" style="background:#ecfdf5;color:#059669;border:1.5px solid #a7f3d0;font-weight:700;"><i class="fa fa-check-circle"></i> Available</span>
            <?php endif; ?>
            <button class="btn-take-quiz" onclick="takeQuiz(<?php echo $qz['id']; ?>)"><i class="fa fa-pencil"></i> Take Quiz</button>
          <?php else: ?>
            <span class="status-pill status-closed" style="background:#fee2e2;color:#991b1b;border:1.5px solid #fecaca;font-weight:700;"><i class="fa fa-clock-o"></i> Expired</span>
            <button type="button" class="btn-take-quiz" disabled style="background:#e2e8f0;color:#94a3b8;border:1px solid #cbd5e1;cursor:not-allowed;box-shadow:none;opacity:0.8;" title="This quiz has expired and submissions are closed."><i class="fa fa-lock"></i> Expired</button>
          <?php endif; ?>
        </div>
      </div>
      <?php endforeach; ?>
    </div>

    <?php endif; ?>

  </div>
  <footer class="stu-footer">&copy; <?php echo date('Y'); ?> CenLearn LMS. All rights reserved.</footer>
</div>

<!-- ═══════════ TAKE QUIZ MODAL (FULLSCREEN) ═══════════ -->
<div class="cv-modal-overlay" id="takeQuizModal" style="display:none;position:fixed;inset:0;background:rgba(0,0,0,.6);z-index:99999;align-items:stretch;">
  <div class="cv-modal" style="max-width:100%;width:100%;height:100vh;max-height:100vh;border-radius:0;margin:0;display:flex;flex-direction:column;background:#f8fafc;position:relative;overflow:hidden;">
    <div class="cv-modal-head" style="background:linear-gradient(135deg,#8b5cf6,#6d28d9);padding:14px 24px;display:flex;align-items:center;justify-content:space-between;color:#fff;z-index:20;position:relative;">
      <h4 id="takeQuizTitle" style="color:#fff;margin:0;font-size:16px;font-weight:700;"><i class="fa fa-question-circle"></i> Quiz</h4>
      <div id="quizTimerWrap" style="position:absolute;left:50%;top:50%;transform:translate(-50%,-50%);display:flex;align-items:center;justify-content:center;">
        <span id="quizTimer" style="display:none;"></span>
      </div>
      <div style="display:flex;align-items:center;gap:12px;">
        <span id="quizProgress" style="background:rgba(255,255,255,.2);padding:4px 12px;border-radius:20px;font-size:12px;font-weight:700;"><i class="fa fa-pencil-square-o"></i> 0/0 Answered</span>
      </div>
    </div>
    <!-- Question Stepper Palette Bar -->
    <div id="quizPaletteBar" class="quiz-stepper-header" style="display:none;">
      <div style="font-size:12px;font-weight:700;color:#64748b;display:flex;align-items:center;gap:6px;">
        <i class="fa fa-th-large" style="color:#8b5cf6;"></i> <span>Questions:</span>
      </div>
      <div class="quiz-palette-wrap" id="quizPaletteWrap"></div>
      <div style="font-size:12px;font-weight:700;color:#64748b;white-space:nowrap;" id="paletteSummaryText">
        0 of 0 Answered
      </div>
    </div>
    <div id="quizViolationBar" style="display:none;"><i class="fa fa-exclamation-triangle"></i> <span id="quizViolationMsg">Warning: suspicious activity detected</span></div>
    
    <!-- Security Privacy / Blur Shield (Anti-Alt-Tab, Anti-Blur, Anti-Screenshot) -->
    <div id="quizBlurShield">
      <div style="width:76px;height:76px;border-radius:50%;background:rgba(239,68,68,.18);border:2px solid #ef4444;display:flex;align-items:center;justify-content:center;margin-bottom:18px;box-shadow:0 0 30px rgba(239,68,68,.35);">
        <i class="fa fa-shield" style="font-size:38px;color:#ef4444;"></i>
      </div>
      <h3 style="font-size:22px;font-weight:800;color:#fff;margin:0 0 8px;letter-spacing:.5px;">QUIZ CONTENT PROTECTED</h3>
      <p id="quizBlurShieldReason" style="font-size:14px;color:#cbd5e1;max-width:540px;margin:0 0 16px;line-height:1.5;">
        Focus lost! Navigating away, switching windows/tabs (Alt+Tab), or capturing screens is strictly forbidden.
      </p>
      <div id="quizBlurShieldCountBadge" style="display:inline-flex;align-items:center;gap:6px;background:rgba(239,68,68,.2);border:1px solid #ef4444;color:#fca5a5;padding:6px 14px;border-radius:20px;font-size:13px;font-weight:700;margin-bottom:22px;">
        <i class="fa fa-exclamation-triangle"></i> <span id="quizBlurShieldCountText">Violation 1 of 3 recorded</span>
      </div>
      <div>
        <button type="button" id="btnResumeQuiz" onclick="resumeQuizFromShield()" style="background:linear-gradient(135deg,#8b5cf6,#6d28d9);border:none;color:#fff;padding:12px 28px;border-radius:10px;font-size:14px;font-weight:700;cursor:pointer;display:inline-flex;align-items:center;gap:8px;box-shadow:0 4px 16px rgba(139,92,246,.5);">
          <i class="fa fa-arrow-circle-right"></i> Return to Quiz &amp; Resume Fullscreen
        </button>
      </div>
    </div>

    <!-- In-DOM Confirmation Modal for Submitting Quiz (Prevents window.blur & False Violations) -->
    <div id="quizConfirmSubmitModal" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,0.8);backdrop-filter:blur(8px);-webkit-backdrop-filter:blur(8px);z-index:999998;align-items:center;justify-content:center;padding:20px;">
      <div style="background:#fff;border-radius:18px;max-width:440px;width:100%;padding:26px 28px;box-shadow:0 20px 40px rgba(0,0,0,0.25);text-align:center;">
        <div style="width:64px;height:64px;border-radius:50%;background:#f5f3ff;border:2px solid #ddd6fe;display:flex;align-items:center;justify-content:center;margin:0 auto 16px;">
          <i class="fa fa-question-circle" style="font-size:32px;color:#8b5cf6;"></i>
        </div>
        <h3 style="font-size:19px;font-weight:800;color:#0f172a;margin:0 0 8px;">Submit Quiz?</h3>
        <p id="quizConfirmSubmitText" style="font-size:13.5px;color:#64748b;line-height:1.5;margin:0 0 22px;">
          Are you ready to submit your answers?
        </p>
        <div style="display:flex;gap:12px;justify-content:center;">
          <button type="button" onclick="cancelQuizSubmit()" style="flex:1;padding:11px 18px;border-radius:10px;border:1.5px solid #cbd5e1;background:#f8fafc;color:#475569;font-weight:700;font-size:13.5px;cursor:pointer;">
            Review Questions
          </button>
          <button type="button" id="btnConfirmFinalSubmit" onclick="executeFinalSubmit()" style="flex:1;padding:11px 18px;border-radius:10px;border:none;background:linear-gradient(135deg,#8b5cf6,#6d28d9);color:#fff;font-weight:700;font-size:13.5px;cursor:pointer;box-shadow:0 4px 12px rgba(139,92,246,0.35);">
            Yes, Submit
          </button>
        </div>
      </div>
    </div>

    <!-- ═══════════ POST-SUBMISSION CONFIRMATION / SUCCESS MODAL ═══════════ -->
    <div id="quizPostSubmitModal" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,0.85);backdrop-filter:blur(8px);-webkit-backdrop-filter:blur(8px);z-index:999999;align-items:center;justify-content:center;padding:20px;">
      <div style="background:#fff;border-radius:20px;max-width:480px;width:100%;padding:32px 28px;box-shadow:0 25px 50px -12px rgba(0,0,0,0.35);text-align:center;position:relative;">
        <div style="width:72px;height:72px;border-radius:50%;background:#f0fdf4;border:2px solid #bbf7d0;display:flex;align-items:center;justify-content:center;margin:0 auto 16px;box-shadow:0 8px 20px rgba(22,163,74,0.18);">
          <i class="fa fa-check" style="font-size:36px;color:#16a34a;"></i>
        </div>
        <h3 style="font-size:21px;font-weight:800;color:#0f172a;margin:0 0 6px;">Quiz Successfully Submitted!</h3>
        <p id="postSubmitSubtext" style="font-size:13.5px;color:#64748b;line-height:1.5;margin:0 0 20px;">
          Your responses have been recorded securely. Your score and AI educational feedback are currently pending teacher verification and release.
        </p>
        <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:14px 16px;margin-bottom:22px;text-align:left;">
          <div style="display:flex;justify-content:space-between;margin-bottom:6px;font-size:12.5px;">
            <span style="color:#64748b;">Submission Status:</span>
            <strong style="color:#16a34a;"><i class="fa fa-check-circle"></i> Securely Received</strong>
          </div>
          <div id="postSubmitScoreRow" style="display:none;justify-content:space-between;margin-bottom:6px;font-size:12.5px;">
            <span style="color:#64748b;">Exam Score:</span>
            <span style="color:#0284c7;font-weight:800;" id="postSubmitScoreVal">--</span>
          </div>
          <div id="postSubmitFeedbackRow" style="display:flex;justify-content:space-between;font-size:12.5px;">
            <span style="color:#64748b;">Score &amp; AI Feedback:</span>
            <span style="color:#d97706;font-weight:700;"><i class="fa fa-clock-o"></i> Pending Teacher Verification</span>
          </div>
        </div>
        <div style="display:flex;flex-direction:column;gap:10px;">
          <button type="button" id="postSubmitReviewBtn" onclick="closePostSubmitModalAndReview()" style="display:none;padding:12px 20px;border-radius:10px;border:none;background:linear-gradient(135deg,#0284c7,#0369a1);color:#fff;font-weight:700;font-size:14px;cursor:pointer;align-items:center;justify-content:center;gap:8px;box-shadow:0 4px 14px rgba(2,132,199,0.35);">
            <i class="fa fa-lightbulb-o"></i> View My Score &amp; AI Feedback
          </button>
          <button type="button" onclick="closePostSubmitModal()" style="padding:12px 20px;border-radius:10px;border:none;background:linear-gradient(135deg,#10b981,#059669);color:#fff;font-weight:700;font-size:14px;cursor:pointer;display:inline-flex;align-items:center;justify-content:center;gap:8px;box-shadow:0 4px 14px rgba(16,185,129,0.35);">
            <i class="fa fa-check"></i> Got It &mdash; Return to Quizzes
          </button>
        </div>
      </div>
    </div>

    <div class="cv-modal-body" id="takeQuizBody" style="flex:1;overflow-y:auto;padding:24px 20px;background:#f8fafc;position:relative;">
      <!-- Dynamic Security Watermark Layer -->
      <div id="quizWatermarkLayer"></div>
      <div id="quizQuestionCardArea" style="position:relative;z-index:10;">
        <div style="text-align:center;padding:32px;color:#94a3b8;"><i class="fa fa-spinner fa-spin fa-2x"></i></div>
      </div>
    </div>
    <!-- Stepper Navigation Footer -->
    <div class="quiz-stepper-foot" id="takeQuizFoot" style="display:none;">
      <div>
        <button type="button" class="btn-step-nav btn-step-prev" id="btnPrevQuestion" onclick="prevQuestion()" disabled>
          <i class="fa fa-chevron-left"></i> Previous
        </button>
      </div>
      <div id="stepCounterText" style="font-size:13px;font-weight:700;color:#64748b;display:flex;align-items:center;gap:6px;">
        Question 1 of 1
      </div>
      <div style="display:flex;align-items:center;gap:10px;">
        <button type="button" class="btn-step-nav btn-step-next" id="btnNextQuestion" onclick="nextQuestion()">
          Next <i class="fa fa-chevron-right"></i>
        </button>
        <button type="button" class="btn-step-nav btn-step-submit" id="btnSubmitQuiz" onclick="submitQuizAnswers(false)" style="display:none;">
          <i class="fa fa-check"></i> Submit Quiz
        </button>
      </div>
    </div>
  </div>
</div>

<!-- ═══════════ AI EDUCATIONAL FEEDBACK MODAL (STUDENT REVIEW) ═══════════ -->
<div class="cv-modal-overlay" id="quizFeedbackModal" style="display:none;position:fixed;inset:0;background:rgba(15,23,42,0.7);backdrop-filter:blur(6px);z-index:999999;align-items:center;justify-content:center;padding:16px;">
  <div class="cv-modal" style="max-width:980px;width:100%;max-height:92vh;border-radius:14px;margin:0;display:flex;flex-direction:column;background:#f8fafc;box-shadow:0 25px 50px -12px rgba(0,0,0,0.35);overflow:hidden;">
    <div class="cv-modal-head" style="background:linear-gradient(135deg,#0284c7 0%,#0369a1 100%);padding:16px 24px;display:flex;align-items:center;justify-content:space-between;color:#fff;border-bottom:1px solid rgba(255,255,255,0.15);">
      <div style="display:flex;align-items:center;gap:12px;">
        <div style="width:36px;height:36px;border-radius:10px;background:rgba(255,255,255,0.2);display:flex;align-items:center;justify-content:center;font-size:18px;">
          <i class="fa fa-graduation-cap"></i>
        </div>
        <div>
          <h4 id="quizFeedbackTitle" style="color:#fff;margin:0;font-size:16px;font-weight:800;letter-spacing:-0.2px;">AI Educational Feedback &amp; Review</h4>
          <span style="font-size:11.5px;color:rgba(255,255,255,0.85);font-weight:500;">Constructive, personalized guidance to help you understand and improve</span>
        </div>
      </div>
      <button type="button" onclick="closeQuizFeedbackModal()" style="background:rgba(255,255,255,0.15);border:none;color:#fff;width:32px;height:32px;border-radius:8px;display:flex;align-items:center;justify-content:center;cursor:pointer;transition:all .2s;">
        <i class="fa fa-times" style="font-size:15px;"></i>
      </button>
    </div>
    <div class="cv-modal-body" id="quizFeedbackBody" style="flex:1;overflow-y:auto;padding:22px;background:#f1f5f9;">
      <!-- Content populated dynamically -->
    </div>
    <div class="cv-modal-foot" style="background:#fff;padding:12px 24px;border-top:1px solid #e2e8f0;display:flex;align-items:center;justify-content:flex-end;gap:10px;">
      <button type="button" class="btn btn-default" onclick="closeQuizFeedbackModal()" style="border-radius:8px;font-weight:700;font-size:13px;padding:8px 18px;">
        Close Review
      </button>
    </div>
  </div>
</div>

<?php include_once __DIR__ . '/../includes/scripts.php'; ?>

<script>
const CENLEARN_BASE_URL = '<?php echo cenlearn_base_url(); ?>';
const QUIZ_HANDLER_URL = (typeof CENLEARN_BASE_URL !== 'undefined' && CENLEARN_BASE_URL !== null) ? (CENLEARN_BASE_URL + '/system/shared/quiz_handler.php') : '../shared/quiz_handler.php';
function openSidebar(){ document.getElementById('sidebar').classList.add('open'); document.getElementById('sidebarOverlay').classList.add('active'); }
function closeSidebar(){ document.getElementById('sidebar').classList.remove('open'); document.getElementById('sidebarOverlay').classList.remove('active'); }

function filterQuizCards(cat, btn){
  document.querySelectorAll('.quiz-tab-btn').forEach(function(b){ b.classList.remove('active'); });
  btn.classList.add('active');
  var cards = document.querySelectorAll('#quizCardsGrid .quiz-row-card');
  cards.forEach(function(c){
    if(cat === 'all' || c.getAttribute('data-category') === cat){
      c.style.display = 'flex';
    } else {
      c.style.display = 'none';
    }
  });
}

// ── Take Quiz Logic & Anti-Cheat Engine (Students Only) ─────────────────────
var _quizId = null, _answers = {}, _quizQuestions = [], _timerInt = null, _heartbeatInt = null, _tabSwitches = 0, _fsExits = 0;
var _currentQuestionIdx = 0;
var _proctoringActive = false;
var _lastViolationTime = 0;
var _confirmModalOpen = false;
var _isSubmitting = false;
var _altTabReturnTimer = null;
var _altTabReturnRetryInt = null;
var _altTabAutoResumePending = false;
var ALT_TAB_AUTO_RETURN_MS = 6000;
var _studentName = <?php echo json_encode(trim($user['first_name'] . ' ' . $user['last_name'])); ?>;
var _studentCode = <?php echo json_encode(trim($user['user_code'])); ?>;

function _clearAltTabAutoReturn(){
  if(_altTabReturnTimer){ clearTimeout(_altTabReturnTimer); _altTabReturnTimer = null; }
  if(_altTabReturnRetryInt){ clearInterval(_altTabReturnRetryInt); _altTabReturnRetryInt = null; }
}

function _isQuizTabAway(){
  return document.hidden || (typeof document.hasFocus === 'function' && !document.hasFocus());
}

function _tryFocusQuizWindow(){
  try { window.focus(); } catch(e){}
  var modal = document.getElementById('takeQuizModal');
  if(modal && modal.focus) try { modal.focus(); } catch(e2){}
}

function _attemptQuizAutoReturn(){
  if(!_proctoringActive || _isSubmitting || _confirmModalOpen) return;
  _altTabAutoResumePending = true;
  var msg = 'You were away from the exam for 6 seconds. Returning you to the quiz now — please stay on this tab.';
  showBlurShield(msg, false);
  _tryFocusQuizWindow();

  if(!_isQuizTabAway()){
    _altTabAutoResumePending = false;
    _clearAltTabAutoReturn();
    resumeQuizFromShield();
    return;
  }

  var tries = 0;
  if(_altTabReturnRetryInt){ clearInterval(_altTabReturnRetryInt); _altTabReturnRetryInt = null; }
  _altTabReturnRetryInt = setInterval(function(){
    if(!_proctoringActive || _isSubmitting || _confirmModalOpen){
      _clearAltTabAutoReturn();
      return;
    }
    tries++;
    _tryFocusQuizWindow();
    if(!_isQuizTabAway()){
      _clearAltTabAutoReturn();
      _altTabAutoResumePending = false;
      resumeQuizFromShield();
    } else if(tries >= 15){
      _clearAltTabAutoReturn();
    }
  }, 2000);
}

function _scheduleAltTabAutoReturn(){
  if(!_proctoringActive || _isSubmitting || _confirmModalOpen) return;
  if(_altTabReturnTimer) return;
  _altTabReturnTimer = setTimeout(function(){
    _altTabReturnTimer = null;
    if(_isQuizTabAway()) _attemptQuizAutoReturn();
  }, ALT_TAB_AUTO_RETURN_MS);
}

function _onQuizTabVisibleAgain(){
  _clearAltTabAutoReturn();
  if(!_proctoringActive || _isSubmitting || _confirmModalOpen) return;
  if(!_altTabAutoResumePending) return;
  var totalV = (_tabSwitches || 0) + (_fsExits || 0);
  if(totalV >= 3) return;
  _altTabAutoResumePending = false;
  setTimeout(function(){
    if(_proctoringActive && !_isSubmitting && !_confirmModalOpen) resumeQuizFromShield();
  }, 250);
}

function clearClipboard(){
  try {
    if(navigator.clipboard && navigator.clipboard.writeText){
      navigator.clipboard.writeText('⚠️ CenLearn Anti-Cheat: Screen capture, copying, and shortcuts are strictly prohibited during exams.').catch(function(){});
    }
  } catch(e){}
}

function showBlurShield(reason, isAutoSubmitting){
  if(_isSubmitting || _confirmModalOpen) return;
  var shield = document.getElementById('quizBlurShield');
  var reasonEl = document.getElementById('quizBlurShieldReason');
  var countEl = document.getElementById('quizBlurShieldCountText');
  var resumeBtn = document.getElementById('btnResumeQuiz');
  var takeBody = document.getElementById('takeQuizBody');
  var cardArea = document.getElementById('quizQuestionCardArea');
  if(!shield) return;

  if(takeBody){ takeBody.style.filter = 'blur(25px)'; takeBody.style.pointerEvents = 'none'; }
  if(cardArea){ cardArea.style.filter = 'blur(25px)'; cardArea.style.pointerEvents = 'none'; }

  if(reason && reasonEl) reasonEl.innerHTML = escapeCqHtml(reason);
  var totalV = (_tabSwitches || 0) + (_fsExits || 0);
  if(countEl) countEl.textContent = 'Violation ' + Math.min(totalV, 3) + ' of 3 recorded';

  if(isAutoSubmitting || totalV >= 3){
    if(resumeBtn){
      resumeBtn.disabled = true;
      resumeBtn.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Violations limit reached! Submitting quiz...';
    }
  } else if(resumeBtn){
    resumeBtn.disabled = false;
    resumeBtn.innerHTML = '<i class="fa fa-arrows-alt"></i> Re-Enter Fullscreen &amp; Resume Quiz';
  }

  shield.style.display = 'flex';
}

function hideBlurShield(){
  var shield = document.getElementById('quizBlurShield');
  if(shield) shield.style.display = 'none';
  var takeBody = document.getElementById('takeQuizBody');
  var cardArea = document.getElementById('quizQuestionCardArea');
  if(takeBody){ takeBody.style.filter = ''; takeBody.style.pointerEvents = ''; }
  if(cardArea){ cardArea.style.filter = ''; cardArea.style.pointerEvents = ''; }
}

function resumeQuizFromShield(){
  var totalV = (_tabSwitches || 0) + (_fsExits || 0);
  if(totalV >= 3){
    executeFinalSubmit();
    return;
  }
  hideBlurShield();
  var docEl = document.documentElement;
  var p = (docEl.requestFullscreen) ? docEl.requestFullscreen() : (docEl.webkitRequestFullscreen ? docEl.webkitRequestFullscreen() : null);
  if(p && p.then){
    p.then(function(){
      if(navigator.keyboard && navigator.keyboard.lock){
        navigator.keyboard.lock(['Escape', 'AltLeft', 'AltRight', 'Tab']).catch(function(){});
      }
    }).catch(function(){});
  }
}

function recordViolation(reason, type){
  if(!_proctoringActive || _isSubmitting || _confirmModalOpen) return;
  var now = Date.now();
  // Debounce rapid dual events (e.g. blur + visibilitychange within 1.2s)
  if(now - _lastViolationTime < 1200){
    showBlurShield(reason, ((_tabSwitches || 0) + (_fsExits || 0)) >= 3);
    return;
  }
  _lastViolationTime = now;
  if(type !== 'fullscreen_exit'){
    _tabSwitches++;
  }

  var totalV = (_tabSwitches || 0) + (_fsExits || 0);

  var vBar = document.getElementById('quizViolationBar');
  var vMsg = document.getElementById('quizViolationMsg');
  if(vBar && vMsg){
    vMsg.innerHTML = '<i class="fa fa-exclamation-triangle"></i> <strong>Warning:</strong> ' + Math.min(totalV, 3) + ' of 3 allowed violations (' + escapeCqHtml(reason) + ') recorded!';
    vBar.style.display = 'flex';
  }

  showBlurShield(reason, totalV >= 3);

  $.post(QUIZ_HANDLER_URL, {
    action: 'log_violation',
    quiz_id: _quizId,
    type: type || 'tab_switch',
    reason: reason || ''
  }, function(res){
    if(res && res.limit_reached){
      showBlurShield('Maximum 3 violations reached! Your quiz is automatically being submitted.', true);
      setTimeout(function(){
        executeFinalSubmit();
      }, 900);
    }
  }, 'json');
}

function _onVisibilityChange(){
  if(!_proctoringActive || _isSubmitting || _confirmModalOpen) return;
  if(document.hidden){
    clearClipboard();
    showBlurShield('Tab switch, window minimization, or app switch detected! Navigating away is strictly prohibited.', false);
    recordViolation('Tab switch, window minimization, or app switch detected', 'tab_switch');
    _scheduleAltTabAutoReturn();
  } else {
    _onQuizTabVisibleAgain();
  }
}

function _onWindowBlur(){
  if(!_proctoringActive || _isSubmitting || _confirmModalOpen) return;
  if(document.hidden) return;
  clearClipboard();
  showBlurShield('Window focus lost! Alt-Tabbing, application switching, or screen capture tools are strictly prohibited.', false);
  recordViolation('Window focus lost! Alt-Tabbing, application switching, or screen capture tools are strictly prohibited', 'blur');
  _scheduleAltTabAutoReturn();
}

function _onFsChange(){
  if(!_proctoringActive || _isSubmitting || _confirmModalOpen) return;
  var isFs = !!(document.fullscreenElement || document.webkitFullscreenElement || document.mozFullScreenElement || document.msFullscreenElement);
  if(!isFs){
    _fsExits++;
    clearClipboard();
    var vBar = document.getElementById('quizViolationBar');
    var vMsg = document.getElementById('quizViolationMsg');
    if(vBar && vMsg){
      vMsg.innerHTML = '<i class="fa fa-exclamation-triangle"></i> <strong>Warning:</strong> Fullscreen exited (' + _fsExits + 'x)! Please maintain fullscreen.';
      vBar.style.display = 'flex';
    }
    showBlurShield('Fullscreen was exited! Fullscreen mode is strictly mandatory during the exam.', false);
    recordViolation('Fullscreen exited (' + _fsExits + 'x)', 'fullscreen_exit');
  } else {
    // Re-locked in fullscreen - lock keyboard if supported
    if(navigator.keyboard && navigator.keyboard.lock){
      navigator.keyboard.lock(['Escape', 'AltLeft', 'AltRight', 'Tab']).catch(function(){});
    }
  }
}

function _onKeyDown(e){
  if(!_proctoringActive) return;

  // 1. DISABLE ESCAPE (ESC) KEY
  if(e.key === 'Escape' || e.key === 'Esc' || e.code === 'Escape' || e.keyCode === 27){
    e.preventDefault();
    e.stopPropagation();
    if(e.stopImmediatePropagation) e.stopImmediatePropagation();
    clearClipboard();
    recordViolation('Escape (ESC) key pressed', 'esc');
    showBlurShield('The Escape (ESC) key is disabled during the exam. Fullscreen mode must be maintained.', false);
    return false;
  }

  // 2. DISABLE SCREENSHOT (PrintScreen / PrtScn / Snapshot)
  if(e.key === 'PrintScreen' || e.code === 'PrintScreen' || e.keyCode === 44 || e.code === 'Snapshot'){
    e.preventDefault();
    e.stopPropagation();
    if(e.stopImmediatePropagation) e.stopImmediatePropagation();
    clearClipboard();
    recordViolation('Screenshot attempt detected (PrintScreen key blocked)', 'screenshot');
    showBlurShield('Screenshot attempt detected! Screen captures are strictly prohibited.', false);
    return false;
  }

  // 3. DISABLE WINDOWS KEY, SNIPPING TOOL (Win + Shift + S) & SCREEN CAPTURE (Win + G, macOS Cmd+Shift+3/4/5)
  if(e.key === 'Meta' || e.key === 'OS' || e.code === 'MetaLeft' || e.code === 'MetaRight' || e.keyCode === 91 || e.keyCode === 92){
    e.preventDefault();
    e.stopPropagation();
    if(e.stopImmediatePropagation) e.stopImmediatePropagation();
    clearClipboard();
    recordViolation('Windows Key / Screen capture shortcut detected', 'screenshot');
    showBlurShield('Windows Key / System shortcuts are disabled during the exam.', false);
    return false;
  }
  if((e.key === 'S' || e.key === 's' || e.code === 'KeyS') && (e.shiftKey || e.metaKey) && (e.metaKey || e.ctrlKey || e.altKey)){
    e.preventDefault();
    e.stopPropagation();
    if(e.stopImmediatePropagation) e.stopImmediatePropagation();
    clearClipboard();
    recordViolation('Screen capture shortcut detected (Snipping Tool blocked)', 'screenshot');
    showBlurShield('Screen capture tools (Snipping Tool) are strictly prohibited.', false);
    return false;
  }
  if((e.key === 'G' || e.key === 'g' || e.code === 'KeyG') && (e.metaKey || e.key === 'Meta')){
    e.preventDefault();
    e.stopPropagation();
    if(e.stopImmediatePropagation) e.stopImmediatePropagation();
    clearClipboard();
    recordViolation('Screen capture shortcut blocked', 'screenshot');
    return false;
  }
  if(e.metaKey && e.shiftKey && (e.key === '3' || e.key === '4' || e.key === '5')){
    e.preventDefault();
    e.stopPropagation();
    if(e.stopImmediatePropagation) e.stopImmediatePropagation();
    clearClipboard();
    recordViolation('macOS screen capture shortcut blocked', 'screenshot');
    return false;
  }

  // 4. DISABLE ALL ALT KEY COMBINATIONS & ALT+TAB
  if(e.altKey || e.key === 'Alt' || e.code === 'AltLeft' || e.code === 'AltRight' || e.keyCode === 18){
    e.preventDefault();
    e.stopPropagation();
    if(e.stopImmediatePropagation) e.stopImmediatePropagation();
    clearClipboard();
    recordViolation('Alt key / Alt+Tab shortcut blocked', 'alt_tab');
    showBlurShield('Alt key navigation and Alt+Tab are strictly prohibited during the exam.', false);
    return false;
  }

  // 5. DISABLE TAB KEY (outside inputs to prevent cycling away)
  if(e.key === 'Tab' || e.code === 'Tab' || e.keyCode === 9){
    var tag = (e.target && e.target.tagName) ? e.target.tagName.toLowerCase() : '';
    if(tag !== 'input' && tag !== 'textarea'){
      e.preventDefault();
      e.stopPropagation();
      return false;
    }
  }

  // 6. DISABLE FUNCTION KEYS (F1-F12: F5 reload, F11 fullscreen, F12 devtools)
  if(/^F([1-9]|1[0-2])$/i.test(e.key) || (e.keyCode >= 112 && e.keyCode <= 123)){
    e.preventDefault();
    e.stopPropagation();
    if(e.stopImmediatePropagation) e.stopImmediatePropagation();
    if(e.key === 'F12' || e.keyCode === 123){
      recordViolation('Developer Tools shortcut blocked (F12)', 'devtools');
    } else if(e.key === 'F11' || e.keyCode === 122){
      recordViolation('Fullscreen toggle key blocked (F11)', 'fullscreen');
    } else if(e.key === 'F5' || e.keyCode === 116){
      recordViolation('Page reload key blocked (F5)', 'reload');
    }
    return false;
  }

  // 7. DISABLE BROWSER SHORTCUTS (Print, Save, View Source, Reload, DevTools)
  if(e.ctrlKey || e.metaKey){
    var k = (e.key || '').toLowerCase();
    if(k === 'p' || k === 's' || k === 'u' || k === 'r'){
      e.preventDefault();
      e.stopPropagation();
      if(e.stopImmediatePropagation) e.stopImmediatePropagation();
      recordViolation('Browser shortcut (' + (e.ctrlKey ? 'Ctrl+' : 'Cmd+') + k.toUpperCase() + ') blocked', 'shortcut');
      return false;
    }
    if(e.shiftKey && (k === 'i' || k === 'j' || k === 'c')){
      e.preventDefault();
      e.stopPropagation();
      if(e.stopImmediatePropagation) e.stopImmediatePropagation();
      recordViolation('Developer Tools shortcut blocked', 'devtools');
      return false;
    }
    // Block copy / cut / paste outside inputs
    if(k === 'c' || k === 'x' || k === 'v' || k === 'a'){
      var tag = (e.target && e.target.tagName) ? e.target.tagName.toLowerCase() : '';
      if(tag !== 'input' && tag !== 'textarea'){
        e.preventDefault();
        e.stopPropagation();
        clearClipboard();
        return false;
      }
    }
  }

  // Allow question stepper left/right arrow navigation if not typing in input/textarea
  var curTag = (e.target && e.target.tagName) ? e.target.tagName.toLowerCase() : '';
  if(curTag !== 'input' && curTag !== 'textarea'){
    if(typeof prevQuestion === 'function' && e.key === 'ArrowLeft') prevQuestion();
    else if(typeof nextQuestion === 'function' && e.key === 'ArrowRight') nextQuestion();
  }
}

function _onKeyUp(e){
  if(!_proctoringActive) return;
  if(e.key === 'PrintScreen' || e.code === 'PrintScreen' || e.keyCode === 44 || e.code === 'Snapshot'){
    clearClipboard();
    showBlurShield('Screenshot attempt detected! Screen captures are strictly prohibited.', false);
  }
}

function _onContextMenu(e){
  if(!_proctoringActive) return;
  e.preventDefault();
  return false;
}

function _onCopy(e){
  if(!_proctoringActive) return;
  var tag = (e.target && e.target.tagName) ? e.target.tagName.toLowerCase() : '';
  if(tag !== 'input' && tag !== 'textarea'){
    e.preventDefault();
    clearClipboard();
    return false;
  }
}

function _onDragStart(e){
  if(!_proctoringActive) return;
  e.preventDefault();
  return false;
}

function _onSelectStart(e){
  if(!_proctoringActive) return;
  var tag = (e.target && e.target.tagName) ? e.target.tagName.toLowerCase() : '';
  if(tag !== 'input' && tag !== 'textarea'){
    e.preventDefault();
    return false;
  }
}

function populateWatermark(){
  var layer = document.getElementById('quizWatermarkLayer');
  if(!layer) return;
  var text = (_studentName || 'STUDENT') + ' • ' + (_studentCode || '') + ' • CENLEARN EXAM';
  var html = '';
  for(var i = 0; i < 32; i++){
    html += '<div style="transform:rotate(-24deg);font-size:13px;font-weight:800;color:#0f172a;padding:24px 18px;white-space:nowrap;letter-spacing:1px;">' + escapeCqHtml(text) + '</div>';
  }
  layer.innerHTML = html;
}

function startQuizProctoring(initSwitches){
  _tabSwitches = initSwitches || 0;
  _fsExits = 0;
  _proctoringActive = true;
  _lastViolationTime = 0;

  document.body.classList.add('proctoring-quiz');
  var modal = document.getElementById('takeQuizModal');
  if(modal) modal.classList.add('proctor-active');

  hideBlurShield();

  // Try keyboard lock in fullscreen if supported
  if(navigator.keyboard && navigator.keyboard.lock){
    navigator.keyboard.lock(['Escape', 'AltLeft', 'AltRight', 'Tab']).catch(function(){});
  }

  // Enforce fullscreen requirement immediately
  var isFs = !!(document.fullscreenElement || document.webkitFullscreenElement || document.mozFullScreenElement || document.msFullscreenElement);
  if(!isFs){
    var docEl = document.documentElement;
    var p = (docEl.requestFullscreen) ? docEl.requestFullscreen() : (docEl.webkitRequestFullscreen ? docEl.webkitRequestFullscreen() : null);
    if(p && p.then){
      p.then(function(){
        if(navigator.keyboard && navigator.keyboard.lock){
          navigator.keyboard.lock(['Escape', 'AltLeft', 'AltRight', 'Tab']).catch(function(){});
        }
      }).catch(function(){
        showBlurShield('Fullscreen mode is strictly mandatory during quizzes. Click below to enter fullscreen and begin.', false);
      });
    } else {
      showBlurShield('Fullscreen mode is strictly mandatory during quizzes. Click below to enter fullscreen and begin.', false);
    }
  }

  document.addEventListener('visibilitychange', _onVisibilityChange);
  window.addEventListener('blur', _onWindowBlur);
  document.addEventListener('fullscreenchange', _onFsChange);
  document.addEventListener('webkitfullscreenchange', _onFsChange);
  document.addEventListener('mozfullscreenchange', _onFsChange);
  document.addEventListener('MSFullscreenChange', _onFsChange);
  window.addEventListener('keydown', _onKeyDown, true);
  window.addEventListener('keyup', _onKeyUp, true);
  window.addEventListener('contextmenu', _onContextMenu, true);
  window.addEventListener('copy', _onCopy, true);
  window.addEventListener('cut', _onCopy, true);
  window.addEventListener('dragstart', _onDragStart, true);
  window.addEventListener('selectstart', _onSelectStart, true);
}

function stopQuizProctoring(){
  _proctoringActive = false;
  _altTabAutoResumePending = false;
  _clearAltTabAutoReturn();

  document.body.classList.remove('proctoring-quiz');
  var modal = document.getElementById('takeQuizModal');
  if(modal) modal.classList.remove('proctor-active');

  hideBlurShield();

  if(navigator.keyboard && navigator.keyboard.unlock){
    try { navigator.keyboard.unlock(); } catch(e){}
  }

  document.removeEventListener('visibilitychange', _onVisibilityChange);
  window.removeEventListener('blur', _onWindowBlur);
  document.removeEventListener('fullscreenchange', _onFsChange);
  document.removeEventListener('webkitfullscreenchange', _onFsChange);
  document.removeEventListener('mozfullscreenchange', _onFsChange);
  document.removeEventListener('MSFullscreenChange', _onFsChange);
  window.removeEventListener('keydown', _onKeyDown, true);
  window.removeEventListener('keyup', _onKeyUp, true);
  window.removeEventListener('contextmenu', _onContextMenu, true);
  window.removeEventListener('copy', _onCopy, true);
  window.removeEventListener('cut', _onCopy, true);
  window.removeEventListener('dragstart', _onDragStart, true);
  window.removeEventListener('selectstart', _onSelectStart, true);

  if(document.fullscreenElement || document.webkitFullscreenElement){
    if(document.exitFullscreen) document.exitFullscreen().catch(function(){});
    else if(document.webkitExitFullscreen) document.webkitExitFullscreen();
  }
}

function closeQuizModalDirect(shouldRedirect){
  if(shouldRedirect === undefined) shouldRedirect = true;
  stopQuizProctoring();

  var modal = document.getElementById('takeQuizModal');
  if(modal) modal.style.display = 'none';

  var vBar = document.getElementById('quizViolationBar');
  if(vBar) vBar.style.display = 'none';

  var palBar = document.getElementById('quizPaletteBar');
  if(palBar) palBar.style.display = 'none';

  var confModal = document.getElementById('quizConfirmSubmitModal');
  if(confModal) confModal.style.display = 'none';

  if(_timerInt) { clearInterval(_timerInt); _timerInt = null; }
  if(_heartbeatInt) { clearInterval(_heartbeatInt); _heartbeatInt = null; }

  _quizId = null;
  _currentQuestionIdx = 0;

  // Clean URL: strip ?take=... so it doesn't re-trigger modal on reload
  var cleanUrl = window.location.pathname;
  var params = new URLSearchParams(window.location.search);
  params.delete('take');
  var pStr = params.toString();
  if(pStr) cleanUrl += '?' + pStr;

  window.history.replaceState({}, document.title, cleanUrl);
  if(shouldRedirect){
    window.location.href = cleanUrl;
  }
}

function closeQuizModal(){
  _confirmModalOpen = true;
  if(confirm("Exit quiz? Your progress will be saved.")){
    closeQuizModalDirect();
  } else {
    _confirmModalOpen = false;
  }
}

function takeQuiz(id){
  _quizId = id; _answers = {}; _tabSwitches = 0; _fsExits = 0; _currentQuestionIdx = 0; _isSubmitting = false;
  var bodyEl = document.getElementById('takeQuizBody');
  var cardArea = document.getElementById('quizQuestionCardArea');
  var footEl = document.getElementById('takeQuizFoot');
  var tEl = document.getElementById('quizTimer');
  var palBar = document.getElementById('quizPaletteBar');
  
  if(palBar) palBar.style.display = 'none';
  if(cardArea) cardArea.innerHTML = '<div style="text-align:center;padding:40px;color:#94a3b8;"><i class="fa fa-spinner fa-spin fa-2x"></i><p style="margin-top:12px;font-size:13px;">Loading quiz questions...</p></div>';
  if(footEl) footEl.style.display = 'none';
  if(tEl) tEl.style.display = 'none';
  document.getElementById('takeQuizModal').style.display = 'flex';

  var docEl = document.documentElement;
  if (docEl.requestFullscreen) { docEl.requestFullscreen().catch(function(){}); }
  else if (docEl.webkitRequestFullscreen) { docEl.webkitRequestFullscreen(); }

  if (_heartbeatInt) clearInterval(_heartbeatInt);
  _heartbeatInt = setInterval(function(){
    if (_quizId && document.getElementById('takeQuizModal') && document.getElementById('takeQuizModal').style.display === 'flex') {
      $.post(QUIZ_HANDLER_URL, { action: 'heartbeat', quiz_id: _quizId });
    }
  }, 10000);
  document.getElementById('quizProgress').innerHTML = '<i class="fa fa-pencil-square-o"></i> 0/0 Answered';

  $.post(QUIZ_HANDLER_URL, {action:'get_questions', quiz_id:id}, function(r){
    if(typeof r === 'string'){
      try { r = JSON.parse(r.trim()); } catch(e){ r = {success:false, msg:'Invalid data'}; }
    }
    if(!r || !r.success){
      if(cardArea) {
        cardArea.innerHTML = '<div style="padding:48px 24px;text-align:center;">'
          + '<div style="width:68px;height:68px;border-radius:50%;background:#fef2f2;border:2px solid #fecaca;display:flex;align-items:center;justify-content:center;margin:0 auto 16px;">'
          + '<i class="fa fa-clock-o" style="font-size:32px;color:#ef4444;"></i>'
          + '</div>'
          + '<h4 style="margin:0 0 8px;color:#0f172a;font-size:18px;font-weight:800;">Cannot Take Quiz</h4>'
          + '<p style="color:#64748b;font-size:13.5px;line-height:1.5;margin:0 auto 20px;max-width:380px;">' + escapeCqHtml(r && r.msg ? r.msg : 'This quiz has expired and is no longer accepting submissions.') + '</p>'
          + '<button type="button" onclick="closeQuizModalDirect()" style="padding:10px 22px;border-radius:10px;border:none;background:#64748b;color:#fff;font-weight:700;font-size:13px;cursor:pointer;"><i class="fa fa-arrow-left"></i> Return to Quizzes</button>'
          + '</div>';
      }
      return;
    }

    if(r.already_submitted){
      closeQuizModalDirect();
      return;
    }

    _quizQuestions = r.questions || [];
    _tabSwitches = parseInt(r.tab_switches) || 0;
    _answers = r.saved_answers || {};
    _currentQuestionIdx = 0;

    document.getElementById('takeQuizTitle').innerHTML='<i class="fa fa-question-circle"></i> ' + escapeCqHtml(r.quiz ? r.quiz.title : 'Quiz');
    updateQuizProgress();

    // Violation Warning Bar
    var vBar = document.getElementById('quizViolationBar');
    var vMsg = document.getElementById('quizViolationMsg');
    if (_tabSwitches > 0 && vBar && vMsg) {
      vMsg.textContent = 'Warning: ' + _tabSwitches + ' of 3 allowed violations (tab switches / page reloads) recorded!';
      vBar.style.display = 'flex';
    } else if (vBar) {
      vBar.style.display = 'none';
    }

    // Timer setup (continuous timer from server started_at)
    var secsLeft = 0;
    if (r.remaining_seconds !== undefined && r.remaining_seconds !== null) {
      secsLeft = parseInt(r.remaining_seconds) || 0;
    } else {
      var tLim = parseInt(r.quiz ? r.quiz.time_limit : 0) || 0;
      secsLeft = tLim * 60;
    }

    if(secsLeft > 0 && tEl){
      tEl.style.display = 'inline-flex';
      if(_timerInt) clearInterval(_timerInt);
      
      var renderTimerDisplay = function(){
        var m = Math.floor(secsLeft / 60);
        var s = secsLeft % 60;
        var mStr = (m < 10 ? '0' : '') + m;
        var sStr = (s < 10 ? '0' : '') + s;
        tEl.innerHTML = '<i class="fa fa-clock-o timer-icon"></i> <span class="timer-text">' + mStr + ':' + sStr + '</span>';
      };

      renderTimerDisplay();

      _timerInt = setInterval(function(){
        secsLeft--;
        renderTimerDisplay();
        if(secsLeft <= 0){
          clearInterval(_timerInt);
          executeFinalSubmit();
        }
      }, 1000);
    } else if(tEl) {
      tEl.style.display = 'none';
    }

    // Initialize Stepper Palette & Render First Question
    initQuestionPalette();
    renderCurrentQuestion();
    populateWatermark();
    if(footEl) footEl.style.display = 'flex';
    startQuizProctoring(_tabSwitches);
  }, 'json');
}

// ── Stepper Palette & Card Render Functions ────────────────────────────────────
function initQuestionPalette(){
  var wrap = document.getElementById('quizPaletteWrap');
  var palBar = document.getElementById('quizPaletteBar');
  if(!wrap) return;
  
  if(!_quizQuestions || _quizQuestions.length <= 1){
    if(palBar) palBar.style.display = 'none';
    return;
  }
  
  var html = '';
  _quizQuestions.forEach(function(q, i){
    html += '<button type="button" class="quiz-palette-btn" id="palBtn_' + i + '" data-idx="' + i + '" onclick="goToQuestion(' + i + ')" title="Question ' + (i+1) + '">' + (i+1) + '</button>';
  });
  wrap.innerHTML = html;
  if(palBar) palBar.style.display = 'flex';
  updatePaletteButtons();
}

function updatePaletteButtons(){
  if(!_quizQuestions) return;
  var answeredCount = 0;
  _quizQuestions.forEach(function(q, i){
    var btn = document.getElementById('palBtn_' + i);
    var ans = _answers[q.id];
    var isAns = (ans !== undefined && ans !== null && String(ans).trim() !== '');
    if(isAns) answeredCount++;
    if(btn){
      btn.classList.toggle('answered', isAns);
      btn.classList.toggle('current', i === _currentQuestionIdx);
    }
  });

  var sumText = document.getElementById('paletteSummaryText');
  if(sumText){
    sumText.textContent = answeredCount + ' of ' + _quizQuestions.length + ' Answered';
  }
}

function renderCurrentQuestion(){
  var cardArea = document.getElementById('quizQuestionCardArea');
  var footEl = document.getElementById('takeQuizFoot');
  if(!cardArea || !_quizQuestions || _quizQuestions.length === 0) return;

  var total = _quizQuestions.length;
  if(_currentQuestionIdx >= total) _currentQuestionIdx = total - 1;
  if(_currentQuestionIdx < 0) _currentQuestionIdx = 0;

  var q = _quizQuestions[_currentQuestionIdx];
  var qtype = String(q.question_type || 'multiple_choice').toLowerCase();
  var savedVal = _answers[q.id];
  var isAns = (savedVal !== undefined && savedVal !== null && String(savedVal).trim() !== '');

  // Detect matching question
  var isMatchingQuestion = (qtype === 'matching') || (Array.isArray(q.matching_pairs) && q.matching_pairs.length > 0) || (/column\s*a[\s\S]*column\s*b/i.test(q.question_text || ''));
  if(isMatchingQuestion){
    qtype = 'matching';
  }

  var typeLabels = {
    'multiple_choice': 'Single Multiple Choice',
    'multi_select': 'Multi-Select Multiple Choice',
    'true_false': 'True or False',
    'tf': 'True or False',
    'boolean': 'True or False',
    'modified_true_false': 'Modified True / False',
    'identification': 'Identification',
    'enumeration': 'Enumeration',
    'matching': 'Matching Type',
    'essay': 'Essay'
  };
  var typeLabel = typeLabels[qtype] || 'Question';

  var displayQuestionText = q.question_text || '';
  if(isMatchingQuestion){
    // Keep instruction line like "Match Column A terms with Column B definitions. (2 points each)"
    var insMatch = displayQuestionText.match(/^(Match\s+Column\s+A[\s\S]*?definitions\.?(?:\s*\([^\)]*\))?)/i);
    if(insMatch && insMatch[1]){
      displayQuestionText = insMatch[1].trim();
    } else {
      var beforeColA = displayQuestionText.split(/Column\s*A\s*:/i)[0].trim();
      displayQuestionText = (beforeColA && beforeColA.length > 8) ? beforeColA : 'Match Column A terms with Column B definitions.';
    }
  }

  var html = '<div class="quiz-single-card">'
    + '<div class="quiz-card-head">'
    + '  <div class="quiz-card-qnum">'
    + '    <span class="quiz-card-qnum-pill"><i class="fa fa-pencil"></i> Question ' + (_currentQuestionIdx + 1) + ' of ' + total + '</span>'
    + '    <span class="quiz-card-pts"><i class="fa fa-star-o"></i> ' + q.points + ' pt' + (q.points !== 1 ? 's' : '') + '</span>'
    + '  </div>'
    + '  <div class="quiz-card-badges">'
    + '    <span style="font-size:11.5px;font-weight:700;color:#64748b;background:#f8fafc;border:1px solid #e2e8f0;padding:4px 10px;border-radius:8px;">' + escapeCqHtml(typeLabel) + '</span>'
    + '    <span id="cardStatusBadge" class="quiz-card-status ' + (isAns ? 'answered' : 'unanswered') + '">'
    + (isAns ? '<i class="fa fa-check-circle"></i> Answered' : '<i class="fa fa-circle-o"></i> Unanswered')
    + '    </span>'
    + '  </div>'
    + '</div>'
    + '<div class="quiz-card-text" style="font-size:16px;font-weight:700;color:#0f172a;line-height:1.4;margin-bottom:16px;">' + escapeCqHtml(displayQuestionText) + '</div>';

  var optsData = Array.isArray(q.options_data) ? q.options_data : [];
  var opts = Array.isArray(q.options) ? q.options : [];

  // 1. SINGLE MULTIPLE CHOICE
  if(qtype === 'multiple_choice'){
    var list = (optsData.length > 0) ? optsData : opts.map(function(t, idx){ return { id: 'opt_' + idx, text: t }; });
    html += '<div style="display:flex;flex-direction:column;gap:8px;margin-top:12px;">';
    list.forEach(function(opt, oi){
      var optId = (typeof opt === 'object' && opt.id) ? opt.id : opt;
      var optText = (typeof opt === 'object' && opt.text) ? opt.text : opt;
      var isOptSel = (savedVal === optId || savedVal === optText);

      html += '<div class="quiz-opt ' + (isOptSel ? 'selected' : '') + '" onclick="selectOpt(this,' + q.id + ')" data-qid="' + q.id + '" data-val="' + escapeCqAttr(optId) + '">'
        + '<span class="quiz-opt-circle">' + String.fromCharCode(65 + oi) + '</span>'
        + '<span style="flex:1;font-size:14.5px;font-weight:600;">' + escapeCqHtml(optText) + '</span>'
        + '</div>';
    });
    html += '</div>';
  }
  // 2. MULTI-SELECT MULTIPLE CHOICE
  else if(qtype === 'multi_select'){
    var curSelected = Array.isArray(savedVal) ? savedVal : (savedVal ? [savedVal] : []);
    var list = (optsData.length > 0) ? optsData : opts.map(function(t, idx){ return { id: 'opt_' + idx, text: t }; });
    html += '<div style="background:#eff6ff;border:1px solid #bfdbfe;border-radius:8px;padding:8px 12px;margin:8px 0;font-size:12px;color:#1e40af;"><i class="fa fa-check-square-o"></i> Select all correct answers that apply:</div>';
    html += '<div style="display:flex;flex-direction:column;gap:8px;margin-top:8px;">';
    list.forEach(function(opt, oi){
      var optId = (typeof opt === 'object' && opt.id) ? opt.id : opt;
      var optText = (typeof opt === 'object' && opt.text) ? opt.text : opt;
      var isOptSel = curSelected.includes(optId) || curSelected.includes(optText);

      html += '<div class="quiz-opt ' + (isOptSel ? 'selected' : '') + '" onclick="toggleMultiOpt(this,' + q.id + ',\'' + escapeCqAttr(optId) + '\')" data-qid="' + q.id + '" data-val="' + escapeCqAttr(optId) + '">'
        + '<span class="quiz-opt-box"><i class="fa fa-check"></i></span>'
        + '<span style="flex:1;font-size:14.5px;font-weight:600;">' + escapeCqHtml(optText) + '</span>'
        + '</div>';
    });
    html += '</div>';
  }
  // 3. TRUE OR FALSE
  else if(qtype === 'true_false' || qtype === 'tf' || qtype === 'boolean'){
    var isTrueSel = (savedVal === 'true' || savedVal === true);
    var isFalseSel = (savedVal === 'false' || savedVal === false);
    html += '<div class="quiz-tf">'
      + '<div class="quiz-opt ' + (isTrueSel ? 'selected' : '') + '" onclick="selectOpt(this,' + q.id + ')" data-qid="' + q.id + '" data-val="true" style="justify-content:center;gap:10px;padding:16px;"><i class="fa fa-check" style="color:#10b981;font-size:16px;"></i> <strong>True</strong></div>'
      + '<div class="quiz-opt ' + (isFalseSel ? 'selected' : '') + '" onclick="selectOpt(this,' + q.id + ')" data-qid="' + q.id + '" data-val="false" style="justify-content:center;gap:10px;padding:16px;"><i class="fa fa-times" style="color:#ef4444;font-size:16px;"></i> <strong>False</strong></div>'
      + '</div>';
  }
  // 4. MODIFIED TRUE OR FALSE
  else if(qtype === 'modified_true_false'){
    var curValStr = typeof savedVal === 'string' ? savedVal : '';
    var isT = (curValStr.toLowerCase() === 'true');
    var isF = (curValStr.toLowerCase().startsWith('false') || (curValStr !== '' && !isT));
    var corrPart = isF ? (curValStr.replace(/^false\s*[\—\-\:]\s*/i, '').trim()) : '';

    html += '<div style="background:#fff7ed;border:1px solid #fed7aa;border-radius:9px;padding:12px 14px;margin-bottom:12px;font-size:12.5px;color:#92400e;"><i class="fa fa-info-circle"></i> If True, click True. If False, click False and provide the corrected word/phrase.</div>';
    html += '<div class="quiz-tf" style="margin-bottom:12px;">'
      + '<div class="quiz-opt ' + (isT ? 'selected' : '') + '" onclick="selectMtfChoice(' + q.id + ', true)" style="justify-content:center;gap:8px;padding:12px;"><i class="fa fa-check" style="color:#10b981;"></i> <strong>True</strong></div>'
      + '<div class="quiz-opt ' + (isF ? 'selected' : '') + '" onclick="selectMtfChoice(' + q.id + ', false)" style="justify-content:center;gap:8px;padding:12px;"><i class="fa fa-times" style="color:#ef4444;"></i> <strong>False</strong></div>'
      + '</div>';
    html += '<div id="mtfCorrectionBox_' + q.id + '" style="display:' + (isF ? 'block' : 'none') + ';">'
      + '<label style="font-size:12px;font-weight:700;color:#0f172a;margin-bottom:4px;display:block;">Correct replacement word/phrase:</label>'
      + '<input type="text" class="quiz-id-input" id="mtfInput_' + q.id + '" value="' + escapeCqAttr(corrPart) + '" placeholder="e.g. Mitochondria" oninput="updateMtfInput(' + q.id + ', this.value)">'
      + '</div>';
  }
  // 5. MATCHING TYPE (Two-Table Column A & Column B Design matching mockup)
  else if(qtype === 'matching'){
    var matchAns = (typeof savedVal === 'object' && savedVal !== null) ? savedVal : {};
    
    // Extract Column A items and Column B items
    var pairs = Array.isArray(q.matching_pairs) && q.matching_pairs.length > 0 ? q.matching_pairs : [];
    var colA = [];
    var colB = [];

    if(pairs.length > 0){
      pairs.forEach(function(p, idx){
        var aId = p.col_a_id || p.pair_id || ('a-' + (idx + 1));
        var bId = p.col_b_id || ('b-' + (idx + 1));
        colA.push({ id: aId, text: p.col_a_text || ('Item ' + (idx + 1)) });
        colB.push({ id: bId, letter: String.fromCharCode(65 + idx), text: p.col_b_text || ('Definition ' + (idx + 1)) });
      });
    } else {
      // Fallback: parse from question_text Column A and options Column B
      var qText = q.question_text || '';
      var aItems = [];
      
      var colAPart = '';
      var colASplit = qText.split(/Column\s*A\s*[:\-]/i);
      if(colASplit.length > 1){
        colAPart = colASplit[1].split(/Column\s*B/i)[0].trim();
      }
      
      if(colAPart){
        colAPart = colAPart.replace(/[\(\[\{].*?[\)\]\}]/g, '').trim();
        var splits = colAPart.split(/(?:\r?\n|\s*\d+[\.\)\-]\s*|,\s*|\s+(?=[A-Z][a-z]+))/).map(function(s){ return s.trim(); }).filter(function(s){
          return s && !/^(terms|with|and|definitions|column)$/i.test(s);
        });
        if(splits.length > 0){
          aItems = splits;
        }
      }

      if(aItems.length === 0){
        aItems = ['Dog', 'Mars', 'Rose'];
      }

      var bList = (optsData.length > 0) ? optsData : opts;
      bList.forEach(function(opt, bIdx){
        var bId = (typeof opt === 'object' && opt.id) ? opt.id : ('opt_' + bIdx);
        var bText = (typeof opt === 'object' && opt.text) ? opt.text : opt;
        var cleanBText = String(bText).replace(/^[a-zA-Z0-9][\.\)\:\-\s]+/i, '').trim();
        colB.push({ id: bId, letter: String.fromCharCode(65 + bIdx), text: cleanBText || bText });
      });

      aItems.forEach(function(aText, aIdx){
        colA.push({ id: 'a-' + (aIdx + 1), text: aText });
      });
    }

    html += '<div style="margin-top:14px;">'
      
      // ── COLUMN A TABLE ──────────────────────────────
      + '<div style="border:1.5px solid #93c5fd;border-radius:12px;overflow-x:auto;-webkit-overflow-scrolling:touch;background:#fff;box-shadow:0 2px 10px rgba(0,0,0,0.03);">'
      + '  <div style="background:#eff6ff;color:#1e40af;font-size:15px;font-weight:800;text-align:center;padding:12px;border-bottom:1.5px solid #93c5fd;letter-spacing:0.5px;">'
      + '    COLUMN A'
      + '  </div>'
      + '  <table style="width:100%;border-collapse:collapse;">'
      + '    <tbody>';

    colA.forEach(function(itemA, aIdx){
      var pairKey = itemA.id;
      var curVal = matchAns[pairKey] || '';
      var isMatched = (curVal !== undefined && curVal !== null && String(curVal).trim() !== '');

      // Find chosen text / label
      var matchedOpt = colB.find(function(b){ return b.id === curVal || b.letter === curVal || b.text === curVal; });
      var matchedDisplay = matchedOpt ? (matchedOpt.letter + '. ' + matchedOpt.text) : '';

      html += '<tr style="border-bottom:1.5px solid #dbeafe;background:' + (isMatched ? '#f8fafc' : '#fff') + ';">'
        + '  <td style="width:52px;text-align:center;font-weight:800;font-size:15px;color:#0f172a;border-right:1.5px solid #bfdbfe;padding:16px 8px;vertical-align:middle;">' + (aIdx + 1) + '.</td>'
        + '  <td style="padding:14px 18px;border-right:1.5px solid #bfdbfe;vertical-align:middle;">'
        + '    <strong style="font-size:15px;color:#0f172a;display:block;">' + escapeCqHtml(itemA.text) + '</strong>'
        + (isMatched ? '<span style="display:inline-flex;align-items:center;gap:4px;color:#15803d;background:#dcfce7;border:1px solid #86efac;padding:2px 8px;border-radius:6px;font-size:11.5px;font-weight:700;margin-top:6px;"><i class="fa fa-check-circle"></i> ' + escapeCqHtml(matchedDisplay) + '</span>' : '')
        + '  </td>'
        + '  <td style="padding:12px 16px;width:240px;vertical-align:middle;">'
        + '    <select class="form-control" style="border-radius:8px;font-size:13.5px;font-weight:700;height:40px;border:1.5px solid ' + (isMatched ? '#22c55e' : '#cbd5e1') + ';background:' + (isMatched ? '#f0fdf4' : '#fff') + ';color:' + (isMatched ? '#15803d' : '#334155') + ';cursor:pointer;" onchange="updateMatchingChoice(' + q.id + ',\'' + escapeCqAttr(pairKey) + '\',this.value)">'
        + '      <option value="">Select answer ▾</option>';

      colB.forEach(function(itemB){
        var isSel = (curVal === itemB.id || curVal === itemB.letter || curVal === itemB.text);
        html += '<option value="' + escapeCqAttr(itemB.id) + '" ' + (isSel ? 'selected' : '') + '>' + itemB.letter + '. ' + escapeCqHtml(itemB.text) + '</option>';
      });

      html += '    </select>'
        + '  </td>'
        + '</tr>';
    });

    html += '    </tbody>'
      + '  </table>'
      + '</div>'
      + '</div>';
  }
  // 6. ENUMERATION
  else if(qtype === 'enumeration'){
    html += '<div style="background:#eff6ff;border:1px solid #bfdbfe;border-radius:9px;padding:12px 14px;margin-bottom:10px;font-size:12.5px;color:#1d4ed8;"><i class="fa fa-info-circle"></i> List items separated by commas or newlines (e.g. Solid, Liquid, Gas)</div>'
      + '<input type="text" class="quiz-id-input" value="' + escapeCqAttr(savedVal || '') + '" placeholder="Item 1, Item 2, Item 3" oninput="updateIdAnswer(' + q.id + ',this.value)" data-qid="' + q.id + '">';
  }
  // 7. ESSAY
  else if(qtype === 'essay'){
    var valStr = String(savedVal || '');
    var wordCount = valStr.trim() ? valStr.trim().split(/\s+/).length : 0;
    html += '<div style="margin-bottom:8px;"><textarea class="quiz-id-input" rows="7" placeholder="Write your essay answer here in complete sentences..." oninput="updateEssayAnswer(' + q.id + ',this.value)" data-qid="' + q.id + '" style="resize:vertical;min-height:160px;line-height:1.6;font-size:13.5px;">' + escapeCqHtml(valStr) + '</textarea></div>'
      + '<div style="display:flex;align-items:center;justify-content:space-between;font-size:11.5px;color:#64748b;">'
      + '<span><i class="fa fa-magic" style="color:#6366f1;"></i> Graded with Semantic Understanding (ideas & concepts)</span>'
      + '<span id="essayWordCount_' + q.id + '" style="font-weight:700;color:#0f172a;">' + wordCount + ' words</span>'
      + '</div>';
  }
  // 8. IDENTIFICATION
  else {
    html += '<input type="text" class="quiz-id-input" value="' + escapeCqAttr(savedVal || '') + '" placeholder="Type your answer here..." oninput="updateIdAnswer(' + q.id + ',this.value)" data-qid="' + q.id + '">';
  }

  html += '</div>';
  cardArea.innerHTML = html;

  // Update navigation controls
  var prevBtn = document.getElementById('btnPrevQuestion');
  var nextBtn = document.getElementById('btnNextQuestion');
  var subBtn = document.getElementById('btnSubmitQuiz');
  var countText = document.getElementById('stepCounterText');

  if(prevBtn) prevBtn.disabled = (_currentQuestionIdx === 0);
  if(countText) countText.textContent = 'Question ' + (_currentQuestionIdx + 1) + ' of ' + total;

  if(nextBtn){
    if(_currentQuestionIdx >= total - 1){
      nextBtn.style.display = 'none';
    } else {
      nextBtn.style.display = 'inline-flex';
    }
  }
  if(subBtn){
    if(_currentQuestionIdx >= total - 1){
      subBtn.style.display = 'inline-flex';
    } else {
      subBtn.style.display = 'none';
    }
  }

  if(footEl) footEl.style.display = 'flex';
  updatePaletteButtons();

  // Scroll active palette button into view smoothly
  var activeBtn = document.getElementById('palBtn_' + _currentQuestionIdx);
  if(activeBtn && activeBtn.scrollIntoView){
    activeBtn.scrollIntoView({ behavior: 'smooth', block: 'nearest', inline: 'center' });
  }
}

function goToQuestion(idx){
  if(!_quizQuestions || idx < 0 || idx >= _quizQuestions.length) return;
  _currentQuestionIdx = idx;
  renderCurrentQuestion();
}

function prevQuestion(){
  if(_currentQuestionIdx > 0){
    goToQuestion(_currentQuestionIdx - 1);
  }
}

function nextQuestion(){
  if(_quizQuestions && _currentQuestionIdx < _quizQuestions.length - 1){
    goToQuestion(_currentQuestionIdx + 1);
  }
}

function selectOpt(el, qid){
  document.querySelectorAll('.quiz-opt[data-qid="'+qid+'"]').forEach(function(o){ o.classList.remove('selected'); });
  el.classList.add('selected');
  var val = el.getAttribute('data-val');
  if(val !== null && val !== undefined) {
    _answers[qid] = val;
  }
  updateCardAnswerStatus(true);
  updateQuizProgress();
  updatePaletteButtons();
  saveDraftAnswers();
}

function toggleMultiOpt(el, qid, optId){
  if(!Array.isArray(_answers[qid])) {
    _answers[qid] = _answers[qid] ? [_answers[qid]] : [];
  }
  var idx = _answers[qid].indexOf(optId);
  if(idx > -1) {
    _answers[qid].splice(idx, 1);
    el.classList.remove('selected');
  } else {
    _answers[qid].push(optId);
    el.classList.add('selected');
  }
  if(_answers[qid].length === 0) delete _answers[qid];
  updateCardAnswerStatus(_answers[qid] && _answers[qid].length > 0);
  updateQuizProgress();
  updatePaletteButtons();
  saveDraftAnswers();
}

function selectMtfChoice(qid, isTrue){
  var box = document.getElementById('mtfCorrectionBox_' + qid);
  if(isTrue){
    _answers[qid] = 'True';
    if(box) box.style.display = 'none';
  } else {
    var inp = document.getElementById('mtfInput_' + qid);
    var corr = inp ? inp.value.trim() : '';
    _answers[qid] = corr ? ('False — ' + corr) : 'False';
    if(box) box.style.display = 'block';
  }
  renderCurrentQuestion();
  updateQuizProgress();
  updatePaletteButtons();
  saveDraftAnswers();
}

function updateMtfInput(qid, val){
  val = (val || '').trim();
  _answers[qid] = val ? ('False — ' + val) : 'False';
  updateCardAnswerStatus(true);
  updateQuizProgress();
  updatePaletteButtons();
  saveDraftAnswers();
}

function updateMatchingChoice(qid, pairKey, val){
  if(typeof _answers[qid] !== 'object' || _answers[qid] === null){
    _answers[qid] = {};
  }
  if(val){
    _answers[qid][pairKey] = val;
  } else {
    delete _answers[qid][pairKey];
  }
  var hasMatches = Object.keys(_answers[qid]).length > 0;
  if(!hasMatches) delete _answers[qid];
  updateCardAnswerStatus(hasMatches);
  updateQuizProgress();
  updatePaletteButtons();
  saveDraftAnswers();
}

function updateEssayAnswer(qid, val){
  var trimmed = (val || '').trim();
  var isAns = false;
  if(trimmed.length > 0){
    _answers[qid] = val;
    isAns = true;
    var wcEl = document.getElementById('essayWordCount_' + qid);
    if(wcEl) wcEl.textContent = trimmed.split(/\s+/).length + ' words';
  } else {
    delete _answers[qid];
    isAns = false;
  }
  updateCardAnswerStatus(isAns);
  updateQuizProgress();
  updatePaletteButtons();
  saveDraftAnswers();
}

function updateIdAnswer(qid, val){
  var trimmed = (val || '').trim();
  var isAns = false;
  if(trimmed.length > 0){
    _answers[qid] = trimmed;
    isAns = true;
  } else {
    delete _answers[qid];
    isAns = false;
  }
  updateCardAnswerStatus(isAns);
  updateQuizProgress();
  updatePaletteButtons();
  saveDraftAnswers();
}

function updateCardAnswerStatus(isAns){
  var statusBadge = document.getElementById('cardStatusBadge');
  if(statusBadge){
    statusBadge.className = 'quiz-card-status ' + (isAns ? 'answered' : 'unanswered');
    statusBadge.innerHTML = isAns ? '<i class="fa fa-check-circle"></i> Answered' : '<i class="fa fa-circle-o"></i> Unanswered';
  }
}

function saveDraftAnswers(){
  if(_quizId && _answers){
    $.post(QUIZ_HANDLER_URL, {
      action: 'save_draft',
      quiz_id: _quizId,
      answers: JSON.stringify(_answers)
    });
  }
}

function updateQuizProgress(){
  var answeredCount = Object.keys(_answers).length;
  var totalCount = _quizQuestions ? _quizQuestions.length : 0;
  var pEl = document.getElementById('quizProgress');
  if(pEl){
    pEl.innerHTML = '<i class="fa fa-pencil-square-o"></i> ' + answeredCount + '/' + totalCount + ' Answered';
  }
}

function escapeCqHtml(str){
  return String(str||'').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#039;');
}

function escapeCqAttr(str){
  return String(str||'').replace(/&/g,'&amp;').replace(/"/g,'&quot;').replace(/'/g,'&#039;');
}

var _isSubmitting = false;

function submitQuizAnswers(auto){
  if(_isSubmitting) return;
  if(!auto){
    var answeredCount = Object.keys(_answers).length;
    var totalCount = _quizQuestions ? _quizQuestions.length : 0;
    var unanswered = totalCount - answeredCount;

    _confirmModalOpen = true;
    var confirmModal = document.getElementById('quizConfirmSubmitModal');
    var confirmText = document.getElementById('quizConfirmSubmitText');
    if(confirmModal && confirmText){
      if(unanswered > 0){
        confirmText.innerHTML = '<span style="color:#ef4444;font-weight:700;"><i class="fa fa-exclamation-triangle"></i> You have ' + unanswered + ' unanswered question' + (unanswered !== 1 ? 's' : '') + ' out of ' + totalCount + '!</span><br><br>Are you sure you want to submit your quiz answers now? Once submitted, you cannot change your answers.';
      } else {
        confirmText.innerHTML = 'All <strong>' + totalCount + '</strong> questions answered! Are you ready to submit your exam?';
      }
      confirmModal.style.display = 'flex';
      return;
    }

    _confirmModalOpen = true;
    var conf = confirm(unanswered > 0 ? ('Warning: You have ' + unanswered + ' unanswered question(s)!\n\nSubmit anyway?') : 'Are you sure you want to submit your quiz answers?');
    if(!conf){
      _confirmModalOpen = false;
      return;
    }
  }

  executeFinalSubmit();
}

var _submittedQuizId = null;

function cancelQuizSubmit(){
  _confirmModalOpen = false;
  var confirmModal = document.getElementById('quizConfirmSubmitModal');
  if(confirmModal) confirmModal.style.display = 'none';
  var btnConf = document.getElementById('btnConfirmFinalSubmit');
  if(btnConf){ btnConf.disabled = false; btnConf.innerHTML = 'Yes, Submit'; }
}

function closePostSubmitModal(){
  var postModal = document.getElementById('quizPostSubmitModal');
  if(postModal) postModal.style.display = 'none';
  window.location.href = 'quizzes';
}

function closePostSubmitModalAndReview(){
  var postModal = document.getElementById('quizPostSubmitModal');
  if(postModal) postModal.style.display = 'none';
  if(_submittedQuizId){
    window.location.href = 'quizzes?review=' + _submittedQuizId;
  } else {
    window.location.href = 'quizzes';
  }
}

function executeFinalSubmit(){
  if(_isSubmitting || !_quizId) return;
  _isSubmitting = true;
  _confirmModalOpen = false;
  _submittedQuizId = _quizId;
  stopQuizProctoring(); // Immediately detach all anti-cheat listeners & shield

  if(_timerInt) { clearInterval(_timerInt); _timerInt = null; }

  // Immediate responsive feedback on buttons
  var btnConf = document.getElementById('btnConfirmFinalSubmit');
  if(btnConf) { btnConf.disabled = true; btnConf.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Submitting Exam...'; }

  var btnSubmit = document.getElementById('btnSubmitQuiz');
  if(btnSubmit) { btnSubmit.disabled = true; btnSubmit.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Submitting...'; }

  $.post(QUIZ_HANDLER_URL, {
    action: 'submit',
    quiz_id: _submittedQuizId,
    answers: JSON.stringify(_answers),
    tab_switches: _tabSwitches,
    fullscreen_exits: _fsExits
  }, function(r){
    _isSubmitting = false;
    if(btnSubmit) { btnSubmit.disabled = false; btnSubmit.innerHTML = '<i class="fa fa-check"></i> Submit Quiz'; }
    if(btnConf) { btnConf.disabled = false; btnConf.innerHTML = 'Yes, Submit'; }

    if(r && (r.success || r.already_submitted || (r.msg && r.msg.toLowerCase().indexOf('already submitted') !== -1))){
      // Close taking modal without reloading page
      closeQuizModalDirect(false);

      var postModal = document.getElementById('quizPostSubmitModal');
      if(postModal){
        var isReleased = parseInt(r.scores_released || 0) === 1;
        var subtextEl = document.getElementById('postSubmitSubtext');
        var scoreRow = document.getElementById('postSubmitScoreRow');
        var scoreVal = document.getElementById('postSubmitScoreVal');
        var feedbackRow = document.getElementById('postSubmitFeedbackRow');
        var revBtn = document.getElementById('postSubmitReviewBtn');

        if(isReleased && r.score !== undefined && r.total !== undefined){
          var totalPts = parseFloat(r.total) || 0;
          var earnedPts = parseFloat(r.score) || 0;
          var pct = totalPts > 0 ? Math.round((earnedPts / totalPts) * 100) : 0;

          if(subtextEl) subtextEl.innerHTML = 'Your exam responses have been evaluated and your score is available.';
          if(scoreRow) {
            scoreRow.style.display = 'flex';
            if(scoreVal) scoreVal.innerHTML = '<strong>' + earnedPts + ' / ' + totalPts + '</strong> (' + pct + '%)';
          }
          if(feedbackRow) {
            feedbackRow.innerHTML = '<span style="color:#64748b;">AI Feedback:</span><strong style="color:#16a34a;"><i class="fa fa-check-circle"></i> Available to Review</strong>';
          }
          if(revBtn) revBtn.style.display = 'inline-flex';
        } else {
          if(subtextEl) subtextEl.innerHTML = 'Your responses have been recorded securely. Your score and AI educational feedback are currently pending teacher verification and release.';
          if(scoreRow) scoreRow.style.display = 'none';
          if(feedbackRow) {
            feedbackRow.innerHTML = '<span style="color:#64748b;">Score &amp; AI Feedback:</span><span style="color:#d97706;font-weight:700;"><i class="fa fa-clock-o"></i> Pending Teacher Verification</span>';
          }
          if(revBtn) revBtn.style.display = 'none';
        }

        postModal.style.display = 'flex';
      } else {
        window.location.href = 'quizzes';
      }
    } else {
      var confirmModal = document.getElementById('quizConfirmSubmitModal');
      if(confirmModal) confirmModal.style.display = 'none';
      alert((r && r.msg) || 'Submission failed. Please try again.');
    }
  }, 'json').fail(function(){
    _isSubmitting = false;
    if(btnSubmit) { btnSubmit.disabled = false; btnSubmit.innerHTML = '<i class="fa fa-check"></i> Submit Quiz'; }
    if(btnConf) { btnConf.disabled = false; btnConf.innerHTML = 'Yes, Submit'; }
    var confirmModal = document.getElementById('quizConfirmSubmitModal');
    if(confirmModal) confirmModal.style.display = 'none';
    alert('Network error while submitting. Please check your connection and try again.');
  });
}

function showPendingReleaseNotice(quizTitle){
  alert('Status for "' + (quizTitle || 'Quiz') + '":\n\nYour quiz has been submitted successfully! Your score and AI Tutor Feedback will become visible as soon as your teacher verifies and releases the scores.');
}

function closeQuizFeedbackModal(){
  var m = document.getElementById('quizFeedbackModal');
  if(m) m.style.display = 'none';
}

function viewStudentQuizFeedback(quizId, quizTitle){
  var modal = document.getElementById('quizFeedbackModal');
  var body = document.getElementById('quizFeedbackBody');
  var headTitle = document.getElementById('quizFeedbackTitle');
  if(!modal || !body) return;

  if(headTitle) headTitle.innerHTML = '<i class="fa fa-lightbulb-o" style="color:#38bdf8;"></i> ' + escapeCqHtml(quizTitle || 'Quiz Feedback & Review');
  body.innerHTML = '<div style="text-align:center;padding:60px 20px;color:#64748b;"><i class="fa fa-spinner fa-spin fa-2x"></i><p style="margin-top:12px;font-weight:600;font-size:14px;">Loading your personalized educational feedback...</p></div>';
  modal.style.display = 'flex';

  $.post(QUIZ_HANDLER_URL, {
    action: 'get_student_answers',
    quiz_id: quizId
  }, function(res){
    if(typeof res === 'string'){ try { res = JSON.parse(res.trim()); } catch(e){} }
    if(!res || !res.success){
      var noticeIcon = (res && res.pending_release) ? 'fa-clock-o' : 'fa-exclamation-circle';
      var alertClass = (res && res.pending_release) ? 'alert-warning' : 'alert-danger';
      body.innerHTML = '<div class="alert ' + alertClass + '" style="margin:20px;font-size:13.5px;line-height:1.5;"><i class="fa ' + noticeIcon + '"></i> ' + (res && res.msg ? res.msg : 'Failed to load feedback.') + '</div>';
      return;
    }
    renderStudentFeedbackContent(res);
  }, 'json').fail(function(){
    body.innerHTML = '<div class="alert alert-danger" style="margin:20px;"><i class="fa fa-exclamation-circle"></i> Network error loading feedback. Please try again.</div>';
  });
}

function resolveOptionLabel(optId, options, optData){
  if(optId === undefined || optId === null || optId === '') return '';
  var s = String(optId).trim();
  if(!s) return '';

  // 1. Try options_data by exact ID
  if(optData && Array.isArray(optData) && optData.length){
    for(var i = 0; i < optData.length; i++){
      var item = optData[i];
      if(!item) continue;
      var itemId = (typeof item === 'object' && item.id) ? String(item.id).trim() : '';
      var itemText = (typeof item === 'object' && item.text !== undefined) ? String(item.text).trim() : String(item).trim();
      if(itemId && (itemId === s || itemId.toLowerCase() === s.toLowerCase())){
        return String.fromCharCode(65 + i) + '. ' + itemText;
      }
    }
  }

  // 2. Try positional format "opt-N" or "opt_N"
  var numMatch = s.match(/^opt[\-_](\d+)$/i);
  if(numMatch){
    var idx = parseInt(numMatch[1], 10);
    if(options && options[idx] !== undefined){
      return String.fromCharCode(65 + idx) + '. ' + options[idx];
    }
    if(optData && optData[idx] !== undefined){
      var oTxt = (typeof optData[idx] === 'object' && optData[idx].text !== undefined) ? optData[idx].text : optData[idx];
      return String.fromCharCode(65 + idx) + '. ' + oTxt;
    }
  }

  // 3. Try matching option text
  if(options && Array.isArray(options)){
    for(var j = 0; j < options.length; j++){
      if(String(options[j]).trim().toLowerCase() === s.toLowerCase()){
        return String.fromCharCode(65 + j) + '. ' + options[j];
      }
    }
  }

  return s;
}

function formatStudentAnswerDisplay(rawVal, options, type, pairs, optionsData){
  if(rawVal === undefined || rawVal === null || rawVal === '') return '(No response provided)';
  var optData = optionsData || [];

  // Multi-select / Multiple answers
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
        else ids = rawVal.split(',').map(function(item){ return item.trim(); });
      } catch(e){
        ids = rawVal.split(',').map(function(item){ return item.trim(); });
      }
    }
    if(ids.length === 0) return '(No response provided)';
    return ids.map(function(id){ return resolveOptionLabel(id, options, optData); }).join(', ');
  }

  // Matching type
  if(type === 'matching' || (pairs && pairs.length > 0)){
    var givenMap = {};
    if(typeof rawVal === 'object' && rawVal !== null){
      givenMap = rawVal;
    } else if(typeof rawVal === 'string' && (rawVal.trim().startsWith('{') || rawVal.trim().startsWith('['))){
      try { givenMap = JSON.parse(rawVal.trim()); } catch(e){ givenMap = {}; }
    }
    if(pairs && pairs.length){
      var pairOutputs = [];
      pairs.forEach(function(pair, pIdx){
        var aId = pair.col_a_id || ('a-' + (pIdx + 1));
        var aText = pair.col_a_text || ('Item ' + (pIdx + 1));
        var studentChoiceBId = givenMap[aId] || givenMap[pIdx] || '';
        var bText = '';
        for(var k = 0; k < pairs.length; k++){
          if(pairs[k].col_b_id === studentChoiceBId){
            bText = pairs[k].col_b_text;
            break;
          }
        }
        if(!bText && studentChoiceBId) bText = studentChoiceBId;
        if(studentChoiceBId){
          pairOutputs.push((pIdx + 1) + '. ' + aText + ' → ' + (bText || '(Unmatched)'));
        }
      });
      if(pairOutputs.length > 0) return pairOutputs.join('\n');
    }
  }

  // Modified true/false
  if(type === 'modified_true_false' || type === 'modified_tf'){
    if(typeof rawVal === 'object' && rawVal !== null){
      var t = rawVal.truth ? String(rawVal.truth).toUpperCase() : '';
      var c = rawVal.correction ? (' — ' + rawVal.correction) : '';
      return t + c;
    }
    if(typeof rawVal === 'string' && rawVal.trim().startsWith('{')){
      try {
        var mtf = JSON.parse(rawVal.trim());
        var t2 = mtf.truth ? String(mtf.truth).toUpperCase() : '';
        var c2 = mtf.correction ? (' — ' + mtf.correction) : '';
        return t2 + c2;
      } catch(e){}
    }
  }

  // Single choice / MCQ
  if(type === 'multiple_choice'){
    var singleVal = rawVal;
    if(Array.isArray(rawVal) && rawVal.length > 0) singleVal = rawVal[0];
    else if(typeof rawVal === 'object' && rawVal !== null){
      var objVals = Object.values(rawVal);
      if(objVals.length > 0) singleVal = objVals[0];
    } else if(typeof rawVal === 'string' && (rawVal.trim().startsWith('[') || rawVal.trim().startsWith('{'))){
      try {
        var pMcq = JSON.parse(rawVal.trim());
        if(Array.isArray(pMcq) && pMcq.length > 0) singleVal = pMcq[0];
      } catch(e){}
    }
    return resolveOptionLabel(singleVal, options, optData);
  }

  if(typeof rawVal === 'object' && rawVal !== null){
    var objValues = Object.values(rawVal);
    if(objValues.length > 0) return objValues.join(', ');
  }

  return String(rawVal);
}

function renderStudentFeedbackContent(res){
  var body = document.getElementById('quizFeedbackBody');
  if(!body) return;

  var pct = parseFloat(res.percentage || 0);
  var badgeBg = '#dcfce7', badgeClr = '#15803d', badgeText = 'Proficient';
  if(pct < 60){ badgeBg = '#fee2e2'; badgeClr = '#991b1b'; badgeText = 'Needs Improvement'; }
  else if(pct < 75){ badgeBg = '#fef3c7'; badgeClr = '#92400e'; badgeText = 'Developing'; }
  else if(pct >= 90){ badgeBg = '#dcfce7'; badgeClr = '#15803d'; badgeText = 'Mastery Achieved'; }

  var questions = res.questions || [];
  var totalCount = questions.length;
  var correctCount = 0, partialCount = 0, missedCount = 0;
  questions.forEach(function(q){
    if(q.is_correct) correctCount++;
    else if(parseFloat(q.earned_points) > 0) partialCount++;
    else missedCount++;
  });

  var html = '';

  // 1. Overview Banner
  html += '<div style="background:#fff;border-radius:12px;border:1px solid #e2e8f0;padding:18px 20px;margin-bottom:18px;box-shadow:0 2px 4px rgba(0,0,0,0.02);">';
  html += '  <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;">';
  html += '    <div>';
  html += '      <h3 style="margin:0 0 4px 0;font-size:17px;font-weight:800;color:#0f172a;">' + escapeCqHtml(res.quiz_title || 'Quiz Assessment') + '</h3>';
  html += '      <div style="font-size:12.5px;color:#64748b;">';
  html += '        <span><i class="fa fa-book"></i> ' + escapeCqHtml(res.class_name || 'Class') + '</span>';
  if(res.subject) html += ' &bull; <span>' + escapeCqHtml(res.subject) + '</span>';
  if(res.submitted_at) html += ' &bull; <span><i class="fa fa-calendar"></i> ' + escapeCqHtml(res.submitted_at) + '</span>';
  html += '      </div>';
  html += '    </div>';
  html += '    <div style="display:flex;align-items:center;gap:10px;">';
  html += '      <div style="text-align:right;">';
  html += '        <span style="font-size:11px;font-weight:700;color:#64748b;text-transform:uppercase;display:block;">Your Score</span>';
  html += '        <span style="font-size:18px;font-weight:900;color:#0f172a;">' + res.score + ' <span style="font-size:13px;font-weight:600;color:#64748b;">/ ' + res.total_points + '</span></span>';
  html += '      </div>';
  html += '      <span style="background:' + badgeBg + ';color:' + badgeClr + ';padding:6px 12px;border-radius:8px;font-size:13px;font-weight:800;display:inline-flex;align-items:center;gap:5px;">';
  html += '        ' + pct + '% (' + badgeText + ')';
  html += '      </span>';
  html += '    </div>';
  html += '  </div>';

  // Stats chips & Guidance summary
  html += '  <div style="display:flex;gap:8px;margin-top:14px;flex-wrap:wrap;">';
  html += '    <span style="background:#f0fdf4;border:1px solid #bbf7d0;color:#166534;font-size:11.5px;font-weight:700;padding:4px 10px;border-radius:6px;"><i class="fa fa-check-circle"></i> ' + correctCount + ' Correct</span>';
  if(partialCount > 0) html += '    <span style="background:#fffbeb;border:1px solid #fde68a;color:#92400e;font-size:11.5px;font-weight:700;padding:4px 10px;border-radius:6px;"><i class="fa fa-adjust"></i> ' + partialCount + ' Partial Credit</span>';
  if(missedCount > 0)  html += '    <span style="background:#fef2f2;border:1px solid #fecaca;color:#991b1b;font-size:11.5px;font-weight:700;padding:4px 10px;border-radius:6px;"><i class="fa fa-times-circle"></i> ' + missedCount + ' Needs Review</span>';
  html += '  </div>';

  if(missedCount === 0 && partialCount === 0){
    html += '  <div style="background:#f0fdf4;border:1.5px solid #bbf7d0;border-radius:10px;padding:12px 16px;margin-top:12px;display:flex;align-items:center;gap:10px;">';
    html += '    <i class="fa fa-trophy" style="color:#16a34a;font-size:22px;"></i>';
    html += '    <div style="font-size:12.5px;color:#166534;">';
    html += '      <strong style="display:block;font-size:13px;margin-bottom:2px;">Outstanding! All questions correct!</strong>';
    html += '      You achieved 100% mastery on this quiz. Great job!';
    html += '    </div>';
    html += '  </div>';
  } else {
    html += '  <div style="background:#f0fdfa;border:1.5px solid #99f6e4;border-radius:10px;padding:12px 16px;margin-top:12px;display:flex;align-items:center;gap:10px;">';
    html += '    <i class="fa fa-lightbulb-o" style="color:#0d9488;font-size:22px;"></i>';
    html += '    <div style="font-size:12.5px;color:#115e59;">';
    html += '      <strong style="display:block;font-size:13px;margin-bottom:2px;">AI Tutor Guidance Active</strong>';
    html += '      Detailed AI feedback, learning tips, and improvement strategies are provided below for the question' + (missedCount + partialCount > 1 ? 's' : '') + ' that need review.';
    html += '    </div>';
    html += '  </div>';
  }
  html += '</div>';

  // Missing Module notice if applicable (Rule 1)
  if(!res.module_available && (missedCount > 0 || partialCount > 0)){
    html += '<div style="background:#fffbeb;border:1.5px solid #fde68a;border-radius:12px;padding:14px 18px;margin-bottom:18px;display:flex;gap:12px;align-items:flex-start;">';
    html += '  <i class="fa fa-info-circle" style="color:#d97706;font-size:18px;margin-top:2px;"></i>';
    html += '  <div style="font-size:12.5px;color:#92400e;line-height:1.45;">';
    html += '    <strong style="display:block;font-size:13px;margin-bottom:2px;">No Learning Module Uploaded Yet</strong>';
    html += '    Your teacher has not uploaded a learning module for <strong>' + escapeCqHtml(res.subject || res.class_name || 'this subject') + '</strong> yet. The educational guidance and hints below are based on key concepts from your quiz questions. Ask your teacher to upload a module so you can review the full lesson materials and master these topics.';
    html += '  </div>';
    html += '</div>';
  }

  // 2. Question Cards
  html += '<div style="display:flex;flex-direction:column;gap:16px;">';
  questions.forEach(function(q, idx){
    var isCorr = (q.is_correct === true);
    var earned = parseFloat(q.earned_points || 0);
    var maxP = parseFloat(q.points || 1);
    var isPartial = (!isCorr && earned > 0);

    var cardBorder = isCorr ? '#bbf7d0' : (isPartial ? '#fde68a' : '#fecaca');
    var statusPill = isCorr
      ? '<span style="background:#dcfce7;color:#15803d;padding:3px 10px;border-radius:6px;font-size:11.5px;font-weight:800;"><i class="fa fa-check-circle"></i> Correct (' + earned + '/' + maxP + ' pts)</span>'
      : (isPartial
        ? '<span style="background:#fef3c7;color:#92400e;padding:3px 10px;border-radius:6px;font-size:11.5px;font-weight:800;"><i class="fa fa-adjust"></i> Partial Credit (' + earned + '/' + maxP + ' pts)</span>'
        : '<span style="background:#fee2e2;color:#991b1b;padding:3px 10px;border-radius:6px;font-size:11.5px;font-weight:800;"><i class="fa fa-times-circle"></i> Needs Review (0/' + maxP + ' pts)</span>');

    // Format Given Answer using readable labels
    var givenStr = formatStudentAnswerDisplay(q.given_answer, q.options, q.question_type, q.matching_pairs, q.options_data);

    // Format Correct Answer if wrong/partial
    var corrStr = '';
    if(!isCorr || earned < maxP){
      if(q.question_type === 'multi_select' || q.question_type === 'multiple_answers'){
        var corrIds = Array.isArray(q.correct_option_ids) ? q.correct_option_ids : [];
        if(corrIds.length > 0){
          corrStr = corrIds.map(function(id){ return resolveOptionLabel(id, q.options, q.options_data); }).join(', ');
        } else if(q.correct_answer){
          corrStr = formatStudentAnswerDisplay(q.correct_answer, q.options, q.question_type, q.matching_pairs, q.options_data);
        }
      } else if(q.question_type === 'multiple_choice'){
        corrStr = resolveOptionLabel(q.correct_answer, q.options, q.options_data);
      } else if(q.correct_answer && q.question_type !== 'essay'){
        corrStr = String(q.correct_answer);
      }
    }

    var ansBoxBg = isCorr ? '#f0fdf4' : (isPartial ? '#fffbeb' : '#fef2f2');
    var ansBoxBorder = isCorr ? '#bbf7d0' : (isPartial ? '#fde68a' : '#fecaca');

    html += '<div style="background:#fff;border-radius:12px;border:1.5px solid ' + cardBorder + ';padding:18px 20px;box-shadow:0 1px 3px rgba(0,0,0,0.02);">';
    html += '  <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:10px;flex-wrap:wrap;gap:8px;">';
    html += '    <div style="display:flex;align-items:center;gap:8px;">';
    html += '      <span style="background:#0f172a;color:#fff;font-size:11px;font-weight:800;padding:2px 8px;border-radius:6px;">Question ' + (idx + 1) + '</span>';
    html += '      <span style="background:#f1f5f9;color:#475569;font-size:11px;font-weight:700;padding:2px 8px;border-radius:6px;border:1px solid #e2e8f0;">' + escapeCqHtml(q.topic || 'General') + '</span>';
    html += '      <span style="font-size:11px;color:#64748b;">' + escapeCqHtml(q.question_type || '') + '</span>';
    html += '    </div>';
    html += '    <div>' + statusPill + '</div>';
    html += '  </div>';

    html += '  <div style="font-size:14.5px;font-weight:700;color:#0f172a;line-height:1.45;margin-bottom:12px;">' + escapeCqHtml(q.question_text || '') + '</div>';

    // Student Answer Box
    html += '  <div style="background:' + ansBoxBg + ';border:1px solid ' + ansBoxBorder + ';border-radius:8px;padding:12px 14px;margin-bottom:12px;font-size:13px;">';
    html += '    <div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:10px;">';
    html += '      <div style="flex:1;min-width:220px;">';
    html += '        <strong style="color:#475569;display:block;margin-bottom:3px;font-size:11.5px;text-transform:uppercase;">Your Answer:</strong>';
    html += '        <div style="color:#0f172a;font-weight:700;white-space:pre-wrap;font-size:13.5px;">' + escapeCqHtml(givenStr) + '</div>';
    html += '      </div>';
    if(!isCorr && corrStr){
      html += '      <div style="flex:1;min-width:220px;background:#f0fdf4;border:1px solid #bbf7d0;border-radius:6px;padding:8px 12px;">';
      html += '        <strong style="color:#15803d;display:block;margin-bottom:3px;font-size:11px;text-transform:uppercase;"><i class="fa fa-check-circle"></i> Correct Answer:</strong>';
      html += '        <div style="color:#166534;font-weight:700;font-size:13px;">' + escapeCqHtml(corrStr) + '</div>';
      html += '      </div>';
    }
    html += '    </div>';
    html += '  </div>';

    // If Correct: Show clean success card without bulky remedial box
    if(isCorr && earned >= maxP){
      html += '  <div style="background:#f0fdf4;border:1.5px solid #bbf7d0;border-radius:10px;padding:12px 16px;margin-top:10px;display:flex;align-items:center;gap:10px;">';
      html += '    <span style="width:28px;height:28px;border-radius:50%;background:#16a34a;color:#fff;display:inline-flex;align-items:center;justify-content:center;font-size:14px;flex-shrink:0;"><i class="fa fa-check"></i></span>';
      html += '    <div>';
      html += '      <strong style="color:#15803d;font-size:13px;display:block;">Correct Answer!</strong>';
      html += '      <span style="font-size:12px;color:#166534;">You answered this question accurately and demonstrated solid mastery of this concept.</span>';
      html += '    </div>';
      html += '  </div>';
    } else {
      // AI Educational Feedback Assistant Box for Incorrect / Partial questions
      var sf = q.structured_feedback;
      var well = sf ? sf.what_you_did_well : '';
      var improve = sf ? sf.what_to_improve : '';
      var tip = sf ? sf.learning_tip : '';
      var again = sf ? sf.try_again : '';
      var quote = sf ? sf.motivation : '';

      if(!well && q.ai_feedback){
        var fbText = String(q.ai_feedback);
        var wellM = fbText.match(/🌟\s*What You Did Well\s*[\r\n]+([\s\S]*?)(?=💡|\n\n|$)/i);
        var impM  = fbText.match(/💡\s*What to Improve\s*[\r\n]+([\s\S]*?)(?=📚|\n\n|$)/i);
        var tipM  = fbText.match(/📚\s*Learning Tip\s*[\r\n]+([\s\S]*?)(?=✍️|\n\n|$)/i);
        var agM   = fbText.match(/✍️\s*Try Again\s*[\r\n]+([\s\S]*?)(?=💬|\n\n|$)/i);
        var qM    = fbText.match(/💬\s*Motivation\s*[\r\n]+([\s\S]*?)$/i);
        if(wellM) well = wellM[1].trim();
        if(impM)  improve = impM[1].trim();
        if(tipM)  tip = tipM[1].trim();
        if(agM)   again = agM[1].trim();
        if(qM)    quote = qM[1].replace(/["“”]/g, '').trim();
      }

      html += '  <div style="background:#fcfdfd;border:1.5px solid #cbd5e1;border-radius:10px;padding:14px;margin-top:10px;">';
      html += '    <div style="display:flex;align-items:center;gap:7px;margin-bottom:10px;">';
      html += '      <span style="width:24px;height:24px;border-radius:6px;background:#0284c7;color:#fff;display:inline-flex;align-items:center;justify-content:center;font-size:12px;"><i class="fa fa-graduation-cap"></i></span>';
      html += '      <strong style="color:#0369a1;font-size:13px;letter-spacing:-0.2px;">AI Educational Tutor Feedback</strong>';
      html += '    </div>';

      if(isPartial && well){
        html += '    <div style="background:#f0fdf4;border:1px solid #bbf7d0;border-radius:8px;padding:10px 14px;margin-bottom:8px;font-size:12.5px;color:#166534;line-height:1.45;">';
        html += '      <strong style="color:#15803d;display:flex;align-items:center;gap:6px;margin-bottom:3px;"><i class="fa fa-star" style="color:#eab308;"></i> What You Did Well</strong>';
        html += '      <div>' + escapeCqHtml(well) + '</div>';
        html += '    </div>';
      }

      if(improve){
        html += '    <div style="background:#fffbeb;border:1px solid #fde68a;border-radius:8px;padding:10px 14px;margin-bottom:8px;font-size:12.5px;color:#92400e;line-height:1.45;">';
        html += '      <strong style="color:#b45309;display:flex;align-items:center;gap:6px;margin-bottom:3px;"><i class="fa fa-lightbulb-o" style="color:#f59e0b;"></i> What to Improve</strong>';
        html += '      <div>' + escapeCqHtml(improve) + '</div>';
        html += '    </div>';
      }

      if(tip){
        html += '    <div style="background:#eff6ff;border:1px solid #bfdbfe;border-radius:8px;padding:10px 14px;margin-bottom:8px;font-size:12.5px;color:#1e40af;line-height:1.45;">';
        html += '      <strong style="color:#2563eb;display:flex;align-items:center;gap:6px;margin-bottom:3px;"><i class="fa fa-book" style="color:#3b82f6;"></i> Learning Tip</strong>';
        html += '      <div>' + escapeCqHtml(tip) + '</div>';
        html += '    </div>';
      }

      if(again){
        html += '    <div style="background:#eef2ff;border:1px solid #c7d2fe;border-radius:8px;padding:10px 14px;margin-bottom:8px;font-size:12.5px;color:#3730a3;line-height:1.45;">';
        html += '      <strong style="color:#4f46e5;display:flex;align-items:center;gap:6px;margin-bottom:3px;"><i class="fa fa-pencil" style="color:#6366f1;"></i> Try Again (Next Attempt Strategy)</strong>';
        html += '      <div>' + escapeCqHtml(again) + '</div>';
        html += '    </div>';
      }

      if(quote){
        html += '    <div style="background:#faf5ff;border:1px solid #e9d5ff;border-radius:8px;padding:10px 14px;margin-bottom:4px;font-size:12.5px;color:#6b21a8;line-height:1.45;">';
        html += '      <strong style="color:#7e22ce;display:flex;align-items:center;gap:6px;margin-bottom:3px;"><i class="fa fa-commenting-o" style="color:#a855f7;"></i> Motivation</strong>';
        html += '      <em>&ldquo;' + escapeCqHtml(quote) + '&rdquo;</em>';
        html += '    </div>';
      }
      html += '  </div>';
    }

    // Writing & Grammar Coaching Card (if present)
    if(q.grammar_feedback && q.grammar_feedback.has_grammar_issues){
      var gf = q.grammar_feedback;
      html += '  <div style="background:#fdf4ff;border:1px solid #f0abfc;border-radius:10px;padding:12px 16px;margin-top:10px;">';
      html += '    <div style="font-weight:800;color:#86198f;font-size:12.5px;margin-bottom:6px;display:flex;align-items:center;gap:6px;"><i class="fa fa-font"></i> Writing &amp; Clarity Feedback (Ideas Graded Separately)</div>';
      html += '    <div style="font-size:12px;color:#701a75;margin-bottom:4px;"><strong>Your Main Idea:</strong> ' + escapeCqHtml(gf.student_idea) + '</div>';
      html += '    <div style="font-size:12px;color:#701a75;margin-bottom:4px;"><strong>What Needs Improvement:</strong> ' + escapeCqHtml(gf.needs_improvement) + '</div>';
      html += '    <div style="font-size:12px;color:#15803d;background:#fff;padding:6px 10px;border-radius:6px;border:1px solid #e9d5ff;margin-top:4px;"><strong>How to Improve:</strong> ' + escapeCqHtml(gf.how_to_improve) + '</div>';
      if(gf.quote){
        html += '    <div style="font-size:11.5px;color:#a21caf;margin-top:6px;font-style:italic;">&ldquo;' + escapeCqHtml(gf.quote) + '&rdquo;</div>';
      }
      html += '  </div>';
    }

    // Teacher Feedback (if any)
    if(q.teacher_feedback){
      html += '  <div style="background:#f8fafc;border:1.5px solid #cbd5e1;border-radius:8px;padding:10px 14px;margin-top:10px;font-size:12.5px;color:#334155;">';
      html += '    <strong style="color:#0f172a;"><i class="fa fa-user-circle" style="color:#4f46e5;"></i> Teacher Feedback:</strong> ' + escapeCqHtml(q.teacher_feedback);
      html += '  </div>';
    }

    html += '</div>';
  });
  html += '</div>';

  body.innerHTML = html;
}

$(document).ready(function(){
  var urlParams = new URLSearchParams(window.location.search);
  var takeId = parseInt(urlParams.get('take') || '0', 10);
  var reviewId = parseInt(urlParams.get('review') || urlParams.get('open_quiz') || '0', 10);

  if(takeId > 0){
    takeQuiz(takeId);
  } else if(reviewId > 0){
    viewStudentQuizFeedback(reviewId);
  }
});
</script>
</body>
</html>

