<?php
/**
 * TechnoPal Auto-Sync (add-on library)
 * ------------------------------------
 * - Detects the active TechnoPal term (academic_year_name + semester_name) for a teacher.
 * - Syncs the teacher's schedule groups + exact student rosters using the existing
 *   cenlearn_sync_single_teacher() in teacher/sync_subjects.php (not modified).
 * - When TechnoPal moves to the Second Semester, all First Semester TechnoPal classes of
 *   the same academic year are automatically moved to the archive (members are kept for history).
 *
 * This file does not change any existing function; it only calls them.
 */

if (!defined('CENLEARN_TP_AUTOSYNC_INTERVAL')) define('CENLEARN_TP_AUTOSYNC_INTERVAL', 1800); // 30 minutes

if (!function_exists('cenlearn_tp_tmp_dir')) {
    function cenlearn_tp_tmp_dir() {
        $dir = __DIR__ . '/../uploads/temp';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        return (is_dir($dir) && is_writable($dir)) ? $dir : sys_get_temp_dir();
    }
}

if (!function_exists('cenlearn_tp_current_ay')) {
    function cenlearn_tp_current_ay() {
        $y = (int)date('Y');
        $m = (int)date('n');
        $start = ($m >= 7) ? $y : ($y - 1);
        return $start . '-' . ($start + 1);
    }
}

if (!function_exists('cenlearn_tp_fetch_schedule')) {
    /** Call teacher_schedule_students. Returns decoded array or null. */
    function cenlearn_tp_fetch_schedule($teacher_code, $ay, $sem) {
        if (!defined('TECHNOPAL_API_URL') || !defined('TECHNOPAL_API_TOKEN')) return null;
        $url = TECHNOPAL_API_URL . '?' . http_build_query([
            'action'    => 'teacher_schedule_students',
            'token'     => TECHNOPAL_API_TOKEN,
            'user_code' => $teacher_code,
            'ay'        => $ay,
            'sem'       => $sem,
        ]);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V4,
            CURLOPT_USERAGENT      => 'CenLearn/2.0 (TechnoPal AutoSync)',
        ]);
        $raw = curl_exec($ch);
        curl_close($ch);
        if (!$raw) return null;
        $data = json_decode(trim($raw), true);
        return is_array($data) ? $data : null;
    }
}

if (!function_exists('cenlearn_tp_detect_school_term')) {
    /**
     * Detect the active institution-wide semester in TechnoPal for the academic year.
     * Checks whether Second Semester (sem=2) schedules exist in TechnoPal; caches for 10 minutes.
     */
    function cenlearn_tp_detect_school_term($ay = null) {
        if ($ay === null || $ay === '') {
            $ay = cenlearn_tp_current_ay();
        }
        if (!empty($GLOBALS['_cenlearn_tp_school_term'][$ay])) {
            return $GLOBALS['_cenlearn_tp_school_term'][$ay];
        }
        $cacheFile = cenlearn_tp_tmp_dir() . DIRECTORY_SEPARATOR . 'cenlearn_tp_school_term_' . md5($ay) . '.json';
        if (@is_file($cacheFile) && (time() - (int)@filemtime($cacheFile)) < 600) {
            $cached = json_decode((string)@file_get_contents($cacheFile), true);
            if (is_array($cached) && !empty($cached['sem'])) {
                $GLOBALS['_cenlearn_tp_school_term'][$ay] = $cached;
                return $cached;
            }
        }
        $probes = ['P005', 'P504', 'p060'];
        foreach ($probes as $probe) {
            $sem2 = cenlearn_tp_fetch_schedule($probe, $ay, '2');
            if (is_array($sem2) && !empty($sem2['ok']) && !empty($sem2['groups'])) {
                $term = [
                    'ay'       => $sem2['academic_year_name'] ?? $ay,
                    'sem'      => '2',
                    'sem_name' => $sem2['semester_name'] ?? 'Second Semester',
                ];
                $GLOBALS['_cenlearn_tp_school_term'][$ay] = $term;
                @file_put_contents($cacheFile, json_encode($term));
                return $term;
            }
        }
        foreach ($probes as $probe) {
            $sem1 = cenlearn_tp_fetch_schedule($probe, $ay, '1');
            if (is_array($sem1) && !empty($sem1['ok'])) {
                $term = [
                    'ay'       => $sem1['academic_year_name'] ?? $ay,
                    'sem'      => '1',
                    'sem_name' => $sem1['semester_name'] ?? 'First Semester',
                ];
                $GLOBALS['_cenlearn_tp_school_term'][$ay] = $term;
                @file_put_contents($cacheFile, json_encode($term));
                return $term;
            }
        }
        return ['ay' => $ay, 'sem' => '2', 'sem_name' => 'Second Semester'];
    }
}

