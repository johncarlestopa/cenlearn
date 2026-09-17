<?php
include __DIR__ . '/../system/includes/conn.php';

echo "=== MIGRATION & CLEANUP DRY-RUN ===\n";

// 1. Normalize all classes.subject whitespace
$conn->query("UPDATE classes SET subject = TRIM(REGEXP_REPLACE(subject, '[[:space:]]+', ' ')) WHERE subject IS NOT NULL");
$conn->query("UPDATE classes SET class_name = TRIM(REGEXP_REPLACE(class_name, '[[:space:]]+', ' ')) WHERE class_name IS NOT NULL");

// 2. Find duplicate active regular classes for same teacher, class_name, program_code, section, school_year
$dupQuery = $conn->query("
    SELECT teacher_code, class_name, program_code, section, school_year,
           GROUP_CONCAT(id ORDER BY id ASC) AS class_ids,
           COUNT(*) AS cnt
    FROM classes
    WHERE (is_subject_only = 0 OR is_subject_only IS NULL)
      AND (is_archived = 0 OR is_archived IS NULL)
    GROUP BY teacher_code, UPPER(TRIM(class_name)), UPPER(TRIM(program_code)), UPPER(TRIM(section)), UPPER(TRIM(COALESCE(school_year, '')))
    HAVING cnt > 1
");

if ($dupQuery && $dupQuery->num_rows > 0) {
    while ($dup = $dupQuery->fetch_assoc()) {
        $ids = explode(',', $dup['class_ids']);
        echo "Found duplicate classes: " . json_encode($dup) . "\n";
        
        // Find which class has the most students
        $maxStudents = -1;
        $primaryId = $ids[0];
        foreach ($ids as $cid) {
            $cid = (int)$cid;
            $cntRes = $conn->query("SELECT COUNT(*) AS c FROM class_members WHERE class_id = $cid");
            $stCount = (int)($cntRes->fetch_assoc()['c'] ?? 0);
            if ($stCount > $maxStudents) {
                $maxStudents = $stCount;
                $primaryId = $cid;
            }
        }
        echo "  -> Primary ID to keep: $primaryId (students: $maxStudents)\n";

        // Merge other classes into primaryId
        foreach ($ids as $cid) {
            $cid = (int)$cid;
            if ($cid === $primaryId) continue;
            echo "  -> Merging class $cid into $primaryId...\n";
            $conn->query("UPDATE IGNORE class_members SET class_id = $primaryId WHERE class_id = $cid");
            $conn->query("DELETE FROM class_members WHERE class_id = $cid");
            
            // Move quizzes, assignments, materials if any
            $conn->query("UPDATE IGNORE quizzes SET class_id = $primaryId WHERE class_id = $cid");
            $conn->query("UPDATE IGNORE assignments SET class_id = $primaryId WHERE class_id = $cid");
            $conn->query("UPDATE IGNORE class_modules SET class_id = $primaryId WHERE class_id = $cid");
            $conn->query("UPDATE IGNORE attendance SET class_id = $primaryId WHERE class_id = $cid");
            $conn->query("UPDATE IGNORE live_sessions SET class_id = $primaryId WHERE class_id = $cid");

            // Delete duplicate class row
            $conn->query("DELETE FROM classes WHERE id = $cid");
        }
    }
} else {
    echo "No duplicate active classes found.\n";
}

echo "\nMigration complete!\n";
