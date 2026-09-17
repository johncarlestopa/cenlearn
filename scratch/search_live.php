<?php
$file = 'system/shared/live_class.php';
$lines = file($file);
$keywords = ['hand', 'raise', 'reaction', 'emoji', 'unload', 'beforeunload', 'heartbeat', 'endCall', 'end_session', 'leave_session', 'DataConnection', 'broadcast', 'disconnect', 'reload'];

foreach ($lines as $num => $line) {
    foreach ($keywords as $kw) {
        if (stripos($line, $kw) !== false) {
            echo ($num + 1) . ": [" . $kw . "] " . trim(substr($line, 0, 120)) . "\n";
            break;
        }
    }
}
