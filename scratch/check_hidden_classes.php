<?php
require_once __DIR__ . '/../system/includes/conn.php';

// Let's test if any currently enrolled class would be hidden by $activeYearCond
$q = $conn->query("
    SELECT u.user_code, u.year_level as student_year, c.id, c.class_name, c.year_level as class_year
    FROM class_members cm
    JOIN users u ON u.user_code = cm.user_code
    JOIN classes c ON c.id = cm.class_id
    WHERE u.user_group = 'STUDENT'
      AND (c.is_archived = 0 OR c.is_archived IS NULL)
      AND (c.is_subject_only = 0 OR c.is_subject_only IS NULL)
      AND CAST(u.year_level AS UNSIGNED) > 0
      AND CAST(c.year_level AS UNSIGNED) > 0
      AND CAST(c.year_level AS UNSIGNED) < CAST(u.year_level AS UNSIGNED)
");

echo "Enrolled active classes hidden from students due to year_level condition: " . ($q ? $q->num_rows : 0) . "\n";
while ($q && ($r = $q->fetch_assoc())) {
    echo "Student {$r['user_code']} (Yr {$r['student_year']}) enrolled in Class {$r['id']} '{$r['class_name']}' (Yr {$r['class_year']})\n";
}
