<?php
include __DIR__ . '/../system/includes/conn.php';
$q = $conn->query("SELECT id, class_code, schedule_json, created_at FROM classes WHERE id=33");
$row = $q->fetch_assoc();
file_put_contents(dirname(__DIR__) . '/debug-ad624f.log', json_encode([
    'sessionId' => 'ad624f',
    'runId' => 'pre-fix-all',
    'hypothesisId' => 'D',
    'location' => 'scratch/debug_class33.php',
    'message' => 'Leftover p008 class schedule marker',
    'data' => [
        'id' => $row['id'],
        'code' => $row['class_code'],
        'created_at' => $row['created_at'],
        'has_technopal' => strpos((string)$row['schedule_json'], 'technopal_schedule_codes') !== false,
        'sched' => $row['schedule_json'],
    ],
    'timestamp' => (int)round(microtime(true) * 1000),
]) . PHP_EOL, FILE_APPEND);
echo "ok\n";
