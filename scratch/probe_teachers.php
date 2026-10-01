<?php
require_once __DIR__ . '/../system/includes/conn.php';

// Test candidate teacher codes
$candidates = [];
for ($i = 1; $i <= 30; $i++) {
    $candidates[] = 'p' . str_pad($i, 3, '0', STR_PAD_LEFT);
    $candidates[] = 'P' . str_pad($i, 3, '0', STR_PAD_LEFT);
    $candidates[] = 'P' . $i;
    $candidates[] = 'p' . $i;
}
for ($i = 500; $i <= 520; $i++) {
    $candidates[] = 'p' . $i;
    $candidates[] = 'P' . $i;
}

$candidates = array_unique($candidates);
echo "Testing " . count($candidates) . " candidate teacher codes against Technopal API...\n";

$mh = curl_multi_init();
$curls = [];
$found = [];

foreach ($candidates as $code) {
    $url = TECHNOPAL_API_URL . '?' . http_build_query([
        'action' => 'teacher_schedule_students',
        'token' => TECHNOPAL_API_TOKEN,
        'user_code' => $code,
        'ay' => '2026-2027',
        'sem' => '1',
    ]);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_TIMEOUT => 6,
        CURLOPT_CONNECTTIMEOUT => 3,
    ]);
    curl_multi_add_handle($mh, $ch);
    $curls[$code] = $ch;
}

$running = null;
do {
    curl_multi_exec($mh, $running);
    curl_multi_select($mh);
} while ($running > 0);

foreach ($curls as $code => $ch) {
    $raw = curl_multi_getcontent($ch);
    curl_multi_remove_handle($mh, $ch);
    curl_close($ch);
    $data = json_decode($raw, true);
    if (is_array($data) && !empty($data['groups'])) {
        $found[$code] = [
            'teacher_code' => $data['teacher_code'] ?? $code,
            'groups_count' => count($data['groups']),
            'meta' => $data['meta'] ?? null,
            'first_group' => $data['groups'][0]['subject_description'] ?? ''
        ];
    }
}
curl_multi_close($mh);

echo "Found teachers with active schedule in Technopal:\n";
print_r($found);
