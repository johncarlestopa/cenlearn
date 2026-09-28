<?php
require 'system/includes/conn.php';

echo "=== ALL CLASS_MODULES ===\n";
$m = $conn->query("SELECT id, class_id, title, topic, filename FROM class_modules");
if ($m) while ($r = $m->fetch_assoc()) echo "ID {$r['id']} | Class {$r['class_id']} | Topic: '{$r['topic']}' | Title: '{$r['title']}' | File: {$r['filename']}\n";

echo "\n=== ALL QUIZZES ===\n";
$q = $conn->query("SELECT id, class_id, title, module_id FROM quizzes");
if ($q) while ($r = $q->fetch_assoc()) echo "ID {$r['id']} | Class {$r['class_id']} | Title: '{$r['title']}' | Module ID: {$r['module_id']}\n";

echo "\n=== ALL ASSIGNMENTS ===\n";
$a = $conn->query("SELECT id, class_id, title, points FROM assignments");
if ($a) while ($r = $a->fetch_assoc()) echo "ID {$r['id']} | Class {$r['class_id']} | Title: '{$r['title']}' | Points: {$r['points']}\n";
