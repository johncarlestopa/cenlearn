<?php
require __DIR__ . '/../system/includes/conn.php';
foreach ([24, 540] as $id) {
    $n = $conn->query("SELECT COUNT(*) c FROM class_members cm JOIN users u ON u.user_code=cm.user_code WHERE cm.class_id=$id AND u.user_group='STUDENT'")->fetch_assoc()['c'];
    $has = $conn->query("SELECT 1 FROM class_members WHERE class_id=$id AND user_code='2025132444'")->num_rows;
    echo "class $id members=$n has2444=$has\n";
}
