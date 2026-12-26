<?php
// Agent Hub native session handoff. Tokens are random, stored only as
// SHA-256 hashes, handoffs single-use + 5 min expiry, native sessions
// 30 days and revocable. No password is ever collected or stored here.
function ah_db($cfg){
 $db=new PDO("mysql:host={$cfg['db_host']};dbname={$cfg['db_name']};charset=utf8mb4",$cfg['db_user'],$cfg['db_pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
 // v1.7.2: self-heal ran ~40 SHOW COLUMNS on EVERY request and
 // Discover timed out empty on shared hosting. Marker file gates
 // it to once per schema version; delete marker to re-run.
 $marker=__DIR__.'/storage/.schema_v178';
 if(!is_file($marker)){ah_ensure($db);@file_put_contents($marker,'178');}
 return $db;
}
function ah_cols($db,$t){
 try{$st=$db->query("SHOW COLUMNS FROM `$t`");$o=[];
  foreach($st->fetchAll(PDO::FETCH_ASSOC) as $r)$o[strtolower($r['Field'])]=1;
  return $o;}catch(Exception $e){return [];}
}
function ah_add_col($db,$t,$col,$def){
 $cols=ah_cols($db,$t);
 if($cols&&empty($cols[strtolower($col)])){
  try{$db->exec("ALTER TABLE `$t` ADD COLUMN `$col` $def");}catch(Exception $e){}
 }
}
function ah_add_index($db,$t,$name,$cols,$unique=false){
 try{
  $st=$db->prepare("SHOW INDEX FROM `$t` WHERE Key_name=?");$st->execute([$name]);
  if(!$st->fetch())$db->exec("CREATE ".($unique?'UNIQUE ':'')."INDEX `$name` ON `$t`($cols)");
 }catch(Exception $e){}
}
function ah_db_err_code($e){
 // Sanitized diagnostic only: exception class + SQLSTATE + driver
 // code. Never message/SQL/values (could contain user data).
 $state='';$driver='';
 if($e instanceof PDOException){
  $state=(string)($e->errorInfo[0]??$e->getCode());
  $driver=(string)($e->errorInfo[1]??'');
 }
 $x=get_class($e).'.'.$state.($driver!==''?'.'.$driver:'');
 return substr(preg_replace('/[^A-Za-z0-9_.-]/','',$x),0,64);
}
function ah_ensure($db){
 // v1.7.1 self-heal: CREATE IF NOT EXISTS never migrates a live
 // table created by an older build. SHOW COLUMNS + add only the
 // missing columns/indexes, idempotent, no data touched.
 $db->exec("CREATE TABLE IF NOT EXISTS users(id INT AUTO_INCREMENT PRIMARY KEY,email VARCHAR(190),pass_hash VARCHAR(255),plan VARCHAR(20) DEFAULT 'FREE',display_name VARCHAR(255) DEFAULT '',created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");
 foreach(['email'=>"VARCHAR(190) DEFAULT ''",'pass_hash'=>"VARCHAR(255) DEFAULT ''",
  'plan'=>"VARCHAR(20) DEFAULT 'FREE'",'display_name'=>"VARCHAR(255) DEFAULT ''",
  'created_at'=>'TIMESTAMP DEFAULT CURRENT_TIMESTAMP'] as $col=>$def)
  ah_add_col($db,'users',$col,$def);
 ah_add_index($db,'users','idx_users_email','email');
 $db->exec('CREATE TABLE IF NOT EXISTS handoffs(token_hash VARCHAR(64) PRIMARY KEY,user_id INT,email VARCHAR(255),name VARCHAR(255),expires INT,provider VARCHAR(40) DEFAULT \'\',subscription VARCHAR(120) DEFAULT \'\',usage_text VARCHAR(120) DEFAULT \'\',model VARCHAR(120) DEFAULT \'\',code_challenge VARCHAR(128) DEFAULT \'\',github_login VARCHAR(120) DEFAULT \'\')');
 foreach(['user_id'=>'INT','email'=>'VARCHAR(255)','name'=>'VARCHAR(255)','expires'=>'INT',
  'provider'=>"VARCHAR(40) DEFAULT ''",'subscription'=>"VARCHAR(120) DEFAULT ''",
  'usage_text'=>"VARCHAR(120) DEFAULT ''",'model'=>"VARCHAR(120) DEFAULT ''",
  'code_challenge'=>"VARCHAR(128) DEFAULT ''",'github_login'=>"VARCHAR(120) DEFAULT ''"] as $col=>$def)
  ah_add_col($db,'handoffs',$col,$def);
 $db->exec('CREATE TABLE IF NOT EXISTS native_sessions(token_hash VARCHAR(64) PRIMARY KEY,user_id INT NOT NULL,provider VARCHAR(40),display_name VARCHAR(255),created INT,expires INT,auth_flow VARCHAR(24) DEFAULT \'\',github_explicit INT NOT NULL DEFAULT 0,INDEX(user_id))');
 foreach(['user_id'=>'INT','provider'=>'VARCHAR(40)','display_name'=>'VARCHAR(255)',
  'created'=>'INT','expires'=>'INT','auth_flow'=>"VARCHAR(24) DEFAULT ''",
  'github_explicit'=>'INT NOT NULL DEFAULT 0'] as $col=>$def)
  ah_add_col($db,'native_sessions',$col,$def);
 ah_add_index($db,'native_sessions','idx_native_user','user_id');
 $db->exec('CREATE TABLE IF NOT EXISTS user_identities(provider VARCHAR(40),provider_sub VARCHAR(190),user_id INT NOT NULL,email VARCHAR(255),PRIMARY KEY(provider,provider_sub),INDEX(user_id))');
 foreach(['provider'=>'VARCHAR(40)','provider_sub'=>'VARCHAR(190)','user_id'=>'INT',
  'email'=>'VARCHAR(255)'] as $col=>$def)ah_add_col($db,'user_identities',$col,$def);
 ah_add_index($db,'user_identities','idx_identity_user','user_id');
 $db->exec('CREATE TABLE IF NOT EXISTS rate_limits(k VARCHAR(80) PRIMARY KEY,c INT NOT NULL,win INT NOT NULL)');
 foreach(['c'=>'INT NOT NULL DEFAULT 0','win'=>'INT NOT NULL DEFAULT 0'] as $col=>$def)
  ah_add_col($db,'rate_limits',$col,$def);
 $db->exec('CREATE TABLE IF NOT EXISTS auth_pending(state_hash VARCHAR(64) PRIMARY KEY,code_challenge VARCHAR(128) NOT NULL,expires INT NOT NULL,consumed INT NOT NULL DEFAULT 0,bind_user_id INT NOT NULL DEFAULT 0,bind_token_hash VARCHAR(64) DEFAULT \'\',purpose VARCHAR(20) DEFAULT \'\')');
 foreach(['code_challenge'=>"VARCHAR(128) DEFAULT ''",'expires'=>'INT NOT NULL DEFAULT 0',
  'consumed'=>'INT NOT NULL DEFAULT 0','bind_user_id'=>'INT NOT NULL DEFAULT 0','bind_token_hash'=>"VARCHAR(64) DEFAULT ''",'purpose'=>"VARCHAR(20) DEFAULT ''"] as $col=>$def)ah_add_col($db,'auth_pending',$col,$def);
 $db->exec("CREATE TABLE IF NOT EXISTS github_tokens(user_id INT PRIMARY KEY,gh_login VARCHAR(120),token_enc TEXT,status VARCHAR(20) DEFAULT 'active',updated INT,created_at INT DEFAULT 0,updated_at INT DEFAULT 0)");
 foreach(['user_id'=>'INT','gh_login'=>"VARCHAR(120) DEFAULT ''",'token_enc'=>'TEXT',
  'status'=>"VARCHAR(20) DEFAULT 'active'",'updated'=>'INT DEFAULT 0',
  'created_at'=>'INT DEFAULT 0','updated_at'=>'INT DEFAULT 0'] as $col=>$def)
  ah_add_col($db,'github_tokens',$col,$def);
 ah_add_index($db,'github_tokens','idx_github_user','user_id');
 ah_add_index($db,'github_tokens','idx_github_login','gh_login');
 $db->exec("CREATE TABLE IF NOT EXISTS oauth_pending(state_hash VARCHAR(64) PRIMARY KEY,provider VARCHAR(40),app_state VARCHAR(128),expires INT NOT NULL,status VARCHAR(16) DEFAULT 'pending',outcome VARCHAR(48) DEFAULT '')");
 foreach(['provider'=>'VARCHAR(40)','app_state'=>'VARCHAR(128)',
  'expires'=>'INT NOT NULL DEFAULT 0','status'=>"VARCHAR(16) DEFAULT 'pending'",
  'outcome'=>"VARCHAR(48) DEFAULT ''"] as $col=>$def)ah_add_col($db,'oauth_pending',$col,$def);
 $db->exec('CREATE TABLE IF NOT EXISTS oauth_log(id INT AUTO_INCREMENT PRIMARY KEY,created INT,provider VARCHAR(40),stage VARCHAR(48),request_id VARCHAR(32),has_state INT,lookup_ok INT,consume_ok INT,err_code VARCHAR(96))');
 foreach(['created'=>'INT','provider'=>'VARCHAR(40)','stage'=>'VARCHAR(48)',
  'request_id'=>'VARCHAR(32)','has_state'=>'INT DEFAULT 0','lookup_ok'=>'INT DEFAULT 0',
  'consume_ok'=>'INT DEFAULT 0','err_code'=>'VARCHAR(96)'] as $col=>$def)
  ah_add_col($db,'oauth_log',$col,$def);
 try{$db->exec('ALTER TABLE oauth_log MODIFY err_code VARCHAR(96)');}catch(Exception $e){}
 $db->exec('CREATE TABLE IF NOT EXISTS audit_log(id INT AUTO_INCREMENT PRIMARY KEY,created INT,event VARCHAR(64),detail VARCHAR(190))');
 foreach(['created'=>'INT','event'=>"VARCHAR(64) DEFAULT ''",'detail'=>"VARCHAR(190) DEFAULT ''"] as $col=>$def)
  ah_add_col($db,'audit_log',$col,$def);
 // v1.7.8: cross-account identity merge needs consent when the source
 // account carries a different verified email (see ah_resolve_user).
 $db->exec("CREATE TABLE IF NOT EXISTS merge_requests(id INT AUTO_INCREMENT PRIMARY KEY,from_user INT NOT NULL,into_user INT NOT NULL,provider VARCHAR(40) DEFAULT '',email_hash VARCHAR(64) DEFAULT '',status VARCHAR(16) DEFAULT 'pending',created INT,decided INT DEFAULT 0,INDEX(into_user,status))");
 // v1.7.2: content tables self-heal too (Discover query needs
 // visibility/detail/created_at; older live tables may lack them).
 foreach(['agents','spaces','projects','media'] as $t){
  $db->exec("CREATE TABLE IF NOT EXISTS $t(id INT AUTO_INCREMENT PRIMARY KEY,user_id INT,name VARCHAR(190),detail TEXT,visibility VARCHAR(20) DEFAULT 'Private',created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,INDEX(user_id))");
  foreach(['user_id'=>'INT','name'=>'VARCHAR(190)','detail'=>'TEXT',
   'visibility'=>"VARCHAR(20) DEFAULT 'Private'",
   'created_at'=>'TIMESTAMP DEFAULT CURRENT_TIMESTAMP'] as $col=>$def)
   ah_add_col($db,$t,$col,$def);
  ah_add_index($db,$t,'idx_'.$t.'_user','user_id');
  ah_add_index($db,$t,'idx_'.$t.'_vis','visibility');
 }
 $db->exec('CREATE TABLE IF NOT EXISTS messages(id INT AUTO_INCREMENT PRIMARY KEY,space_id INT NOT NULL,user_id INT NOT NULL,body TEXT NOT NULL,client_msg_id VARCHAR(80) DEFAULT \'\',sender VARCHAR(190) DEFAULT \'\',created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,INDEX(space_id))');
 foreach(['space_id'=>'INT','user_id'=>'INT','body'=>'TEXT',
  'client_msg_id'=>"VARCHAR(80) DEFAULT ''",'sender'=>"VARCHAR(190) DEFAULT ''",
  'created_at'=>'TIMESTAMP DEFAULT CURRENT_TIMESTAMP'] as $col=>$def)
  ah_add_col($db,'messages',$col,$def);
 $db->exec('CREATE TABLE IF NOT EXISTS space_members(space_id INT NOT NULL,user_id INT NOT NULL,joined_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY(space_id,user_id),INDEX(user_id))');
 foreach(['space_id'=>'INT','user_id'=>'INT',
  'joined_at'=>'TIMESTAMP DEFAULT CURRENT_TIMESTAMP'] as $col=>$def)
  ah_add_col($db,'space_members',$col,$def);
}
// v1.5.5: one client = one user row across providers. Identity is the
// provider-verified email (Google/Claude/GitHub same email = same user).
// Legacy GitHub rows used login@github.local because /user email was
// private; they merge into the verified-email user on GitHub sign-in.
function ah_norm_email($e){return strtolower(trim((string)$e));}
function ah_audit($db,$event,$detail=''){
 try{$db->exec('CREATE TABLE IF NOT EXISTS audit_log(id INT AUTO_INCREMENT PRIMARY KEY,created INT,event VARCHAR(64),detail VARCHAR(190))');
  $db->prepare('INSERT INTO audit_log(created,event,detail) VALUES(?,?,?)')
     ->execute([time(),substr((string)$event,0,64),substr((string)$detail,0,190)]);
 }catch(Exception $e){}
}
function ah_merge_user($db,$from,$into){
 $from=(int)$from;$into=(int)$into;
 if($from<=0||$into<=0||$from===$into)return;
 // v1.7.8: merge is audited and atomic where the driver allows.
 $ownTx=false;
 try{if(!$db->inTransaction()){$db->beginTransaction();$ownTx=true;}}catch(Exception $e){}
 try{ah_merge_user_inner($db,$from,$into);
  if($ownTx)$db->commit();
 }catch(Exception $e){if($ownTx){try{$db->rollBack();}catch(Exception $x){}}throw $e;}
 ah_audit($db,'identity_merge','from='.$from.' into='.$into);
}
function ah_merge_user_inner($db,$from,$into){
 // v1.7.2: identity merge must NEVER carry a GitHub connection
 // into the target account (login agent auto-connected GitHub).
 // Drop merged-away token; explicit Connect re-creates it.
 try{$db->prepare('DELETE FROM github_tokens WHERE user_id=?')->execute([$from]);}catch(Exception $e){}
 // Identity PK(provider,provider_sub): drop source rows that would
 // collide with target rows before moving the rest.
 try{$db->prepare('DELETE s FROM user_identities s JOIN user_identities t ON t.provider=s.provider AND t.provider_sub=s.provider_sub WHERE s.user_id=? AND t.user_id=?')
  ->execute([$from,$into]);}catch(Exception $e){}
 foreach(['agents','spaces','projects','media','messages','native_sessions','handoffs','user_identities'] as $t){
  try{$db->prepare("UPDATE $t SET user_id=? WHERE user_id=?")->execute([$into,$from]);}catch(Exception $e){}
 }
 try{
  $st=$db->prepare('SELECT plan FROM users WHERE id=?');$st->execute([$from]);$fp=$st->fetchColumn();
  $st=$db->prepare('SELECT plan FROM users WHERE id=?');$st->execute([$into]);$ip=$st->fetchColumn();
  if(($ip===''||$ip==='FREE')&&$fp&&$fp!=='FREE')
   $db->prepare('UPDATE users SET plan=? WHERE id=?')->execute([$fp,$into]);
 }catch(Exception $e){}
 $db->prepare('DELETE FROM users WHERE id=?')->execute([$from]);
}
function ah_resolve_user($db,$email,$provider,$sub,$legacyEmail='',$emailVerified=false){
 // v1.7.4: merge only on explicit verified email. Unverified/absent:
 // identity-sub lookup only, never merge by email/legacy.
 if(!$emailVerified){
  if($sub!==''&&$sub!==null){$st=$db->prepare('SELECT user_id FROM user_identities WHERE provider=? AND provider_sub=?');$st->execute([$provider,(string)$sub]);$old=$st->fetchColumn();if($old)return (int)$old;}
  $email=$provider.':'.($sub!==''&&$sub!==null?$sub:bin2hex(random_bytes(8))).'@'.$provider.'.local';
  $db->prepare('INSERT INTO users(email,pass_hash,plan) VALUES(?,?,?)')->execute([$email,$provider.':'.$sub,'FREE']);$uid=(int)$db->lastInsertId();
  if($sub!==''&&$sub!==null)$db->prepare('INSERT INTO user_identities(provider,provider_sub,user_id,email) VALUES(?,?,?,?)')->execute([$provider,(string)$sub,$uid,'']);
  return $uid;
 }
 $email=ah_norm_email($email);
 if($email==='')$email=$provider.':'.($sub!==''?$sub:'unknown').'@'.$provider.'.local';
 $st=$db->prepare('SELECT id FROM users WHERE LOWER(email)=? ORDER BY id ASC');
 $st->execute([$email]);$rows=$st->fetchAll(PDO::FETCH_COLUMN);
 if(!$rows){
  $db->prepare('INSERT INTO users(email,pass_hash,plan) VALUES(?,?,?)')
     ->execute([$email,$provider.':'.$sub,'FREE']);
  $uid=(int)$db->lastInsertId();
 }else{
  $uid=(int)$rows[0];
  foreach(array_slice($rows,1) as $dup)ah_merge_user($db,(int)$dup,$uid);
 }
 $legacy=ah_norm_email($legacyEmail);
 if($legacy!==''&&$legacy!==$email){
  $st=$db->prepare('SELECT id FROM users WHERE LOWER(email)=?');$st->execute([$legacy]);
  $lid=$st->fetchColumn();if($lid)ah_merge_user($db,(int)$lid,$uid);
 }
 if($sub!==''&&$sub!==null){
  $st=$db->prepare('SELECT user_id FROM user_identities WHERE provider=? AND provider_sub=?');
  $st->execute([$provider,(string)$sub]);$old=$st->fetchColumn();
  if($old&&(int)$old!==$uid){
   // v1.7.8 consent gate: auto-merge only when the source account
   // has no different verified email (placeholder .local or same
   // email = same proven identity). A different real email means
   // two accounts: login proceeds into the verified-email account
   // (no login regression), the provider identity moves with the
   // authenticated provider account, but source DATA merges only
   // after explicit consent (api merge_consent) and is audited.
   $q=$db->prepare('SELECT email FROM users WHERE id=?');$q->execute([(int)$old]);
   $oldEmail=ah_norm_email((string)$q->fetchColumn());
   if($oldEmail===''||$oldEmail===$email||substr($oldEmail,-6)==='.local'){
    ah_merge_user($db,(int)$old,$uid);
   }else{
    try{$db->exec("CREATE TABLE IF NOT EXISTS merge_requests(id INT AUTO_INCREMENT PRIMARY KEY,from_user INT NOT NULL,into_user INT NOT NULL,provider VARCHAR(40) DEFAULT '',email_hash VARCHAR(64) DEFAULT '',status VARCHAR(16) DEFAULT 'pending',created INT,decided INT DEFAULT 0,INDEX(into_user,status))");
     $db->prepare("INSERT INTO merge_requests(from_user,into_user,provider,email_hash,status,created) VALUES(?,?,?,?,'pending',?)")
        ->execute([(int)$old,$uid,$provider,hash('sha256',$oldEmail),time()]);
    }catch(Exception $e){}
    ah_audit($db,'identity_merge_pending','from='.(int)$old.' into='.$uid.' provider='.$provider);
   }
  }
  $db->prepare('DELETE FROM user_identities WHERE provider=? AND provider_sub=?')
     ->execute([$provider,(string)$sub]);
  $db->prepare('INSERT INTO user_identities(provider,provider_sub,user_id,email) VALUES(?,?,?,?)')
     ->execute([$provider,(string)$sub,$uid,$email]);
 }
 ah_dedupe_agents($db,$uid);
 return $uid;
}
function ah_b64url($b){return rtrim(strtr(base64_encode($b),'+/','-_'),'=');}
function ah_register_pending($db){
 // Called on app connect endpoints with client state+PKCE challenge.
 $state=trim($_GET['auth_state']??'');$ch=trim($_GET['code_challenge']??'');
 if($state===''||$ch===''||($_GET['code_challenge_method']??'')!=='S256')return false;
 if(strlen($state)<32||strlen($ch)<32||strlen($ch)>128)return false;
 try{$h=hash('sha256',$state);
  // v1.7.3: github_bind pre-registers bind_user_id/token; connect
  // must preserve it, never reset to an unbound identity login.
  $st=$db->prepare('SELECT code_challenge,expires,consumed FROM auth_pending WHERE state_hash=?');$st->execute([$h]);$ex=$st->fetch(PDO::FETCH_ASSOC);
  // v1.7.6 ROOT (Joe video): v1.7.4 left the INSERT behind
  // if(false), so a fresh Google/Claude state was never stored and
  // every callback died at handoff ("Update Agent Hub..."). Rules:
  // live pending = idempotent only for the SAME challenge (bind/TTL
  // untouched, different challenge rejected); expired/consumed row
  // is replaced fresh (state is a 32-byte random secret and the app
  // mints a new one per Sign In); no row = insert.
  if($ex&&(int)$ex['expires']>time()&&!(int)$ex['consumed']){
   if(!hash_equals((string)$ex['code_challenge'],$ch))return false;
  }else{
   if($ex)$db->prepare('DELETE FROM auth_pending WHERE state_hash=?')->execute([$h]);
   $db->prepare('INSERT INTO auth_pending(state_hash,code_challenge,expires,consumed) VALUES(?,?,?,0)')
    ->execute([$h,$ch,time()+600]);
  }
 }catch(Exception $e){return false;}
 $_SESSION['app_auth_state']=$state;
 return true;
}
function ah_handoff_redirect($db,$uid,$email,$name,$provider,$subscription='',$usage='',$model='',$githubLogin=''){
 // v1.6.7: code+state only, code one-time TTL 60s bound to the PKCE
 // challenge registered at connect. No pending = no app handoff.
 $state=$_SESSION['app_auth_state']??'';
 unset($_SESSION['app_auth_state']);
 $challenge='';$fail='AUTH-NOSTATE';
 if($state!==''){
  // v1.7.6: specific stage code, atomic one-time consume.
  $st=$db->prepare('SELECT code_challenge,expires,consumed FROM auth_pending WHERE state_hash=?');
  $st->execute([hash('sha256',$state)]);$row=$st->fetch(PDO::FETCH_ASSOC);
  if(!$row)$fail='AUTH-NOPENDING';
  elseif((int)$row['consumed'])$fail='AUTH-CONSUMED';
  elseif((int)$row['expires']<=time())$fail='AUTH-EXPIRED';
  else{
   $up=$db->prepare('UPDATE auth_pending SET consumed=1 WHERE state_hash=? AND consumed=0 AND expires>?');
   $up->execute([hash('sha256',$state),time()]);
   if($up->rowCount()===1)$challenge=(string)$row['code_challenge'];
   else $fail='AUTH-CONSUMED';
  }
 }
 header('Cache-Control: no-store');
 if($challenge===''){
  // No valid pending = no token deep link (session fixation).
  http_response_code(410);
  ah_app_error_page('Sign-in expired. Return to Agent Hub and sign in again.',$fail);
 }
 $t=bin2hex(random_bytes(32));
 $db->prepare('INSERT INTO handoffs(token_hash,user_id,email,name,expires,provider,subscription,usage_text,model,code_challenge,github_login) VALUES(?,?,?,?,?,?,?,?,?,?,?)')
    ->execute([hash('sha256',$t),(int)$uid,$email,$name,time()+60,$provider,$subscription,$usage,$model,$challenge,$githubLogin]);
 header('Location: agenthub://login?code='.$t.'&state='.urlencode($state).'&provider='.urlencode($provider));
 exit;
}
function ah_oauth_pending_save($db,$provider,$oauthState){
 $app=$_SESSION['app_auth_state']??'';
 if($app===''||$oauthState==='')return;
 try{$h=hash('sha256',$provider.'|'.$oauthState);
  $db->prepare('DELETE FROM oauth_pending WHERE state_hash=?')->execute([$h]);
  $db->prepare("INSERT INTO oauth_pending(state_hash,provider,app_state,expires,status,outcome) VALUES(?,?,?,?,'pending','')")
  ->execute([$h,$provider,$app,time()+600]);}catch(Exception $e){}
}
function ah_oauth_pending_take($db,$provider,$oauthState){
 // Returns app auth_state (and restores it into session for
 // ah_handoff_redirect) or '' for a plain web flow. One-time.
 if($oauthState==='')return '';
 try{
  $h=hash('sha256',$provider.'|'.$oauthState);
  $st=$db->prepare('SELECT app_state FROM oauth_pending WHERE state_hash=? AND expires>?');
  $st->execute([$h,time()]);$app=(string)$st->fetchColumn();
  $db->prepare('DELETE FROM oauth_pending WHERE state_hash=?')->execute([$h]);
  if($app!=='')$_SESSION['app_auth_state']=$app;
  return $app;
 }catch(Exception $e){return '';}
}
function ah_set_display_name($db,$uid,$name){
 $name=trim((string)$name);if($name===''||(int)$uid<=0)return;
 try{$db->prepare("UPDATE users SET display_name=? WHERE id=? AND (display_name IS NULL OR display_name='')")
  ->execute([substr($name,0,120),(int)$uid]);}catch(Exception $e){}
}
function ah_dedupe_agents($db,$uid){/* v1.7.4 audit-only, no destructive dedupe */}
function ah_oauth_log($db,$provider,$stage,$req,$hasState,$lookup,$consume,$err=''){
 try{$db->prepare('INSERT INTO oauth_log(created,provider,stage,request_id,has_state,lookup_ok,consume_ok,err_code) VALUES(?,?,?,?,?,?,?,?)')
  ->execute([time(),$provider,$stage,$req,$hasState?1:0,$lookup?1:0,$consume?1:0,substr(preg_replace('/[^A-Za-z0-9_.-]/','',(string)$err),0,96)]);}catch(Exception $e){}
}
// v1.6.9 atomic claim: exactly one callback exchanges the provider
// code. Returns [result, app_state]: result=claimed|completed|
// failed|missing|expired. Replay gets the terminal outcome, never a
// second exchange or a new handoff.
function ah_oauth_pending_claim($db,$provider,$oauthState){
 if($oauthState==='')return ['missing',''];
 $h=hash('sha256',$provider.'|'.$oauthState);
 $st=$db->prepare('SELECT app_state,status,outcome,expires FROM oauth_pending WHERE state_hash=?');
 $st->execute([$h]);$r=$st->fetch(PDO::FETCH_ASSOC);
 if(!$r)return ['missing',''];
 if((int)$r['expires']<time())return ['expired',''];
 if(($r['status']??'pending')!=='pending')
  return [($r['outcome']??'')==='completed'?'completed':'failed',$r['app_state']];
 $up=$db->prepare("UPDATE oauth_pending SET status='taken' WHERE state_hash=? AND status='pending'");
 $up->execute([$h]);
 if($up->rowCount()!==1){
  $st->execute([$h]);$r=$st->fetch(PDO::FETCH_ASSOC);
  return [(($r['outcome']??'')==='completed')?'completed':'failed',$r['app_state']??''];
 }
 if($r['app_state']!=='')$_SESSION['app_auth_state']=$r['app_state'];
 return ['claimed',$r['app_state']];
}
function ah_oauth_pending_finish($db,$provider,$oauthState,$outcome){
 try{$db->prepare('UPDATE oauth_pending SET outcome=? WHERE state_hash=?')
  ->execute([$outcome,hash('sha256',$provider.'|'.$oauthState)]);}catch(Exception $e){}
}
function ah_app_error_page($msg,$stage=''){
 // Fail closed inside the app flow: never fall through to the web
 // tester index (dummy agents). Plain landing, back to the app.
 header('Cache-Control: no-store');
 echo '<!doctype html><meta name="viewport" content="width=device-width,initial-scale=1">'
  .'<title>Agent Hub</title><body style="font-family:sans-serif;background:#080912;color:#fff;'
  .'display:flex;min-height:100vh;align-items:center;justify-content:center;margin:0">'
  .'<div style="text-align:center;padding:24px"><h1>Agent Hub</h1><p>'
  .htmlspecialchars($msg,ENT_QUOTES,'UTF-8')
  .'</p>'.($stage!==''?'<p style="opacity:.6">Code: '.htmlspecialchars($stage,ENT_QUOTES,'UTF-8').'</p>':'')
  .'<p>Return to the Agent Hub app and try again.</p></div></body>';
 exit;
}
function ah_bearer(){
 $h=$_SERVER['HTTP_AUTHORIZATION']??'';
 if($h===''&&function_exists('apache_request_headers')){$a=apache_request_headers();$h=$a['Authorization']??($a['authorization']??'');}
 return preg_match('/^Bearer\s+(.+)$/',$h,$m)?trim($m[1]):'';
}

// v1.6.2 light rate limit: fixed 60s window per IP+bucket in DB.
// v1.7.8: FAIL-CLOSED. A broken rate_limits table must throttle,
// never silently disable every limit (audit: catch returned true).
function ah_rate_hit($db,$key,$limit){
 $win=intdiv(time(),60);
 try{
  $db->prepare('INSERT INTO rate_limits(k,c,win) VALUES(?,1,?) ON DUPLICATE KEY UPDATE c=IF(win=VALUES(win),c+1,1),win=VALUES(win)')
     ->execute([$key,$win]);
  $st=$db->prepare('SELECT c FROM rate_limits WHERE k=? AND win=?');$st->execute([$key,$win]);
  return (int)$st->fetchColumn()<=$limit;
 }catch(Exception $e){return false;}
}
function ah_rate_ok($db,$bucket,$limit){
 $ip=$_SERVER['REMOTE_ADDR']??'unknown';
 return ah_rate_hit($db,hash('sha256',$bucket.'|'.$ip),$limit);
}
// v1.7.8 per-account limit: one abusive account cannot hide behind
// rotating IPs, and a shared NAT IP does not throttle everyone.
function ah_rate_ok_user($db,$bucket,$limit,$uid){
 if((int)$uid<=0)return false;
 return ah_rate_hit($db,hash('sha256',$bucket.'|u'.(int)$uid),$limit);
}
// CSRF guard for cookie-auth state changes: modern browsers send
// Sec-Fetch-Site; reject explicit cross-site. Native Bearer unaffected.
function ah_cross_site(){
 $v=strtolower($_SERVER['HTTP_SEC_FETCH_SITE']??'');
 return $v==='cross-site';
}

function ah_pending_bind($db,$appState){
 if($appState==='')return null;
 try{$st=$db->prepare('SELECT bind_user_id,bind_token_hash,purpose FROM auth_pending WHERE state_hash=? AND expires>?');
  $st->execute([hash('sha256',$appState),time()]);$r=$st->fetch(PDO::FETCH_ASSOC);
  return $r?:null;}catch(Exception $e){return null;}
}
