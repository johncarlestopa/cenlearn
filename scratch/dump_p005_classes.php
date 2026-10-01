<?php
require __DIR__ . '/../system/includes/conn.php';
foreach ([538, 15, 24, 21, 539, 25] as $id) {
    $r = $conn->query("SELECT id, year_level, section, is_archived, schedule_json FROM classes WHERE id=$id")->fetch_assoc();
    echo "id $id y={$r['year_level']} sec={$r['section']} arch={$r['is_archived']} {$r['schedule_json']}\n";
}
