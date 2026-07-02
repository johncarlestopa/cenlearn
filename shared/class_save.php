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
    if(!$schedule_json){ echo json_encode(['success'=>false,'msg'=>'Schedule is required']); exit; }
    if(!$schedule_room){ echo json_encode(['success'=>false,'msg'=>'Room / Location is required']); exit; }

    // Validate schedule JSON
    $schedArr = json_decode($schedule_json, true);
    if(!is_array($schedArr) || count($schedArr) === 0){
        echo json_encode(['success'=>false,'msg'=>'At least one day schedule is required']); exit;
    }
    foreach($schedArr as $s){
        if(empty($s['day']) || empty($s['start']) || empty($s['end'])){
            echo json_encode(['success'=>false,'msg'=>'Each day must have a start and end time']); exit;
        }
        if($s['end'] <= $s['start']){
            echo json_encode(['success'=>false,'msg'=>$s['day'].': End time must be after start time']); exit;
        }
    }

    // Generate unique 6-char code
    do {
        $code  = strtoupper(substr(md5(uniqid(mt_rand(), true)), 0, 6));
        $check = $conn->query("SELECT id FROM classes WHERE class_code='$code'");
    } while($check->num_rows > 0);

    $tc   = $conn->real_escape_string($user['user_code']);
    $sb   = $conn->real_escape_string($subject);
    $cr   = $conn->real_escape_string($course);
    $sc   = $conn->real_escape_string($section);
    $yl   = $year_level > 0 ? $year_level : 'NULL';
    $pc   = $conn->real_escape_string($program_code);
    $sjson = $conn->real_escape_string($schedule_json);
    $srm  = $conn->real_escape_string($schedule_room);

    // Ensure schedule columns exist (auto-migrate)
    $conn->query("ALTER TABLE `classes`
        ADD COLUMN IF NOT EXISTS `schedule_json` text         DEFAULT NULL,
        ADD COLUMN IF NOT EXISTS `schedule_room` varchar(50)  DEFAULT NULL");

    $conn->query("INSERT INTO classes (class_code,class_name,subject,section,year_level,program_code,teacher_code,schedule_json,schedule_room)
                  VALUES ('$code','$sb','$cr','$sc',".($yl==='NULL'?'NULL':$yl).",'$pc','$tc','$sjson','$srm')");
    $class_id = $conn->insert_id;

    // Auto-add teacher as member
    $conn->query("INSERT IGNORE INTO class_members (class_id,user_code) VALUES ($class_id,'$tc')");

    // Auto-enroll all matching students
    $autoEnrolled = 0;
    if($program_code || $year_level > 0 || $section){
        $where = ["user_group='STUDENT'", "user_code != '$tc'", "(graduated_at IS NULL OR graduated_at = '')", "is_active = 1"];
        if($program_code) $where[] = "UPPER(program_code) = '".strtoupper($conn->real_escape_string($program_code))."'";
        if($year_level > 0) $where[] = "year_level = $year_level";
        if($section)     $where[] = "UPPER(section) = '".strtoupper($conn->real_escape_string($section))."'";

        $students = $conn->query("SELECT user_code FROM users WHERE ".implode(' AND ', $where));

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

        while($s = $students->fetch_assoc()){
            $sc2 = $conn->real_escape_string($s['user_code']);
            $conn->query("INSERT IGNORE INTO class_members (class_id,user_code) VALUES ($class_id,'$sc2')");
            if($conn->affected_rows > 0){
                $autoEnrolled++;
                // Teacher-created class: auto-accept — student does not need to confirm
                $conn->query("INSERT IGNORE INTO class_confirmations (class_id,student_code,status,responded_at)
                              VALUES ($class_id,'$sc2','accepted',NOW())");
            }
        }
    }

    // Process uploaded Master List (if any)
    $masterList = json_decode($_POST['master_list'] ?? '[]', true);
    if(is_array($masterList) && count($masterList) > 0){
        foreach($masterList as $row){
            if(is_array($row)){
                $stuCode  = trim($row['id']          ?? $row[0] ?? '');
                $stuFName = trim($row['first_name']  ?? $row[1] ?? '');
                $stuLName = trim($row['last_name']   ?? $row[2] ?? '');
                $stuMName = trim($row['middle_name'] ?? '');
                if($stuCode === '') continue;

                // Normalise ID: Excel sometimes stores as scientific notation; round to integer
                if(preg_match('/^[\d.]+[eE][+\-]?\d+$/i', $stuCode)){
                    $stuCode = (string) round((float)$stuCode);
                }

                $stuCode  = $conn->real_escape_string($stuCode);
                $stuFName = $conn->real_escape_string($stuFName);
                $stuLName = $conn->real_escape_string($stuLName);
                $stuMName = $conn->real_escape_string($stuMName);

                // Escape class-level fields to apply to student
                $stuSection = $conn->real_escape_string($section);
                $stuProg    = $conn->real_escape_string($program_code);
                $stuYear    = $year_level > 0 ? intval($year_level) : 0;

                // Check if user exists
                $q = $conn->query("SELECT user_code, first_name, last_name FROM users WHERE user_code='$stuCode'");
                if($q->num_rows === 0){
                    // Create new student — include section, year_level, program_code from class
                    $defPass = password_hash('password123', PASSWORD_BCRYPT);
                    $defPass = $conn->real_escape_string($defPass);
                    $conn->query("INSERT INTO users (user_code,first_name,middle_name,last_name,password_hash,user_group,is_active,section,year_level,program_code)
                                  VALUES ('$stuCode','$stuFName','$stuMName','$stuLName','$defPass','STUDENT',1,'$stuSection',$stuYear,'$stuProg')");
                } else {
                    // Update name if currently blank; always update section/year/program from class
                    $existing = $q->fetch_assoc();
                    $nameSet  = '';
                    if(empty(trim($existing['first_name'])) && empty(trim($existing['last_name']))){
                        $nameSet = "first_name='$stuFName', middle_name='$stuMName', last_name='$stuLName', ";
                    }
                    $conn->query("UPDATE users SET {$nameSet}section='$stuSection', year_level=$stuYear, program_code='$stuProg' WHERE user_code='$stuCode'");
                }
                
                // Enroll student to this class
                $conn->query("INSERT IGNORE INTO class_members (class_id,user_code) VALUES ($class_id,'$stuCode')");
                if($conn->affected_rows > 0){
                    $autoEnrolled++;
                    // Auto-accept confirmation for master list uploads
                    $conn->query("INSERT IGNORE INTO class_confirmations (class_id,student_code,status,responded_at)
                                  VALUES ($class_id,'$stuCode','accepted',CURRENT_TIMESTAMP)");
                }
            }
        }
    }

    echo json_encode(['success'=>true,'class_code'=>$code,'class_name'=>$subject,'auto_enrolled'=>$autoEnrolled]);
    exit;
}

// ── Sync Section: backfill section/year/program for all enrolled students ──
if($action === 'sync_section'){
    $class_id = intval($_POST['class_id'] ?? 0);
    $tc = $conn->real_escape_string($user['user_code']);

    if(!$class_id){ echo json_encode(['success'=>false,'msg'=>'Missing class_id']); exit; }

    // Verify teacher owns this class
    $cq = $conn->query("SELECT section, year_level, program_code FROM classes WHERE id=$class_id AND teacher_code='$tc'");
    if(!$cq || $cq->num_rows === 0){ echo json_encode(['success'=>false,'msg'=>'Unauthorized']); exit; }
    $cls = $cq->fetch_assoc();

    $sec  = $conn->real_escape_string($cls['section']);
    $yr   = intval($cls['year_level']);
    $prog = $conn->real_escape_string($cls['program_code']);

    // Update all enrolled students (excluding teacher) that are missing section/year/program
    $ok = $conn->query("
        UPDATE users u
        JOIN class_members cm ON cm.user_code = u.user_code
        SET
            u.section      = IF(u.section      = '' OR u.section IS NULL,      '$sec',  u.section),
            u.year_level   = IF(u.year_level   = 0  OR u.year_level IS NULL,   $yr,     u.year_level),
            u.program_code = IF(u.program_code = '' OR u.program_code IS NULL, '$prog', u.program_code)
        WHERE cm.class_id = $class_id
          AND u.user_code != '$tc'
          AND u.user_group = 'STUDENT'
    ");

    // Also auto-accept any students still marked 'pending' in this teacher-created class
    $conn->query("
        UPDATE class_confirmations
        SET status = 'accepted', responded_at = NOW()
        WHERE class_id = $class_id
          AND status = 'pending'
    ");
    // Create 'accepted' records for enrolled students who have no confirmation row at all
    $conn->query("
        INSERT IGNORE INTO class_confirmations (class_id, student_code, status, responded_at)
        SELECT $class_id, cm.user_code, 'accepted', NOW()
        FROM class_members cm
        JOIN users u ON cm.user_code = u.user_code
        WHERE cm.class_id = $class_id
          AND u.user_code != '$tc'
          AND u.user_group = 'STUDENT'
    ");

    echo json_encode(['success'=>(bool)$ok, 'affected'=>$conn->affected_rows]);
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
