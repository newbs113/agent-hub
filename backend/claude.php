<?php
session_name('agenthub');session_set_cookie_params(['path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Lax']);session_start();
$config=require __DIR__.'/config.php';require __DIR__.'/session_lib.php';ah_security_headers(false);$cid='clid_01GX5UyW3bjzki2hiwbFTTkk';$secret=$config['claude_secret']??'';
$redirect='https://agent-hub.biz.id/claude.php?action=callback';$action=is_string($_GET['action']??null)?$_GET['action']:'connect';
// v1.7.7-public: verify Claude id_token signature (JWKS ES256/RS256),
// iss/aud/exp/nbf/nonce before trusting any claim. Docs:
// identity.anthropic.com/users/.well-known/openid-configuration
function ah_b64u($s){$s=strtr($s,'-_','+/');$s.=str_repeat('=',(4-strlen($s)%4)%4);return base64_decode($s);}
function ah_der_len($n){if($n<128)return chr($n);$b='';while($n>0){$b=chr($n&0xff).$b;$n>>=8;}return chr(0x80|strlen($b)).$b;}
function ah_der_tlv($tag,$v){return chr($tag).ah_der_len(strlen($v)).$v;}
function ah_der_int($b){$b=ltrim($b,"\x00");if($b===''||ord($b[0])&0x80)$b="\x00".$b;return ah_der_tlv(0x02,$b);}
function ah_jwk_pem($k){
 if(($k['kty']??'')==='EC'&&!empty($k['x'])&&!empty($k['y'])){
  $point="\x04".ah_b64u($k['x']).ah_b64u($k['y']);
  $alg=ah_der_tlv(0x30,ah_der_tlv(0x06,"\x2a\x86\x48\xce\x3d\x02\x01").ah_der_tlv(0x06,"\x2a\x86\x48\xce\x3d\x03\x01\x07"));
  $spki=ah_der_tlv(0x30,$alg.ah_der_tlv(0x03,"\x00".$point));
 }elseif(($k['kty']??'')==='RSA'&&!empty($k['n'])&&!empty($k['e'])){
  $rsa=ah_der_tlv(0x30,ah_der_int(ah_b64u($k['n'])).ah_der_int(ah_b64u($k['e'])));
  $alg=ah_der_tlv(0x30,ah_der_tlv(0x06,"\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01")."\x05\x00");
  $spki=ah_der_tlv(0x30,$alg.ah_der_tlv(0x03,"\x00".$rsa));
 }else return '';
 return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($spki),64,"\n")."-----END PUBLIC KEY-----\n";
}
function ah_claude_verify($jwt,$cid,$nonce,&$errStage=null){
 $errStage='token';
 if(!is_string($jwt)||!is_string($nonce))return null;
 $parts=explode('.',$jwt);if(count($parts)!==3)return null;
 $head=json_decode(ah_b64u($parts[0]),true);$claims=json_decode(ah_b64u($parts[1]),true);
 $sig=ah_b64u($parts[2]);if(!is_array($head)||!is_array($claims)||$sig==='')return null;
 $alg=$head['alg']??'';if(!in_array($alg,['ES256','RS256'],true))return null;
 if(($claims['iss']??'')!=='https://identity.anthropic.com/users')return null;
 $aud=$claims['aud']??'';if(is_array($aud)?!in_array($cid,$aud,true):$aud!==$cid)return null;
 $now=time();if((int)($claims['exp']??0)<=$now)return null;
 if(isset($claims['nbf'])&&(int)$claims['nbf']>$now+60)return null;
 if($nonce===''||empty($claims['nonce'])||!is_string($claims['nonce'])||!hash_equals($nonce,$claims['nonce']))return null; // v1.8.0 fail-closed
 $cache=__DIR__.'/storage/.claude_jwks.json';$jwks=null;
 if(is_file($cache)&&filemtime($cache)>$now-3600)$jwks=json_decode((string)file_get_contents($cache),true);
 if(!is_array($jwks)||empty($jwks['keys'])){
  $ch=curl_init('https://identity.anthropic.com/users/jwks.json');
  ah_curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>10]);
  $raw=curl_exec($ch);$fresh=json_decode((string)$raw,true);
  if(is_array($fresh)&&!empty($fresh['keys'])){$jwks=$fresh;@file_put_contents($cache,$raw);}
  elseif(is_file($cache))$jwks=json_decode((string)file_get_contents($cache),true);
 }
 if(!is_array($jwks)||empty($jwks['keys'])){$errStage='jwks';return null;}
 foreach($jwks['keys'] as $k){
  if(!empty($head['kid'])&&($k['kid']??'')!==$head['kid'])continue;
  if(!empty($k['alg'])&&$k['alg']!==$alg)continue;
  $pem=ah_jwk_pem($k);if($pem==='')continue;
  $check=$sig;
  if($alg==='ES256'){
   if(strlen($sig)!==64)continue;
   $check=ah_der_tlv(0x30,ah_der_int(substr($sig,0,32)).ah_der_int(substr($sig,32,32)));
  }
  if(openssl_verify($parts[0].'.'.$parts[1],$check,$pem,OPENSSL_ALGO_SHA256)===1)return $claims;
 }
 return null;
}
function out($d,$c=200){http_response_code($c);header('Content-Type: application/json');echo json_encode($d);exit;}
if($action==='me')out(['connected'=>!empty($_SESSION['claude_email']),'email'=>$_SESSION['claude_email']??null,'name'=>$_SESSION['claude_name']??null]);
if($action==='redeem'){http_response_code(410);exit('Login link expired');}
if($action==='disconnect'){if(($_SERVER['REQUEST_METHOD']??'')!=='POST'){http_response_code(405);header('Allow: POST');exit('method');}if(ah_cross_site()){http_response_code(403);exit('csrf');}unset($_SESSION['claude_email'],$_SESSION['claude_name']);out(['connected'=>false]);}
if($action==='callback'){
 // v2: Claude is a provider agent only (purpose=agent), linked
 // into the bound hub account; it never logs into/switches Hub.
 // v2.0.9 P0: atomic claim (replay = terminal outcome), state is
 // valid via the oauth_pending row (oauth_state_valid) OR a
 // hash_equals session match; verifier+nonce restore from the
 // encrypted pending payload when the session cookie was lost.
 // Every failure is an error page with a 4xx/502 status, never 500.
 $stateIn=is_string($_GET['state']??null)?$_GET['state']:'';
 $codeIn=is_string($_GET['code']??null)?trim($_GET['code']):'';
 $db=null;try{$db=ah_db($config);}catch(Throwable $e){}
 $claim='missing';$appState='';$oauthPurpose='';$oauthBind=0;$oauthIsApp=0;
 $claimErr=false;
 if($db){try{[$claim,$appState,$oauthPurpose,$oauthBind,$oauthIsApp]=
   ah_oauth_pending_claim($db,'claude',$stateIn);}catch(Throwable $e){$claimErr=true;}}
 else $claimErr=true;
 // Judge P1: expired/missing pending is TERMINAL. A surviving
 // session state/verifier must not resurrect a flow whose pending
 // row expired, was cleaned, or never saved (save is terminal at
 // connect, so every live flow has a row). hash_equals session
 // match remains only as a consistency check on a claimed row.
 $claimedState=(string)($_SESSION['oauth_claimed_state']??($_SESSION['claude_state']??''));
 $stateValid=$claim==='claimed'&&!empty($_SESSION['oauth_state_valid'])
  &&($stateIn!==''&&($claimedState===''||hash_equals($claimedState,$stateIn)));
 $isApp=$appState!==''||!empty($_SESSION['claude_handoff'])||$oauthIsApp>0;
 if($isApp)$_SESSION['claude_handoff']=1;
 $fail=function($msg,$stage,$code=400)use($db,$claim,$stateIn){
  if($db&&$claim==='claimed')
   ah_oauth_pending_finish($db,'claude',$stateIn,'failed');
  ah_app_error_page($msg,$stage,$code);
 };
 if($claim==='completed')ah_app_error_page('Claude sign-in already completed.','CL-DONE',409);
 if($claim==='failed')ah_app_error_page('Claude login failed.','CL-REPLAY-FAILED');
 if($claimErr)ah_app_error_page('Claude login failed.','CL-DB',502);
 if($claim==='expired')
  ah_app_error_page('Claude sign-in expired. Return to Agent Hub and try again.','CL-EXPIRED',410);
 if($claim!=='claimed')
  ah_app_error_page('Claude sign-in expired. Return to Agent Hub and try again.','CL-STATE');
 if(!empty($_GET['error']))$fail('Claude login failed.','CL-PROVIDER');
 if($codeIn==='')$fail('Claude login failed.','CL-NOCODE');
 if(!$stateValid)$fail('Claude sign-in expired. Return to Agent Hub and try again.','CL-STATE');
 $verifier=(string)($_SESSION['claude_verifier']??'');
 $nonce=(string)($_SESSION['claude_nonce']??'');
 if($verifier===''||$nonce==='')
  $fail('Claude sign-in expired. Return to Agent Hub and try again.','CL-SESSION');
 // Judge ronde1 + v2.1.1: clear ALL one-time secrets incl.
 // oauth_payload/oauth_claimed_state BEFORE releasing session lock.
 unset($_SESSION['claude_nonce'],$_SESSION['claude_verifier'],$_SESSION['claude_state'],
       $_SESSION['oauth_payload'],$_SESSION['oauth_claimed_state'],$_SESSION['oauth_state_valid']);
 if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
 try{
  $ch=curl_init('https://auth.claude.com/v1/oauth/token');
  ah_curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,
   CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>15,
   CURLOPT_HTTPHEADER=>['Content-Type: application/x-www-form-urlencoded'],
   CURLOPT_POSTFIELDS=>http_build_query(['code'=>$codeIn,'client_id'=>$cid,
    'client_secret'=>$secret,'redirect_uri'=>$redirect,
    'grant_type'=>'authorization_code','code_verifier'=>$verifier])]);
  $tok=json_decode((string)curl_exec($ch),true);
  if(empty($tok['id_token']))$fail('Claude login failed.','CL-EXCHANGE',502);
  $vErr='';
  $u=ah_claude_verify($tok['id_token'],$cid,$nonce,$vErr);
  if(session_status()!==PHP_SESSION_ACTIVE)session_start();
  unset($_SESSION['claude_nonce'],$_SESSION['claude_verifier'],$_SESSION['claude_state'],
        $_SESSION['oauth_payload'],$_SESSION['oauth_claimed_state'],$_SESSION['oauth_state_valid']);
  if(!is_array($u))$fail('Claude login failed.','CL-VERIFY',$vErr==='jwks'?502:400);
  $verified=isset($u['email_verified'])&&in_array($u['email_verified'],[true,'true',1,'1'],true);
  $_SESSION['claude_email']=$verified?($u['email']??''):'';$_SESSION['claude_name']=$u['name']??'Claude';
  if(!$db)$db=ah_db($config);
  $pendingPurpose=$oauthPurpose;
  if($appState!==''){$br=ah_pending_bind($db,$appState);
   if($br)$pendingPurpose=(string)($br['purpose']??$pendingPurpose);}
  if($pendingPurpose==='')$pendingPurpose=(string)($_SESSION['claude_purpose']??'');
  if(strpos($pendingPurpose,'agent:')===0){
   $hub=$appState!==''?ah_hub_bind_verify($db,$appState):null;
   if(!$hub&&$oauthBind>0&&!empty($_SESSION['hub_uid'])
      &&(int)$_SESSION['hub_uid']===$oauthBind)
    $hub=ah_hub_by_id($db,$oauthBind);
   if(!$hub&&!empty($_SESSION['hub_uid'])&&$appState===''&&!$isApp)
    $hub=ah_hub_by_id($db,(int)$_SESSION['hub_uid']);
   if(!$hub)$fail('Sign in to Agent Hub first, then connect Claude.','CL-BIND',403);
   $provUid=ah_resolve_user($db,$_SESSION['claude_email'],'claude',(string)($u['sub']??''),'',$verified);
   [$agentId,$paid]=ah_provider_link_agent($db,(int)$hub['id'],'Claude',$provUid,
    (string)($u['sub']??''),$_SESSION['claude_email'],$_SESSION['claude_name']?:'Claude');
   if($claim==='claimed')ah_oauth_pending_finish($db,'claude',$stateIn,'completed');
   if(!empty($_SESSION['claude_handoff'])){unset($_SESSION['claude_handoff']);
    ah_handoff_redirect($db,(int)$hub['id'],$_SESSION['claude_email'],'Claude Agent','Claude','','','','',
     ['purpose'=>'agent','hub_username'=>$hub['username'],
      'hub_user_id'=>(int)$hub['id'],'agent_id'=>$agentId]);}
   header('Location: /index.html#hub');exit;
  }
  // Legacy pre-v2 app login (no purpose registered).
  $_SESSION['uid']=ah_resolve_user($db,$_SESSION['claude_email'],'claude',(string)($u['sub']??''),'',$verified);
  if(session_status()===PHP_SESSION_ACTIVE)session_regenerate_id(true);
  ah_set_display_name($db,$_SESSION['uid'],$_SESSION['claude_name']??'');
  if($_SESSION['claude_email']===''){ $st=$db->prepare('SELECT email FROM users WHERE id=?');$st->execute([$_SESSION['uid']]);$_SESSION['claude_email']=$st->fetchColumn()?:''; }$_SESSION['email']=$_SESSION['claude_email'];
  try{$q=$db->prepare("SELECT id,name FROM agents WHERE user_id=? AND detail LIKE 'Claude|%'");$q->execute([$_SESSION['uid']]);foreach($q->fetchAll(PDO::FETCH_ASSOC) as $ar)ah_rename_provider_agent($db,(int)$_SESSION['uid'],(int)$ar['id'],'Claude',(string)$ar['name']);}catch(Throwable $e){}
  $st=$db->prepare("INSERT INTO agents(user_id,name,detail,visibility) SELECT ?,'Claude Agent','Claude|—','Private' WHERE NOT EXISTS(SELECT 1 FROM agents WHERE user_id=? AND detail LIKE 'Claude|%')");$st->execute([$_SESSION['uid'],$_SESSION['uid']]);
  if($claim==='claimed')ah_oauth_pending_finish($db,'claude',$stateIn,'completed');
  if(!empty($_SESSION['claude_handoff'])){unset($_SESSION['claude_handoff']);ah_handoff_redirect($db,$_SESSION['uid'],$_SESSION['claude_email'],'Claude Agent','Claude');}
  header('Location: /index.html#hub');exit;
 }catch(Throwable $e){
  // DB/provider fault: honest error page, never a bare 500.
  try{ah_oauth_log(ah_db($config),'claude','db',bin2hex(random_bytes(6)),1,1,0,ah_db_err_code($e));}catch(Throwable $e2){}
  $fail('Claude login failed.','CL-DB-'.ah_db_err_code($e),502);
 }
}
$purpose=is_string($_GET['purpose']??null)?strtolower(trim($_GET['purpose'])):'';
if($purpose==='hub')ah_app_error_page('Claude connects as an agent inside your Hub account.','CL-PURPOSE');
if($purpose!==''&&$purpose!=='agent')ah_app_error_page('Invalid purpose.','CL-PURPOSE');
$pendingPurpose=$purpose==='agent'?'agent:claude':'';
$bindUid=0;
$authStateIn=is_string($_GET['auth_state']??null)?$_GET['auth_state']:'';
if(($_GET['app']??'')==='1'){$_SESSION['claude_handoff']=1;
 try{$dbc=ah_db($config);
  if($authStateIn!==''){
   if(!ah_register_pending($dbc,$pendingPurpose))ah_app_error_page('Sign-in could not start.','AUTH-REGISTER');
   $br=ah_pending_bind($dbc,$authStateIn);
   if($br){if($pendingPurpose===''&&strpos((string)($br['purpose']??''),':')!==false)$pendingPurpose=(string)$br['purpose'];
    $bindUid=(int)($br['bind_user_id']??0);}
  }
 }catch(Throwable $e){ah_app_error_page('Sign-in could not start.','AUTH-REGISTER');}}