if (!function_exists('cenlearn_tp_detect_term')) {
    /**
     * Detect the exact active semester in TechnoPal for this teacher.
     * Checks Second Semester (sem=2) first: if this teacher has 2nd-semester groups OR the institution
     * is already in Second Semester in TechnoPal, returns Second Semester; otherwise First Semester.
     */
    function cenlearn_tp_detect_term($teacher_code) {
        $ay = cenlearn_tp_current_ay();

        $sem2 = cenlearn_tp_fetch_schedule($teacher_code, $ay, '2');
        if (is_array($sem2) && !empty($sem2['ok']) && !empty($sem2['groups'])) {
            $term = [
                'ay'       => $sem2['academic_year_name'] ?? $ay,
                'sem'      => '2',
                'sem_name' => $sem2['semester_name'] ?? 'Second Semester',
            ];
            $GLOBALS['_cenlearn_tp_school_term'][$ay] = $term;
            $cacheFile = cenlearn_tp_tmp_dir() . DIRECTORY_SEPARATOR . 'cenlearn_tp_school_term_' . md5($ay) . '.json';
            @file_put_contents($cacheFile, json_encode($term));
            return $term;
        }

        if (is_array($sem2) && !empty($sem2['ok'])) {
            $schoolTerm = cenlearn_tp_detect_school_term($ay);
            if (is_array($schoolTerm) && ($schoolTerm['sem'] ?? '') === '2') {
                return [
                    'ay'       => $sem2['academic_year_name'] ?? $schoolTerm['ay'],
                    'sem'      => '2',
                    'sem_name' => $sem2['semester_name'] ?? 'Second Semester',
                ];
            }
        }

        $sem1 = cenlearn_tp_fetch_schedule($teacher_code, $ay, '1');
        if (is_array($sem1) && !empty($sem1['ok'])) {
            return [
                'ay'       => $sem1['academic_year_name'] ?? $ay,
                'sem'      => '1',
                'sem_name' => $sem1['semester_name'] ?? 'First Semester',
            ];
        }

        if (is_array($sem2) && !empty($sem2['ok'])) {
            return [
                'ay'       => $sem2['academic_year_name'] ?? $ay,
                'sem'      => '2',
                'sem_name' => $sem2['semester_name'] ?? 'Second Semester',
            ];
        }

        return null; // TechnoPal unreachable — do nothing
    }
}

