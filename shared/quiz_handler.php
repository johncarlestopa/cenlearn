<?php
session_start();
include '../includes/conn.php';
header('Content-Type: application/json');

if(empty($_SESSION['user'])){ echo json_encode(['success'=>false,'msg'=>'Not logged in']); exit; }
$user = $_SESSION['user'];

$uc     = $conn->real_escape_string($user['user_code']);
$role   = strtoupper($user['user_group']);
$action = $_POST['action'] ?? $_GET['action'] ?? '';

// ── Shared Helper: Intelligent Essay Topic & Module Relevance Evaluator ─────
function evaluateEssayTopicRelevance($essayText, $qTopic, $qPrompt, $qRubric, $moduleTopics, $maxPoints){
    $ans = trim((string)$essayText);
    $maxPts = floatval($maxPoints > 0 ? $maxPoints : 1);
    if(strlen($ans) < 6){
        return ['score' => 0, 'pct' => 0, 'is_related' => false, 'reason' => 'Empty or too short'];
    }

    $stopwords = [
        'the','a','an','and','or','but','if','because','as','what','which','this','that','these','those',
        'then','just','so','than','such','both','through','about','for','is','of','while','during','to',
        'what','who','which','why','how','all','any','both','each','few','more','most','other','some',
        'no','nor','not','only','own','same','so','than','too','very','can','will','just','should','now',
        'explain','describe','discuss','sentence','sentences','paragraph','words','your','own','in','on',
        'at','by','from','up','down','into','over','after','before','under','again','where','when','there',
        'give','list','name','state','define','sample','rubric','teacher','grading','please','write'
    ];

    $sourceText = strtolower($qTopic . ' ' . implode(' ', (array)$moduleTopics) . ' ' . $qPrompt . ' ' . $qRubric);
    $rawTokens = preg_split('/[\s,\.\?\!\(\)\:\;\"\'\-\_\/\–\—]+/u', $sourceText);
    $keywords = [];
    foreach($rawTokens as $t){
        $t = trim($t);
        if(strlen($t) >= 3 && !in_array($t, $stopwords)){
            $keywords[$t] = true;
        }
    }
    $keywordList = array_keys($keywords);

    $ansLower = strtolower($ans);
    $matched = [];
    foreach($keywordList as $kw){
        if(strpos($ansLower, $kw) !== false){
            $matched[$kw] = true;
        }
    }

    $matchCount = count($matched);
    $wordCount = count(preg_split('/\s+/u', $ans));

    $keyCoverage = 0;
    if(count($keywordList) > 0){
        $keyCoverage = min(1.0, $matchCount / min(5, count($keywordList)));
    }

    $substance = min(1.0, $wordCount / 16);

    $relevancePct = 0;
    if($matchCount > 0){
        $relevancePct = round(($keyCoverage * 65) + ($substance * 35));
        $relevancePct = min(100, max(35, $relevancePct));
    } else {
        if($substance >= 0.5){
            $relevancePct = 15;
        } else {
            $relevancePct = 0;
        }
    }

    $isRelated = ($relevancePct >= 40);
    $awardedPoints = 0;
    if($isRelated){
        $awardedPoints = round(($relevancePct / 100) * $maxPts, 1);
        if($awardedPoints < ($maxPts * 0.5) && $relevancePct >= 50){
            $awardedPoints = round($maxPts * 0.5, 1);
        }
    }

    return [
        'score'        => $awardedPoints,
        'pct'          => $relevancePct,
        'is_related'   => $isRelated,
        'matched_count'=> $matchCount,
        'matched_words'=> array_keys($matched)
    ];
}

