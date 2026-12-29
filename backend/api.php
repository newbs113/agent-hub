<?php
header('Content-Type: application/json');
// Perf: method enforcement FIRST, before session/config/libs/DB.
// A 405 previously paid full bootstrap + PDO connect (seconds on
// shared hosting). Headers mirror ah_security_headers(false).
$ahActionEarly=is_string($_GET['action']??null)?$_GET['action']:'';
$ahMethodEarly=strtoupper((string)($_SERVER['REQUEST_METHOD']??'GET'));
$ahMethodsEarly=[
 'hub_signup'=>['POST'],'hub_login'=>['POST'],'hub_me'=>['GET','POST'],
 'hub_logout'=>['POST'],'bridge_poll'=>['POST'],'bridge_reply'=>['POST'],
 'bridge_issue'=>['POST'],'bridge_revoke'=>['POST'],'bridge_status'=>['POST'],
 'oauth_state'=>['POST'],'provider_bind'=>['POST'],'github_bind'=>['POST'],
 'exchange'=>['POST'],'sync'=>['GET'],'provider_login'=>['POST'],
 'logout'=>['POST'],'me'=>['GET'],
 'agents'=>['GET','POST','DELETE'],'spaces'=>['GET','POST','DELETE'],
 'projects'=>['GET','POST','DELETE'],'media'=>['GET','POST','DELETE'],
 'delete_records'=>['POST'],'messages'=>['GET','POST'],
 'join_space'=>['POST'],'leave_space'=>['POST'],
 'space_agent'=>['GET','POST','DELETE'],'space_agents'=>['GET','POST','DELETE'],
 'discover'=>['GET'],'file'=>['GET'],
 'use_project'=>['POST'],'download_media'=>['POST'],'upload'=>['POST'],
 'merge_consent'=>['GET','POST'],
 'unlink_identity'=>['GET','POST'],'provider_accounts'=>['GET','POST'],
 'agent_optin'=>['GET','POST'],'agent_key'=>['GET','POST'],
 'report'=>['POST'],'block_user'=>['POST'],'blocked_users'=>['GET','POST'],
 'feedback'=>['POST'],'delete_account'=>['POST'],
];
if(isset($ahMethodsEarly[$ahActionEarly])&&!in_array($ahMethodEarly,$ahMethodsEarly[$ahActionEarly],true)){
 header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'");
 header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=(), interest-cohort=()');
 header('Referrer-Policy: no-referrer');header('X-Content-Type-Options: nosniff');
 header('X-Frame-Options: DENY');
 if((!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off')||strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO']??''))==='https')
  header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
 header('Allow: '.implode(', ',$ahMethodsEarly[$ahActionEarly]));
 http_response_code(405);
 echo json_encode(['error'=>'method','error_code'=>'method_not_allowed']);exit;
}
// v2.0.9 perf P0: Bearer requests skip the PHP session entirely
// (session_start locks + serializes every poll/sync on shared
// hosting). Cookie/web flows keep the session as before.
$ahBearerIn=trim((string)($_SERVER['HTTP_AUTHORIZATION']??''));
if(stripos($ahBearerIn,'Bearer ')!==0&&!empty($_COOKIE['agenthub'])){
 session_name('agenthub');session_set_cookie_params(['path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Lax']);session_start();
}else $_SESSION=[];
$cfg=require __DIR__.'/config.php';require __DIR__.'/session_lib.php';require __DIR__.'/agent_lib.php';require __DIR__.'/bridge_lib.php';
ah_security_headers(false);
try{$db=ah_db($cfg);}
catch(Exception $e){http_response_code(500);echo json_encode(['error'=>'database']);exit;}
$rawIn=json_decode(file_get_contents('php://input'),true);
$in=is_array($rawIn)?$rawIn:[];
$action=is_string($_GET['action']??null)?$_GET['action']:'';
function ah_s($v,$def=''){return is_scalar($v)?(string)$v:$def;}
// v2.1.1 Brief15 addendum (Qwen P1): method enforcement. GET is
// read-only/idempotent only; every mutation requires POST/DELETE
// (PUT/PATCH/OPTIONS -> 405, incl. Discover which stays read-only).
// SameSite=Lax does not stop top-level GET, so a mutating action
// reached via GET must never execute.
$ahMethod=strtoupper((string)($_SERVER['REQUEST_METHOD']??'GET'));
$ahMethods=[
 'hub_signup'=>['POST'],'hub_login'=>['POST'],'hub_me'=>['GET','POST'],
 'hub_logout'=>['POST'],'bridge_poll'=>['POST'],'bridge_reply'=>['POST'],
 'bridge_issue'=>['POST'],'bridge_revoke'=>['POST'],'bridge_status'=>['POST'],
 'oauth_state'=>['POST'],'provider_bind'=>['POST'],'github_bind'=>['POST'],
 'exchange'=>['POST'],'sync'=>['GET'],'provider_login'=>['POST'],
 'logout'=>['POST'],'me'=>['GET'],
 'agents'=>['GET','POST','DELETE'],'spaces'=>['GET','POST','DELETE'],
 'projects'=>['GET','POST','DELETE'],'media'=>['GET','POST','DELETE'],
 'delete_records'=>['POST'],'messages'=>['GET','POST'],
 'join_space'=>['POST'],'leave_space'=>['POST'],
 'space_agent'=>['GET','POST','DELETE'],'space_agents'=>['GET','POST','DELETE'],
 'discover'=>['GET'],'file'=>['GET'],
 'use_project'=>['POST'],'download_media'=>['POST'],'upload'=>['POST'],
 'merge_consent'=>['GET','POST'],
 'unlink_identity'=>['GET','POST'],'provider_accounts'=>['GET','POST'],
 'agent_optin'=>['GET','POST'],'agent_key'=>['GET','POST'],
 'report'=>['POST'],'block_user'=>['POST'],'blocked_users'=>['GET','POST'],
 'feedback'=>['POST'],'delete_account'=>['POST'],
];
if(isset($ahMethods[$action])&&!in_array($ahMethod,$ahMethods[$action],true)){
 header('Allow: '.implode(', ',$ahMethods[$action]));
 http_response_code(405);
 echo json_encode(['error'=>'method','error_code'=>'method_not_allowed']);exit;
}
// v1.7.4 CSRF: cookie-fallback mutations reject cross-site (Bearer
// requests are not ambient, exempt). Brief15: cookie mutations also
// require a non-simple Content-Type (JSON, or multipart for upload)
// so a cross-site simple form/fetch cannot forge them even when
// Sec-Fetch/Origin headers are absent.
if(ah_bearer()===''&&in_array($ahMethod,['POST','DELETE','PUT','PATCH'],true)){
 $ahCt=strtolower(trim(explode(';',(string)($_SERVER['CONTENT_TYPE']??''))[0]));
 $ahCtOk=$action==='upload'?$ahCt==='multipart/form-data':$ahCt==='application/json';
 if(ah_cross_site()||!$ahCtOk){http_response_code(403);echo json_encode(['error'=>'csrf']);exit;}
}
function out($d,$c=200){http_response_code($c);echo json_encode($d);exit;}
function hubRowOrNull(){
 global $db;$b=ah_bearer();
 if($b!=='')return ah_hub_auth_token($db,$b);
 if(!empty($_SESSION['hub_uid']))return ah_hub_by_id($db,(int)$_SESSION['hub_uid']);
 return null;
}
function uidOrNull(){
 global $db;$b=ah_bearer();
 if($b!==''){
  $hub=ah_hub_auth_token($db,$b);
  if($hub)return (int)$hub['id'];
  $st=$db->prepare('SELECT user_id FROM native_sessions WHERE token_hash=? AND expires>? AND auth_flow=\'code_pkce\'');
  $st->execute([hash('sha256',$b),time()]);$r=$st->fetch(PDO::FETCH_ASSOC);
  return $r?(int)$r['user_id']:null;
 }
 if(!empty($_SESSION['hub_uid']))return (int)$_SESSION['hub_uid'];
 return empty($_SESSION['uid'])?null:(int)$_SESSION['uid'];
}
function uid(){
 // v2.0.0: uid() is the HUB id for hub sessions. Every content
 // query below scopes user_id=uid, so agents/spaces/projects/
 // media/keys/GitHub all belong to the hub account, never to a
 // provider login. Legacy native tokens still resolve to their
 // legacy provider row (isolated, no hub data visible).
 $u=uidOrNull();
 if($u===null)out(['error'=>'login'],401);
 return $u;
}
function ah_session_email($db,$u){
 // v2: owner/sender stamp = hub username (never provider email).
 // Legacy provider sessions keep their stamped email label.
 $hub=ah_hub_by_id($db,(int)$u);
 if($hub)return (string)$hub['username'];
 $b=ah_bearer();
 if($b!==''){
  try{$st=$db->prepare('SELECT email FROM native_sessions WHERE token_hash=? AND user_id=?');
   $st->execute([hash('sha256',$b),(int)$u]);$e=(string)$st->fetchColumn();
   if($e!=='')return $e;}catch(Exception $e){}
 }
 try{$st=$db->prepare('SELECT email FROM users WHERE id=?');
  $st->execute([(int)$u]);return (string)$st->fetchColumn();
 }catch(Exception $e){return '';}
}
function ah_space_members_table($db){ah_hot_ddl($db,'CREATE TABLE IF NOT EXISTS space_members(space_id INT NOT NULL,user_id INT NOT NULL,joined_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY(space_id,user_id),INDEX(user_id))');}
// v1.6.5: POST spaces/projects normalizes the detail visibility field
// to the visibility column so the two can never diverge on new writes.
// Existing rows keep their owner-chosen visibility untouched.
function ah_set_detail_vis($detail,$vis){$p=explode('|',(string)$detail);while(count($p)<2)$p[]='';$p[1]=$vis;return implode('|',$p);}
// v2.0.5: Public visibility is case/space-insensitive everywhere
// (Discover already was; join/access/sync demanded exact 'Public',
// so a legacy ' public ' space showed in Discover but 403'd join).
function ah_is_public_vis($vis){
 return strtolower(trim((string)$vis))==='public';
}
// v2.0.7 orphan guard: valid owner = live hub_users row OR live
// pre-v2 legacy users row (not a deleted hub's leftover shadow row).
function ah_valid_owner($db,$ownerUid){
 $ownerUid=(int)$ownerUid;if($ownerUid<=0)return false;
 if(ah_hub_by_id($db,$ownerUid))return true;
 try{$st=$db->prepare('SELECT pass_hash FROM users WHERE id=?');
  $st->execute([$ownerUid]);$ph=$st->fetchColumn();
  return $ph!==false&&(string)$ph!=='hub-account';
 }catch(Exception $e){return false;}
}
function ah_space_access($db,$sid,$u){
 // Owner always. Member only while the space stays Public and its
 // owner still exists: turning Private or deleting owner revokes access.
 $st=$db->prepare('SELECT id,user_id,name,detail,visibility FROM spaces WHERE id=?');$st->execute([$sid]);
 $sp=$st->fetch(PDO::FETCH_ASSOC);if(!$sp)return null;
 if((int)$sp['user_id']===$u){$sp['mine']=1;return $sp;}
 if(!ah_valid_owner($db,(int)$sp['user_id']))return null;
 if(ah_blocked_between($db,$u,(int)$sp['user_id']))return null;
 if(!ah_is_public_vis($sp['visibility']))return null;
 ah_space_members_table($db);
 $st=$db->prepare('SELECT 1 FROM space_members WHERE space_id=? AND user_id=?');$st->execute([$sid,$u]);
 if(!$st->fetchColumn())return null;
 $sp['mine']=0;return $sp;
}


// v2.0.6: PDO/MySQL returns ids as strings, SQLite as ints; the
// client must see one type. Cast known id/count fields to int
// (joined/online stay boolean, mine stays int 0/1).
function ah_int_fields($rows,$fields=['id','user_id','space_id','agent_id','agent_owner_id','owner_id','added_by','created','mine','legacy','provider_account_id','file_ok']){
 foreach($rows as &$r)foreach($fields as $f)
  if(array_key_exists($f,$r)&&$r[$f]!==null)$r[$f]=(int)$r[$f];
 unset($r);return $rows;
}
function ah_space_agent_public($rows,$viewer){
 $out=[];
 foreach($rows as $r){
  if((int)$r['agent_owner_id']!==(int)$viewer)continue; // v2.1.2 own only
  // provider_email is the agent owner's private distinguisher:
  // only the agent owner themselves sees it in a shared Space.
  if((int)$r['agent_owner_id']!==(int)$viewer)unset($r['provider_email']);
  $r['mine']=(int)$r['agent_owner_id']===(int)$viewer;
  $r['agent_id']=(int)$r['agent_id'];
  $r['agent_owner_id']=(int)$r['agent_owner_id'];
  $r['owner_id']=(int)$r['owner_id'];
  $r['added_by']=(int)$r['added_by'];$r['created']=(int)$r['created'];
  $r['provider_account_id']=(int)$r['provider_account_id'];
  $r['public_mention_optin']=0;
  $r['owner_username']=strpos((string)($r['owner_username']??''),'@')===false
   ?(string)($r['owner_username']??''):''; // never an email
  $r['has_key']=(bool)$r['has_key'];
  $out[]=$r;
 }
 return $out;
}


// ================= v2.0.0 Hub account endpoints =================
// POST api.php?action=hub_signup {username,display_name,email,password}
// POST api.php?action=hub_login  {username_or_email,password}
// GET/POST api.php?action=hub_me     (Bearer hub token)
// POST api.php?action=hub_logout     (Bearer hub token, {all:1} optional)
// Signup/login response: {ok,token,hub:{id,username,display_name,
// email,github_login,plan}}. Token stored server-side as SHA-256.
if(in_array($action,['hub_signup','hub_login','hub_me','hub_logout'],true)){
 header('Cache-Control: no-store');
 if($action==='hub_me'){
  $hub=hubRowOrNull();
  if(!$hub)out(['error'=>'login'],401);
  out(['ok'=>true,'hub'=>ah_hub_public($db,$hub)]);
 }
 if(($_SERVER['REQUEST_METHOD']??'')!=='POST')out(['error'=>'method'],405);
 if($action==='hub_logout'){
  $b=ah_bearer();$hub=hubRowOrNull();
  if($b!==''&&!$hub)out(['error'=>'login'],401);
  if($hub&&!empty($in['all']))
   $db->prepare('DELETE FROM hub_sessions WHERE hub_user_id=?')->execute([(int)$hub['id']]);
  elseif($b!=='')
   $db->prepare('DELETE FROM hub_sessions WHERE token_hash=?')->execute([hash('sha256',$b)]);
  unset($_SESSION['hub_uid']);
  if($hub&&!empty($_SESSION['uid'])&&(int)$_SESSION['uid']===(int)$hub['id'])
   unset($_SESSION['uid'],$_SESSION['email']);
  out(['ok'=>true]);
 }
 if($action==='hub_signup'){
  if(!ah_rate_ok($db,'hub_signup',30))out(['error'=>'too many requests'],429); // v2.0.3: 10/min/IP blocked legit other-account signup on shared IP
  $username=trim(ah_s($in['username']??''));
  $display=ah_hub_clean_display(ah_s($in['display_name']??''),$username);
  $email=ah_norm_email(ah_s($in['email']??''));
  $pw=ah_s($in['password']??'');
  if(!ah_hub_valid_username($username))
   out(['error'=>'username must be 3-32 chars: letters, numbers, _ . -'],422);
  if($email===''||strlen($email)>190||!filter_var($email,FILTER_VALIDATE_EMAIL))
   out(['error'=>'valid email required'],422);
  if(strlen($pw)<8||strlen($pw)>128)
   out(['error'=>'password must be 8-128 chars'],422);
  try{
   $hub=ah_hub_create($db,$username,$display,$email,ah_hub_password_hash($pw),true);
  }catch(Exception $e){
   if($e->getMessage()==='username_taken')out(['error'=>'username taken, pick another or sign in'],409);
   if($e->getMessage()==='email_taken')out(['error'=>'email already registered, sign in instead'],409);
   out(['error'=>'signup failed'],500);
  }
  $tok=ah_hub_issue_session($db,(int)$hub['id']);
  out(['ok'=>true,'token'=>$tok,'hub'=>ah_hub_public($db,$hub)]);
 }
 // hub_login
 if(!ah_rate_ok($db,'hub_login',30))out(['error'=>'too many requests'],429);
 $ident=trim(ah_s($in['username_or_email']??($in['username']??($in['email']??''))));
 $pw=ah_s($in['password']??'');
 if($ident===''||strlen($ident)>190||$pw===''||strlen($pw)>128)
  out(['error'=>'invalid credentials'],401);
 if(!ah_rate_hit($db,hash('sha256','hub_login_acct|'.strtolower($ident)),10))
  out(['error'=>'too many requests'],429);
 // v2.0.3 ROOT: v2.0.2 shipped pass_hash='' inside a single-quoted
 // string -> PHP parse error, EVERY api.php endpoint dead.
 $st=$db->prepare("SELECT * FROM hub_users WHERE username_lc=? OR email_lc=? ORDER BY (pass_hash IS NULL OR pass_hash='') ASC, id ASC LIMIT 1");
 $st->execute([strtolower($ident),ah_norm_email($ident)]);
 $hub=$st->fetch(PDO::FETCH_ASSOC);
 // Timing equalization: unknown/OAuth-only accounts verify against
 // a dummy Argon2id hash; error is identical either way.
 $dummy='$argon2id$v=19$m=65536,t=4,p=1$bk5CVWpWOHdNODBZakpjZQ$8he7grvLrYfOEf76BgcKsbyRqv8hzx84J7z/ozSlgqw';
 $hash=($hub&&!empty($hub['pass_hash']))?(string)$hub['pass_hash']:$dummy;
 $okPw=password_verify($pw,$hash);
 if(!$hub||empty($hub['pass_hash'])||!$okPw){
  ah_audit($db,'hub_login_failed','ident_hash='.substr(hash('sha256',strtolower($ident)),0,16));
  out(['error'=>'invalid credentials'],401);
 }
 if(password_needs_rehash($hash,defined('PASSWORD_ARGON2ID')?PASSWORD_ARGON2ID:PASSWORD_BCRYPT)){
  try{$db->prepare('UPDATE hub_users SET pass_hash=?,updated_at=? WHERE id=?')
    ->execute([ah_hub_password_hash($pw),time(),(int)$hub['id']]);}catch(Exception $e){}
 }
 $tok=ah_hub_issue_session($db,(int)$hub['id']);
 ah_audit($db,'hub_login','hub='.(int)$hub['id']);
 out(['ok'=>true,'token'=>$tok,'hub'=>ah_hub_public($db,$hub)]);
}

