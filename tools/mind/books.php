<?php
if(PHP_SAPI!=='cli')exit;
$original=new PDO('sqlite:'.ROOT.BOOK,null,null,[Pdo\Sqlite::ATTR_OPEN_FLAGS=>Pdo\Sqlite::OPEN_READONLY]);
$original->exec('PRAGMA query_only=ON');
ensure($original->query('PRAGMA integrity_check')->fetchColumn()==='ok'&&!$original->query('PRAGMA foreign_key_check')->fetch(),'SQLite integrity');
$domains=$original->query('SELECT domain,count(*) FROM billcraft_records GROUP BY domain')->fetchAll(PDO::FETCH_KEY_PAIR);
$summary=$original->query('SELECT metric,metric_value FROM billcraft_summary')->fetchAll(PDO::FETCH_KEY_PAIR);
$books=[];$fieldCount=0;$types=[];
foreach($original->query('SELECT domain,record_id,field_path,value,value_type FROM billcraft_fields ORDER BY domain,record_id,field_path',PDO::FETCH_NUM) as [$d,$id,$path,$v,$type]){
    $fieldCount++;
    ensure(!isset($books[$d][$id][$path]),'Duplicate field');
    ensure($type==='string'||($type==='number'&&is_numeric($v)),'Field type');
    $books[$d][$id][$path]=$type==='number'?(float)$v:$v;
    $types[$d][preg_replace('/\[\d+\]/','[]',$path)]=$type;
}
foreach($domains as $d=>$n)ensure(count($books[$d])===$n,"Field coverage $d");
foreach($original->query('SELECT domain,record_id FROM billcraft_records',PDO::FETCH_NUM) as [$d,$id])ensure($books[$d][$id]['id']===$id,'Record id');
unset($original);
function cents($x){return (int)round(100*$x);}
$totals=array_fill_keys(array_keys($summary),0);
$payments=$stock=$dayFlow=$checks=$diffs=[];
foreach($books['bankEntries'] as $id=>$bank){
    $p=$books['payments'][$bank['paymentId']];
    ensure($p['date']===$bank['date']&&$p['amount']===$bank['amount']&&$bank['type']==='Credit','Bank mismatch');
    ensure(!isset($checks[$p['id']]),'Double bank entry');$checks[$p['id']]=1;
}
foreach($books['payments'] as $id=>$p){
    ensure(isset($checks[$id])&&$p['date']>=$books['invoices'][$p['inv']]['date']&&$p['amount']>=0,'Payment mismatch');
    $payments[$p['inv']]=($payments[$p['inv']]??0)+cents($p['amount']);
    $totals['received']+=cents($p['amount']);
}
foreach($books['purchases'] as $id=>$p){
    $prod=$books['products'][$p['pid']];
    $taxable=cents($p['qty']*$p['buy']);$tax=(int)round($taxable*$prod['gst']/100);
    ensure(isset($books['suppliers'][$p['supplierId']])&&$taxable===cents($p['taxable'])&&$tax===cents($p['gst'])&&$taxable+$tax===cents($p['total']),'Purchase mismatch');
    $totals['input_itc']+=$tax;
    $move=$books['moves']['IN'.substr($id,1)];
    foreach(['date','qty','buy','pid'] as $k)ensure($move[$k]===$p[$k],"Purchase movement $k");
    ensure($move['purchaseId']===$id,'Purchase reference');
}
foreach($books['expenses'] as $e)$totals['expenses']+=cents($e['amount']);
$lineCount=0;
foreach($books['invoices'] as $id=>$inv){
    $buyer=$books['customers'][$inv['customerId']];
    ensure($buyer['name']===$inv['customer']&&$inv['no']===$id&&$inv['due']>=$inv['date'],'Invoice identity');
    $base=$gst=0;
    for($i=0;isset($inv["items[$i].pid"]);$i++){
        $lineCount++;$key="items[$i].";$pid=$inv[$key.'pid'];$product=$books['products'][$pid];
        $qty=$inv[$key.'qty'];$price=$inv[$key.'rate'];
        $base+=cents($qty*$price);$gst+=cents($qty*$price*$inv[$key.'gst']/100);
        $move=$books['moves']['OUT'.(int)substr($id,4).'-'.$i];
        ensure($product['name']===$inv[$key.'name']&&$product['gst']===$inv[$key.'gst']&&$move['inv']===$id&&$move['date']===$inv['date']&&$move['qty']===-$qty&&$move['pid']===$pid&&$move['rate']===$price,'Line link');
    }
    $intra=$buyer['state']===$books['settings']['state']['state'];
    ensure($i>0 && cents($inv['taxable'])===$base&&cents($inv['gst'])===$gst&&cents($inv['total'])===$base+$gst,'Invoice reconciliation');
    ensure(cents($inv['igst'])===($intra?0:$gst)&&cents($inv['cgst'])===($intra?intdiv($gst,2):0)&&cents($inv['sgst'])===($intra?$gst-intdiv($gst,2):0),'Tax allocation');
    $received=$payments[$id]??0;ensure($received<=$base+$gst,'Overpayment');
    $totals['turnover']+=$base;$totals['output_gst']+=$gst;$totals['receivables']+=$base+$gst-$received;
    $diffs['whole_rupee_rounding']=($diffs['whole_rupee_rounding']??0)+(int)(($base+$gst)%100!==0);
}
ensure($lineCount+$domains['purchases']===$domains['moves'],'Move coverage');
foreach($books['moves'] as $m){
    $k=$m['pid'];$day=$m['date'];$dayFlow[$day][$k]=($dayFlow[$day][$k]??0)+$m['qty'];
}
ksort($dayFlow);
foreach($dayFlow as $day=>$flow)foreach($flow as $k=>$delta){
    $stock[$k]=($stock[$k]??$books['products'][$k]['opening'])+$delta;ensure($stock[$k]>=0,'Negative daily stock');
}
foreach($totals as $k=>$c)ensure(cents($summary[$k])===$c,"Summary $k");
$audit=['source'=>BOOK,'integrity'=>'ok','domains'=>$domains,'fields'=>$fieldCount,'fieldSchema'=>$types,'summaryPaise'=>$totals,
    'saleLines'=>$lineCount,'endingUnits'=>array_sum($stock),'roundingDifferences'=>$diffs,
    'limitations'=>['Original fixture uses paise totals before invoice round-off. Never use these totals as current PHP invoice targets.',
    'Only closings by day can be verified. There is no intraday timestamp. Input tax is a fixture sum, not eligibility. No complete trial balance is present.']];
example('book_audit','fixture','original_synthetic','audit',$audit);
echo 'Book reconciled '.array_sum($domains).' records, '.$fieldCount." fields\n";
