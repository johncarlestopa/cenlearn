<?php
session_start();
include '../includes/conn.php';
header('Content-Type: application/json');

if(empty($_SESSION['user'])){ echo json_encode(['success'=>false,'msg'=>'Not logged in']); exit; }
$user   = $_SESSION['user'];
$uc     = $conn->real_escape_string($user['user_code']);
$role   = strtoupper($user['user_group']);
$action = $_GET['action'] ?? '';

// ── Assignment Submissions (teacher) ──────────────────────────────────────
if($action === 'submissions' && $role === 'TEACHER'){
    $assign_id = intval($_GET['assignment_id'] ?? 0);
    // Verify ownership
    $q = $conn->query("SELECT id FROM assignments WHERE id=$assign_id AND teacher_code='$uc'");
    if($q->num_rows === 0){ echo json_encode(['success'=>false,'msg'=>'Unauthorized']); exit; }

    $res = $conn->query("
        SELECT s.*, u.first_name, u.last_name, u.user_code AS student_code
        FROM assignment_submissions s
        LEFT JOIN users u ON s.student_code = u.user_code
        WHERE s.assignment_id = $assign_id
        ORDER BY s.submitted_at DESC
    ");
    $subs = [];
    while($r = $res->fetch_assoc()){
        $subs[] = [
            'id'           => $r['id'],
            'student_code' => $r['student_code'],
            'student_name' => $r['first_name'].' '.$r['last_name'],
            'file_name'    => $r['file_name'],
            'original_name'=> $r['original_name'],
            'remarks'      => $r['remarks'],
            'grade'        => $r['grade'],
            'submitted_at' => date('M d, Y g:i A', strtotime($r['submitted_at'])),
        ];
    }
    echo json_encode(['success'=>true,'submissions'=>$subs]);
    exit;
}

// ── Quiz Results (teacher) ────────────────────────────────────────────────
if($action === 'quiz_results' && $role === 'TEACHER'){
    $quiz_id = intval($_GET['quiz_id'] ?? 0);
    $q = $conn->query("SELECT id FROM quizzes WHERE id=$quiz_id AND teacher_code='$uc'");
    if($q->num_rows === 0){ echo json_encode(['success'=>false,'msg'=>'Unauthorized']); exit; }

    $res = $conn->query("
        SELECT s.*, u.first_name, u.last_name, u.user_code AS student_code
        FROM quiz_submissions s
        LEFT JOIN users u ON s.student_code = u.user_code
        WHERE s.quiz_id = $quiz_id
        ORDER BY s.score DESC
    ");
    $subs = [];
    while($r = $res->fetch_assoc()){
        $subs[] = [
            'student_code'     => $r['student_code'],
            'student_name'     => $r['first_name'].' '.$r['last_name'],
            'score'            => $r['score'],
            'total_points'     => $r['total_points'],
            'submitted_at'     => $r['submitted_at'] ? date('M d, Y g:i A', strtotime($r['submitted_at'])) : '—',
            'tab_switches'     => intval($r['tab_switches'] ?? 0),
            'fullscreen_exits' => intval($r['fullscreen_exits'] ?? 0),
        ];
    }
    echo json_encode(['success'=>true,'submissions'=>$subs]);
    exit;
}

// ── Student Answers Detail (teacher) ─────────────────────────────────────
if($action === 'student_answers' && $role === 'TEACHER'){
    $quiz_id      = intval($_GET['quiz_id'] ?? 0);
    $student_code = $conn->real_escape_string($_GET['student_code'] ?? '');

    // Verify teacher owns this quiz
    $q = $conn->query("SELECT id,title FROM quizzes WHERE id=$quiz_id AND teacher_code='$uc'");
    if($q->num_rows === 0){ echo json_encode(['success'=>false,'msg'=>'Unauthorized']); exit; }

    // Get submission
    $sub = $conn->query("
        SELECT s.answers, s.score, s.total_points, s.tab_switches, s.fullscreen_exits, s.submitted_at,
               u.first_name, u.last_name
        FROM quiz_submissions s
        LEFT JOIN users u ON s.student_code = u.user_code
        WHERE s.quiz_id=$quiz_id AND s.student_code='$student_code'
    ")->fetch_assoc();
    if(!$sub){ echo json_encode(['success'=>false,'msg'=>'Submission not found']); exit; }

    $answers = json_decode($sub['answers'] ?? '{}', true);

    // Get questions with correct answers
    $qs = $conn->query("SELECT id,question_text,question_type,options,correct_answer,points FROM quiz_questions WHERE quiz_id=$quiz_id ORDER BY id");
    $questions = [];
    while($r = $qs->fetch_assoc()){
        $opts       = json_decode($r['options'] ?? '[]', true);
        $given      = $answers[$r['id']] ?? '';
        $correct    = $r['correct_answer'] ?? '';
        $type       = $r['question_type'];

        // Determine if correct
        $isCorrect = false;
        $earnedPts = 0;
        if($type === 'essay'){
            $isCorrect = null; // manual
        } elseif($type === 'enumeration'){
            $correctItems = array_map('trim', explode(',', strtolower($correct)));
            $givenItems   = array_map('trim', explode(',', strtolower($given)));
            $matched = 0;
            foreach($correctItems as $ci){ if(in_array($ci,$givenItems)) $matched++; }
            $earnedPts = count($correctItems)>0 ? round($r['points']*($matched/count($correctItems)),2) : 0;
            $isCorrect = $earnedPts >= $r['points'];
        } elseif($type === 'modified_true_false'){
            $isCorrect = null; // manual
        } else {
            $isCorrect = strtolower(trim($given)) === strtolower(trim($correct));
            $earnedPts = $isCorrect ? $r['points'] : 0;
        }

        $questions[] = [
            'id'            => $r['id'],
            'question_text' => $r['question_text'],
            'question_type' => $type,
            'options'       => $opts,
            'correct_answer'=> $correct,
            'points'        => $r['points'],
            'given_answer'  => $given,
            'is_correct'    => $isCorrect,
            'earned_points' => $earnedPts,
        ];
    }

    echo json_encode([
        'success'          => true,
        'student_name'     => $sub['first_name'].' '.$sub['last_name'],
        'score'            => $sub['score'],
        'total_points'     => $sub['total_points'],
        'submitted_at'     => $sub['submitted_at'] ? date('M d, Y g:i A', strtotime($sub['submitted_at'])) : '—',
        'tab_switches'     => intval($sub['tab_switches'] ?? 0),
        'fullscreen_exits' => intval($sub['fullscreen_exits'] ?? 0),
        'questions'        => $questions,
    ]);
    exit;
}

echo json_encode(['success'=>false,'msg'=>'Invalid action']);
