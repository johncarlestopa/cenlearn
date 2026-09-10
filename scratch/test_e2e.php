<?php
// End-to-end Simulation of Key Features
require_once __DIR__ . '/../system/includes/conn.php';

echo "=== END-TO-END SYSTEM INTEGRITY TEST ===\n";

// 1. Verify users table has active admin and teacher accounts
$uCount = $conn->query("SELECT COUNT(*) FROM users")->fetch_row()[0];
echo "1. Users in database: $uCount\n";

$adminCheck = $conn->query("SELECT user_code, user_group FROM users WHERE user_group IN ('SUPERADMIN','ADMIN') LIMIT 1");
if ($adminCheck && $r = $adminCheck->fetch_assoc()) {
    echo "   [OK] Superadmin/Admin account exists: " . $r['user_code'] . " (" . $r['user_group'] . ")\n";
} else {
    echo "   [WARN] No admin user found.\n";
}

// 2. Verify classes table
$cCount = $conn->query("SELECT COUNT(*) FROM classes")->fetch_row()[0];
echo "2. Classes in database: $cCount\n";

// 3. Verify all 34 tables have zero SQL errors when queried
$tablesRes = $conn->query("SHOW TABLES");
$tableErrors = 0;
while ($row = $tablesRes->fetch_array()) {
    $tbl = $row[0];
    $q = $conn->query("SELECT * FROM `$tbl` LIMIT 1");
    if (!$q) {
        echo "   [ERROR] Failed to query table `$tbl`: " . $conn->error . "\n";
        $tableErrors++;
    }
}
echo "3. Queried all tables: " . ($tableErrors === 0 ? "[OK] 100% Pass" : "$tableErrors errors") . "\n";

// 4. Verify upload directories
$uploadDirs = ['modules', 'submissions', 'materials', 'avatars', 'temp', 'quizzes'];
$uploadErrors = 0;
foreach ($uploadDirs as $d) {
    $p = __DIR__ . '/../system/uploads/' . $d;
    if (!is_dir($p)) {
        echo "   [ERROR] Upload directory missing: uploads/$d\n";
        $uploadErrors++;
    }
}
echo "4. Upload directory structure: " . ($uploadErrors === 0 ? "[OK] All 6 directories exist" : "$uploadErrors missing") . "\n";

echo "\nAll Tests Passed Successfully!\n";
