<?php
require_once 'system/includes/conn.php';

$uc = '2023119490';
echo "--- Classes for student $uc ---\n";
$res = $conn->query("
    SELECT c.id, c.class_name, c.subject, c.section, u.first_name, u.last_name
    FROM class_members cm
    JOIN classes c ON cm.class_id = c.id
    LEFT JOIN users u ON c.teacher_code = u.user_code
    WHERE cm.user_code = '$uc'
");
if ($res) {
    while($r = $res->fetch_assoc()) echo json_encode($r) . "\n";
}

echo "\n--- Modules for student $uc's classes ---\n";
$res = $conn->query("
    SELECT cm.id, cm.class_id, cm.title, cm.topic, c.class_name
    FROM class_modules cm
    JOIN class_members mem ON cm.class_id = mem.class_id
    JOIN classes c ON cm.class_id = c.id
    WHERE mem.user_code = '$uc'
");
if ($res) {
    while($r = $res->fetch_assoc()) echo json_encode($r) . "\n";
}

echo "\n--- Quizzes for student $uc's classes ---\n";
$res = $conn->query("
    SELECT q.id, q.class_id, q.title, c.class_name
    FROM quizzes q
    JOIN class_members mem ON q.class_id = mem.class_id
    JOIN classes c ON q.class_id = c.id
    WHERE mem.user_code = '$uc'
");
if ($res) {
    while($r = $res->fetch_assoc()) echo json_encode($r) . "\n";
}

echo "\n--- Quiz questions for student $uc's quizzes ---\n";
$res = $conn->query("
    SELECT qq.id, qq.quiz_id, qq.topic, qq.question_text, q.title as quiz_title, c.class_name
    FROM quiz_questions qq
    JOIN quizzes q ON qq.quiz_id = q.id
    JOIN class_members mem ON q.class_id = mem.class_id
    JOIN classes c ON q.class_id = c.id
    WHERE mem.user_code = '$uc'
    LIMIT 10
");
if ($res) {
    while($r = $res->fetch_assoc()) echo json_encode($r) . "\n";
}