// ── Teacher: Create Quiz + Questions ─────────────────────────────────────
if($action === 'create' && $role === 'TEACHER'){
    $class_id    = intval($_POST['class_id'] ?? 0);
    $title       = trim($_POST['title'] ?? '');
    $instructions= trim($_POST['instructions'] ?? '');
    $time_limit  = intval($_POST['time_limit'] ?? 0);
    $start_date  = trim($_POST['start_date'] ?? '');
    $due_date    = trim($_POST['due_date'] ?? '');
    $questions   = json_decode($_POST['questions'] ?? '[]', true);

    if(!$title){ echo json_encode(['success'=>false,'msg'=>'Quiz Title is required']); exit; }
    if(empty($questions))     { echo json_encode(['success'=>false,'msg'=>'Add at least one question']); exit; }

    if($class_id > 0) {
        $chk = $conn->query("SELECT id FROM classes WHERE id=$class_id AND teacher_code='$uc'");
        if($chk->num_rows === 0){ echo json_encode(['success'=>false,'msg'=>'Unauthorized class selected']); exit; }
    }

    // Get all topics from this class's modules
    $module_topics = [];
    $mt = $conn->query("SELECT DISTINCT topic FROM class_modules WHERE class_id=$class_id AND topic IS NOT NULL AND topic != ''");
    if($mt) while($r = $mt->fetch_assoc()) $module_topics[] = trim(strtolower($r['topic']));

    // Collect all unique topics from quiz questions
    $quiz_topics = [];
    foreach($questions as $qitem){
        $t = trim($qitem['topic'] ?? '');
        if($t) $quiz_topics[trim(strtolower($t))] = $t;
    }

    $t   = $conn->real_escape_string($title);
    $ins = $conn->real_escape_string($instructions);
    $tl  = $time_limit > 0 ? $time_limit : 'NULL';
    $sd  = $start_date ? "'".$conn->real_escape_string($start_date)."'" : 'NULL';
    $dd  = $due_date ? "'".$conn->real_escape_string($due_date)."'" : 'NULL';
    $cidVal = $class_id > 0 ? $class_id : 0;
    $sq  = intval($_POST['shuffle_questions'] ?? 0);
    $sa  = intval($_POST['shuffle_answers']   ?? 0);
    $term = $conn->real_escape_string(trim($_POST['term'] ?? 'midterm'));
    if(!in_array($term, ['midterm','final','none'])) $term = 'midterm';

    $insRes = $conn->query("INSERT INTO quizzes (class_id,teacher_code,title,instructions,time_limit,start_date,due_date,shuffle_questions,shuffle_answers,term,is_active)
                  VALUES ($cidVal,'$uc','$t','$ins',$tl,$sd,$dd,$sq,$sa,'$term',1)");
    if(!$insRes) {
        echo json_encode(['success'=>false, 'msg'=>'Failed to save quiz: '.$conn->error]);
        exit;
    }
    $quiz_id = $conn->insert_id;

    // Auto-create a class_record_columns entry for this quiz (if term is not 'none' and target class selected)
    $quiz_max_score = 0;
    foreach($questions as $qitem){ $quiz_max_score += intval($qitem['points'] ?? 1); }
    if($quiz_max_score <= 0) $quiz_max_score = 100;

    if($term !== 'none' && $class_id > 0){
        $qColTitle = $conn->real_escape_string($title);
        // Check if a class_record_columns row for this quiz already exists
        $colCheck = $conn->query("SELECT id FROM class_record_columns WHERE class_id=$class_id AND quiz_id=$quiz_id LIMIT 1");
        if(!$colCheck || $colCheck->num_rows === 0){
            $conn->query("INSERT INTO class_record_columns (class_id, component, title, max_score, sort_order, term, quiz_id)
                          VALUES ($class_id, 'written', '$qColTitle', $quiz_max_score, 0, '$term', $quiz_id)");
        }
    }

    foreach($questions as $qitem){
        $qt  = $conn->real_escape_string(trim($qitem['question_text'] ?? ''));
        $qtp = $conn->real_escape_string($qitem['question_type'] ?? 'multiple_choice');
        $opt = $conn->real_escape_string(json_encode($qitem['options'] ?? []));
        $ans = $conn->real_escape_string($qitem['correct_answer'] ?? '');
        $pts = intval($qitem['points'] ?? 1);
        $topic = $conn->real_escape_string(trim($qitem['topic'] ?? ''));
        if(!$qt) continue;
        $conn->query("INSERT INTO quiz_questions (quiz_id,question_text,topic,question_type,options,correct_answer,points)
                      VALUES ($quiz_id,'$qt','$topic','$qtp','$opt','$ans',$pts)");
    }

    // Check for violations: quiz topics not in module topics
    foreach($quiz_topics as $t_lower => $t_original){
        if(!in_array($t_lower, $module_topics)){
            // Add violation
            $vt = $conn->real_escape_string('missing_material');
            $vd = $conn->real_escape_string("Quiz '{$title}' contains topic '{$t_original}' but no module with this topic exists in the class.");
            $rt = $conn->real_escape_string($t_original);
            $conn->query("INSERT INTO teacher_violations (teacher_code,class_id,violation_type,description,related_topic,related_quiz_id)
                          VALUES ('$uc',$class_id,'$vt','$vd','$rt',$quiz_id)");
        }
    }

    echo json_encode(['success'=>true,'msg'=>'Quiz created','id'=>$quiz_id]);
    exit;
}

// ── Teacher: Delete Quiz ──────────────────────────────────────────────────
if($action === 'delete' && $role === 'TEACHER'){
    $id = intval($_POST['id'] ?? 0);
    $q  = $conn->query("SELECT id FROM quizzes WHERE id=$id AND teacher_code='$uc'");
    if($q->num_rows === 0){ echo json_encode(['success'=>false,'msg'=>'Not found']); exit; }
    $conn->query("DELETE FROM quiz_submissions WHERE quiz_id=$id");
    $conn->query("DELETE FROM quiz_questions WHERE quiz_id=$id");
    
    // Clean up class record columns and scores
    $colQ = $conn->query("SELECT id FROM class_record_columns WHERE quiz_id=$id");
    if($colQ && $colQ->num_rows > 0) {
        $colId = intval($colQ->fetch_assoc()['id']);
        $conn->query("DELETE FROM class_record_scores WHERE column_id=$colId");
        $conn->query("DELETE FROM class_record_columns WHERE id=$colId");
    }

    $conn->query("DELETE FROM quizzes WHERE id=$id");
    echo json_encode(['success'=>true]);
    exit;
}

// ── Teacher: Copy / Add Quiz to another class ──────────────────────────────────
if($action === 'copy' && $role === 'TEACHER'){
    $quiz_id         = intval($_POST['quiz_id'] ?? 0);
    $target_class_id = intval($_POST['target_class_id'] ?? 0);
    $start_date      = trim($_POST['start_date'] ?? '');
    $due_date        = trim($_POST['due_date'] ?? '');

    if(!$quiz_id || !$target_class_id){ echo json_encode(['success'=>false,'msg'=>'Invalid request']); exit; }

    // Verify teacher owns the source quiz
    $qz = $conn->query("SELECT * FROM quizzes WHERE id=$quiz_id AND teacher_code='$uc'");
    if(!$qz || $qz->num_rows === 0){ echo json_encode(['success'=>false,'msg'=>'Quiz not found']); exit; }
    $quiz = $qz->fetch_assoc();

    // Verify teacher owns the target class
    $tc = $conn->query("SELECT id FROM classes WHERE id=$target_class_id AND teacher_code='$uc'");
    if(!$tc || $tc->num_rows === 0){ echo json_encode(['success'=>false,'msg'=>'Target class not found or unauthorized']); exit; }

    // Copy quiz
    $new_title = !empty($_POST['new_title']) ? trim($_POST['new_title']) : $quiz['title'];
    $t   = $conn->real_escape_string($new_title);
    $ins = $conn->real_escape_string($quiz['instructions'] ?? '');
    $tl  = $quiz['time_limit'] ? intval($quiz['time_limit']) : 'NULL';
    $sq  = intval($quiz['shuffle_questions'] ?? 0);
    $sa  = intval($quiz['shuffle_answers'] ?? 0);
    $term= $conn->real_escape_string($quiz['term'] ?? 'midterm');

    $sd = $start_date !== '' ? "'".$conn->real_escape_string($start_date)."'" : (!empty($quiz['start_date']) ? "'".$conn->real_escape_string($quiz['start_date'])."'" : 'NULL');
    $dd = $due_date !== '' ? "'".$conn->real_escape_string($due_date)."'" : (!empty($quiz['due_date']) ? "'".$conn->real_escape_string($quiz['due_date'])."'" : 'NULL');

    $insRes = $conn->query("INSERT INTO quizzes (class_id,teacher_code,title,instructions,time_limit,start_date,due_date,shuffle_questions,shuffle_answers,term,is_active)
                  VALUES ($target_class_id,'$uc','$t','$ins',$tl,$sd,$dd,$sq,$sa,'$term',1)");
    if(!$insRes) {
        echo json_encode(['success'=>false, 'msg'=>'Failed to copy quiz: '.$conn->error]);
        exit;
    }
    $new_quiz_id = $conn->insert_id;

    // Copy all questions
    $quiz_max_score = 0;
    $qs = $conn->query("SELECT * FROM quiz_questions WHERE quiz_id=$quiz_id ORDER BY id");
    while($q = $qs->fetch_assoc()){
        $qt  = $conn->real_escape_string($q['question_text']);
        $qtp = $conn->real_escape_string($q['question_type']);
        $opt = $conn->real_escape_string($q['options'] ?? '[]');
        $ans = $conn->real_escape_string($q['correct_answer'] ?? '');
        $pts = intval($q['points']);
        $topic = $conn->real_escape_string($q['topic'] ?? '');
        $quiz_max_score += $pts;
        $conn->query("INSERT INTO quiz_questions (quiz_id,question_text,topic,question_type,options,correct_answer,points)
                      VALUES ($new_quiz_id,'$qt','$topic','$qtp','$opt','$ans',$pts)");
    }

    if($quiz_max_score <= 0) $quiz_max_score = 100;

    // Auto-create a class_record_columns entry for the target class
    if($term !== 'none' && $target_class_id > 0){
        $qColTitle = $conn->real_escape_string($new_title);
        $colCheck = $conn->query("SELECT id FROM class_record_columns WHERE class_id=$target_class_id AND quiz_id=$new_quiz_id LIMIT 1");
        if(!$colCheck || $colCheck->num_rows === 0){
            $conn->query("INSERT INTO class_record_columns (class_id, component, title, max_score, sort_order, term, quiz_id)
                          VALUES ($target_class_id, 'written', '$qColTitle', $quiz_max_score, 0, '$term', $new_quiz_id)");
        }
    }

    echo json_encode(['success'=>true,'msg'=>'Quiz added to target class with schedule successfully!','new_id'=>$new_quiz_id]);
    exit;
}

// ── Teacher: Toggle active ────────────────────────────────────────────────
if($action === 'toggle' && $role === 'TEACHER'){
    $rawIds = trim($_POST['id'] ?? '0');
    $val = intval($_POST['is_active'] ?? 0);

    $idArr = array_map('intval', explode(',', $rawIds));
    $cleanIds = implode(',', array_filter($idArr));
    if(!$cleanIds){ echo json_encode(['success'=>false,'msg'=>'Invalid quiz ID']); exit; }

    $conn->query("UPDATE quizzes SET is_active=$val WHERE id IN ($cleanIds) AND teacher_code='$uc'");
    echo json_encode(['success'=>true]);
    exit;
}

// ── Teacher: Delete Quiz ──────────────────────────────────────────────────
if($action === 'delete' && $role === 'TEACHER'){
    $rawIds = trim($_POST['id'] ?? '0');
    $idArr = array_map('intval', explode(',', $rawIds));
    $cleanIds = implode(',', array_filter($idArr));
    if(!$cleanIds){ echo json_encode(['success'=>false,'msg'=>'Invalid quiz ID']); exit; }

    $conn->query("DELETE FROM quiz_questions WHERE quiz_id IN ($cleanIds)");
    $conn->query("DELETE FROM quiz_submissions WHERE quiz_id IN ($cleanIds)");
    $conn->query("DELETE FROM quizzes WHERE id IN ($cleanIds) AND teacher_code='$uc'");
    echo json_encode(['success'=>true]);
    exit;
}

// ── Teacher / Admin: Get Submissions for a Quiz ────────────────────────────
if($action === 'get_submissions'){
    $rawQuizId = trim($_POST['quiz_id'] ?? $_GET['quiz_id'] ?? '0');
    $idArr = array_map('intval', explode(',', $rawQuizId));
    $cleanIds = implode(',', array_filter($idArr));
    if(!$cleanIds) $cleanIds = '0';

    $qz = $conn->query("SELECT q.id, q.title, q.class_id, q.teacher_code FROM quizzes q WHERE q.id IN ($cleanIds) LIMIT 1");
    if(!$qz || $qz->num_rows === 0){
        echo json_encode(['success'=>false, 'msg'=>'Quiz not found']);
        exit;
    }
    $quiz = $qz->fetch_assoc();

    $subsQ = $conn->query("
        SELECT s.*, u.first_name, u.last_name, u.user_code,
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

    if($subsQ){
        while($row = $subsQ->fetch_assoc()){
            $row['first_name'] = $row['first_name'] ?: 'Student';
            $row['last_name']  = $row['last_name'] ?: $row['student_code'];
            $row['user_code']  = $row['student_code'];
            $submissions[] = $row;
            if(floatval($row['score']) > $highScore) $highScore = floatval($row['score']);
            $sumScore += floatval($row['percentage']);
            if(intval($row['tab_switches'] ?? 0) > 0 || intval($row['fullscreen_exits'] ?? 0) > 0){
                $violationCount++;
            }
        }
    }

    $count = count($submissions);
    $avgPct = $count > 0 ? round($sumScore / $count, 1) : 0;

    // Fetch quiz questions & correct answer key
    $firstQid = intval($quiz['id']);
    $qsQ = $conn->query("SELECT id, question_text, topic, question_type, options, correct_answer, points FROM quiz_questions WHERE quiz_id IN ($cleanIds) OR quiz_id=$firstQid ORDER BY id ASC");
    $questions = [];
    $seenQIds = [];
    if($qsQ){
        while($qr = $qsQ->fetch_assoc()){
            $qId = intval($qr['id']);
            if(isset($seenQIds[$qId])) continue;
            $seenQIds[$qId] = true;
            
            $rawOpts = $qr['options'] ?? '';
            $opts = json_decode($rawOpts, true);
            if(!is_array($opts) && !empty($rawOpts)){
                $opts = (strpos($rawOpts, ',') !== false) ? array_map('trim', explode(',', $rawOpts)) : [$rawOpts];
            }
            $opts = is_array($opts) ? array_values(array_filter($opts, function($o){ return $o !== ''; })) : [];
            
            $questions[] = [
                'id'             => $qId,
                'question_text'  => $qr['question_text'],
                'topic'          => $qr['topic'] ?: 'General',
                'question_type'  => strtolower(trim($qr['question_type'] ?? 'multiple_choice')),
                'options'        => $opts,
                'correct_answer' => trim((string)($qr['correct_answer'] ?? '')),
                'points'         => floatval($qr['points'] ?? 1)
            ];
        }
    }

    echo json_encode([
        'success' => true,
        'quiz' => $quiz,
        'stats' => [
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

// ── Teacher / Student: Get detailed student answers for a submission ────────
if($action === 'get_student_answers'){
    $quiz_id      = intval($_POST['quiz_id'] ?? $_GET['quiz_id'] ?? 0);
    $student_code = $conn->real_escape_string($_POST['student_code'] ?? $_GET['student_code'] ?? '');

    if(!$quiz_id || !$student_code){
        echo json_encode(['success'=>false, 'msg'=>'Quiz ID and Student Code required']);
        exit;
    }

    $q = $conn->query("SELECT id, title, class_id, teacher_code FROM quizzes WHERE id=$quiz_id");
    if(!$q || $q->num_rows === 0){ echo json_encode(['success'=>false, 'msg'=>'Quiz not found']); exit; }
    $quiz = $q->fetch_assoc();

    // Verify permission: Teacher of quiz or the student themselves
    $isOwnerTeacher = ($role === 'TEACHER' && strcasecmp($quiz['teacher_code'], $uc) === 0) || in_array($role, ['ADMIN', 'SUPERADMIN']);
    $isStudentOwner = ($role === 'STUDENT' && strcasecmp($student_code, $uc) === 0);

    if(!$isOwnerTeacher && !$isStudentOwner){
        echo json_encode(['success'=>false, 'msg'=>'Unauthorized']);
        exit;
    }

    $subQ = $conn->query("
        SELECT s.id, s.answers, s.score, s.total_points, s.tab_switches, s.fullscreen_exits, s.submitted_at, s.essay_scores,
               u.first_name, u.last_name, u.user_code
        FROM quiz_submissions s
        LEFT JOIN users u ON s.student_code = u.user_code
        WHERE s.quiz_id=$quiz_id AND s.student_code='$student_code'
        LIMIT 1
    ");
    if(!$subQ || $subQ->num_rows === 0){
        echo json_encode(['success'=>false, 'msg'=>'No submission found for this student']);
        exit;
    }
    $sub = $subQ->fetch_assoc();
    $sub_id = intval($sub['id']);
    $answers = json_decode($sub['answers'] ?? '{}', true);
    if(!is_array($answers)) $answers = [];

    $essayScoresMap = json_decode($sub['essay_scores'] ?? '{}', true);
    if(!is_array($essayScoresMap)) $essayScoresMap = [];

    // Class modules topics
    $classId = intval($quiz['class_id'] ?? 0);
    $moduleTopics = [];
    if($classId > 0){
        $mtq = $conn->query("SELECT title, topic, description FROM class_modules WHERE class_id=$classId");
        if($mtq){
            while($mr = $mtq->fetch_assoc()){
                if(!empty($mr['topic'])) $moduleTopics[] = trim($mr['topic']);
                if(!empty($mr['title'])) $moduleTopics[] = trim($mr['title']);
            }
        }
    }

    $parseOptIdx = function($val, $opts){
        $s = trim((string)$val);
        if(!$s) return -1;
        if(strlen($s) === 1 && ctype_alpha($s)){
            $idx = ord(strtoupper($s)) - 65;
            if(isset($opts[$idx])) return $idx;
        }
        if(preg_match('/^([a-zA-Z])[\.\)\:\-\s]+/i', $s, $m)){
            $idx = ord(strtoupper($m[1])) - 65;
            if(isset($opts[$idx])) return $idx;
        }
        if(is_numeric($s) && isset($opts[intval($s)])){
            return intval($s);
        }
        $cleanVal = strtolower(trim(preg_replace('/^[a-zA-Z0-9][\.\)\:\-\s]+/i', '', $s)));
        foreach($opts as $k => $optText){
            $cleanOpt = strtolower(trim(preg_replace('/^[a-zA-Z0-9][\.\)\:\-\s]+/i', '', $optText)));
            if(strcasecmp(trim($optText), $s) === 0 || $cleanOpt === $cleanVal || $cleanOpt === strtolower($s) || strtolower($optText) === $cleanVal){
                return $k;
            }
        }
        return -1;
    };

    $qs = $conn->query("SELECT id, question_text, topic, question_type, options, correct_answer, points FROM quiz_questions WHERE quiz_id=$quiz_id ORDER BY id ASC");
    $questions = [];
    while($r = $qs->fetch_assoc()){
        $qId = intval($r['id']);
        $rawOpts = $r['options'] ?? '';
        $opts = json_decode($rawOpts, true);
        if(!is_array($opts) && !empty($rawOpts)){
            $opts = (strpos($rawOpts, ',') !== false) ? array_map('trim', explode(',', $rawOpts)) : [$rawOpts];
        }
        $opts = is_array($opts) ? array_values(array_filter($opts, function($o){ return $o !== ''; })) : [];

        $given   = trim((string)($answers[$qId] ?? ''));
        $correct = trim((string)($r['correct_answer'] ?? ''));
        $type    = strtolower(trim($r['question_type'] ?? 'multiple_choice'));
        $pts     = floatval($r['points'] ?? 1);

        $isCorrect = false;
        $earnedPts = 0;
        $relevancePct = 0;

        if($type === 'essay'){
            $qTopic = trim($r['topic'] ?? '');
            $qPrompt = trim($r['question_text'] ?? '');
            $essayAns = trim($given);

            if(!empty($essayAns)){
                $topicWords = array_unique(array_filter(preg_split('/[\s,\.\?\!\(\)]+/', strtolower($qTopic . ' ' . implode(' ', $moduleTopics) . ' ' . $qPrompt))));
                $stopwords = ['the','a','an','is','are','was','were','in','on','at','to','for','with','of','and','or','why','what','how','explain','describe','sentences','words','your','own','that','this'];
                $topicKeywords = array_filter($topicWords, function($w) use ($stopwords){
                    return strlen($w) >= 3 && !in_array($w, $stopwords);
                });

                $ansLower = strtolower($essayAns);
                $matchedKeywords = 0;
                foreach($topicKeywords as $kw){
                    if(strpos($ansLower, $kw) !== false) $matchedKeywords++;
                }

                $keywordCoverage = !empty($topicKeywords) ? ($matchedKeywords / count($topicKeywords)) : 0.6;
                $lengthScore = min(1.0, strlen($essayAns) / 60);
                $calcPct = round(($keywordCoverage * 60) + ($lengthScore * 40));
                $relevancePct = max(35, min(100, $calcPct));
            }

            if(isset($essayScoresMap[$qId])){
                $earnedPts = floatval($essayScoresMap[$qId]);
                $isCorrect = ($earnedPts >= ($pts * 0.5));
            } else {
                $earnedPts = !empty($essayAns) ? round($pts * ($relevancePct / 100), 1) : 0;
                $isCorrect = !empty($essayAns) ? ($relevancePct >= 50) : false;
            }

            $questions[] = [
                'id'             => $qId,
                'question_text'  => $r['question_text'],
                'topic'          => $r['topic'] ?: 'General',
                'question_type'  => $type,
                'options'        => $opts,
                'correct_answer' => $correct ?: 'Teacher Grading / Rubric',
                'points'         => $pts,
                'given_answer'   => $given,
                'is_correct'     => $isCorrect,
                'earned_points'  => $earnedPts,
                'relevance_pct'  => $relevancePct
            ];
            continue;
        } elseif($type === 'multiple_choice' && !empty($opts)){
            $correctIdx = $parseOptIdx($correct, $opts);
            $givenIdx   = $parseOptIdx($given, $opts);
            
            if($correctIdx >= 0 && $givenIdx >= 0 && $correctIdx === $givenIdx){
                $isCorrect = true;
            } elseif(strcasecmp(trim($given), trim($correct)) === 0 && trim($given) !== ''){
                $isCorrect = true;
            } else {
                $isCorrect = false;
            }
            $earnedPts = $isCorrect ? $pts : 0;
        } elseif($type === 'true_false'){
            $normGiven = strtolower(trim($given));
            $normCorrect = strtolower(trim($correct));
            if(in_array($normGiven, ['t', 'true', '1'])) $normGiven = 'true';
            elseif(in_array($normGiven, ['f', 'false', '0'])) $normGiven = 'false';
            if(in_array($normCorrect, ['t', 'true', '1'])) $normCorrect = 'true';
            elseif(in_array($normCorrect, ['f', 'false', '0'])) $normCorrect = 'false';
            
            $isCorrect = ($normGiven !== '' && $normGiven === $normCorrect);
            $earnedPts = $isCorrect ? $pts : 0;
        } elseif($type === 'enumeration'){
            $correctItems = array_values(array_filter(array_map('trim', explode(',', strtolower($correct)))));
            $givenItems   = array_values(array_filter(array_map('trim', explode(',', strtolower($given)))));
            $matched = 0;
            foreach($correctItems as $ci){
                if(in_array($ci, $givenItems)) $matched++;
            }
            $earnedPts = count($correctItems) > 0 ? round($pts * ($matched / count($correctItems)), 2) : 0;
            $isCorrect = ($earnedPts >= ($pts * 0.5));
        } else {
            $isCorrect = (strcasecmp(trim($given), trim($correct)) === 0 && trim($given) !== '');
            $earnedPts = $isCorrect ? $pts : 0;
        }

        $questions[] = [
            'id'             => $qId,
            'question_text'  => $r['question_text'],
            'topic'          => $r['topic'] ?: 'General',
            'question_type'  => $type,
            'options'        => $opts,
            'correct_answer' => $correct,
            'points'         => $pts,
            'given_answer'   => $given,
            'is_correct'     => $isCorrect,
            'earned_points'  => $earnedPts
        ];
    }

    echo json_encode([
        'success'          => true,
        'quiz_id'          => $quiz_id,
        'student_code'     => $student_code,
        'student_name'     => trim(($sub['first_name'] ?? '') . ' ' . ($sub['last_name'] ?? '')),
        'score'            => floatval($sub['score']),
        'total_points'     => intval($sub['total_points']),
        'percentage'       => $sub['total_points'] > 0 ? round(($sub['score'] / $sub['total_points']) * 100, 1) : 0,
        'submitted_at'     => $sub['submitted_at'] ? date('M d, Y g:i A', strtotime($sub['submitted_at'])) : '—',
        'tab_switches'     => intval($sub['tab_switches'] ?? 0),
        'fullscreen_exits' => intval($sub['fullscreen_exits'] ?? 0),
        'questions'        => $questions
    ]);
    exit;
}

// ── Student / Teacher: Get quiz questions ───────────────────────────────────
if($action === 'get_questions'){
    $id = intval($_POST['quiz_id'] ?? 0);
    $qz = $conn->query("SELECT q.*, c.id AS cid FROM quizzes q LEFT JOIN classes c ON q.class_id=c.id WHERE q.id=$id");
    if(!$qz || $qz->num_rows === 0){ echo json_encode(['success'=>false,'msg'=>'Quiz not available']); exit; }
    $quiz = $qz->fetch_assoc();

    $isTeacherOrAdmin = in_array($role, ['TEACHER','ADMIN','SUPERADMIN']) || strcasecmp($quiz['teacher_code'] ?? '', $uc) === 0;

    if(!$isTeacherOrAdmin){
        if(empty($quiz['is_active'])){ echo json_encode(['success'=>false,'msg'=>'Quiz is currently inactive']); exit; }
        if(!empty($quiz['start_date'])){
            if(strtotime($quiz['start_date']) > time()){
                echo json_encode(['success'=>false,'msg'=>'This quiz is scheduled to start on ' . date('M d, Y g:i A', strtotime($quiz['start_date'])) . '. Please check back then!']);
                exit;
            }
        }
        if(!empty($quiz['due_date'])){
            if(strtotime($quiz['due_date']) < time()){
                echo json_encode(['success'=>false,'msg'=>'This quiz has expired and is no longer available']);
                exit;
            }
        }
        if(!empty($quiz['cid'])){
            $mem = $conn->query("SELECT id FROM class_members WHERE class_id={$quiz['cid']} AND user_code='$uc'");
            if(!$mem || $mem->num_rows === 0){ echo json_encode(['success'=>false,'msg'=>'Access denied']); exit; }
        }
    }

    // Already submitted?
    if(!$isTeacherOrAdmin){
        $done = $conn->query("SELECT score,total_points FROM quiz_submissions WHERE quiz_id=$id AND student_code='$uc'");
        if($done && $done->num_rows > 0){
            $sub = $done->fetch_assoc();
            echo json_encode(['success'=>true, 'already_submitted'=>true, 'msg'=>'Already submitted', 'score'=>floatval($sub['score']), 'total'=>intval($sub['total_points']), 'quiz'=>['title'=>$quiz['title'],'time_limit'=>$quiz['time_limit'],'instructions'=>$quiz['instructions'],'due_date'=>$quiz['due_date']]]);
            exit;
        }
    }

    // ── Attempt & Continuous Time / Violation Limit Tracking for Student ──
    $remaining_seconds = null;
    $current_tab_switches = 0;
    $saved_answers = new stdClass();

    if(!$isTeacherOrAdmin){
        $attQ = $conn->query("SELECT * FROM quiz_attempts WHERE quiz_id=$id AND student_code='$uc' AND status='in_progress' ORDER BY id DESC LIMIT 1");
        if($attQ && $attQ->num_rows > 0){
            $attempt = $attQ->fetch_assoc();
            $attempt_id = intval($attempt['id']);
            $started_time = strtotime($attempt['started_at']);
            $last_hb = !empty($attempt['last_heartbeat']) ? strtotime($attempt['last_heartbeat']) : $started_time;
            $now = time();

            // Disconnection gap in seconds since last active heartbeat/ping
            $disconnect_gap = $now - $last_hb;
            $total_paused = intval($attempt['total_paused_seconds'] ?? 0);

            // If disconnected for more than 15 seconds (connection drop / brownout / browser close):
            if($disconnect_gap > 15){
                // 15-minute max grace pause window = 900 seconds
                $max_grace_pause = 900;
                if($disconnect_gap <= $max_grace_pause){
                    // Disconnected for <= 15 minutes: entire disconnection duration is PAUSED (saved)
                    $total_paused += $disconnect_gap;
                } else {
                    // Disconnected for > 15 minutes: max 15 minutes (900s) are paused.
                    // Any offline time beyond 15 minutes continues running against quiz time limit.
                    $total_paused += $max_grace_pause;
                }
            }

            // Reconnecting/reloading page (brownout/internet loss) counts as +1 violation attempt towards 3 max limit
            $current_tab_switches = intval($attempt['tab_switches'] ?? 0) + 1;

            // Calculate active elapsed seconds (total wall time minus accumulated pause grace seconds)
            $total_wall_seconds = $now - $started_time;
            $active_elapsed_seconds = max(0, $total_wall_seconds - $total_paused);
            $time_limit_mins = intval($quiz['time_limit'] ?? 0);

            // Check if 3 violations reached
            if($current_tab_switches >= 3){
                $conn->query("UPDATE quiz_attempts SET tab_switches=$current_tab_switches, status='terminated' WHERE id=$attempt_id");
                $saved_ans_arr = json_decode($attempt['answers'] ?? '{}', true) ?: [];
                $auto_submit_score = 0; $auto_submit_total = 0;
                $auto_essay_map = [];

                // Fetch class module topics
                $cid = intval($quiz['cid'] ?? 0);
                $modTopics = [];
                if($cid > 0){
                    $mtq = $conn->query("SELECT title, topic FROM class_modules WHERE class_id=$cid");
                    if($mtq){ while($mr = $mtq->fetch_assoc()){ if(!empty($mr['topic'])) $modTopics[] = $mr['topic']; if(!empty($mr['title'])) $modTopics[] = $mr['title']; } }
                }

                $qs_sc = $conn->query("SELECT id,question_type,correct_answer,points,topic,question_text FROM quiz_questions WHERE quiz_id=$id");
                while($qrow = $qs_sc->fetch_assoc()){
                    $pts = floatval($qrow['points'] ?? 1);
                    $auto_submit_total += $pts;
                    $g_ans = trim((string)($saved_ans_arr[$qrow['id']] ?? ''));
                    $c_ans = trim((string)($qrow['correct_answer'] ?? ''));
                    $qtype = strtolower(trim($qrow['question_type'] ?? 'multiple_choice'));

                    if($qtype === 'essay'){
                        $eval = evaluateEssayTopicRelevance($g_ans, $qrow['topic'] ?? '', $qrow['question_text'] ?? '', $c_ans, $modTopics, $pts);
                        $auto_submit_score += $eval['score'];
                        $auto_essay_map[$qrow['id']] = $eval['score'];
                    } elseif($g_ans !== '' && strcasecmp($g_ans, $c_ans) === 0){
                        $auto_submit_score += $pts;
                    }
                }
                $auto_submit_score = round($auto_submit_score, 2);
                $ans_json = $conn->real_escape_string(json_encode($saved_ans_arr));
                $essay_json = $conn->real_escape_string(json_encode($auto_essay_map));

                $conn->query("ALTER TABLE quiz_submissions ADD COLUMN IF NOT EXISTS essay_scores text DEFAULT NULL");
                $conn->query("INSERT INTO quiz_submissions (quiz_id,student_code,answers,score,total_points,submitted_at,tab_switches,fullscreen_exits,essay_scores)
                              VALUES ($id,'$uc','$ans_json',$auto_submit_score,$auto_submit_total,NOW(),$current_tab_switches,0,'$essay_json')
                              ON DUPLICATE KEY UPDATE score=$auto_submit_score, essay_scores='$essay_json', tab_switches=$current_tab_switches");

                echo json_encode([
                    'success' => true,
                    'already_submitted' => true,
                    'max_violations_exceeded' => true,
                    'msg' => 'Maximum 3 violations (tab switches / page reloads) reached! Quiz automatically submitted.',
                    'score' => $auto_submit_score,
                    'total' => $auto_submit_total,
                    'quiz' => ['title'=>$quiz['title'],'time_limit'=>$quiz['time_limit'],'instructions'=>$quiz['instructions']]
                ]);
                exit;
            }

            // Calculate remaining time with 15-min pause grace applied
            if($time_limit_mins > 0){
                $total_limit_secs = $time_limit_mins * 60;
                $remaining_seconds = $total_limit_secs - $active_elapsed_seconds;

                if($remaining_seconds <= 0){
                    $conn->query("UPDATE quiz_attempts SET status='submitted' WHERE id=$attempt_id");
                    $saved_ans_arr = json_decode($attempt['answers'] ?? '{}', true) ?: [];
                    $auto_submit_score = 0; $auto_submit_total = 0;
                    $auto_essay_map = [];

                    $cid = intval($quiz['cid'] ?? 0);
                    $modTopics = [];
                    if($cid > 0){
                        $mtq = $conn->query("SELECT title, topic FROM class_modules WHERE class_id=$cid");
                        if($mtq){ while($mr = $mtq->fetch_assoc()){ if(!empty($mr['topic'])) $modTopics[] = $mr['topic']; if(!empty($mr['title'])) $modTopics[] = $mr['title']; } }
                    }

                    $qs_sc = $conn->query("SELECT id,question_type,correct_answer,points,topic,question_text FROM quiz_questions WHERE quiz_id=$id");
                    while($qrow = $qs_sc->fetch_assoc()){
                        $pts = floatval($qrow['points'] ?? 1);
                        $auto_submit_total += $pts;
                        $g_ans = trim((string)($saved_ans_arr[$qrow['id']] ?? ''));
                        $c_ans = trim((string)($qrow['correct_answer'] ?? ''));
                        $qtype = strtolower(trim($qrow['question_type'] ?? 'multiple_choice'));

                        if($qtype === 'essay'){
                            $eval = evaluateEssayTopicRelevance($g_ans, $qrow['topic'] ?? '', $qrow['question_text'] ?? '', $c_ans, $modTopics, $pts);
                            $auto_submit_score += $eval['score'];
                            $auto_essay_map[$qrow['id']] = $eval['score'];
                        } elseif($g_ans !== '' && strcasecmp($g_ans, $c_ans) === 0){
                            $auto_submit_score += $pts;
                        }
                    }
                    $auto_submit_score = round($auto_submit_score, 2);
                    $ans_json = $conn->real_escape_string(json_encode($saved_ans_arr));
                    $essay_json = $conn->real_escape_string(json_encode($auto_essay_map));

                    $conn->query("ALTER TABLE quiz_submissions ADD COLUMN IF NOT EXISTS essay_scores text DEFAULT NULL");
                    $conn->query("INSERT INTO quiz_submissions (quiz_id,student_code,answers,score,total_points,submitted_at,tab_switches,fullscreen_exits,essay_scores)
                                  VALUES ($id,'$uc','$ans_json',$auto_submit_score,$auto_submit_total,NOW(),$current_tab_switches,0,'$essay_json')
                                  ON DUPLICATE KEY UPDATE score=$auto_submit_score, essay_scores='$essay_json'");

                    echo json_encode([
                        'success' => true,
                        'already_submitted' => true,
                        'time_expired' => true,
                        'msg' => 'Quiz time expired! Your answers have been submitted.',
                        'score' => $auto_submit_score,
                        'total' => $auto_submit_total,
                        'quiz' => ['title'=>$quiz['title'],'time_limit'=>$quiz['time_limit'],'instructions'=>$quiz['instructions']]
                    ]);
                    exit;
                }
            }

            $conn->query("UPDATE quiz_attempts SET last_heartbeat=NOW(), total_paused_seconds=$total_paused, tab_switches=$current_tab_switches WHERE id=$attempt_id");
            $saved_answers = json_decode($attempt['answers'] ?? '{}') ?: new stdClass();
        } else {
            // First time starting attempt
            $conn->query("INSERT INTO quiz_attempts (quiz_id, student_code, started_at, last_heartbeat, total_paused_seconds, tab_switches, status)
                          VALUES ($id, '$uc', NOW(), NOW(), 0, 0, 'in_progress')");
            $time_limit_mins = intval($quiz['time_limit'] ?? 0);
            $remaining_seconds = $time_limit_mins > 0 ? ($time_limit_mins * 60) : null;
            $current_tab_switches = 0;
            $saved_answers = new stdClass();
        }
    }

    // 1. Group questions by format/type in standard section progression
    $formatOrder = [
        'multiple_choice'     => 'Multiple Choice',
        'true_false'          => 'True or False',
        'modified_true_false' => 'Modified True or False',
        'identification'      => 'Identification',
        'enumeration'         => 'Enumeration',
        'essay'               => 'Essay'
    ];

    $qs = $conn->query("SELECT id,question_text,question_type,options,points FROM quiz_questions WHERE quiz_id=$id ORDER BY id");
    $questionGroups = [];
    while($r = $qs->fetch_assoc()){
        $rawOpts = $r['options'] ?? '';
        $decodedOpts = json_decode($rawOpts, true);
        if(!is_array($decodedOpts) && !empty($rawOpts)){
            if(strpos($rawOpts, ',') !== false){
                $decodedOpts = array_map('trim', explode(',', $rawOpts));
            } else {
                $decodedOpts = [$rawOpts];
            }
        }
        $rawOptsArr = is_array($decodedOpts) ? array_values(array_filter($decodedOpts, function($o){ return $o !== ''; })) : [];

        // Strip baked-in letter prefixes (e.g. "A. Brain" -> "Brain") so shuffle doesn't produce "A. C. Heart"
        $cleanOpts = [];
        foreach($rawOptsArr as $optItem){
            $cleanOpts[] = preg_replace('/^[a-zA-Z0-9][\.\)\:\-\s]+/u', '', trim($optItem));
        }
        $r['options'] = $cleanOpts;

        $type = strtolower(trim($r['question_type'] ?? 'multiple_choice'));
        if($type === 'tf' || $type === 'boolean') $type = 'true_false';
        if($type === 'mtf') $type = 'modified_true_false';
        if($type === 'id' || $type === 'blank') $type = 'identification';
        if($type === 'enum') $type = 'enumeration';
        if($type === 'mc') $type = 'multiple_choice';

        if($type === 'true_false' && empty($r['options'])){
            $r['options'] = ['True', 'False'];
        }

        if(!isset($questionGroups[$type])) $questionGroups[$type] = [];
        $questionGroups[$type][] = $r;
    }

    // 2. Auto-shuffle within each format group (Multiple Choice shuffled with Multiple Choice, etc.)
    // Enabled by default unless explicitly disabled
    $doShuffleQ = (!isset($quiz['shuffle_questions']) || $quiz['shuffle_questions'] != '0');
    $doShuffleA = (!isset($quiz['shuffle_answers']) || $quiz['shuffle_answers'] != '0');

    if($doShuffleQ){
        foreach($questionGroups as &$group){
            shuffle($group);
        }
        unset($group);
    }

    // 3. Assemble questions by section format order
    $questions = [];
    foreach(array_keys($formatOrder) as $fKey){
        if(isset($questionGroups[$fKey])){
            $questions = array_merge($questions, $questionGroups[$fKey]);
            unset($questionGroups[$fKey]);
        }
    }
    foreach($questionGroups as $remGroup){
        $questions = array_merge($questions, $remGroup);
    }

    // 4. Auto-shuffle Multiple Choice options
    if($doShuffleA){
        foreach($questions as &$q){
            $qType = strtolower(trim($q['question_type'] ?? ''));
            if(($qType === 'multiple_choice' || $qType === 'mc') && !empty($q['options']) && count($q['options']) > 1){
                shuffle($q['options']);
            }
        }
        unset($q);
    }

    echo json_encode([
        'success' => true,
        'quiz' => ['title'=>$quiz['title'],'time_limit'=>$quiz['time_limit'],'instructions'=>$quiz['instructions'],'due_date'=>$quiz['due_date']],
        'questions' => $questions,
        'remaining_seconds' => $remaining_seconds,
        'tab_switches' => $current_tab_switches,
        'saved_answers' => $saved_answers
    ]);
    exit;
}

// ── Student: Heartbeat Ping & Save Draft Answers ───────────────────────────
if($action === 'heartbeat' || $action === 'save_draft'){
    $quiz_id = intval($_POST['quiz_id'] ?? 0);
    $answers = isset($_POST['answers']) ? json_decode($_POST['answers'], true) : null;
    if($answers !== null){
        $ans_json = $conn->real_escape_string(json_encode($answers));
        $conn->query("UPDATE quiz_attempts SET answers='$ans_json', last_heartbeat=NOW() WHERE quiz_id=$quiz_id AND student_code='$uc' AND status='in_progress'");
    } else {
        $conn->query("UPDATE quiz_attempts SET last_heartbeat=NOW() WHERE quiz_id=$quiz_id AND student_code='$uc' AND status='in_progress'");
    }
    echo json_encode(['success'=>true]);
    exit;
}

// ── Student: Log Violation (Tab Switch) ───────────────────────────────────
if($action === 'log_violation'){
    $quiz_id = intval($_POST['quiz_id'] ?? 0);
    $conn->query("UPDATE quiz_attempts SET tab_switches = tab_switches + 1 WHERE quiz_id=$quiz_id AND student_code='$uc' AND status='in_progress'");
    $chk = $conn->query("SELECT tab_switches FROM quiz_attempts WHERE quiz_id=$quiz_id AND student_code='$uc' AND status='in_progress' ORDER BY id DESC LIMIT 1");
    $sw = 0;
    if($chk && $chk->num_rows > 0){
        $sw = intval($chk->fetch_assoc()['tab_switches']);
    }
    $limit_reached = ($sw >= 3);
    echo json_encode(['success'=>true, 'tab_switches'=>$sw, 'limit_reached'=>$limit_reached]);
    exit;
}

// ── Student / Teacher: Submit Quiz ──────────────────────────────────────────
if($action === 'submit'){
    $quiz_id = intval($_POST['quiz_id'] ?? 0);
    $answers = json_decode($_POST['answers'] ?? '{}', true);

    $chk = $conn->query("SELECT id FROM quiz_submissions WHERE quiz_id=$quiz_id AND student_code='$uc'");
    if($chk->num_rows > 0){ echo json_encode(['success'=>false,'msg'=>'Already submitted']); exit; }

    // Get quiz details and check start / expiration
    $qz = $conn->query("SELECT q.class_id, q.start_date, q.due_date, q.title FROM quizzes q WHERE q.id=$quiz_id");
    if(!$qz || $qz->num_rows === 0){ echo json_encode(['success'=>false,'msg'=>'Quiz not found']); exit; }
    $quiz = $qz->fetch_assoc();
    $class_id = intval($quiz['class_id'] ?? 0);

    if(!empty($quiz['start_date'])){
        if(strtotime($quiz['start_date']) > time()){
            echo json_encode(['success'=>false,'msg'=>'This quiz has not started yet.']);
            exit;
        }
    }
    if(!empty($quiz['due_date'])){
        if(strtotime($quiz['due_date']) < time()){
            echo json_encode(['success'=>false,'msg'=>'This quiz has expired. Submissions are no longer allowed.']);
            exit;
        }
    }

    // Get all module topics & titles for this class to evaluate essay connection
    $moduleTopics = [];
    if($class_id > 0){
        $mtq = $conn->query("SELECT title, topic FROM class_modules WHERE class_id=$class_id");
        if($mtq){
            while($mr = $mtq->fetch_assoc()){
                if(!empty($mr['topic'])) $moduleTopics[] = trim($mr['topic']);
                if(!empty($mr['title'])) $moduleTopics[] = trim($mr['title']);
            }
        }
    }

    $parseOptIdx = function($val, $opts){
        $s = trim((string)$val);
        if(!$s) return -1;
        if(strlen($s) === 1 && ctype_alpha($s)){
            $idx = ord(strtoupper($s)) - 65;
            if(isset($opts[$idx])) return $idx;
        }
        if(preg_match('/^([a-zA-Z])[\.\)\:\-\s]+/i', $s, $m)){
            $idx = ord(strtoupper($m[1])) - 65;
            if(isset($opts[$idx])) return $idx;
        }
        if(is_numeric($s) && isset($opts[intval($s)])){
            return intval($s);
        }
        $cleanVal = strtolower(trim(preg_replace('/^[a-zA-Z0-9][\.\)\:\-\s]+/i', '', $s)));
        foreach($opts as $k => $optText){
            $cleanOpt = strtolower(trim(preg_replace('/^[a-zA-Z0-9][\.\)\:\-\s]+/i', '', $optText)));
            if(strcasecmp(trim($optText), $s) === 0 || $cleanOpt === $cleanVal || $cleanOpt === strtolower($s) || strtolower($optText) === $cleanVal){
                return $k;
            }
        }
        return -1;
    };

    // Auto-grade + track per-topic performance
    $qs = $conn->query("SELECT id,question_type,correct_answer,points,topic,options,question_text FROM quiz_questions WHERE quiz_id=$quiz_id");
    $score = 0; $total = 0;
    $topic_scores = []; // key: topic, value: [earned, available]
    $essay_scores_map = [];

    while($q = $qs->fetch_assoc()){
        $qId = intval($q['id']);
        $pts = floatval($q['points'] ?? 1);
        $total += $pts;
        $topic = trim($q['topic'] ?? '');
        if(!$topic || strtolower($topic) === 'general') {
            $topic = trim($quiz['title'] ?? 'General');
        }
        $q_earned = 0;
        $given  = trim((string)($answers[$qId] ?? ''));
        $correct= trim((string)($q['correct_answer'] ?? ''));
        $type   = strtolower(trim($q['question_type'] ?? 'multiple_choice'));

        if($given === '') {
            // No answer, skip but still track available points
        } elseif($type === 'essay'){
            $eval = evaluateEssayTopicRelevance($given, $topic, $q['question_text'] ?? '', $correct, $moduleTopics, $pts);
            $q_earned = $eval['score'];
            $score += $q_earned;
            $essay_scores_map[$qId] = $q_earned;
        } elseif($type === 'multiple_choice'){
            $opts = json_decode($q['options'] ?? '[]', true) ?: [];
            $cIdx = $parseOptIdx($correct, $opts);
            $gIdx = $parseOptIdx($given, $opts);
            if($cIdx >= 0 && $gIdx >= 0 && $cIdx === $gIdx){
                $q_earned = $pts;
                $score += $q_earned;
            } elseif(strcasecmp($given, $correct) === 0 && $given !== ''){
                $q_earned = $pts;
                $score += $q_earned;
            }
        } elseif($type === 'true_false'){
            $nG = strtolower($given); $nC = strtolower($correct);
            if(in_array($nG, ['t','true','1'])) $nG = 'true';
            elseif(in_array($nG, ['f','false','0'])) $nG = 'false';
            if(in_array($nC, ['t','true','1'])) $nC = 'true';
            elseif(in_array($nC, ['f','false','0'])) $nC = 'false';
            if($nG !== '' && $nG === $nC){
                $q_earned = $pts;
                $score += $q_earned;
            }
        } elseif($type === 'enumeration'){
            $correctItems = array_values(array_filter(array_map('trim', explode(',', strtolower($correct)))));
            $givenItems   = array_values(array_filter(array_map('trim', explode(',', strtolower($given)))));
            $matched = 0;
            foreach($correctItems as $ci){
                if(in_array($ci, $givenItems)) $matched++;
            }
            if(count($correctItems) > 0){
                $q_earned = round($pts * ($matched / count($correctItems)), 2);
                $score += $q_earned;
            }
        } else {
            // Identification, Modified True/False
            if(strcasecmp($given, $correct) === 0 && $given !== '') {
                $q_earned = $pts;
                $score += $q_earned;
            }
        }

        // Track per topic
        if($topic) {
            if(!isset($topic_scores[$topic])) $topic_scores[$topic] = ['earned' => 0, 'available' => 0];
            $topic_scores[$topic]['earned'] += $q_earned;
            $topic_scores[$topic]['available'] += $pts;
        }
    }

    $score = round($score, 2);

    // Update topic_performance table
    foreach($topic_scores as $topic => $data){
        $t_earned = floatval($data['earned']);
        $t_available = floatval($data['available']);
        $t_topic = $conn->real_escape_string($topic);
        $conn->query("INSERT INTO topic_performance (class_id,student_code,topic,total_points_earned,total_points_available,attempts,last_attempt)
                      VALUES ($class_id,'$uc','$t_topic',$t_earned,$t_available,1,NOW())
                      ON DUPLICATE KEY UPDATE
                        total_points_earned = total_points_earned + $t_earned,
                        total_points_available = total_points_available + $t_available,
                        attempts = attempts + 1,
                        last_attempt = NOW()");
    }

    // Update class_topic_difficulty (refresh average for class)
    foreach($topic_scores as $topic => $data){
        $t_topic = $conn->real_escape_string($topic);
        $conn->query("INSERT INTO class_topic_difficulty (class_id, topic, avg_score_pct, total_attempts)
                      SELECT $class_id, '$t_topic',
                             COALESCE(SUM(total_points_earned) / NULLIF(SUM(total_points_available),0)*100, 0),
                             SUM(attempts)
                      FROM topic_performance
                      WHERE class_id=$class_id AND topic='$t_topic'
                      ON DUPLICATE KEY UPDATE
                        avg_score_pct = VALUES(avg_score_pct),
                        total_attempts = VALUES(total_attempts)");
    }

    $ans_json = $conn->real_escape_string(json_encode($answers));
    $essay_scores_json = $conn->real_escape_string(json_encode($essay_scores_map));
    $tab_sw   = intval($_POST['tab_switches'] ?? 0);
    $fs_exits = intval($_POST['fullscreen_exits'] ?? 0);

    $conn->query("ALTER TABLE quiz_submissions ADD COLUMN IF NOT EXISTS tab_switches int(11) DEFAULT 0");
    $conn->query("ALTER TABLE quiz_submissions ADD COLUMN IF NOT EXISTS fullscreen_exits int(11) DEFAULT 0");
    $conn->query("ALTER TABLE quiz_submissions ADD COLUMN IF NOT EXISTS essay_scores text DEFAULT NULL");

    $conn->query("INSERT INTO quiz_submissions (quiz_id,student_code,answers,score,total_points,submitted_at,tab_switches,fullscreen_exits,essay_scores)
                  VALUES ($quiz_id,'$uc','$ans_json',$score,$total,NOW(),$tab_sw,$fs_exits,'$essay_scores_json')
                  ON DUPLICATE KEY UPDATE score=$score, essay_scores='$essay_scores_json', tab_switches=$tab_sw, fullscreen_exits=$fs_exits");

    $conn->query("UPDATE quiz_attempts SET status='submitted', tab_switches=$tab_sw WHERE quiz_id=$quiz_id AND student_code='$uc' AND status='in_progress'");

    // ── Auto-sync quiz score into class_record_scores ────────────────────
    $syncQ = $conn->query("SELECT col.id, col.max_score, q.term FROM class_record_columns col
                           JOIN quizzes q ON col.quiz_id = q.id
                           WHERE col.quiz_id = $quiz_id
                             AND col.class_id = $class_id
                           LIMIT 1");
    if($syncQ && $syncQ->num_rows > 0){
        $syncRow = $syncQ->fetch_assoc();
        $col_id   = intval($syncRow['id']);
        $maxScore = floatval($syncRow['max_score']);
        $scaledScore = ($total > 0 && $maxScore > 0)
            ? round(($score / $total) * $maxScore, 2)
            : $score;
        $conn->query("INSERT INTO class_record_scores (column_id, class_id, student_code, score)
                      VALUES ($col_id, $class_id, '$uc', $scaledScore)
                      ON DUPLICATE KEY UPDATE score = $scaledScore");
    }

    echo json_encode(['success'=>true,'score'=>$score,'total'=>$total,'msg'=>"Score: $score / $total"]);
    exit;
}

// ── Teacher: Allow Student to Retake Quiz (Reset Attempt) ────────────────────
if(($action === 'allow_retake' || $action === 'reset_student_quiz') && ($role === 'TEACHER' || $role === 'ADMIN')){
    $quiz_id = intval($_POST['quiz_id'] ?? $_GET['quiz_id'] ?? 0);
    $student_code = trim($conn->real_escape_string($_POST['student_code'] ?? $_GET['student_code'] ?? ''));

    if(!$quiz_id || empty($student_code)){
        if(ob_get_length()) ob_clean();
        echo json_encode(['success' => false, 'msg' => 'Quiz ID and Student Code are required']);
        exit;
    }

    $qzQ = $conn->query("SELECT id, title, teacher_code, class_id FROM quizzes WHERE id=$quiz_id");
    if(!$qzQ || $qzQ->num_rows === 0){
        if(ob_get_length()) ob_clean();
        echo json_encode(['success' => false, 'msg' => 'Quiz not found']);
        exit;
    }
    $quizRow = $qzQ->fetch_assoc();
    $qTitle = $conn->real_escape_string($quizRow['title']);
    $tCode  = $conn->real_escape_string($quizRow['teacher_code']);

    if($role === 'TEACHER' && $tCode !== $uc){
        $cOwn = $conn->query("SELECT id FROM classes WHERE id=".intval($quizRow['class_id'])." AND teacher_code='$uc'");
        if(!$cOwn || $cOwn->num_rows === 0){
            if(ob_get_length()) ob_clean();
            echo json_encode(['success' => false, 'msg' => 'Unauthorized']);
            exit;
        }
    }

    $linkedIds = [$quiz_id];
    $lq = $conn->query("SELECT id FROM quizzes WHERE title='$qTitle' AND teacher_code='$tCode'");
    if($lq){
        while($lr = $lq->fetch_assoc()){
            $linkedIds[] = intval($lr['id']);
        }
    }
    $linkedIdsList = implode(',', array_unique($linkedIds));

    // 1. Delete quiz submission
    $conn->query("DELETE FROM quiz_submissions WHERE quiz_id IN ($linkedIdsList) AND student_code='$student_code'");

    // 2. Delete / reset quiz attempts
    $conn->query("DELETE FROM quiz_attempts WHERE quiz_id IN ($linkedIdsList) AND student_code='$student_code'");

    // 3. Clear score from class record
    $conn->query("DELETE crs FROM class_record_scores crs
                  JOIN class_record_columns crc ON crs.column_id = crc.id
                  WHERE crc.quiz_id IN ($linkedIdsList) AND crs.student_code='$student_code'");

    if(ob_get_length()) ob_clean();
    echo json_encode([
        'success' => true,
        'msg' => "Quiz attempt reset successfully. The student ($student_code) is now allowed to retake the quiz."
    ]);
    exit;
}

echo json_encode(['success'=>false,'msg'=>'Invalid action']);