if(strpos($action,'bridge_')===0){
 ah_bridge_tables($db);
 if($action==='bridge_poll'||$action==='bridge_reply'){
  $auth=ah_bridge_auth($db,ah_bearer());if(!$auth)out(['error'=>'bridge auth'],401);
  if(!ah_rate_ok_user($db,$action,120,(int)$auth['user_id']))out(['error'=>'too many requests'],429);
  if($action==='bridge_poll'){ $j=ah_bridge_poll($db,$auth); out($j?array_merge(['ok'=>true],$j):['ok'=>true,'job_id'=>0]); }
  $ok=ah_bridge_reply($db,$auth,(int)($in['job_id']??0),(string)($in['nonce']??''),(string)($in['text']??''));
  out(['ok'=>$ok],$ok?200:409);
 }
 $u=uid();
 if(!ah_rate_ok_user($db,$action,30,$u))out(['error'=>'too many requests'],429);
 $prov=strtolower(trim($in['provider']??''));$name=substr(trim($in['name']??''),0,190);
 // v2.0.5: bridge agent_name is the provider-agent label too.
 $bridgeLabel=ah_provider_agent_label($prov);
 if($action==='bridge_issue'){
  if(!in_array($prov,['gemini','claude','muse'],true))out(['error'=>'agent'],422);
  $agentId=(int)($in['agent_id']??0);
  if($agentId>0){
   $q=$db->prepare('SELECT name FROM agents WHERE id=? AND user_id=?');
   $q->execute([$agentId,$u]);$an=(string)$q->fetchColumn();
   if($an==='')out(['error'=>'agent'],422);
  }
  $name=$bridgeLabel;
  if($agentId>0)$db->prepare('UPDATE bridge_tokens SET revoked=1 WHERE user_id=? AND provider=? AND agent_name=? AND agent_id=?')->execute([$u,$prov,$name,$agentId]);
  else $db->prepare('UPDATE bridge_tokens SET revoked=1 WHERE user_id=? AND provider=? AND agent_name=?')->execute([$u,$prov,$name]);
  $tok=ah_bridge_issue($db,$u,$prov,$name,$agentId);out(['ok'=>true,'token'=>$tok,'mode'=>'bridge','agent_id'=>$agentId]);
 }
 if($action==='bridge_revoke'){
  $agentId=(int)($in['agent_id']??0);
  if($agentId>0)$db->prepare('UPDATE bridge_tokens SET revoked=1 WHERE user_id=? AND provider=? AND agent_name IN (?,?) AND agent_id=?')->execute([$u,$prov,$name,$bridgeLabel,$agentId]);
  else $db->prepare('UPDATE bridge_tokens SET revoked=1 WHERE user_id=? AND provider=? AND agent_name IN (?,?)')->execute([$u,$prov,$name,$bridgeLabel]);
  out(['ok'=>true]);
 }
 if($action==='bridge_status'){
  $q=$db->prepare('SELECT provider,agent_name,last_seen,expires,agent_id FROM bridge_tokens WHERE user_id=? AND revoked=0 AND expires>?');
  $q->execute([$u,time()]);$toks=$q->fetchAll(PDO::FETCH_ASSOC);
  foreach($toks as &$tk){$lb=ah_provider_agent_label($tk['provider']);
   if($lb!=='')$tk['agent_name']=$lb;}unset($tk);
  out(['ok'=>true,'tokens'=>$toks]);
 }
 out(['error'=>'action'],404);
}

if($action==='oauth_state'||$action==='provider_bind'){
 // v2.0.0: register state+PKCE for an OAuth flow.
 // {provider:google|github|claude, purpose:hub|agent,
 //  auth_state, code_challenge, code_challenge_method:S256}
 // purpose=hub: pre-login, creates/logs into a Hub account.
 // purpose=agent: REQUIRES hub Bearer; pending row is bound to
 // that hub id + hub session token hash, so the provider callback
 // links into that hub account and can never switch it.
 // Legacy (no purpose, provider google) keeps v1.9.4 behaviour.
 if(!ah_rate_ok($db,'oauth_state',60))out(['error'=>'too many requests'],429);
 $provider=strtolower(trim(ah_s($in['provider']??'google','google')));
 if(!in_array($provider,['google','github','claude'],true))out(['error'=>'provider'],422);
 $purpose=strtolower(trim(ah_s($in['purpose']??'')));
 if($action==='provider_bind')$purpose='agent';
 if($purpose!==''&&!in_array($purpose,['hub','agent'],true))out(['error'=>'purpose'],422);
 if($purpose==='hub'&&$provider==='claude')out(['error'=>'purpose'],422);
 $bindUid=0;$bindHash='';
 if($purpose==='agent'){
  $hub=hubRowOrNull();
  if(!$hub||ah_bearer()==='')out(['error'=>'hub login required'],401);
  $bindUid=(int)$hub['id'];$bindHash=hash('sha256',ah_bearer());
 }
 $flavor=(ah_s($in['flavor']??'')==='bridge')?'bridge':'api';
 $pendingPurpose=$purpose!==''?$purpose.':'.$provider
  :($flavor==='bridge'?'google_bridge':'google');
 if($purpose===''&&$provider!=='google')out(['error'=>'purpose required'],422);
 $state=trim(ah_s($in['auth_state']??''));$ch=trim(ah_s($in['code_challenge']??''));
 if(ah_s($in['code_challenge_method']??'')!=='S256')out(['error'=>'state'],422);
 if(strlen($state)<32||strlen($state)>128||strlen($ch)<32||strlen($ch)>128)out(['error'=>'state'],422);
 if(!preg_match('/^[A-Za-z0-9_-]+$/',$state)||!preg_match('/^[A-Za-z0-9_-]+$/',$ch))out(['error'=>'state'],422);
 $h=hash('sha256',$state);
 $st=$db->prepare('SELECT code_challenge,expires,consumed,bind_user_id,purpose FROM auth_pending WHERE state_hash=?');$st->execute([$h]);$ex=$st->fetch(PDO::FETCH_ASSOC);
 if($ex&&(int)$ex['expires']>time()&&!(int)$ex['consumed']){
  if((int)$ex['bind_user_id']!==$bindUid
     ||(string)($ex['purpose']??'')!==$pendingPurpose
     ||!hash_equals((string)$ex['code_challenge'],$ch))
   out(['error'=>'state in use'],409);
 }else{
  if($ex)$db->prepare('DELETE FROM auth_pending WHERE state_hash=?')->execute([$h]);
  $db->prepare('INSERT INTO auth_pending(state_hash,code_challenge,expires,consumed,bind_user_id,bind_token_hash,purpose) VALUES(?,?,?,0,?,?,?)')
     ->execute([$h,$ch,time()+600,$bindUid,$bindHash,$pendingPurpose]);
 }
 out(['ok'=>true,'provider'=>$provider,'purpose'=>$purpose]);
}
if($action==='github_bind'){
 // v2: bind GitHub Connect/Switch (Settings) to the HUB account.
 $hub=hubRowOrNull();$b=ah_bearer();
 if(!$hub||$b==='')out(['error'=>'hub login required'],401);
 $u=(int)$hub['id'];
 $state=trim($in['auth_state']??'');$ch=trim($in['code_challenge']??'');
 if(strlen($state)<32||strlen($ch)<32||strlen($ch)>128)out(['error'=>'state'],422);
 $h=hash('sha256',$state);
 $st=$db->prepare('SELECT bind_user_id,expires FROM auth_pending WHERE state_hash=?');$st->execute([$h]);$ex=$st->fetch(PDO::FETCH_ASSOC);
 if($ex&&(int)$ex['expires']>time()&&(int)$ex['bind_user_id']!==$u)out(['error'=>'state in use'],409);
 $db->prepare('DELETE FROM auth_pending WHERE state_hash=?')->execute([$h]);
 $db->prepare('INSERT INTO auth_pending(state_hash,code_challenge,expires,consumed,bind_user_id,bind_token_hash,purpose) VALUES(?,?,?,0,?,?,?)')
    ->execute([$h,$ch,time()+600,$u,hash('sha256',$b),'agent:github']);
 out(['ok'=>true,'provider'=>'github','purpose'=>'agent']);
}
if($action==='exchange'){
 if(!ah_rate_ok($db,'exchange',60))out(['error'=>'too many requests'],429);
 // v1.6.7 P0-1: legacy token exchange is gone (410). Code is
 // one-time, TTL 300s, bound to PKCE S256 challenge from connect.
 if(isset($in['token']))out(['error'=>'reauth_required'],410);
 $code=trim($in['code']??'');$verifier=trim($in['code_verifier']??'');
 if($code===''||strlen($verifier)<32)out(['error'=>'code'],422);
 $st=$db->prepare('SELECT * FROM handoffs WHERE token_hash=? AND expires>?');
 $st->execute([hash('sha256',$code),time()]);$h=$st->fetch(PDO::FETCH_ASSOC);
 if(!$h||empty($h['code_challenge']))out(['error'=>'expired'],401);
 $calc=ah_b64url(hash('sha256',$verifier,true));
 if(!hash_equals((string)$h['code_challenge'],$calc)){
  $db->prepare('DELETE FROM handoffs WHERE token_hash=?')->execute([hash('sha256',$code)]);
  out(['error'=>'verifier'],401);
 }
 $del=$db->prepare('DELETE FROM handoffs WHERE token_hash=? AND expires>?');
 $del->execute([hash('sha256',$code),time()]);
 if($del->rowCount()!==1)out(['error'=>'expired'],401); // atomic single-use
 $hPurpose=(string)($h['purpose']??'');
 if($hPurpose==='hub'){
  $hub=ah_hub_by_id($db,(int)($h['hub_user_id']??$h['user_id']));
  if(!$hub)out(['error'=>'expired'],401);
  $nt=ah_hub_issue_session($db,(int)$hub['id']);
  out(['ok'=>true,'purpose'=>'hub','token'=>$nt,'hub'=>ah_hub_public($db,$hub),
       'provider'=>$h['provider']??'','github_login'=>$h['github_login']??'']);
 }
 if($hPurpose==='agent'){
  // Provider connect result only. NO session token is issued and
  // the app's hub token stays exactly as it was (no switch).
  $hub=ah_hub_by_id($db,(int)($h['hub_user_id']??0));
  out(['ok'=>true,'purpose'=>'agent','token'=>null,
       'hub'=>$hub?ah_hub_public($db,$hub):null,
       'provider'=>$h['provider']??'','email'=>$h['email']??'',
       // v2.0.5: agent name is the provider-agent label even for a
       // handoff minted before the rename; email distinguishes.
       'name'=>ah_provider_agent_label($h['provider']??'')?:($h['name']??''),
       'agent_id'=>(int)($h['agent_id']??0),
       'github_login'=>$h['github_login']??'',
       'subscription'=>$h['subscription']??'','usage'=>$h['usage_text']??'',
       'model'=>$h['model']??'']);
 }
 $nt=bin2hex(random_bytes(32));
 // v1.7.2: GitHub Connected only for the native session created
 // by an explicit GitHub Connect. Agent login session = 0, so a
 // stored server token can never auto-revive after logout.
 $st=$db->prepare('SELECT email,plan,display_name FROM users WHERE id=?');$st->execute([(int)$h['user_id']]);$u=$st->fetch(PDO::FETCH_ASSOC)?:[];
 $isGh=($h['provider']??'')==='GitHub';
 // GitHub session display_name = client name/email, never gh login.
 $sessName=$isGh?(($u['display_name']??'')!==''?$u['display_name']:($u['email']??$h['email'])):($h['name']??'');
 $agentEmail=($h['email']??'')!==''?$h['email']:($u['email']??'');
 try{$db->prepare('INSERT INTO native_sessions(token_hash,user_id,provider,display_name,email,created,expires,auth_flow,github_explicit) VALUES(?,?,?,?,?,?,?,?,?)')
    ->execute([hash('sha256',$nt),(int)$h['user_id'],$h['provider']??'',$sessName,$agentEmail,time(),time()+30*86400,'code_pkce',$isGh?1:0]);
 }catch(Exception $e){
  $db->prepare('INSERT INTO native_sessions(token_hash,user_id,provider,display_name,created,expires,auth_flow,github_explicit) VALUES(?,?,?,?,?,?,?,?)')
    ->execute([hash('sha256',$nt),(int)$h['user_id'],$h['provider']??'',$sessName,time(),time()+30*86400,'code_pkce',$isGh?1:0]);
 }
 out(['ok'=>true,'user_id'=>(int)$h['user_id'],'token'=>$nt,'email'=>$agentEmail,'plan'=>$u['plan']??'FREE','provider'=>$h['provider']??'','name'=>ah_provider_agent_label($h['provider']??'')?:($h['name']??''),'github_login'=>$h['github_login']??($isGh?($h['name']??'') :''),'client_name'=>$sessName,'subscription'=>$h['subscription']??'','usage'=>$h['usage_text']??'','model'=>$h['model']??'']);
}
function mediaOwnerUid($detail){
 $rel=mediaStoragePath($detail);
 return preg_match('#^storage/(\d+)/[^/]+$#',$rel,$m)?(int)$m[1]:0;
}
function mediaFileOk($detail){
 // v1.5.6: real media = file that exists in server storage. Records
 // pushed from a phone carry a local content:// uri in detail: no file
 // ever reached the server, so they are ghosts and must not render in
 // Discover/sync or resurrect on clients.
 $detail=trim((string)$detail);
 if(strpos($detail,'https://agent-hub.biz.id/storage/')===0)
  $detail=substr($detail,strlen('https://agent-hub.biz.id/'));
 $detail=explode('|',$detail)[0];
 if(strpos($detail,'storage/')!==0)return 0;
 // Perf: discover/sync stat the same paths repeatedly.
 static $base=null,$cache=[],$dirCache=[];
 if(isset($cache[$detail]))return $cache[$detail];
 if($base===null)$base=realpath(__DIR__.'/storage')?:false;
 $f=__DIR__.'/'.$detail;$dir=dirname($f);
 if(!array_key_exists($dir,$dirCache))$dirCache[$dir]=realpath($dir)?:'';
 return $cache[$detail]=($base&&strpos($dirCache[$dir],$base)===0&&is_file($f))?1:0;
}
function mediaStoragePath($detail){
 $d=explode('|',trim((string)$detail))[0];
 if(strpos($d,'https://agent-hub.biz.id/storage/')===0)$d=substr($d,strlen('https://agent-hub.biz.id/'));
 return strpos($d,'storage/')===0?$d:'';
}
function unlinkMediaFile($detail,$ownerUid=0){
 $rel=mediaStoragePath($detail);if($rel==='')return;
 // v1.6.2: only ever unlink a file inside the record owner's folder.
 if($ownerUid>0&&mediaOwnerUid($detail)!==(int)$ownerUid)return;
 $f=__DIR__.'/'.$rel;$base=realpath(__DIR__.'/storage');
 if($base&&strpos(realpath(dirname($f))?:'',$base)===0&&is_file($f))unlink($f);
}
function ah_norm_mime($m){
 $m=strtolower(trim(explode(';',(string)$m)[0]));
 $alias=['image/jpg'=>'image/jpeg','image/pjpeg'=>'image/jpeg','image/x-png'=>'image/png',
  'audio/x-wav'=>'audio/wav','audio/wave'=>'audio/wav','audio/x-m4a'=>'audio/mp4',
  'video/x-m4v'=>'video/mp4','application/x-zip-compressed'=>'application/zip'];
 return $alias[$m]??$m;
}
function ah_detect_mime($tmp,$hint,$filename){
 // v1.5.9: shared hosting finfo/mime_content_type can return '' for a
 // valid WhatsApp JPEG (Joe: IMG-...-WA0001.jpg, 422 mime empty).
 // Magic bytes are authoritative; getimagesize/exif next; finfo and
 // mime_content_type after; the client hint + filename extension only
 // break ties when they agree with each other (never override magic).
 $head='';$fh=@fopen($tmp,'rb');
 if($fh){$head=(string)fread($fh,64);fclose($fh);}
 $hex=bin2hex(substr($head,0,16));
 $magic='';
 if(strpos($hex,'ffd8ff')===0)$magic='image/jpeg';
 elseif(strpos($hex,'89504e470d0a1a0a')===0)$magic='image/png';
 elseif(strpos($head,'GIF87a')===0||strpos($head,'GIF89a')===0)$magic='image/gif';
 elseif(substr($head,0,4)==='RIFF'&&substr($head,8,4)==='WEBP')$magic='image/webp';
 elseif(substr($head,0,4)==='RIFF'&&substr($head,8,4)==='WAVE')$magic='audio/wav';
 elseif(substr($head,4,4)==='ftyp'){
  $brand=strtolower(substr($head,8,4));
  if(in_array($brand,['heic','heix','hevc','hevx','mif1','mif2','msf1'],true))$magic='image/heic';
  elseif(in_array($brand,['m4a ','m4b ','m4p '],true))$magic='audio/mp4';
  elseif($brand==='qt  ')$magic='video/quicktime';
  else $magic='video/mp4';
 }
 elseif(strpos($hex,'1a45dfa3')===0)$magic='video/webm'; // EBML: webm/mkv, hint may refine
 elseif(strpos($head,'ID3')===0||strpos($hex,'fffb')===0||strpos($hex,'fff3')===0||strpos($hex,'fff2')===0)$magic='audio/mpeg';
 elseif(strpos($head,'OggS')===0)$magic='audio/ogg';
 elseif(strpos($head,'%PDF-')===0)$magic='application/pdf';
 elseif(strpos($hex,'504b0304')===0||strpos($hex,'504b0506')===0||strpos($hex,'504b0708')===0)$magic='application/zip';
 if($magic!==''){
  // EBML container: trust a matroska hint/extension for the ext only.
  $ext=strtolower(pathinfo((string)$filename,PATHINFO_EXTENSION));
  if($magic==='video/webm'&&(ah_norm_mime($hint)==='video/x-matroska'||$ext==='mkv'))
   return 'video/x-matroska';
  return $magic;
 }
 if(function_exists('exif_imagetype')){
  $t=@exif_imagetype($tmp);
  $map=[IMAGETYPE_JPEG=>'image/jpeg',IMAGETYPE_PNG=>'image/png',IMAGETYPE_GIF=>'image/gif'];
  if(defined('IMAGETYPE_WEBP'))$map[IMAGETYPE_WEBP]='image/webp';
  if(isset($map[$t]))return $map[$t];
 }
 if(function_exists('getimagesize')){
  $g=@getimagesize($tmp);
  if($g&&!empty($g['mime']))return ah_norm_mime($g['mime']);
 }
 $mime='';
 if(class_exists('finfo'))$mime=ah_norm_mime((new finfo(FILEINFO_MIME_TYPE))->file($tmp)?:'');
 if(($mime===''||$mime==='application/octet-stream')&&function_exists('mime_content_type'))
  $mime=ah_norm_mime(mime_content_type($tmp)?:'');
 if($mime!==''&&$mime!=='application/octet-stream')return $mime;
 // Last resort: client hint and filename extension must agree, and
 // text/plain additionally needs printable content. A script renamed
 // .jpg has no JPEG magic above, so it never reaches acceptance here
 // unless hint+ext both claim an allowed type with unknown magic --
 // restrict that to formats without reliable magic (txt) or when the
 // head is not executable markup.
 $hint=ah_norm_mime($hint);
 $extMime=['jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','gif'=>'image/gif',
  'webp'=>'image/webp','heic'=>'image/heic','heif'=>'image/heif','mp4'=>'video/mp4',
  'mov'=>'video/quicktime','webm'=>'video/webm','mkv'=>'video/x-matroska',
  'mp3'=>'audio/mpeg','wav'=>'audio/wav','m4a'=>'audio/mp4','ogg'=>'audio/ogg',
  'pdf'=>'application/pdf','txt'=>'text/plain','zip'=>'application/zip'];
 $ext=strtolower(pathinfo((string)$filename,PATHINFO_EXTENSION));
 if(isset($extMime[$ext])&&$hint===$extMime[$ext]){
  if($hint==='text/plain'){
   $sample=@file_get_contents($tmp,false,null,0,4096);
   if($sample!==false&&preg_match('/^[\x09\x0A\x0D\x20-\x7E\x80-\xFF]*$/',$sample))return $hint;
   return '';
  }
  // All other allowed types have magic bytes checked above; unknown
  // magic is rejected even if hint+ext agree (renamed-file safety).
 }
 return '';
}

