<?php
$lines = file(dirname(__DIR__) . '/debug-ad624f.log');
$last = json_decode($lines[count($lines) - 1], true);
foreach ($last['data']['catalog'] as $c) {
    echo $c['teacher_code'] . ' code=' . $c['class_code'] . ' subject=' . $c['subject'] . ' course=' . $c['program_code'] . ' name=' . $c['class_name'] . PHP_EOL;
}
