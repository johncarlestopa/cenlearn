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

if (!function_exists('cenlearn_tp_detect_term')) {
    /**
     * Detect the active term from TechnoPal.
     * Second Semester is active when TechnoPal has the 2nd semester for this academic year
     * AND the teacher already has schedule groups in it. Otherwise First Semester.
     */
    function cenlearn_tp_detect_term($teacher_code) {
        $ay = cenlearn_tp_current_ay();

        $sem2 = cenlearn_tp_fetch_schedule($teacher_code, $ay, '2');
        if (is_array($sem2) && !empty($sem2['ok']) && !empty($sem2['groups'])) {
            return [
                'ay'       => $sem2['academic_year_name'] ?? $ay,
                'sem'      => '2',
                'sem_name' => $sem2['semester_name'] ?? 'Second Semester',
            ];
        }

        $sem1 = cenlearn_tp_fetch_schedule($teacher_code, $ay, '1');
        if (is_array($sem1) && !empty($sem1['ok'])) {
            return [
                'ay'       => $sem1['academic_year_name'] ?? $ay,
                'sem'      => '1',
                'sem_name' => $sem1['semester_name'] ?? 'First Semester',
            ];
        }
        return null; // TechnoPal unreachable — do nothing
    }
}

if (!function_exists('cenlearn_tp_archive_first_semester')) {
    /** Archive this teacher's First Semester TechnoPal classes of the given academic year. */
    function cenlearn_tp_archive_first_semester($conn, $teacher_code, $ay) {
        $tc = $conn->real_escape_string($teacher_code);
        $a  = $conn->real_escape_string($ay);
        $conn->query("
            UPDATE classes
            SET is_archived = 1,
                archived_at = IF(archived_at IS NULL, NOW(), archived_at)
            WHERE teacher_code = '$tc'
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

if (!function_exists('cenlearn_tp_autosync_teacher')) {
    /** Full auto-sync for one teacher. Safe to call from web or CLI. */
    function cenlearn_tp_autosync_teacher($conn, $teacher_code) {
        $teacher_code = trim((string)$teacher_code);
        if ($teacher_code === '') return ['success' => false, 'msg' => 'Missing teacher code'];

        // Per-teacher lock so two syncs never run at the same time
        $lockFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cenlearn_tpsync_' . md5(strtoupper($teacher_code)) . '.lock';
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
            if ($term['sem'] === '2') {
                // TechnoPal moved to Second Semester → move First Semester classes to archive first,
                // so the 2nd semester creates fresh classes instead of overwriting 1st semester ones.
                $archivedSem1 = cenlearn_tp_archive_first_semester($conn, $teacher_code, $term['ay']);
            }

            $res = cenlearn_sync_single_teacher($conn, $teacher_code, $term['ay'], $term['sem'], 1);
            $res['academic_year_name']      = $term['ay'];
            $res['semester_name']           = $term['sem_name'];
            $res['archived_first_semester'] = $archivedSem1;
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
            $arg = escapeshellarg($teacher_code);
            if (stripos(PHP_OS, 'WIN') === 0) {
                @pclose(@popen('start "" /B "' . $php . '" "' . $worker . '" ' . $arg . ' > NUL 2>&1', 'r'));
            } else {
                @exec(escapeshellarg($php) . ' ' . escapeshellarg($worker) . ' ' . $arg . ' > /dev/null 2>&1 &');
            }
            return;
        }
        // Fallback: run inline
        cenlearn_tp_autosync_teacher($conn, $teacher_code);
    }
}
