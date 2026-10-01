<?php
require __DIR__ . '/../system/includes/conn.php';
$prog='IS'; $yl=2; $sec='A';
$n = $conn->query("SELECT COUNT(DISTINCT c.teacher_code) AS c FROM classes c WHERE UPPER(c.program_code)='$prog' AND c.year_level=$yl AND UPPER(c.section)='$sec' AND c.schedule_json LIKE '%technopal%'")->fetch_assoc()['c'];
echo "teachers: $n\n";
