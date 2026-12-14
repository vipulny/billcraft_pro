<?php
if(PHP_SAPI!=='cli')exit;
require_once __DIR__.'/../../bill/InvoiceMath.php';
use BillCraft\Inventory\FifoCosting;
use BillCraft\Accounting\JournalValidator;
use BillCraft\Support\FinancialYear;

// Load only the named definitions of the trusted local API, never its request dispatcher.
// No dataset content is evaluated or interpolated into PHP.
foreach(['bcBusinessStep','bcResolveIndianStateCode','bcGstinChecksumValid','calculateInvoiceServerPayload','calculateReturnSettlement','bcInvoiceReturnAmounts','bcDeltaNumber','bcDeltaDate','bcDeltaAdd','bcCanonicalCashBankType','bcDeltaAccount','bcInventoryPurchaseGst','bcDeltaComputeBase','bcTaxDepreciationBlock','bcPurchasePayment'] as $symbol){
    eval($apiBodies[$symbol]);
}
eval('final class FixtureMsme { public static '.$apiBodies['BillCraftServerCalc::estimateMsmeInterest'].' }');
$loanCode=$apiBodies['BillCraftServerCalc::activeBorrowings'];
ensure(preg_match('~\$accrue = static function .*?\n        \};~s',$loanCode,$accrual),'Missing accrual');
eval($accrual[0]);
$rulebook=[];
function rule(string $name,string $fn,string $formula,array $steps,string $precision='2 decimal places; PHP round half away from zero',string $method='executed_php'):void{
    global $rulebook,$apiBodies,$funcRefs,$hashes;
    $ref=$funcRefs[$fn]??null;ensure($ref!==null,"Missing reference $fn");
    $path=explode('#',$ref)[0];
    $rulebook[$name]=['function'=>$ref,'formula'=>$formula,'steps'=>$steps,'rounding'=>$precision,'rule_version'=>$hashes[$path],
        'dependencies'=>isset($apiBodies[$fn])?array_values(array_intersect(identifierList($apiBodies[$fn]),array_keys($apiBodies))):[$fn],
        'verification'=>$method];
    example('rules',$name,'source_contract','reference',$rulebook[$name]);
}
function calc(string $rule,string $key,array $input,$out,string $split='train',string $origin='new_synthetic'){
    global $rulebook;
    example('calculation_knowledge',$rule.'-'.$key,$origin,$split,['rule'=>$rule,'input'=>$input,'expected_output'=>$out]+$rulebook[$rule]);
}
function outcome(Closure $run,bool $reject=false){
    try{$out=$run();}catch(InvalidArgumentException|RuntimeException $e){if(!$reject)throw $e;return ['status'=>'reject','exception'=>get_class($e),'message'=>$e->getMessage()];}
    ensure(!$reject,'Invalid case accepted');return $out;
}
function projected(array $a,array $keys):array{return array_intersect_key($a,array_flip($keys));}
rule('invoice','calculateInvoiceServerPayload','net = qty - ret; taxable = round(net * rate * (1 - disc/100),2); GST = round(taxable * gst/100,2)',
    ['Validate date, states and items','Allocate IGST across states or CGST=round(tax/2,2) and SGST=tax-CGST within state','Add transport taxable and tax. Inclusive tax = round(amount * rate / (100 + rate),2)','For RCM exclude GST from rawTotal','Round rawTotal to whole rupees and report signed roundOff'],'PHP half away from zero. Money 2 decimals, final total 0 decimals, GST rates up to 3 decimals');
