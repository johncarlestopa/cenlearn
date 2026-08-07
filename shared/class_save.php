<?php
session_start();
include '../includes/conn.php';
header('Content-Type: application/json');

if(empty($_SESSION['user'])){
    echo json_encode(['success'=>false,'msg'=>'Not logged in']);
    exit;
}

$user   = $_SESSION['user'];
$action = $_POST['action'] ?? '';

// ── Create Class ──────────────────────────────────────────────────────────
if($action === 'create'){
    $subject      = trim($_POST['subject']      ?? '');
    $subject_code = trim($_POST['subject_code'] ?? '');
    $course       = trim($_POST['course']       ?? '');
    $section      = trim($_POST['section']      ?? '');
    $year_level   = intval($_POST['year_level'] ?? 0);
    $program_code = trim($_POST['program_code'] ?? '');

    // Schedule fields
    $schedule_json       = trim($_POST['schedule_json'] ?? '');
    $schedule_room       = trim($_POST['schedule_room'] ?? '');

    $creation_type    = trim($_POST['creation_type'] ?? 'standard');
    $master_list_text = trim($_POST['master_list_text'] ?? '');

    // Helper function to strip gmail/email addresses and section markers from student names
    if (!function_exists('cleanStudentNameField')) {
        function cleanStudentNameField($str) {
            if (empty($str)) return '';
            // Strip email addresses (e.g. Jaypeeablaza29@Gmail.com or anything containing @)
            $str = preg_replace('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/i', '', $str);
            $str = preg_replace('/\b\S+@\S*\b/i', '', $str);

            // Strip section indicators (Is-3, Is-, IS-3, BSIS-3, Section 3, etc.)
            $str = preg_replace('/\b(?:BSIS|BSIT|BEED|BSED|BSCRIM|ARTS|BSOA|ACT|BLIS|BTVTED|BSNE|CS|IT)[-\s]?\d?[-\s]?[A-Z0-9]*\b/i', '', $str);
            $str = preg_replace('/\bIS[-\s]?\d*[-A-Z0-9]*\b/i', '', $str);
            $str = preg_replace('/\bIs-?\d*[-A-Z0-9]*\b/i', '', $str);
            $str = preg_replace('/\bSec(?:tion)?[-\s]?[A-Z0-9]+\b/i', '', $str);
            $str = preg_replace('/\bYr(?:ear)?[-\s]?\d+\b/i', '', $str);
            $str = preg_replace('/\bIs-?\b/i', '', $str);
            $str = preg_replace('/\bI\b$/i', '', $str);

            // Remove remaining non-letter trailing artifacts like standalone dashes or commas
            return trim(preg_replace('/\s+/', ' ', $str), " \t\n\r\0\x0B,-");
        }
    }

    // Smart Master List Parsing
    $master_student_records = []; // Stores array of ['user_code', 'first_name', 'last_name', 'cp_number']
    if ($creation_type === 'masterlist') {
        if (isset($_FILES['master_list_file']) && $_FILES['master_list_file']['error'] === UPLOAD_ERR_OK) {
            $fileContent = @file_get_contents($_FILES['master_list_file']['tmp_name']);
            if ($fileContent) {
                $master_list_text .= "\n" . $fileContent;
            }
        }

        // Self-heal any existing student records in DB that contain email or section markers in first_name or last_name
        $corruptedUsers = $conn->query("SELECT id, user_code, first_name, last_name FROM users WHERE user_group='STUDENT' AND (first_name LIKE '%@%' OR last_name LIKE '%@%' OR first_name REGEXP 'IS-[0-9]' OR last_name REGEXP 'IS-[0-9]' OR first_name LIKE '%Is-%' OR last_name LIKE '%Is-%')");
        if ($corruptedUsers && $corruptedUsers->num_rows > 0) {
            while ($uRow = $corruptedUsers->fetch_assoc()) {
                $uid   = (int)$uRow['id'];
                $cleanFn = cleanStudentNameField($uRow['first_name']);
                $cleanLn = cleanStudentNameField($uRow['last_name']);
                if (!empty($cleanFn) || !empty($cleanLn)) {
                    $fnEsc = $conn->real_escape_string($cleanFn);
                    $lnEsc = $conn->real_escape_string($cleanLn);
                    $conn->query("UPDATE users SET first_name='$fnEsc', last_name='$lnEsc' WHERE id=$uid");
                }
            }
        }

        $lines = preg_split('/\r\n|\r|\n/', $master_list_text);
        foreach ($lines as $line) {
            $rawLine = trim($line);
            if (empty($rawLine)) continue;

            // Skip table header rows
            if (preg_match('/(student\s*id|user\s*code|student\s*name|last\s*name|first\s*name|mobile\s*number|course|section|year\s*level|email|gmail)/i', $rawLine)) {
                continue;
            }

            $user_code  = '';
            $first_name = '';
            $last_name  = '';
            $cp_number  = '';
            $workLine   = $rawLine;

            // 1. Extract phone number if present (+639... or 09...)
            if (preg_match('/(?:\+639|09)\d{9}\b/', $workLine, $mPhone)) {
                $cp_number = $mPhone[0];
                $workLine = str_replace($mPhone[0], ' ', $workLine);
            }

            // 2. Extract and STRIP Email / Gmail addresses so they never enter the student's name
            if (preg_match_all('/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/i', $workLine, $mEmails)) {
                foreach ($mEmails[0] as $em) {
                    $workLine = str_replace($em, ' ', $workLine);
                }
            }
            $workLine = preg_replace('/\b\S+@\S*\b/i', ' ', $workLine);

            // 3. Extract Student ID (6 to 15 digit number like 2023119494)
            if (preg_match('/\b\d{6,15}\b/', $workLine, $mCode)) {
                $user_code = strtoupper($mCode[0]);
                $workLine = preg_replace('/\b' . preg_quote($mCode[0], '/') . '\b/', ' ', $workLine);
            }

            // 4. Extract and STRIP Section & Course indicators (e.g. Is-3, IS-3, BSIS-3, Section A, Yr 3, Is-, Is)
            $secPatterns = [
                '/\b(?:BSIS|BSIT|BEED|BSED|BSCRIM|ARTS|BSOA|ACT|BLIS|BTVTED|BSNE|CS|IT)[-\s]?\d?[-\s]?[A-Z0-9]*\b/i',
                '/\bIS[-\s]?\d*[-A-Z0-9]*\b/i',
                '/\bIs-?\d*[-A-Z0-9]*\b/i',
                '/\bSec(?:tion)?[-\s]?[A-Z0-9]+\b/i',
                '/\bYr(?:ear)?[-\s]?\d+\b/i',
                '/\b\d{1,2}[-A-Z]\b/i',
                '/\bI\b$/i'
            ];
            foreach ($secPatterns as $pat) {
                $workLine = preg_replace($pat, ' ', $workLine);
            }

            // 5. Remove row index numbers at beginning of line (e.g. "1.", "10.", "1 ", "1)")
            $workLine = preg_replace('/^\s*#?\d{1,3}[\.\)\-]?\s+/', ' ', $workLine);

            // 6. Clean up remaining characters
            $workLine = trim(preg_replace('/\s+/', ' ', $workLine));
            $workLine = trim($workLine, " \t\n\r\0\x0B,-");

            if (empty($workLine)) continue;

            // 7. Parse Name fields (Last Name, First Name)
            if (strpos($workLine, ',') !== false) {
                [$ln, $fn] = explode(',', $workLine, 2) + ['', ''];
                $last_name  = trim($ln);
                $first_name = trim($fn);
            } else {
                $nParts = preg_split('/\s+/', $workLine);
                if (count($nParts) >= 2) {
                    $last_name  = array_shift($nParts);
                    $first_name = implode(' ', $nParts);
                } else {
                    $last_name  = $workLine;
                    $first_name = '';
                }
            }

            // Sanitize first_name and last_name with cleanStudentNameField
            $last_name  = cleanStudentNameField($last_name);
            $first_name = cleanStudentNameField($first_name);

            if ($last_name)  $last_name  = mb_convert_case($last_name, MB_CASE_TITLE, "UTF-8");
            if ($first_name) $first_name = mb_convert_case($first_name, MB_CASE_TITLE, "UTF-8");

            if (empty($last_name) && empty($first_name)) continue;

            // 8. Resolve Student Record from Database or TechnoPal API
            $matchedUser = null;

            if (!empty($user_code)) {
                $ucEsc = $conn->real_escape_string($user_code);
                $q = $conn->query("SELECT user_code, first_name, last_name FROM users WHERE user_code='$ucEsc' LIMIT 1");
                if ($q && $q->num_rows > 0) {
                    $matchedUser = $q->fetch_assoc();
                    $cleanFn = cleanStudentNameField($matchedUser['first_name']);
                    $cleanLn = cleanStudentNameField($matchedUser['last_name']);
                    if ($cleanFn !== $matchedUser['first_name'] || $cleanLn !== $matchedUser['last_name']) {
                        $matchedUser['first_name'] = $cleanFn ?: $first_name;
                        $matchedUser['last_name']  = $cleanLn ?: $last_name;
                        $fnEsc = $conn->real_escape_string($matchedUser['first_name']);
                        $lnEsc = $conn->real_escape_string($matchedUser['last_name']);
                        $conn->query("UPDATE users SET first_name='$fnEsc', last_name='$lnEsc' WHERE user_code='$ucEsc'");
                    }
                }
            }

            if (!$matchedUser && (!empty($last_name) || !empty($first_name))) {
                $lnEsc = $conn->real_escape_string($last_name);
                $fnEsc = $conn->real_escape_string($first_name);
                $where = [];
                if ($lnEsc) $where[] = "UPPER(last_name) = UPPER('$lnEsc')";
                if ($fnEsc) $where[] = "UPPER(first_name) = UPPER('$fnEsc')";
                if (!empty($where)) {
                    $q = $conn->query("SELECT user_code, first_name, last_name FROM users WHERE " . implode(' AND ', $where) . " LIMIT 1");
                    if ($q && $q->num_rows > 0) {
                        $matchedUser = $q->fetch_assoc();
                    }
                }
            }

            // Fetch student name from TechnoPal API if name is empty
            if ((!$matchedUser || empty($matchedUser['first_name'])) && !empty($user_code)) {
                $ch = curl_init('https://web.bagocitycollege.com/BCCWeb/TPLoginAPI');
                curl_setopt_array($ch, [
                    CURLOPT_POST           => true,
                    CURLOPT_POSTFIELDS     => http_build_query(['txtUserName' => $user_code, 'txtPassword' => '']),
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_SSL_VERIFYPEER => false,
                    CURLOPT_SSL_VERIFYHOST => false,
                    CURLOPT_CONNECTTIMEOUT => 3,
                    CURLOPT_TIMEOUT        => 4,
                ]);
                $tpRaw = curl_exec($ch);
                curl_close($ch);
                if ($tpRaw) {
                    $tpData = json_decode(trim($tpRaw), true);
                    if (!empty($tpData['first_name']) || !empty($tpData['last_name'])) {
                        $first_name = mb_convert_case(cleanStudentNameField(trim($tpData['first_name'] ?? $first_name)), MB_CASE_TITLE, "UTF-8");
                        $last_name  = mb_convert_case(cleanStudentNameField(trim($tpData['last_name']  ?? $last_name)),  MB_CASE_TITLE, "UTF-8");
                    }
                }
            }

            if ($matchedUser && !empty($matchedUser['first_name'])) {
                $master_student_records[$matchedUser['user_code']] = $matchedUser;
            } else {
                if (empty($user_code)) {
                    $user_code = strtoupper(preg_replace('/[^A-Z0-9]/i', '', $last_name . ($first_name ? '_' . $first_name : '')));
                    if (empty($user_code)) {
                        $user_code = 'STU_' . rand(10000, 99999);
                    }
                }

                $master_student_records[$user_code] = [
                    'user_code'  => $user_code,
                    'first_name' => $first_name,
                    'last_name'  => $last_name,
                    'cp_number'  => $cp_number
                ];
            }
        }
    }

    // Auto-detect Year Level from text if masterlist text contains year indicators
    if ($creation_type === 'masterlist') {
        if (preg_match('/(?:3rd|year\s*3|3\-?[a-z]|BSIS\s*3|BSCRIM\s*3|BEED\s*3|BSED\s*3)/i', $master_list_text)) {
            if (!$year_level || $year_level == 1) $year_level = 3;
        } elseif (preg_match('/(?:2nd|year\s*2|2\-?[a-z]|BSIS\s*2|BSCRIM\s*2|BEED\s*2|BSED\s*2)/i', $master_list_text)) {
            if (!$year_level || $year_level == 1) $year_level = 2;
        } elseif (preg_match('/(?:4th|year\s*4|4\-?[a-z]|BSIS\s*4|BSCRIM\s*4|BEED\s*4|BSED\s*4)/i', $master_list_text)) {
            if (!$year_level || $year_level == 1) $year_level = 4;
        }
    }

    if(!$subject){ echo json_encode(['success'=>false,'msg'=>'Subject is required']); exit; }
    if(!$program_code){ echo json_encode(['success'=>false,'msg'=>'Program is required']); exit; }
    if(!$year_level){ echo json_encode(['success'=>false,'msg'=>'Year level is required']); exit; }

    if($creation_type !== 'masterlist') {
        if(!$section){ echo json_encode(['success'=>false,'msg'=>'Section is required']); exit; }
    } else {
        if(!$section) $section = 'A';
    }


    $sec_parts = explode(',', $section);
    $autoEnrolledTotal = 0;
    $created_codes = [];

    // Ensure schedule columns exist (auto-migrate)
    safeAddColumns($conn, 'classes', [
        'schedule_json' => 'text DEFAULT NULL',
        'schedule_room' => 'varchar(50) DEFAULT NULL'
    ]);

    // Auto-create confirmations table if needed
    $conn->query("CREATE TABLE IF NOT EXISTS `class_confirmations` (
      `id` int(11) NOT NULL AUTO_INCREMENT,
      `class_id` int(11) NOT NULL,
      `student_code` varchar(50) NOT NULL,
      `status` enum('pending','accepted','declined') NOT NULL DEFAULT 'pending',
      `responded_at` datetime DEFAULT NULL,
      `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (`id`),
      UNIQUE KEY `class_student` (`class_id`,`student_code`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    foreach ($sec_parts as $sec_part) {
        $sec_part = trim($sec_part);
        if ($sec_part === '') continue;

        $tc   = $conn->real_escape_string($user['user_code']);
        $sb   = $conn->real_escape_string($subject);
        $sc   = $conn->real_escape_string($sec_part);
        $yl_val = $year_level > 0 ? $year_level : 0;
        $pc   = $conn->real_escape_string($program_code);

        // Fetch official Subject Code from Manage Subject catalog if not explicitly sent
        if (empty($subject_code)) {
            $managedSubjQ = $conn->query("
                SELECT class_code FROM classes 
                WHERE (UPPER(TRIM(class_name)) = UPPER(TRIM('$sb')) OR UPPER(TRIM(subject)) = UPPER(TRIM('$sb'))) 
                  AND teacher_code = '$tc' 
                  AND is_subject_only = 1 
                LIMIT 1
            ");
            if ($managedSubjQ && $managedSubjQ->num_rows > 0) {
                $subject_code = trim($managedSubjQ->fetch_assoc()['class_code']);
            }
        }

        // Check if class with same subject name, program, year level, and section already exists
        $dupCheck = $conn->query("
            SELECT c.class_code, 
                   COALESCE(
                     (SELECT class_code FROM classes s WHERE (s.class_name = c.class_name OR s.subject = c.class_name) AND s.teacher_code = c.teacher_code AND s.is_subject_only = 1 LIMIT 1),
                     c.class_code
                   ) AS subject_code
            FROM classes c
            WHERE UPPER(TRIM(c.class_name)) = UPPER(TRIM('$sb'))
              AND UPPER(TRIM(c.program_code)) = UPPER(TRIM('$pc'))
              AND c.year_level = $yl_val
              AND UPPER(TRIM(c.section)) = UPPER(TRIM('$sc'))
              AND (c.is_archived = 0 OR c.is_archived IS NULL)
            LIMIT 1
        ");

        if ($dupCheck && $dupCheck->num_rows > 0) {
            $existingRow = $dupCheck->fetch_assoc();
            $displaySubjCode = !empty($subject_code) ? $subject_code : (!empty($existingRow['subject_code']) ? $existingRow['subject_code'] : $existingRow['class_code']);
            echo json_encode([
                'success' => false,
                'msg'     => "A class for '$subject' already exists for $program_code Year $year_level Sec $sec_part (Subject Code: {$displaySubjCode}). Creation blocked because this section and year level already has this class."
            ]);
            exit;
        }

        // Base subject code from Manage Subject
        $baseCode = !empty($subject_code) ? $subject_code : strtoupper(preg_replace('/[^A-Z0-9]/i', '', substr($sb, 0, 8)));
        $code = $baseCode;

        // Ensure unique class_code in database to prevent UNIQUE constraint error on live server
        $cEsc = $conn->real_escape_string($code);
        $ck = $conn->query("SELECT id FROM classes WHERE class_code='$cEsc' LIMIT 1");
        if ($ck && $ck->num_rows > 0) {
            $code = $baseCode . '-' . strtoupper($sc);
            $counter = 1;
            while (true) {
                $cEsc2 = $conn->real_escape_string($code);
                $ck2 = $conn->query("SELECT id FROM classes WHERE class_code='$cEsc2' LIMIT 1");
                if (!$ck2 || $ck2->num_rows === 0) {
                    break;
                }
                $code = $baseCode . '-' . strtoupper($sc ?: 'SEC') . '-' . $counter;
                $counter++;
            }
        }

        $cr   = $conn->real_escape_string($course);
        $yl   = $year_level > 0 ? $year_level : 'NULL';
        $sjson = $conn->real_escape_string($schedule_json);
        $srm  = $conn->real_escape_string($schedule_room);

        $codeEsc = $conn->real_escape_string($code);
        $insRes = @$conn->query("INSERT INTO classes (class_code,class_name,subject,section,year_level,program_code,teacher_code,schedule_json,schedule_room)
                      VALUES ('$codeEsc','$sb','$cr','$sc',".($yl==='NULL'?'NULL':$yl).",'$pc','$tc','$sjson','$srm')");

        if (!$insRes) {
            // Fallback for duplicate key error on live server: append random unique suffix and retry
            $codeEsc = $conn->real_escape_string($baseCode . '-' . strtoupper($sc) . '-' . substr(md5(uniqid()), 0, 4));
            $insRes = $conn->query("INSERT INTO classes (class_code,class_name,subject,section,year_level,program_code,teacher_code,schedule_json,schedule_room)
                          VALUES ('$codeEsc','$sb','$cr','$sc',".($yl==='NULL'?'NULL':$yl).",'$pc','$tc','$sjson','$srm')");
        }

        if(!$insRes) {
            echo json_encode(['success'=>false, 'msg'=>'Failed to create class: ' . $conn->error]);
            exit;
        }
        $class_id = $conn->insert_id;

        // Auto-add teacher as member
        $conn->query("INSERT IGNORE INTO class_members (class_id,user_code) VALUES ($class_id,'$tc')");

        // Auto-enroll students
        $autoEnrolled = 0;
        if ($creation_type === 'masterlist' && !empty($master_student_records)) {
            $memVals = [];
            $confVals = [];
            foreach ($master_student_records as $mRec) {
                $sc2 = $conn->real_escape_string($mRec['user_code']);
                if ($sc2 === $tc) continue;

                $fnEsc = $conn->real_escape_string($mRec['first_name'] ?? '');
                $lnEsc = $conn->real_escape_string($mRec['last_name'] ?? '');
                $cpEsc = $conn->real_escape_string($mRec['cp_number'] ?? '');

                // Ensure user account exists with proper first_name and last_name!
                $userCheck = $conn->query("SELECT id, first_name, last_name FROM users WHERE user_code='$sc2' LIMIT 1");
                if (!$userCheck || $userCheck->num_rows === 0) {
                    $conn->query("INSERT IGNORE INTO users (user_code, first_name, last_name, cp_number, user_group, program_code, year_level, section, is_active)
                                  VALUES ('$sc2', '$fnEsc', '$lnEsc', '$cpEsc', 'STUDENT', '$pc', ".($yl==='NULL'?0:$yl).", '$sc', 1)");
                } else {
                    $existing = $userCheck->fetch_assoc();
                    $exFn = $existing['first_name'] ?? '';
                    $exLn = $existing['last_name'] ?? '';
                    // Update user record if existing name is empty OR contains gmail/email or section markers
                    if (empty($exFn) || empty($exLn) || strpos($exFn, '@') !== false || strpos($exLn, '@') !== false || preg_match('/\bIS-?\d*\b/i', $exFn) || preg_match('/\bIS-?\d*\b/i', $exLn) || preg_match('/\bIs-?\b/i', $exFn) || preg_match('/\bIs-?\b/i', $exLn)) {
                        $conn->query("UPDATE users SET first_name='$fnEsc', last_name='$lnEsc' WHERE user_code='$sc2'");
                    }
                }

                $memVals[]  = "($class_id,'$sc2')";
                $confVals[] = "($class_id,'$sc2','accepted')";
                $autoEnrolled++;
            }

            if (!empty($memVals)) {
                $conn->query("INSERT IGNORE INTO class_members (class_id,user_code) VALUES " . implode(',', $memVals));
                $conn->query("INSERT INTO class_confirmations (class_id,student_code,status,responded_at) VALUES " . implode(',', $confVals) . " ON DUPLICATE KEY UPDATE status='accepted', responded_at=NOW()");
            }
        } elseif ($program_code || $year_level > 0 || $sec_part) {
            $where = ["user_group='STUDENT'", "user_code != '$tc'", "(graduated_at IS NULL OR graduated_at = '')", "is_active = 1"];
            if($program_code) $where[] = "UPPER(program_code) = '".strtoupper($conn->real_escape_string($program_code))."'";
            if($year_level > 0) $where[] = "year_level = $year_level";
            if($sec_part) $where[] = "UPPER(section) = '".strtoupper($conn->real_escape_string($sec_part))."'";

            $students = $conn->query("SELECT user_code FROM users WHERE ".implode(' AND ', $where));

            $memVals = [];
            $confVals = [];
            if($students){
                while($s = $students->fetch_assoc()){
                    $sc2 = $conn->real_escape_string($s['user_code']);
                    $memVals[] = "($class_id,'$sc2')";
                    $confVals[] = "($class_id,'$sc2','pending')";
                    $autoEnrolled++;
                }

                if(!empty($memVals)){
                    $conn->query("INSERT IGNORE INTO class_members (class_id,user_code) VALUES " . implode(',', $memVals));
                    $conn->query("INSERT IGNORE INTO class_confirmations (class_id,student_code,status) VALUES " . implode(',', $confVals));
                }
            }
        }
        $autoEnrolledTotal += $autoEnrolled;
        $created_codes[] = $code;
    }

    echo json_encode([
        'success' => true,
        'class_code' => implode(', ', $created_codes),
        'class_name' => $subject,
        'auto_enrolled' => $autoEnrolledTotal
    ]);
    exit;
}

// ── Join Class ────────────────────────────────────────────────────────────
if($action === 'join'){
    $code = strtoupper(trim($_POST['class_code'] ?? ''));
    $uc   = $conn->real_escape_string($user['user_code']);

    if(!$code){ echo json_encode(['success'=>false,'msg'=>'Class code is required']); exit; }

    $q = $conn->query("SELECT * FROM classes WHERE class_code='$code'");
    if($q->num_rows === 0){ echo json_encode(['success'=>false,'msg'=>'Class not found. Check the code and try again.']); exit; }

    $class = $q->fetch_assoc();
    $cid   = $class['id'];

    // Already joined?
    $check = $conn->query("SELECT id FROM class_members WHERE class_id=$cid AND user_code='$uc'");
    if($check->num_rows > 0){ echo json_encode(['success'=>false,'msg'=>'You have already joined this class.']); exit; }

    // ── Enrollment restriction: match program_code, year_level, section ──
    $role = strtoupper($user['user_group']);
    if($role === 'STUDENT'){
        $errors = [];

        // Check program_code (course)
        if(!empty($class['program_code'])){
            $student_program = strtoupper(trim($user['program_code'] ?? ''));
            $class_program   = strtoupper(trim($class['program_code']));
            if($student_program !== $class_program){
                $errors[] = 'Course/Program (<b>'.$class_program.'</b>)';
            }
        }

        // Check year_level
        if(!empty($class['year_level'])){
            $student_year = intval($user['year_level'] ?? 0);
            $class_year   = intval($class['year_level']);
            if($student_year !== $class_year){
                $errors[] = 'Year Level (<b>Year '.$class_year.'</b>)';
            }
        }

        // Check section
        if(!empty($class['section'])){
            $student_section = strtoupper(trim($user['section'] ?? ''));
            $class_section   = strtoupper(trim($class['section']));
            if($student_section !== $class_section){
                $errors[] = 'Section (<b>'.$class_section.'</b>)';
            }
        }

        if(!empty($errors)){
            $mismatch = implode(', ', $errors);
            echo json_encode([
                'success' => false,
                'msg'     => 'You are not eligible to join this class. Your profile does not match the required: '.$mismatch.'.'
            ]);
            exit;
        }
    }

    $conn->query("INSERT INTO class_members (class_id,user_code) VALUES ($cid,'$uc')");

    // Auto-create confirmations table if needed
    $conn->query("CREATE TABLE IF NOT EXISTS `class_confirmations` (
      `id` int(11) NOT NULL AUTO_INCREMENT,
      `class_id` int(11) NOT NULL,
      `student_code` varchar(50) NOT NULL,
      `status` enum('pending','accepted','declined') NOT NULL DEFAULT 'pending',
      `responded_at` datetime DEFAULT NULL,
      `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (`id`),
      UNIQUE KEY `class_student` (`class_id`,`student_code`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Students who join by code are auto-accepted (they chose to join)
    if(strtoupper($user['user_group']) === 'STUDENT'){
        $conn->query("INSERT IGNORE INTO class_confirmations (class_id,student_code,status,responded_at)
                      VALUES ($cid,'$uc','accepted',NOW())");
    }

    echo json_encode(['success'=>true,'class_name'=>$class['class_name'],'class_code'=>$code]);
    exit;
}

// ── Join by ID (no code needed — student matches class restrictions) ──────
if($action === 'join_by_id'){
    $class_id = intval($_POST['class_id'] ?? 0);
    $uc       = $conn->real_escape_string($user['user_code']);
    $role     = strtoupper($user['user_group'] ?? '');

    if(!$class_id || $role !== 'STUDENT'){
        echo json_encode(['success'=>false,'msg'=>'Invalid request']); exit;
    }

    $q = $conn->query("SELECT * FROM classes WHERE id=$class_id");
    if($q->num_rows === 0){ echo json_encode(['success'=>false,'msg'=>'Class not found']); exit; }
    $class = $q->fetch_assoc();

    // Already joined?
    $chk = $conn->query("SELECT id FROM class_members WHERE class_id=$class_id AND user_code='$uc'");
    if($chk->num_rows > 0){ echo json_encode(['success'=>false,'msg'=>'Already enrolled']); exit; }

    // Re-verify the student still matches restrictions
    $errors = [];
    if(!empty($class['program_code'])){
        if(strtoupper(trim($user['program_code'] ?? '')) !== strtoupper(trim($class['program_code'])))
            $errors[] = 'program';
    }
    if(!empty($class['year_level'])){
        if(intval($user['year_level'] ?? 0) !== intval($class['year_level']))
            $errors[] = 'year level';
    }
    if(!empty($class['section'])){
        if(strtoupper(trim($user['section'] ?? '')) !== strtoupper(trim($class['section'])))
            $errors[] = 'section';
    }
    if(!empty($errors)){
        echo json_encode(['success'=>false,'msg'=>'Your profile no longer matches this class.']); exit;
    }

    $conn->query("INSERT IGNORE INTO class_members (class_id,user_code) VALUES ($class_id,'$uc')");

    // Auto-create confirmations table if needed
    $conn->query("CREATE TABLE IF NOT EXISTS `class_confirmations` (
      `id` int(11) NOT NULL AUTO_INCREMENT,
      `class_id` int(11) NOT NULL,
      `student_code` varchar(50) NOT NULL,
      `status` enum('pending','accepted','declined') NOT NULL DEFAULT 'pending',
      `responded_at` datetime DEFAULT NULL,
      `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (`id`),
      UNIQUE KEY `class_student` (`class_id`,`student_code`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Students who join via the Available section are auto-accepted (they chose to join)
    $conn->query("INSERT IGNORE INTO class_confirmations (class_id,student_code,status,responded_at)
                  VALUES ($class_id,'$uc','accepted',NOW())");

    echo json_encode(['success'=>true,'class_name'=>$class['class_name']]);
    exit;
}

// ── Leave Class (Student or Teacher) ──────────────────────────────────────
if($action === 'leave_class'){
    $class_id = intval($_POST['class_id'] ?? 0);
    $uc       = $conn->real_escape_string($user['user_code']);
    $role     = strtoupper($user['user_group'] ?? '');

    if(!$class_id){
        echo json_encode(['success'=>false,'msg'=>'Missing class_id']); exit;
    }

    $q = $conn->query("SELECT * FROM classes WHERE id=$class_id");
    if(!$q || $q->num_rows === 0){ echo json_encode(['success'=>false,'msg'=>'Class not found']); exit; }
    $class = $q->fetch_assoc();

    // If student: unenroll student from class
    if($role === 'STUDENT'){
        $conn->query("DELETE FROM class_members WHERE class_id=$class_id AND user_code='$uc'");
        $conn->query("DELETE FROM class_confirmations WHERE class_id=$class_id AND student_code='$uc'");
        echo json_encode(['success'=>true, 'msg'=>'You have left the class successfully.']);
        exit;
    }

    // If teacher: unassign teacher from class
    if(in_array($role, ['TEACHER', 'FACULTY', 'INSTRUCTOR'])){
        $conn->query("DELETE FROM class_members WHERE class_id=$class_id AND user_code='$uc'");
        echo json_encode(['success'=>true, 'msg'=>'You have left the class.']);
        exit;
    }

    echo json_encode(['success'=>false, 'msg'=>'Unauthorized']);
    exit;
}

echo json_encode(['success'=>false,'msg'=>'Invalid action']);
?>
