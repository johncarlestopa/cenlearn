<?php
require __DIR__ . '/../system/includes/conn.php';
$anchor = '2025221314';
$student = '2025228476';
$q = $conn->query("
  SELECT c.id, c.class_name, c.teacher_code,
    (SELECT COUNT(*) FROM class_members cm2 JOIN users u ON cm2.user_code=u.user_code WHERE cm2.class_id=c.id AND u.user_group='STUDENT') AS n,
    (SELECT COUNT(*) FROM class_members cm3 WHERE cm3.class_id=c.id AND cm3.user_code='$anchor') AS peer,
    (SELECT COUNT(*) FROM class_members cm4 WHERE cm4.class_id=c.id AND cm4.user_code='$student') AS me
  FROM classes c
  WHERE UPPER(c.program_code)='IS' AND c.year_level=2 AND UPPER(c.section)='A'
    AND (c.is_archived=0 OR c.is_archived IS NULL) AND (c.is_subject_only=0 OR c.is_subject_only IS NULL)
    AND c.schedule_json LIKE '%technopal%'
  ORDER BY c.class_name
");
while ($r = $q->fetch_assoc()) {
    if ((int)$r['peer'] === 1 && (int)$r['me'] === 0) {
        echo "MISSING: {$r['class_name']} ({$r['teacher_code']}) n={$r['n']}\n";
    }
}
