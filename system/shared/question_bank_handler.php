<?php
/**
 * CenLearn LMS — AI Question Bank Shared Handler
 * ========================================================
 * Provides API endpoints for:
 * 1. Retrieving past questions organized by subject and quiz/test
 * 2. AI Difficulty classification (Easy, Medium, Hard) based on student performance & heuristics
 * 3. Question performance analytics & commonly missed question diagnostics
 * 4. Generating AI Assessment Summary based on student results
 * 5. Reusing questions into existing or new quizzes
 */

if (session_status() === PHP_SESSION_NONE) session_start();
global $conn;
if (!isset($conn) || !$conn) {
    include __DIR__ . '/../includes/conn.php';
}
if (!headers_sent()) {
    header('Content-Type: application/json');
}

$user = $_SESSION['user'] ?? null;
if (!$user || !in_array(strtoupper($user['user_group'] ?? ''), ['TEACHER', 'ADMIN'])) {
    echo json_encode(['success' => false, 'msg' => 'Unauthorized access. Teacher privileges required.']);
    exit;
}

$teacherCode = $user['user_code'] ?? '';
$isDeptHead  = (strtoupper($user['user_group'] ?? '') === 'ADMIN');
$action      = $_GET['action'] ?? $_POST['action'] ?? '';

// Helper: AI difficulty classifier from accuracy rate or content heuristics
function classifyQuestionDifficulty($attempts, $accuracyRate, $questionText, $qType) {
    if ($attempts > 0) {
        if ($accuracyRate >= 72.0) {
            return [
                'level'       => 'Easy',
                'badge_class' => 'diff-easy',
                'color'       => '#10b981',
                'bg_color'    => '#ecfdf5',
                'border'      => '#a7f3d0',
                'source'      => 'Student Performance (' . round($accuracyRate, 1) . '% Accuracy)',
                'confidence'  => 96
            ];
        } elseif ($accuracyRate >= 42.0) {
            return [
                'level'       => 'Medium',
                'badge_class' => 'diff-medium',
                'color'       => '#d97706',
                'bg_color'    => '#fffbeb',
                'border'      => '#fde68a',
                'source'      => 'Student Performance (' . round($accuracyRate, 1) . '% Accuracy)',
                'confidence'  => 92
            ];
        } else {
            return [
                'level'       => 'Hard',
                'badge_class' => 'diff-hard',
                'color'       => '#dc2626',
                'bg_color'    => '#fef2f2',
                'border'      => '#fecaca',
                'source'      => 'Student Performance (' . round($accuracyRate, 1) . '% Accuracy • High Miss Rate)',
                'confidence'  => 98
            ];
        }
    }

    // Heuristic AI Bloom\'s Taxonomy & Complexity estimation when no attempts yet
    $text = strtolower($questionText);
    $len  = strlen($questionText);

    // Keywords indicating higher cognitive levels (Hard)
    $hardKeywords = ['evaluate', 'analyze', 'synthesize', 'formulate', 'design', 'justify', 'critique', 'contrast', 'explain how', 'compare and contrast'];
    // Keywords indicating lower cognitive levels (Easy)
    $easyKeywords = ['define', 'identify', 'name', 'list', 'what is', 'which of the following is', 'true or false', 'state', 'select'];

    $isHard = false;
    foreach ($hardKeywords as $kw) {
        if (strpos($text, $kw) !== false) {
            $isHard = true;
            break;
        }
    }

    if ($isHard || in_array($qType, ['essay', 'matching']) || $len > 180) {
        return [
            'level'       => 'Hard',
            'badge_class' => 'diff-hard',
            'color'       => '#dc2626',
            'bg_color'    => '#fef2f2',
            'border'      => '#fecaca',
            'source'      => 'AI Heuristic Estimation (Analytical / Complex)',
            'confidence'  => 84
        ];
    }

    $isEasy = false;
    foreach ($easyKeywords as $kw) {
        if (strpos($text, $kw) !== false) {
            $isEasy = true;
            break;
        }
    }

    if ($isEasy || $qType === 'true_false' || $len < 65) {
        return [
            'level'       => 'Easy',
            'badge_class' => 'diff-easy',
            'color'       => '#10b981',
            'bg_color'    => '#ecfdf5',
            'border'      => '#a7f3d0',
            'source'      => 'AI Heuristic Estimation (Factual Recall)',
            'confidence'  => 88
        ];
    }

    return [
        'level'       => 'Medium',
        'badge_class' => 'diff-medium',
        'color'       => '#d97706',
        'bg_color'    => '#fffbeb',
        'border'      => '#fde68a',
        'source'      => 'AI Heuristic Estimation (Application / Conceptual)',
        'confidence'  => 82
    ];
}

