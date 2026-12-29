<?php
// Agent Hub v2.0.0: the client owns a Hub account (hub_users). ALL
// content (agents/spaces/projects/media/messages/API keys/GitHub)
// is scoped by hub id (stored in the legacy user_id columns, whose
// id space is shared with legacy provider rows via a shadow users
// row, so ids can never collide). Provider logins (Gemini/Claude/
// Muse, any email) are linked INTO the hub account as
// provider_accounts + hub-owned agent rows; connecting a provider
// never switches the hub session. Legacy provider-owned rows keep
// their old user_id and stay invisible to hub accounts: migration
// is NO auto-merge, ever. Hub passwords: Argon2id (bcrypt fallback).
// Session/handoff tokens: random, stored only as SHA-256 hashes.
// v1.8.6: hosting has no IPv6 route but provider DNS returns AAAA;
// PHP curl then fails "Network unreachable" even though IPv4 is
// healthy (Gemini diagnosed live). Force IPv4 on every outbound
// provider/OAuth curl. Safe fallback: if the curl build lacks the
// constants, options pass through unchanged (old behaviour).
if(!function_exists('ah_curl_ipv4_opts')){
 function ah_curl_ipv4_opts($opts){
  if(defined('CURLOPT_IPRESOLVE')&&defined('CURL_IPRESOLVE_V4'))
   $opts[CURLOPT_IPRESOLVE]=CURL_IPRESOLVE_V4;
  return $opts;
 }
}
if(!function_exists('ah_curl_setopt_array')){
 function ah_curl_setopt_array($ch,$opts){
  return curl_setopt_array($ch,ah_curl_ipv4_opts($opts));
 }
}
function ah_is_sqlite($db){
 try{return $db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite';}
 catch(Exception $e){return false;}
}
// DDL portability shim: production is MySQL; the isolated A/B
// harness runs the same code on SQLite. Only DDL syntax differs.
function ah_ddl($db,$sql){
 if(ah_is_sqlite($db)){
  if(preg_match('/ALTER TABLE .* MODIFY/i',$sql))return 0;
  $sql=str_replace('INT AUTO_INCREMENT PRIMARY KEY','INTEGER PRIMARY KEY AUTOINCREMENT',$sql);
  $sql=preg_replace('/,\s*UNIQUE KEY \w+\(([^)]+)\)/',',UNIQUE($1)',$sql);
  $sql=preg_replace('/,\s*INDEX\([^)]+\)/','',$sql);
  $sql=preg_replace('/,\s*INDEX \w+\([^)]+\)/','',$sql);
 }
 return $db->exec($sql);
}
// v2.0.9 perf P0: DDL never runs on the hot path once the schema
// marker landed (ah_db/ah_ensure owns migrations). Without a marker
// (storage unwritable / harness) each DDL runs at most once per
// request via the static set, never per row/call.
function ah_schema_ready(){
 static $ready=null;
 if($ready===null)$ready=is_file(__DIR__.'/storage/.schema_v211');
 return $ready;
}
function ah_hot_ddl($db,$sql){
 static $done=[];
 if(ah_schema_ready())return 0;
 $k=hash('sha256',$sql);
 if(isset($done[$k]))return 0;
 $done[$k]=1;
 try{return ah_ddl($db,$sql);}catch(Exception $e){return 0;}
}
function ah_db($cfg){
 if(($cfg['db_driver']??'')==='sqlite'){
  $db=new PDO('sqlite:'.($cfg['db_path']??':memory:'),
   null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
  ah_ensure($db); // harness only; production path below is gated
  return $db;
 }
 $db=new PDO("mysql:host={$cfg['db_host']};dbname={$cfg['db_name']};charset=utf8mb4",$cfg['db_user'],$cfg['db_pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
 // v1.7.2: self-heal ran ~40 SHOW COLUMNS on EVERY request and
 // Discover timed out empty on shared hosting. Marker file gates
 // it to once per schema version; delete marker to re-run.
 // v2.0.0: new marker re-runs self-heal once (hub tables/columns);
 // config.php and storage/ are untouched by the migration.
 $marker=__DIR__.'/storage/.schema_v211';
 if(!is_file($marker)){ah_ensure($db);
  // Marker only when schema truly landed (see
  // ah_schema_marker_ready); a partial ensure retries next
  // request, never freezes ah_hot_ddl off behind the marker.
  if(ah_schema_marker_ready($db))
   @file_put_contents($marker,'211');}
 return $db;
}
function ah_cols($db,$t){
 if(ah_is_sqlite($db)){
  try{$o=[];foreach($db->query("PRAGMA table_info(`$t`)")->fetchAll(PDO::FETCH_ASSOC) as $r)
   $o[strtolower($r['name'])]=1;return $o;}catch(Exception $e){return [];}
 }
 try{$st=$db->query("SHOW COLUMNS FROM `$t`");$o=[];
  foreach($st->fetchAll(PDO::FETCH_ASSOC) as $r)$o[strtolower($r['Field'])]=1;
  return $o;}catch(Exception $e){return [];}
}
function ah_index_exists($db,$t,$name){
 if(ah_is_sqlite($db)){
  try{foreach($db->query("PRAGMA index_list(`$t`)")->fetchAll(PDO::FETCH_ASSOC) as $r)
   if(strtolower((string)($r['name']??''))===strtolower($name))return true;
  }catch(Exception $e){}
  return false;
 }
 try{$st=$db->prepare("SHOW INDEX FROM `$t` WHERE Key_name=?");
  $st->execute([$name]);return (bool)$st->fetch();
 }catch(Exception $e){return false;}
}
// Judge ronde1: marker requires the rl_events INDEXES too, not
// only columns. A failed ah_add_index (lock/duplicate/limit)
// must keep the marker absent so the next request retries
// ah_ensure instead of freezing a missing index forever.
function ah_schema_marker_ready($db){
 $ac=ah_cols($db,'agents');$rc=ah_cols($db,'rl_events');
 $oc=ah_cols($db,'oauth_pending');$sc=ah_cols($db,'space_reads');
 $sa=ah_cols($db,'space_agents');$bt=ah_cols($db,'bridge_tokens');
 $bj=ah_cols($db,'bridge_jobs');$hi=ah_cols($db,'hub_identities');
 $rp=ah_cols($db,'reports');$ms=ah_cols($db,'messages');
 $arl=ah_cols($db,'agent_reply_log');
 return !empty($ac['public_mention_optin'])&&!empty($rc['batch'])
  &&!empty($oc['payload_enc'])&&!empty($oc['purpose'])
  &&!empty($sc['last_read_id'])&&!empty($sa['agent_owner_id'])
  &&!empty($bt['agent_id'])&&!empty($bj['agent_id'])
  &&!empty($hi['hub_user_id'])&&!empty($rp['target_user_id'])
  &&!empty($ms['sender'])&&!empty($arl['mentioner_id'])
  &&ah_index_exists($db,'rl_events','idx_rl_events_k_ts')
  &&ah_index_exists($db,'rl_events','idx_rl_events_batch')
  &&ah_index_exists($db,'rl_events','idx_rl_events_ts');
}
function ah_add_col($db,$t,$col,$def){
 $cols=ah_cols($db,$t);
 if($cols&&empty($cols[strtolower($col)])){
  try{$db->exec("ALTER TABLE `$t` ADD COLUMN `$col` $def");}catch(Exception $e){}
 }
}
function ah_add_index($db,$t,$name,$cols,$unique=false){
 if(ah_is_sqlite($db)){
  try{$db->exec('CREATE '.($unique?'UNIQUE ':'')."INDEX IF NOT EXISTS `$name` ON `$t`($cols)");}
  catch(Exception $e){}
  return;
 }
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
 $GLOBALS['ah_insert_meta_cache']=[];
 // v1.7.1 self-heal: CREATE IF NOT EXISTS never migrates a live
 // table created by an older build. SHOW COLUMNS + add only the
 // missing columns/indexes, idempotent, no data touched.
 ah_ddl($db,"CREATE TABLE IF NOT EXISTS users(id INT AUTO_INCREMENT PRIMARY KEY,email VARCHAR(190),pass_hash VARCHAR(255),plan VARCHAR(20) DEFAULT 'FREE',display_name VARCHAR(255) DEFAULT '',created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");
 foreach(['email'=>"VARCHAR(190) DEFAULT ''",'pass_hash'=>"VARCHAR(255) DEFAULT ''",
  'plan'=>"VARCHAR(20) DEFAULT 'FREE'",'display_name'=>"VARCHAR(255) DEFAULT ''",
  'created_at'=>'TIMESTAMP DEFAULT CURRENT_TIMESTAMP'] as $col=>$def)
  ah_add_col($db,'users',$col,$def);
 ah_add_index($db,'users','idx_users_email','email');
 ah_ddl($db,'CREATE TABLE IF NOT EXISTS handoffs(token_hash VARCHAR(64) PRIMARY KEY,user_id INT,email VARCHAR(255),name VARCHAR(255),expires INT,provider VARCHAR(40) DEFAULT \'\',subscription VARCHAR(120) DEFAULT \'\',usage_text VARCHAR(120) DEFAULT \'\',model VARCHAR(120) DEFAULT \'\',code_challenge VARCHAR(128) DEFAULT \'\',github_login VARCHAR(120) DEFAULT \'\')');
 foreach(['user_id'=>'INT','email'=>'VARCHAR(255)','name'=>'VARCHAR(255)','expires'=>'INT',
  'provider'=>"VARCHAR(40) DEFAULT ''",'subscription'=>"VARCHAR(120) DEFAULT ''",
  'usage_text'=>"VARCHAR(120) DEFAULT ''",'model'=>"VARCHAR(120) DEFAULT ''",
  'code_challenge'=>"VARCHAR(128) DEFAULT ''",'github_login'=>"VARCHAR(120) DEFAULT ''"] as $col=>$def)
  ah_add_col($db,'handoffs',$col,$def);
 ah_ddl($db,'CREATE TABLE IF NOT EXISTS native_sessions(token_hash VARCHAR(64) PRIMARY KEY,user_id INT NOT NULL,provider VARCHAR(40),display_name VARCHAR(255),email VARCHAR(255) DEFAULT \'\',created INT,expires INT,auth_flow VARCHAR(24) DEFAULT \'\',github_explicit INT NOT NULL DEFAULT 0,INDEX(user_id))');
 foreach(['user_id'=>'INT','provider'=>'VARCHAR(40)','display_name'=>'VARCHAR(255)',
  'email'=>"VARCHAR(255) DEFAULT ''",'created'=>'INT','expires'=>'INT','auth_flow'=>"VARCHAR(24) DEFAULT ''",
  'github_explicit'=>'INT NOT NULL DEFAULT 0'] as $col=>$def)
  ah_add_col($db,'native_sessions',$col,$def);
 ah_add_index($db,'native_sessions','idx_native_user','user_id');
 ah_ddl($db,'CREATE TABLE IF NOT EXISTS user_identities(provider VARCHAR(40),provider_sub VARCHAR(190),user_id INT NOT NULL,email VARCHAR(255),PRIMARY KEY(provider,provider_sub),INDEX(user_id))');
 foreach(['provider'=>'VARCHAR(40)','provider_sub'=>'VARCHAR(190)','user_id'=>'INT',
  'email'=>'VARCHAR(255)'] as $col=>$def)ah_add_col($db,'user_identities',$col,$def);
 ah_add_index($db,'user_identities','idx_identity_user','user_id');
 ah_ddl($db,'CREATE TABLE IF NOT EXISTS rate_limits(k VARCHAR(80) PRIMARY KEY,c INT NOT NULL,win INT NOT NULL)');
 // v2.0.8 merged: sliding-window event log for agent reply/generate
 // caps (fixed windows allowed a 2x burst across the boundary).
 ah_ddl($db,'CREATE TABLE IF NOT EXISTS rl_events(id INT AUTO_INCREMENT PRIMARY KEY,k VARCHAR(64) NOT NULL,ts INT NOT NULL,batch VARCHAR(32) NOT NULL DEFAULT \'\',INDEX(k,ts),INDEX(batch))');
 ah_add_col($db,'rl_events','batch',"VARCHAR(32) NOT NULL DEFAULT ''");
 ah_add_index($db,'rl_events','idx_rl_events_k_ts','k,ts');
 ah_add_index($db,'rl_events','idx_rl_events_batch','batch');
 ah_add_index($db,'rl_events','idx_rl_events_ts','ts');
 foreach(['c'=>'INT NOT NULL DEFAULT 0','win'=>'INT NOT NULL DEFAULT 0'] as $col=>$def)
  ah_add_col($db,'rate_limits',$col,$def);
 ah_ddl($db,'CREATE TABLE IF NOT EXISTS auth_pending(state_hash VARCHAR(64) PRIMARY KEY,code_challenge VARCHAR(128) NOT NULL,expires INT NOT NULL,consumed INT NOT NULL DEFAULT 0,bind_user_id INT NOT NULL DEFAULT 0,bind_token_hash VARCHAR(64) DEFAULT \'\',purpose VARCHAR(20) DEFAULT \'\')');
 foreach(['code_challenge'=>"VARCHAR(128) DEFAULT ''",'expires'=>'INT NOT NULL DEFAULT 0',
  'consumed'=>'INT NOT NULL DEFAULT 0','bind_user_id'=>'INT NOT NULL DEFAULT 0','bind_token_hash'=>"VARCHAR(64) DEFAULT ''",'purpose'=>"VARCHAR(20) DEFAULT ''"] as $col=>$def)ah_add_col($db,'auth_pending',$col,$def);
 ah_ddl($db,"CREATE TABLE IF NOT EXISTS github_tokens(user_id INT PRIMARY KEY,gh_login VARCHAR(120),token_enc TEXT,status VARCHAR(20) DEFAULT 'active',updated INT,created_at INT DEFAULT 0,updated_at INT DEFAULT 0)");
 foreach(['user_id'=>'INT','gh_login'=>"VARCHAR(120) DEFAULT ''",'token_enc'=>'TEXT',
  'status'=>"VARCHAR(20) DEFAULT 'active'",'updated'=>'INT DEFAULT 0',
  'created_at'=>'INT DEFAULT 0','updated_at'=>'INT DEFAULT 0'] as $col=>$def)
  ah_add_col($db,'github_tokens',$col,$def);
 ah_add_index($db,'github_tokens','idx_github_user','user_id');
 ah_add_index($db,'github_tokens','idx_github_login','gh_login');
 ah_ddl($db,"CREATE TABLE IF NOT EXISTS oauth_pending(state_hash VARCHAR(64) PRIMARY KEY,provider VARCHAR(40),app_state VARCHAR(128),expires INT NOT NULL,status VARCHAR(16) DEFAULT 'pending',outcome VARCHAR(48) DEFAULT '')");
 foreach(['provider'=>'VARCHAR(40)','app_state'=>'VARCHAR(128)',
  'expires'=>'INT NOT NULL DEFAULT 0','status'=>"VARCHAR(16) DEFAULT 'pending'",
  'outcome'=>"VARCHAR(48) DEFAULT ''"] as $col=>$def)ah_add_col($db,'oauth_pending',$col,$def);
 ah_ddl($db,'CREATE TABLE IF NOT EXISTS oauth_log(id INT AUTO_INCREMENT PRIMARY KEY,created INT,provider VARCHAR(40),stage VARCHAR(48),request_id VARCHAR(32),has_state INT,lookup_ok INT,consume_ok INT,err_code VARCHAR(96))');
 foreach(['created'=>'INT','provider'=>'VARCHAR(40)','stage'=>'VARCHAR(48)',
  'request_id'=>'VARCHAR(32)','has_state'=>'INT DEFAULT 0','lookup_ok'=>'INT DEFAULT 0',
  'consume_ok'=>'INT DEFAULT 0','err_code'=>'VARCHAR(96)'] as $col=>$def)
  ah_add_col($db,'oauth_log',$col,$def);
 try{ah_ddl($db,'ALTER TABLE oauth_log MODIFY err_code VARCHAR(96)');}catch(Exception $e){}
 ah_ddl($db,'CREATE TABLE IF NOT EXISTS audit_log(id INT AUTO_INCREMENT PRIMARY KEY,created INT,event VARCHAR(64),detail VARCHAR(190))');
 foreach(['created'=>'INT','event'=>"VARCHAR(64) DEFAULT ''",'detail'=>"VARCHAR(190) DEFAULT ''"] as $col=>$def)
  ah_add_col($db,'audit_log',$col,$def);
 // v1.7.8: cross-account identity merge needs consent when the source
 // account carries a different verified email (see ah_resolve_user).
 ah_ddl($db,"CREATE TABLE IF NOT EXISTS merge_requests(id INT AUTO_INCREMENT PRIMARY KEY,from_user INT NOT NULL,into_user INT NOT NULL,provider VARCHAR(40) DEFAULT '',email_hash VARCHAR(64) DEFAULT '',status VARCHAR(16) DEFAULT 'pending',created INT,decided INT DEFAULT 0,INDEX(into_user,status))");
 // v1.8.0 P0 Play: blocks, reports, feedback, revoke queue.
 ah_ddl($db,'CREATE TABLE IF NOT EXISTS user_blocks(blocker_id INT NOT NULL,blocked_id INT NOT NULL,created INT,PRIMARY KEY(blocker_id,blocked_id),INDEX(blocked_id))');
 ah_hot_ddl($db,"CREATE TABLE IF NOT EXISTS reports(id INT AUTO_INCREMENT PRIMARY KEY,reporter_id INT,target_user_id INT DEFAULT 0,table_name VARCHAR(20),record_id INT,reason VARCHAR(500),status VARCHAR(20) DEFAULT 'open',created INT,INDEX(status),INDEX(reporter_id))");
 foreach(['target_user_id'=>'INT DEFAULT 0'] as $col=>$def)ah_add_col($db,'reports',$col,$def);
 ah_ddl($db,"CREATE TABLE IF NOT EXISTS feedback(id INT AUTO_INCREMENT PRIMARY KEY,user_id INT,email VARCHAR(255),category VARCHAR(20),message TEXT,app_version VARCHAR(20) DEFAULT '',status VARCHAR(20) DEFAULT 'new',created_at INT,INDEX(status))");
 ah_ddl($db,'CREATE TABLE IF NOT EXISTS github_revoke_queue(id INT AUTO_INCREMENT PRIMARY KEY,gh_login VARCHAR(120),token_enc TEXT,created INT,attempts INT DEFAULT 0)');
 foreach(['source_approved'=>'INT NOT NULL DEFAULT 0','target_approved'=>'INT NOT NULL DEFAULT 0'] as $col=>$def)
  ah_add_col($db,'merge_requests',$col,$def);
 // v1.7.2: content tables self-heal too (Discover query needs
 // visibility/detail/created_at; older live tables may lack them).
 foreach(['agents','spaces','projects','media'] as $t){
  ah_ddl($db,"CREATE TABLE IF NOT EXISTS $t(id INT AUTO_INCREMENT PRIMARY KEY,user_id INT,name VARCHAR(190),detail TEXT,visibility VARCHAR(20) DEFAULT 'Private',created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,INDEX(user_id))");
  foreach(['user_id'=>'INT','name'=>'VARCHAR(190)','detail'=>'TEXT',
   'visibility'=>"VARCHAR(20) DEFAULT 'Private'",
   'owner_email'=>"VARCHAR(255) DEFAULT ''",
   'created_at'=>'TIMESTAMP DEFAULT CURRENT_TIMESTAMP'] as $col=>$def)
   ah_add_col($db,$t,$col,$def);
  ah_add_index($db,$t,'idx_'.$t.'_user','user_id');
  ah_add_index($db,$t,'idx_'.$t.'_vis','visibility');
 }
 // v2.0.8 merged: public-mention opt-in, default OFF for every
 // existing and new agent. Owner enables per agent (agent_optin).
 ah_add_col($db,'agents','public_mention_optin','INT NOT NULL DEFAULT 0');
 ah_ddl($db,'CREATE TABLE IF NOT EXISTS messages(id INT AUTO_INCREMENT PRIMARY KEY,space_id INT NOT NULL,user_id INT NOT NULL,body TEXT NOT NULL,client_msg_id VARCHAR(80) DEFAULT \'\',sender VARCHAR(190) DEFAULT \'\',created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,INDEX(space_id))');
 foreach(['space_id'=>'INT','user_id'=>'INT','body'=>'TEXT',
  'client_msg_id'=>"VARCHAR(80) DEFAULT ''",'sender'=>"VARCHAR(190) DEFAULT ''",
  'created_at'=>'TIMESTAMP DEFAULT CURRENT_TIMESTAMP'] as $col=>$def)
  ah_add_col($db,'messages',$col,$def);
 ah_ddl($db,'CREATE TABLE IF NOT EXISTS space_members(space_id INT NOT NULL,user_id INT NOT NULL,joined_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY(space_id,user_id),INDEX(user_id))');
 // v1.8.1 BYOK agent keys (encrypted) + reply trigger log.
 ah_ddl($db,"CREATE TABLE IF NOT EXISTS agent_api_keys(user_id INT NOT NULL,provider VARCHAR(20) NOT NULL,agent_name VARCHAR(190) NOT NULL,model VARCHAR(80) NOT NULL,key_enc TEXT NOT NULL,created INT NOT NULL DEFAULT 0,updated INT NOT NULL DEFAULT 0,last_used INT NOT NULL DEFAULT 0,agent_id INT NOT NULL DEFAULT 0,PRIMARY KEY(user_id,provider,agent_name,agent_id),INDEX(user_id))");
 // v1.9.8: agent_id (agents.id, immutable) binds an API key to one
 // agent of one account. Name/email are mutable labels only.
 ah_add_col($db,'agent_api_keys','agent_id','INT NOT NULL DEFAULT 0');
 ah_add_index($db,'agent_api_keys','idx_agentkey_agentid','user_id,agent_id');
 try{if(!ah_is_sqlite($db))$db->exec("UPDATE agent_api_keys k JOIN agents a ON a.user_id=k.user_id AND a.name=k.agent_name AND a.detail LIKE CONCAT(k.provider,'|%') SET k.agent_id=a.id WHERE k.agent_id=0");}catch(Exception $e){}
 ah_ddl($db,"CREATE TABLE IF NOT EXISTS agent_reply_log(id INT AUTO_INCREMENT PRIMARY KEY,space_id INT NOT NULL,agent_ref VARCHAR(220) NOT NULL,trigger_msg_id INT NOT NULL,created INT NOT NULL,mentioner_id INT NOT NULL DEFAULT 0,UNIQUE KEY uniq_trigger(space_id,agent_ref,trigger_msg_id),INDEX(space_id,agent_ref,created))");
 ah_add_col($db,'agent_reply_log','mentioner_id','INT NOT NULL DEFAULT 0');
 foreach(['space_id'=>'INT','user_id'=>'INT',
  'joined_at'=>'TIMESTAMP DEFAULT CURRENT_TIMESTAMP'] as $col=>$def)
  ah_add_col($db,'space_members',$col,$def);
 // ---- v2.0.0 Hub accounts ----
 // hub_users.id == shadow users.id (shared id space, no collision
 // with legacy provider rows). username_lc/email_lc unique; email
 // is nullable-unique so OAuth accounts without a usable email and
 // legacy duplicate provider emails never collide.
 ah_ddl($db,"CREATE TABLE IF NOT EXISTS hub_users(id INT PRIMARY KEY,username VARCHAR(32) NOT NULL,username_lc VARCHAR(32) NOT NULL,display_name VARCHAR(120) DEFAULT '',email VARCHAR(190) DEFAULT '',email_lc VARCHAR(190) NULL,pass_hash VARCHAR(255) NULL,plan VARCHAR(20) DEFAULT 'FREE',github_login VARCHAR(120) DEFAULT '',created_at INT DEFAULT 0,updated_at INT DEFAULT 0)");
 foreach(['username'=>"VARCHAR(32) DEFAULT ''",'username_lc'=>"VARCHAR(32) DEFAULT ''",
  'display_name'=>"VARCHAR(120) DEFAULT ''",'email'=>"VARCHAR(190) DEFAULT ''",
  'email_lc'=>'VARCHAR(190) NULL','pass_hash'=>'VARCHAR(255) NULL',
  'plan'=>"VARCHAR(20) DEFAULT 'FREE'",'github_login'=>"VARCHAR(120) DEFAULT ''",
  'created_at'=>'INT DEFAULT 0','updated_at'=>'INT DEFAULT 0'] as $col=>$def)
  ah_add_col($db,'hub_users',$col,$def);
 // v2.0.1 idempotent repair: partial v2.0.0 attempts / legacy
 // rows can leave '' email_lc or duplicate lc values that make the
 // UNIQUE indexes silently fail to create on MySQL. Normalize:
 // empty email -> NULL (nullable-unique), duplicate email keeps the
 // lowest id, duplicate username gets an -id suffix. No merge.
 try{$db->exec("UPDATE hub_users SET email_lc=NULL WHERE email_lc=''");}catch(Exception $e){}
 try{$db->exec("UPDATE hub_users SET username_lc=LOWER(username) WHERE username_lc='' OR username_lc IS NULL");}catch(Exception $e){}
 try{
  $seen=[];$rows=$db->query('SELECT id,username_lc,email_lc FROM hub_users ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
  $seenU=[];$seenE=[];
  foreach($rows as $r){
   $id=(int)$r['id'];$u=strtolower((string)$r['username_lc']);$em=$r['email_lc'];
   if($u===''||isset($seenU[$u])){
    // v2.0.3: suffix candidate itself may already exist; loop
    // until free or the UNIQUE index silently never gets created.
    $baseU=$u!==''?$u:'hub-user';$nu='';
    for($k=0;$k<100;$k++){
     $suf='-'.$id.($k>0?'-'.$k:'');
     $cand=substr($baseU,0,32-strlen($suf)).$suf;
     if(!isset($seenU[$cand])){$nu=$cand;break;}
    }
    if($nu==='')$nu='hub-'.$id.'-'.bin2hex(random_bytes(3));
    $db->prepare('UPDATE hub_users SET username=?,username_lc=? WHERE id=?')->execute([$nu,$nu,$id]);$u=$nu;
   }
   $seenU[$u]=1;
   if($em!==null&&$em!==''){
    if(isset($seenE[$em]))$db->prepare("UPDATE hub_users SET email='',email_lc=NULL WHERE id=?")->execute([$id]);
    else $seenE[$em]=1;
   }
  }
 }catch(Exception $e){}
 ah_add_index($db,'hub_users','uniq_hub_username','username_lc',true);
 ah_add_index($db,'hub_users','uniq_hub_email','email_lc',true);
 ah_ddl($db,'CREATE TABLE IF NOT EXISTS hub_sessions(token_hash VARCHAR(64) PRIMARY KEY,hub_user_id INT NOT NULL,created INT NOT NULL DEFAULT 0,expires INT NOT NULL DEFAULT 0,last_seen INT NOT NULL DEFAULT 0,INDEX(hub_user_id))');
 foreach(['hub_user_id'=>'INT NOT NULL DEFAULT 0','created'=>'INT NOT NULL DEFAULT 0',
  'expires'=>'INT NOT NULL DEFAULT 0','last_seen'=>'INT NOT NULL DEFAULT 0'] as $col=>$def)
  ah_add_col($db,'hub_sessions',$col,$def);
 ah_add_index($db,'hub_sessions','idx_hub_sess_user','hub_user_id');
 // Hub login identities (Google/GitHub OAuth purpose=hub only).
 ah_ddl($db,"CREATE TABLE IF NOT EXISTS hub_identities(provider VARCHAR(20) NOT NULL,provider_sub VARCHAR(190) NOT NULL,hub_user_id INT NOT NULL,email VARCHAR(255) DEFAULT '',username VARCHAR(120) DEFAULT '',created INT NOT NULL DEFAULT 0,PRIMARY KEY(provider,provider_sub),INDEX(hub_user_id))");
 ah_add_index($db,'hub_identities','idx_hub_ident_user','hub_user_id');
 // Provider agent accounts linked into a hub account (multilogin:
 // many rows per hub, any provider, any email).
 ah_ddl($db,"CREATE TABLE IF NOT EXISTS provider_accounts(id INT AUTO_INCREMENT PRIMARY KEY,hub_user_id INT NOT NULL,provider VARCHAR(20) NOT NULL,provider_user_id INT NOT NULL DEFAULT 0,provider_sub VARCHAR(190) NOT NULL,email VARCHAR(255) DEFAULT '',display_name VARCHAR(190) DEFAULT '',subscription VARCHAR(120) DEFAULT '',usage_text VARCHAR(120) DEFAULT '',model VARCHAR(120) DEFAULT '',created INT NOT NULL DEFAULT 0,updated INT NOT NULL DEFAULT 0,UNIQUE KEY uniq_prov_acct(hub_user_id,provider,provider_sub),INDEX(hub_user_id))");
 foreach(['hub_user_id'=>'INT NOT NULL DEFAULT 0','provider'=>"VARCHAR(20) DEFAULT ''",
  'provider_user_id'=>'INT NOT NULL DEFAULT 0','provider_sub'=>"VARCHAR(190) DEFAULT ''",
  'email'=>"VARCHAR(255) DEFAULT ''",'display_name'=>"VARCHAR(190) DEFAULT ''",
  'subscription'=>"VARCHAR(120) DEFAULT ''",'usage_text'=>"VARCHAR(120) DEFAULT ''",
  'model'=>"VARCHAR(120) DEFAULT ''",'created'=>'INT NOT NULL DEFAULT 0',
  'updated'=>'INT NOT NULL DEFAULT 0'] as $col=>$def)
  ah_add_col($db,'provider_accounts',$col,$def);
 ah_add_index($db,'provider_accounts','idx_prov_hub','hub_user_id');
 ah_add_index($db,'provider_accounts','uniq_prov_acct','hub_user_id,provider,provider_sub',true);
 // Purpose/binding columns for the v2 OAuth flows.
 foreach(['purpose'=>"VARCHAR(24) DEFAULT ''",'hub_user_id'=>'INT NOT NULL DEFAULT 0',
  'agent_id'=>'INT NOT NULL DEFAULT 0'] as $col=>$def)
  ah_add_col($db,'handoffs',$col,$def);
 try{ah_ddl($db,'ALTER TABLE auth_pending MODIFY purpose VARCHAR(32)');}catch(Exception $e){}
 foreach(['purpose'=>"VARCHAR(32) DEFAULT ''",'bind_user_id'=>'INT NOT NULL DEFAULT 0',
  'is_app'=>'INT NOT NULL DEFAULT 0','payload_enc'=>'TEXT'] as $col=>$def)
  ah_add_col($db,'oauth_pending',$col,$def);
 // v2.0.9: per-user space read cursor for batch unread badges in
 // sync (one JOIN, no per-space message pull on the client).
 ah_ddl($db,'CREATE TABLE IF NOT EXISTS space_reads(space_id INT NOT NULL,user_id INT NOT NULL,last_read_id INT NOT NULL DEFAULT 0,updated INT NOT NULL DEFAULT 0,PRIMARY KEY(space_id,user_id),INDEX(user_id))');
 foreach(['last_read_id'=>'INT NOT NULL DEFAULT 0','updated'=>'INT NOT NULL DEFAULT 0'] as $col=>$def)
  ah_add_col($db,'space_reads',$col,$def);
 ah_add_index($db,'space_reads','idx_space_reads_user','user_id,space_id');
 ah_add_index($db,'oauth_pending','idx_oauth_pending_exp','expires');
 ah_add_index($db,'hub_identities','idx_hub_ident_email','email');
 // Judge P1 unread baseline: pre-v209 history must not flood the
 // badge. One-time (schema bump) INSERT-IGNORE baseline for every
 // space owner + current member at the then-latest message id;
 // existing cursors are never moved. New joiners/owners get the
 // same baseline at join/sync (ah_space_reads_baseline).
 try{
  $ign=ah_is_sqlite($db)?'INSERT OR IGNORE':'INSERT IGNORE';
  $now=time();
  $db->prepare("$ign INTO space_reads(space_id,user_id,last_read_id,updated) SELECT s.id,s.user_id,COALESCE(MAX(m.id),0),? FROM spaces s LEFT JOIN messages m ON m.space_id=s.id GROUP BY s.id,s.user_id")
     ->execute([$now]);
  $db->prepare("$ign INTO space_reads(space_id,user_id,last_read_id,updated) SELECT sm.space_id,sm.user_id,COALESCE(MAX(m.id),0),? FROM space_members sm LEFT JOIN messages m ON m.space_id=sm.space_id GROUP BY sm.space_id,sm.user_id")
     ->execute([$now]);
 }catch(Exception $e){}
 // Bridge tables belong to ah_ensure so ah_bridge_tables() is a
 // no-op on the hot path after the schema marker.
 ah_ddl($db,"CREATE TABLE IF NOT EXISTS bridge_tokens(id INT AUTO_INCREMENT PRIMARY KEY,user_id INT NOT NULL,provider VARCHAR(20) NOT NULL,agent_name VARCHAR(190) NOT NULL,token_hash VARCHAR(64) NOT NULL,created INT NOT NULL,expires INT NOT NULL,revoked INT NOT NULL DEFAULT 0,last_seen INT NOT NULL DEFAULT 0,agent_id INT NOT NULL DEFAULT 0,UNIQUE KEY uniq_tok(token_hash),INDEX(user_id,provider))");
 ah_ddl($db,"CREATE TABLE IF NOT EXISTS bridge_jobs(id INT AUTO_INCREMENT PRIMARY KEY,space_id INT NOT NULL,owner_id INT NOT NULL,provider VARCHAR(20) NOT NULL,agent_name VARCHAR(190) NOT NULL,trigger_msg_id INT NOT NULL,prompt TEXT NOT NULL,status VARCHAR(16) NOT NULL DEFAULT 'pending',claim_hash VARCHAR(64) DEFAULT '',created INT NOT NULL,expires INT NOT NULL,done INT NOT NULL DEFAULT 0,agent_id INT NOT NULL DEFAULT 0,UNIQUE KEY uniq_job(space_id,provider,agent_name,trigger_msg_id),INDEX(status,owner_id,provider))");
 ah_add_index($db,'messages','idx_messages_space_id','space_id,id');
 ah_add_index($db,'space_members','idx_space_members_user','user_id,space_id');
 foreach(['provider_account_id'=>'INT NOT NULL DEFAULT 0',
  'provider_email'=>"VARCHAR(255) DEFAULT ''"] as $col=>$def)
  ah_add_col($db,'agents',$col,$def);
 ah_add_index($db,'agents','idx_agents_prov_acct','provider_account_id');
 // Multilogin: same provider+agent name under different provider
 // accounts must hold separate API keys -> agent_id joins the PK.
 if(!ah_is_sqlite($db)){
  // v2.0.3: duplicate rows make the PK alter fail silently, then
  // every Save for that agent dies on duplicate-key. Keep newest.
  try{$db->exec('DELETE k1 FROM agent_api_keys k1 JOIN agent_api_keys k2 ON k1.user_id=k2.user_id AND k1.provider=k2.provider AND k1.agent_name=k2.agent_name AND k1.agent_id=k2.agent_id AND (k1.updated<k2.updated OR (k1.updated=k2.updated AND k1.created<k2.created))');}catch(Exception $e){}
  try{$db->exec('ALTER TABLE agent_api_keys DROP PRIMARY KEY, ADD PRIMARY KEY(user_id,provider,agent_name,agent_id)');}
  catch(Exception $e){}
 }
 ah_add_col($db,'bridge_tokens','agent_id','INT NOT NULL DEFAULT 0');
 ah_add_col($db,'bridge_jobs','agent_id','INT NOT NULL DEFAULT 0');
 // v2.0.6 cross-account Space agents: a member/owner adds ONLY
 // their own agent (agent_owner_id = agents.user_id, enforced at
 // write + re-checked at mention time). Legacy owner agents in
 // spaces.detail keep working without a row here.
 ah_ddl($db,"CREATE TABLE IF NOT EXISTS space_agents(space_id INT NOT NULL,agent_id INT NOT NULL,agent_owner_id INT NOT NULL,added_by INT NOT NULL DEFAULT 0,role VARCHAR(80) DEFAULT 'Assistant',created INT NOT NULL DEFAULT 0,PRIMARY KEY(space_id,agent_id),INDEX(space_id),INDEX(agent_owner_id),INDEX(agent_id))");
 foreach(['agent_owner_id'=>'INT NOT NULL DEFAULT 0','added_by'=>'INT NOT NULL DEFAULT 0',
  'role'=>"VARCHAR(80) DEFAULT 'Assistant'",'created'=>'INT NOT NULL DEFAULT 0'] as $col=>$def)
  ah_add_col($db,'space_agents',$col,$def);
 ah_add_index($db,'space_agents','idx_space_agents_owner','agent_owner_id');
 ah_add_index($db,'space_agents','idx_space_agents_agent','agent_id');
 // v2.0.6 upload idempotency: one client_upload_id per user maps
 // to exactly one media row (retry returns it, never a ghost twin).
 ah_ddl($db,"CREATE TABLE IF NOT EXISTS upload_idempotency(user_id INT NOT NULL,client_upload_id VARCHAR(128) NOT NULL,media_id INT NOT NULL DEFAULT 0,fingerprint VARCHAR(64) DEFAULT '',created INT NOT NULL DEFAULT 0,PRIMARY KEY(user_id,client_upload_id))");
 foreach(['media_id'=>'INT NOT NULL DEFAULT 0','fingerprint'=>"VARCHAR(64) DEFAULT ''",
  'created'=>'INT NOT NULL DEFAULT 0'] as $col=>$def)
  ah_add_col($db,'upload_idempotency',$col,$def);
 // v2.0.5: provider agent names are always the provider-agent
 // label (Gemini Agent / Claude Agent / Muse Agent), never the
 // OAuth person's name. Rename linked legacy rows + their API-key
 // agent_name + Space member entries once; provider email stays
 // the multilogin distinguisher. Idempotent.
 try{ah_normalize_provider_agent_names($db);}catch(Exception $e){}
}
// v1.5.5: one client = one user row across providers. Identity is the
// provider-verified email (Google/Claude/GitHub same email = same user).
// Legacy GitHub rows used login@github.local because /user email was
// private; they merge into the verified-email user on GitHub sign-in.
function ah_norm_email($e){return strtolower(trim((string)$e));}
function ah_audit($db,$event,$detail=''){
 try{$db->prepare('INSERT INTO audit_log(created,event,detail) VALUES(?,?,?)')
     ->execute([time(),substr((string)$event,0,64),substr((string)$detail,0,190)]);
 }catch(Exception $e){}
}
function ah_merge_user($db,$from,$into){
 // v2.0.0: identity merge is DISABLED. Legacy provider-owned data
 // is never auto-merged into a hub (or any) account; a merge path
 // is exactly how accounts leaked into each other pre-v2.
 ah_audit($db,'identity_merge_blocked','from='.(int)$from.' into='.(int)$into);
 return false;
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
 try{$db->prepare('INSERT IGNORE INTO space_members(space_id,user_id) SELECT space_id,? FROM space_members WHERE user_id=?')->execute([$into,$from]);
  $db->prepare('DELETE FROM space_members WHERE user_id=?')->execute([$from]);}catch(Exception $e){}
 try{$db->prepare('INSERT IGNORE INTO user_blocks(blocker_id,blocked_id,created) SELECT ?,blocked_id,created FROM user_blocks WHERE blocker_id=? AND blocked_id<>?')->execute([$into,$from,$into]);
  $db->prepare('DELETE FROM user_blocks WHERE blocker_id=? OR blocked_id=?')->execute([$from,$from]);}catch(Exception $e){}
 try{$db->prepare('UPDATE feedback SET user_id=? WHERE user_id=?')->execute([$into,$from]);}catch(Exception $e){}
 // BYOK keys are AAD-bound to the source uid; never carry ciphertext
 // across identities. Source keys die with the merged account.
 try{$db->prepare('DELETE FROM agent_api_keys WHERE user_id=?')->execute([$from]);}catch(Exception $e){}
 try{
  $st=$db->prepare('SELECT plan FROM users WHERE id=?');$st->execute([$from]);$fp=$st->fetchColumn();
  $st=$db->prepare('SELECT plan FROM users WHERE id=?');$st->execute([$into]);$ip=$st->fetchColumn();
  if(($ip===''||$ip==='FREE')&&$fp&&$fp!=='FREE')
   $db->prepare('UPDATE users SET plan=? WHERE id=?')->execute([$fp,$into]);
 }catch(Exception $e){}
 $db->prepare('DELETE FROM users WHERE id=?')->execute([$from]);
}
function ah_resolve_user($db,$email,$provider,$sub,$legacyEmail='',$emailVerified=false){
 // v1.9.8 multilogin (Joe): there is NO global app email identity.
 // Each agent login is its own account: identity is
 // (provider, provider_sub); its email may differ per agent and the
 // same email on another provider is a SEPARATE account. Never
 // merge by email/legacy, never merge duplicate-email rows.
 // Existing identity rows keep their uid, so existing data stays.
 $provider=strtolower(trim((string)$provider));
 $sub=trim((string)$sub);
 $email=$emailVerified?ah_norm_email($email):'';
 if($sub===''){
  if($email==='')throw new Exception('identity');
  $sub='email:'.hash('sha256',$email);
 }
 $st=$db->prepare('SELECT user_id FROM user_identities WHERE provider=? AND provider_sub=?');
 $st->execute([$provider,$sub]);$old=$st->fetchColumn();
 if($old){
  $uid=(int)$old;
  if($email!==''){
   $db->prepare('UPDATE user_identities SET email=? WHERE provider=? AND provider_sub=?')
      ->execute([$email,$provider,$sub]);
   // Live legacy users.email may carry a UNIQUE index owned by
   // another provider row with the same email; never let 1062 fail login.
   try{$db->prepare('UPDATE users SET email=? WHERE id=?')->execute([$email,$uid]);}
   catch(Exception $e){}
  }
  return $uid;
 }
 $synthEmail=function()use($provider,$sub){
  return $provider.':'.substr(hash('sha256',$sub),0,16).'-'.bin2hex(random_bytes(4)).'@'.$provider.'.local';
 };
 $rowEmail=$email!==''?$email:$synthEmail();
 if($email!==''){
  try{$qe=$db->prepare('SELECT id FROM users WHERE LOWER(email)=? LIMIT 1');
   $qe->execute([$email]);if($qe->fetchColumn())$rowEmail=$synthEmail();
  }catch(Exception $e){}
 }
 try{
  $uid=ah_insert_filled($db,'users',['email'=>$rowEmail,'pass_hash'=>$provider.':'.$sub,'plan'=>'FREE']);
 }catch(Exception $e){
  $uid=ah_insert_filled($db,'users',['email'=>$synthEmail(),'pass_hash'=>$provider.':'.$sub,'plan'=>'FREE']);
 }
 try{
  $db->prepare('INSERT INTO user_identities(provider,provider_sub,user_id,email) VALUES(?,?,?,?)')
     ->execute([$provider,$sub,$uid,$email]);
 }catch(Exception $e){
  $st->execute([$provider,$sub]);$winner=$st->fetchColumn();
  if($winner&&(int)$winner!==$uid){
   $db->prepare('DELETE FROM users WHERE id=?')->execute([$uid]);
   return (int)$winner;
  }
  throw $e;
 }
 ah_audit($db,'agent_account_created','user='.$uid.' provider='.$provider);
 return $uid;
}
function ah_b64url($b){return rtrim(strtr(base64_encode($b),'+/','-_'),'=');}
function ah_register_pending($db,$purpose=''){
 // Called on app connect endpoints with client state+PKCE challenge.
 $state=trim($_GET['auth_state']??'');$ch=trim($_GET['code_challenge']??'');
 if($state===''||$ch===''||($_GET['code_challenge_method']??'')!=='S256')return false;
 if(strlen($state)<32||strlen($ch)<32||strlen($ch)>128)return false;
 try{$h=hash('sha256',$state);
  // v1.7.3: github_bind pre-registers bind_user_id/token; connect
  // must preserve it, never reset to an unbound identity login.
  $st=$db->prepare('SELECT code_challenge,expires,consumed,purpose,bind_user_id FROM auth_pending WHERE state_hash=?');$st->execute([$h]);$ex=$st->fetch(PDO::FETCH_ASSOC);
  // v1.7.6 ROOT (Joe video): v1.7.4 left the INSERT behind
  // if(false), so a fresh Google/Claude state was never stored and
  // every callback died at handoff ("Update Agent Hub..."). Rules:
  // live pending = idempotent only for the SAME challenge (bind/TTL
  // untouched, different challenge rejected); expired/consumed row
  // is replaced fresh (state is a 32-byte random secret and the app
  // mints a new one per Sign In); no row = insert.
  if($ex&&(int)$ex['expires']>time()&&!(int)$ex['consumed']){
   if(!hash_equals((string)$ex['code_challenge'],$ch))return false;
   // v2: a pre-registered purpose/bind (oauth_state/provider_bind
   // with hub Bearer) is authoritative; the connect hop may not
   // downgrade purpose=agent to a hub login or vice versa.
   $exPurpose=(string)($ex['purpose']??'');
   if($purpose!==''&&$exPurpose!==''&&$exPurpose!==$purpose)return false;
   if($purpose!==''&&$exPurpose==='')
    $db->prepare('UPDATE auth_pending SET purpose=? WHERE state_hash=?')->execute([$purpose,$h]);
  }else{
   if($ex)$db->prepare('DELETE FROM auth_pending WHERE state_hash=?')->execute([$h]);
   $db->prepare('INSERT INTO auth_pending(state_hash,code_challenge,expires,consumed,purpose) VALUES(?,?,?,0,?)')
    ->execute([$h,$ch,time()+600,$purpose]);
  }
 }catch(Exception $e){return false;}
 $_SESSION['app_auth_state']=$state;$_SESSION['app_flavor']=(($_GET['flavor']??'')==='bridge')?'bridge':'api';
 return true;
}
function ah_handoff_redirect($db,$uid,$email,$name,$provider,$subscription='',$usage='',$model='',$githubLogin='',$opts=[]){
 // v2.0.2: code+state only (NO token= param: APK rejects it as
 // legacy fixation, which made every OAuth return 'expired'),
 // code one-time TTL 300s bound to the PKCE
 // challenge registered at connect. No pending = no app handoff.
 // v2.0.0 opts: purpose=hub|agent, hub_username, agent_id,
 // direct_token (hub session token, ONLY used when the app did not
 // register a PKCE pending: deep link then carries token= directly
 // per the v2 contract; PKCE flow is preferred and carries
 // token=<one-time code> + state, exchanged via api exchange).
 // v2.0.6 guard: google.php hub call once passed $opts one slot
 // early (into $githubLogin), so purpose/direct_token were lost
 // and Add Account returned to a black/legacy form. Any shifted
 // array opts is recovered here; callers are fixed too.
 if(is_array($githubLogin)&&empty($opts)){$opts=$githubLogin;$githubLogin='';}
 if(!is_array($opts))$opts=[];
 $githubLogin=is_scalar($githubLogin)?(string)$githubLogin:'';
 $subscription=is_scalar($subscription)?(string)$subscription:'';
 $usage=is_scalar($usage)?(string)$usage:'';
 $model=is_scalar($model)?(string)$model:'';
 $purpose=(string)($opts['purpose']??'');
 // v2.0.5: a provider-agent handoff always carries the
 // provider-agent label as name, never the OAuth person's name
 // (the client stores it as the agent name). Hub handoffs keep
 // the hub display name; email stays the multilogin distinguisher.
 if($purpose!=='hub'){
  $agentLabel=ah_provider_agent_label($provider);
  if($agentLabel!=='')$name=$agentLabel;
 }
 $hubUsername=(string)($opts['hub_username']??'');
 $state=$_SESSION['app_auth_state']??'';
 unset($_SESSION['app_auth_state']);
 $challenge='';$fail='AUTH-NOSTATE';
 if($state!==''){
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
 $scheme=(($_SESSION['app_flavor']??'')==='bridge')?'agenthubbridge':'agenthub';unset($_SESSION['app_flavor']);
 if($challenge===''){
  if($purpose==='hub'&&!empty($opts['direct_token'])){
   header('Location: '.$scheme.'://login?token='.urlencode((string)$opts['direct_token'])
    .'&purpose=hub&hub_username='.urlencode($hubUsername)
    .'&provider='.urlencode($provider));
   exit;
  }
  // No valid pending = no token deep link (session fixation).
  http_response_code(410);
  ah_app_error_page('Sign-in expired. Return to Agent Hub and sign in again.',$fail);
 }
 $t=bin2hex(random_bytes(32));
 $hubUid=$purpose==='hub'?(int)$uid:(int)($opts['hub_user_id']??0);
 try{
  $db->prepare('INSERT INTO handoffs(token_hash,user_id,email,name,expires,provider,subscription,usage_text,model,code_challenge,github_login,purpose,hub_user_id,agent_id) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
    ->execute([hash('sha256',$t),(int)$uid,$email,$name,time()+300,$provider,$subscription,$usage,$model,$challenge,$githubLogin,$purpose,$hubUid,(int)($opts['agent_id']??0)]);
 }catch(Exception $e){
  // v2.0.3: purpose columns missing (stale schema marker) used to
  // fall back to a legacy handoff the v2 app rejects as expired.
  // Self-heal once and retry; only legacy purpose may fall back.
  try{if(!ah_schema_ready())ah_ensure($db);
   $db->prepare('INSERT INTO handoffs(token_hash,user_id,email,name,expires,provider,subscription,usage_text,model,code_challenge,github_login,purpose,hub_user_id,agent_id) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
    ->execute([hash('sha256',$t),(int)$uid,$email,$name,time()+300,$provider,$subscription,$usage,$model,$challenge,$githubLogin,$purpose,$hubUid,(int)($opts['agent_id']??0)]);
  }catch(Exception $e2){
   if($purpose!=='')ah_app_error_page('Sign-in could not complete.','AUTH-SCHEMA');
   $db->prepare('INSERT INTO handoffs(token_hash,user_id,email,name,expires,provider,subscription,usage_text,model,code_challenge,github_login) VALUES(?,?,?,?,?,?,?,?,?,?,?)')
     ->execute([hash('sha256',$t),(int)$uid,$email,$name,time()+300,$provider,$subscription,$usage,$model,$challenge,$githubLogin]);
  }
 }
 $q='code='.$t.'&state='.urlencode($state).'&provider='.urlencode($provider);
 if($purpose!=='')$q.='&purpose='.urlencode($purpose);
 if($hubUsername!=='')$q.='&hub_username='.urlencode($hubUsername);
 header('Location: '.$scheme.'://login?'.$q);
 exit;
}
// v2.0.9 Claude P0: PKCE verifier + OIDC nonce must survive a lost
// PHP session cookie across the provider hop. They persist in
// oauth_pending, AES-256-GCM encrypted (key from server config,
// AAD bound to provider+state hash), one-time via claim/take.
function ah_oauth_payload_key(){
 foreach(['config','cfg','c'] as $g){
  $cfg=$GLOBALS[$g]??null;
  if(!is_array($cfg))continue;
  foreach(['agent_key_encryption_key','claude_secret','github_secret','google_secret','db_pass'] as $k){
   $v=trim((string)($cfg[$k]??''));
   if(strlen($v)>=16)return hash('sha256','agenthub-oauth-payload-v1|'.$v,true);
  }
 }
 return null;
}
function ah_oauth_payload_enc($provider,$stateHash,$payload){
 if(!is_array($payload)||!$payload)return '';
 $key=ah_oauth_payload_key();if($key===null)return '';
 $iv=random_bytes(12);$tag='';
 $ct=openssl_encrypt(json_encode($payload),'aes-256-gcm',$key,
  OPENSSL_RAW_DATA,$iv,$tag,$provider.'|'.$stateHash,16);
 return $ct===false?'':base64_encode($iv.$tag.$ct);
}
function ah_oauth_payload_dec($provider,$stateHash,$enc){
 $key=ah_oauth_payload_key();
 $raw=base64_decode((string)$enc,true);
 if($key===null||$raw===false||strlen($raw)<29)return [];
 $pt=openssl_decrypt(substr($raw,28),'aes-256-gcm',$key,
  OPENSSL_RAW_DATA,substr($raw,0,12),substr($raw,12,16),
  $provider.'|'.$stateHash);
 $out=$pt===false?null:json_decode($pt,true);
 return is_array($out)?$out:[];
}
function ah_oauth_payload_restore($provider,$stateHash,$row){
 $payload=ah_oauth_payload_dec($provider,$stateHash,$row['payload_enc']??'');
 $_SESSION['oauth_claimed_state']=(string)($payload['state']??'');
 if(!empty($payload['verifier']))$_SESSION['claude_verifier']=(string)$payload['verifier'];
 if(!empty($payload['nonce']))$_SESSION['claude_nonce']=(string)$payload['nonce'];
 // v2.1.1 P0 one-time secret hygiene: never leave raw verifier or
 // nonce in $_SESSION['oauth_payload'] where session_write_close()
 // would persist them to disk after claude_nonce/verifier are unset.
 $safePayload=$payload;unset($safePayload['verifier'],$safePayload['nonce']);
 $_SESSION['oauth_payload']=$safePayload;
 return $payload;
}
function ah_oauth_pending_save($db,$provider,$oauthState,$purpose='',$bindUid=0,$isApp=null,$payload=null){
 $app=$_SESSION['app_auth_state']??'';
 // Judge P1: save failure is TERMINAL. Returns false and callers
 // must error-page instead of redirecting to the provider with a
 // state the callback cannot verify/bind/restore (Claude verifier
 // +nonce, purpose, bind uid all live only in this row once the
 // session cookie is lost). No degraded insert without purpose/
 // bind/payload columns: that row would silently unbind the flow.
 if(!$db||$oauthState==='')return false;
 if($isApp===null)$isApp=($app!==''||!empty($_SESSION['app_handoff']))?1:0;
 $h=hash('sha256',$provider.'|'.$oauthState);
 $enc=ah_oauth_payload_enc($provider,$h,is_array($payload)?$payload:[]);
 if(is_array($payload)&&$payload&&$enc==='')return false;
 $ins=function()use($db,$h,$provider,$app,$purpose,$bindUid,$isApp,$enc){
  $db->prepare('DELETE FROM oauth_pending WHERE state_hash=?')->execute([$h]);
  $db->prepare("INSERT INTO oauth_pending(state_hash,provider,app_state,expires,status,outcome,purpose,bind_user_id,is_app,payload_enc) VALUES(?,?,?,?,'pending','',?,?,?,?)")
  ->execute([$h,$provider,$app,time()+600,$purpose,(int)$bindUid,(int)$isApp,$enc]);
 };
 try{$ins();
  if(mt_rand(1,32)===1){
   $cut=time()-3600;
   foreach(['oauth_pending','auth_pending','handoffs'] as $pt)
    try{$db->prepare("DELETE FROM $pt WHERE expires<?")->execute([$cut]);}catch(Exception $ep){}
  }
  return true;
 }catch(Exception $e){
  // DDL gate (P2): full self-heal only while schema marker absent;
  // a ready schema failing here is a real DB fault, not a hot DDL.
  if(ah_schema_ready())return false;
  try{ah_ensure($db);$ins();return true;}
  catch(Exception $e2){return false;}
 }
}
function ah_oauth_pending_row($db,$provider,$oauthState){
 // Column-tolerant read: a live table missing purpose/bind/is_app
 // (stale marker) must not make every callback look stateless.
 $h=hash('sha256',$provider.'|'.$oauthState);
 try{$st=$db->prepare('SELECT app_state,status,outcome,expires,purpose,bind_user_id,is_app,payload_enc FROM oauth_pending WHERE state_hash=?');
  $st->execute([$h]);$r=$st->fetch(PDO::FETCH_ASSOC);if($r)return $r;
 }catch(Exception $e){
  try{if(!ah_schema_ready())ah_ensure($db);
   $st=$db->prepare('SELECT app_state,status,outcome,expires,purpose,bind_user_id,is_app,payload_enc FROM oauth_pending WHERE state_hash=?');
   $st->execute([$h]);$r=$st->fetch(PDO::FETCH_ASSOC);if($r)return $r;
  }catch(Exception $e2){}
  try{$st=$db->prepare('SELECT app_state,status,outcome,expires FROM oauth_pending WHERE state_hash=?');
   $st->execute([$h]);$r=$st->fetch(PDO::FETCH_ASSOC);
   if($r){$r['purpose']='';$r['bind_user_id']=0;$r['is_app']=0;$r['payload_enc']='';return $r;}
  }catch(Exception $e3){}
 }
 return null;
}
function ah_oauth_pending_take($db,$provider,$oauthState){
 // Returns app auth_state (and restores it into session for
 // ah_handoff_redirect) or '' for a plain web flow. One-time.
 // v2.0.3: also sets oauth_is_app/oauth_state_valid in session:
 // '' app_state no longer means "not app / invalid state".
 $_SESSION['oauth_is_app']=0;$_SESSION['oauth_state_valid']=0;
 if($oauthState==='')return '';
 try{
  $row=ah_oauth_pending_row($db,$provider,$oauthState);
  if(!$row||(int)$row['expires']<=time())return '';
  $h=hash('sha256',$provider.'|'.$oauthState);
  $app=(string)($row['app_state']??'');
  $db->prepare('DELETE FROM oauth_pending WHERE state_hash=?')->execute([$h]);
  if($app!=='')$_SESSION['app_auth_state']=$app;
  $_SESSION['oauth_purpose']=(string)($row['purpose']??'');
  $_SESSION['oauth_bind_uid']=(int)($row['bind_user_id']??0);
  $_SESSION['oauth_is_app']=(int)($row['is_app']??0);
  $_SESSION['oauth_state_valid']=1;
  ah_oauth_payload_restore($provider,$h,$row);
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
 $_SESSION['oauth_is_app']=0;$_SESSION['oauth_state_valid']=0;
 if(!is_string($oauthState)||$oauthState==='')return ['missing','','',0,0];
 $h=hash('sha256',$provider.'|'.$oauthState);
 $r=ah_oauth_pending_row($db,$provider,$oauthState);
 if(!$r)return ['missing','','',0,0];
 $isApp=(int)($r['is_app']??0);
 if((int)$r['expires']<=time()&&($r['outcome']??'')!=='completed'){
  // Expired is terminal: stamp it so no later hit can claim it,
  // and callers must not fall back to a surviving session state.
  try{$db->prepare("UPDATE oauth_pending SET status='failed',outcome='failed',payload_enc='' WHERE state_hash=? AND status='pending'")
       ->execute([$h]);}
  catch(Exception $e){try{$db->prepare("UPDATE oauth_pending SET status='failed',outcome='failed' WHERE state_hash=? AND status='pending'")->execute([$h]);}catch(Exception $e2){}}
  return ['expired','',(string)($r['purpose']??''),(int)($r['bind_user_id']??0),$isApp];
 }
 if(($r['status']??'pending')!=='pending')
  return [($r['outcome']??'')==='completed'?'completed':'failed',$r['app_state'],
          (string)($r['purpose']??''),(int)($r['bind_user_id']??0),$isApp];
 try{$up=$db->prepare("UPDATE oauth_pending SET status='taken',payload_enc='' WHERE state_hash=? AND status='pending'");
  $up->execute([$h]);
 }catch(Exception $e){
  $up=$db->prepare("UPDATE oauth_pending SET status='taken' WHERE state_hash=? AND status='pending'");
  $up->execute([$h]);
 }
 if($up->rowCount()!==1){
  $r=ah_oauth_pending_row($db,$provider,$oauthState)?:[];
  return [(($r['outcome']??'')==='completed')?'completed':'failed',$r['app_state']??'',
          (string)($r['purpose']??''),(int)($r['bind_user_id']??0),(int)($r['is_app']??0)];
 }
 if(($r['app_state']??'')!=='')$_SESSION['app_auth_state']=$r['app_state'];
 $_SESSION['oauth_purpose']=(string)($r['purpose']??'');
 $_SESSION['oauth_bind_uid']=(int)($r['bind_user_id']??0);
 $_SESSION['oauth_is_app']=$isApp;$_SESSION['oauth_state_valid']=1;
 ah_oauth_payload_restore($provider,$h,$r);
 return ['claimed',$r['app_state'],(string)($r['purpose']??''),(int)($r['bind_user_id']??0),$isApp];
}
function ah_oauth_pending_finish($db,$provider,$oauthState,$outcome){
 try{$db->prepare('UPDATE oauth_pending SET outcome=? WHERE state_hash=?')
  ->execute([$outcome,hash('sha256',$provider.'|'.$oauthState)]);}catch(Exception $e){}
}
// Judge P1: bind guard. Returns linked hub id (0 = unlinked).
// An identity linked to ANOTHER Hub must never move/duplicate its
// token into the binding Hub: caller checks BEFORE ah_gh_store,
// revokes the just-issued token, and error-pages. Orphan identity
// (hub row gone) is dropped so it can link fresh, like hub resolve.
function ah_gh_identity_linked_to($db,$sub){
 $sub=trim((string)$sub);if($sub==='')return -1;
 try{
  $q=$db->prepare("SELECT hub_user_id FROM hub_identities WHERE provider='github' AND provider_sub=?");
  $q->execute([$sub]);$linked=(int)$q->fetchColumn();
  if($linked>0&&!ah_hub_by_id($db,$linked)){
   $db->prepare("DELETE FROM hub_identities WHERE provider='github' AND provider_sub=? AND hub_user_id=?")
      ->execute([$sub,$linked]);
   return 0;
  }
  return $linked;
 }catch(Exception $e){return -1;}
}
function ah_gh_link_identity($db,$sub,$hubId,$email,$emailVerified,$disp){
 if(trim((string)$sub)===''||(int)$hubId<=0)return;
 try{
  $linked=ah_gh_identity_linked_to($db,$sub);
  if($linked===0)
   ah_insert_filled($db,'hub_identities',['provider'=>'github',
    'provider_sub'=>(string)$sub,'hub_user_id'=>(int)$hubId,
    'email'=>$emailVerified?$email:'','username'=>$disp,'created'=>time()]);
  elseif($linked===(int)$hubId)
   $db->prepare("UPDATE hub_identities SET email=?,username=? WHERE provider='github' AND provider_sub=?")
      ->execute([$emailVerified?$email:'',$disp,(string)$sub]);
 }catch(Exception $e){}
}
// Judge P1 unread: baseline + bounded scan. Missing cursor =
// baseline at current latest (never whole history); unread count
// scans only id>cursor via messages(space_id,id), capped per space.
function ah_space_reads_baseline($db,$uid,$sids){
 $sids=array_values(array_unique(array_filter(array_map('intval',(array)$sids))));
 if(!$sids||(int)$uid<=0)return;
 $ph=implode(',',array_fill(0,count($sids),'?'));
 try{
  $q=$db->prepare("SELECT space_id FROM space_reads WHERE user_id=? AND space_id IN ($ph)");
  $q->execute(array_merge([(int)$uid],$sids));
  $have=[];foreach($q->fetchAll(PDO::FETCH_COLUMN) as $x)$have[(int)$x]=1;
  $missing=array_values(array_filter($sids,function($x)use($have){return empty($have[$x]);}));
  if(!$missing)return;
  $mph=implode(',',array_fill(0,count($missing),'?'));
  $latest=[];
  $q=$db->prepare("SELECT space_id,MAX(id) latest_id FROM messages WHERE space_id IN ($mph) GROUP BY space_id");
  $q->execute($missing);
  foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r)$latest[(int)$r['space_id']]=(int)$r['latest_id'];
  $ign=ah_is_sqlite($db)?'INSERT OR IGNORE':'INSERT IGNORE';
  $ins=$db->prepare("$ign INTO space_reads(space_id,user_id,last_read_id,updated) VALUES(?,?,?,?)");
  foreach($missing as $sid)$ins->execute([$sid,(int)$uid,$latest[$sid]??0,time()]);
 }catch(Exception $e){}
}
function ah_unread_map($db,$uid,$sids,$senderLabel){
 $out=[];$sids=array_values(array_unique(array_filter(array_map('intval',(array)$sids))));
 foreach($sids as $sid)$out[$sid]=['latest_msg_id'=>0,'unread'=>0];
 if(!$sids)return $out;
 $ph=implode(',',array_fill(0,count($sids),'?'));
 try{
  $q=$db->prepare("SELECT space_id,MAX(id) latest_id FROM messages WHERE space_id IN ($ph) GROUP BY space_id");
  $q->execute($sids);
  foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r)
   $out[(int)$r['space_id']]['latest_msg_id']=(int)$r['latest_id'];
  $reads=[];
  if((int)$uid>0){
   $q=$db->prepare("SELECT space_id,last_read_id FROM space_reads WHERE user_id=? AND space_id IN ($ph)");
   $q->execute(array_merge([(int)$uid],$sids));
   foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r)$reads[(int)$r['space_id']]=(int)$r['last_read_id'];
   $missing=[];
   foreach($sids as $sid)if(!array_key_exists($sid,$reads))$missing[]=$sid;
   if($missing){
    $ign=ah_is_sqlite($db)?'INSERT OR IGNORE':'INSERT IGNORE';
    $ins=$db->prepare("$ign INTO space_reads(space_id,user_id,last_read_id,updated) VALUES(?,?,?,?)");
    $now=time();
    foreach($missing as $sid){
     $baseId=$out[$sid]['latest_msg_id'];
     $ins->execute([$sid,(int)$uid,$baseId,$now]);
     $reads[$sid]=$baseId;
    }
   }
  }
  // Only spaces with something newer than the cursor are scanned,
  // and each scan stops at the badge cap (999) via LIMIT.
  $cnt=$db->prepare("SELECT COUNT(*) FROM (SELECT 1 FROM messages WHERE space_id=? AND id>? AND COALESCE(NULLIF(sender,''),'')<>? LIMIT 999) t");
  foreach($sids as $sid){
   $cursor=$reads[$sid]??$out[$sid]['latest_msg_id'];
   if($out[$sid]['latest_msg_id']<=$cursor)continue;
   $cnt->execute([$sid,$cursor,(string)$senderLabel]);
   $out[$sid]['unread']=(int)$cnt->fetchColumn();
  }
 }catch(Exception $e){}
 return $out;
}
function ah_app_error_page($msg,$stage='',$code=400){
 // Fail closed inside the app flow: never fall through to the web
 // tester index (dummy agents). Plain landing, back to the app.
 // v2.0.9: honest status (4xx client/flow, 502 provider) -- an
 // OAuth failure must never surface as a bare HTTP 500 page.
 if(!headers_sent())http_response_code((int)$code>=400&&(int)$code<600?(int)$code:400);
 // CSP fix: this is the only HTML a PHP entry point emits, and it
 // uses inline style attributes. Entry points start with the
 // deny-all API CSP, so swap in the HTML CSP here; .htaccess no
 // longer overwrites PHP CSP (it only covers static .html).
 ah_security_headers(true);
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
function ah_rate_hit($db,$key,$limit,$window=60){
 $win=intdiv(time(),max(1,(int)$window));
 try{
  if(mt_rand(1,64)===1){
   try{$db->prepare('DELETE FROM rate_limits WHERE win<?')->execute([$win-1500]);}catch(Exception $ep){}
  }
  // Perf: one upsert round-trip (was INSERT-fail + UPDATE + SELECT
  // = 3 queries + exception on every hot request). Same fixed
  // window, same fail-closed contract.
  if(ah_is_sqlite($db)){
   $st=$db->prepare('INSERT INTO rate_limits(k,c,win) VALUES(?,1,?) ON CONFLICT(k) DO UPDATE SET c=CASE WHEN win=excluded.win THEN c+1 ELSE 1 END,win=excluded.win RETURNING c');
   $st->execute([$key,$win]);
   return (int)$st->fetchColumn()<=$limit;
  }
  // Qwen ronde2: LAST_INSERT_ID(1) in VALUES makes fresh insert set
  // the count too; ODKU sets it on update. Branch-independent, so
  // rowCount semantics (affected vs found rows) cannot fail-open.
  // k is PRIMARY KEY (DDL above), so ODKU always triggers on dup.
  $st=$db->prepare('INSERT INTO rate_limits(k,c,win) VALUES(?,LAST_INSERT_ID(1),?) ON DUPLICATE KEY UPDATE c=LAST_INSERT_ID(CASE WHEN win=VALUES(win) THEN c+1 ELSE 1 END),win=VALUES(win)');
  $st->execute([$key,$win]);
  return (int)$db->lastInsertId()<=$limit;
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
// v2.0.8 merged (Qwen4 design, Omega-corrected): rl_events true
// sliding window, ALL-OR-NOTHING across buckets. Every check in a
// batch is inserted first (one batch id), then counted; if any
// bucket is over its limit the whole batch is deleted and nothing
// is consumed -- a rejected attempt burns no counter in any
// bucket. Race-safe against bypass: concurrent batches both count
// each other, so at the exact boundary one (or both) reject and
// roll back; accepted events in any window never exceed the limit.
// Fail-closed on any DB error.
function ah_rl_events_table($db){
 ah_ddl($db,'CREATE TABLE IF NOT EXISTS rl_events(id INT AUTO_INCREMENT PRIMARY KEY,k VARCHAR(64) NOT NULL,ts INT NOT NULL,batch VARCHAR(32) NOT NULL DEFAULT \'\',INDEX(k,ts),INDEX(batch))');
}
function ah_rl_sliding_all($db,$checks){
 // $checks: list of [bucket, limit, uid, windowSeconds]
 $now=time();$rows=[];
 foreach((array)$checks as $c){
  if((int)($c[2]??0)<=0)return false;
  $window=max(1,(int)$c[3]);
  $rows[]=[hash('sha256',$c[0].'_slide'.$window.'|u'.(int)$c[2]),(int)$c[1],$window];
 }
 if(!$rows)return true;
 $batch=bin2hex(random_bytes(8));
 // No DDL on the hot path (ah_ensure creates rl_events at deploy
 // schema bump); only if the table is somehow missing do we
 // create it and retry the whole batch once.
 for($attempt=0;$attempt<2;$attempt++){
 try{
  if(mt_rand(1,64)===1){
   try{$db->prepare('DELETE FROM rl_events WHERE ts<=?')->execute([$now-86400]);}catch(Exception $ep){}
  }
  foreach($rows as $r)
   $db->prepare('DELETE FROM rl_events WHERE k=? AND ts<=?')->execute([$r[0],$now-$r[2]]);
  $ins=$db->prepare('INSERT INTO rl_events(k,ts,batch) VALUES(?,?,?)');
  foreach($rows as $r)$ins->execute([$r[0],$now,$batch]);
  foreach($rows as $r){
   $st=$db->prepare('SELECT COUNT(*) FROM rl_events WHERE k=? AND ts>?');
   $st->execute([$r[0],$now-$r[2]]);
   if((int)$st->fetchColumn()>$r[1]){
    $db->prepare('DELETE FROM rl_events WHERE batch=?')->execute([$batch]);
    return false;
   }
  }
  return true;
 }catch(Exception $e){
  try{$db->prepare('DELETE FROM rl_events WHERE batch=?')->execute([$batch]);}catch(Exception $e2){}
  if($attempt===0){try{ah_rl_events_table($db);continue;}catch(Exception $e3){}}
  return false;
 }
 }
 return false;
}
// CSRF guard for cookie-auth state changes: modern browsers send
// Sec-Fetch-Site; reject explicit cross-site. Native Bearer unaffected.
// v2.1.1 Brief15 addendum (Qwen): security headers for every PHP
// entry point. API/JSON gets a deny-all CSP; HTML error/landing
// pages keep inline style/script only. HSTS includeSubDomains:
// apex+www already HTTPS-only (Cloudflare Full), no http-only
// subdomain is in use. Sent only over HTTPS so local http tests
// and first-hit http are not pinned.
function ah_security_headers($html=false){
 if(headers_sent())return;
 header("Content-Security-Policy: ".($html
  ?"default-src 'self'; script-src 'unsafe-inline'; style-src 'unsafe-inline'; img-src 'self' data:; frame-ancestors 'none'; base-uri 'self'; form-action 'self'"
  :"default-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'"));
 header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=(), interest-cohort=()');
 header('Referrer-Policy: no-referrer');
 header('X-Content-Type-Options: nosniff');
 header('X-Frame-Options: DENY');
 $https=(!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off')
  ||strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO']??''))==='https';
 if($https)header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}
function ah_cross_site(){
 $v=strtolower($_SERVER['HTTP_SEC_FETCH_SITE']??'');
 if($v==='cross-site')return true;
 $o=trim($_SERVER['HTTP_ORIGIN']??'');
 if($o!==''){
  $host=strtolower((string)parse_url($o,PHP_URL_HOST));
  if($host!==''&&$host!=='agent-hub.biz.id'&&$host!=='www.agent-hub.biz.id')
   return true;
 }
 return false;
}

function ah_pending_bind($db,$appState){
 if($appState==='')return null;
 try{$st=$db->prepare('SELECT bind_user_id,bind_token_hash,purpose FROM auth_pending WHERE state_hash=? AND expires>?');
  $st->execute([hash('sha256',$appState),time()]);$r=$st->fetch(PDO::FETCH_ASSOC);
  return $r?:null;}catch(Exception $e){return null;}
}

// ---- v1.8.0 P0 helpers: blocks, quota, GitHub revoke queue ----
function ah_ensure_safety($db){
 try{
  ah_hot_ddl($db,'CREATE TABLE IF NOT EXISTS user_blocks(blocker_id INT NOT NULL,blocked_id INT NOT NULL,created INT,PRIMARY KEY(blocker_id,blocked_id),INDEX(blocked_id))');
  ah_hot_ddl($db,"CREATE TABLE IF NOT EXISTS reports(id INT AUTO_INCREMENT PRIMARY KEY,reporter_id INT,target_user_id INT DEFAULT 0,table_name VARCHAR(20),record_id INT,reason VARCHAR(500),status VARCHAR(20) DEFAULT 'open',created INT,INDEX(status))");
  ah_hot_ddl($db,"CREATE TABLE IF NOT EXISTS feedback(id INT AUTO_INCREMENT PRIMARY KEY,user_id INT,email VARCHAR(255),category VARCHAR(20),message TEXT,app_version VARCHAR(20) DEFAULT '',status VARCHAR(20) DEFAULT 'new',created_at INT,INDEX(status))");
  ah_hot_ddl($db,'CREATE TABLE IF NOT EXISTS github_revoke_queue(id INT AUTO_INCREMENT PRIMARY KEY,gh_login VARCHAR(120),token_enc TEXT,created INT,attempts INT DEFAULT 0)');
 }catch(Exception $e){}
}
function ah_blocked_between($db,$a,$b){
 $a=(int)$a;$b=(int)$b;if($a<=0||$b<=0||$a===$b)return false;
 // v2.0.9 perf: one blocked-set load per user per request; every
 // row/space/agent check reuses it instead of a query per check.
 return in_array($b,ah_blocked_ids($db,$a),true);
}
function ah_blocked_cache_clear($uid=null){
 // Static cache lives in ah_blocked_ids via a global registry so
 // block/unblock in the same request invalidates it.
 if($uid===null)$GLOBALS['ah_blocked_cache']=[];
 else unset($GLOBALS['ah_blocked_cache'][(int)$uid]);
}
function ah_blocked_ids($db,$uid){
 $cache=&$GLOBALS['ah_blocked_cache'];
 if(!is_array($cache))$cache=[];
 $uid=(int)$uid;
 if(isset($cache[$uid]))return $cache[$uid];
 ah_ensure_safety($db);$out=[];
 try{$st=$db->prepare('SELECT blocked_id FROM user_blocks WHERE blocker_id=? UNION SELECT blocker_id FROM user_blocks WHERE blocked_id=?');
  $st->execute([(int)$uid,(int)$uid]);
  foreach($st->fetchAll(PDO::FETCH_COLUMN) as $x)$out[]=(int)$x;
 }catch(Exception $e){}
 return $cache[$uid]=array_values(array_unique($out));
}
// Central storage quota: own folder + media files referenced from
// merged folders, unique paths. 200MB + 500 files per user.
function ah_storage_usage($db,$uid){
 $uid=(int)$uid;$paths=[];
 $dir=__DIR__.'/storage/'.$uid;
 if(is_dir($dir))foreach(glob($dir.'/*')?:[] as $f)if(is_file($f))$paths[realpath($f)?:$f]=filesize($f);
 try{$st=$db->prepare('SELECT detail FROM media WHERE user_id=?');$st->execute([$uid]);
  foreach($st->fetchAll(PDO::FETCH_COLUMN) as $d){
   $rel=explode('|',trim((string)$d))[0];
   if(strpos($rel,'https://agent-hub.biz.id/storage/')===0)$rel=substr($rel,strlen('https://agent-hub.biz.id/'));
   if(preg_match('#^storage/\d+/[A-Za-z0-9._-]+$#',$rel)){
    $f=__DIR__.'/'.$rel;
    if(is_file($f))$paths[realpath($f)?:$f]=filesize($f);
   }
  }}catch(Exception $e){}
 return [array_sum($paths),count($paths)];
}
function ah_quota_ok($db,$uid,$addBytes=0,$addFiles=0){
 [$used,$cnt]=ah_storage_usage($db,$uid);
 return $cnt+(int)$addFiles<=500&&$used+(int)$addBytes<=200*1024*1024;
}
function ah_gh_key2($secret){return hash('sha256','agenthub-gh-v1|'.$secret,true);}
function ah_gh_revoke_raw($clientId,$secret,$token){
 if($token===''||$secret==='')return false;
 $ch=curl_init('https://api.github.com/applications/'.$clientId.'/token');
 ah_curl_setopt_array($ch,[CURLOPT_CUSTOMREQUEST=>'DELETE',CURLOPT_RETURNTRANSFER=>1,
  CURLOPT_USERPWD=>$clientId.':'.$secret,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>10,
  CURLOPT_HTTPHEADER=>['Accept: application/vnd.github+json','User-Agent: Agent-Hub','Content-Type: application/json'],
  CURLOPT_POSTFIELDS=>json_encode(['access_token'=>$token])]);
 curl_exec($ch);$code=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
 return $code===204||$code===404;
}
function ah_gh_queue_revoke($db,$login,$tokenEnc){
 ah_ensure_safety($db);
 try{$db->prepare('INSERT INTO github_revoke_queue(gh_login,token_enc,created) VALUES(?,?,?)')
  ->execute([substr((string)$login,0,120),(string)$tokenEnc,time()]);}catch(Exception $e){}
}
function ah_gh_process_queue($db,$cfg){
 $secret=$cfg['github_secret']??'';if($secret==='')return;
 ah_ensure_safety($db);
 try{$rows=$db->query('SELECT id,token_enc FROM github_revoke_queue ORDER BY id ASC LIMIT 5')->fetchAll(PDO::FETCH_ASSOC);}catch(Exception $e){return;}
 foreach($rows as $r){
  $raw=base64_decode($r['token_enc']??'',true);$tok='';
  if($raw!==false&&strlen($raw)>=29){
   $pt=openssl_decrypt(substr($raw,28),'aes-256-gcm',ah_gh_key2($secret),OPENSSL_RAW_DATA,substr($raw,0,12),substr($raw,12,16));
   $tok=$pt===false?'':$pt;
  }
  if($tok!==''&&ah_gh_revoke_raw('Ov23lijFnd4RSFoMQoTT',$secret,$tok))
   $db->prepare('DELETE FROM github_revoke_queue WHERE id=?')->execute([(int)$r['id']]);
  else $db->prepare('UPDATE github_revoke_queue SET attempts=attempts+1 WHERE id=?')->execute([(int)$r['id']]);
 }
}
// Best-effort revoke of a user's stored GitHub token. Failure queues
// the encrypted token (no user link) instead of blocking the caller.
function ah_gh_revoke_user($db,$cfg,$uid){
 $secret=$cfg['github_secret']??'';
 try{$st=$db->prepare('SELECT gh_login,token_enc FROM github_tokens WHERE user_id=?');
  $st->execute([(int)$uid]);$r=$st->fetch(PDO::FETCH_ASSOC);}catch(Exception $e){$r=null;}
 if(!$r)return 'none';
 $raw=base64_decode($r['token_enc']??'',true);$tok='';
 if($raw!==false&&strlen($raw)>=29&&$secret!==''){
  $pt=openssl_decrypt(substr($raw,28),'aes-256-gcm',ah_gh_key2($secret),OPENSSL_RAW_DATA,substr($raw,0,12),substr($raw,12,16));
  $tok=$pt===false?'':$pt;
 }
 if($tok!==''&&ah_gh_revoke_raw('Ov23lijFnd4RSFoMQoTT',$secret,$tok))return 'revoked';
 ah_gh_queue_revoke($db,$r['gh_login']??'',$r['token_enc']??'');
 return 'pending';
}

// ================= v2.0.0 Hub accounts =================
function ah_hub_reserved($u){
 return in_array(strtolower((string)$u),
  ['admin','administrator','agenthub','agent-hub','support','system',
   'root','api','hub','login','signup','settings','discover','me',
   'null','undefined','official','moderator','staff','owner'],true);
}
function ah_hub_valid_username($u){
 return is_string($u)&&preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{2,31}$/',$u)
  &&!preg_match('/\.\./',$u)&&!ah_hub_reserved($u);
}
function ah_hub_sanitize_username($raw,$fallback='user'){
 $u=trim((string)$raw);
 if(strpos($u,'@')!==false)$u=explode('@',$u)[0];
 $u=preg_replace('/[^A-Za-z0-9_.-]/','-',$u);
 $u=preg_replace('/-{2,}/','-',$u);
 $u=preg_replace('/\.{2,}/','.',$u); // v2.0.3: no '..' usernames
 $u=trim($u,'.-_');
 $u=substr($u,0,32);$u=rtrim($u,'.-_');
 if(strlen($u)<3||ah_hub_reserved($u))$u=substr(($u!==''?$u.'-':'').$fallback,0,32);
 if(strlen($u)<3)$u='hub-user';
 return $u;
}
function ah_hub_clean_display($d,$fallback=''){
 $d=trim((string)preg_replace('/[\x00-\x1F\x7F|]+/u',' ',(string)$d));
 $d=trim((string)preg_replace('/\s+/u',' ',$d));
 if($d==='')$d=$fallback;
 // v2.0.3: byte substr can cut UTF-8 mid-char -> MySQL rejects
 // the whole hub insert for long unicode display names.
 return function_exists('mb_substr')?mb_substr($d,0,120,'UTF-8'):substr($d,0,120);
}
function ah_insert_filled($db,$table,$row){
 // v2.0.3: live install-era tables may carry extra NOT NULL
 // columns with no default that this code does not know about.
 // A fixed-column INSERT then fails for EVERY new account while
 // existing accounts keep working (signup/signin akun lain
 // gagal). Fill unknown required columns with safe values and
 // only insert columns that actually exist.
 $cacheKey=(function_exists('spl_object_id')?spl_object_id($db):0).':'.$table;
 if(!isset($GLOBALS['ah_insert_meta_cache'])||!is_array($GLOBALS['ah_insert_meta_cache']))
  $GLOBALS['ah_insert_meta_cache']=[];
 $meta=$GLOBALS['ah_insert_meta_cache'][$cacheKey]??[];
 if(!$meta)try{
  if(ah_is_sqlite($db)){
   foreach($db->query("PRAGMA table_info(`$table`)")->fetchAll(PDO::FETCH_ASSOC) as $c)
    $meta[$c['name']]=['type'=>strtolower((string)$c['type']),'null'=>(int)$c['notnull']===0,
     'default'=>$c['dflt_value'],'extra'=>(int)$c['pk']>0?'auto':'','key'=>''];
  }else{
   foreach($db->query("SHOW COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_ASSOC) as $c)
    $meta[$c['Field']]=['type'=>strtolower((string)$c['Type']),'null'=>strtoupper((string)$c['Null'])==='YES',
     'default'=>$c['Default'],'extra'=>strtolower((string)$c['Extra']),'key'=>strtoupper((string)$c['Key'])];
  }
  if($meta)$GLOBALS['ah_insert_meta_cache'][$cacheKey]=$meta;
 }catch(Exception $e){}
 if(!$meta){
  $cols=array_keys($row);
  $db->prepare("INSERT INTO `$table`(".implode(',',$cols).') VALUES('.implode(',',array_fill(0,count($cols),'?')).')')
     ->execute(array_values($row));
  return (int)$db->lastInsertId();
 }
 $out=[];
 foreach($row as $k=>$v)if(isset($meta[$k]))$out[$k]=$v;
 foreach($meta as $k=>$m){
  if(isset($out[$k])||$m['null']||$m['default']!==null)continue;
  if(strpos($m['extra'],'auto_increment')!==false||$m['extra']==='auto')continue;
  $t=$m['type'];
  if(preg_match('/int|decimal|float|double|bit|bool/',$t))$out[$k]=0;
  elseif(strpos($t,'date')!==false||strpos($t,'time')!==false)
   $out[$k]=strpos($t,'timestamp')!==false||strpos($t,'datetime')!==false?date('Y-m-d H:i:s'):date('Y-m-d');
  elseif(stripos($k,'email')!==false)$out[$k]='hub-'.bin2hex(random_bytes(8)).'@agenthub.local';
  elseif($m['key']==='UNI')$out[$k]=substr($k.'-'.bin2hex(random_bytes(6)),0,60);
  else $out[$k]='';
 }
 $cols=array_keys($out);
 $db->prepare("INSERT INTO `$table`(".implode(',',$cols).') VALUES('.implode(',',array_fill(0,count($cols),'?')).')')
    ->execute(array_values($out));
 return (int)$db->lastInsertId();
}
function ah_hub_password_hash($pw){
 if(defined('PASSWORD_ARGON2ID')){
  $h=password_hash($pw,PASSWORD_ARGON2ID,
   ['memory_cost'=>65536,'time_cost'=>3,'threads'=>1]);
  if(is_string($h)&&$h!=='')return $h;
 }
 return password_hash($pw,PASSWORD_BCRYPT,['cost'=>12]);
}
function ah_hub_by_id($db,$id){
 try{$st=$db->prepare('SELECT * FROM hub_users WHERE id=?');
  $st->execute([(int)$id]);$r=$st->fetch(PDO::FETCH_ASSOC);
  return $r?:null;}catch(Exception $e){return null;}
}
function ah_hub_public($db,$hub,$ghOverride=null){
 if(!$hub)return null;
 $gh='';
 if(is_array($ghOverride)){
  $gh=!empty($ghOverride['connected'])?(string)($ghOverride['login']??''):'';
 }else{
  // v2.1.1: github_tokens row status is authoritative. A 'revoking'
  // row must report '' so hub_me/sync never revives a disconnected
  // GitHub login via a stale hub_users.github_login column.
  try{$st=$db->prepare('SELECT gh_login,status FROM github_tokens WHERE user_id=?');
   $st->execute([(int)$hub['id']]);$gr=$st->fetch(PDO::FETCH_ASSOC);
   if($gr)$gh=(($gr['status']??'')==='active')?(string)($gr['gh_login']??''):'';
   else $gh=(string)($hub['github_login']??'');
  }catch(Exception $e){$gh=(string)($hub['github_login']??'');}
 }
 return ['id'=>(int)$hub['id'],'username'=>(string)$hub['username'],
  'display_name'=>(string)($hub['display_name']??''),
  'email'=>(string)($hub['email']??''),
  'github_login'=>$gh,'plan'=>(string)($hub['plan']??'FREE')];
}
// Create hub account + shadow users row (shared id space).
// $exact=true (manual signup): username/email conflict throws
// Exception('username_taken'|'email_taken'), never uniquified.
// $exact=false (OAuth): username uniquified with -2/-3..., an email
// already owned by another hub account is NOT merged/linked; the
// new hub simply carries no email (identity row keeps it).
function ah_hub_create($db,$username,$display,$email,$passHash,$exact){
 $email=ah_norm_email($email);
 $display=ah_hub_clean_display($display,$username);
 // Brief15: on a uniquify race pick the SMALLEST free suffix by
 // scanning existing username_lc, so concurrent creators land on
 // -2/-3/-4 with no gaps and no duplicates (unique index is the
 // final guard; this only chooses the next candidate).
 $nextFree=function($db,$base){
  $st=$db->prepare('SELECT username_lc FROM hub_users WHERE username_lc=? OR username_lc LIKE ?');
  $st->execute([strtolower($base),strtolower($base).'-%']);
  $taken=[];foreach($st->fetchAll(PDO::FETCH_COLUMN) as $x)$taken[strtolower((string)$x)]=true;
  for($n=2;$n<10000;$n++){
   $suf='-'.$n;$cand=substr($base,0,32-strlen($suf)).$suf;
   if(!isset($taken[strtolower($cand)]))return $cand;
  }
  return substr($base,0,25).'-'.bin2hex(random_bytes(3));
 };
 $forced=null;
 for($try=0;$try<60;$try++){
  $candidate=$forced??$username;
  if($try>0&&!$exact&&$forced===null){
   // v2.0.3: exact (manual) signup must never silently become
   // username-2 on a retry; OAuth uniquifies, then random suffix.
   $suffix=$try<50?'-'.($try+1):'-'.bin2hex(random_bytes(3));
   $candidate=substr($username,0,32-strlen($suffix)).$suffix;
  }
  $useEmail=$email;$useEmailLc=$email!==''?$email:null;
  $ownTx=false;
  try{
   if(!$db->inTransaction()){$db->beginTransaction();$ownTx=true;}
   $st=$db->prepare('SELECT id FROM hub_users WHERE username_lc=?');
   $st->execute([strtolower($candidate)]);
   if($st->fetchColumn()){
    if($ownTx)$db->rollBack();
    if($exact)throw new Exception('username_taken');
    $forced=$nextFree($db,$username);
    continue;
   }
   if($useEmailLc!==null){
    // F1 anti-duplikat: owner may be visible only via display
    // email (email_lc cleared by legacy dedupe) or only via a
    // hub_identities row. Both are already-registered emails.
    $st=$db->prepare('SELECT id,pass_hash FROM hub_users WHERE email_lc=? OR LOWER(email)=?');
    $st->execute([$useEmailLc,$useEmailLc]);$owner=$st->fetch(PDO::FETCH_ASSOC);
    if(!$owner){
     try{$st=$db->prepare('SELECT h.id,h.pass_hash FROM hub_users h JOIN hub_identities i ON i.hub_user_id=h.id WHERE LOWER(i.email)=? LIMIT 1');
      $st->execute([$useEmailLc]);$owner=$st->fetch(PDO::FETCH_ASSOC)?:null;
     }catch(Exception $e){$owner=null;}
    }
    if($owner){
     // v2.1.1 anti-duplikat (Joe 28 Des): email terdaftar jalur
     // apapun (manual/OAuth) tidak bisa daftar ulang. Manual ->
     // email_taken. OAuth create here means the resolve checks
     // raced a just-registered owner: never silently create a
     // duplicate Hub with the claim dropped.
     if($ownTx)$db->rollBack();
     if($exact)throw new Exception('email_taken');
     throw new Exception(!empty($owner['pass_hash'])?'email_registered':'identity_ambiguous');
    }
   }
   // v2.0.1 ROOT FIX: live legacy users.email carries a UNIQUE
   // index (install-era schema; harness SQLite had none, so local
   // tests passed). Shadow row must NEVER reuse the real email:
   // Joe's legacy provider row already owns it -> MySQL 1062 on
   // every signup/Google/GitHub hub resolve. Synthetic unique
   // shadow email; real email lives only in hub_users.
   $shadowEmail='hub-'.bin2hex(random_bytes(10)).'@agenthub.local';
   $id=ah_insert_filled($db,'users',['email'=>$shadowEmail,
    'pass_hash'=>'hub-account','plan'=>'FREE','display_name'=>$display]);
   ah_insert_filled($db,'hub_users',['id'=>$id,'username'=>$candidate,
    'username_lc'=>strtolower($candidate),'display_name'=>$display,
    'email'=>$useEmail,'email_lc'=>$useEmailLc,'pass_hash'=>$passHash,
    'plan'=>'FREE','created_at'=>time(),'updated_at'=>time()]);
   if($ownTx)$db->commit();
   ah_audit($db,'hub_account_created','hub='.$id);
   $created=ah_hub_by_id($db,$id);
   if(!$created)throw new Exception('hub_create_verify');
   return $created;
  }catch(Exception $e){
   if($ownTx&&$db->inTransaction())$db->rollBack();
   $m=$e->getMessage();
   if(in_array($m,['username_taken','email_taken','email_registered','identity_ambiguous'],true))throw $e;
   // Duplicate-key race (1062/23000): re-check who owns what.
   // Username/email now taken -> exact signup reports 409, OAuth
   // retries next suffix. Shadow-email collision -> retry fresh.
   $isDup=($e instanceof PDOException)&&((string)($e->errorInfo[0]??'')==='23000'||(int)($e->errorInfo[1]??0)===1062||stripos($m,'unique')!==false||stripos($m,'duplicate')!==false);
   if($isDup){
    try{
     $q=$db->prepare('SELECT id FROM hub_users WHERE username_lc=?');
     $q->execute([strtolower($candidate)]);
     if($q->fetchColumn()){if($exact)throw new Exception('username_taken');$forced=$nextFree($db,$username);continue;}
     if($useEmailLc!==null){
      $q=$db->prepare('SELECT pass_hash FROM hub_users WHERE email_lc=? OR LOWER(email)=?');
      $q->execute([$useEmailLc,$useEmailLc]);$own2=$q->fetch(PDO::FETCH_ASSOC);
      if($own2&&$exact)throw new Exception('email_taken');
      if($own2)throw new Exception(!empty($own2['pass_hash'])?'email_registered':'identity_ambiguous');
     }
    }catch(Exception $x){if(in_array($x->getMessage(),['username_taken','email_taken','email_registered','identity_ambiguous'],true))throw $x;}
    if($try<59)continue;
   }
   if($exact)throw $e;
   // Unique-index race: retry with next suffix.
   if($try>=59)throw $e;
  }
 }
 throw new Exception('username_taken');
}
function ah_hub_issue_session($db,$hubId){
 $tok=bin2hex(random_bytes(32));
 $db->prepare('INSERT INTO hub_sessions(token_hash,hub_user_id,created,expires,last_seen) VALUES(?,?,?,?,?)')
    ->execute([hash('sha256',$tok),(int)$hubId,time(),time()+30*86400,time()]);
 return $tok;
}
function ah_hub_auth_token($db,$tok){
 if(!is_string($tok)||strlen($tok)<32)return null;
 // Perf: per-request cache (uid()/hubRowOrNull() repeat per
 // handler) + one JOIN instead of session-then-hub queries.
 // Request-scoped only; logout/delete handlers exit the request.
 static $cache=[];
 $th=hash('sha256',$tok);
 if(array_key_exists($th,$cache))return $cache[$th];
 try{
  $st=$db->prepare('SELECT hu.*,hs.last_seen hs_last_seen FROM hub_sessions hs JOIN hub_users hu ON hu.id=hs.hub_user_id WHERE hs.token_hash=? AND hs.expires>?');
  $st->execute([$th,time()]);$r=$st->fetch(PDO::FETCH_ASSOC);
  if(!$r)return $cache[$th]=null;
  if(time()-(int)$r['hs_last_seen']>3600)
   $db->prepare('UPDATE hub_sessions SET last_seen=? WHERE token_hash=?')
      ->execute([time(),$th]);
  unset($r['hs_last_seen']);
  return $cache[$th]=$r;
 }catch(Exception $e){return null;}
}
// OAuth purpose=hub identity resolution. Existing identity wins.
// v2.0.9 identity-link guard: a provider-VERIFIED email that matches
// an existing Hub account whose email is itself OAuth-proven (a
// Google/GitHub hub identity carries that verified email, or the
// account is OAuth-created with no password) links this identity
// INTO that Hub -- Continue with GitHub lands in the same Hub as
// Google instead of an empty duplicate. A manual password account
// whose email was never verified is NEVER taken over by email
// match alone: it gets no link and no merge (separate Hub, email
// claim dropped by ah_hub_create).
function ah_hub_oauth_resolve($db,$provider,$sub,$email,$display,$preferredUsername,$emailVerified,$verifiedEmails=null){
 $provider=strtolower(trim((string)$provider));
 $sub=trim((string)$sub);
 if($sub===''||!in_array($provider,['google','github'],true))
  throw new Exception('identity');
 $email=$emailVerified?ah_norm_email($email):'';
 $verifiedList=[];
 foreach((array)($verifiedEmails??[]) as $ve){
  $ve=ah_norm_email($ve);
  if($ve!==''&&filter_var($ve,FILTER_VALIDATE_EMAIL))$verifiedList[]=$ve;
 }
 if($email!==''&&!in_array($email,$verifiedList,true))
  array_unshift($verifiedList,$email);
 $verifiedList=array_values(array_unique($verifiedList));
 for($try=0;$try<3;$try++){
  $st=$db->prepare('SELECT hub_user_id FROM hub_identities WHERE provider=? AND provider_sub=?');
  $st->execute([$provider,$sub]);$hid=(int)$st->fetchColumn();
  if($hid>0){
   $hub=ah_hub_by_id($db,$hid);
   if(!$hub){
    // v2.0.3 ROOT: orphan identity (hub row gone, identity kept)
    // looped create->insert dup->delete forever, so that Google/
    // GitHub account could never sign in again. Drop the orphan
    // link and fall through to a fresh hub (signin = signup).
    try{$db->prepare('DELETE FROM hub_identities WHERE provider=? AND provider_sub=? AND hub_user_id=?')
      ->execute([$provider,$sub,$hid]);}catch(Exception $e){}
    $hid=0;
   }
   if($hub){
    // Shadow users row must exist (shared id space / JOINs).
    try{$q=$db->prepare('SELECT id FROM users WHERE id=?');$q->execute([$hid]);
     if(!$q->fetchColumn())ah_insert_filled($db,'users',['id'=>$hid,
      'email'=>'hub-'.bin2hex(random_bytes(10)).'@agenthub.local',
      'pass_hash'=>'hub-account','plan'=>'FREE',
      'display_name'=>(string)($hub['display_name']??'')]);
    }catch(Exception $e){}
    $upd=[];$args=[];
    if(($hub['display_name']??'')===''&&trim((string)$display)!==''){
     $upd[]='display_name=?';$args[]=ah_hub_clean_display($display,$hub['username']);}
    if($provider==='github'&&$preferredUsername!==''){
     $upd[]='github_login=?';$args[]=substr($preferredUsername,0,120);}
    if(($hub['email']??'')===''&&$email!==''){
     $q=$db->prepare('SELECT id FROM hub_users WHERE email_lc=? AND id<>?');
     $q->execute([$email,$hid]);
     if(!$q->fetchColumn()){$upd[]='email=?';$args[]=$email;$upd[]='email_lc=?';$args[]=$email;}
    }
    if($upd){
     $upd[]='updated_at=?';$args[]=time();$args[]=$hid;
     $db->prepare('UPDATE hub_users SET '.implode(',',$upd).' WHERE id=?')->execute($args);
     $hub=ah_hub_by_id($db,$hid);
    }
    try{$db->prepare('UPDATE hub_identities SET email=?,username=? WHERE provider=? AND provider_sub=?')
      ->execute([$email,substr((string)$preferredUsername,0,120),$provider,$sub]);}catch(Exception $e){}
    return $hub;
   }
  }
  // Verified-email link into an OAuth-proven Hub (see guard above).
  if($verifiedList){
   $ph=implode(',',array_fill(0,count($verifiedList),'?'));
   $cand=null;$candRows=[];
   try{
    // Judge ronde1: collect ALL distinct Hub candidates across
    // identity-email, OAuth-email and GitHub-token proofs. The
    // old ORDER BY id ASC LIMIT 1 silently auto-linked into the
    // OLDEST duplicate; >1 distinct candidate is ambiguous and
    // must error honestly, never pick one silently.
    $collect=function($rows)use(&$candRows){
     foreach((array)$rows as $r){
      $id=(int)($r['id']??0);
      if($id>0&&!isset($candRows[$id]))$candRows[$id]=$r;
     }};
    $q=$db->prepare("SELECT h.* FROM hub_users h JOIN hub_identities i ON i.hub_user_id=h.id WHERE LOWER(i.email) IN ($ph) ORDER BY h.id ASC");
    $q->execute($verifiedList);$collect($q->fetchAll(PDO::FETCH_ASSOC));
    $q=$db->prepare("SELECT * FROM hub_users WHERE (email_lc IN ($ph) OR LOWER(email) IN ($ph)) AND (pass_hash IS NULL OR pass_hash='') ORDER BY id ASC");
    $q->execute(array_merge($verifiedList,$verifiedList));$collect($q->fetchAll(PDO::FETCH_ASSOC));
    if($provider==='github'&&$preferredUsername!==''){
     // Pre-v209 Settings GitHub bind on a Gmail account: active token
     // for this GitHub login + same GitHub-verified email.
     $q=$db->prepare("SELECT h.* FROM hub_users h JOIN github_tokens gt ON gt.user_id=h.id WHERE (h.email_lc IN ($ph) OR LOWER(h.email) IN ($ph)) AND gt.status='active' AND LOWER(gt.gh_login)=LOWER(?) ORDER BY h.id ASC");
     $q->execute(array_merge($verifiedList,$verifiedList,[$preferredUsername]));
     $collect($q->fetchAll(PDO::FETCH_ASSOC));
    }
   }catch(Exception $e){$candRows=[];}
   if(count($candRows)>1)throw new Exception('identity_ambiguous');
   if(count($candRows)===1)$cand=array_values($candRows)[0];
   if($cand){
    $hid=(int)$cand['id'];
    try{
     ah_insert_filled($db,'hub_identities',['provider'=>$provider,
      'provider_sub'=>$sub,'hub_user_id'=>$hid,'email'=>$email,
      'username'=>substr((string)$preferredUsername,0,120),'created'=>time()]);
    }catch(Exception $e){
     // Identity race: winner resolves on the next pass.
     $st->execute([$provider,$sub]);
     if((int)$st->fetchColumn()>0)continue;
     throw $e;
    }
    if($provider==='github'&&$preferredUsername!==''){
     try{$db->prepare('UPDATE hub_users SET github_login=?,updated_at=? WHERE id=?')
       ->execute([substr($preferredUsername,0,120),time(),$hid]);}catch(Exception $e){}
    }
    if(($cand['email']??'')===''&&$email!==''){
     try{$db->prepare('UPDATE hub_users SET email=?,email_lc=?,updated_at=? WHERE id=?')
       ->execute([$email,$email,time(),$hid]);}catch(Exception $e){}
    }
    ah_audit($db,'hub_oauth_linked','hub='.$hid.' provider='.$provider);
    return ah_hub_by_id($db,$hid)?:$cand;
   }
  }
  // v2.1.1 anti-duplikat: verified email milik akun manual
  // (pass_hash, belum bind provider ini) -> tolak jelas, jangan
  // buat Hub duplikat diam-diam, jangan takeover. Client sign in
  // manual lalu hubungkan provider dari Settings/Add Account.
  if($verifiedList){
   $ph2=implode(',',array_fill(0,count($verifiedList),'?'));
   try{$q=$db->prepare("SELECT id FROM hub_users WHERE (email_lc IN ($ph2) OR LOWER(email) IN ($ph2)) AND pass_hash IS NOT NULL AND pass_hash<>'' LIMIT 1");
    $q->execute(array_merge($verifiedList,$verifiedList));
    if($q->fetchColumn())throw new Exception('email_registered');
   }catch(Exception $e){if($e->getMessage()==='email_registered')throw $e;}
  }
  $username=ah_hub_sanitize_username(
   $preferredUsername!==''?$preferredUsername:($email!==''?$email:$display),
   $provider.'-user');
  $hub=ah_hub_create($db,$username,$display,$email,null,false);
  try{
   ah_insert_filled($db,'hub_identities',['provider'=>$provider,
    'provider_sub'=>$sub,'hub_user_id'=>(int)$hub['id'],'email'=>$email,
    'username'=>substr((string)$preferredUsername,0,120),'created'=>time()]);
  }catch(Exception $e){
   // Lost an identity race: drop the just-created empty hub and
   // resolve to the winner on the next pass.
   try{
    $db->prepare('DELETE FROM hub_users WHERE id=?')->execute([(int)$hub['id']]);
    $db->prepare('DELETE FROM users WHERE id=?')->execute([(int)$hub['id']]);
   }catch(Exception $x){}
   continue;
  }
  if($provider==='github'&&$preferredUsername!==''){
   try{$db->prepare('UPDATE hub_users SET github_login=? WHERE id=?')
     ->execute([substr($preferredUsername,0,120),(int)$hub['id']]);
    $hub=ah_hub_by_id($db,(int)$hub['id']);}catch(Exception $e){}
  }
  ah_audit($db,'hub_oauth_created','hub='.(int)$hub['id'].' provider='.$provider);
  return $hub;
 }
 throw new Exception('identity');
}
// v2.0.5: canonical provider + the ONLY name a provider agent
// ever carries. The OAuth person's name is never an agent name;
// multilogin rows share the label and are told apart by
// provider_email / provider_accounts.email.
function ah_provider_canon($provider){
 return ['gemini'=>'Gemini','claude'=>'Claude','muse'=>'Muse']
  [strtolower(trim((string)$provider))]??'';
}
function ah_provider_agent_label($provider){
 $c=ah_provider_canon($provider);
 return $c!==''?$c.' Agent':'';
}
// Rename one provider agent row to its label and carry every
// name-keyed reference with it: agent_api_keys.agent_name (bound
// by agent_id, plus an unambiguous legacy agent_id=0 row which is
// claimed+stamped), Space detail member entries, bridge
// token/job agent_name, and the reply-log cooldown ref.
function ah_rename_provider_agent($db,$hubId,$agentId,$provider,$oldName=''){
 $hubId=(int)$hubId;$agentId=(int)$agentId;
 $provider=ah_provider_canon($provider);
 $label=ah_provider_agent_label($provider);
 if($hubId<=0||$agentId<=0||$label==='')return false;
 if(trim((string)$oldName)===''){
  try{$st=$db->prepare('SELECT name FROM agents WHERE id=? AND user_id=?');
   $st->execute([$agentId,$hubId]);$oldName=(string)$st->fetchColumn();
  }catch(Exception $e){$oldName='';}
 }
 $oldName=trim((string)$oldName);
 $db->prepare('UPDATE agents SET name=? WHERE id=? AND user_id=?')
    ->execute([$label,$agentId,$hubId]);
 try{$db->prepare('UPDATE agent_api_keys SET agent_name=? WHERE user_id=? AND agent_id=?')
      ->execute([$label,$hubId,$agentId]);}catch(Exception $e){}
 if($oldName!==''){
  // Legacy unbound key row: claim it only when no other own agent
  // of this provider still carries the old name (else ambiguous).
  $ambiguous=false;
  try{$st=$db->prepare('SELECT detail FROM agents WHERE user_id=? AND id<>? AND LOWER(name)=LOWER(?)');
   $st->execute([$hubId,$agentId,$oldName]);
   foreach($st->fetchAll(PDO::FETCH_ASSOC) as $r)
    if(ah_provider_canon(trim(explode('|',(string)$r['detail'])[0]))===$provider)
     $ambiguous=true;
  }catch(Exception $e){}
  if(!$ambiguous)
   try{$db->prepare('UPDATE agent_api_keys SET agent_name=?,agent_id=? WHERE user_id=? AND agent_id=0 AND provider=? AND LOWER(agent_name)=LOWER(?)')
        ->execute([$label,$agentId,$hubId,$provider,$oldName]);}catch(Exception $e){}
 }
 if($oldName!==''&&strcasecmp($oldName,$label)!==0){
  // Space detail members are name-keyed ("Name~Role,...|vis|..."):
  // without this the renamed agent stops matching @mentions.
  try{$st=$db->prepare('SELECT id,detail FROM spaces WHERE user_id=?');
   $st->execute([$hubId]);
   foreach($st->fetchAll(PDO::FETCH_ASSOC) as $sp){
    $parts=explode('|',(string)$sp['detail']);
    $mem=trim($parts[0]??'');if($mem==='')continue;
    $changed=false;$items=[];
    foreach(explode(',',$mem) as $item){
     $kv=explode('~',trim($item),2);
     if(strcasecmp(trim($kv[0]),$oldName)===0){
      $kv[0]=$label;$changed=true;
     }
     $items[]=implode('~',$kv);
    }
    if($changed){
     $parts[0]=implode(',',$items);
     $db->prepare('UPDATE spaces SET detail=? WHERE id=? AND user_id=?')
        ->execute([implode('|',$parts),(int)$sp['id'],$hubId]);
    }
   }
  }catch(Exception $e){}
  try{$db->prepare('UPDATE bridge_tokens SET agent_name=? WHERE user_id=? AND agent_id=?')
       ->execute([$label,$hubId,$agentId]);}catch(Exception $e){}
  try{$db->prepare('UPDATE bridge_jobs SET agent_name=? WHERE owner_id=? AND agent_id=?')
       ->execute([$label,$hubId,$agentId]);}catch(Exception $e){}
  try{$db->prepare('UPDATE agent_reply_log SET agent_ref=? WHERE agent_ref=? AND space_id IN (SELECT id FROM spaces WHERE user_id=?)')
       ->execute([strtolower($provider.'|'.$label),
                  strtolower($provider.'|'.$oldName),$hubId]);
  }catch(Exception $e){}
 }
 return true;
}
// Rename every linked provider agent (one hub, or all when
// $hubId=0) whose stored name is not its label yet, and pin
// provider_accounts.display_name to the label too. Email is
// untouched: it is the multilogin distinguisher.
function ah_normalize_provider_agent_names($db,$hubId=0){
 $hubId=(int)$hubId;
 try{
  foreach(['Gemini','Claude','Muse'] as $p){
   $q='UPDATE provider_accounts SET display_name=? WHERE provider=? AND display_name<>?';
   $args=[ah_provider_agent_label($p),$p,ah_provider_agent_label($p)];
   if($hubId>0){$q.=' AND hub_user_id=?';$args[]=$hubId;}
   $db->prepare($q)->execute($args);
  }
 }catch(Exception $e){}
 $rows=[];
 try{
  $q='SELECT a.id,a.user_id,a.name,p.provider FROM agents a '
    .'JOIN provider_accounts p ON p.id=a.provider_account_id '
    .'WHERE a.provider_account_id>0';
  $args=[];
  if($hubId>0){$q.=' AND a.user_id=?';$args[]=$hubId;}
  $st=$db->prepare($q);$st->execute($args);
  $rows=$st->fetchAll(PDO::FETCH_ASSOC);
 }catch(Exception $e){return 0;}
 $n=0;
 foreach($rows as $r){
  $label=ah_provider_agent_label($r['provider']);
  if($label===''||(string)$r['name']===$label)continue;
  if(ah_rename_provider_agent($db,(int)$r['user_id'],(int)$r['id'],
      $r['provider'],(string)$r['name']))$n++;
 }
 return $n;
}
// Link a provider agent account into the hub account and upsert its
// hub-owned agent row. Returns [agent_id, provider_account_id].
// This is the multilogin core: every provider/email gets its own
// provider_accounts row under the SAME hub id, so sync returns all
// agents together regardless of which provider connected last.
function ah_provider_link_agent($db,$hubId,$provider,$providerUserId,$sub,$email,$display,$subscription='',$usage='',$model=''){
 $hubId=(int)$hubId;
 $provider=ah_provider_canon($provider);
 if($provider==='')
  throw new Exception('provider');
 $sub=trim((string)$sub);
 if($sub==='')$sub='email:'.hash('sha256',ah_norm_email($email));
 $email=ah_norm_email($email);
 // v2.0.5: agent name is ALWAYS the provider-agent label. The
 // OAuth display name is only an adoption-matching hint for a
 // legacy manual row; it is never stored as the agent name.
 // Multilogin rows share the label, email tells them apart.
 $name=ah_provider_agent_label($provider);
 $displayClean=ah_hub_clean_display($display,$provider);
 $st=$db->prepare('SELECT id FROM provider_accounts WHERE hub_user_id=? AND provider=? AND provider_sub=?');
 $st->execute([$hubId,$provider,$sub]);$paid=(int)$st->fetchColumn();
 if($paid>0){
  $db->prepare('UPDATE provider_accounts SET provider_user_id=?,email=?,display_name=?,subscription=?,usage_text=?,model=?,updated=? WHERE id=? AND hub_user_id=?')
     ->execute([(int)$providerUserId,$email,$name,substr((string)$subscription,0,120),
                substr((string)$usage,0,120),substr((string)$model,0,120),time(),$paid,$hubId]);
 }else{
  try{
   $paid=ah_insert_filled($db,'provider_accounts',['hub_user_id'=>$hubId,
    'provider'=>$provider,'provider_user_id'=>(int)$providerUserId,
    'provider_sub'=>$sub,'email'=>$email,'display_name'=>$name,
    'subscription'=>substr((string)$subscription,0,120),
    'usage_text'=>substr((string)$usage,0,120),
    'model'=>substr((string)$model,0,120),'created'=>time(),'updated'=>time()]);
  }catch(Exception $e){
   $st->execute([$hubId,$provider,$sub]);$paid=(int)$st->fetchColumn();
   if($paid<=0)throw $e;
  }
 }
 $hub=ah_hub_by_id($db,$hubId);
 $ownerLabel=$hub?(string)$hub['username']:'';
 $st=$db->prepare('SELECT id,name,detail FROM agents WHERE user_id=? AND provider_account_id=? ORDER BY id ASC');
 $st->execute([$hubId,$paid]);$linked=$st->fetchAll(PDO::FETCH_ASSOC);
 $agent=$linked[0]??null;
 if(!$agent){
  // Adopt a manually-added same-provider row: named with the
  // label already, or a legacy row named after the OAuth person.
  // Keyed candidate first (its API key must survive adoption),
  // then lowest id (duplicate agents = Save ambiguity + double
  // API-key bubbles).
  $rows=null;
  try{$st=$db->prepare('SELECT a.id,a.name,a.detail,(SELECT COUNT(*) FROM agent_api_keys k WHERE k.user_id=a.user_id AND k.agent_id=a.id) has_key FROM agents a WHERE a.user_id=? AND a.provider_account_id=0 AND (LOWER(a.name)=LOWER(?) OR LOWER(a.name)=LOWER(?)) ORDER BY a.id ASC');
   $st->execute([$hubId,$name,$displayClean]);$rows=$st->fetchAll(PDO::FETCH_ASSOC);
  }catch(Exception $e){
   $st=$db->prepare('SELECT id,name,detail FROM agents WHERE user_id=? AND provider_account_id=0 AND (LOWER(name)=LOWER(?) OR LOWER(name)=LOWER(?)) ORDER BY id ASC');
   $st->execute([$hubId,$name,$displayClean]);$rows=$st->fetchAll(PDO::FETCH_ASSOC);
  }
  $cands=[];
  foreach($rows?:[] as $r)
   if(ah_provider_canon(trim(explode('|',(string)$r['detail'])[0]))===$provider)
    $cands[]=$r;
  usort($cands,function($x,$y){
   $kx=(int)($x['has_key']??0)>0?1:0;$ky=(int)($y['has_key']??0)>0?1:0;
   if($kx!==$ky)return $ky-$kx;
   return (int)$x['id']-(int)$y['id'];});
  if($cands)$agent=$cands[0];
 }
 if($agent){
  // (Re)bind ownership, then rename the adopted/linked row (and
  // any duplicate linked rows) to the label; API-key agent_name
  // and Space member entries follow via the rename helper.
  $bind=function($row)use($db,$paid,$email,$ownerLabel,$hubId){
   try{$db->prepare('UPDATE agents SET provider_account_id=?,provider_email=?,owner_email=? WHERE id=? AND user_id=?')
     ->execute([$paid,$email,$ownerLabel,(int)$row['id'],$hubId]);
   }catch(Exception $e){
    $db->prepare('UPDATE agents SET provider_account_id=?,provider_email=? WHERE id=? AND user_id=?')
       ->execute([$paid,$email,(int)$row['id'],$hubId]);
   }
  };
  $bind($agent);
  ah_rename_provider_agent($db,$hubId,(int)$agent['id'],$provider,
   (string)$agent['name']);
  foreach($linked as $row){
   if((int)$row['id']===(int)$agent['id'])continue;
   $bind($row);
   ah_rename_provider_agent($db,$hubId,(int)$row['id'],$provider,
    (string)$row['name']);
  }
  return [(int)$agent['id'],$paid];
 }
 $detail=$provider.'|'.($model!==''?substr(preg_replace('/[|\r\n]/',' ',(string)$model),0,80):'—');
 $newAgentId=ah_insert_filled($db,'agents',['user_id'=>$hubId,'name'=>$name,
  'detail'=>$detail,'visibility'=>'Private','owner_email'=>$ownerLabel,
  'provider_account_id'=>$paid,'provider_email'=>$email]);
 ah_audit($db,'provider_agent_linked','hub='.$hubId.' provider='.$provider);
 return [$newAgentId,$paid];
}
// Sender/owner label: hub username for hub accounts, legacy email
// otherwise. Never a provider email for hub-owned content.
function ah_owner_label($db,$uid){
 // Judge P1: public label is the Hub username ONLY. A legacy
 // owner has no public username; returning their email leaked it
 // into opt-in bubbles ("Ask @user@mail..."). '' = generic text.
 $hub=ah_hub_by_id($db,(int)$uid);
 if(!$hub)return '';
 $u=trim((string)$hub['username']);
 return ($u===''||strpos($u,'@')!==false)?'':$u;
}
// Verify an auth_pending bind still points at a live hub session.
// Returns hub row or null. Used by every purpose=agent callback so
// a provider connect can never attach to (or switch) another hub.
function ah_hub_bind_verify($db,$appState){
 $bind=ah_pending_bind($db,$appState);
 if(!$bind)return null;
 $hubId=(int)($bind['bind_user_id']??0);
 $tokHash=(string)($bind['bind_token_hash']??'');
 if($hubId<=0||$tokHash==='')return null;
 $st=$db->prepare('SELECT hub_user_id FROM hub_sessions WHERE token_hash=? AND expires>?');
 $st->execute([$tokHash,time()]);
 if((int)$st->fetchColumn()!==$hubId)return null;
 return ah_hub_by_id($db,$hubId);
}
