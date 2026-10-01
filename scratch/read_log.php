<?php
if (!file_exists('debug-ad624f.log')) {
    echo "No log\n";
    exit;
}
$lines = file('debug-ad624f.log');
echo 'Total lines: ' . count($lines) . PHP_EOL;
for ($i = max(0, count($lines) - 8); $i < count($lines); $i++) {
    $d = json_decode($lines[$i], true);
    echo "Line $i: " . ($d['location'] ?? '') . ' | ' . ($d['message'] ?? '') . PHP_EOL;
    if (isset($d['data'])) {
        echo json_encode($d['data'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    }
}
