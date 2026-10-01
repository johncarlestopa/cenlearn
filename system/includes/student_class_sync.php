<?php
/**
 * Align a student's class_members rows with TechnoPal teacher rosters (same rules as faculty sync).
 * Used on the student My Classes page only — does not change teacher sync or other modules.
 */

if (!defined('CENLEARN_SYNC_LIB_ONLY')) {
    define('CENLEARN_SYNC_LIB_ONLY', true);
}
require_once __DIR__ . '/../teacher/sync_subjects.php';

/**
 * Refresh one student's enrollments from TechnoPal teacher_schedule_students APIs
 * for faculty who teach this student's program / year / section.
 */
function cenlearn_refresh_student_classes_from_technopal(mysqli $conn, string $student_code): array {
    $student_code = trim($student_code);
    $result = ['teachers' => 0, 'enrolled' => 0, 'removed' => 0, 'skipped' => false];

    if ($student_code === '' || !defined('TECHNOPAL_API_URL') || !defined('TECHNOPAL_API_TOKEN')) {
        return $result;
    }

    $ucEsc = $conn->real_escape_string($student_code);
    $uq = $conn->query("SELECT user_code, user_group, program_code, year_level, section FROM users WHERE user_code='$ucEsc' LIMIT 1");
    if (!$uq || !($u = $uq->fetch_assoc()) || strtoupper($u['user_group'] ?? '') !== 'STUDENT') {
        return $result;
    }

    if (session_status() === PHP_SESSION_NONE) {
        cenlearn_start_session();
    }
    $cacheKey = 'cenlearn_stu_class_sync_' . strtoupper($student_code);
    $now = time();
    if (!empty($_SESSION[$cacheKey]) && ($now - (int)$_SESSION[$cacheKey]) < 300) {
        $result['skipped'] = true;
        return $result;
    }

    $prog = strtoupper(trim($u['program_code'] ?? ''));
    $yl   = (int)($u['year_level'] ?? 0);
    $sec  = strtoupper(trim($u['section'] ?? ''));

    $curYear = (int)date('Y');
    $curMonth = (int)date('n');
    $ay = ($curMonth >= 8) ? ($curYear . '-' . ($curYear + 1)) : (($curYear - 1) . '-' . $curYear);
    $sem = '1';

    // Drop mistaken TechnoPal enrollments in the wrong section (same program + year).
    if ($prog !== '' && $yl > 0 && $sec !== '') {
        $conn->query("
            DELETE cm FROM class_members cm
            INNER JOIN classes c ON c.id = cm.class_id
            WHERE cm.user_code = '$ucEsc'
              AND c.teacher_code != '$ucEsc'
              AND (c.is_archived = 0 OR c.is_archived IS NULL)
              AND (c.is_subject_only = 0 OR c.is_subject_only IS NULL)
              AND c.schedule_json LIKE '%technopal_schedule_codes%'
              AND c.program_code != '' AND UPPER(TRIM(c.program_code)) = '$prog'
              AND c.year_level > 0 AND c.year_level = $yl
              AND c.section != '' AND UPPER(TRIM(c.section)) != '$sec'
        ");
        $result['removed'] += (int)$conn->affected_rows;
    }

    $teacherWhere = "
        (c.is_archived = 0 OR c.is_archived IS NULL)
        AND (c.is_subject_only = 0 OR c.is_subject_only IS NULL)
        AND c.schedule_json LIKE '%technopal_schedule_codes%'
        AND c.teacher_code != ''
    ";
    if ($prog !== '') {
        $teacherWhere .= " AND UPPER(TRIM(c.program_code)) = '$prog'";
    }
    if ($yl > 0) {
        $teacherWhere .= " AND c.year_level = $yl";
    }
    if ($sec !== '') {
        $teacherWhere .= " AND UPPER(TRIM(c.section)) = '$sec'";
    }

    $tq = $conn->query("SELECT DISTINCT c.teacher_code FROM classes c WHERE $teacherWhere LIMIT 40");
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
        ]);
        $raw = curl_exec($ch);
        curl_close($ch);
        $data = json_decode(trim((string)$raw), true);
        if (!is_array($data) || empty($data['ok']) || empty($data['groups'])) {
            continue;
        }

        foreach ($data['groups'] as $g) {
            $sc = trim($g['section_code'] ?? '');
            $ylg = (int)($g['year_level'] ?? 0);
            $stCount = count($g['students'] ?? []);
            if ($sc !== '' && $ylg > 0 && $stCount > 5) {
                if (!isset($sectionDict[$sc]) || $stCount > ($sectionDict[$sc]['student_count'] ?? 0)) {
                    $sectionDict[$sc] = [
                        'course_code'   => trim($g['course_code'] ?? ''),
                        'year_level'    => $ylg,
                        'section_name'  => trim($g['section_name'] ?? ''),
                        'section_code'  => $sc,
                        'student_count' => $stCount,
                    ];
                }
            }
        }

        $keepClassIds = [];
        $confirmedScheduleBlocks = [];

        $enrollStudentFromTechnopalGroup = function (array $group, bool $requireListedInGroup) use (
            $conn, $student_code, $ucEsc, $teacher, $sectionDict, $prog, $yl, $sec, $ay,
            &$keepClassIds, &$result, &$confirmedScheduleBlocks
        ) {
            $students = $group['students'] ?? [];
            $inGroup = false;
            foreach ($students as $st) {
                if (strcasecmp(trim($st['user_code'] ?? ''), $student_code) === 0) {
                    $inGroup = true;
                    break;
                }
            }
            if ($requireListedInGroup && !$inGroup) {
                return;
            }
            if (!$requireListedInGroup && $inGroup) {
                return;
            }

            $raw_subj_code = trim($group['subject_code'] ?? '');
            $raw_subj_name = trim($group['subject_description'] ?? '');
            if ($raw_subj_name === '' && $raw_subj_code === '') {
                return;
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

            if (!$requireListedInGroup) {
                $sharesBlock = false;
                foreach ($sched_codes as $scRaw) {
                    $scRaw = trim((string)$scRaw);
                    if (preg_match('/^(\d{6})/', $scRaw, $m) && !empty($confirmedScheduleBlocks[$m[1]])) {
                        $sharesBlock = true;
                        break;
                    }
                }
                if (!$sharesBlock) {
                    return;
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

            if ($prog !== '' && strtoupper($resolvedCourse) !== $prog) {
                return;
            }
            if ($yl > 0 && $resolvedYear > 0 && $resolvedYear !== $yl) {
                return;
            }
            if ($sec !== '' && strtoupper($resolvedSecName) !== $sec) {
                return;
            }

            if ($requireListedInGroup) {
                foreach ($sched_codes as $scRaw) {
                    $scRaw = trim((string)$scRaw);
                    if (preg_match('/^(\d{6})/', $scRaw, $m)) {
                        $confirmedScheduleBlocks[$m[1]] = true;
                    }
                }
            }

            $classId = cenlearn_student_match_teacher_class(
                $conn,
                $teacher,
                $norm_subj_code,
                $norm_subj_name,
                $resolvedCourse,
                $resolvedSecName,
                $resolvedSecCode,
                $resolvedYear,
                $sched_codes,
                $ay
            );
            if ($classId <= 0) {
                return;
            }

            $keepClassIds[$classId] = true;
            $ins = $conn->query("INSERT IGNORE INTO class_members (class_id, user_code) VALUES ($classId, '$ucEsc')");
            if ($ins && $conn->affected_rows > 0) {
                $result['enrolled']++;
            }
        };

        foreach ($data['groups'] as $group) {
            $enrollStudentFromTechnopalGroup($group, true);
        }
        foreach ($data['groups'] as $group) {
            $enrollStudentFromTechnopalGroup($group, false);
        }

        if (!empty($keepClassIds)) {
            $keepList = implode(',', array_map('intval', array_keys($keepClassIds)));
            $tcEsc = $conn->real_escape_string($teacher);
            $conn->query("
                DELETE cm FROM class_members cm
                INNER JOIN classes c ON c.id = cm.class_id
                WHERE cm.user_code = '$ucEsc'
                  AND c.teacher_code = '$tcEsc'
                  AND (c.is_archived = 0 OR c.is_archived IS NULL)
                  AND (c.is_subject_only = 0 OR c.is_subject_only IS NULL)
                  AND c.schedule_json LIKE '%technopal_schedule_codes%'
                  AND cm.class_id NOT IN ($keepList)
            ");
            $result['removed'] += (int)$conn->affected_rows;
        }
    }

    $_SESSION[$cacheKey] = $now;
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
