<?php
include '../includes/session.php';
include '../includes/conn.php';

$class_id = intval($_GET['id'] ?? 0);
$uc       = $conn->real_escape_string($user['user_code']);
$role     = strtoupper($user['user_group']);

if(!$class_id){ header('Location: ' . cenlearn_base_url() . '/classes'); exit; }

if (in_array($role, ['SUPERADMIN'])) {
    $cq = $conn->query("SELECT c.*, u.first_name AS tf, u.last_name AS tl FROM classes c LEFT JOIN users u ON UPPER(TRIM(c.teacher_code)) = UPPER(TRIM(u.user_code)) WHERE c.id=$class_id");
} elseif (in_array($role, ['ADMIN', 'HEAD', 'DEPT_HEAD'])) {
    $myDept = $conn->real_escape_string($user['department'] ?? '');
    $cq = $conn->query("SELECT c.*, u.first_name AS tf, u.last_name AS tl FROM classes c LEFT JOIN users u ON UPPER(TRIM(c.teacher_code)) = UPPER(TRIM(u.user_code)) WHERE c.id=$class_id AND (UPPER(TRIM(c.teacher_code))=UPPER(TRIM('$uc')) OR u.department='$myDept' OR c.program_code='$myDept' OR EXISTS (SELECT 1 FROM class_members WHERE class_id=$class_id AND UPPER(TRIM(user_code))=UPPER(TRIM('$uc'))))");
} else {
    $cq = $conn->query("SELECT c.*, u.first_name AS tf, u.last_name AS tl FROM classes c LEFT JOIN users u ON UPPER(TRIM(c.teacher_code)) = UPPER(TRIM(u.user_code)) WHERE c.id=$class_id AND (UPPER(TRIM(c.teacher_code))=UPPER(TRIM('$uc')) OR EXISTS (SELECT 1 FROM class_members WHERE class_id=$class_id AND UPPER(TRIM(user_code))=UPPER(TRIM('$uc'))))");
}
if(!$cq || $cq->num_rows === 0){ die('Access denied.'); }
$class     = $cq->fetch_assoc();
$isTeacher = (in_array($role, ['TEACHER', 'ADMIN', 'HEAD', 'DEPT_HEAD', 'SUPERADMIN']) || strcasecmp($class['teacher_code'] ?? '', $user['user_code'] ?? '') === 0);
$activeSyncTerm = function_exists('cenlearn_get_class_term')
    ? cenlearn_get_class_term($conn, $class_id)
    : 'midterm';
$teacherFullName = trim(($class['tf'] ?? '') . ' ' . ($class['tl'] ?? '')) ?: 'Instructor';

$userName = htmlspecialchars($user['first_name'].' '.$user['last_name']);

// Get sessions
$sessQ = $conn->query("SELECT * FROM live_sessions WHERE class_id=$class_id ORDER BY created_at DESC");
$sessions = [];
while($s = $sessQ->fetch_assoc()) $sessions[] = $s;

$stuJoinSession = null;
if (!$isTeacher) {
    $joinSessId = intval($_GET['join'] ?? 0);
    if ($joinSessId) {
        foreach ($sessions as $s) {
            if (intval($s['id']) === $joinSessId && ($s['status'] ?? '') === 'live' && !empty($s['room_id'])) {
                $stuJoinSession = $s;
                break;
            }
        }
    } else {
        // Allow direct "Join Live" links (e.g. from Student Dashboard / Classes) to enter the active live session
        foreach ($sessions as $s) {
            if (($s['status'] ?? '') === 'live' && !empty($s['room_id'])) {
                $stuJoinSession = $s;
                break;
            }
        }
    }
    if (!$stuJoinSession) {
        header('Location: ' . cenlearn_base_url() . '/class_view?id=' . $class_id . '&tab=online');
        exit;
    }
}

$teacherAutoSession = null;
$teacherAutoAction  = null;
if ($isTeacher) {
    $reqStartId = intval($_GET['start'] ?? 0);
    $reqJoinId  = intval($_GET['join'] ?? 0);
    if ($reqStartId) {
        foreach ($sessions as $s) {
            if (intval($s['id']) === $reqStartId) {
                // STRICT SCHEDULE CHECK: Cannot start before scheduled time
                if (!empty($s['scheduled_at']) && strtotime($s['scheduled_at']) > time()) {
                    header('Location: ' . cenlearn_base_url() . '/class_view?id=' . $class_id . '&tab=online&err=not_time&time=' . urlencode(date('M d, Y • g:i A', strtotime($s['scheduled_at']))));
                    exit;
                }
                $teacherAutoSession = $s;
                $teacherAutoAction  = 'start';
                break;
            }
        }
    } elseif ($reqJoinId) {
        foreach ($sessions as $s) {
            if (intval($s['id']) === $reqJoinId) {
                $teacherAutoSession = $s;
                $teacherAutoAction  = 'join';
                break;
            }
        }
    } else {
        foreach ($sessions as $s) {
            if (($s['status'] ?? '') === 'live') {
                $teacherAutoSession = $s;
                $teacherAutoAction  = 'join';
                break;
            }
        }
        if (!$teacherAutoSession) {
            foreach ($sessions as $s) {
                if (($s['status'] ?? '') === 'scheduled') {
                    // Only auto-pick scheduled sessions whose scheduled time has arrived
                    if (empty($s['scheduled_at']) || strtotime($s['scheduled_at']) <= time()) {
                        $teacherAutoSession = $s;
                        $teacherAutoAction  = 'start';
                        break;
                    }
                }
            }
        }
    }

    if (!$teacherAutoSession) {
        header('Location: ' . cenlearn_base_url() . '/class_view?id=' . $class_id . '&tab=online');
        exit;
    }
}

// Fetch class modules for PowerPoint / presentation share
$pptModules = [];
$pmQ = $conn->query("SELECT id, title, filename, filename AS file_name, original_name, file_size FROM class_modules WHERE class_id=$class_id ORDER BY uploaded_at DESC");
if($pmQ) while($pm = $pmQ->fetch_assoc()) $pptModules[] = $pm;

$accent    = $isTeacher ? '#10b981' : '#1792bb';
$accentDk  = $isTeacher ? '#059669' : '#0f5f80';
$accentRgb = $isTeacher ? '16,185,129' : '23,146,187';
$theme     = $isTeacher ? 'theme-green' : 'theme-blue';
$dashLink  = cenlearn_base_url() . '/dashboard';

// Fetch enrolled student roster for Teacher Monitoring Dashboard
$enrolledStudents = [];
if ($isTeacher) {
    $enQ = $conn->query("
        SELECT u.user_code, u.first_name, u.last_name, u.program_code, u.year_level, u.section
        FROM class_members cm
        JOIN users u ON UPPER(TRIM(cm.user_code)) = UPPER(TRIM(u.user_code))
        WHERE cm.class_id = $class_id AND UPPER(TRIM(u.user_group)) = 'STUDENT'
        ORDER BY u.last_name ASC, u.first_name ASC
    ");
    if ($enQ) {
        while ($er = $enQ->fetch_assoc()) {
            $enrolledStudents[] = [
                'code'    => trim((string)($er['user_code'] ?? '')),
                'name'    => trim(($er['first_name'] ?? '') . ' ' . ($er['last_name'] ?? '')) ?: trim((string)($er['user_code'] ?? 'Student')),
                'program' => trim((string)($er['program_code'] ?? '')),
                'year'    => trim((string)($er['year_level'] ?? '')),
                'section' => trim((string)($er['section'] ?? ''))
            ];
        }
    }
}

$iceServers = cenlearn_get_live_ice_servers();
$iceServersJson = json_encode($iceServers);
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <title>CenLearn — Bago City College</title>
  <link rel="icon" type="image/png" sizes="32x32" href="<?php echo cenlearn_base_url(); ?>/dist/img/favicon-32x32.png">
  <link rel="icon" type="image/png" sizes="16x16" href="<?php echo cenlearn_base_url(); ?>/dist/img/favicon-16x16.png">
  <link rel="shortcut icon" href="<?php echo cenlearn_base_url(); ?>/dist/img/favicon.ico">
  <link rel="apple-touch-icon" href="<?php echo cenlearn_base_url(); ?>/dist/img/favicon.png">
  <link rel="stylesheet" href="<?php echo cenlearn_base_url(); ?>/bower_components/bootstrap/dist/css/bootstrap.min.css">
  <link rel="stylesheet" href="<?php echo cenlearn_base_url(); ?>/bower_components/font-awesome/css/font-awesome.min.css">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="<?php echo cenlearn_base_url(); ?>/dist/css/cenlearn.css">
  <?php if(!$isTeacher): ?>
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="<?php echo cenlearn_base_url(); ?>/dist/css/cenlearn-student-ui.css?v=1.6">
  <?php endif; ?>
  <style>
    /* ── Base ── */
    *, *::before, *::after { box-sizing: border-box; }
    body { background: #0a0f1e; overflow: hidden; font-family: 'Inter', sans-serif; }

    /* ── Layout shell ── */
    .lc-topbar {
      position: fixed; top: 0; left: 0; right: 0; height: 58px;
      background: rgba(10,15,30,.97); border-bottom: 1px solid rgba(255,255,255,.07);
      display: flex; align-items: center; justify-content: space-between;
      padding: 0 18px; z-index: 100; backdrop-filter: blur(12px); gap: 12px;
      transition: left .25s;
    }
    .lc-topbar-left  { display: flex; align-items: center; gap: 10px; min-width: 0; flex: 1; }
    .lc-topbar-right { display: flex; align-items: center; gap: 8px; flex-shrink: 0; }
    .lc-class-name {
      font-size: 14px; font-weight: 700; color: #f1f5f9;
      white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 260px;
    }
    .lc-live-badge {
      display: inline-flex; align-items: center; gap: 5px;
      background: #ef4444; color: #fff; padding: 3px 10px;
      border-radius: 99px; font-size: 11px; font-weight: 700; flex-shrink: 0;
    }
    .lc-live-dot { width: 7px; height: 7px; border-radius: 50%; background: #fff; animation: blink 1.4s infinite; }
    @keyframes blink { 0%,100%{opacity:1} 50%{opacity:.3} }

    /* ── Main content area ── */
    .lc-main {
      position: fixed; top: 58px; left: 0; right: 0; bottom: 0;
      background: #0a0f1e; overflow: hidden;
      display: flex; flex-direction: column;
      transition: left .25s;
    }
    /* Old sidebar sits outside the call. Keep the online class full width. */
    .t-sidebar,
    .stu-sb,
    #sidebar,
    .cl-hamburger {
      display: none !important;
      pointer-events: none !important;
    }
    body.in-call .lc-topbar { left: 0 !important; }
    body.in-call .lc-main   { left: 0 !important; }
    body.in-call #lcControls::before { width: 0 !important; }

    /* ── Dashboard panel (erased in favor of class_view online tab) ── */
    #dashPanel {
      display: none !important;
    }
    .lc-card {
      background: #111827; border: 1px solid rgba(255,255,255,.07);
      border-radius: 16px;
    }
    .lc-card-hdr-wrap {
      flex-shrink: 0;
    }
    .lc-card-hdr {
      padding: 15px 20px;
      display: flex; align-items: center; justify-content: space-between;
    }
    .lc-card-hdr h3 {
      font-size: 14px; font-weight: 700; color: #f1f5f9; margin: 0;
      display: flex; align-items: center; gap: 8px;
    }
    .lc-card-hdr h3 i { color: <?php echo $accent; ?>; }
    .lc-card-sessions {
      flex: 1; min-height: 0;
      overflow: hidden;
      display: flex; flex-direction: column;
    }
    .lc-card-sessions .lc-card-body {
      flex: 1; min-height: 0;
      overflow-y: auto;
      overflow-x: hidden;
      padding: 16px 20px;
      -webkit-overflow-scrolling: touch;
      overscroll-behavior-y: contain;
      scroll-behavior: smooth;
    }
    /* Sessions scrollbar */
    .lc-card-sessions .lc-card-body::-webkit-scrollbar {
      width: 10px;
      height: 10px;
    }
    .lc-card-sessions .lc-card-body::-webkit-scrollbar-track {
      background: rgba(10, 15, 30, 0.7);
      border-radius: 8px;
    }
    .lc-card-sessions .lc-card-body::-webkit-scrollbar-thumb {
      background: rgba(255, 255, 255, 0.22);
      border-radius: 8px;
      border: 2px solid rgba(10, 15, 30, 0.7);
      background-clip: padding-box;
      transition: background 0.2s ease;
    }
    .lc-card-sessions .lc-card-body::-webkit-scrollbar-thumb:hover {
      background: <?php echo $accent; ?>;
    }
    .lc-card-sessions .lc-card-body {
      scrollbar-width: thin;
      scrollbar-color: rgba(255, 255, 255, 0.25) rgba(10, 15, 30, 0.7);
    }

    /* ── Session cards ── */
    .sess-card {
      background: rgba(255,255,255,.03); border: 1px solid rgba(255,255,255,.06);
      border-radius: 12px; padding: 14px 16px;
      display: flex; align-items: center; gap: 14px; margin-bottom: 10px;
      transition: background .15s;
    }
    .sess-card:last-child { margin-bottom: 0; }
    .sess-card:hover { background: rgba(255,255,255,.05); }
    .sess-dot { width: 10px; height: 10px; border-radius: 50%; flex-shrink: 0; }
    .sess-dot.live { background: #ef4444; box-shadow: 0 0 8px #ef4444; animation: blink 1.4s infinite; }
    .sess-dot.scheduled { background: #f59e0b; }
    .sess-dot.ended { background: #334155; }
    .sess-info { flex: 1; min-width: 0; }
    .sess-title { font-size: 13px; font-weight: 700; color: #f1f5f9; margin-bottom: 4px; }
    .sess-meta { font-size: 11px; color: #64748b; display: flex; gap: 12px; flex-wrap: wrap; }
    .sess-meta i { margin-right: 3px; }
    .sess-actions { display: flex; gap: 8px; flex-shrink: 0; flex-wrap: wrap; }
    .empty-state { text-align: center; padding: 32px 16px; color: #475569; font-size: 13px; }
    .empty-state i { font-size: 32px; margin-bottom: 10px; display: block; opacity: .4; }

    /* ── Buttons ── */
    .btn-lc {
      display: inline-flex; align-items: center; gap: 6px;
      padding: 7px 14px; border-radius: 9px; font-size: 12px; font-weight: 700;
      border: none; cursor: pointer; font-family: 'Inter', sans-serif;
      transition: opacity .15s, transform .1s; white-space: nowrap;
    }
    .btn-lc:hover { opacity: .85; transform: translateY(-1px); }
    .btn-lc:active { transform: translateY(0); }
    .btn-lc.accent { background: linear-gradient(135deg, <?php echo $accent; ?>, <?php echo $accentDk; ?>); color: #fff; }
    .btn-lc.red    { background: linear-gradient(135deg, #ef4444, #dc2626); color: #fff; }
    .btn-lc.blue   { background: linear-gradient(135deg, #1792bb, #0f5f80); color: #fff; }
    .btn-lc.ghost  { background: rgba(255,255,255,.07); color: #94a3b8; border: 1px solid rgba(255,255,255,.1); }
    .btn-lc.sm     { padding: 5px 11px; font-size: 11px; }

    /* ── Attendance table ── */
    .att-table { width: 100%; border-collapse: collapse; }
    .att-table th { padding: 8px 12px; font-size: 11px; font-weight: 700; color: #64748b; text-transform: uppercase; letter-spacing: .5px; border-bottom: 1px solid rgba(255,255,255,.06); text-align: left; }
    .att-table td { padding: 10px 12px; font-size: 12px; color: #cbd5e1; border-bottom: 1px solid rgba(255,255,255,.04); }
    .att-table tbody tr:last-child td { border-bottom: none; }

    /* ── Video grid ── */
    #videoGrid {
      display: none; position: fixed;
      top: 58px; left: 0; right: 0; bottom: 72px;
      gap: 12px; padding: 16px; overflow: hidden;
      align-content: center;
      justify-content: center;
      transition: left .25s;
    }
    #videoGrid.in-call { display: grid; }
    body.in-call #videoGrid { left: 0; }
    /* ── Screen share layout ── */
    /* ── Screen share / PowerPoint presentation mode layout ── */
    #videoGrid.screen-mode {
      display: flex !important;
      flex-direction: row !important;
      gap: 0 !important;
      padding: 12px !important;
      overflow: hidden !important;
      align-items: stretch !important;
      justify-content: stretch !important;
    }
    
    /* Screen / PowerPoint Main Stage Container */
    .screen-stage-wrap {
      flex: 0 0 var(--ppt-split-percent, 75%);
      height: 100%;
      display: flex;
      flex-direction: column;
      position: relative;
      min-width: 260px;
      transition: flex-basis 0.15s ease-out;
    }
    body.resizing-split .screen-stage-wrap,
    body.resizing-split .screen-students-wrap {
      transition: none !important;
    }
    
    /* Screen tile styling inside stage wrapper */
    #videoGrid.screen-mode .screen-tile {
      width: 100% !important;
      height: 100% !important;
      border-color: <?php echo $accent; ?>;
      box-shadow: 0 8px 28px rgba(0,0,0,.6);
      border-radius: 14px;
      z-index: 10;
      flex: 1;
    }
    
    /* Resizable Divider Handle between PowerPoint stage and Student tiles */
    .lc-resize-divider {
      width: 12px;
      height: 100%;
      cursor: col-resize;
      display: flex;
      align-items: center;
      justify-content: center;
      background: transparent;
      z-index: 15;
      flex-shrink: 0;
      user-select: none;
      touch-action: none;
      transition: background 0.2s;
    }
    .lc-resize-divider::after {
      content: '';
      width: 4px;
      height: 38px;
      border-radius: 99px;
      background: rgba(255,255,255,.25);
      transition: background 0.2s, height 0.2s;
    }
    .lc-resize-divider:hover::after,
    .lc-resize-divider.dragging::after {
      background: <?php echo $accent; ?>;
      height: 60px;
    }

    /* Student / Participant Videos Side Column */
    .screen-students-wrap {
      flex: 1;
      height: 100%;
      overflow-y: auto;
      display: flex;
      flex-direction: column;
      gap: 10px;
      padding-left: 6px;
      min-width: 160px;
    }
    .screen-students-wrap .video-tile:not(.screen-tile) {
      width: 100% !important;
      height: auto !important;
      aspect-ratio: 16 / 9 !important;
      flex-shrink: 0;
    }

    /* Responsive Mobile & Tablet Adjustments (< 900px) */
    @media (max-width: 900px) {
      #videoGrid.screen-mode {
        flex-direction: column !important;
        gap: 0 !important;
        padding: 8px !important;
      }
      .screen-stage-wrap {
        flex: 0 0 var(--ppt-split-percent, 74%) !important;
        width: 100% !important;
        min-height: 220px !important;
        max-height: 75dvh !important;
        justify-content: center !important;
      }
      .lc-resize-divider {
        width: 100% !important;
        height: 8px !important;
        cursor: default !important;
        touch-action: auto !important;
      }
      .lc-resize-divider::after {
        width: 38px !important;
        height: 3px !important;
      }
      .lc-resize-divider:hover::after,
      .lc-resize-divider.dragging::after {
        width: 48px !important;
        height: 3px !important;
      }
      .screen-students-wrap {
        flex-direction: row !important;
        overflow-x: auto !important;
        overflow-y: hidden !important;
        padding-left: 0 !important;
        padding-top: 6px !important;
        height: 85px !important;
        min-height: 85px !important;
        flex: 0 0 85px !important;
        gap: 8px !important;
        scrollbar-width: thin;
      }
      .screen-students-wrap .video-tile:not(.screen-tile) {
        width: 140px !important;
        height: 79px !important;
        min-width: 140px !important;
        aspect-ratio: 16 / 9 !important;
      }
      .screen-stage-wrap .screen-tile { object-fit: contain !important; }
      .ppt-canvas-wrap {
        touch-action: pinch-zoom;
        padding: 6px 6px 0;
      }
    }

    @media (max-width: 768px) {
      .lc-resize-divider { display: none !important; }
      .screen-stage-wrap {
        flex-basis: 74% !important;
        height: 74dvh !important;
        max-height: 74dvh !important;
      }
      .screen-students-wrap {
        height: 85px !important;
        min-height: 85px !important;
        flex-basis: 85px !important;
      }
      #videoGrid.screen-mode { touch-action: pan-y; }
    }

    @media (max-width: 900px) and (orientation: landscape) {
      .screen-stage-wrap {
        flex-basis: 100% !important;
        height: calc(100dvh - 16px) !important;
        max-height: calc(100dvh - 16px) !important;
      }
      .screen-students-wrap {
        position: absolute !important;
        left: 10px; bottom: 10px; right: 10px;
        height: 72px !important; min-height: 72px !important;
        flex-basis: 72px !important;
        z-index: 30;
        padding: 5px !important;
        border-radius: 12px;
        background: rgba(8,13,24,.78);
        backdrop-filter: blur(12px);
      }
    }



    /* ── PPT / PDF Slide Viewer ── */
    #tile_ppt {
      background: #080d18 !important;
      display: flex !important;
      flex-direction: column !important;
      align-items: stretch !important;
      justify-content: stretch !important;
      overflow: hidden !important;
      touch-action: pinch-zoom;
    }
    .ppt-canvas-wrap {
      flex: 1;
      display: flex;
      align-items: center;
      justify-content: center;
      position: relative;
      overflow: hidden;
      padding: 10px 10px 0;
    }
    #pptCanvas {
      display: block;
      max-width: 100%;
      max-height: 100%;
      border-radius: 4px;
      box-shadow: 0 8px 32px rgba(0,0,0,.7);
      transition: opacity 0.22s cubic-bezier(0.4, 0, 0.2, 1);
      object-fit: contain;
    }
    .ppt-slide-overlay {
      position: absolute;
      inset: 0;
      display: flex;
      align-items: center;
      justify-content: center;
      background: rgba(8,13,24,.72);
      border-radius: 4px;
      transition: opacity 0.2s ease;
      pointer-events: none;
      z-index: 5;
    }
    .ppt-spinner {
      width: 38px; height: 38px;
      border: 3px solid rgba(248,250,252,.15);
      border-top-color: #38bdf8;
      border-radius: 50%;
      animation: pptSpin 0.7s linear infinite;
    }
    @keyframes pptSpin { to { transform: rotate(360deg); } }
    /* Slide progress bar */
    .ppt-progress-rail {
      height: 3px;
      background: rgba(255,255,255,.1);
      width: 100%;
      flex-shrink: 0;
    }
    .ppt-progress-bar {
      height: 100%;
      background: linear-gradient(90deg, #38bdf8, #6366f1);
      transition: width 0.35s cubic-bezier(0.4, 0, 0.2, 1);
      border-radius: 0 99px 99px 0;
    }
    /* Control bar */
    .ppt-ctrl-bar {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 8px;
      padding: 6px 10px;
      background: rgba(15,23,42,.9);
      border-top: 1px solid rgba(255,255,255,.08);
      backdrop-filter: blur(12px);
      flex-shrink: 0;
    }
    .ppt-nav-group {
      display: flex;
      align-items: center;
      gap: 4px;
    }
    .ppt-nav-btn {
      background: rgba(248,250,252,.07);
      border: 1px solid rgba(255,255,255,.1);
      color: #f8fafc;
      border-radius: 8px;
      padding: 5px 10px;
      font-size: 13px;
      cursor: pointer;
      transition: background 0.15s, border-color 0.15s, transform 0.12s;
      line-height: 1;
    }
    .ppt-nav-btn:hover:not(:disabled) {
      background: rgba(56,189,248,.18);
      border-color: #38bdf8;
      transform: scale(1.08);
    }
    .ppt-nav-btn:active:not(:disabled) { transform: scale(0.95); }
    .ppt-nav-btn:disabled {
      opacity: 0.3;
      cursor: not-allowed;
    }
    .ppt-slide-lbl {
      font-size: 12px;
      font-weight: 700;
      color: #38bdf8;
      min-width: 80px;
      text-align: center;
      letter-spacing: .02em;
    }
    .ppt-title-lbl {
      font-size: 10.5px;
      color: #94a3b8;
      overflow: hidden;
      text-overflow: ellipsis;
      white-space: nowrap;
      max-width: 160px;
    }
    .ppt-stop-btn {
      background: rgba(239,68,68,.15);
      border: 1px solid rgba(239,68,68,.4);
      color: #fca5a5;
      border-radius: 8px;
      padding: 5px 10px;
      font-size: 11px;
      font-weight: 700;
      cursor: pointer;
      transition: background 0.15s, transform 0.12s;
    }
    .ppt-stop-btn:hover {
      background: rgba(239,68,68,.3);
      transform: scale(1.05);
    }
    .ppt-fs-btn {
      background: rgba(248,250,252,.07);
      border: 1px solid rgba(255,255,255,.1);
      color: #94a3b8;
      border-radius: 8px;
      padding: 5px 8px;
      font-size: 12px;
      cursor: pointer;
      transition: background 0.15s;
    }
    .ppt-fs-btn:hover { background: rgba(248,250,252,.12); color: #f8fafc; }

    /* ── Video tile ── */
    .video-tile {
      position: relative;
      background: #111827;
      border-radius: 14px;
      overflow: hidden;
      min-height: 0;
      border: 2px solid transparent;
      transform: scale(1);
      opacity: 1;
      transition: width 0.35s cubic-bezier(0.4, 0, 0.2, 1),
                  height 0.35s cubic-bezier(0.4, 0, 0.2, 1),
                  transform 0.35s cubic-bezier(0.4, 0, 0.2, 1),
                  opacity 0.35s cubic-bezier(0.4, 0, 0.2, 1),
                  border-color .25s,
                  box-shadow .25s;
    }
    .video-tile.tile-entering {
      transform: scale(0.6);
      opacity: 0;
    }
    .video-tile.tile-leaving {
      transform: scale(0.6);
      opacity: 0;
      pointer-events: none;
    }
    .video-tile.speaking {
      border-color: <?php echo $accent; ?> !important;
      box-shadow: 0 0 0 3px rgba(<?php echo $accentRgb; ?>,.45), 0 0 20px rgba(<?php echo $accentRgb; ?>,.35) !important;
    }
    .video-tile.screen-tile { aspect-ratio: unset; border-color: rgba(<?php echo $accentRgb; ?>,.4); }
    /* Presentation streams must preserve the full 16:9 slide instead of cropping. */
    .video-tile.screen-tile video,
    .video-tile.screen-tile.cam-off-state video,
    .screen-stage-wrap video,
    #tile_screen video,
    #tile_ppt video {
      display: block !important;
      opacity: 1 !important;
      visibility: visible !important;
      object-fit: contain !important;
      background: #050811 !important;
      width: 100% !important;
      height: 100% !important;
      pointer-events: auto !important;
    }
    .video-tile.screen-tile .tile-avatar,
    .video-tile.screen-tile.cam-off-state .tile-avatar {
      display: none !important;
    }
    .video-tile video {
      position: absolute; inset: 0; width: 100%; height: 100%;
      object-fit: cover;
      object-position: center top; /* Keep the face in frame when the camera sits above it */
      display: block;
      transform: translateZ(0);
      -webkit-transform: translateZ(0);
      backface-visibility: hidden;
      -webkit-backface-visibility: hidden;
      will-change: transform;
      image-rendering: -webkit-optimize-contrast;
      transition: opacity 0.25s ease;
    }
    /* All camera videos (local self-view, teacher, and all students) are automatically mirrored for a natural, consistent selfie mirror perspective */
    .video-tile:not(.screen-tile) video {
      transform: scaleX(-1) translateZ(0) !important;
      -webkit-transform: scaleX(-1) translateZ(0) !important;
      transition: transform 0.2s ease;
    }
    /* Presentation, screen shares, and PowerPoint slides MUST NEVER be mirrored so text and slides remain 100% readable */
    .video-tile.screen-tile video,
    #tile_screen video,
    #tile_ppt video,
    .screen-stage-wrap video,
    .ppt-canvas-wrap canvas,
    #pptCanvas {
      transform: none !important;
      -webkit-transform: none !important;
    }
    /* Vertical/portrait camera streams should use contain to avoid clipping */
    .video-tile video.portrait { object-fit: cover !important; object-position: center top !important; background: #080d1a !important; }
    /* Dynamic Auto Resizing & Responsive Grid Tiles for multi-participant calls */
    .video-tile.tile-lg { border-radius: 14px; }
    .video-tile.tile-md { border-radius: 10px; }
    .video-tile.tile-md .tile-avatar .av-ring { width: 44px; height: 44px; font-size: 16px; }
    .video-tile.tile-md .tile-label { font-size: 10px; padding: 2px 7px; bottom: 6px; left: 6px; }

    .video-tile.tile-sm { border-radius: 8px; }
    .video-tile.tile-sm .tile-avatar { gap: 4px; }
    .video-tile.tile-sm .tile-avatar .av-ring { width: 34px; height: 34px; font-size: 12.5px; box-shadow: 0 2px 8px rgba(<?php echo $accentRgb; ?>,.3); }
    .video-tile.tile-sm .tile-avatar .av-name { font-size: 9.5px; margin-top: 2px; max-width: 100px; }
    .video-tile.tile-sm .tile-label { font-size: 9px; padding: 2px 6px; bottom: 4px; left: 4px; }
    .video-tile.tile-sm .tile-mic-off { font-size: 8px; padding: 2px 5px; bottom: 4px; right: 4px; }
    .video-tile.tile-sm .tile-away { font-size: 8px; padding: 2px 5px; top: 4px; left: 4px; }
    .video-tile.tile-sm .tile-conn-badge { font-size: 8px; padding: 2px 5px; top: 4px; right: 4px; }

    /* Reconnecting / Loading overlay (CenLearn Branded Vision) */
    .tile-reconnecting {
      position: absolute; inset: 0;
      display: none; align-items: center; justify-content: center; flex-direction: column; gap: 4px;
      background: rgba(10, 15, 30, .88); backdrop-filter: blur(8px); -webkit-backdrop-filter: blur(8px);
      z-index: 8; color: #ffffff; font-size: 11px; font-weight: 700;
      pointer-events: none; padding: 8px; text-align: center; border-radius: inherit;
    }
    .tile-reconnecting.show { display: flex !important; }
    .cl-tile-loader-brand {
      font-size: 15px; font-weight: 800; letter-spacing: -0.3px; user-select: none;
      text-shadow: 0 2px 10px rgba(0, 0, 0, 0.95); margin-bottom: 2px;
    }
    .cl-tile-loader-brand .brand-cen { color: #38bdf8; }
    .cl-tile-loader-brand .brand-learn { color: #ffffff; }
    .cl-tile-loader-spinner-wrap {
      position: relative; width: 56px; height: 56px;
      display: flex; align-items: center; justify-content: center; margin: 3px 0;
    }
    .cl-tile-loader-ring {
      position: absolute; inset: 0;
      border: 3px solid rgba(56, 189, 248, 0.25);
      border-top-color: #38bdf8; border-right-color: #60a5fa;
      border-radius: 50%; animation: clTileSpin 0.9s linear infinite;
      box-shadow: 0 0 16px rgba(56, 189, 248, 0.45);
    }
    .cl-tile-loader-logo {
      width: 38px; height: 38px; object-fit: contain; border-radius: 50%;
      background-color: #ffffff; padding: 2px;
      box-shadow: 0 2px 8px rgba(0, 0, 0, 0.6); display: block;
    }
    .cl-tile-loader-text {
      font-size: 13px; color: #ffffff; font-weight: 800; letter-spacing: 0.3px;
      text-shadow: 0 2px 8px rgba(0, 0, 0, 0.95); text-align: center;
      display: flex; flex-direction: column; align-items: center; gap: 2px;
    }
    .cl-tile-loader-sub {
      font-size: 10px; font-weight: 600; color: #f59e0b;
      text-shadow: 0 1px 4px rgba(0, 0, 0, 0.85);
    }
    .cl-tile-dots::after {
      content: '...'; display: inline-block; width: 14px; text-align: left;
      animation: clTileDots 1.4s infinite steps(1);
    }
    @keyframes clTileSpin {
      0% { transform: rotate(0deg); }
      100% { transform: rotate(360deg); }
    }
    @keyframes clTileDots {
      0%, 20% { content: '.'; }
      40% { content: '..'; }
      60%, 100% { content: '...'; }
    }
    .video-tile.tile-sm .cl-tile-loader-brand { font-size: 11px; }
    .video-tile.tile-sm .cl-tile-loader-spinner-wrap { width: 38px; height: 38px; margin: 1px 0; }
    .video-tile.tile-sm .cl-tile-loader-logo { width: 26px; height: 26px; padding: 1.5px; }
    .video-tile.tile-sm .cl-tile-loader-text { font-size: 10px; }
    .video-tile.tile-sm .cl-tile-loader-sub { font-size: 8px; }
    .video-tile.tile-md .cl-tile-loader-brand { font-size: 13px; }
    .video-tile.tile-md .cl-tile-loader-spinner-wrap { width: 48px; height: 48px; }
    .video-tile.tile-md .cl-tile-loader-logo { width: 32px; height: 32px; }
    .video-tile.tile-md .cl-tile-loader-text { font-size: 11.5px; }
    .tile-reconnecting .recon-spinner {
      width: 22px; height: 22px; border: 2.5px solid rgba(245,158,11,.3);
      border-top-color: #f59e0b; border-radius: 50%; animation: spin 0.8s linear infinite;
    }

    /* ── Tile overlays ── */
    .tile-avatar {
      position: absolute; inset: 0; display: none; flex-direction: column;
      align-items: center; justify-content: center; gap: 10px;
      background: #0d1424; z-index: 5;
    }
    .video-tile.cam-off-state .tile-avatar {
      display: flex !important;
      z-index: 5 !important;
    }
    .video-tile.cam-off-state video {
      display: none !important;
      opacity: 0 !important;
      visibility: hidden !important;
      pointer-events: none !important;
    }
    .tile-avatar .av-ring {
      width: 68px; height: 68px; border-radius: 50%;
      background: linear-gradient(135deg, <?php echo $accent; ?>, <?php echo $accentDk; ?>);
      display: flex; align-items: center; justify-content: center;
      font-size: 24px; font-weight: 800; color: #fff;
      box-shadow: 0 4px 20px rgba(<?php echo $accentRgb; ?>,.4);
    }
    .tile-avatar .av-name {
      font-size: 12px; font-weight: 600; color: rgba(255,255,255,.55);
      max-width: 85%; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
    }
    .tile-avatar .av-camoff {
      display: none; font-size: 11px; font-weight: 700; color: #fecaca;
      background: rgba(127,29,29,.55); padding: 3px 10px; border-radius: 99px;
    }
    .video-tile.cam-off-state .av-camoff { display: block !important; }
    /* Automatically hide bottom name badge (picture 2) when camera is off for teachers and students */
    .video-tile.cam-off-state .tile-label { display: none !important; }

    /* ── Google Meet Style Active Speaker Indicator ── */
    .video-tile.speaking {
      box-shadow: 0 0 0 2.5px #06b6d4, 0 0 22px rgba(6, 182, 212, 0.45) !important;
      border-color: #06b6d4 !important;
      transition: box-shadow 0.15s ease, border-color 0.15s ease;
    }
    .video-tile.speaking .tile-avatar .av-ring {
      position: relative;
      box-shadow: 0 0 0 3px #06b6d4, 0 0 22px rgba(6, 182, 212, 0.65) !important;
      animation: speakPulseRing 1.2s infinite ease-out;
    }
    @keyframes speakPulseRing {
      0% {
        box-shadow: 0 0 0 2px rgba(6, 182, 212, 0.9), 0 0 10px rgba(6, 182, 212, 0.5);
      }
      50% {
        box-shadow: 0 0 0 8px rgba(6, 182, 212, 0.35), 0 0 20px rgba(6, 182, 212, 0.6);
      }
      100% {
        box-shadow: 0 0 0 2px rgba(6, 182, 212, 0.9), 0 0 10px rgba(6, 182, 212, 0.5);
      }
    }
    .tile-speaking-wave {
      display: none;
      align-items: center;
      gap: 2px;
      height: 12px;
      margin-left: 6px;
      vertical-align: middle;
    }
    .video-tile.speaking .tile-speaking-wave {
      display: inline-flex;
    }
    .tile-speaking-wave span {
      display: inline-block;
      width: 2.5px;
      background: #22d3ee;
      border-radius: 2px;
      animation: speakBarAnim 0.65s ease-in-out infinite alternate;
    }
    .tile-speaking-wave span:nth-child(1) { height: 5px; animation-delay: 0.1s; }
    .tile-speaking-wave span:nth-child(2) { height: 11px; animation-delay: 0.25s; }
    .tile-speaking-wave span:nth-child(3) { height: 7px; animation-delay: 0.4s; }
    @keyframes speakBarAnim {
      0% { height: 3px; opacity: 0.5; }
      100% { height: 12px; opacity: 1; }
    }
    .tile-label {
      position: absolute; bottom: 9px; left: 10px; z-index: 6;
      background: rgba(0,0,0,.65); color: #fff; padding: 3px 10px;
      border-radius: 99px; font-size: 11px; font-weight: 600;
      backdrop-filter: blur(4px); display: flex; align-items: center; gap: 5px;
    }
    .tile-label .role-dot { width: 6px; height: 6px; border-radius: 50%; background: <?php echo $accent; ?>; }
    .tile-mic-off {
      position: absolute; bottom: 6px; right: 6px; z-index: 6;
      background: rgba(239,68,68,.9); color: #fff; padding: 2px 6px;
      border-radius: 99px; font-size: 8.5px; font-weight: 700;
      display: none; align-items: center; gap: 3px; backdrop-filter: blur(8px);
      border: 1px solid rgba(255,255,255,.2); box-shadow: 0 2px 6px rgba(0,0,0,.35);
      line-height: 1; pointer-events: none;
      transition: all .2s cubic-bezier(0.4, 0, 0.2, 1);
    }
    .tile-mic-off.show { display: flex; }
    .tile-mic-off i { font-size: 8.5px; }
    .tile-away {
      position: absolute; top: 6px; left: 6px; z-index: 6;
      padding: 2px 6px; border-radius: 99px; font-size: 8.5px; font-weight: 700;
      color: #fff; display: none; align-items: center; gap: 3px;
      backdrop-filter: blur(8px); border: 1px solid rgba(255,255,255,.2);
      box-shadow: 0 2px 6px rgba(0,0,0,.35); line-height: 1; pointer-events: none;
      transition: all .2s cubic-bezier(0.4, 0, 0.2, 1);
    }
    .tile-away.show { display: flex; }
    .tile-away.focused { background: rgba(16,185,129,.9); }
    .tile-away.away    { background: rgba(239,68,68,.9); animation: blink 1.4s infinite; }
    .tile-away.partial { background: rgba(245,158,11,.9); }
    .tile-away .away-icon { font-size: 9px; line-height: 1; }
    .tile-away .away-pct  { opacity: .85; font-size: 8px; font-weight: 800; }
    .tile-conn-badge {
      position: absolute; top: 6px; right: 6px; z-index: 3;
      display: none; align-items: center; gap: 3px; padding: 2px 6px;
      border-radius: 99px; font-size: 8.5px; font-weight: 700; color: #fff;
      backdrop-filter: blur(8px); border: 1px solid rgba(255,255,255,.2);
      box-shadow: 0 2px 6px rgba(0,0,0,.35); line-height: 1; pointer-events: none;
      transition: all .2s cubic-bezier(0.4, 0, 0.2, 1);
    }
    .tile-conn-badge.show { display: flex; }
    .tile-conn-badge.good    { background: rgba(16,185,129,.9); }
    .tile-conn-badge.fair    { background: rgba(245,158,11,.9); }
    .tile-conn-badge.poor    { background: rgba(239,68,68,.9); }
    .tile-conn-badge.offline { background: rgba(71,85,105,.95); }
    .tile-conn-badge .conn-mini-bars { display: flex; align-items: flex-end; gap: 1.5px; height: 9px; }
    .tile-conn-badge .conn-mini-bar  { width: 2px; border-radius: 0.5px; background: #fff; opacity: .35; }
    .tile-conn-badge .conn-mini-bar.lit { opacity: 1; }
    @media (max-width: 600px), (max-height: 500px) {
      .tile-conn-badge { font-size: 8px; padding: 1.5px 5px; top: 4px; right: 4px; gap: 2px; }
      .tile-conn-badge .conn-lbl-text { display: none; }
      .tile-away { font-size: 8px; padding: 1.5px 5px; top: 4px; left: 4px; gap: 2px; }
      .tile-away .away-lbl-text { display: none; }
      .tile-mic-off { font-size: 8px; padding: 2px 5px; bottom: 4px; right: 4px; gap: 2px; }
      .tile-mic-off .mic-lbl-text { display: none; }
    }
    .video-tile.tile-sm .tile-conn-badge {
      font-size: 8px; padding: 1.5px 5px; top: 4px; right: 4px; gap: 2px;
    }
    .video-tile.tile-sm .tile-conn-badge .conn-lbl-text {
      display: none;
    }
    .video-tile.tile-sm .tile-away {
      font-size: 8px; padding: 1.5px 5px; top: 4px; left: 4px; gap: 2px;
    }
    .video-tile.tile-sm .tile-away .away-lbl-text {
      display: none;
    }
    .video-tile.tile-sm .tile-mic-off {
      font-size: 8px; padding: 2px 5px; bottom: 4px; right: 4px; gap: 2px;
    }
    .video-tile.tile-sm .tile-mic-off .mic-lbl-text {
      display: none;
    }
    /* Presentation header badges and controls - screen presenter badge erased so only slide counter is shown */
    .screen-badge {
      display: none !important;
    }
    .screen-stop-btn {
      position: absolute; top: 10px; right: 12px; z-index: 3;
      background: rgba(239,68,68,.9); color: #fff;
      padding: 5px 12px; border-radius: 99px; font-size: 11px; font-weight: 700;
      border: none; cursor: pointer; display: flex; align-items: center; gap: 5px;
      backdrop-filter: blur(4px); box-shadow: 0 2px 8px rgba(0,0,0,.3);
      transition: background .15s;
    }
    .screen-stop-btn:hover { background: rgba(239,68,68,1); }

    /* Presenter Slide Navigation Arrows (Only active and visible for the presenter) */
    .stage-slide-nav-btn {
      position: absolute;
      top: 50%;
      transform: translateY(-50%);
      z-index: 35 !important;
      background: rgba(15, 23, 42, 0.85) !important;
      backdrop-filter: blur(14px) !important;
      -webkit-backdrop-filter: blur(14px) !important;
      border: 1px solid rgba(255, 255, 255, 0.25) !important;
      color: #38bdf8 !important;
      width: 48px !important;
      height: 74px !important;
      border-radius: 14px !important;
      display: flex !important;
      align-items: center !important;
      justify-content: center !important;
      cursor: pointer !important;
      font-size: 22px !important;
      box-shadow: 0 6px 24px rgba(0, 0, 0, 0.65) !important;
      opacity: 0.88 !important;
      pointer-events: auto !important;
      transition: all 0.2s cubic-bezier(0.4, 0, 0.2, 1) !important;
      user-select: none !important;
      -webkit-user-select: none !important;
    }
    .stage-slide-nav-btn:hover {
      opacity: 1 !important;
      background: rgba(2, 132, 199, 0.95) !important;
      border-color: #38bdf8 !important;
      color: #ffffff !important;
      transform: translateY(-50%) scale(1.1) !important;
      box-shadow: 0 8px 28px rgba(56, 189, 248, 0.5) !important;
    }
    .stage-slide-nav-btn:active {
      transform: translateY(-50%) scale(0.95) !important;
    }
    .stage-slide-nav-btn.nav-prev { left: 16px !important; }
    .stage-slide-nav-btn.nav-next { right: 16px !important; }

    /* Stage PowerPoint Controls & Slide Counter (Open PowerPoint hidden per user request) */
    .stage-ppt-open-btn {
      display: none !important;
    }
    .stage-slide-counter {
      position: absolute;
      top: 12px;
      left: 14px;
      z-index: 36 !important;
      background: rgba(15, 23, 42, 0.9) !important;
      border: 1px solid rgba(56, 189, 248, 0.45) !important;
      color: #38bdf8 !important;
      padding: 6px 14px !important;
      border-radius: 99px !important;
      font-size: 12px !important;
      font-weight: 700 !important;
      display: none !important;
      align-items: center !important;
      gap: 6px !important;
      backdrop-filter: blur(10px) !important;
      box-shadow: 0 4px 14px rgba(0,0,0,.45) !important;
      user-select: none !important;
    }
    .stage-slide-counter.show {
      display: flex !important;
    }
    .stage-theater-btn {
      position: absolute;
      top: 12px;
      left: 50%;
      transform: translateX(-50%);
      z-index: 25;
      background: rgba(15, 23, 42, 0.85);
      backdrop-filter: blur(12px);
      -webkit-backdrop-filter: blur(12px);
      border: 1px solid rgba(255, 255, 255, 0.16);
      color: #f1f5f9;
      width: 38px;
      height: 38px;
      border-radius: 10px;
      display: flex;
      align-items: center;
      justify-content: center;
      cursor: pointer;
      font-size: 14px;
      box-shadow: 0 4px 16px rgba(0, 0, 0, 0.5);
      transition: all 0.2s cubic-bezier(0.4, 0, 0.2, 1);
    }
    .stage-theater-btn:hover {
      background: rgba(30, 41, 59, 0.95);
      border-color: rgba(56, 189, 248, 0.5);
      color: #38bdf8;
      transform: translateX(-50%) scale(1.08);
    }
    .stage-theater-btn:active {
      transform: translateX(-50%) scale(0.95);
    }
    .stage-ppt-prompt {
      position: absolute;
      bottom: 22px;
      left: 50%;
      transform: translateX(-50%) translateY(20px);
      z-index: 40 !important;
      background: rgba(15, 23, 42, 0.95);
      border: 1px solid rgba(249, 115, 22, 0.5);
      color: #fed7aa;
      padding: 8px 16px;
      border-radius: 12px;
      font-size: 12px;
      font-weight: 600;
      box-shadow: 0 10px 30px rgba(0,0,0,0.7);
      backdrop-filter: blur(12px);
      pointer-events: auto;
      opacity: 0;
      visibility: hidden;
      transition: all 0.25s cubic-bezier(0.22, 1, 0.36, 1);
    }
    .stage-ppt-prompt.show {
      opacity: 1 !important;
      visibility: visible !important;
      transform: translateX(-50%) translateY(0) !important;
    }
    .ppt-interactive-layer {
      position: absolute;
      inset: 0;
      width: 100%;
      height: 100%;
      z-index: 5;
      display: none;
      background-size: contain;
      background-repeat: no-repeat;
      background-position: center;
      background-color: #050811;
      overflow: hidden;
      cursor: pointer;
    }
    .ppt-interactive-layer.active {
      display: block;
    }
    .swipe-indicator-cue {
      position: absolute;
      top: 50%;
      left: 50%;
      transform: translate(-50%, -50%) scale(0.85);
      z-index: 50;
      background: rgba(15, 23, 42, 0.88);
      border: 1px solid rgba(56, 189, 248, 0.5);
      color: #38bdf8;
      padding: 10px 22px;
      border-radius: 99px;
      font-size: 14px;
      font-weight: 700;
      display: flex;
      align-items: center;
      gap: 10px;
      box-shadow: 0 8px 30px rgba(0,0,0,0.6);
      backdrop-filter: blur(12px);
      pointer-events: none;
      opacity: 0;
      visibility: hidden;
      transition: all 0.22s cubic-bezier(0.22, 1, 0.36, 1);
    }
    .swipe-indicator-cue.show {
      opacity: 1;
      visibility: visible;
      transform: translate(-50%, -50%) scale(1);
    }
    #videoGrid.theater-mode .screen-students-wrap,
    #videoGrid.theater-mode .lc-resize-divider {
      display: none !important;
    }
    #videoGrid.theater-mode .screen-stage-wrap {
      flex: 1 1 100% !important;
      width: 100% !important;
      max-width: 100% !important;
    }
    /* ── Floating Screen Share Badge Icon ── */
    .sharing-floating-badge {
      position: fixed; top: 70px; right: 20px; z-index: 999999;
      background: rgba(15, 23, 42, 0.94); border: 1.5px solid rgba(239, 68, 68, 0.45);
      color: #fff; padding: 6px 14px; border-radius: 99px; font-size: 11.5px; font-weight: 700;
      display: flex; align-items: center; gap: 7px; cursor: pointer;
      backdrop-filter: blur(14px); box-shadow: 0 4px 20px rgba(0, 0, 0, 0.5);
      transition: all 0.2s cubic-bezier(0.4, 0, 0.2, 1); animation: slideInRight 0.3s ease-out;
    }
    @keyframes slideInRight { from { transform: translateX(100%); opacity: 0; } to { transform: translateX(0); opacity: 1; } }
    .sharing-floating-badge:hover {
      background: rgba(239, 68, 68, 0.95); border-color: #ef4444;
      transform: translateY(-2px); box-shadow: 0 8px 28px rgba(239, 68, 68, 0.5);
    }
    .sharing-floating-badge .pulse-dot {
      width: 8px; height: 8px; border-radius: 50%; background: #10b981;
      box-shadow: 0 0 0 0 rgba(16, 185, 129, 0.7); animation: pulse-green 1.5s infinite;
    }
    @keyframes pulse-green {
      0% { transform: scale(0.95); box-shadow: 0 0 0 0 rgba(16, 185, 129, 0.7); }
      70% { transform: scale(1); box-shadow: 0 0 0 7px rgba(16, 185, 129, 0); }
      100% { transform: scale(0.95); box-shadow: 0 0 0 0 rgba(16, 185, 129, 0); }
    }
    .sharing-floating-badge .stop-btn-tag {
      background: rgba(239, 68, 68, 0.28); color: #fca5a5;
      padding: 3px 9px; border-radius: 99px; font-size: 10px; margin-left: 4px;
      display: flex; align-items: center; gap: 4px; border: 1px solid rgba(239, 68, 68, 0.4);
    }
    .sharing-floating-badge:hover .stop-btn-tag {
      background: rgba(255, 255, 255, 0.25); color: #fff; border-color: transparent;
    }

    /* ── Connecting overlay ── */
    #connectingOverlay {
      position: absolute; inset: 0; background: rgba(10,15,30,.92);
      display: none; flex-direction: column; align-items: center; justify-content: center;
      gap: 16px; z-index: 50; backdrop-filter: blur(6px);
      pointer-events: none;
    }
    #connectingOverlay.show { display: flex; pointer-events: auto; }
    .conn-spinner {
      width: 48px; height: 48px; border-radius: 50%;
      border: 3px solid rgba(255,255,255,.1);
      border-top-color: <?php echo $accent; ?>;
      animation: spin .8s linear infinite;
    }
    @keyframes spin { to { transform: rotate(360deg); } }
    #connectingOverlay p { color: #94a3b8; font-size: 14px; font-weight: 600; margin: 0; }

    /* ── Controls bar ── */
    #lcControls {
      display: none; position: fixed; bottom: 0; left: 0; right: 0;
      height: 56px;
      background: rgba(10,15,30,.98); border-top: 1px solid rgba(255,255,255,.08);
      backdrop-filter: blur(14px); z-index: 99999 !important;
    }
    #lcControls.show { display: flex; align-items: center; justify-content: center; }
    /* Offset center to account for sidebar width */
    #lcControls::before {
      content: ''; display: block; width: 0; flex-shrink: 0;
      transition: width .25s;
    }
    body.in-call #lcControls::before { width: 0; }
    .ctrl-btns-wrap {
      display: flex; flex-direction: row; align-items: center;
      gap: 10px; flex-wrap: nowrap; flex: 1; justify-content: center;
      padding: 0 8px;
    }
    .ctrl-btn {
      display: inline-flex; align-items: center; justify-content: center;
      width: 38px; height: 38px; min-width: 38px; border-radius: 50%;
      background: rgba(255,255,255,.08); border: 1px solid rgba(255,255,255,.12);
      cursor: pointer; color: #cbd5e1; font-size: 14.5px;
      transition: all .18s cubic-bezier(0.4, 0, 0.2, 1);
      flex-shrink: 0; user-select: none; padding: 0;
    }
    .ctrl-btn i { font-size: 14.5px; line-height: 1; }
    .ctrl-btn:hover {
      background: rgba(255,255,255,.16); transform: scale(1.1); color: #fff;
      box-shadow: 0 4px 14px rgba(0,0,0,.4);
    }
    .ctrl-btn:active { transform: scale(0.95); }
    .ctrl-btn.on  {
      background: rgba(<?php echo $accentRgb; ?>,.2); border-color: <?php echo $accent; ?>; color: <?php echo $accent; ?>;
      box-shadow: 0 0 12px rgba(<?php echo $accentRgb; ?>,.25);
    }
    .ctrl-btn.on:hover { background: rgba(<?php echo $accentRgb; ?>,.32); color: #fff; }
    .ctrl-btn.end {
      background: rgba(239,68,68,.18); border-color: rgba(239,68,68,.5); color: #ef4444;
      width: 44px; border-radius: 20px;
    }
    .ctrl-btn.end:hover {
      background: #ef4444; border-color: #ef4444; color: #fff;
      box-shadow: 0 4px 16px rgba(239,68,68,.5);
    }

    /* Hand Raise Active Button Style */
    .ctrl-btn.hand-on {
      background: rgba(245,158,11,.22) !important;
      border-color: #f59e0b !important;
      color: #f59e0b !important;
      box-shadow: 0 0 14px rgba(245,158,11,.4) !important;
    }

    /* PowerPoint In-Use / Locked Style */
    .ctrl-btn.ppt-locked {
      opacity: 0.65;
      cursor: not-allowed;
      border-color: rgba(249,115,22,.4) !important;
      position: relative;
    }
    .ctrl-btn.ppt-locked::after {
      content: '\f023';
      font-family: FontAwesome;
      position: absolute;
      top: -3px;
      right: -3px;
      font-size: 9px;
      color: #f97316;
      background: #0f172a;
      border-radius: 50%;
      padding: 1px 3px;
      line-height: 1;
      border: 1px solid #f97316;
    }

    /* Responsive button styles */
    @media (max-width: 600px) {
      #lcControls { height: 50px; }
      .ctrl-btns-wrap { gap: 7px; padding: 0 4px; }
      .ctrl-btn { width: 34px; height: 34px; min-width: 34px; font-size: 13px; }
      .ctrl-btn i { font-size: 13px; }
      .ctrl-btn.end { width: 38px; }
    }

    /* ── Participant count ── */
    .part-count { display: flex; align-items: center; gap: 6px; color: #94a3b8; font-size: 12px; font-weight: 600; }

    /* ── Connectivity indicator (student topbar) ── */
    #connIndicator {
      display: none; align-items: center; gap: 4px; padding: 2.5px 8px;
      border-radius: 99px; font-size: 10px; font-weight: 700; height: 24px;
    }
    #connIndicator.good    { background: rgba(16,185,129,.14); color: #10b981; }
    #connIndicator.fair    { background: rgba(245,158,11,.14); color: #f59e0b; }
    #connIndicator.poor    { background: rgba(239,68,68,.14); color: #ef4444; }
    #connIndicator.offline { background: rgba(239,68,68,.22); color: #ef4444; animation: blink 1s infinite; }
    .conn-bars { display: flex; align-items: flex-end; gap: 1.5px; height: 11px; }
    .conn-bar  { width: 2.5px; border-radius: 0.5px; background: currentColor; opacity: .28; }
    .conn-bar.lit { opacity: 1; }

    /* ── Teacher connectivity panel ── */
    #connPanel {
      display: none; align-items: center; gap: 6px;
      background: rgba(255,255,255,.06); border: 1px solid rgba(255,255,255,.1);
      border-radius: 99px; padding: 4px 10px; cursor: pointer; transition: background .15s;
    }
    #connPanel:hover { background: rgba(255,255,255,.1); }
    #connPanel .cp-label { font-size: 11px; font-weight: 700; color: rgba(255,255,255,.65); }
    .cp-dot { width: 8px; height: 8px; border-radius: 50%; flex-shrink: 0; }
    .cp-dot.good    { background: #10b981; }
    .cp-dot.fair    { background: #f59e0b; }
    .cp-dot.poor    { background: #ef4444; }
    .cp-dot.offline { background: #475569; }

    /* ── Smooth Floating Reactions Stage & Animations ── */
    #reactionsStage {
      position: fixed; inset: 0; pointer-events: none; z-index: 999999; overflow: hidden;
    }
    .floating-reaction {
      position: absolute; bottom: 68px; display: inline-flex; align-items: center; gap: 6px;
      background: rgba(15, 23, 42, 0.92); border: 1px solid rgba(255, 255, 255, 0.16);
      padding: 4px 10px; border-radius: 99px; color: #fff;
      font-size: 11px; font-weight: 700; box-shadow: 0 6px 18px rgba(0, 0, 0, 0.40);
      --dx: 0px; --rot: 0deg;
      will-change: transform, opacity; backface-visibility: hidden; contain: layout paint;
      animation: floatUpSmooth 3.2s cubic-bezier(0.22, 1, 0.36, 1) forwards; pointer-events: none;
    }
    .floating-reaction .reaction-emoji { font-size: 20px; line-height: 1; }
    @keyframes floatUpSmooth {
      0%   { opacity: 0; transform: translate3d(0, 20px, 0) scale(0.5) rotate(0deg); }
      10%  { opacity: 1; transform: translate3d(calc(var(--dx) * 0.15), -16px, 0) scale(1.12) rotate(calc(var(--rot) * -1)); }
      30%  { transform: translate3d(calc(var(--dx) * 0.45), -80px, 0) scale(1) rotate(var(--rot)); }
      60%  { transform: translate3d(calc(var(--dx) * 0.80), -170px, 0) scale(0.98) rotate(calc(var(--rot) * -0.6)); }
      80%  { opacity: 0.9; }
      100% { opacity: 0; transform: translate3d(var(--dx), -280px, 0) scale(0.85) rotate(calc(var(--rot) * 0.5)); }
    }
    @media (prefers-reduced-motion: reduce) {
      .floating-reaction { animation-duration: 2s; --dx: 0px; --rot: 0deg; }
    }

    /* ── Quick Reactions Popover Bar ── */
    .reactions-bar-popover {
      position: fixed; bottom: 68px; left: 50%;
      transform: translateX(-50%) translateY(8px) scale(0.92);
      background: rgba(15, 23, 42, 0.95); border: 1.2px solid rgba(255, 255, 255, 0.15);
      backdrop-filter: blur(20px); border-radius: 99px; padding: 4px 10px;
      display: none; align-items: center; gap: 4px; box-shadow: 0 16px 36px rgba(0, 0, 0, 0.65);
      z-index: 9999999; opacity: 0; transition: opacity 0.2s cubic-bezier(0.34, 1.56, 0.64, 1), transform 0.2s cubic-bezier(0.34, 1.56, 0.64, 1);
    }
    .reactions-bar-popover.show {
      display: flex; opacity: 1; transform: translateX(-50%) translateY(0) scale(1);
    }
    .react-btn {
      background: transparent; border: none; font-size: 19px; padding: 5px 6px;
      border-radius: 50%; cursor: pointer; transition: transform 0.16s ease, background 0.16s;
      display: flex; align-items: center; justify-content: center; user-select: none; line-height: 1;
    }
    .react-btn:hover { transform: scale(1.35) translateY(-2px); background: rgba(255, 255, 255, 0.14); }
    .react-btn:active { transform: scale(1.05); }

    /* ── 3-Dot More Actions Popover Menu ── */
    .lc-more-popover {
      position: absolute; bottom: calc(100% + 14px); right: 0;
      min-width: 260px;
      background: rgba(15, 23, 42, 0.96);
      border: 1px solid rgba(255, 255, 255, 0.14);
      backdrop-filter: blur(20px);
      border-radius: 14px;
      padding: 6px;
      box-shadow: 0 16px 36px rgba(0, 0, 0, 0.65), 0 0 0 1px rgba(255, 255, 255, 0.05);
      z-index: 9999999;
      opacity: 0;
      visibility: hidden;
      transform: translateY(8px) scale(0.95);
      transition: opacity 0.18s cubic-bezier(0.16, 1, 0.3, 1), transform 0.18s cubic-bezier(0.16, 1, 0.3, 1), visibility 0.18s;
      display: flex;
      flex-direction: column;
      gap: 2px;
      pointer-events: none;
    }
    .lc-more-popover.show {
      opacity: 1;
      visibility: visible;
      transform: translateY(0) scale(1);
      pointer-events: auto;
    }
    .lc-more-item {
      display: flex;
      align-items: center;
      gap: 12px;
      width: 100%;
      background: transparent;
      border: none;
      border-radius: 10px;
      padding: 9px 12px;
      text-align: left;
      cursor: pointer;
      color: #e2e8f0;
      transition: background 0.15s, transform 0.1s;
    }
    .lc-more-item:hover {
      background: rgba(255, 255, 255, 0.08);
      color: #fff;
    }
    .lc-more-item:active {
      transform: scale(0.98);
    }
    .lc-more-icon-wrap {
      width: 34px;
      height: 34px;
      border-radius: 9px;
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 15px;
      flex-shrink: 0;
    }
    .lc-more-text {
      display: flex;
      flex-direction: column;
      line-height: 1.25;
      min-width: 0;
    }
    .lc-more-title {
      font-size: 13px;
      font-weight: 600;
      color: #f1f5f9;
    }
    .lc-more-sub {
      font-size: 11px;
      color: #94a3b8;
    }
    .lc-more-item.ppt-locked {
      opacity: 0.5;
      cursor: not-allowed;
    }
    .lc-more-divider {
      height: 1px;
      background: rgba(255, 255, 255, 0.08);
      margin: 3px 0;
    }

    /* ── Hand Raise Glowing Border ── */
    .video-tile.hand-raised {
      border-color: #fbbf24 !important;
      box-shadow: 0 0 0 3px rgba(251, 191, 36, 0.45), 0 0 24px rgba(251, 191, 36, 0.65) !important;
      animation: handGlowPulse 1.6s ease-in-out infinite alternate !important;
      z-index: 10;
    }
    @keyframes handGlowPulse {
      0% {
        border-color: #f59e0b;
        box-shadow: 0 0 0 2px rgba(245, 158, 11, 0.35), 0 0 10px rgba(245, 158, 11, 0.4);
      }
      100% {
        border-color: #fde047;
        box-shadow: 0 0 0 4px rgba(253, 224, 71, 0.6), 0 0 26px rgba(253, 224, 71, 0.75);
      }
    }

    /* ── Hand Raised Floating Badge on Video Tile (Hidden / Erased) ── */
    .tile-hand-badge {
      display: none !important;
    }

    /* ── In-Call Chat Drawer (Google Meet / Messenger Style) ── */
    .lc-chat-drawer {
      position: fixed; top: 56px; right: 0; bottom: 68px;
      width: 360px; max-width: 92vw;
      background: rgba(15, 23, 42, 0.96);
      backdrop-filter: blur(24px);
      border-left: 1px solid rgba(255, 255, 255, 0.12);
      box-shadow: -10px 0 35px rgba(0, 0, 0, 0.6);
      z-index: 250;
      transform: translateX(100%);
      transition: transform 0.28s cubic-bezier(0.16, 1, 0.3, 1);
      display: flex; flex-direction: column;
      border-top-left-radius: 16px;
      border-bottom-left-radius: 16px;
      overflow: hidden;
    }
    .lc-chat-drawer.open {
      transform: translateX(0);
    }
    .lc-chat-header {
      padding: 14px 18px;
      background: rgba(30, 41, 59, 0.7);
      border-bottom: 1px solid rgba(255, 255, 255, 0.08);
      display: flex; align-items: center; justify-content: space-between;
    }
    .lc-chat-header-title {
      display: flex; align-items: center; gap: 9px;
      font-size: 15px; font-weight: 700; color: #f8fafc;
    }
    .lc-chat-close-btn {
      background: transparent; border: none; color: #94a3b8;
      width: 30px; height: 30px; border-radius: 8px;
      display: flex; align-items: center; justify-content: center;
      cursor: pointer; font-size: 16px; transition: background .15s, color .15s;
    }
    .lc-chat-close-btn:hover {
      background: rgba(255, 255, 255, 0.1); color: #fff;
    }
    .lc-chat-banner {
      padding: 9px 14px; background: rgba(56, 189, 248, 0.08);
      border-bottom: 1px solid rgba(56, 189, 248, 0.15);
      color: #7dd3fc; font-size: 11.5px; display: flex; align-items: center; gap: 7px;
    }
    .lc-chat-messages {
      flex: 1; overflow-y: auto; padding: 16px 14px;
      display: flex; flex-direction: column; gap: 12px;
      scroll-behavior: smooth;
    }
    .lc-chat-messages::-webkit-scrollbar { width: 5px; }
    .lc-chat-messages::-webkit-scrollbar-thumb { background: rgba(255,255,255,.18); border-radius: 4px; }
    
    .lc-chat-empty {
      display: flex; flex-direction: column; align-items: center; justify-content: center;
      text-align: center; height: 100%; color: #64748b; padding: 30px 20px;
    }
    .lc-chat-empty-icon {
      font-size: 42px; color: #334155; margin-bottom: 12px;
    }
    .lc-chat-empty h4 {
      font-size: 14px; font-weight: 700; color: #94a3b8; margin: 0 0 6px 0;
    }
    .lc-chat-empty p {
      font-size: 12px; color: #64748b; margin: 0; line-height: 1.4;
    }

    /* Message Item */
    .lc-msg-row {
      display: flex; flex-direction: column; max-width: 86%;
      animation: msgPopIn 0.2s cubic-bezier(0.16, 1, 0.3, 1);
    }
    @keyframes msgPopIn {
      from { opacity: 0; transform: translateY(8px) scale(0.96); }
      to { opacity: 1; transform: translateY(0) scale(1); }
    }
    .lc-msg-row.self {
      align-self: flex-end; align-items: flex-end;
    }
    .lc-msg-row.other {
      align-self: flex-start; align-items: flex-start;
    }
    .lc-msg-sender {
      font-size: 11px; font-weight: 700; color: #94a3b8;
      margin-bottom: 3px; display: flex; align-items: center; gap: 6px;
    }
    .lc-msg-role-tag {
      font-size: 9px; font-weight: 800; padding: 1px 5px; border-radius: 6px; text-transform: uppercase;
    }
    .lc-msg-role-tag.teacher {
      background: rgba(56, 189, 248, 0.2); color: #38bdf8; border: 1px solid rgba(56, 189, 248, 0.3);
    }
    .lc-msg-role-tag.student {
      background: rgba(148, 163, 184, 0.15); color: #94a3b8;
    }
    .lc-msg-bubble {
      padding: 9px 13px; font-size: 13px; line-height: 1.45;
      word-break: break-word; white-space: pre-wrap;
    }
    .lc-msg-row.self .lc-msg-bubble {
      background: linear-gradient(135deg, #0284c7, #0369a1);
      color: #fff;
      border-radius: 16px 16px 4px 16px;
      box-shadow: 0 3px 10px rgba(2, 132, 199, 0.3);
    }
    .lc-msg-row.other .lc-msg-bubble {
      background: rgba(30, 41, 59, 0.95);
      border: 1px solid rgba(255, 255, 255, 0.08);
      color: #f1f5f9;
      border-radius: 16px 16px 16px 4px;
      box-shadow: 0 2px 8px rgba(0, 0, 0, 0.25);
    }
    .lc-msg-time {
      font-size: 9.5px; color: #64748b; margin-top: 3px;
    }

    /* Footer / Input */
    .lc-chat-footer {
      padding: 10px 12px;
      background: rgba(30, 41, 59, 0.7);
      border-top: 1px solid rgba(255, 255, 255, 0.08);
      position: relative;
    }
    .lc-chat-input-wrap {
      flex: 1; position: relative;
      background: rgba(15, 23, 42, 0.8);
      border: 1px solid rgba(255, 255, 255, 0.14);
      border-radius: 20px;
      display: flex; align-items: center;
      padding: 4px 10px;
      transition: border-color .15s, box-shadow .15s;
    }
    .lc-chat-input-wrap:focus-within {
      border-color: #38bdf8;
      box-shadow: 0 0 0 2px rgba(56, 189, 248, 0.2);
    }
    .lc-chat-input-wrap textarea {
      flex: 1; background: transparent; border: none; outline: none;
      color: #f8fafc; font-size: 13px; resize: none; max-height: 90px;
      line-height: 1.35; padding: 4px 0; font-family: inherit;
    }
    .lc-chat-input-wrap textarea::placeholder { color: #64748b; }
    .lc-chat-emoji-btn {
      background: transparent; border: none; font-size: 17px;
      cursor: pointer; padding: 2px 4px; border-radius: 50%;
      transition: transform .15s;
    }
    .lc-chat-emoji-btn:hover { transform: scale(1.2); }
    .lc-chat-send-btn {
      width: 36px; height: 36px; border-radius: 50%;
      background: linear-gradient(135deg, #0284c7, #0369a1);
      border: none; color: #fff; display: flex; align-items: center; justify-content: center;
      font-size: 14px; cursor: pointer; flex-shrink: 0;
      box-shadow: 0 2px 8px rgba(2, 132, 199, 0.4);
      transition: transform .15s, opacity .15s;
    }
    .lc-chat-send-btn:hover { transform: scale(1.06); }
    .lc-chat-send-btn:active { transform: scale(0.95); }

    /* Mini Emoji Picker */
    .lc-chat-emoji-picker {
      position: absolute; bottom: calc(100% + 10px); right: 0;
      background: rgba(15, 23, 42, 0.98);
      border: 1px solid rgba(255, 255, 255, 0.14);
      backdrop-filter: blur(20px);
      border-radius: 14px; padding: 8px;
      display: none; grid-template-columns: repeat(6, 1fr); gap: 4px;
      box-shadow: 0 14px 32px rgba(0, 0, 0, 0.6);
      z-index: 300;
    }
    .lc-chat-emoji-picker.show { display: grid; }
    .lc-chat-emoji-picker span {
      font-size: 18px; padding: 4px 6px; cursor: pointer;
      border-radius: 8px; text-align: center;
      transition: transform .12s, background .12s;
    }
    .lc-chat-emoji-picker span:hover {
      background: rgba(255, 255, 255, 0.12); transform: scale(1.25);
    }

    @media(max-width: 768px) {
      .lc-chat-drawer {
        width: 100vw !important;
        max-width: 100vw !important;
        border-radius: 0 !important;
        top: 0 !important;
        bottom: 50px !important;
        height: auto !important;
      }
    }

    /* ── Modal ── */
    .lc-modal-overlay {
      position: fixed; inset: 0; background: rgba(0,0,0,.72);
      display: flex; align-items: center; justify-content: center;
      z-index: 300; opacity: 0; pointer-events: none;
      transition: opacity .2s; backdrop-filter: blur(5px);
    }
    .lc-modal-overlay.open { opacity: 1; pointer-events: all; }
    .lc-modal {
      background: #111827; border: 1px solid rgba(255,255,255,.1);
      border-radius: 18px; width: 100%; max-width: 460px; margin: 16px;
      box-shadow: 0 24px 64px rgba(0,0,0,.6);
      transform: translateY(24px); transition: transform .2s; overflow: hidden;
    }
    .lc-modal-overlay.open .lc-modal { transform: translateY(0); }
    .lc-modal-head {
      padding: 18px 22px; border-bottom: 1px solid rgba(255,255,255,.06);
      display: flex; align-items: center; justify-content: space-between;
    }
    .lc-modal-head h4 { font-size: 15px; font-weight: 700; color: #f1f5f9; margin: 0; }
    .lc-modal-x {
      width: 28px; height: 28px; border-radius: 7px;
      background: rgba(255,255,255,.08); border: none; cursor: pointer;
      color: #94a3b8; font-size: 16px; display: flex; align-items: center; justify-content: center;
    }
    .lc-modal-x:hover { background: rgba(255,255,255,.14); color: #fff; }
    .lc-modal-body { padding: 20px 22px; }
    .lc-modal-foot {
      padding: 14px 22px; border-top: 1px solid rgba(255,255,255,.06);
      display: flex; justify-content: flex-end; gap: 10px;
    }
    .lc-field { margin-bottom: 14px; }
    .lc-field label { display: block; font-size: 12px; font-weight: 600; color: #94a3b8; margin-bottom: 6px; }
    .lc-field input {
      width: 100%; padding: 10px 13px;
      background: rgba(255,255,255,.06); border: 1.5px solid rgba(255,255,255,.1);
      border-radius: 9px; font-size: 13px; color: #f1f5f9;
      font-family: 'Inter', sans-serif; outline: none; transition: border-color .2s;
    }
    .lc-field input:focus { border-color: <?php echo $accent; ?>; }

    /* ── Modern Custom Dialog for Live Class ── */
    .lc-dialog-overlay {
      position: fixed; inset: 0;
      background: rgba(0, 0, 0, 0.78);
      backdrop-filter: blur(10px);
      -webkit-backdrop-filter: blur(10px);
      display: flex; align-items: center; justify-content: center;
      z-index: 99999999 !important; opacity: 0; pointer-events: none;
      transition: opacity 0.22s cubic-bezier(0.16, 1, 0.3, 1);
      padding: 16px;
    }
    .lc-dialog-overlay.open { opacity: 1; pointer-events: all; }
    .lc-dialog-box {
      background: #111827;
      border: 1px solid rgba(255, 255, 255, 0.12);
      border-radius: 20px;
      width: 100%; max-width: 420px;
      padding: 28px 24px 22px;
      box-shadow: 0 25px 60px rgba(0, 0, 0, 0.7), 0 0 0 1px rgba(255, 255, 255, 0.05);
      text-align: center;
      transform: scale(0.92) translateY(12px);
      transition: transform 0.22s cubic-bezier(0.34, 1.56, 0.64, 1);
      position: relative;
    }
    .lc-dialog-overlay.open .lc-dialog-box {
      transform: scale(1) translateY(0);
    }
    .lc-dialog-icon {
      width: 68px; height: 68px; border-radius: 50%;
      margin: 0 auto 18px;
      display: flex; align-items: center; justify-content: center;
      font-size: 28px;
      background: rgba(239, 68, 68, 0.15);
      color: #ef4444;
      border: 1px solid rgba(239, 68, 68, 0.35);
      box-shadow: 0 0 25px rgba(239, 68, 68, 0.25);
    }
    .lc-dialog-icon.danger {
      background: rgba(239, 68, 68, 0.15);
      color: #ef4444;
      border-color: rgba(239, 68, 68, 0.35);
      box-shadow: 0 0 25px rgba(239, 68, 68, 0.25);
    }
    .lc-dialog-icon.warning {
      background: rgba(245, 158, 11, 0.15);
      color: #f59e0b;
      border-color: rgba(245, 158, 11, 0.35);
      box-shadow: 0 0 25px rgba(245, 158, 11, 0.25);
    }
    .lc-dialog-icon.info {
      background: rgba(56, 189, 248, 0.15);
      color: #38bdf8;
      border-color: rgba(56, 189, 248, 0.35);
      box-shadow: 0 0 25px rgba(56, 189, 248, 0.25);
    }
    .lc-dialog-title {
      font-size: 19px; font-weight: 800; color: #f8fafc;
      margin: 0 0 8px; letter-spacing: -0.01em;
    }
    .lc-dialog-desc {
      font-size: 13.5px; line-height: 1.55; color: #94a3b8;
      margin: 0 0 22px;
    }
    .lc-dialog-desc strong { color: #f1f5f9; font-weight: 600; }
    .lc-dialog-actions {
      display: flex; align-items: center; justify-content: center; gap: 10px;
    }
    .lc-dialog-btn {
      flex: 1; padding: 11px 16px; border-radius: 10px;
      font-size: 13.5px; font-weight: 700; font-family: 'Inter', sans-serif;
      cursor: pointer; border: none; display: inline-flex;
      align-items: center; justify-content: center; gap: 7px;
      transition: all 0.15s ease;
    }
    .lc-dialog-btn-cancel {
      background: #1e293b; color: #cbd5e1;
      border: 1px solid rgba(255, 255, 255, 0.1);
    }
    .lc-dialog-btn-cancel:hover {
      background: #334155; color: #f8fafc;
    }
    .lc-dialog-btn-confirm-danger {
      background: linear-gradient(135deg, #ef4444, #dc2626);
      color: #ffffff;
      box-shadow: 0 4px 14px rgba(239, 68, 68, 0.35);
    }
    .lc-dialog-btn-confirm-danger:hover {
      background: linear-gradient(135deg, #dc2626, #b91c1c);
      box-shadow: 0 6px 18px rgba(239, 68, 68, 0.5);
      transform: translateY(-1px);
    }

    /* ── Toast ── */
    #lcToast {
      position: fixed; bottom: 96px; left: 50%;
      transform: translateX(-50%) translateY(16px);
      padding: 10px 22px; border-radius: 10px; font-size: 13px; font-weight: 600;
      color: #fff; z-index: 9999; opacity: 0; pointer-events: none;
      transition: opacity .3s, transform .3s;
      /* Fix: allow wrapping on narrow phones instead of overflowing */
      white-space: normal; text-align: center;
      max-width: calc(100vw - 32px);
      box-shadow: 0 4px 24px rgba(0,0,0,.5);
    }
    #lcToast.show { opacity: 1; transform: translateX(-50%) translateY(0); }
    #lcToast.green { background: rgba(16,185,129,.95); }
    #lcToast.red   { background: rgba(239,68,68,.95); }
    #lcToast.blue  { background: rgba(23,146,187,.95); }

    /* ── Safe area support for notched phones (iPhone X+, Android notch) ── */
    #lcControls {
      /* Extend bar height to cover home indicator on notched phones */
      padding-bottom: env(safe-area-inset-bottom, 0px);
      height: calc(56px + env(safe-area-inset-bottom, 0px));
    }
    #videoGrid {
      /* Video grid must not overlap the compact notch-adjusted controls bar */
      bottom: calc(56px + env(safe-area-inset-bottom, 0px));
    }

    /* ── Video tile: disable double-tap zoom on iOS (causes accidental zooms during call) ── */
    .video-tile { touch-action: manipulation; }

    /* ── Modal: cap height on small screens so it doesn't exceed viewport ── */
    .lc-modal {
      max-height: calc(100vh - 32px);
      display: flex;
      flex-direction: column;
      overflow: hidden;
    }
    .lc-modal-body {
      flex: 1;
      overflow-y: auto;
      -webkit-overflow-scrolling: touch;
    }

    /* ── Responsive: Tablet / small laptop ── */
    @media (max-width: 900px) {
      .lc-topbar, .lc-main { left: 0; }
      .lc-topbar { padding: 0 12px; }
      #lcControls::before { width: 0; }
    }

    /* ── Responsive: Phone (≤600px) ── */
    @media (max-width: 600px) {

      #dashPanel { padding: 12px; gap: 10px; }
      .lc-card { border-radius: 12px; }
      .lc-card-hdr { padding: 10px 14px; }
      .lc-card-hdr h3 { font-size: 13px; }
      .lc-card-sessions .lc-card-body { padding: 12px 14px; }
      .sess-card { padding: 10px 12px; gap: 8px; flex-direction: column; align-items: flex-start; }
      .sess-actions { width: 100%; display: flex; gap: 6px; margin-top: 4px; }
      .btn-lc { padding: 5px 10px; font-size: 11px; height: 28px; }

      /* Fix: reduce gap and padding on narrow phones */
      #videoGrid {
        gap: 6px; padding: 6px;
      }

      /* Scale down initials ring and hide duplicate name inside avatar */
      .tile-avatar .av-ring { width: 44px; height: 44px; font-size: 16px; box-shadow: 0 2px 10px rgba(<?php echo $accentRgb; ?>,.3); }
      .tile-avatar .av-name { display: none !important; }

      /* Scale down tile overlays and badges */
      .tile-label { font-size: 9px; padding: 2px 7px; bottom: 6px; left: 6px; }
      .tile-mic-off { font-size: 8.5px; padding: 2px 7px; bottom: 6px; right: 6px; }
      .tile-away { font-size: 8.5px; padding: 2px 7px; top: 6px; left: 6px; }
      .tile-conn-badge { font-size: 8.5px; padding: 2px 6px; top: 6px; right: 6px; }

      /* Controls bar: icon-only on small phones, bigger touch targets */
      .ctrl-btn span { display: none; }
      .ctrl-btn { padding: 10px 14px; font-size: 14px; gap: 6px; min-width: 44px; min-height: 44px; }
      .ctrl-btn i { font-size: 17px; }
      #lcControls { gap: 6px; padding-left: 6px; padding-right: 6px; }

      /* Topbar: trim class name and hide connectivity text label */
      .lc-class-name { max-width: 120px; font-size: 12px; }
      .cp-label { display: none; } /* Hide "Connectivity" text, keep dots */
      #connIndicator span { display: none; }

      /* Screen share badge labels */
      .screen-badge { font-size: 10px; padding: 4px 9px; }
      .screen-stop-btn { font-size: 10px; padding: 4px 9px; }

      /* Toast position: raised above taller controls bar on phones */
      #lcToast { bottom: calc(88px + env(safe-area-inset-bottom, 0px)); font-size: 12px; }

      /* Session cards on dashboard: stack actions vertically */
      .sess-card { flex-wrap: wrap; gap: 10px; }
      .sess-actions { width: 100%; justify-content: flex-end; }

      /* Modal: near-fullscreen on phones */
      .lc-modal { border-radius: 12px; margin: 10px; max-height: calc(100vh - 20px); }
      .lc-modal-head { padding: 14px 16px; }
      .lc-modal-body { padding: 14px 16px; }
      .lc-modal-foot { padding: 10px 16px; }
    }

    /* ── Responsive: Very small phones (≤380px) ── */
    @media (max-width: 380px) {
      .lc-class-name { max-width: 90px; }
      .ctrl-btn { padding: 8px 10px; min-width: 40px; min-height: 40px; }
      /* Hide part-count on tiny screens to save topbar space */
      .part-count span { display: none; }
    }
    <?php if ($isTeacher): ?>
    .t-sidebar{position:fixed;top:0;left:0;width:260px;height:100vh;background:linear-gradient(180deg,#0f2027 0%,#203a43 55%,#2c5364 100%);display:flex;flex-direction:column;z-index:200;transition:transform .3s cubic-bezier(.4,0,.2,1);transform:translateX(-260px);}
    .t-sidebar.open{transform:translateX(0);}
    @media(min-width: 901px) { .t-sidebar{transform:translateX(0);} }
    .sb-brand{padding:22px 20px 16px;border-bottom:1px solid rgba(255,255,255,.07);}
    .sb-logo{width:40px;height:40px;border-radius:10px;background:linear-gradient(135deg,#10b981,#059669);display:inline-flex;align-items:center;justify-content:center;margin-bottom:8px;box-shadow:0 4px 14px rgba(16,185,129,.4);}
    .sb-logo i{color:#fff;font-size:17px;}
    .sb-brand h2{color:#fff;font-size:18px;font-weight:800;margin:0;}
    .sb-brand h2 span{color:#10b981;}
    .sb-brand p{color:rgba(255,255,255,.3);font-size:10px;margin:2px 0 0;}
    .sb-nav{flex:1;padding:10px 0;overflow-y:auto;}
    .sb-nav-sec{padding:10px 20px 4px;font-size:9px;font-weight:700;color:rgba(255,255,255,.22);letter-spacing:1.5px;text-transform:uppercase;}
    .sb-nav ul{list-style:none;margin:0;padding:0;}
    .sb-nav li a{display:flex;align-items:center;gap:10px;padding:10px 20px;color:rgba(255,255,255,.55);text-decoration:none;font-size:13px;font-weight:500;transition:all .18s;border-left:3px solid transparent;}
    .sb-nav li a:hover{background:rgba(255,255,255,.06);color:#fff;}
    .sb-nav li.active a{background:rgba(16,185,129,.15);color:#fff;border-left-color:#10b981;}
    .sb-nav li a i{width:16px;text-align:center;font-size:13px;}
    .sb-footer{padding:14px 20px;border-top:1px solid rgba(255,255,255,.07);}
    .sb-user{display:flex;align-items:center;gap:10px;margin-bottom:10px;}
    .sb-av{width:36px;height:36px;border-radius:9px;background:linear-gradient(135deg,#10b981,#059669);display:flex;align-items:center;justify-content:center;font-size:13px;font-weight:800;color:#fff;flex-shrink:0;}
    .sb-meta strong{display:block;color:#fff;font-size:12px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:160px;}
    .sb-meta span{color:rgba(255,255,255,.38);font-size:10px;}
    .sb-out{display:flex;align-items:center;justify-content:center;gap:6px;padding:8px;width:100%;background:rgba(255,255,255,.06);color:rgba(255,255,255,.55);border:1px solid rgba(255,255,255,.1);border-radius:8px;font-size:12px;font-weight:500;text-decoration:none;transition:all .18s;}
    .sb-out:hover{background:rgba(255,255,255,.12);color:#fff;}
    .sb-submenu{list-style:none;padding:0;margin:0;background:rgba(0,0,0,0.15);border-left:3px solid rgba(16,185,129,0.3);}
    .sb-submenu li a{padding:8px 20px 8px 40px !important;font-size:12px !important;color:rgba(255, 255, 255, 0.6) !important;border-left:none !important;}
    .sb-submenu li a:hover{color:#fff !important;background:rgba(255,255,255,0.05) !important;}
    .sb-submenu li.active a{color:#fff !important;background:rgba(16,185,129,0.15) !important;font-weight:700;}
    @media(min-width: 901px) { .cl-main{margin-left:260px !important;} }
    <?php endif; ?>

    /* ── Dev Performance Diagnostics Overlay (Shift+D) ── */
    #lcDevDiagnostics {
      position: fixed; top: 68px; left: 20px; z-index: 9999999;
      background: rgba(15, 23, 42, 0.94); border: 1.5px solid rgba(56, 189, 248, 0.45);
      border-radius: 12px; padding: 12px 16px; min-width: 300px; max-width: 380px;
      backdrop-filter: blur(16px); box-shadow: 0 16px 36px rgba(0,0,0,0.65);
      font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
      font-size: 11px; color: #cbd5e1; display: none; line-height: 1.5; user-select: none;
    }
    #lcDevDiagnostics.show { display: block; }
    .diag-head {
      display: flex; align-items: center; justify-content: space-between;
      border-bottom: 1px solid rgba(255,255,255,0.1); padding-bottom: 6px; margin-bottom: 8px;
    }
    .diag-head strong { color: #38bdf8; font-size: 12px; display: flex; align-items: center; gap: 6px; }
    .diag-x {
      background: transparent; border: none; color: #94a3b8; font-size: 15px;
      cursor: pointer; padding: 0 4px; line-height: 1; border-radius: 4px;
    }
    .diag-x:hover { color: #fff; background: rgba(255,255,255,0.1); }
    .diag-sec-title {
      font-size: 10px; font-weight: 700; color: #94a3b8; text-transform: uppercase;
      letter-spacing: 0.5px; margin: 6px 0 3px 0;
    }
    .diag-row { display: flex; justify-content: space-between; margin-bottom: 2.5px; }
    .diag-lbl { color: #94a3b8; }
    .diag-val { color: #f8fafc; font-weight: 700; text-align: right; }
    .diag-val.good { color: #34d399; }
    .diag-val.warn { color: #fbbf24; }
    .diag-val.bad  { color: #f87171; }
    .diag-sep { height: 1px; background: rgba(255,255,255,0.08); margin: 6px 0; }

    /* ── Screen & Session Recording Styles ── */
    .ctrl-btn.recording {
      background: rgba(239, 68, 68, 0.25) !important;
      border-color: #ef4444 !important;
      color: #ef4444 !important;
      box-shadow: 0 0 16px rgba(239, 68, 68, 0.6) !important;
      animation: recButtonPulse 1.5s ease-in-out infinite alternate !important;
    }
    @keyframes recButtonPulse {
      0% { box-shadow: 0 0 4px rgba(239, 68, 68, 0.4); transform: scale(1); }
      100% { box-shadow: 0 0 18px rgba(239, 68, 68, 0.85); transform: scale(1.08); }
    }
    @keyframes pulseRecordDot {
      0%, 100% { opacity: 1; transform: scale(1); }
      50% { opacity: 0.3; transform: scale(0.85); }
    }

    /* Floating Recording Indicator Pill (Top Center) */
    .lc-recording-indicator {
      position: fixed;
      top: 68px;
      left: 50%;
      transform: translateX(-50%);
      z-index: 999999;
      background: rgba(15, 23, 42, 0.95);
      border: 1.5px solid rgba(239, 68, 68, 0.5);
      backdrop-filter: blur(16px);
      -webkit-backdrop-filter: blur(16px);
      border-radius: 99px;
      padding: 5px 14px 5px 12px;
      display: flex;
      align-items: center;
      gap: 9px;
      box-shadow: 0 10px 30px rgba(0, 0, 0, 0.6), 0 0 20px rgba(239, 68, 68, 0.25);
      animation: slideInDownRec 0.28s cubic-bezier(0.16, 1, 0.3, 1);
      user-select: none;
    }
    @keyframes slideInDownRec {
      from { transform: translateX(-50%) translateY(-20px); opacity: 0; }
      to { transform: translateX(-50%) translateY(0); opacity: 1; }
    }
    .lc-recording-indicator .rec-dot-live {
      width: 9px;
      height: 9px;
      border-radius: 50%;
      background: #ef4444;
      box-shadow: 0 0 10px #ef4444;
      animation: pulseRecordDot 1.2s infinite;
      flex-shrink: 0;
    }
    .lc-recording-indicator .rec-label {
      font-size: 11px;
      font-weight: 800;
      color: #fca5a5;
      letter-spacing: 0.5px;
    }
    .lc-recording-indicator .rec-timer {
      font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
      font-size: 12.5px;
      font-weight: 700;
      color: #f8fafc;
      min-width: 60px;
    }
    .lc-recording-indicator .rec-actions {
      display: flex;
      align-items: center;
      gap: 6px;
      margin-left: 4px;
      padding-left: 8px;
      border-left: 1px solid rgba(255, 255, 255, 0.15);
    }
    .lc-recording-indicator .rec-ctrl-btn {
      background: rgba(255, 255, 255, 0.1);
      border: 1px solid rgba(255, 255, 255, 0.14);
      color: #e2e8f0;
      border-radius: 6px;
      padding: 3px 8px;
      font-size: 11px;
      font-weight: 600;
      cursor: pointer;
      display: flex;
      align-items: center;
      gap: 4px;
      transition: all 0.15s ease;
    }
    .lc-recording-indicator .rec-ctrl-btn:hover {
      background: rgba(255, 255, 255, 0.2);
      color: #fff;
    }
    .lc-recording-indicator .rec-ctrl-btn.stop {
      background: rgba(239, 68, 68, 0.28);
      border-color: rgba(239, 68, 68, 0.45);
      color: #fca5a5;
    }
    .lc-recording-indicator .rec-ctrl-btn.stop:hover {
      background: #ef4444;
      color: #fff;
      border-color: #ef4444;
      box-shadow: 0 0 10px rgba(239, 68, 68, 0.5);
    }
    .lc-recording-indicator.paused .rec-dot-live {
      background: #fbbf24;
      box-shadow: 0 0 8px #fbbf24;
      animation: none;
    }
    .lc-recording-indicator.paused .rec-label {
      color: #fde68a;
    }

    /* Recording Complete Preview Modal */
    .rec-meta-grid {
      display: grid;
      grid-template-columns: repeat(3, 1fr);
      gap: 8px;
      margin: 14px 0;
    }
    .rec-meta-item {
      background: rgba(255, 255, 255, 0.04);
      border: 1px solid rgba(255, 255, 255, 0.08);
      border-radius: 10px;
      padding: 8px 10px;
      text-align: center;
    }
    .rec-meta-lbl {
      font-size: 10px;
      font-weight: 700;
      color: #94a3b8;
      text-transform: uppercase;
      letter-spacing: 0.5px;
      margin-bottom: 2px;
    }
    .rec-meta-val {
      font-size: 13px;
      font-weight: 700;
      color: #f8fafc;
    }

    /* ── Student Presence & Face-Tracking Monitor Responsive Styles ── */
    .mon-summary-grid {
      display: grid;
      grid-template-columns: repeat(auto-fit, minmax(112px, 1fr));
      gap: 8px;
      margin-bottom: 14px;
    }
    .mon-stat-card {
      background: #1e293b;
      border: 1px solid #334155;
      border-radius: 10px;
      padding: 10px 8px;
      text-align: center;
    }
    .mon-stat-val { font-size: 20px; font-weight: 800; line-height: 1.15; }
    .mon-stat-lbl { font-size: 10px; color: #94a3b8; font-weight: 700; text-transform: uppercase; letter-spacing: .45px; margin-top: 4px; }
    .mon-dist-wrap {
      background: #1e293b;
      border: 1px solid #334155;
      border-radius: 10px;
      padding: 10px 12px;
      margin-bottom: 14px;
    }
    .mon-dist-bar {
      display: flex;
      height: 10px;
      border-radius: 99px;
      overflow: hidden;
      background: #0f172a;
      margin: 8px 0;
    }
    .mon-dist-legend {
      display: flex;
      flex-wrap: wrap;
      gap: 6px 12px;
      font-size: 11px;
      color: #cbd5e1;
    }
    .mon-toolbar {
      display: flex;
      flex-wrap: wrap;
      align-items: center;
      gap: 8px;
      margin-bottom: 12px;
    }
    .mon-search {
      flex: 1 1 180px;
      min-width: 150px;
      background: #0f172a;
      border: 1px solid #334155;
      color: #f8fafc;
      border-radius: 8px;
      padding: 7px 10px;
      font-size: 12px;
      outline: none;
    }
    .mon-search:focus { border-color: #38bdf8; }
    .mon-filter-btn {
      background: rgba(255,255,255,.06);
      color: #cbd5e1;
      border: 1px solid #334155;
      border-radius: 99px;
      padding: 5px 10px;
      font-size: 11px;
      font-weight: 700;
      cursor: pointer;
    }
    .mon-filter-btn.active {
      background: #0ea5e9;
      color: #082f49;
      border-color: #38bdf8;
    }
    .mon-stu-card {
      background: #1e293b;
      border: 1px solid #334155;
      border-radius: 10px;
      padding: 11px 13px;
      display: flex;
      flex-direction: column;
      gap: 8px;
    }
    .mon-stu-top {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 10px;
      flex-wrap: wrap;
    }
    .mon-pill {
      display: inline-flex;
      align-items: center;
      gap: 4px;
      padding: 2px 8px;
      border-radius: 99px;
      font-size: 10.5px;
      font-weight: 700;
      border: 1px solid transparent;
      white-space: nowrap;
    }
    .mon-meta-row {
      display: flex;
      flex-wrap: wrap;
      gap: 6px 14px;
      font-size: 11px;
      color: #94a3b8;
      border-top: 1px solid rgba(255,255,255,.06);
      padding-top: 7px;
    }
    .mon-meta-row strong { color: #e2e8f0; font-weight: 700; }
    @media (max-width: 768px) {
      #stuTrackingPill { max-width: 160px !important; padding: 3px 8px !important; font-size: 10px !important; }
      #attentionPill { padding: 4px 8px !important; }
      #attLabel { font-size: 10.5px !important; }
      #interactionsModal .lc-modal-box { width: 96vw !important; max-width: 96vw !important; margin: 12px auto !important; }
    }
    @media (max-width: 520px) {
      #stuTrackingPill { max-width: 125px !important; }
      .mon-summary-grid { grid-template-columns: repeat(2, 1fr); }
    }
  </style>
</head>
<body<?php echo !$isTeacher ? ' class="stu-ui stu-live"' : ''; ?>>

<div class="cl-sidebar-overlay" id="sidebarOverlay" onclick="closeSidebar()"></div>
<div id="lcToast"></div>
<div id="remoteAudioContainer" style="display:none;" aria-hidden="true"></div>

<!-- Dev Performance Diagnostics Overlay (Toggle with Shift+D) -->
<div id="lcDevDiagnostics">
  <div class="diag-head">
    <strong><i class="fa fa-tachometer"></i> Performance HUD</strong>
    <span style="font-size: 9px; color: #64748b; margin-left: auto; margin-right: 8px;">(Shift+D)</span>
    <button class="diag-x" onclick="toggleDevDiagnostics(false)">&times;</button>
  </div>
  <div id="diagContent">
    <div style="color:#94a3b8;font-size:11px;">Initializing diagnostics...</div>
  </div>
</div>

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
      <li><a href="quizzes"><i class="fa fa-question-circle"></i> My Quizzes</a></li>
      <li><a href="study_plan_history"><i class="fa fa-history"></i> Study Plan History</a></li>
      <li><a href="grades"><i class="fa fa-bar-chart"></i> Grades</a></li>
    </ul>
  </nav>
  <div class="stu-sb-foot">
    <div class="stu-sb-user">
      <div class="stu-sb-av"><?php echo strtoupper(substr($user['first_name'] ?? '',0,1).substr($user['last_name'] ?? '',0,1)); ?></div>
      <div class="stu-sb-meta">
        <strong><?php echo htmlspecialchars($user['first_name'].' '.$user['last_name']); ?></strong>
        <span>Student</span>
      </div>
    </div>
    <a href="logout" class="stu-sb-out"><i class="fa fa-sign-out"></i> Sign Out</a>
  </div>
</aside>
<?php endif; ?>

<!-- Topbar -->
<div class="lc-topbar">
  <div class="lc-topbar-left">
    <button class="cl-hamburger" onclick="openSidebar()" aria-label="Menu"><i class="fa fa-bars"></i></button>
    <span class="lc-class-name"><?php echo htmlspecialchars($class['class_name']); ?></span>
    <span class="lc-live-badge" id="liveBadge" style="display:none;">
      <span class="lc-live-dot"></span> LIVE
    </span>
  </div>
  <div class="lc-topbar-right">
    <div class="part-count" id="partWrap" style="display:none;">
      <i class="fa fa-users"></i> <span id="partCount">1</span>
    </div>
    <div id="connIndicator" title="Your internet connectivity">
      <div class="conn-bars">
        <div class="conn-bar" id="cb1" style="height:4px;"></div>
        <div class="conn-bar" id="cb2" style="height:7px;"></div>
        <div class="conn-bar" id="cb3" style="height:10px;"></div>
        <div class="conn-bar" id="cb4" style="height:14px;"></div>
      </div>
      <span id="connLabel">--</span>
    </div>
    <?php if(!$isTeacher): ?>
    <div id="stuTrackingPill" onclick="recalibrateFaceAI()" title="AI face tracking runs locally in your browser and shares observable face visibility &amp; head orientation with your instructor. Click to recalibrate." style="display:none;cursor:pointer;background:rgba(255,255,255,.08);padding:4px 10px;border-radius:99px;align-items:center;gap:6px;border:1px solid rgba(255,255,255,.15);font-size:11px;font-weight:700;color:#e2e8f0;white-space:nowrap;max-width:260px;overflow:hidden;text-overflow:ellipsis;">
      <span id="stuTrackDot" style="width:7px;height:7px;border-radius:50%;background:#38bdf8;flex-shrink:0;"></span>
      <span id="stuTrackLabel" style="overflow:hidden;text-overflow:ellipsis;">Face Tracking: Initializing</span>
    </div>
    <button type="button" id="btnStuReconnect" onclick="manualStudentReconnect()" title="Reconnect to your instructor" style="display:none;background:#f59e0b;color:#0f172a;border:none;padding:4px 11px;border-radius:99px;font-size:11px;font-weight:800;cursor:pointer;align-items:center;gap:5px;white-space:nowrap;">
      <i class="fa fa-refresh"></i> Reconnect
    </button>
    <?php endif; ?>
    <?php if($isTeacher): ?>
    <button type="button" class="btn-lc blue sm" onclick="openAttendanceModal()" title="View Online Class Attendance" style="display:none !important;margin:0;align-items:center;gap:6px;height:30px;padding:0 11px;font-size:11.5px;border-radius:8px;font-weight:600;">
      <i class="fa fa-list-alt"></i> Attendance
    </button>
    <div id="attentionPill" onclick="openInteractionsModal()" title="Open Student Presence &amp; Face Tracking Monitor" style="display:none;cursor:pointer;background:rgba(255,255,255,.08);padding:5px 12px;border-radius:20px;align-items:center;gap:7px;border:1px solid rgba(255,255,255,.15);transition:background .2s;">
      <span id="attDot" style="width:8px;height:8px;border-radius:50%;background:#10b981;box-shadow:0 0 6px #10b981;"></span>
      <span id="attLabel" style="font-size:11.5px;font-weight:700;color:#fff;">Monitor: 0 connected</span>
    </div>
    <div id="connPanel" onclick="toggleConnOverlay()" title="Student connectivity">
      <div style="display:flex;gap:4px;align-items:center;" id="cpDots"></div>
      <span class="cp-label">Connectivity</span>
    </div>
    <?php endif; ?>
  </div>
</div>

<!-- Main area -->
<div class="lc-main" id="lcMain">

  <!-- Dashboard panel (erased in favor of class_view online tab) -->
  <div id="dashPanel" tabindex="0" style="display:none !important;outline:none;">

    <!-- Top Action / Header Bar (Separated from scroll) -->
    <div class="lc-card lc-card-hdr-wrap">
      <div class="lc-card-hdr">
        <h3><i class="fa fa-video-camera"></i> Online Classes</h3>
        <?php if(!$isTeacher): ?>
        <a href="class_view?id=<?php echo $class_id; ?>&tab=online" class="stu-live-back"><i class="fa fa-arrow-left"></i> Back to Class</a>
        <?php endif; ?>
        <?php if($isTeacher): ?>
        <button class="btn-lc accent sm" onclick="openScheduleModal()">
          <i class="fa fa-plus"></i> New Session
        </button>
        <?php endif; ?>
      </div>
    </div>

    <!-- Sessions list card (Scrollable area) -->
    <div class="lc-card lc-card-sessions">
      <div class="lc-card-body" id="sessListWrap">
        <?php if(empty($sessions)): ?>
        <div class="empty-state">
          <i class="fa fa-video-camera"></i>
          <?php echo $isTeacher ? 'No online classes yet. Schedule your first online class.' : 'No online classes scheduled yet.'; ?>
        </div>
        <?php else: ?>
        <?php foreach($sessions as $s):
          $statusLabel = ['scheduled'=>'Scheduled','live'=>'LIVE','ended'=>'Ended'][$s['status']];
          $attQ = $conn->query("SELECT COUNT(*) AS c FROM live_attendance WHERE session_id={$s['id']}");
          $attCount = $attQ->fetch_assoc()['c'];
        ?>
        <div class="sess-card" id="sessCard_<?php echo $s['id']; ?>" data-session-id="<?php echo $s['id']; ?>">
          <div class="sess-dot <?php echo $s['status']; ?>"></div>
          <div class="sess-info">
            <div class="sess-title"><?php echo htmlspecialchars(str_ireplace('Live Class', 'Online Class', $s['title'] ?: 'Online Class')); ?></div>
            <div class="sess-meta">
              <span><?php echo $statusLabel; ?></span>
              <?php if($s['scheduled_at']): ?>
              <span><i class="fa fa-calendar"></i><?php echo date('M d, Y g:i A', strtotime($s['scheduled_at'])); ?></span>
              <?php endif; ?>
              <?php if($s['started_at']): ?>
              <span><i class="fa fa-play"></i>Started <?php echo date('g:i A', strtotime($s['started_at'])); ?></span>
              <?php endif; ?>
              <span><i class="fa fa-users"></i><?php echo $attCount; ?> attended</span>
            </div>
          </div>
          <div class="sess-actions">
            <?php if($isTeacher): ?>
              <?php if($s['status']==='scheduled'): ?>
              <button class="btn-lc accent sm" onclick="startSession(<?php echo $s['id']; ?>,'<?php echo htmlspecialchars($s['room_id'] ?? ''); ?>')"><i class="fa fa-play"></i> Start</button>
              <?php elseif($s['status']==='live'): ?>
              <button class="btn-lc accent sm" onclick="joinCall(<?php echo $s['id']; ?>,'<?php echo $s['room_id']; ?>')"><i class="fa fa-video-camera"></i> Join</button>
              <button class="btn-lc red sm" onclick="endSession(<?php echo $s['id']; ?>)"><i class="fa fa-stop"></i> End</button>
              <?php endif; ?>
              <?php if($s['status']==='ended' || $s['status']==='live'): ?>
              <button class="btn-lc blue sm" onclick="viewAttendance(<?php echo $s['id']; ?>,'<?php echo htmlspecialchars(addslashes(str_ireplace('Live Class', 'Online Class', $s['title']?:'Online Class'))); ?>')"><i class="fa fa-list"></i> Attendance</button>
              <?php endif; ?>
              <button class="btn-lc ghost sm" onclick="deleteSession(<?php echo $s['id']; ?>, this)" title="Delete Session"><i class="fa fa-trash"></i></button>
            <?php else: ?>
              <?php if($s['status']==='live'): ?>
              <button class="btn-lc accent sm" onclick="joinAsStudent(<?php echo $s['id']; ?>,'<?php echo $s['room_id']; ?>')"><i class="fa fa-sign-in"></i> Join</button>
              <?php elseif($s['status']==='scheduled'): ?>
              <span style="font-size:11px;color:#f59e0b;font-weight:600;"><i class="fa fa-clock-o"></i> Upcoming</span>
              <?php else: ?>
              <span style="font-size:11px;color:#475569;font-weight:600;"><i class="fa fa-check"></i> Ended</span>
              <?php endif; ?>
            <?php endif; ?>
          </div>
        </div>
        <?php endforeach; ?>
        <?php endif; ?>
      </div>
    </div>

  </div><!-- /#dashPanel -->

  <!-- Video grid -->
  <div id="videoGrid">
    <!-- Connecting overlay -->
    <div id="connectingOverlay">
      <div class="conn-spinner"></div>
      <p>Connecting to session...</p>
    </div>
  </div><!-- /#videoGrid -->

  <!-- Floating Reactions Stage -->
  <div id="reactionsStage"></div>

  <!-- Quick Reactions Popover Bar -->
  <div id="reactionsBarPopover" class="reactions-bar-popover">
    <button class="react-btn" onclick="sendReaction('💖')" title="Heart">💖</button>
    <button class="react-btn" onclick="sendReaction('👍')" title="Thumbs Up">👍</button>
    <button class="react-btn" onclick="sendReaction('👏')" title="Clap">👏</button>
    <button class="react-btn" onclick="sendReaction('🎉')" title="Party">🎉</button>
    <button class="react-btn" onclick="sendReaction('🤔')" title="Thinking">🤔</button>
    <button class="react-btn" onclick="sendReaction('😂')" title="Joy">😂</button>
    <button class="react-btn" onclick="sendReaction('😮')" title="Surprise">😮</button>
    <button class="react-btn" onclick="sendReaction('🔥')" title="Fire">🔥</button>
  </div>

  <!-- Floating Active Screen Recording Indicator (Teacher) -->
  <?php if($isTeacher): ?>
  <div id="recordingIndicatorBar" class="lc-recording-indicator" style="display:none;">
    <span class="rec-dot-live"></span>
    <span class="rec-label" id="recIndicatorLabel">REC</span>
    <span class="rec-timer" id="recordingTimerText">00:00:00</span>
    <div class="rec-actions">
      <button type="button" class="rec-ctrl-btn" id="btnPauseResumeRec" onclick="togglePauseScreenRecording()" title="Pause / Resume Recording">
        <i class="fa fa-pause" id="recPauseIcon"></i> <span id="recPauseText">Pause</span>
      </button>
      <button type="button" class="rec-ctrl-btn stop" onclick="stopScreenRecording()" title="Stop Recording and Save">
        <i class="fa fa-stop"></i> Stop &amp; Save
      </button>
    </div>
  </div>
  <?php endif; ?>

  <!-- Controls bar -->
  <div id="lcControls">
    <div class="ctrl-btns-wrap">
      <button class="ctrl-btn on" id="btnMic" onclick="toggleMic()" title="Microphone (M)" aria-label="Microphone">
        <i class="fa fa-microphone" id="micIcon"></i>
      </button>
      <button class="ctrl-btn on" id="btnCam" onclick="toggleCam()" title="Camera (C)" aria-label="Camera">
        <i class="fa fa-video-camera" id="camIcon"></i>
      </button>
      <button class="ctrl-btn" id="btnRaiseHand" onclick="toggleRaiseHand()" title="Raise / Lower Hand" aria-label="Raise Hand">
        <i class="fa fa-hand-paper-o" id="raiseHandIcon" style="color:#f59e0b;font-size:15px;"></i>
      </button>
      <?php if($isTeacher): ?>
      <button class="ctrl-btn" id="btnInteractions" onclick="openInteractionsModal()" title="Student Presence &amp; Face Tracking Monitor" aria-label="Student Monitoring Dashboard" style="position:relative;">
        <i class="fa fa-eye" style="color:#2dd4bf;font-size:15px;"></i>
        <span id="btnAttBadge" style="position:absolute;top:-4px;right:-4px;background:#10b981;color:#fff;font-size:8.5px;font-weight:800;padding:1px 5px;border-radius:10px;box-shadow:0 2px 5px rgba(0,0,0,.4);display:none;">--</span>
      </button>
      <?php endif; ?>

      <!-- 3-Dot More Options Dropdown Menu -->
      <div style="position:relative;display:inline-flex;">
        <button class="ctrl-btn" id="btnMoreOptions" onclick="toggleMoreOptionsPopover(event)" title="More Actions" aria-label="More Actions" style="position:relative;">
          <i class="fa fa-ellipsis-v" style="color:#cbd5e1;font-size:15px;"></i>
          <span id="moreOptionsRecDot" style="display:none;position:absolute;top:-2px;right:-2px;width:8px;height:8px;border-radius:50%;background:#ef4444;box-shadow:0 0 8px #ef4444;animation:pulseRecordDot 1.2s infinite;"></span>
        </button>
        <div id="moreOptionsPopover" class="lc-more-popover">
          <!-- Quick Reactions Row -->
          <div style="padding:6px 10px 6px;">
            <div style="font-size:11px;font-weight:700;color:#94a3b8;text-transform:uppercase;letter-spacing:.5px;margin-bottom:6px;display:flex;align-items:center;gap:5px;">
              <i class="fa fa-smile-o" style="color:#fbbf24;font-size:13px;"></i> Reactions
            </div>
            <div style="display:flex;align-items:center;justify-content:space-between;gap:3px;background:rgba(255,255,255,.05);padding:4px 6px;border-radius:10px;">
              <button type="button" class="react-btn" onclick="sendReaction('💖')" title="Heart">💖</button>
              <button type="button" class="react-btn" onclick="sendReaction('👍')" title="Thumbs Up">👍</button>
              <button type="button" class="react-btn" onclick="sendReaction('👏')" title="Clap">👏</button>
              <button type="button" class="react-btn" onclick="sendReaction('🎉')" title="Party">🎉</button>
              <button type="button" class="react-btn" onclick="sendReaction('🤔')" title="Thinking">🤔</button>
              <button type="button" class="react-btn" onclick="sendReaction('😂')" title="Joy">😂</button>
              <button type="button" class="react-btn" onclick="sendReaction('😮')" title="Surprise">😮</button>
              <button type="button" class="react-btn" onclick="sendReaction('🔥')" title="Fire">🔥</button>
            </div>
          </div>

          <div class="lc-more-divider"></div>

          <!-- Share PowerPoint & Presentation -->
          <button type="button" class="lc-more-item" id="btnMorePpt" onclick="closeMoreOptionsPopover(); openPptModal();">
            <span class="lc-more-icon-wrap" style="background:rgba(249,115,22,.16);color:#f97316;">
              <i class="fa fa-file-powerpoint-o" id="pptIcon"></i>
            </span>
            <div class="lc-more-text">
              <span class="lc-more-title">PowerPoint &amp; Presentation</span>
              <span class="lc-more-sub">Share slides or monitor screen</span>
            </div>
          </button>

          <?php if($isTeacher): ?>
          <div class="lc-more-divider"></div>

          <!-- Class Attendance (Teacher Only) -->
          <button type="button" class="lc-more-item" onclick="closeMoreOptionsPopover(); openAttendanceModal();">
            <span class="lc-more-icon-wrap" style="background:rgba(14,165,233,.16);color:#38bdf8;">
              <i class="fa fa-list-alt"></i>
            </span>
            <div class="lc-more-text">
              <span class="lc-more-title">Class Attendance</span>
              <span class="lc-more-sub">View joined students &amp; participation</span>
            </div>
          </button>

          <!-- Screen Recording Option (Teacher Only) -->
          <button type="button" class="lc-more-item" id="btnMoreRecord" onclick="closeMoreOptionsPopover(); toggleScreenRecording();">
            <span class="lc-more-icon-wrap" style="background:rgba(239,68,68,.16);color:#f87171;">
              <i class="fa fa-circle" id="moreRecordIcon" style="font-size:14px;color:#ef4444;"></i>
            </span>
            <div class="lc-more-text">
              <span class="lc-more-title" id="moreRecordTitle">Screen Recording</span>
              <span class="lc-more-sub" id="moreRecordSub">Record class screen, mic &amp; audio</span>
            </div>
          </button>

          <div class="lc-more-divider"></div>

          <!-- Mute All Students (Teacher Only) -->
          <button type="button" class="lc-more-item" onclick="closeMoreOptionsPopover(); muteAllStudents();">
            <span class="lc-more-icon-wrap" style="background:rgba(239,68,68,.16);color:#f87171;">
              <i class="fa fa-microphone-slash"></i>
            </span>
            <div class="lc-more-text">
              <span class="lc-more-title">Mute All Students</span>
              <span class="lc-more-sub">Mute all connected microphones</span>
            </div>
          </button>

          <div class="lc-more-divider"></div>

          <!-- Send Check-In Prompt (Teacher Only) -->
          <button type="button" class="lc-more-item" onclick="closeMoreOptionsPopover(); nudgeDistractedStudents();">
            <span class="lc-more-icon-wrap" style="background:rgba(251,191,36,.16);color:#fbbf24;">
              <i class="fa fa-bell-o"></i>
            </span>
            <div class="lc-more-text">
              <span class="lc-more-title">Send Class Check-In</span>
              <span class="lc-more-sub">Send gentle check-in prompt to students</span>
            </div>
          </button>
          <?php endif; ?>

          <!-- Flip / Mirror My Video button hidden per request -->
        </div>
      </div>

      <!-- In-Call Chat Button (Google Meet / Messenger Style) -->
      <button class="ctrl-btn" id="btnToggleChat" onclick="toggleChatDrawer()" title="In-Call Messages (Chat)" aria-label="In-Call Chat" style="position:relative;">
        <i class="fa fa-commenting" id="chatBtnIcon" style="color:#38bdf8;font-size:15px;"></i>
        <span id="chatUnreadBadge" style="position:absolute;top:-4px;right:-4px;background:#ef4444;color:#fff;font-size:9px;font-weight:800;min-width:16px;height:16px;line-height:16px;text-align:center;border-radius:10px;padding:0 3px;display:none;box-shadow:0 2px 6px rgba(0,0,0,.5);">0</span>
      </button>

      <button class="ctrl-btn end" id="btnLeave" onclick="leaveCall()" title="<?php echo $isTeacher ? 'End Session' : 'Leave Call'; ?>" aria-label="<?php echo $isTeacher ? 'End Session' : 'Leave Call'; ?>">
        <i class="fa fa-phone" style="font-size:15px;"></i>
      </button>
    </div>
  </div>

  <!-- In-Call Chat Drawer (Google Meet / Messenger Style) -->
  <div id="lcChatDrawer" class="lc-chat-drawer">
    <div class="lc-chat-header">
      <div class="lc-chat-header-title">
        <i class="fa fa-comments" style="color:#38bdf8;font-size:16px;"></i>
        <span>In-Call Messages</span>
      </div>
      <button type="button" class="lc-chat-close-btn" onclick="toggleChatDrawer(false)" title="Close Chat" aria-label="Close Chat">
        <i class="fa fa-times"></i>
      </button>
    </div>

    <div class="lc-chat-banner">
      <i class="fa fa-info-circle"></i>
      <span>Messages are visible to everyone in the class during this call.</span>
    </div>

    <!-- Messages Container -->
    <div class="lc-chat-messages" id="chatMessagesContainer">
      <div class="lc-chat-empty" id="chatEmptyState">
        <div class="lc-chat-empty-icon"><i class="fa fa-commenting-o"></i></div>
        <h4>No messages yet</h4>
        <p>Send a message to start the conversation with your class!</p>
      </div>
    </div>

    <!-- Chat Input Area -->
    <div class="lc-chat-footer">
      <form id="chatForm" onsubmit="handleSendChatMessage(event)" style="display:flex;gap:8px;align-items:flex-end;width:100%;margin:0;">
        <div class="lc-chat-input-wrap">
          <textarea id="chatInput" rows="1" placeholder="Send a message to everyone..." onkeydown="handleChatKeyDown(event)" oninput="autoExpandChatInput(this)"></textarea>
          <button type="button" class="lc-chat-emoji-btn" onclick="toggleChatEmojiPicker(event)" title="Insert emoji">😊</button>
          
          <!-- Mini Emoji Picker -->
          <div id="chatEmojiPicker" class="lc-chat-emoji-picker">
            <span onclick="insertChatEmoji('👍')">👍</span>
            <span onclick="insertChatEmoji('👏')">👏</span>
            <span onclick="insertChatEmoji('🙌')">🙌</span>
            <span onclick="insertChatEmoji('❤️')">❤️</span>
            <span onclick="insertChatEmoji('🔥')">🔥</span>
            <span onclick="insertChatEmoji('🎉')">🎉</span>
            <span onclick="insertChatEmoji('😀')">😀</span>
            <span onclick="insertChatEmoji('😂')">😂</span>
            <span onclick="insertChatEmoji('🤔')">🤔</span>
            <span onclick="insertChatEmoji('🙋')">🙋</span>
            <span onclick="insertChatEmoji('💯')">💯</span>
            <span onclick="insertChatEmoji('✨')">✨</span>
          </div>
        </div>
        <button type="submit" class="lc-chat-send-btn" id="btnSendChat" title="Send message" aria-label="Send message">
          <i class="fa fa-paper-plane"></i>
        </button>
      </form>
    </div>
  </div>

</div><!-- /.lc-main -->

<!-- ── PowerPoint / Presentation Share Modal ── -->
<div class="lc-modal-overlay" id="pptModal">
  <div class="lc-modal" style="max-width:620px;">
    <div class="lc-modal-head" style="background:linear-gradient(135deg,#0c1a2e,#0f4c75);">
      <h4><i class="fa fa-file-powerpoint-o" style="color:#f97316;margin-right:7px;"></i> Share PowerPoint &amp; Presentation</h4>
      <button class="lc-modal-x" onclick="closeModal('pptModal')">&times;</button>
    </div>
    <div class="lc-modal-body" style="padding:20px;background:#0f172a;color:#f8fafc;">
      
      <!-- Follow Presenter / Monitor capture -->
      <div style="background:#1e293b;border:1px solid #334155;border-radius:12px;padding:16px;margin-bottom:16px;">
        <div style="display:flex;align-items:flex-start;gap:12px;">
          <div style="width:40px;height:40px;border-radius:10px;background:rgba(249,115,22,.15);color:#f97316;display:flex;align-items:center;justify-content:center;font-size:20px;flex-shrink:0;">
            <i class="fa fa-desktop"></i>
          </div>
          <div style="min-width:0;flex:1;">
            <div style="font-size:13px;font-weight:700;color:#f8fafc;">Follow Presenter — Share Entire Monitor</div>
            <div style="font-size:11px;color:#94a3b8;line-height:1.5;margin-top:3px;">Viewers see the same content that is visible on the monitor you choose. You can switch between PowerPoint, WPS, browser, PDF, or another app with Alt+Tab without starting a new share.</div>
            <div style="margin-top:10px;padding:9px 10px;border-radius:9px;background:rgba(56,189,248,.08);border:1px solid rgba(56,189,248,.18);font-size:10.5px;color:#bae6fd;line-height:1.45;">
              <strong style="color:#7dd3fc;">Best for presentations:</strong> Choose <b>Entire Screen</b> in the browser sharing picker, then keep PowerPoint/WPS and the slideshow on that monitor.
            </div>
          </div>
        </div>
        <button class="btn-lc accent sm" onclick="closeModal('pptModal'); launchPowerPointScreenShare();" style="margin-top:12px;background:linear-gradient(135deg,#f97316,#ea580c);border:none;width:100%;justify-content:center;">
          <i class="fa fa-play"></i> Start Follow Presenter Sharing
        </button>
      </div>



      <!-- Option 3: Pick / Upload Local Presentation File -->
      <div>
        <label style="font-size:12px;font-weight:700;color:#cbd5e1;margin-bottom:8px;display:block;">
          <i class="fa fa-upload" style="color:#10b981;"></i> Or Open Local File (.pptx, .ppt, .pdf):
        </label>
        <div onclick="document.getElementById('pptFileInput').click()" style="border:2px dashed #475569;border-radius:10px;padding:16px;text-align:center;cursor:pointer;background:#1e293b;transition:border-color .2s;">
          <i class="fa fa-cloud-upload" style="font-size:24px;color:#38bdf8;margin-bottom:4px;display:block;"></i>
          <span style="font-size:12px;color:#cbd5e1;font-weight:600;">Click to select PowerPoint (.pptx) or PDF file</span>
          <input type="file" id="pptFileInput" accept=".pptx,.ppt,.pdf" style="display:none;" onchange="handleLocalPptSelect(this)">
        </div>
      </div>

    </div>
    <div class="lc-modal-foot" style="background:#0f172a;border-top:1px solid #334155;">
      <button class="btn-lc ghost" onclick="closeModal('pptModal')">Cancel</button>
    </div>
  </div>
</div>

<!-- ── Modals ── -->
<?php if($isTeacher): ?>

<!-- Connectivity overlay -->
<div class="lc-modal-overlay" id="connOverlay">
  <div class="lc-modal" style="max-width:480px;">
    <div class="lc-modal-head">
      <h4><i class="fa fa-wifi" style="color:<?php echo $accent;?>;margin-right:7px;"></i> Student Connectivity</h4>
      <button class="lc-modal-x" onclick="closeModal('connOverlay')">&times;</button>
    </div>
    <div class="lc-modal-body" id="connOverlayBody" style="max-height:380px;overflow-y:auto;padding:12px 16px;">
      <p style="color:#64748b;font-size:13px;text-align:center;padding:20px 0;">No students connected yet.</p>
    </div>
    <div class="lc-modal-foot">
      <button class="btn-lc ghost" onclick="closeModal('connOverlay')">Close</button>
    </div>
  </div>
</div>

<!-- Schedule modal -->
<div class="lc-modal-overlay" id="scheduleModal">
  <div class="lc-modal" style="max-width:480px;">
    <div class="lc-modal-head">
      <h4><i class="fa fa-calendar-plus-o" style="color:<?php echo $accent;?>;margin-right:7px;"></i> Schedule Online Class</h4>
      <button class="lc-modal-x" onclick="closeModal('scheduleModal')">&times;</button>
    </div>
    <div class="lc-modal-body">
      <!-- Date & Time split inputs -->
      <div class="cl-grid-2" style="display:grid; grid-template-columns:1fr 1fr; gap:12px; margin-bottom:12px;">
        <div class="lc-field" style="margin-bottom:0;">
          <label style="display:flex;align-items:center;gap:6px;font-size:12px;color:#94a3b8;font-weight:600;margin-bottom:6px;">
            <i class="fa fa-calendar" style="color:<?php echo $accent;?>;font-size:11px;"></i>
            Scheduled Date <span style="color:#ef4444;">*</span>
          </label>
          <input type="date" id="sessDateDay" required style="width:100%;padding:10px 12px;background:rgba(255,255,255,.06);border:1.5px solid rgba(255,255,255,.1);border-radius:9px;font-size:13px;color:#f1f5f9;font-family:inherit;outline:none;">
        </div>
        <div class="lc-field" style="margin-bottom:0;">
          <label style="display:flex;align-items:center;gap:6px;font-size:12px;color:#94a3b8;font-weight:600;margin-bottom:6px;">
            <i class="fa fa-clock-o" style="color:<?php echo $accent;?>;font-size:11px;"></i>
            Scheduled Time <span style="color:#ef4444;">*</span>
          </label>
          <input type="time" id="sessDateTime" required style="width:100%;padding:10px 12px;background:rgba(255,255,255,.06);border:1.5px solid rgba(255,255,255,.1);border-radius:9px;font-size:13px;color:#f1f5f9;font-family:inherit;outline:none;">
        </div>
      </div>

      <!-- Attendance Join & Participation Percentage Thresholds -->
      <div style="background:rgba(255,255,255,.04);border:1.5px solid rgba(255,255,255,.08);border-radius:12px;padding:12px 14px;margin-bottom:14px;max-width:100%;box-sizing:border-box;overflow:hidden;">
        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:10px;">
          <label style="display:flex;align-items:center;gap:6px;margin:0;font-size:12px;color:#f1f5f9;font-weight:700;">
            <i class="fa fa-percent" style="color:<?php echo $accent;?>;font-size:11px;"></i>
            Attendance Percentage Criteria
          </label>
          <span style="font-size:10px;color:#94a3b8;">Based on % time in class</span>
        </div>

        <div style="display:grid; grid-template-columns:minmax(0,1fr) minmax(0,1fr); gap:10px; margin-bottom:8px;">
          <div>
            <label style="font-size:11px;color:#86efac;font-weight:600;display:flex;align-items:center;gap:4px;margin-bottom:4px;">
              <span style="display:inline-block;width:7px;height:7px;border-radius:50%;background:#22c55e;"></span>
              Present Threshold
            </label>
            <div style="position:relative;">
              <input type="number" id="sessPresentThresh" value="70" min="1" max="100" style="width:100%;padding:8px 24px 8px 10px;background:rgba(255,255,255,.06);border:1.5px solid rgba(34,197,94,.3);border-radius:8px;font-size:13px;color:#f1f5f9;font-weight:700;outline:none;" oninput="updateThreshPreview()">
              <span style="position:absolute;right:8px;top:50%;transform:translateY(-50%);font-size:11px;color:#94a3b8;font-weight:700;">%</span>
            </div>
            <span style="font-size:9.5px;color:#94a3b8;display:block;margin-top:3px;">Marked Present if &ge; this %</span>
          </div>

          <div>
            <label style="font-size:11px;color:#fde047;font-weight:600;display:flex;align-items:center;gap:4px;margin-bottom:4px;">
              <span style="display:inline-block;width:7px;height:7px;border-radius:50%;background:#eab308;"></span>
              Late Threshold
            </label>
            <div style="position:relative;">
              <input type="number" id="sessLateThresh" value="30" min="0" max="99" style="width:100%;padding:8px 24px 8px 10px;background:rgba(255,255,255,.06);border:1.5px solid rgba(234,179,8,.3);border-radius:8px;font-size:13px;color:#f1f5f9;font-weight:700;outline:none;" oninput="updateThreshPreview()">
              <span style="position:absolute;right:8px;top:50%;transform:translateY(-50%);font-size:11px;color:#94a3b8;font-weight:700;">%</span>
            </div>
            <span style="font-size:9.5px;color:#94a3b8;display:block;margin-top:3px;">Marked Late if &ge; this %</span>
          </div>
        </div>

        <div id="threshSummary" style="font-size:10.5px;color:#cbd5e1;background:rgba(0,0,0,.25);padding:6px 10px;border-radius:6px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:6px;border:1px dashed rgba(255,255,255,.08);">
          <span><strong style="color:#4ade80;">● Present:</strong> &ge; <span id="lblPresentThresh">70</span>%</span>
          <span><strong style="color:#facc15;">● Late:</strong> <span id="lblLateThresh">30</span>% &ndash; <span id="lblLateMaxThresh">69</span>%</span>
          <span><strong style="color:#f87171;">● Absent:</strong> &lt; <span id="lblAbsentThresh">30</span>%</span>
        </div>
      </div>

      <div class="lc-field" style="display:none;">
        <label style="display:flex;align-items:center;gap:6px;">
          <i class="fa fa-book" style="color:<?php echo $accent;?>;font-size:11px;"></i>
          Class Record Term
        </label>
        <select id="sessTerm" style="width:100%;padding:10px 12px;border:1.5px solid rgba(255,255,255,.1);border-radius:9px;font-size:13px;font-family:inherit;background:#1e293b;color:#f1f5f9;cursor:pointer;outline:none;height:42px;min-height:42px;line-height:1.5;">
          <option value="midterm" <?php echo $activeSyncTerm === 'midterm' ? 'selected' : ''; ?>>&#9201; Midterm Term</option>
          <option value="final" <?php echo $activeSyncTerm === 'final' ? 'selected' : ''; ?>>&#9201; Final Term</option>
        </select>
      </div>
      <div id="scheduleAlert" style="display:none;margin-top:10px;padding:9px 13px;border-radius:8px;font-size:12px;"></div>
    </div>
    <div class="lc-modal-foot" style="display:flex;align-items:center;justify-content:flex-end;gap:10px;">
      <button class="btn-lc ghost" onclick="closeModal('scheduleModal')">Cancel</button>
      <button class="btn-lc accent" id="btnSchedule" onclick="scheduleSession()" style="min-width:120px;font-weight:700;"><i class="fa fa-check"></i> Save Schedule</button>
    </div>
  </div>
</div>

<!-- Attendance modal -->
<div class="lc-modal-overlay" id="attendanceModal">
  <div class="lc-modal" style="max-width:600px;">
    <div class="lc-modal-head">
      <h4 id="attModalTitle"><i class="fa fa-list" style="color:<?php echo $accent;?>;margin-right:7px;"></i> Attendance</h4>
      <div style="display:flex;align-items:center;gap:8px;">
        <button type="button" class="btn-lc ghost" id="btnExportLiveAtt" onclick="exportLiveAttendance()" title="Export Attendance to CSV" style="display:inline-flex;align-items:center;gap:5px;height:30px;padding:0 11px;font-size:11.5px;font-weight:700;border-radius:6px;">
          <i class="fa fa-download"></i> <span>Export</span>
        </button>
        <button class="lc-modal-x" onclick="closeModal('attendanceModal')" title="Close">&times;</button>
      </div>
    </div>
    <div class="lc-modal-body" id="attModalBody" style="max-height:400px;overflow-y:auto;">
      <div style="text-align:center;padding:24px;color:#64748b;"><i class="fa fa-spinner fa-spin fa-2x"></i></div>
    </div>
    <div class="lc-modal-foot">
      <button class="btn-lc ghost" onclick="closeModal('attendanceModal')">Close</button>
    </div>
  </div>
</div>

<!-- ── Student Presence & Face-Tracking Monitor Modal (Teacher) ── -->
<div class="lc-modal-overlay" id="interactionsModal">
  <div class="lc-modal" style="max-width:860px;">
    <div class="lc-modal-head" style="background:linear-gradient(135deg,#0c1a2e,#064e3b);">
      <h4 style="display:flex;align-items:center;gap:8px;">
        <i class="fa fa-eye" style="color:#2dd4bf;"></i>
        <span>Student Presence &amp; Face-Tracking Monitor</span>
      </h4>
      <button class="lc-modal-x" onclick="closeModal('interactionsModal')">&times;</button>
    </div>
    <div class="lc-modal-body" id="interactionsModalBody" style="max-height:70vh;overflow-y:auto;background:#0f172a;color:#f8fafc;padding:18px;">
      <div style="text-align:center;padding:30px;color:#94a3b8;"><i class="fa fa-spinner fa-spin fa-2x"></i></div>
    </div>
    <div class="lc-modal-foot" style="background:#0f172a;border-top:1px solid #334155;display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;">
      <div style="font-size:11px;color:#94a3b8;line-height:1.45;flex:1;min-width:220px;">
        <i class="fa fa-info-circle" style="color:#2dd4bf;"></i> Observable face presence &amp; head-orientation signals processed locally via MediaPipe. Head direction is only an observable context signal—not a definitive measure of attention or learning.
      </div>
      <button class="btn-lc ghost" onclick="closeModal('interactionsModal')">Close</button>
    </div>
  </div>
</div>

<!-- ── Screen & Session Recording Saved / Preview Modal (Teacher) ── -->
<div class="lc-modal-overlay" id="recSavedModal">
  <div class="lc-modal" style="max-width:620px;">
    <div class="lc-modal-head" style="background:linear-gradient(135deg,#0c1a2e,#991b1b);">
      <h4 style="display:flex;align-items:center;gap:8px;">
        <i class="fa fa-video-camera" style="color:#f87171;"></i>
        <span>Class Recording Complete</span>
      </h4>
      <button class="lc-modal-x" onclick="closeModal('recSavedModal')">&times;</button>
    </div>
    <div class="lc-modal-body" style="background:#0f172a;color:#f8fafc;padding:18px 20px;">
      <!-- Video Player Preview -->
      <div style="position:relative;width:100%;background:#000;border-radius:12px;overflow:hidden;margin-bottom:14px;box-shadow:0 8px 24px rgba(0,0,0,0.6);border:1px solid rgba(255,255,255,0.1);">
        <video id="recPreviewVideo" controls playsinline style="width:100%;max-height:300px;display:block;outline:none;background:#000;"></video>
      </div>

      <!-- Recording Metadata Grid -->
      <div class="rec-meta-grid">
        <div class="rec-meta-item">
          <div class="rec-meta-lbl"><i class="fa fa-clock-o" style="color:#38bdf8;"></i> Duration</div>
          <div class="rec-meta-val" id="recModalDuration">00:00:00</div>
        </div>
        <div class="rec-meta-item">
          <div class="rec-meta-lbl"><i class="fa fa-database" style="color:#34d399;"></i> File Size</div>
          <div class="rec-meta-val" id="recModalSize">0 MB</div>
        </div>
        <div class="rec-meta-item">
          <div class="rec-meta-lbl"><i class="fa fa-film" style="color:#fbbf24;"></i> Format</div>
          <div class="rec-meta-val" id="recModalFormat">WebM Video</div>
        </div>
      </div>

      <!-- Title / Filename Input -->
      <div class="lc-field" style="margin-bottom:6px;">
        <label style="display:flex;align-items:center;gap:6px;color:#cbd5e1;font-size:12px;font-weight:600;margin-bottom:6px;">
          <i class="fa fa-pencil" style="color:#38bdf8;"></i> Recording Title / File Name:
        </label>
        <input type="text" id="recMaterialTitle" value="" placeholder="e.g. Recorded Class - Lecture Topic" style="width:100%;padding:10px 12px;background:rgba(255,255,255,.06);border:1.5px solid rgba(255,255,255,.12);border-radius:9px;font-size:13px;color:#f1f5f9;font-family:inherit;outline:none;">
      </div>
      <div id="recUploadStatus" style="display:none;margin-top:10px;padding:9px 12px;border-radius:8px;font-size:12px;"></div>
    </div>
    <div class="lc-modal-foot" style="background:#0f172a;border-top:1px solid #334155;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;">
      <button type="button" class="btn-lc ghost" onclick="closeModal('recSavedModal')">Close</button>
      <div style="display:flex;gap:8px;">
        <button type="button" class="btn-lc blue" id="btnDownloadRec" onclick="downloadRecordedVideo()" style="font-weight:700;">
          <i class="fa fa-download"></i> Download Video
        </button>
        <button type="button" class="btn-lc accent" id="btnSaveRecToMaterials" onclick="saveRecordingToClassMaterials()" style="font-weight:700;">
          <i class="fa fa-cloud-upload"></i> Save to Materials
        </button>
      </div>
    </div>
  </div>
</div>
<?php endif; ?>

<!-- Modern Interactive Live Dialog Modal -->
<div class="lc-dialog-overlay" id="customLiveDialogOverlay" role="dialog" aria-modal="true">
  <div class="lc-dialog-box">
    <div class="lc-dialog-icon danger" id="liveDialogIconWrap">
      <i id="liveDialogIcon" class="fa fa-trash"></i>
    </div>
    <h3 class="lc-dialog-title" id="liveDialogTitle">Delete Scheduled Session?</h3>
    <p class="lc-dialog-desc" id="liveDialogDesc">Are you sure you want to delete this scheduled session? This action cannot be undone.</p>
    <div class="lc-dialog-actions" id="liveDialogActions">
      <button type="button" class="lc-dialog-btn lc-dialog-btn-cancel" id="liveDialogCancelBtn" onclick="closeLiveDialog()">Cancel</button>
      <button type="button" class="lc-dialog-btn lc-dialog-btn-confirm-danger" id="liveDialogConfirmBtn"><i class="fa fa-trash"></i> <span>Yes, Delete</span></button>
    </div>
  </div>
</div>

<script src="<?php echo cenlearn_base_url(); ?>/bower_components/jquery/dist/jquery.min.js"></script>
<script src="<?php echo cenlearn_base_url(); ?>/bower_components/peerjs/peerjs.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/@mediapipe/camera_utils/camera_utils.js" crossorigin="anonymous"></script>
<script src="https://cdn.jsdelivr.net/npm/@mediapipe/face_mesh@0.4.1633559619/face_mesh.js" crossorigin="anonymous"></script>
<script src="<?php echo cenlearn_base_url(); ?>/plugins/doc_viewer/jszip.min.js"></script>
<script src="<?php echo cenlearn_base_url(); ?>/plugins/pdf.min.js"></script>
<script src="<?php echo cenlearn_base_url(); ?>/dist/js/cenlearn-dialog.js?v=2.6"></script>
<script>
/* ── Config ── */
var LIVE_HANDLER_ENDPOINT = '<?php echo cenlearn_base_url(); ?>/system/shared/live_handler.php';
if (typeof $ !== 'undefined' && $.ajaxPrefilter) {
  $.ajaxPrefilter(function(options, originalOptions, jqXHR) {
    if (options.url === 'live_handler.php' || (typeof options.url === 'string' && options.url.indexOf('live_handler.php') !== -1 && !options.url.startsWith('http') && !options.url.startsWith('/'))) {
      var query = options.url.indexOf('?') !== -1 ? options.url.substring(options.url.indexOf('?')) : '';
      options.url = LIVE_HANDLER_ENDPOINT + query;
    }
  });
}

function _createFallbackStream() {
  try {
    var canvas = document.createElement('canvas');
    canvas.width = 640;
    canvas.height = 480;
    var ctx = canvas.getContext('2d');
    if (ctx) {
      ctx.fillStyle = '#0f172a';
      ctx.fillRect(0, 0, 640, 480);
    }
    var stream = canvas.captureStream ? canvas.captureStream(5) : new MediaStream();
    try {
      var AC = window.AudioContext || window.webkitAudioContext;
      if (AC) {
        var ac = new AC();
        var osc = ac.createOscillator();
        var dst = ac.createMediaStreamDestination();
        var gain = ac.createGain();
        gain.gain.value = 0;
        osc.connect(gain);
        gain.connect(dst);
        osc.start();
        dst.stream.getAudioTracks().forEach(function(t) {
          t.enabled = false;
          stream.addTrack(t);
        });
      }
    } catch(e) {}
    return stream;
  } catch(e) {
    return new MediaStream();
  }
}

var IS_TEACHER = <?php echo $isTeacher ? 'true' : 'false'; ?>;
var CLASS_ID   = <?php echo $class_id; ?>;
var STU_AUTO_JOIN = <?php echo (!$isTeacher && !empty($stuJoinSession)) ? json_encode(['id' => (int)$stuJoinSession['id'], 'room' => (string)$stuJoinSession['room_id']]) : 'null'; ?>;
var TEACHER_AUTO_SESSION = <?php echo ($isTeacher && !empty($teacherAutoSession)) ? json_encode([
    'id'     => (int)$teacherAutoSession['id'],
    'room'   => (string)$teacherAutoSession['room_id'],
    'action' => $teacherAutoAction
]) : 'null'; ?>;
var CLASS_NAME = '<?php echo addslashes(htmlspecialchars($class['class_name'])); ?>';
var MY_NAME    = '<?php echo addslashes($userName); ?>';
var MY_CODE    = '<?php echo addslashes($user['user_code']); ?>';
var TEACHER_NAME = '<?php echo addslashes($teacherFullName); ?>';
var ENROLLED_STUDENTS = <?php echo json_encode($enrolledStudents); ?>;
var MY_PEER_ID = '';
var _joiningInProgress = false;
var _cameraPermissionState = 'prompt'; // 'granted' | 'denied' | 'unavailable' | 'off' | 'prompt'
var _peerSignalingReconnectTimer = null;
var _peerSignalingRetryCount = 0;
/* Webinar star: students connect only to the teacher (no student–student mesh).
   Scale check (manual, same LAN): join 5, then 15, then 30, then 50.
   Pass: at least 48 of 50 stay connected 15 minutes; joining student 41–50
   does not make the earlier students reopen student–student calls; teacher
   audio and screen stay usable; heartbeats still update live_peers.last_seen.
   Fail: cascade reconnects, widespread ICE failed, or PHP errors on get_peers. */
var LIVE_MODE = 'webinar';
var LIVE_MAX_PARTICIPANTS = 55;
var MAX_TEACHER_VIDEO_TILES = 8;
var _rosterCount = 0;
var _spotlightIds = {};

// ── Dynamic Multi-Network ICE config (STUN + Dynamic Authenticated TURN Relay) ──
var ICE_SERVERS = <?php echo $iceServersJson ?: '[]'; ?>;
if(!ICE_SERVERS || !ICE_SERVERS.length){
    ICE_SERVERS = [
        {urls: ['stun:stun.l.google.com:19302', 'stun:stun1.l.google.com:19302', 'stun:stun2.l.google.com:19302']},
        {urls: ['stun:stun.cloudflare.com:3478', 'stun:global.stun.twilio.com:3478']}
    ];
}
var PEER_CONFIG = {
    debug: 0,
    config: {
        iceServers: ICE_SERVERS,
        iceTransportPolicy: 'all',
        iceCandidatePoolSize: 2, // 2 pre-warmed candidate pairs avoids mobile socket exhaustion while ensuring instant cross-network connection
        bundlePolicy: 'max-bundle',
        rtcpMuxPolicy: 'require',
    }
};

// ── Adaptive quality helpers ─────────────────────────────────────────────────
// High quality, smooth & responsive video constraints with robust hardware/network compatibility
function _trackIsRealCamera(track){
  if(!track || track.kind !== 'video' || track.readyState === 'ended') return false;
  var settings = {};
  try { settings = track.getSettings ? (track.getSettings() || {}) : {}; } catch(e){}
  if(settings.deviceId) return true;
  var label = (track.label || '').toLowerCase();
  if(!label || label.indexOf('canvas') !== -1) return false;
  return label.length > 0;
}

/* If join fell back to a blank canvas, open the real camera before anyone is shown that blank tile. */
function _ensureRealCamera(stream){
  var tracks = (stream && stream.getVideoTracks) ? stream.getVideoTracks() : [];
  if(tracks.some(_trackIsRealCamera)){
    camOn = true;
    return Promise.resolve(stream);
  }
  if(!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia){
    camOn = false;
    return Promise.resolve(stream);
  }
  return navigator.mediaDevices.getUserMedia({ video: { facingMode: 'user' }, audio: false }).catch(function(){
    return navigator.mediaDevices.getUserMedia({ video: true, audio: false });
  }).then(function(camStream){
    var real = camStream.getVideoTracks()[0];
    if(!real){ camOn = false; return stream; }
    if(stream){
      stream.getVideoTracks().forEach(function(old){
        try { stream.removeTrack(old); } catch(e){}
        try { old.stop(); } catch(e){}
      });
      stream.addTrack(real);
      camOn = true;
      return stream;
    }
    camOn = true;
    return camStream;
  }).catch(function(){
    camOn = false;
    return stream;
  });
}

function _getInitialVideoConstraints(){
  var conn = navigator.connection || navigator.mozConnection || navigator.webkitConnection;
  var effectiveType = conn ? (conn.effectiveType || '4g') : '4g';
  var isMobile = /Mobi|Android|iPhone|iPad/i.test(navigator.userAgent);

  if(effectiveType === 'slow-2g' || effectiveType === '2g' || (typeof LIVE_MODE !== 'undefined' && LIVE_MODE === 'webinar')){
    return {
      width: { ideal: 480, max: 640 },
      height: { ideal: 360, max: 480 },
      frameRate: { ideal: 15, max: 15 },
      facingMode: 'user'
    };
  }
  if(isMobile || effectiveType === '3g'){
    return {
      width: { ideal: 640, max: 1280 },
      height: { ideal: 480, max: 720 },
      frameRate: { ideal: 24, max: 30 },
      facingMode: 'user'
    };
  }
  return {
    width: { ideal: 1280, max: 1280 },
    height: { ideal: 720, max: 720 },
    frameRate: { ideal: 30, max: 30 },
    facingMode: 'user'
  };
}

// Studio-grade, clear, clean, and soft voice microphone audio constraints
var AUDIO_CONSTRAINTS = {
  echoCancellation: true,
  noiseSuppression: true,
  autoGainControl: true,
  channelCount: 1, // Mono stream: eliminates phase cancellation for warm, natural voice
  sampleRate: { ideal: 48000 }, // 48kHz HD voice
  sampleSize: { ideal: 16 },
  googEchoCancellation: true,
  googNoiseSuppression: true,
  googHighpassFilter: false, // Disables harsh digital high-pass cutoff to keep voice warm, full-bodied, and soft
  googAutoGainControl: true,
  googAutoGainControl2: true, // Smooth modern gain compressor for balanced, non-distorted soft speech
  googTypingNoiseDetection: true,
  googAudioMirroring: false
};

// Current quality tier: 0=low, 1=medium, 2=high
var _qualityTier = 1;
var _adaptiveInterval = null;
var _presenterPollInterval = null;
var _serverPresenter = null;
var manualPinnedPeerId = null;

// Bitrate table per tier and peer count (engineered with safe decodable floors for cross-network connectivity)
var BITRATE_TABLE = {
  // [tier][peerCount bucket] => {video, audio}
  0: { few: 220000, some: 160000, many: 120000, classroom: 100000, largeClass: 70000 },
  1: { few: 380000, some: 260000, many: 180000, classroom: 140000, largeClass: 90000 },
  2: { few: 650000, some: 420000, many: 280000, classroom: 200000, largeClass: 120000 },
};

// Screen sharing bitrate table per tier and peer count (avoids upload bufferbloat during slide transitions)
var SCREEN_BITRATE_TABLE = {
  // Screen/video playback needs substantially more bitrate than slides.
  0: { few: 900000, some: 700000, many: 550000, classroom: 450000, largeClass: 350000 },
  1: { few: 3000000, some: 2200000, many: 1500000, classroom: 1000000, largeClass: 700000 },
  2: { few: 5000000, some: 3500000, many: 2200000, classroom: 1400000, largeClass: 900000 },
};

function _getPeerBucket(){
  var n = Math.max(Object.keys(peers).length, (typeof _rosterCount === 'number' ? _rosterCount : 0));
  if(n <= 2)  return 'few';
  if(n <= 6)  return 'some';
  if(n <= 14) return 'many';
  if(n <= 30) return 'classroom';
  return 'largeClass'; // 31–50+ webinar viewers
}
function _noteRosterSize(list){
  if(!Array.isArray(list)) return;
  _rosterCount = list.length;
}
function _webinarActive(){
  return (typeof LIVE_MODE !== 'undefined' && LIVE_MODE === 'webinar');
}
function _webinarIsTeacherTile(tileId, name){
  if(tileId === 'screen' || tileId === 'ppt' || tileId === 'local') return true;
  if(tileId && (tileId === teacherPeerId || tileId === currentRoomId)) return true;
  var n = (name || '');
  return /instructor|teacher/i.test(n);
}
function _webinarAllowStudentTile(tileId){
  if(_spotlightIds[tileId]) return true;
  var shown = 0;
  Object.keys(_spotlightIds).forEach(function(id){ if(_spotlightIds[id]) shown++; });
  if(shown < MAX_TEACHER_VIDEO_TILES){
    _spotlightIds[tileId] = true;
    return true;
  }
  return false;
}

// Per-peer link quality: each connection gets its own tier so one weak link never degrades the others
var _peerQualityTier  = {};
var _peerQualityVotes = {};
var _peerQualitySig   = (typeof WeakMap !== 'undefined') ? new WeakMap() : null;

function _tierFromLevel(level){
  if(typeof level === 'number' && isFinite(level)) return Math.max(0, Math.min(2, Math.round(level)));
  if(level === 'good') return 2;
  if(level === 'fair') return 1;
  return 0;
}

function _peerIdForPc(pc){
  for(var pid in peers){
    if(peers[pid] && peers[pid].peerConnection === pc) return pid;
  }
  return null;
}

function _effectivePeerTier(pc){
  var pid = _peerIdForPc(pc);
  var own = (pid && typeof _peerQualityTier[pid] === 'number') ? _peerQualityTier[pid] : _qualityTier;
  return Math.min(own, _qualityTier);
}

// Downgrade after 2 bad samples, upgrade one tier after 3 good samples (≈4s sampling)
function _votePeerTier(pid, level){
  var target = _tierFromLevel(level);
  var cur = (typeof _peerQualityTier[pid] === 'number') ? _peerQualityTier[pid] : 1;
  var v = _peerQualityVotes[pid] || (_peerQualityVotes[pid] = { down: 0, up: 0 });
  if(target < cur){
    v.down++; v.up = 0;
    if(v.down >= 2 || level === 'offline'){ cur = target; v.down = 0; }
  } else if(target > cur){
    v.up++; v.down = 0;
    if(v.up >= 3){ cur = cur + 1; v.up = 0; }
  } else {
    v.up = 0; v.down = 0;
  }
  _peerQualityTier[pid] = cur;
  return cur;
}

function _forgetPeerQuality(pid){
  delete _peerQualityTier[pid];
  delete _peerQualityVotes[pid];
  delete _peerCritical[pid];
  delete _peerCriticalVotes[pid];
}

/* Very weak link protection: enter after 2 critical samples, leave after 3 healthy ones.
   While critical, camera video to that peer drops to a minimal stream so voice stays clear. */
var _peerCritical      = {};
var _peerCriticalVotes = {};
function _votePeerCritical(pid, isCritical){
  var v = _peerCriticalVotes[pid] || (_peerCriticalVotes[pid] = { on: 0, off: 0 });
  if(isCritical){ v.on++; v.off = 0; if(v.on >= 2) _peerCritical[pid] = true; }
  else { v.off++; v.on = 0; if(v.off >= 3) _peerCritical[pid] = false; }
  return !!_peerCritical[pid];
}

/* Receive-side smoothing: bigger jitter buffer on unstable links (no choppy audio / stutter),
   minimal buffer on good links (lowest delay). Values in ms. */
var RECV_BUFFER_MS = {
  good: { audio: 40,  video: 50  },
  fair: { audio: 80,  video: 120 },
  poor: { audio: 150, video: 250 }
};

// Apply bitrate + resolution scaling to a SINGLE active peer connection (individual optimization)
async function _applyQualityToPeer(pc, tier, force){
  if(!pc || pc.iceConnectionState === 'failed' || pc.iceConnectionState === 'closed' || pc.connectionState === 'closed') return;
  tier = (tier === undefined || tier === null) ? _effectivePeerTier(pc) : _tierFromLevel(tier);
  var bucket  = _getPeerBucket();
  var vbr = BITRATE_TABLE[tier][bucket];
  var sbr = SCREEN_BITRATE_TABLE[tier][bucket];
  var abr = (bucket === 'classroom' || bucket === 'largeClass') ? 40000 : 64000; // 40kbps-64kbps HD Opus voice for crystal-clear speaking
  var isSharingActive = !!(screenOn || screenStream || (pptState && pptState.active));
  var scaleDown = (tier === 0 || bucket === 'classroom' || bucket === 'largeClass') ? 2 : 1; // scale down video in large rooms or poor connections
  var maxFps    = (bucket === 'largeClass') ? 15 : ((bucket === 'classroom') ? 15 : (tier === 0 ? 15 : (tier === 1 ? 24 : 30)));
  var screenFps = (bucket === 'largeClass') ? 15 : ((bucket === 'many' || bucket === 'classroom' || tier === 0) ? 15 : (tier === 1 ? 24 : 30));
  var critPid = _peerIdForPc(pc);
  var critical = !!(critPid && _peerCritical[critPid]);
  if(critical){
    vbr = Math.min(vbr, 70000);
    sbr = Math.min(sbr, 300000);
    scaleDown = 4;
    maxFps = 10;
    screenFps = 8;
  }

  var senders;
  try { senders = pc.getSenders(); } catch(e){ return; }
  if(_peerQualitySig){
    var sig = tier + '|' + bucket + '|' + (isSharingActive ? 1 : 0) + '|' + (critical ? 1 : 0) + '|' +
              senders.map(function(s){ return s.track ? s.track.id : '-'; }).join(',');
    if(!force && _peerQualitySig.get(pc) === sig) return;
    _peerQualitySig.set(pc, sig);
  }

  try {
    for(var j = 0; j < senders.length; j++){
      var sender = senders[j];
      if(!sender.track) continue;
      var params = sender.getParameters();
      if(!params.encodings || !params.encodings.length) params.encodings = [{}];
      var enc = params.encodings[0];
      if(sender.track.kind === 'video'){
        var isPptTrack = !!(pptCanvasStream && pptCanvasStream.getVideoTracks().includes(sender.track));
        var isScreen = isPptTrack || !!(screenStream && screenStream.getVideoTracks().includes(sender.track));
        if(isScreen){
          // Slides keep text sharp; live screen keeps motion smooth
          enc.maxBitrate            = sbr;
          enc.maxFramerate          = isPptTrack ? (critical ? 8 : 24) : screenFps;
          enc.scaleResolutionDownBy = 1;
          enc.degradationPreference = isPptTrack ? 'maintain-resolution' : 'balanced';
          try { enc.priority = 'high'; } catch(e) {}
          try { enc.networkPriority = 'high'; } catch(e) {}
          try { enc.scalabilityMode = 'L1T1'; } catch(e) {}
        } else {
          // Camera optimization: preserve facial resolution so faces remain clear and identifiable
          if(isSharingActive){
            enc.maxBitrate            = Math.min(vbr, 80000);
            enc.maxFramerate          = 15;
            enc.scaleResolutionDownBy = 2;
            enc.degradationPreference = 'balanced';
          } else {
            enc.maxBitrate            = vbr;
            enc.maxFramerate          = maxFps;
            enc.scaleResolutionDownBy = scaleDown;
            enc.degradationPreference = (tier === 0) ? 'maintain-framerate' : 'balanced';
          }
        }
      } else if(sender.track.kind === 'audio'){
        try {
          enc.priority = 'high';
          enc.networkPriority = 'high';
          enc.maxBitrate = Math.max(abr, (tier === 0 ? 40000 : 64000));
        } catch(e){}
      }
      try { await sender.setParameters(params); } catch(e){}
    }
  } catch(e){ console.warn('[applyQualityToPeer]', e); }
}

// Re-apply each peer's own tier to ALL active peer connections
async function _applyQualityToPeers(){
  var pcList = Object.values(peers).map(function(c){ return c && c.peerConnection; }).filter(Boolean);
  for(var i = 0; i < pcList.length; i++){
    await _applyQualityToPeer(pcList[i]);
  }
}

// Called whenever connectivity level changes — adjusts quality tier dynamically
function adaptQualityToSignal(level){
  var newTier;
  if(level === 'good')       newTier = 2;
  else if(level === 'fair')  newTier = 1;
  else                       newTier = 0; // poor or offline

  if(newTier === _qualityTier) return; // no change
  _qualityTier = newTier;
  console.log('[adaptive] quality tier ->', newTier, '(' + level + ')');
  _applyQualityToPeers();
}

// Start periodic adaptive quality check (runs every 20s while in call)
function _startAdaptiveQuality(){
  if(_adaptiveInterval) return;
  _adaptiveInterval = setInterval(function(){
    if(!inCall){ clearInterval(_adaptiveInterval); _adaptiveInterval = null; return; }
    // Re-apply per-peer tiers to handle any newly joined peers
    _applyQualityToPeers();
  }, 20000);
}
function _stopAdaptiveQuality(){
  if(_adaptiveInterval){ clearInterval(_adaptiveInterval); _adaptiveInterval = null; }
  _qualityTier = 1; // reset to medium for next call
  _peerQualityTier = {};
  _peerQualityVotes = {};
  _peerCritical = {};
  _peerCriticalVotes = {};
}

/* ── State ── */
var peer, myStream, screenStream, pptCanvasStream = null;
var peers = {}, dataChannels = {};
var _prevStats = {};
var _peerMediaStates = {}; // Authoritative peer media state cache: peerId -> { cam: boolean, mic: boolean, lastUpdate: number }
var micOn = true, camOn = true, screenOn = false;
var currentSessionId = null, currentRoomId = null, inCall = false;
var _leavingByUnload = false;
var teacherPeerId = null;
var currentPresenter = null; // { peerId, name, isTeacher, title }
var statusPollInterval = null, sessRefreshInterval = null;
var _peerCleanupInterval = null; // stored at module level so stopCall can clear it
var faceInterval = null;
var _isDiscoveringPeers = false;
var _seenReactionIds = {};
var _seenHandIds = {};
var _seenChatMsgIds = {};
var _sessionEndHandled = false;
var _reconnectTeacherTimer = null;
var _isReconnectingTeacher = false;

/* ── Modals ── */
function openModal(id)  { document.getElementById(id).classList.add('open'); }
function closeModal(id) { document.getElementById(id).classList.remove('open'); }
document.querySelectorAll('.lc-modal-overlay').forEach(function(el){
  el.addEventListener('click', function(e){ if(e.target === el) el.classList.remove('open'); });
});

/* ── Toast ── */
var _toastTimer = null;
function showToast(msg, color){
  var t = document.getElementById('lcToast');
  t.textContent = msg;
  t.className = 'show ' + (color || 'green');
  clearTimeout(_toastTimer);
  _toastTimer = setTimeout(function(){ t.className = ''; }, 3200);
}

/* ── Sidebar ── */
function openSidebar()  { document.getElementById('sidebar').classList.add('open'); document.getElementById('sidebarOverlay').classList.add('active'); }
function closeSidebar() { document.getElementById('sidebar').classList.remove('open'); document.getElementById('sidebarOverlay').classList.remove('active'); }

/* ── Attendance (topbar button during live call) ── */
function openAttendanceModal(){
  if(currentSessionId){
    viewAttendance(currentSessionId, 'Live Session');
  } else {
    // Find the most recent live session
    $.get('live_handler.php', {action:'session_status', class_id:CLASS_ID}, function(r){
      if(r.session_id) viewAttendance(r.session_id, r.title || 'Live Session');
      else showToast('No active session found.', 'red');
    }, 'json');
  }
}

/* ── Schedule ── */
function openScheduleModal(){
  var now = new Date();

  var yyyy = now.getFullYear();
  var mm = String(now.getMonth() + 1).padStart(2, '0');
  var dd = String(now.getDate()).padStart(2, '0');
  var hh = String(now.getHours()).padStart(2, '0');
  var min = String(now.getMinutes()).padStart(2, '0');

  var dayEl = document.getElementById('sessDateDay');
  var timeEl = document.getElementById('sessDateTime');
  if(dayEl) {
    dayEl.value = yyyy + '-' + mm + '-' + dd;
    dayEl.min = yyyy + '-' + mm + '-' + dd;
  }
  if(timeEl) {
    timeEl.value = hh + ':' + min;
  }

  $('#sessPresentThresh').val(70);
  $('#sessLateThresh').val(30);
  updateThreshPreview();

  document.getElementById('sessTerm').value = <?php echo json_encode($activeSyncTerm); ?>;
  document.getElementById('scheduleAlert').style.display = 'none';
  $('#btnSchedule').prop('disabled', false).html('<i class="fa fa-check"></i> Save Schedule');
  openModal('scheduleModal');
}

function updateThreshPreview(){
  var p = parseInt($('#sessPresentThresh').val()) || 70;
  var l = parseInt($('#sessLateThresh').val()) || 30;
  if(p > 100) p = 100;
  if(p < 1) p = 1;
  if(l >= p) l = Math.max(0, p - 1);
  if(l < 0) l = 0;

  $('#lblPresentThresh').text(p);
  $('#lblLateThresh').text(l);
  $('#lblLateMaxThresh').text(Math.max(0, p - 1));
  $('#lblAbsentThresh').text(l);
}

function scheduleSession(){
  var dayVal = $('#sessDateDay').val();
  var timeVal = $('#sessDateTime').val();
  var term = $('#sessTerm').val();
  var presentThresh = parseInt($('#sessPresentThresh').val()) || 70;
  var lateThresh = parseInt($('#sessLateThresh').val()) || 30;

  if(!dayVal || !timeVal){
    showSchedAlert('Please select both a date and a time.');
    return;
  }
  if(lateThresh >= presentThresh){
    showSchedAlert('Present threshold must be higher than the Late threshold.');
    return;
  }

  var combinedDate = dayVal + 'T' + timeVal;
  var d = new Date(combinedDate);
  var options = { month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit', hour12: true };
  var title = "Live Class: " + d.toLocaleString('en-US', options);

  $('#btnSchedule').prop('disabled', true).html('<i class="fa fa-spinner fa-spin"></i> Saving...');
  $.post('live_handler.php', {
    action: 'schedule',
    class_id: CLASS_ID,
    title: title,
    scheduled_at: combinedDate,
    term: term,
    present_threshold: presentThresh,
    late_threshold: lateThresh
  }, function(r){
    $('#btnSchedule').prop('disabled', false).html('<i class="fa fa-check"></i> Save Schedule');
    if(r && r.success){
      closeModal('scheduleModal');
      refreshSessList();
      showToast('Online class saved.', 'green');
    }
    else {
      showSchedAlert((r && r.msg) || 'Failed to schedule.');
    }
  }, 'json').fail(function(){
    $('#btnSchedule').prop('disabled', false).html('<i class="fa fa-check"></i> Save Schedule');
    showSchedAlert('Network error. Please try again.');
  });
}

function refreshSessList(){
  $.get('live_handler.php', {action:'sessions_list', class_id:CLASS_ID, _ts:Date.now()}, function(r){
    if(r && r.html){
      var wrap = document.getElementById('sessListWrap');
      if(wrap) wrap.innerHTML = r.html;
    }
  }, 'json');
}
function showSchedAlert(msg){
  var el = document.getElementById('scheduleAlert');
  el.style.cssText = 'display:flex;align-items:center;gap:8px;padding:9px 13px;border-radius:8px;font-size:12px;background:#fef2f2;color:#991b1b;border:1px solid #fecaca;';
  el.innerHTML = '<i class="fa fa-exclamation-circle"></i> ' + msg;
}

/* ── Session management ── */
function startSession(sessionId, roomId){
  var btn = (typeof event !== 'undefined' && event && event.target) ? event.target.closest('button') : null;
  if(btn) {
    btn.disabled = true;
    btn.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Starting...';
  }
  $.post('live_handler.php', {action:'start', session_id:sessionId}, function(r){
    if(r.success){
      var targetRoom = r.room_id || roomId || ('cenlearn_' + sessionId);
      // Automatically launch and join the live call immediately
      joinCall(sessionId, targetRoom);
    } else {
      if(btn) {
        btn.disabled = false;
        btn.innerHTML = '<i class="fa fa-play"></i> Start';
      }
      showToast(r.msg || 'Failed to start.', 'red');
    }
  }, 'json').fail(function(){
    if(btn) {
      btn.disabled = false;
      btn.innerHTML = '<i class="fa fa-play"></i> Start';
    }
    showToast('Network error starting session.', 'red');
  });
}
var _liveDialogCb = null;

function showLiveConfirm(opts) {
  var overlay = document.getElementById('customLiveDialogOverlay');
  var iconWrap = document.getElementById('liveDialogIconWrap');
  var icon = document.getElementById('liveDialogIcon');
  var title = document.getElementById('liveDialogTitle');
  var desc = document.getElementById('liveDialogDesc');
  var cancelBtn = document.getElementById('liveDialogCancelBtn');
  var confirmBtn = document.getElementById('liveDialogConfirmBtn');

  iconWrap.className = 'lc-dialog-icon ' + (opts.type || 'danger');
  icon.className = 'fa ' + (opts.icon || 'fa-trash');
  title.textContent = opts.title || 'Confirm Action';
  desc.innerHTML = opts.desc || '';

  cancelBtn.style.display = opts.hideCancel ? 'none' : 'inline-flex';
  cancelBtn.textContent = opts.cancelText || 'Cancel';
  
  confirmBtn.className = 'lc-dialog-btn ' + (opts.confirmClass || 'lc-dialog-btn-confirm-danger');
  confirmBtn.innerHTML = (opts.confirmIcon ? '<i class="fa ' + opts.confirmIcon + '"></i> ' : '') + '<span>' + (opts.confirmText || 'Yes, Delete') + '</span>';
  confirmBtn.disabled = false;

  _liveDialogCb = opts.onConfirm;

  confirmBtn.onclick = function() {
    if (typeof _liveDialogCb === 'function') {
      confirmBtn.disabled = true;
      confirmBtn.innerHTML = '<i class="fa fa-spinner fa-spin"></i> <span>Processing...</span>';
      _liveDialogCb(function close() {
        closeLiveDialog();
      });
    } else {
      closeLiveDialog();
    }
  };

  overlay.classList.add('open');
}

function closeLiveDialog() {
  var overlay = document.getElementById('customLiveDialogOverlay');
  if (overlay) overlay.classList.remove('open');
}

document.addEventListener('DOMContentLoaded', function() {
  var dlg = document.getElementById('customLiveDialogOverlay');
  if (dlg) {
    dlg.addEventListener('click', function(e) {
      if (e.target === this) {
        closeLiveDialog();
      }
    });
  }

  // Auto-resume active session on page reload (ONLY if the user was actively inside the call before reload)
  try {
    var savedSession = sessionStorage.getItem('cenlearn_active_live_' + CLASS_ID);
    if(savedSession){
      var parsed = JSON.parse(savedSession);
      var targetSessId = (parsed && parsed.sessionId) ? parseInt(parsed.sessionId, 10) : 0;
      var targetRoomId = (parsed && parsed.roomId) ? parsed.roomId : '';
      var savedRole    = (parsed && parsed.role) ? parsed.role : '';

      if(targetSessId > 0){
        $.ajax({
          url: 'live_handler.php',
          type: 'GET',
          data: {action: 'session_status', session_id: targetSessId, class_id: CLASS_ID, _ts: Date.now()},
          cache: false,
          dataType: 'json',
          success: function(r){
            if(r && r.status === 'live' && r.session_id && r.room_id){
              if(IS_TEACHER){
                sessionStorage.setItem('cenlearn_active_live_' + CLASS_ID, JSON.stringify({sessionId: r.session_id, roomId: r.room_id, role: 'TEACHER'}));
                joinCall(r.session_id, r.room_id);
              } else {
                sessionStorage.setItem('cenlearn_active_live_' + CLASS_ID, JSON.stringify({sessionId: r.session_id, roomId: r.room_id, role: 'STUDENT'}));
                joinAsStudent(r.session_id, r.room_id);
              }
            } else {
              sessionStorage.removeItem('cenlearn_active_live_' + CLASS_ID);
            }
          },
          error: function(){
            sessionStorage.removeItem('cenlearn_active_live_' + CLASS_ID);
          }
        });
      }
    }
  } catch(e){}
});

function endSession(sessionId){
  showLiveConfirm({
    type: 'warning',
    icon: 'fa-phone-slash',
    title: 'End Live Session?',
    desc: 'Are you sure you want to end this live session? <strong>All connected students will be disconnected immediately.</strong>',
    confirmText: 'Yes, End Session',
    confirmClass: 'lc-dialog-btn-confirm-danger',
    confirmIcon: 'fa-stop-circle',
    onConfirm: function(done) {
      if(inCall){
        Object.keys(dataChannels).forEach(function(pid){
          var dc = dataChannels[pid];
          if(dc && dc.readyState === 'open'){
            try { dc.send(JSON.stringify({type:'session_ended', sessionId:sessionId})); } catch(e){}
          }
        });
      }
      try { sessionStorage.removeItem('cenlearn_active_live_' + CLASS_ID); } catch(e){}
      try {
        var formData = new FormData();
        formData.append('action', 'end');
        formData.append('session_id', sessionId);
        if(navigator.sendBeacon){
          navigator.sendBeacon(LIVE_HANDLER_ENDPOINT, formData);
        }
      } catch(e){}
      done();
      if(inCall) stopCall();
      showToast('Ending online class...', 'blue');
      $.post('live_handler.php', {action:'end', session_id:sessionId}, function(r){
        refreshSessList();
        showToast('Online class ended.', 'green');
      }, 'json').fail(function() {
        refreshSessList();
      });
    }
  });
}

function deleteSession(sessionId, btn){
  showLiveConfirm({
    type: 'danger',
    icon: 'fa-trash',
    title: 'Delete Online Class Session?',
    desc: 'Are you sure you want to delete this online class session? <strong>This will automatically delete it from the database and cannot be undone.</strong>',
    confirmText: 'Yes, Delete',
    confirmClass: 'lc-dialog-btn-confirm-danger',
    confirmIcon: 'fa-trash',
    onConfirm: function(done) {
      $.post('live_handler.php', {action:'delete_session', session_id:sessionId}, function(r){
        done();
        if(r && r.success) {
          // Dynamic removal without full page reload
          var card = (btn && btn.closest) ? btn.closest('.sess-card') : (document.getElementById('sessCard_' + sessionId) || document.querySelector('[data-session-id="' + sessionId + '"]'));
          if(card) {
            $(card).slideUp(250, function() {
              $(this).remove();
              var wrap = document.getElementById('sessListWrap');
              if(wrap && wrap.querySelectorAll('.sess-card').length === 0) {
                wrap.innerHTML = '<div class="empty-state">'
                  + '<i class="fa fa-video-camera"></i>'
                  + (IS_TEACHER ? 'No online classes yet. Schedule your first online class.' : 'No online classes scheduled yet.')
                  + '</div>';
              }
            });
          } else {
            refreshSessList();
          }
          showToast('Online class session deleted successfully.', 'green');
        } else {
          showToast((r && r.msg) ? r.msg : 'Failed to delete session.', 'red');
        }
      }, 'json').fail(function() {
        done();
        showToast('Network error deleting session.', 'red');
      });
    }
  });
}

/* ── Attendance ── */
// BUG 9 FIX: helper to escape HTML and prevent XSS from student names/codes
function escHtml(str){
  return String(str).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#39;');
}
var _currentLiveAttData = { sessionId: 0, title: '', list: [] };

function exportLiveAttendance(){
  var list = _currentLiveAttData.list || [];
  if(!list || !list.length){
    alert('No attendance records available to export.');
    return;
  }
  var rawTitle = _currentLiveAttData.title || 'Live_Class_Attendance';
  var cleanTitle = rawTitle.replace(/[^\w\s\-]/gi, '').trim().replace(/\s+/g, '_');
  if(!cleanTitle) cleanTitle = 'Live_Class_Attendance';
  var filename = 'Attendance_' + cleanTitle + '.csv';

  var rows = [];
  rows.push(['#', 'Student Name', 'Student ID', 'Participation %', 'Status', 'Points', 'Joined At', 'Left At', 'Duration (Min)']);

  list.forEach(function(a, i){
    var pct = parseFloat(a.participation_percent !== undefined ? a.participation_percent : (a.score >= 1.5 ? 100 : (a.score >= 0.5 ? 50 : 0)));
    if(isNaN(pct)) pct = 0;
    pct = Math.max(0, Math.min(100, pct));

    var dur = a.duration_minutes ? a.duration_minutes : (a.duration_seconds ? Math.round(a.duration_seconds / 60) : 0);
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
      i + 1,
      name,
      a.student_code || '',
      pct.toFixed(1) + '%',
      status,
      score,
      joined,
      left,
      dur
    ]);
  });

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

function viewAttendance(sessionId, title){
  _currentLiveAttData = { sessionId: sessionId, title: title || '', list: [] };
  var btnExp = document.getElementById('btnExportLiveAtt');
  if(btnExp){ btnExp.disabled = true; btnExp.style.opacity = '0.5'; }
  document.getElementById('attModalTitle').innerHTML = '<i class="fa fa-list" style="color:<?php echo $accent;?>;margin-right:7px;"></i> ' + escHtml(title) + ' — Attendance';
  document.getElementById('attModalBody').innerHTML  = '<div style="text-align:center;padding:24px;color:#64748b;"><i class="fa fa-spinner fa-spin fa-2x"></i></div>';
  openModal('attendanceModal');
  $.get('live_handler.php', {action:'attendance', session_id:sessionId}, function(r){
    if(!r.success){ document.getElementById('attModalBody').innerHTML = '<p style="color:#ef4444;padding:16px;">' + escHtml(r.msg) + '</p>'; return; }
    _currentLiveAttData.list = r.attendance || [];
    if(!r.attendance.length){ document.getElementById('attModalBody').innerHTML = '<p style="color:#64748b;text-align:center;padding:24px;">No attendance recorded.</p>'; return; }
    if(btnExp){ btnExp.disabled = false; btnExp.style.opacity = '1'; }
    var html = '<div class="table-responsive"><table class="att-table"><thead><tr><th>#</th><th>Student</th><th>ID</th><th>Participation</th><th>Status &amp; Points</th></tr></thead><tbody>';
    r.attendance.forEach(function(a, i){
      // Participation percentage and status calculation
      var pctVal = parseFloat(a.participation_percent !== undefined ? a.participation_percent : (a.score >= 1.5 ? 100 : (a.score >= 0.5 ? 50 : 0)));
      var pctColor = (pctVal >= 70) ? '#10b981' : ((pctVal >= 30) ? '#f59e0b' : '#ef4444');
      var partBar = '<div style="display:flex;align-items:center;gap:8px;">'
        + '<span style="font-weight:700;color:' + pctColor + ';font-size:12px;min-width:44px;">' + pctVal.toFixed(1) + '%</span>'
        + '<div style="flex:1;max-width:80px;height:6px;background:rgba(255,255,255,.1);border-radius:3px;overflow:hidden;">'
        + '<div style="width:' + Math.min(100, Math.max(0, pctVal)) + '%;height:100%;background:' + pctColor + ';border-radius:3px;"></div>'
        + '</div></div>';

      var statusBadge = '';
      if(pctVal >= 70){
        statusBadge = '<span style="background:#dcfce7;color:#15803d;padding:3px 10px;border-radius:6px;font-size:11px;font-weight:700;display:inline-flex;align-items:center;gap:4px;"><i class="fa fa-check"></i> Present (2 pts)</span>';
      } else if(pctVal >= 30){
        statusBadge = '<span style="background:#fffbeb;color:#b45309;padding:3px 10px;border-radius:6px;font-size:11px;font-weight:700;display:inline-flex;align-items:center;gap:4px;"><i class="fa fa-clock-o"></i> Late (1 pt)</span>';
      } else {
        statusBadge = '<span style="background:#fee2e2;color:#b91c1c;padding:3px 10px;border-radius:6px;font-size:11px;font-weight:700;display:inline-flex;align-items:center;gap:4px;"><i class="fa fa-times"></i> Absent (0 pts)</span>';
      }

      html += '<tr><td style="color:#475569;">' + (i+1) + '</td>'
        + '<td style="font-weight:600;color:#f1f5f9;">' + escHtml(a.first_name) + ' ' + escHtml(a.last_name) + '</td>'
        + '<td><span style="background:rgba(23,146,187,.15);color:#1792bb;padding:2px 8px;border-radius:5px;font-size:11px;font-weight:700;">' + escHtml(a.student_code) + '</span></td>'
        + '<td>' + partBar + '</td>'
        + '<td>' + statusBadge + '</td>'
        + '</tr>';
    });
    html += '</tbody></table></div>';
    document.getElementById('attModalBody').innerHTML = html;
  }, 'json').fail(function(){
    document.getElementById('attModalBody').innerHTML = '<p style="color:#ef4444;padding:16px;">Could not load attendance. Please try again.</p>';
  });
}

/* ── Auto-refresh sessions list when NOT in call ── */
function startSessRefresh(){
  if(sessRefreshInterval) return;
  sessRefreshInterval = setInterval(function(){
    if(inCall) return;
    $.get('live_handler.php', {action:'sessions_list', class_id:CLASS_ID}, function(r){
      if(r && r.html) document.getElementById('sessListWrap').innerHTML = r.html;
    }, 'json');
  }, 10000);
}
startSessRefresh();
</script>
<script>
/* ── Call UI helpers ── */
function showCallUI(){
  inCall = true;
  _joiningInProgress = false;
  document.body.classList.add('in-call');
  clearInterval(sessRefreshInterval);
  sessRefreshInterval = null;
  document.getElementById('dashPanel').style.display   = 'none';
  document.getElementById('videoGrid').classList.add('in-call');
  document.getElementById('liveBadge').style.display   = 'flex';
  document.getElementById('partWrap').style.display    = 'flex';
  document.getElementById('lcControls').classList.add('show');
  if(!IS_TEACHER){
    var stuPill = document.getElementById('stuTrackingPill');
    if(stuPill) stuPill.style.display = 'inline-flex';
    if(typeof _updateStudentTrackingPill === 'function') _updateStudentTrackingPill();
  } else {
    if(typeof _initTeacherMonitorRoster === 'function') _initTeacherMonitorRoster();
  }
  if(!camOn){
    var bCam0 = document.getElementById('btnCam');
    var cIco0 = document.getElementById('camIcon');
    if(bCam0) bCam0.className = 'ctrl-btn';
    if(cIco0) cIco0.className = 'fa fa-ban';
  }
  addTile(myStream, MY_NAME + ' (You)', true, 'local');
  updateGrid();
  // Pre-prime audio pipeline using the user's Join/Start button click gesture
  _unblockAudioOnGesture();
  // Start active speaker detection & black-frame camera monitor
  if(typeof _initLocalAudioAnalysis === 'function') _initLocalAudioAnalysis(myStream);
  if(typeof _startSpeechDetector === 'function') _startSpeechDetector();
  if(typeof _startBlackFrameMonitor === 'function') _startBlackFrameMonitor();
}
function stopCall(){
  inCall = false;
  _joiningInProgress = false;
  if(_peerSignalingReconnectTimer){ clearTimeout(_peerSignalingReconnectTimer); _peerSignalingReconnectTimer = null; }
  if(typeof _monitorRenderTimer !== 'undefined' && _monitorRenderTimer){ clearTimeout(_monitorRenderTimer); _monitorRenderTimer = null; }
  if(typeof _trailingBroadcastTimer !== 'undefined' && _trailingBroadcastTimer){ clearTimeout(_trailingBroadcastTimer); _trailingBroadcastTimer = null; }

  // 0. Stop speech detector and black-frame monitor
  if(typeof _stopSpeechDetector === 'function') _stopSpeechDetector();
  if(typeof _blackFrameCheckInterval !== 'undefined' && _blackFrameCheckInterval){ clearInterval(_blackFrameCheckInterval); _blackFrameCheckInterval = null; }

  // 1. Stop all media streams cleanly
  if(myStream){ myStream.getTracks().forEach(function(t){ t.stop(); }); myStream = null; }
  if(screenStream){ screenStream.getTracks().forEach(function(t){ t.stop(); }); screenStream = null; }
  if(pptCanvasStream){ pptCanvasStream.getTracks().forEach(function(t){ t.stop(); }); pptCanvasStream = null; }
  if(typeof _pptTeardownStream === 'function') _pptTeardownStream();
  _peerQualityTier = {};
  _peerQualityVotes = {};
  _peerCritical = {};
  _peerCriticalVotes = {};

  // 2. Close and clean up all DataChannels & WebRTC peer calls
  Object.values(dataChannels).forEach(function(dc){ try{ dc.close(); }catch(e){} });
  dataChannels = {};
  Object.values(peers).forEach(function(call){ try{ call.close(); }catch(e){} });
  peers = {};
  _prevStats = {};
  _peerCallAttempts = {};
  _peerMediaStates = {};

  // 3. Destroy PeerJS instance
  if(peer){ try{ peer.destroy(); }catch(e){} peer = null; }

  // 4. Clear all intervals and timers
  if(statusPollInterval){ clearInterval(statusPollInterval); statusPollInterval = null; }
  if(_peerCleanupInterval){ clearInterval(_peerCleanupInterval); _peerCleanupInterval = null; }
  if(_peerHeartbeatInterval){ clearInterval(_peerHeartbeatInterval); _peerHeartbeatInterval = null; }
  if(_presenterPollInterval){ clearInterval(_presenterPollInterval); _presenterPollInterval = null; }
  if(_discoveryInterval){ clearInterval(_discoveryInterval); _discoveryInterval = null; }
  if(_awayBroadcastTimer){ clearTimeout(_awayBroadcastTimer); _awayBroadcastTimer = null; }
  if(_gridRafTimer){ cancelAnimationFrame(_gridRafTimer); _gridRafTimer = null; }
  if(_diagInterval){ clearInterval(_diagInterval); _diagInterval = null; }
  if(_reconnectTeacherTimer){ clearTimeout(_reconnectTeacherTimer); _reconnectTeacherTimer = null; }
  if(_teacherDiscoveryInterval){ clearInterval(_teacherDiscoveryInterval); _teacherDiscoveryInterval = null; }
  _isReconnectingTeacher = false;
  try { sessionStorage.removeItem('cenlearn_active_live_' + CLASS_ID); } catch(e){}

  // 5. Clean up Presentation / PowerPoint handlers & observers
  if(window._pptKeyHandler){
    document.removeEventListener('keydown', window._pptKeyHandler);
    window._pptKeyHandler = null;
  }
  if(window._pptResizeObs){
    try { window._pptResizeObs.disconnect(); } catch(e){}
    window._pptResizeObs = null;
  }
  if(window._pptResizeTimer){
    clearTimeout(window._pptResizeTimer);
    window._pptResizeTimer = null;
  }
  removeSharingBadge();
  currentPresenter = null;
  pptState.active = false;
  pptState.pdfDoc = null;

  // 6. Stop student detection & engagement engines and release AI/canvas resources
  if(!IS_TEACHER){
    try { stopFaceDetection(true); } catch(e){}
    try { stopActivityDetection(); } catch(e){}
    if(currentSessionId && typeof _leavingByUnload !== 'undefined' && _leavingByUnload){
      try {
        navigator.sendBeacon(LIVE_HANDLER_ENDPOINT, new URLSearchParams({action:'leave', session_id:currentSessionId}));
      } catch(e){}
    }
  }

  // Stop real-time connection monitor and hide indicator for all roles
  try { stopConnMonitor(); } catch(e){}
  var connInd = document.getElementById('connIndicator');
  if(connInd) connInd.style.display = 'none';

  // 7. Stop adaptive quality loop
  _stopAdaptiveQuality();

  // 8. Reset state variables
  currentSessionId = null;
  currentRoomId    = null;
  teacherPeerId    = null;
  manualPinnedPeerId = null;
  _serverPresenter = null;
  micOn = true; camOn = true; screenOn = false;
  _handRaised = false;
  _isFaceInferencing = false;
  _lastBroadcastState = { level: null, score: null, camOff: null, faceReason: null, tabVisible: null, winFocused: null };
  _lastBroadcastTime = 0;

  // Clean up remote audio elements
  var audContainer = document.getElementById('remoteAudioContainer');
  if(audContainer) audContainer.innerHTML = '';

  /* Reset grid */
  var grid = document.getElementById('videoGrid');
  grid.innerHTML = '<div id="connectingOverlay"><div class="conn-spinner"></div><p>Connecting to session...</p></div>';
  grid.classList.remove('in-call', 'screen-mode', 'p1', 'p2', 'p3', 'p4');

  /* Reset chat drawer */
  toggleChatDrawer(false);
  _chatUnreadCount = 0;
  updateChatUnreadBadge();
  hideChatToast();

  /* Restore to modern online class tab in class view */
  document.body.classList.remove('in-call');
  window.location.replace('class_view?id=' + CLASS_ID + '&tab=online');
  return;
  document.getElementById('liveBadge').style.display = 'none';
  document.getElementById('partWrap').style.display  = 'none';
  document.getElementById('lcControls').classList.remove('show');

  /* Reset control buttons */
  var mIco = document.getElementById('micIcon'); if(mIco) mIco.className = 'fa fa-microphone';
  var bMic = document.getElementById('btnMic'); if(bMic) bMic.className = 'ctrl-btn on';
  var cIco = document.getElementById('camIcon'); if(cIco) cIco.className = 'fa fa-video-camera';
  var bCam = document.getElementById('btnCam'); if(bCam) bCam.className = 'ctrl-btn on';
  var sIco = document.getElementById('screenIcon'); if(sIco) sIco.className = 'fa fa-desktop';
  var bScr = document.getElementById('btnScreen'); if(bScr) bScr.className = 'ctrl-btn';
  var bPpt = document.getElementById('btnPpt'); if(bPpt) bPpt.className = 'ctrl-btn';
  var bHand = document.getElementById('btnRaiseHand'); if(bHand) bHand.className = 'ctrl-btn';

  if(IS_TEACHER){
    _studentConn = {};
    _studentInteractions = {};
    var dotsEl = document.getElementById('cpDots');
    var panel  = document.getElementById('connPanel');
    var attPill = document.getElementById('attentionPill');
    var attBadge = document.getElementById('btnAttBadge');
    if(dotsEl) dotsEl.innerHTML = '';
    if(panel)  panel.style.display = 'none';
    if(attPill) attPill.style.display = 'none';
    if(attBadge) attBadge.style.display = 'none';
  }

  /* Restart session refresh */
  startSessRefresh();
}

/* ── Deduplicate tiles for same user ── */
function cleanupDuplicateTiles(peerId, studentCode, name){
  document.querySelectorAll('.video-tile').forEach(function(t){
    if(t.id === 'tile_local' || t.id === 'tile_screen') return;
    var match = false;
    if(peerId && t.id === 'tile_' + peerId) match = true;
    if(!match && studentCode && t.dataset.code && String(t.dataset.code).trim().toLowerCase() === String(studentCode).trim().toLowerCase()) match = true;
    if(!match && name){
      var lbl = t.querySelector('.tile-label');
      if(lbl){
        var txt = lbl.textContent.replace(/\(You\)/gi, '').replace(/Muted/gi, '').trim().toLowerCase();
        var searchName = String(name).replace(/\(You\)/gi, '').trim().toLowerCase();
        // Strict exact full-name matching only — never substring indexOf to protect students with similar names
        if(txt && searchName && txt === searchName && txt !== 'student' && txt !== 'teacher' && txt !== 'participant'){
          match = true;
        }
      }
    }
    if(match){
      var oldPeerId = t.id.replace('tile_', '');
      if(oldPeerId && oldPeerId !== peerId){
        if(peers[oldPeerId]){
          try { peers[oldPeerId]._superseded = true; peers[oldPeerId].close(); } catch(e){}
          delete peers[oldPeerId];
        }
        _removeRemoteAudio(oldPeerId);
        delete dataChannels[oldPeerId];
        // Clean up tracking maps so student name doesn't appear redundantly in engagement/connectivity
        if(typeof _studentInteractions !== 'undefined' && _studentInteractions[oldPeerId]){
          delete _studentInteractions[oldPeerId];
        }
        if(typeof removeFromConnPanel === 'function'){
          removeFromConnPanel(oldPeerId);
        }
      }
      t.remove();
    }
  });
}

/* ── Low-latency receiver tuning with adaptive jitter buffering for variable networks ── */
function tuneLowLatencyReceiver(pc){
  if(!pc || !pc.getReceivers) return;
  var buf = (typeof RECV_BUFFER_MS !== 'undefined' && RECV_BUFFER_MS[pc._lcRecvLevel]) ? RECV_BUFFER_MS[pc._lcRecvLevel] : { audio: 40, video: 50 };
  try {
    pc.getReceivers().forEach(function(receiver){
      if(!receiver || !receiver.track) return;
      /* Adaptive jitter buffer target per link: low delay on good links, smoother playback on unstable links */
      var ms = (receiver.track.kind === 'audio') ? buf.audio : buf.video;
      if('jitterBufferTarget' in receiver){
        try { receiver.jitterBufferTarget = ms; } catch(e) {}
      } else if('playoutDelayHint' in receiver){
        try { receiver.playoutDelayHint = ms / 1000; } catch(e) {}
      }
    });
  } catch(e) {}
}

/* Re-run receiver tuning after connection state changes because receivers can appear later. */
function watchLowLatencyReceiver(pc){
  if(!pc) return;
  tuneLowLatencyReceiver(pc);
  if(pc._hasLowLatencyWatcher) return;
  pc._hasLowLatencyWatcher = true;
  try {
    pc.addEventListener('track', function(){ setTimeout(function(){ tuneLowLatencyReceiver(pc); }, 0); });
    pc.addEventListener('connectionstatechange', function(){ tuneLowLatencyReceiver(pc); });
  } catch(e) {}
}


/* ── Remote Audio Playback Helpers (Decoupled from Video Tiles) ── */
function _attachRemoteAudio(stream, peerId){
  if(!stream || !peerId || peerId === 'local' || peerId === 'screen') return;
  var currentLocalId = (typeof MY_PEER_ID !== 'undefined' && MY_PEER_ID) ? MY_PEER_ID : (peer ? peer.id : '');
  if(peerId === currentLocalId) return;

  var container = document.getElementById('remoteAudioContainer');
  if(!container){
    container = document.createElement('div');
    container.id = 'remoteAudioContainer';
    container.style.display = 'none';
    document.body.appendChild(container);
  }
  var audio = document.getElementById('audio_' + peerId);
  if(!audio){
    audio = document.createElement('audio');
    audio.id = 'audio_' + peerId;
    audio.className = 'remote-audio';
    audio.autoplay = true;
    audio.setAttribute('playsinline', '');
    audio.playsInline = true;
    audio.preload = 'auto';
    audio.volume = 1.0;
    container.appendChild(audio);
  }
  audio.srcObject = stream;
  audio.muted = false;
  var p = audio.play();
  if(p !== undefined){
    p.catch(function(e){
      // Autoplay queued silently; unblocks on user gesture
      console.warn('[remote audio queued for ' + peerId + ']', e);
    });
  }
  // Initialize speech detection for remote stream
  if(typeof _initRemoteAudioAnalysis === 'function') _initRemoteAudioAnalysis(stream, peerId);
}
function _removeRemoteAudio(peerId){
  if(!peerId) return;
  var audio = document.getElementById('audio_' + peerId);
  if(audio){
    try { audio.pause(); } catch(e){}
    audio.srcObject = null;
    audio.remove();
  }
  if(typeof _remoteAnalysers !== 'undefined' && _remoteAnalysers[peerId]){
    try { _remoteAnalysers[peerId].src.disconnect(); } catch(e){}
    delete _remoteAnalysers[peerId];
  }
}

/* ── Automatic Black Frame & Inactive Camera Monitor ── */
var _blackCanvas = null;
var _blackCtx = null;
var _blackFrameCheckInterval = null;
var _consecutiveBlackChecks = {};
var _consecutiveLiveChecks = {};

function _isFrameBlack(vid){
  if(!vid || vid.videoWidth === 0 || vid.videoHeight === 0 || vid.paused || vid.ended) return true;
  try {
    if(!_blackCanvas){
      _blackCanvas = document.createElement('canvas');
      _blackCanvas.width = 16;
      _blackCanvas.height = 16;
      _blackCtx = _blackCanvas.getContext('2d', { willReadFrequently: true });
    }
    _blackCtx.drawImage(vid, 0, 0, 16, 16);
    var d = _blackCtx.getImageData(0, 0, 16, 16).data;
    var totalLuma = 0;
    for(var i = 0; i < d.length; i += 4){
      totalLuma += (d[i] + d[i+1] + d[i+2]);
    }
    // Average pixel brightness across 256 pixels < 2.5
    return (totalLuma / (16 * 16 * 3)) < 2.5;
  } catch(e){
    return false;
  }
}

function _startBlackFrameMonitor(){
  if(_blackFrameCheckInterval) clearInterval(_blackFrameCheckInterval);
  _blackFrameCheckInterval = setInterval(function(){
    if(!inCall) return;
    var tiles = document.querySelectorAll('.video-tile:not(.screen-tile)');
    tiles.forEach(function(tile){
      var tileId = tile.id.replace('tile_', '');
      var isLocalTile = (tileId === 'local');
      var explicitOff = isLocalTile ? !camOn : (_peerMediaStates[tileId] && _peerMediaStates[tileId].cam === false);
      var explicitOn = isLocalTile ? camOn : (_peerMediaStates[tileId] && _peerMediaStates[tileId].cam === true);

      // Dark frames and brief track mute are normal. Only an explicit camera-off hides the video.
      if(explicitOff){
        if(!tile.classList.contains('cam-off-state')) setPeerCamState(tileId, false);
        return;
      }
      if(explicitOn && tile.classList.contains('cam-off-state')){
        setPeerCamState(tileId, true);
      }
    });
  }, 1000);
}

/* ── Google Meet Style Active Speaker Detection Engine ── */
var _speakingAudioCtx = null;
var _localAnalyser = null;
var _localAudioSrc = null;
var _remoteAnalysers = {};
var _speakingCheckTimer = null;
var _isLocalSpeaking = false;
var _silenceStartTime = 0;

function _getSpeakingAudioCtx(){
  if(!_speakingAudioCtx || _speakingAudioCtx.state === 'closed'){
    _speakingAudioCtx = new (window.AudioContext || window.webkitAudioContext)();
  }
  if(_speakingAudioCtx && _speakingAudioCtx.state === 'suspended'){
    _speakingAudioCtx.resume().catch(function(){});
  }
  return _speakingAudioCtx;
}

function setPeerSpeakingState(tileId, isSpeaking){
  var tile = document.getElementById('tile_' + tileId);
  if(!tile) return;
  var micBadge = document.getElementById('micoff_' + tileId);
  var isMuted = micBadge && micBadge.classList.contains('show');
  if(tileId === 'local' && !micOn) isMuted = true;

  if(isSpeaking && !isMuted){
    tile.classList.add('speaking');
  } else {
    tile.classList.remove('speaking');
  }
}

function _initLocalAudioAnalysis(stream){
  if(!stream) return;
  var aTracks = stream.getAudioTracks();
  if(aTracks.length === 0) return;
  try {
    var ctx = _getSpeakingAudioCtx();
    if(!ctx) return;
    if(_localAudioSrc){
      try { _localAudioSrc.disconnect(); } catch(e){}
    }
    _localAudioSrc = ctx.createMediaStreamSource(stream);
    _localAnalyser = ctx.createAnalyser();
    _localAnalyser.fftSize = 256;
    _localAnalyser.smoothingTimeConstant = 0.2;
    _localAudioSrc.connect(_localAnalyser);
  } catch(e){
    console.warn('[speechDetector local init]', e);
  }
}

function _initRemoteAudioAnalysis(stream, peerId){
  if(!stream || !peerId || peerId === 'local' || peerId === 'screen') return;
  var aTracks = (typeof stream.getAudioTracks === 'function') ? stream.getAudioTracks() : [];
  if(aTracks.length === 0) return;
  try {
    var ctx = _getSpeakingAudioCtx();
    if(!ctx) return;
    if(_remoteAnalysers[peerId]){
      try { _remoteAnalysers[peerId].src.disconnect(); } catch(e){}
    }
    var src = ctx.createMediaStreamSource(stream);
    var analyser = ctx.createAnalyser();
    analyser.fftSize = 256;
    analyser.smoothingTimeConstant = 0.2;
    src.connect(analyser);
    _remoteAnalysers[peerId] = { src: src, analyser: analyser, silenceStart: 0, isSpeaking: false };
  } catch(e){
    console.warn('[speechDetector remote init]', e);
  }
}

function _broadcastSpeakingState(isSpeaking){
  Object.values(dataChannels).forEach(function(dc){
    if(dc && dc.readyState === 'open'){
      try {
        dc.send(JSON.stringify({
          type: 'speaking',
          speaking: isSpeaking,
          name: MY_NAME
        }));
      } catch(e){}
    }
  });
}

function _startSpeechDetector(){
  if(_speakingCheckTimer) clearInterval(_speakingCheckTimer);
  var buf = new Uint8Array(128);
  var SPEAK_THRESHOLD = 18; // Voice detection threshold
  var HYSTERESIS_MS = 350;  // 350ms speech hold to avoid rapid flickering between syllables

  _speakingCheckTimer = setInterval(function(){
    if(!inCall) return;
    var now = Date.now();

    // 1. Analyze local microphone
    if(_localAnalyser && micOn && myStream && myStream.getAudioTracks().some(function(t){ return t.enabled; })){
      _localAnalyser.getByteFrequencyData(buf);
      var sum = 0;
      for(var i = 0; i < buf.length; i++) sum += buf[i];
      var avgVolume = sum / buf.length;

      if(avgVolume > SPEAK_THRESHOLD){
        _silenceStartTime = 0;
        if(!_isLocalSpeaking){
          _isLocalSpeaking = true;
          setPeerSpeakingState('local', true);
          _broadcastSpeakingState(true);
        }
      } else {
        if(_isLocalSpeaking){
          if(!_silenceStartTime) _silenceStartTime = now;
          if(now - _silenceStartTime > HYSTERESIS_MS){
            _isLocalSpeaking = false;
            _silenceStartTime = 0;
            setPeerSpeakingState('local', false);
            _broadcastSpeakingState(false);
          }
        }
      }
    } else {
      if(_isLocalSpeaking){
        _isLocalSpeaking = false;
        _silenceStartTime = 0;
        setPeerSpeakingState('local', false);
        _broadcastSpeakingState(false);
      }
    }

    // 2. Analyze remote peers via direct AudioContext stream inspection
    Object.keys(_remoteAnalysers).forEach(function(pid){
      var rData = _remoteAnalysers[pid];
      if(!rData || !rData.analyser) return;

      var micBadge = document.getElementById('micoff_' + pid);
      var isMuted = (micBadge && micBadge.classList.contains('show')) || (_peerMediaStates[pid] && _peerMediaStates[pid].mic === false);
      if(isMuted){
        if(rData.isSpeaking){
          rData.isSpeaking = false;
          setPeerSpeakingState(pid, false);
        }
        return;
      }

      rData.analyser.getByteFrequencyData(buf);
      var sum = 0;
      for(var i = 0; i < buf.length; i++) sum += buf[i];
      var rVolume = sum / buf.length;

      if(rVolume > SPEAK_THRESHOLD){
        rData.silenceStart = 0;
        if(!rData.isSpeaking){
          rData.isSpeaking = true;
          setPeerSpeakingState(pid, true);
        }
      } else {
        if(rData.isSpeaking){
          if(!rData.silenceStart) rData.silenceStart = now;
          if(now - rData.silenceStart > HYSTERESIS_MS){
            rData.isSpeaking = false;
            rData.silenceStart = 0;
            setPeerSpeakingState(pid, false);
          }
        }
      }
    });
  }, 100);
}

function _stopSpeechDetector(){
  if(_speakingCheckTimer){ clearInterval(_speakingCheckTimer); _speakingCheckTimer = null; }
  _isLocalSpeaking = false;
  setPeerSpeakingState('local', false);
  if(_localAudioSrc){
    try { _localAudioSrc.disconnect(); } catch(e){}
    _localAudioSrc = null;
  }
  _localAnalyser = null;
  Object.keys(_remoteAnalysers || {}).forEach(function(pid){
    try { _remoteAnalysers[pid].src.disconnect(); } catch(e){}
  });
  _remoteAnalysers = {};
}

/* ── Robust Camera State Toggle for Video Tiles ── */
function setPeerCamState(tileId, isOn){
  var tile = document.getElementById('tile_' + tileId);
  if(!tile) return;
  var isScreen = tile.classList.contains('screen-tile') ||
                 tile.classList.contains('presenter-tile') ||
                 tile.id === 'tile_ppt' ||
                 tile.id === 'tile_screen' ||
                 (tile.parentElement && tile.parentElement.id === 'screenStageWrap') ||
                 (typeof currentPresenter !== 'undefined' && currentPresenter && currentPresenter.peerId === tileId);
  var vid = tile.querySelector('video');
  var av  = document.getElementById('avatar_' + tileId);

  if(isScreen){
    // Presentation & screen tiles must ALWAYS show video stream, never hide
    tile.classList.remove('cam-off-state');
    if(av) av.style.display = 'none';
    if(vid){
      vid.style.display = 'block';
      vid.style.visibility = 'visible';
      vid.style.opacity = '1';
      vid.style.pointerEvents = 'auto';
      if(vid.srcObject && vid.paused){
        vid.play().catch(function(){});
      }
    }
    return;
  }

  tile.classList.toggle('cam-off-state', !isOn);
  if(isOn){
    if(av) av.style.display = 'none';
    if(vid){
      vid.style.display = 'block';
      vid.style.visibility = 'visible';
      vid.style.opacity = '1';
      vid.style.pointerEvents = 'auto';
      if(vid.srcObject && vid.paused){
        vid.play().catch(function(){});
      }
    }
  } else {
    // When camera is off, hide video completely to prevent GPU compositor black overlays
    if(vid){
      vid.style.display = 'none';
      vid.style.visibility = 'hidden';
      vid.style.opacity = '0';
      vid.style.pointerEvents = 'none';
    }
    if(av){
      av.style.display = 'flex';
      var camBadge = av.querySelector('.av-camoff');
      if(camBadge) camBadge.style.display = 'block';
    }
  }
}

/* ── Tile Loading & Signal Vision Synchronizer ── */
function setTileLoadingState(tileId, show, mainText, subText){
  var el = document.getElementById('recon_' + tileId);
  if(!el) return;
  if(show){
    if(mainText !== undefined){
      var m = el.querySelector('.recon-main-text');
      if(m) m.innerHTML = escHtml(mainText) + '<span class="cl-tile-dots"></span>';
    }
    if(subText !== undefined){
      var s = el.querySelector('.recon-sub-text');
      if(s) s.textContent = subText;
    }
    el.classList.add('show');
  } else {
    el.classList.remove('show');
  }
}

/* ── Add video tile with robust auto-fit, face centering, and stream recovery ── */
function addTile(stream, name, isLocal, tileId, studentCode){
  // Self-tile guard: never add remote tile for local user
  var currentLocalId = (typeof MY_PEER_ID !== 'undefined' && MY_PEER_ID) ? MY_PEER_ID : (peer ? peer.id : '');
  if(!isLocal && (tileId === currentLocalId || tileId === 'local')) return;

  /* Webinar: students only decode the teacher (and screen/PPT). Teacher decodes at most MAX_TEACHER_VIDEO_TILES student cameras. */
  if(_webinarActive() && !isLocal){
    if(!IS_TEACHER){
      if(!_webinarIsTeacherTile(tileId, name)) return;
    } else if(!_webinarAllowStudentTile(tileId)){
      return;
    }
  }

  var existing = document.getElementById('tile_' + tileId);
  if(existing) existing.remove();

  // Clean up duplicate/stale tiles of the same student (rejoined/reconnected)
  if(!isLocal){
    cleanupDuplicateTiles(tileId, studentCode, name);
  }

  var grid = document.getElementById('videoGrid');
  var tile = document.createElement('div');
  tile.className = 'video-tile tile-entering' + (isLocal ? ' local-tile' : '');
  tile.id = 'tile_' + tileId;
  if(studentCode) tile.dataset.code = studentCode;

  /* Video element */
  var video = document.createElement('video');
  video.setAttribute('autoplay', '');
  video.setAttribute('playsinline', '');
  video.setAttribute('webkit-playsinline', '');
  video.style.backfaceVisibility = 'hidden';
  video.style.willChange = 'transform';
  if(isLocal){ video.setAttribute('muted', ''); video.muted = true; }
  tile.appendChild(video);

  /* Avatar (shown when camera is off or stream is initializing) */
  var avatar = document.createElement('div');
  avatar.className = 'tile-avatar';
  avatar.id = 'avatar_' + tileId;
  var knownMedia = _peerMediaStates[tileId];
  var isCamExplicitlyOff = false;
  if(isLocal){
    isCamExplicitlyOff = !camOn;
  } else if(knownMedia && typeof knownMedia.cam !== 'undefined'){
    isCamExplicitlyOff = !knownMedia.cam;
  }
  var shouldStartCamOff = !stream || isCamExplicitlyOff;
  avatar.style.display = shouldStartCamOff ? 'flex' : 'none';
  if(shouldStartCamOff){
    tile.classList.add('cam-off-state');
  }
  var cleanName = (name || 'Student').replace(/\s*\([^)]*\)/g, '').trim();
  var nameParts = cleanName.split(/\s+/).filter(Boolean);
  var init = '';
  if(nameParts.length >= 2){
    init = (nameParts[0][0] || '') + (nameParts[nameParts.length - 1][0] || '');
  } else if(nameParts.length === 1){
    init = nameParts[0].substring(0, 2);
  } else {
    init = 'ST';
  }
  init = init.toUpperCase();
  avatar.innerHTML = '<div class="av-ring">' + init + '</div><div class="av-name">' + escHtml(name || 'Student') + '</div><div class="av-camoff">Camera off</div>';
  tile.appendChild(avatar);

  /* Reconnecting / Loading overlay (CenLearn Branded Vision) */
  var reconOverlay = document.createElement('div');
  reconOverlay.className = 'tile-reconnecting';
  reconOverlay.id = 'recon_' + tileId;
  reconOverlay.innerHTML = '<div class="cl-tile-loader-brand"><span class="brand-cen">Cen</span><span class="brand-learn">Learn</span></div>' +
    '<div class="cl-tile-loader-spinner-wrap">' +
      '<div class="cl-tile-loader-ring"></div>' +
      '<img src="<?php echo cenlearn_base_url(); ?>/dist/img/bcc_logo.jpg" alt="BCC" class="cl-tile-logo cl-tile-loader-logo">' +
    '</div>' +
    '<div class="cl-tile-loader-text">' +
      '<span class="recon-main-text">Loading<span class="cl-tile-dots"></span></span>' +
      '<span class="cl-tile-loader-sub recon-sub-text">Signal Unstable</span>' +
    '</div>';
  tile.appendChild(reconOverlay);

  /* Network buffer & signal stall monitor for remote participant vision */
  if(!isLocal){
    var bufferTimer = null;
    video.addEventListener('waiting', function(){
      if(tile.classList.contains('cam-off-state')) return;
      if(bufferTimer) clearTimeout(bufferTimer);
      bufferTimer = setTimeout(function(){
        if(tile.classList.contains('cam-off-state')) return;
        setTileLoadingState(tileId, true, 'Loading', 'Signal Unstable');
      }, 450);
    });
    var clearTileBuffer = function(){
      if(bufferTimer){ clearTimeout(bufferTimer); bufferTimer = null; }
      var curIce = (peers[tileId] && peers[tileId].peerConnection) ? peers[tileId].peerConnection.iceConnectionState : 'connected';
      if(curIce !== 'disconnected' && curIce !== 'failed'){
        setTileLoadingState(tileId, false);
      }
    };
    video.addEventListener('playing', clearTileBuffer);
    video.addEventListener('canplay', clearTileBuffer);
  }

  /* Detect portrait/vertical camera streams and apply contain to prevent face clipping */
  var checkOrientation = function(){
    var isPresentation = tile.classList.contains('screen-tile');
    if(isPresentation){
      video.classList.remove('portrait');
      avatar.style.display = 'none';
      video.style.display  = 'block';
      video.style.visibility = 'visible';
      video.style.opacity  = '1';
      tile.classList.remove('cam-off-state');
      return;
    }
    if(video.videoWidth > 0 && video.videoHeight > video.videoWidth){
      video.classList.add('portrait');
    } else {
      video.classList.remove('portrait');
    }
    // If cam is explicitly turned off or local cam is off, DO NOT touch avatar or force video display
    if(tile.classList.contains('cam-off-state') || (isLocal && !camOn) || (!isLocal && _peerMediaStates[tileId] && _peerMediaStates[tileId].cam === false)) return;

    // A dark or not-yet-started frame is not a turned-off camera. Keep the video visible.
    if(video.videoWidth > 0 && video.videoHeight > 0){
      avatar.style.display = 'none';
      video.style.display  = 'block';
      video.style.visibility = 'visible';
      video.style.opacity  = '1';
      tile.classList.remove('cam-off-state');
    }
  };

  video.addEventListener('loadedmetadata', checkOrientation);
  video.addEventListener('loadeddata', checkOrientation);
  video.addEventListener('canplay', function(){
    checkOrientation();
    try { video.play().catch(function(){}); } catch(e){}
  });
  video.addEventListener('playing', checkOrientation);
  video.addEventListener('timeupdate', checkOrientation);
  video.addEventListener('resize', checkOrientation);

  /* Name label with speaking wave indicator */
  var label = document.createElement('div');
  label.className = 'tile-label';
  label.innerHTML = '<span class="role-dot"></span><span class="tile-user-name">' + escHtml(name || 'Student') + '</span><span class="tile-speaking-wave"><span></span><span></span><span></span></span>';
  tile.appendChild(label);

  /* Mic-off badge */
  var micBadge = document.createElement('div');
  micBadge.className = 'tile-mic-off';
  micBadge.id = 'micoff_' + tileId;
  micBadge.innerHTML = '<i class="fa fa-microphone-slash"></i> <span class="mic-lbl-text">Muted</span>';
  if(isLocal){
    if(!micOn) micBadge.classList.add('show');
  } else if(knownMedia && knownMedia.mic === false){
    micBadge.classList.add('show');
  }
  tile.appendChild(micBadge);

  /* Away badge */
  var awayBadge = document.createElement('div');
  awayBadge.className = 'tile-away';
  awayBadge.id = 'away_' + tileId;
  tile.appendChild(awayBadge);

  /* Connectivity badge (all remote tiles: teacher, department head, and students) */
  if(!isLocal){
    var connBadge = document.createElement('div');
    connBadge.className = 'tile-conn-badge';
    connBadge.id = 'conn_' + tileId;
    tile.appendChild(connBadge);
  }

  /* Append tile to grid BEFORE setting srcObject */
  grid.appendChild(tile);

  /* Set srcObject and initiate playback */
  if(stream){
    video.srcObject = stream;
    video.playsInline = true;
    video.autoplay = true;
    video.muted = true; // Prevents browser autoplay policy rejection; remote audio is handled via _attachRemoteAudio

    var playPromise = video.play();
    if(playPromise !== undefined){
      playPromise.catch(function(e){
        // Autoplay queue listener on user touch/click
        var unblockPlay = function(){
          video.play().then(function(){
            window.removeEventListener('click', unblockPlay);
            window.removeEventListener('touchstart', unblockPlay);
          }).catch(function(){});
        };
        window.addEventListener('click', unblockPlay, {once: true, passive: true});
        window.addEventListener('touchstart', unblockPlay, {once: true, passive: true});
      });
    }

    // Attach track event listeners to handle dynamic camera unmute/unpause
    function _bindTracks(st){
      if(!st) return;
      var vTracks = st.getVideoTracks();
      vTracks.forEach(function(vt){
        if(vt._lcBoundTile === tileId) return;
        vt._lcBoundTile = tileId;
        var muteTimer = null;
        vt.addEventListener('mute', function(){
          if(muteTimer){ clearTimeout(muteTimer); muteTimer = null; }
          // Startup and network stalls fire mute while the camera is still on.
        });
        vt.addEventListener('unmute', function(){
          if(muteTimer){ clearTimeout(muteTimer); muteTimer = null; }
          // Prevent local unmute events or initial track buffering from overriding user's Cam Off setting
          if(isLocal && !camOn) return;
          // A disabled remote camera still sends sparse black frames that toggle mute/unmute;
          // only an explicit "cam on" may reveal the video here (otherwise the frame monitor decides)
          if(!isLocal && !(_peerMediaStates[tileId] && _peerMediaStates[tileId].cam === true)) return;
          setPeerCamState(tileId, true);
          video.play().catch(function(){});
          checkOrientation();
        });
        if(vt.enabled === false && ((isLocal && !camOn) || (!isLocal && _peerMediaStates[tileId] && _peerMediaStates[tileId].cam === false))){
          setPeerCamState(tileId, false);
        }
      });
    }
    _bindTracks(stream);

    stream.addEventListener('addtrack', function(e){
      if(e.track.kind === 'video'){
        video.srcObject = stream;
        video.play().catch(function(){});
        _bindTracks(stream);
        checkOrientation();
      }
    });

    // Remote audio is handled by a dedicated <audio> element
    if(!isLocal){
      _attachRemoteAudio(stream, tileId);
    }
  }

  // Keep the camera on unless this person explicitly turned it off
  if(isLocal){
    setPeerCamState('local', camOn);
  } else {
    var remoteCamOn = (knownMedia && typeof knownMedia.cam !== 'undefined') ? knownMedia.cam : true;
    setPeerCamState(tileId, remoteCamOn);
  }

  updateGrid();
  
  // Remove entering class in the next frames to trigger smooth CSS animation
  requestAnimationFrame(function(){
    requestAnimationFrame(function(){
      tile.classList.remove('tile-entering');
    });
  });
}

/* ── Remove tile (on disconnect or leave) ── */
function removeTile(peerId, studentCode, name){
  if(peerId){
    delete peers[peerId];
    delete dataChannels[peerId];
    delete _peerMediaStates[peerId];
    delete _prevStats[peerId];
    _forgetPeerQuality(peerId);
    _removeRemoteAudio(peerId);
  }
  if(IS_TEACHER && peerId) {
    removeFromConnPanel(peerId);
    delete _studentInteractions[peerId];
    if(typeof updateTeacherAttentionSummary === 'function') updateTeacherAttentionSummary();
    if(document.getElementById('interactionsModal') && document.getElementById('interactionsModal').classList.contains('open')){
      if(typeof renderInteractionsModal === 'function') renderInteractionsModal();
    }
  }
  
  cleanupDuplicateTiles(peerId, studentCode, name);

  if(manualPinnedPeerId === peerId){
    manualPinnedPeerId = null;
    var gridUnpin = document.getElementById('videoGrid');
    if(gridUnpin && gridUnpin.querySelectorAll('.screen-tile').length === 0) gridUnpin.classList.remove('screen-mode');
  }

  // If the leaving participant was presenting, release the lock for everyone
  if(currentPresenter && currentPresenter.peerId === peerId){
    currentPresenter = null;
    _updatePresenterLockUI();
    var pptTile = document.getElementById('tile_ppt');
    if(pptTile) pptTile.remove();
    var scrTile = document.getElementById('tile_screen');
    if(scrTile) scrTile.remove();
    var grid = document.getElementById('videoGrid');
    if(grid && grid.querySelectorAll('.screen-tile').length === 0){
      grid.classList.remove('screen-mode');
    }
    showToast('Presentation ended (Presenter left the class)', 'blue');
  }

  var t = document.getElementById('tile_' + peerId);
  if(t) {
    t.classList.add('tile-leaving');
    setTimeout(function(){ if(t && t.parentNode) t.remove(); updateGrid(); }, 180);
  } else {
    updateGrid();
  }
}

/* ── Manual Pin / Spotlight ── */
function toggleManualPin(peerId){
  if(!peerId || peerId === 'local') return;
  var tile = document.getElementById('tile_' + peerId);
  if(!tile) return;
  var grid = document.getElementById('videoGrid');
  var hasSharedPresentation = !!(grid && Array.from(grid.querySelectorAll('.screen-tile')).some(function(t){
    return t.id !== ('tile_' + peerId) && !t.classList.contains('manual-pinned');
  }));
  if(hasSharedPresentation){
    showToast('The shared presentation is already on the main stage.', 'blue');
    return;
  }
  if(tile.classList.contains('screen-tile') && !tile.classList.contains('manual-pinned')){
    showToast('The shared presentation is already on the main stage.', 'blue');
    return;
  }
  if(manualPinnedPeerId === peerId){ unpinManualTile(); return; }
  if(manualPinnedPeerId){
    var prev = document.getElementById('tile_' + manualPinnedPeerId);
    if(prev){
      prev.classList.remove('manual-pinned');
      prev.classList.remove('screen-tile');
      var oldUnpin = prev.querySelector('.stage-unpin-btn'); if(oldUnpin) oldUnpin.remove();
    }
  }
  manualPinnedPeerId = peerId;
  tile.classList.add('manual-pinned', 'screen-tile');
  var unpin = document.createElement('button');
  unpin.type = 'button'; unpin.className = 'stage-unpin-btn';
  unpin.innerHTML = '<i class="fa fa-thumb-tack"></i> Unpin';
  unpin.onclick = function(e){ e.preventDefault(); e.stopPropagation(); unpinManualTile(); };
  tile.appendChild(unpin);
  var grid = document.getElementById('videoGrid');
  if(grid) grid.classList.add('screen-mode');
  showToast('Pinned to main stage', 'green');
  updateGrid();
}

function unpinManualTile(){
  var peerId = manualPinnedPeerId;
  if(peerId){
    var tile = document.getElementById('tile_' + peerId);
    if(tile){
      tile.classList.remove('manual-pinned', 'screen-tile');
      var unpin = tile.querySelector('.stage-unpin-btn'); if(unpin) unpin.remove();
    }
  }
  manualPinnedPeerId = null;
  var grid = document.getElementById('videoGrid');
  if(grid && grid.querySelectorAll('.screen-tile').length === 0) grid.classList.remove('screen-mode');
  updateGrid();
}

/* ── Grid layout with auto-fit, auto-resizing & responsive matrix calculation ── */
function _unpackScreenGrid(grid){
  if(!grid) grid = document.getElementById('videoGrid');
  if(!grid) return;

  var stWrap = document.getElementById('screenStudentsWrap');
  if(stWrap) {
    Array.from(stWrap.children).forEach(function(child) {
      if(child.classList && child.classList.contains('video-tile')){
        grid.appendChild(child);
        child.style.width = '';
        child.style.height = '';
      }
    });
    stWrap.remove();
  }

  var sWrap = document.getElementById('screenStageWrap');
  if(sWrap) {
    Array.from(sWrap.children).forEach(function(child) {
      if(child.classList && child.classList.contains('video-tile') && !child.classList.contains('screen-tile') && child.id !== 'tile_ppt' && child.id !== 'tile_screen'){
        grid.appendChild(child);
        child.style.width = '';
        child.style.height = '';
      }
    });
    sWrap.remove();
  }

  var sDivider = document.getElementById('lcResizeDivider');
  if(sDivider) sDivider.remove();

  var pptTile = document.getElementById('tile_ppt');
  if(pptTile) pptTile.remove();

  var screenTile = document.getElementById('tile_screen');
  if(screenTile) screenTile.remove();

  grid.querySelectorAll('.video-tile').forEach(function(t){
    t.classList.remove('screen-tile', 'presenter-tile');
    var v = t.querySelector('video');
    if(v) v.classList.remove('portrait');
  });

  grid.classList.remove('screen-mode', 'theater-mode');
  grid.style.gridTemplateColumns = '';
  grid.style.gridAutoRows = '';
  grid.style.justifyContent = '';
  grid.style.alignContent = '';
  grid.style.overflowY = '';
}

var _gridRafTimer = null;
function updateGrid(){
  if(_gridRafTimer) cancelAnimationFrame(_gridRafTimer);
  _gridRafTimer = requestAnimationFrame(_doUpdateGrid);
}

function _doUpdateGrid(){
  var grid = document.getElementById('videoGrid');
  if(!grid) return;
  
  // Guard: if grid has screen-mode class but no presentation is active and no screen tiles exist, unpack immediately
  var screenTiles = Array.from(grid.querySelectorAll('.screen-tile:not(.tile-leaving)'));
  var hasActivePresentation = !!(screenOn || (pptState && pptState.active) || manualPinnedPeerId || screenTiles.length > 0);
  if (grid.classList.contains('screen-mode') && !hasActivePresentation) {
    _unpackScreenGrid(grid);
  }

  var isScreenMode = grid.classList.contains('screen-mode');
  
  // Count active human video tiles, ignoring leaving animations
  var tiles = Array.from(grid.querySelectorAll('.video-tile:not(.screen-tile):not(.tile-leaving)'));
  var total = tiles.length;
  
  // Participant counter reflects real human attendees (never inflate with screen share tiles)
  var partCountEl = document.getElementById('partCount');
  if(partCountEl) partCountEl.textContent = total;

  if (isScreenMode) {
    grid.style.gridTemplateColumns = '';
    grid.style.gridAutoRows = '';
    grid.style.justifyContent = '';
    grid.style.alignContent = '';
    grid.style.overflowY = 'hidden';

    // Build or get wrappers
    var stageWrap = document.getElementById('screenStageWrap');
    if(!stageWrap) {
      stageWrap = document.createElement('div');
      stageWrap.className = 'screen-stage-wrap';
      stageWrap.id = 'screenStageWrap';
      grid.appendChild(stageWrap);
    }

    var divider = document.getElementById('lcResizeDivider');
    if(!divider) {
      divider = document.createElement('div');
      divider.className = 'lc-resize-divider';
      divider.id = 'lcResizeDivider';
      divider.title = 'Drag to resize presentation / Double-click to reset';
      grid.appendChild(divider);
      initResizeDivider();
    }

    var studentsWrap = document.getElementById('screenStudentsWrap');
    if(!studentsWrap) {
      studentsWrap = document.createElement('div');
      studentsWrap.className = 'screen-students-wrap';
      studentsWrap.id = 'screenStudentsWrap';
      grid.appendChild(studentsWrap);
    }

    // Move screen/PowerPoint tiles to stageWrap
    var screenTiles = grid.querySelectorAll('.screen-tile');
    screenTiles.forEach(function(tile) {
      if(tile.parentElement !== stageWrap) stageWrap.appendChild(tile);
      tile.classList.remove('cam-off-state');
      var v = tile.querySelector('video');
      if(v){
        v.style.display = 'block';
        v.style.visibility = 'visible';
        v.style.opacity = '1';
        v.classList.remove('portrait');
        if(v.srcObject && v.paused) v.play().catch(function(){});
      }
      var av = tile.querySelector('.tile-avatar');
      if(av) av.style.display = 'none';
    });

    // Floating expand / theater mode toggle button
    var theaterBtn = stageWrap.querySelector('.stage-theater-btn');
    if(!theaterBtn){
      theaterBtn = document.createElement('button');
      theaterBtn.type = 'button';
      theaterBtn.className = 'stage-theater-btn';
      theaterBtn.title = 'Toggle Full Stage View';
      theaterBtn.innerHTML = grid.classList.contains('theater-mode') ? '<i class="fa fa-compress"></i>' : '<i class="fa fa-expand"></i>';
      theaterBtn.onclick = function(e){
        e.stopPropagation();
        toggleTheaterMode();
      };
      stageWrap.appendChild(theaterBtn);
    }

    var isLocalPresenter = (typeof isCurrentUserPresenter === 'function') ? isCurrentUserPresenter() : (screenOn || (pptState && pptState.active && pptState.isPresenter));

    // Slide Counter Badge (top-left on stage)
    var slideCounter = stageWrap.querySelector('.stage-slide-counter');
    if(!slideCounter){
      slideCounter = document.createElement('div');
      slideCounter.className = 'stage-slide-counter';
      stageWrap.appendChild(slideCounter);
    }
    if(pptState && pptState.active && pptState.totalSlides > 0){
      slideCounter.textContent = 'Slide ' + (pptState.currentSlide || 1) + ' / ' + pptState.totalSlides;
      slideCounter.classList.add('show');
    }

    // Open PowerPoint button hidden per user request
    var openPptBtn = stageWrap.querySelector('.stage-ppt-open-btn');
    if(openPptBtn) openPptBtn.remove();

    // Presenter Slide Navigation Arrows (ONLY visible and usable for the presenter!)
    var prevBtn = stageWrap.querySelector('.stage-slide-nav-btn.nav-prev');
    var nextBtn = stageWrap.querySelector('.stage-slide-nav-btn.nav-next');
    if(isLocalPresenter){
      if(!prevBtn){
        prevBtn = document.createElement('button');
        prevBtn.type = 'button';
        prevBtn.className = 'stage-slide-nav-btn nav-prev';
        prevBtn.title = 'Previous Slide (Left Arrow)';
        prevBtn.innerHTML = '<i class="fa fa-chevron-left"></i>';
        prevBtn.onclick = function(e){
          e.preventDefault();
          e.stopPropagation();
          advancePresentationSlide(-1);
        };
        stageWrap.appendChild(prevBtn);
      } else {
        prevBtn.onclick = function(e){
          e.preventDefault();
          e.stopPropagation();
          advancePresentationSlide(-1);
        };
      }
      if(!nextBtn){
        nextBtn = document.createElement('button');
        nextBtn.type = 'button';
        nextBtn.className = 'stage-slide-nav-btn nav-next';
        nextBtn.title = 'Next Slide (Right Arrow)';
        nextBtn.innerHTML = '<i class="fa fa-chevron-right"></i>';
        nextBtn.onclick = function(e){
          e.preventDefault();
          e.stopPropagation();
          advancePresentationSlide(1);
        };
        stageWrap.appendChild(nextBtn);
      } else {
        nextBtn.onclick = function(e){
          e.preventDefault();
          e.stopPropagation();
          advancePresentationSlide(1);
        };
      }
      prevBtn.style.display = 'flex';
      nextBtn.style.display = 'flex';
    } else {
      if(prevBtn) prevBtn.style.display = 'none';
      if(nextBtn) nextBtn.style.display = 'none';
    }

    if(typeof attachStageTouchGestures === 'function'){
      attachStageTouchGestures(stageWrap);
    }

    // Move camera tiles to studentsWrap
    var cameraTiles = grid.querySelectorAll('.video-tile:not(.screen-tile)');
    cameraTiles.forEach(function(tile) {
      if(tile.parentElement !== studentsWrap) studentsWrap.appendChild(tile);
      tile.style.width = '';
      tile.style.height = '';
    });
    return;
  } else {
    // If exiting screen mode, unpack tiles back to main grid
    _unpackScreenGrid(grid);
  }
  
  var isMobile = window.innerWidth <= 600;
  var isTablet = window.innerWidth <= 900 && !isMobile;
  var isPortrait = window.innerHeight > window.innerWidth;
  var paddingX = isMobile ? 8 : 24;
  var paddingY = isMobile ? 8 : 24;
  var bottomNavOffset = isMobile ? 85 : 130;
  var containerWidth  = Math.max(100, (grid.clientWidth || window.innerWidth) - paddingX);
  var containerHeight = Math.max(100, (grid.clientHeight || (window.innerHeight - bottomNavOffset)) - paddingY);
  
  if (total === 0) return;
  
  var bestCols = 1;
  var bestRows = 1;
  var bestWidth = 0;
  var bestHeight = 0;
  var maxArea = 0;
  var aspectRatio = isMobile 
    ? (isPortrait ? (total === 1 ? Math.min(16/9, Math.max(9/16, containerWidth / containerHeight)) : (total === 2 ? 1 : 4/3)) : (16 / 9))
    : (16 / 9);
  var gap = isMobile ? 6 : (total > 6 ? 10 : 12);
  
  // Compute optimal matrix dimensions for N participants
  for (var cols = 1; cols <= total; cols++) {
    var rows = Math.ceil(total / cols);
    var gapX = (cols - 1) * gap;
    var gapY = (rows - 1) * gap;
    var maxW = (containerWidth - gapX) / cols;
    var maxH = (containerHeight - gapY) / rows;
    
    if (maxW <= 0 || maxH <= 0) continue;
    
    var w = maxW;
    var h = maxW / aspectRatio;
    
    if (h > maxH) {
      h = maxH;
      w = maxH * aspectRatio;
    }
    
    var area = w * h * total;
    if (area > maxArea) {
      maxArea = area;
      bestCols = cols;
      bestRows = rows;
      bestWidth = w;
      bestHeight = h;
    }
  }

  // Minimum tile dimension floor to prevent microscopic unreadable video tiles in large classes
  var minTileW = isMobile ? (isPortrait && total <= 2 ? Math.floor(containerWidth * 0.95) : 110) : 140;
  var minTileH = Math.floor(minTileW / aspectRatio);

  if (bestWidth < minTileW || bestHeight < minTileH) {
    // When participants exceed single-screen capacity, switch to scrollable grid layout
    var maxColsFit = Math.max(1, Math.floor((containerWidth + gap) / (minTileW + gap)));
    bestCols = maxColsFit;
    bestWidth = Math.floor((containerWidth - (maxColsFit - 1) * gap) / maxColsFit);
    bestHeight = Math.floor(bestWidth / aspectRatio);
    grid.style.overflowY = 'auto';
    grid.style.alignContent = 'start';
  } else {
    grid.style.overflowY = 'hidden';
    grid.style.alignContent = 'center';
  }
  
  grid.style.display = 'grid';
  grid.style.gridTemplateColumns = 'repeat(' + bestCols + ', ' + Math.floor(bestWidth) + 'px)';
  grid.style.gridAutoRows = Math.floor(bestHeight) + 'px';
  grid.style.gap = gap + 'px';
  grid.style.justifyContent = 'center';
  
  tiles.forEach(function(tile){
    tile.style.width = Math.floor(bestWidth) + 'px';
    tile.style.height = Math.floor(bestHeight) + 'px';
    tile.classList.remove('tile-lg', 'tile-md', 'tile-sm');
    if(total <= 2) {
      tile.classList.add('tile-lg');
    } else if(total <= 6) {
      tile.classList.add('tile-md');
    } else {
      tile.classList.add('tile-sm');
    }
  });
}

/* ── Resizable Presentation Divider Drag Handler ── */
var _isDraggingDivider = false;
function initResizeDivider() {
  var divider = document.getElementById('lcResizeDivider');
  if(!divider || divider.dataset.initialized) return;
  divider.dataset.initialized = 'true';

  function onPointerDown(e) {
    _isDraggingDivider = true;
    divider.classList.add('dragging');
    document.body.classList.add('resizing-split');
    document.body.style.userSelect = 'none';
    if(e.cancelable) e.preventDefault();
  }

  function onPointerMove(e) {
    if(!_isDraggingDivider) return;
    var grid = document.getElementById('videoGrid');
    if(!grid) return;

    var rect = grid.getBoundingClientRect();
    var isMobile = window.innerWidth <= 900;
    var pct;

    if(!isMobile) {
      var clientX = e.touches ? e.touches[0].clientX : e.clientX;
      var relativeX = clientX - rect.left;
      pct = (relativeX / rect.width) * 100;
      pct = Math.max(25, Math.min(88, pct));
    } else {
      var clientY = e.touches ? e.touches[0].clientY : e.clientY;
      var relativeY = clientY - rect.top;
      pct = (relativeY / rect.height) * 100;
      pct = Math.max(25, Math.min(85, pct));
    }

    grid.style.setProperty('--ppt-split-percent', pct.toFixed(1) + '%');
    if (typeof calculateSlideFit === 'function') calculateSlideFit();
  }

  function onPointerUp() {
    if(_isDraggingDivider) {
      _isDraggingDivider = false;
      divider.classList.remove('dragging');
      document.body.classList.remove('resizing-split');
      document.body.style.userSelect = '';
      if (typeof calculateSlideFit === 'function') calculateSlideFit();
    }
  }

  divider.addEventListener('mousedown', onPointerDown);
  divider.addEventListener('touchstart', onPointerDown, { passive: false });
  window.addEventListener('mousemove', onPointerMove);
  window.addEventListener('touchmove', onPointerMove, { passive: false });
  window.addEventListener('mouseup', onPointerUp);
  window.addEventListener('touchend', onPointerUp);

  divider.addEventListener('dblclick', function() {
    var isMobile = window.innerWidth <= 900;
    document.getElementById('videoGrid').style.setProperty('--ppt-split-percent', isMobile ? '60%' : '75%');
  });
}

// Watch window resize events to update tile dimensions
window.addEventListener('resize', updateGrid);

/* ── PeerJS Signaling Auto-Reconnect (Exponential Backoff) ── */
function _attachPeerSignalingRecovery(peerInstance, sessionId, isTeacherRole){
  if(!peerInstance) return;
  _peerSignalingRetryCount = 0;

  peerInstance.on('disconnected', function(){
    if(!inCall || _sessionEndHandled || peerInstance.destroyed) return;
    _peerSignalingRetryCount++;
    var delay = Math.min(15000, 1000 * Math.pow(2, Math.min(4, _peerSignalingRetryCount - 1)));
    console.warn('[PeerJS] Signaling disconnected. Attempting reconnect #' + _peerSignalingRetryCount + ' in ' + delay + 'ms...');
    if(!isTeacherRole){
      var rcBtn = document.getElementById('btnStuReconnect');
      if(rcBtn) rcBtn.style.display = 'inline-flex';
    }
    if(_peerSignalingReconnectTimer) clearTimeout(_peerSignalingReconnectTimer);
    _peerSignalingReconnectTimer = setTimeout(function(){
      _peerSignalingReconnectTimer = null;
      if(!inCall || _sessionEndHandled || !peerInstance || peerInstance.destroyed) return;
      try {
        if(peerInstance.disconnected){
          peerInstance.reconnect();
        }
      } catch(err){
        console.warn('[PeerJS] Signaling reconnect threw:', err);
      }
    }, delay);
  });

  peerInstance.on('open', function(){
    _peerSignalingRetryCount = 0;
    if(_peerSignalingReconnectTimer){ clearTimeout(_peerSignalingReconnectTimer); _peerSignalingReconnectTimer = null; }
  });
}

/* ── Resilient ICE Connection Monitor & Reconnect Engine for Cross-Network Reliability ── */
function _attachPeerIceMonitor(call, peerId, studentCode, name, isTeacherSide){
  if(!call || !call.peerConnection) return;
  var pc = call.peerConnection;
  var reconTimeout = null;

  pc.oniceconnectionstatechange = function(){
    if(call._superseded) return;
    var state = pc.iceConnectionState;

    if(state === 'connected' || state === 'completed'){
      if(reconTimeout){ clearTimeout(reconTimeout); reconTimeout = null; }
      setTileLoadingState(peerId, false);
      if(isTeacherSide && typeof _markMonitorStudentState === 'function'){
        _markMonitorStudentState(peerId, studentCode, name, 'connected');
      } else if(!isTeacherSide){
        var rcBtnOk = document.getElementById('btnStuReconnect');
        if(rcBtnOk) rcBtnOk.style.display = 'none';
      }
      var tile = document.getElementById('tile_' + peerId);
      if(tile){
        var vid = tile.querySelector('video');
        if(vid && vid.srcObject && vid.paused) vid.play().catch(function(){});
        if(vid && vid.videoWidth > 0 && vid.videoHeight > 0){
          if(!tile.classList.contains('cam-off-state')){
            setPeerCamState(peerId, true);
          }
        }
      }
    } else if(state === 'disconnected'){
      // Temporary network jitter (e.g. mobile 4G/5G handovers, cross-ISP routing)
      setTileLoadingState(peerId, true, 'Reconnecting', 'Signal Unstable');
      if(isTeacherSide && typeof _markMonitorStudentState === 'function'){
        _markMonitorStudentState(peerId, studentCode, name, 'reconnecting');
      } else if(!isTeacherSide){
        var rcBtnDisc = document.getElementById('btnStuReconnect');
        if(rcBtnDisc) rcBtnDisc.style.display = 'inline-flex';
      }
      if(!reconTimeout){
        reconTimeout = setTimeout(function(){
          if(call._superseded) return;
          var currentState = pc.iceConnectionState;
          if(currentState === 'disconnected' || currentState === 'failed'){
            try {
              if(pc.restartIce) pc.restartIce();
            } catch(e){}
            setTimeout(function(){
              if(call._superseded) return;
              var finalState = pc.iceConnectionState;
              if(finalState === 'disconnected' || finalState === 'failed' || finalState === 'closed'){
                removeTile(peerId, studentCode, name);
                delete dataChannels[peerId];
                delete peers[peerId];
                if(isTeacherSide && typeof _markMonitorStudentState === 'function'){
                  _markMonitorStudentState(peerId, studentCode, name, 'disconnected');
                } else if(!isTeacherSide && !_sessionEndHandled && currentSessionId){
                  _scheduleReconnectTeacher(currentSessionId, true);
                }
              }
            }, 8000);
          } else {
            setTileLoadingState(peerId, false);
          }
        }, 6000);
      }
    } else if(state === 'failed'){
      setTileLoadingState(peerId, true, 'Reconnecting', 'Signal Lost');
      if(isTeacherSide && typeof _markMonitorStudentState === 'function'){
        _markMonitorStudentState(peerId, studentCode, name, 'reconnecting');
      }
      try {
        if(pc.restartIce) pc.restartIce();
      } catch(e){}
      setTimeout(function(){
        if(call._superseded) return;
        var s = pc.iceConnectionState;
        if(s === 'failed' || s === 'closed'){
          removeTile(peerId, studentCode, name);
          delete dataChannels[peerId];
          delete peers[peerId];
          if(isTeacherSide && typeof _markMonitorStudentState === 'function'){
            _markMonitorStudentState(peerId, studentCode, name, 'disconnected');
          } else if(!isTeacherSide && !_sessionEndHandled && currentSessionId){
            _scheduleReconnectTeacher(currentSessionId, true);
          }
        }
      }, 6000);
    } else if(state === 'checking'){
      setTileLoadingState(peerId, true, 'Loading', 'Connecting Signal');
    } else if(state === 'closed'){
      removeTile(peerId, studentCode, name);
      delete dataChannels[peerId];
      delete peers[peerId];
      if(isTeacherSide && typeof _markMonitorStudentState === 'function'){
        _markMonitorStudentState(peerId, studentCode, name, 'disconnected');
      } else if(!isTeacherSide && !_sessionEndHandled && currentSessionId){
        _scheduleReconnectTeacher(currentSessionId, true);
      }
    }
  };
}
</script>
<script>
/* ── Teacher: Join call with camera auto-recovery ── */
function joinCall(sessionId, roomId){
  if(inCall || _joiningInProgress) return;
  _joiningInProgress = true;
  currentSessionId = sessionId;
  currentRoomId    = roomId;
  _sessionEndHandled = false;
  try {
    sessionStorage.setItem('cenlearn_active_live_' + CLASS_ID, JSON.stringify({sessionId: sessionId, roomId: roomId, role: 'TEACHER'}));
  } catch(e){}

  var videoConstraints = _getInitialVideoConstraints();

  function startUserMedia(constraints){
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
      camOn = false; micOn = false;
      return Promise.resolve(_createFallbackStream());
    }
    return navigator.mediaDevices.getUserMedia({
      video: constraints,
      audio: AUDIO_CONSTRAINTS
    }).catch(function(err){
      console.warn('[getUserMedia primary failed, trying fallback]', err);
      // Fallback to basic constraints if advanced constraints fail on hardware
      return navigator.mediaDevices.getUserMedia({
        video: { facingMode: 'user' },
        audio: true
      });
    }).catch(function(err2){
      console.warn('[getUserMedia video fallback failed, trying simple video]', err2);
      return navigator.mediaDevices.getUserMedia({ video: true, audio: true });
    }).catch(function(err2b){
      console.warn('[getUserMedia video fallback failed, trying audio-only]', err2b);
      camOn = false;
      return navigator.mediaDevices.getUserMedia({ audio: true }).then(function(audioStream){
        var fallback = _createFallbackStream();
        fallback.getVideoTracks().forEach(function(vt){ audioStream.addTrack(vt); });
        return audioStream;
      });
    }).catch(function(err3){
      console.warn('[getUserMedia all failed, using fallback stream]', err3);
      camOn = false; micOn = false;
      showToast('Camera and microphone unavailable. Joined in presentation mode.', 'yellow');
      return _createFallbackStream();
    });
  }

  startUserMedia(videoConstraints).then(function(stream){
    return _ensureRealCamera(stream);
  }).then(function(stream){
    myStream = stream;
    _watchMicrophoneTrack(myStream);
    _watchCameraTrack(myStream);
    showCallUI();
    showConnecting(true);

    function initTeacherPeer(targetId){
      if(peer){ try{ peer.destroy(); }catch(e){} }
      peer = new Peer(targetId, PEER_CONFIG);
      _attachPeerSignalingRecovery(peer, sessionId, true);

      peer.on('open', function(myPeerId){
        MY_PEER_ID = myPeerId;
        teacherPeerId = myPeerId;
        currentRoomId = myPeerId;
        showConnecting(false);
        // Register in peer table so students can discover teacher
        $.post('live_handler.php', {action:'register_peer', session_id:sessionId, peer_id:myPeerId, name:MY_NAME, role:'TEACHER', is_video_on: camOn ? 1 : 0, is_audio_on: micOn ? 1 : 0});
        _startPeerHeartbeat(sessionId);
        _startAdaptiveQuality();
        startConnMonitor(); // Enable real-time connectivity monitoring & stats for Teacher / Dept Head
        _startPresenterPoll(sessionId);

        // Immediately discover and reconnect to all active students in room
        setTimeout(function(){
          _teacherCallExistingStudents(sessionId);
        }, 500);
      });

      // Continuous teacher discovery loop to reconnect any students who refresh or join
      if(!_teacherDiscoveryInterval){
        _teacherDiscoveryInterval = setInterval(function(){
          if(!inCall || !IS_TEACHER){
            clearInterval(_teacherDiscoveryInterval); _teacherDiscoveryInterval = null; return;
          }
          _teacherCallExistingStudents(sessionId);
        }, (_rosterCount > 15 || Object.keys(peers).length > 15) ? 10000 : 5000);
      }

      peer.on('call', function(call){
        var name = (call.metadata && call.metadata.name) ? call.metadata.name : 'Student';
        var studentCode = (call.metadata && call.metadata.code) ? call.metadata.code : null;
        if(call.metadata){
          _peerMediaStates[call.peer] = _peerMediaStates[call.peer] || {};
          if(typeof call.metadata.camOn !== 'undefined') _peerMediaStates[call.peer].cam = !!call.metadata.camOn;
          if(typeof call.metadata.micOn !== 'undefined') _peerMediaStates[call.peer].mic = !!call.metadata.micOn;
        }
        call.answer(myStream);
        _applyScreenTrackToPeer(call);

        var callSuperseded = false;

        call.on('stream', function(rs){
          if(callSuperseded) return;

          var existingById = document.getElementById('tile_' + call.peer);
          if(existingById){
            existingById.remove();
            delete dataChannels[call.peer];
          }
          cleanupDuplicateTiles(call.peer, studentCode, name);
          peers[call.peer] = call;
          addTile(rs, name, false, call.peer, studentCode);
          var knownM = _peerMediaStates[call.peer];
          var hasVid = (knownM && typeof knownM.cam !== 'undefined') ? knownM.cam : true;
          setPeerCamState(call.peer, hasVid);
          setupDataChannel(call, call.peer);
          capBitrate(call.peerConnection);
          watchLowLatencyReceiver(call.peerConnection);
          _applyScreenTrackToPeer(call);

          // Fast Mesh Signaling is disabled in webinar mode (star: teacher ↔ each student only).
          if(!_webinarActive()){
          var activeStudents = [];
          Object.keys(peers).forEach(function(pid){
            var pCall = peers[pid];
            var pName = (pCall.metadata && pCall.metadata.name) ? pCall.metadata.name : '';
            var pCode = (pCall.metadata && pCall.metadata.code) ? pCall.metadata.code : '';
            activeStudents.push({peerId: pid, name: pName, code: pCode});
          });

          Object.keys(dataChannels).forEach(function(pid){
            var dc = dataChannels[pid];
            if(dc && dc.readyState === 'open'){
              try {
                if(pid !== call.peer){
                  dc.send(JSON.stringify({type:'peer_joined', peerId:call.peer, name:name, code:studentCode}));
                } else {
                  dc.send(JSON.stringify({type:'peers_list', peers:activeStudents.filter(function(s){ return s.peerId !== call.peer; })}));
                }
              } catch(e){}
            }
          });
          }

          // Attach resilient ICE connection state monitor & register in teacher dashboard
          if(typeof _markMonitorStudentState === 'function'){
            _markMonitorStudentState(call.peer, studentCode, name, 'connected', hasVid);
          }
          _attachPeerIceMonitor(call, call.peer, studentCode, name, true);
        });

        call.on('close', function(){
          if(call._superseded) return;
          callSuperseded = true;
          removeTile(call.peer);
          delete dataChannels[call.peer];
          delete peers[call.peer];
          if(typeof _markMonitorStudentState === 'function') _markMonitorStudentState(call.peer, studentCode, name, 'disconnected');
        });
        call.on('error', function(){
          if(call._superseded) return;
          callSuperseded = true;
          removeTile(call.peer);
          delete dataChannels[call.peer];
          delete peers[call.peer];
          if(typeof _markMonitorStudentState === 'function') _markMonitorStudentState(call.peer, studentCode, name, 'disconnected');
        });
      });

      peer.on('error', function(e){
        console.warn('[teacher peer error]', e);
        showConnecting(false);
        if(e.type === 'unavailable-id'){
          var fallbackId = roomId + '_' + Math.random().toString(36).substring(2, 7);
          console.log('[teacher] Room ID taken, retrying with ID:', fallbackId);
          initTeacherPeer(fallbackId);
        }
      });
    }

    initTeacherPeer(roomId);

    clearInterval(_peerCleanupInterval);
    _peerCleanupInterval = setInterval(function(){
      if(!inCall || !IS_TEACHER) return;
      Object.keys(peers).forEach(function(peerId){
        var call = peers[peerId];
        if(!call || !call.peerConnection) return;
        var state = call.peerConnection.iceConnectionState;
        if(state === 'failed' || state === 'closed'){
          removeTile(peerId);
          delete dataChannels[peerId];
        }
      });
    }, 15000);

  }).catch(function(e){ _joiningInProgress = false; alert('Camera/mic access denied: ' + e.message); });
}

/* ── Teacher Reconnects Active Students on Page Reload or Network Fluctuation ── */
var _teacherDiscoveryInterval = null;
function _teacherCallExistingStudents(sessionId){
  if(!inCall || !IS_TEACHER || !peer || peer.destroyed) return;
  $.ajax({
    url: 'live_handler.php',
    type: 'GET',
    data: {action:'get_peers', session_id:sessionId, _ts: Date.now()},
    cache: false,
    dataType: 'json',
    success: function(r){
      if(!r || !r.peers) return;
      _noteRosterSize(r.peers);
      _syncPeersMediaState(r.peers);
      var queue = [];
      r.peers.forEach(function(p){
        if(p.role !== 'STUDENT' || !p.peer_id || p.peer_id === MY_PEER_ID) return;
        var existing = peers[p.peer_id];
        if(existing && existing.peerConnection){
          var ice = existing.peerConnection.iceConnectionState;
          if(ice === 'connected' || ice === 'completed' || ice === 'checking') return;
        }
        if(document.getElementById('tile_' + p.peer_id) && existing) return;
        queue.push(p);
      });
      var gap = (queue.length > 15 || _rosterCount > 15) ? 350 : 80;
      function placeOne(){
        if(!inCall || !IS_TEACHER || !peer || peer.destroyed) return;
        var p = queue.shift();
        if(!p) return;
        if(peers[p.peer_id] || document.getElementById('tile_' + p.peer_id)){
          setTimeout(placeOne, 40);
          return;
        }
        console.log('[teacher] Connecting to student in session:', p.name, p.peer_id);
        _peerMediaStates[p.peer_id] = _peerMediaStates[p.peer_id] || {
          cam: (typeof p.is_video_on !== 'undefined' ? parseInt(p.is_video_on) === 1 : true),
          mic: (typeof p.is_audio_on !== 'undefined' ? parseInt(p.is_audio_on) === 1 : true)
        };
        var call = peer.call(p.peer_id, myStream, {metadata:{name:MY_NAME, code:MY_CODE, role:'TEACHER', camOn:camOn, micOn:micOn}});
        if(call){
          peers[p.peer_id] = call;
          _applyScreenTrackToPeer(call);
          call.on('stream', function(rs){
            var existingById = document.getElementById('tile_' + call.peer);
            if(existingById){
              existingById.remove();
              delete dataChannels[call.peer];
            }
            cleanupDuplicateTiles(call.peer, p.user_code, p.name);
            addTile(rs, p.name || 'Student', false, call.peer, p.user_code);
            var knownM = _peerMediaStates[call.peer];
            var hasVid = (knownM && typeof knownM.cam !== 'undefined') ? knownM.cam : true;
            setPeerCamState(call.peer, hasVid);
            setupDataChannel(call, call.peer);
            capBitrate(call.peerConnection);
            watchLowLatencyReceiver(call.peerConnection);
            _applyScreenTrackToPeer(call);
            if(typeof _markMonitorStudentState === 'function'){
              _markMonitorStudentState(call.peer, p.user_code, p.name, 'connected', hasVid);
            }
            _attachPeerIceMonitor(call, call.peer, p.user_code, p.name, true);
          });
          call.on('close', function(){ removeTile(call.peer); delete dataChannels[call.peer]; delete peers[call.peer]; delete _spotlightIds[call.peer]; if(typeof _markMonitorStudentState === 'function') _markMonitorStudentState(call.peer, p.user_code, p.name, 'disconnected'); });
          call.on('error', function(){ removeTile(call.peer); delete dataChannels[call.peer]; delete peers[call.peer]; delete _spotlightIds[call.peer]; if(typeof _markMonitorStudentState === 'function') _markMonitorStudentState(call.peer, p.user_code, p.name, 'disconnected'); });
        }
        if(queue.length) setTimeout(placeOne, gap);
      }
      placeOne();
    }
  });
}

/* ── Centralized Real-time Student Call Teardown ── */
function terminateStudentCall(msg){
  if(_sessionEndHandled) return;
  _sessionEndHandled = true;
  _isReconnectingTeacher = false;
  try { sessionStorage.removeItem('cenlearn_active_live_' + CLASS_ID); } catch(e){}
  if(statusPollInterval){ clearInterval(statusPollInterval); statusPollInterval = null; }
  if(_reconnectTeacherTimer){ clearTimeout(_reconnectTeacherTimer); _reconnectTeacherTimer = null; }
  if(_discoveryInterval){ clearInterval(_discoveryInterval); _discoveryInterval = null; }
  if(_peerCleanupInterval){ clearInterval(_peerCleanupInterval); _peerCleanupInterval = null; }
  if(_teacherDiscoveryInterval){ clearInterval(_teacherDiscoveryInterval); _teacherDiscoveryInterval = null; }
  if(myStream){ myStream.getTracks().forEach(function(t){ t.stop(); }); myStream = null; }
  if(screenStream){ screenStream.getTracks().forEach(function(t){ t.stop(); }); screenStream = null; }
  if(pptCanvasStream){ pptCanvasStream.getTracks().forEach(function(t){ t.stop(); }); pptCanvasStream = null; }
  try { stopActivityDetection(); } catch(e){}
  try { stopConnMonitor(); } catch(e){}
  try { stopCall(); } catch(e){}
  showToast(msg || 'The teacher has ended the online class.', 'red');
  setTimeout(function(){
    window.location.href = 'class_view?id=' + CLASS_ID;
  }, 1000);
}

/* ── Student Reconnect Helper with Zero-Cache Verification (never terminates on transient network loss) ── */
var _reconnectAttempts = 0;
var _studentConnectToTeacherFn = null;

function manualStudentReconnect(){
  if(IS_TEACHER || !inCall || !currentSessionId) return;
  showToast('Reconnecting to your instructor...', 'blue');
  try {
    if(peer && peer.disconnected && !peer.destroyed) peer.reconnect();
  } catch(e){}
  _isReconnectingTeacher = false;
  if(_reconnectTeacherTimer){ clearTimeout(_reconnectTeacherTimer); _reconnectTeacherTimer = null; }
  _scheduleReconnectTeacher(currentSessionId, true);
}

function _scheduleReconnectTeacher(sessionId, immediate){
  if(!inCall || _sessionEndHandled || _isReconnectingTeacher) return;
  _isReconnectingTeacher = true;
  _reconnectAttempts = 0;
  var rcBtn = document.getElementById('btnStuReconnect');
  if(rcBtn) rcBtn.style.display = 'inline-flex';

  function scheduleNextPoll(){
    if(!inCall || _sessionEndHandled){
      _isReconnectingTeacher = false;
      return;
    }
    var delay = _reconnectAttempts <= 6 ? 1500 : (_reconnectAttempts <= 18 ? 3000 : 5000);
    _reconnectTeacherTimer = setTimeout(doPoll, delay);
  }

  function doPoll(){
    if(!inCall || _sessionEndHandled){
      _isReconnectingTeacher = false;
      return;
    }
    _reconnectAttempts++;

    // Ensure PeerJS signaling stays alive
    try {
      if(peer && peer.disconnected && !peer.destroyed) peer.reconnect();
    } catch(pe){}

    // Check backend session status (ONLY end call if session is explicitly ended or deleted)
    $.ajax({
      url: 'live_handler.php',
      type: 'GET',
      data: {action:'session_status', session_id:sessionId, class_id:CLASS_ID, _ts: Date.now()},
      cache: false,
      dataType: 'json',
      success: function(statusRes){
        if(statusRes && (statusRes.status === 'ended' || statusRes.status === 'none')){
          terminateStudentCall('The teacher has ended the online class.');
          return;
        }

        // Session is still LIVE (teacher refreshing or student recovering internet)
        $.ajax({
          url: 'live_handler.php',
          type: 'GET',
          data: {action:'get_peers', session_id:sessionId, _ts: Date.now()},
          cache: false,
          dataType: 'json',
          success: function(r){
            var teacherPeer = (r && r.peers) ? r.peers.find(function(p){ return p.role === 'TEACHER'; }) : null;
            if(teacherPeer && teacherPeer.peer_id && peer && !peer.destroyed && typeof _studentConnectToTeacherFn === 'function'){
              var tId = teacherPeer.peer_id;
              console.log('[student] Reconnecting to active teacher peer ID:', tId);
              _isReconnectingTeacher = false;
              teacherPeerId = tId;
              _studentConnectToTeacherFn(tId);
            } else {
              if(_reconnectAttempts === 3){
                showToast('Waiting for instructor connection... You can stay on this page.', 'yellow');
              }
              scheduleNextPoll();
            }
          },
          error: function(){
            if(_reconnectAttempts === 2){
              showToast('Connection interrupted. Retrying automatically...', 'yellow');
            }
            scheduleNextPoll();
          }
        });
      },
      error: function(){
        if(_reconnectAttempts === 2){
          showToast('Offline or unstable network. Reconnecting automatically when online...', 'yellow');
        }
        scheduleNextPoll();
      }
    });
  }

  if(immediate){
    doPoll();
  } else {
    _reconnectTeacherTimer = setTimeout(doPoll, 400);
  }
}

/* ── Student: Join call with camera auto-recovery & explicit permission feedback ── */
function joinAsStudent(sessionId, roomId){
  if(inCall || _joiningInProgress) return;
  _joiningInProgress = true;
  currentSessionId = sessionId;
  currentRoomId    = roomId;
  _sessionEndHandled = false;
  try {
    sessionStorage.setItem('cenlearn_active_live_' + CLASS_ID, JSON.stringify({sessionId: sessionId, roomId: roomId, role: 'STUDENT'}));
  } catch(e){}

  var videoConstraints = _getInitialVideoConstraints();

  function startStudentMedia(constraints){
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
      camOn = false; micOn = false;
      _cameraPermissionState = 'unavailable';
      showToast('Camera/microphone API unavailable in this browser. Face tracking unavailable.', 'yellow');
      return Promise.resolve(_createFallbackStream());
    }
    return navigator.mediaDevices.getUserMedia({
      video: constraints,
      audio: AUDIO_CONSTRAINTS
    }).then(function(st){
      _cameraPermissionState = 'granted';
      return st;
    }).catch(function(err){
      console.warn('[student getUserMedia primary failed, trying fallback]', err);
      if (err && (err.name === 'NotAllowedError' || err.name === 'PermissionDeniedError')) {
        _cameraPermissionState = 'denied';
      }
      return navigator.mediaDevices.getUserMedia({
        video: { facingMode: 'user' },
        audio: true
      }).then(function(st){
        _cameraPermissionState = 'granted';
        return st;
      });
    }).catch(function(err2){
      console.warn('[student getUserMedia video fallback failed, trying simple video]', err2);
      return navigator.mediaDevices.getUserMedia({ video: true, audio: true }).then(function(st){
        _cameraPermissionState = 'granted';
        return st;
      });
    }).catch(function(err2b){
      console.warn('[student getUserMedia video fallback failed, trying audio-only]', err2b);
      camOn = false;
      if (err2b && (err2b.name === 'NotAllowedError' || err2b.name === 'PermissionDeniedError')) {
        _cameraPermissionState = 'denied';
        showToast('Camera permission denied. Joined with audio only (face tracking unavailable).', 'yellow');
      } else {
        _cameraPermissionState = 'unavailable';
        showToast('Camera unavailable. Joined with audio only (face tracking unavailable).', 'yellow');
      }
      return navigator.mediaDevices.getUserMedia({ audio: true }).then(function(audioStream){
        var fallback = _createFallbackStream();
        fallback.getVideoTracks().forEach(function(vt){ audioStream.addTrack(vt); });
        return audioStream;
      });
    }).catch(function(err3){
      console.warn('[student getUserMedia all failed, using fallback stream]', err3);
      camOn = false; micOn = false;
      if (err3 && (err3.name === 'NotAllowedError' || err3.name === 'PermissionDeniedError')) {
        _cameraPermissionState = 'denied';
        showToast('Camera and microphone permissions were denied. Joined in listen-only mode.', 'yellow');
      } else {
        _cameraPermissionState = 'unavailable';
        showToast('Camera and microphone unavailable. Joined in listen-only mode.', 'yellow');
      }
      return _createFallbackStream();
    });
  }

  startStudentMedia(videoConstraints).then(function(stream){
    return _ensureRealCamera(stream);
  }).then(function(stream){
    myStream = stream;
    _watchMicrophoneTrack(myStream);
    _watchCameraTrack(myStream);
    showCallUI();
    showConnecting(true);

    // Mute student microphone by default on join to eliminate acoustic feedback in multi-student classes
    micOn = false;
    if(_webinarActive()){
      camOn = false;
      myStream.getVideoTracks().forEach(function(t){ t.enabled = false; });
      if(typeof _updateLocalCamUI === 'function') _updateLocalCamUI();
    }
    myStream.getAudioTracks().forEach(function(t){ t.enabled = false; });
    var bMic = document.getElementById('btnMic'); if(bMic) bMic.className = 'ctrl-btn';
    var mIco = document.getElementById('micIcon'); if(mIco) mIco.className = 'fa fa-microphone-slash';
    var badge = document.getElementById('micoff_local'); if(badge) badge.classList.add('show');
    _peerMediaStates['local'] = { cam: camOn, mic: false };
    showToast('Microphone muted by default. Click the mic button to speak.', 'blue');

    $.post('live_handler.php', {action:'record_attendance', session_id:sessionId});
    startActivityDetection();
    startConnMonitor();

    peer = new Peer(PEER_CONFIG);
    _attachPeerSignalingRecovery(peer, sessionId, false);

    peer.on('open', function(myPeerId){
      MY_PEER_ID = myPeerId;
      // Register peer ID so teacher can verify & connect
      $.post('live_handler.php', {action:'register_peer', session_id:sessionId, peer_id:myPeerId, name:MY_NAME, role:'STUDENT', is_video_on: camOn ? 1 : 0, is_audio_on: micOn ? 1 : 0}, function(reg){
        if(reg && (reg.unauthorized || reg.ended)){
          terminateStudentCall(reg.msg || 'You cannot join this session.');
          return;
        }
        if(reg && reg.full){
          showToast(reg.msg || 'This online class is full.', 'red');
          setTimeout(function(){ try { terminateStudentCall(reg.msg || 'This online class is full.'); } catch(e){} }, 600);
        } else if(reg && typeof reg.attendee_count === 'number'){
          _rosterCount = reg.attendee_count;
          showToast('Connected to class (' + reg.attendee_count + ' participants).', 'blue');
        }
      }, 'json');
      _startPeerHeartbeat(sessionId);
      _startAdaptiveQuality();
      _startPresenterPoll(sessionId);

      // ── Helper to Call the teacher ──────────────────────────────────────
      function connectToTeacher(targetTeacherPeerId){
        var teacherCall = peer.call(targetTeacherPeerId, myStream, {metadata:{name:MY_NAME, code:MY_CODE, role:'STUDENT', camOn:camOn, micOn:micOn}});
        if(!teacherCall){
          showConnecting(false);
          showToast('Connecting to teacher...', 'blue');
          _scheduleReconnectTeacher(sessionId, false);
          return;
        }
        teacherCall.on('stream', function(rs){
          _isReconnectingTeacher = false;
          if(_reconnectTeacherTimer){ clearTimeout(_reconnectTeacherTimer); _reconnectTeacherTimer = null; }
          var rcBtnHide = document.getElementById('btnStuReconnect');
          if(rcBtnHide) rcBtnHide.style.display = 'none';
          showConnecting(false);
          var existingTile = document.getElementById('tile_' + teacherCall.peer);
          if(existingTile){
            var existingVid = existingTile.querySelector('video');
            if(existingVid){
              existingVid.srcObject = rs;
              existingVid.play().catch(function(){});
              _attachRemoteAudio(rs, teacherCall.peer);
              var knownMExisting = _peerMediaStates[teacherCall.peer];
              var hasVidExisting = (knownMExisting && typeof knownMExisting.cam !== 'undefined') ? knownMExisting.cam : true;
              setPeerCamState(teacherCall.peer, hasVidExisting);
              setupDataChannel(teacherCall, teacherCall.peer);
              capBitrate(teacherCall.peerConnection);
              watchLowLatencyReceiver(teacherCall.peerConnection);
              _attachPeerIceMonitor(teacherCall, teacherCall.peer, null, 'Teacher', false);
              return;
            }
          }
          peers[teacherCall.peer] = teacherCall;
          var tDisplayName = (typeof TEACHER_NAME !== 'undefined' && TEACHER_NAME) ? (TEACHER_NAME + ' (Instructor)') : 'Instructor';
          addTile(rs, tDisplayName, false, teacherCall.peer);
          var knownM = _peerMediaStates[teacherCall.peer];
          var hasVid = (knownM && typeof knownM.cam !== 'undefined') ? knownM.cam : true;
          setPeerCamState(teacherCall.peer, hasVid);
          setupDataChannel(teacherCall, teacherCall.peer);
          capBitrate(teacherCall.peerConnection);
          watchLowLatencyReceiver(teacherCall.peerConnection);

          // Fast real-time ICE disconnect detection & auto-recovery
          _attachPeerIceMonitor(teacherCall, teacherCall.peer, null, tDisplayName, false);

          setTimeout(function(){ _broadcastEngagement(true); }, 800);
          setTimeout(function(){
            var localVid = document.querySelector('#tile_local video');
            if(localVid && camOn && !_faceDetectionActive) startFaceDetection(localVid);
          }, 1200);
        });
        teacherCall.on('close', function(){
          if(_sessionEndHandled) return;
          console.log('[student] Teacher connection closed. Checking status in real time...');
          var av = document.getElementById('avatar_' + teacherCall.peer);
          var vid = document.querySelector('#tile_' + teacherCall.peer + ' video');
          if(av && vid){ vid.style.display = 'none'; av.style.display = 'flex'; }
          removeTile(teacherCall.peer);
          delete dataChannels[teacherCall.peer];
          delete peers[teacherCall.peer];
          _scheduleReconnectTeacher(sessionId, true);
        });
        teacherCall.on('error', function(e){
          console.warn('[teacher call error]', e);
          if(!_sessionEndHandled){
            _scheduleReconnectTeacher(sessionId, true);
          }
        });
      }
      _studentConnectToTeacherFn = connectToTeacher;

      // Discover active teacher peer ID from database, fallback to roomId
      $.ajax({
        url: 'live_handler.php',
        type: 'GET',
        data: {action:'get_peers', session_id:sessionId, _ts: Date.now()},
        cache: false,
        dataType: 'json',
        success: function(r){
          if(r && r.peers) _noteRosterSize(r.peers);
          var teacherPeer = (r && r.peers) ? r.peers.find(function(p){ return p.role === 'TEACHER'; }) : null;
          var targetTeacherId = (teacherPeer && teacherPeer.peer_id) ? teacherPeer.peer_id : currentRoomId;
          teacherPeerId = targetTeacherId;
          connectToTeacher(targetTeacherId);
        },
        error: function(){
          teacherPeerId = currentRoomId;
          connectToTeacher(currentRoomId);
        }
      });

      // Webinar: do not open student–student calls (those caused join reconnect storms).
      if(!_webinarActive()){
      setTimeout(function(){
        _discoverAndCallPeers(sessionId);
      }, 1000);
      }
    });

    // ── Accept incoming calls from other students / teacher ───────────
    peer.on('call', function(incomingCall){
      var name = (incomingCall.metadata && incomingCall.metadata.name) ? incomingCall.metadata.name : 'Participant';
      var code = (incomingCall.metadata && incomingCall.metadata.code) ? incomingCall.metadata.code : null;
      var isTeacherCall = (incomingCall.metadata && incomingCall.metadata.role === 'TEACHER') || (incomingCall.peer === currentRoomId);
      if(_webinarActive() && !isTeacherCall){
        try { incomingCall.close(); } catch(e){}
        return;
      }
      var resolvedTileName = isTeacherCall ? ((typeof TEACHER_NAME !== 'undefined' && TEACHER_NAME) ? (TEACHER_NAME + ' (Instructor)') : 'Instructor') : name;
      
      if(incomingCall.metadata){
        _peerMediaStates[incomingCall.peer] = _peerMediaStates[incomingCall.peer] || {};
        if(typeof incomingCall.metadata.camOn !== 'undefined') _peerMediaStates[incomingCall.peer].cam = !!incomingCall.metadata.camOn;
        if(typeof incomingCall.metadata.micOn !== 'undefined') _peerMediaStates[incomingCall.peer].mic = !!incomingCall.metadata.micOn;
      }

      incomingCall.answer(myStream);
      _applyScreenTrackToPeer(incomingCall);
      incomingCall.on('stream', function(rs){
        var existingTile = document.getElementById('tile_' + incomingCall.peer);
        if(existingTile){
          var existingVid = existingTile.querySelector('video');
          if(existingVid){
            existingVid.srcObject = rs;
            existingVid.play().catch(function(){});
            _attachRemoteAudio(rs, incomingCall.peer);
            var knownMExisting = _peerMediaStates[incomingCall.peer];
            var hasVidExisting = (knownMExisting && typeof knownMExisting.cam !== 'undefined') ? knownMExisting.cam : true;
            setPeerCamState(incomingCall.peer, hasVidExisting);
            setupDataChannel(incomingCall, incomingCall.peer);
            capBitrate(incomingCall.peerConnection);
            watchLowLatencyReceiver(incomingCall.peerConnection);
            _attachPeerIceMonitor(incomingCall, incomingCall.peer, code, resolvedTileName, false);
            return;
          }
        }
        peers[incomingCall.peer] = incomingCall;
        addTile(rs, resolvedTileName, false, incomingCall.peer, code);
        var knownM = _peerMediaStates[incomingCall.peer];
        var hasVid = (knownM && typeof knownM.cam !== 'undefined') ? knownM.cam : true;
        setPeerCamState(incomingCall.peer, hasVid);
        setupDataChannel(incomingCall, incomingCall.peer);
        capBitrate(incomingCall.peerConnection);
        watchLowLatencyReceiver(incomingCall.peerConnection);
        _attachPeerIceMonitor(incomingCall, incomingCall.peer, code, resolvedTileName, false);
      });
      incomingCall.on('close', function(){ removeTile(incomingCall.peer); delete dataChannels[incomingCall.peer]; });
      incomingCall.on('error',  function(){ removeTile(incomingCall.peer); delete dataChannels[incomingCall.peer]; });
    });

    peer.on('error', function(e){
      showConnecting(false);
      console.warn('[student peer error]', e);
      if(e.type === 'peer-unavailable'){
        _scheduleReconnectTeacher(sessionId, true);
      }
    });

    /* Session-end fallback poll (enriched peer_heartbeat already monitors live status; adaptive for 5-50 students). */
    var pollDelay = ((_rosterCount > 15) ? 10000 : 5000) + Math.floor(Math.random() * 1200);
    if(statusPollInterval){ clearInterval(statusPollInterval); statusPollInterval = null; }
    statusPollInterval = setInterval(function(){
      if(!inCall || _sessionEndHandled){
        if(statusPollInterval){ clearInterval(statusPollInterval); statusPollInterval = null; }
        return;
      }
      $.ajax({
        url: 'live_handler.php',
        type: 'GET',
        data: {action:'session_status', session_id:sessionId, class_id:CLASS_ID, _ts: Date.now()},
        cache: false,
        dataType: 'json',
        success: function(r){
          if((r.status === 'ended' || r.status === 'none') && !_sessionEndHandled){
            terminateStudentCall('The teacher has ended the online class.');
          }
        }
      });
    }, pollDelay);

  }).catch(function(e){ _joiningInProgress = false; alert('Camera/mic access denied: ' + e.message); });
}

/* ── Connecting overlay ── */
function showConnecting(show){
  var el = document.getElementById('connectingOverlay');
  if(el) el.classList.toggle('show', show);
}
</script>
<script>
/* ── DataChannel for mic/attention/conn state ── */
// BUG 10 FIX: only ONE side should createDataChannel to avoid 4-channel duplication.
// Teacher (answerer) uses ondatachannel to receive the channel the student created.
// Student (caller) creates the channel. Both sides share one channel per peer pair.
function setupDataChannel(call, peerId){
  // Determine who creates the channel by lexicographic peer ID comparison.
  // This works for both teacher-student AND student-student pairs:
  // the peer with the LOWER ID creates, the other listens via ondatachannel.
  // This guarantees exactly one channel per pair regardless of topology.
  var myPeerId = peer ? peer.id : '';
  var iCreated = (myPeerId < peerId); // consistent rule: lower ID creates

  var bindDcEvents = function(channel){
    if(!channel) return;
    dataChannels[peerId] = channel;
    channel.onmessage = function(msg){ handleDataMsg(msg.data, peerId); };

    var sendInitialSync = function(){
      if(channel.readyState === 'open'){
        try {
          channel.send(JSON.stringify({type:'sync_media', cam:camOn, mic:micOn, name:MY_NAME}));
          channel.send(JSON.stringify({type:'mic', muted:!micOn, name:MY_NAME}));
          channel.send(JSON.stringify({type:'cam', on:camOn, name:MY_NAME}));
          if(screenOn){
            channel.send(JSON.stringify({type:'screen', sharing:true, name:MY_NAME}));
          }
          if(pptState.active && pptState.isPresenter){
            channel.send(JSON.stringify({type:'ppt_slide', sharing:true, slide:pptState.currentSlide, total:pptState.totalSlides, title:pptState.title, name:MY_NAME}));
          }
          if(currentPresenter && currentPresenter.peerId === MY_PEER_ID){
            channel.send(JSON.stringify({type:'presenter_lock', active:true, peerId:MY_PEER_ID, name:MY_NAME, isTeacher:IS_TEACHER, title:currentPresenter.title}));
          }
          // Sync chat history to newly joined participant
          if(typeof _chatMessages !== 'undefined' && _chatMessages.length > 0){
            try {
              channel.send(JSON.stringify({
                type: 'chat_history',
                messages: _chatMessages.map(function(m){
                  return {
                    id: m.id,
                    sender: m.sender,
                    senderCode: m.senderCode,
                    isTeacher: m.isTeacher,
                    text: m.text,
                    time: m.time
                  };
                })
              }));
            } catch(ce){}
          }
        } catch(se){}
      }
    };

    channel.onopen = sendInitialSync;
    if(channel.readyState === 'open'){
      sendInitialSync();
    }
  };

  if(iCreated){
    try {
      var dc = call.peerConnection.createDataChannel('state-' + peerId);
      bindDcEvents(dc);
    } catch(e){ console.warn('[setupDataChannel create]', e); }
  } else {
    call.peerConnection.ondatachannel = function(e){
      bindDcEvents(e.channel);
    };
  }
}

function handleDataMsg(raw, peerId){
  try {
    var data = JSON.parse(raw);

    if(data.type === 'presenter_lock'){
      if(data.active){
        currentPresenter = {
          peerId: data.peerId,
          name: data.name || 'Presenter',
          isTeacher: !!data.isTeacher,
          title: data.title || 'Presentation'
        };
        if(currentPresenter.peerId !== MY_PEER_ID){
          closeModal('pptModal');
        }
      } else {
        if(!data.peerId || (currentPresenter && currentPresenter.peerId === data.peerId) || (currentPresenter && currentPresenter.peerId === peerId)){
          currentPresenter = null;
        }
      }
      _updatePresenterLockUI();
    }

    if(data.type === 'chat_history' && Array.isArray(data.messages)){
      receiveChatHistory(data.messages);
    }

    if(data.type === 'chat'){
      receiveChatMessage(data);
      // Teacher relays to other students for reliable delivery
      if(IS_TEACHER && data.id && !_seenChatMsgIds[data.id]){
        _seenChatMsgIds[data.id] = true;
        Object.keys(dataChannels).forEach(function(otherPeerId){
          if(otherPeerId !== peerId){
            var dc = dataChannels[otherPeerId];
            if(dc && dc.readyState === 'open'){
              try { dc.send(raw); } catch(e){}
            }
          }
        });
      }
    }

    if(data.type === 'reaction'){
      var rId = data.id || ('react_' + peerId + '_' + Date.now());
      if(!_seenReactionIds[rId]){
        _seenReactionIds[rId] = true;
        _spawnFloatingReaction(data.emoji, data.name || 'Participant');
        // Relay to other students if teacher
        if(IS_TEACHER){
          Object.keys(dataChannels).forEach(function(otherPeerId){
            if(otherPeerId !== peerId){
              var dc = dataChannels[otherPeerId];
              if(dc && dc.readyState === 'open'){
                try { dc.send(raw); } catch(e){}
              }
            }
          });
        }
      }
    }

    if(data.type === 'hand_raise'){
      var hId = data.id || ('hand_' + (data.peerId || peerId) + '_' + Date.now());
      var senderPeerId = data.peerId || peerId;
      var targetTile = document.getElementById('tile_' + senderPeerId) || (data.code ? document.querySelector('.video-tile[data-code="' + data.code + '"]') : null);
      if(targetTile){
        targetTile.classList.toggle('hand-raised', !!data.raised);
        var existingBadge = targetTile.querySelector('.tile-hand-badge');
        if(existingBadge) existingBadge.remove();
      }
      if(data.raised && senderPeerId !== MY_PEER_ID && IS_TEACHER){
        showToast('✋ ' + (data.name || 'A student') + ' raised their hand', 'blue');
      }
      if(IS_TEACHER && !_seenHandIds[hId]){
        _seenHandIds[hId] = true;
        Object.keys(dataChannels).forEach(function(otherPeerId){
          if(otherPeerId !== peerId){
            var dc = dataChannels[otherPeerId];
            if(dc && dc.readyState === 'open'){
              try { dc.send(raw); } catch(e){}
            }
          }
        });
      }
    }

    if(data.type === 'session_ended'){
      terminateStudentCall('The teacher has ended the online class.');
    }

    if(data.type === 'peer_leave'){
      removeTile(peerId || data.peerId, data.userCode, data.name);
      if(IS_TEACHER){
        if(typeof _markMonitorStudentState === 'function'){
          _markMonitorStudentState(peerId || data.peerId, data.userCode || '', data.name || '', 'disconnected');
        }
        if(data.name){
          showToast(escHtml(data.name) + ' left the class.', 'blue');
        }
      }
    }

    if(data.type === 'force_mute' && !IS_TEACHER){
      if(micOn){
        toggleMic();
        showToast('The teacher has muted all microphones.', 'blue');
      }
    }

    if(data.type === 'nudge' && !IS_TEACHER){
      showToast('🔔 Instructor sent a quick class check-in.', 'blue');
      try {
        if(navigator.vibrate) navigator.vibrate([200, 100, 200]);
        var _AC = window.AudioContext || window.webkitAudioContext;
        if(_AC){
          var ctx = new _AC();
          var osc = ctx.createOscillator();
          var gain = ctx.createGain();
          osc.connect(gain);
          gain.connect(ctx.destination);
          osc.frequency.setValueAtTime(587.33, ctx.currentTime);
          osc.frequency.setValueAtTime(880, ctx.currentTime + 0.15);
          gain.gain.setValueAtTime(0.2, ctx.currentTime);
          gain.gain.exponentialRampToValueAtTime(0.01, ctx.currentTime + 0.4);
          osc.start(ctx.currentTime);
          osc.stop(ctx.currentTime + 0.4);
        }
      } catch(e){}
    }

    if(data.type === 'question' && !IS_TEACHER){
      showToast('❓ Question: ' + (data.text || ''), 'green');
    }

    if(data.type === 'sync_media'){
      _peerMediaStates[peerId] = _peerMediaStates[peerId] || {};
      _peerMediaStates[peerId].ts = Date.now();
      if(typeof data.cam !== 'undefined'){
        _peerMediaStates[peerId].cam = !!data.cam;
        setPeerCamState(peerId, !!data.cam);
        if(IS_TEACHER && typeof _markMonitorStudentState === 'function'){
          _markMonitorStudentState(peerId, data.code || '', data.name || '', 'connected', !!data.cam);
        }
      }
      if(typeof data.mic !== 'undefined'){
        _peerMediaStates[peerId].mic = !!data.mic;
        var badge = document.getElementById('micoff_' + peerId);
        if(badge) badge.classList.toggle('show', !data.mic);
        if(!data.mic && typeof setPeerSpeakingState === 'function') setPeerSpeakingState(peerId, false);
      }
    }

    if(data.type === 'mic'){
      _peerMediaStates[peerId] = _peerMediaStates[peerId] || {};
      _peerMediaStates[peerId].ts = Date.now();
      _peerMediaStates[peerId].mic = !data.muted;
      var badge = document.getElementById('micoff_' + peerId);
      if(badge) badge.classList.toggle('show', data.muted);
      if(data.muted && typeof setPeerSpeakingState === 'function') setPeerSpeakingState(peerId, false);
    }

    if(data.type === 'cam'){
      _peerMediaStates[peerId] = _peerMediaStates[peerId] || {};
      _peerMediaStates[peerId].ts = Date.now();
      _peerMediaStates[peerId].cam = !!data.on;
      setPeerCamState(peerId, !!data.on);
      if(IS_TEACHER && typeof _markMonitorStudentState === 'function'){
        _markMonitorStudentState(peerId, data.code || '', data.name || '', 'connected', !!data.on);
      }
    }

    if(data.type === 'speaking'){
      if(typeof setPeerSpeakingState === 'function') setPeerSpeakingState(peerId, !!data.speaking);
    }

    if(data.type === 'attention'){
      var ab = document.getElementById('away_' + peerId);
      var camStatus = data.cameraStatus || (data.camOff ? 'off' : 'on');
      var faceStatus = data.faceStatus || (data.camOff ? 'Tracking Unavailable' : (data.focused ? 'Face Detected' : 'No Face Detected'));
      var headDir = data.headDirection || (data.faceReason || (faceStatus === 'Face Detected' ? 'Looking Forward' : 'Unavailable'));
      var trackingAvailable = (typeof data.trackingAvailable === 'boolean') ? data.trackingAvailable : (!data.camOff && faceStatus !== 'Tracking Unavailable');
      var unavailableReason = data.unavailableReason || '';

      if(IS_TEACHER){
        var peerTile = document.getElementById('tile_' + peerId);
        var tileName = peerTile ? (peerTile.querySelector('.tile-label') ? peerTile.querySelector('.tile-label').textContent.trim() : '') : '';
        var tileCode = peerTile ? (peerTile.getAttribute('data-code') || '') : '';
        var resolvedCode = (data.code || tileCode || _peerToStudentCode[peerId] || peerId).toString().trim();
        var resolvedName = data.name || tileName || 'Student';
        _peerToStudentCode[peerId] = resolvedCode;

        var rec = _getOrCreateMonitorStudent(resolvedCode, resolvedName, peerId);
        rec.peerId = peerId;
        if(resolvedName && resolvedName !== 'Student') rec.name = resolvedName;
        rec.connectionStatus = 'connected';
        rec.cameraStatus = camStatus;
        rec.camOff = !!data.camOff;
        rec.faceStatus = faceStatus;
        rec.headDirection = headDir;
        rec.trackingAvailable = trackingAvailable;
        rec.unavailableReason = unavailableReason;
        rec.multipleFaces = !!data.multipleFaces;
        rec.tabVisible = (typeof data.tabVisible === 'boolean') ? data.tabVisible : true;
        rec.winFocused = (typeof data.winFocused === 'boolean') ? data.winFocused : true;
        if(typeof data.trackingAvailableSec === 'number') rec.trackingAvailableSec = data.trackingAvailableSec;
        if(typeof data.faceDetectedSec === 'number') rec.faceDetectedSec = data.faceDetectedSec;
        if(typeof data.directionChanges === 'number') rec.directionChanges = data.directionChanges;
        if(data.orientationDurations && typeof data.orientationDurations === 'object') {
          rec.orientationDurations = data.orientationDurations;
        }
        if(typeof data.lastTrackingUpdate === 'number' && data.lastTrackingUpdate > 0) {
          rec.lastTrackingUpdate = data.lastTrackingUpdate;
        }
        rec.updatedAt = Date.now();

        // Keep legacy map synced for diagnostics/backwards compatibility
        _studentInteractions[peerId] = {
          code: resolvedCode,
          name: rec.name,
          level: (faceStatus === 'Face Detected' && headDir === 'Looking Forward') ? 'focused' : (faceStatus === 'Face Detected' ? 'partial' : 'away'),
          faceStatus: faceStatus,
          headDirection: headDir,
          trackingAvailable: trackingAvailable,
          reason: headDir !== 'Unavailable' ? headDir : (unavailableReason || faceStatus),
          camOff: !!data.camOff,
          tabVisible: rec.tabVisible,
          winFocused: rec.winFocused,
          updatedAt: rec.updatedAt
        };

        if(typeof updateTeacherAttentionSummary === 'function') updateTeacherAttentionSummary();
        if(typeof _scheduleMonitorRender === 'function') _scheduleMonitorRender();
      }

      if(ab){
        ab.classList.remove('show', 'focused', 'away', 'partial');
        var badgeLabel = '';
        var badgeCls = 'partial';
        var badgeBg = '';
        var badgeIcon = '&#128065;';

        if(!trackingAvailable || faceStatus === 'Tracking Unavailable'){
          badgeIcon = '&#9432;';
          badgeLabel = data.camOff ? 'Camera Off' : (unavailableReason || 'Tracking Unavailable');
          badgeCls = 'partial';
          badgeBg = 'rgba(71, 85, 105, 0.88)';
        } else if(faceStatus === 'No Face Detected'){
          badgeIcon = '&#9888;';
          badgeLabel = 'No Face Detected';
          badgeCls = 'away';
          badgeBg = 'rgba(217, 119, 6, 0.88)';
        } else if(headDir === 'Looking Forward'){
          badgeIcon = '&#128065;';
          badgeLabel = data.multipleFaces ? 'Looking Forward • 2+ Faces' : 'Looking Forward';
          badgeCls = 'focused';
          badgeBg = '';
        } else {
          badgeIcon = '&#8596;';
          badgeLabel = data.multipleFaces ? (headDir + ' • 2+ Faces') : headDir;
          badgeCls = 'partial';
          badgeBg = 'rgba(14, 116, 144, 0.88)';
        }

        ab.innerHTML = '<span class="away-icon">' + badgeIcon + '</span> <span class="away-lbl-text">' + escHtml(badgeLabel) + '</span>';
        ab.style.background = badgeBg;
        ab.classList.add('show', badgeCls);
      }

      // Also sync video/avatar visibility when camOff state arrives
      if(typeof data.camOff !== 'undefined'){
        _peerMediaStates[peerId] = _peerMediaStates[peerId] || {};
        var prevCamKnown = _peerMediaStates[peerId].cam;
        _peerMediaStates[peerId].cam = !data.camOff;
        _peerMediaStates[peerId].ts = Date.now();
        if(data.camOff || prevCamKnown !== true) setPeerCamState(peerId, !data.camOff);
      }
    }

    if(data.type === 'peer_joined' && !IS_TEACHER){
      if(_webinarActive()) return;
      if(data.peerId && data.peerId !== MY_PEER_ID && !document.getElementById('tile_' + data.peerId) && !peers[data.peerId]){
        _connectToSinglePeer(data.peerId, data.name || 'Student', data.code || null);
      }
    }

    if(data.type === 'peers_list' && !IS_TEACHER){
      if(_webinarActive()) return;
      if(Array.isArray(data.peers)){
        data.peers.forEach(function(p){
          if(p.peerId && p.peerId !== MY_PEER_ID && !document.getElementById('tile_' + p.peerId) && !peers[p.peerId]){
            _connectToSinglePeer(p.peerId, p.name || 'Student', p.code || null);
          }
        });
      }
    }

    if(data.type === 'conn'){
      var cb = document.getElementById('conn_' + peerId);
      if(cb){
        cb.classList.remove('show', 'good', 'fair', 'poor', 'offline');
        var lvl = data.level;
        var barCounts = {good:4, fair:3, poor:2, offline:1};
        var labels    = {good:'Good', fair:'Fair', poor:'Poor', offline:'Offline'};
        var heights   = ['3px','5px','7px','9px'];
        var bars = '';
        for(var b = 0; b < 4; b++){
          var isLit = b < (barCounts[lvl]||1);
          bars += '<div class="conn-mini-bar' + (isLit ? ' lit' : '') + '" style="height:' + heights[b] + ';"></div>';
        }
        var pingText = data.ping ? '<span style="opacity:.85;font-size:7.5px;margin-left:2px;">' + data.ping + 'ms</span>' : '';
        cb.innerHTML = '<div class="conn-mini-bars">' + bars + '</div><span class="conn-lbl-text">' + (labels[lvl]||lvl) + '</span>' + pingText;
        cb.classList.add('show', lvl);
      }
      if(data.level === 'offline'){
        setTileLoadingState(peerId, true, 'Reconnecting', 'Signal Offline');
      } else if(data.level === 'good' || data.level === 'fair'){
        var curCall = peers[peerId];
        var curIce = (curCall && curCall.peerConnection) ? curCall.peerConnection.iceConnectionState : 'connected';
        if(curIce !== 'disconnected' && curIce !== 'failed'){
          var t = document.getElementById('tile_' + peerId);
          var v = t ? t.querySelector('video') : null;
          if(!v || !v.paused){
            setTileLoadingState(peerId, false);
          }
        }
      }
      updateConnPanel(peerId, data.name || peerId, data.level, data.ping);
    }

    if(data.type === 'screen'){
      var peerTile = document.getElementById('tile_' + peerId);
      var grid = document.getElementById('videoGrid');
      if(peerTile && grid){
        if(data.sharing){
          peerTile.classList.add('screen-tile');
          var video = peerTile.querySelector('video');
          if(video) video.classList.remove('portrait');
          var badge = peerTile.querySelector('.screen-badge');
          if(!badge) {
            badge = document.createElement('div');
            badge.className = 'screen-badge';
            peerTile.appendChild(badge);
          }
          badge.innerHTML = '<i class="fa fa-desktop"></i> ' + (data.name || 'Participant') + ' is sharing';
          grid.classList.add('screen-mode');
        } else {
          peerTile.classList.remove('screen-tile');
          var video = peerTile.querySelector('video');
          if(video) video.classList.remove('portrait');
          var badge = peerTile.querySelector('.screen-badge');
          if(badge) badge.remove();
          
          if(grid.querySelectorAll('.screen-tile').length === 0){
            _unpackScreenGrid(grid);
          }
        }
        updateGrid();
      }
    }

    if(data.type === 'ppt_slide'){
      var peerTile = document.getElementById('tile_' + peerId);
      var grid = document.getElementById('videoGrid');
      if(peerTile && grid){
        if(data.sharing){
          peerTile.classList.add('screen-tile');
          peerTile.classList.remove('cam-off-state');
          var v = peerTile.querySelector('video');
          if(v){
            v.style.display = 'block';
            v.style.visibility = 'visible';
            v.style.opacity = '1';
            v.classList.remove('portrait');
            if(v.srcObject && v.paused) v.play().catch(function(){});
          }
          var av = peerTile.querySelector('.tile-avatar');
          if(av) av.style.display = 'none';

          var counter = document.querySelector('.stage-slide-counter');
          if(counter && data.slide && data.total){
            counter.textContent = 'Slide ' + data.slide + ' / ' + data.total;
            counter.classList.add('show');
          }
          grid.classList.add('screen-mode');
        } else {
          peerTile.classList.remove('screen-tile', 'presenter-tile');
          var counter = document.querySelector('.stage-slide-counter');
          if(counter) counter.classList.remove('show');
          if(grid.querySelectorAll('.screen-tile').length === 0){
            _unpackScreenGrid(grid);
          }
        }
        updateGrid();
      }
    }

    if(data.type === 'ppt_slide_nav'){
      var counter = document.querySelector('.stage-slide-counter');
      if(counter && data.slideIndex !== undefined && data.total){
        counter.textContent = 'Slide ' + (data.slideIndex + 1) + ' / ' + data.total;
        counter.classList.add('show');
      }
      if(typeof handleRemoteSlideNav === 'function'){
        handleRemoteSlideNav(data.dir || 'next');
      }
    }

    if(data.type === 'slide_nav'){
      if(typeof handleRemoteSlideNav === 'function'){
        handleRemoteSlideNav(data.direction || 'next');
      }
    }
  } catch(err){}
}

function broadcastMicState(isMicOn){
  var micMsg = JSON.stringify({type:'mic', muted:!isMicOn, name:MY_NAME});
  var syncMsg = JSON.stringify({type:'sync_media', mic:isMicOn, cam:camOn, name:MY_NAME});
  Object.keys(dataChannels).forEach(function(peerId){
    var dc = dataChannels[peerId];
    if(dc && dc.readyState === 'open'){
      try {
        dc.send(micMsg);
        dc.send(syncMsg);
      } catch(e){}
    }
  });
}

/* ── Smooth Reactions & Hand Raise System ── */
var _handRaised = false;

function toggleReactionsPopover(e){
  if(e) e.stopPropagation();
  var pop = document.getElementById('reactionsBarPopover');
  if(!pop) return;
  pop.classList.toggle('show');
}

function toggleMoreOptionsPopover(e){
  if(e) e.stopPropagation();
  var pop = document.getElementById('moreOptionsPopover');
  if(!pop) return;
  pop.classList.toggle('show');

  // Update recording button state whenever menu opens
  var recBtn = document.getElementById('btnMoreRecord');
  var recSub = document.getElementById('moreRecordSub');
  if (recBtn && !_recState.isRecording) {
    var isSharingNow = !!(screenOn || (typeof pptState !== 'undefined' && pptState && pptState.active));
    recBtn.style.opacity = '';
    recBtn.style.cursor  = '';
    recBtn.title = isSharingNow ? 'Records what you are currently sharing' : '';
    if (recSub) {
      recSub.textContent = isSharingNow ? 'Record the shared screen, mic & audio' : 'Record class screen, mic & audio';
    }
  }
}

function closeMoreOptionsPopover(){
  var pop = document.getElementById('moreOptionsPopover');
  if(pop) pop.classList.remove('show');
}

var _isCameraMirrored = false;
function toggleCameraMirror(){
  _isCameraMirrored = !_isCameraMirrored;
  var locTile = document.getElementById('tile_local');
  if(locTile){
    locTile.classList.toggle('mirrored-cam', _isCameraMirrored);
  }
  var statusLbl = document.getElementById('flipCamStatus');
  if(statusLbl){
    statusLbl.textContent = _isCameraMirrored ? 'Currently: Mirrored' : 'Currently: Normal (Matches Teacher)';
  }
  showToast(_isCameraMirrored ? '🔄 Camera view mirrored' : '👁️ Camera view normal (matches teacher)', 'blue');
}

// Close popovers when clicking anywhere outside
document.addEventListener('click', function(e){
  var pop = document.getElementById('reactionsBarPopover');
  var btn = document.getElementById('btnReactions');
  if(pop && pop.classList.contains('show')){
    if(!pop.contains(e.target) && (!btn || !btn.contains(e.target))){
      pop.classList.remove('show');
    }
  }

  var morePop = document.getElementById('moreOptionsPopover');
  var moreBtn = document.getElementById('btnMoreOptions');
  if(morePop && morePop.classList.contains('show')){
    if(!morePop.contains(e.target) && (!moreBtn || !moreBtn.contains(e.target))){
      morePop.classList.remove('show');
    }
  }
});

var _lastReactionSentAt = 0;
var REACTION_MAX_ON_SCREEN = 18;

function sendReaction(emoji){
  var nowTs = Date.now();
  if(nowTs - _lastReactionSentAt < 250) return;
  _lastReactionSentAt = nowTs;
  var reactId = 'react_' + Date.now() + '_' + Math.random().toString(36).substr(2, 6);
  _seenReactionIds[reactId] = true;
  _spawnFloatingReaction(emoji, MY_NAME);
  var msg = JSON.stringify({type:'reaction', id:reactId, emoji:emoji, name:MY_NAME, peerId:MY_PEER_ID, code:MY_CODE});
  Object.keys(dataChannels).forEach(function(pid){
    var dc = dataChannels[pid];
    if(dc && dc.readyState === 'open'){
      try { dc.send(msg); } catch(e){}
    }
  });
  var pop = document.getElementById('reactionsBarPopover');
  if(pop) pop.classList.remove('show');
  var morePop = document.getElementById('moreOptionsPopover');
  if(morePop) morePop.classList.remove('show');
}

function _spawnFloatingReaction(emoji, senderName){
  var stage = document.getElementById('reactionsStage');
  if(!stage) return;

  // Cap concurrent bubbles so reaction bursts never drop frames
  var live = stage.querySelectorAll('.floating-reaction');
  for(var i = 0; i <= live.length - REACTION_MAX_ON_SCREEN; i++){
    if(live[i] && live[i].parentElement) live[i].remove();
  }

  var el = document.createElement('div');
  el.className = 'floating-reaction';
  // Natural horizontal distribution around center (35% to 65%) with a gentle random drift
  var rndLeft = 35 + (Math.random() * 30);
  el.style.left = rndLeft + '%';
  el.style.setProperty('--dx', Math.round((Math.random() * 2 - 1) * 60) + 'px');
  el.style.setProperty('--rot', (2 + Math.random() * 3).toFixed(1) + 'deg');
  el.style.animationDuration = (2.9 + Math.random() * 0.6).toFixed(2) + 's';
  el.innerHTML = '<span class="reaction-emoji">' + escHtml(String(emoji || '')) + '</span><span>' + escHtml(senderName || '') + '</span>';
  var done = false;
  var cleanup = function(){
    if(done) return;
    done = true;
    if(el.parentElement) el.remove();
  };
  el.addEventListener('animationend', cleanup);
  stage.appendChild(el);
  setTimeout(cleanup, 4000);
}

function toggleRaiseHand(){
  _handRaised = !_handRaised;
  var locTile = document.getElementById('tile_local');
  if(locTile) {
    locTile.classList.toggle('hand-raised', _handRaised);
    var locBadge = locTile.querySelector('.tile-hand-badge');
    if(locBadge) locBadge.remove();
  }

  var btn = document.getElementById('btnRaiseHand');
  if(btn) {
    btn.classList.toggle('hand-on', _handRaised);
    btn.title = _handRaised ? 'Lower Hand' : 'Raise Hand';
    btn.setAttribute('aria-label', _handRaised ? 'Lower Hand' : 'Raise Hand');
  }

  showToast(_handRaised ? '✋ You raised your hand' : 'Hand lowered', 'blue');

  var handId = 'hand_' + (MY_PEER_ID || 'local') + '_' + Date.now();
  _seenHandIds[handId] = true;
  var msg = JSON.stringify({type:'hand_raise', id:handId, raised:_handRaised, name:MY_NAME, code:MY_CODE, peerId:MY_PEER_ID});

  Object.keys(dataChannels).forEach(function(pid){
    var dc = dataChannels[pid];
    if(dc && dc.readyState === 'open'){
      try { dc.send(msg); } catch(e){}
    }
  });
}

/* ── Teacher Presence & Face-Tracking Monitoring Suite (Non-Punitive Observable Signals) ── */
var _studentInteractions   = {};
var _studentMonitorByCode  = {};
var _peerToStudentCode     = {};
var _monitorRenderTimer    = null;
var _monitorSearchQuery    = '';
var _monitorFilter         = 'all';
var _monitorSessionStartTs = Date.now();

function _normMonitorCode(code){
  return (code || '').toString().trim().toUpperCase();
}

function _getOrCreateMonitorStudent(code, name, peerId){
  var key = _normMonitorCode(code) || ('PEER_' + (peerId || Date.now()));
  if(!_studentMonitorByCode[key]){
    _studentMonitorByCode[key] = {
      code: (code || '').toString().trim(),
      name: name || 'Student',
      program: '',
      year: '',
      section: '',
      enrolled: false,
      peerId: peerId || null,
      connectionStatus: 'not_joined',
      cameraStatus: 'off',
      camOff: true,
      faceStatus: 'Tracking Unavailable',
      headDirection: 'Unavailable',
      trackingAvailable: false,
      unavailableReason: 'Not joined yet',
      multipleFaces: false,
      tabVisible: true,
      winFocused: true,
      trackingAvailableSec: 0,
      faceDetectedSec: 0,
      directionChanges: 0,
      orientationDurations: { forward: 0, left: 0, right: 0, up: 0, down: 0, no_face: 0, unavailable: 0 },
      lastTrackingUpdate: 0,
      updatedAt: 0
    };
  }
  return _studentMonitorByCode[key];
}

function _initTeacherMonitorRoster(){
  if(!IS_TEACHER) return;
  _monitorSessionStartTs = Date.now();
  if(Array.isArray(ENROLLED_STUDENTS)){
    ENROLLED_STUDENTS.forEach(function(st){
      var key = _normMonitorCode(st.code);
      if(!key) return;
      var rec = _getOrCreateMonitorStudent(st.code, st.name || st.code, null);
      rec.enrolled = true;
      rec.code = st.code || rec.code;
      rec.name = st.name || rec.name;
      rec.program = st.program || '';
      rec.year = st.year || '';
      rec.section = st.section || '';
    });
  }
  updateTeacherAttentionSummary();
}

function _markMonitorStudentState(peerId, studentCode, name, connState, camState){
  if(!IS_TEACHER) return;
  var resolvedCode = (studentCode || (peerId && _peerToStudentCode[peerId]) || '').toString().trim();
  if(!resolvedCode && peerId){
    var tileEl = document.getElementById('tile_' + peerId);
    if(tileEl && tileEl.getAttribute('data-code')) resolvedCode = tileEl.getAttribute('data-code');
  }
  if(!resolvedCode && name){
    var matchKey = Object.keys(_studentMonitorByCode).find(function(k){
      return (_studentMonitorByCode[k].name || '').toLowerCase() === name.toLowerCase();
    });
    if(matchKey) resolvedCode = _studentMonitorByCode[matchKey].code || matchKey;
  }
  if(!resolvedCode) resolvedCode = peerId || ('STU_' + Date.now());
  if(peerId) _peerToStudentCode[peerId] = resolvedCode;

  var rec = _getOrCreateMonitorStudent(resolvedCode, name || 'Student', peerId);
  if(peerId && connState !== 'disconnected') rec.peerId = peerId;
  if(name && name !== 'Student') rec.name = name;
  if(connState){
    // Ignore stale close events from a superseded peerId if student already reconnected on a newer peerId
    if(connState === 'disconnected' && peerId && rec.peerId && rec.peerId !== peerId && rec.connectionStatus === 'connected'){
      return;
    }
    rec.connectionStatus = connState;
    if(connState === 'disconnected'){
      rec.trackingAvailable = false;
      rec.faceStatus = 'Tracking Unavailable';
      rec.headDirection = 'Unavailable';
      rec.unavailableReason = 'Disconnected';
    } else if(connState === 'reconnecting'){
      rec.unavailableReason = 'Reconnecting';
    } else if(connState === 'connected' && rec.unavailableReason === 'Not joined yet'){
      rec.unavailableReason = (camState === false) ? 'Camera Off' : 'Waiting for tracking update';
    }
  }
  if(typeof camState === 'boolean'){
    rec.camOff = !camState;
    rec.cameraStatus = camState ? 'on' : 'off';
    if(!camState && rec.connectionStatus === 'connected'){
      rec.trackingAvailable = false;
      rec.faceStatus = 'Tracking Unavailable';
      rec.headDirection = 'Unavailable';
      rec.unavailableReason = 'Camera Off';
    }
  }
  rec.updatedAt = Date.now();
  updateTeacherAttentionSummary();
  _scheduleMonitorRender();
}

function _scheduleMonitorRender(){
  if(!IS_TEACHER) return;
  var modal = document.getElementById('interactionsModal');
  if(!modal || !modal.classList.contains('open')) return;
  if(_monitorRenderTimer) return;
  _monitorRenderTimer = setTimeout(function(){
    _monitorRenderTimer = null;
    var m = document.getElementById('interactionsModal');
    if(m && m.classList.contains('open')) renderInteractionsModal();
  }, 950);
}

function setMonitorFilter(filter){
  _monitorFilter = filter || 'all';
  renderInteractionsModal();
}
function setMonitorSearch(val){
  _monitorSearchQuery = (val || '').toString();
  renderInteractionsModal();
}

function openInteractionsModal(){
  if(!IS_TEACHER) return;
  renderInteractionsModal();
  openModal('interactionsModal');
}

function updateTeacherAttentionSummary(){
  if(!IS_TEACHER) return;
  var list = Object.keys(_studentMonitorByCode).map(function(k){ return _studentMonitorByCode[k]; });
  var totalEnrolled = list.filter(function(s){ return s.enrolled; }).length || list.length;
  var connectedCount = 0;
  var faceDetectedCount = 0;
  list.forEach(function(s){
    if(s.connectionStatus === 'connected' || s.connectionStatus === 'reconnecting'){
      connectedCount++;
      if(s.faceStatus === 'Face Detected') faceDetectedCount++;
    }
  });

  var pill = document.getElementById('attentionPill');
  var btnBadge = document.getElementById('btnAttBadge');

  if(!inCall){
    if(pill) pill.style.display = 'none';
    if(btnBadge) btnBadge.style.display = 'none';
    return;
  }

  var dotColor = (connectedCount === 0) ? '#64748b' : (faceDetectedCount > 0 ? '#10b981' : '#38bdf8');
  if(pill) pill.style.display = 'inline-flex';
  var dot = document.getElementById('attDot');
  if(dot){
    dot.style.background = dotColor;
    dot.style.boxShadow = '0 0 6px ' + dotColor;
  }
  var lbl = document.getElementById('attLabel');
  if(lbl){
    lbl.textContent = 'Monitor: ' + connectedCount + (totalEnrolled > 0 ? '/' + totalEnrolled : '') + ' online' + (connectedCount > 0 ? ' • ' + faceDetectedCount + ' face' : '');
  }
  if(btnBadge){
    btnBadge.style.display = connectedCount > 0 ? 'block' : 'none';
    btnBadge.textContent = connectedCount;
    btnBadge.style.background = dotColor;
  }
}

/* ══════════════════════════════════════════════════════════════════════════
   IN-CALL MESSENGER / CHAT SYSTEM (Google Meet Style)
   ══════════════════════════════════════════════════════════════════════════ */
var _chatMessages = [];
var _chatDrawerOpen = false;
var _chatUnreadCount = 0;
var _seenChatMsgIds = {};
var _chatToastTimer = null;

function toggleChatDrawer(forceState) {
  _chatDrawerOpen = (typeof forceState === 'boolean') ? forceState : !_chatDrawerOpen;
  var drawer = document.getElementById('lcChatDrawer');
  var btn = document.getElementById('btnToggleChat');
  if (drawer) drawer.classList.toggle('open', _chatDrawerOpen);
  if (btn) btn.classList.toggle('on', _chatDrawerOpen);

  if (_chatDrawerOpen) {
    _chatUnreadCount = 0;
    updateChatUnreadBadge();
    hideChatToast();
    setTimeout(function() {
      var input = document.getElementById('chatInput');
      if (input) input.focus();
      scrollChatToBottom();
    }, 150);
  }
}

function updateChatUnreadBadge() {
  var badge = document.getElementById('chatUnreadBadge');
  if (!badge) return;
  if (_chatUnreadCount > 0) {
    badge.textContent = _chatUnreadCount > 99 ? '99+' : _chatUnreadCount;
    badge.style.display = 'block';
  } else {
    badge.style.display = 'none';
  }
}

function formatChatTime(date) {
  var d = date || new Date();
  var hours = d.getHours();
  var mins = d.getMinutes();
  var ampm = hours >= 12 ? 'PM' : 'AM';
  hours = hours % 12;
  hours = hours ? hours : 12;
  mins = mins < 10 ? '0' + mins : mins;
  return hours + ':' + mins + ' ' + ampm;
}

function handleSendChatMessage(e) {
  if (e) e.preventDefault();
  var input = document.getElementById('chatInput');
  if (!input) return;
  var text = input.value.trim();
  if (!text) return;

  var msgId = 'msg_' + Date.now() + '_' + Math.random().toString(36).substr(2, 5);
  _seenChatMsgIds[msgId] = true;

  var msgObj = {
    id: msgId,
    sender: MY_NAME,
    senderCode: MY_CODE,
    isTeacher: IS_TEACHER,
    text: text,
    time: formatChatTime(new Date()),
    isSelf: true
  };

  _chatMessages.push(msgObj);
  renderChatMessage(msgObj);

  input.value = '';
  input.style.height = 'auto';

  // Broadcast through DataChannels to all participants
  var payload = JSON.stringify({
    type: 'chat',
    id: msgObj.id,
    sender: msgObj.sender,
    senderCode: msgObj.senderCode,
    isTeacher: msgObj.isTeacher,
    text: msgObj.text,
    time: msgObj.time
  });

  Object.keys(dataChannels).forEach(function(pid) {
    var dc = dataChannels[pid];
    if (dc && dc.readyState === 'open') {
      try { dc.send(payload); } catch(err){}
    }
  });

  scrollChatToBottom();
}

function handleChatKeyDown(e) {
  if (e.key === 'Enter' && !e.shiftKey) {
    e.preventDefault();
    handleSendChatMessage(e);
  }
}

function autoExpandChatInput(el) {
  if (!el) return;
  el.style.height = 'auto';
  el.style.height = Math.min(el.scrollHeight, 90) + 'px';
}

function toggleChatEmojiPicker(e) {
  if (e) e.stopPropagation();
  var picker = document.getElementById('chatEmojiPicker');
  if (picker) picker.classList.toggle('show');
}

function insertChatEmoji(emoji) {
  var input = document.getElementById('chatInput');
  if (!input) return;
  input.value += emoji;
  input.focus();
  var picker = document.getElementById('chatEmojiPicker');
  if (picker) picker.classList.remove('show');
}

document.addEventListener('click', function(e) {
  var picker = document.getElementById('chatEmojiPicker');
  if (picker && picker.classList.contains('show')) {
    if (!picker.contains(e.target) && !e.target.closest('.lc-chat-emoji-btn')) {
      picker.classList.remove('show');
    }
  }
});

function receiveChatHistory(messages) {
  if (!Array.isArray(messages) || messages.length === 0) return;
  var unreadAdded = 0;
  var lastMsg = null;

  messages.forEach(function(m) {
    if (!m || !m.text) return;
    if (m.id && _seenChatMsgIds[m.id]) return;
    if (m.id) _seenChatMsgIds[m.id] = true;

    var isSelf = (m.senderCode && m.senderCode === MY_CODE) || (m.sender === MY_NAME);
    var msgObj = {
      id: m.id,
      sender: m.sender || 'Participant',
      senderCode: m.senderCode || '',
      isTeacher: !!m.isTeacher,
      text: m.text,
      time: m.time || formatChatTime(new Date()),
      isSelf: isSelf
    };

    _chatMessages.push(msgObj);
    renderChatMessage(msgObj);

    if (!isSelf) {
      unreadAdded++;
      lastMsg = msgObj;
    }
  });

  if (unreadAdded > 0) {
    if (!_chatDrawerOpen) {
      _chatUnreadCount += unreadAdded;
      updateChatUnreadBadge();
    } else {
      scrollChatToBottom();
    }
  }
}

function receiveChatMessage(data) {
  if (!data || !data.text) return;
  if (data.id && _seenChatMsgIds[data.id]) return;
  if (data.id) _seenChatMsgIds[data.id] = true;

  var msgObj = {
    id: data.id,
    sender: data.sender || 'Participant',
    senderCode: data.senderCode || '',
    isTeacher: !!data.isTeacher,
    text: data.text,
    time: data.time || formatChatTime(new Date()),
    isSelf: false
  };

  _chatMessages.push(msgObj);
  renderChatMessage(msgObj);

  if (!_chatDrawerOpen) {
    _chatUnreadCount++;
    updateChatUnreadBadge();
  } else {
    scrollChatToBottom();
  }
}

function renderChatMessage(msg) {
  var container = document.getElementById('chatMessagesContainer');
  if (!container) return;

  var emptyState = document.getElementById('chatEmptyState');
  if (emptyState) emptyState.style.display = 'none';

  var row = document.createElement('div');
  row.className = 'lc-msg-row ' + (msg.isSelf ? 'self' : 'other');

  var senderHtml = '';
  if (!msg.isSelf) {
    var roleBadge = msg.isTeacher
      ? '<span class="lc-msg-role-tag teacher">Teacher</span>'
      : '<span class="lc-msg-role-tag student">Student</span>';
    senderHtml = '<div class="lc-msg-sender"><span>' + escHtml(msg.sender) + '</span> ' + roleBadge + '</div>';
  }

  row.innerHTML = senderHtml
    + '<div class="lc-msg-bubble">' + escHtml(msg.text) + '</div>'
    + '<div class="lc-msg-time">' + (msg.isSelf ? 'You • ' : '') + escHtml(msg.time) + '</div>';

  container.appendChild(row);
}

function scrollChatToBottom() {
  var container = document.getElementById('chatMessagesContainer');
  if (container) {
    container.scrollTop = container.scrollHeight;
  }
}

function showChatToast(msg) {}
function hideChatToast() {}

function _fmtMonitorDur(secs){
  var s = Math.max(0, Math.round(secs || 0));
  var m = Math.floor(s / 60);
  var r = s % 60;
  return m + 'm ' + (r < 10 ? '0' : '') + r + 's';
}

function _fmtMonitorAgo(ts){
  if(!ts || ts <= 0) return 'Never';
  var diff = Math.max(0, Math.round((Date.now() - ts) / 1000));
  if(diff < 5) return 'Just now';
  if(diff < 60) return diff + 's ago';
  var mins = Math.floor(diff / 60);
  return mins + 'm ' + (diff % 60) + 's ago';
}

function renderInteractionsModal(){
  if(!IS_TEACHER) return;
  var body = document.getElementById('interactionsModalBody');
  if(!body) return;

  // Preserve search input focus/caret if user is actively typing
  var activeEl = document.activeElement;
  var restoreSearchFocus = (activeEl && activeEl.id === 'monSearchInput');
  var caretPos = restoreSearchFocus ? activeEl.selectionStart : null;

  var allStudents = Object.keys(_studentMonitorByCode).map(function(k){ return _studentMonitorByCode[k]; });
  var totalEnrolled = allStudents.filter(function(s){ return s.enrolled; }).length || allStudents.length;

  var connectedCount = 0;
  var reconnectingCount = 0;
  var disconnectedCount = 0;
  var camAccessCount = 0;
  var unavailableTrackCount = 0;
  var totalTrackingSec = 0;
  var totalFaceDetectedSec = 0;
  var aggDur = { forward: 0, left: 0, right: 0, up: 0, down: 0, no_face: 0, unavailable: 0 };

  allStudents.forEach(function(s){
    if(s.connectionStatus === 'connected'){
      connectedCount++;
      if(s.cameraStatus === 'on' && !s.camOff) camAccessCount++;
      if(!s.trackingAvailable || s.faceStatus === 'Tracking Unavailable') unavailableTrackCount++;
    } else if(s.connectionStatus === 'reconnecting'){
      reconnectingCount++;
      unavailableTrackCount++;
    } else if(s.connectionStatus === 'disconnected'){
      disconnectedCount++;
    }

    totalTrackingSec += (s.trackingAvailableSec || 0);
    totalFaceDetectedSec += (s.faceDetectedSec || 0);
    if(s.orientationDurations){
      Object.keys(aggDur).forEach(function(dk){
        aggDur[dk] += (Number(s.orientationDurations[dk]) || 0);
      });
    }
  });

  var totalNotJoined = Math.max(0, totalEnrolled - connectedCount - reconnectingCount - disconnectedCount);
  var faceAvailPct = totalTrackingSec > 0 ? Math.min(100, Math.round((totalFaceDetectedSec / totalTrackingSec) * 100)) : null;

  var aggTotal = aggDur.forward + aggDur.left + aggDur.right + aggDur.up + aggDur.down + aggDur.no_face + aggDur.unavailable;

  var html = '';
  // Session Summary Cards
  html += '<div class="mon-summary-grid">';
  html += '  <div class="mon-stat-card"><div class="mon-stat-val" style="color:#f8fafc;">' + totalEnrolled + '</div><div class="mon-stat-lbl">Total Enrolled</div></div>';
  html += '  <div class="mon-stat-card"><div class="mon-stat-val" style="color:#10b981;">' + connectedCount + (reconnectingCount > 0 ? '<span style="font-size:12px;color:#fbbf24;"> (+' + reconnectingCount + ')</span>' : '') + '</div><div class="mon-stat-lbl">Connected</div></div>';
  html += '  <div class="mon-stat-card"><div class="mon-stat-val" style="color:#f87171;">' + disconnectedCount + (totalNotJoined > 0 ? '<span style="font-size:11px;color:#64748b;"> / ' + totalNotJoined + ' idle</span>' : '') + '</div><div class="mon-stat-lbl">Disconnected</div></div>';
  html += '  <div class="mon-stat-card"><div class="mon-stat-val" style="color:#38bdf8;">' + camAccessCount + '</div><div class="mon-stat-lbl">Camera Access</div></div>';
  html += '  <div class="mon-stat-card"><div class="mon-stat-val" style="color:#fbbf24;">' + unavailableTrackCount + '</div><div class="mon-stat-lbl">Tracking Unavail.</div></div>';
  html += '  <div class="mon-stat-card"><div class="mon-stat-val" style="color:' + (faceAvailPct === null ? '#94a3b8' : '#34d399') + ';">' + (faceAvailPct === null ? '--' : faceAvailPct + '%') + '</div><div class="mon-stat-lbl">Face Visibility</div></div>';
  html += '</div>';

  // Head-Direction Observations Over Time (Session Aggregate)
  var segDefs = [
    { key: 'forward',     label: 'Looking Forward',      color: '#10b981' },
    { key: 'left',        label: 'Looking Left',         color: '#38bdf8' },
    { key: 'right',       label: 'Looking Right',        color: '#818cf8' },
    { key: 'up',          label: 'Looking Up',           color: '#a78bfa' },
    { key: 'down',        label: 'Looking Down',         color: '#f59e0b' },
    { key: 'no_face',     label: 'No Face Detected',     color: '#f97316' },
    { key: 'unavailable', label: 'Tracking Unavailable', color: '#475569' }
  ];
  html += '<div class="mon-dist-wrap">';
  html += '  <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap;">';
  html += '    <span style="font-size:11.5px;font-weight:700;color:#e2e8f0;"><i class="fa fa-bar-chart" style="color:#38bdf8;margin-right:5px;"></i>Head-Direction Observations Over Session</span>';
  html += '    <span style="font-size:10.5px;color:#94a3b8;">' + (aggTotal > 0 ? ('Cumulative tracked time: ' + _fmtMonitorDur(totalTrackingSec)) : 'Waiting for camera tracking updates') + '</span>';
  html += '  </div>';
  html += '  <div class="mon-dist-bar">';
  if(aggTotal > 0){
    segDefs.forEach(function(seg){
      var pct = (aggDur[seg.key] / aggTotal) * 100;
      if(pct > 0.3){
        html += '<div title="' + seg.label + ': ' + Math.round(pct) + '%" style="width:' + pct.toFixed(1) + '%;background:' + seg.color + ';height:100%;"></div>';
      }
    });
  }
  html += '  </div>';
  html += '  <div class="mon-dist-legend">';
  segDefs.forEach(function(seg){
    var pctTxt = aggTotal > 0 ? Math.round((aggDur[seg.key] / aggTotal) * 100) + '%' : '0%';
    html += '<span><i style="display:inline-block;width:8px;height:8px;border-radius:50%;background:' + seg.color + ';margin-right:4px;"></i>' + seg.label + ': <strong style="color:#f8fafc;">' + pctTxt + '</strong></span>';
  });
  html += '  </div>';
  html += '</div>';

  // Toolbar: Search + Filters + Non-Punitive Teacher Actions
  html += '<div class="mon-toolbar">';
  html += '  <input id="monSearchInput" type="text" class="mon-search" placeholder="Search student name or ID..." value="' + escHtml(_monitorSearchQuery) + '" oninput="setMonitorSearch(this.value)">';
  html += '  <button type="button" class="mon-filter-btn' + (_monitorFilter === 'all' ? ' active' : '') + '" onclick="setMonitorFilter(\'all\')">All (' + allStudents.length + ')</button>';
  html += '  <button type="button" class="mon-filter-btn' + (_monitorFilter === 'connected' ? ' active' : '') + '" onclick="setMonitorFilter(\'connected\')">Connected (' + (connectedCount + reconnectingCount) + ')</button>';
  html += '  <button type="button" class="mon-filter-btn' + (_monitorFilter === 'disconnected' ? ' active' : '') + '" onclick="setMonitorFilter(\'disconnected\')">Offline (' + (disconnectedCount + totalNotJoined) + ')</button>';
  html += '  <button type="button" class="mon-filter-btn' + (_monitorFilter === 'unavailable' ? ' active' : '') + '" onclick="setMonitorFilter(\'unavailable\')">No Tracking (' + unavailableTrackCount + ')</button>';
  html += '</div>';

  html += '<div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px;">';
  html += '  <button type="button" class="btn-lc sm" onclick="nudgeStudents()" style="background:rgba(56,189,248,.16);color:#7dd3fc;font-weight:700;border:1px solid rgba(56,189,248,.35);border-radius:8px;padding:6px 12px;font-size:11.5px;cursor:pointer;display:inline-flex;align-items:center;gap:6px;"><i class="fa fa-bullhorn"></i> Check-In All Students</button>';
  html += '  <button type="button" class="btn-lc sm" onclick="promptClassQuestion()" style="background:rgba(255,255,255,.08);color:#fff;font-weight:600;border:1px solid #475569;border-radius:8px;padding:6px 12px;font-size:11.5px;cursor:pointer;display:inline-flex;align-items:center;gap:6px;"><i class="fa fa-question-circle"></i> Quick Class Question</button>';
  html += '</div>';

  // Filter & Sort: Connected first, Reconnecting second, Disconnected third, Not Joined last; then alphabetical
  var q = _monitorSearchQuery.trim().toLowerCase();
  var orderMap = { connected: 0, reconnecting: 1, disconnected: 2, not_joined: 3 };
  var filtered = allStudents.filter(function(s){
    if(_monitorFilter === 'connected' && s.connectionStatus !== 'connected' && s.connectionStatus !== 'reconnecting') return false;
    if(_monitorFilter === 'disconnected' && s.connectionStatus !== 'disconnected' && s.connectionStatus !== 'not_joined') return false;
    if(_monitorFilter === 'unavailable' && !(s.connectionStatus === 'connected' && (!s.trackingAvailable || s.faceStatus === 'Tracking Unavailable'))) return false;
    if(q){
      var hay = ((s.name || '') + ' ' + (s.code || '') + ' ' + (s.program || '') + ' ' + (s.section || '')).toLowerCase();
      if(hay.indexOf(q) === -1) return false;
    }
    return true;
  }).sort(function(a, b){
    var oa = (orderMap[a.connectionStatus] !== undefined) ? orderMap[a.connectionStatus] : 4;
    var ob = (orderMap[b.connectionStatus] !== undefined) ? orderMap[b.connectionStatus] : 4;
    if(oa !== ob) return oa - ob;
    return (a.name || '').localeCompare(b.name || '');
  });

  if(filtered.length === 0){
    html += '<div style="text-align:center;padding:28px 16px;color:#94a3b8;background:#1e293b;border:1px solid #334155;border-radius:10px;">';
    html += '  <i class="fa fa-users" style="font-size:28px;color:#475569;margin-bottom:8px;display:block;"></i>';
    html += '  <div style="font-size:13.5px;font-weight:700;color:#f1f5f9;">No matching students</div>';
    html += '  <div style="font-size:11.5px;margin-top:4px;">Adjust the search or filter above, or wait for students to connect to the live session.</div>';
    html += '</div>';
  } else {
    html += '<div style="display:flex;flex-direction:column;gap:9px;">';
    filtered.forEach(function(s){
      var init = (s.name || 'S').split(' ').map(function(w){ return w[0] || ''; }).join('').substring(0,2).toUpperCase();
      var profileParts = [];
      if(s.code) profileParts.push(s.code);
      if(s.program) profileParts.push(s.program);
      if(s.year || s.section) profileParts.push(('Yr ' + (s.year || '-') + (s.section ? ' • Sec ' + s.section : '')).trim());
      var profileLine = profileParts.join(' • ') || 'Enrolled Student';

      // Connection badge
      var connCfg = {
        connected:    { lbl: 'Connected',    bg: 'rgba(16,185,129,.18)',  fg: '#34d399', bd: 'rgba(16,185,129,.35)', ic: 'fa-circle' },
        reconnecting: { lbl: 'Reconnecting', bg: 'rgba(245,158,11,.18)',  fg: '#fbbf24', bd: 'rgba(245,158,11,.35)', ic: 'fa-refresh' },
        disconnected: { lbl: 'Disconnected', bg: 'rgba(239,68,68,.18)',   fg: '#f87171', bd: 'rgba(239,68,68,.35)',  ic: 'fa-unlink' },
        not_joined:   { lbl: 'Not Joined',   bg: 'rgba(100,116,139,.18)', fg: '#94a3b8', bd: 'rgba(100,116,139,.35)',ic: 'fa-clock-o' }
      }[s.connectionStatus] || { lbl: 'Offline', bg: 'rgba(100,116,139,.18)', fg: '#94a3b8', bd: 'rgba(100,116,139,.35)', ic: 'fa-circle-o' };

      // Camera badge
      var camCfg = (s.cameraStatus === 'on' && !s.camOff)
        ? { lbl: 'Camera On',  bg: 'rgba(14,165,233,.16)', fg: '#38bdf8', bd: 'rgba(14,165,233,.3)', ic: 'fa-video-camera' }
        : (s.cameraStatus === 'denied'
            ? { lbl: 'Cam Denied', bg: 'rgba(239,68,68,.16)', fg: '#fca5a5', bd: 'rgba(239,68,68,.3)', ic: 'fa-ban' }
            : (s.cameraStatus === 'unavailable'
                ? { lbl: 'Cam Unavail.', bg: 'rgba(245,158,11,.16)', fg: '#fcd34d', bd: 'rgba(245,158,11,.3)', ic: 'fa-exclamation-triangle' }
                : { lbl: 'Camera Off', bg: 'rgba(100,116,139,.16)', fg: '#cbd5e1', bd: 'rgba(100,116,139,.3)', ic: 'fa-eye-slash' }));

      // Face detection status badge
      var faceCfg = (s.faceStatus === 'Face Detected')
        ? { lbl: 'Face Detected', bg: 'rgba(16,185,129,.16)', fg: '#34d399', bd: 'rgba(16,185,129,.3)', ic: 'fa-user-circle-o' }
        : (s.faceStatus === 'No Face Detected'
            ? { lbl: 'No Face Detected', bg: 'rgba(249,115,22,.16)', fg: '#fdba74', bd: 'rgba(249,115,22,.35)', ic: 'fa-user-times' }
            : { lbl: 'Tracking Unavailable', bg: 'rgba(100,116,139,.18)', fg: '#cbd5e1', bd: 'rgba(100,116,139,.35)', ic: 'fa-info-circle' });

      // Head orientation badge
      var headColor = (s.headDirection === 'Looking Forward') ? '#34d399'
        : ((s.headDirection === 'Looking Left' || s.headDirection === 'Looking Right' || s.headDirection === 'Looking Up' || s.headDirection === 'Looking Down') ? '#7dd3fc' : '#94a3b8');

      var trackMins = Math.max(1 / 60, (s.trackingAvailableSec || 0) / 60);
      var changeFreq = (s.trackingAvailableSec >= 10) ? ((s.directionChanges || 0) / trackMins).toFixed(1) + '/min' : '--';
      var availLabel = s.trackingAvailable ? 'Available' : ('Unavailable' + (s.unavailableReason ? ' (' + s.unavailableReason + ')' : ''));

      html += '<div class="mon-stu-card">';
      html += '  <div class="mon-stu-top">';
      html += '    <div style="display:flex;align-items:center;gap:10px;min-width:0;flex:1;">';
      html += '      <div style="width:34px;height:34px;border-radius:50%;background:#334155;color:#e2e8f0;display:flex;align-items:center;justify-content:center;font-size:12px;font-weight:800;flex-shrink:0;">' + escHtml(init) + '</div>';
      html += '      <div style="min-width:0;">';
      html += '        <div style="font-size:13px;font-weight:700;color:#f8fafc;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">' + escHtml(s.name) + '</div>';
      html += '        <div style="font-size:11px;color:#94a3b8;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">' + escHtml(profileLine) + '</div>';
      html += '      </div>';
      html += '    </div>';
      if(s.connectionStatus === 'connected' && s.peerId){
        html += '    <button type="button" onclick="nudgeSingleStudent(\'' + escHtml(s.peerId) + '\')" title="Send a gentle check-in toast to this student" style="background:rgba(56,189,248,.12);color:#bae6fd;border:1px solid rgba(56,189,248,.35);border-radius:7px;padding:5px 10px;font-size:11px;font-weight:700;cursor:pointer;flex-shrink:0;display:inline-flex;align-items:center;gap:5px;"><i class="fa fa-commenting-o"></i> Check-In</button>';
      }
      html += '  </div>';

      // Observable indicator pills
      html += '  <div style="display:flex;flex-wrap:wrap;gap:6px;align-items:center;">';
      html += '    <span class="mon-pill" style="background:' + connCfg.bg + ';color:' + connCfg.fg + ';border-color:' + connCfg.bd + ';"><i class="fa ' + connCfg.ic + '"></i> ' + connCfg.lbl + '</span>';
      html += '    <span class="mon-pill" style="background:' + camCfg.bg + ';color:' + camCfg.fg + ';border-color:' + camCfg.bd + ';"><i class="fa ' + camCfg.ic + '"></i> ' + camCfg.lbl + '</span>';
      html += '    <span class="mon-pill" style="background:' + faceCfg.bg + ';color:' + faceCfg.fg + ';border-color:' + faceCfg.bd + ';"><i class="fa ' + faceCfg.ic + '"></i> ' + faceCfg.lbl + '</span>';
      html += '    <span class="mon-pill" style="background:rgba(15,23,42,.65);color:' + headColor + ';border-color:#334155;"><i class="fa fa-compass"></i> ' + escHtml(s.headDirection || 'Unavailable') + '</span>';
      if(s.multipleFaces){
        html += '    <span class="mon-pill" style="background:rgba(168,85,247,.18);color:#d8b4fe;border-color:rgba(168,85,247,.35);"><i class="fa fa-users"></i> Multiple Faces</span>';
      }
      if(s.connectionStatus === 'connected' && s.tabVisible === false){
        html += '    <span class="mon-pill" style="background:rgba(245,158,11,.15);color:#fcd34d;border-color:rgba(245,158,11,.3);"><i class="fa fa-window-restore"></i> Tab Backgrounded</span>';
      }
      html += '  </div>';

      // Detailed tracking telemetry row
      html += '  <div class="mon-meta-row">';
      html += '    <span>Tracking: <strong>' + escHtml(availLabel) + '</strong></span>';
      html += '    <span>Time Available: <strong>' + _fmtMonitorDur(s.trackingAvailableSec) + '</strong></span>';
      html += '    <span>Direction Changes: <strong>' + (s.directionChanges || 0) + '</strong> (' + changeFreq + ')</span>';
      html += '    <span>Last Update: <strong>' + _fmtMonitorAgo(s.lastTrackingUpdate) + '</strong></span>';
      html += '  </div>';
      html += '</div>';
    });
    html += '</div>';
  }

  body.innerHTML = html;

  if(restoreSearchFocus){
    var inp = document.getElementById('monSearchInput');
    if(inp){
      inp.focus();
      try { inp.setSelectionRange(caretPos, caretPos); } catch(e){}
    }
  }
}

function nudgeSingleStudent(peerId){
  if(!IS_TEACHER) return;
  var dc = dataChannels[peerId];
  if(dc && dc.readyState === 'open'){
    try {
      dc.send(JSON.stringify({type:'nudge'}));
      var stCode = _peerToStudentCode[peerId];
      var rec = stCode ? _studentMonitorByCode[_normMonitorCode(stCode)] : null;
      var stName = (rec && rec.name) ? rec.name : ((_studentInteractions[peerId] && _studentInteractions[peerId].name) ? _studentInteractions[peerId].name : 'student');
      showToast('🔔 Check-in sent to ' + stName + '.', 'blue');
    } catch(e){}
  } else {
    showToast('Cannot send check-in: student DataChannel unavailable.', 'red');
  }
}

function nudgeDistractedStudents(){
  if(!IS_TEACHER) return;
  var count = 0;
  Object.keys(_studentMonitorByCode).forEach(function(k){
    var s = _studentMonitorByCode[k];
    if(s && s.connectionStatus === 'connected' && s.peerId && s.faceStatus !== 'Face Detected'){
      var dc = dataChannels[s.peerId];
      if(dc && dc.readyState === 'open'){
        try { dc.send(JSON.stringify({type:'nudge'})); count++; } catch(e){}
      }
    }
  });
  if(count > 0){
    showToast('🔔 Check-in sent to ' + count + ' student(s).', 'blue');
  } else {
    showToast('All connected students currently have active face visibility.', 'green');
  }
}

function muteAllStudents(){
  if(!IS_TEACHER) return;
  showLiveConfirm({
    type: 'warning',
    icon: 'fa-microphone-slash',
    title: 'Mute All Students?',
    desc: 'This will remotely mute all connected students\' microphones.',
    confirmText: 'Mute All',
    confirmClass: 'lc-dialog-btn-confirm-danger',
    confirmIcon: 'fa-microphone-slash',
    onConfirm: function(done) {
      done();
      var count = 0;
      Object.keys(dataChannels).forEach(function(peerId){
        var dc = dataChannels[peerId];
        if(dc && dc.readyState === 'open'){
          try {
            dc.send(JSON.stringify({type:'force_mute'}));
            count++;
          } catch(e){}
        }
      });
      showToast('Mute signal sent to ' + count + ' student(s).', 'green');
    }
  });
}

function nudgeStudents(){
  if(!IS_TEACHER) return;
  var count = 0;
  Object.keys(dataChannels).forEach(function(peerId){
    var dc = dataChannels[peerId];
    if(dc && dc.readyState === 'open'){
      try { dc.send(JSON.stringify({type:'nudge'})); count++; } catch(e){}
    }
  });
  showToast('🔔 Check-in notification sent to all connected students (' + count + ').', 'blue');
}

function promptClassQuestion(){
  if(!IS_TEACHER) return;
  var q = prompt('Enter a quick question / interaction prompt for the class:');
  if(!q || !q.trim()) return;
  q = q.trim();
  Object.keys(dataChannels).forEach(function(peerId){
    var dc = dataChannels[peerId];
    if(dc && dc.readyState === 'open'){
      try { dc.send(JSON.stringify({type:'question', text:q})); } catch(e){}
    }
  });
  showToast('Question sent to all students.', 'green');
}

/* ── Browser Autoplay Audio Unblocker (Silent & Smooth) ── */
function _unblockAudioOnGesture(){
  document.querySelectorAll('audio.remote-audio').forEach(function(a){
    if(a.paused){
      a.play().catch(function(){});
    }
  });
  document.querySelectorAll('#videoGrid video').forEach(function(v){
    if(v.srcObject && v.paused){
      v.play().catch(function(){});
    }
  });
  if(typeof _audioCtx !== 'undefined' && _audioCtx && _audioCtx.state === 'suspended'){
    _audioCtx.resume().catch(function(){});
  }
}
window.addEventListener('click', _unblockAudioOnGesture, {passive: true});
window.addEventListener('touchstart', _unblockAudioOnGesture, {passive: true});
window.addEventListener('keydown', _unblockAudioOnGesture, {passive: true});

/* ── Microphone health monitor: detect device disconnection or track ended ── */
function _watchMicrophoneTrack(stream){
  if(!stream) return;
  var tracks = stream.getAudioTracks();
  tracks.forEach(function(track){
    try { track.contentHint = 'speech'; } catch(e){}
    track.addEventListener('ended', function(){
      micOn = false;
      var icon = document.getElementById('micIcon');
      var btn = document.getElementById('btnMic');
      var badge = document.getElementById('micoff_local');
      if(icon) icon.className = 'fa fa-microphone-slash';
      if(btn) btn.className = 'ctrl-btn';
      if(badge) badge.classList.add('show');
      _peerMediaStates['local'] = _peerMediaStates['local'] || {};
      _peerMediaStates['local'].mic = false;
      broadcastMicState(false);
      _isLocalSpeaking = false;
      if(typeof setPeerSpeakingState === 'function') setPeerSpeakingState('local', false);
      if(typeof _broadcastSpeakingState === 'function') _broadcastSpeakingState(false);
      showToast('Microphone disconnected.', 'red');
    });
  });
}

/* ── Camera health monitor: detect webcam disconnection or track ended ── */
function _watchCameraTrack(stream){
  if(!stream) return;
  var tracks = stream.getVideoTracks();
  tracks.forEach(function(track){
    track.addEventListener('ended', function(){
      if(!inCall || !camOn) return;
      navigator.mediaDevices.getUserMedia({ video: { facingMode: 'user' }, audio: false }).then(function(fresh){
        var newTrack = fresh.getVideoTracks()[0];
        if(!newTrack || !myStream || !camOn){
          fresh.getTracks().forEach(function(t){ t.stop(); });
          return;
        }
        myStream.getVideoTracks().forEach(function(old){ try { myStream.removeTrack(old); } catch(e){} });
        myStream.addTrack(newTrack);
        _watchCameraTrack(myStream);
        var localVid = document.querySelector('#tile_local video');
        if(localVid){ localVid.srcObject = myStream; localVid.play().catch(function(){}); }
        setPeerCamState('local', true);
        var isPresenting = (typeof isCurrentUserPresenter === 'function' && isCurrentUserPresenter()) ||
                           (screenOn && screenStream) ||
                           (pptState && pptState.active && pptState.isPresenter);
        Object.values(peers).forEach(function(call){
          if(!call || !call.peerConnection) return;
          try {
            if(!isPresenting){
              var vs = call.peerConnection.getSenders().find(function(s){ return s.track && s.track.kind === 'video'; });
              if(vs) vs.replaceTrack(newTrack).catch(function(){});
            } else {
              _applyScreenTrackToPeer(call);
            }
          } catch(e){}
        });
      }).catch(function(){
        camOn = false;
        var icon = document.getElementById('camIcon');
        var btn = document.getElementById('btnCam');
        if(icon) icon.className = 'fa fa-ban';
        if(btn) btn.className = 'ctrl-btn';
        setPeerCamState('local', false);
        _peerMediaStates['local'] = _peerMediaStates['local'] || {};
        _peerMediaStates['local'].cam = false;
        stopFaceDetection(false);
        _cameraPermissionState = 'unavailable';
        _lastFaceDetected = false;
        _faceReason = 'Camera Disconnected';
        if(typeof _updateStudentTrackingPill === 'function') _updateStudentTrackingPill();
        if(typeof _broadcastEngagement === 'function') _broadcastEngagement(true);
        var camMsg = JSON.stringify({type:'cam', on:false, code:MY_CODE, name:MY_NAME});
        var syncMsg = JSON.stringify({type:'sync_media', cam:false, mic:micOn, code:MY_CODE, name:MY_NAME});
        Object.keys(dataChannels).forEach(function(pid){
          var dc = dataChannels[pid];
          if(dc && dc.readyState === 'open'){
            try { dc.send(camMsg); dc.send(syncMsg); } catch(e){}
          }
        });
        showToast('Camera disconnected.', 'red');
      });
    });
  });
}

function toggleMic(){
  if(!myStream) return;
  var aTracks = myStream.getAudioTracks();

  if(!micOn && aTracks.length === 0){
    // Dynamic mic request if stream had no audio track
    var aConstraints = (typeof AUDIO_CONSTRAINTS !== 'undefined') ? AUDIO_CONSTRAINTS : true;
    navigator.mediaDevices.getUserMedia({ audio: aConstraints }).then(function(newStream){
      var newTrack = newStream.getAudioTracks()[0];
      if(newTrack){
        myStream.addTrack(newTrack);
        _watchMicrophoneTrack(myStream);
        if(typeof _initLocalAudioAnalysis === 'function') _initLocalAudioAnalysis(myStream);
        Object.values(peers).forEach(function(call){
          if(call && call.peerConnection){
            try {
              var senders = call.peerConnection.getSenders();
              var as = senders.find(function(s){ return s.track && s.track.kind === 'audio'; });
              if(as){
                as.replaceTrack(newTrack).catch(function(){});
              } else if(call.peerConnection.addTrack){
                call.peerConnection.addTrack(newTrack, myStream);
              }
            } catch(e){}
          }
        });
        micOn = true;
        _updateLocalMicUI();
      }
    }).catch(function(err){
      console.warn('[dynamic mic request failed]', err);
      showToast('Microphone access denied or unavailable', 'red');
      micOn = false;
      _updateLocalMicUI();
    });
    return;
  }

  micOn = !micOn;
  aTracks.forEach(function(t){ t.enabled = micOn; });
  _updateLocalMicUI();
}

function _updateLocalMicUI(){
  var icon = document.getElementById('micIcon');
  if(icon) icon.className = micOn ? 'fa fa-microphone' : 'fa fa-microphone-slash';
  var btn = document.getElementById('btnMic');
  if(btn) btn.className = micOn ? 'ctrl-btn on' : 'ctrl-btn';
  var badge = document.getElementById('micoff_local');
  if(badge) badge.classList.toggle('show', !micOn);

  if(!micOn){
    _isLocalSpeaking = false;
    if(typeof setPeerSpeakingState === 'function') setPeerSpeakingState('local', false);
    if(typeof _broadcastSpeakingState === 'function') _broadcastSpeakingState(false);
  }

  _peerMediaStates['local'] = _peerMediaStates['local'] || {};
  _peerMediaStates['local'].mic = micOn;

  broadcastMicState(micOn);

  // Fast database fallback sync
  if(currentSessionId){
    $.post('live_handler.php', {
      action: 'peer_heartbeat',
      session_id: currentSessionId,
      is_video_on: camOn ? 1 : 0,
      is_audio_on: micOn ? 1 : 0
    });
  }
}

function toggleCam(){
  if(!myStream) return;
  camOn = !camOn;
  var vTracks = myStream.getVideoTracks();

  var isPresenting = (typeof isCurrentUserPresenter === 'function' && isCurrentUserPresenter()) ||
                     (screenOn && screenStream) ||
                     (pptState && pptState.active && pptState.isPresenter);

  if(camOn && vTracks.length === 0){
    // Dynamic camera request if stream was audio-only
    navigator.mediaDevices.getUserMedia({
      video: _getInitialVideoConstraints()
    }).then(function(newStream){
      var newTrack = newStream.getVideoTracks()[0];
      if(newTrack){
        myStream.addTrack(newTrack);
        _watchCameraTrack(myStream);
        var localVid = document.querySelector('#tile_local video');
        if(localVid){
          localVid.srcObject = myStream;
          localVid.play().catch(function(){});
        }
        if(!isPresenting){
          Object.values(peers).forEach(function(call){
            if(call && call.peerConnection){
              try {
                var senders = call.peerConnection.getSenders();
                var vs = senders.find(function(s){ return s.track && s.track.kind === 'video'; });
                if(vs){
                  vs.replaceTrack(newTrack).catch(function(){});
                } else if(call.peerConnection.addTrack){
                  call.peerConnection.addTrack(newTrack, myStream);
                }
              } catch(e){}
            }
          });
        } else {
          // If presenting, keep presentation track on WebRTC senders
          Object.values(peers).forEach(function(call){
            _applyScreenTrackToPeer(call);
          });
          if(typeof _pumpPptStreamFrames === 'function') _pumpPptStreamFrames(5);
        }
        _cameraPermissionState = 'granted';
        _updateLocalCamUI();
      }
    }).catch(function(err){
      console.warn('[dynamic cam request failed]', err);
      camOn = false;
      if (err && (err.name === 'NotAllowedError' || err.name === 'PermissionDeniedError')) {
        _cameraPermissionState = 'denied';
        showToast('Camera permission denied. Allow camera access in browser settings to enable video & face tracking.', 'yellow');
      } else {
        _cameraPermissionState = 'unavailable';
        showToast('Camera could not be started. Check if another app is using your webcam.', 'yellow');
      }
      _updateLocalCamUI();
    });
  } else {
    vTracks.forEach(function(t){ t.enabled = camOn; });
    if(camOn && vTracks.length > 0){
      var activeTrack = vTracks[0];
      if(!isPresenting){
        // Wake up encoder and push immediate keyframes across all peer connections
        Object.values(peers).forEach(function(call){
          if(call && call.peerConnection){
            try {
              var senders = call.peerConnection.getSenders();
              var vs = senders.find(function(s){ return s.track && s.track.kind === 'video'; });
              if(vs){
                vs.replaceTrack(activeTrack).catch(function(){});
              }
            } catch(e){}
          }
        });
      } else {
        // While presenting, keep the presentation track on peer senders
        Object.values(peers).forEach(function(call){
          _applyScreenTrackToPeer(call);
        });
        if(typeof _pumpPptStreamFrames === 'function') _pumpPptStreamFrames(5);
      }
    } else if(!camOn && isPresenting){
      // When camera turned OFF during presentation, ensure presentation track is still pumping
      Object.values(peers).forEach(function(call){
        _applyScreenTrackToPeer(call);
      });
      if(typeof _pumpPptStreamFrames === 'function') _pumpPptStreamFrames(5);
    }
    _updateLocalCamUI();
  }
}

function _updateLocalCamUI(){
  var icon = document.getElementById('camIcon');
  if(icon) icon.className = camOn ? 'fa fa-video-camera' : 'fa fa-ban';
  var btn = document.getElementById('btnCam');
  if(btn) btn.className = camOn ? 'ctrl-btn on' : 'ctrl-btn';

  if (camOn) {
    startFaceDetection();
  } else {
    stopFaceDetection();
    _lastFaceDetected = false;
    _faceReason = 'Cam Off';
  }

  // Update own local tile avatar/video visibility
  setPeerCamState('local', camOn);

  _peerMediaStates['local'] = _peerMediaStates['local'] || {};
  _peerMediaStates['local'].cam = camOn;

  // Broadcast cam state to ALL peers via DataChannel
  var camMsg = JSON.stringify({type:'cam', on:camOn, name:MY_NAME});
  var syncMsg = JSON.stringify({type:'sync_media', cam:camOn, mic:micOn, name:MY_NAME});
  var attMsg = JSON.stringify({type:'attention', focused:camOn, camOff:!camOn, name:MY_NAME});
  Object.keys(dataChannels).forEach(function(peerId){
    var dc = dataChannels[peerId];
    if(dc && dc.readyState === 'open'){
      try {
        dc.send(camMsg);
        dc.send(syncMsg);
        dc.send(attMsg);
      } catch(e){}
    }
  });

  // Fast database fallback sync (guarantees remote visibility even if DataChannel is delayed/blocked)
  if(currentSessionId){
    $.post('live_handler.php', {
      action: 'peer_heartbeat',
      session_id: currentSessionId,
      is_video_on: camOn ? 1 : 0,
      is_audio_on: micOn ? 1 : 0
    });
  }
}

// Global keyboard shortcuts for M (toggle mic) and C (toggle cam) during active online class
window.addEventListener('keydown', function(e){
  if(!inCall) return;
  var tag = (e.target && e.target.tagName) ? e.target.tagName.toUpperCase() : '';
  if(tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || (e.target && e.target.isContentEditable)) return;
  if(e.ctrlKey || e.metaKey || e.altKey) return;
  if(e.key === 'm' || e.key === 'M'){
    e.preventDefault();
    toggleMic();
  } else if(e.key === 'c' || e.key === 'C'){
    e.preventDefault();
    toggleCam();
  }
});

/* ── Floating Screen Share Badge Helper ── */
function showSharingBadge(title) {
  removeSharingBadge();
  var badge = document.createElement('div');
  badge.id = 'sharingFloatingBadge';
  badge.className = 'sharing-floating-badge';
  badge.title = 'Click to Stop Presenting (' + escHtml(title || 'Sharing') + ')';
  badge.innerHTML = '<span class="pulse-dot"></span>'
                  + '<i class="fa fa-stop" style="color:#ef4444;font-size:11px;"></i>'
                  + '<span>Stop</span>';
  badge.onclick = function() {
    if(pptState && pptState.active){
      stopPptPresentation();
    } else {
      stopScreen();
    }
  };
  document.body.appendChild(badge);
}

function removeSharingBadge() {
  var existing = document.getElementById('sharingFloatingBadge');
  if(existing) existing.remove();
}

function toggleScreen(){
  if(!screenOn){
    navigator.mediaDevices.getDisplayMedia({
      video: {
        displaySurface: { ideal: 'monitor' },
        width: { ideal: 1280, max: 1920 },
        height: { ideal: 720, max: 1080 },
        frameRate: { ideal: 24, max: 30 },
        cursor: 'motion'
      },
      audio: true
    }).then(function(stream){
      /* Optimize for razor-sharp presentation text, slides, and diagrams */
      try {
        var _screenTrack = stream.getVideoTracks()[0];
        if(_screenTrack && _screenTrack.contentHint !== undefined) _screenTrack.contentHint = 'detail';
      } catch(e) {}
      screenStream = stream;
      screenOn = true;
      var bScr = document.getElementById('btnScreen'); if(bScr) bScr.className = 'ctrl-btn on';
      var sIco = document.getElementById('screenIcon'); if(sIco) sIco.className = 'fa fa-desktop';

      showSharingBadge('Sharing Screen');

      var grid = document.getElementById('videoGrid');
      var tile = document.createElement('div');
      tile.className = 'video-tile screen-tile';
      tile.id = 'tile_screen';

      var vid = document.createElement('video');
      vid.setAttribute('autoplay', '');
      vid.setAttribute('playsinline', '');
      vid.setAttribute('muted', '');
      vid.muted = true;
      vid.style.display = 'none';
      tile.appendChild(vid);

      var placeholder = document.createElement('div');
      placeholder.style.cssText = 'display:flex;flex-direction:column;align-items:center;justify-content:center;height:100%;width:100%;background:#0b0f19;color:#fff;gap:12px;padding:20px;text-align:center;position:absolute;inset:0;z-index:2;';
      placeholder.innerHTML = '<div style="width:48px;height:48px;border-radius:50%;background:rgba(56,189,248,.12);display:flex;align-items:center;justify-content:center;color:#38bdf8;font-size:20px;margin-bottom:4px;"><i class="fa fa-desktop"></i></div>'
                            + '<h4 style="margin:0;font-size:14px;font-weight:700;">You are presenting to everyone</h4>'
                            + '<p style="margin:0;font-size:11px;color:#94a3b8;max-width:260px;line-height:1.4;">To prevent an infinite screen loop, your own preview is hidden here. All other participants can see your screen in crystal-clear quality.</p>'
                            + '<button class="btn-lc red sm" onclick="stopScreen()" style="margin-top:6px;padding:5px 12px;font-size:11px;border-radius:6px;font-weight:600;"><i class="fa fa-stop"></i> Stop Presenting</button>';
      tile.appendChild(placeholder);

      grid.insertBefore(tile, grid.firstChild);
      grid.classList.add('screen-mode');
      updateGrid();

      vid.srcObject = stream;
      vid.play().catch(function(){});

      var screenTrack = stream.getVideoTracks()[0];
      if(screenTrack){
        try{ screenTrack.contentHint = 'detail'; }catch(e){}
        try{ screenTrack.applyConstraints({width:{ideal:1280,max:1920},height:{ideal:720,max:1080},frameRate:{ideal:24,max:30}}); }catch(e){}
      }
      var screenAudioTrack = stream.getAudioTracks()[0];
      Object.values(peers).forEach(function(call){
        var sender = call.peerConnection.getSenders().find(function(s){ return s.track && s.track.kind === 'video'; });
        if(sender){
          sender.replaceTrack(screenTrack).then(function(){ return _applyQualityToPeer(call.peerConnection, null, true); }).catch(function(e){ console.warn('[screen replaceTrack]', e); });
        }
        if(screenAudioTrack && call.peerConnection && call.peerConnection.addTrack){
          try {
            var audioSender = call.peerConnection.getSenders().find(function(s){ return s.track && s.track.kind === 'audio'; });
            if(!audioSender){ call.peerConnection.addTrack(screenAudioTrack, stream); }
          } catch(e){}
        }
      });
      screenTrack.onended = function(){ stopScreen(); };
      _applyQualityToPeers(_qualityTier);

      Object.keys(dataChannels).forEach(function(peerId){
        var dc = dataChannels[peerId];
        if(dc && dc.readyState === 'open'){
          try { dc.send(JSON.stringify({type:'screen', sharing:true, name:MY_NAME})); } catch(e){}
        }
      });
    }).catch(function(e){
      screenOn = false;
      if(e && (e.name === 'NotAllowedError' || e.name === 'AbortError')){
        showToast('Screen sharing cancelled', 'blue');
      } else {
        console.warn('[screen share]', e);
      }
    });
  } else {
    stopScreen();
  }
}

function stopScreen(){
  removeSharingBadge();
  if(screenStream) _recOnBorrowedSourceEnding(screenStream);

  if(screenStream){
    screenStream.getTracks().forEach(function(t){ t.stop(); });
    screenStream = null;
  }
  screenOn = false;
  var bScr = document.getElementById('btnScreen'); if(bScr) bScr.className = 'ctrl-btn';
  var sIco = document.getElementById('screenIcon'); if(sIco) sIco.className = 'fa fa-desktop';
  var btnPpt = document.getElementById('btnPpt'); if(btnPpt) btnPpt.className = 'ctrl-btn';

  var screenTile = document.getElementById('tile_screen');
  if(screenTile) screenTile.remove();

  var pptTile = document.getElementById('tile_ppt');
  if(pptTile) pptTile.remove();
  var wasPpt = !!(pptState.active || pptCanvasStream);
  pptState.active = false;
  pptState.pdfDoc = null;
  pptState.slides = [];
  pptState.isPresenter = false;
  if(_pptKeepaliveInterval){
    clearInterval(_pptKeepaliveInterval);
    _pptKeepaliveInterval = null;
  }
  if(pptCanvasStream){
    try { pptCanvasStream.getTracks().forEach(function(t){ t.stop(); }); } catch(e){}
    pptCanvasStream = null;
  }
  if(window._pptKeyHandler){
    document.removeEventListener('keydown', window._pptKeyHandler);
    window._pptKeyHandler = null;
  }
  if(window._pptResizeObs){
    try { window._pptResizeObs.disconnect(); } catch(e){}
    window._pptResizeObs = null;
  }
  if(window._pptResizeTimer){
    clearTimeout(window._pptResizeTimer);
    window._pptResizeTimer = null;
  }
  var sCanvas = document.getElementById('pptStreamingCanvas');
  if(sCanvas) sCanvas.remove();

  var grid = document.getElementById('videoGrid');
  if(grid) _unpackScreenGrid(grid);

  if(myStream){
    var camTrack = myStream.getVideoTracks()[0];
    if(camTrack){
      Object.values(peers).forEach(function(call){
        if(!call || !call.peerConnection) return;
        var sender = call.peerConnection.getSenders().find(function(s){
          return s.track && s.track.kind === 'video';
        });
        if(!sender) return;
        if(sender.track !== camTrack){
          sender.replaceTrack(camTrack).then(function(){ return _applyQualityToPeer(call.peerConnection, null, true); }).catch(function(e){ console.warn('[stopScreen replaceTrack]', e); });
        }
      });
    }
  }

  /* Broadcast screen sharing stop state */
  _broadcastPresenterLock(false);
  _applyQualityToPeers();

  Object.keys(dataChannels).forEach(function(peerId){
    var dc = dataChannels[peerId];
    if(dc && dc.readyState === 'open'){
      try { dc.send(JSON.stringify({type:'screen', sharing:false})); } catch(e){}
      if(wasPpt){ try { dc.send(JSON.stringify({type:'ppt_slide', sharing:false})); } catch(e){} }
    }
  });

  updateGrid();
  try { window.focus(); } catch(e){}
  showToast('Returned to Live Class view', 'green');
}

/* ── BUG 11 FIX: when a new peer joins while screen share or presentation is active,
   send them the presentation / screen track immediately instead of the camera track ── */
function _applyScreenTrackToPeer(call){
  if(!call || !call.peerConnection) return;
  var trackToSend = null;
  if(screenOn && screenStream && screenStream.getVideoTracks().length > 0){
    trackToSend = screenStream.getVideoTracks()[0];
  } else if(pptState.active && pptState.isPresenter && pptCanvasStream && pptCanvasStream.getVideoTracks().length > 0){
    trackToSend = pptCanvasStream.getVideoTracks()[0];
  }
  if(!trackToSend) return;

  var pc = call.peerConnection;
  var sender = null;
  if(pc.getSenders){
    var senders = pc.getSenders();
    sender = senders.find(function(s){ return s.track && s.track.kind === 'video'; });
    if(!sender){
      sender = senders.find(function(s){ return !s.track || s.track.kind !== 'audio'; });
    }
  }
  if(!sender && pc.getTransceivers){
    var trans = pc.getTransceivers().find(function(t){
      return (t.sender && t.sender.track && t.sender.track.kind === 'video') ||
             (t.receiver && t.receiver.track && t.receiver.track.kind === 'video');
    });
    if(trans && trans.sender) sender = trans.sender;
  }
  if(sender && sender.track !== trackToSend){
    sender.replaceTrack(trackToSend).then(function(){
      if(typeof _applyQualityToPeer === 'function') _applyQualityToPeer(pc, null, true);
    }).catch(function(e){ console.warn('[_applyScreenTrackToPeer]', e); });
  } else if(!sender && pc.addTrack){
    try {
      pc.addTrack(trackToSend, (screenStream || pptCanvasStream));
    } catch(e){}
  }
}

/* ── PowerPoint / Presentation Lock & Broadcast Helpers ── */
function _broadcastPresenterLock(active, title){
  if(active){
    currentPresenter = {
      peerId: MY_PEER_ID,
      name: MY_NAME,
      isTeacher: IS_TEACHER,
      title: title || 'Presentation'
    };
  } else {
    if(currentPresenter && currentPresenter.peerId === MY_PEER_ID){
      currentPresenter = null;
    }
  }

  var payload = {
    type: 'presenter_lock',
    active: !!active,
    peerId: active ? MY_PEER_ID : null,
    name: active ? MY_NAME : null,
    isTeacher: active ? IS_TEACHER : false,
    title: title || 'Presentation'
  };

  Object.keys(dataChannels).forEach(function(peerId){
    var dc = dataChannels[peerId];
    if(dc && dc.readyState === 'open'){
      try { dc.send(JSON.stringify(payload)); } catch(e){}
    }
  });

  /* Durable server-side presenter state for late join / packet-loss recovery */
  if(currentSessionId){
    $.post('live_handler.php', {
      action:'set_presenter', session_id:currentSessionId,
      is_presenting: active ? 1 : 0,
      presenting_title: active ? (title || 'Presentation') : ''
    }).fail(function(){ console.warn('[presenter state sync] failed'); });
  }

  _updatePresenterLockUI();
}

function _updatePresenterLockUI(){
  var btnPpt = document.getElementById('btnPpt');
  if(!btnPpt) return;

  if(currentPresenter && currentPresenter.peerId !== MY_PEER_ID){
    btnPpt.classList.add('ppt-locked');
    btnPpt.title = 'Presentation in use by ' + currentPresenter.name + ' (Locked)';
  } else {
    btnPpt.classList.remove('ppt-locked');
    btnPpt.title = 'PowerPoint & Presentation';
  }
}

/* ── PowerPoint / Presentation Share & Sync ── */
var CLASS_MODULES = <?php echo json_encode($pptModules); ?>;
var pptState = { active: false, title: '', currentSlide: 1, totalSlides: 1, pdfDoc: null, isPresenter: false };

function openPptModal() {
  // Lock Check: If someone else is presenting, prevent other students from presenting
  if (currentPresenter && currentPresenter.peerId !== MY_PEER_ID) {
    if (!IS_TEACHER) {
      showToast('🔒 ' + currentPresenter.name + ' is currently presenting. Please wait until they finish.', 'blue');
      return;
    }
  }

  var bannerEl = document.getElementById('pptLockBanner');
  if (!bannerEl) {
    bannerEl = document.createElement('div');
    bannerEl.id = 'pptLockBanner';
    var modalBody = document.querySelector('#pptModal .lc-modal-body');
    if (modalBody) modalBody.insertBefore(bannerEl, modalBody.firstChild);
  }

  if (currentPresenter && currentPresenter.peerId !== MY_PEER_ID && IS_TEACHER) {
    bannerEl.style.display = 'flex';
    bannerEl.style.cssText = 'background:rgba(249,115,22,.15);border:1px solid #f97316;color:#fdba74;padding:10px 14px;border-radius:10px;font-size:12px;margin-bottom:14px;display:flex;align-items:center;gap:8px;';
    bannerEl.innerHTML = '<i class="fa fa-info-circle" style="font-size:16px;color:#f97316;flex-shrink:0;"></i> <div><strong>' + escHtml(currentPresenter.name) + '</strong> is currently presenting. As Teacher, starting a presentation will take over the presentation screen.</div>';
  } else {
    bannerEl.style.display = 'none';
  }

  var listEl = document.getElementById('pptMaterialsList');
  if(listEl) {
    if(!CLASS_MODULES || CLASS_MODULES.length === 0) {
      listEl.innerHTML = '<div style="padding:16px;text-align:center;color:#94a3b8;font-size:12px;"><i class="fa fa-info-circle"></i> No uploaded modules for this class yet. Upload PowerPoint or PDF materials in Class View.</div>';
    } else {
      var html = '';
      CLASS_MODULES.forEach(function(m) {
        var fname = m.filename || m.file_name || '';
        var isPdf = fname.toLowerCase().endsWith('.pdf');
        var fileUrl = 'uploads/modules/' + fname;
        html += '<div style="display:flex;align-items:center;justify-content:space-between;padding:8px 12px;border-bottom:1px solid #334155;gap:10px;">'
          + '<div style="display:flex;align-items:center;gap:8px;min-width:0;">'
          + '<i class="fa ' + (isPdf ? 'fa-file-pdf-o' : 'fa-file-powerpoint-o') + '" style="color:' + (isPdf ? '#ef4444' : '#ea580c') + ';font-size:16px;"></i>'
          + '<div style="font-size:12px;color:#f8fafc;font-weight:600;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">' + escHtml(m.title || m.original_name) + '</div>'
          + '</div>'
          + '<button class="btn-lc accent sm" onclick="closeModal(\'pptModal\'); startPptFromUrl(\'' + escHtml(fileUrl) + '\', \'' + escHtml(m.title || m.original_name) + '\')" style="background:linear-gradient(135deg,#0284c7,#0369a1);border:none;">'
          + '<i class="fa fa-play"></i> Present'
          + '</button>'
          + '</div>';
      });
      listEl.innerHTML = html;
    }
  }
  openModal('pptModal');
}

function launchPowerPointScreenShare() {
  if (currentPresenter && currentPresenter.peerId !== MY_PEER_ID && !IS_TEACHER) {
    showToast('🔒 ' + currentPresenter.name + ' is currently presenting. Please wait until they finish.', 'blue');
    return;
  }

  if(navigator.mediaDevices && navigator.mediaDevices.getDisplayMedia) {
    var displayOptions = {
      video: {
        /* Monitor capture is intentional: viewers follow whatever the presenter
           is currently showing on the selected monitor (PowerPoint, WPS, browser, etc.). */
        displaySurface: { ideal: 'monitor' },
        width: { ideal: 1280, max: 1920 },
        height: { ideal: 720, max: 1080 },
        frameRate: { ideal: 24, max: 30 },
        cursor: 'motion'
      },
      audio: true
    };
    var captureController = null;
    try {
      if(window.CaptureController){
        captureController = new CaptureController();
        displayOptions.controller = captureController;
      }
    } catch(e){ captureController = null; }
    navigator.mediaDevices.getDisplayMedia(displayOptions).then(function(stream){
      if(captureController && typeof captureController.setFocusBehavior === 'function'){
        try { captureController.setFocusBehavior('focus-captured-surface'); } catch(e) {}
      }
      try {
        var _screenTrack = stream.getVideoTracks()[0];
        if(_screenTrack && _screenTrack.contentHint !== undefined) _screenTrack.contentHint = 'detail';
      } catch(e) {}
      screenStream = stream;
      screenOn = true;
      var bScr = document.getElementById('btnScreen'); if(bScr) bScr.className = 'ctrl-btn on';
      var bPpt = document.getElementById('btnPpt'); if(bPpt) bPpt.className = 'ctrl-btn on';

      _broadcastPresenterLock(true, 'Follow Presenter — Monitor');
      showSharingBadge('Follow Presenter — Monitor');

      var grid = document.getElementById('videoGrid');
      var tile = document.createElement('div');
      tile.className = 'video-tile screen-tile';
      tile.id = 'tile_screen';

      var vid = document.createElement('video');
      vid.setAttribute('autoplay', '');
      vid.setAttribute('playsinline', '');
      vid.setAttribute('muted', '');
      vid.muted = true;
      vid.style.display = 'none';
      vid.style.objectFit = 'contain';
      vid.style.background = '#050811';
      tile.appendChild(vid);

      var placeholder = document.createElement('div');
      placeholder.style.cssText = 'display:flex;flex-direction:column;align-items:center;justify-content:center;height:100%;width:100%;background:radial-gradient(ellipse at center, #0f172a 0%, #050811 100%);color:#fff;gap:12px;padding:20px;text-align:center;position:absolute;inset:0;z-index:2;';
      placeholder.innerHTML = '<div style="width:52px;height:52px;border-radius:50%;background:rgba(249,115,22,.15);border:1px solid rgba(249,115,22,.3);display:flex;align-items:center;justify-content:center;color:#fb923c;font-size:22px;"><i class="fa fa-file-powerpoint-o"></i></div>'
                            + '<h4 style="margin:0;font-size:15px;font-weight:700;color:#f8fafc;">Presenting Follow Presenter / Entire Monitor</h4>'
                            + '<p style="margin:0;font-size:12px;color:#94a3b8;max-width:320px;line-height:1.5;">Local preview is paused to save GPU resources and prevent recursive screen lag. All students receive the selected monitor in razor-sharp 1080p presentation quality.</p>'
                            + '<div style="display:flex;gap:8px;margin-top:6px;">'
                            + '<button type="button" class="btn-lc red sm" onclick="stopScreen()" style="padding:6px 14px;font-size:12px;border-radius:8px;font-weight:600;"><i class="fa fa-stop"></i> Stop Presenting</button>'
                            + '</div>';
      tile.appendChild(placeholder);

      var monitor = document.createElement('div');
      monitor.style.cssText = 'position:absolute;left:10px;right:10px;bottom:10px;z-index:12;display:flex;align-items:center;justify-content:space-between;gap:8px;padding:8px 10px;border-radius:12px;background:rgba(8,13,24,.80);backdrop-filter:blur(12px);border:1px solid rgba(255,255,255,.10);color:#fff;';
      monitor.innerHTML = '<div style="display:flex;align-items:center;gap:7px;min-width:0;">'
                       + '<span style="width:8px;height:8px;border-radius:50%;background:#22c55e;box-shadow:0 0 8px rgba(34,197,94,.8);flex:none;"></span>'
                       + '<span style="font-size:11px;font-weight:700;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">Follow Presenter — Monitor Active</span></div>'
                       + '<div style="display:flex;gap:5px;align-items:center;">'
                       + '<button type="button" class="ppt-fs-btn" id="pptPipBtn" title="Picture-in-Picture"><i class="fa fa-external-link-square"></i> PiP</button>'
                       + '<button type="button" class="ppt-stop-btn" onclick="stopScreen()"><i class="fa fa-stop"></i> Stop</button>'
                       + '</div>';
      tile.appendChild(monitor);

      var pipBtn = monitor.querySelector('#pptPipBtn');
      if(pipBtn){
        pipBtn.onclick = function(e){
          e.stopPropagation();
          if(document.pictureInPictureElement){
            document.exitPictureInPicture().catch(function(){});
          } else if(document.pictureInPictureEnabled && vid.requestPictureInPicture){
            vid.requestPictureInPicture().catch(function(){ showToast('Picture-in-Picture is not available here.', 'blue'); });
          } else {
            showToast('Picture-in-Picture is not supported by this browser.', 'blue');
          }
        };
      }

      grid.insertBefore(tile, grid.firstChild);
      grid.classList.add('screen-mode');

      vid.srcObject = stream;
      vid.play().catch(function(){});

      var screenTrack = stream.getVideoTracks()[0];
      if(screenTrack){
        try{ screenTrack.contentHint = 'detail'; }catch(e){}
        try{ screenTrack.applyConstraints({width:{ideal:1280,max:1920},height:{ideal:720,max:1080},frameRate:{ideal:24,max:30}}); }catch(e){}
      }
      var screenAudioTrack = stream.getAudioTracks()[0];
      Object.values(peers).forEach(function(call){
        var sender = call.peerConnection.getSenders().find(function(s){ return s.track && s.track.kind === 'video'; });
        if(sender){
          sender.replaceTrack(screenTrack).then(function(){ return _applyQualityToPeer(call.peerConnection, null, true); }).catch(function(e){ console.warn('[screen replaceTrack]', e); });
        }
        if(screenAudioTrack && call.peerConnection && call.peerConnection.addTrack){
          try {
            var audioSender = call.peerConnection.getSenders().find(function(s){ return s.track && s.track.kind === 'audio'; });
            if(!audioSender){ call.peerConnection.addTrack(screenAudioTrack, stream); }
          } catch(e){}
        }
      });
      screenTrack.onended = function(){ stopScreen(); };
      _applyQualityToPeers(_qualityTier);

      Object.keys(dataChannels).forEach(function(peerId){
        var dc = dataChannels[peerId];
        if(dc && dc.readyState === 'open'){
          try { dc.send(JSON.stringify({type:'screen', sharing:true, name:MY_NAME + ' (PowerPoint)'})); } catch(e){}
        }
      });
    }).catch(function(e){
      screenOn = false;
      if(e && (e.name === 'NotAllowedError' || e.name === 'AbortError')){
        showToast('Presentation cancelled', 'blue');
      } else {
        console.warn('[ppt screen share]', e);
      }
    });
  } else {
    alert('Screen sharing is not supported on this device/browser.');
  }
}

function isCurrentUserPresenter() {
  if (screenOn && screenStream) return true;
  if (pptState && pptState.active && pptState.isPresenter) return true;
  if (currentPresenter && currentPresenter.peerId === MY_PEER_ID) return true;
  return false;
}

function openPresentationFilePicker() {
  if (currentPresenter && currentPresenter.peerId !== MY_PEER_ID && !IS_TEACHER) {
    showToast('🔒 ' + currentPresenter.name + ' is currently presenting. Only one presentation can run at a time.', 'blue');
    return;
  }
  var input = document.getElementById('pptFileInput');
  if(input){
    input.value = '';
    input.click();
  }
}

function handleLocalPptSelect(input) {
  if(!input.files || !input.files.length) return;
  if(currentPresenter && currentPresenter.peerId !== MY_PEER_ID && !IS_TEACHER){
    showToast('🔒 ' + currentPresenter.name + ' is currently presenting. Please wait until they finish.', 'blue');
    return;
  }
  var file = input.files[0];
  closeModal('pptModal');
  var fileName = file.name.toLowerCase();

  showToast('Loading presentation: ' + file.name + '...', 'blue');

  if(fileName.endsWith('.pdf')) {
    loadPdfPresentationFile(file);
  } else {
    loadPptxPresentationFile(file);
  }
}

// Parse and load PowerPoint (.pptx) file via JSZip (Identical to Teacher Meeting Room)
function loadPptxPresentationFile(file){
  if(typeof JSZip === 'undefined'){
    console.warn('JSZip not loaded, falling back to screen share');
    launchPowerPointScreenShare();
    return;
  }
  var reader = new FileReader();
  reader.onload = function(e){
    var ab = e.target.result;
    JSZip.loadAsync(ab).then(async function(zip){
      // 1. Determine slide aspect ratio
      var slideW = 18288000, slideH = 10287000;
      try {
        var presXml = await zip.file('ppt/presentation.xml')?.async('string');
        if(presXml){
          var szM = presXml.match(/<p:sldSz[^>]+cx="(\d+)"[^>]+cy="(\d+)"/);
          if(szM){
            slideW = parseInt(szM[1]);
            slideH = parseInt(szM[2]);
          }
        }
      } catch(err){}
      var slideRatio = (slideW && slideH) ? (slideW / slideH) : (16 / 9);

      // 2. Extract media/images
      var mediaMap = {};
      var mediaPromises = [];
      zip.forEach(function(path, entry){
        if(path.startsWith('ppt/media/')){
          var baseName = path.replace('ppt/media/', '');
          var ext = baseName.split('.').pop().toLowerCase();
          var mime = (ext === 'png') ? 'image/png' : ((ext === 'svg') ? 'image/svg+xml' : 'image/jpeg');
          mediaPromises.push(
            entry.async('base64').then(function(b64){
              mediaMap[baseName] = 'data:' + mime + ';base64,' + b64;
            }).catch(function(){})
          );
        }
      });
      await Promise.all(mediaPromises);

      // 3. Find all slide XML files sorted by number
      var slidePaths = [];
      zip.forEach(function(path){
        if(path.match(/^ppt\/slides\/slide\d+\.xml$/i)){
          slidePaths.push(path);
        }
      });
      slidePaths.sort(function(a, b){
        var na = parseInt((a.match(/\d+/) || [0])[0]);
        var nb = parseInt((b.match(/\d+/) || [0])[0]);
        return na - nb;
      });

      if(!slidePaths.length){
        throw new Error('No slides found in PowerPoint presentation.');
      }

      // 4. Parse each slide
      var parsedSlides = [];
      for(var i = 0; i < slidePaths.length; i++){
        var sPath = slidePaths[i];
        var sNum = i + 1;
        var xmlStr = await zip.file(sPath).async('string');
        var relsPath = sPath.replace('ppt/slides/', 'ppt/slides/_rels/') + '.rels';
        var relsFile = zip.file(relsPath);
        var relsStr = relsFile ? await relsFile.async('string') : null;

        var relMap = {};
        if(relsStr){
          try {
            var rDoc = new DOMParser().parseFromString(relsStr, 'application/xml');
            var relNodes = rDoc.getElementsByTagName('Relationship');
            for(var r = 0; r < relNodes.length; r++){
              var rel = relNodes[r];
              var rId = rel.getAttribute('Id');
              var target = rel.getAttribute('Target') || '';
              var tFile = target.split('/').pop();
              if(mediaMap[tFile]) relMap[rId] = mediaMap[tFile];
            }
          } catch(e){}
        }

        var sDoc = new DOMParser().parseFromString(xmlStr, 'application/xml');
        var bgImage = null;
        var elements = [];

        // Background check via <p:bg>
        var bgNode = sDoc.getElementsByTagName('p:bg')[0];
        if(bgNode){
          var bgBlip = bgNode.getElementsByTagName('a:blip')[0];
          if(bgBlip){
            var embedId = bgBlip.getAttribute('r:embed');
            if(embedId && relMap[embedId]) bgImage = relMap[embedId];
          }
        }

        // Parse shapes
        var shapes = Array.from(sDoc.getElementsByTagName('p:sp')).concat(Array.from(sDoc.getElementsByTagName('p:pic')));
        shapes.forEach(function(sp){
          var off = sp.getElementsByTagName('a:off')[0];
          var extEl = sp.getElementsByTagName('a:ext')[0];
          var blip = sp.getElementsByTagName('a:blip')[0];

          var x = off ? parseInt(off.getAttribute('x') || '0') : 0;
          var y = off ? parseInt(off.getAttribute('y') || '0') : 0;
          var cx = extEl ? parseInt(extEl.getAttribute('cx') || '0') : 0;
          var cy = extEl ? parseInt(extEl.getAttribute('cy') || '0') : 0;

          var leftPct = (x / slideW) * 100;
          var topPct = (y / slideH) * 100;
          var widthPct = (cx / slideW) * 100;
          var heightPct = (cy / slideH) * 100;

          if(blip){
            var bEmbedId = blip.getAttribute('r:embed');
            var imgSrc = relMap[bEmbedId];
            if(imgSrc){
              if((cx >= slideW * 0.65 && cy >= slideH * 0.65) && !bgImage){
                bgImage = imgSrc;
              } else {
                elements.push({ type: 'image', src: imgSrc, left: leftPct, top: topPct, width: widthPct, height: heightPct });
              }
            }
          }

          var pNodes = Array.from(sp.getElementsByTagName('a:p'));
          var paragraphs = [];
          pNodes.forEach(function(p){
            var pPr = p.getElementsByTagName('a:pPr')[0];
            var align = 'left';
            if(pPr){
              var algn = pPr.getAttribute('algn');
              if(algn === 'ctr') align = 'center';
              else if(algn === 'r') align = 'right';
            }
            var rNodes = Array.from(p.getElementsByTagName('a:r'));
            var runs = [];
            rNodes.forEach(function(r){
              var tNode = r.getElementsByTagName('a:t')[0];
              if(!tNode || !tNode.textContent) return;
              var rPr = r.getElementsByTagName('a:rPr')[0];
              var color = null;
              if(rPr){
                var clrNode = rPr.getElementsByTagName('a:srgbClr')[0];
                if(clrNode && clrNode.getAttribute('val')) color = '#' + clrNode.getAttribute('val');
              }
              runs.push({ text: tNode.textContent, color: color });
            });
            if(runs.length) paragraphs.push({ align: align, runs: runs });
          });
          if(paragraphs.length){
            elements.push({ type: 'text', left: leftPct, top: topPct, width: widthPct, height: heightPct, paragraphs: paragraphs });
          }
        });

        // Fallback background image if first element is a prominent image
        if(!bgImage && elements.length > 0 && elements[0].type === 'image'){
          bgImage = elements[0].src;
        }

        parsedSlides.push({
          num: sNum,
          bgImage: bgImage,
          elements: elements
        });
      }

      startPptPresentationDeck(file.name, parsedSlides, slideRatio);
    }).catch(function(err){
      console.error('PPTX parse error:', err);
      showToast('Could not parse PowerPoint file directly. Opening screen share...', 'red');
      launchPowerPointScreenShare();
    });
  };
  reader.readAsArrayBuffer(file);
}

// Parse and load PDF presentation file via PDF.js
function loadPdfPresentationFile(file){
  if(typeof pdfjsLib === 'undefined'){
    console.warn('PDF.js not available, falling back to screen share');
    launchPowerPointScreenShare();
    return;
  }
  try {
    pdfjsLib.GlobalWorkerOptions.workerSrc = '<?php echo cenlearn_base_url(); ?>/plugins/pdf.worker.min.js';
  } catch(e){}
  var url = URL.createObjectURL(file);
  pdfjsLib.getDocument(url).promise.then(function(pdfDoc){
    pptState.pdfDoc = pdfDoc;
    var total = pdfDoc.numPages;
    var slides = [];
    for(var i = 1; i <= total; i++){
      slides.push({ num: i, isPdf: true });
    }
    startPptPresentationDeck(file.name, slides, 16 / 9);
  }).catch(function(err){
    console.error('PDF error:', err);
    launchPowerPointScreenShare();
  });
}

function startPptFromUrl(url, title) {
  if (currentPresenter && currentPresenter.peerId !== MY_PEER_ID && !IS_TEACHER) {
    showToast('🔒 ' + currentPresenter.name + ' is currently presenting. Please wait until they finish.', 'blue');
    return;
  }
  if(url.toLowerCase().indexOf('.pdf') !== -1){
    if (typeof pdfjsLib !== 'undefined') {
      try {
        pdfjsLib.GlobalWorkerOptions.workerSrc = '<?php echo cenlearn_base_url(); ?>/plugins/pdf.worker.min.js';
      } catch(e) {}
      pdfjsLib.getDocument(url).promise.then(function(pdfDoc) {
        pptState.pdfDoc = pdfDoc;
        var total = pdfDoc.numPages;
        var slides = [];
        for(var i = 1; i <= total; i++){
          slides.push({ num: i, isPdf: true });
        }
        startPptPresentationDeck(title, slides, 16 / 9);
      }).catch(function() {
        launchPowerPointScreenShare();
      });
    } else {
      launchPowerPointScreenShare();
    }
  } else {
    showToast('Loading PowerPoint: ' + (title || 'Presentation') + '...', 'blue');
    fetch(url).then(function(res){ return res.blob(); }).then(function(blob){
      loadPptxPresentationFile(blob);
    }).catch(function(){
      launchPowerPointScreenShare();
    });
  }
}

// Start PowerPoint presentation deck with live WebRTC canvas streaming & interactive slide navigation
function startPptPresentationDeck(title, slides, ratio){
  pptState.active = true;
  pptState.title = title || 'PowerPoint Presentation';
  pptState.slides = slides;
  pptState.currentIndex = 0;
  pptState.currentSlide = 1;
  pptState.totalSlides = slides.length;
  pptState.ratio = ratio || (16 / 9);
  pptState.isPresenter = true;

  _broadcastPresenterLock(true, pptState.title);
  showSharingBadge('Presenting: ' + pptState.title);

  // Off-screen HD streaming canvas (1920x1080) for WebRTC streaming to peers
  var canvas = document.getElementById('pptStreamingCanvas');
  if(!canvas){
    canvas = document.createElement('canvas');
    canvas.id = 'pptStreamingCanvas';
    canvas.width = 1920;
    canvas.height = 1080;
    canvas.style.position = 'fixed';
    canvas.style.left = '-9999px';
    canvas.style.top = '-9999px';
    canvas.style.width = '1280px';
    canvas.style.height = '720px';
    canvas.style.opacity = '0.001';
    canvas.style.pointerEvents = 'none';
    canvas.style.zIndex = '-9999';
    document.body.appendChild(canvas);
  } else {
    canvas.style.position = 'fixed';
    canvas.style.left = '-9999px';
    canvas.style.top = '-9999px';
    canvas.style.width = '1280px';
    canvas.style.height = '720px';
    canvas.style.opacity = '0.001';
    canvas.style.pointerEvents = 'none';
    canvas.style.zIndex = '-9999';
    canvas.style.display = '';
  }

  if(canvas.captureStream){
    var stream = canvas.captureStream(30);
    pptCanvasStream = stream;
    var track = stream.getVideoTracks()[0];
    if(track){
      try { track.contentHint = 'detail'; } catch(e){}
      Object.values(peers).forEach(function(call){
        _applyScreenTrackToPeer(call);
      });
    }
  }
  _startPptKeepalive();

  renderPptTile();
  var grid = document.getElementById('videoGrid');
  if(grid) grid.classList.add('screen-mode');
  updateGrid();

  renderPptSlideToStage(0, 'next');

  broadcastPptSlideChange(0, slides.length, 'next');
  showToast('PowerPoint presentation started: ' + slides.length + ' slides loaded!', 'green');
}

function renderPptTile() {
  var grid = document.getElementById('videoGrid');
  var existing = document.getElementById('tile_ppt');
  if(existing) existing.remove();

  var tile = document.createElement('div');
  tile.className = 'video-tile screen-tile presenter-tile';
  tile.id = 'tile_ppt';

  // Canvas wrap (holds canvas + interactive layer)
  var canvasWrap = document.createElement('div');
  canvasWrap.className = 'ppt-canvas-wrap';

  var canvas = document.createElement('canvas');
  canvas.id = 'pptCanvas';
  canvas.width = 1920;
  canvas.height = 1080;
  canvas.style.width = '100%';
  canvas.style.height = '100%';
  canvas.style.objectFit = 'contain';
  canvasWrap.appendChild(canvas);

  // Interactive Layer with click to advance (left 35% -> previous, right 65% -> next)
  var layer = document.createElement('div');
  layer.className = 'ppt-interactive-layer active';
  layer.id = 'pptInteractiveLayer';
  layer.onclick = function(e){
    e.stopPropagation();
    if(!isCurrentUserPresenter()) return;
    var rect = layer.getBoundingClientRect();
    var clickX = e.clientX - rect.left;
    if(clickX > rect.width * 0.35){
      advancePresentationSlide(1);
    } else {
      advancePresentationSlide(-1);
    }
  };
  canvasWrap.appendChild(layer);

  tile.appendChild(canvasWrap);

  // Stop button (top-right on tile)
  var stopBtn = document.createElement('button');
  stopBtn.type = 'button';
  stopBtn.className = 'screen-stop-btn';
  stopBtn.innerHTML = '<i class="fa fa-stop"></i> Stop';
  stopBtn.title = 'Stop PowerPoint Presentation';
  stopBtn.onclick = function(e){
    e.stopPropagation();
    stopPptPresentation();
  };
  tile.appendChild(stopBtn);

  grid.insertBefore(tile, grid.firstChild);
}

var _pptKeepaliveInterval = null;
function _pumpPptStreamFrames(count){
  var c = count || 10;
  var interval = setInterval(function(){
    var sCanvas = document.getElementById('pptStreamingCanvas');
    var stream = (typeof pptCanvasStream !== 'undefined' && pptCanvasStream) || (typeof screenStream !== 'undefined' && screenStream);
    if(!stream || !sCanvas){
      clearInterval(interval);
      return;
    }
    var track = stream.getVideoTracks()[0];
    if(track && track.requestFrame){
      try { track.requestFrame(); } catch(e){}
    }
    try {
      var ctx = sCanvas.getContext('2d');
      var px = ctx.getImageData(0, 0, 1, 1);
      ctx.putImageData(px, 0, 0);
    } catch(e){}
    c--;
    if(c <= 0) clearInterval(interval);
  }, 40);
}

function _startPptKeepalive(){
  if(_pptKeepaliveInterval) clearInterval(_pptKeepaliveInterval);
  _pptKeepaliveInterval = setInterval(function(){
    if(!pptState || !pptState.active || !pptCanvasStream){
      clearInterval(_pptKeepaliveInterval);
      _pptKeepaliveInterval = null;
      return;
    }
    var track = pptCanvasStream.getVideoTracks()[0];
    if(track && track.requestFrame){
      try { track.requestFrame(); } catch(e){}
    }
  }, 180);
}

// Draw slide content onto streaming canvas with full image preloading
function drawSlideToCanvas(slide, canvas, callback){
  if(!canvas) return;
  var ctx = canvas.getContext('2d');
  var cw = canvas.width, ch = canvas.height;
  ctx.fillStyle = '#050811';
  ctx.fillRect(0, 0, cw, ch);

  if(slide.isPdf && pptState.pdfDoc){
    pptState.pdfDoc.getPage(slide.num).then(function(page){
      var vp = page.getViewport({ scale: 1.0 });
      var scale = Math.min(cw / vp.width, ch / vp.height);
      var scaledVp = page.getViewport({ scale: scale });
      var renderX = Math.round((cw - scaledVp.width) / 2);
      var renderY = Math.round((ch - scaledVp.height) / 2);
      ctx.save();
      ctx.translate(renderX, renderY);
      page.render({ canvasContext: ctx, viewport: scaledVp }).promise.then(function(){
        ctx.restore();
        if(callback) callback();
      }).catch(function(){ ctx.restore(); if(callback) callback(); });
    }).catch(function(){ if(callback) callback(); });
    return;
  }

  var pendingImages = [];
  var bgImg = null;
  if(slide.bgImage){
    var b = new Image();
    pendingImages.push(new Promise(function(resolve){
      b.onload = function(){ bgImg = b; resolve(); };
      b.onerror = function(){ resolve(); };
      b.src = slide.bgImage;
    }));
  }

  var elementImages = {};
  if(slide.elements && slide.elements.length){
    slide.elements.forEach(function(el, idx){
      if(el.type === 'image' && el.src){
        var img = new Image();
        pendingImages.push(new Promise(function(resolve){
          img.onload = function(){ elementImages[idx] = img; resolve(); };
          img.onerror = function(){ resolve(); };
          img.src = el.src;
        }));
      }
    });
  }

  Promise.all(pendingImages).then(function(){
    if(bgImg){
      try { ctx.drawImage(bgImg, 0, 0, cw, ch); } catch(e){}
    } else {
      ctx.fillStyle = '#ffffff';
      ctx.fillRect(0, 0, cw, ch);
    }

    if(slide.elements && slide.elements.length){
      slide.elements.forEach(function(el, idx){
        var x = (el.left / 100) * cw;
        var y = (el.top / 100) * ch;
        var w = (el.width / 100) * cw;
        var h = (el.height / 100) * ch;

        if(el.type === 'image' && elementImages[idx]){
          try { ctx.drawImage(elementImages[idx], x, y, w, h); } catch(e){}
        } else if(el.type === 'text' && el.paragraphs){
          var curY = y;
          el.paragraphs.forEach(function(p){
            var line = '';
            p.runs.forEach(function(r){ line += (r.text || ''); });
            if(line.trim()){
              ctx.fillStyle = (p.runs[0] && p.runs[0].color) ? p.runs[0].color : '#1e293b';
              ctx.font = 'bold ' + Math.max(16, Math.round(ch * 0.038)) + 'px sans-serif';
              ctx.textAlign = p.align === 'center' ? 'center' : (p.align === 'right' ? 'right' : 'left');
              var drawX = (p.align === 'center') ? (x + w / 2) : ((p.align === 'right') ? (x + w) : x);
              ctx.fillText(line.trim(), drawX, curY + 28);
              curY += 34;
            }
          });
        }
      });
    }

    if(callback) callback();
  });
}

// Render current slide to local stage & streaming canvas with smooth transitions
function renderPptSlideToStage(index, dir){
  if(!pptState || !pptState.active) return;
  if(index < 0 || index >= pptState.totalSlides) return;
  pptState.currentIndex = index;
  pptState.currentSlide = index + 1;

  var slide = pptState.slides[index];
  var isNext = (dir === 'next' || dir === undefined || dir > 0);

  // Update slide counter
  var counterText = 'Slide ' + (index + 1) + ' / ' + pptState.totalSlides;
  $('.stage-slide-counter').text(counterText).addClass('show');

  // Update streaming canvas and visible canvas
  var streamingCanvas = document.getElementById('pptStreamingCanvas');
  var visibleCanvas = document.getElementById('pptCanvas');

  var onDrawn = function(){
    if(streamingCanvas && streamingCanvas.captureStream && pptCanvasStream){
      var track = pptCanvasStream.getVideoTracks()[0];
      if(track && track.requestFrame) track.requestFrame();
    }
    if(visibleCanvas && streamingCanvas && visibleCanvas !== streamingCanvas){
      var vctx = visibleCanvas.getContext('2d');
      vctx.clearRect(0, 0, visibleCanvas.width, visibleCanvas.height);
      vctx.drawImage(streamingCanvas, 0, 0, visibleCanvas.width, visibleCanvas.height);
    }
    _pumpPptStreamFrames(10);
  };

  if(streamingCanvas){
    drawSlideToCanvas(slide, streamingCanvas, onDrawn);
  }

  // Update DOM layer in presenter tile
  var presenterTile = document.getElementById('tile_ppt') || document.querySelector('.screen-tile');
  if(presenterTile){
    var layer = presenterTile.querySelector('.ppt-interactive-layer');
    if(!layer){
      layer = document.createElement('div');
      layer.className = 'ppt-interactive-layer active';
      layer.id = 'pptInteractiveLayer';
      presenterTile.appendChild(layer);
      layer.onclick = function(e){
        e.stopPropagation();
        if(!isCurrentUserPresenter()) return;
        var rect = layer.getBoundingClientRect();
        var clickX = e.clientX - rect.left;
        if(clickX > rect.width * 0.35){
          advancePresentationSlide(1);
        } else {
          advancePresentationSlide(-1);
        }
      };
    }
    layer.classList.add('active');
    if(slide.bgImage){
      layer.style.backgroundImage = "url('" + slide.bgImage + "')";
      layer.style.backgroundColor = '#050811';
    } else {
      layer.style.backgroundImage = 'none';
      layer.style.backgroundColor = '#ffffff';
    }

    // Smooth horizontal slide transition animation
    var outOffset = isNext ? 45 : -45;
    layer.style.transition = 'none';
    layer.style.transform = 'translate3d(' + outOffset + 'px, 0, 0)';
    layer.style.opacity = '0.65';
    void layer.offsetWidth;
    layer.style.transition = 'transform 0.22s cubic-bezier(0.22, 1, 0.36, 1), opacity 0.22s ease';
    layer.style.transform = 'translate3d(0, 0, 0)';
    layer.style.opacity = '1';
  }

  showSwipeCue(isNext ? 'next' : 'prev');
  broadcastSlideNav(isNext ? 'next' : 'prev');
  broadcastPptSlideChange(index, pptState.totalSlides, isNext ? 'next' : 'prev');
}

// Advance presentation slide forward (+1) or backward (-1)
function advancePresentationSlide(direction){
  if(!isCurrentUserPresenter()) return;

  if(pptState && pptState.active && pptState.slides && pptState.slides.length > 0){
    var newIdx = (pptState.currentIndex || 0) + direction;
    if(newIdx >= 0 && newIdx < pptState.totalSlides){
      renderPptSlideToStage(newIdx, direction > 0 ? 'next' : 'prev');
    } else {
      showToast(direction > 0 ? 'Last slide reached' : 'First slide reached', 'blue');
    }
    return;
  }

  // In live screen share mode without loaded presentation file
  var isNext = (direction > 0);
  triggerPresenterSlideMove(isNext ? 'next' : 'prev');
  showPptFilePrompt();
}

function prevPptSlide() {
  advancePresentationSlide(-1);
}

function nextPptSlide() {
  advancePresentationSlide(1);
}

function broadcastPptSlideChange(index, total, dir){
  var payload = { type: 'ppt_slide_nav', slideIndex: index, total: total, dir: dir };
  var jsonStr = JSON.stringify(payload);
  var slidePayload = { type: 'ppt_slide', sharing: true, slide: index + 1, total: total, title: pptState.title, name: MY_NAME };
  var slideJsonStr = JSON.stringify(slidePayload);
  Object.keys(dataChannels).forEach(function(pid){
    try {
      var c = dataChannels[pid];
      if(!c) return;
      if(c.readyState === 'open'){
        c.send(jsonStr);
        c.send(slideJsonStr);
      }
    } catch(e){}
  });
}

function broadcastSlideNav(direction){
  var payload = { type: 'slide_nav', direction: direction };
  var jsonStr = JSON.stringify(payload);
  Object.keys(dataChannels).forEach(function(pid){
    try {
      var c = dataChannels[pid];
      if(!c) return;
      if(c.readyState === 'open'){ c.send(jsonStr); }
    } catch(e){}
  });
}

function handleRemoteSlideNav(direction){
  var stageWrap = document.getElementById('screenStageWrap');
  if(!stageWrap) return;
  var tile = stageWrap.querySelector('.video-tile.screen-tile') || stageWrap;
  var slide = tile.querySelector('video') || tile.querySelector('canvas') || tile;
  var isNext = (direction === 'next' || direction === 'right');
  showSwipeCue(isNext ? 'next' : 'prev');

  var inOffset = isNext ? 30 : -30;
  slide.style.transition = 'transform 0.14s ease-out, opacity 0.14s ease';
  slide.style.transform = 'translate3d(' + (-inOffset) + 'px, 0, 0)';
  slide.style.opacity = '0.7';

  setTimeout(function(){
    slide.style.transition = 'transform 0.22s cubic-bezier(0.22, 1, 0.36, 1), opacity 0.22s ease';
    slide.style.transform = 'translate3d(0, 0, 0)';
    slide.style.opacity = '1';
  }, 140);
}

function showSwipeCue(dir){
  var stage = document.getElementById('screenStageWrap');
  if(!stage) return;
  var cue = stage.querySelector('.swipe-indicator-cue');
  if(!cue){
    cue = document.createElement('div');
    cue.className = 'swipe-indicator-cue';
    stage.appendChild(cue);
  }
  var isNext = (dir === 'next' || dir === 'right' || dir > 0);
  cue.className = 'swipe-indicator-cue show';
  cue.innerHTML = isNext ? 'Next Slide &nbsp;<i class="fa fa-chevron-right"></i>' : '<i class="fa fa-chevron-left"></i>&nbsp; Previous Slide';
  clearTimeout(cue._timer);
  cue._timer = setTimeout(function(){
    cue.classList.remove('show');
  }, 600);
}

function showPptFilePrompt(){
  var stage = document.getElementById('screenStageWrap');
  if(!stage) return;
  var promptEl = stage.querySelector('.stage-ppt-prompt');
  if(!promptEl){
    promptEl = document.createElement('div');
    promptEl.className = 'stage-ppt-prompt';
    promptEl.innerHTML = '<div style="display:flex;align-items:center;gap:10px;"><i class="fa fa-file-powerpoint-o" style="color:#f97316;font-size:16px;"></i><span>Open PowerPoint (.pptx / .pdf) for direct on-screen slide clicks &amp; swipes</span><button type="button" class="btn btn-xs btn-warning" onclick="openPresentationFilePicker()" style="font-weight:700;border-radius:6px;padding:3px 9px;margin-left:4px;">Select File</button></div>';
    stage.appendChild(promptEl);
  }
  promptEl.classList.add('show');
  clearTimeout(promptEl._timer);
  promptEl._timer = setTimeout(function(){
    promptEl.classList.remove('show');
  }, 4500);
}

function triggerPresenterSlideMove(direction){
  if(!isCurrentUserPresenter()) return;
  var stageWrap = document.getElementById('screenStageWrap');
  if(!stageWrap) return;

  var tile = stageWrap.querySelector('.video-tile.screen-tile') || stageWrap;
  var slide = tile.querySelector('video') || tile.querySelector('canvas') || tile;

  var isNext = (direction === 'next' || direction === 'right');
  showSwipeCue(isNext ? 'next' : 'prev');

  var outOffset = isNext ? -65 : 65;
  var inOffset = isNext ? 55 : -55;

  slide.style.transition = 'transform 0.15s cubic-bezier(0.25, 0.1, 0.25, 1), opacity 0.15s ease';
  slide.style.transform = 'translate3d(' + outOffset + 'px, 0, 0)';
  slide.style.opacity = '0.55';

  setTimeout(function(){
    slide.style.transition = 'none';
    slide.style.transform = 'translate3d(' + inOffset + 'px, 0, 0)';
    void slide.offsetWidth;
    slide.style.transition = 'transform 0.25s cubic-bezier(0.22, 1, 0.36, 1), opacity 0.25s ease';
    slide.style.transform = 'translate3d(0, 0, 0)';
    slide.style.opacity = '1';
  }, 150);

  broadcastSlideNav(isNext ? 'next' : 'prev');
}

// Touch & Swipe Gestures on presentation stage — ONLY the presenter can swipe/move, NOT viewers!
function attachStageTouchGestures(stageWrap){
  if(!stageWrap || stageWrap._hasTouchGestures) return;
  stageWrap._hasTouchGestures = true;

  var startX = 0;
  var startY = 0;
  var currentX = 0;
  var isDragging = false;
  var lastTapTime = 0;

  var getSlideEl = function(){
    var tile = stageWrap.querySelector('.video-tile.screen-tile');
    return (tile && (tile.querySelector('.ppt-interactive-layer') || tile.querySelector('video') || tile.querySelector('canvas'))) || tile || stageWrap;
  };

  stageWrap.addEventListener('touchstart', function(e){
    if(e.target.closest('.stage-slide-nav-btn') || e.target.closest('.stage-theater-btn') || e.target.closest('.screen-stop-btn') || e.target.closest('.stage-ppt-open-btn')){
      return;
    }
    // STRICT: ONLY the user presenting PowerPoint can swipe/move, NOT viewers!
    if(!isCurrentUserPresenter()) return;

    if(e.touches.length === 1){
      var touch = e.touches[0];
      startX = touch.clientX;
      startY = touch.clientY;
      currentX = touch.clientX;
      isDragging = true;
      var slide = getSlideEl();
      if(slide) slide.style.transition = 'none';
    }
  }, { passive: true });

  stageWrap.addEventListener('touchmove', function(e){
    if(!isDragging || !isCurrentUserPresenter() || e.touches.length !== 1) return;
    var touch = e.touches[0];
    var diffX = touch.clientX - startX;
    var diffY = touch.clientY - startY;

    if(Math.abs(diffX) > Math.abs(diffY) && Math.abs(diffX) > 8){
      currentX = touch.clientX;
      var slide = getSlideEl();
      if(slide){
        var damp = diffX * 0.45;
        slide.style.transform = 'translate3d(' + damp + 'px, 0, 0)';
      }
    }
  }, { passive: true });

  var onTouchEnd = function(){
    if(!isDragging || !isCurrentUserPresenter()) return;
    isDragging = false;
    var slide = getSlideEl();
    var diffX = currentX - startX;

    if(slide){
      slide.style.transition = 'transform 0.25s cubic-bezier(0.22, 1, 0.36, 1)';
      slide.style.transform = 'translate3d(0, 0, 0)';
    }

    if(Math.abs(diffX) > 40){
      var dir = (diffX < 0) ? 1 : -1;
      advancePresentationSlide(dir);
    }

    var now = Date.now();
    if(now - lastTapTime < 320 && Math.abs(diffX) < 15){
      toggleTheaterMode();
    }
    lastTapTime = now;
  };

  stageWrap.addEventListener('touchend', onTouchEnd, { passive: true });
  stageWrap.addEventListener('touchcancel', onTouchEnd, { passive: true });

  // Presenter Keyboard Navigation (Left/Right arrow keys, PageUp/PageDown, Space)
  if(!window._hasPresenterKeyNav){
    window._hasPresenterKeyNav = true;
    window.addEventListener('keydown', function(e){
      if(!isCurrentUserPresenter()) return;
      var tag = (document.activeElement && document.activeElement.tagName) ? document.activeElement.tagName.toLowerCase() : '';
      if(tag === 'input' || tag === 'textarea' || (document.activeElement && document.activeElement.isContentEditable)){
        return;
      }
      if(e.key === 'ArrowRight' || e.key === 'PageDown' || e.key === ' '){
        e.preventDefault();
        advancePresentationSlide(1);
      } else if(e.key === 'ArrowLeft' || e.key === 'PageUp'){
        e.preventDefault();
        advancePresentationSlide(-1);
      }
    });
  }
}

function toggleTheaterMode(){
  var grid = document.getElementById('videoGrid');
  if(!grid || !grid.classList.contains('screen-mode')) return;
  var isTheater = grid.classList.toggle('theater-mode');
  var btn = document.querySelector('.stage-theater-btn');
  if(btn){
    btn.innerHTML = isTheater ? '<i class="fa fa-compress"></i>' : '<i class="fa fa-expand"></i>';
    btn.title = isTheater ? 'Exit Full Stage' : 'Expand Full Stage';
  }
  updateGrid();
}

function stopPptPresentation() {
  removeSharingBadge();
  pptState.active = false;
  pptState.pdfDoc = null;
  pptState.slides = [];
  pptState.isPresenter = false;
  if(_pptKeepaliveInterval){
    clearInterval(_pptKeepaliveInterval);
    _pptKeepaliveInterval = null;
  }
  if(pptCanvasStream){
    try { pptCanvasStream.getTracks().forEach(function(t){ t.stop(); }); } catch(e){}
    pptCanvasStream = null;
  }
  if(window._pptKeyHandler){
    document.removeEventListener('keydown', window._pptKeyHandler);
    window._pptKeyHandler = null;
  }
  if(window._pptResizeObs){
    try { window._pptResizeObs.disconnect(); } catch(e){}
    window._pptResizeObs = null;
  }
  if(window._pptResizeTimer){
    clearTimeout(window._pptResizeTimer);
    window._pptResizeTimer = null;
  }

  var sCanvas = document.getElementById('pptStreamingCanvas');
  if(sCanvas) sCanvas.remove();

  var tile = document.getElementById('tile_ppt');
  if(tile) tile.remove();

  var counter = document.querySelector('.stage-slide-counter');
  if(counter) counter.classList.remove('show');

  var grid = document.getElementById('videoGrid');
  if(grid) {
    _unpackScreenGrid(grid);
  }

  if(myStream) {
    var camTrack = myStream.getVideoTracks()[0];
    if(camTrack) {
      Object.values(peers).forEach(function(call){
        if(!call || !call.peerConnection) return;
        var sender = call.peerConnection.getSenders().find(function(s){ return s.track && s.track.kind === 'video'; });
        if(sender) sender.replaceTrack(camTrack).then(function(){ return _applyQualityToPeer(call.peerConnection, null, true); }).catch(function(){});
      });
    }
  }

  _broadcastPresenterLock(false);

  Object.keys(dataChannels).forEach(function(peerId){
    var dc = dataChannels[peerId];
    if(dc && dc.readyState === 'open'){
      try { dc.send(JSON.stringify({type:'ppt_slide', sharing:false})); } catch(e){}
    }
  });

  updateGrid();
  try { window.focus(); } catch(e){}
  showToast('PowerPoint presentation stopped', 'green');
}

if (STU_AUTO_JOIN && STU_AUTO_JOIN.id && STU_AUTO_JOIN.room) {
  setTimeout(function () {
    if (!inCall && typeof joinAsStudent === 'function') {
      joinAsStudent(STU_AUTO_JOIN.id, STU_AUTO_JOIN.room);
    }
  }, 250);
}

if (typeof TEACHER_AUTO_SESSION !== 'undefined' && TEACHER_AUTO_SESSION && TEACHER_AUTO_SESSION.id) {
  setTimeout(function () {
    if (!inCall) {
      if (TEACHER_AUTO_SESSION.action === 'start' && typeof startSession === 'function') {
        startSession(TEACHER_AUTO_SESSION.id, TEACHER_AUTO_SESSION.room);
      } else if (typeof joinCall === 'function') {
        joinCall(TEACHER_AUTO_SESSION.id, TEACHER_AUTO_SESSION.room);
      }
    }
  }, 250);
}

function leaveCall(){
  if(IS_TEACHER){
    showLiveConfirm({
      type: 'danger',
      icon: 'fa-phone-slash',
      title: 'End Live Session?',
      desc: 'Are you sure you want to end the live session for everyone? <strong>All connected students will be disconnected immediately.</strong>',
      confirmText: 'Yes, End Session',
      confirmClass: 'lc-dialog-btn-confirm-danger',
      confirmIcon: 'fa-stop-circle',
      onConfirm: function(done) {
        _sessionEndHandled = true;
        try { sessionStorage.removeItem('cenlearn_active_live_' + CLASS_ID); } catch(e){}
        if (_recState && _recState.isRecording) {
          try { stopScreenRecording(); } catch(e){}
        }
        var sessId = currentSessionId;
        if(sessId){
          // Broadcast session_ended to all connected peers immediately
          Object.keys(dataChannels).forEach(function(pid){
            var dc = dataChannels[pid];
            if(dc && dc.readyState === 'open'){
              try { dc.send(JSON.stringify({type:'session_ended', sessionId:sessId})); } catch(e){}
            }
          });
          try {
            var formData = new FormData();
            formData.append('action', 'end');
            formData.append('session_id', sessId);
            if(navigator.sendBeacon){
              navigator.sendBeacon(LIVE_HANDLER_ENDPOINT, formData);
            }
          } catch(e){}
          $.post('live_handler.php', {action:'end', session_id:sessId});
        }
        done();
        stopCall();
        showToast('Live session ended.', 'blue');
        setTimeout(function(){
          window.location.href = 'class_view?id=' + CLASS_ID + '&tab=online';
        }, 150);
      }
    });
  } else {
    showLiveConfirm({
      type: 'warning',
      icon: 'fa-sign-out',
      title: 'Leave Online Class?',
      desc: 'Are you sure you want to leave this online class? You can rejoin anytime while the class is still active.',
      confirmText: 'Yes, Leave Class',
      confirmClass: 'lc-dialog-btn-confirm-danger',
      confirmIcon: 'fa-sign-out',
      onConfirm: function(done) {
        _explicitStudentLeave = true;
        _sessionEndHandled = true;
        var sid = currentSessionId;
        try { sessionStorage.removeItem('cenlearn_active_live_' + CLASS_ID); } catch(e){}

        // 1. Broadcast peer_leave to teacher & classmates immediately
        Object.keys(dataChannels).forEach(function(pid){
          var dc = dataChannels[pid];
          if(dc && dc.readyState === 'open'){
            try { dc.send(JSON.stringify({type:'peer_leave', peerId:MY_PEER_ID, userCode:MY_CODE, name:MY_NAME})); } catch(e){}
          }
        });

        // 2. Fire Beacon & AJAX to record leave time in attendance
        if(sid){
          try {
            if(navigator.sendBeacon){
              navigator.sendBeacon(LIVE_HANDLER_ENDPOINT, new URLSearchParams({action:'leave', session_id:sid}));
            }
          } catch(e){}
          try {
            $.post('live_handler.php', {action:'leave', session_id:sid});
          } catch(e){}
        }

        // 3. Close dialog & stop all streams
        done();
        try { stopCall(); } catch(e){}

        // 4. Smoothly navigate the student back to class overview
        setTimeout(function(){
          window.location.href = 'class_view?id=' + CLASS_ID + '&tab=online';
        }, 150);
      }
    });
  }
}

/* ── beforeunload: confirm before accidental reload/exit while in active call ── */
window.addEventListener('beforeunload', function(e){
  if(inCall && currentSessionId && !_explicitStudentLeave && !_sessionEndHandled){
    // Keep active session in sessionStorage so page reload resumes seamlessly
    e.preventDefault();
    e.returnValue = 'You are in an active online class. Reloading will reconnect your call.';
    return e.returnValue;
  }
});
</script>
<script>
/* ══════════════════════════════════════════════════════════════════════════
   FOCUS DETECTION — works even when camera is OFF
   ══════════════════════════════════════════════════════════════════════════
   Signals used to compute a 0–100 engagement score:

   Signal              Weight   How detected
   ─────────────────── ──────   ──────────────────────────────────────────
   Tab visible            40    document.visibilityState / visibilitychange
   Window focused         20    window blur / focus events
   Recent interaction     25    mousemove, keydown, click, scroll, touch
                                (tiered: <15s=25, <30s=18, <60s=10, else 0)
   Mic audio activity     15    AudioContext RMS analysis on mic stream
   ─────────────────────────
   Total possible        100

   Score thresholds:
     75–100 → Focused  (green)
     40–74  → Partial  (yellow)
     0–39   → Away     (red)

   Broadcast: every 15 s + immediately on any state change (debounced 300ms)
   ══════════════════════════════════════════════════════════════════════════ */

var _awayBroadcastTimer = null;
// Named handler refs so they can be cleanly removed on stopCall (BUG 6 FIX)
var _visibilityHandler = null;
var _blurHandler       = null;
var _focusHandler      = null;
var _mousemoveHandler  = null;
var _mousedownHandler  = null;
var _keydownHandler    = null;
var _touchstartHandler = null;
var _scrollHandler     = null;
var _clickHandler      = null;

// Engagement state
var _engagementScore  = 100;
var _engagementTimer  = null;
var _lastInteraction  = Date.now();
var _tabVisible       = true;
var _windowFocused    = true;
// IDLE_SECS: seconds of no mouse/key/touch before marking as idle
// Used consistently in _computeEngagement — was declared but not referenced before
var IDLE_SECS         = 45; // 45s idle = start losing idle score

// Audio monitor state
var _audioCtx         = null;
var _audioAnalyser    = null;
var _audioSource      = null;
var _audioActive      = false;
var _audioCheckTimer  = null;

/* ── Audio monitor: detect voice/sound on the student's mic ── */
function _startAudioMonitor(stream){
  if(!stream) return;
  try {
    _audioCtx      = new (window.AudioContext || window.webkitAudioContext)();
    _audioAnalyser = _audioCtx.createAnalyser();
    _audioAnalyser.fftSize = 256;
    _audioSource   = _audioCtx.createMediaStreamSource(stream);
    _audioSource.connect(_audioAnalyser);
    var buf = new Uint8Array(_audioAnalyser.frequencyBinCount);
    var THRESHOLD = 35; // RMS above this = voice/sound (raised from 18 to avoid ambient noise false positives)
    _audioCheckTimer = setInterval(function(){
      if(!inCall){ _audioActive = false; return; }
      _audioAnalyser.getByteFrequencyData(buf);
      var sum = 0;
      for(var i = 0; i < buf.length; i++) sum += buf[i];
      _audioActive = (sum / buf.length) > THRESHOLD;
    }, 500);
  } catch(e){ console.warn('[audioMonitor]', e); }
}

function _stopAudioMonitor(){
  _audioActive = false;
  if(_audioCheckTimer){ clearInterval(_audioCheckTimer); _audioCheckTimer = null; }
  try { if(_audioSource)  _audioSource.disconnect(); }  catch(e){}
  try { if(_audioCtx)     _audioCtx.close(); }          catch(e){}
  _audioCtx = null; _audioAnalyser = null; _audioSource = null;
}

/* ── Compute 0–100 engagement score from all signals ── */
/* Score breakdown (total possible = 100):
   Tab visible   : 35 pts  (was 40 — reduced to give audio & interaction more weight)
   Window focused: 15 pts  (was 20 — many students use fullscreen, blur doesn’t mean absent)
   Interaction   : 30 pts  (was 25 — most reliable active-presence signal)
   Audio/voice   : 20 pts  (was 15 — speaking = strong presence signal)

   Interaction tiers use IDLE_SECS:
     < 15s : 30 pts (very active)
     < IDLE_SECS/2 (22s): 20 pts (recently active)
     < IDLE_SECS (45s): 10 pts (somewhat idle)
     ≥ IDLE_SECS : 0 pts (idle)

   A fully-present student (tab visible, window focused, recent interaction, mic active)
   scores 35+15+30+20 = 100 → Focused (green).
   A quiet-but-present student (tab+window, no interaction, muted) scores 35+15+0+8 = 58 → Partial (yellow).
   A tabbed-away student scores ≤0+0+0+0 = 0 → Away (red).
*/
var _lastFaceDetected = false;
var _faceReason = 'Initializing';
var _stuTrackingStats = {
  trackingAvailableSec: 0,
  faceDetectedSec: 0,
  directionChanges: 0,
  orientationDurations: { forward: 0, left: 0, right: 0, up: 0, down: 0, no_face: 0, unavailable: 0 },
  lastTrackingUpdate: 0,
  lastStatsTickTs: 0,
  lastConfirmedDir: null
};

function _resetStudentTrackingStats(){
  _stuTrackingStats = {
    trackingAvailableSec: 0,
    faceDetectedSec: 0,
    directionChanges: 0,
    orientationDurations: { forward: 0, left: 0, right: 0, up: 0, down: 0, no_face: 0, unavailable: 0 },
    lastTrackingUpdate: 0,
    lastStatsTickTs: Date.now(),
    lastConfirmedDir: null
  };
}

function _getObservableStudentSnapshot(){
  var camStatus = camOn ? 'on' : (_cameraPermissionState === 'denied' ? 'denied' : (_cameraPermissionState === 'unavailable' ? 'unavailable' : 'off'));
  var trackingAvailable = false;
  var unavailableReason = '';
  var faceStatus = 'Tracking Unavailable';
  var headDirection = 'Unavailable';

  if(!camOn){
    unavailableReason = (_cameraPermissionState === 'denied') ? 'Camera Permission Denied' : (_cameraPermissionState === 'unavailable' ? 'Camera Unavailable' : 'Camera Off');
  } else if(!_tabVisible){
    unavailableReason = 'Paused (Tab Hidden)';
  } else if(_currentAttentionState === 'TRACKING_UNAVAILABLE'){
    unavailableReason = _unavailableReason || 'Tracking Unavailable';
  } else if(!_faceDetectionActive && !faceMeshReady && typeof FaceDetector === 'undefined'){
    unavailableReason = _unavailableReason || 'Face AI Unavailable';
  } else if(_currentAttentionState === 'UNCERTAIN'){
    trackingAvailable = true;
    faceStatus = 'Face Detected';
    headDirection = 'Uncertain';
  } else if(_currentAttentionState === 'NO_FACE'){
    trackingAvailable = true;
    faceStatus = 'No Face Detected';
    headDirection = 'Unavailable';
  } else {
    trackingAvailable = true;
    faceStatus = 'Face Detected';
    var dirMap = {
      LOOKING_FORWARD: 'Looking Forward',
      LOOKING_LEFT:    'Looking Left',
      LOOKING_RIGHT:   'Looking Right',
      LOOKING_UP:      'Looking Up',
      LOOKING_DOWN:    'Looking Down'
    };
    headDirection = dirMap[_currentAttentionState] || 'Looking Forward';
  }

  return {
    cameraStatus: camStatus,
    camOff: !camOn,
    trackingAvailable: trackingAvailable,
    unavailableReason: unavailableReason,
    faceStatus: faceStatus,
    headDirection: headDirection,
    multipleFaces: !!_multipleFacesDetected
  };
}

function _accumulateStudentTrackingTime(snap){
  var now = Date.now();
  if(!_stuTrackingStats.lastStatsTickTs){
    _stuTrackingStats.lastStatsTickTs = now;
    return;
  }
  var dt = Math.min(10, Math.max(0, (now - _stuTrackingStats.lastStatsTickTs) / 1000));
  _stuTrackingStats.lastStatsTickTs = now;
  if(dt <= 0) return;

  if(snap.trackingAvailable){
    _stuTrackingStats.trackingAvailableSec += dt;
    if(snap.faceStatus === 'Face Detected'){
      _stuTrackingStats.faceDetectedSec += dt;
      if(snap.headDirection === 'Looking Forward') _stuTrackingStats.orientationDurations.forward += dt;
      else if(snap.headDirection === 'Looking Left') _stuTrackingStats.orientationDurations.left += dt;
      else if(snap.headDirection === 'Looking Right') _stuTrackingStats.orientationDurations.right += dt;
      else if(snap.headDirection === 'Looking Up') _stuTrackingStats.orientationDurations.up += dt;
      else if(snap.headDirection === 'Looking Down') _stuTrackingStats.orientationDurations.down += dt;
      else _stuTrackingStats.orientationDurations.unavailable += dt;
    } else {
      _stuTrackingStats.orientationDurations.no_face += dt;
    }
  } else {
    _stuTrackingStats.orientationDurations.unavailable += dt;
  }
}

function _updateStudentTrackingPill(){
  if(IS_TEACHER || !inCall) return;
  var pill = document.getElementById('stuTrackingPill');
  var dot  = document.getElementById('stuTrackDot');
  var lbl  = document.getElementById('stuTrackLabel');
  if(!pill || !lbl) return;
  pill.style.display = 'inline-flex';

  var snap = _getObservableStudentSnapshot();
  var text = '';
  var color = '#38bdf8';

  if(!snap.trackingAvailable){
    text = 'Face AI: ' + (snap.unavailableReason || 'Unavailable');
    color = '#94a3b8';
  } else if(!_faceCalibrated && snap.faceStatus === 'Face Detected'){
    text = 'Face AI: Calibrating...';
    color = '#38bdf8';
  } else if(snap.faceStatus === 'No Face Detected'){
    text = 'Face AI: No Face Detected';
    color = '#f59e0b';
  } else {
    text = 'Face AI: ' + snap.headDirection + (snap.multipleFaces ? ' (2+)' : '');
    color = (snap.headDirection === 'Looking Forward') ? '#10b981' : '#38bdf8';
  }

  lbl.textContent = text;
  if(dot){
    dot.style.background = color;
    dot.style.boxShadow = '0 0 6px ' + color;
  }
}

/* ── Broadcast observable student telemetry — rate-limited for 50-student scalability ── */
var _lastBroadcastTime = 0;
var _trailingBroadcastTimer = null;
var _lastBroadcastState = {
  cameraStatus: null,
  trackingAvailable: null,
  unavailableReason: null,
  faceStatus: null,
  headDirection: null,
  multipleFaces: null,
  tabVisible: null,
  winFocused: null
};

function _broadcastEngagement(immediate){
  if(!inCall || IS_TEACHER) return;

  var snap = _getObservableStudentSnapshot();
  _accumulateStudentTrackingTime(snap);
  _updateStudentTrackingPill();

  var now = Date.now();
  var isMeaningfulChange = (
    snap.cameraStatus !== _lastBroadcastState.cameraStatus ||
    snap.trackingAvailable !== _lastBroadcastState.trackingAvailable ||
    snap.unavailableReason !== _lastBroadcastState.unavailableReason ||
    snap.faceStatus !== _lastBroadcastState.faceStatus ||
    snap.headDirection !== _lastBroadcastState.headDirection ||
    snap.multipleFaces !== _lastBroadcastState.multipleFaces ||
    _tabVisible !== _lastBroadcastState.tabVisible ||
    _windowFocused !== _lastBroadcastState.winFocused
  );

  // Rate-limit: 750ms on real state transitions; 3000ms steady-state heartbeat (66% lower DataChannel load)
  var minInterval = (immediate || isMeaningfulChange) ? 750 : 2900;
  if((now - _lastBroadcastTime) < minInterval){
    if(isMeaningfulChange && !_trailingBroadcastTimer){
      _trailingBroadcastTimer = setTimeout(function(){
        _trailingBroadcastTimer = null;
        _broadcastEngagement(true);
      }, Math.max(40, minInterval - (now - _lastBroadcastTime)));
    }
    return;
  }
  if(_trailingBroadcastTimer){ clearTimeout(_trailingBroadcastTimer); _trailingBroadcastTimer = null; }

  _lastBroadcastTime = now;
  _lastBroadcastState = {
    cameraStatus: snap.cameraStatus,
    trackingAvailable: snap.trackingAvailable,
    unavailableReason: snap.unavailableReason,
    faceStatus: snap.faceStatus,
    headDirection: snap.headDirection,
    multipleFaces: snap.multipleFaces,
    tabVisible: _tabVisible,
    winFocused: _windowFocused
  };

  if(_aiDiagnostics) _aiDiagnostics.broadcastCount++;

  var targetTeacher = teacherPeerId || currentRoomId;
  var dc = dataChannels[targetTeacher];
  if(!dc || dc.readyState !== 'open'){
    for(var k in dataChannels){
      if(dataChannels[k] && dataChannels[k].readyState === 'open'){
        dc = dataChannels[k];
        break;
      }
    }
  }
  if(dc && dc.readyState === 'open'){
    var legacyLevel = (snap.faceStatus === 'Face Detected' && snap.headDirection === 'Looking Forward')
      ? 'focused'
      : (snap.faceStatus === 'Face Detected' ? 'partial' : (snap.camOff ? 'cam_off' : 'away'));
    try {
      dc.send(JSON.stringify({
        type                 : 'attention',
        code                 : MY_CODE,
        name                 : MY_NAME,
        cameraStatus         : snap.cameraStatus,
        camOff               : snap.camOff,
        trackingAvailable    : snap.trackingAvailable,
        unavailableReason    : snap.unavailableReason,
        faceStatus           : snap.faceStatus,
        headDirection        : snap.headDirection,
        multipleFaces        : snap.multipleFaces,
        tabVisible           : _tabVisible,
        winFocused           : _windowFocused,
        audioActive          : micOn && _audioActive,
        trackingAvailableSec : Math.round(_stuTrackingStats.trackingAvailableSec),
        faceDetectedSec      : Math.round(_stuTrackingStats.faceDetectedSec),
        directionChanges     : _stuTrackingStats.directionChanges,
        orientationDurations : {
          forward:     Math.round(_stuTrackingStats.orientationDurations.forward),
          left:        Math.round(_stuTrackingStats.orientationDurations.left),
          right:       Math.round(_stuTrackingStats.orientationDurations.right),
          up:          Math.round(_stuTrackingStats.orientationDurations.up),
          down:        Math.round(_stuTrackingStats.orientationDurations.down),
          no_face:     Math.round(_stuTrackingStats.orientationDurations.no_face),
          unavailable: Math.round(_stuTrackingStats.orientationDurations.unavailable)
        },
        lastTrackingUpdate   : _stuTrackingStats.lastTrackingUpdate,
        // Backwards-compatible summary keys
        focused              : (legacyLevel === 'focused'),
        level                : legacyLevel,
        faceReason           : snap.headDirection !== 'Unavailable' ? snap.headDirection : (snap.unavailableReason || snap.faceStatus)
      }));
    } catch(e){}
  }
}

function startActivityDetection(){
  if(IS_TEACHER) return;

  _tabVisible    = !document.hidden;
  _windowFocused = document.hasFocus();
  _lastInteraction = Date.now();
  _resetStudentTrackingStats();

  /* Visibility & focus handlers — pause MediaPipe cleanly when tab is hidden */
  _visibilityHandler = function(){
    if(!inCall) return;
    _tabVisible = !document.hidden;
    if(document.hidden){
      _pauseFaceDetectionForHiddenTab();
    } else {
      _resumeFaceDetectionFromHiddenTab();
    }
    clearTimeout(_awayBroadcastTimer);
    _awayBroadcastTimer = setTimeout(function(){ _broadcastEngagement(true); }, 120);
  };
  _blurHandler = function(){
    if(!inCall) return;
    _windowFocused = false;
    clearTimeout(_awayBroadcastTimer);
    _awayBroadcastTimer = setTimeout(function(){ _broadcastEngagement(true); }, 120);
  };
  _focusHandler = function(){
    if(!inCall) return;
    _windowFocused = true;
    clearTimeout(_awayBroadcastTimer);
    _awayBroadcastTimer = setTimeout(function(){ _broadcastEngagement(true); }, 120);
  };

  function _resetActivity(){ _lastInteraction = Date.now(); }
  _mousemoveHandler  = _resetActivity;
  _mousedownHandler  = _resetActivity;
  _keydownHandler    = _resetActivity;
  _touchstartHandler = _resetActivity;
  _scrollHandler     = _resetActivity;
  _clickHandler      = _resetActivity;

  document.addEventListener('visibilitychange', _visibilityHandler);
  window.addEventListener('blur',       _blurHandler, {passive: true});
  window.addEventListener('focus',      _focusHandler, {passive: true});
  document.addEventListener('mousemove',  _mousemoveHandler, {passive: true});
  document.addEventListener('mousedown',  _mousedownHandler, {passive: true});
  document.addEventListener('keydown',    _keydownHandler, {passive: true});
  document.addEventListener('touchstart', _touchstartHandler, {passive: true});
  document.addEventListener('scroll',     _scrollHandler, {passive: true, capture: true});
  document.addEventListener('click',      _clickHandler, {passive: true});

  if(myStream) {
    _startAudioMonitor(myStream);
    if(camOn){
      startFaceDetection();
    } else {
      _updateStudentTrackingPill();
      _broadcastEngagement(true);
    }
  }

  /* Steady-state telemetry heartbeat: once every 3s (low CPU & DataChannel overhead at 50 students) */
  if(_engagementTimer) clearInterval(_engagementTimer);
  _engagementTimer = setInterval(function(){
    if(!inCall) return;
    _broadcastEngagement(false);
  }, 3000);
}

var _idleInterval = null;
function stopActivityDetection(){
  if(_idleInterval)    { clearInterval(_idleInterval);    _idleInterval    = null; }
  if(_engagementTimer) { clearInterval(_engagementTimer); _engagementTimer = null; }
  if(_awayBroadcastTimer){ clearTimeout(_awayBroadcastTimer); _awayBroadcastTimer = null; }
  if(_trailingBroadcastTimer){ clearTimeout(_trailingBroadcastTimer); _trailingBroadcastTimer = null; }
  _stopAudioMonitor();
  stopFaceDetection(false);
  if(_visibilityHandler){ document.removeEventListener('visibilitychange', _visibilityHandler); _visibilityHandler = null; }
  if(_blurHandler)      { window.removeEventListener('blur',  _blurHandler);  _blurHandler  = null; }
  if(_focusHandler)     { window.removeEventListener('focus', _focusHandler); _focusHandler = null; }
  if(_mousemoveHandler) { document.removeEventListener('mousemove',  _mousemoveHandler);  _mousemoveHandler  = null; }
  if(_mousedownHandler) { document.removeEventListener('mousedown',  _mousedownHandler);  _mousedownHandler  = null; }
  if(_keydownHandler)   { document.removeEventListener('keydown',    _keydownHandler);    _keydownHandler    = null; }
  if(_touchstartHandler){ document.removeEventListener('touchstart', _touchstartHandler); _touchstartHandler = null; }
  if(_scrollHandler)    { document.removeEventListener('scroll',     _scrollHandler, true); _scrollHandler   = null; }
  if(_clickHandler)     { document.removeEventListener('click',      _clickHandler);      _clickHandler      = null; }
}

/* Legacy wrapper — delegates to full engagement broadcast */
function broadcastAttention(isFocused){
  _broadcastEngagement();
}

/* ── Connectivity monitor & Individual Link Optimizer (All Roles: Teacher, Dept Head, Student) ── */
var _connInterval = null, _lastConnLevel = null;
var _offlineHandler = null;
var _onlineHandler  = null;
var _connChangeHandler = null;
var _connChangeTarget  = null;

function startConnMonitor(){
  // Universal: runs for Teacher, Department Head, and Student alike
  _offlineHandler = function(){
    updateConnUI('offline', null);
    broadcastConn('offline', null);
  };
  _onlineHandler  = function(){
    checkConn();
    if(inCall && !_sessionEndHandled){
      try {
        if(peer && peer.disconnected && !peer.destroyed) peer.reconnect();
      } catch(e){}
      if(IS_TEACHER && currentSessionId){
        setTimeout(function(){ _teacherCallExistingStudents(currentSessionId); }, 600);
      } else if(!IS_TEACHER && currentSessionId){
        var hasTeacherTile = teacherPeerId && document.getElementById('tile_' + teacherPeerId);
        if(!hasTeacherTile){
          _isReconnectingTeacher = false;
          _scheduleReconnectTeacher(currentSessionId, true);
        }
      }
    }
  };
  window.addEventListener('offline', _offlineHandler);
  window.addEventListener('online',  _onlineHandler);

  var conn = navigator.connection || navigator.mozConnection || navigator.webkitConnection;
  if(conn){
    _connChangeHandler = function(){ checkConn(); };
    _connChangeTarget  = conn;
    conn.addEventListener('change', _connChangeHandler);
  }

  // Initial check after 2s, then adaptive loop (8s normal / 16s large class) to prevent ping storms at 50 students
  setTimeout(function(){
    checkConn();
    if(!_connInterval){
      var connDelay = (_rosterCount > 15 || Object.keys(peers).length > 15) ? 16000 : 8000;
      _connInterval = setInterval(checkConn, connDelay);
    }
  }, 2000);
}

function stopConnMonitor(){
  if(_connInterval){ clearInterval(_connInterval); _connInterval = null; }
  if(_offlineHandler){ window.removeEventListener('offline', _offlineHandler); _offlineHandler = null; }
  if(_onlineHandler) { window.removeEventListener('online',  _onlineHandler);  _onlineHandler  = null; }
  if(_connChangeHandler && _connChangeTarget){
    _connChangeTarget.removeEventListener('change', _connChangeHandler);
    _connChangeHandler = null;
    _connChangeTarget  = null;
  }
}

/* ── Update individual peer tile connection badge ── */
function updatePeerConnBadge(peerId, level, pingMs){
  var cb = document.getElementById('conn_' + peerId);
  if(!cb) return;
  cb.classList.remove('show', 'good', 'fair', 'poor', 'offline');
  var barCounts = {good:4, fair:3, poor:2, offline:1};
  var labels    = {good:'Good', fair:'Fair', poor:'Poor', offline:'Offline'};
  var heights   = ['3px','5px','7px','9px'];
  var bars = '';
  for(var b = 0; b < 4; b++){
    var isLit = b < (barCounts[level] || 1);
    bars += '<div class="conn-mini-bar' + (isLit ? ' lit' : '') + '" style="height:' + heights[b] + ';"></div>';
  }
  var pingText = pingMs ? '<span style="opacity:.85;font-size:7.5px;margin-left:2px;">' + pingMs + 'ms</span>' : '';
  cb.innerHTML = '<div class="conn-mini-bars">' + bars + '</div><span class="conn-lbl-text">' + (labels[level] || level) + '</span>' + pingText;
  cb.classList.add('show', level);
}

/* ── Real-time WebRTC stats & Individual Peer Connection Optimizer ── */
async function getWebRTCStats(){
  var peerKeys = Object.keys(peers);
  if(!peerKeys.length) return null;

  var totalLossDelta = 0;
  var totalPacketsDelta = 0;
  var totalRtt = 0;
  var rttCount = 0;
  var peerLevels = [];

  for(var i = 0; i < peerKeys.length; i++){
    var pid = peerKeys[i];
    var callObj = peers[pid];
    if(!callObj || !callObj.peerConnection) continue;
    var pc = callObj.peerConnection;

    var peerRtt = null;
    var peerLossDelta = 0;
    var peerPacketsDelta = 0;
    var peerOutLoss = 0;
    var remoteRtt = null;
    var peerBwe = null;
    var peerJitterMs = 0;
    var peerCpuLimited = false;

    try {
      var stats = await pc.getStats();
      stats.forEach(function(report){
        // Measure active pair RTT (Round Trip Time in ms)
        if(report.type === 'candidate-pair' && report.state === 'succeeded' && (report.nominated !== false)){
          if(typeof report.currentRoundTripTime === 'number' && peerRtt === null){
            peerRtt = Math.round(report.currentRoundTripTime * 1000);
          }
          // Browser congestion-control estimate of usable upload toward this peer (reacts before loss appears)
          if(typeof report.availableOutgoingBitrate === 'number' && peerBwe === null){
            peerBwe = report.availableOutgoingBitrate;
          }
        }
        // Encoder held back by a slow device (common on old laptops / phones)
        if(report.type === 'outbound-rtp' && report.kind === 'video' && report.qualityLimitationReason === 'cpu'){
          peerCpuLimited = true;
        }
        // Audio arrival jitter from this peer (seconds) — drives the receive buffer size
        if(report.type === 'inbound-rtp' && report.kind === 'audio' && typeof report.jitter === 'number'){
          peerJitterMs = Math.max(peerJitterMs, Math.round(report.jitter * 1000));
        }
        // Loss the remote side reports on what we send to it (uplink quality toward this peer)
        if(report.type === 'remote-inbound-rtp'){
          if(typeof report.fractionLost === 'number') peerOutLoss = Math.max(peerOutLoss, report.fractionLost);
          if(typeof report.roundTripTime === 'number' && remoteRtt === null) remoteRtt = Math.round(report.roundTripTime * 1000);
        }
        // Inbound packet loss for video/audio streams from this peer
        if(report.type === 'inbound-rtp' && (report.kind === 'video' || report.kind === 'audio')){
          if(typeof report.packetsLost === 'number' && typeof report.packetsReceived === 'number'){
            var key = pid + '_' + (report.kind || 'media') + '_' + (report.ssrc || 0);
            var prev = _prevStats[key] || { lost: 0, received: 0 };

            var lostDelta = Math.max(0, report.packetsLost - prev.lost);
            var recDelta = Math.max(0, report.packetsReceived - prev.received);

            peerLossDelta += lostDelta;
            peerPacketsDelta += (recDelta + lostDelta);
            totalLossDelta += lostDelta;
            totalPacketsDelta += (recDelta + lostDelta);

            _prevStats[key] = { lost: report.packetsLost, received: report.packetsReceived };
          }
        }
      });

      if(peerRtt === null && remoteRtt !== null) peerRtt = remoteRtt;
      if(peerRtt !== null){ totalRtt += peerRtt; rttCount++; }

      // Compute link quality tier specifically for THIS individual peer
      var peerLossRate = Math.max(peerPacketsDelta > 0 ? (peerLossDelta / peerPacketsDelta) : 0, peerOutLoss);
      var peerLevel = 'good';
      if(peerRtt === null && pc.connectionState === 'disconnected'){
        peerLevel = 'offline';
      } else if((peerRtt !== null && peerRtt > 650) || peerLossRate > 0.15){
        peerLevel = 'poor';
      } else if((peerRtt !== null && peerRtt > 320) || peerLossRate > 0.05){
        peerLevel = 'fair';
      } else {
        peerLevel = 'good';
      }

      // Send direction (what this peer receives from us): their loss reports, round trip, and our bandwidth estimate
      // The estimate settles just above what we send, so judge it against this peer's current cap
      var capTier = _effectivePeerTier(pc), capBucket = _getPeerBucket();
      var sharingNow = !!(screenOn || screenStream || (pptState && pptState.active));
      // Screen content is bursty (estimate is unreliable), so only camera sends use it
      var needBps = (sharingNow || !camOn) ? null : (BITRATE_TABLE[capTier][capBucket] + 64000);
      var bweLow  = (peerBwe !== null && needBps !== null);
      var sendLevel = 'good';
      if(peerLevel === 'offline'){
        sendLevel = 'offline';
      } else if((peerRtt !== null && peerRtt > 650) || peerOutLoss > 0.15 || (bweLow && peerBwe < needBps * 0.5)){
        sendLevel = 'poor';
      } else if((peerRtt !== null && peerRtt > 320) || peerOutLoss > 0.05 || (bweLow && peerBwe < needBps * 0.7)){
        sendLevel = 'fair';
      }
      if(peerCpuLimited && sendLevel === 'good') sendLevel = 'fair';
      // Teacher / Dept Head: own level follows sending quality, not each student's uplink.
      // Student: single link to the class, so both directions count.
      var lvRank = { good: 0, fair: 1, poor: 2, offline: 3 };
      peerLevels.push(IS_TEACHER ? sendLevel : ((lvRank[peerLevel] || 0) > (lvRank[sendLevel] || 0) ? peerLevel : sendLevel));
      var isCritical = (peerLevel !== 'offline') && (peerOutLoss > 0.25 || (bweLow && peerBwe < 120000) || (peerRtt !== null && peerRtt > 1200));

      // Receive direction (what we get from this peer): inbound loss and jitter size the jitter buffer
      var inLoss = peerPacketsDelta > 0 ? (peerLossDelta / peerPacketsDelta) : 0;
      var recvLevel = (inLoss > 0.08 || peerJitterMs > 60) ? 'poor' : ((inLoss > 0.02 || peerJitterMs > 30) ? 'fair' : 'good');
      if(pc._lcRecvLevel !== recvLevel){
        pc._lcRecvLevel = recvLevel;
        tuneLowLatencyReceiver(pc);
      }

      // Optimize individual peer link dynamically (scale video bitrate/res down without degrading other peers)
      _votePeerTier(pid, sendLevel);
      _votePeerCritical(pid, isCritical);
      _applyQualityToPeer(pc);

      // Update individual peer UI badge
      updatePeerConnBadge(pid, peerLevel, peerRtt);

      // If teacher/dept head, update aggregate conn panel
      if(IS_TEACHER && typeof updateConnPanel === 'function'){
        var peerTile = document.getElementById('tile_' + pid);
        var pName = peerTile ? (peerTile.querySelector('.tile-label') ? peerTile.querySelector('.tile-label').textContent.trim() : pid) : pid;
        updateConnPanel(pid, pName, peerLevel, peerRtt);
      }
    } catch(e){}
  }

  return {
    rtt: rttCount > 0 ? Math.round(totalRtt / rttCount) : null,
    lossRate: totalPacketsDelta > 0 ? (totalLossDelta / totalPacketsDelta) : 0,
    levels: peerLevels
  };
}

/* ── Fallback ping server (averaged over 2 fast samples) ── */
async function pingServer(){
  var SAMPLES = 2;
  var TIMEOUT = 2500;
  var total = 0;
  var count = 0;
  for(var i = 0; i < SAMPLES; i++){
    var controller = new AbortController();
    var tid = setTimeout(function(){ controller.abort(); }, TIMEOUT);
    try {
      var start = Date.now();
      await fetch(LIVE_HANDLER_ENDPOINT + '?action=ping&_=' + start, {
        method: 'GET', cache: 'no-store', signal: controller.signal
      });
      total += (Date.now() - start);
      count++;
    } catch(e){
    } finally {
      clearTimeout(tid);
    }
    if(i < SAMPLES - 1) await new Promise(function(r){ setTimeout(r, 150); });
  }
  if(count === 0) return null;
  return Math.round(total / count);
}

/* ── Real-time connection analysis & adaptive quality optimizer ── */
async function checkConn(){
  if(!inCall) return;

  var rtcStats = await getWebRTCStats();
  var pingMs = null;

  if(rtcStats && rtcStats.rtt !== null){
    pingMs = rtcStats.rtt;
  } else {
    pingMs = await pingServer();
  }

  var level = 'good';
  var displayPing = pingMs;
  var effectivePing = pingMs;
  var lossRate = rtcStats ? rtcStats.lossRate : 0;

  var levelRank = { good: 0, fair: 1, poor: 2, offline: 3 };
  var medianLevel = null;
  if(rtcStats && rtcStats.levels && rtcStats.levels.length){
    // Our own link is only judged weak when ~70% of connections struggle (then the problem is on our side)
    var sortedLv = rtcStats.levels.slice().sort(function(a, b){ return (levelRank[a] || 0) - (levelRank[b] || 0); });
    medianLevel = sortedLv[Math.floor((sortedLv.length - 1) * 0.3)];
  }

  if(!navigator.onLine || (effectivePing === null && (!rtcStats || rtcStats.rtt === null))){
    level = 'offline';
  } else if(medianLevel){
    level = medianLevel;
  } else if((effectivePing !== null && effectivePing > 600) || lossRate > 0.15){
    level = 'poor';
  } else if((effectivePing !== null && effectivePing > 300) || lossRate > 0.05){
    level = 'fair';
  } else {
    var conn = navigator.connection || navigator.mozConnection || navigator.webkitConnection;
    if(conn){
      var type = conn.effectiveType || '';
      if(type === 'slow-2g' || type === '2g') level = 'poor';
      else if(type === '3g') level = 'fair';
      else level = 'good';
    } else {
      level = 'good';
    }
  }

  // Update topbar UI indicator for current user (Teacher, Dept Head, or Student)
  updateConnUI(level, displayPing);

  // Broadcast real-time connection status across all peers via data channels
  broadcastConn(level, displayPing);

  // Adapt global local tracks when overall local uplink condition shifts
  if(level !== _lastConnLevel){
    _lastConnLevel = level;
    if(typeof adaptQualityToSignal === 'function'){
      adaptQualityToSignal(level);
    }
    if(level === 'good' || level === 'fair'){
      setTimeout(checkConn, 2500);
    }
  }
}

function updateConnUI(level, pingMs){
  var el = document.getElementById('connIndicator');
  var lb = document.getElementById('connLabel');
  if(!el) return;
  el.style.display = 'flex';
  el.className = '';
  el.id = 'connIndicator';
  el.classList.add(level);
  var bars = [document.getElementById('cb1'), document.getElementById('cb2'), document.getElementById('cb3'), document.getElementById('cb4')];
  bars.forEach(function(b){ if(b) b.classList.remove('lit'); });
  var litCount = {good:4, fair:3, poor:2, offline:1}[level] || 1;
  for(var i = 0; i < litCount; i++){ if(bars[i]) bars[i].classList.add('lit'); }
  var labels = {good:'Good', fair:'Fair', poor:'Poor', offline:'Offline'};
  if(lb){
    lb.textContent = (labels[level] || level) + (pingMs ? ' (' + pingMs + 'ms)' : '');
  }
}

function broadcastConn(level, pingMs){
  var payload = JSON.stringify({
    type: 'conn',
    level: level,
    name: MY_NAME,
    ping: pingMs || null,
    peerId: MY_PEER_ID
  });
  // Broadcast to all active peers on open DataChannels so every participant has real-time visibility
  Object.keys(dataChannels).forEach(function(k){
    var dc = dataChannels[k];
    if(dc && dc.readyState === 'open'){
      try { dc.send(payload); } catch(e){}
    }
  });
}

/* ── Teacher: connectivity panel ── */
var _studentConn = {};

function updateConnPanel(peerId, name, level, ping){
  if(!IS_TEACHER) return;
  _studentConn[peerId] = {name:name, level:level, ping:ping};
  var dotsEl = document.getElementById('cpDots');
  var panel  = document.getElementById('connPanel');
  if(!dotsEl || !panel) return;
  panel.style.display = 'flex';
  dotsEl.innerHTML = '';
  Object.values(_studentConn).forEach(function(s){
    var d = document.createElement('div');
    d.className = 'cp-dot ' + s.level;
    d.title = s.name + ': ' + s.level + (s.ping ? ' (' + s.ping + 'ms)' : '');
    dotsEl.appendChild(d);
  });
  if(document.getElementById('connOverlay') && document.getElementById('connOverlay').classList.contains('open')){
    renderConnOverlay();
  }
}

function removeFromConnPanel(peerId){
  delete _studentConn[peerId];
  var dotsEl = document.getElementById('cpDots');
  var panel  = document.getElementById('connPanel');
  if(!dotsEl || !panel) return;
  if(!Object.keys(_studentConn).length){ panel.style.display = 'none'; dotsEl.innerHTML = ''; return; }
  dotsEl.innerHTML = '';
  Object.values(_studentConn).forEach(function(s){
    var d = document.createElement('div');
    d.className = 'cp-dot ' + s.level;
    dotsEl.appendChild(d);
  });
}

function renderConnOverlay(){
  var body = document.getElementById('connOverlayBody');
  if(!body) return;
  var keys = Object.keys(_studentConn);
  if(!keys.length){ body.innerHTML = '<p style="color:#64748b;font-size:13px;text-align:center;padding:20px 0;">No students connected yet.</p>'; return; }
  var levelOrder = {good:0, fair:1, poor:2, offline:3};
  var sorted = keys.slice().sort(function(a,b){ return (levelOrder[_studentConn[a].level]||0) - (levelOrder[_studentConn[b].level]||0); });
  var html = '';
  sorted.forEach(function(pid){
    var s = _studentConn[pid];
    var colors = {good:'#10b981', fair:'#f59e0b', poor:'#ef4444', offline:'#475569'};
    var labels = {good:'Good', fair:'Fair', poor:'Poor', offline:'Offline'};
    var barCounts = {good:4, fair:3, poor:2, offline:1};
    var heights = ['4px','7px','10px','13px'];
    var bars = '';
    for(var b = 0; b < 4; b++){
      var lit = b < (barCounts[s.level]||1);
      bars += '<div style="width:3px;height:' + heights[b] + ';border-radius:1px;background:' + (lit ? '#fff' : 'rgba(255,255,255,.25)') + '"></div>';
    }
    var init = s.name.split(' ').map(function(w){ return w[0]||''; }).join('').substring(0,2).toUpperCase();
    html += '<div style="display:flex;align-items:center;gap:12px;padding:10px 0;border-bottom:1px solid rgba(255,255,255,.06);">'
      + '<div style="width:34px;height:34px;border-radius:8px;background:linear-gradient(135deg,<?php echo $accent;?>,<?php echo $accentDk;?>);display:flex;align-items:center;justify-content:center;font-size:12px;font-weight:800;color:#fff;flex-shrink:0;">' + init + '</div>'
      + '<div style="flex:1;min-width:0;">'
        + '<div style="font-size:13px;font-weight:600;color:#f1f5f9;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;">' + s.name + '</div>'
        + '<div style="font-size:11px;color:#64748b;">' + (s.ping ? s.ping + 'ms ping' : 'No ping data') + '</div>'
      + '</div>'
      + '<div style="display:flex;align-items:center;gap:7px;background:rgba(255,255,255,.06);border:1px solid rgba(255,255,255,.1);border-radius:8px;padding:5px 10px;">'
        + '<div style="display:flex;align-items:flex-end;gap:2px;height:13px;">' + bars + '</div>'
        + '<span style="font-size:11px;font-weight:700;color:' + colors[s.level] + ';">' + labels[s.level] + '</span>'
      + '</div>'
      + '</div>';
  });
  body.innerHTML = html;
}

function toggleConnOverlay(){
  var overlay = document.getElementById('connOverlay');
  if(overlay.classList.contains('open')){ closeModal('connOverlay'); }
  else { renderConnOverlay(); openModal('connOverlay'); }
}
</script>
<script>
/* ── Peer discovery helpers (mesh topology) ─────────────────────────────── */
var _peerHeartbeatInterval = null;
var _discoveryInterval     = null;

function _startPeerHeartbeat(sessionId){
  clearInterval(_peerHeartbeatInterval);
  var baseDelay = _rosterCount > 25 ? 12000 : (_rosterCount > 10 ? 8000 : 5000);
  var jitteredDelay = baseDelay + Math.floor(Math.random() * 1400);
  _peerHeartbeatInterval = setInterval(function(){
    if(!inCall) return;
    $.post('live_handler.php', {
      action: 'peer_heartbeat',
      session_id: sessionId,
      peer_id: MY_PEER_ID || '',
      name: MY_NAME || '',
      is_video_on: camOn ? 1 : 0,
      is_audio_on: micOn ? 1 : 0,
      is_screen_on: (screenOn || (pptState && pptState.active)) ? 1 : 0
    }, function(r){
      if(!r || !inCall) return;
      if(typeof r.attendee_count === 'number'){
        _rosterCount = r.attendee_count;
        var pcEl = document.getElementById('partCount');
        if(pcEl && r.attendee_count > 0) pcEl.textContent = Math.max(r.attendee_count, Object.keys(peers).length + 1);
      }
      if(!IS_TEACHER && (r.status === 'ended' || r.status === 'none') && !_sessionEndHandled){
        terminateStudentCall('The teacher has ended the online class.');
        return;
      }
      if(!IS_TEACHER && r.teacher_peer_id && !_sessionEndHandled){
        var hasTeacherConn = peers[r.teacher_peer_id] && document.getElementById('tile_' + r.teacher_peer_id);
        if(!hasTeacherConn && !_isReconnectingTeacher && peer && !peer.destroyed && typeof _studentConnectToTeacherFn === 'function'){
          teacherPeerId = r.teacher_peer_id;
          _studentConnectToTeacherFn(r.teacher_peer_id);
        }
      }
      if(r.presenter_peer_id){
        _syncServerPresenter([{ peer_id: r.presenter_peer_id, name: r.presenter_name || 'Presenter', role: r.presenter_role || 'TEACHER', is_screen_on: 1 }]);
      } else {
        _syncServerPresenter([]);
      }
    }, 'json');
  }, jitteredDelay);
}

/* ── Remote Peer Media State Synchronizer (DB Fallback) ── */
function _syncPeersMediaState(peersList){
  if(!inCall || !Array.isArray(peersList)) return;
  peersList.forEach(function(p){
    if(!p.peer_id || p.peer_id === MY_PEER_ID) return;
    var tile = document.getElementById('tile_' + p.peer_id);
    if(tile){
      // Live DataChannel updates are authoritative; the polled DB row lags by several seconds
      var dcLive = dataChannels[p.peer_id] && dataChannels[p.peer_id].readyState === 'open';
      var known = _peerMediaStates[p.peer_id];
      if(dcLive || (known && known.ts && (Date.now() - known.ts) < 12000)) return;
      _peerMediaStates[p.peer_id] = known = (known || {});
      // Sync camera open/close state even if WebRTC DataChannel is blocked
      if(typeof p.is_video_on !== 'undefined' && p.is_video_on !== null){
        var isVidOn = (parseInt(p.is_video_on) === 1);
        var prevVidKnown = known.cam;
        known.cam = isVidOn;
        if(!isVidOn || prevVidKnown !== true) setPeerCamState(p.peer_id, isVidOn);
      }
      // Sync microphone muted badge
      if(typeof p.is_audio_on !== 'undefined' && p.is_audio_on !== null){
        var isAudMuted = (parseInt(p.is_audio_on) === 0);
        known.mic = !isAudMuted;
        var badge = document.getElementById('micoff_' + p.peer_id);
        if(badge) badge.classList.toggle('show', isAudMuted);
        if(isAudMuted && typeof setPeerSpeakingState === 'function') setPeerSpeakingState(p.peer_id, false);
      }
    }
  });
}

/* ── Server-backed Presenter Synchronization (lightweight fallback; heartbeat already syncs presenter) ── */
function _startPresenterPoll(sessionId){
  if(_presenterPollInterval) return;
  var pollMs = (_webinarActive() || _rosterCount > 20) ? 18000 : 8000;
  _presenterPollInterval = setInterval(function(){
    if(!inCall || !sessionId){
      clearInterval(_presenterPollInterval);
      _presenterPollInterval = null;
      return;
    }
    $.get('live_handler.php', {action:'get_peers', session_id:sessionId}, function(r){
      if(r && r.peers){
        _noteRosterSize(r.peers);
        _syncServerPresenter(r.peers);
        _syncPeersMediaState(r.peers);
      }
    }, 'json');
  }, pollMs);
}

function _syncServerPresenter(peersList){
  if(!inCall) return;
  var grid = document.getElementById('videoGrid');
  if(!grid) return;

  var presentingPeer = Array.isArray(peersList) ? peersList.find(function(p){ return parseInt(p.is_screen_on) === 1; }) : null;

  // If local user is presenting, local tile takes precedence
  if(screenOn || (pptState.active && pptState.isPresenter)) return;

  if(presentingPeer && presentingPeer.peer_id !== MY_PEER_ID){
    var peerTile = document.getElementById('tile_' + presentingPeer.peer_id);
    if(peerTile && !peerTile.classList.contains('screen-tile')){
      peerTile.classList.add('screen-tile');
      var video = peerTile.querySelector('video');
      if(video) video.classList.remove('portrait');

      var badge = peerTile.querySelector('.screen-badge');
      if(!badge){
        badge = document.createElement('div');
        badge.className = 'screen-badge';
        peerTile.appendChild(badge);
      }
      badge.innerHTML = '<i class="fa fa-desktop"></i> ' + escHtml(presentingPeer.name || 'Participant') + ' is sharing';

      currentPresenter = {
        peerId: presentingPeer.peer_id,
        name: presentingPeer.name || 'Presenter',
        isTeacher: presentingPeer.role === 'TEACHER',
        title: 'Presentation'
      };
      _updatePresenterLockUI();

      grid.classList.add('screen-mode');
      updateGrid();
    }
  } else if(!presentingPeer && !manualPinnedPeerId){
    // Remote presenter stopped on server — clear stale screen-tile if not locally pinned
    var remoteScreenTiles = grid.querySelectorAll('.screen-tile:not(#tile_screen):not(#tile_ppt)');
    if(remoteScreenTiles.length > 0 && (!currentPresenter || currentPresenter.peerId !== MY_PEER_ID)){
      var changed = false;
      remoteScreenTiles.forEach(function(st){
        if(!st.classList.contains('manual-pinned')){
          st.classList.remove('screen-tile');
          var video = st.querySelector('video'); if(video) video.classList.remove('portrait');
          var badge = st.querySelector('.screen-badge'); if(badge) badge.remove();
          changed = true;
        }
      });
      if(changed){
        if(currentPresenter && currentPresenter.peerId !== MY_PEER_ID) currentPresenter = null;
        _updatePresenterLockUI();
        if(grid.querySelectorAll('.screen-tile').length === 0) grid.classList.remove('screen-mode');
        updateGrid();
      }
    }
  }
}

var _peerCallAttempts = {};

function _connectToSinglePeer(targetPeerId, targetName, targetCode){
  if(_webinarActive()) return;
  if(!inCall || !peer || IS_TEACHER || targetPeerId === currentRoomId || targetPeerId === teacherPeerId || targetPeerId === MY_PEER_ID) return;
  if(document.getElementById('tile_' + targetPeerId) || peers[targetPeerId]) return;

  var now = Date.now();
  if(_peerCallAttempts[targetPeerId] && (now - _peerCallAttempts[targetPeerId] < 4000)) return;
  _peerCallAttempts[targetPeerId] = now;

  var outCall = peer.call(targetPeerId, myStream, {
    metadata: { name: MY_NAME, code: MY_CODE, role: 'STUDENT', camOn: camOn, micOn: micOn }
  });
  if(!outCall) return;

  peers[targetPeerId] = outCall;
  _applyScreenTrackToPeer(outCall);

  outCall.on('stream', function(rs){
    var existingTile = document.getElementById('tile_' + outCall.peer);
    var knownM = _peerMediaStates[outCall.peer];
    if(existingTile){
      var existingVid = existingTile.querySelector('video');
      if(existingVid){
        existingVid.srcObject = rs;
        existingVid.play().catch(function(){});
        _attachRemoteAudio(rs, outCall.peer);
        var hasVidExisting = (knownM && typeof knownM.cam !== 'undefined')
          ? knownM.cam
          : true;
        setPeerCamState(outCall.peer, hasVidExisting);
        if(knownM && typeof knownM.mic !== 'undefined'){
          var mBadge = document.getElementById('micoff_' + outCall.peer);
          if(mBadge) mBadge.classList.toggle('show', !knownM.mic);
        }
        setupDataChannel(outCall, outCall.peer);
        capBitrate(outCall.peerConnection);
        watchLowLatencyReceiver(outCall.peerConnection);
        _attachPeerIceMonitor(outCall, outCall.peer, targetCode, targetName, false);
        return;
      }
    }
    addTile(rs, targetName || 'Student', false, outCall.peer, targetCode || null);
    var hasVid = (knownM && typeof knownM.cam !== 'undefined')
      ? knownM.cam
      : true;
    setPeerCamState(outCall.peer, hasVid);
    if(knownM && typeof knownM.mic !== 'undefined'){
      var mBadge = document.getElementById('micoff_' + outCall.peer);
      if(mBadge) mBadge.classList.toggle('show', !knownM.mic);
    }
    setupDataChannel(outCall, outCall.peer);
    capBitrate(outCall.peerConnection);
    watchLowLatencyReceiver(outCall.peerConnection);

    // Resilient ICE state monitor & auto-recovery for mesh calls
    _attachPeerIceMonitor(outCall, outCall.peer, targetCode, targetName, false);
  });

  outCall.on('close', function(){
    removeTile(outCall.peer);
    delete dataChannels[outCall.peer];
    delete peers[outCall.peer];
  });
  outCall.on('error', function(err){
    console.warn('[peer call error]', targetPeerId, err);
    removeTile(outCall.peer);
    delete dataChannels[outCall.peer];
    delete peers[outCall.peer];
  });
}

function _discoverAndCallPeers(sessionId){
  if(_webinarActive()) return;
  if(!inCall || IS_TEACHER || _isDiscoveringPeers) return;
  _isDiscoveringPeers = true;
    $.get('live_handler.php', {action:'get_peers', session_id:sessionId}, function(r){
    if(r && r.peers) _noteRosterSize(r.peers);
    _isDiscoveringPeers = false;
    if(!r.success || !r.peers) return;
    _syncServerPresenter(r.peers);
    _syncPeersMediaState(r.peers);
    r.peers.forEach(function(p){
      // Skip teacher (already connected via teacherCall)
      if(p.peer_id === currentRoomId || p.peer_id === teacherPeerId || p.role === 'TEACHER' || p.peer_id === MY_PEER_ID) return;
      // Skip if we already have a tile or an active call for this peer
      if(document.getElementById('tile_' + p.peer_id)) return;
      if(peers[p.peer_id]) return;

      var myPeerId = peer ? peer.id : '';
      var timeSinceAttempt = Date.now() - (_peerCallAttempts[p.peer_id] || 0);
      // Higher peer ID initiates first; if not connected within 6s, either side can initiate
      if(myPeerId < p.peer_id && timeSinceAttempt < 6000) return;

      _connectToSinglePeer(p.peer_id, p.name, p.user_code);
    });
  }, 'json').always(function(){
    _isDiscoveringPeers = false;
  });

  // Poll for new peers every 4s while in call (fast peer discovery)
  if(!_discoveryInterval){
    _discoveryInterval = setInterval(function(){
      if(!inCall){ clearInterval(_discoveryInterval); _discoveryInterval = null; return; }
      _discoverAndCallPeers(sessionId);
    }, 4000);
  }
}

/* ── Bitrate cap — runs once after ICE connects; ongoing adaptation handled by _applyQualityToPeers ── */
async function capBitrate(pc){
  // Wait until connected — setParameters before this silently fails or causes renegotiation
  if(pc.iceConnectionState !== 'connected' && pc.iceConnectionState !== 'completed'){
    var waited = 0;
    await new Promise(function(resolve){
      var check = setInterval(function(){
        waited += 200;
        if(pc.iceConnectionState === 'connected' || pc.iceConnectionState === 'completed' || waited > 8000){
          clearInterval(check);
          resolve();
        }
      }, 200);
    });
  }
  if(pc.iceConnectionState === 'failed' || pc.iceConnectionState === 'closed') return;
  try { await _applyQualityToPeer(pc, null, true); } catch(e){ console.warn('[capBitrate]', e); }
  tuneLowLatencyReceiver(pc);
}

/* ══════════════════════════════════════════════════════════════════════════
   Observable Head-Pose & Face Visibility Engine (MediaPipe Face Mesh)
   - Singleton MediaPipe instance (never duplicated; cleanly released on end)
   - Adaptive 1.6–4.2 FPS pacing (240–600ms) + complete pause on hidden tab
   - Multi-landmark validation + 3-axis roll-compensated yaw/pitch/roll
   - EMA angle smoothing + majority-vote temporal smoothing + hysteresis
   - 8 observable states: Face Detected, No Face Detected, Looking Forward,
     Looking Left, Looking Right, Looking Up, Looking Down, Tracking Unavailable
   - Context-only observable indicator (never a punitive engagement grade)
   ══════════════════════════════════════════════════════════════════════════ */
var _hwCores = (navigator && navigator.hardwareConcurrency) ? navigator.hardwareConcurrency : 4;
var _isLowPowerDevice = (typeof IS_MOBILE !== 'undefined' && IS_MOBILE) || (_hwCores <= 4);

var FACE_SETTINGS = {
  minInterval: _isLowPowerDevice ? 300 : 240, // ~3.3–4.2 FPS cap (dramatically lower CPU/GPU)
  maxInterval: 650,                           // ~1.5 FPS floor under load
  baseInterval: _isLowPowerDevice ? 360 : 300,
  smoothingFrames: 5,                         // Sliding window majority vote
  angleEmaAlpha: 0.35,                        // Exponential smoothing on yaw/pitch/roll
  yawThreshold: 0.145,                        // Roll-compensated nose/cheek + z-depth yaw
  yawZWeight: 0.32,                           // 3D z-differential blend weight
  pitchUpThreshold: 0.125,                    // Upward pitch offset from baseline
  pitchDownThreshold: 0.155,                  // Downward pitch offset (accounts for webcam above screen)
  pitchZWeight: 0.25,                         // 3D z-differential pitch blend
  rollMaxDeg: 35,                             // Extreme tilt returns Uncertain instead of false yaw
  minFaceWidth: 0.055,                        // Reject tiny distant background faces
  maxFaceWidth: 0.90,                         // Reject cropped extreme close-ups
  calibFrames: 10,                            // Neutral frames for personal baseline
  calibTimeoutMs: 8000,                       // Fallback timeout
  noFaceGracePeriodMs: 2000,                  // 2.0s grace period for transient occlusion/movement
  lowLightThreshold: 12,                      // Average luminance below this = too dark / covered
  lowLightGraceMs: 1200                       // Sustained darkness before Tracking Unavailable
};

var FACE_DEFAULT_BASE = { yaw: 0.50, pitch: 0.52 };

var faceMeshInstance        = null;
var faceMeshReady           = false;
var faceMeshLoading         = false;
var faceMeshInitPromise     = null;
var _nativeFaceDetector     = null;
var _faceDetectionActive    = false;
var _faceHistory            = [];
var _currentAttentionState  = 'TRACKING_UNAVAILABLE';
var _pendingState           = 'TRACKING_UNAVAILABLE';
var _hysteresisCounter      = 0;
var _noFaceStartTime        = null;
var _lowLightStartTime      = null;
var _faceScheduleTimer      = null;
var _faceAdaptiveInterval   = FACE_SETTINGS.baseInterval;
var _isFaceInferencing      = false;
var _faceAspect             = 4 / 3;
var _unavailableReason      = 'Initializing';
var _multipleFacesDetected  = false;
var _emaYaw                 = null;
var _emaPitch               = null;
var _emaRollDeg             = 0;
var _lastRawPose            = { yawOff: 0, pitchOff: 0, rollDeg: 0, faceCount: 0, lum: 255 };

/* Per-student auto-calibration (neutral frames collected on start) */
var _faceCalibFrames        = [];
var _faceCalibrated         = false;
var _faceCalibStart         = 0;
var _baseNoseXRatio         = FACE_DEFAULT_BASE.yaw;
var _baseNoseYRatio         = FACE_DEFAULT_BASE.pitch;

/* Development-only Performance Diagnostics State */
var _aiDiagnostics = {
  enabled: true,
  inferenceTimes: [],
  lastInferenceMs: 0,
  avgInferenceMs: 0,
  fps: 0,
  completedInferences: 0,
  skippedFrames: 0,
  broadcastCount: 0,
  broadcastRate: 0,
  lastBroadcastCheck: Date.now(),
  lastBroadcastCountSnapshot: 0,
  completedSinceLastTick: 0
};

function initializeFaceMesh() {
  if (faceMeshReady && faceMeshInstance) return Promise.resolve(true);
  if (faceMeshInitPromise) return faceMeshInitPromise;
  faceMeshLoading = true;

  faceMeshInitPromise = new Promise(function(resolve) {
    try {
      if (typeof FaceMesh === 'undefined') {
        console.warn('[FaceMesh] Library unavailable; continuing without Face AI.');
        faceMeshLoading = false;
        faceMeshInitPromise = null;
        resolve(false);
        return;
      }

      faceMeshInstance = new FaceMesh({
        locateFile: function(file) {
          return 'https://cdn.jsdelivr.net/npm/@mediapipe/face_mesh@0.4.1633559619/' + file;
        }
      });

      faceMeshInstance.setOptions({
        maxNumFaces: 2,              // Detects multiple faces cleanly while tracking primary face
        refineLandmarks: false,      // Disabled iris sub-mesh: ~45% faster inference, lower GPU/CPU load
        minDetectionConfidence: 0.55,
        minTrackingConfidence: 0.55
      });

      faceMeshInstance.onResults(processFaceResults);
      faceMeshReady = true;
      faceMeshLoading = false;
      console.log('[FaceMesh] Singleton detector initialized (maxNumFaces=2, refineLandmarks=false).');
      resolve(true);
    } catch (e) {
      console.warn('[FaceMesh] Initialization failed:', e);
      faceMeshInstance = null;
      faceMeshReady = false;
      faceMeshLoading = false;
      faceMeshInitPromise = null;
      resolve(false);
    }
  });
  return faceMeshInitPromise;
}

/* Validate core facial landmarks & build roll-compensated isotropic coordinate frame */
var FACE_REQUIRED_LM = [1, 168, 10, 152, 234, 454, 33, 133, 362, 263, 61, 291];

function _faceGeometry(landmarks, aspect) {
  if (!landmarks || landmarks.length < 468) return null;
  for (var n = 0; n < FACE_REQUIRED_LM.length; n++) {
    var pt = landmarks[FACE_REQUIRED_LM[n]];
    if (!pt || !isFinite(pt.x) || !isFinite(pt.y)) return null;
  }
  var a = aspect || 1;
  var eL = landmarks[33], eR = landmarks[263];
  var dxEye = (eR.x - eL.x) * a;
  var dyEye = (eR.y - eL.y);
  var eyeDist = Math.hypot(dxEye, dyEye);
  if (eyeDist < 0.015) return null;

  // Normalize sign of dxEye so horizontally mirrored camera feeds compute true head tilt (not 180° roll)
  var roll = (dxEye < 0) ? Math.atan2(-dyEye, -dxEye) : Math.atan2(dyEye, dxEye);
  var cx = ((eL.x + eR.x) / 2) * a, cy = (eL.y + eR.y) / 2;
  var cos = Math.cos(-roll), sin = Math.sin(-roll);
  var P = function(i) {
    var p = landmarks[i];
    if (!p) return null;
    var x = p.x * a - cx, y = p.y - cy;
    return { x: x * cos - y * sin, y: x * sin + y * cos, z: isFinite(p.z) ? p.z : 0 };
  };
  return { P: P, roll: roll, rollDeg: roll * (180 / Math.PI) };
}

function _faceMetrics(landmarks, aspect) {
  var g = _faceGeometry(landmarks, aspect);
  if (!g) return null;
  var nose = g.P(1), bridge = g.P(168), fh = g.P(10), chin = g.P(152), cL = g.P(234), cR = g.P(454);
  var faceW = cR.x - cL.x;
  var absW = Math.abs(faceW);
  var faceH = chin.y - fh.y;
  if (absW < FACE_SETTINGS.minFaceWidth || absW > FACE_SETTINGS.maxFaceWidth || faceH < FACE_SETTINGS.minFaceWidth || faceH > 0.98) {
    return null;
  }

  // Mirror-invariant horizontal yaw ratio: 0 at right cheek (234), 1 at left cheek (454).
  // Increases (>0.5) when subject turns head toward THEIR LEFT; decreases (<0.5) toward THEIR RIGHT.
  var yaw2D = (nose.x - cL.x) / faceW;
  var yawZ  = (cR.z - cL.z) / absW;
  var combinedYaw = yaw2D + (yawZ * FACE_SETTINGS.yawZWeight);

  // Pitch ratio using both nose tip and nose bridge relative to forehead-chin span + z-tilt
  var noseRefY = (nose.y * 0.72) + (bridge.y * 0.28);
  var pitch2D  = (noseRefY - fh.y) / faceH;
  var pitchZ   = (chin.z - fh.z) / faceH;
  var combinedPitch = pitch2D + (pitchZ * FACE_SETTINGS.pitchZWeight);

  return {
    faceW: absW,
    faceH: faceH,
    yaw: combinedYaw,
    pitch: combinedPitch,
    rollDeg: g.rollDeg
  };
}

function _selectPrimaryFace(multiLandmarks) {
  if (!multiLandmarks || multiLandmarks.length === 0) return null;
  if (multiLandmarks.length === 1) return multiLandmarks[0];
  var best = multiLandmarks[0];
  var bestSpan = 0;
  for (var i = 0; i < multiLandmarks.length; i++) {
    var lm = multiLandmarks[i];
    if (lm && lm[234] && lm[454]) {
      var span = Math.abs(lm[454].x - lm[234].x);
      if (span > bestSpan) { bestSpan = span; best = lm; }
    }
  }
  return best;
}

function _median(arr) {
  var s = arr.slice().sort(function(a, b){ return a - b; });
  return s.length ? s[Math.floor(s.length / 2)] : null;
}

function _finishFaceCalibration() {
  var f = _faceCalibFrames;
  if (f.length >= 4) {
    _baseNoseXRatio = _median(f.map(function(v){ return v.yaw; }));
    _baseNoseYRatio = _median(f.map(function(v){ return v.pitch; }));
  }
  _faceCalibrated = true;
  _updateStudentTrackingPill();
  console.log('[FaceMesh] Calibrated — yaw:', _baseNoseXRatio.toFixed(3), 'pitch:', _baseNoseYRatio.toFixed(3), '(' + f.length + ' frames)');
}

function calculateHeadPose(landmarks) {
  if (!landmarks || landmarks.length === 0) return 'NO_FACE';
  var m = _faceMetrics(landmarks, _faceAspect);
  if (!m) return 'UNCERTAIN';
  var now = Date.now();

  // Temporal EMA smoothing on yaw, pitch, and roll angles to suppress frame-to-frame jitter
  var alpha = FACE_SETTINGS.angleEmaAlpha;
  if (_emaYaw === null || _emaPitch === null) {
    _emaYaw = m.yaw;
    _emaPitch = m.pitch;
    _emaRollDeg = m.rollDeg;
  } else {
    _emaYaw = _emaYaw + (m.yaw - _emaYaw) * alpha;
    _emaPitch = _emaPitch + (m.pitch - _emaPitch) * alpha;
    _emaRollDeg = _emaRollDeg + (m.rollDeg - _emaRollDeg) * alpha;
  }

  // Reject extreme head roll where yaw/pitch separation becomes unreliable
  if (Math.abs(_emaRollDeg) > FACE_SETTINGS.rollMaxDeg) {
    _lastRawPose.rollDeg = Math.round(_emaRollDeg);
    return 'UNCERTAIN';
  }

  // Phase 1: Auto-calibration (looser threshold while gathering neutral baseline)
  var loose = 1.0;
  if (!_faceCalibrated) {
    if (!_faceCalibStart) _faceCalibStart = now;
    _faceCalibFrames.push({ yaw: _emaYaw, pitch: _emaPitch });
    if (_faceCalibFrames.length >= FACE_SETTINGS.calibFrames || (now - _faceCalibStart) > FACE_SETTINGS.calibTimeoutMs) {
      _finishFaceCalibration();
    } else {
      loose = 1.35;
    }
  }

  // Phase 2: 3-axis head orientation classification against personal baseline
  var yawOff = _emaYaw - _baseNoseXRatio;
  var pitchOff = _emaPitch - _baseNoseYRatio;
  _lastRawPose.yawOff = Math.round(yawOff * 1000) / 1000;
  _lastRawPose.pitchOff = Math.round(pitchOff * 1000) / 1000;
  _lastRawPose.rollDeg = Math.round(_emaRollDeg);

  var yawT = FACE_SETTINGS.yawThreshold * loose;
  var pitchUpT = FACE_SETTINGS.pitchUpThreshold * loose;
  var pitchDownT = FACE_SETTINGS.pitchDownThreshold * loose;

  var state = 'LOOKING_FORWARD';
  var absYawNorm = Math.abs(yawOff) / yawT;
  var absPitchNorm = (pitchOff < 0) ? (Math.abs(pitchOff) / pitchUpT) : (pitchOff / pitchDownT);

  if (absYawNorm > 1.0 || absPitchNorm > 1.0) {
    if (absYawNorm >= absPitchNorm) {
      state = (yawOff > 0) ? 'LOOKING_LEFT' : 'LOOKING_RIGHT';
    } else {
      state = (pitchOff < 0) ? 'LOOKING_UP' : 'LOOKING_DOWN';
    }
  }

  // Phase 3: Gentle posture drift adaptation while looking forward
  if (_faceCalibrated && state === 'LOOKING_FORWARD') {
    var k = 0.008;
    _baseNoseXRatio += (_emaYaw - _baseNoseXRatio) * k;
    _baseNoseYRatio += (_emaPitch - _baseNoseYRatio) * k;
  }

  return state;
}

function _resetFaceBaseline() {
  _faceCalibFrames = [];
  _faceCalibrated  = false;
  _faceCalibStart  = 0;
  _baseNoseXRatio  = FACE_DEFAULT_BASE.yaw;
  _baseNoseYRatio  = FACE_DEFAULT_BASE.pitch;
  _emaYaw          = null;
  _emaPitch        = null;
  _emaRollDeg      = 0;
}

function recalibrateFaceAI() {
  _resetFaceBaseline();
  _faceHistory = [];
  _hysteresisCounter = 0;
  _updateStudentTrackingPill();
  console.log('[FaceMesh] Recalibration requested.');
  if (typeof showToast === 'function') {
    showToast('Face tracking recalibrated — face your screen naturally for 2–3 seconds.', 'blue');
  }
}
window.recalibrateFaceAI = recalibrateFaceAI;

function smoothAttentionState(newState) {
  _faceHistory.push(newState);
  if (_faceHistory.length > FACE_SETTINGS.smoothingFrames) {
    _faceHistory.shift();
  }
  var counts = {};
  var maxCount = 0;
  var dominantState = newState;
  for (var i = 0; i < _faceHistory.length; i++) {
    var st = _faceHistory[i];
    counts[st] = (counts[st] || 0) + 1;
    if (counts[st] > maxCount) {
      maxCount = counts[st];
      dominantState = st;
    }
  }
  return dominantState;
}

function updateAttentionUI(state, reason) {
  var prevState  = _currentAttentionState;
  var prevReason = _unavailableReason;

  if (state === 'TRACKING_UNAVAILABLE') {
    _lastFaceDetected = false;
    _unavailableReason = reason || _unavailableReason || 'Tracking Unavailable';
    _faceReason = _unavailableReason;
  } else if (state === 'NO_FACE') {
    _lastFaceDetected = false;
    _unavailableReason = '';
    _faceReason = 'No Face Detected';
  } else if (state === 'UNCERTAIN') {
    _lastFaceDetected = true;
    _unavailableReason = '';
    _faceReason = 'Uncertain';
  } else {
    _lastFaceDetected = true;
    _unavailableReason = '';
    var labelMap = {
      LOOKING_FORWARD: 'Looking Forward',
      LOOKING_LEFT:    'Looking Left',
      LOOKING_RIGHT:   'Looking Right',
      LOOKING_UP:      'Looking Up',
      LOOKING_DOWN:    'Looking Down'
    };
    _faceReason = labelMap[state] || 'Looking Forward';
    if (_stuTrackingStats.lastConfirmedDir && _stuTrackingStats.lastConfirmedDir !== state) {
      _stuTrackingStats.directionChanges++;
    }
    _stuTrackingStats.lastConfirmedDir = state;
  }

  _updateStudentTrackingPill();
  if (prevState !== state || prevReason !== _unavailableReason) {
    _broadcastEngagement(true);
  }
}

function processFaceResults(results) {
  var now = Date.now();
  var rawState = 'NO_FACE';
  var faces = (results && results.multiFaceLandmarks) ? results.multiFaceLandmarks : [];
  _lastRawPose.faceCount = faces.length;
  _multipleFacesDetected = (faces.length > 1);

  if (faces.length > 0) {
    var primaryLm = _selectPrimaryFace(faces);
    _noFaceStartTime = null;
    _lowLightStartTime = null;
    _stuTrackingStats.lastTrackingUpdate = now;
    rawState = calculateHeadPose(primaryLm);
  } else {
    if (!_noFaceStartTime) _noFaceStartTime = now;
    if (_lastFaceDetected && (now - _noFaceStartTime < FACE_SETTINGS.noFaceGracePeriodMs)) {
      rawState = _currentAttentionState;
    } else {
      rawState = 'NO_FACE';
      _stuTrackingStats.lastTrackingUpdate = now;
    }
  }

  var smoothedState = smoothAttentionState(rawState);

  // Multi-frame confirmation hysteresis to prevent rapid flickering
  if (smoothedState === _currentAttentionState) {
    _hysteresisCounter = 0;
    _pendingState = smoothedState;
    _updateStudentTrackingPill();
  } else {
    if (smoothedState === _pendingState) {
      _hysteresisCounter++;
      var threshold = (smoothedState === 'LOOKING_FORWARD') ? 2 : 3;
      if (_hysteresisCounter >= threshold) {
        _currentAttentionState = smoothedState;
        _hysteresisCounter = 0;
        updateAttentionUI(smoothedState);
      }
    } else {
      _pendingState = smoothedState;
      _hysteresisCounter = 1;
    }
  }
}

/* ── Hardware-aware offscreen canvas for fast FaceMesh inference ── */
var _faceOffscreenCanvas = null;
var _faceOffscreenCtx    = null;
var FACE_OFFSCREEN_MAX   = _isLowPowerDevice ? 320 : 384;
var FACE_OFFSCREEN_W     = FACE_OFFSCREEN_MAX;
var FACE_OFFSCREEN_H     = Math.round(FACE_OFFSCREEN_MAX * 0.75);
var _faceLumCanvas       = null;
var _faceLumCtx          = null;

function _getFaceOffscreen(videoEl) {
  if (!_faceOffscreenCanvas) {
    _faceOffscreenCanvas = document.createElement('canvas');
    _faceOffscreenCtx = _faceOffscreenCanvas.getContext('2d', { alpha: false, willReadFrequently: false });
  }
  var vw = (videoEl && videoEl.videoWidth) || 640, vh = (videoEl && videoEl.videoHeight) || 480;
  var s = Math.min(1, FACE_OFFSCREEN_MAX / Math.max(vw, vh));
  var w = Math.max(2, Math.round(vw * s)), h = Math.max(2, Math.round(vh * s));
  if (_faceOffscreenCanvas.width !== w || _faceOffscreenCanvas.height !== h) {
    _faceOffscreenCanvas.width = w;
    _faceOffscreenCanvas.height = h;
  }
  FACE_OFFSCREEN_W = w;
  FACE_OFFSCREEN_H = h;
  _faceAspect = w / h;
  return { canvas: _faceOffscreenCanvas, ctx: _faceOffscreenCtx };
}

/* Average brightness from a tiny 24×18 sample for low-light / covered-lens guard */
function _faceFrameLuminance(src) {
  if (!_faceLumCanvas) {
    _faceLumCanvas = document.createElement('canvas');
    _faceLumCanvas.width = 24;
    _faceLumCanvas.height = 18;
    _faceLumCtx = _faceLumCanvas.getContext('2d', { alpha: false, willReadFrequently: true });
  }
  _faceLumCtx.drawImage(src, 0, 0, 24, 18);
  var d = _faceLumCtx.getImageData(0, 0, 24, 18).data;
  var total = 0;
  for (var p = 0; p < d.length; p += 4) total += d[p] * 0.299 + d[p + 1] * 0.587 + d[p + 2] * 0.114;
  return total / (d.length / 4);
}

/* ── Non-Overlapping Adaptive AI Inference Scheduler (Zero Background Loops When Tab Hidden) ── */
function _pauseFaceDetectionForHiddenTab(){
  if(_faceScheduleTimer){
    clearTimeout(_faceScheduleTimer);
    _faceScheduleTimer = null;
  }
  _faceHistory = [];
  _updateStudentTrackingPill();
}

function _resumeFaceDetectionFromHiddenTab(){
  if(!IS_TEACHER && inCall && camOn && _faceDetectionActive && !document.hidden){
    _scheduleNextFaceInference(150);
  }
  _updateStudentTrackingPill();
}

function _scheduleNextFaceInference(delay) {
  if (!inCall || !camOn || !_faceDetectionActive || document.hidden) return;
  if (!faceMeshInstance && typeof FaceDetector === 'undefined') return;
  if (_faceScheduleTimer) clearTimeout(_faceScheduleTimer);
  _faceScheduleTimer = setTimeout(_runFaceInferenceTick, Math.max(80, delay));
}

async function _runFaceInferenceTick() {
  _faceScheduleTimer = null;
  if (!inCall || !camOn || !_faceDetectionActive || document.hidden) return;

  // Strict non-overlapping inference guard
  if (_isFaceInferencing) {
    _aiDiagnostics.skippedFrames++;
    _scheduleNextFaceInference(120);
    return;
  }

  var activeVid = document.querySelector('#tile_local video');
  if (!activeVid || activeVid.paused || activeVid.ended || activeVid.readyState < 2 || !activeVid.videoWidth) {
    _scheduleNextFaceInference(400);
    return;
  }

  _isFaceInferencing = true;
  var startTime = performance.now();

  try {
    var offscreen = _getFaceOffscreen(activeVid);
    offscreen.ctx.drawImage(activeVid, 0, 0, FACE_OFFSCREEN_W, FACE_OFFSCREEN_H);

    // Low-light / obstructed lens guard -> Tracking Unavailable (never punitive)
    var avgLum = 255;
    try { avgLum = _faceFrameLuminance(offscreen.canvas); } catch(eLum) {}
    _lastRawPose.lum = Math.round(avgLum);

    if (avgLum < FACE_SETTINGS.lowLightThreshold) {
      var nowLum = Date.now();
      if (!_lowLightStartTime) _lowLightStartTime = nowLum;
      if ((nowLum - _lowLightStartTime) >= FACE_SETTINGS.lowLightGraceMs) {
        _currentAttentionState = 'TRACKING_UNAVAILABLE';
        _faceHistory = [];
        updateAttentionUI('TRACKING_UNAVAILABLE', 'Low Light / Obstructed');
      }
      return;
    } else {
      _lowLightStartTime = null;
    }

    // Primary: MediaPipe FaceMesh inference
    if (faceMeshInstance && faceMeshReady) {
      await faceMeshInstance.send({ image: offscreen.canvas });
    } else if (typeof FaceDetector !== 'undefined') {
      // Secondary Fallback: Native Browser FaceDetector
      if (!_nativeFaceDetector) {
        try { _nativeFaceDetector = new FaceDetector({ fastMode: true, maxDetectedFaces: 2 }); } catch(e){}
      }
      if (_nativeFaceDetector) {
        var detectedFaces = await _nativeFaceDetector.detect(offscreen.canvas);
        _multipleFacesDetected = (detectedFaces && detectedFaces.length > 1);
        if (detectedFaces && detectedFaces.length > 0) {
          var box = detectedFaces[0].boundingBox;
          var faceAreaRatio = (box.width * box.height) / (FACE_OFFSCREEN_W * FACE_OFFSCREEN_H);
          var centerX = (box.x + box.width / 2) / FACE_OFFSCREEN_W;
          _stuTrackingStats.lastTrackingUpdate = Date.now();
          if (faceAreaRatio >= 0.025 && centerX >= 0.25 && centerX <= 0.75) {
            _currentAttentionState = 'LOOKING_FORWARD';
            updateAttentionUI('LOOKING_FORWARD');
          } else if (faceAreaRatio >= 0.025) {
            _currentAttentionState = (centerX > 0.5) ? 'LOOKING_LEFT' : 'LOOKING_RIGHT';
            updateAttentionUI(_currentAttentionState);
          } else {
            _currentAttentionState = 'NO_FACE';
            updateAttentionUI('NO_FACE');
          }
        } else {
          _currentAttentionState = 'NO_FACE';
          updateAttentionUI('NO_FACE');
        }
      }
    }
  } catch (e) {
    console.warn('[FaceMesh inference error]', e);
    _currentAttentionState = 'TRACKING_UNAVAILABLE';
    updateAttentionUI('TRACKING_UNAVAILABLE', 'Inference Error');
  } finally {
    var duration = performance.now() - startTime;
    _isFaceInferencing = false;

    if (_aiDiagnostics) {
      _aiDiagnostics.lastInferenceMs = Math.round(duration * 10) / 10;
      _aiDiagnostics.completedInferences++;
      _aiDiagnostics.completedSinceLastTick++;
      _aiDiagnostics.inferenceTimes.push(duration);
      if (_aiDiagnostics.inferenceTimes.length > 20) _aiDiagnostics.inferenceTimes.shift();
      var sum = 0;
      for (var i = 0; i < _aiDiagnostics.inferenceTimes.length; i++) sum += _aiDiagnostics.inferenceTimes[i];
      _aiDiagnostics.avgInferenceMs = Math.round((sum / _aiDiagnostics.inferenceTimes.length) * 10) / 10;
    }

    // Adaptive Frame Pacing (1.5–4.2 FPS; gently pace down in 25+ student sessions instead of disabling)
    var effectiveFloor = (_rosterCount > 25) ? Math.max(FACE_SETTINGS.minInterval, 420) : FACE_SETTINGS.minInterval;
    if (duration > 55) {
      _faceAdaptiveInterval = Math.min(FACE_SETTINGS.maxInterval, _faceAdaptiveInterval + 40);
    } else if (duration < 28) {
      _faceAdaptiveInterval = Math.max(effectiveFloor, _faceAdaptiveInterval - 20);
    } else if (_faceAdaptiveInterval < effectiveFloor) {
      _faceAdaptiveInterval = effectiveFloor;
    }

    var remainingDelay = Math.max(120, Math.round(_faceAdaptiveInterval - duration));
    _scheduleNextFaceInference(remainingDelay);
  }
}

async function startFaceDetection(videoEl) {
  if (IS_TEACHER || !inCall) return;
  if (!camOn) {
    _updateStudentTrackingPill();
    _broadcastEngagement(true);
    return;
  }
  // Prevent duplicate start loops if already actively running
  if (_faceDetectionActive && (_faceScheduleTimer || _isFaceInferencing)) return;

  stopFaceDetection(false);
  _faceDetectionActive   = true;
  _lastFaceDetected      = false;
  _currentAttentionState = 'NO_FACE';
  _unavailableReason     = '';
  _faceReason            = 'Calibrating...';
  _updateStudentTrackingPill();

  var ready = await initializeFaceMesh();
  if (!inCall || !camOn || !_faceDetectionActive) return;

  if (!ready && typeof FaceDetector === 'undefined') {
    _faceDetectionActive   = false;
    _currentAttentionState = 'TRACKING_UNAVAILABLE';
    _unavailableReason     = 'Face AI Library Unavailable';
    updateAttentionUI('TRACKING_UNAVAILABLE', _unavailableReason);
    if (!window._faceAiUnavailableNotified) {
      window._faceAiUnavailableNotified = true;
      showToast('📷 Face tracking unavailable in this browser; class continues normally.', 'blue');
    }
    return;
  }

  _faceAdaptiveInterval = (_rosterCount > 25) ? 450 : FACE_SETTINGS.baseInterval;
  if (!document.hidden) {
    _scheduleNextFaceInference(150);
  }
}

function stopFaceDetection(releaseResources) {
  _faceDetectionActive = false;
  if (_faceScheduleTimer) {
    clearTimeout(_faceScheduleTimer);
    _faceScheduleTimer = null;
  }
  _isFaceInferencing     = false;
  _faceHistory           = [];
  _resetFaceBaseline();
  _noFaceStartTime       = null;
  _lowLightStartTime     = null;
  _multipleFacesDetected = false;
  _hysteresisCounter     = 0;
  _currentAttentionState = 'TRACKING_UNAVAILABLE';
  _pendingState          = 'TRACKING_UNAVAILABLE';
  _lastFaceDetected      = false;
  _unavailableReason     = camOn ? 'Paused' : 'Camera Off';
  _faceReason            = _unavailableReason;

  // Release MediaPipe WebGL/WASM and offscreen canvas buffers when session ends
  if (releaseResources) {
    if (faceMeshInstance) {
      try { if (typeof faceMeshInstance.close === 'function') faceMeshInstance.close(); } catch(e){}
      faceMeshInstance = null;
    }
    faceMeshReady       = false;
    faceMeshLoading     = false;
    faceMeshInitPromise = null;
    _nativeFaceDetector = null;
    if (_faceOffscreenCanvas) { _faceOffscreenCanvas.width = 0; _faceOffscreenCanvas.height = 0; _faceOffscreenCanvas = null; _faceOffscreenCtx = null; }
    if (_faceLumCanvas)       { _faceLumCanvas.width = 0; _faceLumCanvas.height = 0; _faceLumCanvas = null; _faceLumCtx = null; }
  }
}

/* ══════════════════════════════════════════════════════════════════════════
   Development-Only Performance Diagnostics (HUD)
   - Real-time AI Inference Latency, FPS, Pose Angles, and Skipped Frames
   - Participant count, active PeerJS connections, and WebRTC ICE states
   - Telemetry broadcast transmission frequency
   - Toggleable via Shift+D or window.toggleDevDiagnostics()
   ══════════════════════════════════════════════════════════════════════════ */
var _diagInterval = null;
var _diagVisible  = false;

function toggleDevDiagnostics(forceState) {
  _diagVisible = (typeof forceState === 'boolean') ? forceState : !_diagVisible;
  var el = document.getElementById('lcDevDiagnostics');
  if (!el) return;
  el.classList.toggle('show', _diagVisible);

  if (_diagVisible) {
    _updateDevDiagnostics();
    if (!_diagInterval) {
      _diagInterval = setInterval(_updateDevDiagnostics, 1000);
    }
  } else {
    if (_diagInterval) {
      clearInterval(_diagInterval);
      _diagInterval = null;
    }
  }
}
window.toggleDevDiagnostics = toggleDevDiagnostics;

window.addEventListener('keydown', function(e) {
  if (e.shiftKey && (e.key === 'D' || e.key === 'd')) {
    if (e.target && (e.target.tagName === 'INPUT' || e.target.tagName === 'TEXTAREA')) return;
    e.preventDefault();
    toggleDevDiagnostics();
  }
});

if (window.location.search.indexOf('diag=1') !== -1 || window.location.search.indexOf('dev=1') !== -1) {
  setTimeout(function(){ toggleDevDiagnostics(true); }, 500);
}

function _updateDevDiagnostics() {
  var content = document.getElementById('diagContent');
  if (!content || !_diagVisible) return;

  var now = Date.now();
  var secDelta = Math.max(1, (now - _aiDiagnostics.lastBroadcastCheck) / 1000);

  _aiDiagnostics.fps = Math.round((_aiDiagnostics.completedSinceLastTick / secDelta) * 10) / 10;
  _aiDiagnostics.completedSinceLastTick = 0;

  var bCountDiff = _aiDiagnostics.broadcastCount - _aiDiagnostics.lastBroadcastCountSnapshot;
  _aiDiagnostics.broadcastRate = Math.round((bCountDiff / secDelta) * 10) / 10;
  _aiDiagnostics.lastBroadcastCountSnapshot = _aiDiagnostics.broadcastCount;
  _aiDiagnostics.lastBroadcastCheck = now;

  var peerKeys = Object.keys(peers);
  var peerDetails = [];
  peerKeys.forEach(function(pid) {
    var c = peers[pid];
    var pc = c ? c.peerConnection : null;
    var iceState = pc ? pc.iceConnectionState : 'closed';
    peerDetails.push(pid.substring(0, 8) + ' (' + iceState + ')');
  });

  var openDataChannels = Object.keys(dataChannels).filter(function(k){
    return dataChannels[k] && dataChannels[k].readyState === 'open';
  }).length;

  var latClass = _aiDiagnostics.avgInferenceMs < 55 ? 'good' : (_aiDiagnostics.avgInferenceMs < 95 ? 'warn' : 'bad');
  var fpsClass = _aiDiagnostics.fps >= 1.5 ? 'good' : (_aiDiagnostics.fps > 0 ? 'warn' : 'bad');
  var skipClass = _aiDiagnostics.skippedFrames === 0 ? 'good' : 'warn';

  var aiStatus = IS_TEACHER
    ? '<span class="diag-val">N/A (Teacher)</span>'
    : (camOn && inCall && _faceDetectionActive && !document.hidden
        ? '<span class="diag-val good">Active (' + (1000 / _faceAdaptiveInterval).toFixed(1) + ' FPS target)</span>'
        : '<span class="diag-val warn">Paused (' + (!inCall ? 'Not in call' : (!camOn ? 'Cam Off' : (document.hidden ? 'Tab Hidden' : 'Idle'))) + ')</span>');

  var calibStatus = _faceCalibrated
    ? '<span class="diag-val good">Yes (' + _baseNoseXRatio.toFixed(2) + ', ' + _baseNoseYRatio.toFixed(2) + ')</span>'
    : '<span class="diag-val warn">Calibrating (' + _faceCalibFrames.length + '/' + FACE_SETTINGS.calibFrames + ')</span>';

  var graceActive = (_noFaceStartTime && (now - _noFaceStartTime < FACE_SETTINGS.noFaceGracePeriodMs));

  var html = '';
  html += '<div class="diag-sec-title">Face AI Engine (MediaPipe)</div>';
  html += '<div class="diag-row"><span class="diag-lbl">Status:</span>' + aiStatus + '</div>';
  if (!IS_TEACHER) {
    html += '<div class="diag-row"><span class="diag-lbl">Inference Latency:</span><span class="diag-val ' + latClass + '">' + _aiDiagnostics.lastInferenceMs + ' ms (avg ' + _aiDiagnostics.avgInferenceMs + ' ms)</span></div>';
    html += '<div class="diag-row"><span class="diag-lbl">Inference Rate:</span><span class="diag-val ' + fpsClass + '">' + _aiDiagnostics.fps + ' FPS (' + FACE_OFFSCREEN_W + 'x' + FACE_OFFSCREEN_H + ')</span></div>';
    html += '<div class="diag-row"><span class="diag-lbl">Skipped Frames:</span><span class="diag-val ' + skipClass + '">' + _aiDiagnostics.skippedFrames + '</span></div>';
    html += '<div class="diag-row"><span class="diag-lbl">Calibrated Baseline:</span>' + calibStatus + '</div>';
    html += '<div class="diag-row"><span class="diag-lbl">Pose (Y/P/R):</span><span class="diag-val">' + _lastRawPose.yawOff + ' / ' + _lastRawPose.pitchOff + ' / ' + _lastRawPose.rollDeg + '° (L:' + _lastRawPose.lum + ')</span></div>';
    html += '<div class="diag-row"><span class="diag-lbl">Observable State:</span><span class="diag-val">' + escHtml(_currentAttentionState) + (graceActive ? ' <em style="color:#f59e0b;">(Grace)</em>' : '') + (_multipleFacesDetected ? ' <em style="color:#c084fc;">(2+ Faces)</em>' : '') + '</span></div>';
  }

  html += '<div class="diag-sep"></div>';
  html += '<div class="diag-sec-title">Monitoring Telemetry</div>';
  html += '<div class="diag-row"><span class="diag-lbl">Broadcast Rate:</span><span class="diag-val ' + (_aiDiagnostics.broadcastRate <= 1.5 ? 'good' : 'warn') + '">' + _aiDiagnostics.broadcastRate + ' msgs/sec</span></div>';
  html += '<div class="diag-row"><span class="diag-lbl">Total Broadcasts:</span><span class="diag-val">' + _aiDiagnostics.broadcastCount + '</span></div>';
  if (!IS_TEACHER) {
    html += '<div class="diag-row"><span class="diag-lbl">Tracking Avail:</span><span class="diag-val">' + Math.round(_stuTrackingStats.trackingAvailableSec) + 's (' + _stuTrackingStats.directionChanges + ' changes)</span></div>';
  } else {
    var trackedCount = Object.keys(_studentMonitorByCode).filter(function(k){ return _studentMonitorByCode[k].connectionStatus === 'connected'; }).length;
    html += '<div class="diag-row"><span class="diag-lbl">Connected Students:</span><span class="diag-val">' + trackedCount + ' / ' + Object.keys(_studentMonitorByCode).length + '</span></div>';
  }

  html += '<div class="diag-sep"></div>';
  html += '<div class="diag-sec-title">WebRTC &amp; Topology (' + LIVE_MODE + ')</div>';
  html += '<div class="diag-row"><span class="diag-lbl">Local Peer ID:</span><span class="diag-val" style="font-size:9.5px;">' + escHtml((MY_PEER_ID || (peer ? peer.id : 'None')).substring(0, 16)) + '</span></div>';
  html += '<div class="diag-row"><span class="diag-lbl">Active Peers:</span><span class="diag-val">' + peerKeys.length + ' connected</span></div>';
  html += '<div class="diag-row"><span class="diag-lbl">Open DataChannels:</span><span class="diag-val ' + (openDataChannels > 0 ? 'good' : 'warn') + '">' + openDataChannels + '</span></div>';
  html += '<div class="diag-row"><span class="diag-lbl">Presenter Lock:</span><span class="diag-val">' + (currentPresenter ? escHtml(currentPresenter.name) : 'None') + '</span></div>';
  if (peerDetails.length > 0) {
    html += '<div style="margin-top:4px;font-size:9px;color:#64748b;max-height:45px;overflow-y:auto;">Peers: ' + peerDetails.join(', ') + '</div>';
  }

  content.innerHTML = html;
}

/* ══════════════════════════════════════════════════════════════════════════
   TEACHER SCREEN & SESSION RECORDING ENGINE
   - Captures Screen / Application Window with optional System Audio
   - Mixes Teacher Microphone commentary with Web Audio API AudioContext
   - High-fidelity MediaRecorder with live duration timer & pause/resume
   - Post-recording Video Preview modal with Download & Class Materials upload
   ══════════════════════════════════════════════════════════════════════════ */
var _recState = {
  isRecording: false,
  isPaused: false,
  startTime: 0,
  elapsedPausedMs: 0,
  lastPauseTime: 0,
  timerInterval: null
};
var _mediaRecorder = null;
var _recStream = null;
var _recDisplayStream = null;
var _recOwnsDisplay = false;
var _recAudioMixerContext = null;
var _recChunks = [];
var _recordedBlob = null;
var _recordedUrl = null;
var _recordedMimeType = '';
var _recElapsedSeconds = 0;

function _getSupportedRecMimeType() {
  if (typeof MediaRecorder === 'undefined') return '';
  var types = [
    'video/webm;codecs=vp9,opus',
    'video/webm;codecs=vp8,opus',
    'video/webm;codecs=h264,opus',
    'video/webm',
    'video/mp4;codecs=avc1,mp4a.40.2',
    'video/mp4'
  ];
  for (var i = 0; i < types.length; i++) {
    if (MediaRecorder.isTypeSupported && MediaRecorder.isTypeSupported(types[i])) {
      return types[i];
    }
  }
  return '';
}

var _recMixRescan = null;
var _recBorrowedTrack = null;

/* A borrowed screen/slide track is about to end: finish and save the recording instead of leaving it frozen */
function _recOnBorrowedSourceEnding(endingStream) {
  if (!_recState || !_recState.isRecording || !_recBorrowedTrack) return;
  if (endingStream && endingStream.getVideoTracks && endingStream.getVideoTracks().indexOf(_recBorrowedTrack) === -1) return;
  _recBorrowedTrack = null;
  stopScreenRecording();
  showToast('Recording saved because the shared screen ended. Start a new recording to capture the next part.', 'blue');
}

function _createMixedRecAudioStream(dispStream) {
  try {
    var AudioCtx = window.AudioContext || window.webkitAudioContext;
    if (!AudioCtx) return null;
    var ctx = new AudioCtx();
    var dest = ctx.createMediaStreamDestination();
    var hasAudio = false;

    // 1. Teacher Microphone audio from local stream
    if (myStream && myStream.getAudioTracks().length > 0) {
      var micTrack = myStream.getAudioTracks()[0];
      if (micTrack.readyState === 'live') {
        var micSource = ctx.createMediaStreamSource(new MediaStream([micTrack]));
        var micGain = ctx.createGain();
        micGain.gain.value = 1.0;
        micSource.connect(micGain);
        micGain.connect(dest);
        hasAudio = true;
      }
    }

    // 2. Display / System audio from screen capture
    if (dispStream && dispStream.getAudioTracks().length > 0) {
      var sysTrack = dispStream.getAudioTracks()[0];
      if (sysTrack.readyState === 'live') {
        var sysSource = ctx.createMediaStreamSource(new MediaStream([sysTrack]));
        var sysGain = ctx.createGain();
        sysGain.gain.value = 1.0;
        sysSource.connect(sysGain);
        sysGain.connect(dest);
        hasAudio = true;
      }
    }

    // 3. Remote student audio tracks (re-scanned while recording so late joiners are captured)
    var mixedIds = {};
    var addRemoteAudio = function() {
      var added = false;
      document.querySelectorAll('audio.remote-audio').forEach(function(aEl) {
        try {
          if (aEl.srcObject && aEl.srcObject.getAudioTracks().length > 0) {
            var remTrack = aEl.srcObject.getAudioTracks()[0];
            if (remTrack.readyState === 'live' && !mixedIds[remTrack.id]) {
              var remSource = ctx.createMediaStreamSource(new MediaStream([remTrack]));
              var remGain = ctx.createGain();
              remGain.gain.value = 1.0;
              remSource.connect(remGain);
              remGain.connect(dest);
              mixedIds[remTrack.id] = true;
              added = true;
            }
          }
        } catch(e) {}
      });
      return added;
    };
    if (addRemoteAudio()) hasAudio = true;

    if (hasAudio) {
      if (ctx.state === 'suspended' && ctx.resume) { try { ctx.resume().catch(function(){}); } catch(e){} }
      if (_recMixRescan) clearInterval(_recMixRescan);
      _recMixRescan = setInterval(function() {
        if (ctx.state === 'closed') { clearInterval(_recMixRescan); _recMixRescan = null; return; }
        if (ctx.state === 'suspended' && ctx.resume) { try { ctx.resume().catch(function(){}); } catch(e){} }
        addRemoteAudio();
      }, 3000);
      return { audioContext: ctx, stream: dest.stream };
    }
    try { ctx.close(); } catch(e){}
  } catch (err) {
    console.warn('[Audio Mixing warning]', err);
  }
  return null;
}

function toggleScreenRecording() {
  if (!IS_TEACHER) {
    showToast('Screen recording is only available for teachers.', 'blue');
    return;
  }
  if (_recState.isRecording) {
    showLiveConfirm({
      type: 'warning',
      icon: 'fa-stop-circle',
      title: 'Stop Recording Session?',
      desc: 'Are you sure you want to stop the recording? You will be able to preview, download, or save the recorded lecture directly to Class Materials.',
      confirmText: 'Stop &amp; Save',
      confirmClass: 'lc-dialog-btn-confirm-danger',
      confirmIcon: 'fa-stop',
      onConfirm: function(done) {
        done();
        stopScreenRecording();
      }
    });
  } else {
    startScreenRecording();
  }
}

function startScreenRecording() {
  var borrowed = null;
  if (screenStream && screenStream.getVideoTracks().length && screenStream.getVideoTracks()[0].readyState === 'live') {
    borrowed = screenStream;
  } else if (typeof pptCanvasStream !== 'undefined' && pptCanvasStream && pptCanvasStream.getVideoTracks().length && pptCanvasStream.getVideoTracks()[0].readyState === 'live') {
    borrowed = pptCanvasStream;
  }
  if (borrowed) {
    _recOwnsDisplay = false;
    _recDisplayStream = null;
    _recBorrowedTrack = borrowed.getVideoTracks()[0];
    try { _recBorrowedTrack.addEventListener('ended', _recOnBorrowedSourceEnding); } catch(e){}
    _openRecorderOnStream(borrowed);
    return;
  }
  _recBorrowedTrack = null;
  if (!navigator.mediaDevices || !navigator.mediaDevices.getDisplayMedia) {
    showToast('Screen recording is not supported in this browser.', 'red');
    return;
  }
  _requestRecordDisplay(true);
}

function _requestRecordDisplay(withAudio) {
  navigator.mediaDevices.getDisplayMedia({
    video: {
      displaySurface: { ideal: 'monitor' },
      width: { ideal: 1280, max: 1920 },
      height: { ideal: 720, max: 1080 },
      frameRate: { ideal: 24, max: 30 },
      cursor: 'motion'
    },
    audio: !!withAudio
  }).then(function(dispStream) {
    _recOwnsDisplay = true;
    _recDisplayStream = dispStream;
    _openRecorderOnStream(dispStream);
  }).catch(function(err) {
    if (withAudio && err && err.name !== 'NotAllowedError' && err.name !== 'AbortError') {
      _requestRecordDisplay(false);
      return;
    }
    if (err && (err.name === 'NotAllowedError' || err.name === 'AbortError')) {
      showToast('Screen recording cancelled.', 'blue');
    } else {
      showToast('Could not start screen recording: ' + ((err && err.message) || 'Permission denied'), 'red');
    }
  });
}

function _openRecorderOnStream(dispStream) {
    var videoTrack = dispStream.getVideoTracks()[0];
    if (!videoTrack) {
      showToast('No video track captured for recording.', 'red');
      return;
    }

    if (_recOwnsDisplay) {
      videoTrack.onended = function() {
        if (_recState.isRecording) stopScreenRecording();
      };
    }

    // Mix teacher mic + system audio
    var mixedAudio = _createMixedRecAudioStream(dispStream);
    var combinedTracks = [videoTrack];

    if (mixedAudio && mixedAudio.stream && mixedAudio.stream.getAudioTracks().length > 0) {
      _recAudioMixerContext = mixedAudio.audioContext;
      combinedTracks.push(mixedAudio.stream.getAudioTracks()[0]);
    } else if (dispStream.getAudioTracks().length > 0) {
      combinedTracks.push(dispStream.getAudioTracks()[0]);
    } else if (myStream && myStream.getAudioTracks().length > 0) {
      combinedTracks.push(myStream.getAudioTracks()[0]);
    }

    _recStream = new MediaStream(combinedTracks);
    _recordedMimeType = _getSupportedRecMimeType();
    _recChunks = [];

    var options = { videoBitsPerSecond: 2500000, audioBitsPerSecond: 128000 };
    if (_recordedMimeType) {
      options.mimeType = _recordedMimeType;
    }

    try {
      _mediaRecorder = new MediaRecorder(_recStream, options);
    } catch(err) {
      try {
        _mediaRecorder = new MediaRecorder(_recStream);
      } catch(e2) {
        showToast('MediaRecorder could not be initialized: ' + e2.message, 'red');
        return;
      }
    }

    _mediaRecorder.ondataavailable = function(e) {
      if (e.data && e.data.size > 0) {
        _recChunks.push(e.data);
      }
    };

    _mediaRecorder.onstop = function() {
      _onRecordingStopped();
    };

    _mediaRecorder.onerror = function(e) {
      console.warn('[MediaRecorder error]', e);
      showToast('Recording error occurred.', 'red');
    };

    _mediaRecorder.start(1000); // 1-second timeslices

    // Update state & UI
    _recState.isRecording = true;
    _recState.isPaused = false;
    _recState.startTime = Date.now();
    _recState.elapsedPausedMs = 0;
    _recState.lastPauseTime = 0;
    _recElapsedSeconds = 0;

    _updateRecUIState(true);
    _startRecTimer();

    showToast('🔴 Screen recording started! Mic and screen audio are being captured.', 'green');
}

function togglePauseScreenRecording() {
  if (!_mediaRecorder || !_recState.isRecording) return;
  if (!_recState.isPaused) {
    try {
      _mediaRecorder.pause();
      _recState.isPaused = true;
      _recState.lastPauseTime = Date.now();
      _updateRecPauseUI(true);
      showToast('⏸️ Screen recording paused.', 'amber');
    } catch(e){}
  } else {
    try {
      _mediaRecorder.resume();
      _recState.isPaused = false;
      if (_recState.lastPauseTime) {
        _recState.elapsedPausedMs += (Date.now() - _recState.lastPauseTime);
        _recState.lastPauseTime = 0;
      }
      _updateRecPauseUI(false);
      showToast('▶️ Screen recording resumed.', 'green');
    } catch(e){}
  }
}

function stopScreenRecording() {
  if (!_recState.isRecording) return;
  _recState.isRecording = false;
  _recState.isPaused = false;

  if (_recState.timerInterval) {
    clearInterval(_recState.timerInterval);
    _recState.timerInterval = null;
  }

  if (_mediaRecorder && _mediaRecorder.state !== 'inactive') {
    try { _mediaRecorder.stop(); } catch(e){}
  }

  if (_recDisplayStream) {
    try {
      _recDisplayStream.getTracks().forEach(function(t){ t.stop(); });
    } catch(e){}
    _recDisplayStream = null;
  }

  if (_recMixRescan) { clearInterval(_recMixRescan); _recMixRescan = null; }
  if (_recBorrowedTrack) {
    try { _recBorrowedTrack.removeEventListener('ended', _recOnBorrowedSourceEnding); } catch(e){}
    _recBorrowedTrack = null;
  }

  if (_recAudioMixerContext && _recAudioMixerContext.state !== 'closed') {
    var _mixCtx = _recAudioMixerContext;
    setTimeout(function(){ try { _mixCtx.close(); } catch(e){} }, 400);
  }
  _recAudioMixerContext = null;

  _updateRecUIState(false);
}

function _onRecordingStopped() {
  var mime = _recordedMimeType || 'video/webm';
  _recordedBlob = new Blob(_recChunks, { type: mime });

  if (_recordedUrl) {
    try { URL.revokeObjectURL(_recordedUrl); } catch(e){}
  }
  _recordedUrl = URL.createObjectURL(_recordedBlob);

  var sizeBytes = _recordedBlob.size;
  var sizeFormatted = (sizeBytes / (1024 * 1024)).toFixed(1) + ' MB';
  if (sizeBytes < 1024 * 1024) {
    sizeFormatted = (sizeBytes / 1024).toFixed(0) + ' KB';
  }

  var durFormatted = _formatDuration(_recElapsedSeconds);

  // Populate preview modal
  var videoEl = document.getElementById('recPreviewVideo');
  if (videoEl) {
    videoEl.src = _recordedUrl;
  }

  var durEl = document.getElementById('recModalDuration');
  if (durEl) durEl.textContent = durFormatted;

  var sizeEl = document.getElementById('recModalSize');
  if (sizeEl) sizeEl.textContent = sizeFormatted;

  var formatEl = document.getElementById('recModalFormat');
  if (formatEl) {
    formatEl.textContent = (mime.indexOf('mp4') !== -1) ? 'MP4 Video' : 'WebM Video (HD)';
  }

  var titleEl = document.getElementById('recMaterialTitle');
  if (titleEl) {
    var now = new Date();
    var dStr = now.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
    var tStr = now.toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit', hour12: true });
    titleEl.value = 'Recorded Lecture — ' + CLASS_NAME + ' (' + dStr + ' ' + tStr + ')';
  }

  var statusEl = document.getElementById('recUploadStatus');
  if (statusEl) statusEl.style.display = 'none';

  openModal('recSavedModal');
  showToast('✅ Recording complete! Preview, download, or save to Class Materials.', 'green');
}

function _startRecTimer() {
  if (_recState.timerInterval) clearInterval(_recState.timerInterval);
  _recState.timerInterval = setInterval(function() {
    if (!_recState.isRecording || _recState.isPaused) return;
    var now = Date.now();
    var activeMs = (now - _recState.startTime) - _recState.elapsedPausedMs;
    _recElapsedSeconds = Math.max(0, Math.floor(activeMs / 1000));
    var timerText = _formatDuration(_recElapsedSeconds);
    var timerEl = document.getElementById('recordingTimerText');
    if (timerEl) timerEl.textContent = timerText;
  }, 1000);
}

function _formatDuration(totalSec) {
  var hrs = Math.floor(totalSec / 3600);
  var mins = Math.floor((totalSec % 3600) / 60);
  var secs = totalSec % 60;
  var hh = (hrs < 10 ? '0' : '') + hrs;
  var mm = (mins < 10 ? '0' : '') + mins;
  var ss = (secs < 10 ? '0' : '') + secs;
  if (hrs > 0) {
    return hh + ':' + mm + ':' + ss;
  }
  return mm + ':' + ss;
}

function _updateRecUIState(recording) {
  var dot = document.getElementById('moreOptionsRecDot');
  var moreBtn = document.getElementById('btnMoreOptions');
  var bar = document.getElementById('recordingIndicatorBar');
  var moreTitle = document.getElementById('moreRecordTitle');
  var moreSub = document.getElementById('moreRecordSub');
  var moreIcon = document.getElementById('moreRecordIcon');

  if (recording) {
    if (dot) dot.style.display = 'block';
    if (moreBtn) moreBtn.classList.add('recording');
    if (bar) {
      bar.style.display = 'flex';
      bar.classList.remove('paused');
    }
    if (moreTitle) moreTitle.textContent = 'Stop Screen Recording';
    if (moreSub) moreSub.textContent = 'Recording in progress (Click to stop)';
    if (moreIcon) {
      moreIcon.className = 'fa fa-stop';
      moreIcon.style.color = '#ef4444';
    }
  } else {
    if (dot) dot.style.display = 'none';
    if (moreBtn) moreBtn.classList.remove('recording');
    if (bar) bar.style.display = 'none';
    if (moreTitle) moreTitle.textContent = 'Screen Recording';
    if (moreSub) moreSub.textContent = 'Record class screen, mic & audio';
    if (moreIcon) {
      moreIcon.className = 'fa fa-circle';
      moreIcon.style.color = '#ef4444';
    }
  }
}

function _updateRecPauseUI(paused) {
  var bar = document.getElementById('recordingIndicatorBar');
  var lbl = document.getElementById('recIndicatorLabel');
  var pIcon = document.getElementById('recPauseIcon');
  var pText = document.getElementById('recPauseText');

  if (bar) bar.classList.toggle('paused', paused);
  if (lbl) lbl.textContent = paused ? 'PAUSED' : 'REC';
  if (pIcon) pIcon.className = paused ? 'fa fa-play' : 'fa fa-pause';
  if (pText) pText.textContent = paused ? 'Resume' : 'Pause';
}

function downloadRecordedVideo() {
  if (!_recordedBlob && !_recordedUrl) {
    showToast('No recorded video available.', 'red');
    return;
  }
  var title = ($('#recMaterialTitle').val() || '').trim();
  if (!title) {
    title = 'CenLearn_Lecture_' + CLASS_NAME.replace(/[^a-zA-Z0-9_-]/g, '_');
  }
  var isMp4 = (_recordedMimeType && _recordedMimeType.indexOf('mp4') !== -1);
  var ext = isMp4 ? 'mp4' : 'webm';
  var fileName = title.replace(/[^a-zA-Z0-9_\-\s]/g, '_') + '.' + ext;

  var a = document.createElement('a');
  a.href = _recordedUrl;
  a.download = fileName;
  document.body.appendChild(a);
  a.click();
  setTimeout(function() {
    a.remove();
  }, 120);

  showToast('📥 Downloading recording: ' + fileName, 'green');
}

function saveRecordingToClassMaterials() {
  if (!_recordedBlob) {
    showToast('No recorded video available to save.', 'red');
    return;
  }

  var title = ($('#recMaterialTitle').val() || '').trim();
  if (!title) {
    title = 'Recorded Class — ' + CLASS_NAME + ' (' + new Date().toLocaleDateString() + ')';
  }

  var isMp4 = (_recordedMimeType && _recordedMimeType.indexOf('mp4') !== -1);
  var ext = isMp4 ? 'mp4' : 'webm';
  var fileName = title.replace(/[^a-zA-Z0-9_\-\s]/g, '_') + '.' + ext;
  var file = new File([_recordedBlob], fileName, { type: _recordedBlob.type || 'video/webm' });

  var formData = new FormData();
  formData.append('class_id', CLASS_ID);
  formData.append('title', title);
  formData.append('topic', 'Online Class Recordings');
  formData.append('file', file);

  var btn = document.getElementById('btnSaveRecToMaterials');
  var statusEl = document.getElementById('recUploadStatus');
  var origHtml = btn ? btn.innerHTML : '';

  if (btn) {
    btn.disabled = true;
    btn.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Uploading to Materials...';
  }
  if (statusEl) {
    statusEl.style.display = 'block';
    statusEl.style.background = 'rgba(56,189,248,.12)';
    statusEl.style.color = '#38bdf8';
    statusEl.style.border = '1px solid rgba(56,189,248,.3)';
    statusEl.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Uploading recording to Class Materials folder...';
  }

  $.ajax({
    url: 'module_upload.php',
    type: 'POST',
    data: formData,
    processData: false,
    contentType: false,
    success: function(resp) {
      if (btn) {
        btn.disabled = false;
        btn.innerHTML = origHtml;
      }
      if (resp && resp.success) {
        if (statusEl) {
          statusEl.style.background = 'rgba(16,185,129,.15)';
          statusEl.style.color = '#34d399';
          statusEl.style.border = '1px solid rgba(16,185,129,.35)';
          statusEl.innerHTML = '<i class="fa fa-check-circle"></i> Saved successfully to Class Materials under "Online Class Recordings"!';
        }
        showToast('✅ Lecture recording saved to Class Materials!', 'green');
        setTimeout(function() {
          closeModal('recSavedModal');
        }, 1800);
      } else {
        if (statusEl) {
          statusEl.style.background = 'rgba(239,68,68,.15)';
          statusEl.style.color = '#f87171';
          statusEl.style.border = '1px solid rgba(239,68,68,.35)';
          statusEl.innerHTML = '<i class="fa fa-exclamation-triangle"></i> ' + (resp.msg || 'Upload failed. You can use Download Video instead.');
        }
        showToast('Upload error: ' + (resp.msg || 'Please download the video file directly.'), 'red');
      }
    },
    error: function(xhr, status, err) {
      if (btn) {
        btn.disabled = false;
        btn.innerHTML = origHtml;
      }
      if (statusEl) {
        statusEl.style.background = 'rgba(239,68,68,.15)';
        statusEl.style.color = '#f87171';
        statusEl.style.border = '1px solid rgba(239,68,68,.35)';
        statusEl.innerHTML = '<i class="fa fa-exclamation-triangle"></i> Server upload failed. Please download the file to your computer.';
      }
      showToast('Upload failed. Please download the file to your computer.', 'red');
    }
  });
}

// Keyboard and wheel scrolling delegation for Online Classes session list
(function() {
  window.addEventListener('wheel', function(e) {
    if (document.body.classList.contains('in-call')) return;
    var sw = document.getElementById('sessListWrap');
    if (!sw || sw.offsetParent === null) return;
    if (e.target && e.target.closest && e.target.closest('.lc-modal-body, .lc-chat-messages, #connOverlayBody, .reactions-bar-popover, .lc-more-popover')) return;
    if (!sw.contains(e.target)) {
      sw.scrollTop += e.deltaY;
    }
  }, { passive: true });

  document.addEventListener('keydown', function(e) {
    var tag = (e.target && e.target.tagName) ? e.target.tagName.toUpperCase() : '';
    if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || (e.target && e.target.isContentEditable)) return;
    if (document.body.classList.contains('in-call')) return;
    if (document.querySelector('.lc-modal-overlay.show, .lc-modal-overlay[style*="display: block"], .lc-modal-overlay[style*="display: flex"]')) return;

    var sw = document.getElementById('sessListWrap');
    if (!sw || sw.offsetParent === null) return;

    if (e.key === 'ArrowDown') {
      sw.scrollTop += 60;
    } else if (e.key === 'ArrowUp') {
      sw.scrollTop -= 60;
    } else if (e.key === 'PageDown' || (e.key === ' ' && !e.shiftKey)) {
      e.preventDefault();
      sw.scrollTop += (sw.clientHeight * 0.8);
    } else if (e.key === 'PageUp' || (e.key === ' ' && e.shiftKey)) {
      e.preventDefault();
      sw.scrollTop -= (sw.clientHeight * 0.8);
    } else if (e.key === 'Home') {
      sw.scrollTop = 0;
    } else if (e.key === 'End') {
      sw.scrollTop = sw.scrollHeight;
    }
  });
})();
</script>
</body>
</html>

