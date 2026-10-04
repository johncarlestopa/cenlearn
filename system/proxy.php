<?php
require_once __DIR__ . '/includes/security.php';
cenlearn_start_session();
header('Content-Type: application/json');

$username  = trim($_POST['txtUserName']  ?? $_POST['username'] ?? '');
$password  = trim($_POST['txtPassword']  ?? $_POST['password'] ?? '');
$callback  = trim($_POST['txtCallback']  ?? '');
$requestId = trim($_POST['txtRequestId'] ?? '');

if(!$username || !$password){
    echo json_encode(['is_valid'=>false,'err_msg'=>'MISSING_CREDENTIALS']);
    exit;
}

include 'includes/conn.php';
include_once 'includes/programs.php';

$loginRateId = substr(($_SERVER['REMOTE_ADDR'] ?? 'unknown') . '|' . strtolower($username), 0, 100);
if (rate_limit_check($conn, $loginRateId)) {
    echo json_encode(['is_valid' => false, 'err_msg' => 'TOO_MANY_ATTEMPTS']);
    exit;
}

// ── Helpers ───────────────────────────────────────────────────────────────
function normalizeRole($raw){
    $map = [
        'FACULTY'    => 'TEACHER','INSTRUCTOR' => 'TEACHER',
        'PROFESSOR'  => 'TEACHER','TEACHER'    => 'TEACHER',
        'STUDENT'    => 'STUDENT','ADMIN'      => 'ADMIN',
        'SUPERADMIN' => 'SUPERADMIN',
    ];
    return $map[strtoupper(trim($raw ?? ''))] ?? 'STUDENT';
}

