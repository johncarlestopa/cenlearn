<?php
// Teacher / dept-head in-class header: green cover + tab bar.
// Expects $class (row with class_name, subject, section, year_level, program_code, tf, tl),
// $class_id and $tchActiveTab (materials|classwork|online|performance|record).
if (!isset($class, $class_id) || !is_array($class)) return;

$tchActiveTab = $tchActiveTab ?? '';
$tchSubject   = trim(preg_replace('/\s+/', ' ', (string)($class['subject'] ?? '')));
$tchTeacher   = strtoupper(trim(($class['tf'] ?? '') . ' ' . ($class['tl'] ?? '')));
$isReadOnlyMode = !empty($isReadOnly);
if ($isReadOnlyMode) {
    $tchTabs = [
        'record' => ['class_record_detail?id=' . $class_id . '&view=readonly', 'fa-table', 'Subject Class Record'],
    ];
} else {
    $tchTabs = [
        'materials'   => ['class_view?id=' . $class_id . '&tab=materials',   'fa-book',          'Materials'],
        'classwork'   => ['class_view?id=' . $class_id . '&tab=classwork',   'fa-file-text-o',   'Classwork'],
        'online'      => ['class_view?id=' . $class_id . '&tab=online',      'fa-video-camera',  'Online Class'],
        'record'      => ['class_record_detail?id=' . $class_id,             'fa-table',         'Subject Class Record'],
        'performance' => ['class_view?id=' . $class_id . '&tab=performance', 'fa-line-chart',    'Performance &amp; Analytics'],
    ];
}
?>
<div class="cv-cover tch-cv-cover">
  <div class="cv-cover-dots"></div>
  <svg class="cv-math-doodles" viewBox="0 0 500 140" fill="none" xmlns="http://www.w3.org/2000/svg" preserveAspectRatio="xMaxYMid meet" aria-hidden="true">
    <text x="310" y="28" font-family="'Caveat', 'Comic Sans MS', cursive, sans-serif" font-size="21" font-weight="bold" fill="rgba(255,255,255,0.2)">a² + b² = c²</text>
    <g transform="translate(420, 10)" stroke="rgba(255,255,255,0.22)" stroke-width="1.8" fill="none">
      <rect x="0" y="0" width="56" height="75" rx="8" />
      <rect x="7" y="7" width="42" height="16" rx="3" fill="rgba(255,255,255,0.08)" />
      <circle cx="15" cy="36" r="3.5" fill="rgba(255,255,255,0.18)" />
      <circle cx="28" cy="36" r="3.5" fill="rgba(255,255,255,0.18)" />
      <circle cx="41" cy="36" r="3.5" fill="rgba(255,255,255,0.18)" />
      <circle cx="15" cy="48" r="3.5" fill="rgba(255,255,255,0.18)" />
      <circle cx="28" cy="48" r="3.5" fill="rgba(255,255,255,0.18)" />
      <circle cx="41" cy="48" r="3.5" fill="rgba(255,255,255,0.18)" />
      <circle cx="15" cy="60" r="3.5" fill="rgba(255,255,255,0.18)" />
      <circle cx="28" cy="60" r="3.5" fill="rgba(255,255,255,0.18)" />
      <circle cx="41" cy="60" r="3.5" fill="rgba(255,255,255,0.18)" />
    </g>
    <text x="270" y="78" font-family="'Times New Roman', serif" font-size="34" font-style="italic" fill="rgba(255,255,255,0.2)">π</text>
    <g transform="translate(355, 50)" stroke="rgba(255,255,255,0.22)" stroke-width="1.8" fill="none">
      <line x1="0" y1="70" x2="70" y2="70" />
      <line x1="12" y1="80" x2="12" y2="5" />
      <polygon points="12,70 54,70 54,22" fill="rgba(255,255,255,0.05)" />
      <path d="M 12 70 L 54 22" stroke-dasharray="3 4" />
    </g>
  </svg>

  <div class="cv-cover-inner">
    <div class="cv-cover-left">
      <div class="tch-cv-toprow">
        <button type="button" class="cl-hamburger tch-cv-burger" onclick="openSidebar()" aria-label="Menu"><i class="fa fa-bars"></i></button>
        <a href="<?php echo (isset($role) && $role === 'ADMIN' ? 'dept_classes' : 'classes'); ?>" class="tch-cv-back"><i class="fa fa-arrow-left"></i> Back to <?php echo (isset($role) && $role === 'ADMIN' ? 'Records of Classes' : 'Classes'); ?></a>
      </div>
      <h1><?php echo htmlspecialchars($class['class_name']); ?></h1>
      <?php
      // #region agent log
      file_put_contents(dirname(__DIR__, 2) . '/debug-ad624f.log', json_encode([
          'sessionId' => 'ad624f',
          'runId' => 'repro8',
          'hypothesisId' => 'W',
          'location' => 'system/includes/teacher_class_shell.php',
          'message' => 'Opened class header',
          'data' => [
              'id' => (int)($class['id'] ?? 0),
              'subject' => $class['subject'] ?? '',
              'year' => $class['year_level'] ?? '',
              'course' => $class['program_code'] ?? '',
              'section' => $class['section'] ?? '',
              'school_year' => $class['school_year'] ?? '',
          ],
          'timestamp' => (int)round(microtime(true) * 1000),
      ], JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND);
      // #endregion
      ?>
      <div class="cv-cover-meta">
        <?php if ($tchSubject !== ''): ?><span class="cv-meta-pill"><i class="fa fa-tag"></i>Subject: <?php echo htmlspecialchars($tchSubject); ?></span><?php endif; ?>
        <?php if (!empty($class['section'])): ?><span class="cv-meta-pill"><i class="fa fa-tag"></i>Section <?php echo htmlspecialchars($class['section']); ?></span><?php endif; ?>
        <?php if (!empty($class['year_level'])): ?><span class="cv-meta-pill"><i class="fa fa-calendar"></i>Year <?php echo htmlspecialchars($class['year_level']); ?></span><?php endif; ?>
        <?php if (!empty($class['program_code'])): ?><span class="cv-meta-pill"><i class="fa fa-university"></i><?php echo htmlspecialchars($class['program_code']); ?></span><?php endif; ?>
        <?php if ($tchTeacher !== ''): ?><span class="cv-meta-pill"><i class="fa fa-user"></i><?php echo htmlspecialchars($tchTeacher); ?></span><?php endif; ?>
        <?php $tchSavedTerm = (isset($conn) && function_exists('cenlearn_get_class_term')) ? cenlearn_get_class_term($conn, (int)$class_id) : 'midterm'; ?>
        <span class="cv-meta-pill"><i class="fa fa-clock-o"></i><?php echo ucfirst($tchSavedTerm); ?> Term</span>
      </div>
    </div>
  </div>
</div>

<nav class="cv-nav-tabs tch-cv-tabs" aria-label="Class sections">
  <?php foreach ($tchTabs as $tchKey => [$tchHref, $tchIcon, $tchLabel]): ?>
  <a href="<?php echo $tchHref; ?>" class="cv-tab-item<?php echo $tchActiveTab === $tchKey ? ' active' : ''; ?>"><i class="fa <?php echo $tchIcon; ?>"></i> <?php echo $tchLabel; ?></a>
  <?php endforeach; ?>
  <div class="tch-tabs-arrows" style="margin-left:auto;color:#94a3b8;font-size:11px;display:inline-flex;flex-direction:column;gap:1px;line-height:1;padding-right:6px;cursor:pointer;"><i class="fa fa-caret-up"></i><i class="fa fa-caret-down"></i></div>
</nav>
<script>
(function () {
  var nav = document.querySelector('.tch-cv-tabs');
  var active = nav ? nav.querySelector('.cv-tab-item.active') : null;
  if (!active || nav.scrollWidth <= nav.clientWidth) return;
  var offset = active.getBoundingClientRect().left - nav.getBoundingClientRect().left + nav.scrollLeft;
  nav.scrollLeft = Math.max(0, offset - (nav.clientWidth - active.offsetWidth) / 2);
})();
</script>
