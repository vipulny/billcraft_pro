<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__.'/../bill/TrainingBundle.php';

// Run after PHP_BIN=php node tools/train.cjs --workspace. Preserve other models byte-for-byte.
$path=AiTransferVault::seedPath();
$dir=dirname(__DIR__).'/bill/';
$files=['bill/training/chat_5mb.jsonl'=>TrainingBundle::output().'chat_5mb.jsonl'];
foreach (['ai.js','worker.js','pretrained.json'] as $suffix) {
    $name='billcraft-micro-'.$suffix;
    $files['bill/'.$name]=$dir.$name;
}
$profile=json_decode(file_get_contents($files['bill/billcraft-micro-pretrained.json']),true,512,JSON_THROW_ON_ERROR);
$chat=$files['bill/training/chat_5mb.jsonl'];
if (filesize($chat)!==$profile['trainedOn']['textBytes']
    || hash_file('sha256',$chat)!==($profile['trainedOn']['textSha256']??'')) throw new RuntimeException('Rebuild workspace training first');
$in=fopen($path,'rb');
if (fread($in,strlen(AiTransferVault::PLAIN_MAGIC))!==AiTransferVault::PLAIN_MAGIC) throw new RuntimeException('Invalid BCAI');
$manifest=json_decode(AiTransferVault::readPlainFrame($in),true,512,JSON_THROW_ON_ERROR);
if ($manifest['format']!==2 || empty($manifest['seed'])) throw new RuntimeException('Expected v2 seed');
$manifest['created']=gmdate('c');
$encode=static fn($value)=>json_encode($value,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
foreach (['ai_calculation_memory','ai_knowledge','billcraft_micro_ai_memory'] as $table) {
    if (empty($manifest['tables'][$table])) throw new RuntimeException("Missing $table");
    foreach ($manifest['tables'][$table] as &$row) {
        $key=$table==='billcraft_micro_ai_memory'?'memory_json':'mind_payload';
        $data=json_decode($row[$key],true,512,JSON_THROW_ON_ERROR);
        if ($table==='ai_calculation_memory') {
            $data['workspaceRules']=DigitalMind::WORKSPACE_RULES;
            $data['dependencies']=DigitalMind::DEPENDENCIES;
        } elseif ($table==='ai_knowledge') {
            $data['initial']=$profile['trainedOn'];
        } else {
            $data['brain']['intentAccuracyPct']=$profile['brain']['intentAccuracyPct'];
        }
        $row[$key]=$encode($data);
    }
    unset($row);
}
$manifest['snapshot']['brain']['intentAccuracyPct']=$profile['brain']['intentAccuracyPct'];
$temp=$path.'.'.bin2hex(random_bytes(6)).'.tmp';
$out=fopen($temp,'xb');
try {
    fwrite($out,AiTransferVault::PLAIN_MAGIC);
    AiTransferVault::writePlainFrame($out,$encode($manifest));
    while (($meta=AiTransferVault::readPlainFrame($in))!=='END') {
        [$name,$size,$sha,$length,$digest,$count]=json_decode($meta,true,8,JSON_THROW_ON_ERROR);
        $replace=isset($files[$name]);
        if (!$replace) AiTransferVault::writePlainFrame($out,$meta);
        while ($length>0) {
            $frame=AiTransferVault::readRawFrame($in);
            $length-=strlen($frame);
            if (!$replace) AiTransferVault::writeRawFrame($out,$frame);
        }
        if ($length!==0) throw new RuntimeException('Invalid frame size');
        if (!$replace) continue;
        $data=file_get_contents($files[$name]);
        $bytes=gzdeflate($data,6);
        AiTransferVault::writePlainFrame($out,$encode([$name,strlen($data),hash('sha256',$data),strlen($bytes),hash('sha256',$bytes),$count]));
        foreach (str_split($bytes,524288) as $part) AiTransferVault::writeRawFrame($out,$part);
    }
    AiTransferVault::writePlainFrame($out,'END');
    fclose($out);
    fclose($in);
    $verified=TrainingBundle::verifyRelease($temp);
    foreach ($files as $name=>$file) {
        if (($verified[$name]??null)!==hash_file('sha256',$file)) throw new RuntimeException("Mismatch: $name");
    }
    if (!rename($temp,$path)) throw new RuntimeException('Could not publish verified archive');
    echo count($verified)." verified assets\n";
} finally {
    if (is_file($temp)) unlink($temp);
}
