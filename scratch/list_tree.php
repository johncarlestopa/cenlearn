<?php
function listTree($dir, $prefix = '') {
    foreach (scandir($dir) as $item) {
        if ($item === '.' || $item === '..') continue;
        $path = $dir . '/' . $item;
        if (is_dir($path)) {
            if (in_array($item, ['bower_components', 'plugins', 'dist', 'uploads', 'assets', '.git'])) {
                echo $prefix . "[$item/]\n";
            } else {
                echo $prefix . "[$item/]\n";
                listTree($path, $prefix . '  ');
            }
        } else {
            echo $prefix . $item . "\n";
        }
    }
}
listTree(__DIR__ . '/../system');
