<?php
require_once 'system/includes/conn.php';
require_once 'system/shared/analytics_engine.php';

$uc = '2023119490';

echo "=== TESTING SPECIFIC FOCUS TOPICS FOR STUDENT $uc ===\n";

// Test Class 10 (Business Intelligence)
$plan10 = cenlearn_get_ai_study_plan($conn, 10, $uc);
echo "\nClass 10 Study Plan:\n";
echo "Focus Topic: " . ($plan10['focus_topic'] ?? 'NULL') . "\n";
echo "Learning Need: " . ($plan10['learning_need'] ?? 'NULL') . "\n";
echo "Priority: " . ($plan10['priority'] ?? 'NULL') . "\n";
echo "Learning Objective: " . ($plan10['learning_objective'] ?? 'NULL') . "\n";
echo "Reason: " . ($plan10['reason'] ?? 'NULL') . "\n";

// Test Class 36 (Quantitative Methods)
$plan36 = cenlearn_get_ai_study_plan($conn, 36, $uc);
echo "\nClass 36 Study Plan:\n";
echo "Focus Topic: " . ($plan36['focus_topic'] ?? 'NULL') . "\n";
echo "Learning Need: " . ($plan36['learning_need'] ?? 'NULL') . "\n";
echo "Priority: " . ($plan36['priority'] ?? 'NULL') . "\n";
echo "Learning Objective: " . ($plan36['learning_objective'] ?? 'NULL') . "\n";
echo "Reason: " . ($plan36['reason'] ?? 'NULL') . "\n";

echo "\n--- VERIFICATION OF SPECIFICITY ---\n";
$isGen10 = in_array(strtolower($plan10['focus_topic'] ?? ''), ['general', 'general subject concepts', '']);
$isGen36 = in_array(strtolower($plan36['focus_topic'] ?? ''), ['general', 'general subject concepts', '']);
echo "Class 10 Specific: " . (!$isGen10 ? "YES (" . $plan10['focus_topic'] . ")" : "NO (Generic)") . "\n";
echo "Class 36 Specific: " . (!$isGen36 ? "YES (" . $plan36['focus_topic'] . ")" : "NO (Generic)") . "\n";
