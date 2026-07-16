<?php
include '../includes/session.php';
include '../includes/conn.php';
include '../shared/analytics_engine.php';

$class_id = intval($_GET['id'] ?? 0);
$tab      = $_GET['tab'] ?? 'materials';
if($tab === 'topic_analytics') {
    $tab = 'performance';
}
$uc       = $conn->real_escape_string($user['user_code']);
$role     = strtoupper($user['user_group']);

if(!$class_id){ header('location: '.($role==='TEACHER'?'../teacher/dashboard.php':'../student/dashboard.php')); exit; }

$cq = $conn->query("SELECT c.*, u.first_name AS tf, u.last_name AS tl FROM classes c LEFT JOIN users u ON c.teacher_code=u.user_code WHERE c.id=$class_id AND EXISTS (SELECT 1 FROM class_members WHERE class_id=$class_id AND user_code='$uc')");
if($cq->num_rows === 0){ die('Access denied.'); }
$class     = $cq->fetch_assoc();
$isTeacher = ($role === 'TEACHER' && $class['teacher_code'] === $user['user_code']);

// Get performance data if teacher
$students = [];
$onTrack = 0; $attention = 0; $atRisk = 0; $highRisk = 0; $total = 0; $avgScore = 0;
if($isTeacher){
    $students = cenlearn_class_analytics($conn, $class_id);
    $total = count($students);
    $onTrack = count(array_filter($students, fn($s) => $s['level']==='on_track'));
    $attention = count(array_filter($students, fn($s) => $s['level']==='attention'));
    $atRisk = count(array_filter($students, fn($s) => $s['level']==='at_risk'));
    $highRisk = count(array_filter($students, fn($s) => $s['level']==='high_risk'));
    $avgScore = $total > 0 ? round(array_sum(array_column($students,'score')) / $total) : 0;
}

// ── Materials ──────────────────────────────────────────────────────────────
$mq = $conn->query("SELECT * FROM class_modules WHERE class_id=$class_id ORDER BY uploaded_at DESC");
$modules = [];
while($m = $mq->fetch_assoc()) $modules[] = $m;

