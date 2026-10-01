<?php
require __DIR__ . '/../system/includes/conn.php';
$student = '2025228476';
$q = $conn->query("
  SELECT c.id, c.class_name, c.teacher_code, c.schedule_json
  FROM classes c
  WHERE UPPER(c.program_code)='IS' AND c.year_level=2 AND UPPER(c.section)='A'
    AND (c.is_archived=0 OR c.is_archived IS NULL) AND (c.is_subject_only=0 OR c.is_subject_only IS NULL)
    AND NOT EXISTS (SELECT 1 FROM class_members cm WHERE cm.class_id=c.id AND cm.user_code='$student')
  ORDER BY c.class_name
");
while ($r = $q->fetch_assoc()) {
    echo "{$r['class_name']} | {$r['teacher_code']} | {$r['schedule_json']}\n";
}
