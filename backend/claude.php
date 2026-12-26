<?php
session_name('agenthub');session_set_cookie_params(['path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Lax']);session_start();
$config=require __DIR__.'/config.php';require __DIR__.'/session_lib.php';$cid='clid_01GX5UyW3bjzki2hiwbFTTkk';$secret=$config['claude_secret']??'';
$redirect='https://agent-hub.biz.id/claude.php?action=callback';$action=$_GET['action']??'connect';
function out($d,$c=200){http_response_code($c);header('Content-Type: application/json');echo json_encode($d);exit;}
if($action==='me')out(['connected'=>!empty($_SESSION['claude_email']),'email'=>$_SESSION['claude_email']??null,'name'=>$_SESSION['claude_name']??null]);
if($action==='redeem'){http_response_code(410);exit('Login link expired');}
if($action==='disconnect'){if(ah_cross_site()){http_response_code(403);exit('csrf');}unset($_SESSION['claude_email'],$_SESSION['claude_name']);out(['connected'=>false]);}
if($action==='callback'){
 if(empty($_GET['code']))exit('Claude login failed: no code '.htmlspecialchars($_GET['error']??''));
 $appState='';try{$appState=ah_oauth_pending_take(ah_db($config),'claude',$_GET['state']??'');}catch(Exception $e){}
 if($appState!=='')$_SESSION['claude_handoff']=1;
 if(($_GET['state']??'')!==($_SESSION['claude_state']??'')&&$appState==='')exit('Claude login failed: state mismatch');
 $ch=curl_init('https://auth.claude.com/v1/oauth/token');curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>['Content-Type: application/x-www-form-urlencoded'],CURLOPT_POSTFIELDS=>http_build_query(['code'=>$_GET['code'],'client_id'=>$cid,'client_secret'=>$secret,'redirect_uri'=>$redirect,'grant_type'=>'authorization_code','code_verifier'=>$_SESSION['claude_verifier']??''])]);$tok=json_decode(curl_exec($ch),true);
 if(empty($tok['id_token']))exit('Claude login failed: '.htmlspecialchars(($tok['error']??'no_token').' '.($tok['error_description']??'')));
 $parts=explode('.',$tok['id_token']);$u=json_decode(base64_decode(strtr($parts[1]??'','-_','+/')),true);
 $verified=isset($u['email_verified'])&&($u['email_verified']===true||$u['email_verified']==='true');
 $_SESSION['claude_email']=$verified?($u['email']??''):'';$_SESSION['claude_name']=$u['name']??'Claude';
 $db=ah_db($config);
 $_SESSION['uid']=ah_resolve_user($db,$_SESSION['claude_email'],'claude',(string)($u['sub']??''),'',$verified);
 ah_set_display_name($db,$_SESSION['uid'],$_SESSION['claude_name']??'');
 if($_SESSION['claude_email']===''){ $st=$db->prepare('SELECT email FROM users WHERE id=?');$st->execute([$_SESSION['uid']]);$_SESSION['claude_email']=$st->fetchColumn()?:''; }$_SESSION['email']=$_SESSION['claude_email'];
 $st=$db->prepare("INSERT INTO agents(user_id,name,detail,visibility) SELECT ?,?,'Claude|—','Private' WHERE NOT EXISTS(SELECT 1 FROM agents WHERE user_id=? AND detail LIKE 'Claude|%')");$st->execute([$_SESSION['uid'],$_SESSION['claude_name']?:'Claude',$_SESSION['uid']]);
 if(!empty($_SESSION['claude_handoff'])){unset($_SESSION['claude_handoff']);ah_handoff_redirect($db,$_SESSION['uid'],$_SESSION['claude_email'],$_SESSION['claude_name'],'Claude');}
 header('Location: /index.html#hub');exit;
}
if(($_GET['app']??'')==='1'){$_SESSION['claude_handoff']=1;try{if(!ah_register_pending(ah_db($config)))ah_app_error_page('Sign-in could not start.','AUTH-REGISTER');}catch(Exception $e){ah_app_error_page('Sign-in could not start.','AUTH-REGISTER');}}
$_SESSION['claude_state']=bin2hex(random_bytes(16));
$_SESSION['claude_verifier']=rtrim(strtr(base64_encode(random_bytes(48)),'+/','-_'),'=');
$challenge=rtrim(strtr(base64_encode(hash('sha256',$_SESSION['claude_verifier'],true)),'+/','-_'), '=');
if(!empty($_SESSION['claude_handoff'])){try{ah_oauth_pending_save(ah_db($config),'claude',$_SESSION['claude_state']);}catch(Exception $e){}}
header('Location: https://auth.claude.com/oauth/authorize?'.http_build_query(['client_id'=>$cid,'redirect_uri'=>$redirect,'response_type'=>'code','scope'=>'openid email profile','state'=>$_SESSION['claude_state'],'code_challenge'=>$challenge,'code_challenge_method'=>'S256']));
