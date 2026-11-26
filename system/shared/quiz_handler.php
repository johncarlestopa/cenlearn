<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (!ob_get_level()) ob_start();
include_once __DIR__ . '/../includes/conn.php';
include_once __DIR__ . '/analytics_engine.php';
include_once __DIR__ . '/material_analyzer.php';
header('Content-Type: application/json');

if (empty($_SESSION['user'])) {
    if (ob_get_length()) ob_clean();
    echo json_encode(['success' => false, 'msg' => 'Not logged in']);
    exit;
}
$user = $_SESSION['user'];
$uc   = $conn->real_escape_string($user['user_code']);
$role = strtoupper($user['user_group']);
$_isTeacherRole = in_array($role, ['TEACHER', 'ADMIN', 'SUPERADMIN', 'HEAD', 'DEPT_HEAD']);
$action = $_POST['action'] ?? $_GET['action'] ?? '';

function cenlearn_guard_practice_quiz($conn, $quizId, $userCode, $role, $requireSteps = false) {
    $quizId = intval($quizId);
    if ($quizId <= 0) return;
    $q = $conn->query("SELECT instructions FROM quizzes WHERE id = $quizId LIMIT 1");
    if (!$q || !($row = $q->fetch_assoc())) return;
    $ins = (string)($row['instructions'] ?? '');
    if (strpos($ins, 'cenlearn-study-plan ') !== 0) return;
    $owner = '';
    if (preg_match('/student=(\S+)/', $ins, $match)) $owner = $match[1];
    $isOwner = strcasecmp($owner, (string)$userCode) === 0 && strtoupper((string)$role) === 'STUDENT';
    if (!$isOwner) {
        echo json_encode(['success' => false, 'msg' => 'This practice quiz stays in the student study plan.']);
        exit;
    }
    if (!$requireSteps) return;
    $act = $conn->query("SELECT study_plan_id, day_number FROM study_plan_activities WHERE quiz_id = $quizId AND activity_type = 'REASSESSMENT' ORDER BY id DESC LIMIT 1");
    if ($act && ($step = $act->fetch_assoc())) {
        $planId = intval($step['study_plan_id']);
        $day = intval($step['day_number']);
        $pending = $conn->query("SELECT id FROM study_plan_activities WHERE study_plan_id = $planId AND day_number < $day AND completed = 0 LIMIT 1");
        if ($pending && $pending->num_rows > 0) {
            echo json_encode(['success' => false, 'msg' => 'Finish the earlier study plan steps before taking this practice quiz.']);
            exit;
        }
    }
}

function cenlearn_quiz_proctor_default_reason($type) {
    $type = strtolower(trim((string)$type));
    $map = [
        'tab_switch'      => 'Tab switch / left the quiz page',
        'blur'            => 'Window focus lost (Alt-Tab or app switch)',
        'alt_tab'         => 'Alt+Tab or Alt key blocked',
        'fullscreen_exit' => 'Exited mandatory fullscreen mode',
        'esc'             => 'Escape (ESC) key pressed',
        'screenshot'      => 'Screenshot / Print Screen attempt',
        'devtools'        => 'Developer tools shortcut blocked',
        'shortcut'        => 'Blocked browser shortcut (copy, print, reload, etc.)',
        'reload'          => 'Page reload attempt (F5)',
        'fullscreen'      => 'Fullscreen toggle (F11) blocked',
    ];
    return $map[$type] ?? ucwords(str_replace('_', ' ', $type ?: 'proctoring violation'));
}

function cenlearn_quiz_fetch_proctor_logs_map($conn, $quizIdsCsv, $studentCodeFilter = null) {
    $quizIdsCsv = preg_replace('/[^0-9,]/', '', (string)$quizIdsCsv);
    if ($quizIdsCsv === '' || $quizIdsCsv === '0') {
        return [];
    }
    $where = "quiz_id IN ($quizIdsCsv)";
    if ($studentCodeFilter !== null && $studentCodeFilter !== '') {
        $sc = $conn->real_escape_string($studentCodeFilter);
        $where .= " AND student_code='$sc'";
    }
    $map = [];
    $q = $conn->query("SELECT quiz_id, student_code, violation_type, reason, created_at
                       FROM quiz_proctor_logs
                       WHERE $where
                       ORDER BY created_at ASC, id ASC");
    if ($q) {
        while ($row = $q->fetch_assoc()) {
            $key = $row['student_code'];
            if (!isset($map[$key])) {
                $map[$key] = [];
            }
            $map[$key][] = [
                'violation_type' => $row['violation_type'],
                'reason'         => $row['reason'],
                'created_at'     => $row['created_at'],
            ];
        }
    }
    return $map;
}

// ── Helper: Call Python ML Microservice (Fast Circuit-Breaker Protected) ────
function callQuizMlApi($endpoint, $payload, $timeout = 2) {
    static $mlOffline = null;
    // Circuit breaker: If ML microservice was already detected offline/timed-out in this request, skip instantly (0ms)
    if ($mlOffline === true) {
        return null;
    }

    $baseMlUrl = rtrim(getenv('ML_API_URL') ?: 'http://127.0.0.1:5000', '/');
    $url = $baseMlUrl . $endpoint;
    $ch = curl_init($url);
    $jsonData = json_encode($payload);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonData);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type:application/json']);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT_MS, 400); // 400ms fast connect timeout (not 3000ms)
    curl_setopt($ch, CURLOPT_NOSIGNAL, 1);
    $result = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($result && $httpCode >= 200 && $httpCode < 300) {
        $decoded = json_decode($result, true);
        if (is_array($decoded)) {
            $mlOffline = false;
            return $decoded;
        }
    }

    // Trip circuit breaker for remaining questions in this request to guarantee sub-second completion
    $mlOffline = true;
    return null;
}

// ── Helper: AI-Powered Educational Feedback Assistant (10 Core Guidelines) ───

function cenlearn_select_motivational_quote($context_type, $topic = '') {
    $quotes = [
        'problem_solving' => "Mistakes are not failures; they are clues that show you what to learn next.",
        'writing'         => "Every strong writer begins by learning how to turn their ideas into clearer words.",
        'incomplete'      => "Understanding grows one step at a time—keep building on what you already know.",
        'misconception'   => "Mistakes are not failures; they are clues that show you what to learn next.",
        'incorrect'       => "Mistakes are not failures; they are clues that show you what to learn next.",
        'unrelated'       => "Every strong learner starts by taking time to understand the question deeply. You've got this!",
        'empty'           => "You don't have to be great to start, but you have to start to be great.",
        'no_module'       => "Curiosity is the engine of achievement—seeking out knowledge is where real mastery begins.",
        'foundational'    => "Every expert was once a beginner who refused to give up.",
        'mastery'         => "Success is the sum of small efforts repeated day in and day out. Keep up the excellent work!",
        'general'         => "Every step forward in your learning journey adds to your strength and understanding."
    ];
    return $quotes[$context_type] ?? $quotes['general'];
}

function cenlearn_analyze_writing_and_grammar($studentAnswer, $questionText = '') {
    $text = trim((string)$studentAnswer);
    if (strlen($text) < 10) {
        return [
            'has_grammar_issues' => false,
            'student_idea'       => 'No substantial written response provided.',
            'needs_improvement'  => 'Provide a complete written sentence to evaluate organization and clarity.',
            'how_to_improve'     => 'Start with a complete sentence expressing your main concept.',
            'quote'              => cenlearn_select_motivational_quote('writing')
        ];
    }

    $sentences = preg_split('/[.!?]+/u', $text, -1, PREG_SPLIT_NO_EMPTY);
    $issues = [];

    if (preg_match('/\b(i)\b/', $text)) {
        $issues[] = "Capitalize the pronoun 'I' when referring to yourself.";
    }
    if (!empty($sentences) && isset($sentences[0][0]) && ctype_lower($sentences[0][0])) {
        $issues[] = "Begin sentences with a capital letter.";
    }
    foreach ($sentences as $s) {
        $wc = count(preg_split('/\s+/u', trim($s), -1, PREG_SPLIT_NO_EMPTY));
        if ($wc > 38) {
            $issues[] = "Consider breaking longer run-on sentences into two clearer, focused sentences.";
            break;
        }
    }
    if (preg_match('/\b([a-zA-Z]{2,})\s+\1\b/i', $text, $dupM)) {
        $issues[] = "Remove duplicated word '{$dupM[1]}'.";
    }
    $commonAgreements = [
        ['/\bthey is\b/i', 'they are'],
        ['/\bwe was\b/i', 'we were'],
        ['/\bhe have\b/i', 'he has'],
        ['/\bshe have\b/i', 'she has'],
        ['/\bit are\b/i', 'it is']
    ];
    foreach ($commonAgreements as $ca) {
        if (preg_match($ca[0], $text)) {
            $issues[] = "Check subject-verb agreement (e.g., use '{$ca[1]}').";
            break;
        }
    }

    $firstSent = !empty($sentences) ? trim($sentences[0]) : mb_substr($text, 0, 80);
    $studentIdea = "You are explaining that " . mb_substr($firstSent, 0, 120) . ".";

    if (!empty($issues)) {
        $cleaned = preg_replace('/\b(i)\b/', 'I', $firstSent);
        $cleaned = preg_replace('/\b([a-zA-Z]{2,})\s+\1\b/i', '$1', $cleaned);
        $cleaned = ucfirst(trim($cleaned));
        $howToImprove = 'Try expressing your thought like this: "' . $cleaned . '."';
        return [
            'has_grammar_issues' => true,
            'student_idea'       => $studentIdea,
            'needs_improvement'  => implode(' ', array_slice($issues, 0, 2)),
            'how_to_improve'     => $howToImprove,
            'quote'              => cenlearn_select_motivational_quote('writing')
        ];
    }

    return [
        'has_grammar_issues' => false,
        'student_idea'       => $studentIdea,
        'needs_improvement'  => 'Your sentence structure and vocabulary are clear and well-organized.',
        'how_to_improve'     => 'Continue applying this clear, structured expression in your academic writing.',
        'quote'              => 'Clear writing reflects clear thinking—great job organizing your thoughts!'
    ];
}

function cenlearn_generate_educational_feedback($question, $studentAnswer, $isCorrect, $earnedPoints, $maxPoints, $moduleText = '', $detectedConcepts = [], $missingConcepts = []) {
    $qText  = trim((string)($question['question_text'] ?? ''));
    $qType  = strtolower(trim($question['question_type'] ?? 'multiple_choice'));
    $topic  = trim((string)($question['topic'] ?: 'General'));
    $corr   = trim((string)($question['correct_answer'] ?? ''));
    $pts    = floatval($maxPoints > 0 ? $maxPoints : ($question['points'] ?? 1.0));
    $earned = floatval($earnedPoints);
    $hasMod = (strlen(trim((string)$moduleText)) > 20);

    $ansStr = '';
    if (is_array($studentAnswer)) {
        $ansStr = implode(', ', array_map('strval', $studentAnswer));
    } elseif (is_string($studentAnswer)) {
        $ansStr = trim($studentAnswer);
    }

    // Try Python ML API first
    $pyPayload = [
        'module_text'       => $moduleText,
        'question_text'     => $qText,
        'question_type'     => $qType,
        'topic'             => $topic,
        'student_answer'    => $ansStr,
        'correct_answer'    => $corr,
        'is_correct'        => (bool)$isCorrect,
        'earned_points'     => $earned,
        'max_points'        => $pts,
        'detected_concepts' => $detectedConcepts,
        'missing_concepts'  => $missingConcepts
    ];
    $mlRes = callQuizMlApi('/educational_feedback', $pyPayload, 3);
    if ($mlRes && !empty($mlRes['success']) && !empty($mlRes['structured_feedback'])) {
        return [
            'structured_feedback' => $mlRes['structured_feedback'],
            'formatted_feedback'  => $mlRes['feedback'] ?? '',
            'grammar_feedback'    => $mlRes['grammar_feedback'] ?? null,
            'module_available'    => (bool)($mlRes['module_available'] ?? $hasMod)
        ];
    }

    // High-Precision PHP Rule-Based Educational Generator (Rule 1-10)
    $ptsPct = $pts > 0 ? ($earned / $pts) : ($isCorrect ? 1.0 : 0.0);
    $perf = 'incorrect';
    if ($ansStr === '' || in_array(strtolower($ansStr), ['(no response)', 'none', 'null', 'undefined'], true)) {
        $perf = 'empty';
    } elseif ($ptsPct >= 0.85) {
        $perf = 'correct';
    } elseif ($ptsPct >= 0.40) {
        $perf = 'partial';
    } else {
        $qWords = preg_split('/\s+/u', strtolower(preg_replace('/[^a-zA-Z0-9\s]/u', ' ', $qText)), -1, PREG_SPLIT_NO_EMPTY);
        $aWords = preg_split('/\s+/u', strtolower(preg_replace('/[^a-zA-Z0-9\s]/u', ' ', $ansStr)), -1, PREG_SPLIT_NO_EMPTY);
        $overlapCount = count(array_intersect($qWords, $aWords));
        if (count($aWords) >= 5 && $overlapCount === 0) {
            $perf = 'unrelated';
        }
    }

    // 🌟 1. What You Did Well
    if ($perf === 'correct') {
        if (!empty($detectedConcepts)) {
            $topC = is_array($detectedConcepts[0]) ? ($detectedConcepts[0]['concept'] ?? '') : (string)$detectedConcepts[0];
            $whatWell = "Great work! You accurately understood and explained " . htmlspecialchars($topC) . ".";
        } else {
            $whatWell = "Excellent job! Your response demonstrates a strong and accurate grasp of {$topic}.";
        }
    } elseif ($perf === 'partial') {
        if (!empty($detectedConcepts)) {
            $topC = is_array($detectedConcepts[0]) ? ($detectedConcepts[0]['concept'] ?? '') : (string)$detectedConcepts[0];
            $whatWell = "You're on the right track! You demonstrated a good understanding of " . htmlspecialchars($topC) . ".";
        } else {
            $whatWell = "You have a good starting foundation and attempted key elements of {$topic}.";
        }
    } elseif ($perf === 'incorrect') {
        $whatWell = "You made a thoughtful attempt to engage with this {$topic} question.";
    } elseif ($perf === 'unrelated') {
        $whatWell = "Thank you for submitting your response and sharing your thoughts.";
    } else {
        $whatWell = "Every journey begins with a first step. Getting started is what counts.";
    }

    // 💡 2. What to Improve
    if ($perf === 'correct') {
        $whatImprove = "To further strengthen your mastery, consider how {$topic} connects to broader real-world applications.";
    } elseif ($perf === 'partial') {
        if (!empty($missingConcepts)) {
            $topM = is_array($missingConcepts[0]) ? ($missingConcepts[0]['concept'] ?? '') : (string)$missingConcepts[0];
            $whatImprove = "Your answer is on the right path, but it needs more elaboration on: " . htmlspecialchars($topM) . ".";
        } else {
            $whatImprove = "Deepen your explanation with more specific supporting details or terms from the lesson.";
        }
    } elseif ($perf === 'incorrect') {
        if (!$hasMod) {
            $whatImprove = "Your teacher has not uploaded a learning module for this class yet. Ask your teacher to upload a module so you can review the specific concepts for this question.";
        } elseif ($corr && in_array($qType, ['multiple_choice', 'multi_select', 'true_false', 'modified_true_false', 'identification'])) {
            $whatImprove = "Your answer did not match the expected core concept. Look closely at how the question frames {$topic}.";
        } else {
            $whatImprove = "Your explanation differs from the principle taught in {$topic}. Let's revisit the core definition.";
        }
    } elseif ($perf === 'unrelated') {
        $cleanQ = trim(preg_replace('/[\r\n]+/', ' ', $qText));
        $whatImprove = "Your answer addresses a different topic. The question asks you to focus on: \"" . htmlspecialchars(mb_substr($cleanQ, 0, 90)) . "...\"";
    } else {
        $whatImprove = "No answer was recorded for this question yet. Even an initial attempt provides valuable feedback on where to focus next.";
    }

    // 📚 3. Learning Tip
    if (!$hasMod) {
        $learningTip = "In {$topic}, core principles require verified learning materials. When your teacher posts the class module, reviewing the key definitions will clarify this concept.";
    } elseif ($moduleText) {
        $sentences = preg_split('/(?<=[.!?])\s+/u', trim($moduleText), -1, PREG_SPLIT_NO_EMPTY);
        $matchSent = "";
        $qClean = strtolower(preg_replace('/[^a-zA-Z0-9\s]/u', ' ', $qText . ' ' . $topic));
        $qW = array_flip(preg_split('/\s+/u', $qClean, -1, PREG_SPLIT_NO_EMPTY));
        foreach (array_slice($sentences, 0, 25) as $s) {
            $sClean = strtolower(preg_replace('/[^a-zA-Z0-9\s]/u', ' ', $s));
            $sW = preg_split('/\s+/u', $sClean, -1, PREG_SPLIT_NO_EMPTY);
            $common = 0;
            foreach ($sW as $w) { if (isset($qW[$w]) && strlen($w) >= 4) $common++; }
            if ($common >= 2) { $matchSent = trim($s); break; }
        }
        if ($matchSent) {
            $learningTip = "Key Module Principle: \"" . htmlspecialchars(mb_substr($matchSent, 0, 180)) . "\"";
        } else {
            $learningTip = "Core Principle: In {$topic}, focus on how definitions, purpose, and key components interrelate.";
        }
    } else {
        $learningTip = "Review the fundamental rules and definitions for {$topic} before attempting the next assessment.";
    }

    // ✍️ 4. Try Again
    if ($perf === 'correct') {
        $tryAgain = "Challenge yourself: Can you think of another practical scenario where this {$topic} principle applies?";
    } elseif ($perf === 'partial') {
        $tryAgain = "You're getting closer! Review this section in your notes, incorporate the missing details, and try again.";
    } elseif ($perf === 'incorrect') {
        $tryAgain = "Review the key term in {$topic}. Try re-reading the question and eliminating answers that don't fit the definition.";
    } elseif ($perf === 'unrelated') {
        $tryAgain = "Re-read the question carefully and guide your answer specifically toward {$topic}.";
    } else {
        $tryAgain = "Take a look at the question again. Even sharing one key idea or definition will earn you valuable progress!";
    }

    // 💬 5. Motivation
    $quoteKey = ($perf === 'correct') ? 'mastery' : (($perf === 'partial') ? 'incomplete' : (($perf === 'unrelated') ? 'unrelated' : (($perf === 'empty') ? 'empty' : 'misconception')));
    if (!$hasMod) $quoteKey = 'no_module';
    $motivation = cenlearn_select_motivational_quote($quoteKey, $topic);

    // Grammar coaching if essay or written answer
    $grammarFb = null;
    if ($qType === 'essay' || count(preg_split('/\s+/u', $ansStr, -1, PREG_SPLIT_NO_EMPTY)) >= 6) {
        $grammarFb = cenlearn_analyze_writing_and_grammar($ansStr, $qText);
    }

    $structured = [
        'what_you_did_well' => $whatWell,
        'what_to_improve'   => $whatImprove,
        'learning_tip'      => $learningTip,
        'try_again'         => $tryAgain,
        'motivation'        => $motivation
    ];

    $formatted = "🌟 What You Did Well\n{$whatWell}\n\n"
               . "💡 What to Improve\n{$whatImprove}\n\n"
               . "📚 Learning Tip\n{$learningTip}\n\n"
               . "✍️ Try Again\n{$tryAgain}\n\n"
               . "💬 Motivation\n\"{$motivation}\"";

    return [
        'structured_feedback' => $structured,
        'formatted_feedback'  => $formatted,
        'grammar_feedback'    => $grammarFb,
        'module_available'    => $hasMod
    ];
}

