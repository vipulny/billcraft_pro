<?php
// Run from the CLI without dispatching the HTTP endpoint or opening a database.
if (PHP_SAPI !== 'cli') exit;
require __DIR__ . '/../bill/InvoiceMath.php';
require __DIR__ . '/../bill/TaxRateRepository.php';
$source = file_get_contents(__DIR__ . '/../bill/api.php');
$calcSource = file_get_contents(__DIR__ . '/../bill/rw/calc_lib.php');
foreach ([
    'bcDeltaNumber','bcDeltaDate','bcDeltaComputeBase','bcDeltaAdd','bcDeltaAccount','bcCanonicalCashBankType',
    'bcResolveIndianStateCode','bcGstinChecksumValid','calculateInvoiceServerPayload',
    'bcWithholdingTotals','bcInvoiceReturnAmounts','bcSupplierReturnTotals','bcPayrollNet',
    'bcYearMonthBounds','bcNextYearMonth','bcEvaluateEmployeeSalaryCycle','bcPayrollPfOutstanding',
    'bcDashboardPfDue','bcAllocatablePf','bcStatutoryIncomeTaxRound','bcTaxSettlement',
    'bcTaxDepreciationBlock','bcLoanOutstanding',
    'bcTdsDelayInterest','calculateSalaryTdsServer','calculateWithholdingServer','tdsRuleToApiRow'
] as $name) {
    if (!preg_match("/^function $name\\(.*?^}/ms", $source, $match)) throw new Exception($name);
    eval($match[0]);
}
if (!preg_match('/^    public static function calculatePayrollSummary.*?^    }/ms', $calcSource, $match)) throw new Exception('Missing payroll');
eval('class Reports {'.$match[0].'}');
const BILLCRAFT_DB_BATCH_SIZE = 100;
const BILLCRAFT_TABLES = ['employees'=>'employees','payroll'=>'payroll','openingBalances'=>'opening','moves'=>'moves','creditNotes'=>'creditNotes','purchases'=>'purchases','fixedAssets'=>'fixedAssets','tdsEntries'=>'tdsEntries'];
function bcBusinessStep() {}
function seedDefaultTdsRules() {}
function bcPriorTdsEntryTotals() { return [0.0, 0.0]; }
function loadRecordTable($pdo, $table) { return $GLOBALS[$table] ?? []; }
function loadRecordTableChunks($pdo, $table, $fy, $size, $fields) {
    yield from loadRecordTableFields($pdo, $table, $fy, $fields);
}
function loadRecordTableFields($pdo, $table, $fy, $fields) {
    return array_map(fn($r)=>array_intersect_key($r,array_flip($fields)), $GLOBALS[$table] ?? []);
}
function checkAmount($actual, $expected) {
    if (!is_numeric($actual) || !is_finite($actual) || abs($actual-$expected)>0.000001) {
        throw new Exception("Expected $expected, got $actual");
    }
}
$fy='FY 2024-25';
$db=new class extends PDO{function __construct(){}};
$employees=[['id'=>'emp','name'=>'A','salary'=>10000,'status'=>'active','activeCycleStartMonth'=>'2024-04']];
$payroll=[['date'=>'2024-04-30','month'=>'2024-04','employeeId'=>'emp','gross'=>10000,'net'=>8600,'pfDeduction'=>1200,'salaryTds'=>200,'pfPayments'=>[['amount'=>400,'type'=>'epfo','date'=>'2024-05-01']]]];
$opening=[['pfPayable'=>50]];
foreach (['2024-04-30'=>1250,'2024-05-01'=>850] as $date=>$expected) {
    $p = Reports::calculatePayrollSummary($db,$fy,$date);
    checkAmount($p['pfPayable'],$expected);
    checkAmount(bcDashboardPfDue($db,$fy,$date),$expected);
    checkAmount($p['register'][0]['pfOutstanding'],$expected-50);
    checkAmount($p['totalTds'],200);
    checkAmount($p['totalNetPay'],bcPayrollNet(10000,200,1200,0));
}
checkAmount(bcAllocatablePf($payroll[0],'2024-04-29'),0);
checkAmount(bcAllocatablePf($payroll[0],'2024-04-30'),800);
$payroll[] = ['employee'=>'a','payDate'=>'2024-05-31','gross'=>10000,'netPay'=>8950,'epf'=>1000,'employer_epf'=>600,'tds'=>50];
$p = Reports::calculatePayrollSummary($db,$fy);
checkAmount($p['totalTds'],250);
checkAmount($p['pfPayable'],2450);
checkAmount($p['register'][0]['netPaid'],17550);
checkAmount($p['register'][0]['entries'],2);
foreach (['2023-01'=>120000,'2025-04'=>0] as $start=>$expected) {
    $cycle = bcEvaluateEmployeeSalaryCycle(['status'=>'active','salary'=>10000,'activeCycleStartMonth'=>$start],[],$fy,'2025-03-31');
    checkAmount($cycle['salaryDue'],$expected);
}
foreach (['09','27'] as $place) foreach ([0,5,12,18,28] as $rate)
foreach (['Yes','No'] as $rcm) foreach (['inclusive','exclusive'] as $mode)
foreach (['Tax Invoice','Bill of Supply'] as $type) {
    $input = ['date'=>'2024-05-02','place'=>$place,'invType'=>$type,'rcm'=>$rcm,
        'items'=>[['name'=>'A','qty'=>4,'ret'=>1,'rate'=>100,'disc'=>10,'gst'=>$rate]],
        'transportChargeApplied'=>'Yes','transportChargeAmount'=>118,'transportGstRate'=>18,'transportAmountMode'=>$mode];
    $r = calculateInvoiceServerPayload($input,['code'=>'09']);
    $exempt = $type === 'Bill of Supply';
    $base = 270 + (!$exempt && $mode === 'inclusive' ? 100 : 118);
    $gst = $exempt ? 0 : 2.7*$rate + ($mode === 'inclusive' ? 18 : 21.24);
    checkAmount($r['taxable'],$base);
    checkAmount($r['igst'],$place==='27' ? $gst : 0);
    checkAmount($r['cgst']+$r['sgst'],$place==='09' ? $gst : 0);
    checkAmount($r['rawTotal'],$base+($rcm==='Yes' ? 0 : $gst));
    checkAmount($r['total'],$r['rawTotal']+$r['roundOff']);
}
foreach (['Sale'=>1800,'Customer Return'=>-1800,'Damaged'=>1800,'Supplier Return'=>-1800] as $type=>$cost) {
    $move = ['date'=>'2024-04-30','type'=>$type,'qty'=>$type==='Customer Return' ? 30 : -30,'buy'=>60];
    checkAmount(bcDeltaComputeBase('moves',$move)[0]['amount'],$cost);
}
$amounts = array_column(bcDeltaComputeBase('payroll',$payroll[1]),'amount','metric');
checkAmount($amounts['account_flow'],-8950);
checkAmount($amounts['pf_payable'],1600);
$refund = 0;
for ($i=0;$i<3;$i++) {
    $refund += array_sum(bcInvoiceReturnAmounts(['rate'=>99.99,'disc'=>10,'gst'=>18],1,3,false,$i));
}
// 269.97 * 9% = 24.2973 -> CGST 24.30 + SGST 24.30 = 48.60 -> total 318.57
checkAmount($refund,318.57);
// Legacy saved invoice line with explicit unequal CGST/SGST must stay unchanged.
$legacyRefund = 0;
for ($i=0;$i<3;$i++) {
    $legacyRefund += array_sum(bcInvoiceReturnAmounts(['taxable'=>269.97,'cgstAmount'=>24.30,'sgstAmount'=>24.29,'igstAmount'=>0.0],1,3,false,$i));
}
checkAmount($legacyRefund,318.56);
checkAmount(bcSupplierReturnTotals(3,100,18)[2],354);
checkAmount(bcWithholdingTotals(100.10,18,10.01)['netPayable'],108.11);
checkAmount(bcLoanOutstanding(1000,32.50),1032.50);
checkAmount(bcTaxSettlement(1000,1100,20)['refundable'],80);
$end = new DateTimeImmutable('2025-03-31');
foreach ([179=>150,178=>75] as $days=>$expected) {
    $block = bcTaxDepreciationBlock(['rate'=>15,'additions'=>1000],$end->modify("-$days days"),$end);
    checkAmount($block['dep'],$expected);
}