// v1.6.3 isolation-bug cleanup: pre-v1.6.3 clients pushed the previous
// account's local records under the newly signed-in account right after
// OAuth exchange, creating byte-identical copies (same name+detail+
// visibility) owned by the wrong user. Delete a later cross-owner copy
// ONLY when provably an isolation-bug leak (batch of >=2 cross-owner
// copies from the same original owner, auto-pushed within the OAuth
// login window, or carrying identical non-default custom metadata) —
// never touch Discover copies or coincidental legitimate client rows.
function ah_is_custom_detail($table,$detail){
 $p=explode('|',(string)$detail);
 if($table==='projects'){
  $prog=trim($p[3]??'');$due=trim($p[4]??'');
  $wf=trim($p[5]??'');$repo=trim($p[6]??'');$ags=trim($p[7]??'');
  return ($prog!==''&&$prog!=='0')||($due!==''&&$due!=='No due date')||$wf!==''||$repo!==''||$ags!=='';
 }
 if($table==='spaces'){
  $mem=trim($p[0]??'');$desc=trim($p[2]??'');$photo=trim($p[3]??'');
  return ($mem!==''&&$mem!=='You')||$desc!==''||$photo!=='';
 }
 return false;
}
function ah_near_login_push($db,$uid,$ts){
 if($ts<=0)return false;
 $q=$db->prepare('SELECT 1 FROM users WHERE id=? AND ABS(UNIX_TIMESTAMP(created_at)-?)<=45');
 $q->execute([$uid,$ts]);if($q->fetchColumn())return true;
 $q=$db->prepare('SELECT 1 FROM native_sessions WHERE user_id=? AND ? BETWEEN created-5 AND created+45 LIMIT 1');
 $q->execute([$uid,$ts]);if($q->fetchColumn())return true;
 $q=$db->prepare('SELECT 1 FROM agents WHERE user_id=? AND ABS(UNIX_TIMESTAMP(created_at)-?)<=45 LIMIT 1');
 $q->execute([$uid,$ts]);if($q->fetchColumn())return true;
 return false;
}
function ah_cleanup_bug_copies($db){
 // v1.7.4 P0: destructive cross-owner cleanup OFF. Audit count only.
 try{$n=0;foreach(['spaces','projects','media'] as $t){$st=$db->query("SELECT COUNT(*) FROM $t r JOIN $t o ON o.name=r.name AND o.detail=r.detail AND o.id<r.id AND o.user_id<>r.user_id");$n+=(int)$st->fetchColumn();}
 $db->prepare('INSERT INTO audit_log(created,event,detail) VALUES(?,?,?)')->execute([time(),'cleanup_audit',(string)$n]);}catch(Exception $e){}
 return 0;
}
function ah_github_status($db,$u){
 // v2: GitHub connection belongs to the hub account (user_id=hub
 // id). Active token row = connected (hub OAuth or Settings
 // Connect); disconnect deletes/revokes it. No provider session
 // can leak another account's GitHub state in.
 if((int)$u<=0)return ['connected'=>false,'login'=>''];
 try{$st=$db->prepare("SELECT gh_login FROM github_tokens WHERE user_id=? AND status='active'");
  $st->execute([(int)$u]);$l=$st->fetchColumn();
  return ['connected'=>$l?true:false,'login'=>$l?:''];
 }catch(Exception $e){return ['connected'=>false,'login'=>''];}
}
function ah_me_payload($db,$u,$hub=null){
 if($hub===null)$hub=ah_hub_by_id($db,(int)$u);
 if($hub){
  $gh=ah_github_status($db,$u);
  $pub=ah_hub_public($db,$hub,$gh);
  return ['email'=>$pub['email'],'plan'=>$pub['plan'],'user_id'=>(int)$u,
   'username'=>$pub['username'],'display_name'=>$pub['display_name'],
   'name'=>$pub['display_name'],'provider'=>'Hub','hub'=>$pub,
   'github'=>$gh];
 }
 $st=$db->prepare('SELECT email,plan FROM users WHERE id=?');$st->execute([$u]);
 $me=$st->fetch(PDO::FETCH_ASSOC)?:[];
 $me['email']=ah_session_email($db,$u);$me['user_id']=(int)$u;
 $me['github']=ah_github_status($db,$u);
 $b=ah_bearer();
 if($b!==''){$st=$db->prepare('SELECT provider,display_name FROM native_sessions WHERE token_hash=?');
  $st->execute([hash('sha256',$b)]);$ns=$st->fetch(PDO::FETCH_ASSOC);
  if($ns){$me['provider']=$ns['provider'];$me['name']=$ns['display_name'];}}
 return $me;
}
if($action==='sync'){
 $u=uid();if(!ah_rate_ok_user($db,'sync',180,$u))out(['error'=>'too many requests'],429);$r=[];$r['cleaned']=0;
 // v2.0.9 perf: cleanup audit + provider-name normalize moved OFF
 // sync (normalize runs once in ah_ensure schema bump + on link).
 $r['me']=ah_me_payload($db,$u,hubRowOrNull());
 // v2: ALL hub agents together (every provider/email), projects
 // and media owned by the hub account.
 try{$st=$db->prepare("SELECT id,name,detail,visibility,provider_account_id,provider_email,COALESCE(public_mention_optin,0) public_mention_optin FROM agents WHERE user_id=? ORDER BY id ASC");
  $st->execute([$u]);$agentRows=$st->fetchAll(PDO::FETCH_ASSOC);
 }catch(Exception $e){$st=$db->prepare("SELECT id,name,detail,visibility,provider_account_id,provider_email FROM agents WHERE user_id=? ORDER BY id ASC");
  $st->execute([$u]);$agentRows=$st->fetchAll(PDO::FETCH_ASSOC);
  foreach($agentRows as &$ar)$ar['public_mention_optin']=0;unset($ar);}
 $r['agents']=ah_int_fields(ah_agent_enrich_status($db,$agentRows));
 foreach($r['agents'] as &$agx)$agx['public_mention_optin']=0;unset($agx);
 foreach(['projects','media'] as $t){$st=$db->prepare("SELECT id,name,detail,visibility FROM $t WHERE user_id=? ORDER BY id ASC");$st->execute([$u]);$r[$t]=ah_int_fields($st->fetchAll(PDO::FETCH_ASSOC));}
 // Connected provider accounts (multilogin list for Settings).
 $r['provider_accounts']=[];
 try{$st=$db->prepare('SELECT id,provider,email,display_name,subscription,usage_text,model FROM provider_accounts WHERE hub_user_id=? ORDER BY id ASC');
  $st->execute([$u]);$r['provider_accounts']=ah_int_fields($st->fetchAll(PDO::FETCH_ASSOC));}catch(Exception $e){}
 // v1.6.4: spaces = own + Public spaces joined as member (shared
 // chat, not a copy). Joined rows carry mine=0 + owner prefix.
 $st=$db->prepare("SELECT spaces.id,spaces.name,spaces.detail,spaces.visibility,spaces.user_id,(spaces.user_id=?) mine,COALESCE(hub_users.username,NULLIF(spaces.owner_email,''),users.email,'') owner FROM spaces LEFT JOIN users ON users.id=spaces.user_id LEFT JOIN hub_users ON hub_users.id=spaces.user_id LEFT JOIN space_members ON space_members.space_id=spaces.id AND space_members.user_id=? WHERE spaces.user_id=? OR (LOWER(TRIM(COALESCE(spaces.visibility,'')))='public' AND space_members.user_id IS NOT NULL AND (hub_users.id IS NOT NULL OR (users.id IS NOT NULL AND COALESCE(users.pass_hash,'')<>'hub-account'))) ORDER BY spaces.id ASC");
 $st->execute([$u,$u,$u]);
 $blockedSync=ah_blocked_ids($db,$u); // once, not per space
 $r['spaces']=array_values(array_filter($st->fetchAll(PDO::FETCH_ASSOC),function($x)use($blockedSync){
  return (int)($x['mine']??0)===1||!in_array((int)($x['user_id']??0),$blockedSync,true);
 }));
 $spaceRows=[];
 foreach($r['spaces'] as &$spx){
  $spaceRows[]=['id'=>(int)$spx['id'],'user_id'=>(int)($spx['user_id']??0),
                'detail'=>$spx['detail']??'','visibility'=>$spx['visibility']??''];
  // v2.0.6 joined boolean in sync too (stale Joined button: the
  // client no longer has to infer membership from mine/detail).
  $spx['joined']=true; // sync only returns own + joined-member spaces
  $spx['id']=(int)$spx['id'];$spx['mine']=(int)$spx['mine'];
  unset($spx['user_id']);
  $spx['owner']=explode('@',(string)($spx['owner']??''))[0];}unset($spx);
 // v2.0.9 perf: batch latest-message + unread badge for every
 // space in ONE query, and explicit agents for all spaces in one
 // query. Client pulls messages only for the opened space.
 $r['space_agents']=[];
 if($r['spaces']){
  $sids=array_map(function($x){return (int)$x['id'];},$r['spaces']);
  // Judge P1: baseline first (missing cursor = current latest,
  // pre-v209 history is not unread), then bounded unread scan
  // (only id>cursor, capped 999/space). No COUNT(*) over all
  // messages on every sync; msg_count dropped (client unused).
  $senderLbl=(string)($r['me']['username']??($r['me']['email']??ah_session_email($db,$u)));
  $latest=ah_unread_map($db,$u,$sids,$senderLbl);
  foreach($r['spaces'] as &$spx){
   $lr=$latest[(int)$spx['id']]??null;
   $spx['latest_msg_id']=$lr?(int)$lr['latest_msg_id']:0;
   $spx['unread']=$lr?(int)$lr['unread']:0;
  }unset($spx);
  foreach(ah_space_agents_for_spaces($db,$spaceRows) as $sid2=>$list)
   foreach(ah_space_agent_public($list,$u) as $sa){
    $sa['space_id']=(int)$sid2;$r['space_agents'][]=$sa;
   }
 }
 // v1.7.2: identity merge moves media user_id, file stays in the
 // old storage/<uid>/ folder; owner-folder mismatch must not hide it.
 foreach($r['media'] as &$m)$m['file_ok']=mediaFileOk($m['detail']);unset($m);
 // v2.0.6 no ghost records: local-uri / missing-file media never
 // syncs back (it rendered as a Public ghost after a failed 413).
 $r['media']=array_values(array_filter($r['media'],function($m){
  return (int)$m['file_ok']===1;}));
 $r['agent_keys']=ah_agent_key_status($db,$u);
 out($r);
}
if($action==='provider_login'){
 // TODO: verify provider OAuth/session here. Never trust email from browser alone.
 out(['error'=>'provider verification not connected yet'],501);
}
if($action==='logout'){if(ah_cross_site())out(['error'=>'csrf'],403);$b=ah_bearer();
 if($b!==''&&ah_hub_auth_token($db,$b)){
  // v2 hub logout: kill this hub session only. GitHub stays
  // connected to the hub account (Settings state), provider
  // agents stay linked; next hub login sees everything again.
  $db->prepare('DELETE FROM hub_sessions WHERE token_hash=?')->execute([hash('sha256',$b)]);
  unset($_SESSION['hub_uid']);if(session_status()===PHP_SESSION_ACTIVE)session_destroy();out(['ok'=>true]);
 }
 if($b!==''){
  // v1.7.2: logout kills GitHub too. Explicit session -> token
  // blocked as revoking (client disconnect retry revokes at GitHub);
  // never active again for a later agent login.
  try{$st=$db->prepare('SELECT user_id,github_explicit FROM native_sessions WHERE token_hash=?');
   $st->execute([hash('sha256',$b)]);$ns=$st->fetch(PDO::FETCH_ASSOC);
   if($ns&&(int)($ns['github_explicit']??0)===1)
    $db->prepare("UPDATE github_tokens SET status='revoking',updated=?,updated_at=? WHERE user_id=? AND status='active'")->execute([time(),time(),(int)$ns['user_id']]);
  }catch(Exception $e){}
  $db->prepare('DELETE FROM native_sessions WHERE token_hash=?')->execute([hash('sha256',$b)]);
 }
 if(session_status()===PHP_SESSION_ACTIVE)session_destroy();out(['ok'=>true]);}
