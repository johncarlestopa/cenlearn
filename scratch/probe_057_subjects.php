<?php
require __DIR__ . '/../system/includes/conn.php';

$student = '2025228476';
$ay = '2026-2027';
$sem = '1';

$teachers = [];
$q = $conn->query("SELECT DISTINCT teacher_code FROM classes WHERE schedule_json LIKE '%043057%'");
while ($r = $q->fetch_assoc()) $teachers[] = $r['teacher_code'];

$bySched = [];
foreach ($teachers as $teacher) {
    $url = TECHNOPAL_API_URL . '?' . http_build_query([
        'action' => 'teacher_schedule_students',
        'token' => TECHNOPAL_API_TOKEN,
        'user_code' => $teacher,
        'ay' => $ay,
        'sem' => $sem,
    ]);
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_TIMEOUT => 25]);
    $data = json_decode(trim(curl_exec($ch)), true);
    curl_close($ch);
    foreach ($data['groups'] ?? [] as $g) {
        foreach ($g['schedule_codes'] ?? [] as $sc) {
            if (strpos($sc, '057') === false) continue;
            $has = false;
            foreach ($g['students'] ?? [] as $st) {
                if (strcasecmp(trim($st['user_code'] ?? ''), $student) === 0) $has = true;
            }
            $bySched[$sc][] = [
                'teacher' => $teacher,
                'subj' => $g['subject_description'] ?? '',
                'yl' => $g['year_level'] ?? '',
                'sec' => $g['section_name'] ?? '',
                'has' => $has,
                'n' => count($g['students'] ?? []),
            ];
        }
    }
}

ksort($bySched);
foreach ($bySched as $sc => $rows) {
    echo "$sc\n";
    foreach ($rows as $r) {
        echo "  {$r['subj']} | {$r['teacher']} | Y{$r['yl']} {$r['sec']} | n={$r['n']} | student=" . ($r['has'] ? 'YES' : 'no') . "\n";
    }
}