$invoiceKeys=['taxable','gst','cgst','sgst','igst','rawTotal','roundOff','total','rcmGst','transportTaxableAmount','transportGstAmount'];
$invoiceSplits=[];
foreach($books['invoices'] as $id=>$r){
    $input=['date'=>$r['date'],'place'=>$books['customers'][$r['customerId']]['state'],'items'=>[]];
    for($i=0;isset($r["items[$i].pid"]);$i++){
        $item=[];foreach(['name','qty','rate','gst']as $f)$item[$f]=$r["items[$i].$f"];
        $input['items'][]=$item;
    }
    $company=['code'=>'07'];
    $out=calculateInvoiceServerPayload($input,$company);
    foreach(['taxable','gst','cgst','sgst','igst','rawTotal'] as $k)ensure(cents($out[$k])===cents($r[$k==='rawTotal'?'total':$k]),"Tax mismatch $id $k");
    $s=$r['date']<'2026-12-01'?'train':($r['date']<'2027-02-01'?'validation':'test');
    $invoiceSplits[$s]=($invoiceSplits[$s]??0)+1;
    calc('invoice',$id,compact('input','company'),projected($out,$invoiceKeys),$s,'original_inputs_current_php');
}
$base=['name'=>'Fixture','qty'=>1,'rate'=>100,'gst'=>18];
foreach([
    'nil'=>[['rate'=>0]],'odd-paisa'=>[['rate'=>.05]],'half-rupee'=>[['rate'=>11.5,'gst'=>0]],
    'full-discount'=>[['disc'=>100]],'fractional-return'=>[['qty'=>3.75,'ret'=>1.25,'disc'=>12.5,'rate'=>81.51],['place'=>'27']],
    'transport-inclusive'=>[[],['transportChargeApplied'=>'Yes','transportChargeAmount'=>118,'transportGstRate'=>18,'transportAmountMode'=>'inclusive']],
    'transport-exclusive'=>[[],['transportChargeApplied'=>'Yes','transportChargeAmount'=>100,'transportGstRate'=>5,'place'=>'09']],
    'rcm'=>[[],['rcm'=>'Yes']],'supply'=>[[],['invType'=>'Bill of Supply']],'large'=>[['qty'=>99999,'rate'=>99999.97]],
    'negative'=>[['rate'=>-1],[],true],'excess-return'=>[['ret'=>2],[],true],'invalid-discount'=>[['disc'=>101],[],true],
    'invalid-tax'=>[['gst'=>5.0001],[],true],'missing-name'=>[['name'=>''],[],true],'missing-date'=>[[],['date'=>''],true],
    'zero-quantity'=>[['qty'=>0],[],true],'missing-place'=>[[],['place'=>''],true],'missing-items'=>[[],['items'=>[]],true]
] as $key=>$case){
    $input=($case[1]??[])+['date'=>'2026-07-01','place'=>'07','items'=>[$case[0]+$base]];
    $out=outcome(fn()=>calculateInvoiceServerPayload($input,$company),$case[2]??false);
    calc('invoice',$key,compact('input','company'),isset($out['status'])?$out:projected($out,$invoiceKeys),'test');
}
rule('fifo','FifoCosting::consume','consume min(available,remaining) oldest first; sum rounded layer costs',['Sort by receivedAt','Deduct per layer','Return shortage or reject'],'Money 2, quantities 6; PHP round');
$layers=[['quantity'=>4.5,'unitCost'=>11.25,'receivedAt'=>'2026-05-02'],['quantity'=>3,'unitCost'=>9.17,'receivedAt'=>'2026-04-01']];
foreach([0,2.25,3,4.001,7.5,8,-1]as $i=>$q)calc('fifo',(string)$i,[$layers,$q],outcome(fn()=>FifoCosting::consume($layers,$q),$q<0||$q>7.5),'validation');
rule('fy','FinancialYear::fromDate','start year = calendar year - (month < 4)',['Check fiscal boundary on 1 April','Format YYYY-YY'],'ISO date; no money');
foreach(['2026-03-31','2026-04-01','2028-02-29','2099-04-01']as $d)calc('fy',$d,[$d],FinancialYear::fromDate(new DateTimeImmutable($d)),'test');
rule('depreciation','bcTaxDepreciationBlock','dep = round((fullBase + halfBase/2) * rate/100,2)',['Net opening and additions against sale','Count use days inclusively','Apply half rate for 1 to 179 days','Cap closing at zero']);
foreach([0,1,179,180,365] as $days){
    $end=new DateTimeImmutable('2027-03-31');$start=$end->modify((1-$days).' days');
    $block=['opening'=>10000,'additions'=>8000,'sale'=>500,'rate'=>15];
    calc('depreciation',(string)$days,[$block,$start->format('Y-m-d'),'2027-03-31'],bcTaxDepreciationBlock($block,$start,$end));
}
rule('msme','BillCraftServerCalc::estimateMsmeInterest','monthly fraction = sum(3 * rbiRate / 1200 * applicable days / days in month)',['Use supplied verified-rule fixtures only','Start day after due date','Compound monthly; without verified rules the result is zero']);
foreach(['none','within','cross-month','change']as $key){
    $rates=$key==='none'?[]:[['effectiveFrom'=>'2026-04-01','rbiRate'=>6]];
    if($key==='change')$rates[]=['effectiveFrom'=>'2026-05-12','rbiRate'=>5.5];
    $due='2026-04-20';$asOf=$key==='within'?$due:'2026-06-03';
    calc('msme',$key,[10000,$due,$asOf,$rates],FixtureMsme::estimateMsmeInterest(10000,new DateTimeImmutable($due),new DateTimeImmutable($asOf),$rates),'validation');
}
rule('loan-accrual','BillCraftServerCalc::activeBorrowings','remaining paise / 100 * annualRate / 100 * elapsed days / 365',['Use supplied interestThrough after free days','Execute accrual closure to through date','Keep unrounded accruedInterest'],'Unrounded until booking; remaining in paise','executed_source_closure');
foreach(['2026-06-01','2026-06-15','2027-06-01'] as $date){
    $loan=['remaining'=>1234500,'interestThrough'=>'2026-06-01','annualRate'=>12,'accruedInterest'=>0];
    $before=$loan;$accrue($loan,$date);calc('loan-accrual',$date,[$before,$date],$loan);
}
rule('purchase-tax','bcInventoryPurchaseGst','explicit GST, else component sum, else round(cost*rate/100,2)',['Choose first positive tax source','Clamp to nonnegative']);
foreach([['gst'=>18],['cgst'=>5,'sgst'=>5,'gst'=>18],['inputGst'=>4,'gst'=>18],['gst'=>0]]as $i=>$m)
    calc('purchase-tax',(string)$i,[$m,145.55],bcInventoryPurchaseGst($m,145.55));
