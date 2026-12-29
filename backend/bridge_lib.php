<?php
// Agent Hub Bridge prototype (Dev3cho method). NOT deployed.
// Queue: Space @mention -> bridge_jobs -> local worker (client VM,
// Antigravity/Claude Code/Muse logged in THERE) -> reply back.
// Server never holds provider login sessions or cookies.
function ah_bridge_tables($db){
 // user_id/owner_id = hub id in v2 (bridge token scoped to hub).
 ah_hot_ddl($db,"CREATE TABLE IF NOT EXISTS bridge_tokens(id INT AUTO_INCREMENT PRIMARY KEY,user_id INT NOT NULL,provider VARCHAR(20) NOT NULL,agent_name VARCHAR(190) NOT NULL,token_hash VARCHAR(64) NOT NULL,created INT NOT NULL,expires INT NOT NULL,revoked INT NOT NULL DEFAULT 0,last_seen INT NOT NULL DEFAULT 0,UNIQUE KEY uniq_tok(token_hash),INDEX(user_id,provider))");
 ah_hot_ddl($db,"CREATE TABLE IF NOT EXISTS bridge_jobs(id INT AUTO_INCREMENT PRIMARY KEY,space_id INT NOT NULL,owner_id INT NOT NULL,provider VARCHAR(20) NOT NULL,agent_name VARCHAR(190) NOT NULL,trigger_msg_id INT NOT NULL,prompt TEXT NOT NULL,status VARCHAR(16) NOT NULL DEFAULT 'pending',claim_hash VARCHAR(64) DEFAULT '',created INT NOT NULL,expires INT NOT NULL,done INT NOT NULL DEFAULT 0,UNIQUE KEY uniq_job(space_id,provider,agent_name,trigger_msg_id),INDEX(status,owner_id,provider))");
 // v2.0.6: agent_id must exist even when ah_ensure ran before
 // these tables were first created (its add_col no-ops then).
 if(function_exists('ah_add_col')&&!ah_schema_ready()){
  ah_add_col($db,'bridge_tokens','agent_id','INT NOT NULL DEFAULT 0');
  ah_add_col($db,'bridge_jobs','agent_id','INT NOT NULL DEFAULT 0');
 }
}
// Issue scoped token: one client + one provider + one agent, 30d.
// Plain token returned ONCE to owner app; only sha256 stored.
function ah_bridge_issue($db,$uid,$provider,$agent,$agentId=0){
 if(!in_array($provider,['gemini','claude','muse'],true))return null;
 $tok='ahb_'.bin2hex(random_bytes(32));
 try{
  $db->prepare('INSERT INTO bridge_tokens(user_id,provider,agent_name,token_hash,created,expires,agent_id) VALUES(?,?,?,?,?,?,?)')
   ->execute([$uid,$provider,$agent,hash('sha256',$tok),time(),time()+2592000,(int)$agentId]);
 }catch(Exception $e){
  $db->prepare('INSERT INTO bridge_tokens(user_id,provider,agent_name,token_hash,created,expires) VALUES(?,?,?,?,?,?)')
   ->execute([$uid,$provider,$agent,hash('sha256',$tok),time(),time()+2592000]);
 }
 return $tok;
}
function ah_bridge_auth($db,$tok){
 if(!is_string($tok)||!preg_match('/^ahb_[0-9a-f]{64}$/',$tok))return null;
 $q=$db->prepare('SELECT * FROM bridge_tokens WHERE token_hash=? AND revoked=0 AND expires>?');
 $q->execute([hash('sha256',$tok),time()]);$r=$q->fetch(PDO::FETCH_ASSOC);
 if($r)$db->prepare('UPDATE bridge_tokens SET last_seen=? WHERE id=?')->execute([time(),$r['id']]);
 return $r?:null;
}
// Enqueue on mention. Prompt = JSON-lines transcript, untrusted.
// Rate: v2.0.8 shared cap enforced by caller before enqueue
// (ah_agent_reply_cap_ok: hourly 5/10/30 + daily 15/30/100).
function ah_bridge_enqueue($db,$space,$owner,$provider,$agent,$triggerId,$prompt,$agentId=0){
 // PROOF PATCH: mention path passes 'Gemini', token stores 'gemini';
 // poll/reply compare exact (MySQL ci hid it, SQLite exposes it).
 $provider=strtolower((string)$provider);
 $exp=time()+600; // 10 min TTL, stale jobs die
 try{
  try{$db->prepare("INSERT INTO bridge_jobs(space_id,owner_id,provider,agent_name,trigger_msg_id,prompt,created,expires,agent_id) VALUES(?,?,?,?,?,?,?,?,?)")
   ->execute([(int)$space['id'],$owner,$provider,$agent,$triggerId,substr($prompt,0,12000),time(),$exp,(int)$agentId]);}
  catch(Exception $e){
   $db->prepare("INSERT INTO bridge_jobs(space_id,owner_id,provider,agent_name,trigger_msg_id,prompt,created,expires) VALUES(?,?,?,?,?,?,?,?)")
   ->execute([(int)$space['id'],$owner,$provider,$agent,$triggerId,substr($prompt,0,12000),time(),$exp]);
  }
  return true;}
 catch(Exception $e){return false;} // duplicate trigger = replay, ignore
}

