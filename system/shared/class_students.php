<?php
include_once __DIR__ . '/../includes/conn.php';
header('Location: ' . cenlearn_base_url() . '/class_record_detail?' . ($_SERVER['QUERY_STRING'] ?? ''));
exit;
