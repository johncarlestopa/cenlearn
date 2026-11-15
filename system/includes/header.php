<?php
if (!function_exists('cenlearn_base_url')) {
    function cenlearn_base_url() {
        if (defined('CENLEARN_BASE_URL')) {
            return rtrim(CENLEARN_BASE_URL, '/');
        }
        $scriptName = $_SERVER['SCRIPT_NAME'] ?? '';
        if (empty($scriptName) || php_sapi_name() === 'cli') {
            return '/cenlearn';
        }
        $dir = rtrim(str_replace('\\', '/', dirname($scriptName)), '/');
        $dir = preg_replace('/(\/system|\/teacher|\/student|\/superadmin|\/shared).*$/i', '', $dir);
        return $dir ?: '';
    }
}
$assetPrefix = cenlearn_base_url() . '/';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=5, viewport-fit=cover">
  <meta http-equiv="X-UA-Compatible" content="IE=edge">
  <title>CenLearn — Bago City College</title>
  <link rel="icon" type="image/png" sizes="32x32" href="<?php echo $assetPrefix; ?>dist/img/favicon-32x32.png">
  <link rel="icon" type="image/png" sizes="16x16" href="<?php echo $assetPrefix; ?>dist/img/favicon-16x16.png">
  <link rel="shortcut icon" href="<?php echo $assetPrefix; ?>dist/img/favicon.ico">
  <link rel="apple-touch-icon" href="<?php echo $assetPrefix; ?>dist/img/favicon.png">
  
  <!-- Preconnect & DNS-Prefetch for Fast Asset Loading -->
  <link rel="preconnect" href="https://fonts.googleapis.com" crossorigin>
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  
  <!-- Core Stylesheets -->
  <link rel="stylesheet" href="<?php echo $assetPrefix; ?>bower_components/bootstrap/dist/css/bootstrap.min.css">
  <link rel="stylesheet" href="<?php echo $assetPrefix; ?>bower_components/font-awesome/css/font-awesome.min.css">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet" media="print" onload="this.media='all'">
  <link rel="stylesheet" href="<?php echo $assetPrefix; ?>dist/css/cenlearn.css?v=2.6">
  <script src="<?php echo $assetPrefix; ?>dist/js/cenlearn-dialog.js?v=2.6" defer></script>
</head>
