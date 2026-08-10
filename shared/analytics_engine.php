<?php
/**
 * CenLearn Predictive Analytics Engine
 * ======================================
 * Hybrid scoring: Rule-based engine + ML model (Python/Flask).
 *
 * Rule-based weights (0–100 risk score):
 *   Quiz performance      30 pts
 *   Assignment grades     25 pts
 *   Missed assignments    20 pts
 *   Live attendance rate  15 pts
 *   Late submissions      10 pts
 *
 * ML model (Random Forest via Python API):
 *   - Trained on the same 5 features
 *   - Returns a predicted risk level + confidence
 *   - If the API is unreachable, falls back to rule-based only
 *
 * Risk Levels:
 *   0–30   = On Track        (green)
 *   31–55  = Needs Attention (yellow)
 *   56–75  = At Risk         (orange)
 *   76–100 = High Risk       (red)
 */

// ── ML API endpoint (configurable via environment or fallback to local port) ──
if (!defined('ML_API_URL')) {
    define('ML_API_URL', getenv('ML_API_URL') ?: 'http://127.0.0.1:5001/predict');
}
if (!defined('ML_API_BATCH_URL')) {
    define('ML_API_BATCH_URL', getenv('ML_API_BATCH_URL') ?: 'http://127.0.0.1:5001/predict_batch');
}
if (!defined('ML_API_TIMEOUT')) {
    define('ML_API_TIMEOUT', 2);   // seconds — fast timeout so UI never hangs
}

if (!function_exists('cenlearn_risk_score')):

// ── Internal: call the Python ML API in batch ───────────────────────────
function _ml_predict_batch(array $batch): ?array {
    $payload = json_encode($batch);
    $ctx = stream_context_create([
        'http' => [
            'method'        => 'POST',
            'header'        => "Content-Type: application/json\r\nContent-Length: " . strlen($payload) . "\r\n",
            'content'       => $payload,
            'timeout'       => ML_API_TIMEOUT,
            'ignore_errors' => true,
        ],
    ]);
    $raw = @file_get_contents(ML_API_BATCH_URL, false, $ctx);
    if ($raw === false) return null;
    $decoded = json_decode($raw, true);
    if (!is_array($decoded) || !empty($decoded['error'])) return null;
    return $decoded;
}

// ── Internal: call the Python ML API ─────────────────────────────────────
function _ml_predict(array $features): ?array {
    $payload = json_encode($features);
    $ctx = stream_context_create([
        'http' => [
            'method'        => 'POST',
            'header'        => "Content-Type: application/json\r\nContent-Length: " . strlen($payload) . "\r\n",
            'content'       => $payload,
            'timeout'       => ML_API_TIMEOUT,
            'ignore_errors' => true,
        ],
    ]);
    $raw = @file_get_contents(ML_API_URL, false, $ctx);
    if ($raw === false) return null;
    $decoded = json_decode($raw, true);
    if (!is_array($decoded) || !empty($decoded['error'])) return null;
    return $decoded;
}

// ── Map numeric score to risk metadata ───────────────────────────────────
function _risk_meta(int $score): array {
    $score = min(100, max(0, $score));
    if ($score <= 30)     return ['level'=>'on_track',  'label'=>'On Track',        'color'=>'#10b981','bg'=>'#dcfce7','textColor'=>'#166534'];
    if ($score <= 55)     return ['level'=>'attention', 'label'=>'Needs Attention', 'color'=>'#f59e0b','bg'=>'#fef3c7','textColor'=>'#92400e'];
    if ($score <= 75)     return ['level'=>'at_risk',   'label'=>'At Risk',         'color'=>'#f97316','bg'=>'#ffedd5','textColor'=>'#9a3412'];
    return                       ['level'=>'high_risk', 'label'=>'High Risk',       'color'=>'#ef4444','bg'=>'#fee2e2','textColor'=>'#991b1b'];
}

/**
 * Compute risk score for a single student (optionally scoped to one class).
 *
 * @param  mysqli  $conn
 * @param  string  $student_code
 * @param  int|null $class_id
 * @return array
 */
