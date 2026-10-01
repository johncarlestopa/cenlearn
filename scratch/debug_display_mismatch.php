<?php
include __DIR__ . '/../system/includes/conn.php';
$logPath = dirname(__DIR__) . '/debug-ad624f.log';
function exactCode($c) {
    $rawSubj   = trim(preg_replace('/\s+/', ' ', (string)($c['subject'] ?? '')));
    $className = trim((string)($c['class_name'] ?? ''));
    $catSubj   = trim(preg_replace('/\s+/', ' ', (string)($c['cat_subject'] ?? '')));
    $catCode   = trim((string)($c['cat_class_code'] ?? ''));
    if ($rawSubj !== '' && strcasecmp($rawSubj, $className) !== 0) return $rawSubj;
    if ($catSubj !== '' && strcasecmp($catSubj, $className) !== 0) return $catSubj;
    if ($catCode !== '') return $catCode;
    return $c['class_code'] ?? '';
}
$sql = "
    SELECT c.id, c.teacher_code, c.class_code, c.class_name, c.subject, c.section, c.year_level, c.program_code,
           cat.subject AS cat_subject, cat.class_code AS cat_class_code
    FROM classes c
    LEFT JOIN classes cat ON cat.is_subject_only = 1
      AND cat.teacher_code = c.teacher_code
      AND (
          UPPER(TRIM(cat.class_name)) = UPPER(TRIM(c.class_name))
          OR (c.subject IS NOT NULL AND c.subject != '' AND UPPER(TRIM(cat.subject)) = UPPER(TRIM(c.subject)))
          OR (c.subject IS NOT NULL AND c.subject != '' AND UPPER(TRIM(cat.class_code)) = UPPER(TRIM(c.subject)))
          OR UPPER(TRIM(c.class_code)) LIKE CONCAT(UPPER(TRIM(cat.class_code)), '%')
      )
    WHERE (c.is_archived = 0 OR c.is_archived IS NULL)
      AND (c.is_subject_only = 0 OR c.is_subject_only IS NULL)
      AND c.school_year = '2026-2027'
    GROUP BY c.id
";
$q = $conn->query($sql);
$wrong = [];
$shown = [];
while ($q && ($c = $q->fetch_assoc())) {
    $code = exactCode($c);
    $subj = trim(preg_replace('/\s+/', ' ', (string)$c['subject']));
    $shown[] = $c['teacher_code'] . ' ' . $code . ' Y' . $c['year_level'] . ' ' . $c['program_code'] . '-' . $c['section'];
    if (strcasecmp($code, $subj) !== 0) {
        $wrong[] = [
            'id' => $c['id'],
            'teacher' => $c['teacher_code'],
            'stored_subject' => $subj,
            'shown_code' => $code,
            'cat_code' => $c['cat_class_code'],
            'class_code' => $c['class_code'],
            'year' => $c['year_level'],
            'course' => $c['program_code'],
            'section' => $c['section'],
        ];
    }
}
$stu = $conn->query("
    SELECT c.teacher_code, c.subject, c.year_level AS class_year, c.section AS class_section, c.program_code AS class_course,
           u.user_code, u.year_level AS stu_year, u.section AS stu_section, u.program_code AS stu_course
    FROM class_members cm
    JOIN classes c ON c.id = cm.class_id
    JOIN users u ON u.user_code = cm.user_code AND u.user_group = 'STUDENT'
    WHERE (c.is_archived = 0 OR c.is_archived IS NULL)
      AND (c.is_subject_only = 0 OR c.is_subject_only IS NULL)
      AND c.school_year = '2026-2027'
");
$profileOff = 0;
$samples = [];
while ($stu && ($r = $stu->fetch_assoc())) {
    $off = ((int)$r['stu_year'] !== (int)$r['class_year'])
        || strcasecmp(trim((string)$r['stu_section']), trim((string)$r['class_section'])) !== 0
        || strcasecmp(trim((string)$r['stu_course']), trim((string)$r['class_course'])) !== 0;
    if ($off) {
        $profileOff++;
        if (count($samples) < 12) {
            $samples[] = [
                'teacher' => $r['teacher_code'],
                'subject' => $r['subject'],
                'class' => $r['class_year'] . ' ' . $r['class_course'] . '-' . $r['class_section'],
                'student_profile' => $r['stu_year'] . ' ' . $r['stu_course'] . '-' . $r['stu_section'],
            ];
        }
    }
}
file_put_contents($logPath, json_encode([
    'sessionId' => 'ad624f',
    'runId' => 'repro',
    'hypothesisId' => 'E',
    'location' => 'scratch/debug_display_mismatch.php',
    'message' => 'Shown subject code and student profile versus class',
    'data' => [
        'classes' => count($shown),
        'shown_code_differs' => $wrong,
        'student_rows_profile_differs' => $profileOff,
        'samples' => $samples,
    ],
    'timestamp' => (int)round(microtime(true) * 1000),
], JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND);
echo "classes=" . count($shown) . " code_diff=" . count($wrong) . " profile_off=$profileOff\n";
