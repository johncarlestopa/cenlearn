<?php
mysqli_report(MYSQLI_REPORT_OFF);
$m = new mysqli('127.0.0.1', 'root', '', 'cenlearn_db', 3306);
if ($m->connect_error) {
    echo 'ERR: ' . $m->connect_error . "\n";
} else {
    echo "Connected successfully!\n";
    $res = $m->query("SELECT id, class_code, class_name, subject, section, program_code, is_subject_only, is_archived, schedule_json FROM classes ORDER BY id DESC LIMIT 10");
    while ($r = $res->fetch_assoc()) {
        echo "ID: {$r['id']} | class_code: '{$r['class_code']}' | class_name: '{$r['class_name']}' | subject: '{$r['subject']}' | is_subj_only: {$r['is_subject_only']}\n";
    }
}