function cenlearn_risk_score($conn, $student_code, $class_id = null): array {
    $uc          = $conn->real_escape_string($student_code);
    $cid         = $class_id ? intval($class_id) : null;
    $classFilter = $cid ? "AND c.id = $cid" : "";

    $rule_score = 0;
    $breakdown  = [];

    // ── 1. Quiz Performance (30 pts) ─────────────────────────────────────
    $qr = $conn->query("
        SELECT AVG(qs.score / NULLIF(qs.total_points,0)) AS avg_pct,
               COUNT(qs.id) AS taken
        FROM quiz_submissions qs
        JOIN quizzes q ON qs.quiz_id = q.id
        JOIN classes c ON q.class_id = c.id
        WHERE qs.student_code = '$uc'
          AND qs.total_points > 0
          $classFilter
    ");
    $qd      = $qr->fetch_assoc();
    $quizAvg = $qd['taken'] > 0 ? floatval($qd['avg_pct']) : null;
    if ($quizAvg !== null) {
        $quizPenalty = $quizAvg >= 0.60 ? 0 : round((0.60 - $quizAvg) / 0.60 * 30);
        $rule_score += $quizPenalty;
        $breakdown['quiz'] = [
            'label'  => 'Quiz Performance',
            'value'  => round($quizAvg * 100, 1) . '%',
            'penalty'=> $quizPenalty, 'max'=>30,
            'taken'  => intval($qd['taken']),
            'status' => $quizAvg >= 0.75 ? 'good' : ($quizAvg >= 0.50 ? 'warn' : 'bad'),
        ];
    } else {
        $quizAvg = 0.5;   // neutral for ML
        $breakdown['quiz'] = ['label'=>'Quiz Performance','value'=>'No data','penalty'=>0,'max'=>30,'taken'=>0,'status'=>'neutral'];
    }

    // ── 2. Assignment Grades (25 pts) ────────────────────────────────────
    $ar = $conn->query("
        SELECT AVG(s.grade / NULLIF(a.points,0)) AS avg_pct,
               COUNT(s.id) AS graded
        FROM assignment_submissions s
        JOIN assignments a ON s.assignment_id = a.id
        JOIN classes c ON a.class_id = c.id
        WHERE s.student_code = '$uc'
          AND s.grade IS NOT NULL
          AND a.points > 0
          $classFilter
    ");
    $ad        = $ar->fetch_assoc();
    $assignAvg = $ad['graded'] > 0 ? floatval($ad['avg_pct']) : null;
    if ($assignAvg !== null) {
        $assignPenalty = $assignAvg >= 0.60 ? 0 : round((0.60 - $assignAvg) / 0.60 * 25);
        $rule_score += $assignPenalty;
        $breakdown['assignment_grade'] = [
            'label'  => 'Assignment Grades',
            'value'  => round($assignAvg * 100, 1) . '%',
            'penalty'=> $assignPenalty, 'max'=>25,
            'graded' => intval($ad['graded']),
            'status' => $assignAvg >= 0.75 ? 'good' : ($assignAvg >= 0.50 ? 'warn' : 'bad'),
        ];
    } else {
        $assignAvg = 0.5;
        $breakdown['assignment_grade'] = ['label'=>'Assignment Grades','value'=>'No data','penalty'=>0,'max'=>25,'graded'=>0,'status'=>'neutral'];
    }

    // ── 3. Missed Assignments (20 pts) ───────────────────────────────────
    $mr = $conn->query("
        SELECT COUNT(*) AS missed
        FROM assignments a
        JOIN classes c ON a.class_id = c.id
        JOIN class_members cm ON cm.class_id = c.id AND cm.user_code = '$uc'
        WHERE NOT EXISTS (
            SELECT 1 FROM assignment_submissions s
            WHERE s.assignment_id = a.id AND s.student_code = '$uc'
        )
        AND (a.due_date IS NULL OR a.due_date < NOW())
        $classFilter
    ");
    $missed     = intval($mr->fetch_assoc()['missed']);
    $missPenalty = min($missed * 5, 20);
    $rule_score += $missPenalty;
    $breakdown['missed'] = [
        'label'  => 'Missed Assignments',
        'value'  => $missed . ' missed',
        'penalty'=> $missPenalty, 'max'=>20,
        'count'  => $missed,
        'status' => $missed === 0 ? 'good' : ($missed <= 2 ? 'warn' : 'bad'),
    ];

    // ── 4. Live Attendance Rate (15 pts) ─────────────────────────────────
    $lr = $conn->query("
        SELECT COUNT(DISTINCT ls.id) AS total_sessions,
               COUNT(DISTINCT la.session_id) AS attended
        FROM live_sessions ls
        JOIN classes c ON ls.class_id = c.id
        JOIN class_members cm ON cm.class_id = c.id AND cm.user_code = '$uc'
        LEFT JOIN live_attendance la ON la.session_id = ls.id AND la.student_code = '$uc'
        WHERE ls.status IN ('live','ended')
          $classFilter
    ");
    $ld            = $lr->fetch_assoc();
    $totalSessions = intval($ld['total_sessions']);
    $attended      = intval($ld['attended']);
    $attendRate    = $totalSessions > 0 ? $attended / $totalSessions : null;
    if ($attendRate !== null) {
        $attendPenalty = $attendRate >= 0.50 ? 0 : round((0.50 - $attendRate) / 0.50 * 15);
        $rule_score += $attendPenalty;
        $breakdown['attendance'] = [
            'label'   => 'Live Attendance',
            'value'   => round($attendRate * 100) . '%',
            'penalty' => $attendPenalty, 'max'=>15,
            'attended'=> $attended, 'total'=>$totalSessions,
            'status'  => $attendRate >= 0.75 ? 'good' : ($attendRate >= 0.50 ? 'warn' : 'bad'),
        ];
    } else {
        $attendRate = 0.75;
        $breakdown['attendance'] = ['label'=>'Live Attendance','value'=>'No sessions','penalty'=>0,'max'=>15,'attended'=>0,'total'=>0,'status'=>'neutral'];
    }

    // ── 5. Late Submissions (10 pts) ─────────────────────────────────────
    $lsr = $conn->query("
        SELECT COUNT(*) AS total_subs,
               SUM(CASE WHEN a.due_date IS NOT NULL AND s.submitted_at > a.due_date THEN 1 ELSE 0 END) AS late_subs
        FROM assignment_submissions s
        JOIN assignments a ON s.assignment_id = a.id
        JOIN classes c ON a.class_id = c.id
        WHERE s.student_code = '$uc'
          $classFilter
    ");
    $lsd       = $lsr->fetch_assoc();
    $totalSubs = intval($lsd['total_subs']);
    $lateSubs  = intval($lsd['late_subs']);
    $lateRate  = $totalSubs > 0 ? $lateSubs / $totalSubs : null;
    if ($lateRate !== null) {
        $latePenalty = $lateRate <= 0.50 ? 0 : round(($lateRate - 0.50) / 0.50 * 10);
        $rule_score += $latePenalty;
        $breakdown['late'] = [
            'label'  => 'Late Submissions',
            'value'  => $lateSubs . ' of ' . $totalSubs,
            'penalty'=> $latePenalty, 'max'=>10,
            'rate'   => round($lateRate * 100),
            'status' => $lateRate <= 0.20 ? 'good' : ($lateRate <= 0.50 ? 'warn' : 'bad'),
        ];
    } else {
        $lateRate = 0.0;
        $breakdown['late'] = ['label'=>'Late Submissions','value'=>'No data','penalty'=>0,'max'=>10,'rate'=>0,'status'=>'neutral'];
    }

    $rule_score = min(100, max(0, $rule_score));

    // ── Call ML API ───────────────────────────────────────────────────────
    $ml = _ml_predict([
        'quiz_avg_pct'   => $quizAvg,
        'assign_avg_pct' => $assignAvg,
        'missed_count'   => $missed,
        'attend_rate'    => $attendRate,
        'late_rate'      => $lateRate,
    ]);

    // ── Determine final score & level ─────────────────────────────────────
    // If ML is available: blend rule score (60%) + ML score (40%)
    $ml_active = is_array($ml) && !empty($ml['model_active']);
    if ($ml_active) {
        $final_score = (int) round($rule_score * 0.60 + $ml['ml_score'] * 0.40);
    } else {
        $final_score = $rule_score;
    }

    $meta = _risk_meta($final_score);

    return array_merge($meta, [
        'score'          => $final_score,
        'rule_score'     => $rule_score,
        'breakdown'      => $breakdown,
        // ML fields (null when API is offline)
        'ml_active'      => $ml_active,
        'ml_level'       => $ml['ml_level']      ?? null,
        'ml_label'       => $ml['ml_label']       ?? null,
        'ml_score'       => $ml['ml_score']       ?? null,
        'ml_confidence'  => $ml['ml_confidence']  ?? null,
        'probabilities'  => $ml['probabilities']  ?? null,
    ]);
}

/**
 * Get risk scores for all students in a class.
 */
function cenlearn_class_analytics($conn, $class_id): array {
    $cid = intval($class_id);

    // Fetch student features in a single SQL pass
    $query = "
        SELECT 
            u.user_code, u.first_name, u.last_name, u.section, u.year_level,
            COALESCE(q.avg_pct, 0.5) AS quiz_avg,
            COALESCE(q.taken, 0) AS quiz_taken,
            COALESCE(a.avg_pct, 0.5) AS assign_avg,
            COALESCE(a.graded, 0) AS assign_graded,
            COALESCE(m.missed, 0) AS missed,
            COALESCE(att.attend_rate, 0.75) AS attend_rate,
            COALESCE(att.attended, 0) AS attend_attended,
            COALESCE(att.total_sessions, 0) AS attend_total,
            COALESCE(lat.late_rate, 0.0) AS late_rate,
            COALESCE(lat.late_subs, 0) AS late_subs,
            COALESCE(lat.total_subs, 0) AS late_total
        FROM class_members cm
        JOIN users u ON cm.user_code = u.user_code
        -- Quizzes
        LEFT JOIN (
            SELECT qs.student_code, q.class_id, 
                   AVG(qs.score / NULLIF(qs.total_points, 0)) AS avg_pct,
                   COUNT(qs.id) AS taken
            FROM quiz_submissions qs
            JOIN quizzes q ON qs.quiz_id = q.id
            WHERE qs.total_points > 0 AND q.class_id = $cid
            GROUP BY qs.student_code
        ) q ON cm.user_code = q.student_code
        -- Assignments
        LEFT JOIN (
            SELECT s.student_code, a.class_id, 
                   AVG(s.grade / NULLIF(a.points, 0)) AS avg_pct,
                   COUNT(s.id) AS graded
            FROM assignment_submissions s
            JOIN assignments a ON s.assignment_id = a.id
            WHERE s.grade IS NOT NULL AND a.points > 0 AND a.class_id = $cid
            GROUP BY s.student_code
        ) a ON cm.user_code = a.student_code
        -- Missed assignments
        LEFT JOIN (
            SELECT cm_inner.user_code, COUNT(ass.id) AS missed
            FROM class_members cm_inner
            JOIN assignments ass ON ass.class_id = cm_inner.class_id
            WHERE (ass.due_date IS NULL OR ass.due_date < NOW())
              AND ass.class_id = $cid
              AND NOT EXISTS (
                  SELECT 1 FROM assignment_submissions s
                  WHERE s.assignment_id = ass.id AND s.student_code = cm_inner.user_code
              )
            GROUP BY cm_inner.user_code
        ) m ON cm.user_code = m.user_code
        -- Attendance
        LEFT JOIN (
            SELECT cm_inner.user_code,
                   COUNT(DISTINCT la.session_id) AS attended,
                   COUNT(DISTINCT ls.id) AS total_sessions,
                   COUNT(DISTINCT la.session_id) / NULLIF(COUNT(DISTINCT ls.id), 0) AS attend_rate
            FROM class_members cm_inner
            JOIN live_sessions ls ON ls.class_id = cm_inner.class_id AND ls.status IN ('live', 'ended')
            LEFT JOIN live_attendance la ON la.session_id = ls.id AND la.student_code = cm_inner.user_code
            WHERE ls.class_id = $cid
            GROUP BY cm_inner.user_code
        ) att ON cm.user_code = att.user_code
        -- Late submissions
        LEFT JOIN (
            SELECT s.student_code,
                   COUNT(s.id) AS total_subs,
                   SUM(CASE WHEN a.due_date IS NOT NULL AND s.submitted_at > a.due_date THEN 1 ELSE 0 END) AS late_subs,
                   SUM(CASE WHEN a.due_date IS NOT NULL AND s.submitted_at > a.due_date THEN 1 ELSE 0 END) / COUNT(s.id) AS late_rate
            FROM assignment_submissions s
            JOIN assignments a ON s.assignment_id = a.id
            WHERE a.class_id = $cid
            GROUP BY s.student_code
        ) lat ON cm.user_code = lat.student_code
        WHERE cm.class_id = $cid AND u.user_group = 'STUDENT'
        ORDER BY u.last_name, u.first_name
    ";
 
    $students = $conn->query($query);
    if (!$students) return [];
 
    $batch_payload = [];
    $student_list = [];
 
    while ($s = $students->fetch_assoc()) {
        $uc = $s['user_code'];
        $quiz_avg    = floatval($s['quiz_avg']);
        $assign_avg  = floatval($s['assign_avg']);
        $missed      = intval($s['missed']);
        $attend_rate = floatval($s['attend_rate']);
        $late_rate   = floatval($s['late_rate']);
 
        // Calculate rule-based score
        $quizPenalty   = $s['quiz_taken'] > 0 ? ($quiz_avg >= 0.60 ? 0 : round((0.60 - $quiz_avg) / 0.60 * 30)) : 0;
        $assignPenalty = $s['assign_graded'] > 0 ? ($assign_avg >= 0.60 ? 0 : round((0.60 - $assign_avg) / 0.60 * 25)) : 0;
        $missPenalty   = min($missed * 5, 20);
        $attendPenalty = $s['attend_total'] > 0 ? ($attend_rate >= 0.50 ? 0 : round((0.50 - $attend_rate) / 0.50 * 15)) : 0;
        $latePenalty   = $s['late_total'] > 0 ? ($late_rate <= 0.50 ? 0 : round(($late_rate - 0.50) / 0.50 * 10)) : 0;
        $rule_score    = min(100, max(0, $quizPenalty + $assignPenalty + $missPenalty + $attendPenalty + $latePenalty));
 
        // Format breakdown for frontend rendering
        $breakdown = [
            'quiz' => [
                'label'   => 'Quiz Performance',
                'value'   => $s['quiz_taken'] > 0 ? round($quiz_avg * 100, 1) . '%' : 'No data',
                'penalty' => $quizPenalty, 'max' => 30, 'taken' => intval($s['quiz_taken']),
                'status'  => $s['quiz_taken'] > 0 ? ($quiz_avg >= 0.75 ? 'good' : ($quiz_avg >= 0.50 ? 'warn' : 'bad')) : 'neutral',
            ],
            'assignment_grade' => [
                'label'   => 'Assignment Grades',
                'value'   => $s['assign_graded'] > 0 ? round($assign_avg * 100, 1) . '%' : 'No data',
                'penalty' => $assignPenalty, 'max' => 25, 'graded' => intval($s['assign_graded']),
                'status'  => $s['assign_graded'] > 0 ? ($assign_avg >= 0.75 ? 'good' : ($assign_avg >= 0.50 ? 'warn' : 'bad')) : 'neutral',
            ],
            'missed' => [
                'label'   => 'Missed Assignments',
                'value'   => $missed . ' missed',
                'penalty' => $missPenalty, 'max' => 20, 'count' => $missed,
                'status'  => $missed === 0 ? 'good' : ($missed <= 2 ? 'warn' : 'bad'),
            ],
            'attendance' => [
                'label'   => 'Live Attendance',
                'value'   => $s['attend_total'] > 0 ? round($attend_rate * 100) . '%' : 'No sessions',
                'penalty' => $attendPenalty, 'max' => 15, 'attended' => intval($s['attend_attended']), 'total' => intval($s['attend_total']),
                'status'  => $s['attend_total'] > 0 ? ($attend_rate >= 0.75 ? 'good' : ($attend_rate >= 0.50 ? 'warn' : 'bad')) : 'neutral',
            ],
            'late' => [
                'label'   => 'Late Submissions',
                'value'   => $s['late_total'] > 0 ? $s['late_subs'] . ' of ' . $s['late_total'] : 'No data',
                'penalty' => $latePenalty, 'max' => 10, 'rate' => round($late_rate * 100),
                'status'  => $s['late_total'] > 0 ? ($late_rate <= 0.20 ? 'good' : ($late_rate <= 0.50 ? 'warn' : 'bad')) : 'neutral',
            ]
        ];
 
        $student_list[$uc] = [
            'user_code'    => $s['user_code'],
            'first_name'   => $s['first_name'],
            'last_name'    => $s['last_name'],
            'section'      => $s['section'],
            'year_level'   => $s['year_level'],
            'rule_score'   => $rule_score,
            'breakdown'    => $breakdown,
            'ml_active'    => false,
        ];
 
        $batch_payload[] = [
            'student_code' => $uc,
            'features' => [
                'quiz_avg_pct'   => $quiz_avg,
                'assign_avg_pct' => $assign_avg,
                'missed_count'   => $missed,
                'attend_rate'    => $attend_rate,
                'late_rate'      => $late_rate,
            ]
        ];
    }
 
    $ml_results = _ml_predict_batch($batch_payload);
    $ml_active = is_array($ml_results) && count($ml_results) > 0;
 
    $results = [];
    foreach ($student_list as $uc => $s_data) {
        $final_score = $s_data['rule_score'];
        $ml_data = [];
 
        if ($ml_active) {
            foreach ($ml_results as $ml_res) {
                if ($ml_res['student_code'] == $uc) {
                    $final_score = (int) round($s_data['rule_score'] * 0.60 + $ml_res['ml_score'] * 0.40);
                    $ml_data = [
                        'ml_active'     => true,
                        'ml_level'      => $ml_res['ml_level'],
                        'ml_label'      => $ml_res['ml_label'],
                        'ml_score'      => $ml_res['ml_score'],
                        'ml_confidence' => $ml_res['ml_confidence'],
                        'probabilities' => $ml_res['probabilities'],
                    ];
                    break;
                }
            }
        }
 
        $meta = _risk_meta($final_score);
        $results[] = array_merge($s_data, $meta, [
            'score' => $final_score,
        ], $ml_data);
    }
 
    usort($results, fn($a, $b) => $b['score'] - $a['score']);
    return $results;
}

/**
 * Analyze a student's performance across all enrolled classes and generate custom recommendations.
 */
function cenlearn_student_recommendations($conn, $student_code): array {
    $uc = $conn->real_escape_string($student_code);
    
    // 1. Get all classes this student is enrolled in
    $res = $conn->query("
        SELECT c.id AS class_id, c.class_name, c.subject
        FROM class_members cm
        JOIN classes c ON cm.class_id = c.id
        WHERE cm.user_code = '$uc' AND (c.is_archived = 0 OR c.is_archived IS NULL)
    ");
    
    if (!$res || $res->num_rows === 0) {
        return [
            'status' => 'no_classes',
            'overall_risk' => 'on_track',
            'risk_score' => 0,
            'subjects' => [],
            'struggling_subject' => null,
            'recommendations' => [
                [
                    'type' => 'info',
                    'icon' => 'fa-info-circle',
                    'title' => "No Enrolled Classes",
                    'desc' => "You are not enrolled in any active classes currently. Discuss your enrollment with your advisor."
                ]
            ]
        ];
    }
    
    $subjects = [];
    $max_score = -1;
    $struggling_class = null;
    $total_risk = 0;
    
    while ($row = $res->fetch_assoc()) {
        $cid = intval($row['class_id']);
        $risk = cenlearn_risk_score($conn, $student_code, $cid);
        
        $subject_data = [
            'class_id'     => $cid,
            'class_name'   => $row['class_name'],
            'subject_code' => $row['subject'] ?: 'SUBJ',
            'score'        => $risk['score'],
            'level'        => $risk['level'],
            'label'        => $risk['label'],
            'color'        => $risk['color'],
            'bg'           => $risk['bg'],
            'textColor'    => $risk['textColor'],
            'breakdown'    => $risk['breakdown'],
        ];
        
        $subjects[] = $subject_data;
        $total_risk += $risk['score'];
        
        if ($risk['score'] > $max_score) {
            $max_score = $risk['score'];
            $struggling_class = $subject_data;
        }
    }
    
    usort($subjects, fn($a, $b) => $b['score'] - $a['score']);
    
    $avg_score = round($total_risk / count($subjects));
    $overall_meta = _risk_meta($avg_score);
    
    // 2. Generate customized advice based on the struggling subject's breakdowns
    $recs = [];
    if ($struggling_class && $struggling_class['score'] > 30) {
        $s_name = htmlspecialchars($struggling_class['class_name']);
        $breakdown = $struggling_class['breakdown'];
        
        $missed = $breakdown['missed']['count'] ?? 0;
        if ($missed > 0) {
            $recs[] = [
                'type' => 'danger',
                'icon' => 'fa-pencil-square-o',
                'title' => "Submit Missed Tasks in $s_name",
                'desc' => "You have <strong>$missed missed assignments</strong>. Submitting these immediately can reclaim up to 20 penalty points on your score."
            ];
        }
        
        $quiz_taken = $breakdown['quiz']['taken'] ?? 0;
        $quiz_val = $breakdown['quiz']['value'] ?? '0%';
        $quiz_avg = floatval(rtrim($quiz_val, '%')) / 100;
        if ($quiz_taken > 0 && $quiz_avg < 0.60) {
            $recs[] = [
                'type' => 'warning',
                'icon' => 'fa-book',
                'title' => "Improve Quiz Performance in $s_name",
                'desc' => "Your current quiz average is low (<strong>" . round($quiz_avg * 100, 1) . "%</strong>). We recommend checking class resources and practicing quiz materials before your next test."
            ];
        }
        
        $attend_total = $breakdown['attendance']['total'] ?? 0;
        $attend_val = $breakdown['attendance']['value'] ?? '0%';
        $attend_rate = floatval(rtrim($attend_val, '%')) / 100;
        if ($attend_total > 0 && $attend_rate < 0.75) {
            $recs[] = [
                'type' => 'info',
                'icon' => 'fa-video-camera',
                'title' => "Boost Virtual Attendance in $s_name",
                'desc' => "You've attended only <strong>" . round($attend_rate * 100) . "%</strong> of live classes. Joining sessions live allows you to participate in real-time discussions."
            ];
        }
        
        $late_rate = $breakdown['late']['rate'] ?? 0;
        if ($late_rate > 30) {
            $recs[] = [
                'type' => 'warning',
                'icon' => 'fa-clock-o',
                'title' => "Manage Submission Deadlines in $s_name",
                'desc' => "About <strong>$late_rate%</strong> of your assignment submissions are turned in late. Plan to start class tasks early to avoid late score deductions."
            ];
        }
    }
    
    if (empty($recs)) {
        $recs[] = [
            'type' => 'success',
            'icon' => 'fa-star',
            'title' => "Excellent Academic Standing!",
            'desc' => "You are performing incredibly well across all your enrolled courses. Keep up the consistent work, attend your live lectures, and maintain your excellent streak!"
        ];
    }
    
    return [
        'status'             => 'active',
        'overall_risk'       => $overall_meta['level'],
        'overall_label'      => $overall_meta['label'],
        'overall_color'      => $overall_meta['color'],
        'overall_bg'         => $overall_meta['bg'],
        'overall_textColor'  => $overall_meta['textColor'],
        'risk_score'         => $avg_score,
        'subjects'           => $subjects,
        'struggling_subject' => $struggling_class,
        'recommendations'    => $recs
    ];
}

endif;

// ── Topic Weakness Detection + ML Recommendations ─────────────────────────
// Reads topic_performance for a student (optionally per-class),
// calls the ML /topic_analytics endpoint, and returns structured
// weakness data + actionable recommendations.
// Falls back to rule-based analysis when the ML API is offline.

if(!defined('ML_TOPIC_URL')){
    define('ML_TOPIC_URL', 'http://127.0.0.1:5001/topic_analytics');
}

function cenlearn_topic_recommendations($conn, $student_code, $class_id = null): array {
    $uc        = $conn->real_escape_string($student_code);
    $cidFilter = $class_id ? 'AND tp.class_id = '.intval($class_id) : '';

    // Pull all topic scores for this student
    $res = $conn->query("
        SELECT tp.topic,
               tp.class_id,
               c.class_name,
               c.subject,
               ROUND((tp.total_points_earned / NULLIF(tp.total_points_available,0)) * 100, 1) AS score_pct,
               tp.attempts,
               tp.last_attempt
        FROM topic_performance tp
        JOIN classes c ON tp.class_id = c.id
        WHERE tp.student_code = '$uc'
          AND tp.total_points_available > 0
          $cidFilter
        ORDER BY score_pct ASC
    ");

    if(!$res || $res->num_rows === 0){
        return [
            'has_data'        => false,
            'weak_topics'     => [],
            'strong_topics'   => [],
            'recommendations' => [],
            'ml_active'       => false,
        ];
    }

    $all_topics = [];
    $ml_payload = [];
    while($r = $res->fetch_assoc()){
        $pct = floatval($r['score_pct']);
        $all_topics[] = [
            'topic'       => $r['topic'],
            'class_id'    => intval($r['class_id']),
            'class_name'  => $r['class_name'],
            'subject'     => $r['subject'] ?: $r['class_name'],
            'score_pct'   => $pct,
            'attempts'    => intval($r['attempts']),
            'last_attempt'=> $r['last_attempt'],
        ];
        $ml_payload[] = [
            'topic'     => $r['topic'],
            'score_pct' => $pct,
            'attempts'  => intval($r['attempts']),
        ];
    }

    // ── Fetch ALL accessible modules, indexed by topic, title, and filename ───
    $modRes = $conn->query("
        SELECT cm.id, cm.title AS mod_title, cm.original_name, cm.class_id,
               c.class_name AS mod_class_name,
               LOWER(TRIM(COALESCE(cm.topic, ''))) AS topic_key,
               LOWER(TRIM(COALESCE(cm.title, ''))) AS title_key,
               LOWER(TRIM(COALESCE(cm.original_name, ''))) AS fname_key
        FROM class_modules cm
        JOIN classes c ON cm.class_id = c.id
        JOIN class_members mem ON mem.class_id = c.id AND mem.user_code = '$uc'
        ORDER BY cm.uploaded_at DESC
    ");
    $modulesByTopic = [];
    $allAccessibleModules = [];
    if($modRes){
        while($mr = $modRes->fetch_assoc()){
            $modItem = [
                'id'            => intval($mr['id']),
                'title'         => $mr['mod_title'],
                'original_name' => $mr['original_name'],
                'class_id'      => intval($mr['class_id']),
                'class_name'    => $mr['mod_class_name'],
                'topic_key'     => $mr['topic_key'],
                'title_key'     => $mr['title_key'],
                'fname_key'     => $mr['fname_key']
            ];
            $allAccessibleModules[] = $modItem;
            if(!empty($mr['topic_key'])){
                $key = $mr['topic_key'];
                if(!isset($modulesByTopic[$key])) $modulesByTopic[$key] = [];
                $modulesByTopic[$key][] = $modItem;
            }
        }
    }

    // ── Fetch quiz-level context per topic (which quiz lowered the score) ──────
    $quizCtxRes = $conn->query("
        SELECT q.id AS quiz_id,
               q.title AS quiz_title,
               c.class_name,
               qs.score AS earned,
               qs.total_points AS total,
               LOWER(TRIM(qq.topic)) AS topic_key,
               ROUND(qs.score / NULLIF(qs.total_points,0) * 100, 1) AS overall_pct
        FROM quiz_submissions qs
        JOIN quizzes q ON qs.quiz_id = q.id
        JOIN classes c ON q.class_id = c.id
        JOIN (
            SELECT DISTINCT quiz_id, LOWER(TRIM(topic)) AS topic
            FROM quiz_questions
            WHERE topic IS NOT NULL AND topic != ''
        ) qq ON qq.quiz_id = q.id
        WHERE qs.student_code = '$uc'
        ORDER BY qs.submitted_at DESC
    ");
    $quizCtxByTopic = [];
    if($quizCtxRes){
        while($qr = $quizCtxRes->fetch_assoc()){
            $key = $qr['topic_key'];
            if(!isset($quizCtxByTopic[$key])) $quizCtxByTopic[$key] = [];
            foreach($quizCtxByTopic[$key] as $existing){
                if($existing['quiz_id'] == $qr['quiz_id']) continue 2;
            }
            $quizCtxByTopic[$key][] = [
                'quiz_id'     => intval($qr['quiz_id']),
                'quiz_title'  => $qr['quiz_title'],
                'class_name'  => $qr['class_name'],
                'earned'      => $qr['earned'],
                'total'       => $qr['total'],
                'overall_pct' => $qr['overall_pct'],
            ];
        }
    }

    // ── Attach modules + quiz context to every topic entry ────────────────────
    foreach($all_topics as &$t){
        $key = strtolower(trim($t['topic']));
        $matchedMods = $modulesByTopic[$key] ?? [];

        // If no direct topic match, match by module title or filename in same class
        if(empty($matchedMods) && !empty($allAccessibleModules)){
            foreach($allAccessibleModules as $aMod){
                if($aMod['class_id'] === $t['class_id'] || empty($t['class_id'])){
                    if(strpos($aMod['title_key'], $key) !== false || strpos($key, $aMod['title_key']) !== false ||
                       strpos($aMod['fname_key'], $key) !== false || strpos($aMod['topic_key'], $key) !== false){
                        $matchedMods[] = $aMod;
                    }
                }
            }
        }

        $t['modules']      = $matchedMods;
        $t['quiz_context'] = array_slice($quizCtxByTopic[$key] ?? [], 0, 3);
    }
    unset($t);

    // ── Call ML /topic_analytics ──────────────────────────────────────────
    // Format modules list to send to Flask
    $avail_mods = [];
    if($modRes && $modRes->num_rows > 0) {
        $modRes->data_seek(0);
        while($mr = $modRes->fetch_assoc()) {
            $avail_mods[] = [
                'id'            => intval($mr['id']),
                'title'         => $mr['mod_title'],
                'original_name' => $mr['original_name'],
                'class_id'      => intval($mr['class_id']),
                'class_name'    => $mr['mod_class_name'],
                'topic'         => $mr['topic_key'] // raw key
            ];
        }
    }

    $ml_result = null;
    $ml_active = false;
    $payload   = json_encode([
        'student_topics'    => $ml_payload,
        'available_modules' => $avail_mods
    ]);
    $ctx = stream_context_create([
        'http' => [
            'method'        => 'POST',
            'header'        => "Content-Type: application/json\r\nContent-Length: ".strlen($payload)."\r\n",
            'content'       => $payload,
            'timeout'       => 2,
            'ignore_errors' => true,
        ],
    ]);
    $raw = @file_get_contents(ML_TOPIC_URL, false, $ctx);
    if($raw !== false){
        $decoded = json_decode($raw, true);
        if(is_array($decoded) && !empty($decoded['success'])){
            $ml_result = $decoded;
            $ml_active = true;
        }
    }

    // ── Build weak / strong topic lists ──────────────────────────────────
    $weak_topics   = array_filter($all_topics, fn($t) => $t['score_pct'] < 75);
    $strong_topics = array_filter($all_topics, fn($t) => $t['score_pct'] >= 75);
    usort($weak_topics,   fn($a,$b) => $a['score_pct'] <=> $b['score_pct']);
    usort($strong_topics, fn($a,$b) => $b['score_pct'] <=> $a['score_pct']);

    // ── Generate recommendations ──────────────────────────────────────────
    $recommendations = [];

    if($ml_active && !empty($ml_result['recommendations'])){
        foreach($ml_result['recommendations'] as $rec){
            $topic_name = $rec['topic'];
            $matched = null;
            foreach($all_topics as $t){
                if(strcasecmp($t['topic'], $topic_name) === 0){ $matched = $t; break; }
            }
            $class_ref = $matched ? ' in <strong>'.htmlspecialchars($matched['subject']).'</strong>' : '';
            $pct       = $rec['score_pct'] ?? 0;
            $priority  = $rec['priority'] ?? ($pct < 50 ? 'High' : 'Medium');
            $modules   = $rec['modules'] ?? [];
            $quiz_ctx  = $matched['quiz_context'] ?? [];

            if($priority === 'High'){
                $type = 'danger'; $icon = 'fa-exclamation-circle';
                $action = 'Your score on this topic is critically low (<strong>'.$pct.'%</strong>). Re-read the module materials below, then attempt practice questions again before the next quiz.';
            } else {
                $type = 'warning'; $icon = 'fa-pencil';
                $action = 'You scored <strong>'.$pct.'%</strong> on this topic'.$class_ref.'. Review the study materials below and retake related quizzes to improve.';
            }

            $recommendations[] = [
                'type'        => $type,
                'icon'        => $icon,
                'title'       => 'Improve: '.htmlspecialchars($topic_name).$class_ref,
                'desc'        => $action,
                'score_pct'   => $pct,
                'topic'       => $topic_name,
                'priority'    => $priority,
                'ml_driven'   => true,
                'modules'     => $modules,
                'quiz_context'=> $quiz_ctx,
            ];
        }
    } else {
        foreach(array_slice($weak_topics, 0, 3) as $wt){
            $pct      = $wt['score_pct'];
            $priority = $pct < 50 ? 'High' : 'Medium';
            $type     = $pct < 50 ? 'danger' : 'warning';
            $icon     = $pct < 50 ? 'fa-exclamation-circle' : 'fa-pencil';
            $attempts = $wt['attempts'];

            $recommendations[] = [
                'type'        => $type,
                'icon'        => $icon,
                'title'       => 'Improve: '.htmlspecialchars($wt['topic']).' in <strong>'.htmlspecialchars($wt['subject']).'</strong>',
                'desc'        => 'You scored <strong>'.$pct.'%</strong> on this topic after '.$attempts.' attempt'.($attempts!==1?'s':'').'. Review the study materials below and retake related quizzes.',
                'score_pct'   => $pct,
                'topic'       => $wt['topic'],
                'priority'    => $priority,
                'ml_driven'   => false,
                'modules'     => $wt['modules'],
                'quiz_context'=> $wt['quiz_context'],
            ];
        }
    }

    if(!empty($strong_topics)){
        $top   = array_slice($strong_topics, 0, 2);
        $names = implode(' & ', array_map(fn($t) => '<strong>'.htmlspecialchars($t['topic']).'</strong>', $top));
        $recommendations[] = [
            'type'        => 'success',
            'icon'        => 'fa-star',
            'title'       => 'Keep it up!',
            'desc'        => 'You are performing well in '.$names.'. Maintain this momentum in upcoming quizzes.',
            'score_pct'   => null,
            'topic'       => null,
            'priority'    => 'Low',
            'ml_driven'   => $ml_active,
            'modules'     => [],
            'quiz_context'=> [],
        ];
    }

    if(empty($recommendations)){
        $recommendations[] = [
            'type'      => 'info',
            'icon'      => 'fa-info-circle',
            'title'     => 'No topic data yet',
            'desc'      => 'Complete more quizzes with tagged topics to see personalized recommendations.',
            'score_pct' => null,
            'topic'     => null,
            'priority'  => 'Low',
            'ml_driven' => false,
        ];
    }

    return [
        'has_data'        => true,
        'all_topics'      => $all_topics,
        'weak_topics'     => array_values($weak_topics),
        'strong_topics'   => array_values($strong_topics),
        'recommendations' => $recommendations,
        'ml_active'       => $ml_active,
        'total_topics'    => count($all_topics),
        'weak_count'      => count($weak_topics),
        'strong_count'    => count($strong_topics),
    ];
}
?>