// 1. Salary TDS without PAN (FY 2026-27): max(20%, annualTax / annualGross), no cess on 20%.
$noPanMid = calculateSalaryTdsServer(['gross'=>250000,'tdsApplicable'=>'Yes','tdsRegime'=>'new','pan'=>''], 'FY 2026-27');
if (!$noPanMid['sec206aa']) throw new Exception('Expected sec206aa=true for ₹2,50,000 monthly without PAN');
checkAmount($noPanMid['appliedRate'], 20.0);
checkAmount($noPanMid['salaryTds'], 50000.0);

$noPanLow = calculateSalaryTdsServer(['gross'=>30000,'tdsApplicable'=>'Yes','tdsRegime'=>'new','pan'=>''], 'FY 2026-27');
if ($noPanLow['sec206aa']) throw new Exception('Expected sec206aa=false below basic exemption limit');
checkAmount($noPanLow['salaryTds'], 0.0);

$noPanHigh = calculateSalaryTdsServer(['gross'=>1000000,'tdsApplicable'=>'Yes','tdsRegime'=>'new','pan'=>''], 'FY 2026-27');
$expectedAvgRate = $noPanHigh['annualTax'] * 100 / $noPanHigh['projectedAnnualGross'];
if ($expectedAvgRate <= 20.0) throw new Exception('Expected high salary avg rate > 20%');
checkAmount($noPanHigh['appliedRate'], round($expectedAvgRate, 4));
checkAmount($noPanHigh['salaryTds'], round(1000000 * $expectedAvgRate / 100, 2));

