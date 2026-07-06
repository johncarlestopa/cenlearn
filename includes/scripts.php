<?php
// Compute relative path prefix based on calling file's depth from system root
$_scriptDepth = substr_count(str_replace('\\','/',realpath(dirname($_SERVER['SCRIPT_FILENAME']))), '/') 
              - substr_count(str_replace('\\','/',realpath(__DIR__.'/..')), '/');
$_prefix = str_repeat('../', max(0, $_scriptDepth));
?>
<script src="<?php echo $_prefix; ?>bower_components/jquery/dist/jquery.min.js"></script>
<script src="<?php echo $_prefix; ?>bower_components/bootstrap/dist/js/bootstrap.min.js"></script>
<script src="<?php echo $_prefix; ?>bower_components/jquery-slimscroll/jquery.slimscroll.min.js"></script>
<script src="<?php echo $_prefix; ?>bower_components/fastclick/lib/fastclick.js"></script>
<script src="<?php echo $_prefix; ?>dist/js/adminlte.min.js"></script>
