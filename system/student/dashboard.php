<?php
include '../includes/session.php';
include '../includes/conn.php';
include '../shared/analytics_engine.php';

$uc = $conn->real_escape_string($user['user_code']);

// AJAX check for live sessions
if (($_GET['action'] ?? '') === 'get_live_sessions') {
    header('Content-Type: application/json');
    $liveSessions = $conn->query("
        SELECT ls.*, c.class_name, c.id AS class_id
        FROM live_sessions ls JOIN classes c ON ls.class_id=c.id JOIN class_members cm ON cm.class_id=c.id
        WHERE cm.user_code='$uc' AND ls.status='live' LIMIT 3
    ");
    $sessions = [];
    while($ls = $liveSessions->fetch_assoc()){
        $sessions[] = [
            'class_id' => $ls['class_id'],
            'class_name' => $ls['class_name'],
            'title' => $ls['title'] ?: 'Live Class'
        ];
    }
    echo json_encode($sessions);
    exit;
}

$student_analytics = cenlearn_student_recommendations($conn, $uc);
$topic_recs        = cenlearn_topic_recommendations($conn, $uc);

// Auto-record study plan snapshot into history if not already recorded today
$currentPlanItems = !empty($topic_recs['recommendations'])
  ? array_values(array_filter($topic_recs['recommendations'], fn($r) => $r['score_pct'] !== null || !empty($r['modules'])))
  : [];
if (!empty($currentPlanItems) || !empty($topic_recs['motivational_quote'])) {
    cenlearn_save_study_plan_snapshot(
        $conn,
        $uc,
        $student_analytics['overall_risk'] ?? 'on_track',
        $student_analytics['risk_score'] ?? 0,
        $student_analytics['recommendations'] ?? [],
        $currentPlanItems,
        $topic_recs['motivational_quote'] ?? null
    );
}
$studyPlanHistory = cenlearn_get_study_plan_history($conn, $uc);
$historyCount     = count($studyPlanHistory);

// Load multi-class personalized topic recommendations and study plans (Section 1, 5, 20)
$multiClassData = cenlearn_get_student_multi_class_recommendations($conn, $uc);
$multiSummary = $multiClassData['overall_summary'] ?? $multiClassData['summary'] ?? [];
$enrolledClassesPlans = $multiClassData['classes'] ?? [];
$studyPlanApiOnline = function_exists('_is_ml_service_online') ? _is_ml_service_online() : false;

$studentClassId = intval($_GET['class_id'] ?? $_GET['study_class_id'] ?? 0);
if (!$studentClassId && !empty($enrolledClassesPlans)) {
    $studentClassId = intval($enrolledClassesPlans[0]['class_id']);
}

// Build enrolled classes list
$studentClassesList = [];
foreach ($enrolledClassesPlans as $ecp) {
    $studentClassesList[] = [
        'id' => $ecp['class_id'],
        'class_name' => $ecp['class_name'],
        'subject' => $ecp['subject']
    ];
}
if (empty($studentClassesList)) {
    $studentClassesRes = $conn->query("
        SELECT c.id, c.class_name, c.subject 
        FROM class_members cm 
        JOIN classes c ON cm.class_id = c.id 
        WHERE cm.user_code = '$uc' AND (c.is_archived = 0 OR c.is_archived IS NULL)
        ORDER BY c.class_name ASC
    ");
    if ($studentClassesRes) {
        while($scRow = $studentClassesRes->fetch_assoc()) $studentClassesList[] = $scRow;
    }
}

$activeAiStudyPlan = $studentClassId ? cenlearn_get_ai_study_plan($conn, $studentClassId, $uc) : null;

$uq = $conn->query("SELECT * FROM users WHERE user_code='$uc'");
if($uq->num_rows > 0) $user = array_merge($user, $uq->fetch_assoc());

// Check if background sync is requested via AJAX
if (($_GET['action'] ?? '') === 'sync_profile') {
    header('Content-Type: application/json');
    $synced = false;
    if (defined('TECHNOPAL_API_URL')) {
        $token = defined('TECHNOPAL_API_TOKEN') ? TECHNOPAL_API_TOKEN : '';
        $apiUrl = TECHNOPAL_API_URL . '?' . http_build_query([
            'action'    => 'student_schedule',
            'token'     => $token,
            'user_code' => $uc,
        ]);
        $ch = curl_init($apiUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT        => 3,
            CURLOPT_USERAGENT      => 'Mozilla/5.0',
        ]);
        $raw = @curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($http_code == 200 && $raw) {
            $cleaned = iconv('UTF-8', 'UTF-8//IGNORE', mb_convert_encoding($raw, 'UTF-8', 'UTF-8'));
            $api_data = json_decode(trim($cleaned), true);
            if (is_array($api_data)) {
                if (!empty($api_data['student']) && is_array($api_data['student'])) {
                    $api_data = array_merge($api_data['student'], $api_data);
                }
                if (!empty($api_data['program_code'])) {
                    $pc = $conn->real_escape_string($api_data['program_code'] ?? '');
                    $pd = $conn->real_escape_string($api_data['program_description'] ?? '');
                    $yl = intval($api_data['year_level'] ?? 0);
                    $sec = $conn->real_escape_string($api_data['section'] ?? '');
                    $fn = $conn->real_escape_string($api_data['first_name'] ?? '');
                    $mn = $conn->real_escape_string($api_data['middle_name'] ?? '');
                    $ln = $conn->real_escape_string($api_data['last_name'] ?? '');
                    $now = date('Y-m-d H:i:s');
                    $conn->query("UPDATE users SET program_code='$pc', program_description='$pd', year_level=$yl, section='$sec', first_name='$fn', middle_name='$mn', last_name='$ln', api_cached_at='$now' WHERE user_code='$uc'");
                    $synced = true;
                }
            }
        }
    }
    echo json_encode(['success' => $synced]);
    exit;
}

$user['program_code']        = $user['program_code']        ?? '';
$user['program_description'] = $user['program_description'] ?? '';
$user['year_level']          = $user['year_level']          ?? '';
$user['section']             = $user['section']             ?? '';
$user['gender']              = $user['gender']              ?? '';
$user['cp_number']           = $user['cp_number']           ?? '';
$user['email_address']       = $user['email_address']       ?? '';
$user['middle_name']         = $user['middle_name']         ?? '';

$isGraduated = !empty($user['graduated_at']) || strtoupper($user['user_group'] ?? '') === 'ALUMNI';
$graduatedAt = $user['graduated_at'] ?? null;

$safeCountStudent = function($sql) use ($conn) {
    try {
        $r = $conn->query($sql);
        if ($r && ($row = $r->fetch_assoc())) {
            return (int)($row['c'] ?? 0);
        }
    } catch (\Throwable $e) {}
    return 0;
};

$studentYear = intval($user['year_level'] ?? 0);
$activeYearCond = ($studentYear > 0)
    ? "AND (c.year_level IS NULL OR c.year_level = '' OR c.year_level = 0 OR CAST(c.year_level AS UNSIGNED) >= $studentYear)"
    : "";

$classCount = $safeCountStudent("SELECT COUNT(*) AS c FROM class_members cm JOIN classes c ON cm.class_id=c.id WHERE cm.user_code='$uc' AND c.teacher_code!='$uc' AND (c.is_archived=0 OR c.is_archived IS NULL) AND (c.is_subject_only=0 OR c.is_subject_only IS NULL) $activeYearCond");

// Quiz & Assignment KPI stats
$totalQuizzesCount = $safeCountStudent("SELECT COUNT(*) AS c FROM quizzes q JOIN class_members cm ON cm.class_id=q.class_id JOIN classes c ON q.class_id=c.id WHERE cm.user_code='$uc' AND q.is_active=1 AND (c.is_archived=0 OR c.is_archived IS NULL) AND (c.is_subject_only=0 OR c.is_subject_only IS NULL) $activeYearCond");
$completedQuizzesCount = $safeCountStudent("SELECT COUNT(DISTINCT quiz_id) AS c FROM quiz_submissions WHERE student_code='$uc'");

$totalAssignCount = $safeCountStudent("SELECT COUNT(*) AS c FROM assignments a JOIN class_members cm ON cm.class_id=a.class_id JOIN classes c ON a.class_id=c.id WHERE cm.user_code='$uc' AND (c.is_archived=0 OR c.is_archived IS NULL) AND (c.is_subject_only=0 OR c.is_subject_only IS NULL) $activeYearCond");
$completedAssignCount = $safeCountStudent("SELECT COUNT(DISTINCT assignment_id) AS c FROM assignment_submissions WHERE student_code='$uc'");

$pendingAssign = $conn->query("
    SELECT a.id AS assignment_id, a.title, a.due_date, a.points, a.instructions, c.class_name, c.id AS class_id
    FROM assignments a JOIN classes c ON a.class_id=c.id JOIN class_members cm ON cm.class_id=c.id
    WHERE cm.user_code='$uc'
      AND (c.is_archived=0 OR c.is_archived IS NULL)
      AND (c.is_subject_only=0 OR c.is_subject_only IS NULL)
      $activeYearCond
      AND NOT EXISTS (SELECT 1 FROM assignment_submissions s WHERE s.assignment_id=a.id AND s.student_code='$uc')
    ORDER BY a.due_date IS NULL, a.due_date ASC LIMIT 10
");

$pendingQuiz = $conn->query("
    SELECT q.id, q.title, q.start_date, q.due_date, q.time_limit, (SELECT COUNT(*) FROM quiz_questions qq WHERE qq.quiz_id=q.id) AS q_count, c.class_name, c.id AS class_id
    FROM quizzes q JOIN classes c ON q.class_id=c.id JOIN class_members cm ON cm.class_id=c.id
    WHERE cm.user_code='$uc' AND q.is_active=1
      AND (c.is_archived=0 OR c.is_archived IS NULL)
      AND (c.is_subject_only=0 OR c.is_subject_only IS NULL)
      $activeYearCond
      AND NOT EXISTS (SELECT 1 FROM quiz_submissions s WHERE s.quiz_id=q.id AND s.student_code='$uc')
    GROUP BY q.id
    ORDER BY q.due_date IS NULL, q.due_date ASC LIMIT 10
");

$recentGrades = $conn->query("
    SELECT s.grade, s.submitted_at, a.title, a.points, c.class_name
    FROM assignment_submissions s JOIN assignments a ON s.assignment_id=a.id JOIN classes c ON a.class_id=c.id
    WHERE s.student_code='$uc' AND s.grade IS NOT NULL
      AND (c.is_archived=0 OR c.is_archived IS NULL)
      AND (c.is_subject_only=0 OR c.is_subject_only IS NULL)
    ORDER BY s.submitted_at DESC LIMIT 5
");

$publishedGrades = $conn->query("
    SELECT pg.*, c.class_name, c.subject, u.first_name AS teacher_first, u.last_name AS teacher_last
    FROM published_grades pg
    JOIN classes c ON pg.class_id=c.id
    LEFT JOIN users u ON UPPER(TRIM(c.teacher_code))=UPPER(TRIM(u.user_code))
    WHERE pg.student_code='$uc'
      AND (c.is_archived=0 OR c.is_archived IS NULL)
      AND (c.is_subject_only=0 OR c.is_subject_only IS NULL)
    ORDER BY pg.published_at DESC
");

$liveSessions = $conn->query("
    SELECT ls.*, c.class_name, c.id AS class_id
    FROM live_sessions ls JOIN classes c ON ls.class_id=c.id JOIN class_members cm ON cm.class_id=c.id
    WHERE cm.user_code='$uc' AND ls.status='live'
      AND (c.is_archived=0 OR c.is_archived IS NULL)
      AND (c.is_subject_only=0 OR c.is_subject_only IS NULL)
    LIMIT 3
");

$upcomingLiveSessions = $conn->query("
    SELECT ls.*, c.class_name, c.id AS class_id
    FROM live_sessions ls JOIN classes c ON ls.class_id=c.id JOIN class_members cm ON cm.class_id=c.id
    WHERE cm.user_code='$uc' AND ls.status='scheduled'
      AND (c.is_archived=0 OR c.is_archived IS NULL)
      AND (c.is_subject_only=0 OR c.is_subject_only IS NULL)
    ORDER BY ls.scheduled_at ASC
    LIMIT 4
");

$liveSessionsList = [];
if ($liveSessions) while ($ls = $liveSessions->fetch_assoc()) $liveSessionsList[] = $ls;
$upcomingLiveList = [];
if ($upcomingLiveSessions) while ($us = $upcomingLiveSessions->fetch_assoc()) $upcomingLiveList[] = $us;

// Initials for avatar
$initials = strtoupper(substr($user['first_name'],0,1).substr($user['last_name'],0,1));
$fullName  = trim($user['first_name'].' '.($user['middle_name']?$user['middle_name'][0].'. ':'').$user['last_name']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>CenLearn — Student Dashboard</title>
  <link rel="stylesheet" href="bower_components/bootstrap/dist/css/bootstrap.min.css">
  <link rel="stylesheet" href="bower_components/font-awesome/css/font-awesome.min.css">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="dist/css/cenlearn.css?v=3.0">
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="dist/css/cenlearn-student-ui.css?v=1.2">
  <style>
    *{box-sizing:border-box;}
    html,body{margin:0;padding:0;overflow-x:hidden;}
    body{font-family:'Inter',sans-serif;background:#f0f4f8;color:#1e293b;}

    /* ── Sidebar ── */
    .sd-sidebar{position:fixed;top:0;left:0;width:260px;height:100vh;background:linear-gradient(180deg,#0c1a2e 0%,#0f2d4a 55%,#0f5f80 100%);display:flex;flex-direction:column;z-index:200;transition:transform .3s cubic-bezier(.4,0,.2,1);transform:translateX(-260px);}
    .sd-sidebar.open{transform:translateX(0);}
    @media(min-width:901px){.sd-sidebar{transform:translateX(0);}}
    .sb-brand{padding:26px 22px 18px;border-bottom:1px solid rgba(255,255,255,.08);}
    .sb-logo{width:40px;height:40px;border-radius:10px;background:linear-gradient(135deg,#1792bb,#0f5f80);display:inline-flex;align-items:center;justify-content:center;margin-bottom:10px;box-shadow:0 4px 12px rgba(23,146,187,.4);}
    .sb-logo i{color:#fff;font-size:17px;}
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

    /* ── Main ── */
    .sd-main{margin-left:0;height:100vh;display:flex;flex-direction:column;overflow:hidden;transition:margin 0s;background:#f0f4f8;}
    @media(min-width:901px){.sd-main{margin-left:260px;}}

    /* ── Pinned Profile Hero Header (Excluded from scroll) ── */
    .sd-hero-pinned{flex-shrink:0;padding:20px 28px 10px 28px;background:#f0f4f8;position:relative;z-index:30;}
    .mobile-only-toggle{display:none;}
    @media(max-width:900px){
      .sd-main{height:100vh;}
      .sd-hero-pinned{padding:14px 14px 8px 14px;}
      .mobile-only-toggle{display:inline-flex;align-items:center;justify-content:center;position:absolute;top:22px;right:22px;z-index:40;background:rgba(255,255,255,.25);color:#fff;border:1px solid rgba(255,255,255,.4);border-radius:8px;padding:6px 11px;font-size:15px;cursor:pointer;}
    }

    /* ── Content (Scrollable down & up) ── */
    .sd-content{padding:10px 28px 40px;flex:1;min-height:0;overflow-y:auto;overflow-x:hidden;-webkit-overflow-scrolling:touch;overscroll-behavior-y:contain;scroll-behavior:smooth;}
    .sd-content::-webkit-scrollbar{width:8px;height:8px;}
    .sd-content::-webkit-scrollbar-track{background:transparent;}
    .sd-content::-webkit-scrollbar-thumb{background:#cbd5e1;border-radius:4px;}
    .sd-content::-webkit-scrollbar-thumb:hover{background:#94a3b8;}

    /* ── Profile Hero Card ── */
    .profile-hero{background:linear-gradient(135deg,#0f2d4a 0%,#1792bb 100%);border-radius:20px;padding:0;overflow:hidden;margin-bottom:0;position:relative;min-height:140px;}
    .profile-hero-dots{position:absolute;inset:0;opacity:.06;background-image:radial-gradient(circle,#fff 1.5px,transparent 1.5px);background-size:24px 24px;pointer-events:none;}
    .profile-hero-inner{position:relative;z-index:1;padding:28px 32px;display:flex;align-items:center;gap:24px;flex-wrap:wrap;}
    .profile-av{width:80px;height:80px;border-radius:50%;background:rgba(255,255,255,.15);border:3px solid rgba(255,255,255,.3);display:flex;align-items:center;justify-content:center;font-size:28px;font-weight:800;color:#fff;flex-shrink:0;box-shadow:0 4px 20px rgba(0,0,0,.2);}
    .profile-info{flex:1;min-width:0;}
    .profile-info h2{font-size:22px;font-weight:800;color:#fff;margin:0 0 4px;text-shadow:0 2px 8px rgba(0,0,0,.2);}
    .profile-info .uid{font-size:12px;color:rgba(255,255,255,.6);margin-bottom:10px;font-family:monospace;letter-spacing:1px;}
    .profile-pills{display:flex;flex-wrap:wrap;gap:8px;}
    .ppill{display:inline-flex;align-items:center;gap:5px;background:rgba(255,255,255,.15);color:rgba(255,255,255,.92);padding:4px 12px;border-radius:99px;font-size:11px;font-weight:600;border:1px solid rgba(255,255,255,.2);backdrop-filter:blur(4px);}
    .ppill i{font-size:10px;opacity:.8;}
    .profile-stats{display:flex;gap:20px;flex-shrink:0;}
    .pstat{text-align:center;background:rgba(255,255,255,.1);border:1px solid rgba(255,255,255,.15);border-radius:12px;padding:12px 20px;min-width:90px;}
    .pstat strong{display:block;font-size:24px;font-weight:800;color:#fff;line-height:1;}
    .pstat span{font-size:10px;color:rgba(255,255,255,.6);font-weight:600;text-transform:uppercase;letter-spacing:.5px;}

    /* ── Live banner ── */
    .live-banner{background:linear-gradient(135deg,#ef4444,#dc2626);border-radius:14px;padding:14px 20px;margin-bottom:20px;display:flex;align-items:center;gap:12px;min-height:54px;}
    .live-dot{width:9px;height:9px;border-radius:50%;background:#fff;animation:blink 1.4s infinite;flex-shrink:0;}
    @keyframes blink{0%,100%{opacity:1;}50%{opacity:.3;}}

    /* ── Grid ── */
    .sd-grid{display:grid;grid-template-columns:1fr 1fr;gap:20px;}
    .sd-card{background:#fff;border-radius:16px;border:1px solid #e2e8f0;overflow:hidden;box-shadow:0 1px 4px rgba(0,0,0,.04);}
    .sd-card-hdr{padding:14px 18px;border-bottom:1px solid #f1f5f9;display:flex;align-items:center;justify-content:space-between;}
    .sd-card-hdr h4{font-size:13px;font-weight:700;color:#0f172a;margin:0;display:flex;align-items:center;gap:7px;}
    .sd-card-hdr a{font-size:11px;color:#1792bb;font-weight:600;text-decoration:none;}
    .sd-card-hdr a:hover{text-decoration:underline;}

    /* ── Todo items ── */
    .todo-row{display:flex;align-items:center;gap:12px;padding:11px 18px;border-bottom:1px solid #f8fafc;transition:background .15s;}
    .todo-row:last-child{border-bottom:none;}
    .todo-row:hover{background:#f8fafc;}
    .todo-ico{width:32px;height:32px;border-radius:8px;flex-shrink:0;display:flex;align-items:center;justify-content:center;}
    .todo-ico i{font-size:13px;color:#fff;}
    .todo-body{flex:1;min-width:0;}
    .todo-body strong{display:block;font-size:13px;font-weight:600;color:#0f172a;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
    .todo-body span{font-size:11px;color:#94a3b8;}
    .todo-due{font-size:11px;font-weight:700;white-space:nowrap;padding:3px 8px;border-radius:6px;}
    .due-soon{background:#fef2f2;color:#ef4444;}
    .due-ok{background:#f1f5f9;color:#64748b;}
    .empty-msg{text-align:center;padding:28px 16px;color:#94a3b8;font-size:13px;}
    .empty-msg i{display:block;font-size:24px;margin-bottom:8px;opacity:.4;}

    /* ── Grade row ── */
    .grade-row{display:flex;align-items:center;gap:12px;padding:11px 18px;border-bottom:1px solid #f8fafc;}
    .grade-row:last-child{border-bottom:none;}
    .grade-pct{font-size:13px;font-weight:800;white-space:nowrap;min-width:52px;text-align:right;}
    .grade-bar-wrap{flex:1;background:#f1f5f9;border-radius:99px;height:5px;overflow:hidden;}
    .grade-bar{height:100%;border-radius:99px;transition:width .4s;}

    /* ── AI Study Assistant ── */
    .ai-assistant-card {
      background: #fff;
      border: 1px solid #e2e8f0;
      border-radius: 16px;
      padding: 24px;
      margin-bottom: 24px;
      box-shadow: 0 4px 20px rgba(0,0,0,.03);
      position: relative;
      overflow: hidden;
    }
    .ai-assistant-card::before {
      content: '';
      position: absolute;
      top: 0; left: 0; right: 0; height: 4px;
      background: linear-gradient(90deg, #1792bb, #0f5f80);
    }
    .ai-hdr {
      display: flex;
      align-items: center;
      justify-content: space-between;
      margin-bottom: 18px;
      flex-wrap: wrap;
      gap: 12px;
    }
    .ai-title {
      font-size: 15px;
      font-weight: 800;
      color: #0f172a;
      display: flex;
      align-items: center;
      gap: 9px;
    }
    .ai-title i {
      color: #f59e0b;
      font-size: 16px;
    }
    @keyframes pulse {
      0%, 100% { transform: scale(1); }
      50% { transform: scale(1.1); }
    }
    .ai-badge {
      display: inline-flex;
      align-items: center;
      gap: 6px;
      padding: 5px 12px;
      border-radius: 99px;
      font-size: 11px;
      font-weight: 700;
      text-transform: uppercase;
      letter-spacing: .5px;
    }
    .ai-struggle-box {
      background: #f8fafc;
      border: 1px solid #e2e8f0;
      border-radius: 12px;
      padding: 16px;
      margin-bottom: 20px;
    }
    .ai-struggle-title {
      font-size: 12px;
      font-weight: 700;
      color: #64748b;
      text-transform: uppercase;
      letter-spacing: .8px;
      margin-bottom: 6px;
    }
    .ai-struggle-val {
      font-size: 14px;
      font-weight: 800;
      color: #ef4444;
      display: flex;
      align-items: center;
      gap: 8px;
    }
    .ai-struggle-desc {
      font-size: 12px;
      color: #64748b;
      margin-top: 4px;
    }
    .ai-recs-title {
      font-size: 13px;
      font-weight: 700;
      color: #0f172a;
      margin-bottom: 12px;
      display: flex;
      align-items: center;
      gap: 6px;
    }
    .ai-rec-item {
      display: flex;
      gap: 14px;
      padding: 14px;
      border-radius: 10px;
      background: #f8fafc;
      border-left: 4px solid #cbd5e1;
      margin-bottom: 10px;
      transition: transform .2s, box-shadow .2s;
    }
    .ai-rec-item:last-child {
      margin-bottom: 0;
    }
    .ai-rec-item:hover {
      transform: translateY(-1px);
      box-shadow: 0 4px 12px rgba(0,0,0,.04);
    }
    .ai-rec-item.danger { border-left-color: #ef4444; }
    .ai-rec-item.warning { border-left-color: #f59e0b; }
    .ai-rec-item.info { border-left-color: #3b82f6; }
    .ai-rec-item.success { border-left-color: #10b981; }
    
    .ai-rec-ico {
      width: 32px;
      height: 32px;
      border-radius: 8px;
      display: flex;
      align-items: center;
      justify-content: center;
      flex-shrink: 0;
    }
    .ai-rec-ico i { font-size: 13px; color: #fff; }
    .ai-rec-ico.danger { background: linear-gradient(135deg, #ef4444, #dc2626); }
    .ai-rec-ico.warning { background: linear-gradient(135deg, #f59e0b, #d97706); }
    .ai-rec-ico.info { background: linear-gradient(135deg, #3b82f6, #1d4ed8); }
    .ai-rec-ico.success { background: linear-gradient(135deg, #10b981, #059669); }
    .btn-past-plans {
      border-radius: 8px;
      font-weight: 700;
      font-size: 12px;
      padding: 6px 14px;
      background: #ffffff;
      color: #4f46e5;
      border: 1.5px solid #c7d2fe;
      box-shadow: 0 1px 4px rgba(99,102,241,0.12);
      display: inline-flex;
      align-items: center;
      gap: 6px;
      cursor: pointer;
      transition: all 0.2s;
    }
    .btn-past-plans:hover {
      background: #f5f3ff !important;
      border-color: #818cf8 !important;
      color: #3730a3 !important;
      transform: translateY(-1px);
      box-shadow: 0 4px 10px rgba(99,102,241,0.2) !important;
    }
    
    .ai-rec-body { flex: 1; }
    .ai-rec-body strong { display: block; font-size: 13px; font-weight: 700; color: #0f172a; margin-bottom: 2px; }
    .ai-rec-body p { font-size: 12px; color: #475569; margin: 0; line-height: 1.5; }
 
    footer.sd-footer{text-align:center;padding:14px;font-size:11px;color:#94a3b8;border-top:1px solid #e2e8f0;background:#fff;}
 
    @media(max-width:960px){.sd-grid{grid-template-columns:1fr;}}
    @media(max-width:768px){
      .profile-hero-inner{padding:20px; flex-direction:column; text-align:center; align-items:center;}
      .profile-pills{justify-content:center;}
      .profile-stats{width:100%; justify-content:center; gap:10px;}
      .pstat{flex:1; min-width:70px; padding:10px 10px;}
      .sd-content{padding:16px 14px 32px;}
    }
    @media(max-width:600px){.hide-mobile{display:none !important;}}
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
      <li class="active"><a href="dashboard"><i class="fa fa-th-large"></i> Dashboard</a></li>
      <li><a href="classes"><i class="fa fa-book"></i> My Classes</a></li>
      <li><a href="meeting_room"><i class="fa fa-video-camera"></i> Meeting Room</a></li>
      <li><a href="quizzes"><i class="fa fa-question-circle"></i> My Quizzes</a></li>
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
  <!-- Pinned Profile Hero Header (Excluded from scroll down & up) -->
  <div class="sd-hero-pinned">
    <button class="cl-hamburger mobile-only-toggle" onclick="openSidebar()" aria-label="Menu"><i class="fa fa-bars"></i></button>
    <?php
      $yrVal = intval($user['year_level'] ?? 0);
      $yrLabel = $yrVal == 1 ? '1st Year' : ($yrVal == 2 ? '2nd Year' : ($yrVal == 3 ? '3rd Year' : ($yrVal == 4 ? '4th Year' : ($yrVal > 0 ? $yrVal.'th Year' : ''))));
      $courseStanding = trim(($user['program_code'] ?? '').($yrLabel ? ' • '.$yrLabel : '').($user['section'] ? ' (Sec '.$user['section'].')' : ''));
    ?>
    <div class="profile-hero" style="margin-bottom:0;">
      <div class="profile-hero-dots"></div>
      <div class="profile-hero-inner">
        <div class="profile-av"><?php echo $initials; ?></div>
        <div class="profile-info">
          <h2><?php echo htmlspecialchars($fullName); ?></h2>
          <div class="profile-pills">
            <?php if(!empty($courseStanding)): ?>
            <span class="ppill" style="background:rgba(56,189,248,0.25); border-color:rgba(56,189,248,0.4); color:#ffffff; font-weight:700;">
              <i class="fa fa-graduation-cap"></i> <?php echo htmlspecialchars($courseStanding); ?>
            </span>
            <?php endif; ?>
            <?php if($user['program_description']): ?>
            <span class="ppill" title="Program Description"><i class="fa fa-university"></i> <?php echo htmlspecialchars($user['program_description']); ?></span>
            <?php endif; ?>
            <?php if($user['gender']): ?>
            <span class="ppill"><i class="fa fa-user"></i> <?php echo htmlspecialchars($user['gender']); ?></span>
            <?php endif; ?>
            <span class="ppill"><i class="fa fa-circle" style="color:#4ade80;font-size:7px;"></i> <?php echo $isGraduated?'Graduate':'Enrolled'; ?></span>
          </div>
        </div>
        <div class="profile-stats">
          <div class="pstat">
            <strong><?php echo $classCount; ?></strong>
            <span>Classes</span>
          </div>
          <div class="pstat">
            <strong><?php echo $pendingAssign->num_rows; ?></strong>
            <span>Tasks</span>
          </div>
          <div class="pstat">
            <strong><?php echo $pendingQuiz->num_rows; ?></strong>
            <span>Quizzes</span>
          </div>
        </div>
      </div>
    </div>
  </div>

  <div class="sd-content" id="sdContentScroll">

    <?php if($isGraduated): ?>
    <div style="background:linear-gradient(135deg,#f59e0b,#d97706);border-radius:14px;padding:14px 20px;margin-bottom:20px;display:flex;align-items:center;gap:12px;">
      <i class="fa fa-graduation-cap" style="font-size:22px;color:#fff;flex-shrink:0;"></i>
      <div>
        <div style="font-size:14px;font-weight:700;color:#fff;">Congratulations, Graduate!</div>
        <div style="font-size:12px;color:rgba(255,255,255,.85);">Graduated<?php echo $graduatedAt?' on '.date('F d, Y',strtotime($graduatedAt)):''; ?>. You can still view your class materials.</div>
      </div>
    </div>
    <?php endif; ?>

    <div id="liveBannerContainer">
    <?php if($liveSessions->num_rows > 0): ?>
    <?php while($ls = $liveSessions->fetch_assoc()): ?>
    <div class="live-banner">
      <div class="live-dot"></div>
      <div style="flex:1;">
        <div style="font-size:13px;font-weight:700;color:#fff;">🔴 Live Class Now</div>
        <div style="font-size:12px;color:rgba(255,255,255,.85);"><?php echo htmlspecialchars($ls['title']?:'Live Class'); ?> &mdash; <?php echo htmlspecialchars($ls['class_name']); ?></div>
      </div>
      <a href="live_class?id=<?php echo $ls['class_id']; ?>" style="background:rgba(255,255,255,.2);color:#fff;padding:7px 16px;border-radius:8px;font-size:12px;font-weight:700;text-decoration:none;border:1px solid rgba(255,255,255,.3);">
        <i class="fa fa-sign-in"></i> Join Now
      </a>
    </div>
    <?php endwhile; ?>
    <?php endif; ?>
    </div>

    <!-- ── Live & Upcoming Online Classes Notification Card ── -->
    <?php if(!empty($liveSessionsList) || !empty($upcomingLiveList)): ?>
    <div style="background:#ffffff;border:1.5px solid #e2e8f0;border-radius:16px;padding:16px 20px;margin-bottom:24px;box-shadow:0 4px 16px rgba(0,0,0,0.03);">
      <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:12px;">
        <h4 style="font-size:14px;font-weight:800;color:#0f172a;margin:0;display:flex;align-items:center;gap:8px;">
          <i class="fa fa-video-camera" style="color:#ef4444;"></i> Online Class Sessions
        </h4>
        <span style="font-size:11px;font-weight:700;color:#64748b;">Live &amp; Scheduled Meetings</span>
      </div>

      <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(280px, 1fr));gap:10px;">
        <?php foreach($liveSessionsList as $ls): ?>
        <div style="background:linear-gradient(135deg,#fef2f2,#fee2e2);border:1.5px solid #fca5a5;border-radius:12px;padding:12px 16px;display:flex;align-items:center;justify-content:space-between;gap:12px;box-shadow:0 2px 8px rgba(239,68,68,0.15);">
          <div>
            <div style="display:flex;align-items:center;gap:6px;margin-bottom:3px;">
              <span style="display:inline-block;width:8px;height:8px;border-radius:50%;background:#ef4444;box-shadow:0 0 0 0 rgba(239,68,68,0.7);animation:live-pulse 1.5s infinite;"></span>
              <strong style="color:#991b1b;font-size:12px;text-transform:uppercase;letter-spacing:.5px;">LIVE NOW</strong>
            </div>
            <div style="font-weight:800;font-size:13.5px;color:#0f172a;"><?php echo htmlspecialchars($ls['title'] ?: 'Live Class'); ?></div>
            <div style="font-size:11.5px;color:#64748b;margin-top:2px;"><i class="fa fa-book"></i> <?php echo htmlspecialchars($ls['class_name']); ?></div>
          </div>
          <a href="live_class?id=<?php echo $ls['class_id']; ?>" style="background:linear-gradient(135deg,#dc2626,#ef4444);color:#fff;padding:8px 14px;border-radius:8px;font-size:12px;font-weight:800;text-decoration:none;box-shadow:0 3px 10px rgba(239,68,68,0.3);white-space:nowrap;display:inline-flex;align-items:center;gap:5px;">
            <i class="fa fa-sign-in"></i> Join Live
          </a>
        </div>
        <?php endforeach; ?>

        <?php foreach($upcomingLiveList as $us): ?>
        <div style="background:#f0f9ff;border:1.5px solid #bae6fd;border-radius:12px;padding:12px 16px;display:flex;align-items:center;justify-content:space-between;gap:12px;">
          <div>
            <div style="display:flex;align-items:center;gap:6px;margin-bottom:3px;">
              <span style="background:#0284c7;color:#fff;font-size:9.5px;font-weight:800;padding:1px 6px;border-radius:4px;text-transform:uppercase;">Upcoming</span>
              <span style="font-size:11px;color:#0369a1;font-weight:700;"><i class="fa fa-calendar"></i> <?php echo date('M d, g:i A', strtotime($us['scheduled_at'])); ?></span>
            </div>
            <div style="font-weight:800;font-size:13.5px;color:#0f172a;"><?php echo htmlspecialchars($us['title'] ?: 'Live Class'); ?></div>
            <div style="font-size:11.5px;color:#64748b;margin-top:2px;"><i class="fa fa-book"></i> <?php echo htmlspecialchars($us['class_name']); ?></div>
          </div>
          <a href="class_view?id=<?php echo $us['class_id']; ?>&tab=online" style="background:#0284c7;color:#fff;padding:7px 12px;border-radius:8px;font-size:11.5px;font-weight:700;text-decoration:none;white-space:nowrap;display:inline-flex;align-items:center;gap:5px;">
            <i class="fa fa-calendar-check-o"></i> View
          </a>
        </div>
        <?php endforeach; ?>
      </div>
    </div>
    <?php endif; ?>
    <?php
    // Pre-fetch ALL teacher-uploaded modules this student can access, keyed by class_id
    // Ensures Phase 1 ALWAYS shows a specific module, never a generic button
    $studentModulesCache = [];
    $smRes = $conn->query("
        SELECT cm.id, cm.title, cm.original_name, cm.topic, cm.class_id
        FROM class_modules cm
        JOIN class_members mem ON mem.class_id = cm.class_id AND mem.user_code = '$uc'
        ORDER BY cm.class_id, cm.uploaded_at DESC
    ");
    if ($smRes) {
        while ($smRow = $smRes->fetch_assoc()) {
            $cId = intval($smRow['class_id']);
            if (!isset($studentModulesCache[$cId])) $studentModulesCache[$cId] = [];
            $studentModulesCache[$cId][] = [
                'id'   => intval($smRow['id']),
                'title'=> $smRow['title'],
                'topic'=> $smRow['topic'] ?? '',
            ];
        }
    }

    // Resolve the best module from ONLY the same class as the quiz/assignment.
    // NEVER returns a module from a different class — that would mislead the student.
    function cenlearn_card_resolve_module($classId, $topic, $quizTitle, &$cache) {
        $cid = intval($classId);
        $mods = $cache[$cid] ?? [];
        if (empty($mods)) return null; // No module in this class — return null, don't cross classes
        if (count($mods) === 1) return $mods[0]; // Only one module — return it directly
        $key = strtolower(trim($topic . ' ' . $quizTitle));
        $best = $mods[0]; $bestScore = 0;
        foreach ($mods as $mod) {
            $s = 0;
            $mt = strtolower($mod['topic'] ?? '');
            $ml = strtolower($mod['title'] ?? '');
            if ($mt && strpos($key, $mt) !== false) $s += 10;
            if ($ml && strpos($key, $ml) !== false) $s += 8;
            foreach (preg_split('/[\s,\.\-_]+/', $mt . ' ' . $ml) as $w) {
                if (strlen($w) >= 4 && strpos($key, $w) !== false) $s += 2;
            }
            if ($s > $bestScore) { $bestScore = $s; $best = $mod; }
        }
        return $best;
    }

    if(!empty($enrolledClassesPlans)):
    ?>
    <div class="ai-assistant-card" style="margin-bottom:24px;border-top:4px solid #6366f1;">
      <!-- ── STUDY PLAN & LEARNING RECOMMENDATIONS ── -->
      <div style="margin-bottom:8px;">
        <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;margin-bottom:14px;">
          <div>
            <div style="font-size:16.5px;font-weight:800;color:#0f172a;display:flex;align-items:center;gap:8px;">
              <i class="fa fa-th-large" style="color:#6366f1;"></i> STUDY PLAN &amp; LEARNING RECOMMENDATIONS
            </div>
            <div style="font-size:12px;color:#64748b;margin-top:2px;">
              Study plans use missed-quiz evidence for what to review. The schedule (hours, days, and step intensity) comes from the study-plan model when it is online.
            </div>
          </div>
        </div>

        <!-- Overall Machine Learning Contribution Indicator Banner -->
        <?php
          $overallMlPct = isset($multiSummary['overall_ml_contribution_pct']) ? floatval($multiSummary['overall_ml_contribution_pct']) : ($studyPlanApiOnline ? 50.0 : 0.0);
          $mlAssistedCount = intval($multiSummary['ml_assisted_count'] ?? 0);
          $overallConf = isset($multiSummary['overall_model_confidence']) && $multiSummary['overall_model_confidence'] !== null ? floatval($multiSummary['overall_model_confidence']) : null;
          $totalTopics = intval($multiSummary['total_topics_analyzed'] ?? 0);
        ?>
        <div style="background:#ffffff;border:1px solid #bbf7d0;border-left:5px solid #10b981;border-radius:12px;padding:14px 18px;margin-bottom:16px;box-shadow:0 2px 8px rgba(16,185,129,0.06);">
          <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;margin-bottom:8px;">
            <div style="display:flex;align-items:center;gap:10px;">
              <div style="width:36px;height:36px;border-radius:8px;background:#dcfce7;color:#166534;display:flex;align-items:center;justify-content:center;font-size:16px;flex-shrink:0;">
                <i class="fa fa-cogs"></i>
              </div>
              <div>
                <div style="font-size:10.5px;font-weight:800;color:#15803d;letter-spacing:0.8px;text-transform:uppercase;">Recommendation Intelligence Attribution</div>
                <div style="font-size:14px;font-weight:800;color:#0f172a;margin-top:1px;">
                  Machine Learning Contribution: <span style="color:#059669;"><?php echo $overallMlPct; ?>%</span>
                </div>
              </div>
            </div>
            <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
              <?php if($studyPlanApiOnline && $overallMlPct > 0): ?>
                <span style="background:#ecfdf5;color:#065f46;border:1px solid #a7f3d0;padding:3px 10px;border-radius:99px;font-size:11px;font-weight:700;">
                  ML-Assisted Recommendations (<?php echo $mlAssistedCount; ?>/<?php echo max(1, $totalTopics); ?> Topics)
                </span>
                <?php if($overallConf !== null): ?>
                <span style="background:#eff6ff;color:#1e40af;border:1px solid #bfdbfe;padding:3px 10px;border-radius:99px;font-size:11px;font-weight:700;">
                  Average Model Confidence: <?php echo $overallConf; ?>%
                </span>
                <?php endif; ?>
                <span style="background:#f8fafc;color:#475569;border:1px solid #e2e8f0;padding:3px 10px;border-radius:99px;font-size:11px;font-weight:700;">
                  Held-Out Accuracy Benchmark: 99.2%
                </span>
              <?php else: ?>
                <span style="background:#f1f5f9;color:#475569;border:1px solid #cbd5e1;padding:3px 10px;border-radius:99px;font-size:11px;font-weight:700;">
                  Rule-Based Diagnostic Fallback (0% ML)
                </span>
              <?php endif; ?>
            </div>
          </div>

          <!-- Green Progress Bar for Overall ML Contribution -->
          <div style="margin-top:6px;">
            <div style="width:100%;height:8px;background:#e2e8f0;border-radius:99px;overflow:hidden;">
              <div style="width:<?php echo min(100, $overallMlPct); ?>%;height:100%;background:linear-gradient(90deg, #10b981 0%, #059669 100%);border-radius:99px;"></div>
            </div>
          </div>
          <div style="display:flex;justify-content:space-between;align-items:center;margin-top:6px;font-size:11.5px;color:#64748b;flex-wrap:wrap;gap:8px;">
            <span>
              <strong>Contribution Breakdown:</strong> 50% Machine Learning (supervised learning-need categorization &amp; adaptive schedule regression) + 50% Authentic LMS evidence (quiz deficit analysis &amp; curriculum alignment).
            </span>
            <span style="font-weight:600;color:#047857;">Overall Attribution: <?php echo $overallMlPct; ?>%</span>
          </div>
        </div>

        <div style="display:flex;flex-direction:column;gap:16px;">
          <?php foreach($enrolledClassesPlans as $cls):
            $cStatus = $cls['status'] ?? 'ON_TRACK';
            $isAttention = ($cStatus === 'NEEDS_ATTENTION');
            $cBorderClr = $isAttention ? '#fca5a5' : '#e2e8f0';
            $cHeaderBg = $isAttention ? '#fff8f8' : '#f8fafc';
            $topics = $cls['topics'] ?? [];
            $cMlPct = isset($cls['ml_contribution_pct']) ? floatval($cls['ml_contribution_pct']) : ($studyPlanApiOnline ? 50.0 : 0.0);
            $cMlUsed = !empty($cls['ml_used']);
          ?>
          <div class="cenlearn-class-plan-card" style="border:1.5px solid <?php echo $cBorderClr; ?>;border-radius:14px;background:#ffffff;overflow:hidden;box-shadow:0 3px 10px rgba(0,0,0,0.03);">
            <!-- Class Header Banner -->
            <div style="padding:14px 18px;background:<?php echo $cHeaderBg; ?>;border-bottom:1px solid #e2e8f0;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;">
              <div>
                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                  <span style="font-size:10.5px;font-weight:800;background:#4f46e5;color:#fff;padding:2px 8px;border-radius:4px;letter-spacing:0.5px;">
                    <?php echo htmlspecialchars($cls['subject'] ?: 'COURSE'); ?>
                  </span>
                  <h4 style="margin:0;font-size:16px;font-weight:800;color:#0f172a;">
                    <?php echo htmlspecialchars($cls['class_name']); ?>
                  </h4>
                  <?php if(!empty($cls['section'])): ?>
                    <span style="font-size:11.5px;color:#64748b;font-weight:600;">Sec: <?php echo htmlspecialchars($cls['section']); ?></span>
                  <?php endif; ?>
                </div>
                <?php if(!empty($cls['teacher_name'])): ?>
                <div style="font-size:11.5px;color:#64748b;margin-top:3px;">
                  <i class="fa fa-user-circle" style="color:#94a3b8;"></i> Instructor: <?php echo htmlspecialchars($cls['teacher_name']); ?>
                </div>
                <?php endif; ?>
              </div>

              <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
                <span style="font-size:12px;color:#475569;font-weight:700;">
                  Average Topic Mastery: <strong><?php echo $cls['average_mastery'] === null ? '—' : $cls['average_mastery'] . '%'; ?></strong>
                </span>
                
                <!-- Class-Level Machine Learning Contribution Indicator with Green Progress Bar -->
                <?php if($cMlUsed && $cMlPct > 0): ?>
                <div style="display:flex;align-items:center;gap:6px;background:#f0fdf4;border:1px solid #bbf7d0;padding:3px 10px;border-radius:99px;" title="ML Contribution to this class's study plan">
                  <span style="font-size:11px;font-weight:700;color:#166534;">
                    ML Contribution: <strong><?php echo $cMlPct; ?>%</strong>
                  </span>
                  <div style="width:48px;height:6px;background:#dcfce7;border-radius:99px;overflow:hidden;">
                    <div style="width:<?php echo min(100, $cMlPct); ?>%;height:100%;background:#10b981;border-radius:99px;"></div>
                  </div>
                </div>
                <?php elseif(!empty($topics)): ?>
                <span style="background:#f1f5f9;color:#475569;border:1px solid #cbd5e1;padding:3px 10px;border-radius:99px;font-size:11px;font-weight:700;">
                  Rule-Based Diagnostic Fallback (0% ML)
                </span>
                <?php else: ?>
                <span style="background:#f8fafc;color:#64748b;border:1px solid #e2e8f0;padding:3px 10px;border-radius:99px;font-size:11px;font-weight:700;">
                  <i class="fa fa-check-circle" style="color:#10b981;"></i> Mastery On Track
                </span>
                <?php endif; ?>

                <?php if($isAttention): ?>
                  <span style="background:#fee2e2;color:#991b1b;border:1px solid #fecaca;padding:3px 10px;border-radius:99px;font-size:11px;font-weight:800;">
                    <i class="fa fa-exclamation-circle"></i> Needs Attention (<?php echo intval($cls['high_priority_count'] ?? 1); ?> High Priority)
                  </span>
                <?php else: ?>
                  <span style="background:#dcfce7;color:#166534;border:1px solid #bbf7d0;padding:3px 10px;border-radius:99px;font-size:11px;font-weight:800;">
                    <i class="fa fa-check-circle"></i> On Track
                  </span>
                <?php endif; ?>
              </div>
            </div>

            <!-- Class Topics List -->
            <div style="padding:14px 18px;display:flex;flex-direction:column;gap:10px;">
              <?php if(empty($topics)): ?>
                <div style="padding:16px;text-align:center;color:#64748b;font-size:12.5px;background:#f8fafc;border-radius:8px;">
                  <?php if(($cls['quiz_state'] ?? '') === 'mastered'): ?>
                    Quizzes in this class are at or above 75%. No retake plan is needed right now.
                  <?php elseif(($cls['quiz_state'] ?? '') === 'no_attempt'): ?>
                    Take a quiz in this class to receive a study plan based on the questions you miss.
                  <?php else: ?>
                    No low quiz score is waiting for a study plan in this class.
                  <?php endif; ?>
                </div>
              <?php else: ?>
                <?php foreach($topics as $tItem):
                  $tPri = strtoupper($tItem['priority'] ?? 'MEDIUM');
                  $tNeed = strtoupper($tItem['learning_need'] ?? 'REINFORCEMENT');
                  $tMastery = floatval($tItem['current_mastery'] ?? $tItem['topic_mastery'] ?? 70.0);
                  $tTarget = floatval($tItem['target_score'] ?? 80.0);
                  $tPriClr = $tPri === 'HIGH' ? '#dc2626' : ($tPri === 'MEDIUM' ? '#d97706' : '#16a34a');
                  $tPriBg  = $tPri === 'HIGH' ? '#fff8f8' : ($tPri === 'MEDIUM' ? '#fffdf5' : '#f0fdf4');
                  $tPriBorder = $tPri === 'HIGH' ? '#fecaca' : ($tPri === 'MEDIUM' ? '#fde68a' : '#bbf7d0');
                  $tPriDot = $tPri === 'HIGH' ? '🔴' : ($tPri === 'MEDIUM' ? '🟡' : '🟢');

                  $tNeedClr = $tNeed === 'REMEDIATION' ? '#991b1b' : ($tNeed === 'REINFORCEMENT' ? '#1e40af' : '#065f46');
                  $tNeedBg  = $tNeed === 'REMEDIATION' ? '#fee2e2' : ($tNeed === 'REINFORCEMENT' ? '#dbeafe' : '#d1fae5');
                  $tTrend = $tItem['score_trend'] ?? 'UNAVAILABLE';
                  $tSource = strtolower((string)($tItem['schedule_source'] ?? ''));
                  if ($tSource === '') {
                    $tVer = strtolower((string)($tItem['model_version'] ?? ''));
                    $tSource = ($tVer !== '' && $tVer !== 'quiz-diagnosis') ? 'ml' : 'rule-based';
                  }
                  $isMlSchedule = ($tSource === 'ml');
                  $tMlUsed = !empty($tItem['ml_used']);
                  $tMlPct = isset($tItem['ml_contribution_pct']) ? floatval($tItem['ml_contribution_pct']) : ($tMlUsed ? 50.0 : 0.0);
                  $tReason = !empty($tItem['reason']) ? $tItem['reason'] : ($tItem['why_low'] ?? 'Based on recent quiz assessment performance.');
                ?>
                <div style="border:1px solid <?php echo $tPriBorder; ?>;border-radius:10px;padding:12px 16px;background:<?php echo $tPriBg; ?>;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;transition:box-shadow 0.2s;">
                  <div style="flex:1;min-width:240px;">
                    <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                      <span style="font-size:13px;"><?php echo $tPriDot; ?></span>
                      <strong style="font-size:14px;color:#0f172a;"><?php echo htmlspecialchars($tItem['topic']); ?></strong>
                      <span style="background:<?php echo $tNeedBg; ?>;color:<?php echo $tNeedClr; ?>;padding:2px 8px;border-radius:99px;font-size:10.5px;font-weight:800;">
                        <?php echo $tNeed; ?>
                      </span>
                      <span style="background:#fff;color:<?php echo $tPriClr; ?>;border:1px solid <?php echo $tPriBorder; ?>;padding:2px 8px;border-radius:99px;font-size:10.5px;font-weight:800;">
                        Priority: <?php echo $tPri; ?>
                      </span>

                      <!-- Topic-Level Machine Learning Contribution Indicator with Green Progress Bar -->
                      <?php if($tMlUsed && $tMlPct > 0): ?>
                      <div style="display:inline-flex;align-items:center;gap:6px;background:#f0fdf4;border:1px solid #bbf7d0;padding:2px 8px;border-radius:99px;" title="Proportion of this recommendation decided by ML">
                        <span style="font-size:10.5px;font-weight:700;color:#166534;">ML Contribution: <strong><?php echo $tMlPct; ?>%</strong></span>
                        <div style="width:38px;height:5px;background:#dcfce7;border-radius:99px;overflow:hidden;">
                          <div style="width:<?php echo min(100, $tMlPct); ?>%;height:100%;background:#10b981;border-radius:99px;"></div>
                        </div>
                      </div>
                      <?php else: ?>
                      <span style="background:#f1f5f9;color:#475569;border:1px solid #cbd5e1;padding:2px 8px;border-radius:99px;font-size:10.5px;font-weight:700;">
                        Rule-Based (0% ML)
                      </span>
                      <?php endif; ?>

                      <?php if($tTrend !== 'UNAVAILABLE'): ?>
                      <span style="font-size:11px;color:#475569;font-weight:700;">
                        Trend: <strong><?php echo $tTrend; ?></strong>
                      </span>
                      <?php endif; ?>
                    </div>

                    <!-- Topic Recommendation Reason (Authentic student assessment evidence) -->
                    <div style="margin-top:6px;font-size:12px;color:#334155;line-height:1.45;background:rgba(255,255,255,0.7);padding:6px 10px;border-radius:6px;border-left:3px solid <?php echo $tPriClr; ?>;">
                      <strong>Recommendation Reason:</strong> <?php echo htmlspecialchars($tReason); ?>
                    </div>

                    <div style="margin-top:6px;display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
                      <div style="width:130px;height:7px;background:#e2e8f0;border-radius:99px;overflow:hidden;">
                        <div style="width:<?php echo min(100, $tMastery); ?>%;height:100%;background:<?php echo $tPriClr; ?>;"></div>
                      </div>
                      <span style="font-size:12.5px;font-weight:800;color:#0f172a;">
                        <?php echo $tMastery; ?>% Mastery
                      </span>
                      <span style="font-size:11.5px;color:#64748b;">
                        (Target: <?php echo $tTarget; ?>%)
                      </span>
                      <span style="font-size:11.5px;color:#64748b;">
                        &bull; <?php echo $tItem['recommended_hours']; ?> hrs/day, <?php echo $tItem['recommended_days']; ?> days
                      </span>
                    </div>
                  </div>

                  <div style="display:flex;align-items:center;gap:10px;">
                    <?php if(!empty($tItem['model_confidence'])): ?>
                    <span style="font-size:11px;color:#065f46;background:#ecfdf5;border:1px solid #a7f3d0;padding:3px 8px;border-radius:6px;font-weight:700;" title="Supervised ML Model Confidence (predict_proba)">
                      <i class="fa fa-pie-chart" style="color:#059669;"></i> Confidence: <?php echo $tItem['model_confidence']; ?>%
                    </span>
                    <?php endif; ?>
                    <button type="button" 
                            onclick="openClassTopicStudyPlan(<?php echo (int)$cls['class_id']; ?>, '<?php echo addslashes($tItem['topic']); ?>', <?php echo (int)($tItem['quiz_id'] ?? 0); ?>)" 
                            style="background:#4f46e5;color:#fff;border:none;border-radius:8px;font-size:12px;font-weight:700;padding:7px 16px;cursor:pointer;display:inline-flex;align-items:center;gap:6px;box-shadow:0 2px 6px rgba(79,70,229,0.25);transition:background 0.2s;">
                      <i class="fa fa-graduation-cap"></i> View Study Plan
                    </button>
                  </div>
                </div>
                <?php endforeach; ?>
              <?php endif; ?>
            </div>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>
    <?php endif; ?>






    <!-- Quiz & Assignment Dashboard Overview Hub -->
    <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(210px, 1fr));gap:14px;margin-bottom:24px;">
      <div style="background:#fff;border:1px solid #e2e8f0;border-radius:14px;padding:16px 18px;display:flex;align-items:center;justify-content:space-between;box-shadow:0 2px 10px rgba(0,0,0,.02);">
        <div>
          <div style="font-size:11px;font-weight:700;color:#8b5cf6;text-transform:uppercase;letter-spacing:.6px;margin-bottom:4px;"><i class="fa fa-question-circle"></i> Open Quizzes</div>
          <div style="font-size:24px;font-weight:800;color:#0f172a;"><?php echo $pendingQuiz->num_rows; ?> <span style="font-size:13px;color:#94a3b8;font-weight:500;">/ <?php echo $totalQuizzesCount; ?> Available</span></div>
        </div>
        <a href="quizzes" style="width:38px;height:38px;border-radius:10px;background:linear-gradient(135deg,#8b5cf6,#6d28d9);display:flex;align-items:center;justify-content:center;color:#fff;text-decoration:none;box-shadow:0 3px 10px rgba(139,92,246,.3);" title="Go to My Quizzes">
          <i class="fa fa-play" style="font-size:12px;"></i>
        </a>
      </div>

      <div style="background:#fff;border:1px solid #e2e8f0;border-radius:14px;padding:16px 18px;display:flex;align-items:center;justify-content:space-between;box-shadow:0 2px 10px rgba(0,0,0,.02);">
        <div>
          <div style="font-size:11px;font-weight:700;color:#f59e0b;text-transform:uppercase;letter-spacing:.6px;margin-bottom:4px;"><i class="fa fa-pencil-square-o"></i> Pending Tasks</div>
          <div style="font-size:24px;font-weight:800;color:#0f172a;"><?php echo $pendingAssign->num_rows; ?> <span style="font-size:13px;color:#94a3b8;font-weight:500;">/ <?php echo $totalAssignCount; ?> Total</span></div>
        </div>
        <a href="classes" style="width:38px;height:38px;border-radius:10px;background:linear-gradient(135deg,#f59e0b,#d97706);display:flex;align-items:center;justify-content:center;color:#fff;text-decoration:none;box-shadow:0 3px 10px rgba(245,158,11,.3);" title="View Assignments">
          <i class="fa fa-pencil" style="font-size:12px;"></i>
        </a>
      </div>

      <div style="background:#fff;border:1px solid #e2e8f0;border-radius:14px;padding:16px 18px;display:flex;align-items:center;justify-content:space-between;box-shadow:0 2px 10px rgba(0,0,0,.02);">
        <div>
          <div style="font-size:11px;font-weight:700;color:#10b981;text-transform:uppercase;letter-spacing:.6px;margin-bottom:4px;"><i class="fa fa-check-circle"></i> Completed Quizzes</div>
          <div style="font-size:24px;font-weight:800;color:#166534;"><?php echo $completedQuizzesCount; ?></div>
        </div>
        <div style="width:38px;height:38px;border-radius:10px;background:#dcfce7;display:flex;align-items:center;justify-content:center;color:#166534;">
          <i class="fa fa-trophy" style="font-size:15px;"></i>
        </div>
      </div>

      <div style="background:#fff;border:1px solid #e2e8f0;border-radius:14px;padding:16px 18px;display:flex;align-items:center;justify-content:space-between;box-shadow:0 2px 10px rgba(0,0,0,.02);">
        <div>
          <div style="font-size:11px;font-weight:700;color:#0284c7;text-transform:uppercase;letter-spacing:.6px;margin-bottom:4px;"><i class="fa fa-folder-open"></i> Submitted Tasks</div>
          <div style="font-size:24px;font-weight:800;color:#0369a1;"><?php echo $completedAssignCount; ?></div>
        </div>
        <div style="width:38px;height:38px;border-radius:10px;background:#e0f2fe;display:flex;align-items:center;justify-content:center;color:#0284c7;">
          <i class="fa fa-file-text-o" style="font-size:14px;"></i>
        </div>
      </div>
    </div>

    <!-- Main grid -->
    <div class="sd-grid">

      <!-- Open Quizzes Card -->
      <div class="sd-card">
        <div class="sd-card-hdr">
          <h4><i class="fa fa-question-circle" style="color:#8b5cf6;"></i> Open Quizzes</h4>
          <a href="quizzes" style="color:#8b5cf6;font-weight:700;text-decoration:none;font-size:12px;">View All Quizzes &rarr;</a>
        </div>
        <?php if($pendingQuiz->num_rows === 0): ?>
        <div class="empty-msg"><i class="fa fa-check-circle"></i>No open quizzes right now!</div>
        <?php else: ?>
        <?php while($q = $pendingQuiz->fetch_assoc()):
          $soon = $q['due_date'] && strtotime($q['due_date']) < strtotime('+2 days');
        ?>
        <div class="todo-row" style="display:flex;align-items:center;justify-content:space-between;gap:12px;padding:12px 14px;border-bottom:1px solid #f1f5f9;">
          <div style="display:flex;align-items:center;gap:10px;flex:1;min-width:0;">
            <div class="todo-ico" style="background:linear-gradient(135deg,#8b5cf6,#6d28d9);"><i class="fa fa-question"></i></div>
            <div class="todo-body">
              <strong style="color:#0f172a;font-size:13px;"><?php echo htmlspecialchars($q['title']); ?></strong>
              <span style="font-size:11.5px;color:#64748b;"><?php echo htmlspecialchars($q['class_name']); ?><?php echo !empty($q['q_count'])?' &bull; '.$q['q_count'].' questions':''; ?><?php echo $q['time_limit']?' &bull; '.$q['time_limit'].' min':''; ?></span>
            </div>
          </div>
          <div style="display:flex;align-items:center;gap:8px;flex-shrink:0;">
            <?php 
              $isUpcoming = !empty($q['start_date']) && strtotime($q['start_date']) > time();
            ?>
            <?php if($isUpcoming): ?>
              <span class="todo-due" style="background:#eff6ff;color:#1d4ed8;border:1px solid #bfdbfe;font-weight:700;"><i class="fa fa-lock"></i> Opens <?php echo date('M d, g:i A', strtotime($q['start_date'])); ?></span>
              <a href="quizzes" class="btn-take-quiz-sm" style="padding:6px 12px;background:#64748b;color:#fff;border-radius:8px;font-size:11px;font-weight:700;text-decoration:none;display:inline-flex;align-items:center;gap:5px;">
                <i class="fa fa-clock-o"></i> Scheduled
              </a>
            <?php else: ?>
              <?php if($q['due_date']): ?>
              <span class="todo-due <?php echo $soon?'due-soon':'due-ok'; ?>"><?php echo date('M d',strtotime($q['due_date'])); ?></span>
              <?php endif; ?>
              <a href="quizzes?take=<?php echo $q['id']; ?>" class="btn-take-quiz-sm" style="padding:6px 12px;background:linear-gradient(135deg,#8b5cf6,#6d28d9);color:#fff;border-radius:8px;font-size:11px;font-weight:700;text-decoration:none;display:inline-flex;align-items:center;gap:5px;box-shadow:0 2px 8px rgba(139,92,246,.3);">
                <i class="fa fa-pencil"></i> Take Quiz
              </a>
            <?php endif; ?>
          </div>
        </div>
        <?php endwhile; ?>
        <?php endif; ?>
      </div>

      <!-- Pending Assignments Card -->
      <div class="sd-card">
        <div class="sd-card-hdr">
          <h4><i class="fa fa-pencil-square-o" style="color:#f59e0b;"></i> Pending Assignments</h4>
          <a href="classes" style="color:#f59e0b;font-weight:700;text-decoration:none;font-size:12px;">View All Classes &rarr;</a>
        </div>
        <?php if($pendingAssign->num_rows === 0): ?>
        <div class="empty-msg"><i class="fa fa-check-circle"></i>All assignments completed!</div>
        <?php else: ?>
        <?php while($a = $pendingAssign->fetch_assoc()):
          $soon = $a['due_date'] && strtotime($a['due_date']) < strtotime('+2 days');
        ?>
        <div class="todo-row" style="display:flex;align-items:center;justify-content:space-between;gap:12px;padding:12px 14px;border-bottom:1px solid #f1f5f9;">
          <div style="display:flex;align-items:center;gap:10px;flex:1;min-width:0;">
            <div class="todo-ico" style="background:linear-gradient(135deg,#f59e0b,#d97706);"><i class="fa fa-pencil"></i></div>
            <div class="todo-body">
              <strong style="color:#0f172a;font-size:13px;"><?php echo htmlspecialchars($a['title']); ?></strong>
              <span style="font-size:11.5px;color:#64748b;"><?php echo htmlspecialchars($a['class_name']); ?><?php echo !empty($a['points'])?' &bull; '.$a['points'].' pts':''; ?></span>
            </div>
          </div>
          <div style="display:flex;align-items:center;gap:8px;flex-shrink:0;">
            <?php if($a['due_date']): ?>
            <span class="todo-due <?php echo $soon?'due-soon':'due-ok'; ?>"><?php echo date('M d',$soon?strtotime($a['due_date']):strtotime($a['due_date'])); ?></span>
            <?php endif; ?>
            <a href="class_view?id=<?php echo $a['class_id']; ?>&tab=classwork" style="padding:6px 12px;background:#fef3c7;color:#92400e;border:1px solid #fde68a;border-radius:8px;font-size:11px;font-weight:700;text-decoration:none;display:inline-flex;align-items:center;gap:4px;">
              <i class="fa fa-upload"></i> Submit
            </a>
          </div>
        </div>
        <?php endwhile; ?>
        <?php endif; ?>
      </div>

      <!-- Recent Grades -->
      <div class="sd-card" style="grid-column:1/-1;">
        <div class="sd-card-hdr" style="display:flex;align-items:center;justify-content:space-between;">
          <h4><i class="fa fa-bar-chart" style="color:#10b981;"></i> Recent Grades</h4>
          <a href="grades" style="font-size:12px;font-weight:600;color:#1792bb;text-decoration:none;">Grades &rarr;</a>
        </div>
        <?php if($recentGrades->num_rows === 0): ?>
        <div class="empty-msg"><i class="fa fa-inbox"></i>No grades yet.</div>
        <?php else: ?>
        <?php while($g = $recentGrades->fetch_assoc()):
          $pct = $g['points']>0 ? round(($g['grade']/$g['points'])*100) : 0;
          $clr = $pct>=75?'#10b981':($pct>=50?'#f59e0b':'#ef4444');
        ?>
        <div class="grade-row">
          <div class="todo-ico" style="background:linear-gradient(135deg,#10b981,#059669);flex-shrink:0;"><i class="fa fa-check" style="font-size:13px;color:#fff;"></i></div>
          <div class="todo-body">
            <strong><?php echo htmlspecialchars($g['title']); ?></strong>
            <span><?php echo htmlspecialchars($g['class_name']); ?></span>
          </div>
          <div class="grade-bar-wrap">
            <div class="grade-bar" style="width:<?php echo $pct; ?>%;background:<?php echo $clr; ?>;"></div>
          </div>
          <div class="grade-pct" style="color:<?php echo $clr; ?>;"><?php echo $g['grade'].'/'.$g['points']; ?></div>
        </div>
        <?php endwhile; ?>
        <?php endif; ?>
      </div>

      <!-- Published Term Grades Card -->
      <div class="sd-card" style="grid-column:1/-1; margin-top: 10px;">
        <div class="sd-card-hdr" style="background: linear-gradient(135deg,#0c1a2e,#1792bb); color: #fff; padding: 14px 18px; display:flex; align-items:center; justify-content:space-between;">
          <h4 style="color:#fff; margin:0;"><i class="fa fa-graduation-cap" style="color:#fff;"></i> Officially Released Term Grades</h4>
          <a href="grades" style="font-size:12px;font-weight:600;color:#38bdf8;text-decoration:none;"><i class="fa fa-bar-chart"></i> View Full Grades &rarr;</a>
        </div>
        <div style="padding: 16px;">
          <?php if($publishedGrades->num_rows === 0): ?>
          <div class="empty-msg" style="text-align:center; padding: 32px; color: #94a3b8; font-style:italic;"><i class="fa fa-check-circle-o fa-2x" style="display:block; margin-bottom:8px; opacity:0.6;"></i>No term grades released yet.</div>
          <?php else: ?>
          <div class="table-responsive" style="margin: 0; overflow-x: auto;">
            <table class="table table-hover" style="font-size:13px; margin:0; border-collapse: collapse; width:100%;">
              <thead>
                <tr style="color:#64748b; font-weight:700; text-transform:uppercase; font-size:11px; border-bottom: 2px solid #e2e8f0; text-align: left;">
                  <th style="padding: 10px 8px;">Class / Subject</th>
                  <th style="padding: 10px 8px;">Term</th>
                  <th style="padding: 10px 8px;">Grade %</th>
                  <th style="padding: 10px 8px;">Transmuted</th>
                  <th style="padding: 10px 8px;">Status</th>
                  <th style="padding: 10px 8px;">Date Released</th>
                </tr>
              </thead>
              <tbody>
                <?php while($pg = $publishedGrades->fetch_assoc()):
                  $termBadge = $pg['term'] === 'midterm' ? 'background:#d1fae5;color:#065f46;' : 'background:#e0e7ff;color:#3730a3;';
                  $statusBadge = $pg['remarks'] === 'Passed' ? 'background:#dcfce7;color:#166534;' : 'background:#fee2e2;color:#991b1b;';
                ?>
                <tr style="border-bottom: 1px solid #e2e8f0;">
                  <td style="padding: 12px 8px;">
                    <strong style="color:#0f172a; display:block;"><?php echo htmlspecialchars($pg['class_name']); ?></strong>
                    <span style="font-size:11px; color:#64748b; font-weight: 500;"><?php echo htmlspecialchars($pg['subject']?:'No Subject'); ?> &bull; Prof. <?php echo htmlspecialchars($pg['teacher_first'].' '.$pg['teacher_last']); ?></span>
                  </td>
                  <td style="padding: 12px 8px; vertical-align:middle;">
                    <span style="padding:4px 10px; border-radius:6px; font-weight:700; font-size:11px; text-transform:uppercase; <?php echo $termBadge; ?>"><?php echo htmlspecialchars($pg['term']); ?></span>
                  </td>
                  <td style="padding: 12px 8px; vertical-align:middle; font-weight:800; font-size:14px; color:#0f172a;"><?php echo number_format($pg['grade'], 2); ?>%</td>
                  <td style="padding: 12px 8px; vertical-align:middle; font-weight:800; color:#5b21b6;"><?php echo htmlspecialchars($pg['transmuted']); ?></td>
                  <td style="padding: 12px 8px; vertical-align:middle;">
                    <span style="padding:3px 10px; border-radius:6px; font-weight:700; font-size:11px; <?php echo $statusBadge; ?>"><?php echo htmlspecialchars($pg['remarks']); ?></span>
                  </td>
                  <td style="padding: 12px 8px; vertical-align:middle; color:#64748b; font-size:12px;"><?php echo date('M d, Y g:i A', strtotime($pg['published_at'])); ?></td>
                </tr>
                <?php endwhile; ?>
              </tbody>
            </table>
          </div>
          <?php endif; ?>
        </div>
      </div>

    </div>
    <footer class="stu-footer">&copy; <?php echo date('Y'); ?> CenLearn LMS. All rights reserved.</footer>
  </div>
</div>

<!-- ── Past Study Plans & Learning Recommendations Modal ── -->
<div class="modal fade" id="pastStudyPlansModal" tabindex="-1" role="dialog" aria-labelledby="pastStudyPlansModalLabel" aria-hidden="true">
  <div class="modal-dialog modal-lg" role="document" style="max-width:880px;">
    <div class="modal-content" style="border-radius:16px;border:none;overflow:hidden;box-shadow:0 20px 40px rgba(0,0,0,0.18);">
      
      <!-- Modal Header -->
      <div class="modal-header" style="background:linear-gradient(135deg,#4f46e5 0%,#3b82f6 100%);color:#fff;padding:20px 24px;border:none;">
        <div style="display:flex;align-items:center;justify-content:space-between;width:100%;">
          <div style="display:flex;align-items:center;gap:14px;">
            <div style="width:42px;height:42px;border-radius:12px;background:rgba(255,255,255,0.2);backdrop-filter:blur(4px);display:flex;align-items:center;justify-content:center;font-size:18px;color:#fff;">
              <i class="fa fa-history"></i>
            </div>
            <div>
              <h4 class="modal-title" id="pastStudyPlansModalLabel" style="font-size:17px;font-weight:800;color:#fff;margin:0;">
                Past Study Plans &amp; Learning Recommendations
              </h4>
              <p style="font-size:12px;color:rgba(255,255,255,0.85);margin:2px 0 0;">
                Review your historical diagnostic feedback, topic improvement targets, and learning milestones over time.
              </p>
            </div>
          </div>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close" style="color:#fff;opacity:0.85;font-size:24px;text-shadow:none;outline:none;">
            <span aria-hidden="true">&times;</span>
          </button>
        </div>
      </div>

      <!-- Modal Body -->
      <div class="modal-body" style="background:#f8fafc;padding:22px 24px;max-height:calc(85vh - 120px);overflow-y:auto;">
        
        <?php if(empty($studyPlanHistory)): ?>
        <div style="text-align:center;padding:48px 20px;background:#fff;border-radius:14px;border:1px solid #e2e8f0;">
          <div style="width:56px;height:56px;border-radius:50%;background:#ede9fe;color:#6366f1;display:inline-flex;align-items:center;justify-content:center;font-size:24px;margin-bottom:12px;">
            <i class="fa fa-calendar-check-o"></i>
          </div>
          <h5 style="font-size:16px;font-weight:700;color:#0f172a;margin-bottom:6px;">No Past Study Plans Recorded Yet</h5>
          <p style="font-size:13px;color:#64748b;max-width:440px;margin:0 auto;">
            As you complete quizzes, assignments, and learning activities, CenLearn automatically archives your personalized study plans so you can monitor your academic growth.
          </p>
        </div>
        <?php else: ?>

        <!-- History Overview Stats -->
        <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(180px, 1fr));gap:12px;margin-bottom:20px;">
          <div style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:12px 16px;display:flex;align-items:center;gap:12px;">
            <div style="width:38px;height:38px;border-radius:10px;background:#e0e7ff;color:#4f46e5;display:flex;align-items:center;justify-content:center;font-size:16px;">
              <i class="fa fa-archive"></i>
            </div>
            <div>
              <div style="font-size:11px;color:#64748b;font-weight:600;text-transform:uppercase;">Archived Plans</div>
              <strong style="font-size:18px;color:#0f172a;font-weight:800;"><?php echo count($studyPlanHistory); ?> Snapshot<?php echo count($studyPlanHistory)!==1?'s':''; ?></strong>
            </div>
          </div>

          <div style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:12px 16px;display:flex;align-items:center;gap:12px;">
            <div style="width:38px;height:38px;border-radius:10px;background:#dcfce7;color:#10b981;display:flex;align-items:center;justify-content:center;font-size:16px;">
              <i class="fa fa-clock-o"></i>
            </div>
            <div>
              <div style="font-size:11px;color:#64748b;font-weight:600;text-transform:uppercase;">First Recorded</div>
              <strong style="font-size:13px;color:#0f172a;font-weight:700;">
                <?php echo date('M d, Y', strtotime(end($studyPlanHistory)['created_at'])); ?>
              </strong>
            </div>
          </div>

          <div style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:12px 16px;display:flex;align-items:center;gap:12px;">
            <div style="width:38px;height:38px;border-radius:10px;background:#fef3c7;color:#d97706;display:flex;align-items:center;justify-content:center;font-size:16px;">
              <i class="fa fa-refresh"></i>
            </div>
            <div>
              <div style="font-size:11px;color:#64748b;font-weight:600;text-transform:uppercase;">Latest Update</div>
              <strong style="font-size:13px;color:#0f172a;font-weight:700;">
                <?php echo date('M d, Y', strtotime($studyPlanHistory[0]['created_at'])); ?>
              </strong>
            </div>
          </div>
        </div>

        <!-- History Timeline List -->
        <div style="display:flex;flex-direction:column;gap:16px;">
          <?php foreach($studyPlanHistory as $hIdx => $hRow):
            $hDate = date('F j, Y \a\t g:i A', strtotime($hRow['created_at']));
            $hRisk = $hRow['overall_risk'] ?: 'on_track';
            $hRiskScore = intval($hRow['risk_score']);
            $riskBadge = [
              'on_track'  => ['bg'=>'#dcfce7','color'=>'#166534','border'=>'#bbf7d0','label'=>'On Track'],
              'attention' => ['bg'=>'#fef3c7','color'=>'#92400e','border'=>'#fde68a','label'=>'Needs Attention'],
              'at_risk'   => ['bg'=>'#ffedd5','color'=>'#9a3412','border'=>'#fed7aa','label'=>'At Risk'],
              'high_risk' => ['bg'=>'#fee2e2','color'=>'#991b1b','border'=>'#fecaca','label'=>'High Risk'],
            ][$hRisk] ?? ['bg'=>'#f1f5f9','color'=>'#475569','border'=>'#e2e8f0','label'=>ucwords($hRisk)];

            $hQuote = $hRow['quote'] ?? null;
            $hItems = $hRow['topic_items'] ?? [];
            $collapseId = 'hCollapse_'.$hRow['id'];
          ?>
          <div style="background:#fff;border:1px solid #e2e8f0;border-radius:14px;box-shadow:0 2px 6px rgba(0,0,0,0.03);overflow:hidden;">
            
            <!-- Snapshot Top Bar -->
            <div style="padding:14px 18px;background:#ffffff;border-bottom:1px solid #f1f5f9;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;cursor:pointer;" onclick="$('#<?php echo $collapseId; ?>').slideToggle(200); $(this).find('.toggle-chevron').toggleClass('fa-chevron-down fa-chevron-up');">
              <div style="display:flex;align-items:center;gap:10px;">
                <span style="width:28px;height:28px;border-radius:8px;background:#e0e7ff;color:#4f46e5;display:inline-flex;align-items:center;justify-content:center;font-size:12px;font-weight:800;">
                  #<?php echo count($studyPlanHistory) - $hIdx; ?>
                </span>
                <div>
                  <div style="font-size:13.5px;font-weight:700;color:#0f172a;display:flex;align-items:center;gap:6px;">
                    <i class="fa fa-calendar" style="color:#6366f1;font-size:12px;"></i> <?php echo $hDate; ?>
                    <?php if($hIdx === 0): ?>
                    <span style="font-size:10px;font-weight:800;background:#dcfce7;color:#166534;padding:1px 6px;border-radius:6px;text-transform:uppercase;">Current</span>
                    <?php endif; ?>
                  </div>
                  <div style="font-size:11.5px;color:#64748b;margin-top:2px;">
                    <?php echo count($hItems); ?> topic recommendation<?php echo count($hItems)!==1?'s':''; ?> recorded
                  </div>
                </div>
              </div>

              <div style="display:flex;align-items:center;gap:8px;">
                <span style="font-size:11.5px;font-weight:700;background:<?php echo $riskBadge['bg']; ?>;color:<?php echo $riskBadge['color']; ?>;border:1px solid <?php echo $riskBadge['border']; ?>;padding:3px 10px;border-radius:99px;">
                  <i class="fa fa-shield"></i> <?php echo $riskBadge['label']; ?> (Risk: <?php echo $hRiskScore; ?>/100)
                </span>
                <i class="fa fa-chevron-<?php echo $hIdx === 0 ? 'up' : 'down'; ?> toggle-chevron" style="color:#94a3b8;font-size:12px;margin-left:4px;"></i>
              </div>
            </div>

            <!-- Expandable Snapshot Body -->
            <div id="<?php echo $collapseId; ?>" style="padding:16px 18px;<?php echo $hIdx > 0 ? 'display:none;' : ''; ?>">
              
              <!-- Historical AI Coach Quote if available -->
              <?php if(!empty($hQuote)): ?>
              <div style="background:<?php echo $hQuote['bg'] ?? '#fffbeb'; ?>;border:1px solid <?php echo $hQuote['border'] ?? '#fde68a'; ?>;border-left:4px solid <?php echo $hQuote['color'] ?? '#f59e0b'; ?>;border-radius:10px;padding:12px 14px;margin-bottom:14px;display:flex;align-items:flex-start;gap:10px;">
                <i class="fa <?php echo $hQuote['icon'] ?? 'fa-graduation-cap'; ?>" style="color:<?php echo $hQuote['color'] ?? '#f59e0b'; ?>;font-size:15px;margin-top:2px;"></i>
                <div style="flex:1;">
                  <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:4px;">
                    <strong style="font-size:12.5px;color:#0f172a;"><?php echo $hQuote['title'] ?? 'AI Diagnostic Coach'; ?></strong>
                    <span style="font-size:10.5px;font-weight:800;color:<?php echo $hQuote['color'] ?? '#f59e0b'; ?>;"><?php echo htmlspecialchars($hQuote['badge'] ?? ''); ?></span>
                  </div>
                  <div style="font-size:12px;color:#334155;line-height:1.45;">
                    <?php echo $hQuote['message'] ?? ''; ?>
                  </div>
                </div>
              </div>
              <?php endif; ?>

              <!-- Historical Recommendations Items -->
              <?php if(!empty($hItems)): ?>
              <div style="display:flex;flex-direction:column;gap:12px;">
                <?php foreach($hItems as $itemIdx => $item):
                  $iScore = $item['score_pct'] ?? null;
                  $iTopic = $item['topic'] ?? '';
                  $iSubj  = $item['subject'] ?? ($item['class_name'] ?? '');
                  $iTitle = $item['title'] ?? ($iTopic ? 'Improve: '.$iTopic : 'Study Recommendation');
                  $iDesc  = $item['desc'] ?? '';
                  $iStd   = $item['standard_ref'] ?? null;
                ?>
                <div style="background:#f8fafc;border:1px solid #e2e8f0;border-left:3px solid #6366f1;border-radius:10px;padding:12px 14px;">
                  <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;margin-bottom:6px;">
                    <strong style="font-size:13px;color:#0f172a;">
                      <?php echo $iTitle; ?>
                    </strong>
                    <?php if($iScore !== null): ?>
                    <span style="font-size:11px;font-weight:800;background:<?php echo $iScore < 50 ? '#fee2e2' : ($iScore < 75 ? '#fef3c7' : '#dcfce7'); ?>;color:<?php echo $iScore < 50 ? '#991b1b' : ($iScore < 75 ? '#92400e' : '#166534'); ?>;padding:2px 8px;border-radius:99px;">
                      Past Score: <?php echo $iScore; ?>% <?php echo $iScore < 75 ? '(Developing)' : '(Mastered)'; ?>
                    </span>
                    <?php endif; ?>
                  </div>

                  <p style="font-size:12px;color:#475569;margin-bottom:8px;line-height:1.45;">
                    <?php echo $iDesc; ?>
                  </p>

                  <!-- Phased Plan Summary from this snapshot -->
                  <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(180px, 1fr));gap:8px;margin-top:8px;">
                    <div style="background:#fff;border:1px solid #e2e8f0;border-radius:7px;padding:8px 10px;font-size:11px;">
                      <strong style="color:#4f46e5;display:block;margin-bottom:3px;font-size:10px;text-transform:uppercase;">
                        <i class="fa fa-book"></i> Phase 1: Module Study
                      </strong>
                      <span style="color:#64748b;">
                        <?php echo !empty($item['primary_module']) ? htmlspecialchars($item['primary_module']['title']) : 'Review tagged class module'; ?>
                      </span>
                    </div>

                    <div style="background:#fff;border:1px solid #e2e8f0;border-radius:7px;padding:8px 10px;font-size:11px;">
                      <strong style="color:#d97706;display:block;margin-bottom:3px;font-size:10px;text-transform:uppercase;">
                        <i class="fa fa-pencil"></i> Phase 2: Practice Retake
                      </strong>
                      <span style="color:#64748b;">
                        Analyze missed items &amp; retake assessment
                      </span>
                    </div>

                    <div style="background:#fff;border:1px solid #e2e8f0;border-radius:7px;padding:8px 10px;font-size:11px;">
                      <strong style="color:#10b981;display:block;margin-bottom:3px;font-size:10px;text-transform:uppercase;">
                        <i class="fa fa-bullseye"></i> Phase 3: Benchmark
                      </strong>
                      <span style="color:#64748b;">
                        Target &ge; 75% standard proficiency
                      </span>
                    </div>
                  </div>

                  <?php if(!empty($iStd) && !empty($iStd['bloom_level'])): ?>
                  <div style="margin-top:8px;font-size:10.5px;color:#6366f1;background:#ede9fe;padding:4px 8px;border-radius:6px;display:inline-flex;align-items:center;gap:5px;">
                    <i class="fa fa-bookmark"></i> Standard: <?php echo htmlspecialchars($iStd['bloom_level']); ?> &bull; <?php echo htmlspecialchars($iStd['standard_code'] ?? ''); ?>
                  </div>
                  <?php endif; ?>

                </div>
                <?php endforeach; ?>
              </div>
              <?php endif; ?>

            </div>
          </div>
          <?php endforeach; ?>
        </div>
        <?php endif; ?>

      </div>

      <!-- Modal Footer -->
      <div class="modal-footer" style="background:#fff;padding:12px 24px;border-top:1px solid #e2e8f0;display:flex;align-items:center;justify-content:space-between;">
        <a href="study_plan_history" class="btn btn-sm" style="background:#f1f5f9;color:#334155;border:1px solid #cbd5e1;font-weight:600;font-size:12px;border-radius:8px;display:inline-flex;align-items:center;gap:6px;">
          <i class="fa fa-external-link"></i> Open Full History Report
        </a>
        <button type="button" class="btn btn-sm" data-dismiss="modal" style="background:#4f46e5;color:#fff;font-weight:700;font-size:12px;padding:7px 18px;border-radius:8px;border:none;">
          Close
        </button>
      </div>

    </div>
  </div>
</div>

<!-- ── Personalized Adaptive Class-Topic Study Plan Modal ── -->
<div class="modal fade" id="topicStudyPlanModal" tabindex="-1" role="dialog" aria-labelledby="topicStudyPlanModalLabel" aria-hidden="true" style="z-index: 1060;">
  <div class="modal-dialog modal-lg" role="document" style="max-width:880px;">
    <div class="modal-content" style="border-radius:16px;border:none;overflow:hidden;box-shadow:0 20px 40px rgba(0,0,0,0.2);">
      <div class="modal-header" style="background:linear-gradient(135deg, #1e293b 0%, #0f172a 100%);color:#fff;padding:18px 24px;border:none;">
        <div style="display:flex;align-items:center;justify-content:space-between;width:100%;">
          <div style="display:flex;align-items:center;gap:12px;">
            <div style="width:42px;height:42px;border-radius:10px;background:rgba(99,102,241,0.2);display:flex;align-items:center;justify-content:center;font-size:20px;color:#a5b4fc;border:1px solid rgba(255,255,255,0.15);">
              <i class="fa fa-graduation-cap"></i>
            </div>
            <div>
              <div style="display:flex;align-items:center;gap:8px;">
                <span id="tspmClassBadge" style="font-size:11px;font-weight:800;background:#4f46e5;color:#fff;padding:2px 8px;border-radius:4px;letter-spacing:0.5px;">COURSE</span>
                <span id="tspmSubjectCode" style="font-size:11px;color:#cbd5e1;font-weight:700;"></span>
              </div>
              <h4 class="modal-title" id="topicStudyPlanModalLabel" style="font-size:18px;font-weight:800;color:#fff;margin:3px 0 0;">
                Topic Study Plan
              </h4>
            </div>
          </div>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close" style="color:#fff;opacity:0.85;font-size:24px;text-shadow:none;outline:none;">
            <span aria-hidden="true">&times;</span>
          </button>
        </div>
      </div>
      <div class="modal-body" id="topicStudyPlanModalBody" style="padding:22px;background:#f8fafc;max-height:80vh;overflow-y:auto;">
        <!-- Dynamically rendered via JS -->
      </div>
      <div class="modal-footer" style="background:#ffffff;border-top:1px solid #e2e8f0;padding:12px 20px;display:flex;justify-content:space-between;align-items:center;">
        <span style="font-size:11.5px;color:#64748b;">
          <i class="fa fa-info-circle" style="color:#6366f1;"></i> Track your daily activities and complete the post-assessment to measure learning gain.
        </span>
        <button type="button" class="btn btn-sm" data-dismiss="modal" style="background:#4f46e5;color:#fff;font-weight:700;font-size:12px;padding:7px 18px;border-radius:8px;border:none;">
          Close
        </button>
      </div>
    </div>
  </div>
</div>

<!-- ── Extra ML Supplementary Study Guide Modal ── -->
<div class="modal fade" id="extraModuleStudyModal" tabindex="-1" role="dialog" aria-labelledby="extraModuleStudyModalLabel" aria-hidden="true" style="z-index: 1060;">
  <div class="modal-dialog modal-lg" role="document" style="max-width:820px;">
    <div class="modal-content" style="border-radius:16px;border:none;overflow:hidden;box-shadow:0 20px 40px rgba(0,0,0,0.18);">
      <div class="modal-header" style="background:linear-gradient(135deg,#4f46e5 0%,#0891b2 100%);color:#fff;padding:18px 24px;border:none;">
        <div style="display:flex;align-items:center;justify-content:space-between;width:100%;">
          <div style="display:flex;align-items:center;gap:12px;">
            <div style="width:40px;height:40px;border-radius:10px;background:rgba(255,255,255,0.2);backdrop-filter:blur(4px);display:flex;align-items:center;justify-content:center;font-size:18px;color:#fff;">
              <i id="emsModalIcon" class="fa fa-book"></i>
            </div>
            <div>
              <div id="emsModalBadge" style="font-size:11px;font-weight:800;color:rgba(255,255,255,0.85);text-transform:uppercase;letter-spacing:1px;">
                ML Supplementary Learning Module
              </div>
              <h4 class="modal-title" id="extraModuleStudyModalLabel" style="font-size:17px;font-weight:800;color:#fff;margin:2px 0 0;">
                AI Remedial Concept Guide
              </h4>
            </div>
          </div>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close" style="color:#fff;opacity:0.85;font-size:24px;text-shadow:none;outline:none;">
            <span aria-hidden="true">&times;</span>
          </button>
        </div>
      </div>

      <div class="modal-body" style="background:#f8fafc;padding:22px 24px;max-height:calc(85vh - 130px);overflow-y:auto;">
        <!-- Context Banner -->
        <div style="background:#fff;border:1px solid #e2e8f0;border-left:4px solid #4f46e5;border-radius:10px;padding:12px 16px;margin-bottom:16px;">
          <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;">
            <div>
              <div style="font-size:10.5px;font-weight:700;color:#64748b;text-transform:uppercase;">Topic Focus</div>
              <div id="emsFocusTopic" style="font-size:14px;font-weight:800;color:#0f172a;margin-top:1px;">Quantitative Methods Core Principles</div>
            </div>
            <span id="emsClassBadge" style="font-size:11px;font-weight:700;color:#4f46e5;background:#ede9fe;padding:3px 10px;border-radius:99px;">IS 112</span>
          </div>
        </div>

        <!-- Dynamic Study Guide Content Container -->
        <div id="emsStudyContent" style="background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:18px 20px;">
          <!-- Content dynamically rendered by JS -->
        </div>
      </div>

      <div class="modal-footer" style="background:#fff;padding:14px 24px;border-top:1px solid #e2e8f0;display:flex;align-items:center;justify-content:space-between;">
        <span style="font-size:12px;color:#64748b;">
          <i class="fa fa-lightbulb-o" style="color:#f59e0b;"></i> Complete this module before retaking your quiz.
        </span>
        <button type="button" class="btn btn-sm" data-dismiss="modal" style="background:#4f46e5;color:#fff;font-weight:700;font-size:12px;padding:8px 20px;border-radius:8px;border:none;">
          Got it, Proceed to Practice
        </button>
      </div>
    </div>
  </div>
</div>

<script src="bower_components/jquery/dist/jquery.min.js"></script>
<script src="bower_components/bootstrap/dist/js/bootstrap.min.js"></script>
<script src="dist/js/cenlearn-network.js?v=3.4"></script>
<script>
var TOPIC_ANALYTICS_HANDLER_URL = ('<?php echo cenlearn_base_url(); ?>' || '') + '/system/shared/topic_analytics_handler.php';
function openSidebar(){ document.getElementById('sidebar').classList.add('open'); document.getElementById('sidebarOverlay').classList.add('active'); }
function closeSidebar(){ document.getElementById('sidebar').classList.remove('open'); document.getElementById('sidebarOverlay').classList.remove('active'); }
function toggleWtPanel(uid){
  var panel = document.getElementById(uid+'_panel');
  var arrow = document.getElementById(uid+'_arrow');
  if(!panel) return;
  var open = panel.style.display !== 'none';
  panel.style.display = open ? 'none' : 'block';
  if(arrow) arrow.style.transform = open ? '' : 'rotate(180deg)';
}

function openExtraStudyGuide(topic, type, title, className, quizTitle, recIdx) {
  var recData = (typeof window.recExtraData !== 'undefined' && recIdx !== undefined && window.recExtraData[recIdx]) ? window.recExtraData[recIdx][type] : null;

  var modalTitle = (recData && recData.title) ? recData.title : (title || 'AI Remedial Study Guide');
  $('#extraModuleStudyModalLabel').text(modalTitle);
  $('#emsFocusTopic').text(topic || 'Course Concepts');
  $('#emsClassBadge').text(className || 'Enrolled Course');
  
  var iconClass = (recData && recData.icon) ? ('fa ' + recData.icon) : (type === 'worked_drills' ? 'fa fa-pencil-square-o' : (type === 'readiness_drill' ? 'fa fa-check-circle-o' : 'fa fa-book'));
  var badgeText = (recData && recData.badge) ? recData.badge : 'ML Supplementary Module';
  var bodyHtml = '';

  if (recData && recData.sections && recData.sections.length > 0) {
    bodyHtml += '<div style="font-size:12px;color:#334155;line-height:1.5;margin-bottom:12px;background:#f8fafc;border:1px solid #e2e8f0;border-left:3.5px solid #6366f1;padding:10px 12px;border-radius:7px;">';
    bodyHtml += '  <strong style="color:#4338ca;">' + $('<div>').text(recData.badge).html() + ':</strong> ' + $('<div>').text(recData.desc).html();
    if (recData.connected_module) {
      bodyHtml += '  <div style="margin-top:4px;font-size:11px;color:#4338ca;"><i class="fa fa-university"></i> Connected Teacher Module: <strong>' + $('<div>').text(recData.connected_module).html() + '</strong></div>';
    }
    bodyHtml += '</div>';

    bodyHtml += '<div style="display:flex;flex-direction:column;gap:12px;">';
    recData.sections.forEach(function(sec, sIdx) {
      bodyHtml += '<div style="border:1px solid #e2e8f0;border-radius:8px;padding:12px;background:#fff;box-shadow:0 1px 3px rgba(0,0,0,.03);">';
      bodyHtml += '  <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:6px;flex-wrap:wrap;">';
      bodyHtml += '    <strong style="font-size:12.5px;color:#0f172a;">' + $('<div>').text(sec.heading).html() + '</strong>';
      if (sec.badge) {
        bodyHtml += '    <span style="font-size:10px;font-weight:700;color:#4338ca;background:#eef2ff;border:1px solid #c7d2fe;padding:2px 7px;border-radius:4px;">' + $('<div>').text(sec.badge).html() + '</span>';
      }
      bodyHtml += '  </div>';
      
      if (sec.content) {
        bodyHtml += '  <div style="font-size:12px;color:#334155;line-height:1.55;">' + sec.content + '</div>';
      }
      
      if (sec.questions && sec.questions.length > 0) {
        bodyHtml += '  <div style="margin-top:8px;display:flex;flex-direction:column;gap:8px;">';
        sec.questions.forEach(function(qObj, qIdx) {
          bodyHtml += '    <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:6px;padding:9px 11px;">';
          bodyHtml += '      <div style="font-size:12px;font-weight:700;color:#1e293b;">' + (qIdx+1) + '. ' + $('<div>').text(qObj.q).html() + '</div>';
          bodyHtml += '      <button type="button" class="btn btn-xs" onclick="$(this).next().toggle()" style="margin-top:5px;background:#e0e7ff;color:#3730a3;font-weight:700;border:none;border-radius:4px;padding:3px 9px;">Reveal Answer &amp; Concept</button>';
          bodyHtml += '      <div style="display:none;margin-top:6px;padding:8px 10px;background:#f0fdf4;border-left:3px solid #10b981;border-radius:4px;font-size:11.5px;color:#166534;">' + $('<div>').text(qObj.a).html() + '</div>';
          bodyHtml += '    </div>';
        });
        bodyHtml += '  </div>';
      }
      bodyHtml += '</div>';
    });
    bodyHtml += '</div>';
    
    bodyHtml += '<div style="margin-top:14px;background:#f0fdf4;border:1px solid #bbf7d0;border-radius:8px;padding:10px 14px;display:flex;align-items:center;gap:10px;">';
    bodyHtml += '  <i class="fa fa-bullseye" style="color:#10b981;font-size:16px;"></i>';
    bodyHtml += '  <div style="font-size:11.5px;color:#166534;"><strong>Retake Goal:</strong> After reviewing these principles, retake the assessment to reach the <strong>&ge; 75% Mastery Standard</strong>.</div>';
    bodyHtml += '</div>';
  } else if (type === 'worked_drills') {
    iconClass = 'fa fa-pencil-square-o';
    badgeText = 'Step-by-Step Problem Walkthroughs';
    bodyHtml = '<div style="font-size:14px;font-weight:800;color:#0f172a;margin-bottom:12px;display:flex;align-items:center;gap:8px;">'
             + '  <i class="fa fa-list-ol" style="color:#0891b2;"></i> 3 Step-by-Step Worked Solutions for ' + $('<div>').text(topic).html()
             + '</div>'
             + '<div style="display:flex;flex-direction:column;gap:14px;">'
             + '  <div style="border:1px solid #e2e8f0;border-radius:9px;padding:14px;background:#f8fafc;">'
             + '    <div style="font-size:12px;font-weight:800;color:#0f172a;">Sample Drill 1: Identifying Foundational Principles</div>'
             + '    <p style="font-size:12px;color:#475569;margin:6px 0;"><strong>Problem:</strong> What is the core definition and objective of ' + $('<div>').text(topic).html() + ' in real-world application?</p>'
             + '    <div style="background:#f0fdf4;border-left:3px solid #10b981;padding:8px 12px;border-radius:6px;font-size:11.5px;color:#166534;">'
             + '      <strong>Solution Walkthrough:</strong> Focus on identifying the independent variables and standard objective criteria. Avoid selecting overly broad definitions—look for specific technical constraints.'
             + '    </div>'
             + '  </div>'
             + '  <div style="border:1px solid #e2e8f0;border-radius:9px;padding:14px;background:#f8fafc;">'
             + '    <div style="font-size:12px;font-weight:800;color:#0f172a;">Sample Drill 2: Resolving Multiple-Choice Tricky Distractors</div>'
             + '    <p style="font-size:12px;color:#475569;margin:6px 0;"><strong>Problem:</strong> Differentiating between similar theoretical concepts under ' + $('<div>').text(topic).html() + '.</p>'
             + '    <div style="background:#eff6ff;border-left:3px solid #3b82f6;padding:8px 12px;border-radius:6px;font-size:11.5px;color:#1e40af;">'
             + '      <strong>Solution Walkthrough:</strong> Eliminate options containing absolute statements ("always", "never"). Compare formulas side by side to ensure unit consistency.'
             + '    </div>'
             + '  </div>'
             + '  <div style="border:1px solid #e2e8f0;border-radius:9px;padding:14px;background:#f8fafc;">'
             + '    <div style="font-size:12px;font-weight:800;color:#0f172a;">Sample Drill 3: Common Calculation &amp; Essay Traps</div>'
             + '    <p style="font-size:12px;color:#475569;margin:6px 0;"><strong>Problem:</strong> Step-by-step formula execution and error recovery.</p>'
             + '    <div style="background:#fffbeb;border-left:3px solid #f59e0b;padding:8px 12px;border-radius:6px;font-size:11.5px;color:#92400e;">'
             + '      <strong>Solution Walkthrough:</strong> Always verify given assumptions before applying the formula. Double check arithmetic and write down each intermediate step clearly.'
             + '    </div>'
             + '  </div>'
             + '</div>';
  } else if (type === 'readiness_drill') {
    iconClass = 'fa fa-check-circle-o';
    badgeText = '5-Minute Self-Assessment Readiness Drill';
    bodyHtml = '<div style="font-size:14px;font-weight:800;color:#0f172a;margin-bottom:12px;display:flex;align-items:center;gap:8px;">'
             + '  <i class="fa fa-clock-o" style="color:#059669;"></i> Quick Checkpoint: Are you ready to retake ' + $('<div>').text(quizTitle || 'the quiz').html() + '?'
             + '</div>'
             + '<p style="font-size:12px;color:#475569;margin-bottom:14px;">Answer these 3 quick diagnostic questions silently or on scratch paper, then click to reveal the answers:</p>'
             + '<div style="display:flex;flex-direction:column;gap:12px;">'
             + '  <div style="border:1px solid #e2e8f0;border-radius:8px;padding:12px;background:#fafafa;">'
             + '    <div style="font-size:12px;font-weight:700;color:#0f172a;">1. Can you define the primary concept of ' + $('<div>').text(topic).html() + ' in your own words?</div>'
             + '    <button type="button" class="btn btn-xs" onclick="$(this).next().toggle()" style="margin-top:6px;background:#e0e7ff;color:#3730a3;font-weight:700;border:none;border-radius:4px;padding:3px 8px;">Reveal Key Insight</button>'
             + '    <div style="display:none;margin-top:6px;padding:8px;background:#fff;border-radius:6px;font-size:11.5px;color:#334155;border:1px solid #e2e8f0;">'
             + '      A complete response mentions the core objective, the methodology used, and how it is applied to solve problems in ' + $('<div>').text(className || 'this subject').html() + '.'
             + '    </div>'
             + '  </div>'
             + '  <div style="border:1px solid #e2e8f0;border-radius:8px;padding:12px;background:#fafafa;">'
             + '    <div style="font-size:12px;font-weight:700;color:#0f172a;">2. What is the most common reason students lose points on ' + $('<div>').text(topic).html() + '?</div>'
             + '    <button type="button" class="btn btn-xs" onclick="$(this).next().toggle()" style="margin-top:6px;background:#e0e7ff;color:#3730a3;font-weight:700;border:none;border-radius:4px;padding:3px 8px;">Reveal Key Insight</button>'
             + '    <div style="display:none;margin-top:6px;padding:8px;background:#fff;border-radius:6px;font-size:11.5px;color:#334155;border:1px solid #e2e8f0;">'
             + '      Confusing closely related terminology or skipping intermediate formula steps. Always re-read the question carefully to identify whether it asks for true, false, or modified terms.'
             + '    </div>'
             + '  </div>'
             + '  <div style="border:1px solid #e2e8f0;border-radius:8px;padding:12px;background:#fafafa;">'
             + '    <div style="font-size:12px;font-weight:700;color:#0f172a;">3. Have you reviewed the missed questions from your first attempt?</div>'
             + '    <button type="button" class="btn btn-xs" onclick="$(this).next().toggle()" style="margin-top:6px;background:#e0e7ff;color:#3730a3;font-weight:700;border:none;border-radius:4px;padding:3px 8px;">Reveal Key Insight</button>'
             + '    <div style="display:none;margin-top:6px;padding:8px;background:#fff;border-radius:6px;font-size:11.5px;color:#334155;border:1px solid #e2e8f0;">'
             + '      Checking your AI Feedback clarifies specifically which question types you struggled with (multiple choice, true/false, identification, or essay).'
             + '    </div>'
             + '  </div>'
             + '</div>';
  } else {
    iconClass = 'fa fa-book';
    badgeText = 'AI Remedial Concept Guide & Formulas';
    bodyHtml = '<div style="font-size:14px;font-weight:800;color:#0f172a;margin-bottom:12px;display:flex;align-items:center;gap:8px;">'
             + '  <i class="fa fa-bookmark" style="color:#4f46e5;"></i> Core Conceptual Framework: ' + $('<div>').text(topic).html()
             + '</div>'
             + '<div style="font-size:12.5px;color:#334155;line-height:1.6;margin-bottom:14px;">'
             + '  This supplementary study guide synthesizes key principles from <strong>' + $('<div>').text(className || 'your course').html() + '</strong> to reinforce your conceptual foundation before retaking the assessment.'
             + '</div>'
             + '<div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(230px, 1fr));gap:12px;margin-bottom:16px;">'
             + '  <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:12px;">'
             + '    <div style="font-size:11px;font-weight:800;color:#4f46e5;text-transform:uppercase;">1. Core Definitions</div>'
             + '    <div style="font-size:12px;color:#334155;margin-top:4px;line-height:1.45;">'
             + '      Master the foundational vocabulary. Ensure you can define the core terms tested in ' + $('<div>').text(quizTitle || 'the quiz').html() + ' without consulting notes.'
             + '    </div>'
             + '  </div>'
             + '  <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:12px;">'
             + '    <div style="font-size:11px;font-weight:800;color:#0891b2;text-transform:uppercase;">2. Working Formulas &amp; Rules</div>'
             + '    <div style="font-size:12px;color:#334155;margin-top:4px;line-height:1.45;">'
             + '      Review mathematical or logical relationships, step sequences, and conditions under which specific theorems or methods apply.'
             + '    </div>'
             + '  </div>'
             + '  <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:12px;">'
             + '    <div style="font-size:11px;font-weight:800;color:#059669;text-transform:uppercase;">3. Common Examination Pitfalls</div>'
             + '    <div style="font-size:12px;color:#334155;margin-top:4px;line-height:1.45;">'
             + '      Pay close attention to negative phrasing ("which is NOT", "except"), modified true/false replacements, and partial credit multi-selects.'
             + '    </div>'
             + '  </div>'
             + '</div>'
             + '<div style="background:#f0fdf4;border:1px solid #bbf7d0;border-radius:8px;padding:12px 14px;display:flex;align-items:center;gap:10px;">'
             + '  <i class="fa fa-graduation-cap" style="color:#10b981;font-size:18px;"></i>'
             + '  <div style="font-size:12px;color:#166534;line-height:1.4;">'
             + '    <strong>Target Recommendation:</strong> After reading this guide, practice with the worked examples, then retake your quiz to reach the <strong>&ge; 75% mastery benchmark</strong>.'
             + '  </div>'
             + '</div>';
  }

  $('#emsModalIcon').attr('class', iconClass);
  $('#emsModalBadge').text(badgeText);
  $('#emsStudyContent').html(bodyHtml);
  $('#extraModuleStudyModal').modal('show');
}

// Toggle Personalized Study Plan Activity Completion
function toggleStudyPlanActivity(actId, isChecked) {
  var url = TOPIC_ANALYTICS_HANDLER_URL || '../shared/topic_analytics_handler.php';
  $.post(url, {
    action: 'toggle_activity',
    activity_id: actId,
    completed: isChecked ? 1 : 0
  }, function(res) {
    if (res && res.success) {
      $('#spActsDone').text(res.activities_completed);
      $('#spActsTotal').text(res.activities_planned);
      $('#spCompRate').text(res.completion_rate + '%');
      $('#spProgressBar').css('width', res.completion_rate + '%');
      if (res.completion_rate >= 100) {
        $('#spStatusBadge').text('COMPLETED').css({'background':'#dcfce7','color':'#15803d'});
      } else if (res.activities_completed > 0) {
        $('#spStatusBadge').text('IN_PROGRESS').css({'background':'#e0e7ff','color':'#4338ca'});
      } else {
        $('#spStatusBadge').text('NOT_STARTED').css({'background':'#f1f5f9','color':'#64748b'});
      }
      var itemEl = $('#spActRow_' + actId);
      if (isChecked) {
        itemEl.css('text-decoration', 'line-through').css('opacity', '0.7');
      } else {
        itemEl.css('text-decoration', 'none').css('opacity', '1.0');
      }
    } else {
      alert(res && res.msg ? res.msg : 'Error updating activity status.');
    }
  }, 'json');
}

// Open Topic Study Plan Modal for specific class & topic (Section 9, 10, 20)
function openClassTopicStudyPlan(classId, topicTitle, quizId) {
  $('#tspmClassBadge').text('Class #' + classId);
  $('#tspmSubjectCode').text('');
  $('#topicStudyPlanModalLabel').text(topicTitle);
  $('#topicStudyPlanModalBody').html(
    '<div style="text-align:center;padding:45px 20px;">' +
    '  <i class="fa fa-spinner fa-spin" style="font-size:36px;color:#4f46e5;"></i>' +
    '  <div style="font-size:15px;font-weight:800;color:#0f172a;margin-top:14px;">Analyzing Class Performance &amp; Generating Study Plan...</div>' +
    '  <div style="font-size:12.5px;color:#64748b;margin-top:4px;">Retrieving LMS topic mastery, teacher supervision, and adaptive activity schedule.</div>' +
    '</div>'
  );
  $('#topicStudyPlanModal').modal('show');

  var targetUrl = TOPIC_ANALYTICS_HANDLER_URL || '../shared/topic_analytics_handler.php';
  $.getJSON(targetUrl, {
    action: 'get_topic_study_plan',
    class_id: classId,
    topic: topicTitle,
    quiz_id: quizId || 0
  }, function(res) {
    if (!res || !res.success || !res.plan) {
      $('#topicStudyPlanModalBody').html(
        '<div class="alert alert-danger" style="margin:10px 0;border-radius:8px;">' +
        '  <i class="fa fa-exclamation-triangle"></i> ' + (res && res.msg ? res.msg : 'Unable to generate study plan at this time.') +
        '</div>'
      );
      return;
    }

    var p = res.plan;
    var pri = (p.priority || 'MEDIUM').toUpperCase();
    var need = (p.learning_need || 'REINFORCEMENT').toUpperCase();
    var priClr = pri === 'HIGH' ? '#dc2626' : (pri === 'MEDIUM' ? '#d97706' : '#16a34a');
    var priBg = pri === 'HIGH' ? '#fef2f2' : (pri === 'MEDIUM' ? '#fffbeb' : '#f0fdf4');
    var priBorder = pri === 'HIGH' ? '#fecaca' : (pri === 'MEDIUM' ? '#fde68a' : '#bbf7d0');

    var needClr = need === 'REMEDIATION' ? '#991b1b' : (need === 'REINFORCEMENT' ? '#1e40af' : '#065f46');
    var needBg = need === 'REMEDIATION' ? '#fee2e2' : (need === 'REINFORCEMENT' ? '#dbeafe' : '#d1fae5');

    var tRev = p.teacher_review || {};
    var isTeacherApproved = tRev.teacher_action && ['approved', 'modified'].indexOf(tRev.teacher_action.toLowerCase()) !== -1;
    var scheduleSource = String(p.schedule_source || '').toLowerCase();
    if (!scheduleSource) {
      var modelVersion = String(p.model_version || '').toLowerCase();
      scheduleSource = (modelVersion && modelVersion !== 'quiz-diagnosis') ? 'ml' : 'rule-based';
    }
    var isMlSchedule = scheduleSource === 'ml';
    var mlUsed = !!p.ml_used || isMlSchedule || (p.model_version && p.model_version !== 'quiz-diagnosis');
    var mlContrib = (p.ml_contribution_pct !== undefined && p.ml_contribution_pct !== null) ? Number(p.ml_contribution_pct).toFixed(1) : (mlUsed ? '50.0' : '0.0');
    var mConf = (p.model_confidence !== undefined && p.model_confidence !== null) ? (Number(p.model_confidence) > 1 ? Number(p.model_confidence).toFixed(1) : (Number(p.model_confidence) * 100).toFixed(1)) : null;
    var ched = p.ched_alignment || null;
    var hasChed = ched && ched.matched;
    var resSource = p.resource_source || (hasChed ? 'ched_verified' : (p.connected_module ? 'class_module' : 'fallback'));

    var activities = p.day_by_day_plan || [];
    var totalActs = activities.length;
    var doneActs = p.activities_completed || 0;
    var compRate = p.completion_rate || 0.0;
    var planStatus = p.plan_status || 'NOT_STARTED';

    // Find today's pending task
    var todaysTask = null;
    for (var i = 0; i < activities.length; i++) {
      if (!activities[i].completed) {
        todaysTask = activities[i];
        break;
      }
    }

    var html = '';

    // Badges Row
    html += '<div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;margin-bottom:12px;padding-bottom:12px;border-bottom:1px solid #e2e8f0;">' +
            '  <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">' +
            '    <span style="background:' + needBg + ';color:' + needClr + ';padding:3px 10px;border-radius:99px;font-size:11px;font-weight:800;">Learning Need: ' + need + '</span>' +
            '    <span style="background:' + priBg + ';color:' + priClr + ';border:1px solid ' + priBorder + ';padding:3px 10px;border-radius:99px;font-size:11px;font-weight:800;">Priority: ' + pri + '</span>' +
            (mlUsed
              ? '    <span style="background:#f0fdf4;color:#166534;border:1px solid #bbf7d0;padding:3px 10px;border-radius:99px;font-size:11px;font-weight:800;">ML Contribution: ' + mlContrib + '%</span>'
              : '    <span style="background:#f1f5f9;color:#475569;border:1px solid #cbd5e1;padding:3px 10px;border-radius:99px;font-size:11px;font-weight:700;">Rule-Based Diagnostic Fallback (0% ML)</span>') +
            (mConf ? '    <span style="background:#ecfdf5;color:#065f46;border:1px solid #a7f3d0;padding:3px 10px;border-radius:99px;font-size:11px;font-weight:700;"><i class="fa fa-pie-chart" style="color:#059669;"></i> Confidence: ' + mConf + '%</span>' : '') +
            (resSource === 'ched_verified'
              ? '    <span style="background:#eff6ff;color:#1e40af;border:1px solid #bfdbfe;padding:3px 10px;border-radius:99px;font-size:11px;font-weight:700;">Verified CHED Curriculum</span>'
              : (resSource === 'class_module'
                  ? '    <span style="background:#f0fdf4;color:#166534;border:1px solid #bbf7d0;padding:3px 10px;border-radius:99px;font-size:11px;font-weight:700;">Class Module Matched</span>'
                  : '    <span style="background:#fffbeb;color:#92400e;border:1px solid #fde68a;padding:3px 10px;border-radius:99px;font-size:11px;font-weight:700;">Fallback Resource</span>')) +
            '  </div>' +
            '  <div>' +
            (isTeacherApproved ? '    <span style="background:#166534;color:#fff;padding:3px 10px;border-radius:99px;font-size:11px;font-weight:700;"><i class="fa fa-check-circle"></i> Teacher-Approved</span>' : '    <span style="background:#e0e7ff;color:#3730a3;padding:3px 10px;border-radius:99px;font-size:11px;font-weight:700;"><i class="fa fa-magic"></i> AI Decision-Support</span>') +
            '  </div>' +
            '</div>';

    // ML Contribution Progress Bar Banner
    if (mlUsed && Number(mlContrib) > 0) {
      html += '<div style="margin:8px 0 14px;padding:12px 16px;background:#f0fdf4;border:1px solid #bbf7d0;border-left:4px solid #10b981;border-radius:10px;">' +
              '  <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;flex-wrap:wrap;gap:6px;">' +
              '    <span style="font-size:12px;font-weight:800;color:#166534;letter-spacing:0.3px;"><i class="fa fa-cogs" style="color:#10b981;"></i> MACHINE LEARNING CONTRIBUTION: ' + mlContrib + '%</span>' +
              (mConf ? '    <span style="font-size:11px;color:#15803d;font-weight:700;"><i class="fa fa-pie-chart" style="color:#059669;"></i> Model Confidence: ' + mConf + '%</span>' : '') +
              '  </div>' +
              '  <div style="width:100%;height:8px;background:#dcfce7;border-radius:99px;overflow:hidden;margin-bottom:6px;">' +
              '    <div style="width:' + Math.min(100, Number(mlContrib)) + '%;height:100%;background:linear-gradient(90deg, #10b981 0%, #059669 100%);border-radius:99px;"></div>' +
              '  </div>' +
              '  <div style="font-size:11.5px;color:#166534;line-height:1.45;">' +
              '    <strong>Attribution Weight:</strong> 50% Supervised ML Predictive Modeling (Adaptive Category &amp; Daily Schedule Regression) + 50% Authentic LMS Quiz Evidence (Question-Level Weakness Diagnosis).' +
              '  </div>' +
              '</div>';
    }

    // ML Attribution & CHED Verification Box
    html += '<div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:10px 14px;margin-bottom:14px;font-size:12px;color:#334155;">' +
            '  <div style="line-height:1.45;margin-bottom:6px;"><strong>Evidence Basis:</strong> ' + $('<div>').text(p.reason || p.why_low || 'Based on authentic student quiz performance.').html() + '</div>';
    if (hasChed) {
      html += '  <div style="background:#fff;border:1px solid #e2e8f0;border-radius:8px;padding:8px 12px;margin-top:6px;font-size:11.5px;color:#334155;">' +
              '    <div style="font-weight:700;color:#1e3a8a;margin-bottom:2px;"><i class="fa fa-bookmark" style="color:#2563eb;"></i> CHED Curriculum Standard: ' + $('<div>').text(ched.competency_code + ' — ' + (ched.competency_title || '')).html() + '</div>' +
              '    <div style="color:#475569;line-height:1.4;"><strong>Learning Outcome:</strong> ' + $('<div>').text(ched.learning_outcome || '').html() + '</div>';
      if (ched.primary_resource) {
        var pres = ched.primary_resource;
        html += '    <div style="margin-top:4px;color:#0f172a;"><strong>Verified Resource:</strong> ' + $('<div>').text(pres.resource_title || '').html() +
                ' <span style="color:#64748b;">(' + $('<div>').text(pres.provider || '').html() + ')</span>' +
                (pres.recommended_practice ? ' &bull; <em>Practice: ' + $('<div>').text(pres.recommended_practice).html() + '</em>' : '') +
                '</div>';
      }
      html += '  </div>';
    } else if (ched && ched.fallback_note) {
      html += '  <div style="background:#fff;border:1px solid #e2e8f0;border-radius:8px;padding:6px 10px;margin-top:6px;font-size:11px;color:#64748b;">' +
              '    <i class="fa fa-info-circle"></i> ' + $('<div>').text(ched.fallback_note).html() +
              '  </div>';
    }
    html += '</div>';

    // Metrics Grid
    var masteryValue = (p.current_mastery === null || p.current_mastery === undefined || p.current_mastery === '')
      ? 'No quiz yet'
      : (p.current_mastery + '%');
    html += '<div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(150px, 1fr));gap:10px;margin-bottom:14px;">' +
            '  <div style="background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:10px 14px;">' +
            '    <div style="font-size:10px;font-weight:700;color:#64748b;text-transform:uppercase;"><i class="fa fa-tachometer"></i> Quiz Score</div>' +
            '    <div style="font-size:18px;font-weight:800;color:' + priClr + ';margin-top:2px;">' + masteryValue + '</div>' +
            '  </div>' +
            '  <div style="background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:10px 14px;">' +
            '    <div style="font-size:10px;font-weight:700;color:#64748b;text-transform:uppercase;"><i class="fa fa-bullseye"></i> Target Mastery</div>' +
            '    <div style="font-size:18px;font-weight:800;color:#0f172a;margin-top:2px;">' + (p.target_score || '80.0') + '%</div>' +
            '  </div>' +
            '  <div style="background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:10px 14px;">' +
            '    <div style="font-size:10px;font-weight:700;color:#64748b;text-transform:uppercase;"><i class="fa fa-arrows-h"></i> Performance Gap</div>' +
            '    <div style="font-size:18px;font-weight:800;color:#d97706;margin-top:2px;">' + (p.learning_gap || '0.0') + ' pts</div>' +
            '  </div>' +
            '  <div style="background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:10px 14px;">' +
            '    <div style="font-size:10px;font-weight:700;color:#64748b;text-transform:uppercase;"><i class="fa fa-clock-o"></i> Recommended Schedule</div>' +
            '    <div style="font-size:13px;font-weight:800;color:#0f172a;margin-top:5px;">' + (p.schedule || (p.recommended_hours + ' hrs/day, ' + p.recommended_days + ' days')) + '</div>' +
            '  </div>' +
            '</div>';

    if (p.evidence === false) {
      html += '<div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:12px 14px;margin-bottom:14px;font-size:12.5px;color:#475569;">' +
              $('<div>').text(p.why_low || 'Take a quiz in this class before a study plan is generated.').html() +
              '</div>';
    }

    // Connected Instructor Module Card
    if (p.connected_module && p.connected_module.id) {
      var cMod = p.connected_module;
      html += '<div style="background:#fff;border:1.5px solid #c7d2fe;border-radius:12px;padding:14px 16px;margin-bottom:14px;box-shadow:0 2px 8px rgba(99,102,241,0.06);display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;">' +
              '  <div style="display:flex;align-items:center;gap:12px;flex:1;min-width:260px;">' +
              '    <div style="width:42px;height:42px;border-radius:10px;background:#ede9fe;color:#4f46e5;display:flex;align-items:center;justify-content:center;font-size:20px;flex-shrink:0;">' +
              '      <i class="fa fa-book"></i>' +
              '    </div>' +
              '    <div>' +
              '      <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">' +
              '        <span style="font-size:9.5px;font-weight:800;background:#4f46e5;color:#fff;padding:2px 7px;border-radius:4px;letter-spacing:0.5px;">CONNECTED INSTRUCTOR MODULE</span>' +
              (cMod.filename ? '        <span style="font-size:11px;color:#64748b;font-weight:600;"><i class="fa fa-file-text-o"></i> ' + $('<div>').text(cMod.filename).html() + '</span>' : '') +
              '      </div>' +
              '      <div style="font-size:14px;font-weight:800;color:#0f172a;margin-top:2px;">' + $('<div>').text(cMod.title).html() + '</div>' +
              '    </div>' +
              '  </div>' +
              '  <div>' +
              '    <a href="module_view?id=' + cMod.id + '" target="_blank" style="background:#4f46e5;color:#fff;font-weight:800;font-size:12px;padding:8px 16px;border-radius:8px;text-decoration:none;display:inline-flex;align-items:center;gap:7px;box-shadow:0 2px 8px rgba(79,70,229,0.3);">' +
              '      <i class="fa fa-book"></i> Study Module Materials' +
              '    </a>' +
              '  </div>' +
              '</div>';
    }

    // Diagnostic Quiz Weak Spot Tracker
    if (p.weak_spot_analysis) {
      var ws = p.weak_spot_analysis;
      html += '<div style="background:#fff;border:1.5px solid #fed7aa;border-left:5px solid #f97316;border-radius:12px;padding:14px 16px;margin-bottom:14px;box-shadow:0 2px 8px rgba(249,115,22,0.06);">' +
              '  <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;margin-bottom:8px;">' +
              '    <div style="display:flex;align-items:center;gap:8px;">' +
              '      <div style="width:28px;height:28px;border-radius:7px;background:#ffedd5;color:#ea580c;display:flex;align-items:center;justify-content:center;font-size:13px;"><i class="fa fa-crosshairs"></i></div>' +
              '      <span style="font-size:11.5px;font-weight:800;color:#9a3412;text-transform:uppercase;letter-spacing:0.5px;">DIAGNOSTIC WEAK SPOT &amp; ASSESSMENT TRACKER</span>' +
              '    </div>' +
              '    <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">' +
              '      <span style="font-size:11px;font-weight:800;background:#ffedd5;color:#c2410c;padding:3px 9px;border-radius:99px;">Current: ' + ws.score + '%</span>' +
              '      <span style="font-size:11px;font-weight:800;background:#fef3c7;color:#b45309;padding:3px 9px;border-radius:99px;">Target: ' + ws.target + '%</span>' +
              '      <span style="font-size:11px;font-weight:800;background:#fee2e2;color:#b91c1c;padding:3px 9px;border-radius:99px;">Gap: ' + ws.gap + ' pts</span>' +
              '    </div>' +
              '  </div>' +
              '  <div style="font-size:12.5px;color:#334155;line-height:1.55;">' + $('<div>').text(ws.summary).html() + '</div>' +
              (ws.quiz_title ? '  <div style="margin-top:10px;padding-top:8px;border-top:1px dashed #fed7aa;">' +
                            '    <span style="font-size:11.5px;color:#7c2d12;font-weight:700;"><i class="fa fa-question-circle"></i> Reviewed assessment: <strong>' + $('<div>').text(ws.quiz_title).html() + '</strong>. The practice quiz is in step 3.</span>' +
                            '  </div>' : '') +
              '</div>';
    }

    // Active Recommendation Step Card
    var curStepBadge = todaysTask ? (todaysTask.step_badge || 'RECOMMENDATION STEP') : 'COMPLETED';
    var curStepNum = todaysTask ? (todaysTask.step_number || todaysTask.day_number || 1) : totalActs;
    html += '<div style="background:linear-gradient(135deg, #1e293b 0%, #0f172a 100%);color:#fff;border-radius:12px;padding:16px 20px;margin-bottom:14px;box-shadow:0 4px 14px rgba(15,23,42,0.18);border:1px solid #334155;">' +
            '  <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:6px;margin-bottom:8px;">' +
            '    <div style="display:flex;align-items:center;gap:8px;">' +
            '      <span style="font-size:10.5px;font-weight:800;letter-spacing:1px;text-transform:uppercase;background:#4f46e5;color:#fff;padding:2px 8px;border-radius:4px;"><i class="fa fa-bolt"></i> ACTIVE RECOMMENDATION STEP</span>' +
            (todaysTask ? '      <span style="font-size:10.5px;font-weight:800;background:rgba(255,255,255,0.15);color:#cbd5e1;padding:2px 8px;border-radius:4px;">' + $('<div>').text(curStepBadge).html() + '</span>' : '') +
            '    </div>' +
            (todaysTask ? '    <span style="background:rgba(255,255,255,0.15);padding:2px 10px;border-radius:99px;font-size:11px;font-weight:700;color:#e2e8f0;">Step ' + curStepNum + ' of ' + totalActs + ' &bull; ~' + todaysTask.estimated_minutes + 'm</span>' : '') +
            '  </div>';

    if (todaysTask) {
      html += '<div style="font-size:16px;font-weight:800;color:#fff;margin-bottom:5px;">' + $('<div>').text(todaysTask.title).html() + '</div>' +
              '<div style="font-size:12.5px;color:#cbd5e1;line-height:1.55;margin-bottom:12px;white-space:pre-wrap;">' + $('<div>').text(todaysTask.description).html() + '</div>' +
              '<div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">' +
              (todaysTask.module_id ? '  <a href="module_view?id=' + todaysTask.module_id + '" target="_blank" style="background:#4f46e5;color:#fff;font-weight:800;font-size:12px;padding:7px 16px;border-radius:8px;text-decoration:none;display:inline-flex;align-items:center;gap:6px;box-shadow:0 2px 6px rgba(79,70,229,0.3);"><i class="fa fa-book"></i> Read Uploaded Module</a>' : '') +
              (todaysTask.activity_type === 'REASSESSMENT' && todaysTask.quiz_id ? '  <a href="quizzes?take=' + todaysTask.quiz_id + '" style="background:#10b981;color:#fff;font-weight:800;font-size:12px;padding:7px 16px;border-radius:8px;text-decoration:none;display:inline-flex;align-items:center;gap:6px;box-shadow:0 2px 6px rgba(16,185,129,0.3);"><i class="fa fa-pencil-square-o"></i> Take Practice Quiz</a>' : '') +
              (todaysTask.practice_pct !== null && todaysTask.practice_pct !== undefined ? '  <span style="font-size:12px;font-weight:800;color:#a7f3d0;">Score: ' + todaysTask.practice_score + '/' + todaysTask.practice_total + ' (' + todaysTask.practice_pct + '%)</span>' : '') +
              '  <button type="button" onclick="toggleModalStudyPlanActivity(' + todaysTask.id + ', true, ' + classId + ', \'' + topicTitle.replace(/'/g, "\\'") + '\')" style="background:rgba(255,255,255,0.12);color:#fff;border:1px solid rgba(255,255,255,0.25);font-weight:700;font-size:12px;padding:7px 14px;border-radius:8px;cursor:pointer;display:inline-flex;align-items:center;gap:6px;"><i class="fa fa-check"></i> Mark Step Complete</button>' +
              '</div>';
    } else {
      html += '<div style="font-size:15px;font-weight:800;color:#a7f3d0;">🎉 All Learning Recommendation Steps Completed!</div>' +
              '<div style="font-size:12px;color:#cbd5e1;margin-top:3px;">Your study sequence is complete. Take the post-assessment quiz to verify mastery gain.</div>';
    }
    html += '</div>';

    // Machine Learning Recommendation Steps List
    html += '<div style="background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:14px 16px;margin-bottom:14px;">' +
            '  <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:10px;">' +
            '    <div style="font-size:11px;font-weight:800;color:#475569;text-transform:uppercase;letter-spacing:0.5px;"><i class="fa fa-tasks" style="color:#6366f1;"></i> ML Recommendation Steps (Connected to Uploaded Modules &amp; Quizzes)</div>' +
            '    <div style="font-size:11.5px;font-weight:700;color:#0f172a;">Progress: <strong>' + doneActs + '/' + totalActs + ' (' + compRate + '%)</strong></div>' +
            '  </div>' +
            '  <div style="width:100%;height:6px;background:#e2e8f0;border-radius:99px;overflow:hidden;margin-bottom:12px;">' +
            '    <div style="width:' + compRate + '%;height:100%;background:linear-gradient(90deg, #6366f1, #10b981);"></div>' +
            '  </div>' +
            '  <div style="display:flex;flex-direction:column;gap:8px;">';

    for (var j = 0; j < activities.length; j++) {
      var act = activities[j];
      var isDone = !!act.completed;
      var sBadge = act.step_badge || 'STEP ' + (act.step_number || (j + 1));
      var badgeClr = act.activity_type === 'MODULE_REVIEW' ? '#4f46e5' : (act.activity_type === 'REASSESSMENT' ? '#059669' : '#d97706');
      var badgeBg = act.activity_type === 'MODULE_REVIEW' ? '#ede9fe' : (act.activity_type === 'REASSESSMENT' ? '#d1fae5' : '#fef3c7');
      var earlierStepsDone = true;
      for (var prev = 0; prev < j; prev++) {
        if (!activities[prev].completed) earlierStepsDone = false;
      }
      var practiceReady = act.activity_type === 'REASSESSMENT' && act.quiz_id && earlierStepsDone;
      var scoreLabel = (act.practice_pct !== null && act.practice_pct !== undefined)
        ? '<span style="font-size:10.5px;font-weight:800;color:#047857;background:#ecfdf5;border:1px solid #a7f3d0;border-radius:4px;padding:3px 8px;">Score: ' + act.practice_score + '/' + act.practice_total + ' (' + act.practice_pct + '%)</span>'
        : '';

      html += '    <div style="display:flex;align-items:center;gap:10px;padding:9px 12px;border-radius:8px;background:' + (isDone ? '#f8fafc' : '#f1f5f9') + ';border:1px solid #e2e8f0;opacity:' + (isDone ? '0.75' : '1') + ';">' +
              '      <input type="checkbox" ' + (isDone ? 'checked' : '') + ' onchange="toggleModalStudyPlanActivity(' + act.id + ', this.checked, ' + classId + ', \'' + topicTitle.replace(/'/g, "\\'") + '\')" style="width:16px;height:16px;cursor:pointer;accent-color:#4f46e5;">' +
              '      <div style="flex:1;">' +
              '        <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">' +
              '          <strong style="font-size:12.5px;color:#0f172a;text-decoration:' + (isDone ? 'line-through' : 'none') + ';">' + $('<div>').text(act.title).html() + '</strong>' +
              '          <span style="font-size:9.5px;font-weight:800;background:' + badgeBg + ';color:' + badgeClr + ';padding:2px 6px;border-radius:4px;">' + $('<div>').text(sBadge).html() + '</span>' +
              '          <span style="font-size:10.5px;color:#64748b;"><i class="fa fa-clock-o"></i> ~' + act.estimated_minutes + 'm</span>' +
              '        </div>' +
              '        <div style="font-size:11px;color:#475569;margin-top:2px;white-space:pre-wrap;">' + $('<div>').text(act.description).html() + '</div>' +
              '      </div>' +
              '      <div style="display:flex;align-items:center;gap:6px;">' +
              (act.module_id && act.activity_type !== 'REASSESSMENT' ? '        <a href="module_view?id=' + act.module_id + '" target="_blank" style="font-size:10.5px;font-weight:700;color:#4f46e5;text-decoration:none;padding:3px 8px;background:#fff;border:1px solid #c7d2fe;border-radius:4px;"><i class="fa fa-book"></i> Module</a>' : '') +
              (practiceReady ? '        <a href="quizzes?take=' + act.quiz_id + '" style="font-size:10.5px;font-weight:700;color:#059669;text-decoration:none;padding:3px 8px;background:#fff;border:1px solid #a7f3d0;border-radius:4px;"><i class="fa fa-pencil"></i> Quiz</a>' : '') +
              (act.activity_type === 'REASSESSMENT' && act.quiz_id && !earlierStepsDone ? '        <span style="font-size:10.5px;font-weight:700;color:#94a3b8;padding:3px 8px;background:#fff;border:1px solid #e2e8f0;border-radius:4px;">Finish earlier steps first</span>' : '') +
              scoreLabel +
              '      </div>' +
              '    </div>';
    }
    html += '  </div>' +
            '</div>';

    // Outcome Evaluation
    var prevOut = p.previous_outcome;
    if (prevOut) {
      var pImp = parseFloat(prevOut.improvement || 0);
      var impSign = pImp >= 0 ? '+' + pImp : '' + pImp;
      var impClr = pImp >= 10 ? '#16a34a' : (pImp > 0 ? '#d97706' : '#dc2626');
      var impBg = pImp >= 10 ? '#f0fdf4' : (pImp > 0 ? '#fffbeb' : '#fef2f2');

      html += '<div style="background:' + impBg + ';border:1.5px solid #bbf7d0;border-radius:10px;padding:12px 16px;margin-bottom:14px;">' +
              '  <div style="font-size:11px;font-weight:800;color:#15803d;letter-spacing:0.5px;text-transform:uppercase;margin-bottom:6px;"><i class="fa fa-bar-chart"></i> Measured Learning Gain (Pre vs Post Assessment)</div>' +
              '  <div style="display:flex;align-items:center;gap:16px;flex-wrap:wrap;">' +
              '    <div><span style="font-size:10px;color:#64748b;font-weight:700;">PRE:</span> <strong style="font-size:15px;color:#334155;">' + prevOut.pre_score + '%</strong></div>' +
              '    <div style="color:#94a3b8;">&rarr;</div>' +
              '    <div><span style="font-size:10px;color:#64748b;font-weight:700;">POST:</span> <strong style="font-size:15px;color:#0f172a;">' + prevOut.post_score + '%</strong></div>' +
              '    <div><span style="font-size:10px;color:#64748b;font-weight:700;">GAIN:</span> <strong style="font-size:15px;color:' + impClr + ';">' + impSign + ' pts</strong></div>' +
              '    <span style="background:#fff;border:1px solid #cbd5e1;padding:2px 8px;border-radius:99px;font-size:10.5px;font-weight:800;">' + (prevOut.learning_gain || 'MODERATE') + '</span>' +
              '  </div>' +
              '</div>';
    }

    // Adaptive Recommendation
    var adaptRec = p.adaptive_recommendation;
    if (adaptRec && adaptRec.message) {
      html += '<div style="background:#fff;border:1px solid #c7d2fe;border-left:4px solid #6366f1;border-radius:10px;padding:10px 14px;">' +
              '  <div style="font-size:11.5px;color:#4f46e5;font-weight:800;text-transform:uppercase;margin-bottom:3px;"><i class="fa fa-forward"></i> Next Adaptive Progression: ' + (adaptRec.category || 'NEXT_STEP') + '</div>' +
              '  <div style="font-size:12px;color:#334155;line-height:1.45;">' + $('<div>').text(adaptRec.message).html() + '</div>' +
              '</div>';
    }

    $('#topicStudyPlanModalBody').html(html);
  }).fail(function() {
    $('#topicStudyPlanModalBody').html(
      '<div class="alert alert-danger" style="margin:10px 0;border-radius:8px;">' +
      '  <i class="fa fa-exclamation-triangle"></i> Network or server error loading study plan.' +
      '</div>'
    );
  });
}

// Toggle Modal Study Plan Activity Completion
function toggleModalStudyPlanActivity(actId, isChecked, classId, topicTitle) {
  var url = TOPIC_ANALYTICS_HANDLER_URL || '../shared/topic_analytics_handler.php';
  $.post(url, {
    action: 'toggle_activity',
    activity_id: actId,
    completed: isChecked ? 1 : 0
  }, function(res) {
    if (res && res.success) {
      openClassTopicStudyPlan(classId, topicTitle);
    } else {
      alert(res && res.msg ? res.msg : 'Error updating activity status.');
    }
  }, 'json');
}

// Real-time Live Class Banner Check (Connection-Adaptive Polling)
function checkLiveSessions() {
  $.getJSON('dashboard.php', {action: 'get_live_sessions'}, function(sessions){
    var html = '';
    if(sessions && sessions.length > 0){
      sessions.forEach(function(ls){
        html += '<div class="live-banner">'
             +  '  <div class="live-dot"></div>'
             +  '  <div style="flex:1;">'
             +  '    <div style="font-size:13px;font-weight:700;color:#fff;">🔴 Live Class Now</div>'
             +  '    <div style="font-size:12px;color:rgba(255,255,255,.85);">' + ls.title + ' &mdash; ' + ls.class_name + '</div>'
             +  '  </div>'
             +  '  <a href="live_class?id=' + ls.class_id + '" style="background:rgba(255,255,255,.2);color:#fff;padding:7px 16px;border-radius:8px;font-size:12px;font-weight:700;text-decoration:none;border:1px solid rgba(255,255,255,.3);">'
             +  '    <i class="fa fa-sign-in"></i> Join Now'
             +  '  </a>'
             +  '</div>';
      });
    }
    $('#liveBannerContainer').html(html);
  }).always(function() {
    var delay = 10000;
    if (window.CenNetwork && window.CenNetwork.tier === 'slow') {
      delay = 28000;
    } else if (window.CenNetwork && window.CenNetwork.tier === 'moderate') {
      delay = 18000;
    }
    setTimeout(checkLiveSessions, delay);
  });
}
setTimeout(checkLiveSessions, 5000);

// Forward mouse wheel from pinned Profile Hero to scrollable dashboard content
(function(){
  var heroPinned = document.querySelector('.sd-hero-pinned');
  var sdScroll = document.getElementById('sdContentScroll');
  if (heroPinned && sdScroll) {
    heroPinned.addEventListener('wheel', function(e) {
      sdScroll.scrollTop += e.deltaY;
    }, { passive: true });
  }
})();
</script>
</body>
</html>
