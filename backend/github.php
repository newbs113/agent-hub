<?php
session_name('agenthub');session_set_cookie_params(['path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Lax']);session_start();
$c=require __DIR__.'/config.php';require __DIR__.'/session_lib.php';
$clientId='Ov23lijFnd4RSFoMQoTT';
$secret=$c['github_secret']??'';
$redirect='https://agent-hub.biz.id/github.php?action=callback';
$action=$_GET['action']??'connect';
// v1.7.0 GH-DB ROOT: was VALUES(?,?,?,?,?) with only 4 execute
// values (status missing) -> PDO param mismatch on every connect.
// v1.6.7: GitHub token stored server-side AES-256-GCM (key derived
// from the OAuth client secret in config, never logged) so native
// disconnect can actually revoke it. Status revoking blocks use.
function ah_gh_key($secret){return hash('sha256','agenthub-gh-v1|'.$secret,true);}
function ah_gh_store($db,$secret,$uid,$login,$token){
 // v1.7.4: revoke previous token before replace/switch.
 global $clientId;$old=ah_gh_load($db,$secret,$uid);
 if($old&&!empty($old['token'])&&(($old['gh_login']??'')!==$login||($old['status']??'')==='revoking')){
  if(!ah_gh_revoke($clientId,$secret,$old['token'])){
   $db->prepare("UPDATE github_tokens SET status='revoking',updated=?,updated_at=? WHERE user_id=?")->execute([time(),time(),(int)$uid]);
   throw new Exception('revoke pending');
  }
 }
 $iv=random_bytes(12);$tag='';
 $ct=openssl_encrypt($token,'aes-256-gcm',ah_gh_key($secret),OPENSSL_RAW_DATA,$iv,$tag);
 if($ct===false)return;
 // v1.7.1: no ON DUPLICATE reliance (live table may lack the PK /
 // unique key an older build created). Replace this user's row in
 // a transaction; a pending-revoke row for THIS user is superseded
 // by the fresh connect, other users' rows are untouched, so
 // switch-account newbs113<->arasxjoe is never blocked.
 $enc=base64_encode($iv.$tag.$ct);$now=time();
 $own=!$db->inTransaction();if($own)$db->beginTransaction();
 try{
  $db->prepare('DELETE FROM github_tokens WHERE user_id=?')->execute([(int)$uid]);
  $db->prepare("INSERT INTO github_tokens(user_id,gh_login,token_enc,status,updated,created_at,updated_at) VALUES(?,?,?,'active',?,?,?)")
   ->execute([(int)$uid,$login,$enc,$now,$now,$now]);
  if($own)$db->commit();
 }catch(Exception $e){if($own&&$db->inTransaction())$db->rollBack();throw $e;}
}
function ah_gh_load($db,$secret,$uid){
 $st=$db->prepare('SELECT gh_login,token_enc,status FROM github_tokens WHERE user_id=?');
 $st->execute([(int)$uid]);$r=$st->fetch(PDO::FETCH_ASSOC);if(!$r)return null;
 $raw=base64_decode($r['token_enc']??'',true);
 if($raw===false||strlen($raw)<29){$r['token']='';return $r;}
 $pt=openssl_decrypt(substr($raw,28),'aes-256-gcm',ah_gh_key($secret),OPENSSL_RAW_DATA,substr($raw,0,12),substr($raw,12,16));
 $r['token']=$pt===false?'':$pt;return $r;
}
function ah_gh_revoke($clientId,$secret,$token){
 if($token===''||$secret==='')return false;
 $ch=curl_init('https://api.github.com/applications/'.$clientId.'/token');
 curl_setopt_array($ch,[CURLOPT_CUSTOMREQUEST=>'DELETE',CURLOPT_RETURNTRANSFER=>1,
  CURLOPT_USERPWD=>$clientId.':'.$secret,
  CURLOPT_HTTPHEADER=>['Accept: application/vnd.github+json','User-Agent: Agent-Hub','Content-Type: application/json'],
  CURLOPT_POSTFIELDS=>json_encode(['access_token'=>$token])]);
 curl_exec($ch);$code=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
 return $code===204||$code===404; // 404 = already revoked
}
if($action==='connect'){
 if(($_GET['app']??'')==='1')$_SESSION['app_handoff']=1;
 if(($_GET['app']??'')==='1'){try{if(!ah_register_pending(ah_db($c)))ah_app_error_page('Sign-in could not start.','AUTH-REGISTER');}catch(Exception $e){ah_app_error_page('Sign-in could not start.','AUTH-REGISTER');}}
 $_SESSION['gh_state']=bin2hex(random_bytes(16));
 if(!empty($_SESSION['app_handoff'])){try{ah_oauth_pending_save(ah_db($c),'github',$_SESSION['gh_state']);}catch(Exception $e){}}
 // v1.6.4: prompt=select_account (official GitHub OAuth parameter)
 // forces the account picker, so Connect/Switch can pick another
 // GitHub account instead of silently reusing the browser default.
 $q=['client_id'=>$clientId,'redirect_uri'=>$redirect,'scope'=>'read:user user:email' /* v1.7.7: no repo API used; re-auth with repo scope only when Push ships */,'state'=>$_SESSION['gh_state'],'prompt'=>'select_account'];
 if(!empty($_GET['login']))$q['login']=preg_replace('/[^A-Za-z0-9-]/','',$_GET['login']);
 header('Location: https://github.com/login/oauth/authorize?'.http_build_query($q));
 exit;
}
if($action==='callback'){
 // v1.6.9: atomic claim + stage codes + safe log. One callback
 // exchanges the GitHub code; a double hit (prefetch/reload) gets
 // the terminal outcome instead of a second exchange that fails
 // with bad_verification_code and shows "login failed".
 $req=bin2hex(random_bytes(6));$db=null;
 try{$db=ah_db($c);}catch(Exception $e){}
 $stateIn=$_GET['state']??'';
 if(!empty($_GET['error'])){
  if($db)ah_oauth_log($db,'github','provider_error',$req,$stateIn!=='',0,0,$_GET['error']);
  ah_app_error_page('GitHub login failed.','GH-PROVIDER');
 }
 $claim='missing';$appState='';
 if($db){try{[$claim,$appState]=ah_oauth_pending_claim($db,'github',$stateIn);}catch(Exception $e){}}
 $sessionOk=$stateIn!==''&&hash_equals($_SESSION['gh_state']??'',$stateIn);
 $isApp=$appState!==''||!empty($_SESSION['app_handoff']);
 if($db)ah_oauth_log($db,'github','callback',$req,$stateIn!=='',$claim!=='missing',$claim==='claimed',$claim);
 if($claim==='completed'){
  ah_app_error_page('GitHub sign-in already completed.','GH-DONE');
 }
 if($claim==='failed'){
  ah_app_error_page('GitHub login failed.','GH-REPLAY-FAILED');
 }
 if($claim!=='claimed'&&!$sessionOk){
  if($isApp)ah_app_error_page('GitHub sign-in expired.','GH-STATE-'.strtoupper($claim));
  exit('Invalid state');
 }
 // Exchange. GitHub answers form-encoded unless Accept JSON is
 // honoured; parse both. Retry ONLY on connect-level curl errors
 // (request never sent); an ambiguous timeout must not re-exchange
 // a single-use code.
 $resp='';$errno=0;
 for($try=0;$try<2;$try++){
  $ch=curl_init('https://github.com/login/oauth/access_token');
  curl_setopt_array($ch,[CURLOPT_POST=>1,CURLOPT_RETURNTRANSFER=>1,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>15,CURLOPT_HTTPHEADER=>['Accept: application/json'],CURLOPT_POSTFIELDS=>http_build_query(['client_id'=>$clientId,'client_secret'=>$secret,'code'=>$_GET['code']??'','redirect_uri'=>$redirect])]);
  $resp=curl_exec($ch);$errno=curl_errno($ch);
  if($errno===0)break;
  if(!in_array($errno,[6,7],true))break; // DNS/connect: not sent
 }
 $r=json_decode((string)$resp,true);
 if(!is_array($r)){parse_str((string)$resp,$r);}
 if(empty($r['access_token'])){
  $err=$errno!==0?'curl_'.$errno:($r['error']??'no_token');
  if($db){ah_oauth_pending_finish($db,'github',$stateIn,'failed');
   ah_oauth_log($db,'github','exchange',$req,1,1,1,$err);}
  if($isApp)ah_app_error_page('GitHub login failed.','GH-EXCHANGE-'.$err);
  exit('GitHub login failed');
 }
 if($db)ah_oauth_log($db,'github','exchange_ok',$req,1,1,1,'');
 $_SESSION['github_token']=$r['access_token'];
 $ch=curl_init('https://api.github.com/user');curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>1,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$r['access_token'],'User-Agent: Agent-Hub','Accept: application/vnd.github+json']]);$u=json_decode(curl_exec($ch),true);
 if(empty($u['login'])){
  if($db){ah_oauth_pending_finish($db,'github',$stateIn,'failed');
   ah_oauth_log($db,'github','user_fetch',$req,1,1,1,'no_login');}
  if($isApp)ah_app_error_page('GitHub login failed.','GH-USER');
  exit('GitHub login failed');
 }
 $email='';$emailVerified=false;
 $ch=curl_init('https://api.github.com/user/emails');curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>1,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$r['access_token'],'User-Agent: Agent-Hub','Accept: application/vnd.github+json']]);$emails=json_decode(curl_exec($ch),true);
 if(is_array($emails)){
  foreach($emails as $e){if(!empty($e['primary'])&&!empty($e['verified'])){$email=$e['email'];$emailVerified=true;break;}}
  if($email==='')foreach($emails as $e){if(!empty($e['verified'])){$email=$e['email'];$emailVerified=true;break;}}
 }
 if($email==='')$email=$u['email']??'';
 $legacy=($u['login']??'client').'@github.local';
 if($email==='')$email=$legacy;
 $dbStage='connect';
 try{if(!$db)$db=ah_db($c);
 $disp=$u['login']??'GitHub';
 if($isApp){
  // v1.7.3: app GitHub = Settings connection bound to the agent
  // session that started it. No resolve/merge by GitHub email, no
  // client email/name/account change (Joe: email ikut masuk sendiri).
  $bind=ah_pending_bind($db,$appState);
  $bindUid=(int)($bind['bind_user_id']??0);
  if($bindUid<=0||($bind['purpose']??'')!=='github'){
   ah_oauth_pending_finish($db,'github',$stateIn,'failed');
   ah_app_error_page('Sign in to an agent first, then connect GitHub.','GH-BIND');
  }
  $dbStage='bind';
  $st=$db->prepare('SELECT user_id FROM native_sessions WHERE token_hash=? AND expires>?');
  $st->execute([$bind['bind_token_hash']??'',time()]);
  if((int)$st->fetchColumn()!==$bindUid){
   ah_oauth_pending_finish($db,'github',$stateIn,'failed');
   ah_app_error_page('Agent session expired. Sign in again.','GH-BIND-EXPIRED');
  }
  $st=$db->prepare('SELECT email FROM users WHERE id=?');$st->execute([$bindUid]);
  $clientEmail=(string)$st->fetchColumn();
  if($clientEmail==='')throw new Exception('bind user missing');
  $dbStage='store';
  ah_gh_store($db,$secret,$bindUid,$disp,$_SESSION['github_token']??'');
  $_SESSION['github_user']=$disp; // web session uid/email untouched
  ah_oauth_pending_finish($db,'github',$stateIn,'completed');
  ah_oauth_log($db,'github','handoff',$req,1,1,1,'app-bound');
  $dbStage='handoff';
  unset($_SESSION['app_handoff']);
  ah_handoff_redirect($db,$bindUid,$clientEmail,$disp,'GitHub',$u['plan']['name']??'','','',$disp);
 }
 $dbStage='resolve';
 $_SESSION['uid']=ah_resolve_user($db,$email,'github',(string)($u['id']??''),$emailVerified?$legacy:'',$emailVerified);
 $dbStage='store';
 ah_gh_store($db,$secret,$_SESSION['uid'],$disp,$_SESSION['github_token']??'');
 $_SESSION['email']=$email;$_SESSION['github_user']=$disp;
 }catch(Exception $e){
  $code='GH-DB-'.strtoupper($dbStage).'-'.ah_db_err_code($e);
  if($db){ah_oauth_pending_finish($db,'github',$stateIn,'failed');
   ah_oauth_log($db,'github','db_'.$dbStage,$req,1,1,1,ah_db_err_code($e));}
  if($isApp)ah_app_error_page('GitHub login failed.',$code);
 }
 header('Location: /index.html#settings-github-connected');exit;
}
header('Content-Type: application/json');
if($action==='me'){
 if(empty($_SESSION['github_token'])){echo json_encode(['connected'=>false]);exit;}
 $ch=curl_init('https://api.github.com/user');
 curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>1,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$_SESSION['github_token'],'User-Agent: Agent-Hub','Accept: application/vnd.github+json']]);
 $u=json_decode(curl_exec($ch),true);
 echo json_encode(['connected'=>true,'login'=>$u['login']??null,'avatar_url'=>$u['avatar_url']??null]);exit;
}
if($action==='disconnect'){
 header('Content-Type: application/json');
 if($_SERVER['REQUEST_METHOD']!=='POST'){http_response_code(405);echo json_encode(['error'=>'method']);exit;}
 if(ah_cross_site()){http_response_code(403);echo json_encode(['error'=>'csrf']);exit;}
 // Owner from native Bearer session, else web cookie session.
 $uid=null;$db=null;
 try{$db=ah_db($c);}catch(Exception $e){}
 $b=ah_bearer();
 if($db&&$b!==''){
  // v1.6.8: legacy (pre-PKCE) native session may disconnect its own
  // GitHub; bearer hash + expiry still prove ownership of this uid.
  $st=$db->prepare("SELECT user_id FROM native_sessions WHERE token_hash=? AND expires>?");
  $st->execute([hash('sha256',$b),time()]);$r=$st->fetchColumn();
  if($r)$uid=(int)$r;
 }
 if($uid===null&&!empty($_SESSION['uid']))$uid=(int)$_SESSION['uid'];
 if($uid===null){http_response_code(401);echo json_encode(['error'=>'login']);exit;}
 $token=$_SESSION['github_token']??'';
 $stored=$db?ah_gh_load($db,$secret,$uid):null;
 if($token===''&&$stored)$token=$stored['token']??'';
 if($db&&$stored)$db->prepare("UPDATE github_tokens SET status='revoking',updated=?,updated_at=? WHERE user_id=?")->execute([time(),time(),$uid]);
 $ok=ah_gh_revoke($clientId,$secret,$token);
 unset($_SESSION['github_token'],$_SESSION['github_user'],$_SESSION['gh_state']);
 if($ok){
  if($db)$db->prepare('DELETE FROM github_tokens WHERE user_id=?')->execute([$uid]);
  echo json_encode(['connected'=>false,'revoked'=>true]);exit;
 }
 // No stored token (pre-v1.6.7 connection) or GitHub unreachable:
 // pending, client retries; token stays blocked as revoking.
 http_response_code(202);
 echo json_encode(['connected'=>false,'revoked'=>false,'pending'=>true]);exit;
}
