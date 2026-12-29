<?php
session_name('agenthub');session_set_cookie_params(['path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Lax']);session_start();
$c=require __DIR__.'/config.php';require __DIR__.'/session_lib.php';ah_security_headers(false);
$clientId='Ov23lijFnd4RSFoMQoTT';
$secret=$c['github_secret']??'';
$redirect='https://agent-hub.biz.id/github.php?action=callback';
$action=is_string($_GET['action']??null)?$_GET['action']:'connect';
// v1.7.0 GH-DB ROOT: was VALUES(?,?,?,?,?) with only 4 execute
// values (status missing) -> PDO param mismatch on every connect.
// v1.6.7: GitHub token stored server-side AES-256-GCM (key derived
// from the OAuth client secret in config, never logged) so native
// disconnect can actually revoke it. Status revoking blocks use.
function ah_gh_key($secret){return hash('sha256','agenthub-gh-v1|'.$secret,true);}
function ah_gh_store($db,$secret,$uid,$login,$token){
 // v1.7.4: revoke previous token before replace/switch.
 global $clientId;$old=ah_gh_load($db,$secret,$uid);
 // v1.8.0: revoke the previous token on EVERY replace, incl.
 // reconnecting the same login. Failure never locks the user out:
 // the encrypted old token is queued for retry and audited.
 if($old&&!empty($old['token'])&&$old['token']!==$token){
  if(!ah_gh_revoke($clientId,$secret,$old['token'])){
   $st=$db->prepare('SELECT token_enc FROM github_tokens WHERE user_id=?');$st->execute([(int)$uid]);
   ah_gh_queue_revoke($db,$old['gh_login']??'',(string)$st->fetchColumn());
   ah_audit($db,'github_revoke_pending','user='.(int)$uid);
  }
 }
 try{ah_gh_process_queue($db,['github_secret'=>$secret]);}catch(Exception $e){}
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
 ah_curl_setopt_array($ch,[CURLOPT_CUSTOMREQUEST=>'DELETE',CURLOPT_RETURNTRANSFER=>1,
  CURLOPT_USERPWD=>$clientId.':'.$secret,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>10,
  CURLOPT_HTTPHEADER=>['Accept: application/vnd.github+json','User-Agent: Agent-Hub','Content-Type: application/json'],
  CURLOPT_POSTFIELDS=>json_encode(['access_token'=>$token])]);
 curl_exec($ch);$code=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
 return $code===204||$code===404; // 404 = already revoked
}
// Bind guard helpers: ah_gh_identity_linked_to/ah_gh_link_identity (session_lib).
if($action==='connect'){
 // v2 purposes: hub = log into/create Hub account (username =
 // GitHub login, token stored per hub user, Settings auto-
 // connected); agent = Settings Connect/Switch bound to the
 // signed-in hub account, never switches it.
 $purpose=is_string($_GET['purpose']??null)?strtolower(trim($_GET['purpose'])):'';
 if($purpose!==''&&!in_array($purpose,['hub','agent'],true))
  ah_app_error_page('Invalid purpose.','GH-PURPOSE');
 $isApp=($_GET['app']??'')==='1';
 if($isApp)$_SESSION['app_handoff']=1;else unset($_SESSION['app_handoff']);
 $pendingPurpose=$purpose!==''?$purpose.':github':'';
 $bindUid=0;$db=null;
 try{$db=ah_db($c);}catch(Throwable $e){}
 $authStateIn=is_string($_GET['auth_state']??null)?$_GET['auth_state']:'';
 if($isApp&&$authStateIn!==''){
  try{
   if(!ah_register_pending($db,$pendingPurpose))
    ah_app_error_page('Sign-in could not start.','AUTH-REGISTER');
   $br=ah_pending_bind($db,$authStateIn);
   if($br){
    if($pendingPurpose===''&&strpos((string)($br['purpose']??''),':')!==false)
     $pendingPurpose=(string)$br['purpose'];
    elseif($pendingPurpose===''&&($br['purpose']??'')==='github')
     $pendingPurpose='agent:github';
    $bindUid=(int)($br['bind_user_id']??0);
   }
  }catch(Throwable $e){ah_app_error_page('Sign-in could not start.','AUTH-REGISTER');}
 }
 if($pendingPurpose==='agent:github'){
  if($bindUid<=0&&empty($_SESSION['hub_uid']))
   ah_app_error_page('Sign in to Agent Hub first, then connect GitHub.','GH-BIND',403);
  if($bindUid<=0)$bindUid=(int)$_SESSION['hub_uid'];
 }
 if($pendingPurpose==='')$pendingPurpose='hub:github'; // v2.0.3 (Joe): GitHub sign-in = sign-up, username = GitHub login (app+web; explicit agent bind above preserved)
 $_SESSION['gh_purpose']=$pendingPurpose;
 $_SESSION['gh_state']=bin2hex(random_bytes(16));
 if($isApp||$pendingPurpose!==''){
  // Pending save failure is terminal (same rule as Claude): a
  // callback without purpose/bind row must never guess the Hub.
  $saved=false;
  try{$saved=ah_oauth_pending_save($db,'github',$_SESSION['gh_state'],$pendingPurpose,$bindUid,$isApp?1:0);}catch(Throwable $e){}
  if(!$saved)ah_app_error_page('Sign-in could not start.','GH-REGISTER',502);
 }
 $q=['client_id'=>$clientId,'redirect_uri'=>$redirect,'scope'=>'read:user user:email' /* v1.7.7: no repo API used; re-auth with repo scope only when Push ships */,'state'=>$_SESSION['gh_state'],'prompt'=>'select_account'];
 if(is_string($_GET['login']??null)&&$_GET['login']!=='')$q['login']=preg_replace('/[^A-Za-z0-9-]/','',$_GET['login']);
 header('Location: https://github.com/login/oauth/authorize?'.http_build_query($q));
 exit;
}
if($action==='callback'){
 // v1.6.9: atomic claim + stage codes + safe log. One callback
 // exchanges the GitHub code; a double hit (prefetch/reload) gets
 // the terminal outcome instead of a second exchange that fails
 // with bad_verification_code and shows "login failed".
 $req=bin2hex(random_bytes(6));$db=null;
 try{$db=ah_db($c);}catch(Throwable $e){}
 $stateIn=is_string($_GET['state']??null)?$_GET['state']:'';
 $codeIn=is_string($_GET['code']??null)?trim($_GET['code']):'';
 $errIn=is_string($_GET['error']??null)?$_GET['error']:'';
 $claim='missing';$appState='';$oauthPurpose='';$oauthBind=0;$oauthIsApp=0;
 if($db){try{[$claim,$appState,$oauthPurpose,$oauthBind,$oauthIsApp]=ah_oauth_pending_claim($db,'github',$stateIn);}catch(Throwable $e){}}
 if($errIn!==''||!empty($_GET['error'])){
  if($db&&$claim==='claimed')ah_oauth_pending_finish($db,'github',$stateIn,'failed');
  if($db)ah_oauth_log($db,'github','provider_error',$req,$stateIn!=='',0,0,$errIn?:'error');
  ah_app_error_page('GitHub login failed.','GH-PROVIDER');
 }
 if($claim==='missing'&&$db&&$stateIn!==''){
  // v2.0.3: direct authorize flow (state IS the registered
  // auth_state, like Google) had no GitHub path -> GH-STATE.
  try{$stx=$db->prepare('SELECT purpose,bind_user_id FROM auth_pending WHERE state_hash=? AND expires>? AND consumed=0');
   $stx->execute([hash('sha256',$stateIn),time()]);$rowx=$stx->fetch(PDO::FETCH_ASSOC);
   if($rowx&&in_array($rowx['purpose']??'',['github','hub:github','agent:github'],true)){
    $claim='claimed';$appState=$stateIn;$_SESSION['app_auth_state']=$appState;
    $oauthPurpose=($rowx['purpose']==='github')?'agent:github':(string)$rowx['purpose'];
    $oauthBind=(int)($rowx['bind_user_id']??0);$oauthIsApp=1;
   }}catch(Throwable $e){}
 }
 $sessionOk=$stateIn!==''&&hash_equals((string)($_SESSION['gh_state']??''),$stateIn);
 $isApp=$appState!==''||!empty($_SESSION['app_handoff'])||$oauthIsApp>0;
 if($isApp)$_SESSION['app_handoff']=1;
 if($db)ah_oauth_log($db,'github','callback',$req,$stateIn!=='',$claim!=='missing',$claim==='claimed',$claim);
 if($claim==='completed'){
  ah_app_error_page('GitHub sign-in already completed.','GH-DONE',409);
 }
 if($claim==='failed'){
  ah_app_error_page('GitHub login failed.','GH-REPLAY-FAILED');
 }
 if($claim==='expired'){
  ah_app_error_page('GitHub sign-in expired. Return to Agent Hub and try again.','GH-EXPIRED',410);
 }
 if(($claim!=='claimed'&&!$sessionOk)||$codeIn===''){
  if($db&&$claim==='claimed')ah_oauth_pending_finish($db,'github',$stateIn,'failed');
  if($isApp)ah_app_error_page('GitHub sign-in expired.','GH-STATE-'.strtoupper($claim));
  http_response_code(400);exit('Invalid state');
 }
 $savedGhPurpose=(string)($_SESSION['gh_purpose']??'');
 $savedHubUid=(int)($_SESSION['hub_uid']??0);
 // Judge ronde1 (same pattern as claude/google): clear
 // one-time state before releasing the session lock for curl;
 // reopen after curl so token/uid/regenerate writes persist.
 unset($_SESSION['gh_state'],$_SESSION['oauth_payload'],$_SESSION['oauth_claimed_state'],$_SESSION['oauth_state_valid']);
 if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
 // Exchange. GitHub answers form-encoded unless Accept JSON is
 // honoured; parse both. Retry ONLY on connect-level curl errors
 // (request never sent); an ambiguous timeout must not re-exchange
 // a single-use code.
 $resp='';$errno=0;
 for($try=0;$try<2;$try++){
  $ch=curl_init('https://github.com/login/oauth/access_token');
  ah_curl_setopt_array($ch,[CURLOPT_POST=>1,CURLOPT_RETURNTRANSFER=>1,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>15,CURLOPT_HTTPHEADER=>['Accept: application/json'],CURLOPT_POSTFIELDS=>http_build_query(['client_id'=>$clientId,'client_secret'=>$secret,'code'=>$codeIn,'redirect_uri'=>$redirect])]);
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
  if($isApp)ah_app_error_page('GitHub login failed.','GH-EXCHANGE-'.$err,502);
  http_response_code(502);exit('GitHub login failed');
 }
 if($db)ah_oauth_log($db,'github','exchange_ok',$req,1,1,1,'');
 $ghAccessToken=$r['access_token'];
 $ch=curl_init('https://api.github.com/user');ah_curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>1,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>10,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$ghAccessToken,'User-Agent: Agent-Hub','Accept: application/vnd.github+json']]);$u=json_decode(curl_exec($ch),true);
 if(empty($u['login'])){
  if($db){ah_oauth_pending_finish($db,'github',$stateIn,'failed');
   ah_oauth_log($db,'github','user_fetch',$req,1,1,1,'no_login');}
  if($isApp)ah_app_error_page('GitHub login failed.','GH-USER',502);
  http_response_code(502);exit('GitHub login failed');
 }
 $email='';$emailVerified=false;$verifiedEmails=[];$emails=null;
 for($tryE=0;$tryE<2;$tryE++){
  $ch=curl_init('https://api.github.com/user/emails');ah_curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>1,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>10,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$ghAccessToken,'User-Agent: Agent-Hub','Accept: application/vnd.github+json']]);
  $rawE=curl_exec($ch);$errE=curl_errno($ch);$emails=json_decode((string)$rawE,true);
  if($errE===0)break;
 }
 if(session_status()!==PHP_SESSION_ACTIVE)session_start();
 unset($_SESSION['gh_state'],$_SESSION['oauth_payload'],$_SESSION['oauth_claimed_state'],$_SESSION['oauth_state_valid']);
 $_SESSION['github_token']=$ghAccessToken;
 if(is_array($emails)){
  // v2.0.9: ALL verified emails (primary first) -- identity link
  // matches any of them against the Hub/Google email, not only
  // the primary (video: duplicate empty Hub for the same Gmail).
  foreach($emails as $e)if(is_array($e)&&!empty($e['primary'])&&!empty($e['verified']))
   $verifiedEmails[]=strtolower(trim((string)($e['email']??'')));
  foreach($emails as $e)if(is_array($e)&&!empty($e['verified']))
   $verifiedEmails[]=strtolower(trim((string)($e['email']??'')));
  $verifiedEmails=array_values(array_unique(array_filter($verifiedEmails)));
  if($verifiedEmails){$email=$verifiedEmails[0];$emailVerified=true;}
 }
 if($email==='')$email=$u['email']??'';
 $legacy=($u['login']??'client').'@github.local';
 if($email==='')$email=$legacy;
 $dbStage='connect';
 try{if(!$db)$db=ah_db($c);
 $disp=$u['login']??'GitHub';
 $pendingPurpose=$oauthPurpose;
 if($appState!==''){$br=ah_pending_bind($db,$appState);
  if($br)$pendingPurpose=(string)($br['purpose']??$pendingPurpose);}
 if($pendingPurpose==='')$pendingPurpose=$savedGhPurpose;
 if($pendingPurpose==='github')$pendingPurpose='agent:github';
 if(strpos($pendingPurpose,'hub:')===0){
  // Hub login: username = GitHub login (uniquified, no merge),
  // token stored under the hub id -> Settings auto-connected.
  $dbStage='hub_resolve';
  $hub=ah_hub_oauth_resolve($db,'github',(string)($u['id']??''),$email,$disp,$disp,$emailVerified,$verifiedEmails);
  $dbStage='store';
  // v2.0.3: token-store failure must not fail Hub sign-in itself
  // (account is resolved; Settings can reconnect GitHub).
  try{ah_gh_store($db,$secret,(int)$hub['id'],$disp,$_SESSION['github_token']??'');
   try{$db->prepare('UPDATE hub_users SET github_login=?,updated_at=? WHERE id=?')
     ->execute([$disp,time(),(int)$hub['id']]);}catch(Exception $e){}
  }catch(Exception $e){ah_audit($db,'github_store_failed','hub='.(int)$hub['id'].' err='.ah_db_err_code($e));}
  $_SESSION['hub_uid']=(int)$hub['id'];$_SESSION['hub_username']=$hub['username'];
  $_SESSION['uid']=(int)$hub['id'];$_SESSION['email']=$hub['email'];
  $_SESSION['github_user']=$disp;
  if(session_status()===PHP_SESSION_ACTIVE)session_regenerate_id(true);
  ah_oauth_pending_finish($db,'github',$stateIn,'completed');
  ah_oauth_log($db,'github','handoff',$req,1,1,1,'hub');
  if($isApp){
   $dbStage='handoff';unset($_SESSION['app_handoff']);
   $opts=['purpose'=>'hub','hub_username'=>$hub['username']];
   if($appState==='')$opts['direct_token']=ah_hub_issue_session($db,(int)$hub['id']);
   ah_handoff_redirect($db,(int)$hub['id'],$hub['email'],$hub['display_name'],'GitHub',
    $u['plan']['name']??'','','',$disp,$opts);
  }
  header('Location: /index.html#settings-github-connected');exit;
 }
 if($isApp||strpos($pendingPurpose,'agent:')===0){
  // Settings connect bound to hub account; hub session untouched.
  $hub=$appState!==''?ah_hub_bind_verify($db,$appState):null;
  if(!$hub&&$oauthBind>0&&$savedHubUid>0&&$savedHubUid===$oauthBind)
   $hub=ah_hub_by_id($db,$oauthBind);
  if(!$hub&&$savedHubUid>0&&$appState===''&&!$isApp)
   $hub=ah_hub_by_id($db,$savedHubUid);
  // v2.0.9: Settings purpose=agent in the app REQUIRES the
  // provider_bind/github_bind row (bound hub id + session hash).
  // A bare session/app hop can never attach GitHub to a Hub.
  if(!$hub&&$isApp&&strpos($pendingPurpose,'agent:')===0){
   ah_oauth_pending_finish($db,'github',$stateIn,'failed');
   ah_app_error_page('Sign in to Agent Hub first, then connect GitHub.','GH-BIND',403);
  }
  if(!$hub){
   // Legacy in-flight bind (pre-v2 native session) fallback.
   $bind=ah_pending_bind($db,$appState);
   $bindUid=(int)($bind['bind_user_id']??0);
   $legacyOk=false;
   if($bindUid>0){
    $st=$db->prepare('SELECT user_id FROM native_sessions WHERE token_hash=? AND expires>?');
    $st->execute([$bind['bind_token_hash']??'',time()]);
    $legacyOk=(int)$st->fetchColumn()===$bindUid;
   }
   if(!$legacyOk){
    ah_oauth_pending_finish($db,'github',$stateIn,'failed');
    ah_app_error_page('Sign in to Agent Hub first, then connect GitHub.','GH-BIND',403);
   }
   // Legacy link path obeys the same guard: identity of another
   // Hub -> no token stored here, just-issued token revoked.
   $linkedTo=ah_gh_identity_linked_to($db,(string)($u['id']??''));
   if($linkedTo<0||($linkedTo>0&&$linkedTo!==$bindUid)){
    ah_gh_revoke($clientId,$secret,$_SESSION['github_token']??'');
    unset($_SESSION['github_token'],$_SESSION['github_user']);
    ah_oauth_pending_finish($db,'github',$stateIn,'failed');
    ah_app_error_page('This GitHub account is already linked to another Agent Hub account.','GH-IDENTITY',409);
   }
   $dbStage='store';
   ah_gh_store($db,$secret,$bindUid,$disp,$_SESSION['github_token']??'');
   // Legacy bind into a Hub shadow row also links the identity,
   // so a later Continue with GitHub lands in this same Hub.
   // A pure legacy (non-Hub) bind never creates a hub identity.
   if(ah_hub_by_id($db,$bindUid)){
    ah_gh_link_identity($db,(string)($u['id']??''),$bindUid,$email,$emailVerified,$disp);
    try{$db->prepare('UPDATE hub_users SET github_login=?,updated_at=? WHERE id=?')
      ->execute([$disp,time(),$bindUid]);}catch(Exception $e){}
   }
   $_SESSION['github_user']=$disp;
   ah_oauth_pending_finish($db,'github',$stateIn,'completed');
   $st=$db->prepare('SELECT email FROM users WHERE id=?');$st->execute([$bindUid]);
   $clientEmail=(string)$st->fetchColumn();
   unset($_SESSION['app_handoff']);
   ah_handoff_redirect($db,$bindUid,$clientEmail,$disp,'GitHub',$u['plan']['name']??'','','',$disp);
  }
  // Judge P1: identity check BEFORE any token store. Linked to
  // another Hub -> token does not move/duplicate, github_login
  // untouched, just-issued token revoked, terminal 409.
  $linkedTo=ah_gh_identity_linked_to($db,(string)($u['id']??''));
  if($linkedTo<0||($linkedTo>0&&$linkedTo!==(int)$hub['id'])){
   ah_gh_revoke($clientId,$secret,$_SESSION['github_token']??'');
   unset($_SESSION['github_token'],$_SESSION['github_user']);
   ah_oauth_pending_finish($db,'github',$stateIn,'failed');
   ah_app_error_page('This GitHub account is already linked to another Agent Hub account.','GH-IDENTITY',409);
  }
  $dbStage='store';
  ah_gh_store($db,$secret,(int)$hub['id'],$disp,$_SESSION['github_token']??'');
  try{$db->prepare('UPDATE hub_users SET github_login=?,updated_at=? WHERE id=?')
    ->execute([$disp,time(),(int)$hub['id']]);}catch(Exception $e){}
  // Bound connect proves this GitHub identity belongs to this Hub:
  // link it so a later Continue with GitHub lands in THIS Hub.
  ah_gh_link_identity($db,(string)($u['id']??''),(int)$hub['id'],$email,$emailVerified,$disp);
  $_SESSION['github_user']=$disp; // hub uid/email untouched
  ah_oauth_pending_finish($db,'github',$stateIn,'completed');
  ah_oauth_log($db,'github','handoff',$req,1,1,1,'hub-bound');
  if($isApp){
   $dbStage='handoff';unset($_SESSION['app_handoff']);
   ah_handoff_redirect($db,(int)$hub['id'],$hub['email'],$disp,'GitHub',
    $u['plan']['name']??'','','',$disp,
    ['purpose'=>'agent','hub_username'=>$hub['username'],
     'hub_user_id'=>(int)$hub['id'],'agent_id'=>0]);
  }
  header('Location: /index.html#settings-github-connected');exit;
 }
 // No purpose + no app: treat as hub web login (v2 model).
 $dbStage='hub_resolve';
 $hub=ah_hub_oauth_resolve($db,'github',(string)($u['id']??''),$email,$disp,$disp,$emailVerified,$verifiedEmails);
 $dbStage='store';
 try{ah_gh_store($db,$secret,(int)$hub['id'],$disp,$_SESSION['github_token']??'');}
 catch(Exception $e){ah_audit($db,'github_store_failed','hub='.(int)$hub['id'].' err='.ah_db_err_code($e));}
 $_SESSION['hub_uid']=(int)$hub['id'];$_SESSION['hub_username']=$hub['username'];
 $_SESSION['uid']=(int)$hub['id'];$_SESSION['email']=$hub['email'];
 $_SESSION['github_user']=$disp;
 if(session_status()===PHP_SESSION_ACTIVE)session_regenerate_id(true);
 }catch(Throwable $e){
  if($e->getMessage()==='email_registered'){
   if($db)ah_oauth_pending_finish($db,'github',$stateIn,'failed');
   ah_app_error_page('This email is already registered. Sign in with your original method first, then connect GitHub in Settings.','GH-EMAIL-REGISTERED',409);
  }
  if($e->getMessage()==='identity_ambiguous'){
   if($db)ah_oauth_pending_finish($db,'github',$stateIn,'failed');
   ah_app_error_page('This email matches more than one Agent Hub account. Sign in with your original method first, then connect GitHub in Settings.','GH-AMBIGUOUS',409);
  }
  $code='GH-DB-'.strtoupper($dbStage).'-'.ah_db_err_code($e);
  if($db){ah_oauth_pending_finish($db,'github',$stateIn,'failed');
   ah_oauth_log($db,'github','db_'.$dbStage,$req,1,1,1,ah_db_err_code($e));}
  if($isApp)ah_app_error_page('GitHub login failed.',$code,502);
 }
 header('Location: /index.html#settings-github-connected');exit;
}
header('Content-Type: application/json');
if($action==='me'){
 if(empty($_SESSION['github_token'])){echo json_encode(['connected'=>false]);exit;}
 $ch=curl_init('https://api.github.com/user');
 ah_curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>1,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>10,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$_SESSION['github_token'],'User-Agent: Agent-Hub','Accept: application/vnd.github+json']]);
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
  $hubDc=ah_hub_auth_token($db,$b);
  if($hubDc)$uid=(int)$hubDc['id'];
  else{
   $st=$db->prepare("SELECT user_id FROM native_sessions WHERE token_hash=? AND expires>?");
   $st->execute([hash('sha256',$b),time()]);$r=$st->fetchColumn();
   if($r)$uid=(int)$r;
  }
 }
 if($uid===null&&!empty($_SESSION['hub_uid']))$uid=(int)$_SESSION['hub_uid'];
 if($uid===null&&!empty($_SESSION['uid']))$uid=(int)$_SESSION['uid'];
 if($uid===null){http_response_code(401);echo json_encode(['error'=>'login']);exit;}
 $token=(string)($_SESSION['github_token']??'');
 $stored=$db?ah_gh_load($db,$secret,$uid):null;
 if($token===''&&$stored)$token=(string)($stored['token']??'');
 unset($_SESSION['github_token'],$_SESSION['github_user'],$_SESSION['gh_state']);
 if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
 // v2.1.1: clear hub_users.github_login immediately so hub_me/sync
 // never revives Connected while revoking, release session lock
 // before outbound GitHub API call, and return 200 idempotently
 // when no decryptable token remains to revoke (no infinite 202).
 if($db){
  try{$db->prepare("UPDATE hub_users SET github_login='',updated_at=? WHERE id=?")->execute([time(),$uid]);}catch(Throwable $e){}
  if($stored)$db->prepare("UPDATE github_tokens SET status='revoking',updated=?,updated_at=? WHERE user_id=?")->execute([time(),time(),$uid]);
 }
 if($token===''){
  if($db)$db->prepare('DELETE FROM github_tokens WHERE user_id=?')->execute([$uid]);
  echo json_encode(['connected'=>false,'revoked'=>true]);exit;
 }
 $ok=ah_gh_revoke($clientId,$secret,$token);
 if($ok){
  if($db)$db->prepare('DELETE FROM github_tokens WHERE user_id=?')->execute([$uid]);
  echo json_encode(['connected'=>false,'revoked'=>true]);exit;
 }
 if($db&&$stored&&!empty($stored['token_enc'])){
  try{$qq=$db->prepare('SELECT 1 FROM github_revoke_queue WHERE token_enc=? LIMIT 1');
   $qq->execute([(string)$stored['token_enc']]);
   if(!$qq->fetchColumn())ah_gh_queue_revoke($db,$stored['gh_login']??'',$stored['token_enc']);
  }catch(Throwable $e){}
 }
 http_response_code(202);
 echo json_encode(['connected'=>false,'revoked'=>false,'pending'=>true]);exit;
}
