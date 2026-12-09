<?php
if (session_status() === PHP_SESSION_NONE) session_start();
include __DIR__ . '/../includes/conn.php';
include_once __DIR__ . '/../includes/programs.php';

if (!defined('CENLEARN_SYNC_LIB_ONLY')) {
    header('Content-Type: application/json; charset=utf-8');

    if (empty($_SESSION['user'])) {
        echo json_encode(['success' => false, 'msg' => 'Authentication required. Please log in.']);
        exit;
    }

    $user = $_SESSION['user'];
    $role = strtoupper($user['user_group'] ?? '');
    if (!in_array($role, ['TEACHER', 'ADMIN', 'SUPERADMIN'])) {
        echo json_encode(['success' => false, 'msg' => 'Access denied. Only faculty and administrators can sync subjects.']);
        exit;
    }
}

if (!defined('TECHNOPAL_API_URL') || !defined('TECHNOPAL_API_TOKEN')) {
    echo json_encode(['success' => false, 'msg' => 'TechnoPal API configuration is missing.']);
    exit;
}

include_once __DIR__ . '/../includes/technopal_autosync.php';

// Academic Year and Semester
$ay = trim($_POST['ay'] ?? '');
if (empty($ay)) {
    if (function_exists('cenlearn_tp_current_ay')) {
        $ay = cenlearn_tp_current_ay();
    } else {
        $currentYear = (int)date('Y');
        $currentMonth = (int)date('n');
        $ay = ($currentMonth >= 7) ? ($currentYear . '-' . ($currentYear + 1)) : (($currentYear - 1) . '-' . $currentYear);
    }
}
$sem = trim($_POST['sem'] ?? '');
if ($sem === '') {
    $schoolTerm = function_exists('cenlearn_tp_detect_school_term') ? cenlearn_tp_detect_school_term($ay) : null;
    $sem = is_array($schoolTerm) && !empty($schoolTerm['sem']) ? (string)$schoolTerm['sem'] : '2';
}
$archiveOld = isset($_POST['archive_old']) ? (int)$_POST['archive_old'] : 1;
$syncDept = isset($_POST['sync_dept']) && (int)$_POST['sync_dept'] === 1;

// Ensure schedule columns exist in classes table
safeAddColumns($conn, 'classes', [
    'schedule_json' => 'text DEFAULT NULL',
    'schedule_room' => 'varchar(50) DEFAULT NULL',
    'school_year'   => 'varchar(20) DEFAULT NULL'
]);
safeAddColumns($conn, 'users', [
    'department'    => 'varchar(20) DEFAULT NULL'
]);

/**
 * Map TechnoPal schedule codes (term + section code + subject) to year/section/course.
 * Skips dictionary lookup when the group's program does not match the embedded section (e.g. ABH on IS code 063).
 */
function cenlearn_resolve_group_from_schedule_codes(array $sched_codes, array $sectionDict, $subj_code, $course_code, $year_lvl, $sec_name, $sec_code) {
    $resolvedSecCode = $sec_code;
    $resolvedSecName = $sec_name;
    $resolvedYear    = (int)$year_lvl;
    $resolvedCourse  = $course_code;

    $normSubj = strtoupper(preg_replace('/[^A-Z0-9]/', '', (string)$subj_code));
    $groupCourse = strtoupper(trim((string)$course_code));

    $best = null;
    foreach ($sched_codes as $scRaw) {
        $sc = trim((string)$scRaw);
        if (!preg_match('/^\d{3}(\d{3})(.*)$/', $sc, $m) || !isset($sectionDict[$m[1]])) {
            continue;
        }
        $dict = $sectionDict[$m[1]];
        $tail = strtoupper(preg_replace('/[^A-Z0-9]/', '', (string)$m[2]));
        $subjMatch = ($normSubj !== '' && $tail !== ''
            && (strpos($tail, $normSubj) !== false || strpos($normSubj, $tail) !== false));
        $score = $subjMatch ? 2 : 1;
        if ($best === null || $score > $best['score']) {
            $best = ['score' => $score, 'sec' => $m[1], 'dict' => $dict];
        }
    }
    if ($best !== null) {
        $resolvedSecCode = $best['sec'];
        $resolvedSecName = $best['dict']['section_name'];
        $resolvedYear    = (int)$best['dict']['year_level'];
        $resolvedCourse  = $best['dict']['course_code'];
    }

    return [$resolvedSecCode, $resolvedSecName, $resolvedYear, $resolvedCourse];
}

if (!function_exists('cenlearn_tp_norm_sched_code')) {
    function cenlearn_tp_norm_sched_code($code) {
        return strtoupper(preg_replace('/\s+/', ' ', trim((string)$code)));
    }
}

if (!function_exists('cenlearn_tp_normalize_groups')) {
    /**
     * Normalize TechnoPal teacher_schedule_students `groups` across both schemas:
     *  - V2 nested schema: groups[] -> {subject_code, subject_description, schedules: [{schedule_code, sections: [{section_code, section_name, course_code, year_level, students}]}]}
     *  - V1 flat schema:   groups[] -> {subject_code, subject_description, course_code, year_level, section_code, section_name, schedule_codes, students}
     *
     * Returns ['groups' => array, 'is_v2' => bool, 'valid_count' => int].
     */
    function cenlearn_tp_normalize_groups(array $rawGroups) {
        $flat = [];
        $isV2 = false;
        $validCount = 0;

        foreach ($rawGroups as $g) {
            if (!is_array($g)) continue;
            if (isset($g['schedules']) && is_array($g['schedules'])) {
                $isV2 = true;
                $subjCode = trim((string)($g['subject_code'] ?? ''));
                $subjDesc = trim((string)($g['subject_description'] ?? ''));
                foreach ($g['schedules'] as $sch) {
                    if (!is_array($sch)) continue;
                    $schedCode = trim((string)($sch['schedule_code'] ?? ''));
                    $sections = $sch['sections'] ?? [];
                    if (!is_array($sections)) continue;
                    foreach ($sections as $sec) {
                        if (!is_array($sec)) continue;
                        $secCode = trim((string)($sec['section_code'] ?? ''));
                        $secName = trim((string)($sec['section_name'] ?? ''));
                        $course  = trim((string)($sec['course_code'] ?? ''));
                        $yl      = (int)($sec['year_level'] ?? 0);
                        $sts     = (isset($sec['students']) && is_array($sec['students'])) ? $sec['students'] : [];
                        if ($schedCode !== '' || ($course !== '' && $secName !== '')) {
                            $validCount++;
                        }
                        $flat[] = [
                            'subject_code'        => $subjCode,
                            'subject_description' => $subjDesc,
                            'course_code'         => $course,
                            'course_name'         => trim((string)($sec['course_name'] ?? '')),
                            'year_level'          => $yl,
                            'section_code'        => $secCode,
                            'section_name'        => $secName,
                            'schedule_codes'      => $schedCode !== '' ? [$schedCode] : [],
                            'students'            => $sts,
                        ];
                    }
                }
            } else {
                $hasMeta = !empty($g['schedule_codes'])
                    || (trim((string)($g['course_code'] ?? '')) !== '' && trim((string)($g['section_name'] ?? '')) !== '')
                    || !empty($g['students']);
                if ($hasMeta) {
                    $validCount++;
                }
                $flat[] = $g;
            }
        }

        return [
            'groups'      => $flat,
            'is_v2'       => $isV2,
            'valid_count' => $validCount,
        ];
    }
}

