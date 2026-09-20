<?php
if (session_status() === PHP_SESSION_NONE) session_start();
header('Content-Type: application/json');

include '../includes/conn.php';

if(empty($_SESSION['user'])){
    echo json_encode(['success'=>false, 'msg'=>'Not authenticated']);
    exit;
}

$user = $_SESSION['user'];
$role = strtoupper($user['user_group'] ?? '');

if($role !== 'SUPERADMIN'){
    echo json_encode(['success'=>false, 'msg'=>'Access denied. Only superadmin can manage users.']);
    exit;
}

// Ensure necessary columns exist in users table
if(function_exists('safeAddColumns')){
    safeAddColumns($conn, 'users', [
        'department'          => 'varchar(20) DEFAULT NULL',
        'program_description' => 'text DEFAULT NULL',
        'middle_name'         => 'varchar(50) DEFAULT NULL',
        'cp_number'           => 'varchar(20) DEFAULT NULL',
        'is_active'           => 'tinyint(1) NOT NULL DEFAULT 1'
    ]);
}

$ALLOWED_DEPTS = [
    'IS'   => ['IS'],
    'CRIM' => ['CRIM'],
    'EDUC' => ['BSED-FILIPINO','BSED-MATHEMATICS','BSED-SOCIAL STUDIES','BPED','BEED'],
    'ART'  => ['BSOA','AB HISTORY','AB ENGLISH'],
];

$action    = $_POST['action'] ?? '';
$user_code = trim($_POST['user_code'] ?? '');

// Helper to sanitize and match courses for a department
function getSanitizedCourses($dept, $rawPrograms, $ALLOWED_DEPTS){
    if(!isset($ALLOWED_DEPTS[$dept])) return '';
    $allowedUpper     = array_map('strtoupper', $ALLOWED_DEPTS[$dept]);
    $submittedCourses = array_filter(array_map('trim', explode(',', $rawPrograms)));
    $validCourses     = [];
    foreach($submittedCourses as $c){
        $cu = strtoupper($c);
        $idx = array_search($cu, $allowedUpper);
        if($idx !== false){
            $validCourses[] = $ALLOWED_DEPTS[$dept][$idx];
        }
    }
    return implode(', ', $validCourses);
}

