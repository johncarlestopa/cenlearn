<?php
/**
 * Align a student's class_members rows with TechnoPal teacher rosters (same rules as faculty sync).
 * Used on the student My Classes page only — does not change teacher sync or other modules.
 */

if (!defined('CENLEARN_SYNC_LIB_ONLY')) {
    define('CENLEARN_SYNC_LIB_ONLY', true);
}
require_once __DIR__ . '/technopal_autosync.php';
require_once __DIR__ . '/../teacher/sync_subjects.php';

/**
 * Refresh one student's enrollments from TechnoPal teacher_schedule_students APIs
 * for faculty who teach this student's program / year / section (and any class the student is currently in).
 */
function cenlearn_refresh_student_classes_from_technopal(mysqli $conn, string $student_code, bool $force = false): array {
    $student_code = trim($student_code);
    $schoolTerm = function_exists('cenlearn_tp_detect_school_term')
        ? cenlearn_tp_detect_school_term()
        : ['ay' => cenlearn_tp_current_ay(), 'sem' => '2', 'sem_name' => 'Second Semester'];
    $ay      = $schoolTerm['ay'];
    $sem     = $schoolTerm['sem'];
    $semName = $schoolTerm['sem_name'] ?? (($sem === '2') ? 'Second Semester' : 'First Semester');

    $result = [
        'success'            => true,
        'teachers'           => 0,
        'enrolled'           => 0,
        'removed'            => 0,
        'total_classes'      => 0,
        'academic_year_name' => $ay,
        'semester_name'      => $semName,
        'skipped'            => false,
    ];

    if ($student_code === '' || !defined('TECHNOPAL_API_URL') || !defined('TECHNOPAL_API_TOKEN')) {
        $result['success'] = false;
        $result['msg'] = 'TechnoPal API configuration is missing.';
        return $result;
    }

    $ucEsc = $conn->real_escape_string($student_code);
    $uq = $conn->query("SELECT user_code, user_group, program_code, year_level, section FROM users WHERE user_code='$ucEsc' LIMIT 1");
    if (!$uq || !($u = $uq->fetch_assoc()) || strtoupper($u['user_group'] ?? '') !== 'STUDENT') {
        $result['success'] = false;
        $result['msg'] = 'Only student accounts can refresh student classes.';
        return $result;
    }

    if (session_status() === PHP_SESSION_NONE && function_exists('cenlearn_start_session')) {
        cenlearn_start_session();
    }
    $cacheKey = 'cenlearn_stu_class_sync_' . strtoupper($student_code);
    $now = time();
    if (!$force && !empty($_SESSION[$cacheKey]) && ($now - (int)$_SESSION[$cacheKey]) < 300) {
        $result['skipped'] = true;
        return $result;
    }

    $prog = strtoupper(trim($u['program_code'] ?? ''));
    $yl   = (int)($u['year_level'] ?? 0);
    $sec  = strtoupper(trim($u['section'] ?? ''));

    $secParts = [];
    if ($prog !== '') {
        $secParts[] = "UPPER(TRIM(c.program_code)) = '$prog'";
    }
    if ($yl > 0) {
        $secParts[] = "c.year_level = $yl";
    }
    if ($sec !== '') {
        $secParts[] = "UPPER(TRIM(c.section)) = '$sec'";
    }
    $secMatchSql = !empty($secParts) ? ('(' . implode(' AND ', $secParts) . ')') : '1=1';

    $tq = $conn->query("
        SELECT DISTINCT c.teacher_code
        FROM classes c
        LEFT JOIN class_members cm ON cm.class_id = c.id AND cm.user_code = '$ucEsc'
        WHERE (c.is_archived = 0 OR c.is_archived IS NULL)
          AND (c.is_subject_only = 0 OR c.is_subject_only IS NULL)
          AND c.schedule_json LIKE '%technopal_schedule_codes%'
          AND c.teacher_code != ''
          AND (cm.user_code IS NOT NULL OR $secMatchSql)
        LIMIT 40
    ");
    if (!$tq) {
        return $result;
    }

    $sectionDict = [
        '058' => ['course_code' => 'IS', 'year_level' => 1, 'section_name' => 'A'],
        '063' => ['course_code' => 'IS', 'year_level' => 1, 'section_name' => 'B'],
        '057' => ['course_code' => 'IS', 'year_level' => 2, 'section_name' => 'A'],
        '056' => ['course_code' => 'IS', 'year_level' => 2, 'section_name' => 'B'],
        '062' => ['course_code' => 'IS', 'year_level' => 3, 'section_name' => 'A'],
        '061' => ['course_code' => 'IS', 'year_level' => 3, 'section_name' => 'B'],
        '060' => ['course_code' => 'IS', 'year_level' => 4, 'section_name' => 'A'],
        '059' => ['course_code' => 'IS', 'year_level' => 4, 'section_name' => 'B'],
    ];

    $dbSecQ = $conn->query("
        SELECT DISTINCT program_code, year_level, section,
               JSON_UNQUOTE(JSON_EXTRACT(schedule_json, '$.section_code')) as sc
        FROM classes
        WHERE schedule_json LIKE '%\"section_code\"%'
          AND year_level > 0 AND section != ''
    ");
    if ($dbSecQ) {
        while ($dbSecRow = $dbSecQ->fetch_assoc()) {
            $sc = trim($dbSecRow['sc'] ?? '');
            if ($sc !== '' && !isset($sectionDict[$sc])) {
                $sectionDict[$sc] = [
                    'course_code'  => trim($dbSecRow['program_code']),
                    'year_level'   => (int)$dbSecRow['year_level'],
                    'section_name' => trim($dbSecRow['section']),
                    'section_code' => $sc,
                ];
            }
        }
    }

    while ($tRow = $tq->fetch_assoc()) {
        $teacher = trim($tRow['teacher_code'] ?? '');
        if ($teacher === '') {
            continue;
        }
        $result['teachers']++;

        $apiUrl = TECHNOPAL_API_URL . '?' . http_build_query([
            'action'    => 'teacher_schedule_students',
            'token'     => TECHNOPAL_API_TOKEN,
            'user_code' => $teacher,
            'ay'        => $ay,
            'sem'       => $sem,
        ]);
        $ch = curl_init($apiUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
        ]);
        $raw = curl_exec($ch);
        curl_close($ch);
        $data = json_decode(trim((string)$raw), true);
        if (!is_array($data) || empty($data['ok']) || empty($data['groups'])) {
            continue;
        }
        if (!empty($data['academic_year_name'])) {
            $result['academic_year_name'] = $data['academic_year_name'];
        }
        if (!empty($data['semester_name'])) {
            $result['semester_name'] = $data['semester_name'];
        }

        $normPayload = function_exists('cenlearn_tp_normalize_groups')
            ? cenlearn_tp_normalize_groups($data['groups'])
            : ['groups' => $data['groups'], 'is_v2' => false, 'valid_count' => count($data['groups'])];
        $normGroups = $normPayload['groups'];
        $isV2Nested = !empty($normPayload['is_v2']);
        if (empty($normGroups) || (int)($normPayload['valid_count'] ?? 0) === 0) {
            continue;
        }

        foreach ($normGroups as $g) {
            $sc = trim($g['section_code'] ?? '');
            $sn = trim($g['section_name'] ?? '');
            $ylg = (int)($g['year_level'] ?? 0);
            $cc = trim($g['course_code'] ?? '');
            $stCount = count($g['students'] ?? []);
            if ($sc !== '' && $ylg > 0 && $sn !== '' && $cc !== '') {
                if (!isset($sectionDict[$sc]) || $stCount > ($sectionDict[$sc]['student_count'] ?? 0)) {
                    $sectionDict[$sc] = [
                        'course_code'   => $cc,
                        'year_level'    => $ylg,
                        'section_name'  => $sn,
                        'section_code'  => $sc,
                        'student_count' => $stCount,
                    ];
                }
            }
        }

        $scheduleHosts = function_exists('cenlearn_tp_build_schedule_hosts')
            ? cenlearn_tp_build_schedule_hosts($normGroups)
            : [];
        $keepClassIds = [];
        $syncedTeacherOnce = false;
        $resolvedGroups = [];
        $blockAggRegCount = [];
        $studentHomeBlockAggs = [];

        foreach ($normGroups as $group) {
            $raw_subj_code = trim($group['subject_code'] ?? '');
            $raw_subj_name = trim($group['subject_description'] ?? '');
            if ($raw_subj_name === '' && $raw_subj_code === '') {
                continue;
            }
            if ($raw_subj_name === '') {
                $raw_subj_name = $raw_subj_code;
            }
            if ($raw_subj_code === '') {
                $raw_subj_code = $raw_subj_name;
            }
            $norm_subj_code = preg_replace('/\s+/', ' ', $raw_subj_code);
            $norm_subj_name = preg_replace('/\s+/', ' ', $raw_subj_name);
            $course_code = trim($group['course_code'] ?? '');
            $year_lvl = (int)($group['year_level'] ?? 0);
            $sec_name = trim($group['section_name'] ?? '');
            $sec_code = trim($group['section_code'] ?? '');
            $sched_codes = $group['schedule_codes'] ?? [];

            $students = $group['students'] ?? [];
            $inGroup = false;
            $validStudentCount = 0;
            foreach ($students as $st) {
                $stCode = trim($st['user_code'] ?? '');
                if ($stCode === '') continue;
                $validStudentCount++;
                if (strcasecmp($stCode, $student_code) === 0) {
                    $inGroup = true;
                }
            }

            [$resolvedSecCode, $resolvedSecName, $resolvedYear, $resolvedCourse] = cenlearn_resolve_group_from_schedule_codes(
                $sched_codes,
                $sectionDict,
                $norm_subj_code,
                $course_code,
                $year_lvl,
                $sec_name,
                $sec_code
            );

            if (function_exists('cenlearn_tp_host_for_group')) {
                $hostGroup = cenlearn_tp_host_for_group($sched_codes, $scheduleHosts, $sec_code);
                if ($hostGroup !== null) {
                    $resolvedSecCode = $hostGroup['section_code'];
                    $resolvedSecName = $hostGroup['section_name'] !== '' ? $hostGroup['section_name'] : $resolvedSecName;
                    $resolvedYear    = $hostGroup['year_level'] > 0 ? $hostGroup['year_level'] : $resolvedYear;
                    $resolvedCourse  = $hostGroup['course_code'] !== '' ? $hostGroup['course_code'] : $resolvedCourse;
                }
            }

            $filteredSchedCodes = [];
            if ($resolvedSecCode !== '') {
                foreach ($sched_codes as $scItem) {
                    if (preg_match('/^\d{3}(\d{3})/', trim((string)$scItem), $mSc) && $mSc[1] === $resolvedSecCode) {
                        $filteredSchedCodes[] = $scItem;
                    }
                }
            }
            $effectiveSchedCodes = !empty($filteredSchedCodes) ? $filteredSchedCodes : $sched_codes;

            $aggKey = strtoupper($norm_subj_code . '||' . $norm_subj_name . '||' . (int)$resolvedYear . '||' . $resolvedCourse . '||' . $resolvedSecName . '||' . $resolvedSecCode);
            $bKey = ($resolvedSecCode !== '' && $resolvedCourse !== '' && $resolvedSecName !== '' && $resolvedYear > 0)
                ? strtoupper($resolvedSecCode . '||' . $resolvedCourse . '||' . $resolvedYear . '||' . $resolvedSecName)
                : '';

            $isHomeMatch = ($bKey !== ''
                && strcasecmp($course_code, $resolvedCourse) === 0
                && strcasecmp($sec_name, $resolvedSecName) === 0
                && $year_lvl === (int)$resolvedYear);
            if ($isHomeMatch) {
                $blockAggRegCount[$bKey][$aggKey] = ($blockAggRegCount[$bKey][$aggKey] ?? 0) + $validStudentCount;
                if ($inGroup) {
                    $studentHomeBlockAggs[$bKey][$aggKey] = true;
                }
            }

            $resolvedGroups[] = [
                'inGroup'         => $inGroup,
                'aggKey'          => $aggKey,
                'bKey'            => $bKey,
                'norm_subj_code'  => $norm_subj_code,
                'norm_subj_name'  => $norm_subj_name,
                'resolvedCourse'  => $resolvedCourse,
                'resolvedSecName' => $resolvedSecName,
                'resolvedSecCode' => $resolvedSecCode,
                'resolvedYear'    => (int)$resolvedYear,
                'sched_codes'     => $effectiveSchedCodes,
            ];
        }

        // Mirror sync_subjects.php: V2 nested API is already non-deduplicated; only apply one-way
        // primary-block dedup propagation for legacy V1 flat API responses.
        $primaryBlockAgg = [];
        $confirmedBlockKeys = [];
        if (!$isV2Nested) {
            foreach ($blockAggRegCount as $bk => $aggCounts) {
                arsort($aggCounts);
                $topAgg = (string)key($aggCounts);
                $topCnt = (int)current($aggCounts);
                if ($topAgg !== '' && $topCnt >= 5) {
                    $primaryBlockAgg[$bk] = $topAgg;
                    if (!empty($studentHomeBlockAggs[$bk][$topAgg])) {
                        $confirmedBlockKeys[$bk] = true;
                    }
                }
            }
        }

        foreach ($resolvedGroups as $rg) {
            $isDedupSibling = (!$isV2Nested
                && $rg['bKey'] !== ''
                && !empty($confirmedBlockKeys[$rg['bKey']])
                && isset($primaryBlockAgg[$rg['bKey']])
                && $rg['aggKey'] !== $primaryBlockAgg[$rg['bKey']]);
            if (!$rg['inGroup'] && !$isDedupSibling) {
                continue;
            }

            $classId = cenlearn_student_match_teacher_class(
                $conn,
                $teacher,
                $rg['norm_subj_code'],
                $rg['norm_subj_name'],
                $rg['resolvedCourse'],
                $rg['resolvedSecName'],
                $rg['resolvedSecCode'],
                $rg['resolvedYear'],
                $rg['sched_codes'],
                $ay
            );
            if ($classId <= 0 && !$isV2Nested && !$syncedTeacherOnce && function_exists('cenlearn_sync_single_teacher')) {
                $syncedTeacherOnce = true;
                if ($sem === '2' && function_exists('cenlearn_tp_archive_first_semester')) {
                    cenlearn_tp_archive_first_semester($conn, $teacher, $ay);
                }
                cenlearn_sync_single_teacher($conn, $teacher, $ay, $sem, 1);
                $classId = cenlearn_student_match_teacher_class(
                    $conn,
                    $teacher,
                    $rg['norm_subj_code'],
                    $rg['norm_subj_name'],
                    $rg['resolvedCourse'],
                    $rg['resolvedSecName'],
                    $rg['resolvedSecCode'],
                    $rg['resolvedYear'],
                    $rg['sched_codes'],
                    $ay
                );
            }
            if ($classId <= 0) {
                continue;
            }

            $keepClassIds[$classId] = true;
            $ins = $conn->query("INSERT IGNORE INTO class_members (class_id, user_code) VALUES ($classId, '$ucEsc')");
            if ($ins && $conn->affected_rows > 0) {
                $result['enrolled']++;
            }
        }

        $tcEsc = $conn->real_escape_string($teacher);
        // Preserve and enroll regular block students into sibling classes reconstructed from TechnoPal dedup
        if (!empty($confirmedBlockKeys)) {
            $ayEsc  = $conn->real_escape_string($ay);
            $semEsc = $conn->real_escape_string($sem);
            foreach (array_keys($confirmedBlockKeys) as $cbKey) {
                $parts = explode('||', $cbKey);
                if (count($parts) !== 4) continue;
                [$bSecCode, $bCourse, $bYear, $bSecName] = $parts;
                $bSecCodeEsc = $conn->real_escape_string($bSecCode);
                $bCourseEsc  = $conn->real_escape_string($bCourse);
                $bSecNameEsc = $conn->real_escape_string($bSecName);
                $bYearInt    = (int)$bYear;
                $recQ = $conn->query("
                    SELECT id FROM classes
                    WHERE UPPER(teacher_code) = UPPER('$tcEsc')
                      AND (is_archived = 0 OR is_archived IS NULL)
                      AND (is_subject_only = 0 OR is_subject_only IS NULL)
                      AND school_year = '$ayEsc'
                      AND schedule_json LIKE '%\"dedup_reconstructed\":true%'
                      AND JSON_UNQUOTE(JSON_EXTRACT(schedule_json, '$.semester')) = '$semEsc'
                      AND JSON_UNQUOTE(JSON_EXTRACT(schedule_json, '$.section_code')) = '$bSecCodeEsc'
                      AND UPPER(TRIM(program_code)) = UPPER('$bCourseEsc')
                      AND year_level = $bYearInt
                      AND UPPER(TRIM(section)) = UPPER('$bSecNameEsc')
                ");
                while ($recQ && ($recRow = $recQ->fetch_assoc())) {
                    $recId = (int)$recRow['id'];
                    $keepClassIds[$recId] = true;
                    $insRec = $conn->query("INSERT IGNORE INTO class_members (class_id, user_code) VALUES ($recId, '$ucEsc')");
                    if ($insRec && $conn->affected_rows > 0) {
                        $result['enrolled']++;
                    }
                }
            }
        }
        if (!empty($keepClassIds)) {
            $keepList = implode(',', array_map('intval', array_keys($keepClassIds)));
            $conn->query("
                DELETE cm FROM class_members cm
                INNER JOIN classes c ON c.id = cm.class_id
                WHERE cm.user_code = '$ucEsc'
                  AND UPPER(c.teacher_code) = UPPER('$tcEsc')
                  AND (c.is_archived = 0 OR c.is_archived IS NULL)
                  AND (c.is_subject_only = 0 OR c.is_subject_only IS NULL)
                  AND c.schedule_json LIKE '%technopal_schedule_codes%'
                  AND cm.class_id NOT IN ($keepList)
            ");
            $result['removed'] += max(0, (int)$conn->affected_rows);
        } else {
            $conn->query("
                DELETE cm FROM class_members cm
                INNER JOIN classes c ON c.id = cm.class_id
                WHERE cm.user_code = '$ucEsc'
                  AND UPPER(c.teacher_code) = UPPER('$tcEsc')
                  AND (c.is_archived = 0 OR c.is_archived IS NULL)
                  AND (c.is_subject_only = 0 OR c.is_subject_only IS NULL)
                  AND c.schedule_json LIKE '%technopal_schedule_codes%'
            ");
            $result['removed'] += max(0, (int)$conn->affected_rows);
        }
    }

    $cntQ = $conn->query("
        SELECT COUNT(*) AS cnt
        FROM class_members cm
        INNER JOIN classes c ON c.id = cm.class_id
        WHERE cm.user_code = '$ucEsc'
          AND (c.is_archived = 0 OR c.is_archived IS NULL)
          AND (c.is_subject_only = 0 OR c.is_subject_only IS NULL)
    ");
    if ($cntQ && ($cntRow = $cntQ->fetch_assoc())) {
        $result['total_classes'] = (int)$cntRow['cnt'];
    }

    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION[$cacheKey] = $now;
    }
    return $result;
}

function cenlearn_student_match_teacher_class(
    mysqli $conn,
    string $teacher_code,
    string $subj_code,
    string $subj_name,
    string $course_code,
    string $sec_name,
    string $sec_code,
    int $year_level,
    array $sched_codes,
    string $ay
): int {
    $tcEsc = $conn->real_escape_string($teacher_code);
    $subj_code_esc = $conn->real_escape_string($subj_code);
    $subj_name_esc = $conn->real_escape_string($subj_name);
    $course_esc = $conn->real_escape_string($course_code);
    $sec_esc = $conn->real_escape_string($sec_name);
    $ay_esc = $conn->real_escape_string($ay);

    $classQuery = $conn->query("
        SELECT id, year_level, schedule_json FROM classes
        WHERE teacher_code = '$tcEsc'
          AND (is_subject_only = 0 OR is_subject_only IS NULL)
          AND (is_archived = 0 OR is_archived IS NULL)
          AND (
              UPPER(TRIM(class_name)) = UPPER(TRIM('$subj_name_esc'))
              OR UPPER(TRIM(subject)) = UPPER(TRIM('$subj_code_esc'))
          )
          AND UPPER(TRIM(program_code)) = UPPER(TRIM('$course_esc'))
          AND UPPER(TRIM(section)) = UPPER(TRIM('$sec_esc'))
          AND (school_year = '$ay_esc' OR school_year IS NULL OR school_year = '')
    ");

    $bestId = 0;
    $bestScore = -1;
    if ($classQuery) {
        while ($candidate = $classQuery->fetch_assoc()) {
            $candId = (int)$candidate['id'];
            $stored = json_decode($candidate['schedule_json'] ?? '', true);
            if (!is_array($stored)) {
                $stored = [];
            }
            $storedSection = trim((string)($stored['section_code'] ?? ''));
            $storedCodes = $stored['technopal_schedule_codes'] ?? [];
            if (!is_array($storedCodes)) {
                $storedCodes = [];
            }

            if (!empty($storedCodes) && !empty($sched_codes) && array_intersect($storedCodes, $sched_codes)) {
                if ($sec_code !== '' && $storedSection !== '' && strcasecmp($storedSection, $sec_code) !== 0) {
                    continue;
                }
                $score = 20000;
            } elseif ($storedSection !== '' && $sec_code !== '' && strcasecmp($storedSection, $sec_code) === 0) {
                if ((int)$candidate['year_level'] !== $year_level) {
                    continue;
                }
                $score = 10000;
            } else {
                if ($storedSection !== '' && $sec_code !== '' && strcasecmp($storedSection, $sec_code) !== 0) {
                    continue;
                }
                if ((int)$candidate['year_level'] !== $year_level) {
                    continue;
                }
                if (!empty($storedCodes) && !empty($sched_codes) && !array_intersect($storedCodes, $sched_codes)) {
                    continue;
                }
                $score = 100;
            }

            if ($score > $bestScore) {
                $bestScore = $score;
                $bestId = $candId;
            }
        }
    }

    return $bestId;
}
