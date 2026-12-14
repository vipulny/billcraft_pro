<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
function checkMind($ok,$message){if(!$ok)throw new RuntimeException($message);}
$package=$argv[1]??'advanced-v1';
checkMind(preg_match('/^advanced-[a-z0-9_-]+$/D',$package),'Invalid name');
$root=dirname(__DIR__,2);
require_once $root.'/bill/TrainingBundle.php';
$base=TrainingBundle::training($package.'/','billcraft_training_10mb.db','chat_5mb.jsonl').$package.'/';
$manifest=json_decode(file_get_contents($base.'manifest.json'),true,64,JSON_THROW_ON_ERROR);
foreach($manifest['originals'] as $f=>$digest)checkMind(hash_file('sha256',$base.'../'.$f)===$digest,$f);
foreach($manifest['sha256'] as $f=>$digest)checkMind(hash_file('sha256',$base.$f)===$digest,$f);
$db=new PDO('sqlite:'.$base.'ai_mind.db');
$db->exec('PRAGMA query_only=ON');
checkMind($db->query('PRAGMA integrity_check')->fetchColumn()==='ok','SQLite');
foreach($manifest['tables'] as $t=>$meta){
    checkMind(preg_match('/^[a-z_]+$/D',$t)&&$db->query("SELECT COUNT(*) FROM $t")->fetchColumn()===$meta['rows'],$t);
}
foreach($manifest['datasets'] as $f=>$meta){
    $h=fopen($base.$f,'rb');$n=0;
    $st=$db->prepare("SELECT payload FROM ".$meta['table']." WHERE id=?");
    while(($line=fgets($h))!==false){
        $r=json_decode($line,true,64,JSON_THROW_ON_ERROR);
        $st->execute([$r['id']]);
        checkMind($st->fetchColumn()===rtrim($line),$r['id']);
        if(preg_match('/^(commands|scenarios)_(\w+)\.jsonl$/',$f,$parts))checkMind($r['split']===$parts[2],$f);
        $n++;
    }
    fclose($h);checkMind($n===$meta['records'],$f);
}
$sources=json_decode($db->query("SELECT payload FROM knowledge_versions WHERE split='reference'")->fetchColumn(),true)['sources'];
unset($st,$db);
foreach($sources as $file=>$sha)checkMind(hash_file('sha256',$root.'/'.$file)===$sha,"Stale $file");
echo "PASS package hashes, sources, integrity, counts, partitions and JSONL parity\n";
if(!in_array('--snapshot-test',$argv,true))exit;
require_once __DIR__.'/sync.php';
ob_start();require $root.'/tests/mind-measure.php';ob_end_clean();
$pdo->exec("CREATE TEMPORARY TABLE billcraft_micro_ai_memory (financial_year VARCHAR(10),scope_key VARCHAR(20),memory_json LONGTEXT)");
$insert=$pdo->prepare("INSERT INTO billcraft_micro_ai_memory VALUES (?, 'global', ?)");
$insert->execute([$fy,json_encode(['mind'=>$state],JSON_THROW_ON_ERROR)]);
$temp=sys_get_temp_dir().DIRECTORY_SEPARATOR.'mind-'.bin2hex(random_bytes(12)).'.db';
try{
    for($i=0;$i<2;$i++)snapshotMind($pdo,$package,'2026-27',$temp);
    $copy=new PDO('sqlite:'.$temp);
    checkMind($copy->query("SELECT count(*) FROM performance_observations WHERE split='production'")->fetchColumn()===1,'Duplicate snapshot');
    checkMind($copy->query("SELECT json_extract(payload,'$.samples') FROM training_feedback")->fetchColumn()===300,'Feedback mismatch');
    if(isset($state['active']))checkMind(DigitalMind::valid(json_decode($copy->query("SELECT payload FROM model_checkpoints WHERE id='active'")->fetchColumn(),true)),'Checkpoint digest');
    $copy=null;
    $state['active']['digest']='bad';
    $pdo->prepare('UPDATE billcraft_micro_ai_memory SET memory_json=?')->execute([json_encode(['mind'=>$state])]);
    try{snapshotMind($pdo,$package,'2026-27',$temp);throw new LogicException('Bad checkpoint accepted');}
    catch(RuntimeException $e){checkMind($e->getMessage()==='Invalid model',$e->getMessage());}
    echo "PASS temporary MySQL fixture, snapshot replay and corrupt model rejection\n";
}finally{if(is_file($temp))unlink($temp);}
