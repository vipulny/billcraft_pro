<?php
if (PHP_SAPI !== 'cli') exit;
$source = file_get_contents(__DIR__.'/../bill/api.php');
if (!preg_match('/^function allocateInvoiceItemsByFifoServer\(.*?^}/ms',$source,$match)) throw new Exception('Missing allocator');
eval($match[0]);
function bcBusinessStep() {}
function bcLedgerProjectionRevision() { return 1; }
function loadServerFifoContext() {
    return ['products'=>['p'=>['id'=>'p','name'=>'Tea','gst'=>18]]];
}
if (!preg_match('/^function invoiceFifoBatches\(.*?^}/ms',$source,$match)) throw new Exception('Missing stock check');
eval($match[0]);
function billcraftSchemaCacheKey() {return null;}
function iterateServerFifoMoves() {
    yield ['p',['type'=>'Purchase','qty'=>35]];
    yield ['p',['type'=>'Sale','qty'=>-5,'inv'=>'old']];
}
function buildServerFifoBatches($product,$moves) {
    foreach ($moves() as $move) {}
    return ['batches'=>[
        ['batchId'=>'a','remaining'=>20,'sale'=>100,'buy'=>50],
        ['batchId'=>'b','remaining'=>10,'sale'=>120,'buy'=>70],
        ['batchId'=>'c','remaining'=>5,'sale'=>100,'buy'=>60],
    ]];
}
$db = new class extends PDO {function __construct(){}};
$line=['pid'=>'p','name'=>'Tea','qty'=>35];
foreach ([true,false] as $preview) {
    $rows=allocateInvoiceItemsByFifoServer($db,'FY 2025-26',[$line],'old','',$preview);
    if (count($rows)!==2 || $rows[0]['qty']!=25 || $rows[0]['buy']!=52 || $rows[1]['qty']!=10 ||
        $rows[1]['rate']!=120 || $rows[0]['rate']!=100) throw new Exception('FIFO grouping or cost incorrect');
    try {
        allocateInvoiceItemsByFifoServer($db,'FY 2025-26',[$line,['qty'=>1]+$line],'old','',$preview);
        throw new Exception('Allowed excess sale');
    } catch (InvalidArgumentException $e) {
        if (!str_contains($e->getMessage(),'Insufficient stock')) throw $e;
    }
}
try {
    allocateInvoiceItemsByFifoServer($db,'FY 2025-26',[$line]);
    throw new Exception('Ignoring an existing sale would overbook current stock');
} catch (InvalidArgumentException $e) {
    if (!str_contains($e->getMessage(),'Available units: 30')) throw $e;
}
allocateInvoiceItemsByFifoServer($db,'FY 2025-26',[['ret'=>5]+$line]);
echo "FIFO checks passed\n";
