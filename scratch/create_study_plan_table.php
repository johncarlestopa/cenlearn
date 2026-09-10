<?php
require_once __DIR__ . '/../system/includes/conn.php';

echo "Creating student_study_plan_history table if not exists...\n";

$sql = "CREATE TABLE IF NOT EXISTS `student_study_plan_history` (
    `id` int(11) NOT NULL AUTO_INCREMENT,
    `student_code` varchar(50) NOT NULL,
    `overall_risk` varchar(50) NOT NULL DEFAULT 'on_track',
    `risk_score` int(11) NOT NULL DEFAULT 0,
    `recommendations_json` text DEFAULT NULL,
    `topic_plans_json` longtext DEFAULT NULL,
    `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_student_plan` (`student_code`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";

if ($conn->query($sql)) {
    echo "[OK] student_study_plan_history created or already exists.\n";
} else {
    echo "[ERROR] " . $conn->error . "\n";
}