if($action==='me'){$u=uid();out(ah_me_payload($db,$u,hubRowOrNull()));}
$tables=['agents','spaces','projects','media'];
// v2.1.1 P0: atomic owner agent_id binding during POST spaces so
// Create Space never relies on a client delayed timer that build()
// cancels via removeCallbacksAndMessages(null).
function ah_bind_owner_space_agents($db,$sid,$u,$rawList){
 if((int)$sid<=0||(int)$u<=0||!is_array($rawList))return;
 ah_space_agents_table($db);
 $keepIds=[];$now=time();
 $chk=$db->prepare('SELECT id,detail FROM agents WHERE id=? AND user_id=?');
 foreach($rawList as $item){
  if(!is_array($item))continue;
  $aid=(int)($item['agent_id']??($item['id']??0));
  if($aid<=0)continue;
  $chk->execute([$aid,(int)$u]);$ar=$chk->fetch(PDO::FETCH_ASSOC);
  if(!$ar)continue;
  $catRaw=trim(explode('|',(string)$ar['detail'])[0]);
  if(!in_array(strtolower($catRaw),['muse','gemini','claude'],true))continue;
  $role=substr(preg_replace('/[|~,\r\n]/',' ',trim(ah_s($item['role']??'Assistant','Assistant'))),0,80);
  if($role==='')$role='Assistant';
  try{$db->prepare('INSERT INTO space_agents(space_id,agent_id,agent_owner_id,added_by,role,created) VALUES(?,?,?,?,?,?)')
       ->execute([(int)$sid,$aid,(int)$u,(int)$u,$role,$now]);
  }catch(Exception $e){
   try{$db->prepare('UPDATE space_agents SET agent_owner_id=?,added_by=?,role=? WHERE space_id=? AND agent_id=?')
        ->execute([(int)$u,(int)$u,$role,(int)$sid,$aid]);}catch(Exception $e2){}
  }
  $keepIds[]=$aid;
 }
 // Sync owner's explicit bindings when an explicit array was sent:
 // unselected own siblings are removed, cross-account member rows untouched.
 if($keepIds){
  $ph=implode(',',array_fill(0,count($keepIds),'?'));
  ah_space_agents_revoke($db,"space_id=? AND agent_owner_id=? AND agent_id NOT IN ($ph)",
   array_merge([(int)$sid,(int)$u],$keepIds));
 }else{
  ah_space_agents_revoke($db,'space_id=? AND agent_owner_id=?',[(int)$sid,(int)$u]);
 }
}
if(in_array($action,$tables,true)){
 if($_SERVER['REQUEST_METHOD']==='GET'){
  $u=uid();
  $st=$db->prepare("SELECT * FROM $action WHERE user_id=? ORDER BY id DESC");$st->execute([$u]);
  $rows=ah_int_fields($st->fetchAll(PDO::FETCH_ASSOC));
  if($action==='agents')$rows=ah_agent_enrich_status($db,$rows);
  if($action==='spaces')foreach($rows as &$rw)$rw['joined']=true;
  unset($rw);
  out($rows);
 }
 if($_SERVER['REQUEST_METHOD']==='POST'){
  $u=uid();if(!ah_rate_ok_user($db,'post_'.$action,60,$u))out(['error'=>'too many requests'],429);
  $name=trim($in['name']??'');if($name===''||strlen($name)>190)out(['error'=>'name'],422);
  if(strlen((string)($in['detail']??''))>8000)out(['error'=>'detail too long'],422);
  $vis=($in['visibility']??'Private')==='Public'?'Public':'Private';
  $detail=trim($in['detail']??'');
  // v1.6.5: column and detail visibility can never diverge.
  if($action==='spaces'||$action==='projects')$detail=ah_set_detail_vis($detail,$vis);
  if($action==='media'){
   $rel=mediaStoragePath($detail);
   if($rel!==''&&mediaOwnerUid($detail)!==$u)
    out(['error'=>'media file is not yours','error_code'=>'not_owner'],403);
   if($rel===''&&preg_match('#storage/#',$detail))
    out(['error'=>'invalid media detail','error_code'=>'invalid_media'],422);
   // v2.0.6 no ghost record: a phone-local uri, or a Public row
   // whose file never reached the server (failed/413 upload),
   // must not be created. Upload first, then reference the file.
   if(preg_match('#^(content|file|ph|assets-library)://#i',trim($detail))
      ||preg_match('#^/(storage|sdcard|data)/#',trim($detail)))
    out(['error'=>'media file not uploaded yet','error_code'=>'ghost_media'],422);
   if($vis==='Public'&&mediaFileOk($detail)!==1)
    out(['error'=>'media file not uploaded yet','error_code'=>'ghost_media'],422);
  }
  // v1.6.1: upsert own non-copy project/space rows so saved
  // agents/roles/workflow in detail reach Discover; drop older dupes.
  if(($action==='projects'||$action==='spaces')&&strpos($detail,'From Discover')===false){
   $rid=(int)($in['id']??0);
   if($rid>0){
    // v1.6.7: id-based write, owner-checked; name is display only.
    try{$st=$db->prepare("UPDATE $action SET name=?,detail=?,visibility=?,owner_email=? WHERE id=? AND user_id=?");
    $st->execute([$name,$detail,$vis,ah_session_email($db,$u),$rid,$u]);
    }catch(Exception $e){$st=$db->prepare("UPDATE $action SET name=?,detail=?,visibility=? WHERE id=? AND user_id=?");
    $st->execute([$name,$detail,$vis,$rid,$u]);}
    if($st->rowCount()===0){
     $q=$db->prepare("SELECT id FROM $action WHERE id=? AND user_id=?");$q->execute([$rid,$u]);
     if(!$q->fetchColumn())out(['error'=>'not found'],404);
    }
    // v2.0.6 turning a Space Private revokes cross-account agents.
    if($action==='spaces'&&$vis!=='Public')
     ah_space_agents_revoke($db,'space_id=? AND agent_owner_id<>?',[$rid,$u]);
    $saBound=0;
    if($action==='spaces'&&array_key_exists('space_agents',$in)&&is_array($in['space_agents'])){
     ah_bind_owner_space_agents($db,$rid,$u,$in['space_agents']);$saBound=1;}
    out(['ok'=>true,'id'=>(int)$rid,'updated'=>1,'space_agents_bound'=>$saBound]);
   }
   $st=$db->prepare("SELECT id,detail FROM $action WHERE user_id=? AND name=? ORDER BY id DESC");
   $st->execute([$u,$name]);$rows=$st->fetchAll(PDO::FETCH_ASSOC);
   $own=[];
   foreach($rows as $row){if(strpos($row['detail']??'','From Discover')!==false)continue;$own[]=$row;}
   if(count($own)>1)out(['error'=>'ambiguous name, send id'],409);
   if(count($own)===1){$keep=(int)$own[0]['id'];
    try{$db->prepare("UPDATE $action SET detail=?,visibility=?,owner_email=? WHERE id=? AND user_id=?")->execute([$detail,$vis,ah_session_email($db,$u),$keep,$u]);
    }catch(Exception $e){$db->prepare("UPDATE $action SET detail=?,visibility=? WHERE id=? AND user_id=?")->execute([$detail,$vis,$keep,$u]);}
    if($action==='spaces'&&$vis!=='Public')
     ah_space_agents_revoke($db,'space_id=? AND agent_owner_id<>?',[$keep,$u]);
    $saBound=0;
    if($action==='spaces'&&array_key_exists('space_agents',$in)&&is_array($in['space_agents'])){
     ah_bind_owner_space_agents($db,$keep,$u,$in['space_agents']);$saBound=1;}
    out(['ok'=>true,'id'=>(int)$keep,'updated'=>1,'space_agents_bound'=>$saBound]);}
  }
  if($action==='agents'){
   // Provider allowlist: Muse, Gemini, Claude only.
   $catRaw=trim(explode('|',$detail)[0]);
   $catCanon=['muse'=>'Muse','gemini'=>'Gemini','claude'=>'Claude'][strtolower($catRaw)]??'';
   if($catCanon==='')
    out(['error'=>'provider'],422);
   // Canonical provider segment so owner/mention matching is exact.
   $dp=explode('|',$detail);$dp[0]=$catCanon;$detail=implode('|',$dp);
   // v2.0.5: a provider agent's name is ALWAYS the label
   // (Gemini Agent / Claude Agent / Muse Agent), whatever name
   // the client sends; multilogin is told apart by provider
   // email, and force_new still creates a separate label row.
   $name=ah_provider_agent_label($catCanon);
   // v1.6.8 upsert by provider+name. v2.0.3: a linked agent with
   // the same name+provider IS that agent; creating a manual twin
   // caused Save ambiguity + double bubbles on new Hub accounts.
   // force_new=1 keeps the multilogin escape hatch.
   $cat=strtolower($catCanon);
   if(empty($in['force_new'])){
    $q=$db->prepare('SELECT id,detail,provider_account_id FROM agents WHERE user_id=? AND LOWER(name)=LOWER(?) ORDER BY id ASC');
    $q->execute([$u,$name]);
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
     if(strtolower(trim(explode('|',(string)$row['detail'])[0]))===$cat){
      $db->prepare('UPDATE agents SET detail=?,visibility=? WHERE id=? AND user_id=?')
         ->execute([$detail,$vis,(int)$row['id'],$u]);
      ah_dedupe_agents($db,$u);
      out(['ok'=>true,'id'=>(int)$row['id'],'updated'=>1]);
     }
    }
   }
  }
  $caps=['agents'=>200,'spaces'=>200,'projects'=>500,'media'=>1000];
  $q=$db->prepare("SELECT COUNT(*) FROM $action WHERE user_id=?");$q->execute([$u]);
  if((int)$q->fetchColumn()>=$caps[$action])out(['error'=>'limit reached'],413);
  // Server stamps owner: uid from token, owner_email from session.
  try{$st=$db->prepare("INSERT INTO $action(user_id,name,detail,visibility,owner_email) VALUES(?,?,?,?,?)");
   $st->execute([$u,$name,$detail,$vis,ah_session_email($db,$u)]);
  }catch(Exception $e){
   $st=$db->prepare("INSERT INTO $action(user_id,name,detail,visibility) VALUES(?,?,?,?)");
   $st->execute([$u,$name,$detail,$vis]);
  }
  $newId=(int)$db->lastInsertId();
  $saBound=0;
  if($action==='spaces'&&array_key_exists('space_agents',$in)&&is_array($in['space_agents'])){
   ah_bind_owner_space_agents($db,$newId,$u,$in['space_agents']);$saBound=1;}
  out(['ok'=>true,'id'=>$newId,'owner'=>ah_session_email($db,$u),'space_agents_bound'=>$saBound]);
 }
 if($_SERVER['REQUEST_METHOD']==='DELETE'){
  // Owner-only delete (incl. Public, so it leaves Discover). A saved
  // Discover copy is a separate Private row: deleting it cannot touch
  // the Public original, own or another client's.
  $id=(int)($_GET['id']??0);$u=uid();
  $st=$db->prepare("SELECT detail FROM $action WHERE id=? AND user_id=?");$st->execute([$id,$u]);
  $row=$st->fetch(PDO::FETCH_ASSOC);
  $st=$db->prepare("DELETE FROM $action WHERE id=? AND user_id=?");$st->execute([$id,$u]);
  if($row&&$action==='media'){unlinkMediaFile($row['detail']??'',$u);
   try{$db->prepare('DELETE FROM upload_idempotency WHERE user_id=? AND media_id=?')->execute([$u,$id]);}catch(Exception $e){}}
  if($row&&$action==='agents'&&$st->rowCount()>0){try{$db->prepare('DELETE FROM agent_api_keys WHERE user_id=? AND agent_id=?')->execute([$u,$id]);}catch(Exception $e){}
   ah_space_agents_revoke($db,'agent_id=? AND agent_owner_id=?',[$id,$u]);}
  if($row&&$action==='spaces'&&$st->rowCount()>0){ah_space_members_table($db);ah_space_agents_revoke($db,'space_id=?',[$id]);$db->prepare('DELETE FROM space_members WHERE space_id=?')->execute([$id]);try{$db->prepare('DELETE FROM space_reads WHERE space_id=?')->execute([$id]);}catch(Exception $e){}try{$db->prepare('DELETE FROM messages WHERE space_id=?')->execute([$id]);$db->prepare('DELETE FROM agent_reply_log WHERE space_id=?')->execute([$id]);$db->prepare('DELETE FROM bridge_jobs WHERE space_id=?')->execute([$id]);}catch(Exception $e){}}
  out(['ok'=>true,'deleted'=>$st->rowCount()]);
 }
}
if($action==='delete_records'){
 // v1.5.5: tombstone delete by id (exact) or name for the linked identity.
 // Deletes only own records; a Discover copy (Private + From Discover)
 // deletes only itself. v2.0.7: id>0 deletes by (user_id,id) without
 // failing on local rename / visibility drift, cascades space cleanup,
 // and reports still_exists so the client never drops an unconfirmed tombstone.
 $u=uid();if(!ah_rate_ok_user($db,'delete_records',60,$u))out(['error'=>'too many requests'],429);$results=[];
 if(!is_array($in['items']??null)||count($in['items'])>100)out(['error'=>'items'],422);
 foreach($in['items'] as $it){
  $t=$it['table']??'';$name=trim($it['name']??'');$rid=(int)($it['id']??0);
  if(!in_array($t,['agents','spaces','projects','media'],true)||($name===''&&$rid<=0))continue;
  $vis=$it['visibility']??null;$copy=$it['copy']??null;
  if($rid>0){$st=$db->prepare("SELECT id,name,detail,visibility FROM $t WHERE user_id=? AND id=?");$st->execute([$u,$rid]);}
  else{$st=$db->prepare("SELECT id,detail,visibility FROM $t WHERE user_id=? AND name=?");$st->execute([$u,$name]);}
  $deleted=0;$rows=$st->fetchAll(PDO::FETCH_ASSOC);
  $match=[];
  foreach($rows as $row){
   if($rid<=0&&$vis!==null&&$vis!==''&&strcasecmp(trim((string)$row['visibility']),trim((string)$vis))!==0)continue;
   $isCopy=strpos($row['detail']??'','From Discover')!==false;
   if($copy!==null&&(bool)$copy!==$isCopy)continue;
   $match[]=$row;
  }
  if($rid<=0&&count($match)>1){$results[]=['table'=>$t,'name'=>$name,'id'=>$rid,'deleted'=>0,'exists_public'=>0,'still_exists'=>count($match),'ambiguous'=>1];continue;}
  foreach($match as $row){
   $delId=(int)$row['id'];
   $d=$db->prepare("DELETE FROM $t WHERE id=? AND user_id=?");$d->execute([$delId,$u]);
   $deleted+=$d->rowCount();
   if($t==='agents'&&$d->rowCount()>0){try{$db->prepare('DELETE FROM agent_api_keys WHERE user_id=? AND agent_id=?')->execute([$u,$delId]);}catch(Exception $e){}
    ah_space_agents_revoke($db,'agent_id=? AND agent_owner_id=?',[$delId,$u]);}
   if($t==='spaces'&&$d->rowCount()>0){
    ah_space_members_table($db);
    ah_space_agents_revoke($db,'space_id=?',[$delId]);
    try{$db->prepare('DELETE FROM space_members WHERE space_id=?')->execute([$delId]);}catch(Exception $e){}
    try{$db->prepare('DELETE FROM space_reads WHERE space_id=?')->execute([$delId]);}catch(Exception $e){}
    try{$db->prepare('DELETE FROM messages WHERE space_id=?')->execute([$delId]);}catch(Exception $e){}
    try{$db->prepare('DELETE FROM agent_reply_log WHERE space_id=?')->execute([$delId]);}catch(Exception $e){}
    try{$db->prepare('DELETE FROM bridge_jobs WHERE space_id=?')->execute([$delId]);}catch(Exception $e){}
   }
   if($t==='media'&&$d->rowCount()>0){
    unlinkMediaFile($row['detail']??'',$u);
    try{$db->prepare('DELETE FROM upload_idempotency WHERE user_id=? AND media_id=?')->execute([$u,$delId]);}catch(Exception $e){}
   }
  }
  $stillExists=0;
  if($rid>0){
   $q=$db->prepare("SELECT COUNT(*) FROM $t WHERE user_id=? AND id=?");$q->execute([$u,$rid]);
   $stillExists=(int)$q->fetchColumn();
  }elseif($name!==''){
   $q=$db->prepare("SELECT detail FROM $t WHERE user_id=? AND name=?");$q->execute([$u,$name]);
   foreach($q->fetchAll(PDO::FETCH_COLUMN) as $remD){
    $remCopy=strpos((string)$remD,'From Discover')!==false;
    if($copy===null||(bool)$copy===$remCopy)$stillExists++;
   }
  }
  $existsPublic=0;
  if($rid<=0&&$copy!==true&&($t==='projects'||$t==='media')&&$name!==''){
   $st=$db->prepare("SELECT COUNT(*) FROM $t WHERE name=? AND LOWER(TRIM(COALESCE(visibility,'')))='public' AND user_id<>?");
   $st->execute([$name,$u]);$existsPublic=(int)$st->fetchColumn();
  }
  $results[]=['table'=>$t,'name'=>$name,'id'=>$rid,'deleted'=>$deleted,'exists_public'=>$existsPublic,'still_exists'=>$stillExists];
 }
 out(['ok'=>true,'results'=>$results]);
}
if($action==='messages'){
 // v2.0.9 perf: schema owned by ah_ensure; no DDL/SHOW per poll.
 $sid=(int)($_GET['space_id']??($in['space_id']??0));$u=uid();
 // v1.7.8 per-account: chat poll is 12/min/space, send is human pace.
 if(!ah_rate_ok_user($db,$_SERVER['REQUEST_METHOD']==='POST'?'msg_send':'msg_poll',$_SERVER['REQUEST_METHOD']==='POST'?60:240,$u))out(['error'=>'too many requests'],429);
 $spAccess=ah_space_access($db,$sid,$u);
 if(!$spAccess)out(['error'=>'space'],404);
 if($_SERVER['REQUEST_METHOD']==='GET'){
  // v2.0.9: since_id=N -> only newer rows (poll); latest=1 (and
  // the default) -> newest 500 in chronological order, never the
  // oldest 500 of a long space. Opening/pulling marks read for
  // the batch unread badge in sync.
  $sinceId=max(0,(int)($_GET['since_id']??0));
  $limit=min(500,max(1,(int)($_GET['limit']??500)));
  $cols="messages.id,messages.space_id,messages.user_id,messages.body,messages.created_at,(messages.user_id=?) mine,COALESCE(NULLIF(messages.sender,''),hub_users.username,users.email) sender";
  $join="FROM messages LEFT JOIN users ON users.id=messages.user_id LEFT JOIN hub_users ON hub_users.id=messages.user_id";
  if($sinceId>0){
   $st=$db->prepare("SELECT $cols $join WHERE messages.space_id=? AND messages.id>? ORDER BY messages.id ASC LIMIT $limit");
   $st->execute([$u,$sid,$sinceId]);$rows=$st->fetchAll(PDO::FETCH_ASSOC);
  }else{
   $st=$db->prepare("SELECT $cols $join WHERE messages.space_id=? ORDER BY messages.id DESC LIMIT $limit");
   $st->execute([$u,$sid]);$rows=array_reverse($st->fetchAll(PDO::FETCH_ASSOC));
  }
  if($rows){
   $maxId=0;foreach($rows as $rr)$maxId=max($maxId,(int)$rr['id']);
   try{
    $db->prepare('INSERT INTO space_reads(space_id,user_id,last_read_id,updated) VALUES(?,?,?,?)')
       ->execute([$sid,$u,$maxId,time()]);
   }catch(Exception $e){
    try{$db->prepare('UPDATE space_reads SET last_read_id=?,updated=? WHERE space_id=? AND user_id=? AND last_read_id<?')
      ->execute([$maxId,time(),$sid,$u,$maxId]);}catch(Exception $e2){}
   }
  }
  $blocked=ah_blocked_ids($db,$u);
  if($blocked)$rows=array_values(array_filter($rows,function($r)use($blocked,$u){
   return (int)$r['user_id']===$u||!in_array((int)$r['user_id'],$blocked,true);
  }));
  // v2.0.5: mine=1 ONLY for the viewer's own human messages.
  // Agent/system bubbles are stored under the space owner's
  // user_id, so (user_id=viewer) alone rendered them as the
  // owner's own bubble with the owner's name. Sender stays
  // exactly as stamped; sender_type says whose bubble it is.
  $rows=array_values(array_filter($rows,function($r){
   // Legacy permanent cooling bubbles are history noise now that
   // cooling is reported via reply_status; hide them on read.
   return !((string)$r['sender']==='Agent Hub'
    &&preg_match('/is cooling down, mention again/i',(string)$r['body']));
  }));
  foreach($rows as &$r){
   $sender=(string)$r['sender'];
   $isSystem=$sender==='Agent Hub';
   $isAgent=(bool)preg_match('/ \x{00B7} (Gemini|Claude|Muse|Claude Code)( \(Bridge\))?$/u',$sender);
   $r['sender_type']=$isSystem?'system':($isAgent?'agent':'human');
   $r['mine']=((int)$r['user_id']===$u&&!$isSystem&&!$isAgent)?1:0;
   $r['id']=(int)$r['id'];$r['space_id']=(int)$r['space_id'];
   $r['user_id']=(int)$r['user_id'];
   if(!$isSystem&&!$isAgent){
    // Legacy human rows stored "Sender||body"; sender field is
    // authoritative now. Agent/system bodies stay untouched.
    $sep=strpos($r['body'],'||');
    if($sep!==false&&$sep<80){
     $pre=substr($r['body'],0,$sep);
     if($pre!==''&&preg_match('/^[A-Za-z0-9 .@_-]+$/',$pre))
      $r['body']=substr($r['body'],$sep+2);
    }
   }
  }unset($r);
  out($rows);
 }
 if($_SERVER['REQUEST_METHOD']==='POST'){
  // v1.6.7 P0-3: content only; any sender/from in the body is ignored.
  // Sender is stamped from the authenticated session; membership was
  // already enforced by ah_space_access above.
  $body=trim($in['content']??($in['body']??''));
  if($body===''||strlen($body)>4000)out(['error'=>'body'],422);
  if(!isset($in['content'])){ // legacy body may carry Name|| prefix
   $sep=strpos($body,'||');if($sep!==false&&$sep<80)$body=substr($body,$sep+2);
  }
  $cmid=substr(preg_replace('/[^A-Za-z0-9-]/','',(string)($in['client_message_id']??'')),0,64);
  if($cmid!==''){
   $q=$db->prepare('SELECT id,body FROM messages WHERE user_id=? AND space_id=? AND client_msg_id=?');
   $q->execute([$u,$sid,$cmid]);$ex=$q->fetch(PDO::FETCH_ASSOC);
   if($ex){
    if($ex['body']!==$body)out(['error'=>'client_message_id conflict'],409);
    out(['ok'=>true,'id'=>(int)$ex['id'],'deduped'=>1]);
   }
  }
  $storeCmid=$cmid!==''?$cmid:'srv-'.bin2hex(random_bytes(12));
  try{
   // Server stamps sender = hub username.
   $st=$db->prepare('INSERT INTO messages(space_id,user_id,body,client_msg_id,sender) VALUES(?,?,?,?,?)');
   $st->execute([$sid,$u,$body,$storeCmid,substr(ah_session_email($db,$u),0,190)]);
  }catch(Exception $e){
   if($cmid!==''){
    $q=$db->prepare('SELECT id FROM messages WHERE user_id=? AND space_id=? AND client_msg_id=?');
    $q->execute([$u,$sid,$cmid]);$ex=$q->fetchColumn();
    if($ex)out(['ok'=>true,'id'=>(int)$ex,'deduped'=>1]);
   }
   throw $e;
  }
  $mid=(int)$db->lastInsertId();
  // v1.8.1: human @mention may trigger owner agent replies.
  // Agent/system rows are inserted by agent_lib directly and never
  // pass through here, so replies cannot trigger more replies.
  $sp=$spAccess;
  $res=['replies'=>0,'reply_status'=>'none','cooling_seconds'=>0];
  if($sp){try{$res=ah_agent_handle_mentions($db,$cfg,$sp,$u,$mid,$body);}
   catch(Exception $e){$res=['replies'=>0,'reply_status'=>'failed','cooling_seconds'=>0];}}
  // v2.0.5: cooling is reported here, never as a permanent
  // bubble: reply_status='cooling_down' + cooling_seconds (1-5)
  // when the mention hit the post-success cooldown.
  out(['ok'=>true,'id'=>$mid,'agent_replies'=>(int)($res['replies']??0),
       'reply_status'=>(string)($res['reply_status']??'none'),
       'cooling_seconds'=>(int)($res['cooling_seconds']??0)]);
 }
}
if($action==='join_space'||$action==='leave_space'){
 $u=uid();
 if($action==='join_space'&&!ah_rate_ok_user($db,'join_space',30,$u))out(['error'=>'too many requests'],429);
 ah_space_members_table($db);$id=(int)($in['id']??($in['space_id']??0));
 $st=$db->prepare('SELECT id,user_id,name,detail,visibility FROM spaces WHERE id=?');$st->execute([$id]);
 $sp=$st->fetch(PDO::FETCH_ASSOC);if(!$sp)out(['error'=>'not found'],404);
 if($action==='leave_space'){
  $db->prepare('DELETE FROM space_members WHERE space_id=? AND user_id=?')->execute([$id,$u]);
  // v2.0.6 leaving revokes your agents from that Space at once.
  ah_space_agents_revoke($db,'space_id=? AND agent_owner_id=?',[$id,$u]);
  out(['ok'=>true,'left'=>1,'joined'=>false,'name'=>$sp['name'],'id'=>(int)$id]);
 }
 // v2.0.5: joined is boolean true (the client reads a boolean;
 // joined:1 read as false = "Could not join" on a join that had
 // actually succeeded). Visibility case/space-insensitive, and
 // a member-insert error is never swallowed into fake success:
 // already-member is idempotent success, anything else is 500.
 if((int)$sp['user_id']===$u)out(['ok'=>true,'joined'=>true,'mine'=>1,'name'=>$sp['name'],'id'=>(int)$id]);
 if(!ah_valid_owner($db,(int)$sp['user_id']))out(['error'=>'not found'],404);
 if(ah_blocked_between($db,$u,(int)$sp['user_id']))out(['error'=>'not available'],403);
 if(!ah_is_public_vis($sp['visibility']))out(['error'=>'space is private'],403);
 $isMember=function()use($db,$id,$u){
  $q=$db->prepare('SELECT 1 FROM space_members WHERE space_id=? AND user_id=?');
  $q->execute([$id,$u]);return (bool)$q->fetchColumn();
 };
 if(!$isMember()){
  try{$db->prepare('INSERT INTO space_members(space_id,user_id) VALUES(?,?)')->execute([$id,$u]);
   // Unread baseline at join: history before joining is not unread.
   ah_space_reads_baseline($db,$u,[$id]);}
  catch(Exception $e){
   if(!$isMember()){
    ah_audit($db,'join_space_failed','space='.$id.' err='.ah_db_err_code($e));
    out(['ok'=>false,'joined'=>false,'error'=>'could not join space'],500);
   }
  }
  if(!$isMember()){
   ah_audit($db,'join_space_failed','space='.$id.' err=no_row');
   out(['ok'=>false,'joined'=>false,'error'=>'could not join space'],500);
  }
 }
 out(['ok'=>true,'joined'=>true,'mine'=>0,'name'=>$sp['name'],'id'=>(int)$id]);
}

