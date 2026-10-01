<?php
require_once __DIR__ . '/../system/includes/conn.php';

$teachersQuery = $conn->query("
    SELECT u.*, 
           (SELECT COUNT(*) FROM classes c WHERE c.teacher_code = u.user_code AND (c.is_subject_only=0 OR c.is_subject_only IS NULL) AND (c.is_archived = 0 OR c.is_archived IS NULL)) AS total_classes
    FROM users u 
    WHERE u.user_group IN ('TEACHER', 'ADMIN') 
    ORDER BY u.user_group ASC, u.department ASC, u.user_code ASC
");

echo "=== TEACHERS IN TEACHER MANAGEMENT (Count: " . $teachersQuery->num_rows . ") ===\n";
while ($r = $teachersQuery->fetch_assoc()) {
    echo "{$r['user_code']} | {$r['first_name']} {$r['last_name']} | Dept: {$r['department']} | Active Classes: {$r['total_classes']}\n";
}
