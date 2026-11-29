<?php
require __DIR__.'/config.php';
$u=require_login();
header('Content-Type: application/json');
$action=$_GET['action']??'';
$localUser=db()->prepare('SELECT id FROM users WHERE email=? AND is_active=1');$localUser->execute([$u['email']]);$localUserId=(int)$localUser->fetchColumn();
if(!$localUserId){$localUserId=(int)$u['id'];$exists=db()->prepare('SELECT COUNT(*) FROM users WHERE id=?');$exists->execute([$localUserId]);if(!(int)$exists->fetchColumn())json_error('Your HRIS account is not linked to an employee record. Contact HR.',403);}

try {
 if($action==='summary'&&$_SERVER['REQUEST_METHOD']==='GET'){
  $s=db()->prepare("SELECT COUNT(*) FROM announcements a LEFT JOIN announcement_confirmations c ON c.announcement_id=a.id AND c.user_id=? WHERE a.is_active=1 AND (a.expires_at IS NULL OR a.expires_at>NOW()) AND c.user_id IS NULL");
  $s->execute([$localUserId]);
  echo json_encode(['unread'=>(int)$s->fetchColumn()]);exit;
 }
 verify_csrf();
 if($action==='confirm'&&$_SERVER['REQUEST_METHOD']==='POST'){
  $id=(int)($_POST['announcement_id']??0);
  $s=db()->prepare("SELECT id FROM announcements WHERE id=? AND is_active=1 AND (expires_at IS NULL OR expires_at>NOW())");$s->execute([$id]);
  if(!$s->fetchColumn())json_error('Announcement is unavailable',404);
  db()->prepare('INSERT IGNORE INTO announcement_confirmations(announcement_id,user_id) VALUES(?,?)')->execute([$id,$localUserId]);
  audit($localUserId,'acknowledged','announcement',(string)$id,'Employee confirmed awareness');
  echo json_encode(['ok'=>true]);exit;
 }
 if($action==='create'&&$_SERVER['REQUEST_METHOD']==='POST'){
  if(!is_hr($u))json_error('Not authorized',403);
  $title=trim($_POST['title']??'');$message=trim($_POST['message']??'');$priority=$_POST['priority']??'normal';$expires=trim($_POST['expires_at']??'');
  if($title===''||$message==='')json_error('Title and message are required');
  if(!in_array($priority,['normal','important','urgent'],true))$priority='normal';
  $s=db()->prepare('INSERT INTO announcements(title,message,priority,created_by,expires_at) VALUES(?,?,?,?,?)');$s->execute([$title,$message,$priority,$localUserId,$expires!==''?str_replace('T',' ',$expires):null]);
  $id=(int)db()->lastInsertId();audit($localUserId,'published','announcement',(string)$id,$title);
  $recipients=(int)db()->query("SELECT COUNT(*) FROM users WHERE is_active=1")->fetchColumn();
  echo json_encode(['ok'=>true,'id'=>$id,'recipients'=>$recipients]);exit;
 }
 json_error('Unknown action',404);
}catch(Throwable $e){json_error('Announcement request failed',500);}
