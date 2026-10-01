<?php
require_once __DIR__ . '/../system/includes/conn.php';
require_once __DIR__ . '/../system/includes/programs.php';

$faculty = $conn->query("SELECT id, user_code, department FROM users WHERE user_group IN ('TEACHER', 'ADMIN')");
$updated = 0;
while ($f = $faculty->fetch_assoc()) {
    $uid = (int)$f['id'];
    $uc = $conn->real_escape_string($f['user_code']);
    
    // Find majority program of classes taught by this teacher
    $cq = $conn->query("SELECT program_code, COUNT(*) as cnt FROM classes WHERE teacher_code = '$uc' AND program_code != '' GROUP BY program_code ORDER BY cnt DESC LIMIT 1");
    if ($cq && ($cRow = $cq->fetch_assoc())) {
        $prog = $cRow['program_code'];
        $dept = get_department_for_program($prog);
        if ($dept !== '' && (empty($f['department']) || $f['department'] !== $dept)) {
            $deptEsc = $conn->real_escape_string($dept);
            $conn->query("UPDATE users SET department = '$deptEsc' WHERE id = $uid");
            $updated++;
            echo "Updated {$f['user_code']} => Dept: $dept (based on program $prog)\n";
        }
    }
}
echo "Total faculty departments updated: $updated\n";