if (!function_exists('cenlearn_tp_archive_first_semester')) {
    /** Archive this teacher's First Semester TechnoPal classes of the given academic year and unarchive Second Semester ones. */
    function cenlearn_tp_archive_first_semester($conn, $teacher_code, $ay) {
        $tc = $conn->real_escape_string($teacher_code);
        $a  = $conn->real_escape_string($ay);
        // Ensure any previously created Second Semester classes for this AY are active so sync re-claims them cleanly
        $conn->query("
            UPDATE classes
            SET is_archived = 0,
                archived_at = NULL
            WHERE UPPER(teacher_code) = UPPER('$tc')
              AND school_year = '$a'
              AND is_archived = 1
              AND (is_subject_only = 0 OR is_subject_only IS NULL)
              AND schedule_json LIKE '%technopal_schedule_codes%'
              AND JSON_UNQUOTE(JSON_EXTRACT(schedule_json, '$.semester')) = '2'
        ");
        $conn->query("
            UPDATE classes
            SET is_archived = 1,
                archived_at = IF(archived_at IS NULL, NOW(), archived_at)
            WHERE UPPER(teacher_code) = UPPER('$tc')
              AND school_year = '$a'
              AND (is_archived = 0 OR is_archived IS NULL)
              AND (is_subject_only = 0 OR is_subject_only IS NULL)
              AND schedule_json LIKE '%technopal_schedule_codes%'
              AND (JSON_UNQUOTE(JSON_EXTRACT(schedule_json, '$.semester')) IS NULL
                   OR JSON_UNQUOTE(JSON_EXTRACT(schedule_json, '$.semester')) = '1')
        ");
        return max(0, (int)$conn->affected_rows);
    }
}

if (!function_exists('cenlearn_tp_restore_first_semester')) {
    /**
     * Undo a premature switch to Second Semester (caused by TechnoPal pre-loaded rosters):
     * when First Semester is in session but this teacher has active Second Semester classes of the
     * same academic year, put the archived First Semester classes back. The sync that follows
     * re-claims the true classes and moves the premature Second Semester ones back to the archive.
     */
    function cenlearn_tp_restore_first_semester($conn, $teacher_code, $ay) {
        $tc = $conn->real_escape_string($teacher_code);
        $a  = $conn->real_escape_string($ay);
        $sem2 = $conn->query("
            SELECT id FROM classes
            WHERE UPPER(teacher_code) = UPPER('$tc')
              AND school_year = '$a'
              AND (is_archived = 0 OR is_archived IS NULL)
              AND (is_subject_only = 0 OR is_subject_only IS NULL)
              AND schedule_json LIKE '%technopal_schedule_codes%'
              AND JSON_UNQUOTE(JSON_EXTRACT(schedule_json, '$.semester')) = '2'
            LIMIT 1
        ");
        if (!$sem2 || $sem2->num_rows === 0) return 0;
        $conn->query("
            UPDATE classes
            SET is_archived = 0, archived_at = NULL
            WHERE UPPER(teacher_code) = UPPER('$tc')
              AND school_year = '$a'
              AND is_archived = 1
              AND (is_subject_only = 0 OR is_subject_only IS NULL)
              AND schedule_json LIKE '%technopal_schedule_codes%'
              AND JSON_UNQUOTE(JSON_EXTRACT(schedule_json, '$.semester')) = '1'
        ");
        return max(0, (int)$conn->affected_rows);
    }
}

if (!function_exists('cenlearn_tp_autosync_teacher')) {
    /** Full auto-sync for one teacher. Safe to call from web or CLI. */
    function cenlearn_tp_autosync_teacher($conn, $teacher_code) {
        $teacher_code = trim((string)$teacher_code);
        if ($teacher_code === '') return ['success' => false, 'msg' => 'Missing teacher code'];

        // Per-teacher lock so two syncs never run at the same time
        $lockFile = cenlearn_tp_tmp_dir() . DIRECTORY_SEPARATOR . 'cenlearn_tpsync_' . md5(strtoupper($teacher_code)) . '.lock';
        $lock = @fopen($lockFile, 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            return ['success' => false, 'msg' => 'Sync already running'];
        }

        try {
            if (!function_exists('cenlearn_sync_single_teacher')) {
                if (!defined('CENLEARN_SYNC_LIB_ONLY')) define('CENLEARN_SYNC_LIB_ONLY', true);
                include_once __DIR__ . '/../teacher/sync_subjects.php';
            }
            if (!function_exists('cenlearn_sync_single_teacher')) {
                return ['success' => false, 'msg' => 'Sync library not available'];
            }

            $term = cenlearn_tp_detect_term($teacher_code);
            if (!$term) return ['success' => false, 'msg' => 'TechnoPal unreachable'];

            $archivedSem1 = 0;
            $restoredSem1 = 0;
            if ($term['sem'] === '2') {
                // TechnoPal moved to Second Semester → move First Semester classes to archive first,
                // so the 2nd semester creates fresh classes instead of overwriting 1st semester ones.
                $archivedSem1 = cenlearn_tp_archive_first_semester($conn, $teacher_code, $term['ay']);
            } else {
                $restoredSem1 = cenlearn_tp_restore_first_semester($conn, $teacher_code, $term['ay']);
            }

            $res = cenlearn_sync_single_teacher($conn, $teacher_code, $term['ay'], $term['sem'], 1);
            $res['academic_year_name']      = $term['ay'];
            $res['semester_name']           = $term['sem_name'];
            $res['archived_first_semester'] = $archivedSem1;
            $res['restored_first_semester'] = $restoredSem1;
            return $res;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}

if (!function_exists('cenlearn_tp_autosync_trigger')) {
    /**
     * Throttled, non-blocking trigger for web pages.
     * Spawns the CLI worker in the background so the page never waits for TechnoPal.
     */
    function cenlearn_tp_autosync_trigger($conn, $teacher_code) {
        $teacher_code = trim((string)$teacher_code);
        if ($teacher_code === '') return;
        $key = strtoupper($teacher_code);
        $last = (int)($_SESSION['cenlearn_tp_autosync_at'][$key] ?? 0);
        if (time() - $last < CENLEARN_TP_AUTOSYNC_INTERVAL) return;
        $_SESSION['cenlearn_tp_autosync_at'][$key] = time();

        $worker = realpath(__DIR__ . '/../cron/technopal_autosync.php');
        $php = '';
        foreach ([PHP_BINDIR . DIRECTORY_SEPARATOR . 'php.exe', PHP_BINDIR . DIRECTORY_SEPARATOR . 'php', 'C:\\xampp\\php\\php.exe'] as $cand) {
            if (@is_file($cand)) { $php = $cand; break; }
        }

        if ($worker && $php && function_exists('popen')) {
            // Trigger a throttled all-faculty background sync if stale-semester classes exist
            // OR if the global faculty roster refresh is older than 60 minutes (keeps live enrollments fresh).
            $runAll = false;
            $schoolTerm = cenlearn_tp_detect_school_term();
            if (is_array($schoolTerm) && !empty($schoolTerm['ay']) && !empty($schoolTerm['sem'])) {
                $allStampFile = cenlearn_tp_tmp_dir() . DIRECTORY_SEPARATOR . 'cenlearn_tpsync_all_' . md5($schoolTerm['ay'] . '_' . $schoolTerm['sem']) . '.ts';
                $stampAge = @is_file($allStampFile) ? (time() - (int)@filemtime($allStampFile)) : PHP_INT_MAX;
                $needsPeriodic = ($stampAge >= 3600);

                $hasStaleSem = false;
                if (!$needsPeriodic && $stampAge >= CENLEARN_TP_AUTOSYNC_INTERVAL) {
                    $ayEsc  = $conn->real_escape_string($schoolTerm['ay']);
                    $semEsc = $conn->real_escape_string($schoolTerm['sem']);
                    $staleSemQ = $conn->query("
                        SELECT 1 FROM classes
                        WHERE (is_archived = 0 OR is_archived IS NULL)
                          AND (is_subject_only = 0 OR is_subject_only IS NULL)
                          AND school_year = '$ayEsc'
                          AND schedule_json LIKE '%technopal_schedule_codes%'
                          AND (JSON_UNQUOTE(JSON_EXTRACT(schedule_json, '$.semester')) IS NULL
                               OR JSON_UNQUOTE(JSON_EXTRACT(schedule_json, '$.semester')) != '$semEsc')
                        LIMIT 1
                    ");
                    $hasStaleSem = ($staleSemQ && $staleSemQ->num_rows > 0);
                }

                if ($needsPeriodic || $hasStaleSem) {
                    @file_put_contents($allStampFile, (string)time());
                    $runAll = true;
                }
            }

            $arg = $runAll ? '' : (' ' . escapeshellarg($teacher_code));
            if (stripos(PHP_OS, 'WIN') === 0) {
                @pclose(@popen('start "" /B "' . $php . '" "' . $worker . '"' . $arg . ' > NUL 2>&1', 'r'));
            } else {
                @exec(escapeshellarg($php) . ' ' . escapeshellarg($worker) . $arg . ' > /dev/null 2>&1 &');
            }
            return;
        }
        // Fallback: run inline
        cenlearn_tp_autosync_teacher($conn, $teacher_code);
    }
}