if (!function_exists('cenlearn_tp_build_schedule_hosts')) {
    /**
     * A TechnoPal schedule code is the real class: 3-digit term + 3-digit host section code + subject.
     * The "host" group is the group in the same API response whose own section_code is the section
     * embedded in that schedule code (e.g. 043329GEC 109 → the BSEDMATH 2-B group, section 329).
     * Irregular / cross-enrolled students are returned under their own section but share the host's
     * schedule code, so they belong in the host's class.
     */
    function cenlearn_tp_build_schedule_hosts(array $groups) {
        $hosts = [];
        foreach ($groups as $g) {
            $secCode = trim((string)($g['section_code'] ?? ''));
            if ($secCode === '') continue;
            foreach (($g['schedule_codes'] ?? []) as $scRaw) {
                $key = cenlearn_tp_norm_sched_code($scRaw);
                if (!preg_match('/^\d{3}(\d{3})/', $key, $m) || $m[1] !== $secCode) continue;
                $cnt = count($g['students'] ?? []);
                if (!isset($hosts[$key]) || $cnt > $hosts[$key]['count']) {
                    $hosts[$key] = [
                        'section_code' => $secCode,
                        'section_name' => trim((string)($g['section_name'] ?? '')),
                        'year_level'   => (int)($g['year_level'] ?? 0),
                        'course_code'  => trim((string)($g['course_code'] ?? '')),
                        'count'        => $cnt,
                    ];
                }
            }
        }
        return $hosts;
    }
}

if (!function_exists('cenlearn_tp_host_for_group')) {
    /**
     * Resolve the host class for a group from its schedule_codes.
     * If a group's own section_code matches one of its schedule_codes, it is itself the host.
     * Otherwise (irregular / cross-enrolled spillover group), return the best matching host class
     * so no fake spillover class is created.
     */
    function cenlearn_tp_host_for_group(array $sched_codes, array $hosts, $own_sec_code = '') {
        $own_sec_code = trim((string)$own_sec_code);
        if ($own_sec_code !== '') {
            foreach ($sched_codes as $scRaw) {
                $key = cenlearn_tp_norm_sched_code($scRaw);
                if (isset($hosts[$key]) && $hosts[$key]['section_code'] === $own_sec_code) {
                    return $hosts[$key];
                }
            }
        }
        $best = null;
        foreach ($sched_codes as $scRaw) {
            $key = cenlearn_tp_norm_sched_code($scRaw);
            if (!isset($hosts[$key])) continue;
            $h = $hosts[$key];
            if ($best === null || ($h['count'] ?? 0) > ($best['count'] ?? 0)) {
                $best = $h;
            }
        }
        return $best;
    }
}

/**
 * Core function to synchronize a single teacher's schedule and students with TechnoPal API
 */