if($action==='space_agent'||$action==='space_agents'){
 // v2.0.6 cross-account Space agents.
 // GET  ?action=space_agent&space_id=N            -> list
 // POST {op:'add'|'remove'|'list',space_id,agent_id,role?}
 // Add: ONLY your own agent; you must be Space owner or a member
 // of a Public Space (owner may add own agent to own Private
 // Space; cross-account rows require Public). Remove: agent owner
 // or Space owner. List: anyone with Space access.
 $u=uid();
 if(!ah_rate_ok_user($db,'space_agent',60,$u))out(['error'=>'too many requests','error_code'=>'rate_limited'],429);
 ah_space_agents_table($db);ah_space_members_table($db);
 $op=strtolower(trim((string)($in['op']??'')));
 if($_SERVER['REQUEST_METHOD']==='GET')$op='list';
 if($_SERVER['REQUEST_METHOD']==='DELETE')$op='remove';
 if($op==='')$op='list';
 if(!in_array($op,['add','remove','list'],true))
  out(['error'=>'op','error_code'=>'invalid_op'],422);
 $sid=(int)($in['space_id']??($in['id']??($_GET['space_id']??0)));
 $agentId=(int)($in['agent_id']??($_GET['agent_id']??0));
 $sp=ah_space_access($db,$sid,$u);
 if(!$sp)out(['error'=>'space','error_code'=>'space_not_available'],404);
 $listOut=function()use($db,$sp,$u,$sid){
  $agents=ah_space_agent_public(ah_space_agent_rows($db,$sp),$u);
  foreach($agents as &$a)$a['space_id']=(int)$sid;unset($a);
  out(['ok'=>true,'space_id'=>(int)$sid,'agents'=>$agents,
       'space_agents'=>$agents]);
 };
 if($op==='list')$listOut();
 if($agentId<=0){
  $provHint=trim((string)($in['provider']??''));
  $ownAgs=ah_agent_owner_agents($db,$u);
  if($provHint!=='')$ownAgs=array_values(array_filter($ownAgs,function($a)use($provHint){return strcasecmp($a['provider'],$provHint)===0;}));
  if(count($ownAgs)===1)$agentId=(int)$ownAgs[0]['agent_id'];
 }
 if($agentId<=0)out(['error'=>'agent_id','error_code'=>'agent_required'],422);
 if($op==='remove'){
  $q=$db->prepare('SELECT agent_owner_id FROM space_agents WHERE space_id=? AND agent_id=?');
  $q->execute([$sid,$agentId]);$ao=$q->fetchColumn();
  if($ao===false)out(['ok'=>true,'removed'=>0,'space_id'=>(int)$sid,'agent_id'=>(int)$agentId]);
  if((int)$ao!==$u&&(int)$sp['user_id']!==$u)
   out(['error'=>'only the agent owner or space owner can remove it',
        'error_code'=>'not_owner'],403);
  $d=$db->prepare('DELETE FROM space_agents WHERE space_id=? AND agent_id=?');
  $d->execute([$sid,$agentId]);
  out(['ok'=>true,'removed'=>(int)$d->rowCount(),'space_id'=>(int)$sid,
       'agent_id'=>(int)$agentId]);
 }
 // add
 $isSpaceOwner=(int)$sp['user_id']===$u;
 if(!$isSpaceOwner&&!ah_is_public_vis($sp['visibility']))
  out(['error'=>'space is private','error_code'=>'space_private'],403);
 if(!$isSpaceOwner&&ah_blocked_between($db,$u,(int)$sp['user_id']))
  out(['error'=>'not available','error_code'=>'blocked'],403);
 $q=$db->prepare('SELECT id,name,detail FROM agents WHERE id=? AND user_id=?');
 $q->execute([$agentId,$u]);$agent=$q->fetch(PDO::FETCH_ASSOC);
 if(!$agent)
  out(['error'=>'agent not found on your account',
       'error_code'=>'agent_not_yours'],403);
 $catRaw=trim(explode('|',(string)$agent['detail'])[0]);
 $cat=['muse'=>'Muse','gemini'=>'Gemini','claude'=>'Claude'][strtolower($catRaw)]??'';
 if($cat==='')out(['error'=>'provider','error_code'=>'invalid_provider'],422);
 $role=substr(preg_replace('/[|~,\r\n]/',' ',trim((string)($in['role']??'Assistant'))),0,80);
 if($role==='')$role='Assistant';
 $q=$db->prepare('SELECT COUNT(*) FROM space_agents WHERE space_id=?');
 $q->execute([$sid]);
 $q2=$db->prepare('SELECT 1 FROM space_agents WHERE space_id=? AND agent_id=?');
 $q2->execute([$sid,$agentId]);
 if(!$q2->fetchColumn()&&(int)$q->fetchColumn()>=50)
  out(['error'=>'space agent limit reached','error_code'=>'limit_reached'],413);
 try{
  $db->prepare('INSERT INTO space_agents(space_id,agent_id,agent_owner_id,added_by,role,created) VALUES(?,?,?,?,?,?)')
     ->execute([$sid,$agentId,$u,$u,$role,time()]);
 }catch(Exception $e){
  // Idempotent re-add: refresh role/owner stamp, verify row.
  try{$db->prepare('UPDATE space_agents SET agent_owner_id=?,added_by=?,role=? WHERE space_id=? AND agent_id=?')
       ->execute([$u,$u,$role,$sid,$agentId]);}catch(Exception $e2){}
  $q2->execute([$sid,$agentId]);
  if(!$q2->fetchColumn())
   out(['error'=>'could not add agent','error_code'=>'add_failed'],500);
 }
 ah_audit($db,'space_agent_add','space='.$sid.' agent='.$agentId.' by='.$u);
 $agents=ah_space_agent_public(ah_space_agent_rows($db,$sp),$u);
 foreach($agents as &$a)$a['space_id']=(int)$sid;unset($a);
 out(['ok'=>true,'added'=>true,'space_id'=>(int)$sid,
      'agent_id'=>(int)$agentId,'agents'=>$agents,'space_agents'=>$agents]);
}
if($action==='discover'){
 // v1.9.3: looser limit, keyed per user when signed in (shared
 // emulator/NAT egress IPs no longer throttle everyone), per IP
 // only for anonymous. 600/min either way (was 240/min per IP).
 $discUid=uidOrNull()?:0;
 $discOk=$discUid>0?ah_rate_ok_user($db,'discover',600,$discUid)
                   :ah_rate_ok($db,'discover',600);
 // Perf: anonymous Discover is public-only (mine=0, no blocks),
 // safe for 20s edge cache; signed-in stays no-store. Needs a
 // Cloudflare cache rule for api.php?action=discover (the current
 // /*.php bypass blocks edge caching regardless of this header).
 header('Vary: Authorization, Cookie');
 header($discUid>0?'Cache-Control: no-store, no-cache, must-revalidate'
  :'Cache-Control: public, max-age=20, s-maxage=20, stale-while-revalidate=60');
 if(!$discOk){header('Cache-Control: no-store');header('Retry-After: 60');out(['error'=>'too many requests'],429);}
 // v1.7.2: no destructive cleanup scan on Discover (slow, timed
 // out empty; sync still runs it). Public rows only, read-only.
 $r=['ok'=>true];$me=$discUid;
 $blockedDisc=$me>0?ah_blocked_ids($db,$me):[]; // once for all tables
 foreach(['projects','media','spaces'] as $t){
  // v1.6.2: never expose the owner's full email, prefix only.
  // LEFT JOIN: merged/deleted owner row must not hide Public rows.
  // LOWER/TRIM: legacy 'public' values still count as Public.
  // v2: owner label = hub username; legacy rows fall back to the
  // email prefix only (full email never exposed).
  // v2.0.6 legacy=1 ONLY for pre-hub rows: hub shadow users rows
  // also carry a .local email, and flagging every hub row legacy
  // (live bug) hid/mislabelled real Public content. Media is
  // over-fetched so ghost filtering cannot empty Discover.
  $discLimit=$t==='media'?200:50;
  // v2.0.9: joined via JOIN in the same query (was one query per
  // space row + DDL per Discover load).
  $joinedSel=$t==='spaces'?",(space_members.user_id IS NOT NULL) _joined":"";
  $joinedJoin=$t==='spaces'?" LEFT JOIN space_members ON space_members.space_id=spaces.id AND space_members.user_id=?":"";
  $st=$db->prepare("SELECT $t.id,$t.name,$t.detail,$t.user_id _uid,hub_users.username _hub_user,COALESCE(NULLIF($t.owner_email,''),users.email,'') _owner_raw,CASE WHEN hub_users.id IS NULL AND users.email LIKE '%.local' THEN 1 ELSE 0 END legacy,($t.user_id=?) mine$joinedSel FROM $t LEFT JOIN users ON users.id=$t.user_id LEFT JOIN hub_users ON hub_users.id=$t.user_id$joinedJoin WHERE LOWER(TRIM(COALESCE($t.visibility,'')))='public' AND (hub_users.id IS NOT NULL OR (users.id IS NOT NULL AND COALESCE(users.pass_hash,'')<>'hub-account')) ORDER BY $t.id DESC LIMIT $discLimit");
  $st->execute($t==='spaces'?[$me,$me]:[$me]);
  $rows=$st->fetchAll(PDO::FETCH_ASSOC);
  // File must exist; folder uid may differ after identity merge.
  if($t==='media')$rows=array_slice(array_values(array_filter($rows,function($m){
   return mediaFileOk($m['detail'])===1;
  })),0,50);
  if($blockedDisc)$rows=array_values(array_filter($rows,function($row)use($blockedDisc,$me){
    return (int)$row['_uid']===$me||!in_array((int)$row['_uid'],$blockedDisc,true);
   }));
  // Brief15: hide our own test rows (tester-pattern owner AND a
  // test/qc marker in the name) without touching real client rows
  // that merely contain the word test. Nothing is deleted here;
  // Discover stays read-only.
  $rows=array_values(array_filter($rows,function($row){
   $owner=strtolower((string)($row['_hub_user']??''));
   $tester=(bool)preg_match('/^(qc\d|tester|testuser|hubtester|omega[-_]?test)/',$owner);
   $marked=(bool)preg_match('/(^|[^a-z])(qc\d+|test|tester)([^a-z]|$)/i',(string)$row['name']);
   return !($tester&&$marked);
  }));
  foreach($rows as &$row){
   // Brief15 field allowlist: only these fields leave Discover.
   $joinedTmp=$row['_joined']??null;
   $row=['id'=>(int)$row['id'],'name'=>(string)$row['name'],
    'detail'=>(string)$row['detail'],
    'owner'=>!empty($row['_hub_user'])?$row['_hub_user']
     :explode('@',(string)($row['_owner_raw']??''))[0],
    'mine'=>(int)$row['mine'],'legacy'=>(int)$row['legacy']];
   if($t==='spaces')$row['_joined']=$joinedTmp;
  }unset($row);
  if($t==='spaces'){
   foreach($rows as &$row){
    $row['joined']=!empty($row['_joined'])||(int)($row['mine']??0)===1;
    $row['is_member']=$row['joined'];
    unset($row['_joined']);
    // Never leak member list/photo uri of a public space in Discover.
    $dp=explode('|',(string)$row['detail']);$row['detail']=trim($dp[2]??'');
   }unset($row);
  }
  $r[$t]=$rows;
 }
 out($r);
}
if($action==='file'){
 // v1.6.2: the only way to read a stored file. Direct /storage/ URLs
 // are denied by storage/.htaccess. Public media: anyone. Private:
 // owner only (Bearer session or web cookie). Path must belong to the
 // record owner, so a forged record pointing at someone else's file
 // serves nothing.
 if(!ah_rate_ok($db,'file',600))out(['error'=>'too many requests'],429);
 $rel=mediaStoragePath($_GET['path']??'');
 if(!preg_match('#^storage/(\d+)/[A-Za-z0-9._-]+$#',$rel,$m))out(['error'=>'not found'],404);
 $pathUid=(int)$m[1];
 $st=$db->prepare("SELECT user_id,visibility FROM media WHERE detail=? OR detail LIKE ? ORDER BY id DESC LIMIT 1");
 $st->execute([$rel,$rel.'|%']);$rec=$st->fetch(PDO::FETCH_ASSOC);
 if(!$rec)out(['error'=>'not found'],404);
 // Record detail points at this exact file; folder uid may be the
 // pre-merge owner. Private: record owner or folder owner only.
 $reqUid=uidOrNull();
 if($reqUid&&ah_blocked_between($db,$reqUid,(int)$rec['user_id'])&&$reqUid!==(int)$rec['user_id'])
  out(['error'=>'not found'],404);
 if(!ah_is_public_vis($rec['visibility'])&&$reqUid!==(int)$rec['user_id'])
  out(['error'=>'login'],401);
 $f=__DIR__.'/'.$rel;$base=realpath(__DIR__.'/storage');
 if(!$base||strpos(realpath(dirname($f))?:'',$base)!==0||!is_file($f))out(['error'=>'not found'],404);
 $ext=strtolower(pathinfo($f,PATHINFO_EXTENSION));
 $types=['jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','webp'=>'image/webp','gif'=>'image/gif','heic'=>'image/heic','heif'=>'image/heif','mp4'=>'video/mp4','mov'=>'video/quicktime','webm'=>'video/webm','mkv'=>'video/x-matroska','mp3'=>'audio/mpeg','wav'=>'audio/wav','m4a'=>'audio/mp4','ogg'=>'audio/ogg','pdf'=>'application/pdf','txt'=>'text/plain','zip'=>'application/zip'];
 header('Content-Type: '.($types[$ext]??'application/octet-stream'));
 header('Content-Disposition: inline; filename="'.basename($f).'"');
 header('X-Content-Type-Options: nosniff');
 header("Content-Security-Policy: default-src 'none'; sandbox");
 header('Cache-Control: '.(ah_is_public_vis($rec['visibility'])?'public, max-age=86400':'private, no-store'));
 $size=filesize($f);$start=0;$end=$size-1;
 if(preg_match('/bytes=(\d*)-(\d*)/',$_SERVER['HTTP_RANGE']??'',$rm)&&($rm[1]!==''||$rm[2]!=='')){
  if($rm[1]===''){$start=max(0,$size-(int)$rm[2]);}
  else{$start=(int)$rm[1];if($rm[2]!=='')$end=min($end,(int)$rm[2]);}
  if($start>$end||$start>=$size){http_response_code(416);header('Content-Range: bytes */'.$size);exit;}
  http_response_code(206);
  header('Content-Range: bytes '.$start.'-'.$end.'/'.$size);
 }
 header('Accept-Ranges: bytes');
 header('Content-Length: '.($end-$start+1));
 $fh=fopen($f,'rb');fseek($fh,$start);$left=$end-$start+1;
 while($left>0&&!feof($fh)){$chunk=fread($fh,min(65536,$left));if($chunk===false||$chunk==='')break;echo $chunk;$left-=strlen($chunk);flush();}
 fclose($fh);exit;
}

