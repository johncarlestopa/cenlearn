<?php
require 'system/includes/conn.php';
$tables = ['class_modules', 'modules', 'quizzes', 'quiz_questions', 'assignments', 'student_assignments', 'quiz_attempts', 'student_quiz_answers', 'topic_performance', 'study_plan_records', 'study_plan_activities'];
foreach ($tables as $t) {
    $res = $conn->query("DESCRIBE $t");
    if ($res) {
        echo "=== $t ===\n";
        while ($row = $res->fetch_assoc()) {
            echo "  " . $row['Field'] . " (" . $row['Type'] . ")\n";
        }
    } else {
        echo "=== $t (NOT FOUND) ===\n";
    }
}
