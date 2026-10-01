<?php
include __DIR__ . '/../system/includes/conn.php';
function groups($tc) {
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
    $out = [];
    foreach ($data['groups'] ?? [] as $g) {
        $ids = [];
        foreach ($g['students'] ?? [] as $st) {
            $c = trim($st['user_code'] ?? '');
            if ($c !== '') $ids[$c] = true;
        }
        $label = preg_replace('/\s+/', ' ', trim($g['subject_code'] ?? '')) . ' Y' . (int)$g['year_level'] . ' ' . trim($g['course_code'] ?? '') . '-' . trim($g['section_name'] ?? '') . ' #' . trim($g['section_code'] ?? '');
        $out[] = ['label' => $label, 'ids' => $ids, 'sched' => $g['schedule_codes'] ?? []];
    }
    return $out;
}
$report = [];
foreach (['p005', 'p008', 'P504'] as $tc) {
    $gs = groups($tc);
    $overlaps = [];
    for ($i = 0; $i < count($gs); $i++) {
        for ($j = $i + 1; $j < count($gs); $j++) {
            $both = array_intersect_key($gs[$i]['ids'], $gs[$j]['ids']);
            if ($both) {
                $overlaps[] = [
                    'a' => $gs[$i]['label'],
                    'b' => $gs[$j]['label'],
                    'shared' => count($both),
                    'same_schedule' => $gs[$i]['sched'] === $gs[$j]['sched'],
                ];
            }
        }
    }
    $report[] = ['teacher' => $tc, 'groups' => count($gs), 'overlaps' => $overlaps];
}
file_put_contents(dirname(__DIR__) . '/debug-ad624f.log', json_encode([
    'sessionId' => 'ad624f',
    'runId' => 'repro4',
    'hypothesisId' => 'P',
    'location' => 'scratch/debug_overlap.php',
    'message' => 'Students listed in more than one TechnoPal group',
    'data' => $report,
    'timestamp' => (int)round(microtime(true) * 1000),
], JSON_UNESCAPED_UNICODE) . PHP_EOL, FILE_APPEND);
echo json_encode($report, JSON_PRETTY_PRINT), PHP_EOL;
