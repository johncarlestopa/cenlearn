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

// Academic Year and Semester
$ay = trim($_POST['ay'] ?? '');
if (empty($ay)) {
    $currentYear = (int)date('Y');
    $currentMonth = (int)date('n');
    if ($currentMonth >= 8) {
        $ay = $currentYear . '-' . ($currentYear + 1);
    } else {
        $ay = ($currentYear - 1) . '-' . $currentYear;
    }
}
$sem = trim($_POST['sem'] ?? '1');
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
        $dictCourse = strtoupper(trim((string)($dict['course_code'] ?? '')));
        if ($groupCourse !== '' && $dictCourse !== '' && $groupCourse !== $dictCourse) {
            continue;
        }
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

    $groups = $data['groups'] ?? [];
    if (empty($groups)) {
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

    // Supplement from API groups with primary student rosters
    foreach ($groups as $g) {
        $sc = trim($g['section_code'] ?? '');
        $sn = trim($g['section_name'] ?? '');
        $yl = intval($g['year_level'] ?? 0);
        $cc = trim($g['course_code'] ?? '');
        $stCount = count($g['students'] ?? []);
        if ($sc !== '' && $yl > 0 && $stCount > 5) {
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

        foreach ($sched_codes as $sc) {
            if (!in_array($sc, $aggregated[$aggKey]['schedule_codes'])) {
                $aggregated[$aggKey]['schedule_codes'][] = $sc;
            }
        }

        foreach ($students as $st) {
            $st_code = trim($st['user_code'] ?? '');
            if (!empty($st_code)) {
                $st['group_year_level'] = $resolvedYear;
                $aggregated[$aggKey]['students'][$st_code] = $st;
            }
        }
    }

    // TechnoPal often lists the full roster on one subject in a block but only a few on siblings (same 6-digit prefix).
    $blockRoster = [];
    foreach ($aggregated as $agg) {
        $prefixes = [];
        foreach ($agg['schedule_codes'] as $scRaw) {
            if (preg_match('/^(\d{6})/', trim((string)$scRaw), $m)) {
                $prefixes[$m[1]] = true;
            }
        }
        foreach (array_keys($prefixes) as $pfx) {
            $blockKey = $pfx . '||' . strtoupper($agg['course_code']) . '||' . strtoupper($agg['section_code']) . '||' . strtoupper($agg['section_name']);
            $cnt = count($agg['students']);
            if (!isset($blockRoster[$blockKey]) || $cnt > $blockRoster[$blockKey]['count']) {
                $blockRoster[$blockKey] = ['count' => $cnt, 'students' => $agg['students']];
            }
        }
    }
    foreach ($aggregated as $aggKey => $aggRef) {
        $prefixes = [];
        foreach ($aggRef['schedule_codes'] as $scRaw) {
            if (preg_match('/^(\d{6})/', trim((string)$scRaw), $m)) {
                $prefixes[$m[1]] = true;
            }
        }
        foreach (array_keys($prefixes) as $pfx) {
            $blockKey = $pfx . '||' . strtoupper($aggRef['course_code']) . '||' . strtoupper($aggRef['section_code']) . '||' . strtoupper($aggRef['section_name']);
            if (!isset($blockRoster[$blockKey]) || $blockRoster[$blockKey]['count'] <= count($aggRef['students'])) {
                continue;
            }
            foreach ($blockRoster[$blockKey]['students'] as $code => $st) {
                if (!isset($aggregated[$aggKey]['students'][$code])) {
                    $aggregated[$aggKey]['students'][$code] = $st;
                }
            }
        }
    }

    // Primary program on this teacher's TechnoPal load (by roster size). Skip other programs so shared
    // schedule codes (e.g. 063) do not create stray classes or pollute IS sections.
    $courseWeight = [];
    foreach ($groups as $g) {
        $cc = strtoupper(trim($g['course_code'] ?? ''));
        if ($cc === '') continue;
        $courseWeight[$cc] = ($courseWeight[$cc] ?? 0) + count($g['students'] ?? []);
    }
    arsort($courseWeight);
    $primaryTeacherCourse = $courseWeight !== [] ? (string)key($courseWeight) : '';
    $courseWeightTotal = array_sum($courseWeight);
    $primaryCourseShare = ($courseWeightTotal > 0 && $primaryTeacherCourse !== '')
        ? (($courseWeight[$primaryTeacherCourse] ?? 0) / $courseWeightTotal)
        : 1.0;

    foreach ($aggregated as $aggKey => $agg) {
        $subj_code   = $agg['subject_code'];
        $subj_name   = $agg['subject_description'];
        $course_code = $agg['course_code'];
        $students    = array_values($agg['students']);
        // Drop tiny cross-program spillovers when one program dominates this teacher's load.
        if (
            !$asHistory
            && $primaryTeacherCourse !== ''
            && strcasecmp($course_code, $primaryTeacherCourse) !== 0
            && $primaryCourseShare >= 0.85
            && count($students) <= 3
        ) {
            continue;
        }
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

        $schedJson = $conn->real_escape_string(json_encode([
            'technopal_schedule_codes' => $sched_codes,
            'section_code'             => $sec_code,
            'subject_code'             => $subj_code,
            'year_level'               => $primary_year_lvl,
            'course_code'              => $course_code,
            'section_name'             => $sec_name,
            'synced_at'                => date('Y-m-d H:i:s'),
            'academic_year'            => $ay,
            'semester'                 => $sem,
        ]));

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
            $st_yl = intval($st['group_year_level'] ?? $primary_year_lvl);
            if ($st_yl <= 0) $st_yl = $primary_year_lvl;

            $st_dept = function_exists('get_department_for_program') ? get_department_for_program($course_code) : '';

            $st_code_esc = $conn->real_escape_string($st_code);
            $st_fn_esc   = $conn->real_escape_string($st_fn);
            $st_mn_esc   = $conn->real_escape_string($st_mn);
            $st_ln_esc   = $conn->real_escape_string($st_ln);
            $st_dept_esc = $conn->real_escape_string($st_dept);

            // Ensure student account exists and is synchronized with accurate detailed data
            $checkUser = $conn->query("SELECT id, user_code FROM users WHERE user_code = '$st_code_esc' LIMIT 1");
            if (!$checkUser || $checkUser->num_rows === 0) {
                $defaultPw = $conn->real_escape_string(password_hash($st_code, PASSWORD_DEFAULT));
                $conn->query("
                    INSERT INTO users 
                    (user_code, password_hash, first_name, middle_name, last_name, year_level, section, program_code, department, user_group, is_active, last_login, api_cached_at)
                    VALUES 
                    ('$st_code_esc', '$defaultPw', '$st_fn_esc', '$st_mn_esc', '$st_ln_esc', $st_yl, '$sec_esc', '$course_esc', '$st_dept_esc', 'STUDENT', 1, NULL, NOW())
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
                        section      = IF('$sec_esc' != '', '$sec_esc', section),
                        program_code = IF('$course_esc' != '', '$course_esc', program_code),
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
    $res = cenlearn_sync_single_teacher($conn, $targetTeacher, $ay, $sem, $archiveOld);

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
