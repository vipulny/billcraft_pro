<?php
declare(strict_types=1);
// Isolated synthetic resource: no account, cookies, database, request content or secrets.
define('BILLCRAFT_INTERNAL',true);
ini_set('display_errors','0');
require_once __DIR__.'/DefenceStore.php';
http_response_code(404);
header('Cache-Control: no-store');
header('Content-Type: text/plain');
try{
    $path=DefenceStore::dir().'/canary-hour';
    $f=@fopen($path,'c+');
    if($f && flock($f,LOCK_EX|LOCK_NB)){
        $hour=gmdate('Y-m-d H');
        if(trim((string)fgets($f,32))!==$hour && DefenceStore::audit([],'decoy_access','isolated-decoy','no_content',['synthetic_resource'])){
            rewind($f);ftruncate($f,0);fwrite($f,$hour);
        }
        fclose($f);
    }
}catch(Throwable){}
exit;
