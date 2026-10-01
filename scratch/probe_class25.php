<?php
require __DIR__ . '/../system/includes/conn.php';
foreach ([17, 25, 523] as $cid) {
    echo "=== class $cid ===\n";
    $q = $conn->query("SELECT u.user_code, u.last_name, u.year_level, u.section FROM class_members cm JOIN users u ON cm.user_code=u.user_code WHERE cm.class_id=$cid ORDER BY u.last_name");
    while ($r = $q->fetch_assoc()) echo "  {$r['user_code']} {$r['last_name']} y{$r['year_level']} {$r['section']}\n";
}

// Students in ANY p005 class with schedule 043057
echo "\n=== All p005 classes with 043057 in schedule ===\n";
$q = $conn->query("SELECT id, class_name, class_code, schedule_json FROM classes WHERE teacher_code='p005' AND schedule_json LIKE '%043057%'");
while ($c = $q->fetch_assoc()) {
    echo "{$c['id']} {$c['class_name']} {$c['class_code']}\n";
    $id = (int)$c['id'];
    $m = $conn->query("SELECT user_code FROM class_members WHERE class_id=$id");
    while ($r = $m->fetch_assoc()) echo "  {$r['user_code']}\n";
}