// FY 2025-26 sanity check with valid PAN (new regime zero tax up to ₹12L taxable)
$fy25Zero = calculateSalaryTdsServer(['gross'=>100000,'tdsApplicable'=>'Yes','tdsRegime'=>'new','pan'=>'ABCDE1234F'], 'FY 2025-26');
checkAmount($fy25Zero['salaryTds'], 0.0);

// 2. TDS late deposit interest: TRACES calendar-month-touched rule.
$lateDep = bcTdsDelayInterest(100000.0, new DateTimeImmutable('2026-05-31'), new DateTimeImmutable('2026-05-31'), new DateTimeImmutable('2026-06-07'), new DateTimeImmutable('2026-07-10'));
checkAmount($lateDep['monthsAfterDeduction'], 3);
checkAmount($lateDep['depositInterest'], 4500.0);
checkAmount($lateDep['total'], 4500.0);
$onTimeDep = bcTdsDelayInterest(100000.0, new DateTimeImmutable('2026-05-31'), new DateTimeImmutable('2026-05-31'), new DateTimeImmutable('2026-06-07'), new DateTimeImmutable('2026-06-07'));
checkAmount($onTimeDep['monthsAfterDeduction'], 0);
checkAmount($onTimeDep['depositInterest'], 0.0);
checkAmount($onTimeDep['total'], 0.0);

