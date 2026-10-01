<?php
include __DIR__ . '/../system/includes/conn.php';
$res = $conn->query("SELECT user_code, user_group, department, program_code FROM users WHERE user_group IN ('TEACHER','ADMIN') ORDER BY user_code");
$faculty = [];
while ($r = $res->fetch_assoc()) {
    $url = TECHNOPAL_API_URL . '?' . http_build_query([
        'action' => 'teacher_schedule_students',
        'token' => TECHNOPAL_API_TOKEN,
        'user_code' => $r['user_code'],
        'ay' => '2026-2027',
        'sem' => '1',
    ]);
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => false, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 8]);
    $raw = curl_exec($ch);
    $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $data = json_decode(trim((string)$raw), true);
    $groups = is_array($data['groups'] ?? null) ? $data['groups'] : [];
    $local = $conn->query("SELECT COUNT(*) c FROM classes WHERE teacher_code='".$conn->real_escape_string($r['user_code'])."' AND (is_archived=0 OR is_archived IS NULL) AND (is_subject_only=0 OR is_subject_only IS NULL)")->fetch_assoc();
    $faculty[] = [
        'code' => $r['user_code'],
        'group' => $r['user_group'],
        'dept' => $r['department'],
        'http' => $http,
        'api_groups' => count($groups),
        'local_classes' => (int)($local['c'] ?? 0),
        'error' => $data['error'] ?? $data['msg'] ?? null,
    ];
}
file_put_contents(dirname(__DIR__) . '/debug-ad624f.log', json_encode([
    'sessionId' => 'ad624f',
    'runId' => 'repro9',
    'hypothesisId' => 'AA',
    'location' => 'scratch/debug_faculty_load.php',
    'message' => 'TechnoPal load versus local classes for every faculty account',
    'data' => $faculty,
    'timestamp' => (int)round(microtime(true) * 1000),
], JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND);
echo json_encode($faculty, JSON_PRETTY_PRINT), PHP_EOL;
