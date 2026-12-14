<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
require_once __DIR__.'/../bill/micro_ai_api.php';
const BILLCRAFT_TABLES=['products'=>'bc_bench_products','invoices'=>'bc_bench_invoices'];
function quoteColumn(string $name):string{return "\x60".$name."\x60";}
function medianMs(array $samples):float{sort($samples);return round($samples[intdiv(count($samples),2)],4);}
if(in_array('--browser',$argv,true)){?>
<!DOCTYPE html><body><script>
const kernel=()=>new Function('self',<?=json_encode(file_get_contents(__DIR__.'/../bill/billcraft-micro-worker.js'))?>+
 '\nreturn (list,cold)=>{if(cold)previousPreview=null;return computeLineItemsSlice(list,false);};')({});
const full=kernel(),incremental=kernel();
const items=Array.from({length:1000},(_,i)=>({qty:i%7+1,rate:i+.99,discount:3,gst:18,cess:1}));
function measure(fn,cold){
 let sum=0,start=performance.now();
 for(let i=0;i<200;i++){
   items[i].qty+=1;sum+=fn(items,cold).total;
 }
 const ms=performance.now()-start;
 for(let i=0;i<200;i++)items[i].qty-=1;
 return {ms,sum};
}
const a=[],b=[];
for(let i=0;i<11;i++){
 const runs=i%2?[measure(full,true),measure(incremental,false)]:[measure(incremental,false),measure(full,true)].reverse();
 if(runs[0].sum!==runs[1].sum)throw Error('Mismatched totals');
 if(i>=2){a.push(runs[0].ms);b.push(runs[1].ms);}
}
const median=x=>x.sort((a,b)=>a-b)[4];
document.body.textContent='PASS 200 edits / 1000 rows, median of 9 runs. Full '+median(a).toFixed(2)+' ms, incremental '+median(b).toFixed(2)+' ms';
</script><?php return;}
$pdo=new PDO('mysql:host=127.0.0.1;dbname=test;charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$fy='FY 2026-27';
$_SESSION=['bc_mind_key'=>bin2hex(random_bytes(32)),'billcraft_mysql_database'=>'test'];
foreach(BILLCRAFT_TABLES as $table){
    $pdo->exec("CREATE TEMPORARY TABLE $table (financial_year VARCHAR(10),id INT PRIMARY KEY) ENGINE=InnoDB");
    for($i=0;$i<10;$i++){
        $values=[];
        for($j=0;$j<500;$j++)$values[]="('FY 2026-27',".($i*500+$j).")";
        $pdo->exec("INSERT INTO $table VALUES ".implode(',',$values));
    }
}
$state=[];$elapsed=[];$train=[];$receipts=[];
for($i=0;$i<300;$i++){
    $start=hrtime(true);
    $counts=bcMicroAiCollectionCounts($pdo,$fy);
    $body=json_encode(['ok'=>true,'counts'=>$counts]);
    $ms=(hrtime(true)-$start)/1e6;
    if($counts!==['products'=>5000,'invoices'=>5000])throw new RuntimeException('Invalid counts');
    $elapsed[]=$ms;
    $receipts[]=DigitalMind::receipt(['action'=>'load_counts','financialYear'=>$fy],$fy,200,true,$ms,strlen($body),1);
    if(count($receipts)===15){
        $start=hrtime(true);
        $state=DigitalMind::learn($state,$receipts,$fy);
        $train[]=(hrtime(true)-$start)/1e6;
        $receipts=[];
    }
}
$m=$state['metrics'];
echo json_encode(['countQueries'=>count($elapsed),'medianQueryMs'=>medianMs($elapsed),
    'medianLearn15Ms'=>medianMs($train),'trainingShare'=>array_sum($train)/array_sum($elapsed),
    'profileBytes'=>strlen(json_encode($state)),'samples'=>$m['samples'],'validation'=>$m['verified'],
    'promotions'=>$m['promotions'],'baselineMaeMs'=>$m['baseline']['maeMs']??null,'candidateMaeMs'=>$m['candidate']['maeMs']??null,
    'decision'=>$m['decision']??'pending'],JSON_PRETTY_PRINT).PHP_EOL;
