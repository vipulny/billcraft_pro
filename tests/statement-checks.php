<?php
declare(strict_types=1);

// Exercise the report audit against in-memory records, without touching a company database.
require_once __DIR__ . '/../bill/StatementChecks.php';
const BILLCRAFT_TABLES = ['invoices'=>'invoices','moves'=>'moves','products'=>'products'];
const BILLCRAFT_DB_BATCH_SIZE = 200;
function bcLedgerProjectionRevision(){return 1;}
function bcReportCacheGet(){return null;}
function bcReportCachePut(){}
function bcDeltaRelatedProductId($item){return $item['pid'] ?? $item['productId'] ?? '';}
function loadRecordTableChunks(){yield from $GLOBALS['bills'];}
function loadRecordsByIds(){return [['id'=>'p','name'=>'Tea']];}
function loadRecordsByFieldValues(){return $GLOBALS['moves'];}
function check(bool $ok, string $description): void {
    if (!$ok) throw new RuntimeException($description);
}
$db = new class extends PDO { public function __construct(){} };
$day = '2025-03-15';
$line = ['name'=>'Tea','qty'=>20,'pid'=>'p','total'=>2000];
$bill = ['date'=>$day,'id'=>'i','no'=>'INV-1','items'=>[$line,['qty'=>10,'total'=>1200]+$line]];
$move = ['date'=>$day,'type'=>'Sale','qty'=>-30,'cost'=>1800,'inv'=>'i','productId'=>'p'];
$bills = [$bill, ['invType'=>'Proforma Invoice','id'=>'pf']+$bill,
    ['documentStatus'=>'cancelled','id'=>'cancel']+$bill, ['openingBalance'=>true,'id'=>'open']+$bill];
$moves = [$move];
$audit = fn() => StatementChecks::invoices($db,'FY 2024-25',$day);
check($audit()['count'] === 0, 'Valid FIFO sale must pass');
$moves = [['buy'=>60] + array_diff_key($move, ['cost'=>true])];
check($audit()['count'] === 0, 'Negative stock quantity with a unit purchase cost is valid');
$moves = [['qty'=>-20]+$move,['qty'=>-10]+$move];
check($audit()['count'] === 0, 'Multiple movements for one product');
$moves = [['qty'=>-20,'cost'=>0,'no'=>'INV-2']+$move];
$reason = $audit()['rows'][0]['reason'];
foreach (['stock deducted 20','missing sale cost','number differs'] as $text) check(str_contains($reason,$text), $text);
$moves = [];
check(str_contains($audit()['rows'][0]['reason'],'stock deducted 0'), 'Missing stock');
$bills = [['items'=>[['pid'=>'']+$line]]+$bill];
$old = $audit()['rows'][0];
check($old['amount'] === 2000.0 && $old['no'] === 'INV-1' && $old['name']==='Tea' && str_contains($old['reason'],'No product'), 'Legacy item');
$bills = [['items'=>[['pid'=>'deleted']+$line]]+$bill];
check(str_contains($audit()['rows'][0]['reason'],'missing from register'), 'Deleted product');
$bills = [$bill,['id'=>'i2']+$bill];
check(in_array('Duplicate invoice number', array_column($audit()['rows'],'reason'),true), 'Duplicate number');
$pay = ['unpaidSalaryTotal'=>500];
$expense = ['expenseBreakdown'=>[['name'=>'Salary','amount'=>500]]];
check(StatementChecks::salary($pay,500,$expense)['payable'] === 500.0, 'No duplicate salary');
check(StatementChecks::salary($pay,0,$expense)['payable'] === 500.0, 'Accrued salary');
check(StatementChecks::salary(['register'=>[['salaryDue'=>500]]],0,[]) === ['payable'=>0.0,'scheduled'=>500.0], 'Estimates remain separate');
echo "Statement checks passed\n";