function cenlearn_sync_single_teacher($conn, $teacher_code, $ay, $sem, $archiveOld = 1, $asHistory = false) {
    if ($asHistory) $archiveOld = 0;
    $apiUrl = TECHNOPAL_API_URL . '?' . http_build_query([
        'action'    => 'teacher_schedule_students',
        'token'     => TECHNOPAL_API_TOKEN,
        'user_code' => $teacher_code,
        'ay'        => $ay,
        'sem'       => $sem,
    ]);

    $ch = curl_init($apiUrl);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_TIMEOUT        => 45,
        CURLOPT_CONNECTTIMEOUT => 12,
        CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
        CURLOPT_USERAGENT      => 'CenLearn/2.0 (TechnoPal Sync)',
    ]);

    $rawResponse = curl_exec($ch);
    $curlError   = curl_error($ch);
    $httpCode    = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($curlError || $httpCode !== 200 || empty($rawResponse)) {
        return [
            'success' => false,
            'msg'     => 'Could not reach TechnoPal API: ' . ($curlError ?: "HTTP Status $httpCode"),
        ];
    }

    $data = json_decode(trim($rawResponse), true);
    if (!is_array($data) || empty($data['ok'])) {
        $err = $data['error'] ?? 'Invalid response from TechnoPal API';
        return ['success' => false, 'msg' => "TechnoPal error: $err"];
    }

    $rawGroups = $data['groups'] ?? [];
    if (empty($rawGroups)) {
        return [
            'success'         => true,
            'msg'             => "No assigned subjects or student schedules found for teacher ($teacher_code) in $ay (Semester $sem).",
            'created_classes' => 0,
            'updated_classes' => 0,
            'archived_classes'=> 0,
            'total_enrolled'  => 0,
            'details'         => [],
        ];
    }

    $normPayload = cenlearn_tp_normalize_groups($rawGroups);
    $groups      = $normPayload['groups'];
    $isV2Nested  = !empty($normPayload['is_v2']);
    if (empty($groups) || (int)($normPayload['valid_count'] ?? 0) === 0) {
        return [
            'success' => false,
            'msg'     => "TechnoPal API returned an unrecognized or empty schedule structure for teacher ($teacher_code); skipped sync to protect existing classes.",
        ];
    }

    $tc_esc = $conn->real_escape_string($teacher_code);
    $codeCol = $conn->query("SHOW COLUMNS FROM classes LIKE 'class_code'");
    if ($codeCol && ($codeColRow = $codeCol->fetch_assoc()) && preg_match('/varchar\((\d+)\)/i', (string)$codeColRow['Type'], $codeLen) && (int)$codeLen[1] < 50) {
        $conn->query("ALTER TABLE classes MODIFY class_code varchar(50) NOT NULL");
    }
    $ay_esc = $conn->real_escape_string($ay);

    // Ensure faculty account exists in users table and has department assigned
    $checkTeacher = $conn->query("SELECT id, user_code, department, first_name, last_name FROM users WHERE UPPER(TRIM(user_code)) = UPPER(TRIM('$tc_esc')) LIMIT 1");
    $firstCourse = !empty($groups[0]['course_code']) ? trim($groups[0]['course_code']) : '';
    $tDept = function_exists('get_department_for_program') ? get_department_for_program($firstCourse) : '';
    $tDeptEsc = $conn->real_escape_string($tDept);
    if (!$checkTeacher || $checkTeacher->num_rows === 0) {
        $defaultPw = $conn->real_escape_string(password_hash($teacher_code, PASSWORD_DEFAULT));
        $conn->query("
            INSERT INTO users 
            (user_code, password_hash, first_name, last_name, department, user_group, is_active, api_cached_at)
            VALUES 
            ('$tc_esc', '$defaultPw', 'Faculty', '$tc_esc', '$tDeptEsc', 'TEACHER', 1, NOW())
        ");
    } else {
        $tRow = $checkTeacher->fetch_assoc();
        $updates = [];
        if (empty($tRow['department']) && $tDept !== '') {
            $updates[] = "department = '$tDeptEsc'";
        }
        if (trim(($tRow['first_name'] ?? '') . ($tRow['last_name'] ?? '')) === '') {
            $updates[] = "first_name = 'Faculty', last_name = '$tc_esc'";
        }
        if (!empty($updates)) {
            $conn->query("UPDATE users SET " . implode(', ', $updates) . " WHERE id = " . (int)$tRow['id']);
        }
    }

    $createdClassesCount = 0;
    $updatedClassesCount = 0;
    $totalEnrolledCount  = 0;
    $archivedOldCount    = 0;
    $syncedDetails       = [];
    $claimedClassIds     = [];

    // Auto-Archive Previous Academic Year Subjects for this teacher
    if ($archiveOld && !empty($groups)) {
        $prevAy = (intval(substr($ay, 0, 4)) - 1) . '-' . substr($ay, 0, 4);
        $prevAyEsc = $conn->real_escape_string($prevAy);

        $findOld = $conn->query("
            SELECT id FROM classes 
            WHERE teacher_code = '$tc_esc'
              AND (is_archived = 0 OR is_archived IS NULL)
              AND (is_subject_only = 0 OR is_subject_only IS NULL)
              AND school_year IS NOT NULL
              AND school_year != ''
              AND school_year != '$ay_esc'
        ");
        if ($findOld && $findOld->num_rows > 0) {
            $oldIds = [];
            while ($row = $findOld->fetch_assoc()) {
                $oldIds[] = (int)$row['id'];
            }
            if (!empty($oldIds)) {
                $idList = implode(',', $oldIds);
                $conn->query("
                    UPDATE classes 
                    SET is_archived = 1, 
                        archived_at = NOW(),
                        school_year = IF(school_year IS NULL OR school_year = '', '$prevAyEsc', school_year)
                    WHERE id IN ($idList)
                ");
                $archivedOldCount = count($oldIds);
            }
        }
    }

    // ── Build Section Dictionary to Accurately Resolve Schedule Codes ──
    // TechnoPal schedule codes embed the true section code: 3 digits term + 3 digits section code + subject code
    // (e.g. "043057DM  107" -> term "043", section code "057" = IS 2-A).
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

    // Supplement from API groups (pick the largest roster per section_code so the regular year_level wins)
    foreach ($groups as $g) {
        $sc = trim($g['section_code'] ?? '');
        $sn = trim($g['section_name'] ?? '');
        $yl = intval($g['year_level'] ?? 0);
        $cc = trim($g['course_code'] ?? '');
        $stCount = count($g['students'] ?? []);
        if ($sc !== '' && $yl > 0 && $sn !== '' && $cc !== '') {
            if (!isset($sectionDict[$sc]) || $stCount > ($sectionDict[$sc]['student_count'] ?? 0)) {
                $sectionDict[$sc] = [
                    'course_code'   => $cc,
                    'year_level'    => $yl,
                    'section_name'  => $sn,
                    'section_code'  => $sc,
                    'student_count' => $stCount,
                ];
            }
        }
    }

    // Supplement from database classes with established section metadata
    $dbSecQ = $conn->query("
        SELECT DISTINCT program_code, year_level, section,
               JSON_UNQUOTE(JSON_EXTRACT(schedule_json, '$.section_code')) as sc
        FROM classes
        WHERE schedule_json LIKE '%\"section_code\"%'
          AND year_level > 0 AND section != ''
    ");
    while ($dbSecRow = $dbSecQ->fetch_assoc()) {
        $sc = trim($dbSecRow['sc'] ?? '');
        if ($sc !== '' && !isset($sectionDict[$sc])) {
            $sectionDict[$sc] = [
                'course_code'   => trim($dbSecRow['program_code']),
                'year_level'    => intval($dbSecRow['year_level']),
                'section_name'  => trim($dbSecRow['section']),
                'section_code'  => $sc,
            ];
        }
    }

    // Aggregate & Unify TechnoPal Groups by (subject_code, subject_description, course_code, section_name)
    // Irregular students often cause TechnoPal to split groups. Aggregating brings all students into the correct unified class.
    $scheduleHosts = cenlearn_tp_build_schedule_hosts($groups);
    $aggregated = [];
    foreach ($groups as $group) {
        $raw_subj_code = trim($group['subject_code'] ?? '');
        $raw_subj_name = trim($group['subject_description'] ?? '');
        $course_code   = trim($group['course_code'] ?? '');
        $year_lvl      = intval($group['year_level'] ?? 0);
        $sec_name      = trim($group['section_name'] ?? '');
        $sec_code      = trim($group['section_code'] ?? '');
        $students      = $group['students'] ?? [];
        $sched_codes   = $group['schedule_codes'] ?? [];

        if (empty($raw_subj_name) && empty($raw_subj_code)) continue;
        if (empty($raw_subj_name)) $raw_subj_name = $raw_subj_code;
        if (empty($raw_subj_code)) $raw_subj_code = $raw_subj_name;

        // Clean extra spacing inside codes (e.g. "GEC    102" -> "GEC 102")
        $norm_subj_code = preg_replace('/\s+/', ' ', $raw_subj_code);
        $norm_subj_name = preg_replace('/\s+/', ' ', $raw_subj_name);

        // The schedule code names the teacher's real class: term + section code + subject.
        [$resolvedSecCode, $resolvedSecName, $resolvedYear, $resolvedCourse] = cenlearn_resolve_group_from_schedule_codes(
            $sched_codes,
            $sectionDict,
            $norm_subj_code,
            $course_code,
            $year_lvl,
            $sec_name,
            $sec_code
        );

        // Exact class: when the schedule code's host group is in this response, the students belong to the host class.
        $hostGroup = cenlearn_tp_host_for_group($sched_codes, $scheduleHosts, $sec_code);
        if ($hostGroup !== null) {
            $resolvedSecCode = $hostGroup['section_code'];
            $resolvedSecName = $hostGroup['section_name'] !== '' ? $hostGroup['section_name'] : $resolvedSecName;
            $resolvedYear    = $hostGroup['year_level'] > 0 ? $hostGroup['year_level'] : $resolvedYear;
            $resolvedCourse  = $hostGroup['course_code'] !== '' ? $hostGroup['course_code'] : $resolvedCourse;
        }

        // One class per subject code, resolved year level, course, section, and section code.
        $aggKey = strtoupper($norm_subj_code . '||' . $norm_subj_name . '||' . $resolvedYear . '||' . $resolvedCourse . '||' . $resolvedSecName . '||' . $resolvedSecCode);
        if (!isset($aggregated[$aggKey])) {
            $aggregated[$aggKey] = [
                'subject_code'        => $norm_subj_code,
                'subject_description' => $norm_subj_name,
                'course_code'         => $resolvedCourse,
                'section_name'        => $resolvedSecName,
                'section_code'        => $resolvedSecCode,
                'year_level_counts'   => [],
                'schedule_codes'      => [],
                'students'            => [],
            ];
        }

        if ($resolvedYear > 0) {
            $count = count($students) ?: 1;
            $aggregated[$aggKey]['year_level_counts'][$resolvedYear] = ($aggregated[$aggKey]['year_level_counts'][$resolvedYear] ?? 0) + $count;
        }

        $filteredSchedCodes = [];
        if ($resolvedSecCode !== '') {
            foreach ($sched_codes as $sc) {
                if (preg_match('/^\d{3}(\d{3})/', trim((string)$sc), $mSc) && $mSc[1] === $resolvedSecCode) {
                    $filteredSchedCodes[] = $sc;
                }
            }
        }
        foreach ((!empty($filteredSchedCodes) ? $filteredSchedCodes : $sched_codes) as $sc) {
            if (!in_array($sc, $aggregated[$aggKey]['schedule_codes'])) {
                $aggregated[$aggKey]['schedule_codes'][] = $sc;
            }
        }

        foreach ($students as $st) {
            $st_code = trim($st['user_code'] ?? '');
            if (!empty($st_code)) {
                $st['group_year_level'] = $resolvedYear;
                // The student's own registered section is the group they are listed under (not the host class).
                $st['home_year_level'] = $year_lvl;
                $st['home_section']    = $sec_name;
                $st['home_course']     = $course_code;
                $aggregated[$aggKey]['students'][$st_code] = $st;
            }
        }
    }

    // V2 Nested API Guard:
    // The V2 nested API returns complete non-deduplicated student rosters per schedule_code,
    // so V1 dedup reconstruction is unnecessary. However, if the API server leaks college-wide
    // schedules across teachers sharing the same subject_code, protect existing teacher ownership
    // so other teachers' schedules are never duplicated or stolen.
    if ($isV2Nested && !$asHistory) {
        $semEsc = $conn->real_escape_string($sem);
        $myOwnedScheds = [];
        $myOwnedBySubj = [];
        $myOwnedSecCodes = [];
        $otherOwnedScheds = [];

        $ownQ = $conn->query("
            SELECT UPPER(TRIM(teacher_code)) AS tc_up, UPPER(TRIM(subject)) AS subj_up, schedule_json
            FROM classes
            WHERE (is_archived = 0 OR is_archived IS NULL)
              AND (is_subject_only = 0 OR is_subject_only IS NULL)
              AND school_year = '$ay_esc'
              AND program_code != '' AND section != ''
              AND schedule_json LIKE '%technopal_schedule_codes%'
              AND (JSON_UNQUOTE(JSON_EXTRACT(schedule_json, '$.semester')) = '$semEsc' OR schedule_json NOT LIKE '%\"semester\"%')
        ");
        while ($ownQ && ($ownR = $ownQ->fetch_assoc())) {
            $sj = json_decode($ownR['schedule_json'] ?? '', true);
            if (!is_array($sj)) continue;
            $codes = $sj['technopal_schedule_codes'] ?? [];
            if (!is_array($codes)) continue;
            $isMine = (strcasecmp($ownR['tc_up'], $teacher_code) === 0);
            $secC = trim((string)($sj['section_code'] ?? ''));
            $subjNorm = strtoupper(preg_replace('/\s+/', ' ', (string)($ownR['subj_up'] ?? '')));
            foreach ($codes as $scRaw) {
                $scNorm = cenlearn_tp_norm_sched_code($scRaw);
                if ($scNorm === '') continue;
                if ($isMine) {
                    $myOwnedScheds[$scNorm] = true;
                    if ($subjNorm !== '') $myOwnedBySubj[$subjNorm][$scNorm] = true;
                    if ($secC !== '') $myOwnedSecCodes[$secC] = true;
                } else {
                    $otherOwnedScheds[$scNorm] = true;
                }
            }
        }

        // Analyze per-subject leak indicators on this teacher's V2 response
        $v2SubjStats = [];
        foreach ($aggregated as $aggKey => $agg) {
            $sKey = strtoupper(preg_replace('/\s+/', ' ', trim((string)($agg['subject_code'] ?? ''))));
            if (!isset($v2SubjStats[$sKey])) {
                $v2SubjStats[$sKey] = ['total' => 0, 'in_mine' => 0, 'in_other' => 0, 'outside_my_secs' => 0];
            }
            $v2SubjStats[$sKey]['total']++;
            $inMine = false; $inOther = false;
            foreach (($agg['schedule_codes'] ?? []) as $scRaw) {
                $scNorm = cenlearn_tp_norm_sched_code($scRaw);
                if (isset($myOwnedScheds[$scNorm])) $inMine = true;
                if (isset($otherOwnedScheds[$scNorm]) && !isset($myOwnedScheds[$scNorm])) $inOther = true;
            }
            if ($inMine) $v2SubjStats[$sKey]['in_mine']++;
            if ($inOther) $v2SubjStats[$sKey]['in_other']++;
            $aggSecC = trim((string)($agg['section_code'] ?? ''));
            if (!empty($myOwnedSecCodes) && $aggSecC !== '' && !isset($myOwnedSecCodes[$aggSecC])) {
                $v2SubjStats[$sKey]['outside_my_secs']++;
            }
        }

        $filteredAgg = [];
        foreach ($aggregated as $aggKey => $agg) {
            $sKey = strtoupper(preg_replace('/\s+/', ' ', trim((string)($agg['subject_code'] ?? ''))));
            $stInfo = $v2SubjStats[$sKey] ?? ['total' => 0, 'in_mine' => 0, 'in_other' => 0, 'outside_my_secs' => 0];
            $inMine = false; $inOther = false;
            foreach (($agg['schedule_codes'] ?? []) as $scRaw) {
                $scNorm = cenlearn_tp_norm_sched_code($scRaw);
                if (isset($myOwnedScheds[$scNorm])) $inMine = true;
                if (isset($otherOwnedScheds[$scNorm]) && !isset($myOwnedScheds[$scNorm])) $inOther = true;
            }

            // Always block stealing a schedule_code owned by another active teacher
            if ($inOther && !$inMine) {
                continue;
            }

            // If this teacher already owns verified Sem schedules in DB and this subject group shows a
            // college-wide leak (overlaps another teacher, expands >=3 schedules beyond owned, or spans
            // unowned sections on a subject the teacher does not teach), keep only owned schedules.
            if (!empty($myOwnedScheds)) {
                $ownedForSubj = count($myOwnedBySubj[$sKey] ?? []);
                $subjIsLeaking = ($stInfo['in_other'] > 0)
                    || ($ownedForSubj > 0 && $stInfo['total'] >= $ownedForSubj + 3)
                    || ($ownedForSubj === 0 && $stInfo['outside_my_secs'] > 0);
                if ($subjIsLeaking && !$inMine) {
                    continue;
                }
            }

            $filteredAgg[$aggKey] = $agg;
        }
        if (!empty($filteredAgg)) {
            $aggregated = $filteredAgg;
        }
    }

    // Legacy V1 only: TechnoPal's old flat teacher_schedule_students API deduplicated each student_code
    // across all groups of a teacher. V2 nested responses are already complete and non-deduplicated.
    if (!$isV2Nested) {
    $blockRoster = [];
    $primaryBlockAgg = [];
    $blockAggRegulars = [];
    foreach ($aggregated as $aggKey => $agg) {
        $secCode = trim((string)($agg['section_code'] ?? ''));
        $course  = trim((string)($agg['course_code'] ?? ''));
        $secName = trim((string)($agg['section_name'] ?? ''));
        $ylCounts = $agg['year_level_counts'] ?? [];
        if (!empty($ylCounts)) {
            arsort($ylCounts);
            $aggYear = (int)key($ylCounts);
        } else {
            $aggYear = 0;
        }
        if ($secCode === '' || $course === '' || $secName === '' || $aggYear <= 0) continue;
        $bKey = strtoupper($secCode . '||' . $course . '||' . $aggYear . '||' . $secName);
        $regStudents = [];
        foreach ($agg['students'] as $stCode => $st) {
            if (strcasecmp(trim((string)($st['home_course'] ?? '')), $course) === 0
                && strcasecmp(trim((string)($st['home_section'] ?? '')), $secName) === 0
                && (int)($st['home_year_level'] ?? 0) === $aggYear) {
                $regStudents[$stCode] = $st;
            }
        }
        $blockAggRegulars[$bKey][$aggKey] = $regStudents;
    }
    foreach ($blockAggRegulars as $bKey => $byAgg) {
        $bestAggKey = '';
        $bestReg = [];
        foreach ($byAgg as $aggKey => $regStudents) {
            if (count($regStudents) > count($bestReg)) {
                $bestReg = $regStudents;
                $bestAggKey = $aggKey;
            }
        }
        if ($bestAggKey !== '' && count($bestReg) >= 5) {
            $primaryBlockAgg[$bKey] = $bestAggKey;
            $blockRoster[$bKey] = $bestReg;
        }
    }
    foreach ($aggregated as $aggKey => &$aggRef) {
        $secCode = trim((string)($aggRef['section_code'] ?? ''));
        $course  = trim((string)($aggRef['course_code'] ?? ''));
        $secName = trim((string)($aggRef['section_name'] ?? ''));
        $ylCounts = $aggRef['year_level_counts'] ?? [];
        if (!empty($ylCounts)) {
            arsort($ylCounts);
            $aggYear = (int)key($ylCounts);
        } else {
            $aggYear = 0;
        }
        if ($secCode === '' || $course === '' || $secName === '' || $aggYear <= 0) continue;
        $bKey = strtoupper($secCode . '||' . $course . '||' . $aggYear . '||' . $secName);
        if (!empty($blockRoster[$bKey])
            && isset($primaryBlockAgg[$bKey])
            && $aggKey !== $primaryBlockAgg[$bKey]
            && count($blockAggRegulars[$bKey][$aggKey] ?? []) < count($blockRoster[$bKey])) {
            foreach ($blockRoster[$bKey] as $stCode => $st) {
                if (!isset($aggRef['students'][$stCode])) {
                    $aggRef['students'][$stCode] = $st;
                }
            }
        }
    }
    unset($aggRef);

    // TechnoPal's teacher_schedule_students API deduplicates each student_code across all groups of a teacher.
    // When a teacher handles two subjects (S1, S2) for multiple sections of the same (course, year_level),
    // one section may emit both S1 & S2 (split students), while a sibling section emits 100% of its students
    // under S1 leaving 0 rows for S2 (causing S2 to be omitted by the API).
    // Recover only proven sibling offerings where S1 & S2 co-occur on >=1 regular section of the same
    // (course, year_level) for this teacher and no other teacher owns S2 for that sibling section.
    $cyData = [];
    foreach ($aggregated as $aggKey => $agg) {
        $secCode = trim((string)($agg['section_code'] ?? ''));
        $course  = trim((string)($agg['course_code'] ?? ''));
        $secName = trim((string)($agg['section_name'] ?? ''));
        $ylCounts = $agg['year_level_counts'] ?? [];
        if (!empty($ylCounts)) {
            arsort($ylCounts);
            $aggYear = (int)key($ylCounts);
        } else {
            $aggYear = 0;
        }
        if ($secCode === '' || $course === '' || $secName === '' || $aggYear <= 0) continue;
        $bKey = strtoupper($secCode . '||' . $course . '||' . $aggYear . '||' . $secName);
        if (empty($blockRoster[$bKey]) || count($blockRoster[$bKey]) < 5) continue;

        $cyKey = strtoupper($course . '||' . $aggYear);
        $subjKey = strtoupper(trim((string)($agg['subject_code'] ?? '')));
        if ($subjKey === '') continue;

        $termPrefix = '';
        $subjTail = $agg['subject_code'];
        foreach (($agg['schedule_codes'] ?? []) as $scRaw) {
            if (preg_match('/^(\d{3})\d{3}(.+)$/', trim((string)$scRaw), $mSc)) {
                $termPrefix = $mSc[1];
                $subjTail = $mSc[2];
                break;
            }
        }

        if (!isset($cyData[$cyKey]['blocks'][$bKey])) {
            $cyData[$cyKey]['blocks'][$bKey] = [
                'section_code' => $secCode,
                'course_code'  => $course,
                'year_level'   => $aggYear,
                'section_name' => $secName,
                'term_prefix'  => $termPrefix,
            ];
        } elseif ($termPrefix !== '' && empty($cyData[$cyKey]['blocks'][$bKey]['term_prefix'])) {
            $cyData[$cyKey]['blocks'][$bKey]['term_prefix'] = $termPrefix;
        }

        if (!isset($cyData[$cyKey]['subjects'][$subjKey])) {
            $cyData[$cyKey]['subjects'][$subjKey] = [
                'subject_code'        => $agg['subject_code'],
                'subject_description' => $agg['subject_description'],
                'subj_tail'           => $subjTail,
                'term_prefix'         => $termPrefix,
                'blocks'              => [],
            ];
        }
        $cyData[$cyKey]['subjects'][$subjKey]['blocks'][$bKey] = true;
    }

    foreach ($cyData as $cyKey => $cyInfo) {
        $subjects = $cyInfo['subjects'] ?? [];
        $blocks   = $cyInfo['blocks'] ?? [];
        if (count($subjects) < 2 || count($blocks) < 2) continue;

        $subjKeys = array_keys($subjects);
        foreach ($subjKeys as $sKeyTarget) {
            $targetMeta = $subjects[$sKeyTarget];
            $targetBlocks = $targetMeta['blocks'];

            // Collect sibling blocks from subjects that co-occur with $sKeyTarget on >=1 section
            $candidateBlocks = [];
            foreach ($subjKeys as $sKeyPartner) {
                if ($sKeyPartner === $sKeyTarget) continue;
                $partnerBlocks = $subjects[$sKeyPartner]['blocks'];
                if (empty(array_intersect_key($targetBlocks, $partnerBlocks))) continue;
                foreach ($partnerBlocks as $pbKey => $_) {
                    if (!isset($targetBlocks[$pbKey])) {
                        $candidateBlocks[$pbKey] = true;
                    }
                }
            }

            foreach (array_keys($candidateBlocks) as $missBKey) {
                if (empty($blocks[$missBKey]) || empty($blockRoster[$missBKey])) continue;
                $bMeta = $blocks[$missBKey];

                // Guard: skip if another teacher already owns this exact offering in the same AY & semester
                $sEsc  = $conn->real_escape_string($targetMeta['subject_code']);
                $cEsc  = $conn->real_escape_string($bMeta['course_code']);
                $snEsc = $conn->real_escape_string($bMeta['section_name']);
                $semEsc = $conn->real_escape_string($sem);
                $ylInt = (int)$bMeta['year_level'];
                $otherQ = $conn->query("
                    SELECT id FROM classes
                    WHERE UPPER(teacher_code) != UPPER('$tc_esc')
                      AND (is_subject_only = 0 OR is_subject_only IS NULL)
                      AND (is_archived = 0 OR is_archived IS NULL)
                      AND UPPER(TRIM(subject)) = UPPER(TRIM('$sEsc'))
                      AND UPPER(TRIM(program_code)) = UPPER(TRIM('$cEsc'))
                      AND year_level = $ylInt
                      AND UPPER(TRIM(section)) = UPPER(TRIM('$snEsc'))
                      AND school_year = '$ay_esc'
                      AND (JSON_UNQUOTE(JSON_EXTRACT(schedule_json, '$.semester')) = '$semEsc' OR schedule_json IS NULL)
                    LIMIT 1
                ");
                if ($otherQ && $otherQ->num_rows > 0) continue;

                $synAggKey = strtoupper(
                    $targetMeta['subject_code'] . '||' . $targetMeta['subject_description'] . '||' .
                    $ylInt . '||' . $bMeta['course_code'] . '||' . $bMeta['section_name'] . '||' . $bMeta['section_code']
                );
                if (isset($aggregated[$synAggKey])) continue;

                $tpPref = $bMeta['term_prefix'] ?: $targetMeta['term_prefix'];
                $synSchedCodes = ($tpPref !== '' && $bMeta['section_code'] !== '')
                    ? [$tpPref . $bMeta['section_code'] . $targetMeta['subj_tail']]
                    : [];

                $aggregated[$synAggKey] = [
                    'subject_code'        => $targetMeta['subject_code'],
                    'subject_description' => $targetMeta['subject_description'],
                    'course_code'         => $bMeta['course_code'],
                    'section_name'        => $bMeta['section_name'],
                    'section_code'        => $bMeta['section_code'],
                    'year_level_counts'   => [$ylInt => count($blockRoster[$missBKey])],
                    'schedule_codes'      => $synSchedCodes,
                    'students'            => $blockRoster[$missBKey],
                    'dedup_reconstructed' => true,
                ];
            }
        }
    }
    } // end legacy V1 dedup recovery

    foreach ($aggregated as $aggKey => $agg) {
        $subj_code   = $agg['subject_code'];
        $subj_name   = $agg['subject_description'];
        $course_code = $agg['course_code'];
        $sec_name    = $agg['section_name'];
        $sec_code    = trim($agg['section_code'] ?? '');
        $students    = array_values($agg['students']);
        $sched_codes = $agg['schedule_codes'];

        // Determine majority/primary year level
        $primary_year_lvl = 0;
        if (!empty($agg['year_level_counts'])) {
            arsort($agg['year_level_counts']);
            $primary_year_lvl = (int)key($agg['year_level_counts']);
        }
        if ($primary_year_lvl <= 0) {
            $primary_year_lvl = 1;
        }

        $subj_code_esc = $conn->real_escape_string($subj_code);
        $subj_name_esc = $conn->real_escape_string($subj_name);
        $course_esc    = $conn->real_escape_string($course_code);
        $sec_esc       = $conn->real_escape_string($sec_name);

        // 1. Maintain Master Subject Catalog (is_subject_only = 1)
        $catCheck = $conn->query("
            SELECT id FROM classes 
            WHERE teacher_code = '$tc_esc' 
              AND is_subject_only = 1 
              AND (UPPER(TRIM(class_name)) = UPPER(TRIM('$subj_name_esc')) OR UPPER(TRIM(subject)) = UPPER(TRIM('$subj_code_esc')))
            LIMIT 1
        ");
        $catCode = strtoupper(preg_replace('/[^A-Z0-9]/i', '', $subj_code));
        if ($catCode === '') $catCode = 'SUBJ';
        $catCode = substr($catCode, 0, 16);
        $catCodeEsc = $conn->real_escape_string($catCode);
        if (!$catCheck || $catCheck->num_rows === 0) {
            $conn->query("INSERT IGNORE INTO classes 
                (class_code, class_name, subject, program_code, teacher_code, is_subject_only, is_archived, created_at)
                VALUES 
                ('$catCodeEsc', '$subj_name_esc', '$subj_code_esc', '$course_esc', '$tc_esc', 1, 0, NOW())");
        } else {
            $catRow = $catCheck->fetch_assoc();
            $catId = (int)$catRow['id'];
        }

        // 2. Match this TechnoPal offering. Do not reuse a class that belongs to a different section_code.
        $historyMatch = $asHistory
            ? "AND school_year = '$ay_esc'"
            : "AND (is_archived = 0 OR is_archived IS NULL) AND (school_year = '$ay_esc' OR school_year IS NULL OR school_year = '')";
        $classQuery = $conn->query("
            SELECT id, class_code, year_level, schedule_json FROM classes 
            WHERE teacher_code = '$tc_esc'
              AND (is_subject_only = 0 OR is_subject_only IS NULL)
              AND (
                  UPPER(TRIM(class_name)) = UPPER(TRIM('$subj_name_esc'))
                  OR UPPER(TRIM(subject)) = UPPER(TRIM('$subj_code_esc'))
              )
              AND UPPER(TRIM(program_code)) = UPPER(TRIM('$course_esc'))
              AND UPPER(TRIM(section)) = UPPER(TRIM('$sec_esc'))
              $historyMatch
        ");

        $class_id = 0;
        $bestScore = -1;
        $groupStudentCodes = [];
        foreach ($students as $stPick) {
            $codePick = trim($stPick['user_code'] ?? '');
            if ($codePick !== '') $groupStudentCodes[$codePick] = true;
        }
        if ($classQuery) {
            while ($candidate = $classQuery->fetch_assoc()) {
                $candId = (int)$candidate['id'];
                if (!empty($claimedClassIds[$candId])) continue;
                $stored = json_decode($candidate['schedule_json'] ?? '', true);
                if (!is_array($stored)) $stored = [];
                $storedSection = trim((string)($stored['section_code'] ?? ''));
                $storedCodes = $stored['technopal_schedule_codes'] ?? [];
                if (!is_array($storedCodes)) $storedCodes = [];

                // Priority 1: Match on schedule codes directly (highest confidence, preserves class even if year level was mislabeled)
                if (!empty($storedCodes) && !empty($sched_codes) && array_intersect($storedCodes, $sched_codes)) {
                    if ($sec_code !== '' && $storedSection !== '' && strcasecmp($storedSection, $sec_code) !== 0) {
                        continue;
                    }
                    $score = 20000;
                } elseif ($storedSection !== '' && $sec_code !== '' && strcasecmp($storedSection, $sec_code) === 0) {
                    if ((int)$candidate['year_level'] !== (int)$primary_year_lvl) continue;
                    $score = 10000;
                } else {
                    if ($storedSection !== '' && $sec_code !== '' && strcasecmp($storedSection, $sec_code) !== 0) continue;
                    if ((int)$candidate['year_level'] !== (int)$primary_year_lvl) continue;
                    if (!empty($storedCodes) && !empty($sched_codes) && !array_intersect($storedCodes, $sched_codes)) continue;
                    $overlap = 0;
                    if (!empty($groupStudentCodes)) {
                        $memQ = $conn->query("SELECT user_code FROM class_members WHERE class_id = $candId");
                        while ($memQ && ($mem = $memQ->fetch_assoc())) {
                            if (isset($groupStudentCodes[$mem['user_code']])) $overlap++;
                        }
                    }
                    $score = 100 + $overlap;
                }
                if ($score > $bestScore) {
                    $bestScore = $score;
                    $class_id = $candId;
                }
            }
        }
        if ($class_id) $claimedClassIds[$class_id] = true;

        $schedPayload = [
            'technopal_schedule_codes' => $sched_codes,
            'section_code'             => $sec_code,
            'subject_code'             => $subj_code,
            'year_level'               => $primary_year_lvl,
            'course_code'              => $course_code,
            'section_name'             => $sec_name,
            'synced_at'                => date('Y-m-d H:i:s'),
            'academic_year'            => $ay,
            'semester'                 => $sem,
        ];
        if (!empty($agg['dedup_reconstructed'])) {
            $schedPayload['dedup_reconstructed'] = true;
        }
        $schedJson = $conn->real_escape_string(json_encode($schedPayload));

        $trackCode = strtoupper(preg_replace('/[^A-Z0-9]/i', '', $subj_code));
        if ($trackCode === '') $trackCode = 'SUBJ';
        $trackCode .= '-' . strtoupper(preg_replace('/[^A-Z0-9]/i', '', $course_code));
        $trackCode .= '-' . (int)$primary_year_lvl . strtoupper(preg_replace('/[^A-Z0-9]/i', '', $sec_name));
        if ($sec_code !== '') $trackCode .= '-' . preg_replace('/[^A-Z0-9]/i', '', $sec_code);
        $trackCode = substr($trackCode, 0, 50);
        $trackEsc = $conn->real_escape_string($trackCode);

        if ($class_id) {
            $updatedClassesCount++;
            $codeTaken = $conn->query("SELECT id FROM classes WHERE class_code = '$trackEsc' AND id != $class_id LIMIT 1");
            $codeSql = (!$codeTaken || $codeTaken->num_rows === 0) ? ", class_code = '$trackEsc'" : '';
            $archiveSql = $asHistory
                ? ", is_archived = 1, archived_at = IF(archived_at IS NULL, NOW(), archived_at)"
                : "";
            $conn->query("
                UPDATE classes SET 
                    subject       = '$subj_code_esc',
                    class_name    = '$subj_name_esc',
                    year_level    = $primary_year_lvl,
                    program_code  = '$course_esc',
                    section       = '$sec_esc',
                    school_year   = '$ay_esc',
                    schedule_json = '$schedJson'
                    $codeSql
                    $archiveSql
                WHERE id = $class_id
            ");
        } else {
            $newCode = $trackCode;
            while (true) {
                $codeEsc = $conn->real_escape_string($newCode);
                $checkUnique = $conn->query("SELECT id FROM classes WHERE class_code = '$codeEsc' LIMIT 1");
                if (!$checkUnique || $checkUnique->num_rows === 0) break;
                $newCode = substr($trackCode, 0, 40) . strtoupper(substr(md5(uniqid(mt_rand(), true)), 0, 4));
            }

            $codeEsc = $conn->real_escape_string($newCode);
            $archivedFlag = $asHistory ? 1 : 0;
            $archivedAtSql = $asHistory ? 'NOW()' : 'NULL';
            $insClass = $conn->query("
                INSERT INTO classes 
                (class_code, class_name, subject, section, year_level, program_code, teacher_code, schedule_json, school_year, is_subject_only, is_archived, archived_at, created_at)
                VALUES 
                ('$codeEsc', '$subj_name_esc', '$subj_code_esc', '$sec_esc', $primary_year_lvl, '$course_esc', '$tc_esc', '$schedJson', '$ay_esc', 0, $archivedFlag, $archivedAtSql, NOW())
            ");

            if ($insClass) {
                $class_id = (int)$conn->insert_id;
                $claimedClassIds[$class_id] = true;
                $createdClassesCount++;
            }
        }

        if (!$class_id) continue;

        // 3. Process, Update & Enroll All Students from all aggregated groups
        $groupEnrolled = 0;
        foreach ($students as $st) {
            $st_code = trim($st['user_code'] ?? '');
            if (empty($st_code) || strcasecmp($st_code, $teacher_code) === 0) continue;

            $st_fn = trim($st['first_name'] ?? '');
            $st_mn = trim($st['middle_name'] ?? '');
            $st_ln = trim($st['last_name'] ?? '');
            $st_yl = intval($st['home_year_level'] ?? 0);
            if ($st_yl <= 0) $st_yl = intval($st['group_year_level'] ?? $primary_year_lvl);
            if ($st_yl <= 0) $st_yl = $primary_year_lvl;
            $st_home_sec    = trim((string)($st['home_section'] ?? ''));
            $st_home_course = trim((string)($st['home_course'] ?? ''));
            if ($st_home_sec === '')    $st_home_sec = $sec_name;
            if ($st_home_course === '') $st_home_course = $course_code;

            $st_dept = function_exists('get_department_for_program') ? get_department_for_program($st_home_course) : '';

            $st_code_esc = $conn->real_escape_string($st_code);
            $st_fn_esc   = $conn->real_escape_string($st_fn);
            $st_mn_esc   = $conn->real_escape_string($st_mn);
            $st_ln_esc   = $conn->real_escape_string($st_ln);
            $st_dept_esc = $conn->real_escape_string($st_dept);
            $st_sec_esc    = $conn->real_escape_string($st_home_sec);
            $st_course_esc = $conn->real_escape_string($st_home_course);

            // Ensure student account exists and is synchronized with accurate detailed data
            $checkUser = $conn->query("SELECT id, user_code FROM users WHERE user_code = '$st_code_esc' LIMIT 1");
            if (!$checkUser || $checkUser->num_rows === 0) {
                $defaultPw = $conn->real_escape_string(password_hash($st_code, PASSWORD_DEFAULT));
                $conn->query("
                    INSERT INTO users 
                    (user_code, password_hash, first_name, middle_name, last_name, year_level, section, program_code, department, user_group, is_active, last_login, api_cached_at)
                    VALUES 
                    ('$st_code_esc', '$defaultPw', '$st_fn_esc', '$st_mn_esc', '$st_ln_esc', $st_yl, '$st_sec_esc', '$st_course_esc', '$st_dept_esc', 'STUDENT', 1, NULL, NOW())
                ");
            } elseif ($asHistory) {
                // Past-year import must not move a current student back to an old year or section.
                $conn->query("
                    UPDATE users SET
                        first_name   = IF((first_name IS NULL OR first_name = '') AND '$st_fn_esc' != '', '$st_fn_esc', first_name),
                        middle_name  = IF((middle_name IS NULL OR middle_name = '') AND '$st_mn_esc' != '', '$st_mn_esc', middle_name),
                        last_name    = IF((last_name IS NULL OR last_name = '') AND '$st_ln_esc' != '', '$st_ln_esc', last_name),
                        api_cached_at= NOW()
                    WHERE user_code = '$st_code_esc'
                ");
            } else {
                // Update detailed fields from TechnoPal (names, section, year level, program, department)
                $conn->query("
                    UPDATE users SET
                        first_name   = IF('$st_fn_esc' != '', '$st_fn_esc', first_name),
                        middle_name  = IF('$st_mn_esc' != '', '$st_mn_esc', middle_name),
                        last_name    = IF('$st_ln_esc' != '', '$st_ln_esc', last_name),
                        year_level   = IF($st_yl > 0, $st_yl, year_level),
                        section      = IF('$st_sec_esc' != '', '$st_sec_esc', section),
                        program_code = IF('$st_course_esc' != '', '$st_course_esc', program_code),
                        department   = IF('$st_dept_esc' != '', '$st_dept_esc', department),
                        api_cached_at= NOW()
                    WHERE user_code = '$st_code_esc'
                ");
            }

            // Enroll in class_members (students only)
            $insMember = $conn->query("INSERT IGNORE INTO class_members (class_id, user_code) VALUES ($class_id, '$st_code_esc')");
            if ($insMember && $conn->affected_rows > 0) {
                $groupEnrolled++;
                $totalEnrolledCount++;
            }
        }

        $keepCodes = [];
        foreach ($students as $stKeep) {
            $keepCode = trim($stKeep['user_code'] ?? '');
            if ($keepCode !== '' && strcasecmp($keepCode, $teacher_code) !== 0) {
                $keepCodes[] = "'" . $conn->real_escape_string($keepCode) . "'";
            }
        }
        $keepSql = !empty($keepCodes) ? (' AND cm.user_code NOT IN (' . implode(',', array_unique($keepCodes)) . ')') : '';
        $conn->query("
            DELETE cm FROM class_members cm
            JOIN users u ON u.user_code = cm.user_code
            WHERE cm.class_id = $class_id AND u.user_group = 'STUDENT' $keepSql
        ");
        $removedStudents = (int)$conn->affected_rows;

        // Ensure teacher or non-student accounts are never in class_members
        $conn->query("
            DELETE cm FROM class_members cm
            JOIN users u ON u.user_code = cm.user_code
            WHERE cm.class_id = $class_id AND u.user_group != 'STUDENT'
        ");

        $syncedDetails[] = [
            'subject'   => "$subj_code - $subj_name",
            'section'   => "$course_code $primary_year_lvl-$sec_name",
            'students'  => count($students),
            'enrolled'  => $groupEnrolled,
        ];
    }

    $staleArchived = 0;
    if (!empty($claimedClassIds)) {
        $keepIds = implode(',', array_map('intval', array_keys($claimedClassIds)));
        $staleIds = [];
        $staleQ = $conn->query("
            SELECT id FROM classes
            WHERE teacher_code = '$tc_esc'
              AND (is_subject_only = 0 OR is_subject_only IS NULL)
              AND (is_archived = 0 OR is_archived IS NULL)
              AND school_year = '$ay_esc'
              AND schedule_json LIKE '%technopal_schedule_codes%'
              AND id NOT IN ($keepIds)
        ");
        if ($staleQ) {
            while ($staleRow = $staleQ->fetch_assoc()) $staleIds[] = (int)$staleRow['id'];
        }
        if (!empty($staleIds)) {
            $staleList = implode(',', $staleIds);
            $conn->query("
                UPDATE classes
                SET is_archived = 1, archived_at = NOW()
                WHERE id IN ($staleList)
            ");
            $conn->query("
                DELETE cm FROM class_members cm
                JOIN users u ON u.user_code = cm.user_code
                WHERE cm.class_id IN ($staleList) AND u.user_group = 'STUDENT'
            ");
            $staleArchived = count($staleIds);
            $archivedOldCount += $staleArchived;
        }
    }
    // #endregion

    return [
        'success'              => true,
        'created_classes'      => $createdClassesCount,
        'updated_classes'      => $updatedClassesCount,
        'archived_old_classes' => $archivedOldCount,
        'total_enrolled'       => $totalEnrolledCount,
        'details'              => $syncedDetails,
    ];
}

/**
 * Pull the previous two academic years into History for this teacher.
 * Current-year classes are left active. Existing student year and section are not changed.
 */
function cenlearn_import_past_subject_history($conn, $teacher_code) {
    $teacher_code = trim((string)$teacher_code);
    if ($teacher_code === '') {
        return ['success' => false, 'created_classes' => 0, 'total_enrolled' => 0, 'errors' => ['Missing teacher']];
    }
    $curYear = (int)date('Y');
    $curMonth = (int)date('n');
    $baseStart = ($curMonth >= 7) ? $curYear : ($curYear - 1);
    $created = 0;
    $enrolled = 0;
    $errors = [];
    for ($back = 1; $back <= 2; $back++) {
        $start = $baseStart - $back;
        $ay = $start . '-' . ($start + 1);
        foreach (['1', '2'] as $sem) {
            $res = cenlearn_sync_single_teacher($conn, $teacher_code, $ay, $sem, 0, true);
            if (empty($res['success'])) {
                $errors[] = $ay . ' semester ' . $sem . ': ' . ($res['msg'] ?? 'failed');
                continue;
            }
            $created += (int)($res['created_classes'] ?? 0);
            $enrolled += (int)($res['total_enrolled'] ?? 0);
        }
    }
    return [
        'success' => empty($errors),
        'created_classes' => $created,
        'total_enrolled' => $enrolled,
        'errors' => $errors,
    ];
}

// ── Execute Sync ─────────────────────────────────────────────────────────────
if (defined('CENLEARN_SYNC_LIB_ONLY')) return;

$syncAll = (isset($_POST['sync_all']) && (int)$_POST['sync_all'] === 1) || ($role === 'SUPERADMIN' && $syncDept && empty($user['department']) && empty($_POST['dept']));

if ($syncAll) {
    $tq = $conn->query("
        SELECT DISTINCT u.user_code 
        FROM users u 
        WHERE u.user_group IN ('TEACHER', 'ADMIN') AND u.user_code != ''
    ");

    $teachersToSync = [];
    if ($tq) {
        while ($tRow = $tq->fetch_assoc()) {
            $teachersToSync[] = $tRow['user_code'];
        }
    }
    if (!empty($user['user_code']) && !in_array($user['user_code'], $teachersToSync) && in_array($role, ['TEACHER', 'ADMIN'])) {
        $teachersToSync[] = $user['user_code'];
    }

    $totalCreated = 0;
    $totalUpdated = 0;
    $totalArchived = 0;
    $totalEnrolled = 0;
    $allDetails = [];

    foreach ($teachersToSync as $tc) {
        if ($sem === '2' && $archiveOld && function_exists('cenlearn_tp_archive_first_semester')) {
            $totalArchived += (int)cenlearn_tp_archive_first_semester($conn, $tc, $ay);
        }
        $res = cenlearn_sync_single_teacher($conn, $tc, $ay, $sem, $archiveOld);
        if (!empty($res['success'])) {
            $totalCreated += (int)($res['created_classes'] ?? 0);
            $totalUpdated += (int)($res['updated_classes'] ?? 0);
            $totalArchived += (int)($res['archived_old_classes'] ?? 0);
            $totalEnrolled += (int)($res['total_enrolled'] ?? 0);
            if (!empty($res['details'])) {
                $allDetails = array_merge($allDetails, $res['details']);
            }
        }
    }

    $archMsg = $totalArchived > 0 ? ", $totalArchived past subjects archived" : "";
    echo json_encode([
        'success'              => true,
        'msg'                  => "Institution-wide synchronization completed for " . count($teachersToSync) . " faculty! ($totalCreated new classes created$archMsg, $totalUpdated updated, $totalEnrolled student enrollments verified).",
        'created_classes'      => $totalCreated,
        'updated_classes'      => $totalUpdated,
        'archived_old_classes' => $totalArchived,
        'total_enrolled'       => $totalEnrolled,
        'faculty_count'        => count($teachersToSync),
        'details'              => $allDetails,
    ]);
    exit;
} elseif ($syncDept) {
    // Sync all teachers belonging to the department
    $myDept = !empty($_POST['dept']) ? strtoupper(trim($_POST['dept'])) : strtoupper(trim($user['department'] ?? ''));
    if (empty($myDept)) {
        echo json_encode(['success' => false, 'msg' => 'No department assigned or specified for synchronization.']);
        exit;
    }
    $myDeptEsc = $conn->real_escape_string($myDept);
    $deptProgs = function_exists('get_programs_for_department') ? get_programs_for_department($myDept) : [$myDept];
    $deptIn = "'" . implode("','", array_map(function($p) use ($conn) { return $conn->real_escape_string($p); }, $deptProgs)) . "'";

    $tq = $conn->query("
        SELECT DISTINCT u.user_code, u.first_name, u.last_name 
        FROM users u 
        WHERE u.user_group IN ('TEACHER', 'ADMIN') 
          AND (u.department = '$myDeptEsc' OR EXISTS (
              SELECT 1 FROM classes c WHERE c.teacher_code = u.user_code AND c.program_code IN ($deptIn)
          ))
    ");

    $teachersToSync = [];
    if ($tq) {
        while ($tRow = $tq->fetch_assoc()) {
            $teachersToSync[] = $tRow['user_code'];
        }
    }
    if (!in_array($user['user_code'], $teachersToSync) && in_array($role, ['TEACHER', 'ADMIN'])) {
        $teachersToSync[] = $user['user_code'];
    }

    $totalCreated = 0;
    $totalUpdated = 0;
    $totalArchived = 0;
    $totalEnrolled = 0;
    $allDetails = [];

    foreach ($teachersToSync as $tc) {
        if ($sem === '2' && $archiveOld && function_exists('cenlearn_tp_archive_first_semester')) {
            $totalArchived += (int)cenlearn_tp_archive_first_semester($conn, $tc, $ay);
        }
        $res = cenlearn_sync_single_teacher($conn, $tc, $ay, $sem, $archiveOld);
        if (!empty($res['success'])) {
            $totalCreated += (int)($res['created_classes'] ?? 0);
            $totalUpdated += (int)($res['updated_classes'] ?? 0);
            $totalArchived += (int)($res['archived_old_classes'] ?? 0);
            $totalEnrolled += (int)($res['total_enrolled'] ?? 0);
            if (!empty($res['details'])) {
                $allDetails = array_merge($allDetails, $res['details']);
            }
        }
    }

    $archMsg = $totalArchived > 0 ? ", $totalArchived past subjects archived" : "";
    echo json_encode([
        'success'              => true,
        'msg'                  => "Department synchronization completed for " . count($teachersToSync) . " faculty! ($totalCreated new classes created$archMsg, $totalUpdated updated, $totalEnrolled student enrollments verified).",
        'created_classes'      => $totalCreated,
        'updated_classes'      => $totalUpdated,
        'archived_old_classes' => $totalArchived,
        'total_enrolled'       => $totalEnrolled,
        'faculty_count'        => count($teachersToSync),
        'details'              => $allDetails,
    ]);
    exit;
} else {
    // Single teacher sync
    $targetTeacher = trim($_POST['teacher_code'] ?? $user['user_code']);
    if (empty($targetTeacher)) {
        $targetTeacher = $user['user_code'];
    }
    $archivedSem1 = ($sem === '2' && $archiveOld && function_exists('cenlearn_tp_archive_first_semester'))
        ? (int)cenlearn_tp_archive_first_semester($conn, $targetTeacher, $ay)
        : 0;
    $res = cenlearn_sync_single_teacher($conn, $targetTeacher, $ay, $sem, $archiveOld);
    if (isset($res['archived_old_classes'])) {
        $res['archived_old_classes'] = (int)$res['archived_old_classes'] + $archivedSem1;
    }

    if (empty($res['success'])) {
        echo json_encode($res);
        exit;
    }

    $createdClassesCount = $res['created_classes'] ?? 0;
    $updatedClassesCount = $res['updated_classes'] ?? 0;
    $archivedOldCount    = $res['archived_old_classes'] ?? 0;
    $totalEnrolledCount  = $res['total_enrolled'] ?? 0;
    $archiveMsg = $archivedOldCount > 0 ? ", $archivedOldCount past subjects moved to history" : "";

    echo json_encode([
        'success'              => true,
        'msg'                  => "Successfully synced with TechnoPal! ($createdClassesCount new classes created$archiveMsg, $updatedClassesCount updated, $totalEnrolledCount student enrollments verified).",
        'created_classes'      => $createdClassesCount,
        'updated_classes'      => $updatedClassesCount,
        'archived_old_classes' => $archivedOldCount,
        'total_enrolled'       => $totalEnrolledCount,
        'details'              => $res['details'] ?? [],
    ]);
    exit;
}
