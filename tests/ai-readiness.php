<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__.'/../bill/AiReadiness.php';
$r=new AiReadiness();
if ($r->summary()['mean']!==null) throw new RuntimeException('No data is not zero');
$r->profile(800,['load_counts'=>['calls'=>2,'readinessScore'=>75],'load_page'=>['calls'=>1,'readinessScore'=>74]],[]);
$r->profile(799,[],[]);
$r->snapshot('rules',[['a',['rules'=>['x'],'streak'=>5]],['b',['rules'=>['x','y'],'streak'=>8]]]);
$r->snapshot('amount',[['streak'=>23],['streak'=>24]]);
$r->snapshot('phrases',[['key'=>'x','count'=>1],['key'=>'x','count'=>2],['key'=>'y','count'=>3]]);
$r->snapshot('reports',['memory'=>[['at'=>time()*1000,'confidence'=>.6],['at'=>time()*1000,'confidence'=>.5]]]);
foreach ([23,24] as $n) $r->snapshot('invoice',['n'=>48,'streak'=>$n,'checks'=>24,'errors'=>0,'rows'=>array_fill(0,4,[1,0,1,1,1])]);
$data=$r->summary();
if (count($data['groups'])!==7 || $data['mean']!=50) throw new RuntimeException('Unexpected readiness average');
foreach ($data['groups'] as $group) if ($group['ready']!==1 || $group['total']!==2) throw new RuntimeException('Incorrect threshold');
echo "PASS readiness thresholds and empty state\n";
