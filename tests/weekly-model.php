<?php
require __DIR__.'/../bill/micro_ai_api.php';
$rows=[];
for ($i=0;$i<28;$i++) {
    $date=(new DateTimeImmutable('2026-04-01'))->modify("+$i days")->format('Y-m-d');
    $rows[$date]=$i>=21 ? 200 : 100;
}
$fit=bcBookFit(['sales_total'=>$rows,'operating_expense'=>['2026-04-01'=>200]],'2026-04-28');
$s=$fit['sales_total'];
if ($s['recent']!=1400 || $s['previous']!=700 || $s['weeks']!==4 || $s['estimate']!=945) throw new Exception('Weekly smoothing failed.');
if ($fit['operating_expense']['estimate']!==null) throw new Exception('Sparse series must abstain.');
unset($rows['2026-04-27']);
if (bcBookFit(['sales_total'=>$rows],'2026-04-28')['sales_total']['recent']!=1200) throw new Exception('Missing day ignored.');
echo "Weekly model OK\n";
