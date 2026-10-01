<?php
$lines = file(dirname(__DIR__) . '/debug-ad624f.log');
$last = json_decode($lines[count($lines) - 1], true);
echo json_encode($last['data'], JSON_PRETTY_PRINT), PHP_EOL;
