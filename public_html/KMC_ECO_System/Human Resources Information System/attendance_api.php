<?php
require __DIR__.'/config.php';
date_default_timezone_set('Asia/Manila');
$u=require_login();
header('Content-Type: application/json');

function valid_coordinate($value,$min,$max){return is_numeric($value)&&(float)$value>=$min&&(float)$value<=$max;}
try{
 verify_csrf();
 if($_SERVER['REQUEST_METHOD']!=='POST')json_error('Method not allowed',405);
 $nowManila = date('Y-m-d H:i:s');
 $email=$u['email']??'';$s=db()->prepare('SELECT usr.id,emp.id employee_id FROM users usr LEFT JOIN employees emp ON emp.user_id=usr.id WHERE usr.email=? AND usr.is_active=1');$s->execute([$email]);$local=$s->fetch();
 if(!$local){$s=db()->prepare('SELECT usr.id,emp.id employee_id FROM users usr LEFT JOIN employees emp ON emp.user_id=usr.id WHERE usr.id=? AND usr.is_active=1');$s->execute([(int)$u['id']]);$local=$s->fetch();}
 if(!$local)json_error('Your account is not linked to an active HRIS employee record',403);
 $userId=(int)$local['id'];$employeeId=$local['employee_id']?(int)$local['employee_id']:null;
 $action=$_POST['visit_action']??'';$lat=$_POST['latitude']??null;$lng=$_POST['longitude']??null;$accuracy=$_POST['accuracy']??null;
 if(!valid_coordinate($lat,-90,90)||!valid_coordinate($lng,-180,180))json_error('A valid device location is required. Attendance was not recorded.',422);
 $lat=(float)$lat;$lng=(float)$lng;$accuracy=is_numeric($accuracy)?max(0,(float)$accuracy):null;
 if($accuracy!==null&&$accuracy>5000)json_error('Location accuracy is too low. Move to an open area, enable precise location, and try again.',422);
 $municipality = trim($_POST['municipality'] ?? '');
 if(empty($municipality)){ $municipality = resolve_municipality($lat, $lng); }

 if($action==='time_in'){
  $open=db()->prepare('SELECT id FROM client_visits WHERE user_id=? AND time_out IS NULL ORDER BY time_in DESC LIMIT 1');$open->execute([$userId]);if($open->fetchColumn())json_error('You already have an active client visit. Time out before starting another.',409);
  $remarks=trim($_POST['remarks']??'');if(strlen($remarks)>500)$remarks=substr($remarks,0,500);
  $s=db()->prepare('INSERT INTO client_visits(user_id,employee_id,time_in,time_in_lat,time_in_lng,time_in_accuracy,location_name,remarks) VALUES(?,?,?,?,?,?,?,?)');$s->execute([$userId,$employeeId,$nowManila,$lat,$lng,$accuracy,$municipality,$remarks]);$id=(int)db()->lastInsertId();
  audit($userId,'time_in','client_visit',(string)$id,sprintf('%s at %s (%.7f, %.7f)',$municipality,$nowManila,$lat,$lng));echo json_encode(['ok'=>true,'message'=>'Client visit time-in recorded at '.date('g:i A',strtotime($nowManila)).' — '.$municipality,'id'=>$id,'municipality'=>$municipality]);exit;
 }
 if($action==='time_out'){
  $open=db()->prepare('SELECT id FROM client_visits WHERE user_id=? AND time_out IS NULL ORDER BY time_in DESC LIMIT 1');$open->execute([$userId]);$id=(int)$open->fetchColumn();if(!$id)json_error('No active client visit was found. Time in first.',409);
  $s=db()->prepare('UPDATE client_visits SET time_out=?,time_out_lat=?,time_out_lng=?,time_out_accuracy=?,time_out_location=? WHERE id=? AND user_id=? AND time_out IS NULL');$s->execute([$nowManila,$lat,$lng,$accuracy,$municipality,$id,$userId]);
  audit($userId,'time_out','client_visit',(string)$id,sprintf('%s at %s (%.7f, %.7f)',$municipality,$nowManila,$lat,$lng));echo json_encode(['ok'=>true,'message'=>'Client visit time-out recorded at '.date('g:i A',strtotime($nowManila)).' — '.$municipality,'id'=>$id,'municipality'=>$municipality]);exit;
 }
 json_error('Unknown attendance action',400);
}catch(Throwable $e){json_error('Unable to record the client visit',500);}
