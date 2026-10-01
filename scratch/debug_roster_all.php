<?php
include __DIR__ . '/../system/includes/conn.php';
$logPath = dirname(__DIR__) . '/debug-ad624f.log';
function apiGroups($tc) {
    $url = TECHNOPAL_API_URL . '?' . http_build_query([
        'action' => 'teacher_schedule_students',
        'token' => TECHNOPAL_API_TOKEN,
        'user_code' => $tc,
        'ay' => '2026-2027',
        'sem' => '1',
    ]);
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => false, CURLOPT_TIMEOUT => 25, CURLOPT_CONNECTTIMEOUT => 10]);
    $raw = curl_exec($ch);
    curl_close($ch);
    $data = json_decode(trim((string)$raw), true);
    return is_array($data['groups'] ?? null) ? $data['groups'] : [];
}
$out = [];
foreach (['p005', 'p008', 'P504'] as $tc) {
    $groups = apiGroups($tc);
    $esc = $conn->real_escape_string($tc);
    $local = [];
    $q = $conn->query("SELECT id, subject, section, year_level, program_code, schedule_json FROM classes WHERE teacher_code='$esc' AND school_year='2026-2027' AND (is_archived=0 OR is_archived IS NULL) AND (is_subject_only=0 OR is_subject_only IS NULL)");
    while ($q && ($row = $q->fetch_assoc())) {
        $ids = [];
        $id = (int)$row['id'];
        $mq = $conn->query("SELECT cm.user_code FROM class_members cm JOIN users u ON u.user_code=cm.user_code WHERE cm.class_id=$id AND u.user_group='STUDENT'");
        while ($mq && ($m = $mq->fetch_assoc())) $ids[$m['user_code']] = true;
        $sched = json_decode($row['schedule_json'] ?? '', true);
        $key = strtoupper(preg_replace('/\s+/', ' ', trim($row['subject'])) . '|' . (int)$row['year_level'] . '|' . trim($row['program_code']) . '|' . trim($row['section']) . '|' . trim($sched['section_code'] ?? ''));
        $local[$key] = $ids;
    }
    $diffs = [];
    $seen = [];
    foreach ($groups as $g) {
        $subj = preg_replace('/\s+/', ' ', trim($g['subject_code'] ?? ''));
        $key = strtoupper($subj . '|' . (int)($g['year_level'] ?? 0) . '|' . trim($g['course_code'] ?? '') . '|' . trim($g['section_name'] ?? '') . '|' . trim($g['section_code'] ?? ''));
        $seen[$key] = true;
        $apiIds = [];
        foreach ($g['students'] ?? [] as $st) {
            $code = trim($st['user_code'] ?? '');
            if ($code !== '') $apiIds[$code] = true;
        }
        $dbIds = $local[$key] ?? null;
        if ($dbIds === null) {
            $diffs[] = ['key' => $key, 'problem' => 'missing_class', 'api' => count($apiIds)];
            continue;
        }
        $missing = array_diff_key($apiIds, $dbIds);
        $extra = array_diff_key($dbIds, $apiIds);
        if ($missing || $extra) {
            $diffs[] = ['key' => $key, 'problem' => 'roster', 'missing' => count($missing), 'extra' => count($extra), 'api' => count($apiIds), 'db' => count($dbIds)];
        }
    }
    foreach ($local as $key => $ids) {
        if (!isset($seen[$key])) $diffs[] = ['key' => $key, 'problem' => 'extra_class', 'db' => count($ids)];
    }
    $out[] = ['teacher' => $tc, 'api' => count($groups), 'local' => count($local), 'diffs' => $diffs];
}
file_put_contents($logPath, json_encode([
    'sessionId' => 'ad624f',
    'runId' => 'repro',
    'hypothesisId' => 'G',
    'location' => 'scratch/debug_roster_all.php',
    'message' => 'Full roster diff after user reproduced',
    'data' => $out,
    'timestamp' => (int)round(microtime(true) * 1000),
], JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND);
echo json_encode($out), PHP_EOL;