// ── Helper: Semantic Essay Evaluator (Module & Concept Grounded) ─────────────
function evaluateEssaySemantic($studentAns, $moduleText, $questionText, $requiredConcepts = [], $rubric = [], $maxPts = 10, $topic = 'Essay Topic') {
    $ans = trim((string)$studentAns);
    $maxPts = floatval($maxPts > 0 ? $maxPts : 10);
    $qPseudo = [
        'question_text' => $questionText,
        'question_type' => 'essay',
        'topic'         => $topic,
        'points'        => $maxPts
    ];

    if (strlen($ans) < 6) {
        $fbData = cenlearn_generate_educational_feedback($qPseudo, $ans, false, 0.0, $maxPts, $moduleText, [], $requiredConcepts);
        return [
            'score'               => 0.0,
            'max_score'           => $maxPts,
            'pct'                 => 0.0,
            'feedback'            => $fbData['formatted_feedback'],
            'structured_feedback' => $fbData['structured_feedback'],
            'grammar_feedback'    => $fbData['grammar_feedback'],
            'module_available'    => $fbData['module_available'],
            'rubric_scores'       => [],
            'detected_concepts'   => [],
            'missing_concepts'    => is_array($requiredConcepts) ? array_map(function($c){ return is_array($c) ? ($c['concept'] ?? '') : (string)$c; }, $requiredConcepts) : [],
            'confidence'          => 1.0
        ];
    }

    // Try Python ML API first
    $mlPayload = [
        'module_text'       => $moduleText,
        'student_answer'    => $ans,
        'essay_question'    => $questionText,
        'topic'             => $topic,
        'required_concepts' => $requiredConcepts,
        'rubric'            => $rubric,
        'maximum_score'     => $maxPts
    ];
    $mlRes = callQuizMlApi('/grade_essay', $mlPayload, 6);
    if ($mlRes && !empty($mlRes['success'])) {
        return [
            'score'               => floatval($mlRes['suggested_score'] ?? 0),
            'max_score'           => floatval($mlRes['max_score'] ?? $maxPts),
            'pct'                 => floatval($mlRes['percentage'] ?? 0),
            'feedback'            => $mlRes['feedback'] ?? '',
            'structured_feedback' => $mlRes['structured_feedback'] ?? null,
            'grammar_feedback'    => $mlRes['grammar_feedback'] ?? null,
            'module_available'    => (bool)($mlRes['module_available'] ?? (strlen($moduleText) > 20)),
            'rubric_scores'       => $mlRes['rubric_scores'] ?? [],
            'detected_concepts'   => $mlRes['detected_concepts'] ?? [],
            'missing_concepts'    => $mlRes['missing_concepts'] ?? [],
            'confidence'          => floatval($mlRes['confidence'] ?? 0.85)
        ];
    }

    // High-Precision Local Semantic Fallback
    $stopwords = array_flip([
        'the','a','an','and','or','but','if','because','as','what','which','this','that','these','those',
        'then','just','so','than','such','both','through','about','for','is','of','while','during','to',
        'what','who','which','why','how','all','any','both','each','few','more','most','other','some',
        'no','nor','not','only','own','same','so','than','too','very','can','will','just','should','now',
        'explain','describe','discuss','sentence','sentences','paragraph','words','your','own','in','on',
        'at','by','from','up','down','into','over','after','before','under','again','where','when','there',
        'give','list','name','state','define','sample','rubric','teacher','grading','please','write'
    ]);

    $cleanTokens = function($t) use ($stopwords) {
        $clean = preg_replace('/[^a-zA-Z0-9\s]/u', ' ', strtolower($t));
        $words = preg_split('/\s+/u', $clean, -1, PREG_SPLIT_NO_EMPTY);
        return array_values(array_filter($words, function($w) use ($stopwords) {
            return strlen($w) >= 3 && !isset($stopwords[$w]);
        }));
    };

    $ansTokens = array_unique($cleanTokens($ans));
    $wordCount = count(preg_split('/\s+/u', $ans));

    $detected = [];
    $missing  = [];
    $conceptTotalEarned = 0.0;
    $conceptMaxTotal = 0.0;

    $cList = is_array($requiredConcepts) && !empty($requiredConcepts) ? $requiredConcepts : [
        ['concept' => 'Context and explanation of core principle', 'points' => $maxPts * 0.5],
        ['concept' => 'Practical application and significance', 'points' => $maxPts * 0.3],
        ['concept' => 'Clear organization and terminology', 'points' => $maxPts * 0.2]
    ];

    foreach ($cList as $cItem) {
        $cText = is_array($cItem) ? ($cItem['concept'] ?? '') : (string)$cItem;
        $cPts  = floatval(is_array($cItem) ? ($cItem['points'] ?? ($maxPts / count($cList))) : ($maxPts / count($cList)));
        $conceptMaxTotal += $cPts;

        $cTokens = array_unique($cleanTokens($cText));
        if (empty($cTokens)) {
            $overlap = 1.0;
        } else {
            $matchedCount = 0;
            foreach ($cTokens as $ct) {
                foreach ($ansTokens as $at) {
                    if ($ct === $at || strpos($at, $ct) !== false || strpos($ct, $at) !== false
                        || (strlen($ct) >= 5 && strlen($at) >= 5 && substr($ct, 0, 5) === substr($at, 0, 5))
                        || (strlen($ct) >= 4 && strlen($at) >= 4 && levenshtein($ct, $at) <= 2)
                    ) {
                        $matchedCount++;
                        break;
                    }
                }
            }
            $overlap = $matchedCount / count($cTokens);
        }


        if ($overlap >= 0.40 || ($wordCount >= 25 && $overlap >= 0.20)) {
            $earned = round($cPts * min(1.0, $overlap * 1.25), 1);
            $detected[] = ['concept' => $cText, 'earned' => $earned, 'max' => $cPts];
            $conceptTotalEarned += $earned;
        } else {
            $missing[] = $cText;
        }
    }

    $understandingRatio = $conceptMaxTotal > 0 ? ($conceptTotalEarned / $conceptMaxTotal) : min(1.0, $wordCount / 35.0);
    $earnedScore = round($understandingRatio * $maxPts, 1);

    $rubricScores = [];
    if (is_array($rubric) && !empty($rubric)) {
        foreach ($rubric as $crit) {
            $cName = $crit['name'] ?? 'Criterion';
            $cMax  = floatval($crit['points'] ?? ($maxPts / count($rubric)));
            $rubricScores[$cName] = round($cMax * $understandingRatio, 1);
        }
    }

    $fbData = cenlearn_generate_educational_feedback($qPseudo, $ans, ($earnedScore >= ($maxPts * 0.6)), $earnedScore, $maxPts, $moduleText, $detected, $missing);

    return [
        'score'               => $earnedScore,
        'max_score'           => $maxPts,
        'pct'                 => round(($earnedScore / $maxPts) * 100, 1),
        'feedback'            => $fbData['formatted_feedback'],
        'structured_feedback' => $fbData['structured_feedback'],
        'grammar_feedback'    => $fbData['grammar_feedback'],
        'module_available'    => $fbData['module_available'],
        'rubric_scores'       => $rubricScores,
        'detected_concepts'   => $detected,
        'missing_concepts'    => $missing,
        'confidence'          => 0.88
    ];
}


// ── Helper: Deterministic PRNG Shuffle ───────────────────────────────────────
function deterministicArrayShuffle(&$items, $seed) {
    if (!is_array($items) || count($items) <= 1) return;
    $count = count($items);
    // Linear Congruential Generator for reproducible shuffling
    $state = abs(intval($seed)) % 2147483647;
    if ($state === 0) $state = 123456789;

    for ($i = $count - 1; $i > 0; $i--) {
        $state = (1103515245 * $state + 12345) % 2147483647;
        $j = $state % ($i + 1);
        $temp = $items[$i];
        $items[$i] = $items[$j];
        $items[$j] = $temp;
    }
}

// ── Helper: Authoritative Question Evaluator (All 8 Question Types) ──────────
function evaluateQuestionAuthoritative($q, $rawGiven, $modText = '', $aiSuggestedScores = [], $teacherOverrides = [], $rubricScoresMap = [], $essayFeedbacksMap = []) {
    $qId = intval($q['id'] ?? 0);
    $pts = floatval($q['points'] ?? 1);
    if ($pts <= 0) $pts = 1.0;
    $type = strtolower(trim($q['question_type'] ?? 'multiple_choice'));
    if ($type === 'single_mcq') $type = 'multiple_choice';
    if ($type === 'multiple_answers') $type = 'multi_select';

    $isCorrect = false;
    $earnedPts = 0.0;
    $aiScore   = isset($aiSuggestedScores[$qId]) ? floatval($aiSuggestedScores[$qId]) : 0.0;
    $aiFb      = $essayFeedbacksMap[$qId] ?? '';
    $rubricSc  = $rubricScoresMap[$qId] ?? [];
    $teacherSc = isset($teacherOverrides[$qId]) && $teacherOverrides[$qId] !== null ? floatval($teacherOverrides[$qId]) : null;
    $teacherFb = '';

    // 1. Single Multiple Choice
    if ($type === 'multiple_choice') {
        $correctOptionIds = json_decode($q['correct_option_ids'] ?? '[]', true) ?: [];
        $targetOptId = $correctOptionIds[0] ?? '';
        $submittedOptId = is_string($rawGiven) ? trim($rawGiven) : '';

        if ($targetOptId && strcasecmp($submittedOptId, $targetOptId) === 0) {
            $isCorrect = true; $earnedPts = $pts;
        } elseif (!empty($q['correct_answer']) && strcasecmp($submittedOptId, trim($q['correct_answer'])) === 0) {
            $isCorrect = true; $earnedPts = $pts;
        }
    }
    // 2. Multi-Select Multiple Choice
    elseif ($type === 'multi_select') {
        $correctOptionIds = json_decode($q['correct_option_ids'] ?? '[]', true) ?: [];
        $selectedOpts = [];
        if (is_array($rawGiven)) {
            $selectedOpts = array_values($rawGiven);
        } elseif (is_string($rawGiven) && $rawGiven !== '') {
            $dec = json_decode($rawGiven, true);
            if (is_array($dec)) $selectedOpts = array_values($dec);
            else $selectedOpts = [trim($rawGiven)];
        }

        $correctCount = 0;
        $incorrectCount = 0;
        foreach ($selectedOpts as $so) {
            $soStr = trim((string)$so);
            if (in_array($soStr, $correctOptionIds, true) || in_array($soStr, $correctOptionIds)) $correctCount++;
            else $incorrectCount++;
        }

        if (count($correctOptionIds) > 0 && $incorrectCount === 0 && $correctCount === count($correctOptionIds)) {
            $isCorrect = true; $earnedPts = $pts;
        } else {
            $isCorrect = false; $earnedPts = 0.0;
        }
    }
    // 3. True / False
    elseif ($type === 'true_false' || $type === 'tf' || $type === 'boolean') {
        $truthVal = null;
        if (isset($q['truth_value']) && $q['truth_value'] !== null && $q['truth_value'] !== '') {
            $truthVal = intval($q['truth_value']);
        } elseif (!empty($q['correct_answer'])) {
            $truthVal = in_array(strtolower(trim((string)$q['correct_answer'])), ['true', 't', '1']) ? 1 : 0;
        } else {
            $truthVal = 1;
        }

        $givenStr = strtolower(trim((string)$rawGiven));
        $isGivenTrue  = in_array($givenStr, ['true', 't', '1'], true);
        $isGivenFalse = in_array($givenStr, ['false', 'f', '0'], true);

        if (($truthVal === 1 && $isGivenTrue) || ($truthVal === 0 && $isGivenFalse)) {
            $isCorrect = true; $earnedPts = $pts;
        }
    }
    // 4. Modified True / False
    elseif ($type === 'modified_true_false') {
        $truthVal = null;
        if (isset($q['truth_value']) && $q['truth_value'] !== null && $q['truth_value'] !== '') {
            $truthVal = (intval($q['truth_value']) === 1 || $q['truth_value'] === '1' || $q['truth_value'] === true || strtolower((string)$q['truth_value']) === 'true') ? 1 : 0;
        } elseif (!empty($q['correct_answer'])) {
            $truthVal = (stripos($q['correct_answer'], 'false') !== false || stripos($q['correct_answer'], 'modified') !== false) ? 0 : 1;
        } else {
            $truthVal = 1;
        }

        $expectedCorr = trim((string)($q['correct_replacement'] ?? ''));
        if (empty($expectedCorr) && !empty($q['correct_answer'])) {
            if (preg_match('/(?:false|modified|replace)\s*[\(\—\-\:\,]\s*([^)]*)\)?/i', $q['correct_answer'], $m)) {
                $expectedCorr = trim($m[1]);
            }
        }

        $givenTruth = '';
        $givenCorr  = '';
        if (is_array($rawGiven)) {
            $givenTruth = strtolower(trim((string)($rawGiven['truth'] ?? '')));
            $givenCorr  = strtolower(trim((string)($rawGiven['correction'] ?? ($rawGiven['replacement'] ?? ''))));
        } elseif (is_string($rawGiven)) {
            $rawStr = trim($rawGiven);
            if (stripos($rawStr, 'false') !== false || stripos($rawStr, 'modified') !== false) {
                $givenTruth = 'false';
                $corrPart = preg_replace('/^(?:false|modified|replace)\s*[\(\—\-\:\,]\s*/i', '', $rawStr);
                $givenCorr = strtolower(trim(rtrim($corrPart, ')')));
            } elseif (stripos($rawStr, 'true') !== false) {
                $givenTruth = 'true';
                $givenCorr = '';
            } else {
                $givenTruth = strtolower($rawStr);
            }
        }

        if ($truthVal === 1) {
            if (in_array($givenTruth, ['true', 't', '1'], true)) {
                $isCorrect = true; $earnedPts = $pts;
            }
        } else {
            $halfPts = round($pts / 2.0, 2);
            if (in_array($givenTruth, ['false', 'f', '0'], true)) {
                $earnedPts += $halfPts;
                if (!empty($expectedCorr)) {
                    $expLower = strtolower(trim($expectedCorr));
                    $givLower = strtolower(trim($givenCorr));
                    $expAlnum = preg_replace('/[^a-z0-9]/i', '', $expLower);
                    $givAlnum = preg_replace('/[^a-z0-9]/i', '', $givLower);
                    // Case-insensitive exact spelling match (no fuzzy tolerance for misspelled words)
                    if ($givLower !== '' && ($givLower === $expLower || strcasecmp($givLower, $expLower) === 0 || ($givAlnum !== '' && $givAlnum === $expAlnum))) {
                        $earnedPts += ($pts - $halfPts);
                        $isCorrect = true;
                    }
                } else {
                    $isCorrect = true; $earnedPts = $pts;
                }
            }
        }
    }
    // 5. Identification
    elseif ($type === 'identification') {
        $givenText = strtolower(trim((string)$rawGiven));
        $accList = array_map('strtolower', array_map('trim', json_decode($q['acceptable_answers'] ?? '[]', true) ?: []));
        if (!empty($q['correct_answer'])) {
            $corr = strtolower(trim((string)$q['correct_answer']));
            $accList[] = $corr;
            // Also split alternatives
            $altParts = preg_split('/[\/\|]|\bor\b/i', $corr);
            foreach ($altParts as $ap) {
                $apClean = trim($ap);
                if ($apClean !== '') $accList[] = $apClean;
            }
        }
        $accList = array_unique(array_filter($accList));

        foreach ($accList as $acc) {
            $accClean = strtolower(trim($acc));
            $givClean = strtolower(trim($givenText));
            $accAlnum = preg_replace('/[^a-z0-9]/i', '', $accClean);
            $givAlnum = preg_replace('/[^a-z0-9]/i', '', $givClean);
            // Strict case-insensitive exact spelling match (no levenshtein fuzzy acceptance of wrong spelling)
            if ($accClean !== '' && ($givClean === $accClean || strcasecmp($givClean, $accClean) === 0 || ($givAlnum !== '' && $givAlnum === $accAlnum))) {
                $isCorrect = true; $earnedPts = $pts;
                break;
            }
        }
    }
    // 6. Enumeration
    elseif ($type === 'enumeration') {
        $givenItems = is_array($rawGiven) ? $rawGiven : preg_split('/[,;\n\r]+/u', (string)$rawGiven, -1, PREG_SPLIT_NO_EMPTY);
        $cleanGiven = array_unique(array_values(array_filter(array_map('strtolower', array_map('trim', $givenItems)))));

        $expected = json_decode($q['acceptable_answers'] ?? '[]', true) ?: (preg_split('/[,;\n\r]+/u', (string)($q['correct_answer'] ?? ''), -1, PREG_SPLIT_NO_EMPTY));
        $cleanExp = array_unique(array_values(array_filter(array_map('strtolower', array_map('trim', $expected)))));

        $matchedCount = 0;
        foreach ($cleanGiven as $cg) {
            $cgClean = strtolower(trim($cg));
            $cgAlnum = preg_replace('/[^a-z0-9]/i', '', $cgClean);
            foreach ($cleanExp as $ce) {
                $ceClean = strtolower(trim($ce));
                $ceAlnum = preg_replace('/[^a-z0-9]/i', '', $ceClean);
                // Strict case-insensitive exact spelling match (no levenshtein or partial matching)
                if ($cgClean === $ceClean || strcasecmp($cgClean, $ceClean) === 0 || ($cgAlnum !== '' && $cgAlnum === $ceAlnum)) {
                    $matchedCount++;
                    break;
                }
            }
        }
        $reqCount = max(1, count($cleanExp));
        $earnedPts = round($pts * min(1.0, $matchedCount / $reqCount), 2);
        $isCorrect = ($earnedPts >= $pts);
    }
    // 7. Matching
    elseif ($type === 'matching' || (!empty($q['matching_pairs']) && $q['matching_pairs'] !== '[]')) {
        $matchingPairs = json_decode($q['matching_pairs'] ?? '[]', true) ?: [];
        $givenMatches  = is_array($rawGiven) ? $rawGiven : (is_string($rawGiven) ? json_decode($rawGiven, true) ?: [] : []);

        if (empty($matchingPairs) && !empty($q['correct_answer'])) {
            $rawCorr = trim($q['correct_answer']);
            $pairsList = preg_split('/[,;\n]+/', $rawCorr);
            foreach ($pairsList as $idx => $pStr) {
                if (preg_match('/([0-9a-zA-Z_\-]+)\s*[\-\:\=\>]\s*([0-9a-zA-Z_\-]+)/i', trim($pStr), $m)) {
                    $matchingPairs[] = [
                        'col_a_id' => 'a-' . trim($m[1]),
                        'col_b_id' => 'b-' . strtoupper(trim($m[2])),
                        'col_b_text' => trim($m[2])
                    ];
                }
            }
        }

        $totalPairs = max(1, count($matchingPairs));
        $pairPts    = $pts / $totalPairs;
        $correctPairs = 0;

        foreach ($matchingPairs as $mpIdx => $mp) {
            $aId = $mp['col_a_id'] ?? ($mp['item_id'] ?? ('a-' . ($mpIdx + 1)));
            $targetBId = $mp['col_b_id'] ?? ($mp['target_id'] ?? '');
            $targetBText = strtolower(trim($mp['col_b_text'] ?? ''));
            $studentChosen = $givenMatches[$aId] ?? ($givenMatches[$mpIdx] ?? ($givenMatches['pair_' . $mpIdx] ?? ''));

            if ($studentChosen) {
                $studentChosenLower = strtolower(trim((string)$studentChosen));
                if ($targetBId && (strcasecmp($studentChosen, $targetBId) === 0 || strcasecmp($studentChosenLower, strtolower($targetBId)) === 0)) {
                    $correctPairs++;
                } elseif ($targetBText && (strpos($studentChosenLower, $targetBText) !== false || levenshtein($studentChosenLower, $targetBText) <= 1)) {
                    $correctPairs++;
                }
            }
        }
        $earnedPts = round($pairPts * $correctPairs, 2);
        $isCorrect = ($correctPairs === count($matchingPairs) && count($matchingPairs) > 0);
    }
    // 8. Essay (Semantic AI Grading & Teacher Override)
    $structuredFb = null;
    $grammarFb    = null;
    $modAvail     = (strlen(trim((string)$modText)) > 20);

    if ($type === 'essay') {
        $reqConcepts = json_decode($q['required_concepts'] ?? '[]', true) ?: [];
        $rubric = json_decode($q['rubric_json'] ?? '[]', true) ?: [];
        $topicStr = $q['topic'] ?: 'General';
        $eval = evaluateEssaySemantic($rawGiven, $modText, $q['question_text'], $reqConcepts, $rubric, $pts, $topicStr);

        if ($teacherSc !== null) {
            $earnedPts = $teacherSc;
            $isCorrect = ($earnedPts >= ($pts * 0.6));
            $aiScore   = $eval['score'];
        } elseif (isset($aiSuggestedScores[$qId])) {
            $earnedPts = floatval($aiSuggestedScores[$qId]);
            $isCorrect = ($earnedPts >= ($pts * 0.6));
            $aiScore   = $earnedPts;
        } else {
            $earnedPts = $eval['score'];
            $aiScore   = $earnedPts;
            $isCorrect = ($earnedPts >= ($pts * 0.6));
        }

        $aiFb         = $eval['feedback'];
        $structuredFb = $eval['structured_feedback'] ?? null;
        $grammarFb    = $eval['grammar_feedback'] ?? null;
        $rubricSc     = $eval['rubric_scores'] ?? $rubricSc;
        $modAvail     = $eval['module_available'] ?? $modAvail;
    } else {
        $aiScore = $earnedPts;
        $fbData = cenlearn_generate_educational_feedback($q, $rawGiven, $isCorrect, $earnedPts, $pts, $modText);
        $aiFb         = $fbData['formatted_feedback'];
        $structuredFb = $fbData['structured_feedback'];
        $grammarFb    = $fbData['grammar_feedback'];
        $modAvail     = $fbData['module_available'];
    }

    return [
        'is_correct'          => $isCorrect,
        'earned_points'       => $earnedPts,
        'max_points'          => $pts,
        'ai_score'            => $aiScore,
        'ai_feedback'         => $aiFb,
        'structured_feedback' => $structuredFb,
        'grammar_feedback'    => $grammarFb,
        'module_available'    => $modAvail,
        'rubric_scores'       => $rubricSc,
        'teacher_score'       => $teacherSc
    ];
}


