<?php
require __DIR__ . '/../system/includes/conn.php';
echo "DB=" . DB_NAME . " HOST=" . DB_HOST . "\n";

$q = $conn->query("SELECT user_group, COUNT(*) c, SUM(is_active=1) active, SUM(password_hash IS NULL OR password_hash='') nohash FROM users GROUP BY user_group");
echo "USERS\n";
while ($r = $q->fetch_assoc()) echo json_encode($r) . "\n";

echo "CLASSES\n";
$q = $conn->query("SELECT IFNULL(NULLIF(school_year,''),'(blank)') sy, IFNULL(is_archived,0) arch, COUNT(*) c FROM classes WHERE IFNULL(is_subject_only,0)=0 GROUP BY sy, arch ORDER BY sy, arch");
while ($r = $q->fetch_assoc()) echo json_encode($r) . "\n";

echo "QUIZZES " . $conn->query("SELECT COUNT(*) c FROM quizzes")->fetch_assoc()['c'] . "\n";
echo "QUESTIONS " . $conn->query("SELECT COUNT(*) c FROM quiz_questions")->fetch_assoc()['c'] . "\n";
echo "ASSIGNMENTS " . $conn->query("SELECT COUNT(*) c FROM assignments")->fetch_assoc()['c'] . "\n";
echo "MEMBERS " . $conn->query("SELECT COUNT(*) c FROM class_members")->fetch_assoc()['c'] . "\n";

$bad = $conn->query("SELECT user_code, user_group, is_active, (password_hash IS NULL OR password_hash='') empty_pw FROM users WHERE is_active=0 OR password_hash IS NULL OR password_hash='' LIMIT 30");
$def = '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi';
$defEsc = $conn->real_escape_string($def);
$q = $conn->query("SELECT user_group, SUM(password_hash='$defEsc') defhash, COUNT(*) c FROM users GROUP BY user_group");
echo "DEFAULT HASH\n";
while ($r = $q->fetch_assoc()) echo json_encode($r) . "\n";

echo "TEACHERS\n";
$q = $conn->query("SELECT user_code, first_name, last_name, is_active, api_cached_at IS NOT NULL synced FROM users WHERE user_group='TEACHER'");
while ($r = $q->fetch_assoc()) echo json_encode($r) . "\n";

echo "QUIZ SAMPLE\n";
$q = $conn->query("SELECT id, class_id, teacher_code, title, is_active, term FROM quizzes");
while ($r = $q->fetch_assoc()) echo json_encode($r) . "\n";

echo "LOGIN BLOCKERS\n";
$n = 0;
while ($r = $bad->fetch_assoc()) { echo json_encode($r) . "\n"; $n++; }
echo "blocker_rows=$n\n";
