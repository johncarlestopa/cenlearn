<?php
require __DIR__ . '/../system/includes/conn.php';
$s = '2025228476';
$q = $conn->query("SELECT c.id,c.class_name,c.year_level,c.is_archived,c.is_subject_only,c.teacher_code FROM class_members cm JOIN classes c ON cm.class_id=c.id WHERE cm.user_code='$s'");
while ($r = $q->fetch_assoc()) print_r($r);
