<?php
require 'system/includes/conn.php';

function test_match($conn, $cid, $uc, $topic) {
    echo "Testing for Class $cid, Student $uc, Topic '$topic':\n";

    // 1. Module match
    $topicEsc = $conn->real_escape_string($topic);
    $mQ = $conn->query("SELECT id, title, topic, filename, description FROM class_modules WHERE class_id = $cid");
    $mods = [];
    if ($mQ) while ($r = $mQ->fetch_assoc()) $mods[] = $r;

    $bestMod = null;
    $bestModScore = -1;
    $fClean = strtolower(preg_replace('/[^a-zA-Z0-9\s]/', ' ', $topic));
    $fWords = array_diff(explode(' ', $fClean), ['', 'the', 'and', 'for', 'with', 'from', 'week']);

    foreach ($mods as $m) {
        $score = 0;
        if (!empty($m['topic']) && strcasecmp($m['topic'], $topic) === 0) $score += 100;
        $mClean = strtolower(preg_replace('/[^a-zA-Z0-9\s]/', ' ', $m['title'] . ' ' . ($m['topic'] ?? '') . ' ' . $m['filename']));
        $mWords = array_diff(explode(' ', $mClean), ['', 'the', 'and', 'for', 'with', 'from', 'week']);
        $overlap = count(array_intersect($fWords, $mWords));
        $score += ($overlap * 15);
        if (stripos($mClean, $fClean) !== false || stripos($fClean, $mClean) !== false) $score += 40;
        if ($score > $bestModScore) {
            $bestModScore = $score;
            $bestMod = $m;
        }
    }
    if (!$bestMod && !empty($mods)) $bestMod = $mods[0];

    echo "Matched Module: " . ($bestMod ? "ID {$bestMod['id']} - '{$bestMod['title']}' (Score: $bestModScore)" : "None") . "\n";

    // 2. Quiz match
    $bestQuiz = null;
    $quizAttempt = null;

    // Check attempts
    $qaQ = $conn->query("
        SELECT q.id, q.title, qa.score, qa.total_points, qa.percentage, qa.submitted_at
        FROM quizzes q
        JOIN quiz_questions qq ON q.id = qq.quiz_id
        JOIN quiz_attempts qa ON qa.quiz_id = q.id
        WHERE q.class_id = $cid AND qa.student_code = '$uc'
          AND (LOWER(TRIM(qq.topic)) = LOWER(TRIM('$topicEsc')) OR q.title LIKE '%$topicEsc%')
        ORDER BY qa.submitted_at DESC LIMIT 1
    ");
    if ($qaQ && $qaQ->num_rows > 0) {
        $quizAttempt = $qaQ->fetch_assoc();
        $bestQuiz = ['id' => $quizAttempt['id'], 'title' => $quizAttempt['title'], 'attempt' => $quizAttempt];
    }

    if (!$bestQuiz && $bestMod) {
        $mqQ = $conn->query("SELECT id, title FROM quizzes WHERE class_id = $cid AND module_id = {$bestMod['id']} AND is_active = 1 LIMIT 1");
        if ($mqQ && $mqQ->num_rows > 0) $bestQuiz = $mqQ->fetch_assoc();
    }

    if (!$bestQuiz) {
        $qqQ = $conn->query("
            SELECT q.id, q.title
            FROM quizzes q
            JOIN quiz_questions qq ON q.id = qq.quiz_id
            WHERE q.class_id = $cid AND LOWER(TRIM(qq.topic)) = LOWER(TRIM('$topicEsc')) AND q.is_active = 1
            LIMIT 1
        ");
        if ($qqQ && $qqQ->num_rows > 0) $bestQuiz = $qqQ->fetch_assoc();
    }

    if (!$bestQuiz) {
        $actQ = $conn->query("SELECT id, title FROM quizzes WHERE class_id = $cid AND is_active = 1 ORDER BY id DESC LIMIT 1");
        if ($actQ && $actQ->num_rows > 0) $bestQuiz = $actQ->fetch_assoc();
    }

    echo "Matched Quiz: " . ($bestQuiz ? "ID {$bestQuiz['id']} - '{$bestQuiz['title']}'" : "None") . "\n";
    if ($quizAttempt) {
        echo "Found Quiz Attempt: {$quizAttempt['score']}/{$quizAttempt['total_points']} ({$quizAttempt['percentage']}%)\n";
    }
}

test_match($conn, 36, '2023119490', 'Quantitative Methods');
test_match($conn, 10, '2023119490', 'Business Intelligence');
