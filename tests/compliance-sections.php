<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
define('BILLCRAFT_CALCULATION_TEST',true);
require __DIR__.'/../bill/api.php';
set_exception_handler(static function(Throwable $error): void {
    fwrite(STDERR, (string)$error);
    exit(1);
});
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
    $fy='FY 2026-27';
    $table=BILLCRAFT_TABLES['invoices'];
    $record=['id'=>'i1','no'=>'A1','date'=>'2026-07-02','customer'=>'Example','total'=>60000,
        'taxable'=>60000,'items'=>[['name'=>'Goods','qty'=>1,'rate'=>60000,'hsn'=>'1001']]];
    ensureRecordColumns($db,$table,$record);
    upsertRecord($db,$table,$fy,'i1',$record);
    $note=['id'=>'c1','date'=>'2026-07-03','type'=>'Credit Note','origInvId'=>'i1','taxable'=>100,'gstAmt'=>18,'gstRate'=>18];
    ensureRecordColumns($db,BILLCRAFT_TABLES['creditNotes'],$note);
    upsertRecord($db,BILLCRAFT_TABLES['creditNotes'],$fy,'c1',$note);
    $notes=BillCraftServerCalc::gstNotesOnly($db,$fy,null,null);
    $gst=BillCraftServerCalc::calculateGstSummary($db,$fy);
    checkLookup($notes===$gst['noteTotals'] && $notes['creditGst']===18.0,'GST notes mismatch');
    $directory=BillCraftServerCalc::calculateSupplierLedger($db,$fy,'directory');
    $tracker=BillCraftServerCalc::calculateSupplierLedger($db,$fy,'msme');
    checkLookup(isset($directory['ledger']) && !isset($directory['msmeAlertEntries']),'Directory received tracker');
    checkLookup(isset($tracker['msmeAlertEntries']) && !isset($tracker['ledger']),'Tracker received directory');
    $loss=BillCraftServerCalc::calculateExpenseSummary($db,$fy,null,null,true);
    checkLookup(isset($loss['lossCount']) && !isset($loss['expenses']),'Loss read included expense list');
    $get=fn($section)=>BillCraftServerCalc::calculateComplianceSummary($db,$fy,1,25,$section);
    $hsn=$get('hsn');
    $eway=$get('eway');
    $hub=$get('hub');
    $full=$get('full');
    checkLookup(array_keys($hsn)===['hsnSummary'] && count($hsn['hsnSummary'])===2,'Unexpected HSN details');
    checkLookup(count($eway['highValueInvoices'])===1 && $eway['missingEwayCount']===1,'E-way totals missing');
    checkLookup(!isset($eway['hsnSummary']) && !isset($eway['sec269stCount']),'E-way included unrelated data');
    checkLookup(!isset($hub['hsnSummary']) && !isset($hub['highValueInvoices']),'Hub contains detail rows');
    checkLookup($hub['hsnCount']===2 && $hub['cdnurCount']===1 && $hub['missingEwayCount']===1 && $hub['b2cCount']===1,'Summary totals');
    foreach ([$hsn,$eway,$hub] as $projection) {
        foreach ($projection as $key=>$value) {
            if (isset($full[$key])) checkLookup($value===$full[$key],"Export mismatch for $key");
        }
    }
    checkLookup($get('hsn')==$hsn && $get('eway')==$eway,'Cross-section cache reuse');
    echo "Compliance projections and export parity passed.\n";
} finally {
    $db->exec("DROP DATABASE $name");
}
