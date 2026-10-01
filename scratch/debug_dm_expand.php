<?php
define('CENLEARN_SYNC_LIB_ONLY', true);
require __DIR__ . '/../system/teacher/sync_subjects.php';
require __DIR__ . '/../system/includes/conn.php';
// replicate aggregation from sync (minimal)
$ay='2026-2027';$sem='1';
$url = TECHNOPAL_API_URL . '?' . http_build_query(['action'=>'teacher_schedule_students','token'=>TECHNOPAL_API_TOKEN,'user_code'=>'p005','ay'=>$ay,'sem'=>$sem]);
$ch=curl_init($url); curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_SSL_VERIFYPEER=>false,CURLOPT_TIMEOUT=>45]);
$data=json_decode(trim(curl_exec($ch)),true); curl_close($ch);
$groups=$data['groups']??[];
$sectionDict=['058'=>['course_code'=>'IS','year_level'=>1,'section_name'=>'A'],'063'=>['course_code'=>'IS','year_level'=>1,'section_name'=>'B'],'057'=>['course_code'=>'IS','year_level'=>2,'section_name'=>'A'],'056'=>['course_code'=>'IS','year_level'=>2,'section_name'=>'B']];
foreach($groups as $g){$sc=trim($g['section_code']??'');$yl=intval($g['year_level']??0);$stCount=count($g['students']??[]);if($sc!==''&&$yl>0&&$stCount>5){if(!isset($sectionDict[$sc])||$stCount>($sectionDict[$sc]['student_count']??0)){$sectionDict[$sc]=['course_code'=>trim($g['course_code']??''),'year_level'=>$yl,'section_name'=>trim($g['section_name']??''),'section_code'=>$sc,'student_count'=>$stCount];}}}
$aggregated=[];
foreach($groups as $group){
  $raw_subj_code=trim($group['subject_code']??''); $raw_subj_name=trim($group['subject_description']??'');
  $course_code=trim($group['course_code']??''); $year_lvl=intval($group['year_level']??0);
  $sec_name=trim($group['section_name']??''); $sec_code=trim($group['section_code']??'');
  $students=$group['students']??[]; $sched_codes=$group['schedule_codes']??[];
  if(empty($raw_subj_name)&&empty($raw_subj_code))continue;
  $norm_subj_code=preg_replace('/\s+/',' ',$raw_subj_code?:$raw_subj_name);
  $norm_subj_name=preg_replace('/\s+/',' ',$raw_subj_name?:$raw_subj_code);
  [$resolvedSecCode,$resolvedSecName,$resolvedYear,$resolvedCourse]=cenlearn_resolve_group_from_schedule_codes($sched_codes,$sectionDict,$norm_subj_code,$course_code,$year_lvl,$sec_name,$sec_code);
  [$resolvedSecCode,$resolvedSecName,$resolvedYear,$resolvedCourse]=cenlearn_reconcile_technopal_group_metadata($year_lvl,$sec_name,$sec_code,$resolvedSecCode,$resolvedSecName,$resolvedYear,$resolvedCourse,$course_code,$norm_subj_code,$sectionDict);
  $aggKey=strtoupper($norm_subj_code.'||'.$norm_subj_name.'||'.$resolvedYear.'||'.$resolvedCourse.'||'.$resolvedSecName.'||'.$resolvedSecCode);
  if(!isset($aggregated[$aggKey]))$aggregated[$aggKey]=['subject_code'=>$norm_subj_code,'course_code'=>$resolvedCourse,'section_name'=>$resolvedSecName,'section_code'=>$resolvedSecCode,'year_level_counts'=>[],'schedule_codes'=>[],'students'=>[]];
  if($resolvedYear>0)$aggregated[$aggKey]['year_level_counts'][$resolvedYear]=($aggregated[$aggKey]['year_level_counts'][$resolvedYear]??0)+(count($students)?:1);
  foreach($sched_codes as $sc)if(!in_array($sc,$aggregated[$aggKey]['schedule_codes']))$aggregated[$aggKey]['schedule_codes'][]=$sc;
  foreach($students as $st){$c=trim($st['user_code']??'');if($c!=='')$aggregated[$aggKey]['students'][$c]=$st;}
}
foreach($aggregated as $k=>$a){
  if(stripos($k,'DM 107')===false) continue;
  echo "KEY $k counts=".json_encode($a['year_level_counts'])." n=".count($a['students'])."\n";
}
$agg=null; foreach($aggregated as $k=>$a){if(stripos($k,'DM 107')!==false&&stripos($k,'||2||')!==false&&stripos($k,'||A||')!==false)$agg=$a;}
if(!$agg){echo "no DM Y2 A agg\n"; exit;}
$primary_year_lvl=0; if(!empty($agg['year_level_counts'])){arsort($agg['year_level_counts']);$primary_year_lvl=(int)key($agg['year_level_counts']);}
echo "primary_year_lvl=$primary_year_lvl\n";
$sec_code=trim($agg['section_code']); $course_code=$agg['course_code']; $studentMap=$agg['students']; $sched_codes=$agg['schedule_codes'];
echo "DM agg sec_code=$sec_code n=".count($studentMap)." sched=".json_encode($sched_codes)."\n";
$blockPrefix='043057';
$anchorMap=[];
foreach($aggregated as $other){
  if(count($other['students']??[])<15)continue;
  arsort($other['year_level_counts']); $otherYr=(int)key($other['year_level_counts']);
  if($otherYr!==$primary_year_lvl){echo "skip ".($other['subject_code']??'')." yr $otherYr\n"; continue;}
  if(strcasecmp(trim($other['course_code']??''),trim($course_code))!==0)continue;
  if(trim($other['section_code']??'')!==trim($sec_code)){echo "sec mismatch ".($other['subject_code']??'')." {$other['section_code']} vs $sec_code\n"; continue;}
  $otherSubj=strtoupper(preg_replace('/[^A-Z0-9]/','',$other['subject_code']??''));
  if(preg_match('/^(NSTP|CWTS|LTS)/',$otherSubj))continue;
  $sharesBlock=false;
  foreach($other['schedule_codes']??[] as $osc){if(strpos(trim((string)$osc),$blockPrefix)===0){$sharesBlock=true;break;}}
  if(!$sharesBlock){echo "no block ".($other['subject_code']??'')."\n"; continue;}
  echo "ANCHOR ".($other['subject_code']??'')." n=".count($other['students'])."\n";
  foreach($other['students'] as $code=>$st)if($code!=='')$anchorMap[$code]=$st;
}
echo "anchor total=".count($anchorMap)."\n";
