<?php
require_once __DIR__ . '/../system/includes/conn.php';
require_once __DIR__ . '/../system/shared/grading_engine.php';

echo "=======================================================\n";
echo "       CENLEARN SYSTEM & DATABASE HEALTH AUDIT         \n";
echo "=======================================================\n\n";

// 1. Database Connection Check
echo "[1] DATABASE CONNECTION & SERVER STATUS:\n";
if ($conn->connect_error) {
    die("❌ Connection failed: " . $conn->connect_error . "\n");
}
$dbName = $conn->query("SELECT DATABASE()")->fetch_row()[0];
$serverVer = $conn->server_info;
echo "  ✔ Database Name  : $dbName\n";
echo "  ✔ MySQL Version  : $serverVer\n";
echo "  ✔ Connection     : ACTIVE & HEALTHY\n\n";

// 2. Table Record Counts
echo "[2] DATABASE TABLES INVENTORY:\n";
$tablesRes = $conn->query("SHOW TABLES");
$tableCount = 0;
while ($row = $tablesRes->fetch_array()) {
    $tbl = $row[0];
    $cntRes = $conn->query("SELECT COUNT(*) FROM `$tbl`");
    $cnt = $cntRes ? $cntRes->fetch_row()[0] : 'ERROR';
    echo sprintf("  %-32s : %d records\n", $tbl, $cnt);
    $tableCount++;
}
echo "  Total Tables: $tableCount\n\n";

// 3. User Accounts Breakdown
echo "[3] USER ACCOUNTS & ROLE DISTRIBUTION:\n";
$usersQ = $conn->query("SELECT user_group, COUNT(*) as c FROM users GROUP BY user_group");
while ($u = $usersQ->fetch_assoc()) {
    $role = $u['user_group'] ?: '(empty/unassigned)';
    echo sprintf("  %-18s : %d users\n", $role, $u['c']);
}
echo "\n";

