<?php
header('Content-Type: application/json');
session_name('agenthub');session_set_cookie_params(['path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Lax']);session_start();
$cfg=require __DIR__.'/config.php';require __DIR__.'/session_lib.php';
try{$db=ah_db($cfg);}
catch(Exception $e){http_response_code(500);echo json_encode(['error'=>'database']);exit;}
$in=json_decode(file_get_contents('php://input'),true)?:[];
$action=$_GET['action']??'';
// v1.7.4 CSRF: cookie-fallback mutations reject cross-site (Bearer exempt).
if(ah_bearer()===''&&in_array($_SERVER['REQUEST_METHOD']??'GET',['POST','DELETE','PUT'],true)&&ah_cross_site()){http_response_code(403);echo json_encode(['error'=>'csrf']);exit;}
function out($d,$c=200){http_response_code($c);echo json_encode($d);exit;}
function uidOrNull(){global $db;$b=ah_bearer();if($b!==''){$st=$db->prepare('SELECT user_id FROM native_sessions WHERE token_hash=? AND expires>? AND auth_flow=\'code_pkce\'');$st->execute([hash('sha256',$b),time()]);$r=$st->fetch(PDO::FETCH_ASSOC);return $r?(int)$r['user_id']:null;}return empty($_SESSION['uid'])?null:(int)$_SESSION['uid'];}
function uid(){global $db;$b=ah_bearer();if($b!==''){$st=$db->prepare('SELECT user_id FROM native_sessions WHERE token_hash=? AND expires>? AND auth_flow=\'code_pkce\'');$st->execute([hash('sha256',$b),time()]);$r=$st->fetch(PDO::FETCH_ASSOC);if($r)return (int)$r['user_id'];out(['error'=>'login'],401);}if(empty($_SESSION['uid']))out(['error'=>'login'],401);return (int)$_SESSION['uid'];}
function ah_space_members_table($db){$db->exec('CREATE TABLE IF NOT EXISTS space_members(space_id INT NOT NULL,user_id INT NOT NULL,joined_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY(space_id,user_id),INDEX(user_id))');}
// v1.6.5: POST spaces/projects normalizes the detail visibility field
// to the visibility column so the two can never diverge on new writes.
// Existing rows keep their owner-chosen visibility untouched.
function ah_set_detail_vis($detail,$vis){$p=explode('|',(string)$detail);while(count($p)<2)$p[]='';$p[1]=$vis;return implode('|',$p);}
function ah_space_access($db,$sid,$u){
 // Owner always. Member only while the space stays Public: turning a
 // space Private revokes member access immediately, chat included.
 $st=$db->prepare('SELECT id,user_id,name,detail,visibility FROM spaces WHERE id=?');$st->execute([$sid]);
 $sp=$st->fetch(PDO::FETCH_ASSOC);if(!$sp)return null;
 if((int)$sp['user_id']===$u){$sp['mine']=1;return $sp;}
 if($sp['visibility']!=='Public')return null;
 ah_space_members_table($db);
 $st=$db->prepare('SELECT 1 FROM space_members WHERE space_id=? AND user_id=?');$st->execute([$sid,$u]);
 if(!$st->fetchColumn())return null;
 $sp['mine']=0;return $sp;
}
if($action==='github_bind'){
 // v1.7.3: bind GitHub Connect/Switch to the CURRENT agent session.
 // Callback stores the GitHub token under this uid only; it must
 // never resolve/merge a client identity from the GitHub email.
 $u=uid();$b=ah_bearer();
 $state=trim($in['auth_state']??'');$ch=trim($in['code_challenge']??'');
 if(strlen($state)<32||strlen($ch)<32||strlen($ch)>128)out(['error'=>'state'],422);
 $h=hash('sha256',$state);
 $st=$db->prepare('SELECT bind_user_id,expires FROM auth_pending WHERE state_hash=?');$st->execute([$h]);$ex=$st->fetch(PDO::FETCH_ASSOC);
 if($ex&&(int)$ex['expires']>time()&&(int)$ex['bind_user_id']!==$u)out(['error'=>'state in use'],409);
 $db->prepare('DELETE FROM auth_pending WHERE state_hash=?')->execute([$h]);
 $db->prepare('INSERT INTO auth_pending(state_hash,code_challenge,expires,consumed,bind_user_id,bind_token_hash,purpose) VALUES(?,?,?,0,?,?,?)')
    ->execute([$h,$ch,time()+600,$u,hash('sha256',$b),'github']);
 out(['ok'=>true]);
}
if($action==='exchange'){
 if(!ah_rate_ok($db,'exchange',30))out(['error'=>'too many requests'],429);
 // v1.6.7 P0-1: legacy token exchange is gone (410). Code is
 // one-time, TTL 60s, bound to PKCE S256 challenge from connect.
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
 $nt=bin2hex(random_bytes(32));
 // v1.7.2: GitHub Connected only for the native session created
 // by an explicit GitHub Connect. Agent login session = 0, so a
 // stored server token can never auto-revive after logout.
 $st=$db->prepare('SELECT email,plan,display_name FROM users WHERE id=?');$st->execute([(int)$h['user_id']]);$u=$st->fetch(PDO::FETCH_ASSOC)?:[];
 $isGh=($h['provider']??'')==='GitHub';
 // GitHub session display_name = client name/email, never gh login.
 $sessName=$isGh?(($u['display_name']??'')!==''?$u['display_name']:($u['email']??$h['email'])):($h['name']??'');
 $db->prepare('INSERT INTO native_sessions(token_hash,user_id,provider,display_name,created,expires,auth_flow,github_explicit) VALUES(?,?,?,?,?,?,?,?)')
    ->execute([hash('sha256',$nt),(int)$h['user_id'],$h['provider']??'',$sessName,time(),time()+30*86400,'code_pkce',$isGh?1:0]);
 out(['ok'=>true,'user_id'=>(int)$h['user_id'],'token'=>$nt,'email'=>$u['email']??$h['email'],'plan'=>$u['plan']??'FREE','provider'=>$h['provider']??'','name'=>$h['name']??'','github_login'=>$h['github_login']??($isGh?($h['name']??'') :''),'client_name'=>$sessName,'subscription'=>$h['subscription']??'','usage'=>$h['usage_text']??'','model'=>$h['model']??'']);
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
 $f=__DIR__.'/'.$detail;
 $base=realpath(__DIR__.'/storage');
 return ($base&&strpos(realpath(dirname($f))?:'',$base)===0&&is_file($f))?1:0;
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
 // v1.7.2 explicit-session gate (see exchange). Web cookie flow:
 // connected only if this browser session did GitHub OAuth.
 $b=ah_bearer();
 if($b!==''){
  try{$st=$db->prepare('SELECT github_explicit FROM native_sessions WHERE token_hash=? AND expires>?');
   $st->execute([hash('sha256',$b),time()]);
   if((int)$st->fetchColumn()!==1)return ['connected'=>false,'login'=>''];
  }catch(Exception $e){return ['connected'=>false,'login'=>''];}
 }elseif(empty($_SESSION['github_user']))return ['connected'=>false,'login'=>''];
 try{$st=$db->prepare("SELECT gh_login FROM github_tokens WHERE user_id=? AND status='active'");$st->execute([(int)$u]);$l=$st->fetchColumn();return ['connected'=>$l?true:false,'login'=>$l?:''];}catch(Exception $e){return ['connected'=>false,'login'=>''];}
}
if($action==='sync'){
 $u=uid();if(!ah_rate_ok_user($db,'sync',180,$u))out(['error'=>'too many requests'],429);$r=[];$r['cleaned']=ah_cleanup_bug_copies($db);ah_dedupe_agents($db,$u);
 $st=$db->prepare('SELECT email,plan FROM users WHERE id=?');$st->execute([$u]);$r['me']=$st->fetch(PDO::FETCH_ASSOC)?:[];$r['me']['user_id']=$u;$r['me']['github']=ah_github_status($db,$u);
 $b=ah_bearer();if($b!==''){$st=$db->prepare('SELECT provider,display_name FROM native_sessions WHERE token_hash=?');$st->execute([hash('sha256',$b)]);$ns=$st->fetch(PDO::FETCH_ASSOC);if($ns){$r['me']['provider']=$ns['provider'];$r['me']['name']=$ns['display_name'];}}
 foreach(['agents','projects','media'] as $t){$st=$db->prepare("SELECT id,name,detail,visibility FROM $t WHERE user_id=? ORDER BY id ASC");$st->execute([$u]);$r[$t]=$st->fetchAll(PDO::FETCH_ASSOC);}
 // v1.6.4: spaces = own + Public spaces joined as member (shared
 // chat, not a copy). Joined rows carry mine=0 + owner prefix.
 ah_space_members_table($db);
 $st=$db->prepare("SELECT spaces.id,spaces.name,spaces.detail,spaces.visibility,(spaces.user_id=?) mine,users.email owner FROM spaces JOIN users ON users.id=spaces.user_id LEFT JOIN space_members ON space_members.space_id=spaces.id AND space_members.user_id=? WHERE spaces.user_id=? OR (spaces.visibility='Public' AND space_members.user_id IS NOT NULL) ORDER BY spaces.id ASC");
 $st->execute([$u,$u,$u]);$r['spaces']=$st->fetchAll(PDO::FETCH_ASSOC);
 // v1.7.2: identity merge moves media user_id, file stays in the
 // old storage/<uid>/ folder; owner-folder mismatch must not hide it.
 foreach($r['media'] as &$m)$m['file_ok']=mediaFileOk($m['detail']);unset($m);
 out($r);
}
if($action==='provider_login'){
 // TODO: verify provider OAuth/session here. Never trust email from browser alone.
 out(['error'=>'provider verification not connected yet'],501);
}
if($action==='logout'){if(ah_cross_site())out(['error'=>'csrf'],403);$b=ah_bearer();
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
 session_destroy();out(['ok'=>true]);}
