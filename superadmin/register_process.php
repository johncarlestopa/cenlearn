<?php
header('Content-Type: application/json');
include '../includes/conn.php';

$username = trim($_POST['username'] ?? '');
$password = trim($_POST['password'] ?? '');
$first_name = trim($_POST['first_name'] ?? '');
$last_name = trim($_POST['last_name'] ?? '');
$email = trim($_POST['email'] ?? '');

// Validation
if(!$username || !$password || !$first_name || !$last_name || !$email){
    echo json_encode(['success'=>false, 'msg'=>'All fields are required']);
    exit;
}

if(strlen($password) < 6){
    echo json_encode(['success'=>false, 'msg'=>'Password must be at least 6 characters']);
    exit;
}

// Check if username already exists
$u = $conn->real_escape_string($username);
$check = $conn->query("SELECT id FROM users WHERE user_code='$u'");
if($check->num_rows > 0){
    echo json_encode(['success'=>false, 'msg'=>'Username already exists. Please choose another.']);
    exit;
}

// Hash password
$password_hash = password_hash($password, PASSWORD_DEFAULT);
$ph = $conn->real_escape_string($password_hash);
$fn = $conn->real_escape_string($first_name);
$ln = $conn->real_escape_string($last_name);
$em = $conn->real_escape_string($email);

// Insert new superadmin with provided details
$sql = "INSERT INTO users 
        (user_code, password_hash, first_name, last_name, email_address, user_group, is_active)
        VALUES 
        ('$u', '$ph', '$fn', '$ln', '$em', 'SUPERADMIN', 1)";

if($conn->query($sql)){
    echo json_encode([
        'success' => true,
        'msg' => 'Super Admin registration successful! You can now login with your credentials.'
    ]);
} else {
    echo json_encode([
        'success' => false,
        'msg' => 'Registration failed: ' . $conn->error
    ]);
}

$conn->close();
?>
