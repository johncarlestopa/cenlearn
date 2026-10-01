<?php
require __DIR__ . '/../system/includes/conn.php';
require_once __DIR__ . '/../system/includes/student_class_sync.php';

$student = '2025228476';
foreach (['XOB696', '2025228476', 'xob696'] as $try) {
    $t = $conn->real_escape_string($try);
    $hit = $conn->query("SELECT user_code FROM users WHERE user_code='$t' OR UPPER(user_code)=UPPER('$t') LIMIT 1");
    if ($hit && $hit->num_rows) {
        $student = $hit->fetch_assoc()['user_code'];
        break;
    }
}
echo "Using student code: $student\n";
$teacher = 'p005';
$ucEsc = $conn->real_escape_string($student);

echo "=== Student ===\n";
$u = $conn->query("SELECT * FROM users WHERE user_code='$ucEsc' LIMIT 1")->fetch_assoc();
print_r(array_intersect_key($u ?: [], array_flip(['user_code','first_name','last_name','program_code','year_level','section','school_year','semester'])));

echo "\n=== DB enrollments ===\n";
$q = $conn->query("
  SELECT c.id, c.class_name, c.class_code, c.program_code, c.year_level, c.section, c.teacher_code
  FROM class_members cm JOIN classes c ON cm.class_id=c.id
  WHERE cm.user_code='$ucEsc' AND (c.is_subject_only=0 OR c.is_subject_only IS NULL) AND (c.is_archived=0 OR c.is_archived IS NULL)
  ORDER BY c.class_name
");
$n = 0;
while ($r = $q->fetch_assoc()) {
    $n++;
    echo "$n. {$r['class_name']} | {$r['class_code']} | {$r['teacher_code']}\n";
}
echo "Total: $n\n";

echo "\n=== p005 classes (IS Y1 B) ===\n";
$q2 = $conn->query("
  SELECT c.id, c.class_name, c.class_code, c.year_level, c.section,
    (SELECT COUNT(*) FROM class_members cm JOIN users u ON cm.user_code=u.user_code WHERE cm.class_id=c.id AND u.user_group='STUDENT' AND cm.user_code='$ucEsc') AS has_student
  FROM classes c
  WHERE c.teacher_code='p005' AND c.year_level=1 AND UPPER(c.section)='B'
    AND (c.is_archived=0 OR c.is_archived IS NULL) AND (c.is_subject_only=0 OR c.is_subject_only IS NULL)
  ORDER BY c.class_name
");
while ($r = $q2->fetch_assoc()) {
    echo "{$r['class_name']} | has_student={$r['has_student']}\n";
}

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
unset($_SESSION['cenlearn_stu_class_sync_XOB696']);
$sync = cenlearn_refresh_student_classes_from_technopal($conn, $student);
echo "\n=== Sync result ===\n";
print_r($sync);

echo "\n=== DB enrollments after sync ===\n";
$q = $conn->query("
  SELECT c.id, c.class_name, c.class_code, c.teacher_code
  FROM class_members cm JOIN classes c ON cm.class_id=c.id
  WHERE cm.user_code='$ucEsc' AND (c.is_subject_only=0 OR c.is_subject_only IS NULL) AND (c.is_archived=0 OR c.is_archived IS NULL)
  ORDER BY c.class_name
");
$n = 0;
while ($r = $q->fetch_assoc()) {
    $n++;
    echo "$n. {$r['class_name']} | {$r['teacher_code']}\n";
}
echo "Total: $n\n";
