<?php
include_once __DIR__ . '/../includes/session.php';
include_once __DIR__ . '/../includes/conn.php';
include_once __DIR__ . '/../shared/analytics_engine.php';


$class_id = intval($_GET['id'] ?? 0);
$tab      = $_GET['tab'] ?? 'materials';
if($tab === 'topic_analytics') {
    $tab = 'performance';
}
$uc       = $conn->real_escape_string($user['user_code']);
$role     = strtoupper($user['user_group']);

if(!$class_id){ header('Location: ' . cenlearn_base_url() . '/classes'); exit; }

if (in_array($role, ['SUPERADMIN'])) {
    $cq = $conn->query("SELECT c.*, u.first_name AS tf, u.last_name AS tl FROM classes c LEFT JOIN users u ON UPPER(TRIM(c.teacher_code)) = UPPER(TRIM(u.user_code)) WHERE c.id=$class_id");
} elseif (in_array($role, ['ADMIN'])) {
    $dept = $conn->real_escape_string($user['department'] ?? '');
    $cq = $conn->query("SELECT c.*, u.first_name AS tf, u.last_name AS tl FROM classes c LEFT JOIN users u ON UPPER(TRIM(c.teacher_code)) = UPPER(TRIM(u.user_code)) WHERE c.id=$class_id AND (UPPER(TRIM(c.teacher_code))=UPPER(TRIM('$uc')) OR u.department='$dept' OR c.program_code='$dept' OR EXISTS (SELECT 1 FROM class_members WHERE class_id=$class_id AND UPPER(TRIM(user_code))=UPPER(TRIM('$uc'))))");
} else {
    $cq = $conn->query("SELECT c.*, u.first_name AS tf, u.last_name AS tl FROM classes c LEFT JOIN users u ON UPPER(TRIM(c.teacher_code)) = UPPER(TRIM(u.user_code)) WHERE c.id=$class_id AND (UPPER(TRIM(c.teacher_code))=UPPER(TRIM('$uc')) OR EXISTS (SELECT 1 FROM class_members WHERE class_id=$class_id AND UPPER(TRIM(user_code))=UPPER(TRIM('$uc'))))");
}

if(!$cq || $cq->num_rows === 0){
    $backLink = in_array($role, ['TEACHER', 'ADMIN', 'SUPERADMIN']) ? 'classes' : 'classes';
    echo '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Class Access Restricted</title><link rel="stylesheet" href="dist/css/cenlearn.css"><link rel="stylesheet" href="bower_components/font-awesome/css/font-awesome.min.css"><link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700;800&display=swap" rel="stylesheet"></head><body style="background:#f8fafc;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;font-family:\'Inter\',sans-serif;">
        <div style="background:#fff;border:1px solid #e2e8f0;border-radius:14px;padding:36px;max-width:440px;width:90%;text-align:center;box-shadow:0 10px 25px rgba(0,0,0,0.06);">
            <div style="width:56px;height:56px;background:#fef2f2;border-radius:50%;display:flex;align-items:center;justify-content:center;margin:0 auto 16px;color:#ef4444;font-size:24px;"><i class="fa fa-lock"></i></div>
            <h3 style="font-size:18px;font-weight:800;color:#0f172a;margin:0 0 8px;">Class Access Restricted</h3>
            <p style="font-size:13px;color:#64748b;line-height:1.6;margin:0 0 20px;">You are not enrolled in this class or do not have instructor permissions to view its materials and records.</p>
            <a href="' . $backLink . '" style="display:inline-block;padding:10px 20px;background:#10b981;color:#fff;border-radius:8px;font-size:13px;font-weight:700;text-decoration:none;">&larr; Back to My Classes</a>
        </div>
    </body></html>';
    exit;
}
$class     = $cq->fetch_assoc();
$isTeacher = (in_array($role, ['TEACHER', 'ADMIN', 'SUPERADMIN']) || strcasecmp($class['teacher_code'] ?? '', $user['user_code'] ?? '') === 0);
$activeSyncTerm = function_exists('cenlearn_get_class_term')
    ? cenlearn_get_class_term($conn, $class_id)
    : 'midterm';
if (!$isTeacher && $tab === 'performance') {
    $tab = 'materials';
}


// Get performance data if teacher
$students = [];
$onTrack = 0; $attention = 0; $atRisk = 0; $highRisk = 0; $total = 0; $avgScore = 0; $avgRisk = 0; $avgHealth = 100;
if($isTeacher){
    $students = cenlearn_class_analytics($conn, $class_id);
    $total = count($students);
    $onTrack = count(array_filter($students, fn($s) => $s['level']==='on_track'));
    $attention = count(array_filter($students, fn($s) => $s['level']==='attention'));
    $atRisk = count(array_filter($students, fn($s) => $s['level']==='at_risk'));
    $highRisk = count(array_filter($students, fn($s) => $s['level']==='high_risk'));
    $avgRisk = $total > 0 ? round(array_sum(array_column($students,'score')) / $total) : 0;
    $avgHealth = $total > 0 ? round(array_sum(array_column($students,'academic_health')) / $total) : 100;
    $avgScore = $avgRisk;
}

// ── Materials & Folders Setup ──────────────────────────────────────────────
$current_folder_id = intval($_GET['folder_id'] ?? 0);
$currentFolder = null;

if ($current_folder_id > 0) {
    $fChkQ = $conn->query("SELECT * FROM class_material_folders WHERE id=$current_folder_id AND class_id=$class_id");
    if ($fChkQ && $fChkQ->num_rows > 0) {
        $currentFolder = $fChkQ->fetch_assoc();
    } else {
        $current_folder_id = 0;
    }
}

// Fetch all folders for this class (visible to all students & teachers)
$foldersQ = $conn->query("SELECT f.*, 
    (SELECT COUNT(*) FROM class_modules WHERE folder_id=f.id) AS file_count,
    (SELECT COUNT(*) FROM class_modules WHERE folder_id=f.id AND (original_name LIKE '%.ppt' OR original_name LIKE '%.pptx')) AS ppt_count
    FROM class_material_folders f 
    WHERE f.class_id=$class_id 
    ORDER BY f.created_at ASC");
$classFolders = [];
if ($foldersQ) {
    while ($fRow = $foldersQ->fetch_assoc()) $classFolders[] = $fRow;
}

// Fetch modules
if ($current_folder_id > 0) {
    $mq = $conn->query("SELECT * FROM class_modules WHERE class_id=$class_id AND folder_id=$current_folder_id ORDER BY uploaded_at DESC");
} else {
    $mq = $conn->query("SELECT * FROM class_modules WHERE class_id=$class_id AND (folder_id IS NULL OR folder_id = 0) ORDER BY uploaded_at DESC");
}
$modules = [];
while($m = $mq->fetch_assoc()) $modules[] = $m;

// Total files in class
$totFilesQ = $conn->query("SELECT COUNT(*) AS total FROM class_modules WHERE class_id=$class_id");
$totalClassFiles = (int)($totFilesQ ? $totFilesQ->fetch_assoc()['total'] : 0);

// ── Assignments ────────────────────────────────────────────────────────────
$assignments = [];
$aq = $conn->query("SELECT a.*, (SELECT COUNT(*) FROM assignment_submissions WHERE assignment_id=a.id) AS sub_count FROM assignments a WHERE a.class_id=$class_id ORDER BY a.created_at DESC");
if($aq) while($a = $aq->fetch_assoc()) $assignments[] = $a;

// ── Quizzes ────────────────────────────────────────────────────────────────
$quizzes = [];
$cNameEsc = $conn->real_escape_string($class['class_name'] ?? '');
$cSubEsc  = $conn->real_escape_string($class['subject'] ?? '');
$cTeachEsc= $conn->real_escape_string($class['teacher_code'] ?? '');
$activeCond = $isTeacher ? "" : " AND q.is_active = 1";

$qq = $conn->query("
    SELECT q.*, 
           (SELECT COUNT(*) FROM quiz_questions WHERE quiz_id=q.id) AS q_count, 
           (SELECT COUNT(DISTINCT s.student_code) FROM quiz_submissions s JOIN class_members cm ON cm.user_code = s.student_code AND cm.class_id = $class_id WHERE s.quiz_id=q.id) AS sub_count 
    FROM quizzes q 
    WHERE (
        q.class_id = $class_id 
        OR q.class_id IN (
            SELECT id FROM classes 
            WHERE teacher_code = '$cTeachEsc' 
              AND (
                (class_name = '$cNameEsc' AND '$cNameEsc' != '') 
                OR (subject = '$cNameEsc' AND '$cNameEsc' != '') 
                OR (subject = '$cSubEsc' AND '$cSubEsc' != '')
              )
        )
    ) $activeCond
    ORDER BY q.id DESC
");
if($qq) while($q = $qq->fetch_assoc()) $quizzes[] = $q;

// ── Student submission status ──────────────────────────────────────────────
$myAssignSubs = []; $myQuizSubs = []; $myQuizRetakes = [];
if(!$isTeacher){
    $as = $conn->query("SELECT id, assignment_id, file_name, original_name, file_size, remarks, grade, submitted_at FROM assignment_submissions WHERE student_code='$uc'");
    if($as) while($r = $as->fetch_assoc()) $myAssignSubs[$r['assignment_id']] = $r;
    $qs2 = $conn->query("SELECT qs.quiz_id, qs.score, qs.total_points, COALESCE(qs.is_released, q.scores_released, 0) AS is_released, q.title FROM quiz_submissions qs JOIN quizzes q ON qs.quiz_id = q.id WHERE qs.student_code='$uc'");
    if($qs2) while($r = $qs2->fetch_assoc()) {
        $myQuizSubs[$r['quiz_id']] = $r;
    }
    $qr = $conn->query("SELECT quiz_id FROM quiz_retake_permissions WHERE student_code='$uc' AND is_used = 0");
    if($qr) while($r = $qr->fetch_assoc()) {
        $myQuizRetakes[$r['quiz_id']] = true;
    }
}

// Live & Scheduled Sessions for this class
$classLiveSession = null;
$classNextSchedSession = null;
$lsQ = $conn->query("SELECT * FROM live_sessions WHERE class_id=$class_id AND status IN ('live','scheduled') ORDER BY status DESC, scheduled_at ASC LIMIT 1");
if ($lsQ && $lsQ->num_rows > 0) {
    $lsRow = $lsQ->fetch_assoc();
    if ($lsRow['status'] === 'live') {
        $classLiveSession = $lsRow;
    } else {
        $classNextSchedSession = $lsRow;
    }
}

// Student pending tasks count in this class
$classPendingQuizCount = 0;
$classPendingAssignCount = 0;
if (!$isTeacher) {
    foreach ($quizzes as $qz) {
        if (!isset($myQuizSubs[$qz['id']])) {
            $classPendingQuizCount++;
        }
    }
    foreach ($assignments as $as) {
        if (!isset($myAssignSubs[$as['id']])) {
            $classPendingAssignCount++;
        }
    }
}

function fmtSize($b){ if($b>=1048576) return round($b/1048576,1).' MB'; if($b>=1024) return round($b/1024,1).' KB'; return $b.' B'; }
function fileIcon($name){
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $map = ['pdf'=>['fa-file-pdf-o','#ef4444','#fef2f2'],'doc'=>['fa-file-word-o','#2563eb','#eff6ff'],'docx'=>['fa-file-word-o','#2563eb','#eff6ff'],'ppt'=>['fa-file-powerpoint-o','#ea580c','#fff7ed'],'pptx'=>['fa-file-powerpoint-o','#ea580c','#fff7ed'],'xls'=>['fa-file-excel-o','#16a34a','#f0fdf4'],'xlsx'=>['fa-file-excel-o','#16a34a','#f0fdf4'],'zip'=>['fa-file-archive-o','#7c3aed','#f5f3ff'],'png'=>['fa-file-image-o','#0891b2','#ecfeff'],'jpg'=>['fa-file-image-o','#0891b2','#ecfeff'],'jpeg'=>['fa-file-image-o','#0891b2','#ecfeff'],'txt'=>['fa-file-text-o','#64748b','#f8fafc']];
    return $map[$ext] ?? ['fa-file-o','#94a3b8','#f8fafc'];
}

function renderFolderSvg($width = 54, $height = 43) {
    return '<svg class="folder-svg" width="'.$width.'" height="'.$height.'" viewBox="0 0 120 96" fill="none" xmlns="http://www.w3.org/2000/svg">
      <defs>
        <linearGradient id="fldBack" x1="0%" y1="0%" x2="0%" y2="100%">
          <stop offset="0%" stop-color="#f59e0b" />
          <stop offset="100%" stop-color="#d97706" />
        </linearGradient>
        <linearGradient id="fldPaper" x1="0%" y1="0%" x2="100%" y2="100%">
          <stop offset="0%" stop-color="#ffffff" />
          <stop offset="100%" stop-color="#f8fafc" />
        </linearGradient>
        <linearGradient id="fldFront" x1="0%" y1="0%" x2="0%" y2="100%">
          <stop offset="0%" stop-color="#fbbf24" />
          <stop offset="45%" stop-color="#f59e0b" />
          <stop offset="100%" stop-color="#d97706" />
        </linearGradient>
        <linearGradient id="fldHighlight" x1="0%" y1="0%" x2="0%" y2="100%">
          <stop offset="0%" stop-color="#fef3c7" stop-opacity="0.85" />
          <stop offset="100%" stop-color="#fde68a" stop-opacity="0" />
        </linearGradient>
        <filter id="fldShadow" x="-10%" y="-10%" width="125%" height="135%" filterUnits="userSpaceOnUse">
          <feDropShadow dx="0" dy="4" stdDeviation="3" flood-color="#92400e" flood-opacity="0.2" />
        </filter>
      </defs>
      <path d="M 10 20 C 10 13.4 15.4 8 22 8 L 44 8 C 48 8 51.5 10.2 53.5 13.5 L 58.5 21 C 60 23.5 62.5 25 65.5 25 L 98 25 C 104.6 25 110 30.4 110 37 L 110 78 C 110 84.6 104.6 90 98 90 L 22 90 C 15.4 90 10 84.6 10 78 Z" fill="url(#fldBack)" />
      <rect class="fld-paper" x="24" y="16" width="72" height="36" rx="4" fill="url(#fldPaper)" style="transition:transform .2s ease;" />
      <line x1="32" y1="24" x2="62" y2="24" stroke="#cbd5e1" stroke-width="2.5" stroke-linecap="round" />
      <line x1="32" y1="30" x2="82" y2="30" stroke="#e2e8f0" stroke-width="2" stroke-linecap="round" />
      <line x1="32" y1="36" x2="70" y2="36" stroke="#e2e8f0" stroke-width="2" stroke-linecap="round" />
      <path d="M 8 36 C 8 29.4 13.4 24 20 24 L 100 24 C 106.6 24 112 29.4 112 36 L 112 78 C 112 84.6 106.6 90 100 90 L 20 90 C 13.4 90 8 84.6 8 78 Z" fill="url(#fldFront)" filter="url(#fldShadow)" />
      <path d="M 10 36 C 10 30.5 14.5 26 20 26 L 100 26 C 105.5 26 110 30.5 110 36 L 110 40 L 10 40 Z" fill="url(#fldHighlight)" />
    </svg>';
}

$accent    = $isTeacher ? '#10b981' : '#1792bb';
$accentDk  = $isTeacher ? '#059669' : '#0f5f80';
$accentRgb = $isTeacher ? '16,185,129' : '23,146,187';
$theme     = $isTeacher ? 'theme-green' : 'theme-blue';
$dashLink  = cenlearn_base_url() . '/dashboard';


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
  <?php if(!$isTeacher): ?>
  <link rel="stylesheet" href="<?php echo cenlearn_base_url(); ?>/dist/css/cenlearn-student-ui.css?v=1.2">
  <?php else: ?>
  <link rel="stylesheet" href="<?php echo cenlearn_base_url(); ?>/dist/css/cenlearn-teacher-ui.css?v=2.7">
  <?php endif; ?>
  <script src="<?php echo cenlearn_base_url(); ?>/plugins/chart.umd.min.js"></script>
  <script src="<?php echo cenlearn_base_url(); ?>/bower_components/jquery/dist/jquery.min.js"></script>
  <script src="<?php echo cenlearn_base_url(); ?>/bower_components/bootstrap/dist/js/bootstrap.min.js"></script>
  <script src="<?php echo cenlearn_base_url(); ?>/dist/js/cenlearn-dialog.js?v=2.6"></script>
  <script>
    var CLASS_ID = <?php echo $class_id; ?>;
    
    function escapeCqHtml(str){ return (str||'').toString().replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#039;'); }
    function escapeCqAttr(str){ return (str||'').toString().replace(/&/g,'&amp;').replace(/"/g,'&quot;').replace(/'/g,'&#039;'); }

    function openModal(id){ var el = document.getElementById(id); if(el){ el.style.display='flex'; el.classList.add('open'); } }
    function closeModal(id){ var el = document.getElementById(id); if(el){ el.classList.remove('open'); el.style.display='none'; } }
    function openSidebar(){ document.getElementById('sidebar').classList.add('open'); document.getElementById('sidebarOverlay').classList.add('active'); }
    function closeSidebar(){ document.getElementById('sidebar').classList.remove('open'); document.getElementById('sidebarOverlay').classList.remove('active'); }
    document.addEventListener('DOMContentLoaded', function(){
      document.querySelectorAll('.cv-modal-overlay').forEach(function(el){
        el.addEventListener('click', function(e){ if(e.target===el){ el.classList.remove('open'); el.style.display='none'; } });
      });
    });
    
    function showAlert(elId, type, msg){
      var el = document.getElementById(elId);
      if(!el) return;
      var ic = type==='success'?'check-circle':'exclamation-circle';
      el.style.cssText = 'padding:10px 13px;border-radius:99px;font-size:12px;display:flex;align-items:flex-start;gap:8px;margin-top:12px;'+(type==='success'?'background:#f0fdf4;color:#166534;border:1px solid #bbf7d0;':'background:#fef2f2;color:#991b1b;border:1px solid #fecaca;');
      el.innerHTML = '<i class="fa fa-'+ic+'"></i> <span>'+msg+'</span>';
      el.style.display = 'flex';
    }
    
    function showImportAlert(type, msg){
      showAlert('importAlert', type, msg);
    }
  </script>
  <style>
    <?php if ($isTeacher): ?>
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
    .sb-nav-sec{padding:8px 18px 4px;font-size:9px;font-weight:700;color:rgba(255,255,255,.22);letter-spacing:1.4px;text-transform:uppercase;}
    .sb-nav ul{list-style:none;margin:0;padding:0;}
    .sb-nav li a{display:flex;align-items:center;gap:10px;padding:9px 18px;color:rgba(255,255,255,.55);text-decoration:none;font-size:12.5px;font-weight:500;transition:all .18s;border-left:3px solid transparent;}
    .sb-nav li a:hover{background:rgba(255,255,255,.06);color:#fff;}
    .sb-nav li.active a{background:rgba(16,185,129,.15);color:#fff;border-left-color:#10b981;}
    .sb-nav li a i{width:16px;text-align:center;font-size:13px;}
    .sb-footer{padding:12px 18px;border-top:1px solid rgba(255,255,255,.07);}
    .sb-user{display:flex;align-items:center;gap:10px;margin-bottom:8px;}
    .sb-av{width:32px;height:32px;border-radius:8px;background:linear-gradient(135deg,#10b981,#059669);display:flex;align-items:center;justify-content:center;font-size:12px;font-weight:800;color:#fff;flex-shrink:0;}
    .sb-meta strong{display:block;color:#fff;font-size:11.5px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:140px;}
    .sb-meta span{color:rgba(255,255,255,.38);font-size:9.5px;}
    .sb-out{display:flex;align-items:center;justify-content:center;gap:6px;padding:7px;width:100%;background:rgba(255,255,255,.06);color:rgba(255,255,255,.55);border:1px solid rgba(255,255,255,.1);border-radius:6px;font-size:11.5px;font-weight:500;text-decoration:none;transition:all .18s;}
    .sb-out:hover{background:rgba(255,255,255,.12);color:#fff;}
    .sb-submenu{list-style:none;padding:0;margin:0;background:rgba(0,0,0,0.15);border-left:3px solid rgba(16,185,129,0.3);}
    .sb-submenu li a{padding:7px 18px 7px 34px !important;font-size:11.5px !important;color:rgba(255, 255, 255, 0.6) !important;border-left:none !important;}
    .sb-submenu li a:hover{color:#fff !important;background:rgba(255,255,255,0.05) !important;}
    .sb-submenu li.active a{color:#fff !important;background:rgba(16,185,129,0.15) !important;font-weight:700;}
    @media(min-width: 901px) { .cl-main{margin-left:240px !important;} }
    <?php endif; ?>
    html,body{margin:0;padding:0;overflow-x:hidden;}
    .cv-cover { min-height:115px;position:relative;overflow:hidden;background:linear-gradient(135deg, #0284c7 0%, #0369a1 40%, #075985 75%, #0c4a6e 100%); display:flex; align-items:center; padding:18px 24px; }
    .cv-cover-dots { position:absolute;inset:0;opacity:.06;background-image:radial-gradient(circle,#fff 1.5px,transparent 1.5px);background-size:20px 20px; }
    .cv-cover-fade { position:absolute;inset:0;background:linear-gradient(to bottom,transparent 20%,rgba(0,0,0,.25) 100%); }
    .cv-math-doodles { position:absolute;right:0;top:0;bottom:0;height:100%;width:46%;min-width:280px;max-width:520px;pointer-events:none;z-index:1; }
    .cv-cover-inner { width:100%; display:flex;align-items:center;justify-content:space-between;gap:16px; position:relative; z-index:2; }
    .cv-cover-left h1 { color:#fff;font-size:23px;font-weight:900;letter-spacing:.6px;text-transform:uppercase;margin:0 0 8px;text-shadow:0 2px 5px rgba(0,0,0,.3);line-height:1.2; word-break:break-word; }
    .cv-cover-meta { display:flex;align-items:center;gap:6px;flex-wrap:wrap; }
    .cv-meta-pill { display:inline-flex;align-items:center;gap:5px;background:rgba(15,23,42,.45);border:1px solid rgba(255,255,255,.16);color:#fff;padding:4.5px 12px;border-radius:99px;font-size:11px;font-weight:700;backdrop-filter:blur(6px);-webkit-backdrop-filter:blur(6px);box-shadow:0 1px 3px rgba(0,0,0,0.1); }
    .cv-meta-pill i { font-size:10px;opacity:.9; }
    .cv-code-badge { display:inline-block;background:rgba(255,255,255,.18);border:1px solid rgba(255,255,255,.35);color:#fff;padding:4px 10px;border-radius:99px;font-size:12px;font-weight:800;letter-spacing:3px;font-family:monospace;backdrop-filter:blur(6px); }

    /* Horizontal Nav Tabs */
    .cv-nav-tabs { background:#fff;border-bottom:1px solid #e2e8f0;display:flex;align-items:center;padding:0 24px;gap:30px;overflow-x:auto;position:sticky;top:0;z-index:40;box-shadow:0 1px 2px rgba(0,0,0,0.02); }
    .cv-tab-item { display:inline-flex;align-items:center;gap:8px;font-size:13.5px;font-weight:600;color:#475569;text-decoration:none;padding:14px 2px 11px;border-bottom:3px solid transparent;white-space:nowrap;transition:all .15s ease;margin-bottom:-1px; }
    .cv-tab-item:hover { color:#0284c7;text-decoration:none; }
    .cv-tab-item.active { color:#0284c7;font-weight:800;border-bottom-color:#0284c7; }
    .cv-tab-item i { font-size:14px; }

    /* Section Header & Action Buttons */
    .cv-materials-hdr { display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:18px;margin-top:2px;flex-wrap:wrap; }
    .cv-materials-title { display:flex;align-items:center;gap:10px; }
    .cv-materials-title h2 { font-size:19px;font-weight:800;color:#0f172a;margin:0;letter-spacing:-.2px; }
    .cv-materials-title i { font-size:20px;color:#0f172a; }
    .btn-green-action { display:inline-flex;align-items:center;gap:7px;background:#059669;color:#ffffff !important;font-size:12.5px;font-weight:700;border:none;border-radius:8px;padding:8px 16px;cursor:pointer;text-decoration:none !important;box-shadow:0 1px 3px rgba(0,0,0,0.08);transition:background .15s,transform .1s; }
    .btn-green-action:hover { background:#047857;color:#ffffff !important;transform:translateY(-1px); }
    .badge-file-count { display:inline-flex;align-items:center;padding:4px 12px;border-radius:9999px;font-size:12px;font-weight:700;background:#e0f2fe;color:#0284c7;border:1px solid #bae6fd; }

    /* Empty State Box */
    .cv-empty-box { background:#ffffff;border:1.5px solid #bae6fd;border-radius:14px;padding:54px 24px;text-align:center;box-shadow:0 1px 3px rgba(0,0,0,0.02); }
    .cv-empty-circle { width:76px;height:76px;border:2px dashed #10b981;border-radius:50%;display:inline-flex;align-items:center;justify-content:center;background:#ecfdf5;margin:0 auto 18px; }
    .cv-empty-circle i { font-size:28px;color:#059669; }
    .cv-empty-title { font-size:20px;font-weight:800;color:#0f172a;margin:0 0 6px; }
    .cv-empty-sub { font-size:13.5px;color:#64748b;margin:0 0 24px; }

    /* Compact Toolbar fallback */
    .cv-toolbar { background:#fff;border-bottom:1px solid #e2e8f0;padding:6px 16px;height:44px;display:flex;align-items:center;justify-content:space-between;position:sticky;top:0;z-index:50;gap:8px; }
    .cv-toolbar-left { display:flex;align-items:center;gap:6px; }
    .cv-toolbar-right { display:flex;align-items:center;gap:6px; }
    /* ═══════════════ MODERN RESPONSIVE MODULE / FILE CARDS ═══════════════ */
    .mod-grid { display:flex;flex-direction:column;gap:8px; }
    .mod-card { background:#fff;border:1px solid #e2e8f0;border-radius:12px;display:flex;align-items:center;justify-content:space-between;gap:14px;padding:12px 16px;box-shadow:0 1px 3px rgba(0,0,0,0.02);transition:all .2s cubic-bezier(.4,0,.2,1); }
    .mod-card:hover { border-color:rgba(<?php echo $accentRgb;?>,.35);box-shadow:0 4px 14px rgba(<?php echo $accentRgb;?>,.08);transform:translateY(-1px); }
    .mod-card-main { display:flex;align-items:center;gap:12px;flex:1;min-width:0; }
    .mod-card-icon { width:42px;height:42px;border-radius:10px;flex-shrink:0;display:flex;align-items:center;justify-content:center;box-shadow:0 2px 6px rgba(0,0,0,0.06); }
    .mod-card-icon i { font-size:18px; }
    .mod-card-body { flex:1;min-width:0; }
    .mod-card-title { font-size:13.5px;font-weight:700;color:#0f172a;margin:0 0 3px;word-break:break-word;line-height:1.35; }
    .mod-card-meta { display:flex;align-items:center;gap:10px;flex-wrap:wrap;font-size:11.5px;color:#64748b;font-weight:500;margin-top:2px; }
    .mod-card-meta span { display:inline-flex;align-items:center;gap:4px; }
    .mod-card-meta i { font-size:11px; }
    .mod-card-actions { display:flex;align-items:center;gap:6px;flex-shrink:0; }
    .btn-view { display:inline-flex;align-items:center;gap:5px;padding:6px 13px;height:32px;border-radius:8px;font-size:11.5px;font-weight:700;font-family:'Inter',sans-serif;text-decoration:none;border:none;cursor:pointer;background:linear-gradient(135deg,<?php echo $accent;?>,<?php echo $accentDk;?>);color:#fff;box-shadow:0 2px 6px rgba(<?php echo $accentRgb;?>,.25);transition:opacity .15s,transform .1s;white-space:nowrap; }
    .btn-view:hover { opacity:.92;text-decoration:none;color:#fff;transform:translateY(-1px); }
    .btn-download { display:inline-flex;align-items:center;gap:5px;padding:6px 12px;height:32px;border-radius:8px;font-size:11.5px;font-weight:700;font-family:'Inter',sans-serif;text-decoration:none;border:1px solid #e2e8f0;cursor:pointer;background:#f8fafc;color:#334155;transition:all .15s;white-space:nowrap; }
    .btn-download:hover { background:#f1f5f9;color:#0f172a;border-color:#cbd5e1;text-decoration:none; }
    .btn-icon-del { display:inline-flex;align-items:center;justify-content:center;width:32px;height:32px;border-radius:8px;background:#fef2f2;color:#dc2626;border:1px solid #fecaca;cursor:pointer;font-size:12px;transition:background .15s;text-decoration:none;flex-shrink:0; }
    .btn-icon-del:hover { background:#fee2e2;color:#b91c1c;text-decoration:none; }

    /* ═══════════════ ICONIC CLEAN FOLDER TILES (NO WHITE CARD BOX) ═══════════════ */
    .folder-grid { display:grid;grid-template-columns:repeat(auto-fill, minmax(105px, 1fr));gap:12px;margin-bottom:18px; }
    .folder-card { position:relative;background:transparent;border:none;border-radius:10px;padding:8px 6px;display:flex;flex-direction:column;align-items:center;text-align:center;text-decoration:none;color:inherit;cursor:pointer;transition:all .18s cubic-bezier(.4,0,.2,1);user-select:none; }
    .folder-card:hover { transform:translateY(-2px);background:rgba(245,158,11,.08);color:inherit;text-decoration:none; }
    .folder-card:hover .folder-svg .fld-paper { transform:translateY(-4px); }
    .folder-svg-wrap { display:flex;align-items:center;justify-content:center;margin-bottom:4px; }
    .folder-card-name { font-size:12px;font-weight:600;color:#1e293b;line-height:1.25;margin:0;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;text-overflow:ellipsis;word-break:break-word;max-width:100%; }
    .folder-card:hover .folder-card-name { color:#0f172a;font-weight:700; }
    .folder-card-menu { position:absolute;top:2px;right:2px;display:flex;align-items:center;gap:3px;opacity:0;transition:opacity .15s ease-in-out;z-index:2; }
    .folder-card:hover .folder-card-menu { opacity:1; }
    .folder-opt-btn { width:20px;height:20px;border-radius:5px;background:#ffffff;border:1px solid #e2e8f0;color:#475569;cursor:pointer;display:inline-flex;align-items:center;justify-content:center;font-size:9.5px;box-shadow:0 1px 3px rgba(0,0,0,.08);transition:all .15s; }
    .folder-opt-btn:hover { background:#f8fafc;color:#0f172a; }
    .folder-opt-btn.text-danger:hover { background:#fee2e2;color:#dc2626;border-color:#fca5a5; }

    /* ═══════════════ FOLDER NAVIGATION & RESPONSIVENESS ═══════════════ */
    .folder-nav-bar { display:flex;align-items:center;justify-content:space-between;background:#fff;border:1.5px solid #e2e8f0;border-radius:12px;padding:10px 16px;margin-bottom:14px;gap:12px;flex-wrap:wrap;box-shadow:0 1px 3px rgba(0,0,0,0.02); }
    .folder-breadcrumb { display:flex;align-items:center;gap:8px;font-size:13px;font-weight:600;color:#64748b;flex-wrap:wrap; }
    .folder-breadcrumb a { color:<?php echo $accent;?>;text-decoration:none;font-weight:700;display:inline-flex;align-items:center;gap:5px; }
    .folder-breadcrumb a:hover { text-decoration:underline; }

    @media(max-width:768px){
      .folder-grid { grid-template-columns:repeat(auto-fill, minmax(95px, 1fr));gap:8px; }
      .folder-card { padding:6px 4px; }
      .folder-card-menu { opacity:1; }
      .mod-card { flex-direction:column;align-items:flex-start;padding:12px 14px;gap:10px; }
      .mod-card-main { width:100%; }
      .mod-card-actions { width:100%;justify-content:flex-end;padding-top:8px;border-top:1px solid #f1f5f9; }
      .folder-nav-bar { flex-direction:column;align-items:flex-start; }
      .folder-nav-bar > div:last-child { width:100%;justify-content:flex-start; }
    }
    @media(max-width:480px){
      .folder-grid { grid-template-columns:repeat(4, 1fr);gap:6px; }
      .folder-svg { width:44px !important;height:35px !important; }
      .folder-card-name { font-size:11px; }
      .mod-card-actions { flex-wrap:wrap;justify-content:stretch; }
      .mod-card-actions > * { flex:1;text-align:center;justify-content:center; }
    }
    @media(max-width:360px){
      .folder-grid { grid-template-columns:repeat(3, 1fr);gap:6px; }
    }

    /* ═══════════════ CLASSWORK TAB STYLES ═══════════════ */
    .cv-section-hdr {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 12px;
      padding-bottom: 8px;
      border-bottom: 1.5px solid #e2e8f0;
      margin-bottom: 14px;
    }
    .cv-section-hdr h2 {
      font-size: 15px;
      font-weight: 800;
      color: #0f172a;
      margin: 0;
      display: inline-flex;
      align-items: center;
      gap: 8px;
      line-height: 1.2;
    }
    .cv-section-hdr span {
      font-size: 11px;
      color: #64748b;
      font-weight: 700;
      background: #f1f5f9;
      border: 1px solid #e2e8f0;
      padding: 3px 10px;
      border-radius: 99px;
      white-space: nowrap;
    }
    .cw-grid {
      display: flex;
      flex-direction: column;
      gap: 10px;
    }
    .cw-card {
      background: #ffffff;
      border: 1px solid #e2e8f0;
      border-radius: 12px;
      padding: 14px 16px;
      box-shadow: 0 1px 3px rgba(0,0,0,0.03);
      transition: all 0.2s cubic-bezier(0.4, 0, 0.2, 1);
    }
    .cw-card:hover {
      border-color: #cbd5e1;
      box-shadow: 0 4px 14px rgba(0,0,0,0.06);
      transform: translateY(-1px);
    }
    .cw-card-top {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 14px;
      width: 100%;
    }
    .cw-card-main {
      display: flex;
      align-items: flex-start;
      gap: 14px;
      flex: 1;
      min-width: 0;
    }
    .cw-type-badge {
      width: 40px;
      height: 40px;
      border-radius: 10px;
      display: flex;
      align-items: center;
      justify-content: center;
      color: #ffffff;
      font-size: 17px;
      flex-shrink: 0;
      box-shadow: 0 3px 8px rgba(0, 0, 0, 0.12);
      margin-top: 2px;
    }
    .cw-card-info {
      flex: 1;
      min-width: 0;
    }
    .cw-card-title {
      font-size: 14px;
      font-weight: 700;
      color: #0f172a;
      margin: 0 0 4px;
      line-height: 1.35;
      word-break: break-word;
    }
    .cw-card-meta {
      display: flex;
      align-items: center;
      gap: 12px;
      flex-wrap: wrap;
      font-size: 11.5px;
      color: #64748b;
      font-weight: 500;
      margin-top: 3px;
    }
    .cw-card-meta span {
      display: inline-flex;
      align-items: center;
      gap: 4px;
    }
    .cw-card-meta i {
      font-size: 11.5px;
    }
    .cw-card-desc {
      font-size: 12px;
      color: #64748b;
      margin: 6px 0 0;
      line-height: 1.45;
      word-break: break-word;
    }
    .cw-card-actions {
      display: flex;
      align-items: center;
      gap: 8px;
      flex-shrink: 0;
    }
    .status-pill {
      display: inline-flex;
      align-items: center;
      gap: 5px;
      padding: 4px 10px;
      border-radius: 99px;
      font-size: 11px;
      font-weight: 700;
      white-space: nowrap;
      letter-spacing: 0.2px;
      line-height: 1.4;
    }
    .status-pill.status-open {
      background: #ecfdf5;
      color: #059669;
      border: 1px solid #a7f3d0;
    }
    .status-pill.status-closed {
      background: #fef2f2;
      color: #dc2626;
      border: 1px solid #fecaca;
    }
    .status-pill.status-submitted {
      background: #eff6ff;
      color: #2563eb;
      border: 1px solid #bfdbfe;
    }
    .status-pill.status-graded,
    .status-pill.status-done {
      background: #f0fdf4;
      color: #15803d;
      border: 1px solid #bbf7d0;
      box-shadow: 0 1px 3px rgba(22, 101, 52, 0.08);
    }
    @media (max-width: 768px) {
      .cw-card {
        padding: 12px 14px;
      }
      .cw-card-top {
        flex-direction: column;
        align-items: flex-start;
        gap: 12px;
      }
      .cw-card-actions {
        width: 100%;
        justify-content: flex-end;
        padding-top: 10px;
        border-top: 1px solid #f1f5f9;
      }
      .cw-type-badge {
        width: 36px;
        height: 36px;
        font-size: 15px;
      }
      .cw-card-title {
        font-size: 13.5px;
      }
      .cw-card-meta {
        gap: 8px;
        font-size: 11px;
      }
    }
    @media (max-width: 480px) {
      .cv-section-hdr h2 {
        font-size: 14px;
      }
      .cw-card-main {
        gap: 10px;
      }
      .cw-card-actions {
        flex-wrap: wrap;
        justify-content: stretch;
        gap: 6px;
      }
      .cw-card-actions > * {
        flex: 1;
        text-align: center;
        justify-content: center;
      }
      .cw-card-meta span {
        font-size: 10.5px;
      }
    }

    @media(max-width:540px){
      .mod-card { padding:8px 10px;gap:8px; }
      .mod-card-actions { gap:4px; }
      .btn-view, .btn-download { padding:4px 8px;font-size:10.5px;height:26px; }
      .folder-grid { grid-template-columns:repeat(2, 1fr);gap:6px; }
      .folder-card { padding:8px 10px;gap:8px; }
      .folder-card-icon { width:28px;height:28px;font-size:14px; }
      .folder-title { font-size:11.5px; }
      .folder-meta { font-size:9.5px; }
    }

    /* Analytics & Performance Tab compact styles */
    .an-hero{background:linear-gradient(135deg,#0a1f0f 0%,#10b981 100%);border-radius:14px;padding:14px 18px;margin-bottom:14px;position:relative;overflow:hidden;display:flex;align-items:center;justify-content:space-between;gap:14px;}
    .an-hero::before{content:'';position:absolute;top:-40px;right:-40px;width:160px;height:160px;border-radius:50%;background:rgba(255,255,255,.05);}
    .an-hero-text h2{color:#fff;font-size:17px;font-weight:800;margin:0 0 3px;}
    .an-hero-text p{color:rgba(255,255,255,.75);font-size:11.5px;margin:0;line-height:1.4;}
    .an-hero-chips{display:flex;align-items:center;flex-wrap:wrap;gap:6px;margin-top:8px;}
    .hero-chip{display:inline-flex;align-items:center;gap:5px;background:rgba(255,255,255,.14);color:#fff;padding:3px 9px;border-radius:99px;font-size:11px;font-weight:600;}
    .an-hero-icon{width:42px;height:42px;border-radius:10px;background:rgba(255,255,255,.12);display:flex;align-items:center;justify-content:center;flex-shrink:0;position:relative;z-index:1;}
    .an-hero-icon i{font-size:18px;color:#fff;}
    .summary-grid{display:grid;grid-template-columns:repeat(5,1fr);gap:10px;margin-bottom:14px;}
    .sum-card{background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:10px 12px;text-align:center;transition:transform .15s,box-shadow .15s;position:relative;overflow:hidden;}
    .sum-card:hover{transform:translateY(-1px);box-shadow:0 4px 12px rgba(0,0,0,.04);}
    .sum-card .sc-num{font-size:22px;font-weight:800;line-height:1.1;margin-bottom:2px;}
    .sum-card .sc-lbl{font-size:10px;font-weight:600;color:#64748b;text-transform:uppercase;letter-spacing:.4px;}
    .sum-card .sc-bar{height:3px;border-radius:99px;margin-top:6px;}
    .an-grid{display:grid;grid-template-columns:1fr 310px;gap:14px;align-items:start;}
    .an-card{background:#fff;border:1px solid #e2e8f0;border-radius:14px;overflow:hidden;box-shadow:0 1px 3px rgba(0,0,0,.02);}
    .an-card-hdr{padding:12px 16px;border-bottom:1px solid #f1f5f9;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;}
    .an-card-hdr h4{font-size:13px;font-weight:700;color:#0f172a;margin:0;display:flex;align-items:center;gap:6px;}
    .table-toolbar{padding:8px 14px;background:#fafbfc;border-bottom:1px solid #f1f5f9;display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;}
    .tb-search{position:relative;flex:1;min-width:180px;max-width:280px;}
    .tb-search input{width:100%;padding:5px 9px 5px 28px;border:1.5px solid #e2e8f0;border-radius:7px;font-size:11.5px;font-family:'Inter',sans-serif;outline:none;transition:border-color .15s;background:#fff;}
    .tb-search input:focus{border-color:#10b981;}
    .tb-search i{position:absolute;left:9px;top:50%;transform:translateY(-50%);font-size:11px;color:#94a3b8;}
    .risk-filter-pills{display:flex;align-items:center;gap:4px;flex-wrap:wrap;}
    .rf-pill{background:#fff;border:1px solid #e2e8f0;padding:3px 8px;border-radius:6px;font-size:10.5px;font-weight:600;color:#64748b;cursor:pointer;transition:all .15s;}
    .rf-pill:hover{background:#f1f5f9;color:#1e293b;}
    .rf-pill.active{background:#0f172a;color:#fff;border-color:#0f172a;}
    .table-responsive-wrap{overflow-x:auto;-webkit-overflow-scrolling:touch;scrollbar-width:thin;scrollbar-color:#cbd5e1 #f8fafc;}
    .table-responsive-wrap::-webkit-scrollbar{height:6px;width:6px;}
    .table-responsive-wrap::-webkit-scrollbar-track{background:#f8fafc;border-radius:99px;}
    .table-responsive-wrap::-webkit-scrollbar-thumb{background:#cbd5e1;border-radius:99px;}
    .table-responsive-wrap::-webkit-scrollbar-thumb:hover{background:#94a3b8;}
    .stu-table{width:100%;border-collapse:collapse;min-width:620px;}
    .stu-table th{padding:10px 14px;font-size:10.5px;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:.4px;border-bottom:1px solid #e2e8f0;background:#fafbfc;text-align:left;white-space:nowrap;}
    .stu-table td{padding:10px 14px;border-bottom:1px solid #f1f5f9;font-size:12px;vertical-align:middle;}
    .stu-table tr:hover td{background:#f8fafc;}
    .stu-info{display:flex;align-items:center;gap:8px;}
    .stu-av{width:26px;height:26px;border-radius:6px;background:#e2e8f0;display:inline-flex;align-items:center;justify-content:center;font-size:10px;font-weight:700;color:#475569;flex-shrink:0;}
    .stu-name{font-weight:600;color:#0f172a;font-size:12px;line-height:1.2;}
    .stu-id{font-size:10px;color:#94a3b8;font-family:monospace;margin-top:1px;}
    .risk-badge{display:inline-flex;align-items:center;gap:4px;padding:3px 8px;border-radius:99px;font-size:10.5px;font-weight:700;white-space:nowrap;}
    .score-wrap{display:flex;align-items:center;gap:6px;}
    .score-bar-bg{flex:1;height:5px;background:#e2e8f0;border-radius:99px;overflow:hidden;min-width:48px;}
    .score-bar-fill{height:100%;border-radius:99px;transition:width .4s ease;}
    .score-num{font-size:11.5px;font-weight:700;min-width:24px;text-align:right;}
    .detail-btn{background:#f1f5f9;border:1px solid #e2e8f0;color:#64748b;cursor:pointer;padding:4px 8px;border-radius:6px;font-size:11px;font-weight:600;display:inline-flex;align-items:center;gap:4px;transition:all .15s;}
    .detail-btn:hover{background:#e2e8f0;color:#0f172a;}
    .breakdown-panel{background:#f8fafc;border-top:1px solid #e2e8f0;border-bottom:1px solid #e2e8f0;padding:12px 14px;}
    .bd-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:8px;margin-bottom:10px;}
    .bd-card{background:#fff;border:1px solid #e2e8f0;border-radius:8px;padding:8px 10px;}
    .bd-card-hdr{display:flex;align-items:center;justify-content:space-between;margin-bottom:4px;font-size:11px;font-weight:700;color:#334155;}
    .bd-card-bar{height:4px;background:#f1f5f9;border-radius:99px;overflow:hidden;margin:4px 0 5px;}
    .bd-card-desc{font-size:10px;color:#64748b;line-height:1.3;}
    .bd-rec-box{background:#eff6ff;border:1px solid #bfdbfe;border-radius:8px;padding:8px 10px;font-size:11px;color:#1e40af;display:flex;align-items:flex-start;gap:7px;}
    .chart-wrap{padding:14px;text-align:center;}
    .guide-row{display:flex;align-items:flex-start;gap:8px;margin-bottom:9px;}
    .guide-row:last-child{margin-bottom:0;}
    .guide-icon{width:26px;height:26px;border-radius:6px;background:#f0fdf4;display:flex;align-items:center;justify-content:center;flex-shrink:0;color:#10b981;font-size:11px;}
    .guide-title{font-size:11.5px;font-weight:700;color:#0f172a;}
    .guide-pts{background:#f1f5f9;color:#64748b;padding:1px 6px;border-radius:99px;font-size:9.5px;font-weight:600;}
    .guide-desc{font-size:10.5px;color:#64748b;margin-top:1px;}
    .topic-section-hdr{display:flex;align-items:center;justify-content:space-between;margin:24px 0 12px;flex-wrap:wrap;gap:8px;}
    .topic-section-hdr h3{font-size:14px;font-weight:700;color:#0f172a;margin:0;display:flex;align-items:center;gap:6px;}
    .topic-grid{display:flex;flex-direction:column;gap:16px;}
    .tr-decision-cell{text-align:center;white-space:nowrap;}
    .tr-action-btn{display:inline-flex;align-items:center;gap:4px;font-size:11px;font-weight:700;padding:5px 10px;border-radius:6px;border:none;cursor:pointer;white-space:nowrap;line-height:1.2;transition:transform .12s,box-shadow .15s,opacity .15s;}
    .tr-action-btn:hover{transform:translateY(-1px);opacity:.95;}
    .tr-action-btn:active{transform:translateY(0);}
    .tr-btn-approve{background:#10b981;color:#fff;box-shadow:0 1px 3px rgba(16,185,129,.3);}
    .tr-btn-approve:hover{background:#059669;box-shadow:0 3px 8px rgba(16,185,129,.35);}
    .tr-btn-modify{background:#f59e0b;color:#fff;box-shadow:0 1px 3px rgba(245,158,11,.3);}
    .tr-btn-modify:hover{background:#d97706;box-shadow:0 3px 8px rgba(245,158,11,.35);}
    .tr-btn-reject{background:#ef4444;color:#fff;box-shadow:0 1px 3px rgba(239,68,68,.3);}
    .tr-btn-reject:hover{background:#dc2626;box-shadow:0 3px 8px rgba(239,68,68,.35);}
    .tr-status-pill{display:inline-flex;align-items:center;gap:4px;padding:3px 9px;border-radius:99px;font-size:10.5px;font-weight:800;white-space:nowrap;}
    .tr-change-btn{margin-top:3px;background:#fff;border:1px solid #cbd5e1;border-radius:5px;padding:2px 8px;font-size:10px;font-weight:600;color:#475569;cursor:pointer;display:inline-flex;align-items:center;gap:3px;transition:all .15s ease;}
    .tr-change-btn:hover{background:#f1f5f9;border-color:#94a3b8;color:#0f172a;}
    @media(max-width:1100px){
      .an-grid{grid-template-columns:1fr;}
      .summary-grid{grid-template-columns:repeat(3,1fr);}
    }
    @media(max-width:992px){
      .tbl-scroll-hint{display:inline-flex !important;align-items:center;gap:4px;}
    }
    @media(max-width:520px){
      .msp-grid{grid-template-columns:1fr !important;}
    }
    @media(max-width:768px){
      .summary-grid{grid-template-columns:repeat(2,1fr);gap:8px;}
      .summary-grid .sum-card:last-child{grid-column:span 2;}
      .an-hero{padding:12px 14px;flex-direction:column;align-items:flex-start;}
      .an-hero-icon{display:none;}
    }
    @media(max-width:480px){
      .summary-grid{grid-template-columns:1fr 1fr;}
      .sum-card{padding:8px;}
      .sum-card .sc-num{font-size:18px;}
      .sum-card .sc-lbl{font-size:9px;}
      .table-toolbar{flex-direction:column;align-items:stretch;}
      .tb-search{max-width:none;}
      .risk-filter-pills{justify-content:space-between;}
    }
    .cv-empty { background:#fff;border:1.5px solid #f1f5f9;border-radius:14px;padding:40px 24px 36px;text-align:center;box-shadow:0 1px 4px rgba(0,0,0,.04); }
    .cv-empty-ring { width:80px;height:80px;border-radius:50%;margin:0 auto 16px;background:linear-gradient(135deg,rgba(<?php echo $accentRgb;?>,.15),rgba(<?php echo $accentRgb;?>,.05));border:2.5px dashed rgba(<?php echo $accentRgb;?>,.3);display:flex;align-items:center;justify-content:center; }
    .cv-empty-ring i { font-size:28px;color:rgba(<?php echo $accentRgb;?>,.6); }
    .cv-empty h3 { font-size:16px;font-weight:700;color:#374151;margin:0 0 6px; }
    .cv-empty p  { font-size:13px;color:#94a3b8;margin:0 0 20px; }

    /* Action buttons */
    .btn-accent { display:inline-flex;align-items:center;gap:8px;padding:10px 20px;border-radius:10px;border:none;cursor:pointer;background:linear-gradient(135deg,<?php echo $accent;?>,<?php echo $accentDk;?>);color:#fff;font-size:13px;font-weight:700;font-family:'Inter',sans-serif;box-shadow:0 4px 14px rgba(<?php echo $accentRgb;?>,.35);transition:opacity .2s,transform .1s; }
    .btn-accent:hover { opacity:.9;transform:translateY(-1px); }
    .btn-accent-sm { padding:7px 14px;font-size:12px;border-radius:8px;box-shadow:0 2px 8px rgba(<?php echo $accentRgb;?>,.25); }

    /* ── Modals shared ── */
    .cv-modal-overlay { position:fixed;inset:0;background:rgba(15,23,42,.6);display:flex;align-items:center;justify-content:center;z-index:99999;opacity:0;pointer-events:none;transition:opacity .2s;backdrop-filter:blur(4px); }
    .cv-modal-overlay.open { opacity:1;pointer-events:all; }
    .cv-modal { background:#fff;border-radius:20px;width:100%;margin:16px;box-shadow:0 28px 72px rgba(0,0,0,.25);transform:translateY(28px) scale(.96);transition:transform .22s;overflow:hidden;max-height:90vh;display:flex;flex-direction:column; }
    .cv-modal-overlay.open .cv-modal { transform:translateY(0) scale(1); }
    .cv-modal-head { padding:20px 24px;display:flex;align-items:center;justify-content:space-between;flex-shrink:0; }
    .cv-modal-head h4 { color:#fff;font-size:16px;font-weight:700;margin:0;display:flex;align-items:center;gap:9px; }
    .cv-modal-x { width:30px;height:30px;border-radius:8px;border:none;cursor:pointer;background:rgba(255,255,255,.2);color:#fff;font-size:16px;display:flex;align-items:center;justify-content:center;transition:background .15s; }
    .cv-modal-x:hover { background:rgba(255,255,255,.32); }
    .cv-modal-btn-export { height:30px;padding:0 12px;border-radius:8px;border:none;cursor:pointer;background:rgba(255,255,255,.2);color:#fff;font-size:12px;font-weight:700;display:inline-flex;align-items:center;gap:6px;transition:all .15s;white-space:nowrap;font-family:'Inter',sans-serif; }
    .cv-modal-btn-export:hover { background:rgba(255,255,255,.32);color:#fff;transform:translateY(-1px); }
    .cv-modal-btn-export:active { transform:translateY(0); }
    .cv-modal-btn-export[disabled] { opacity:.5;cursor:not-allowed;transform:none; }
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
    #quizTimer .timer-icon { font-size: 15px; color: #7c3aed; }
    #quizTimer .timer-text { font-size: 16px; font-weight: 800; font-family: 'Consolas', 'Courier New', monospace; letter-spacing: 1px; }
    #quizTimer.timer-warning { background: #fffbeb !important; color: #b45309 !important; box-shadow: 0 4px 14px rgba(245, 158, 11, 0.35), 0 0 0 2px #f59e0b !important; }
    #quizTimer.timer-warning .timer-icon { color: #d97706 !important; }
    #quizTimer.timer-danger { background: #fef2f2 !important; color: #dc2626 !important; box-shadow: 0 4px 16px rgba(239, 68, 68, 0.45), 0 0 0 2px #ef4444 !important; animation: timerPulse 0.8s ease-in-out infinite; }
    #quizTimer.timer-danger .timer-icon { color: #dc2626 !important; }
    /* Proctoring warning banner */
    #quizViolationBar { display:none;position:sticky;top:0;z-index:10;background:#fef2f2;border-bottom:2px solid #fecaca;padding:8px 16px;font-size:12px;font-weight:700;color:#991b1b;align-items:center;gap:8px; }
    #quizViolationBar.show { display:flex; }
    .violation-count { background:#ef4444;color:#fff;border-radius:99px;padding:1px 8px;font-size:11px;margin-left:4px; }

    /* ── Student Quiz Anti-Cheat & Anti-Screenshot Protections ── */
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

    @media(max-width:860px){ .cv-cover-inner,.cv-toolbar,.cv-content { padding-left:20px;padding-right:20px; } .cv-content { padding-top:20px; } 
      .summary-grid { grid-template-columns: repeat(3, 1fr) !important; }
      .an-grid { grid-template-columns: 1fr !important; }
    }
    @media(max-width:540px){ .cv-cover { min-height:170px; height:auto; padding:24px 20px 24px; } .cv-cover-left h1 { font-size:20px; } .cv-cover-right { display:none; } .mod-card { flex-wrap:wrap; } 
      .summary-grid { grid-template-columns: repeat(3, 1fr) !important; gap:6px !important; }
      .sum-card { padding:8px 6px !important; min-height:62px !important; }
      .sum-card .sc-num { font-size:18px !important; }
      .sum-card .sc-lbl { font-size:9px !important; }
      .stu-table th, .stu-table td { padding:10px 8px; font-size:11px; }
      .stu-name { font-size:12px; }
    }
    @media(max-width:400px){ .format-grid { grid-template-columns:1fr !important; } 
      .summary-grid { grid-template-columns: repeat(2, 1fr) !important; gap:6px !important; }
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
<body class="<?php echo $isTeacher ? 'tch-ui' : 'stu-ui'; ?>">

<!-- SIDEBAR -->
<div class="cl-sidebar-overlay" id="sidebarOverlay" onclick="closeSidebar()"></div>
<?php if ($isTeacher): 
  $initials = strtoupper(substr($user['first_name'],0,1).substr($user['last_name'],0,1));
?>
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
      <li class="active"><a href="classes"><i class="fa fa-book"></i> Classes</a></li>
      <li><a href="quizzes"><i class="fa fa-question-circle"></i> Quizzes</a></li>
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
        <strong><?php echo htmlspecialchars($user['display_name'] ?? ($user['first_name'].' '.$user['last_name'])); ?></strong>
        <span><?php echo (strtoupper($user['user_group'] ?? '') === 'ADMIN') ? ('Dept Head (' . htmlspecialchars($user['department'] ?? '') . ')') : 'Teacher'; ?></span>
      </div>
    </div>
    <a href="logout" class="sb-out" title="Sign Out"><i class="fa fa-sign-out"></i></a>
  </div>
</aside>
<?php else: ?>
<aside class="stu-sb" id="sidebar">
  <div class="stu-sb-brand">
    <div class="stu-sb-logo" style="background:transparent;box-shadow:none;"><img src="<?php echo cenlearn_base_url(); ?>/dist/img/cenlearn_logo.png" alt="CenLearn Logo" style="width:100%;height:100%;object-fit:contain;border-radius:50%;display:block;"></div>
    <h2>Cen<span>Learn</span></h2>
  </div>
  <p class="stu-sb-tag">Learning Management System</p>
  <nav class="stu-sb-nav">
    <div class="stu-sb-sec">Student Menu</div>
    <ul>
      <li><a href="<?php echo $dashLink;?>"><i class="fa fa-th-large"></i> Dashboard</a></li>
      <li class="active"><a href="classes"><i class="fa fa-book"></i> My Classes</a></li>
      <li>
        <a href="quizzes"><i class="fa fa-question-circle"></i> My Quizzes
          <?php if($classPendingQuizCount > 0): ?><span class="stu-sb-badge" style="background:#8b5cf6;"><?php echo $classPendingQuizCount; ?></span><?php endif; ?>
        </a>
      </li>
      <li><a href="study_plan_history"><i class="fa fa-history"></i> Study Plan History</a></li>
      <li><a href="grades"><i class="fa fa-bar-chart"></i> Grades</a></li>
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
<?php endif; ?>

<!-- MAIN -->
<div class="cl-main" style="background:#f1f5f9;">

  <?php if(!$isTeacher): ?>
  <div class="stu-cv-mtop">
    <button class="cl-hamburger" onclick="openSidebar()" aria-label="Menu"><i class="fa fa-bars"></i></button>
    <span class="stu-cv-mtop-brand">Cen<span>Learn</span></span>
    <a href="classes" class="cl-hamburger" aria-label="Back to Classes" style="text-decoration:none;"><i class="fa fa-arrow-left"></i></a>
  </div>
  <?php endif; ?>

  <?php if($isTeacher): ?>
  <?php $tchActiveTab = $tab; include __DIR__ . '/../includes/teacher_class_shell.php'; ?>
  <?php else: ?>
  <!-- Cover Banner -->
  <div class="cv-cover">
    <div class="cv-cover-dots"></div>
    <div class="cv-cover-fade"></div>
    <!-- Math Doodles SVG Overlay -->
    <svg class="cv-math-doodles" viewBox="0 0 500 140" fill="none" xmlns="http://www.w3.org/2000/svg" preserveAspectRatio="xMaxYMid meet">
      <!-- a^2 + b^2 = c^2 top right -->
      <text x="310" y="28" font-family="'Caveat', 'Comic Sans MS', cursive, sans-serif" font-size="21" font-weight="bold" fill="rgba(255,255,255,0.22)">a² + b² = c²</text>
      <!-- Calculator icon -->
      <g transform="translate(420, 10)" stroke="rgba(255,255,255,0.24)" stroke-width="1.8" fill="none">
        <rect x="0" y="0" width="56" height="75" rx="8" />
        <rect x="7" y="7" width="42" height="16" rx="3" fill="rgba(255,255,255,0.08)" />
        <circle cx="15" cy="36" r="3.5" fill="rgba(255,255,255,0.2)" />
        <circle cx="28" cy="36" r="3.5" fill="rgba(255,255,255,0.2)" />
        <circle cx="41" cy="36" r="3.5" fill="rgba(255,255,255,0.2)" />
        <circle cx="15" cy="48" r="3.5" fill="rgba(255,255,255,0.2)" />
        <circle cx="28" cy="48" r="3.5" fill="rgba(255,255,255,0.2)" />
        <circle cx="41" cy="48" r="3.5" fill="rgba(255,255,255,0.2)" />
        <circle cx="15" cy="60" r="3.5" fill="rgba(255,255,255,0.2)" />
        <circle cx="28" cy="60" r="3.5" fill="rgba(255,255,255,0.2)" />
        <circle cx="41" cy="60" r="3.5" fill="rgba(255,255,255,0.2)" />
      </g>
      <!-- Pi symbol -->
      <text x="270" y="78" font-family="'Times New Roman', serif" font-size="34" font-style="italic" fill="rgba(255,255,255,0.22)">π</text>
      <!-- Coordinate Axes / Triangle Graph -->
      <g transform="translate(355, 50)" stroke="rgba(255,255,255,0.24)" stroke-width="1.8" fill="none">
        <line x1="0" y1="70" x2="70" y2="70" />
        <line x1="12" y1="80" x2="12" y2="5" />
        <path d="M 65 67 L 70 70 L 65 73" />
        <path d="M 9 10 L 12 5 L 15 10" />
        <polygon points="12,70 54,70 54,22" fill="rgba(255,255,255,0.06)" />
        <path d="M 12 70 L 54 22" stroke="rgba(255,255,255,0.28)" stroke-width="2" />
        <rect x="46" y="62" width="8" height="8" stroke="rgba(255,255,255,0.22)" stroke-width="1.2" />
      </g>
      <!-- Triangle doodle -->
      <g transform="translate(285, 78)" stroke="rgba(255,255,255,0.2)" stroke-width="1.5" fill="none">
        <polygon points="0,32 26,0 40,32" />
      </g>
      <!-- a^2 + b^2 = c^2 bottom right -->
      <text x="395" y="132" font-family="'Caveat', 'Comic Sans MS', cursive, sans-serif" font-size="22" font-weight="bold" fill="rgba(255,255,255,0.25)">a² + b² = c²</text>
    </svg>

    <div class="cv-cover-inner">
      <div class="cv-cover-left">
        <?php if(!$isTeacher): ?>
        <a href="classes" class="stu-cv-back"><i class="fa fa-arrow-left"></i> Back to Classes</a>
        <?php endif; ?>
        <h1><?php echo htmlspecialchars($class['class_name']); ?></h1>
        <div class="cv-cover-meta">
          <?php 
          $exactSubj = trim(preg_replace('/\s+/', ' ', (string)($class['subject'] ?? '')));
          if(!empty($exactSubj)): 
          ?><span class="cv-meta-pill"><i class="fa fa-book"></i>Subject: <?php echo htmlspecialchars($exactSubj); ?></span><?php endif; ?>
          <?php if(!empty($class['section'])): ?><span class="cv-meta-pill"><i class="fa fa-tag"></i>Section <?php echo htmlspecialchars($class['section']); ?></span><?php endif; ?>
          <?php if(!empty($class['year_level'])): ?><span class="cv-meta-pill"><i class="fa fa-calendar"></i>Year <?php echo htmlspecialchars($class['year_level']); ?></span><?php endif; ?>
          <?php if(!empty($class['program_code'])): ?><span class="cv-meta-pill"><i class="fa fa-university"></i><?php echo htmlspecialchars($class['program_code']); ?></span><?php endif; ?>
          <span class="cv-meta-pill"><i class="fa fa-user"></i><?php echo strtoupper(htmlspecialchars(trim($class['tf'].' '.$class['tl']))); ?></span>
        </div>

        <?php if(!$isTeacher): ?>
          <?php if($classLiveSession): ?>
          <div style="margin-top:12px;background:linear-gradient(135deg,#dc2626,#ef4444);color:#fff;padding:8px 14px;border-radius:10px;display:inline-flex;align-items:center;gap:10px;box-shadow:0 4px 14px rgba(220,38,38,0.4);">
            <span style="display:inline-block;width:8px;height:8px;border-radius:50%;background:#fff;box-shadow:0 0 0 0 rgba(255,255,255,0.7);animation:live-pulse 1.5s infinite;"></span>
            <strong style="font-size:12.5px;">LIVE Online Class is in progress!</strong>
            <a href="live_class?id=<?php echo $class_id; ?>&join=<?php echo intval($classLiveSession['id']); ?>" style="background:#fff;color:#dc2626;font-weight:800;border-radius:6px;padding:3px 10px;font-size:11.5px;text-decoration:none;">Join Session &rarr;</a>
          </div>
          <?php elseif($classNextSchedSession): ?>
          <div style="margin-top:10px;background:rgba(15,23,42,0.65);border:1px solid rgba(255,255,255,0.2);backdrop-filter:blur(8px);color:#fff;padding:6px 12px;border-radius:8px;display:inline-flex;align-items:center;gap:8px;font-size:12px;">
            <i class="fa fa-video-camera" style="color:#38bdf8;"></i>
            <span><strong>Upcoming Online Class:</strong> <?php echo date('M d, Y \a\t g:i A', strtotime($classNextSchedSession['scheduled_at'])); ?></span>
            <a href="class_view?id=<?php echo $class_id; ?>&tab=online" style="color:#7dd3fc;font-weight:700;margin-left:4px;text-decoration:none;">View &rarr;</a>
          </div>
          <?php endif; ?>
        <?php endif; ?>
      </div>
      <div class="cv-cover-right"></div>
    </div>
  </div>
  <?php endif; ?>

  <!-- Horizontal Navigation Tabs (Students Only) -->
  <?php if(!$isTeacher): ?>
  <nav class="cv-nav-tabs">
    <a href="class_view?id=<?php echo $class_id;?>&tab=materials" class="cv-tab-item <?php echo $tab==='materials'?'active':''; ?>">
      <i class="fa fa-book"></i> Materials
    </a>
    <a href="class_view?id=<?php echo $class_id;?>&tab=classwork" class="cv-tab-item <?php echo $tab==='classwork'?'active':''; ?>">
      <i class="fa fa-file-text-o"></i> Classwork
    </a>
    <a href="class_view?id=<?php echo $class_id;?>&tab=online" class="cv-tab-item <?php echo $tab==='online'?'active':''; ?>">
      <i class="fa fa-video-camera"></i> Online Class
      <?php if($classLiveSession): ?><span class="stu-live-dot" title="Live now"></span><?php endif; ?>
    </a>
    <a href="class_view?id=<?php echo $class_id;?>&tab=grades" class="cv-tab-item <?php echo $tab==='grades'?'active':''; ?>">
      <i class="fa fa-bar-chart"></i> Grades
    </a>
  </nav>
  <?php endif; ?>

  <!-- Content -->
  <div class="cv-content" style="padding:22px 24px;">

  <?php if($tab === 'materials'): ?>
  <!-- ═══════════════ MATERIALS TAB ═══════════════ -->

    <?php if($current_folder_id > 0 && $currentFolder): ?>
      <!-- INSIDE A FOLDER -->
      <div class="folder-nav-bar">
        <div class="folder-breadcrumb">
          <a href="class_view?id=<?php echo $class_id;?>&tab=materials"><i class="fa fa-folder-open-o"></i> Class Materials</a>
          <i class="fa fa-angle-right" style="color:#cbd5e1;"></i>
          <span><i class="fa fa-folder-open" style="color:#f59e0b;"></i> <?php echo htmlspecialchars($currentFolder['name']); ?></span>
          <span class="folder-tag-pill folder-tag-viewable"><i class="fa fa-eye"></i> Visible to All</span>
        </div>
        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
          <?php if($isTeacher): ?>
          <button class="btn btn-default btn-xs" style="border-radius:6px;font-size:11.5px;font-weight:700;padding:5px 12px;background:#fff;border:1px solid #d1d5db;cursor:pointer;" onclick="openEditFolderModal(<?php echo htmlspecialchars(json_encode($currentFolder), ENT_QUOTES, 'UTF-8'); ?>)">
            <i class="fa fa-pencil"></i> Edit
          </button>
          <button class="btn btn-default btn-xs" style="border-radius:6px;font-size:11.5px;font-weight:700;padding:5px 12px;background:#fef2f2;border:1px solid #fecaca;color:#ef4444;cursor:pointer;" onclick="deleteFolder(<?php echo $current_folder_id; ?>)">
            <i class="fa fa-trash"></i>
          </button>
          <button class="btn-green-action" onclick="openUploadModal(<?php echo $current_folder_id; ?>)"><i class="fa fa-cloud-upload"></i> Upload Module</button>
          <?php endif; ?>
          <a href="class_view?id=<?php echo $class_id;?>&tab=materials" class="btn btn-default btn-xs" style="border-radius:6px;font-size:11.5px;font-weight:700;padding:5px 12px;background:#f8fafc;border:1px solid #e2e8f0;text-decoration:none;color:#475569;display:inline-flex;align-items:center;gap:4px;">
            <i class="fa fa-arrow-left"></i> All Materials
          </a>
        </div>
      </div>

      <!-- Modules inside this folder -->
      <?php if(empty($modules)): ?>
      <div class="cv-empty-box">
        <div class="cv-empty-circle"><i class="fa fa-cloud-upload"></i></div>
        <h3 class="cv-empty-title">No files in this folder</h3>
        <p class="cv-empty-sub"><?php echo $isTeacher ? 'Upload presentation slides or learning modules to get started.' : 'No materials have been uploaded to this folder yet.'; ?></p>
        <?php if($isTeacher): ?>
        <div>
          <button class="btn-green-action" onclick="openUploadModal(<?php echo $current_folder_id; ?>)"><i class="fa fa-cloud-upload"></i> Upload Module</button>
        </div>
        <?php endif; ?>
      </div>
      <?php else: ?>
      <div class="mod-grid">
        <?php foreach($modules as $m): [$ico,$clr,$bg] = fileIcon($m['original_name']); 
          $isPpt = preg_match('/\.(ppt|pptx)$/i', $m['original_name']);
        ?>
        <div class="mod-card">
          <div class="mod-card-main">
            <div class="mod-card-icon" style="background:<?php echo $bg;?>;"><i class="fa <?php echo $ico;?>" style="color:<?php echo $clr;?>;"></i></div>
            <div class="mod-card-body">
              <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                <div class="mod-card-title" title="<?php echo htmlspecialchars($m['title']); ?>"><?php echo htmlspecialchars($m['title']); ?></div>
                <?php if($isPpt): ?>
                  <span style="font-size:9.5px;background:#fff7ed;color:#ea580c;border:1px solid #fed7aa;padding:1px 6px;border-radius:4px;font-weight:700;"><i class="fa fa-file-powerpoint-o"></i> PPT Presentation</span>
                <?php endif; ?>
              </div>
              <?php if(!empty($m['topic'])): ?>
                <div style="font-size:11px;color:#64748b;margin-bottom:4px;"><i class="fa fa-tag" style="margin-right:4px;"></i><?php echo htmlspecialchars($m['topic']); ?></div>
              <?php endif; ?>
              <div class="mod-card-meta">
                <span><i class="fa fa-file-o"></i><?php echo htmlspecialchars($m['original_name']); ?></span>
                <span><i class="fa fa-database"></i><?php echo fmtSize($m['file_size']); ?></span>
                <span><i class="fa fa-clock-o"></i><?php echo date('M d, Y', strtotime($m['uploaded_at'])); ?></span>
                <?php if(!empty($m['uploaded_by'])): ?>
                  <span><i class="fa fa-user"></i> <?php echo htmlspecialchars($m['uploaded_by']); ?></span>
                <?php endif; ?>
              </div>
            </div>
          </div>
          <div class="mod-card-actions">
            <a href="module_view?id=<?php echo $m['id']; ?>" target="_blank" class="btn-view" style="<?php echo $isPpt ? 'background:linear-gradient(135deg,#f97316,#ea580c);' : ''; ?>">
              <i class="fa <?php echo $isPpt ? 'fa-play-circle' : 'fa-eye'; ?>"></i> <?php echo $isPpt ? 'View Presentation' : 'View Module'; ?>
            </a>
            <a href="module_download?id=<?php echo $m['id']; ?>" class="btn-download"><i class="fa fa-download"></i> Download</a>
            <?php if($isTeacher || ($m['uploaded_by'] === $user['user_code'])): ?>
            <button type="button" class="btn-icon-del" onclick="deleteModule(<?php echo (int)$m['id']; ?>)" title="Delete"><i class="fa fa-trash"></i></button>
            <?php endif; ?>
          </div>
        </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>

    <?php else: ?>
      <!-- ROOT MATERIALS VIEW -->

      <!-- Section Header -->
      <div class="cv-materials-hdr">
        <div class="cv-materials-title">
          <i class="fa fa-folder"></i>
          <h2>Class Materials</h2>
        </div>
        <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
          <?php if($isTeacher): ?>
          <button class="btn-green-action" onclick="openCreateFolderModal()"><i class="fa fa-folder"></i> + New Folder</button>
          <button class="btn-green-action" onclick="openUploadModal(0)"><i class="fa fa-cloud-upload"></i> Upload Module</button>
          <?php endif; ?>
          <span class="badge-file-count"><?php echo $totalClassFiles; ?> file<?php echo $totalClassFiles !== 1 ? 's' : ''; ?></span>
        </div>
      </div>

      <?php if(empty($modules) && empty($classFolders)): ?>
      <!-- Empty State matching design -->
      <div class="cv-empty-box">
        <div class="cv-empty-circle"><i class="fa fa-cloud-upload"></i></div>
        <h3 class="cv-empty-title">No materials yet</h3>
        <p class="cv-empty-sub"><?php echo $isTeacher ? 'Create a folder or upload your first module to get started.' : 'Your instructor has not uploaded materials yet.'; ?></p>
        <?php if($isTeacher): ?>
        <div style="display:inline-flex;align-items:center;justify-content:center;gap:10px;flex-wrap:wrap;">
          <button class="btn-green-action" onclick="openCreateFolderModal()"><i class="fa fa-folder"></i> + New Folder</button>
          <button class="btn-green-action" onclick="openUploadModal(0)"><i class="fa fa-cloud-upload"></i> Upload Module</button>
        </div>
        <?php endif; ?>
      </div>
      <?php else: ?>

      <!-- 1. Folders Section -->
      <?php if(!empty($classFolders)): ?>
      <div class="cv-section-hdr" style="margin-bottom:10px;">
        <h2 style="font-size:14px;"><i class="fa fa-folder" style="color:#f59e0b;"></i> Folders</h2>
        <span style="font-size:12px;color:#64748b;font-weight:600;"><?php echo count($classFolders); ?> folder<?php echo count($classFolders)!==1?'s':''; ?></span>
      </div>
      <div class="folder-grid">
        <?php foreach($classFolders as $f): ?>
        <div class="folder-card" onclick="window.location.href='class_view?id=<?php echo $class_id;?>&tab=materials&folder_id=<?php echo $f['id'];?>'">
          <?php if($isTeacher): ?>
          <div class="folder-card-menu" onclick="event.stopPropagation();">
            <button type="button" class="folder-opt-btn" onclick="openEditFolderModal(<?php echo htmlspecialchars(json_encode($f), ENT_QUOTES, 'UTF-8'); ?>)" title="Edit Folder"><i class="fa fa-pencil"></i></button>
            <button type="button" class="folder-opt-btn text-danger" onclick="deleteFolder(<?php echo (int)$f['id']; ?>)" title="Delete Folder"><i class="fa fa-trash"></i></button>
          </div>
          <?php endif; ?>
          <div class="folder-svg-wrap">
            <?php echo renderFolderSvg(54, 43); ?>
          </div>
          <div class="folder-card-name" title="<?php echo htmlspecialchars($f['name']); ?>"><?php echo htmlspecialchars($f['name']); ?></div>
        </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>

      <!-- 2. Files Section -->
      <?php if(!empty($modules)): ?>
      <div class="cv-section-hdr" style="margin-top:<?php echo !empty($classFolders)?'14px':'0'; ?>;margin-bottom:10px;">
        <h2 style="font-size:14px;"><i class="fa fa-file-text-o" style="color:#3b82f6;"></i> <?php echo !empty($classFolders) ? 'Files' : 'Uploaded Modules'; ?></h2>
        <span style="font-size:12px;color:#64748b;font-weight:600;"><?php echo count($modules); ?> file<?php echo count($modules)!==1?'s':''; ?></span>
      </div>
      <div class="mod-grid">
        <?php foreach($modules as $m): [$ico,$clr,$bg] = fileIcon($m['original_name']); 
          $isPpt = preg_match('/\.(ppt|pptx)$/i', $m['original_name']);
        ?>
        <div class="mod-card">
          <div class="mod-card-main">
            <div class="mod-card-icon" style="background:<?php echo $bg;?>;"><i class="fa <?php echo $ico;?>" style="color:<?php echo $clr;?>;"></i></div>
            <div class="mod-card-body">
              <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                <div class="mod-card-title" title="<?php echo htmlspecialchars($m['title']); ?>"><?php echo htmlspecialchars($m['title']); ?></div>
                <?php if($isPpt): ?>
                  <span style="font-size:9.5px;background:#fff7ed;color:#ea580c;border:1px solid #fed7aa;padding:1px 6px;border-radius:4px;font-weight:700;"><i class="fa fa-file-powerpoint-o"></i> PPT Presentation</span>
                <?php endif; ?>
              </div>
              <?php if(!empty($m['topic'])): ?>
                <div style="font-size:11px;color:#64748b;margin-bottom:4px;"><i class="fa fa-tag" style="margin-right:4px;"></i><?php echo htmlspecialchars($m['topic']); ?></div>
              <?php endif; ?>
              <div class="mod-card-meta">
                <span><i class="fa fa-file-o"></i><?php echo htmlspecialchars($m['original_name']); ?></span>
                <span><i class="fa fa-database"></i><?php echo fmtSize($m['file_size']); ?></span>
                <span><i class="fa fa-clock-o"></i><?php echo date('M d, Y', strtotime($m['uploaded_at'])); ?></span>
                <?php if(!empty($m['uploaded_by'])): ?>
                  <span><i class="fa fa-user"></i> <?php echo htmlspecialchars($m['uploaded_by']); ?></span>
                <?php endif; ?>
              </div>
            </div>
          </div>
          <div class="mod-card-actions">
            <a href="module_view?id=<?php echo $m['id']; ?>" target="_blank" class="btn-view" style="<?php echo $isPpt ? 'background:linear-gradient(135deg,#f97316,#ea580c);' : ''; ?>">
              <i class="fa <?php echo $isPpt ? 'fa-play-circle' : 'fa-eye'; ?>"></i> <?php echo $isPpt ? 'View Presentation' : 'View Module'; ?>
            </a>
            <a href="module_download?id=<?php echo $m['id']; ?>" class="btn-download"><i class="fa fa-download"></i> Download</a>
            <?php if($isTeacher || ($m['uploaded_by'] === $user['user_code'])): ?>
            <button type="button" class="btn-icon-del" onclick="deleteModule(<?php echo (int)$m['id']; ?>)" title="Delete"><i class="fa fa-trash"></i></button>
            <?php endif; ?>
          </div>
        </div>
        <?php endforeach; ?>
      </div>
      <?php elseif(!empty($classFolders)): ?>
      <div style="background:#ffffff;border:1.5px dashed #cbd5e1;border-radius:12px;padding:24px 20px;text-align:center;color:#64748b;margin-bottom:14px;">
        <i class="fa fa-info-circle" style="color:#0284c7;font-size:22px;margin-bottom:8px;display:block;"></i>
        <strong style="color:#1e293b;font-size:13px;display:block;margin-bottom:2px;">All files are organized in the folders above</strong>
        <span style="font-size:12px;color:#64748b;">Click any folder above to open and browse presentation slides or learning modules.</span>
      </div>
      <?php endif; ?>

      <?php endif; ?>

    <?php endif; ?>

  <?php elseif($tab === 'classwork'): ?>
  <!-- ═══════════════ CLASSWORK TAB ═══════════════ -->

    <!-- ASSIGNMENTS SECTION -->
    <div class="cv-section-hdr" style="margin-bottom:12px;">
      <h2><i class="fa fa-pencil-square-o" style="color:#f59e0b;"></i> Assignments</h2>
      <div style="display:flex;align-items:center;gap:10px;">
        <span style="font-size:12px;color:#94a3b8;font-weight:500;"><?php echo count($assignments); ?> total</span>
        <?php if($isTeacher): ?>
        <?php endif; ?>
      </div>
    </div>

    <?php if(empty($assignments)): ?>
    <div class="cv-empty" style="margin-bottom:28px;">
      <div class="cv-empty-ring" style="background:linear-gradient(135deg,rgba(245,158,11,.12),rgba(245,158,11,.04));border-color:rgba(245,158,11,.25);"><i class="fa fa-pencil-square-o" style="color:rgba(245,158,11,.5);"></i></div>
      <h3>No assignments yet</h3>
      <p><?php echo $isTeacher ? 'Create your first assignment.' : 'No assignments have been posted yet.'; ?></p>
      <?php if($isTeacher): ?>
      <?php endif; ?>
    </div>
    <?php else: ?>
    <div class="cw-grid" style="margin-bottom:28px;">
      <?php foreach($assignments as $a):
        $isDue = $a['due_date'] && strtotime($a['due_date']) < time();
        $mySub = $myAssignSubs[$a['id']] ?? null;
      ?>
      <div class="cw-card">
        <div class="cw-card-top">
          <div class="cw-card-main">
            <div class="cw-type-badge" style="background:linear-gradient(135deg,#f59e0b,#d97706);"><i class="fa fa-pencil-square-o"></i></div>
            <div class="cw-card-info">
              <div class="cw-card-title"><?php echo htmlspecialchars($a['title']); ?></div>
              <div class="cw-card-meta">
                <span><i class="fa fa-star-o"></i><?php echo $a['points']; ?> pts</span>
                <?php if($a['due_date']): ?>
                <span style="color:<?php echo $isDue?'#ef4444':'#64748b'; ?>;"><i class="fa fa-calendar"></i>Due <?php echo date('M d, Y g:i A', strtotime($a['due_date'])); ?></span>
                <?php endif; ?>
                <?php if($isTeacher): ?><span><i class="fa fa-users"></i><?php echo $a['sub_count']; ?> submitted</span><?php endif; ?>
              </div>
              <?php if($a['instructions']): ?><p class="cw-card-desc"><?php echo nl2br(htmlspecialchars($a['instructions'])); ?></p><?php endif; ?>
            </div>
          </div>
          <div class="cw-card-actions">
            <?php if($isTeacher): ?>
            <button type="button" class="btn-accent btn-accent-sm" style="background:linear-gradient(135deg,#f59e0b,#d97706);box-shadow:none;cursor:pointer;" onclick="viewSubmissions(<?php echo (int)$a['id']; ?>, <?php echo htmlspecialchars(json_encode($a['title']), ENT_QUOTES, 'UTF-8'); ?>)"><i class="fa fa-list"></i> Submissions</button>
            <button type="button" class="btn-icon-del" onclick="deleteAssignment(<?php echo (int)$a['id']; ?>)"><i class="fa fa-trash"></i></button>
            <?php else: ?>
              <?php if($mySub): ?>
                <?php if($mySub['grade'] !== null): ?>
                <span class="status-pill status-graded"><i class="fa fa-check"></i> Graded: <?php echo $mySub['grade']; ?>/<?php echo $a['points']; ?></span>
                <?php else: ?>
                <span class="status-pill status-submitted"><i class="fa fa-check"></i> Submitted</span>
                <?php endif; ?>

                <!-- View Submission Button -->
                <button type="button" class="btn-accent btn-accent-sm" style="background:#0284c7;color:#fff;box-shadow:none;cursor:pointer;" onclick="viewMyAssignmentSubmission(<?php echo (int)$a['id']; ?>, <?php echo htmlspecialchars(json_encode($a['title']), ENT_QUOTES, 'UTF-8'); ?>)" title="View your submitted files and notes">
                  <i class="fa fa-eye"></i> View
                </button>

                <!-- Change / Update Submission Button (Allowed ONLY IF due date has NOT passed) -->
                <?php if(!$isDue): ?>
                <button type="button" class="btn-accent btn-accent-sm" style="background:linear-gradient(135deg,#f59e0b,#d97706);box-shadow:none;cursor:pointer;" onclick="changeAssignment(<?php echo (int)$a['id']; ?>, <?php echo htmlspecialchars(json_encode($a['title']), ENT_QUOTES, 'UTF-8'); ?>)" title="Due date has not passed. You can change your submission.">
                  <i class="fa fa-pencil"></i> Change
                </button>
                <?php else: ?>
                <span class="status-pill status-closed" style="font-size:11px;" title="Due date has passed. Submission is now locked."><i class="fa fa-lock"></i> Locked</span>
                <?php endif; ?>

              <?php elseif(!$isDue): ?>
              <span class="status-pill" style="background:#fffbeb;color:#b45309;border:1.5px solid #fde68a;font-weight:700;"><i class="fa fa-clock-o"></i> Coming Task</span>
              <button type="button" class="btn-accent btn-accent-sm" style="background:linear-gradient(135deg,#f59e0b,#d97706);box-shadow:none;cursor:pointer;" onclick="submitAssignment(<?php echo (int)$a['id']; ?>, <?php echo htmlspecialchars(json_encode($a['title']), ENT_QUOTES, 'UTF-8'); ?>)"><i class="fa fa-upload"></i> Submit</button>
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
      <div style="display:flex;align-items:center;gap:10px;">
        <span style="font-size:12px;color:#64748b;font-weight:600;"><?php echo count($quizzes); ?> total</span>
        <?php if($isTeacher): ?>
        <?php endif; ?>
      </div>
    </div>

    <?php if(empty($quizzes)): ?>
    <div class="cv-empty">
      <div class="cv-empty-ring" style="background:linear-gradient(135deg,rgba(139,92,246,.12),rgba(139,92,246,.04));border-color:rgba(139,92,246,.25);"><i class="fa fa-question-circle" style="color:rgba(139,92,246,.5);"></i></div>
      <h3>No quizzes yet</h3>
      <p><?php echo $isTeacher ? 'Create your first quiz.' : 'No quizzes have been posted yet.'; ?></p>
      <?php if($isTeacher): ?>
      <?php endif; ?>
    </div>
    <?php else: ?>
    <div class="cw-grid">
      <?php foreach($quizzes as $qz):
        $mySub = $myQuizSubs[$qz['id']] ?? null;
        $isDue = $qz['due_date'] && strtotime($qz['due_date']) < time();
        $isUpcoming = !empty($qz['start_date']) && strtotime($qz['start_date']) > time();
      ?>
      <div class="cw-card">
        <div class="cw-card-top">
          <div class="cw-card-main">
            <div class="cw-type-badge" style="background:linear-gradient(135deg,#8b5cf6,#6d28d9);"><i class="fa fa-question-circle"></i></div>
            <div class="cw-card-info">
              <div class="cw-card-title"><?php echo htmlspecialchars($qz['title']); ?></div>
              <div class="cw-card-meta">
                <span><i class="fa fa-list-ol"></i><?php echo $qz['q_count']; ?> questions</span>
                <?php if($qz['time_limit']): ?><span><i class="fa fa-clock-o"></i><?php echo $qz['time_limit']; ?> min</span><?php endif; ?>
                <?php if(!empty($qz['start_date'])): ?><span style="color:#0284c7;"><i class="fa fa-clock-o"></i>Starts <?php echo date('M d, Y g:i A', strtotime($qz['start_date'])); ?></span><?php endif; ?>
                <?php if($qz['due_date']): ?><span style="color:<?php echo $isDue?'#ef4444':'#64748b'; ?>;"><i class="fa fa-hourglass-end"></i>Due <?php echo date('M d, Y g:i A', strtotime($qz['due_date'])); ?></span><?php endif; ?>
                <?php if($isTeacher): ?><span><i class="fa fa-users"></i><?php echo $qz['sub_count']; ?> submitted</span><?php endif; ?>
                <span class="status-pill <?php echo $qz['is_active']?'status-open':'status-closed'; ?>"><?php echo $qz['is_active']?'Open':'Closed'; ?></span>
              </div>
              <?php if($qz['instructions']): ?><p class="cw-card-desc"><?php echo nl2br(htmlspecialchars($qz['instructions'])); ?></p><?php endif; ?>
            </div>
          </div>
          <div class="cw-card-actions">
            <?php if($isTeacher): ?>
            <button type="button" class="btn-accent btn-accent-sm" style="background:linear-gradient(135deg,#8b5cf6,#6d28d9);box-shadow:none;cursor:pointer;" onclick="viewQuizResults(<?php echo (int)$qz['id']; ?>, <?php echo htmlspecialchars(json_encode($qz['title']), ENT_QUOTES, 'UTF-8'); ?>)"><i class="fa fa-bar-chart"></i> Results</button>
            <button type="button" class="btn-icon-del" onclick="deleteQuiz(<?php echo (int)$qz['id']; ?>)"><i class="fa fa-trash"></i></button>
            <?php else: ?>
              <?php 
                $hasRetake = !empty($myQuizRetakes[$qz['id']]);
              ?>
              <?php if($mySub && !$hasRetake): ?>
                <?php if(intval($mySub['is_released'] ?? 0) === 1 || intval($qz['scores_released'] ?? 0) === 1): ?>
                  <span class="status-pill status-done"><i class="fa fa-check"></i> <?php echo $mySub['score']; ?>/<?php echo $mySub['total_points']; ?></span>
                  <a href="quizzes?review=<?php echo (int)$qz['id']; ?>" class="btn-accent btn-accent-sm" style="background:#0284c7;box-shadow:none;text-decoration:none;display:inline-flex;align-items:center;gap:4px;font-size:12px;padding:6px 12px;"><i class="fa fa-lightbulb-o"></i> Review Feedback</a>
                <?php else: ?>
                  <span class="status-pill" style="background:#fffbeb;color:#b45309;border:1px solid #fde68a;"><i class="fa fa-clock-o"></i> Under Review</span>
                  <span style="font-size:12px;font-weight:600;color:#64748b;display:inline-flex;align-items:center;gap:4px;"><i class="fa fa-hourglass-half"></i> Awaiting Release</span>
                <?php endif; ?>
              <?php elseif($isUpcoming && !$hasRetake): ?>
                <span class="status-pill" style="background:#eff6ff;color:#1d4ed8;border:1px solid #bfdbfe;font-weight:700;"><i class="fa fa-lock"></i> Opens <?php echo date('M d, g:i A', strtotime($qz['start_date'])); ?></span>
              <?php elseif($hasRetake): ?>
                <span class="status-pill" style="background:#fef3c7;color:#92400e;border:1.5px solid #fcd34d;font-weight:700;"><i class="fa fa-refresh"></i> Retake Allowed</span>
                <button type="button" class="btn-accent btn-accent-sm" style="background:linear-gradient(135deg,#f59e0b,#d97706);box-shadow:none;cursor:pointer;" onclick="takeQuiz(<?php echo (int)$qz['id']; ?>)"><i class="fa fa-refresh"></i> Retake Quiz</button>
              <?php elseif($qz['is_active'] && !$isDue): ?>
                <span class="status-pill" style="background:#ecfdf5;color:#059669;border:1.5px solid #a7f3d0;font-weight:700;"><i class="fa fa-check-circle"></i> Available</span>
                <button type="button" class="btn-accent btn-accent-sm" style="background:linear-gradient(135deg,#8b5cf6,#6d28d9);box-shadow:none;cursor:pointer;" onclick="takeQuiz(<?php echo (int)$qz['id']; ?>)"><i class="fa fa-play"></i> Take Quiz</button>
              <?php else: ?>
                <span class="status-pill status-closed" style="background:#fee2e2;color:#991b1b;border:1px solid #fecaca;font-weight:700;"><i class="fa fa-clock-o"></i> <?php echo $isDue?'Expired':'Closed'; ?></span>
                <button type="button" class="btn-accent btn-accent-sm" disabled style="background:#e2e8f0;color:#94a3b8;border:1px solid #cbd5e1;cursor:not-allowed;box-shadow:none;opacity:0.8;" title="This quiz has expired and submissions are closed."><i class="fa fa-lock"></i> Expired</button>
              <?php endif; ?>
            <?php endif; ?>
          </div>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
  <?php elseif($tab === 'online'): ?>
  <!-- ═══════════════ ONLINE CLASS TAB ═══════════════ -->
    <?php
    $stuSessions = [];
    $stuSessQ = $conn->query("SELECT id, title, scheduled_at, started_at, ended_at, status FROM live_sessions WHERE class_id=$class_id ORDER BY FIELD(status,'live','scheduled','ended'), COALESCE(started_at, scheduled_at, created_at) DESC LIMIT 50");
    if ($stuSessQ) while ($sr = $stuSessQ->fetch_assoc()) $stuSessions[] = $sr;
    $stuSessCount = count($stuSessions);
    ?>
    <?php if(isset($_GET['err']) && $_GET['err'] === 'not_time'): ?>
    <div class="alert alert-warning" style="border-radius:10px;background:#fef3c7;color:#92400e;border:1.5px solid #fde68a;padding:12px 18px;margin-bottom:18px;display:flex;align-items:center;gap:12px;">
      <i class="fa fa-clock-o" style="font-size:22px;color:#d97706;"></i>
      <div>
        <strong>Schedule Restricted:</strong> This online class is scheduled for <strong><?php echo htmlspecialchars($_GET['time'] ?? 'a future time'); ?></strong>. You cannot start or join this class before the scheduled time.
      </div>
    </div>
    <?php endif; ?>

    <?php if ($isTeacher): ?>
    <div class="tch-online-hdr">
      <h2><i class="fa fa-video-camera"></i> Online Classes</h2>
      <div class="tch-online-actions">
        <span class="tch-count-pill"><?php echo $stuSessCount; ?> session<?php echo $stuSessCount !== 1 ? 's' : ''; ?></span>
        <button type="button" class="btn-green-action" onclick="openNewOnlineSessionModal()"><i class="fa fa-plus"></i> New Session</button>
      </div>
    </div>

    <?php if (empty($stuSessions)): ?>
    <div class="cv-empty">
      <div class="cv-empty-ring tch-ring-slate"><i class="fa fa-video-camera"></i></div>
      <h3>No online classes yet</h3>
      <p>Schedule your first online class.</p>
      <button type="button" class="btn-green-action" onclick="openNewOnlineSessionModal()"><i class="fa fa-plus"></i> New Session</button>
    </div>
    <?php else: ?>
    <div class="tch-sess-list">
      <?php foreach ($stuSessions as $ss):
        $ssStatus = in_array($ss['status'], ['live', 'scheduled', 'ended'], true) ? $ss['status'] : 'ended';
        $ssWhen = $ss['started_at'] ?: ($ss['scheduled_at'] ?: null);
        $ssDur = '';
        if ($ssStatus === 'ended' && $ss['started_at'] && $ss['ended_at']) {
            $mins = max(0, (int) round((strtotime($ss['ended_at']) - strtotime($ss['started_at'])) / 60));
            $ssDur = $mins >= 60 ? floor($mins / 60) . 'h ' . ($mins % 60) . 'm' : $mins . ' min';
        }
      ?>
      <div class="tch-sess-card is-<?php echo $ssStatus; ?>" id="tchSessRow_<?php echo $ss['id']; ?>">
        <div class="tch-sess-main">
          <div class="tch-sess-ic"><i class="fa fa-video-camera"></i></div>
          <div class="tch-sess-body">
            <div class="tch-sess-title"><?php echo htmlspecialchars(str_ireplace('Live Class', 'Online Class', $ss['title'] ?: 'Online Class')); ?></div>
            <div class="tch-sess-meta">
              <span class="tch-sess-pill <?php echo $ssStatus; ?>"><?php echo $ssStatus === 'live' ? 'Live Now' : ($ssStatus === 'scheduled' ? 'Scheduled' : 'Ended'); ?></span>
              <?php if ($ssWhen): ?><span><i class="fa fa-calendar"></i><?php echo date('M d, Y g:i A', strtotime($ssWhen)); ?></span><?php endif; ?>
              <?php if ($ssDur !== ''): ?><span><i class="fa fa-hourglass-half"></i><?php echo $ssDur; ?></span><?php endif; ?>
            </div>
          </div>
        </div>
        <div style="display:inline-flex;align-items:center;gap:8px;flex-wrap:wrap;">
          <?php if ($ssStatus === 'live'): ?>
            <a href="live_class?id=<?php echo $class_id; ?>&join=<?php echo $ss['id']; ?>" class="btn-green-action" style="background:linear-gradient(135deg,#ef4444,#dc2626);"><i class="fa fa-video-camera"></i> Join Live Room</a>
          <?php elseif ($ssStatus === 'scheduled'): ?>
            <?php 
              $isFuture = (!empty($ss['scheduled_at']) && strtotime($ss['scheduled_at']) > time());
            ?>
            <?php if ($isFuture): ?>
              <button type="button" class="btn-green-action" disabled style="background:#94a3b8;cursor:not-allowed;opacity:0.75;" title="Cannot start online class before the scheduled time">
                <i class="fa fa-clock-o"></i> Starts <?php echo date('g:i A', strtotime($ss['scheduled_at'])); ?>
              </button>
            <?php else: ?>
              <a href="live_class?id=<?php echo $class_id; ?>&start=<?php echo $ss['id']; ?>" class="btn-green-action"><i class="fa fa-play"></i> Start Class</a>
            <?php endif; ?>
            <button type="button" class="btn-action-icon" style="background:#fee2e2;color:#dc2626;border:1px solid #fecaca;border-radius:8px;padding:7px 11px;cursor:pointer;" onclick="deleteOnlineSession(<?php echo $ss['id']; ?>)" title="Delete Session"><i class="fa fa-trash"></i></button>
          <?php else: ?>
            <button type="button" class="btn-action-icon" style="background:#e0f2fe;color:#0284c7;border:1px solid #bae6fd;border-radius:8px;padding:7px 13px;font-size:12px;font-weight:700;cursor:pointer;display:inline-flex;align-items:center;gap:5px;" onclick="viewOnlineAttendance(<?php echo $ss['id']; ?>, '<?php echo htmlspecialchars(addslashes(str_ireplace('Live Class', 'Online Class', $ss['title'] ?: 'Online Class'))); ?>')"><i class="fa fa-list"></i> Attendance</button>
            <button type="button" class="btn-action-icon" style="background:#f0fdf4;color:#15803d;border:1px solid #bbf7d0;border-radius:8px;padding:7px 13px;font-size:12px;font-weight:700;cursor:pointer;display:inline-flex;align-items:center;gap:5px;" onclick="exportOnlineSessionCSV(<?php echo $ss['id']; ?>, '<?php echo htmlspecialchars(addslashes(str_ireplace('Live Class', 'Online Class', $ss['title'] ?: 'Online Class'))); ?>')" title="Export Attendance to CSV"><i class="fa fa-download"></i> Export</button>
            <button type="button" class="btn-action-icon" style="background:#fee2e2;color:#dc2626;border:1px solid #fecaca;border-radius:8px;padding:7px 11px;cursor:pointer;" onclick="deleteOnlineSession(<?php echo $ss['id']; ?>)" title="Delete Session"><i class="fa fa-trash"></i></button>
          <?php endif; ?>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php else: ?>
    <div class="stu-live-hdr">
      <h2><i class="fa fa-video-camera"></i> Online Class Sessions</h2>
      <div class="stu-live-actions">
        <?php if ($classLiveSession): ?>
        <a href="live_class?id=<?php echo $class_id; ?>&join=<?php echo intval($classLiveSession['id']); ?>" class="stu-live-join is-live">
          <i class="fa fa-video-camera"></i> Join Live Now
        </a>
        <?php endif; ?>
        <span class="stu-live-count"><?php echo $stuSessCount; ?> session<?php echo $stuSessCount !== 1 ? 's' : ''; ?></span>
      </div>
    </div>

    <?php if (empty($stuSessions)): ?>
    <div class="cv-empty">
      <div class="stu-live-empty-ic"><i class="fa fa-video-camera"></i></div>
      <h3>No online classes scheduled</h3>
      <p>Your instructor has not scheduled any live online classes or video sessions yet.</p>
    </div>
    <?php else: ?>
    <div class="stu-live-list">
      <?php foreach ($stuSessions as $ss):
        $ssStatus = in_array($ss['status'], ['live', 'scheduled', 'ended'], true) ? $ss['status'] : 'ended';
        $ssWhen = $ss['started_at'] ?: ($ss['scheduled_at'] ?: null);
        $ssDur = '';
        if ($ssStatus === 'ended' && $ss['started_at'] && $ss['ended_at']) {
            $mins = max(0, (int) round((strtotime($ss['ended_at']) - strtotime($ss['started_at'])) / 60));
            $ssDur = $mins >= 60 ? floor($mins / 60) . 'h ' . ($mins % 60) . 'm' : $mins . ' min';
        }
      ?>
      <div class="stu-live-item is-<?php echo $ssStatus; ?>">
        <div class="stu-live-item-ic"><i class="fa fa-video-camera"></i></div>
        <div class="stu-live-item-body">
          <div class="stu-live-item-title"><?php echo htmlspecialchars($ss['title'] ?: 'Online Class Session'); ?></div>
          <div class="stu-live-item-meta">
            <?php if ($ssStatus === 'live'): ?>
              <span class="stu-live-pill live"><span class="stu-live-dot"></span> Live Now</span>
            <?php elseif ($ssStatus === 'scheduled'): ?>
              <span class="stu-live-pill scheduled"><i class="fa fa-clock-o"></i> Upcoming</span>
            <?php else: ?>
              <span class="stu-live-pill ended"><i class="fa fa-check"></i> Ended</span>
            <?php endif; ?>
            <?php if ($ssWhen): ?><span><i class="fa fa-calendar"></i> <?php echo date('M d, Y \a\t g:i A', strtotime($ssWhen)); ?></span><?php endif; ?>
            <?php if ($ssDur !== ''): ?><span><i class="fa fa-hourglass-half"></i> <?php echo $ssDur; ?></span><?php endif; ?>
          </div>
        </div>
        <?php if ($ssStatus === 'live'): ?>
        <a href="live_class?id=<?php echo $class_id; ?>&join=<?php echo intval($ss['id']); ?>" class="stu-live-join is-live">
          <i class="fa fa-sign-in"></i> Join Now
        </a>
        <?php endif; ?>
      </div>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php endif; ?>

  <?php elseif(($tab === 'performance' || $tab === 'grades') && !$isTeacher): ?>
  <!-- ═══════════════ PERFORMANCE / GRADES TAB (STUDENT, EMBEDDED) ═══════════════ -->
    <?php
    $stuEmbedKind = $tab === 'grades' ? 'grades' : 'performance';
    $stuEmbedSrc  = $stuEmbedKind === 'grades'
        ? cenlearn_base_url() . '/class_record?id=' . $class_id
        : cenlearn_base_url() . '/grades';
    ?>
    <div class="stu-embed-wrap" id="stuEmbedWrap">
      <div class="stu-embed-loading"><i class="fa fa-spinner fa-spin"></i> Loading <?php echo $stuEmbedKind === 'grades' ? 'grades' : 'performance'; ?>&hellip;</div>
      <iframe class="stu-embed-frame" id="stuEmbedFrame" src="<?php echo htmlspecialchars($stuEmbedSrc); ?>" data-kind="<?php echo $stuEmbedKind; ?>" title="<?php echo $stuEmbedKind === 'grades' ? 'Class Grades' : 'Performance & Analytics'; ?>" scrolling="no"></iframe>
    </div>
  <?php elseif($tab === 'performance' && $isTeacher): ?>
  <!-- ═══════════════ PERFORMANCE TAB (FULL ANALYTICS) ═══════════════ -->

    <!-- Compact Hero -->
    <div class="an-hero">
      <div class="an-hero-text">
        <h2>Academic Risk &amp; Performance Forecaster</h2>
        <p>Evaluates quiz mastery, assignment submissions, live class attendance, and on-time task delivery.</p>
        <?php $mlActive = !empty($students) && !empty($students[0]['ml_active']); ?>
        <div class="an-hero-chips">
          <?php if($mlActive): ?>
          <span class="hero-chip" style="background:rgba(255,255,255,.2);"><i class="fa fa-magic"></i> AI/ML Hybrid Model Active</span>
          <?php else: ?>
          <span class="hero-chip" style="background:rgba(255,255,255,.1);"><i class="fa fa-check-circle-o"></i> Rule-Based Analytical Engine</span>
          <?php endif; ?>
          <span class="hero-chip" style="background:rgba(0,0,0,.2);"><i class="fa fa-users"></i> Class Avg Mastery: <?php echo $avgHealth; ?>%</span>
          <span class="hero-chip" style="background:rgba(0,0,0,.2);"><i class="fa fa-shield"></i> Avg Risk: <?php echo $avgRisk; ?>/100</span>
        </div>
      </div>
      <div class="an-hero-icon"><i class="fa fa-line-chart"></i></div>
    </div>

    <!-- Summary Cards -->
    <div class="summary-grid">
      <div class="sum-card">
        <div class="sc-num" style="color:#0f172a;"><?php echo $total; ?></div>
        <div class="sc-lbl">Total Students</div>
        <div class="sc-bar" style="background:#cbd5e1;"></div>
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
          <h4><i class="fa fa-users" style="color:#10b981;"></i> Student Performance &amp; Risk Roster</h4>
          <span style="font-size:11.5px;color:#64748b;">Class Avg Mastery: <strong style="color:#10b981;"><?php echo $avgHealth;?>%</strong> &bull; Avg Risk: <strong style="color:#0f172a;"><?php echo $avgRisk;?>/100</strong></span>
        </div>

        <!-- Toolbar: Search + Risk filter pills -->
        <div class="table-toolbar">
          <div class="tb-search">
            <i class="fa fa-search"></i>
            <input type="text" id="stuSearch" placeholder="Search student name or ID..." onkeyup="filterStudents()">
          </div>
          <div class="risk-filter-pills">
            <button class="rf-pill active" onclick="setRiskFilter('all', this)">All (<?php echo $total; ?>)</button>
            <button class="rf-pill" onclick="setRiskFilter('on_track', this)">On Track (<?php echo $onTrack; ?>)</button>
            <button class="rf-pill" onclick="setRiskFilter('attention', this)">Attention (<?php echo $attention; ?>)</button>
            <button class="rf-pill" onclick="setRiskFilter('at_risk', this)">At Risk (<?php echo $atRisk; ?>)</button>
            <button class="rf-pill" onclick="setRiskFilter('high_risk', this)">High Risk (<?php echo $highRisk; ?>)</button>
          </div>
        </div>

        <?php if(empty($students)): ?>
        <div class="an-empty">
          <i class="fa fa-users"></i>
          <p>No students enrolled in this class yet.</p>
        </div>
        <?php else: ?>
        <div class="table-responsive-wrap">
          <table class="stu-table" id="stuTable">
            <thead>
              <tr>
                <th>Student</th>
                <th>Status</th>
                <th style="min-width:130px;">Academic Mastery</th>
                <th style="min-width:110px;">Risk Score</th>
                <th>Prediction</th>
                <th style="text-align:right;">Details</th>
              </tr>
            </thead>
            <tbody>
            <?php foreach($students as $idx => $s): 
              $health = $s['academic_health'] ?? max(0, min(100, 100 - $s['score']));
              $healthClr = $health >= 75 ? '#10b981' : ($health >= 50 ? '#f59e0b' : '#ef4444');
            ?>
            <tr class="stu-row" data-name="<?php echo htmlspecialchars(strtolower(($s['first_name']??'').' '.($s['last_name']??'').' '.($s['last_name']??'').', '.($s['first_name']??''))); ?>" data-code="<?php echo htmlspecialchars(strtolower($s['user_code'])); ?>" data-level="<?php echo $s['level']; ?>">
              <td>
                <div class="stu-info">
                  <div class="stu-av"><?php echo strtoupper(substr($s['first_name']?:$s['last_name'],0,1).substr($s['last_name']?:$s['first_name'],0,1)); ?></div>
                  <div>
                    <?php 
                      $stName = trim(($s['last_name'] ?? '') . (!empty($s['last_name']) && !empty($s['first_name']) ? ', ' : '') . ($s['first_name'] ?? ''));
                      if ($stName === '') $stName = 'Student ' . ($idx + 1);
                    ?>
                    <div class="stu-name"><?php echo htmlspecialchars($stName); ?></div>
                  </div>
                </div>
              </td>
              <td>
                <span class="risk-badge" style="background:<?php echo $s['bg'];?>;color:<?php echo $s['textColor'];?>;">
                  <i class="fa fa-circle" style="font-size:6px;"></i> <?php echo $s['label'];?>
                </span>
              </td>
              <td>
                <div class="score-wrap">
                  <div class="score-bar-bg">
                    <div class="score-bar-fill" style="width:<?php echo $health;?>%;background:<?php echo $healthClr;?>;"></div>
                  </div>
                  <div class="score-num" style="color:<?php echo $healthClr;?>;"><?php echo $health;?>%</div>
                </div>
              </td>
              <td>
                <div class="score-wrap">
                  <div class="score-bar-bg">
                    <div class="score-bar-fill" style="width:<?php echo $s['score'];?>%;background:<?php echo $s['color'];?>;"></div>
                  </div>
                  <div class="score-num" style="color:<?php echo $s['color'];?>;"><?php echo $s['score'];?>/100</div>
                </div>
              </td>
              <td>
                <?php if(!empty($s['ml_active'])): ?>
                <span title="AI Confidence: <?php echo round(($s['ml_confidence']??0.85)*100);?>%"
                      style="display:inline-flex;align-items:center;gap:4px;padding:2px 7px;border-radius:99px;font-size:10.5px;font-weight:700;background:#eff6ff;color:#1d4ed8;border:1px solid #bfdbfe;">
                  <i class="fa fa-magic" style="font-size:8.5px;"></i>
                  <?php echo htmlspecialchars($s['ml_label'] ?? 'AI Forecast');?>
                  <span style="opacity:.65;font-weight:500;"><?php echo round(($s['ml_confidence']??0.85)*100);?>%</span>
                </span>
                <?php else: ?>
                <span style="font-size:10.5px;color:#94a3b8;" title="Rule-based calculation">
                  <i class="fa fa-check-circle-o"></i> Rule-based
                </span>
                <?php endif; ?>
              </td>
              <td style="text-align:right;">
                <button class="detail-btn" onclick="toggleBreakdown(<?php echo $idx;?>)" title="View assessment breakdown">
                  <span>Breakdown</span>
                  <i class="fa fa-chevron-down" id="chevron-<?php echo $idx;?>"></i>
                </button>
              </td>
            </tr>
            <tr id="bd-<?php echo $idx;?>" class="bd-row-container" style="display:none;">
              <td colspan="6" style="padding:0;background:#f8fafc;">
                <div class="breakdown-panel">
                  <div class="bd-grid">
                    <?php foreach($s['breakdown'] as $key => $bd):
                      $bdStatusClr = $bd['status']==='good'?'#10b981':($bd['status']==='warn'?'#f59e0b':($bd['status']==='bad'?'#ef4444':'#64748b'));
                      $barFillPct  = isset($bd['pct']) ? $bd['pct'] : ($bd['max'] > 0 ? (100 - round($bd['penalty']/$bd['max']*100)) : 100);
                      $ic = $key==='quiz'?'fa-question-circle':($key==='assignment_grade'?'fa-tasks':($key==='missed'?'fa-exclamation-triangle':($key==='attendance'?'fa-video-camera':'fa-clock-o')));
                    ?>
                    <div class="bd-card">
                      <div class="bd-card-hdr">
                        <span><i class="fa <?php echo $ic; ?>" style="color:<?php echo $bdStatusClr; ?>;margin-right:4px;"></i> <?php echo $bd['label'];?></span>
                        <span style="color:<?php echo $bdStatusClr;?>;font-weight:800;"><?php echo htmlspecialchars($bd['value']);?></span>
                      </div>
                      <div class="bd-card-bar">
                        <div style="height:100%;width:<?php echo $barFillPct;?>%;background:<?php echo $bdStatusClr;?>;border-radius:99px;"></div>
                      </div>
                      <div class="bd-card-desc">
                        <?php echo htmlspecialchars($bd['detail'] ?? ''); ?>
                        <div style="margin-top:2px;font-weight:600;color:<?php echo $bd['penalty']>0?'#dc2626':'#166534'; ?>;">
                          <?php echo $bd['penalty']>0 ? "+{$bd['penalty']} pts risk deduction" : "0 penalty points"; ?>
                        </div>
                      </div>
                    </div>
                    <?php endforeach; ?>
                  </div>

                  <div class="bd-rec-box">
                    <i class="fa fa-lightbulb-o" style="color:#2563eb;font-size:14px;margin-top:1px;"></i>
                    <div>
                      <strong>Recommended Action:</strong> <?php echo htmlspecialchars($s['recommendation'] ?? 'Keep up the good academic performance!'); ?>
                    </div>
                  </div>
                </div>
              </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <div id="noMatchMsg" style="display:none;padding:30px 16px;text-align:center;color:#94a3b8;font-size:12px;">
          <i class="fa fa-search" style="font-size:20px;display:block;margin-bottom:6px;opacity:.4;"></i>
          No students match the current filter or search criteria.
        </div>
        <?php endif; ?>
      </div>

      <!-- Right column: chart + legend -->
      <div style="display:flex;flex-direction:column;gap:14px;">
        <!-- Donut Chart -->
        <div class="an-card">
          <div class="an-card-hdr"><h4><i class="fa fa-pie-chart" style="color:#8b5cf6;"></i> Risk Distribution</h4></div>
          <div class="chart-wrap">
            <?php if($total > 0): ?>
            <div style="position:relative;max-width:200px;margin:0 auto;">
              <canvas id="riskChart" height="150"></canvas>
            </div>
            <?php else: ?>
            <div class="an-empty"><i class="fa fa-pie-chart"></i><p>No student data yet.</p></div>
            <?php endif; ?>
          </div>
        </div>

        <!-- Compact Scoring guide -->
        <div class="an-card">
          <div class="an-card-hdr"><h4><i class="fa fa-info-circle" style="color:#1792bb;"></i> Evaluation Weights</h4></div>
          <div style="padding:12px 14px;">
            <?php
            $factors = [
              ['Quiz Performance','30 pts','Penalty applied if quiz avg < 60%'],
              ['Assignment Grades','25 pts','Penalty applied if assignment avg < 60%'],
              ['Missed Deadlines','20 pts','5 pts penalty per past-due task unsubmitted'],
              ['Virtual Attendance','15 pts','Penalty applied if attendance < 50%'],
              ['Late Submissions','10 pts','Penalty applied if > 50% submissions late'],
            ];
            foreach($factors as $f): ?>
            <div class="guide-row">
              <div class="guide-icon"><i class="fa fa-check"></i></div>
              <div>
                <div class="guide-title"><?php echo $f[0];?> <span class="guide-pts"><?php echo $f[1];?></span></div>
                <div class="guide-desc"><?php echo $f[2];?></div>
              </div>
            </div>
            <?php endforeach; ?>
            <div style="border-top:1px solid #f1f5f9;padding-top:10px;margin-top:8px;">
              <div style="font-size:10px;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:.4px;margin-bottom:6px;">Risk Tiers</div>
              <div style="display:grid;grid-template-columns:1fr 1fr;gap:5px;">
                <div style="display:flex;align-items:center;gap:5px;font-size:10.5px;">
                  <span style="width:8px;height:8px;border-radius:50%;background:#10b981;"></span>
                  <span><strong>0–30:</strong> On Track</span>
                </div>
                <div style="display:flex;align-items:center;gap:5px;font-size:10.5px;">
                  <span style="width:8px;height:8px;border-radius:50%;background:#f59e0b;"></span>
                  <span><strong>31–55:</strong> Attention</span>
                </div>
                <div style="display:flex;align-items:center;gap:5px;font-size:10.5px;">
                  <span style="width:8px;height:8px;border-radius:50%;background:#f97316;"></span>
                  <span><strong>56–75:</strong> At Risk</span>
                </div>
                <div style="display:flex;align-items:center;gap:5px;font-size:10.5px;">
                  <span style="width:8px;height:8px;border-radius:50%;background:#ef4444;"></span>
                  <span><strong>76–100:</strong> High Risk</span>
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>

    <!-- Topic Performance Analytics Section -->
    <div class="topic-section-hdr">
      <div>
        <h3><i class="fa fa-lightbulb-o" style="color:#7c3aed;"></i> Topic Performance Analytics</h3>
        <span style="font-size:11.5px;color:#64748b;">Class-wide difficulty &amp; individual student weaknesses</span>
      </div>
    </div>

    <div class="topic-grid">
      <div class="an-card">
        <div class="an-card-hdr">
          <h4><i class="fa fa-fire" style="color:#ef4444;"></i> Hardest Topics (Class-wide)</h4>
          <span style="font-size:11px;color:#94a3b8;font-weight:500;">Aggregated topic mastery across all quizzes</span>
        </div>
        <div id="classTopicsArea">
          <div style="text-align:center;padding:24px;color:#94a3b8;"><i class="fa fa-spinner fa-spin fa-2x"></i></div>
        </div>
      </div>
      <div class="an-card">
        <div class="an-card-hdr">
          <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
            <h4><i class="fa fa-user-circle" style="color:#3b82f6;"></i> Student Weak Topics &amp; Recommendations</h4>
            <span id="recCountBadge" style="display:none;background:#eff6ff;color:#1d4ed8;font-size:10px;font-weight:700;padding:2px 7px;border-radius:99px;border:1px solid #bfdbfe;"></span>
          </div>
          <div style="display:flex;align-items:center;gap:10px;">
            <span class="tbl-scroll-hint" style="display:none;font-size:10.5px;color:#94a3b8;font-weight:500;"><i class="fa fa-arrows-h"></i> Scroll sideways to view decisions</span>
          </div>
        </div>
        <div id="studentTopicsArea">
          <div style="text-align:center;padding:24px;color:#94a3b8;"><i class="fa fa-spinner fa-spin fa-2x"></i></div>
        </div>
      </div>
    </div>
  <?php endif; ?>
  </div><!-- /.cv-content -->
  <?php if(!$isTeacher): ?>
  <footer class="stu-footer">&copy; <?php echo date('Y'); ?> CenLearn LMS. All rights reserved.</footer>
  <?php else: ?>
  <footer class="cl-footer">CenLearn</footer>
  <?php endif; ?>
</div><!-- /.cl-main -->

<?php if($isTeacher): ?>
<!-- ═══════════ UPLOAD MODULE MODAL ═══════════ -->
<div class="cv-modal-overlay" id="uplModal">
  <div class="cv-modal" style="max-width:500px;">
    <div class="cv-modal-head" style="background:linear-gradient(135deg,<?php echo $accent;?>,<?php echo $accentDk;?>);">
      <h4><i class="fa fa-upload"></i> Upload Learning Material / PPT</h4>
      <button class="cv-modal-x" onclick="closeModal('uplModal')">&times;</button>
    </div>
    <div class="cv-modal-body">

      <!-- Target Folder -->
      <?php if(!empty($classFolders)): ?>
      <div class="cv-field">
        <label><i class="fa fa-folder-open" style="color:<?php echo $accent;?>;"></i> Target Folder</label>
        <select id="uplFolderId" class="cv-fc">
          <option value="0">&#128193; Root / General (No Folder)</option>
          <?php foreach($classFolders as $fOpt): ?>
            <option value="<?php echo $fOpt['id']; ?>" <?php echo ($current_folder_id === intval($fOpt['id'])) ? 'selected' : ''; ?>>
              &#128193; <?php echo htmlspecialchars($fOpt['name']); ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <?php else: ?>
      <input type="hidden" id="uplFolderId" value="<?php echo $current_folder_id; ?>">
      <?php endif; ?>

      <div class="cv-field" style="margin-bottom:0;">
        <label>File <span class="req">*</span></label>
        <div class="upl-drop" id="uplDrop" onclick="document.getElementById('fileInput').click()" style="border:2px dashed #d1d5db;border-radius:12px;padding:28px 20px;text-align:center;cursor:pointer;background:#f9fafb;transition:border-color .2s,background .2s;">
          <div style="width:48px;height:48px;border-radius:12px;margin:0 auto 10px;background:rgba(<?php echo $accentRgb;?>,.1);display:flex;align-items:center;justify-content:center;"><i class="fa fa-cloud-upload" style="font-size:20px;color:<?php echo $accent;?>;"></i></div>
          <p style="font-size:13px;font-weight:600;color:#374151;margin:0 0 3px;">Drop file or <strong style="color:<?php echo $accent;?>;">click to browse</strong></p>
          <p style="font-size:11px;color:#94a3b8;margin:0;">PowerPoint (.ppt, .pptx), Word, PDF, Excel, ZIP &bull; Max 50MB</p>
          <div id="uplChosen" style="display:none;margin-top:10px;padding:7px 12px;border-radius:8px;background:rgba(<?php echo $accentRgb;?>,.08);border:1px solid rgba(<?php echo $accentRgb;?>,.2);font-size:12px;font-weight:600;color:<?php echo $accentDk;?>;"><i class="fa fa-check-circle"></i> <span id="uplChosenName"></span></div>
        </div>
        <input type="file" id="fileInput" style="display:none" accept=".pdf,.doc,.docx,.ppt,.pptx,.xls,.xlsx,.txt,.zip,.png,.jpg,.jpeg">
      </div>
      <div id="uplProg" style="display:none;margin-top:14px;"><div style="display:flex;justify-content:space-between;font-size:11px;color:#64748b;margin-bottom:5px;"><span><i class="fa fa-spinner fa-spin"></i> Uploading...</span><span id="uplPct">0%</span></div><div style="background:#e2e8f0;border-radius:99px;height:5px;overflow:hidden;"><div id="uplFill" style="height:100%;border-radius:99px;width:0%;background:linear-gradient(90deg,<?php echo $accent;?>,<?php echo $accentDk;?>);transition:width .2s;"></div></div></div>
      <div id="uplAlert" style="display:none;margin-top:12px;"></div>
    </div>
    <div class="cv-modal-foot">
      <button class="btn-modal-cancel" onclick="closeModal('uplModal')">Cancel</button>
      <button class="btn-modal-ok" id="btnUpload"><i class="fa fa-upload"></i> Upload</button>
    </div>
  </div>
</div>

<!-- ═══════════ CREATE FOLDER MODAL ═══════════ -->
<div class="cv-modal-overlay" id="createFolderModal">
  <div class="cv-modal" style="max-width:500px;">
    <div class="cv-modal-head" style="background:linear-gradient(135deg,#059669,#047857);">
      <h4><i class="fa fa-folder"></i> Create Material Folder</h4>
      <button class="cv-modal-x" onclick="closeModal('createFolderModal')">&times;</button>
    </div>
    <div class="cv-modal-body">
      <div class="cv-field">
        <label>Folder Name <span class="req">*</span></label>
        <input type="text" id="fName" class="cv-fc" placeholder="e.g. Student Presentations">
      </div>
      <input type="hidden" id="fAllowView" value="1">
      <div id="createFolderAlert" style="display:none;margin-top:12px;"></div>
    </div>
    <div class="cv-modal-foot">
      <button class="btn-modal-cancel" onclick="closeModal('createFolderModal')">Cancel</button>
      <button class="btn-modal-ok" id="btnSaveFolder" style="background:linear-gradient(135deg,#059669,#047857);"><i class="fa fa-save"></i> Create Folder</button>
    </div>
  </div>
</div>

<!-- ═══════════ EDIT FOLDER MODAL ═══════════ -->
<div class="cv-modal-overlay" id="editFolderModal">
  <div class="cv-modal" style="max-width:500px;">
    <div class="cv-modal-head" style="background:linear-gradient(135deg,#3b82f6,#1d4ed8);">
      <h4><i class="fa fa-pencil"></i> Edit Material Folder</h4>
      <button class="cv-modal-x" onclick="closeModal('editFolderModal')">&times;</button>
    </div>
    <div class="cv-modal-body">
      <input type="hidden" id="editFolderId">
      <div class="cv-field">
        <label>Folder Name <span class="req">*</span></label>
        <input type="text" id="editFName" class="cv-fc">
      </div>
      <div class="cv-field" style="background:#f8fafc;padding:12px 14px;border-radius:10px;border:1px solid #e2e8f0;margin-bottom:0;">
        <label style="display:flex;align-items:flex-start;gap:10px;cursor:pointer;margin:0;">
          <input type="checkbox" id="editFAllowView" style="width:18px;height:18px;margin-top:2px;accent-color:#10b981;cursor:pointer;">
          <div>
            <strong style="font-size:13px;color:#0f172a;display:block;"><i class="fa fa-eye" style="color:#10b981;"></i> Send to Students &amp; Allow to View</strong>
            <span style="font-size:11.5px;color:#64748b;font-weight:400;display:block;margin-top:2px;">Allow students to view and open presentations in this folder.</span>
          </div>
        </label>
      </div>
      <div id="editFolderAlert" style="display:none;margin-top:12px;"></div>
    </div>
    <div class="cv-modal-foot">
      <button class="btn-modal-cancel" onclick="closeModal('editFolderModal')">Cancel</button>
      <button class="btn-modal-ok" id="btnUpdateFolder" style="background:linear-gradient(135deg,#3b82f6,#1d4ed8);"><i class="fa fa-save"></i> Save Changes</button>
    </div>
  </div>
</div>
<?php endif; ?>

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
      <div class="cl-grid-2" style="display:grid;grid-template-columns:1fr 1fr;gap:14px;">
        <div class="cv-field"><label>Points</label><input type="number" id="aPoints" class="cv-fc" value="100" min="1"></div>
        <div class="cv-field"><label>Due Date</label><input type="datetime-local" id="aDueDate" class="cv-fc"></div>
        <div class="cv-field" style="display:none;">
          <label style="display:flex;align-items:center;gap:5px;">
            <i class="fa fa-book" style="color:#f59e0b;font-size:11px;"></i>
            Class Record Term
          </label>
          <select id="aTerm" class="cv-fc" style="cursor:pointer;">
            <option value="midterm" <?php echo $activeSyncTerm === 'midterm' ? 'selected' : ''; ?>>&#128337; Midterm</option>
            <option value="final" <?php echo $activeSyncTerm === 'final' ? 'selected' : ''; ?>>&#128338; Final</option>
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

<?php if($isTeacher): ?>
<!-- ═══════════ CREATE QUIZ MODAL ═══════════ -->
<div class="cv-modal-overlay" id="quizModal">
  <div class="cv-modal" style="max-width:720px;">
    <div class="cv-modal-head" style="background:linear-gradient(135deg,#8b5cf6,#6d28d9);">
      <h4><i class="fa fa-question-circle"></i> Create Quiz</h4>
      <button class="cv-modal-x" onclick="closeModal('quizModal')">&times;</button>
    </div>
    <div class="cv-modal-body">
      <div class="cv-field"><label>Title <span class="req">*</span></label><input type="text" id="qTitle" class="cv-fc" placeholder="e.g. Chapter 1 Quiz"></div>
      <div class="cl-grid-2" style="display:grid;grid-template-columns:1fr 1fr;gap:14px;">
        <div class="cv-field"><label>Time Limit (min)</label><input type="number" id="qTimeLimit" class="cv-fc" min="0" placeholder="0"></div>
        <div class="cv-field"><label>Due Date</label><input type="datetime-local" id="qDueDate" class="cv-fc"></div>
        <div class="cv-field" style="display:none;">
          <label>Class Record Term</label>
          <select id="qTerm" class="cv-fc">
            <option value="midterm" <?php echo $activeSyncTerm === 'midterm' ? 'selected' : ''; ?>>Midterm</option>
            <option value="final" <?php echo $activeSyncTerm === 'final' ? 'selected' : ''; ?>>Final</option>
            <option value="none">Practice</option>
          </select>
        </div>
      </div>
      <div style="display:flex;flex-wrap:wrap;gap:14px;margin:0 0 12px;">
        <label style="display:inline-flex;align-items:center;gap:6px;font-size:12px;font-weight:600;color:#334155;margin:0;">
          <input type="checkbox" id="qShuffleQ" checked> Shuffle questions
        </label>
        <label style="display:inline-flex;align-items:center;gap:6px;font-size:12px;font-weight:600;color:#334155;margin:0;">
          <input type="checkbox" id="qShuffleA" checked> Shuffle choices
        </label>
      </div>
      <div class="cv-field">
        <label>Paste questions <span class="req">*</span></label>
        <div id="quizEditorContainer" style="display:flex;border:1px solid #e2e8f0;border-radius:10px;overflow:hidden;background:#fff;">
          <div id="lineNumbers" style="padding:10px 8px;background:#f8fafc;color:#94a3b8;font-size:11px;line-height:1.6;text-align:right;min-width:36px;"></div>
          <textarea id="qImportText" class="cv-fc" style="border:none;min-height:180px;font-family:Consolas,monospace;font-size:12px;" placeholder="1. Which organ pumps blood throughout the human body?&#10;A. Brain&#10;B. Lungs&#10;C. Heart&#10;Answer: C. Heart&#10;Points: 2" oninput="updateTextareaCounts()"></textarea>
        </div>
        <div style="display:flex;justify-content:space-between;font-size:11px;color:#94a3b8;margin-top:4px;">
          <span id="linesLabel">Lines: 1</span>
          <span id="charsLabel">Characters: 0</span>
        </div>
      </div>
      <div id="importAlert" style="display:none;"></div>
      <div id="quizAlert" style="display:none;"></div>
    </div>
    <div class="cv-modal-foot">
      <button class="btn-modal-cancel" onclick="closeModal('quizModal')">Cancel</button>
      <button class="btn-modal-ok" id="btnCreateQuiz" style="background:linear-gradient(135deg,#8b5cf6,#6d28d9);box-shadow:0 3px 10px rgba(139,92,246,.3);"><i class="fa fa-save"></i> Create Quiz</button>
    </div>
  </div>
</div>
<?php endif; ?>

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
    </div>
  </div>
</div>
<?php endif; ?>

<!-- ═══════════ SUBMISSIONS MODAL ═══════════ -->
<style>
/* Submissions Modal Fullscreen Mode */
#subsModal.is-fullscreen {
  padding: 0 !important;
  align-items: stretch !important;
  justify-content: stretch !important;
}
#subsModal.is-fullscreen #subsModalDialog {
  max-width: 100vw !important;
  width: 100vw !important;
  height: 100vh !important;
  max-height: 100vh !important;
  border-radius: 0 !important;
  margin: 0 !important;
  display: flex !important;
  flex-direction: column !important;
}
#subsModal.is-fullscreen #subsModalBody {
  flex: 1 1 auto !important;
  max-height: none !important;
  overflow-y: auto !important;
}
#subsModal.is-fullscreen .sub-table {
  width: 100% !important;
}
</style>
<div class="cv-modal-overlay" id="subsModal">
  <div class="cv-modal" id="subsModalDialog" style="max-width:750px;transition:all 0.2s ease;">
    <div class="cv-modal-head" style="background:linear-gradient(135deg,#f59e0b,#d97706);display:flex;align-items:center;justify-content:space-between;">
      <h4 id="subsModalTitle" style="margin:0;font-weight:700;display:flex;align-items:center;gap:8px;"><i class="fa fa-list"></i> Submissions</h4>
      <div style="display:flex;align-items:center;gap:8px;">
        <button type="button" class="btn btn-xs" onclick="toggleSubsModalFullscreen()" id="btnSubsModalFs" title="Toggle Fullscreen" style="background:rgba(255,255,255,0.2);border:1px solid rgba(255,255,255,0.4);color:#fff;border-radius:6px;padding:4px 10px;font-size:12px;font-weight:700;cursor:pointer;display:inline-flex;align-items:center;gap:5px;">
          <i class="fa fa-expand" id="subsModalFsIcon"></i> <span id="subsModalFsText">Fullscreen</span>
        </button>
        <button class="cv-modal-x" onclick="closeModal('subsModal')">&times;</button>
      </div>
    </div>
    <div class="cv-modal-body" id="subsModalBody"><div style="text-align:center;padding:32px;color:#94a3b8;"><i class="fa fa-spinner fa-spin fa-2x"></i></div></div>
    <div class="cv-modal-foot"><button class="btn-modal-cancel" onclick="closeModal('subsModal')">Close</button></div>
  </div>
</div>

<!-- ═══════════ FULL-SCREEN SUBMISSION PREVIEW MODAL ═══════════ -->
<style>
#submissionPreviewModal {
  position: fixed !important;
  inset: 0 !important;
  width: 100vw !important;
  height: 100vh !important;
  margin: 0 !important;
  padding: 0 !important;
  background: #090d16 !important;
  z-index: 999999 !important;
  display: none;
  align-items: stretch !important;
  justify-content: stretch !important;
}
#submissionPreviewModal.open {
  display: flex !important;
}
#submissionPreviewModal #submissionPreviewDialog {
  position: absolute !important;
  top: 0 !important;
  left: 0 !important;
  width: 100vw !important;
  max-width: 100vw !important;
  height: 100vh !important;
  max-height: 100vh !important;
  margin: 0 !important;
  padding: 0 !important;
  border-radius: 0 !important;
  border: none !important;
  background: #090d16 !important;
  display: flex !important;
  flex-direction: column !important;
}
</style>
<div class="cv-modal-overlay" id="submissionPreviewModal">
  <div class="cv-modal" id="submissionPreviewDialog">
    <div style="flex:1; width:100%; height:100%; padding:0; margin:0; overflow:hidden; position:relative; background:#090d16;">
      <iframe id="spModalIframe" src="about:blank" style="width:100%; height:100%; border:none; display:block;" title="Submission Document Viewer"></iframe>
    </div>
  </div>
</div>

<!-- ═══════════ QUIZ RESULTS / SUBMISSIONS MODAL ═══════════ -->
<div class="cv-modal-overlay" id="quizResModal">
  <div class="cv-modal" style="max-width:92%;width:1050px;border-radius:16px;overflow:hidden;box-shadow:0 20px 40px rgba(0,0,0,0.18);">
    <div class="cv-modal-head" style="background:linear-gradient(135deg,#0f2d4a,#1e3a5f);color:#fff;padding:16px 22px;display:flex;align-items:center;justify-content:space-between;">
      <h4 id="quizResTitle" style="font-weight:700;display:flex;align-items:center;gap:8px;margin:0;font-size:15px;color:#fff;">
        <i class="fa fa-eye" style="color:#60a5fa;"></i> Submissions
      </h4>
      <button class="cv-modal-x" onclick="closeModal('quizResModal')" style="color:#fff;opacity:.9;background:none;border:none;font-size:22px;cursor:pointer;">&times;</button>
    </div>
    <div class="cv-modal-body" id="quizResBody" style="padding:22px;background:#fff;max-height:calc(85vh - 120px);overflow-y:auto;">
      <div style="text-align:center;padding:32px;color:#94a3b8;"><i class="fa fa-spinner fa-spin fa-2x"></i></div>
    </div>
    <div class="cv-modal-foot" style="background:#f8fafc;border-top:1px solid #e2e8f0;padding:12px 20px;display:flex;justify-content:flex-end;">
      <button class="btn btn-default" onclick="closeModal('quizResModal')" style="border-radius:8px;font-weight:600;padding:6px 16px;background:#fff;border:1px solid #d1d5db;cursor:pointer;">Close</button>
    </div>
  </div>
</div>

<!-- ═══════════ STUDENT ANSWERS REVIEW MODAL ═══════════ -->
<div class="cv-modal-overlay" id="answersModal" style="padding:16px;z-index:99998;">
  <div class="cv-modal" id="answersModalDialog" style="max-width:920px;width:95%;max-height:90vh;border-radius:16px;overflow:hidden;box-shadow:0 25px 50px -12px rgba(0,0,0,0.25);display:flex;flex-direction:column;background:#fff;margin:auto;" onclick="event.stopPropagation();">
    <div class="cv-modal-head" style="background:linear-gradient(135deg,#4f46e5,#4338ca);color:#fff;padding:14px 20px;display:flex;align-items:center;justify-content:space-between;flex-shrink:0;">
      <h4 id="answersModalTitle" style="font-weight:700;display:flex;align-items:center;gap:8px;margin:0;font-size:15px;color:#fff;">
        <i class="fa fa-list-alt" style="color:#a5b4fc;"></i> Student Quiz Answers Review
      </h4>
      <button class="cv-modal-x" onclick="closeModal('answersModal')" style="color:#fff;opacity:.9;background:none;border:none;font-size:22px;cursor:pointer;line-height:1;padding:0 4px;" title="Close">&times;</button>
    </div>
    <div class="cv-modal-body" id="answersModalBody" style="padding:18px 20px;background:#f8fafc;flex:1;min-height:0;overflow-y:auto;">
      <div style="text-align:center;padding:32px;color:#94a3b8;"><i class="fa fa-spinner fa-spin fa-2x"></i></div>
    </div>
    <div class="cv-modal-foot" style="background:#fff;border-top:1px solid #e2e8f0;padding:12px 20px;display:flex;justify-content:space-between;align-items:center;flex-shrink:0;">
      <button class="btn btn-default" onclick="closeModal('answersModal'); if(typeof _currentQuizId !== 'undefined' && _currentQuizId){ viewQuizResults(_currentQuizId); } else { openModal('quizResModal'); }" style="border-radius:8px;font-weight:600;padding:7px 16px;background:#fff;border:1px solid #d1d5db;cursor:pointer;"><i class="fa fa-arrow-left"></i> Back to Submissions</button>
      <button class="btn btn-default" onclick="closeModal('answersModal')" style="border-radius:8px;font-weight:600;padding:7px 18px;background:#fff;border:1px solid #d1d5db;cursor:pointer;">Close</button>
    </div>
  </div>
</div>

<?php if(!$isTeacher): ?>
<!-- ═══════════ SUBMIT / CHANGE ASSIGNMENT MODAL ═══════════ -->
<div class="cv-modal-overlay" id="submitAssignModal">
  <div class="cv-modal" style="max-width:520px;">
    <div class="cv-modal-head" style="background:linear-gradient(135deg,#f59e0b,#d97706);">
      <h4 id="submitAssignTitle"><i class="fa fa-upload"></i> Submit Assignment</h4>
      <button class="cv-modal-x" onclick="closeModal('submitAssignModal')">&times;</button>
    </div>
    <div class="cv-modal-body">
      <input type="hidden" id="submitAssignId">

      <!-- Change Notice (shown when modifying an existing submission before due date) -->
      <div id="submitChangeNotice" style="display:none;background:#eff6ff;border:1px solid #bfdbfe;color:#1e40af;padding:10px 14px;border-radius:10px;font-size:12.5px;margin-bottom:14px;line-height:1.45;">
        <i class="fa fa-info-circle" style="color:#2563eb;margin-right:4px;"></i>
        <strong>Due date has not passed yet.</strong> You can update your submission notes or upload a new file below.
      </div>

      <!-- Current Attached File (shown when modifying) -->
      <div id="currentAttachedFileBox" style="display:none;margin-bottom:14px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:10px 14px;">
        <div style="font-size:11px;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:0.5px;margin-bottom:6px;">Current Attached File:</div>
        <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;">
          <div style="display:flex;align-items:center;gap:8px;min-width:0;">
            <i class="fa fa-file-text-o" style="color:#f59e0b;font-size:16px;"></i>
            <span id="currentAttachedFileName" style="font-size:12.5px;font-weight:600;color:#0f172a;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;"></span>
          </div>
          <span style="font-size:11px;color:#64748b;white-space:nowrap;" id="currentAttachedFileSize"></span>
        </div>
        <div style="font-size:11px;color:#94a3b8;margin-top:4px;">Attach a new file below if you wish to replace it, or leave as is to keep current file.</div>
      </div>

      <div class="cv-field">
        <label>Remarks / Notes</label>
        <textarea id="submitRemarks" class="cv-fc" placeholder="Optional notes for your teacher..." rows="3"></textarea>
      </div>

      <div class="cv-field" style="margin-bottom:0;">
        <label id="lblAttachFile">Attach File (optional)</label>
        <div onclick="document.getElementById('submitFile').click()" style="border:2px dashed #d1d5db;border-radius:12px;padding:20px 20px;text-align:center;cursor:pointer;background:#f9fafb;transition:all .15s ease;">
          <i class="fa fa-paperclip" style="font-size:20px;color:#94a3b8;display:block;margin-bottom:8px;"></i>
          <p style="font-size:13px;color:#64748b;margin:0;" id="attachFilePrompt">Click to attach a file</p>
          <div id="submitFileChosen" style="display:none;margin-top:8px;font-size:12px;font-weight:600;color:#f59e0b;"></div>
        </div>
        <input type="file" id="submitFile" style="display:none" accept=".pdf,.doc,.docx,.ppt,.pptx,.xls,.xlsx,.txt,.zip,.png,.jpg,.jpeg">
      </div>

      <div id="submitAssignAlert" style="display:none;margin-top:12px;"></div>
    </div>
    <div class="cv-modal-foot">
      <button class="btn-modal-cancel" onclick="closeModal('submitAssignModal')">Cancel</button>
      <button class="btn-modal-ok" id="btnSubmitAssign" style="background:linear-gradient(135deg,#f59e0b,#d97706);box-shadow:0 3px 10px rgba(245,158,11,.3);">
        <i class="fa fa-upload"></i> <span id="btnSubmitAssignText">Submit</span>
      </button>
    </div>
  </div>
</div>

<!-- ═══════════ VIEW MY SUBMISSION MODAL ═══════════ -->
<div class="cv-modal-overlay" id="viewMySubmissionModal">
  <div class="cv-modal" style="max-width:540px;">
    <div class="cv-modal-head" style="background:linear-gradient(135deg,#0284c7,#0369a1);">
      <h4 id="viewMySubTitle"><i class="fa fa-file-text-o"></i> My Assignment Submission</h4>
      <button class="cv-modal-x" onclick="closeModal('viewMySubmissionModal')">&times;</button>
    </div>
    <div class="cv-modal-body" id="viewMySubBody">
      <div style="text-align:center;padding:24px 0;"><i class="fa fa-spinner fa-spin" style="font-size:24px;color:#0284c7;"></i> Loading submission...</div>
    </div>
    <div class="cv-modal-foot">
      <button class="btn-modal-cancel" onclick="closeModal('viewMySubmissionModal')">Close</button>
      <button type="button" class="btn-accent" id="btnChangeFromView" style="display:none;background:linear-gradient(135deg,#f59e0b,#d97706);color:#fff;border:none;border-radius:8px;padding:8px 16px;font-weight:700;font-size:13px;cursor:pointer;">
        <i class="fa fa-pencil"></i> Change Submission
      </button>
    </div>
  </div>
</div>
<?php endif; ?>

<!-- ═══════════ TAKE QUIZ MODAL ═══════════ -->
<div class="cv-modal-overlay" id="takeQuizModal" style="padding:0;align-items:stretch;z-index:99999;">
  <div class="cv-modal" style="max-width:100%;width:100%;height:100vh;max-height:100vh;border-radius:0;margin:0;display:flex;flex-direction:column;">
    <div class="cv-modal-head" style="background:linear-gradient(135deg,#8b5cf6,#6d28d9);flex-shrink:0;">
      <h4 id="takeQuizTitle"><i class="fa fa-question-circle"></i> Quiz</h4>
      <div style="display:flex;align-items:center;gap:10px;">
        <span id="quizTimer" style="display:none;"></span>
      </div>
    </div>
    <div id="quizViolationBar"><i class="fa fa-exclamation-triangle"></i> <span id="quizViolationMsg">Warning: suspicious activity detected</span></div>
    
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
        <p style="font-size:13.5px;color:#64748b;line-height:1.5;margin:0 0 20px;">
          Your exam responses have been securely recorded. Ready to see your score and AI Tutor Feedback?
        </p>
        <div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:14px 16px;margin-bottom:22px;text-align:left;">
          <div style="display:flex;justify-content:space-between;margin-bottom:6px;font-size:12.5px;">
            <span style="color:#64748b;">Status:</span>
            <strong style="color:#16a34a;"><i class="fa fa-check-circle"></i> Submitted &amp; Recorded</strong>
          </div>
          <div style="display:flex;justify-content:space-between;font-size:12.5px;">
            <span style="color:#64748b;">Feedback:</span>
            <span style="color:#0284c7;font-weight:700;"><i class="fa fa-lightbulb-o"></i> AI Analysis Ready</span>
          </div>
        </div>
        <div style="display:flex;flex-direction:column;gap:10px;">
          <a id="btnPostSubmitViewScore" href="quizzes" style="padding:12px 20px;border-radius:10px;border:none;background:linear-gradient(135deg,#0284c7,#0369a1);color:#fff;font-weight:700;font-size:14px;cursor:pointer;display:inline-flex;align-items:center;justify-content:center;gap:8px;text-decoration:none;box-shadow:0 4px 14px rgba(2,132,199,0.35);transition:transform .15s;">
            <i class="fa fa-lightbulb-o"></i> View My Score &amp; AI Feedback
          </a>
          <button type="button" onclick="closePostSubmitModal()" style="padding:11px 18px;border-radius:10px;border:1.5px solid #e2e8f0;background:#f8fafc;color:#475569;font-weight:600;font-size:13px;cursor:pointer;">
            <i class="fa fa-list"></i> Return to Classwork
          </button>
        </div>
      </div>
    </div>

    <div class="cv-modal-body" id="takeQuizBody" style="flex:1;overflow-y:auto;max-height:none;position:relative;">
      <!-- Dynamic Security Watermark Layer -->
      <div id="quizWatermarkLayer"></div>
      <div style="text-align:center;padding:32px;color:#94a3b8;"><i class="fa fa-spinner fa-spin fa-2x"></i></div>
    </div>
    <div class="cv-modal-foot" id="takeQuizFoot" style="display:none;flex-shrink:0;">
      <button class="btn-modal-ok" id="btnSubmitQuiz" style="background:linear-gradient(135deg,#8b5cf6,#6d28d9);box-shadow:0 3px 10px rgba(139,92,246,.3);"><i class="fa fa-check"></i> Submit Quiz</button>
    </div>
  </div>
</div>

<!-- ═══════════ MODIFY AI STUDY PLAN RECOMMENDATION MODAL ═══════════ -->
<div class="cv-modal-overlay" id="modifyStudyPlanModal" style="z-index:99999;">
  <div class="cv-modal" style="max-width:540px;">
    <div class="cv-modal-head" style="background:linear-gradient(135deg,#0284c7,#0369a1);">
      <h4 style="color:#fff;margin:0;font-size:15px;font-weight:700;display:flex;align-items:center;gap:8px;">
        <i class="fa fa-pencil-square-o"></i> Review &amp; Modify Study Recommendation
      </h4>
      <button class="cv-modal-x" onclick="closeModal('modifyStudyPlanModal')">&times;</button>
    </div>
    <div class="cv-modal-body" style="padding:20px;background:#f8fafc;">
      <!-- Hidden IDs -->
      <input type="hidden" id="msp_student_code">
      <input type="hidden" id="msp_topic">
      <input type="hidden" id="msp_pred_priority">
      <input type="hidden" id="msp_pred_learning_need">
      <input type="hidden" id="msp_pred_hours">
      <input type="hidden" id="msp_pred_days">

      <!-- Context Header Banner -->
      <div style="background:#fff;border:1px solid #e2e8f0;border-left:4px solid #0284c7;border-radius:10px;padding:12px 14px;margin-bottom:16px;">
        <div style="display:flex;justify-content:space-between;align-items:flex-start;">
          <div>
            <div style="font-size:11px;font-weight:700;color:#64748b;text-transform:uppercase;">Student Target</div>
            <div id="msp_student_name_disp" style="font-size:14px;font-weight:800;color:#0f172a;margin-top:1px;"></div>
            <div id="msp_student_code_disp" style="font-size:11px;color:#64748b;"></div>
          </div>
          <div style="text-align:right;">
            <div style="font-size:11px;font-weight:700;color:#64748b;text-transform:uppercase;">Weak Topic</div>
            <div id="msp_topic_disp" style="font-size:13px;font-weight:800;color:#0284c7;margin-top:1px;"></div>
            <div id="msp_score_disp" style="font-size:11px;font-weight:700;"></div>
          </div>
        </div>
      </div>

      <!-- AI Predictions vs Teacher Override Grid -->
      <div class="msp-grid" style="display:grid;grid-template-columns:1fr 1fr;gap:14px;margin-bottom:14px;">
        <!-- Priority Level -->
        <div class="cv-field" style="margin-bottom:0;">
          <label style="font-weight:700;font-size:12px;color:#334155;">Priority Level</label>
          <select id="msp_teacher_priority" class="cv-fc" style="border-radius:8px;font-size:13px;font-weight:600;">
            <option value="High">🔴 High Priority (Immediate Remediation)</option>
            <option value="Medium">🟡 Medium Priority (Reinforcement &amp; Practice)</option>
            <option value="Low">🟢 Low Priority (Maintenance &amp; Enrichment)</option>
          </select>
          <span style="font-size:10.5px;color:#64748b;margin-top:3px;display:block;">AI Forecast: <strong id="msp_ai_priority_badge"></strong></span>
        </div>

        <!-- Learning Need -->
        <div class="cv-field" style="margin-bottom:0;">
          <label style="font-weight:700;font-size:12px;color:#334155;">Learning Need</label>
          <select id="msp_teacher_learning_need" class="cv-fc" style="border-radius:8px;font-size:13px;font-weight:600;">
            <option value="Remediation">Remediation (Core Concept Recall)</option>
            <option value="Needs reinforcement">Needs reinforcement (Guided Application)</option>
            <option value="Needs enrichment">Needs enrichment (Advanced Mastery)</option>
          </select>
          <span style="font-size:10.5px;color:#64748b;margin-top:3px;display:block;">AI Need: <strong id="msp_ai_need_badge"></strong></span>
        </div>
      </div>

      <!-- Schedule Allocation Grid -->
      <div class="msp-grid" style="display:grid;grid-template-columns:1fr 1fr;gap:14px;margin-bottom:14px;">
        <!-- Recommended Study Hours -->
        <div class="cv-field" style="margin-bottom:0;">
          <label style="font-weight:700;font-size:12px;color:#334155;"><i class="fa fa-clock-o"></i> Recommended Hours / Day</label>
          <input type="number" id="msp_teacher_hours" class="cv-fc" min="0.5" max="6.0" step="0.5" style="border-radius:8px;font-size:13px;font-weight:700;">
          <span style="font-size:10.5px;color:#64748b;margin-top:3px;display:block;">AI Recommendation: <strong id="msp_ai_hours_disp"></strong> hrs/day</span>
        </div>

        <!-- Recommended Study Days -->
        <div class="cv-field" style="margin-bottom:0;">
          <label style="font-weight:700;font-size:12px;color:#334155;"><i class="fa fa-calendar"></i> Study Days / Week</label>
          <input type="number" id="msp_teacher_days" class="cv-fc" min="1" max="7" step="1" style="border-radius:8px;font-size:13px;font-weight:700;">
          <span style="font-size:10.5px;color:#64748b;margin-top:3px;display:block;">AI Recommendation: <strong id="msp_ai_days_disp"></strong> days/wk</span>
        </div>
      </div>

      <!-- Teacher Remarks / Instructions -->
      <div class="cv-field" style="margin-bottom:0;">
        <label style="font-weight:700;font-size:12px;color:#334155;"><i class="fa fa-commenting-o"></i> Teacher Remarks &amp; Student Guidance</label>
        <textarea id="msp_teacher_remarks" class="cv-fc" rows="3" placeholder="Add specific guidance, module focus points, or remedial instructions for this student..." style="border-radius:8px;font-size:12px;resize:vertical;"></textarea>
      </div>

      <div id="msp_alert" style="display:none;margin-top:12px;"></div>
    </div>
    <div class="cv-modal-foot" style="background:#fff;border-top:1px solid #e2e8f0;padding:12px 20px;display:flex;justify-content:space-between;align-items:center;">
      <button type="button" class="btn-modal-cancel" onclick="closeModal('modifyStudyPlanModal')">Cancel</button>
      <div style="display:flex;gap:8px;">
        <button type="button" onclick="submitTeacherStudyPlanDecision('rejected')" style="padding:8px 14px;background:#fef2f2;color:#dc2626;border:1px solid #fecaca;border-radius:8px;font-size:12px;font-weight:700;cursor:pointer;">
          <i class="fa fa-times"></i> Reject Recommendation
        </button>
        <button type="button" onclick="submitTeacherStudyPlanDecision('modified')" style="padding:8px 18px;background:linear-gradient(135deg,#0284c7,#0369a1);color:#fff;border:none;border-radius:8px;font-size:12px;font-weight:700;cursor:pointer;box-shadow:0 2px 8px rgba(2,132,199,.3);">
          <i class="fa fa-check"></i> Save Modified Plan
        </button>
      </div>
    </div>
  </div>
</div>

<!-- ═══════════ SCHEDULE ONLINE CLASS SESSION MODAL ═══════════ -->
<div class="cv-modal-overlay" id="newOnlineSessionModal" style="z-index:99999;background:rgba(0,0,0,0.72);backdrop-filter:blur(6px);">
  <div class="cv-modal" style="max-width:480px;background:#0d131f !important;border:1.5px solid #1e293b !important;border-radius:18px !important;box-shadow:0 25px 60px rgba(0,0,0,0.7), 0 0 0 1px rgba(255,255,255,0.06) !important;overflow:hidden;padding:0;color:#f8fafc;">
    <div class="cv-modal-head" style="padding:18px 24px 16px;border-bottom:1px solid rgba(255,255,255,0.06);display:flex;align-items:center;justify-content:space-between;background:transparent;">
      <h4 style="margin:0;font-size:17px;font-weight:700;color:#ffffff;display:flex;align-items:center;gap:9px;letter-spacing:-0.2px;">
        <i class="fa fa-calendar-plus-o" style="color:#10b981;font-size:17px;"></i> Schedule Online Class
      </h4>
      <button type="button" class="cv-modal-x" onclick="closeModal('newOnlineSessionModal')" style="width:30px;height:30px;border-radius:8px;background:#1e293b;border:1px solid rgba(255,255,255,0.08);color:#94a3b8;font-size:18px;display:flex;align-items:center;justify-content:center;cursor:pointer;padding:0;line-height:1;transition:all .15s;" onmouseover="this.style.background='#334155';this.style.color='#fff';" onmouseout="this.style.background='#1e293b';this.style.color='#94a3b8';">&times;</button>
    </div>
    <div class="cv-modal-body" style="padding:20px 24px;background:#0d131f;">
      <div id="newSessionAlert" style="display:none;margin-bottom:14px;padding:10px 14px;border-radius:8px;font-size:12.5px;font-weight:600;"></div>
      <input type="hidden" id="newSessTitle" value="">

      <!-- Date & Time split row -->
      <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:16px;">
        <div class="cv-field" style="margin-bottom:0;">
          <label style="display:flex;align-items:center;gap:6px;font-size:12.5px;color:#94a3b8;font-weight:600;margin-bottom:7px;">
            <i class="fa fa-calendar" style="color:#10b981;font-size:12px;"></i> Scheduled Date <span style="color:#ef4444;font-weight:bold;">*</span>
          </label>
          <input type="date" id="newSessDate" required style="width:100%;box-sizing:border-box;padding:11px 13px;background:#131c2d;border:1.5px solid #233044;border-radius:10px;font-size:13.5px;color:#f8fafc;font-family:inherit;font-weight:600;outline:none;color-scheme:dark;transition:border-color .2s;" onfocus="this.style.borderColor='#10b981';" onblur="this.style.borderColor='#233044';">
        </div>
        <div class="cv-field" style="margin-bottom:0;">
          <label style="display:flex;align-items:center;gap:6px;font-size:12.5px;color:#94a3b8;font-weight:600;margin-bottom:7px;">
            <i class="fa fa-clock-o" style="color:#10b981;font-size:12px;"></i> Scheduled Time <span style="color:#ef4444;font-weight:bold;">*</span>
          </label>
          <input type="time" id="newSessTime" required style="width:100%;box-sizing:border-box;padding:11px 13px;background:#131c2d;border:1.5px solid #233044;border-radius:10px;font-size:13.5px;color:#f8fafc;font-family:inherit;font-weight:600;outline:none;color-scheme:dark;transition:border-color .2s;" onfocus="this.style.borderColor='#10b981';" onblur="this.style.borderColor='#233044';">
        </div>
      </div>

      <!-- Attendance Percentage Criteria Card -->
      <div style="background:#101726;border:1.5px solid #1e2a3c;border-radius:12px;padding:14px 16px;margin-bottom:16px;box-sizing:border-box;">
        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:12px;">
          <label style="display:flex;align-items:center;gap:6px;margin:0;font-size:13px;color:#f1f5f9;font-weight:700;">
            <i class="fa fa-percent" style="color:#10b981;font-size:11.5px;"></i> Attendance Percentage Criteria
          </label>
          <span style="font-size:11px;color:#64748b;font-weight:500;">Based on % time in class</span>
        </div>

        <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:10px;">
          <div>
            <label style="font-size:11.5px;color:#34d399;font-weight:700;display:flex;align-items:center;gap:5px;margin-bottom:5px;">
              <span style="display:inline-block;width:7px;height:7px;border-radius:50%;background:#10b981;"></span> Present Threshold
            </label>
            <div style="position:relative;">
              <input type="number" id="newSessPresentThresh" value="70" min="1" max="100" style="width:100%;box-sizing:border-box;padding:9px 28px 9px 12px;background:#141e2e;border:1.5px solid rgba(16,185,129,0.35);border-radius:8px;font-size:14px;color:#f8fafc;font-weight:700;outline:none;font-family:inherit;" oninput="updateNewThreshPreview()">
              <span style="position:absolute;right:10px;top:50%;transform:translateY(-50%);font-size:12px;color:#94a3b8;font-weight:700;pointer-events:none;">%</span>
            </div>
            <span style="font-size:10px;color:#64748b;display:block;margin-top:4px;">Marked Present if &ge; this %</span>
          </div>

          <div>
            <label style="font-size:11.5px;color:#fbbf24;font-weight:700;display:flex;align-items:center;gap:5px;margin-bottom:5px;">
              <span style="display:inline-block;width:7px;height:7px;border-radius:50%;background:#f59e0b;"></span> Late Threshold
            </label>
            <div style="position:relative;">
              <input type="number" id="newSessLateThresh" value="30" min="0" max="99" style="width:100%;box-sizing:border-box;padding:9px 28px 9px 12px;background:#141e2e;border:1.5px solid rgba(245,158,11,0.35);border-radius:8px;font-size:14px;color:#f8fafc;font-weight:700;outline:none;font-family:inherit;" oninput="updateNewThreshPreview()">
              <span style="position:absolute;right:10px;top:50%;transform:translateY(-50%);font-size:12px;color:#94a3b8;font-weight:700;pointer-events:none;">%</span>
            </div>
            <span style="font-size:10px;color:#64748b;display:block;margin-top:4px;">Marked Late if &ge; this %</span>
          </div>
        </div>

        <div id="newThreshSummary" style="font-size:11px;color:#cbd5e1;background:#0b1019;padding:8px 12px;border-radius:8px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;border:1px dashed #243042;">
          <span><strong style="color:#34d399;">● Present:</strong> &ge; <span id="lblNewPresentThresh">70</span>%</span>
          <span><strong style="color:#fbbf24;">● Late:</strong> <span id="lblNewLateThresh">30</span>% &ndash; <span id="lblNewLateMaxThresh">69</span>%</span>
          <span><strong style="color:#f87171;">● Absent:</strong> &lt; <span id="lblNewAbsentThresh">30</span>%</span>
        </div>
      </div>

      <!-- Class Record Term -->
      <div class="cv-field" style="display:none;margin-bottom:0;">
        <label style="display:flex;align-items:center;gap:6px;font-size:12.5px;color:#94a3b8;font-weight:600;margin-bottom:7px;">
          <i class="fa fa-book" style="color:#10b981;font-size:12px;"></i> Class Record Term
        </label>
        <div style="position:relative;">
          <select id="newSessTerm" style="width:100%;box-sizing:border-box;padding:11px 14px;background:#131c2d;border:1.5px solid #233044;border-radius:10px;font-size:13.5px;color:#f8fafc;font-weight:600;cursor:pointer;outline:none;height:44px;min-height:44px;line-height:1.5;appearance:none;-webkit-appearance:none;transition:border-color .2s;" onfocus="this.style.borderColor='#10b981';" onblur="this.style.borderColor='#233044';">
            <option value="midterm" <?php echo $activeSyncTerm === 'midterm' ? 'selected' : ''; ?> style="background:#131c2d;color:#f8fafc;">&#9201; Midterm Term</option>
            <option value="final" <?php echo $activeSyncTerm === 'final' ? 'selected' : ''; ?> style="background:#131c2d;color:#f8fafc;">&#9201; Final Term</option>
          </select>
          <i class="fa fa-chevron-down" style="position:absolute;right:14px;top:50%;transform:translateY(-50%);color:#64748b;font-size:11px;pointer-events:none;"></i>
        </div>
      </div>

    </div>
    <div class="cv-modal-foot" style="padding:14px 24px 20px;border-top:1px solid rgba(255,255,255,0.06);background:#0d131f;display:flex;align-items:center;justify-content:flex-end;gap:12px;">
      <button type="button" onclick="closeModal('newOnlineSessionModal')" style="padding:9px 20px;border-radius:8px;font-size:13px;font-weight:600;background:#1a2333;border:1px solid #2c394c;color:#94a3b8;cursor:pointer;transition:all .15s;" onmouseover="this.style.background='#253247';this.style.color='#fff';" onmouseout="this.style.background='#1a2333';this.style.color='#94a3b8';">Cancel</button>
      <button type="button" class="btn-green-action" id="btnSaveOnlineSess" onclick="submitNewOnlineSession(false)" style="padding:9px 22px;border-radius:8px;font-size:13px;font-weight:700;background:#059669;border:none;color:#ffffff;cursor:pointer;display:inline-flex;align-items:center;gap:7px;box-shadow:0 2px 10px rgba(5,150,105,0.3);transition:background .15s;" onmouseover="this.style.background='#047857';" onmouseout="this.style.background='#059669';">
        <i class="fa fa-check"></i> Save Schedule
      </button>
    </div>
  </div>
</div>

<!-- ═══════════ ONLINE CLASS ATTENDANCE MODAL ═══════════ -->
<div class="cv-modal-overlay" id="onlineAttendanceModal" style="z-index:99999;">
  <div class="cv-modal" style="max-width:680px;">
    <div class="cv-modal-head" style="background:linear-gradient(135deg,#0284c7,#0369a1);">
      <h4 style="color:#fff;margin:0;font-size:15px;font-weight:700;display:flex;align-items:center;gap:8px;">
        <i class="fa fa-list"></i> <span id="onlineAttModalTitle">Class Attendance</span>
      </h4>
      <button class="cv-modal-x" onclick="closeModal('onlineAttendanceModal')" title="Close">&times;</button>
    </div>
    <div class="cv-modal-body" id="onlineAttModalBody" style="padding:20px;max-height:480px;overflow-y:auto;background:#fff;">
      <div style="text-align:center;padding:32px;color:#64748b;">
        <i class="fa fa-spinner fa-spin fa-2x"></i>
        <p style="margin-top:10px;font-size:13px;">Loading attendance records...</p>
      </div>
    </div>
    <div class="cv-modal-foot" style="padding:12px 20px;background:#f8fafc;border-top:1px solid #e2e8f0;display:flex;align-items:center;justify-content:flex-end;">
      <button type="button" class="btn btn-default" onclick="closeModal('onlineAttendanceModal')" style="border-radius:8px;font-size:13px;font-weight:600;padding:7px 18px;">Close</button>
    </div>
  </div>
</div>

<script>
const CENLEARN_BASE_URL = '<?php echo cenlearn_base_url(); ?>';
const CLASSWORK_DATA_URL = CENLEARN_BASE_URL + '/system/shared/classwork_data.php';
const QUIZ_HANDLER_URL = CENLEARN_BASE_URL + '/system/shared/quiz_handler.php';
const TOPIC_ANALYTICS_HANDLER_URL = CENLEARN_BASE_URL + '/system/shared/topic_analytics_handler.php';
const FOLDER_HANDLER_URL = CENLEARN_BASE_URL + '/system/shared/folder_handler.php';
const ASSIGNMENT_HANDLER_URL = CENLEARN_BASE_URL + '/system/shared/assignment_handler.php';
const MODULE_DELETE_URL = CENLEARN_BASE_URL + '/system/shared/module_delete.php';
const MODULE_UPLOAD_URL = CENLEARN_BASE_URL + '/system/shared/module_upload.php';
const LIVE_HANDLER_URL  = CENLEARN_BASE_URL + '/system/shared/live_handler.php';

// ── Upload Module & Folder Management ──────────────────────────────────────
function openUploadModal(folderId){
  var fi = document.getElementById('fileInput');
  if(fi) fi.value = '';
  var chosen = document.getElementById('uplChosen');
  if(chosen) chosen.style.display = 'none';
  var alertEl = document.getElementById('uplAlert');
  if(alertEl) alertEl.style.display = 'none';
  var prog = document.getElementById('uplProg');
  if(prog) prog.style.display = 'none';
  var fSelect = document.getElementById('uplFolderId');
  if(fSelect && folderId !== undefined){
    fSelect.value = folderId;
  }
  openModal('uplModal');
}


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
    var folderId = document.getElementById('uplFolderId') ? document.getElementById('uplFolderId').value : '0';
    var fd = new FormData(); 
    fd.append('class_id', CLASS_ID); 
    fd.append('folder_id', folderId);
    fd.append('title', title); 
    fd.append('file', file);
    
    document.getElementById('uplProg').style.display='block'; 
    document.getElementById('uplAlert').style.display='none'; 
    this.disabled=true;
    var xhr = new XMLHttpRequest(); 
    xhr.open('POST', MODULE_UPLOAD_URL);
    xhr.upload.onprogress=function(e){ if(e.lengthComputable){ var p=Math.round(e.loaded/e.total*100); document.getElementById('uplFill').style.width=p+'%'; document.getElementById('uplPct').textContent=p+'%'; } };
    xhr.onload=function(){ 
      document.getElementById('btnUpload').disabled=false; 
      document.getElementById('uplProg').style.display='none'; 
      try{ 
        var r=JSON.parse(xhr.responseText); 
        if(r.success){ 
          showAlert('uplAlert','success','Uploaded successfully!'); 
          setTimeout(function(){ 
            if(parseInt(folderId) > 0) {
              location.href = 'class_view.php?id=' + CLASS_ID + '&tab=materials&folder_id=' + folderId;
            } else {
              location.href = 'class_view.php?id=' + CLASS_ID + '&tab=materials';
            }
          }, 900); 
        } else {
          showAlert('uplAlert','danger',r.msg||'Failed'); 
        }
      }catch(e){ showAlert('uplAlert','danger','Error uploading file'); } 
    };
    xhr.onerror=function(){ document.getElementById('btnUpload').disabled=false; document.getElementById('uplProg').style.display='none'; showAlert('uplAlert','danger','Upload failed.'); };
    xhr.send(fd);
  });
})();

function openCreateFolderModal(){
  document.getElementById('fName').value = '';
  document.getElementById('fAllowView').checked = true;
  document.getElementById('createFolderAlert').style.display = 'none';
  openModal('createFolderModal');
}

var btnSaveF = document.getElementById('btnSaveFolder');
if(btnSaveF){
  btnSaveF.addEventListener('click', function(){
    var name = document.getElementById('fName').value.trim();
    if(!name){ showAlert('createFolderAlert', 'danger', 'Folder name is required.'); return; }
    var allow = 1;

    this.disabled = true; this.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Creating...';
    var btn = this;
    $.post(FOLDER_HANDLER_URL, {
      action: 'create_folder',
      class_id: CLASS_ID,
      name: name,
      folder_type: 'student_ppt',
      description: '',
      allow_student_view: allow
    }, function(r){
      btn.disabled = false; btn.innerHTML = '<i class="fa fa-save"></i> Create Folder';
      if(r.success){
        showAlert('createFolderAlert', 'success', 'Folder created!');
        setTimeout(function(){
          location.href = 'class_view.php?id=' + CLASS_ID + '&tab=materials&folder_id=' + r.folder_id;
        }, 800);
      } else {
        showAlert('createFolderAlert', 'danger', r.msg || 'Failed');
      }
    }, 'json');
  });
}

<?php if($isTeacher): ?>

function openEditFolderModal(f){
  if(typeof f === 'string') { try { f = JSON.parse(f); } catch(e){} }
  if(!f) return;
  document.getElementById('editFolderId').value = f.id;
  document.getElementById('editFName').value = f.name || '';
  document.getElementById('editFAllowView').checked = (parseInt(f.allow_student_view) === 1);
  document.getElementById('editFolderAlert').style.display = 'none';
  openModal('editFolderModal');
}

var btnUpdF = document.getElementById('btnUpdateFolder');
if(btnUpdF){
  btnUpdF.addEventListener('click', function(){
    var fid = document.getElementById('editFolderId').value;
    var name = document.getElementById('editFName').value.trim();
    if(!name){ showAlert('editFolderAlert', 'danger', 'Folder name is required.'); return; }
    var allow = document.getElementById('editFAllowView').checked ? 1 : 0;

    this.disabled = true; this.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Saving...';
    var btn = this;
    $.post(FOLDER_HANDLER_URL, {
      action: 'edit_folder',
      folder_id: fid,
      name: name,
      folder_type: 'student_ppt',
      description: '',
      allow_student_view: allow
    }, function(r){
      btn.disabled = false; btn.innerHTML = '<i class="fa fa-save"></i> Save Changes';
      if(r.success){
        showAlert('editFolderAlert', 'success', 'Folder updated!');
        setTimeout(function(){ location.reload(); }, 800);
      } else {
        showAlert('editFolderAlert', 'danger', r.msg || 'Failed');
      }
    }, 'json');
  });
}

function toggleFolderStudentView(fid){
  $.post(FOLDER_HANDLER_URL, { action: 'toggle_student_view', folder_id: fid }, function(r){
    if(r.success){
      location.reload();
    } else {
      alert(r.msg || 'Failed to update folder view permission');
    }
  }, 'json');
}

function deleteFolder(fid){
  if(!confirm('Are you sure you want to delete this folder? Files inside will be kept in general class materials.')) return;
  $.post(FOLDER_HANDLER_URL, { action: 'delete_folder', folder_id: fid, delete_files: 0 }, function(r){
    if(r.success){
      location.href = 'class_view.php?id=' + CLASS_ID + '&tab=materials';
    } else {
      alert(r.msg || 'Failed to delete folder');
    }
  }, 'json');
}

// ── Delete Module ──────────────────────────────────────────────────────────
function deleteModule(modId){
  if(!confirm('Delete this learning material / presentation?')) return;
  $.post(MODULE_DELETE_URL, { id: modId }, function(r){
    if(r.success){
      location.reload();
    } else {
      alert(r.msg || 'Failed to delete module');
    }
  }, 'json');
}
<?php endif; ?>

<?php if($isTeacher): ?>
// ── Create Assignment ──────────────────────────────────────────────────────
document.getElementById('btnCreateAssign').addEventListener('click', function(){
  var title = document.getElementById('aTitle').value.trim();
  if(!title){ showAlert('assignAlert','danger','Title is required.'); return; }
  this.disabled=true; this.innerHTML='<i class="fa fa-spinner fa-spin"></i> Saving...';
  var btn = this;
  $.post(ASSIGNMENT_HANDLER_URL,{ action:'create', class_id:CLASS_ID, title:title, instructions:$('#aInstructions').val(), points:$('#aPoints').val(), due_date:$('#aDueDate').val(), term:$('#aTerm').val() },function(r){
    btn.disabled=false; btn.innerHTML='<i class="fa fa-save"></i> Create';
    if(r.success){ showAlert('assignAlert','success','Assignment created!'); setTimeout(function(){ location.href='class_view?id='+CLASS_ID+'&tab=classwork'; },900); }
    else showAlert('assignAlert','danger',r.msg||'Failed');
  },'json').fail(function(xhr){
    btn.disabled=false; btn.innerHTML='<i class="fa fa-save"></i> Create';
    var msg = 'Failed to create assignment.';
    try { var j = JSON.parse(xhr.responseText); if(j && j.msg) msg = j.msg; } catch(e) {}
    showAlert('assignAlert','danger',msg);
  });
});

function deleteAssignment(id){
  if(!confirm('Delete this assignment and all submissions?')) return;
  $.post(ASSIGNMENT_HANDLER_URL,{action:'delete',id:id},function(r){ if(r.success) location.reload(); else alert(r.msg); },'json');
}

// ── View Submissions ───────────────────────────────────────────────────────
function toggleSubsModalFullscreen(){
  var modal = document.getElementById('subsModal');
  if(!modal) return;
  modal.classList.toggle('is-fullscreen');
  var isFs = modal.classList.contains('is-fullscreen');
  var icon = document.getElementById('subsModalFsIcon');
  var text = document.getElementById('subsModalFsText');
  if(icon) icon.className = isFs ? 'fa fa-compress' : 'fa fa-expand';
  if(text) text.textContent = isFs ? ' Windowed' : ' Fullscreen';
}

var _activePreviewSubId = null;

function escapeJs(str){
  return (str || '').toString().replace(/\\/g, '\\\\').replace(/'/g, "\\'").replace(/"/g, '\\"').replace(/\n/g, '\\n').replace(/\r/g, '');
}

function openSubmissionPreviewModal(subId, studentName, originalName, remarks, grade){
  _activePreviewSubId = subId;
  var base = (typeof CENLEARN_BASE_URL !== 'undefined' && CENLEARN_BASE_URL) ? CENLEARN_BASE_URL : '<?php echo cenlearn_base_url(); ?>';
  var viewUrl = base + '/system/shared/submission_view.php?id=' + subId + '&embedded=1';

  document.getElementById('spModalIframe').src = viewUrl;
  openModal('submissionPreviewModal');
}

function closeSubmissionPreviewModal(){
  closeModal('submissionPreviewModal');
  document.getElementById('spModalIframe').src = 'about:blank';
  _activePreviewSubId = null;
}

window.closeSubmissionPreviewModal = closeSubmissionPreviewModal;

function viewSubmissions(assignId, title){
  document.getElementById('subsModalTitle').innerHTML='<i class="fa fa-list"></i> '+escapeCqHtml(title);
  document.getElementById('subsModalBody').innerHTML='<div style="text-align:center;padding:32px;color:#94a3b8;"><i class="fa fa-spinner fa-spin fa-2x"></i></div>';
  openModal('subsModal');
  $.get(CLASSWORK_DATA_URL,{action:'submissions',assignment_id:assignId},function(r){
    if(!r.success){ document.getElementById('subsModalBody').innerHTML='<p style="color:#ef4444;text-align:center;padding:20px;">'+(r.msg||'Failed to load submissions')+'</p>'; return; }
    var subs = r.submissions;
    if(!subs.length){ document.getElementById('subsModalBody').innerHTML='<div style="text-align:center;padding:32px;color:#94a3b8;"><i class="fa fa-inbox fa-2x" style="display:block;margin-bottom:10px;"></i>No submissions yet</div>'; return; }
    var html='<div style="overflow-x:auto;"><table class="sub-table" style="width:100%;"><thead><tr><th>Student</th><th>File</th><th>Remarks</th><th>Grade</th><th></th></tr></thead><tbody>';
    subs.forEach(function(s){
      var fileHtml = '<span style="color:#94a3b8;font-size:12px;">No file</span>';
      if(s.file_name){
        var safeOrigName = escapeCqHtml(s.original_name || s.file_name);
        fileHtml = '<div style="display:inline-flex;align-items:center;gap:8px;">' +
          '<button type="button" onclick="openSubmissionPreviewModal('+s.id+', \''+escapeJs(s.student_name)+'\', \''+escapeJs(s.original_name||s.file_name)+'\', \''+escapeJs(s.remarks||'')+'\', '+(s.grade!==null?s.grade:'null')+')" style="background:linear-gradient(135deg,#0284c7,#0369a1);color:#fff;border:none;border-radius:6px;padding:5px 12px;font-size:11.5px;font-weight:700;cursor:pointer;display:inline-flex;align-items:center;gap:5px;box-shadow:0 2px 5px rgba(2,132,199,0.3);">' +
            '<i class="fa fa-eye"></i> View' +
          '</button>' +
          '<span style="font-size:11px;color:#475569;font-weight:600;max-width:180px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;display:inline-block;vertical-align:middle;" title="'+safeOrigName+'">'+safeOrigName+'</span>' +
        '</div>';
      }
      html+='<tr><td><strong>'+escapeCqHtml(s.student_name)+'</strong><br><small style="color:#64748b;">'+escapeCqHtml(s.student_code||'')+'</small></td>';
      html+='<td>'+fileHtml+'</td>';
      html+='<td style="font-size:12px;color:#64748b;max-width:180px;word-break:break-word;">'+(s.remarks?escapeCqHtml(s.remarks):'—')+'</td>';
      html+='<td><input type="number" step="0.5" class="grade-input" id="grade_'+s.id+'" value="'+(s.grade!==null?s.grade:'')+'" min="0" placeholder="—" style="width:65px;padding:4px;text-align:center;border-radius:6px;border:1px solid #cbd5e1;font-weight:600;"></td>';
      html+='<td><button onclick="saveGrade('+s.id+')" style="padding:5px 12px;background:linear-gradient(135deg,#10b981,#059669);color:#fff;border:none;border-radius:7px;font-size:11px;font-weight:700;cursor:pointer;box-shadow:0 2px 6px rgba(16,185,129,0.3);"><i class="fa fa-check"></i> Save</button></td></tr>';
    });
    html+='</tbody></table></div>';
    document.getElementById('subsModalBody').innerHTML=html;
  },'json');
}

function saveGrade(subId){
  var g = document.getElementById('grade_'+subId).value;
  if(g === '' || isNaN(g)){ alert('Please enter a valid numeric grade.'); return; }
  $.post(ASSIGNMENT_HANDLER_URL,{action:'grade',sub_id:subId,grade:g},function(r){ 
    if(r.success) alert('Grade saved!'); 
    else alert(r.msg||'Failed to save grade'); 
  },'json');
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
      // Rubric line
      if(/^rubrics?\s*[:：]/i.test(line)){
        isEssay = true; questionType = 'essay'; return;
      }
      // Inline essay keyword — "Essay:" alone OR "Essay: some note" OR "[essay]"
      if(/^[\(\[]?essay[\)\]]?\s*[:：]/i.test(line) || /^[\(\[]?essay[\)\]]?\s*$/i.test(line)){
        isEssay = true; questionType = 'essay'; correctAnswer = ''; return;
      }
      // MTF replacement
      var repMatch = line.match(/^(?:correct\s*answer|correction|replacement)\s*[:：]\s*(.+)/i);
      if(repMatch){
        correctAnswer = 'False (' + repMatch[1].trim() + ')';
        questionType = 'modified_true_false';
        return;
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
          correctAnswer = 'true'; questionType = (forcedType === 'modified_true_false' ? 'modified_true_false' : 'true_false');
        } else if(/^false$/i.test(ans)){
          correctAnswer = 'false'; questionType = (forcedType === 'modified_true_false' ? 'modified_true_false' : 'true_false');
        } else {
          // Check if answer matches option text
          var matchedOpt = null;
          for(var oi = 0; oi < options.length; oi++){
            var optClean = options[oi].replace(/^[a-z][\.\)\:\-\s]+/i, '').trim().toLowerCase();
            if(options[oi].toLowerCase() === ans.toLowerCase() || optClean === ans.toLowerCase()){
              matchedOpt = options[oi]; break;
            }
          }
          if(matchedOpt){
            correctAnswer = matchedOpt;
            questionType = 'multiple_choice';
          } else {
            correctAnswer = ans;
          }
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

    // Check if question text indicates enumeration
    if(!options.length && (qText.toLowerCase().match(/^(give|name|enumerate|list|state|provide)\s+/i) || questionType === 'enumeration')){
      questionType = 'enumeration';
    }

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

var _btnCQ = document.getElementById('btnCreateQuiz');
if(_btnCQ) _btnCQ.addEventListener('click', function(){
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
  var btn = this;
  var shQ = $('#qShuffleQ').length ? ($('#qShuffleQ').is(':checked') ? 1 : 0) : 1;
  var shA = $('#qShuffleA').length ? ($('#qShuffleA').is(':checked') ? 1 : 0) : 1;
  $.post(QUIZ_HANDLER_URL,{ action:'create', class_id:CLASS_ID, title:title, time_limit:$('#qTimeLimit').val(), due_date:$('#qDueDate').val(), shuffle_questions:shQ, shuffle_answers:shA, questions:JSON.stringify(questions), term:$('#qTerm').val() },function(r){
    btn.disabled=false; btn.innerHTML='<i class="fa fa-save"></i> Create Quiz';
    if(r.success){ showAlert('quizAlert','success','Quiz created!'); setTimeout(function(){ location.href='class_view?id='+CLASS_ID+'&tab=classwork'; },900); }
    else showAlert('quizAlert','danger',r.msg||'Failed');
  },'json').fail(function(xhr){
    btn.disabled=false; btn.innerHTML='<i class="fa fa-save"></i> Create Quiz';
    var msg = 'Failed to create quiz.';
    try { var j = JSON.parse(xhr.responseText); if(j && j.msg) msg = j.msg; } catch(e) {}
    showAlert('quizAlert','danger',msg);
  });
});

function deleteQuiz(id){
  if(!confirm('Delete this quiz and all submissions?')) return;
  $.post(QUIZ_HANDLER_URL,{action:'delete',id:id},function(r){ if(r.success) location.reload(); else alert(r.msg); },'json');
}

var _currentQuizId = null;

function viewQuizResults(quizId, title){
  _currentQuizId = quizId;
  var displayTitle = (title && typeof title === 'string') ? title : 'Quiz';
  var titleEl = document.getElementById('quizResTitle');
  var bodyEl = document.getElementById('quizResBody');
  if(titleEl) titleEl.innerHTML = '<i class="fa fa-eye" style="color:#60a5fa;"></i> ' + escapeCqHtml(displayTitle) + ' &bull; Submissions';
  if(bodyEl) bodyEl.innerHTML = '<div style="text-align:center;padding:36px;color:#94a3b8;"><i class="fa fa-spinner fa-spin fa-2x"></i><p style="margin-top:10px;font-size:13px;">Loading student submissions...</p></div>';
  openModal('quizResModal');

  var postUrl = CLASSWORK_DATA_URL;
  
  $.ajax({
    url: postUrl,
    type: 'GET',
    data: { action: 'quiz_results', quiz_id: quizId, class_id: CLASS_ID },
    dataType: 'text'
  }).done(function(rawText){
    var r;
    try {
      var jsonStart = rawText.indexOf('{');
      var jsonEnd = rawText.lastIndexOf('}');
      if(jsonStart !== -1 && jsonEnd !== -1){
        r = JSON.parse(rawText.substring(jsonStart, jsonEnd + 1));
      } else {
        r = JSON.parse(rawText.trim());
      }
    } catch(e){
      document.getElementById('quizResBody').innerHTML = '<div style="padding:30px;text-align:center;color:#ef4444;"><i class="fa fa-exclamation-circle fa-2x"></i><p style="margin-top:8px;">Failed to parse quiz results server response.</p></div>';
      return;
    }

    if(!r || !r.success){
      document.getElementById('quizResBody').innerHTML = '<div style="padding:30px;text-align:center;color:#ef4444;"><i class="fa fa-exclamation-circle fa-2x"></i><p style="margin-top:8px;">' + (r && r.msg ? r.msg : 'Failed to load results') + '</p></div>';
      return;
    }

    if(r.quiz_title){
      document.getElementById('quizResTitle').innerHTML = '<i class="fa fa-eye" style="color:#60a5fa;"></i> ' + escapeCqHtml(r.quiz_title) + ' &bull; Submissions';
    }

    var subs = r.submissions || [];
    var total_students = subs.length;
    if(!total_students){
      document.getElementById('quizResBody').innerHTML = '<div style="text-align:center;padding:48px 24px;color:#94a3b8;"><i class="fa fa-inbox fa-3x" style="display:block;margin-bottom:12px;opacity:0.6;"></i><h5 style="margin:0 0 6px;color:#64748b;font-weight:700;">No Submissions Yet</h5><p style="margin:0;font-size:12px;">Students enrolled in this class have not submitted this quiz yet.</p></div>';
      return;
    }

    // Summary stats
    var totalScore = 0, sumPct = 0, highScore = 0, totalAlerts = 0;
    subs.forEach(function(s){
      var sc = parseFloat(s.score || 0);
      totalScore += sc;
      if(sc > highScore) highScore = sc;
      var tp = parseInt(s.total_points || 0);
      if(tp > 0){
        sumPct += (sc / tp) * 100;
      }
      var violations = parseInt(s.tab_switches || 0) + parseInt(s.fullscreen_exits || 0);
      if(violations > 0) totalAlerts += violations;
    });
    var avgPct = total_students > 0 ? (sumPct / total_students).toFixed(1) : 0;

    var html = '<div class="cl-grid-4" style="display:grid;grid-template-columns:repeat(4,1fr);gap:14px;margin-bottom:20px;">'
      + '<div style="background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:16px;text-align:center;box-shadow:0 1px 3px rgba(0,0,0,0.03);">'
      + '<strong style="font-size:22px;color:#0f172a;display:block;">' + total_students + '</strong>'
      + '<span style="font-size:11.5px;color:#64748b;font-weight:600;display:block;margin-top:2px;">Attempts</span>'
      + '</div>'
      + '<div style="background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:16px;text-align:center;box-shadow:0 1px 3px rgba(0,0,0,0.03);">'
      + '<strong style="font-size:22px;color:#0f172a;display:block;">' + avgPct + '%</strong>'
      + '<span style="font-size:11.5px;color:#64748b;font-weight:600;display:block;margin-top:2px;">Average Score</span>'
      + '</div>'
      + '<div style="background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:16px;text-align:center;box-shadow:0 1px 3px rgba(0,0,0,0.03);">'
      + '<strong style="font-size:22px;color:#0f172a;display:block;">' + highScore + ' pts</strong>'
      + '<span style="font-size:11.5px;color:#64748b;font-weight:600;display:block;margin-top:2px;">High Score</span>'
      + '</div>'
      + '<div style="background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:16px;text-align:center;box-shadow:0 1px 3px rgba(0,0,0,0.03);">'
      + '<strong style="font-size:22px;color:' + (totalAlerts > 0 ? '#dc2626' : '#166534') + ';display:block;">' + totalAlerts + '</strong>'
      + '<span style="font-size:11.5px;color:#64748b;font-weight:600;display:block;margin-top:2px;">Anti-Cheat Alerts</span>'
      + '</div>'
      + '</div>';

    var isAllReleased = parseInt(r.scores_released || 0) === 1;
    var releaseAllBtn = isAllReleased
      ? '<button type="button" onclick="toggleQuizScoresRelease(' + _currentQuizId + ', 1)" style="border-radius:8px;font-weight:700;padding:7px 14px;background:#f1f5f9;color:#475569;border:1.5px solid #cbd5e1;cursor:pointer;font-size:12.5px;display:inline-flex;align-items:center;gap:6px;"><i class="fa fa-eye-slash"></i> Hide Scores from Students</button>'
      : '<button type="button" onclick="toggleQuizScoresRelease(' + _currentQuizId + ', 0)" style="border-radius:8px;font-weight:700;padding:7px 14px;background:linear-gradient(135deg,#059669,#10b981);color:#fff;border:none;box-shadow:0 3px 10px rgba(16,185,129,0.3);cursor:pointer;font-size:12.5px;display:inline-flex;align-items:center;gap:6px;"><i class="fa fa-paper-plane"></i> Release All Scores to Students</button>';

    var releaseBanner = '<div style="background:#fff;border:1.5px solid ' + (isAllReleased ? '#86efac' : '#fde68a') + ';border-radius:10px;padding:12px 16px;margin-bottom:16px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;">'
      + '<div>'
      + '<div style="font-size:13px;font-weight:700;color:#0f172a;display:flex;align-items:center;gap:8px;">'
      + '<i class="fa fa-shield" style="color:#6366f1;"></i> Score Release Status: '
      + (isAllReleased ? '<span style="background:#dcfce7;color:#15803d;padding:2px 8px;border-radius:5px;font-size:11.5px;"><i class="fa fa-check-circle"></i> Scores Released</span>' : '<span style="background:#fffbeb;color:#b45309;padding:2px 8px;border-radius:5px;font-size:11.5px;"><i class="fa fa-clock-o"></i> Hidden (Pending Verification)</span>')
      + '</div>'
      + '<div style="font-size:11.5px;color:#64748b;margin-top:3px;">'
      + (isAllReleased ? 'Students in this class can view their quiz score and AI tutor feedback.' : 'Students cannot see their quiz scores or AI tutor feedback until you send or release them.')
      + '</div>'
      + '</div>'
      + '<div>' + releaseAllBtn + '</div>'
      + '</div>';

    html += releaseBanner;

    html += '<div style="border:1px solid #e2e8f0;border-radius:10px;overflow-x:auto;-webkit-overflow-scrolling:touch;"><table style="width:100%;border-collapse:collapse;font-size:13px;">'
      + '<thead><tr style="background:#0f2d4a;color:#fff;">'
      + '<th style="padding:12px 14px;font-size:12px;font-weight:700;text-align:left;">Student</th>'
      + '<th style="padding:12px 10px;font-size:12px;font-weight:700;text-align:left;">Student Code</th>'
      + '<th style="padding:12px 10px;font-size:12px;font-weight:700;text-align:left;">Score</th>'
      + '<th style="padding:12px 10px;font-size:12px;font-weight:700;text-align:center;">Percentage</th>'
      + '<th style="padding:12px 10px;font-size:12px;font-weight:700;text-align:center;">Status</th>'
      + '<th style="padding:12px 10px;font-size:12px;font-weight:700;text-align:left;">Anti-Cheat Log</th>'
      + '<th style="padding:12px 10px;font-size:12px;font-weight:700;text-align:left;">Submitted Date</th>'
      + '<th style="padding:12px 10px;font-size:12px;font-weight:700;text-align:center;">Action</th>'
      + '</tr></thead><tbody>';

    subs.forEach(function(s){
      var totalPts = parseInt(s.total_points || 0);
      var scoreVal = parseFloat(s.score || 0);
      var pct = totalPts > 0 ? ((scoreVal / totalPts) * 100).toFixed(1) : '0.0';
      var pctNum = parseFloat(pct);
      
      var pctBg = pctNum >= 75 ? '#dcfce7' : (pctNum >= 50 ? '#fef3c7' : '#fee2e2');
      var pctColor = pctNum >= 75 ? '#166534' : (pctNum >= 50 ? '#92400e' : '#991b1b');

      // Anti-Cheat Log cell
      var tabSw = parseInt(s.tab_switches || 0);
      var fsEx = parseInt(s.fullscreen_exits || 0);
      var totalViolations = tabSw + fsEx;
      var integrityHtml;
      if(totalViolations === 0){
        integrityHtml = '<span style="background:#dcfce7;color:#166534;padding:3px 8px;border-radius:4px;font-size:11px;font-weight:700;display:inline-flex;align-items:center;gap:4px;"><i class="fa fa-check"></i> Clean</span>';
      } else {
        var flagClr = totalViolations >= 3 ? '#991b1b' : '#92400e';
        var flagBg  = totalViolations >= 3 ? '#fee2e2' : '#fef3c7';
        integrityHtml = '<span style="background:' + flagBg + ';color:' + flagClr + ';padding:3px 8px;border-radius:4px;font-size:11px;font-weight:700;display:inline-flex;align-items:center;gap:4px;">'
          + '<i class="fa fa-exclamation-triangle"></i> ' + tabSw + ' tab switches, ' + fsEx + ' fs exits</span>';
      }

      var subQuizId = s.quiz_id || _currentQuizId;
      var isSubReleased = (parseInt(s.is_released || 0) === 1 || isAllReleased);
      var statusBadge = isSubReleased
        ? '<span style="background:#dcfce7;color:#15803d;padding:3px 8px;border-radius:4px;font-size:11px;font-weight:800;white-space:nowrap;"><i class="fa fa-check-circle"></i> Sent</span>'
        : '<span style="background:#fffbeb;color:#b45309;padding:3px 8px;border-radius:4px;font-size:11px;font-weight:800;white-space:nowrap;"><i class="fa fa-clock-o"></i> Pending</span>';

      var sendBtn = (!isSubReleased)
        ? '<button type="button" onclick="releaseStudentScore(' + subQuizId + ',\'' + escapeCqAttr(s.student_code) + '\')" style="border-radius:6px;font-weight:700;padding:6px 12px;background:linear-gradient(135deg,#0284c7,#0369a1);color:#fff;border:none;box-shadow:0 2px 5px rgba(2,132,199,0.25);display:inline-flex;align-items:center;gap:5px;cursor:pointer;font-size:12px;" title="Verify and send score & AI feedback to this student"><i class="fa fa-paper-plane"></i> Send Score</button>'
        : '';

      html += '<tr style="border-bottom:1px solid #f1f5f9;">'
        + '<td style="padding:12px 14px;font-weight:800;color:#0f172a;">' + escapeCqHtml(s.student_name) + '</td>'
        + '<td style="padding:12px 10px;"><span style="color:#e11d48;background:#ffe4e6;padding:2px 8px;border-radius:4px;font-family:monospace;font-size:11.5px;font-weight:600;">' + escapeCqHtml(s.student_code) + '</span></td>'
        + '<td style="padding:12px 10px;font-weight:700;color:#0f172a;">' + scoreVal.toFixed(2) + ' / ' + totalPts + '</td>'
        + '<td style="padding:12px 10px;text-align:center;"><span style="background:' + pctBg + ';color:' + pctColor + ';padding:3px 8px;border-radius:4px;font-size:11.5px;font-weight:700;">' + pct + '%</span></td>'
        + '<td style="padding:12px 10px;text-align:center;">' + statusBadge + '</td>'
        + '<td style="padding:12px 10px;">' + integrityHtml + '</td>'
        + '<td style="padding:12px 10px;color:#475569;font-size:12px;">' + escapeCqHtml(s.submitted_at) + '</td>'
        + '<td style="padding:12px 10px;text-align:center;">'
        + '<div style="display:inline-flex;align-items:center;gap:6px;">'
        + sendBtn
        + '<button type="button" onclick="viewStudentAnswers(' + subQuizId + ',\'' + escapeCqAttr(s.student_code) + '\')" style="border-radius:6px;font-weight:700;padding:6px 12px;background:linear-gradient(135deg,#4f46e5,#4338ca);color:#fff;border:none;box-shadow:0 2px 5px rgba(79,70,229,0.25);display:inline-flex;align-items:center;gap:5px;cursor:pointer;font-size:12px;"><i class="fa fa-list-alt"></i> View Answers</button>'
        + '<button type="button" onclick="allowStudentRetake(' + subQuizId + ',\'' + escapeCqAttr(s.student_code) + '\',\'' + escapeCqAttr(s.student_name) + '\')" style="border-radius:6px;font-weight:700;padding:6px 12px;background:linear-gradient(135deg,#f59e0b,#d97706);color:#fff;border:none;box-shadow:0 2px 5px rgba(245,158,11,0.25);display:inline-flex;align-items:center;gap:5px;cursor:pointer;font-size:12px;" title="Reset attempt and allow student to retake this quiz"><i class="fa fa-refresh"></i> Retake</button>'
        + '</div>'
        + '</td>'
        + '</tr>';
    });
    html += '</tbody></table></div>';
    document.getElementById('quizResBody').innerHTML = html;
  }).fail(function(xhr, status, err){
    document.getElementById('quizResBody').innerHTML = '<div style="padding:30px;text-align:center;color:#ef4444;"><i class="fa fa-exclamation-triangle fa-2x"></i><p style="margin-top:8px;">Failed to load results. (' + (err || status) + ')</p></div>';
  });
}

function releaseStudentScore(quizId, studentCode){
  if(!confirm('Verify and send this student\'s quiz score and AI feedback now?')) return;

  var postUrl = CLASSWORK_DATA_URL;

  $.post(postUrl, { action: 'release_student_score', quiz_id: quizId, student_code: studentCode }, function(res){
    if(typeof res === 'string'){ try { res = JSON.parse(res.trim()); } catch(e){} }
    if(res && res.success){
      alert(res.msg || 'Score verified and sent to student!');
      if(typeof _currentQuizId !== 'undefined' && _currentQuizId){
        viewQuizResults(_currentQuizId);
      }
    } else {
      alert(res && res.msg ? res.msg : 'Failed to send score.');
    }
  }, 'json').fail(function(xhr, status, err){
    alert('Request failed: ' + (xhr.responseText || err || 'Network error'));
  });
}

function toggleQuizScoresRelease(quizId, currentStatus){
  var actionName = currentStatus ? 'unrelease_all_scores' : 'release_all_scores';
  var confirmMsg = currentStatus 
    ? 'Are you sure you want to hide quiz scores and AI feedback from students in this class?' 
    : 'Are you sure you want to verify and release all quiz scores and AI feedback to students in this class?';

  if(!confirm(confirmMsg)) return;

  var postUrl = CLASSWORK_DATA_URL;

  $.post(postUrl, { action: actionName, quiz_id: quizId }, function(res){
    if(typeof res === 'string'){ try { res = JSON.parse(res.trim()); } catch(e){} }
    if(res && res.success){
      alert(res.msg || 'Score release status updated successfully!');
      if(typeof _currentQuizId !== 'undefined' && _currentQuizId){
        viewQuizResults(_currentQuizId);
      }
    } else {
      alert(res && res.msg ? res.msg : 'Failed to update score release status.');
    }
  }, 'json').fail(function(xhr, status, err){
    alert('Request failed: ' + (xhr.responseText || err || 'Network error'));
  });
}

function allowStudentRetake(quizId, studentCode, studentName){
  var displayName = studentName || studentCode;
  if(!confirm('Are you sure you want to allow ' + displayName + ' (' + studentCode + ') to retake this quiz?\n\nThis will reset their previous submission and attempt records so they can take the quiz again.')){
    return;
  }

  var postUrl = CLASSWORK_DATA_URL;

  $.post(postUrl, { action: 'allow_retake', quiz_id: quizId, student_code: studentCode }, function(res){
    if(typeof res === 'string'){
      try { res = JSON.parse(res.trim()); } catch(e){}
    }
    if(res && res.success){
      alert(res.msg || 'Quiz attempt has been reset. The student can now retake the quiz!');
      if(typeof _currentQuizId !== 'undefined' && _currentQuizId){
        viewQuizResults(_currentQuizId);
      } else {
        location.reload();
      }
    } else {
      alert((res && res.msg) ? res.msg : 'Failed to reset quiz attempt.');
    }
  }, 'json').fail(function(xhr, status, err){
    alert('Request failed: ' + (xhr.responseText || err || 'Network error'));
  });
}

function escapeCqHtml(str){
  if(str === null || str === undefined) return '';
  return String(str)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#039;');
}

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

function normalizeBool(val){
  if(!val) return '';
  var s = String(val).trim().toLowerCase();
  if(s === 't' || s === 'true' || s === '1') return 'true';
  if(s === 'f' || s === 'false' || s === '0') return 'false';
  return s;
}

function viewStudentAnswers(quizId, studentCode){
  if(quizId) _currentQuizId = quizId;
  closeModal('quizResModal');
  document.getElementById('answersModalTitle').innerHTML = '<i class="fa fa-list-alt" style="color:#a5b4fc;"></i> Student Quiz Answers Review';
  document.getElementById('answersModalBody').innerHTML = '<div style="text-align:center;padding:36px;color:#94a3b8;"><i class="fa fa-spinner fa-spin fa-2x"></i><p style="margin-top:10px;font-size:13px;">Loading student answers...</p></div>';
  openModal('answersModal');

  var postUrl = CLASSWORK_DATA_URL;
  
  $.ajax({
    url: postUrl,
    type: 'GET',
    data: { action: 'student_answers', quiz_id: quizId, student_code: studentCode },
    dataType: 'text'
  }).done(function(rawText){
    var r;
    try {
      var jsonStart = rawText.indexOf('{');
      var jsonEnd = rawText.lastIndexOf('}');
      if(jsonStart !== -1 && jsonEnd !== -1){
        r = JSON.parse(rawText.substring(jsonStart, jsonEnd + 1));
      } else {
        r = JSON.parse(rawText.trim());
      }
    } catch(e){
      document.getElementById('answersModalBody').innerHTML = '<div style="padding:30px;text-align:center;color:#ef4444;"><i class="fa fa-exclamation-circle fa-2x"></i><p style="margin-top:8px;">Failed to parse student answers server response.</p></div>';
      return;
    }

    if(!r || !r.success){
      document.getElementById('answersModalBody').innerHTML = '<div style="padding:30px;text-align:center;color:#ef4444;"><i class="fa fa-exclamation-circle fa-2x"></i><p style="margin-top:8px;">' + (r && r.msg ? r.msg : 'Failed to load student answers') + '</p></div>';
      return;
    }

    var qList = r.questions || [];
    var correctCount = 0, wrongCount = 0, manualCount = 0;
    qList.forEach(function(q){
      if(q.is_correct === true) correctCount++;
      else if(q.is_correct === false) wrongCount++;
      else manualCount++;
    });

    var pct = r.total_points > 0 ? ((r.score / r.total_points) * 100).toFixed(1) : '0.0';
    var tabSw = r.tab_switches || 0, fsEx = r.fullscreen_exits || 0, totalV = tabSw + fsEx;
    var intClr = totalV === 0 ? '#166534' : (totalV >= 3 ? '#991b1b' : '#92400e');
    var intBg  = totalV === 0 ? '#dcfce7' : (totalV >= 3 ? '#fee2e2' : '#fef3c7');
    var intTxt = totalV === 0 ? '✅ Clean Attempt' : '⚠ ' + totalV + ' Flag' + (totalV !== 1 ? 's' : '') + ' (Tabs: ' + tabSw + ', Fullscreen: ' + fsEx + ')';

    var isAnswerReleased = parseInt(r.is_released || 0) === 1;
    var sendScoreBtnHtml = !isAnswerReleased
      ? '<button type="button" onclick="releaseStudentScore(' + quizId + ',\'' + escapeCqAttr(studentCode) + '\')" style="background:linear-gradient(135deg,#0284c7,#0369a1);color:#fff;border:none;border-radius:8px;padding:6px 14px;font-size:12px;font-weight:700;display:inline-flex;align-items:center;gap:6px;cursor:pointer;box-shadow:0 2px 5px rgba(2,132,199,0.25);" title="Verify and release score to this student"><i class="fa fa-paper-plane"></i> Send Score to Student</button>'
      : '<span style="background:#dcfce7;color:#15803d;border:1px solid #86efac;padding:5px 10px;border-radius:8px;font-size:11.5px;font-weight:800;display:inline-flex;align-items:center;gap:5px;"><i class="fa fa-check-circle"></i> Score Sent</span>';

    var html = '<div style="background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:10px 14px;margin-bottom:14px;display:flex;align-items:center;justify-content:space-around;flex-wrap:wrap;gap:8px 12px;text-align:center;box-shadow:0 1px 2px rgba(0,0,0,0.02);">'
      + '<div style="min-width:70px;"><div id="saTopScore" style="font-size:15px;font-weight:800;color:#0f172a;line-height:1.2;">' + r.score + ' / ' + r.total_points + '</div><div style="font-size:10px;color:#64748b;text-transform:uppercase;font-weight:700;margin-top:2px;">Score</div></div>'
      + '<div style="min-width:70px;"><div id="saTopPct" style="font-size:15px;font-weight:800;color:#4f46e5;line-height:1.2;">' + pct + '%</div><div style="font-size:10px;color:#64748b;text-transform:uppercase;font-weight:700;margin-top:2px;">Percentage</div></div>'
      + '<div style="min-width:110px;"><div style="display:flex;align-items:center;justify-content:center;gap:4px;">'
      + '<span id="saTopCorrectBadge" style="background:#dcfce7;color:#15803d;border:1px solid #86efac;padding:2px 6px;border-radius:5px;font-size:11px;font-weight:800;"><i class="fa fa-check"></i> ' + correctCount + '</span>'
      + '<span id="saTopWrongBadge" style="background:#fee2e2;color:#991b1b;border:1px solid #fca5a5;padding:2px 6px;border-radius:5px;font-size:11px;font-weight:800;"><i class="fa fa-times"></i> ' + wrongCount + '</span>'
      + '</div><div style="font-size:10px;color:#64748b;margin-top:2px;text-transform:uppercase;font-weight:700;">Correct / Wrong</div></div>'
      + '<div style="min-width:110px;"><div style="font-size:11px;font-weight:700;padding:2px 8px;border-radius:6px;background:' + intBg + ';color:' + intClr + ';display:inline-block;">' + intTxt + '</div><div style="font-size:10px;color:#64748b;margin-top:2px;text-transform:uppercase;font-weight:700;">Integrity</div></div>'
      + '<div style="min-width:110px;"><div style="font-size:11.5px;font-weight:600;color:#475569;line-height:1.2;">' + r.submitted_at + '</div><div style="font-size:10px;color:#64748b;margin-top:2px;text-transform:uppercase;font-weight:700;">Submitted</div></div>'
      + '<div>' + sendScoreBtnHtml + '</div>'
      + '</div>';



    // Helper functions for formatting answers
    function formatAnswerText(rawVal, options, type, pairs, optionsData){
      if(rawVal === undefined || rawVal === null || rawVal === '') return '(No answer submitted)';
      var optData = optionsData || [];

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
            else ids = rawVal.split(',').map(function(s){ return s.trim(); });
          } catch(e){ ids = rawVal.split(',').map(function(s){ return s.trim(); }); }
        }
        if(ids.length === 0) return '(No answer submitted)';
        return ids.map(function(id){ return resolveOptId(id, options, optData); }).join(', ');
      }

      if(type === 'matching' || (pairs && pairs.length > 0)){
        if(typeof rawVal === 'object' && rawVal !== null){
          var mEntries = [];
          if(Array.isArray(rawVal)){
            return rawVal.join(', ');
          }
          for(var k in rawVal){
            if(rawVal.hasOwnProperty(k)){
              var cleanK = String(k).replace(/^a\-/i, '');
              var cleanV = String(rawVal[k]).replace(/^b\-/i, '');
              mEntries.push(cleanK + ' → ' + cleanV);
            }
          }
          if(mEntries.length > 0) return mEntries.join(', ');
        }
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
            if(parsed.truth !== undefined || parsed.correction !== undefined){
              var t = parsed.truth ? String(parsed.truth).toUpperCase() : '';
              var c = parsed.correction ? (' — ' + parsed.correction) : '';
              return t + c;
            }
            var mParts = [];
            for(var pk in parsed){
              if(parsed.hasOwnProperty(pk)){
                mParts.push(String(pk).replace(/^a\-/i, '') + ' → ' + String(parsed[pk]).replace(/^b\-/i, ''));
              }
            }
            return mParts.length > 0 ? mParts.join(', ') : Object.values(parsed).join(', ');
          }
        } catch(e){}
      }

      if(typeof rawVal === 'object' && rawVal !== null){
        var vals = [];
        for(var ok in rawVal){
          if(rawVal.hasOwnProperty(ok)){
            vals.push(String(ok).replace(/^a\-/i, '') + ' → ' + String(rawVal[ok]).replace(/^b\-/i, ''));
          }
        }
        return vals.length > 0 ? vals.join(', ') : Object.values(rawVal).join(', ');
      }

      return formatSingleAnswer(rawVal, options, optData);
    }

    function resolveOptId(optId, options, optData){
      var s = String(optId || '').trim();
      if(!s) return '';
      if(optData && optData.length){
        for(var i=0; i<optData.length; i++){
          if(optData[i] && optData[i].id === s){
            return String.fromCharCode(65 + i) + '. ' + optData[i].text;
          }
        }
      }
      return formatSingleAnswer(s, options, optData);
    }

    function formatSingleAnswer(val, options, optData){
      if(val === undefined || val === null || val === '') return '';
      var s = String(val).trim();
      if(optData && optData.length){
        for(var di=0; di<optData.length; di++){
          if(optData[di] && optData[di].id === s){
            return String.fromCharCode(65 + di) + '. ' + optData[di].text;
          }
        }
      }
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

    if(qList.length === 0){
      html += '<div class="alert alert-info">No questions found for this quiz.</div>';
    } else {
      qList.forEach(function(q, i){
        var typeLabel = {
          multiple_choice: 'Multiple Choice',
          multi_select: 'Multi-Select',
          multiple_answers: 'Multi-Select',
          matching: 'Matching Type',
          true_false: 'True / False',
          modified_true_false: 'Modified T/F',
          enumeration: 'Enumeration',
          essay: 'Essay',
          identification: 'Identification'
        }[q.question_type] || (q.question_type || 'Question').replace(/_/g, ' ').toUpperCase();

        var typeBg  = {multiple_choice:'#dbeafe', multi_select:'#ede9fe', matching:'#fef3c7', true_false:'#e0e7ff', modified_true_false:'#fef3c7', enumeration:'#dbeafe', essay:'#f3f4f6', identification:'#fef3c7'}[q.question_type] || '#f3f4f6';
        var typeClr = {multiple_choice:'#1d4ed8', multi_select:'#6d28d9', matching:'#92400e', true_false:'#4338ca', modified_true_false:'#92400e', enumeration:'#1d4ed8', essay:'#374151', identification:'#92400e'}[q.question_type] || '#374151';

        var formattedGiven = formatAnswerText(q.given_answer, q.options, q.question_type, q.matching_pairs, q.options_data);
        var correct = q.correct_answer ? String(q.correct_answer).trim() : '';

        var statusBadge, cardBorder, cardLeftBorder;
        if(q.question_type === 'essay'){
          var ePts = q.earned_points !== undefined ? q.earned_points : 0;
          statusBadge = '<span style="background:#f0fdf4;color:#15803d;border:1px solid #86efac;padding:3px 8px;border-radius:5px;font-size:10.5px;font-weight:800;display:inline-flex;align-items:center;gap:4px;"><i class="fa fa-pencil"></i> ' + ePts + ' / ' + q.points + ' pts</span>';
          cardBorder = '#cbd5e1';
          cardLeftBorder = '4px solid #7c3aed';
        } else if(q.is_correct === null){
          statusBadge = '<span style="background:#fef3c7;color:#92400e;border:1px solid #fde68a;padding:3px 8px;border-radius:5px;font-size:10.5px;font-weight:800;display:inline-flex;align-items:center;gap:4px;"><i class="fa fa-pencil"></i> Manual Grading (' + q.points + ' pts)</span>';
          cardBorder = '#e2e8f0';
          cardLeftBorder = '4px solid #f59e0b';
        } else if(q.is_correct){
          statusBadge = '<span style="background:#dcfce7;color:#15803d;border:1px solid #86efac;padding:3px 8px;border-radius:5px;font-size:10.5px;font-weight:800;display:inline-flex;align-items:center;gap:4px;"><i class="fa fa-check-circle" style="color:#16a34a;font-size:12px;"></i> CORRECT (+' + (q.earned_points !== undefined ? q.earned_points : q.points) + '/' + q.points + ' pts)</span>';
          cardBorder = '#86efac';
          cardLeftBorder = '4px solid #22c55e';
        } else {
          var earnedDisplay = (q.earned_points !== undefined && q.earned_points > 0) ? (q.earned_points + '/' + q.points + ' pts') : ('0/' + q.points + ' pts');
          statusBadge = '<span style="background:#fee2e2;color:#991b1b;border:1px solid #fca5a5;padding:3px 8px;border-radius:5px;font-size:10.5px;font-weight:800;display:inline-flex;align-items:center;gap:4px;"><i class="fa fa-times-circle" style="color:#dc2626;font-size:12px;"></i> WRONG (' + earnedDisplay + ')</span>';
          cardBorder = '#fca5a5';
          cardLeftBorder = '4px solid #ef4444';
        }

        var topicTag = (q.topic && q.topic !== 'General') ? '<span style="background:#e0f2fe;color:#0369a1;padding:2px 6px;border-radius:4px;font-size:9.5px;font-weight:700;"><i class="fa fa-tag"></i> ' + escapeCqHtml(q.topic) + '</span>' : '';

        html += '<div id="cvQuestionCard_' + q.id + '" style="background:#fff;border:1px solid ' + cardBorder + ';border-left:' + cardLeftBorder + ';border-radius:10px;padding:12px 14px;margin-bottom:10px;box-shadow:0 1px 2px rgba(0,0,0,0.02);">'
          + '<div style="display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:6px;flex-wrap:wrap;">'
          + '<div style="display:flex;align-items:center;gap:5px;">'
          + '<span style="background:#f1f5f9;color:#0f172a;padding:2px 6px;border-radius:5px;font-size:10.5px;font-weight:800;">#' + (i + 1) + '</span>'
          + '<span style="background:' + typeBg + ';color:' + typeClr + ';padding:2px 6px;border-radius:4px;font-size:9.5px;font-weight:800;text-transform:uppercase;">' + typeLabel + '</span>'
          + topicTag
          + '</div>'
          + '<div id="cvStatusBadge_' + q.id + '">' + statusBadge + '</div>'
          + '</div>'
          + '<div style="font-size:13px;font-weight:700;color:#0f172a;line-height:1.35;margin-bottom:8px;">' + escapeCqHtml(q.question_text) + '</div>';

        // Render answers based on question type
        // 1. MULTIPLE CHOICE
        if(q.question_type === 'multiple_choice' && ((q.options && q.options.length) || (q.options_data && q.options_data.length))){
          var optsList = (q.options && q.options.length) ? q.options : q.options_data.map(function(o){ return (typeof o === 'object' && o.text) ? o.text : String(o); });
          var optDataList = q.options_data || [];
          var corrOptIds = Array.isArray(q.correct_option_ids) ? q.correct_option_ids : [];

          // Unpack raw given answer
          var rawG = q.given_answer;
          if(Array.isArray(rawG)){
            rawG = rawG.length > 0 ? rawG[0] : '';
          } else if(rawG && typeof rawG === 'object'){
            var oVals = Object.values(rawG);
            rawG = oVals.length > 0 ? oVals[0] : '';
          } else if(typeof rawG === 'string' && (rawG.trim().startsWith('[') || rawG.trim().startsWith('{'))){
            try {
              var p = JSON.parse(rawG.trim());
              if(Array.isArray(p)) rawG = p.length > 0 ? p[0] : '';
              else if(p && typeof p === 'object'){ var pv = Object.values(p); rawG = pv.length > 0 ? pv[0] : ''; }
            } catch(e){}
          }

          var rawGStr = (rawG !== undefined && rawG !== null) ? String(rawG).trim() : '';
          var hasStudentAnswer = (rawGStr !== '');
          var resGiven = normalizeChoice(rawGStr, optsList, optDataList);
          var resCorr  = normalizeChoice(correct, optsList, optDataList);
          var cleanRawG = rawGStr.toLowerCase().replace(/^[a-zA-Z0-9][\.\)\:\-\s]+/i, '').trim();
          var cleanCorr = correct.toLowerCase().replace(/^[a-zA-Z0-9][\.\)\:\-\s]+/i, '').trim();

          var anyStudentPickMatched = false;

          html += '<div style="display:flex;flex-direction:column;gap:5px;margin-top:4px;">';
          optsList.forEach(function(opt, optIdx){
            var realOptId = (optDataList[optIdx] && optDataList[optIdx].id) ? String(optDataList[optIdx].id).trim() : ('opt-' + optIdx);
            var letter = String.fromCharCode(65 + optIdx);
            var optStr = String(opt).trim();
            var cleanOpt = optStr.toLowerCase().replace(/^[a-zA-Z0-9][\.\)\:\-\s]+/i, '').trim();

            var isStudentPick = false;
            if(hasStudentAnswer){
              if(resGiven.index === optIdx){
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

            var isCorrectPick = false;
            if(resCorr.index === optIdx){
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

            var bg = '#f8fafc', clr = '#334155', bdr = '1px solid #e2e8f0', tag = '';
            if(isStudentPick && isCorrectPick){
              bg = '#f0fdf4'; clr = '#14532d'; bdr = '1.5px solid #22c55e';
              tag = '<span style="margin-left:auto;font-size:10px;font-weight:800;color:#15803d;background:#dcfce7;border:1px solid #86efac;padding:2px 6px;border-radius:4px;"><i class="fa fa-check-circle"></i> Student Answer (Correct)</span>';
            } else if(isStudentPick && !isCorrectPick){
              bg = '#fef2f2'; clr = '#7f1d1d'; bdr = '1.5px solid #ef4444';
              tag = '<span style="margin-left:auto;font-size:10px;font-weight:800;color:#991b1b;background:#fee2e2;border:1px solid #fca5a5;padding:2px 6px;border-radius:4px;"><i class="fa fa-times-circle"></i> Student Answer (Wrong)</span>';
            } else if(isCorrectPick){
              bg = '#f0fdf4'; clr = '#15803d'; bdr = '1.5px dashed #22c55e';
              tag = '<span style="margin-left:auto;font-size:10px;font-weight:800;color:#15803d;background:#dcfce7;border:1px solid #86efac;padding:2px 6px;border-radius:4px;"><i class="fa fa-check"></i> Correct Answer</span>';
            }

            html += '<div style="padding:7px 12px;border-radius:6px;background:' + bg + ';color:' + clr + ';border:' + bdr + ';font-size:12.5px;display:flex;align-items:center;gap:6px;">'
              + '<strong style="width:20px;color:#0f172a;">' + letter + '.</strong> <span style="flex:1;">' + escapeCqHtml(opt) + '</span>' + tag
              + '</div>';
          });
          html += '</div>';

          if(!hasStudentAnswer){
            html += '<div style="margin-top:6px;padding:6px 10px;border-radius:6px;background:#fef2f2;border:1px solid #fecaca;color:#991b1b;font-size:11.5px;font-weight:700;display:flex;align-items:center;gap:6px;"><i class="fa fa-exclamation-circle"></i> Student did not answer this question (No answer submitted)</div>';
          } else if(!anyStudentPickMatched){
            html += '<div style="margin-top:6px;padding:6px 10px;border-radius:6px;background:#fffbeb;border:1px solid #fde68a;color:#92400e;font-size:11.5px;font-weight:700;display:flex;align-items:center;gap:6px;"><i class="fa fa-info-circle"></i> <strong>Student Submitted Answer:</strong> <span>' + escapeCqHtml(formattedGiven || rawGStr) + '</span></div>';
          }
        }
        // 2. MULTI-SELECT MULTIPLE CHOICE
        else if((q.question_type === 'multi_select' || q.question_type === 'multiple_answers') && ((q.options && q.options.length) || (q.options_data && q.options_data.length))){
          var optsList = (q.options && q.options.length) ? q.options : q.options_data.map(function(o){ return (typeof o === 'object' && o.text) ? o.text : String(o); });
          var optDataList = q.options_data || [];
          var corrOptIds = Array.isArray(q.correct_option_ids) ? q.correct_option_ids : [];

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
            } catch(e){ selArr = q.given_answer.split(',').map(function(s){ return s.trim(); }); }
          }
          var selArrLower = selArr.map(function(s){ return String(s).trim().toLowerCase(); });
          var hasSelections = selArr.length > 0;

          // If corrOptIds is empty, check comma-separated correct_answer (e.g. "A, C, D" or "Red, Blue")
          var parsedCorrIds = corrOptIds.slice();
          if(parsedCorrIds.length === 0 && correct){
            var cParts = correct.split(',').map(function(s){ return s.trim(); });
            cParts.forEach(function(cp){
              var nc = normalizeChoice(cp, optsList, optDataList);
              if(nc.index >= 0){
                var rId = (optDataList[nc.index] && optDataList[nc.index].id) ? optDataList[nc.index].id : ('opt-' + nc.index);
                if(parsedCorrIds.indexOf(rId) === -1) parsedCorrIds.push(rId);
              }
            });
          }

          html += '<div style="display:flex;flex-direction:column;gap:5px;margin-top:4px;">';
          optsList.forEach(function(opt, optIdx){
            var realOptId = (optDataList[optIdx] && optDataList[optIdx].id) ? String(optDataList[optIdx].id).trim() : ('opt-' + optIdx);
            var letter = String.fromCharCode(65 + optIdx);
            var optStr = String(opt).trim();
            var cleanOpt = optStr.toLowerCase().replace(/^[a-zA-Z0-9][\.\)\:\-\s]+/i, '').trim();

            var isStudentPick = hasSelections && (
              selArrLower.indexOf(realOptId.toLowerCase()) !== -1 ||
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

            var bg = '#f8fafc', clr = '#334155', bdr = '1px solid #e2e8f0', tag = '';
            if(isStudentPick && isCorrectPick){
              bg = '#f0fdf4'; clr = '#14532d'; bdr = '1.5px solid #22c55e';
              tag = '<span style="margin-left:auto;font-size:10px;font-weight:800;color:#15803d;background:#dcfce7;border:1px solid #86efac;padding:2px 6px;border-radius:4px;"><i class="fa fa-check-circle"></i> Student Selected (Correct)</span>';
            } else if(isStudentPick && !isCorrectPick){
              bg = '#fef2f2'; clr = '#7f1d1d'; bdr = '1.5px solid #ef4444';
              tag = '<span style="margin-left:auto;font-size:10px;font-weight:800;color:#991b1b;background:#fee2e2;border:1px solid #fca5a5;padding:2px 6px;border-radius:4px;"><i class="fa fa-times-circle"></i> Student Selected (Wrong)</span>';
            } else if(isCorrectPick){
              bg = '#f0fdf4'; clr = '#15803d'; bdr = '1.5px dashed #22c55e';
              tag = '<span style="margin-left:auto;font-size:10px;font-weight:800;color:#15803d;background:#dcfce7;border:1px solid #86efac;padding:2px 6px;border-radius:4px;"><i class="fa fa-check"></i> Expected Selection</span>';
            }

            html += '<div style="padding:7px 12px;border-radius:6px;background:' + bg + ';color:' + clr + ';border:' + bdr + ';font-size:12.5px;display:flex;align-items:center;gap:6px;">'
              + '<strong style="width:20px;color:#0f172a;">' + letter + '.</strong> <span style="flex:1;">' + escapeCqHtml(opt) + '</span>' + tag
              + '</div>';
          });
          html += '</div>';

          if(!hasSelections){
            html += '<div style="margin-top:6px;padding:6px 10px;border-radius:6px;background:#fef2f2;border:1px solid #fecaca;color:#991b1b;font-size:11.5px;font-weight:700;display:flex;align-items:center;gap:6px;"><i class="fa fa-exclamation-circle"></i> Student did not select any options (No answer submitted)</div>';
          }
        }
        // 3. TRUE / FALSE
        else if(q.question_type === 'true_false'){
          var tfOpts = ['True', 'False'];
          var normG = normalizeBool(q.given_answer);
          var normC = normalizeBool(correct);
          if(!normC && q.truth_value !== undefined && q.truth_value !== null){
            normC = (q.truth_value === 1 || q.truth_value === '1') ? 'true' : 'false';
          }
          var hasTfAnswer = (normG === 'true' || normG === 'false');

          html += '<div style="display:grid;grid-template-columns:repeat(auto-fit, minmax(130px, 1fr));gap:8px;margin-top:4px;">';
          tfOpts.forEach(function(opt){
            var key = opt.toLowerCase();
            var isStudentPick = (normG === key);
            var isCorrectPick = (normC === key);

            var bg = '#f8fafc', clr = '#334155', bdr = '1px solid #e2e8f0', tag = '';
            if(isStudentPick && isCorrectPick){
              bg = '#f0fdf4'; clr = '#14532d'; bdr = '1.5px solid #22c55e';
              tag = '<div style="font-size:10px;font-weight:800;color:#15803d;margin-top:2px;"><i class="fa fa-check-circle"></i> Student Answer (Correct)</div>';
            } else if(isStudentPick && !isCorrectPick){
              bg = '#fef2f2'; clr = '#7f1d1d'; bdr = '1.5px solid #ef4444';
              tag = '<div style="font-size:10px;font-weight:800;color:#991b1b;margin-top:2px;"><i class="fa fa-times-circle"></i> Student Answer (Wrong)</div>';
            } else if(isCorrectPick){
              bg = '#f0fdf4'; clr = '#15803d'; bdr = '1.5px dashed #22c55e';
              tag = '<div style="font-size:10px;font-weight:800;color:#15803d;margin-top:2px;"><i class="fa fa-check"></i> Correct Answer</div>';
            }

            html += '<div style="padding:8px 12px;border-radius:6px;background:' + bg + ';color:' + clr + ';border:' + bdr + ';text-align:center;">'
              + '<strong style="font-size:13px;display:block;">' + opt + '</strong>' + tag
              + '</div>';
          });
          html += '</div>';

          if(!hasTfAnswer){
            html += '<div style="margin-top:6px;padding:6px 10px;border-radius:6px;background:#fef2f2;border:1px solid #fecaca;color:#991b1b;font-size:11.5px;font-weight:700;display:flex;align-items:center;gap:6px;"><i class="fa fa-exclamation-circle"></i> Student did not answer this question (No answer submitted)</div>';
          }
        }
        // 4. MODIFIED TRUE / FALSE
        else if(q.question_type === 'modified_true_false'){
          var mtfGiven = formattedGiven;
          var hasMtfAnswer = (q.given_answer !== undefined && q.given_answer !== null && String(q.given_answer).trim() !== '');
          var mtfExpected = '';
          if(q.truth_value !== undefined && q.truth_value !== null){
            if(q.truth_value == 1) mtfExpected = 'True';
            else mtfExpected = 'False' + (q.correct_replacement ? (' — ' + q.correct_replacement) : '');
          } else {
            mtfExpected = correct || 'True';
          }

          html += '<div style="display:flex;flex-direction:column;gap:6px;margin-top:4px;">'
            + '<div style="background:' + (q.is_correct ? '#f0fdf4' : '#fef2f2') + ';border:1px solid ' + (q.is_correct ? '#86efac' : '#fca5a5') + ';color:' + (q.is_correct ? '#14532d' : '#7f1d1d') + ';padding:8px 12px;border-radius:6px;font-size:12.5px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:6px;">'
            + '<div><i class="fa ' + (q.is_correct ? 'fa-check-circle' : 'fa-times-circle') + '" style="color:' + (q.is_correct ? '#16a34a' : '#dc2626') + ';font-size:14px;margin-right:5px;"></i><strong>Student Answer:</strong> <span style="background:#fff;border:1px solid ' + (q.is_correct ? '#86efac' : '#fca5a5') + ';padding:2px 8px;border-radius:5px;font-weight:700;margin-left:4px;">' + (hasMtfAnswer ? escapeCqHtml(mtfGiven) : '<em style="color:#94a3b8;">(No answer submitted)</em>') + '</span></div>'
            + '<span style="background:' + (q.is_correct ? '#22c55e' : '#ef4444') + ';color:#fff;padding:2px 8px;border-radius:5px;font-size:10.5px;font-weight:800;">' + (q.is_correct ? 'CORRECT' : 'WRONG') + '</span>'
            + '</div>'
            + '<div style="background:#f0fdf4;border:1px solid #86efac;color:#15803d;padding:8px 12px;border-radius:6px;font-size:12.5px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:6px;">'
            + '<div><i class="fa fa-check-circle" style="color:#16a34a;font-size:14px;margin-right:5px;"></i><strong>Correct / Expected Answer:</strong> <span style="background:#fff;border:1px solid #86efac;padding:2px 8px;border-radius:5px;font-weight:700;color:#15803d;margin-left:4px;">' + escapeCqHtml(mtfExpected) + '</span></div>'
            + '<span style="background:#dcfce7;color:#15803d;border:1px solid #86efac;padding:2px 8px;border-radius:5px;font-size:10.5px;font-weight:800;"><i class="fa fa-check"></i> EXPECTED</span>'
            + '</div>'
            + '</div>';
        }
        // 5. MATCHING TYPE
        else if(q.question_type === 'matching' && q.matching_pairs && q.matching_pairs.length > 0){
          var pairs = q.matching_pairs || [];
          var givenMap = {};
          if(typeof q.given_answer === 'object' && q.given_answer !== null){
            givenMap = q.given_answer;
          } else if(typeof q.given_answer === 'string' && q.given_answer.trim()){
            try { givenMap = JSON.parse(q.given_answer.trim()); } catch(e){}
          }
          var hasMatchingAnswers = Object.keys(givenMap).length > 0;

          html += '<div style="display:flex;flex-direction:column;gap:6px;margin-top:6px;">';
          pairs.forEach(function(p, pIdx){
            var aId = p.col_a_id || ('a-' + (pIdx + 1));
            var cleanAId = String(aId).replace(/^a\-/i, '');
            var aText = p.col_a_text || ('Item ' + (pIdx + 1));
            var targetBId = p.col_b_id || '';
            var targetBText = p.col_b_text || ('Definition ' + (pIdx + 1));

            // Find what student chose
            var studentChosen = givenMap[aId] || givenMap[cleanAId] || givenMap[pIdx] || givenMap['pair_' + pIdx] || '';
            var cleanChosen = String(studentChosen).replace(/^b\-/i, '').trim();
            var cleanTargetB = String(targetBId).replace(/^b\-/i, '').trim();

            var isPairCorrect = (targetBId && studentChosen && (targetBId === studentChosen || cleanTargetB.toLowerCase() === cleanChosen.toLowerCase()));
            var hasPick = (studentChosen !== undefined && studentChosen !== null && String(studentChosen).trim() !== '');

            // Find definition text student chose
            var studentChosenText = cleanChosen;
            if(hasPick){
              var matchedPair = pairs.find(function(mp){ return (mp.col_b_id && mp.col_b_id === studentChosen) || (mp.col_b_text && mp.col_b_text.toLowerCase() === String(studentChosen).toLowerCase()); });
              if(matchedPair && matchedPair.col_b_text){
                studentChosenText = matchedPair.col_b_text;
              }
            }

            var pairBg = isPairCorrect ? '#f0fdf4' : (hasPick ? '#fef2f2' : '#f8fafc');
            var pairBorder = isPairCorrect ? '#86efac' : (hasPick ? '#fca5a5' : '#e2e8f0');

            html += '<div style="background:' + pairBg + ';border:1px solid ' + pairBorder + ';padding:8px 12px;border-radius:8px;font-size:12.5px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;">'
              + '<div><strong style="color:#0f172a;">' + (pIdx + 1) + '. ' + escapeCqHtml(aText) + '</strong></div>'
              + '<div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">'
              + '<span style="font-size:11px;color:#64748b;">Student:</span>'
              + '<span style="background:#fff;border:1px solid ' + pairBorder + ';padding:2px 8px;border-radius:5px;font-weight:700;color:' + (isPairCorrect ? '#15803d' : (hasPick ? '#991b1b' : '#64748b')) + ';">' + (hasPick ? escapeCqHtml(studentChosenText) : '(Blank)') + '</span>'
              + (isPairCorrect ? '<i class="fa fa-check-circle" style="color:#16a34a;"></i>' : (hasPick ? '<i class="fa fa-times-circle" style="color:#dc2626;"></i>' : ''))
              + (!isPairCorrect ? '<span style="font-size:11px;color:#15803d;background:#dcfce7;border:1px solid #86efac;padding:2px 8px;border-radius:5px;font-weight:700;margin-left:4px;">Expected: ' + escapeCqHtml(targetBText) + '</span>' : '')
              + '</div>'
              + '</div>';
          });
          html += '</div>';

          if(!hasMatchingAnswers){
            html += '<div style="margin-top:6px;padding:6px 10px;border-radius:6px;background:#fef2f2;border:1px solid #fecaca;color:#991b1b;font-size:11.5px;font-weight:700;display:flex;align-items:center;gap:6px;"><i class="fa fa-exclamation-circle"></i> Student did not answer any matching pairs</div>';
          }
        }
        // 6. ESSAY
        else if(q.question_type === 'essay'){
          var earnedVal = (q.earned_points !== undefined) ? q.earned_points : 0;
          var relPct = (q.relevance_pct !== undefined) ? q.relevance_pct : 0;
          var topicName = q.topic || 'Module Topic';
          var essayGivenText = (typeof q.given_answer === 'string') ? q.given_answer : (formattedGiven || '');

          html += '<div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:10px 12px;margin-top:6px;">'
            + '<div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:6px;margin-bottom:8px;">'
            + '<div style="display:flex;align-items:center;gap:5px;flex-wrap:wrap;">'
            + '<span style="background:#e0f2fe;color:#0369a1;border:1px solid #bae6fd;padding:2px 8px;border-radius:5px;font-size:10.5px;font-weight:700;"><i class="fa fa-book"></i> Module Topic: <strong>' + escapeCqHtml(topicName) + '</strong></span>'
            + '<span style="background:#dcfce7;color:#15803d;border:1px solid #86efac;padding:2px 8px;border-radius:5px;font-size:10.5px;font-weight:800;"><i class="fa fa-link"></i> Topic Connection: <strong>' + relPct + '%</strong></span>'
            + '</div>'
            + '<span style="color:#64748b;font-size:10.5px;font-weight:600;"><i class="fa fa-info-circle"></i> Baseline score from topic connection</span>'
            + '</div>'
            + '<div style="font-weight:700;margin-bottom:4px;color:#1e293b;font-size:11.5px;"><i class="fa fa-pencil" style="margin-right:5px;color:#7c3aed;"></i> Student Written Response:</div>'
            + '<div style="background:#fff;border:1px solid #cbd5e1;padding:8px 12px;border-radius:6px;white-space:pre-wrap;color:#0f172a;font-size:12.5px;line-height:1.5;min-height:42px;">' + (essayGivenText ? escapeCqHtml(essayGivenText) : '<em style="color:#94a3b8;">(No response provided)</em>') + '</div>'
            + '<div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;background:#fff;border:1px solid #cbd5e1;padding:8px 12px;border-radius:6px;margin-top:8px;box-shadow:0 1px 2px rgba(0,0,0,0.02);">'
            + '<div style="display:flex;align-items:center;gap:6px;">'
            + '<span style="font-weight:800;font-size:12px;color:#1e293b;"><i class="fa fa-edit" style="color:#7c3aed;"></i> Teacher Essay Score:</span>'
            + '<input type="number" id="essay_input_' + q.id + '" value="' + earnedVal + '" min="0" max="' + q.points + '" step="0.5" placeholder="0" style="width:65px;padding:4px 6px;border:1.5px solid #7c3aed;border-radius:5px;font-weight:800;font-size:13px;text-align:center;background:#f8fafc;color:#0f172a;">'
            + '<span style="font-size:12px;font-weight:700;color:#64748b;">/ ' + q.points + ' pts</span>'
            + '</div>'
            + '<button type="button" id="btn_save_essay_' + q.id + '" onclick="saveTeacherEssayScore(' + (r.quiz_id || quizId) + ', \'' + escapeCqHtml(studentCode) + '\', ' + q.id + ')" style="border-radius:5px;font-weight:700;padding:5px 14px;background:linear-gradient(135deg,#7c3aed,#6d28d9);color:#fff;border:none;box-shadow:0 2px 4px rgba(124,58,237,0.25);display:inline-flex;align-items:center;gap:5px;cursor:pointer;font-size:11.5px;">'
            + '<i class="fa fa-save"></i> Save Score'
            + '</button>'
            + '</div>'
            + '</div>';
        }
        // 7. IDENTIFICATION / ENUMERATION / OTHER
        else {
          var hasAns = (q.given_answer !== undefined && q.given_answer !== null && String(q.given_answer).trim() !== '');
          if(q.is_correct === true){
            html += '<div style="background:#f0fdf4;border:1px solid #22c55e;color:#15803d;padding:8px 12px;border-radius:6px;font-size:12.5px;margin-top:4px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:6px;">'
              + '<div><i class="fa fa-check-circle" style="color:#16a34a;font-size:14px;margin-right:5px;"></i><strong style="color:#14532d;">Student Answer:</strong> <span style="background:#fff;border:1px solid #86efac;padding:2px 8px;border-radius:5px;color:#15803d;font-weight:700;margin-left:4px;">' + (hasAns ? escapeCqHtml(formattedGiven) : '<em style="color:#94a3b8;">(No answer submitted)</em>') + '</span></div>'
              + '<span style="background:#22c55e;color:#fff;padding:2px 8px;border-radius:5px;font-size:10.5px;font-weight:800;"><i class="fa fa-check"></i> CORRECT</span>'
              + '</div>';
          } else {
            html += '<div style="display:flex;flex-direction:column;gap:5px;margin-top:4px;">'
              + '<div style="background:#fef2f2;border:1px solid #ef4444;color:#991b1b;padding:8px 12px;border-radius:6px;font-size:12.5px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:6px;">'
              + '<div><i class="fa fa-times-circle" style="color:#dc2626;font-size:14px;margin-right:5px;"></i><strong style="color:#7f1d1d;">Student Answer:</strong> <span style="background:#fff;border:1px solid #fca5a5;padding:2px 8px;border-radius:5px;color:#991b1b;font-weight:700;margin-left:4px;">' + (hasAns ? escapeCqHtml(formattedGiven) : '<em style="color:#94a3b8;">(No answer submitted)</em>') + '</span></div>'
              + '<span style="background:#ef4444;color:#fff;padding:2px 8px;border-radius:5px;font-size:10.5px;font-weight:800;"><i class="fa fa-times"></i> WRONG</span>'
              + '</div>'
              + (correct ? ('<div style="background:#f0fdf4;border:1px solid #22c55e;color:#15803d;padding:8px 12px;border-radius:6px;font-size:12.5px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:6px;">'
              + '<div><i class="fa fa-check-circle" style="color:#16a34a;font-size:14px;margin-right:5px;"></i><strong style="color:#14532d;">Correct / Expected Answer:</strong> <span style="background:#fff;border:1px solid #86efac;padding:2px 8px;border-radius:5px;color:#15803d;font-weight:700;margin-left:4px;">' + escapeCqHtml(correct) + '</span></div>'
              + '<span style="background:#dcfce7;color:#15803d;border:1px solid #86efac;padding:2px 8px;border-radius:5px;font-size:10.5px;font-weight:800;"><i class="fa fa-check"></i> CORRECT ANSWER</span>'
              + '</div>') : '')
              + '</div>';
          }
        }

        var halfPoints = Math.round((q.points / 2.0) * 10) / 10;
        var curScore = (q.earned_points !== undefined) ? q.earned_points : (q.is_correct ? q.points : 0);

        var adjustBarHtml = '<div id="cvAdjustBar_' + q.id + '" style="margin-top:10px;padding:8px 12px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;">'
          + '<div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">'
          + '<span style="font-size:11.5px;font-weight:700;color:#334155;display:flex;align-items:center;gap:4px;"><i class="fa fa-sliders" style="color:#6366f1;"></i> Adjust Points:</span>'
          + '<button type="button" onclick="quickAdjustScoreClassView(' + (r.submission_id || 0) + ',' + q.id + ',' + (r.quiz_id || quizId) + ',\'' + escapeCqAttr(studentCode) + '\',' + q.points + ',' + q.points + ')" style="background:#16a34a;color:#fff;border:none;border-radius:5px;padding:3px 8px;font-size:11px;font-weight:700;cursor:pointer;display:inline-flex;align-items:center;gap:3px;box-shadow:0 1px 2px rgba(22,163,74,0.2);" title="Mark Correct (Full Points)"><i class="fa fa-check"></i> Correct (+' + q.points + ' pts)</button>'
          + (q.points > 1 ? ('<button type="button" onclick="quickAdjustScoreClassView(' + (r.submission_id || 0) + ',' + q.id + ',' + (r.quiz_id || quizId) + ',\'' + escapeCqAttr(studentCode) + '\',' + halfPoints + ',' + q.points + ')" style="background:#eab308;color:#fff;border:none;border-radius:5px;padding:3px 8px;font-size:11px;font-weight:700;cursor:pointer;display:inline-flex;align-items:center;gap:3px;box-shadow:0 1px 2px rgba(234,179,8,0.2);" title="Mark Half Points"><i class="fa fa-adjust"></i> Half (' + halfPoints + ' pts)</button>') : '')
          + '<button type="button" onclick="quickAdjustScoreClassView(' + (r.submission_id || 0) + ',' + q.id + ',' + (r.quiz_id || quizId) + ',\'' + escapeCqAttr(studentCode) + '\',0,' + q.points + ')" style="background:#dc2626;color:#fff;border:none;border-radius:5px;padding:3px 8px;font-size:11px;font-weight:700;cursor:pointer;display:inline-flex;align-items:center;gap:3px;box-shadow:0 1px 2px rgba(220,38,38,0.2);" title="Mark Wrong (0 Points)"><i class="fa fa-times"></i> Wrong (0 pts)</button>'
          + '</div>'
          + '<div style="display:flex;align-items:center;gap:5px;">'
          + '<span style="font-size:11px;color:#64748b;font-weight:600;">Custom:</span>'
          + '<input type="number" id="cvCustomScore_' + q.id + '" value="' + curScore + '" min="0" max="' + q.points + '" step="0.5" style="width:55px;padding:3px 5px;border:1.5px solid #cbd5e1;border-radius:5px;font-size:11.5px;font-weight:800;text-align:center;background:#fff;color:#0f172a;">'
          + '<span style="font-size:11px;font-weight:700;color:#64748b;">/ ' + q.points + ' pts</span>'
          + '<button type="button" id="cvBtnCustomScore_' + q.id + '" onclick="saveCustomScoreClassView(' + (r.submission_id || 0) + ',' + q.id + ',' + (r.quiz_id || quizId) + ',\'' + escapeCqAttr(studentCode) + '\',' + q.points + ')" style="background:#4f46e5;color:#fff;border:none;border-radius:5px;padding:3px 8px;font-size:11px;font-weight:700;cursor:pointer;display:inline-flex;align-items:center;gap:3px;box-shadow:0 1px 2px rgba(79,70,229,0.2);"><i class="fa fa-save"></i> Set</button>'
          + '</div>'
          + '</div>';

        html += adjustBarHtml;
        html += '</div>';
      });
    }

    document.getElementById('answersModalTitle').innerHTML = '<i class="fa fa-list-alt" style="color:#a5b4fc;"></i> ' + escapeCqHtml(r.student_name || 'Student') + ' &bull; Quiz Answers Review';
    document.getElementById('answersModalBody').innerHTML = html;
  }).fail(function(xhr, status, err){
    document.getElementById('answersModalBody').innerHTML = '<div style="padding:30px;text-align:center;color:#ef4444;"><i class="fa fa-exclamation-triangle fa-2x"></i><p style="margin-top:8px;">Failed to load student answers. (' + (err || status) + ')</p></div>';
  });
}

function quickAdjustScoreClassView(subId, qId, quizId, studentCode, scoreVal, maxPts){
  var inp = document.getElementById('cvCustomScore_' + qId);
  if(inp) inp.value = scoreVal;
  saveCustomScoreClassView(subId, qId, quizId, studentCode, maxPts);
}

function saveCustomScoreClassView(subId, qId, quizId, studentCode, maxPts){
  var inp = document.getElementById('cvCustomScore_' + qId);
  var btn = document.getElementById('cvBtnCustomScore_' + qId);
  var scoreVal = inp ? parseFloat(inp.value) : 0;
  if(isNaN(scoreVal) || scoreVal < 0) scoreVal = 0;
  if(scoreVal > maxPts) scoreVal = maxPts;

  var origHtml = btn ? btn.innerHTML : '';
  if(btn){
    btn.disabled = true;
    btn.innerHTML = '<i class="fa fa-spinner fa-spin"></i>';
  }

  $.ajax({
    url: CLASSWORK_DATA_URL,
    type: 'POST',
    data: {
      action: 'override_question_grade',
      quiz_id: quizId,
      student_code: studentCode,
      submission_id: subId,
      question_id: qId,
      teacher_score: scoreVal,
      score: scoreVal
    },
    dataType: 'text'
  }).done(function(rawText){
    var res;
    try {
      var jsonStart = rawText.indexOf('{');
      var jsonEnd = rawText.lastIndexOf('}');
      if(jsonStart !== -1 && jsonEnd !== -1){
        res = JSON.parse(rawText.substring(jsonStart, jsonEnd + 1));
      } else {
        res = JSON.parse(rawText.trim());
      }
    } catch(e){
      res = null;
    }

    if(btn){
      btn.disabled = false;
      btn.innerHTML = '<i class="fa fa-check"></i>';
      btn.style.background = '#16a34a';
      setTimeout(function(){
        btn.innerHTML = origHtml || '<i class="fa fa-save"></i> Set';
        btn.style.background = '#4f46e5';
      }, 1500);
    }

    if(res && res.success){
      var isCorr = res.is_correct;
      var earned = res.teacher_score !== undefined ? res.teacher_score : (res.earned_points !== undefined ? res.earned_points : scoreVal);
      var cardBorder = isCorr ? '#86efac' : (earned > 0 ? '#fde68a' : '#fca5a5');
      var cardLeftBorder = isCorr ? '4px solid #22c55e' : (earned > 0 ? '4px solid #f59e0b' : '4px solid #ef4444');

      var card = document.getElementById('cvQuestionCard_' + qId);
      if(card){
        card.style.border = '1px solid ' + cardBorder;
        card.style.borderLeft = cardLeftBorder;
      }

      var badgeEl = document.getElementById('cvStatusBadge_' + qId);
      if(badgeEl){
        var badgeHtml = '';
        if(isCorr){
          badgeHtml = '<span style="background:#dcfce7;color:#15803d;border:1px solid #86efac;padding:3px 8px;border-radius:5px;font-size:10.5px;font-weight:800;display:inline-flex;align-items:center;gap:4px;"><i class="fa fa-check-circle" style="color:#16a34a;font-size:12px;"></i> CORRECT (+' + earned + '/' + maxPts + ' pts)</span>';
        } else if(earned > 0){
          badgeHtml = '<span style="background:#fef3c7;color:#92400e;border:1px solid #fde68a;padding:3px 8px;border-radius:5px;font-size:10.5px;font-weight:800;display:inline-flex;align-items:center;gap:4px;"><i class="fa fa-adjust" style="color:#d97706;font-size:12px;"></i> PARTIAL (+' + earned + '/' + maxPts + ' pts)</span>';
        } else {
          badgeHtml = '<span style="background:#fee2e2;color:#991b1b;border:1px solid #fca5a5;padding:3px 8px;border-radius:5px;font-size:10.5px;font-weight:800;display:inline-flex;align-items:center;gap:4px;"><i class="fa fa-times-circle" style="color:#dc2626;font-size:12px;"></i> WRONG (0/' + maxPts + ' pts)</span>';
        }
        badgeEl.innerHTML = badgeHtml;
      }

      // Update header score displays
      var scoreEl = document.getElementById('saTopScore');
      var pctEl = document.getElementById('saTopPct');
      if(scoreEl && res.new_score !== undefined) scoreEl.textContent = res.new_score + ' / ' + res.total_points;
      if(pctEl && res.percentage !== undefined) pctEl.textContent = res.percentage + '%';

      var cBadge = document.getElementById('saTopCorrectBadge');
      var wBadge = document.getElementById('saTopWrongBadge');
      if(cBadge && res.correct_count !== undefined) cBadge.innerHTML = '<i class="fa fa-check"></i> ' + res.correct_count;
      if(wBadge && res.wrong_count !== undefined) wBadge.innerHTML = '<i class="fa fa-times"></i> ' + res.wrong_count;
    } else {
      alert(res && res.msg ? res.msg : 'Failed to save question score.');
    }
  }).fail(function(xhr, status, err){
    if(btn){
      btn.disabled = false;
      btn.innerHTML = origHtml || '<i class="fa fa-save"></i> Set';
    }
    alert('Error saving score: ' + (err || status));
  });
}

function saveTeacherEssayScore(quizId, studentCode, questionId){
  var input = document.getElementById('essay_input_' + questionId);
  var btn = document.getElementById('btn_save_essay_' + questionId);
  var scoreVal = input ? parseFloat(input.value) : 0;
  if(isNaN(scoreVal) || scoreVal < 0) scoreVal = 0;

  if(btn){
    btn.disabled = true;
    btn.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Saving...';
  }

  var postUrl = CLASSWORK_DATA_URL;

  $.post(postUrl, {
    action: 'save_essay_score',
    quiz_id: quizId,
    student_code: studentCode,
    question_id: questionId,
    score: scoreVal
  }, function(res){
    if(typeof res === 'string'){ try { res = JSON.parse(res.trim()); } catch(e){} }
    if(btn){
      btn.disabled = false;
      btn.innerHTML = '<i class="fa fa-check"></i> Saved!';
      setTimeout(function(){
        btn.innerHTML = '<i class="fa fa-save"></i> Save Score';
      }, 1800);
    }
    if(res && res.success){
      var scoreEl = document.getElementById('saTopScore');
      var pctEl = document.getElementById('saTopPct');
      if(scoreEl) scoreEl.textContent = res.new_score + ' / ' + res.total_points;
      if(pctEl) pctEl.textContent = res.percentage + '%';
    } else {
      alert(res && res.msg ? res.msg : 'Failed to save essay score.');
    }
  }, 'json').fail(function(xhr, status, err){
    if(btn){
      btn.disabled = false;
      btn.innerHTML = '<i class="fa fa-save"></i> Save Score';
    }
    alert('Error saving score: ' + (err || status));
  });
}
<?php endif; ?>

<?php if(!$isTeacher): ?>
// ── Helper to escape HTML safely in student modals ──────────────────────────
function escapeSubHtml(s){
  return String(s || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}

// ── Submit Assignment (First Time) ──────────────────────────────────────────
function submitAssignment(id, title){
  document.getElementById('submitAssignId').value = id;
  document.getElementById('submitAssignTitle').innerHTML = '<i class="fa fa-upload"></i> Submit: ' + escapeSubHtml(title);
  document.getElementById('submitRemarks').value = '';
  document.getElementById('submitFile').value = '';
  document.getElementById('submitFileChosen').style.display = 'none';
  document.getElementById('submitChangeNotice').style.display = 'none';
  document.getElementById('currentAttachedFileBox').style.display = 'none';
  document.getElementById('btnSubmitAssignText').textContent = 'Submit';
  document.getElementById('attachFilePrompt').textContent = 'Click to attach a file';
  document.getElementById('submitAssignAlert').style.display = 'none';
  openModal('submitAssignModal');
}

// ── Change / Update Assignment (Before Due Date) ────────────────────────────
function changeAssignment(id, title){
  document.getElementById('submitAssignId').value = id;
  document.getElementById('submitAssignTitle').innerHTML = '<i class="fa fa-pencil"></i> Change Submission: ' + escapeSubHtml(title);
  document.getElementById('submitRemarks').value = '';
  document.getElementById('submitFile').value = '';
  document.getElementById('submitFileChosen').style.display = 'none';
  document.getElementById('submitChangeNotice').style.display = 'block';
  document.getElementById('btnSubmitAssignText').textContent = 'Save Changes';
  document.getElementById('attachFilePrompt').textContent = 'Click to choose replacement file (optional)';
  document.getElementById('submitAssignAlert').style.display = 'none';

  // Fetch current submission details to pre-populate form
  $.get(ASSIGNMENT_HANDLER_URL, { action: 'get_my_submission', assignment_id: id }, function(res){
    if(res.success && res.submission){
      var sub = res.submission;
      if(!sub.can_change){
        alert('Due date has passed. This assignment submission is now locked.');
        return;
      }
      document.getElementById('submitRemarks').value = sub.remarks || '';
      if(sub.original_name){
        document.getElementById('currentAttachedFileName').textContent = sub.original_name;
        document.getElementById('currentAttachedFileSize').textContent = sub.file_size_formatted || '';
        document.getElementById('currentAttachedFileBox').style.display = 'block';
      } else {
        document.getElementById('currentAttachedFileBox').style.display = 'none';
      }
      closeModal('viewMySubmissionModal');
      openModal('submitAssignModal');
    } else {
      alert(res.msg || 'Could not load existing submission details.');
    }
  }, 'json').fail(function(){
    openModal('submitAssignModal');
  });
}

// ── View My Submitted Assignment ───────────────────────────────────────────
function viewMyAssignmentSubmission(id, title){
  document.getElementById('viewMySubTitle').innerHTML = '<i class="fa fa-file-text-o"></i> My Submission: ' + escapeSubHtml(title);
  document.getElementById('viewMySubBody').innerHTML = '<div style="text-align:center;padding:24px 0;"><i class="fa fa-spinner fa-spin" style="font-size:24px;color:#0284c7;"></i> Loading submission...</div>';
  document.getElementById('btnChangeFromView').style.display = 'none';
  openModal('viewMySubmissionModal');

  $.get(ASSIGNMENT_HANDLER_URL, { action: 'get_my_submission', assignment_id: id }, function(res){
    if(res.success && res.submission){
      var sub = res.submission;
      var statusHtml = '';
      if(sub.grade !== null){
        statusHtml = '<span class="status-pill status-graded" style="font-size:12px;"><i class="fa fa-check"></i> Graded: <strong>' + sub.grade + '/' + sub.points + ' pts</strong></span>';
      } else {
        statusHtml = '<span class="status-pill status-submitted" style="font-size:12px;"><i class="fa fa-check"></i> Submitted</span>';
      }

      var dueStatusHtml = '';
      if(!sub.is_due){
        dueStatusHtml = '<span class="status-pill" style="background:#ecfdf5;color:#047857;border:1px solid #a7f3d0;font-size:11px;"><i class="fa fa-clock-o"></i> Due Date: ' + (sub.due_date_formatted || 'Open') + ' (Changes Allowed)</span>';
      } else {
        dueStatusHtml = '<span class="status-pill status-closed" style="font-size:11px;"><i class="fa fa-lock"></i> Due Date Passed: ' + (sub.due_date_formatted || 'Past Due') + ' (Locked)</span>';
      }

      var fileHtml = '';
      if(sub.file_name){
        fileHtml = '<div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:12px 16px;margin:12px 0;">' +
          '<div style="font-size:11px;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:0.5px;margin-bottom:8px;">Submitted File</div>' +
          '<div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">' +
            '<div style="display:flex;align-items:center;gap:10px;min-width:0;">' +
              '<i class="fa fa-paperclip" style="color:#0284c7;font-size:18px;"></i>' +
              '<div>' +
                '<div style="font-size:13px;font-weight:700;color:#0f172a;word-break:break-all;">' + escapeSubHtml(sub.original_name || sub.file_name) + '</div>' +
                (sub.file_size_formatted ? '<div style="font-size:11px;color:#64748b;">' + sub.file_size_formatted + '</div>' : '') +
              '</div>' +
            '</div>' +
            '<div style="display:flex;align-items:center;gap:8px;">' +
              '<a href="' + sub.download_url + '" class="btn-accent btn-accent-sm" style="background:#0284c7;color:#fff;text-decoration:none;padding:6px 12px;border-radius:8px;font-size:12px;display:inline-flex;align-items:center;gap:5px;"><i class="fa fa-download"></i> Download</a>' +
              '<a href="' + sub.view_url + '" target="_blank" class="btn-accent btn-accent-sm" style="background:#059669;color:#fff;text-decoration:none;padding:6px 12px;border-radius:8px;font-size:12px;display:inline-flex;align-items:center;gap:5px;"><i class="fa fa-external-link"></i> View Online</a>' +
            '</div>' +
          '</div>' +
        '</div>';
      } else {
        fileHtml = '<div style="padding:12px 14px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;margin:12px 0;font-size:12.5px;color:#94a3b8;font-style:italic;"><i class="fa fa-info-circle"></i> No file attached (text notes only).</div>';
      }

      var remarksHtml = '';
      if(sub.remarks){
        remarksHtml = '<div style="margin-top:12px;">' +
          '<div style="font-size:11px;font-weight:700;color:#64748b;text-transform:uppercase;letter-spacing:0.5px;margin-bottom:6px;">Your Notes / Remarks</div>' +
          '<div style="background:#ffffff;border:1px solid #e2e8f0;border-radius:10px;padding:12px 14px;font-size:13px;color:#334155;white-space:pre-wrap;line-height:1.5;">' + escapeSubHtml(sub.remarks) + '</div>' +
        '</div>';
      }

      var bodyHtml = '<div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:12px;">' +
          statusHtml + dueStatusHtml +
        '</div>' +
        '<div style="font-size:12.5px;color:#64748b;margin-bottom:12px;"><i class="fa fa-calendar-check-o"></i> Submitted on: <strong>' + (sub.submitted_at_formatted || 'N/A') + '</strong></div>' +
        fileHtml +
        remarksHtml;

      document.getElementById('viewMySubBody').innerHTML = bodyHtml;

      // If student is allowed to change (due date has not passed)
      var changeBtn = document.getElementById('btnChangeFromView');
      if(sub.can_change){
        changeBtn.style.display = 'inline-flex';
        changeBtn.onclick = function(){
          changeAssignment(id, title);
        };
      } else {
        changeBtn.style.display = 'none';
      }
    } else {
      document.getElementById('viewMySubBody').innerHTML = '<div style="padding:20px;text-align:center;color:#ef4444;"><i class="fa fa-exclamation-circle"></i> ' + escapeSubHtml(res.msg || 'Could not load submission.') + '</div>';
    }
  }, 'json').fail(function(){
    document.getElementById('viewMySubBody').innerHTML = '<div style="padding:20px;text-align:center;color:#ef4444;"><i class="fa fa-exclamation-circle"></i> Failed to connect to server.</div>';
  });
}

document.getElementById('submitFile').addEventListener('change', function(){
  if(this.files.length){ 
    document.getElementById('submitFileChosen').textContent = this.files[0].name; 
    document.getElementById('submitFileChosen').style.display = 'block'; 
  }
});

document.getElementById('btnSubmitAssign').addEventListener('click', function(){
  var id = document.getElementById('submitAssignId').value;
  var fd = new FormData();
  fd.append('action', 'submit'); 
  fd.append('assignment_id', id);
  fd.append('remarks', document.getElementById('submitRemarks').value);
  var fi = document.getElementById('submitFile');
  if(fi.files.length) fd.append('file', fi.files[0]);
  
  this.disabled = true; 
  this.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Submitting...';
  var btn = this;
  var xhr = new XMLHttpRequest(); 
  xhr.open('POST', ASSIGNMENT_HANDLER_URL);
  xhr.onload = function(){ 
    btn.disabled = false; 
    btn.innerHTML = '<i class="fa fa-upload"></i> <span id="btnSubmitAssignText">' + (document.getElementById('btnSubmitAssignText') ? document.getElementById('btnSubmitAssignText').textContent : 'Submit') + '</span>';
    try { 
      var r = JSON.parse(xhr.responseText); 
      if(r.success){ 
        showAlert('submitAssignAlert', 'success', r.msg); 
        setTimeout(function(){ location.reload(); }, 1000); 
      } else {
        showAlert('submitAssignAlert', 'danger', r.msg); 
      }
    } catch(e){ 
      showAlert('submitAssignAlert', 'danger', 'Error processing request.'); 
    } 
  };
  xhr.onerror = function(){
    btn.disabled = false;
    showAlert('submitAssignAlert', 'danger', 'Network error. Please try again.');
  };
  xhr.send(fd);
});

// ── Take Quiz & Anti-Cheat Engine (Students Only) ───────────────────────────
var _quizId=null, _timerInterval=null, _quizAnswers={}, _quizTotal=0;
var _tabSwitches=0, _fsExits=0, _proctoringActive=false;
var _lastViolationTime=0;
var _confirmModalOpen = false;
var _isSubmitting = false;
var _studentName = <?php echo json_encode(trim($user['first_name'] . ' ' . $user['last_name'])); ?>;
var _studentCode = <?php echo json_encode(trim($user['user_code'])); ?>;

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
  // Debounce rapid dual triggers (e.g., blur + visibilitychange within 1.2s)
  if(now - _lastViolationTime < 1200){
    showBlurShield(reason, ((_tabSwitches || 0) + (_fsExits || 0)) >= 3);
    return;
  }
  _lastViolationTime = now;
  if(type !== 'fullscreen_exit'){
    _tabSwitches++;
  }

  var totalV = (_tabSwitches || 0) + (_fsExits || 0);

  var bar = document.getElementById('quizViolationBar');
  var txt = document.getElementById('quizViolationMsg');
  if(bar && txt){
    txt.innerHTML = '<i class="fa fa-exclamation-triangle"></i> <strong>Warning:</strong> ' + Math.min(totalV, 3) + ' of 3 allowed violations (' + escapeCqHtml(reason) + ') recorded!';
    bar.classList.add('show');
    bar.style.display = 'flex';
  }

  showBlurShield(reason, totalV >= 3);

  var postUrl = QUIZ_HANDLER_URL;
  $.post(postUrl, {
    action: 'log_violation',
    quiz_id: _quizId,
    type: type || 'tab_switch'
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
  }
}

function _onWindowBlur(){
  if(!_proctoringActive || _isSubmitting || _confirmModalOpen) return;
  clearClipboard();
  showBlurShield('Window focus lost! Alt-Tabbing, application switching, or screen capture tools are strictly prohibited.', false);
  recordViolation('Window focus lost! Alt-Tabbing, application switching, or screen capture tools are strictly prohibited', 'blur');
}

function _onFsChange(){
  if(!_proctoringActive || _isSubmitting || _confirmModalOpen) return;
  var isFs = !!(document.fullscreenElement || document.webkitFullscreenElement || document.mozFullScreenElement || document.msFullscreenElement);
  if(!isFs){
    _fsExits++;
    clearClipboard();
    var bar = document.getElementById('quizViolationBar');
    var txt = document.getElementById('quizViolationMsg');
    if(bar && txt){
      txt.innerHTML = '<i class="fa fa-exclamation-triangle"></i> <strong>Warning:</strong> Fullscreen exited (' + _fsExits + 'x)! Please maintain fullscreen.';
      bar.classList.add('show');
      bar.style.display = 'flex';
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

function startProctoring(initSwitches){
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
var _timerInterval = null, _heartbeatInt = null;

function stopProctoring(){
  _proctoringActive = false;

  document.body.classList.remove('proctoring-quiz');
  var modal = document.getElementById('takeQuizModal');
  if(modal) modal.classList.remove('proctor-active');

  hideBlurShield();

  if(_heartbeatInt) clearInterval(_heartbeatInt);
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
  var bar = document.getElementById('quizViolationBar');
  if(bar) bar.classList.remove('show');
}

function closeQuizModalDirect(shouldRedirect){
  if(shouldRedirect === undefined) shouldRedirect = true;
  var modal = document.getElementById('takeQuizModal');
  if(modal) modal.style.display = 'none';

  var bar = document.getElementById('quizViolationBar');
  if(bar) bar.classList.remove('show');

  var confModal = document.getElementById('quizConfirmSubmitModal');
  if(confModal) confModal.style.display = 'none';

  stopProctoring();
  if(_timerInterval) { clearInterval(_timerInterval); _timerInterval = null; }
  if(_heartbeatInt) { clearInterval(_heartbeatInt); _heartbeatInt = null; }

  _quizId = null;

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

function escapeCqHtml(str){ return (str||'').toString().replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#039;'); }
function escapeCqAttr(str){ return (str||'').toString().replace(/&/g,'&amp;').replace(/"/g,'&quot;').replace(/'/g,'&#039;'); }

function takeQuiz(id){
  _quizId=id; _quizAnswers={}; _quizTotal=0; _tabSwitches=0; _fsExits=0;
  var bodyEl = document.getElementById('takeQuizBody');
  var footEl = document.getElementById('takeQuizFoot');
  var timerEl = document.getElementById('quizTimer');
  var violEl = document.getElementById('quizViolationBar');

  if(bodyEl) bodyEl.innerHTML='<div style="text-align:center;padding:40px;color:#94a3b8;"><i class="fa fa-spinner fa-spin fa-2x"></i><p style="margin-top:12px;font-size:13px;">Loading quiz...</p></div>';
  if(footEl) footEl.style.display='none';
  if(timerEl) timerEl.style.display='none';
  if(violEl) violEl.classList.remove('show');
  openModal('takeQuizModal');

  // Immediately request fullscreen synchronously on click
  var docEl = document.documentElement;
  if(docEl.requestFullscreen) { docEl.requestFullscreen().catch(function(){}); }
  else if(docEl.webkitRequestFullscreen) { docEl.webkitRequestFullscreen(); }

  var postUrl = QUIZ_HANDLER_URL;

  if(_heartbeatInt) clearInterval(_heartbeatInt);
  _heartbeatInt = setInterval(function(){
    if(_quizId && document.getElementById('takeQuizModal') && document.getElementById('takeQuizModal').style.display === 'flex'){
      $.post(postUrl, { action: 'heartbeat', quiz_id: _quizId });
    }
  }, 10000);

  $.post(postUrl,{action:'get_questions',quiz_id:id},function(r){
    if(typeof r === 'string'){
      try { r = JSON.parse(r.trim()); } catch(e){ r = {success:false, msg:'Invalid quiz data'}; }
    }
    if(!r || !r.success){
      if(bodyEl) bodyEl.innerHTML='<div style="padding:32px;text-align:center;"><div style="width:60px;height:60px;border-radius:50%;background:#fef2f2;display:flex;align-items:center;justify-content:center;margin:0 auto 14px;"><i class="fa fa-exclamation-circle" style="color:#ef4444;font-size:24px;"></i></div><p style="color:#374151;font-weight:600;margin:0 0 4px;">'+(r && r.msg ? r.msg : 'Failed to load quiz')+'</p></div>';
      return;
    }

    if(r.already_submitted){
      var totalPts = parseFloat(r.total) || 0;
      var earnedScore = parseFloat(r.score) || 0;
      var pct = totalPts > 0 ? Math.round((earnedScore / totalPts) * 100) : 0;
      var grade, gclr, gbg;
      if(pct>=90){grade='A';gclr='#166534';gbg='#dcfce7';}
      else if(pct>=80){grade='B';gclr='#1d4ed8';gbg='#dbeafe';}
      else if(pct>=70){grade='C';gclr='#92400e';gbg='#fef3c7';}
      else if(pct>=60){grade='D';gclr='#c2410c';gbg='#ffedd5';}
      else{grade='F';gclr='#991b1b';gbg='#fee2e2';}

      var vBar = document.getElementById('quizViolationBar');
      if(vBar) vBar.classList.remove('show');

      var modalHead = document.querySelector('#takeQuizModal .cv-modal-head div');
      if(modalHead){
        modalHead.innerHTML = '<button class="cv-modal-x" style="background:none;border:none;color:#fff;font-size:24px;cursor:pointer;line-height:1;" onclick="closeQuizModalDirect()">&times;</button>';
      }

      if(bodyEl) bodyEl.innerHTML=
        '<div style="text-align:center;padding:36px 20px;max-width:620px;margin:0 auto;">'
        +'<div style="width:84px;height:84px;border-radius:50%;background:linear-gradient(135deg,#8b5cf6,#6d28d9);display:flex;align-items:center;justify-content:center;margin:0 auto 20px;box-shadow:0 8px 24px rgba(139,92,246,.35);">'
        +'<i class="fa fa-check" style="color:#fff;font-size:36px;"></i></div>'
        +'<h3 style="font-size:22px;font-weight:800;color:#0f172a;margin:0 0 6px;">Quiz Already Completed</h3>'
        +'<p style="font-size:13.5px;color:#64748b;margin:0 0 28px;">Your submission has been recorded in the class record.</p>'
        +'<div class="cl-grid-3" style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:14px;margin-bottom:28px;">'
        +'<div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:14px;padding:18px 12px;box-shadow:0 2px 8px rgba(0,0,0,.03);">'
        +'<div style="font-size:26px;font-weight:800;color:#0f172a;">'+earnedScore+'<span style="font-size:14px;color:#94a3b8;font-weight:400;"> / '+totalPts+'</span></div>'
        +'<div style="font-size:11.5px;color:#64748b;font-weight:600;margin-top:4px;text-transform:uppercase;letter-spacing:.5px;">Score</div></div>'
        +'<div style="background:#f8fafc;border:1px solid #e2e8f0;border-radius:14px;padding:18px 12px;box-shadow:0 2px 8px rgba(0,0,0,.03);">'
        +'<div style="font-size:26px;font-weight:800;color:#8b5cf6;">'+pct+'%</div>'
        +'<div style="font-size:11.5px;color:#64748b;font-weight:600;margin-top:4px;text-transform:uppercase;letter-spacing:.5px;">Percentage</div></div>'
        +'<div style="background:'+gbg+';border:1px solid '+gbg+';border-radius:14px;padding:18px 12px;box-shadow:0 2px 8px rgba(0,0,0,.03);">'
        +'<div style="font-size:26px;font-weight:800;color:'+gclr+';">'+grade+'</div>'
        +'<div style="font-size:11.5px;color:'+gclr+';font-weight:600;margin-top:4px;text-transform:uppercase;letter-spacing:.5px;">Grade</div></div>'
        +'</div>'
        +'<div style="display:flex;align-items:center;justify-content:center;gap:12px;">'
        +'<button type="button" onclick="closeQuizModalDirect()" style="padding:12px 28px;background:linear-gradient(135deg,#8b5cf6,#6d28d9);color:#fff;border:none;border-radius:10px;font-size:14px;font-weight:700;cursor:pointer;box-shadow:0 4px 14px rgba(139,92,246,.4);display:inline-flex;align-items:center;gap:8px;">'
        +'<i class="fa fa-times-circle"></i> Close & Return to Class</button>'
        +'</div>'
        +'</div>';
      if(footEl) footEl.style.display='none';
      return;
    }

    _quizTotal = (r.questions && r.questions.length) ? r.questions.length : 0;
    _quizAnswers = r.saved_answers || {};
    _tabSwitches = parseInt(r.tab_switches) || 0;

    var titleEl = document.getElementById('takeQuizTitle');
    if(titleEl) titleEl.innerHTML='<i class="fa fa-question-circle"></i> '+ escapeCqHtml(r.quiz ? r.quiz.title : 'Quiz');

    var html='';
    if(r.quiz && r.quiz.due_date){
      var d = new Date(r.quiz.due_date);
      var formattedDue = d.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric', hour: 'numeric', minute: '2-digit', hour12: true });
      html+='<div style="background:#fef2f2;border:1px solid #fca5a5;border-radius:10px;padding:10px 14px;margin-bottom:12px;font-size:12px;color:#991b1b;display:flex;align-items:center;gap:8px;">'
        +'<i class="fa fa-calendar-times-o" style="flex-shrink:0;"></i>'
        +'<span><strong>Expiration Deadline:</strong> '+formattedDue+' (Submissions not allowed after this time)</span>'
        +'</div>';
    }
    html+='<div style="background:#fef3c7;border:1px solid #fde68a;border-radius:10px;padding:10px 14px;margin-bottom:14px;font-size:12px;color:#92400e;display:flex;align-items:flex-start;gap:8px;">'
      +'<i class="fa fa-shield" style="margin-top:1px;flex-shrink:0;"></i>'
      +'<span><strong>Proctored Quiz</strong> — Maximum 3 violation attempts (tab switches / page reloads) allowed before auto-submission.</span>'
      +'</div>';
    html+='<div id="quizProgress" style="margin-bottom:16px;">'
      +'<div style="display:flex;justify-content:space-between;font-size:11px;color:#64748b;font-weight:600;margin-bottom:6px;">'
      +'<span id="progressLabel">0 / '+_quizTotal+' answered</span>'
      +'<span>'+_quizTotal+' question'+(_quizTotal!==1?'s':'')+'</span>'
      +'</div>'
      +'<div style="background:#e2e8f0;border-radius:99px;height:5px;overflow:hidden;">'
      +'<div id="progressFill" style="height:100%;border-radius:99px;width:0%;background:linear-gradient(90deg,#8b5cf6,#6d28d9);transition:width .3s;"></div>'
      +'</div></div>';

    if(r.quiz && r.quiz.instructions){
      html+='<div style="background:#f5f3ff;border:1px solid #e9d5ff;border-radius:10px;padding:12px 16px;margin-bottom:16px;font-size:13px;color:#374151;display:flex;gap:10px;align-items:flex-start;">'
        +'<i class="fa fa-info-circle" style="color:#8b5cf6;margin-top:1px;flex-shrink:0;"></i><span>'+escapeCqHtml(r.quiz.instructions)+'</span></div>';
    }

    if(r.questions && r.questions.length > 0){
      r.questions.forEach(function(q,i){
        var qtype = String(q.question_type || 'multiple_choice').toLowerCase();
        var savedVal = _quizAnswers[q.id];
        html+='<div class="quiz-q-block" id="qblock_'+q.id+'">'
          +'<div style="display:flex;align-items:flex-start;gap:10px;margin-bottom:8px;">'
          +'<span style="width:26px;height:26px;border-radius:7px;background:linear-gradient(135deg,#8b5cf6,#6d28d9);color:#fff;font-size:11px;font-weight:700;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0;">'+(i+1)+'</span>'
          +'<div style="flex:1;">'
          +'<div class="quiz-q-text">'+escapeCqHtml(q.question_text)+'</div>'
          +'<div class="quiz-q-pts"><i class="fa fa-star-o"></i> '+q.points+' point'+(q.points!==1?'s':'')+'</div>'
          +'</div></div>';

        var opts = Array.isArray(q.options) ? q.options : [];
        if(qtype === 'true_false' || qtype === 'tf' || qtype === 'boolean'){
          var isTrueSel = (savedVal === 'true');
          var isFalseSel = (savedVal === 'false');
          html+='<div class="quiz-tf">'
            +'<div class="quiz-opt '+(isTrueSel?'selected':'')+'" onclick="selectOpt(this,'+q.id+',\'true\')" data-qid="'+q.id+'" style="justify-content:center;gap:8px;">'
            +'<i class="fa fa-check" style="color:#10b981;"></i> <strong>True</strong></div>'
            +'<div class="quiz-opt '+(isFalseSel?'selected':'')+'" onclick="selectOpt(this,'+q.id+',\'false\')" data-qid="'+q.id+'" style="justify-content:center;gap:8px;">'
            +'<i class="fa fa-times" style="color:#ef4444;"></i> <strong>False</strong></div>'
            +'</div>';
        } else if(qtype === 'multiple_choice' && opts.length > 0){
          opts.forEach(function(opt,oi){
            var strOpt = String(opt || '');
            var isOptSel = (savedVal === strOpt);
            html+='<div class="quiz-opt '+(isOptSel?'selected':'')+'" onclick="selectOpt(this,'+q.id+',\''+escapeCqAttr(strOpt)+'\')" data-qid="'+q.id+'">'
              +'<span style="width:22px;height:22px;border-radius:50%;border:2px solid #d1d5db;display:inline-flex;align-items:center;justify-content:center;flex-shrink:0;font-size:10px;font-weight:700;color:#94a3b8;">'+String.fromCharCode(65+oi)+'</span>'
              +'<span style="flex:1;">'+escapeCqHtml(strOpt)+'</span>'
              +'</div>';
          });
        } else if(qtype === 'modified_true_false'){
          html+='<input type="text" class="quiz-id-input" value="'+escapeCqAttr(savedVal || '')+'" placeholder="e.g. True  or  False — corrected word" oninput="updateIdAnswer('+q.id+',this.value)" data-qid="'+q.id+'">';
        } else if(qtype === 'enumeration'){
          html+='<input type="text" class="quiz-id-input" value="'+escapeCqAttr(savedVal || '')+'" placeholder="item1, item2, item3" oninput="updateIdAnswer('+q.id+',this.value)" data-qid="'+q.id+'">';
        } else if(qtype === 'essay'){
          html+='<textarea class="quiz-id-input" rows="5" placeholder="Write your answer..." oninput="updateIdAnswer('+q.id+',this.value)" data-qid="'+q.id+'" style="resize:vertical;min-height:100px;">'+escapeCqHtml(savedVal || '')+'</textarea>';
        } else {
          html+='<input type="text" class="quiz-id-input" value="'+escapeCqAttr(savedVal || '')+'" placeholder="Type your answer here..." oninput="updateIdAnswer('+q.id+',this.value)" data-qid="'+q.id+'">';
        }
        html+='</div>';
      });
    }

    html = '<div id="quizWatermarkLayer"></div>' + html;
    document.getElementById('takeQuizBody').innerHTML=html;
    populateWatermark();
    document.getElementById('takeQuizFoot').style.display='flex';
    updateProgress();
    startProctoring(_tabSwitches);

    var secs = 0;
    if (r.remaining_seconds !== undefined && r.remaining_seconds !== null) {
      secs = parseInt(r.remaining_seconds) || 0;
    } else if (r.quiz && r.quiz.time_limit && r.quiz.time_limit > 0) {
      secs = r.quiz.time_limit * 60;
    }

    if(secs > 0){
      var timerEl = document.getElementById('quizTimer');
      if(timerEl){
        timerEl.style.display = 'inline-flex';
        if(_timerInterval) clearInterval(_timerInterval);

        var renderTimerDisplay = function(){
          var m = Math.floor(secs / 60);
          var s = secs % 60;
          var mStr = (m < 10 ? '0' : '') + m;
          var sStr = (s < 10 ? '0' : '') + s;
          timerEl.innerHTML = '<i class="fa fa-clock-o timer-icon"></i> <span class="timer-text">' + mStr + ':' + sStr + '</span>';

          if (secs <= 60) {
            timerEl.className = 'timer-danger';
          } else if (secs <= 300) {
            timerEl.className = 'timer-warning';
          } else {
            timerEl.className = '';
          }
        };

        renderTimerDisplay();

        _timerInterval = setInterval(function(){
          secs--;
          renderTimerDisplay();
          if(secs <= 0){
            clearInterval(_timerInterval);
            document.getElementById('btnSubmitQuiz').click();
          }
        }, 1000);
      }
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
  document.querySelectorAll('.quiz-opt[data-qid="'+qid+'"]').forEach(function(e){ e.classList.remove('selected'); });
  el.classList.add('selected');
  _quizAnswers[qid]=val;
  updateProgress();
  saveDraftAnswers();
}

function updateIdAnswer(qid, val){
  _quizAnswers[qid]=val;
  updateProgress();
  saveDraftAnswers();
}

function saveDraftAnswers(){
  if(_quizId && _quizAnswers){
    var postUrl = QUIZ_HANDLER_URL;
    $.post(postUrl, {
      action: 'save_draft',
      quiz_id: _quizId,
      answers: JSON.stringify(_quizAnswers)
    });
  }
}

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
  location.reload();
}

function executeFinalSubmit(){
  if(_isSubmitting || !_quizId) return;
  _isSubmitting = true;
  _confirmModalOpen = false;
  var submittedQuizId = _quizId;
  stopProctoring(); // Immediately detach all anti-cheat listeners & shield

  if(_timerInterval) clearInterval(_timerInterval);

  var btnConf = document.getElementById('btnConfirmFinalSubmit');
  if(btnConf){ btnConf.disabled = true; btnConf.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Submitting Exam...'; }

  var btn = document.getElementById('btnSubmitQuiz');
  if(btn){ btn.disabled = true; btn.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Submitting...'; }

  var postUrl = QUIZ_HANDLER_URL;
  $.post(postUrl, {
    action: 'submit',
    quiz_id: submittedQuizId,
    answers: JSON.stringify(_quizAnswers),
    tab_switches: _tabSwitches,
    fullscreen_exits: _fsExits
  }, function(r){
    _isSubmitting = false;
    if(btn){ btn.disabled = false; btn.innerHTML = '<i class="fa fa-check"></i> Submit Quiz'; }
    if(btnConf){ btnConf.disabled = false; btnConf.innerHTML = 'Yes, Submit'; }

    if(r && (r.success || r.already_submitted)){
      // Close quiz modal without full-page redirect
      closeQuizModalDirect(false);

      // Show post-submission confirmation dialog
      var postModal = document.getElementById('quizPostSubmitModal');
      var viewBtn = document.getElementById('btnPostSubmitViewScore');
      if(postModal && viewBtn){
        viewBtn.href = CENLEARN_BASE_URL + '/quizzes?review=' + submittedQuizId;
        postModal.style.display = 'flex';
      } else {
        location.href = CENLEARN_BASE_URL + '/quizzes?review=' + submittedQuizId;
      }
    } else {
      var confirmModal = document.getElementById('quizConfirmSubmitModal');
      if(confirmModal) confirmModal.style.display = 'none';
      alert((r && r.msg) || 'Submission failed. Please try again.');
    }
  }, 'json').fail(function(){
    _isSubmitting = false;
    if(btn){ btn.disabled = false; btn.innerHTML = '<i class="fa fa-check"></i> Submit Quiz'; }
    if(btnConf){ btnConf.disabled = false; btnConf.innerHTML = 'Yes, Submit'; }
    var confirmModal = document.getElementById('quizConfirmSubmitModal');
    if(confirmModal) confirmModal.style.display = 'none';
    alert('Network error while submitting. Please check your connection and try again.');
  });
}

var btnSubmitQuizEl = document.getElementById('btnSubmitQuiz');
if(btnSubmitQuizEl){
  btnSubmitQuizEl.addEventListener('click', function(){
    if(!_quizId || _isSubmitting) return;
    var unanswered = _quizTotal - Object.keys(_quizAnswers).filter(function(k){ return _quizAnswers[k]!==undefined&&_quizAnswers[k]!==''; }).length;

    _confirmModalOpen = true;
    var confirmModal = document.getElementById('quizConfirmSubmitModal');
    var confirmText = document.getElementById('quizConfirmSubmitText');
    if(confirmModal && confirmText){
      if(unanswered > 0){
        confirmText.innerHTML = '<span style="color:#ef4444;font-weight:700;"><i class="fa fa-exclamation-triangle"></i> You have ' + unanswered + ' unanswered question' + (unanswered !== 1 ? 's' : '') + ' out of ' + _quizTotal + '!</span><br><br>Are you sure you want to submit your quiz now? Once submitted, you cannot change your answers.';
      } else {
        confirmText.innerHTML = 'All <strong>' + _quizTotal + '</strong> questions answered! Are you ready to submit your exam?';
      }
      confirmModal.style.display = 'flex';
      return;
    }

    _confirmModalOpen = true;
    if(unanswered > 0 && !confirm(unanswered + ' question' + (unanswered !== 1 ? 's' : '') + ' unanswered. Submit anyway?')){
      _confirmModalOpen = false;
      return;
    }
    executeFinalSubmit();
  });
}
<?php if(isset($_GET['take']) && intval($_GET['take']) > 0): ?>
document.addEventListener('DOMContentLoaded', function(){
  takeQuiz(<?php echo intval($_GET['take']); ?>);
});
<?php endif; ?>
<?php endif; ?>

<?php if($isTeacher && $tab === 'performance'): ?>
<?php if($total > 0): ?>
(function(){
  setTimeout(function(){
    var ctx = document.getElementById('riskChart');
    if(ctx){
      new Chart(ctx.getContext('2d'), {
        type: 'doughnut',
        data: {
          labels: ['On Track','Needs Attention','At Risk','High Risk'],
          datasets: [{
            data: [<?php echo $onTrack; ?>, <?php echo $attention; ?>, <?php echo $atRisk; ?>, <?php echo $highRisk; ?>],
            backgroundColor: ['#10b981','#f59e0b','#f97316','#ef4444'],
            borderWidth: 2,
            borderColor: '#fff',
            hoverOffset: 4
          }]
        },
        options: {
          cutout: '72%',
          responsive: true,
          maintainAspectRatio: true,
          plugins: {
            legend: { position: 'bottom', labels: { font: { family: 'Inter', size: 10.5 }, padding: 10, usePointStyle: true, boxWidth: 7 } },
            tooltip: { callbacks: { label: function(c){ return ' '+c.label+': '+c.raw+' student'+(c.raw!==1?'s':''); } } }
          }
        }
      });
    }
  }, 50);
})();
<?php endif; ?>

var currentRiskFilter = 'all';

function setRiskFilter(level, btn){
  currentRiskFilter = level;
  $('.rf-pill').removeClass('active');
  $(btn).addClass('active');
  filterStudents();
}

function filterStudents(){
  var query = ($('#stuSearch').val() || '').toLowerCase().trim();
  var rows = $('.stu-row');
  var visibleCount = 0;

  rows.each(function(){
    var name = $(this).data('name') || '';
    var code = $(this).data('code') || '';
    var level = $(this).data('level') || '';
    var idx = $(this).find('.detail-btn').attr('onclick').match(/\d+/)[0];

    var matchQuery = (name.indexOf(query) !== -1 || code.indexOf(query) !== -1);
    var matchLevel = (currentRiskFilter === 'all' || level === currentRiskFilter);

    if(matchQuery && matchLevel){
      $(this).show();
      visibleCount++;
    } else {
      $(this).hide();
      $('#bd-' + idx).hide();
      $('#chevron-' + idx).removeClass('fa-chevron-up').addClass('fa-chevron-down');
    }
  });

  if(visibleCount === 0){
    $('#noMatchMsg').show();
  } else {
    $('#noMatchMsg').hide();
  }
}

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
  var handlerUrl = TOPIC_ANALYTICS_HANDLER_URL;
  $.get(handlerUrl, { action:'get_class_analytics', class_id:<?php echo $class_id; ?> }, function(r){
    if(!r.success) {
      $('#classTopicsArea').html('<p style="color:#ef4444;font-size:12px;">'+r.msg+'</p>');
      $('#studentTopicsArea').html('<p style="color:#ef4444;font-size:12px;">'+r.msg+'</p>');
      return;
    }

    // Render class topic difficulty
    if(r.topic_difficulty && r.topic_difficulty.length) {
      var html = '<div class="table-responsive-wrap"><table class="stu-table" style="min-width:480px;"><thead><tr><th>Topic</th><th>Avg Mastery</th><th>Attempts</th><th>Difficulty</th></tr></thead><tbody>';
      r.topic_difficulty.forEach(function(t){
        var clr = t.avg_score_pct < 50 ? '#ef4444' : (t.avg_score_pct < 75 ? '#f59e0b' : '#10b981');
        var bg  = t.avg_score_pct < 50 ? '#fee2e2' : (t.avg_score_pct < 75 ? '#fef3c7' : '#dcfce7');
        var bar = '<div style="display:flex;align-items:center;gap:8px;">' +
                  '<span style="font-weight:800;color:'+clr+';font-size:12px;min-width:38px;">'+t.avg_score_pct+'%</span>' +
                  '<div style="flex:1;max-width:120px;height:4px;background:#f1f5f9;border-radius:99px;overflow:hidden;">' +
                    '<div style="width:'+Math.min(100,Math.max(0,t.avg_score_pct))+'%;height:100%;background:'+clr+';border-radius:99px;"></div>' +
                  '</div>' +
                  '</div>';
        html += '<tr><td><strong style="color:#0f172a;font-size:12.5px;">'+t.topic+'</strong></td><td>'+bar+'</td><td><span style="font-weight:600;color:#475569;">'+t.total_attempts+'</span></td><td><span style="background:'+bg+';color:'+clr+';padding:2px 8px;border-radius:99px;font-size:10px;font-weight:700;display:inline-block;">'+t.difficulty_level+'</span></td></tr>';
      });
      html += '</tbody></table></div>';
      $('#classTopicsArea').html(html);
    } else {
      $('#classTopicsArea').html('<div style="text-align:center;padding:28px 16px;color:#94a3b8;font-size:12px;"><i class="fa fa-inbox fa-2x" style="display:block;margin-bottom:8px;opacity:.35;"></i><p>No topic data recorded yet. Topic performance is tracked when students take quizzes with topic tags.</p></div>');
    }

    // Render student weak topics & predictive recommendations with AI Learning Needs and Teacher Decision Support
    if(r.student_weak_topics && r.student_weak_topics.length) {
      window._studyRecsData = r.student_weak_topics;
      $('#recCountBadge').text(r.student_weak_topics.length + ' Recommendations').show();
      var html = '<div class="table-responsive-wrap"><table class="stu-table" style="min-width:880px;">' +
                 '<thead><tr>' +
                 '<th style="min-width:170px;">Student</th>' +
                 '<th style="min-width:180px;">Weak Topic</th>' +
                 '<th style="min-width:90px;white-space:nowrap;">Current Score</th>' +
                 '<th style="min-width:95px;white-space:nowrap;">AI Priority</th>' +
                 '<th style="min-width:130px;white-space:nowrap;">Learning Need</th>' +
                 '<th style="min-width:115px;white-space:nowrap;">Study Schedule</th>' +
                 '<th style="text-align:center;min-width:215px;white-space:nowrap;">Teacher Review Decision</th>' +
                 '</tr></thead><tbody>';

      r.student_weak_topics.forEach(function(t, idx){
        var mastery = (t.mastery_score !== undefined ? t.mastery_score : (100 - t.weakness_score));
        var color = mastery < 50 ? '#ef4444' : (mastery < 75 ? '#f59e0b' : '#10b981');
        var priClr = t.ai_priority === 'High' ? '#ef4444' : (t.ai_priority === 'Medium' ? '#f59e0b' : '#10b981');
        var priBg = t.ai_priority === 'High' ? '#fee2e2' : (t.ai_priority === 'Medium' ? '#fef3c7' : '#dcfce7');

        var parts = (t.student_name || '').trim().split(/\s+/);
        var initials = (parts[0] ? parts[0].charAt(0) : '') + (parts.length > 1 && parts[parts.length - 1] ? parts[parts.length - 1].charAt(0) : '');
        initials = (initials || 'ST').toUpperCase();

        var stuCell = '<div class="stu-info">' +
                      '<div class="stu-av" style="background:#e0e7ff;color:#4338ca;font-weight:700;">' + initials + '</div>' +
                      '<div>' +
                        '<div class="stu-name" style="font-weight:700;color:#0f172a;font-size:12.5px;">' + t.student_name + '</div>' +
                        '<div class="stu-id" style="font-family:monospace;font-size:10px;color:#64748b;">' + t.student_code + '</div>' +
                      '</div>' +
                      '</div>';

        var modBadge = '';
        if(t.matched_modules && t.matched_modules.length > 0) {
          modBadge = '<div style="margin-top:3px;"><a href="module_view?id=' + t.matched_modules[0].id + '" target="_blank" style="background:#eff6ff;color:#1d4ed8;padding:2px 6px;border-radius:5px;font-size:10px;font-weight:600;text-decoration:none;display:inline-flex;align-items:center;gap:3px;"><i class="fa fa-book"></i> Module: ' + t.matched_modules[0].title + '</a></div>';
        }

        var quizBadge = '';
        if(t.quiz_context && t.quiz_context.length > 0) {
          var q = t.quiz_context[0];
          quizBadge = '<div style="margin-top:2px;"><span style="background:#fffbeb;color:#92400e;border:1px solid #fde68a;padding:1px 5px;border-radius:4px;font-size:9.5px;font-weight:600;"><i class="fa fa-question-circle"></i> ' + q.quiz_title + ' (' + q.earned + '/' + q.total + ' pts)</span></div>';
        }

        var topicCell = '<strong style="color:#0f172a;font-size:12.5px;">' + t.topic + '</strong>' +
                        (modBadge || quizBadge ? '<div style="display:flex;align-items:center;gap:4px;flex-wrap:wrap;margin-top:3px;">' + modBadge + quizBadge + '</div>' : '');

        var scoreCell = '<div style="display:flex;flex-direction:column;gap:3px;">' +
                        '<span style="font-size:13.5px;font-weight:800;color:' + color + ';">' + mastery + '%</span>' +
                        '<div style="width:48px;height:4px;background:#f1f5f9;border-radius:99px;overflow:hidden;">' +
                          '<div style="width:' + Math.min(100, Math.max(0, mastery)) + '%;height:100%;background:' + color + ';border-radius:99px;"></div>' +
                        '</div>' +
                        '</div>';

        var priCell = '<span style="background:' + priBg + ';color:' + priClr + ';padding:3px 8px;border-radius:99px;font-size:10.5px;font-weight:800;display:inline-flex;align-items:center;gap:4px;white-space:nowrap;border:1px solid ' + priClr + '33;">' +
                      '<i class="fa fa-circle" style="font-size:6px;"></i> ' + t.ai_priority + '</span>';

        var needCell = '<span style="background:#f1f5f9;color:#334155;border:1px solid #e2e8f0;padding:3px 8px;border-radius:6px;font-size:11px;font-weight:600;display:inline-block;white-space:nowrap;">' + t.ai_learning_need + '</span>';

        var schedCell = '<div style="font-weight:700;font-size:12px;color:#0f172a;white-space:nowrap;"><i class="fa fa-clock-o" style="color:#64748b;font-size:11px;margin-right:2px;"></i> ' + t.ai_hours + ' hrs/day</div>' +
                        '<div style="font-size:10.5px;color:#64748b;white-space:nowrap;margin-top:2px;"><i class="fa fa-calendar-o" style="color:#94a3b8;font-size:10px;margin-right:2px;"></i> ' + t.ai_days + ' days/wk</div>';

        var tr = t.teacher_review || {};
        var actionCol = '';

        if(tr.has_reviewed) {
          var statusBg = tr.teacher_action === 'approved' ? '#dcfce7' : (tr.teacher_action === 'modified' ? '#fef3c7' : '#fee2e2');
          var statusClr = tr.teacher_action === 'approved' ? '#166534' : (tr.teacher_action === 'modified' ? '#92400e' : '#991b1b');
          var statusIcon = tr.teacher_action === 'approved' ? 'fa-check-circle' : (tr.teacher_action === 'modified' ? 'fa-pencil-square' : 'fa-times-circle');
          var statusLabel = tr.teacher_action === 'approved' ? 'Approved' : (tr.teacher_action === 'modified' ? 'Modified' : 'Rejected');

          actionCol = '<div id="tr_cell_' + idx + '" class="tr-decision-cell">' +
                      '<span class="tr-status-pill tr-status-' + tr.teacher_action + '" style="background:' + statusBg + ';color:' + statusClr + ';padding:3px 9px;border-radius:99px;font-size:10.5px;font-weight:800;display:inline-flex;align-items:center;gap:4px;border:1px solid ' + statusClr + '33;">' +
                      '<i class="fa ' + statusIcon + '"></i> ' + statusLabel + '</span>' +
                      '<div style="font-size:10px;color:#64748b;margin-top:3px;font-weight:600;">' + (tr.teacher_hours ? tr.teacher_hours + 'h/day, ' + tr.teacher_days + 'd/wk' : '') + '</div>' +
                      '<button type="button" onclick="openModifyStudyPlanModal(' + idx + ')" class="tr-change-btn"><i class="fa fa-pencil"></i> Change</button>' +
                      '</div>';
        } else {
          actionCol = '<div id="tr_cell_' + idx + '" class="tr-decision-cell" style="display:inline-flex;align-items:center;justify-content:center;gap:5px;white-space:nowrap;">' +
                      '<button type="button" class="tr-action-btn tr-btn-approve" onclick="quickTeacherStudyPlanDecision(' + idx + ', \'approved\')" title="Approve recommendation as-is"><i class="fa fa-check"></i> Approve</button>' +
                      '<button type="button" class="tr-action-btn tr-btn-modify" onclick="openModifyStudyPlanModal(' + idx + ')" title="Modify hours, days, or priority"><i class="fa fa-pencil"></i> Modify</button>' +
                      '<button type="button" class="tr-action-btn tr-btn-reject" onclick="quickTeacherStudyPlanDecision(' + idx + ', \'rejected\')" title="Reject recommendation"><i class="fa fa-times"></i> Reject</button>' +
                      '</div>';
        }

        html += '<tr id="tr_row_' + idx + '">' +
                '<td>' + stuCell + '</td>' +
                '<td>' + topicCell + '</td>' +
                '<td>' + scoreCell + '</td>' +
                '<td>' + priCell + '</td>' +
                '<td>' + needCell + '</td>' +
                '<td>' + schedCell + '</td>' +
                '<td style="text-align:center;min-width:215px;white-space:nowrap;">' + actionCol + '</td>' +
                '</tr>';
      });
      html += '</tbody></table></div>';
      $('#studentTopicsArea').html(html);
    } else {
      $('#recCountBadge').hide();
      $('#studentTopicsArea').html('<div style="text-align:center;padding:28px 16px;color:#94a3b8;font-size:12px;"><i class="fa fa-inbox fa-2x" style="display:block;margin-bottom:8px;opacity:.35;"></i><p>No student weak topics identified yet.</p></div>');
    }

  },'json');
});

// ── Teacher Study Recommendation Decision Modal & Actions ─────────────────
function openModifyStudyPlanModal(idx) {
  if(!window._studyRecsData || !window._studyRecsData[idx]) return;
  var rec = window._studyRecsData[idx];
  var tr = rec.teacher_review || {};

  $('#msp_student_code').val(rec.student_code);
  $('#msp_topic').val(rec.topic);
  $('#msp_pred_priority').val(rec.ai_priority);
  $('#msp_pred_learning_need').val(rec.ai_learning_need);
  $('#msp_pred_hours').val(rec.ai_hours);
  $('#msp_pred_days').val(rec.ai_days);

  $('#msp_student_name_disp').text(rec.student_name);
  $('#msp_student_code_disp').text(rec.student_code);
  $('#msp_topic_disp').text(rec.topic);
  var mastery = (rec.mastery_score !== undefined ? rec.mastery_score : (100 - rec.weakness_score));
  $('#msp_score_disp').html('Score: <span style="color:'+(mastery<50?'#ef4444':(mastery<75?'#f59e0b':'#10b981'))+';font-weight:800;">'+mastery+'%</span>');

  $('#msp_ai_priority_badge').text(rec.ai_priority);
  $('#msp_ai_need_badge').text(rec.ai_learning_need);
  $('#msp_ai_hours_disp').text(rec.ai_hours);
  $('#msp_ai_days_disp').text(rec.ai_days);

  // Set initial form controls from existing teacher review or AI defaults
  $('#msp_teacher_priority').val(tr.teacher_priority || rec.ai_priority);
  $('#msp_teacher_learning_need').val(tr.teacher_learning_need || rec.ai_learning_need);
  $('#msp_teacher_hours').val(tr.teacher_hours || rec.ai_hours);
  $('#msp_teacher_days').val(tr.teacher_days || rec.ai_days);
  $('#msp_teacher_remarks').val(tr.teacher_remarks || '');

  $('#msp_alert').hide().empty();
  window._activeRecIdx = idx;
  openModal('modifyStudyPlanModal');
}

function submitTeacherStudyPlanDecision(action) {
  var idx = window._activeRecIdx;
  var studentCode = $('#msp_student_code').val();
  var topic = $('#msp_topic').val();
  var predPri = $('#msp_pred_priority').val();
  var predNeed = $('#msp_pred_learning_need').val();
  var predHours = $('#msp_pred_hours').val();
  var predDays = $('#msp_pred_days').val();

  var teachPri = $('#msp_teacher_priority').val();
  var teachNeed = $('#msp_teacher_learning_need').val();
  var teachHours = $('#msp_teacher_hours').val();
  var teachDays = $('#msp_teacher_days').val();
  var remarks = $('#msp_teacher_remarks').val();

  var handlerUrl = TOPIC_ANALYTICS_HANDLER_URL;

  $.post(handlerUrl, {
    action: 'save_teacher_study_recommendation',
    class_id: <?php echo (int)$class_id; ?>,
    student_code: studentCode,
    topic: topic,
    predicted_priority: predPri,
    predicted_learning_need: predNeed,
    predicted_hours: predHours,
    predicted_days: predDays,
    teacher_priority: teachPri,
    teacher_learning_need: teachNeed,
    teacher_hours: teachHours,
    teacher_days: teachDays,
    teacher_action: action,
    teacher_remarks: remarks
  }, function(res) {
    if(res.success) {
      closeModal('modifyStudyPlanModal');
      // Update local state and table cell
      if(window._studyRecsData && window._studyRecsData[idx]) {
        window._studyRecsData[idx].teacher_review = {
          has_reviewed: true,
          teacher_action: action,
          teacher_priority: teachPri,
          teacher_learning_need: teachNeed,
          teacher_hours: teachHours,
          teacher_days: teachDays,
          teacher_remarks: remarks,
          reviewed_at: res.reviewed_at || 'Just now'
        };
      }
      updateStudyPlanCellUI(idx, action, teachHours, teachDays);
    } else {
      $('#msp_alert').show().html('<div style="background:#fee2e2;color:#991b1b;padding:8px 12px;border-radius:6px;font-size:12px;">' + (res.msg || 'Failed to save decision.') + '</div>');
    }
  }, 'json').fail(function() {
    $('#msp_alert').show().html('<div style="background:#fee2e2;color:#991b1b;padding:8px 12px;border-radius:6px;font-size:12px;">Network error saving decision.</div>');
  });
}

function quickTeacherStudyPlanDecision(idx, action) {
  if(!window._studyRecsData || !window._studyRecsData[idx]) return;
  var rec = window._studyRecsData[idx];
  var handlerUrl = TOPIC_ANALYTICS_HANDLER_URL;

  $.post(handlerUrl, {
    action: 'save_teacher_study_recommendation',
    class_id: <?php echo (int)$class_id; ?>,
    student_code: rec.student_code,
    topic: rec.topic,
    predicted_priority: rec.ai_priority,
    predicted_learning_need: rec.ai_learning_need,
    predicted_hours: rec.ai_hours,
    predicted_days: rec.ai_days,
    teacher_priority: rec.ai_priority,
    teacher_learning_need: rec.ai_learning_need,
    teacher_hours: rec.ai_hours,
    teacher_days: rec.ai_days,
    teacher_action: action,
    teacher_remarks: action === 'approved' ? 'Approved AI study recommendation as-is.' : 'Recommendation rejected by teacher.'
  }, function(res) {
    if(res.success) {
      rec.teacher_review = {
        has_reviewed: true,
        teacher_action: action,
        teacher_priority: rec.ai_priority,
        teacher_learning_need: rec.ai_learning_need,
        teacher_hours: rec.ai_hours,
        teacher_days: rec.ai_days,
        teacher_remarks: res.teacher_remarks,
        reviewed_at: res.reviewed_at || 'Just now'
      };
      updateStudyPlanCellUI(idx, action, rec.ai_hours, rec.ai_days);
    }
  }, 'json');
}

function updateStudyPlanCellUI(idx, action, hours, days) {
  var statusBg = action === 'approved' ? '#dcfce7' : (action === 'modified' ? '#fef3c7' : '#fee2e2');
  var statusClr = action === 'approved' ? '#166534' : (action === 'modified' ? '#92400e' : '#991b1b');
  var statusIcon = action === 'approved' ? 'fa-check-circle' : (action === 'modified' ? 'fa-pencil-square' : 'fa-times-circle');
  var statusLabel = action === 'approved' ? 'Approved' : (action === 'modified' ? 'Modified' : 'Rejected');

  var newCellHtml = '<span class="tr-status-pill tr-status-' + action + '" style="background:' + statusBg + ';color:' + statusClr + ';padding:3px 9px;border-radius:99px;font-size:10.5px;font-weight:800;display:inline-flex;align-items:center;gap:4px;border:1px solid ' + statusClr + '33;">' +
                    '<i class="fa ' + statusIcon + '"></i> ' + statusLabel + '</span>' +
                    '<div style="font-size:10px;color:#64748b;margin-top:3px;font-weight:600;">' + hours + 'h/day, ' + days + 'd/wk</div>' +
                    '<button type="button" onclick="openModifyStudyPlanModal(' + idx + ')" class="tr-change-btn"><i class="fa fa-pencil"></i> Change</button>';

  $('#tr_cell_' + idx).html(newCellHtml);
}
<?php endif; ?>
function takeQuiz(quizId) {
  window.location.href = CENLEARN_BASE_URL + '/quizzes?take=' + quizId;
}

/* ── Online Class Session Management (Direct in Class View) ── */
function openNewOnlineSessionModal(){
  var now = new Date();
  var yyyy = now.getFullYear();
  var mm = String(now.getMonth() + 1).padStart(2, '0');
  var dd = String(now.getDate()).padStart(2, '0');
  var hh = String(now.getHours()).padStart(2, '0');
  var min = String(now.getMinutes()).padStart(2, '0');

  var dateEl = document.getElementById('newSessDate');
  var timeEl = document.getElementById('newSessTime');
  if(dateEl){
    dateEl.value = yyyy + '-' + mm + '-' + dd;
    dateEl.min = yyyy + '-' + mm + '-' + dd;
  }
  if(timeEl){
    timeEl.value = hh + ':' + min;
  }
  $('#newSessTitle').val('');
  $('#newSessTerm').val(<?php echo json_encode($activeSyncTerm); ?>);
  $('#newSessPresentThresh').val(70);
  $('#newSessLateThresh').val(30);
  updateNewThreshPreview();
  $('#newSessionAlert').hide();
  $('#btnSaveOnlineSess').prop('disabled', false).html('<i class="fa fa-check"></i> Save Schedule');
  openModal('newOnlineSessionModal');
}

function updateNewThreshPreview(){
  var p = parseInt($('#newSessPresentThresh').val()) || 70;
  var l = parseInt($('#newSessLateThresh').val()) || 30;
  if(p > 100) p = 100;
  if(p < 1) p = 1;
  if(l >= p) l = Math.max(0, p - 1);
  if(l < 0) l = 0;

  $('#lblNewPresentThresh').text(p);
  $('#lblNewLateThresh').text(l);
  $('#lblNewLateMaxThresh').text(Math.max(0, p - 1));
  $('#lblNewAbsentThresh').text(l);
}

function submitNewOnlineSession(startImmediately){
  var title = ($('#newSessTitle').val() || '').trim();
  var dayVal = $('#newSessDate').val();
  var timeVal = $('#newSessTime').val();
  var term = $('#newSessTerm').val();
  var presentThresh = parseInt($('#newSessPresentThresh').val()) || 70;
  var lateThresh = parseInt($('#newSessLateThresh').val()) || 30;

  if(!dayVal || !timeVal){
    $('#newSessionAlert').removeClass('alert-success').addClass('alert-danger').css({
      'background': '#fee2e2', 'color': '#dc2626', 'border': '1px solid #fecaca'
    }).text('Please select both a scheduled date and time.').show();
    return;
  }
  var combinedDate = dayVal + 'T' + timeVal;
  if(!title){
    var d = new Date(combinedDate);
    var options = { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit', hour12: true };
    title = 'Online Class: ' + d.toLocaleString('en-US', options);
  }

  var postBtn = $('#btnSaveOnlineSess');
  postBtn.prop('disabled', true).html('<i class="fa fa-spinner fa-spin"></i> Saving...');

  $.post(LIVE_HANDLER_URL, {
    action: 'schedule',
    class_id: <?php echo $class_id; ?>,
    title: title,
    scheduled_at: combinedDate,
    term: term,
    present_threshold: presentThresh,
    late_threshold: lateThresh
  }, function(r){
    if(r && r.success){
      var createdId = r.id;
      if(startImmediately && createdId){
        window.location.href = 'live_class?id=<?php echo $class_id; ?>&start=' + createdId;
      } else {
        closeModal('newOnlineSessionModal');
        window.location.href = 'class_view?id=<?php echo $class_id; ?>&tab=online';
      }
    } else {
      postBtn.prop('disabled', false).html('<i class="fa fa-check"></i> Save Schedule');
      $('#newSessionAlert').removeClass('alert-success').addClass('alert-danger').css({
        'background': '#fee2e2', 'color': '#dc2626', 'border': '1px solid #fecaca'
      }).text((r && r.msg) || 'Failed to create online class session.').show();
    }
  }, 'json').fail(function(){
    postBtn.prop('disabled', false).html('<i class="fa fa-check"></i> Save Schedule');
    $('#newSessionAlert').removeClass('alert-success').addClass('alert-danger').css({
      'background': '#fee2e2', 'color': '#dc2626', 'border': '1px solid #fecaca'
    }).text('Network error while saving session. Please try again.').show();
  });
}

function deleteOnlineSession(sessionId){
  if(!confirm('Are you sure you want to delete this online class session? This cannot be undone.')) return;
  $.post(LIVE_HANDLER_URL, { action: 'delete_session', session_id: sessionId }, function(r){
    if(r && r.success){
      var row = document.getElementById('tchSessRow_' + sessionId);
      if(row) {
        $(row).fadeOut(250, function(){ $(this).remove(); });
      } else {
        location.reload();
      }
    } else {
      alert((r && r.msg) || 'Failed to delete online class session.');
    }
  }, 'json').fail(function(){
    alert('Network error while deleting session.');
  });
}

var _currentOnlineAttSession = { id: 0, title: '', list: [] };

function exportOnlineAttendance(){
  var list = _currentOnlineAttSession.list || [];
  if(!list || !list.length){
    var trs = document.querySelectorAll('#onlineAttModalBody table tbody tr');
    if(!trs || !trs.length){
      alert('No attendance records available to export.');
      return;
    }
  }

  var rawTitle = _currentOnlineAttSession.title || 'Online_Class_Attendance';
  var cleanTitle = rawTitle.replace(/^(Attendance:\s*)/i, '').replace(/[^\w\s\-]/gi, '').trim().replace(/\s+/g, '_');
  if(!cleanTitle) cleanTitle = 'Online_Class_Attendance';
  var filename = 'Attendance_' + cleanTitle + '.csv';

  var rows = [];
  rows.push(['Student ID', 'Student Name', 'Joined At', 'Left At', 'Duration', 'Joined %', 'Status', 'Points']);

  if(list && list.length > 0){
    list.forEach(function(a){
      var pct = parseFloat(a.participation_percent);
      if(isNaN(pct)) pct = 0;
      pct = Math.max(0, Math.min(100, pct));

      var dur = a.duration_minutes ? (a.duration_minutes + ' min') : (a.duration_seconds ? (Math.round(a.duration_seconds / 60) + ' min') : '--');
      var joined = a.joined_at ? new Date(a.joined_at.replace(/-/g, '/')).toLocaleTimeString([], {hour:'2-digit', minute:'2-digit'}) : '--';
      var left = a.left_at ? new Date(a.left_at.replace(/-/g, '/')).toLocaleTimeString([], {hour:'2-digit', minute:'2-digit'}) : 'Still in call';

      var status = a.status ? a.status.toUpperCase() : (pct >= 70 ? 'PRESENT' : (pct >= 30 ? 'LATE' : 'ABSENT'));
      var score = (a.score !== undefined && a.score !== null) ? a.score : (status === 'PRESENT' ? 2 : (status === 'LATE' ? 1 : 0));

      var name = (a.student_name || '').trim();
      if(!name && (a.first_name || a.last_name)){
        name = ((a.first_name || '') + ' ' + (a.last_name || '')).trim();
      }
      if(!name) name = a.student_code || 'Student';

      rows.push([
        a.student_code || '',
        name,
        joined,
        left,
        dur,
        pct.toFixed(0) + '%',
        status,
        score
      ]);
    });
  } else {
    var domRows = document.querySelectorAll('#onlineAttModalBody table tbody tr');
    domRows.forEach(function(tr){
      var tds = tr.querySelectorAll('td');
      if(tds.length >= 5){
        var studentLines = tds[0].innerText.trim().split('\n');
        var sName = studentLines[0] || '';
        var sCode = studentLines[1] || '';
        var sJoined = tds[1].innerText.trim();
        var sLeft = tds[2].innerText.trim();
        var sDur = tds[3].innerText.trim();
        var sPct = tds[4].innerText.trim();
        rows.push([sCode, sName, sJoined, sLeft, sDur, sPct, '', '']);
      }
    });
  }

  var csvContent = rows.map(function(row){
    return row.map(function(val){
      var s = String(val == null ? '' : val);
      if(/[",\n\r]/.test(s)){
        return '"' + s.replace(/"/g, '""') + '"';
      }
      return s;
    }).join(',');
  }).join('\r\n');

  var blob = new Blob(['\uFEFF' + csvContent], {type: 'text/csv;charset=utf-8;'});
  var link = document.createElement('a');
  link.href = URL.createObjectURL(blob);
  link.download = filename;
  document.body.appendChild(link);
  link.click();
  document.body.removeChild(link);
  setTimeout(function(){ URL.revokeObjectURL(link.href); }, 1000);
}

function exportOnlineSessionCSV(sessionId, title){
  if(_currentOnlineAttSession && _currentOnlineAttSession.id === sessionId && _currentOnlineAttSession.list && _currentOnlineAttSession.list.length > 0){
    exportOnlineAttendance();
    return;
  }
  $.get(LIVE_HANDLER_URL, { action: 'attendance', session_id: sessionId }, function(r){
    if(!r || !r.success || !r.attendance || !r.attendance.length){
      alert('No attendance records found for this online class session.');
      return;
    }
    _currentOnlineAttSession = { id: sessionId, title: title || '', list: r.attendance };
    exportOnlineAttendance();
  }, 'json').fail(function(){
    alert('Network error while retrieving attendance records.');
  });
}

function viewOnlineAttendance(sessionId, title){
  _currentOnlineAttSession = { id: sessionId, title: title || '', list: [] };
  $('#onlineAttModalTitle').text(title ? ('Attendance: ' + title) : 'Class Attendance');
  $('#onlineAttModalBody').html('<div style="text-align:center;padding:32px;color:#64748b;"><i class="fa fa-spinner fa-spin fa-2x"></i><p style="margin-top:10px;font-size:13px;">Loading attendance records...</p></div>');
  $('#btnExportOnlineAtt').prop('disabled', true).css('opacity', '0.5');
  openModal('onlineAttendanceModal');

  $.get(LIVE_HANDLER_URL, { action: 'attendance', session_id: sessionId }, function(r){
    if(!r || !r.success){
      $('#onlineAttModalBody').html('<div style="text-align:center;padding:24px;color:#ef4444;"><i class="fa fa-exclamation-triangle fa-2x"></i><p style="margin-top:8px;">' + ((r && r.msg) || 'Failed to load attendance.') + '</p></div>');
      return;
    }
    var list = r.attendance || [];
    _currentOnlineAttSession.list = list;
    if(list.length === 0){
      $('#onlineAttModalBody').html('<div style="text-align:center;padding:32px;color:#94a3b8;"><i class="fa fa-users fa-2x" style="opacity:.4;"></i><p style="margin-top:8px;font-size:13px;">No attendance records found for this session.</p></div>');
      return;
    }
    $('#btnExportOnlineAtt').prop('disabled', false).css('opacity', '1');
    var html = '<div class="table-responsive"><table class="table table-bordered table-striped" style="margin:0;font-size:12.5px;">';
    html += '<thead><tr style="background:#f1f5f9;color:#475569;"><th>Student</th><th>Joined At</th><th>Left At</th><th>Duration</th><th>Joined %</th></tr></thead><tbody>';
    list.forEach(function(a){
      var pct = parseFloat(a.participation_percent);
      if(isNaN(pct)) pct = 0;
      pct = Math.max(0, Math.min(100, pct));
      var pctColor = pct >= 70 ? '#166534' : (pct >= 30 ? '#92400e' : '#991b1b');
      var pctBg = pct >= 70 ? '#dcfce7' : (pct >= 30 ? '#fef3c7' : '#fee2e2');
      var dur = a.duration_minutes ? (a.duration_minutes + ' min') : '--';
      var joined = a.joined_at ? new Date(a.joined_at.replace(/-/g, '/')).toLocaleTimeString([], {hour:'2-digit', minute:'2-digit'}) : '--';
      var left = a.left_at ? new Date(a.left_at.replace(/-/g, '/')).toLocaleTimeString([], {hour:'2-digit', minute:'2-digit'}) : 'Still in call';

      html += '<tr>';
      html += '<td><strong>' + (a.student_name || a.student_code) + '</strong><br><small style="color:#64748b;">' + (a.student_code || '') + '</small></td>';
      html += '<td>' + joined + '</td>';
      html += '<td>' + left + '</td>';
      html += '<td>' + dur + '</td>';
      html += '<td><span style="background:' + pctBg + ';color:' + pctColor + ';padding:3px 8px;border-radius:99px;font-weight:800;font-size:12px;">' + pct.toFixed(0) + '%</span></td>';
      html += '</tr>';
    });
    html += '</tbody></table></div>';
    $('#onlineAttModalBody').html(html);
  }, 'json').fail(function(){
    $('#onlineAttModalBody').html('<div style="text-align:center;padding:24px;color:#ef4444;"><i class="fa fa-exclamation-triangle fa-2x"></i><p style="margin-top:8px;">Network error loading attendance.</p></div>');
  });
}
</script>
<?php if(!$isTeacher && ($tab === 'performance' || $tab === 'grades')): ?>
<script>
(function () {
  var frame = document.getElementById('stuEmbedFrame');
  var wrap = document.getElementById('stuEmbedWrap');
  if (!frame || !wrap) return;
  var kind = frame.getAttribute('data-kind');
  var classId = String(CLASS_ID);

  var EMBED_CSS = [
    'html.cl-embed, html.cl-embed body { background: transparent !important; min-height: 0 !important; height: auto !important; overflow: hidden !important; margin: 0 !important; }',
    'html.cl-embed body { font-family: "Plus Jakarta Sans", "Inter", sans-serif !important; }',
    'html.cl-embed #sidebar, html.cl-embed #sidebarOverlay, html.cl-embed .sd-topbar, html.cl-embed .sd-footer, html.cl-embed .cl-hamburger, html.cl-embed .cl-embed-hide { display: none !important; }',
    'html.cl-embed .sd-main { margin-left: 0 !important; min-height: 0 !important; width: 100% !important; max-width: 100% !important; }',
    'html.cl-embed .sd-content { padding: 0 !important; }',
    /* Performance & Analytics (grades page, this class only) */
    'html.cl-embed-performance .controls-bar { background: transparent !important; border: 0 !important; box-shadow: none !important; padding: 0 !important; margin-bottom: 12px !important; }',
    'html.cl-embed-performance .search-box { flex: 1 1 260px; width: auto; }',
    'html.cl-embed-performance .search-box input { background: #fff; border: 1px solid #e2e8f0; border-radius: 10px; padding: 9px 14px 9px 36px; font-size: 12.5px; }',
    'html.cl-embed-performance .term-pill-group { background: #fff; border: 1px solid #e2e8f0; border-radius: 99px; }',
    'html.cl-embed-performance .term-pill { border-radius: 99px !important; }',
    'html.cl-embed-performance .term-pill.active { background: #0b7a55 !important; color: #fff !important; }',
    'html.cl-embed-performance .class-grade-card { border-radius: 14px !important; margin-bottom: 0 !important; }',
    'html.cl-embed-performance .cl-embed-empty { background: #fff; border: 1px solid #e5e9f0; border-radius: 14px; padding: 36px 20px; text-align: center; color: #64748b; font-size: 13px; }',
    /* Grades (class record) */
    'html.cl-embed-grades .record-hero { padding: 10px 14px !important; border-radius: 12px !important; margin-bottom: 14px !important; box-shadow: none !important; }',
    'html.cl-embed-grades .record-hero::before { display: none !important; }',
    'html.cl-embed-grades .record-hero-inner { justify-content: flex-end !important; }',
    'html.cl-embed-grades .record-hero-inner > div:first-child { display: none !important; }',
    'html.cl-embed-grades .kpi-row { margin-bottom: 14px !important; gap: 12px !important; }',
    'html.cl-embed-grades .tab-bar { margin-bottom: 14px !important; }',
    '@media (max-width: 620px) {',
    '  html.cl-embed-grades .record-hero-inner { justify-content: center !important; }',
    '  html.cl-embed-grades .record-hero-inner > div { width: 100%; justify-content: space-between; }',
    '  html.cl-embed-grades .record-hero-inner a.btn { flex: 1; padding: 6px 6px !important; font-size: 10.5px !important; }',
    '  html.cl-embed-performance .controls-bar { flex-direction: column; align-items: stretch !important; }',
    '  html.cl-embed-performance .search-box { flex: none; width: 100%; }',
    '}'
  ].join('\n');

  var resizeTimer = null;

  function contentHeight(doc) {
    var main = doc.querySelector('.sd-main') || doc.body;
    return Math.ceil(Math.max(main.getBoundingClientRect().height, main.scrollHeight || 0));
  }

  function fitHeight() {
    var doc;
    try { doc = frame.contentDocument; } catch (e) { return; }
    if (!doc || !doc.body) return;
    var h = contentHeight(doc);
    if (h > 0 && Math.abs(h - frame.offsetHeight) > 2) frame.style.height = h + 'px';
  }

  function filterPerformance(doc) {
    var content = doc.querySelector('.sd-content');
    var container = doc.getElementById('classCardsContainer');
    if (!content) return;
    Array.prototype.forEach.call(content.children, function (el) {
      var keep = el.classList.contains('controls-bar') || el.id === 'classCardsContainer' || el.classList.contains('cl-embed-empty');
      if (!container && el.classList.contains('class-grade-card')) keep = true;
      if (!keep) el.classList.add('cl-embed-hide');
    });
    if (!container) return;
    var shown = 0;
    Array.prototype.forEach.call(container.querySelectorAll('.item-card'), function (card) {
      var link = card.querySelector('a[href*="class_record?id="]');
      var m = link ? (link.getAttribute('href') || '').match(/class_record\?id=(\d+)/) : null;
      if (m && m[1] === classId) { shown++; } else { card.classList.add('cl-embed-hide'); }
    });
    if (!shown && !doc.querySelector('.cl-embed-empty')) {
      var note = doc.createElement('div');
      note.className = 'cl-embed-empty';
      note.innerHTML = '<i class="fa fa-line-chart" style="font-size:22px;color:#0b6fc2;display:block;margin-bottom:8px;"></i>' +
        '<strong style="display:block;color:#0f172a;font-size:15px;margin-bottom:4px;">No performance record yet</strong>' +
        'Performance for this class will appear here once your instructor records it.';
      container.parentNode.insertBefore(note, container.nextSibling);
    }
  }

  function bindLinks(doc, win) {
    if (doc.__clEmbedBound) return;
    doc.__clEmbedBound = true;
    doc.addEventListener('click', function (e) {
      var a = e.target && e.target.closest ? e.target.closest('a[href]') : null;
      if (!a) return;
      var raw = a.getAttribute('href') || '';
      if (!raw || raw.charAt(0) === '#' || /^javascript:/i.test(raw) || a.target === '_blank' ||
          a.hasAttribute('download') || a.hasAttribute('data-toggle')) return;
      var url;
      try { url = new URL(a.href, doc.baseURI); } catch (err) { return; }
      if (url.origin === window.location.origin && url.pathname === win.location.pathname) {
        wrap.classList.remove('is-ready');
        return;
      }
      e.preventDefault();
      if (/\/class_record$/.test(url.pathname) && url.searchParams.get('id')) {
        window.location.href = 'class_view?id=' + encodeURIComponent(url.searchParams.get('id')) + '&tab=grades';
        return;
      }
      window.location.href = url.href;
    }, true);

    var $f = win.jQuery;
    if ($f) {
      $f(doc).on('show.bs.modal shown.bs.modal', '.modal', function () {
        var r = frame.getBoundingClientRect();
        var top = Math.max(0, -r.top);
        this.style.top = top + 'px';
        this.style.bottom = 'auto';
        this.style.height = window.innerHeight + 'px';
      });
    }
    win.addEventListener('beforeunload', function () { wrap.classList.remove('is-ready'); });
  }

  function prepare() {
    var doc, win;
    try { doc = frame.contentDocument; win = frame.contentWindow; } catch (e) { wrap.classList.add('is-ready'); return; }
    if (!doc || !doc.body) return;
    doc.documentElement.classList.add('cl-embed', 'cl-embed-' + kind);
    if (!doc.getElementById('clEmbedStyle')) {
      var st = doc.createElement('style');
      st.id = 'clEmbedStyle';
      st.textContent = EMBED_CSS;
      (doc.head || doc.documentElement).appendChild(st);
    }
    if (kind === 'performance') filterPerformance(doc);
    bindLinks(doc, win);
    fitHeight();
    wrap.classList.add('is-ready');
    if (win.ResizeObserver) {
      try {
        new win.ResizeObserver(function () {
          clearTimeout(resizeTimer);
          resizeTimer = setTimeout(fitHeight, 60);
        }).observe(doc.querySelector('.sd-main') || doc.body);
      } catch (e) {}
    }
    setTimeout(fitHeight, 400);
    setTimeout(fitHeight, 1500);
  }

  frame.addEventListener('load', prepare);
  window.addEventListener('resize', function () {
    clearTimeout(resizeTimer);
    resizeTimer = setTimeout(fitHeight, 120);
  });
  setInterval(fitHeight, 2000);
})();
</script>
<?php endif; ?>
<?php if(!$isTeacher): ?>
<script>
(function () {
  var nav = document.querySelector('.cv-nav-tabs');
  var active = nav ? nav.querySelector('.cv-tab-item.active') : null;
  if (!active || nav.scrollWidth <= nav.clientWidth) return;
  var offset = active.getBoundingClientRect().left - nav.getBoundingClientRect().left + nav.scrollLeft;
  nav.scrollLeft = Math.max(0, offset - (nav.clientWidth - active.offsetWidth) / 2);
})();
</script>
<?php endif; ?>
</body>
</html>
