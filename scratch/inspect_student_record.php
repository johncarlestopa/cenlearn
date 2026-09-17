<?php
include __DIR__ . '/../system/includes/conn.php';

// Find which class has student ABLAZA (2023119494)
$q = $conn->query("
    SELECT c.id, c.class_name, c.teacher_code 
    FROM class_members cm 
    JOIN classes c ON cm.class_id = c.id 
    WHERE cm.user_code = '2023119494'
");
echo "Classes for ABLAZA (2023119494):\n";
$classIds = [];
while ($r = $q->fetch_assoc()) {
    echo "Class ID: {$r['id']} - {$r['class_name']} (Teacher: {$r['teacher_code']})\n";
    $classIds[] = (int)$r['id'];
}

foreach ($classIds as $cid) {
    echo "\n=== Columns for Class $cid ===\n";
    $cols = $conn->query("SELECT id, component, title, max_score, term, session_id, is_f2f FROM class_record_columns WHERE class_id = $cid");
    while ($c = $cols->fetch_assoc()) {
        echo "  Col ID {$c['id']} | {$c['component']} | {$c['title']} | max: {$c['max_score']} | term: {$c['term']}\n";
        $sc = $conn->query("SELECT score FROM class_record_scores WHERE column_id = {$c['id']} AND student_code = '2023119494'")->fetch_assoc();
        echo "    -> Score for 2023119494: " . ($sc ? $sc['score'] : 'NONE') . "\n";
    }
}