// ── Teacher / Dept Head: Create Quiz ─────────────────────────────────────────
if ($action === 'create' && $_isTeacherRole) {
    $class_id         = intval($_POST['class_id'] ?? 0);
    $title            = trim($_POST['title'] ?? '');
    $instructions     = trim($_POST['instructions'] ?? '');
    $time_limit       = intval($_POST['time_limit'] ?? 0);
    $start_date       = trim($_POST['start_date'] ?? '');
    $due_date         = trim($_POST['due_date'] ?? '');
    $questions        = json_decode($_POST['questions'] ?? '[]', true) ?: [];
    $module_id        = intval($_POST['module_id'] ?? 0);
    $module_version   = trim($_POST['module_version'] ?? '1.0');
    $sq               = intval($_POST['shuffle_questions'] ?? 0);
    $sa               = intval($_POST['shuffle_answers']   ?? 0);
    $sm               = intval($_POST['shuffle_matching']  ?? 0);
    $stf              = intval($_POST['shuffle_tf']        ?? 0);
    $randStudent      = intval($_POST['randomize_student'] ?? 0);
    $grading_mode     = $conn->real_escape_string(trim($_POST['grading_mode'] ?? 'exact'));
    $ms_scoring_mode  = $conn->real_escape_string(trim($_POST['multi_select_scoring_mode'] ?? 'partial_credit'));
    $savedTerm        = function_exists('cenlearn_get_class_term')
        ? cenlearn_get_class_term($conn, $class_id, (string)($user['user_code'] ?? ''))
        : trim($_POST['term'] ?? 'midterm');
    $term             = $conn->real_escape_string($savedTerm);
    if (!in_array($term, ['midterm', 'final', 'midterm_exam', 'final_exam', 'exam', 'none'])) $term = 'midterm';

    if (!$title) { echo json_encode(['success' => false, 'msg' => 'Quiz Title is required']); exit; }
    if (empty($questions)) { echo json_encode(['success' => false, 'msg' => 'Add at least one question']); exit; }

    if ($class_id > 0) {
        $chk = $conn->query("SELECT id FROM classes WHERE id=$class_id AND (teacher_code='$uc' OR '$role' IN ('ADMIN', 'SUPERADMIN', 'HEAD', 'DEPT_HEAD'))");
        if ($chk->num_rows === 0) { echo json_encode(['success' => false, 'msg' => 'Unauthorized class selected']); exit; }
    }

    // Auto-detect & track relevant learning module for this teacher using ML & keyword content similarity
    if ($module_id <= 0) {
        $qTextList = [];
        foreach ($questions as $q) {
            $qTextList[] = ($q['question_text'] ?? '') . ' ' . ($q['topic'] ?? '');
        }
        $quizContent = strtolower($title . ' ' . implode(' ', $qTextList));

        // Find teacher's uploaded modules
        $modSql = "SELECT m.id, m.title, m.topic, m.original_name, m.filename 
                   FROM class_modules m 
                   LEFT JOIN classes c ON m.class_id = c.id 
                   WHERE m.teacher_code = '$uc' OR c.teacher_code = '$uc' OR '$role' IN ('ADMIN', 'SUPERADMIN', 'HEAD', 'DEPT_HEAD')";
        if ($class_id > 0) {
            $modSql .= " OR m.class_id = $class_id";
        }
        $modSql .= " ORDER BY m.id DESC";
        $modRes = $conn->query($modSql);

        $bestModuleId = 0;
        $highestScore = 0;
        if ($modRes && $modRes->num_rows > 0) {
            while ($m = $modRes->fetch_assoc()) {
                $mId = intval($m['id']);
                $mTitle = strtolower($m['title'] ?? '');
                $mTopic = strtolower($m['topic'] ?? '');
                $mName = strtolower($m['original_name'] ?? '');

                $score = 0;
                if ($mTopic && stripos($quizContent, $mTopic) !== false) $score += 12;
                if ($mTitle && stripos($quizContent, $mTitle) !== false) $score += 10;

                $words = preg_split('/[\s,\.\-_]+/', $mTitle . ' ' . $mTopic . ' ' . $mName);
                foreach ($words as $w) {
                    $w = trim($w);
                    if (strlen($w) >= 4 && stripos($quizContent, $w) !== false) {
                        $score += 3;
                    }
                }

                if ($score > $highestScore) {
                    $highestScore = $score;
                    $bestModuleId = $mId;
                }
                if ($bestModuleId === 0) {
                    $bestModuleId = $mId;
                }
            }
        }
        if ($bestModuleId > 0) {
            $module_id = $bestModuleId;
        }
    }

    $t   = $conn->real_escape_string($title);
    $ins = $conn->real_escape_string($instructions);
    $tl  = $time_limit > 0 ? $time_limit : 'NULL';
    $sd  = $start_date ? "'" . $conn->real_escape_string($start_date) . "'" : 'NULL';
    $dd  = $due_date ? "'" . $conn->real_escape_string($due_date) . "'" : 'NULL';
    $cidVal = $class_id > 0 ? $class_id : 0;
    $modIdVal = $module_id > 0 ? $module_id : 'NULL';
    $modVerVal = $conn->real_escape_string($module_version);

    $insRes = $conn->query("INSERT INTO quizzes (
        class_id, teacher_code, title, instructions, time_limit, start_date, due_date,
        shuffle_questions, shuffle_answers, shuffle_matching, shuffle_tf, randomize_student,
        module_id, module_version, grading_mode, multi_select_scoring_mode, term, is_active
    ) VALUES (
        $cidVal, '$uc', '$t', '$ins', $tl, $sd, $dd,
        $sq, $sa, $sm, $stf, $randStudent,
        $modIdVal, '$modVerVal', '$grading_mode', '$ms_scoring_mode', '$term', 1
    )");

    if (!$insRes) {
        echo json_encode(['success' => false, 'msg' => 'Failed to save quiz: ' . $conn->error]);
        exit;
    }
    $quiz_id = $conn->insert_id;

    // Calculate total points & insert each question
    $quiz_max_score = 0;
    $qIndex = 1;
    foreach ($questions as $qitem) {
        $pts = floatval($qitem['points'] ?? 1);
        if ($pts <= 0) $pts = 1;
        $quiz_max_score += $pts;

        $qType = strtolower(trim($qitem['question_type'] ?? 'multiple_choice'));
        if ($qType === 'single_mcq') $qType = 'multiple_choice';
        if ($qType === 'multiple_answers') $qType = 'multi_select';

        $qUid = trim($qitem['question_uid'] ?? '');
        if (!$qUid) {
            $prefixMap = [
                'multiple_choice'     => 'MCQ',
                'multi_select'        => 'MSQ',
                'true_false'          => 'TF',
                'modified_true_false' => 'MTF',
                'identification'      => 'ID',
                'enumeration'         => 'ENUM',
                'matching'            => 'MATCH',
                'essay'               => 'ESSAY'
            ];
            $prefix = $prefixMap[$qType] ?? 'Q';
            $qUid = sprintf("%s-%03d", $prefix, $qIndex);
        }
        $qIndex++;

        // Process options data & permanent Option IDs
        $optsData = $qitem['options_data'] ?? [];
        if (empty($optsData) && !empty($qitem['options']) && is_array($qitem['options'])) {
            $optsData = [];
            foreach ($qitem['options'] as $idx => $optText) {
                $optsData[] = [
                    'id'   => sprintf("opt-%s-%02d", strtolower($qUid), $idx + 1),
                    'text' => trim((string)$optText)
                ];
            }
        }

        // Process correct option IDs
        $correctOptionIds = $qitem['correct_option_ids'] ?? [];
        if (empty($correctOptionIds) && !empty($qitem['correct_answer']) && !empty($optsData)) {
            $cRaw = trim((string)$qitem['correct_answer']);
            // 1. Check direct whole-string match against option text or letter
            foreach ($optsData as $oIdx => $od) {
                $letter = chr(65 + $oIdx);
                $odText = trim($od['text']);
                $cleanOd = preg_replace('/^[a-z][\.\)\:\-\s]+/i', '', $odText);
                if (strcasecmp($odText, $cRaw) === 0 || strcasecmp($cleanOd, $cRaw) === 0 || strcasecmp($letter, $cRaw) === 0 || strcasecmp($od['id'], $cRaw) === 0) {
                    $correctOptionIds[] = $od['id'];
                    break;
                }
            }
            // 2. Check if answer starts with letter: "B. To use mathematical..."
            if (empty($correctOptionIds) && preg_match('/^([a-z])[\.\)\:\-\s]+(.+)/i', $cRaw, $lpm)) {
                $lIdx = ord(strtoupper($lpm[1])) - 65;
                if ($lIdx >= 0 && $lIdx < count($optsData)) {
                    $correctOptionIds[] = $optsData[$lIdx]['id'];
                }
            }
            // 3. Fallback: split by comma, semicolon, '&', 'and'
            if (empty($correctOptionIds)) {
                $ansParts = preg_split('/[,;&]|\band\b/i', $cRaw);
                $ansParts = array_filter(array_map('trim', $ansParts));
                foreach ($optsData as $oIdx => $od) {
                    $letter = chr(65 + $oIdx);
                    $odText = trim($od['text']);
                    $cleanOd = preg_replace('/^[a-z][\.\)\:\-\s]+/i', '', $odText);
                    foreach ($ansParts as $ap) {
                        if (strcasecmp($odText, $ap) === 0 || strcasecmp($cleanOd, $ap) === 0 || strcasecmp($od['id'], $ap) === 0 || strcasecmp($letter, $ap) === 0) {
                            $correctOptionIds[] = $od['id'];
                            break;
                        }
                    }
                }
            }
        }
        if ($qType === 'multiple_choice' && count($correctOptionIds) > 1) {
            $qType = 'multi_select';
        } elseif ($qType === 'multi_select' && count($correctOptionIds) === 1 && !empty($optsData)) {
            $qType = 'multiple_choice';
        }

        $qt            = $conn->real_escape_string(trim($qitem['question_text'] ?? ''));
        $qtopic        = $conn->real_escape_string(trim($qitem['topic'] ?? 'General'));
        $qtypeVal      = $conn->real_escape_string($qType);
        $quidVal       = $conn->real_escape_string($qUid);
        $optsDataJson  = $conn->real_escape_string(json_encode($optsData));
        $correctIdsJson= $conn->real_escape_string(json_encode($correctOptionIds));
        $rawCorrText   = trim((string)($qitem['correct_answer'] ?? ''));
        $rawAcceptable = $qitem['acceptable_answers'] ?? [];
        if (empty($rawAcceptable) && $qType === 'identification' && !empty($rawCorrText)) {
            $rawAcceptable[] = $rawCorrText;
            $altParts = preg_split('/[\/\|]|\bor\b/i', $rawCorrText);
            foreach ($altParts as $ap) {
                $apClean = trim($ap);
                if ($apClean !== '') $rawAcceptable[] = $apClean;
            }
            $rawAcceptable = array_values(array_unique($rawAcceptable));
        } elseif (empty($rawAcceptable) && $qType === 'enumeration' && !empty($rawCorrText)) {
            $rawAcceptable = array_values(array_filter(array_map('trim', preg_split('/[,;\n\r]+/', $rawCorrText))));
        }

        $calcTruth = null;
        if (isset($qitem['truth_value']) && $qitem['truth_value'] !== null && $qitem['truth_value'] !== '') {
            $calcTruth = (intval($qitem['truth_value']) === 1 || $qitem['truth_value'] === '1' || $qitem['truth_value'] === true || strtolower((string)$qitem['truth_value']) === 'true') ? '1' : '0';
        } elseif ($qType === 'true_false' || $qType === 'tf' || $qType === 'boolean') {
            $calcTruth = in_array(strtolower($rawCorrText), ['true', 't', '1']) ? '1' : '0';
        } elseif ($qType === 'modified_true_false') {
            $calcTruth = (stripos($rawCorrText, 'false') !== false || stripos($rawCorrText, 'modified') !== false) ? '0' : '1';
        }
        $truthVal = $calcTruth !== null ? $calcTruth : 'NULL';

        $incPhrase = $conn->real_escape_string(trim($qitem['incorrect_phrase'] ?? ''));
        $rawCorrRep = trim($qitem['correct_replacement'] ?? '');
        if ($qType === 'modified_true_false' && empty($rawCorrRep) && !empty($rawCorrText)) {
            if (preg_match('/(?:false|modified|replace)\s*[\(\—\-\:\,]\s*([^)]*)\)?/i', $rawCorrText, $m) || preg_match('/\(([^)]+)\)/', $rawCorrText, $m)) {
                $rawCorrRep = trim($m[1]);
            }
        }
        if ($qType === 'modified_true_false' && $calcTruth === '1') {
            $rawCorrRep = '';
        }
        $corrRep = $conn->real_escape_string($rawCorrRep);

        $acceptableJson= $conn->real_escape_string(json_encode($rawAcceptable));
        $matchingJson  = $conn->real_escape_string(json_encode($qitem['matching_pairs'] ?? []));
        $rawRubric     = $qitem['rubric_json'] ?? [];
        if (empty($rawRubric) && !empty($qitem['rubric_text'])) {
            $rawRubric = [];
            $critParts = preg_split('/[,;]/', (string)$qitem['rubric_text']);
            foreach ($critParts as $cp) {
                if (preg_match('/(.+?)\s*[\(\[]\s*(\d+(?:\.\d+)?)\s*(?:pts?|points?)?\s*[\)\]]/i', $cp, $cm)) {
                    $rawRubric[] = [
                        'criterion' => trim($cm[1]),
                        'points'    => floatval($cm[2])
                    ];
                }
            }
        }
        $rubricJson    = $conn->real_escape_string(json_encode($rawRubric));
        $reqConceptsJson=$conn->real_escape_string(json_encode($qitem['required_concepts'] ?? []));
        $legacyOpts    = $conn->real_escape_string(json_encode(array_column($optsData, 'text') ?: ($qitem['options'] ?? [])));
        $legacyCorrect = $conn->real_escape_string($rawCorrText);
        $explanation   = $conn->real_escape_string(trim($qitem['explanation'] ?? ''));

        $conn->query("INSERT INTO quiz_questions (
            quiz_id, question_uid, question_text, topic, question_type,
            options_data, correct_option_ids, acceptable_answers, matching_pairs,
            rubric_json, required_concepts, truth_value, incorrect_phrase, correct_replacement,
            options, correct_answer, points, module_id, module_version, explanation
        ) VALUES (
            $quiz_id, '$quidVal', '$qt', '$qtopic', '$qtypeVal',
            '$optsDataJson', '$correctIdsJson', '$acceptableJson', '$matchingJson',
            '$rubricJson', '$reqConceptsJson', $truthVal, '$incPhrase', '$corrRep',
            '$legacyOpts', '$legacyCorrect', $pts, $modIdVal, '$modVerVal', '$explanation'
        )");
    }

    // Auto-create class_record_columns row
    if ($term !== 'none' && $class_id > 0) {
        $qColTitle = $conn->real_escape_string($title);
        $isExam = (strpos($term, 'exam') !== false || $term === 'exam');
        $comp = $isExam ? 'exam' : 'written';
        $actualTerm = (strpos($term, 'final') !== false) ? 'final' : 'midterm';
        $colCheck = $conn->query("SELECT id FROM class_record_columns WHERE class_id=$class_id AND quiz_id=$quiz_id LIMIT 1");
        if (!$colCheck || $colCheck->num_rows === 0) {
            $conn->query("INSERT INTO class_record_columns (class_id, component, title, max_score, sort_order, term, quiz_id)
                          VALUES ($class_id, '$comp', '$qColTitle', $quiz_max_score, 0, '$actualTerm', $quiz_id)");
        } else {
            $col_id = intval($colCheck->fetch_assoc()['id']);
            $conn->query("UPDATE class_record_columns SET component='$comp', title='$qColTitle', max_score=$quiz_max_score, term='$actualTerm' WHERE id=$col_id");
        }
    }

    echo json_encode(['success' => true, 'msg' => 'Quiz created successfully!', 'id' => $quiz_id]);
    exit;
}

// ── Teacher / Dept Head: AI Generate Quiz from Module ───────────────────────
if (!function_exists('generateQuizQuestionsFromModulePhp')) {
    function generateQuizQuestionsFromModulePhp($conn, $module_id, $module_version, $moduleText, $requested_types, $question_counts, $difficulty, $class_id = 0) {
        $defs = [];
        $terms = [];
        $topics = [];
        $sentences = [];

        if ($module_id > 0 && $conn instanceof mysqli) {
            $anQ = $conn->query("SELECT * FROM class_material_analysis WHERE module_id = $module_id LIMIT 1");
            if ($anQ && $anQ->num_rows > 0) {
                $anRow = $anQ->fetch_assoc();
                $rawDefs = json_decode($anRow['definitions_json'] ?? '[]', true) ?: [];
                foreach ($rawDefs as $rd) {
                    if (is_array($rd) && !empty($rd['term']) && !empty($rd['definition'])) {
                        $defs[] = ['term' => trim($rd['term']), 'definition' => trim($rd['definition'])];
                        $terms[] = trim($rd['term']);
                    }
                }
                $rawTerms = json_decode($anRow['terms_json'] ?? '[]', true) ?: [];
                foreach ($rawTerms as $rt) {
                    if (is_string($rt) && strlen(trim($rt)) > 2) $terms[] = trim($rt);
                }
                $rawTopics = json_decode($anRow['topics_json'] ?? '[]', true) ?: [];
                foreach ($rawTopics as $tp) {
                    if (is_string($tp) && strlen(trim($tp)) > 2) $topics[] = trim($tp);
                }
            }
            $mQ = $conn->query("SELECT title, topic, description FROM class_modules WHERE id = $module_id LIMIT 1");
            if ($mQ && $mRow = $mQ->fetch_assoc()) {
                if (!empty($mRow['title'])) $topics[] = trim($mRow['title']);
                if (!empty($mRow['topic'])) $topics[] = trim($mRow['topic']);
            }
        }

        if (!empty($moduleText)) {
            // Pattern 1: Explicit definition phrases
            if (preg_match_all('/(?:^|\n|[\.\!\?]\s+)([A-Z][a-zA-Z0-9\s\-\_]{1,40}?)\s+(?:is defined as|refers to|is a term for|is described as|is called|is known as|means|signifies|represents|denotes|is categorized as|pertains to|is)\s+([^.!?\n]{12,240})/i', $moduleText, $mDefs, PREG_SET_ORDER)) {
                foreach ($mDefs as $md) {
                    $t = trim($md[1]);
                    $d = trim($md[2]);
                    if (strlen($t) > 1 && strlen($d) > 10) {
                        $defs[] = ['term' => $t, 'definition' => $d];
                        $terms[] = $t;
                    }
                }
            }
            // Pattern 2: Colon or dash key-value definitions
            if (preg_match_all('/(?:^|\n)\s*[\-\*\•\d\.\)]*\s*([A-Z][a-zA-Z0-9\s\-\_]{1,35})\s*[:\-–]\s*([A-Z0-9][^.\n!?]{12,240})/i', $moduleText, $mColDefs, PREG_SET_ORDER)) {
                foreach ($mColDefs as $mcd) {
                    $t = trim($mcd[1]);
                    $d = trim($mcd[2]);
                    if (strlen($t) > 1 && strlen($d) > 10 && stripos($t, 'chapter') === false && stripos($t, 'page') === false) {
                        $defs[] = ['term' => $t, 'definition' => $d];
                        $terms[] = $t;
                    }
                }
            }
            // Pattern 3: Bold terms with definitions
            if (preg_match_all('/(?:^|\n)\s*\*\*([A-Za-z0-9\s\-\_]{2,40})\*\*\s*[:\-–]?\s*([^.\n!?]{12,240})/i', $moduleText, $mBoldDefs, PREG_SET_ORDER)) {
                foreach ($mBoldDefs as $mbd) {
                    $t = trim($mbd[1]);
                    $d = trim($mbd[2]);
                    if (strlen($t) > 1 && strlen($d) > 10) {
                        $defs[] = ['term' => $t, 'definition' => $d];
                        $terms[] = $t;
                    }
                }
            }

            // Extract high-quality sentences for statements and facts
            $rawSentences = preg_split('/(?<=[.!?])\s+(?=[A-Z0-9])/u', $moduleText);
            foreach ($rawSentences as $rs) {
                $cleanS = trim(preg_replace('/\s+/', ' ', $rs));
                $wordCount = str_word_count($cleanS);
                if ($wordCount >= 5 && $wordCount <= 40 && !preg_match('/[<>{}\[\]\$\\\\]/', $cleanS)) {
                    $sentences[] = $cleanS;
                }
            }
        }

        $formatArtifacts = array_flip([
            'rels','slide','slides','slidelayout','slidelayouts','slidemaster','slidemasters',
            'xmlpk','relspk','media','image','jpeg','jfif','docprops','content types','types',
            'flatedecode','structelem','endobj','stream','endstream','font','fonts','theme',
            'profile','actualtext','textbox','filter','obj','xref','trailer','startxref','enus'
        ]);

        $defs = array_values(array_filter($defs, function($d) use ($formatArtifacts) {
            $t = strtolower(trim($d['term'] ?? ''));
            $def = trim($d['definition'] ?? '');
            if (empty($t) || isset($formatArtifacts[$t]) || strlen($t) < 2) return false;
            if (stripos($def, 'key term extracted from material') !== false && isset($formatArtifacts[$t])) return false;
            return true;
        }));

        $terms = array_values(array_filter($terms, function($t) use ($formatArtifacts) {
            $tl = strtolower(trim($t));
            return !empty($tl) && !isset($formatArtifacts[$tl]) && strlen($tl) > 1;
        }));

        $topics = array_values(array_unique(array_filter($topics)));
        if (empty($topics)) $topics[] = !empty($terms[0]) ? $terms[0] : 'Learning Module Concepts';
        $mainTopic = $topics[0];

        $cleanSentences = [];
        foreach ($sentences as $s) {
            $s = trim($s);
            if (strlen($s) < 15 || strlen($s) > 280) continue;
            if (preg_match('/(ppt\/|xml|\.rels|\.jpeg|\.png|\.fnt|endobj|stream|==|;;|%|\*N7|JFIF|thumbnail)/i', $s)) continue;
            $lettersAndSpaces = preg_match_all('/[a-zA-Z\s\p{L}]/u', $s);
            $totalChars = mb_strlen($s);
            if ($totalChars === 0 || ($lettersAndSpaces / $totalChars) < 0.70) continue;
            $wc = str_word_count($s);
            if ($wc >= 4 && $wc <= 40) {
                $cleanSentences[] = $s;
            }
        }
        $sentences = $cleanSentences;

        // ── Question Bank Intelligence & Adoption Layer ────────────────────────
        // Learn from the CenLearn Question Bank: analyze patterns across all question types
        // and retrieve matching pedagogical questions created in this class, module, or topic
        $bankRelevantQuestions = [];
        $bankPatternsByType = [
            'multiple_choice'     => [],
            'multi_select'        => [],
            'true_false'          => [],
            'modified_true_false' => [],
            'identification'      => [],
            'enumeration'         => [],
            'matching'            => [],
            'essay'               => []
        ];
        $bankTerms = [];

        if ($conn instanceof mysqli) {
            $qbSql = "
                SELECT qq.*, q.class_id, q.title AS quiz_title
                FROM quiz_questions qq
                LEFT JOIN quizzes q ON qq.quiz_id = q.id
                ORDER BY qq.id DESC
                LIMIT 300
            ";
            $qbRes = $conn->query($qbSql);
            if ($qbRes && $qbRes->num_rows > 0) {
                while ($bRow = $qbRes->fetch_assoc()) {
                    $bType = trim($bRow['question_type'] ?? '');
                    if (isset($bankPatternsByType[$bType])) {
                        $bankPatternsByType[$bType][] = $bRow;
                    }

                    // Check if question is relevant to current module, class, or topic
                    $isRel = false;
                    if ($module_id > 0 && intval($bRow['module_id'] ?? 0) === $module_id) {
                        $isRel = true;
                    } elseif ($class_id > 0 && intval($bRow['class_id'] ?? 0) === $class_id) {
                        $isRel = true;
                    } else {
                        $bTopic = strtolower(trim($bRow['topic'] ?? ''));
                        $mTopicLower = strtolower($mainTopic);
                        if (!empty($bTopic) && $bTopic !== 'general' && (stripos($mTopicLower, $bTopic) !== false || stripos($bTopic, $mTopicLower) !== false)) {
                            $isRel = true;
                        } else {
                            foreach ($terms as $tm) {
                                if (strlen($tm) > 3 && stripos($bRow['question_text'], $tm) !== false) {
                                    $isRel = true;
                                    break;
                                }
                            }
                        }
                    }

                    if ($isRel) {
                        $bankRelevantQuestions[$bType][] = $bRow;
                        if ($bType === 'identification' && !empty($bRow['correct_answer'])) {
                            $tCand = trim($bRow['correct_answer']);
                            if (strlen($tCand) > 2 && strlen($tCand) < 45 && preg_match('/^[a-zA-Z\s\-\_]+$/', $tCand) && !in_array($tCand, $bankTerms)) {
                                $bankTerms[] = $tCand;
                            }
                        }
                    }
                }
            }
        }

        // Incorporate learned bank terms into distractor and term pool
        foreach ($bankTerms as $bt) {
            if (!in_array($bt, $terms) && count($terms) < 20) {
                $terms[] = $bt;
            }
        }

        // Comprehensive English Fallback Knowledge Pool
        if (count($terms) < 4) {
            $terms[] = $mainTopic;
            $terms[] = 'Core Principles';
            $terms[] = 'Foundational Methods';
            $terms[] = 'Practical Applications';
            $terms[] = 'System Architecture';
            $terms[] = 'Analytical Framework';
        }
        $terms = array_values(array_unique($terms));

        if (count($defs) < 2) {
            $defs[] = [
                'term' => $mainTopic,
                'definition' => 'the primary subject and foundational framework established in this learning module.'
            ];
            if (!empty($sentences[0])) {
                $defs[] = [
                    'term' => $terms[1] ?? 'Core Concepts',
                    'definition' => rtrim($sentences[0], '.') . '.'
                ];
            } else {
                $defs[] = [
                    'term' => 'Core Principles',
                    'definition' => 'the essential guidelines and theoretical standards governing ' . $mainTopic . '.'
                ];
                $defs[] = [
                    'term' => 'Practical Applications',
                    'definition' => 'the systematic implementation of ' . $mainTopic . ' methodologies in real-world contexts.'
                ];
            }
        }

        if (empty($sentences)) {
            $sentences[] = "Mastering the fundamental concepts of " . $mainTopic . " is essential for academic proficiency and practical mastery.";
            $sentences[] = "Proper application of " . $mainTopic . " principles demonstrates deep comprehension and critical thinking capability.";
            $sentences[] = "Structured analysis and systematic evaluation are key components in mastering " . $mainTopic . ".";
            $sentences[] = "Foundational standards in " . $mainTopic . " provide reliable guidelines for decision making and problem solving.";
            $sentences[] = "Consistent review and verification ensure accurate implementation across all areas of " . $mainTopic . ".";
        }

        // ── Fresh Randomization Pools for Re-Generation ─────────────────────────
        // Shuffling guarantees that each click on "Generate Again" yields fresh questions and answers
        $poolDefs = $defs;
        shuffle($poolDefs);
        $poolSentences = $sentences;
        shuffle($poolSentences);
        $poolTerms = $terms;
        shuffle($poolTerms);

        foreach ($bankRelevantQuestions as $tKey => &$bGroup) {
            shuffle($bGroup);
        }
        unset($bGroup);

        $questions = [];
        $qCounter = 1;
        $seenTexts = [];

        $isDup = function($text) use (&$seenTexts) {
            $norm = strtolower(preg_replace('/[^a-zA-Z0-9\p{L}]/u', '', $text));
            if (isset($seenTexts[$norm])) return true;
            $seenTexts[$norm] = true;
            return false;
        };

        // Academic curriculum distractors for high-quality fallback
        $curriculumDistractors = [
            'Analytical Framework',
            'Systematic Verification',
            'Methodological Protocol',
            'Operational Standard',
            'Empirical Evaluation',
            'Conceptual Modeling',
            'Theoretical Baseline',
            'Qualitative Assessment'
        ];

        // ── 1. Single Multiple Choice ──────────────────────────────────────────
        // Learned QB Patterns: "What is the main purpose of {Topic}?", "Which type of {Topic} identifies {characteristic}?", "What is defined as: {definition}?"
        if (in_array('multiple_choice', $requested_types) || in_array('single_mcq', $requested_types)) {
            $count = intval($question_counts['multiple_choice'] ?? ($question_counts['single_mcq'] ?? 2));
            $relMCQ = $bankRelevantQuestions['multiple_choice'] ?? [];
            $mcqIdx = 0;

            for ($i = 0; $i < $count; $i++) {
                $qUid = sprintf("MCQ-%03d", $qCounter++);
                $allChoices = [];
                $correctText = '';
                $qText = '';

                // Adopt matching Question Bank item if available
                if (!empty($relMCQ) && $mcqIdx < count($relMCQ) && mt_rand(0, 1) === 0) {
                    $bItem = $relMCQ[$mcqIdx++];
                    $bText = trim($bItem['question_text']);
                    if (!$isDup($bText)) {
                        $bOpts = json_decode($bItem['options_data'] ?? '[]', true) ?: [];
                        $bCorrectIds = json_decode($bItem['correct_option_ids'] ?? '[]', true) ?: [];
                        $corrText = trim($bItem['correct_answer'] ?? '');
                        
                        $rebuiltChoices = [];
                        $foundCorrect = '';
                        foreach ($bOpts as $bOpt) {
                            $t = trim($bOpt['text'] ?? '');
                            if (!empty($t)) {
                                $rebuiltChoices[] = $t;
                                if ((!empty($bCorrectIds) && in_array($bOpt['id'] ?? '', $bCorrectIds)) || strcasecmp($t, $corrText) === 0) {
                                    $foundCorrect = $t;
                                }
                            }
                        }
                        if (empty($foundCorrect) && !empty($corrText)) {
                            $foundCorrect = $corrText;
                            $rebuiltChoices[] = $corrText;
                        }

                        if (!empty($foundCorrect) && count($rebuiltChoices) >= 2) {
                            $correctText = $foundCorrect;
                            $allChoices = array_values(array_unique($rebuiltChoices));
                            $qText = $bText;
                        }
                    }
                }

                // If not adopted from QB, synthesize using learned QB question framing
                if (empty($qText)) {
                    $mode = ($i % 4);
                    if ($mode === 0) {
                        // Pattern: "What is the main purpose of {Topic}?"
                        $stems = [
                            "What is the main purpose of " . $mainTopic . " according to the module?",
                            "What is the primary objective of " . $mainTopic . " in practical application?",
                            "In the study of " . $mainTopic . ", which statement identifies its core function?"
                        ];
                        $qText = $stems[array_rand($stems)];
                        $correctText = "To apply structured and verified principles of " . $mainTopic . " to solve problems and guide decisions.";
                        $distractors = [
                            "To eliminate empirical evaluation and operate on arbitrary assumptions.",
                            "To replace foundational methodologies with isolated subjective opinions.",
                            "To function independently without adhering to verified criteria."
                        ];
                        $allChoices = array_merge([$correctText], $distractors);
                    } elseif ($mode === 1 && !empty($poolDefs)) {
                        // Pattern: "Which type/concept of {Topic} identifies {characteristic}?"
                        $item = $poolDefs[$i % count($poolDefs)];
                        $stems = [
                            'Which concept in ' . $mainTopic . ' is defined as: "' . $item['definition'] . '"?',
                            'What key term corresponds to the description: "' . $item['definition'] . '"?',
                            'According to the module, which component refers to: "' . $item['definition'] . '"?'
                        ];
                        $qText = $stems[array_rand($stems)];
                        $correctText = $item['term'];

                        $distractors = [];
                        foreach ($poolTerms as $t) {
                            if (strcasecmp($t, $correctText) !== 0 && !in_array($t, $distractors)) {
                                $distractors[] = $t;
                            }
                            if (count($distractors) >= 3) break;
                        }
                        $shuffledCurriculum = $curriculumDistractors;
                        shuffle($shuffledCurriculum);
                        foreach ($shuffledCurriculum as $cd) {
                            if (count($distractors) >= 3) break;
                            if (strcasecmp($cd, $correctText) !== 0 && !in_array($cd, $distractors)) {
                                $distractors[] = $cd;
                            }
                        }
                        $allChoices = array_merge([$correctText], array_slice($distractors, 0, 3));
                    } elseif ($mode === 2 && !empty($poolDefs)) {
                        // Pattern: "Which of the following best characterizes/describes {Term}?"
                        $item = $poolDefs[$i % count($poolDefs)];
                        $stems = [
                            'Which of the following best characterizes "' . $item['term'] . '"?',
                            'In ' . $mainTopic . ', how is "' . $item['term'] . '" accurately defined?',
                            'What is the fundamental role of "' . $item['term'] . '" according to the module?'
                        ];
                        $qText = $stems[array_rand($stems)];
                        $correctText = $item['definition'];

                        $distractors = [];
                        foreach ($poolDefs as $altItem) {
                            if (strcasecmp($altItem['definition'], $correctText) !== 0 && !in_array($altItem['definition'], $distractors)) {
                                $distractors[] = $altItem['definition'];
                            }
                            if (count($distractors) >= 3) break;
                        }
                        $genericDistractors = [
                            "A procedural exception that operates independently without structured verification.",
                            "An extraneous variable with no verified correlation to foundational criteria.",
                            "A theoretical assumption applicable solely when established standards are absent."
                        ];
                        foreach ($genericDistractors as $gd) {
                            if (count($distractors) >= 3) break;
                            $distractors[] = $gd;
                        }
                        $allChoices = array_merge([$correctText], array_slice($distractors, 0, 3));
                    } else {
                        // Pattern: Factual verification from module statements
                        $sent = $poolSentences[$i % count($poolSentences)];
                        $kw = $poolTerms[$i % count($poolTerms)] ?? $mainTopic;
                        $stems = [
                            "Which statement accurately reflects the principles of " . $kw . "?",
                            "According to the learning material, which of the following is correct regarding " . $kw . "?",
                            "In the context of " . $mainTopic . ", which statement holds true concerning " . $kw . "?"
                        ];
                        $qText = $stems[array_rand($stems)];
                        $correctText = $sent;

                        $distractors = [];
                        for ($dIdx = 1; $dIdx <= 4; $dIdx++) {
                            $altSentIdx = ($i + $dIdx) % count($poolSentences);
                            $candidate = $poolSentences[$altSentIdx] ?? '';
                            if (!empty($candidate) && strcasecmp($candidate, $correctText) !== 0 && !in_array($candidate, $distractors)) {
                                $distractors[] = $candidate;
                            }
                            if (count($distractors) >= 3) break;
                        }
                        $groundedFallbacks = [
                            "It operates in direct contradiction to verified foundational principles of " . $kw . ".",
                            "It functions completely independent of established module guidelines and verification.",
                            "It applies exclusively when core criteria and quality standards are entirely absent."
                        ];
                        foreach ($groundedFallbacks as $gf) {
                            if (count($distractors) >= 3) break;
                            if (strcasecmp($gf, $correctText) !== 0 && !in_array($gf, $distractors)) {
                                $distractors[] = $gf;
                            }
                        }
                        $allChoices = array_merge([$correctText], array_slice($distractors, 0, 3));
                    }
                }

                $allChoices = array_values(array_unique($allChoices));
                shuffle($allChoices);
                $optionsData = [];
                $correctOptId = '';
                foreach ($allChoices as $idx => $ch) {
                    $optId = sprintf("opt-%s-%02d", strtolower($qUid), $idx + 1);
                    $optionsData[] = ['id' => $optId, 'text' => $ch];
                    if ($ch === $correctText) $correctOptId = $optId;
                }

                if ($isDup($qText)) continue;

                $questions[] = [
                    'question_uid'       => $qUid,
                    'question_text'      => $qText,
                    'question_type'      => 'multiple_choice',
                    'options_data'       => $optionsData,
                    'correct_option_ids' => [$correctOptId],
                    'points'             => 1,
                    'topic'              => $mainTopic,
                    'module_id'          => $module_id,
                    'module_version'     => $module_version,
                    'explanation'        => "According to the module content regarding {$correctText} in {$mainTopic}."
                ];
            }
        }

        // ── 2. Multi-Select Multiple Choice ───────────────────────────────────
        // Learned QB Patterns: Characteristics, components, and valid applications of {Topic}
        if (in_array('multi_select', $requested_types) || in_array('multiple_answers', $requested_types)) {
            $count = intval($question_counts['multi_select'] ?? ($question_counts['multiple_answers'] ?? 2));
            for ($i = 0; $i < $count; $i++) {
                $qUid = sprintf("MSQ-%03d", $qCounter++);
                $stems = [
                    "Which of the following are valid components, principles, or characteristics of " . $mainTopic . "? (Select all that apply)",
                    "Select all correct elements, methods, or key terms associated with " . $mainTopic . " according to the module:",
                    "Which of the following concepts are emphasized in the study of " . $mainTopic . "? (Select all that apply)"
                ];
                $qText = $stems[array_rand($stems)];
                $startIdx = ($i * 2) % max(1, count($poolTerms) - 2);
                $correctChoices = array_slice($poolTerms, $startIdx, 2);
                if (count($correctChoices) < 2) {
                    $correctChoices = [$mainTopic, 'Foundational Methods'];
                }
                $distractorPool = [
                    'External Unrelated Factor',
                    'Incompatible Procedural Protocol',
                    'Unverified Empirical Assumption',
                    'Arbitrary System Variable'
                ];
                shuffle($distractorPool);
                $distractors = array_slice($distractorPool, 0, 2);

                if ($isDup($qText)) continue;

                $allChoices = array_values(array_unique(array_merge($correctChoices, $distractors)));
                shuffle($allChoices);
                $optionsData = [];
                $correctOptIds = [];
                foreach ($allChoices as $idx => $ch) {
                    $optId = sprintf("opt-%s-%02d", strtolower($qUid), $idx + 1);
                    $optionsData[] = ['id' => $optId, 'text' => $ch];
                    if (in_array($ch, $correctChoices)) {
                        $correctOptIds[] = $optId;
                    }
                }

                $questions[] = [
                    'question_uid'       => $qUid,
                    'question_text'      => $qText,
                    'question_type'      => 'multi_select',
                    'options_data'       => $optionsData,
                    'correct_option_ids' => $correctOptIds,
                    'points'             => 2,
                    'topic'              => $mainTopic,
                    'module_id'          => $module_id,
                    'module_version'     => $module_version,
                    'explanation'        => "These items represent verified core concepts and elements highlighted in the module for {$mainTopic}."
                ];
            }
        }

        // ── 3. True / False ──────────────────────────────────────────────────
        // Learned QB Patterns: "{Topic} helps reduce uncertainty in {Context}" (True) vs "{Topic} is used only in {narrow area}" (False)
        if (in_array('true_false', $requested_types) || in_array('tf', $requested_types)) {
            $count = intval($question_counts['true_false'] ?? ($question_counts['tf'] ?? 2));
            $relTF = $bankRelevantQuestions['true_false'] ?? [];
            $tfIdx = 0;

            for ($i = 0; $i < $count; $i++) {
                $qUid = sprintf("TF-%03d", $qCounter++);
                $truth = ($i % 2 === 0);
                $qText = '';

                // Adopt relevant question bank item if available
                if (!empty($relTF) && $tfIdx < count($relTF) && mt_rand(0, 1) === 0) {
                    $bItem = $relTF[$tfIdx++];
                    $bText = trim($bItem['question_text']);
                    if (!$isDup($bText)) {
                        $qText = $bText;
                        $ansStr = strtoupper(trim($bItem['correct_answer'] ?? ''));
                        $truth = ($ansStr === 'TRUE' || intval($bItem['truth_value'] ?? 0) === 1);
                    }
                }

                if (empty($qText)) {
                    if ($truth) {
                        $truePatterns = [
                            $mainTopic . " helps reduce uncertainty and supports strategic planning in practical applications.",
                            $mainTopic . " principles provide objective and systematic guidelines for decision-making.",
                            rtrim($poolSentences[$i % count($poolSentences)], '.') . '.'
                        ];
                        $qText = $truePatterns[array_rand($truePatterns)];
                    } else {
                        $kw = $poolTerms[$i % count($poolTerms)] ?? $mainTopic;
                        $falsePatterns = [
                            $mainTopic . " is used only in narrow isolated environments without systematic verification.",
                            $kw . " operates in direct contradiction to verified foundational principles of " . $mainTopic . ".",
                            $kw . " functions completely independent of established standards and verification criteria.",
                            "The module states that " . $kw . " is an obsolete construct with no practical relevance."
                        ];
                        $qText = $falsePatterns[array_rand($falsePatterns)];
                    }
                }

                if ($isDup($qText)) continue;

                $questions[] = [
                    'question_uid'    => $qUid,
                    'question_text'   => $qText,
                    'question_type'   => 'true_false',
                    'truth_value'     => $truth ? 1 : 0,
                    'correct_answer'  => $truth ? 'True' : 'False',
                    'points'          => 1,
                    'topic'           => $mainTopic,
                    'module_id'       => $module_id,
                    'module_version'  => $module_version,
                    'explanation'     => $truth
                        ? "This statement is factual and directly supported by the module material."
                        : "This statement is false based on the verified principles and guidelines in the module."
                ];
            }
        }

        // ── 4. Modified True / False ─────────────────────────────────────────
        // Learned QB Patterns: "{Topic} are evidence-based." (True) vs "{TermA} forecast future events." -> False ({TermB})
        if (in_array('modified_true_false', $requested_types) || in_array('mtf', $requested_types)) {
            $count = intval($question_counts['modified_true_false'] ?? ($question_counts['mtf'] ?? 2));
            $relMTF = $bankRelevantQuestions['modified_true_false'] ?? [];
            $mtfIdx = 0;

            for ($i = 0; $i < $count; $i++) {
                $qUid = sprintf("MTF-%03d", $qCounter++);
                $truth = ($i % 2 === 0);
                $qText = '';
                $incPhrase = '';
                $corrRep = '';
                $corrAns = 'True';

                // Adopt relevant question bank item if available
                if (!empty($relMTF) && $mtfIdx < count($relMTF) && mt_rand(0, 1) === 0) {
                    $bItem = $relMTF[$mtfIdx++];
                    $bText = trim($bItem['question_text']);
                    if (!$isDup($bText)) {
                        $qText = $bText;
                        $corrAns = trim($bItem['correct_answer'] ?? 'True');
                        $truth = (strcasecmp($corrAns, 'true') === 0 || intval($bItem['truth_value'] ?? 0) === 1);
                        $incPhrase = trim($bItem['incorrect_phrase'] ?? '');
                        $corrRep = trim($bItem['correct_replacement'] ?? '');
                    }
                }

                if (empty($qText)) {
                    if ($truth) {
                        $trueStems = [
                            $mainTopic . " methods are evidence-based and systematic.",
                            "Proper application of " . $mainTopic . " principles improves accuracy and consistency.",
                            rtrim($poolSentences[($i + 1) % count($poolSentences)], '.') . '.'
                        ];
                        $qText = $trueStems[array_rand($trueStems)];
                        $incPhrase = '';
                        $corrRep = '';
                        $corrAns = 'True';
                    } else {
                        $itemA = $poolDefs[$i % count($poolDefs)];
                        $itemB = $poolDefs[($i + 1) % count($poolDefs)] ?? $itemA;
                        $fakeTerm = (strcasecmp($itemA['term'], $itemB['term']) !== 0) ? $itemB['term'] : 'Extraneous Factor';
                        $qText = "{$fakeTerm} refers to {$itemA['definition']}.";
                        $incPhrase = $fakeTerm;
                        $corrRep = $itemA['term'];
                        $corrAns = "False ({$corrRep})";
                    }
                }

                if ($isDup($qText)) continue;

                $questions[] = [
                    'question_uid'        => $qUid,
                    'question_text'       => $qText,
                    'question_type'       => 'modified_true_false',
                    'truth_value'         => $truth ? 1 : 0,
                    'correct_answer'      => $corrAns,
                    'incorrect_phrase'    => $incPhrase,
                    'correct_replacement' => $corrRep,
                    'points'              => 2,
                    'topic'               => $mainTopic,
                    'module_id'           => $module_id,
                    'module_version'      => $module_version,
                    'explanation'         => $truth
                        ? "This statement is accurate based on the learning module."
                        : "If FALSE, replace '{$incPhrase}' with '{$corrRep}' to make the statement true."
                ];
            }
        }

        // ── 5. Identification ────────────────────────────────────────────────
        // Learned QB Patterns: "It involves {action/description}." -> {Term}, "What is {description}?" -> {Term}
        if (in_array('identification', $requested_types) || in_array('id', $requested_types)) {
            $count = intval($question_counts['identification'] ?? ($question_counts['id'] ?? 2));
            $relID = $bankRelevantQuestions['identification'] ?? [];
            $idIdx = 0;

            for ($i = 0; $i < $count; $i++) {
                $qUid = sprintf("ID-%03d", $qCounter++);
                $qText = '';
                $cTerm = '';

                // Adopt relevant question bank item if available
                if (!empty($relID) && $idIdx < count($relID) && mt_rand(0, 1) === 0) {
                    $bItem = $relID[$idIdx++];
                    $bText = trim($bItem['question_text']);
                    $bAns  = trim($bItem['correct_answer'] ?? '');
                    if (!$isDup($bText) && !empty($bAns)) {
                        $qText = $bText;
                        $cTerm = $bAns;
                    }
                }

                if (empty($qText)) {
                    $item = $poolDefs[$i % count($poolDefs)];
                    $defClean = rtrim(trim($item['definition']), '.');
                    $stems = [
                        "It involves " . lcfirst($defClean) . ".",
                        "It refers to " . lcfirst($defClean) . ".",
                        'Identify the concept defined as: "' . $item['definition'] . '"',
                        'What key term corresponds to: "' . $item['definition'] . '"?'
                    ];
                    $qText = $stems[array_rand($stems)];
                    $cTerm = $item['term'];
                }

                if ($isDup($qText)) continue;

                $alts = array_values(array_unique([
                    $cTerm,
                    strtolower($cTerm),
                    strtoupper($cTerm),
                    ucwords(strtolower($cTerm)),
                    trim(preg_replace('/\s*\(.*?\)/', '', $cTerm))
                ]));

                $questions[] = [
                    'question_uid'       => $qUid,
                    'question_text'      => $qText,
                    'question_type'      => 'identification',
                    'correct_answer'     => $cTerm,
                    'acceptable_answers' => $alts,
                    'case_sensitive'     => false,
                    'spelling_tolerance' => 1,
                    'points'             => 1,
                    'topic'              => $mainTopic,
                    'module_id'          => $module_id,
                    'module_version'     => $module_version,
                    'explanation'        => "Correct identification based on module content: {$cTerm}."
                ];
            }
        }

        // ── 6. Enumeration ───────────────────────────────────────────────────
        // Learned QB Patterns: "Give five benefits of {Topic} in decision-making.", "Give five characteristics of {Topic}."
        if (in_array('enumeration', $requested_types) || in_array('enum', $requested_types)) {
            $count = intval($question_counts['enumeration'] ?? ($question_counts['enum'] ?? 1));
            $relEnum = $bankRelevantQuestions['enumeration'] ?? [];
            $enumIdx = 0;

            for ($i = 0; $i < $count; $i++) {
                $qUid = sprintf("ENUM-%03d", $qCounter++);
                $qText = '';
                $expected = [];

                if (!empty($relEnum) && $enumIdx < count($relEnum) && mt_rand(0, 1) === 0) {
                    $bItem = $relEnum[$enumIdx++];
                    $bText = trim($bItem['question_text']);
                    $bAns = trim($bItem['correct_answer'] ?? '');
                    if (!$isDup($bText) && !empty($bAns)) {
                        $qText = $bText;
                        $expected = array_map('trim', explode(',', $bAns));
                    }
                }

                if (empty($qText)) {
                    $reqCount = min(4, max(2, count($poolTerms)));
                    $startOffset = ($i * $reqCount) % max(1, count($poolTerms) - $reqCount + 1);
                    $expected = array_slice($poolTerms, $startOffset, $reqCount);
                    if (count($expected) < 2) {
                        $expected = [$mainTopic, 'Foundational Methods', 'Core Principles'];
                        $reqCount = count($expected);
                    }
                    $stems = [
                        "Give {$reqCount} benefits or practical applications of {$mainTopic} in decision-making.",
                        "Give {$reqCount} fundamental characteristics or principles of {$mainTopic}.",
                        "Enumerate {$reqCount} core elements, methods, or components of {$mainTopic}.",
                        "List {$reqCount} essential concepts associated with {$mainTopic} based on the module."
                    ];
                    $qText = $stems[array_rand($stems)];
                }

                if ($isDup($qText)) continue;

                $questions[] = [
                    'question_uid'            => $qUid,
                    'question_text'           => $qText,
                    'question_type'           => 'enumeration',
                    'required_count'          => count($expected),
                    'expected_answers'        => $expected,
                    'acceptable_alternatives' => $expected,
                    'order_matters'           => false,
                    'partial_credit'          => true,
                    'points'                  => count($expected),
                    'topic'                   => $mainTopic,
                    'module_id'               => $module_id,
                    'module_version'          => $module_version,
                    'explanation'             => "Expected answers based on module material: " . implode(', ', $expected) . "."
                ];
            }
        }

        // ── 7. Matching Type ─────────────────────────────────────────────────
        // Learned QB Patterns: Term in Column A, concise description / role in Column B
        if (in_array('matching', $requested_types) || in_array('match', $requested_types)) {
            $count = intval($question_counts['matching'] ?? ($question_counts['match'] ?? 1));
            for ($i = 0; $i < $count; $i++) {
                $qUid = sprintf("MATCH-%03d", $qCounter++);
                $pairs = [];

                $pairCount = min(4, max(2, count($poolDefs)));
                $startOffset = ($i * $pairCount) % max(1, count($poolDefs) - $pairCount + 1);
                $slice = array_slice($poolDefs, $startOffset, $pairCount);
                if (count($slice) < $pairCount) $slice = array_slice($poolDefs, 0, $pairCount);
                foreach ($slice as $pIdx => $dItem) {
                    $pairs[] = [
                        'col_a_id'   => 'A' . ($pIdx + 1),
                        'col_a_text' => $dItem['term'],
                        'col_b_id'   => 'B' . ($pIdx + 1),
                        'col_b_text' => mb_substr($dItem['definition'], 0, 95)
                    ];
                }
                $stems = [
                    "Match Column A with Column B.",
                    "Match each key term in Column A with its corresponding definition or description in Column B.",
                    "Associate each concept in Column A with its correct description in Column B according to the module."
                ];
                $qText = $stems[array_rand($stems)];

                if ($isDup($qText)) continue;

                $questions[] = [
                    'question_uid'   => $qUid,
                    'question_text'  => $qText,
                    'question_type'  => 'matching',
                    'matching_pairs' => $pairs,
                    'points'         => count($pairs),
                    'topic'          => $mainTopic,
                    'module_id'      => $module_id,
                    'module_version' => $module_version,
                    'explanation'    => "Correct alignment between terms and their corresponding definitions based on module content."
                ];
            }
        }

        // ── 8. Essay ─────────────────────────────────────────────────────────
        // Learned QB Patterns: "Why is {Topic} important in decision-making?", "How is {Topic} used in Information Systems?"
        if (in_array('essay', $requested_types)) {
            $count = intval($question_counts['essay'] ?? 1);
            $relEssay = $bankRelevantQuestions['essay'] ?? [];
            $essayIdx = 0;

            for ($i = 0; $i < $count; $i++) {
                $qUid = sprintf("ESSAY-%03d", $qCounter++);
                $qText = '';

                if (!empty($relEssay) && $essayIdx < count($relEssay) && mt_rand(0, 1) === 0) {
                    $bItem = $relEssay[$essayIdx++];
                    $bText = trim($bItem['question_text']);
                    if (!$isDup($bText)) {
                        $qText = $bText;
                    }
                }

                if (empty($qText)) {
                    $t1 = $poolTerms[$i % count($poolTerms)] ?? $mainTopic;
                    $t2 = $poolTerms[($i + 1) % count($poolTerms)] ?? 'practical applications';
                    if (strcasecmp($t1, $t2) === 0) {
                        $t2 = $poolTerms[($i + 2) % count($poolTerms)] ?? 'foundational principles';
                    }
                    $essayStems = [
                        "Why is {$mainTopic} important in decision-making and problem-solving? Discuss its practical value and expected outcomes.",
                        "How is {$t1} utilized in {$mainTopic} to improve accuracy, efficiency, and structured decision-making?",
                        "Explain the core principles of {$t1} and discuss how it relates to {$t2} in the context of {$mainTopic}.",
                        "Discuss the strategic significance of {$t1} within {$mainTopic}. Provide examples of practical applications and methodologies."
                    ];
                    $qText = $essayStems[$i % count($essayStems)];
                }

                $rubric = [
                    ['criterion' => "Understanding & Mastery of Principles", 'points' => 4],
                    ['criterion' => "Alignment with Module Concepts & Evidence", 'points' => 3],
                    ['criterion' => "Clarity, Organization & Proper Terminology", 'points' => 3]
                ];

                if ($isDup($qText)) continue;

                $questions[] = [
                    'question_uid'      => $qUid,
                    'question_text'     => $qText,
                    'question_type'     => 'essay',
                    'max_score'         => 10,
                    'points'            => 10,
                    'rubric_json'       => $rubric,
                    'topic'             => $mainTopic,
                    'module_id'         => $module_id,
                    'module_version'    => $module_version,
                    'explanation'       => "Comprehensive analytical evaluation based on clarity, alignment with module concepts, and mastery of key principles."
                ];
            }
        }

        $diffNorm = strtolower(trim((string)$difficulty));
        if ($diffNorm === '0' || empty($diffNorm) || !in_array($diffNorm, ['easy', 'medium', 'hard', 'difficult', 'mixed'])) {
            $diffNorm = 'medium';
        }
        if ($diffNorm === 'hard') $diffNorm = 'difficult';
        $diffLabel = ($diffNorm === 'mixed') ? 'Mixed' : ucfirst($diffNorm);
        $diffStyles = [
            'easy'      => ['bg' => '#f0fdf4', 'clr' => '#166534', 'bdr' => '#bbf7d0'],
            'medium'    => ['bg' => '#fffbeb', 'clr' => '#b45309', 'bdr' => '#fde68a'],
            'difficult' => ['bg' => '#fef2f2', 'clr' => '#b91c1c', 'bdr' => '#fecaca'],
            'mixed'     => ['bg' => '#faf5ff', 'clr' => '#7c3aed', 'bdr' => '#e9d5ff']
        ];
        $dSt = $diffStyles[$diffNorm] ?? $diffStyles['medium'];

        foreach ($questions as &$q) {
            $q['difficulty'] = $diffNorm;
            $q['ai_difficulty'] = [
                'level'    => $diffLabel,
                'bg_color' => $dSt['bg'],
                'color'    => $dSt['clr'],
                'border'   => $dSt['bdr']
            ];
        }
        unset($q);

        return [
            'success'   => true,
            'questions' => $questions,
            'count'     => count($questions),
            'source'    => 'php_module_grounded_engine'
        ];
    }
}

if ($action === 'generate_quiz_from_module' && $_isTeacherRole) {
    $class_id        = intval($_POST['class_id'] ?? 0);
    $module_id       = intval($_POST['module_id'] ?? 0);
    $module_version  = trim($_POST['module_version'] ?? '1.0');
    $requested_types = json_decode($_POST['requested_types'] ?? '[]', true) ?: [
        "multiple_choice", "multi_select", "true_false", "modified_true_false",
        "identification", "enumeration", "matching", "essay"
    ];
    $question_counts = json_decode($_POST['question_counts'] ?? '{}', true) ?: [];
    $difficulty      = trim($_POST['difficulty'] ?? 'medium');
    if ($difficulty === '0' || empty($difficulty)) {
        $difficulty = 'medium';
    }

    $moduleText = "";
    if ($module_id > 0) {
        $anQ = $conn->query("SELECT extracted_text, title, filename FROM class_material_analysis WHERE module_id=$module_id LIMIT 1");
        if ($anQ && $anQ->num_rows > 0) {
            $anRow = $anQ->fetch_assoc();
            $moduleText = $anRow['extracted_text'] ?? '';
        }
        if (empty($moduleText)) {
            $mQ = $conn->query("SELECT id, class_id, title, description, filename, topic FROM class_modules WHERE id=$module_id LIMIT 1");
            if ($mQ && $mQ->num_rows > 0) {
                $mRow = $mQ->fetch_assoc();
                $filePath = __DIR__ . '/../uploads/modules/' . $mRow['filename'];
                if (function_exists('analyzeAndStoreMaterialContent')) {
                    $anaRes = analyzeAndStoreMaterialContent($conn, $mRow['class_id'], $module_id, $mRow['title'], $mRow['filename'], $filePath);
                    $anQ2 = $conn->query("SELECT extracted_text FROM class_material_analysis WHERE module_id=$module_id LIMIT 1");
                    if ($anQ2 && $anRow2 = $anQ2->fetch_assoc()) {
                        $moduleText = $anRow2['extracted_text'] ?? '';
                    }
                } elseif (function_exists('cenlearn_extract_clean_material_text') && file_exists($filePath)) {
                    $moduleText = cenlearn_extract_clean_material_text($filePath, $mRow['title'], $mRow['filename']);
                }
                if (empty($moduleText)) {
                    $moduleText = ($mRow['title'] ?? '') . ' ' . ($mRow['topic'] ?? '') . ' ' . ($mRow['description'] ?? '');
                }
            }
        }
    }

    if (empty($moduleText) && !empty($_POST['custom_module_text'])) {
        $moduleText = trim($_POST['custom_module_text']);
    }

    if (strlen(trim($moduleText)) < 15) {
        echo json_encode(['success' => false, 'msg' => 'Selected module has no readable text content for quiz generation. Please ensure the module has uploaded content or provide custom lecture notes.']);
        exit;
    }

    $mlPayload = [
        'module_text'     => $moduleText,
        'module_id'       => $module_id,
        'module_version'  => $module_version,
        'class_id'        => $class_id,
        'requested_types' => $requested_types,
        'question_counts' => $question_counts,
        'difficulty'      => $difficulty
    ];

    // Try Python microservice first if active
    $mlRes = callQuizMlApi('/generate_quiz', $mlPayload, 5);
    if ($mlRes && !empty($mlRes['success']) && !empty($mlRes['questions'])) {
        if (ob_get_length()) ob_clean();
        echo json_encode($mlRes);
        exit;
    }

    // High-Precision PHP Module Engine with Question Bank Intelligence
    $phpRes = generateQuizQuestionsFromModulePhp($conn, $module_id, $module_version, $moduleText, $requested_types, $question_counts, $difficulty, $class_id);
    if ($phpRes && !empty($phpRes['success']) && !empty($phpRes['questions'])) {
        if (ob_get_length()) ob_clean();
        echo json_encode($phpRes);
        exit;
    }

    if (ob_get_length()) ob_clean();
    echo json_encode(['success' => false, 'msg' => 'Unable to generate questions from this module content. Please check that the module contains readable text.']);
    exit;
}

// ── Teacher / Dept Head: Add Class / Assign Quiz to Target Class (Copy) ───────
if (($action === 'copy' || $action === 'assign_to_class') && $_isTeacherRole) {
    $quiz_id         = intval($_POST['quiz_id'] ?? 0);
    $target_class_id = intval($_POST['target_class_id'] ?? 0);
    $start_date      = trim($_POST['start_date'] ?? '');
    $due_date        = trim($_POST['due_date'] ?? '');

    if (!$quiz_id || !$target_class_id) {
        echo json_encode(['success' => false, 'msg' => 'Source Quiz and Target Class are required.']);
        exit;
    }

    // Verify source quiz
    $qzQ = $conn->query("SELECT * FROM quizzes WHERE id=$quiz_id");
    if (!$qzQ || $qzQ->num_rows === 0) {
        echo json_encode(['success' => false, 'msg' => 'Source quiz not found.']);
        exit;
    }
    $srcQuiz = $qzQ->fetch_assoc();

    // Verify target class
    $clsQ = $conn->query("SELECT id, class_name FROM classes WHERE id=$target_class_id");
    if (!$clsQ || $clsQ->num_rows === 0) {
        echo json_encode(['success' => false, 'msg' => 'Target class not found.']);
        exit;
    }
    $targetClass = $clsQ->fetch_assoc();

    // Check if source quiz is already in target class
    if (intval($srcQuiz['class_id']) === $target_class_id) {
        echo json_encode(['success' => false, 'msg' => "This quiz is already assigned to '{$targetClass['class_name']}'."]);
        exit;
    }

    // Check if target class already has a quiz with this title
    $titleEsc = $conn->real_escape_string($srcQuiz['title']);
    $dupCheck = $conn->query("SELECT id FROM quizzes WHERE class_id=$target_class_id AND title='$titleEsc' LIMIT 1");
    if ($dupCheck && $dupCheck->num_rows > 0) {
        echo json_encode(['success' => false, 'msg' => "This quiz is already assigned to '{$targetClass['class_name']}'."]);
        exit;
    }

    $t   = $conn->real_escape_string($srcQuiz['title']);
    $ins = $conn->real_escape_string($srcQuiz['instructions'] ?? '');
    $tl  = intval($srcQuiz['time_limit'] ?? 0) > 0 ? intval($srcQuiz['time_limit']) : 'NULL';
    $sd  = $start_date ? "'" . $conn->real_escape_string($start_date) . "'" : ($srcQuiz['start_date'] ? "'" . $conn->real_escape_string($srcQuiz['start_date']) . "'" : 'NULL');
    $modIdVal = 'NULL';
    if (!empty($srcQuiz['module_id'])) {
        $chkMod = $conn->query("SELECT id FROM class_modules WHERE id=" . intval($srcQuiz['module_id']) . " AND class_id=$target_class_id LIMIT 1");
        if ($chkMod && $chkMod->num_rows > 0) {
            $modIdVal = intval($srcQuiz['module_id']);
        }
    }
    $modVerVal = $conn->real_escape_string($srcQuiz['module_version'] ?? '1.0');
    $sq = intval($srcQuiz['shuffle_questions'] ?? 0);
    $sa = intval($srcQuiz['shuffle_answers'] ?? 0);
    $sm = intval($srcQuiz['shuffle_matching'] ?? 0);
    $stf = intval($srcQuiz['shuffle_tf'] ?? 0);
    $randStudent = intval($srcQuiz['randomize_student'] ?? 0);
    $grading_mode = $conn->real_escape_string($srcQuiz['grading_mode'] ?? 'exact');
    $ms_scoring_mode = $conn->real_escape_string($srcQuiz['multi_select_scoring_mode'] ?? 'partial_credit');
    $savedTargetTerm = function_exists('cenlearn_get_class_term')
        ? cenlearn_get_class_term($conn, $target_class_id)
        : ($srcQuiz['term'] ?? 'midterm');
    $term = $conn->real_escape_string($savedTargetTerm);

    $insRes = $conn->query("INSERT INTO quizzes (
        class_id, teacher_code, title, instructions, time_limit, start_date, due_date,
        shuffle_questions, shuffle_answers, shuffle_matching, shuffle_tf, randomize_student,
        module_id, module_version, grading_mode, multi_select_scoring_mode, term, is_active
    ) VALUES (
        $target_class_id, '$uc', '$t', '$ins', $tl, $sd, $dd,
        $sq, $sa, $sm, $stf, $randStudent,
        $modIdVal, '$modVerVal', '$grading_mode', '$ms_scoring_mode', '$term', 1
    )");

    if (!$insRes) {
        echo json_encode(['success' => false, 'msg' => 'Failed to create quiz for class: ' . $conn->error]);
        exit;
    }
    $new_quiz_id = $conn->insert_id;

    // Copy all questions from source quiz to new quiz
    $srcQuestionsQ = $conn->query("SELECT * FROM quiz_questions WHERE quiz_id=$quiz_id ORDER BY id ASC");
    $copiedQCount = 0;
    if ($srcQuestionsQ) {
        while ($qRow = $srcQuestionsQ->fetch_assoc()) {
            $quid = $conn->real_escape_string($qRow['question_uid']);
            $qt = $conn->real_escape_string($qRow['question_text']);
            $qtopic = $conn->real_escape_string($qRow['topic'] ?? 'General');
            $qtype = $conn->real_escape_string($qRow['question_type']);
            $optsData = $conn->real_escape_string($qRow['options_data'] ?? '[]');
            $corrIds = $conn->real_escape_string($qRow['correct_option_ids'] ?? '[]');
            $accept = $conn->real_escape_string($qRow['acceptable_answers'] ?? '[]');
            $matchPairs = $conn->real_escape_string($qRow['matching_pairs'] ?? '[]');
            $rubric = $conn->real_escape_string($qRow['rubric_json'] ?? '[]');
            $reqConc = $conn->real_escape_string($qRow['required_concepts'] ?? '[]');
            $truthVal = isset($qRow['truth_value']) && $qRow['truth_value'] !== null ? ($qRow['truth_value'] ? '1' : '0') : 'NULL';
            $incPhr = $conn->real_escape_string($qRow['incorrect_phrase'] ?? '');
            $corrRep = $conn->real_escape_string($qRow['correct_replacement'] ?? '');
            $legacyOpts = $conn->real_escape_string($qRow['options'] ?? '[]');
            $legacyCorr = $conn->real_escape_string($qRow['correct_answer'] ?? '');
            $pts = floatval($qRow['points'] ?? 1);
            $qModId = !empty($qRow['module_id']) ? intval($qRow['module_id']) : 'NULL';
            $qModVer = $conn->real_escape_string($qRow['module_version'] ?? '1.0');
            $expl = $conn->real_escape_string($qRow['explanation'] ?? '');

            $conn->query("INSERT INTO quiz_questions (
                quiz_id, question_uid, question_text, topic, question_type,
                options_data, correct_option_ids, acceptable_answers, matching_pairs,
                rubric_json, required_concepts, truth_value, incorrect_phrase, correct_replacement,
                options, correct_answer, points, module_id, module_version, explanation
            ) VALUES (
                $new_quiz_id, '$quid', '$qt', '$qtopic', '$qtype',
                '$optsData', '$corrIds', '$accept', '$matchPairs',
                '$rubric', '$reqConc', $truthVal, '$incPhr', '$corrRep',
                '$legacyOpts', '$legacyCorr', $pts, $qModId, '$qModVer', '$expl'
            )");
            $copiedQCount++;
        }
    }

    // Auto-create class_record_columns row for gradebook
    if ($term !== 'none' && $target_class_id > 0) {
        $qColTitle = $conn->real_escape_string($srcQuiz['title']);
        $isExam = (strpos($term, 'exam') !== false || $term === 'exam');
        $comp = $isExam ? 'exam' : 'written';
        $actualTerm = (strpos($term, 'final') !== false) ? 'final' : 'midterm';
        $colCheck = $conn->query("SELECT id FROM class_record_columns WHERE class_id=$target_class_id AND quiz_id=$new_quiz_id LIMIT 1");
        if (!$colCheck || $colCheck->num_rows === 0) {
            $totPts = 0;
            $ptQ = $conn->query("SELECT SUM(points) AS tp FROM quiz_questions WHERE quiz_id=$new_quiz_id");
            if ($ptQ && $ptRow = $ptQ->fetch_assoc()) $totPts = floatval($ptRow['tp'] ?? 0);
            if ($totPts <= 0) $totPts = 100;
            $conn->query("INSERT INTO class_record_columns (class_id, component, title, max_score, sort_order, term, quiz_id)
                          VALUES ($target_class_id, '$comp', '$qColTitle', $totPts, 99, '$actualTerm', $new_quiz_id)");
        } else {
            $col_id = intval($colCheck->fetch_assoc()['id']);
            $conn->query("UPDATE class_record_columns SET component='$comp', title='$qColTitle', term='$actualTerm' WHERE id=$col_id");
        }
    }

    echo json_encode([
        'success' => true,
        'msg' => "Quiz successfully added and assigned to '{$targetClass['class_name']}'!",
        'new_quiz_id' => $new_quiz_id
    ]);
    exit;
}

// ── Teacher / Dept Head: Regrade Module Essays ──────────────────────────────
if ($action === 'regrade_module_essays' && $_isTeacherRole) {
    $quiz_id = intval($_POST['quiz_id'] ?? 0);
    $qzQ = $conn->query("SELECT q.*, m.filename FROM quizzes q LEFT JOIN class_modules m ON q.module_id = m.id WHERE q.id=$quiz_id AND (q.teacher_code='$uc' OR '$role' IN ('ADMIN', 'SUPERADMIN', 'HEAD', 'DEPT_HEAD'))");
    if (!$qzQ || $qzQ->num_rows === 0) {
        echo json_encode(['success' => false, 'msg' => 'Quiz not found or unauthorized']);
        exit;
    }
    $quiz = $qzQ->fetch_assoc();
    $modText = "";
    if (!empty($quiz['module_id'])) {
        $maQ = $conn->query("SELECT extracted_text FROM class_material_analysis WHERE module_id=".intval($quiz['module_id']));
        if ($maQ && $maQ->num_rows > 0) $modText = $maQ->fetch_assoc()['extracted_text'] ?? '';
    }

    // Regrade all essay submissions for this quiz
    $qsQ = $conn->query("SELECT * FROM quiz_questions WHERE quiz_id=$quiz_id AND question_type='essay'");
    $essayQuestions = [];
    while ($qr = $qsQ->fetch_assoc()) $essayQuestions[$qr['id']] = $qr;

    $subsQ = $conn->query("SELECT * FROM quiz_submissions WHERE quiz_id=$quiz_id");
    $regradedCount = 0;
    while ($sub = $subsQ->fetch_assoc()) {
        $sCode = $sub['student_code'];
        $answers = json_decode($sub['answers'] ?? '{}', true) ?: [];
        $aiScores = json_decode($sub['ai_suggested_scores'] ?? '{}', true) ?: [];
        $rubricScoresMap = json_decode($sub['rubric_scores'] ?? '{}', true) ?: [];
        $feedbacksMap = json_decode($sub['essay_feedback'] ?? '{}', true) ?: [];

        foreach ($essayQuestions as $qId => $qRow) {
            $studentAns = $answers[$qId] ?? '';
            $reqC = json_decode($qRow['required_concepts'] ?? '[]', true) ?: [];
            $rub = json_decode($qRow['rubric_json'] ?? '[]', true) ?: [];
            $pts = floatval($qRow['points'] ?? 10);

            $eval = evaluateEssaySemantic($studentAns, $modText, $qRow['question_text'], $reqC, $rub, $pts);
            $aiScores[$qId] = $eval['score'];
            $rubricScoresMap[$qId] = $eval['rubric_scores'];
            $feedbacksMap[$qId] = $eval['feedback'];
        }

        $aiJson = $conn->real_escape_string(json_encode($aiScores));
        $rubJson = $conn->real_escape_string(json_encode($rubricScoresMap));
        $fbJson = $conn->real_escape_string(json_encode($feedbacksMap));
        $conn->query("UPDATE quiz_submissions SET
            ai_suggested_scores='$aiJson', rubric_scores='$rubJson', essay_feedback='$fbJson', module_version_used='{$quiz['module_version']}'
            WHERE quiz_id=$quiz_id AND student_code='$sCode'");
        $regradedCount++;
    }

    echo json_encode(['success' => true, 'msg' => "Successfully updated AI essay evaluations for $regradedCount student submissions."]);
    exit;
}

// ── Teacher / Dept Head: Override Essay Grade & Rubric ───────────────────────
if ($action === 'override_essay_grade' && $_isTeacherRole) {
    $quiz_id       = intval($_POST['quiz_id'] ?? $_GET['quiz_id'] ?? 0);
    $submission_id = intval($_POST['submission_id'] ?? $_GET['submission_id'] ?? 0);
    $student_code  = $conn->real_escape_string(trim($_POST['student_code'] ?? $_GET['student_code'] ?? ''));
    $question_id   = intval($_POST['question_id'] ?? $_GET['question_id'] ?? 0);
    $teacher_score = floatval($_POST['teacher_score'] ?? $_GET['teacher_score'] ?? 0);
    $feedback      = trim($_POST['teacher_feedback'] ?? $_GET['teacher_feedback'] ?? '');
    $rubric_scores = json_decode($_POST['rubric_scores'] ?? '{}', true) ?: [];

    if (!$question_id) {
        echo json_encode(['success' => false, 'msg' => 'Question ID is required']);
        exit;
    }

    $sub = null;
    if ($submission_id > 0) {
        $subQ = $conn->query("SELECT * FROM quiz_submissions WHERE id=$submission_id LIMIT 1");
        if ($subQ && $subQ->num_rows > 0) $sub = $subQ->fetch_assoc();
    }
    if (!$sub && $quiz_id > 0 && !empty($student_code)) {
        $subQ = $conn->query("SELECT * FROM quiz_submissions WHERE quiz_id=$quiz_id AND student_code='$student_code' LIMIT 1");
        if ($subQ && $subQ->num_rows > 0) $sub = $subQ->fetch_assoc();
    }

    if (!$sub) {
        echo json_encode(['success' => false, 'msg' => 'Submission not found']);
        exit;
    }

    $sub_id       = intval($sub['id']);
    $actualQuizId = intval($sub['quiz_id']);
    $actualScode  = $conn->real_escape_string($sub['student_code']);

    // Check question max points
    $qRow = $conn->query("SELECT points FROM quiz_questions WHERE id=$question_id LIMIT 1");
    $maxPts = ($qRow && $qRow->num_rows > 0) ? floatval($qRow->fetch_assoc()['points']) : 10;
    if ($teacher_score < 0) $teacher_score = 0;
    if ($teacher_score > $maxPts) $teacher_score = $maxPts;

    $overrides = json_decode($sub['teacher_overrides'] ?? '{}', true) ?: [];
    $feedbacks = json_decode($sub['teacher_feedback'] ?? '{}', true) ?: [];
    $allRubric = json_decode($sub['rubric_scores'] ?? '{}', true) ?: [];

    $overrides[$question_id] = $teacher_score;
    if ($feedback !== '') $feedbacks[$question_id] = $feedback;
    if (!empty($rubric_scores)) $allRubric[$question_id] = $rubric_scores;

    // Recalculate total submission score across all questions in the quiz
    $qsQ = $conn->query("SELECT * FROM quiz_questions WHERE quiz_id=$actualQuizId ORDER BY id ASC");
    $aiScores = json_decode($sub['ai_suggested_scores'] ?? '{}', true) ?: (json_decode($sub['essay_scores'] ?? '{}', true) ?: []);
    $answers  = json_decode($sub['answers'] ?? '{}', true) ?: [];
    $feedbacksMap = json_decode($sub['essay_feedback'] ?? '{}', true) ?: [];

    $totalEarned = 0.0;
    $totalPossible = 0.0;

    if ($qsQ) {
        while ($qr = $qsQ->fetch_assoc()) {
            $qPts = floatval($qr['points'] ?? 1);
            if ($qPts <= 0) $qPts = 1.0;
            $totalPossible += $qPts;

            $qid = intval($qr['id']);
            $rawGiven = $answers[$qid] ?? null;
            $evalRes = evaluateQuestionAuthoritative($qr, $rawGiven, '', $aiScores, $overrides, $allRubric, $feedbacksMap);
            $totalEarned += floatval($evalRes['earned_points']);
        }
    }

    $finalScore = round($totalEarned, 2);
    $ovJson = $conn->real_escape_string(json_encode($overrides));
    $tfJson = $conn->real_escape_string(json_encode($feedbacks));
    $rbJson = $conn->real_escape_string(json_encode($allRubric));

    $conn->query("UPDATE quiz_submissions SET
        score = $finalScore,
        final_score = $finalScore,
        total_points = $totalPossible,
        teacher_overrides = '$ovJson',
        teacher_feedback = '$tfJson',
        rubric_scores = '$rbJson'
        WHERE id = $sub_id");

    // Sync to class_record_scores
    $qzInfo = $conn->query("SELECT class_id FROM quizzes WHERE id=$actualQuizId LIMIT 1");
    $cId = $qzInfo && $qzInfo->num_rows > 0 ? intval($qzInfo->fetch_assoc()['class_id']) : 0;
    if ($cId > 0) {
        $syncQ = $conn->query("SELECT id, max_score FROM class_record_columns WHERE quiz_id=$actualQuizId AND class_id=$cId LIMIT 1");
        if ($syncQ && $syncQ->num_rows > 0) {
            $sRow = $syncQ->fetch_assoc();
            $colId = intval($sRow['id']);
            $maxScore = floatval($sRow['max_score']);
            $scaled = ($totalPossible > 0 && $maxScore > 0) ? round(($finalScore / $totalPossible) * $maxScore, 2) : $finalScore;
            $conn->query("INSERT INTO class_record_scores (column_id, class_id, student_code, score)
                          VALUES ($colId, $cId, '$actualScode', $scaled)
                          ON DUPLICATE KEY UPDATE score = $scaled");
        }
    }

    $pct = $totalPossible > 0 ? round(($finalScore / $totalPossible) * 100, 1) : 0;

    echo json_encode([
        'success'       => true,
        'msg'           => 'Teacher grade override saved successfully and synced to Class Record!',
        'teacher_score' => $teacher_score,
        'new_score'     => $finalScore,
        'total_points'  => $totalPossible,
        'percentage'    => $pct
    ]);
    exit;
}

// ── Student / Teacher: Get Questions (Seed-Based Stable Presentation) ───────
if ($action === 'get_questions') {
    $id = intval($_POST['quiz_id'] ?? 0);
    $qz = $conn->query("SELECT q.*, c.id AS cid FROM quizzes q LEFT JOIN classes c ON q.class_id=c.id WHERE q.id=$id");
    if (!$qz || $qz->num_rows === 0) { echo json_encode(['success' => false, 'msg' => 'Quiz not available']); exit; }
    $quiz = $qz->fetch_assoc();
    cenlearn_guard_practice_quiz($conn, $id, $user['user_code'], $role, true);

    $isTeacherOrAdmin = in_array($role, ['TEACHER', 'ADMIN', 'SUPERADMIN']) || strcasecmp($quiz['teacher_code'] ?? '', $uc) === 0;

    if (!$isTeacherOrAdmin) {
        if (empty($quiz['is_active'])) { echo json_encode(['success' => false, 'msg' => 'Quiz is currently inactive']); exit; }
        if (!empty($quiz['start_date']) && strtotime($quiz['start_date']) > time()) {
            echo json_encode(['success' => false, 'msg' => 'This quiz is scheduled to start on ' . date('M d, Y g:i A', strtotime($quiz['start_date']))]);
            exit;
        }

        // Check if student has an active retake permission granted by teacher / dept head
        $hasRetakePermission = false;
        $retakeChk = $conn->query("SELECT id FROM quiz_retake_permissions WHERE quiz_id=$id AND student_code='$uc' AND is_used=0 LIMIT 1");
        if ($retakeChk && $retakeChk->num_rows > 0) {
            $hasRetakePermission = true;
        }

        // If quiz is expired, block unless retake permission is granted
        if (!empty($quiz['due_date']) && strtotime($quiz['due_date']) < time()) {
            if (!$hasRetakePermission) {
                echo json_encode(['success' => false, 'msg' => 'This quiz has expired and submissions are closed.']);
                exit;
            }
        }

        // If retake is granted, allow them to proceed fresh (do not block by old submission)
        if (!$hasRetakePermission) {
            $done = $conn->query("
                SELECT s.score, s.total_points 
                FROM quiz_submissions s 
                JOIN quizzes q2 ON s.quiz_id = q2.id 
                WHERE s.student_code='$uc' 
                  AND (s.quiz_id=$id OR (q2.title='".addslashes($quiz['title'])."' AND q2.teacher_code='".addslashes($quiz['teacher_code'])."' AND q2.term='".addslashes($quiz['term'])."'))
                LIMIT 1
            ");
            if ($done && $done->num_rows > 0) {
                $sub = $done->fetch_assoc();
                echo json_encode([
                    'success' => true,
                    'already_submitted' => true,
                    'msg' => 'Already submitted',
                    'score' => floatval($sub['score']),
                    'total' => intval($sub['total_points']),
                    'quiz' => ['title' => $quiz['title'], 'time_limit' => $quiz['time_limit'], 'instructions' => $quiz['instructions']]
                ]);
                exit;
            }
        }
    }

    // ── Attempt & Seed-Based Stable Shuffle Retrieval ────────────────────────
    $remaining_seconds = null;
    $current_tab_switches = 0;
    $saved_answers = new stdClass();
    $stored_question_order = null;
    $stored_options_order  = null;

    if (!$isTeacherOrAdmin) {
        $attQ = $conn->query("SELECT * FROM quiz_attempts WHERE quiz_id=$id AND student_code='$uc' AND status='in_progress' ORDER BY id DESC LIMIT 1");
        if ($attQ && $attQ->num_rows > 0) {
            $attempt = $attQ->fetch_assoc();
            $attempt_id = intval($attempt['id']);
            $shuffle_seed = intval($attempt['shuffle_seed'] ?? 0);
            $stored_question_order = json_decode($attempt['question_order'] ?? '[]', true);
            $stored_options_order  = json_decode($attempt['options_order'] ?? '{}', true);

            $started_time = strtotime($attempt['started_at'] ?? $attempt['start_time'] ?? 'now');
            $last_hb = !empty($attempt['last_heartbeat']) ? strtotime($attempt['last_heartbeat']) : $started_time;
            $now = time();
            $disconnect_gap = $now - $last_hb;
            $total_paused = intval($attempt['total_paused_seconds'] ?? 0);

            if ($disconnect_gap > 15) {
                $max_grace_pause = 900;
                $total_paused += min($max_grace_pause, $disconnect_gap);
            }

            $current_tab_switches = intval($attempt['tab_switches'] ?? 0);
            $total_wall_seconds = $now - $started_time;
            $active_elapsed_seconds = max(0, $total_wall_seconds - $total_paused);
            $time_limit_mins = intval($quiz['time_limit'] ?? 0);

            if ($time_limit_mins > 0) {
                $total_limit_secs = $time_limit_mins * 60;
                $remaining_seconds = max(0, $total_limit_secs - $active_elapsed_seconds);
            }

            $conn->query("UPDATE quiz_attempts SET last_heartbeat=NOW(), total_paused_seconds=$total_paused WHERE id=$attempt_id");
            $saved_answers = json_decode($attempt['answers'] ?? '{}') ?: new stdClass();
        } else {
            // New Student Attempt: Generate seed & store deterministic layout
            $shuffle_seed = mt_rand(100000, 999999);
            $time_limit_mins = intval($quiz['time_limit'] ?? 0);
            $remaining_seconds = $time_limit_mins > 0 ? ($time_limit_mins * 60) : null;
            $current_tab_switches = 0;
            $saved_answers = new stdClass();

            $conn->query("INSERT INTO quiz_attempts (
                quiz_id, student_code, started_at, last_heartbeat, total_paused_seconds,
                tab_switches, status, shuffle_seed
            ) VALUES (
                $id, '$uc', NOW(), NOW(), 0, 0, 'in_progress', $shuffle_seed
            )");
            $attempt_id = $conn->insert_id;
        }
    } else {
        $shuffle_seed = 123456;
    }

    // Load questions from database
    $qsQ = $conn->query("SELECT * FROM quiz_questions WHERE quiz_id=$id ORDER BY id ASC");
    $rawQuestionsMap = [];
    $rawQuestionIds = [];

    while ($r = $qsQ->fetch_assoc()) {
        $qId = intval($r['id']);
        $rawQuestionIds[] = $qId;

        $optsData = json_decode($r['options_data'] ?? '[]', true) ?: [];
        if (empty($optsData)) {
            $legacyOpts = json_decode($r['options'] ?? '[]', true);
            if (!is_array($legacyOpts) && !empty($r['options'])) {
                $legacyOpts = (strpos($r['options'], ',') !== false) ? array_map('trim', explode(',', $r['options'])) : [$r['options']];
            }
            if (is_array($legacyOpts)) {
                foreach ($legacyOpts as $k => $oText) {
                    $optsData[] = [
                        'id'   => sprintf("opt-%d-%02d", $qId, $k + 1),
                        'text' => trim(preg_replace('/^[a-zA-Z0-9][\.\)\:\-\s]+/u', '', trim((string)$oText)))
                    ];
                }
            }
        }

        $r['options_data'] = $optsData;
        $r['matching_pairs'] = json_decode($r['matching_pairs'] ?? '[]', true) ?: [];
        $r['rubric_json'] = json_decode($r['rubric_json'] ?? '[]', true) ?: [];
        $r['required_concepts'] = json_decode($r['required_concepts'] ?? '[]', true) ?: [];
        $rawQuestionsMap[$qId] = $r;
    }

    // Deterministic Question & Option Shuffling
    $doShuffleQ = intval($quiz['shuffle_questions'] ?? 0) === 1 || intval($quiz['randomize_student'] ?? 0) === 1;
    $doShuffleA = (isset($quiz['shuffle_answers']) && intval($quiz['shuffle_answers']) === 0) ? false : true;
    $doShuffleM = (isset($quiz['shuffle_matching']) && intval($quiz['shuffle_matching']) === 0) ? false : true;
    $doShuffleTF= intval($quiz['shuffle_tf'] ?? 0) === 1;

    $orderedQIds = $rawQuestionIds;
    if ($stored_question_order && is_array($stored_question_order) && !empty($stored_question_order)) {
        $orderedQIds = $stored_question_order;
    } elseif ($doShuffleQ && !$isTeacherOrAdmin) {
        deterministicArrayShuffle($orderedQIds, $shuffle_seed);
    }

    $finalQuestions = [];
    $newOptionsOrder = [];

    foreach ($orderedQIds as $qId) {
        if (!isset($rawQuestionsMap[$qId])) continue;
        $q = $rawQuestionsMap[$qId];
        $type = strtolower(trim($q['question_type'] ?? 'multiple_choice'));

        $optsData = $q['options_data'] ?? [];
        if ($stored_options_order && isset($stored_options_order[$qId])) {
            $optIdMap = [];
            foreach ($optsData as $od) $optIdMap[$od['id']] = $od;
            $reorderedOpts = [];
            foreach ($stored_options_order[$qId] as $savedOptId) {
                if (isset($optIdMap[$savedOptId])) $reorderedOpts[] = $optIdMap[$savedOptId];
            }
            $optsData = !empty($reorderedOpts) ? $reorderedOpts : $optsData;
        } elseif ($doShuffleA && in_array($type, ['multiple_choice', 'multi_select']) && !$isTeacherOrAdmin) {
            deterministicArrayShuffle($optsData, $shuffle_seed + $qId);
        }

        $newOptionsOrder[$qId] = array_column($optsData, 'id');

        // Matching Column B shuffling
        $matchingPairs = $q['matching_pairs'] ?? [];
        $colBCandidates = [];
        foreach ($matchingPairs as $mp) {
            $colBCandidates[] = [
                'target_id'   => $mp['col_b_id'] ?? ($mp['target_id'] ?? ''),
                'target_text' => $mp['col_b_text'] ?? ($mp['target_text'] ?? '')
            ];
        }
        if ($doShuffleM && !$isTeacherOrAdmin) {
            deterministicArrayShuffle($colBCandidates, $shuffle_seed + $qId + 99);
        }

        $itemPayload = [
            'id'                  => $qId,
            'question_uid'        => $q['question_uid'] ?: sprintf("Q-%03d", $qId),
            'question_text'       => $q['question_text'],
            'topic'               => $q['topic'] ?: 'General',
            'question_type'       => $type,
            'points'              => floatval($q['points'] ?? 1),
            'options_data'        => $optsData,
            'matching_candidates' => $colBCandidates,
            'matching_pairs'      => $matchingPairs,
            'rubric'              => $q['rubric_json'],
            'required_concepts'   => $q['required_concepts']
        ];

        // Include answer key ONLY for teachers/admins
        if ($isTeacherOrAdmin) {
            $itemPayload['correct_option_ids'] = json_decode($q['correct_option_ids'] ?? '[]', true);
            $itemPayload['truth_value']        = $q['truth_value'];
            $itemPayload['incorrect_phrase']   = $q['incorrect_phrase'];
            $itemPayload['correct_replacement']= $q['correct_replacement'];
            $itemPayload['acceptable_answers'] = json_decode($q['acceptable_answers'] ?? '[]', true);
            $itemPayload['correct_answer']     = $q['correct_answer'];
        }

        $finalQuestions[] = $itemPayload;
    }

    // Persist seeded orders to attempt row
    if (!$isTeacherOrAdmin && !empty($attempt_id) && empty($stored_question_order)) {
        $qOrderJson = $conn->real_escape_string(json_encode($orderedQIds));
        $optOrderJson = $conn->real_escape_string(json_encode($newOptionsOrder));
        $conn->query("UPDATE quiz_attempts SET question_order='$qOrderJson', options_order='$optOrderJson' WHERE id=$attempt_id");
    }

    echo json_encode([
        'success'           => true,
        'quiz'              => [
            'title'                      => $quiz['title'],
            'time_limit'                 => $quiz['time_limit'],
            'instructions'               => $quiz['instructions'],
            'due_date'                   => $quiz['due_date'],
            'multi_select_scoring_mode'  => $quiz['multi_select_scoring_mode'] ?? 'partial_credit'
        ],
        'questions'         => $finalQuestions,
        'remaining_seconds' => $remaining_seconds,
        'tab_switches'      => $current_tab_switches,
        'saved_answers'     => $saved_answers
    ]);
    exit;
}

// ── Student: Save Draft Answers & Heartbeat ─────────────────────────────────
if ($action === 'heartbeat' || $action === 'save_draft') {
    $quiz_id = intval($_POST['quiz_id'] ?? 0);
    $answers = isset($_POST['answers']) ? json_decode($_POST['answers'], true) : null;
    if ($answers !== null) {
        $ans_json = $conn->real_escape_string(json_encode($answers));
        $conn->query("UPDATE quiz_attempts SET answers='$ans_json', last_heartbeat=NOW() WHERE quiz_id=$quiz_id AND student_code='$uc' AND status='in_progress'");
    } else {
        $conn->query("UPDATE quiz_attempts SET last_heartbeat=NOW() WHERE quiz_id=$quiz_id AND student_code='$uc' AND status='in_progress'");
    }
    echo json_encode(['success' => true]);
    exit;
}

// ── Student: Log Tab & Anti-Cheat Violation ─────────────────────────────────
if ($action === 'log_violation') {
    $quiz_id = intval($_POST['quiz_id'] ?? 0);
    $type = trim($_POST['type'] ?? 'tab_switch');
    $typeEsc = $conn->real_escape_string(substr(preg_replace('/[^a-zA-Z0-9_\-]/', '', $type) ?: 'tab_switch', 0, 64));
    $reasonRaw = trim($_POST['reason'] ?? '');
    if ($reasonRaw === '') {
        $reasonRaw = cenlearn_quiz_proctor_default_reason($typeEsc);
    }
    $reasonEsc = $conn->real_escape_string(mb_substr($reasonRaw, 0, 2000));
    if ($type === 'fullscreen_exit') {
        $conn->query("UPDATE quiz_attempts SET fullscreen_exits = fullscreen_exits + 1 WHERE quiz_id=$quiz_id AND student_code='$uc' AND status='in_progress'");
    } else {
        $conn->query("UPDATE quiz_attempts SET tab_switches = tab_switches + 1 WHERE quiz_id=$quiz_id AND student_code='$uc' AND status='in_progress'");
    }
    if ($quiz_id > 0) {
        @$conn->query("CREATE TABLE IF NOT EXISTS `quiz_proctor_logs` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `quiz_id` int(11) NOT NULL,
            `student_code` varchar(50) NOT NULL,
            `violation_type` varchar(64) NOT NULL DEFAULT 'tab_switch',
            `reason` text DEFAULT NULL,
            `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_quiz_proctor_student` (`quiz_id`, `student_code`, `created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $conn->query("INSERT INTO quiz_proctor_logs (quiz_id, student_code, violation_type, reason)
                      VALUES ($quiz_id, '$uc', '$typeEsc', '$reasonEsc')");
    }
    $chk = $conn->query("SELECT tab_switches, fullscreen_exits FROM quiz_attempts WHERE quiz_id=$quiz_id AND student_code='$uc' AND status='in_progress' ORDER BY id DESC LIMIT 1");
    $sw = 0; $fs = 0;
    if ($chk && $chk->num_rows > 0) {
        $row = $chk->fetch_assoc();
        $sw = intval($row['tab_switches'] ?? 0);
        $fs = intval($row['fullscreen_exits'] ?? 0);
    }
    $totalViolations = $sw + $fs;
    echo json_encode([
        'success'          => true,
        'tab_switches'     => $sw,
        'fullscreen_exits' => $fs,
        'total_violations' => $totalViolations,
        'limit_reached'    => ($totalViolations >= 3 || $sw >= 3 || $fs >= 3)
    ]);
    exit;
}

// ── Student: Authoritative Server-Side Quiz Submission & Grading ────────────
if ($action === 'submit') {
    $quiz_id = intval($_POST['quiz_id'] ?? 0);
    $answers = json_decode($_POST['answers'] ?? '{}', true) ?: [];

    $hasRetakePermission = false;
    $retakeChk = $conn->query("SELECT id FROM quiz_retake_permissions WHERE quiz_id=$quiz_id AND student_code='$uc' AND is_used=0 LIMIT 1");
    if ($retakeChk && $retakeChk->num_rows > 0) {
        $hasRetakePermission = true;
    }

    $chk = $conn->query("SELECT id FROM quiz_submissions WHERE quiz_id=$quiz_id AND student_code='$uc'");
    if ($chk && $chk->num_rows > 0 && !$hasRetakePermission) {
        echo json_encode(['success' => false, 'msg' => 'Already submitted']);
        exit;
    }

    $qz = $conn->query("SELECT * FROM quizzes WHERE id=$quiz_id");
    if (!$qz || $qz->num_rows === 0) { echo json_encode(['success' => false, 'msg' => 'Quiz not found']); exit; }
    $quiz = $qz->fetch_assoc();
    cenlearn_guard_practice_quiz($conn, $quiz_id, $user['user_code'], $role, true);
    $class_id = intval($quiz['class_id'] ?? 0);
    $msScoringMode = $quiz['multi_select_scoring_mode'] ?? 'partial_credit';
    $isTeacherOrAdmin = $_isTeacherRole || strcasecmp($quiz['teacher_code'] ?? '', $uc) === 0;

    if (!$isTeacherOrAdmin) {
        if (empty($quiz['is_active'])) {
            echo json_encode(['success' => false, 'msg' => 'Quiz is currently inactive']);
            exit;
        }
        if (!empty($quiz['due_date']) && strtotime($quiz['due_date']) < time()) {
            if (!$hasRetakePermission) {
                echo json_encode(['success' => false, 'msg' => 'This quiz has expired and submissions are closed.']);
                exit;
            }
        }
    }

    // Fetch module text for essay evaluation
    $modText = "";
    $defaultTopic = "";
    if (!empty($quiz['module_id'])) {
        $maQ = $conn->query("SELECT extracted_text FROM class_material_analysis WHERE module_id=".intval($quiz['module_id']));
        if ($maQ && $maQ->num_rows > 0) $modText = $maQ->fetch_assoc()['extracted_text'] ?? '';

        $mLookup = $conn->query("SELECT title, topic FROM class_modules WHERE id=" . intval($quiz['module_id']) . " AND class_id = $class_id LIMIT 1");
        if ($mLookup && ($mRow = $mLookup->fetch_assoc())) {
            $mTopic = trim($mRow['topic'] ?? '');
            if (!empty($mTopic) && strtolower($mTopic) !== 'general') {
                $defaultTopic = $mTopic;
            } elseif (!empty($mRow['title'])) {
                $cleanMTitle = preg_replace('/[_\-]+/i', ' ', preg_replace('/\.[a-z0-9]+$/i', '', $mRow['title']));
                $defaultTopic = ucwords(strtolower(trim($cleanMTitle))) . " Core Principles";
            }
        }
    }

    if (empty($defaultTopic)) {
        $qTitleClean = trim($quiz['title'] ?? '');
        if (!empty($qTitleClean) && strtolower($qTitleClean) !== 'quiz') {
            $defaultTopic = $qTitleClean;
        } else {
            $clsLookup = $conn->query("SELECT subject, class_name FROM classes WHERE id=$class_id LIMIT 1");
            if ($clsLookup && ($cRow = $clsLookup->fetch_assoc())) {
                $defaultTopic = (!empty($cRow['subject']) ? $cRow['subject'] : $cRow['class_name']) . " Core Concepts";
            } else {
                $defaultTopic = function_exists('cenlearn_resolve_specific_topic') ? cenlearn_resolve_specific_topic('', $class_id, $conn) : 'Core Concepts';
            }
        }
    }

    // Grade all 8 question types authoritatively
    $qsQ = $conn->query("SELECT * FROM quiz_questions WHERE quiz_id=$quiz_id ORDER BY id ASC");
    $totalEarned = 0.0;
    $totalPossible = 0.0;
    $topicScores = [];
    $aiSuggestedScores = [];
    $rubricScoresMap   = [];
    $essayFeedbacksMap = [];

    while ($q = $qsQ->fetch_assoc()) {
        $qId = intval($q['id']);
        $pts = floatval($q['points'] ?? 1);
        if ($pts <= 0) $pts = 1.0;
        $totalPossible += $pts;

        $type = strtolower(trim($q['question_type'] ?? 'multiple_choice'));
        $rawTopic = trim($q['topic'] ?? '');
        if (empty($rawTopic) || strtolower($rawTopic) === 'general') {
            $rawTopic = $defaultTopic;
        }
        $topic = $rawTopic;
        $given = $answers[$qId] ?? null;

        $eval = evaluateQuestionAuthoritative($q, $given, $modText);
        $qEarned = floatval($eval['earned_points']);
        $totalEarned += $qEarned;

        $aiSuggestedScores[$qId] = $eval['ai_score'];
        $essayFeedbacksMap[$qId] = $eval['ai_feedback'];
        if (!empty($eval['rubric_scores'])) {
            $rubricScoresMap[$qId] = $eval['rubric_scores'];
        }

        if (!isset($topicScores[$topic])) $topicScores[$topic] = ['earned' => 0.0, 'available' => 0.0];
        $topicScores[$topic]['earned'] += $qEarned;
        $topicScores[$topic]['available'] += $pts;
    }


    $finalScore = round($totalEarned, 2);
    $ansJson = $conn->real_escape_string(json_encode($answers));
    $aiScoresJson = $conn->real_escape_string(json_encode($aiSuggestedScores));
    $rubricJson = $conn->real_escape_string(json_encode($rubricScoresMap));
    $feedbackJson = $conn->real_escape_string(json_encode($essayFeedbacksMap));
    $tabSw = intval($_POST['tab_switches'] ?? 0);
    $fsEx = intval($_POST['fullscreen_exits'] ?? 0);
    $modVerVal = $conn->real_escape_string($quiz['module_version'] ?? '1.0');

    // Update submission
    $subIns = $conn->query("INSERT INTO quiz_submissions (
        quiz_id, student_code, answers, score, final_score, total_points, submitted_at,
        tab_switches, fullscreen_exits, essay_scores, ai_suggested_scores,
        rubric_scores, essay_feedback, module_version_used
    ) VALUES (
        $quiz_id, '$uc', '$ansJson', $finalScore, $finalScore, $totalPossible, NOW(),
        $tabSw, $fsEx, '$aiScoresJson', '$aiScoresJson',
        '$rubricJson', '$feedbackJson', '$modVerVal'
    ) ON DUPLICATE KEY UPDATE
        score = $finalScore, final_score = $finalScore, answers = '$ansJson', ai_suggested_scores = '$aiScoresJson',
        rubric_scores = '$rubricJson', essay_feedback = '$feedbackJson', tab_switches = $tabSw, submitted_at = NOW()");

    if(!$subIns){
        // Robust fallback with minimal essential columns
        $conn->query("INSERT INTO quiz_submissions (
            quiz_id, student_code, answers, score, final_score, total_points, submitted_at, tab_switches, fullscreen_exits
        ) VALUES (
            $quiz_id, '$uc', '$ansJson', $finalScore, $finalScore, $totalPossible, NOW(), $tabSw, $fsEx
        ) ON DUPLICATE KEY UPDATE score = $finalScore, final_score = $finalScore, answers = '$ansJson'");
    }

    $conn->query("UPDATE quiz_attempts SET status='submitted', tab_switches=$tabSw WHERE quiz_id=$quiz_id AND student_code='$uc' AND status='in_progress'");
    $conn->query("UPDATE quiz_retake_permissions SET is_used=1, used_at=NOW() WHERE quiz_id=$quiz_id AND student_code='$uc'");

    // Update topic performance table and sync teacher recommendations
    foreach ($topicScores as $tName => $tData) {
        $tEarned = floatval($tData['earned']);
        $tAvail  = floatval($tData['available']);
        $escTopic = $conn->real_escape_string($tName);
        $conn->query("INSERT INTO topic_performance (
            class_id, student_code, topic, total_points_earned, total_points_available, attempts, last_attempt
        ) VALUES (
            $class_id, '$uc', '$escTopic', $tEarned, $tAvail, 1, NOW()
        ) ON DUPLICATE KEY UPDATE
            total_points_earned = total_points_earned + $tEarned,
            total_points_available = total_points_available + $tAvail,
            attempts = attempts + 1,
            last_attempt = NOW()");

        // Record or refresh teacher decision support recommendations
        $tScorePct = ($tAvail > 0) ? round(($tEarned / $tAvail) * 100, 1) : 0.0;
        $predPri = ($tScorePct < 50) ? 'High' : (($tScorePct < 75) ? 'Medium' : 'Low');
        $predNeed = ($predPri === 'High') ? 'Remediation' : (($predPri === 'Medium') ? 'Needs reinforcement' : 'Needs enrichment');
        $predHrs = ($predPri === 'High') ? 3.5 : (($predPri === 'Medium') ? 2.5 : 1.5);
        $predDays = ($predPri === 'High') ? 5 : (($predPri === 'Medium') ? 4 : 3);
        $conn->query("INSERT INTO teacher_study_recommendations (
            class_id, student_code, topic, predicted_priority, predicted_learning_need,
            predicted_hours, predicted_days, teacher_action, created_at
        ) VALUES (
            $class_id, '$uc', '$escTopic', '$predPri', '$predNeed',
            $predHrs, $predDays, 'approved', NOW()
        ) ON DUPLICATE KEY UPDATE
            predicted_priority = '$predPri',
            predicted_learning_need = '$predNeed',
            predicted_hours = $predHrs,
            predicted_days = $predDays");
    }

    // Auto-sync into class_record_scores
    $syncQ = $conn->query("SELECT col.id, col.max_score FROM class_record_columns col
                           WHERE col.quiz_id = $quiz_id AND col.class_id = $class_id LIMIT 1");
    if ($syncQ && $syncQ->num_rows > 0) {
        $colRow = $syncQ->fetch_assoc();
        $col_id = intval($colRow['id']);
        $maxScore = floatval($colRow['max_score']);
        $scaledScore = ($totalPossible > 0 && $maxScore > 0) ? round(($finalScore / $totalPossible) * $maxScore, 2) : $finalScore;
        $conn->query("INSERT INTO class_record_scores (column_id, class_id, student_code, score)
                      VALUES ($col_id, $class_id, '$uc', $scaledScore)
                      ON DUPLICATE KEY UPDATE score = $scaledScore");
    }

    $practiceIns = (string)($quiz['instructions'] ?? '');
    if (strpos($practiceIns, 'cenlearn-study-plan ') === 0 && $totalPossible > 0) {
        $actQ = $conn->query("SELECT study_plan_id FROM study_plan_activities WHERE quiz_id = $quiz_id AND activity_type = 'REASSESSMENT' ORDER BY id DESC LIMIT 1");
        if ($actQ && ($actRow = $actQ->fetch_assoc()) && intval($actRow['study_plan_id']) > 0) {
            $postPct = round(($finalScore / $totalPossible) * 100.0, 2);
            if (function_exists('cenlearn_record_study_plan_outcome')) {
                cenlearn_record_study_plan_outcome($conn, intval($actRow['study_plan_id']), $postPct);
            }
        }
    }

    // Archive previous study plan to history and activate the new study plan & learning recommendation
    if (function_exists('cenlearn_archive_and_refresh_study_plan')) {
        cenlearn_archive_and_refresh_study_plan($conn, $class_id, $uc, $quiz_id, $finalScore, $totalPossible);
    }

    $isReleased = intval($quiz['scores_released'] ?? 0);
    echo json_encode([
        'success'         => true,
        'score'           => $finalScore,
        'total'           => $totalPossible,
        'scores_released' => $isReleased,
        'msg'             => "Score: $finalScore / $totalPossible"
    ]);
    exit;
}

// ── Teacher / Dept Head: Delete Quiz ────────────────────────────────────────
if ($action === 'delete' && $_isTeacherRole) {
    $rawIds = trim($_POST['id'] ?? '0');
    $idArr = array_map('intval', explode(',', $rawIds));
    $cleanIds = implode(',', array_filter($idArr));
    if (!$cleanIds) { echo json_encode(['success' => false, 'msg' => 'Invalid quiz ID']); exit; }

    $teacherCheck = ($role === 'TEACHER') ? " AND teacher_code='$uc'" : "";

    // 1. Identify valid quizzes to delete under teacher/admin authorization
    $matchedQuizzes = [];
    $mqQ = $conn->query("SELECT id, title, class_id FROM quizzes WHERE id IN ($cleanIds) $teacherCheck");
    if ($mqQ) {
        while ($mqRow = $mqQ->fetch_assoc()) {
            $matchedQuizzes[] = $mqRow;
        }
    }
    if (empty($matchedQuizzes)) {
        echo json_encode(['success' => false, 'msg' => 'No matching quizzes found or unauthorized.']);
        exit;
    }
    $verifiedIds = array_column($matchedQuizzes, 'id');
    $cleanVerifiedIds = implode(',', $verifiedIds);

    // 2. Automatically erase study plans and learning recommendations tied to this quiz
    $planIds = [];
    // A. Direct quiz_id in study_plan_records
    $p1Q = $conn->query("SELECT id FROM study_plan_records WHERE quiz_id IN ($cleanVerifiedIds)");
    if ($p1Q) {
        while ($r = $p1Q->fetch_assoc()) $planIds[] = intval($r['id']);
    }
    // B. Activities referencing this quiz
    $p2Q = $conn->query("SELECT DISTINCT study_plan_id FROM study_plan_activities WHERE quiz_id IN ($cleanVerifiedIds)");
    if ($p2Q) {
        while ($r = $p2Q->fetch_assoc()) $planIds[] = intval($r['study_plan_id']);
    }
    // C. Reassessment activities pointing to practice quizzes of this source quiz
    $p3Q = $conn->query("
        SELECT DISTINCT spa.study_plan_id 
        FROM study_plan_activities spa
        JOIN quizzes pq ON spa.quiz_id = pq.id
        WHERE pq.instructions LIKE 'cenlearn-study-plan%'
          AND pq.instructions REGEXP 'source=($cleanVerifiedIds)([[:space:]]|$)'
    ");
    if ($p3Q) {
        while ($r = $p3Q->fetch_assoc()) $planIds[] = intval($r['study_plan_id']);
    }

    $planIds = array_unique(array_filter($planIds));
    if (!empty($planIds)) {
        $pIdList = implode(',', $planIds);
        $conn->query("DELETE FROM study_plan_outcomes WHERE study_plan_id IN ($pIdList)");
        $conn->query("DELETE FROM study_plan_activities WHERE study_plan_id IN ($pIdList)");
        $conn->query("DELETE FROM teacher_study_recommendations WHERE study_plan_id IN ($pIdList)");
        $conn->query("DELETE FROM study_plan_records WHERE id IN ($pIdList)");
    }
    $conn->query("DELETE FROM study_plan_activities WHERE quiz_id IN ($cleanVerifiedIds)");
    $conn->query("DELETE FROM study_plan_records WHERE quiz_id IN ($cleanVerifiedIds)");

    // 3. Automatically delete generated practice quizzes for these quizzes
    $conn->query("DELETE FROM quizzes WHERE instructions LIKE 'cenlearn-study-plan%' AND instructions REGEXP 'source=($cleanVerifiedIds)([[:space:]]|$)'");

    // 4. Automatically purge snapshots in student_study_plan_history for these quizzes
    foreach ($verifiedIds as $qid) {
        $qid = intval($qid);
        if ($qid <= 0) continue;
        $conn->query("DELETE FROM student_study_plan_history WHERE topic_plans_json LIKE '%\"quiz_id\":$qid%' OR topic_plans_json LIKE '%\"quiz_id\": $qid%'");
    }

    // 5. Standard quiz records deletion
    $conn->query("DELETE FROM quiz_questions WHERE quiz_id IN ($cleanVerifiedIds)");
    $conn->query("DELETE FROM quiz_submissions WHERE quiz_id IN ($cleanVerifiedIds)");
    $conn->query("DELETE FROM quiz_attempts WHERE quiz_id IN ($cleanVerifiedIds)");
    $conn->query("DELETE FROM class_record_scores WHERE column_id IN (SELECT id FROM class_record_columns WHERE quiz_id IN ($cleanVerifiedIds))");
    $conn->query("DELETE FROM class_record_columns WHERE quiz_id IN ($cleanVerifiedIds)");
    $conn->query("DELETE FROM quizzes WHERE id IN ($cleanVerifiedIds) $teacherCheck");
    echo json_encode(['success' => true]);
    exit;
}

// ── Teacher / Dept Head: Toggle active ──────────────────────────────────────
if ($action === 'toggle' && $_isTeacherRole) {
    $rawIds = trim($_POST['id'] ?? '0');
    $val = intval($_POST['is_active'] ?? 0);
    $idArr = array_map('intval', explode(',', $rawIds));
    $cleanIds = implode(',', array_filter($idArr));
    if (!$cleanIds) { echo json_encode(['success' => false, 'msg' => 'Invalid quiz ID']); exit; }

    $teacherCheck = in_array($role, ['ADMIN', 'SUPERADMIN', 'HEAD', 'DEPT_HEAD']) ? "" : " AND teacher_code='$uc'";
    $conn->query("UPDATE quizzes SET is_active=$val WHERE id IN ($cleanIds) $teacherCheck");
    echo json_encode(['success' => true]);
    exit;
}

// ── Teacher / Dept Head: Release / Unrelease All Quiz Scores ─────────────────
if ($action === 'release_all_scores' && $_isTeacherRole) {
    $rawQuizId = trim($_POST['quiz_id'] ?? '0');
    $idArr = array_map('intval', explode(',', $rawQuizId));
    $cleanIds = implode(',', array_filter($idArr));
    if (!$cleanIds) { echo json_encode(['success' => false, 'msg' => 'Quiz ID required']); exit; }

    $teacherCheck = ($role === 'TEACHER') ? " AND teacher_code = '$uc'" : "";
    $conn->query("UPDATE quizzes SET scores_released = 1 WHERE id IN ($cleanIds) $teacherCheck");
    $conn->query("UPDATE quiz_submissions SET is_released = 1, released_at = NOW() WHERE quiz_id IN ($cleanIds)");
    echo json_encode(['success' => true, 'msg' => 'All quiz scores and AI feedbacks have been verified and released to students!']);
    exit;
}

if ($action === 'unrelease_all_scores' && $_isTeacherRole) {
    $rawQuizId = trim($_POST['quiz_id'] ?? '0');
    $idArr = array_map('intval', explode(',', $rawQuizId));
    $cleanIds = implode(',', array_filter($idArr));
    if (!$cleanIds) { echo json_encode(['success' => false, 'msg' => 'Quiz ID required']); exit; }

    $teacherCheck = ($role === 'TEACHER') ? " AND teacher_code = '$uc'" : "";
    $conn->query("UPDATE quizzes SET scores_released = 0 WHERE id IN ($cleanIds) $teacherCheck");
    $conn->query("UPDATE quiz_submissions SET is_released = 0, released_at = NULL WHERE quiz_id IN ($cleanIds)");
    echo json_encode(['success' => true, 'msg' => 'Quiz scores have been hidden from students.']);
    exit;
}

// ── Teacher / Dept Head: Release Score to a Single Student ───────────────────
if ($action === 'release_student_score' && $_isTeacherRole) {
    $rawQuizId    = trim($_POST['quiz_id'] ?? '0');
    $idArr        = array_map('intval', explode(',', $rawQuizId));
    $cleanIds     = implode(',', array_filter($idArr));
    $student_code = $conn->real_escape_string(trim($_POST['student_code'] ?? ''));
    if (!$cleanIds || !$student_code) { echo json_encode(['success' => false, 'msg' => 'Quiz ID and Student Code required']); exit; }

    $conn->query("UPDATE quiz_submissions SET is_released = 1, released_at = NOW() WHERE quiz_id IN ($cleanIds) AND student_code = '$student_code'");
    echo json_encode(['success' => true, 'msg' => 'Score and AI feedback verified and sent to student!']);
    exit;
}

// ── Teacher / Admin: Get Submissions for a Quiz ─────────────────────────────
if ($action === 'get_submissions') {
    $rawQuizId = trim($_POST['quiz_id'] ?? $_GET['quiz_id'] ?? '0');
    $idArr = array_map('intval', explode(',', $rawQuizId));
    $cleanIds = implode(',', array_filter($idArr));
    if (!$cleanIds) $cleanIds = '0';

    $qz = $conn->query("SELECT q.id, q.title, q.class_id, q.teacher_code, COALESCE(q.scores_released, 0) AS scores_released FROM quizzes q WHERE q.id IN ($cleanIds) LIMIT 1");
    if (!$qz || $qz->num_rows === 0) {
        echo json_encode(['success' => false, 'msg' => 'Quiz not found']);
        exit;
    }
    $quiz = $qz->fetch_assoc();
    cenlearn_guard_practice_quiz($conn, intval($quiz['id']), $user['user_code'], $role, false);

    $subsQ = $conn->query("
        SELECT s.*, COALESCE(s.is_released, 0) AS is_released, u.first_name, u.last_name, u.user_code,
               ROUND(COALESCE(s.score / NULLIF(s.total_points,0)*100, 0), 1) AS percentage
        FROM quiz_submissions s
        LEFT JOIN users u ON s.student_code = u.user_code
        WHERE s.quiz_id IN ($cleanIds)
        ORDER BY s.submitted_at DESC
    ");

    $submissions = [];
    $highScore = 0;
    $sumScore = 0;
    $violationCount = 0;

    $proctorLogMap = cenlearn_quiz_fetch_proctor_logs_map($conn, $cleanIds);

    if ($subsQ) {
        while ($row = $subsQ->fetch_assoc()) {
            $row['first_name'] = $row['first_name'] ?: 'Student';
            $row['last_name']  = $row['last_name'] ?: $row['student_code'];
            $row['user_code']  = $row['student_code'];
            $row['violation_log'] = $proctorLogMap[$row['student_code']] ?? [];
            $submissions[] = $row;
            if (floatval($row['score']) > $highScore) $highScore = floatval($row['score']);
            $sumScore += floatval($row['percentage']);
            if (intval($row['tab_switches'] ?? 0) > 0 || intval($row['fullscreen_exits'] ?? 0) > 0 || !empty($row['violation_log'])) {
                $violationCount++;
            }
        }
    }

    $count = count($submissions);
    $avgPct = $count > 0 ? round($sumScore / $count, 1) : 0;

    $primaryQuizId = intval($quiz['id']);
    $qsQ = $conn->query("SELECT * FROM quiz_questions WHERE quiz_id = $primaryQuizId ORDER BY id ASC");
    $questions = [];
    $seenQuestions = [];
    if ($qsQ) {
        while ($qr = $qsQ->fetch_assoc()) {
            $opts = json_decode($qr['options_data'] ?? '[]', true) ?: [];
            if (empty($opts) && !empty($qr['options'])) {
                $rawOpts = json_decode($qr['options'], true) ?: [];
                foreach ($rawOpts as $oi => $ot) {
                    $opts[] = ['id' => 'opt-'.$oi, 'text' => $ot];
                }
            }
            $mPairs = json_decode($qr['matching_pairs'] ?? '[]', true) ?: [];
            $questions[] = [
                'id'                 => intval($qr['id']),
                'question_uid'       => $qr['question_uid'] ?: sprintf("Q-%03d", $qr['id']),
                'question_text'      => $qr['question_text'],
                'topic'              => $qr['topic'] ?: 'General',
                'question_type'      => strtolower(trim($qr['question_type'] ?? 'multiple_choice')),
                'points'             => floatval($qr['points'] ?? 1),
                'correct_answer'     => $qr['correct_answer'] ?? '',
                'options'            => array_column($opts, 'text') ?: (json_decode($qr['options'] ?? '[]', true) ?: []),
                'options_data'       => $opts,
                'correct_option_ids' => json_decode($qr['correct_option_ids'] ?? '[]', true) ?: [],
                'matching_pairs'     => $mPairs,
                'truth_value'        => isset($qr['truth_value']) && $qr['truth_value'] !== null ? intval($qr['truth_value']) : null,
                'correct_replacement'=> $qr['correct_replacement'] ?? '',
                'incorrect_phrase'   => $qr['incorrect_phrase'] ?? '',
                'acceptable_answers' => json_decode($qr['acceptable_answers'] ?? '[]', true) ?: []
            ];
        }
    }

    echo json_encode([
        'success'     => true,
        'quiz'        => $quiz,
        'stats'       => [
            'submission_count' => $count,
            'avg_pct'          => $avgPct,
            'high_score'       => $highScore,
            'violation_count'  => $violationCount,
            'question_count'   => count($questions)
        ],
        'questions'   => $questions,
        'submissions' => $submissions
    ]);
    exit;
}

// ── Teacher / Student: Get Detailed Student Answers for Review ───────────────
if ($action === 'get_student_answers') {
    $quiz_id      = intval($_POST['quiz_id'] ?? $_GET['quiz_id'] ?? 0);
    $student_code = $conn->real_escape_string(trim($_POST['student_code'] ?? $_GET['student_code'] ?? ''));

    // If student is requesting, strictly bind to their own user code
    if ($role === 'STUDENT') {
        $student_code = $uc;
    }

    if (!$quiz_id || !$student_code) {
        echo json_encode(['success' => false, 'msg' => 'Quiz ID and Student Code required']);
        exit;
    }

    // Fetch quiz, class, and module metadata
    $qzQ = $conn->query("
        SELECT q.*, c.class_name, c.subject
        FROM quizzes q
        LEFT JOIN classes c ON q.class_id = c.id
        WHERE q.id = $quiz_id
        LIMIT 1
    ");
    if (!$qzQ || $qzQ->num_rows === 0) {
        echo json_encode(['success' => false, 'msg' => 'Quiz not found']);
        exit;
    }
    $quizRow = $qzQ->fetch_assoc();
    cenlearn_guard_practice_quiz($conn, $quiz_id, $user['user_code'], $role, false);
    $quizTitle = $quizRow['title'] ?? 'Quiz';
    $className = $quizRow['class_name'] ?? 'Class';
    $subjectName = $quizRow['subject'] ?? 'Subject';

    $modText = '';
    $modTitle = '';
    if (!empty($quizRow['module_id'])) {
        $maQ = $conn->query("SELECT extracted_text, title FROM class_material_analysis WHERE module_id=" . intval($quizRow['module_id']) . " LIMIT 1");
        if ($maQ && $maQ->num_rows > 0) {
            $maRow = $maQ->fetch_assoc();
            $modText = $maRow['extracted_text'] ?? '';
            $modTitle = $maRow['title'] ?? '';
        }
    }

    $subQ = $conn->query("
        SELECT s.*, u.first_name, u.last_name, u.user_code
        FROM quiz_submissions s
        LEFT JOIN users u ON s.student_code = u.user_code
        WHERE s.quiz_id=$quiz_id AND s.student_code='$student_code'
        LIMIT 1
    ");
    if (!$subQ || $subQ->num_rows === 0) {
        echo json_encode(['success' => false, 'msg' => 'No submission found for this student']);
        exit;
    }
    $sub = $subQ->fetch_assoc();

    // Check if score is released if role is STUDENT
    $isReleased = (intval($sub['is_released'] ?? 0) === 1) || (intval($quizRow['scores_released'] ?? 0) === 1);
    if ($role === 'STUDENT' && !$isReleased) {
        echo json_encode([
            'success'         => false,
            'pending_release' => true,
            'msg'             => 'Your quiz submission is currently awaiting teacher verification and release. Your score and AI feedback will appear here once released by your instructor.'
        ]);
        exit;
    }

    $answers = json_decode($sub['answers'] ?? '{}', true) ?: [];
    $aiScores = json_decode($sub['ai_suggested_scores'] ?? '{}', true) ?: (json_decode($sub['essay_scores'] ?? '{}', true) ?: []);
    $teacherOverrides = json_decode($sub['teacher_overrides'] ?? '{}', true) ?: [];
    $teacherFeedbacks = json_decode($sub['teacher_feedback'] ?? '{}', true) ?: [];
    $rubricScoresMap  = json_decode($sub['rubric_scores'] ?? '{}', true) ?: [];
    $essayFeedbacksMap= json_decode($sub['essay_feedback'] ?? '{}', true) ?: [];

    $qsQ = $conn->query("SELECT * FROM quiz_questions WHERE quiz_id=$quiz_id ORDER BY id ASC");
    $reviewQuestions = [];

    while ($qr = $qsQ->fetch_assoc()) {
        $qId = intval($qr['id']);
        $type = strtolower(trim($qr['question_type'] ?? 'multiple_choice'));
        $pts = floatval($qr['points'] ?? 1);
        $given = $answers[$qId] ?? null;

        $mPairs = json_decode($qr['matching_pairs'] ?? '[]', true) ?: [];
        $opts = json_decode($qr['options_data'] ?? '[]', true) ?: [];
        if (empty($opts) && !empty($qr['options'])) {
            $rawOpts = json_decode($qr['options'], true) ?: [];
            foreach ($rawOpts as $oi => $ot) {
                $opts[] = ['id' => 'opt-'.$oi, 'text' => $ot];
            }
        }

        $eval = evaluateQuestionAuthoritative($qr, $given, $modText, $aiScores, $teacherOverrides, $rubricScoresMap, $essayFeedbacksMap);
        $isCorrect = $eval['is_correct'];
        $earnedPts = floatval($eval['earned_points']);

        $savedFb = $essayFeedbacksMap[$qId] ?? null;
        $activeStructured = $eval['structured_feedback'] ?? null;
        $activeGrammar    = $eval['grammar_feedback'] ?? null;

        $reviewQuestions[] = [
            'id'                  => $qId,
            'question_uid'        => $qr['question_uid'] ?: sprintf("Q-%03d", $qId),
            'question_text'       => $qr['question_text'],
            'topic'               => $qr['topic'] ?: 'General',
            'question_type'       => $type,
            'points'              => $pts,
            'earned_points'       => $earnedPts,
            'is_correct'          => $isCorrect,
            'correct_answer'      => $qr['correct_answer'] ?? '',
            'options'             => array_column($opts, 'text') ?: (json_decode($qr['options'] ?? '[]', true) ?: []),
            'options_data'        => $opts,
            'correct_option_ids'  => json_decode($qr['correct_option_ids'] ?? '[]', true) ?: [],
            'matching_pairs'      => $mPairs,
            'truth_value'         => $qr['truth_value'],
            'incorrect_phrase'    => $qr['incorrect_phrase'],
            'correct_replacement' => $qr['correct_replacement'],
            'rubric'              => json_decode($qr['rubric_json'] ?? '[]', true) ?: [],
            'required_concepts'   => json_decode($qr['required_concepts'] ?? '[]', true) ?: [],
            'given_answer'        => $given,
            'ai_score'            => floatval($eval['ai_score']),
            'ai_feedback'         => $eval['ai_feedback'] ?: (is_string($savedFb) ? $savedFb : ''),
            'structured_feedback' => $activeStructured,
            'grammar_feedback'    => $activeGrammar,
            'module_available'    => (bool)($eval['module_available'] ?? (strlen($modText) > 20)),
            'module_title'        => $modTitle,
            'rubric_scores'       => !empty($eval['rubric_scores']) ? $eval['rubric_scores'] : ($rubricScoresMap[$qId] ?? []),
            'teacher_score'       => $eval['teacher_score'],
            'teacher_feedback'    => $teacherFeedbacks[$qId] ?? ''
        ];
    }

    $subTotal = floatval($sub['total_points']);
    $subScore = floatval($sub['score']);
    $subPct = $subTotal > 0 ? round(($subScore / $subTotal) * 100, 1) : 0;

    echo json_encode([
        'success'          => true,
        'quiz_id'          => $quiz_id,
        'quiz_title'       => $quizTitle,
        'class_name'       => $className,
        'subject'          => $subjectName,
        'module_available' => (strlen(trim($modText)) > 20),
        'module_title'     => $modTitle,
        'student_code'     => $student_code,
        'student_name'     => trim(($sub['first_name'] ?? '') . ' ' . ($sub['last_name'] ?? '')),
        'score'            => $subScore,
        'total_points'     => $subTotal,
        'percentage'       => $subPct,
        'submitted_at'     => $sub['submitted_at'] ? date('M d, Y g:i A', strtotime($sub['submitted_at'])) : '—',
        'tab_switches'     => intval($sub['tab_switches'] ?? 0),
        'fullscreen_exits' => intval($sub['fullscreen_exits'] ?? 0),
        'violation_log'    => cenlearn_quiz_fetch_proctor_logs_map($conn, (string)$quiz_id, $student_code)[$student_code] ?? [],
        'questions'        => $reviewQuestions
    ]);
    exit;
}


// ── Teacher / Dept Head: Reset / Allow Retake ────────────────────────────────
if (($action === 'allow_retake' || $action === 'reset_student_quiz') && $_isTeacherRole) {
    $quiz_id = intval($_POST['quiz_id'] ?? 0);
    $student_code = $conn->real_escape_string(trim($_POST['student_code'] ?? ''));

    if (!$quiz_id || !$student_code) {
        echo json_encode(['success' => false, 'msg' => 'Quiz ID and Student Code required']);
        exit;
    }

    $qzInfo = $conn->query("SELECT title, teacher_code, term FROM quizzes WHERE id=$quiz_id LIMIT 1");
    $qMeta = $qzInfo ? $qzInfo->fetch_assoc() : null;

    if ($qMeta) {
        $qTitleEsc = $conn->real_escape_string($qMeta['title']);
        $qTcEsc    = $conn->real_escape_string($qMeta['teacher_code']);
        $qTermEsc  = $conn->real_escape_string($qMeta['term']);

        $conn->query("
            DELETE s FROM quiz_submissions s 
            JOIN quizzes q ON s.quiz_id = q.id 
            WHERE s.student_code='$student_code' 
              AND (s.quiz_id=$quiz_id OR (q.title='$qTitleEsc' AND q.teacher_code='$qTcEsc' AND q.term='$qTermEsc'))
        ");
        $conn->query("
            DELETE a FROM quiz_attempts a 
            JOIN quizzes q ON a.quiz_id = q.id 
            WHERE a.student_code='$student_code' 
              AND (a.quiz_id=$quiz_id OR (q.title='$qTitleEsc' AND q.teacher_code='$qTcEsc' AND q.term='$qTermEsc'))
        ");
        $conn->query("
            DELETE crs FROM class_record_scores crs 
            JOIN class_record_columns crc ON crs.column_id=crc.id 
            JOIN quizzes q ON crc.quiz_id=q.id 
            WHERE crs.student_code='$student_code' 
              AND (crc.quiz_id=$quiz_id OR (q.title='$qTitleEsc' AND q.teacher_code='$qTcEsc' AND q.term='$qTermEsc'))
        ");
    } else {
        $conn->query("DELETE FROM quiz_submissions WHERE quiz_id=$quiz_id AND student_code='$student_code'");
        $conn->query("DELETE FROM quiz_attempts WHERE quiz_id=$quiz_id AND student_code='$student_code'");
        $conn->query("DELETE crs FROM class_record_scores crs JOIN class_record_columns crc ON crs.column_id=crc.id WHERE crc.quiz_id=$quiz_id AND crs.student_code='$student_code'");
    }
    $conn->query("DELETE FROM quiz_proctor_logs WHERE quiz_id=$quiz_id AND student_code='$student_code'");

    // Record retake permission so student can retake even if the quiz is expired
    $conn->query("CREATE TABLE IF NOT EXISTS `quiz_retake_permissions` (
        `id` int(11) NOT NULL AUTO_INCREMENT,
        `quiz_id` int(11) NOT NULL,
        `student_code` varchar(50) NOT NULL,
        `granted_by` varchar(50) DEFAULT NULL,
        `granted_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `is_used` tinyint(1) NOT NULL DEFAULT 0,
        `used_at` datetime DEFAULT NULL,
        PRIMARY KEY (`id`),
        UNIQUE KEY `idx_quiz_student_retake` (`quiz_id`, `student_code`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $targetQuizIds = [$quiz_id];
    if (!empty($qTitleEsc) && !empty($qTcEsc)) {
        $lq = $conn->query("SELECT id FROM quizzes WHERE title='$qTitleEsc' AND teacher_code='$qTcEsc' AND term='$qTermEsc'");
        if ($lq) {
            while ($lr = $lq->fetch_assoc()) {
                $targetQuizIds[] = intval($lr['id']);
            }
        }
    }
    $targetQuizIds = array_unique(array_filter($targetQuizIds));
    foreach ($targetQuizIds as $tqId) {
        $conn->query("INSERT INTO quiz_retake_permissions (quiz_id, student_code, granted_by, granted_at, is_used, used_at)
                      VALUES ($tqId, '$student_code', '$uc', NOW(), 0, NULL)
                      ON DUPLICATE KEY UPDATE is_used = 0, granted_at = NOW(), granted_by = '$uc', used_at = NULL");
    }

    echo json_encode(['success' => true, 'msg' => 'Student quiz attempt reset. The student can now retake the quiz even if it has expired.']);
    exit;
}

echo json_encode(['success' => false, 'msg' => 'Invalid action']);
