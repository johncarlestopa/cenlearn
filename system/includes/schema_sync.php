<?php
/**
 * CenLearn Unified Schema Manager & Migration Sync
 * =================================================
 * Runs all table creations and column migrations idempotently.
 * Cached to execute only once per version or on explicit ?migrate=1 request,
 * keeping normal page reloads and API responses blazing fast (0ms DDL overhead).
 */

if (!defined('CENLEARN_SCHEMA_VERSION')) {
    define('CENLEARN_SCHEMA_VERSION', 22);
}

if (!function_exists('cenlearn_sync_schema')) {
    function cenlearn_sync_schema($conn, $force = false) {
        if (!$conn || $conn->connect_error) {
            return;
        }

        // Check if schema is already up to date in session or database
        if (!$force && !empty($_SESSION['cenlearn_schema_synced_v']) && $_SESSION['cenlearn_schema_synced_v'] >= CENLEARN_SCHEMA_VERSION) {
            return;
        }

        try {
            // 1. Ensure system settings / version table exists
            $conn->query("CREATE TABLE IF NOT EXISTS `system_meta` (
                `meta_key` varchar(50) NOT NULL,
                `meta_value` varchar(255) DEFAULT NULL,
                `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`meta_key`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

            if (!$force) {
                $vq = $conn->query("SELECT meta_value FROM `system_meta` WHERE meta_key='schema_version' LIMIT 1");
                if ($vq && $vq->num_rows > 0) {
                    $curVer = (int)$vq->fetch_assoc()['meta_value'];
                    if ($curVer >= CENLEARN_SCHEMA_VERSION) {
                        $_SESSION['cenlearn_schema_synced_v'] = $curVer;
                        return;
                    }
                }
            }

            // 2. Core Tables Creation (Complete 34 Tables)
            $tables = [
                // Users Master Table
                "CREATE TABLE IF NOT EXISTS `users` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `user_code` varchar(50) NOT NULL,
                    `password_hash` varchar(255) NOT NULL,
                    `first_name` varchar(50) NOT NULL,
                    `middle_name` varchar(50) DEFAULT NULL,
                    `last_name` varchar(50) NOT NULL,
                    `email_address` varchar(100) DEFAULT NULL,
                    `cp_number` varchar(20) DEFAULT NULL,
                    `address` text DEFAULT NULL,
                    `gender` varchar(10) DEFAULT NULL,
                    `year_level` int(11) DEFAULT 0,
                    `section` varchar(20) DEFAULT NULL,
                    `program_code` varchar(20) DEFAULT NULL,
                    `program_description` varchar(150) DEFAULT NULL,
                    `rfid` varchar(50) DEFAULT NULL,
                    `user_group` varchar(20) NOT NULL DEFAULT 'STUDENT',
                    `is_active` tinyint(1) NOT NULL DEFAULT 1,
                    `last_login` datetime DEFAULT NULL,
                    `graduated_at` datetime DEFAULT NULL,
                    `user_status` varchar(20) DEFAULT 'enrolled',
                    `session_token` varchar(64) DEFAULT NULL,
                    `api_cached_at` datetime DEFAULT NULL,
                    `admin_override` tinyint(1) DEFAULT 0,
                    `department` varchar(20) DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `user_code` (`user_code`),
                    KEY `idx_user_group` (`user_group`),
                    KEY `idx_program` (`program_code`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

                // Classes Master Table
                "CREATE TABLE IF NOT EXISTS `classes` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `class_code` varchar(50) NOT NULL,
                    `class_name` varchar(100) NOT NULL,
                    `subject` varchar(100) DEFAULT NULL,
                    `section` varchar(20) DEFAULT NULL,
                    `year_level` int(11) DEFAULT 0,
                    `program_code` varchar(20) DEFAULT NULL,
                    `teacher_code` varchar(50) NOT NULL,
                    `schedule_json` text DEFAULT NULL,
                    `schedule_room` varchar(50) DEFAULT NULL,
                    `school_year` varchar(20) DEFAULT NULL,
                    `is_archived` tinyint(1) NOT NULL DEFAULT 0,
                    `archived_at` datetime DEFAULT NULL,
                    `is_subject_only` tinyint(1) NOT NULL DEFAULT 0,
                    `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    KEY `teacher_code` (`teacher_code`),
                    KEY `idx_classes_archived` (`is_archived`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

                // Class Members
                "CREATE TABLE IF NOT EXISTS `class_members` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `class_id` int(11) NOT NULL,
                    `user_code` varchar(50) NOT NULL,
                    `joined_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `class_user` (`class_id`,`user_code`),
                    KEY `idx_user_code` (`user_code`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

                // Student Study Plan History
                "CREATE TABLE IF NOT EXISTS `student_study_plan_history` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `student_code` varchar(50) NOT NULL,
                    `overall_risk` varchar(50) NOT NULL DEFAULT 'on_track',
                    `risk_score` int(11) NOT NULL DEFAULT 0,
                    `recommendations_json` text DEFAULT NULL,
                    `topic_plans_json` longtext DEFAULT NULL,
                    `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    KEY `idx_student_plan` (`student_code`, `created_at`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

                // Student Weak Topics
                "CREATE TABLE IF NOT EXISTS `student_weak_topics` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `student_code` varchar(50) NOT NULL,
                    `topic` varchar(255) NOT NULL,
                    `error_count` int(11) NOT NULL DEFAULT 1,
                    `last_missed_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    `recommended_review` text DEFAULT NULL,
                    `status` enum('active','resolved') NOT NULL DEFAULT 'active',
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `student_topic_weak` (`student_code`,`topic`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

                // Teacher Violations
                "CREATE TABLE IF NOT EXISTS `teacher_violations` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `teacher_code` varchar(50) NOT NULL,
                    `quiz_id` int(11) NOT NULL,
                    `quiz_title` varchar(200) NOT NULL,
                    `rule_broken` varchar(100) NOT NULL,
                    `reason` text NOT NULL,
                    `irrelevance_pct` decimal(5,2) DEFAULT NULL,
                    `status` enum('flagged','dismissed','resolved') NOT NULL DEFAULT 'flagged',
                    `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    `reviewed_at` datetime DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    KEY `idx_teacher_viol` (`teacher_code`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

                // Summative Tests
                "CREATE TABLE IF NOT EXISTS `summative_tests` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `class_id` int(11) NOT NULL,
                    `teacher_code` varchar(50) NOT NULL,
                    `title` varchar(200) NOT NULL,
                    `description` text DEFAULT NULL,
                    `due_date` datetime DEFAULT NULL,
                    `time_limit` int(11) DEFAULT 60,
                    `term` varchar(20) NOT NULL DEFAULT 'midterm',
                    `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    KEY `class_id` (`class_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

                // Summative Questions
                "CREATE TABLE IF NOT EXISTS `summative_questions` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `test_id` int(11) NOT NULL,
                    `topic` varchar(255) DEFAULT NULL,
                    `question_text` text NOT NULL,
                    `question_type` varchar(30) NOT NULL DEFAULT 'multiple_choice',
                    `options` text DEFAULT NULL,
                    `correct_answer` text DEFAULT NULL,
                    `points` int(11) NOT NULL DEFAULT 1,
                    `sort_order` int(11) DEFAULT 0,
                    PRIMARY KEY (`id`),
                    KEY `test_id` (`test_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

                // Summative Submissions
                "CREATE TABLE IF NOT EXISTS `summative_submissions` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `test_id` int(11) NOT NULL,
                    `student_code` varchar(50) NOT NULL,
                    `answers` text DEFAULT NULL,
                    `score` decimal(5,2) DEFAULT NULL,
                    `total_points` int(11) DEFAULT NULL,
                    `essay_scores` text DEFAULT NULL,
                    `submitted_at` datetime DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `test_student` (`test_id`,`student_code`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
                // Assignments
                "CREATE TABLE IF NOT EXISTS `assignments` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `class_id` int(11) NOT NULL,
                    `teacher_code` varchar(50) NOT NULL,
                    `title` varchar(200) NOT NULL,
                    `instructions` text DEFAULT NULL,
                    `points` int(11) DEFAULT 100,
                    `due_date` datetime DEFAULT NULL,
                    `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    `term` varchar(20) NOT NULL DEFAULT 'midterm',
                    PRIMARY KEY (`id`),
                    KEY `class_id` (`class_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

                // Assignment Submissions
                "CREATE TABLE IF NOT EXISTS `assignment_submissions` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `assignment_id` int(11) NOT NULL,
                    `student_code` varchar(50) NOT NULL,
                    `file_name` varchar(255) DEFAULT NULL,
                    `original_name` varchar(255) DEFAULT NULL,
                    `file_size` int(11) DEFAULT NULL,
                    `remarks` text DEFAULT NULL,
                    `grade` decimal(5,2) DEFAULT NULL,
                    `submitted_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `assign_student` (`assignment_id`,`student_code`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

                // Quizzes
                "CREATE TABLE IF NOT EXISTS `quizzes` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `class_id` int(11) NOT NULL DEFAULT 0,
                    `teacher_code` varchar(50) NOT NULL,
                    `title` varchar(200) NOT NULL,
                    `instructions` text DEFAULT NULL,
                    `time_limit` int(11) DEFAULT NULL,
                    `due_date` datetime DEFAULT NULL,
                    `start_date` datetime DEFAULT NULL,
                    `is_active` tinyint(1) DEFAULT 1,
                    `shuffle_questions` tinyint(1) DEFAULT 0,
                    `shuffle_answers` tinyint(1) DEFAULT 0,
                    `term` varchar(20) NOT NULL DEFAULT 'midterm',
                    `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

                // Quiz Questions
                "CREATE TABLE IF NOT EXISTS `quiz_questions` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `quiz_id` int(11) NOT NULL,
                    `topic` varchar(255) DEFAULT NULL,
                    `question_text` text NOT NULL,
                    `question_type` varchar(30) NOT NULL DEFAULT 'multiple_choice',
                    `options` text DEFAULT NULL,
                    `correct_answer` text DEFAULT NULL,
                    `points` int(11) NOT NULL DEFAULT 1,
                    PRIMARY KEY (`id`),
                    KEY `quiz_id` (`quiz_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

                // Quiz Submissions
                "CREATE TABLE IF NOT EXISTS `quiz_submissions` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `quiz_id` int(11) NOT NULL,
                    `student_code` varchar(50) NOT NULL,
                    `answers` text DEFAULT NULL,
                    `score` decimal(5,2) DEFAULT NULL,
                    `total_points` int(11) DEFAULT NULL,
                    `tab_switches` int(11) DEFAULT 0,
                    `fullscreen_exits` int(11) DEFAULT 0,
                    `essay_scores` text DEFAULT NULL,
                    `submitted_at` datetime DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `quiz_student` (`quiz_id`,`student_code`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

                // Quiz Attempts
                "CREATE TABLE IF NOT EXISTS `quiz_attempts` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `quiz_id` int(11) NOT NULL,
                    `student_code` varchar(50) NOT NULL,
                    `start_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    `last_heartbeat` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    `total_paused_seconds` int(11) NOT NULL DEFAULT 0,
                    `status` enum('in_progress','completed','timed_out') NOT NULL DEFAULT 'in_progress',
                    PRIMARY KEY (`id`),
                    KEY `quiz_student_attempt` (`quiz_id`,`student_code`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

                // Quiz Retake Permissions
                "CREATE TABLE IF NOT EXISTS `quiz_retake_permissions` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `quiz_id` int(11) NOT NULL,
                    `student_code` varchar(50) NOT NULL,
                    `granted_by` varchar(50) DEFAULT NULL,
                    `granted_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    `is_used` tinyint(1) NOT NULL DEFAULT 0,
                    `used_at` datetime DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `idx_quiz_student_retake` (`quiz_id`,`student_code`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

                // Live Sessions
                "CREATE TABLE IF NOT EXISTS `live_sessions` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `class_id` int(11) NOT NULL,
                    `teacher_code` varchar(50) NOT NULL,
                    `room_id` varchar(100) NOT NULL,
                    `title` varchar(200) DEFAULT NULL,
                    `scheduled_at` datetime DEFAULT NULL,
                    `started_at` datetime DEFAULT NULL,
                    `ended_at` datetime DEFAULT NULL,
                    `status` enum('scheduled','live','ended') NOT NULL DEFAULT 'scheduled',
                    `term` varchar(20) NOT NULL DEFAULT 'midterm',
                    `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    KEY `class_id` (`class_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

                // Live Admission
                "CREATE TABLE IF NOT EXISTS `live_admission` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `session_id` int(11) NOT NULL,
                    `student_code` varchar(50) NOT NULL,
                    `status` enum('waiting','admitted','rejected') NOT NULL DEFAULT 'waiting',
                    `requested_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `session_student` (`session_id`,`student_code`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

                // Live Attendance
                "CREATE TABLE IF NOT EXISTS `live_attendance` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `session_id` int(11) NOT NULL,
                    `student_code` varchar(50) NOT NULL,
                    `joined_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    `left_at` datetime DEFAULT NULL,
                    `duration_minutes` int(11) DEFAULT 0,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `session_student_att` (`session_id`,`student_code`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

                // Live Peers
                "CREATE TABLE IF NOT EXISTS `live_peers` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `session_id` int(11) NOT NULL,
                    `user_code` varchar(50) NOT NULL,
                    `peer_id` varchar(100) NOT NULL,
                    `role` varchar(20) NOT NULL DEFAULT 'student',
                    `is_video_on` tinyint(1) NOT NULL DEFAULT 1,
                    `is_audio_on` tinyint(1) NOT NULL DEFAULT 1,
                    `is_screen_on` tinyint(1) NOT NULL DEFAULT 0,
                    `is_hand_raised` tinyint(1) NOT NULL DEFAULT 0,
                    `last_heartbeat` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `session_user` (`session_id`,`user_code`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",


                // Class Record Columns
                "CREATE TABLE IF NOT EXISTS `class_record_columns` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `class_id` int(11) NOT NULL,
                    `component` enum('written','performance','exam') NOT NULL,
                    `title` varchar(100) NOT NULL,
                    `max_score` decimal(6,2) NOT NULL DEFAULT 100,
                    `sort_order` int(11) DEFAULT 0,
                    `session_id` int(11) DEFAULT NULL,
                    `quiz_id` int(11) DEFAULT NULL,
                    `assignment_id` int(11) DEFAULT NULL,
                    `term` varchar(20) NOT NULL DEFAULT 'midterm',
                    `is_f2f` tinyint(1) NOT NULL DEFAULT 0,
                    `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    KEY `class_id` (`class_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

                // Class Record Scores
                "CREATE TABLE IF NOT EXISTS `class_record_scores` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `column_id` int(11) NOT NULL,
                    `class_id` int(11) NOT NULL,
                    `student_code` varchar(50) NOT NULL,
                    `score` decimal(6,2) DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `col_student` (`column_id`,`student_code`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

                // Class Record Weights
                "CREATE TABLE IF NOT EXISTS `class_record_weights` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `class_id` int(11) NOT NULL,
                    `written_pct` int(11) NOT NULL DEFAULT 20,
                    `performance_pct` int(11) NOT NULL DEFAULT 20,
                    `exam_pct` int(11) NOT NULL DEFAULT 40,
                    `attendance_pct` int(11) NOT NULL DEFAULT 10,
                    `deportment_pct` int(11) NOT NULL DEFAULT 10,
                    `grading_method` varchar(20) NOT NULL DEFAULT 'sum_of_points',
                    `base_grade` int(11) NOT NULL DEFAULT 50,
                    `midterm_weight` int(11) NOT NULL DEFAULT 40,
                    `final_weight` int(11) NOT NULL DEFAULT 60,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `class_id` (`class_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

                // Published Grades
                "CREATE TABLE IF NOT EXISTS `published_grades` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `class_id` int(11) NOT NULL,
                    `term` varchar(20) NOT NULL,
                    `student_code` varchar(50) NOT NULL,
                    `grade` decimal(6,2) DEFAULT NULL,
                    `transmuted` varchar(10) DEFAULT NULL,
                    `remarks` varchar(20) DEFAULT NULL,
                    `published_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `class_term_student` (`class_id`,`term`,`student_code`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

                // Class Modules
                "CREATE TABLE IF NOT EXISTS `class_modules` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `class_id` int(11) NOT NULL,
                    `teacher_code` varchar(50) NOT NULL,
                    `title` varchar(200) NOT NULL,
                    `description` text DEFAULT NULL,
                    `filename` varchar(255) NOT NULL,
                    `original_name` varchar(255) DEFAULT NULL,
                    `file_size` int(11) DEFAULT NULL,
                    `file_type` varchar(100) DEFAULT NULL,
                    `folder_id` int(11) DEFAULT NULL,
                    `term` varchar(20) NOT NULL DEFAULT 'midterm',
                    `topic` varchar(255) DEFAULT NULL,
                    `uploaded_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    KEY `class_id` (`class_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

                // Material Folders
                "CREATE TABLE IF NOT EXISTS `class_material_folders` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `class_id` int(11) NOT NULL,
                    `teacher_code` varchar(50) NOT NULL,
                    `name` varchar(100) NOT NULL,
                    `color` varchar(20) DEFAULT '#1792bb',
                    `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    KEY `class_id` (`class_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

                // Material Repository
                "CREATE TABLE IF NOT EXISTS `material_repository` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `teacher_code` varchar(50) NOT NULL,
                    `title` varchar(200) NOT NULL,
                    `description` text DEFAULT NULL,
                    `filename` varchar(255) NOT NULL,
                    `original_name` varchar(255) DEFAULT NULL,
                    `file_size` int(11) DEFAULT NULL,
                    `file_type` varchar(100) DEFAULT NULL,
                    `subject` varchar(100) DEFAULT NULL,
                    `program_code` varchar(20) DEFAULT NULL,
                    `topic` varchar(255) DEFAULT NULL,
                    `uploaded_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    KEY `teacher_code` (`teacher_code`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

                // Class Module Links
                "CREATE TABLE IF NOT EXISTS `class_module_links` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `class_id` int(11) NOT NULL,
                    `repo_id` int(11) NOT NULL,
                    `term` varchar(20) NOT NULL DEFAULT 'midterm',
                    `folder_id` int(11) DEFAULT NULL,
                    `linked_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `class_repo_term` (`class_id`,`repo_id`,`term`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

                // Material Analysis
                "CREATE TABLE IF NOT EXISTS `class_material_analysis` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `class_id` int(11) NOT NULL,
                    `module_id` int(11) NOT NULL,
                    `title` varchar(200) NOT NULL,
                    `filename` varchar(255) NOT NULL,
                    `topics_json` text DEFAULT NULL,
                    `keywords_json` text DEFAULT NULL,
                    `definitions_json` text DEFAULT NULL,
                    `objectives_json` text DEFAULT NULL,
                    `formulas_json` text DEFAULT NULL,
                    `dates_json` text DEFAULT NULL,
                    `people_json` text DEFAULT NULL,
                    `terms_json` text DEFAULT NULL,
                    `extracted_text` mediumtext DEFAULT NULL,
                    `analyzed_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `class_module_unique` (`class_id`,`module_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

                // Login Attempts (Security / Rate Limiter)
                "CREATE TABLE IF NOT EXISTS `login_attempts` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `identifier` varchar(150) NOT NULL,
                    `attempted_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    KEY `identifier` (`identifier`),
                    KEY `attempted_at` (`attempted_at`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

                // Topic Performance
                "CREATE TABLE IF NOT EXISTS `topic_performance` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `student_code` varchar(50) NOT NULL,
                    `topic` varchar(255) NOT NULL,
                    `class_id` int(11) NOT NULL,
                    `total_questions` int(11) NOT NULL DEFAULT 0,
                    `correct_answers` int(11) NOT NULL DEFAULT 0,
                    `score_pct` decimal(5,2) NOT NULL DEFAULT 0.00,
                    `attempts` int(11) NOT NULL DEFAULT 1,
                    `last_updated` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `student_topic_class` (`student_code`,`topic`,`class_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

                // Class Topic Difficulty
                "CREATE TABLE IF NOT EXISTS `class_topic_difficulty` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `class_id` int(11) NOT NULL,
                    `topic` varchar(255) NOT NULL,
                    `avg_score_pct` decimal(5,2) NOT NULL DEFAULT 0.00,
                    `students_attempted` int(11) NOT NULL DEFAULT 0,
                    `difficulty_label` varchar(20) NOT NULL DEFAULT 'Moderate',
                    `last_updated` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `class_topic` (`class_id`,`topic`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",


                // Attendance Sessions & Records
                "CREATE TABLE IF NOT EXISTS `class_attendance_sessions` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `class_id` int(11) NOT NULL,
                    `teacher_code` varchar(50) NOT NULL,
                    `title` varchar(150) NOT NULL DEFAULT '',
                    `attendance_date` date NOT NULL,
                    `term` varchar(20) NOT NULL DEFAULT 'midterm',
                    `remarks` text DEFAULT NULL,
                    `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    KEY `class_id` (`class_id`),
                    KEY `idx_class_date` (`class_id`,`attendance_date`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

                "CREATE TABLE IF NOT EXISTS `class_attendance_records` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `session_id` int(11) NOT NULL,
                    `class_id` int(11) NOT NULL DEFAULT 0,
                    `student_code` varchar(50) NOT NULL,
                    `status` enum('present','late','absent','excused') NOT NULL DEFAULT 'present',
                    `remarks` varchar(255) DEFAULT NULL,
                    `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `session_student_rec` (`session_id`,`student_code`),
                    KEY `idx_session` (`session_id`),
                    KEY `idx_student` (`student_code`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

                "CREATE TABLE IF NOT EXISTS `class_record_columns` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `class_id` int(11) NOT NULL,
                    `term` varchar(20) NOT NULL DEFAULT 'midterm',
                    `component` varchar(50) NOT NULL DEFAULT 'performance',
                    `title` varchar(100) NOT NULL,
                    `max_score` decimal(6,2) NOT NULL DEFAULT 100.00,
                    `sort_order` int(11) DEFAULT 0,
                    `session_id` int(11) DEFAULT NULL,
                    `quiz_id` int(11) DEFAULT NULL,
                    `assignment_id` int(11) DEFAULT NULL,
                    `is_f2f` tinyint(1) NOT NULL DEFAULT 0,
                    `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    KEY `class_id` (`class_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

                "CREATE TABLE IF NOT EXISTS `class_record_scores` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `column_id` int(11) NOT NULL,
                    `class_id` int(11) NOT NULL,
                    `student_code` varchar(50) NOT NULL,
                    `score` decimal(6,2) DEFAULT NULL,
                    `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `col_student` (`column_id`,`student_code`),
                    KEY `column_id` (`column_id`),
                    KEY `class_id` (`class_id`),
                    KEY `student_code` (`student_code`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

                // Teacher Study Recommendations (Decision-Support AI Tracking)
                "CREATE TABLE IF NOT EXISTS `teacher_study_recommendations` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `class_id` int(11) NOT NULL,
                    `student_code` varchar(50) NOT NULL,
                    `topic` varchar(255) NOT NULL,
                    `predicted_priority` varchar(20) DEFAULT NULL,
                    `teacher_priority` varchar(20) DEFAULT NULL,
                    `predicted_learning_need` varchar(100) DEFAULT NULL,
                    `teacher_learning_need` varchar(100) DEFAULT NULL,
                    `predicted_hours` decimal(4,1) DEFAULT NULL,
                    `teacher_hours` decimal(4,1) DEFAULT NULL,
                    `predicted_days` int(11) DEFAULT NULL,
                    `teacher_days` int(11) DEFAULT NULL,
                    `teacher_action` enum('approved','modified','rejected') NOT NULL DEFAULT 'approved',
                    `teacher_remarks` text DEFAULT NULL,
                    `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    `reviewed_at` datetime DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    KEY `idx_rec_class_stu` (`class_id`,`student_code`),
                    KEY `idx_rec_topic` (`topic`),
                    KEY `idx_rec_action` (`teacher_action`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

                // 35. Personalized Adaptive Study Plan Records
                "CREATE TABLE IF NOT EXISTS `study_plan_records` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `student_id` int(11) DEFAULT NULL,
                    `student_code` varchar(50) NOT NULL,
                    `class_id` int(11) NOT NULL,
                    `subject_id` int(11) DEFAULT NULL,
                    `topic_id` int(11) DEFAULT NULL,
                    `topic_name` varchar(255) NOT NULL,
                    `baseline_score` decimal(5,2) NOT NULL DEFAULT 0.00,
                    `target_score` decimal(5,2) NOT NULL DEFAULT 80.00,
                    `learning_need` enum('REMEDIATION','REINFORCEMENT','ENRICHMENT') NOT NULL DEFAULT 'REINFORCEMENT',
                    `priority` enum('HIGH','MEDIUM','LOW') NOT NULL DEFAULT 'MEDIUM',
                    `recommended_hours` decimal(4,1) NOT NULL DEFAULT 2.0,
                    `recommended_days` int(11) NOT NULL DEFAULT 4,
                    `learning_objective` text NOT NULL,
                    `reason` text NOT NULL,
                    `model_version` varchar(50) DEFAULT 'v2.0-adaptive',
                    `model_confidence` decimal(5,2) DEFAULT NULL,
                    `status` enum('NOT_STARTED','IN_PROGRESS','COMPLETED','PARTIALLY_COMPLETED','ABANDONED') NOT NULL DEFAULT 'NOT_STARTED',
                    `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    `completed_at` datetime DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    KEY `idx_spr_stu` (`student_code`),
                    KEY `idx_spr_class` (`class_id`),
                    KEY `idx_spr_topic` (`topic_name`),
                    KEY `idx_spr_status` (`status`),
                    KEY `idx_spr_class_stu_topic` (`class_id`, `student_code`, `topic_name`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

                // 36. Day-by-Day Adaptive Study Plan Activities
                "CREATE TABLE IF NOT EXISTS `study_plan_activities` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `study_plan_id` int(11) NOT NULL,
                    `day_number` int(11) NOT NULL DEFAULT 1,
                    `activity_type` enum('MODULE_REVIEW','CONCEPT_REVIEW','GUIDED_EXAMPLE','BASIC_PRACTICE','TARGETED_PRACTICE','QUIZ','MISTAKE_REVIEW','REASSESSMENT','ADVANCED_READING','CHALLENGE_ACTIVITY','APPLICATION') NOT NULL,
                    `title` varchar(255) NOT NULL,
                    `description` text DEFAULT NULL,
                    `module_id` int(11) DEFAULT NULL,
                    `quiz_id` int(11) DEFAULT NULL,
                    `estimated_minutes` int(11) NOT NULL DEFAULT 30,
                    `completed` tinyint(1) NOT NULL DEFAULT 0,
                    `completed_at` datetime DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    KEY `idx_spa_plan` (`study_plan_id`),
                    KEY `idx_spa_day` (`day_number`),
                    KEY `idx_spa_comp` (`completed`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

                // 37. Pre/Post Study Plan Learning Outcomes & Gains
                "CREATE TABLE IF NOT EXISTS `study_plan_outcomes` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `study_plan_id` int(11) NOT NULL,
                    `pre_score` decimal(5,2) NOT NULL DEFAULT 0.00,
                    `post_score` decimal(5,2) NOT NULL DEFAULT 0.00,
                    `improvement` decimal(5,2) NOT NULL DEFAULT 0.00,
                    `completion_rate` decimal(5,2) NOT NULL DEFAULT 0.00,
                    `target_achieved` tinyint(1) NOT NULL DEFAULT 0,
                    `learning_gain` enum('SIGNIFICANT','MODERATE','MINIMAL','NONE') NOT NULL DEFAULT 'NONE',
                    `evaluated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    KEY `idx_spo_plan` (`study_plan_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
            ];

            foreach ($tables as $sql) {
                $conn->query($sql);
            }

            // 3. Dynamic Column Migrations (Safe Column Adds)
            safeAddColumns($conn, 'classes', [
                'schedule_json'   => 'text DEFAULT NULL',
                'schedule_room'   => 'varchar(50) DEFAULT NULL',
                'school_year'     => 'varchar(20) DEFAULT NULL',
                'is_archived'     => 'tinyint(1) NOT NULL DEFAULT 0',
                'archived_at'     => 'datetime DEFAULT NULL',
                'is_subject_only' => 'tinyint(1) NOT NULL DEFAULT 0'
            ]);

            safeAddColumns($conn, 'users', [
                'graduated_at'   => 'datetime DEFAULT NULL',
                'user_status'    => "varchar(20) DEFAULT 'enrolled'",
                'session_token'  => 'varchar(64) DEFAULT NULL',
                'api_cached_at'  => 'datetime DEFAULT NULL',
                'admin_override' => 'tinyint(1) DEFAULT 0',
                'department'     => 'varchar(20) DEFAULT NULL'
            ]);

            safeAddColumns($conn, 'class_modules', [
                'topic'     => 'varchar(255) DEFAULT NULL',
                'folder_id' => 'int(11) DEFAULT NULL',
                'term'      => "varchar(20) NOT NULL DEFAULT 'midterm'"
            ]);

            safeAddColumns($conn, 'quizzes', [
                'start_date'                 => 'datetime DEFAULT NULL',
                'shuffle_questions'          => 'tinyint(1) DEFAULT 0',
                'shuffle_answers'            => 'tinyint(1) DEFAULT 0',
                'shuffle_matching'           => 'tinyint(1) DEFAULT 0',
                'shuffle_tf'                 => 'tinyint(1) DEFAULT 0',
                'randomize_student'          => 'tinyint(1) DEFAULT 0',
                'module_id'                  => 'int(11) DEFAULT NULL',
                'module_version'             => "varchar(20) DEFAULT '1.0'",
                'grading_mode'               => "varchar(50) DEFAULT 'exact'",
                'multi_select_scoring_mode'  => "varchar(50) DEFAULT 'partial_credit'",
                'term'                       => "varchar(20) NOT NULL DEFAULT 'midterm'"
            ]);

            safeAddColumns($conn, 'quiz_questions', [
                'topic'               => 'varchar(255) DEFAULT NULL',
                'question_uid'        => 'varchar(50) DEFAULT NULL',
                'options_data'        => 'longtext DEFAULT NULL',
                'correct_option_ids'  => 'text DEFAULT NULL',
                'acceptable_answers'  => 'text DEFAULT NULL',
                'matching_pairs'      => 'text DEFAULT NULL',
                'rubric_json'         => 'text DEFAULT NULL',
                'required_concepts'   => 'text DEFAULT NULL',
                'module_id'           => 'int(11) DEFAULT NULL',
                'module_version'      => "varchar(20) DEFAULT '1.0'",
                'difficulty'          => "varchar(20) DEFAULT 'medium'",
                'explanation'         => 'text DEFAULT NULL',
                'case_sensitive'      => 'tinyint(1) DEFAULT 0',
                'spelling_tolerance'  => 'int(11) DEFAULT 1',
                'order_matters'       => 'tinyint(1) DEFAULT 0',
                'truth_value'         => 'tinyint(1) DEFAULT NULL',
                'incorrect_phrase'    => 'varchar(255) DEFAULT NULL',
                'correct_replacement' => 'varchar(255) DEFAULT NULL'
            ]);

            safeAddColumns($conn, 'quizzes', [
                'scores_released'      => 'tinyint(1) DEFAULT 0'
            ]);

            safeAddColumns($conn, 'quiz_submissions', [
                'tab_switches'         => 'int(11) DEFAULT 0',
                'fullscreen_exits'     => 'int(11) DEFAULT 0',
                'essay_feedback'       => 'text DEFAULT NULL',
                'essay_scores'         => 'text DEFAULT NULL',
                'rubric_scores'        => 'text DEFAULT NULL',
                'ai_suggested_scores'  => 'text DEFAULT NULL',
                'teacher_overrides'    => 'text DEFAULT NULL',
                'teacher_feedback'     => 'text DEFAULT NULL',
                'final_score'          => 'decimal(6,2) DEFAULT NULL',
                'module_version_used'  => "varchar(20) DEFAULT NULL",
                'is_released'          => 'tinyint(1) DEFAULT 0',
                'released_at'          => 'datetime DEFAULT NULL'
            ]);

            safeAddColumns($conn, 'quiz_attempts', [
                'start_time'           => 'datetime NOT NULL DEFAULT CURRENT_TIMESTAMP',
                'last_heartbeat'       => 'datetime NOT NULL DEFAULT CURRENT_TIMESTAMP',
                'total_paused_seconds' => 'int(11) NOT NULL DEFAULT 0',
                'shuffle_seed'         => 'bigint(20) DEFAULT NULL',
                'question_order'       => 'text DEFAULT NULL',
                'options_order'        => 'text DEFAULT NULL',
                'tab_switches'         => 'int(11) NOT NULL DEFAULT 0',
                'fullscreen_exits'     => 'int(11) NOT NULL DEFAULT 0'
            ]);

            try {
                $conn->query("CREATE TABLE IF NOT EXISTS `quiz_proctor_logs` (
                    `id` int(11) NOT NULL AUTO_INCREMENT,
                    `quiz_id` int(11) NOT NULL,
                    `student_code` varchar(50) NOT NULL,
                    `violation_type` varchar(64) NOT NULL DEFAULT 'tab_switch',
                    `reason` text DEFAULT NULL,
                    `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (`id`),
                    KEY `idx_quiz_proctor_student` (`quiz_id`, `student_code`, `created_at`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            } catch (\Throwable $e) {}

            safeAddColumns($conn, 'live_sessions', [
                'term' => "varchar(20) NOT NULL DEFAULT 'midterm'"
            ]);

            safeAddColumns($conn, 'live_peers', [
                'is_video_on'    => 'tinyint(1) NOT NULL DEFAULT 1',
                'is_audio_on'    => 'tinyint(1) NOT NULL DEFAULT 1',
                'is_screen_on'   => 'tinyint(1) NOT NULL DEFAULT 0',
                'is_hand_raised' => 'tinyint(1) NOT NULL DEFAULT 0',
                'last_heartbeat' => 'datetime NOT NULL DEFAULT CURRENT_TIMESTAMP',
                'last_seen'      => 'datetime NOT NULL DEFAULT CURRENT_TIMESTAMP'
            ]);

            try {
                $idxLive = $conn->query("SHOW INDEX FROM `live_peers` WHERE Key_name = 'idx_live_peers_session_seen'");
                if ($idxLive && $idxLive->num_rows === 0) {
                    $conn->query("ALTER TABLE `live_peers` ADD INDEX `idx_live_peers_session_seen` (`session_id`, `last_seen`)");
                }
            } catch (\Throwable $e) {}

            safeAddColumns($conn, 'live_attendance', [
                'duration_minutes'      => 'int(11) DEFAULT 0',
                'duration_seconds'      => 'int(11) DEFAULT 0',
                'participation_percent' => 'decimal(5,2) DEFAULT 0.00',
                'status'                => "varchar(20) NOT NULL DEFAULT 'present'",
                'score'                 => 'decimal(4,2) DEFAULT 2.00'
            ]);

            safeAddColumns($conn, 'class_material_folders', [
                'teacher_code' => "varchar(50) NOT NULL DEFAULT ''",
                'color'        => "varchar(20) DEFAULT '#1792bb'"
            ]);

            safeAddColumns($conn, 'material_repository', [
                'description'  => 'text DEFAULT NULL',
                'file_type'    => 'varchar(100) DEFAULT NULL',
                'subject'      => 'varchar(100) DEFAULT NULL',
                'program_code' => 'varchar(20) DEFAULT NULL'
            ]);

            safeAddColumns($conn, 'class_modules', [
                'teacher_code' => "varchar(50) NOT NULL DEFAULT ''",
                'description'  => 'text DEFAULT NULL',
                'file_type'    => 'varchar(100) DEFAULT NULL',
                'topic'        => 'varchar(255) DEFAULT NULL',
                'folder_id'    => 'int(11) DEFAULT NULL',
                'term'         => "varchar(20) NOT NULL DEFAULT 'midterm'"
            ]);

            safeAddColumns($conn, 'class_module_links', [
                'term'      => "varchar(20) NOT NULL DEFAULT 'midterm'",
                'folder_id' => 'int(11) DEFAULT NULL'
            ]);

            safeAddColumns($conn, 'topic_performance', [
                'total_questions' => 'int(11) NOT NULL DEFAULT 0',
                'correct_answers' => 'int(11) NOT NULL DEFAULT 0',
                'score_pct'       => 'decimal(5,2) NOT NULL DEFAULT 0.00',
                'last_updated'    => 'datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP'
            ]);

            safeAddColumns($conn, 'class_topic_difficulty', [
                'students_attempted' => 'int(11) NOT NULL DEFAULT 0',
                'difficulty_label'   => "varchar(20) NOT NULL DEFAULT 'Moderate'"
            ]);

            safeAddColumns($conn, 'class_attendance_sessions', [
                'title'           => "varchar(150) NOT NULL DEFAULT ''",
                'attendance_date' => "date NOT NULL DEFAULT '2026-01-01'",
                'term'            => "varchar(20) NOT NULL DEFAULT 'midterm'",
                'remarks'         => 'text DEFAULT NULL',
                'session_type'    => "varchar(20) NOT NULL DEFAULT 'f2f'",
                'live_session_id' => 'int(11) DEFAULT NULL'
            ]);

            safeAddColumns($conn, 'class_attendance_records', [
                'class_id'   => 'int(11) NOT NULL DEFAULT 0',
                'updated_at' => 'datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP'
            ]);

            safeAddColumns($conn, 'class_record_columns', [
                'component'             => "varchar(50) NOT NULL DEFAULT 'performance'",
                'session_id'            => 'int(11) DEFAULT NULL',
                'attendance_session_id' => 'int(11) DEFAULT NULL',
                'term'                  => "varchar(20) NOT NULL DEFAULT 'midterm'",
                'quiz_id'               => 'int(11) DEFAULT NULL',
                'assignment_id'         => 'int(11) DEFAULT NULL',
                'is_f2f'                => 'tinyint(1) NOT NULL DEFAULT 0'
            ]);

            safeAddColumns($conn, 'class_record_weights', [
                'attendance_pct' => 'int(11) NOT NULL DEFAULT 10',
                'deportment_pct' => 'int(11) NOT NULL DEFAULT 10',
                'grading_method' => "varchar(20) NOT NULL DEFAULT 'sum_of_points'",
                'base_grade'     => 'int(11) NOT NULL DEFAULT 0',
                'midterm_weight' => 'int(11) NOT NULL DEFAULT 40',
                'final_weight'   => 'int(11) NOT NULL DEFAULT 60'
            ]);

            safeAddColumns($conn, 'assignments', [
                'term' => "varchar(20) NOT NULL DEFAULT 'midterm'"
            ]);

            // Classes compatibility
            safeAddColumns($conn, 'classes', [
                'is_subject_only' => 'tinyint(1) NOT NULL DEFAULT 0',
                'is_archived'     => 'tinyint(1) NOT NULL DEFAULT 0',
                'school_year'     => "varchar(20) DEFAULT NULL",
                'schedule_json'   => "text DEFAULT NULL"
            ]);

            // Teacher study recommendations compatibility
            safeAddColumns($conn, 'teacher_study_recommendations', [
                'study_plan_id'          => 'int(11) DEFAULT NULL',
                'teacher_id'             => 'int(11) DEFAULT NULL',
                'modified_learning_need' => 'varchar(100) DEFAULT NULL',
                'modified_priority'      => 'varchar(20) DEFAULT NULL',
                'modified_hours'         => 'decimal(4,1) DEFAULT NULL',
                'modified_days'          => 'int(11) DEFAULT NULL'
            ]);

            try {
                $idxChk = $conn->query("SHOW INDEX FROM `classes` WHERE Key_name = 'idx_classes_archived'");
                if ($idxChk && $idxChk->num_rows === 0) {
                    $conn->query("ALTER TABLE `classes` ADD INDEX `idx_classes_archived` (`is_archived`)");
                }
            } catch (\Throwable $e) {}

            // ── Performance Indexes: Analytics & Gradebook Speed-Up ────────────────
            // quiz_submissions: idx on student_code for fast per-student analytics queries
            try {
                $idxQ = $conn->query("SHOW INDEX FROM `quiz_submissions` WHERE Key_name = 'idx_qs_student'");
                if ($idxQ && $idxQ->num_rows === 0) {
                    $conn->query("ALTER TABLE `quiz_submissions` ADD INDEX `idx_qs_student` (`student_code`, `quiz_id`)");
                }
            } catch (\Throwable $e) {}

            // assignment_submissions: idx on student_code for analytics join queries
            try {
                $idxA = $conn->query("SHOW INDEX FROM `assignment_submissions` WHERE Key_name = 'idx_as_student'");
                if ($idxA && $idxA->num_rows === 0) {
                    $conn->query("ALTER TABLE `assignment_submissions` ADD INDEX `idx_as_student` (`student_code`, `assignment_id`)");
                }
            } catch (\Throwable $e) {}

            // topic_performance: idx on student_code + class_id for study plan queries
            try {
                $idxT = $conn->query("SHOW INDEX FROM `topic_performance` WHERE Key_name = 'idx_tp_student_class'");
                if ($idxT && $idxT->num_rows === 0) {
                    $conn->query("ALTER TABLE `topic_performance` ADD INDEX `idx_tp_student_class` (`student_code`, `class_id`)");
                }
            } catch (\Throwable $e) {}

            // (Stored procedures omitted — not used by CenLearn; avoids phpMyAdmin / shared-host import errors.)

            // 5. Seed default administrator if users table is empty (Fresh install self-heal)
            $uCountRes = $conn->query("SELECT COUNT(*) AS total FROM `users`");
            if ($uCountRes && (int)$uCountRes->fetch_assoc()['total'] === 0) {
                $adminPw = password_hash('admin123', PASSWORD_DEFAULT);
                $conn->query("INSERT INTO `users` (user_code, password_hash, first_name, last_name, user_group, is_active)
                    VALUES ('admin', '$adminPw', 'System', 'Administrator', 'SUPERADMIN', 1)");
            }

            // 5.5 Auto-repair quiz_retake_permissions if PRIMARY KEY, AUTO_INCREMENT, or UNIQUE KEY is missing
            try {
                $tCheck = $conn->query("SHOW TABLES LIKE 'quiz_retake_permissions'");
                if ($tCheck && $tCheck->num_rows > 0) {
                    $colQ = $conn->query("SHOW COLUMNS FROM `quiz_retake_permissions` LIKE 'id'");
                    if ($colQ && ($colR = $colQ->fetch_assoc())) {
                        $isAi = (strpos(strtolower($colR['Extra'] ?? ''), 'auto_increment') !== false);
                        $isPri = (strtoupper($colR['Key'] ?? '') === 'PRI');
                        if (!$isPri || !$isAi) {
                            @$conn->query("SET @row_id = 0");
                            @$conn->query("UPDATE `quiz_retake_permissions` SET `id` = (@row_id := @row_id + 1) ORDER BY `granted_at` ASC");
                            @$conn->query("ALTER TABLE `quiz_retake_permissions` MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, ADD PRIMARY KEY (`id`)");
                        }
                    }
                    $idxCheck = $conn->query("SHOW INDEX FROM `quiz_retake_permissions` WHERE Key_name = 'idx_quiz_student_retake'");
                    if ($idxCheck && $idxCheck->num_rows === 0) {
                        @$conn->query("DELETE q1 FROM `quiz_retake_permissions` q1 INNER JOIN `quiz_retake_permissions` q2 WHERE q1.id < q2.id AND q1.quiz_id = q2.quiz_id AND q1.student_code = q2.student_code");
                        @$conn->query("ALTER TABLE `quiz_retake_permissions` ADD UNIQUE KEY `idx_quiz_student_retake` (`quiz_id`, `student_code`)");
                    }
                }
            } catch (\Throwable $e) {}

            // 6. Update Schema Version in Database and Session
            $v = CENLEARN_SCHEMA_VERSION;
            $conn->query("INSERT INTO `system_meta` (`meta_key`, `meta_value`) VALUES ('schema_version', '$v') ON DUPLICATE KEY UPDATE `meta_value`='$v'");
            $_SESSION['cenlearn_schema_synced_v'] = $v;

        } catch (\Throwable $e) {
            error_log("CenLearn Schema Sync Warning: " . $e->getMessage());
        }
    }
}