if($action==='me'){
 $meUid=uid();$st=$db->prepare('SELECT email,plan FROM users WHERE id=?');$st->execute([$meUid]);$me=$st->fetch(PDO::FETCH_ASSOC)?:[];$me['user_id']=$meUid;$me['github']=ah_github_status($db,$meUid);
 $b=ah_bearer();if($b!==''){$st=$db->prepare('SELECT provider,display_name FROM native_sessions WHERE token_hash=?');$st->execute([hash('sha256',$b)]);$ns=$st->fetch(PDO::FETCH_ASSOC);if($ns){$me['provider']=$ns['provider'];$me['name']=$ns['display_name'];}}
 out($me);
}
$tables=['agents','spaces','projects','media'];
if(in_array($action,$tables,true)){
 if($_SERVER['REQUEST_METHOD']==='GET'){
  $u=uid();ah_cleanup_bug_copies($db);if($action==='agents')ah_dedupe_agents($db,$u);
  $st=$db->prepare("SELECT * FROM $action WHERE user_id=? ORDER BY id DESC");$st->execute([$u]);
  out($st->fetchAll(PDO::FETCH_ASSOC));
 }
 if($_SERVER['REQUEST_METHOD']==='POST'){
  $name=trim($in['name']??'');if($name==='')out(['error'=>'name'],422);
  $vis=($in['visibility']??'Private')==='Public'?'Public':'Private';
  $detail=trim($in['detail']??'');
  // v1.6.5: column and detail visibility can never diverge.
  if($action==='spaces'||$action==='projects')$detail=ah_set_detail_vis($detail,$vis);
  if($action==='media'){
   $rel=mediaStoragePath($detail);
   if($rel!==''&&mediaOwnerUid($detail)!==uid())
    out(['error'=>'media file is not yours'],403);
   if($rel===''&&preg_match('#storage/#',$detail))
    out(['error'=>'invalid media detail'],422);
  }
  // v1.6.1: upsert own non-copy project/space rows so saved
  // agents/roles/workflow in detail reach Discover; drop older dupes.
  if(($action==='projects'||$action==='spaces')&&strpos($detail,'From Discover')===false){
   $rid=(int)($in['id']??0);
   if($rid>0){
    // v1.6.7: id-based write, owner-checked; name is display only.
    $st=$db->prepare("UPDATE $action SET name=?,detail=?,visibility=? WHERE id=? AND user_id=?");
    $st->execute([$name,$detail,$vis,$rid,uid()]);
    if($st->rowCount()===0){
     $q=$db->prepare("SELECT id FROM $action WHERE id=? AND user_id=?");$q->execute([$rid,uid()]);
     if(!$q->fetchColumn())out(['error'=>'not found'],404);
    }
    out(['ok'=>true,'id'=>$rid,'updated'=>1]);
   }
   $st=$db->prepare("SELECT id,detail FROM $action WHERE user_id=? AND name=? ORDER BY id DESC");
   $st->execute([uid(),$name]);$rows=$st->fetchAll(PDO::FETCH_ASSOC);
   $own=[];
   foreach($rows as $row){if(strpos($row['detail']??'','From Discover')!==false)continue;$own[]=$row;}
   if(count($own)>1)out(['error'=>'ambiguous name, send id'],409);
   if(count($own)===1){$keep=(int)$own[0]['id'];$db->prepare("UPDATE $action SET detail=?,visibility=? WHERE id=? AND user_id=?")->execute([$detail,$vis,$keep,uid()]);out(['ok'=>true,'id'=>$keep,'updated'=>1]);}
  }
  if($action==='agents'){
   // v1.6.8: upsert by provider+name, never accumulate duplicates.
   $cat=strtolower(trim(explode('|',$detail)[0]));
   $q=$db->prepare('SELECT id,detail FROM agents WHERE user_id=? AND LOWER(name)=LOWER(?) ORDER BY id ASC');
   $q->execute([uid(),$name]);
   foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
    if(strtolower(trim(explode('|',(string)$row['detail'])[0]))===$cat){
     $db->prepare('UPDATE agents SET detail=?,visibility=? WHERE id=? AND user_id=?')
        ->execute([$detail,$vis,(int)$row['id'],uid()]);
     ah_dedupe_agents($db,uid());
     out(['ok'=>true,'id'=>(int)$row['id'],'updated'=>1]);
    }
   }
  }
  $st=$db->prepare("INSERT INTO $action(user_id,name,detail,visibility) VALUES(?,?,?,?)");
  $st->execute([uid(),$name,$detail,$vis]);out(['ok'=>true,'id'=>$db->lastInsertId()]);
 }
 if($_SERVER['REQUEST_METHOD']==='DELETE'){
  // Owner-only delete (incl. Public, so it leaves Discover). A saved
  // Discover copy is a separate Private row: deleting it cannot touch
  // the Public original, own or another client's.
  $id=(int)($_GET['id']??0);$u=uid();
  $st=$db->prepare("SELECT detail FROM $action WHERE id=? AND user_id=?");$st->execute([$id,$u]);
  $row=$st->fetch(PDO::FETCH_ASSOC);
  $st=$db->prepare("DELETE FROM $action WHERE id=? AND user_id=?");$st->execute([$id,$u]);
  if($row&&$action==='media')unlinkMediaFile($row['detail']??'',$u);
  if($row&&$action==='spaces'&&$st->rowCount()>0){ah_space_members_table($db);$db->prepare('DELETE FROM space_members WHERE space_id=?')->execute([$id]);try{$db->prepare('DELETE FROM messages WHERE space_id=?')->execute([$id]);}catch(Exception $e){}}
  out(['ok'=>true,'deleted'=>$st->rowCount()]);
 }
}
if($action==='delete_records'){
 // v1.5.5: tombstone delete by name for the linked identity (all
 // providers with the same verified email share one user row). Deletes
 // only own records; a Discover copy (Private + From Discover) deletes
 // only itself. exists_public>0 means a Public record with that name is
 // still owned by an unlinked identity: client keeps the tombstone and
 // retries after linking (e.g. GitHub reconnect merges the legacy row).
 $u=uid();if(!ah_rate_ok_user($db,'delete_records',60,$u))out(['error'=>'too many requests'],429);ah_cleanup_bug_copies($db);$results=[];
 foreach(($in['items']??[]) as $it){
  $t=$it['table']??'';$name=trim($it['name']??'');$rid=(int)($it['id']??0);
  if(!in_array($t,['agents','spaces','projects','media'],true)||$name==='')continue;
  $vis=$it['visibility']??null;$copy=$it['copy']??null;
  if($rid>0){$st=$db->prepare("SELECT id,name,detail,visibility FROM $t WHERE user_id=? AND id=? AND name=?");$st->execute([$u,$rid,$name]);}
  else{$st=$db->prepare("SELECT id,detail,visibility FROM $t WHERE user_id=? AND name=?");$st->execute([$u,$name]);}
  $deleted=0;$rows=$st->fetchAll(PDO::FETCH_ASSOC);
  $match=[];
  foreach($rows as $row){
   if($vis!==null&&$vis!==''&&$row['visibility']!==$vis)continue;
   $isCopy=strpos($row['detail']??'','From Discover')!==false;
   if($copy!==null&&(bool)$copy!==$isCopy)continue;
   $match[]=$row;
  }
  if(count($match)>1){$results[]=['table'=>$t,'name'=>$name,'id'=>$rid,'deleted'=>0,'exists_public'=>0,'ambiguous'=>1];continue;}
  foreach($rows as $row){
   if($vis!==null&&$vis!==''&&$row['visibility']!==$vis)continue;
   $isCopy=strpos($row['detail']??'','From Discover')!==false;
   if($copy!==null&&(bool)$copy!==$isCopy)continue;
   $d=$db->prepare("DELETE FROM $t WHERE id=? AND user_id=?");$d->execute([$row['id'],$u]);
   $deleted+=$d->rowCount();
   if($t==='media')unlinkMediaFile($row['detail']??'',$u);
  }
  $existsPublic=0;
  if($rid<=0&&$copy!==true&&($t==='projects'||$t==='media')){
   $st=$db->prepare("SELECT COUNT(*) FROM $t WHERE name=? AND visibility='Public' AND user_id<>?");
   $st->execute([$name,$u]);$existsPublic=(int)$st->fetchColumn();
  }
  $results[]=['table'=>$t,'name'=>$name,'id'=>$rid,'deleted'=>$deleted,'exists_public'=>$existsPublic];
 }
 out(['ok'=>true,'results'=>$results]);
}
if($action==='messages'){
 $db->exec('CREATE TABLE IF NOT EXISTS messages(id INT AUTO_INCREMENT PRIMARY KEY,space_id INT NOT NULL,user_id INT NOT NULL,body TEXT NOT NULL,created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,INDEX(space_id))');
 try{$db->exec("ALTER TABLE messages ADD COLUMN client_msg_id VARCHAR(64) DEFAULT ''");}catch(Exception $e){}
 try{$db->exec("ALTER TABLE messages ADD UNIQUE INDEX uniq_client_msg(user_id,space_id,client_msg_id)");}catch(Exception $e){}
 $sid=(int)($_GET['space_id']??($in['space_id']??0));$u=uid();
 // v1.7.8 per-account: chat poll is 12/min/space, send is human pace.
 if(!ah_rate_ok_user($db,$_SERVER['REQUEST_METHOD']==='POST'?'msg_send':'msg_poll',$_SERVER['REQUEST_METHOD']==='POST'?60:240,$u))out(['error'=>'too many requests'],429);
 if(!ah_space_access($db,$sid,$u))out(['error'=>'space'],404);
 if($_SERVER['REQUEST_METHOD']==='GET'){
  // v1.7.3 (Joe): chat id = client email, never GitHub username/name.
  $st=$db->prepare("SELECT messages.id,messages.space_id,messages.user_id,messages.body,messages.created_at,(messages.user_id=?) mine,users.email sender FROM messages JOIN users ON users.id=messages.user_id WHERE space_id=? ORDER BY messages.id ASC LIMIT 500");
  $st->execute([$u,$sid]);$rows=$st->fetchAll(PDO::FETCH_ASSOC);
  foreach($rows as &$r){
   // Legacy rows stored "Sender||body"; sender field is authoritative
   // now, strip only a prefix matching the stamped sender/name.
   $sep=strpos($r['body'],'||');
   if($sep!==false&&$sep<80){
    $pre=substr($r['body'],0,$sep);
    if($pre!==''&&preg_match('/^[A-Za-z0-9 .@_-]+$/',$pre))
     $r['body']=substr($r['body'],$sep+2);
   }
  }unset($r);
  out($rows);
 }
 if($_SERVER['REQUEST_METHOD']==='POST'){
  // v1.6.7 P0-3: content only; any sender/from in the body is ignored.
  // Sender is stamped from the authenticated session; membership was
  // already enforced by ah_space_access above.
  $body=trim($in['content']??($in['body']??''));
  if($body==='')out(['error'=>'body'],422);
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
  try{
   $st=$db->prepare('INSERT INTO messages(space_id,user_id,body,client_msg_id) VALUES(?,?,?,?)');
   $st->execute([$sid,$u,$body,$cmid]);
  }catch(Exception $e){
   if($cmid!==''){
    $q=$db->prepare('SELECT id FROM messages WHERE user_id=? AND space_id=? AND client_msg_id=?');
    $q->execute([$u,$sid,$cmid]);$ex=$q->fetchColumn();
    if($ex)out(['ok'=>true,'id'=>(int)$ex,'deduped'=>1]);
   }
   throw $e;
  }
  out(['ok'=>true,'id'=>$db->lastInsertId()]);
 }
}
if($action==='join_space'||$action==='leave_space'){
 $u=uid();
 if($action==='join_space'&&!ah_rate_ok_user($db,'join_space',30,$u))out(['error'=>'too many requests'],429);
 ah_space_members_table($db);$id=(int)($in['id']??0);
 $st=$db->prepare('SELECT id,user_id,name,detail,visibility FROM spaces WHERE id=?');$st->execute([$id]);
 $sp=$st->fetch(PDO::FETCH_ASSOC);if(!$sp)out(['error'=>'not found'],404);
 if($action==='leave_space'){
  $db->prepare('DELETE FROM space_members WHERE space_id=? AND user_id=?')->execute([$id,$u]);
  out(['ok'=>true,'left'=>1,'name'=>$sp['name']]);
 }
 if((int)$sp['user_id']===$u)out(['ok'=>true,'joined'=>1,'mine'=>1,'name'=>$sp['name'],'id'=>$id]);
 if($sp['visibility']!=='Public')out(['error'=>'space is private'],403);
 $db->prepare('INSERT IGNORE INTO space_members(space_id,user_id) VALUES(?,?)')->execute([$id,$u]);
 out(['ok'=>true,'joined'=>1,'mine'=>0,'name'=>$sp['name'],'id'=>$id]);
}
if($action==='discover'){
 header('Cache-Control: no-store, no-cache, must-revalidate');
 if(!ah_rate_ok($db,'discover',240))out(['error'=>'too many requests'],429);
 // v1.7.2: no destructive cleanup scan on Discover (slow, timed
 // out empty; sync still runs it). Public rows only, read-only.
 $r=['ok'=>true];$me=uidOrNull()?:0;
 foreach(['projects','media','spaces'] as $t){
  // v1.6.2: never expose the owner's full email, prefix only.
  // LEFT JOIN: merged/deleted owner row must not hide Public rows.
  // LOWER/TRIM: legacy 'public' values still count as Public.
  $st=$db->prepare("SELECT $t.id,$t.name,$t.detail,$t.user_id _uid,COALESCE(SUBSTRING_INDEX(users.email,'@',1),'') owner,COALESCE(users.email LIKE '%.local',0) legacy,($t.user_id=?) mine FROM $t LEFT JOIN users ON users.id=$t.user_id WHERE LOWER(TRIM(COALESCE($t.visibility,'')))='public' ORDER BY $t.id DESC LIMIT 50");
  $st->execute([$me]);
  $rows=$st->fetchAll(PDO::FETCH_ASSOC);
  // File must exist; folder uid may differ after identity merge.
  if($t==='media')$rows=array_values(array_filter($rows,function($m){
   return mediaFileOk($m['detail'])===1;
  }));
  foreach($rows as &$row)unset($row['_uid']);unset($row);
  if($t==='spaces'){
   ah_space_members_table($db);
   foreach($rows as &$row){
    $row['joined']=0;
    if($me>0){$q=$db->prepare('SELECT 1 FROM space_members WHERE space_id=? AND user_id=?');$q->execute([(int)$row['id'],$me]);$row['joined']=$q->fetchColumn()?1:0;}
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
 if(strtolower(trim((string)$rec['visibility']))!=='public'
    &&uidOrNull()!==(int)$rec['user_id']&&uidOrNull()!==$pathUid)
  out(['error'=>'login'],401);
 $f=__DIR__.'/'.$rel;$base=realpath(__DIR__.'/storage');
 if(!$base||strpos(realpath(dirname($f))?:'',$base)!==0||!is_file($f))out(['error'=>'not found'],404);
 $ext=strtolower(pathinfo($f,PATHINFO_EXTENSION));
 $types=['jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','webp'=>'image/webp','gif'=>'image/gif','heic'=>'image/heic','heif'=>'image/heif','mp4'=>'video/mp4','mov'=>'video/quicktime','webm'=>'video/webm','mkv'=>'video/x-matroska','mp3'=>'audio/mpeg','wav'=>'audio/wav','m4a'=>'audio/mp4','ogg'=>'audio/ogg','pdf'=>'application/pdf','txt'=>'text/plain','zip'=>'application/zip'];
 header('Content-Type: '.($types[$ext]??'application/octet-stream'));
 header('Content-Disposition: inline; filename="'.basename($f).'"');
 header('X-Content-Type-Options: nosniff');
 header('Cache-Control: '.($rec['visibility']==='Public'?'public, max-age=86400':'private, no-store'));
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
 $st=$db->prepare("SELECT $t.*,COALESCE(users.email,'') owner FROM $t LEFT JOIN users ON users.id=$t.user_id WHERE $t.id=? AND LOWER(TRIM(COALESCE($t.visibility,'')))='public'");$st->execute([$id]);$x=$st->fetch(PDO::FETCH_ASSOC);if(!$x)out(['error'=>'not found'],404);
 $detail=trim(($x['detail']??'').'|From Discover by @'.explode('@',$x['owner'])[0]); // v1.6.1 extra field, never corrupt agents tail
 if($t==='media'){
  if(mediaFileOk($x['detail'])!==1||mediaOwnerUid($x['detail'])!==(int)$x['user_id'])out(['error'=>'file not available'],404);
  $rel=mediaStoragePath($x['detail']??'');
  if($rel!==''){$src=__DIR__.'/'.$rel;$dir=__DIR__.'/storage/'.$u;if(!is_dir($dir))mkdir($dir,0755,true);$name=preg_replace('/[^A-Za-z0-9._-]/','_',basename($x['name']));copy($src,$dir.'/'.$name);$detail='storage/'.$u.'/'.$name.'|From Discover by @'.explode('@',$x['owner'])[0];}
 }
 $st=$db->prepare("INSERT INTO $t(user_id,name,detail,visibility) VALUES(?,?,?,'Private')");$st->execute([$u,$x['name'],$detail]);out(['ok'=>true,'id'=>$db->lastInsertId(),'name'=>$x['name'],'detail'=>$detail]);
}

if($action==='upload'){
 if(!ah_rate_ok($db,'upload',120))out(['error'=>'too many requests'],429);
 $u=uid();if(!ah_rate_ok_user($db,'upload',60,$u))out(['error'=>'too many requests'],429);
 // v1.7.8: generic upload errors. Server limits, detected mime,
 // hints and storage paths are recon data; the client only needs
 // success/failure + its own known limits (20MB, quota).
 if(empty($_FILES['file'])){
  // post_max_size exceeded: PHP drops $_POST and $_FILES entirely.
  if((int)($_SERVER['CONTENT_LENGTH']??0)>0)
   out(['error'=>'upload failed'],413);
  out(['error'=>'upload failed'],422);
 }
 $ferr=(int)($_FILES['file']['error']??UPLOAD_ERR_NO_FILE);
 if($ferr!==UPLOAD_ERR_OK){
  if($ferr===UPLOAD_ERR_INI_SIZE||$ferr===UPLOAD_ERR_FORM_SIZE)
   out(['error'=>'upload failed'],413);
  out(['error'=>'upload failed'],422);
 }
 $tmp=$_FILES['file']['tmp_name'];$size=(int)($_FILES['file']['size']??0);
 if(!is_uploaded_file($tmp)||$size<=0)out(['error'=>'upload failed'],422);
 if($size>20*1024*1024)out(['error'=>'max 20MB'],422);
 $hint=$_POST['mime_hint']??($_FILES['file']['type']??'');
 $mime=ah_detect_mime($tmp,$hint,$_FILES['file']['name']??($_POST['name']??''));
 $allowed=['image/jpeg'=>'jpg','image/png'=>'png',
  'image/webp'=>'webp','image/gif'=>'gif','image/heic'=>'heic','image/heif'=>'heif',
  'video/mp4'=>'mp4','video/quicktime'=>'mov','video/webm'=>'webm','video/x-matroska'=>'mkv',
  'audio/mpeg'=>'mp3','audio/wav'=>'wav','audio/mp4'=>'m4a',
  'audio/ogg'=>'ogg','application/pdf'=>'pdf','text/plain'=>'txt','application/zip'=>'zip'];
 if(!isset($allowed[$mime]))
  out(['error'=>'file type not allowed'],422);
 $ext=$allowed[$mime];
 $display=preg_replace('/[\|\r\n]/',' ',trim($_POST['name']??''));
 if($display==='')$display=basename($_FILES['file']['name']??('media.'.$ext));
 $display=basename($display);
 if(strtolower(pathinfo($display,PATHINFO_EXTENSION))!==$ext)
  $display=pathinfo($display,PATHINFO_FILENAME).'.'.$ext;
 // v1.7.7-public quota: 200MB + 500 files per user, zip-bomb cap.
 if($mime==='application/zip'&&class_exists('ZipArchive')){
  $za=new ZipArchive();
  if($za->open($tmp)===true){
   $tot=0;for($i=0;$i<$za->numFiles;$i++){$s=$za->statIndex($i);$tot+=(int)($s['size']??0);}
   $n=$za->numFiles;$za->close();
   if($n>1000||$tot>100*1024*1024)out(['error'=>'upload failed'],422);
  }else out(['error'=>'upload failed'],422);
 }
 $dir=__DIR__.'/storage/'.$u;
 if(is_dir($dir)){
  $used=0;$cnt=0;
  foreach(glob($dir.'/*')?:[] as $f){if(is_file($f)){$used+=filesize($f);$cnt++;}}
  if($cnt>=500||$used+$size>200*1024*1024)out(['error'=>'storage quota exceeded (200MB)'],413);
 }
 if(!is_dir($dir)&&!mkdir($dir,0755,true))out(['error'=>'upload failed'],500);
 if(!is_writable($dir))out(['error'=>'upload failed'],500);
 // Uploaded files are data, never code. NOTE: php_admin_flag in
 // .htaccess 500s under PHP-FPM; FilesMatch deny is safe everywhere.
 $ht=__DIR__.'/storage/.htaccess';
 // v1.6.2: no direct storage access at all; api.php?action=file
 // streams Public files and owner-only Private files.
 $htBody="Require all denied\nOptions -ExecCGI\n";
 if(!is_file($ht)||trim((string)file_get_contents($ht))!==trim($htBody))
  file_put_contents($ht,$htBody);
 $stored=time().'_'.bin2hex(random_bytes(4)).'_'.preg_replace('/[^A-Za-z0-9._-]/','_',$display);
 if(!move_uploaded_file($tmp,$dir.'/'.$stored))out(['error'=>'upload failed'],500);
 $vis=($_POST['visibility']??'Private')==='Public'?'Public':'Private';
 $clean=function($k){return substr(preg_replace('/[\|\r\n]/',' ',trim($_POST[$k]??'')),0,500);};
 $detail='storage/'.$u.'/'.$stored.'|'.$clean('description').'|'.$clean('tags')
        .'|'.$clean('project').'|'.$clean('space');
 // v1.7.8 key-by-ID: same-name media are separate records. The old
 // name+visibility upsert silently replaced the earlier file.
 $st=$db->prepare('INSERT INTO media(user_id,name,detail,visibility) VALUES(?,?,?,?)');
 $st->execute([$u,$display,$detail,$vis]);
 out(['ok'=>true,'id'=>(int)$db->lastInsertId(),'name'=>$display,'detail'=>$detail,'visibility'=>$vis]);
}
if($action==='merge_consent'){
 // v1.7.8: pending cross-account merges (different verified email)
 // list/approve/reject by the target account only. Approve merges
 // source data in (audited); reject leaves source untouched.
 $u=uid();if(!ah_rate_ok_user($db,'merge_consent',30,$u))out(['error'=>'too many requests'],429);
 try{$db->exec("CREATE TABLE IF NOT EXISTS merge_requests(id INT AUTO_INCREMENT PRIMARY KEY,from_user INT NOT NULL,into_user INT NOT NULL,provider VARCHAR(40) DEFAULT '',email_hash VARCHAR(64) DEFAULT '',status VARCHAR(16) DEFAULT 'pending',created INT,decided INT DEFAULT 0,INDEX(into_user,status))");}catch(Exception $e){}
 if($_SERVER['REQUEST_METHOD']==='GET'){
  $st=$db->prepare("SELECT id,provider,created FROM merge_requests WHERE into_user=? AND status='pending' ORDER BY id ASC");
  $st->execute([$u]);out(['ok'=>true,'pending'=>$st->fetchAll(PDO::FETCH_ASSOC)]);
 }
 $id=(int)($in['id']??0);$approve=!empty($in['approve']);
 $st=$db->prepare("SELECT id,from_user FROM merge_requests WHERE id=? AND into_user=? AND status='pending'");
 $st->execute([$id,$u]);$r=$st->fetch(PDO::FETCH_ASSOC);
 if(!$r)out(['error'=>'not found'],404);
 if($approve)ah_merge_user($db,(int)$r['from_user'],$u);
 $db->prepare('UPDATE merge_requests SET status=?,decided=? WHERE id=?')
    ->execute([$approve?'approved':'rejected',time(),$id]);
 ah_audit($db,$approve?'identity_merge_approved':'identity_merge_rejected','req='.$id.' into='.$u);
 out(['ok'=>true,'status'=>$approve?'approved':'rejected']);
}
if($action==='unlink_identity'){
 // v1.7.8: remove one provider link from own account (audited).
 // Never the last identity: that would strand the account.
 $u=uid();if(!ah_rate_ok_user($db,'unlink_identity',10,$u))out(['error'=>'too many requests'],429);
 $prov=substr(preg_replace('/[^a-z]/','',strtolower((string)($in['provider']??''))),0,20);
 if($prov==='')out(['error'=>'provider'],422);
 $st=$db->prepare('SELECT COUNT(*) FROM user_identities WHERE user_id=?');$st->execute([$u]);
 if((int)$st->fetchColumn()<=1)out(['error'=>'last identity'],409);
 $d=$db->prepare('DELETE FROM user_identities WHERE user_id=? AND provider=?');$d->execute([$u,$prov]);
 if($d->rowCount()>0)ah_audit($db,'identity_unlink','user='.$u.' provider='.$prov);
 out(['ok'=>true,'unlinked'=>$d->rowCount()]);
}
if($action==='report'){
 // v1.7.7-public moderation intake: auth + rate-limited, manual review.
 if(!ah_rate_ok($db,'report',20))out(['error'=>'too many requests'],429);
 $u=uid();
 $t=in_array($in['table']??'',['projects','media','spaces'],true)?$in['table']:'';
 $id=(int)($in['id']??0);$reason=substr(trim((string)($in['reason']??'')),0,500);
 if($t===''||$id<=0)out(['error'=>'bad report'],422);
 $db->exec("CREATE TABLE IF NOT EXISTS reports(id INT AUTO_INCREMENT PRIMARY KEY,reporter_id INT,table_name VARCHAR(20),record_id INT,reason VARCHAR(500),status VARCHAR(20) DEFAULT 'open',created INT,INDEX(status))");
 $db->prepare('INSERT INTO reports(reporter_id,table_name,record_id,reason,created) VALUES(?,?,?,?,?)')
    ->execute([$u,$t,$id,$reason,time()]);
 out(['ok'=>true,'reported'=>1]);
}
out(['error'=>'unknown'],404);
