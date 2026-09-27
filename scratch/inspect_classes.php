<?php
require_once 'system/includes/conn.php';

echo "=== CHECKING STUDENT ENROLLMENTS & CLASSES ===\n";
$res = $conn->query("
    SELECT cm.user_code, c.id AS class_id, c.class_name, c.subject, c.section,
           (SELECT COUNT(*) FROM topic_performance tp WHERE tp.class_id=c.id AND tp.student_code=cm.user_code) as tp_count,
           (SELECT COUNT(*) FROM class_modules m WHERE m.class_id=c.id) as mod_count,
           (SELECT COUNT(*) FROM quizzes q WHERE q.class_id=c.id) as quiz_count
    FROM class_members cm
    JOIN classes c ON cm.class_id = c.id
    WHERE (c.is_archived=0 OR c.is_archived IS NULL)
    ORDER BY cm.user_code, c.id
    LIMIT 20
");
while($r = $res->fetch_assoc()) {
    echo "Student: {$r['user_code']} | Class: {$r['class_name']} ({$r['subject']}) [ID: {$r['class_id']}] | Topics: {$r['tp_count']}, Modules: {$r['mod_count']}, Quizzes: {$r['quiz_count']}\n";
}

echo "\n=== ALL TOPICS PER CLASS IN THE SYSTEM ===\n";
// From topic_performance
$res = $conn->query("
    SELECT DISTINCT c.id as class_id, c.class_name, c.subject, tp.topic, 'topic_performance' as src
    FROM topic_performance tp
    JOIN classes c ON tp.class_id = c.id
");
while($r = $res->fetch_assoc()) {
    echo "Class [{$r['class_id']}] {$r['class_name']} ({$r['subject']}) -> Topic: {$r['topic']} (source: {$r['src']})\n";
}

// From quiz_questions
$res = $conn->query("
    SELECT DISTINCT c.id as class_id, c.class_name, c.subject, qq.topic, 'quiz_questions' as src
    FROM quiz_questions qq
    JOIN quizzes q ON qq.quiz_id = q.id
    JOIN classes c ON q.class_id = c.id
    WHERE qq.topic IS NOT NULL AND qq.topic != ''
");
while($r = $res->fetch_assoc()) {
    echo "Class [{$r['class_id']}] {$r['class_name']} ({$r['subject']}) -> Topic: {$r['topic']} (source: {$r['src']})\n";
}

// From class_modules
$res = $conn->query("
    SELECT DISTINCT c.id as class_id, c.class_name, c.subject, cm.topic, cm.title, 'class_modules' as src
    FROM class_modules cm
    JOIN classes c ON cm.class_id = c.id
");
while($r = $res->fetch_assoc()) {
    echo "Class [{$r['class_id']}] {$r['class_name']} ({$r['subject']}) -> Module Topic: {$r['topic']}, Title: {$r['title']} (source: {$r['src']})\n";
}
