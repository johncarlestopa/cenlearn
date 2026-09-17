<?php
$file = 'system/shared/live_class.php';
$lines = file($file);

$patterns = [
    'raise_hand' => '/raise|hand/i',
    'reactions' => '/react|emoji|float/i',
    'end_call' => '/end_session|stopCall|leaveCall|endCall|hangup|unload|beforeunload/i',
    'peer_comm' => '/dataChannel|dataConn|send\(|broadcast/i',
];

foreach ($patterns as $tag => $pat) {
    echo "=== $tag ===\n";
    $count = 0;
    foreach ($lines as $num => $line) {
        if (preg_match($pat, $line)) {
            echo ($num + 1) . ": " . trim(substr($line, 0, 140)) . "\n";
            $count++;
            if ($count > 30) { echo "... more\n"; break; }
        }
    }
}
