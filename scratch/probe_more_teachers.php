<?php
require_once __DIR__ . '/../system/includes/conn.php';

$allDbStudents = [];
$res = $conn->query("SELECT user_code FROM users WHERE user_group='STUDENT'");
while ($r = $res->fetch_assoc()) $allDbStudents[$r['user_code']] = true;

$candidates = [];
for ($i = 201; $i <= 300; $i++) {
    $candidates[] = 'p' . str_pad($i, 3, '0', STR_PAD_LEFT);
}
for ($i = 562; $i <= 650; $i++) {
    $candidates[] = 'P' . $i;
}

$foundMore = [];
$chunks = array_chunk($candidates, 25);
foreach ($chunks as $chunk) {
    $mh = curl_multi_init();
    $curls = [];
    foreach ($chunk as $code) {
        $url = TECHNOPAL_API_URL . '?' . http_build_query([
            'action' => 'teacher_schedule_students',
            'token' => TECHNOPAL_API_TOKEN,
            'user_code' => $code,
            'ay' => '2026-2027',
            'sem' => '1',
        ]);
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => false, CURLOPT_TIMEOUT => 6, CURLOPT_CONNECTTIMEOUT => 3]);
        curl_multi_add_handle($mh, $ch);
        $curls[$code] = $ch;
    }
    $running = null;
    do { curl_multi_exec($mh, $running); curl_multi_select($mh); } while ($running > 0);
    foreach ($curls as $code => $ch) {
        $raw = curl_multi_getcontent($ch);
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
        $data = json_decode($raw, true);
        if (is_array($data) && !empty($data['groups'])) {
            $matchDb = 0;
            $subjs = [];
            foreach ($data['groups'] as $g) {
                $subjs[] = trim($g['subject_code'] ?? '');
                foreach ($g['students'] ?? [] as $st) {
                    if (isset($allDbStudents[$st['user_code'] ?? ''])) $matchDb++;
                }
            }
            if ($matchDb > 0) {
                $foundMore[$code] = [
                    'matches' => $matchDb,
                    'subjs' => array_unique($subjs),
                ];
            }
        }
    }
    curl_multi_close($mh);
}

echo "Additional teachers (201-300, 562-650) matching DB students: " . json_encode($foundMore, JSON_PRETTY_PRINT) . "\n";
