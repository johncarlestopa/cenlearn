<?php
require_once 'system/includes/conn.php';

try {
    $conn->query("ALTER TABLE study_plan_records ADD INDEX idx_spr_class_stu_topic (class_id, student_code, topic_name)");
    echo "Index idx_spr_class_stu_topic added successfully.\n";
} catch (\Throwable $e) {
    echo "Notice: " . $e->getMessage() . "\n";
}
