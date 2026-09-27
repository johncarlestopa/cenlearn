<?php
require_once 'system/includes/conn.php';
require_once 'system/shared/analytics_engine.php';

function test_multi_class_rec($conn, $student_code) {
    $uc = $conn->real_escape_string(trim($student_code));

    // 1. Fetch all active, unarchived classes where student is enrolled
    $classesQ = $conn->query("
        SELECT c.id AS class_id, c.class_name, c.subject, c.section, c.year_level, c.teacher_code,
               u.first_name AS teacher_first, u.last_name AS teacher_last
        FROM class_members cm
        JOIN classes c ON cm.class_id = c.id
        LEFT JOIN users u ON UPPER(TRIM(c.teacher_code)) = UPPER(TRIM(u.user_code))
        WHERE cm.user_code = '$uc'
          AND (c.is_archived = 0 OR c.is_archived IS NULL)
        ORDER BY c.class_name ASC
    ");

    $enrolledClasses = [];
    if ($classesQ && $classesQ->num_rows > 0) {
        while ($c = $classesQ->fetch_assoc()) {
            $enrolledClasses[] = $c;
        }
    }

    $allClassResults = [];
    $totalTopicsCount = 0;
    $highPriorityCount = 0;
    $medPriorityCount = 0;
    $lowPriorityCount = 0;
    $remediationCount = 0;
    $reinforcementCount = 0;
    $enrichmentCount = 0;
    $masteredCount = 0;
    $improvingCount = 0;
    $classesNeedingAttention = 0;

    foreach ($enrolledClasses as $cls) {
        $cid = intval($cls['class_id']);
        $cName = trim($cls['class_name'] ?? 'Class');
        $cSub = trim($cls['subject'] ?? '');
        $tName = trim(($cls['teacher_first'] ?? '') . ' ' . ($cls['teacher_last'] ?? ''));

        // 2. Discover all topics belonging to this class
        $discoveredTopics = [];

        // a. From topic_performance
        $tpQ = $conn->query("
            SELECT DISTINCT topic FROM topic_performance
            WHERE class_id = $cid AND student_code = '$uc' AND total_points_available > 0
        ");
        if ($tpQ) {
            while ($tp = $tpQ->fetch_assoc()) {
                $discoveredTopics[] = $tp['topic'];
            }
        }

        // b. From quizzes + questions in this class
        $qqQ = $conn->query("
            SELECT DISTINCT qq.topic FROM quiz_questions qq
            JOIN quizzes q ON qq.quiz_id = q.id
            WHERE q.class_id = $cid AND qq.topic IS NOT NULL AND qq.topic != ''
        ");
        if ($qqQ) {
            while ($qq = $qqQ->fetch_assoc()) {
                $discoveredTopics[] = $qq['topic'];
            }
        }

        // c. From class_modules in this class
        $cmQ = $conn->query("
            SELECT DISTINCT topic, title FROM class_modules
            WHERE class_id = $cid
        ");
        if ($cmQ) {
            while ($cm = $cmQ->fetch_assoc()) {
                if (!empty($cm['topic'])) $discoveredTopics[] = $cm['topic'];
                elseif (!empty($cm['title'])) $discoveredTopics[] = $cm['title'];
            }
        }

        // d. From study_plan_records in this class
        $sprQ = $conn->query("
            SELECT DISTINCT topic_name FROM study_plan_records
            WHERE class_id = $cid AND student_code = '$uc'
        ");
        if ($sprQ) {
            while ($spr = $sprQ->fetch_assoc()) {
                $discoveredTopics[] = $spr['topic_name'];
            }
        }

        // Clean, resolve specific topic names, and deduplicate
        $uniqueTopics = [];
        foreach ($discoveredTopics as $rawT) {
            $specT = cenlearn_resolve_specific_topic($rawT, $cid, $conn);
            if (!empty($specT) && !in_array($specT, $uniqueTopics)) {
                $uniqueTopics[] = $specT;
            }
        }

        // If no topics discovered, provide course-level competency
        if (empty($uniqueTopics)) {
            $uniqueTopics[] = cenlearn_resolve_specific_topic('', $cid, $conn);
        }

        // 3. For each topic in this class, generate/retrieve the study plan
        $classTopicItems = [];
        $classHighCount = 0;
        $classMasterySum = 0;

        foreach ($uniqueTopics as $topicTitle) {
            $plan = cenlearn_get_ai_study_plan($conn, $cid, $uc, $topicTitle);
            $mastery = floatval($plan['current_mastery'] ?? $plan['baseline_score'] ?? 70.0);
            $pri = strtoupper($plan['priority'] ?? 'MEDIUM');
            $need = strtoupper($plan['learning_need'] ?? 'REINFORCEMENT');

            if ($pri === 'HIGH') {
                $highPriorityCount++;
                $classHighCount++;
            } elseif ($pri === 'MEDIUM') {
                $medPriorityCount++;
            } else {
                $lowPriorityCount++;
            }

            if ($need === 'REMEDIATION') $remediationCount++;
            elseif ($need === 'REINFORCEMENT') $reinforcementCount++;
            else $enrichmentCount++;

            if ($mastery >= 80.0) $masteredCount++;

            // Check trend
            $trend = 'UNAVAILABLE';
            if (!empty($plan['weak_topics'])) {
                foreach ($plan['weak_topics'] as $wt) {
                    if (strcasecmp($wt['topic'], $topicTitle) === 0 && !empty($wt['score_trend'])) {
                        $trend = $wt['score_trend'];
                        break;
                    }
                }
            }
            if (in_array($trend, ['IMPROVING', 'STRONGLY_IMPROVING'])) $improvingCount++;

            $classMasterySum += $mastery;
            $totalTopicsCount++;

            $classTopicItems[] = [
                'topic' => $topicTitle,
                'current_mastery' => $mastery,
                'baseline_score' => floatval($plan['baseline_score'] ?? $mastery),
                'target_score' => floatval($plan['target_score'] ?? 80.0),
                'learning_gap' => floatval($plan['learning_gap'] ?? 0.0),
                'priority' => $pri,
                'learning_need' => $need,
                'score_trend' => $trend,
                'recommended_hours' => floatval($plan['recommended_hours'] ?? 2.0),
                'recommended_days' => intval($plan['recommended_days'] ?? 4),
                'learning_objective' => $plan['learning_objective'] ?? '',
                'reason' => $plan['reason'] ?? '',
                'model_confidence' => floatval($plan['model_confidence'] ?? 85.0),
                'teacher_review' => $plan['teacher_review'] ?? [],
                'study_plan_id' => $plan['study_plan_id'] ?? null,
                'plan_status' => $plan['plan_status'] ?? 'NOT_STARTED',
                'completion_rate' => floatval($plan['completion_rate'] ?? 0.0),
                'activities_planned' => intval($plan['activities_planned'] ?? 0),
                'activities_completed' => intval($plan['activities_completed'] ?? 0),
                'day_by_day_plan' => $plan['day_by_day_plan'] ?? [],
                'previous_outcome' => $plan['previous_outcome'] ?? null,
                'adaptive_recommendation' => $plan['adaptive_recommendation'] ?? []
            ];
        }

        // Sort topics inside this class: HIGH priority first, then MEDIUM, then LOW
        usort($classTopicItems, function($a, $b) {
            $priMap = ['HIGH' => 3, 'MEDIUM' => 2, 'LOW' => 1];
            $diff = ($priMap[$b['priority']] ?? 2) <=> ($priMap[$a['priority']] ?? 2);
            if ($diff !== 0) return $diff;
            return $a['current_mastery'] <=> $b['current_mastery'];
        });

        if ($classHighCount > 0) {
            $classesNeedingAttention++;
        }

        $avgClassMastery = count($classTopicItems) > 0 ? round($classMasterySum / count($classTopicItems), 1) : 70.0;

        $allClassResults[] = [
            'class_id' => $cid,
            'class_name' => $cName,
            'subject' => $cSub,
            'section' => $cls['section'] ?? '',
            'teacher_name' => $tName,
            'average_mastery' => $avgClassMastery,
            'status' => $classHighCount > 0 ? 'NEEDS_ATTENTION' : 'ON_TRACK',
            'high_priority_count' => $classHighCount,
            'topics' => $classTopicItems
        ];
    }

    return [
        'success' => true,
        'student_code' => $student_code,
        'overall_summary' => [
            'total_classes' => count($enrolledClasses),
            'classes_needing_attention' => $classesNeedingAttention,
            'total_topics_analyzed' => $totalTopicsCount,
            'high_priority_topics' => $highPriorityCount,
            'medium_priority_topics' => $medPriorityCount,
            'low_priority_topics' => $lowPriorityCount,
            'remediation_count' => $remediationCount,
            'reinforcement_count' => $reinforcementCount,
            'enrichment_count' => $enrichmentCount,
            'mastered_topics' => $masteredCount,
            'improving_topics' => $improvingCount
        ],
        'classes' => $allClassResults
    ];
}

$uc = '2023119490';
$res = test_multi_class_rec($conn, $uc);
echo "=== OVERALL SUMMARY ===\n";
print_r($res['overall_summary']);
echo "\n=== CLASSES & TOPIC RECOMMENDATIONS ===\n";
foreach ($res['classes'] as $cls) {
    echo "\nCLASS: {$cls['class_name']} ({$cls['subject']}) - Status: {$cls['status']}, Avg Mastery: {$cls['average_mastery']}%\n";
    foreach ($cls['topics'] as $top) {
        echo "  - [{$top['priority']}] {$top['topic']} | Mastery: {$top['current_mastery']}% | Need: {$top['learning_need']} | Schedule: {$top['recommended_hours']}h/day for {$top['recommended_days']}d\n";
    }
}
