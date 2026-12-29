<?php
// v2.0.0 Google OAuth, two purposes:
//  purpose=hub   : log into / create a Hub account (username from
//                  the Google email prefix, uniquified, no merge).
//  purpose=agent : connect a Gemini agent INTO the signed-in hub
//                  account (bound via oauth_state/provider_bind
//                  pending row or web hub session). Never switches
//                  the hub session, any Google email allowed.
// Legacy app flow (no purpose, pending purpose=google) unchanged.
session_name('agenthub');session_set_cookie_params(['path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Lax']);session_start();
$config=require __DIR__.'/config.php';require __DIR__.'/session_lib.php';ah_security_headers(false);$cid=$config['google_client_id']??'';$secret=$config['google_secret']??'';
$redirect='https://agent-hub.biz.id/google.php?action=callback';$action=is_string($_GET['action']??null)?$_GET['action']:'connect';
function out($d,$c=200){http_response_code($c);header('Content-Type: application/json');echo json_encode($d);exit;}
if($action==='me')out(['connected'=>!empty($_SESSION['google_email']),'email'=>$_SESSION['google_email']??null,'name'=>$_SESSION['google_name']??null,'avatar_url'=>$_SESSION['google_avatar']??null,'hub_username'=>$_SESSION['hub_username']??null]);
if($action==='disconnect'){if(($_SERVER['REQUEST_METHOD']??'')!=='POST'){http_response_code(405);header('Allow: POST');exit('method');}if(ah_cross_site()){http_response_code(403);exit('csrf');}unset($_SESSION['google_email'],$_SESSION['google_name'],$_SESSION['google_avatar']);out(['connected'=>false]);}
if($action==='callback'){
 $stateIn=is_string($_GET['state']??null)?$_GET['state']:'';
 $codeIn=is_string($_GET['code']??null)?trim($_GET['code']):'';
 $errIn=is_string($_GET['error']??null)?$_GET['error']:'';
 $db=null;try{$db=ah_db($config);}catch(Throwable $e){}
 $appState='';$oauthPurpose='';$oauthBind=0;$oauthIsApp=0;$claim='missing';
 // v2.0.3: atomic claim like GitHub (replay gets terminal
 // outcome, no second code exchange) + is_app from the pending
 // row, so a lost session cookie / direct flow still returns to
 // the app instead of web-redirecting or GO-STATE.
 if($db){try{[$claim,$appState,$oauthPurpose,$oauthBind,$oauthIsApp]=
   ah_oauth_pending_claim($db,'google',$stateIn);
  }catch(Throwable $e){}}
 if($claim==='completed')ah_app_error_page('Google sign-in already completed.','GO-DONE',409);
 if($claim==='failed')ah_app_error_page('Google login failed.','GO-REPLAY-FAILED');
 if($claim==='expired')ah_app_error_page('Google sign-in expired. Return to Agent Hub and try again.','GO-EXPIRED',410);
 $pendingPurpose='';
 if($appState===''&&$stateIn!==''&&$db){
  // Direct flow: state IS the app auth_state registered via api
  // oauth_state/provider_bind. Purpose/bind come from that row.
  try{$stx=$db->prepare('SELECT purpose FROM auth_pending WHERE state_hash=? AND expires>? AND consumed=0');
  $stx->execute([hash('sha256',$stateIn),time()]);$rowx=$stx->fetch(PDO::FETCH_ASSOC);
  if($rowx&&in_array($rowx['purpose']??'',['google','google_bridge','hub:google','agent:google'],true)){
   $appState=$stateIn;$_SESSION['app_auth_state']=$appState;
   $_SESSION['app_flavor']=($rowx['purpose']==='google_bridge')?'bridge':'api';
   $pendingPurpose=(string)$rowx['purpose'];
  }}catch(Throwable $e){}
 }
 if($appState!==''&&$db){
  $bindRow=ah_pending_bind($db,$appState);
  if($bindRow)$pendingPurpose=(string)($bindRow['purpose']??$pendingPurpose);
 }
 if($pendingPurpose==='')$pendingPurpose=$oauthPurpose;
 if($pendingPurpose==='')$pendingPurpose=(string)($_SESSION['google_purpose']??'');
 $purpose=strpos($pendingPurpose,'hub:')===0?'hub'
  :(strpos($pendingPurpose,'agent:')===0?'agent':'legacy');
 if($appState!=='')$_SESSION['app_handoff']=1;
 $isApp=$appState!==''||!empty($_SESSION['app_handoff'])||$oauthIsApp>0;
 if($isApp)$_SESSION['app_handoff']=1;
 $stateValid=$claim==='claimed'||$appState!==''
  ||($stateIn!==''&&hash_equals((string)($_SESSION['google_state']??''),$stateIn));
 if($errIn!==''||!empty($_GET['error'])){
  if($db&&$claim==='claimed')ah_oauth_pending_finish($db,'google',$stateIn,'failed');
  try{ah_oauth_log(ah_db($config),'google','provider_error',bin2hex(random_bytes(6)),$stateIn!=='',0,0,$errIn?:'error');}catch(Throwable $e){}
  if($isApp)ah_app_error_page('Google login failed.','GO-PROVIDER');
  http_response_code(400);exit('Google login failed');}
 if($codeIn===''||!$stateValid){
  if($db&&$claim==='claimed')ah_oauth_pending_finish($db,'google',$stateIn,'failed');
  if($isApp)ah_app_error_page('Google sign-in expired.','GO-STATE');
  http_response_code(400);exit('Google login failed');}
 // Judge ronde1: clear one-time state before releasing the
 // session lock for curl; reopen after curl so email/uid/
 // regenerate writes below actually persist.
 unset($_SESSION['google_state'],$_SESSION['oauth_payload'],$_SESSION['oauth_claimed_state'],$_SESSION['oauth_state_valid']);
 if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
 $ch=curl_init('https://oauth2.googleapis.com/token');ah_curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>15,CURLOPT_POSTFIELDS=>http_build_query(['code'=>$codeIn,'client_id'=>$cid,'client_secret'=>$secret,'redirect_uri'=>$redirect,'grant_type'=>'authorization_code'])]);$tok=json_decode((string)curl_exec($ch),true);
 if(empty($tok['access_token'])){$err=preg_replace('/[^A-Za-z0-9_.-]/','',(string)($tok['error']??'no_token'));
  if($db&&$claim==='claimed')ah_oauth_pending_finish($db,'google',$stateIn,'failed');
  try{ah_oauth_log(ah_db($config),'google','exchange',bin2hex(random_bytes(6)),1,1,0,$err);}catch(Throwable $e){}
  if($isApp)ah_app_error_page('Google login failed.','GO-EXCHANGE-'.$err,502);
  http_response_code(502);exit('Google login failed');}
 $u=null;
 for($tryU=0;$tryU<2;$tryU++){
  $ch=curl_init('https://www.googleapis.com/oauth2/v3/userinfo');ah_curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>8,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$tok['access_token']]]);$u=json_decode((string)curl_exec($ch),true);
  if(is_array($u)&&!empty($u['sub']))break;
 }
 if(!is_array($u)||empty($u['sub'])){
  if($db&&$claim==='claimed')ah_oauth_pending_finish($db,'google',$stateIn,'failed');
  if($isApp)ah_app_error_page('Google login failed.','GO-USER',502);
  http_response_code(502);exit('Google login failed');}
 if(session_status()!==PHP_SESSION_ACTIVE)session_start();
 unset($_SESSION['google_state'],$_SESSION['oauth_payload'],$_SESSION['oauth_claimed_state'],$_SESSION['oauth_state_valid']);
 $verified=isset($u['email_verified'])&&in_array($u['email_verified'],[true,'true',1,'1'],true);
 $gEmail=$verified?($u['email']??''):'';$gName=$u['name']??'';
 $_SESSION['google_email']=$gEmail;$_SESSION['google_name']=$gName;$_SESSION['google_avatar']=$u['picture']??'';
 try{
  if(!$db)$db=ah_db($config);
  if($purpose==='hub'){
   $hub=ah_hub_oauth_resolve($db,'google',(string)($u['sub']??''),$gEmail,$gName,
    $gEmail!==''?explode('@',$gEmail)[0]:$gName,$verified);
   $_SESSION['hub_uid']=(int)$hub['id'];$_SESSION['hub_username']=$hub['username'];
   $_SESSION['uid']=(int)$hub['id'];$_SESSION['email']=$hub['email'];
   if(session_status()===PHP_SESSION_ACTIVE)session_regenerate_id(true);
   if($claim==='claimed')ah_oauth_pending_finish($db,'google',$stateIn,'completed');
   if($isApp){unset($_SESSION['app_handoff']);
    $opts=['purpose'=>'hub','hub_username'=>$hub['username']];
    if($appState==='')$opts['direct_token']=ah_hub_issue_session($db,(int)$hub['id']);
    ah_handoff_redirect($db,(int)$hub['id'],$hub['email'],$hub['display_name'],'Google','','','','',$opts);}
   header('Location: /index.html#hub');exit;
  }
  if($purpose==='agent'){
   // Bound hub account only; callback never switches hub session.
   $hub=$appState!==''?ah_hub_bind_verify($db,$appState):null;
   if(!$hub&&$oauthBind>0&&!empty($_SESSION['hub_uid'])
      &&(int)$_SESSION['hub_uid']===$oauthBind)
    $hub=ah_hub_by_id($db,$oauthBind);
   if(!$hub&&!empty($_SESSION['hub_uid'])&&$appState==='')
    $hub=ah_hub_by_id($db,(int)$_SESSION['hub_uid']);
   if(!$hub)ah_app_error_page('Sign in to Agent Hub first, then connect Gemini.','GO-BIND');
   $provUid=ah_resolve_user($db,$gEmail,'google',(string)($u['sub']??''),'',$verified);
   [$agentId,$paid]=ah_provider_link_agent($db,(int)$hub['id'],'Gemini',$provUid,
    (string)($u['sub']??''),$gEmail,$gName!==''?$gName:'Gemini');
   if($claim==='claimed')ah_oauth_pending_finish($db,'google',$stateIn,'completed');
   if($isApp){unset($_SESSION['app_handoff']);
    ah_handoff_redirect($db,(int)$hub['id'],$gEmail,'Gemini Agent','Gemini','','','','',
     ['purpose'=>'agent','hub_username'=>$hub['username'],
      'hub_user_id'=>(int)$hub['id'],'agent_id'=>$agentId]);}
   header('Location: /index.html#hub');exit;
  }
  // Legacy pre-v2 app login (provider account = session).
  $_SESSION['uid']=ah_resolve_user($db,$gEmail,'google',(string)($u['sub']??''),'',$verified);
  if(session_status()===PHP_SESSION_ACTIVE)session_regenerate_id(true);
  ah_set_display_name($db,$_SESSION['uid'],$gName);
  if($gEmail===''){ $st=$db->prepare('SELECT email FROM users WHERE id=?');$st->execute([$_SESSION['uid']]);$gEmail=$st->fetchColumn()?:'';$_SESSION['google_email']=$gEmail; }$_SESSION['email']=$gEmail;
  // v2.0.5: legacy agent row is 'Gemini Agent', never the person's
  // name; rename an existing legacy row too.
  try{$q=$db->prepare("SELECT id,name FROM agents WHERE user_id=? AND detail LIKE 'Gemini|%'");$q->execute([$_SESSION['uid']]);foreach($q->fetchAll(PDO::FETCH_ASSOC) as $ar)ah_rename_provider_agent($db,(int)$_SESSION['uid'],(int)$ar['id'],'Gemini',(string)$ar['name']);}catch(Exception $e){}
  $st=$db->prepare("INSERT INTO agents(user_id,name,detail,visibility) SELECT ?,'Gemini Agent','Gemini|—','Private' WHERE NOT EXISTS(SELECT 1 FROM agents WHERE user_id=? AND detail LIKE 'Gemini|%')");$st->execute([$_SESSION['uid'],$_SESSION['uid']]);
  if($claim==='claimed')ah_oauth_pending_finish($db,'google',$stateIn,'completed');
  if(!empty($_SESSION['app_handoff'])){unset($_SESSION['app_handoff']);ah_handoff_redirect($db,$_SESSION['uid'],$gEmail,'Gemini Agent','Gemini');}
 }catch(Throwable $e){
  if($e->getMessage()==='email_registered'){
   if($db&&$claim==='claimed')ah_oauth_pending_finish($db,'google',$stateIn,'failed');
   ah_app_error_page('This email is already registered. Sign in with your original method first, then connect Google in the app.','GO-EMAIL-REGISTERED',409);
  }
  if($e->getMessage()==='identity_ambiguous'){
   if($db&&$claim==='claimed')ah_oauth_pending_finish($db,'google',$stateIn,'failed');
   ah_app_error_page('This email matches more than one Agent Hub account. Sign in with your original method first.','GO-AMBIGUOUS',409);
  }
  if($db&&$claim==='claimed')ah_oauth_pending_finish($db,'google',$stateIn,'failed');
  try{ah_oauth_log(ah_db($config),'google','db',bin2hex(random_bytes(6)),1,1,0,get_class($e));}catch(Throwable $e2){}
  if($isApp)ah_app_error_page('Google login failed.','GO-DB-'.ah_db_err_code($e),502);
  http_response_code(502);exit('Google login failed');}
 header('Location: /index.html#hub');exit;
}
// connect
$purpose=is_string($_GET['purpose']??null)?strtolower(trim($_GET['purpose'])):'';
if($purpose!==''&&!in_array($purpose,['hub','agent'],true))ah_app_error_page('Invalid purpose.','GO-PURPOSE');
$isApp=($_GET['app']??'')==='1';
if($isApp)$_SESSION['app_handoff']=1;else unset($_SESSION['app_handoff']);
$db=null;try{$db=ah_db($config);}catch(Throwable $e){}
$pendingPurpose=$purpose!==''?$purpose.':google':'';
$bindUid=0;
$authStateIn=is_string($_GET['auth_state']??null)?$_GET['auth_state']:'';
if($isApp&&$authStateIn!==''){
 try{
  if(!ah_register_pending($db,$pendingPurpose))
   ah_app_error_page('Sign-in could not start.','AUTH-REGISTER');
  $bindRow=ah_pending_bind($db,$authStateIn);
  if($bindRow){
   $bp=(string)($bindRow['purpose']??'');
   if($pendingPurpose===''&&strpos($bp,':')!==false)
    $pendingPurpose=$bp;
   elseif($pendingPurpose===''&&in_array($bp,['google','google_bridge'],true))
    $pendingPurpose=$bp; // explicit legacy app flow only
   $bindUid=(int)($bindRow['bind_user_id']??0);
  }
 }catch(Throwable $e){ah_app_error_page('Sign-in could not start.','AUTH-REGISTER');}
}
if($purpose==='agent'||strpos($pendingPurpose,'agent:')===0){
 $pendingPurpose='agent:google';
 if($bindUid<=0&&empty($_SESSION['hub_uid']))
  ah_app_error_page('Sign in to Agent Hub first, then connect Gemini.','GO-BIND');
 if($bindUid<=0)$bindUid=(int)$_SESSION['hub_uid'];
}
if($purpose==='hub')$pendingPurpose='hub:google';
// v2.0.3 (Joe): Google sign-in = sign-up, same method, username
// from the email prefix. No purpose + no explicit legacy pending
// defaults to Hub instead of the legacy provider partition.
if($pendingPurpose==='')$pendingPurpose='hub:google';
$_SESSION['google_purpose']=$pendingPurpose;
$_SESSION['google_state']=bin2hex(random_bytes(16));
if($isApp||$pendingPurpose!==''){
 $saved=false;
 try{$saved=ah_oauth_pending_save($db,'google',$_SESSION['google_state'],$pendingPurpose,$bindUid,$isApp?1:0);}catch(Throwable $e){}
 if(!$saved)ah_app_error_page('Sign-in could not start.','GO-REGISTER',502);
}
header('Location: https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query(['client_id'=>$cid,'redirect_uri'=>$redirect,'response_type'=>'code','scope'=>'openid email profile','state'=>$_SESSION['google_state'],'prompt'=>'select_account']));