rule('purchase-settlement','bcPurchasePayment','netPayable = round(total - tds,2)',['Reject credit with positive payment or excess paid','Zero noncredit payment defaults to net payable','Compare paid to net payable']);
foreach([[118,2,'Credit',0],[118,2,'Cash',0],[118,2,'UPI',18],[118,2,'Credit',1],[10,0,'Cash',11]]as $i=>$args)
    calc('purchase-settlement',(string)$i,$args,outcome(fn()=>bcPurchasePayment(...$args),$i>=3));
rule('return','calculateReturnSettlement','factor=(100-deductionPercent)/100; refund=sum(round(component*factor,2))',['Validate percent','Round each taxable and tax component','Subtract refund from gross']);
foreach([0,12.5,100,101] as $pct)calc('return',(string)$pct,[50.05,4.51,4.5,0,$pct],outcome(fn()=>calculateReturnSettlement(50.05,4.51,4.5,0,$pct),$pct>100));
rule('partial-credit','bcInvoiceReturnAmounts','round(component * endFraction,2) - round(component * startFraction,2)',['Validate cumulative returns','Calculate differences between cumulative rounded allocations']);
foreach([0,1,2,3]as $prev){
    $args=[['taxable'=>100,'gst'=>5],1,3,false,$prev];
    calc('partial-credit',(string)$prev,$args,outcome(fn()=>bcInvoiceReturnAmounts(...$args),$prev===3),'test');
}
rule('book-flow','bcDeltaAccount','signed cash or bank movement with date',['Classify method','Ignore credit, adjustment, zero and undated flows'],'Keep input precision');
foreach(['Cash','UPI','NEFT','Credit','TDS'] as $i=>$method){
    $out=[];$amount=$i===2?-35.5:79.41;bcDeltaAccount($out,'2026-09-12',$method,$amount);
    calc('book-flow',$method,['2026-09-12',$method,$amount],$out);
}
rule('posting-components','bcDeltaComputeBase','signed taxable and GST deltas; RCM input credit gated by payment; aggregate explicit compliance entries only',['Validate transaction date','Choose branch by collection and note type','Apply sign or credit eligibility','Omit zero deltas'],'Preserve source delta precision');
foreach([
    'credit'=>['creditNotes',['type'=>'Credit Note','taxable'=>100,'gstRate'=>18]],
    'debit'=>['creditNotes',['type'=>'Debit Note','taxable'=>100,'gstRate'=>18]],
    'supplier-credit'=>['creditNotes',['supplier'=>'Fixture','type'=>'Credit Note','taxable'=>100,'gstRate'=>5]],
    'unpaid-rcm'=>['purchases',['total'=>118,'rcm'=>'Yes','inputGst'=>18]],
    'paid-rcm'=>['purchases',['total'=>118,'rcm'=>'Yes','inputGst'=>18,'rcmPaid'=>true]],
    'cess-itc'=>['settings',['advancedTaxCompliance'=>['entries'=>[['type'=>'GST cess','amount'=>14],['type'=>'Rule 42 ITC reversal','amount'=>10],['type'=>'RCM payable','amount'=>5]]]]],
    'open'=>['openingBalances',['cash'=>1000,'bank'=>5000,'itc'=>100]]
] as $key=>[$domain,$record]){
    $record['date']='2026-06-10';
    calc('posting-components',$key,[$domain,$record],bcDeltaComputeBase($domain,$record));
}
rule('journal','JournalValidator::validate','sum(debit) = sum(credit) after per-line rounding',['Reject negative or two-sided lines','Require positive balanced totals']);
foreach([100,99.99,-1,100.004]as $i=>$credit){
    $lines=[['accountId'=>1,'debit'=>100],['accountId'=>2,'credit'=>$credit]];
    calc('journal',(string)$i,[$lines],outcome(fn()=>JournalValidator::validate($lines),in_array($i,[1,2])),'test');
}
// Verify isolated report arithmetic directly against the current PHP source.
function fragment(string $id,string $fn,string $formula,array $inputs,string $split){
    global $apiBodies;
    ensure(str_contains($apiBodies[$fn],$formula),"Missing arithmetic $fn $formula");
    rule($id,$fn,$formula,['Use supplied pre-aggregated terms only','Evaluate exact source expression; not a complete report'],'PHP round as written; amounts in INR','executed_source_expression');
    $expression=eval('return static function(array $a){extract($a,EXTR_SKIP);return '.$formula.';};');
    foreach($inputs as $i=>$input)calc($id,(string)$i,$input,$expression($input),$split);
}
fragment('pnl-gross','bcDeltaPnL','round($turnover-$cogs,2)',[['turnover'=>12500,'cogs'=>9100],['turnover'=>0,'cogs'=>100]],'train');
fragment('pnl-net','bcDeltaPnL','round($gross + $other - $totalExpenses, 2)',[['gross'=>3400,'other'=>100,'totalExpenses'=>455.56],['gross'=>-100,'other'=>0,'totalExpenses'=>5]],'train');
fragment('trial-balance','BillCraftServerCalc::calculateTrialBalance','round(abs($totDr - $totCr), 2)',[['totDr'=>100,'totCr'=>100],['totDr'=>100.01,'totCr'=>100]],'validation');
fragment('balance-sheet','BillCraftServerCalc::calculateTallyBalanceSheet','$capital === null ? null : round($baseTotalAssets - round($capital + $baseLiabilitiesOutside, 2), 2)',[
    ['capital'=>1000,'baseTotalAssets'=>1500,'baseLiabilitiesOutside'=>500],['capital'=>null,'baseTotalAssets'=>2000,'baseLiabilitiesOutside'=>480],['capital'=>1000,'baseTotalAssets'=>1300,'baseLiabilitiesOutside'=>500]],'test');
