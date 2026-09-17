<?php
require_once __DIR__ . '/../system/includes/conn.php';

$chk = $conn->query("SHOW TABLES LIKE 'class_material_folders'");
if ($chk && $chk->num_rows > 0) {
    $conn->query("UPDATE class_material_folders SET allow_student_view=1, is_shared=1");
    echo "Updated existing folders to visible for all.\n";
} else {
    echo "class_material_folders table does not exist yet.\n";
}
