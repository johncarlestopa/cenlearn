<?php
require_once 'system/includes/conn.php';

echo "=== FIXING GENERIC 'General' TOPICS IN DATABASE ===\n";

// Helper to clean module title into a specific topic
function cleanTitleToTopic($title) {
    $t = preg_replace('/\.[a-z0-9]+$/i', '', $title);
    $t = preg_replace('/[_\-]+/i', ' ', $t);
    $t = preg_replace('/\bweek\b.*$/i', '', $t);
    $t = preg_replace('/\bmodule\b.*$/i', '', $t);
    $t = ucwords(strtolower(trim($t)));
    return $t;
}

// 1. Update topic_performance where topic is 'General' or empty
$tpRes = $conn->query("
    SELECT tp.id, tp.class_id, tp.topic, c.class_name, c.subject
    FROM topic_performance tp
    LEFT JOIN classes c ON tp.class_id = c.id
    WHERE tp.topic = 'General' OR tp.topic = 'General Subject Concepts' OR tp.topic = '' OR tp.topic IS NULL
");

if ($tpRes) {
    while ($r = $tpRes->fetch_assoc()) {
        $cid = intval($r['class_id']);
        $newTopic = '';

        // Check if class has module
        $mQ = $conn->query("SELECT title, topic FROM class_modules WHERE class_id = $cid ORDER BY id ASC LIMIT 1");
        if ($mQ && ($mRow = $mQ->fetch_assoc())) {
            if (!empty($mRow['topic']) && strtolower($mRow['topic']) !== 'general') {
                $newTopic = trim($mRow['topic']);
            } elseif (!empty($mRow['title'])) {
                $clean = cleanTitleToTopic($mRow['title']);
                if (strlen($clean) > 3) $newTopic = $clean;
            }
        }

        if (empty($newTopic)) {
            $className = trim($r['class_name'] ?? '');
            if (!empty($className)) {
                $newTopic = ucwords(strtolower($className));
            } elseif (!empty($r['subject'])) {
                $newTopic = trim($r['subject']) . " Core Concepts";
            } else {
                $newTopic = "Core Subject Competencies";
            }
        }

        $escTopic = $conn->real_escape_string($newTopic);
        $conn->query("UPDATE topic_performance SET topic = '$escTopic' WHERE id = " . intval($r['id']));
        echo "Updated topic_performance ID {$r['id']} (Class $cid): '{$r['topic']}' -> '$newTopic'\n";
    }
}

// 2. Update study_plan_records where topic_name is 'General' or 'General Subject Concepts'
$spRes = $conn->query("
    SELECT spr.id, spr.class_id, spr.topic_name, c.class_name, c.subject
    FROM study_plan_records spr
    LEFT JOIN classes c ON spr.class_id = c.id
    WHERE spr.topic_name = 'General' OR spr.topic_name = 'General Subject Concepts' OR spr.topic_name = '' OR spr.topic_name IS NULL
");

if ($spRes) {
    while ($r = $spRes->fetch_assoc()) {
        $cid = intval($r['class_id']);
        $newTopic = '';

        $mQ = $conn->query("SELECT title, topic FROM class_modules WHERE class_id = $cid ORDER BY id ASC LIMIT 1");
        if ($mQ && ($mRow = $mQ->fetch_assoc())) {
            if (!empty($mRow['topic']) && strtolower($mRow['topic']) !== 'general') {
                $newTopic = trim($mRow['topic']);
            } elseif (!empty($mRow['title'])) {
                $clean = cleanTitleToTopic($mRow['title']);
                if (strlen($clean) > 3) $newTopic = $clean;
            }
        }

        if (empty($newTopic)) {
            $className = trim($r['class_name'] ?? '');
            if (!empty($className)) {
                $newTopic = ucwords(strtolower($className));
            } elseif (!empty($r['subject'])) {
                $newTopic = trim($r['subject']) . " Core Concepts";
            } else {
                $newTopic = "Core Subject Competencies";
            }
        }

        $escTopic = $conn->real_escape_string($newTopic);
        $conn->query("UPDATE study_plan_records SET topic_name = '$escTopic' WHERE id = " . intval($r['id']));
        echo "Updated study_plan_records ID {$r['id']} (Class $cid): '{$r['topic_name']}' -> '$newTopic'\n";
    }
}

// 3. Update quiz_questions where topic is 'General'
$qqRes = $conn->query("
    SELECT qq.id, q.class_id, qq.topic, c.class_name
    FROM quiz_questions qq
    JOIN quizzes q ON qq.quiz_id = q.id
    LEFT JOIN classes c ON q.class_id = c.id
    WHERE qq.topic = 'General' OR qq.topic = '' OR qq.topic IS NULL
");

$qqCount = 0;
if ($qqRes) {
    while ($r = $qqRes->fetch_assoc()) {
        $cid = intval($r['class_id']);
        $className = trim($r['class_name'] ?? '');
        $newTopic = !empty($className) ? ucwords(strtolower($className)) : "Foundational Concepts";
        $escTopic = $conn->real_escape_string($newTopic);
        $conn->query("UPDATE quiz_questions SET topic = '$escTopic' WHERE id = " . intval($r['id']));
        $qqCount++;
    }
}
echo "Updated $qqCount quiz_questions from 'General' to specific class topics.\n";

echo "=== MIGRATION COMPLETE ===\n";
