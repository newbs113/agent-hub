<?php
$cfg=require __DIR__.'/config.php';
$db=new PDO("mysql:host={$cfg['db_host']};dbname={$cfg['db_name']};charset=utf8mb4",$cfg['db_user'],$cfg['db_pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TABLE IF NOT EXISTS users(id INT AUTO_INCREMENT PRIMARY KEY,email VARCHAR(190) UNIQUE,pass_hash VARCHAR(255),plan VARCHAR(20) DEFAULT 'FREE',created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)");
foreach(['agents','spaces','projects','media'] as $t){
 $db->exec("CREATE TABLE IF NOT EXISTS $t(id INT AUTO_INCREMENT PRIMARY KEY,user_id INT,name VARCHAR(190),detail TEXT,visibility VARCHAR(20) DEFAULT 'Private',created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,INDEX(user_id))");
}
echo "Agent Hub database ready. Delete install.php now.";
