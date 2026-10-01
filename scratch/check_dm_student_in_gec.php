<?php
define('CENLEARN_SYNC_LIB_ONLY', true);
require __DIR__ . '/../system/teacher/sync_subjects.php';
require __DIR__ . '/../system/includes/conn.php';
$url = TECHNOPAL_API_URL . '?' . http_build_query(['action'=>'teacher_schedule_students','token'=>TECHNOPAL_API_TOKEN,'user_code'=>'p005','ay'=>'2026-2027','sem'=>'1']);
$ch=curl_init($url); curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_SSL_VERIFYPEER=>false,CURLOPT_TIMEOUT=>45]);
$data=json_decode(trim(curl_exec($ch)),true); curl_close($ch);
$dmSt=null; $gec=[];
foreach($data['groups']??[] as $g){
  if(stripos($g['subject_description']??'','ELECTRON')!==false&&strpos(json_encode($g['schedule_codes']??[]),'043057')!==false){
    $dmSt=array_column($g['students']??[],'user_code');
  }
  if(stripos($g['subject_description']??'','CONTEMPORARY')!==false&&strpos(json_encode($g['schedule_codes']??[]),'043057')!==false){
    $gec=array_merge($gec,array_column($g['students']??[],'user_code'));
  }
}
echo "DM students: ".json_encode($dmSt)."\n";
echo "in GEC: ".(in_array($dmSt[0]??'', $gec, true)?'yes':'no')."\n";
