<?php
if(PHP_SAPI!=='cli')exit;
define('BILLCRAFT_CALCULATION_TEST',true);
require __DIR__.'/../bill/api.php';
$rows=[];
for($k=1;$k<=320;$k++){
    $item=['name'=>'Fixture','qty'=>3+$k%15,'rate'=>10+$k*1.37,'ret'=>$k%3,
        'disc'=>[0,5,10,20,12.5][$k%5],'gst'=>[0,5,12,18,28,3,1.5][$k%7]];
    $input=['date'=>'2026-12-14','place'=>$k%2?'27':'29','invType'=>'Tax Invoice','items'=>[$item]];
    $r=calculateInvoiceServerPayload($input,['code'=>'27']);
    $rows[]=[$item,$r['lines'][0]];
}
$book=['train'=>[],'validation'=>[],'test'=>[]];
require_once __DIR__.'/../bill/TrainingBundle.php';
$dir=TrainingBundle::training('advanced-v2/manifest.json','advanced-v2/calculation_knowledge.jsonl').'advanced-v2/';
$file='calculation_knowledge.jsonl';
$manifest=json_decode(file_get_contents($dir.'manifest.json'),true,512,JSON_THROW_ON_ERROR);
if(!hash_equals($manifest['sha256'][$file],hash_file('sha256',$dir.$file)))throw new RuntimeException('Fixture digest mismatch');
$stream=fopen($dir.$file,'rb');
while(($line=fgets($stream))!==false){
    $example=json_decode($line,true,512,JSON_THROW_ON_ERROR);
    if($example['rule']!=='invoice'||$example['origin']!=='original_inputs_current_php')continue;
    $input=$example['input']['input'];
    $t=calculateInvoiceServerPayload($input,$example['input']['company']);
    foreach($example['expected_output'] as $key=>$value){
        if(!isset($t[$key])||$t[$key]!=$value)throw new RuntimeException('Archived amount mismatch for '.$key);
    }
    foreach($input['items'] as $i=>$x){
        $y=$t['lines'][$i];
        $book[$example['split']][]=[array_intersect_key($x,array_flip(['qty','rate','gst','ret','disc'])),
            array_intersect_key($y,array_flip(['net','taxable','tax','total']))];
    }
}
fclose($stream);
echo json_encode(compact('rows','book'),JSON_THROW_ON_ERROR);