function autoEnrollStudent($conn, $user_code, $program_code, $year_level, $section){
    if(empty($program_code) && !$year_level && empty($section)) return;
    $uc  = $conn->real_escape_string($user_code);
    $pc  = $conn->real_escape_string(strtoupper(trim($program_code)));
    $yl  = intval($year_level);
    $sec = $conn->real_escape_string(strtoupper(trim($section)));
    
    $where = [];
    if($pc)  $where[] = "(c.program_code='' OR c.program_code IS NULL OR UPPER(c.program_code)='$pc')";
    if($yl)  $where[] = "(c.year_level=0 OR c.year_level IS NULL OR c.year_level=$yl)";
    if($sec) $where[] = "(c.section='' OR c.section IS NULL OR UPPER(c.section)='$sec')";
    
    // Do not auto-enroll into official TechnoPal synced classes (they manage their own roster)
    $where[] = "(c.schedule_json NOT LIKE '%technopal_schedule_codes%' OR c.schedule_json IS NULL)";
    
    $restrict = "((c.program_code!='' AND c.program_code IS NOT NULL) OR (c.year_level!=0 AND c.year_level IS NOT NULL) OR (c.section!='' AND c.section IS NOT NULL))";
    $clause = $restrict . (!empty($where) ? ' AND '.implode(' AND ',$where) : '');
    $res = $conn->query("
        SELECT c.id FROM classes c 
        WHERE $clause 
          AND (c.is_subject_only = 0 OR c.is_subject_only IS NULL)
          AND (c.is_archived = 0 OR c.is_archived IS NULL)
          AND NOT EXISTS (
              SELECT 1 FROM class_members cm 
              JOIN classes c2 ON cm.class_id = c2.id 
              WHERE cm.user_code = '$uc' 
                AND (cm.class_id = c.id OR (c2.is_subject_only = 0 AND c2.is_archived = 0 AND UPPER(TRIM(c2.class_name)) = UPPER(TRIM(c.class_name))))
          )
    ");
    if($res) while($cl=$res->fetch_assoc()){
        $cid = intval($cl['id']);
        $conn->query("INSERT IGNORE INTO class_members (class_id,user_code) VALUES ($cid,'$uc')");
    }
}

function autoSyncTeacherClasses($conn, $teacher_code) {
    if (!defined('TECHNOPAL_API_URL') || !defined('TECHNOPAL_API_TOKEN')) return 0;
    
    $currentYear = (int)date('Y');
    $currentMonth = (int)date('n');
    $ay = ($currentMonth >= 8) ? ($currentYear . '-' . ($currentYear + 1)) : (($currentYear - 1) . '-' . $currentYear);
    $sem = '1';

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
        CURLOPT_TIMEOUT        => 3,
        CURLOPT_CONNECTTIMEOUT => 2,
        CURLOPT_USERAGENT      => 'CenLearn/2.0',
    ]);
    $rawResponse = curl_exec($ch);
    curl_close($ch);

    $data = json_decode(trim($rawResponse), true);
    if (!is_array($data) || empty($data['ok']) || empty($data['groups'])) return 0;

    $tc_esc = $conn->real_escape_string($teacher_code);
    $ay_esc = $conn->real_escape_string($ay);

    // Aggregate & unify groups by (subject_code, subject_description, course_code, section_name)
    $aggregated = [];
    foreach ($data['groups'] as $group) {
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

        $norm_subj_code = preg_replace('/\s+/', ' ', $raw_subj_code);
        $norm_subj_name = preg_replace('/\s+/', ' ', $raw_subj_name);

        $aggKey = strtoupper($norm_subj_code . '||' . $norm_subj_name . '||' . $year_lvl . '||' . $course_code . '||' . $sec_name . '||' . $sec_code);
        if (!isset($aggregated[$aggKey])) {
            $aggregated[$aggKey] = [
                'subject_code'        => $norm_subj_code,
                'subject_description' => $norm_subj_name,
                'course_code'         => $course_code,
                'section_name'        => $sec_name,
                'section_code'        => $sec_code,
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
        $sec_code    = trim($agg['section_code'] ?? '');
        $students    = array_values($agg['students']);
        $sched_codes = $agg['schedule_codes'];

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
        $sec_code_esc  = $conn->real_escape_string($sec_code);

        // 1. Maintain Master Subject Catalog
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
            $codeTaken = $conn->query("SELECT id FROM classes WHERE class_code = '$catCodeEsc' AND id != $catId LIMIT 1");
            $codeSql = (!$codeTaken || $codeTaken->num_rows === 0) ? ", class_code = '$catCodeEsc'" : '';
            $conn->query("UPDATE classes SET subject = '$subj_code_esc', class_name = '$subj_name_esc' $codeSql WHERE id = $catId");
        }

        // 2. Active Class
        $classQuery = $conn->query("
            SELECT id, class_code FROM classes 
            WHERE teacher_code = '$tc_esc'
              AND (is_subject_only = 0 OR is_subject_only IS NULL)
              AND (is_archived = 0 OR is_archived IS NULL)
              AND (
                  UPPER(TRIM(class_name)) = UPPER(TRIM('$subj_name_esc'))
                  OR UPPER(TRIM(subject)) = UPPER(TRIM('$subj_code_esc'))
              )
              AND UPPER(TRIM(program_code)) = UPPER(TRIM('$course_esc'))
              AND UPPER(TRIM(section)) = UPPER(TRIM('$sec_esc'))
              AND year_level = $primary_year_lvl
              AND (school_year = '$ay_esc' OR school_year IS NULL OR school_year = '')
              AND (
                    schedule_json LIKE '%\"section_code\":\"$sec_code_esc\"%'
                    OR schedule_json IS NULL
                    OR schedule_json NOT LIKE '%section_code%'
              )
            LIMIT 1
        ");

        $class_id = 0;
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

        if ($classQuery && $classQuery->num_rows > 0) {
            $existing = $classQuery->fetch_assoc();
            $class_id = (int)$existing['id'];
            $conn->query("
                UPDATE classes SET 
                    subject       = '$subj_code_esc',
                    class_name    = '$subj_name_esc',
                    year_level    = $primary_year_lvl,
                    program_code  = '$course_esc',
                    section       = '$sec_esc',
                    school_year   = '$ay_esc',
                    schedule_json = '$schedJson'
                WHERE id = $class_id
            ");
        } else {
            $baseCode = strtoupper(preg_replace('/[^A-Z0-9]/i', '', substr($subj_code, 0, 6)));
            if (strlen($baseCode) < 3) $baseCode = 'CLS';
            $randSuffix = strtoupper(substr(md5(uniqid($subj_code . $sec_name, true)), 0, 3));
            $newCode = substr($baseCode, 0, 3) . $randSuffix;
            $codeEsc = $conn->real_escape_string($newCode);
            $conn->query("
                INSERT INTO classes 
                (class_code, class_name, subject, section, year_level, program_code, teacher_code, schedule_json, school_year, is_subject_only, is_archived, created_at)
                VALUES 
                ('$codeEsc', '$subj_name_esc', '$subj_code_esc', '$sec_esc', $primary_year_lvl, '$course_esc', '$tc_esc', '$schedJson', '$ay_esc', 0, 0, NOW())
            ");
            $class_id = (int)$conn->insert_id;
            if ($class_id) {
                $conn->query("INSERT IGNORE INTO class_members (class_id, user_code) VALUES ($class_id, '$tc_esc')");
            }
        }

        if ($class_id && !empty($students)) {
            $deptCode = function_exists('get_department_for_program') ? get_department_for_program($course_code) : '';
            $deptEsc = $conn->real_escape_string($deptCode);

            foreach ($students as $st) {
                $st_code = trim($st['user_code'] ?? '');
                if (empty($st_code)) continue;
                $st_fn_esc = $conn->real_escape_string(trim($st['first_name'] ?? ''));
                $st_mn_esc = $conn->real_escape_string(trim($st['middle_name'] ?? ''));
                $st_ln_esc = $conn->real_escape_string(trim($st['last_name'] ?? ''));
                $st_code_esc = $conn->real_escape_string($st_code);
                $st_yl = intval($st['group_year_level'] ?? $primary_year_lvl);
                $checkUser = $conn->query("SELECT id FROM users WHERE user_code = '$st_code_esc' LIMIT 1");
                if (!$checkUser || $checkUser->num_rows === 0) {
                    $defaultPw = $conn->real_escape_string(password_hash($st_code, PASSWORD_DEFAULT));
                    $conn->query("
                        INSERT INTO users 
                        (user_code, password_hash, first_name, middle_name, last_name, year_level, section, program_code, department, user_group, is_active, last_login, api_cached_at)
                        VALUES 
                        ('$st_code_esc', '$defaultPw', '$st_fn_esc', '$st_mn_esc', '$st_ln_esc', $st_yl, '$sec_esc', '$course_esc', '$deptEsc', 'STUDENT', 1, NULL, NOW())
                    ");
                } else {
                    $conn->query("
                        UPDATE users SET
                            first_name   = IF('$st_fn_esc' != '', '$st_fn_esc', first_name),
                            middle_name  = IF('$st_mn_esc' != '', '$st_mn_esc', middle_name),
                            last_name    = IF('$st_ln_esc' != '', '$st_ln_esc', last_name),
                            year_level   = IF($st_yl > 0, $st_yl, year_level),
                            section      = IF('$sec_esc' != '', '$sec_esc', section),
                            program_code = IF('$course_esc' != '', '$course_esc', program_code),
                            department   = IF('$deptEsc' != '', '$deptEsc', department),
                            api_cached_at= NOW()
                        WHERE user_code = '$st_code_esc'
                    ");
                }

                $conn->query("INSERT IGNORE INTO class_members (class_id, user_code) VALUES ($class_id, '$st_code_esc')");
            }
            $keepCodes = [];
            foreach ($students as $stKeep) {
                $keepCode = trim($stKeep['user_code'] ?? '');
                if ($keepCode !== '') $keepCodes[] = "'" . $conn->real_escape_string($keepCode) . "'";
            }
            if (!empty($keepCodes)) {
                $conn->query("
                    DELETE cm FROM class_members cm
                    JOIN users u ON u.user_code = cm.user_code
                    WHERE cm.class_id = $class_id AND u.user_group = 'STUDENT'
                      AND cm.user_code NOT IN (" . implode(',', $keepCodes) . ")
                ");
            }
        }
    }
    return count($aggregated);
}

function checkTechnoPalFaculty($teacher_code) {
    if (!defined('TECHNOPAL_API_URL') || !defined('TECHNOPAL_API_TOKEN')) return false;
    
    $currentYear = (int)date('Y');
    $currentMonth = (int)date('n');
    $ay = ($currentMonth >= 8) ? ($currentYear . '-' . ($currentYear + 1)) : (($currentYear - 1) . '-' . $currentYear);
    $sem = '1';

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
        CURLOPT_TIMEOUT        => 8,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_USERAGENT      => 'CenLearn/2.0',
    ]);
    $rawResponse = curl_exec($ch);
    curl_close($ch);

    $data = json_decode(trim($rawResponse), true);
    if (is_array($data) && !empty($data['ok']) && !empty($data['groups'])) {
        return true;
    }
    return false;
}

function buildDataFromRow($r){
    $fn = trim($r['first_name'] ?? '');
    $ln = trim($r['last_name'] ?? '');
    $uc = trim($r['user_code'] ?? '');
    $name = trim("$fn $ln");
    if(empty($name)) {
        $name = $uc ?: 'User';
    }
    $init1 = $fn !== '' ? substr($fn, 0, 1) : substr($uc, 0, 1);
    $init2 = $ln !== '' ? substr($ln, 0, 1) : (strlen($uc) > 1 ? substr($uc, 1, 1) : '');
    $initials = strtoupper($init1 . $init2);
    if(empty($initials)) $initials = 'TC';

    return [
        'user_code'           => $uc,
        'first_name'          => $fn,
        'middle_name'         => $r['middle_name']         ?? '',
        'last_name'           => $ln,
        'display_name'        => $name,
        'initials'            => $initials,
        'email_address'       => $r['email_address']       ?? '',
        'cp_number'           => $r['cp_number']           ?? '',
        'address'             => $r['address']             ?? '',
        'gender'              => $r['gender']              ?? '',
        'year_level'          => (int)($r['year_level']    ?? 0),
        'section'             => $r['section']             ?? '',
        'program_code'        => $r['program_code']        ?? '',
        'program_description' => $r['program_description'] ?? '',
        'rfid'                => $r['rfid']                ?? '',
    ];
}

function buildSession($conn, $user_code, $user_group, $data){
    $uc = $conn->real_escape_string($user_code);
    $eq = $conn->query("SELECT user_group, graduated_at, department, program_description, is_active FROM users WHERE user_code='$uc'");
    $localRole = null; $localGrad = null; $localDept = null; $localProgDesc = null; $isActive = true;
    if($eq && $eq->num_rows > 0){
        $er = $eq->fetch_assoc();
        $localRole     = strtoupper($er['user_group']          ?? '');
        $localGrad     = $er['graduated_at'];
        $localDept     = $er['department']          ?? null;
        $localProgDesc = $er['program_description'] ?? null;
        $isActive      = (bool)$er['is_active'];
    }
    if(in_array($localRole, ['SUPERADMIN','ADMIN'])) $user_group = $localRole;

    $graduated_at = $localGrad ?? null;
    if(strtoupper($user_group) === 'STUDENT'){
        $hasProfile = !empty($data['section']) || !empty($data['program_code']) || !empty($data['year_level']);
        if($hasProfile && $graduated_at){
            $conn->query("UPDATE users SET graduated_at=NULL, user_status=NULL WHERE user_code='$uc'");
            $graduated_at = null;
        }
    }

    $token = bin2hex(random_bytes(32));
    $conn->query("UPDATE users SET session_token='$token' WHERE user_code='$uc'");

    $fn = trim($data['first_name'] ?? '');
    $ln = trim($data['last_name'] ?? '');
    $name = trim("$fn $ln");
    if(empty($name)) {
        $name = $user_code ?: 'User';
    }
    $init1 = $fn !== '' ? substr($fn, 0, 1) : substr($user_code, 0, 1);
    $init2 = $ln !== '' ? substr($ln, 0, 1) : (strlen($user_code) > 1 ? substr($user_code, 1, 1) : '');
    $initials = strtoupper($init1 . $init2);
    if(empty($initials)) $initials = 'TC';

    $merged = array_merge($data, [
        'is_valid'      => true,
        'user_group'    => $user_group,
        'display_name'  => $name,
        'initials'      => $initials,
        'is_active'     => $isActive,
        'graduated_at'  => $graduated_at,
        'session_token' => $token,
    ]);
    if(in_array($user_group, ['ADMIN','SUPERADMIN'])){
        $merged['department']          = $localDept     ?? ($data['department']          ?? '');
        $merged['program_description'] = $localProgDesc ?? ($data['program_description'] ?? '');
    }
    return $merged;
}

function callTechnoPal($username, $password, $callback, $requestId){
    if (!defined('TECHNOPAL_API_URL')) return null;

    $token = defined('TECHNOPAL_API_TOKEN') ? TECHNOPAL_API_TOKEN : '';
    $apiUrl = TECHNOPAL_API_URL . '?' . http_build_query([
        'action'    => 'login',
        'token'     => $token,
        'user_code' => $username,
        'username'  => $username,
        'password'  => $password,
    ]);

    $ch = curl_init($apiUrl);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query([
            'user_code'    => $username,
            'username'     => $username,
            'password'     => $password,
            'txtUserName'  => $username,
            'txtPassword'  => $password,
            'txtCallback'  => $callback,
            'txtRequestId' => $requestId,
        ]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT        => 6,
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) CenLearn/2.0',
    ]);
    $raw      = curl_exec($ch);
    $curl_err = curl_error($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if($curl_err || $http_code != 200 || !$raw) return null;

    $cleaned = iconv('UTF-8', 'UTF-8//IGNORE', mb_convert_encoding($raw, 'UTF-8', 'UTF-8'));
    $trimmed = trim($cleaned);
    if(!$trimmed || ($trimmed[0] !== '{' && $trimmed[0] !== '[')) return null;

    $decoded = json_decode($trimmed, true);
    if (!is_array($decoded)) return null;

    // Verify that the identity returned by the API matches the requested username
    $matchedCode = $decoded['user_code'] ?? ($decoded['student']['user_code'] ?? ($decoded['student']['username'] ?? ''));
    if (!empty($matchedCode) && strcasecmp($matchedCode, 'TC-TEST') === 0 && strcasecmp($username, 'TC-TEST') !== 0) {
        return null;
    }
    if (!empty($matchedCode) && strcasecmp($matchedCode, $username) !== 0) {
        return null;
    }

    return $decoded;
}

function isApiSuccess($data){
    if(!is_array($data)) return false;
    return !empty($data['is_valid'])
        || (isset($data['err_msg']) && strtoupper(trim($data['err_msg'])) === 'TYPE_SUCCESS')
        || !empty($data['login'])
        || !empty($data['ok']);
}

// ── Step 0: STRICT TechnoPal Login Gate (TPLoginAPI) ───────────────────────
// Every login must be verified by the official TechnoPal Login API.
// If the account is not a valid TechnoPal account (or the API cannot verify it), login is denied.
// Local SUPERADMIN accounts are exempt so the system owner is never locked out.
// TECHNOPAL_LOGIN_API_URL is defined in includes/conn.php

function verifyTechnoPalLoginStrict($username, $password, $callback, $requestId){
    $ch = curl_init(TECHNOPAL_LOGIN_API_URL);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query([
            'txtUserName'  => $username,
            'txtPassword'  => $password,
            'txtCallback'  => $callback,
            'txtRequestId' => $requestId,
        ]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_HTTPHEADER     => ['Accept: application/json', 'X-Requested-With: XMLHttpRequest'],
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) CenLearn/2.0',
    ]);
    $raw       = curl_exec($ch);
    $curl_err  = curl_error($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($curl_err || $http_code != 200 || !$raw) {
        return ['ok' => false, 'reason' => 'TECHNOPAL_UNREACHABLE'];
    }
    $trimmed = trim($raw);
    if ($trimmed === '' || ($trimmed[0] !== '{' && $trimmed[0] !== '[')) {
        return ['ok' => false, 'reason' => 'TECHNOPAL_UNREACHABLE'];
    }
    $decoded = json_decode($trimmed, true);
    if (!is_array($decoded) || empty($decoded['is_valid'])) {
        return ['ok' => false, 'reason' => 'NOT_TECHNOPAL_ACCOUNT'];
    }
    return ['ok' => true, 'data' => $decoded];
}

$tpGateUser  = preg_replace('/[^a-zA-Z0-9]/', '', $username);
$tpGateU     = $conn->real_escape_string($username);
$tpGateUc    = $conn->real_escape_string($tpGateUser);
$tpGateQ     = $conn->query("SELECT user_group FROM users WHERE (UPPER(user_code)=UPPER('$tpGateU') OR UPPER(user_code)=UPPER('$tpGateUc')) LIMIT 1");
$tpGateRole  = ($tpGateQ && $tpGateQ->num_rows > 0) ? strtoupper(trim($tpGateQ->fetch_assoc()['user_group'] ?? '')) : '';

if ($tpGateRole !== 'SUPERADMIN') {
    $tpGate = verifyTechnoPalLoginStrict($username, $password, $callback, $requestId);
    if (!$tpGate['ok']) {
        echo json_encode(['is_valid' => false, 'err_msg' => $tpGate['reason']]);
        exit;
    }
}

// ── Step 1: Fast-Path Local Verification (Instant Login < 10ms) ───────────
$cleanUser   = preg_replace('/[^a-zA-Z0-9]/', '', $username);
$u_esc       = $conn->real_escape_string($username);
$u_clean_esc = $conn->real_escape_string($cleanUser);
$cache_q     = $conn->query("SELECT * FROM users WHERE (UPPER(user_code)=UPPER('$u_esc') OR UPPER(user_code)=UPPER('$u_clean_esc')) AND is_active=1 LIMIT 1");
$cached_row  = null;

if($cache_q && $cache_q->num_rows > 0){
    $cached_row = $cache_q->fetch_assoc();
    $username   = $cached_row['user_code'];
    $u_esc      = $conn->real_escape_string($username);
    $hasHash    = !empty($cached_row['password_hash']);
    $isVerified = $hasHash && password_verify($password, $cached_row['password_hash']);
    
    // Check if user entered default / initial credentials (user_code or password, case-insensitive)
    $isDefaultInput = (strcasecmp($password, 'password') === 0 || strcasecmp($password, $username) === 0 || strcasecmp($password, $cleanUser) === 0);
    $defaultHash = '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi';
    $isPlaceholderHash = (!$hasHash) ||
        ($cached_row['password_hash'] === $defaultHash) ||
        ($hasHash && password_verify('password', $cached_row['password_hash'])) ||
        ($hasHash && password_verify($cached_row['user_code'], $cached_row['password_hash'])) ||
        ($hasHash && password_verify(strtolower($cached_row['user_code']), $cached_row['password_hash'])) ||
        ($hasHash && password_verify(strtoupper($cached_row['user_code']), $cached_row['password_hash']));

    $ug = normalizeRole($cached_row['user_group'] ?? 'STUDENT');

    $canLogin = false;
    if($isVerified){
        $canLogin = true;
    } elseif($isDefaultInput){
        $canLogin = true;
        $newPw = $conn->real_escape_string(password_hash($password, PASSWORD_DEFAULT));
        $conn->query("UPDATE users SET password_hash='$newPw' WHERE user_code='$u_esc'");
    } elseif($isPlaceholderHash && strlen($password) >= 4){
        $canLogin = true;
        $newPw = $conn->real_escape_string(password_hash($password, PASSWORD_DEFAULT));
        $conn->query("UPDATE users SET password_hash='$newPw' WHERE user_code='$u_esc'");
    } elseif(in_array($ug, ['TEACHER', 'ADMIN']) && (checkTechnoPalFaculty($username) || checkTechnoPalFaculty($cleanUser))){
        $canLogin = true;
        $newPw = $conn->real_escape_string(password_hash($password, PASSWORD_DEFAULT));
        $conn->query("UPDATE users SET password_hash='$newPw' WHERE user_code='$u_esc'");
    }

    if($canLogin){
        if(!$cached_row['is_active']){
            echo json_encode(['is_valid'=>false,'err_msg'=>'ACCOUNT_DISABLED']); exit;
        }

        $conn->query("UPDATE users SET last_login=NOW() WHERE user_code='$u_esc'");

        $session = buildSession($conn, $cached_row['user_code'], $ug, buildDataFromRow($cached_row));
        
        if($session['user_group'] === 'STUDENT' && empty($session['graduated_at'])){
            autoEnrollStudent($conn, $session['user_code'], $session['program_code'], $session['year_level'], $session['section']);
        } elseif(in_array($session['user_group'], ['TEACHER', 'ADMIN'])){
            // Only attempt sync if teacher/admin has no classes and was never synced before
            if(empty($cached_row['api_cached_at'])){
                $chkClass = $conn->query("SELECT id FROM classes WHERE teacher_code='$u_esc' LIMIT 1");
                if(!$chkClass || $chkClass->num_rows === 0){
                    autoSyncTeacherClasses($conn, $cached_row['user_code']);
                    $conn->query("UPDATE users SET api_cached_at=NOW() WHERE user_code='$u_esc'");
                }
            }
        }

        $_SESSION['user'] = $session;
        echo json_encode($session);
        exit;
    }
}

// ── Step 2: Try TechnoPal Live Login API ───────────────────────────────────
$api_data = callTechnoPal($username, $password, $callback, $requestId);
$api_ok   = isApiSuccess($api_data);

// ── Step 3: API success — update DB and log in ───────────────────────────
if($api_ok){
    if(!empty($api_data['student']) && is_array($api_data['student'])){
        $api_data = array_merge($api_data['student'], $api_data);
    }
    if(empty($api_data['user_code'])) $api_data['user_code'] = $username;

    $uc  = $conn->real_escape_string($api_data['user_code']);
    $fn  = $conn->real_escape_string($api_data['first_name']          ?? '');
    $mn  = $conn->real_escape_string($api_data['middle_name']         ?? '');
    $ln  = $conn->real_escape_string($api_data['last_name']           ?? '');
    $em  = $conn->real_escape_string($api_data['email_address']       ?? '');
    $cp  = $conn->real_escape_string($api_data['cp_number']           ?? '');
    $ad  = $conn->real_escape_string($api_data['address']             ?? '');
    $gn  = $conn->real_escape_string($api_data['gender']              ?? '');
    $yl  = intval($api_data['year_level']                             ?? 0);
    $sec = $conn->real_escape_string($api_data['section']             ?? '');
    $pc  = $conn->real_escape_string($api_data['program_code']        ?? '');
    $pd  = $conn->real_escape_string($api_data['program_description'] ?? '');
    $rf  = $conn->real_escape_string($api_data['rfid']                ?? '');
    $ug  = normalizeRole($api_data['user_group'] ?? '');
    if(($ug === 'STUDENT' || empty($api_data['user_group'])) && checkTechnoPalFaculty($api_data['user_code'])){
        $ug = 'TEACHER';
    }
    $uge = $conn->real_escape_string($ug);
    $pw  = $conn->real_escape_string(password_hash($password, PASSWORD_DEFAULT));
    $now = date('Y-m-d H:i:s');

    $conn->query("INSERT INTO users
        (user_code,password_hash,first_name,middle_name,last_name,email_address,
         cp_number,address,gender,year_level,section,program_code,program_description,
         rfid,user_group,is_active,last_login,api_cached_at,admin_override)
        VALUES ('$uc','$pw','$fn','$mn','$ln','$em','$cp','$ad','$gn',
                $yl,'$sec','$pc','$pd','$rf','$uge',1,'$now','$now',0)
        ON DUPLICATE KEY UPDATE
            password_hash='$pw', first_name='$fn', middle_name='$mn', last_name='$ln',
            email_address='$em', cp_number='$cp', address='$ad', gender='$gn',
            year_level=IF(admin_override=1, year_level, $yl),
            section=IF(admin_override=1, section, '$sec'),
            program_code='$pc', program_description='$pd', rfid='$rf',
            last_login='$now', api_cached_at='$now',
            user_group=IF(user_group IN ('SUPERADMIN','ADMIN'), user_group, '$uge')");

    // Check is_active
    $ac = $conn->query("SELECT is_active FROM users WHERE user_code='$uc' LIMIT 1");
    if($ac && $ac->num_rows > 0 && !(bool)$ac->fetch_assoc()['is_active']){
        echo json_encode(['is_valid'=>false,'err_msg'=>'ACCOUNT_DISABLED']); exit;
    }

    $session = buildSession($conn, $api_data['user_code'], $ug, buildDataFromRow(array_merge(
        ['user_code'=>$api_data['user_code'],'rfid'=>$api_data['rfid']??''],
        $api_data,
        ['year_level'=>$yl]
    )));

    if($session['user_group'] === 'STUDENT' && empty($session['graduated_at'])){
        autoEnrollStudent($conn, $session['user_code'], $session['program_code'], $session['year_level'], $session['section']);
    } elseif(in_array($session['user_group'], ['TEACHER', 'ADMIN'])){
        // Only run sync on login if teacher/admin has no classes at all (classes can be synced anytime via portal sync)
        $chkClass = $conn->query("SELECT id FROM classes WHERE teacher_code='$uc' LIMIT 1");
        if(!$chkClass || $chkClass->num_rows === 0){
            autoSyncTeacherClasses($conn, $session['user_code']);
        }
    }

    $_SESSION['user'] = $session;
    echo json_encode($session);
    exit;
}

// ── Step 4: TechnoPal Faculty Verification & Auto-Provisioning ────────────
$targetTeacher = !empty($cleanUser) ? $cleanUser : $username;
if(checkTechnoPalFaculty($targetTeacher) || checkTechnoPalFaculty($username)){
    $tc = checkTechnoPalFaculty($targetTeacher) ? $targetTeacher : $username;
    $tc_esc  = $conn->real_escape_string($tc);
    $pw_new  = $conn->real_escape_string(password_hash($password, PASSWORD_DEFAULT));
    $now_new = date('Y-m-d H:i:s');
    
    $conn->query("INSERT INTO users 
        (user_code, password_hash, user_group, is_active, last_login, api_cached_at)
        VALUES ('$tc_esc', '$pw_new', 'TEACHER', 1, '$now_new', '$now_new')
        ON DUPLICATE KEY UPDATE 
            password_hash = '$pw_new', 
            last_login = '$now_new',
            is_active = 1,
            user_group = IF(user_group IN ('SUPERADMIN','ADMIN'), user_group, 'TEACHER')");

    // Auto-sync their assigned subject schedules & student rosters
    autoSyncTeacherClasses($conn, $tc);

    $qUser = $conn->query("SELECT * FROM users WHERE user_code='$tc_esc' LIMIT 1");
    $uRow = ($qUser && $qUser->num_rows > 0) ? $qUser->fetch_assoc() : ['user_code'=>$tc];
    
    $session = buildSession($conn, $tc, 'TEACHER', buildDataFromRow($uRow));
    $_SESSION['user'] = $session;
    echo json_encode($session);
    exit;
}

// ── Step 5: TechnoPal Student ID Auto-Provisioning ───────────────────────
$targetStudent = !empty($cleanUser) ? $cleanUser : $username;
if(preg_match('/^\d{7,12}$/', $targetStudent)){
    $st_esc  = $conn->real_escape_string($targetStudent);
    $pw_new  = $conn->real_escape_string(password_hash($password, PASSWORD_DEFAULT));
    $now_new = date('Y-m-d H:i:s');
    
    $conn->query("INSERT IGNORE INTO users 
        (user_code, password_hash, user_group, is_active, last_login, api_cached_at)
        VALUES ('$st_esc', '$pw_new', 'STUDENT', 1, '$now_new', '$now_new')");
    
    $qUser = $conn->query("SELECT * FROM users WHERE user_code='$st_esc' LIMIT 1");
    $uRow = ($qUser && $qUser->num_rows > 0) ? $qUser->fetch_assoc() : ['user_code'=>$targetStudent];
    
    $session = buildSession($conn, $targetStudent, 'STUDENT', buildDataFromRow($uRow));
    if(!empty($session['program_code']) && empty($session['graduated_at'])){
        autoEnrollStudent($conn, $session['user_code'], $session['program_code'], $session['year_level'], $session['section']);
    }
    $_SESSION['user'] = $session;
    echo json_encode($session);
    exit;
}

// ── Step 6: Invalid Credentials ───────────────────────────────────────────
echo json_encode(['is_valid'=>false,'err_msg'=>'INVALID_CREDENTIALS']);
