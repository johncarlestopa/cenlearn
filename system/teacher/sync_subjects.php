<?php
if (session_status() === PHP_SESSION_NONE) session_start();
include __DIR__ . '/../includes/conn.php';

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

// Target teacher code: admin can sync for specific teacher if passed, otherwise current teacher
$teacher_code = trim($_POST['teacher_code'] ?? $user['user_code']);
if (empty($teacher_code)) {
    echo json_encode(['success' => false, 'msg' => 'No teacher code provided.']);
    exit;
}

// Academic Year and Semester
$ay = trim($_POST['ay'] ?? '');
if (empty($ay)) {
    // Current or default Academic Year
    $currentYear = (int)date('Y');
    $currentMonth = (int)date('n');
    // In Philippine academic calendar, 1st sem starts around Aug-Sep
    if ($currentMonth >= 8) {
        $ay = $currentYear . '-' . ($currentYear + 1);
    } else {
        $ay = ($currentYear - 1) . '-' . $currentYear;
    }
}
$sem = trim($_POST['sem'] ?? '1');

if (!defined('TECHNOPAL_API_URL') || !defined('TECHNOPAL_API_TOKEN')) {
    echo json_encode(['success' => false, 'msg' => 'TechnoPal API configuration is missing.']);
    exit;
}

// ── Call TechnoPal API ────────────────────────────────────────────────────────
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
    CURLOPT_TIMEOUT        => 20,
    CURLOPT_CONNECTTIMEOUT => 8,
    CURLOPT_USERAGENT      => 'CenLearn/2.0 (TechnoPal Sync)',
]);

$rawResponse = curl_exec($ch);
$curlError   = curl_error($ch);
$httpCode    = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if ($curlError || $httpCode !== 200 || empty($rawResponse)) {
    echo json_encode([
        'success' => false,
        'msg'     => 'Could not reach TechnoPal API: ' . ($curlError ?: "HTTP Status $httpCode"),
    ]);
    exit;
}

$data = json_decode(trim($rawResponse), true);
if (!is_array($data) || empty($data['ok'])) {
    $err = $data['error'] ?? 'Invalid response from TechnoPal API';
    echo json_encode(['success' => false, 'msg' => "TechnoPal error: $err"]);
    exit;
}

$groups = $data['groups'] ?? [];
if (empty($groups)) {
    echo json_encode([
        'success' => true,
        'msg'     => "No assigned subjects or student schedules found for teacher ($teacher_code) in $ay (Semester $sem).",
        'synced_classes'  => 0,
        'synced_students' => 0,
    ]);
    exit;
}

// Ensure schedule columns exist in classes table
safeAddColumns($conn, 'classes', [
    'schedule_json' => 'text DEFAULT NULL',
    'schedule_room' => 'varchar(50) DEFAULT NULL',
    'school_year'   => 'varchar(20) DEFAULT NULL'
]);



$tc_esc = $conn->real_escape_string($teacher_code);
$ay_esc = $conn->real_escape_string($ay);
$archiveOld = isset($_POST['archive_old']) ? (int)$_POST['archive_old'] : 1;

$createdClassesCount = 0;
$updatedClassesCount = 0;
$totalEnrolledCount  = 0;
$archivedOldCount    = 0;
$syncedDetails       = [];

