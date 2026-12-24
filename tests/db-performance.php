<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
define('BILLCRAFT_CALCULATION_TEST',true);
require __DIR__.'/../bill/api.php';
function checkLookup(bool $ok,string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
if (!getenv('BC_LOOKUP_DSN')) exit("Set BC_LOOKUP_DSN to run the isolated MySQL test.\n");
$db=new PDO(getenv('BC_LOOKUP_DSN'),getenv('BC_LOOKUP_USER'),getenv('BC_LOOKUP_PASSWORD') ?: '',
    [PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$name='lookup_fixture_'.bin2hex(random_bytes(6));
$db->exec("CREATE DATABASE $name CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
try {
    $db->exec("USE $name");
    foreach (['first','second'] as $key) {
        unset($GLOBALS['bc_idempotency_schema_ready']);
        bcBeginIdempotency($db,$name,'save_invoice',$key,[]);
        checkLookup(isset($GLOBALS['bc_idempotency_ctx']),'missing receipt');
        if ($key==='second') checkLookup(empty($GLOBALS['bc_idempotency_schema_ready']),'redundant receipt DDL');
        bcFinalizeIdempotency(200,['ok'=>true]);
    }
    createSchema($db,true);
    $fy='FY 2026-27';
    $db->beginTransaction();
    $write=function($amount)use($db,$fy){
        bcDeltaStore($db,$fy,'__invoice_due','bench',['id'=>'bench'],[
            ['metric'=>'receivables','bucket'=>'date','dimension'=>'2026-07-01','amount'=>$amount],
            ['metric'=>'unpaid_invoice_count','bucket'=>'date','dimension'=>'2026-07-01','amount'=>1],
        ]);
    };
    $writes=function()use($db){
        return array_sum($db->query("SHOW SESSION STATUS WHERE Variable_name IN ('Com_insert','Com_update','Com_delete')")->fetchAll(PDO::FETCH_KEY_PAIR));
    };
    $product=['name'=>'Paper','sku'=>'A','stock'=>20];
    $products=BILLCRAFT_TABLES['products'];
    bcSearchIndexUpsert($db,$products,$fy,'item',$product);
    $before=$writes();
    bcSearchIndexUpsert($db,$products,$fy,'item',['stock'=>10]+$product,$product);
    checkLookup($writes()-$before===1,'stock update rewrote lookup keys');
    bcSearchIndexUpsert($db,$products,$fy,'item',['name'=>'Pen']+$product,$product);
    checkLookup($db->query("SELECT lookup_key FROM billcraft_search_lookup WHERE record_id='item' AND is_name=1")->fetchColumn()==='Pen','stale lookup');
    $write(100);
    foreach([false,true] as $changed){
        $before=$writes();
        $start=hrtime(true);
        for($i=1;$i<=100;$i++)$write($changed?100+$i:100);
        $count=$writes()-$before;
        checkLookup($count===($changed?200:0),'unexpected SQL write count');
        printf("%s %d writes, %.1f ms\n",$changed?'changed':'unchanged',$count,(hrtime(true)-$start)/1e6);
        checkLookup(bcMasterTotalGet($db,$fy,'receivables')===($changed?200.0:100.0),'delta');
        checkLookup(bcMasterTotalGet($db,$fy,'unpaid_invoice_count')===1.0,'count');
    }
    bcDeltaStore($db,$fy,'__invoice_due','bench',null);
    checkLookup(bcMasterTotalGet($db,$fy,'receivables')===0.0,'delete');
    $db->rollBack();
    require_once __DIR__.'/../bill/NamedDatabase.php';
    if (!$db->query("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->fetchColumn(1)) {
        try {NamedDatabase::verifyTls($db);throw new LogicException('Accepted plaintext');}
        catch(RuntimeException $e){checkLookup(str_contains($e->getMessage(),'TLS'),'TLS check');}
    }
    recordAuditTrail($db,$fy,'INSERT','payments','receipt-1','TEST','Fixture');
    foreach (["DELETE FROM billcraft_audit_trail","UPDATE billcraft_audit_trail SET record_id='changed'"] as $sql) {
        try {$db->exec($sql); throw new LogicException('Audit mutation accepted');}
        catch(PDOException $e){checkLookup($e->getCode()==='45000','audit rejection');}
    }
    $table=BILLCRAFT_TABLES['payments'];
    $receipt=['id'=>'p1','inv'=>'i1','amount'=>100,'ref'=>'VNGP12345','date'=>'2026-04-01','method'=>'Cash'];
    ensureRecordColumns($db,$table,$receipt);
    $col=fieldColumnName('amount');
    checkLookup($db->query("SHOW COLUMNS FROM $table WHERE Field='$col'")->fetch(PDO::FETCH_ASSOC)['Type']==='decimal(30,6)','decimal amount');
    $col=fieldColumnName('inv');
    checkLookup($db->query("SHOW COLUMNS FROM $table WHERE Field='$col'")->fetch(PDO::FETCH_ASSOC)['Type']==='varchar(190)','typed ID');
    upsertRecord($db,$table,$fy,'p1',$receipt,true);
    try {upsertRecord($db,$table,$fy,'p2',['id'=>'p2']+$receipt,true);throw new LogicException('Duplicate reference');}
    catch (InvalidArgumentException $e){checkLookup(str_contains($e->getMessage(),'already recorded'),'duplicate guard');}
    checkLookup(bcReceiptTotals($db,$fy,['i1'])['i1']['paid']===100.0,'duplicate total');
    $products=BILLCRAFT_TABLES['products'];
    ensureRecordColumns($db,$products,['id'=>'a','name'=>'Apple']);
    foreach (['a'=>'Apple','b'=>'Apple','c'=>'Cherry'] as $id=>$label) {
        upsertRecord($db,$products,$fy,$id,['id'=>$id,'name'=>$label]);
    }
    bcSearchIndexBackfillBatch($db,$fy,'products');
    $next=BillCraftServerCalc::loadSuggestions($db,'products',$fy,'',25,'',true,true,20,['label'=>'Apple','id'=>'a']);
    checkLookup(array_column($next,'id')===['b','c'],'cursor ordering');
    bcDeltaBackfillJournalEntries($db,$fy);
    echo "Audit, payment replay, cursor, TLS and storage checks passed\n";
} finally {
    if ($db->inTransaction()) $db->rollBack();
    $db->exec("DROP DATABASE $name");
}
