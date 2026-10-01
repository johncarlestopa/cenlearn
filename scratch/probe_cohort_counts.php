<?php
require __DIR__ . '/../system/includes/conn.php';
$classId = 21;
$q = $conn->query("SELECT cm.user_code FROM class_members cm JOIN users u ON cm.user_code=u.user_code WHERE cm.class_id=$classId AND u.user_group='STUDENT' LIMIT 40");
$counts = [];
while ($r = $q->fetch_assoc()) {
    $uc = $conn->real_escape_string($r['user_code']);
    $n = (int)$conn->query("
      SELECT COUNT(*) AS c FROM class_members cm
      JOIN classes c ON cm.class_id=c.id
      WHERE cm.user_code='$uc' AND c.teacher_code!=cm.user_code
        AND (c.is_archived=0 OR c.is_archived IS NULL)
        AND (c.is_subject_only=0 OR c.is_subject_only IS NULL)
    ")->fetch_assoc()['c'];
    $counts[$n] = ($counts[$n] ?? 0) + 1;
}
ksort($counts);
print_r($counts);
$uc = '2025228476';
$n = (int)$conn->query("
  SELECT COUNT(*) AS c FROM class_members cm
  JOIN classes c ON cm.class_id=c.id
  WHERE cm.user_code='$uc' AND c.teacher_code!='$uc'
    AND (c.is_archived=0 OR c.is_archived IS NULL)
    AND (c.is_subject_only=0 OR c.is_subject_only IS NULL)
")->fetch_assoc()['c'];
echo "Student count: $n\n";

// Which subjects do most GEC classmates have that student lacks?
$peer = $conn->query("SELECT cm.user_code FROM class_members cm JOIN users u ON cm.user_code=u.user_code WHERE cm.class_id=$classId AND u.user_group='STUDENT' AND cm.user_code!='2025228476' LIMIT 1")->fetch_assoc()['user_code'];
echo "Peer $peer classes:\n";
$q = $conn->query("SELECT c.class_name FROM class_members cm JOIN classes c ON cm.class_id=c.id WHERE cm.user_code='$peer' AND (c.is_archived=0 OR c.is_archived IS NULL) AND (c.is_subject_only=0 OR c.is_subject_only IS NULL) ORDER BY c.class_name");
while ($r = $q->fetch_assoc()) echo "  {$r['class_name']}\n";

echo "Student classes:\n";
$q = $conn->query("SELECT c.class_name FROM class_members cm JOIN classes c ON cm.class_id=c.id WHERE cm.user_code='2025228476' AND (c.is_archived=0 OR c.is_archived IS NULL) AND (c.is_subject_only=0 OR c.is_subject_only IS NULL) ORDER BY c.class_name");
while ($r = $q->fetch_assoc()) echo "  {$r['class_name']}\n";