// ── Auto-Archive Previous Academic Year Subjects ──────────────────────────
// When a new academic year arrives, automatically archive previous active classes
// so they cleanly move to the Past Subject Repository and Archived tab.
if ($archiveOld && !empty($groups)) {
    $prevAy = (intval(substr($ay, 0, 4)) - 1) . '-' . substr($ay, 0, 4);
    $prevAyEsc = $conn->real_escape_string($prevAy);
    
    $findOld = $conn->query("
        SELECT id, school_year FROM classes 
        WHERE teacher_code = '$tc_esc'
          AND (is_archived = 0 OR is_archived IS NULL)
          AND (is_subject_only = 0 OR is_subject_only IS NULL)
          AND (school_year != '$ay_esc' OR school_year IS NULL OR school_year = '')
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

// ── Aggregate & Unify TechnoPal Groups ─────────────────────────────────────────
// Irregular students often cause TechnoPal to return fragmented subgroups for the
// same Section. We aggregate by (subject_title, course_code, section_name) and
// determine the primary year level (majority student count) so that all students
// are enrolled in a single, unified, accurate class record.
$aggregated = [];
foreach ($groups as $group) {
    $raw_subj_code = trim($group['subject_code'] ?? '');
    $raw_subj_name = trim($group['subject_description'] ?? '');
    $course_code   = trim($group['course_code'] ?? '');
    $year_lvl      = intval($group['year_level'] ?? 0);
    $sec_name      = trim($group['section_name'] ?? '');
    $students      = $group['students'] ?? [];
    $sched_codes   = $group['schedule_codes'] ?? [];

    if (empty($raw_subj_name) && empty($raw_subj_code)) continue;
    if (empty($raw_subj_name)) $raw_subj_name = $raw_subj_code;
    if (empty($raw_subj_code)) $raw_subj_code = $raw_subj_name;

    // Normalize multiple whitespace padding (e.g. "GEC    102" -> "GEC 102")
    $norm_subj_code = preg_replace('/\s+/', ' ', $raw_subj_code);
    $norm_subj_name = preg_replace('/\s+/', ' ', $raw_subj_name);

    $aggKey = strtoupper($norm_subj_name . '||' . $course_code . '||' . $sec_name);
    if (!isset($aggregated[$aggKey])) {
        $aggregated[$aggKey] = [
            'subject_code'        => $norm_subj_code,
            'subject_description' => $norm_subj_name,
            'course_code'         => $course_code,
            'section_name'        => $sec_name,
            'year_level_counts'   => [],
            'schedule_codes'      => [],
            'students'            => [],
        ];
    }

    if ($year_lvl > 0) {
        $count = count($students) ?: 1;
        $aggregated[$aggKey]['year_level_counts'][$year_lvl] = ($aggregated[$aggKey]['year_level_counts'][$year_lvl] ?? 0) + $count;
    }

    foreach ($sched_codes as $sc) {
        if (!in_array($sc, $aggregated[$aggKey]['schedule_codes'])) {
            $aggregated[$aggKey]['schedule_codes'][] = $sc;
        }
    }

    foreach ($students as $st) {
        $st_code = trim($st['user_code'] ?? '');
        if (!empty($st_code)) {
            $st['group_year_level'] = $year_lvl;
            $aggregated[$aggKey]['students'][$st_code] = $st;
        }
    }
}

foreach ($aggregated as $aggKey => $agg) {
    $subj_code   = $agg['subject_code'];
    $subj_name   = $agg['subject_description'];
    $course_code = $agg['course_code'];
    $sec_name    = $agg['section_name'];
    $students    = array_values($agg['students']);
    $sched_codes = $agg['schedule_codes'];

    // Primary Year Level = majority student count (e.g. Year 2 with 37 students vs Year 1 with 2 irregulars)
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
    if (!$catCheck || $catCheck->num_rows === 0) {
        $catCode = strtoupper(preg_replace('/[^A-Z0-9]/i', '', substr($subj_code, 0, 8)));
        $catCodeEsc = $conn->real_escape_string($catCode);
        $conn->query("INSERT IGNORE INTO classes 
            (class_code, class_name, subject, program_code, teacher_code, is_subject_only, is_archived, created_at)
            VALUES 
            ('$catCodeEsc', '$subj_name_esc', '$subj_code_esc', '$course_esc', '$tc_esc', 1, 0, NOW())");
    } else {
        $catRow = $catCheck->fetch_assoc();
        $catId = (int)$catRow['id'];
        $conn->query("UPDATE classes SET subject = '$subj_code_esc' WHERE id = $catId AND (subject != '$subj_code_esc' OR subject IS NULL)");
    }

    // 2. Check if active class already exists for this Subject + Course + Section
    $classQuery = $conn->query("
        SELECT id, class_code FROM classes 
        WHERE teacher_code = '$tc_esc'
          AND (is_subject_only = 0 OR is_subject_only IS NULL)
          AND (is_archived = 0 OR is_archived IS NULL)
          AND UPPER(TRIM(class_name)) = UPPER(TRIM('$subj_name_esc'))
          AND UPPER(TRIM(program_code)) = UPPER(TRIM('$course_esc'))
          AND UPPER(TRIM(section)) = UPPER(TRIM('$sec_esc'))
          AND (school_year = '$ay_esc' OR school_year IS NULL OR school_year = '')
        LIMIT 1
    ");

    $class_id = 0;
    $schedJson = $conn->real_escape_string(json_encode([
        'technopal_schedule_codes' => $sched_codes,
        'synced_at'                => date('Y-m-d H:i:s'),
        'academic_year'            => $ay,
        'semester'                 => $sem,
    ]));

    if ($classQuery && $classQuery->num_rows > 0) {
        $existing = $classQuery->fetch_assoc();
        $class_id = (int)$existing['id'];
        $updatedClassesCount++;
        // Update to primary year_level, normalized subject code, and academic year
        $conn->query("
            UPDATE classes SET 
                subject       = '$subj_code_esc',
                year_level    = $primary_year_lvl,
                school_year   = '$ay_esc',
                schedule_json = '$schedJson'
            WHERE id = $class_id
        ");
    } else {
        // Generate unique 6-character class code
        $baseCode = strtoupper(preg_replace('/[^A-Z0-9]/i', '', substr($subj_code, 0, 6)));
        if (strlen($baseCode) < 3) $baseCode = 'CLS';
        $randSuffix = strtoupper(substr(md5(uniqid($subj_code . $sec_name, true)), 0, 3));
        $newCode = substr($baseCode, 0, 3) . $randSuffix;
        
        // Ensure uniqueness
        while (true) {
            $codeEsc = $conn->real_escape_string($newCode);
            $checkUnique = $conn->query("SELECT id FROM classes WHERE class_code = '$codeEsc' LIMIT 1");
            if (!$checkUnique || $checkUnique->num_rows === 0) break;
            $newCode = substr($baseCode, 0, 2) . strtoupper(substr(md5(uniqid(mt_rand(), true)), 0, 4));
        }

        $codeEsc = $conn->real_escape_string($newCode);
        $insClass = $conn->query("
            INSERT INTO classes 
            (class_code, class_name, subject, section, year_level, program_code, teacher_code, schedule_json, school_year, is_subject_only, is_archived, created_at)
            VALUES 
            ('$codeEsc', '$subj_name_esc', '$subj_code_esc', '$sec_esc', $primary_year_lvl, '$course_esc', '$tc_esc', '$schedJson', '$ay_esc', 0, 0, NOW())
        ");

        if ($insClass) {
            $class_id = (int)$conn->insert_id;
            $createdClassesCount++;
            // Auto-enroll teacher in class_members
            $conn->query("INSERT IGNORE INTO class_members (class_id, user_code) VALUES ($class_id, '$tc_esc')");
        }
    }

    if (!$class_id) continue;

    // 3. Process and Enroll All Students from all aggregated groups
    $groupEnrolled = 0;
    foreach ($students as $st) {
        $st_code = trim($st['user_code'] ?? '');
        if (empty($st_code)) continue;

        $st_fn = trim($st['first_name'] ?? '');
        $st_mn = trim($st['middle_name'] ?? '');
        $st_ln = trim($st['last_name'] ?? '');
        $st_yl = intval($st['group_year_level'] ?? $primary_year_lvl);
        if ($st_yl <= 0) $st_yl = $primary_year_lvl;

        $st_code_esc = $conn->real_escape_string($st_code);
        $st_fn_esc   = $conn->real_escape_string($st_fn);
        $st_mn_esc   = $conn->real_escape_string($st_mn);
        $st_ln_esc   = $conn->real_escape_string($st_ln);

        // Ensure user account exists in users table
        $checkUser = $conn->query("SELECT id, user_code FROM users WHERE user_code = '$st_code_esc' LIMIT 1");
        if (!$checkUser || $checkUser->num_rows === 0) {
            $defaultPw = $conn->real_escape_string(password_hash($st_code, PASSWORD_DEFAULT));
            $conn->query("
                INSERT INTO users 
                (user_code, password_hash, first_name, middle_name, last_name, year_level, section, program_code, user_group, is_active, last_login, api_cached_at)
                VALUES 
                ('$st_code_esc', '$defaultPw', '$st_fn_esc', '$st_mn_esc', '$st_ln_esc', $st_yl, '$sec_esc', '$course_esc', 'STUDENT', 1, NULL, NOW())
            ");
        } else {
            // Update names and details if blank
            $conn->query("
                UPDATE users SET
                    first_name  = IF(first_name = '' OR first_name IS NULL, '$st_fn_esc', first_name),
                    middle_name = IF(middle_name = '' OR middle_name IS NULL, '$st_mn_esc', middle_name),
                    last_name   = IF(last_name = '' OR last_name IS NULL, '$st_ln_esc', last_name),
                    year_level  = IF(year_level = 0 OR year_level IS NULL, $st_yl, year_level),
                    section     = IF(section = '' OR section IS NULL, '$sec_esc', section),
                    program_code= IF(program_code = '' OR program_code IS NULL, '$course_esc', program_code)
                WHERE user_code = '$st_code_esc'
            ");
        }

        // Enroll in class_members
        $insMember = $conn->query("INSERT IGNORE INTO class_members (class_id, user_code) VALUES ($class_id, '$st_code_esc')");
        if ($insMember && $conn->affected_rows > 0) {
            $groupEnrolled++;
            $totalEnrolledCount++;
        }
    }

    $syncedDetails[] = [
        'subject'   => "$subj_code - $subj_name",
        'section'   => "$course_code $primary_year_lvl-$sec_name",
        'students'  => count($students),
        'enrolled'  => $groupEnrolled,
    ];
}

$archiveMsg = $archivedOldCount > 0 ? ", $archivedOldCount past subjects moved to history" : "";
echo json_encode([
    'success'              => true,
    'msg'                  => "Successfully synced with TechnoPal! ($createdClassesCount new classes created$archiveMsg, $updatedClassesCount updated, $totalEnrolledCount student enrollments added).",
    'created_classes'      => $createdClassesCount,
    'updated_classes'      => $updatedClassesCount,
    'archived_old_classes' => $archivedOldCount,
    'total_enrolled'       => $totalEnrolledCount,
    'details'              => $syncedDetails,
]);
