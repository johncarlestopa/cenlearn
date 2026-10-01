<?php
include __DIR__ . '/../system/includes/conn.php';
$q = $conn->query("SHOW COLUMNS FROM classes LIKE 'class_code'");
$row = $q->fetch_assoc();
file_put_contents(dirname(__DIR__) . '/debug-ad624f.log', json_encode([
    'sessionId' => 'ad624f',
    'runId' => 'post-fix-code',
    'hypothesisId' => 'M',
    'location' => 'scratch/debug_code_len.php',
    'message' => 'class_code column size',
    'data' => $row,
    'timestamp' => (int)round(microtime(true) * 1000),
]) . PHP_EOL, FILE_APPEND);
echo $row['Type'], PHP_EOL;
