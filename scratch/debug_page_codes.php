<?php
include __DIR__ . '/../system/includes/conn.php';

function cenlearn_get_exact_subject_code($c) {
    $rawSubj   = trim(preg_replace('/\s+/', ' ', (string)($c['subject'] ?? '')));
    $className = trim((string)($c['class_name'] ?? ''));
    $catSubj   = trim(preg_replace('/\s+/', ' ', (string)($c['cat_subject'] ?? '')));
    $catCode   = trim((string)($c['cat_class_code'] ?? ''));
    $src = 'none';
    if (!empty($rawSubj) && strcasecmp($rawSubj, $className) !== 0) {
        $src = 'subject';
        $out = $rawSubj;
    } elseif (!empty($catSubj) && strcasecmp($catSubj, $className) !== 0) {
        $src = 'cat_subject';
        $out = $catSubj;
    } elseif (!empty($catCode)) {
        $src = 'cat_code';
        $out = $catCode;
    } else {
        $base = preg_replace('/-[A-Za-z0-9]+$/', '', (string)($c['class_code'] ?? ''));
        $src = 'class_code';
        $out = !empty($base) ? $base : ($c['class_code'] ?? '');
    }
    return [$out, $src];
}

$cards = [];
$mismatches = [];
$sql = "
    SELECT c.id, c.teacher_code, c.class_name, c.subject, c.class_code, c.program_code, c.year_level, c.section,
           cat.subject AS cat_subject, cat.class_code AS cat_class_code, cat.id AS cat_id
    FROM classes c
    LEFT JOIN classes cat ON cat.is_subject_only = 1
                         AND cat.teacher_code = c.teacher_code
                         AND (
                             UPPER(TRIM(cat.class_name)) = UPPER(TRIM(c.class_name))
                             OR (c.subject IS NOT NULL AND c.subject != '' AND UPPER(TRIM(cat.subject)) = UPPER(TRIM(c.subject)))
                             OR (c.subject IS NOT NULL AND c.subject != '' AND UPPER(TRIM(cat.class_code)) = UPPER(TRIM(c.subject)))
                             OR UPPER(TRIM(c.class_code)) LIKE CONCAT(UPPER(TRIM(cat.class_code)), '%')
                         )
    WHERE c.teacher_code IN ('p005','p008','P504')
      AND (c.is_archived=0 OR c.is_archived IS NULL)
      AND (c.is_subject_only=0 OR c.is_subject_only IS NULL)
    GROUP BY c.id
    ORDER BY c.teacher_code, c.id
";
$res = $conn->query($sql);
while ($r = $res->fetch_assoc()) {
    [$shown, $src] = cenlearn_get_exact_subject_code($r);
    $row = [
        'id' => (int)$r['id'],
        'teacher' => $r['teacher_code'],
        'name' => $r['class_name'],
        'subject' => $r['subject'],
        'shown' => $shown,
        'src' => $src,
        'cat_id' => $r['cat_id'],
        'cat_subject' => $r['cat_subject'],
        'cat_code' => $r['cat_class_code'],
        'year' => $r['year_level'],
        'course' => $r['program_code'],
        'section' => $r['section'],
        'class_code' => $r['class_code'],
    ];
    $cards[] = $row;
    $norm = strtoupper(preg_replace('/\s+/', '', (string)$r['subject']));
    $shownNorm = strtoupper(preg_replace('/\s+/', '', $shown));
    if ($shownNorm !== $norm) {
        $mismatches[] = $row;
    }
}
file_put_contents(dirname(__DIR__) . '/debug-ad624f.log', json_encode([
    'sessionId' => 'ad624f',
    'runId' => 'repro7',
    'hypothesisId' => 'T',
    'location' => 'scratch/debug_page_codes.php',
    'message' => 'Subject badge the classes page would show',
    'data' => ['cards' => count($cards), 'mismatches' => $mismatches, 'all' => $cards],
    'timestamp' => (int)round(microtime(true) * 1000),
], JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND);
echo 'cards=' . count($cards) . ' mismatches=' . count($mismatches) . PHP_EOL;
foreach ($mismatches as $m) {
    echo $m['teacher'] . ' id=' . $m['id'] . ' subject=[' . $m['subject'] . '] shown=[' . $m['shown'] . '] src=' . $m['src'] . ' cat=' . $m['cat_code'] . PHP_EOL;
}