// ── Create Admin Account ──────────────────────────────────────────────────
if($action === 'create_admin'){
    $first_raw      = trim($_POST['first_name'] ?? '');
    $last_raw       = trim($_POST['last_name']  ?? '');
    $code_raw       = trim($_POST['user_code']  ?? '');
    $pass           = trim($_POST['password']   ?? '');
    $email_raw      = trim($_POST['email']      ?? '');
    $programs_raw   = trim($_POST['programs']   ?? '');
    $department_raw = strtoupper(trim($_POST['department'] ?? ''));

    if(!$first_raw || !$last_raw || !$code_raw || !$pass){
        echo json_encode(['success'=>false,'msg'=>'Required fields missing']); exit;
    }
    if(strlen($pass) < 6){
        echo json_encode(['success'=>false,'msg'=>'Password must be at least 6 characters']); exit;
    }
    if(!$department_raw || !array_key_exists($department_raw, $ALLOWED_DEPTS)){
        echo json_encode(['success'=>false,'msg'=>'Invalid department selected']); exit;
    }

    $deptEsc   = $conn->real_escape_string($department_raw);
    $deptCheck = $conn->query("SELECT id FROM users WHERE user_group='ADMIN' AND department='$deptEsc'");
    if($deptCheck && $deptCheck->num_rows > 0){
        echo json_encode(['success'=>false,'msg'=>"The $department_raw department already has an admin account."]); exit;
    }

    $totalAdmins = $conn->query("SELECT COUNT(*) AS cnt FROM users WHERE user_group='ADMIN'");
    $adminCount  = (int)($totalAdmins ? $totalAdmins->fetch_assoc()['cnt'] : 0);
    if($adminCount >= 4){
        echo json_encode(['success'=>false,'msg'=>'Maximum of 4 admin accounts has been reached.']); exit;
    }

    $cleanProgStr = getSanitizedCourses($department_raw, $programs_raw, $ALLOWED_DEPTS);
    if(empty($cleanProgStr)){
        echo json_encode(['success'=>false,'msg'=>'No valid courses selected for this department.']); exit;
    }

    $code_esc = $conn->real_escape_string($code_raw);
    $chk = $conn->query("SELECT id FROM users WHERE user_code='$code_esc'");
    if($chk && $chk->num_rows > 0){
        echo json_encode(['success'=>false,'msg'=>'Username already exists']); exit;
    }

    $first         = $conn->real_escape_string($first_raw);
    $last          = $conn->real_escape_string($last_raw);
    $email         = $conn->real_escape_string($email_raw);
    $cleanPrograms = $conn->real_escape_string($cleanProgStr);
    $hash          = $conn->real_escape_string(password_hash($pass, PASSWORD_DEFAULT));

    $ok = $conn->query("INSERT INTO users
        (user_code, password_hash, first_name, last_name, email_address, department, program_description, user_group, is_active)
        VALUES
        ('$code_esc','$hash','$first','$last','$email','$deptEsc','$cleanPrograms','ADMIN',1)");

    if($ok){
        echo json_encode(['success'=>true,'msg'=>"Admin account for the $department_raw department created successfully!"]);
    } else {
        echo json_encode(['success'=>false,'msg'=>'Database error: '.$conn->error]);
    }
    exit;
}

// ── Create Teacher Account ────────────────────────────────────────────────
if($action === 'create_teacher'){
    $code_raw   = trim($_POST['user_code'] ?? '');
    $first_raw  = trim($_POST['first_name'] ?? '');
    $middle_raw = trim($_POST['middle_name'] ?? '');
    $last_raw   = trim($_POST['last_name'] ?? '');
    $email_raw  = trim($_POST['email'] ?? '');
    $cp_raw     = trim($_POST['cp_number'] ?? '');
    $dept_raw   = strtoupper(trim($_POST['department'] ?? ''));
    $pass_raw   = trim($_POST['password'] ?? '');
    $role_raw   = strtoupper(trim($_POST['role'] ?? 'TEACHER'));
    $programs_raw = trim($_POST['programs'] ?? '');

    if(!$code_raw || !$first_raw || !$last_raw || !$pass_raw){
        echo json_encode(['success'=>false, 'msg'=>'Teacher ID, First Name, Last Name, and Password are required.']);
        exit;
    }

    if(strlen($pass_raw) < 6){
        echo json_encode(['success'=>false, 'msg'=>'Password must be at least 6 characters long.']);
        exit;
    }

    if($email_raw && !filter_var($email_raw, FILTER_VALIDATE_EMAIL)){
        echo json_encode(['success'=>false, 'msg'=>'Please enter a valid email address.']);
        exit;
    }

    $code_esc = $conn->real_escape_string($code_raw);
    $chk = $conn->query("SELECT id FROM users WHERE user_code='$code_esc'");
    if($chk && $chk->num_rows > 0){
        echo json_encode(['success'=>false, 'msg'=>'Teacher ID / Username already exists.']);
        exit;
    }

    if($email_raw){
        $em_esc = $conn->real_escape_string($email_raw);
        $chk_em = $conn->query("SELECT id FROM users WHERE email_address='$em_esc'");
        if($chk_em && $chk_em->num_rows > 0){
            echo json_encode(['success'=>false, 'msg'=>'An account with this email address already exists.']);
            exit;
        }
    }

    $target_group = ($role_raw === 'ADMIN') ? 'ADMIN' : 'TEACHER';
    $cleanProgStr = '';
    if($target_group === 'ADMIN' && $dept_raw){
        $cleanProgStr = getSanitizedCourses($dept_raw, $programs_raw, $ALLOWED_DEPTS);
    }

    $first  = $conn->real_escape_string($first_raw);
    $middle = $conn->real_escape_string($middle_raw);
    $last   = $conn->real_escape_string($last_raw);
    $email  = $conn->real_escape_string($email_raw);
    $cp     = $conn->real_escape_string($cp_raw);
    $dept   = $conn->real_escape_string($dept_raw);
    $prog   = $conn->real_escape_string($cleanProgStr);
    $hash   = $conn->real_escape_string(password_hash($pass_raw, PASSWORD_DEFAULT));
    $now    = date('Y-m-d H:i:s');

    $sql = "INSERT INTO users 
            (user_code, password_hash, first_name, middle_name, last_name, email_address, cp_number, department, program_description, user_group, is_active, created_at)
            VALUES 
            ('$code_esc', '$hash', '$first', '$middle', '$last', '$email', '$cp', '$dept', '$prog', '$target_group', 1, '$now')";

    if($conn->query($sql)){
        echo json_encode(['success'=>true, 'msg'=>"Account for $first_raw $last_raw created successfully!"]);
    } else {
        echo json_encode(['success'=>false, 'msg'=>'Database error: ' . $conn->error]);
    }
    exit;
}

// ── Edit Teacher Account ──────────────────────────────────────────────────
if($action === 'edit_teacher'){
    if(!$user_code){
        echo json_encode(['success'=>false, 'msg'=>'Teacher ID is required.']);
        exit;
    }

    $first_raw    = trim($_POST['first_name'] ?? '');
    $middle_raw   = trim($_POST['middle_name'] ?? '');
    $last_raw     = trim($_POST['last_name'] ?? '');
    $email_raw    = trim($_POST['email'] ?? '');
    $cp_raw       = trim($_POST['cp_number'] ?? '');
    $dept_raw     = strtoupper(trim($_POST['department'] ?? ''));
    $role_raw     = strtoupper(trim($_POST['role'] ?? 'TEACHER'));
    $programs_raw = trim($_POST['programs'] ?? '');
    $is_active    = isset($_POST['is_active']) ? (int)$_POST['is_active'] : 1;

    if($email_raw && !filter_var($email_raw, FILTER_VALIDATE_EMAIL)){
        echo json_encode(['success'=>false, 'msg'=>'Please enter a valid email address.']);
        exit;
    }

    $uc_esc = $conn->real_escape_string($user_code);

    if($email_raw){
        $em_esc = $conn->real_escape_string($email_raw);
        $chk_em = $conn->query("SELECT id FROM users WHERE email_address='$em_esc' AND user_code != '$uc_esc'");
        if($chk_em && $chk_em->num_rows > 0){
            echo json_encode(['success'=>false, 'msg'=>'This email address is already in use by another account.']);
            exit;
        }
    }

    $target_group = ($role_raw === 'ADMIN') ? 'ADMIN' : 'TEACHER';
    $cleanProgStr = '';
    if($dept_raw){
        $cleanProgStr = getSanitizedCourses($dept_raw, $programs_raw, $ALLOWED_DEPTS);
    }

    $dept = $conn->real_escape_string($dept_raw);
    $prog = $conn->real_escape_string($cleanProgStr);

    $setParts = [
        "department='$dept'",
        "program_description='$prog'",
        "user_group='$target_group'",
        "is_active=$is_active"
    ];

    if($first_raw !== '')  $setParts[] = "first_name='" . $conn->real_escape_string($first_raw) . "'";
    if($middle_raw !== '') $setParts[] = "middle_name='" . $conn->real_escape_string($middle_raw) . "'";
    if($last_raw !== '')   $setParts[] = "last_name='" . $conn->real_escape_string($last_raw) . "'";
    if($email_raw !== '')  $setParts[] = "email_address='" . $conn->real_escape_string($email_raw) . "'";
    if($cp_raw !== '')     $setParts[] = "cp_number='" . $conn->real_escape_string($cp_raw) . "'";

    $setSql = implode(', ', $setParts);
    $sql = "UPDATE users SET $setSql WHERE user_code='$uc_esc' AND user_group IN ('TEACHER', 'ADMIN')";

    if($conn->query($sql)){
        echo json_encode(['success'=>true, 'msg'=>'Teacher department & role updated successfully!']);
    } else {
        echo json_encode(['success'=>false, 'msg'=>'Database error: ' . $conn->error]);
    }
    exit;
}

// ── Toggle User Active Status ─────────────────────────────────────────────
if($action === 'toggle_status'){
    if(!$user_code){
        echo json_encode(['success'=>false, 'msg'=>'User ID is required.']);
        exit;
    }

    $uc_esc = $conn->real_escape_string($user_code);
    $sql = "UPDATE users SET is_active = IF(is_active=1, 0, 1) WHERE user_code='$uc_esc' AND user_group != 'SUPERADMIN'";
    
    if($conn->query($sql)){
        $chk = $conn->query("SELECT is_active FROM users WHERE user_code='$uc_esc' LIMIT 1");
        $new_status = ($chk && $chk->num_rows > 0) ? (int)$chk->fetch_assoc()['is_active'] : 1;
        echo json_encode([
            'success'   => true, 
            'is_active' => $new_status,
            'msg'       => 'User status updated to ' . ($new_status === 1 ? 'Active' : 'Inactive') . '.'
        ]);
    } else {
        echo json_encode(['success'=>false, 'msg'=>'Database error: ' . $conn->error]);
    }
    exit;
}

// ── Promote Teacher to Admin (Department Head) ────────────────────────────
if($action === 'promote'){
    if(!$user_code){
        echo json_encode(['success'=>false, 'msg'=>'Teacher ID is required.']);
        exit;
    }

    $dept_raw     = strtoupper(trim($_POST['department'] ?? ''));
    $programs_raw = trim($_POST['programs'] ?? '');

    if(!$dept_raw || !isset($ALLOWED_DEPTS[$dept_raw])){
        echo json_encode(['success'=>false, 'msg'=>'Please select a valid department to assign as Department Head.']);
        exit;
    }

    $cleanProgStr = getSanitizedCourses($dept_raw, $programs_raw, $ALLOWED_DEPTS);

    $uc   = $conn->real_escape_string($user_code);
    $dept = $conn->real_escape_string($dept_raw);
    $prog = $conn->real_escape_string($cleanProgStr);

    $chk = $conn->query("SELECT id, first_name, last_name, user_group FROM users WHERE user_code='$uc' LIMIT 1");
    if(!$chk || $chk->num_rows === 0){
        echo json_encode(['success'=>false, 'msg'=>'Teacher account not found in database.']);
        exit;
    }

    $sql = "UPDATE users 
            SET user_group='ADMIN', department='$dept', program_description='$prog' 
            WHERE user_code='$uc'";
    
    if($conn->query($sql)){
        echo json_encode(['success'=>true, 'msg'=>"Teacher ($user_code) has been successfully promoted to Department Head of $dept_raw!"]);
    } else {
        echo json_encode(['success'=>false, 'msg'=>'Database error: ' . $conn->error]);
    }
    exit;
}

// ── Demote / Unpromote Admin to Teacher ───────────────────────────────────
if($action === 'demote' || $action === 'unpromote'){
    if(!$user_code){
        echo json_encode(['success'=>false, 'msg'=>'Teacher ID is required.']);
        exit;
    }
    $uc = $conn->real_escape_string($user_code);

    $chk = $conn->query("SELECT id, first_name, last_name, user_group FROM users WHERE user_code='$uc' LIMIT 1");
    if(!$chk || $chk->num_rows === 0){
        echo json_encode(['success'=>false, 'msg'=>'Teacher account not found in database.']);
        exit;
    }

    $sql = "UPDATE users SET user_group='TEACHER', program_description='' WHERE user_code='$uc'";
    
    if($conn->query($sql)){
        echo json_encode(['success'=>true, 'msg'=>"User ($user_code) has been unpromoted and reverted to Regular Teacher successfully!"]);
    } else {
        echo json_encode(['success'=>false, 'msg'=>'Database error: ' . $conn->error]);
    }
    exit;
}

// ── Delete Teacher ────────────────────────────────────────────────────────
if($action === 'delete_teacher'){
    if(!$user_code){
        echo json_encode(['success'=>false, 'msg'=>'Teacher ID is required.']);
        exit;
    }
    $uc = $conn->real_escape_string($user_code);

    $check_role = $conn->query("SELECT user_group FROM users WHERE user_code='$uc' LIMIT 1");
    if($check_role && $check_role->num_rows > 0){
        $target_role = $check_role->fetch_assoc()['user_group'];
        if($target_role === 'SUPERADMIN'){
            echo json_encode(['success'=>false, 'msg'=>'Cannot delete Super Admin account.']);
            exit;
        }
    } else {
        echo json_encode(['success'=>false, 'msg'=>'User not found in database.']);
        exit;
    }

    $sql = "DELETE FROM users WHERE user_code='$uc' AND user_group IN ('TEACHER', 'ADMIN')";
    if($conn->query($sql)){
        echo json_encode(['success'=>true, 'msg'=>"Teacher account $user_code has been permanently deleted from database."]);
    } else {
        echo json_encode(['success'=>false, 'msg'=>'Database error: ' . $conn->error]);
    }
    exit;
}

echo json_encode(['success'=>false, 'msg'=>'Invalid action requested.']);
$conn->close();
?>
