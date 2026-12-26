<?php
session_name('agenthub');session_set_cookie_params(['path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Lax']);session_start();
$config=require __DIR__.'/config.php';require __DIR__.'/session_lib.php';$cid=$config['google_client_id']??'';$secret=$config['google_secret']??'';
$redirect='https://agent-hub.biz.id/google.php?action=callback';$action=$_GET['action']??'connect';
function out($d,$c=200){http_response_code($c);header('Content-Type: application/json');echo json_encode($d);exit;}
if($action==='me')out(['connected'=>!empty($_SESSION['google_email']),'email'=>$_SESSION['google_email']??null,'name'=>$_SESSION['google_name']??null,'avatar_url'=>$_SESSION['google_avatar']??null]);
if($action==='disconnect'){if(ah_cross_site()){http_response_code(403);exit('csrf');}unset($_SESSION['google_email'],$_SESSION['google_name'],$_SESSION['google_avatar']);out(['connected'=>false]);}
if($action==='callback'){
 $appState='';try{$appState=ah_oauth_pending_take(ah_db($config),'google',$_GET['state']??'');}catch(Exception $e){}
 if($appState!=='')$_SESSION['app_handoff']=1;
 // v1.7.0: safe stage codes like GH- (no secret/code/state logged).
 $isApp=$appState!==''||!empty($_SESSION['app_handoff']);
 if(!empty($_GET['error'])){try{ah_oauth_log(ah_db($config),'google','provider_error',bin2hex(random_bytes(6)),!empty($_GET['state']),0,0,$_GET['error']);}catch(Exception $e){}
  if($isApp)ah_app_error_page('Google login failed.','GO-PROVIDER');exit('Google login failed');}
 if(empty($_GET['code'])||(($_GET['state']??'')!==($_SESSION['google_state']??'')&&$appState==='')){
  if($isApp)ah_app_error_page('Google sign-in expired.','GO-STATE');exit('Google login failed');}
 $ch=curl_init('https://oauth2.googleapis.com/token');curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_POSTFIELDS=>http_build_query(['code'=>$_GET['code'],'client_id'=>$cid,'client_secret'=>$secret,'redirect_uri'=>$redirect,'grant_type'=>'authorization_code'])]);$tok=json_decode(curl_exec($ch),true);
 if(empty($tok['access_token'])){$err=preg_replace('/[^A-Za-z0-9_.-]/','',(string)($tok['error']??'no_token'));
  try{ah_oauth_log(ah_db($config),'google','exchange',bin2hex(random_bytes(6)),1,1,0,$err);}catch(Exception $e){}
  if($isApp)ah_app_error_page('Google login failed.','GO-EXCHANGE-'.$err);exit('Google login failed');}
 $ch=curl_init('https://www.googleapis.com/oauth2/v3/userinfo');curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$tok['access_token']]]);$u=json_decode(curl_exec($ch),true);
 $verified=isset($u['email_verified'])&&($u['email_verified']===true||$u['email_verified']==='true');
 $_SESSION['google_email']=$verified?($u['email']??''):'';$_SESSION['google_name']=$u['name']??'';$_SESSION['google_avatar']=$u['picture']??'';
 try{$db=ah_db($config);
 $_SESSION['uid']=ah_resolve_user($db,$_SESSION['google_email'],'google',(string)($u['sub']??''),'',$verified);
 ah_set_display_name($db,$_SESSION['uid'],$_SESSION['google_name']??'');
 if($_SESSION['google_email']===''){ $st=$db->prepare('SELECT email FROM users WHERE id=?');$st->execute([$_SESSION['uid']]);$_SESSION['google_email']=$st->fetchColumn()?:''; }$_SESSION['email']=$_SESSION['google_email'];
 $st=$db->prepare("INSERT INTO agents(user_id,name,detail,visibility) SELECT ?,?,'Gemini|—','Private' WHERE NOT EXISTS(SELECT 1 FROM agents WHERE user_id=? AND detail LIKE 'Gemini|%')");$st->execute([$_SESSION['uid'],$_SESSION['google_name']?:'Gemini',$_SESSION['uid']]);
 if(!empty($_SESSION['app_handoff'])){unset($_SESSION['app_handoff']);ah_handoff_redirect($db,$_SESSION['uid'],$_SESSION['google_email'],$_SESSION['google_name'],'Gemini');}
 }catch(Exception $e){try{ah_oauth_log(ah_db($config),'google','db',bin2hex(random_bytes(6)),1,1,0,get_class($e));}catch(Exception $e2){}
  if($isApp)ah_app_error_page('Google login failed.','GO-DB');exit('Google login failed');}
 header('Location: /index.html#hub');exit;
}
if(($_GET['app']??'')==='1')$_SESSION['app_handoff']=1;
 if(($_GET['app']??'')==='1'){try{if(!ah_register_pending(ah_db($config)))ah_app_error_page('Sign-in could not start.','AUTH-REGISTER');}catch(Exception $e){ah_app_error_page('Sign-in could not start.','AUTH-REGISTER');}}
$_SESSION['google_state']=bin2hex(random_bytes(16));
if(!empty($_SESSION['app_handoff'])){try{ah_oauth_pending_save(ah_db($config),'google',$_SESSION['google_state']);}catch(Exception $e){}}
header('Location: https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query(['client_id'=>$cid,'redirect_uri'=>$redirect,'response_type'=>'code','scope'=>'openid email profile','state'=>$_SESSION['google_state'],'prompt'=>'select_account']));
