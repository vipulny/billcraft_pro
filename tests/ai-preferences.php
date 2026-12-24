<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
require __DIR__.'/../bill/AiPreferences.php';
$dsn='mysql:host='.(getenv('BILLCRAFT_MYSQL_HOST')?:'127.0.0.1').';port='.(getenv('BILLCRAFT_MYSQL_PORT')?:3306).';dbname=test;charset=utf8mb4';
$db=new PDO($dsn,getenv('BILLCRAFT_MYSQL_USER')?:'root',(string)getenv('BILLCRAFT_MYSQL_PASS'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec(str_replace('CREATE TABLE IF NOT EXISTS','CREATE TEMPORARY TABLE',AiPreferences::SCHEMA));
$fy='FY 2026-27';
$owner=['table'=>'billcraft_account','id'=>1,'role'=>'admin'];
$client=['table'=>'billcraft_clients','id'=>1,'role'=>'read'];
$flags=array_fill_keys(AiPreferences::FLAGS,true);
$flags['adaptive']=false;
$run=fn($who,$year,$patch=null)=>AiPreferences::run($db,$who,$year,$patch);
$run($owner,$fy,['mode'=>'gradual']);
$run($owner,$fy,['options'=>$flags]);
$run($owner,$fy,['mode'=>'mcp_first']);
if($run($owner,$fy)!==['mode'=>'mcp_first','options'=>$flags])throw new Exception('Persistence failed');
if($run($owner,'FY 2025-26'))throw new Exception('Scope leaked');
foreach(['read','read_write'] as $role){
    $client['role']=$role;
    foreach([null,['options'=>$flags]] as $patch){
        try{$run($client,$fy,$patch);throw new Exception('Client settings access');}
        catch(RuntimeException $e){if($e->getMessage()!=='Owner access required.')throw $e;}
    }
}
foreach([['mode'=>'invalid'],['options'=>['adaptive'=>'false']],['password'=>'invalid']] as $patch){
    try{$run($owner,$fy,$patch);throw new Exception('Accepted unknown option');}
    catch(InvalidArgumentException){}
}
echo "PASS MySQL AI settings, account and FY separation, validation\n";