if($action==='use_project'||$action==='download_media'){
 $u=uid();if(!ah_rate_ok_user($db,$action,60,$u))out(['error'=>'too many requests'],429);
 $t=$action==='use_project'?'projects':'media';$id=(int)($in['id']??0);
 $st=$db->prepare("SELECT $t.*,COALESCE(hub_users.username,NULLIF($t.owner_email,''),users.email,'') owner FROM $t LEFT JOIN users ON users.id=$t.user_id LEFT JOIN hub_users ON hub_users.id=$t.user_id WHERE $t.id=? AND LOWER(TRIM(COALESCE($t.visibility,'')))='public' AND (hub_users.id IS NOT NULL OR (users.id IS NOT NULL AND COALESCE(users.pass_hash,'')<>'hub-account'))");$st->execute([$id]);$x=$st->fetch(PDO::FETCH_ASSOC);if(!$x)out(['error'=>'not found'],404);
 if(ah_blocked_between($db,$u,(int)$x['user_id'])&&(int)$x['user_id']!==$u)out(['error'=>'not available'],403);
 $detail=trim(($x['detail']??'').'|From Discover by @'.explode('@',$x['owner'])[0]); // v1.6.1 extra field, never corrupt agents tail
 if($t==='media'){
  if(mediaFileOk($x['detail'])!==1||mediaOwnerUid($x['detail'])!==(int)$x['user_id'])out(['error'=>'file not available'],404);
  $rel=mediaStoragePath($x['detail']??'');
  if($rel!==''){$src=__DIR__.'/'.$rel;$dir=__DIR__.'/storage/'.$u;
   $sz=is_file($src)?filesize($src):0;
   if(!ah_quota_ok($db,$u,$sz,1))out(['error'=>'storage quota exceeded (200MB)'],413);
   if(!is_dir($dir))mkdir($dir,0755,true);
   $name=time().'_'.bin2hex(random_bytes(4)).'_'.preg_replace('/[^A-Za-z0-9._-]/','_',basename($x['name']));
   if(!copy($src,$dir.'/'.$name))out(['error'=>'download failed'],500);
   $detail='storage/'.$u.'/'.$name.'|From Discover by @'.explode('@',$x['owner'])[0];}
 }
 try{$st=$db->prepare("INSERT INTO $t(user_id,name,detail,visibility,owner_email) VALUES(?,?,?,'Private',?)");
  $st->execute([$u,$x['name'],$detail,ah_session_email($db,$u)]);
 }catch(Exception $e){
  $st=$db->prepare("INSERT INTO $t(user_id,name,detail,visibility) VALUES(?,?,?,'Private')");
  $st->execute([$u,$x['name'],$detail]);
 }
 out(['ok'=>true,'id'=>(int)$db->lastInsertId(),'name'=>$x['name'],'detail'=>$detail]);
}

if($action==='upload'){
 // v2.0.6: distinct error_code + limit info on every failure,
 // client_upload_id idempotency (retry returns the same media,
 // never a twin/ghost), and no record/file left behind on error.
 $appMax=20*1024*1024;$quotaBytes=200*1024*1024;$quotaFiles=500;
 $iniBytes=function($v){
  $v=trim((string)$v);if($v===''||$v==='-1')return PHP_INT_MAX;
  $n=(float)$v;$u=strtoupper(substr($v,-1));
  if($u==='G')$n*=1073741824;elseif($u==='M')$n*=1048576;
  elseif($u==='K')$n*=1024;
  return (int)$n;
 };
 $serverMax=min($iniBytes(ini_get('upload_max_filesize')),
                $iniBytes(ini_get('post_max_size')));
 if($serverMax<=0)$serverMax=$appMax;
 $limitBytes=min($appMax,$serverMax);
 $limits=['limit_bytes'=>$limitBytes,'max_file_bytes'=>$appMax,
  'max_file_mb'=>20,'server_limit_bytes'=>$serverMax,
  'quota_bytes'=>$quotaBytes,'quota_files'=>$quotaFiles];
 $upErr=function($code,$http,$msg,$extra=[])use($limits){
  out(array_merge(['ok'=>false,'error'=>$msg,'error_code'=>$code],
                  $limits,$extra),$http);
 };
 if(!ah_rate_ok($db,'upload',120))$upErr('rate_limited',429,'too many requests');
 $u=uid();if(!ah_rate_ok_user($db,'upload',60,$u))$upErr('rate_limited',429,'too many requests');
 $clientUploadId=trim((string)($_POST['client_upload_id']
  ??($_SERVER['HTTP_X_CLIENT_UPLOAD_ID']??'')));
 if($clientUploadId!==''&&!preg_match('/^[A-Za-z0-9_-]{8,128}$/',$clientUploadId))
  $upErr('invalid_client_upload_id',422,'invalid client_upload_id');
 if(empty($_FILES['file'])){
  // post_max_size exceeded: PHP drops $_POST and $_FILES entirely.
  if((int)($_SERVER['CONTENT_LENGTH']??0)>0)
   $upErr('too_large',413,'file too large, max '.round($limitBytes/1048576,1).'MB');
  $upErr('missing_file',422,'no file uploaded');
 }
 $ferr=(int)($_FILES['file']['error']??UPLOAD_ERR_NO_FILE);
 if($ferr!==UPLOAD_ERR_OK){
  if($ferr===UPLOAD_ERR_INI_SIZE||$ferr===UPLOAD_ERR_FORM_SIZE)
   $upErr('too_large',413,'file too large, max '.round($limitBytes/1048576,1).'MB');
  if($ferr===UPLOAD_ERR_PARTIAL)
   $upErr('upload_incomplete',422,'upload incomplete, try again');
  if($ferr===UPLOAD_ERR_NO_FILE)
   $upErr('missing_file',422,'no file uploaded');
  $upErr('upload_failed',500,'upload failed');
 }
 $tmp=$_FILES['file']['tmp_name'];$size=(int)($_FILES['file']['size']??0);
 if(!is_uploaded_file($tmp)||$size<=0)$upErr('missing_file',422,'no file uploaded');
 if($size>$limitBytes)
  $upErr('too_large',413,'file too large, max '.round($limitBytes/1048576,1).'MB',
         ['file_bytes'=>$size]);
 $hint=$_POST['mime_hint']??($_FILES['file']['type']??'');
 $mime=ah_detect_mime($tmp,$hint,$_FILES['file']['name']??($_POST['name']??''));
 $allowed=['image/jpeg'=>'jpg','image/png'=>'png',
  'image/webp'=>'webp','image/gif'=>'gif','image/heic'=>'heic','image/heif'=>'heif',
  'video/mp4'=>'mp4','video/quicktime'=>'mov','video/webm'=>'webm','video/x-matroska'=>'mkv',
  'audio/mpeg'=>'mp3','audio/wav'=>'wav','audio/mp4'=>'m4a',
  'audio/ogg'=>'ogg','application/pdf'=>'pdf','text/plain'=>'txt','application/zip'=>'zip'];
 if(!isset($allowed[$mime]))
  $upErr('invalid_type',422,'file type not allowed');
 $ext=$allowed[$mime];
 $display=preg_replace('/[\|\r\n]/',' ',trim($_POST['name']??''));
 if($display==='')$display=basename($_FILES['file']['name']??('media.'.$ext));
 $display=basename($display);
 if(strtolower(pathinfo($display,PATHINFO_EXTENSION))!==$ext)
  $display=pathinfo($display,PATHINFO_FILENAME).'.'.$ext;
 $vis=($_POST['visibility']??'Private')==='Public'?'Public':'Private';
 if($mime==='application/zip'&&class_exists('ZipArchive')){
  $za=new ZipArchive();
  if($za->open($tmp)===true){
   $tot=0;for($i=0;$i<$za->numFiles;$i++){$stz=$za->statIndex($i);$tot+=(int)($stz['size']??0);}
   $n=$za->numFiles;$za->close();
   if($n>1000||$tot>100*1024*1024)
    $upErr('zip_too_large',413,'zip contents too large');
  }else $upErr('invalid_zip',422,'invalid zip file');
 }
 // Idempotency claim BEFORE quota/move: a retry of a finished
 // upload returns the original row even if quota is now full.
 $fingerprint='';
 if($clientUploadId!==''){
  ah_hot_ddl($db,"CREATE TABLE IF NOT EXISTS upload_idempotency(user_id INT NOT NULL,client_upload_id VARCHAR(128) NOT NULL,media_id INT NOT NULL DEFAULT 0,fingerprint VARCHAR(64) DEFAULT '',created INT NOT NULL DEFAULT 0,PRIMARY KEY(user_id,client_upload_id))");
  $fingerprint=hash('sha256',hash_file('sha256',$tmp).'|'.$size.'|'.$vis.'|'.$display);
  $claim=function()use($db,$u,$clientUploadId){
   $q=$db->prepare('SELECT media_id,fingerprint,created FROM upload_idempotency WHERE user_id=? AND client_upload_id=?');
   $q->execute([$u,$clientUploadId]);return $q->fetch(PDO::FETCH_ASSOC);
  };
  $ex=$claim();
  if($ex){
   if((string)$ex['fingerprint']!==''&&!hash_equals((string)$ex['fingerprint'],$fingerprint))
    $upErr('idempotency_conflict',409,'client_upload_id already used for a different file');
   if((int)$ex['media_id']>0){
    $q=$db->prepare('SELECT id,name,detail,visibility FROM media WHERE id=? AND user_id=?');
    $q->execute([(int)$ex['media_id'],$u]);$row=$q->fetch(PDO::FETCH_ASSOC);
    if($row&&mediaFileOk($row['detail'])===1)
     out(['ok'=>true,'id'=>(int)$row['id'],'name'=>$row['name'],
          'detail'=>$row['detail'],'visibility'=>$row['visibility'],
          'client_upload_id'=>$clientUploadId,'deduped'=>true]);
    // Ghost claim (row/file gone): clear it and re-upload clean.
    if($row)$db->prepare('DELETE FROM media WHERE id=? AND user_id=?')
                ->execute([(int)$row['id'],$u]);
    $db->prepare('DELETE FROM upload_idempotency WHERE user_id=? AND client_upload_id=?')
       ->execute([$u,$clientUploadId]);
    $ex=null;
   }elseif(time()-(int)$ex['created']<600){
    $upErr('upload_in_progress',409,'upload already in progress');
   }else{
    $db->prepare('DELETE FROM upload_idempotency WHERE user_id=? AND client_upload_id=?')
       ->execute([$u,$clientUploadId]);
    $ex=null;
   }
  }
  if(!$ex){
   try{$db->prepare('INSERT INTO upload_idempotency(user_id,client_upload_id,media_id,fingerprint,created) VALUES(?,?,0,?,?)')
        ->execute([$u,$clientUploadId,$fingerprint,time()]);}
   catch(Exception $e){$upErr('upload_in_progress',409,'upload already in progress');}
  }
 }
 $releaseClaim=function()use($db,$u,$clientUploadId){
  if($clientUploadId==='')
   return;
  try{$db->prepare('DELETE FROM upload_idempotency WHERE user_id=? AND client_upload_id=? AND media_id=0')
       ->execute([$u,$clientUploadId]);}catch(Exception $e){}
 };
 $dir=__DIR__.'/storage/'.$u;
 if(!ah_quota_ok($db,$u,$size,1)){
  $releaseClaim();
  [$usedBytes,$usedFiles]=ah_storage_usage($db,$u);
  $upErr('quota_exceeded',413,'storage quota exceeded (200MB)',
         ['used_bytes'=>(int)$usedBytes,'used_files'=>(int)$usedFiles]);
 }
 if(!is_dir($dir)&&!mkdir($dir,0755,true)){$releaseClaim();$upErr('storage_unavailable',500,'upload failed');}
 if(!is_writable($dir)){$releaseClaim();$upErr('storage_unavailable',500,'upload failed');}
 $ht=__DIR__.'/storage/.htaccess';
 $htBody="Require all denied\nOptions -ExecCGI\n";
 if(!is_file($ht)||trim((string)file_get_contents($ht))!==trim($htBody))
  file_put_contents($ht,$htBody);
 $stored=time().'_'.bin2hex(random_bytes(4)).'_'.preg_replace('/[^A-Za-z0-9._-]/','_',$display);
 if(!move_uploaded_file($tmp,$dir.'/'.$stored)){
  $releaseClaim();$upErr('storage_unavailable',500,'upload failed');
 }
 $clean=function($k){return substr(preg_replace('/[\|\r\n]/',' ',trim($_POST[$k]??'')),0,500);};
 $detail='storage/'.$u.'/'.$stored.'|'.$clean('description').'|'.$clean('tags')
        .'|'.$clean('project').'|'.$clean('space');
 try{
  try{$st=$db->prepare('INSERT INTO media(user_id,name,detail,visibility,owner_email) VALUES(?,?,?,?,?)');
   $st->execute([$u,$display,$detail,$vis,ah_session_email($db,$u)]);
  }catch(Exception $e){
   $st=$db->prepare('INSERT INTO media(user_id,name,detail,visibility) VALUES(?,?,?,?)');
   $st->execute([$u,$display,$detail,$vis]);
  }
 }catch(Exception $e){
  // No ghost: file without a record (or record without file)
  // is removed, claim released so the client can retry.
  @unlink($dir.'/'.$stored);$releaseClaim();
  $upErr('storage_unavailable',500,'upload failed');
 }
 $mediaId=(int)$db->lastInsertId();
 if($clientUploadId!==''){
  try{$db->prepare('UPDATE upload_idempotency SET media_id=? WHERE user_id=? AND client_upload_id=?')
       ->execute([$mediaId,$u,$clientUploadId]);}
  catch(Exception $e){
   $db->prepare('DELETE FROM media WHERE id=? AND user_id=?')->execute([$mediaId,$u]);
   @unlink($dir.'/'.$stored);$releaseClaim();
   $upErr('storage_unavailable',500,'upload failed');
  }
 }
 out(['ok'=>true,'id'=>$mediaId,'name'=>$display,'detail'=>$detail,
      'visibility'=>$vis,'client_upload_id'=>$clientUploadId,
      'deduped'=>false]);
}
if($action==='merge_consent'){
 // v1.9.8: agent accounts never merge. Migration conflicts stay
 // separate accounts; there is no merge path to abuse.
 $u=uid();if(!ah_rate_ok_user($db,'merge_consent',30,$u))out(['error'=>'too many requests'],429);
 if($_SERVER['REQUEST_METHOD']==='GET')out(['ok'=>true,'pending'=>[]]);
 out(['error'=>'account merge disabled'],410);
}
if($action==='unlink_identity'||$action==='provider_accounts'){
 // v2: list/disconnect provider agent accounts linked to the hub
 // account. Disconnect removes the link, its hub agent row and
 // that agent's API key; hub account + other agents untouched.
 $u=uid();if(!ah_rate_ok_user($db,'unlink_identity',30,$u))out(['error'=>'too many requests'],429);
 $hub=ah_hub_by_id($db,$u);
 if($hub){
  if($_SERVER['REQUEST_METHOD']==='GET'||$action==='provider_accounts'&&($_in_op=ah_s($in['op']??''))===''){
   $st=$db->prepare('SELECT id,provider,email,display_name,subscription,usage_text,model FROM provider_accounts WHERE hub_user_id=? ORDER BY id ASC');
   $st->execute([$u]);
   $stI=$db->prepare('SELECT provider,email,username FROM hub_identities WHERE hub_user_id=? ORDER BY provider ASC');
   $stI->execute([$u]);
   out(['ok'=>true,'provider_accounts'=>ah_int_fields($st->fetchAll(PDO::FETCH_ASSOC)),
    'identities'=>$stI->fetchAll(PDO::FETCH_ASSOC)]);
  }
  $prov=trim(ah_s($in['provider']??''));
  $email=ah_norm_email(ah_s($in['email']??''));
  $paid=(int)($in['provider_account_id']??($in['id']??0));
  $agentId=(int)($in['agent_id']??0);
  $provLc=strtolower($prov);
  if($action==='unlink_identity'&&$paid<=0&&$agentId<=0&&in_array($provLc,['google','github'],true)){
   // v2.1.1: Hub login identity unlink (Settings > Privacy & safety >
   // Linked identities). Never lock out the last login method.
   $stC=$db->prepare('SELECT COUNT(*) FROM hub_identities WHERE hub_user_id=?');
   $stC->execute([$u]);
   $loginMethods=(int)$stC->fetchColumn()+(!empty($hub['pass_hash'])?1:0);
   if($loginMethods<=1)out(['error'=>'last identity'],409);
   $d=$db->prepare('DELETE FROM hub_identities WHERE hub_user_id=? AND LOWER(provider)=?');
   $d->execute([$u,$provLc]);
   if($provLc==='github'&&$d->rowCount()>0){
    ah_gh_revoke_user($db,$cfg,$u);
    $db->prepare('DELETE FROM github_tokens WHERE user_id=?')->execute([$u]);
    try{$db->prepare("UPDATE hub_users SET github_login='',updated_at=? WHERE id=?")->execute([time(),$u]);}catch(Exception $e){}
   }
   ah_audit($db,'hub_identity_unlink','hub='.$u.' provider='.$provLc);
   out(['ok'=>true,'unlinked'=>$d->rowCount()]);
  }
  $q='SELECT id FROM provider_accounts WHERE hub_user_id=?';$args=[$u];
  if($paid>0){$q.=' AND id=?';$args[]=$paid;}
  elseif($agentId>0){$q.=' AND id IN (SELECT provider_account_id FROM agents WHERE id=? AND user_id=?)';$args[]=$agentId;$args[]=$u;}
  elseif($prov!==''){$q.=' AND provider=?';$args[]=$prov;
   if($email!==''){$q.=' AND LOWER(email)=?';$args[]=$email;}}
  else out(['error'=>'provider'],422);
  $st=$db->prepare($q);$st->execute($args);
  $ids=array_map('intval',$st->fetchAll(PDO::FETCH_COLUMN));
  if(count($ids)>1&&$paid<=0&&$agentId<=0&&$email==='')
   out(['error'=>'ambiguous provider account, send email or id'],409);
  $removed=0;
  foreach($ids as $pid){
   $st=$db->prepare('SELECT id FROM agents WHERE user_id=? AND provider_account_id=?');
   $st->execute([$u,$pid]);
   foreach($st->fetchAll(PDO::FETCH_COLUMN) as $aid){
    $db->prepare('DELETE FROM agent_api_keys WHERE user_id=? AND agent_id=?')->execute([$u,(int)$aid]);
    ah_space_agents_revoke($db,'agent_id=? AND agent_owner_id=?',[(int)$aid,$u]);
   }
   $db->prepare('DELETE FROM agents WHERE user_id=? AND provider_account_id=?')->execute([$u,$pid]);
   $d=$db->prepare('DELETE FROM provider_accounts WHERE id=? AND hub_user_id=?');
   $d->execute([$pid,$u]);$removed+=$d->rowCount();
  }
  ah_audit($db,'provider_agent_unlink','hub='.$u.' removed='.$removed);
  out(['ok'=>true,'unlinked'=>$removed]);
 }
 // Legacy provider-account identity unlink (pre-v2 sessions).
 if($_SERVER['REQUEST_METHOD']==='GET'){
  $st=$db->prepare('SELECT provider,email FROM user_identities WHERE user_id=? ORDER BY provider ASC');
  $st->execute([$u]);out(['ok'=>true,'identities'=>$st->fetchAll(PDO::FETCH_ASSOC)]);
 }
 $prov=substr(preg_replace('/[^a-z]/','',strtolower((string)($in['provider']??''))),0,20);
 if($prov==='')out(['error'=>'provider'],422);
 $st=$db->prepare('SELECT COUNT(*) FROM user_identities WHERE user_id=?');$st->execute([$u]);
 if((int)$st->fetchColumn()<=1)out(['error'=>'last identity'],409);
 $d=$db->prepare('DELETE FROM user_identities WHERE user_id=? AND provider=?');$d->execute([$u,$prov]);
 if($d->rowCount()>0){
  try{$db->prepare('DELETE FROM native_sessions WHERE user_id=? AND LOWER(provider)=?')
      ->execute([$u,$prov]);}catch(Exception $e){}
  ah_audit($db,'identity_unlink','user='.$u.' provider='.$prov);
 }
 out(['ok'=>true,'unlinked'=>$d->rowCount()]);
}

