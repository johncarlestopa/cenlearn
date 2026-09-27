<?php
function clean_topic_string($rawTopic) {
    $t = trim((string)$rawTopic);
    // Strip file extensions
    $t = preg_replace('/\.[a-z0-9]{2,5}$/i', '', $t);
    // If it has underscores or dashes like QUANTITATIVE-METHODS-WEEK-1-1-2
    if (strpos($t, '-') !== false || strpos($t, '_') !== false) {
        $t = preg_replace('/[_\-]+/i', ' ', $t);
    }
    // Remove week / module suffixes
    $t = preg_replace('/\bweek\s*[\d\s\-]+/i', '', $t);
    $t = preg_replace('/\bmodule\s*[\d\s\-]+/i', '', $t);
    $t = ucwords(strtolower(trim($t)));
    return $t;
}

echo clean_topic_string("QUANTITATIVE-METHODS-WEEK-1-1-2") . "\n";
echo clean_topic_string("Module_1_Intro_to_Economics.pdf") . "\n";
echo clean_topic_string("Quadratic Equations") . "\n";
echo clean_topic_string("General Subject Concepts") . "\n";
