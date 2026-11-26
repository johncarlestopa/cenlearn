<?php
include '../includes/session.php';
include '../includes/conn.php';

$role = strtoupper($user['user_group'] ?? '');
if($role !== 'SUPERADMIN'){ header('Location: ' . cenlearn_base_url() . '/'); exit; }

require_once __DIR__ . '/../includes/maintenance.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'toggle_maintenance') {
    header('Content-Type: application/json; charset=utf-8');
    $feature = trim($_POST['feature'] ?? '');
    $state   = strtolower(trim($_POST['state'] ?? ''));
    if (!in_array($feature, ['online_class', 'quiz', 'meeting_room'], true) || !in_array($state, ['enabled', 'disabled'], true)) {
        echo json_encode(['success' => false, 'msg' => 'Invalid maintenance option.']);
        exit;
    }
    $enabled = ($state === 'enabled');
    $ok = cenlearn_set_maintenance_status($conn, $feature, $enabled);
    $featuresMeta = cenlearn_maintenance_features();
    $label = $featuresMeta[$feature]['label'] ?? $feature;
    echo json_encode([
        'success' => $ok,
        'feature' => $feature,
        'enabled' => $enabled,
        'msg'     => $ok
            ? ($label . ' is now ' . ($enabled ? 'Able (Enabled).' : 'Unable (Under Maintenance).'))
            : 'Failed to update maintenance setting.',
    ]);
    exit;
}

