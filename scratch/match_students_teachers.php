<?php
require_once __DIR__ . '/../system/includes/conn.php';

// Get all 464 student user_codes from DB
$allDbStudents = [];
$res = $conn->query("SELECT user_code, program_code, year_level, section FROM users WHERE user_group='STUDENT'");
while ($r = $res->fetch_assoc()) {
    $allDbStudents[$r['user_code']] = $r;
}
echo "Total students in DB: " . count($allDbStudents) . "\n";

// List of all discovered teacher codes
$allTeachers = [
    'p005', 'p008', 'p011', 'p016', 'p022', 'p028', 'p038', 'p043', 'p046', 'p048',
    'p049', 'p051', 'p059', 'p060', 'p065', 'p066', 'p070', 'p073', 'p079', 'p083',
    'p085', 'p090', 'p091', 'p099', 'p100', 'P501', 'P502', 'P503', 'P504', 'P505',
    'P511', 'P513', 'P514', 'P516', 'P517', 'P521', 'P522', 'P524', 'P525', 'P526',
    'P527', 'P528', 'P530', 'P531', 'P532', 'P533', 'P535', 'P537', 'P538', 'P540',
    'P541', 'P542', 'P545', 'P547', 'P548', 'P550'
];

$matchedTeachers = [];
$studentClassesFound = []; // student_code => [ [teacher, subject, section, year, course], ... ]

$chunks = array_chunk($allTeachers, 20);
foreach ($chunks as $chunk) {
    $mh = curl_multi_init();
    $curls = [];
    foreach ($chunk as $tc) {
        $url = TECHNOPAL_API_URL . '?' . http_build_query([
            'action' => 'teacher_schedule_students',
            'token' => TECHNOPAL_API_TOKEN,
            'user_code' => $tc,
            'ay' => '2026-2027',
            'sem' => '1',
        ]);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_CONNECTTIMEOUT => 4,
        ]);
        curl_multi_add_handle($mh, $ch);
        $curls[$tc] = $ch;
    }

    $running = null;
    do {
        curl_multi_exec($mh, $running);
        curl_multi_select($mh);
    } while ($running > 0);

    foreach ($curls as $tc => $ch) {
        $raw = curl_multi_getcontent($ch);
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
        $data = json_decode($raw, true);
        if (!is_array($data) || empty($data['groups'])) continue;

        $teacherMatches = 0;
        foreach ($data['groups'] as $g) {
            $subj = trim($g['subject_code'] ?? '') . ' - ' . trim($g['subject_description'] ?? '');
            $sec = trim($g['section_name'] ?? '');
            $yl = intval($g['year_level'] ?? 0);
            $course = trim($g['course_code'] ?? '');
            foreach ($g['students'] ?? [] as $st) {
                $sc = trim($st['user_code'] ?? '');
                if (isset($allDbStudents[$sc])) {
                    $teacherMatches++;
                    $studentClassesFound[$sc][] = [
                        'teacher' => $tc,
                        'subject' => $subj,
                        'course' => $course,
                        'year' => $yl,
                        'section' => $sec,
                    ];
                }
            }
        }
        if ($teacherMatches > 0) {
            $matchedTeachers[$tc] = $teacherMatches;
        }
    }
    curl_multi_close($mh);
}

echo "\n=== TEACHERS WHO TEACH STUDENTS IN OUR DB ===\n";
foreach ($matchedTeachers as $tc => $matches) {
    echo "Teacher $tc: teaches $matches student enrollments from our DB\n";
}

echo "\n=== STUDENT ENROLLMENT STATS FROM TECHNOPAL ===\n";
$studentsWithClasses = count($studentClassesFound);
echo "Students in DB that have classes in Technopal: $studentsWithClasses / " . count($allDbStudents) . "\n";

// Distribution of class counts per student
$dist = [];
foreach ($allDbStudents as $sc => $sInfo) {
    $cCount = count($studentClassesFound[$sc] ?? []);
    $dist[$cCount] = ($dist[$cCount] ?? 0) + 1;
}
ksort($dist);
echo "\nClass count distribution per student:\n";
foreach ($dist as $cCount => $numStudents) {
    echo "  $cCount classes: $numStudents students\n";
}

// Sample students
echo "\nSample students and their full Technopal schedule:\n";
$sampleKeys = array_slice(array_keys($studentClassesFound), 0, 5);
foreach ($sampleKeys as $sk) {
    $st = $allDbStudents[$sk];
    echo "\nStudent $sk ({$st['program_code']} YL:{$st['year_level']}-{$st['section']}):\n";
    foreach ($studentClassesFound[$sk] as $cl) {
        echo "  - [{$cl['teacher']}] {$cl['subject']} ({$cl['course']} {$cl['year']}-{$cl['section']})\n";
    }
}

// Students with 0 classes in Technopal
$zeroStudents = [];
foreach ($allDbStudents as $sc => $sInfo) {
    if (!isset($studentClassesFound[$sc])) {
        $zeroStudents[] = "$sc ({$sInfo['program_code']} {$sInfo['year_level']}-{$sInfo['section']})";
    }
}
echo "\nStudents with 0 classes found in Technopal (" . count($zeroStudents) . "):\n";
echo implode(', ', array_slice($zeroStudents, 0, 10)) . "\n";
