<?php
if(PHP_SAPI!=='cli')exit;
define('BILLCRAFT_CALCULATION_TEST',true);
require __DIR__.'/../bill/api.php';
// Generate labels from production arithmetic, without opening a customer database.
for($i=1;$i<=320;$i++){
    $gross=10000+($i*1877)%90000+($i%97)/100;
    $rate=[0,8,10,12,5,6.5,11][$i%7];
    $pf=bcEmployeeContribution($gross,$rate);
    $tds=round($gross*(($i*11)%23)/100,2);
    $other=round(($i*47)%700+$i/100,2);
    $qty=1+$i%19;$unit=10+(($i*137)%20000)/100;
    $gstRate=[0,3,5,12,18,28][$i%6];
    [$base,$gst,$refund]=bcSupplierReturnTotals($qty,$unit,$gstRate);
    $tax=bcWithholdingTotals($base,$gstRate,round($base*(($i*3)%17)/100,2));
    $withheld=round($base*(($i*3)%17)/100,2);
    $cg=$i%2?0:round($gst/2,2);$sg=$i%2?0:round($gst-$cg,2);$ig=$i%2?$gst:0;
    $ret=calculateReturnSettlement($base,$cg,$sg,$ig,($i*29)%101);
    $row=[
       'preview_employee_pf'=>['monthlySalary'=>$gross,'rate'=>$rate,'contribution'=>$pf],
       'preview_payroll'=>['payroll'=>['gross'=>$gross,'salaryTds'=>$tds,'pfDeduction'=>$pf,
          'otherDeductions'=>$other,'net'=>bcPayrollNet($gross,$tds,$pf,$other)]],
       'preview_tds'=>$tax+['result'=>['amount'=>$withheld]],
       'preview_supplier_return'=>['calculation'=>['quantity'=>$qty,'unitRate'=>$unit,'taxable'=>$base,
          'gstRate'=>$gstRate,'gst'=>$gst,'refund'=>$refund]],
       'preview_gst_note_return'=>['preview'=>['total'=>$ret['gross'],'deduction'=>$ret['deduction'],
          'netTaxable'=>$ret['taxable'],'netCgst'=>$ret['cgst'],'netSgst'=>$ret['sgst'],'netIgst'=>$ret['igst'],'refund'=>$ret['refund']]],
       'get_loan_summary'=>['loans'=>['activeTotals'=>['principal'=>$gross,'interest'=>$other,'total'=>bcLoanOutstanding($gross,$other)]]]
    ];
    echo json_encode($row,JSON_THROW_ON_ERROR)."\n";
}