foreach(['amount-due'=>'round(max(0.0,$total-$paid-$tds-$adjustment),2)','advance-credit'=>'round(max(0.0,$paid+$tds+$adjustment-$total),2)'] as $id=>$formula)
    fragment($id,'bcInvoiceRecordedBalance',$formula,[['total'=>1000,'paid'=>685,'tds'=>15,'adjustment'=>100],['total'=>100,'paid'=>120,'tds'=>0,'adjustment'=>0]],'validation');
fragment('supplier-payable','BillCraftServerCalc::calculateSupplierLedger','max(0.0, round($totalPurchase - $totalPaid - $creditTotal - $repaymentTotal, 2))',[
    ['totalPurchase'=>550,'totalPaid'=>50,'creditTotal'=>30,'repaymentTotal'=>120],
    ['totalPurchase'=>55,'totalPaid'=>55,'creditTotal'=>5,'repaymentTotal'=>0]],'validation');
fragment('inventory-valuation','enrichProductsWithCurrentStock','round($product[\'stock\'] * $buy, 2)',[
    ['product'=>['stock'=>2.5],'buy'=>15.01],['product'=>['stock'=>0],'buy'=>900]],'train');
foreach(['bcAdvanceTaxInstalmentInterest','bcStatutoryIncomeTaxRound','bcTaxSettlement','bcTdsDelayInterest','bcDeltaInvoiceGst'] as $symbol)eval($apiBodies[$symbol]);
rule('advance-tax','bcAdvanceTaxInstalmentInterest','floor(max(0,due * target - paid - relief)/100)*100 * (last quarter ? .01 : .03)',
    ['Reject negative payments and relief','Apply 10000 threshold and regular quarterly tolerance','Use targets .15, .45, .75, 1 in zero-based quarters'],'Tolerance 2 places, shortfall floored to hundreds');