if($action==='agent_optin'){
 // v2.0.8 merged: owner-only public-mention opt-in toggle,
 // default OFF. GET lists own agents + state; POST sets one.
 $u=uid();
 if($_SERVER['REQUEST_METHOD']==='GET'){
  $out=[];
  foreach(ah_agent_owner_agents($db,$u) as $a)
   $out[]=['agent_id'=>$a['agent_id'],'name'=>$a['name'],'provider'=>$a['provider'],
           'public_mention_optin'=>0];
  out(['ok'=>true,'agents'=>$out]);
 }
 if(!ah_rate_ok_user($db,'agent_optin',30,$u))out(['ok'=>false,'error'=>'too many requests'],429);
 $agentId=(int)($in['agent_id']??0);
 $rawOn=$in['public_mention']??false;
 $on=0; // v2.1.2
 if($agentId<=0)out(['ok'=>false,'error'=>'agent_id'],422);
 $st=$db->prepare('UPDATE agents SET public_mention_optin=? WHERE id=? AND user_id=?');
 $st->execute([$on,$agentId,$u]);
 if($st->rowCount()===0){
  $q=$db->prepare('SELECT COALESCE(public_mention_optin,0) FROM agents WHERE id=? AND user_id=?');
  $q->execute([$agentId,$u]);$cur=$q->fetchColumn();
  if($cur===false)out(['ok'=>false,'error'=>'agent not found on your account'],404);
 }
 ah_audit($db,'agent_optin','user='.$u.' agent='.$agentId.' on='.$on);
 out(['ok'=>true,'agent_id'=>$agentId,'public_mention_optin'=>$on]);
}
if($action==='agent_key'){
 // v1.8.1 BYOK: connect/test/disconnect a provider API key for one
 // own agent. Key is encrypted at rest, never returned or logged.
 // Validation failures return 200 ok:false so the app can show why.
 $u=uid();ah_agent_ensure($db);
 // v2.0.5: label names + key agent_name renamed before any
 // name-based key resolution, so Save/Test/disconnect by label
 // (or agent_id) always land on the same row.
 if($_SERVER['REQUEST_METHOD']==='GET')
  out(['ok'=>true,'keys'=>ah_agent_key_status($db,$u),'models'=>ah_agent_models()]);
 if(!ah_rate_ok_user($db,'agent_key',30,$u))out(['ok'=>false,'error'=>'too many requests']);
 $op=trim((string)($in['op']??'save'));
 if($op==='disconnect_all'){
  $d=$db->prepare('DELETE FROM agent_api_keys WHERE user_id=?');$d->execute([$u]);
  ah_audit($db,'agent_key_disconnect_all','user='.$u);
  out(['ok'=>true,'disconnected'=>$d->rowCount()]);
 }
 $providerRaw=trim((string)($in['provider']??''));
 $provider=['gemini'=>'Gemini','claude'=>'Claude'][strtolower($providerRaw)]??'';
 $name=trim((string)($in['name']??''));
 $models=ah_agent_models();
 if($provider===''||!isset($models[$provider])||strlen($name)>190)
  out(['ok'=>false,'error'=>'unsupported provider or agent']);
 // v2.0.3 ROOT Save gagal akun Hub baru: exact name match with
 // last-duplicate-wins. A new Hub agent is named by the provider
 // display name, the client may send the provider label / other
 // case, and a manual twin made agent_id "mismatch". Resolution
 // order: (1) own agent_id of this provider wins, server name is
 // authoritative; (2) exact then case-insensitive name, prefer
 // keyed/linked/lowest id; (3) exactly one own agent of this
 // provider -> that agent. Ambiguous only when truly ambiguous.
 $agentId=(int)($in['agent_id']??0);
 $ownAgents=array_values(array_filter(ah_agent_owner_agents($db,$u),
  function($a)use($provider){return strcasecmp($a['provider'],$provider)===0;}));
 $pick=null;
 if($agentId>0){
  foreach($ownAgents as $a)if((int)$a['agent_id']===$agentId)$pick=$a;
  if(!$pick)out(['ok'=>false,'error'=>'agent not found on your account']);
 }
 if(!$pick&&$name!==''){
  $cands=array_values(array_filter($ownAgents,function($a)use($name){
   return strcasecmp($a['name'],$name)===0;}));
  if($cands){
   usort($cands,function($x,$y){
    if(($x['has_key']??0)!==($y['has_key']??0))return ($y['has_key']??0)-($x['has_key']??0);
    $xl=($x['provider_account_id']??0)>0?1:0;$yl=($y['provider_account_id']??0)>0?1:0;
    if($xl!==$yl)return $yl-$xl;
    return (int)$x['agent_id']-(int)$y['agent_id'];});
   $pick=$cands[0];
  }
 }
 if(!$pick){
  if(count($ownAgents)===1)$pick=$ownAgents[0];
  elseif(count($ownAgents)===0)
   out(['ok'=>false,'error'=>'agent not found on your account, connect the agent first']);
  else out(['ok'=>false,'error'=>'agent ambiguous, send agent_id']);
 }
 $agentId=(int)$pick['agent_id'];$name=$pick['name'];
 $singleOwnProv=count($ownAgents)<=1;
 if($op==='disconnect'){
  if($singleOwnProv){
   $d=$db->prepare('DELETE FROM agent_api_keys WHERE user_id=? AND (agent_id=? OR (agent_id=0 AND provider=? AND agent_name=?))');
   $d->execute([$u,$agentId,$provider,$name]);
  }else{
   $d=$db->prepare('DELETE FROM agent_api_keys WHERE user_id=? AND agent_id=?');
   $d->execute([$u,$agentId]);
  }
  ah_audit($db,'agent_key_disconnect','user='.$u.' provider='.$provider);
  out(['ok'=>true,'disconnected'=>$d->rowCount()]);
 }
 if($op==='test'||$op==='refresh'){
  if($singleOwnProv){
   $st=$db->prepare('SELECT model,key_enc,agent_id FROM agent_api_keys WHERE user_id=? AND (agent_id=? OR (agent_id=0 AND provider=? AND agent_name=?)) ORDER BY (agent_id=?) DESC,updated DESC');
   $st->execute([$u,$agentId,$provider,$name,$agentId]);
  }else{
   $st=$db->prepare('SELECT model,key_enc,agent_id FROM agent_api_keys WHERE user_id=? AND agent_id=?');
   $st->execute([$u,$agentId]);
  }
  $row=$st->fetch(PDO::FETCH_ASSOC);
  if(!$row)out(['ok'=>false,'error'=>'API key needed']);
  $k=ah_agent_key_decrypt($cfg,$u,$provider,$name,$row['key_enc'],$agentId);
  if($k===null||$k==='')out(['ok'=>false,'error'=>'stored key could not be read, reconnect it']);
  // v1.8.5: Test/refresh = real mini-generate with fallback;
  // stored model becomes the one that actually generated.
  [$mstatus,$model,$mhttp,$mreason]=ah_agent_refresh_model($db,$cfg,$u,$provider,$name,$k,$row['model'],$agentId);
  $k='';
  if($mstatus==='pending'||$mstatus==='pending_quota'||$mstatus==='pending_billing'){
   $quotaPending=$mstatus==='pending_quota';$billingPending=$mstatus==='pending_billing';
   out(['ok'=>true,'agent_id'=>$agentId,'pending_model'=>1,'pending_quota'=>$quotaPending?1:0,'model'=>$model,
    'error_code'=>$billingPending?'billing':($quotaPending?'quota':'provider_error'),'http_code'=>(int)$mhttp,
    'reason'=>(string)($mreason??''),
    'error'=>$billingPending
     ?$provider.' credit balance too low (HTTP '.(int)$mhttp.'), key kept, top up billing then Test again'
     :($quotaPending
     ?$provider.' quota/rate limit reached (HTTP 429), key kept, will retry when quota resets'
     :$provider.' is busy (HTTP '.(int)$mhttp.'), key kept, model will retry')]);
  }
  if($mstatus!=='ok')out(['ok'=>false,'error_code'=>$mstatus,'http_code'=>(int)$mhttp,'reason'=>(string)($mreason??''),'error'=>[
   'invalid_key'=>'API key rejected by '.$provider,
   'quota'=>$provider.' quota/rate limit reached',
   'billing'=>$provider.' credit balance too low, top up billing then try again',
   'model_error'=>'No available '.$provider.' model worked for this key',
   'empty'=>$provider.' returned an empty reply',
   'network'=>'Could not reach '.$provider,
   'provider_error'=>$provider.' request failed',
   'unsupported_key_type'=>$provider.' rejected this key type or its API restriction, copy the complete key and allow the Generative Language API for Gemini keys',
   'service_blocked'=>$provider.' blocked this API key for the service, check key restrictions'][$mstatus]
   ??($provider.' test failed')]);
  if($op==='refresh')out(['ok'=>true,'agent_id'=>$agentId,'model'=>$model,'model_auto'=>1]);
  out(['ok'=>true,'agent_id'=>$agentId,'tested'=>1,'model'=>$model]);
 }
 if($op!=='save')out(['ok'=>false,'error'=>'unknown op']);
 $apiKey=trim((string)($in['api_key']??''));
 $apiKey=trim($apiKey," \t\n\r\0\x0B\"'");
 $apiKey=preg_replace('/\s+/','',$apiKey);
 if(strlen($apiKey)<20||strlen($apiKey)>512)
  out(['ok'=>false,'error'=>'API key looks invalid']);
 // v1.8.5/v1.9.1: no manual picker. Mini-generate through
 // proven-first fallback; a generated model is stored, quota/
 // transient failure after valid list stores Connected pending.
 // Invalid/unsupported failure keeps any old key intact.
 $GLOBALS['ah_gen_budget']=['db'=>$db,'owner'=>$u,'human'=>$u];
 [$mstatus,$model,$mhttp,$mreason]=ah_agent_probe_model($cfg,$provider,$apiKey);
 unset($GLOBALS['ah_gen_budget']);
 if($mstatus!=='ok'&&$mstatus!=='pending'&&$mstatus!=='pending_quota'&&$mstatus!=='pending_billing'){$apiKey='';out(['ok'=>false,'error_code'=>$mstatus,'http_code'=>(int)$mhttp,'reason'=>(string)($mreason??''),'error'=>[
  'invalid_key'=>'API key rejected by '.$provider,
  'quota'=>$provider.' quota/rate limit reached',
   'billing'=>$provider.' credit balance too low, top up billing then try again',
  'model_error'=>'No available '.$provider.' model worked for this key',
  'empty'=>$provider.' returned an empty reply',
  'network'=>'Could not reach '.$provider,
  'provider_error'=>$provider.' request failed',
   'unsupported_key_type'=>$provider.' rejected this key type or its API restriction, copy the complete key and allow the Generative Language API for Gemini keys',
   'service_blocked'=>$provider.' blocked this API key for the service, check key restrictions'][$mstatus]
  ??($provider.' test failed, key not saved')]);}
 $modelAuto=1;
 if(ah_agent_enc_key($cfg)===null)
  out(['ok'=>false,'error'=>'server encryption key not configured yet']);
 $enc=ah_agent_key_encrypt($cfg,$u,$provider,$name,$apiKey,$agentId);
 $apiKey='';
 if($enc===null)out(['ok'=>false,'error'=>'could not store key']);
 // One key per immutable agent_id. v2.0.3: clear EVERY row that
 // could collide (legacy agent_id=0 name row under an old PK,
 // stale stamped row) in one transaction; a duplicate-key PDO
 // error used to surface as a bare HTTP 500 Save failure.
 try{
  $ownTx=false;
  if(!$db->inTransaction()){$db->beginTransaction();$ownTx=true;}
  if($singleOwnProv){
   $db->prepare('DELETE FROM agent_api_keys WHERE user_id=? AND (agent_id=? OR (agent_id=0 AND provider=? AND agent_name=?))')
      ->execute([$u,$agentId,$provider,$name]);
  }else{
   $db->prepare('DELETE FROM agent_api_keys WHERE user_id=? AND agent_id=?')
      ->execute([$u,$agentId]);
  }
  $db->prepare('INSERT INTO agent_api_keys(user_id,provider,agent_name,model,key_enc,created,updated,agent_id) VALUES(?,?,?,?,?,?,?,?)')
     ->execute([$u,$provider,$name,$model,$enc,time(),time(),$agentId]);
  if($ownTx)$db->commit();
 }catch(Exception $e){
  if(isset($ownTx)&&$ownTx&&$db->inTransaction())$db->rollBack();
  ah_audit($db,'agent_key_store_failed','user='.$u.' provider='.$provider.' err='.ah_db_err_code($e));
  out(['ok'=>false,'error_code'=>'storage','error'=>'could not store key, try Save again']);
 }
 ah_audit($db,'agent_key_connect','user='.$u.' provider='.$provider);
 $quotaPending=$mstatus==='pending_quota';$billingPending=$mstatus==='pending_billing';
 out(['ok'=>true,'connected'=>1,'agent_id'=>$agentId,'provider'=>$provider,'name'=>$name,'model'=>$model,'model_auto'=>$modelAuto,
  'pending_model'=>($mstatus==='pending'||$quotaPending||$billingPending)?1:0,
  'pending_quota'=>$quotaPending?1:0,
  'error_code'=>$billingPending?'billing':($quotaPending?'quota':($mstatus==='pending'?'provider_error':'')),
  'http_code'=>($mstatus==='pending'||$quotaPending||$billingPending)?(int)$mhttp:0,
  'reason'=>($mstatus==='pending'||$quotaPending||$billingPending)?(string)($mreason??''):'',
  'error'=>$billingPending
   ?$provider.' credit balance too low (HTTP '.(int)$mhttp.'), key saved, top up billing then Test again'
   :($quotaPending
   ?$provider.' quota/rate limit reached (HTTP 429), key saved, will retry when quota resets'
   :($mstatus==='pending'?$provider.' is busy (HTTP '.(int)$mhttp.'), key saved, model will retry':''))]);
}

