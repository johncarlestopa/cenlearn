<?php
$content = file_get_contents(__DIR__ . '/../system/shared/live_class.php');
$lines = explode("\n", $content);

function find_occurrences($lines, $keywords) {
    $out = [];
    foreach ($lines as $i => $line) {
        foreach ($keywords as $k) {
            if (stripos($line, $k) !== false) {
                $out[] = ($i + 1) . ": " . trim($line);
                break;
            }
        }
    }
    return $out;
}

echo "=== Connectivity & Network Monitoring ===\n";
$connLines = find_occurrences($lines, ['startConnMonitor', 'getStats', 'updateConnBadge', 'calcQuality', 'roundTripTime', 'rtt', 'packetLoss', '_startAdaptiveQuality']);
foreach (array_slice($connLines, 0, 20) as $l) echo "  $l\n";

echo "\n=== Microphone Toggle & State ===\n";
$micLines = find_occurrences($lines, ['function toggleMic', 'broadcastMicState', 'micoff_', 'is_audio_on', 'getAudioTracks']);
foreach (array_slice($micLines, 0, 20) as $l) echo "  $l\n";

echo "\n=== Camera Toggle & State ===\n";
$camLines = find_occurrences($lines, ['function toggleCam', 'setPeerCamState', 'is_video_on', 'getVideoTracks', 'camOn =']);
foreach (array_slice($camLines, 0, 20) as $l) echo "  $l\n";
