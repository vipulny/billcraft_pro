<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
define('BILLCRAFT_CALCULATION_TEST',true);
require __DIR__.'/../bill/api.php';
require __DIR__.'/../bill/McpAccounting.php';
function checkAccounting(bool $ok,string $message):void{
    if(!$ok)throw new RuntimeException($message);
}
$fy='FY 2026-27';
require_once __DIR__.'/../bill/InvoiceMath.php';
$balance=['total'=>236,'tds194qAmount'=>2.37,'amountAfterTds'=>233.63,'amountDue'=>123.62];
InvoiceMath::verifyBalance($balance,100.01,10);
$balance['amountDue']=123.63;
try{InvoiceMath::verifyBalance($balance,100.01,10);throw new LogicException('Wrong balance accepted');}
catch(RuntimeException $expected){}
foreach(McpAccounting::COMMANDS as $group=>$commands)foreach($commands as $action){
    $payload=['action'=>$action,'financialYear'=>$fy,'collection'=>'invoices'];
    checkAccounting(McpAccounting::allowed($payload),$action);
    if($group==='persist'&&$action!=='calculate_tax_workbench')checkAccounting(bcActionRequiresCsrf($action,$payload),'Missing CSRF '.$action);
}
foreach(['delete_database','account_login','mcp_call','save_record'] as $action)
    checkAccounting(!McpAccounting::allowed(['action'=>$action,'financialYear'=>$fy]),'Unexpected command');
checkAccounting(!McpAccounting::allowed(['action'=>'save_payment','financialYear'=>$fy,'connection'=>[]]),'Unexpected connection');
$db=new PDO('mysql:host=127.0.0.1;dbname=test;charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$table=BILLCRAFT_TABLES['invoices'];
$input=['date'=>'2026-12-14','items'=>[['name'=>'Test item','qty'=>2,'rate'=>100,'gst'=>18]]];
foreach(['exclusive','inclusive'] as $mode){
    $case=['transportChargeApplied'=>'Yes','transportAmountMode'=>$mode,'transportChargeAmount'=>118,
        'transportGstRate'=>18,'place'=>'27','items'=>[['name'=>'Odd paise','qty'=>3,'ret'=>1,'disc'=>10,'rate'=>.10,'gst'=>18]]]+$input;
    $verified=calculateInvoiceServerPayload($case,['code'=>'27']);
    checkAccounting($verified['transportGstAmount']===($mode==='inclusive'?18.0:21.24),'Transport tax');
    foreach(['total','gst','rawTotal','roundOff','transportTaxableAmount','line'] as $key){
        $bad=$verified;
        if($key==='line')$bad['lines'][0]['cgstAmount']+=.01;
        else $bad[$key]+=.01;
        try{InvoiceMath::verify($case,$bad);throw new LogicException('Mismatch accepted '.$key);}
        catch(RuntimeException $expected){}
    }
}
foreach([['27',18,18,0,236],['29',0,0,36,236],['27',18,18,0,200]] as $i=>[$place,$cgst,$sgst,$igst,$total]){
    $id='fixture-'.$i;
    $totals=calculateInvoiceServerPayload($input+['place'=>$place,'rcm'=>$i===2?'Yes':'No'],['code'=>'27']);
    foreach(compact('cgst','sgst','igst','total') as $key=>$value)checkAccounting((float)$totals[$key]===(float)$value,"$id $key");
    $record=['id'=>$id,'items'=>$totals['lines']]+$totals;
    $row=encodeRecord($db,$fy,$id,$record);
    if(!$i){
        $cols=['financial_year VARCHAR(20)','record_id VARCHAR(60)','field_types LONGTEXT'];
        foreach(array_keys($row) as $k)if(str_starts_with($k,'field_')&&$k!=='field_types')$cols[]=quoteColumn($k).' LONGTEXT';
        $db->exec("CREATE TEMPORARY TABLE $table (".implode(',',$cols).",PRIMARY KEY(financial_year,record_id)) ENGINE=InnoDB");
    }
    $db->beginTransaction();
    $sql="INSERT INTO $table (".implode(',',array_map('quoteColumn',array_keys($row))).") VALUES (".implode(',',array_fill(0,count($row),'?')).")";
    $db->prepare($sql)->execute(array_values($row));
    McpAccounting::verifyStored($db,$table,$fy,$id,$record);
    $db->commit();
    $loaded=loadRecordById($db,$table,$fy,$id);
    checkAccounting($loaded['total']==$total&&$loaded['id']===$id,'Round trip');
    checkAccounting(loadRecordById($db,$table,'FY 2025-26',$id)===null,'FY isolation');
    $db->beginTransaction();
    $db->prepare("UPDATE $table SET ".quoteColumn(fieldColumnName('total'))."='999' WHERE record_id=?")->execute([$id]);
    try{McpAccounting::verifyStored($db,$table,$fy,$id,$record);throw new LogicException('Corruption accepted');}
    catch(RuntimeException $error){$db->rollBack();}
    checkAccounting(loadRecordById($db,$table,$fy,$id)['total']==$total,'Rollback');
}
echo "PASS command contract, CSRF, invoice calculation, MySQL round trip, FY isolation and rollback\n";