$maintStatus        = cenlearn_get_maintenance_status($conn);
$maintTotalCount    = count($maintStatus);
$maintActiveCount   = count(array_filter($maintStatus, function($v){ return (bool)$v; }));
$maintDisabledCount = $maintTotalCount - $maintActiveCount;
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
  <style>
    .maint-grid { display:grid; grid-template-columns:repeat(auto-fit, minmax(260px, 1fr)); gap:18px; }
    .maint-item { background:#f8fafc; border:1.5px solid #e2e8f0; border-radius:14px; padding:20px; display:flex; flex-direction:column; justify-content:space-between; gap:16px; transition:border-color .2s, box-shadow .2s; }
    .maint-item.is-disabled { background:#fef2f2; border-color:#fecaca; }
    .maint-item-head { display:flex; align-items:center; gap:12px; }
    .maint-icon { width:44px; height:44px; border-radius:12px; color:#fff; display:flex; align-items:center; justify-content:center; font-size:18px; flex-shrink:0; }
    .maint-item-title { font-size:15px; font-weight:700; color:#0f172a; margin:0 0 3px; }
    .maint-item-desc { font-size:12.5px; color:#64748b; margin:0; line-height:1.45; }
    .maint-pill { display:inline-flex; align-items:center; gap:5px; padding:4px 11px; border-radius:99px; font-size:11.5px; font-weight:700; white-space:nowrap; }
    .maint-pill.able { background:#dcfce7; color:#166534; border:1px solid #bbf7d0; }
    .maint-pill.unable { background:#fee2e2; color:#991b1b; border:1px solid #fecaca; }
    .maint-actions { display:grid; grid-template-columns:1fr 1fr; gap:10px; }
    .maint-btn { padding:9px 14px; border-radius:9px; font-size:13px; font-weight:700; font-family:'Inter',sans-serif; cursor:pointer; border:1.5px solid #cbd5e1; background:#fff; color:#475569; display:inline-flex; align-items:center; justify-content:center; gap:6px; transition:all .15s; }
    .maint-btn:hover { border-color:#94a3b8; color:#0f172a; }
    .maint-btn.btn-able.active { background:#10b981; border-color:#059669; color:#fff; box-shadow:0 3px 10px rgba(16,185,129,.28); }
    .maint-btn.btn-unable.active { background:#ef4444; border-color:#dc2626; color:#fff; box-shadow:0 3px 10px rgba(239,68,68,.28); }
    .maint-btn:disabled { opacity:.65; cursor:not-allowed; }
    @media(max-width:540px){
      .cl-card-header { flex-wrap:wrap; gap:10px; }
      .cl-topbar .topbar-right .topbar-badge { display:none; }
    }
  </style>
</head>
<body>

<div class="cl-sidebar-overlay" id="sidebarOverlay" onclick="closeSidebar()"></div>

<aside class="cl-sidebar theme-red" id="sidebar">
  <div class="sidebar-brand">
    <div class="logo-icon" style="background:transparent;box-shadow:none;"><img src="<?php echo cenlearn_base_url(); ?>/dist/img/cenlearn_logo.png" alt="CenLearn Logo" style="width:100%;height:100%;object-fit:contain;border-radius:50%;display:block;"></div>
    <h2>Cen<span style="color:#fca5a5">Learn</span></h2>
    <p>Super Admin Panel</p>
  </div>
  <nav class="sidebar-nav">
    <div class="nav-section">Admin Menu</div>
    <ul style="list-style:none;margin:0;padding:0;">
      <li class="nav-item">
        <a href="dashboard"><i class="fa fa-th-large"></i> Dashboard</a>
      </li>
      <li class="nav-item">
        <a href="teachers"><i class="fa fa-users"></i> Teacher Management</a>
      </li>
      <li class="nav-item">
        <a href="students"><i class="fa fa-graduation-cap"></i> Student Management</a>
      </li>
      <li class="nav-item active">
        <a href="maintenance"><i class="fa fa-wrench"></i> Maintenance</a>
      </li>
    </ul>
  </nav>
  <div class="sb-footer">
    <div class="sb-user">
      <div class="sb-av" style="background:linear-gradient(135deg,#ef4444,#dc2626);">
        <?php echo htmlspecialchars($initials ?? 'SA'); ?>
      </div>
      <div class="sb-meta">
        <strong><?php echo htmlspecialchars($displayName ?? ($user['first_name'].' '.$user['last_name'])); ?></strong>
        <span style="color:#fca5a5;">Super Admin</span>
      </div>
    </div>
    <a href="logout" class="sb-out" title="Sign Out"><i class="fa fa-sign-out"></i></a>
  </div>
</aside>

<div class="cl-main">
  <header class="cl-topbar">
    <div style="display:flex;align-items:center;gap:12px;">
      <button class="cl-hamburger" onclick="openSidebar()" aria-label="Menu"><i class="fa fa-bars"></i></button>
      <div class="topbar-title">
        <h1>Maintenance Dashboard</h1>
        <p>Enable or disable Online Class, Quiz, and Meeting Room modules</p>
      </div>
    </div>
    <div class="topbar-right">
      <span class="topbar-badge" style="background:#fee2e2;color:#991b1b;">
        <i class="fa fa-shield"></i> Super Admin
      </span>
    </div>
  </header>

  <div class="cl-content">

    <!-- Stats -->
    <div class="stat-grid">
      <div class="stat-card">
        <div class="stat-icon" style="background:linear-gradient(135deg,#1792bb,#0f5f80);">
          <i class="fa fa-cubes"></i>
        </div>
        <div class="stat-info">
          <strong id="statTotal"><?php echo $maintTotalCount; ?></strong>
          <span>Total Modules</span>
        </div>
      </div>
      <div class="stat-card">
        <div class="stat-icon" style="background:linear-gradient(135deg,#10b981,#059669);">
          <i class="fa fa-check-circle"></i>
        </div>
        <div class="stat-info">
          <strong id="statAble"><?php echo $maintActiveCount; ?></strong>
          <span>Able (Enabled)</span>
        </div>
      </div>
      <div class="stat-card">
        <div class="stat-icon" style="background:linear-gradient(135deg,#ef4444,#dc2626);">
          <i class="fa fa-wrench"></i>
        </div>
        <div class="stat-info">
          <strong id="statUnable"><?php echo $maintDisabledCount; ?></strong>
          <span>Unable (Maintenance)</span>
        </div>
      </div>
    </div>

    <!-- System Maintenance Control Card -->
    <div class="cl-card">
      <div class="cl-card-header">
        <h3><i class="fa fa-wrench"></i> System Maintenance Control</h3>
        <span class="badge-cl <?php echo $maintDisabledCount > 0 ? 'badge-red' : 'badge-green'; ?>" id="maintSummaryBadge">
          <?php echo $maintDisabledCount > 0 ? ($maintDisabledCount . ' Under Maintenance') : 'All Modules Active'; ?>
        </span>
      </div>
      <div class="cl-card-body" style="padding:20px 24px;">
        <p style="font-size:13px;color:#64748b;margin:0 0 18px;">
          <i class="fa fa-info-circle"></i>
          Toggle <strong>Able</strong> (enabled) or <strong>Unable</strong> (under maintenance) for Online Class, Quiz, and Meeting Room. Disabled modules are blocked for teachers and students until re-enabled.
        </p>
        <div class="maint-grid">
          <?php
          $maintCards = [
            'online_class' => ['title' => 'Online Class', 'desc' => 'Live video classes, live sessions & live attendance.', 'icon' => 'fa-video-camera', 'bg' => 'linear-gradient(135deg,#0284c7,#0369a1)'],
            'quiz'         => ['title' => 'Quiz',         'desc' => 'Student quizzes, quiz creator & submissions.',         'icon' => 'fa-question-circle', 'bg' => 'linear-gradient(135deg,#10b981,#059669)'],
            'meeting_room' => ['title' => 'Meeting Room', 'desc' => 'Faculty and student virtual meeting rooms.',           'icon' => 'fa-users', 'bg' => 'linear-gradient(135deg,#7c3aed,#5b21b6)'],
          ];
          foreach ($maintCards as $mKey => $mInfo):
            $isAble = !empty($maintStatus[$mKey]);
          ?>
          <div class="maint-item <?php echo $isAble ? '' : 'is-disabled'; ?>" id="maintCard_<?php echo $mKey; ?>">
            <div>
              <div class="maint-item-head">
                <div class="maint-icon" style="background:<?php echo $mInfo['bg']; ?>;">
                  <i class="fa <?php echo $mInfo['icon']; ?>"></i>
                </div>
                <div>
                  <h4 class="maint-item-title"><?php echo htmlspecialchars($mInfo['title']); ?></h4>
                  <p class="maint-item-desc"><?php echo htmlspecialchars($mInfo['desc']); ?></p>
                </div>
              </div>
              <div style="margin-top:12px;">
                <span class="maint-pill <?php echo $isAble ? 'able' : 'unable'; ?>" id="maintPill_<?php echo $mKey; ?>">
                  <i class="fa <?php echo $isAble ? 'fa-check-circle' : 'fa-ban'; ?>"></i>
                  <span><?php echo $isAble ? 'Able (Enabled)' : 'Unable (Maintenance)'; ?></span>
                </span>
              </div>
            </div>
            <div class="maint-actions">
              <button type="button" class="maint-btn btn-able <?php echo $isAble ? 'active' : ''; ?>" id="btnAble_<?php echo $mKey; ?>" onclick="setMaintenance('<?php echo $mKey; ?>','enabled')">
                <i class="fa fa-check"></i> Able
              </button>
              <button type="button" class="maint-btn btn-unable <?php echo !$isAble ? 'active' : ''; ?>" id="btnUnable_<?php echo $mKey; ?>" onclick="setMaintenance('<?php echo $mKey; ?>','disabled')">
                <i class="fa fa-ban"></i> Unable
              </button>
            </div>
          </div>
          <?php endforeach; ?>
        </div>
        <div id="maintStatusAlert" style="display:none;margin-top:16px;"></div>
      </div>
    </div>

  </div>
  <footer class="cl-footer">CenLearn</footer>
</div>

<script src="bower_components/jquery/dist/jquery.min.js"></script>
<script src="bower_components/bootstrap/dist/js/bootstrap.min.js"></script>
<script>
function setMaintenance(feature, state){
  var btnAble   = $('#btnAble_' + feature);
  var btnUnable = $('#btnUnable_' + feature);
  btnAble.prop('disabled', true);
  btnUnable.prop('disabled', true);

  $.ajax({
    url: window.location.href,
    method: 'POST',
    dataType: 'json',
    data: { action: 'toggle_maintenance', feature: feature, state: state },
    success: function(res){
      if(res && res.success){
        var isAble = !!res.enabled;
        var card   = $('#maintCard_' + feature);
        var pill   = $('#maintPill_' + feature);

        card.toggleClass('is-disabled', !isAble);
        pill.attr('class', 'maint-pill ' + (isAble ? 'able' : 'unable'))
            .html('<i class="fa ' + (isAble ? 'fa-check-circle' : 'fa-ban') + '"></i> <span>' + (isAble ? 'Able (Enabled)' : 'Unable (Maintenance)') + '</span>');
        btnAble.toggleClass('active', isAble);
        btnUnable.toggleClass('active', !isAble);

        var totalCnt    = $('.maint-item').length;
        var disabledCnt = $('.maint-item.is-disabled').length;
        var activeCnt   = totalCnt - disabledCnt;
        $('#statAble').text(activeCnt);
        $('#statUnable').text(disabledCnt);

        var badge = $('#maintSummaryBadge');
        if(disabledCnt > 0){
          badge.attr('class', 'badge-cl badge-red').text(disabledCnt + ' Under Maintenance');
        } else {
          badge.attr('class', 'badge-cl badge-green').text('All Modules Active');
        }

        $('#maintStatusAlert')
          .attr('class', 'cl-alert ' + (isAble ? 'alert-success' : 'alert-warning'))
          .html('<i class="fa ' + (isAble ? 'fa-check-circle' : 'fa-wrench') + '"></i> ' + res.msg)
          .show();
      } else {
        $('#maintStatusAlert')
          .attr('class', 'cl-alert alert-danger')
          .html('<i class="fa fa-times-circle"></i> ' + ((res && res.msg) || 'Failed to update maintenance setting.'))
          .show();
      }
    },
    error: function(){
      $('#maintStatusAlert')
        .attr('class', 'cl-alert alert-danger')
        .html('<i class="fa fa-times-circle"></i> Network error while updating maintenance status.')
        .show();
    },
    complete: function(){
      btnAble.prop('disabled', false);
      btnUnable.prop('disabled', false);
    }
  });
}

function openSidebar(){ document.getElementById('sidebar').classList.add('open'); document.getElementById('sidebarOverlay').classList.add('active'); }
function closeSidebar(){ document.getElementById('sidebar').classList.remove('open'); document.getElementById('sidebarOverlay').classList.remove('active'); }
</script>
</body>
</html>
