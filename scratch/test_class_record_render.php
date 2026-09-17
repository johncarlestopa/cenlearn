<?php
if (session_status() === PHP_SESSION_NONE) session_start();
$_SESSION['user'] = [
    'user_code'  => 'p005',
    'user_group' => 'TEACHER',
    'first_name' => 'Faculty',
    'last_name'  => 'Tester',
    'is_valid'   => true
];

chdir(__DIR__ . '/../system/teacher');
ob_start();
include __DIR__ . '/../system/teacher/class_record.php';
$html = ob_get_clean();

echo "Rendered length: " . strlen($html) . " bytes\n";
echo "Contains t-sidebar: " . (strpos($html, 'class="t-sidebar"') !== false ? 'YES' : 'NO') . "\n";
echo "Contains top-stats-card: " . (strpos($html, 'class="top-stats-card"') !== false ? 'YES' : 'NO') . "\n";
echo "Contains class-row-card: " . (strpos($html, 'class="class-row-card"') !== false ? 'YES' : 'NO') . "\n";
echo "Contains Open Record button: " . (strpos($html, 'Open Record') !== false ? 'YES' : 'NO') . "\n";
