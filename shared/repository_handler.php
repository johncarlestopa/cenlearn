<?php
session_start();
include '../includes/conn.php';
header('Content-Type: application/json');

if(empty($_SESSION['user'])){ echo json_encode(['success'=>false,'msg'=>'Not logged in']); exit; }
$user = $_SESSION['user'];
if(strtoupper($user['user_group']) !== 'TEACHER'){ echo json_encode(['success'=>false,'msg'=>'Teachers only']); exit; }

$tc     = $conn->real_escape_string($user['user_code']);
$action = $_POST['action'] ?? $_GET['action'] ?? '';

// ── Auto-create tables ────────────────────────────────────────────────────
$conn->query("CREATE TABLE IF NOT EXISTS `material_repository` (
    `id`            int(11)      NOT NULL AUTO_INCREMENT,
    `teacher_code`  varchar(50)  NOT NULL,
    `title`         varchar(200) NOT NULL,
    `filename`      varchar(255) NOT NULL,
    `original_name` varchar(255) NOT NULL,
    `file_size`     int(11)      DEFAULT 0,
    `file_hash`     varchar(64)  NOT NULL,
    `topic`         varchar(200) DEFAULT NULL,
    `uploaded_at`   datetime     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `teacher_code` (`teacher_code`),
    UNIQUE KEY `teacher_hash` (`teacher_code`,`file_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

$conn->query("CREATE TABLE IF NOT EXISTS `class_module_links` (
    `id`        int(11) NOT NULL AUTO_INCREMENT,
    `class_id`  int(11) NOT NULL,
    `repo_id`   int(11) NOT NULL,
    `linked_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `class_repo` (`class_id`,`repo_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

// ── Upload to repository ──────────────────────────────────────────────────
if($action === 'upload'){
    $title = trim($_POST['title'] ?? '');
    $topic = trim($_POST['topic'] ?? '');
    if(!$title){ echo json_encode(['success'=>false,'msg'=>'Title is required']); exit; }
    if(empty($_FILES['file']['name'])){ echo json_encode(['success'=>false,'msg'=>'No file selected']); exit; }

    $allowed = ['pdf','doc','docx','ppt','pptx','xls','xlsx','txt','zip','png','jpg','jpeg'];
    $orig    = $_FILES['file']['name'];
    $ext     = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
    if(!in_array($ext, $allowed)){ echo json_encode(['success'=>false,'msg'=>'File type not allowed']); exit; }
    if($_FILES['file']['size'] > 20 * 1024 * 1024){ echo json_encode(['success'=>false,'msg'=>'File too large (max 20MB)']); exit; }

    // Hash the file content — prevents exact duplicate files
    $hash = hash_file('sha256', $_FILES['file']['tmp_name']);

    // Check if this exact file already exists in teacher's repository
    $dupCheck = $conn->query("SELECT id, title FROM material_repository WHERE teacher_code='$tc' AND file_hash='$hash'");
    if($dupCheck && $dupCheck->num_rows > 0){
        $dup = $dupCheck->fetch_assoc();
        echo json_encode(['success'=>false,'msg'=>'This file already exists in your repository as "<strong>'.htmlspecialchars($dup['title']).'</strong>". Add it to your class from the repository instead.','duplicate'=>true,'existing_id'=>$dup['id']]);
        exit;
    }

    $filename  = uniqid('repo_').'.'.$ext;
    $uploadDir = __DIR__.'/../uploads/modules/';
    if(!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);
    if(!move_uploaded_file($_FILES['file']['tmp_name'], $uploadDir.$filename)){
        echo json_encode(['success'=>false,'msg'=>'Upload failed. Check server permissions.']); exit;
    }

    $t  = $conn->real_escape_string($title);
    $fn = $conn->real_escape_string($filename);
    $on = $conn->real_escape_string($orig);
    $sz = intval($_FILES['file']['size']);
    $h  = $conn->real_escape_string($hash);
    $tp = $conn->real_escape_string($topic);

    $conn->query("INSERT INTO material_repository (teacher_code,title,filename,original_name,file_size,file_hash,topic)
                  VALUES ('$tc','$t','$fn','$on',$sz,'$h','$tp')");
    $repo_id = $conn->insert_id;

    echo json_encode(['success'=>true,'msg'=>'Uploaded to repository','id'=>$repo_id]);
    exit;
}

// ── Link repository item to a class ──────────────────────────────────────
if($action === 'link'){
    $repo_id  = intval($_POST['repo_id']  ?? 0);
    $class_id = intval($_POST['class_id'] ?? 0);
    if(!$repo_id || !$class_id){ echo json_encode(['success'=>false,'msg'=>'Missing parameters']); exit; }

    // Verify teacher owns the repo item
    $rq = $conn->query("SELECT id FROM material_repository WHERE id=$repo_id AND teacher_code='$tc'");
    if(!$rq || $rq->num_rows === 0){ echo json_encode(['success'=>false,'msg'=>'Item not found']); exit; }

    // Verify teacher owns the class
    $cq = $conn->query("SELECT id FROM classes WHERE id=$class_id AND teacher_code='$tc'");
    if(!$cq || $cq->num_rows === 0){ echo json_encode(['success'=>false,'msg'=>'Class not found']); exit; }

    // Check if already linked
    $lq = $conn->query("SELECT id FROM class_module_links WHERE class_id=$class_id AND repo_id=$repo_id");
    if($lq && $lq->num_rows > 0){ echo json_encode(['success'=>false,'msg'=>'Already added to this class']); exit; }

    $conn->query("INSERT INTO class_module_links (class_id,repo_id) VALUES ($class_id,$repo_id)");

    // Auto-sync into class_syllabus (deduplicated)
    require_once __DIR__.'/syllabus_handler.php';
    syncClassMaterialsToSyllabus($conn, $class_id, $tc);

    echo json_encode(['success'=>true,'msg'=>'Added to class']);
    exit;
}

// ── Unlink from a class ───────────────────────────────────────────────────
if($action === 'unlink'){
    $repo_id  = intval($_POST['repo_id']  ?? 0);
    $class_id = intval($_POST['class_id'] ?? 0);
    $conn->query("DELETE FROM class_module_links WHERE class_id=$class_id AND repo_id=$repo_id");
    echo json_encode(['success'=>true]);
    exit;
}

// ── Delete from repository (removes file + all class links) ──────────────
if($action === 'delete'){
    $repo_id = intval($_POST['repo_id'] ?? 0);
    $rq = $conn->query("SELECT filename FROM material_repository WHERE id=$repo_id AND teacher_code='$tc'");
    if(!$rq || $rq->num_rows === 0){ echo json_encode(['success'=>false,'msg'=>'Not found']); exit; }
    $r = $rq->fetch_assoc();
    $file = __DIR__.'/../uploads/modules/'.$r['filename'];
    if(file_exists($file)) @unlink($file);
    $conn->query("DELETE FROM class_module_links WHERE repo_id=$repo_id");
    $conn->query("DELETE FROM material_repository WHERE id=$repo_id AND teacher_code='$tc'");
    echo json_encode(['success'=>true]);
    exit;
}

// ── Get all repository items for this teacher ─────────────────────────────
if($action === 'list'){
    $class_id = intval($_GET['class_id'] ?? 0);
    $res = $conn->query("
        SELECT mr.*,
               IF(cml.id IS NOT NULL,1,0) AS already_linked
        FROM material_repository mr
        LEFT JOIN class_module_links cml ON cml.repo_id=mr.id AND cml.class_id=$class_id
        WHERE mr.teacher_code='$tc'
        ORDER BY mr.uploaded_at DESC
    ");
    $items = [];
    while($r = $res->fetch_assoc()){
        $r['file_size_fmt'] = $r['file_size'] >= 1048576
            ? round($r['file_size']/1048576,1).' MB'
            : round($r['file_size']/1024,1).' KB';
        $items[] = $r;
    }
    echo json_encode(['success'=>true,'items'=>$items]);
    exit;
}

echo json_encode(['success'=>false,'msg'=>'Invalid action']);
