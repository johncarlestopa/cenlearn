-- CenLearn Production Database Schema & Seed Data
-- Generated: 2026-09-10 09:49:20
-- Target: MySQL / MariaDB (utf8mb4)

/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;
/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;
/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;
/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;
/*!40111 SET @OLD_SQL_NOTES=@@SQL_NOTES, SQL_NOTES=0 */;

-- --------------------------------------------------------
-- Table structure for `assignment_submissions`
-- --------------------------------------------------------

DROP TABLE IF EXISTS `assignment_submissions`;
CREATE TABLE `assignment_submissions` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `assignment_id` int(11) NOT NULL,
  `student_code` varchar(50) NOT NULL,
  `file_name` varchar(255) DEFAULT NULL,
  `original_name` varchar(255) DEFAULT NULL,
  `file_size` int(11) DEFAULT NULL,
  `remarks` text DEFAULT NULL,
  `grade` decimal(5,2) DEFAULT NULL,
  `submitted_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `assign_student` (`assignment_id`,`student_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------
-- Table structure for `assignments`
-- --------------------------------------------------------

DROP TABLE IF EXISTS `assignments`;
CREATE TABLE `assignments` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `class_id` int(11) NOT NULL,
  `teacher_code` varchar(50) NOT NULL,
  `title` varchar(200) NOT NULL,
  `instructions` text DEFAULT NULL,
  `points` int(11) DEFAULT 100,
  `due_date` datetime DEFAULT NULL,
  `term` varchar(20) NOT NULL DEFAULT 'midterm' COMMENT 'midterm, final, or none',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `is_active` tinyint(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  KEY `class_id` (`class_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------
-- Table structure for `class_attendance_records`
-- --------------------------------------------------------

DROP TABLE IF EXISTS `class_attendance_records`;
CREATE TABLE `class_attendance_records` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `session_id` int(11) NOT NULL,
  `class_id` int(11) NOT NULL,
  `student_code` varchar(50) NOT NULL,
  `status` enum('present','late','absent','excused') NOT NULL DEFAULT 'present',
  `remarks` varchar(255) DEFAULT NULL,
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `sess_student` (`session_id`,`student_code`),
  KEY `idx_session` (`session_id`),
  KEY `idx_student` (`student_code`)
) ENGINE=InnoDB AUTO_INCREMENT=332 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Dumping data for table `class_attendance_records`
LOCK TABLES `class_attendance_records` WRITE;
/*!40000 ALTER TABLE `class_attendance_records` DISABLE KEYS */;
INSERT INTO `class_attendance_records` (`id`, `session_id`, `class_id`, `student_code`, `status`, `remarks`, `updated_at`) VALUES
('1', '1', '2', '2023119490', 'present', 'Online: 78.3% (27 mins)', '2026-09-10 02:13:53'),
('2', '1', '2', '2019113371', 'absent', 'Did not join online session', '2026-09-10 02:04:16'),
('3', '1', '2', '2023119489', 'absent', 'Did not join online session', '2026-09-10 02:04:16'),
('4', '1', '2', '2023119491', 'absent', 'Did not join online session', '2026-09-10 02:04:16'),
('5', '1', '2', '2023119492', 'absent', 'Did not join online session', '2026-09-10 02:04:16'),
('6', '1', '2', '2023119494', 'absent', 'Did not join online session', '2026-09-10 02:04:16'),
('7', '1', '2', '2023119495', 'absent', 'Did not join online session', '2026-09-10 02:04:16'),
('8', '1', '2', '2023119496', 'absent', 'Did not join online session', '2026-09-10 02:04:16'),
('9', '1', '2', '2023119497', 'absent', 'Did not join online session', '2026-09-10 02:04:16'),
('10', '1', '2', '2023119499', 'absent', 'Did not join online session', '2026-09-10 02:04:16'),
('11', '1', '2', '2023119504', 'absent', 'Did not join online session', '2026-09-10 02:04:16'),
('12', '1', '2', '2023119506', 'absent', 'Did not join online session', '2026-09-10 02:04:16'),
('13', '1', '2', '2023119508', 'absent', 'Did not join online session', '2026-09-10 02:04:16'),
('14', '1', '2', '2023119510', 'absent', 'Did not join online session', '2026-09-10 02:04:16'),
('15', '1', '2', '2023119513', 'absent', 'Did not join online session', '2026-09-10 02:04:16'),
('16', '1', '2', '2023119518', 'absent', 'Did not join online session', '2026-09-10 02:04:16'),
('17', '1', '2', '2023119519', 'absent', 'Did not join online session', '2026-09-10 02:04:16'),
('18', '1', '2', '2023119520', 'absent', 'Did not join online session', '2026-09-10 02:04:16'),
('19', '1', '2', '2023119521', 'absent', 'Did not join online session', '2026-09-10 02:04:17'),
('20', '1', '2', '2023119522', 'absent', 'Did not join online session', '2026-09-10 02:04:17'),
('21', '1', '2', '2023119523', 'absent', 'Did not join online session', '2026-09-10 02:04:17'),
('22', '1', '2', '2023119527', 'absent', 'Did not join online session', '2026-09-10 02:04:17'),
('23', '1', '2', '2023119529', 'absent', 'Did not join online session', '2026-09-10 02:04:17'),
('24', '1', '2', '2023119587', 'absent', 'Did not join online session', '2026-09-10 02:04:17'),
('25', '1', '2', '2023119601', 'absent', 'Did not join online session', '2026-09-10 02:04:17'),
('26', '1', '2', '2023119674', 'absent', 'Did not join online session', '2026-09-10 02:04:17'),
('27', '1', '2', '2023119735', 'absent', 'Did not join online session', '2026-09-10 02:04:17'),
('28', '1', '2', '2023119829', 'absent', 'Did not join online session', '2026-09-10 02:04:17'),
('29', '1', '2', '2023119831', 'absent', 'Did not join online session', '2026-09-10 02:04:17'),
('30', '1', '2', 'teacher', 'absent', 'Did not join online session', '2026-09-10 02:04:17'),
('92', '2', '4', '2023119490', 'absent', 'Online: 0.2% (2 mins)', '2026-09-10 02:15:13'),
('93', '2', '4', '2019113371', 'absent', 'Did not join online session', '2026-09-10 02:15:13'),
('94', '2', '4', '2023119489', 'absent', 'Did not join online session', '2026-09-10 02:15:13'),
('95', '2', '4', '2023119491', 'absent', 'Did not join online session', '2026-09-10 02:15:13'),
('96', '2', '4', '2023119492', 'absent', 'Did not join online session', '2026-09-10 02:15:13'),
('97', '2', '4', '2023119494', 'absent', 'Did not join online session', '2026-09-10 02:15:13'),
('98', '2', '4', '2023119495', 'absent', 'Did not join online session', '2026-09-10 02:15:13'),
('99', '2', '4', '2023119496', 'absent', 'Did not join online session', '2026-09-10 02:15:13'),
('100', '2', '4', '2023119497', 'absent', 'Did not join online session', '2026-09-10 02:15:13'),
('101', '2', '4', '2023119499', 'absent', 'Did not join online session', '2026-09-10 02:15:13'),
('102', '2', '4', '2023119504', 'absent', 'Did not join online session', '2026-09-10 02:15:13'),
('103', '2', '4', '2023119506', 'absent', 'Did not join online session', '2026-09-10 02:15:13'),
('104', '2', '4', '2023119508', 'absent', 'Did not join online session', '2026-09-10 02:15:13'),
('105', '2', '4', '2023119510', 'absent', 'Did not join online session', '2026-09-10 02:15:13'),
('106', '2', '4', '2023119513', 'absent', 'Did not join online session', '2026-09-10 02:15:13'),
('107', '2', '4', '2023119518', 'absent', 'Did not join online session', '2026-09-10 02:15:13'),
('108', '2', '4', '2023119519', 'absent', 'Did not join online session', '2026-09-10 02:15:13'),
('109', '2', '4', '2023119520', 'absent', 'Did not join online session', '2026-09-10 02:15:13'),
('110', '2', '4', '2023119521', 'absent', 'Did not join online session', '2026-09-10 02:15:13'),
('111', '2', '4', '2023119522', 'absent', 'Did not join online session', '2026-09-10 02:15:13');
INSERT INTO `class_attendance_records` (`id`, `session_id`, `class_id`, `student_code`, `status`, `remarks`, `updated_at`) VALUES
('112', '2', '4', '2023119523', 'absent', 'Did not join online session', '2026-09-10 02:15:13'),
('113', '2', '4', '2023119527', 'absent', 'Did not join online session', '2026-09-10 02:15:13'),
('114', '2', '4', '2023119529', 'absent', 'Did not join online session', '2026-09-10 02:15:13'),
('115', '2', '4', '2023119587', 'absent', 'Did not join online session', '2026-09-10 02:15:13'),
('116', '2', '4', '2023119601', 'absent', 'Did not join online session', '2026-09-10 02:15:13'),
('117', '2', '4', '2023119674', 'absent', 'Did not join online session', '2026-09-10 02:15:13'),
('118', '2', '4', '2023119735', 'absent', 'Did not join online session', '2026-09-10 02:15:13'),
('119', '2', '4', '2023119829', 'absent', 'Did not join online session', '2026-09-10 02:15:13'),
('120', '2', '4', '2023119831', 'absent', 'Did not join online session', '2026-09-10 02:15:13'),
('121', '2', '4', 'teacher', 'absent', 'Did not join online session', '2026-09-10 02:15:13'),
('122', '3', '4', '2019113371', 'absent', 'Did not join online session', '2026-09-10 02:15:13'),
('123', '3', '4', '2023119489', 'absent', 'Did not join online session', '2026-09-10 02:15:13'),
('124', '3', '4', '2023119490', 'absent', 'Did not join online session', '2026-09-10 02:15:13'),
('125', '3', '4', '2023119491', 'absent', 'Did not join online session', '2026-09-10 02:15:13'),
('126', '3', '4', '2023119492', 'absent', 'Did not join online session', '2026-09-10 02:15:13'),
('127', '3', '4', '2023119494', 'absent', 'Did not join online session', '2026-09-10 02:15:13'),
('128', '3', '4', '2023119495', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('129', '3', '4', '2023119496', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('130', '3', '4', '2023119497', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('131', '3', '4', '2023119499', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('132', '3', '4', '2023119504', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('133', '3', '4', '2023119506', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('134', '3', '4', '2023119508', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('135', '3', '4', '2023119510', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('136', '3', '4', '2023119513', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('137', '3', '4', '2023119518', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('138', '3', '4', '2023119519', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('139', '3', '4', '2023119520', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('140', '3', '4', '2023119521', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('141', '3', '4', '2023119522', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('142', '3', '4', '2023119523', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('143', '3', '4', '2023119527', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('144', '3', '4', '2023119529', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('145', '3', '4', '2023119587', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('146', '3', '4', '2023119601', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('147', '3', '4', '2023119674', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('148', '3', '4', '2023119735', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('149', '3', '4', '2023119829', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('150', '3', '4', '2023119831', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('151', '3', '4', 'teacher', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('152', '4', '4', '2019113371', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('153', '4', '4', '2023119489', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('154', '4', '4', '2023119490', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('155', '4', '4', '2023119491', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('156', '4', '4', '2023119492', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('157', '4', '4', '2023119494', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('158', '4', '4', '2023119495', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('159', '4', '4', '2023119496', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('160', '4', '4', '2023119497', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('161', '4', '4', '2023119499', 'absent', 'Did not join online session', '2026-09-10 02:15:14');
INSERT INTO `class_attendance_records` (`id`, `session_id`, `class_id`, `student_code`, `status`, `remarks`, `updated_at`) VALUES
('162', '4', '4', '2023119504', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('163', '4', '4', '2023119506', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('164', '4', '4', '2023119508', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('165', '4', '4', '2023119510', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('166', '4', '4', '2023119513', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('167', '4', '4', '2023119518', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('168', '4', '4', '2023119519', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('169', '4', '4', '2023119520', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('170', '4', '4', '2023119521', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('171', '4', '4', '2023119522', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('172', '4', '4', '2023119523', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('173', '4', '4', '2023119527', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('174', '4', '4', '2023119529', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('175', '4', '4', '2023119587', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('176', '4', '4', '2023119601', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('177', '4', '4', '2023119674', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('178', '4', '4', '2023119735', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('179', '4', '4', '2023119829', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('180', '4', '4', '2023119831', 'absent', 'Did not join online session', '2026-09-10 02:15:14'),
('181', '4', '4', 'teacher', 'absent', 'Did not join online session', '2026-09-10 02:15:14');
/*!40000 ALTER TABLE `class_attendance_records` ENABLE KEYS */;
UNLOCK TABLES;

-- --------------------------------------------------------
-- Table structure for `class_attendance_sessions`
-- --------------------------------------------------------

DROP TABLE IF EXISTS `class_attendance_sessions`;
CREATE TABLE `class_attendance_sessions` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `class_id` int(11) NOT NULL,
  `teacher_code` varchar(50) NOT NULL,
  `title` varchar(150) NOT NULL DEFAULT '',
  `attendance_date` date NOT NULL,
  `term` varchar(20) NOT NULL DEFAULT 'midterm',
  `remarks` text DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `session_type` varchar(20) NOT NULL DEFAULT 'f2f',
  `live_session_id` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_class_date` (`class_id`,`attendance_date`),
  KEY `idx_live_session` (`live_session_id`)
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Dumping data for table `class_attendance_sessions`
LOCK TABLES `class_attendance_sessions` WRITE;
/*!40000 ALTER TABLE `class_attendance_sessions` DISABLE KEYS */;
INSERT INTO `class_attendance_sessions` (`id`, `class_id`, `teacher_code`, `title`, `attendance_date`, `term`, `remarks`, `created_at`, `session_type`, `live_session_id`) VALUES
('1', '2', 'teacher', 'Live Class: Sep 10, 01:00 AM', '2026-09-10', 'midterm', 'Online Class Session', '2026-09-10 02:04:16', 'online', '4'),
('2', '4', 'teacher', 'Live Class: Aug 13, 08:31 AM', '2026-08-13', 'midterm', 'Online Class Session', '2026-09-10 02:15:13', 'online', '1'),
('3', '4', 'teacher', 'Live Class: Aug 13, 10:55 PM', '2026-08-13', 'midterm', 'Online Class Session', '2026-09-10 02:15:13', 'online', '2'),
('4', '4', 'teacher', 'Live Class: Aug 17, 12:07 AM', '2026-08-17', 'midterm', 'Online Class Session', '2026-09-10 02:15:14', 'online', '3');
/*!40000 ALTER TABLE `class_attendance_sessions` ENABLE KEYS */;
UNLOCK TABLES;

-- --------------------------------------------------------
-- Table structure for `class_material_analysis`
-- --------------------------------------------------------

DROP TABLE IF EXISTS `class_material_analysis`;
CREATE TABLE `class_material_analysis` (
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
  `analyzed_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `class_module_unique` (`class_id`,`module_id`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Dumping data for table `class_material_analysis`
LOCK TABLES `class_material_analysis` WRITE;
/*!40000 ALTER TABLE `class_material_analysis` DISABLE KEYS */;
INSERT INTO `class_material_analysis` (`id`, `class_id`, `module_id`, `title`, `filename`, `topics_json`, `keywords_json`, `definitions_json`, `objectives_json`, `formulas_json`, `dates_json`, `people_json`, `terms_json`, `extracted_text`, `analyzed_at`) VALUES
('1', '4', '1', 'SOCA Insight', 'mod_6a7914b8bb33c.pdf', '[\"SOCA Insight\"]', '[\"endobj\",\"type\",\"length\",\"fontdescriptor\",\"font\",\"stream\",\"endstream\",\"filter\",\"flatedecode\",\"subtype\"]', '[{\"term\":\"Endobj\",\"definition\":\"Key term extracted from material: SOCA Insight\"},{\"term\":\"Type\",\"definition\":\"Key term extracted from material: SOCA Insight\"},{\"term\":\"Length\",\"definition\":\"Key term extracted from material: SOCA Insight\"}]', '[\"Master core concepts of SOCA Insight\",\"Understand key vocabulary and definitions in SOCA Insight\"]', '[\"FrpA qnUI =0Rd Y=*T G XC 2f98 JdKA =GIe ct\",\"MY 48=HG0 -AgS v-mn SyuN 90zgo VaJL h\",\"IMfY (h+R \\/p+p E5bAi LIu\\/ L(=PS d0D fHEN iU\"]', '[\"2000\",\"2046\",\"1948\",\"1999\",\"2026\"]', '[\"Guest User\",\"Microsoft Word\",\"Rmfm Oe\"]', '[\"endobj\",\"type\",\"length\",\"fontdescriptor\",\"font\",\"stream\",\"endstream\",\"filter\",\"flatedecode\",\"subtype\",\"basefont\",\"description\",\"adobe\",\"encoding\",\"fontname\"]', '%PDF-1.7 % 1 0 obj /Type/Catalog/Pages 2 0 R/Lang(en) /StructTreeRoot 33 0 R/MarkInfo /Marked true /Metadata 84 0 R/ViewerPreferences 85 0 R endobj 2 0 obj /Type/Pages/Count 2/Kids 3 0 R 30 0 R endobj 3 0 obj /Type/Page/Parent 2 0 R/Resources /Font /F1 5 0 R/F2 9 0 R/F3 14 0 R/F4 16 0 R/F5 18 0 R/F6 23 0 R/F7 28 0 R /ExtGState /GS7 7 0 R/GS8 8 0 R /ProcSet /PDF/Text/ImageB/ImageC/ImageI /MediaBox 0 0 595.25 842 /Contents 4 0 R/Group /Type/Group/S/Transparency/CS/DeviceRGB /Tabs/S/StructParents 0 endobj 4 0 obj /Filter/FlateDecode/Length 3629 stream x tPl cRS8 h=J9L aH 4 RRtk Xy,W* N.Em 4i ) 5 a xPgIf at(t 4rPn d%7)c :t,LU WO 8; qEd8 X(H: FrpA qnUI =0Rd Y=*T G XC 2f98 JdKA =GIe ct:S (7X InEi JyDe4 rGCN Uh l lDiov 7;mbdd / endstream endobj 5 0 obj /Type/Font/Subtype/TrueType/Name/F1/BaseFont/BCDEEE+Aptos/Encoding/WinAnsiEncoding/FontDescriptor 6 0 R/FirstChar 32/LastChar 32/Widths 70 0 R endobj 6 0 obj /Type/FontDescriptor/FontName/BCDEEE+Aptos/Flags 32/ItalicAngle 0/Ascent 939/Descent -282/CapHeight 939/AvgWidth 561/MaxWidth 1682/FontWeight 400/XHeight 250/StemV 56/FontBBox -500 -282 1182 939 /FontFile2 71 0 R endobj 7 0 obj /Type/ExtGState/BM/Normal/ca 1 endobj 8 0 obj /Type/ExtGState/BM/Normal/CA 1 endobj 9 0 obj /Type/Font/Subtype/Type0/BaseFont/BCDFEE+TimesNewRomanPS-BoldMT/Encoding/Identity-H/DescendantFonts 10 0 R/ToUnicode 72 0 R endobj 10 0 obj 11 0 R endobj 11 0 obj /BaseFont/BCDFEE+TimesNewRomanPS-BoldMT/Subtype/CIDFontType2/Type/Font/CIDToGIDMap/Identity/DW 1000/CIDSystemInfo 12 0 R/FontDescriptor 13 0 R/W 74 0 R endobj 12 0 obj /Ordering(Identity) /Registry(Adobe) /Supplement 0 endobj 13 0 obj /Type/FontDescriptor/FontName/BCDFEE+TimesNewRomanPS-BoldMT/Flags 32/ItalicAngle 0/Ascent 891/Descent -216/CapHeight 677/AvgWidth 427/MaxWidth 2558/FontWeight 700/XHeight 250/Leading 42/StemV 42/FontBBox -558 -216 2000 677 /FontFile2 73 0 R endobj 14 0 obj /Type/Font/Subtype/TrueType/Name/F3/BaseFont/BCDGEE+TimesNewRomanPS-BoldMT/Encoding/WinAnsiEncoding/FontDescriptor 15 0 R/FirstChar 32/LastChar 32/Widths 75 0 R endobj 15 0 obj /Type/FontDescriptor/FontName/BCDGEE+TimesNewRomanPS-BoldMT/Flags 32/ItalicAngle 0/Ascent 891/Descent -216/CapHeight 677/AvgWidth 427/MaxWidth 2558/FontWeight 700/XHeight 250/Leading 42/StemV 42/FontBBox -558 -216 2000 677 /FontFile2 73 0 R endobj 16 0 obj /Type/Font/Subtype/TrueType/Name/F4/BaseFont/BCDHEE+TimesNewRomanPSMT/Encoding/WinAnsiEncoding/FontDescriptor 17 0 R/FirstChar 32/LastChar 32/Widths 79 0 R endobj 17 0 obj /Type/FontDescriptor/FontName/BCDHEE+TimesNewRomanPSMT/Flags 32/ItalicAngle 0/Ascent 891/Descent -216/CapHeight 693/AvgWidth 401/MaxWidth 2614/FontWeight 400/XHeight 250/Leading 42/StemV 40/FontBBox -568 -216 2046 693 /FontFile2 77 0 R endobj 18 0 obj /Type/Font/Subtype/Type0/BaseFont/BCDIEE+TimesNewRomanPSMT/Encoding/Identity-H/DescendantFonts 19 0 R/ToUnicode 76 0 R endobj 19 0 obj 20 0 R endobj 20 0 obj /BaseFont/BCDIEE+TimesNewRomanPSMT/Subtype/CIDFontType2/Type/Font/CIDToGIDMap/Identity/DW 1000/CIDSystemInfo 21 0 R/FontDescriptor 22 0 R/W 78 0 R endobj 21 0 obj /Ordering(Identity) /Registry(Adobe) /Supplement 0 endobj 22 0 obj /Type/FontDescriptor/FontName/BCDIEE+TimesNewRomanPSMT/Flags 32/ItalicAngle 0/Ascent 891/Descent -216/CapHeight 693/AvgWidth 401/MaxWidth 2614/FontWeight 400/XHeight 250/Leading 42/StemV 40/FontBBox -568 -216 2046 693 /FontFile2 77 0 R endobj 23 0 obj /Type/Font/Subtype/Type0/BaseFont/BCDJEE+TimesNewRomanPS-BoldItalicMT/Encoding/Identity-H/DescendantFonts 24 0 R/ToUnicode 80 0 R endobj 24 0 obj 25 0 R endobj 25 0 obj /BaseFont/BCDJEE+TimesNewRomanPS-BoldItalicMT/Subtype/CIDFontType2/Type/Font/CIDToGIDMap/Identity/DW 1000/CIDSystemInfo 26 0 R/FontDescriptor 27 0 R/W 82 0 R endobj 26 0 obj /Ordering(Identity) /Registry(Adobe) /Supplement 0 endobj 27 0 obj /Type/FontDescriptor/FontName/BCDJEE+TimesNewRomanPS-BoldItalicMT/Flags 32/ItalicAngle -16.4/Ascent 891/Descent -216/CapHeight 677/AvgWidth 412/MaxWidth 1948/FontWeight 700/XHeight 250/Leading 42/StemV 41/FontBBox -547 -216 1401 677 /FontFile2 81 0 R endobj 28 0 obj /Type/Font/Subtype/TrueType/Name/F7/BaseFont/BCDKEE+TimesNewRomanPS-BoldItalicMT/Encoding/WinAnsiEncoding/FontDescriptor 29 0 R/FirstChar 32/LastChar 32/Widths 83 0 R endobj 29 0 obj /Type/FontDescriptor/FontName/BCDKEE+TimesNewRomanPS-BoldItalicMT/Flags 32/ItalicAngle -16.4/Ascent 891/Descent -216/CapHeight 677/AvgWidth 412/MaxWidth 1948/FontWeight 700/XHeight 250/Leading 42/StemV 41/FontBBox -547 -216 1401 677 /FontFile2 81 0 R endobj 30 0 obj /Type/Page/Parent 2 0 R/Resources /Font /F1 5 0 R/F7 28 0 R/F6 23 0 R /ExtGState /GS7 7 0 R/GS8 8 0 R /ProcSet /PDF/Text/ImageB/ImageC/ImageI /MediaBox 0 0 595.25 842 /Contents 31 0 R/Group /Type/Group/S/Transparency/CS/DeviceRGB /Tabs/S/StructParents 1 endobj 31 0 obj /Filter/FlateDecode/Length 299 stream x CbGB DtAIUT endstream endobj 32 0 obj /Author(Guest User) /Creator(Microsoft Word) /CreationDate(D:20260715162956+00 ) /ModDate(D:20260715162956+00 endobj 40 0 obj /Type/ObjStm', '2026-08-10 08:00:57');
/*!40000 ALTER TABLE `class_material_analysis` ENABLE KEYS */;
UNLOCK TABLES;

-- --------------------------------------------------------
-- Table structure for `class_material_folders`
-- --------------------------------------------------------

DROP TABLE IF EXISTS `class_material_folders`;
CREATE TABLE `class_material_folders` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `class_id` int(11) NOT NULL,
  `name` varchar(150) NOT NULL,
  `folder_type` varchar(50) NOT NULL DEFAULT 'student_ppt',
  `description` text DEFAULT NULL,
  `is_shared` tinyint(1) NOT NULL DEFAULT 1,
  `allow_student_view` tinyint(1) NOT NULL DEFAULT 1,
  `created_by` varchar(50) NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `teacher_code` varchar(50) NOT NULL DEFAULT '',
  `color` varchar(20) DEFAULT '#1792bb',
  PRIMARY KEY (`id`),
  KEY `class_id` (`class_id`),
  KEY `folder_type` (`folder_type`),
  KEY `is_shared` (`is_shared`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Dumping data for table `class_material_folders`
LOCK TABLES `class_material_folders` WRITE;
/*!40000 ALTER TABLE `class_material_folders` DISABLE KEYS */;
INSERT INTO `class_material_folders` (`id`, `class_id`, `name`, `folder_type`, `description`, `is_shared`, `allow_student_view`, `created_by`, `created_at`, `updated_at`, `teacher_code`, `color`) VALUES
('1', '4', 'sadasdas', 'student_ppt', '', '1', '1', 'teacher', '2026-08-16 22:48:43', '2026-08-17 21:32:49', '', '#1792bb');
/*!40000 ALTER TABLE `class_material_folders` ENABLE KEYS */;
UNLOCK TABLES;

-- --------------------------------------------------------
-- Table structure for `class_members`
-- --------------------------------------------------------

DROP TABLE IF EXISTS `class_members`;
CREATE TABLE `class_members` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `class_id` int(11) NOT NULL,
  `user_code` varchar(50) NOT NULL,
  `joined_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `class_user` (`class_id`,`user_code`)
) ENGINE=InnoDB AUTO_INCREMENT=1334 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Dumping data for table `class_members`
LOCK TABLES `class_members` WRITE;
/*!40000 ALTER TABLE `class_members` DISABLE KEYS */;
INSERT INTO `class_members` (`id`, `class_id`, `user_code`, `joined_at`) VALUES
('1', '1', 'teacher', '2026-08-09 23:20:51'),
('2', '2', 'teacher', '2026-08-09 23:21:20'),
('3', '2', '2023119587', '2026-08-09 23:21:20'),
('4', '2', '2023119520', '2026-08-09 23:21:20'),
('5', '2', '2023119490', '2026-08-09 23:21:20'),
('6', '2', '2023119674', '2026-08-09 23:21:20'),
('7', '2', '2023119508', '2026-08-09 23:21:20'),
('8', '3', 'teacher', '2026-08-09 23:35:36'),
('9', '4', 'teacher', '2026-08-09 23:36:31'),
('10', '4', '2023119587', '2026-08-09 23:36:31'),
('11', '4', '2023119520', '2026-08-09 23:36:31'),
('12', '4', '2023119490', '2026-08-09 23:36:31'),
('13', '4', '2023119674', '2026-08-09 23:36:31'),
('14', '4', '2023119508', '2026-08-09 23:36:31'),
('15', '2', '2023119494', '2026-08-09 23:38:52'),
('16', '2', '2023119518', '2026-08-09 23:38:52'),
('17', '2', '2023119519', '2026-08-09 23:38:52'),
('18', '2', '2023119492', '2026-08-09 23:38:52'),
('19', '2', '2023119521', '2026-08-09 23:38:52'),
('20', '2', '2023119735', '2026-08-09 23:38:52'),
('21', '2', '2023119495', '2026-08-09 23:38:52'),
('22', '2', '2023119491', '2026-08-09 23:38:52'),
('23', '2', '2023119496', '2026-08-09 23:38:52'),
('24', '2', '2023119601', '2026-08-09 23:38:52'),
('25', '2', '2023119497', '2026-08-09 23:38:52'),
('26', '2', '2023119499', '2026-08-09 23:38:52'),
('27', '2', '2023119504', '2026-08-09 23:38:52'),
('28', '2', '2023119506', '2026-08-09 23:38:52'),
('29', '2', '2023119522', '2026-08-09 23:38:52'),
('30', '2', '2023119510', '2026-08-09 23:38:52'),
('31', '2', '2023119529', '2026-08-09 23:38:52'),
('32', '2', '2023119523', '2026-08-09 23:38:52'),
('33', '2', '2023119513', '2026-08-09 23:38:52'),
('34', '2', '2023119831', '2026-08-09 23:38:52'),
('35', '2', '2019113371', '2026-08-09 23:38:52'),
('36', '2', '2023119489', '2026-08-09 23:38:52'),
('37', '2', '2023119829', '2026-08-09 23:38:52'),
('38', '2', '2023119527', '2026-08-09 23:38:52'),
('39', '4', '2023119494', '2026-08-09 23:38:52'),
('40', '4', '2023119518', '2026-08-09 23:38:52'),
('41', '4', '2023119519', '2026-08-09 23:38:52'),
('42', '4', '2023119492', '2026-08-09 23:38:52'),
('43', '4', '2023119521', '2026-08-09 23:38:52'),
('44', '4', '2023119735', '2026-08-09 23:38:52'),
('45', '4', '2023119495', '2026-08-09 23:38:52'),
('46', '4', '2023119491', '2026-08-09 23:38:52'),
('47', '4', '2023119496', '2026-08-09 23:38:52'),
('48', '4', '2023119601', '2026-08-09 23:38:52'),
('49', '4', '2023119497', '2026-08-09 23:38:52'),
('50', '4', '2023119499', '2026-08-09 23:38:52');
INSERT INTO `class_members` (`id`, `class_id`, `user_code`, `joined_at`) VALUES
('51', '4', '2023119504', '2026-08-09 23:38:52'),
('52', '4', '2023119506', '2026-08-09 23:38:52'),
('53', '4', '2023119522', '2026-08-09 23:38:52'),
('54', '4', '2023119510', '2026-08-09 23:38:52'),
('55', '4', '2023119529', '2026-08-09 23:38:52'),
('56', '4', '2023119523', '2026-08-09 23:38:52'),
('57', '4', '2023119513', '2026-08-09 23:38:52'),
('58', '4', '2023119831', '2026-08-09 23:38:52'),
('59', '4', '2019113371', '2026-08-09 23:38:52'),
('60', '4', '2023119489', '2026-08-09 23:38:52'),
('61', '4', '2023119829', '2026-08-09 23:38:52'),
('62', '4', '2023119527', '2026-08-09 23:38:52'),
('63', '9', 'p005', '2026-09-10 09:10:35'),
('64', '9', '2014106155', '2026-09-10 09:10:36'),
('65', '9', '2023119500', '2026-09-10 09:10:36'),
('66', '9', '2023119502', '2026-09-10 09:10:36'),
('67', '9', '2023119505', '2026-09-10 09:10:36'),
('68', '9', '2023119509', '2026-09-10 09:10:36'),
('69', '9', '2023119515', '2026-09-10 09:10:36'),
('70', '9', '2023119913', '2026-09-10 09:10:36'),
('71', '9', '2023119918', '2026-09-10 09:10:36'),
('72', '9', '2023119921', '2026-09-10 09:10:36'),
('73', '9', '2023119924', '2026-09-10 09:10:36'),
('74', '9', '2023119929', '2026-09-10 09:10:37'),
('75', '9', '2023119934', '2026-09-10 09:10:37'),
('76', '9', '2023119950', '2026-09-10 09:10:37'),
('77', '9', '2023119958', '2026-09-10 09:10:37'),
('78', '9', '2023120253', '2026-09-10 09:10:37'),
('79', '9', '2023120310', '2026-09-10 09:10:37'),
('80', '9', '2023120314', '2026-09-10 09:10:37'),
('81', '9', '2023120326', '2026-09-10 09:10:37'),
('82', '9', '2023120375', '2026-09-10 09:10:37'),
('83', '9', '2023120413', '2026-09-10 09:10:37'),
('84', '9', '2023120554', '2026-09-10 09:10:37'),
('85', '9', '2023120668', '2026-09-10 09:10:38'),
('86', '9', '2023120675', '2026-09-10 09:10:38'),
('87', '10', 'p005', '2026-09-10 09:10:38'),
('88', '10', '2019113371', '2026-09-10 09:10:38'),
('89', '10', '2023119489', '2026-09-10 09:10:38'),
('90', '10', '2023119490', '2026-09-10 09:10:38'),
('91', '10', '2023119491', '2026-09-10 09:10:38'),
('92', '10', '2023119492', '2026-09-10 09:10:38'),
('93', '10', '2023119494', '2026-09-10 09:10:38'),
('94', '10', '2023119495', '2026-09-10 09:10:38'),
('95', '10', '2023119496', '2026-09-10 09:10:38'),
('96', '10', '2023119497', '2026-09-10 09:10:38'),
('97', '10', '2023119499', '2026-09-10 09:10:38'),
('98', '10', '2023119504', '2026-09-10 09:10:38'),
('99', '10', '2023119506', '2026-09-10 09:10:38'),
('100', '10', '2023119508', '2026-09-10 09:10:38');
INSERT INTO `class_members` (`id`, `class_id`, `user_code`, `joined_at`) VALUES
('101', '10', '2023119510', '2026-09-10 09:10:38'),
('102', '10', '2023119513', '2026-09-10 09:10:38'),
('103', '10', '2023119518', '2026-09-10 09:10:38'),
('104', '10', '2023119519', '2026-09-10 09:10:38'),
('105', '10', '2023119520', '2026-09-10 09:10:38'),
('106', '10', '2023119521', '2026-09-10 09:10:38'),
('107', '10', '2023119522', '2026-09-10 09:10:38'),
('108', '10', '2023119523', '2026-09-10 09:10:38'),
('109', '10', '2023119527', '2026-09-10 09:10:38'),
('110', '10', '2023119529', '2026-09-10 09:10:38'),
('111', '10', '2023119587', '2026-09-10 09:10:38'),
('112', '10', '2023119601', '2026-09-10 09:10:38'),
('113', '10', '2023119674', '2026-09-10 09:10:38'),
('114', '10', '2023119735', '2026-09-10 09:10:38'),
('115', '10', '2023119829', '2026-09-10 09:10:38'),
('116', '10', '2023119831', '2026-09-10 09:10:38'),
('117', '12', 'p005', '2026-09-10 09:10:38'),
('118', '12', '2024100311', '2026-09-10 09:10:38'),
('119', '12', '2024100673', '2026-09-10 09:10:38'),
('120', '12', '2024100709', '2026-09-10 09:10:38'),
('121', '12', '2024100800', '2026-09-10 09:10:38'),
('122', '12', '2024101406', '2026-09-10 09:10:38'),
('123', '12', '2024101422', '2026-09-10 09:10:38'),
('124', '12', '2024101436', '2026-09-10 09:10:38'),
('125', '12', '2024102227', '2026-09-10 09:10:39'),
('126', '12', '2024102340', '2026-09-10 09:10:39'),
('127', '12', '2024102596', '2026-09-10 09:10:39'),
('128', '12', '2024102894', '2026-09-10 09:10:39'),
('129', '12', '2024103115', '2026-09-10 09:10:39'),
('130', '12', '2024103243', '2026-09-10 09:10:39'),
('131', '12', '2024104028', '2026-09-10 09:10:39'),
('132', '12', '2024104118', '2026-09-10 09:10:39'),
('133', '12', '2024104260', '2026-09-10 09:10:39'),
('134', '12', '2024104303', '2026-09-10 09:10:39'),
('135', '12', '2024104436', '2026-09-10 09:10:39'),
('136', '12', '2024104488', '2026-09-10 09:10:40'),
('137', '12', '2024104492', '2026-09-10 09:10:40'),
('138', '12', '2024104648', '2026-09-10 09:10:40'),
('139', '12', '2024104731', '2026-09-10 09:10:40'),
('140', '12', '2024104862', '2026-09-10 09:10:40'),
('141', '12', '2024105131', '2026-09-10 09:10:40'),
('142', '12', '2024105262', '2026-09-10 09:10:40'),
('143', '12', '2024105442', '2026-09-10 09:10:40'),
('144', '12', '2024105809', '2026-09-10 09:10:40'),
('145', '12', '2024106045', '2026-09-10 09:10:40'),
('146', '12', '2024106098', '2026-09-10 09:10:40'),
('147', '12', '2024106110', '2026-09-10 09:10:41'),
('148', '12', '2024106343', '2026-09-10 09:10:41'),
('149', '12', '2024106656', '2026-09-10 09:10:41'),
('150', '12', '2024106899', '2026-09-10 09:10:41');
INSERT INTO `class_members` (`id`, `class_id`, `user_code`, `joined_at`) VALUES
('151', '12', '2024108422', '2026-09-10 09:10:41'),
('152', '12', '2024109215', '2026-09-10 09:10:41'),
('153', '12', '2024110736', '2026-09-10 09:10:41'),
('154', '13', 'p005', '2026-09-10 09:10:41'),
('155', '13', '2024100679', '2026-09-10 09:10:41'),
('156', '13', '2024101360', '2026-09-10 09:10:41'),
('157', '13', '2024102329', '2026-09-10 09:10:41'),
('158', '13', '2024103310', '2026-09-10 09:10:41'),
('159', '13', '2024103334', '2026-09-10 09:10:41'),
('160', '13', '2024103349', '2026-09-10 09:10:42'),
('161', '13', '2024103384', '2026-09-10 09:10:42'),
('162', '13', '2024103611', '2026-09-10 09:10:42'),
('163', '13', '2024104320', '2026-09-10 09:10:42'),
('164', '13', '2024104551', '2026-09-10 09:10:42'),
('165', '13', '2024105057', '2026-09-10 09:10:42'),
('166', '13', '2024105258', '2026-09-10 09:10:42'),
('167', '13', '2024105259', '2026-09-10 09:10:42'),
('168', '13', '2024106252', '2026-09-10 09:10:42'),
('169', '13', '2024106285', '2026-09-10 09:10:42'),
('170', '13', '2024106584', '2026-09-10 09:10:42'),
('171', '13', '2024106902', '2026-09-10 09:10:43'),
('172', '13', '2024107231', '2026-09-10 09:10:43'),
('173', '13', '2024107300', '2026-09-10 09:10:43'),
('174', '13', '2024107833', '2026-09-10 09:10:43'),
('175', '13', '2024110628', '2026-09-10 09:10:43'),
('176', '13', '2024110737', '2026-09-10 09:10:43'),
('177', '15', 'p005', '2026-09-10 09:10:43'),
('178', '15', '2024109134', '2026-09-10 09:10:43'),
('179', '15', '2025132442', '2026-09-10 09:10:43'),
('180', '15', '2025132507', '2026-09-10 09:10:43'),
('181', '15', '2025221105', '2026-09-10 09:10:43'),
('182', '15', '2025221313', '2026-09-10 09:10:43'),
('183', '15', '2025221405', '2026-09-10 09:10:44'),
('184', '15', '2025221419', '2026-09-10 09:10:44'),
('185', '15', '2025222016', '2026-09-10 09:10:44'),
('186', '15', '2025222161', '2026-09-10 09:10:44'),
('187', '15', '2025222232', '2026-09-10 09:10:44'),
('188', '15', '2025222400', '2026-09-10 09:10:44'),
('189', '15', '2025222432', '2026-09-10 09:10:44'),
('190', '15', '2025222645', '2026-09-10 09:10:44'),
('191', '15', '2025222709', '2026-09-10 09:10:44'),
('192', '15', '2025222749', '2026-09-10 09:10:44'),
('193', '15', '2025223419', '2026-09-10 09:10:45'),
('194', '15', '2025224641', '2026-09-10 09:10:45'),
('195', '15', '2025224720', '2026-09-10 09:10:45'),
('196', '15', '2025225322', '2026-09-10 09:10:45'),
('197', '15', '2025225756', '2026-09-10 09:10:45'),
('198', '15', '2025226312', '2026-09-10 09:10:45'),
('199', '15', '2025226391', '2026-09-10 09:10:45'),
('200', '15', '2025226668', '2026-09-10 09:10:45');
INSERT INTO `class_members` (`id`, `class_id`, `user_code`, `joined_at`) VALUES
('201', '15', '2025226824', '2026-09-10 09:10:45'),
('202', '15', '2025226933', '2026-09-10 09:10:45'),
('203', '15', '2025227410', '2026-09-10 09:10:46'),
('204', '15', '2025228096', '2026-09-10 09:10:46'),
('205', '15', '2025228225', '2026-09-10 09:10:46'),
('206', '15', '2025229583', '2026-09-10 09:10:46'),
('207', '15', '2025229688', '2026-09-10 09:10:46'),
('208', '15', '2025229738', '2026-09-10 09:10:46'),
('209', '15', '2025229832', '2026-09-10 09:10:46'),
('210', '15', '2025229850', '2026-09-10 09:10:46'),
('211', '17', 'p005', '2026-09-10 09:10:46'),
('212', '17', '2025132369', '2026-09-10 09:10:46'),
('213', '17', '2025221086', '2026-09-10 09:10:46'),
('214', '17', '2025229368', '2026-09-10 09:10:46'),
('215', '17', '2025229706', '2026-09-10 09:10:46'),
('216', '19', 'p005', '2026-09-10 09:10:47'),
('217', '19', '2025132444', '2026-09-10 09:10:47'),
('218', '20', 'p005', '2026-09-10 09:10:47'),
('219', '20', '2025221082', '2026-09-10 09:10:47'),
('220', '20', '2025228884', '2026-09-10 09:10:47'),
('221', '21', 'p005', '2026-09-10 09:10:47'),
('222', '21', '2025221314', '2026-09-10 09:10:47'),
('223', '21', '2025221340', '2026-09-10 09:10:47'),
('224', '21', '2025221374', '2026-09-10 09:10:47'),
('225', '21', '2025221396', '2026-09-10 09:10:47'),
('226', '21', '2025221458', '2026-09-10 09:10:47'),
('227', '21', '2025221461', '2026-09-10 09:10:47'),
('228', '21', '2025221489', '2026-09-10 09:10:48'),
('229', '21', '2025221555', '2026-09-10 09:10:48'),
('230', '21', '2025221594', '2026-09-10 09:10:48'),
('231', '21', '2025221712', '2026-09-10 09:10:48'),
('232', '21', '2025222095', '2026-09-10 09:10:48'),
('233', '21', '2025222126', '2026-09-10 09:10:48'),
('234', '21', '2025222210', '2026-09-10 09:10:48'),
('235', '21', '2025222338', '2026-09-10 09:10:48'),
('236', '21', '2025222831', '2026-09-10 09:10:48'),
('237', '21', '2025223877', '2026-09-10 09:10:49'),
('238', '21', '2025223885', '2026-09-10 09:10:49'),
('239', '21', '2025224059', '2026-09-10 09:10:49'),
('240', '21', '2025224097', '2026-09-10 09:10:49'),
('241', '21', '2025224367', '2026-09-10 09:10:49'),
('242', '21', '2025224439', '2026-09-10 09:10:49'),
('243', '21', '2025225705', '2026-09-10 09:10:49'),
('244', '21', '2025225746', '2026-09-10 09:10:49'),
('245', '21', '2025226065', '2026-09-10 09:10:49'),
('246', '21', '2025226431', '2026-09-10 09:10:49'),
('247', '21', '2025226531', '2026-09-10 09:10:49'),
('248', '21', '2025227083', '2026-09-10 09:10:50'),
('249', '21', '2025227325', '2026-09-10 09:10:50'),
('250', '21', '2025227457', '2026-09-10 09:10:50');
INSERT INTO `class_members` (`id`, `class_id`, `user_code`, `joined_at`) VALUES
('251', '21', '2025227507', '2026-09-10 09:10:50'),
('252', '21', '2025227513', '2026-09-10 09:10:50'),
('253', '21', '2025227703', '2026-09-10 09:10:50'),
('254', '21', '2025227909', '2026-09-10 09:10:50'),
('255', '21', '2025228476', '2026-09-10 09:10:50'),
('256', '21', '2025228478', '2026-09-10 09:10:50'),
('257', '21', '2025229564', '2026-09-10 09:10:50'),
('258', '21', '2025229655', '2026-09-10 09:10:50'),
('259', '23', 'p005', '2026-09-10 09:10:50'),
('260', '23', '2026132797', '2026-09-10 09:10:51'),
('261', '23', '2026132893', '2026-09-10 09:10:51'),
('262', '23', '2026132966', '2026-09-10 09:10:51'),
('263', '23', '2026133292', '2026-09-10 09:10:51'),
('264', '23', '2026133378', '2026-09-10 09:10:51'),
('265', '23', '2026133451', '2026-09-10 09:10:51'),
('266', '23', '2026133465', '2026-09-10 09:10:51'),
('267', '23', '2026133822', '2026-09-10 09:10:51'),
('268', '23', '2026134461', '2026-09-10 09:10:51'),
('269', '23', '2026134542', '2026-09-10 09:10:51'),
('270', '23', '2026134656', '2026-09-10 09:10:52'),
('271', '23', '2026135190', '2026-09-10 09:10:52'),
('272', '23', '2026135193', '2026-09-10 09:10:52'),
('273', '23', '2026135305', '2026-09-10 09:10:52'),
('274', '23', '2026135317', '2026-09-10 09:10:52'),
('275', '23', '2026135836', '2026-09-10 09:10:52'),
('276', '23', '2026136099', '2026-09-10 09:10:52'),
('277', '23', '2026136145', '2026-09-10 09:10:52'),
('278', '23', '2026136217', '2026-09-10 09:10:52'),
('279', '23', '2026137638', '2026-09-10 09:10:52'),
('280', '23', '2026138548', '2026-09-10 09:10:52'),
('281', '23', '2026138725', '2026-09-10 09:10:52'),
('282', '23', '2026139034', '2026-09-10 09:10:53'),
('283', '23', '2026139322', '2026-09-10 09:10:53'),
('284', '23', '2026139373', '2026-09-10 09:10:53'),
('285', '23', '2026140239', '2026-09-10 09:10:53'),
('286', '23', '2026140601', '2026-09-10 09:10:53'),
('287', '23', '2026140654', '2026-09-10 09:10:53'),
('288', '23', '2026141227', '2026-09-10 09:10:53'),
('289', '23', '2026141442', '2026-09-10 09:10:53'),
('290', '23', '2026141503', '2026-09-10 09:10:54'),
('291', '23', '2026141655', '2026-09-10 09:10:54'),
('292', '23', '2026141810', '2026-09-10 09:10:54'),
('293', '23', '2026142084', '2026-09-10 09:10:54'),
('294', '23', '2026142445', '2026-09-10 09:10:54'),
('295', '23', '2026142689', '2026-09-10 09:10:54'),
('296', '24', 'p005', '2026-09-10 09:10:54'),
('297', '24', '2026133584', '2026-09-10 09:10:54'),
('298', '24', '2026133653', '2026-09-10 09:10:54'),
('299', '24', '2026133697', '2026-09-10 09:10:54'),
('300', '24', '2026134238', '2026-09-10 09:10:54');
INSERT INTO `class_members` (`id`, `class_id`, `user_code`, `joined_at`) VALUES
('301', '24', '2026134320', '2026-09-10 09:10:55'),
('302', '24', '2026134718', '2026-09-10 09:10:55'),
('303', '24', '2026135405', '2026-09-10 09:10:55'),
('304', '24', '2026135604', '2026-09-10 09:10:55'),
('305', '24', '2026136129', '2026-09-10 09:10:55'),
('306', '24', '2026136219', '2026-09-10 09:10:55'),
('307', '24', '2026136319', '2026-09-10 09:10:55'),
('308', '24', '2026136356', '2026-09-10 09:10:55'),
('309', '24', '2026136938', '2026-09-10 09:10:55'),
('310', '24', '2026137111', '2026-09-10 09:10:55'),
('311', '24', '2026137291', '2026-09-10 09:10:55'),
('312', '24', '2026137350', '2026-09-10 09:10:56'),
('313', '24', '2026137919', '2026-09-10 09:10:56'),
('314', '24', '2026137925', '2026-09-10 09:10:56'),
('315', '24', '2026138264', '2026-09-10 09:10:56'),
('316', '24', '2026138490', '2026-09-10 09:10:56'),
('317', '24', '2026138584', '2026-09-10 09:10:56'),
('318', '24', '2026138718', '2026-09-10 09:10:56'),
('319', '24', '2026138761', '2026-09-10 09:10:56'),
('320', '24', '2026138812', '2026-09-10 09:10:56'),
('321', '24', '2026138826', '2026-09-10 09:10:57'),
('322', '24', '2026139094', '2026-09-10 09:10:57'),
('323', '24', '2026139310', '2026-09-10 09:10:57'),
('324', '24', '2026139398', '2026-09-10 09:10:57'),
('325', '24', '2026139548', '2026-09-10 09:10:57'),
('326', '24', '2026140118', '2026-09-10 09:10:57'),
('327', '24', '2026140690', '2026-09-10 09:10:57'),
('328', '24', '2026140781', '2026-09-10 09:10:57'),
('329', '24', '2026140882', '2026-09-10 09:10:57'),
('330', '24', '2026140961', '2026-09-10 09:10:57'),
('331', '24', '2026140967', '2026-09-10 09:10:57'),
('332', '24', '2026141754', '2026-09-10 09:10:57'),
('333', '24', '2026142269', '2026-09-10 09:10:58'),
('334', '24', '2026142686', '2026-09-10 09:10:58'),
('335', '25', 'p005', '2026-09-10 09:10:58'),
('336', '25', '2026140190', '2026-09-10 09:10:58'),
('337', '26', 'p005', '2026-09-10 09:10:58'),
('338', '26', '2026142529', '2026-09-10 09:10:58'),
('602', '28', 'p008', '2026-09-10 09:12:49'),
('603', '28', '2026132630', '2026-09-10 09:12:49'),
('604', '28', '2026132972', '2026-09-10 09:12:49'),
('605', '28', '2026133207', '2026-09-10 09:12:49'),
('606', '28', '2026133286', '2026-09-10 09:12:49'),
('607', '28', '2026133314', '2026-09-10 09:12:49'),
('608', '28', '2026133592', '2026-09-10 09:12:49'),
('609', '28', '2026133691', '2026-09-10 09:12:49'),
('610', '28', '2026133928', '2026-09-10 09:12:50'),
('611', '28', '2026134289', '2026-09-10 09:12:50'),
('612', '28', '2026134373', '2026-09-10 09:12:50'),
('613', '28', '2026135010', '2026-09-10 09:12:50');
INSERT INTO `class_members` (`id`, `class_id`, `user_code`, `joined_at`) VALUES
('614', '28', '2026135266', '2026-09-10 09:12:50'),
('615', '28', '2026136056', '2026-09-10 09:12:50'),
('616', '28', '2026136066', '2026-09-10 09:12:50'),
('617', '28', '2026136165', '2026-09-10 09:12:50'),
('618', '28', '2026136202', '2026-09-10 09:12:50'),
('619', '28', '2026136373', '2026-09-10 09:12:50'),
('620', '28', '2026136443', '2026-09-10 09:12:50'),
('621', '28', '2026137030', '2026-09-10 09:12:51'),
('622', '28', '2026137963', '2026-09-10 09:12:51'),
('623', '28', '2026138182', '2026-09-10 09:12:51'),
('624', '28', '2026138240', '2026-09-10 09:12:51'),
('625', '28', '2026138334', '2026-09-10 09:12:51'),
('626', '28', '2026138437', '2026-09-10 09:12:51'),
('627', '28', '2026138945', '2026-09-10 09:12:51'),
('628', '28', '2026139089', '2026-09-10 09:12:51'),
('629', '28', '2026139733', '2026-09-10 09:12:51'),
('630', '28', '2026139863', '2026-09-10 09:12:51'),
('631', '28', '2026140071', '2026-09-10 09:12:51'),
('632', '28', '2026140612', '2026-09-10 09:12:51'),
('633', '28', '2026140619', '2026-09-10 09:12:52'),
('634', '28', '2026141073', '2026-09-10 09:12:52'),
('635', '28', '2026141084', '2026-09-10 09:12:52'),
('636', '28', '2026141101', '2026-09-10 09:12:52'),
('637', '28', '2026141427', '2026-09-10 09:12:52'),
('638', '28', '2026141776', '2026-09-10 09:12:52'),
('639', '28', '2026141817', '2026-09-10 09:12:52'),
('640', '28', '2026142088', '2026-09-10 09:12:52'),
('641', '28', '2026142253', '2026-09-10 09:12:52'),
('642', '28', '2026142533', '2026-09-10 09:12:52'),
('643', '29', 'p008', '2026-09-10 09:12:52'),
('644', '29', '2026132632', '2026-09-10 09:12:52'),
('645', '29', '2026132665', '2026-09-10 09:12:53'),
('646', '29', '2026132723', '2026-09-10 09:12:53'),
('647', '29', '2026132733', '2026-09-10 09:12:53'),
('648', '29', '2026133031', '2026-09-10 09:12:53'),
('649', '29', '2026133083', '2026-09-10 09:12:53'),
('650', '29', '2026133324', '2026-09-10 09:12:53'),
('651', '29', '2026133524', '2026-09-10 09:12:53'),
('652', '29', '2026133618', '2026-09-10 09:12:53'),
('653', '29', '2026133843', '2026-09-10 09:12:53'),
('654', '29', '2026133979', '2026-09-10 09:12:54'),
('655', '29', '2026134361', '2026-09-10 09:12:54'),
('656', '29', '2026134605', '2026-09-10 09:12:54'),
('657', '29', '2026134697', '2026-09-10 09:12:54'),
('658', '29', '2026134723', '2026-09-10 09:12:54'),
('659', '29', '2026134798', '2026-09-10 09:12:54'),
('660', '29', '2026134844', '2026-09-10 09:12:54'),
('661', '29', '2026134861', '2026-09-10 09:12:54'),
('662', '29', '2026135364', '2026-09-10 09:12:54'),
('663', '29', '2026135450', '2026-09-10 09:12:54');
INSERT INTO `class_members` (`id`, `class_id`, `user_code`, `joined_at`) VALUES
('664', '29', '2026135480', '2026-09-10 09:12:54'),
('665', '29', '2026135485', '2026-09-10 09:12:54'),
('666', '29', '2026135556', '2026-09-10 09:12:55'),
('667', '29', '2026135857', '2026-09-10 09:12:55'),
('668', '29', '2026136471', '2026-09-10 09:12:55'),
('669', '29', '2026136952', '2026-09-10 09:12:55'),
('670', '29', '2026137086', '2026-09-10 09:12:55'),
('671', '29', '2026137199', '2026-09-10 09:12:55'),
('672', '29', '2026137257', '2026-09-10 09:12:55'),
('673', '29', '2026137309', '2026-09-10 09:12:55'),
('674', '29', '2026137524', '2026-09-10 09:12:55'),
('675', '29', '2026138245', '2026-09-10 09:12:55'),
('676', '29', '2026138458', '2026-09-10 09:12:55'),
('677', '29', '2026138631', '2026-09-10 09:12:56'),
('678', '29', '2026139344', '2026-09-10 09:12:56'),
('679', '29', '2026139577', '2026-09-10 09:12:56'),
('680', '29', '2026140636', '2026-09-10 09:12:56'),
('681', '29', '2026142086', '2026-09-10 09:12:56'),
('682', '29', '2026142469', '2026-09-10 09:12:56'),
('683', '30', 'p008', '2026-09-10 09:12:56'),
('684', '30', '2026132646', '2026-09-10 09:12:56'),
('685', '30', '2026132703', '2026-09-10 09:12:56'),
('686', '30', '2026132784', '2026-09-10 09:12:56'),
('687', '30', '2026132953', '2026-09-10 09:12:56'),
('688', '30', '2026133218', '2026-09-10 09:12:56'),
('689', '30', '2026133252', '2026-09-10 09:12:57'),
('690', '30', '2026133642', '2026-09-10 09:12:57'),
('691', '30', '2026133769', '2026-09-10 09:12:57'),
('692', '30', '2026133955', '2026-09-10 09:12:57'),
('693', '30', '2026134210', '2026-09-10 09:12:57'),
('694', '30', '2026134286', '2026-09-10 09:12:57'),
('695', '30', '2026134956', '2026-09-10 09:12:57'),
('696', '30', '2026135247', '2026-09-10 09:12:57'),
('697', '30', '2026135276', '2026-09-10 09:12:58'),
('698', '30', '2026135460', '2026-09-10 09:12:58'),
('699', '30', '2026135530', '2026-09-10 09:12:58'),
('700', '30', '2026135640', '2026-09-10 09:12:58'),
('701', '30', '2026135756', '2026-09-10 09:12:58'),
('702', '30', '2026135885', '2026-09-10 09:12:58'),
('703', '30', '2026135978', '2026-09-10 09:12:58'),
('704', '30', '2026136036', '2026-09-10 09:12:58'),
('705', '30', '2026136239', '2026-09-10 09:12:58'),
('706', '30', '2026136298', '2026-09-10 09:12:59'),
('707', '30', '2026136439', '2026-09-10 09:12:59'),
('708', '30', '2026136821', '2026-09-10 09:12:59'),
('709', '30', '2026137100', '2026-09-10 09:12:59'),
('710', '30', '2026137761', '2026-09-10 09:12:59'),
('711', '30', '2026137765', '2026-09-10 09:12:59'),
('712', '30', '2026137815', '2026-09-10 09:12:59'),
('713', '30', '2026137870', '2026-09-10 09:12:59');
INSERT INTO `class_members` (`id`, `class_id`, `user_code`, `joined_at`) VALUES
('714', '30', '2026137974', '2026-09-10 09:13:00'),
('715', '30', '2026138188', '2026-09-10 09:13:00'),
('716', '30', '2026138376', '2026-09-10 09:13:00'),
('717', '30', '2026138450', '2026-09-10 09:13:00'),
('718', '30', '2026138455', '2026-09-10 09:13:00'),
('719', '30', '2026138757', '2026-09-10 09:13:00'),
('720', '30', '2026139000', '2026-09-10 09:13:00'),
('721', '30', '2026139942', '2026-09-10 09:13:00'),
('722', '30', '2026140805', '2026-09-10 09:13:01'),
('723', '30', '2026142120', '2026-09-10 09:13:01'),
('724', '31', 'p008', '2026-09-10 09:13:01'),
('725', '31', '2026132738', '2026-09-10 09:13:01'),
('726', '31', '2026132745', '2026-09-10 09:13:01'),
('727', '31', '2026132769', '2026-09-10 09:13:01'),
('728', '31', '2026133136', '2026-09-10 09:13:01'),
('729', '31', '2026133189', '2026-09-10 09:13:01'),
('730', '31', '2026133205', '2026-09-10 09:13:01'),
('731', '31', '2026133233', '2026-09-10 09:13:02'),
('732', '31', '2026133283', '2026-09-10 09:13:02'),
('733', '31', '2026133610', '2026-09-10 09:13:02'),
('734', '31', '2026133764', '2026-09-10 09:13:02'),
('735', '31', '2026133801', '2026-09-10 09:13:02'),
('736', '31', '2026133915', '2026-09-10 09:13:02'),
('737', '31', '2026133929', '2026-09-10 09:13:02'),
('738', '31', '2026133990', '2026-09-10 09:13:02'),
('739', '31', '2026134306', '2026-09-10 09:13:02'),
('740', '31', '2026134314', '2026-09-10 09:13:03'),
('741', '31', '2026134328', '2026-09-10 09:13:03'),
('742', '31', '2026134377', '2026-09-10 09:13:03'),
('743', '31', '2026134568', '2026-09-10 09:13:03'),
('744', '31', '2026134731', '2026-09-10 09:13:03'),
('745', '31', '2026134763', '2026-09-10 09:13:03'),
('746', '31', '2026135018', '2026-09-10 09:13:03'),
('747', '31', '2026135030', '2026-09-10 09:13:03'),
('748', '31', '2026135059', '2026-09-10 09:13:03'),
('749', '31', '2026135071', '2026-09-10 09:13:04'),
('750', '31', '2026135120', '2026-09-10 09:13:04'),
('751', '31', '2026135588', '2026-09-10 09:13:04'),
('752', '31', '2026135845', '2026-09-10 09:13:04'),
('753', '31', '2026135988', '2026-09-10 09:13:04'),
('754', '31', '2026136045', '2026-09-10 09:13:04'),
('755', '31', '2026136957', '2026-09-10 09:13:04'),
('756', '31', '2026137093', '2026-09-10 09:13:04'),
('757', '31', '2026137121', '2026-09-10 09:13:04'),
('758', '31', '2026137307', '2026-09-10 09:13:04'),
('759', '31', '2026137977', '2026-09-10 09:13:05'),
('760', '31', '2026138582', '2026-09-10 09:13:05'),
('761', '31', '2026139867', '2026-09-10 09:13:05'),
('762', '31', '2026139971', '2026-09-10 09:13:05'),
('763', '31', '2026140296', '2026-09-10 09:13:05');
INSERT INTO `class_members` (`id`, `class_id`, `user_code`, `joined_at`) VALUES
('764', '31', '2026141488', '2026-09-10 09:13:05'),
('765', '32', 'p008', '2026-09-10 09:13:05'),
('766', '32', '2026132894', '2026-09-10 09:13:05'),
('767', '32', '2026133103', '2026-09-10 09:13:05'),
('768', '32', '2026133269', '2026-09-10 09:13:05'),
('769', '32', '2026133274', '2026-09-10 09:13:05'),
('770', '32', '2026133474', '2026-09-10 09:13:05'),
('771', '32', '2026133498', '2026-09-10 09:13:06'),
('772', '32', '2026133499', '2026-09-10 09:13:06'),
('773', '32', '2026133700', '2026-09-10 09:13:06'),
('774', '32', '2026133844', '2026-09-10 09:13:06'),
('775', '32', '2026133886', '2026-09-10 09:13:06'),
('776', '32', '2026133959', '2026-09-10 09:13:06'),
('777', '32', '2026134170', '2026-09-10 09:13:06'),
('778', '32', '2026134205', '2026-09-10 09:13:06'),
('779', '32', '2026134345', '2026-09-10 09:13:06'),
('780', '32', '2026134498', '2026-09-10 09:13:06'),
('781', '32', '2026134579', '2026-09-10 09:13:06'),
('782', '32', '2026134684', '2026-09-10 09:13:07'),
('783', '32', '2026134754', '2026-09-10 09:13:07'),
('784', '32', '2026134865', '2026-09-10 09:13:07'),
('785', '32', '2026135011', '2026-09-10 09:13:07'),
('786', '32', '2026135171', '2026-09-10 09:13:07'),
('787', '32', '2026135325', '2026-09-10 09:13:07'),
('788', '32', '2026135476', '2026-09-10 09:13:07'),
('789', '32', '2026135841', '2026-09-10 09:13:07'),
('790', '32', '2026136035', '2026-09-10 09:13:08'),
('791', '32', '2026136128', '2026-09-10 09:13:08'),
('792', '32', '2026136156', '2026-09-10 09:13:08'),
('793', '32', '2026136197', '2026-09-10 09:13:08'),
('794', '32', '2026136414', '2026-09-10 09:13:08'),
('795', '32', '2026138190', '2026-09-10 09:13:08'),
('796', '32', '2026138494', '2026-09-10 09:13:08'),
('797', '32', '2026138683', '2026-09-10 09:13:08'),
('798', '32', '2026138781', '2026-09-10 09:13:09'),
('799', '32', '2026139014', '2026-09-10 09:13:09'),
('800', '32', '2026139415', '2026-09-10 09:13:09'),
('801', '32', '2026139512', '2026-09-10 09:13:09'),
('802', '32', '2026139694', '2026-09-10 09:13:09'),
('803', '32', '2026140433', '2026-09-10 09:13:09'),
('804', '32', '2026140716', '2026-09-10 09:13:09'),
('805', '32', '2026142386', '2026-09-10 09:13:09'),
('806', '33', 'p008', '2026-09-10 09:13:09'),
('807', '33', '2026139861', '2026-09-10 09:13:09');
/*!40000 ALTER TABLE `class_members` ENABLE KEYS */;
UNLOCK TABLES;

-- --------------------------------------------------------
-- Table structure for `class_module_links`
-- --------------------------------------------------------

DROP TABLE IF EXISTS `class_module_links`;
CREATE TABLE `class_module_links` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `class_id` int(11) NOT NULL,
  `repo_id` int(11) NOT NULL,
  `linked_at` datetime NOT NULL DEFAULT current_timestamp(),
  `term` varchar(20) NOT NULL DEFAULT 'midterm',
  `folder_id` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `class_repo` (`class_id`,`repo_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------
-- Table structure for `class_modules`
-- --------------------------------------------------------

DROP TABLE IF EXISTS `class_modules`;
CREATE TABLE `class_modules` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `class_id` int(11) NOT NULL,
  `folder_id` int(11) DEFAULT NULL,
  `uploaded_by` varchar(50) NOT NULL,
  `title` varchar(150) NOT NULL,
  `filename` varchar(255) NOT NULL,
  `original_name` varchar(255) NOT NULL,
  `topic` varchar(200) DEFAULT NULL,
  `file_size` int(11) DEFAULT NULL,
  `uploaded_at` datetime NOT NULL DEFAULT current_timestamp(),
  `term` varchar(20) NOT NULL DEFAULT 'midterm',
  `teacher_code` varchar(50) NOT NULL DEFAULT '',
  `description` text DEFAULT NULL,
  `file_type` varchar(100) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_class_id` (`class_id`),
  KEY `idx_topic` (`topic`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Dumping data for table `class_modules`
LOCK TABLES `class_modules` WRITE;
/*!40000 ALTER TABLE `class_modules` DISABLE KEYS */;
INSERT INTO `class_modules` (`id`, `class_id`, `folder_id`, `uploaded_by`, `title`, `filename`, `original_name`, `topic`, `file_size`, `uploaded_at`, `term`, `teacher_code`, `description`, `file_type`) VALUES
('1', '4', NULL, 'teacher', 'SOCA Insight', 'mod_6a7914b8bb33c.pdf', 'SOCA Insight.pdf', '', '135185', '2026-08-10 08:00:56', 'midterm', '', NULL, NULL);
/*!40000 ALTER TABLE `class_modules` ENABLE KEYS */;
UNLOCK TABLES;

-- --------------------------------------------------------
-- Table structure for `class_record_columns`
-- --------------------------------------------------------

DROP TABLE IF EXISTS `class_record_columns`;
CREATE TABLE `class_record_columns` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `class_id` int(11) NOT NULL,
  `term` varchar(20) NOT NULL DEFAULT 'midterm' COMMENT 'midterm or final',
  `component` varchar(50) NOT NULL DEFAULT 'performance',
  `title` varchar(100) NOT NULL,
  `max_score` decimal(6,2) NOT NULL DEFAULT 100.00,
  `sort_order` int(11) DEFAULT 0,
  `session_id` int(11) DEFAULT NULL COMMENT 'linked live session for attendance',
  `quiz_id` int(11) DEFAULT NULL COMMENT 'linked quiz for auto-sync',
  `assignment_id` int(11) DEFAULT NULL COMMENT 'linked assignment for auto-sync',
  `is_f2f` tinyint(1) NOT NULL DEFAULT 0 COMMENT 'face-to-face attendance column',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `attendance_session_id` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `class_id` (`class_id`)
) ENGINE=InnoDB AUTO_INCREMENT=15 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Dumping data for table `class_record_columns`
LOCK TABLES `class_record_columns` WRITE;
/*!40000 ALTER TABLE `class_record_columns` DISABLE KEYS */;
INSERT INTO `class_record_columns` (`id`, `class_id`, `term`, `component`, `title`, `max_score`, `sort_order`, `session_id`, `quiz_id`, `assignment_id`, `is_f2f`, `created_at`, `attendance_session_id`) VALUES
('1', '2', 'midterm', 'written', 'quiz1', '40.00', '0', NULL, '1', NULL, '0', '2026-08-09 23:55:52', NULL),
('2', '4', 'midterm', 'written', 'Aug 13', '2.00', '0', '1', NULL, NULL, '0', '2026-08-13 22:27:56', '2'),
('3', '4', 'midterm', 'written', 'Aug 13', '2.00', '0', '2', NULL, NULL, '0', '2026-08-16 12:55:31', '3'),
('4', '4', 'midterm', 'written', 'Aug 17', '2.00', '0', '3', NULL, NULL, '0', '2026-08-17 21:13:14', '4'),
('7', '2', 'midterm', 'exam', '1', '100.00', '0', NULL, NULL, NULL, '0', '2026-09-10 00:10:02', NULL),
('9', '2', 'midterm', 'attendance', 'Sep 10', '2.00', '0', '4', NULL, NULL, '0', '2026-09-10 01:01:27', '1');
/*!40000 ALTER TABLE `class_record_columns` ENABLE KEYS */;
UNLOCK TABLES;

-- --------------------------------------------------------
-- Table structure for `class_record_scores`
-- --------------------------------------------------------

DROP TABLE IF EXISTS `class_record_scores`;
CREATE TABLE `class_record_scores` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `column_id` int(11) NOT NULL,
  `class_id` int(11) NOT NULL,
  `student_code` varchar(50) NOT NULL,
  `score` decimal(6,2) DEFAULT NULL,
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `col_student` (`column_id`,`student_code`)
) ENGINE=InnoDB AUTO_INCREMENT=397 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Dumping data for table `class_record_scores`
LOCK TABLES `class_record_scores` WRITE;
/*!40000 ALTER TABLE `class_record_scores` DISABLE KEYS */;
INSERT INTO `class_record_scores` (`id`, `column_id`, `class_id`, `student_code`, `score`, `updated_at`) VALUES
('1', '1', '2', '2023119490', '7.00', '2026-08-10 00:04:06'),
('2', '2', '4', '2023119490', '0.00', '2026-09-10 02:15:13'),
('28', '7', '2', '2023119494', NULL, '2026-09-10 00:10:10'),
('29', '7', '2', '2023119518', NULL, '2026-09-10 00:10:11'),
('30', '7', '2', '2023119519', NULL, '2026-09-10 00:10:11'),
('33', '9', '2', '2023119490', '2.00', '2026-09-10 02:13:53'),
('59', '9', '2', '2019113371', '0.00', '2026-09-10 02:04:16'),
('60', '9', '2', '2023119489', '0.00', '2026-09-10 02:04:16'),
('61', '9', '2', '2023119491', '0.00', '2026-09-10 02:04:16'),
('62', '9', '2', '2023119492', '0.00', '2026-09-10 02:04:16'),
('63', '9', '2', '2023119494', '0.00', '2026-09-10 02:04:16'),
('64', '9', '2', '2023119495', '0.00', '2026-09-10 02:04:16'),
('65', '9', '2', '2023119496', '0.00', '2026-09-10 02:04:16'),
('66', '9', '2', '2023119497', '0.00', '2026-09-10 02:04:16'),
('67', '9', '2', '2023119499', '0.00', '2026-09-10 02:04:16'),
('68', '9', '2', '2023119504', '0.00', '2026-09-10 02:04:16'),
('69', '9', '2', '2023119506', '0.00', '2026-09-10 02:04:16'),
('70', '9', '2', '2023119508', '0.00', '2026-09-10 02:04:16'),
('71', '9', '2', '2023119510', '0.00', '2026-09-10 02:04:16'),
('72', '9', '2', '2023119513', '0.00', '2026-09-10 02:04:16'),
('73', '9', '2', '2023119518', '0.00', '2026-09-10 02:04:16'),
('74', '9', '2', '2023119519', '0.00', '2026-09-10 02:04:16'),
('75', '9', '2', '2023119520', '0.00', '2026-09-10 02:04:17'),
('76', '9', '2', '2023119521', '0.00', '2026-09-10 02:04:17'),
('77', '9', '2', '2023119522', '0.00', '2026-09-10 02:04:17'),
('78', '9', '2', '2023119523', '0.00', '2026-09-10 02:04:17'),
('79', '9', '2', '2023119527', '0.00', '2026-09-10 02:04:17'),
('80', '9', '2', '2023119529', '0.00', '2026-09-10 02:04:17'),
('81', '9', '2', '2023119587', '0.00', '2026-09-10 02:04:17'),
('82', '9', '2', '2023119601', '0.00', '2026-09-10 02:04:17'),
('83', '9', '2', '2023119674', '0.00', '2026-09-10 02:04:17'),
('84', '9', '2', '2023119735', '0.00', '2026-09-10 02:04:17'),
('85', '9', '2', '2023119829', '0.00', '2026-09-10 02:04:17'),
('86', '9', '2', '2023119831', '0.00', '2026-09-10 02:04:17'),
('87', '9', '2', 'teacher', '0.00', '2026-09-10 02:04:17'),
('151', '2', '4', '2019113371', '0.00', '2026-09-10 02:15:13'),
('152', '2', '4', '2023119489', '0.00', '2026-09-10 02:15:13'),
('153', '2', '4', '2023119491', '0.00', '2026-09-10 02:15:13'),
('154', '2', '4', '2023119492', '0.00', '2026-09-10 02:15:13'),
('155', '2', '4', '2023119494', '0.00', '2026-09-10 02:15:13'),
('156', '2', '4', '2023119495', '0.00', '2026-09-10 02:15:13'),
('157', '2', '4', '2023119496', '0.00', '2026-09-10 02:15:13'),
('158', '2', '4', '2023119497', '0.00', '2026-09-10 02:15:13'),
('159', '2', '4', '2023119499', '0.00', '2026-09-10 02:15:13'),
('160', '2', '4', '2023119504', '0.00', '2026-09-10 02:15:13'),
('161', '2', '4', '2023119506', '0.00', '2026-09-10 02:15:13'),
('162', '2', '4', '2023119508', '0.00', '2026-09-10 02:15:13'),
('163', '2', '4', '2023119510', '0.00', '2026-09-10 02:15:13'),
('164', '2', '4', '2023119513', '0.00', '2026-09-10 02:15:13'),
('165', '2', '4', '2023119518', '0.00', '2026-09-10 02:15:13');
INSERT INTO `class_record_scores` (`id`, `column_id`, `class_id`, `student_code`, `score`, `updated_at`) VALUES
('166', '2', '4', '2023119519', '0.00', '2026-09-10 02:15:13'),
('167', '2', '4', '2023119520', '0.00', '2026-09-10 02:15:13'),
('168', '2', '4', '2023119521', '0.00', '2026-09-10 02:15:13'),
('169', '2', '4', '2023119522', '0.00', '2026-09-10 02:15:13'),
('170', '2', '4', '2023119523', '0.00', '2026-09-10 02:15:13'),
('171', '2', '4', '2023119527', '0.00', '2026-09-10 02:15:13'),
('172', '2', '4', '2023119529', '0.00', '2026-09-10 02:15:13'),
('173', '2', '4', '2023119587', '0.00', '2026-09-10 02:15:13'),
('174', '2', '4', '2023119601', '0.00', '2026-09-10 02:15:13'),
('175', '2', '4', '2023119674', '0.00', '2026-09-10 02:15:13'),
('176', '2', '4', '2023119735', '0.00', '2026-09-10 02:15:13'),
('177', '2', '4', '2023119829', '0.00', '2026-09-10 02:15:13'),
('178', '2', '4', '2023119831', '0.00', '2026-09-10 02:15:13'),
('179', '2', '4', 'teacher', '0.00', '2026-09-10 02:15:13'),
('180', '3', '4', '2019113371', '0.00', '2026-09-10 02:15:13'),
('181', '3', '4', '2023119489', '0.00', '2026-09-10 02:15:13'),
('182', '3', '4', '2023119490', '0.00', '2026-09-10 02:15:13'),
('183', '3', '4', '2023119491', '0.00', '2026-09-10 02:15:13'),
('184', '3', '4', '2023119492', '0.00', '2026-09-10 02:15:13'),
('185', '3', '4', '2023119494', '0.00', '2026-09-10 02:15:14'),
('186', '3', '4', '2023119495', '0.00', '2026-09-10 02:15:14'),
('187', '3', '4', '2023119496', '0.00', '2026-09-10 02:15:14'),
('188', '3', '4', '2023119497', '0.00', '2026-09-10 02:15:14'),
('189', '3', '4', '2023119499', '0.00', '2026-09-10 02:15:14'),
('190', '3', '4', '2023119504', '0.00', '2026-09-10 02:15:14'),
('191', '3', '4', '2023119506', '0.00', '2026-09-10 02:15:14'),
('192', '3', '4', '2023119508', '0.00', '2026-09-10 02:15:14'),
('193', '3', '4', '2023119510', '0.00', '2026-09-10 02:15:14'),
('194', '3', '4', '2023119513', '0.00', '2026-09-10 02:15:14'),
('195', '3', '4', '2023119518', '0.00', '2026-09-10 02:15:14'),
('196', '3', '4', '2023119519', '0.00', '2026-09-10 02:15:14'),
('197', '3', '4', '2023119520', '0.00', '2026-09-10 02:15:14'),
('198', '3', '4', '2023119521', '0.00', '2026-09-10 02:15:14'),
('199', '3', '4', '2023119522', '0.00', '2026-09-10 02:15:14'),
('200', '3', '4', '2023119523', '0.00', '2026-09-10 02:15:14'),
('201', '3', '4', '2023119527', '0.00', '2026-09-10 02:15:14'),
('202', '3', '4', '2023119529', '0.00', '2026-09-10 02:15:14'),
('203', '3', '4', '2023119587', '0.00', '2026-09-10 02:15:14'),
('204', '3', '4', '2023119601', '0.00', '2026-09-10 02:15:14'),
('205', '3', '4', '2023119674', '0.00', '2026-09-10 02:15:14'),
('206', '3', '4', '2023119735', '0.00', '2026-09-10 02:15:14'),
('207', '3', '4', '2023119829', '0.00', '2026-09-10 02:15:14'),
('208', '3', '4', '2023119831', '0.00', '2026-09-10 02:15:14'),
('209', '3', '4', 'teacher', '0.00', '2026-09-10 02:15:14'),
('210', '4', '4', '2019113371', '0.00', '2026-09-10 02:15:14'),
('211', '4', '4', '2023119489', '0.00', '2026-09-10 02:15:14'),
('212', '4', '4', '2023119490', '0.00', '2026-09-10 02:15:14'),
('213', '4', '4', '2023119491', '0.00', '2026-09-10 02:15:14'),
('214', '4', '4', '2023119492', '0.00', '2026-09-10 02:15:14'),
('215', '4', '4', '2023119494', '0.00', '2026-09-10 02:15:14');
INSERT INTO `class_record_scores` (`id`, `column_id`, `class_id`, `student_code`, `score`, `updated_at`) VALUES
('216', '4', '4', '2023119495', '0.00', '2026-09-10 02:15:14'),
('217', '4', '4', '2023119496', '0.00', '2026-09-10 02:15:14'),
('218', '4', '4', '2023119497', '0.00', '2026-09-10 02:15:14'),
('219', '4', '4', '2023119499', '0.00', '2026-09-10 02:15:14'),
('220', '4', '4', '2023119504', '0.00', '2026-09-10 02:15:14'),
('221', '4', '4', '2023119506', '0.00', '2026-09-10 02:15:14'),
('222', '4', '4', '2023119508', '0.00', '2026-09-10 02:15:14'),
('223', '4', '4', '2023119510', '0.00', '2026-09-10 02:15:14'),
('224', '4', '4', '2023119513', '0.00', '2026-09-10 02:15:14'),
('225', '4', '4', '2023119518', '0.00', '2026-09-10 02:15:14'),
('226', '4', '4', '2023119519', '0.00', '2026-09-10 02:15:14'),
('227', '4', '4', '2023119520', '0.00', '2026-09-10 02:15:14'),
('228', '4', '4', '2023119521', '0.00', '2026-09-10 02:15:14'),
('229', '4', '4', '2023119522', '0.00', '2026-09-10 02:15:14'),
('230', '4', '4', '2023119523', '0.00', '2026-09-10 02:15:14'),
('231', '4', '4', '2023119527', '0.00', '2026-09-10 02:15:14'),
('232', '4', '4', '2023119529', '0.00', '2026-09-10 02:15:14'),
('233', '4', '4', '2023119587', '0.00', '2026-09-10 02:15:14'),
('234', '4', '4', '2023119601', '0.00', '2026-09-10 02:15:14'),
('235', '4', '4', '2023119674', '0.00', '2026-09-10 02:15:14'),
('236', '4', '4', '2023119735', '0.00', '2026-09-10 02:15:14'),
('237', '4', '4', '2023119829', '0.00', '2026-09-10 02:15:14'),
('238', '4', '4', '2023119831', '0.00', '2026-09-10 02:15:14'),
('239', '4', '4', 'teacher', '0.00', '2026-09-10 02:15:14');
/*!40000 ALTER TABLE `class_record_scores` ENABLE KEYS */;
UNLOCK TABLES;

-- --------------------------------------------------------
-- Table structure for `class_record_weights`
-- --------------------------------------------------------

DROP TABLE IF EXISTS `class_record_weights`;
CREATE TABLE `class_record_weights` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `class_id` int(11) NOT NULL,
  `written_pct` int(11) NOT NULL DEFAULT 20,
  `performance_pct` int(11) NOT NULL DEFAULT 20,
  `exam_pct` int(11) NOT NULL DEFAULT 40,
  `attendance_pct` int(11) NOT NULL DEFAULT 10,
  `deportment_pct` int(11) NOT NULL DEFAULT 10,
  `extra_weights` text DEFAULT NULL COMMENT 'JSON array of {label, pct} extra weight categories',
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `grading_method` varchar(20) NOT NULL DEFAULT 'sum_of_points',
  `base_grade` int(11) NOT NULL DEFAULT 50,
  `midterm_weight` int(11) NOT NULL DEFAULT 40,
  `final_weight` int(11) NOT NULL DEFAULT 60,
  PRIMARY KEY (`id`),
  UNIQUE KEY `class_id` (`class_id`)
) ENGINE=InnoDB AUTO_INCREMENT=7 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Dumping data for table `class_record_weights`
LOCK TABLES `class_record_weights` WRITE;
/*!40000 ALTER TABLE `class_record_weights` DISABLE KEYS */;
INSERT INTO `class_record_weights` (`id`, `class_id`, `written_pct`, `performance_pct`, `exam_pct`, `attendance_pct`, `deportment_pct`, `extra_weights`, `updated_at`, `grading_method`, `base_grade`, `midterm_weight`, `final_weight`) VALUES
('1', '4', '20', '40', '30', '10', '10', '[]', '2026-08-16 21:32:52', 'sum_of_points', '50', '40', '60'),
('2', '2', '20', '20', '40', '10', '10', '[]', '2026-09-10 01:36:51', 'sum_of_points', '50', '40', '60');
/*!40000 ALTER TABLE `class_record_weights` ENABLE KEYS */;
UNLOCK TABLES;

-- --------------------------------------------------------
-- Table structure for `class_topic_difficulty`
-- --------------------------------------------------------

DROP TABLE IF EXISTS `class_topic_difficulty`;
CREATE TABLE `class_topic_difficulty` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `class_id` int(11) NOT NULL,
  `topic` varchar(255) NOT NULL,
  `avg_score_pct` decimal(5,2) DEFAULT 0.00,
  `total_attempts` int(11) DEFAULT 0,
  `last_updated` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `students_attempted` int(11) NOT NULL DEFAULT 0,
  `difficulty_label` varchar(20) NOT NULL DEFAULT 'Moderate',
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_class_topic` (`class_id`,`topic`),
  KEY `idx_class_id` (`class_id`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Dumping data for table `class_topic_difficulty`
LOCK TABLES `class_topic_difficulty` WRITE;
/*!40000 ALTER TABLE `class_topic_difficulty` DISABLE KEYS */;
INSERT INTO `class_topic_difficulty` (`id`, `class_id`, `topic`, `avg_score_pct`, `total_attempts`, `last_updated`, `students_attempted`, `difficulty_label`) VALUES
('1', '2', 'General', '17.50', '1', '2026-08-10 00:04:06', '0', 'Moderate');
/*!40000 ALTER TABLE `class_topic_difficulty` ENABLE KEYS */;
UNLOCK TABLES;

-- --------------------------------------------------------
-- Table structure for `classes`
-- --------------------------------------------------------

DROP TABLE IF EXISTS `classes`;
CREATE TABLE `classes` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `class_code` varchar(10) NOT NULL,
  `class_name` varchar(100) NOT NULL,
  `subject` varchar(100) DEFAULT NULL,
  `section` varchar(20) DEFAULT NULL,
  `year_level` int(2) DEFAULT NULL,
  `program_code` varchar(20) DEFAULT NULL,
  `schedule_json` text DEFAULT NULL,
  `schedule_room` varchar(50) DEFAULT NULL,
  `school_year` varchar(20) DEFAULT NULL,
  `is_archived` tinyint(1) NOT NULL DEFAULT 0,
  `archived_at` datetime DEFAULT NULL,
  `teacher_code` varchar(50) NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `is_subject_only` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `class_code` (`class_code`),
  KEY `idx_teacher_code` (`teacher_code`),
  KEY `idx_classes_archived` (`is_archived`),
  KEY `idx_program_code` (`program_code`)
) ENGINE=InnoDB AUTO_INCREMENT=34 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Dumping data for table `classes`
LOCK TABLES `classes` WRITE;
/*!40000 ALTER TABLE `classes` DISABLE KEYS */;
INSERT INTO `classes` (`id`, `class_code`, `class_name`, `subject`, `section`, `year_level`, `program_code`, `schedule_json`, `schedule_room`, `school_year`, `is_archived`, `archived_at`, `teacher_code`, `created_at`, `is_subject_only`) VALUES
('1', 'CAP02', 'CAPSTONE PROJECT 01', 'CAPSTONE PROJECT 01', NULL, NULL, 'IS', NULL, NULL, NULL, '0', NULL, 'teacher', '2026-08-09 23:20:51', '1'),
('2', 'CAP02-A', 'CAPSTONE PROJECT 01', '', 'A', '4', 'IS', '[]', '', NULL, '0', NULL, 'teacher', '2026-08-09 23:21:20', '0'),
('3', 'CAP09', 'CAPSTONE PROJECT 02', 'CAPSTONE PROJECT 02', NULL, NULL, 'IS', NULL, NULL, NULL, '0', NULL, 'teacher', '2026-08-09 23:35:36', '1'),
('4', 'CAP09-A', 'CAPSTONE PROJECT 02', '', 'A', '4', 'IS', '[]', '', NULL, '0', NULL, 'teacher', '2026-08-09 23:36:31', '0'),
('8', 'ADV03', 'BUSINESS INTELLIGENCE', 'ADV  03', NULL, NULL, 'IS', NULL, NULL, NULL, '0', NULL, 'p005', '2026-09-10 09:10:35', '1'),
('9', 'ADV07B', 'BUSINESS INTELLIGENCE', 'ADV  03', 'B', '4', 'IS', '{\"technopal_schedule_codes\":[\"043059ADV  03\"],\"synced_at\":\"2026-09-10 09:10:35\",\"academic_year\":\"2026-2027\",\"semester\":\"1\"}', NULL, '2026-2027', '0', NULL, 'p005', '2026-09-10 09:10:35', '0'),
('10', 'ADV7D5', 'BUSINESS INTELLIGENCE', 'ADV  03', 'A', '4', 'IS', '{\"technopal_schedule_codes\":[\"043060ADV  03\"],\"synced_at\":\"2026-09-10 09:10:38\",\"academic_year\":\"2026-2027\",\"semester\":\"1\"}', NULL, '2026-2027', '0', NULL, 'p005', '2026-09-10 09:10:38', '0'),
('11', 'GEC109', 'ETHICS', 'GEC  109', NULL, NULL, 'IS', NULL, NULL, NULL, '0', NULL, 'p005', '2026-09-10 09:10:38', '1'),
('12', 'GEC630', 'ETHICS', 'GEC  109', 'A', '3', 'IS', '{\"technopal_schedule_codes\":[\"043062GEC  109\"],\"synced_at\":\"2026-09-10 09:10:38\",\"academic_year\":\"2026-2027\",\"semester\":\"1\"}', NULL, '2026-2027', '0', NULL, 'p005', '2026-09-10 09:10:38', '0'),
('13', 'GECF31', 'ETHICS', 'GEC  109', 'B', '3', 'IS', '{\"technopal_schedule_codes\":[\"043061GEC  109\"],\"synced_at\":\"2026-09-10 09:10:41\",\"academic_year\":\"2026-2027\",\"semester\":\"1\"}', NULL, '2026-2027', '0', NULL, 'p005', '2026-09-10 09:10:41', '0'),
('14', 'GEC104', 'THE CONTEMPORARY WORLD', 'GEC  104', NULL, NULL, 'IS', NULL, NULL, NULL, '0', NULL, 'p005', '2026-09-10 09:10:43', '1'),
('15', 'GECD7A', 'THE CONTEMPORARY WORLD', 'GEC  104', 'B', '2', 'IS', '{\"technopal_schedule_codes\":[\"043056GEC  104\"],\"synced_at\":\"2026-09-10 09:10:43\",\"academic_year\":\"2026-2027\",\"semester\":\"1\"}', NULL, '2026-2027', '0', NULL, 'p005', '2026-09-10 09:10:43', '0'),
('16', 'DM107', 'BASIC ELECTRONICS', 'DM  107', NULL, NULL, 'IS', NULL, NULL, NULL, '0', NULL, 'p005', '2026-09-10 09:10:46', '1'),
('17', 'DM1481', 'BASIC ELECTRONICS', 'DM  107', 'B', '2', 'IS', '{\"technopal_schedule_codes\":[\"043056DM  107\"],\"synced_at\":\"2026-09-10 09:10:46\",\"academic_year\":\"2026-2027\",\"semester\":\"1\"}', NULL, '2026-2027', '0', NULL, 'p005', '2026-09-10 09:10:46', '0'),
('18', 'NSTP', 'CWTS/LTS', 'NSTP       1', NULL, NULL, 'ABH', NULL, NULL, NULL, '0', NULL, 'p005', '2026-09-10 09:10:47', '1'),
('19', 'NST195', 'CWTS/LTS', 'NSTP       1', 'C', '2', 'ABH', '{\"technopal_schedule_codes\":[\"043063NSTP       1\"],\"synced_at\":\"2026-09-10 09:10:47\",\"academic_year\":\"2026-2027\",\"semester\":\"1\"}', NULL, '2026-2027', '0', NULL, 'p005', '2026-09-10 09:10:47', '0'),
('20', 'GECD4B', 'THE CONTEMPORARY WORLD', 'GEC  104', 'A', '1', 'IS', '{\"technopal_schedule_codes\":[\"043056GEC  104\"],\"synced_at\":\"2026-09-10 09:10:47\",\"academic_year\":\"2026-2027\",\"semester\":\"1\"}', NULL, '2026-2027', '0', NULL, 'p005', '2026-09-10 09:10:47', '0'),
('21', 'GECF36', 'THE CONTEMPORARY WORLD', 'GEC  104', 'A', '2', 'IS', '{\"technopal_schedule_codes\":[\"043057GEC  104\"],\"synced_at\":\"2026-09-10 09:10:47\",\"academic_year\":\"2026-2027\",\"semester\":\"1\"}', NULL, '2026-2027', '0', NULL, 'p005', '2026-09-10 09:10:47', '0'),
('22', 'GEC1', 'READINGS IN PHIL. HISTORY', 'GEC    102', NULL, NULL, 'IS', NULL, NULL, NULL, '0', NULL, 'p005', '2026-09-10 09:10:50', '1'),
('23', 'GEC925', 'READINGS IN PHIL. HISTORY', 'GEC    102', 'A', '1', 'IS', '{\"technopal_schedule_codes\":[\"043058GEC    102\"],\"synced_at\":\"2026-09-10 09:10:50\",\"academic_year\":\"2026-2027\",\"semester\":\"1\"}', NULL, '2026-2027', '0', NULL, 'p005', '2026-09-10 09:10:50', '0'),
('24', 'NST2AE', 'CWTS/LTS', 'NSTP       1', 'B', '1', 'IS', '{\"technopal_schedule_codes\":[\"043063NSTP       1\"],\"synced_at\":\"2026-09-10 09:10:54\",\"academic_year\":\"2026-2027\",\"semester\":\"1\"}', NULL, '2026-2027', '0', NULL, 'p005', '2026-09-10 09:10:54', '0'),
('25', 'DM10AE', 'BASIC ELECTRONICS', 'DM  107', 'A', '1', 'IS', '{\"technopal_schedule_codes\":[\"043057DM  107\"],\"synced_at\":\"2026-09-10 09:10:58\",\"academic_year\":\"2026-2027\",\"semester\":\"1\"}', NULL, '2026-2027', '0', NULL, 'p005', '2026-09-10 09:10:58', '0'),
('26', 'GEC666', 'READINGS IN PHIL. HISTORY', 'GEC    102', 'B', '1', 'IS', '{\"technopal_schedule_codes\":[\"043063GEC    102\"],\"synced_at\":\"2026-09-10 09:10:58\",\"academic_year\":\"2026-2027\",\"semester\":\"1\"}', NULL, '2026-2027', '0', NULL, 'p005', '2026-09-10 09:10:58', '0'),
('27', 'EDUC1', 'THE CHILD AND ADOLESCENT LEARNERS AND LEARNING PRINCIPLES', 'EDUC   1', NULL, NULL, 'BSEDMATH', NULL, NULL, NULL, '0', NULL, 'p008', '2026-09-10 09:12:49', '1'),
('28', 'EDU722', 'THE CHILD AND ADOLESCENT LEARNERS AND LEARNING PRINCIPLES', 'EDUC   1', 'B', '1', 'BSEDMATH', '{\"technopal_schedule_codes\":[\"043347EDUC   1\"],\"synced_at\":\"2026-09-10 09:12:49\",\"academic_year\":\"2026-2027\",\"semester\":\"1\"}', NULL, '2026-2027', '0', NULL, 'p008', '2026-09-10 09:12:49', '0'),
('29', 'EDUF86', 'THE CHILD AND ADOLESCENT LEARNERS AND LEARNING PRINCIPLES', 'EDUC   1', 'C', '1', 'BPED', '{\"technopal_schedule_codes\":[\"043328EDUC   1\"],\"synced_at\":\"2026-09-10 09:12:52\",\"academic_year\":\"2026-2027\",\"semester\":\"1\"}', NULL, '2026-2027', '0', NULL, 'p008', '2026-09-10 09:12:52', '0'),
('30', 'EDU170', 'THE CHILD AND ADOLESCENT LEARNERS AND LEARNING PRINCIPLES', 'EDUC   1', 'A', '1', 'BSEDMATH', '{\"technopal_schedule_codes\":[\"043129EDUC   1\"],\"synced_at\":\"2026-09-10 09:12:56\",\"academic_year\":\"2026-2027\",\"semester\":\"1\"}', NULL, '2026-2027', '0', NULL, 'p008', '2026-09-10 09:12:56', '0'),
('31', 'EDUBF0', 'THE CHILD AND ADOLESCENT LEARNERS AND LEARNING PRINCIPLES', 'EDUC   1', 'A', '1', 'BSEDSS', '{\"technopal_schedule_codes\":[\"043387EDUC   1\"],\"synced_at\":\"2026-09-10 09:13:01\",\"academic_year\":\"2026-2027\",\"semester\":\"1\"}', NULL, '2026-2027', '0', NULL, 'p008', '2026-09-10 09:13:01', '0'),
('32', 'EDUE45', 'THE CHILD AND ADOLESCENT LEARNERS AND LEARNING PRINCIPLES', 'EDUC   1', 'B', '1', 'BSEDSS', '{\"technopal_schedule_codes\":[\"043388EDUC   1\"],\"synced_at\":\"2026-09-10 09:13:05\",\"academic_year\":\"2026-2027\",\"semester\":\"1\"}', NULL, '2026-2027', '0', NULL, 'p008', '2026-09-10 09:13:05', '0'),
('33', 'EDU1C7', 'THE CHILD AND ADOLESCENT LEARNERS AND LEARNING PRINCIPLES', 'EDUC   1', 'C', '1', 'BSEDMAPEH', '{\"technopal_schedule_codes\":[\"043328EDUC   1\"],\"synced_at\":\"2026-09-10 09:13:09\",\"academic_year\":\"2026-2027\",\"semester\":\"1\"}', NULL, '2026-2027', '0', NULL, 'p008', '2026-09-10 09:13:09', '0');
/*!40000 ALTER TABLE `classes` ENABLE KEYS */;
UNLOCK TABLES;

-- --------------------------------------------------------
-- Table structure for `live_admission`
-- --------------------------------------------------------

DROP TABLE IF EXISTS `live_admission`;
CREATE TABLE `live_admission` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `session_id` int(11) NOT NULL,
  `student_code` varchar(50) NOT NULL,
  `status` enum('waiting','admitted','denied') NOT NULL DEFAULT 'waiting',
  `requested_at` datetime NOT NULL DEFAULT current_timestamp(),
  `admitted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `session_student` (`session_id`,`student_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------
-- Table structure for `live_attendance`
-- --------------------------------------------------------

DROP TABLE IF EXISTS `live_attendance`;
CREATE TABLE `live_attendance` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `session_id` int(11) NOT NULL,
  `student_code` varchar(50) NOT NULL,
  `joined_at` datetime NOT NULL DEFAULT current_timestamp(),
  `left_at` datetime DEFAULT NULL,
  `duration_minutes` int(11) DEFAULT 0,
  `duration_seconds` int(11) DEFAULT 0,
  `participation_percent` decimal(5,2) DEFAULT 0.00,
  `status` varchar(20) NOT NULL DEFAULT 'present',
  `score` decimal(4,2) DEFAULT 2.00,
  PRIMARY KEY (`id`),
  UNIQUE KEY `session_student_att` (`session_id`,`student_code`)
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Dumping data for table `live_attendance`
LOCK TABLES `live_attendance` WRITE;
/*!40000 ALTER TABLE `live_attendance` DISABLE KEYS */;
INSERT INTO `live_attendance` (`id`, `session_id`, `student_code`, `joined_at`, `left_at`, `duration_minutes`, `duration_seconds`, `participation_percent`, `status`, `score`) VALUES
('1', '1', '2023119490', '2026-08-13 22:53:24', '2026-08-13 22:55:03', '2', '99', '0.20', 'absent', '0.00'),
('2', '4', '2023119490', '2026-09-10 01:01:27', '2026-09-10 01:28:48', '27', '1641', '78.30', 'present', '2.00');
/*!40000 ALTER TABLE `live_attendance` ENABLE KEYS */;
UNLOCK TABLES;

-- --------------------------------------------------------
-- Table structure for `live_peers`
-- --------------------------------------------------------

DROP TABLE IF EXISTS `live_peers`;
CREATE TABLE `live_peers` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `session_id` int(11) NOT NULL,
  `user_code` varchar(50) NOT NULL,
  `peer_id` varchar(120) NOT NULL,
  `name` varchar(120) NOT NULL,
  `role` varchar(20) NOT NULL DEFAULT 'STUDENT',
  `registered_at` datetime NOT NULL DEFAULT current_timestamp(),
  `last_seen` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `is_video_on` tinyint(1) NOT NULL DEFAULT 1,
  `is_audio_on` tinyint(1) NOT NULL DEFAULT 1,
  `is_screen_on` tinyint(1) NOT NULL DEFAULT 0,
  `is_hand_raised` tinyint(1) NOT NULL DEFAULT 0,
  `last_heartbeat` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `session_user` (`session_id`,`user_code`)
) ENGINE=InnoDB AUTO_INCREMENT=11 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Dumping data for table `live_peers`
LOCK TABLES `live_peers` WRITE;
/*!40000 ALTER TABLE `live_peers` DISABLE KEYS */;
INSERT INTO `live_peers` (`id`, `session_id`, `user_code`, `peer_id`, `name`, `role`, `registered_at`, `last_seen`, `is_video_on`, `is_audio_on`, `is_screen_on`, `is_hand_raised`, `last_heartbeat`) VALUES
('1', '1', 'teacher', 'cenlearn_27d80ed82d508e1373eebe9d778c6b39', '', 'TEACHER', '2026-08-13 08:31:55', '2026-08-13 22:54:34', '1', '1', '0', '0', '2026-09-10 09:39:40'),
('2', '1', '2023119490', 'ff749cb9-0f46-42c2-baf1-f380c9804370', 'JOHN CARL DARA-UG', 'STUDENT', '2026-08-13 22:53:24', '2026-08-17 21:32:50', '1', '1', '0', '0', '2026-09-10 09:39:40'),
('3', '2', 'teacher', 'cenlearn_27d80ed82d508e1373eebe9d778c6b39', '', 'TEACHER', '2026-08-13 22:55:38', '2026-08-17 21:32:50', '1', '1', '0', '0', '2026-09-10 09:39:40'),
('4', '3', 'teacher', 'cenlearn_27d80ed82d508e1373eebe9d778c6b39', '', 'TEACHER', '2026-08-17 00:08:04', '2026-08-17 21:32:50', '1', '1', '0', '0', '2026-09-10 09:39:40'),
('5', '4', 'teacher', 'cenlearn_3e415aa796501ed473326101bb8dc5f1', '', 'TEACHER', '2026-09-10 01:00:47', '2026-09-10 01:35:39', '1', '1', '0', '0', '2026-09-10 09:39:40'),
('6', '4', '2023119490', '9cd1387c-56da-45d3-877a-455e3df87751', 'JOHN CARL DARA-UG', 'STUDENT', '2026-09-10 01:01:35', '2026-09-10 01:35:40', '1', '1', '0', '0', '2026-09-10 09:39:40');
/*!40000 ALTER TABLE `live_peers` ENABLE KEYS */;
UNLOCK TABLES;

-- --------------------------------------------------------
-- Table structure for `live_sessions`
-- --------------------------------------------------------

DROP TABLE IF EXISTS `live_sessions`;
CREATE TABLE `live_sessions` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `class_id` int(11) NOT NULL,
  `teacher_code` varchar(50) NOT NULL,
  `room_id` varchar(100) NOT NULL,
  `title` varchar(200) DEFAULT NULL,
  `scheduled_at` datetime DEFAULT NULL,
  `started_at` datetime DEFAULT NULL,
  `ended_at` datetime DEFAULT NULL,
  `status` enum('scheduled','live','ended') NOT NULL DEFAULT 'scheduled',
  `term` varchar(20) NOT NULL DEFAULT 'midterm' COMMENT 'midterm or final',
  `present_threshold` int(11) NOT NULL DEFAULT 70,
  `late_threshold` int(11) NOT NULL DEFAULT 30,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `class_id` (`class_id`)
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Dumping data for table `live_sessions`
LOCK TABLES `live_sessions` WRITE;
/*!40000 ALTER TABLE `live_sessions` DISABLE KEYS */;
INSERT INTO `live_sessions` (`id`, `class_id`, `teacher_code`, `room_id`, `title`, `scheduled_at`, `started_at`, `ended_at`, `status`, `term`, `present_threshold`, `late_threshold`, `created_at`) VALUES
('1', '4', 'teacher', 'cenlearn_27d80ed82d508e1373eebe9d778c6b39', 'Live Class: Aug 13, 08:31 AM', '2026-08-13 08:31:00', '2026-08-13 08:31:39', '2026-08-13 22:55:03', 'ended', 'midterm', 70, 30, '2026-08-13 08:31:31'),
('2', '4', 'teacher', 'cenlearn_27d80ed82d508e1373eebe9d778c6b39', 'Live Class: Aug 13, 10:55 PM', '2026-08-13 22:55:00', '2026-08-13 22:55:34', '2026-08-13 23:16:03', 'ended', 'midterm', 70, 30, '2026-08-13 22:55:27'),
('3', '4', 'teacher', 'cenlearn_27d80ed82d508e1373eebe9d778c6b39', 'Live Class: Aug 17, 12:07 AM', '2026-08-17 00:07:00', '2026-08-17 00:07:56', '2026-08-17 21:13:09', 'ended', 'midterm', 70, 30, '2026-08-17 00:07:50'),
('4', '2', 'teacher', 'cenlearn_3e415aa796501ed473326101bb8dc5f1', 'Live Class: Sep 10, 01:00 AM', '2026-09-10 01:00:00', '2026-09-10 01:00:44', '2026-09-10 01:35:39', 'ended', 'midterm', 70, 30, '2026-09-10 01:00:37');
/*!40000 ALTER TABLE `live_sessions` ENABLE KEYS */;
UNLOCK TABLES;

-- --------------------------------------------------------
-- Table structure for `login_attempts`
-- --------------------------------------------------------

DROP TABLE IF EXISTS `login_attempts`;
CREATE TABLE `login_attempts` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `identifier` varchar(150) NOT NULL,
  `attempted_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `identifier` (`identifier`),
  KEY `attempted_at` (`attempted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------
-- Table structure for `material_repository`
-- --------------------------------------------------------

DROP TABLE IF EXISTS `material_repository`;
CREATE TABLE `material_repository` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `teacher_code` varchar(50) NOT NULL,
  `title` varchar(200) NOT NULL,
  `filename` varchar(255) NOT NULL,
  `original_name` varchar(255) NOT NULL,
  `file_size` int(11) DEFAULT 0,
  `file_hash` varchar(64) NOT NULL,
  `topic` varchar(200) DEFAULT NULL,
  `uploaded_at` datetime NOT NULL DEFAULT current_timestamp(),
  `description` text DEFAULT NULL,
  `file_type` varchar(100) DEFAULT NULL,
  `subject` varchar(100) DEFAULT NULL,
  `program_code` varchar(20) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `teacher_hash` (`teacher_code`,`file_hash`),
  KEY `teacher_code` (`teacher_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------
-- Table structure for `published_grades`
-- --------------------------------------------------------

DROP TABLE IF EXISTS `published_grades`;
CREATE TABLE `published_grades` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `class_id` int(11) NOT NULL,
  `student_code` varchar(50) NOT NULL,
  `term` varchar(20) NOT NULL COMMENT 'midterm or final',
  `grade` decimal(6,2) DEFAULT NULL,
  `transmuted` varchar(10) DEFAULT NULL,
  `remarks` varchar(20) DEFAULT NULL COMMENT 'Passed or Failed',
  `published_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `class_student_term` (`class_id`,`student_code`,`term`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------
-- Table structure for `quiz_attempts`
-- --------------------------------------------------------

DROP TABLE IF EXISTS `quiz_attempts`;
CREATE TABLE `quiz_attempts` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `quiz_id` int(11) NOT NULL,
  `student_code` varchar(50) NOT NULL,
  `started_at` datetime NOT NULL DEFAULT current_timestamp(),
  `last_heartbeat` datetime NOT NULL DEFAULT current_timestamp(),
  `total_paused_seconds` int(11) DEFAULT 0,
  `tab_switches` int(11) DEFAULT 0,
  `fullscreen_exits` int(11) DEFAULT 0,
  `answers` text DEFAULT NULL,
  `status` enum('in_progress','submitted','terminated') NOT NULL DEFAULT 'in_progress',
  `shuffle_seed` bigint(20) DEFAULT NULL,
  `question_order` text DEFAULT NULL,
  `options_order` text DEFAULT NULL,
  `start_time` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_quiz_student` (`quiz_id`,`student_code`,`status`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Dumping data for table `quiz_attempts`
LOCK TABLES `quiz_attempts` WRITE;
/*!40000 ALTER TABLE `quiz_attempts` DISABLE KEYS */;
INSERT INTO `quiz_attempts` (`id`, `quiz_id`, `student_code`, `started_at`, `last_heartbeat`, `total_paused_seconds`, `tab_switches`, `fullscreen_exits`, `answers`, `status`, `shuffle_seed`, `question_order`, `options_order`, `start_time`) VALUES
('1', '1', '2023119490', '2026-08-10 00:01:43', '2026-08-10 00:04:03', '0', '1', '0', '{\"1\":\"Heart\",\"2\":\"H\\u2082O\",\"3\":\"true\",\"4\":\"true\",\"5\":\"true\",\"6\":\"true\",\"7\":\"elephant\",\"8\":\"sunflower\",\"10\":\"yellow, blue, red\"}', 'submitted', NULL, NULL, NULL, '2026-09-10 09:39:40');
/*!40000 ALTER TABLE `quiz_attempts` ENABLE KEYS */;
UNLOCK TABLES;

-- --------------------------------------------------------
-- Table structure for `quiz_questions`
-- --------------------------------------------------------

DROP TABLE IF EXISTS `quiz_questions`;
CREATE TABLE `quiz_questions` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `quiz_id` int(11) NOT NULL,
  `topic` varchar(255) DEFAULT NULL,
  `question_text` text NOT NULL,
  `question_type` varchar(30) NOT NULL DEFAULT 'multiple_choice' COMMENT 'multiple_choice, true_false, identification, enumeration, essay',
  `options` text DEFAULT NULL COMMENT 'JSON array',
  `correct_answer` text DEFAULT NULL,
  `points` int(11) DEFAULT 1,
  `question_uid` varchar(50) DEFAULT NULL,
  `options_data` longtext DEFAULT NULL,
  `correct_option_ids` text DEFAULT NULL,
  `acceptable_answers` text DEFAULT NULL,
  `matching_pairs` text DEFAULT NULL,
  `rubric_json` text DEFAULT NULL,
  `required_concepts` text DEFAULT NULL,
  `module_id` int(11) DEFAULT NULL,
  `module_version` varchar(20) DEFAULT '1.0',
  `difficulty` varchar(20) DEFAULT 'medium',
  `explanation` text DEFAULT NULL,
  `case_sensitive` tinyint(1) DEFAULT 0,
  `spelling_tolerance` int(11) DEFAULT 1,
  `order_matters` tinyint(1) DEFAULT 0,
  `truth_value` tinyint(1) DEFAULT NULL,
  `incorrect_phrase` varchar(255) DEFAULT NULL,
  `correct_replacement` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `quiz_id` (`quiz_id`)
) ENGINE=InnoDB AUTO_INCREMENT=58 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Dumping data for table `quiz_questions`
LOCK TABLES `quiz_questions` WRITE;
/*!40000 ALTER TABLE `quiz_questions` DISABLE KEYS */;
INSERT INTO `quiz_questions` (`id`, `quiz_id`, `topic`, `question_text`, `question_type`, `options`, `correct_answer`, `points`, `question_uid`, `options_data`, `correct_option_ids`, `acceptable_answers`, `matching_pairs`, `rubric_json`, `required_concepts`, `module_id`, `module_version`, `difficulty`, `explanation`, `case_sensitive`, `spelling_tolerance`, `order_matters`, `truth_value`, `incorrect_phrase`, `correct_replacement`) VALUES
('1', '1', 'General', 'Which organ pumps blood throughout the human body?', 'multiple_choice', '[\"Brain\",\"Lungs\",\"Heart\",\"Liver\"]', 'C. Heart', '2', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '1.0', 'medium', NULL, '0', '1', '0', NULL, NULL, NULL),
('2', '1', 'General', 'What is the chemical symbol for water?', 'multiple_choice', '[\"CO\\u2082\",\"H\\u2082O\",\"O\\u2082\",\"NaCl\"]', 'B. H₂O', '2', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '1.0', 'medium', NULL, '0', '1', '0', NULL, NULL, NULL),
('3', '1', 'General', 'The Earth revolves around the Sun.', 'true_false', '[]', 'True', '2', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '1.0', 'medium', NULL, '0', '1', '0', NULL, NULL, NULL),
('4', '1', 'General', 'Fish can live without water.', 'true_false', '[]', 'False', '2', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '1.0', 'medium', NULL, '0', '1', '0', NULL, NULL, NULL),
('5', '1', 'General', 'The capital of Japan is Beijing.', 'true_false', '[]', 'Tokyo', '2', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '1.0', 'medium', NULL, '0', '1', '0', NULL, NULL, NULL),
('6', '1', 'General', 'Plants make their own food through photosynthesis.', 'true_false', '[]', 'True', '2', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '1.0', 'medium', NULL, '0', '1', '0', NULL, NULL, NULL),
('7', '1', 'General', 'It is the largest land animal on Earth.', 'identification', '[]', 'Elephant', '2', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '1.0', 'medium', NULL, '0', '1', '0', NULL, NULL, NULL),
('8', '1', 'General', 'It is the process by which plants make food using sunlight.', 'identification', '[]', 'Photosynthesis', '2', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '1.0', 'medium', NULL, '0', '1', '0', NULL, NULL, NULL),
('9', '1', 'General', 'Name the three states of matter.', 'enumeration', '[]', 'Solid, Liquid, Gas', '2', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '1.0', 'medium', NULL, '0', '1', '0', NULL, NULL, NULL),
('10', '1', 'General', 'Give two primary colors.', 'enumeration', '[]', 'Red, Blue (also Yellow)', '2', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '1.0', 'medium', NULL, '0', '1', '0', NULL, NULL, NULL),
('11', '1', 'General', 'Why is water important to living things? (2–3 sentences)', 'essay', '[]', 'Teacher Grading / Rubric', '10', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '1.0', 'medium', NULL, '0', '1', '0', NULL, NULL, NULL),
('12', '1', 'General', 'Explain why plants are important to humans. (2–3 sentences)', 'essay', '[]', 'Teacher Grading / Rubric', '10', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '1.0', 'medium', NULL, '0', '1', '0', NULL, NULL, NULL),
('15', '3', 'General', 'Which organ pumps blood throughout the human body?', 'multiple_choice', '[\"Brain\",\"Lungs\",\"Heart\",\"Liver\"]', 'Heart', '2', 'MCQ-001', '', '', '[]', '[]', '[]', '[]', NULL, '1.0', 'medium', '', '0', '1', '0', NULL, '', ''),
('16', '3', 'General', 'Which of the following are primary colors? (Select all correct answers)', 'multi_select', '[\"Red\",\"Green\",\"Blue\",\"Yellow\"]', 'red, blue, yellow', '2', 'MSQ-002', '', '', '[]', '[]', '[]', '[]', NULL, '1.0', 'medium', '', '0', '1', '0', NULL, '', ''),
('17', '3', 'General', 'The Earth revolves around the Sun. True / False', 'true_false', '[]', 'True', '1', 'TF-003', '', '', '[]', '[]', '[]', '[]', NULL, '1.0', 'medium', '', '0', '1', '0', '1', '', ''),
('18', '3', 'General', 'Photosynthesis occurs in the mitochondria of plant cells.', 'modified_true_false', '[]', 'False (Chloroplasts)', '2', 'MTF-004', '', '', '[]', '[]', '[]', '[]', NULL, '1.0', 'medium', '', '0', '1', '0', '0', '', 'Chloroplasts'),
('19', '3', 'General', 'What is the largest land mammal on Earth?', 'identification', '[]', 'Elephant', '1', 'ID-005', '', '', '[\"Elephant\"]', '[]', '[]', '[]', NULL, '1.0', 'medium', '', '0', '1', '0', NULL, '', ''),
('20', '3', 'General', 'Name the three states of matter.', 'enumeration', '[]', 'Solid, Liquid, Gas', '3', 'ENUM-006', '', '', '[\"Solid\",\"Liquid\",\"Gas\"]', '[]', '[]', '[]', NULL, '1.0', 'medium', '', '0', '1', '0', NULL, '', ''),
('21', '3', 'General', 'Match Column A terms with Column B definitions.', 'matching', '[]', '1-B, 2-C, 3-A', '3', 'MATCH-007', '', '', '[]', '[{\"col_a_id\":\"a-1\",\"col_a_text\":\"Predictive Analytics\",\"col_b_id\":\"b-B\",\"col_b_text\":\"Predicts future outcomes\"},{\"col_a_id\":\"a-2\",\"col_a_text\":\"Descriptive Analytics\",\"col_b_id\":\"b-C\",\"col_b_text\":\"Explains historical events\"},{\"col_a_id\":\"a-3\",\"col_a_text\":\"Prescriptive Analytics\",\"col_b_id\":\"b-A\",\"col_b_text\":\"Recommends optimal actions\"}]', '[]', '[]', NULL, '1.0', 'medium', '', '0', '1', '0', NULL, '', ''),
('22', '3', 'General', 'Explain why photosynthesis is essential for life on Earth. Rubric: Understanding (4 pts), Accuracy (3 pts), Clarity (3 pts)', 'essay', '[]', 'Teacher Grading / Rubric', '10', 'ESSAY-008', '', '', '[]', '[]', '[]', '[]', NULL, '1.0', 'medium', '', '0', '1', '0', NULL, '', ''),
('23', '4', 'General', 'Which organ pumps blood throughout the human body?', 'multiple_choice', '[\"Brain\",\"Lungs\",\"Heart\",\"Liver\"]', 'Heart', '2', 'MCQ-001', '', '', '[]', '[]', '[]', '[]', NULL, '1.0', 'medium', '', '0', '1', '0', NULL, '', ''),
('24', '4', 'General', 'Which of the following are primary colors? (Select all correct answers)', 'multi_select', '[\"Red\",\"Green\",\"Blue\",\"Yellow\"]', 'red, blue, yellow', '2', 'MSQ-002', '', '', '[]', '[]', '[]', '[]', NULL, '1.0', 'medium', '', '0', '1', '0', NULL, '', ''),
('25', '4', 'General', 'The Earth revolves around the Sun. True / False', 'true_false', '[]', 'True', '1', 'TF-003', '', '', '[]', '[]', '[]', '[]', NULL, '1.0', 'medium', '', '0', '1', '0', '1', '', ''),
('26', '4', 'General', 'Photosynthesis occurs in the mitochondria of plant cells.', 'modified_true_false', '[]', 'False (Chloroplasts)', '2', 'MTF-004', '', '', '[]', '[]', '[]', '[]', NULL, '1.0', 'medium', '', '0', '1', '0', '0', '', 'Chloroplasts'),
('27', '4', 'General', 'What is the largest land mammal on Earth?', 'identification', '[]', 'Elephant', '1', 'ID-005', '', '', '[\"Elephant\"]', '[]', '[]', '[]', NULL, '1.0', 'medium', '', '0', '1', '0', NULL, '', ''),
('28', '4', 'General', 'Name the three states of matter.', 'enumeration', '[]', 'Solid, Liquid, Gas', '3', 'ENUM-006', '', '', '[\"Solid\",\"Liquid\",\"Gas\"]', '[]', '[]', '[]', NULL, '1.0', 'medium', '', '0', '1', '0', NULL, '', ''),
('29', '4', 'General', 'Match Column A terms with Column B definitions.', 'matching', '[]', '1-B, 2-C, 3-A', '3', 'MATCH-007', '', '', '[]', '[{\"col_a_id\":\"a-1\",\"col_a_text\":\"Predictive Analytics\",\"col_b_id\":\"b-B\",\"col_b_text\":\"Predicts future outcomes\"},{\"col_a_id\":\"a-2\",\"col_a_text\":\"Descriptive Analytics\",\"col_b_id\":\"b-C\",\"col_b_text\":\"Explains historical events\"},{\"col_a_id\":\"a-3\",\"col_a_text\":\"Prescriptive Analytics\",\"col_b_id\":\"b-A\",\"col_b_text\":\"Recommends optimal actions\"}]', '[]', '[]', NULL, '1.0', 'medium', '', '0', '1', '0', NULL, '', ''),
('30', '4', 'General', 'Explain why photosynthesis is essential for life on Earth. Rubric: Understanding (4 pts), Accuracy (3 pts), Clarity (3 pts)', 'essay', '[]', 'Teacher Grading / Rubric', '10', 'ESSAY-008', '', '', '[]', '[]', '[]', '[]', NULL, '1.0', 'medium', '', '0', '1', '0', NULL, '', ''),
('31', '5', 'General', 'Which organ pumps blood throughout the human body?', 'multiple_choice', '[\"Brain\",\"Lungs\",\"Heart\",\"Liver\"]', 'Heart', '2', 'MCQ-001', '', '', '[]', '[]', '[]', '[]', NULL, '1.0', 'medium', '', '0', '1', '0', NULL, '', ''),
('32', '5', 'General', 'Which of the following are primary colors? (Select all correct answers)', 'multi_select', '[\"Red\",\"Green\",\"Blue\",\"Yellow\"]', 'red, blue, yellow', '2', 'MSQ-002', '', '', '[]', '[]', '[]', '[]', NULL, '1.0', 'medium', '', '0', '1', '0', NULL, '', ''),
('33', '5', 'General', 'The Earth revolves around the Sun. True / False', 'true_false', '[]', 'True', '1', 'TF-003', '', '', '[]', '[]', '[]', '[]', NULL, '1.0', 'medium', '', '0', '1', '0', '1', '', ''),
('34', '5', 'General', 'Photosynthesis occurs in the mitochondria of plant cells.', 'modified_true_false', '[]', 'False (Chloroplasts)', '2', 'MTF-004', '', '', '[]', '[]', '[]', '[]', NULL, '1.0', 'medium', '', '0', '1', '0', '0', '', 'Chloroplasts'),
('35', '5', 'General', 'What is the largest land mammal on Earth?', 'identification', '[]', 'Elephant', '1', 'ID-005', '', '', '[\"Elephant\"]', '[]', '[]', '[]', NULL, '1.0', 'medium', '', '0', '1', '0', NULL, '', ''),
('36', '5', 'General', 'Name the three states of matter.', 'enumeration', '[]', 'Solid, Liquid, Gas', '3', 'ENUM-006', '', '', '[\"Solid\",\"Liquid\",\"Gas\"]', '[]', '[]', '[]', NULL, '1.0', 'medium', '', '0', '1', '0', NULL, '', ''),
('37', '5', 'General', 'Match Column A terms with Column B definitions.', 'matching', '[]', '1-B, 2-C, 3-A', '3', 'MATCH-007', '', '', '[]', '[{\"col_a_id\":\"a-1\",\"col_a_text\":\"Predictive Analytics\",\"col_b_id\":\"b-B\",\"col_b_text\":\"Predicts future outcomes\"},{\"col_a_id\":\"a-2\",\"col_a_text\":\"Descriptive Analytics\",\"col_b_id\":\"b-C\",\"col_b_text\":\"Explains historical events\"},{\"col_a_id\":\"a-3\",\"col_a_text\":\"Prescriptive Analytics\",\"col_b_id\":\"b-A\",\"col_b_text\":\"Recommends optimal actions\"}]', '[]', '[]', NULL, '1.0', 'medium', '', '0', '1', '0', NULL, '', ''),
('38', '5', 'General', 'Explain why photosynthesis is essential for life on Earth. Rubric: Understanding (4 pts), Accuracy (3 pts), Clarity (3 pts)', 'essay', '[]', 'Teacher Grading / Rubric', '10', 'ESSAY-008', '', '', '[]', '[]', '[]', '[]', NULL, '1.0', 'medium', '', '0', '1', '0', NULL, '', ''),
('49', '10', 'General', 'Which organ pumps blood throughout the human body?', 'multiple_choice', '[\"Brain\",\"Lungs\",\"Heart\",\"Liver\"]', 'Heart', '2', 'MCQ-001', '[{\"id\":\"opt-mcq-001-01\",\"text\":\"Brain\"},{\"id\":\"opt-mcq-001-02\",\"text\":\"Lungs\"},{\"id\":\"opt-mcq-001-03\",\"text\":\"Heart\"},{\"id\":\"opt-mcq-001-04\",\"text\":\"Liver\"}]', '[\"opt-mcq-001-03\"]', '[]', '[]', '[]', '[]', NULL, '1.0', 'medium', '', '0', '1', '0', NULL, '', ''),
('50', '10', 'General', 'Which of the following are primary colors? (Select all correct answers)', 'multi_select', '[\"Red\",\"Green\",\"Blue\",\"Yellow\"]', 'red, blue, yellow', '2', 'MSQ-002', '[{\"id\":\"opt-msq-002-01\",\"text\":\"Red\"},{\"id\":\"opt-msq-002-02\",\"text\":\"Green\"},{\"id\":\"opt-msq-002-03\",\"text\":\"Blue\"},{\"id\":\"opt-msq-002-04\",\"text\":\"Yellow\"}]', '[\"opt-msq-002-01\",\"opt-msq-002-03\",\"opt-msq-002-04\"]', '[]', '[]', '[]', '[]', NULL, '1.0', 'medium', '', '0', '1', '0', NULL, '', ''),
('51', '10', 'General', 'The Earth revolves around the Sun. True / False', 'true_false', '[]', 'True', '1', 'TF-003', '[]', '[]', '[]', '[]', '[]', '[]', NULL, '1.0', 'medium', '', '0', '1', '0', '1', '', ''),
('52', '10', 'General', 'Photosynthesis occurs in the mitochondria of plant cells.', 'modified_true_false', '[]', 'False (Chloroplasts)', '2', 'MTF-004', '[]', '[]', '[]', '[]', '[]', '[]', NULL, '1.0', 'medium', '', '0', '1', '0', '0', '', 'Chloroplasts'),
('53', '10', 'General', 'What is the largest land mammal on Earth?', 'identification', '[]', 'Elephant', '1', 'ID-005', '[]', '[]', '[\"Elephant\"]', '[]', '[]', '[]', NULL, '1.0', 'medium', '', '0', '1', '0', NULL, '', ''),
('54', '10', 'General', 'Name the three states of matter.', 'enumeration', '[]', 'Solid, Liquid, Gas', '3', 'ENUM-006', '[]', '[]', '[\"Solid\",\"Liquid\",\"Gas\"]', '[]', '[]', '[]', NULL, '1.0', 'medium', '', '0', '1', '0', NULL, '', ''),
('55', '10', 'General', 'Match Column A terms with Column B definitions.', 'matching', '[]', '1-B, 2-C, 3-A', '3', 'MATCH-007', '[]', '[]', '[]', '[{\"col_a_id\":\"a-1\",\"col_a_text\":\"Predictive Analytics\",\"col_b_id\":\"b-B\",\"col_b_text\":\"Predicts future outcomes\"},{\"col_a_id\":\"a-2\",\"col_a_text\":\"Descriptive Analytics\",\"col_b_id\":\"b-C\",\"col_b_text\":\"Explains historical events\"},{\"col_a_id\":\"a-3\",\"col_a_text\":\"Prescriptive Analytics\",\"col_b_id\":\"b-A\",\"col_b_text\":\"Recommends optimal actions\"}]', '[]', '[]', NULL, '1.0', 'medium', '', '0', '1', '0', NULL, '', ''),
('56', '10', 'General', 'Explain why photosynthesis is essential for life on Earth. Rubric: Understanding (4 pts), Accuracy (3 pts), Clarity (3 pts)', 'essay', '[]', 'Teacher Grading / Rubric', '10', 'ESSAY-008', '[]', '[]', '[]', '[]', '[]', '[]', NULL, '1.0', 'medium', '', '0', '1', '0', NULL, '', ''),
('57', '11', 'General', 'Which organ pumps blood throughout the human body?', 'multiple_choice', '[\"Brain\",\"Lungs\",\"Heart\",\"Liver\"]', 'C. Heart', '2', 'MCQ-001', '[{\"id\":\"opt-mcq-001-01\",\"text\":\"Brain\"},{\"id\":\"opt-mcq-001-02\",\"text\":\"Lungs\"},{\"id\":\"opt-mcq-001-03\",\"text\":\"Heart\"},{\"id\":\"opt-mcq-001-04\",\"text\":\"Liver\"}]', '[\"opt-mcq-001-03\"]', '[]', '[]', '[]', '[]', NULL, '1.0', 'medium', '', '0', '1', '0', NULL, '', '');
/*!40000 ALTER TABLE `quiz_questions` ENABLE KEYS */;
UNLOCK TABLES;

-- --------------------------------------------------------
-- Table structure for `quiz_submissions`
-- --------------------------------------------------------

DROP TABLE IF EXISTS `quiz_submissions`;
CREATE TABLE `quiz_submissions` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `quiz_id` int(11) NOT NULL,
  `student_code` varchar(50) NOT NULL,
  `answers` text DEFAULT NULL COMMENT 'JSON',
  `score` decimal(5,2) DEFAULT NULL,
  `total_points` int(11) DEFAULT NULL,
  `tab_switches` int(11) DEFAULT 0,
  `fullscreen_exits` int(11) DEFAULT 0,
  `submitted_at` datetime DEFAULT NULL,
  `essay_feedback` text DEFAULT NULL,
  `rubric_scores` text DEFAULT NULL,
  `ai_suggested_scores` text DEFAULT NULL,
  `teacher_overrides` text DEFAULT NULL,
  `teacher_feedback` text DEFAULT NULL,
  `final_score` decimal(6,2) DEFAULT NULL,
  `module_version_used` varchar(20) DEFAULT NULL,
  `essay_scores` text DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `quiz_student` (`quiz_id`,`student_code`)
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Dumping data for table `quiz_submissions`
LOCK TABLES `quiz_submissions` WRITE;
/*!40000 ALTER TABLE `quiz_submissions` DISABLE KEYS */;
INSERT INTO `quiz_submissions` (`id`, `quiz_id`, `student_code`, `answers`, `score`, `total_points`, `tab_switches`, `fullscreen_exits`, `submitted_at`, `essay_feedback`, `rubric_scores`, `ai_suggested_scores`, `teacher_overrides`, `teacher_feedback`, `final_score`, `module_version_used`, `essay_scores`) VALUES
('1', '1', '2023119490', '{\"1\":\"Heart\",\"2\":\"H\\u2082O\",\"3\":\"true\",\"4\":\"true\",\"5\":\"true\",\"6\":\"true\",\"7\":\"elephant\",\"8\":\"sunflower\",\"10\":\"yellow, blue, red\"}', '7.00', '40', '1', '0', '2026-08-10 00:04:06', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL);
/*!40000 ALTER TABLE `quiz_submissions` ENABLE KEYS */;
UNLOCK TABLES;

-- --------------------------------------------------------
-- Table structure for `quizzes`
-- --------------------------------------------------------

DROP TABLE IF EXISTS `quizzes`;
CREATE TABLE `quizzes` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `class_id` int(11) NOT NULL,
  `teacher_code` varchar(50) NOT NULL,
  `title` varchar(200) NOT NULL,
  `instructions` text DEFAULT NULL,
  `time_limit` int(11) DEFAULT NULL COMMENT 'minutes, NULL = no limit',
  `due_date` datetime DEFAULT NULL,
  `is_active` tinyint(1) DEFAULT 1,
  `shuffle_questions` tinyint(1) DEFAULT 0,
  `shuffle_answers` tinyint(1) DEFAULT 0,
  `term` varchar(20) NOT NULL DEFAULT 'midterm' COMMENT 'midterm, final, or none',
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `start_date` datetime DEFAULT NULL,
  `shuffle_matching` tinyint(1) DEFAULT 0,
  `shuffle_tf` tinyint(1) DEFAULT 0,
  `randomize_student` tinyint(1) DEFAULT 0,
  `module_id` int(11) DEFAULT NULL,
  `module_version` varchar(20) DEFAULT '1.0',
  `grading_mode` varchar(50) DEFAULT 'exact',
  `multi_select_scoring_mode` varchar(50) DEFAULT 'partial_credit',
  PRIMARY KEY (`id`),
  KEY `class_id` (`class_id`)
) ENGINE=InnoDB AUTO_INCREMENT=12 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Dumping data for table `quizzes`
LOCK TABLES `quizzes` WRITE;
/*!40000 ALTER TABLE `quizzes` DISABLE KEYS */;
INSERT INTO `quizzes` (`id`, `class_id`, `teacher_code`, `title`, `instructions`, `time_limit`, `due_date`, `is_active`, `shuffle_questions`, `shuffle_answers`, `term`, `created_at`, `start_date`, `shuffle_matching`, `shuffle_tf`, `randomize_student`, `module_id`, `module_version`, `grading_mode`, `multi_select_scoring_mode`) VALUES
('1', '2', 'teacher', 'quiz1', '', '60', NULL, '1', '1', '1', 'midterm', '2026-08-09 23:55:52', NULL, '0', '0', '0', NULL, '1.0', 'exact', 'partial_credit'),
('3', '0', 'teacher', 'quiz1', '', '60', NULL, '1', '1', '1', 'midterm', '2026-09-10 08:54:19', NULL, '1', '1', '1', NULL, '1.0', 'exact', 'partial_credit'),
('4', '0', 'teacher', 'quiz1', '', '60', NULL, '1', '1', '1', 'midterm', '2026-09-10 08:54:38', NULL, '1', '1', '1', NULL, '1.0', 'exact', 'partial_credit'),
('5', '0', 'teacher', 'quiz1', '', '60', NULL, '1', '1', '1', 'midterm', '2026-09-10 08:54:44', NULL, '1', '1', '1', NULL, '1.0', 'exact', 'partial_credit'),
('10', '0', 'teacher', 'quiz1', '', '60', NULL, '1', '1', '1', 'midterm', '2026-09-10 08:58:20', NULL, '1', '1', '1', NULL, '1.0', 'exact', 'partial_credit'),
('11', '0', 'teacher', 'quiz2', '', '45', NULL, '1', '1', '1', 'midterm', '2026-09-10 08:59:33', NULL, '1', '1', '1', NULL, '1.0', 'exact', 'partial_credit');
/*!40000 ALTER TABLE `quizzes` ENABLE KEYS */;
UNLOCK TABLES;

-- --------------------------------------------------------
-- Table structure for `student_study_plan_history`
-- --------------------------------------------------------

DROP TABLE IF EXISTS `student_study_plan_history`;
CREATE TABLE `student_study_plan_history` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `student_code` varchar(50) NOT NULL,
  `overall_risk` varchar(50) NOT NULL DEFAULT 'on_track',
  `risk_score` int(11) NOT NULL DEFAULT 0,
  `recommendations_json` text DEFAULT NULL,
  `topic_plans_json` longtext DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_student_plan` (`student_code`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------
-- Table structure for `student_weak_topics`
-- --------------------------------------------------------

DROP TABLE IF EXISTS `student_weak_topics`;
CREATE TABLE `student_weak_topics` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `class_id` int(11) NOT NULL,
  `student_code` varchar(50) NOT NULL,
  `topic` varchar(255) NOT NULL,
  `weakness_score` decimal(5,2) DEFAULT 0.00,
  `confidence` decimal(5,2) DEFAULT 0.00,
  `detected_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_student_weak_topic` (`class_id`,`student_code`,`topic`),
  KEY `idx_class_id` (`class_id`),
  KEY `idx_student_code` (`student_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------
-- Table structure for `summative_questions`
-- --------------------------------------------------------

DROP TABLE IF EXISTS `summative_questions`;
CREATE TABLE `summative_questions` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `test_id` int(11) NOT NULL,
  `topic` varchar(255) DEFAULT NULL,
  `question_type` varchar(50) NOT NULL COMMENT 'multiple_choice, true_false, identification, enumeration, essay',
  `question_text` text NOT NULL,
  `options` text DEFAULT NULL COMMENT 'JSON array',
  `correct_answer` text DEFAULT NULL COMMENT 'Correct answer or JSON array for enumeration',
  `points` int(11) DEFAULT 1,
  `created_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `test_id` (`test_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------
-- Table structure for `summative_submissions`
-- --------------------------------------------------------

DROP TABLE IF EXISTS `summative_submissions`;
CREATE TABLE `summative_submissions` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `test_id` int(11) NOT NULL,
  `student_code` varchar(50) NOT NULL,
  `answers` text DEFAULT NULL COMMENT 'JSON object with question_id => answer',
  `score` decimal(5,2) DEFAULT NULL,
  `total_points` int(11) DEFAULT NULL,
  `time_started` datetime DEFAULT NULL,
  `submitted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `test_id` (`test_id`),
  KEY `student_code` (`student_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------
-- Table structure for `summative_tests`
-- --------------------------------------------------------

DROP TABLE IF EXISTS `summative_tests`;
CREATE TABLE `summative_tests` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `class_id` int(11) NOT NULL,
  `title` varchar(255) NOT NULL,
  `shuffle_questions` tinyint(1) DEFAULT 0,
  `time_limit` int(11) DEFAULT NULL COMMENT 'minutes',
  `start_date` datetime DEFAULT NULL,
  `end_date` datetime DEFAULT NULL,
  `is_active` tinyint(1) DEFAULT 1,
  `created_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `class_id` (`class_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------
-- Table structure for `system_meta`
-- --------------------------------------------------------

DROP TABLE IF EXISTS `system_meta`;
CREATE TABLE `system_meta` (
  `meta_key` varchar(50) NOT NULL,
  `meta_value` varchar(255) DEFAULT NULL,
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`meta_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Dumping data for table `system_meta`
LOCK TABLES `system_meta` WRITE;
/*!40000 ALTER TABLE `system_meta` DISABLE KEYS */;
INSERT INTO `system_meta` (`meta_key`, `meta_value`, `updated_at`) VALUES
('schema_version', '18', '2026-09-10 09:49:14');
/*!40000 ALTER TABLE `system_meta` ENABLE KEYS */;
UNLOCK TABLES;

-- --------------------------------------------------------
-- Table structure for `teacher_violations`
-- --------------------------------------------------------

DROP TABLE IF EXISTS `teacher_violations`;
CREATE TABLE `teacher_violations` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `teacher_code` varchar(50) NOT NULL,
  `class_id` int(11) NOT NULL,
  `violation_type` varchar(50) NOT NULL,
  `description` text NOT NULL,
  `related_topic` varchar(200) DEFAULT NULL,
  `related_quiz_id` int(11) DEFAULT NULL,
  `resolved_at` datetime DEFAULT NULL,
  `resolved_by` varchar(50) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `teacher_code` (`teacher_code`),
  KEY `class_id` (`class_id`),
  KEY `violation_type` (`violation_type`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Dumping data for table `teacher_violations`
LOCK TABLES `teacher_violations` WRITE;
/*!40000 ALTER TABLE `teacher_violations` DISABLE KEYS */;
INSERT INTO `teacher_violations` (`id`, `teacher_code`, `class_id`, `violation_type`, `description`, `related_topic`, `related_quiz_id`, `resolved_at`, `resolved_by`, `created_at`) VALUES
('1', 'teacher', '2', 'missing_material', 'Quiz \'quiz1\' contains topic \'General\' but no module with this topic exists in the class.', 'General', '1', NULL, NULL, '2026-08-09 23:55:52');
/*!40000 ALTER TABLE `teacher_violations` ENABLE KEYS */;
UNLOCK TABLES;

-- --------------------------------------------------------
-- Table structure for `topic_performance`
-- --------------------------------------------------------

DROP TABLE IF EXISTS `topic_performance`;
CREATE TABLE `topic_performance` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `class_id` int(11) NOT NULL,
  `student_code` varchar(50) NOT NULL,
  `topic` varchar(255) NOT NULL,
  `total_points_earned` decimal(7,2) DEFAULT 0.00,
  `total_points_available` decimal(7,2) DEFAULT 0.00,
  `attempts` int(11) DEFAULT 0,
  `last_attempt` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `total_questions` int(11) NOT NULL DEFAULT 0,
  `correct_answers` int(11) NOT NULL DEFAULT 0,
  `score_pct` decimal(5,2) NOT NULL DEFAULT 0.00,
  `last_updated` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `unique_student_topic` (`class_id`,`student_code`,`topic`),
  KEY `idx_class_id` (`class_id`),
  KEY `idx_student_code` (`student_code`),
  KEY `idx_topic` (`topic`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Dumping data for table `topic_performance`
LOCK TABLES `topic_performance` WRITE;
/*!40000 ALTER TABLE `topic_performance` DISABLE KEYS */;
INSERT INTO `topic_performance` (`id`, `class_id`, `student_code`, `topic`, `total_points_earned`, `total_points_available`, `attempts`, `last_attempt`, `created_at`, `updated_at`, `total_questions`, `correct_answers`, `score_pct`, `last_updated`) VALUES
('1', '2', '2023119490', 'General', '7.00', '40.00', '1', '2026-08-10 00:04:06', '2026-08-10 00:04:06', '2026-08-17 21:32:50', '0', '0', '0.00', '2026-09-10 09:39:41');
/*!40000 ALTER TABLE `topic_performance` ENABLE KEYS */;
UNLOCK TABLES;

-- --------------------------------------------------------
-- Table structure for `users`
-- --------------------------------------------------------

DROP TABLE IF EXISTS `users`;
CREATE TABLE `users` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_code` varchar(50) NOT NULL,
  `password_hash` varchar(255) DEFAULT NULL,
  `first_name` varchar(50) DEFAULT NULL,
  `middle_name` varchar(50) DEFAULT NULL,
  `last_name` varchar(50) DEFAULT NULL,
  `email_address` varchar(100) DEFAULT NULL,
  `cp_number` varchar(20) DEFAULT NULL,
  `address` text DEFAULT NULL,
  `gender` varchar(10) DEFAULT NULL,
  `year_level` int(2) DEFAULT NULL,
  `section` varchar(10) DEFAULT NULL,
  `program_code` varchar(20) DEFAULT NULL,
  `program_description` varchar(200) DEFAULT NULL,
  `department` varchar(20) DEFAULT NULL,
  `rfid` varchar(50) DEFAULT NULL,
  `user_group` varchar(20) DEFAULT NULL,
  `is_active` tinyint(1) DEFAULT 1,
  `last_login` datetime DEFAULT NULL,
  `graduated_at` datetime DEFAULT NULL,
  `user_status` varchar(20) DEFAULT NULL,
  `session_token` varchar(64) DEFAULT NULL,
  `api_cached_at` datetime DEFAULT NULL,
  `admin_override` tinyint(1) DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `user_code` (`user_code`),
  KEY `idx_department` (`department`),
  KEY `idx_user_group` (`user_group`),
  KEY `idx_program_code` (`program_code`)
) ENGINE=InnoDB AUTO_INCREMENT=735 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Dumping data for table `users`
LOCK TABLES `users` WRITE;
/*!40000 ALTER TABLE `users` DISABLE KEYS */;
INSERT INTO `users` (`id`, `user_code`, `password_hash`, `first_name`, `middle_name`, `last_name`, `email_address`, `cp_number`, `address`, `gender`, `year_level`, `section`, `program_code`, `program_description`, `department`, `rfid`, `user_group`, `is_active`, `last_login`, `graduated_at`, `user_status`, `session_token`, `api_cached_at`, `admin_override`) VALUES
('1', 'TEMP-TEACHER-001', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'TEMP', NULL, 'TEACHER', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'TEACHER', '1', NULL, NULL, NULL, NULL, NULL, '0'),
('2', 'TEACHER001', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'John', NULL, 'Doe', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'TEACHER', '1', NULL, NULL, NULL, NULL, NULL, '0'),
('3', 'STUDENT001', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'Jane', NULL, 'Smith', 'jane.smith@student.edu', NULL, NULL, NULL, '1', 'A', 'BSIT', 'Bachelor of Science in Information Technology', NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, NULL, '0'),
('4', 'SUPERADMIN', '$2y$10$qeEdbUUM5cvPUdeXji7F3.W6GUK5ReWZYkvAeyWcolAiH5eix8gQa', 'Super', NULL, 'Admin', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'SUPERADMIN', '1', '2026-09-10 09:13:26', NULL, NULL, '91b6de026817b428d285c745c536cd1b508d74a6620d58a5e04cff4ef6504aa0', '2026-09-10 09:13:02', '0'),
('5', '2023119494', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'JOHN PAUL', 'ESTO', 'ABLAZA', 'JAYPEEABLAZA29@GMAIL.COM', '09318252916', NULL, NULL, '3', 'A', 'IS', 'Bachelor of Science in Information Systems', NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, NULL, '0'),
('6', '2023119518', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'CRIS RAINIER', 'VILLARES', 'ALAMEDA', 'CRISALALAMEDA09@GMAIL.COM', '09562109987', NULL, NULL, '3', 'A', 'IS', 'Bachelor of Science in Information Systems', NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, NULL, '0'),
('7', '2023119519', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'ANDREW', 'VILLANUEVA', 'ALOJADO', 'DELUX385@GMAIL.COM', '09669852851', NULL, NULL, '3', 'A', 'IS', 'Bachelor of Science in Information Systems', NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, NULL, '0'),
('8', '2023119587', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'CHRISTIAN JUDE', 'GEOCADIN', 'AUNZO', NULL, '09773670953', NULL, NULL, '3', 'A', 'IS', 'Bachelor of Science in Information Systems', NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, NULL, '0'),
('9', '2023119492', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'RON ALLEN', 'BENITEZ', 'BACUNA', 'RONALLENBENITEZ@GMAIL.COM', '09163064793', NULL, NULL, '3', 'A', 'IS', 'Bachelor of Science in Information Systems', NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, NULL, '0'),
('10', '2023119520', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'HERNANI III', 'JALANDONI', 'BANEZ', NULL, '09952615253', NULL, NULL, '3', 'A', 'IS', 'Bachelor of Science in Information Systems', NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, NULL, '0'),
('11', '2023119521', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'JAYKIRT', 'MEDIANA', 'BETITA', 'KIRT344@GMAIL.COM', '09213533852', NULL, NULL, '3', 'A', 'IS', 'Bachelor of Science in Information Systems', NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, NULL, '0'),
('12', '2023119735', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'ELAIZA ANNE', 'AUNZO', 'CEZAR', 'CYPHERHYPER903@GMAIL.COM', '09163931008', NULL, NULL, '3', 'A', 'IS', 'Bachelor of Science in Information Systems', NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, NULL, '0'),
('13', '2023119490', '$2y$10$oNwXWym71oukBt7E.U/rn.2xMQe02j9sUpte7cKIztWpoNnhcfCDi', 'JOHN CARL', 'MAGLIQUIANG', 'DARA-UG', '', '09633876065', 'HDA ALEGRIA, BRGY. LAG-ASAN, BAGO CITY', 'MALE', '4', 'A', 'IS', 'BACHELOR OF SCIENCE IN INFORMATION SYSTEMS', NULL, '2771724414', 'STUDENT', '1', '2026-09-10 02:51:08', NULL, NULL, NULL, '2026-08-16 22:59:28', '0'),
('14', '2023119495', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'MICO JOHN', 'DE LA TORRE', 'DELIMA', 'DELIMAMICOJOHN@GMAIL.COM', '09707425713', NULL, NULL, '3', 'A', 'IS', 'Bachelor of Science in Information Systems', NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, NULL, '0'),
('15', '2023119674', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'JOHN CARLO', 'MORALES', 'FAMULAGA', NULL, '09165080630', NULL, NULL, '3', 'A', 'IS', 'Bachelor of Science in Information Systems', NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, NULL, '0'),
('16', '2023119491', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'REX ANTHONY', 'SEGOVIA', 'GASTADOR', 'REXANTHONYGASTADOR@GMAIL.COM', '09309758934', NULL, NULL, '3', 'A', 'IS', 'Bachelor of Science in Information Systems', NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, NULL, '0'),
('17', '2023119496', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'JOY', 'ESCONDE', 'GONZAGA', 'JOYESCONDEGONZAGA@GMAIL.COM', '09319121526', NULL, NULL, '3', 'A', 'IS', 'Bachelor of Science in Information Systems', NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, NULL, '0'),
('18', '2023119601', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'RONALD', 'TAGAPULOT', 'GONZALES', 'MLROLANDGONZALES@GMAIL.COM', '09673206667', NULL, NULL, '3', 'A', 'IS', 'Bachelor of Science in Information Systems', NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, NULL, '0'),
('19', '2023119497', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'CRISTEL MAYEN', 'CANDELARIO', 'GUMATA', 'CRISTELMAYENGUMATA14@GMAIL.COM', '09663965659', NULL, NULL, '3', 'A', 'IS', 'Bachelor of Science in Information Systems', NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, NULL, '0'),
('20', '2023119499', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'HEINZ DWIN', 'MACAHILIG', 'HERBOLARIO', 'HEINZHERBOLARIO101@GMAIL.COM', '09918721022', NULL, NULL, '3', 'A', 'IS', 'Bachelor of Science in Information Systems', NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, NULL, '0'),
('21', '2023119504', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'ELMAR', 'TRAJECO', 'INION', 'INIONELMAR58@GMAIL.COM', '09858780149', NULL, NULL, '3', 'A', 'IS', 'Bachelor of Science in Information Systems', NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, NULL, '0'),
('22', '2023119506', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'JULYN', 'LEPANGUE', 'JAROBEL', 'JAROBELJULYN@GMAIL.COM', '09814070897', NULL, NULL, '3', 'A', 'IS', 'Bachelor of Science in Information Systems', NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, NULL, '0'),
('23', '2023119522', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'MA. PAULA', 'CARITATIVO', 'LAURENO', 'MAPAULALAURENO@GMAIL.COM', '09614354701', NULL, NULL, '3', 'A', 'IS', 'Bachelor of Science in Information Systems', NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, NULL, '0'),
('24', '2023119510', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'MARK SID', 'JACILDO', 'LUCERO', 'CARLUCERO911@GMAIL.COM', '09995557360', NULL, NULL, '3', 'A', 'IS', 'Bachelor of Science in Information Systems', NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, NULL, '0'),
('25', '2023119508', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'KATE MARSHIA', 'JAVIERO', 'MELOS', 'KATEMARSHIAMELOS@GMAIL.COM', '09384987568', NULL, NULL, '3', 'A', 'IS', 'Bachelor of Science in Information Systems', NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, NULL, '0'),
('26', '2023119529', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'SOFIA NICOLE', 'SITCHON', 'NATAN', 'NATANSOFIANICOLE85@GMAIL.COM', '09270658547', NULL, NULL, '3', 'A', 'IS', 'Bachelor of Science in Information Systems', NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, NULL, '0'),
('27', '2023119523', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'ALYAH GRACE', 'LIBA', 'ODTOHAN', 'ALYAHGRACEODTOHAN@GMAIL.COM', '09991929038', NULL, NULL, '3', 'A', 'IS', 'Bachelor of Science in Information Systems', NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, NULL, '0'),
('28', '2023119513', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'VINCENT', 'CAJULAO', 'SAEN', 'SAENVINCENT@GMAIL.COM', '09656831075', NULL, NULL, '3', 'A', 'IS', 'Bachelor of Science in Information Systems', NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, NULL, '0'),
('29', '2023119831', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'JOEVAL', 'AMALLO', 'SALIBIO', 'JOEVAL.SALIBIO@GMAIL.COM', '09773108436', NULL, NULL, '3', 'A', 'IS', 'Bachelor of Science in Information Systems', NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, NULL, '0'),
('30', '2019113371', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'EARL ADRIAN', 'MAULAS', 'SARCIA', 'SIREHATE123@GMAIL.COM', '09195774591', NULL, NULL, '3', 'A', 'IS', 'Bachelor of Science in Information Systems', NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, NULL, '0'),
('31', '2023119489', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'JANICA JADE', 'MARATA', 'SUMAGAYSAY', 'SUMAGAYSAYJANICA@GMAIL.COM', '09637572709', NULL, NULL, '3', 'A', 'IS', 'Bachelor of Science in Information Systems', NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, NULL, '0'),
('32', '2023119829', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'CHRISTIAN', 'BABOR', 'VELOSO', 'CHRISTIANVELOSO1471@GMAIL.COM', '09319092424', NULL, NULL, '3', 'A', 'IS', 'Bachelor of Science in Information Systems', NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, NULL, '0'),
('33', '2023119527', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'ANGEL', 'BRILLO', 'ZAMORA', 'ANGELBRILL04@GMAIL.COM', '09261232481', NULL, NULL, '3', 'A', 'IS', 'Bachelor of Science in Information Systems', NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, NULL, '0'),
('34', 'teacher', '$2y$10$VcGfdFH.gJ2ZuBiAhToxPOahtHc/udIhgVxeWr7YEZCdc74/47F9C', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'TEACHER', '1', '2026-09-10 09:13:25', NULL, NULL, 'db5e3644a1838de2cb23817d0b7053cc71d11b529f1ed660490299c61056ca39', '2026-08-09 17:19:48', '0'),
('35', '2014106155', '$2y$10$mACaGkVzJYiCXoGXwKvRiOKO.pwqF1m3lEZWHOh9SKo.tjbXKjMGS', 'JENNE ROSE', 'ABARING', 'LACARTA', NULL, NULL, NULL, NULL, '4', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:36', '0'),
('36', '2023119500', '$2y$10$STX6FCXxj4dK/S/b5zL9vuLZ9erA8e26N33mjFFOo/bLkAhwIz2Oi', 'KIA GEE', 'JAVARRO', 'MARTIR', NULL, NULL, NULL, NULL, '4', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:36', '0'),
('37', '2023119502', '$2y$10$aPZg/QEL2ar1z8mio12RuOiZSx1WEiyCdjdfcykUQNOvRhVitYc5K', 'JUSTIN', 'POTESTAS', 'REMEGIO', NULL, NULL, NULL, NULL, '4', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:36', '0'),
('38', '2023119505', '$2y$10$ZMvyq3iEjQrYa3EaWd8XSue1RLok./RNBpno6SWwr6athiWnSTIUu', 'RACHEL', 'SUMAMPONG', 'LAROMBE', NULL, NULL, NULL, NULL, '4', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:36', '0'),
('39', '2023119509', '$2y$10$eMExz6L5s92ZSAo8zr2T9O2XuYTVgGJifsBd3vY6DVo26EyK8l7Mi', 'MARVIN', 'HERNAL', 'LAURENTE', NULL, NULL, NULL, NULL, '4', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:36', '0'),
('40', '2023119515', '$2y$10$QCw4HyVZcaa7HTInezbi6.XQXtfxRM9.7ZWXDbNJc46ZfFZySiiHO', 'JESSA MAE', 'TOLOSA', 'SUNICO', NULL, NULL, NULL, NULL, '4', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:36', '0'),
('41', '2023119913', '$2y$10$NeFF/l1vFTCRdjpVhtfZHuKDsQt.raMEzaG8vtwvZ/i8ixGyUpBTa', 'CHRISTIAN', 'APOSTOL', 'AGUIRRE', NULL, NULL, NULL, NULL, '4', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:36', '0'),
('42', '2023119918', '$2y$10$AwW3c734pckne6oyJZBdrux.Q2onIeR/iLtCS/YCs9obN2msKcsz2', 'CESAR RYAN', 'AMBO', 'DE-ALA', NULL, NULL, NULL, NULL, '4', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:36', '0'),
('43', '2023119921', '$2y$10$hyh0rpXi0cPK17HoAldyPeKs2wpvompvECg8iiGOVoRA/Fcff0sCC', 'REJGER RONALD', 'GONZALES', 'AGUAYON', NULL, NULL, NULL, NULL, '4', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:36', '0'),
('44', '2023119924', '$2y$10$PoK8UQylXjJ3Xp1u8kH/8e4FIcsYgr/5NTrICk9WcY.L6k3aQD.3a', 'JIMMYMA GRACE', 'SOLIZAR', 'BARIA', NULL, NULL, NULL, NULL, '4', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:36', '0'),
('45', '2023119929', '$2y$10$8mR5LxFusesJ.eTXwkII8OsV66h9.jYm3XaXzS5v.MTLzKExMWwyC', 'JG MARIE', 'LOZADA', 'SADAYA', NULL, NULL, NULL, NULL, '4', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:37', '0'),
('46', '2023119934', '$2y$10$QWsfwHJB1ziV3lEh8h18oujZHCUS.7rp7uJPjTZD4UIPK.JSK3zZy', 'ROMEO ARMAND', 'SOLOMON', 'ALBAY', NULL, NULL, NULL, NULL, '4', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:37', '0'),
('47', '2023119950', '$2y$10$toPI7HdCX5xerRDemU.UCOmMQYjyZ6qcKKPv5.wUMyiboSpOhiGw6', 'BEN MARK', 'CORDOVITO', 'REGALA', NULL, NULL, NULL, NULL, '4', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:37', '0'),
('48', '2023119958', '$2y$10$RuG/GPr7FP5efm5.yfWWT.IsjJsaO9yN/H.8tcj/q62JcbfE6jUYm', 'TONIE', 'ACOSTA', 'LEONARDO', NULL, NULL, NULL, NULL, '4', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:37', '0'),
('49', '2023120253', '$2y$10$LnwnBlD7Rwp9PojucHZiMeg01Zz/XAc0QyNaf53.CRKOQkBvwkUKG', 'ASHLEY', 'TALABAN', 'CATUBIG', NULL, NULL, NULL, NULL, '4', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:37', '0'),
('50', '2023120310', '$2y$10$R9PR5c6GKmh56k.WP3mpfuDCSA9uZFv215tzm3fRPgfCm5MtcLIvK', 'SAMANTHA', 'GESTANO', 'MONTALLANA', NULL, NULL, NULL, NULL, '4', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:37', '0');
INSERT INTO `users` (`id`, `user_code`, `password_hash`, `first_name`, `middle_name`, `last_name`, `email_address`, `cp_number`, `address`, `gender`, `year_level`, `section`, `program_code`, `program_description`, `department`, `rfid`, `user_group`, `is_active`, `last_login`, `graduated_at`, `user_status`, `session_token`, `api_cached_at`, `admin_override`) VALUES
('51', '2023120314', '$2y$10$HNSjPNtisCtmgtygIy7C5.i1W0.eqaqj7nRO86z6WCXUkLDacnIai', 'NIVYLEE MAY', '', 'SUMUGAT', NULL, NULL, NULL, NULL, '4', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:37', '0'),
('52', '2023120326', '$2y$10$7GbKHxv5wcxgS6reSm8atehlKbqia2hmsa9G4aZkOiYTlSdLoPhzq', 'JANINE MARIE', 'AGUIRRE', 'BALBOA', NULL, NULL, NULL, NULL, '4', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:37', '0'),
('53', '2023120375', '$2y$10$xPp2TR0qye.JeLK6u6xV3O2Oxp4WTYo/s6NpJECfxjM.uwUEuyUZq', 'KRYZL', 'PRESENTE', 'OMAÑA', NULL, NULL, NULL, NULL, '4', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:37', '0'),
('54', '2023120413', '$2y$10$4qiUCGr1GTAxLlpx3n4hiubPfD3naic2s4U5XxNFeYpCDqweoRWbW', 'MARIEL ANNE', 'ALVAREZ', 'FLORES', NULL, NULL, NULL, NULL, '4', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:37', '0'),
('55', '2023120554', '$2y$10$lgYdQYVpFjIvmHLuzdjMZenUgV1Gh.W1RA8L0YU9mZwEPMCQYy72G', 'JOHN CARLO', 'SAYCO', 'PALMES', NULL, NULL, NULL, NULL, '4', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:37', '0'),
('56', '2023120668', '$2y$10$WsX3ilCBKGSddlZXmTxc2.UrVaFe3ieHwJussoMrFBv3Lc6RZ50su', 'JEAN MILCHIE', 'MATINGUHA', 'FLORES', NULL, NULL, NULL, NULL, '4', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:38', '0'),
('57', '2023120675', '$2y$10$Jw1F478Uma9sRU.dRXocvOcZv7SKGV2neV51ZFNj7.RGZ/2FNcjgW', 'SHEENLY JOY', 'APAWAN', 'CASTILLO', NULL, NULL, NULL, NULL, '4', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:38', '0'),
('58', '2024100311', '$2y$10$qPDF4Jg2BKMVCwrvV/l9WuDUO2TfxyjnRNwPMn4gBOyFU.pBX.7lu', 'JOYCE', 'LEGADO', 'DALES', NULL, NULL, NULL, NULL, '3', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:38', '0'),
('59', '2024100673', '$2y$10$ykz6tuql.m0kbChX1Riaq.VDss/nDLfQhtmYMSIgH86b6R1tbiUQu', 'FEDHEL AHMED', 'MALINAO', 'CAMIGUEL', NULL, NULL, NULL, NULL, '3', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:38', '0'),
('60', '2024100709', '$2y$10$3j7Tle4Sat97vBFQJU0/A.ofrOfm4PtTXHr7QwrS6y71iESaBX87q', 'ALTHEA', 'BAUTISTA', 'MUGAT', NULL, NULL, NULL, NULL, '3', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:38', '0'),
('61', '2024100800', '$2y$10$8nRm/BzXNytiu.47o33pYOCvyBCe1CNtYFSMpgKT68XHckgrPxNwu', 'CHELCEI MARIE', 'HIPOLITO', 'CENA', NULL, NULL, NULL, NULL, '3', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:38', '0'),
('62', '2024101406', '$2y$10$WzfcUQ3TBO5eA4Lb1MJ7ZeW3SvMmIFxfmqcgS84wMO5i0R1r0KiKO', 'KEN BRYAN', 'LANGGA', 'NIEPES', NULL, NULL, NULL, NULL, '3', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:38', '0'),
('63', '2024101422', '$2y$10$LSmOidvHUHQFCLbQHCbwHObnnqB0HEmGqqjyDALWmNkZKmgzS3mnq', 'FRANCINE SOPHIA', '', 'GARNICA', NULL, NULL, NULL, NULL, '3', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:38', '0'),
('64', '2024101436', '$2y$10$fwb6r5V29F07xXsij2D6zOJTvcHHMJyU/6vtmzIrQW8/DOc63Fd7C', 'JASON', 'BUGTONG', 'GALPO', NULL, NULL, NULL, NULL, '3', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:38', '0'),
('65', '2024102227', '$2y$10$MCn8P7kZcVMRIe4/g1DXRuZ1gsoLn69B7SIiTljmyAIfDwsoIl9Gy', 'JAMES', 'MAGBANUA', 'ESTREBOR', NULL, NULL, NULL, NULL, '3', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:39', '0'),
('66', '2024102340', '$2y$10$/aNok8M9/DESaXV4YW2TM.Y9W4nBeAYV62J264Lw3FCo5htBjdumC', 'EUBERT', 'CAOILE', 'SUAREZ', NULL, NULL, NULL, NULL, '3', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:39', '0'),
('67', '2024102596', '$2y$10$h/VIqRC6uylJf22ntuuO5O.7y2Ibh/c3AofspEVAhycdkQjCzWYuy', 'CHELSY GRACE', 'GESULGON', 'BLAM', NULL, NULL, NULL, NULL, '3', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:39', '0'),
('68', '2024102894', '$2y$10$W1.2HbXOKALk05Jlr7TAZe40ydPz5Fgu0xRnAn7miow0B6JFJ8BHq', 'JOHN PAUL', 'CAÑETE', 'LABRADOR', NULL, NULL, NULL, NULL, '3', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:39', '0'),
('69', '2024103115', '$2y$10$X7VEtI7fvKYAD5zv9hOGheWdbVgJTXea2VocserksRyF0ZJY31H6S', 'REGIE', 'ORCAJADA', 'MONSALE', NULL, NULL, NULL, NULL, '3', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:39', '0'),
('70', '2024103243', '$2y$10$1mwfG/cLCjSlu..A09gBluF9afH9Z0XBKaT7TjtixfGXqa9CBukt.', 'ANGELA', 'SANCIO', 'ZAPANTA', NULL, NULL, NULL, NULL, '3', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:39', '0'),
('71', '2024104028', '$2y$10$Yy9yoJC1sJ1zUjb.Ox39/Ol395BO3iIYmdok7zgmOErZy8Lp/UoMa', 'NOVA', 'MAHUSAY', 'CARIENENA', NULL, NULL, NULL, NULL, '3', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:39', '0'),
('72', '2024104118', '$2y$10$bwmelrxBKIcRWY6uceCdxOjlNXw9JNCZoYu/TzwOYbyi94BdSH5Ru', 'MARK CLEMENS', 'SERVANDO', 'OSORIO', NULL, NULL, NULL, NULL, '3', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:39', '0'),
('73', '2024104260', '$2y$10$XW246atYX/XDjKQlT1wSO.4xrWrUXnCLy0bh68ccHSMYJOIbfhi2y', 'CHRISTER', 'LABRADOR', 'MAGBANUA', NULL, NULL, NULL, NULL, '3', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:39', '0'),
('74', '2024104303', '$2y$10$dO5twgeWavxSHLGT9Mh88eFrYZuEKhaNNpjIXSlZ3p4yF86dgn5eO', 'RAMLEXIN', 'BORROMEO', 'VINCO', NULL, NULL, NULL, NULL, '3', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:39', '0'),
('75', '2024104436', '$2y$10$mVnorkBYO5qSGXClhy/RI.NwLwCzqZlqQhIl8ip0rT8bvvQKEkug2', 'KIMBERLY', '', 'TABUADA', NULL, NULL, NULL, NULL, '3', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:39', '0'),
('76', '2024104488', '$2y$10$nclx1G0zaM/SRcQqXLRdMejlCpEJu9EmmmdGzrc5FZxh/IxW8zw72', 'RALPH ANDREW', 'AMELIN', 'ALFONSO', NULL, NULL, NULL, NULL, '3', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:40', '0'),
('77', '2024104492', '$2y$10$moyiv4WTrLMrWbZl5r5vaeLgh4M1JW8iM1/20Ib36YkwpQiVT5fKG', 'JASON', 'MELOTINDO', 'ABELLANA', NULL, NULL, NULL, NULL, '3', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:40', '0'),
('78', '2024104648', '$2y$10$IounhuOYtlWzKyPq5YEnuOs0Zhx4PWDAPkw9.VaCaA/oMElozqShS', 'BLESSIE GRACE', 'OBERO', 'ARCILLAS', NULL, NULL, NULL, NULL, '3', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:40', '0'),
('79', '2024104731', '$2y$10$Mg1F4.Xe/WFm6zbYik3ptOfTKFL0S59A1VoivOkP/hffpMfDJCSKa', 'JASMALEC', 'GUZON', 'SADIASA', NULL, NULL, NULL, NULL, '3', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:40', '0'),
('80', '2024104862', '$2y$10$YoZ23sfVNn0zo9HViOtwpu4NT.RNYyfRgq8s2exS2ByZIZJRojDsS', 'ELLA', 'ESTOPACIA', 'CAMPANIL', NULL, NULL, NULL, NULL, '3', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:40', '0'),
('81', '2024105131', '$2y$10$3hRbcYjMI5Mn0Yev1EpkaO2Es0mHeTKxx1lMkZZWEswwZCwwcZMtm', 'CHERYL', 'FLORES', 'SOQUE', NULL, NULL, NULL, NULL, '3', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:40', '0'),
('82', '2024105262', '$2y$10$ykws8p/0tVHErzm948vJ5OfE.oEE/uwGy4G8cb6Cujy4yKxVtqpUu', 'LOREANE', 'SALGADO', 'CORDOVA', NULL, NULL, NULL, NULL, '3', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:40', '0'),
('83', '2024105442', '$2y$10$/rZ5Q1.8UJG1qWaTiIOYhuvpaWcAJMA9D700uRiVw7CuukneRrMaK', 'ERICKA', 'ALERA', 'LUIS', NULL, NULL, NULL, NULL, '3', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:40', '0'),
('84', '2024105809', '$2y$10$qMQQCcG5IdaTinDbkR0TFuk6/Xpdl5dlhbTTpw0gQx9Mu6a2rCXgC', 'JAMES EARL', 'SALVADOR', 'BERMEJO', NULL, NULL, NULL, NULL, '3', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:40', '0'),
('85', '2024106045', '$2y$10$XU9MjhY.lwg.enNbbCJ0suLxAWST976JBaxsT7J1hAqAhVM67QNPq', 'CARL MICHAEL', 'ABARING', 'SIASON', NULL, NULL, NULL, NULL, '3', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:40', '0'),
('86', '2024106098', '$2y$10$qyCkwVzF7vZ35Avn5A5aDuk0qsOlmvEN5slj3tml/yILhA2NfuLrm', 'SHELLO', 'SURECHO', 'MAGBANUA', NULL, NULL, NULL, NULL, '3', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:40', '0'),
('87', '2024106110', '$2y$10$I8lgeP7UP0YSvg4D9w4mWug/g.zyZcTuovcNu7tqbRjcS02VmGJge', 'KARL JHOPZY', 'PIDO', 'AGUILAR', NULL, NULL, NULL, NULL, '3', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:40', '0'),
('88', '2024106343', '$2y$10$f2D5D1t4O7xGqEeCAy.Gou0bzxNfUwjI49msTls5cIAQ5ZiPQ6zYW', 'JANINE', 'TICAR', 'DECILOS', NULL, NULL, NULL, NULL, '3', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:41', '0'),
('89', '2024106656', '$2y$10$gI3KSDnoEuumdSiYmwkAB.4vM/OtWdfPTT4rSyvC3mfg4zYt0pLxe', 'IVAN PATRICK', 'HOJILLA', 'DESENDARIO', NULL, NULL, NULL, NULL, '3', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:41', '0'),
('90', '2024106899', '$2y$10$FW8.KHw22k6E/Dwsto0KwOKU6AX7OXDIsjy1HR.oJafyrmdBPnmxW', 'RENVER CLYDE', 'CAPIA', 'CONCEPCION', NULL, NULL, NULL, NULL, '3', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:41', '0'),
('91', '2024108422', '$2y$10$3F1H8W1QdKDUD/JdYqRv9.GpsVQ0fng9gH2lu2ALAII.96rt8vHKO', 'KETH JOSHUA', 'BLANDO', 'LUMOGDANG', NULL, NULL, NULL, NULL, '3', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:41', '0'),
('92', '2024109215', '$2y$10$W/5yojiD2GtlBc8w6xVJzezoGO9vW8oGuuWqCa369SUXrp2/cSAiG', 'RHYZA MAE', 'BANTILAN', 'SAILOG', NULL, NULL, NULL, NULL, '3', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:41', '0'),
('93', '2024110736', '$2y$10$7h9paNHiWidgqu9nwyYzOufdygcmdIYgKzmPcvCLpYsOjBxEWLXBm', 'ESHAMYL', 'ESPELLOGO', 'GUANZON', NULL, NULL, NULL, NULL, '3', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:41', '0'),
('94', '2024100679', '$2y$10$PTgz5LMge7FTZTmb.W5sHOgni8xNsuLsIw8GstJN5t5oLccdf1PYy', 'SHAINA', 'BUSTAMANTE', 'PIANSAY', NULL, NULL, NULL, NULL, '3', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:41', '0'),
('95', '2024101360', '$2y$10$8UWPWtYx9FzLVBAixl5MxeJJ/5gaZJ15q2Nj0N9o1bYNLqh9V8VL2', 'RAYMOND JOVAN', 'DIONSON', 'ASPRILLA', NULL, NULL, NULL, NULL, '3', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:41', '0'),
('96', '2024102329', '$2y$10$eRilpoOkSIibllo9sk.rvOe72HovKo7pbux6ey4Br9.2EfIkptXhm', 'ELZAR VAN', 'OGBINADA', 'QUILLAIN', NULL, NULL, NULL, NULL, '3', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:41', '0'),
('97', '2024103310', '$2y$10$bGgIUnQtoVb.JEjffra1FumD2bpqYL0WQ9IIWbQ0WES9uqr9FWXWu', 'RAIZA ANN', 'PADILLA', 'CADUHAY', NULL, NULL, NULL, NULL, '3', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:41', '0'),
('98', '2024103334', '$2y$10$G6Nh0RTZhCl4tN1iRXIPUu7GU0V6TiQVFsZXkIjIZ/Qkvrt05gC/2', 'DENRE FRANZ', 'VILLAVICENCIO', 'MORTALES', NULL, NULL, NULL, NULL, '3', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:41', '0'),
('99', '2024103349', '$2y$10$b0pxMGAgxgCdTL1MwmcSdOxINMQbFJOfM1d6gwVr0jsRpXPDcNNbC', 'THEO', 'JALOVER', 'MARTINEZ', NULL, NULL, NULL, NULL, '3', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:42', '0'),
('100', '2024103384', '$2y$10$35zJLKrpFN4vYLvUD9Pkruxr1EZ/CiiXbL30DZQpnK3J2Z9AYWpUq', 'BRICANYL', 'GARROVILLO', 'ZAMORA', NULL, NULL, NULL, NULL, '3', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:42', '0');
INSERT INTO `users` (`id`, `user_code`, `password_hash`, `first_name`, `middle_name`, `last_name`, `email_address`, `cp_number`, `address`, `gender`, `year_level`, `section`, `program_code`, `program_description`, `department`, `rfid`, `user_group`, `is_active`, `last_login`, `graduated_at`, `user_status`, `session_token`, `api_cached_at`, `admin_override`) VALUES
('101', '2024103611', '$2y$10$ulDwOLSbeknZF0Xnx7i0DuayhN1KiJ5yi315xbI0M86fqtMMjML6K', 'FRANCIS JR.', 'JEMOYA', 'DIVINO', NULL, NULL, NULL, NULL, '3', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:42', '0'),
('102', '2024104320', '$2y$10$8eua8eFQIlQeZddvh/sdN.i0OX5tJE6sUJ2aMCVC3sPSN5UcOWFbm', 'LYLE AHRON', 'LECANIEL', 'DELA CRUZ', NULL, NULL, NULL, NULL, '3', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:42', '0'),
('103', '2024104551', '$2y$10$DV6HysX/D9pWcTv8XopBsepkXQ0sHm/jMyc5JKLoIfBzvEAMNhH9K', 'JESICCA', 'SEPADA', 'CASTOLO', NULL, NULL, NULL, NULL, '3', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:42', '0'),
('104', '2024105057', '$2y$10$ZhlhlYyErZenODRV.eEOBuz7kVGZL6GWukW/Bat1laeMh3JsUg2Be', 'MARK DAVID', 'KABASHIMA', 'YANONG', NULL, NULL, NULL, NULL, '3', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:42', '0'),
('105', '2024105258', '$2y$10$OdDoW61xwpLzPNypicUSXesgh9dZEXsKCwKl6Ow0uiT1hgccACJRi', 'RODEN', 'PARCON', 'RECLA', NULL, NULL, NULL, NULL, '3', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:42', '0'),
('106', '2024105259', '$2y$10$WZfGh4qMej1Q02et5DB8yuMehNULleAovy5afQMxFvf2cCfSYZtW2', 'RIEZA MAE', 'MACASA', 'CANDAZO', NULL, NULL, NULL, NULL, '3', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:42', '0'),
('107', '2024106252', '$2y$10$a/TfW/hfxPyel9rMz5.H/eHDcUr1v4kXA4118voqnZu/WYHnKigHy', 'REYNALDO JR.', 'ALAYON', 'ESCALONA', NULL, NULL, NULL, NULL, '3', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:42', '0'),
('108', '2024106285', '$2y$10$12PRcopAqEwCUNcov2qtv.qBcLwOL5JtJ24EKIV5yFaOCv11egysa', 'JHON CHLOVEL', 'LIBRES', 'TOLOSA', NULL, NULL, NULL, NULL, '3', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:42', '0'),
('109', '2024106584', '$2y$10$4TVNya5hhzMCRiDpdWNv/.w97WmmZzrXYolyaaRkz85kyAkbXxKi2', 'STEPHEN', 'DE LEON', 'YUSORES', NULL, NULL, NULL, NULL, '3', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:42', '0'),
('110', '2024106902', '$2y$10$ScjdWLvrcRD5KV5dde7dUu0X2bpt/fnjUQF/8PtCHHn42byQ5lrs2', 'ANTHONY JULIUS', 'ALISOSO', 'ZAPANTA', NULL, NULL, NULL, NULL, '3', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:43', '0'),
('111', '2024107231', '$2y$10$fPDPL71sBaSUVXXLS21zmO97pdEG0eD3lIsLpBxr/Fq8NUkq2K1He', 'ASHLY JOHN', 'BERNABE', 'NARAZO', NULL, NULL, NULL, NULL, '3', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:43', '0'),
('112', '2024107300', '$2y$10$5XACWW4HU84pjtCMaYJwF.5uAki7zbJ3SE8BP4SNeiaqqot9k03sm', 'JHONGIE', 'ABARA', 'ROBIA', NULL, NULL, NULL, NULL, '3', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:43', '0'),
('113', '2024107833', '$2y$10$XktBjRP7tGVzcgFkRK167u7mn8qi.euPHtOdtmyn/oFM0GOzrM0FC', 'KENNY JE', 'LIZADA', 'PASIGADO', NULL, NULL, NULL, NULL, '3', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:43', '0'),
('114', '2024110628', '$2y$10$0zeMGJufZEPDfi.a8mhx8uPlBBtuP/P55yHUkegHtlUmoYoefIUym', 'CARL JUSTIN', 'ESPARES', 'ORSAL', NULL, NULL, NULL, NULL, '3', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:43', '0'),
('115', '2024110737', '$2y$10$Gc1b6UOdSXvz0xWYHxPiausgAHCQPM2U1B6Be4.H.66Q6pww9yqea', 'NYSTE', 'VILLORENTE', 'CHAN', NULL, NULL, NULL, NULL, '3', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:43', '0'),
('116', '2024109134', '$2y$10$TN1U2S19fidiwjS5bjo3re718vfo1U7r4geAT9QT3s7wxc0U/3HVC', 'MICHAEL', '', 'AGUILAR', NULL, NULL, NULL, NULL, '2', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:43', '0'),
('117', '2025132442', '$2y$10$iIUaB7orSK/5cK8Rm.gwt.H.LJRj2EPDcrzPoX54NscIJn6gz2fmS', 'IRISH NICOLE', 'PIDOY', 'GANGE', NULL, NULL, NULL, NULL, '2', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:43', '0'),
('118', '2025132507', '$2y$10$aQiTutqRNigJBmOaytNaCeoQ9XXLI22skUquo0U/0swravTIiV8XK', 'ENGELYN', 'PANGCOBILA', 'RANDO', NULL, NULL, NULL, NULL, '2', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:43', '0'),
('119', '2025221105', '$2y$10$7Hvr6HkMT7ZpRIar/uwBxuL1ksvz7.F1rvUElnV/VbxSmJco7wp.W', 'KENT RILWYNE', 'SALORIA', 'ASCURA', NULL, NULL, NULL, NULL, '2', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:43', '0'),
('120', '2025221313', '$2y$10$cAW1Qq/1nxZQEK3To24Skesz.rGZn3LFgiA.GHEaWRJnkbZzfxZT.', 'JULIO MIGUEL', '', 'GARNICA', NULL, NULL, NULL, NULL, '2', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:43', '0'),
('121', '2025221405', '$2y$10$kCK2zs/C5SKB69vAr8V9CuvT..m1qKyxnfclwqicCij3MHscEYIdm', 'MICA MEA', 'FORMENTERA', 'CADAHING', NULL, NULL, NULL, NULL, '2', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:44', '0'),
('122', '2025221419', '$2y$10$rrOOPXfZzhH9hjrLjB34S.RrV7oZJVBBUgCKuJvH1mbk/9nsbQiL6', 'ROSELYN JOY', 'FAJARDO', 'GALANTO', NULL, NULL, NULL, NULL, '2', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:44', '0'),
('123', '2025222016', '$2y$10$0Dl4gtuiQo5/G3InNgPz1OLvlSr1rULzYtNBjBFCl2TfJyAbQvC1a', 'CLEAR', 'FRANCISCO', 'MANON-OG', NULL, NULL, NULL, NULL, '2', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:44', '0'),
('124', '2025222161', '$2y$10$kNY8Ks1MAntDqfIyy6FbVOtzh1r7kZNSu8Gieprgv7jbIAYbYhpuW', 'KENT BENEDICT', '', 'BORLAN', NULL, NULL, NULL, NULL, '2', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:44', '0'),
('125', '2025222232', '$2y$10$RT7bQU6jQKoGEQEBY6Db2OpJdQ.B0aiVZSU5eiOkKfjVewgcD3xWu', 'REYVER', 'CARO', 'TOGLE', NULL, NULL, NULL, NULL, '2', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:44', '0'),
('126', '2025222400', '$2y$10$j/trax7zKZnVckPK7bZ1DeeyuaLVbr9YEHlQ42qZPBxLimHmZjma6', 'ARIAN FAYE', 'TIZON', 'MARCITO', NULL, NULL, NULL, NULL, '2', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:44', '0'),
('127', '2025222432', '$2y$10$ewUVKG8BUu3lOndBGN015.0nzeYBsVAYgfSfgZlxQQ5CRNfILsJta', 'KIMBERLY', 'DOMINGO', 'GALIDO', NULL, NULL, NULL, NULL, '2', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:44', '0'),
('128', '2025222645', '$2y$10$ygsWzLwB0SmqUuvq21FObORk8lHfP6WC44jc9sthzRqdYA4hxNos.', 'CHRISTIAN PAUL', 'CANOY', 'MACARIO', NULL, NULL, NULL, NULL, '2', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:44', '0'),
('129', '2025222709', '$2y$10$AsRzzkpa9ft2y0qGVeyyLOPtMPhcTH/FtwWEFbBJjmuRCwuOxJjNm', 'JOHN JOSEPH', 'BAWIIN', 'GAMARCHA', NULL, NULL, NULL, NULL, '2', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:44', '0'),
('130', '2025222749', '$2y$10$RprjO0g1JJMi8vZ07y.ve.OZTJhKRkUjOzsCxIK96j8Qwt3f.9Rjm', 'MARFEL', 'GUZON', 'SADIASA', NULL, NULL, NULL, NULL, '2', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:44', '0'),
('131', '2025223419', '$2y$10$2H.1PFpyuEyG4Tlotd6Ks.N9eiFncxWReQ4H8cvgKosiaeBwHza5q', 'MA. KRISTINA', 'PAHIMOLIN', 'ALAMPAYAN', NULL, NULL, NULL, NULL, '2', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:45', '0'),
('132', '2025224641', '$2y$10$cHFtY6XzoNR.vQdynh2AIeYlMYkhp//B4Fn2B1/r6jOTaokB5VPuC', 'JUSTIN', 'CASTILLO', 'LABATETE', NULL, NULL, NULL, NULL, '2', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:45', '0'),
('133', '2025224720', '$2y$10$vw3wsxPYrCoKF4eZrQv6Vukrn7UkCk.TkmCEMHJQGtCQuNERU154e', 'FREDERICK JR.', 'APOSTRO', 'SAGAL', NULL, NULL, NULL, NULL, '2', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:45', '0'),
('134', '2025225322', '$2y$10$12SC2a0B73nZIfAnlcBHIuU1fQIaegLvIrju8D0ZXICmL/kbR/e16', 'DENVER JADE', 'PATAGATAY', 'ABITAN', NULL, NULL, NULL, NULL, '2', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:45', '0'),
('135', '2025225756', '$2y$10$GU31M3M.EXAIF9.6ZlW8Du6vyGB9fE0DbJhSEyz03jJvX4wab2IVO', 'AJ', 'BALCEDA', 'AGUIRRE', NULL, NULL, NULL, NULL, '2', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:45', '0'),
('136', '2025226312', '$2y$10$nGKuoZwwyMytoQBC3y136uey0hfiVBTODE93VWvZ4vDDxpatu15wC', 'RICO,  JR.', 'ESPINOSA', 'LABAJOY', NULL, NULL, NULL, NULL, '2', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:45', '0'),
('137', '2025226391', '$2y$10$NmXAhERP3UPrYP9FSOtwFOqdYdS/fAPU2Db0GFyaa7q48Y3uARiBC', 'LOUIS', 'PAHAYAHAY', 'CARGANILLA', NULL, NULL, NULL, NULL, '2', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:45', '0'),
('138', '2025226668', '$2y$10$mn3AwQ41K3VQoP34kSiDDe4KYzRoGJ7Z11QDBOYakmtC.LOnFCa3u', 'MARK JUSTINE', 'NAQUE', 'AMAR', NULL, NULL, NULL, NULL, '2', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:45', '0'),
('139', '2025226824', '$2y$10$JBkENLkzBBZnCnSMKtx5LuHJtLmjqWZv6jV.6Z69yT1JoGfqfHQ6y', 'YNA', 'AMAHIT', 'YASAY', NULL, NULL, NULL, NULL, '2', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:45', '0'),
('140', '2025226933', '$2y$10$.A7uPa3D5fiCzA9CDjH1Rurr/XUqFHD5EX6F6fQ3PzUXyRK9mSsEe', 'ROBBIE', 'AGUIRRE', 'MARTIR', NULL, NULL, NULL, NULL, '2', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:45', '0'),
('141', '2025227410', '$2y$10$E2H3gN0UzHDzQT6suRzpaeXLe6TNwPTRQMH.QSqeA5cOkxAr4ZCSa', 'ROMEO JR.', 'GEOGANGCO', 'TORTEO', NULL, NULL, NULL, NULL, '2', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:46', '0'),
('142', '2025228096', '$2y$10$9dhcWrr1sIpXuuYTxwbn1ORHAL/qaGvVb6tA3FUbDbbx83vMSfGK6', 'BRIAN KRISTOFFER', 'DIVINAGRACIA', 'TINOSAN', NULL, NULL, NULL, NULL, '2', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:46', '0'),
('143', '2025228225', '$2y$10$S5XVudpSs05ohbtbOSoD3uCSRukvYXAwhlZcmBBuTlz1TBHb6avBG', 'SHIELA MAE', 'OPERIO', 'MONTESINO', NULL, NULL, NULL, NULL, '2', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:46', '0'),
('144', '2025229583', '$2y$10$EGcMA7FcKDpSo0NHwKhdeOljBCOyFAZTSB8ddcuyaF8v4FYOhXIb.', 'ARIES IAN', 'CUBEROS', 'LUCES', NULL, NULL, NULL, NULL, '2', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:46', '0'),
('145', '2025229688', '$2y$10$AMuYFVarcYUj.ICGsSgLiewaz6dIcjxAHufWxagUA/vAMfkBA.lGC', 'ELIZA VENUS GRACE', 'PENULIAR', 'SAPANCHA', NULL, NULL, NULL, NULL, '2', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:46', '0'),
('146', '2025229738', '$2y$10$DHghDguFna53/K1ZxYAT7u1Y5HXdGFJDIQsKgs6f.WVb/bdRthULW', 'RENZO', 'ESTREBOR', 'VALENTE', NULL, NULL, NULL, NULL, '2', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:46', '0'),
('147', '2025229832', '$2y$10$bUbQAF0GH3/BgqqNIM8C4ulJcPZ8fy7MUj44Hi3IcEIwJql.NcYOi', 'JUSTINE', 'CUAMBOT', 'YEE', NULL, NULL, NULL, NULL, '2', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:46', '0'),
('148', '2025229850', '$2y$10$jyk7nCTn45C5733cri80n.XoGzRChKqdalFqiL3XcXWV9rW1skF6i', 'THERESE MARIE', 'DALIDA', 'ALCAZAREN', NULL, NULL, NULL, NULL, '2', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:46', '0'),
('149', '2025132369', '$2y$10$pJ.NkITqtRUggTS.AjyFVOCYQlHjcvkrQjqGyppbY6DrE4SjdYTTK', 'JOHN FLOYD', 'HARDER', 'ALVAREZ', NULL, NULL, NULL, NULL, '2', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:46', '0'),
('150', '2025221086', '$2y$10$PHKOcZ1f4sgmMzQvXX6jEO2qsiJhWKAfk4GNrVHaJQaf7hhxcr7I2', 'ZACHARY', 'MAHILUM', 'MULA', NULL, NULL, NULL, NULL, '2', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:46', '0');
INSERT INTO `users` (`id`, `user_code`, `password_hash`, `first_name`, `middle_name`, `last_name`, `email_address`, `cp_number`, `address`, `gender`, `year_level`, `section`, `program_code`, `program_description`, `department`, `rfid`, `user_group`, `is_active`, `last_login`, `graduated_at`, `user_status`, `session_token`, `api_cached_at`, `admin_override`) VALUES
('151', '2025229368', '$2y$10$fHUK0oOX.qMNak.wvgsafek6gqE440vTtAkVQscj7qncFPwpSNCxi', 'MARGARITH', 'DELA CRUZ', 'ROMERO', NULL, NULL, NULL, NULL, '2', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:46', '0'),
('152', '2025229706', '$2y$10$0DKadyzXPjx.NVY9YNwvMe68s6NZWyMYf14XmGeEJaapoI0htpZUu', 'JOEMEL', 'MEDECILO', 'FLOJEMON', NULL, NULL, NULL, NULL, '2', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:46', '0'),
('153', '2025132444', '$2y$10$k3yjaeLzzT/w0amGaVvJtu9xMnoBpdhzC0cK.9rG/ify3TeeOeq3K', 'MIKE', 'MOREÑO', 'CALO-OY', NULL, NULL, NULL, NULL, '2', 'C', 'ABH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:47', '0'),
('154', '2025221082', '$2y$10$GjDCDwTf5PfjbylLTmdxROSnIYGTiElQE52LeHuMfYZZmLaZ80wqO', 'PAUL JHON', 'TONOG', 'MAGBANUA', NULL, NULL, NULL, NULL, '1', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:47', '0'),
('155', '2025228884', '$2y$10$u88qdCLbso1E0e7OnJm31ORj/e5Dvm7wpuU6UmHiBwu1QRXyCYhLW', 'DINO', 'DE LA CRUZ', 'TRIENTA', NULL, NULL, NULL, NULL, '1', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:47', '0'),
('156', '2025221314', '$2y$10$BfZjK8h2j58sfBbeknyXHusNy2QZ2Did5U65/izqk/M9ld59FTHU2', 'RALPH LAURENZ', 'TIAD', 'TRAYCO', NULL, NULL, NULL, NULL, '2', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:47', '0'),
('157', '2025221340', '$2y$10$ZoaUIYBvKybQZLbLSznOOOYDUddKX6uJUhPX0sPl2b.4lIN2SasVC', 'DANIEL', 'VERDE', 'DE LOS REYES', NULL, NULL, NULL, NULL, '2', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:47', '0'),
('158', '2025221374', '$2y$10$EnHVFHCfwQl.YTIQzb7XVeSET7irxdeIu64trc5Bia85M5GH28K1G', 'JARISH', 'JUAREZ', 'DE LA PEÑA', NULL, NULL, NULL, NULL, '2', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:47', '0'),
('159', '2025221396', '$2y$10$zJ.pr1nu5FXwVx6eNq0W9.KP8hsQoGIUR7wYh4SuZv3Xj9glbC4se', 'LOUSHANE', 'AGUILLON', 'REGULA', NULL, NULL, NULL, NULL, '2', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:47', '0'),
('160', '2025221458', '$2y$10$YUzWX1LbjwxwDCpThkA/TegplZ0ozW/nT0w89oib98LNbnt2SBor.', 'RINALYN', 'PAHILANGA', 'RODRIGUEZ', NULL, NULL, NULL, NULL, '2', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:47', '0'),
('161', '2025221461', '$2y$10$a7FexQd9/tAy0Fztwmq3QOBMIG4vdsIkoBojDOmakVSxJHKP4oEeq', 'CHELSEA', 'ALVAREZ', 'LAPATAN', NULL, NULL, NULL, NULL, '2', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:47', '0'),
('162', '2025221489', '$2y$10$6YgCssFW3sryGQgXv4okKO9U1WLOoRd9xBXmoWsAEilS0X3dvecqS', 'KYLIE NICOLE', '', 'TORRES', NULL, NULL, NULL, NULL, '2', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:48', '0'),
('163', '2025221555', '$2y$10$rMguI.qm8kHCDeirNvKPwur3Jv/KJ2rrdjB3juARADaenjBYlf982', 'DIN ALEXI', 'CALOOY', 'HECHANOVA', NULL, NULL, NULL, NULL, '2', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:48', '0'),
('164', '2025221594', '$2y$10$A/Aw2RG0tXwqr73eRwUYxe9qKsHCD.HDYm16D8gHf4A7l1ptIEBGq', 'JANICE', 'CHUA', 'AMIDO', NULL, NULL, NULL, NULL, '2', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:48', '0'),
('165', '2025221712', '$2y$10$bf4RMCGGtGa71vM6iJyl.ex/U75WLU9msA..9vZt4AcjVYSY4bonq', 'DONNEL BLAINE', 'SALANAP', 'GONZALES', NULL, NULL, NULL, NULL, '2', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:48', '0'),
('166', '2025222095', '$2y$10$RQVdwC2HjCh1ukWZ9XHgkOY4Og.Lya3XxnOwOuowjAChNgg3NdXqu', 'BERLY JOY', 'DEMAPULA', 'SIASICO', NULL, NULL, NULL, NULL, '2', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:48', '0'),
('167', '2025222126', '$2y$10$6zaLGPvWdCjQn626w2q/yub4vWN11elSAfE9XKFrYzeCRraZuwql.', 'ALTHEA FAITH', 'TORTULA', 'MONTUYA', NULL, NULL, NULL, NULL, '2', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:48', '0'),
('168', '2025222210', '$2y$10$mBJaLM09Rm8UGEOoYRKczO.Wc3LknoEKPg.GHOQtj9i/NyoDz.cDW', 'REI CYNRIC', 'VALDERAMA', 'MALAPITAN', NULL, NULL, NULL, NULL, '2', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:48', '0'),
('169', '2025222338', '$2y$10$qgrAVcCDD5VHp1vO5CRcAOi82heDnrQLrTAXAwPrBjadrlrR4/lZa', 'HANNAH', 'FLORES', 'VOLUNTATE', NULL, NULL, NULL, NULL, '2', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:48', '0'),
('170', '2025222831', '$2y$10$4Xh5HoTunm4Hr9baUkK6wO/rVN.TfX5s0hQPOY88v6RVxn95NJogC', 'JUDE AHRON', 'PATEÑO', 'FUENTES', NULL, NULL, NULL, NULL, '2', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:48', '0'),
('171', '2025223877', '$2y$10$4OpFdatns23SPDEZUoejRuZCtdnx3Fkm9DuUiE/IU0hHkCuPuh8gW', 'PRINCESS JILLANE', 'BRACA', 'MUGAR', NULL, NULL, NULL, NULL, '2', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:49', '0'),
('172', '2025223885', '$2y$10$vuVhOa4/.Y.dbDh1LJGr/eKfSKBnPRtMm3jc89I3p9mfaDMgbjBXi', 'PRINCESS ELAINE', 'BRACA', 'MUGAR', NULL, NULL, NULL, NULL, '2', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:49', '0'),
('173', '2025224059', '$2y$10$YgutqSKS7BD9foO0Z.GV8uxGsfudVfvni1w5JGnqoqYF7R84gpq2O', 'JENNIFER', 'RANDO', 'SUELO', NULL, NULL, NULL, NULL, '2', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:49', '0'),
('174', '2025224097', '$2y$10$V.T5BSUS86lDzQT2tXNEqeb2L.AN65uq9ZrWlj0EXT.IvhdMUmUwu', 'HANS REYNIEL', 'ESPORMA', 'FAMOSO', NULL, NULL, NULL, NULL, '2', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:49', '0'),
('175', '2025224367', '$2y$10$DRPT5zGoCFMwS9S8McMglON0BAEikm2HMD/aQFbDdHqiXRlV2l.Va', 'NICO', 'RUBIO', 'GALVEZ', NULL, NULL, NULL, NULL, '2', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:49', '0'),
('176', '2025224439', '$2y$10$3vK61Kfz03N35dCW5zYrEemde6mbz0h8hOupLB5fjzx2BJ3OFyMMu', 'ANDREA JOANA', 'EMELIA', 'GARGOLES', NULL, NULL, NULL, NULL, '2', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:49', '0'),
('177', '2025225705', '$2y$10$SW0Oxec55mlRd95UUdKTyeErML8KvOBKOIe1jf1bd3s0T2hcNN1Fe', 'EFRAIM', 'LEONES', 'GONZAGA', NULL, NULL, NULL, NULL, '2', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:49', '0'),
('178', '2025225746', '$2y$10$CFejwCC1zjdywRWCKChwj.GE.vDcG.DyPO7gJ6BwiJ2ubJaVNv8Ve', 'JOSHUA', 'AMARGA', 'LACAPAG', NULL, NULL, NULL, NULL, '2', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:49', '0'),
('179', '2025226065', '$2y$10$coXb2o3shKw6aJpKirPM6evtlwGzFj/viveIUEgzTvhDIQHdo2hOe', 'RAYVEN', 'CATIEMPO', 'GALOR', NULL, NULL, NULL, NULL, '2', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:49', '0'),
('180', '2025226431', '$2y$10$Ko4oEtUzmu7WDXcaiLSTz.LHOTv4d37FAOohukrwLlojZaPu0FY4q', 'ANALYN', 'ARO', 'DE LOS SANTOS', NULL, NULL, NULL, NULL, '2', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:49', '0'),
('181', '2025226531', '$2y$10$R0YZL.R.QtTwqQRP7kLdVuL5JqgGe2pmQUdMHGhQQk1Y.0ECFswRe', 'JACOB CYRUS', 'GEOCADIN', 'AUNZO', NULL, NULL, NULL, NULL, '2', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:49', '0'),
('182', '2025227083', '$2y$10$JpBSXTXov.UvvRaKzFqh1uUcbdDwq5dF1lVemMi4O6oxqfPrecG3u', 'MG', 'ERMEO', 'ARNAEZ', NULL, NULL, NULL, NULL, '2', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:50', '0'),
('183', '2025227325', '$2y$10$hE0U/oRj6LbzCSIBd4De3uhQQaCQ0cRHR1IsMkjEX1CIofw8LXwRa', 'JAMES', 'MAYAGMA', 'MACEDA', NULL, NULL, NULL, NULL, '2', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:50', '0'),
('184', '2025227457', '$2y$10$KHnPcRTpiuKmG2MgWZybHuQ1PLtbREtHChk5M7tg7xn3oHq9CZ4zC', 'ALLIAH MARIE', 'CORO', 'SAYLONGO', NULL, NULL, NULL, NULL, '2', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:50', '0'),
('185', '2025227507', '$2y$10$1GmJYjFNvJSJGVGWT8Dod.wub2V0XcOl098zxi18gezogKiJbsK1O', 'LEX', 'MAGBANUA', 'LILA', NULL, NULL, NULL, NULL, '2', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:50', '0'),
('186', '2025227513', '$2y$10$L5xviLuiiZGZLD7mbBN5wOXLu0ir7og7vf4Ht54WPmtdJ4RXo4xdG', 'CHRISTIAN ALLEN', 'DELARAGA', 'ESTETA', NULL, NULL, NULL, NULL, '2', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:50', '0'),
('187', '2025227703', '$2y$10$7KVVtKmXVXYehYH8AwAdwusMaK0svobj8pLGQBlaNk1/QkhfGLXM.', 'JOHN KURT', 'LAUDEREZ', 'TORRES', NULL, NULL, NULL, NULL, '2', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:50', '0'),
('188', '2025227909', '$2y$10$hTqUVuInIquj3N6RkOyXuuhoG8yEfEscC7Z1fmp5OiheH/aJnKMZi', 'R`DMAR JR.', 'VERDE', 'DE LOS REYES', NULL, NULL, NULL, NULL, '2', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:50', '0'),
('189', '2025228476', '$2y$10$3uZfq.669HB1eOen4Ggrb.DrUglOqHWXypjG7s5wPpMBZyHPOy4am', 'JOHN RB', 'QUILLANO', 'SEVIDO', NULL, NULL, NULL, NULL, '2', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:50', '0'),
('190', '2025228478', '$2y$10$LXc5m5.8o4DAUSyPCKc2XeSSBS3Us1fQFMVxbwiTRRPxuvKq43wgG', 'FIONA DIONNE', 'ALIVAR', 'SONGALING', NULL, NULL, NULL, NULL, '2', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:50', '0'),
('191', '2025229564', '$2y$10$2/WJ4teYzz53Y2UfnxCO9uVLZZrqKyOd7WZP2LjHtM/nxQCakxbyK', 'MIEL JAEVANNE', '', 'FLORES', NULL, NULL, NULL, NULL, '2', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:50', '0'),
('192', '2025229655', '$2y$10$lvN7gnPvQd11vaiy0nK2beuTBhLczZ7haLS8MUO4KhKe.0GquOS5i', 'KRIZEL JANE', 'SOLOMON', 'PAGRAN', NULL, NULL, NULL, NULL, '2', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:50', '0'),
('193', '2026132797', '$2y$10$tXFwL/FhgoXwiyAz8HVIxOhSthAn7G.Atk6i0bnNgYfuv71B/qJCu', 'MIGUEL', 'MORALES', 'HILADO', NULL, NULL, NULL, NULL, '1', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:51', '0'),
('194', '2026132893', '$2y$10$u0EgBEsin06wp0gS7nfECe0POuW7aaUvW8fw./G/5ebKj4QeRs6CG', 'ZOE JANE', 'DE LA CRUZ', 'PLANTA', NULL, NULL, NULL, NULL, '1', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:51', '0'),
('195', '2026132966', '$2y$10$gB..WKSQyYsNSYV0aQzzae/CYKUsckmBI/CEbDjaVbKLCZpaUFrbW', 'CLYDE', 'DOLO', 'DE LOS SANTOS', NULL, NULL, NULL, NULL, '1', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:51', '0'),
('196', '2026133292', '$2y$10$Mds58pf1ZsObaxGOBt8KuOA8QMur7fzBK9P2sDLtKmRBo6xvpyeZ2', 'MARY GRACE', 'JERETA', 'ESTARES', NULL, NULL, NULL, NULL, '1', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:51', '0'),
('197', '2026133378', '$2y$10$y3KfojsfI0TYErzEqgv/veI3coOR/uR1SpK2cgH5qUSJjh05JmZ4S', 'JOHN DAVID', 'DELA CRUZ', 'AGUIRRE', NULL, NULL, NULL, NULL, '1', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:51', '0'),
('198', '2026133451', '$2y$10$qrpwt497oqD7lS29PKpb8eEuyWnwZPbT728R95/n0khD3dS7msvc6', 'ARGIE', 'BRIOSO', 'JIMENO', NULL, NULL, NULL, NULL, '1', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:51', '0'),
('199', '2026133465', '$2y$10$tDulorcleWnDw3Q819rACOAPJo5/xVyp9uXB2gpog6bnEChbHKzvS', 'JOHN LOUIE', 'BAYLON', 'AZUSANO', NULL, NULL, NULL, NULL, '1', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:51', '0'),
('200', '2026133822', '$2y$10$h1EYal04QLT54qH6RsULTe9D0sbqJFRCq2FcK27xPHJTOprfr6zne', 'MANUELA NICA', 'ABARING', 'LACARTA', NULL, NULL, NULL, NULL, '1', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:51', '0');
INSERT INTO `users` (`id`, `user_code`, `password_hash`, `first_name`, `middle_name`, `last_name`, `email_address`, `cp_number`, `address`, `gender`, `year_level`, `section`, `program_code`, `program_description`, `department`, `rfid`, `user_group`, `is_active`, `last_login`, `graduated_at`, `user_status`, `session_token`, `api_cached_at`, `admin_override`) VALUES
('201', '2026134461', '$2y$10$17rZj6qml8RriP3HkSFl1ufh4d2CbTkmtvMdPVMq8lmt00UHkKTTG', 'REYKA JANE', 'OLAC', 'TRAYCO', NULL, NULL, NULL, NULL, '1', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:51', '0'),
('202', '2026134542', '$2y$10$mRxkidORi4VhTD377tcq6.x.cLWtUU20oBdH.lZ2PDtusUifd0KiO', 'CLARIBELLE', 'EUCOGCO', 'TIZON', NULL, NULL, NULL, NULL, '1', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:51', '0'),
('203', '2026134656', '$2y$10$Ucst8h6EII71w69LotPeG.AMQsVJCuM6vctBqck5YZSGUzTo.Wqca', 'DANIEL JAMES', 'BARCIBAL', 'ABACAHIN', NULL, NULL, NULL, NULL, '1', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:52', '0'),
('204', '2026135190', '$2y$10$Mj8ESOXJB2j7KW/A3AlYBuxISqMdk0xplTwyKCMIsPvQihX0mvqe6', 'MADEL', 'MULA', 'ESTORIAS', NULL, NULL, NULL, NULL, '1', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:52', '0'),
('205', '2026135193', '$2y$10$dY1ePM.0wzvbaDPca1po1OCyCLZKCkMkfpnjRI6p9WWL8S8Zljege', 'REYVER', 'DELA CRUZ', 'CABUCOS', NULL, NULL, NULL, NULL, '1', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:52', '0'),
('206', '2026135305', '$2y$10$TBjigdtKHfwnXyToh8A0euxJV/SIhySqDNY7mQRrrGtm2EIlPxsQm', 'JENNIFER', 'VILLACARLOS', 'AGUILAR', NULL, NULL, NULL, NULL, '1', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:52', '0'),
('207', '2026135317', '$2y$10$Esns9vpj/xnYiwf1ue/l1elS3vdUzu/lYJlZOJzANXjP.vh2GY.3C', 'ROSA MIA', 'NOVAL', 'AGUDO', NULL, NULL, NULL, NULL, '1', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:52', '0'),
('208', '2026135836', '$2y$10$hWW3B3WQ1ZvABkbdszUBQeUaRTkZwwB99BIp2QRO7wvAryfksuX22', 'JAYLA', 'PERMALA', 'JAMORA', NULL, NULL, NULL, NULL, '1', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:52', '0'),
('209', '2026136099', '$2y$10$mW0hIYHWG64lLqWKARYt1u9GSNfft0HUsGntHCwVkPTTWZAEEyqlu', 'NC HANZE', 'GAMO', 'RIO', NULL, NULL, NULL, NULL, '1', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:52', '0'),
('210', '2026136145', '$2y$10$zXlpJ4CW.Z2aXiDEnW5imOUHTchqTJGdh4RILI7SsuTxoRmr7C11y', 'CAMILLE', 'LACHICA', 'CABALHIN', NULL, NULL, NULL, NULL, '1', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:52', '0'),
('211', '2026136217', '$2y$10$kbF6aF7F5nNY0rF5hcPJSuBxWsvCZUAZ4K//5RaiZ3gAs9yB/iAOi', 'JANELLE', 'DELA CRUZ', 'SALAZAR', NULL, NULL, NULL, NULL, '1', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:52', '0'),
('212', '2026137638', '$2y$10$Ae.tSzCFYeE2QCSSrmSpY.0w3iM4b.7SEAGqSFWvOV7azV1pIrU9G', 'LANCE BENEDICT', 'VERAGUAS', 'JUAREZ', NULL, NULL, NULL, NULL, '1', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:52', '0'),
('213', '2026138548', '$2y$10$tHL1YRDZDLCI9fAoXTZSI.D9Pgub.XMqSoI4S3TlXq0QQkjJZyTCm', 'CARL FRANCIS', 'LEYES', 'CASTILLO', NULL, NULL, NULL, NULL, '1', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:52', '0'),
('214', '2026138725', '$2y$10$5oPS9Ww7uH1bY0yr6tzuxOyx2/g6nFREh0b4Rg67SnLoJzsriKJP2', 'FRENCH KLESTER', 'MALUNES', 'VENZUELO', NULL, NULL, NULL, NULL, '1', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:52', '0'),
('215', '2026139034', '$2y$10$kb2vU.RKI8Ua/wH0dkTNQezVlAg73EVW7fCwaSQUGdj5VYj7NER3m', 'JUMEL', 'TERANTE', 'VALENZUELA', NULL, NULL, NULL, NULL, '1', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:53', '0'),
('216', '2026139322', '$2y$10$4wXR.UuWCP28r54/QS8b0OFpiG6ZAHyXcDITNPHsXZ01r.Szy9Lb2', 'REY JR.', 'BORROMEO', 'ESPINOSA', NULL, NULL, NULL, NULL, '1', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:53', '0'),
('217', '2026139373', '$2y$10$ZYzWyRf821OO1m0w/yLdyOhQL.lhXmi59n.DrddS/tH7MH3s.4pWi', 'JACOB', 'JACILDO', 'BAYANBAN', NULL, NULL, NULL, NULL, '1', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:53', '0'),
('218', '2026140239', '$2y$10$qXDBGGuTvTOEwb2015KViuxmHVxGipLKY9OqGJ1Swaac9aDmoEsD6', 'KIM ROSE', 'PELAGIO', 'AMAR', NULL, NULL, NULL, NULL, '1', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:53', '0'),
('219', '2026140601', '$2y$10$LbFjnTivTurdBqYgEI8rSeMHpcfZxrr0tc5WTqDjvMSvnpalKBP4O', 'KEVIN', 'DULACA', 'SELOTERIO', NULL, NULL, NULL, NULL, '1', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:53', '0'),
('220', '2026140654', '$2y$10$lDKohWk3j3OATuBEiRWvsuuIJ2JyVQR70yWtkJbnyrAIGqKRqrkbG', 'ETHAN JAMES', 'FERRER', 'TUPAS', NULL, NULL, NULL, NULL, '1', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:53', '0'),
('221', '2026141227', '$2y$10$JISaJ7uvchDjO4Ujs0Dh/./nn6Kqc0TIwVSJlNZQY.EctsxdKAy7m', 'ROTCEH GABRIEL', 'ORTILLA', 'OLITA', NULL, NULL, NULL, NULL, '1', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:53', '0'),
('222', '2026141442', '$2y$10$92m0j6cwWl3C7RwhCNS0zeG/6Sm3UP92MWFbTThhRyRNdMNLhOD4W', 'KEN-J', 'DURAN', 'AMBONG', NULL, NULL, NULL, NULL, '1', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:53', '0'),
('223', '2026141503', '$2y$10$uOlYognG3M4mrz1tSLG4B.8vYH5ftKBEPo0CP7PdREiBYl9BI7pq6', 'HOWARD', 'BARGOLA', 'GONZALES', NULL, NULL, NULL, NULL, '1', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:54', '0'),
('224', '2026141655', '$2y$10$dvtiLtkIjnKFo7bk1q5pMemflG3jt.YB8Acu07/PFvIJIoEAIQfce', 'KIM RYAN', 'ENGALLA', 'HONDRADE', NULL, NULL, NULL, NULL, '1', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:54', '0'),
('225', '2026141810', '$2y$10$3PdNJSBVUkuLwkdBEMSwxe/5RTUjxTlgNtZuF5nCtxrR4KXgKPqZq', 'TJ', 'INOCENCIO', 'ANAUD', NULL, NULL, NULL, NULL, '1', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:54', '0'),
('226', '2026142084', '$2y$10$63DDUYAbeIcYgIK5xmY7m.pwFrmRAGkhI2TWap/nj7Hm6hsIPZYIe', 'JERIEL', 'BONCALON', 'SARNILLO', NULL, NULL, NULL, NULL, '1', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:54', '0'),
('227', '2026142445', '$2y$10$rfMWEMFX9HKVWgSSx7jIbe5tpmAsfJ9XWYCoh6YCeqvS3x5geaM/2', 'STELLA MARIE', 'PUYONG', 'MAGLUYAN', NULL, NULL, NULL, NULL, '1', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:54', '0'),
('228', '2026142689', '$2y$10$.pXrDodYjbKSKSVV1F0GKOx5pgIA342UiEuD/YNCKTIuoLr5WkwnS', 'JEREMY', 'OLIVAR', 'CHAN', NULL, NULL, NULL, NULL, '1', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:54', '0'),
('229', '2026133584', '$2y$10$x4UGeHSB0gCcGTg5h5unR.3mxFIbRBqaqaGC8OesNFnQRElu.HOD6', 'CHEALBERT', 'CABANIG', 'ABELARDE', NULL, NULL, NULL, NULL, '1', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:54', '0'),
('230', '2026133653', '$2y$10$7pCxQos2PhH6oEEaTZyHguofGeVrRFSfaTqqGTmK8wVW9rPh2tVeG', 'JISSER JIMS', 'ENDRINA', 'ELLOSO', NULL, NULL, NULL, NULL, '1', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:54', '0'),
('231', '2026133697', '$2y$10$.dbq7mEFn8opEeRpbF3gM.iaxC8Z2VVwc0jp.HrQKR2H2ytsK.T36', 'RYAN', 'HALOGHOG', 'ROBLES', NULL, NULL, NULL, NULL, '1', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:54', '0'),
('232', '2026134238', '$2y$10$QrGVBncOz5Co4RQFg3A.AOPQn1KMKFq5h/x5cPsN6cT8T8FLjPKha', 'JHON MIKEL', 'MAGALLANES', 'MALUNES', NULL, NULL, NULL, NULL, '1', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:54', '0'),
('233', '2026134320', '$2y$10$uFZvNBoaYy.Xhyg2E.tM0.nHbco6Q6EQkrxUcNrwboQ38uH8oMMUa', 'CHOLO', 'FUENTEBELLA', 'VILLANUEVA', NULL, NULL, NULL, NULL, '1', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:55', '0'),
('234', '2026134718', '$2y$10$k3ZvHvZI9T6uqSCu2BvFOuKXRAdSQkKaV.2.btj6d8ps9WGtST4xW', 'KEEAN', 'QUIMQUE', 'AGUILLON', NULL, NULL, NULL, NULL, '1', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:55', '0'),
('235', '2026135405', '$2y$10$uucJmrGJZa0ZOschLLFpGuUBNWQnAkjOb.qOjG6XSVG2tSjW.Ag2C', 'JASON CLYDE', 'ROMANO', 'PULOG', NULL, NULL, NULL, NULL, '1', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:55', '0'),
('236', '2026135604', '$2y$10$BkYX70Sc.1sIeoMfyFiaCe7D37b62VsQVWpRld94V6wTTdLccUCZi', 'SHAN LAURENCE', 'SECOYA', 'JAWOD', NULL, NULL, NULL, NULL, '1', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:55', '0'),
('237', '2026136129', '$2y$10$TURcWnYvJzbbKePE4h.mXuLd3bd.V2G9cn1cV9g/17xG5LY3QTz7y', 'JOSHUANIEL', 'ARANETA', 'GULLAS', NULL, NULL, NULL, NULL, '1', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:55', '0'),
('238', '2026136219', '$2y$10$yMgCZp8RoUwaT5Xa47nXVeje7waFEF1RgzOI99gCpwX5iXXBp7K.q', 'JAMMIL', 'DELA CRUZ', 'LAMADO', NULL, NULL, NULL, NULL, '1', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:55', '0'),
('239', '2026136319', '$2y$10$lqK/UfQn8b92IcUwF6KAnOQli/hA5jA9pX/RPsUckIsUiCf3MIltq', 'AIFA', 'CUSTODIO', 'PAGARITA', NULL, NULL, NULL, NULL, '1', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:55', '0'),
('240', '2026136356', '$2y$10$NBq1IRKcoMnHyobahEZ8/Ozcba9NsSCnVm31DxnESaFq0YEqMWmRq', 'HERN ALFIE', 'DOLORFO', 'AROBO', NULL, NULL, NULL, NULL, '1', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:55', '0'),
('241', '2026136938', '$2y$10$L9mI4LOBd.w31BUT4fgMoOUS8C9WUlhHrd3WuOLsnaQpmplxjhd.e', 'JECEL MAY', 'TABARA', 'VALENCIA', NULL, NULL, NULL, NULL, '1', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:55', '0'),
('242', '2026137111', '$2y$10$/0oBuiv5RPu5z9KjvkB7KOPVfB9S2Q2NrHCL77Xq6wP39ImqLvKdq', 'DAN ROHAN', 'CADIGAL', 'DELGADO', NULL, NULL, NULL, NULL, '1', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:55', '0'),
('243', '2026137291', '$2y$10$3JKKzr3RKzF0cHvZUyZqT.K9EPTkCM.xxdSOYSm9xAGVEAqASjmVK', 'JOEMER', 'JARDELEZA', 'PANGCOBELA', NULL, NULL, NULL, NULL, '1', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:55', '0'),
('244', '2026137350', '$2y$10$NYrgGSGPXlqD/1yfpFrLpukV8F4mWcrQRx6bNnzsO38UkqgaUJFU.', 'JHAN ROY', 'FAJARDO', 'PUMARES', NULL, NULL, NULL, NULL, '1', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:56', '0'),
('245', '2026137919', '$2y$10$khjCR5WzPbMN9kMEC8cI.OA32GdahwXXmv9ElAfsdT9DZou6B3Icm', 'JOLYANNA MARIE', 'BAGOLOR', 'ABAYON', NULL, NULL, NULL, NULL, '1', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:56', '0'),
('246', '2026137925', '$2y$10$.fDK5udB734dkSbSVrTtQetN4snEwGIU2rBS6HXJbpmXuJs.9A09a', 'JULIAN', 'MARIPOSA', 'OBEDIENTE', NULL, NULL, NULL, NULL, '1', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:56', '0'),
('247', '2026138264', '$2y$10$ryFinW2hbpd3wJkpyubIZe/qkxAbgAeIlpwrAl55iIf8177ys6Gdy', 'JUNEVIL', 'MORENO', 'JEREZA', NULL, NULL, NULL, NULL, '1', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:56', '0'),
('248', '2026138490', '$2y$10$YmIGsHywJxIBjEZcYnzV2.9dtEqxSgXrNm0fBNAbqSGcstdZBFtCC', 'LOURENCE PAUL', 'DE LA CRUZ', 'JOLIPA', NULL, NULL, NULL, NULL, '1', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:56', '0'),
('249', '2026138584', '$2y$10$jOgysq4E1GzFnX0gHv66i.GLg7NURjim3VG0mrA2J3qI6aPb8YB0.', 'CHRISTMAR', 'MANGA', 'CALPES', NULL, NULL, NULL, NULL, '1', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:56', '0'),
('250', '2026138718', '$2y$10$GabXTz1hCXeY2al/6pssB.A4GmtqVvls.QLPGHq4Nr65GGCluOGIq', 'KINNETH', 'GONZALES', 'CHUA', NULL, NULL, NULL, NULL, '1', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:56', '0');
INSERT INTO `users` (`id`, `user_code`, `password_hash`, `first_name`, `middle_name`, `last_name`, `email_address`, `cp_number`, `address`, `gender`, `year_level`, `section`, `program_code`, `program_description`, `department`, `rfid`, `user_group`, `is_active`, `last_login`, `graduated_at`, `user_status`, `session_token`, `api_cached_at`, `admin_override`) VALUES
('251', '2026138761', '$2y$10$QSCkNdx0Q26D.a1.Oi5QMOemdaMxi.VapgqZIx8P5Ajev9zJQLrE2', 'JENNY', 'RENDON', 'MALLEN', NULL, NULL, NULL, NULL, '1', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:56', '0'),
('252', '2026138812', '$2y$10$GDPZRmhvh5cAWWk5LZwPZu/V4YjisClR7.sFMm918cuq3tQ8TCRaS', 'ERIC JOHN', 'BAYLON', 'ARGUELLES', NULL, NULL, NULL, NULL, '1', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:56', '0'),
('253', '2026138826', '$2y$10$revbSxBWO3vppWrLpSEHXee5owBmlGpK7nhQwp5Q.PNfnrBSBFqY6', 'ALEXANDER', 'ACUÑA', 'CANJA', NULL, NULL, NULL, NULL, '1', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:56', '0'),
('254', '2026139094', '$2y$10$8pJ2vpuB1VY39CRMC.UfKOrU8U6Z71TCOPHSCSXxm2WfwFFCiwDnG', 'REYNABETH', 'PARRENO', 'TILADO', NULL, NULL, NULL, NULL, '1', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:57', '0'),
('255', '2026139310', '$2y$10$v33aiKZ4MeaAgE6a16Gms.dBxM7wh.8VU45F3aqenhNOdV7jZb16W', 'SHEMEA', 'BARCELONA', 'OLAC', NULL, NULL, NULL, NULL, '1', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:57', '0'),
('256', '2026139398', '$2y$10$dLeIYSsUb7tJtrC1t.wbPuBzhJ0Ld/tpuCZUR9z0ld8.KNfX9UIFK', 'JOGINE FAITH', 'CAÑETE', 'DALUMPINES', NULL, NULL, NULL, NULL, '1', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:57', '0'),
('257', '2026139548', '$2y$10$Zb6xHYCnDckqXRCJPaeck.FV2NJzVG5q55oQhNGQp7dQ9ZfBYQdcW', 'GLEANNE DAVID', 'OCTAVIO', 'PEÑOL', NULL, NULL, NULL, NULL, '1', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:57', '0'),
('258', '2026140118', '$2y$10$zsaTwxJnTQrNqvD9hBILvuRW/C4PpfuQEf2M7bXz4mSGKWfrMTDTe', 'DENSY', 'CAMPANEL', 'BOLONIA', NULL, NULL, NULL, NULL, '1', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:57', '0'),
('259', '2026140690', '$2y$10$rlZX.k2RipZxQd96G2e/I.a.emtkySS9cQmbWuQ1SdhLjFA8v38Nu', 'ALVEN JR.', 'TABACUG', 'MORALIDAD', NULL, NULL, NULL, NULL, '1', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:57', '0'),
('260', '2026140781', '$2y$10$aPO8SyOK4Q10bwzmaDRMsOW6t0xwSi/GXJNn8XPtZkLuuDGPqRsr6', 'KARL ZOE', 'SIGADOR', 'HILADO', NULL, NULL, NULL, NULL, '1', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:57', '0'),
('261', '2026140882', '$2y$10$Lgi73T6k0Qqp/Bo8Hqgb5..sP19CMbElXrYp.xRrJxlGEu0eBi/gi', 'DENIE', 'GONZAGA', 'CELESTIAL', NULL, NULL, NULL, NULL, '1', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:57', '0'),
('262', '2026140961', '$2y$10$hQNs4zCROu5MVQOwPYrSH.htYNN.vn4iegMRD.A3n9HX0.ZWyS2Tm', 'CAYZER', 'BESARIO', 'MONDIA', NULL, NULL, NULL, NULL, '1', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:57', '0'),
('263', '2026140967', '$2y$10$5hKf4QTSel0fW22MSvpauu0oOGrRvemjPCwYIDT.tF46fh3IHSViW', 'HANNAH GRACE', 'FLORES', 'JERUTA', NULL, NULL, NULL, NULL, '1', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:57', '0'),
('264', '2026141754', '$2y$10$Lhf.snDR.V3OJsWpcGHA1.m6qGTxdzZoF1Pc3TXskmHoYochTK/9u', 'JOENAS', 'JADELEZA', 'PANGCOBELA', NULL, NULL, NULL, NULL, '1', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:57', '0'),
('265', '2026142269', '$2y$10$1ziWAD302hYZeSIEp4RqRum5dnAVfkp9RJ9wM.qkl.5moGFfhptAO', 'KENNETH', 'CAJURAO', 'CAJUMBAN', NULL, NULL, NULL, NULL, '1', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:58', '0'),
('266', '2026142686', '$2y$10$GtGbH3m75j2SeeC0w5A2..bpUq9vOShY4aH6ielTPKCcmPSQBWKsy', 'BEN KAIZER', 'GALAS', 'ILUSTRAD', NULL, NULL, NULL, NULL, '1', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:58', '0'),
('267', '2026140190', '$2y$10$Ib3oPVt3zFpAnfpLipoPNe4F7ntGFkEqd9q30Y6PdsRbapeFpk1y6', 'JETRO', 'PLATEROS', 'MERCADER', NULL, NULL, NULL, NULL, '1', 'A', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:58', '0'),
('268', '2026142529', '$2y$10$WgYpHINKIFyzVsZAPhnhsOAW1M/KvSiPYrwY4i..r8aGUvCNEQ8Ui', 'WALTER JR.', 'PACHECO', 'LAGANSOA', NULL, NULL, NULL, NULL, '1', 'B', 'IS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:10:58', '0'),
('269', 'p005', '$2y$10$b7WzZWQQZWB/IF2vrGC6VONgD7RKSXg4hGzoA5eM3yl8R5X4.cIwy', 'ALBERTO', 'TUNA', 'ALVAREZ', '', '09466051194', 'XXX, BRGY. POBLACION, BAGO CITY', 'MALE', '0', '', '', '', NULL, '1775638646', 'TEACHER', '1', '2026-09-10 09:18:23', NULL, NULL, '1b114e174dfd650c49ee9466fb53c8fc03af86f324cc30370014431da0c5c602', '2026-09-10 09:17:58', '0'),
('270', 'p008', '$2y$10$Rj0JN3kuLU2wg1YB2Aw.A.BX5i3C24YgesPOwE5b3T5nhHlRAW8pC', NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, 'TEACHER', '1', '2026-09-10 09:13:25', NULL, NULL, '9909637d61473cf0594797ab33f0e0e5ba5cb7501f0ba5d05b2d56b7dd80f6d7', '2026-09-10 09:12:48', '0'),
('271', '2026132630', '$2y$10$0DUAhnn93WAHeyW9H.A0cehQ3rAqKk3IKpxV6zki.1fEPRS5luPDq', 'FAITH RODELYN', 'LAGUNDAY', 'MONTAÑO', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:49', '0'),
('272', '2026132972', '$2y$10$N9MxqsKH/ZPkoszP6BWrSOQqBcJf3oue2n94Nk11J4TUdgPZ1kIU.', 'DIVINE GRACE', 'PONTE', 'PANGAROTAN', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:49', '0'),
('273', '2026133207', '$2y$10$BdauPLlGP7Wyn1QsGxlCzejf6OpANxmpvdkianmqqku3yPG.bMy6O', 'JEMIMA', '', 'TEMBREVILLA', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:49', '0'),
('274', '2026133286', '$2y$10$SD2b3bzbgNrTOl1AUtNyf.OHr2WdAnSCEL1KPAv1QZ6bq636iB8SC', 'ELISA MAE', 'PEPITO', 'CANILLO', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:49', '0'),
('275', '2026133314', '$2y$10$E0VSuDkHzEAkEkhzo0yxQuP8lLLSpxf/Y9D49JKKXCS1kaDCR50f2', 'HELARY JANE', 'BATOY', 'MATI-ONG', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:49', '0'),
('276', '2026133592', '$2y$10$cCPtJMN3azFBnSZnD3cNhuVo2jizjQzutpE5uRfDwHmnGSGidT0tq', 'RUZHELL JOHN', 'MAGQUILAT', 'GOPITEO', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:49', '0'),
('277', '2026133691', '$2y$10$B6.CSAClewJBJmGzOmRPcuFdSgftGnr3ZH1l./njDQN32XinfrU5.', 'CHARLYN', 'REMOTIN', 'DOMINGUEZ', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:49', '0'),
('278', '2026133928', '$2y$10$aHyyFGCQd8V1kuNqZW3i5OTZTxxqH8sshPDqraMh6irX6i/dwwXki', 'JOHN CHRIS', 'FRANCISCO', 'VALENZUELA', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:50', '0'),
('279', '2026134289', '$2y$10$Kmq3xlVmsY8Kk5ObfnJ9XeVqkbWzbZoHkXUTFYMr28hzoyhJyP6Fa', 'JOHN PAUL', 'PATRICIO', 'SIAN', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:50', '0'),
('280', '2026134373', '$2y$10$ZWRHQy1IepYHKkdQwrmiWOQWz.Dn2zoMAYWRiRJDaN6qH8I2pr12e', 'ANGEL', 'ALBERIO', 'MEÑOSA', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:50', '0'),
('281', '2026135010', '$2y$10$NzP9vwBU2DchBc6xjOob2e4MdN5U0AygDjbmHKuzcX7ORlBDBAIhe', 'CHIELA MARIE', 'CIASICO', 'JAMELANO', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:50', '0'),
('282', '2026135266', '$2y$10$Tnze9nSSZACDcEMYINRi2.jKRnlbS75d.SYJc7hBIuyyr5V8.KP/e', 'CHRISTIN MAE', 'MEDEZ', 'MORALES', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:50', '0'),
('283', '2026136056', '$2y$10$JE/VdaRFsICjDYUq8dV6c.WFDwv9XPxoKZrtJbaMR3LMhpzp3p8za', 'ANGEL', 'MATINONG', 'CORNEL', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:50', '0'),
('284', '2026136066', '$2y$10$5JcLi3UWj2M1cBOznZ8Rn.xkPhhs1ZAUlFIX7RXAe964NiNkgjQnm', 'CLARENCE BRY', 'LINCO', 'ROMAY', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:50', '0'),
('285', '2026136165', '$2y$10$u.KwMM7.s3WX.mDXnBs8uOC5I1zepYncaQClkZV1UlHNbEIO.4/OG', 'GIANA JOY', 'PEROCHO', 'CHUA', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:50', '0'),
('286', '2026136202', '$2y$10$6CFdDj5A.TKjGhjfDlyPH.nxMYVdXL54X2bNf48s8Vnj7L7oTgcWW', 'AEROL', 'ARANAS', 'SAMANTE', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:50', '0'),
('287', '2026136373', '$2y$10$.PMWOzlYWOc.5evvZgiwqe7qhcHdXpHQXHPweTTPcg0biWim8H99q', 'ABREYLA', 'PAVA', 'SALMO', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:50', '0'),
('288', '2026136443', '$2y$10$l/TOhisFwBEWa9xoVWgNc.siWuELXHBa.91CzMTG6KsGEWplI8D16', 'RONALD GABRIEL', 'DELOS SANTOS', 'INFANTE', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:50', '0'),
('289', '2026137030', '$2y$10$stjsO68phABZe4v8Ptnx8uziU.Klksx0uaEpsyXFjFvws0Skq5Atm', 'AIRA MAE', 'LANDA', 'DUMARO', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:50', '0'),
('290', '2026137963', '$2y$10$SEj2sg7vQmRP.0yo6EwpGeAMFk0419j1M14Y3U38aMS7ldBBN9Beu', 'KIAN', 'CENTINO', 'LACHICA', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:51', '0'),
('291', '2026138182', '$2y$10$OSiNXYo0m0f69qQz0VZ6oueNujCXWR.1sV5MZNVXbDD/b6iMcuoaa', 'JOHN JETHRO', 'CAJILO', 'SALVADOR', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:51', '0'),
('292', '2026138240', '$2y$10$zKsSN4q8.5C70uJn/zpbG.8yJnKCmfHyFnOwV4aw.3mKFFohB4sy6', 'DELRY MAE', 'RIO', 'ARMONIO', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:51', '0'),
('293', '2026138334', '$2y$10$vqT5pHqFTl5nzwTV5re5w.gshb7kAOLkcTvvd7T2bOSWv5Nneau0C', 'GAYZEL MARIE', 'M.', 'TIGLEY', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:51', '0'),
('294', '2026138437', '$2y$10$DQmGhmNhw9tAVyQt/iHFb.M0WcpCY2IcWsEJH2fJpFCDfmQE2NYaS', 'KENNETH', 'NAVIA', 'DAVID', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:51', '0'),
('295', '2026138945', '$2y$10$BVhEh1GZdWQXXmrwX8M5/eF/mWCzucWBgM3V.GuM2LlLd1MFy7Wuq', 'YANNA KAMIELLE', 'ALBADA', 'FLORES', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:51', '0'),
('296', '2026139089', '$2y$10$G37c9P7EkX2MF6XKBQF1D.hQEObhPNXM.Rot/PONYiTqHwuGQHUGu', 'TRISHA', 'HULLEZA', 'MONTAÑEZ', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:51', '0'),
('297', '2026139733', '$2y$10$R5UBKeaWk4hX6qZ4JjQTC.L51mEwMTgqVV5heEP0L.It0cKz4BWpC', 'MANDIE JR.', 'MAHILUM', 'ODRADA', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:51', '0'),
('298', '2026139863', '$2y$10$ujvbWsWValPNz9aJlPcwOOm/G7OJGr1RWOdTUMI9WPamxrMTEguNu', 'REYNALDO JR.', 'ESTELLOSO', 'VILLAFLORES,', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:51', '0'),
('299', '2026140071', '$2y$10$t6.DL8TRtEDe7c0R53sdIuypRjT24eLMiAdahyOwd55ZWsAAU9jiC', 'DENNIS JR.', 'TUPAL', 'SANCHO', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:51', '0'),
('300', '2026140612', '$2y$10$oBiLIV7mr2iWMOHHfcW8sOAGvEB0J2gj8NIvgtAxPoTNr7scntu0S', 'MARIEL', 'LEONES', 'JAVIER', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:51', '0');
INSERT INTO `users` (`id`, `user_code`, `password_hash`, `first_name`, `middle_name`, `last_name`, `email_address`, `cp_number`, `address`, `gender`, `year_level`, `section`, `program_code`, `program_description`, `department`, `rfid`, `user_group`, `is_active`, `last_login`, `graduated_at`, `user_status`, `session_token`, `api_cached_at`, `admin_override`) VALUES
('301', '2026140619', '$2y$10$zqbQhdCL..43sf0Tv5T1iuDoEQF8taLem8KXP56McyuvlOlm6wJn6', 'KENT LORENZ', 'VILLAGRACIA', 'MAGALLANES', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:52', '0'),
('302', '2026141073', '$2y$10$11r1v30GxUdCuWqbb1WxMe3uR6gg65rVHrjC8LzAnCTx5427l5p0y', 'JULIUS', 'CORDOVA', 'DELOTINA', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:52', '0'),
('303', '2026141084', '$2y$10$l/7POBPTu/Pgxu8sV.PUQOXtK4V2Wz6VMjIOlx1smJ6aaBLO3BlM.', 'RICO', 'DEPALOBOS', 'GALOMALIM', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:52', '0'),
('304', '2026141101', '$2y$10$N.izr338ijyeLdSn7wek1OKVxXKHcaJMei1Gw3pIqbnCAmXzaTQbm', 'LIYAN MARTEA', 'MURILLO', 'SUNGA', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:52', '0'),
('305', '2026141427', '$2y$10$XGCY/t0u7M0xwtLyT4CIS.5qAPYJzo9jdVzjQ4pR0O3Yk1pFqls9O', 'DAVEN', 'EDLAO', 'MANGA', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:52', '0'),
('306', '2026141776', '$2y$10$BtEvTFaXbhjUL/FlBYt2MuvXzd5RdCwf2zEEUg3R9X5nM5dPSQ1W6', 'HEROE', 'SALDUA', 'HENGOYON', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:52', '0'),
('307', '2026141817', '$2y$10$pwBueRtVNOe5tPPxDO2YB.vRmsvViaEFfsiVVvFSe4l501rad0boS', 'KIMBERLY', 'CAPATAR', 'FERRER', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:52', '0'),
('308', '2026142088', '$2y$10$kpriR4JyjolgcIzSvwzFMORLlScF6Nf6LB443w.Ar78LG2uD2Te5m', 'WELLA', 'LACHICA', 'PASCUA', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:52', '0'),
('309', '2026142253', '$2y$10$H2cBtCbuFMaUVJSqatvGkeLJ6Zqm5lZL9Rzrv82IlfRXNfpnYkZgy', 'AXEL JOSH', 'GLORIA', 'CASIPONG', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:52', '0'),
('310', '2026142533', '$2y$10$8Y7tNTg6kxmFwqU6DLPg/upvDJIyCCt.zyIbl2qIbs1t6pO66bgf6', 'JOAN', 'FUNA', 'SALO', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:52', '0'),
('311', '2026132632', '$2y$10$qDBOPIt.LbVo6MMI0n3LueEaE74fPEm6/k0qy4JKBzmPw0mPZUjLm', 'SAION GRACE', '', 'PUDADERA', NULL, NULL, NULL, NULL, '1', 'C', 'BPED', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:52', '0'),
('312', '2026132665', '$2y$10$bEMgL/CYlKxX4VWHf6IzMewfUCo544Plx6xOoikKEnrqLDdBXT9N.', 'FLORENCE', 'PALIN', 'RODRIGUEZ', NULL, NULL, NULL, NULL, '1', 'C', 'BPED', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:53', '0'),
('313', '2026132723', '$2y$10$AvUqMB/jKym4Fd34SBCwRO4yJTCA13vK9qOxlmNe0p1c65Xu04l2y', 'NASH AIRAN', 'J', 'TIMTIM', NULL, NULL, NULL, NULL, '1', 'C', 'BPED', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:53', '0'),
('314', '2026132733', '$2y$10$saL34RobScoSl49rLFKIluQ46/GTrXMHkbgjfL8.bcOqdocvpTTyW', 'EMILY', 'BLANCA', 'CLARK', NULL, NULL, NULL, NULL, '1', 'C', 'BPED', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:53', '0'),
('315', '2026133031', '$2y$10$QdO.2hduxB/4VhlTO0RDn.DwUZ6JJ04VqSngwolv6yCiYL9G3lVeW', 'JONABELLE', 'RAMOS', 'PRIOLO', NULL, NULL, NULL, NULL, '1', 'C', 'BPED', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:53', '0'),
('316', '2026133083', '$2y$10$GKWjtfHcicaqlCJ4foqqoutxyKtvWBo8th1Fgqms0iRSInhHJ9.QC', 'DIVINE CYRA', 'PALOMO', 'RADA', NULL, NULL, NULL, NULL, '1', 'C', 'BPED', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:53', '0'),
('317', '2026133324', '$2y$10$/ciTqy5vXIzWYuh1qgi2EOBMhqVDcaXx6GcG8XUm4uZ6TrtiRo1Ly', 'GRETHEL FAITH', 'VILLAFLOR', 'PALACIOS', NULL, NULL, NULL, NULL, '1', 'C', 'BPED', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:53', '0'),
('318', '2026133524', '$2y$10$CMtcQPlT92N3OfaBUtCy8.D6rvGuuJn4BxZVjtzHcIIWFWvUB.oDK', 'CHRIS MAE', 'SAN-ORIL', 'SALGADO', NULL, NULL, NULL, NULL, '1', 'C', 'BPED', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:53', '0'),
('319', '2026133618', '$2y$10$Ir.0Wzfl0n.oX8fErPYljO0rloRJJl3wDKiE4MiyhYhwtgVn.tE0u', 'EDRIAN', 'LLENA', 'SUMIDO', NULL, NULL, NULL, NULL, '1', 'C', 'BPED', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:53', '0'),
('320', '2026133843', '$2y$10$J4CL4q0.iYfOd75KoaugcuUbQKP/I7dlQ..Y5K7vk2Z2UX0WiZ84i', 'MICHAEL JR', 'GELLADUGA', 'SENDON', NULL, NULL, NULL, NULL, '1', 'C', 'BPED', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:53', '0'),
('321', '2026133979', '$2y$10$hd8wOYHz4kclOkwJDVBxoOsGptMW1tKQxEKFMxRRyPbU5rLH52E2G', 'JUSTINE JAY', 'CARO', 'PRADO', NULL, NULL, NULL, NULL, '1', 'C', 'BPED', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:54', '0'),
('322', '2026134361', '$2y$10$eX9X7E45Awvpxc7ChkHb9.48YyO5gmevbLwRb3Lvtx166SWtOqHDG', 'ROSARIO ANNE', 'PADILLA', 'ROMAY', NULL, NULL, NULL, NULL, '1', 'C', 'BPED', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:54', '0'),
('323', '2026134605', '$2y$10$7pvYhlKkjuxswtYijbDNle6NswSxgtxhQzUzUSzouYPdd/CToplMy', 'ANGEL', 'TRAYCO', 'VALENCIA', NULL, NULL, NULL, NULL, '1', 'C', 'BPED', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:54', '0'),
('324', '2026134697', '$2y$10$Y1SH2mQ8olOODEC3VPCiQuKHB74QESkt97jBE4yt5dKOIqke/x76u', 'BIANCHEE ESTELIE', 'GAYAGAS', 'TOLMO', NULL, NULL, NULL, NULL, '1', 'C', 'BPED', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:54', '0'),
('325', '2026134723', '$2y$10$xjYM/xi4r.bOF7hxGMb6w.btctwhDY8I6L8GCTX9BjTqyaI9IKwb.', 'ARLEN GRACE', 'UBARRA', 'PESQUERA', NULL, NULL, NULL, NULL, '1', 'C', 'BPED', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:54', '0'),
('326', '2026134798', '$2y$10$tgjU50oIu.wtPpUH3sLO0.iv7NCb1gfpYoZk//klr1zTPsKfIHBCm', 'RONALD JR.', 'MAHILUM', 'UNTAL', NULL, NULL, NULL, NULL, '1', 'C', 'BPED', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:54', '0'),
('327', '2026134844', '$2y$10$OHOO3iQ5ArH/ldTNdFojnOFR2RKqR/f.BkIEqOG3VzG2wxRp627o6', 'LORIE', 'L', 'VILLANUEVA', NULL, NULL, NULL, NULL, '1', 'C', 'BPED', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:54', '0'),
('328', '2026134861', '$2y$10$qKNzvbfRnUgR5Y2it2SuA.75.3zLN.pbkmlgV7qWZ41N1/GSv27X6', 'RAMON', 'VILLARCAMPO', 'VILLASTER', NULL, NULL, NULL, NULL, '1', 'C', 'BPED', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:54', '0'),
('329', '2026135364', '$2y$10$lcxLVlU8S1NF4W.u1Go2/uEfp0ChhLEMCc0VxLADyK15xDP8N0kIi', 'JOHN RAFAELLE', 'R', 'MAGTAHAS', NULL, NULL, NULL, NULL, '1', 'C', 'BPED', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:54', '0'),
('330', '2026135450', '$2y$10$gZ.UksZxqAYOe5/nmw.c4.G5Az489nxd78KBJ8lZlKiY/x6ir/F3i', 'RYNA', 'SUANQUE', 'VILLAESTER', NULL, NULL, NULL, NULL, '1', 'C', 'BPED', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:54', '0'),
('331', '2026135480', '$2y$10$PA4pyP8tzo/0xhYRDRzEmO5/DFFllfV8JsJAatkV7BJp0lWK5dvRG', 'ZAM JAY', 'TIZON', 'PRIOLO', NULL, NULL, NULL, NULL, '1', 'C', 'BPED', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:54', '0'),
('332', '2026135485', '$2y$10$pkE5aHWdaQQKjCg59zwzOutkpbgiVuEykbdNzEOW99LO6.TOmvkG6', 'MARY GRACE', 'DINAGA', 'TAYONGTONG', NULL, NULL, NULL, NULL, '1', 'C', 'BPED', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:54', '0'),
('333', '2026135556', '$2y$10$esEc3g4MV2tLXafjS6M39eAJ69z.UJJT.RouhbbkzugCG/nTjFkh.', 'CANDY', 'DELA CRUZ', 'TINAYA', NULL, NULL, NULL, NULL, '1', 'C', 'BPED', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:55', '0'),
('334', '2026135857', '$2y$10$u9Fvh50QUEeL/r9yE7d0zOp3pJM3V0VVoNA0VIrm4RO4IVny6lM.e', 'KYLE PATRICK', 'DIOSO', 'VILLA', NULL, NULL, NULL, NULL, '1', 'C', 'BPED', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:55', '0'),
('335', '2026136471', '$2y$10$/Y.ey9cPJrZTgrgIkFZHxOLfMRBo8s8Yfm4pcm1VJK042auT5Ne0W', 'ALEXANDER JAMES', 'BATOY', 'PEDRO', NULL, NULL, NULL, NULL, '1', 'C', 'BPED', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:55', '0'),
('336', '2026136952', '$2y$10$TUQKXygeC5am9dQjweYYLeuYB2lgii0nHN.VqgKYQUTUvjYvdy8Xm', 'RICO', 'SIASON', 'TENORIO', NULL, NULL, NULL, NULL, '1', 'C', 'BPED', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:55', '0'),
('337', '2026137086', '$2y$10$D9xE1B9fNt8CHxB7XxS7lOPym1XOrVddb6Q9Ah4f4/nMBUmh07JCu', 'MARY JANE', 'ARQUILLO', 'AGUILAR', NULL, NULL, NULL, NULL, '1', 'C', 'BPED', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:55', '0'),
('338', '2026137199', '$2y$10$/8EHzYDjZDZEMj267h1Mqu48OyULC/BmGH0.EXPFE7NqZXVleWqmm', 'JAMES', 'T', 'VERDE', NULL, NULL, NULL, NULL, '1', 'C', 'BPED', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:55', '0'),
('339', '2026137257', '$2y$10$vwQudcWpPk7bzEvaVwA.4ebrcs/bbzpSNPi/L/ndfKWCF5sFHpj4q', 'VENCE CHRISTIAN BICO', 'BICO', 'TOLING', NULL, NULL, NULL, NULL, '1', 'C', 'BPED', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:55', '0'),
('340', '2026137309', '$2y$10$D4nS2O1byfkyMhHGxN28fuRzNjavZ9bU2RxHgSvGw.DL5beXBZCYm', 'MICHELLE', 'PATALITA', 'TINAYA', NULL, NULL, NULL, NULL, '1', 'C', 'BPED', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:55', '0'),
('341', '2026137524', '$2y$10$h7OnKViFOX7FHa5bfEx5BujqKoJDCW39ttH3MDtDwzsOXB2W96Ts6', 'JEN CLAUDINE', 'BASALAN', 'PURISIMA', NULL, NULL, NULL, NULL, '1', 'C', 'BPED', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:55', '0'),
('342', '2026138245', '$2y$10$v/762k2OINQmvMlccbTqOesYcxZMf4hWJO5vO0Gpq.9pcCwkLdb3K', 'JOVERLY MARIE', 'SARONA', 'PANONCILLO', NULL, NULL, NULL, NULL, '1', 'C', 'BPED', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:55', '0'),
('343', '2026138458', '$2y$10$Y99g3n43kp8lgA8B52Gf5OLkUqTurKab5e.mbxlAk7u4ytRJwZYZO', 'SHA MARIE', 'OBERIO', 'TORRES', NULL, NULL, NULL, NULL, '1', 'C', 'BPED', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:55', '0'),
('344', '2026138631', '$2y$10$JIOdHWzYu/B6mrFtggygUex.rQXD2UBc71razT39NV3KJTiBUgSUG', 'JOERGE EMMANUEL', 'CORUNA', 'VILLARUEL', NULL, NULL, NULL, NULL, '1', 'C', 'BPED', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:56', '0'),
('345', '2026139344', '$2y$10$sLEMFU17sHeatsIhhRKZ8u6.yBf0YwjYb3ijsPTJzjF99ufurUrS6', 'THERESE', 'DEQUIÑA', 'SEMILLANO', NULL, NULL, NULL, NULL, '1', 'C', 'BPED', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:56', '0'),
('346', '2026139577', '$2y$10$mFnIn043jMByipM3UUs6MuK6daCIMPU6Zj2MDUF7CIFu1ylec12YC', 'JIANE ANDREY', 'CUANICO', 'CORTEJO', NULL, NULL, NULL, NULL, '1', 'C', 'BPED', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:56', '0'),
('347', '2026140636', '$2y$10$6TxPpxgDprVrOdnVhtnPZ.3Smu6pvRSGeBJYfDBgWHtC/3RP2yqf.', 'CARIN', 'BUGNA', 'VECINDARIO', NULL, NULL, NULL, NULL, '1', 'C', 'BPED', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:56', '0'),
('348', '2026142086', '$2y$10$LuILmmf8n98t0Uu4EQL68uyNBkXr//xOlBGKhXa26LYGfn5nPvTQ.', 'JOHN IRVIN', 'BERMEJO', 'SITCHON', NULL, NULL, NULL, NULL, '1', 'C', 'BPED', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:56', '0'),
('349', '2026142469', '$2y$10$/zf4hvKqWbcyY7o7U7E4ne/4cSR6wRqisjJAVroTyCR7lGtom.gNi', 'JESSA', 'GERVACIO', 'PATERNAL', NULL, NULL, NULL, NULL, '1', 'C', 'BPED', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:56', '0'),
('350', '2026132646', '$2y$10$Uo8dwPxUJvovQYAwmzBEgeWsd/7ic2IzbtC3eSf6FLyMZtILx4nKO', 'MICHAELLA NICOLE', 'VENTURA', 'ARIAZA', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:56', '0');
INSERT INTO `users` (`id`, `user_code`, `password_hash`, `first_name`, `middle_name`, `last_name`, `email_address`, `cp_number`, `address`, `gender`, `year_level`, `section`, `program_code`, `program_description`, `department`, `rfid`, `user_group`, `is_active`, `last_login`, `graduated_at`, `user_status`, `session_token`, `api_cached_at`, `admin_override`) VALUES
('351', '2026132703', '$2y$10$5aya4uHzmlP4NzvyrGK5NO6f97qEQKwhHa2yqZ2ENTHhuL8EmwPea', 'HARIANNE ELISE', 'HERNAEZ', 'ARABIA', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:56', '0'),
('352', '2026132784', '$2y$10$eXFO69d8tgTUEWIxJOihE.t.GxCTDiMgld.MlYk39EXRtRybmb6Xa', 'DANICA', 'FLORALDE', 'SAQUITAL', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:56', '0'),
('353', '2026132953', '$2y$10$ako7on78NFjQIlnoAlQ3T.F6ys6rYEIj/zoKeqC/mfuaZAPPo1w3y', 'MARICAR', 'JALANDONI', 'DELA RAMOS', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:56', '0'),
('354', '2026133218', '$2y$10$x0hdQmjj.Wcnfmf2tCrJfOMu0tcO9kBGOffoacie87hq.7TG29a1u', 'KYLA', 'VASQUEZ', 'MAHINAY', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:56', '0'),
('355', '2026133252', '$2y$10$PdHtmFwAZUBWBR7/GS.YtOEcQk5Z1vvpZMuQpa.MxDNjoI4zmAY1e', 'KIRT JOHN', 'SEPE', 'ESPAÑOLA', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:57', '0'),
('356', '2026133642', '$2y$10$9Z7HPbEKrZa9NbWTq8zs9O9dVSe9pOOntn2LPD/pMIyUQFxqqgZJC', 'ALMAIRE SHANE', 'BERMUDEZ', 'FERNANDEZ', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:57', '0'),
('357', '2026133769', '$2y$10$Qdrr04PfezNUQlwBHluwGuCE/LEzb7aN0YyPUR0CzC3zl24UAwxLy', 'MA.CAROL', 'ARAGON', 'BILLONES', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:57', '0'),
('358', '2026133955', '$2y$10$QRWpUs7aDzZPxB38Z6TCYeWS3ytj5FogbQLulttx4N/r.3Q420spW', 'NHEL GRACE', 'LABIAGA', 'GENTELIZO', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:57', '0'),
('359', '2026134210', '$2y$10$/0cZl/qbalYJWcPkZW/L9e6sHb5tLF6YOL8a4yfEltJK24h5LJ.x6', 'JANICE', 'CANDELARIO', 'GUMATA', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:57', '0'),
('360', '2026134286', '$2y$10$rElcJACRIbsDye7rYLqWO..LYoUFFiq6.sJ1rq9gH874tPuKftI7S', 'CRISYA ANN', 'ALVAREZ', 'MARCIANO', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:57', '0'),
('361', '2026134956', '$2y$10$A.roQoNCW8PhyNEh1StMVOrwQt.AedJqR8R9qdQWFtQIN6rtPHjJi', 'RALPH RENZYL', 'MAMAR', 'GARCIA', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:57', '0'),
('362', '2026135247', '$2y$10$M/2jGanv2oVToFYKCmcHIeELv6uGzRZJDDp6Be/WVS9g9z6UK.zgG', 'CHARMEL', 'SERVANIA', 'CARBOS', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:57', '0'),
('363', '2026135276', '$2y$10$sycAV12zXhml/kcqBViJdOJMticArFwkHxAncmVi.3mb35hJPP2z.', 'DRENNIE', 'GUARDAPEZ', 'LUCASAN', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:58', '0'),
('364', '2026135460', '$2y$10$y/G19J7psy7nq5fLJGBKQuOl.qwO.0/bo/ltrLNTXsfno/xZuft2m', 'ASHLEY NICOLE', 'BELNAS', 'TANCIANO', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:58', '0'),
('365', '2026135530', '$2y$10$jf/Zvu6ppjFgIDTM8eqCfek7t7N7mBHpJ/WbG5W1FUcLfs6ny501u', 'KYLE ALLEN JACOB', 'MACASALONG', 'ANACLETO', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:58', '0'),
('366', '2026135640', '$2y$10$eez/ieIypV5L4sXa5JddrO2FpIeA4wEBbGPjTfFg6fAGmI2/W3JQy', 'JOHN KENNETH', 'JUANILLO', 'BATAC', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:58', '0'),
('367', '2026135756', '$2y$10$QG3HBojrByzd/k8bDC5lxO5ZBwaCwr8ayCCnGiCnkNsXDcMnH7yX6', 'KYLA', 'JAVIERO', 'MELOS', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:58', '0'),
('368', '2026135885', '$2y$10$dRBsrG4XTd2DY5cwmA04LuDauUh/UQjUW28CPwLBvSgKfg6ZkjgZy', 'ALVIN', 'LEONIDAS', 'APOSTOL', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:58', '0'),
('369', '2026135978', '$2y$10$mtS57yuOyeDauwoEtv0x8Os2aemOx6gMh.e1Qdn5pg6viTakoWU.O', 'KAIZER', 'BANTILAN', 'MALAYANG', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:58', '0'),
('370', '2026136036', '$2y$10$WSxJjC6MH2lxm5ZgdC0ULOwh.J1JFBtu5qSiwxwmMUVRJoMy5wUuS', 'JASMINE', 'COLETA', 'GALENO', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:58', '0'),
('371', '2026136239', '$2y$10$mPwpeG2A9c9sgUV7iZmFUe0v5PkTOyg0PDrUJlgK9JJduqnlDvRuK', 'JANELA TISHA', 'ARGUELLES', 'ALINGALAN', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:58', '0'),
('372', '2026136298', '$2y$10$..LpfEeCRhOr/zKK0b5nGOza6bywN5E9qHc//kkabRXfZy7L0O0bW', 'KRISTINA ANNA MARIE', 'LORETO', 'UGAL', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:58', '0'),
('373', '2026136439', '$2y$10$Uz7TeLrTuqq2p9c4V7l9iecwXv655IDJ92KKw/bU63VMmX19Tt2i.', 'ANNA MAE', 'JERONILLA', 'VARONA', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:59', '0'),
('374', '2026136821', '$2y$10$..Kbe2rM4ebxjHc/H6eDI.BsbMAWx.k9vMiuF5U1g6eqe6PwIBEMi', 'VINZ EDWARD', 'SEBUA', 'MAQUITE', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:59', '0'),
('375', '2026137100', '$2y$10$PJsbn6qZRyhV0O7ISAMVoeLA7mGH7f98PH87oPaBBZ8ZmV6kCFM4.', 'JONELLA MAY', 'SANGRIA', 'DELFIN', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:59', '0'),
('376', '2026137761', '$2y$10$piWTbalZySi1ZJ9BIsciU.io45.orCGvtcTRN6GgSi8WL9VJ0EeMO', 'TRACY', 'GEAGA', 'TABAOSUARES', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:59', '0'),
('377', '2026137765', '$2y$10$6X6BQ5PsbZmTz8bKctM5me.m2WxhOueoXp2VuFRHMjoxAJTvqUfK.', 'ARIANNE', 'MACAWILI', 'GALON', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:59', '0'),
('378', '2026137815', '$2y$10$P4rVh.ggTQdXVTJ0jBLIfuH7aZqrxXoDTLEUq2ExtURZ9enR8vXie', 'FAITH', 'SANTISO', 'ALINGALAN', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:59', '0'),
('379', '2026137870', '$2y$10$yrLInA3aRDplMxqv/o9ERen51mWnerx.fj3KWcVP06ZfjBYLaMK9i', 'LOURAINE THERESE MARIE', 'MOPADA', 'CAPITANIA', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:12:59', '0'),
('380', '2026137974', '$2y$10$0uOh3h8UsgbogSeSkFHN2OkRaIoBOwWNa5c6HIPMuhWX0RUZL754W', 'JHANREI KLYDE', 'CONCEPCION', 'QUINTO', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:00', '0'),
('381', '2026138188', '$2y$10$aaZi7TdXQ8hxHOF12JN5vuaOCvqplBKVti6h8kpUHjC4gYw3IfxE2', 'ANJELYN', 'FAUSTO', 'BUEROM', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:00', '0'),
('382', '2026138376', '$2y$10$WLyOn/LRnCzf9dXcM9zW7uuCN1XvVxd0N3z7ilFOY7fWS898OhK96', 'JARMAIN', 'VALDEZ', 'SAN JUAN', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:00', '0'),
('383', '2026138450', '$2y$10$LZE2O5vzATPmKgXMTneFjOlE5WZgVVRtyRQQAqbbomzmRc0C7R5n6', 'ANGELO', 'BARGAMENTO', 'REDISON', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:00', '0'),
('384', '2026138455', '$2y$10$LVZduxHsJFz/hPl/8y9zEeA8T8TA27x/wgI9.9S01McIZKOTuxlQi', 'SHAYNE', 'SANTERO', 'VILLANUEVA', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:00', '0'),
('385', '2026138757', '$2y$10$eLiIXJmOZGN03hdc14NLeeJ/mKgYRMp49WyqTugZAwSgzFIxP8Kui', 'JISA MAE', 'LARA', 'HULLEZA', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:00', '0'),
('386', '2026139000', '$2y$10$pepXLMiWtfR599eAmKI8iu2k5hbpex/FNhCqtA9oIBi8hOSRQbzEO', 'JOSE JELLY', 'APOSTOL', 'PANTA', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:00', '0'),
('387', '2026139942', '$2y$10$QAIcORgYx4GXrEGd/nqeU.5ol0vQv0AYies9Pa2sVH3K7H0Ivx/Ge', 'JOHN ORL', 'SALAVER', 'JANDI', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:00', '0'),
('388', '2026140805', '$2y$10$fNbfqD79xv4JUsLYqqhsC.gDw.TYXrPPzhj6Ua9hWTg01PkKobzjO', 'LYRA RHYANNE', 'BARIOGA', 'HISONA', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:01', '0'),
('389', '2026142120', '$2y$10$nYBPuIXsPrwicvzIsQjPkuwP.rDRCm28/92qINEJ5adzFcc6nhiWq', 'KAYRA', 'TINAYA', 'GAN', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDMATH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:01', '0'),
('390', '2026132738', '$2y$10$jtx.L5VhYog.3eHGkWl7.OTSJx9eq0Nidv1GNGyfG65PQJHDn/Zga', 'GWYNETH', 'GAN', 'VALENZUELA', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:01', '0'),
('391', '2026132745', '$2y$10$lIFFExRtYdZPIbv4o0lVUeMkEfYUpEhjIauoKwpLCpwBPpUF0ZocC', 'HANNAH PEARL', 'ZAPATA', 'AMARANTE', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:01', '0'),
('392', '2026132769', '$2y$10$ZcxIEG0NI3MYLWwAnNgtOe6LyGziPaKDYifCqpxL/0oCkadiKO9tu', 'FRANCINE MAE', 'DELEJERO', 'FAMOSO', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:01', '0'),
('393', '2026133136', '$2y$10$kzNoKW2T0kwGDnyJeqpEtOBBAIh/H4fqU.Sqdt0R28fjdM4P1JxBW', 'DALIE', 'ROJO', 'NABALLASCA', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:01', '0'),
('394', '2026133189', '$2y$10$RkHXLqJfusWrgSF6RLcoB.IwNr2BalOc0GHvujfW1WjRLnNGwihKG', 'ANGELIQUE GRACE', 'GA', 'BATILES', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:01', '0'),
('395', '2026133205', '$2y$10$Ddo8D0lzKkkvZ4rGKky6S.G64EyZid8PlSwx41ySBCMTZIfQeudZ.', 'AIRENE', 'ODANI', 'PERDEGUIN', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:01', '0'),
('396', '2026133233', '$2y$10$fJvIUrfhss/umhR4NxWkBuvrsLATp7lx0RVzNQzAAN5ZHInUfPnaK', 'MARY DIVINE', 'GALLO', 'BRUCE', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:02', '0'),
('397', '2026133283', '$2y$10$p7HRwTztFVwRUuTfRQXtWeTAk8Qlr6G9eE9fcYAMJBodHFOLp618S', 'ALTHEA', 'SANTILLAN', 'ALINCO', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:02', '0'),
('398', '2026133610', '$2y$10$wgm/30UTiyx9Nq.W0xIV1OpxKYi/TMSQ7Vcywiyk60xYKui8IljGq', 'PIA MARIE', 'TEMBREVILLA', 'ABAGON', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:02', '0'),
('399', '2026133764', '$2y$10$aLaWNhmepttnxoerdCORCujF3IDwVzkoKYQAl6mMgleN73a/98pp6', 'JULIE ANN', 'TABOL', 'AGUILAR', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:02', '0'),
('400', '2026133801', '$2y$10$32l0lgDTGVgfFDEth8wc2usl07sDG7.hJ.3vek4/dRpPj8KNMO4HS', 'PAULINE JOY', 'TORNO', 'SIAN', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:02', '0');
INSERT INTO `users` (`id`, `user_code`, `password_hash`, `first_name`, `middle_name`, `last_name`, `email_address`, `cp_number`, `address`, `gender`, `year_level`, `section`, `program_code`, `program_description`, `department`, `rfid`, `user_group`, `is_active`, `last_login`, `graduated_at`, `user_status`, `session_token`, `api_cached_at`, `admin_override`) VALUES
('401', '2026133915', '$2y$10$aUmoXlvisuXw7uGYRv1oGu1L6Q7Qg8xPTof0XGIaQwnDiax/latiC', 'ORLANDO', 'PANGCOBILA', 'PANGCOBILA JR', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:02', '0'),
('402', '2026133929', '$2y$10$M2ZqKDjINDGzgdbBkDOYeur8AtKSXOndoySM4Pm4oJtQXJSzlpeGy', 'JUSTINE', 'ABELLA', 'MAGBANUA', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:02', '0'),
('403', '2026133990', '$2y$10$QHscSM9fXUwybI.6TDXUuu8PBOuSAbxz60WoTFdyteoz9LBjZoNU6', 'JEDEN', 'SUSANA', 'BILLONES', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:02', '0'),
('404', '2026134306', '$2y$10$/R/bOfrbphkcM09UcQafp.L1obQPAWl2bkEvaseiOzWaEjQaWTAVa', 'MACEY', 'MATILLANO', 'PADILLA', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:02', '0'),
('405', '2026134314', '$2y$10$YaTpKIDM2zqse4eSfUCIIuMbk4ag7tp26v34ew9X70NLomzwjLDEu', 'ELA MARIE', 'TREVELES', 'DELLERO', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:03', '0'),
('406', '2026134328', '$2y$10$VkxBhJIfchuAT3.618DlgOJpyileEaEgRk0yN9OekNZqrduiBGY/O', 'JELLIE', 'RIVERA', 'PELLEJO', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:03', '0'),
('407', '2026134377', '$2y$10$N0OlGOipzlXaGadgz2k5POeLeqn1OZ5WhW07i.Rru3BTiQOWDbyR2', 'SOPHIA CASSANDRA', 'BANARES', 'TAROBALLES', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:03', '0'),
('408', '2026134568', '$2y$10$55/2VbCw/k5D6fNIzxtrhuwU42KXoW94aq8jpWrbc8hR90/c/iy62', 'ROSELYN', 'SALAZAR', 'ASPAN', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:03', '0'),
('409', '2026134731', '$2y$10$52JJFkn7UyenP/5LRmrRjuKC7X5d5yF3jfZoALCk2Bpxho6mZxdXa', 'JOHN LESTER', 'BUENAFE', 'AMARANTE', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:03', '0'),
('410', '2026134763', '$2y$10$p76T3KbhJzTP6ZGv9//ay.bXVTiUemll51FmNQfZnYapvplVvMfiK', 'NEPLUS YELLAINE', 'SALIDIO', 'DE LOS REYES', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:03', '0'),
('411', '2026135018', '$2y$10$cncXCzPQyN9qDV4XwyWg3ucaT06DUZISrGN.AOS7qnrZtrtaopMWC', 'MARIANELLE', 'ALVAREZ', 'MAQUIRANG', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:03', '0'),
('412', '2026135030', '$2y$10$/yHWKEP6I6d2N0bg3wwr2eJiHmX0aHsNeGDljsaYamMJp26N3Amq.', 'KARLA KLEIRE', 'SISON', 'TOYTOY', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:03', '0'),
('413', '2026135059', '$2y$10$zcBskLWOBnKTB8aA/Mvfbu60MwlQWNNUmeZjOaMsZ7ZrF4TuHHOLm', 'BOBET JR.', 'SUSTENTO', 'BANGCAYA', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:03', '0'),
('414', '2026135071', '$2y$10$MQv8ci9KsSeJtkGtR96RC.6Rw/1WbhA16xmSXhZ50RTOu1AiQvCNO', 'JYAN PATRICK', 'PARREÑO', 'BLANCE', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:04', '0'),
('415', '2026135120', '$2y$10$3t2IJrL2ilstIkUdUpxXLeTaz9iBoapKZFkHMeW0X19FZbWpXO0Cu', 'HANNA KATRINA', 'REQUETA', 'ALMANZOR', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:04', '0'),
('416', '2026135588', '$2y$10$c.ua9Ig6zy3Fv5f6/2SgaeKHhnSLLLQNYBqL8wy0VMoBbMtl0YlUq', 'KAIZA', 'ESPINOSA', 'CONDEZ', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:04', '0'),
('417', '2026135845', '$2y$10$Imrmy1McaQgZxur66IR.herZnLzBOthrOZGiCcCDT4zXA8nw87mxC', 'HAZEL', 'SEBUA', 'CAÑO', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:04', '0'),
('418', '2026135988', '$2y$10$K2Zs/fLPey1MqCYrNn0vUOV4tvmpHOIrDxfkpyFrJCl6NT4wmsVzG', 'JHUEN MICHAEL', 'APUHIN', 'MARIPOSA', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:04', '0'),
('419', '2026136045', '$2y$10$Oy9gs2dSesWJSC4M4Csq3O2G1LlUcHenXBN.eShiDTRuSNUBvd7Y.', 'DONNALI', 'ENCA', 'PASILAN', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:04', '0'),
('420', '2026136957', '$2y$10$38Hv5/bvhUZqfzJ9MzIYw.1qDbm1RuCPXCp6w9UKEMqCkwJtUpTqe', 'KEZIAH JELEEN', 'TAHUM', 'HERRERA', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:04', '0'),
('421', '2026137093', '$2y$10$GmpFI/X5zdG7oEUi7av/0ueROKiSITMS83Xn3GhcuY8p1OmDuuBE.', 'JERON', 'BERTO', 'ARGUILLES', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:04', '0'),
('422', '2026137121', '$2y$10$dIwKquou7OmwTgTlKaDAJeYVsqJ/cCLlECAyEZhfola5888SNdKQW', 'CEDRICK IAN', 'ALCANTARA', 'HUERTAS', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:04', '0'),
('423', '2026137307', '$2y$10$vjksRs9JFfYDwETua.LKxuzBQErWN8I4COZXu.SA4semwefgc2Uxu', 'DIVINE', 'ABSALON', 'GULANE', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:04', '0'),
('424', '2026137977', '$2y$10$WN1C42t1Uu5u9eETiGHCjOEIc/3Q.w9QO9iyLNRWrrlGOP4PmZxTu', 'ALIEZA GUILLIAN', 'MACASPAG', 'NOVEROS', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:04', '0'),
('425', '2026138582', '$2y$10$kdKbtbEbl11jxeNf/aMYDe4O.7gb3l8YCA6m1CYmxJznBhAMXkZjy', 'MARY LHORRAINE', 'TORRES', 'ORDINARIO', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:05', '0'),
('426', '2026139867', '$2y$10$bSbeQQdHIa38j08/XrXNueIs8T1B/GukIDkIBTlSzWLpDOYqludqC', 'GILBERT', 'ROBLES', 'ANTANG', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:05', '0'),
('427', '2026139971', '$2y$10$rmc6ElOFLtfHbb4VgyDRRu8sdegI348l9fiX1Or7p/hxQWSLsyWCu', 'CYRAINE KAYE', 'GONZALES', 'NAMION', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:05', '0'),
('428', '2026140296', '$2y$10$jA66qqAO0hR.pWF1wemcgOiaPdoQy81CDnDgb9ATJMKwt25xFFzri', 'RHODA', 'TOQUILLO', 'GAMEZ', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:05', '0'),
('429', '2026141488', '$2y$10$2Tu4njrIlBFPnU5Um.MXI.GchSQLQ/lbgPhzWSscJ3z7y6JDpRBZS', 'RUZEL', 'SANDEL', 'ETQUIBAL', NULL, NULL, NULL, NULL, '1', 'A', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:05', '0'),
('430', '2026132894', '$2y$10$/ss6EuGT8IgeCf1ZcwK8zO96Ziy5qjPRmcjx5rPCDlxC6wlPIcqOu', 'ALTHEA LORRAINE', 'DIARESCO', 'DELA CRUZ', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:05', '0'),
('431', '2026133103', '$2y$10$vjOQpE9URCPe7ui6NP8Eluua2KJjKVUVAiVwKa.fsjD9Izp4ZquwS', 'JOYCE', 'TAN', 'TORRES', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:05', '0'),
('432', '2026133269', '$2y$10$rQmcmwX9i6obr430.dGNGOAbarRreBjTIfnDBNSwgRIyBCWNHLFqK', 'CHELSIE JEAN', 'AYANA', 'PIADOCHE', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:05', '0'),
('433', '2026133274', '$2y$10$EZCohYMeKEifGl2qGGFWFO6/1pfXcJiHgVh4RP94aMuK58Iv0n90S', 'MARK DENIEL', 'PASILAN', 'CARI-AN', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:05', '0'),
('434', '2026133474', '$2y$10$L/iW4bvfljCRWg15ttK0SeCykQFQNot8fA4T/O8KPOEP1LBogOYfK', 'JHON CARLO', 'P', 'BICO', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:05', '0'),
('435', '2026133498', '$2y$10$l2tI.hwCMJYRS5l75PmVqOCv2vN0gv3WsBvDEwhPhSwUKHGY/M72S', 'CANDY JOY', '', 'SAOTOME', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:06', '0'),
('436', '2026133499', '$2y$10$tCbttpkj39UeH.1BQnB6leKiyXvcJ.GOIA2h5T4lt0wdJC3msU6U2', 'ELAISA JEAN', 'GAUGANO', 'ESTRABON', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:06', '0'),
('437', '2026133700', '$2y$10$rLwlY0WuK1ZL5KDixfsdk.nXKSke9aSNi7f4vi5cqv75wHO/WfxJ.', 'SAICYL', 'ALCON', 'VILLAFLORES', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:06', '0'),
('438', '2026133844', '$2y$10$tg2jCh2sCEy81jQ/hJjUzeXuVzc6NFuk3i/tE.103OEErFdwyaOwi', 'JOHNY JR.', 'MONTON', 'DOMINGO', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:06', '0'),
('439', '2026133886', '$2y$10$l7kgepfvXSGWaVDE6WCtpeq6jlandTTFofLAUO.j8/s9/m9KPn.I.', 'CHRISTINE JOY', 'TAMBANILLO', 'MURILLO', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:06', '0'),
('440', '2026133959', '$2y$10$G83NdpOBm.nGjd1miT9nU.CguzxzIb2MtN2qHltl24SfszDLzVs0W', 'SHIELO', 'DALIDA', 'INSUELO', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:06', '0'),
('441', '2026134170', '$2y$10$1qCV/0pd/St1UH3q32MrPuq6z5goVUyNKtIzHl58lJmEbUIqrHUoS', 'DEAVY MAE', 'MANOLO', 'ELLO', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:06', '0'),
('442', '2026134205', '$2y$10$nwmEHa1LZq13eJEjkz0RCuDejzLbSwgYR1I0UgoU9.mWsRnaba7FG', 'LEA', 'JUAREZ', 'PACHECO', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:06', '0'),
('443', '2026134345', '$2y$10$tNyBwzmAY30fjqeoY/bagemFtDf6/uW0S9GtWHeqs/N.kzfB2E056', 'CEDNEY', 'ERESPE', 'MAGBANUA', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:06', '0'),
('444', '2026134498', '$2y$10$sDt5OcpAt1mhWyXL.6yQMOl8desZvE06v0ewqTWSacE.VoQrXVcLm', 'JERON ALDIN', 'MONTERAS', 'MARCO', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:06', '0'),
('445', '2026134579', '$2y$10$EOkVLMwxc.NaUbqLd/llv.70uKKmrhmxM/lUgJjR5lURbOBJEY4PO', 'BEA', 'TEMPROSA', 'GRANTOS', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:06', '0'),
('446', '2026134684', '$2y$10$yEpksg2vIkf6VQ5VN6FknuG2w9JqA1ABQGdRAWgy2wy0dB5UQKH7y', 'JENNEL', 'REMOTIN', 'REGALADO', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:07', '0'),
('447', '2026134754', '$2y$10$oezEhMAGUlrGJqZK/lDbe.jlOG0xx/KHpgWXirTl3YT/AZABDmeYe', 'RANDY', 'N/A', 'PASCUAL', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:07', '0'),
('448', '2026134865', '$2y$10$3TXmR5ylhbwil83qY.v/CurNQZeWS3SiSl/7VcNyWZXHOlD3Le4ve', 'VIVILYN', 'MARFIL', 'DESTAR', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:07', '0'),
('449', '2026135011', '$2y$10$h7hQmqDLm3o7Q/IzRG1cFuOljPpC3yP9SCayJAH.CVFMdiugOz9X6', 'MIKYLA', 'DACUTAN', 'VILLACRUSIS', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:07', '0'),
('450', '2026135171', '$2y$10$HAf59D9QxJ/htTMH/fP28evY0lI3ijwKRiSOhC7vQvy3CwVtEeF2O', 'EMAN', 'LEGASTE', 'TUMBOS', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:07', '0');
INSERT INTO `users` (`id`, `user_code`, `password_hash`, `first_name`, `middle_name`, `last_name`, `email_address`, `cp_number`, `address`, `gender`, `year_level`, `section`, `program_code`, `program_description`, `department`, `rfid`, `user_group`, `is_active`, `last_login`, `graduated_at`, `user_status`, `session_token`, `api_cached_at`, `admin_override`) VALUES
('451', '2026135325', '$2y$10$dtvoQRjEFyREBFnmG2vQkevngtHnUScbj9CmBrQNqLKLz42nfDGq2', 'SUSAINE', 'JOCSON', 'ELEDIRA', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:07', '0'),
('452', '2026135476', '$2y$10$kB2WVA3Tg.2Qce4MJxwW0ew9PNdTXok9dH5w.zoJ.J6oB1PKHmuJ.', 'CHARMEL', 'CONCEPCION', 'SOLIDUM', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:07', '0'),
('453', '2026135841', '$2y$10$qi2opvvDe/Dlm7XwK7lBxOdNl20XnWTb603kxlqmAWPKKBSj/VRLy', 'ARNEL JR', 'BINI', 'OLVIDO', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:07', '0'),
('454', '2026136035', '$2y$10$kZ/21c3uVBEPUrs9hB1am.Tx5xHp1Rr6bgs70EiO069ISWimyvyhS', 'REYCEL', 'PEÑOLA', 'MOPADA', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:08', '0'),
('455', '2026136128', '$2y$10$sBJI95MpSDdscFaifXRyWOKxE6J44ioW5u0iLjO5tVf5.HjuNx5PC', 'VICTOR ANGELO', 'GARDUCE', 'GAJIS', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:08', '0'),
('456', '2026136156', '$2y$10$QtbvKHQ8pMDpSJTeqP6eau0s1mfi6tYVfmJPFPWRzjUci8ffe9POW', 'KHEA ALEXA', 'QUIBRANTAR', 'GUEVARRA', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:08', '0'),
('457', '2026136197', '$2y$10$woXj7paO.VAVtTpcWkv3I.mmXfFxznATjFVQEYimeR9crBgHcH24K', 'PRINCESS FENELLA', 'CASTILLO', 'TOMULIN', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:08', '0'),
('458', '2026136414', '$2y$10$w9y/.IxJ2wMesk7Nle8Cxu.TkiUm9fNPTBOo2.cI.G5qOKlIegp2q', 'SHEEN HOPE', 'BONCALON', 'SANTANDER', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:08', '0'),
('459', '2026138190', '$2y$10$iR0RG8QCp21BJmzffDCyX.gnJOoJYYXJkeaUCJvT99bTiLovIfiZG', 'ANDREA MAE', 'BICO', 'DIMAPILASAN', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:08', '0'),
('460', '2026138494', '$2y$10$7Q.o2V0.xXWwpyOZx2ks/ujT92CCEdKealBPMZ.ZoTL5trpu.GUJ6', 'ANDREA', 'BILLONES', 'CASTILLO', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:08', '0'),
('461', '2026138683', '$2y$10$9nJQEXMTsOTpRUvPdZ5yKu76Y7Yar0D0W0gjkmnEI0J30.o35/XJu', 'RAYN', 'MATEO', 'SANDICO', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:08', '0'),
('462', '2026138781', '$2y$10$XGNNLldYBRP0LXY/623Nn.MaBR8Bry/GXkQm.bjMkXI6j4/hDeH.2', 'ALLYNAH FAYE', '', 'GUILARAN', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:09', '0'),
('463', '2026139014', '$2y$10$0BwfsTIIKTeHGZxAfuewGOINl07e2WcwTAIwaulJ.AQDHdK5O7Qca', 'PATRICIA', 'MALUNES', 'VALDEVIA', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:09', '0'),
('464', '2026139415', '$2y$10$L3.ONYWlKO94aFb0iVCsjOP/HwAnIgAf5nGLY5INZMH3S0HgGh8HS', 'ASHLY NICOLE', 'FRANCISCO', 'DAGON', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:09', '0'),
('465', '2026139512', '$2y$10$4tHwzciVcG.iVIDGqC8YwukhEPgxTRcGo/WVK3eOfE6724.8H14.a', 'MICHAELA JOYCE', 'TORRES', 'MOLINA', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:09', '0'),
('466', '2026139694', '$2y$10$mPTpa2yIh4knDAuKoGpQW.n20B6v3br3IhuljZr8UpusDQCsOxOgu', 'NELSON', 'PIOJO', 'LAURIANO, JR.', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:09', '0'),
('467', '2026140433', '$2y$10$8vRCIvCEsy513KUb4O2LXes1aC0tCttJJhsNzxhofne648CqMSYVK', 'TONI DYAN', 'VARON', 'RANARA', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:09', '0'),
('468', '2026140716', '$2y$10$KW3tzTvHJWxv0DXstaHO2ecWdGZtvGRvbLDqWaln3FgYOFVtDkE5O', 'SHANE', 'BRITANICO', 'FAMOSO', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:09', '0'),
('469', '2026142386', '$2y$10$652N8XzkHPIzjrGu7/xdvuQKpp5R4uVARQdhWMFpeCvkryy5OyEJq', 'URIEL', 'LEGADA', 'MUGDAN', NULL, NULL, NULL, NULL, '1', 'B', 'BSEDSS', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:09', '0'),
('470', '2026139861', '$2y$10$SH3ESSEVY5iBu5ANSFlwIOsW2/f4u5uYHoBwYjxwStBT.0KOxTS3C', 'JOHN PAUL', 'MAGBANUA', 'GALVEZ', NULL, NULL, NULL, NULL, '1', 'C', 'BSEDMAPEH', NULL, NULL, NULL, 'STUDENT', '1', NULL, NULL, NULL, NULL, '2026-09-10 09:13:09', '0');
/*!40000 ALTER TABLE `users` ENABLE KEYS */;
UNLOCK TABLES;

-- --------------------------------------------------------
-- Stored Procedure sp_resequence_all_ids
-- --------------------------------------------------------

DROP PROCEDURE IF EXISTS `sp_resequence_all_ids`;
DELIMITER ;;
CREATE PROCEDURE `sp_resequence_all_ids`()
BEGIN
    SELECT 'Resequence aborted: Primary keys cannot be safely renumbered without cascading foreign keys.' AS `status`;
END ;;
DELIMITER ;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;
/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;
