<?php
require __DIR__ . '/../system/includes/conn.php';
$student = '2025228476';
foreach ([
    ['action' => 'student_schedule', 'user_code' => $student],
    ['action' => 'student_schedule', 'user_code' => $student, 'ay' => '2026-2027', 'sem' => '1'],
    ['action' => 'student_schedule', 'user_code' => $student, 'school_year' => '2026-2027', 'semester' => '1'],
] as $params) {
    $url = TECHNOPAL_API_URL . '?' . http_build_query(array_merge(['token' => TECHNOPAL_API_TOKEN], $params));
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_TIMEOUT => 20]);
    $raw = curl_exec($ch);
    curl_close($ch);
    echo "=== " . json_encode($params) . " ===\n";
    echo substr($raw, 0, 2000) . "\n\n";
}

$q = $conn->query("SELECT id, class_name, class_code, year_level, section, schedule_json,
  (SELECT COUNT(*) FROM class_members cm JOIN users u ON cm.user_code=u.user_code WHERE cm.class_id=classes.id AND u.user_group='STUDENT') AS n
  FROM classes WHERE teacher_code='p005' AND class_name LIKE '%ELECTRON%'");
while ($r = $q->fetch_assoc()) {
    print_r($r);
}
