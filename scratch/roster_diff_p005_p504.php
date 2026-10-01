<?php
require __DIR__ . '/../system/includes/conn.php';
$ay = '2026-2027';
$sem = '1';

function apiRosterForClass($teacher, $subjName, $secCode, $schedCodes, $ay, $sem) {
    $url = TECHNOPAL_API_URL . '?' . http_build_query([
        'action' => 'teacher_schedule_students',
        'token' => TECHNOPAL_API_TOKEN,
        'user_code' => $teacher,
        'ay' => $ay,
        'sem' => $sem,
    ]);
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_TIMEOUT => 45]);
    $data = json_decode(trim(curl_exec($ch)), true);
    curl_close($ch);
    $codes = [];
    foreach ($data['groups'] ?? [] as $g) {
        $gSched = $g['schedule_codes'] ?? [];
        $match = false;
        if ($schedCodes && array_intersect($schedCodes, $gSched)) $match = true;
        elseif ($secCode !== '' && trim($g['section_code'] ?? '') === $secCode
            && stripos($g['subject_description'] ?? '', $subjName) !== false) $match = true;
        if (!$match) continue;
        foreach ($g['students'] ?? [] as $st) {
            $codes[trim($st['user_code'] ?? '')] = true;
        }
    }
    return array_keys(array_filter($codes));
}

foreach (['p005', 'P504'] as $teacher) {
    echo "\n===== ROSTER DIFF $teacher =====\n";
    $tc = $conn->real_escape_string($teacher);
    $q = $conn->query("
        SELECT id, class_name, schedule_json FROM classes c
        WHERE UPPER(TRIM(c.teacher_code))=UPPER(TRIM('$tc'))
          AND (c.is_archived=0 OR c.is_archived IS NULL)
          AND (c.is_subject_only=0 OR c.is_subject_only IS NULL)
          AND c.schedule_json LIKE '%technopal%'
        ORDER BY class_name, year_level, section
    ");
    while ($c = $q->fetch_assoc()) {
        $sj = json_decode($c['schedule_json'], true);
        $sched = $sj['technopal_schedule_codes'] ?? [];
        $sec = trim($sj['section_code'] ?? '');
        $api = apiRosterForClass($teacher, $c['class_name'], $sec, $sched, $ay, $sem);
        $db = [];
        $mq = $conn->query("SELECT cm.user_code FROM class_members cm JOIN users u ON cm.user_code=u.user_code WHERE cm.class_id={$c['id']} AND u.user_group='STUDENT'");
        while ($r = $mq->fetch_assoc()) $db[] = $r['user_code'];
        sort($api); sort($db);
        $missing = array_diff($api, $db);
        $extra = array_diff($db, $api);
        if ($missing || $extra || count($api) !== count($db)) {
            echo "{$c['class_name']} (id {$c['id']}) API=" . count($api) . " DB=" . count($db);
            if ($missing) echo " MISSING=" . count($missing) . " [" . implode(',', array_slice($missing, 0, 5)) . (count($missing) > 5 ? '...' : '') . "]";
            if ($extra) echo " EXTRA=" . count($extra) . " [" . implode(',', array_slice($extra, 0, 5)) . (count($extra) > 5 ? '...' : '') . "]";
            echo "\n";
        }
    }
}
