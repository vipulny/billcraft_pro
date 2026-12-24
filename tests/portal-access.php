<?php
if(PHP_SAPI!=='cli')exit;
require __DIR__.'/../bill/PortalAccess.php';
$_SESSION['bc_admin_csrf']=bin2hex(random_bytes(32));
$db=new PDO('mysql:host=127.0.0.1;dbname=test;charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec("CREATE TEMPORARY TABLE billcraft_portal_accounts(id INT PRIMARY KEY,host_name VARCHAR(80),host_port INT,host_ssl INT,host_approval_status VARCHAR(20),host_approval_requested_at DATETIME,host_approved_at DATETIME,host_connected_at DATETIME,is_blocked INT,account_block_reason VARCHAR(40),blocked_at DATETIME,host_user VARCHAR(20),host_password_enc VARCHAR(20),host_ssl_ca_enc VARCHAR(20)) ENGINE=InnoDB");
$db->exec("CREATE TEMPORARY TABLE billcraft_portal_sessions(account_id INT) ENGINE=InnoDB");
$db->exec("INSERT INTO billcraft_portal_accounts VALUES(1,'example.test',3306,1,'pending',NOW(),NULL,NOW(),1,'untrusted_host',NOW(),'user','cipher','cert')");
$read=fn()=>$db->query('SELECT * FROM billcraft_portal_accounts')->fetch(PDO::FETCH_ASSOC);
$old=bcAdminHostVersion($read());
foreach(['allow','block','allow'] as $mode){
    $before=$read();
    $db->exec('INSERT INTO billcraft_portal_sessions VALUES(1)');
    bcAdminSetAccess($db,1,$mode,bcAdminHostVersion($before));
    $row=$read();
    if((bool)$row['is_blocked']!==($mode==='block')||$row['host_approval_status']!==($mode==='block'?'denied':'approved'))throw new Exception('Access mismatch');
    foreach(['host_user','host_password_enc','host_ssl_ca_enc','host_connected_at'] as $key)if($before[$key]!==$row[$key])throw new Exception($key);
    if($db->query('SELECT COUNT(*) FROM billcraft_portal_sessions')->fetchColumn())throw new Exception('Sessions remain');
}
try{bcAdminSetAccess($db,1,'block',$old);throw new Exception('Stale action accepted');}
catch(InvalidArgumentException $e){if($db->inTransaction()||$read()['is_blocked'])throw new Exception('Rollback failed');}
echo "PASS combined access, sessions, credential retention and stale actions\n";
