<?php
session_name('agenthub');session_set_cookie_params(['path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Lax']);session_start();
$config=require __DIR__.'/config.php';require __DIR__.'/session_lib.php';$cid='clid_01GX5UyW3bjzki2hiwbFTTkk';$secret=$config['claude_secret']??'';
$redirect='https://agent-hub.biz.id/claude.php?action=callback';$action=$_GET['action']??'connect';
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
function ah_claude_verify($jwt,$cid,$nonce){
 $parts=explode('.',$jwt);if(count($parts)!==3)return null;
 $head=json_decode(ah_b64u($parts[0]),true);$claims=json_decode(ah_b64u($parts[1]),true);
 $sig=ah_b64u($parts[2]);if(!is_array($head)||!is_array($claims)||$sig==='')return null;
 $alg=$head['alg']??'';if(!in_array($alg,['ES256','RS256'],true))return null;
 if(($claims['iss']??'')!=='https://identity.anthropic.com/users')return null;
 $aud=$claims['aud']??'';if(is_array($aud)?!in_array($cid,$aud,true):$aud!==$cid)return null;
 $now=time();if((int)($claims['exp']??0)<=$now)return null;
 if(isset($claims['nbf'])&&(int)$claims['nbf']>$now+60)return null;
 if($nonce!==''&&($claims['nonce']??'')!==$nonce)return null;
 $cache=__DIR__.'/storage/.claude_jwks.json';$jwks=null;
 if(is_file($cache)&&filemtime($cache)>$now-3600)$jwks=json_decode((string)file_get_contents($cache),true);
 if(!is_array($jwks)||empty($jwks['keys'])){
  $ch=curl_init('https://identity.anthropic.com/users/jwks.json');
  curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>10]);
  $raw=curl_exec($ch);$fresh=json_decode((string)$raw,true);
  if(is_array($fresh)&&!empty($fresh['keys'])){$jwks=$fresh;@file_put_contents($cache,$raw);}
  elseif(is_file($cache))$jwks=json_decode((string)file_get_contents($cache),true);
 }
 if(!is_array($jwks)||empty($jwks['keys']))return null;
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
if($action==='disconnect'){if(ah_cross_site()){http_response_code(403);exit('csrf');}unset($_SESSION['claude_email'],$_SESSION['claude_name']);out(['connected'=>false]);}
if($action==='callback'){
 if(empty($_GET['code']))exit('Claude login failed: no code '.htmlspecialchars($_GET['error']??''));
 $appState='';try{$appState=ah_oauth_pending_take(ah_db($config),'claude',$_GET['state']??'');}catch(Exception $e){}
 if($appState!=='')$_SESSION['claude_handoff']=1;
 if(($_GET['state']??'')!==($_SESSION['claude_state']??'')&&$appState==='')exit('Claude login failed: state mismatch');
 $ch=curl_init('https://auth.claude.com/v1/oauth/token');curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>['Content-Type: application/x-www-form-urlencoded'],CURLOPT_POSTFIELDS=>http_build_query(['code'=>$_GET['code'],'client_id'=>$cid,'client_secret'=>$secret,'redirect_uri'=>$redirect,'grant_type'=>'authorization_code','code_verifier'=>$_SESSION['claude_verifier']??''])]);$tok=json_decode(curl_exec($ch),true);
 if(empty($tok['id_token']))exit('Claude login failed: '.htmlspecialchars(($tok['error']??'no_token').' '.($tok['error_description']??'')));
 $u=ah_claude_verify($tok['id_token'],$cid,$_SESSION['claude_nonce']??'');if(!is_array($u))exit('Claude login failed: id_token verify');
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
$_SESSION['claude_state']=bin2hex(random_bytes(16));$_SESSION['claude_nonce']=bin2hex(random_bytes(16));
$_SESSION['claude_verifier']=rtrim(strtr(base64_encode(random_bytes(48)),'+/','-_'),'=');
$challenge=rtrim(strtr(base64_encode(hash('sha256',$_SESSION['claude_verifier'],true)),'+/','-_'), '=');
if(!empty($_SESSION['claude_handoff'])){try{ah_oauth_pending_save(ah_db($config),'claude',$_SESSION['claude_state']);}catch(Exception $e){}}
header('Location: https://auth.claude.com/oauth/authorize?'.http_build_query(['client_id'=>$cid,'redirect_uri'=>$redirect,'response_type'=>'code','scope'=>'openid email profile','state'=>$_SESSION['claude_state'],'nonce'=>$_SESSION['claude_nonce'],'code_challenge'=>$challenge,'code_challenge_method'=>'S256']));
