<?php
if(PHP_SAPI!=='cli')exit;
require_once __DIR__.'/../../bill/TrainingBundle.php';
$dir=TrainingBundle::training('advanced-v1/manifest.json','advanced-v1/commands_train.jsonl','advanced-v1/commands_test.jsonl','advanced-v1/commands_validation.jsonl').'advanced-v1/';
$manifest=json_decode(file_get_contents($dir.'manifest.json'),true);
function bcNormalizeTrainToken(string $w): string {
    static $map = [
        'bakaya'=>'baki','udhar'=>'baki','dues'=>'due','unpaid'=>'due',
        'fayda'=>'profit','munafa'=>'profit','nuksan'=>'loss',
        'bikri'=>'sales','sale'=>'sales','becha'=>'sales',
        'kharche'=>'expense','kharch'=>'expense','expenses'=>'expense',
        'grahak'=>'customer','customers'=>'customer',
        'invoices'=>'invoice','bills'=>'bill',
        'payments'=>'payment','bhugtan'=>'payment',
        'stocks'=>'stock','maal'=>'stock','saman'=>'stock',
        'taxes'=>'tax','gstr3b'=>'gstr3b','gstr1'=>'gstr1',
        'purchases'=>'purchase','kharid'=>'purchase',
        'suppliers'=>'supplier','parties'=>'party',
        'ledgers'=>'ledger','reports'=>'report',
        'kitne'=>'kitna','kitni'=>'kitna','bataiye'=>'batao','dikhaiye'=>'dikhao',
    ];
    return $map[$w] ?? $w;
}
function rows($split){
    global $dir,$manifest;
    $file="commands_$split.jsonl";
    if(hash_file('sha256',$dir.$file)!==$manifest['sha256'][$file])throw new Exception('Digest mismatch');
    $h=fopen($dir.$file,'rb');
    while($line=fgets($h)){
        $r=json_decode($line,true,32,JSON_THROW_ON_ERROR);
        if($r['split']!==$split)throw new Exception('Split error');
        $s=preg_replace(['~\binv[-/]?\d+\b~u','~\pN+~u'],['invoiceid',' number '],mb_strtolower($r['text']));
        preg_match_all('~[\pL\pM]+~u',$s,$m);
        $words=array_map('bcNormalizeTrainToken',$m[0]);
        $terms=$words;
        $len=count($words);
        for($i=1;$i<$len;$i++){
            $terms[]=$words[$i-1].' '.$words[$i];
            if($i>=2)$terms[]=$words[$i-2].' '.$words[$i-1].' '.$words[$i];
        }
        yield [array_values(array_unique($terms)),$r['intent']];
    }
    fclose($h);
}
function evaluate($data,$model,$dense=false){
    $start=hrtime(true);$hits=0;$hash=hash_init('sha256');
    foreach($data as [$x,$y]){
        $scores=array_fill_keys($model['classes'],0);
        if($dense){
            foreach($model['weights'] as $c=>$weights)foreach($x as $t)$scores[$c]+=$weights[$t]??0;
        }else foreach($x as $t)foreach($model['index'][$t]??[] as $c=>$w)$scores[$c]+=$w;
        $max=max($scores);$guess=$max>0?array_search($max,$scores):'snapshot';
        $hits+=(int)($guess===$y);hash_update($hash,$guess."\n");
    }
    return ['n'=>count($data),'hits'=>$hits,'accuracy'=>round($hits/count($data),5),'ms'=>round((hrtime(true)-$start)/1e6,3),'predictions'=>hash_final($hash)];
}
$n=0;
foreach(rows('train') as [$x,$y]){
    $n++;$sizes[$y]=($sizes[$y]??0)+1;
    foreach($x as $t){
        $df[$y][$t]=($df[$y][$t]??0)+1;
        $total[$t]=($total[$t]??0)+1;
    }
}
$val=iterator_to_array(rows('validation'));$best=-1;
foreach([.04,.02,.01,.005,.002] as $min)foreach([.9,1.1,1.5,2,2.5,3]as $lift){
    $model=['classes'=>array_keys($sizes),'index'=>[],'weights'=>[],'min'=>$min,'lift'=>$lift,'ngramMax'=>3];
    foreach($df as $c=>$terms)foreach($terms as $t=>$freq){
        if($freq<max(6,$min*$sizes[$c]))continue;
        $p=($freq+2)/($sizes[$c]+4);
        $l=log($p/(($total[$t]-$freq+2)/($n-$sizes[$c]+4)));
        if($l>$lift)$model['index'][$t][$c]=$model['weights'][$c][$t]=round($l*sqrt($p),3);
    }
    $v=evaluate($val,$model);
    if($v['hits']>$best){$best=$v['hits'];$chosen=$model;$validation=$v;}
}
$test=iterator_to_array(rows('test'));
for($i=0;$i<5;$i++){
    $a=evaluate($test,$chosen,$i%2===0);$b=evaluate($test,$chosen,$i%2!==0);
    if($a['predictions']!==$b['predictions'])throw new Exception('Scoring mismatch');
    $dense[]=($i%2?$b:$a)['ms'];$indexed[]=($i%2?$a:$b)['ms'];
}
sort($dense);sort($indexed);
$report=[
    'train'=>$n,
    'bestParams'=>['min'=>$chosen['min'],'lift'=>$chosen['lift'],'ngramMax'=>$chosen['ngramMax']],
    'validation'=>$validation,
    'test'=>$a,
    'denseMedianMs'=>$dense[2],
    'indexedMedianMs'=>$indexed[2],
    'terms'=>count($chosen['index']),
    'source'=>$manifest['sha256']['commands_train.jsonl'],
    'scope'=>'offline PHP scoring only, normalized unigram+bigram+trigram, same weights'
];
unset($chosen['weights']);
$out=TrainingBundle::output().'intent-candidate-'.bin2hex(random_bytes(3)).'.json';
file_put_contents($out,json_encode(compact('report','chosen'),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
echo $out.' '.json_encode($report);
