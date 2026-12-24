<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
define('BILLCRAFT_INTERNAL',true);
require_once __DIR__.'/../bill/portal_storage.php';
require_once __DIR__.'/../bill/SecurityMind.php';
try{
    $db=bcPortalStorageDb();
    $pkgPath=__DIR__.'/security-data/trained-package.json';
    if(in_array('--export',$argv,true)){
        echo json_encode(SecurityLearning::exportPortablePackage($db,$pkgPath),JSON_THROW_ON_ERROR).PHP_EOL;
        exit(0);
    }
    if(in_array('--from-package',$argv,true)){
        echo json_encode(SecurityLearning::importPortablePackage($db,$pkgPath,in_array('--force',$argv,true)),JSON_THROW_ON_ERROR).PHP_EOL;
        exit(0);
    }
    if(in_array('--install',$argv,true)){
        SecurityLearning::schema($db);
        if(is_file($pkgPath)){
            try{
                // Verify seed.json matches this server's runtime.key; if moving servers, reseal from trained-package.json
                $seedRaw=json_decode((string)@file_get_contents(__DIR__.'/security-data/seed.json'),true);
                $validSeed=is_array($seedRaw)&&is_string($seedRaw['payload']??null)&&is_string($seedRaw['mac']??null)
                    &&hash_equals(DefenceStore::mac('security-seed',$seedRaw['payload']),$seedRaw['mac']);
                if(!$validSeed){
                    echo json_encode(SecurityLearning::importPortablePackage($db,$pkgPath,in_array('--force',$argv,true)),JSON_THROW_ON_ERROR).PHP_EOL;
                    exit(0);
                }
            }catch(Throwable){}
        }
    }
    if(in_array('--refresh-graph',$argv,true))SecurityLearning::refreshGraph($db);
    $locks=$db->query("SELECT SUM(event_count) FROM billcraft_security_events
        WHERE action_key='targeted_rate_limit' AND last_seen>=UTC_TIMESTAMP()-INTERVAL 1 HOUR")->fetchColumn();
    if(BillCraftSecurityMind::modeForSignalCount((int)$locks)==='containment'){
        $result=['deferred'=>'containment'];
    }else{
        if(in_array('--stage',$argv,true))SecurityLearning::stage($db);
        $result=SecurityLearning::cycle($db,in_array('--train-now',$argv,true));
    }
    if(!isset($result['deferred'])||$result['deferred']==='containment')$result['scan']=SecurityLearning::scan($db,true);
    echo json_encode($result,JSON_THROW_ON_ERROR).PHP_EOL;
}catch(Throwable $e){
    fwrite(STDERR,'Security learning unavailable '.get_class($e).' '.$e->getCode().PHP_EOL);
    exit(1);
}
