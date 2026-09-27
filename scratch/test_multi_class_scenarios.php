<?php
include 'system/includes/conn.php';
include 'system/shared/analytics_engine.php';

echo "====================================================================\n";
echo "CENLEARN MULTI-CLASS TOPIC RECOMMENDATION & STUDY PLAN TEST SUITE\n";
echo "====================================================================\n\n";

// ── TEST SCENARIO 1 & 2: Multiple Enrolled Classes Separation ──
echo "[TEST SCENARIO 1 & 2: Multiple Enrolled Classes for Student 2023119490]\n";
$multi = cenlearn_get_student_multi_class_recommendations($conn, '2023119490');
echo "Enrolled Classes Detected: " . count($multi['classes']) . "\n";
echo "Summary Classes Needing Attention: " . $multi['summary']['classes_needing_attention'] . "\n";
echo "Summary High Priority Topics: " . $multi['summary']['high_priority_topics'] . "\n";

foreach ($multi['classes'] as $cls) {
    echo "\nClass " . $cls['class_id'] . " (" . $cls['class_name'] . " / " . $cls['subject'] . "):\n";
    echo "  Status: " . $cls['status'] . " | Avg Mastery: " . $cls['average_mastery'] . "%\n";
    foreach ($cls['topics'] as $t) {
        echo "    Topic: [" . $t['topic'] . "] | Mastery: " . $t['current_mastery'] . "% | Need: " . $t['learning_need'] . " | Priority: " . $t['priority'] . " | Trend: " . $t['score_trend'] . "\n";
        echo "    Reason: " . substr($t['reason'], 0, 100) . "...\n";
    }
}

// ── TEST SCENARIO 3: Same Topic Name across Different Classes ──
echo "\n====================================================================\n";
echo "[TEST SCENARIO 3: Same Topic Name Across Different Classes (Partitioning)]\n";
// Suppose both Class 10 and Class 36 have a topic named "Functions" or "Quantitative Analysis"
// Verify that cenlearn_get_ai_study_plan produces isolated plans without mixing data
$planA = cenlearn_get_ai_study_plan($conn, 10, '2023119490', 'Functions');
$planB = cenlearn_get_ai_study_plan($conn, 36, '2023119490', 'Functions');

echo "Class 10 Plan for 'Functions':\n";
echo "  Class ID in Plan: " . $planA['student_class_id'] . " | Focus: " . $planA['focus_topic'] . " | Mastery: " . $planA['current_mastery'] . "%\n";
echo "Class 36 Plan for 'Functions':\n";
echo "  Class ID in Plan: " . $planB['student_class_id'] . " | Focus: " . $planB['focus_topic'] . " | Mastery: " . $planB['current_mastery'] . "%\n";

if ($planA['student_class_id'] === 10 && $planB['student_class_id'] === 36) {
    echo "  >> SUCCESS: Class 10 and Class 36 maintain strict independence for identical topic names.\n";
} else {
    echo "  >> FAILURE: Cross-class contamination detected!\n";
}

// ── TEST SCENARIO 4: Improvement (Pre 58% -> Post 78%) ──
echo "\n====================================================================\n";
echo "[TEST SCENARIO 4: Measured Learning Gain & Adaptation (Pre -> Post Assessment)]\n";
$prePlan = cenlearn_get_ai_study_plan($conn, 10, 'TEST_STU_ADAPT_01', 'Quadratic Equations');
$planId = $prePlan['study_plan_id'] ?? 0;
echo "Created Test Study Plan ID: " . $planId . " with Baseline Mastery: " . $prePlan['current_mastery'] . "%\n";
echo "Pre-Assessment Priority: " . $prePlan['priority'] . " | Learning Need: " . $prePlan['learning_need'] . "\n";

// Record post-assessment of 78% (improvement of +20 pts)
$outcomeRes = cenlearn_record_study_plan_outcome($conn, $planId, 78.0);
echo "Post-Assessment Recorded: " . $outcomeRes['post_score'] . "% (Gain: +" . $outcomeRes['improvement'] . " pts, Gain Level: " . $outcomeRes['learning_gain'] . ")\n";

// Fetch updated study plan
$updatedPlan = cenlearn_get_ai_study_plan($conn, 10, 'TEST_STU_ADAPT_01', 'Quadratic Equations');
echo "Updated Adaptive Plan:\n";
echo "  Adaptive Category: " . ($updatedPlan['adaptive_recommendation']['category'] ?? 'N/A') . "\n";
echo "  Adaptive Message: " . ($updatedPlan['adaptive_recommendation']['message'] ?? 'N/A') . "\n";

// ── TEST SCENARIO 5: No Performance Data (Insufficient Data Baseline) ──
echo "\n====================================================================\n";
echo "[TEST SCENARIO 5: Topic with Insufficient Performance Data]\n";
$noDataPlan = cenlearn_get_ai_study_plan($conn, 10, 'NEW_STUDENT_NO_DATA_99', 'Advanced Optimization');
echo "Topic: " . $noDataPlan['focus_topic'] . "\n";
echo "Baseline Established: " . $noDataPlan['baseline_score'] . "% | Reason: " . substr($noDataPlan['reason'], 0, 80) . "...\n";
echo "Initial Schedule: " . $noDataPlan['schedule'] . "\n";
echo "Adaptive Action: " . ($noDataPlan['adaptive_recommendation']['category'] ?? 'N/A') . "\n";

echo "\n====================================================================\n";
echo "TEST SUITE COMPLETED SUCCESSFULLY!\n";
echo "====================================================================\n";