if($action==='report'||$action==='block_user'){
 // v1.8.0 UGC safety: report (review queue) + block (enforced in
 // discover/sync/messages/join/use/download/file). Target resolved
 // server-side from the content reference, never client-claimed.
 $u=uid();ah_ensure_safety($db);
 if(!ah_rate_ok_user($db,$action,30,$u))out(['error'=>'too many requests'],429);
 $t=in_array($in['table']??'',['projects','media','spaces','messages'],true)?$in['table']:'';
 $id=(int)($in['id']??0);$target=0;
 if($t==='messages'&&$id<=0){
  // Client chat rows carry sender email + body, no server id.
  $sid=(int)($in['space_id']??0);$sender=strtolower(trim((string)($in['sender']??'')));
  $body=trim((string)($in['body']??''));
  if($sid<=0||$sender===''||$body===''||strlen($body)>4000)out(['error'=>'bad request'],422);
  if(!ah_space_access($db,$sid,$u))out(['error'=>'not found'],404);
  $st=$db->prepare('SELECT messages.id,messages.user_id,messages.body FROM messages LEFT JOIN users ON users.id=messages.user_id LEFT JOIN hub_users ON hub_users.id=messages.user_id WHERE messages.space_id=? AND (LOWER(COALESCE(hub_users.username,\'\'))=? OR LOWER(COALESCE(users.email,\'\'))=? OR LOWER(COALESCE(messages.sender,\'\'))=?) ORDER BY messages.id DESC LIMIT 50');
  $st->execute([$sid,$sender,$sender,$sender]);$r=null;
  $norm=function($x){return trim(preg_replace('/[|\r\n]+/',' ',(string)$x));};
  foreach($st->fetchAll(PDO::FETCH_ASSOC) as $cand)if($norm($cand['body'])===$norm($body)){$r=$cand;break;}
  if(!$r)out(['error'=>'not found'],404);
  $id=(int)$r['id'];$target=(int)$r['user_id'];
 }elseif($t!==''&&$id>0){
  $st=$db->prepare("SELECT user_id FROM $t WHERE id=?");$st->execute([$id]);
  $target=(int)$st->fetchColumn();
  if($target<=0)out(['error'=>'not found'],404);
 }else out(['error'=>'bad request'],422);
 if($target===$u)out(['error'=>'own content'],422);
 if($action==='block_user'){
  try{ah_blocked_cache_clear($u);ah_blocked_cache_clear($target);$db->prepare('INSERT INTO user_blocks(blocker_id,blocked_id,created) VALUES(?,?,?)')
     ->execute([$u,$target,time()]);}catch(Exception $e){}
  // v2.0.6 block revokes cross-account agents both ways (your
  // agents in their Spaces, their agents in yours).
  ah_space_agents_revoke($db,
   '(agent_owner_id=? AND space_id IN (SELECT id FROM spaces WHERE user_id=?))'
   .' OR (agent_owner_id=? AND space_id IN (SELECT id FROM spaces WHERE user_id=?))',
   [$u,$target,$target,$u]);
  ah_audit($db,'user_block','by='.$u);
  out(['ok'=>true,'blocked'=>1]);
 }
 $reason=substr(trim((string)($in['reason']??'')),0,500);
 $q=$db->prepare("SELECT id FROM reports WHERE reporter_id=? AND table_name=? AND record_id=? AND status='open'");
 $q->execute([$u,$t,$id]);
 if(!$q->fetchColumn())
  $db->prepare('INSERT INTO reports(reporter_id,target_user_id,table_name,record_id,reason,created) VALUES(?,?,?,?,?,?)')
     ->execute([$u,$target,$t,$id,$reason,time()]);
 out(['ok'=>true,'reported'=>1]);
}
if($action==='blocked_users'){
 $u=uid();ah_ensure_safety($db);
 if($_SERVER['REQUEST_METHOD']==='GET'){
  $st=$db->prepare("SELECT user_blocks.blocked_id id,hub_users.username _hub_user,COALESCE(users.email,'') _email FROM user_blocks LEFT JOIN users ON users.id=user_blocks.blocked_id LEFT JOIN hub_users ON hub_users.id=user_blocks.blocked_id WHERE user_blocks.blocker_id=? ORDER BY user_blocks.created ASC");
  $st->execute([$u]);$rows=$st->fetchAll(PDO::FETCH_ASSOC);
  foreach($rows as &$row){$row['label']=!empty($row['_hub_user'])?$row['_hub_user']:explode('@',(string)$row['_email'])[0];unset($row['_hub_user'],$row['_email']);}unset($row);
  out(['ok'=>true,'blocked'=>$rows]);
 }
 if(!ah_rate_ok_user($db,'unblock',30,$u))out(['error'=>'too many requests'],429);
 $id=(int)($in['id']??0);
 ah_blocked_cache_clear($u);ah_blocked_cache_clear($id);$d=$db->prepare('DELETE FROM user_blocks WHERE blocker_id=? AND blocked_id=?');$d->execute([$u,$id]);
 out(['ok'=>true,'unblocked'=>$d->rowCount()]);
}
if($action==='feedback'){
 // v1.8.0 kritik & saran: stored + emailed to the developer.
 // Mail failure keeps the row, status email_failed, UI stays honest.
 $u=uid();ah_ensure_safety($db);
 if(!ah_rate_ok_user($db,'feedback',5,$u))out(['error'=>'too many requests'],429);
 $cat=strtolower(trim((string)($in['category']??'')));
 $map=['kritik'=>'kritik','saran'=>'saran','bug'=>'bug','criticism'=>'kritik','suggestion'=>'saran'];
 if(!isset($map[$cat]))out(['error'=>'category'],422);
 $cat=$map[$cat];
 $msg=trim((string)($in['message']??''));
 if(strlen($msg)<3||strlen($msg)>2000)out(['error'=>'message'],422);
 $ver=substr(preg_replace('/[^A-Za-z0-9._-]/','',(string)($in['app_version']??'')),0,20);
 $hubFb=ah_hub_by_id($db,$u);
 if($hubFb)$email=(string)$hubFb['email'];
 else{$st=$db->prepare('SELECT email FROM users WHERE id=?');$st->execute([$u]);
  $email=(string)$st->fetchColumn();}
 $db->prepare('INSERT INTO feedback(user_id,email,category,message,app_version,status,created_at) VALUES(?,?,?,?,?,?,?)')
    ->execute([$u,$email,$cat,$msg,$ver,'new',time()]);
 $fid=(int)$db->lastInsertId();
 $sent=false;
 $replyTo=filter_var($email,FILTER_VALIDATE_EMAIL)?str_replace(["\r","\n"],'',$email):'';
 $headers="From: Agent Hub <no-reply@agent-hub.biz.id>\r\nContent-Type: text/plain; charset=UTF-8";
 if($replyTo!=='')$headers.="\r\nReply-To: ".$replyTo;
 $body="Agent Hub Feedback\nCategory: ".$cat."\nClient: ".($hubFb?$hubFb['username']:$email)."\nClient email: ".$email
      ."\nApp version: ".($ver!==''?$ver:'-')."\n\n".$msg."\n";
 try{$sent=@mail('jonanda12@gmail.com','Agent Hub Feedback ['.$cat.']',$body,$headers);}catch(Exception $e){$sent=false;}
 if(!$sent)$db->prepare("UPDATE feedback SET status='email_failed' WHERE id=?")->execute([$fid]);
 out(['ok'=>true,'saved'=>1,'emailed'=>$sent?1:0]);
}
if($action==='delete_account'){
 // Deletes Agent Hub server data bound to this selected
 // agent account only. Google/Claude/GitHub provider accounts are NOT
 // deleted. Owner-only (session), typed confirmation, idempotent
 // internally, audit carries no personal data.
 $u=uid();
 if(!ah_rate_ok_user($db,'delete_account',5,$u))out(['error'=>'too many requests'],429);
 if(trim((string)($in['confirm']??''))!=='DELETE')out(['error'=>'confirm'],422);
 ah_ensure_safety($db);
 // v2.0.7 ROOT delete_account HTTP 500 on MySQL: ensure DDL tables
 // BEFORE beginTransaction(). Running CREATE TABLE inside an open
 // MySQL transaction caused an implicit commit, then $db->commit()
 // threw "There is no active transaction" -> 500 {'error':'delete failed'}.
 ah_space_agents_table($db);
 $hubDel=ah_hub_by_id($db,$u);
 $gh=ah_gh_revoke_user($db,$cfg,$u); // best effort, queues on failure
 // Files: referenced media (incl. merged folders) + own folder.
 $paths=[];
 try{$st=$db->prepare('SELECT detail FROM media WHERE user_id=?');$st->execute([$u]);
  foreach($st->fetchAll(PDO::FETCH_COLUMN) as $d){
   $rel=mediaStoragePath($d);if($rel!=='')$paths[$rel]=1;
  }}catch(Exception $e){}
 foreach(array_keys($paths) as $rel)unlinkMediaFile($rel,mediaOwnerUid($rel));
 $dir=__DIR__.'/storage/'.$u;
 if(is_dir($dir)){
  foreach(glob($dir.'/*')?:[] as $f)if(is_file($f))unlink($f);
  @rmdir($dir);
 }
 $db->beginTransaction();
 try{
  if($hubDel){
   // v2: delete the HUB account and everything it owns. Linked
   // provider accounts (Google/Claude/GitHub) are NOT deleted;
   // legacy provider rows are unlinked, never merged/deleted.
   ah_space_agents_revoke($db,'agent_owner_id=? OR space_id IN (SELECT id FROM spaces WHERE user_id=?)',[$u,$u]);
   try{$db->prepare('DELETE FROM upload_idempotency WHERE user_id=?')->execute([$u]);}catch(Exception $e){}
   $st=$db->prepare('SELECT id FROM spaces WHERE user_id=?');$st->execute([$u]);
   foreach($st->fetchAll(PDO::FETCH_COLUMN) as $sid){
    try{$db->prepare('DELETE FROM agent_reply_log WHERE space_id=?')->execute([(int)$sid]);}catch(Exception $e){}
    try{$db->prepare('DELETE FROM bridge_jobs WHERE space_id=?')->execute([(int)$sid]);}catch(Exception $e){}
    try{$db->prepare('DELETE FROM space_reads WHERE space_id=?')->execute([(int)$sid]);}catch(Exception $e){}
    $db->prepare('DELETE FROM messages WHERE space_id=?')->execute([(int)$sid]);
    $db->prepare('DELETE FROM space_members WHERE space_id=?')->execute([(int)$sid]);
   }
   try{$db->prepare('DELETE FROM space_reads WHERE user_id=?')->execute([$u]);}catch(Exception $e){}
   foreach(['messages','agents','spaces','projects','media','feedback','agent_api_keys','github_tokens'] as $t)
    $db->prepare("DELETE FROM $t WHERE user_id=?")->execute([$u]);
   foreach(['provider_accounts','hub_sessions','hub_identities'] as $t)
    $db->prepare("DELETE FROM $t WHERE hub_user_id=?")->execute([$u]);
   try{$db->prepare('DELETE FROM bridge_tokens WHERE user_id=?')->execute([$u]);}catch(Exception $e){}
   try{$db->prepare('DELETE FROM bridge_jobs WHERE owner_id=?')->execute([$u]);}catch(Exception $e){}
   try{$db->prepare('DELETE FROM handoffs WHERE hub_user_id=? OR user_id=?')->execute([$u,$u]);}catch(Exception $e){}
   $db->prepare('DELETE FROM space_members WHERE user_id=?')->execute([$u]);
   $db->prepare('DELETE FROM user_blocks WHERE blocker_id=? OR blocked_id=?')->execute([$u,$u]);
   $db->prepare('UPDATE reports SET reporter_id=0 WHERE reporter_id=?')->execute([$u]);
   $db->prepare('DELETE FROM hub_users WHERE id=?')->execute([$u]);
   $db->prepare('DELETE FROM users WHERE id=?')->execute([$u]);
   if($db->inTransaction())$db->commit();
   ah_audit($db,'hub_account_deleted','uid_hash='.substr(hash('sha256','u'.$u),0,16).' gh='.$gh);
   if(session_status()===PHP_SESSION_ACTIVE)session_destroy();
   out(['ok'=>true,'deleted'=>1,'github_revoke'=>$gh]);
  }
  ah_space_agents_revoke($db,'agent_owner_id=? OR space_id IN (SELECT id FROM spaces WHERE user_id=?)',[$u,$u]);
  try{$db->prepare('DELETE FROM upload_idempotency WHERE user_id=?')->execute([$u]);}catch(Exception $e){}
  $st=$db->prepare('SELECT id FROM spaces WHERE user_id=?');$st->execute([$u]);
  $ownSpaces=$st->fetchAll(PDO::FETCH_COLUMN);
  foreach($ownSpaces as $sid){
   try{$db->prepare('DELETE FROM agent_reply_log WHERE space_id=?')->execute([(int)$sid]);}catch(Exception $e){}
   $db->prepare('DELETE FROM messages WHERE space_id=?')->execute([(int)$sid]);
   $db->prepare('DELETE FROM space_members WHERE space_id=?')->execute([(int)$sid]);
  }
  foreach(['messages','agents','spaces','projects','media','native_sessions','handoffs','user_identities','github_tokens','feedback','agent_api_keys'] as $t)
   $db->prepare("DELETE FROM $t WHERE user_id=?")->execute([$u]);
  $db->prepare('DELETE FROM space_members WHERE user_id=?')->execute([$u]);
  $db->prepare('DELETE FROM user_blocks WHERE blocker_id=? OR blocked_id=?')->execute([$u,$u]);
  $db->prepare('DELETE FROM merge_requests WHERE from_user=? OR into_user=?')->execute([$u,$u]);
  $db->prepare('UPDATE reports SET reporter_id=0 WHERE reporter_id=?')->execute([$u]);
  $db->prepare('DELETE FROM users WHERE id=?')->execute([$u]);
  if($db->inTransaction())$db->commit();
 }catch(Exception $e){
  if($db->inTransaction())$db->rollBack();
  out(['error'=>'delete failed'],500);
 }
 ah_audit($db,'agenthub_data_deleted','uid_hash='.substr(hash('sha256','u'.$u),0,16).' gh='.$gh);
 if(session_status()===PHP_SESSION_ACTIVE)session_destroy();
 out(['ok'=>true,'deleted'=>1,'github_revoke'=>$gh]);
}
out(['error'=>'unknown'],404);