foreach([[9999,0,0,0,true],[10000,1200,0,0,true],[10000,1199,0,0,true],[25000,24001,0,3,false],[10000,-1,0,0,true]]as $i=>$args)
    calc('advance-tax',(string)$i,$args,outcome(fn()=>bcAdvanceTaxInstalmentInterest(...$args),$i===4),'validation');
rule('income-round','bcStatutoryIncomeTaxRound','round(floor(max(0,amount))/10)*10',['Clamp','Discard paisa','Round to tens'],'PHP half up to tens');
foreach([-1,4.99,5,14.99,15] as $i=>$amount)calc('income-round',(string)$i,[$amount],bcStatutoryIncomeTaxRound($amount));
rule('tax-settlement','bcTaxSettlement','net = round(grossTax + interest - payments,6)',['Compute net','Apply statutory rounding separately to net and its negative'],'6 decimals then income-round');
foreach([[200,195,0],[1500,1600,5],[200,204.99,0]]as $i=>$args)calc('tax-settlement',(string)$i,$args,bcTaxSettlement(...$args),'test');
rule('tds-delay','bcTdsDelayInterest','sum(round(amount * monthlyRate * months,2))',['Validate deduction and deposit order','Count months plus partial month by day number','1% before deduction and 1.5% after deduction if deposited late']);
foreach(['2026-06-01','2026-06-07','2026-06-08','2026-07-02'] as $i=>$end){
    $dates=['2026-05-12','2026-06-02','2026-06-07',$end];
    $args=array_map(fn($d)=>new DateTimeImmutable($d),$dates);
    calc('tds-delay',(string)$i,[1250.5,...$dates],outcome(fn()=>bcTdsDelayInterest(1250.5,...$args),$i===0),'validation');
}
rule('posted-gst','bcDeltaInvoiceGst','record GST or sum of line taxes + transport tax',['Use recorded GST when absolute value >= 0.000001','Otherwise fall back to components'],'No extra rounding');
foreach([['gst'=>18,'items'=>[['tax'=>10]]],['items'=>[['tax'=>5],['gstAmount'=>3]],'transportTax'=>2],['lines'=>[['taxAmount'=>12]]]]as $i=>$row)
    calc('posted-gst',(string)$i,[$row],bcDeltaInvoiceGst($row));
$gstFn='BillCraftServerCalc::calculateGstWindow';
ensure(preg_match('~\$useCredit=static function.*?\$useCredit\(\x27sgst\x27,[^\n]+?;~s',$apiBodies[$gstFn],$section),'Missing credit allocation');
$allocate=eval('return static function(array $liability,array $inputHeads){$creditUsed=array_fill_keys(["igst","cgst","sgst"],0.0);'.$section[0].'return compact("liability","creditUsed");};');
rule('itc-heads',$gstFn,'used = min(available credit, eligible uncovered liability)',['Start from nonnegative reconciled head totals','Apply IGST against IGST then uncovered local liabilities in descending order','Apply local credit against the same head then IGST'],'No additional rounding in allocation; source exit threshold 0.005','executed_source_expression');
foreach([[[100,0,0],[0,20,60]],[[0,80,100],[75,70,10]],[[0,0,100],[0,200,0]],[[90,50,50],[200,30,30]]]as $i=>[$debits,$credits]){
    $heads=['igst','cgst','sgst'];$args=[array_combine($heads,$debits),array_combine($heads,$credits)];
    $result=$allocate(...$args);
    ensure(abs(array_sum($result['liability'])+array_sum($result['creditUsed'])-array_sum($debits))<1e-6,'Credit conservation');
    calc('itc-heads',(string)$i,$args,$result,'test');
}
fragment('other-gst-due',$gstFn,'$complianceUnallocated + $rcmPayable + $gstCessPayable + $openingGstPayable',[
    ['complianceUnallocated'=>0,'rcmPayable'=>40,'gstCessPayable'=>7.50,'openingGstPayable'=>60]],'train');
fragment('gst-net',$gstFn,'round(array_sum($remainingByHead) + $otherCashDue - $unallocatedGstPaid, 2)',[
    ['remainingByHead'=>['igst'=>5,'cgst'=>15,'sgst'=>15],'otherCashDue'=>107.50,'unallocatedGstPaid'=>55],
    ['remainingByHead'=>['igst'=>0,'cgst'=>0,'sgst'=>0],'otherCashDue'=>0,'unallocatedGstPaid'=>20]],'train');
echo count($rulebook)." verified rule families\n";
