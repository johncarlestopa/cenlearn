<?php
require_once __DIR__ . '/../system/includes/conn.php';

// Simulate students viewing classes.php
$testUsers = [
    '2023119489', // IS 4-A
    'STUDENT001', // BSIT 1-A
];

// Let's also grab one student from each program & year level
$progs = $conn->query("SELECT user_code, program_code, year_level, section FROM users WHERE user_group='STUDENT' GROUP BY program_code, year_level, section");
while ($pu = $progs->fetch_assoc()) {
    $testUsers[] = $pu['user_code'];
}
$testUsers = array_unique($testUsers);

echo "=== CHECKING WHAT CLASSES STUDENTS ACTUALLY SEE IN student/classes.php ===\n";

foreach ($testUsers as $user_code) {
    $uRes = $conn->query("SELECT * FROM users WHERE user_code = '$user_code'");
    $user = $uRes->fetch_assoc();
    $uc = $user['user_code'];
    $studentYear = intval($user['year_level'] ?? 0);
    $activeYearCond = ($studentYear > 0)
        ? "AND (c.year_level IS NULL OR c.year_level = '' OR c.year_level = 0 OR CAST(c.year_level AS UNSIGNED) >= $studentYear)"
        : "";
    $historyYearCond = ($studentYear > 0)
        ? "OR (c.year_level IS NOT NULL AND c.year_level != '' AND CAST(c.year_level AS UNSIGNED) > 0 AND CAST(c.year_level AS UNSIGNED) < $studentYear)"
        : "";

    // Active classes query from student/classes.php
    $my_classes = $conn->query("
        SELECT c.*, u.first_name AS teacher_first, u.last_name AS teacher_last,
               cat.subject AS cat_subject,
               cat.class_code AS cat_class_code
        FROM class_members cm JOIN classes c ON cm.class_id=c.id
        LEFT JOIN users u ON UPPER(TRIM(c.teacher_code)) = UPPER(TRIM(u.user_code))
        LEFT JOIN classes cat ON cat.is_subject_only = 1 
                             AND UPPER(TRIM(cat.teacher_code)) = UPPER(TRIM(c.teacher_code))
                             AND (
                                 UPPER(TRIM(cat.class_name)) = UPPER(TRIM(c.class_name))
                                 OR (c.subject IS NOT NULL AND c.subject != '' AND UPPER(TRIM(cat.subject)) = UPPER(TRIM(c.subject)))
                                 OR (c.subject IS NOT NULL AND c.subject != '' AND UPPER(TRIM(cat.class_code)) = UPPER(TRIM(c.subject)))
                                 OR UPPER(TRIM(c.class_code)) LIKE CONCAT(UPPER(TRIM(cat.class_code)), '%')
                             )
        WHERE cm.user_code='$uc' AND c.teacher_code!='$uc'
          AND (c.is_archived=0 OR c.is_archived IS NULL)
          AND (c.is_subject_only=0 OR c.is_subject_only IS NULL)
          $activeYearCond
        GROUP BY c.id
        ORDER BY c.year_level DESC, cm.joined_at DESC
    ");
    $activeCount = $my_classes ? $my_classes->num_rows : 0;

    // Archived / history classes query from student/classes.php
    $archived_classes = $conn->query("
        SELECT c.*, u.first_name AS teacher_first, u.last_name AS teacher_last
        FROM class_members cm JOIN classes c ON cm.class_id=c.id
        LEFT JOIN users u ON UPPER(TRIM(c.teacher_code)) = UPPER(TRIM(u.user_code))
        WHERE cm.user_code='$uc' AND c.teacher_code!='$uc'
          AND (c.is_subject_only=0 OR c.is_subject_only IS NULL)
          AND (c.is_archived=1 $historyYearCond)
        GROUP BY c.id
    ");
    $archivedCount = $archived_classes ? $archived_classes->num_rows : 0;

    // Available classes query from student/classes.php
    $pc  = $conn->real_escape_string(strtoupper(trim($user['program_code'] ?? '')));
    $whereConds = [];
    if($pc !== '') {
        $whereConds[] = "(c.program_code='' OR c.program_code IS NULL OR UPPER(c.program_code)='$pc')";
    }
    $extraProg = !empty($whereConds) ? (" AND " . implode(" AND ", $whereConds)) : "";

    $avail = $conn->query("
        SELECT c.id FROM classes c
        WHERE c.teacher_code!='$uc'
          AND (c.is_archived=0 OR c.is_archived IS NULL)
          AND (c.is_subject_only=0 OR c.is_subject_only IS NULL)
          AND NOT EXISTS (SELECT 1 FROM class_members cm WHERE cm.class_id=c.id AND cm.user_code='$uc')
          $activeYearCond
          $extraProg
    ");
    $availCount = $avail ? $avail->num_rows : 0;

    // All classes this student is a member of in class_members
    $allMem = $conn->query("SELECT cm.class_id, c.class_name, c.subject, c.year_level, c.program_code, c.section, c.is_archived FROM class_members cm JOIN classes c ON cm.class_id=c.id WHERE cm.user_code='$uc'");
    $memDetails = [];
    while ($m = $allMem->fetch_assoc()) {
        $memDetails[] = "ID {$m['class_id']}: {$m['subject']} ({$m['program_code']} YL:{$m['year_level']}-{$m['section']}, Arch:{$m['is_archived']})";
    }

    echo "Student: $uc | Prog: {$user['program_code']} | YL: {$user['year_level']}-{$user['section']} => Active: $activeCount | Archived: $archivedCount | Avail: $availCount\n";
    if ($activeCount == 0 || count($memDetails) != $activeCount) {
        echo "   Memberships (" . count($memDetails) . "): " . implode('; ', $memDetails) . "\n";
    }
}