// 3. Section 194-IA property purchase TDS (>= ₹50 lakh, every installment).
$moves = $creditNotes = $purchases = $fixedAssets = $tdsEntries = [];
$tdsDb = new class extends PDO {
    function __construct() {}
    #[\ReturnTypeWillChange]
    function prepare($query, $options = []) {
        return new class extends PDOStatement {
            #[\ReturnTypeWillChange]
            function execute($params = null) { return true; }
            #[\ReturnTypeWillChange]
            function fetch($mode = PDO::FETCH_DEFAULT, $cursorOrientation = PDO::FETCH_ORI_NEXT, $cursorOffset = 0) {
                return [
                    'id'=>'194IA-asset','financial_year'=>'FY 2026-27','category'=>'asset','section'=>'194IA',
                    'description'=>'Purchase of immovable property','rate'=>1.00,
                    'single_payment_threshold'=>5000000,'aggregate_threshold'=>0,'threshold_mode'=>'full',
                    'minimum_payer_turnover'=>0,'statutory_section'=>'393(1) [Table: Sl. No. 3(i)]',
                    'is_verified'=>1,'is_default'=>1,'updated_at'=>'2026-04-01 00:00:00',
                ];
            }
        };
    }
};
$iaExact = calculateWithholdingServer($tdsDb, 'FY 2026-27', [], 'asset', '194IA', 'Seller A', 'ABCDE1234F', '2026-05-01', 5000000.0);
checkAmount($iaExact['amount'], 50000.0);
$iaInst = calculateWithholdingServer($tdsDb, 'FY 2026-27', [], 'asset', '194IA', 'Seller A', 'ABCDE1234F', '2026-05-01', 2000000.0, 6000000.0);
checkAmount($iaInst['amount'], 20000.0);
$iaBelow = calculateWithholdingServer($tdsDb, 'FY 2026-27', [], 'asset', '194IA', 'Seller A', 'ABCDE1234F', '2026-05-01', 2000000.0, 4999999.0);
checkAmount($iaBelow['amount'], 0.0);

// 4. Equal CGST & SGST on intra-state supplies (₹100.10 @ 5% => ₹2.50 + ₹2.50 = ₹5.00).
$eqInput = ['date'=>'2026-05-02','place'=>'09','invType'=>'Tax Invoice','rcm'=>'No',
    'items'=>[['name'=>'A','qty'=>1,'ret'=>0,'rate'=>100.10,'disc'=>0,'gst'=>5]],
    'transportChargeApplied'=>'No','transportChargeAmount'=>0,'transportGstRate'=>0,'transportAmountMode'=>'exclusive'];
$eqRes = calculateInvoiceServerPayload($eqInput, ['code'=>'09']);
checkAmount($eqRes['cgst'], 2.50);
checkAmount($eqRes['sgst'], 2.50);
checkAmount($eqRes['gst'], 5.00);
$repoEq = \BillCraft\Tax\TaxRateRepository::calculate(100.10, 5.0, 0.0, false);
checkAmount($repoEq['cgst'], 2.50);
checkAmount($repoEq['sgst'], 2.50);
checkAmount($repoEq['totalTax'], 5.00);
// Legacy saved invoice (unequal ₹2.51 / ₹2.50) must still pass verification when un-tagged or legacy_combined.
$legacyInvInput = $eqInput;
$legacyInvInput['gstSplitMode'] = 'legacy_combined';
$legacyInvRes = calculateInvoiceServerPayload($legacyInvInput, ['code'=>'09']);
checkAmount($legacyInvRes['cgst'], 2.51);
checkAmount($legacyInvRes['sgst'], 2.50);
$legacyUntagged = $legacyInvRes;
unset($legacyUntagged['gstSplitMode']);
InvoiceMath::verify($eqInput, $legacyUntagged);
$tamperedEqual = $legacyUntagged;
$tamperedEqual['gstSplitMode'] = 'equal_half';
$rejected = false;
try { InvoiceMath::verify($eqInput, $tamperedEqual); } catch (RuntimeException $e) { $rejected = true; }
if (!$rejected) throw new Exception('Expected equal_half verification to reject unequal CGST/SGST');

echo "Accounting checks passed including 80 invoice combinations, 206AA salary, TRACES interest, 194IA, and equal CGST/SGST\n";