// ── Ensure classwork tables exist ─────────────────────────────────────────
$conn->query("CREATE TABLE IF NOT EXISTS `assignments` (`id` int(11) NOT NULL AUTO_INCREMENT,`class_id` int(11) NOT NULL,`teacher_code` varchar(50) NOT NULL,`title` varchar(200) NOT NULL,`instructions` text DEFAULT NULL,`points` int(11) DEFAULT 100,`due_date` datetime DEFAULT NULL,`created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY (`id`),KEY `class_id` (`class_id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$conn->query("CREATE TABLE IF NOT EXISTS `assignment_submissions` (`id` int(11) NOT NULL AUTO_INCREMENT,`assignment_id` int(11) NOT NULL,`student_code` varchar(50) NOT NULL,`file_name` varchar(255) DEFAULT NULL,`original_name` varchar(255) DEFAULT NULL,`file_size` int(11) DEFAULT NULL,`remarks` text DEFAULT NULL,`grade` decimal(5,2) DEFAULT NULL,`submitted_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY (`id`),UNIQUE KEY `assign_student` (`assignment_id`,`student_code`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$conn->query("CREATE TABLE IF NOT EXISTS `quizzes` (`id` int(11) NOT NULL AUTO_INCREMENT,`class_id` int(11) NOT NULL,`teacher_code` varchar(50) NOT NULL,`title` varchar(200) NOT NULL,`instructions` text DEFAULT NULL,`time_limit` int(11) DEFAULT NULL,`due_date` datetime DEFAULT NULL,`is_active` tinyint(1) DEFAULT 1,`created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY (`id`),KEY `class_id` (`class_id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$conn->query("CREATE TABLE IF NOT EXISTS `quiz_questions` (`id` int(11) NOT NULL AUTO_INCREMENT,`quiz_id` int(11) NOT NULL,`question_text` text NOT NULL,`question_type` varchar(30) NOT NULL DEFAULT 'multiple_choice',`options` text DEFAULT NULL,`correct_answer` text DEFAULT NULL,`points` int(11) DEFAULT 1,PRIMARY KEY (`id`),KEY `quiz_id` (`quiz_id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$conn->query("CREATE TABLE IF NOT EXISTS `quiz_submissions` (`id` int(11) NOT NULL AUTO_INCREMENT,`quiz_id` int(11) NOT NULL,`student_code` varchar(50) NOT NULL,`answers` text DEFAULT NULL,`score` decimal(5,2) DEFAULT NULL,`total_points` int(11) DEFAULT NULL,`submitted_at` datetime DEFAULT NULL,PRIMARY KEY (`id`),UNIQUE KEY `quiz_student` (`quiz_id`,`student_code`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

// ── Assignments ────────────────────────────────────────────────────────────
$assignments = [];
$aq = $conn->query("SELECT a.*, (SELECT COUNT(*) FROM assignment_submissions WHERE assignment_id=a.id) AS sub_count FROM assignments a WHERE a.class_id=$class_id ORDER BY a.created_at DESC");
if($aq) while($a = $aq->fetch_assoc()) $assignments[] = $a;

// ── Quizzes ────────────────────────────────────────────────────────────────
$quizzes = [];
$qq = $conn->query("SELECT q.*, (SELECT COUNT(*) FROM quiz_questions WHERE quiz_id=q.id) AS q_count, (SELECT COUNT(*) FROM quiz_submissions WHERE quiz_id=q.id) AS sub_count FROM quizzes q WHERE q.class_id=$class_id ORDER BY q.created_at DESC");
if($qq) while($q = $qq->fetch_assoc()) $quizzes[] = $q;

// ── Student submission status ──────────────────────────────────────────────
$myAssignSubs = []; $myQuizSubs = [];
if(!$isTeacher){
    $as = $conn->query("SELECT assignment_id, grade FROM assignment_submissions WHERE student_code='$uc'");
    if($as) while($r = $as->fetch_assoc()) $myAssignSubs[$r['assignment_id']] = $r;
    $qs2 = $conn->query("SELECT quiz_id, score, total_points FROM quiz_submissions WHERE student_code='$uc'");
    if($qs2) while($r = $qs2->fetch_assoc()) $myQuizSubs[$r['quiz_id']] = $r;
}

function fmtSize($b){ if($b>=1048576) return round($b/1048576,1).' MB'; if($b>=1024) return round($b/1024,1).' KB'; return $b.' B'; }
function fileIcon($name){
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $map = ['pdf'=>['fa-file-pdf-o','#ef4444','#fef2f2'],'doc'=>['fa-file-word-o','#2563eb','#eff6ff'],'docx'=>['fa-file-word-o','#2563eb','#eff6ff'],'ppt'=>['fa-file-powerpoint-o','#ea580c','#fff7ed'],'pptx'=>['fa-file-powerpoint-o','#ea580c','#fff7ed'],'xls'=>['fa-file-excel-o','#16a34a','#f0fdf4'],'xlsx'=>['fa-file-excel-o','#16a34a','#f0fdf4'],'zip'=>['fa-file-archive-o','#7c3aed','#f5f3ff'],'png'=>['fa-file-image-o','#0891b2','#ecfeff'],'jpg'=>['fa-file-image-o','#0891b2','#ecfeff'],'jpeg'=>['fa-file-image-o','#0891b2','#ecfeff'],'txt'=>['fa-file-text-o','#64748b','#f8fafc']];
    return $map[$ext] ?? ['fa-file-o','#94a3b8','#f8fafc'];
}

$accent    = $isTeacher ? '#10b981' : '#1792bb';
$accentDk  = $isTeacher ? '#059669' : '#0f5f80';
$accentRgb = $isTeacher ? '16,185,129' : '23,146,187';
$theme     = $isTeacher ? 'theme-green' : 'theme-blue';
$dashLink  = $isTeacher ? '../teacher/dashboard.php' : '../student/dashboard.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>CenLearn — <?php echo htmlspecialchars($class['class_name']); ?></title>
  <link rel="stylesheet" href="../bower_components/bootstrap/dist/css/bootstrap.min.css">
  <link rel="stylesheet" href="../bower_components/font-awesome/css/font-awesome.min.css">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="../dist/css/cenlearn.css">
  <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
  <script src="../bower_components/jquery/dist/jquery.min.js"></script>
  <script src="../bower_components/bootstrap/dist/js/bootstrap.min.js"></script>
  <script>
    var CLASS_ID = <?php echo $class_id; ?>;
    
    function openModal(id){ document.getElementById(id).classList.add('open'); }
    function closeModal(id){ document.getElementById(id).classList.remove('open'); }
    function openSidebar(){ document.getElementById('sidebar').classList.add('open'); document.getElementById('sidebarOverlay').classList.add('active'); }
    function closeSidebar(){ document.getElementById('sidebar').classList.remove('open'); document.getElementById('sidebarOverlay').classList.remove('active'); }
    document.addEventListener('DOMContentLoaded', function(){
      document.querySelectorAll('.cv-modal-overlay').forEach(function(el){
        el.addEventListener('click', function(e){ if(e.target===el) el.classList.remove('open'); });
      });
    });
    
    function showAlert(elId, type, msg){
      var el = document.getElementById(elId);
      if(!el) return;
      var ic = type==='success'?'check-circle':'exclamation-circle';
      el.style.cssText = 'padding:10px 13px;border-radius:9px;font-size:12px;display:flex;align-items:flex-start;gap:8px;margin-top:12px;'+(type==='success'?'background:#f0fdf4;color:#166534;border:1px solid #bbf7d0;':'background:#fef2f2;color:#991b1b;border:1px solid #fecaca;');
      el.innerHTML = '<i class="fa fa-'+ic+'"></i> <span>'+msg+'</span>';
      el.style.display = 'flex';
    }
    
    function showImportAlert(type, msg){
      showAlert('importAlert', type, msg);
    }
  </script>
  <style>
    html,body{margin:0;padding:0;overflow-x:hidden;}
    .cv-cover { height:210px;position:relative;overflow:hidden;background:linear-gradient(135deg,<?php echo $accent;?> 0%,<?php echo $accentDk;?> 100%); }
    .cv-cover-dots { position:absolute;inset:0;opacity:.07;background-image:radial-gradient(circle,#fff 1.5px,transparent 1.5px);background-size:26px 26px; }
    .cv-cover-fade { position:absolute;inset:0;background:linear-gradient(to bottom,transparent 30%,rgba(0,0,0,.3) 100%); }
    .cv-cover-inner { position:absolute;bottom:0;left:0;right:0;padding:0 40px 26px;display:flex;align-items:flex-end;justify-content:space-between;gap:20px; }
    .cv-cover-left h1 { color:#fff;font-size:28px;font-weight:800;margin:0 0 6px;text-shadow:0 2px 8px rgba(0,0,0,.2);line-height:1.2; }
    .cv-cover-meta { display:flex;align-items:center;gap:6px;flex-wrap:wrap; }
    .cv-meta-pill { display:inline-flex;align-items:center;gap:5px;background:rgba(0,0,0,.22);color:rgba(255,255,255,.92);padding:4px 11px;border-radius:99px;font-size:11px;font-weight:600;backdrop-filter:blur(4px); }
    .cv-meta-pill i { font-size:10px;opacity:.8; }
    .cv-code-badge { display:inline-block;background:rgba(255,255,255,.18);border:1.5px solid rgba(255,255,255,.35);color:#fff;padding:8px 20px;border-radius:99px;font-size:17px;font-weight:800;letter-spacing:5px;font-family:monospace;backdrop-filter:blur(6px); }

    /* Toolbar */
    .cv-toolbar { background:#fff;border-bottom:1px solid #e2e8f0;padding:0 40px;height:54px;display:flex;align-items:center;justify-content:space-between;position:sticky;top:0;z-index:50; }
    .cv-toolbar-left { display:flex;align-items:center;gap:4px; }
    .cv-tab { display:inline-flex;align-items:center;gap:7px;padding:6px 14px;border-radius:8px;font-size:13px;font-weight:600;color:#64748b;text-decoration:none;border:none;background:transparent;cursor:pointer;transition:background .15s,color .15s; }
    .cv-tab:hover { background:#f1f5f9;color:#0f172a;text-decoration:none; }
    .cv-tab.active { background:rgba(<?php echo $accentRgb;?>,.1);color:<?php echo $accentDk;?>; }
    .cv-tab i { font-size:13px; }
    .cv-toolbar-right { display:flex;align-items:center;gap:8px; }

    /* Content */
    .cv-content { padding:28px 40px 48px;max-width:1400px; }
    .cv-section-hdr { display:flex;align-items:center;justify-content:space-between;margin-bottom:16px; }

    /* Analytics styles */
    .an-hero{background:linear-gradient(135deg,#0a1f0f 0%,#10b981 100%);border-radius:20px;padding:26px 32px;margin-bottom:26px;position:relative;overflow:hidden;display:flex;align-items:center;justify-content:space-between;gap:20px;min-height:120px;}
    .an-hero::before{content:'';position:absolute;top:-50px;right:-50px;width:220px;height:220px;border-radius:50%;background:rgba(255,255,255,.05);}
    .an-hero::after{content:'';position:absolute;bottom:-60px;right:100px;width:160px;height:160px;border-radius:50%;background:rgba(255,255,255,.04);}
    .an-hero-text h2{color:#fff;font-size:22px;font-weight:800;margin:0 0 6px;}
    .an-hero-text p{color:rgba(255,255,255,.65);font-size:13px;margin:0;}
    .an-hero-icon{width:64px;height:64px;border-radius:18px;background:rgba(255,255,255,.12);display:flex;align-items:center;justify-content:center;flex-shrink:0;position:relative;z-index:1;}
    .an-hero-icon i{font-size:26px;color:#fff;}
    .summary-grid{display:grid;grid-template-columns:repeat(5,1fr);gap:14px;margin-bottom:26px;}
    @media(max-width:1200px){.summary-grid{grid-template-columns:repeat(3,1fr);}}
    @media(max-width:768px){.summary-grid{grid-template-columns:repeat(2,1fr);}}
    @media(max-width:480px){.summary-grid{grid-template-columns:1fr;}}
    .sum-card{background:#fff;border:1px solid #e2e8f0;border-radius:16px;padding:18px 16px;text-align:center;transition:box-shadow .2s,transform .2s;min-height:110px;}
    .sum-card:hover{box-shadow:0 6px 20px rgba(0,0,0,.08);transform:translateY(-2px);}
    .sum-card .sc-num{font-size:32px;font-weight:800;line-height:1;margin-bottom:4px;}
    .sum-card .sc-lbl{font-size:11px;font-weight:600;color:#64748b;text-transform:uppercase;letter-spacing:.5px;}
    .sum-card .sc-bar{height:4px;border-radius:99px;margin-top:10px;}
    .an-grid{display:grid;grid-template-columns:1fr 340px;gap:20px;align-items:start;}
    @media(max-width:992px){.an-grid{grid-template-columns:1fr;}}
    .an-card{background:#fff;border:1px solid #e2e8f0;border-radius:18px;overflow:hidden;}
    .an-card-hdr{padding:16px 20px;border-bottom:1px solid #f1f5f9;display:flex;align-items:center;justify-content:space-between;}
    .an-card-hdr h4{font-size:14px;font-weight:700;color:#0f172a;margin:0;display:flex;align-items:center;gap:8px;}
    .stu-table{width:100%;border-collapse:collapse;}
    .stu-table th{padding:10px 16px;font-size:11px;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:.5px;border-bottom:1px solid #f1f5f9;text-align:left;background:#fafbfc;}
    .stu-table td{padding:12px 16px;border-bottom:1px solid #f8fafc;font-size:13px;vertical-align:middle;}
    .stu-table tr:last-child td{border-bottom:none;}
    .stu-table tr:hover td{background:#f8fafc;}
    .stu-name{font-weight:600;color:#0f172a;}
    .stu-id{font-size:11px;color:#94a3b8;font-family:monospace;}
    .risk-badge{display:inline-flex;align-items:center;gap:5px;padding:4px 11px;border-radius:99px;font-size:11px;font-weight:700;}
    .score-wrap{display:flex;align-items:center;gap:8px;}
    .score-bar-bg{flex:1;height:6px;background:#f1f5f9;border-radius:99px;overflow:hidden;min-width:60px;}
    .score-bar-fill{height:100%;border-radius:99px;transition:width .5s;}
    .score-num{font-size:12px;font-weight:700;min-width:28px;text-align:right;}
    .detail-btn{background:none;border:none;color:#94a3b8;cursor:pointer;padding:4px 6px;border-radius:6px;font-size:12px;transition:all .15s;}
    .detail-btn:hover{background:#f1f5f9;color:#1792bb;}
    .breakdown-panel{display:none;background:#f8fafc;border-top:1px solid #f1f5f9;padding:14px 16px;}
    .breakdown-panel.open{display:block;}
    .bd-row{display:flex;align-items:center;gap:10px;margin-bottom:8px;}
    .bd-row:last-child{margin-bottom:0;}
    .bd-label{font-size:11px;font-weight:600;color:#475569;min-width:140px;}
    .bd-bar-bg{flex:1;height:5px;background:#e2e8f0;border-radius:99px;overflow:hidden;}
    .bd-bar-fill{height:100%;border-radius:99px;}
    .bd-val{font-size:11px;font-weight:700;min-width:36px;text-align:right;}
    .chart-wrap{padding:20px;min-height:260px;}
    .an-empty{text-align:center;padding:60px 24px;color:#94a3b8;}
    .an-empty i{font-size:36px;opacity:.3;display:block;margin-bottom:12px;}
    .an-empty p{font-size:13px;margin:0;}

    /* Mobile table responsiveness */
    @media(max-width:768px){
      .stu-table thead{display:none;}
      .stu-table tr{display:block;padding:12px 0;border-bottom:1px solid #f1f5f9;}
      .stu-table tr:last-child{border-bottom:none;}
      .stu-table td{display:flex;align-items:center;justify-content:space-between;padding:6px 16px;border-bottom:none;}
      .stu-table td::before{content:attr(data-label);font-size:11px;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:.5px;margin-right:12px;}
    }

    .cv-section-hdr h2 { font-size:15px;font-weight:700;color:#0f172a;margin:0;display:flex;align-items:center;gap:8px; }
    .cv-section-hdr h2 i { color:<?php echo $accent;?>;font-size:14px; }

    /* Module cards */
    .mod-grid { display:flex;flex-direction:column;gap:8px; }
    .mod-card { background:#fff;border:1px solid #e8edf2;border-radius:14px;display:flex;align-items:center;gap:16px;padding:16px 20px;transition:box-shadow .18s,border-color .18s,transform .18s; }
    .mod-card:hover { border-color:rgba(<?php echo $accentRgb;?>,.3);box-shadow:0 4px 20px rgba(<?php echo $accentRgb;?>,.1);transform:translateY(-1px); }
    .mod-card-icon { width:48px;height:48px;border-radius:12px;flex-shrink:0;display:flex;align-items:center;justify-content:center; }
    .mod-card-icon i { font-size:22px; }
    .mod-card-body { flex:1;min-width:0; }
    .mod-card-title { font-size:14px;font-weight:700;color:#0f172a;margin:0 0 4px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis; }
    .mod-card-meta { display:flex;align-items:center;gap:14px;flex-wrap:wrap; }
    .mod-card-meta span { font-size:11px;color:#94a3b8;font-weight:500;display:flex;align-items:center;gap:4px; }
    .mod-card-actions { display:flex;align-items:center;gap:8px;flex-shrink:0; }
    .btn-download { display:inline-flex;align-items:center;gap:6px;padding:8px 16px;border-radius:9px;font-size:12px;font-weight:700;font-family:'Inter',sans-serif;text-decoration:none;border:none;cursor:pointer;background:rgba(<?php echo $accentRgb;?>,.1);color:<?php echo $accentDk;?>;transition:background .15s; }
    .btn-download:hover { background:rgba(<?php echo $accentRgb;?>,.2);text-decoration:none;color:<?php echo $accentDk;?>; }
    .btn-icon-del { display:inline-flex;align-items:center;justify-content:center;width:34px;height:34px;border-radius:9px;background:#fef2f2;color:#dc2626;border:none;cursor:pointer;font-size:13px;transition:background .15s;text-decoration:none; }
    .btn-icon-del:hover { background:#fee2e2;color:#dc2626;text-decoration:none; }

    /* Classwork cards */
    .cw-grid { display:flex;flex-direction:column;gap:10px; }
    .cw-card { background:#fff;border:1px solid #e8edf2;border-radius:14px;overflow:hidden;transition:box-shadow .18s,transform .18s; }
    .cw-card:hover { box-shadow:0 4px 20px rgba(0,0,0,.07);transform:translateY(-1px); }
    .cw-card-top { padding:16px 20px;display:flex;align-items:flex-start;gap:14px; }
    .cw-type-badge { width:40px;height:40px;border-radius:10px;flex-shrink:0;display:flex;align-items:center;justify-content:center; }
    .cw-type-badge i { font-size:18px;color:#fff; }
    .cw-card-info { flex:1;min-width:0; }
    .cw-card-title { font-size:14px;font-weight:700;color:#0f172a;margin:0 0 4px; }
    .cw-card-meta { display:flex;align-items:center;gap:12px;flex-wrap:wrap; }
    .cw-card-meta span { font-size:11px;color:#94a3b8;display:flex;align-items:center;gap:4px; }
    .cw-card-actions { display:flex;align-items:center;gap:8px;flex-shrink:0; }
    .cw-card-footer { padding:10px 20px;background:#f8fafc;border-top:1px solid #f1f5f9;display:flex;align-items:center;justify-content:space-between; }
    .cw-card-footer span { font-size:11px;color:#94a3b8;font-weight:500; }

    /* Status badges */
    .status-pill { display:inline-flex;align-items:center;gap:5px;padding:4px 10px;border-radius:99px;font-size:11px;font-weight:700; }
    .status-submitted { background:#dcfce7;color:#166534; }
    .status-pending   { background:#fef3c7;color:#92400e; }
    .status-graded    { background:#dbeafe;color:#1d4ed8; }
    .status-done      { background:#ede9fe;color:#5b21b6; }
    .status-open      { background:#dcfce7;color:#166534; }
    .status-closed    { background:#fee2e2;color:#991b1b; }

    /* Empty */
    .cv-empty { background:#fff;border:1px solid #e8edf2;border-radius:16px;padding:56px 24px;text-align:center; }
    .cv-empty-ring { width:72px;height:72px;border-radius:50%;margin:0 auto 16px;background:linear-gradient(135deg,rgba(<?php echo $accentRgb;?>,.12),rgba(<?php echo $accentRgb;?>,.04));border:2px dashed rgba(<?php echo $accentRgb;?>,.25);display:flex;align-items:center;justify-content:center; }
    .cv-empty-ring i { font-size:26px;color:rgba(<?php echo $accentRgb;?>,.5); }
    .cv-empty h3 { font-size:16px;font-weight:700;color:#374151;margin:0 0 6px; }
    .cv-empty p  { font-size:13px;color:#94a3b8;margin:0 0 20px; }

    /* Action buttons */
    .btn-accent { display:inline-flex;align-items:center;gap:8px;padding:10px 20px;border-radius:10px;border:none;cursor:pointer;background:linear-gradient(135deg,<?php echo $accent;?>,<?php echo $accentDk;?>);color:#fff;font-size:13px;font-weight:700;font-family:'Inter',sans-serif;box-shadow:0 4px 14px rgba(<?php echo $accentRgb;?>,.35);transition:opacity .2s,transform .1s; }
    .btn-accent:hover { opacity:.9;transform:translateY(-1px); }
    .btn-accent-sm { padding:7px 14px;font-size:12px;border-radius:8px;box-shadow:0 2px 8px rgba(<?php echo $accentRgb;?>,.25); }

    /* ── Modals shared ── */
    .cv-modal-overlay { position:fixed;inset:0;background:rgba(15,23,42,.6);display:flex;align-items:center;justify-content:center;z-index:1000;opacity:0;pointer-events:none;transition:opacity .2s;backdrop-filter:blur(4px); }
    .cv-modal-overlay.open { opacity:1;pointer-events:all; }
    .cv-modal { background:#fff;border-radius:20px;width:100%;margin:16px;box-shadow:0 28px 72px rgba(0,0,0,.25);transform:translateY(28px) scale(.96);transition:transform .22s;overflow:hidden;max-height:90vh;display:flex;flex-direction:column; }
    .cv-modal-overlay.open .cv-modal { transform:translateY(0) scale(1); }
    .cv-modal-head { padding:20px 24px;display:flex;align-items:center;justify-content:space-between;flex-shrink:0; }
    .cv-modal-head h4 { color:#fff;font-size:16px;font-weight:700;margin:0;display:flex;align-items:center;gap:9px; }
    .cv-modal-x { width:30px;height:30px;border-radius:8px;border:none;cursor:pointer;background:rgba(255,255,255,.2);color:#fff;font-size:16px;display:flex;align-items:center;justify-content:center;transition:background .15s; }
    .cv-modal-x:hover { background:rgba(255,255,255,.32); }
    .cv-modal-body { padding:24px;overflow-y:auto;flex:1; }
    .cv-modal-foot { padding:16px 24px;border-top:1px solid #f1f5f9;display:flex;justify-content:flex-end;gap:10px;flex-shrink:0; }
    .btn-modal-cancel { padding:10px 18px;background:#f1f5f9;color:#475569;border:none;border-radius:9px;font-size:13px;font-weight:600;font-family:'Inter',sans-serif;cursor:pointer;transition:background .15s; }
    .btn-modal-cancel:hover { background:#e2e8f0; }
    .btn-modal-ok { padding:10px 22px;border:none;border-radius:9px;cursor:pointer;background:linear-gradient(135deg,<?php echo $accent;?>,<?php echo $accentDk;?>);color:#fff;font-size:13px;font-weight:700;font-family:'Inter',sans-serif;display:inline-flex;align-items:center;gap:7px;box-shadow:0 3px 10px rgba(<?php echo $accentRgb;?>,.3);transition:opacity .2s; }
    .btn-modal-ok:disabled { opacity:.55;cursor:not-allowed; }

    /* Form fields */
    .cv-field { margin-bottom:16px; }
    .cv-field label { display:block;font-size:12px;font-weight:700;color:#374151;margin-bottom:6px; }
    .cv-field label .req { color:#ef4444; }
    .cv-fc { width:100%;padding:11px 14px;border:1.5px solid #e2e8f0;border-radius:10px;font-size:13px;color:#1e293b;background:#f9fafb;font-family:'Inter',sans-serif;transition:border-color .2s,box-shadow .2s;box-sizing:border-box; }
    .cv-fc:focus { outline:none;border-color:<?php echo $accent;?>;box-shadow:0 0 0 3px rgba(<?php echo $accentRgb;?>,.12);background:#fff; }
    .cv-fc::placeholder { color:#94a3b8; }
    textarea.cv-fc { resize:vertical;min-height:80px; }

    /* Quiz builder */
    .q-builder { display:flex;flex-direction:column;gap:14px; }
    .q-item { background:#fafafa;border:1px solid #e2e8f0;border-radius:14px;padding:18px; }
    .q-item-hdr { display:flex;align-items:center;justify-content:space-between;margin-bottom:12px; }
    .q-item-hdr span { font-size:13px;font-weight:700;color:#374151;display:flex;align-items:center;gap:8px; }
    .q-options { display:flex;flex-direction:column;gap:8px;margin-top:8px; }
    .q-option-row { display:flex;align-items:center;gap:8px; }
    .q-option-row input[type=text] { flex:1;padding:9px 12px;border:1.5px solid #e2e8f0;border-radius:8px;font-size:13px;font-family:'Inter',sans-serif;background:#fff;transition:border-color .15s; }
    .q-option-row input[type=text]:focus { outline:none;border-color:<?php echo $accent;?>; }
    .q-option-row input[type=text][readonly] { background:#f8fafc;color:#64748b; }
    .opt-letter { width:26px;height:26px;border-radius:7px;background:#f1f5f9;color:#64748b;font-size:11px;font-weight:700;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0; }
    .opt-correct-lbl { display:inline-flex;align-items:center;gap:5px;font-size:11px;font-weight:600;color:#64748b;white-space:nowrap;cursor:pointer;padding:6px 10px;border-radius:7px;border:1.5px solid #e2e8f0;background:#fff;transition:all .15s; }
    .opt-correct-lbl:has(input:checked) { background:#f0fdf4;border-color:#10b981;color:#166534; }
    .btn-add-opt { font-size:12px;color:<?php echo $accent;?>;background:none;border:1.5px dashed rgba(<?php echo $accentRgb;?>,.3);border-radius:8px;cursor:pointer;font-weight:600;padding:8px 14px;width:100%;margin-top:6px;transition:background .15s; }
    .btn-add-opt:hover { background:rgba(<?php echo $accentRgb;?>,.06); }
    .btn-rm-q { width:30px;height:30px;border-radius:7px;background:#fef2f2;color:#dc2626;border:none;cursor:pointer;font-size:13px;display:flex;align-items:center;justify-content:center;transition:background .15s; }
    .btn-rm-q:hover { background:#fee2e2; }

    /* Submission list */
    .sub-table { width:100%;border-collapse:collapse; }
    .sub-table th { padding:10px 14px;font-size:11px;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:.5px;background:#f8fafc;border-bottom:1px solid #e2e8f0;text-align:left; }
    .sub-table td { padding:12px 14px;font-size:13px;color:#334155;border-bottom:1px solid #f1f5f9; }
    .sub-table tbody tr:hover { background:#f8fafc; }
    .sub-table tbody tr:last-child td { border-bottom:none; }
    .grade-input { width:70px;padding:5px 8px;border:1.5px solid #e2e8f0;border-radius:7px;font-size:12px;font-family:'Inter',sans-serif;text-align:center; }
    .grade-input:focus { outline:none;border-color:<?php echo $accent;?>; }

    /* Quiz take modal */
    .quiz-q-block { background:#fff;border:1px solid #e8edf2;border-radius:14px;padding:18px;margin-bottom:12px;transition:border-color .15s; }
    .quiz-q-block:focus-within { border-color:rgba(<?php echo $accentRgb;?>,.3); }
    .quiz-q-text { font-size:14px;font-weight:600;color:#0f172a;margin-bottom:4px;line-height:1.5; }
    .quiz-q-pts  { font-size:11px;color:#94a3b8;margin-bottom:12px;display:flex;align-items:center;gap:4px; }
    /* Fullscreen quiz body — center content with max-width for readability */
    #takeQuizBody { background:#f8fafc; }
    #takeQuizBody > * { max-width:720px; margin-left:auto; margin-right:auto; }
    /* Override cv-modal-body padding for fullscreen */
    #takeQuizModal .cv-modal-body { padding:24px 20px; }
    .quiz-opt {
      display:flex;align-items:center;gap:12px;padding:11px 14px;
      border-radius:10px;border:1.5px solid #e2e8f0;background:#fafafa;
      cursor:pointer;margin-bottom:8px;transition:all .15s;font-size:13px;color:#374151;
    }
    .quiz-opt:hover { border-color:rgba(<?php echo $accentRgb;?>,.4);background:rgba(<?php echo $accentRgb;?>,.04); }
    .quiz-opt.selected { border-color:<?php echo $accent;?>;background:rgba(<?php echo $accentRgb;?>,.08);color:<?php echo $accentDk;?>; }
    .quiz-opt.selected span:first-child { background:<?php echo $accent;?>;color:#fff;border-color:<?php echo $accent;?>; }
    .quiz-tf { display:grid;grid-template-columns:1fr 1fr;gap:10px; }
    .quiz-id-input { width:100%;padding:11px 14px;border:1.5px solid #e2e8f0;border-radius:10px;font-size:13px;font-family:'Inter',sans-serif;transition:border-color .2s,box-shadow .2s;box-sizing:border-box; }
    .quiz-id-input:focus { outline:none;border-color:<?php echo $accent;?>;box-shadow:0 0 0 3px rgba(<?php echo $accentRgb;?>,.12); }
    #quizTimer { font-size:13px;font-weight:700;color:#7c3aed;background:#f5f3ff;padding:5px 12px;border-radius:8px;font-family:monospace; }
    /* Proctoring warning banner */
    #quizViolationBar { display:none;position:sticky;top:0;z-index:10;background:#fef2f2;border-bottom:2px solid #fecaca;padding:8px 16px;font-size:12px;font-weight:700;color:#991b1b;align-items:center;gap:8px; }
    #quizViolationBar.show { display:flex; }
    .violation-count { background:#ef4444;color:#fff;border-radius:99px;padding:1px 8px;font-size:11px;margin-left:4px; }

    @media(max-width:860px){ .cv-cover-inner,.cv-toolbar,.cv-content { padding-left:20px;padding-right:20px; } .cv-content { padding-top:20px; } 
      .summary-grid { grid-template-columns: repeat(3, 1fr) !important; }
      .an-grid { grid-template-columns: 1fr !important; }
    }
    @media(max-width:540px){ .cv-cover { height:170px; } .cv-cover-left h1 { font-size:20px; } .cv-cover-right { display:none; } .mod-card { flex-wrap:wrap; } 
      .summary-grid { grid-template-columns: repeat(2, 1fr) !important; gap:10px !important; }
      .sum-card { padding:12px; }
      .sum-card .sc-num { font-size:20px; }
      .sum-card .sc-lbl { font-size:10px; }
      .stu-table th, .stu-table td { padding:10px 8px; font-size:11px; }
      .stu-name { font-size:12px; }
    }
    @media(max-width:480px){ .format-grid { grid-template-columns:1fr !important; } 
      .summary-grid { grid-template-columns: 1fr !important; }
    }

    /* Quiz Creator UI Redesign */
    .quiz-split-container {
      display: grid;
      grid-template-columns: 1.15fr 0.85fr;
      gap: 20px;
      margin-top: 14px;
      height: calc(100vh - 290px);
      min-height: 480px;
    }
    @media (max-width: 991px) {
      .quiz-split-container {
        grid-template-columns: 1fr;
        height: auto;
        min-height: 0;
      }
    }
    .quiz-left-panel, .quiz-right-panel {
      display: flex;
      flex-direction: column;
      background: #fff;
      border: 1.5px solid #e2e8f0;
      border-radius: 16px;
      padding: 18px;
      box-shadow: 0 1px 3px rgba(0,0,0,.02);
      height: 100%;
      min-height: 0;
    }
    .quiz-right-panel {
      background: #f8fafc;
    }
    .quiz-info-card {
      background: #fff;
      border: 1.5px solid #e2e8f0;
      border-radius: 16px;
      padding: 16px 20px;
      box-shadow: 0 1px 3px rgba(0,0,0,.02);
      margin-bottom: 4px;
    }
    .quiz-info-fields {
      display: grid;
      grid-template-columns: 1.5fr 1fr 1.2fr 1fr;
      gap: 16px;
    }
    @media (max-width: 768px) {
      .quiz-info-fields {
        grid-template-columns: 1fr;
        gap: 12px;
      }
    }
    .quiz-check-label {
      display: flex;
      align-items: center;
      gap: 6px;
      cursor: pointer;
      font-size: 12px;
      font-weight: 600;
      color: #475569;
      background: #f1f5f9;
      padding: 4px 10px;
      border-radius: 20px;
      transition: background .15s;
    }
    .quiz-check-label input {
      width: 14px;
      height: 14px;
      accent-color: #8b5cf6;
      cursor: pointer;
      margin: 0;
    }
    .quiz-input-icon {
      position: relative;
      display: flex;
      align-items: center;
    }
    .quiz-input-icon i {
      position: absolute;
      left: 11px;
      color: #94a3b8;
      font-size: 13px;
    }
    
    /* Editor Tabs */
    .quiz-editor-tabs {
      display: flex;
      gap: 8px;
      border-bottom: 1.5px solid #e2e8f0;
      padding-bottom: 10px;
      margin-bottom: 14px;
    }
    .quiz-editor-tab {
      padding: 6px 14px;
      font-size: 13px;
      font-weight: 600;
      color: #64748b;
      cursor: pointer;
      border-radius: 8px;
      transition: all .15s;
      display: flex;
      align-items: center;
      gap: 6px;
    }
    .quiz-editor-tab.active {
      color: #6d28d9;
      background: #f5f3ff;
      box-shadow: inset 0 -2px 0 #8b5cf6;
    }
    .quiz-editor-tab.disabled {
      opacity: 0.5;
      cursor: not-allowed;
    }
    
    /* Shortcut insert buttons */
    .quiz-insert-shortcuts {
      display: flex;
      align-items: center;
      gap: 8px;
      flex-wrap: wrap;
      margin-bottom: 12px;
    }
    .quiz-shortcut-btn {
      border: none;
      padding: 5px 11px;
      font-size: 11px;
      font-weight: 700;
      border-radius: 6px;
      cursor: pointer;
      display: flex;
      align-items: center;
      gap: 5px;
      transition: transform .1s, opacity .15s;
    }
    .quiz-shortcut-btn:hover {
      opacity: 0.9;
    }
    .quiz-shortcut-btn:active {
      transform: scale(0.96);
    }
    .btn-sc-mc    { background: #ede9fe; color: #5b21b6; }
    .btn-sc-tf    { background: #dcfce7; color: #166534; }
    .btn-sc-id    { background: #fef3c7; color: #92400e; }
    .btn-sc-enum  { background: #dbeafe; color: #1d4ed8; }
    .btn-sc-mtf   { background: #fee2e2; color: #991b1b; }
    .btn-sc-essay { background: #f3f4f6; color: #374151; }

    /* Editor Layout */
    .quiz-editor-container {
      display: flex;
      flex-direction: column;
      flex: 1;
      min-height: 0;
    }
    .quiz-editor-wrapper {
      display: flex;
      border: 1.5px solid #e2e8f0;
      border-radius: 12px;
      background: #fff;
      overflow: hidden;
      flex: 1;
      margin-bottom: 6px;
      height: 250px;
    }
    .quiz-line-numbers {
      width: 36px;
      background: #f8fafc;
      border-right: 1px solid #e2e8f0;
      padding: 10px 6px 10px 0;
      text-align: right;
      font-family: monospace;
      font-size: 12px;
      line-height: 1.8;
      color: #94a3b8;
      user-select: none;
      overflow-y: hidden;
      box-sizing: border-box;
    }
    .quiz-line-numbers div {
      height: 21.6px; /* Line height match */
    }
    .quiz-textarea {
      flex: 1;
      padding: 10px 12px;
      border: none;
      outline: none;
      font-family: monospace;
      font-size: 12px;
      line-height: 1.8;
      resize: none;
      color: #334155;
      background: transparent;
      overflow-y: auto;
      box-sizing: border-box;
    }
    .quiz-textarea::placeholder {
      color: #cbd5e1;
    }
    .quiz-editor-meta {
      display: flex;
      justify-content: space-between;
      align-items: center;
      font-size: 11px;
      color: #64748b;
      padding: 0 4px;
      margin-bottom: 12px;
    }
    
    /* Info banners */
    .quiz-info-banner {
      background: #eff6ff;
      border: 1px solid #bfdbfe;
      border-radius: 10px;
      padding: 10px 14px;
      font-size: 12px;
      color: #1e40af;
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 10px;
      margin-bottom: 14px;
    }
    
    /* Left panel foot buttons */
    .quiz-left-foot {
      display: flex;
      justify-content: space-between;
      gap: 12px;
      margin-top: auto;
    }
    .btn-clear-quiz {
      background: #fff;
      color: #ef4444;
      border: 1.5px solid #fecaca;
      border-radius: 10px;
      padding: 10px 16px;
      font-size: 13px;
      font-weight: 700;
      cursor: pointer;
      display: inline-flex;
      align-items: center;
      gap: 6px;
      transition: all .15s;
    }
    .btn-clear-quiz:hover {
      background: #fee2e2;
      border-color: #fca5a5;
    }
    .btn-parse-quiz {
      background: linear-gradient(135deg,#8b5cf6,#6d28d9);
      color: #fff;
      border: none;
      border-radius: 10px;
      padding: 10px 20px;
      font-size: 13px;
      font-weight: 700;
      cursor: pointer;
      display: inline-flex;
      align-items: center;
      gap: 8px;
      box-shadow: 0 4px 12px rgba(139,92,246,.2);
      transition: all .15s;
    }
    .btn-parse-quiz:hover {
      opacity: 0.95;
      transform: translateY(-1px);
    }
    .btn-parse-quiz:active {
      transform: translateY(0);
    }
    
    /* Preview Pane styles */
    .quiz-preview-header {
      display: flex;
      justify-content: space-between;
      align-items: center;
      margin-bottom: 14px;
      border-bottom: 1.5px solid #e2e8f0;
      padding-bottom: 10px;
      flex-shrink: 0;
    }
    .quiz-preview-title {
      font-size: 14px;
      font-weight: 700;
      color: #0f172a;
      display: flex;
      align-items: center;
      gap: 6px;
    }
    .quiz-detected-badge {
      background: #dcfce7;
      color: #166534;
      padding: 4px 10px;
      border-radius: 20px;
      font-size: 11px;
      font-weight: 700;
    }
    .quiz-preview-list-scroll {
      flex: 1;
      overflow-y: auto;
      display: flex;
      flex-direction: column;
      gap: 12px;
      padding-right: 4px;
    }
    
    /* Beautiful Preview Cards */
    .quiz-preview-card {
      background: #fff;
      border: 1.5px solid #e2e8f0;
      border-radius: 12px;
      padding: 14px 16px;
      box-shadow: 0 2px 4px rgba(0,0,0,.02);
      transition: all .2s;
      position: relative;
    }
    .quiz-preview-card:hover {
      box-shadow: 0 4px 8px rgba(0,0,0,.04);
      border-color: #cbd5e1;
    }
    .card-border-mc    { border-left: 5px solid #8b5cf6; }
    .card-border-tf    { border-left: 5px solid #10b981; }
    .card-border-id    { border-left: 5px solid #f59e0b; }
    .card-border-enum  { border-left: 5px solid #3b82f6; }
    .card-border-mtf   { border-left: 5px solid #ef4444; }
    .card-border-essay { border-left: 5px solid #6b7280; }
    
    .quiz-preview-card-head {
      display: flex;
      align-items: flex-start;
      gap: 10px;
      margin-bottom: 12px;
    }
    .quiz-q-num {
      width: 22px;
      height: 22px;
      border-radius: 50%;
      color: #fff;
      font-size: 11px;
      font-weight: 800;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      flex-shrink: 0;
      margin-top: 1px;
    }
    .num-bg-mc    { background: #8b5cf6; }
    .num-bg-tf    { background: #10b981; }
    .num-bg-id    { background: #f59e0b; }
    .num-bg-enum  { background: #3b82f6; }
    .num-bg-mtf   { background: #ef4444; }
    .num-bg-essay { background: #6b7280; }
    
    .quiz-q-text {
      flex: 1;
      font-size: 13px;
      font-weight: 600;
      color: #0f172a;
      line-height: 1.5;
    }
    .quiz-card-badge {
      font-size: 10px;
      font-weight: 800;
      padding: 2px 7px;
      border-radius: 5px;
      text-transform: uppercase;
      flex-shrink: 0;
    }
    
    /* MC option list */
    .quiz-preview-options {
      display: flex;
      flex-direction: column;
      gap: 6px;
      margin-bottom: 10px;
    }
    .quiz-preview-opt {
      padding: 6px 12px;
      border-radius: 8px;
      background: #f8fafc;
      color: #475569;
      font-size: 12px;
      border: 1px solid #e2e8f0;
      display: flex;
      align-items: center;
      gap: 6px;
    }
    .quiz-preview-opt.correct {
      background: #dcfce7;
      color: #166534;
      border-color: #bbf7d0;
      font-weight: 600;
    }
    
    /* ID, Enum, MTF, Essay answers */
    .quiz-preview-answer-box {
      display: grid;
      grid-template-columns: 1fr 1fr;
      gap: 10px;
      margin-bottom: 10px;
    }
    .quiz-answer-col {
      background: #f8fafc;
      border: 1px solid #e2e8f0;
      border-radius: 8px;
      padding: 6px 10px;
    }
    .quiz-answer-col.correct {
      background: #f0fdf4;
      border-color: #bbf7d0;
      color: #166534;
    }
    .quiz-col-lbl {
      font-size: 9px;
      font-weight: 700;
      color: #94a3b8;
      margin-bottom: 2px;
      text-transform: uppercase;
    }
    .quiz-col-val {
      font-size: 12px;
      font-weight: 600;
      color: #334155;
    }
    .quiz-answer-col.correct .quiz-col-val {
      color: #166534;
    }
    
    /* Inline inputs */
    .quiz-card-inputs {
      display: flex;
      align-items: center;
      justify-content: flex-end;
      gap: 12px;
      border-top: 1px solid #f1f5f9;
      padding-top: 8px;
      margin-top: 8px;
    }
    .quiz-card-input-group {
      display: flex;
      align-items: center;
      gap: 6px;
    }
    .quiz-card-input-group label {
      font-size: 11px;
      color: #64748b;
      font-weight: 600;
      margin: 0;
    }
    .quiz-card-input-group input {
      padding: 4px 8px;
      border: 1.5px solid #e2e8f0;
      border-radius: 6px;
      font-size: 12px;
      background: #fff;
      font-family: 'Inter', sans-serif;
      box-sizing: border-box;
    }
    
    /* Preview Foot Tip banner */
    .quiz-preview-foot-banner {
      background: #f3e8ff;
      border: 1px solid #e9d5ff;
      border-radius: 10px;
      padding: 10px 14px;
      font-size: 12px;
      color: #6b21a8;
      font-weight: 600;
      display: flex;
      align-items: center;
      gap: 8px;
      margin-top: 12px;
      flex-shrink: 0;
    }
  </style>
</head>
<body>

<!-- SIDEBAR -->
<div class="cl-sidebar-overlay" id="sidebarOverlay" onclick="closeSidebar()"></div>
<aside class="cl-sidebar <?php echo $theme; ?>" id="sidebar">
  <div class="sidebar-brand">
    <div class="logo-icon" style="background:linear-gradient(135deg,<?php echo $accent;?>,<?php echo $accentDk;?>);box-shadow:0 4px 12px rgba(<?php echo $accentRgb;?>,.4);"><i class="fa fa-graduation-cap"></i></div>
    <h2>Cen<span style="color:<?php echo $accent;?>">Learn</span></h2>
    <p>Learning Management System</p>
  </div>
  <nav class="sidebar-nav">
    <div class="nav-section">Navigation</div>
    <ul style="list-style:none;margin:0;padding:0;">
      <li class="nav-item"><a href="<?php echo $dashLink;?>"><i class="fa fa-th-large"></i> Dashboard</a></li>
      <li class="nav-item <?php echo $tab==='materials'?'active':''; ?>"><a href="class_view.php?id=<?php echo $class_id;?>&tab=materials"><i class="fa fa-folder-open"></i> Materials</a></li>
      <li class="nav-item <?php echo $tab==='classwork'?'active':''; ?>"><a href="class_view.php?id=<?php echo $class_id;?>&tab=classwork"><i class="fa fa-tasks"></i> Classwork</a></li>
      <li class="nav-item"><a href="live_class.php?id=<?php echo $class_id;?>"><i class="fa fa-video-camera"></i> Live Class</a></li>
      <?php if($isTeacher): ?>
      <li class="nav-item <?php echo $tab==='performance'?'active':''; ?>"><a href="class_view.php?id=<?php echo $class_id;?>&tab=performance"><i class="fa fa-line-chart"></i> Performance &amp; Analytics</a></li>
      <li class="nav-item"><a href="class_record_detail.php?id=<?php echo $class_id;?>"><i class="fa fa-book"></i> Class Record</a></li>
      <?php endif; ?>    </ul>
  </nav>
  <div class="sidebar-footer">
    <div class="user-info">
      <div class="user-avatar" style="background:linear-gradient(135deg,<?php echo $accent;?>,<?php echo $accentDk;?>);"><i class="fa fa-user"></i></div>
      <div class="user-meta">
        <strong><?php echo htmlspecialchars($user['first_name'].' '.$user['last_name']); ?></strong>
        <span><?php echo $isTeacher ? 'Teacher' : 'Student'; ?></span>
      </div>
    </div>
    <a href="../logout.php" class="btn-signout"><i class="fa fa-sign-out"></i> Sign Out</a>
  </div>
</aside>

<!-- MAIN -->
<div class="cl-main" style="background:#f1f5f9;">

  <!-- Cover -->
  <div class="cv-cover">
    <div class="cv-cover-dots"></div>
    <div class="cv-cover-fade"></div>
    <div class="cv-cover-inner">
      <div class="cv-cover-left">
        <h1><?php echo htmlspecialchars($class['class_name']); ?></h1>
        <div class="cv-cover-meta">
          <?php if($class['subject']): ?><span class="cv-meta-pill"><i class="fa fa-book"></i><?php echo htmlspecialchars($class['subject']); ?></span><?php endif; ?>
          <?php if($class['section']): ?><span class="cv-meta-pill"><i class="fa fa-tag"></i>Section <?php echo htmlspecialchars($class['section']); ?></span><?php endif; ?>
          <?php if($class['year_level']): ?><span class="cv-meta-pill"><i class="fa fa-calendar"></i>Year <?php echo htmlspecialchars($class['year_level']); ?></span><?php endif; ?>
          <?php if($class['program_code']): ?><span class="cv-meta-pill"><i class="fa fa-university"></i><?php echo htmlspecialchars($class['program_code']); ?></span><?php endif; ?>
          <span class="cv-meta-pill"><i class="fa fa-user"></i><?php echo htmlspecialchars($class['tf'].' '.$class['tl']); ?></span>
        </div>
      </div>
      <div class="cv-cover-right"></div>
    </div>
  </div>

  <!-- Toolbar -->
  <div class="cv-toolbar">
    <div class="cv-toolbar-left">
      <button class="cl-hamburger" onclick="openSidebar()" style="margin-right:4px;" aria-label="Menu"><i class="fa fa-bars"></i></button>
      <a href="class_view.php?id=<?php echo $class_id;?>&tab=materials" class="cv-tab <?php echo $tab==='materials'?'active':''; ?>">
        <i class="fa fa-folder-open"></i> Materials
      </a>
      <a href="class_view.php?id=<?php echo $class_id;?>&tab=classwork" class="cv-tab <?php echo $tab==='classwork'?'active':''; ?>">
        <i class="fa fa-tasks"></i> Classwork
      </a>
      <?php if($isTeacher): ?>
      <a href="class_view.php?id=<?php echo $class_id;?>&tab=performance" class="cv-tab <?php echo $tab==='performance'?'active':''; ?>">
        <i class="fa fa-line-chart"></i> Performance &amp; Analytics
      </a>

      <a href="class_record_detail.php?id=<?php echo $class_id;?>" class="cv-tab"><i class="fa fa-book"></i> Class Record</a>
      <?php endif; ?>
      <a href="live_class.php?id=<?php echo $class_id;?>" class="cv-tab" style="color:#ef4444;">
        <i class="fa fa-video-camera"></i> Live
      </a>
    </div>
    <div class="cv-toolbar-right">
      <a href="<?php echo $dashLink;?>" class="btn-cl btn-ghost sm"><i class="fa fa-arrow-left"></i> Back</a>
      <?php if($tab === 'materials' && $isTeacher): ?>
      <button class="btn-accent btn-accent-sm" onclick="openModal('uplModal')"><i class="fa fa-upload"></i> Upload Module</button>
      <?php endif; ?>
      <?php if($tab === 'classwork' && $isTeacher): ?>
      <button class="btn-accent btn-accent-sm" style="background:linear-gradient(135deg,#f59e0b,#d97706);box-shadow:0 2px 8px rgba(245,158,11,.3);" onclick="openModal('assignModal')"><i class="fa fa-pencil-square-o"></i> New Assignment</button>
      <button class="btn-accent btn-accent-sm" style="background:linear-gradient(135deg,#8b5cf6,#6d28d9);box-shadow:0 2px 8px rgba(139,92,246,.3);" onclick="openNewQuizModal()"><i class="fa fa-question-circle"></i> New Quiz</button>
      <?php endif; ?>
    </div>
  </div>

  <!-- Content -->
  <div class="cv-content">

  <?php if($tab === 'materials'): ?>
  <!-- ═══════════════ MATERIALS TAB ═══════════════ -->
    <div class="cv-section-hdr">
      <h2><i class="fa fa-folder-open"></i> Class Materials</h2>
      <span style="font-size:12px;color:#94a3b8;font-weight:500;"><?php echo count($modules); ?> file<?php echo count($modules)!==1?'s':''; ?></span>
    </div>
    <?php if(empty($modules)): ?>
    <div class="cv-empty">
      <div class="cv-empty-ring"><i class="fa fa-cloud-upload"></i></div>
      <h3>No materials yet</h3>
      <p><?php echo $isTeacher ? 'Upload your first module to get started.' : 'Your teacher hasn\'t uploaded any materials yet.'; ?></p>
      <?php if($isTeacher): ?><button class="btn-accent" onclick="openModal('uplModal')"><i class="fa fa-upload"></i> Upload First Module</button><?php endif; ?>
    </div>
    <?php else: ?>
    <div class="mod-grid">
      <?php foreach($modules as $m): [$ico,$clr,$bg] = fileIcon($m['original_name']); ?>
      <div class="mod-card">
        <div class="mod-card-icon" style="background:<?php echo $bg;?>;"><i class="fa <?php echo $ico;?>" style="color:<?php echo $clr;?>;"></i></div>
        <div class="mod-card-body">
          <div class="mod-card-title" title="<?php echo htmlspecialchars($m['title']); ?>"><?php echo htmlspecialchars($m['title']); ?></div>
          <?php if(!empty($m['topic'])): ?>
            <div style="font-size:11px;color:#64748b;margin-bottom:6px;"><i class="fa fa-tag" style="margin-right:4px;"></i><?php echo htmlspecialchars($m['topic']); ?></div>
          <?php endif; ?>
          <div class="mod-card-meta">
            <span><i class="fa fa-file-o"></i><?php echo htmlspecialchars($m['original_name']); ?></span>
            <span><i class="fa fa-database"></i><?php echo fmtSize($m['file_size']); ?></span>
            <span><i class="fa fa-clock-o"></i><?php echo date('M d, Y', strtotime($m['uploaded_at'])); ?></span>
          </div>
        </div>
        <div class="mod-card-actions">
          <a href="module_download.php?id=<?php echo $m['id']; ?>" class="btn-download"><i class="fa fa-download"></i> Download</a>
          <?php if($isTeacher): ?>
          <a href="module_delete.php?id=<?php echo $m['id']; ?>&class_id=<?php echo $class_id; ?>" class="btn-icon-del" title="Delete" onclick="return confirm('Delete this module?')"><i class="fa fa-trash"></i></a>
          <?php endif; ?>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>

  <?php elseif($tab === 'classwork'): ?>
  <!-- ═══════════════ CLASSWORK TAB ═══════════════ -->

    <!-- ASSIGNMENTS SECTION -->
    <div class="cv-section-hdr" style="margin-bottom:12px;">
      <h2><i class="fa fa-pencil-square-o" style="color:#f59e0b;"></i> Assignments</h2>
      <span style="font-size:12px;color:#94a3b8;font-weight:500;"><?php echo count($assignments); ?> total</span>
    </div>

    <?php if(empty($assignments)): ?>
    <div class="cv-empty" style="margin-bottom:28px;">
      <div class="cv-empty-ring" style="background:linear-gradient(135deg,rgba(245,158,11,.12),rgba(245,158,11,.04));border-color:rgba(245,158,11,.25);"><i class="fa fa-pencil-square-o" style="color:rgba(245,158,11,.5);"></i></div>
      <h3>No assignments yet</h3>
      <p><?php echo $isTeacher ? 'Create your first assignment.' : 'No assignments have been posted yet.'; ?></p>
    </div>
    <?php else: ?>
    <div class="cw-grid" style="margin-bottom:28px;">
      <?php foreach($assignments as $a):
        $isDue = $a['due_date'] && strtotime($a['due_date']) < time();
        $mySub = $myAssignSubs[$a['id']] ?? null;
      ?>
      <div class="cw-card">
        <div class="cw-card-top">
          <div class="cw-type-badge" style="background:linear-gradient(135deg,#f59e0b,#d97706);"><i class="fa fa-pencil-square-o"></i></div>
          <div class="cw-card-info">
            <div class="cw-card-title"><?php echo htmlspecialchars($a['title']); ?></div>
            <div class="cw-card-meta">
              <span><i class="fa fa-star-o"></i><?php echo $a['points']; ?> pts</span>
              <?php if($a['due_date']): ?>
              <span style="color:<?php echo $isDue?'#ef4444':'#94a3b8'; ?>;"><i class="fa fa-calendar"></i>Due <?php echo date('M d, Y g:i A', strtotime($a['due_date'])); ?></span>
              <?php endif; ?>
              <?php if($isTeacher): ?><span><i class="fa fa-users"></i><?php echo $a['sub_count']; ?> submitted</span><?php endif; ?>
            </div>
            <?php if($a['instructions']): ?><p style="font-size:12px;color:#64748b;margin:6px 0 0;"><?php echo nl2br(htmlspecialchars($a['instructions'])); ?></p><?php endif; ?>
          </div>
          <div class="cw-card-actions">
            <?php if($isTeacher): ?>
            <button class="btn-accent btn-accent-sm" style="background:linear-gradient(135deg,#f59e0b,#d97706);box-shadow:none;" onclick="viewSubmissions(<?php echo $a['id']; ?>,'<?php echo htmlspecialchars(addslashes($a['title'])); ?>')"><i class="fa fa-list"></i> Submissions</button>
            <button class="btn-icon-del" onclick="deleteAssignment(<?php echo $a['id']; ?>)"><i class="fa fa-trash"></i></button>
            <?php else: ?>
              <?php if($mySub): ?>
                <?php if($mySub['grade'] !== null): ?>
                <span class="status-pill status-graded"><i class="fa fa-check"></i> Graded: <?php echo $mySub['grade']; ?>/<?php echo $a['points']; ?></span>
                <?php else: ?>
                <span class="status-pill status-submitted"><i class="fa fa-check"></i> Submitted</span>
                <?php endif; ?>
              <?php elseif(!$isDue): ?>
              <button class="btn-accent btn-accent-sm" style="background:linear-gradient(135deg,#f59e0b,#d97706);box-shadow:none;" onclick="submitAssignment(<?php echo $a['id']; ?>,'<?php echo htmlspecialchars(addslashes($a['title'])); ?>')"><i class="fa fa-upload"></i> Submit</button>
              <?php else: ?>
              <span class="status-pill status-closed"><i class="fa fa-times"></i> Past Due</span>
              <?php endif; ?>
            <?php endif; ?>
          </div>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <!-- QUIZZES SECTION -->
    <div class="cv-section-hdr" style="margin-bottom:12px;">
      <h2><i class="fa fa-question-circle" style="color:#8b5cf6;"></i> Quizzes</h2>
      <span style="font-size:12px;color:#94a3b8;font-weight:500;"><?php echo count($quizzes); ?> total</span>
    </div>

    <?php if(empty($quizzes)): ?>
    <div class="cv-empty">
      <div class="cv-empty-ring" style="background:linear-gradient(135deg,rgba(139,92,246,.12),rgba(139,92,246,.04));border-color:rgba(139,92,246,.25);"><i class="fa fa-question-circle" style="color:rgba(139,92,246,.5);"></i></div>
      <h3>No quizzes yet</h3>
      <p><?php echo $isTeacher ? 'Create your first quiz.' : 'No quizzes have been posted yet.'; ?></p>
    </div>
    <?php else: ?>
    <div class="cw-grid">
      <?php foreach($quizzes as $qz):
        $mySub = $myQuizSubs[$qz['id']] ?? null;
        $isDue = $qz['due_date'] && strtotime($qz['due_date']) < time();
      ?>
      <div class="cw-card">
        <div class="cw-card-top">
          <div class="cw-type-badge" style="background:linear-gradient(135deg,#8b5cf6,#6d28d9);"><i class="fa fa-question-circle"></i></div>
          <div class="cw-card-info">
            <div class="cw-card-title"><?php echo htmlspecialchars($qz['title']); ?></div>
            <div class="cw-card-meta">
              <span><i class="fa fa-list-ol"></i><?php echo $qz['q_count']; ?> questions</span>
              <?php if($qz['time_limit']): ?><span><i class="fa fa-clock-o"></i><?php echo $qz['time_limit']; ?> min</span><?php endif; ?>
              <?php if($qz['due_date']): ?><span style="color:<?php echo $isDue?'#ef4444':'#94a3b8'; ?>;"><i class="fa fa-calendar"></i>Due <?php echo date('M d, Y g:i A', strtotime($qz['due_date'])); ?></span><?php endif; ?>
              <?php if($isTeacher): ?><span><i class="fa fa-users"></i><?php echo $qz['sub_count']; ?> submitted</span><?php endif; ?>
              <span class="status-pill <?php echo $qz['is_active']?'status-open':'status-closed'; ?>"><?php echo $qz['is_active']?'Open':'Closed'; ?></span>
            </div>
            <?php if($qz['instructions']): ?><p style="font-size:12px;color:#64748b;margin:6px 0 0;"><?php echo nl2br(htmlspecialchars($qz['instructions'])); ?></p><?php endif; ?>
          </div>
          <div class="cw-card-actions">
            <?php if($isTeacher): ?>
            <button class="btn-accent btn-accent-sm" style="background:linear-gradient(135deg,#8b5cf6,#6d28d9);box-shadow:none;" onclick="viewQuizResults(<?php echo $qz['id']; ?>,'<?php echo htmlspecialchars(addslashes($qz['title'])); ?>')"><i class="fa fa-bar-chart"></i> Results</button>
            <button class="btn-icon-del" onclick="deleteQuiz(<?php echo $qz['id']; ?>)"><i class="fa fa-trash"></i></button>
            <?php else: ?>
              <?php if($mySub): ?>
              <span class="status-pill status-done"><i class="fa fa-check"></i> <?php echo $mySub['score']; ?>/<?php echo $mySub['total_points']; ?></span>
              <?php elseif($qz['is_active'] && !$isDue): ?>
              <button class="btn-accent btn-accent-sm" style="background:linear-gradient(135deg,#8b5cf6,#6d28d9);box-shadow:none;" onclick="takeQuiz(<?php echo $qz['id']; ?>)"><i class="fa fa-play"></i> Take Quiz</button>
              <?php else: ?>
              <span class="status-pill status-closed"><i class="fa fa-times"></i> <?php echo $isDue?'Past Due':'Closed'; ?></span>
              <?php endif; ?>
            <?php endif; ?>
          </div>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
  <?php elseif($tab === 'performance' && $isTeacher): ?>
  <!-- ═══════════════ PERFORMANCE TAB (FULL ANALYTICS) ═══════════════ -->

    <!-- Hero -->
    <div class="an-hero">
      <div class="an-hero-text">
        <h2>Student Risk Forecasting</h2>
        <p>Identifies students likely to struggle based on quiz scores, assignment grades, attendance, and submission behavior.</p>
        <?php
          $mlActive = !empty($students) && $students[0]['ml_active'];
        ?>
        <div style="margin-top:10px;">
          <?php if($mlActive): ?>
          <span style="display:inline-flex;align-items:center;gap:6px;background:rgba(255,255,255,.15);color:#fff;padding:5px 12px;border-radius:99px;font-size:11px;font-weight:600;">
            <i class="fa fa-magic"></i> ML Model Active — Hybrid scoring enabled
          </span>
          <?php else: ?>
          <span style="display:inline-flex;align-items:center;gap:6px;background:rgba(255,255,255,.1);color:rgba(255,255,255,.55);padding:5px 12px;border-radius:99px;font-size:11px;font-weight:600;">
            <i class="fa fa-circle-o"></i> Rule-based only — Run ml_api/app.py to enable ML
          </span>
          <?php endif; ?>
        </div>
      </div>
      <div class="an-hero-icon"><i class="fa fa-line-chart"></i></div>
    </div>

    <!-- Summary Cards -->
    <div class="summary-grid">
      <div class="sum-card">
        <div class="sc-num" style="color:#0f172a;"><?php echo $total; ?></div>
        <div class="sc-lbl">Total Students</div>
        <div class="sc-bar" style="background:#e2e8f0;"></div>
      </div>
      <div class="sum-card">
        <div class="sc-num" style="color:#10b981;"><?php echo $onTrack; ?></div>
        <div class="sc-lbl">On Track</div>
        <div class="sc-bar" style="background:#10b981;width:<?php echo $total>0?round($onTrack/$total*100):0;?>%;"></div>
      </div>
      <div class="sum-card">
        <div class="sc-num" style="color:#f59e0b;"><?php echo $attention; ?></div>
        <div class="sc-lbl">Needs Attention</div>
        <div class="sc-bar" style="background:#f59e0b;width:<?php echo $total>0?round($attention/$total*100):0;?>%;"></div>
      </div>
      <div class="sum-card">
        <div class="sc-num" style="color:#f97316;"><?php echo $atRisk; ?></div>
        <div class="sc-lbl">At Risk</div>
        <div class="sc-bar" style="background:#f97316;width:<?php echo $total>0?round($atRisk/$total*100):0;?>%;"></div>
      </div>
      <div class="sum-card">
        <div class="sc-num" style="color:#ef4444;"><?php echo $highRisk; ?></div>
        <div class="sc-lbl">High Risk</div>
        <div class="sc-bar" style="background:#ef4444;width:<?php echo $total>0?round($highRisk/$total*100):0;?>%;"></div>
      </div>
    </div>

    <!-- Main grid: table + chart -->
    <div class="an-grid">
      <!-- Student Risk Table -->
      <div class="an-card">
        <div class="an-card-hdr">
          <h4><i class="fa fa-users" style="color:#10b981;"></i> Student Risk Assessment</h4>
          <span style="font-size:12px;color:#64748b;">Avg Risk Score: <strong style="color:#0f172a;"><?php echo $avgScore;?>/100</strong></span>
        </div>
        <?php if(empty($students)): ?>
        <div class="an-empty">
          <i class="fa fa-users"></i>
          <p>No students enrolled in this class yet.</p>
        </div>
        <?php else: ?>
        <div style="overflow-x:auto;">
        <table class="stu-table">
          <thead>
            <tr>
              <th>Student</th>
              <th>Risk Level</th>
              <th style="min-width:140px;">Risk Score</th>
              <th>ML Prediction</th>
              <th>Details</th>
            </tr>
          </thead>
          <tbody>
          <?php foreach($students as $idx => $s): ?>
          <tr>
            <td data-label="Student">
              <div class="stu-name"><?php echo htmlspecialchars($s['first_name'].' '.$s['last_name']); ?></div>
              <div class="stu-id"><?php echo htmlspecialchars($s['user_code']); ?></div>
            </td>
            <td data-label="Risk Level">
              <span class="risk-badge" style="background:<?php echo $s['bg'];?>;color:<?php echo $s['textColor'];?>;">
                <?php echo $s['label'];?>
              </span>
            </td>
            <td data-label="Risk Score">
              <div class="score-wrap">
                <div class="score-bar-bg">
                  <div class="score-bar-fill" style="width:<?php echo $s['score'];?>%;background:<?php echo $s['color'];?>;"></div>
                </div>
                <div class="score-num" style="color:<?php echo $s['color'];?>;"><?php echo $s['score'];?></div>
              </div>
            </td>
            <td data-label="ML Prediction">
              <?php if($s['ml_active']): ?>
              <span title="ML confidence: <?php echo round($s['ml_confidence']*100);?>%"
                    style="display:inline-flex;align-items:center;gap:4px;padding:4px 9px;border-radius:99px;font-size:11px;font-weight:700;background:#eff6ff;color:#1d4ed8;border:1px solid #bfdbfe;cursor:default;">
                <i class="fa fa-magic" style="font-size:9px;"></i>
                <?php echo htmlspecialchars($s['ml_label']);?>
                <span style="opacity:.6;font-weight:500;"><?php echo round($s['ml_confidence']*100);?>%</span>
              </span>
              <?php else: ?>
              <span style="font-size:11px;color:#cbd5e1;" title="Start ml_api/app.py to enable ML predictions">
                <i class="fa fa-circle-o" style="font-size:9px;"></i> Rule-based
              </span>
              <?php endif; ?>
            </td>
            <td data-label="Details">
              <button class="detail-btn" onclick="toggleBreakdown(<?php echo $idx;?>)" title="View breakdown">
                <i class="fa fa-chevron-down" id="chevron-<?php echo $idx;?>"></i>
              </button>
            </td>
          </tr>
          <tr id="bd-<?php echo $idx;?>" style="display:none;">
            <td colspan="5" style="padding:0;">
              <div class="breakdown-panel open">
                <?php foreach($s['breakdown'] as $key => $bd):
                  $bdColor = $bd['status']==='good'?'#10b981':($bd['status']==='warn'?'#f59e0b':($bd['status']==='bad'?'#ef4444':'#94a3b8'));
                  $bdPct = $bd['max'] > 0 ? round($bd['penalty']/$bd['max']*100) : 0;
                ?>
                <div class="bd-row">
                  <div class="bd-label"><i class="fa fa-circle" style="font-size:7px;color:<?php echo $bdColor;?>;margin-right:5px;"></i><?php echo $bd['label'];?></div>
                  <div class="bd-bar-bg"><div class="bd-bar-fill" style="width:<?php echo $bdPct;?>%;background:<?php echo $bdColor;?>;"></div></div>
                  <div class="bd-val" style="color:<?php echo $bdColor;?>;"><?php echo htmlspecialchars($bd['value']);?></div>
                </div>
                <?php endforeach; ?>
              </div>
            </td>
          </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        </div>
        <?php endif; ?>
      </div>

      <!-- Right column: chart + legend -->
      <div style="display:flex;flex-direction:column;gap:16px;">
        <!-- Donut Chart -->
        <div class="an-card">
          <div class="an-card-hdr"><h4><i class="fa fa-pie-chart" style="color:#8b5cf6;"></i> Risk Distribution</h4></div>
          <div class="chart-wrap">
            <?php if($total > 0): ?>
            <canvas id="riskChart" height="220"></canvas>
            <?php else: ?>
            <div class="an-empty"><i class="fa fa-pie-chart"></i><p>No data yet.</p></div>
            <?php endif; ?>
          </div>
        </div>

        <!-- Legend / scoring guide -->
        <div class="an-card">
          <div class="an-card-hdr"><h4><i class="fa fa-info-circle" style="color:#1792bb;"></i> Scoring Guide</h4></div>
          <div style="padding:16px 18px;">
            <?php
            $factors = [
              ['Quiz Performance','30 pts','Avg quiz score below 60% adds penalty'],
              ['Assignment Grades','25 pts','Avg assignment grade below 60%'],
              ['Missed Assignments','20 pts','5 pts per missed past-due assignment'],
              ['Live Attendance','15 pts','Attendance rate below 50%'],
              ['Late Submissions','10 pts','More than 50% of submissions late'],
            ];
            foreach($factors as $f): ?>
            <div style="display:flex;align-items:flex-start;gap:10px;margin-bottom:12px;">
              <div style="width:36px;height:36px;border-radius:12px;background:#f0fdf4;display:flex;align-items:center;justify-content:center;flex-shrink:0;">
                <i class="fa fa-check" style="color:#10b981;font-size:12px;"></i>
              </div>
              <div>
                <div style="font-size:12px;font-weight:700;color:#0f172a;"><?php echo $f[0];?> <span style="background:#f1f5f9;color:#64748b;padding:1px 7px;border-radius:99px;font-size:10px;font-weight:600;"><?php echo $f[1];?></span></div>
                <div style="font-size:11px;color:#94a3b8;margin-top:2px;"><?php echo $f[2];?></div>
              </div>
            </div>
            <?php endforeach; ?>
            <div style="border-top:1px solid #f1f5f9;padding-top:12px;margin-top:4px;">
              <div style="font-size:11px;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:.5px;margin-bottom:8px;">Risk Levels</div>
              <?php foreach([['0–30','On Track','#10b981','#dcfce7'],['31–55','Needs Attention','#f59e0b','#fef3c7'],['56–75','At Risk','#f97316','#ffedd5'],['76–100','High Risk','#ef4444','#fee2e2']] as $rl): ?>
              <div style="display:flex;align-items:center;gap:8px;margin-bottom:6px;">
                <span style="background:<?php echo $rl[3];?>;color:<?php echo $rl[2];?>;padding:2px 9px;border-radius:99px;font-size:11px;font-weight:700;"><?php echo $rl[1];?></span>
                <span style="font-size:11px;color:#94a3b8;">Score <?php echo $rl[0];?></span>
              </div>
              <?php endforeach; ?>
            </div>
          </div>
        </div>
      </div>
    </div>

    <!-- Topic Performance Analytics Section -->
    <hr style="border:none;border-top:1px solid #e2e8f0;margin:40px 0 28px;">
    
    <div class="cv-section-hdr" style="margin-bottom:16px;">
      <h2><i class="fa fa-lightbulb-o" style="color:#7c3aed;"></i> Topic Performance Analytics</h2>
      <span style="font-size:12px;color:#94a3b8;font-weight:500;">Class-wide difficulty &amp; individual student weaknesses</span>
    </div>

    <div class="an-grid">
      <div class="an-card">
        <div class="an-card-hdr">
          <h4><i class="fa fa-exclamation-triangle" style="color:#ef4444;"></i> Hardest Topics (Class-wide)</h4>
        </div>
        <div id="classTopicsArea" style="padding:14px 20px;">
          <div style="text-align:center;padding:32px;color:#94a3b8;"><i class="fa fa-spinner fa-spin fa-2x"></i></div>
        </div>
      </div>
      <div class="an-card">
        <div class="an-card-hdr">
          <h4><i class="fa fa-user" style="color:#10b981;"></i> Student Weak Topics</h4>
        </div>
        <div id="studentTopicsArea" style="padding:14px 20px;">
          <div style="text-align:center;padding:32px;color:#94a3b8;"><i class="fa fa-spinner fa-spin fa-2x"></i></div>
        </div>
      </div>
    </div>
  <?php endif; ?>
  </div><!-- /.cv-content -->
  <footer class="cl-footer">CenLearn &mdash; Powered by TechnoPal</footer>
</div><!-- /.cl-main -->

<!-- ═══════════ UPLOAD MODULE MODAL ═══════════ -->
<div class="cv-modal-overlay" id="uplModal">
  <div class="cv-modal" style="max-width:500px;">
    <div class="cv-modal-head" style="background:linear-gradient(135deg,<?php echo $accent;?>,<?php echo $accentDk;?>);">
      <h4><i class="fa fa-upload"></i> Upload Module</h4>
      <button class="cv-modal-x" onclick="closeModal('uplModal')">&times;</button>
    </div>
    <div class="cv-modal-body">

      <div class="cv-field" style="margin-bottom:0;">
        <label>File <span class="req">*</span></label>
        <div class="upl-drop" id="uplDrop" onclick="document.getElementById('fileInput').click()" style="border:2px dashed #d1d5db;border-radius:12px;padding:28px 20px;text-align:center;cursor:pointer;background:#f9fafb;transition:border-color .2s,background .2s;">
          <div style="width:48px;height:48px;border-radius:12px;margin:0 auto 10px;background:rgba(<?php echo $accentRgb;?>,.1);display:flex;align-items:center;justify-content:center;"><i class="fa fa-cloud-upload" style="font-size:20px;color:<?php echo $accent;?>;"></i></div>
          <p style="font-size:13px;font-weight:600;color:#374151;margin:0 0 3px;">Drop file or <strong style="color:<?php echo $accent;?>;">click to browse</strong></p>
          <p style="font-size:11px;color:#94a3b8;margin:0;">PDF, Word, PPT, Excel, ZIP, Images &bull; Max 20MB</p>
          <div id="uplChosen" style="display:none;margin-top:10px;padding:7px 12px;border-radius:8px;background:rgba(<?php echo $accentRgb;?>,.08);border:1px solid rgba(<?php echo $accentRgb;?>,.2);font-size:12px;font-weight:600;color:<?php echo $accentDk;?>;"><i class="fa fa-check-circle"></i> <span id="uplChosenName"></span></div>
        </div>
        <input type="file" id="fileInput" style="display:none" accept=".pdf,.doc,.docx,.ppt,.pptx,.xls,.xlsx,.txt,.zip,.png,.jpg,.jpeg">
      </div>
      <div id="uplProg" style="display:none;margin-top:14px;"><div style="display:flex;justify-content:space-between;font-size:11px;color:#64748b;margin-bottom:5px;"><span><i class="fa fa-spinner fa-spin"></i> Uploading...</span><span id="uplPct">0%</span></div><div style="background:#e2e8f0;border-radius:99px;height:5px;overflow:hidden;"><div id="uplFill" style="height:100%;border-radius:99px;width:0%;background:linear-gradient(90deg,<?php echo $accent;?>,<?php echo $accentDk;?>);transition:width .2s;"></div></div></div>
      <div id="uplAlert" style="display:none;"></div>
    </div>
    <div class="cv-modal-foot">
      <button class="btn-modal-cancel" onclick="closeModal('uplModal')">Cancel</button>
      <button class="btn-modal-ok" id="btnUpload"><i class="fa fa-upload"></i> Upload</button>
    </div>
  </div>
</div>

<?php if($isTeacher): ?>
<!-- ═══════════ CREATE ASSIGNMENT MODAL ═══════════ -->
<div class="cv-modal-overlay" id="assignModal">
  <div class="cv-modal" style="max-width:540px;">
    <div class="cv-modal-head" style="background:linear-gradient(135deg,#f59e0b,#d97706);">
      <h4><i class="fa fa-pencil-square-o"></i> New Assignment</h4>
      <button class="cv-modal-x" onclick="closeModal('assignModal')">&times;</button>
    </div>
    <div class="cv-modal-body">
      <div class="cv-field"><label>Title <span class="req">*</span></label><input type="text" id="aTitle" class="cv-fc" placeholder="e.g. Lab Exercise 1"></div>
      <div class="cv-field"><label>Instructions</label><textarea id="aInstructions" class="cv-fc" placeholder="Describe what students need to do..."></textarea></div>
      <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:14px;">
        <div class="cv-field"><label>Points</label><input type="number" id="aPoints" class="cv-fc" value="100" min="1"></div>
        <div class="cv-field"><label>Due Date</label><input type="datetime-local" id="aDueDate" class="cv-fc"></div>
        <div class="cv-field">
          <label style="display:flex;align-items:center;gap:5px;">
            <i class="fa fa-book" style="color:#f59e0b;font-size:11px;"></i>
            Class Record Term
          </label>
          <select id="aTerm" class="cv-fc" style="cursor:pointer;">
            <option value="midterm">&#128337; Midterm</option>
            <option value="final">&#128338; Final</option>
            <option value="none">&#8212; None (no record)</option>
          </select>
        </div>
      </div>
      <div id="assignAlert" style="display:none;"></div>
    </div>
    <div class="cv-modal-foot">
      <button class="btn-modal-cancel" onclick="closeModal('assignModal')">Cancel</button>
      <button class="btn-modal-ok" id="btnCreateAssign" style="background:linear-gradient(135deg,#f59e0b,#d97706);box-shadow:0 3px 10px rgba(245,158,11,.3);"><i class="fa fa-save"></i> Create</button>
    </div>
  </div>
</div>

<!-- ═══════════ CREATE QUIZ MODAL ═══════════ -->
<div class="cv-modal-overlay" id="quizModal" style="padding:0;">
  <div class="cv-modal" style="max-width:100%;width:100%;height:100vh;max-height:100vh;border-radius:0;margin:0;display:flex;flex-direction:column;">
    <div class="cv-modal-head" style="background:#fff;border-bottom:1px solid #e2e8f0;flex-shrink:0;">
      <h4 style="color:#0f172a;font-weight:800;"><i class="fa fa-question-circle" style="color:#8b5cf6;"></i> Create New Quiz</h4>
      <button class="cv-modal-x" style="color:#64748b;" onclick="closeModal('quizModal')">&times;</button>
    </div>
    
    <div class="cv-modal-body" style="background:#f8fafc;flex:1;overflow-y:auto;padding:20px;display:flex;flex-direction:column;gap:16px;">
      
      <!-- Quiz settings (shared) -->
      <div class="quiz-info-card">
        <div style="display:flex;align-items:center;justify-content:between;border-bottom:1px solid #f1f5f9;padding-bottom:10px;margin-bottom:14px;flex-wrap:wrap;gap:12px;">
          <div style="display:flex;align-items:center;gap:8px;font-weight:800;color:#0f172a;font-size:14px;">
            <i class="fa fa-info-circle" style="color:#8b5cf6;font-size:16px;"></i> Quiz Information
          </div>
          <!-- Shuffle options inside info card -->
          <div style="display:flex;gap:16px;margin-left:auto;">
            <label class="quiz-check-label">
              <input type="checkbox" id="qShuffleQ">
              <span><i class="fa fa-random" style="color:#8b5cf6;margin-right:2px;"></i> Shuffle Questions</span>
            </label>
            <label class="quiz-check-label">
              <input type="checkbox" id="qShuffleA">
              <span><i class="fa fa-random" style="color:#8b5cf6;margin-right:2px;"></i> Shuffle MC Choices</span>
            </label>
          </div>
        </div>
        
        <div class="quiz-info-fields">
          <div class="cv-field">
            <label>Quiz Title <span style="color:#ef4444;">*</span></label>
            <input type="text" id="qTitle" class="cv-fc" placeholder="e.g. Chapter 1 Quiz" style="border-radius:10px;height:40px;">
          </div>
          <div class="cv-field">
            <label>Time Limit (min)</label>
            <div class="quiz-input-icon">
              <i class="fa fa-clock-o" style="font-size:14px;color:#94a3b8;position:absolute;left:12px;"></i>
              <input type="number" id="qTimeLimit" class="cv-fc" placeholder="0 = no limit" value="0" min="0" style="padding-left:34px;border-radius:10px;height:40px;">
            </div>
          </div>
          <div class="cv-field">
            <label>Due Date</label>
            <div class="quiz-input-icon">
              <i class="fa fa-calendar" style="font-size:14px;color:#94a3b8;position:absolute;left:12px;"></i>
              <input type="datetime-local" id="qDueDate" class="cv-fc" style="padding-left:34px;border-radius:10px;height:40px;">
            </div>
          </div>
          <div class="cv-field">
            <label><i class="fa fa-graduation-cap" style="color:#8b5cf6;margin-right:4px;"></i> Class Record Term</label>
            <select id="qTerm" class="cv-fc" style="cursor:pointer;border-radius:10px;height:40px;">
              <option value="midterm">Midterm</option>
              <option value="final">Final</option>
              <option value="none">None (no record)</option>
            </select>
          </div>
        </div>
      </div>

      <!-- SPLIT PANE CONTAINER -->
      <div class="quiz-split-container">
        
        <!-- LEFT PANEL: QUESTION EDITOR -->
        <div class="quiz-left-panel">
          <!-- Editor Tabs -->
          <div class="quiz-editor-tabs">
            <div class="quiz-editor-tab active" id="tabPasteQ" onclick="switchQuizEditorTab('paste')"><i class="fa fa-paste"></i> Paste Questions</div>
            <div class="quiz-editor-tab" id="tabUploadF" onclick="switchQuizEditorTab('upload')"><i class="fa fa-upload"></i> Upload File</div>
            <div class="quiz-editor-tab disabled" title="Coming soon"><i class="fa fa-pencil"></i> Add Manually</div>
          </div>
          
          <!-- Shortcut Insert buttons -->
          <div style="font-size:11px;font-weight:700;color:#64748b;margin-bottom:8px;">Insert shortcut:</div>
          <div class="quiz-insert-shortcuts">
            <button type="button" class="quiz-shortcut-btn btn-sc-mc" onclick="insertTemplate('multiple_choice')"><i class="fa fa-plus-circle"></i> MC Multiple Choice</button>
            <button type="button" class="quiz-shortcut-btn btn-sc-tf" onclick="insertTemplate('true_false')"><i class="fa fa-plus-circle"></i> T/F True / False</button>
            <button type="button" class="quiz-shortcut-btn btn-sc-id" onclick="insertTemplate('identification')"><i class="fa fa-plus-circle"></i> ID Identification</button>
            <button type="button" class="quiz-shortcut-btn btn-sc-enum" onclick="insertTemplate('enumeration')"><i class="fa fa-plus-circle"></i> ENUM Enumeration</button>
            <button type="button" class="quiz-shortcut-btn btn-sc-mtf" onclick="insertTemplate('modified_true_false')"><i class="fa fa-plus-circle"></i> MTF Modified T/F</button>
            <button type="button" class="quiz-shortcut-btn btn-sc-essay" onclick="insertTemplate('essay')"><i class="fa fa-plus-circle"></i> ESSAY Essay</button>
          </div>
          
          <!-- Textarea container with line numbers -->
          <div class="quiz-editor-container" id="quizEditorContainer">
            <label style="font-size:12px;font-weight:700;color:#374151;margin-bottom:8px;display:flex;align-items:center;gap:6px;">
              <i class="fa fa-keyboard-o" style="color:#8b5cf6;"></i> Paste your questions here <span style="color:#ef4444;">*</span>
            </label>
            <div class="quiz-editor-wrapper">
              <div class="quiz-line-numbers" id="lineNumbers">
                <div>1</div>
              </div>
              <textarea id="qImportText" class="quiz-textarea" placeholder="1. What is a variable in programming?
a) A container for storing data
b) A type of loop
c) A function
d) A class
Answer: a
Points: 2

2. Python is an interpreted language.
Answer: True
Points: 1" oninput="updateTextareaCounts()" onscroll="document.getElementById('lineNumbers').scrollTop = this.scrollTop;"></textarea>
            </div>
            
            <div class="quiz-editor-meta">
              <span id="linesLabel">Lines: 1</span>
              <span id="charsLabel">Characters: 0</span>
            </div>
          </div>
          
          <!-- UPLOAD FILE WORKSPACE -->
          <div id="quizUploadWorkspace" style="display:none; flex:1; flex-direction:column; justify-content:center; align-items:center; border:2px dashed #cbd5e1; border-radius:12px; padding:40px 20px; text-align:center; background:#f9fafb; cursor:pointer;" onclick="document.getElementById('quizFileInput').click()">
            <i class="fa fa-file-text-o" style="font-size:36px; color:#94a3b8; margin-bottom:12px;"></i>
            <h5 style="margin:0 0 6px; color:#475569; font-weight:700;">Import from Text File</h5>
            <p style="margin:0 0 14px; font-size:12px; color:#64748b; max-width:260px; line-height:1.5;">Select a <strong>.txt</strong> file containing your formatted questions to import them automatically.</p>
            <button type="button" style="padding:6px 14px; background:#fff; border:1.5px solid #cbd5e1; border-radius:8px; font-size:12px; font-weight:700; color:#475569; cursor:pointer;">Choose File</button>
            <input type="file" id="quizFileInput" accept=".txt" style="display:none;" onchange="handleQuizFileSelect(this)">
          </div>
          
          <!-- Info banner -->
          <div class="quiz-info-banner">
            <div>
              <i class="fa fa-info-circle"></i> Use the Insert buttons above or follow the format examples.
            </div>
            <button type="button" style="background:#fff;border:1px solid #bfdbfe;color:#1d4ed8;padding:4px 10px;border-radius:6px;font-size:11px;font-weight:700;cursor:pointer;" onclick="openModal('formatGuideModal')">View Format Guide</button>
          </div>
          
          <!-- Left panel foot buttons -->
          <div class="quiz-left-foot">
            <button type="button" class="btn-clear-quiz" onclick="clearImportText()"><i class="fa fa-trash"></i> Clear</button>
            <button type="button" class="btn-parse-quiz" onclick="parseAndPreview()"><i class="fa fa-magic"></i> Parse &amp; Preview Questions</button>
          </div>
        </div>

        <!-- RIGHT PANEL: LIVE PREVIEW -->
        <div class="quiz-right-panel">
          <div class="quiz-preview-header">
            <div class="quiz-preview-title">
              <i class="fa fa-eye" style="color:#8b5cf6;"></i> Live Preview
            </div>
            <div class="quiz-detected-badge" id="importPreviewCount">0 Questions Detected</div>
          </div>
          
          <!-- Preview list scroll area -->
          <div class="quiz-preview-list-scroll" id="importPreviewList">
            <!-- Empty state -->
            <div style="display:flex;flex-direction:column;align-items:center;justify-content:center;height:100%;color:#94a3b8;text-align:center;padding:40px 20px;">
              <i class="fa fa-inbox fa-3x" style="margin-bottom:12px;color:#cbd5e1;"></i>
              <h5 style="margin:0 0 6px;color:#64748b;font-weight:700;">No questions parsed yet</h5>
              <p style="margin:0;font-size:12px;max-width:240px;line-height:1.5;">Type or paste questions on the left and click "Parse &amp; Preview Questions" to see the live rendering here.</p>
            </div>
          </div>
          
          <!-- Bottom banner tips -->
          <div class="quiz-preview-foot-banner" id="quizPreviewTipBanner">
            <i class="fa fa-lightbulb-o" style="font-size:15px;color:#7c3aed;"></i>
            <span id="quizPreviewTipText">Looks good! Click "Parse &amp; Preview Questions" to update.</span>
          </div>
        </div>
        
      </div>
      
      <div id="quizAlert" style="display:none;margin-top:4px;"></div>
      <div id="importAlert" style="display:none;margin-top:4px;"></div>
    </div>
    
    <div class="cv-modal-foot" style="background:#fff;border-top:1px solid #e2e8f0;flex-shrink:0;">
      <button class="btn-modal-cancel" onclick="closeModal('quizModal')">Cancel</button>
      <button class="btn-modal-ok" id="btnCreateQuiz" style="background:linear-gradient(135deg,#8b5cf6,#6d28d9);box-shadow:0 3px 10px rgba(139,92,246,.3);height:40px;display:inline-flex;align-items:center;gap:6px;"><i class="fa fa-save"></i> Create Quiz</button>
    </div>
  </div>
</div>

<!-- ═══════════ FORMAT GUIDE MODAL ═══════════ -->
<div class="cv-modal-overlay" id="formatGuideModal" style="z-index: 100000;">
  <div class="cv-modal" style="max-width:850px; width:90%; border-radius:14px;">
    <div class="cv-modal-head" style="background:linear-gradient(135deg,#8b5cf6,#6d28d9);">
      <h4 style="color:#fff;font-weight:700;"><i class="fa fa-info-circle"></i> Supported Question Formats</h4>
      <button class="cv-modal-x" onclick="closeModal('formatGuideModal')">&times;</button>
    </div>
    <div class="cv-modal-body" style="background:#f8fafc; padding:20px; max-height: 70vh; overflow-y: auto;">
      
      <div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(240px, 1fr));gap:14px;margin-bottom:12px;">
        <!-- Multiple Choice -->
        <div style="background:#fff;border:1px solid #e9d5ff;border-radius:12px;padding:14px;box-shadow:0 2px 4px rgba(0,0,0,.02);">
          <div style="display:flex;align-items:center;gap:6px;margin-bottom:8px;">
            <span style="background:#ede9fe;color:#5b21b6;padding:2px 8px;border-radius:5px;font-size:10px;font-weight:800;">MC</span>
            <span style="font-size:11px;font-weight:700;color:#374151;">Multiple Choice</span>
          </div>
          <pre style="margin:0;font-size:11px;color:#475569;line-height:1.7;font-family:monospace;background:#f8fafc;border-radius:6px;padding:8px;overflow-x:auto;">1. Question?
a) Option A
b) Option B
c) Option C
Answer: a
Points: 2</pre>
        </div>

        <!-- True/False -->
        <div style="background:#fff;border:1px solid #bbf7d0;border-radius:12px;padding:14px;box-shadow:0 2px 4px rgba(0,0,0,.02);">
          <div style="display:flex;align-items:center;gap:6px;margin-bottom:8px;">
            <span style="background:#dcfce7;color:#166534;padding:2px 8px;border-radius:5px;font-size:10px;font-weight:800;">T/F</span>
            <span style="font-size:11px;font-weight:700;color:#374151;">True / False</span>
          </div>
          <pre style="margin:0;font-size:11px;color:#475569;line-height:1.7;font-family:monospace;background:#f8fafc;border-radius:6px;padding:8px;overflow-x:auto;">2. Statement here?
Answer: True
Points: 1</pre>
        </div>

        <!-- Identification -->
        <div style="background:#fff;border:1px solid #fde68a;border-radius:12px;padding:14px;box-shadow:0 2px 4px rgba(0,0,0,.02);">
          <div style="display:flex;align-items:center;gap:6px;margin-bottom:8px;">
            <span style="background:#fef3c7;color:#92400e;padding:2px 8px;border-radius:5px;font-size:10px;font-weight:800;">ID</span>
            <span style="font-size:11px;font-weight:700;color:#374151;">Identification</span>
          </div>
          <pre style="margin:0;font-size:11px;color:#475569;line-height:1.7;font-family:monospace;background:#f8fafc;border-radius:6px;padding:8px;overflow-x:auto;">3. Question?
Answer: exact word
Points: 3</pre>
        </div>

        <!-- Modified True/False -->
        <div style="background:#fff;border:1px solid #fecaca;border-radius:12px;padding:14px;box-shadow:0 2px 4px rgba(0,0,0,.02);">
          <div style="display:flex;align-items:center;gap:6px;margin-bottom:8px;">
            <span style="background:#fee2e2;color:#991b1b;padding:2px 8px;border-radius:5px;font-size:10px;font-weight:800;">MTF</span>
            <span style="font-size:11px;font-weight:700;color:#374151;">Modified T/F</span>
          </div>
          <pre style="margin:0;font-size:11px;color:#475569;line-height:1.7;font-family:monospace;background:#f8fafc;border-radius:6px;padding:8px;overflow-x:auto;">4. Statement here?
MTF: False — correction
Points: 2</pre>
        </div>

        <!-- Enumeration -->
        <div style="background:#fff;border:1px solid #bfdbfe;border-radius:12px;padding:14px;box-shadow:0 2px 4px rgba(0,0,0,.02);">
          <div style="display:flex;align-items:center;gap:6px;margin-bottom:8px;">
            <span style="background:#dbeafe;color:#1d4ed8;padding:2px 8px;border-radius:5px;font-size:10px;font-weight:800;">ENUM</span>
            <span style="font-size:11px;font-weight:700;color:#374151;">Enumeration</span>
          </div>
          <pre style="margin:0;font-size:11px;color:#475569;line-height:1.7;font-family:monospace;background:#f8fafc;border-radius:6px;padding:8px;overflow-x:auto;">5. List 3 items:
Enum: item1, item2, item3
Points: 5</pre>
        </div>

        <!-- Essay -->
        <div style="background:#fff;border:1px solid #d1d5db;border-radius:12px;padding:14px;box-shadow:0 2px 4px rgba(0,0,0,.02);">
          <div style="display:flex;align-items:center;gap:6px;margin-bottom:8px;">
            <span style="background:#f3f4f6;color:#374151;padding:2px 8px;border-radius:5px;font-size:10px;font-weight:800;">ESSAY</span>
            <span style="font-size:11px;font-weight:700;color:#374151;">Essay</span>
          </div>
          <pre style="margin:0;font-size:11px;color:#475569;line-height:1.7;font-family:monospace;background:#f8fafc;border-radius:6px;padding:8px;overflow-x:auto;">6. Explain in detail:
Essay: (teacher grades)</pre>
        </div>
      </div>

      <div style="padding:10px 14px;background:#f0f9ff;border:1px solid #bae6fd;border-radius:8px;font-size:12px;color:#0369a1;display:flex;align-items:center;gap:8px;">
        <i class="fa fa-lightbulb-o" style="font-size:14px;"></i>
        <span>Options can use <strong>a)</strong> or <strong>A.</strong> or <strong>1.</strong> format. Separate each question with a blank line.</span>
      </div>

    </div>
    <div class="cv-modal-foot" style="background:#fff; border-top:1px solid #e2e8f0;">
      <button class="btn-modal-cancel" onclick="closeModal('formatGuideModal')">Close</button>
    </div>
  </div>
</div>
<!-- ═══════════ SUBMISSIONS MODAL ═══════════ -->
<div class="cv-modal-overlay" id="subsModal">
  <div class="cv-modal" style="max-width:700px;">
    <div class="cv-modal-head" style="background:linear-gradient(135deg,#f59e0b,#d97706);">
      <h4 id="subsModalTitle"><i class="fa fa-list"></i> Submissions</h4>
      <button class="cv-modal-x" onclick="closeModal('subsModal')">&times;</button>
    </div>
    <div class="cv-modal-body" id="subsModalBody"><div style="text-align:center;padding:32px;color:#94a3b8;"><i class="fa fa-spinner fa-spin fa-2x"></i></div></div>
    <div class="cv-modal-foot"><button class="btn-modal-cancel" onclick="closeModal('subsModal')">Close</button></div>
  </div>
</div>

<!-- ═══════════ QUIZ RESULTS MODAL ═══════════ -->
<div class="cv-modal-overlay" id="quizResModal">
  <div class="cv-modal" style="max-width:640px;">
    <div class="cv-modal-head" style="background:linear-gradient(135deg,#8b5cf6,#6d28d9);">
      <h4 id="quizResTitle"><i class="fa fa-bar-chart"></i> Quiz Results</h4>
      <button class="cv-modal-x" onclick="closeModal('quizResModal')">&times;</button>
    </div>
    <div class="cv-modal-body" id="quizResBody"><div style="text-align:center;padding:32px;color:#94a3b8;"><i class="fa fa-spinner fa-spin fa-2x"></i></div></div>
    <div class="cv-modal-foot"><button class="btn-modal-cancel" onclick="closeModal('quizResModal')">Close</button></div>
  </div>
</div>

<!-- ═══════════ STUDENT ANSWERS MODAL ═══════════ -->
<div class="cv-modal-overlay" id="answersModal">
  <div class="cv-modal" style="max-width:680px;">
    <div class="cv-modal-head" style="background:linear-gradient(135deg,#8b5cf6,#6d28d9);">
      <h4 id="answersModalTitle"><i class="fa fa-eye"></i> Student Answers</h4>
      <button class="cv-modal-x" onclick="closeModal('answersModal')">&times;</button>
    </div>
    <div class="cv-modal-body" id="answersModalBody"><div style="text-align:center;padding:32px;color:#94a3b8;"><i class="fa fa-spinner fa-spin fa-2x"></i></div></div>
    <div class="cv-modal-foot"><button class="btn-modal-cancel" onclick="closeModal('answersModal')">Close</button></div>
  </div>
</div>

<?php endif; ?>

<?php if(!$isTeacher): ?>
<!-- ═══════════ SUBMIT ASSIGNMENT MODAL ═══════════ -->
<div class="cv-modal-overlay" id="submitAssignModal">
  <div class="cv-modal" style="max-width:500px;">
    <div class="cv-modal-head" style="background:linear-gradient(135deg,#f59e0b,#d97706);">
      <h4 id="submitAssignTitle"><i class="fa fa-upload"></i> Submit Assignment</h4>
      <button class="cv-modal-x" onclick="closeModal('submitAssignModal')">&times;</button>
    </div>
    <div class="cv-modal-body">
      <input type="hidden" id="submitAssignId">
      <div class="cv-field"><label>Remarks / Notes</label><textarea id="submitRemarks" class="cv-fc" placeholder="Optional notes for your teacher..."></textarea></div>
      <div class="cv-field" style="margin-bottom:0;">
        <label>Attach File (optional)</label>
        <div onclick="document.getElementById('submitFile').click()" style="border:2px dashed #d1d5db;border-radius:12px;padding:22px 20px;text-align:center;cursor:pointer;background:#f9fafb;">
          <i class="fa fa-paperclip" style="font-size:20px;color:#94a3b8;display:block;margin-bottom:8px;"></i>
          <p style="font-size:13px;color:#64748b;margin:0;">Click to attach a file</p>
          <div id="submitFileChosen" style="display:none;margin-top:8px;font-size:12px;font-weight:600;color:#f59e0b;"></div>
        </div>
        <input type="file" id="submitFile" style="display:none" accept=".pdf,.doc,.docx,.ppt,.pptx,.xls,.xlsx,.txt,.zip,.png,.jpg,.jpeg">
      </div>
      <div id="submitAssignAlert" style="display:none;margin-top:12px;"></div>
    </div>
    <div class="cv-modal-foot">
      <button class="btn-modal-cancel" onclick="closeModal('submitAssignModal')">Cancel</button>
      <button class="btn-modal-ok" id="btnSubmitAssign" style="background:linear-gradient(135deg,#f59e0b,#d97706);box-shadow:0 3px 10px rgba(245,158,11,.3);"><i class="fa fa-upload"></i> Submit</button>
    </div>
  </div>
</div>

<!-- ═══════════ TAKE QUIZ MODAL ═══════════ -->
<div class="cv-modal-overlay" id="takeQuizModal" style="padding:0;align-items:stretch;">
  <div class="cv-modal" style="max-width:100%;width:100%;height:100vh;max-height:100vh;border-radius:0;margin:0;display:flex;flex-direction:column;">
    <div class="cv-modal-head" style="background:linear-gradient(135deg,#8b5cf6,#6d28d9);flex-shrink:0;">
      <h4 id="takeQuizTitle"><i class="fa fa-question-circle"></i> Quiz</h4>
      <div style="display:flex;align-items:center;gap:10px;">
        <span id="quizTimer" style="display:none;"></span>
        <button class="cv-modal-x" onclick="closeModal('takeQuizModal')">&times;</button>
      </div>
    </div>
    <div id="quizViolationBar"><i class="fa fa-exclamation-triangle"></i> <span id="quizViolationMsg">Warning: suspicious activity detected</span></div>
    <div class="cv-modal-body" id="takeQuizBody" style="flex:1;overflow-y:auto;max-height:none;"><div style="text-align:center;padding:32px;color:#94a3b8;"><i class="fa fa-spinner fa-spin fa-2x"></i></div></div>
    <div class="cv-modal-foot" id="takeQuizFoot" style="display:none;flex-shrink:0;">
      <button class="btn-modal-cancel" onclick="closeModal('takeQuizModal')">Cancel</button>
      <button class="btn-modal-ok" id="btnSubmitQuiz" style="background:linear-gradient(135deg,#8b5cf6,#6d28d9);box-shadow:0 3px 10px rgba(139,92,246,.3);"><i class="fa fa-check"></i> Submit Quiz</button>
    </div>
  </div>
</div>
<?php endif; ?>

<script>

// ── Upload Module ──────────────────────────────────────────────────────────
(function(){
  var drop = document.getElementById('uplDrop');
  var fi   = document.getElementById('fileInput');
  if(!drop) return;
  var sel  = null;
  drop.addEventListener('dragover',  function(e){ e.preventDefault(); drop.style.borderColor='<?php echo $accent;?>'; });
  drop.addEventListener('dragleave', function(){ drop.style.borderColor='#d1d5db'; });
  drop.addEventListener('drop', function(e){ e.preventDefault(); drop.style.borderColor='#d1d5db'; if(e.dataTransfer.files.length) setFile(e.dataTransfer.files[0]); });
  fi.addEventListener('change', function(){ if(this.files.length) setFile(this.files[0]); });
  function setFile(f){ sel=f; document.getElementById('uplChosenName').textContent=f.name+' ('+fmt(f.size)+')'; document.getElementById('uplChosen').style.display='block'; }
  function fmt(b){ if(b>=1048576) return (b/1048576).toFixed(1)+' MB'; if(b>=1024) return (b/1024).toFixed(1)+' KB'; return b+' B'; }
  document.getElementById('btnUpload').addEventListener('click', function(){
    var file  = sel||(fi.files.length?fi.files[0]:null);
    if(!file) { showAlert('uplAlert','danger','Please select a file.'); return; }
    var title = file.name.replace(/\.[^/.]+$/, ''); // use filename (no extension) as title
    var fd = new FormData(); fd.append('class_id',CLASS_ID); fd.append('title',title); fd.append('file',file);
    document.getElementById('uplProg').style.display='block'; document.getElementById('uplAlert').style.display='none'; this.disabled=true;
    var xhr = new XMLHttpRequest(); xhr.open('POST','module_upload.php');
    xhr.upload.onprogress=function(e){ if(e.lengthComputable){ var p=Math.round(e.loaded/e.total*100); document.getElementById('uplFill').style.width=p+'%'; document.getElementById('uplPct').textContent=p+'%'; } };
    xhr.onload=function(){ document.getElementById('btnUpload').disabled=false; document.getElementById('uplProg').style.display='none'; try{ var r=JSON.parse(xhr.responseText); if(r.success){ showAlert('uplAlert','success','Uploaded!'); setTimeout(function(){ location.reload(); },1000); } else showAlert('uplAlert','danger',r.msg||'Failed'); }catch(e){ showAlert('uplAlert','danger','Error'); } };
    xhr.onerror=function(){ document.getElementById('btnUpload').disabled=false; document.getElementById('uplProg').style.display='none'; showAlert('uplAlert','danger','Upload failed.'); };
    xhr.send(fd);
  });
})();

<?php if($isTeacher): ?>
// ── Create Assignment ──────────────────────────────────────────────────────
document.getElementById('btnCreateAssign').addEventListener('click', function(){
  var title = document.getElementById('aTitle').value.trim();
  if(!title){ showAlert('assignAlert','danger','Title is required.'); return; }
  this.disabled=true; this.innerHTML='<i class="fa fa-spinner fa-spin"></i> Saving...';
  var btn = this;
  $.post('assignment_handler.php',{ action:'create', class_id:CLASS_ID, title:title, instructions:$('#aInstructions').val(), points:$('#aPoints').val(), due_date:$('#aDueDate').val(), term:$('#aTerm').val() },function(r){
    btn.disabled=false; btn.innerHTML='<i class="fa fa-save"></i> Create';
    if(r.success){ showAlert('assignAlert','success','Assignment created!'); setTimeout(function(){ location.href='class_view.php?id='+CLASS_ID+'&tab=classwork'; },900); }
    else showAlert('assignAlert','danger',r.msg||'Failed');
  },'json');
});

function deleteAssignment(id){
  if(!confirm('Delete this assignment and all submissions?')) return;
  $.post('assignment_handler.php',{action:'delete',id:id},function(r){ if(r.success) location.reload(); else alert(r.msg); },'json');
}

// ── View Submissions ───────────────────────────────────────────────────────
function viewSubmissions(assignId, title){
  document.getElementById('subsModalTitle').innerHTML='<i class="fa fa-list"></i> '+title;
  document.getElementById('subsModalBody').innerHTML='<div style="text-align:center;padding:32px;color:#94a3b8;"><i class="fa fa-spinner fa-spin fa-2x"></i></div>';
  openModal('subsModal');
  $.get('classwork_data.php',{action:'submissions',assignment_id:assignId},function(r){
    if(!r.success){ document.getElementById('subsModalBody').innerHTML='<p style="color:#ef4444;">'+r.msg+'</p>'; return; }
    var subs = r.submissions;
    if(!subs.length){ document.getElementById('subsModalBody').innerHTML='<div style="text-align:center;padding:32px;color:#94a3b8;"><i class="fa fa-inbox fa-2x" style="display:block;margin-bottom:10px;"></i>No submissions yet</div>'; return; }
    var html='<table class="sub-table"><thead><tr><th>Student</th><th>File</th><th>Remarks</th><th>Grade</th><th></th></tr></thead><tbody>';
    subs.forEach(function(s){
      html+='<tr><td><strong>'+s.student_name+'</strong></td>';
      html+='<td>'+(s.file_name?'<a href="submission_download.php?id='+s.id+'" style="color:#1792bb;font-size:12px;"><i class="fa fa-download"></i> '+s.original_name+'</a>':'<span style="color:#94a3b8;font-size:12px;">No file</span>')+'</td>';
      html+='<td style="font-size:12px;color:#64748b;">'+(s.remarks||'—')+'</td>';
      html+='<td><input type="number" class="grade-input" id="grade_'+s.id+'" value="'+(s.grade!==null?s.grade:'')+'" min="0" placeholder="—"></td>';
      html+='<td><button onclick="saveGrade('+s.id+')" style="padding:5px 10px;background:linear-gradient(135deg,#10b981,#059669);color:#fff;border:none;border-radius:7px;font-size:11px;font-weight:700;cursor:pointer;">Save</button></td></tr>';
    });
    html+='</tbody></table>';
    document.getElementById('subsModalBody').innerHTML=html;
  },'json');
}

function saveGrade(subId){
  var g = document.getElementById('grade_'+subId).value;
  $.post('assignment_handler.php',{action:'grade',sub_id:subId,grade:g},function(r){ if(r.success) alert('Grade saved!'); },'json');
}

// ── Smart Import Parser ────────────────────────────────────────────────────
var _parsedQuestions = [];

function insertTemplate(type){
  var textarea = document.getElementById('qImportText');
  var start = textarea.selectionStart;
  var end = textarea.selectionEnd;
  var text = textarea.value;
  
  // Choose standard templates
  var templates = {
    multiple_choice: "\n\n1. Question text here?\na) Option A\nb) Option B\nc) Option C\nd) Option D\nAnswer: a\nPoints: 2\n\n",
    true_false: "\n\n2. Statement here?\nAnswer: True\nPoints: 1\n\n",
    identification: "\n\n3. Question here?\nAnswer: exact word\nPoints: 3\n\n",
    enumeration: "\n\n4. List items here:\nEnum: item1, item2, item3\nPoints: 5\n\n",
    modified_true_false: "\n\n5. Statement here?\nMTF: False — correction\nPoints: 2\n\n",
    essay: "\n\n6. Question here?\nEssay: (teacher grades)\nPoints: 10\n\n"
  };
  var template = templates[type] || "";
  textarea.value = text.substring(0, start) + template + text.substring(end);
  textarea.focus();
  textarea.selectionStart = textarea.selectionEnd = start + template.length;
  updateTextareaCounts();
}

function clearImportText(){
  if(confirm("Are you sure you want to clear the questions?")){
    document.getElementById('qImportText').value = '';
    updateTextareaCounts();
  }
}

function updateTextareaCounts(){
  var textarea = document.getElementById('qImportText');
  var lineNumbers = document.getElementById('lineNumbers');
  if(!textarea || !lineNumbers) return;
  
  var lines = textarea.value.split('\n');
  var linesCount = lines.length;
  
  var lineNumsHtml = '';
  for (var i = 1; i <= linesCount; i++) {
    lineNumsHtml += '<div>' + i + '</div>';
  }
  lineNumbers.innerHTML = lineNumsHtml;
  
  // Keep line numbers scrolled in sync
  lineNumbers.scrollTop = textarea.scrollTop;

  // character count
  document.getElementById('linesLabel').textContent = "Lines: " + linesCount;
  document.getElementById('charsLabel').textContent = "Characters: " + textarea.value.length;
}

function openNewQuizModal(){
  openModal('quizModal');
  setTimeout(function(){
    updateTextareaCounts();
    initQuizUploadDragAndDrop();
  }, 100);
}

function switchQuizEditorTab(mode){
  var tabPaste = document.getElementById('tabPasteQ');
  var tabUpload = document.getElementById('tabUploadF');
  var editorContainer = document.getElementById('quizEditorContainer');
  var uploadWorkspace = document.getElementById('quizUploadWorkspace');
  
  if(mode === 'paste'){
    tabPaste.classList.add('active');
    tabUpload.classList.remove('active');
    editorContainer.style.display = 'flex';
    uploadWorkspace.style.display = 'none';
  } else if(mode === 'upload'){
    tabUpload.classList.add('active');
    tabPaste.classList.remove('active');
    editorContainer.style.display = 'none';
    uploadWorkspace.style.display = 'flex';
  }
}

function handleQuizFileSelect(input){
  if(!input.files || !input.files.length) return;
  var file = input.files[0];
  
  var reader = new FileReader();
  reader.onload = function(e){
    var text = e.target.result;
    document.getElementById('qImportText').value = text;
    updateTextareaCounts();
    
    // Switch tab back to editor
    switchQuizEditorTab('paste');
    
    // Auto-parse & preview
    parseAndPreview();
  };
  reader.readAsText(file);
  input.value = '';
}

var _quizDragDropInited = false;
function initQuizUploadDragAndDrop(){
  if(_quizDragDropInited) return;
  var dropZone = document.getElementById('quizUploadWorkspace');
  if(!dropZone) return;
  
  ['dragenter', 'dragover', 'dragleave', 'drop'].forEach(function(eventName){
    dropZone.addEventListener(eventName, function(e){
      e.preventDefault();
      e.stopPropagation();
    }, false);
  });
  
  ['dragenter', 'dragover'].forEach(function(eventName){
    dropZone.addEventListener(eventName, function(){
      dropZone.style.borderColor = '#8b5cf6';
      dropZone.style.background = '#f5f3ff';
    }, false);
  });
  
  ['dragleave', 'drop'].forEach(function(eventName){
    dropZone.addEventListener(eventName, function(){
      dropZone.style.borderColor = '#cbd5e1';
      dropZone.style.background = '#f9fafb';
    }, false);
  });
  
  dropZone.addEventListener('drop', function(e){
    var dt = e.dataTransfer;
    var files = dt.files;
    var fileInput = document.getElementById('quizFileInput');
    if(fileInput && files.length){
      fileInput.files = files;
      handleQuizFileSelect(fileInput);
    }
  }, false);
  
  _quizDragDropInited = true;
}

function parseAndPreview(){
  var text = document.getElementById('qImportText').value.trim();
  if(!text){ showImportAlert('danger','Please paste your questions first.'); return; }

  _parsedQuestions = parseQuizText(text);

  if(!_parsedQuestions.length){
    showImportAlert('danger','Could not parse any questions. Check the format and try again.');
    return;
  }

  document.getElementById('importAlert').style.display='none';

  var totalPts = _parsedQuestions.reduce(function(s,q){ return s+(q.points||1); },0);
  document.getElementById('importPreviewCount').textContent = _parsedQuestions.length + " Question" + (_parsedQuestions.length!==1?'s':'') + " Detected (" + totalPts + " pts)";

  var html = '';
  _parsedQuestions.forEach(function(q,i){
    var typeKey   = q.question_type; 
    var typeShort = {
      multiple_choice: 'mc',
      true_false: 'tf',
      identification: 'id',
      enumeration: 'enum',
      modified_true_false: 'mtf',
      essay: 'essay'
    }[typeKey] || 'id';

    var typeLabel = {
      multiple_choice: 'MC',
      true_false: 'T/F',
      identification: 'ID',
      enumeration: 'ENUM',
      modified_true_false: 'MTF',
      essay: 'ESSAY'
    }[typeKey] || 'ID';

    var typeBg = {
      multiple_choice: '#ede9fe',
      true_false: '#dcfce7',
      identification: '#fef3c7',
      enumeration: '#dbeafe',
      modified_true_false: '#fee2e2',
      essay: '#f3f4f6'
    }[typeKey] || '#f3f4f6';

    var typeClr = {
      multiple_choice: '#5b21b6',
      true_false: '#166534',
      identification: '#92400e',
      enumeration: '#1d4ed8',
      modified_true_false: '#991b1b',
      essay: '#374151'
    }[typeKey] || '#374151';

    html += '<div class="quiz-preview-card card-border-' + typeShort + '">'
      + '<div class="quiz-preview-card-head">'
      + '<div class="quiz-q-num num-bg-' + typeShort + '">' + (i+1) + '</div>'
      + '<div class="quiz-q-text">' + q.question_text + '</div>'
      + '<div class="quiz-card-badge" style="background:' + typeBg + ';color:' + typeClr + ';">' + typeLabel + '</div>'
      + '</div>';

    // MC Options
    if(typeKey === 'multiple_choice' && q.options && q.options.length){
      html += '<div class="quiz-preview-options">';
      q.options.forEach(function(opt){
        var isCorrect = opt === q.correct_answer;
        var optClass = isCorrect ? 'quiz-preview-opt correct' : 'quiz-preview-opt';
        var optIcon = isCorrect ? '<i class="fa fa-check-circle"></i> ' : '<i class="fa fa-circle-o"></i> ';
        html += '<div class="' + optClass + '">' + optIcon + opt + '</div>';
      });
      html += '</div>';
    } 
    // True/False, ID, Enumeration, Modified T/F, Essay answers
    else {
      var correctTxt = q.correct_answer || '—';
      if(typeKey === 'essay'){
        correctTxt = 'Teacher grades manually';
      }
      var ansIcon = typeKey === 'essay' ? '<i class="fa fa-pencil"></i> ' : '<i class="fa fa-check"></i> ';
      html += '<div class="quiz-preview-answer-box">'
        + '<div class="quiz-answer-col correct" style="grid-column: 1 / span 2;">'
        + '<div class="quiz-col-lbl">Correct Answer</div>'
        + '<div class="quiz-col-val">' + ansIcon + correctTxt + '</div>'
        + '</div>'
        + '</div>';
    }

    // Dynamic inputs: pts & topic
    html += '<div class="quiz-card-inputs">'
      + '<div class="quiz-card-input-group">'
      + '<label><i class="fa fa-tag"></i> Topic:</label>'
      + '<input type="text" value="' + (q.topic||'') + '" onchange="updateQuestionTopic(' + i + ',this.value)" placeholder="e.g. Loops" style="width:130px;height:28px;">'
      + '</div>'
      + '<div class="quiz-card-input-group">'
      + '<label>Points:</label>'
      + '<input type="number" min="1" max="100" value="' + (q.points||1) + '" onchange="updateQuestionPoints(' + i + ',this.value)" style="width:50px;height:28px;font-weight:700;text-align:center;">'
      + '</div>'
      + '</div>'
      + '</div>';
  });

  document.getElementById('importPreviewList').innerHTML = html;
  
  // Update banner tip
  var tipBanner = document.getElementById('quizPreviewTipBanner');
  var tipText   = document.getElementById('quizPreviewTipText');
  if(tipBanner && tipText){
    tipBanner.style.background = '#f3e8ff';
    tipBanner.style.borderColor = '#e9d5ff';
    tipBanner.style.color = '#6b21a8';
    tipText.innerHTML = 'Looks good! Click <strong>"Create Quiz"</strong> at the bottom right to finalize.';
  }
}

function updateQuestionPoints(idx, val){
  var pts = Math.max(1, parseInt(val)||1);
  if(_parsedQuestions[idx]) _parsedQuestions[idx].points = pts;
  // Update total display
  var total = _parsedQuestions.reduce(function(s,q){ return s+(q.points||1); },0);
  var el = document.getElementById('previewTotalPts');
  if(el) el.textContent = total+' pt'+(total!==1?'s':'')+' total';
}

function updateQuestionTopic(idx, val){
  if(_parsedQuestions[idx]) _parsedQuestions[idx].topic = val.trim();
}

function parseQuizText(text){
  var questions = [];

  // Normalize line endings
  text = text.replace(/\r\n/g, '\n').replace(/\r/g, '\n');

  // ── Pre-process: detect section headers like "Essay", "Multiple Choice", etc.
  // Replace section headers with a marker so questions below inherit the type
  var currentSectionType = null;
  var processedLines = [];

  text.split('\n').forEach(function(line){
    var trimmed = line.trim();
    // Detect standalone section headers (whole line is just a type keyword)
    if(/^essay\s*[:：]?\s*$/i.test(trimmed)){
      currentSectionType = 'essay'; return;
    }
    if(/^(multiple[\s\-]?choice|mc)\s*[:：]?\s*$/i.test(trimmed)){
      currentSectionType = 'multiple_choice'; return;
    }
    if(/^(true[\s\/]?false|t\/f)\s*[:：]?\s*$/i.test(trimmed)){
      currentSectionType = 'true_false'; return;
    }
    if(/^(identification|identify)\s*[:：]?\s*$/i.test(trimmed)){
      currentSectionType = 'identification'; return;
    }
    if(/^(enumeration|enum)\s*[:：]?\s*$/i.test(trimmed)){
      currentSectionType = 'enumeration'; return;
    }
    if(/^(modified[\s\-]?true[\s\/]?false|mtf)\s*[:：]?\s*$/i.test(trimmed)){
      currentSectionType = 'modified_true_false'; return;
    }
    // Tag numbered lines with current section type
    if(currentSectionType && /^\d+[\.\)\:]\s/.test(trimmed)){
      processedLines.push('__SECTION__'+currentSectionType+'__'+line);
    } else {
      processedLines.push(line);
    }
  });

  text = processedLines.join('\n');

  // Split by question numbers
  var blocks = text.split(/\n(?=(?:__SECTION__\w+__)?\s*\d+[\.\)\:]\s)/);
  if(blocks.length <= 1) blocks = text.split(/\n\s*\n/);

  blocks.forEach(function(block){
    block = block.trim();
    if(!block) return;

    var lines = block.split('\n').map(function(l){ return l.trim(); }).filter(Boolean);
    if(!lines.length) return;

    // Extract section type tag if present
    var forcedType = null;
    var firstLine = lines[0];
    var sectionMatch = firstLine.match(/^__SECTION__(\w+)__(.+)/);
    if(sectionMatch){
      forcedType = sectionMatch[1];
      lines[0]   = sectionMatch[2].trim();
    }

    // Remove leading number from question text
    var qText = lines[0].replace(/^\s*\d+[\.\)\:]\s*/, '').trim();
    if(!qText) return;

    var options       = [];
    var correctAnswer = '';
    var questionType  = forcedType || 'identification';
    var isEssay       = (forcedType === 'essay');
    var topic         = '';
    var parsedPoints  = 1;

    lines.slice(1).forEach(function(line){
      // Topic line
      var topicMatch = line.match(/^Topic\s*[:：]\s*(.+)/i);
      if(topicMatch){ topic = topicMatch[1].trim(); return; }
      // Inline essay keyword — "Essay:" alone OR "Essay: some note" OR "[essay]"
      if(/^[\(\[]?essay[\)\]]?\s*[:：]/i.test(line) || /^[\(\[]?essay[\)\]]?\s*$/i.test(line)){
        isEssay = true; questionType = 'essay'; correctAnswer = ''; return;
      }
      // MTF
      var mtfMatch = line.match(/^MTF\s*[:：]\s*(.+)/i);
      if(mtfMatch){ correctAnswer = mtfMatch[1].trim(); questionType = 'modified_true_false'; return; }
      // Enumeration
      var enumMatch = line.match(/^Enum(?:eration)?\s*[:：]\s*(.+)/i);
      if(enumMatch){ correctAnswer = enumMatch[1].trim(); questionType = 'enumeration'; return; }
      // Answer line
      var ansMatch = line.match(/^(?:Answer|Ans)\s*[:：]\s*(.+)/i);
      if(ansMatch){
        var ans = ansMatch[1].trim();
        // Detect essay placeholder answers like "(teacher grades)", "N/A", "manual"
        if(/^\(?\s*(teacher\s*(grades?|checks?|marks?)|manual\s*grad|n\/?a)\s*\)?.*$/i.test(ans)){
          isEssay = true; questionType = 'essay'; correctAnswer = ''; return;
        }
        if(/^[a-dA-D]$/.test(ans) && options.length){
          var idx = ans.toLowerCase().charCodeAt(0) - 97;
          correctAnswer = options[idx] || ans;
        } else if(/^true$/i.test(ans)){
          correctAnswer = 'true'; questionType = 'true_false';
        } else if(/^false$/i.test(ans)){
          correctAnswer = 'false'; questionType = 'true_false';
        } else {
          correctAnswer = ans;
        }
        return;
      }
      // Points line  e.g. "Points: 5"  or  "pts: 2"
      var ptsMatch = line.match(/^(?:Points?|pts?)\s*[:：]\s*(\d+)/i);
      if(ptsMatch){ parsedPoints = Math.max(1, parseInt(ptsMatch[1])||1); return; }
      // Options (MC)
      if(!isEssay && questionType !== 'enumeration' && questionType !== 'modified_true_false'){
        var optMatch = line.match(/^[a-dA-D1-4][\.\)]\s*(.+)/);
        if(optMatch){ options.push(optMatch[1].trim()); questionType = 'multiple_choice'; }
      }
    });

    // True/False auto-detect
    if(options.length === 2){
      var o = options.map(function(x){ return x.toLowerCase().trim(); });
      if((o[0]==='true'&&o[1]==='false')||(o[0]==='false'&&o[1]==='true')){
        questionType = 'true_false'; options = [];
      }
    }

    // Accept if: has answer, is essay (any detection path), or has MC options
    if(correctAnswer || isEssay || questionType === 'essay' || options.length > 0){
      questions.push({
        question_text: qText,
        question_type: questionType,
        options:       options,
        correct_answer:correctAnswer,
        points:        parsedPoints,
        topic:         topic
      });
    }
  });

  return questions;
}

function showImportAlert(type, msg){
  var el = document.getElementById('importAlert');
  el.style.cssText='padding:10px 13px;border-radius:9px;font-size:12px;display:flex;align-items:flex-start;gap:8px;margin-top:10px;'
    +(type==='success'?'background:#f0fdf4;color:#166534;border:1px solid #bbf7d0;':'background:#fef2f2;color:#991b1b;border:1px solid #fecaca;');
  el.innerHTML='<i class="fa fa-'+(type==='success'?'check-circle':'exclamation-circle')+'"></i> '+msg;
  el.style.display='flex';
}

document.getElementById('btnCreateQuiz').addEventListener('click', function(){
  var title = document.getElementById('qTitle').value.trim();
  if(!title){ showAlert('quizAlert','danger','Title is required.'); return; }

  var questions = _parsedQuestions;
  if(!questions.length){
    var text = document.getElementById('qImportText').value.trim();
    if(!text){ showAlert('quizAlert','danger','Please paste your questions first.'); return; }
    questions = parseQuizText(text);
  }
  if(!questions.length){ showAlert('quizAlert','danger','Could not parse any questions. Check the format.'); return; }

  this.disabled=true; this.innerHTML='<i class="fa fa-spinner fa-spin"></i> Saving...';
  var btn=this;
  $.post('quiz_handler.php',{ action:'create', class_id:CLASS_ID, title:title, time_limit:$('#qTimeLimit').val(), due_date:$('#qDueDate').val(), shuffle_questions:$('#qShuffleQ').is(':checked')?1:0, shuffle_answers:$('#qShuffleA').is(':checked')?1:0, questions:JSON.stringify(questions), term:$('#qTerm').val() },function(r){
    btn.disabled=false; btn.innerHTML='<i class="fa fa-save"></i> Create Quiz';
    if(r.success){ showAlert('quizAlert','success','Quiz created!'); setTimeout(function(){ location.href='class_view.php?id='+CLASS_ID+'&tab=classwork'; },900); }
    else showAlert('quizAlert','danger',r.msg||'Failed');
  },'json');
});

function deleteQuiz(id){
  if(!confirm('Delete this quiz and all submissions?')) return;
  $.post('quiz_handler.php',{action:'delete',id:id},function(r){ if(r.success) location.reload(); else alert(r.msg); },'json');
}

var _currentQuizId = null;

function viewQuizResults(quizId, title){
  _currentQuizId = quizId;
  document.getElementById('quizResTitle').innerHTML='<i class="fa fa-bar-chart"></i> '+title;
  document.getElementById('quizResBody').innerHTML='<div style="text-align:center;padding:32px;color:#94a3b8;"><i class="fa fa-spinner fa-spin fa-2x"></i></div>';
  openModal('quizResModal');
  $.get('classwork_data.php',{action:'quiz_results',quiz_id:quizId},function(r){
    if(!r.success){ document.getElementById('quizResBody').innerHTML='<p style="color:#ef4444;padding:20px;">'+r.msg+'</p>'; return; }
    var subs=r.submissions, total_students=subs.length;
    if(!total_students){
      document.getElementById('quizResBody').innerHTML='<div style="text-align:center;padding:48px 24px;color:#94a3b8;"><i class="fa fa-inbox fa-2x" style="display:block;margin-bottom:12px;"></i><p style="margin:0;">No submissions yet</p></div>';
      return;
    }
    // Summary stats
    var totalScore=0, passed=0;
    subs.forEach(function(s){ totalScore+=parseFloat(s.score||0); if(s.total_points>0&&(s.score/s.total_points)>=0.75) passed++; });
    var avg = total_students>0?(totalScore/total_students).toFixed(1):0;
    var avgPct = subs[0]&&subs[0].total_points>0?Math.round((avg/subs[0].total_points)*100):0;

    var html='<div style="display:grid;grid-template-columns:repeat(3,1fr);gap:12px;margin-bottom:20px;">'
      +'<div style="background:#f0fdf4;border:1px solid #bbf7d0;border-radius:12px;padding:14px;text-align:center;"><div style="font-size:22px;font-weight:800;color:#166534;">'+total_students+'</div><div style="font-size:11px;color:#64748b;font-weight:600;">Submitted</div></div>'
      +'<div style="background:#eff6ff;border:1px solid #bfdbfe;border-radius:12px;padding:14px;text-align:center;"><div style="font-size:22px;font-weight:800;color:#1d4ed8;">'+avg+'</div><div style="font-size:11px;color:#64748b;font-weight:600;">Avg Score</div></div>'
      +'<div style="background:#fdf4ff;border:1px solid #e9d5ff;border-radius:12px;padding:14px;text-align:center;"><div style="font-size:22px;font-weight:800;color:#7c3aed;">'+avgPct+'%</div><div style="font-size:11px;color:#64748b;font-weight:600;">Avg %</div></div>'
      +'</div>';

    html+='<div style="overflow-x:auto;"><table style="width:100%;border-collapse:collapse;">'
      +'<thead><tr style="background:#f8fafc;">'
      +'<th style="padding:10px 14px;font-size:11px;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:.5px;border-bottom:1px solid #e2e8f0;text-align:left;">Student</th>'
      +'<th style="padding:10px 14px;font-size:11px;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:.5px;border-bottom:1px solid #e2e8f0;text-align:center;">Score</th>'
      +'<th style="padding:10px 14px;font-size:11px;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:.5px;border-bottom:1px solid #e2e8f0;text-align:center;">%</th>'
      +'<th style="padding:10px 14px;font-size:11px;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:.5px;border-bottom:1px solid #e2e8f0;text-align:center;">Grade</th>'
      +'<th style="padding:10px 14px;font-size:11px;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:.5px;border-bottom:1px solid #e2e8f0;text-align:center;">Integrity</th>'
      +'<th style="padding:10px 14px;font-size:11px;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:.5px;border-bottom:1px solid #e2e8f0;text-align:left;">Submitted</th>'
      +'<th style="padding:10px 14px;font-size:11px;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:.5px;border-bottom:1px solid #e2e8f0;text-align:center;">Answers</th>'
      +'</tr></thead><tbody>';

    subs.forEach(function(s){
      var pct = s.total_points>0?Math.round((s.score/s.total_points)*100):0;
      var grade, gclr, gbg;
      if(pct>=90){grade='A';gclr='#166534';gbg='#dcfce7';}
      else if(pct>=80){grade='B';gclr='#1d4ed8';gbg='#dbeafe';}
      else if(pct>=70){grade='C';gclr='#92400e';gbg='#fef3c7';}
      else if(pct>=60){grade='D';gclr='#c2410c';gbg='#ffedd5';}
      else{grade='F';gclr='#991b1b';gbg='#fee2e2';}

      var bar = '<div style="background:#e2e8f0;border-radius:99px;height:6px;width:80px;overflow:hidden;display:inline-block;vertical-align:middle;margin-left:6px;"><div style="height:100%;border-radius:99px;width:'+pct+'%;background:'+(pct>=75?'#10b981':pct>=50?'#f59e0b':'#ef4444')+';"></div></div>';

      // Integrity cell
      var tabSw = s.tab_switches || 0;
      var fsEx  = s.fullscreen_exits || 0;
      var totalViolations = tabSw + fsEx;
      var integrityHtml;
      if(totalViolations === 0){
        integrityHtml = '<span style="background:#dcfce7;color:#166534;padding:3px 9px;border-radius:20px;font-size:11px;font-weight:700;"><i class="fa fa-check"></i> Clean</span>';
      } else {
        var flagClr = totalViolations >= 5 ? '#991b1b' : '#92400e';
        var flagBg  = totalViolations >= 5 ? '#fee2e2' : '#fef3c7';
        integrityHtml = '<span style="background:'+flagBg+';color:'+flagClr+';padding:3px 9px;border-radius:20px;font-size:11px;font-weight:700;" title="Tab switches: '+tabSw+' | Fullscreen exits: '+fsEx+'">'
          +'<i class="fa fa-exclamation-triangle"></i> '+totalViolations+' flag'+(totalViolations!==1?'s':'')+'</span>';
      }

      html+='<tr style="border-bottom:1px solid #f1f5f9;">'
        +'<td style="padding:12px 14px;"><strong style="font-size:13px;color:#0f172a;">'+s.student_name+'</strong></td>'
        +'<td style="padding:12px 14px;text-align:center;font-weight:700;font-size:14px;color:#0f172a;">'+s.score+' <span style="color:#94a3b8;font-weight:400;font-size:12px;">/ '+s.total_points+'</span></td>'
        +'<td style="padding:12px 14px;text-align:center;">'+pct+'%'+bar+'</td>'
        +'<td style="padding:12px 14px;text-align:center;"><span style="background:'+gbg+';color:'+gclr+';padding:3px 10px;border-radius:20px;font-size:12px;font-weight:700;">'+grade+'</span></td>'
        +'<td style="padding:12px 14px;text-align:center;">'+integrityHtml+'</td>'
        +'<td style="padding:12px 14px;font-size:12px;color:#64748b;">'+s.submitted_at+'</td>'
        +'<td style="padding:12px 14px;text-align:center;">'
        +'<button onclick="viewStudentAnswers('+_currentQuizId+',\''+s.student_code+'\')" style="padding:5px 12px;background:linear-gradient(135deg,#8b5cf6,#6d28d9);color:#fff;border:none;border-radius:7px;font-size:11px;font-weight:700;cursor:pointer;"><i class="fa fa-eye"></i> Answers</button>'
        +'</td>'
        +'</tr>';
    });
    html+='</tbody></table></div>';
    document.getElementById('quizResBody').innerHTML=html;
  },'json');
}

function viewStudentAnswers(quizId, studentCode){
  document.getElementById('answersModalTitle').innerHTML='<i class="fa fa-eye"></i> Student Answers';
  document.getElementById('answersModalBody').innerHTML='<div style="text-align:center;padding:32px;color:#94a3b8;"><i class="fa fa-spinner fa-spin fa-2x"></i></div>';
  openModal('answersModal');
  $.get('classwork_data.php',{action:'student_answers',quiz_id:quizId,student_code:studentCode},function(r){
    if(!r.success){ document.getElementById('answersModalBody').innerHTML='<p style="color:#ef4444;padding:20px;">'+r.msg+'</p>'; return; }

    var pct = r.total_points>0?Math.round((r.score/r.total_points)*100):0;
    var tabSw = r.tab_switches||0, fsEx = r.fullscreen_exits||0, totalV = tabSw+fsEx;
    var intClr = totalV===0?'#166534':(totalV>=5?'#991b1b':'#92400e');
    var intBg  = totalV===0?'#dcfce7':(totalV>=5?'#fee2e2':'#fef3c7');
    var intTxt = totalV===0?'✅ Clean':'⚠ '+totalV+' flag'+(totalV!==1?'s':'')+' (Tabs: '+tabSw+', Fullscreen: '+fsEx+')';

    var html = '<div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:14px 18px;margin-bottom:18px;display:grid;grid-template-columns:repeat(4,1fr);gap:12px;text-align:center;">'
      +'<div><div style="font-size:20px;font-weight:800;color:#0f172a;">'+r.score+'/'+r.total_points+'</div><div style="font-size:11px;color:#64748b;">Score</div></div>'
      +'<div><div style="font-size:20px;font-weight:800;color:#8b5cf6;">'+pct+'%</div><div style="font-size:11px;color:#64748b;">Percentage</div></div>'
      +'<div><div style="font-size:12px;font-weight:700;padding:4px 8px;border-radius:8px;background:'+intBg+';color:'+intClr+';">'+intTxt+'</div><div style="font-size:11px;color:#64748b;margin-top:4px;">Integrity</div></div>'
      +'<div><div style="font-size:12px;font-weight:600;color:#64748b;">'+r.submitted_at+'</div><div style="font-size:11px;color:#64748b;">Submitted</div></div>'
      +'</div>';

    r.questions.forEach(function(q,i){
      var typeLabel = {multiple_choice:'MC',true_false:'T/F',modified_true_false:'MTF',enumeration:'ENUM',essay:'ESSAY',identification:'ID'}[q.question_type]||'ID';
      var typeBg    = {multiple_choice:'#dbeafe',true_false:'#dcfce7',modified_true_false:'#fee2e2',enumeration:'#dbeafe',essay:'#f3f4f6',identification:'#fef3c7'}[q.question_type]||'#f3f4f6';
      var typeClr   = {multiple_choice:'#1d4ed8',true_false:'#166534',modified_true_false:'#991b1b',enumeration:'#1d4ed8',essay:'#374151',identification:'#92400e'}[q.question_type]||'#374151';

      var given   = q.given_answer || '<em style="color:#94a3b8;">No answer</em>';
      var correct = q.correct_answer || '—';

      var statusIcon, statusBg, statusBorder;
      if(q.is_correct === null){
        statusIcon='<span style="background:#f3f4f6;color:#374151;padding:2px 8px;border-radius:6px;font-size:11px;font-weight:700;">Manual</span>';
        statusBg='#fff'; statusBorder='#e2e8f0';
      } else if(q.is_correct){
        statusIcon='<span style="background:#dcfce7;color:#166534;padding:2px 8px;border-radius:6px;font-size:11px;font-weight:700;">✓ Correct</span>';
        statusBg='#f0fdf4'; statusBorder='#bbf7d0';
      } else {
        statusIcon='<span style="background:#fee2e2;color:#991b1b;padding:2px 8px;border-radius:6px;font-size:11px;font-weight:700;">✗ Wrong</span>';
        statusBg='#fff'; statusBorder='#fecaca';
      }

      html+='<div style="background:'+statusBg+';border:1.5px solid '+statusBorder+';border-radius:12px;padding:14px 16px;margin-bottom:10px;">'
        +'<div style="display:flex;align-items:flex-start;gap:10px;margin-bottom:10px;">'
        +'<span style="background:'+typeBg+';color:'+typeClr+';padding:2px 8px;border-radius:5px;font-size:10px;font-weight:800;flex-shrink:0;">'+typeLabel+'</span>'
        +'<div style="flex:1;font-size:13px;font-weight:600;color:#0f172a;line-height:1.5;">'+(i+1)+'. '+q.question_text+'</div>'
        +'<div style="flex-shrink:0;">'+statusIcon+'</div>'
        +'</div>';

      // Show options for MC
      if(q.question_type==='multiple_choice' && q.options && q.options.length){
        html+='<div style="display:flex;flex-direction:column;gap:4px;margin-bottom:8px;">';
        q.options.forEach(function(opt){
          var isGiven   = opt === q.given_answer;
          var isCorrect = opt === q.correct_answer;
          var bg = isCorrect?'#dcfce7':(isGiven&&!isCorrect?'#fee2e2':'#f8fafc');
          var clr= isCorrect?'#166534':(isGiven&&!isCorrect?'#991b1b':'#64748b');
          var icon = isCorrect?'✓ ':(isGiven&&!isCorrect?'✗ ':'○ ');
          html+='<div style="padding:6px 10px;border-radius:7px;background:'+bg+';color:'+clr+';font-size:12px;font-weight:'+(isCorrect||isGiven?'700':'400')+';">'+icon+opt+'</div>';
        });
        html+='</div>';
      } else {
        html+='<div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;">'
          +'<div style="background:#f8fafc;border-radius:8px;padding:8px 12px;">'
          +'<div style="font-size:10px;font-weight:700;color:#94a3b8;margin-bottom:3px;">STUDENT ANSWER</div>'
          +'<div style="font-size:13px;color:#0f172a;font-weight:600;">'+given+'</div>'
          +'</div>'
          +'<div style="background:#f0fdf4;border-radius:8px;padding:8px 12px;">'
          +'<div style="font-size:10px;font-weight:700;color:#94a3b8;margin-bottom:3px;">CORRECT ANSWER</div>'
          +'<div style="font-size:13px;color:#166534;font-weight:600;">'+correct+'</div>'
          +'</div>'
          +'</div>';
      }

      html+='<div style="text-align:right;margin-top:8px;font-size:11px;color:#64748b;font-weight:600;">'+(q.earned_points!==undefined&&q.is_correct!==null?q.earned_points+' / '+q.points+' pts':'Manual grading')+'</div>';
      html+='</div>';
    });

    document.getElementById('answersModalTitle').innerHTML='<i class="fa fa-eye"></i> '+r.student_name+' — Answers';
    document.getElementById('answersModalBody').innerHTML=html;
  },'json');
}
<?php endif; ?>

<?php if(!$isTeacher): ?>
// ── Submit Assignment ──────────────────────────────────────────────────────
function submitAssignment(id, title){
  document.getElementById('submitAssignId').value = id;
  document.getElementById('submitAssignTitle').innerHTML='<i class="fa fa-upload"></i> '+title;
  document.getElementById('submitRemarks').value='';
  document.getElementById('submitFile').value='';
  document.getElementById('submitFileChosen').style.display='none';
  document.getElementById('submitAssignAlert').style.display='none';
  openModal('submitAssignModal');
}
document.getElementById('submitFile').addEventListener('change', function(){
  if(this.files.length){ document.getElementById('submitFileChosen').textContent=this.files[0].name; document.getElementById('submitFileChosen').style.display='block'; }
});
document.getElementById('btnSubmitAssign').addEventListener('click', function(){
  var id = document.getElementById('submitAssignId').value;
  var fd = new FormData();
  fd.append('action','submit'); fd.append('assignment_id',id);
  fd.append('remarks',document.getElementById('submitRemarks').value);
  var fi = document.getElementById('submitFile');
  if(fi.files.length) fd.append('file',fi.files[0]);
  this.disabled=true; this.innerHTML='<i class="fa fa-spinner fa-spin"></i> Submitting...';
  var btn=this;
  var xhr=new XMLHttpRequest(); xhr.open('POST','assignment_handler.php');
  xhr.onload=function(){ btn.disabled=false; btn.innerHTML='<i class="fa fa-upload"></i> Submit';
    try{ var r=JSON.parse(xhr.responseText); if(r.success){ showAlert('submitAssignAlert','success',r.msg); setTimeout(function(){ location.reload(); },1000); } else showAlert('submitAssignAlert','danger',r.msg); }catch(e){ showAlert('submitAssignAlert','danger','Error'); } };
  xhr.send(fd);
});

// ── Take Quiz ──────────────────────────────────────────────────────────────
var _quizId=null, _timerInterval=null, _quizAnswers={}, _quizTotal=0;
var _tabSwitches=0, _fsExits=0, _proctoringActive=false;

// ── Proctoring ─────────────────────────────────────────────────────────────
function _onVisibilityChange(){
  if(!_proctoringActive) return;
  if(document.hidden){
    _tabSwitches++;
    _showViolation('Tab switch detected! <span class="violation-count">'+_tabSwitches+'x</span>');
  }
}
function _onFsChange(){
  if(!_proctoringActive) return;
  if(!document.fullscreenElement && !document.webkitFullscreenElement){
    _fsExits++;
    _showViolation('Fullscreen exited! <span class="violation-count">'+_fsExits+'x</span> — returning to fullscreen...');
    setTimeout(function(){
      var el = document.documentElement;
      if(el && _proctoringActive){
        if(el.requestFullscreen) el.requestFullscreen().catch(function(){});
        else if(el.webkitRequestFullscreen) el.webkitRequestFullscreen();
      }
    }, 800);
  }
}
function _showViolation(msg){
  var bar = document.getElementById('quizViolationBar');
  var txt = document.getElementById('quizViolationMsg');
  if(bar && txt){ txt.innerHTML = msg; bar.classList.add('show'); }
}
function startProctoring(){
  _tabSwitches=0; _fsExits=0; _proctoringActive=true;
  document.addEventListener('visibilitychange', _onVisibilityChange);
  document.addEventListener('fullscreenchange', _onFsChange);
  document.addEventListener('webkitfullscreenchange', _onFsChange);
  // Request fullscreen on document.documentElement for best cross-browser support
  var el = document.documentElement;
  if(el.requestFullscreen) el.requestFullscreen().catch(function(){});
  else if(el.webkitRequestFullscreen) el.webkitRequestFullscreen();
}
function stopProctoring(){
  _proctoringActive=false;
  document.removeEventListener('visibilitychange', _onVisibilityChange);
  document.removeEventListener('fullscreenchange', _onFsChange);
  document.removeEventListener('webkitfullscreenchange', _onFsChange);
  if(document.exitFullscreen) document.exitFullscreen().catch(function(){});
  else if(document.webkitExitFullscreen) document.webkitExitFullscreen();
  var bar = document.getElementById('quizViolationBar');
  if(bar) bar.classList.remove('show');
}

function takeQuiz(id){
  _quizId=id; _quizAnswers={}; _quizTotal=0; _tabSwitches=0; _fsExits=0;
  document.getElementById('takeQuizBody').innerHTML='<div style="text-align:center;padding:40px;color:#94a3b8;"><i class="fa fa-spinner fa-spin fa-2x"></i><p style="margin-top:12px;font-size:13px;">Loading quiz...</p></div>';
  document.getElementById('takeQuizFoot').style.display='none';
  document.getElementById('quizTimer').style.display='none';
  document.getElementById('quizViolationBar').classList.remove('show');
  openModal('takeQuizModal');
  $.post('quiz_handler.php',{action:'get_questions',quiz_id:id},function(r){
    if(!r.success){
      document.getElementById('takeQuizBody').innerHTML='<div style="padding:32px;text-align:center;"><div style="width:60px;height:60px;border-radius:50%;background:#fef2f2;display:flex;align-items:center;justify-content:center;margin:0 auto 14px;"><i class="fa fa-exclamation-circle" style="color:#ef4444;font-size:24px;"></i></div><p style="color:#374151;font-weight:600;margin:0 0 4px;">'+r.msg+'</p></div>';
      return;
    }
    _quizTotal = r.questions.length;
    document.getElementById('takeQuizTitle').innerHTML='<i class="fa fa-question-circle"></i> '+r.quiz.title;

    var html='';
    // Proctoring notice
    html+='<div style="background:#fef3c7;border:1px solid #fde68a;border-radius:10px;padding:10px 14px;margin-bottom:14px;font-size:12px;color:#92400e;display:flex;align-items:flex-start;gap:8px;">'
      +'<i class="fa fa-shield" style="margin-top:1px;flex-shrink:0;"></i>'
      +'<span><strong>Proctored Quiz</strong> — This quiz is monitored. Switching tabs or exiting fullscreen will be recorded and visible to your teacher.</span>'
      +'</div>';
    // Progress bar
    html+='<div id="quizProgress" style="margin-bottom:16px;">'
      +'<div style="display:flex;justify-content:space-between;font-size:11px;color:#64748b;font-weight:600;margin-bottom:6px;">'
      +'<span id="progressLabel">0 / '+r.questions.length+' answered</span>'
      +'<span>'+r.questions.length+' question'+(r.questions.length!==1?'s':'')+'</span>'
      +'</div>'
      +'<div style="background:#e2e8f0;border-radius:99px;height:5px;overflow:hidden;">'
      +'<div id="progressFill" style="height:100%;border-radius:99px;width:0%;background:linear-gradient(90deg,#8b5cf6,#6d28d9);transition:width .3s;"></div>'
      +'</div></div>';

    if(r.quiz.instructions){
      html+='<div style="background:#f5f3ff;border:1px solid #e9d5ff;border-radius:10px;padding:12px 16px;margin-bottom:16px;font-size:13px;color:#374151;display:flex;gap:10px;align-items:flex-start;">'
        +'<i class="fa fa-info-circle" style="color:#8b5cf6;margin-top:1px;flex-shrink:0;"></i><span>'+r.quiz.instructions+'</span></div>';
    }

    r.questions.forEach(function(q,i){
      html+='<div class="quiz-q-block" id="qblock_'+q.id+'">'
        +'<div style="display:flex;align-items:flex-start;gap:10px;margin-bottom:8px;">'
        +'<span style="width:26px;height:26px;border-radius:7px;background:linear-gradient(135deg,#8b5cf6,#6d28d9);color:#fff;font-size:11px;font-weight:700;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0;">'+(i+1)+'</span>'
        +'<div style="flex:1;">'
        +'<div class="quiz-q-text">'+q.question_text+'</div>'
        +'<div class="quiz-q-pts"><i class="fa fa-star-o"></i> '+q.points+' point'+(q.points!==1?'s':'')+'</div>'
        +'</div></div>';

      if(q.question_type==='multiple_choice'){
        q.options.forEach(function(opt,oi){
          var safeOpt = opt.replace(/'/g,"\\'").replace(/"/g,'&quot;');
          html+='<div class="quiz-opt" onclick="selectOpt(this,'+q.id+',\''+safeOpt+'\')" data-qid="'+q.id+'">'
            +'<span style="width:22px;height:22px;border-radius:50%;border:2px solid #d1d5db;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0;font-size:10px;font-weight:700;color:#94a3b8;">'+String.fromCharCode(65+oi)+'</span>'
            +'<span style="flex:1;">'+opt+'</span>'
            +'</div>';
        });
      } else if(q.question_type==='true_false'){
        html+='<div class="quiz-tf">'
          +'<div class="quiz-opt" onclick="selectOpt(this,'+q.id+',\'true\')" data-qid="'+q.id+'" style="justify-content:center;gap:8px;">'
          +'<i class="fa fa-check" style="color:#10b981;"></i> <strong>True</strong></div>'
          +'<div class="quiz-opt" onclick="selectOpt(this,'+q.id+',\'false\')" data-qid="'+q.id+'" style="justify-content:center;gap:8px;">'
          +'<i class="fa fa-times" style="color:#ef4444;"></i> <strong>False</strong></div>'
          +'</div>';
      } else if(q.question_type==='modified_true_false'){
        html+='<div style="background:#fff7ed;border:1px solid #fed7aa;border-radius:9px;padding:10px 13px;margin-bottom:6px;font-size:12px;color:#92400e;">'
          +'<i class="fa fa-info-circle"></i> If the statement is <strong>True</strong>, write True. If <strong>False</strong>, write: False — [corrected word/phrase]'
          +'</div>'
          +'<input type="text" class="quiz-id-input" placeholder="e.g. True  or  False — corrected word" oninput="updateIdAnswer('+q.id+',this.value)" data-qid="'+q.id+'">';
      } else if(q.question_type==='enumeration'){
        html+='<div style="background:#eff6ff;border:1px solid #bfdbfe;border-radius:9px;padding:10px 13px;margin-bottom:6px;font-size:12px;color:#1d4ed8;">'
          +'<i class="fa fa-info-circle"></i> List all items separated by commas. Partial credit is given for each correct item.'
          +'</div>'
          +'<input type="text" class="quiz-id-input" placeholder="item1, item2, item3" oninput="updateIdAnswer('+q.id+',this.value)" data-qid="'+q.id+'">';
      } else if(q.question_type==='essay'){
        html+='<div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:9px;padding:8px 12px;margin-bottom:6px;font-size:12px;color:#64748b;">'
          +'<i class="fa fa-pencil"></i> Write your answer below. This will be manually graded by your teacher.'
          +'</div>'
          +'<textarea class="quiz-id-input" rows="5" placeholder="Write your essay answer here..." oninput="updateIdAnswer('+q.id+',this.value)" data-qid="'+q.id+'" style="resize:vertical;min-height:100px;"></textarea>';
      } else {
        // identification
        html+='<input type="text" class="quiz-id-input" placeholder="Type your answer here..." oninput="updateIdAnswer('+q.id+',this.value)" data-qid="'+q.id+'">';
      }
      html+='</div>';
    });

    document.getElementById('takeQuizBody').innerHTML=html;
    document.getElementById('takeQuizFoot').style.display='flex';

    // Start proctoring
    startProctoring();

    if(r.quiz.time_limit && r.quiz.time_limit>0){
      var secs=r.quiz.time_limit*60;
      var timerEl=document.getElementById('quizTimer');
      timerEl.style.display='inline-flex';
      _timerInterval=setInterval(function(){
        secs--;
        var m=Math.floor(secs/60), s=secs%60;
        timerEl.textContent=(m<10?'0':'')+m+':'+(s<10?'0':'')+s;
        timerEl.style.background = secs<=60 ? '#fef2f2' : '#f5f3ff';
        timerEl.style.color      = secs<=60 ? '#ef4444' : '#7c3aed';
        if(secs<=0){ clearInterval(_timerInterval); document.getElementById('btnSubmitQuiz').click(); }
      },1000);
    }
  },'json');
}

function updateProgress(){
  var answered = Object.keys(_quizAnswers).filter(function(k){ return _quizAnswers[k]!==undefined&&_quizAnswers[k]!==''; }).length;
  var pct = _quizTotal>0?Math.round(answered/_quizTotal*100):0;
  var lbl = document.getElementById('progressLabel');
  var fill = document.getElementById('progressFill');
  if(lbl) lbl.textContent = answered+' / '+_quizTotal+' answered';
  if(fill) fill.style.width = pct+'%';
}

function selectOpt(el, qid, val){
  document.querySelectorAll('[data-qid="'+qid+'"]').forEach(function(e){ e.classList.remove('selected'); });
  el.classList.add('selected');
  _quizAnswers[qid]=val;
  updateProgress();
}

function updateIdAnswer(qid, val){
  _quizAnswers[qid]=val;
  updateProgress();
}

document.getElementById('btnSubmitQuiz').addEventListener('click', function(){
  if(!_quizId) return;
  var unanswered = _quizTotal - Object.keys(_quizAnswers).filter(function(k){ return _quizAnswers[k]!==undefined&&_quizAnswers[k]!==''; }).length;
  if(unanswered>0 && !confirm(unanswered+' question'+(unanswered!==1?'s':'')+' unanswered. Submit anyway?')) return;
  if(_timerInterval) clearInterval(_timerInterval);
  stopProctoring();
  this.disabled=true; this.innerHTML='<i class="fa fa-spinner fa-spin"></i> Submitting...';
  var btn=this;
  $.post('quiz_handler.php',{action:'submit',quiz_id:_quizId,answers:JSON.stringify(_quizAnswers),tab_switches:_tabSwitches,fullscreen_exits:_fsExits},function(r){
    btn.disabled=false; btn.innerHTML='<i class="fa fa-check"></i> Submit Quiz';
    if(r.success){
      var pct = r.total>0?Math.round(r.score/r.total*100):0;
      var grade, gclr, gbg;
      if(pct>=90){grade='A';gclr='#166534';gbg='#dcfce7';}
      else if(pct>=80){grade='B';gclr='#1d4ed8';gbg='#dbeafe';}
      else if(pct>=70){grade='C';gclr='#92400e';gbg='#fef3c7';}
      else if(pct>=60){grade='D';gclr='#c2410c';gbg='#ffedd5';}
      else{grade='F';gclr='#991b1b';gbg='#fee2e2';}

      var barW = pct+'%';
      var barClr = pct>=75?'#10b981':pct>=50?'#f59e0b':'#ef4444';

      document.getElementById('takeQuizBody').innerHTML=
        '<div style="text-align:center;padding:32px 24px;">'
        +'<div style="width:80px;height:80px;border-radius:50%;background:linear-gradient(135deg,#8b5cf6,#6d28d9);display:flex;align-items:center;justify-content:center;margin:0 auto 20px;box-shadow:0 8px 24px rgba(139,92,246,.35);">'
        +'<i class="fa fa-check" style="color:#fff;font-size:32px;"></i></div>'
        +'<h3 style="font-size:20px;font-weight:800;color:#0f172a;margin:0 0 4px;">Quiz Submitted!</h3>'
        +'<p style="font-size:13px;color:#64748b;margin:0 0 24px;">Here\'s how you did</p>'
        +'<div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:12px;margin-bottom:20px;">'
        +'<div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:16px;">'
        +'<div style="font-size:24px;font-weight:800;color:#0f172a;">'+r.score+'<span style="font-size:14px;color:#94a3b8;font-weight:400;"> / '+r.total+'</span></div>'
        +'<div style="font-size:11px;color:#64748b;font-weight:600;margin-top:2px;">Score</div></div>'
        +'<div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:16px;">'
        +'<div style="font-size:24px;font-weight:800;color:#8b5cf6;">'+pct+'%</div>'
        +'<div style="font-size:11px;color:#64748b;font-weight:600;margin-top:2px;">Percentage</div></div>'
        +'<div style="background:'+gbg+';border:1px solid '+gbg+';border-radius:12px;padding:16px;">'
        +'<div style="font-size:24px;font-weight:800;color:'+gclr+';">'+grade+'</div>'
        +'<div style="font-size:11px;color:'+gclr+';font-weight:600;margin-top:2px;opacity:.7;">Grade</div></div>'
        +'</div>'
        +'<div style="background:#f8fafc;border-radius:10px;padding:12px 16px;">'
        +'<div style="display:flex;justify-content:space-between;font-size:12px;color:#64748b;margin-bottom:6px;font-weight:600;">'
        +'<span>Performance</span><span>'+pct+'%</span></div>'
        +'<div style="background:#e2e8f0;border-radius:99px;height:8px;overflow:hidden;">'
        +'<div style="height:100%;border-radius:99px;width:'+barW+';background:'+barClr+';transition:width .5s;"></div></div></div>'
        +'</div>';
      document.getElementById('takeQuizFoot').style.display='none';
      setTimeout(function(){ location.reload(); },3000);
    } else {
      document.getElementById('takeQuizBody').insertAdjacentHTML('beforeend',
        '<div style="padding:10px 13px;border-radius:9px;font-size:12px;display:flex;align-items:flex-start;gap:8px;margin-top:12px;background:#fef2f2;color:#991b1b;border:1px solid #fecaca;">'
        +'<i class="fa fa-exclamation-circle"></i> '+r.msg+'</div>');
    }
  },'json');
});
<?php endif; ?>

<?php if($isTeacher && $tab === 'performance'): ?>
<?php if($total > 0): ?>
(function(){
  var ctx = document.getElementById('riskChart');
  if(ctx){
    new Chart(ctx, {
      type: 'doughnut',
      data: {
        labels: ['On Track','Needs Attention','At Risk','High Risk'],
        datasets: [{
          data: [<?php echo $onTrack; ?>, <?php echo $attention; ?>, <?php echo $atRisk; ?>, <?php echo $highRisk; ?>],
          backgroundColor: ['#10b981','#f59e0b','#f97316','#ef4444'],
          borderWidth: 3,
          borderColor: '#fff',
          hoverOffset: 6
        }]
      },
      options: {
        cutout: '68%',
        plugins: {
          legend: { position: 'bottom', labels: { font: { family: 'Inter', size: 12 }, padding: 14, usePointStyle: true } },
          tooltip: { callbacks: { label: function(c){ return ' '+c.label+': '+c.raw+' student'+(c.raw!==1?'s':''); } } }
        }
      }
    });
  }
})();
<?php endif; ?>
function toggleBreakdown(idx){
  var row = document.getElementById('bd-'+idx);
  var chev = document.getElementById('chevron-'+idx);
  if(row){
    var open = row.style.display !== 'none';
    row.style.display = open ? 'none' : 'table-row';
    if(chev) chev.className = open ? 'fa fa-chevron-down' : 'fa fa-chevron-up';
  }
}

$(document).ready(function(){
  $.get('topic_analytics_handler.php',{ action:'get_class_analytics', class_id:<?php echo $class_id; ?> },function(r){
    if(!r.success) {
      $('#classTopicsArea').html('<p style="color:#ef4444;">'+r.msg+'</p>');
      $('#studentTopicsArea').html('<p style="color:#ef4444;">'+r.msg+'</p>');
      return;
    }

    // Render class topic difficulty
    if(r.topic_difficulty.length) {
      var html = '<table class="stu-table"><thead><tr><th>Topic</th><th>Avg %</th><th>Attempts</th><th>Difficulty</th></tr></thead><tbody>';
      r.topic_difficulty.forEach(function(t){
        var color = t.avg_score_pct < 50 ? '#ef4444' : (t.avg_score_pct <75 ? '#f59e0b' : '#10b981');
        html += '<tr><td><strong>'+t.topic+'</strong></td><td><span style="font-weight:700;color:'+color+';">'+t.avg_score_pct+'%</span></td><td>'+t.total_attempts+'</td><td><span style="background:#f8fafc;border:1px solid #e2e8f0;padding:3px 9px;border-radius:20px;font-size:11px;font-weight:700;color:'+color+';">'+t.difficulty_level+'</span></td></tr>';
      });
      html += '</tbody></table>';
      $('#classTopicsArea').html(html);
    } else {
      $('#classTopicsArea').html('<div style="text-align:center;padding:40px;color:#94a3b8;"><i class="fa fa-inbox fa-2x" style="display:block;margin-bottom:12px;"></i><p>No topic data yet. Create a quiz with topic tags!</p></div>');
    }

    // Render student weak topics
    if(r.student_weak_topics.length) {
      var html = '<table class="stu-table"><thead><tr><th>Student</th><th>Topic</th><th>Weakness Score</th><th>Attempts</th></tr></thead><tbody>';
      r.student_weak_topics.forEach(function(t){
        var color = t.weakness_score > 60 ? '#ef4444' : (t.weakness_score >40 ? '#f59e0b' : '#10b981');
        html += '<tr><td><strong>'+t.student_name+'</strong><div class="stu-id">'+t.student_code+'</div></td><td><strong>'+t.topic+'</strong></td><td><span style="font-weight:700;color:'+color+';">'+t.weakness_score+'%</span></td><td>'+t.attempts+'</td></tr>';
      });
      html += '</tbody></table>';
      $('#studentTopicsArea').html(html);
    } else {
      $('#studentTopicsArea').html('<div style="text-align:center;padding:40px;color:#94a3b8;"><i class="fa fa-inbox fa-2x" style="display:block;margin-bottom:12px;"></i><p>No student weak topics data yet.</p></div>');
    }

  },'json');
});
<?php endif; ?>
</script>
</body>
</html>
