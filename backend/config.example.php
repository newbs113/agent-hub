<?php
return [
 'db_host'=>'localhost',
 'db_name'=>'CHANGE_ME',
 'db_user'=>'CHANGE_ME',
 'db_pass'=>'CHANGE_ME',
 // add OAuth client ids/secrets here on your server only, never commit
 // v1.8.1: long random secret (32+ chars) encrypting client agent
 // API keys at rest. Generate your own, keep only in config.php.
 // Changing it later makes stored agent keys unreadable (reconnect).
 'agent_key_encryption_key'=>'CHANGE_ME_LONG_RANDOM_SECRET_32_PLUS_CHARS',
];
// v2.0.0 Hub accounts need NO new config keys. Deploy preserves
// the live config.php + storage/ as-is; schema self-heals once
// (storage/.schema_v208 marker). Never overwrite config.php.