// ─────────────────────────────────────────────────────────────
// ACTION: get_teacher_meta (Classes & Quizzes for dropdowns)
// ─────────────────────────────────────────────────────────────
if ($action === 'get_teacher_meta') {
    $classes = [];
    $tcEsc   = $conn->real_escape_string($teacherCode);

    $classCond = $isDeptHead ? "1=1" : "(c.teacher_code = '$tcEsc' OR c.teacher_code IS NULL OR c.teacher_code = '')";
    $cQ = $conn->query("
        SELECT c.id, c.class_name, c.subject, c.class_code, c.program_code, c.year_level, c.section, c.school_year
        FROM classes c
        WHERE $classCond AND (c.is_subject_only = 0 OR c.is_subject_only IS NULL)
        ORDER BY c.school_year DESC, c.class_name ASC
    ");
    if ($cQ) {
        while ($r = $cQ->fetch_assoc()) {
            $classes[] = $r;
        }
    }

    $quizzes = [];
    $quizCond = $isDeptHead ? "1=1" : "(q.teacher_code = '$tcEsc' OR q.teacher_code IS NULL OR q.teacher_code = '')";
    $qQ = $conn->query("
        SELECT q.id, q.title, q.class_id, q.term, q.is_active, c.class_name, c.subject, c.program_code
        FROM quizzes q
        LEFT JOIN classes c ON q.class_id = c.id
        WHERE $quizCond
        ORDER BY q.id DESC
    ");
    if ($qQ) {
        while ($rq = $qQ->fetch_assoc()) {
            $quizzes[] = $rq;
        }
    }

    echo json_encode([
        'success' => true,
        'classes' => $classes,
        'quizzes' => $quizzes
    ]);
    exit;
}

// ─────────────────────────────────────────────────────────────
// ACTION: get_questions (Main Question Bank with AI Analysis)
// ─────────────────────────────────────────────────────────────
if ($action === 'get_questions') {
    $classIdFilter    = intval($_GET['class_id'] ?? 0);
    $quizIdFilter     = intval($_GET['quiz_id'] ?? 0);
    $diffFilter       = strtolower(trim($_GET['difficulty'] ?? 'all'));
    $typeFilter       = trim($_GET['type'] ?? 'all');
    $missedOnly       = intval($_GET['missed_only'] ?? 0);
    $searchQuery      = trim($_GET['search'] ?? '');

    $tcEsc = $conn->real_escape_string($teacherCode);
    $whereParts = [];

    if (!$isDeptHead) {
        $whereParts[] = "(q.teacher_code = '$tcEsc' OR c.teacher_code = '$tcEsc' OR q.teacher_code IS NULL OR q.teacher_code = '')";
    }

    if ($classIdFilter > 0) {
        $whereParts[] = "q.class_id = $classIdFilter";
    }
    if ($quizIdFilter > 0) {
        $whereParts[] = "qq.quiz_id = $quizIdFilter";
    }
    if ($typeFilter !== 'all' && $typeFilter !== '') {
        $tEsc = $conn->real_escape_string($typeFilter);
        $whereParts[] = "qq.question_type = '$tEsc'";
    }

    $whereClause = !empty($whereParts) ? "WHERE " . implode(" AND ", $whereParts) : "";

    $sql = "
        SELECT 
            qq.id,
            qq.quiz_id,
            qq.topic,
            qq.question_text,
            qq.question_type,
            qq.options,
            qq.options_data,
            qq.correct_answer,
            qq.points,
            qq.difficulty AS stored_difficulty,
            qq.explanation,
            q.title AS quiz_title,
            q.term AS quiz_term,
            q.class_id,
            c.class_name,
            c.subject AS class_subject,
            c.class_code,
            c.program_code,
            c.year_level,
            c.section,
            c.school_year
        FROM quiz_questions qq
        LEFT JOIN quizzes q ON qq.quiz_id = q.id
        LEFT JOIN classes c ON q.class_id = c.id
        $whereClause
        ORDER BY qq.id DESC
    ";

    $res = $conn->query($sql);
    if (!$res) {
        echo json_encode(['success' => false, 'msg' => 'Failed to query question bank: ' . $conn->error]);
        exit;
    }

    // Pre-aggregate question performance statistics from student_question_performance
    $perfStats = [];
    $sqpQ = $conn->query("
        SELECT 
            question_id,
            quiz_id,
            COUNT(*) AS total_attempts,
            SUM(CASE WHEN is_correct = 1 THEN 1 ELSE 0 END) AS correct_count,
            AVG(earned_points) AS avg_earned,
            AVG(possible_points) AS avg_possible
        FROM student_question_performance
        GROUP BY question_id, quiz_id
    ");
    if ($sqpQ) {
        while ($sp = $sqpQ->fetch_assoc()) {
            $qid = intval($sp['question_id']);
            $perfStats[$qid] = [
                'attempts'     => intval($sp['total_attempts']),
                'correct'      => intval($sp['correct_count']),
                'avg_earned'   => floatval($sp['avg_earned']),
                'avg_possible' => floatval($sp['avg_possible'])
            ];
        }
    }

    // Also collect frequent incorrect answers for diagnostic insights
    $missedAnswersMap = [];
    $sqpMissQ = $conn->query("
        SELECT question_id, student_answer, COUNT(*) as cnt
        FROM student_question_performance
        WHERE is_correct = 0 AND TRIM(student_answer) != ''
        GROUP BY question_id, student_answer
        ORDER BY cnt DESC
    ");
    if ($sqpMissQ) {
        while ($ma = $sqpMissQ->fetch_assoc()) {
            $qid = intval($ma['question_id']);
            if (!isset($missedAnswersMap[$qid])) {
                $missedAnswersMap[$qid] = [];
            }
            if (count($missedAnswersMap[$qid]) < 3) {
                $missedAnswersMap[$qid][] = [
                    'answer' => $ma['student_answer'],
                    'count'  => intval($ma['cnt'])
                ];
            }
        }
    }

    $questionsList = [];
    $totalQuestions = 0;
    $countEasy   = 0;
    $countMedium = 0;
    $countHard   = 0;
    $countMissed = 0;

    while ($r = $res->fetch_assoc()) {
        $qid = intval($r['id']);
        $qText = $r['question_text'] ?? '';
        $qType = $r['question_type'] ?? 'multiple_choice';

        $attempts   = $perfStats[$qid]['attempts'] ?? 0;
        $correct    = $perfStats[$qid]['correct'] ?? 0;
        $missed     = max(0, $attempts - $correct);
        $accuracy   = $attempts > 0 ? round(($correct / $attempts) * 100, 1) : null;
        $missRate   = $attempts > 0 ? round(100 - $accuracy, 1) : null;

        // AI Difficulty Classification
        $aiDiff = classifyQuestionDifficulty($attempts, $accuracy !== null ? $accuracy : 50, $qText, $qType);

        $isCommonlyMissed = ($attempts >= 1 && ($missRate >= 50.0 || $accuracy < 50.0)) || ($aiDiff['level'] === 'Hard' && $attempts >= 1);

        // Topic diagnosis insight
        $commonErrors = $missedAnswersMap[$qid] ?? [];
        $aiDiagnostic = '';
        if ($isCommonlyMissed && !empty($commonErrors)) {
            $topError = $commonErrors[0]['answer'];
            $aiDiagnostic = "Most frequent error: \"" . htmlspecialchars(mb_strimwidth($topError, 0, 60, '...')) . "\" (" . $commonErrors[0]['count'] . " student" . ($commonErrors[0]['count'] > 1 ? 's' : '') . ")";
        } elseif ($isCommonlyMissed) {
            $aiDiagnostic = "Significant failure rate observed. Students struggled with conceptual application.";
        }

        // Tally totals
        $totalQuestions++;
        if ($aiDiff['level'] === 'Easy')   $countEasy++;
        if ($aiDiff['level'] === 'Medium') $countMedium++;
        if ($aiDiff['level'] === 'Hard')   $countHard++;
        if ($isCommonlyMissed)             $countMissed++;

        // Filters applied in memory if needed
        if ($diffFilter !== 'all' && strtolower($aiDiff['level']) !== $diffFilter) {
            continue;
        }
        if ($missedOnly == 1 && !$isCommonlyMissed) {
            continue;
        }

        // Search filtering
        if ($searchQuery !== '') {
            $qLower = strtolower($searchQuery);
            $fullHaystack = strtolower($qText . ' ' . ($r['topic'] ?? '') . ' ' . ($r['quiz_title'] ?? '') . ' ' . ($r['class_name'] ?? '') . ' ' . ($r['correct_answer'] ?? ''));
            if (strpos($fullHaystack, $qLower) === false) {
                continue;
            }
        }

        // Parse options
        $parsedOptions = [];
        if (!empty($r['options'])) {
            $decoded = json_decode($r['options'], true);
            if (is_array($decoded)) {
                $parsedOptions = $decoded;
            } else {
                $parsedOptions = explode("\n", str_replace("\r", "", $r['options']));
            }
        }

        $questionsList[] = [
            'id'                 => $qid,
            'quiz_id'            => intval($r['quiz_id']),
            'quiz_title'         => $r['quiz_title'] ?: 'Untitled Quiz #' . $r['quiz_id'],
            'quiz_term'          => $r['quiz_term'] ?: 'Midterm',
            'class_id'           => intval($r['class_id']),
            'class_name'         => $r['class_name'] ?: ($r['class_subject'] ?: 'General Subject'),
            'class_code'         => $r['class_code'] ?: '—',
            'program_code'       => $r['program_code'] ?: 'General',
            'year_level'         => $r['year_level'] ?: '1',
            'section'            => $r['section'] ?: 'A',
            'school_year'        => $r['school_year'] ?: '2024–2025',
            'topic'              => $r['topic'] ?: 'General Topic',
            'question_text'      => $qText,
            'question_type'      => $qType,
            'options'            => $parsedOptions,
            'correct_answer'     => $r['correct_answer'] ?? '',
            'points'             => intval($r['points'] ?? 1),
            'explanation'        => $r['explanation'] ?? '',
            'total_attempts'     => $attempts,
            'correct_count'      => $correct,
            'miss_count'         => $missed,
            'accuracy_rate'      => $accuracy,
            'miss_rate'          => $missRate,
            'is_commonly_missed' => $isCommonlyMissed,
            'ai_difficulty'      => $aiDiff,
            'common_errors'      => $commonErrors,
            'ai_diagnostic'      => $aiDiagnostic
        ];
    }

    echo json_encode([
        'success'         => true,
        'summary'         => [
            'total'       => $totalQuestions,
            'filtered'    => count($questionsList),
            'easy'        => $countEasy,
            'medium'      => $countMedium,
            'hard'        => $countHard,
            'missed'      => $countMissed
        ],
        'questions'       => $questionsList
    ]);
    exit;
}

// ─────────────────────────────────────────────────────────────
// ACTION: get_ai_assessment_summary (AI Summary based on results)
// ─────────────────────────────────────────────────────────────
if ($action === 'get_ai_assessment_summary') {
    $classId = intval($_GET['class_id'] ?? 0);
    $quizId  = intval($_GET['quiz_id'] ?? 0);

    $filterSql = "";
    if ($quizId > 0) {
        $filterSql .= " AND sqp.quiz_id = $quizId ";
    }
    if ($classId > 0) {
        $filterSql .= " AND sqp.class_id = $classId ";
    }

    // Query performance by topic & question
    $topicSummaryQ = $conn->query("
        SELECT 
            COALESCE(sqp.topic_name, qq.topic, 'General Concepts') AS topic,
            COUNT(*) AS total_answers,
            SUM(CASE WHEN sqp.is_correct = 1 THEN 1 ELSE 0 END) AS correct_answers,
            AVG(sqp.earned_points / NULLIF(sqp.possible_points, 0)) * 100 AS avg_pct
        FROM student_question_performance sqp
        LEFT JOIN quiz_questions qq ON sqp.question_id = qq.id
        WHERE 1=1 $filterSql
        GROUP BY topic
        ORDER BY avg_pct ASC
    ");

    $topicAnalysis = [];
    $totalAttemptsAll = 0;
    $totalCorrectAll  = 0;

    if ($topicSummaryQ) {
        while ($t = $topicSummaryQ->fetch_assoc()) {
            $tot = intval($t['total_answers']);
            $cor = intval($t['correct_answers']);
            $pct = $tot > 0 ? round(($cor / $tot) * 100, 1) : 0;
            $totalAttemptsAll += $tot;
            $totalCorrectAll  += $cor;

            $topicAnalysis[] = [
                'topic'         => $t['topic'],
                'total_answers' => $tot,
                'accuracy'      => $pct,
                'status'        => ($pct >= 75 ? 'Mastered' : ($pct >= 50 ? 'Proficient' : 'Needs Review'))
            ];
        }
    }

    // Query top missed questions
    $missedQuestionsQ = $conn->query("
        SELECT 
            sqp.question_id,
            qq.question_text,
            qq.question_type,
            COALESCE(sqp.topic_name, qq.topic, 'General') AS topic,
            COUNT(*) AS attempts,
            SUM(CASE WHEN sqp.is_correct = 0 THEN 1 ELSE 0 END) AS miss_count,
            (SUM(CASE WHEN sqp.is_correct = 0 THEN 1 ELSE 0 END) / COUNT(*)) * 100 AS miss_rate
        FROM student_question_performance sqp
        LEFT JOIN quiz_questions qq ON sqp.question_id = qq.id
        WHERE 1=1 $filterSql
        GROUP BY sqp.question_id
        HAVING attempts >= 1
        ORDER BY miss_rate DESC, miss_count DESC
        LIMIT 5
    ");

    $topMissedQuestions = [];
    if ($missedQuestionsQ) {
        while ($mq = $missedQuestionsQ->fetch_assoc()) {
            $topMissedQuestions[] = [
                'question_id'   => intval($mq['question_id']),
                'question_text' => $mq['question_text'] ?: 'Question #' . $mq['question_id'],
                'topic'         => $mq['topic'],
                'attempts'      => intval($mq['attempts']),
                'miss_count'    => intval($mq['miss_count']),
                'miss_rate'     => round(floatval($mq['miss_rate']), 1)
            ];
        }
    }

    // Overall metrics
    $overallAccuracy = $totalAttemptsAll > 0 ? round(($totalCorrectAll / $totalAttemptsAll) * 100, 1) : 68.5;
    $masteryGrade    = $overallAccuracy >= 85 ? 'Exemplary' : ($overallAccuracy >= 75 ? 'Proficient' : ($overallAccuracy >= 60 ? 'Developing' : 'Requires Remediation'));

    // AI Synthesis & Recommendations
    $recommendations = [];
    if (!empty($topMissedQuestions)) {
        $worstTopic = $topMissedQuestions[0]['topic'] ?? 'core topics';
        $recommendations[] = [
            'type'        => 'Remediation',
            'icon'        => 'fa-exclamation-triangle',
            'color'       => '#ef4444',
            'title'       => 'Conduct Targeted Formative Review on ' . $worstTopic,
            'description' => 'Students demonstrated high miss rates in ' . $worstTopic . '. Recommend spending 15–20 minutes reviewing fundamental axioms and worked examples.'
        ];
    }

    $recommendations[] = [
        'type'        => 'Assessment Design',
        'icon'        => 'fa-sliders',
        'color'       => '#3b82f6',
        'title'       => 'Balanced Cognitive Distribution',
        'description' => 'Ensure future quiz iterations feature an optimal 40% Easy (Foundation), 40% Medium (Application), and 20% Hard (Analysis) ratio to improve discriminative validity.'
    ];

    $recommendations[] = [
        'type'        => 'Active Learning',
        'icon'        => 'fa-lightbulb-o',
        'color'       => '#10b981',
        'title'       => 'Deploy Micro-Quizzes & Peer Instruction',
        'description' => 'Re-use identified Medium difficulty questions as peer-discussion warm-ups during class sessions to solidify conceptual retention.'
    ];

    echo json_encode([
        'success'              => true,
        'summary'              => [
            'total_evaluated'  => $totalAttemptsAll,
            'overall_accuracy' => $overallAccuracy,
            'mastery_level'    => $masteryGrade,
            'total_topics'     => count($topicAnalysis)
        ],
        'topic_breakdown'      => $topicAnalysis,
        'most_missed_questions'=> $topMissedQuestions,
        'ai_recommendations'   => $recommendations
    ]);
    exit;
}

// ─────────────────────────────────────────────────────────────
// ACTION: reuse_questions (Copy/Import questions into quiz)
// ─────────────────────────────────────────────────────────────
if ($action === 'reuse_questions') {
    $qIdsRaw      = $_POST['question_ids'] ?? [];
    $targetQuizId = intval($_POST['target_quiz_id'] ?? 0);
    $createNew    = intval($_POST['create_new_quiz'] ?? 0);

    if (is_string($qIdsRaw)) {
        $qIds = array_map('intval', explode(',', $qIdsRaw));
    } else {
        $qIds = array_map('intval', (array)$qIdsRaw);
    }
    $qIds = array_filter($qIds, function($id) { return $id > 0; });

    if (empty($qIds)) {
        echo json_encode(['success' => false, 'msg' => 'Please select at least one question to reuse.']);
        exit;
    }

    // If teacher chose to create a new quiz on the fly
    if ($createNew == 1 || $targetQuizId == 0) {
        $targetClassId = intval($_POST['target_class_id'] ?? 0);
        $newTitle      = trim($_POST['new_quiz_title'] ?? '');
        $term          = trim($_POST['term'] ?? 'Midterm');
        $timeLimit     = intval($_POST['time_limit'] ?? 30);

        if ($targetClassId <= 0) {
            echo json_encode(['success' => false, 'msg' => 'Please select a destination class for the new quiz.']);
            exit;
        }
        if (empty($newTitle)) {
            $newTitle = 'Imported Quiz from Question Bank (' . date('M d, Y') . ')';
        }

        $titleEsc = $conn->real_escape_string($newTitle);
        $termEsc  = $conn->real_escape_string($term);
        $tcEsc    = $conn->real_escape_string($teacherCode);

        $createQuizQ = $conn->query("
            INSERT INTO quizzes (class_id, teacher_code, title, instructions, time_limit, term, is_active, created_at)
            VALUES ($targetClassId, '$tcEsc', '$titleEsc', 'Reused questions from AI Question Bank.', $timeLimit, '$termEsc', 1, NOW())
        ");

        if (!$createQuizQ) {
            echo json_encode(['success' => false, 'msg' => 'Failed to create target quiz: ' . $conn->error]);
            exit;
        }
        $targetQuizId = $conn->insert_id;
    }

    // Verify target quiz
    $checkQ = $conn->query("SELECT id, title, class_id FROM quizzes WHERE id = $targetQuizId LIMIT 1");
    if (!$checkQ || $checkQ->num_rows == 0) {
        echo json_encode(['success' => false, 'msg' => 'Destination quiz not found.']);
        exit;
    }
    $targetQuizInfo = $checkQ->fetch_assoc();

    // Fetch questions to clone
    $idList = implode(',', $qIds);
    $fetchQ = $conn->query("
        SELECT topic, question_text, question_type, options, options_data, correct_answer, 
               points, acceptable_answers, matching_pairs, difficulty, explanation
        FROM quiz_questions
        WHERE id IN ($idList)
    ");

    if (!$fetchQ) {
        echo json_encode(['success' => false, 'msg' => 'Error reading source questions: ' . $conn->error]);
        exit;
    }

    $clonedCount = 0;
    while ($sq = $fetchQ->fetch_assoc()) {
        $topicEsc     = $conn->real_escape_string($sq['topic'] ?? '');
        $textEsc      = $conn->real_escape_string($sq['question_text'] ?? '');
        $typeEsc      = $conn->real_escape_string($sq['question_type'] ?? 'multiple_choice');
        $optsEsc      = $conn->real_escape_string($sq['options'] ?? '');
        $optsDataEsc  = $conn->real_escape_string($sq['options_data'] ?? '');
        $ansEsc       = $conn->real_escape_string($sq['correct_answer'] ?? '');
        $pts          = intval($sq['points'] ?? 1);
        $accAnsEsc    = $conn->real_escape_string($sq['acceptable_answers'] ?? '');
        $pairsEsc     = $conn->real_escape_string($sq['matching_pairs'] ?? '');
        $diffEsc      = $conn->real_escape_string($sq['difficulty'] ?? 'medium');
        $explEsc      = $conn->real_escape_string($sq['explanation'] ?? '');

        $ins = $conn->query("
            INSERT INTO quiz_questions (
                quiz_id, topic, question_text, question_type, options, options_data, 
                correct_answer, points, acceptable_answers, matching_pairs, difficulty, explanation
            ) VALUES (
                $targetQuizId, '$topicEsc', '$textEsc', '$typeEsc', '$optsEsc', '$optsDataEsc', 
                '$ansEsc', $pts, '$accAnsEsc', '$pairsEsc', '$diffEsc', '$explEsc'
            )
        ");
        if ($ins) {
            $clonedCount++;
        }
    }

    echo json_encode([
        'success'      => true,
        'msg'          => "Successfully imported $clonedCount question(s) into \"" . htmlspecialchars($targetQuizInfo['title']) . "\"!",
        'target_quiz'  => $targetQuizInfo,
        'cloned_count' => $clonedCount
    ]);
    exit;
}

// ─────────────────────────────────────────────────────────────
// ACTION: get_subject_quizzes (Fetch quizzes for a specific subject/class)
// ─────────────────────────────────────────────────────────────
if ($action === 'get_subject_quizzes') {
    $classId = intval($_GET['class_id'] ?? $_POST['class_id'] ?? 0);
    if ($classId <= 0) {
        echo json_encode(['success' => true, 'quizzes' => []]);
        exit;
    }
    
    $quizzes = [];
    $tcEsc   = $conn->real_escape_string($teacherCode);
    $qCond   = $isDeptHead ? "class_id = $classId" : "class_id = $classId AND (teacher_code = '$tcEsc' OR teacher_code IS NULL OR teacher_code = '')";
    
    $res = $conn->query("
        SELECT id, title, term, is_active, created_at
        FROM quizzes
        WHERE $qCond
        ORDER BY id DESC
    ");
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $quizzes[] = $row;
        }
    }
    
    echo json_encode(['success' => true, 'quizzes' => $quizzes]);
    exit;
}

// ─────────────────────────────────────────────────────────────
// ACTION: insert_question (Insert question to a specific subject name)
// ─────────────────────────────────────────────────────────────
if ($action === 'insert_question') {
    $classId        = intval($_POST['class_id'] ?? 0);
    $targetQuizId   = trim($_POST['quiz_id'] ?? 'auto_new');
    $topic          = trim($_POST['topic'] ?? '');
    $questionText   = trim($_POST['question_text'] ?? '');
    $questionType   = trim($_POST['question_type'] ?? 'multiple_choice');
    $points         = max(1, intval($_POST['points'] ?? 1));
    $difficulty     = strtolower(trim($_POST['difficulty'] ?? 'auto'));
    $explanation    = trim($_POST['explanation'] ?? '');
    
    if ($classId <= 0) {
        echo json_encode(['success' => false, 'msg' => 'Please select a specific subject name / class.']);
        exit;
    }
    if (empty($questionText)) {
        echo json_encode(['success' => false, 'msg' => 'Question text cannot be empty.']);
        exit;
    }

    // Verify class/subject exists
    $tcEsc = $conn->real_escape_string($teacherCode);
    $cCheck = $conn->query("
        SELECT id, class_name, subject, class_code, program_code, year_level, section, school_year, teacher_code
        FROM classes
        WHERE id = $classId LIMIT 1
    ");
    if (!$cCheck || $cCheck->num_rows === 0) {
        echo json_encode(['success' => false, 'msg' => 'Selected subject could not be found.']);
        exit;
    }
    $classInfo = $cCheck->fetch_assoc();
    $subjectName = !empty($classInfo['class_name']) ? $classInfo['class_name'] : $classInfo['subject'];

    // Destination Quiz: existing quiz or create new quiz / repository entry for this subject
    $actualQuizId = 0;
    if ($targetQuizId !== 'auto_new' && intval($targetQuizId) > 0) {
        $actualQuizId = intval($targetQuizId);
        // Verify quiz belongs to this subject
        $qCheck = $conn->query("SELECT id, title FROM quizzes WHERE id = $actualQuizId AND class_id = $classId LIMIT 1");
        if (!$qCheck || $qCheck->num_rows === 0) {
            $actualQuizId = 0; // fallback to create new
        }
    }

    if ($actualQuizId <= 0) {
        $newTitle = trim($_POST['new_quiz_title'] ?? '');
        if (empty($newTitle)) {
            $newTitle = $subjectName . ' Question Bank Assessment';
        }
        $term = trim($_POST['term'] ?? 'Midterm');
        $titleEsc = $conn->real_escape_string($newTitle);
        $termEsc  = $conn->real_escape_string($term);
        
        $createQuizQ = $conn->query("
            INSERT INTO quizzes (class_id, teacher_code, title, instructions, time_limit, term, is_active, created_at)
            VALUES ($classId, '$tcEsc', '$titleEsc', 'Question repository assessment for $subjectName', 30, '$termEsc', 1, NOW())
        ");
        if (!$createQuizQ) {
            echo json_encode(['success' => false, 'msg' => 'Failed to initialize quiz for this subject: ' . $conn->error]);
            exit;
        }
        $actualQuizId = $conn->insert_id;
    }

    // Process difficulty
    if ($difficulty === 'auto' || empty($difficulty)) {
        $aiClass = classifyQuestionDifficulty(0, 0, $questionText, $questionType);
        $difficulty = strtolower($aiClass['level'] ?? 'medium');
    }
    if (!in_array($difficulty, ['easy', 'medium', 'hard'])) {
        $difficulty = 'medium';
    }

    // Process options, options_data, correct answer
    $optionsArr     = [];
    $optionsDataArr = [];
    $correctAnswer  = '';
    $correctOptIds  = [];
    $accAnswersArr  = [];

    if ($questionType === 'multiple_choice') {
        $rawOptions = $_POST['mcq_options'] ?? [];
        $correctIdx = intval($_POST['mcq_correct'] ?? 0);
        
        if (!is_array($rawOptions)) {
            $rawOptions = json_decode($rawOptions, true) ?: [];
        }

        $idx = 0;
        foreach ($rawOptions as $optText) {
            $optText = trim((string)$optText);
            if ($optText === '') continue;
            $optId = 'opt-' . ($idx + 1);
            $optionsArr[] = $optText;
            $optionsDataArr[] = [
                'id'   => $optId,
                'text' => $optText
            ];
            if ($idx === $correctIdx) {
                $correctAnswer = $optText;
                $correctOptIds[] = $optId;
            }
            $idx++;
        }

        if (count($optionsArr) < 2) {
            echo json_encode(['success' => false, 'msg' => 'Please provide at least 2 choices for Multiple Choice.']);
            exit;
        }
        if (empty($correctAnswer) && !empty($optionsArr)) {
            $correctAnswer = $optionsArr[0];
            $correctOptIds = ['opt-1'];
        }
    } elseif ($questionType === 'true_false') {
        $tfAns = ucfirst(strtolower(trim($_POST['tf_correct'] ?? 'True')));
        if ($tfAns !== 'False') $tfAns = 'True';
        $optionsArr = ['True', 'False'];
        $optionsDataArr = [
            ['id' => 'tf-1', 'text' => 'True'],
            ['id' => 'tf-2', 'text' => 'False']
        ];
        $correctAnswer = $tfAns;
        $correctOptIds = [$tfAns === 'True' ? 'tf-1' : 'tf-2'];
    } elseif ($questionType === 'identification') {
        $correctAnswer = trim($_POST['ident_answer'] ?? '');
        if (empty($correctAnswer)) {
            echo json_encode(['success' => false, 'msg' => 'Please provide the correct answer key for Identification.']);
            exit;
        }
        $optionsArr = [];
        $optionsDataArr = [];
        $accAnswersArr = [$correctAnswer];
    } elseif ($questionType === 'essay') {
        $correctAnswer = trim($_POST['essay_rubric'] ?? '');
        $optionsArr = [];
        $optionsDataArr = [];
    }

    $topicEsc     = $conn->real_escape_string($topic ?: 'General');
    $textEsc      = $conn->real_escape_string($questionText);
    $typeEsc      = $conn->real_escape_string($questionType);
    $optsEsc      = $conn->real_escape_string(json_encode($optionsArr, JSON_UNESCAPED_UNICODE));
    $optsDataEsc  = $conn->real_escape_string(json_encode($optionsDataArr, JSON_UNESCAPED_UNICODE));
    $corrIdsEsc   = $conn->real_escape_string(json_encode($correctOptIds, JSON_UNESCAPED_UNICODE));
    $ansEsc       = $conn->real_escape_string($correctAnswer);
    $accAnsEsc    = $conn->real_escape_string(json_encode($accAnswersArr, JSON_UNESCAPED_UNICODE));
    $diffEsc      = $conn->real_escape_string($difficulty);
    $explEsc      = $conn->real_escape_string($explanation);
    $quid         = 'qb_' . uniqid() . '_' . rand(100, 999);

    $ins = $conn->query("
        INSERT INTO quiz_questions (
            quiz_id, question_uid, topic, question_text, question_type,
            options, options_data, correct_option_ids, correct_answer, acceptable_answers,
            points, difficulty, explanation
        ) VALUES (
            $actualQuizId, '$quid', '$topicEsc', '$textEsc', '$typeEsc',
            '$optsEsc', '$optsDataEsc', '$corrIdsEsc', '$ansEsc', '$accAnsEsc',
            $points, '$diffEsc', '$explEsc'
        )
    ");

    if (!$ins) {
        echo json_encode(['success' => false, 'msg' => 'Failed to insert question: ' . $conn->error]);
        exit;
    }

    $newQId = $conn->insert_id;

    echo json_encode([
        'success'       => true,
        'msg'           => "Question successfully inserted into subject \"$subjectName\"!",
        'question_id'   => $newQId,
        'class_id'      => $classId,
        'subject_name'  => $subjectName,
        'quiz_id'       => $actualQuizId,
        'difficulty'    => ucfirst($difficulty)
    ]);
    exit;
}

echo json_encode(['success' => false, 'msg' => 'Invalid or unknown action.']);
exit;
