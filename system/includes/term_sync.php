<?php
/**
 * CenLearn Synced Active Term Helper
 * Keeps the active grading term ('midterm' or 'final') connected across
 * Attendance, Class Record, Assignments, Quizzes, Quiz Creator, Live Class,
 * Class View, and Student Class Record.
 */

if (!function_exists('cenlearn_normalize_term')) {
    function cenlearn_normalize_term($rawTerm): string {
        $t = strtolower(trim((string)$rawTerm));
        if ($t === 'final' || $t === 'final_exam') return 'final';
        if ($t === 'midterm' || $t === 'midterm_exam') return 'midterm';
        return '';
    }
}

if (!function_exists('cenlearn_ensure_term_meta_table')) {
    function cenlearn_ensure_term_meta_table($conn): void {
        static $ensured = false;
        if ($ensured || !$conn) return;
        $ensured = true;
        @$conn->query("CREATE TABLE IF NOT EXISTS `system_meta` (
            `meta_key` varchar(50) NOT NULL,
            `meta_value` varchar(255) DEFAULT NULL,
            `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`meta_key`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
}

if (!function_exists('cenlearn_term_meta_key')) {
    function cenlearn_term_meta_key(string $userCode): string {
        $normUser = strtoupper(trim($userCode));
        if ($normUser === '') return '';
        return 'active_term_' . substr(md5($normUser), 0, 16);
    }
}

if (!function_exists('cenlearn_term_cookie_names')) {
    function cenlearn_term_cookie_names(string $userCode): array {
        $normUser = strtoupper(trim($userCode));
        if ($normUser === '') return [];
        $h = substr(md5($normUser), 0, 12);
        return ['cenlearn_term_' . $h, 'cenlearn_att_trm_' . $h];
    }
}

if (!function_exists('cenlearn_set_active_term')) {
    function cenlearn_set_active_term($conn, string $userCode, $rawTerm): string {
        $term = cenlearn_normalize_term($rawTerm);
        if ($term === '') return '';

        $normUser = strtoupper(trim($userCode));
        if ($normUser === '') return $term;

        $GLOBALS['cenlearn_synced_active_term'] = [];
        $GLOBALS['cenlearn_synced_active_term'][$normUser] = $term;
        $GLOBALS['cenlearn_synced_active_term'][$normUser . '|'] = $term;

        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION['cenlearn_active_term'][$normUser] = $term;
            $_SESSION['cenlearn_att_last_term'][$normUser] = $term;
        }

        if (!headers_sent()) {
            $opts = ['expires' => time() + (86400 * 30), 'path' => '/', 'samesite' => 'Lax'];
            foreach (cenlearn_term_cookie_names($normUser) as $cName) {
                @setcookie($cName, $term, $opts);
                $_COOKIE[$cName] = $term;
            }
        }

        if ($conn) {
            cenlearn_ensure_term_meta_table($conn);
            $mKey = $conn->real_escape_string(cenlearn_term_meta_key($normUser));
            $mVal = $conn->real_escape_string($term);
            @$conn->query("INSERT INTO `system_meta` (`meta_key`, `meta_value`, `updated_at`)
                VALUES ('$mKey', '$mVal', NOW())
                ON DUPLICATE KEY UPDATE `meta_value` = '$mVal', `updated_at` = NOW()");
        }

        return $term;
    }
}

if (!function_exists('cenlearn_get_active_term')) {
    function cenlearn_get_active_term($conn, string $userCode, string $fallbackUserCode = ''): string {
        $normUser     = strtoupper(trim($userCode));
        $normFallback = strtoupper(trim($fallbackUserCode));
        $cacheKey     = $normUser . '|' . $normFallback;

        if (isset($GLOBALS['cenlearn_synced_active_term'][$cacheKey])) {
            return $GLOBALS['cenlearn_synced_active_term'][$cacheKey];
        }
        if ($normFallback === '' && isset($GLOBALS['cenlearn_synced_active_term'][$normUser])) {
            return $GLOBALS['cenlearn_synced_active_term'][$normUser];
        }

        $userVal = '';
        $userTs  = 0;
        $fbVal   = '';
        $fbTs    = 0;

        if ($conn && ($normUser !== '' || $normFallback !== '')) {
            cenlearn_ensure_term_meta_table($conn);
            $keys = [];
            $uKey = cenlearn_term_meta_key($normUser);
            $fKey = ($normFallback !== '' && $normFallback !== $normUser) ? cenlearn_term_meta_key($normFallback) : '';
            if ($uKey !== '') $keys[] = "'" . $conn->real_escape_string($uKey) . "'";
            if ($fKey !== '') $keys[] = "'" . $conn->real_escape_string($fKey) . "'";

            if (!empty($keys)) {
                $q = @$conn->query("SELECT meta_key, meta_value, UNIX_TIMESTAMP(updated_at) AS ts FROM `system_meta` WHERE meta_key IN (" . implode(',', $keys) . ")");
                if ($q) {
                    while ($row = $q->fetch_assoc()) {
                        $val = cenlearn_normalize_term($row['meta_value'] ?? '');
                        $ts  = intval($row['ts'] ?? 0);
                        if ($val === '') continue;
                        if ($row['meta_key'] === $uKey) {
                            $userVal = $val;
                            $userTs  = $ts;
                        } elseif ($row['meta_key'] === $fKey) {
                            $fbVal = $val;
                            $fbTs  = $ts;
                        }
                    }
                }
            }
        }

        if ($fbVal !== '' && ($userVal === '' || $fbTs > $userTs)) {
            $resolved = $fbVal;
        } elseif ($userVal !== '') {
            $resolved = $userVal;
        } else {
            $resolved = '';
            if ($normUser !== '') {
                foreach (cenlearn_term_cookie_names($normUser) as $cName) {
                    $cv = cenlearn_normalize_term($_COOKIE[$cName] ?? '');
                    if ($cv !== '') { $resolved = $cv; break; }
                }
                if ($resolved === '') {
                    $sv = cenlearn_normalize_term($_SESSION['cenlearn_active_term'][$normUser] ?? ($_SESSION['cenlearn_att_last_term'][$normUser] ?? ''));
                    if ($sv !== '') $resolved = $sv;
                }
            }
            if ($resolved === '') $resolved = 'midterm';
        }

        $GLOBALS['cenlearn_synced_active_term'][$cacheKey] = $resolved;
        if ($normFallback === '') {
            $GLOBALS['cenlearn_synced_active_term'][$normUser] = $resolved;
        }
        return $resolved;
    }
}

if (!function_exists('cenlearn_class_term_meta_key')) {
    function cenlearn_class_term_meta_key(int $classId): string {
        return $classId > 0 ? ('class_term_' . $classId) : '';
    }
}

if (!function_exists('cenlearn_set_class_term')) {
    function cenlearn_set_class_term($conn, int $classId, $rawTerm, string $userCode = ''): string {
        $term = cenlearn_normalize_term($rawTerm);
        if ($term === '') return '';

        // Identify the teacher who owns this class so all of that teacher's classes stay synced to the same term
        $ownerTeacher = '';
        if ($classId > 0 && $conn) {
            $cq = @$conn->query("SELECT teacher_code FROM `classes` WHERE id = $classId LIMIT 1");
            if ($cq && ($crow = $cq->fetch_assoc())) {
                $ownerTeacher = trim((string)($crow['teacher_code'] ?? ''));
            }
        }
        if ($ownerTeacher === '' && $userCode !== '') {
            $ownerTeacher = trim($userCode);
        }

        if ($classId > 0) {
            $targetClassIds = [$classId => $classId];
            if ($conn && $ownerTeacher !== '') {
                $ownerEsc = $conn->real_escape_string(strtoupper($ownerTeacher));
                $allQ = @$conn->query("SELECT id FROM `classes` WHERE UPPER(TRIM(teacher_code)) = '$ownerEsc'");
                if ($allQ) {
                    while ($r = $allQ->fetch_assoc()) {
                        $cid = intval($r['id'] ?? 0);
                        if ($cid > 0) {
                            $targetClassIds[$cid] = $cid;
                        }
                    }
                }
            }

            foreach ($targetClassIds as $cid) {
                $GLOBALS['cenlearn_synced_class_term'][$cid] = $term;
                $_COOKIE['cenlearn_cls_trm_' . $cid] = $term;
            }

            $cName = 'cenlearn_cls_trm_' . $classId;
            if (!headers_sent()) {
                $opts = ['expires' => time() + (86400 * 30), 'path' => '/', 'samesite' => 'Lax'];
                @setcookie($cName, $term, $opts);
            }

            if ($conn) {
                cenlearn_ensure_term_meta_table($conn);
                $mVal = $conn->real_escape_string($term);
                $valuesSql = [];
                foreach ($targetClassIds as $cid) {
                    $mKey = $conn->real_escape_string(cenlearn_class_term_meta_key($cid));
                    $valuesSql[] = "('$mKey', '$mVal', NOW())";
                }
                if (!empty($valuesSql)) {
                    @$conn->query("INSERT INTO `system_meta` (`meta_key`, `meta_value`, `updated_at`)
                        VALUES " . implode(', ', $valuesSql) . "
                        ON DUPLICATE KEY UPDATE `meta_value` = VALUES(`meta_value`), `updated_at` = NOW()");
                }
            }

            if ($ownerTeacher !== '') {
                cenlearn_set_active_term($conn, $ownerTeacher, $term);
            }
        } elseif ($userCode !== '') {
            cenlearn_set_active_term($conn, $userCode, $term);
        }

        return $term;
    }
}

if (!function_exists('cenlearn_get_class_term')) {
    function cenlearn_get_class_term($conn, int $classId, string $fallbackUserCode = ''): string {
        if ($classId <= 0) {
            return $fallbackUserCode !== '' ? cenlearn_get_active_term($conn, $fallbackUserCode) : 'midterm';
        }

        if (isset($GLOBALS['cenlearn_synced_class_term'][$classId])) {
            return $GLOBALS['cenlearn_synced_class_term'][$classId];
        }

        $resolved = '';
        if ($conn) {
            cenlearn_ensure_term_meta_table($conn);
            $mKey = $conn->real_escape_string(cenlearn_class_term_meta_key($classId));
            $q = @$conn->query("SELECT meta_value FROM `system_meta` WHERE meta_key = '$mKey' LIMIT 1");
            if ($q && ($row = $q->fetch_assoc())) {
                $resolved = cenlearn_normalize_term($row['meta_value'] ?? '');
            }
        }

        if ($resolved === '') {
            $cName = 'cenlearn_cls_trm_' . $classId;
            $resolved = cenlearn_normalize_term($_COOKIE[$cName] ?? '');
        }

        if ($resolved === '' && $conn) {
            $ownerTeacher = '';
            $cq = @$conn->query("SELECT teacher_code FROM `classes` WHERE id = $classId LIMIT 1");
            if ($cq && ($crow = $cq->fetch_assoc())) {
                $ownerTeacher = trim((string)($crow['teacher_code'] ?? ''));
            }
            if ($ownerTeacher === '' && $fallbackUserCode !== '') {
                $ownerTeacher = trim($fallbackUserCode);
            }
            if ($ownerTeacher !== '') {
                $resolved = cenlearn_get_active_term($conn, $ownerTeacher);
            }
        }

        if ($resolved === '') {
            $resolved = 'midterm';
        }

        $GLOBALS['cenlearn_synced_class_term'][$classId] = $resolved;
        return $resolved;
    }
}
