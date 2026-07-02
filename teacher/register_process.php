<?php
header('Content-Type: application/json');
include '../includes/conn.php';

$password   = trim($_POST['password']   ?? '');
$first_name = trim($_POST['first_name'] ?? '');
$username   = trim($_POST['username']   ?? '');
$username   = preg_replace('/\s+/', '', $username); // strip spaces

if(!$password || !$first_name || !$username){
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
    echo json_encode(['success'=>false, 'msg'=>'Username already taken. Please choose another.']);
    exit;
}

// Hash password
$password_hash = password_hash($password, PASSWORD_DEFAULT);
$ph = $conn->real_escape_string($password_hash);
$fn = $conn->real_escape_string($first_name);

// Insert new teacher with provided details
$sql = "INSERT INTO users 
        (user_code, password_hash, first_name, user_group, is_active)
        VALUES 
        ('$u', '$ph', '$fn', 'TEACHER', 1)";

if($conn->query($sql)){
    echo json_encode([
        'success'  => true,
        'username' => $username,
        'msg'      => 'Registration successful! Your login username is: <strong>'.$username.'</strong> — please save it.'
    ]);
} else {
    echo json_encode([
        'success' => false,
        'msg'     => 'Registration failed: ' . $conn->error
    ]);
}

$conn->close();
?>