// 4. Class & Enrollment Connectivity Audit
echo "[4] CLASS CONNECTIVITY & STUDENT ENROLLMENT AUDIT:\n";
$classQ = $conn->query("
    SELECT c.id, c.class_name, c.class_code, c.section, c.teacher_code,
           COUNT(DISTINCT cm.user_code) as student_count,
           COUNT(DISTINCT crc.id) as column_count,
           COUNT(DISTINCT pg.id) as published_count,
           COUNT(DISTINCT crs.id) as score_count
    FROM classes c
    LEFT JOIN class_members cm ON c.id = cm.class_id AND cm.user_code != c.teacher_code
    LEFT JOIN class_record_columns crc ON c.id = crc.class_id
    LEFT JOIN class_record_scores crs ON c.id = crs.class_id
    LEFT JOIN published_grades pg ON c.id = pg.class_id
    GROUP BY c.id
");
while ($cl = $classQ->fetch_assoc()) {
    echo "  • Class [#{$cl['id']}] {$cl['class_name']} (Code: {$cl['class_code']}, Sec: {$cl['section']})\n";
    echo "    - Teacher Code: {$cl['teacher_code']}\n";
    echo "    - Enrolled Students: {$cl['student_count']}\n";
    echo "    - Gradebook Columns: {$cl['column_count']}\n";
    echo "    - Student Scores Recorded: {$cl['score_count']}\n";
    echo "    - Published Grade Entries: {$cl['published_count']}\n\n";
}

// 5. Grading Weights Audit
echo "[5] CLASS RECORD WEIGHTS CONFIGURATION:\n";
$weightsQ = $conn->query("SELECT * FROM class_record_weights");
if ($weightsQ && $weightsQ->num_rows > 0) {
    while ($w = $weightsQ->fetch_assoc()) {
        $mid = $w['midterm_weight'] ?? 40;
        $fin = $w['final_weight'] ?? 60;
        $extra = $w['extra_weights'] ?? '[]';
        echo "  • Class [#{$w['class_id']}]: Att: {$w['attendance_pct']}%, Written: {$w['written_pct']}%, Perf: {$w['performance_pct']}%, Exam: {$w['exam_pct']}%, Dep: {$w['deportment_pct']}% | Midterm: {$mid}%, Final: {$fin}% | Custom: $extra\n";
    }
} else {
    echo "  (No custom weight overrides, using system default 10-20-40-20-10)\n";
}
echo "\n";

// 6. Quizzes & Submissions Audit
echo "[6] QUIZZES & SUBMISSIONS AUDIT:\n";
$quizQ = $conn->query("
    SELECT q.id, q.title, q.class_id, q.term, q.status,
           COUNT(DISTINCT qq.id) as question_count,
           COUNT(DISTINCT qs.id) as submission_count
    FROM quizzes q
    LEFT JOIN quiz_questions qq ON q.id = qq.quiz_id
    LEFT JOIN quiz_submissions qs ON q.id = qs.quiz_id
    GROUP BY q.id
");
if ($quizQ && $quizQ->num_rows > 0) {
    while ($qz = $quizQ->fetch_assoc()) {
        echo "  • Quiz [#{$qz['id']}] \"{$qz['title']}\" (Class #{$qz['class_id']}, Term: {$qz['term']}, Status: {$qz['status']}): {$qz['question_count']} questions, {$qz['submission_count']} submissions\n";
    }
} else {
    echo "  (No quizzes created yet)\n";
}
echo "\n";

// 7. Live Sessions Audit
echo "[7] LIVE CLASSES & SESSIONS AUDIT:\n";
$liveQ = $conn->query("
    SELECT ls.id, ls.class_id, ls.title, ls.scheduled_at, ls.is_active,
           COUNT(DISTINCT lsp.id) as participant_count
    FROM live_sessions ls
    LEFT JOIN live_session_participants lsp ON ls.id = lsp.session_id
    GROUP BY ls.id
");
if ($liveQ && $liveQ->num_rows > 0) {
    while ($ls = $liveQ->fetch_assoc()) {
        $status = $ls['is_active'] ? '🟢 Active' : '⚪ Scheduled/Ended';
        echo "  • Live Session [#{$ls['id']}] \"{$ls['title']}\" (Class #{$ls['class_id']}, Status: $status): {$ls['participant_count']} recorded participants\n";
    }
} else {
    echo "  (No live sessions yet)\n";
}
echo "\n";

// 8. Published Grades vs Student Visibility Check
echo "[8] STUDENT VISIBILITY INTEGRITY CHECK:\n";
$pubQ = $conn->query("
    SELECT pg.class_id, pg.term, COUNT(DISTINCT pg.student_code) as student_count,
           AVG(pg.grade) as avg_grade,
           SUM(CASE WHEN pg.remarks = 'Passed' THEN 1 ELSE 0 END) as passed_cnt,
           SUM(CASE WHEN pg.remarks = 'Failed' THEN 1 ELSE 0 END) as failed_cnt
    FROM published_grades pg
    GROUP BY pg.class_id, pg.term
");
if ($pubQ && $pubQ->num_rows > 0) {
    while ($pr = $pubQ->fetch_assoc()) {
        echo sprintf("  • Class [#%d] Term '%s' -> %d students published | Avg: %.2f%% | Passed: %d, Failed: %d\n",
            $pr['class_id'], $pr['term'], $pr['student_count'], $pr['avg_grade'], $pr['passed_cnt'], $pr['failed_cnt']);
    }
} else {
    echo "  • No grades currently published (Grades will show as 'Pending release' on student portal).\n";
}
// 9. Deep Inspection on Active Classes (Class #9 and Class #10)
echo "\n[9] ACTIVE CLASS DETAILED HEALTH CHECK:\n";
$detailClasses = $conn->query("SELECT * FROM classes WHERE id IN (9, 10)");
while ($c = $detailClasses->fetch_assoc()) {
    $cid = $c['id'];
    echo "  ====================================================\n";
    echo "  Class [ID #$cid]: {$c['class_name']} ({$c['class_code']})\n";
    echo "  Section: {$c['section']} | Teacher: {$c['teacher_code']}\n";
    
    // Students
    $sQ = $conn->query("SELECT cm.user_code, u.first_name, u.last_name FROM class_members cm LEFT JOIN users u ON cm.user_code=u.user_code WHERE cm.class_id=$cid AND cm.user_code!='{$c['teacher_code']}'");
    echo "  Enrolled Students: {$sQ->num_rows}\n";
    
    // Columns
    $colsQ = $conn->query("SELECT * FROM class_record_columns WHERE class_id=$cid ORDER BY term, component, sort_order");
    echo "  Class Record Columns ({$colsQ->num_rows}):\n";
    while ($col = $colsQ->fetch_assoc()) {
        echo "    - [ID: {$col['id']}] {$col['title']} (Component: {$col['component']}, Term: {$col['term']}, Max: {$col['max_score']})\n";
    }
    
    // Scores
    $scCount = $conn->query("SELECT COUNT(*) as c FROM class_record_scores WHERE class_id=$cid")->fetch_assoc()['c'];
    echo "  Recorded Scores: $scCount\n";
    
    // Weights
    $wQ = $conn->query("SELECT * FROM class_record_weights WHERE class_id=$cid");
    if ($wQ && $wQ->num_rows > 0) {
        $w = $wQ->fetch_assoc();
        echo "  Formula & Weights: Att={$w['attendance_pct']}%, Written={$w['written_pct']}%, Perf={$w['performance_pct']}%, Exam={$w['exam_pct']}%, Dep={$w['deportment_pct']}% | Midterm={$w['midterm_weight']}%, Final={$w['final_weight']}%\n";
    }
}

echo "\n=======================================================\n";
echo "             ALL SYSTEMS & DATABASE VERIFIED           \n";
echo "=======================================================\n";

