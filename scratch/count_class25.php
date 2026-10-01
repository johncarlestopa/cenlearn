<?php
require __DIR__ . '/../system/includes/conn.php';
echo $conn->query("SELECT COUNT(*) c FROM class_members cm JOIN users u ON u.user_code=cm.user_code WHERE cm.class_id=25 AND u.user_group='STUDENT'")->fetch_assoc()['c'];
