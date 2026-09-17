<?php
$lines = file('system/shared/live_class.php');
foreach ($lines as $i => $line) {
    if (strpos($line, 'function toggleRaiseHand') !== false ||
        strpos($line, 'function sendReaction') !== false ||
        strpos($line, '_spawnFloatingReaction') !== false ||
        strpos($line, 'function leaveCall') !== false ||
        strpos($line, 'function stopCall') !== false ||
        strpos($line, 'beforeunload') !== false ||
        strpos($line, 'unload') !== false) {
        echo ($i + 1) . ": " . trim($line) . "\n";
    }
}
