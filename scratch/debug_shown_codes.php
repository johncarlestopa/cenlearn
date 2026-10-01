<?php
include __DIR__ . '/../system/includes/conn.php';
function exactCode($c) {
    $rawSubj   = trim(preg_replace('/\s+/', ' ', (string)($c['subject'] ?? '')));
    $className = trim((string)($c['class_name'] ?? ''));
    $catSubj   = trim(preg_replace('/\s+/', ' ', (string)($c['cat_subject'] ?? '')));
    $catCode   = trim((string)($c['cat_class_code'] ?? ''));
    if ($rawSubj !== '' && strcasecmp($rawSubj, $className) !== 0) return ['src' => 'subject', 'code' => $rawSubj];
    if ($catSubj !== '' && strcasecmp($catSubj, $className) !== 0) return ['src' => 'catalog_subject', 'code' => $catSubj];
    if ($catCode !== '') return ['src' => 'catalog_code', 'code' => $catCode];
    return ['src' => 'class_code', 'code' => $c['class_code'] ?? ''];
}
$sql = "
    SELECT c.*, COALESCE(cm.student_count, 0) AS student_count,
           cat.subject AS cat_subject, cat.class_code AS cat_class_code
    FROM classes c
    LEFT JOIN (
        SELECT cm.class_id, COUNT(DISTINCT cm.user_code) AS student_count
        FROM class_members cm JOIN users u ON cm.user_code = u.user_code
        WHERE u.user_group = 'STUDENT' GROUP BY cm.class_id
    ) cm ON cm.class_id = c.id
    LEFT JOIN classes cat ON cat.is_subject_only = 1 AND cat.teacher_code = c.teacher_code
      AND (
        UPPER(TRIM(cat.class_name)) = UPPER(TRIM(c.class_name))
        OR (c.subject IS NOT NULL AND c.subject != '' AND UPPER(TRIM(cat.subject)) = UPPER(TRIM(c.subject)))
        OR (c.subject IS NOT NULL AND c.subject != '' AND UPPER(TRIM(cat.class_code)) = UPPER(TRIM(c.subject)))
        OR UPPER(TRIM(c.class_code)) LIKE CONCAT(UPPER(TRIM(cat.class_code)), '%')
      )
    WHERE (c.is_archived=0 OR c.is_archived IS NULL) AND (c.is_subject_only=0 OR c.is_subject_only IS NULL)
    GROUP BY c.id
";
$q = $conn->query($sql);
$bad = [];
$cards = [];
while ($q && ($c = $q->fetch_assoc())) {
    $ex = exactCode($c);
    $label = $c['teacher_code'] . ' ' . $ex['code'] . ' (' . $ex['src'] . ') Y' . ($c['year_level'] ?: '1') . ' ' . ($c['program_code'] ?: 'N/A') . ' Sec ' . ($c['section'] ?: 'A') . ' n=' . $c['student_count'] . ' class_code=' . $c['class_code'] . ' cat=' . ($c['cat_class_code'] ?? '');
    $cards[] = $label;
    if ($ex['src'] !== 'subject' || strcasecmp(preg_replace('/\s+/', '', $ex['code']), preg_replace('/\s+/', '', (string)$c['subject'])) !== 0) {
        $bad[] = $label;
    }
}
file_put_contents(dirname(__DIR__) . '/debug-ad624f.log', json_encode([
    'sessionId' => 'ad624f',
    'runId' => 'repro2',
    'hypothesisId' => 'K',
    'location' => 'scratch/debug_shown_codes.php',
    'message' => 'Exact labels the classes page renders',
    'data' => ['cards' => count($cards), 'wrong_source' => $bad],
    'timestamp' => (int)round(microtime(true) * 1000),
], JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND);
echo "cards=" . count($cards) . " wrong=" . count($bad) . "\n";
foreach ($cards as $line) echo $line, "\n";