// Judge ronde1: legacy agent_id=0 bridge rows are claimable ONLY
// when the owner has <=1 agent of that provider (unambiguous).
// With multilogin siblings, agent_id isolation is strict.
function ah_bridge_single_provider_agent($db,$owner,$provider){
 try{
  $q=$db->prepare('SELECT COUNT(*) FROM agents WHERE user_id=? AND LOWER(detail) LIKE ?');
  $q->execute([(int)$owner,strtolower((string)$provider).'|%']);
  return (int)$q->fetchColumn()<=1;
 }catch(Exception $e){return false;}
}
function ah_bridge_job_visible($db,$auth,$jobAgentId){
 $authAid=(int)($auth['agent_id']??0);$jobAid=(int)$jobAgentId;
 if($authAid>0&&$jobAid===$authAid)return true;
 if($jobAid===0||$authAid===0){
  // Any zero on either side needs the unambiguous-legacy proof,
  // and a zero token never claims an identified agent's job.
  if($authAid===0&&$jobAid>0)return false;
  return ah_bridge_single_provider_agent($db,$auth['user_id'],$auth['provider']);
 }
 return false;
}
// Worker poll: claim oldest job for ITS scope only. Atomic claim
// via claim_hash nonce; reply must present same nonce (anti-replay).
function ah_bridge_poll($db,$auth){
 $db->prepare("UPDATE bridge_jobs SET status='expired' WHERE status='pending' AND expires<?")->execute([time()]);
 $authAid=(int)($auth['agent_id']??0);
 $single=ah_bridge_single_provider_agent($db,$auth['user_id'],$auth['provider']);
 if($authAid>0&&$single){
  $q=$db->prepare("SELECT * FROM bridge_jobs WHERE status='pending' AND owner_id=? AND provider=? AND agent_name=? AND (agent_id=? OR agent_id=0) ORDER BY (agent_id=?) DESC,id ASC LIMIT 1");
  $q->execute([$auth['user_id'],$auth['provider'],$auth['agent_name'],$authAid,$authAid]);
 }elseif($authAid>0){
  $q=$db->prepare("SELECT * FROM bridge_jobs WHERE status='pending' AND owner_id=? AND provider=? AND agent_name=? AND agent_id=? ORDER BY id ASC LIMIT 1");
  $q->execute([$auth['user_id'],$auth['provider'],$auth['agent_name'],$authAid]);
 }elseif($single){
  $q=$db->prepare("SELECT * FROM bridge_jobs WHERE status='pending' AND owner_id=? AND provider=? AND agent_name=? AND agent_id=0 ORDER BY id ASC LIMIT 1");
  $q->execute([$auth['user_id'],$auth['provider'],$auth['agent_name']]);
 }else{
  return null; // zero token + multilogin siblings: claim nothing
 }
 $j=$q->fetch(PDO::FETCH_ASSOC);
 if(!$j)return null;
 if(!ah_bridge_job_visible($db,$auth,(int)($j['agent_id']??0)))return null;
 $nonce=bin2hex(random_bytes(16));
 $u=$db->prepare("UPDATE bridge_jobs SET status='claimed',claim_hash=? WHERE id=? AND status='pending'");
 $u->execute([hash('sha256',$nonce),$j['id']]);
 if($u->rowCount()!==1)return null; // lost race
 return ['job_id'=>(int)$j['id'],'nonce'=>$nonce,'prompt'=>$j['prompt'],'space_id'=>(int)$j['space_id']];
}
// Worker reply: scope+nonce+status checked, one-shot. Sender label
// honest: "Nama · Antigravity (Bridge)" etc. Cap 4000 chars.
function ah_bridge_reply($db,$auth,$jobId,$nonce,$text){
 // PROOF PATCH: worker may be Gemini API (surrogate) or Antigravity;
 // label must not claim Antigravity when it was the API.
 $label=['gemini'=>'Gemini','claude'=>'Claude Code','muse'=>'Muse'][$auth['provider']]??'Bridge';
 // Judge ronde1: reply obeys the same per-agent_id isolation as
 // poll (zero token / zero job only when legacy-unambiguous).
 try{$jq=$db->prepare('SELECT agent_id FROM bridge_jobs WHERE id=? AND owner_id=? AND provider=? AND agent_name=?');
  $jq->execute([$jobId,$auth['user_id'],$auth['provider'],$auth['agent_name']]);
  $jr=$jq->fetch(PDO::FETCH_ASSOC);
  if(!$jr||!ah_bridge_job_visible($db,$auth,(int)($jr['agent_id']??0)))return false;
 }catch(Exception $e){return false;}
 $u=$db->prepare("UPDATE bridge_jobs SET status='done',done=? WHERE id=? AND status='claimed' AND claim_hash=? AND owner_id=? AND provider=? AND agent_name=?");
 $u->execute([time(),$jobId,hash('sha256',(string)$nonce),$auth['user_id'],$auth['provider'],$auth['agent_name']]);
 if($u->rowCount()!==1)return false;
 $job=null;
 try{$q=$db->prepare('SELECT space_id,trigger_msg_id,agent_id FROM bridge_jobs WHERE id=?');$q->execute([$jobId]);$job=$q->fetch(PDO::FETCH_ASSOC);}
 catch(Exception $e){$q=$db->prepare('SELECT space_id,trigger_msg_id FROM bridge_jobs WHERE id=?');$q->execute([$jobId]);$job=$q->fetch(PDO::FETCH_ASSOC);}
 $sid=(int)($job['space_id']??0);
 // PROOF PATCH: unique client_msg_id; '' collides with the
 // uniq_client_msg index on the second bridge/system bubble.
 try{$db->prepare('INSERT INTO messages(space_id,user_id,body,client_msg_id,sender) VALUES(?,?,?,?,?)')
   ->execute([$sid,$auth['user_id'],substr(trim($text),0,4000),'bridge-'.(int)$jobId,$auth['agent_name'].' · '.$label.' (Bridge)']);}
 catch(Exception $e){$db->prepare('INSERT INTO messages(space_id,user_id,body,sender) VALUES(?,?,?,?)')
   ->execute([$sid,$auth['user_id'],substr(trim($text),0,4000),$auth['agent_name'].' · '.$label.' (Bridge)']);}
 // v2.0.5: cooldown (max 5s) starts only after this successful
 // bridge reply, same as the API-key path. agent_ref uses the
 // canonical provider name, token provider is lowercase.
 $canon=['gemini'=>'Gemini','claude'=>'Claude','muse'=>'Muse']
  [strtolower((string)$auth['provider'])]??$auth['provider'];
 // v2.0.6 ref is agent:<id> (cross-account safe); legacy ref
 // stamped ONLY when agent_id<=0 so two accounts' identified
 // agents never share a legacy provider|name cooldown row.
 $jobAgentId=(int)($job['agent_id']??($auth['agent_id']??0));
 $refs=$jobAgentId>0?['agent:'.$jobAgentId]:[strtolower($canon.'|'.$auth['agent_name'])];
 foreach($refs as $ref)
  try{$db->prepare('UPDATE agent_reply_log SET created=? WHERE space_id=? AND agent_ref=? AND trigger_msg_id=?')
       ->execute([time(),$sid,$ref,(int)($job['trigger_msg_id']??0)]);}catch(Exception $e){}
 return true;
}
function ah_bridge_revoke($db,$uid,$id){
 $db->prepare('UPDATE bridge_tokens SET revoked=1 WHERE id=? AND user_id=?')->execute([$id,$uid]);
}