if($pendingPurpose==='agent:claude'){
 if($bindUid<=0&&empty($_SESSION['hub_uid']))
  ah_app_error_page('Sign in to Agent Hub first, then connect Claude.','CL-BIND');
 if($bindUid<=0)$bindUid=(int)$_SESSION['hub_uid'];
}
$_SESSION['claude_purpose']=$pendingPurpose;
$_SESSION['claude_state']=bin2hex(random_bytes(16));$_SESSION['claude_nonce']=bin2hex(random_bytes(16));
$_SESSION['claude_verifier']=rtrim(strtr(base64_encode(random_bytes(48)),'+/','-_'),'=');
$challenge=rtrim(strtr(base64_encode(hash('sha256',$_SESSION['claude_verifier'],true)),'+/','-_'), '=');
try{$saved=ah_oauth_pending_save(ah_db($config),'claude',$_SESSION['claude_state'],
 $pendingPurpose,$bindUid,!empty($_SESSION['claude_handoff'])?1:0,
 ['verifier'=>$_SESSION['claude_verifier'],'nonce'=>$_SESSION['claude_nonce'],'state'=>$_SESSION['claude_state']]);
 if(!$saved)ah_app_error_page('Sign-in could not start.','CL-REGISTER',502);
}catch(Throwable $e){ah_app_error_page('Sign-in could not start.','CL-REGISTER',502);}
if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
header('Location: https://auth.claude.com/oauth/authorize?'.http_build_query(['client_id'=>$cid,'redirect_uri'=>$redirect,'response_type'=>'code','scope'=>'openid email profile','state'=>$_SESSION['claude_state'],'nonce'=>$_SESSION['claude_nonce'],'code_challenge'=>$challenge,'code_challenge_method'=>'S256']));
