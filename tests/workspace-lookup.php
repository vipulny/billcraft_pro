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
    createSchema($db,true);
    $fy='2026-27';
    $table=BILLCRAFT_TABLES['products'];
    $record=['id'=>'r1','name'=>'Tea','sku'=>'TEA1','extraBarcodes'=>[['code'=>'Z_9','qty'=>1]]];
    $encoded=encodeRecord($db,$fy,'r1',$record);
    checkLookup(!isset($encoded[fieldColumnName('id')]) && decodeRecord($db,$encoded)===$record,'ID round trip');
    ensureRecordColumns($db,$table,$record);
    upsertRecord($db,$table,$fy,'r1',$record);
    upsertRecord($db,$table,$fy,'r2',['id'=>'r2','name'=>'Tea cups']);
    upsertRecord($db,$table,'2027-28','r1',['id'=>'r1','name'=>'Other']);
    $db->exec("DELETE FROM billcraft_search_lookup WHERE financial_year='$fy'");
    bcSearchIndexBackfillBatch($db,$fy,'products');
    $find=fn($q,$offset=0,$limit=25)=>array_column(BillCraftServerCalc::loadSuggestions($db,'products',$fy,$q,$limit,'',true,true,$offset),'id');
    checkLookup($find('te')===['r1','r2'],'prefix and dedup');
    checkLookup($find('',1,1)===['r2'],'page');
    checkLookup($find('Z_')===['r1'] && !$find('Z%') && !$find('ea') && !$find('Other'),'literal, prefix and year');
    upsertRecord($db,$table,$fy,'r1',['id'=>'r1','name'=>'चाय']);
    checkLookup(!$find('Z_') && $find('चा')===['r1'],'rename');
    deleteRecord($db,$table,$fy,'r1');
    checkLookup(!$find('चा') && (int)$db->query("SELECT COUNT(*) FROM billcraft_search_lookup WHERE record_id='r1'")->fetchColumn()===1,'cascade');
    foreach ([
        ['customers',['name'=>'Rita','phone'=>'012345','email'=>'user@example.com','gstin'=>'06XYZ'],['ri','012','user@','06X']],
        ['suppliers',['name'=>'Store'],['st']],
        ['expenses',['party'=>'Fuel'],['fu']],
    ] as [$collection,$fields,$prefixes]) {
        $source=BILLCRAFT_TABLES[$collection];
        $row=['id'=>'party-1']+$fields;
        ensureRecordColumns($db,$source,$row);
        bcSearchIndexBackfillBatch($db,$fy,$collection);
        upsertRecord($db,$source,$fy,'party-1',$row);
        foreach ($prefixes as $prefix) {
            $matches=BillCraftServerCalc::loadSuggestions($db,$collection,$fy,$prefix,25,'',false,false,0);
            checkLookup(array_column($matches,'id')===['party-1'],"$collection $prefix");
        }
        checkLookup(loadRecordTableFields($db,$source,$fy,['id'])===[['id'=>'party-1']],'ID projection');
    }
    $db->beginTransaction();
    patchRecordFields($db,$table,$fy,'r2',['name'=>'Coffee']);
    checkLookup($find('co')===['r2'],'patch');
    $db->rollBack();
    checkLookup(!$find('co') && $find('tea')===['r2'],'rollback');
    $invoices=BILLCRAFT_TABLES['invoices'];
    $invoice=['id'=>'bill1','no'=>'INV-001','customer'=>'Rita','date'=>'2026-07-01','total'=>100,'items'=>[]];
    $invoice['lines']=$invoice['items']=[['pid'=>'r2','name'=>'Test','qty'=>1,'rate'=>100,'gst'=>0]];
    ensureRecordColumns($db,$invoices,$invoice);
    upsertRecord($db,$invoices,$fy,'bill1',$invoice);
    upsertRecord($db,$invoices,'2027-28','bill1',['customer'=>'Other','no'=>'WRONG']+$invoice);
    $raw=$db->query("SELECT * FROM $invoices WHERE financial_year='$fy'")->fetch(PDO::FETCH_ASSOC);
    checkLookup($raw[fieldColumnName('lines')]===null && $raw[fieldColumnName('items')]!==null,'duplicate lines');
    checkLookup(loadRecordById($db,$invoices,$fy,'bill1')==$invoice,'invoice round trip');
    checkLookup(loadRecordTableFields($db,$invoices,$fy,['lines'])===[['lines'=>$invoice['items']]],'lines only');
    checkLookup(loadRecentRecordTable($db,$invoices,$fy,['lines'])===[['lines'=>$invoice['items']]],'recent lines');
    foreach ([
        'payments'=>['invoiceNo'=>'INV-001','customerName'=>'Rita','amount'=>30,'method'=>'Cash'],
        'moves'=>['no'=>'INV-001','pid'=>'r2','type'=>'Sale','qty'=>-1,'rate'=>100,'gst'=>0],
    ] as $collection=>$data) {
        $source=BILLCRAFT_TABLES[$collection];
        $row=['id'=>'linked','inv'=>'bill1','date'=>'2026-07-01']+$data;
        ensureRecordColumns($db,$source,$row);
        upsertRecord($db,$source,$fy,'linked',$row,true,sourceInvoice:$invoice);
        $stored=$db->query("SELECT * FROM $source WHERE record_id='linked'")->fetch(PDO::FETCH_ASSOC);
        $labels=$collection==='payments'?['invoiceNo'=>'INV-001','customerName'=>'Rita']:['no'=>'INV-001'];
        foreach ($labels as $field=>$value) {
            checkLookup($stored[fieldColumnName($field)]===null,"duplicate $collection.$field");
        }
        checkLookup(loadRecordById($db,$source,$fy,'linked')==$row,"read $collection");
        checkLookup(loadRecordTableFields($db,$source,$fy,array_keys($labels))==[$labels],"project $collection");
        checkLookup(loadRecentRecordTable($db,$source,$fy,array_keys($labels))==[$labels],"recent $collection");
        checkLookup(loadRecordsByFieldValues($db,$source,$fy,['inv'=>['bill1']])==[$row],"by invoice $collection");
        checkLookup(BillCraftServerCalc::loadPaginatedTable($db,$source,$fy,1,25)['records']==[$row],"page $collection");
        bcSearchIndexBackfillBatch($db,$fy,$collection);
        checkLookup(BillCraftServerCalc::loadPaginatedTable($db,$source,$fy,1,25,'INV')['records']==[$row],"search $collection");
    }
    foreach ([true,false] as $streaming) {
        $moves=iterator_to_array(iterateServerFifoMoves($db,$fy,['r2'],$streaming));
        checkLookup(count($moves)===1 && $moves[0][1]['qty']===-1,'FIFO link');
    }
    $db->beginTransaction();
    patchRecordFields($db,$invoices,$fy,'bill1',[],['items']);
    $patched=loadRecordById($db,$invoices,$fy,'bill1');
    checkLookup(!isset($patched['items']) && $patched['lines']===$invoice['lines'],'remove items only');
    patchRecordFields($db,BILLCRAFT_TABLES['payments'],$fy,'linked',[],['customerName']);
    $receipt=loadRecordById($db,BILLCRAFT_TABLES['payments'],$fy,'linked');
    checkLookup(!isset($receipt['customerName']) && $receipt['invoiceNo']==='INV-001','detach label');
    $db->rollBack();
    checkLookup(loadRecordById($db,$invoices,$fy,'bill1')==$invoice,'invoice rollback');
    $legacy=['id'=>'legacy','inv'=>'bill1','customerName'=>'Historical','invoiceNo'=>'OLD','amount'=>5,'date'=>'2026-07-01'];
    upsertRecord($db,BILLCRAFT_TABLES['payments'],$fy,'legacy',$legacy);
    checkLookup(loadRecordById($db,BILLCRAFT_TABLES['payments'],$fy,'legacy')==$legacy,'distinct historical labels');
    $paymentTable=BILLCRAFT_TABLES['payments'];
    $extra=['id'=>'old','invoiceId'=>'bill1','method'=>'Cash','amount'=>10.25,'date'=>'2026-07-01'];
    ensureRecordColumns($db,$paymentTable,$extra);
    $db->beginTransaction();
    $header=bcPaymentHeader($db,$fy,'bill1',true);
    checkLookup($header['customer']==='Rita' && !isset($header['items'],$header['lines']),'compact payment header');
    upsertRecord($db,$paymentTable,$fy,'old',$extra);
    upsertRecord($db,$paymentTable,$fy,'both',['id'=>'both','inv'=>'bill1','method'=>'UPI','amount'=>4.75]+$extra);
    upsertRecord($db,$paymentTable,$fy,'other',['id'=>'other','inv'=>'bill2','amount'=>500]+$extra);
    upsertRecord($db,$paymentTable,'2027-28','old',$extra);
    $totals=bcReceiptTotals($db,$fy,['bill1'],true);
    checkLookup($totals===['bill1'=>['paid'=>50.0,'cash'=>40.25]],'ID, cash, year and legacy fallback');
    checkLookup(bcInvoiceRecordedBalance($db,$fy,$header,'bill1')['amountDue']===50.0,'principal balance');
    checkLookup(bcInvoiceRecordedBalance($db,$fy,['tds194qAmount'=>2]+$header,'bill1')['amountDue']===48.0,'TDS calculation');
    upsertRecord($db,$paymentTable,$fy,'final',['id'=>'final','inv'=>'bill1','amount'=>50]+$extra);
    checkLookup(bcInvoiceRecordedBalance($db,$fy,$header,'bill1')['amountDue']===0.0,'full payment');
    checkLookup(!BillCraftServerCalc::loadPaginatedTable($db,$invoices,$fy,1,25,'','record_id','DESC',false,'Open')['records'],'no open balance');
    $db->rollBack();
    checkLookup(bcReceiptTotals($db,$fy,['bill1'])['bill1']['paid']===35.0,'receipt rollback');
    $notes=BILLCRAFT_TABLES['creditNotes'];
    $note=['id'=>'cn1','origInvId'=>'bill2','origInv'=>'INV-001','type'=>'Credit Note','total'=>6,'date'=>'2026-07-01'];
    ensureRecordColumns($db,$notes,$note);
    $db->beginTransaction();
    upsertRecord($db,$notes,$fy,'cn1',$note);
    checkLookup(bcDeltaInvoiceCredit($db,$fy,$header)===0.0,'other invoice with same number');
    upsertRecord($db,$notes,$fy,'cn2',['id'=>'cn2','origInvId'=>'bill1']+$note);
    checkLookup(bcInvoiceRecordedBalance($db,$fy,$header,'bill1')['amountDue']===59.0,'credit by invoice ID');
    $db->rollBack();
    echo "Workspace lookup passed\n";
} finally {
    if ($db->inTransaction()) $db->rollBack();
    $db->exec("DROP DATABASE $name");
}
