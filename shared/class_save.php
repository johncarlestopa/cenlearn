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
    $course       = trim($_POST['course']       ?? '');
    $section      = trim($_POST['section']      ?? '');
    $year_level   = intval($_POST['year_level'] ?? 0);
    $program_code = trim($_POST['program_code'] ?? '');

    // Schedule fields
    $schedule_json       = trim($_POST['schedule_json'] ?? '');
    $schedule_room       = trim($_POST['schedule_room'] ?? '');

    if(!$subject){ echo json_encode(['success'=>false,'msg'=>'Subject is required']); exit; }
    if(!$program_code){ echo json_encode(['success'=>false,'msg'=>'Program is required']); exit; }
    if(!$year_level){ echo json_encode(['success'=>false,'msg'=>'Year level is required']); exit; }
    if(!$section){ echo json_encode(['success'=>false,'msg'=>'Section is required']); exit; }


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

        // Always generate a unique 6-character class code to satisfy UNIQUE constraint
        do {
            $code  = strtoupper(substr(md5(uniqid(mt_rand(), true)), 0, 6));
            $check = $conn->query("SELECT id FROM classes WHERE class_code='$code'");
        } while($check && $check->num_rows > 0);

        $cr   = $conn->real_escape_string($course);
        $sc   = $conn->real_escape_string($sec_part);
        $yl   = $year_level > 0 ? $year_level : 'NULL';
        $pc   = $conn->real_escape_string($program_code);
        $sjson = $conn->real_escape_string($schedule_json);
        $srm  = $conn->real_escape_string($schedule_room);

        $insRes = $conn->query("INSERT INTO classes (class_code,class_name,subject,section,year_level,program_code,teacher_code,schedule_json,schedule_room)
                      VALUES ('$code','$sb','$cr','$sc',".($yl==='NULL'?'NULL':$yl).",'$pc','$tc','$sjson','$srm')");
        if(!$insRes) {
            echo json_encode(['success'=>false, 'msg'=>'Failed to create class: ' . $conn->error]);
            exit;
        }
        $class_id = $conn->insert_id;

        // Auto-add teacher as member
        $conn->query("INSERT IGNORE INTO class_members (class_id,user_code) VALUES ($class_id,'$tc')");

        // Auto-enroll students for this section only (Bulk Batch Insertion for Instant Speed)
        $autoEnrolled = 0;
        if($program_code || $year_level > 0 || $sec_part){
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

echo json_encode(['success'=>false,'msg'=>'Invalid action']);
?>
