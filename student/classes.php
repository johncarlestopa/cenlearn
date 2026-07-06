<?php
include '../includes/session.php';
include '../includes/conn.php';

$uc = $conn->real_escape_string($user['user_code']);

$pg_res = $conn->query("SELECT * FROM published_grades WHERE student_code='$uc'");
$publishedGradesMap = [];
while($r = $pg_res->fetch_assoc()) {
    $publishedGradesMap[$r['class_id']][$r['term']] = $r;
}

// Auto-migrate history columns
$conn->query("ALTER TABLE `classes`
    ADD COLUMN IF NOT EXISTS `school_year` varchar(20) DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS `is_archived` tinyint(1) NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS `archived_at` datetime DEFAULT NULL");

$uq = $conn->query("SELECT * FROM users WHERE user_code='$uc'");
if($uq->num_rows > 0) $user = array_merge($user, $uq->fetch_assoc());

// If program_code, year_level, or section is missing, try to fetch from TechnoPal API
if(empty($user['program_code']) || empty($user['program_description']) || empty($user['year_level']) || empty($user['section'])){
    $ch = curl_init('https://bagocitycollege.com/BCCWeb/TPLoginAPI');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query([
            'txtUserName' => $uc,
            'txtPassword' => '',
        ]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => 8,
        CURLOPT_USERAGENT      => 'Mozilla/5.0',
        CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
    ]);
    $raw = curl_exec($ch);
    $curl_err = curl_error($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if(!$curl_err && $http_code == 200 && $raw){
        $cleaned = mb_convert_encoding($raw, 'UTF-8', 'UTF-8');
        $cleaned = iconv('UTF-8', 'UTF-8//IGNORE', $cleaned);
        $api_data = json_decode(trim($cleaned), true);
        if(is_array($api_data) && !empty($api_data['program_code'])){
            $pc = $conn->real_escape_string($api_data['program_code'] ?? '');
            $pd = $conn->real_escape_string($api_data['program_description'] ?? '');
            $yl = intval($api_data['year_level'] ?? 0);
            $sec = $conn->real_escape_string($api_data['section'] ?? '');
            $fn = $conn->real_escape_string($api_data['first_name'] ?? '');
            $mn = $conn->real_escape_string($api_data['middle_name'] ?? '');
            $ln = $conn->real_escape_string($api_data['last_name'] ?? '');
            $now = date('Y-m-d H:i:s');
            
            $conn->query("UPDATE users SET program_code='$pc', program_description='$pd', year_level=$yl, section='$sec', first_name='$fn', middle_name='$mn', last_name='$ln', api_cached_at='$now' WHERE user_code='$uc'");
            
            // Refresh user data with updated values
            $uq = $conn->query("SELECT * FROM users WHERE user_code='$uc'");
            if($uq->num_rows > 0) $user = array_merge($user, $uq->fetch_assoc());
        }
    }
}

$user['program_code'] = $user['program_code'] ?? '';
$user['year_level']   = $user['year_level']   ?? '';
$user['section']      = $user['section']       ?? '';
$isGraduated = !empty($user['graduated_at']) || strtoupper($user['user_group'] ?? '') === 'ALUMNI';

// Helper: format schedule_json + room into a readable string
function formatSchedule($scheduleJson, $room = '') {
    if(empty($scheduleJson)) return '';
    $sched = json_decode($scheduleJson, true);
    if(!is_array($sched) || count($sched) === 0) return '';
    $parts = [];
    foreach($sched as $s) {
        if(empty($s['day'])) continue;
        $start = !empty($s['start']) ? date('g:i A', strtotime($s['start'])) : '';
        $end   = !empty($s['end'])   ? date('g:i A', strtotime($s['end']))   : '';
        $time  = ($start && $end) ? "$start – $end" : '';
        $parts[] = $s['day'] . ($time ? ' ' . $time : '');
    }
    $out = implode(' &bull; ', $parts);
    if(!empty($room)) $out .= ' &nbsp;<span style="opacity:.7;">&bull; ' . htmlspecialchars($room) . '</span>';
    return $out;
}

// Auto-create confirmations table if missing
$conn->query("CREATE TABLE IF NOT EXISTS `class_confirmations` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `class_id` int(11) NOT NULL,
  `student_code` varchar(50) NOT NULL,
  `status` enum('pending','accepted','declined') NOT NULL DEFAULT 'pending',
  `responded_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `class_student` (`class_id`,`student_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

// Active classes — only show accepted (confirmed) classes
$my_classes = $conn->query("
    SELECT c.*, u.first_name AS teacher_first, u.last_name AS teacher_last,
           COALESCE(cc.status,'pending') AS confirm_status
    FROM class_members cm JOIN classes c ON cm.class_id=c.id
    LEFT JOIN users u ON c.teacher_code=u.user_code
    LEFT JOIN class_confirmations cc ON cc.class_id=c.id AND cc.student_code='$uc'
    WHERE cm.user_code='$uc' AND c.teacher_code!='$uc'
      AND (c.is_archived=0 OR c.is_archived IS NULL)
      AND COALESCE(cc.status,'pending') = 'accepted'
    ORDER BY cm.joined_at DESC
");
$classCount = $my_classes->num_rows;

// Count pending confirmations for the inbox badge
$pendingConfirmQ = $conn->query("
    SELECT COUNT(*) AS c FROM class_members cm
    JOIN classes c ON cm.class_id=c.id
    LEFT JOIN class_confirmations cc ON cc.class_id=c.id AND cc.student_code='$uc'
    WHERE cm.user_code='$uc' AND c.teacher_code!='$uc'
      AND (c.is_archived=0 OR c.is_archived IS NULL)
      AND (cc.status='pending' OR cc.status IS NULL)
");
$pendingConfirmCount = $pendingConfirmQ ? (int)$pendingConfirmQ->fetch_assoc()['c'] : 0;

// Archived enrolled classes (history)
$archived_classes = $conn->query("
    SELECT c.*, u.first_name AS teacher_first, u.last_name AS teacher_last
    FROM class_members cm JOIN classes c ON cm.class_id=c.id
    LEFT JOIN users u ON c.teacher_code=u.user_code
    WHERE cm.user_code='$uc' AND c.teacher_code!='$uc'
      AND c.is_archived=1
    ORDER BY c.archived_at DESC
");
$archivedCount = $archived_classes->num_rows;

$available_classes = null;
if(!$isGraduated){
    $pc  = $conn->real_escape_string(strtoupper($user['program_code']));
    $yl  = intval($user['year_level']);
    $sec = $conn->real_escape_string(strtoupper($user['section']));
    $available_classes = $conn->query("
        SELECT c.*, u.first_name AS teacher_first, u.last_name AS teacher_last
        FROM classes c LEFT JOIN users u ON c.teacher_code=u.user_code
        WHERE c.teacher_code!='$uc'
          AND (c.is_archived=0 OR c.is_archived IS NULL)
          AND NOT EXISTS (SELECT 1 FROM class_members cm WHERE cm.class_id=c.id AND cm.user_code='$uc')
          AND (c.program_code='' OR c.program_code IS NULL OR UPPER(c.program_code)='$pc')
          AND (c.year_level=0 OR c.year_level IS NULL OR c.year_level=$yl)
          AND (c.section='' OR c.section IS NULL OR UPPER(c.section)='$sec')
        ORDER BY c.created_at DESC
    ");
}

$initials = strtoupper(substr($user['first_name'],0,1).substr($user['last_name'],0,1));
$availCount = $available_classes ? $available_classes->num_rows : 0;

$palette = ['#1792bb','#10b981','#8b5cf6','#f59e0b','#ef4444','#06b6d4','#ec4899','#0ea5e9'];
$icons   = ['fa-calculator','fa-flask','fa-book','fa-globe','fa-code','fa-pencil','fa-music','fa-leaf'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>CenLearn — My Classes</title>
  <link rel="stylesheet" href="../bower_components/bootstrap/dist/css/bootstrap.min.css">
  <link rel="stylesheet" href="../bower_components/font-awesome/css/font-awesome.min.css">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="../dist/css/cenlearn.css">
  <style>
    *, *::before, *::after { box-sizing: border-box; }
    html,body{margin:0;padding:0;overflow-x:hidden;}
    body { font-family: 'Inter', sans-serif; background: #f0f4f8; color: #1e293b; }

    /* ── Sidebar ── */
    .s-sidebar {
      position: fixed; top: 0; left: 0; width: 260px; height: 100vh;
      background: linear-gradient(180deg, #0c1a2e 0%, #0f2d4a 55%, #0f5f80 100%);
      display: flex; flex-direction: column; z-index: 200; transition: transform .3s cubic-bezier(.4,0,.2,1);
      transform: translateX(-260px);
    }
    .s-sidebar.open{transform: translateX(0);}
    @media(min-width: 901px){.s-sidebar{transform: translateX(0);}}
    .s-brand { padding: 22px 20px 16px; border-bottom: 1px solid rgba(255,255,255,.07); }
    .s-logo {
      width: 40px; height: 40px; border-radius: 10px;
      background: linear-gradient(135deg, #1792bb, #0f5f80);
      display: inline-flex; align-items: center; justify-content: center;
      margin-bottom: 8px; box-shadow: 0 4px 14px rgba(23,146,187,.4);
    }
    .s-logo i { color: #fff; font-size: 17px; }
    .s-brand h2 { color: #fff; font-size: 18px; font-weight: 800; margin: 0; }
    .s-brand h2 span { color: #38bdf8; }
    .s-brand p { color: rgba(255,255,255,.3); font-size: 10px; margin: 2px 0 0; }
    .s-nav { flex: 1; padding: 10px 0; overflow-y: auto; }
    .s-nav-sec { padding: 10px 20px 4px; font-size: 9px; font-weight: 700; color: rgba(255,255,255,.22); letter-spacing: 1.5px; text-transform: uppercase; }
    .s-nav ul { list-style: none; margin: 0; padding: 0; }
    .s-nav li a {
      display: flex; align-items: center; gap: 10px; padding: 10px 20px;
      color: rgba(255,255,255,.55); text-decoration: none; font-size: 13px; font-weight: 500;
      transition: all .18s; border-left: 3px solid transparent;
    }
    .s-nav li a:hover { background: rgba(255,255,255,.06); color: #fff; }
    .s-nav li.active a { background: rgba(56,189,248,.12); color: #fff; border-left-color: #38bdf8; }
    .s-nav li a i { width: 16px; text-align: center; font-size: 13px; }
    .s-footer { padding: 14px 20px; border-top: 1px solid rgba(255,255,255,.07); }
    .s-user { display: flex; align-items: center; gap: 10px; margin-bottom: 10px; }
    .s-av {
      width: 36px; height: 36px; border-radius: 9px;
      background: linear-gradient(135deg, #1792bb, #0f5f80);
      display: flex; align-items: center; justify-content: center;
      font-size: 13px; font-weight: 800; color: #fff; flex-shrink: 0;
    }
    .s-meta strong { display: block; color: #fff; font-size: 12px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 160px; }
    .s-meta span { color: rgba(255,255,255,.38); font-size: 10px; }
    .s-out {
      display: flex; align-items: center; justify-content: center; gap: 6px;
      padding: 8px; width: 100%; background: rgba(255,255,255,.06);
      color: rgba(255,255,255,.55); border: 1px solid rgba(255,255,255,.1);
      border-radius: 8px; font-size: 12px; font-weight: 500; text-decoration: none; transition: all .18s;
    }
    .s-out:hover { background: rgba(255,255,255,.12); color: #fff; }

    /* ── Main layout ── */
    .mc-main { margin-left:0; min-height: 100vh; display: flex; flex-direction: column; transition: margin 0s;}
    @media(min-width:901px){.mc-main{margin-left: 260px;}}
    .mc-topbar {
      background: #fff; padding: 0 28px; height: 62px;
      display: flex; align-items: center; justify-content: space-between;
      border-bottom: 1px solid #e2e8f0; position: sticky; top: 0; z-index: 50;
      box-shadow: 0 1px 4px rgba(0,0,0,.04);
    }
    .mc-topbar h3 { font-size: 16px; font-weight: 700; color: #0f172a; margin: 0; }
    .mc-topbar p { font-size: 12px; color: #64748b; margin: 0; }
    .mc-content { padding: 26px 28px 52px; flex: 1; }

    /* ── Stats strip ── */
    .stats-strip {
      display: flex; gap: 14px; margin-bottom: 24px; flex-wrap: wrap;
    }
    .stat-pill {
      display: flex; align-items: center; gap: 9px;
      background: #fff; border: 1px solid #e2e8f0; border-radius: 12px;
      padding: 10px 16px; flex: 1; min-width: 130px;
    }
    .stat-pill .sp-icon {
      width: 36px; height: 36px; border-radius: 9px;
      display: flex; align-items: center; justify-content: center; flex-shrink: 0;
    }
    .stat-pill .sp-icon i { font-size: 15px; }
    .stat-pill strong { display: block; font-size: 20px; font-weight: 800; color: #0f172a; line-height: 1; }
    .stat-pill span { font-size: 11px; color: #64748b; font-weight: 500; }

    /* ── Search ── */
    .search-row { display: flex; align-items: center; gap: 10px; margin-bottom: 20px; }
    .search-box { position: relative; flex: 1; }
    .search-box input {
      width: 100%; padding: 10px 14px 10px 40px;
      border: 1.5px solid #e2e8f0; border-radius: 11px;
      font-size: 13px; font-family: 'Inter', sans-serif;
      background: #fff; color: #1e293b; transition: border-color .2s, box-shadow .2s;
    }
    .search-box input:focus { outline: none; border-color: #1792bb; box-shadow: 0 0 0 3px rgba(23,146,187,.1); }
    .search-box i { position: absolute; left: 13px; top: 50%; transform: translateY(-50%); color: #94a3b8; font-size: 13px; }

    /* ── Section header ── */
    .sec-hdr { display: flex; align-items: center; justify-content: space-between; margin-bottom: 16px; }
    .sec-hdr h4 { font-size: 14px; font-weight: 700; color: #0f172a; margin: 0; display: flex; align-items: center; gap: 7px; }
    .sec-hdr .badge-count {
      background: #f1f5f9; color: #64748b; padding: 2px 9px;
      border-radius: 99px; font-size: 11px; font-weight: 600;
    }

    /* ── Cards grid ── */
    .classes-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(290px, 1fr)); gap: 18px; }

    /* ── Class card ── */
    .cc {
      background: #fff; border-radius: 18px; border: 1px solid #e8edf2;
      overflow: hidden; display: flex; flex-direction: column;
      transition: box-shadow .22s, transform .22s;
    }
    .cc:hover { box-shadow: 0 12px 36px rgba(0,0,0,.1); transform: translateY(-3px); }

    .cc-banner {
      height: 96px; position: relative; overflow: hidden;
      display: flex; align-items: flex-end; padding: 14px 18px;
    }
    .cc-banner::before {
      content: ''; position: absolute; inset: 0;
      background: radial-gradient(circle at 80% 20%, rgba(255,255,255,.18) 0%, transparent 60%);
    }
    .cc-banner-dots {
      position: absolute; inset: 0; opacity: .1;
      background-image: radial-gradient(circle, #fff 1px, transparent 1px);
      background-size: 16px 16px;
    }
    .cc-banner-icon {
      position: absolute; top: 14px; right: 16px;
      width: 38px; height: 38px; border-radius: 10px;
      background: rgba(255,255,255,.22); backdrop-filter: blur(6px);
      display: flex; align-items: center; justify-content: center;
    }
    .cc-banner-icon i { color: #fff; font-size: 16px; }
    .cc-banner h5 {
      position: relative; z-index: 1; color: #fff;
      font-size: 16px; font-weight: 800; margin: 0; line-height: 1.25;
      text-shadow: 0 1px 8px rgba(0,0,0,.25); padding-right: 52px;
    }

    .cc-body { padding: 14px 18px 10px; flex: 1; }
    .cc-subject {
      font-size: 12px; color: #64748b; margin-bottom: 10px;
      display: flex; align-items: center; gap: 5px; font-weight: 500;
    }
    .cc-chips { display: flex; flex-wrap: wrap; gap: 6px; }
    .chip {
      display: inline-flex; align-items: center; gap: 4px;
      padding: 3px 9px; border-radius: 99px; font-size: 11px; font-weight: 600;
    }
    .chip i { font-size: 9px; }
    .chip-teacher { background: #eff6ff; color: #1d4ed8; }
    .chip-prog    { background: #f0fdf4; color: #166534; }
    .chip-year    { background: #fef3c7; color: #92400e; }
    .chip-sec     { background: #fdf4ff; color: #7e22ce; }
    .chip-sched   { background: #fff7ed; color: #c2410c; }

    .cc-footer { padding: 12px 18px; border-top: 1px solid #f1f5f9; display: flex; gap: 8px; }
    .btn-open {
      flex: 1; display: flex; align-items: center; justify-content: center; gap: 7px;
      padding: 10px; border-radius: 10px; font-size: 13px; font-weight: 700;
      font-family: 'Inter', sans-serif; text-decoration: none; border: none;
      cursor: pointer; transition: opacity .15s, transform .1s; color: #fff;
    }
    .btn-open:hover { opacity: .88; color: #fff; text-decoration: none; transform: translateY(-1px); }
    .btn-join { background: linear-gradient(135deg, #10b981, #059669); }

    /* ── Available section banner ── */
    .avail-notice {
      background: linear-gradient(135deg, #eff6ff, #dbeafe);
      border: 1px solid #bfdbfe; border-radius: 14px;
      padding: 14px 18px; margin-bottom: 18px;
      display: flex; align-items: center; gap: 12px;
    }
    .avail-notice .an-icon {
      width: 40px; height: 40px; border-radius: 10px;
      background: linear-gradient(135deg, #3b82f6, #1d4ed8);
      display: flex; align-items: center; justify-content: center; flex-shrink: 0;
    }
    .avail-notice .an-icon i { color: #fff; font-size: 16px; }
    .avail-notice strong { display: block; font-size: 13px; font-weight: 700; color: #1d4ed8; }
    .avail-notice span { font-size: 12px; color: #3b82f6; }

    /* ── Empty state ── */
    .empty-state {
      text-align: center; padding: 64px 24px;
      background: #fff; border-radius: 18px; border: 1px solid #e2e8f0;
    }
    .empty-icon {
      width: 76px; height: 76px; border-radius: 50%;
      background: linear-gradient(135deg, rgba(23,146,187,.08), rgba(23,146,187,.03));
      border: 2px dashed rgba(23,146,187,.22);
      display: flex; align-items: center; justify-content: center; margin: 0 auto 18px;
    }
    .empty-icon i { font-size: 30px; color: rgba(23,146,187,.45); }
    .empty-state h5 { font-size: 16px; font-weight: 700; color: #374151; margin: 0 0 6px; }
    .empty-state p { font-size: 13px; color: #94a3b8; margin: 0; }

    footer.mc-footer {
      text-align: center; padding: 14px; font-size: 11px;
      color: #94a3b8; border-top: 1px solid #e2e8f0; background: #fff;
    }

    /* ── Responsive ── */
    @media (max-width: 768px) {
      .mc-content { padding: 16px 14px 40px; }
    }

    /* ── Tab switcher ── */
    .tab-bar{display:flex;gap:4px;background:#fff;border:1px solid #e2e8f0;border-radius:12px;padding:5px;margin-bottom:20px;}
    .tab-btn{display:inline-flex;align-items:center;gap:6px;padding:8px 18px;border:none;background:transparent;border-radius:8px;font-size:13px;font-weight:600;color:#64748b;cursor:pointer;font-family:'Inter',sans-serif;transition:all .15s;white-space:nowrap;}
    .tab-btn:hover{background:#f1f5f9;color:#0f172a;}
    .tab-btn.active{background:linear-gradient(135deg,#1792bb,#0f5f80);color:#fff;box-shadow:0 2px 8px rgba(23,146,187,.3);}
    .tab-btn .tab-badge{background:rgba(255,255,255,.25);color:#fff;padding:1px 7px;border-radius:99px;font-size:10px;font-weight:700;}
    .tab-btn:not(.active) .tab-badge{background:#f1f5f9;color:#64748b;}
    .tab-panel{display:none;}
    .tab-panel.active{display:block;}
    /* Archived card style */
    .cc.archived{opacity:.85;}
    .cc.archived .cc-banner{filter:grayscale(25%);}
    .chip-archive{background:#fef3c7;color:#92400e;}
  </style>
</head>
<body>
<div class="cl-sidebar-overlay" id="sidebarOverlay" onclick="closeSidebar()"></div>

<aside class="s-sidebar" id="sidebar">
  <div class="s-brand">
    <div class="s-logo"><i class="fa fa-graduation-cap"></i></div>
    <h2>Cen<span>Learn</span></h2>
    <p>Learning Management System</p>
  </div>
  <nav class="s-nav">
    <div class="s-nav-sec">Student Menu</div>
    <ul>
      <li><a href="dashboard.php"><i class="fa fa-th-large"></i> Dashboard</a></li>
      <li class="active"><a href="classes.php"><i class="fa fa-book"></i> My Classes</a></li>
      <li><a href="program.php"><i class="fa fa-university"></i> My Program</a></li>
      <li><a href="inbox.php"><i class="fa fa-inbox"></i> Inbox <?php if($pendingConfirmCount > 0): ?><span style="background:#ef4444;color:#fff;border-radius:99px;padding:1px 7px;font-size:10px;font-weight:700;margin-left:4px;"><?php echo $pendingConfirmCount; ?></span><?php endif; ?></a></li>
    </ul>
  </nav>
  <div class="s-footer">
    <div class="s-user">
      <div class="s-av"><?php echo $initials; ?></div>
      <div class="s-meta">
        <strong><?php echo htmlspecialchars($user['first_name'].' '.$user['last_name']); ?></strong>
        <span>Student &bull; <?php echo htmlspecialchars($user['program_code'] ?: 'No program'); ?></span>
      </div>
    </div>
    <a href="../logout.php" class="s-out"><i class="fa fa-sign-out"></i> Sign Out</a>
  </div>
</aside>

<div class="mc-main">
  <header class="mc-topbar">
    <div style="display:flex;align-items:center;gap:12px;">
      <button class="cl-hamburger" onclick="openSidebar()" aria-label="Menu"><i class="fa fa-bars"></i></button>
      <div>
        <h3>My Classes</h3>
        <p><?php echo $classCount; ?> class<?php echo $classCount!==1?'es':''; ?> enrolled<?php echo $pendingConfirmCount>0?' &bull; '.$pendingConfirmCount.' pending':''; ?><?php echo $availCount>0?' &bull; '.$availCount.' available':''; ?></p>
      </div>
    </div>
  </header>

  <div class="mc-content">

    <!-- Stats strip -->
    <div class="stats-strip">
      <div class="stat-pill">
        <div class="sp-icon" style="background:#eff6ff;"><i class="fa fa-book" style="color:#1792bb;"></i></div>
        <div><strong><?php echo $classCount; ?></strong><span>Enrolled</span></div>
      </div>
      <?php if($availCount > 0): ?>
      <div class="stat-pill">
        <div class="sp-icon" style="background:#f0fdf4;"><i class="fa fa-star" style="color:#10b981;"></i></div>
        <div><strong><?php echo $availCount; ?></strong><span>Available</span></div>
      </div>
      <?php endif; ?>
      <div class="stat-pill">
        <div class="sp-icon" style="background:#fef3c7;"><i class="fa fa-history" style="color:#92400e;"></i></div>
        <div><strong><?php echo $archivedCount; ?></strong><span>History</span></div>
      </div>
      <?php if($user['program_code']): ?>
      <div class="stat-pill">
        <div class="sp-icon" style="background:#fdf4ff;"><i class="fa fa-university" style="color:#8b5cf6;"></i></div>
        <div><strong style="font-size:14px;"><?php echo htmlspecialchars($user['program_code']); ?></strong><span>Program</span></div>
      </div>
      <?php endif; ?>
      <?php if($user['year_level']): ?>
      <div class="stat-pill">
        <div class="sp-icon" style="background:#fef3c7;"><i class="fa fa-calendar" style="color:#f59e0b;"></i></div>
        <div><strong>Year <?php echo $user['year_level']; ?></strong><span>Level</span></div>
      </div>
      <?php endif; ?>
    </div>

    <!-- Tab bar -->
    <div class="tab-bar">
      <button class="tab-btn active" onclick="switchTab('tab-active',this)">
        <i class="fa fa-book"></i> My Classes
        <span class="tab-badge"><?php echo $classCount; ?></span>
      </button>
      <button class="tab-btn" onclick="switchTab('tab-history',this)">
        <i class="fa fa-history"></i> History
        <span class="tab-badge"><?php echo $archivedCount; ?></span>
      </button>
    </div>

    <!-- ── ACTIVE CLASSES TAB ── -->
    <div class="tab-panel active" id="tab-active">

      <?php if($classCount > 0): ?>
      <div class="search-row">
        <div class="search-box">
          <i class="fa fa-search"></i>
          <input type="text" id="classSearch" placeholder="Search by class name, subject, or teacher…" oninput="filterCards()">
        </div>
      </div>
      <?php endif; ?>

      <?php if($classCount === 0): ?>
      <div class="empty-state">
        <div class="empty-icon"><i class="fa fa-book"></i></div>
        <h5>No classes yet</h5>
        <p>You'll be enrolled automatically when your teacher creates a class matching your profile.</p>
      </div>
      <?php else: ?>
      <div class="sec-hdr">
        <h4><i class="fa fa-book" style="color:#1792bb;"></i> Enrolled Classes</h4>
        <span class="badge-count" id="visibleCount"><?php echo $classCount; ?> classes</span>
      </div>
      <div class="classes-grid" id="classesGrid">
        <?php
        $ci = 0;
        while($c = $my_classes->fetch_assoc()):
          $color = $palette[$ci % count($palette)];
          $icon  = $icons[$ci % count($icons)];
          $ci++;
          $teacherName = trim($c['teacher_first'].' '.$c['teacher_last']);
          $isPending   = ($c['confirm_status'] === 'pending');
        ?>
        <div class="cc" data-name="<?php echo strtolower(htmlspecialchars($c['class_name'].' '.$c['subject'].' '.$teacherName)); ?>">
          <div class="cc-banner" style="background:<?php echo $color; ?>;<?php echo $isPending ? 'filter:saturate(0.7);' : ''; ?>">
            <div class="cc-banner-dots"></div>
            <div class="cc-banner-icon"><i class="fa <?php echo $icon; ?>"></i></div>
            <h5><?php echo htmlspecialchars($c['class_name']); ?></h5>
          </div>
          <div class="cc-body">
            <?php if($isPending): ?>
            <div style="display:flex;align-items:center;gap:6px;background:#fff7ed;border:1px solid #fed7aa;border-radius:8px;padding:6px 10px;margin-bottom:10px;font-size:11px;font-weight:600;color:#c2410c;">
              <i class="fa fa-clock-o"></i> Schedule pending — <a href="inbox.php" style="color:#c2410c;text-decoration:underline;">Review in Inbox</a>
            </div>
            <?php endif; ?>
            <?php if($c['subject']): ?>
            <div class="cc-subject"><i class="fa fa-tag"></i><?php echo htmlspecialchars($c['subject']); ?></div>
            <?php endif; ?>
            <div class="cc-chips">
              <span class="chip chip-teacher"><i class="fa fa-user"></i><?php echo htmlspecialchars($teacherName); ?></span>
              <?php if($c['program_code']): ?><span class="chip chip-prog"><i class="fa fa-university"></i><?php echo htmlspecialchars($c['program_code']); ?></span><?php endif; ?>
              <?php if($c['year_level']): ?><span class="chip chip-year"><i class="fa fa-calendar"></i>Year <?php echo $c['year_level']; ?></span><?php endif; ?>
              <?php if($c['section']): ?><span class="chip chip-sec"><i class="fa fa-users"></i>Sec <?php echo htmlspecialchars($c['section']); ?></span><?php endif; ?>
            </div>
            <?php
            $schedDisplay = formatSchedule($c['schedule_json'] ?? '', $c['schedule_room'] ?? '');
            if($schedDisplay): ?>
            <div style="display:flex;align-items:flex-start;gap:7px;margin-top:8px;padding:7px 10px;background:#fff7ed;border:1px solid #fed7aa;border-radius:8px;font-size:11px;color:#92400e;line-height:1.5;">
              <i class="fa fa-clock-o" style="margin-top:1px;flex-shrink:0;"></i>
              <span><?php echo $schedDisplay; ?></span>
            </div>
            <?php endif; ?>
            <?php
            $hasGrades = false;
            $gradesHtml = '';
            if (isset($publishedGradesMap[$c['id']])) {
                foreach (['midterm', 'final'] as $t) {
                    if (isset($publishedGradesMap[$c['id']][$t])) {
                        $pg = $publishedGradesMap[$c['id']][$t];
                        $termLabel = ucfirst($t);
                        $statusColor = $pg['remarks'] === 'Passed' ? '#166534' : '#991b1b';
                        $statusBg = $pg['remarks'] === 'Passed' ? '#dcfce7' : '#fee2e2';
                        $gradesHtml .= "<div style='display:inline-flex; align-items:center; gap:6px; background:#f8fafc; border:1px solid #e2e8f0; border-radius:8px; padding:4px 8px; font-size:11px;'>
                            <strong style='color:#64748b;'>$termLabel:</strong>
                            <span style='font-weight:800; color:#0f172a;'>{$pg['grade']}%</span>
                            <span style='font-weight:700; color:#5b21b6;'>({$pg['transmuted']})</span>
                            <span style='font-weight:800; background:$statusBg; color:$statusColor; padding:1px 5px; border-radius:4px; font-size:10px;'>{$pg['remarks']}</span>
                        </div>";
                        $hasGrades = true;
                    }
                }
            }
            if ($hasGrades):
            ?>
            <div style="margin-top: 12px; display: flex; flex-direction: column; gap: 5px; border-top: 1px dashed #e2e8f0; padding-top: 10px;">
                <span style="font-size:10px; color:#64748b; font-weight:700; text-transform:uppercase; letter-spacing:0.4px;"><i class="fa fa-graduation-cap"></i> Officially Released Grades:</span>
                <div style="display:flex; flex-wrap:wrap; gap:6px;">
                    <?php echo $gradesHtml; ?>
                </div>
            </div>
            <?php endif; ?>
          </div>
          <div class="cc-footer">
            <?php if($isPending): ?>
            <a href="inbox.php" class="btn-open" style="background:#f59e0b;">
              <i class="fa fa-clock-o"></i> Confirm Schedule
            </a>
            <a href="../shared/class_view.php?id=<?php echo $c['id']; ?>" class="btn-open" style="background:<?php echo $color; ?>;flex:0 0 auto;width:44px;padding:10px 0;" title="Preview Class">
              <i class="fa fa-eye"></i>
            </a>
            <?php else: ?>
            <a href="../shared/class_view.php?id=<?php echo $c['id']; ?>" class="btn-open" style="background:<?php echo $color; ?>; flex: 1.2;">
              <i class="fa fa-folder-open"></i> Open Class
            </a>
            <a href="class_record.php?id=<?php echo $c['id']; ?>" class="btn-open" style="background:#0f5f80; flex: 1;">
              <i class="fa fa-table"></i> Record
            </a>
            <?php endif; ?>
          </div>
        </div>
        <?php endwhile; ?>
      </div>
      <?php endif; ?>

      <!-- Available classes -->
      <?php if($available_classes && $available_classes->num_rows > 0): ?>
      <div style="margin-top:36px;">
        <div class="avail-notice">
          <div class="an-icon"><i class="fa fa-star"></i></div>
          <div>
            <strong>Available for You</strong>
            <span><?php echo $available_classes->num_rows; ?> class<?php echo $available_classes->num_rows!==1?'es':''; ?> match your program, year &amp; section</span>
          </div>
        </div>
        <div class="classes-grid">
          <?php
          $ci2 = 0;
          while($c = $available_classes->fetch_assoc()):
            $color2 = $palette[$ci2 % count($palette)];
            $icon2  = $icons[$ci2 % count($icons)];
            $ci2++;
            $teacherName2 = trim($c['teacher_first'].' '.$c['teacher_last']);
          ?>
          <div class="cc" style="opacity:.94;">
            <div class="cc-banner" style="background:<?php echo $color2; ?>;">
              <div class="cc-banner-dots"></div>
              <div class="cc-banner-icon"><i class="fa <?php echo $icon2; ?>"></i></div>
              <h5><?php echo htmlspecialchars($c['class_name']); ?></h5>
            </div>
            <div class="cc-body">
              <?php if($c['subject']): ?>
              <div class="cc-subject"><i class="fa fa-tag"></i><?php echo htmlspecialchars($c['subject']); ?></div>
              <?php endif; ?>
              <div class="cc-chips">
                <span class="chip chip-teacher"><i class="fa fa-user"></i><?php echo htmlspecialchars($teacherName2); ?></span>
                <?php if($c['program_code']): ?><span class="chip chip-prog"><i class="fa fa-university"></i><?php echo htmlspecialchars($c['program_code']); ?></span><?php endif; ?>
                <?php if($c['year_level']): ?><span class="chip chip-year"><i class="fa fa-calendar"></i>Year <?php echo $c['year_level']; ?></span><?php endif; ?>
                <?php if($c['section']): ?><span class="chip chip-sec"><i class="fa fa-users"></i>Sec <?php echo htmlspecialchars($c['section']); ?></span><?php endif; ?>
              </div>
              <?php
              $schedDisplay2 = formatSchedule($c['schedule_json'] ?? '', $c['schedule_room'] ?? '');
              if($schedDisplay2): ?>
              <div style="display:flex;align-items:flex-start;gap:7px;margin-top:8px;padding:7px 10px;background:#fff7ed;border:1px solid #fed7aa;border-radius:8px;font-size:11px;color:#92400e;line-height:1.5;">
                <i class="fa fa-clock-o" style="margin-top:1px;flex-shrink:0;"></i>
                <span><?php echo $schedDisplay2; ?></span>
              </div>
              <?php endif; ?>
            </div>
            <div class="cc-footer">
              <button class="btn-open btn-join" onclick="quickJoin(<?php echo $c['id']; ?>, this)">
                <i class="fa fa-sign-in"></i> Join Class
              </button>
            </div>
          </div>
          <?php endwhile; ?>
        </div>
      </div>
      <?php endif; ?>

    </div><!-- /tab-active -->

    <!-- ── HISTORY TAB ── -->
    <div class="tab-panel" id="tab-history">

      <?php if($archivedCount > 0): ?>
      <div class="search-row">
        <div class="search-box">
          <i class="fa fa-search"></i>
          <input type="text" id="historySearch" placeholder="Search history…" oninput="filterHistory()">
        </div>
      </div>
      <div class="sec-hdr">
        <h4><i class="fa fa-history" style="color:#92400e;"></i> Class History</h4>
        <span class="badge-count"><?php echo $archivedCount; ?> archived</span>
      </div>
      <div class="classes-grid" id="historyGrid">
        <?php
        $ci3 = 0;
        while($c = $archived_classes->fetch_assoc()):
          $color3 = $palette[$ci3 % count($palette)];
          $icon3  = $icons[$ci3 % count($icons)];
          $ci3++;
          $teacherName3 = trim($c['teacher_first'].' '.$c['teacher_last']);
        ?>
        <div class="cc archived" data-name="<?php echo strtolower(htmlspecialchars($c['class_name'].' '.$c['subject'].' '.$teacherName3.' '.($c['school_year']??''))); ?>">
          <div class="cc-banner" style="background:<?php echo $color3; ?>;">
            <div class="cc-banner-dots"></div>
            <div class="cc-banner-icon"><i class="fa <?php echo $icon3; ?>"></i></div>
            <h5><?php echo htmlspecialchars($c['class_name']); ?></h5>
          </div>
          <div class="cc-body">
            <?php if($c['subject']): ?>
            <div class="cc-subject"><i class="fa fa-tag"></i><?php echo htmlspecialchars($c['subject']); ?></div>
            <?php endif; ?>
            <div class="cc-chips">
              <?php if($c['school_year']): ?><span class="chip chip-archive"><i class="fa fa-calendar"></i>S.Y. <?php echo htmlspecialchars($c['school_year']); ?></span><?php endif; ?>
              <span class="chip chip-teacher"><i class="fa fa-user"></i><?php echo htmlspecialchars($teacherName3); ?></span>
              <?php if($c['program_code']): ?><span class="chip chip-prog"><i class="fa fa-university"></i><?php echo htmlspecialchars($c['program_code']); ?></span><?php endif; ?>
              <?php if($c['year_level']): ?><span class="chip chip-year"><i class="fa fa-calendar"></i>Year <?php echo $c['year_level']; ?></span><?php endif; ?>
              <?php if($c['section']): ?><span class="chip chip-sec"><i class="fa fa-users"></i>Sec <?php echo htmlspecialchars($c['section']); ?></span><?php endif; ?>
              <?php if($c['archived_at']): ?><span class="chip" style="background:#f8fafc;color:#64748b;"><i class="fa fa-archive"></i>Archived <?php echo date('M Y', strtotime($c['archived_at'])); ?></span><?php endif; ?>
            </div>
            <?php
            $schedDisplay3 = formatSchedule($c['schedule_json'] ?? '', $c['schedule_room'] ?? '');
            if($schedDisplay3): ?>
            <div style="display:flex;align-items:flex-start;gap:7px;margin-top:8px;padding:7px 10px;background:#fff7ed;border:1px solid #fed7aa;border-radius:8px;font-size:11px;color:#92400e;line-height:1.5;">
              <i class="fa fa-clock-o" style="margin-top:1px;flex-shrink:0;"></i>
              <span><?php echo $schedDisplay3; ?></span>
            </div>
            <?php endif; ?>
          </div>
          <div class="cc-footer">
            <a href="../shared/class_view.php?id=<?php echo $c['id']; ?>" class="btn-open" style="background:<?php echo $color3; ?>;opacity:.85;">
              <i class="fa fa-eye"></i> View Records
            </a>
          </div>
        </div>
        <?php endwhile; ?>
      </div>
      <?php else: ?>
      <div class="empty-state">
        <div class="empty-icon" style="border-color:rgba(245,158,11,.22);background:linear-gradient(135deg,rgba(245,158,11,.08),rgba(245,158,11,.03));">
          <i class="fa fa-history" style="color:rgba(245,158,11,.5);"></i>
        </div>
        <h5>No class history yet</h5>
        <p>Classes from previous school years will appear here once your teacher archives them.</p>
      </div>
      <?php endif; ?>

    </div><!-- /tab-history -->

  </div>
  <footer class="mc-footer">CenLearn &mdash; Powered by TechnoPal</footer>
</div>

<script src="../bower_components/jquery/dist/jquery.min.js"></script>
<script src="../bower_components/bootstrap/dist/js/bootstrap.min.js"></script>
<script>
// ── Tab switching ──────────────────────────────────────────────────────────
function switchTab(tabId, btn){
  document.querySelectorAll('.tab-panel').forEach(function(p){ p.classList.remove('active'); });
  document.querySelectorAll('.tab-btn').forEach(function(b){ b.classList.remove('active'); });
  document.getElementById(tabId).classList.add('active');
  btn.classList.add('active');
}

function filterCards(){
  var q = document.getElementById('classSearch').value.toLowerCase();
  var cards = document.querySelectorAll('#classesGrid .cc');
  var visible = 0;
  cards.forEach(function(c){
    var match = c.dataset.name.includes(q);
    c.style.display = match ? '' : 'none';
    if(match) visible++;
  });
  var el = document.getElementById('visibleCount');
  if(el) el.textContent = visible + ' class' + (visible !== 1 ? 'es' : '');
}

function filterHistory(){
  var q = document.getElementById('historySearch').value.toLowerCase();
  document.querySelectorAll('#historyGrid .cc').forEach(function(c){
    c.style.display = c.dataset.name.includes(q) ? '' : 'none';
  });
}

function quickJoin(classId, btn){
  btn.disabled = true;
  btn.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Joining…';
  $.post('../shared/class_save.php', { action: 'join_by_id', class_id: classId }, function(res){
    if(res.success){
      btn.innerHTML = '<i class="fa fa-check"></i> Joined!';
      setTimeout(function(){ location.reload(); }, 900);
    } else {
      btn.disabled = false;
      btn.innerHTML = '<i class="fa fa-sign-in"></i> Join Class';
      alert(res.msg || 'Could not join.');
    }
  }, 'json');
}

function openSidebar(){ document.getElementById('sidebar').classList.add('open'); document.getElementById('sidebarOverlay').classList.add('active'); }
function closeSidebar(){ document.getElementById('sidebar').classList.remove('open'); document.getElementById('sidebarOverlay').classList.remove('active'); }
</script>
</body>
</html>
</div>

<script src="../bower_components/jquery/dist/jquery.min.js"></script>
<script src="../bower_components/bootstrap/dist/js/bootstrap.min.js"></script>
<script>
function filterCards(){
  var q = document.getElementById('classSearch').value.toLowerCase();
  var cards = document.querySelectorAll('#classesGrid .cc');
  var visible = 0;
  cards.forEach(function(c){
    var match = c.dataset.name.includes(q);
    c.style.display = match ? '' : 'none';
    if(match) visible++;
  });
  var el = document.getElementById('visibleCount');
  if(el) el.textContent = visible + ' class' + (visible !== 1 ? 'es' : '');
}
function quickJoin(classId, btn){
  btn.disabled = true;
  btn.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Joining…';
  $.post('../shared/class_save.php', { action: 'join_by_id', class_id: classId }, function(res){
    if(res.success){
      btn.innerHTML = '<i class="fa fa-check"></i> Joined!';
      setTimeout(function(){ location.reload(); }, 900);
    } else {
      btn.disabled = false;
      btn.innerHTML = '<i class="fa fa-sign-in"></i> Join Class';
      alert(res.msg || 'Could not join.');
    }
  }, 'json');
}
function openSidebar(){ document.getElementById('sidebar').classList.add('open'); document.getElementById('sidebarOverlay').classList.add('active'); }
function closeSidebar(){ document.getElementById('sidebar').classList.remove('open'); document.getElementById('sidebarOverlay').classList.remove('active'); }
</script>
</body>
</html>
