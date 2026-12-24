<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' && !defined('BILLCRAFT_INTERNAL_RW')) {
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store, max-age=0');
    exit('<!doctype html><html lang="en"><head><meta charset="utf-8"><title>404 Not Found</title></head><body><h1>404 Not Found</h1></body></html>');
}
// Write handlers never mutate $_SESSION; release the PHP session lock early so concurrent users do not serialize.
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}
    if ($action === 'save_customer') {
        $financialYear=financialYearFrom($request); $database=(string)($_SESSION['billcraft_mysql_database']??'');
        if($database===''||!accountAuthenticatedFor($database))respond(401,['ok'=>false,'error'=>'Sign in to this database before saving customers.']);
        if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
        $customer=$request['customer']??null; if(!is_array($customer))throw new InvalidArgumentException('Customer data is required.');
        $id=trim((string)($customer['id']??'')); $name=trim((string)($customer['name']??'')); $pan=strtoupper(trim((string)($customer['pan']??''))); $gstin=strtoupper(trim((string)($customer['gstin']??'')));
        if($name==='')throw new InvalidArgumentException('Customer name is required.');
        if($pan!==''&&!preg_match('/\A[A-Z]{5}[0-9]{4}[A-Z]\z/',$pan))throw new InvalidArgumentException('Enter a valid 10-character customer PAN.');
        if(($customer['tds194qEligible']??false)===true&&$pan==='')throw new InvalidArgumentException('A valid customer PAN is required for Section 194Q eligibility.');
        if($gstin!==''&&!preg_match('/\A[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]\z/',$gstin))throw new InvalidArgumentException('Customer GSTIN format is invalid.');
        $stateInput = trim((string)($customer['state'] ?? ''));
        $state = bcResolveIndianStateCode($stateInput);
        if ($stateInput !== '' && $state === '') throw new InvalidArgumentException('Choose a valid customer state or union territory.');
        if ($state === '' && $gstin !== '') $state = bcResolveIndianStateCode(substr($gstin, 0, 2));
        if ($state === '') throw new InvalidArgumentException('Customer State / UT is required.');
        $pdo=databaseConnection($database,$config); createSchema($pdo); $existing=$id!==''?loadRecordById($pdo,BILLCRAFT_TABLES['customers'],$financialYear,$id):loadRecordByNormalizedField($pdo,BILLCRAFT_TABLES['customers'],$financialYear,'name',$name);
        if ($isClientUser && ($id !== '' || $existing !== null)) {
            respond(403, ['ok' => false, 'error' => 'क्लाइंट केवल नया ग्राहक जोड़ सकते हैं। मौजूदा ग्राहक में संपादन की अनुमति नहीं है। सुधार के लिए सपोर्ट डेस्क में ओनर से संपर्क करें।']);
        }
        $customer=array_merge($existing??[],$customer,['id'=>$id!==''?$id:(string)($existing['id']??bin2hex(random_bytes(12))),'name'=>$name,'pan'=>$pan,'gstin'=>$gstin]);
        if (array_key_exists('state', $request['customer'])) {
            $customer['state'] = $state !== '' ? $state : bcResolveIndianStateCode(substr($gstin, 0, 2));
        }
        ensureRecordColumns($pdo,BILLCRAFT_TABLES['customers'],$customer); upsertRecord($pdo,BILLCRAFT_TABLES['customers'],$financialYear,(string)$customer['id'],$customer,$existing===null&&$id==='');
        recordAuditTrail($pdo,$financialYear,'customers',(string)$customer['id'],$existing?'UPDATE':'INSERT',$existing,$customer,'Customer saved: '.$customer['name']);
        respond(200,['ok'=>true,'customer'=>$customer,'message'=>'Customer saved.']);
    }

    if ($action === 'save_stock_movement') {
        $financialYear=financialYearFrom($request);$database=(string)($_SESSION['billcraft_mysql_database']??'');
        if($database===''||!accountAuthenticatedFor($database))respond(401,['ok'=>false,'error'=>'Sign in before recording stock movements.']);
        if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
        $input=$request['movement']??[];if(!is_array($input))throw new InvalidArgumentException('Stock movement data is required.');
        $pdo=databaseConnection($database,$config);createSchema($pdo);$pid=(string)($input['productId']??'');$product=loadRecordById($pdo,BILLCRAFT_TABLES['products'],$financialYear,$pid);if(!$product)throw new InvalidArgumentException('Product was not found in the active financial year.');
        $type=(string)($input['type']??'');$qty=(float)($input['quantity']??0);$date=(string)($input['date']??'');$buy=max(0.0,(float)($input['buy']??$product['buy']??0));$sale=max(0.0,(float)($input['sale']??$product['sale']??0));$gst=max(0.0,(float)($input['gst']??0));$method=(string)($input['method']??'Cash');$ref=trim((string)($input['reference']??''));$supplierName=trim((string)($input['supplierName']??''));$supplierPan=strtoupper(trim((string)($input['supplierPan']??'')));$supplierState=str_pad(trim((string)($input['supplierState']??'')),2,'0',STR_PAD_LEFT);$section=strtoupper(trim((string)($input['tdsSection']??'NONE')));$itc=($input['itcPaid']??false)===true;if($supplierState!=='00'&&!preg_match('/\\A(?:01|02|03|04|05|06|07|08|09|10|11|12|13|14|15|16|17|18|19|20|21|22|23|24|26|27|29|30|31|32|33|34|35|36|37|38|97|99)\\z/',$supplierState))throw new InvalidArgumentException('Choose a valid supplier state.');if($type==='purchase'&&$itc&&$supplierName==='')throw new InvalidArgumentException('Select the supplier before claiming ITC.');
        if(!in_array($type,['purchase','remove','damaged','replacement','customerReturn','supplierReturn','adjustment'],true))throw new InvalidArgumentException('Stock movement type is invalid.');if(!is_finite($qty)||$qty<=0)throw new InvalidArgumentException('Enter a positive stock quantity.');if(!is_finite($buy)||!is_finite($sale)||!is_finite($gst)||$gst>100)throw new InvalidArgumentException('Stock rates are invalid.');
        if(!preg_match('/\A\d{4}-\d{2}-\d{2}\z/',$date)||!checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4)))throw new InvalidArgumentException('Enter a valid stock movement date.');if(!preg_match('/\AFY (\d{4})-(\d{2})\z/',$financialYear,$fy))throw new InvalidArgumentException('Financial year is invalid.');$year=(int)$fy[1];if($date<sprintf('%04d-04-01',$year)||$date>sprintf('%04d-03-31',$year+1))throw new InvalidArgumentException('Movement date must fall within the active financial year.');bcAssertAccountingPeriodOpen($pdo,$financialYear,$date,'stock movement');
        $settings = loadRecordTable($pdo, BILLCRAFT_TABLES['settings'], $financialYear)[0] ?? [];
        $outflow = in_array($type, ['remove','damaged','replacement','supplierReturn'], true);
        $moves = [];
        if ($outflow) {
            $moveCriteria = array_fill_keys(['pid','productId','product_id','productID'], [$pid]);
            $moves = loadRecordsByFieldValues($pdo, BILLCRAFT_TABLES['moves'], $financialYear, $moveCriteria);
            $stock = (float)($product['opening'] ?? 0);
            foreach ($moves as $move) {
                if ((string)($move['pid'] ?? $move['productId'] ?? $move['product_id'] ?? $move['productID'] ?? '') === $pid) {
                    $stock += (float)($move['qty'] ?? 0);
                }
            }
            if (empty($settings['negative']) && $qty > $stock + 0.000001) {
                throw new InvalidArgumentException('Insufficient stock. Current stock: ' . number_format($stock, 3, '.', '') . '.');
            }
        }
        $id=bin2hex(random_bytes(12));$supplier=null;$tdsEntry=null;$creditNote=null;$refundEntry=null;$withholding=['amount'=>0.0,'rule'=>null,'transactionBaseAmount'=>0.0,'baseAmount'=>0.0,'exempt'=>false,'sec206aa'=>false];$paid=0.0;$unitRows=[];$movementCost=$qty*$buy;$damageItcReversal=0.0;$damageCgstReversal=0.0;$damageSgstReversal=0.0;$damageIgstReversal=0.0;
        if(in_array($type,['damaged','replacement'],true)){$productMoves=array_values(array_filter($moves,static fn($row)=>(string)($row['pid']??$row['productId']??'')===$pid));$fifo=buildServerFifoBatches($product,$productMoves,$financialYear,$date);$remainingDamage=$qty;$company=is_array($settings['company']??null)?$settings['company']:[];$companyState=trim((string)($company['code']??substr((string)($company['gstin']??''),0,2)));foreach($fifo['batches'] as $batch){if($remainingDamage<=0.000001)break;$take=min($remainingDamage,(float)($batch['remaining']??0));if($take<=0)continue;$batchCost=$take*max(0.0,(float)($batch['buy']??$buy));$movementCost+=$batchCost-($take*$buy);if($type==='damaged'&&($batch['itcPaid']??false)===true){$tax=round($batchCost*max(0.0,(float)($batch['gst']??0))/100,2);$sourceInput=max(0.0,(float)($batch['inputGst']??0));$sourceHeads=['cgst'=>max(0.0,(float)($batch['cgst']??0)),'sgst'=>max(0.0,(float)($batch['sgst']??0)),'igst'=>max(0.0,(float)($batch['igst']??0))];if(array_sum($sourceHeads)>0.005&&$sourceInput>0.005){$damageCgstReversal+=round($tax*$sourceHeads['cgst']/$sourceInput,2);$damageSgstReversal+=round($tax*$sourceHeads['sgst']/$sourceInput,2);$damageIgstReversal+=round($tax*$sourceHeads['igst']/$sourceInput,2);}else{$supplierState=trim((string)($batch['supplierState']??''));$interState=$companyState!==''&&$supplierState!==''&&str_pad($companyState,2,'0',STR_PAD_LEFT)!==str_pad($supplierState,2,'0',STR_PAD_LEFT);if($interState)$damageIgstReversal+=$tax;else{[$dcP,$dsP]=InvoiceMath::splitTax((int)round($batchCost*100),max(0.0,(float)($batch['gst']??0)),false);$damageCgstReversal+=$dcP/100.0;$damageSgstReversal+=$dsP/100.0;}}}$remainingDamage-=$take;}$damageItcReversal=round($damageCgstReversal+$damageSgstReversal+$damageIgstReversal,2);}
        if($type==='purchase'){$base=$qty*$buy;$total=$base*(1+$gst/100);$withholding=calculateWithholdingServer($pdo,$financialYear,$settings,'goods',$section,$supplierName,$supplierPan,$date,$base);if((float)$withholding['amount']>$total+0.005)throw new InvalidArgumentException('TDS cannot exceed purchase total including GST.');if($method==='Credit'&&$ref===''&&$supplierName==='')throw new InvalidArgumentException('Enter supplier name or invoice reference for a credit purchase.');$paid=$method==='Credit'?0.0:max(0.0,$total-(float)$withholding['amount']);if($method!=='Credit'){$metrics=bcDeltaDashboard($pdo,$financialYear);$account=(str_contains(strtolower($method),'bank')||str_contains(strtolower($method),'upi')||str_contains(strtolower($method),'cheque'))?'bank':'cash';$available=(float)($metrics['accounts'][$account]??0);if($paid>$available+0.005)throw new InvalidArgumentException('Insufficient '.$account.' balance for this purchase.');}
            if($supplierName!=='')$supplier=loadRecordByNormalizedField($pdo,BILLCRAFT_TABLES['suppliers'],$financialYear,'name',$supplierName);if($supplierName!==''&&!$supplier)$supplier=['id'=>bin2hex(random_bytes(12)),'name'=>$supplierName,'createdAt'=>date('c')];if($supplier){if($supplierPan!=='')$supplier['pan']=$supplierPan;if($supplierState!=='00')$supplier['state']=$supplierState;if($section!=='')$supplier['tdsSection']=$section;$supplier['updatedAt']=date('c');}
            $unitRows = bcPurchaseUnitBarcodes($pdo,$financialYear,$input['unitBarcodes']??[],$product,['qty'=>$qty,'buy'=>$buy,'sale'=>$sale,'gst'=>$gst,'moveId'=>$id,'date'=>$date]);
            if($withholding['rule']){$statutory=(string)($withholding['rule']['statutorySection']??'');$post=$date>='2026-04-01';$tdsEntry=['id'=>bin2hex(random_bytes(12)),'date'=>$date,'kind'=>'payable','section'=>$section,'statutorySection'=>$post?$statutory:$section,'statutorySectionNeedsMapping'=>$post&&$statutory==='','party'=>$supplier['name']??$supplierName,'pan'=>$supplierPan,'baseAmount'=>(float)$withholding['transactionBaseAmount'],'taxableBaseAmount'=>(float)$withholding['baseAmount'],'amount'=>(float)$withholding['amount'],'status'=>(float)$withholding['amount']>0?(!empty($withholding['sec206aa'])?'Withheld (Sec 206AA higher rate)':'Withheld'):(empty($withholding['exempt'])?'Below threshold':'Exempt - turnover criteria not met'),'sourceType'=>'Stock Purchase','sourceId'=>$id,'sourceRef'=>$ref,'ruleId'=>(string)($withholding['rule']['id']??''),'incomeTaxCreditEligible'=>false,'ref'=>'Auto TDS - Stock Purchase - '.$ref.' - '.$financialYear];}}
                if($type==='supplierReturn'){$supplierName=trim((string)($input['supplierName']??''));if($supplierName==='')throw new InvalidArgumentException('Choose the supplier who supplied this product.');$sourcePurchase=null;foreach($moves as $purchaseMove)if(($purchaseMove['type']??'')==='Purchase'&&(string)($purchaseMove['pid']??$purchaseMove['productId']??'')===$pid&&strcasecmp(trim((string)($purchaseMove['supplier']??'')),$supplierName)===0)$sourcePurchase=$purchaseMove;if(!$sourcePurchase)throw new InvalidArgumentException('This supplier has no recorded purchase for the selected product.');$buy=max(0.0,(float)($sourcePurchase['buy']??$buy));$gst=max(0.0,(float)($sourcePurchase['gst']??$gst));$supplierState=trim((string)($sourcePurchase['supplierState']??''));$itcClaimed=($sourcePurchase['itcPaid']??false)===true;$base=round($qty*$buy,2);$gstAmount=round($base*$gst/100,2);$refundAmount=round($base+$gstAmount,2);$sourceInput=max(0.0,(float)($sourcePurchase['inputGst']??0));$itcReversal=$itcClaimed?($sourceInput>0.005?round($sourceInput*$qty/max(0.000001,(float)($sourcePurchase['qty']??$qty)),2):$gstAmount):0.0;$companyCfg=is_array($settings['company']??null)?$settings['company']:[];$companyStateCfg=(string)($companyCfg['code']??substr((string)($companyCfg['gstin']??''),0,2));$taxFactor=$sourceInput>0.005?$gstAmount/$sourceInput:0.0;$returnCgst=$itcClaimed?round((float)($sourcePurchase['cgst']??0)*$taxFactor,2):0.0;$returnSgst=$itcClaimed?round((float)($sourcePurchase['sgst']??0)*$taxFactor,2):0.0;$returnIgst=$itcClaimed?round((float)($sourcePurchase['igst']??0)*$taxFactor,2):0.0;if($returnCgst+$returnSgst+$returnIgst<=0.005){$supplierCode=(string)($sourcePurchase['supplierState']??'');if($companyStateCfg!==''&&$supplierCode!==''&&str_pad($companyStateCfg,2,'0',STR_PAD_LEFT)!==str_pad($supplierCode,2,'0',STR_PAD_LEFT))$returnIgst=$gstAmount;else{$returnCgst=round($gstAmount/2,2);$returnSgst=round($gstAmount-$returnCgst,2);}}$returnMethod=trim((string)($input['refundMethod']??'Bank Transfer'));$refundAccount=(str_contains(strtolower($returnMethod),'bank')||str_contains(strtolower($returnMethod),'upi')||str_contains(strtolower($returnMethod),'cheque'))?'Bank':'Cash';$refundEntry=['id'=>bin2hex(random_bytes(12)),'date'=>$date,'account'=>$refundAccount,'type'=>'Deposit','amount'=>$refundAmount,'method'=>$returnMethod,'reference'=>$ref,'notes'=>'Supplier stock return · '.$supplierName.' · '.$product['name'].' · Qty '.$qty.' · Taxable ₹'.number_format($base,2,'.','').' · CGST ₹'.number_format($returnCgst,2,'.','').' · SGST ₹'.number_format($returnSgst,2,'.','').' · IGST ₹'.number_format($returnIgst,2,'.','').' · Refund received ₹'.number_format($refundAmount,2,'.',''),'category'=>'supplier-stock-return-refund','createdAt'=>date('c')];$movementCost=$base;}
        $company=is_array($settings['company']??null)?$settings['company']:[];$companyState=trim((string)($company['code']??substr((string)($company['gstin']??''),0,2)));$supplierState=trim((string)($supplier['state']??''));if($type==='supplierReturn')$supplierState=trim((string)($sourcePurchase['supplierState']??''));if($itc&&$companyState==='')throw new InvalidArgumentException('Set the company state in Settings before claiming ITC.');if($type==='purchase'&&$itc&&$supplierState==='')throw new InvalidArgumentException('Select the supplier state before claiming ITC.');$movementStateKnown=$companyState!==''&&$supplierState!=='';$movementIgst=$movementStateKnown&&str_pad($companyState,2,'0',STR_PAD_LEFT)!==str_pad($supplierState,2,'0',STR_PAD_LEFT);$movementInputGst=$type==='purchase'&&$itc?$qty*$buy*$gst/100:0.0;$movementCgst=$type==='purchase'&&$itc&&$movementStateKnown&&!$movementIgst?round($movementInputGst/2,2):0.0;$movementSgst=$type==='purchase'&&$itc&&$movementStateKnown&&!$movementIgst?round($movementInputGst-$movementCgst,2):0.0;$movementIgstAmount=$type==='purchase'&&$itc&&$movementIgst?$movementInputGst:0.0;
        $moveType=$type==='purchase'?'Purchase':($type==='supplierReturn'?'Supplier Return':($type==='customerReturn'?'Customer Return':($type==='damaged'?'Damaged':($type==='replacement'?'Replacement':($type==='remove'?'Removed':'Adjustment')))));$signedQty=$outflow?-$qty:$qty;$cost=$movementCost;
        $lossEntry=null;
        if(in_array($type,['damaged','replacement'],true)){
            $lossCategory=$type==='replacement'?'Customer Replacement':'Damaged Stock';
            $lossNote=ucfirst($type).': '.$product['name'].' · Qty '.$qty.' '.($product['unit']??'PCS').' · Cost ₹'.number_format($movementCost,2,'.','').($damageItcReversal>0?' · Sec 17(5)(h) ITC Reversal ₹'.number_format($damageItcReversal,2,'.',''):'');
            $lossEntry=[
                'id'=>bin2hex(random_bytes(12)),'date'=>$date,'amount'=>round($movementCost+$damageItcReversal,2),
                'method'=>$method?:'Cash','category'=>$lossCategory,'note'=>$lossNote,'stockMoveId'=>$id,
                'productId'=>$pid,'productName'=>$product['name'],'qty'=>$qty,'itcReversal'=>$damageItcReversal,'createdAt'=>date('c')
            ];
        }
        $move=['id'=>$id,'pid'=>$pid,'name'=>$product['name'],'createdAt'=>date('c'),'type'=>$moveType,'lossType'=>in_array($type,['damaged','replacement'],true)?ucfirst($type):null,'qty'=>$signedQty,'cost'=>$cost,'paidAmount'=>$type==='purchase'?$paid:null,'buy'=>$buy,'sale'=>$type==='purchase'?$sale:null,'gst'=>$gst,'inputGst'=>$movementInputGst,'cgst'=>$movementCgst,'sgst'=>$movementSgst,'igst'=>$movementIgstAmount,'itcPaid'=>$type==='purchase'?$itc:($damageItcReversal>0),'damageItcReversal'=>$damageItcReversal,'inputGstReversal'=>$damageItcReversal,'damageCgstReversal'=>round($damageCgstReversal,2),'damageSgstReversal'=>round($damageSgstReversal,2),'damageIgstReversal'=>round($damageIgstReversal,2),'date'=>$date,'method'=>$method,'supplierPan'=>$type==='purchase'?$supplierPan:null,'supplierState'=>$type==='purchase'?($supplier['state']??null):null,'tdsSection'=>$type==='purchase'?$section:null,'tdsWithheld'=>$type==='purchase'?(float)$withholding['amount']:null,'ref'=>$ref,'supplier'=>$type==='purchase'?($supplier['name']??($method==='Credit'?($supplierName?:$ref):null)):null,'supplierId'=>$supplier['id']??null];
        if($type==='supplierReturn')$move=array_merge($move,['qty'=>-$qty,'cost'=>$movementCost,'buy'=>$buy,'gst'=>$gst,'inputGstReversal'=>$itcReversal,'supplierReturnCgst'=>$returnCgst,'supplierReturnSgst'=>$returnSgst,'supplierReturnIgst'=>$returnIgst,'itcPaid'=>$itcClaimed,'supplier'=>$supplierName,'supplierState'=>$supplierState,'supplierReturnGstAmount'=>$gstAmount,'supplierReturnRefund'=>$refundAmount,'ref'=>$ref]);
        if($type==='customerReturn'){$invoiceId=trim((string)($input['invoiceId']??''));$lineIndex=(int)($input['lineIndex']??-1);$invoice=$invoiceId!==''?loadRecordById($pdo,BILLCRAFT_TABLES['invoices'],$financialYear,$invoiceId):null;if(!$invoice||!isset($invoice['items'][$lineIndex]))throw new InvalidArgumentException('Choose a valid original invoice line for the return.');$line=$invoice['items'][$lineIndex];if((string)($line['pid']??$line['productId']??'')!==$pid)throw new InvalidArgumentException('The selected invoice line does not belong to this product.');$sold=max(0.0,(float)($line['net']??$line['qty']??0));$returned=0.0;foreach(loadRecordsByFieldValues($pdo,BILLCRAFT_TABLES['creditNotes'],$financialYear,['origInvId'=>[$invoiceId]]) as $priorReturn)if((string)($priorReturn['origInvId']??'')===$invoiceId&&(string)($priorReturn['returnProductId']??'')===$pid&&(int)($priorReturn['returnLineIndex']??-1)===$lineIndex)$returned+=(float)($priorReturn['returnQty']??0);if($qty>$sold-$returned+0.000001)throw new InvalidArgumentException('Return quantity exceeds remaining sold quantity.');$returnBuy=max(0.0,(float)($line['buy']??$product['buy']??0));$move=array_merge($move,['qty'=>$qty,'cost'=>$qty*$returnBuy,'buy'=>$returnBuy,'sale'=>(float)($line['rate']??$product['sale']??0),'gst'=>(float)($line['gst']??0),'ref'=>$invoice['no']??'Invoice','inv'=>$invoiceId,'batchId'=>$line['batchId']??null,'invoiceLineIndex'=>$lineIndex,'returnLineIndex'=>$lineIndex]);$returnIgst=!empty($invoice['isIgst'])||(float)($invoice['igst']??0)>0;[$taxable,$returnCgst,$returnSgst,$returnIgstAmount]=bcInvoiceReturnAmounts($line,$qty,$sold,$returnIgst,$returned);$deductionPercent=(float)($input['deductionPercent']??0);$settlement=calculateReturnSettlement($taxable,$returnCgst,$returnSgst,$returnIgstAmount,$deductionPercent);$taxable=$settlement['taxable'];$tax=round($settlement['cgst']+$settlement['sgst']+$settlement['igst'],2);$returnCgst=$settlement['cgst'];$returnSgst=$settlement['sgst'];$returnIgstAmount=$settlement['igst'];$returnMethod=trim((string)($input['refundMethod']??'Bank Transfer'));$refundAccount=(str_contains(strtolower($returnMethod),'bank')||str_contains(strtolower($returnMethod),'upi')||str_contains(strtolower($returnMethod),'cheque'))?'Bank':'Cash';$refundAmount=$settlement['refund'];if($refundAmount>0&&$date<=date('Y-m-d')){$metrics=bcDeltaDashboard($pdo,$financialYear);if($refundAmount>(float)($metrics['accounts'][strtolower($refundAccount)]??0)+0.005)throw new InvalidArgumentException('Insufficient '.$refundAccount.' balance for customer refund.');}$refundEntry=$refundAmount>0?['id'=>bin2hex(random_bytes(12)),'date'=>$date,'account'=>$refundAccount,'type'=>'Withdrawal','amount'=>$refundAmount,'method'=>$returnMethod,'reference'=>(string)($invoice['no']??''),'notes'=>'Customer return refund · '.$invoice['customer'].' · '.$product['name'].' · deduction '.$deductionPercent.'% (₹'.number_format($settlement['deduction'],2,'.','').') · GST credit note '.($invoice['no']??''),'category'=>'customer-return-refund','createdAt'=>date('c')]:null;$creditNote=['id'=>bin2hex(random_bytes(12)),'type'=>'Credit Note','no'=>'CN-RET-'.strtoupper(substr(bin2hex(random_bytes(4)),0,8)),'date'=>$date,'origInv'=>$invoice['no']??'Invoice','origInvId'=>$invoiceId,'customer'=>$invoice['customer']??'Customer','taxable'=>$taxable,'gstRate'=>(float)($line['gst']??0),'gstAmt'=>$tax,'cgst'=>$returnCgst,'sgst'=>$returnSgst,'igst'=>$returnIgstAmount,'isIgst'=>$returnIgst,'total'=>round($taxable+$tax,2),'reason'=>trim((string)($input['returnReason']??'Customer sales return')).' · '.$product['name'].' · Qty '.$qty,'returnProductId'=>$pid,'returnProductName'=>$product['name'],'returnQty'=>$qty,'returnLineIndex'=>$lineIndex,'returnMoveId'=>$id,'deductionPercent'=>$deductionPercent,'deductionAmount'=>$settlement['deduction'],'refundAmount'=>$refundAmount,'refundMethod'=>$returnMethod,'grossBeforeDeduction'=>$settlement['gross']];}
        ensureRecordColumns($pdo,BILLCRAFT_TABLES['moves'],$move);if($lossEntry)ensureRecordColumns($pdo,BILLCRAFT_TABLES['losses'],$lossEntry);if($supplier)ensureRecordColumns($pdo,BILLCRAFT_TABLES['suppliers'],$supplier);if($tdsEntry)ensureRecordColumns($pdo,BILLCRAFT_TABLES['tdsEntries'],$tdsEntry);if($creditNote)ensureRecordColumns($pdo,BILLCRAFT_TABLES['creditNotes'],$creditNote);if($refundEntry)ensureRecordColumns($pdo,BILLCRAFT_TABLES['bankEntries'],$refundEntry);foreach($unitRows as $row)ensureRecordColumns($pdo,BILLCRAFT_TABLES['unitBarcodes'],$row);$pdo->beginTransaction();try{$deferredProjections=['invoices'=>[],'products'=>[]];upsertRecord($pdo,BILLCRAFT_TABLES['moves'],$financialYear,$id,$move,true,$deferredProjections);if($lossEntry)upsertRecord($pdo,BILLCRAFT_TABLES['losses'],$financialYear,$lossEntry['id'],$lossEntry,true,$deferredProjections);if($supplier)upsertRecord($pdo,BILLCRAFT_TABLES['suppliers'],$financialYear,(string)$supplier['id'],$supplier,false,$deferredProjections);if($tdsEntry)upsertRecord($pdo,BILLCRAFT_TABLES['tdsEntries'],$financialYear,$tdsEntry['id'],$tdsEntry,true,$deferredProjections);if($creditNote)upsertRecord($pdo,BILLCRAFT_TABLES['creditNotes'],$financialYear,$creditNote['id'],$creditNote,true,$deferredProjections);if($refundEntry)upsertRecord($pdo,BILLCRAFT_TABLES['bankEntries'],$financialYear,$refundEntry['id'],$refundEntry,true,$deferredProjections);foreach($unitRows as $row)upsertRecord($pdo,BILLCRAFT_TABLES['unitBarcodes'],$financialYear,$row['id'],$row,true,$deferredProjections);foreach(array_keys($deferredProjections['invoices']) as $invId)bcSyncBelowCostInvoiceLines($pdo,$financialYear,(string)$invId);foreach(array_keys($deferredProjections['products']) as $prodId)bcDeltaProductProjection($pdo,$financialYear,(string)$prodId);recordAuditTrail($pdo,$financialYear,'moves',$id,'INSERT',null,$move,'Stock movement ('.$moveType.'): '.$product['name'].' Qty '.$qty);$pdo->commit();}catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();throw $error;}
        $message=$type==='customerReturn'?'ग्राहक वापसी और GST credit note PHP backend में सुरक्षित हुए।':($type==='purchase'?(float)$withholding['amount']>0?'Stock purchase और TDS PHP backend में सुरक्षित हुए।':'Stock purchase PHP backend में सुरक्षित हुई।':(in_array($type,['damaged','replacement'],true)?'Stock loss ₹'.number_format($movementCost,2,'.','').' (FIFO cost); ITC reversal ₹'.number_format($damageItcReversal,2,'.','').' · CGST ₹'.number_format($damageCgstReversal,2,'.','').' · SGST ₹'.number_format($damageSgstReversal,2,'.','').' · IGST ₹'.number_format($damageIgstReversal,2,'.','').' PHP में दर्ज हुआ।':'Stock movement PHP backend में सुरक्षित हुआ।'));
        $moveWarnings=[];if($type==='purchase'&&$method==='Cash'&&$paid>10000.0)$moveWarnings[]='Section 40A(3) Income Tax Act: Cash payment above ₹10,000 for stock purchase may be disallowed as a tax deduction.';
        respond(200,['ok'=>true,'move'=>$move,'lossEntry'=>$lossEntry,'supplier'=>$supplier,'tdsEntry'=>$tdsEntry,'creditNote'=>$creditNote,'refundEntry'=>$refundEntry,'refundAmount'=>$refundEntry['amount']??0,'unitBarcodes'=>$unitRows,'complianceWarnings'=>$moveWarnings,'message'=>$message]);
    }

    if ($action === 'save_purchase_entry') {
        $financialYear=financialYearFrom($request);$database=(string)($_SESSION['billcraft_mysql_database']??'');if($database===''||!accountAuthenticatedFor($database))respond(401,['ok'=>false,'error'=>'Sign in before saving purchase bills.']);if(session_status()===PHP_SESSION_ACTIVE)session_write_close();$input=$request['purchase']??[];if(!is_array($input))throw new InvalidArgumentException('Purchase data is required.');$pdo=databaseConnection($database,$config);createSchema($pdo);
        $pid=trim((string)($input['productId']??''));$supplierName=trim((string)($input['supplier']??''));$billNo=trim((string)($input['billNo']??''));$date=(string)($input['date']??'');$qty=(float)($input['qty']??0);$rate=(float)($input['rate']??0);$gstRate=(float)($input['gstRate']??0);$paid=(float)($input['paidAmount']??0);$method=(string)($input['method']??'Credit');$pan=strtoupper(trim((string)($input['supplierPan']??'')));$supplierState=str_pad(trim((string)($input['supplierState']??'')),2,'0',STR_PAD_LEFT);$section=strtoupper(trim((string)($input['tdsSection']??'NONE')));$acceptance=(string)($input['acceptanceDate']??$date);$msme=(string)($input['msmeType']??'Not MSME / Not verified');$written=($input['msmeWrittenAgreement']??'No')==='Yes';$days=$written?(int)($input['msmeAgreedDays']??0):15;$product=loadRecordById($pdo,BILLCRAFT_TABLES['products'],$financialYear,$pid);if(!$product||$supplierName===''||$billNo===''||$qty<=0||$rate<=0||$gstRate<0||$gstRate>100||!is_finite($qty)||!is_finite($rate)||!is_finite($paid))throw new InvalidArgumentException('Supplier, bill number, product, quantity and valid purchase rates are required.');if(!preg_match('/\A\d{4}-\d{2}-\d{2}\z/',$date)||!checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4))||!preg_match('/\A\d{4}-\d{2}-\d{2}\z/',$acceptance)||!checkdate((int)substr($acceptance,5,2),(int)substr($acceptance,8,2),(int)substr($acceptance,0,4))||$acceptance<$date)throw new InvalidArgumentException('Purchase and acceptance dates are invalid.');if(!preg_match('/\AFY (\d{4})-(\d{2})\z/',$financialYear,$purchaseFy))throw new InvalidArgumentException('Financial year is invalid.');$purchaseFyStart=(int)$purchaseFy[1];if($date<sprintf('%04d-04-01',$purchaseFyStart)||$date>sprintf('%04d-03-31',$purchaseFyStart+1))throw new InvalidArgumentException('Purchase date must fall within the active financial year.');bcAssertAccountingPeriodOpen($pdo,$financialYear,$date,'purchase bill');if($paid<0)throw new InvalidArgumentException('Paid amount cannot be negative.');$duplicateBills=loadRecordsByFieldValues($pdo,BILLCRAFT_TABLES['purchases'],$financialYear,['billNo'=>[$billNo]]);foreach($duplicateBills as $duplicateBill){if(strcasecmp(trim((string)($duplicateBill['billNo']??'')),$billNo)===0&&strcasecmp(trim((string)($duplicateBill['supplier']??'')),$supplierName)===0)throw new InvalidArgumentException('This supplier purchase bill number is already recorded.');}
        $taxable=round($qty*$rate,2);$gstAmount=round($taxable*$gstRate/100,2);$total=round($taxable+$gstAmount,2);$settings=loadRecordTable($pdo,BILLCRAFT_TABLES['settings'],$financialYear)[0]??[];$withholding=calculateWithholdingServer($pdo,$financialYear,$settings,'goods',$section,$supplierName,$pan,$date,$taxable);$settlement = bcPurchasePayment($total, (float)$withholding['amount'], $method, $paid);
        $paid = $settlement['paid'];
        if ($paid > 0) {
            $metrics = bcDeltaDashboard($pdo, $financialYear);
            $account = $settlement['account'];
            if ($paid > (float)($metrics['accounts'][$account] ?? 0) + 0.005) {
                throw new InvalidArgumentException('Insufficient ' . $account . ' balance for the payment.');
            }
        }
        $supplierRows=loadRecordsByFieldValues($pdo,BILLCRAFT_TABLES['suppliers'],$financialYear,['name'=>[$supplierName]]);
        $supplier=$supplierRows[0]??loadRecordByNormalizedField($pdo,BILLCRAFT_TABLES['suppliers'],$financialYear,'name',$supplierName);
        if(!$supplier)$supplier=['id'=>bin2hex(random_bytes(12)),'name'=>$supplierName,'createdAt'=>date('c')];$supplier=array_merge($supplier,['pan'=>$pan,'state'=>($supplierState==='00'?($supplier['state']??''):$supplierState),'tdsSection'=>$section,'msmeType'=>$msme,'msmeWrittenAgreement'=>$written?'Yes':'No','msmeAgreedDays'=>$days,'msmeVerificationPending'=>in_array($msme,['Micro','Small'],true)&&empty($supplier['udyamNo']),'updatedAt'=>date('c')]);$moveId=bin2hex(random_bytes(12));$purchaseId=bin2hex(random_bytes(12));$itc=($input['itcPaid']??false)===true;$inputGst=$itc?round($taxable*$gstRate/100,2):0.0;        
        $company=is_array($settings['company']??null)?$settings['company']:[];$companyState=trim((string)($company['code']??substr((string)($company['gstin']??''),0,2)));$supplierState=trim((string)($supplier['state']??''));if($itc&&$companyState==='')throw new InvalidArgumentException('Set the company state in Settings before claiming ITC.');if($itc&&$supplierState==='')throw new InvalidArgumentException('Select the supplier state before claiming ITC.');$purchaseStateKnown=$companyState!==''&&$supplierState!=='';$purchaseIgst=$purchaseStateKnown&&str_pad($companyState,2,'0',STR_PAD_LEFT)!==str_pad($supplierState,2,'0',STR_PAD_LEFT);$inputCgst=$itc&&$purchaseStateKnown&&!$purchaseIgst?round($inputGst/2,2):0.0;$inputSgst=$itc&&$purchaseStateKnown&&!$purchaseIgst?round($inputGst-$inputCgst,2):0.0;$inputIgst=$itc&&$purchaseIgst?$inputGst:0.0;$dueDate=in_array($msme,['Micro','Small'],true)?date('Y-m-d',strtotime($acceptance.' +'.($written?$days:15).' days')):'';$move=['id'=>$moveId,'pid'=>$pid,'name'=>$product['name'],'date'=>$date,'acceptanceDate'=>$acceptance,'msmeDueDate'=>$dueDate,'msmeType'=>$msme,'msmeWrittenAgreement'=>$written?'Yes':'No','msmeAgreedDays'=>$days,'createdAt'=>date('c'),'type'=>'Purchase','qty'=>$qty,'buy'=>$rate,'sale'=>(float)($input['sale']??$product['sale']??0),'gst'=>$gstRate,'inputGst'=>$inputGst,'cgst'=>$inputCgst,'sgst'=>$inputSgst,'igst'=>$inputIgst,'itcPaid'=>$itc,'supplier'=>$supplierName,'supplierId'=>$supplier['id'],'supplierPan'=>$pan,'tdsSection'=>$section,'tdsWithheld'=>(float)$withholding['amount'],'ref'=>$billNo,'method'=>$method,'paidAmount'=>$paid,'notes'=>trim((string)($input['notes']??''))];$status=$settlement['status'];$purchase=['id'=>$purchaseId,'moveId'=>$moveId,'date'=>$date,'acceptanceDate'=>$acceptance,'msmeDueDate'=>$dueDate,'msmeType'=>$msme,'msmeWrittenAgreement'=>$written?'Yes':'No','msmeAgreedDays'=>$days,'supplier'=>$supplierName,'supplierId'=>$supplier['id'],'supplierPan'=>$pan,'billNo'=>$billNo,'productId'=>$pid,'productName'=>$product['name'],'qty'=>$qty,'rate'=>$rate,'taxable'=>$taxable,'gstRate'=>$gstRate,'gstAmount'=>$gstAmount,'total'=>$total,'paidAmount'=>$paid,'itcPaid'=>$itc,'inputGst'=>$inputGst,'cgst'=>$inputCgst,'sgst'=>$inputSgst,'igst'=>$inputIgst,'tdsSection'=>$section,'tdsWithheld'=>(float)$withholding['amount'],'method'=>$method,'status'=>$status,'notes'=>trim((string)($input['notes']??'')),'createdAt'=>date('c'),'updatedAt'=>date('c')];$tdsEntry=null;if($withholding['rule'])$tdsEntry=['id'=>bin2hex(random_bytes(12)),'date'=>$date,'kind'=>'payable','section'=>$section,'party'=>$supplierName,'pan'=>$pan,'baseAmount'=>(float)$withholding['transactionBaseAmount'],'taxableBaseAmount'=>(float)$withholding['baseAmount'],'amount'=>(float)$withholding['amount'],'status'=>(float)$withholding['amount']>0?'Withheld':'Below threshold','sourceType'=>'Stock Purchase','sourceId'=>$moveId,'sourceRef'=>$billNo,'ruleId'=>(string)($withholding['rule']['id']??''),'incomeTaxCreditEligible'=>false,'ref'=>'Auto TDS - Stock Purchase - '.$billNo.' - '.$financialYear];
        $unitRows = bcPurchaseUnitBarcodes($pdo,$financialYear,$input['unitBarcodes']??[],$product,['qty'=>$qty,'buy'=>$rate,'sale'=>$move['sale'],'gst'=>$gstRate,'moveId'=>$moveId,'date'=>$date]);
        foreach([[BILLCRAFT_TABLES['suppliers'],$supplier],[BILLCRAFT_TABLES['moves'],$move],[BILLCRAFT_TABLES['purchases'],$purchase]] as [$table,$row])ensureRecordColumns($pdo,$table,$row);if($tdsEntry)ensureRecordColumns($pdo,BILLCRAFT_TABLES['tdsEntries'],$tdsEntry);foreach($unitRows as $row)ensureRecordColumns($pdo,BILLCRAFT_TABLES['unitBarcodes'],$row);bcDeltaInitialize($pdo,$financialYear);$pdo->beginTransaction();try{upsertRecord($pdo,BILLCRAFT_TABLES['suppliers'],$financialYear,$supplier['id'],$supplier);upsertRecord($pdo,BILLCRAFT_TABLES['moves'],$financialYear,$moveId,$move);upsertRecord($pdo,BILLCRAFT_TABLES['purchases'],$financialYear,$purchaseId,$purchase);if($tdsEntry)upsertRecord($pdo,BILLCRAFT_TABLES['tdsEntries'],$financialYear,$tdsEntry['id'],$tdsEntry);foreach($unitRows as $row)upsertRecord($pdo,BILLCRAFT_TABLES['unitBarcodes'],$financialYear,$row['id'],$row,true);recordAuditTrail($pdo,$financialYear,'purchases',$purchaseId,'INSERT',null,$purchase,'Purchase Bill '.$billNo.' from '.$supplierName);$pdo->commit();}catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();throw $error;}$purWarnings=[];if($method==='Cash'&&$paid>10000.0)$purWarnings[]='Section 40A(3) Income Tax Act: Cash payment above ₹10,000 on purchase bill may be disallowed as a business deduction.';respond(200,['ok'=>true,'purchase'=>$purchase,'unitBarcodes'=>$unitRows,'move'=>$move,'supplier'=>$supplier,'tdsEntry'=>$tdsEntry,'complianceWarnings'=>$purWarnings,'message'=>'Purchase bill validated and saved by PHP backend.']);
    }

    if ($action === 'save_raw_material_purchase') {
        $financialYear=financialYearFrom($request);
        $database=(string)($_SESSION['billcraft_mysql_database']??'');
        if($database===''||!accountAuthenticatedFor($database))respond(401,['ok'=>false,'error'=>'Sign in before saving raw material purchases.']);
        if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
        $input=$request['purchase']??[];
        if(!is_array($input))throw new InvalidArgumentException('Raw material purchase data is required.');
        $pdo=databaseConnection($database,$config);createSchema($pdo);
        $materialName=trim((string)($input['materialName']??''));
        $unit=strtoupper(trim((string)($input['unit']??'KG')));
        $supplierName=trim((string)($input['supplier']??''));
        $billNo=trim((string)($input['billNo']??''));
        $date=(string)($input['date']??'');
        $qty=(float)($input['qty']??0);
        $rate=(float)($input['rate']??0);
        $gstRate=(float)($input['gstRate']??0);
        $paid=(float)($input['paidAmount']??0);
        $method=(string)($input['method']??'Credit');
        $pan=strtoupper(trim((string)($input['supplierPan']??'')));
        $supplierStateRaw=trim((string)($input['supplierState']??''));
        $supplierState=$supplierStateRaw!==''?str_pad($supplierStateRaw,2,'0',STR_PAD_LEFT):'';
        if($supplierState==='00')$supplierState='';
        if($materialName===''||$qty<=0||$rate<0||$gstRate<0||$gstRate>100||!is_finite($qty)||!is_finite($rate)||!is_finite($paid)){
            throw new InvalidArgumentException('Material name, positive quantity and valid rate/GST are required.');
        }
        if($method==='Credit'&&$supplierName===''){
            throw new InvalidArgumentException('Supplier name is required for Credit raw material purchases.');
        }
        if(!preg_match('/\A\d{4}-\d{2}-\d{2}\z/',$date)||!checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4))){
            throw new InvalidArgumentException('Purchase date is invalid.');
        }
        if(!preg_match('/\AFY (\d{4})-(\d{2})\z/',$financialYear,$purchaseFy)){
            throw new InvalidArgumentException('Financial year is invalid.');
        }
        $purchaseFyStart=(int)$purchaseFy[1];
        if($date<sprintf('%04d-04-01',$purchaseFyStart)||$date>sprintf('%04d-03-31',$purchaseFyStart+1)){
            throw new InvalidArgumentException('Purchase date must fall within the active financial year.');
        }
        bcAssertAccountingPeriodOpen($pdo,$financialYear,$date,'raw material purchase');
        if($paid<0)throw new InvalidArgumentException('Paid amount cannot be negative.');
        if($billNo===''){
            $billNo='RM-'.strtoupper(substr(bin2hex(random_bytes(4)),0,8));
        }elseif($supplierName!==''){
            $duplicateBills=loadRecordsByFieldValues($pdo,BILLCRAFT_TABLES['purchases'],$financialYear,['billNo'=>[$billNo]]);
            foreach($duplicateBills as $duplicateBill){
                if(strcasecmp(trim((string)($duplicateBill['billNo']??'')),$billNo)===0&&strcasecmp(trim((string)($duplicateBill['supplier']??'')),$supplierName)===0){
                    throw new InvalidArgumentException('This supplier bill number is already recorded.');
                }
            }
        }
        $taxable=round($qty*$rate,2);
        $gstAmount=round($taxable*$gstRate/100,2);
        $total=round($taxable+$gstAmount,2);
        $settlement=bcPurchasePayment($total,0.0,$method,$paid);
        $paid=$settlement['paid'];
        if($paid>0){
            $metrics=bcDeltaDashboard($pdo,$financialYear);
            $account=$settlement['account'];
            if($paid>(float)($metrics['accounts'][$account]??0)+0.005){
                throw new InvalidArgumentException('Insufficient '.$account.' balance for the payment.');
            }
        }
        $supplier=null;
        $supplierId='';
        if($supplierName!==''){
            $supplierRows=loadRecordsByFieldValues($pdo,BILLCRAFT_TABLES['suppliers'],$financialYear,['name'=>[$supplierName]]);
            $supplier=$supplierRows[0]??loadRecordByNormalizedField($pdo,BILLCRAFT_TABLES['suppliers'],$financialYear,'name',$supplierName);
            if(!$supplier)$supplier=['id'=>bin2hex(random_bytes(12)),'name'=>$supplierName,'createdAt'=>date('c')];
            $supplier=array_merge($supplier,['pan'=>$pan,'state'=>($supplierState===''?($supplier['state']??''):$supplierState),'updatedAt'=>date('c')]);
            $supplierId=(string)$supplier['id'];
        }
        $settings=loadRecordTable($pdo,BILLCRAFT_TABLES['settings'],$financialYear)[0]??[];
        $company=is_array($settings['company']??null)?$settings['company']:[];
        $companyState=trim((string)($company['code']??substr((string)($company['gstin']??''),0,2)));
        $effSupState=$supplier?trim((string)($supplier['state']??'')):$supplierState;
        if($supplierName!==''&&$effSupState==='')throw new InvalidArgumentException('Supplier State / UT is required.');
        $itc=($input['itcPaid']??false)===true;
        $inputGst=$itc?$gstAmount:0.0;
        if($itc&&$companyState==='')throw new InvalidArgumentException('Set the company state in Settings before claiming ITC.');
        if($itc&&$effSupState==='')throw new InvalidArgumentException('Select the supplier state before claiming ITC.');
        $stateKnown=$companyState!==''&&$effSupState!=='';
        $isIgst=$stateKnown&&str_pad($companyState,2,'0',STR_PAD_LEFT)!==str_pad($effSupState,2,'0',STR_PAD_LEFT);
        if($itc&&$stateKnown){[$rmCp,$rmSp,$rmIp]=InvoiceMath::splitTax((int)round($taxable*100),$gstRate,$isIgst);$inputCgst=$rmCp/100.0;$inputSgst=$rmSp/100.0;$inputIgst=$rmIp/100.0;$inputGst=round($inputCgst+$inputSgst+$inputIgst,2);}else{$inputCgst=0.0;$inputSgst=0.0;$inputIgst=0.0;}
        $purchaseId=bin2hex(random_bytes(12));
        $purchase=[
            'id'=>$purchaseId,
            'isRawMaterial'=>true,
            'moveId'=>'',
            'date'=>$date,
            'acceptanceDate'=>$date,
            'supplier'=>$supplierName,
            'supplierId'=>$supplierId,
            'supplierPan'=>$pan,
            'billNo'=>$billNo,
            'productId'=>'',
            'productName'=>$materialName.' (Raw Material)',
            'unit'=>$unit,
            'qty'=>$qty,
            'rate'=>$rate,
            'taxable'=>$taxable,
            'gstRate'=>$gstRate,
            'gstAmount'=>$gstAmount,
            'total'=>$total,
            'paidAmount'=>$paid,
            'itcPaid'=>$itc,
            'isInter'=>$isIgst,
            'inputGst'=>$inputGst,
            'cgst'=>$inputCgst,
            'sgst'=>$inputSgst,
            'igst'=>$inputIgst,
            'tdsSection'=>'NONE',
            'tdsWithheld'=>0.0,
            'method'=>$method,
            'status'=>$settlement['status'],
            'notes'=>trim((string)($input['notes']??'')),
            'createdAt'=>date('c'),
            'updatedAt'=>date('c'),
        ];
        if($supplier)ensureRecordColumns($pdo,BILLCRAFT_TABLES['suppliers'],$supplier);
        ensureRecordColumns($pdo,BILLCRAFT_TABLES['purchases'],$purchase);
        bcDeltaInitialize($pdo,$financialYear);
        $pdo->beginTransaction();
        try{
            if($supplier)upsertRecord($pdo,BILLCRAFT_TABLES['suppliers'],$financialYear,$supplierId,$supplier);
            upsertRecord($pdo,BILLCRAFT_TABLES['purchases'],$financialYear,$purchaseId,$purchase);
            recordAuditTrail($pdo,$financialYear,'purchases',$purchaseId,'INSERT',null,$purchase,'Raw Material Purchase '.$billNo.($supplierName!==''?' from '.$supplierName:''));
            $pdo->commit();
        }catch(Throwable $error){
            if($pdo->inTransaction())$pdo->rollBack();
            throw $error;
        }
        $purWarnings=[];
        if($method==='Cash'&&$paid>10000.0)$purWarnings[]='Section 40A(3) Income Tax Act: Cash payment above ₹10,000 may be disallowed as a business deduction.';
        respond(200,['ok'=>true,'purchase'=>$purchase,'supplier'=>$supplier,'complianceWarnings'=>$purWarnings,'message'=>$method==='Credit'?'Raw Material credit bill saved in Suppliers tab.':'Raw Material purchase paid & recorded in Passbook and Day Book.']);
    }

    if ($action === 'delete_customer') {
        $financialYear = financialYearFrom($request);
        $database = (string)($_SESSION['billcraft_mysql_database'] ?? '');
        if ($database === '' || !accountAuthenticatedFor($database)) respond(401,['ok'=>false,'error'=>'Sign in before deleting customers.']);
        $id = trim((string)($request['id'] ?? ''));
        $pdo = databaseConnection($database, $config);
        createSchema($pdo);
        bcDeltaInitialize($pdo, $financialYear);
        $pdo->beginTransaction();
        try {
            $customer = loadRecordById($pdo, BILLCRAFT_TABLES['customers'], $financialYear, $id, true);
            if (!$customer) throw new InvalidArgumentException('Customer was not found.');
            bcAssertRecordSettledForDeletion($pdo, $financialYear, 'customers', $id, $customer);
            $name = trim((string)($customer['name'] ?? ''));
            $invoices = countRecordsByFieldValues($pdo, BILLCRAFT_TABLES['invoices'], $financialYear, ['customer'=>[$name]]);
            $payments = countRecordsByFieldValues($pdo, BILLCRAFT_TABLES['payments'], $financialYear, ['customerName'=>[$name], 'customer'=>[$name]]);
            deleteRecord($pdo, BILLCRAFT_TABLES['customers'], $financialYear, $id);
            recordAuditTrail($pdo,$financialYear,'customers',$id,'DELETE',$customer,null,'Deleted customer: '.($name ?: $id));
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        $message = ($invoices || $payments) ? 'Customer removed. Linked invoice and payment history remains saved.' : 'Customer removed from the directory.';
        respond(200,['ok'=>true,'message'=>$message,'linkedInvoices'=>$invoices,'linkedPayments'=>$payments]);
    }

    if ($action === 'delete_product') {
        $financialYear=financialYearFrom($request);$database=(string)($_SESSION['billcraft_mysql_database']??'');if($database===''||!accountAuthenticatedFor($database))respond(401,['ok'=>false,'error'=>'Sign in before deleting products.']);$id=trim((string)($request['id']??''));if($id==='')throw new InvalidArgumentException('Product ID is required.');$pdo=databaseConnection($database,$config);createSchema($pdo);$product=loadRecordById($pdo,BILLCRAFT_TABLES['products'],$financialYear,$id);if(!$product)throw new InvalidArgumentException('Product was not found.');$movementCriteria=[];foreach(['pid','productId','product_id','productID'] as $field)$movementCriteria[$field]=[$id];$productMoves=loadRecordsByFieldValues($pdo,BILLCRAFT_TABLES['moves'],$financialYear,$movementCriteria);$stock=(float)($product['opening']??0);foreach($productMoves as $move)if((string)($move['pid']??$move['productId']??$move['product_id']??$move['productID']??'')===$id)$stock+=(float)($move['qty']??0);if($stock>0.000001)throw new InvalidArgumentException('Cannot delete product while stock remains: '.number_format($stock,3,'.','').'.');ensureRecordColumns($pdo,BILLCRAFT_TABLES['unitBarcodes'],['productId'=>'']);bcDeltaInitialize($pdo,$financialYear);$pdo->beginTransaction();try{$product=loadRecordById($pdo,BILLCRAFT_TABLES['products'],$financialYear,$id,true);bcAssertRecordSettledForDeletion($pdo,$financialYear,'products',$id,$product);deleteRecord($pdo,BILLCRAFT_TABLES['products'],$financialYear,$id);foreach(loadRecordsByFieldValues($pdo,BILLCRAFT_TABLES['unitBarcodes'],$financialYear,['productId'=>[$id]]) as $barcodeRow) if(!empty($barcodeRow['id'])) deleteRecord($pdo,BILLCRAFT_TABLES['unitBarcodes'],$financialYear,(string)$barcodeRow['id']);recordAuditTrail($pdo,$financialYear,'products',$id,'DELETE',$product,null,'Deleted product: '.($product['name']??$id));$pdo->commit();}catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();throw $error;}respond(200,['ok'=>true,'message'=>'Product and its unit barcode records were deleted by the PHP backend.']);
    }

    if ($action === 'save_product') {
        $financialYear=financialYearFrom($request);$database=(string)($_SESSION['billcraft_mysql_database']??'');
        if($database===''||!accountAuthenticatedFor($database))respond(401,['ok'=>false,'error'=>'Sign in to this database before saving products.']);
        if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
        $input=$request['product']??null;if(!is_array($input))throw new InvalidArgumentException('Product data is required.');
        $id=trim((string)($input['id']??''));
        if ($isClientUser && $id !== '') {
            respond(403, ['ok' => false, 'error' => 'क्लाइंट केवल नया उत्पाद जोड़ सकते हैं। मौजूदा उत्पाद में संपादन की अनुमति नहीं है। सुधार के लिए सपोर्ट डेस्क में ओनर से संपर्क करें।']);
        }
        $name=bcNormalizeProductName((string)($input['name']??''));$buy=max(0.0,(float)($input['buy']??0));$gst=max(0.0,(float)($input['gst']??0));$opening=max(0.0,(float)($input['opening']??0));
        $itc=($input['itcPaid']??false)===true;$method=(string)($input['method']??'Cash');$supplierName=trim((string)($input['supplierName']??''));$supplierPan=strtoupper(trim((string)($input['supplierPan']??'')));
        $supplierStateRaw=trim((string)($input['supplierState']??($input['state']??'')));$supplierState=$supplierStateRaw!==''?str_pad($supplierStateRaw,2,'0',STR_PAD_LEFT):'';if($supplierState==='00')$supplierState='';
        if ($id === '' && $itc && ($supplierName === '' || $supplierState === '')) {
            throw new InvalidArgumentException('Save a supplier and select their state before claiming ITC.');
        }
        $section=strtoupper(trim((string)($input['tdsSection']??'NONE')));$supplierMsmeType=trim((string)($input['supplierMsmeType']??'Not MSME / Not verified'));$reference=trim((string)($input['reference']??''));$purchaseDate=(string)($input['purchaseDate']??date('Y-m-d'));
        $primarySku=trim((string)($input['sku']??''));$primaryQty=(float)($input['barcodeQty']??1);$scanEach=($input['scanEachUnitBarcode']??false)===true;
        $extraText=(string)($input['extraBarcodes']??'');$extraEntries=[];$lines=preg_split('/\r\n|\r|\n/',$extraText);
        foreach($lines as $index=>$line){$line=trim($line);if($line==='')continue;$parts=explode('|',$line);$code=trim($parts[0]);$qtyText=isset($parts[1])?trim($parts[1]):'1';if($code==='')continue;if(!is_numeric($qtyText)||(float)$qtyText<=0)throw new InvalidArgumentException('Additional barcode line '.($index+1).' needs a quantity greater than zero.');$extraEntries[]=['code'=>$code,'qty'=>(float)$qtyText];}
        $barcodeNormalize=static fn($code)=>strtoupper((string)preg_replace('/\s+/u','',trim((string)$code)));
        if($name==='')throw new InvalidArgumentException('Product name is required.');
        if(!in_array($supplierMsmeType,['Not MSME / Not verified','Micro','Small','Medium'],true))throw new InvalidArgumentException('Choose a valid supplier MSME classification.');
        if($supplierMsmeType!=='Not MSME / Not verified'&&$supplierName==='')throw new InvalidArgumentException('Enter the supplier name before selecting an MSME classification.');
        if(!is_finite($buy)||!is_finite($gst)||$gst>100)throw new InvalidArgumentException('Product purchase rate or GST rate is invalid.');
        if($primarySku!==''&&(!is_finite($primaryQty)||$primaryQty<=0))throw new InvalidArgumentException('Primary barcode quantity must be greater than zero.');
        if($id===''&&$opening<=0)throw new InvalidArgumentException('Initial stock quantity must be greater than zero.');
        if($id===''&&$method==='Credit'&&$reference===''&&$supplierName==='')throw new InvalidArgumentException('Enter a supplier name or invoice reference for a credit purchase.');
        if(!preg_match('/\A\d{4}-\d{2}-\d{2}\z/',$purchaseDate)||!checkdate((int)substr($purchaseDate,5,2),(int)substr($purchaseDate,8,2),(int)substr($purchaseDate,0,4)))throw new InvalidArgumentException('Enter a valid purchase date.');
        if($id===''){if(!preg_match('/\AFY (\d{4})-(\d{2})\z/',$financialYear,$fyDateParts))throw new InvalidArgumentException('Financial year is invalid.');$year=(int)$fyDateParts[1];if($purchaseDate<sprintf('%04d-04-01',$year)||$purchaseDate>sprintf('%04d-03-31',$year+1))throw new InvalidArgumentException('Initial purchase date must fall within the active financial year.');}
        $pdo=databaseConnection($database,$config);createSchema($pdo);
        if($id==='')bcAssertAccountingPeriodOpen($pdo,$financialYear,$purchaseDate,'opening product purchase');
        $existing = $id === '' ? null : loadRecordById($pdo, BILLCRAFT_TABLES['products'], $financialYear, $id);
        if($id!==''&&!$existing)throw new InvalidArgumentException('Product was not found in the active financial year.');
        $duplicateProduct = bcFindProductByNormalizedName($pdo, $financialYear, $name, $id);
        if ($duplicateProduct !== null) {
            $dupCode = trim((string)($duplicateProduct['productCode'] ?? ''));
            $dupRef = $dupCode !== '' ? $dupCode : (string)($duplicateProduct['id'] ?? '');
            throw new InvalidArgumentException('Product "' . ($duplicateProduct['name'] ?? $name) . '" pehle se maujood hai (Code: ' . $dupRef . '). Duplicate product add na karein — stock badhane ke liye "+ Stock" use karein.');
        }
        if($existing&&$opening>(float)($existing['opening']??0))throw new InvalidArgumentException('Additional stock must be recorded through Stock In.');
        $proposed=[];if($primarySku!=='')$proposed[]=['code'=>$primarySku,'qty'=>$primaryQty];foreach($extraEntries as $entry)$proposed[]=$entry;
        $seen=[];foreach($proposed as $entry){$key=$barcodeNormalize($entry['code']);if($key==='')continue;if(isset($seen[$key]))throw new InvalidArgumentException('Duplicate barcode '.(string)$entry['code'].' is listed more than once for this product.');$seen[$key]=true;}
        if($id===''&&$scanEach){$unitCount=0;foreach($extraEntries as $entry)if(abs((float)$entry['qty']-1)<0.000001)$unitCount++;if(abs($opening-$unitCount)>0.000001)throw new InvalidArgumentException('Initial stock quantity must match the number of individually scanned unit barcodes.');}
        if ($seen) {
            $lookupVariants = [];
            foreach ($proposed as $entry) {
                $rawC = trim((string)($entry['code'] ?? ''));
                $normC = $barcodeNormalize($rawC);
                if ($rawC !== '') $lookupVariants[$rawC] = true;
                if ($normC !== '') $lookupVariants[$normC] = true;
            }
            $variantList = array_keys($lookupVariants);
            $matchedProdIds = null;
            if ($variantList && bcSearchIndexIsReady($pdo, $financialYear, 'products')) {
                $marks = implode(',', array_fill(0, count($variantList), '?'));
                $lk = $pdo->prepare("SELECT DISTINCT record_id FROM billcraft_search_lookup WHERE financial_year = ? AND collection_name = 'products' AND is_name = 0 AND lookup_key IN ($marks)");
                $lk->execute([$financialYear, ...$variantList]);
                $matchedProdIds = $lk->fetchAll(PDO::FETCH_COLUMN);
            }
            $prodRowsToCheck = is_array($matchedProdIds)
                ? ($matchedProdIds ? loadRecordsByIds($pdo, BILLCRAFT_TABLES['products'], $financialYear, $matchedProdIds) : [])
                : loadRecordTableChunks($pdo, BILLCRAFT_TABLES['products'], $financialYear, BILLCRAFT_DB_BATCH_SIZE, ['id','name','sku','barcode','barcodes','extraBarcodes']);
            foreach ($prodRowsToCheck as $row) {
                if ((string)($row['id'] ?? '') === $id) continue;
                $codes = [$row['sku'] ?? '', $row['barcode'] ?? ''];
                foreach (productExtraBarcodeEntries($row) as $entry) $codes[] = $entry['code'];
                foreach ($codes as $code) {
                    if (isset($seen[$barcodeNormalize($code)])) throw new InvalidArgumentException('Barcode ' . $code . ' is already assigned to product ' . ($row['name'] ?? '') . '.');
                }
            }
            $unitHits = $variantList ? loadRecordsByFieldValues($pdo, BILLCRAFT_TABLES['unitBarcodes'], $financialYear, ['normalized' => $variantList, 'code' => $variantList], 20) : [];
            foreach ($unitHits as $row) {
                if ((string)($row['productId'] ?? '') === $id) continue;
                $key = $barcodeNormalize($row['normalized'] ?? $row['code'] ?? '');
                if (isset($seen[$key])) throw new InvalidArgumentException('Barcode ' . ($row['code'] ?? $key) . ' is already registered to another product.');
            }
        }
        $tdsResult=['amount'=>0.0,'rule'=>null,'baseAmount'=>0.0,'transactionBaseAmount'=>0.0,'exempt'=>false,'sec206aa'=>false,'appliedRate'=>0.0];$move=null;$supplier=null;$supplierIsNew=false;$tdsEntry=null;$settings=null;
        if($id===''){
            $settings=loadRecordTable($pdo,BILLCRAFT_TABLES['settings'],$financialYear)[0]??[];
            $taxable=$opening*$buy;$purchaseTotal=$taxable*(1+$gst/100);
            $tdsResult=calculateWithholdingServer($pdo,$financialYear,$settings,'goods',$section,$supplierName,$supplierPan,$purchaseDate,$taxable);
            if((float)$tdsResult['amount']>$purchaseTotal+0.005)throw new InvalidArgumentException('TDS cannot exceed the purchase total including GST.');
            $supplierPayment=max(0.0,$purchaseTotal-(float)$tdsResult['amount']);
            if($method==='Credit'&&$reference===''&&$supplierName==='')throw new InvalidArgumentException('Enter a supplier name or invoice reference for a credit purchase.');
            if($method!=='Credit'){$metrics=bcDeltaDashboard($pdo,$financialYear);$account=(str_contains(strtolower($method),'bank')||str_contains(strtolower($method),'upi')||str_contains(strtolower($method),'cheque'))?'bank':'cash';$available=(float)($metrics['accounts'][$account]??0);if($supplierPayment>$available+0.005)throw new InvalidArgumentException('Insufficient '.$account.' balance. Amount due after TDS: '.number_format($supplierPayment,2,'.','').'; available: '.number_format($available,2,'.','').'.');}
        }
        if($supplierName!==''){
            $supplier=loadRecordByNormalizedField($pdo,BILLCRAFT_TABLES['suppliers'],$financialYear,'name',$supplierName);
            if(!$supplier){$supplier=['id'=>bin2hex(random_bytes(12)),'name'=>$supplierName,'createdAt'=>date('c')];$supplierIsNew=true;}
        }
        if($supplier){
            if($supplierPan!=='')$supplier['pan']=$supplierPan;
            if($supplierState!=='')$supplier['state']=$supplierState;
            if($section!=='')$supplier['tdsSection']=$section;
            $supplier['msmeType']=$supplierMsmeType;
            $supplier['updatedAt']=date('c');
        }
        $timestampField=$id!==''?'updatedAt':'createdAt';
        $productCode=trim((string)($existing['productCode']??''));
        if($productCode==='')$productCode=bcAllocateNextProductCode($pdo,$financialYear);
        $product=array_merge($existing??[],$input,[
            'id'=>$id!==''?$id:bin2hex(random_bytes(12)),'productCode'=>$productCode,'name'=>$name,'hsn'=>trim((string)($input['hsn']??'')),'sku'=>$primarySku,'barcode'=>'','barcodeQty'=>$primarySku!==''?$primaryQty:1.0,
            'barcodes'=>$extraEntries,'scanEachUnitBarcode'=>$scanEach,'unit'=>trim((string)($input['unit']??''))?:'PCS','buy'=>$buy,'sale'=>max(0.0,(float)($input['sale']??0)),'gst'=>$gst,
            'opening'=>$id!==''?$opening:0.0,'min'=>max(0.0,(float)($input['min']??0)),'itcPaid'=>$itc,'openingInputGst'=>$id!==''&&$itc?$opening*$buy*$gst/100:0.0,
            'supplierName'=>$supplierName!==''?$supplierName:(string)($existing['supplierName']??''),
            'supplierState'=>$supplierState!==''?$supplierState:(string)($existing['supplierState']??($supplier['state']??'')),
            'supplierMsmeType'=>$supplierName!==''?$supplierMsmeType:(string)($existing['supplierMsmeType']??'Not MSME / Not verified'),
            'openingDate'=>$id!==''?($existing['openingDate']??date('Y-m-d')):date('Y-m-d'),$timestampField=>date('c')
        ]);
        unset($product['extraBarcodes'],$product['method'],$product['supplierPan'],$product['tdsSection'],$product['reference'],$product['purchaseDate']);
        if($id===''){
            $moveId=bin2hex(random_bytes(12));$productId=(string)$product['id'];
            $openingInputGst=$itc?round($opening*$buy*$gst/100,2):0.0;
            $settings ??= loadRecordTable($pdo,BILLCRAFT_TABLES['settings'],$financialYear)[0]??[];$company=is_array($settings['company']??null)?$settings['company']:[];$companyState=trim((string)($company['code']??substr((string)($company['gstin']??''),0,2)));$openingSupplierState=trim((string)($supplierState!==''?$supplierState:($supplier['state']??'')));$openingInterState=$companyState!==''&&$openingSupplierState!==''&&str_pad($companyState,2,'0',STR_PAD_LEFT)!==str_pad($openingSupplierState,2,'0',STR_PAD_LEFT);if($itc){[$opCp,$opSp,$opIp]=InvoiceMath::splitTax((int)round($opening*$buy*100),$gst,$openingInterState);$openingCgst=$opCp/100.0;$openingSgst=$opSp/100.0;$openingIgst=$opIp/100.0;$openingInputGst=round($openingCgst+$openingSgst+$openingIgst,2);}else{$openingCgst=0.0;$openingSgst=0.0;$openingIgst=0.0;}
            $move=['id'=>$moveId,'pid'=>$productId,'name'=>$name,'createdAt'=>date('c'),'type'=>'Purchase','qty'=>$opening,'cost'=>$opening*$buy,'paidAmount'=>$method==='Credit'?0.0:max(0.0,$purchaseTotal-(float)$tdsResult['amount']),'buy'=>$buy,'sale'=>$product['sale'],'gst'=>$gst,'inputGst'=>$openingInputGst,'cgst'=>$openingCgst,'sgst'=>$openingSgst,'igst'=>$openingIgst,'itcPaid'=>$itc,'date'=>$purchaseDate,'method'=>$method,'supplierPan'=>$supplierPan,'supplierState'=>$openingSupplierState,'tdsSection'=>$section,'tdsWithheld'=>(float)$tdsResult['amount'],'ref'=>$reference,'supplier'=>$supplier['name']??($method==='Credit'?($supplierName?:$reference):null),'supplierId'=>$supplier['id']??null];
            if($tdsResult['rule']){$post=$purchaseDate>='2026-04-01';$statutory=(string)($tdsResult['rule']['statutorySection']??'');$tdsEntry=['id'=>bin2hex(random_bytes(12)),'date'=>$purchaseDate,'kind'=>'payable','section'=>$section,'statutorySection'=>$post?$statutory:$section,'statutorySectionNeedsMapping'=>$post&&$statutory==='','party'=>$supplier['name']??$supplierName,'pan'=>$supplierPan,'baseAmount'=>(float)$tdsResult['transactionBaseAmount'],'taxableBaseAmount'=>(float)$tdsResult['baseAmount'],'amount'=>(float)$tdsResult['amount'],'status'=>(float)$tdsResult['amount']>0?(!empty($tdsResult['sec206aa'])?'Withheld (Sec 206AA higher rate)':'Withheld'):(empty($tdsResult['exempt'])?'Below threshold':'Exempt - turnover criteria not met'),'sourceType'=>'Stock Purchase','sourceId'=>$moveId,'sourceRef'=>$reference,'ruleId'=>(string)($tdsResult['rule']['id']??''),'incomeTaxCreditEligible'=>false,'ref'=>'Auto TDS - Stock Purchase - '.$reference.' - '.$financialYear];}
        }
        $keptUnitCodes=[];if($scanEach)foreach($extraEntries as $entry)if(abs((float)$entry['qty']-1)<0.000001)$keptUnitCodes[$barcodeNormalize($entry['code'])]=$entry['code'];
        $deleteUnitIds=[];$unitUpserts=[];
        if($scanEach){
            $unitRows = $existing ? loadRecordsByFieldValues($pdo, BILLCRAFT_TABLES['unitBarcodes'], $financialYear, ['productId'=>[$id]]) : [];
            foreach($unitRows as $row){if((string)($row['productId']??'')!==(string)$product['id']||($row['uniqueUnit']??false)!==true)continue;$normalized=$barcodeNormalize($row['normalized']??$row['code']??'');if(!isset($keptUnitCodes[$normalized]))$deleteUnitIds[]=(string)($row['id']??'');else{$unitUpserts[$normalized]=$row;}}
            foreach($keptUnitCodes as $normalized=>$code){$row=$unitUpserts[$normalized]??['id'=>bin2hex(random_bytes(12))];$row=array_merge($row,['code'=>$code,'normalized'=>$normalized,'productId'=>$product['id'],'productName'=>$name,'qtyPerScan'=>1,'uniqueUnit'=>true,'buyRate'=>$buy,'saleRate'=>$product['sale'],'gstRate'=>$gst,'unit'=>$product['unit'],'purchaseRateWithGst'=>$id===''?$buy*(1+$gst/100):(float)($row['purchaseRateWithGst']??0),'source'=>$id!==''?'product-unit-scan':'stock-in-unit-scan','stockMoveId'=>$id!==''?null:$moveId??null,'createdAt'=>$id!==''?($row['createdAt']??date('c')):$purchaseDate.'T12:00:00','financialYear'=>$financialYear]);$unitUpserts[$normalized]=$row;}}
        ensureRecordColumns($pdo,BILLCRAFT_TABLES['products'],$product);if($move)ensureRecordColumns($pdo,BILLCRAFT_TABLES['moves'],$move);if($supplier)ensureRecordColumns($pdo,BILLCRAFT_TABLES['suppliers'],$supplier);if($tdsEntry)ensureRecordColumns($pdo,BILLCRAFT_TABLES['tdsEntries'],$tdsEntry);foreach($unitUpserts as $row)ensureRecordColumns($pdo,BILLCRAFT_TABLES['unitBarcodes'],$row);
        $pdo->beginTransaction();try{
            $deferredProjections=['invoices'=>[],'products'=>[]];
            upsertRecord($pdo,BILLCRAFT_TABLES['products'],$financialYear,(string)$product['id'],$product,$id==='',$deferredProjections);
            if($move)upsertRecord($pdo,BILLCRAFT_TABLES['moves'],$financialYear,$move['id'],$move,true,$deferredProjections);
            if($supplier)upsertRecord($pdo,BILLCRAFT_TABLES['suppliers'],$financialYear,(string)$supplier['id'],$supplier,$supplierIsNew,$deferredProjections);
            if($tdsEntry)upsertRecord($pdo,BILLCRAFT_TABLES['tdsEntries'],$financialYear,$tdsEntry['id'],$tdsEntry,true,$deferredProjections);
            if($deleteUnitIds){foreach($deleteUnitIds as $unitId)if($unitId!=='')deleteRecord($pdo,BILLCRAFT_TABLES['unitBarcodes'],$financialYear,(string)$unitId,$deferredProjections);}
            foreach($unitUpserts as $row)upsertRecord($pdo,BILLCRAFT_TABLES['unitBarcodes'],$financialYear,(string)$row['id'],$row,$id==='',$deferredProjections);
            foreach(array_keys($deferredProjections['products']) as $prodId)bcDeltaProductProjection($pdo,$financialYear,(string)$prodId);
            recordAuditTrail($pdo, $financialYear, 'products', (string)$product['id'], 'UPSERT', null, $product, 'Product ' . ($product['name'] ?? ''));
            $pdo->commit();
        }catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();throw $error;}
        respond(200,['ok'=>true,'product'=>$product,'move'=>$move,'supplier'=>$supplier,'tdsEntry'=>$tdsEntry,'unitBarcodes'=>array_values($unitUpserts),'message'=>$id!==''?'Product updated (Code: '.$productCode.').':'Product & opening stock saved (Unique Code: '.$productCode.').']);
    }

    if ($action === 'save_expense') {
        $financialYear=financialYearFrom($request); $database=(string)($_SESSION['billcraft_mysql_database']??'');
        if($database===''||!accountAuthenticatedFor($database))respond(401,['ok'=>false,'error'=>'Sign in to this database before saving expenses.']);
        if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
        $input=$request['expense']??null; if(!is_array($input))throw new InvalidArgumentException('Expense data is required.');
        $id = trim((string)($input['id'] ?? ''));
        if ($isClientUser && $id !== '') {
            respond(403, ['ok'=>false, 'error'=>'क्लाइंट केवल नई प्रविष्टि जोड़ सकते हैं। मौजूदा खर्च में संपादन की अनुमति नहीं है।']);
        }
        $amount=(float)($input['amount']??0); $gst=(float)($input['gstAmount']??0); $date=(string)($input['date']??'');
        $party=trim((string)($input['party']??'')); $pan=strtoupper(trim((string)($input['partyPan']??''))); $section=strtoupper(trim((string)($input['tdsSection']??'')));
        $tdsCategory=strtolower(trim((string)($input['tdsCategory']??'expense')));
        if(!in_array($tdsCategory,['expense','service'],true))throw new InvalidArgumentException('Choose a valid expense or service TDS category.');
        if($amount<=0||!is_finite($amount))throw new InvalidArgumentException('Expense amount must be greater than zero.');
        if($party==='')throw new InvalidArgumentException('Payee or vendor is required.');
        if($gst<0||$gst>$amount+0.005)throw new InvalidArgumentException('GST must be between zero and the bill total.');
        $itc=($input['itcPaid']??false)===true; if($itc&&$gst<=0)throw new InvalidArgumentException('Enter the GST amount before marking this expense ITC-eligible.');
        if(!preg_match('/\A\d{4}-\d{2}-\d{2}\z/',$date)||!checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4)))throw new InvalidArgumentException('Enter a valid expense date.');
        if(!preg_match('/\AFY (\d{4})-(\d{2})\z/',$financialYear,$fyParts))throw new InvalidArgumentException('Financial year is invalid.');
        $fyStart=(int)$fyParts[1]; $fyFrom=sprintf('%04d-04-01',$fyStart); $fyTo=sprintf('%04d-03-31',$fyStart+1);
        if($date<$fyFrom||$date>$fyTo)throw new InvalidArgumentException('Expense date must fall within the active financial year.');
        $explicitBase=trim((string)($input['tdsBase']??'')); $transactionBase=$explicitBase===''?max(0.0,$amount-$gst):(float)$explicitBase;
        if(!is_finite($transactionBase)||$transactionBase<0)throw new InvalidArgumentException('TDS base must be a non-negative amount.');
        $pdo=databaseConnection($database,$config); createSchema($pdo);
        $existing = $id !== '' ? loadRecordById($pdo, BILLCRAFT_TABLES['expenses'], $financialYear, $id) : null;
        if ($id !== '' && !$existing) throw new InvalidArgumentException('The expense record to update was not found.');
        $category=trim((string)($input['category']??''))?:'General Expense';
        $expIgst=max(0.0,(float)($input['igst']??0));$expCgst=max(0.0,(float)($input['cgst']??0));$expSgst=max(0.0,(float)($input['sgst']??0));if(($expIgst+$expCgst+$expSgst)<=0.005&&$gst>0.005){$expInter=!empty($input['isInterState'])||strtoupper(trim((string)($input['gstType']??'')))==='IGST';if($expInter){$expIgst=round($gst,2);$expCgst=0.0;$expSgst=0.0;}else{$expCgst=round($gst/2.0,2);$expSgst=round($gst-$expCgst,2);$expIgst=0.0;}}

        bcAssertAccountingPeriodOpen($pdo,$financialYear,$date,'expense entry');
        seedDefaultTdsRules($pdo,$financialYear); $settings=loadRecordTable($pdo,BILLCRAFT_TABLES['settings'],$financialYear)[0]??[];
        $withholding = calculateWithholdingServer($pdo, $financialYear, $settings, $tdsCategory, $section, $party, $pan, $date, $transactionBase);
        $rule = $withholding['rule'];
        $tdsAmount = (float)$withholding['amount'];
        $chargeableBase = (float)$withholding['baseAmount'];
        $sec206aa = (bool)$withholding['sec206aa'];
        $exempt = (bool)$withholding['exempt'];
        if($tdsAmount>$amount+0.005)throw new InvalidArgumentException('TDS cannot exceed the expense amount.');
        $cashAmount=round(max(0.0,$amount-$tdsAmount),2);
        $customDue = trim((string)($input['dueDate'] ?? ''));
        $dueDate = ($customDue !== '' && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $customDue) && checkdate((int)substr($customDue,5,2),(int)substr($customDue,8,2),(int)substr($customDue,0,4)) && $customDue >= $date && $customDue <= $fyTo)
            ? $customDue
            : $date;
        $serviceStatusRaw = strtolower(trim((string)($input['serviceStatus'] ?? ($existing['serviceStatus'] ?? 'inactive'))));
        $serviceStatus = $serviceStatusRaw === 'active' ? 'Active' : 'Inactive';
        $today = date('Y-m-d');
        $curYm = substr($today, 0, 7);
        $expenseId = $existing ? (string)$existing['id'] : bin2hex(random_bytes(12));
        $existingPayments = $existing && is_array($existing['payments'] ?? null) ? $existing['payments'] : [];
        $existingPaid = $existing ? (float)($existing['paidAmount'] ?? 0) : 0.0;

        $frozenDue = $existing ? round(max(0.0, (float)($existing['frozenDueAmount'] ?? 0)), 2) : 0.0;
        $activeCycleStart = $existing ? trim((string)($existing['activeCycleStartMonth'] ?? '')) : '';
        $lastAccruedMonth = $existing ? trim((string)($existing['lastAccruedMonth'] ?? '')) : '';
        $prevActive = $existing && strtolower(trim((string)($existing['serviceStatus'] ?? 'inactive'))) === 'active';
        if (!$existing) {
            if ($serviceStatus === 'Active') {
                $activeCycleStart = substr($date, 0, 7);
                $frozenDue = 0.0;
            } else {
                $frozenDue = $cashAmount;
                $lastAccruedMonth = substr($date, 0, 7);
                $activeCycleStart = '';
            }
        } elseif ($prevActive && $serviceStatus !== 'Active') {
            $prevCycle = bcComputeExpenseCycleState($existing, $financialYear, $today);
            $frozenDue = $prevCycle['totalDue'];
            $lastAccruedMonth = $curYm;
            $activeCycleStart = '';
        } elseif (!$prevActive && $serviceStatus === 'Active') {
            $activeCycleStart = ($lastAccruedMonth === $curYm) ? bcNextYearMonth($curYm) : $curYm;
        } elseif ($serviceStatus === 'Inactive' && ($frozenDue <= 0.005 || abs($frozenDue - (float)($existing['cashAmount'] ?? 0)) < 0.01)) {
            $frozenDue = $cashAmount;
        }

        $expense = array_merge($existing ?? [], [
            'id' => $expenseId,
            'date' => $date,
            'dueDate' => $dueDate,
            'createdAt' => $existing['createdAt'] ?? date('c'),
            'updatedAt' => date('c'),
            'amount' => round($amount, 2),
            'cashAmount' => $cashAmount,
            'paidAmount' => round($existingPaid, 2),
            'payments' => $existingPayments,
            'tdsWithheld' => round($tdsAmount, 2),
            'tdsSection' => $section,
            'tdsCategory' => $tdsCategory,
            'party' => $party,
            'partyPan' => $pan,
            'tdsBase' => round($transactionBase, 2),
            'gstAmount' => round($gst, 2),
            'itcPaid' => $itc,
            'cgst' => round($expCgst, 2),
            'sgst' => round($expSgst, 2),
            'igst' => round($expIgst, 2),
            'inputGst' => $itc ? round($gst, 2) : 0.0,
            'category' => $category,
            'note' => (string)($input['note'] ?? ''),
            'serviceStatus' => $serviceStatus,
            'frozenDueAmount' => $frozenDue,
            'activeCycleStartMonth' => $activeCycleStart,
            'lastAccruedMonth' => $lastAccruedMonth,
        ]);
        $cycle = bcComputeExpenseCycleState($expense, $financialYear, $today);
        $expense['balanceDue'] = $cycle['balanceDue'];
        $expense['advanceAmount'] = $cycle['advanceAmount'];
        $expense['totalDue'] = $cycle['totalDue'];
        $expense['unpaidMonthsCount'] = $cycle['unpaidMonthsCount'];
        $expense['paymentStatus'] = $cycle['paymentStatus'];
        $expense['isOverdue'] = $cycle['isOverdue'];
        $expense['effectiveExpenseAmount'] = round(max(0.0, max((float)$cycle['totalDue'], (float)$expense['paidAmount'], (float)$expense['amount']) - (float)$expense['inputGst']), 2);

        $tdsEntry=null;
        if($rule){$postTransition=$date>='2026-04-01';$statutory=(string)($rule['statutorySection']??'');$existingTds=$existing?findRecordTableMatch($pdo,BILLCRAFT_TABLES['tdsEntries'],$financialYear,static fn($row)=>(string)($row['sourceId']??'')===$expenseId,['id']):null;$tdsEntry=['id'=>$existingTds?(string)$existingTds['id']:bin2hex(random_bytes(12)),'date'=>$date,'kind'=>'payable','section'=>$section,'statutorySection'=>$postTransition?$statutory:$section,'statutorySectionNeedsMapping'=>$postTransition&&$statutory==='','party'=>$party,'pan'=>$pan,'baseAmount'=>round($transactionBase,2),'taxableBaseAmount'=>round($chargeableBase,2),'amount'=>round($tdsAmount,2),'status'=>$tdsAmount>0?($sec206aa?'Withheld (Sec 206AA higher rate)':'Withheld'):($exempt?'Exempt - turnover criteria not met':'Below threshold'),'sourceType'=>'Business Expense','sourceId'=>$expense['id'],'sourceRef'=>$category,'ruleId'=>(string)($rule['id']??''),'incomeTaxCreditEligible'=>false,'ref'=>'Auto TDS - Business Expense - '.$category.' - '.$financialYear];}
        ensureRecordColumns($pdo,BILLCRAFT_TABLES['expenses'],$expense);if($tdsEntry)ensureRecordColumns($pdo,BILLCRAFT_TABLES['tdsEntries'],$tdsEntry);
        $pdo->beginTransaction();try{upsertRecord($pdo,BILLCRAFT_TABLES['expenses'],$financialYear,$expense['id'],$expense);if($tdsEntry)upsertRecord($pdo,BILLCRAFT_TABLES['tdsEntries'],$financialYear,$tdsEntry['id'],$tdsEntry);recordAuditTrail($pdo,$financialYear,'expenses',$expense['id'],$existing?'UPDATE':'INSERT',$existing,$expense,($existing?'Expense updated: ':'Expense bill saved: ').$category.' · '.$party);$pdo->commit();}catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();throw $error;}
        respond(200,['ok'=>true,'expense'=>$expense,'tdsEntry'=>$tdsEntry,'message'=>$existing?'Expense record updated by PHP backend.':'Expense bill saved as unpaid; record payment from the expense register when settled.']);
    }

    if ($action === 'toggle_expense_status') {
        $financialYear = financialYearFrom($request);
        $database = (string)($_SESSION['billcraft_mysql_database'] ?? '');
        if ($database === '' || !accountAuthenticatedFor($database)) respond(401, ['ok'=>false,'error'=>'Sign in before updating expense status.']);
        if ($isClientUser) respond(403, ['ok'=>false,'error'=>'क्लाइंट खर्च स्थिति नहीं बदल सकते।']);
        $expenseId = trim((string)($request['id'] ?? ''));
        $nextRaw = strtolower(trim((string)($request['serviceStatus'] ?? '')));
        if ($expenseId === '' || !in_array($nextRaw, ['active','inactive'], true)) throw new InvalidArgumentException('Expense ID and valid status (Active/Inactive) are required.');
        $nextStatus = $nextRaw === 'active' ? 'Active' : 'Inactive';
        $pdo = databaseConnection($database, $config); createSchema($pdo);
        $expense = loadRecordById($pdo, BILLCRAFT_TABLES['expenses'], $financialYear, $expenseId);
        if (!$expense) throw new InvalidArgumentException('Expense record was not found.');

        $today = date('Y-m-d');
        $curYm = substr($today, 0, 7);
        $prevActive = strtolower(trim((string)($expense['serviceStatus'] ?? 'inactive'))) === 'active';
        if ($prevActive && $nextStatus === 'Inactive') {
            $prevCycle = bcComputeExpenseCycleState($expense, $financialYear, $today);
            $expense['frozenDueAmount'] = $prevCycle['totalDue'];
            $expense['lastAccruedMonth'] = $curYm;
            $expense['activeCycleStartMonth'] = '';
        } elseif (!$prevActive && $nextStatus === 'Active') {
            $hasHistory = isset($expense['lastAccruedMonth']) || isset($expense['frozenDueAmount']);
            if (!$hasHistory) {
                $billYm = substr((string)($expense['date'] ?? $today), 0, 7);
                if ($billYm === $curYm) {
                    $expense['frozenDueAmount'] = 0.0;
                    $expense['activeCycleStartMonth'] = $curYm;
                } else {
                    $expense['frozenDueAmount'] = round(max(0.0, (float)($expense['cashAmount'] ?? $expense['amount'] ?? 0)), 2);
                    $expense['activeCycleStartMonth'] = $curYm;
                }
            } else {
                $expense['frozenDueAmount'] = round(max(0.0, (float)($expense['frozenDueAmount'] ?? 0)), 2);
                $expense['activeCycleStartMonth'] = ((string)($expense['lastAccruedMonth'] ?? '') === $curYm)
                    ? bcNextYearMonth($curYm)
                    : $curYm;
            }
        }
        $expense['serviceStatus'] = $nextStatus;
        $expense['updatedAt'] = date('c');
        $cycle = bcComputeExpenseCycleState($expense, $financialYear, $today);
        $expense['paidAmount'] = $cycle['paidAmount'];
        $expense['balanceDue'] = $cycle['balanceDue'];
        $expense['advanceAmount'] = $cycle['advanceAmount'];
        $expense['totalDue'] = $cycle['totalDue'];
        $expense['unpaidMonthsCount'] = $cycle['unpaidMonthsCount'];
        $expense['paymentStatus'] = $cycle['paymentStatus'];
        $expense['isOverdue'] = $cycle['isOverdue'];
        $expense['effectiveExpenseAmount'] = round(max(0.0, max((float)$cycle['totalDue'], (float)$expense['paidAmount'], (float)($expense['amount'] ?? 0)) - (float)($expense['inputGst'] ?? 0)), 2);

        ensureRecordColumns($pdo, BILLCRAFT_TABLES['expenses'], $expense);
        upsertRecord($pdo, BILLCRAFT_TABLES['expenses'], $financialYear, $expenseId, $expense);
        recordAuditTrail($pdo, $financialYear, 'expenses', $expenseId, 'UPDATE', null, ['serviceStatus' => $nextStatus], 'Expense monthly toggle updated to ' . $nextStatus);
        respond(200, ['ok'=>true, 'expense'=>$expense, 'message'=>($expense['category'] ?? 'Expense') . ' ' . $nextStatus . ' कर दिया गया।']);
    }

    if ($action === 'pay_expense') {
        $financialYear=financialYearFrom($request);$database=(string)($_SESSION['billcraft_mysql_database']??'');if($database===''||!accountAuthenticatedFor($database))respond(401,['ok'=>false,'error'=>'Sign in before paying an expense bill.']);
        $input=$request['payment']??[];if(!is_array($input))throw new InvalidArgumentException('Expense payment data is required.');$expenseId=trim((string)($input['expenseId']??''));$amount=round((float)($input['amount']??0),2);$date=(string)($input['date']??'');$method=(string)($input['method']??'Bank Transfer');if($expenseId===''||!is_finite($amount)||$amount<=0||!in_array($method,['Cash','Bank Transfer','UPI'],true)||!preg_match('/\A\d{4}-\d{2}-\d{2}\z/',$date)||!checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4)))throw new InvalidArgumentException('Enter a valid expense, payment date, mode and positive amount.');
        $pdo=databaseConnection($database,$config);createSchema($pdo);if(!preg_match('/\AFY (\d{4})-(\d{2})\z/',$financialYear,$fyParts))throw new InvalidArgumentException('Financial year is invalid.');$fyStart=(int)$fyParts[1];if($date<sprintf('%04d-04-01',$fyStart)||$date>sprintf('%04d-03-31',$fyStart+1))throw new InvalidArgumentException('Payment date must fall within the active financial year.');
        bcAssertAccountingPeriodOpen($pdo,$financialYear,$date,'expense payment');
        $expenseMatch=findRecordTableMatch($pdo,BILLCRAFT_TABLES['expenses'],$financialYear,static fn($row)=>(string)($row['id']??'')===$expenseId,['id']);$expense=$expenseMatch?loadRecordById($pdo,BILLCRAFT_TABLES['expenses'],$financialYear,(string)$expenseMatch['id']):null;if(!$expense)throw new InvalidArgumentException('Expense bill was not found.');
        $today = date('Y-m-d');
        $cycleBefore = bcComputeExpenseCycleState($expense, $financialYear, $today);
        $paid = (float)$cycleBefore['paidAmount'];
        $payments = is_array($expense['payments'] ?? null) ? $expense['payments'] : [];
        $isBank=str_contains(strtolower($method),'bank')||str_contains(strtolower($method),'upi');if($date<=$today){$metrics=bcDeltaDashboard($pdo,$financialYear);$account=$isBank?'bank':'cash';if($amount>(float)($metrics['accounts'][$account]??0)+0.005)throw new InvalidArgumentException('Insufficient '.$account.' balance for this expense payment.');}
        $paymentNote=trim((string)($input['note']??''));$payments[]=['id'=>bin2hex(random_bytes(12)),'date'=>$date,'amount'=>$amount,'method'=>$method,'note'=>$paymentNote!==''?$paymentNote:'Expense bill payment · '.(string)($expense['party']??''),'createdAt'=>date('c')];
        $expense['payments']=$payments;
        $expense['paidAmount']=round($paid+$amount,2);
        $expense['lastPaymentDate']=$date;
        $expense['updatedAt']=date('c');
        $cycleAfter = bcComputeExpenseCycleState($expense, $financialYear, $today);
        $expense['balanceDue'] = $cycleAfter['balanceDue'];
        $expense['advanceAmount'] = $cycleAfter['advanceAmount'];
        $expense['totalDue'] = $cycleAfter['totalDue'];
        $expense['unpaidMonthsCount'] = $cycleAfter['unpaidMonthsCount'];
        $expense['paymentStatus'] = $cycleAfter['paymentStatus'];
        $expense['isOverdue'] = $cycleAfter['isOverdue'];
        $expense['effectiveExpenseAmount'] = round(max(0.0, max((float)$cycleAfter['totalDue'], (float)$expense['paidAmount'], (float)($expense['amount'] ?? 0)) - (float)($expense['inputGst'] ?? 0)), 2);
        ensureRecordColumns($pdo,BILLCRAFT_TABLES['expenses'],$expense);upsertRecord($pdo,BILLCRAFT_TABLES['expenses'],$financialYear,$expenseId,$expense);recordAuditTrail($pdo,$financialYear,'expenses',$expenseId,'UPDATE',null,$expense,'Expense payment ₹'.number_format($amount,2,'.','').' via '.$method);
        $expWarnings=[];if($method==='Cash'&&$amount>10000.0)$expWarnings[]='Section 40A(3) Income Tax Act: Cash expenditure above ₹10,000 may be disallowed as a tax deduction.';
        $payMsg = $expense['advanceAmount'] > 0.005
            ? ('Expense paid with advance of ₹' . number_format($expense['advanceAmount'], 2, '.', '') . ' carried forward.')
            : ($expense['paymentStatus'] === 'Paid' ? 'Expense due paid in full.' : 'Partial expense payment saved.');
        respond(200,['ok'=>true,'expense'=>$expense,'complianceWarnings'=>$expWarnings,'message'=>$payMsg]);
    }


    if ($action === 'save_manual_tax_record') {
        $financialYear=financialYearFrom($request);$database=(string)($_SESSION['billcraft_mysql_database']??'');
        if($database===''||!accountAuthenticatedFor($database))respond(401,['ok'=>false,'error'=>'Sign in before saving tax records.']);
        $input=$request['record']??null;if(!is_array($input))throw new InvalidArgumentException('Tax record data is required.');
        $kind=(string)($input['kind']??'');$pdo=databaseConnection($database,$config);createSchema($pdo);
        $date=trim((string)($input['date']??''));$dateObj=DateTimeImmutable::createFromFormat('!Y-m-d',$date);
        if(!$dateObj||$dateObj->format('Y-m-d')!==$date)throw new InvalidArgumentException('Enter a valid tax record date.');
        if(!preg_match('/\AFY (\d{4})-(\d{2})\z/',$financialYear,$fyMatch))throw new InvalidArgumentException('Financial year is invalid.');
        if($date< sprintf('%04d-04-01',(int)$fyMatch[1])||$date>sprintf('%04d-03-31',(int)$fyMatch[1]+1))throw new InvalidArgumentException('Tax record date must be within the active financial year.');
        if($kind==='tds'){
            $party=trim((string)($input['party']??''));$amount=round((float)($input['amount']??0),2);$base=round((float)($input['baseAmount']??0),2);$tdsKind=(string)($input['tdsKind']??'payable');$section=trim((string)($input['section']??''));
            if($party===''||!is_finite($amount)||$amount<=0||!is_finite($base)||$base<0||!in_array($tdsKind,['payable','receivable','tcs'],true)||!preg_match('/\A(?:\d{3}[A-Z]?|206C)\z/',$section))throw new InvalidArgumentException('Enter a valid party, section, category and positive TDS/TCS amount.');
            $record=['id'=>bin2hex(random_bytes(12)),'date'=>$date,'kind'=>$tdsKind,'section'=>$section,'party'=>$party,'baseAmount'=>$base,'amount'=>$amount,'ref'=>substr(trim((string)($input['ref']??'')),0,200),'status'=>trim((string)($input['ref']??''))?:'Recorded','createdAt'=>date('c'),'sourceType'=>'Manual TDS/TCS record'];
            if($base>0&&$amount>$base+0.005)throw new InvalidArgumentException('TDS/TCS amount cannot exceed its base amount.');
            ensureRecordColumns($pdo,BILLCRAFT_TABLES['tdsEntries'],$record);upsertRecord($pdo,BILLCRAFT_TABLES['tdsEntries'],$financialYear,$record['id'],$record);respond(200,['ok'=>true,'record'=>$record,'message'=>'TDS/TCS record saved by PHP backend.']);
        }
        if($kind==='credit_note'){
            $type=(string)($input['type']??'Credit Note');$number=trim((string)($input['no']??''));$taxable=round((float)($input['taxable']??0),2);$rate=is_numeric($input['gstRate']??null)?(float)$input['gstRate']:NAN;$reason=trim((string)($input['reason']??''));$origInv=trim((string)($input['origInv']??''));
            if(!in_array($type,['Credit Note','Debit Note'],true)||$number===''||$taxable<=0||!is_finite($taxable)||!is_finite($rate)||$rate<0||$rate>100||$reason===''||$origInv==='')throw new InvalidArgumentException('Enter a valid note number, invoice, reason, taxable amount and GST rate.');
            $notes=loadRecordTable($pdo,BILLCRAFT_TABLES['creditNotes'],$financialYear);foreach($notes as $old)if(strcasecmp((string)($old['no']??''),$number)===0)throw new InvalidArgumentException('This credit/debit note number already exists.');
            $invoiceId='';$invoiceNo=$origInv;$invoiceCustomer='';$noteIsIgst=false;if($origInv!=='Manual'){foreach(loadRecordTable($pdo,BILLCRAFT_TABLES['invoices'],$financialYear) as $invoice)if(strcasecmp(trim((string)($invoice['no']??'')),$origInv)===0){$invoiceId=(string)($invoice['id']??'');$invoiceNo=(string)$invoice['no'];$invoiceCustomer=(string)($invoice['customer']??'');$noteIsIgst=!empty($invoice['isIgst'])||!empty($invoice['igst']);break;}if($invoiceId==='')throw new InvalidArgumentException('The linked original invoice was not found.');}
                        $returnQty=(float)($input['returnQty']??0);$returnLineIndex=(int)($input['returnLineIndex']??-1);$returnProductId='';$returnProductName='';if($returnQty>0){if($type!=='Credit Note'||!is_finite($returnQty)||$returnLineIndex<0||$invoiceId==='')throw new InvalidArgumentException('Select a valid sales invoice product and return quantity.');$linkedInvoice=loadRecordById($pdo,BILLCRAFT_TABLES['invoices'],$financialYear,$invoiceId);if(!$linkedInvoice)throw new InvalidArgumentException('Original invoice was not found.');$linkedItems=is_array($linkedInvoice['items']??null)?$linkedInvoice['items']:(json_decode((string)($linkedInvoice['items']??'[]'),true)??[]);if(!isset($linkedItems[$returnLineIndex])||!is_array($linkedItems[$returnLineIndex]))throw new InvalidArgumentException('Returned product line is not present on the original invoice.');$returnLine=$linkedItems[$returnLineIndex];$returnProductId=(string)($returnLine['pid']??$returnLine['productId']??'');$soldQty=max(0.0,(float)($returnLine['net']??$returnLine['qty']??$returnLine['quantity']??0));$previousQty=0.0;foreach($notes as $prior)if((string)($prior['origInvId']??'')===$invoiceId&&(string)($prior['returnProductId']??'')===$returnProductId&&(int)($prior['returnLineIndex']??-1)===$returnLineIndex)$previousQty+=(float)($prior['returnQty']??0);$remainingQty=max(0.0,$soldQty-$previousQty);if($returnQty>$remainingQty+0.000001)throw new InvalidArgumentException('Return quantity exceeds remaining quantity: '.number_format($remainingQty,3,'.','').'.');$rate=(float)($returnLine['gst']??$returnLine['gstRate']??$rate);$returnProductName=(string)($returnLine['name']??$returnLine['product']??'Product');}
            if ($returnQty > 0) {
                [$taxable, $noteCgst, $noteSgst, $noteIgst] = bcInvoiceReturnAmounts($returnLine, $returnQty, $soldQty, $noteIsIgst, $previousQty);
            } else {
                [$noteCp, $noteSp, $noteIp] = InvoiceMath::splitTax((int)round($taxable * 100), $rate, $noteIsIgst);
                $noteCgst = $noteCp / 100.0;
                $noteSgst = $noteSp / 100.0;
                $noteIgst = $noteIp / 100.0;
                $gstAmount = round($noteCgst + $noteSgst + $noteIgst, 2);
            }
            $deductionPercent=$type==='Credit Note'?(float)($input['deductionPercent']??0):0.0;$settlement=calculateReturnSettlement($taxable,$noteCgst,$noteSgst,$noteIgst,$deductionPercent);$taxable=$settlement['taxable'];$noteCgst=$settlement['cgst'];$noteSgst=$settlement['sgst'];$noteIgst=$settlement['igst'];$gstAmount=round($noteCgst+$noteSgst+$noteIgst,2);$customer=$invoiceCustomer!==''?$invoiceCustomer:(trim((string)($input['customer']??''))?:'Customer');$record=['id'=>bin2hex(random_bytes(12)),'type'=>$type,'no'=>$number,'date'=>$date,'origInv'=>$invoiceNo,'origInvId'=>$invoiceId,'customer'=>$customer,'taxable'=>$taxable,'gstRate'=>$rate,'gstAmt'=>$gstAmount,'isIgst'=>$noteIsIgst,'cgst'=>$noteCgst,'sgst'=>$noteSgst,'igst'=>$noteIgst,'total'=>round($taxable+$gstAmount,2),'reason'=>$reason,'deductionPercent'=>$deductionPercent,'deductionAmount'=>$settlement['deduction'],'grossBeforeDeduction'=>$settlement['gross'],'createdAt'=>date('c')];$returnMove=null;if($returnQty>0){$record['returnQty']=$returnQty;$record['returnLineIndex']=$returnLineIndex;$record['returnProductId']=$returnProductId;$record['returnProductName']=$returnProductName;$returnBuy=max(0.0,(float)($returnLine['buy']??0));$returnMove=['id'=>bin2hex(random_bytes(12)),'pid'=>$returnProductId,'name'=>$returnProductName,'date'=>$date,'type'=>'Customer Return','qty'=>$returnQty,'cost'=>round($returnQty*$returnBuy,2),'buy'=>$returnBuy,'sale'=>(float)($returnLine['rate']??0),'gst'=>$rate,'inputGst'=>0,'itcPaid'=>false,'ref'=>$number,'inv'=>$invoiceId,'batchId'=>$returnLine['batchId']??null,'invoiceLineIndex'=>$returnLineIndex,'returnLineIndex'=>$returnLineIndex,'method'=>'Non-cash','createdAt'=>date('c')];$record['returnMoveId']=$returnMove['id'];}$refundEntry=null;if($type==='Credit Note'&&$settlement['refund']>0){$refundMethod=trim((string)($input['refundMethod']??'Bank Transfer'));$refundAccount=(str_contains(strtolower($refundMethod),'bank')||str_contains(strtolower($refundMethod),'upi')||str_contains(strtolower($refundMethod),'cheque'))?'Bank':'Cash';if($date<=date('Y-m-d')){$metrics=bcDeltaDashboard($pdo,$financialYear);if($settlement['refund']>(float)($metrics['accounts'][strtolower($refundAccount)]??0)+0.005)throw new InvalidArgumentException('Insufficient '.$refundAccount.' balance for customer refund.');}$refundEntry=['id'=>bin2hex(random_bytes(12)),'date'=>$date,'account'=>$refundAccount,'type'=>'Withdrawal','amount'=>$settlement['refund'],'method'=>$refundMethod,'reference'=>$invoiceNo,'notes'=>'GST Credit Note '.$number.' · Customer '.$customer.' · Product '.$returnProductName.' · Qty '.$returnQty.' · Taxable ₹'.number_format($taxable,2,'.','').' · CGST ₹'.number_format($noteCgst,2,'.','').' · SGST ₹'.number_format($noteSgst,2,'.','').' · IGST ₹'.number_format($noteIgst,2,'.','').' · Deduction '.$deductionPercent.'% (₹'.number_format($settlement['deduction'],2,'.','').') · Refund paid ₹'.number_format($settlement['refund'],2,'.',''),'category'=>'customer-return-refund','createdAt'=>date('c')];$record['refundAmount']=$settlement['refund'];$record['refundMethod']=$refundMethod;}
            ensureRecordColumns($pdo,BILLCRAFT_TABLES['creditNotes'],$record);if($returnMove)ensureRecordColumns($pdo,BILLCRAFT_TABLES['moves'],$returnMove);if($refundEntry)ensureRecordColumns($pdo,BILLCRAFT_TABLES['bankEntries'],$refundEntry);$pdo->beginTransaction();try{upsertRecord($pdo,BILLCRAFT_TABLES['creditNotes'],$financialYear,$record['id'],$record);if($returnMove)upsertRecord($pdo,BILLCRAFT_TABLES['moves'],$financialYear,$returnMove['id'],$returnMove);if($refundEntry)upsertRecord($pdo,BILLCRAFT_TABLES['bankEntries'],$financialYear,$refundEntry['id'],$refundEntry);$pdo->commit();}catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();throw $error;}respond(200,['ok'=>true,'record'=>$record,'refundEntry'=>$refundEntry,'returnMove'=>$returnMove,'message'=>'GST credit/debit note, return deduction and refund saved by PHP backend.']);
        }
        throw new InvalidArgumentException('Manual tax record type is invalid.');
    }

    if ($action === 'save_entry') {
        $financialYear=financialYearFrom($request); $database=(string)($_SESSION['billcraft_mysql_database']??'');
        if($database===''||!accountAuthenticatedFor($database))respond(401,['ok'=>false,'error'=>'Sign in to this database before saving entries.']);
        $collection=(string)($request['collection']??''); if(!in_array($collection,['otherEarnings','losses'],true))throw new InvalidArgumentException('This entry type is not supported.');
        $entry=$request['entry']??null; if(!is_array($entry))throw new InvalidArgumentException('Entry data is required.');
        $amount=(float)($entry['amount']??0); if(!is_finite($amount)||$amount<=0)throw new InvalidArgumentException('Enter an amount greater than zero.');
        $date=(string)($entry['date']??date('Y-m-d')); if(!preg_match('/\A\d{4}-\d{2}-\d{2}\z/',$date)||!checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4)))throw new InvalidArgumentException('Enter a valid transaction date.');
        $entry['id']=bin2hex(random_bytes(12)); $entry['amount']=round($amount,2); $entry['date']=$date; $entry['createdAt']=date('c');
        if($collection==='losses'&&trim((string)($entry['category']??''))==='')$entry['category']='Other Loss';
        if($collection==='otherEarnings'&&trim((string)($entry['note']??''))==='')$entry['note']='Scrap / Misc';
        $pdo=databaseConnection($database,$config); createSchema($pdo); ensureRecordColumns($pdo,BILLCRAFT_TABLES[$collection],$entry); upsertRecord($pdo,BILLCRAFT_TABLES[$collection],$financialYear,$entry['id'],$entry);
        respond(200,['ok'=>true,'entry'=>$entry,'message'=>$collection==='losses'?'Loss entry saved.':'Other income entry saved.']);
    }


    if ($action === 'save_tds_rule') {
        $financialYear = financialYearFrom($request);
        $database = (string)($_SESSION['billcraft_mysql_database'] ?? '');
        if ($database === '' || !accountAuthenticatedFor($database)) respond(401, ['ok'=>false,'error'=>'Sign in before changing TDS rules.']);
        $input = $request['rule'] ?? $request;
        if (!is_array($input)) throw new InvalidArgumentException('TDS rule data is required.');
        $operation = (string)($input['operation'] ?? 'save');
        $pdo = databaseConnection($database, $config);
        createSchema($pdo);
        seedDefaultTdsRules($pdo, $financialYear);
        if ($operation === 'turnover') {
            $raw = $input['turnover'] ?? null;
            if ($raw === null || $raw === '' || !is_numeric($raw) || !is_finite((float)$raw) || (float)$raw < 0) throw new InvalidArgumentException('Enter a valid previous-FY business turnover.');
            $settings = loadRecordTable($pdo, BILLCRAFT_TABLES['settings'], $financialYear)[0] ?? ['fy'=>$financialYear];
            $settings['tdsPayerTurnover'] = (float)$raw;
            unset($settings['id']);
            ensureRecordColumns($pdo, BILLCRAFT_TABLES['settings'], $settings);
            upsertRecord($pdo, BILLCRAFT_TABLES['settings'], $financialYear, 'state', $settings);
            respond(200, ['ok'=>true,'settings'=>tdsSettingsForYear($pdo,$financialYear),'message'=>'TDS turnover saved in MySQL.']);
        }
        if ($operation === 'delete') {
            $id = $input['id'] ?? '';
            if (!is_string($id) || $id === '') throw new InvalidArgumentException('TDS rule id is required.');
            $delete = $pdo->prepare('DELETE FROM billcraft_tds_rules WHERE financial_year = ? AND id = ?');
            $delete->execute([$financialYear,$id]);
            if ($delete->rowCount() < 1) throw new InvalidArgumentException('TDS rule was not found for the active financial year.');
            respond(200, ['ok'=>true,'settings'=>tdsSettingsForYear($pdo,$financialYear),'message'=>'TDS rule deleted from MySQL.']);
        }
        if ($operation === 'seed_asset_templates') {
            seedDefaultTdsRules($pdo, $financialYear);
            respond(200, ['ok'=>true,'settings'=>tdsSettingsForYear($pdo,$financialYear),'message'=>'Default TDS rules loaded from MySQL.']);
        }
        if ($operation === 'verify') {
            $id = $input['id'] ?? '';
            $status = $input['is_verified'] ?? null;
            if (!is_string($id) || $id === '' || !in_array($status, [true,false,1,0,'1','0','true','false'], true)) {
                throw new InvalidArgumentException('Choose a TDS rule and provide a valid verification status.');
            }
            $exists = $pdo->prepare('SELECT id FROM billcraft_tds_rules WHERE financial_year = ? AND id = ? LIMIT 1');
            $exists->execute([$financialYear,$id]);
            if (!$exists->fetchColumn()) throw new InvalidArgumentException('TDS rule was not found for the active financial year.');
            $verified = in_array($status, [true,1,'1','true'], true);
            $update = $pdo->prepare('UPDATE billcraft_tds_rules SET is_verified = ? WHERE financial_year = ? AND id = ?');
            $update->execute([$verified ? 1 : 0,$financialYear,$id]);
            respond(200, ['ok'=>true,'rules'=>getTdsRules($pdo,$financialYear),'settings'=>tdsSettingsForYear($pdo,$financialYear),'message'=>$verified?'TDS rule verified and enabled for its target tab.':'TDS rule unverified and disabled in its target tab.']);
        }
        if ($operation !== 'save') throw new InvalidArgumentException('TDS rule operation is invalid.');
        $section = strtoupper(trim((string)($input['section'] ?? '')));
        $description = trim((string)($input['description'] ?? $input['label'] ?? ''));
        $categories = $input['categories'] ?? (isset($input['category']) ? [$input['category']] : []);
        if (!is_array($categories)) $categories = [$categories];
        $categories = array_values(array_unique(array_filter($categories, static fn($c)=>is_string($c)&&in_array($c,['goods','asset','service','expense','salary'],true))));
        $rate = $input['rate'] ?? 0;
        $single = $input['single_payment_threshold'] ?? $input['singlePaymentThreshold'] ?? 0;
        $aggregate = $input['aggregate_threshold'] ?? $input['aggregateThreshold'] ?? $input['threshold'] ?? 0;
        $minimum = $input['minimum_payer_turnover'] ?? $input['minimumPayerTurnover'] ?? 0;
        $mode = (string)($input['threshold_mode'] ?? $input['thresholdMode'] ?? 'excess');
        $verified = false;
        foreach ([$rate,$single,$aggregate,$minimum] as $numeric) if (!is_numeric($numeric) || !is_finite((float)$numeric) || (float)$numeric < 0) throw new InvalidArgumentException('TDS rates and thresholds must be finite non-negative numbers.');
        if ($section === '' || strlen($section)>32 || $description === '' || strlen($description)>255 || !$categories || (float)$rate>100 || !in_array($mode,['full','excess'],true)) throw new InvalidArgumentException('Enter a section, description, valid target categories, rate, thresholds and threshold mode.');
        $baseId = trim((string)($input['id'] ?? ''));
        $isDefault = array_key_exists('is_default',$input) ? in_array($input['is_default'],[true,1,'1','true'],true) : false;
        $statutory = trim((string)($input['statutory_section'] ?? $input['statutorySection'] ?? ''));
        if (strlen($statutory)>100) throw new InvalidArgumentException('Statutory section is too long.');
        $upsert = $pdo->prepare('INSERT INTO billcraft_tds_rules (id,financial_year,category,section,description,rate,single_payment_threshold,aggregate_threshold,threshold_mode,minimum_payer_turnover,statutory_section,is_verified,is_default) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE category=VALUES(category),section=VALUES(section),description=VALUES(description),rate=VALUES(rate),single_payment_threshold=VALUES(single_payment_threshold),aggregate_threshold=VALUES(aggregate_threshold),threshold_mode=VALUES(threshold_mode),minimum_payer_turnover=VALUES(minimum_payer_turnover),statutory_section=VALUES(statutory_section),is_verified=VALUES(is_verified),is_default=VALUES(is_default)');
        foreach ($categories as $category) {
            $id = $baseId !== '' ? $baseId : $section . '-' . $category;
            if (count($categories)>1 && $baseId !== '') $id = $baseId . '-' . $category;
            if (strlen($id)>64) throw new InvalidArgumentException('TDS rule id must be at most 64 characters.');
            $same = $pdo->prepare('SELECT id,is_default FROM billcraft_tds_rules WHERE financial_year = ? AND category = ? AND UPPER(section) = UPPER(?) LIMIT 1');
            $same->execute([$financialYear,$category,$section]);
            $existingRuleRow = $same->fetch(PDO::FETCH_ASSOC);
            if (is_array($existingRuleRow) && $baseId === '') $id = (string)$existingRuleRow['id'];
            if (is_array($existingRuleRow) && !array_key_exists('is_default',$input)) $isDefault = (bool)$existingRuleRow['is_default'];
            $upsert->execute([$id,$financialYear,$category,$section,$description,(float)$rate,(float)$single,(float)$aggregate,$mode,(float)$minimum,$statutory,$verified?1:0,$isDefault?1:0]);
        }
        if (array_key_exists('turnover',$input) && $input['turnover'] !== '' && $input['turnover'] !== null && is_numeric($input['turnover']) && (float)$input['turnover']>=0) {
            $settings = loadRecordTable($pdo, BILLCRAFT_TABLES['settings'], $financialYear)[0] ?? ['fy'=>$financialYear];
            $settings['tdsPayerTurnover'] = (float)$input['turnover'];
            unset($settings['id']); ensureRecordColumns($pdo,BILLCRAFT_TABLES['settings'],$settings); upsertRecord($pdo,BILLCRAFT_TABLES['settings'],$financialYear,'state',$settings);
        }
        $rules = getTdsRules($pdo,$financialYear);
        respond(200, ['ok'=>true,'rules'=>$rules,'settings'=>tdsSettingsForYear($pdo,$financialYear),'message'=>'TDS rules saved in MySQL.']);
    }

    if ($action === 'save_msme_rule') {
        $financialYear = financialYearFrom($request);
        $database = (string)($_SESSION['billcraft_mysql_database'] ?? '');
        if ($database === '' || !accountAuthenticatedFor($database)) respond(401, ['ok' => false, 'error' => 'Sign in before managing MSME interest rules.']);
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $input = $request['rule'] ?? $request['msmeRule'] ?? $request;
        if (!is_array($input)) throw new InvalidArgumentException('MSME rule details are required.');
        $operation = trim((string)($input['operation'] ?? 'save'));
        $pdo = databaseConnection($database, $config);
        createSchema($pdo);
        $settings = loadRecordTable($pdo, BILLCRAFT_TABLES['settings'], $financialYear)[0] ?? ['fy' => $financialYear];
        $rules = BillCraftServerCalc::normalizedMsmeRules($settings);
        $ruleId = trim((string)($input['id'] ?? ''));
        $message = '';

        if ($operation === 'delete') {
            if ($ruleId === '') throw new InvalidArgumentException('MSME rule ID is required.');
            $before = count($rules);
            $rules = array_values(array_filter($rules, static fn(array $r): bool => $r['id'] !== $ruleId));
            if (count($rules) === $before) throw new InvalidArgumentException('MSME rule was not found.');
            $message = 'MSME interest rule deleted.';
        } elseif ($operation === 'verify') {
            if ($ruleId === '') throw new InvalidArgumentException('MSME rule ID is required.');
            $verified = !array_key_exists('verified', $input) || (bool)$input['verified'];
            $found = false;
            foreach ($rules as &$r) {
                if ($r['id'] === $ruleId) {
                    $r['verified'] = $verified;
                    $r['verifiedAt'] = $verified ? date('c') : null;
                    $r['updatedAt'] = date('c');
                    $found = true;
                    break;
                }
            }
            unset($r);
            if (!$found) throw new InvalidArgumentException('MSME rule was not found.');
            $message = $verified
                ? 'MSME interest rule verified and enabled (3× RBI monthly compound rate active after due date).'
                : 'MSME interest rule unverified and paused for invoices.';
        } elseif ($operation === 'save') {
            $targetType = strtolower(trim((string)($input['targetType'] ?? '')));
            if (!in_array($targetType, ['supplier', 'customer'], true)) {
                throw new InvalidArgumentException('Select whether this MSME rule is for Supplier or Customer.');
            }
            $title = trim((string)($input['title'] ?? 'MSMED Act Sec 15/16 RBI Rule'));
            if ($title === '') $title = 'MSMED Act Sec 15/16 RBI Rule';
            if (strlen($title) > 120) throw new InvalidArgumentException('MSME rule title must be at most 120 characters.');
            $rbiRate = round((float)($input['rbiRate'] ?? 0), 4);
            if (!is_finite($rbiRate) || $rbiRate <= 0 || $rbiRate > 50) {
                throw new InvalidArgumentException('Enter a valid RBI Bank Rate between 0.01% and 50%.');
            }
            $creditDays = (int)($input['creditDays'] ?? 15);
            if ($creditDays < 1 || $creditDays > 45) {
                throw new InvalidArgumentException('MSME credit period must be 1 to 45 days (MSMED Act Sec 15).');
            }
            $effectiveFrom = trim((string)($input['effectiveFrom'] ?? date('Y-m-d')));
            if (!preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $effectiveFrom, $em) || !checkdate((int)$em[2], (int)$em[3], (int)$em[1])) {
                throw new InvalidArgumentException('Enter a valid effective date (YYYY-MM-DD).');
            }
            $applyToInvoices = $targetType === 'customer';
            $now = date('c');
            $existingIdx = null;
            if ($ruleId !== '') {
                foreach ($rules as $idx => $existingRule) {
                    if ($existingRule['id'] === $ruleId) {
                        $existingIdx = $idx;
                        break;
                    }
                }
            }
            $newRule = [
                'id' => $ruleId !== '' ? $ruleId : 'msme-' . bin2hex(random_bytes(8)),
                'targetType' => $targetType,
                'title' => $title,
                'rbiRate' => $rbiRate,
                'multiplier' => 3,
                'effectiveRate' => round($rbiRate * 3, 2),
                'creditDays' => $creditDays,
                'effectiveFrom' => $effectiveFrom,
                'applyToInvoices' => $applyToInvoices,
                // Newly saved or edited rules must be explicitly verified before activation.
                'verified' => false,
                'verifiedAt' => null,
                'createdAt' => $existingIdx !== null ? ($rules[$existingIdx]['createdAt'] ?: $now) : $now,
                'updatedAt' => $now,
            ];
            if ($existingIdx !== null) {
                $rules[$existingIdx] = $newRule;
                $message = 'MSME rule updated. Click Verify Rule to activate 3× RBI interest.';
            } else {
                $rules[] = $newRule;
                $message = 'MSME rule saved. Click Verify Rule to activate 3× RBI interest.';
            }
        } else {
            throw new InvalidArgumentException('Unsupported MSME rule operation.');
        }

        $settings['fy'] = $financialYear;
        $settings['msmeRules'] = $rules;
        unset($settings['id']);
        ensureRecordColumns($pdo, BILLCRAFT_TABLES['settings'], $settings);
        upsertRecord($pdo, BILLCRAFT_TABLES['settings'], $financialYear, 'state', $settings);
        bcReportCacheEnsureSchema($pdo);
        $pdo->prepare("DELETE FROM billcraft_report_cache WHERE financial_year = ? AND report_key LIKE 'supplier_ledger_%'")->execute([$financialYear]);
        $normalizedRules = BillCraftServerCalc::normalizedMsmeRules($settings);
        $settings['msmeRules'] = $normalizedRules;
        respond(200, ['ok' => true, 'msmeRules' => $normalizedRules, 'settings' => $settings, 'message' => $message]);
    }

    if ($action === 'employee_other_deduction') {
        $financialYear=financialYearFrom($request);$database=(string)($_SESSION['billcraft_mysql_database']??'');if($database===''||!accountAuthenticatedFor($database))respond(401,['ok'=>false,'error'=>'Sign in before updating employee deductions.']);$input=$request['deduction']??[];if(!is_array($input))throw new InvalidArgumentException('Employee deduction data is required.');$operation=(string)($input['operation']??'');$pdo=databaseConnection($database,$config);createSchema($pdo);$employees=loadRecordTable($pdo,BILLCRAFT_TABLES['employees'],$financialYear);$historyRows=[];$bankEntry=null;$message='';
        if($operation==='summary'){$due=round(array_sum(array_map(static fn($employee)=>max(0.0,(float)($employee['otherDeductionBalance']??0)),$employees))*100)/100;respond(200,['ok'=>true,'due'=>$due,'message'=>'Employee deduction payable calculated by PHP backend.']);}
        if($operation==='add'||$operation==='remove'){$employeeId=(string)($input['employeeId']??'');$employee=null;$employeeIndex=null;foreach($employees as $i=>$row)if((string)($row['id']??'')===$employeeId){$employee=$row;$employeeIndex=$i;break;}if(!$employee)throw new InvalidArgumentException('Employee was not found.');if(strtolower(trim((string)($employee['status']??'')))!=='active'&&$operation==='add')throw new InvalidArgumentException('Select an active employee.');$history=is_array($employee['otherDeductionHistory']??null)?$employee['otherDeductionHistory']:[];$balance=max(0.0,(float)($employee['otherDeductionBalance']??0));
            if($operation==='add'){$amount=round((float)($input['amount']??0),2);$date=(string)($input['date']??'');$reason=trim((string)($input['reason']??''));if(!is_finite($amount)||$amount<=0||$reason===''||!preg_match('/\A\d{4}-\d{2}-\d{2}\z/',$date)||!checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4)))throw new InvalidArgumentException('Enter an active employee, valid amount, date and reason.');$entry=['id'=>bin2hex(random_bytes(12)),'type'=>'added','date'=>$date,'amount'=>$amount,'reason'=>$reason,'createdAt'=>date('c')];$history[]=$entry;$employee['otherDeductionBalance']=round($balance+$amount,2);$employee['otherDeductionHistory']=$history;$message='Employee deduction added by PHP backend.';}
            else{$deductionId=(string)($input['deductionId']??'');$index=null;foreach($history as $i=>$entry)if((string)($entry['id']??'')===$deductionId&&($entry['type']??'')==='added'){$index=$i;break;}if($index===null)throw new InvalidArgumentException('Manual employee deduction was not found.');foreach(array_slice($history,$index+1) as $entry)if(($entry['type']??'')==='government-remittance')throw new InvalidArgumentException('This deduction is linked to a later payment and must remain in the audit history.');$amount=round((float)($history[$index]['amount']??0),2);if($amount<=0||$amount>$balance+0.005)throw new InvalidArgumentException('This deduction balance has already been used or adjusted.');array_splice($history,$index,1);$employee['otherDeductionBalance']=round(max(0,$balance-$amount),2);$employee['otherDeductionHistory']=$history;$message='Employee deduction removed by PHP backend.';}
            $employee['updatedAt']=date('c');$employees[$employeeIndex]=$employee;$historyRows[]=$employee;
        }elseif($operation==='pay'){$date=(string)($input['date']??'');$amount=round((float)($input['amount']??0),2);$paidTo=trim((string)($input['paidTo']??''));$reference=trim((string)($input['reference']??''));if(!preg_match('/\A\d{4}-\d{2}-\d{2}\z/',$date)||!checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4))||!is_finite($amount)||$amount<=0||$paidTo==='')throw new InvalidArgumentException('Enter a valid payment date, amount and recipient.');$due=0.0;foreach($employees as $employee)$due+=max(0.0,(float)($employee['otherDeductionBalance']??0));if($amount>$due+0.005)throw new InvalidArgumentException('Payment exceeds backend-calculated deduction payable of '.number_format($due,2,'.','').'.');if($date<=date('Y-m-d')){$metrics=bcDeltaDashboard($pdo,$financialYear);if($amount>(float)($metrics['accounts']['bank']??0)+0.005)throw new InvalidArgumentException('Insufficient bank balance for this payment.');}$remaining=$amount;$paymentId=bin2hex(random_bytes(12));$allocations=[];foreach($employees as $i=>$employee){if($remaining<=0.005)break;$employeeDue=max(0.0,(float)($employee['otherDeductionBalance']??0));$applied=round(min($remaining,$employeeDue)*100)/100;if($applied<=0)continue;$employee['otherDeductionBalance']=round(max(0,$employeeDue-$applied),2);$history=is_array($employee['otherDeductionHistory']??null)?$employee['otherDeductionHistory']:[];$history[]=['id'=>bin2hex(random_bytes(12)),'type'=>'government-remittance','date'=>$date,'amount'=>$applied,'reason'=>'Other deduction payment to '.$paidTo,'paidTo'=>$paidTo,'paymentId'=>$paymentId,'createdAt'=>date('c')];$employee['otherDeductionHistory']=$history;$employee['updatedAt']=date('c');$employees[$i]=$employee;$historyRows[]=$employee;$allocations[]=trim((string)($employee['name']??'Employee')).': '.number_format($applied,2,'.','');$remaining=round($remaining-$applied,2);}if($remaining>0.005)throw new InvalidArgumentException('The full payment could not be allocated to employee balances.');$bankEntry=['id'=>$paymentId,'date'=>$date,'account'=>'Bank','type'=>'Withdrawal','amount'=>$amount,'method'=>'Bank Transfer','reference'=>$reference,'notes'=>'Employee other deduction payment to '.$paidTo.($allocations?' · '.implode(', ',$allocations):''),'category'=>'other-deduction-government-remittance','createdAt'=>date('c'),'updatedAt'=>date('c')];$message='Employee deduction payment allocated and saved by PHP backend.';
        }else throw new InvalidArgumentException('Employee deduction operation is invalid.');
        foreach($historyRows as $employee)ensureRecordColumns($pdo,BILLCRAFT_TABLES['employees'],$employee);if($bankEntry)ensureRecordColumns($pdo,BILLCRAFT_TABLES['bankEntries'],$bankEntry);$pdo->beginTransaction();try{foreach($historyRows as $employee)upsertRecord($pdo,BILLCRAFT_TABLES['employees'],$financialYear,(string)$employee['id'],$employee);if($bankEntry)upsertRecord($pdo,BILLCRAFT_TABLES['bankEntries'],$financialYear,$bankEntry['id'],$bankEntry);$pdo->commit();}catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();throw $error;}respond(200,['ok'=>true,'employees'=>$historyRows,'bankEntry'=>$bankEntry,'message'=>$message]);
    }

    if ($action === 'save_employee_pf_payment') {
        $financialYear=financialYearFrom($request);$database=(string)($_SESSION['billcraft_mysql_database']??'');if($database===''||!accountAuthenticatedFor($database))respond(401,['ok'=>false,'error'=>'Sign in before recording PF remittances.']);$input=$request['payment']??[];if(!is_array($input))throw new InvalidArgumentException('PF payment data is required.');$date=(string)($input['date']??'');$amount=round((float)($input['amount']??0),2);$paidTo=trim((string)($input['paidTo']??''));$method=(string)($input['method']??'Bank Transfer');$reference=trim((string)($input['reference']??''));if(!preg_match('/\A\d{4}-\d{2}-\d{2}\z/',$date)||!checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4))||!is_finite($amount)||$amount<=0||$paidTo==='')throw new InvalidArgumentException('Enter a valid payment date, PF bank/EPFO recipient and positive amount.');$pdo=databaseConnection($database,$config);createSchema($pdo);$payroll=loadRecordTable($pdo,BILLCRAFT_TABLES['payroll'],$financialYear);usort($payroll,static fn($a,$b)=>strcmp((string)($a['month']??''),(string)($b['month']??''))?:strcmp((string)($a['date']??''),(string)($b['date']??'')));
        // Reserve future remittances too, so backdating cannot spend the same deduction twice.
        $due = 0.0;
        foreach ($payroll as $entry) $due += bcAllocatablePf($entry, $date);
        $due = round($due, 2);
        if($amount>$due+0.005)throw new InvalidArgumentException('PF payment exceeds backend-calculated outstanding amount of '.number_format($due,2,'.','').'.');if($date<=date('Y-m-d')){$metrics=bcDeltaDashboard($pdo,$financialYear);$account=(str_contains(strtolower($method),'bank')||str_contains(strtolower($method),'upi')||str_contains(strtolower($method),'cheque'))?'bank':'cash';if($amount>(float)($metrics['accounts'][$account]??0)+0.005)throw new InvalidArgumentException('Insufficient '.$account.' balance for this PF remittance.');}$remaining=$amount;$paymentId=bin2hex(random_bytes(12));$allocationNotes=[];$changed=[];foreach($payroll as $entry){if($remaining<=0.005)break;$month=(string)($entry['month']??'');
            $balance = bcAllocatablePf($entry, $date);
            if ($balance <= 0) continue;
            $payments = is_array($entry['pfPayments'] ?? null) ? $entry['pfPayments'] : [];
            $applied=round(min($remaining,$balance)*100)/100;if($applied<=0)continue;$payments[]=['id'=>bin2hex(random_bytes(12)),'paymentId'=>$paymentId,'date'=>$date,'amount'=>$applied,'type'=>'epfo','paidTo'=>$paidTo,'reference'=>$reference,'createdAt'=>date('c')];$entry['pfPayments']=$payments;$entry['updatedAt']=date('c');$changed[]=$entry;$allocationNotes[]=trim((string)($entry['employee']??'Employee')).' '.$month.': '.number_format($applied,2,'.','');$remaining=round($remaining-$applied,2);}if($remaining>0.005)throw new InvalidArgumentException('The PF remittance could not be fully allocated.');$bank=['id'=>$paymentId,'date'=>$date,'account'=>str_contains(strtolower($method),'bank')||str_contains(strtolower($method),'upi')||str_contains(strtolower($method),'cheque')?'Bank':'Cash','type'=>'Withdrawal','amount'=>$amount,'method'=>$method,'reference'=>$reference,'notes'=>'PF bank / EPFO remittance to '.$paidTo.($allocationNotes?' · '.implode(', ',$allocationNotes):''),'category'=>'employee-pf-epfo-deposit','createdAt'=>date('c'),'updatedAt'=>date('c')];foreach($changed as $entry)ensureRecordColumns($pdo,BILLCRAFT_TABLES['payroll'],$entry);ensureRecordColumns($pdo,BILLCRAFT_TABLES['bankEntries'],$bank);$pdo->beginTransaction();try{foreach($changed as $entry)upsertRecord($pdo,BILLCRAFT_TABLES['payroll'],$financialYear,(string)$entry['id'],$entry);upsertRecord($pdo,BILLCRAFT_TABLES['bankEntries'],$financialYear,$paymentId,$bank);recordAuditTrail($pdo,$financialYear,'payroll',$paymentId,'INSERT',null,['bankEntry'=>$bank,'allocationNotes'=>$allocationNotes],'Employee PF remittance to '.$paidTo.' · ₹'.number_format($amount,2,'.',''));$pdo->commit();}catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();throw $error;}respond(200,['ok'=>true,'bankEntry'=>$bank,'message'=>'PF remittance allocated and saved by PHP backend.']);
    }


    if ($action === 'delete_company_module_record') {
        $financialYear=financialYearFrom($request);$database=(string)($_SESSION['billcraft_mysql_database']??'');if($database===''||!accountAuthenticatedFor($database))respond(401,['ok'=>false,'error'=>'Sign in before deleting company records.']);$collection=(string)($request['collection']??'');if(!in_array($collection,['suppliers','employees','purchases','bankEntries','fixedAssets'],true))throw new InvalidArgumentException('This company record type cannot be deleted here.');$ids=$request['ids']??[];if(!is_array($ids))$ids=[$request['id']??''];$ids=array_values(array_unique(array_filter(array_map(static fn($v)=>trim((string)$v),$ids))));if(!$ids)throw new InvalidArgumentException('Record ID is required.');$pdo=databaseConnection($database,$config);createSchema($pdo);bcDeltaInitialize($pdo,$financialYear);$pdo->beginTransaction();try{foreach($ids as $id){$before=loadRecordById($pdo,BILLCRAFT_TABLES[$collection],$financialYear,$id,true);bcAssertRecordSettledForDeletion($pdo,$financialYear,$collection,$id,$before);deleteRecord($pdo,BILLCRAFT_TABLES[$collection],$financialYear,$id);recordAuditTrail($pdo,$financialYear,$collection,$id,'DELETE',$before,null,'Deleted company record from '.$collection);}if($pdo->inTransaction())$pdo->commit();}catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();throw $error;}respond(200,['ok'=>true,'message'=>'Company record deleted by PHP backend.']);
    }

    if ($action === 'save_app_settings') {
        $financialYear = financialYearFrom($request);
        $database = (string)($_SESSION['billcraft_mysql_database'] ?? '');
        if ($database === '' || !accountAuthenticatedFor($database)) respond(401, ['ok'=>false, 'error'=>'Sign in before changing application settings.']);
        $incoming = $request['settings'] ?? null;
        if (!is_array($incoming)) throw new InvalidArgumentException('Application settings are required.');
        $pdo = databaseConnection($database, $config); createSchema($pdo);
        $settings = loadRecordTable($pdo, BILLCRAFT_TABLES['settings'], $financialYear)[0] ?? ['id'=>'settings'];
        $settings = array_merge($settings, $incoming);
        $settings['companyCategory'] = ($settings['companyCategory'] ?? 'corporate') === 'personal' ? 'personal' : (string)($settings['companyCategory'] ?? 'corporate');
        if (!in_array($settings['companyCategory'], ['personal','corporate'], true)) throw new InvalidArgumentException('Choose Personal / Proprietorship or Corporate / Private Limited.');
        foreach (['personalProfitBankAccount','corporateProfitBankAccount'] as $routeField) {
            $route = trim((string)($settings[$routeField] ?? ''));
            if (strlen($route) > 180 || strpos($route, "\0") !== false) throw new InvalidArgumentException('Profit routing account names must be at most 180 characters.');
            $settings[$routeField] = $route;
        }
        $parseStrictBool = static function (mixed $value, string $fieldName): bool {
            if (is_bool($value)) return $value;
            if (is_int($value) && ($value === 0 || $value === 1)) return $value === 1;
            if (is_string($value)) {
                $norm = strtolower(trim($value));
                if (in_array($norm, ['true', '1', 'yes', 'on'], true)) return true;
                if (in_array($norm, ['false', '0', 'no', 'off'], true)) return false;
            }
            throw new InvalidArgumentException("Invalid boolean value for {$fieldName}.");
        };
        if (isset($incoming['personalTaxSlabs'])) {
            if (!is_array($incoming['personalTaxSlabs'])) throw new InvalidArgumentException('Personal tax slabs must be an array.');
            $settings['personalTaxSlabs'] = bcValidateCustomTaxSlabs($incoming['personalTaxSlabs']);
        }
        if (isset($incoming['personalRebateLimit'])) {
            $settings['personalRebateLimit'] = max(0.0, (float)$incoming['personalRebateLimit']);
        }
        if (isset($incoming['incomeTaxRate']) && $incoming['incomeTaxRate'] !== '' && $incoming['incomeTaxRate'] !== null) {
            $settings['incomeTaxRate'] = bcValidateCorporateTaxRate($incoming['incomeTaxRate']);
        } elseif (array_key_exists('incomeTaxRate', $incoming) && ($incoming['incomeTaxRate'] === '' || $incoming['incomeTaxRate'] === null)) {
            unset($settings['incomeTaxRate']);
        }
        if (array_key_exists('corporateTaxRegime', $incoming)) {
            $regime = strtoupper(trim((string)$incoming['corporateTaxRegime']));
            if (!in_array($regime, ['REGULAR','115BAA','115BAB'], true)) throw new InvalidArgumentException('Invalid corporate tax regime.');
            $settings['corporateTaxRegime'] = $regime;
        }
        if (array_key_exists('corporateEntityType', $incoming)) {
            $cet = strtolower(trim((string)$incoming['corporateEntityType']));
            if ($cet === '') unset($settings['corporateEntityType']);
            elseif (!in_array($cet, ['domestic','foreign'], true)) throw new InvalidArgumentException('Corporate entity type must be domestic or foreign.');
            else $settings['corporateEntityType'] = $cet;
        }
        foreach (['corporateIsManufacturing','corporate115BABEligible','corporate115BAAEligible','corporateNotSplitUp','corporateNewMachineryEligible'] as $boolCorpField) {
            if (array_key_exists($boolCorpField, $incoming)) {
                if ($incoming[$boolCorpField] === null || $incoming[$boolCorpField] === '') {
                    unset($settings[$boolCorpField]);
                } else {
                    $settings[$boolCorpField] = $parseStrictBool($incoming[$boolCorpField], $boolCorpField);
                }
            }
        }
        foreach (['corporateIncorporationDate'=>'Incorporation date','corporateManufacturingCommencementDate'=>'Manufacturing commencement date'] as $dateField => $dateLabel) {
            if (array_key_exists($dateField, $incoming)) {
                $dVal = trim((string)$incoming[$dateField]);
                if ($dVal === '') { unset($settings[$dateField]); }
                else {
                    $dObj = DateTimeImmutable::createFromFormat('!Y-m-d', $dVal);
                    if (!$dObj || $dObj->format('Y-m-d') !== $dVal) throw new InvalidArgumentException($dateLabel . ' is invalid.');
                    $settings[$dateField] = $dVal;
                }
            }
        }
        foreach (['corporateOtherTaxableIncome'=>'Non-manufacturing corporate income','corporateExcessProfit115BAB'=>'Section 115BAB(6) excess profit','corporateOtherIncomeDeductions'=>'Deductions against non-manufacturing income'] as $corpNumField => $corpNumLabel) {
            if (array_key_exists($corpNumField, $incoming)) {
                $coi = $incoming[$corpNumField];
                if ($coi === null || $coi === '') unset($settings[$corpNumField]);
                elseif (is_numeric($coi) && is_finite((float)$coi) && (float)$coi >= 0) $settings[$corpNumField] = round((float)$coi, 2);
                else throw new InvalidArgumentException($corpNumLabel . ' must be a non-negative number.');
            }
        }
        if (array_key_exists('corporateOtherIncomeType', $incoming)) {
            $coiType = strtolower(trim((string)$incoming['corporateOtherIncomeType']));
            if ($coiType === '') unset($settings['corporateOtherIncomeType']);
            elseif (!in_array($coiType, ['non_manufacturing_22', 'stcg_non_depreciable_22'], true)) throw new InvalidArgumentException('Invalid non-manufacturing corporate income classification.');
            else $settings['corporateOtherIncomeType'] = $coiType;
        }
        if (array_key_exists('incomeTaxSurchargeRate', $incoming)) {
            $override = $incoming['incomeTaxSurchargeRate'];
            if ($override === null || $override === '') unset($settings['incomeTaxSurchargeRate']);
            elseif (is_numeric($override) && (float)$override >= 0 && (float)$override <= 100) $settings['incomeTaxSurchargeRate'] = (float)$override;
            else throw new InvalidArgumentException('Corporate surcharge override must be between 0 and 100 percent.');
        }
        if (array_key_exists('applyIncomeTaxCess', $incoming) && $incoming['applyIncomeTaxCess'] !== null && $incoming['applyIncomeTaxCess'] !== '') {
            $settings['applyIncomeTaxCess'] = $parseStrictBool($incoming['applyIncomeTaxCess'], 'applyIncomeTaxCess');
            if ($settings['companyCategory'] === 'corporate' && $settings['applyIncomeTaxCess'] === false) {
                throw new InvalidArgumentException('Health and Education Cess (4%) is mandatory for corporate taxpayers.');
            }
        }
        unset($settings['id']); $settings['updatedAt'] = date('c');
        $opening = $request['openingBalances'] ?? null;
        if ($opening !== null) {
            if (!is_array($opening)) throw new InvalidArgumentException('Opening balances must be an object.');
            unset($opening['id']);
        }
        bcDeltaInitialize($pdo, $financialYear);
        // Schema upgrades can run ALTER TABLE, which implicitly commits in MySQL.
        ensureRecordColumns($pdo, BILLCRAFT_TABLES['settings'], $settings);
        if ($opening !== null) ensureRecordColumns($pdo, BILLCRAFT_TABLES['openingBalances'], $opening);
        $pdo->beginTransaction();
        try {
            upsertRecord($pdo, BILLCRAFT_TABLES['settings'], $financialYear, 'state', $settings);
            if ($opening !== null) {
                upsertRecord($pdo, BILLCRAFT_TABLES['openingBalances'], $financialYear, 'state', $opening);
            }
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        respond(200, ['ok'=>true, 'settings'=>$settings, 'openingBalances'=>$opening, 'message'=>'Application settings saved.']);
    }

    if ($action === 'save_advanced_compliance') {
        $financialYear = financialYearFrom($request);
        $database = (string)($_SESSION['billcraft_mysql_database'] ?? '');
        if ($database === '' || !accountAuthenticatedFor($database)) {
            respond(401, ['ok' => false, 'error' => 'Sign in before changing compliance settings.']);
        }
        $input = $request['compliance'] ?? null;
        if (!is_array($input)) throw new InvalidArgumentException('Compliance data is required.');
        $pdo = databaseConnection($database, $config);
        createSchema($pdo);
        $settings = loadRecordTable($pdo, BILLCRAFT_TABLES['settings'], $financialYear)[0] ?? ['id' => 'settings'];
        $cfg = is_array($settings['advancedTaxCompliance'] ?? null) ? $settings['advancedTaxCompliance'] : [];
        $cfg['entries'] = is_array($cfg['entries'] ?? null) ? $cfg['entries'] : [];
        $operation = (string)($input['operation'] ?? '');
        if ($operation === 'rates') {
            $limits = ['gstInterestRate'=>[0,100], 'gstLateFeePerDay'=>[0,1000000], 'tdsInterestBeforeDeduction'=>[0,100], 'tdsInterestAfterDeduction'=>[0,100], 'tds234EPerDay'=>[0,1000000]];
            foreach ($limits as $key => [$minimum, $maximum]) {
                $value = $input[$key] ?? null;
                if (!is_numeric($value) || !is_finite((float)$value) || (float)$value < $minimum || (float)$value > $maximum) throw new InvalidArgumentException('Enter valid compliance rates.');
                $cfg[$key] = (float)$value;
            }
        } elseif ($operation === 'add') {
            $types = ['RCM payable','GST cess','Export under LUT','Export with IGST','SEZ supply','Composition scheme turnover','GSTR-2B mismatch / ITC hold','Rule 37 ITC reversal','Rule 42/43 ITC reversal','Section 16(4) ineligible ITC','GST late fee','GST Section 50 interest','TDS Section 201(1A) interest','TDS Section 234E late fee','Section 43B(h) MSME add-back','Block-wise depreciation adjustment','Loss carry-forward adjustment','Advance tax paid','Income tax 234B/234C interest'];
            $type = trim((string)($input['type'] ?? '')); $date = trim((string)($input['date'] ?? '')); $amount = $input['amount'] ?? null;
            $dateObject = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
            if (!in_array($type, $types, true) || !$dateObject || $dateObject->format('Y-m-d') !== $date || !is_numeric($amount) || !is_finite((float)$amount) || (float)$amount < 0) throw new InvalidArgumentException('Select a valid type/date and enter a non-negative amount.');
            $cfg['entries'][] = ['id'=>bin2hex(random_bytes(12)), 'type'=>$type, 'date'=>$date, 'amount'=>round((float)$amount,2), 'ref'=>substr(trim((string)($input['ref'] ?? '')),0,100), 'note'=>substr(trim((string)($input['note'] ?? '')),0,250), 'createdAt'=>date('c')];
        } elseif ($operation === 'remove') {
            $id = trim((string)($input['id'] ?? ''));
            if ($id === '') throw new InvalidArgumentException('Compliance entry ID is required.');
            $cfg['entries'] = array_values(array_filter($cfg['entries'], static fn($entry) => !is_array($entry) || (string)($entry['id'] ?? '') !== $id));
        } else {
            throw new InvalidArgumentException('Compliance operation is invalid.');
        }
        unset($settings['id']); $settings['advancedTaxCompliance'] = $cfg; $settings['updatedAt'] = date('c');
        ensureRecordColumns($pdo, BILLCRAFT_TABLES['settings'], $settings);
        upsertRecord($pdo, BILLCRAFT_TABLES['settings'], $financialYear, 'state', $settings);
        respond(200, ['ok'=>true, 'settings'=>$settings, 'message'=>'Compliance data validated and saved by PHP backend.']);
    }

    if ($action === 'save_company_module_record') {
        $financialYear=financialYearFrom($request);$database=(string)($_SESSION['billcraft_mysql_database']??'');if($database===''||!accountAuthenticatedFor($database))respond(401,['ok'=>false,'error'=>'Sign in before saving this record.']);if(session_status()===PHP_SESSION_ACTIVE)session_write_close();$collection=(string)($request['collection']??'');if(!in_array($collection,['suppliers','employees','purchases','bankEntries'],true))throw new InvalidArgumentException('This company record type is not supported.');$record=$request['record']??[];if(!is_array($record))throw new InvalidArgumentException('Record data is required.');$pdo=databaseConnection($database,$config);createSchema($pdo);$id=trim((string)($record['id']??''));$existing=$id!==''?loadRecordById($pdo,BILLCRAFT_TABLES[$collection],$financialYear,$id):null;if($id!==''&&!$existing)throw new InvalidArgumentException('The record to update was not found.');
        if ($isClientUser && ($id !== '' || $existing !== null)) {
            respond(403, ['ok' => false, 'error' => 'क्लाइंट केवल नई प्रविष्टि जोड़ सकते हैं। मौजूदा रिकॉर्ड में संपादन की अनुमति नहीं है। सुधार के लिए सपोर्ट डेस्क में ओनर से संपर्क करें।']);
        }
        $record=array_merge($existing??[],$record);$record['id']=$id!==''?$id:bin2hex(random_bytes(12));$record['updatedAt']=date('c');$record['createdAt']=$existing['createdAt']??date('c');
        if($collection==='employees'){$record['name']=trim((string)($record['name']??''));$record['pan']=strtoupper(preg_replace('/\s+/','',(string)($record['pan']??'')));$rate=(float)($record['salaryTdsRate']??0);$pfRate=(float)($record['pfRate']??0);if($record['name']===''||!is_finite($rate)||$rate<0||$rate>100||!is_finite($pfRate)||$pfRate<0||$pfRate>100)throw new InvalidArgumentException('Employee name and TDS/PF percentages from 0 to 100 are required.');if($record['pan']!==''&&!preg_match('/\A[A-Z]{5}[0-9]{4}[A-Z]\z/',$record['pan']))throw new InvalidArgumentException('Employee PAN format is invalid.');$record['salaryTdsRate']=$rate;$record['pfRate']=$pfRate;$record['tdsApplicable']=in_array(($record['tdsApplicable']??'No'),['Yes','No'],true)?$record['tdsApplicable']:'No';$record['tdsRegime']=in_array(($record['tdsRegime']??'new'),['new','old','custom'],true)?$record['tdsRegime']:'new';foreach(['section80C','hraExemption','taxOtherDeductions'] as $taxField){$taxValue=(float)($record[$taxField]??0);if(!is_finite($taxValue)||$taxValue<0)throw new InvalidArgumentException('Employee salary tax deductions must be non-negative.');$record[$taxField]=$taxValue;}if(isset($record['salaryTdsAmount'])&&$record['salaryTdsAmount']!==null&&(!is_numeric($record['salaryTdsAmount'])||!is_finite((float)$record['salaryTdsAmount'])||(float)$record['salaryTdsAmount']<0))throw new InvalidArgumentException('Custom salary TDS amount must be non-negative.');}
        elseif($collection==='suppliers'){$record['name']=trim((string)($record['name']??''));$record['pan']=strtoupper(preg_replace('/\s+/','',(string)($record['pan']??'')));$record['state']=trim((string)($record['state']??''));$validStateCodes=['01','02','03','04','05','06','07','08','09','10','11','12','13','14','15','16','17','18','19','20','21','22','23','24','26','27','29','30','31','32','33','34','35','36','37','38','97','99'];if($record['state']!==''&&!in_array($record['state'],$validStateCodes,true))throw new InvalidArgumentException('Select a valid Indian state or union territory.');$gstin=strtoupper(preg_replace('/\s+/','',(string)($record['gstin']??'')));$record['gstin']=$gstin;if($gstin!==''&&preg_match('/\A\d{2}[A-Z]{5}\d{4}[A-Z][A-Z0-9]Z[A-Z0-9]\z/',$gstin)&&$record['state']!==''&&substr($gstin,0,2)!==$record['state'])throw new InvalidArgumentException('Supplier state does not match the first two digits of the GSTIN.');if($record['state']===''&&$gstin!==''&&preg_match('/\A\d{2}[A-Z]{5}\d{4}[A-Z][A-Z0-9]Z[A-Z0-9]\z/',$gstin))$record['state']=substr($gstin,0,2);if($record['state']===''||!in_array($record['state'],$validStateCodes,true))throw new InvalidArgumentException('Supplier State / UT is required.');$record['msmeType']=in_array(($record['msmeType']??''),['Micro','Small','Medium'],true)?$record['msmeType']:'Not MSME / Not verified';$record['udyamNo']=strtoupper(trim((string)($record['udyamNo']??'')));$record['msmeWrittenAgreement']=($record['msmeWrittenAgreement']??'No')==='Yes'?'Yes':'No';$days=(int)($record['msmeAgreedDays']??15);if($record['msmeWrittenAgreement']==='Yes'&&($days<1||$days>45))throw new InvalidArgumentException('Written MSME payment term must be 1 to 45 days.');$record['msmeAgreedDays']=$record['msmeWrittenAgreement']==='Yes'?$days:15;$record['msmeVerificationPending']=in_array($record['msmeType'],['Micro','Small'],true)&&$record['udyamNo']==='';if($record['name']==='')throw new InvalidArgumentException('Supplier name is required.');if($record['pan']!==''&&!preg_match('/\A[A-Z]{5}[0-9]{4}[A-Z]\z/',$record['pan']))throw new InvalidArgumentException('Supplier PAN format is invalid.');if(($record['tdsSection']??'')!==''&&($record['tdsSection']??'')!=='NONE'&&!preg_match('/\A[A-Z]{5}[0-9]{4}[A-Z]\z/',$record['pan']))throw new InvalidArgumentException('Enter a valid supplier PAN before assigning a TDS section.');}
        elseif($collection==='bankEntries'){$record['amount']=(float)($record['amount']??0);if(!in_array(($record['account']??''),['Bank','Cash'],true)||!in_array(($record['type']??''),['Deposit','Withdrawal'],true)||!is_finite($record['amount'])||$record['amount']<=0)throw new InvalidArgumentException('Select a valid account and transaction type and enter a positive amount.');if(!preg_match('/\A\d{4}-\d{2}-\d{2}\z/',(string)($record['date']??'')))throw new InvalidArgumentException('Enter a valid transaction date.');if($record['type']==='Withdrawal'&&$record['date']<=date('Y-m-d')){$metrics=bcDeltaDashboard($pdo,$financialYear);$account=$record['account']==='Cash'?'cash':'bank';$available=(float)($metrics['accounts'][$account]??0);if($record['amount']>$available+0.005)throw new InvalidArgumentException('Insufficient '.$account.' balance for this withdrawal.');}}
        elseif($collection==='purchases'){foreach(['date','supplier','billNo','taxable','total'] as $field)if(!isset($record[$field])||trim((string)$record[$field])==='')throw new InvalidArgumentException('Purchase date, supplier, bill number, taxable value and total are required.');$record['taxable']=(float)$record['taxable'];$record['total']=(float)$record['total'];if($record['taxable']<=0||$record['total']<$record['taxable'])throw new InvalidArgumentException('Purchase totals are invalid.');}
        if($collection==='employees'){
            $rawEmpStatus = strtolower(trim((string)($record['status'] ?? 'active')));
            $nextStatus = match ($rawEmpStatus) {
                'inactive', 'no', '0', 'false' => 'Inactive',
                'on leave' => 'On Leave',
                'resigned' => 'Resigned',
                default => 'Active',
            };
            $curYm = date('Y-m');
            $prevActive = $existing && strtolower(trim((string)($existing['status'] ?? ''))) === 'active';
            if ($prevActive && $nextStatus !== 'Active') {
                $empPrs = loadRecordsByFieldValues($pdo, BILLCRAFT_TABLES['payroll'], $financialYear, ['employeeId' => [$record['id']]]);
                $prevEval = bcEvaluateEmployeeSalaryCycle($existing, $empPrs, $financialYear, date('Y-m-d'));
                $record['frozenSalaryDue'] = $prevEval['totalDueGross'];
                $record['lastAccruedMonth'] = $curYm;
                $record['activeCycleStartMonth'] = '';
            } elseif ((!$existing || !$prevActive) && $nextStatus === 'Active') {
                if (!$existing) {
                    $joinCand = '';
                    foreach ([(string)($record['joinDate'] ?? ''), substr((string)($record['createdAt'] ?? ''), 0, 10)] as $cand) {
                        if (preg_match('/\A(\d{4}-\d{2})/', trim($cand), $cm)) { $joinCand = $cm[1]; break; }
                    }
                    $bounds = bcYearMonthBounds($financialYear);
                    $sb = $bounds ? $bounds['startYm'] : $curYm;
                    $record['activeCycleStartMonth'] = ($joinCand !== '' && $joinCand >= $sb) ? $joinCand : ($joinCand !== '' ? $sb : $curYm);
                    $record['frozenSalaryDue'] = 0.0;
                } else {
                    $lastAcc = (string)($existing['lastAccruedMonth'] ?? '');
                    $hasHist = isset($existing['lastAccruedMonth']) || isset($existing['frozenSalaryDue']);
                    if ($hasHist) {
                        $record['frozenSalaryDue'] = round(max(0.0, (float)($existing['frozenSalaryDue'] ?? 0)), 2);
                        $record['activeCycleStartMonth'] = ($lastAcc === $curYm) ? bcNextYearMonth($curYm) : $curYm;
                    }
                }
            }
            $record['status'] = $nextStatus;
            $record['salaryTdsSection']=strtoupper(trim((string)($record['salaryTdsSection']??'192')));
            if(($record['tdsApplicable']??'No')==='Yes'){
                seedDefaultTdsRules($pdo,$financialYear);
                $salaryRule=$pdo->prepare('SELECT id FROM billcraft_tds_rules WHERE financial_year=? AND category=? AND UPPER(section)=UPPER(?) AND is_verified=1 LIMIT 1');
                $salaryRule->execute([$financialYear,'salary',$record['salaryTdsSection']]);
                if(!$salaryRule->fetchColumn())throw new InvalidArgumentException('Salary TDS cannot be enabled until a salary rule is verified for this financial year.');
            }
        }
        ensureRecordColumns($pdo,BILLCRAFT_TABLES[$collection],$record);upsertRecord($pdo,BILLCRAFT_TABLES[$collection],$financialYear,$record['id'],$record);respond(200,['ok'=>true,'record'=>$record,'message'=>'Company record validated and saved by PHP backend.']);
    }

    if ($action === 'save_fixed_asset') {
        $financialYear=financialYearFrom($request);$database=(string)($_SESSION['billcraft_mysql_database']??'');if($database===''||!accountAuthenticatedFor($database))respond(401,['ok'=>false,'error'=>'Sign in before saving fixed assets.']);$input=$request['asset']??[];if(!is_array($input))throw new InvalidArgumentException('Asset data is required.');$pdo=databaseConnection($database,$config);createSchema($pdo);$id=trim((string)($input['id']??''));$existing=$id!==''?loadRecordById($pdo,BILLCRAFT_TABLES['fixedAssets'],$financialYear,$id):null;
        if($id!==''){
            if ($isClientUser) {
                respond(403, ['ok' => false, 'error' => 'क्लाइंट केवल नई संपत्ति जोड़ सकते हैं। मौजूदा संपत्ति में संपादन की अनुमति नहीं है। सुधार के लिए सपोर्ट डेस्क में ओनर से संपर्क करें।']);
            }
            if(!$existing)throw new InvalidArgumentException('Fixed asset was not found.');foreach(['serial','location','notes'] as $field)$existing[$field]=trim((string)($input[$field]??$existing[$field]??''));if(is_array($existing['acquisitions']??null)&&$existing['acquisitions']){$last=count($existing['acquisitions'])-1;foreach(['serial','location','notes'] as $field)$existing['acquisitions'][$last][$field]=$existing[$field];}$existing['updatedAt']=date('c');ensureRecordColumns($pdo,BILLCRAFT_TABLES['fixedAssets'],$existing);upsertRecord($pdo,BILLCRAFT_TABLES['fixedAssets'],$financialYear,$id,$existing);respond(200,['ok'=>true,'asset'=>$existing,'message'=>'Fixed asset details saved by PHP backend.']);}
        $name=trim((string)($input['name']??''));$category=trim((string)($input['category']??''));$date=(string)($input['purchaseDate']??'');$quantity=(float)($input['quantity']??0);$unitRate=(float)($input['unitRate']??0);$gstRate=($input['gstEnabled']??'No')==='Yes'?(float)($input['gstRate']??0):0.0;$supplierName=trim((string)($input['supplierName']??''));$pan=strtoupper(trim((string)($input['supplierPan']??'')));$supplierState=str_pad(trim((string)($input['supplierState']??'')),2,'0',STR_PAD_LEFT);$section=strtoupper(trim((string)($input['tdsSection']??'NONE')));$paymentMode=(string)($input['paymentMode']??'Supplier Credit');$usefulLife=max(0.0,(float)($input['usefulLife']??0));$depreciationRate=max(0.0,(float)($input['depreciationRate']??0));$depMethodRaw=strtolower(trim((string)($input['depreciationMethod']??$input['method']??'')));if($depMethodRaw!==''&&!in_array($depMethodRaw,['wdv','slm','written_down_value','straight_line'],true))throw new InvalidArgumentException('Choose WDV or SLM depreciation method.');$depreciationMethod=$depMethodRaw===''?($usefulLife>0&&$depreciationRate<=0?'slm':'wdv'):(str_starts_with($depMethodRaw,'s')?'slm':'wdv');$salvageValue=round(max(0.0,(float)($input['salvageValue']??0)),2);if($depreciationRate>100)throw new InvalidArgumentException('Depreciation rate cannot exceed 100%.');if($name===''||$category===''||$supplierName===''||$quantity<1||floor($quantity)!==$quantity||$unitRate<=0||!is_finite($quantity)||!is_finite($unitRate)||$gstRate<0||$gstRate>100)throw new InvalidArgumentException('Asset name, category, supplier, whole units, and valid purchase rate are required.');if(!in_array($paymentMode,['Supplier Credit','Cash','Bank Transfer','UPI'],true))throw new InvalidArgumentException('Choose Supplier Credit, Cash, Bank Transfer, or UPI.');if(!preg_match('/\A\d{4}-\d{2}-\d{2}\z/',$date)||!checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4)))throw new InvalidArgumentException('Enter a valid asset purchase date.');if(!preg_match('/\AFY (\d{4})-(\d{2})\z/',$financialYear,$fy))throw new InvalidArgumentException('Financial year is invalid.');$fyStart=(int)$fy[1];if($date<sprintf('%04d-04-01',$fyStart)||$date>sprintf('%04d-03-31',$fyStart+1))throw new InvalidArgumentException('Asset purchase date must fall within the active financial year.');if($pan!==''&&!preg_match('/\A[A-Z]{5}[0-9]{4}[A-Z]\z/',$pan))throw new InvalidArgumentException('Supplier PAN format is invalid.');
        $totalConsiderationRaw=$input['totalConsideration']??($input['propertyValue']??0);if($totalConsiderationRaw===''||$totalConsiderationRaw===null)$totalConsiderationRaw=0;if(!is_numeric($totalConsiderationRaw)||!is_finite((float)$totalConsiderationRaw)||(float)$totalConsiderationRaw<0)throw new InvalidArgumentException('Total property consideration must be a valid non-negative amount.');$totalConsideration=round((float)$totalConsiderationRaw,2);
        $taxable=round($quantity*$unitRate,2);$gstAmount=round($taxable*$gstRate/100,2);$cost=round($taxable+$gstAmount,2);if($salvageValue>$cost+0.005)throw new InvalidArgumentException('Salvage value cannot exceed the asset purchase cost.');$settings=loadRecordTable($pdo,BILLCRAFT_TABLES['settings'],$financialYear)[0]??[];$withholding=calculateWithholdingServer($pdo,$financialYear,$settings,'asset',$section,$supplierName,$pan,$date,$taxable,$totalConsideration);if((float)$withholding['amount']>$cost+0.005)throw new InvalidArgumentException('TDS cannot exceed the asset purchase cost.');$paid=$paymentMode==='Supplier Credit'?0.0:max(0.0,round(($cost-(float)$withholding['amount'])*100)/100);if($paid>0&&$date<=date('Y-m-d')){$metrics=bcDeltaDashboard($pdo,$financialYear);$account=$paymentMode==='Cash'?'cash':'bank';if($paid>(float)($metrics['accounts'][$account]??0)+0.005)throw new InvalidArgumentException('Insufficient '.$account.' balance for this asset purchase.');}
        $supplier=null;foreach(loadRecordTable($pdo,BILLCRAFT_TABLES['suppliers'],$financialYear) as $row)if(strcasecmp(trim((string)($row['name']??'')),$supplierName)===0){$supplier=$row;break;}if(!$supplier)$supplier=['id'=>bin2hex(random_bytes(12)),'name'=>$supplierName,'createdAt'=>date('c')];if($pan!=='')$supplier['pan']=$pan;$supplier['tdsSection']=$section;$supplier['updatedAt']=date('c');$supplierMsme=(string)($supplier['msmeType']??'Not MSME / Not verified');$agreement=($supplier['msmeWrittenAgreement']??'No')==='Yes';$days=$agreement?max(1,min(45,(int)($supplier['msmeAgreedDays']??45))):15;$dueDate=in_array($supplierMsme,['Micro','Small'],true)?date('Y-m-d',strtotime($date.' +'.$days.' days')):'';$acqId=bin2hex(random_bytes(12));$itc=($input['itcPaid']??false)===true;        
        $company=is_array($settings['company']??null)?$settings['company']:[];$companyState=trim((string)($company['code']??substr((string)($company['gstin']??''),0,2)));$supplierState=trim((string)($supplier['state']??''));if($itc&&$companyState==='')throw new InvalidArgumentException('Set the company state in Settings before claiming ITC.');$assetStateKnown=$companyState!==''&&$supplierState!=='';$assetIgst=$assetStateKnown&&str_pad($companyState,2,'0',STR_PAD_LEFT)!==str_pad($supplierState,2,'0',STR_PAD_LEFT);if($itc&&$assetStateKnown){[$asCp,$asSp,$asIp]=InvoiceMath::splitTax((int)round($taxable*100),$gstRate,$assetIgst);$assetCgst=$asCp/100.0;$assetSgst=$asSp/100.0;$assetIgstAmount=$asIp/100.0;$assetInputGst=round($assetCgst+$assetSgst+$assetIgstAmount,2);}else{$assetCgst=0.0;$assetSgst=0.0;$assetIgstAmount=0.0;$assetInputGst=$itc?$gstAmount:0.0;}$acquisition=['id'=>$acqId,'purchaseDate'=>$date,'quantity'=>$quantity,'unitRate'=>$unitRate,'taxableAmount'=>$taxable,'gstEnabled'=>$gstRate>0,'gstRate'=>$gstRate,'gstAmount'=>$gstAmount,'cost'=>$cost,'paidAmount'=>$paid,'method'=>$paymentMode==='Supplier Credit'?'Credit':$paymentMode,'payments'=>$paid>0?[['date'=>$date,'amount'=>$paid,'method'=>$paymentMode,'createdAt'=>date('c')]]:[],'paymentMode'=>$paymentMode,'supplierName'=>$supplierName,'supplierPan'=>$pan,'tdsSection'=>$section,'tdsWithheld'=>(float)$withholding['amount'],...($totalConsideration>0?['totalConsideration'=>$totalConsideration]:[]),'msmeType'=>$supplierMsme,'msmeWrittenAgreement'=>$agreement?'Yes':'No','msmeAgreedDays'=>$days,'acceptanceDate'=>$date,'msmeDueDate'=>$dueDate,'usefulLife'=>$usefulLife,'depreciationRate'=>$depreciationRate,'depreciationMethod'=>$depreciationMethod,'salvageValue'=>$salvageValue,'itcPaid'=>$itc,'inputGst'=>$assetInputGst,'cgst'=>$assetCgst,'sgst'=>$assetSgst,'igst'=>$assetIgstAmount,'serial'=>trim((string)($input['serial']??'')),'location'=>trim((string)($input['location']??'')),'notes'=>trim((string)($input['notes']??'')),'createdAt'=>date('c'),'updatedAt'=>date('c')];$assets=loadRecordTable($pdo,BILLCRAFT_TABLES['fixedAssets'],$financialYear);$asset=null;foreach($assets as $row)if(strtolower(trim((string)($row['name']??'')))===strtolower($name)&&strtolower(trim((string)($row['category']??'')))===strtolower($category)){$asset=$row;break;}if($asset){$acqs=is_array($asset['acquisitions']??null)&&$asset['acquisitions']?$asset['acquisitions']:[$asset];$acqs[]=$acquisition;$asset['acquisitions']=$acqs;$asset['quantity']=array_sum(array_map(static fn($a)=>(float)($a['quantity']??1),$acqs));$asset['cost']=array_sum(array_map(static fn($a)=>(float)($a['cost']??0),$acqs));$asset['paidAmount']=array_sum(array_map(static fn($a)=>(float)($a['paidAmount']??0),$acqs));$asset['salvageValue']=round(array_sum(array_map(static fn($a)=>(float)($a['salvageValue']??0),$acqs)),2);$asset['depreciationMethod']=$depreciationMethod;$asset['purchaseDate']=$date;$asset['updatedAt']=date('c');}else{$asset=array_merge($input,$acquisition,['id'=>bin2hex(random_bytes(12)),'name'=>$name,'category'=>$category,'quantity'=>$quantity,'cost'=>$cost,'acquisitions'=>[$acquisition],'createdAt'=>date('c'),'updatedAt'=>date('c')]);}
        $tdsEntry=null;if($withholding['rule'])$tdsEntry=['id'=>bin2hex(random_bytes(12)),'date'=>$date,'kind'=>'payable','section'=>$section,'party'=>$supplierName,'pan'=>$pan,'baseAmount'=>(float)$withholding['transactionBaseAmount'],'taxableBaseAmount'=>(float)$withholding['baseAmount'],'amount'=>(float)$withholding['amount'],'status'=>(float)$withholding['amount']>0?'Withheld':(!empty($withholding['exempt'])?'Exempt - turnover criteria not met':'Below threshold'),'sourceType'=>'Fixed Asset Purchase','sourceId'=>$acqId,'sourceRef'=>$name,'ruleId'=>(string)($withholding['rule']['id']??''),'incomeTaxCreditEligible'=>false,'ref'=>'Auto TDS - Fixed Asset - '.$name.' - '.$financialYear];ensureRecordColumns($pdo,BILLCRAFT_TABLES['fixedAssets'],$asset);ensureRecordColumns($pdo,BILLCRAFT_TABLES['suppliers'],$supplier);if($tdsEntry)ensureRecordColumns($pdo,BILLCRAFT_TABLES['tdsEntries'],$tdsEntry);$pdo->beginTransaction();try{upsertRecord($pdo,BILLCRAFT_TABLES['fixedAssets'],$financialYear,$asset['id'],$asset);upsertRecord($pdo,BILLCRAFT_TABLES['suppliers'],$financialYear,$supplier['id'],$supplier);if($tdsEntry)upsertRecord($pdo,BILLCRAFT_TABLES['tdsEntries'],$financialYear,$tdsEntry['id'],$tdsEntry);$pdo->commit();}catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();throw $error;}respond(200,['ok'=>true,'asset'=>$asset,'supplier'=>$supplier,'tdsEntry'=>$tdsEntry,'message'=>'Fixed asset acquisition, TDS and supplier records saved by PHP backend.']);
    }

    if ($action === 'save_loan_entry') {
        $financialYear = financialYearFrom($request);
        $database = (string)($_SESSION['billcraft_mysql_database'] ?? '');
        if ($database === '' || !accountAuthenticatedFor($database)) respond(401, ['ok'=>false,'error'=>'Sign in before saving loan entries.']);
        $input = $request['loan'] ?? [];
        if (!is_array($input)) throw new InvalidArgumentException('Loan data is required.');
        $type = (string)($input['type'] ?? '');
        $amount = round((float)($input['amount'] ?? 0), 2);
        $interestPaid = round((float)($input['interestPaid'] ?? 0), 2);
        $annualRate = (float)($input['annualRate'] ?? 0);
        $freeDays = filter_var($input['interestFreeDays'] ?? 0, FILTER_VALIDATE_INT, ['options'=>['min_range'=>0,'max_range'=>36500]]);
        $lender = trim((string)($input['lender'] ?? ''));
        $loanId = trim((string)($input['loanId'] ?? ''));
        $editId = trim((string)($input['id'] ?? ''));
        if ($editId !== '' && $isClientUser) {
            respond(403, ['ok'=>false,'error'=>'केवल ओनर लोन संपादित कर सकता है।']);
        }
        $date = (string)($input['date'] ?? '');
        $method = (string)($input['method'] ?? 'Bank Transfer');
        $today = (new DateTimeImmutable('today', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
        $dateObject = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (!$dateObject || $dateObject->format('Y-m-d') !== $date || $date > $today) throw new InvalidArgumentException('Enter the date funds actually moved.');
        $fyStart = (int)substr($financialYear, 3, 4);
        if ($date < sprintf('%04d-04-01', $fyStart) || $date > sprintf('%04d-03-31', $fyStart + 1)) {
            throw new InvalidArgumentException('The transaction date must fall in the active financial year.');
        }
        if (!in_array($type, ['received','repayment'], true) || !in_array($method, ['Bank Transfer','Cash','UPI','Cheque'], true)
            || !is_finite($amount) || $amount < 0 || ($amount === 0.0 && ($type === 'received' || $interestPaid <= 0)) || !is_finite($interestPaid) || $interestPaid < 0
            || !is_finite($annualRate) || $annualRate < 0 || $freeDays === false || ($type === 'received' && ($lender === '' || $interestPaid > 0))) {
            throw new InvalidArgumentException('Check lender, amount, interest and payment method.');
        }
        $pdo = databaseConnection($database, $config);
        createSchema($pdo);
        $lockName = 'bc:loan:' . substr(hash('sha256', $database . '|' . $financialYear), 0, 40);
        $lock = $pdo->prepare('SELECT GET_LOCK(?, 10)');
        $lock->execute([$lockName]);
        if ((int)$lock->fetchColumn() !== 1) throw new RuntimeException('Loan entries are busy. Please retry.');
        try {
            $before = $editId === '' ? null : loadRecordById($pdo, BILLCRAFT_TABLES['loans'], $financialYear, $editId);
            $beforeType = strtolower((string)($before['type'] ?? ''));
            if ($editId !== '' && (!$before || !in_array($beforeType, $type === 'received' ? ['received','taken'] : ['repayment','repaid'], true))) {
                throw new InvalidArgumentException('The saved loan entry could not be edited.');
            }
            $lockedThrough = false;
            $lockTable = $pdo->query("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bc_accounting_period_locks'");
            if ($lockTable->fetchColumn()) {
                $periodLock = $pdo->prepare('SELECT locked_through FROM bc_accounting_period_locks WHERE financial_year = ?');
                $periodLock->execute([$financialYear]);
                $lockedThrough = $periodLock->fetchColumn();
            }
            if ($lockedThrough && ($date <= $lockedThrough || ($before && $before['date'] <= $lockedThrough))) {
                throw new InvalidArgumentException('This loan entry belongs to a locked accounting period.');
            }
            $oldExpense = $before && $type === 'repayment'
                ? loadRecordById($pdo, BILLCRAFT_TABLES['expenses'], $financialYear, $editId) : null;
            if ($oldExpense && ($oldExpense['category'] ?? '') !== 'Bank Loan Interest') {
                throw new InvalidArgumentException('The linked expense has a conflicting record type.');
            }
            if ($type === 'repayment') {
                $selected = null;
                if ($before && !empty($before['loanId'])) {
                    $loanId = (string)$before['loanId'];
                    $selected = loadRecordById($pdo, BILLCRAFT_TABLES['loans'], $financialYear, $loanId);
                } elseif (!$before) {
                    foreach (BillCraftServerCalc::activeBorrowings($pdo, $financialYear, $today) as $borrowing) {
                        if ($borrowing['id'] === $loanId) { $selected = $borrowing; break; }
                    }
                }
                if ((!$before && (!$selected || $amount > $selected['balance'])) || ($selected && $date < $selected['date'])
                    || (!$selected && $lender === '') || ($before && !empty($before['loanId']) && !$selected)) {
                    throw new InvalidArgumentException('Select an active loan and enter principal within its outstanding balance.');
                }
                if ($selected) $lender = (string)($selected['lender'] ?? $selected['party'] ?? '');
                else $loanId = '';
                $account = $method === 'Cash' ? 'cash' : 'bank';
                $balance = bcDeltaAccountBalances($pdo, $financialYear, $date);
                if ($before && $before['date'] <= $date && (strtolower((string)($before['method'] ?? 'Bank Transfer')) === 'cash' ? 'cash' : 'bank') === $account) {
                    $balance[$account] += (float)$before['amount'] + (float)($oldExpense['amount'] ?? 0);
                }
                if ($amount + $interestPaid > (float)($balance[$account] ?? 0) + 0.005) {
                    throw new InvalidArgumentException('Insufficient ' . $account . ' balance for principal and interest.');
                }
            }
            $loan = array_replace($before ?? [], ['id'=>$editId ?: bin2hex(random_bytes(12)),'type'=>$type,'date'=>$date,'createdAt'=>$before['createdAt'] ?? date('c'),
                'amount'=>$amount,'method'=>$method,'lender'=>$lender,'note'=>trim((string)($input['note'] ?? ''))]);
            if ($type === 'received') {
                $loan['annualRate'] = $annualRate;
                $loan['interestFreeDays'] = $freeDays;
            } else {
                $loan['loanId'] = $loanId;
                if ($interestPaid > 0) {
                    $expense = ['id'=>$loan['id'],'date'=>$date,'createdAt'=>$loan['createdAt'],'party'=>$lender,
                        'category'=>'Bank Loan Interest','financeCostType'=>'interest','amount'=>$interestPaid,'cashAmount'=>$interestPaid,
                        'paidAmount'=>$interestPaid,'paymentStatus'=>'Paid','method'=>$method,'loanId'=>$loanId,'note'=>'Loan interest · ' . $loanId];
                    ensureRecordColumns($pdo, BILLCRAFT_TABLES['expenses'], $expense);
                }
            }
            if ($before || $type === 'repayment') BillCraftServerCalc::activeBorrowings($pdo, $financialYear, $today, $loan);
            ensureRecordColumns($pdo, BILLCRAFT_TABLES['loans'], $loan);
            $pdo->beginTransaction();
            try {
                upsertRecord($pdo, BILLCRAFT_TABLES['loans'], $financialYear, $loan['id'], $loan);
                if (isset($expense)) upsertRecord($pdo, BILLCRAFT_TABLES['expenses'], $financialYear, $expense['id'], $expense);
                elseif ($oldExpense) deleteRecord($pdo, BILLCRAFT_TABLES['expenses'], $financialYear, $editId);
                recordAuditTrail($pdo, $financialYear, 'loans', $loan['id'], $before ? 'UPDATE' : 'INSERT',
                    $before ? ['loan'=>$before,'interest'=>$oldExpense] : null, ['loan'=>$loan,'interest'=>$expense ?? null], 'Loan entry');
                $pdo->commit();
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $error;
            }
        } finally {
            $pdo->prepare('DO RELEASE_LOCK(?)')->execute([$lockName]);
        }
        respond(200, ['ok'=>true,'loan'=>$loan,'message'=>'Loan entry saved.']);
    }

    if ($action === 'save_supplier_repayment') {
        $financialYear = financialYearFrom($request);
        $database = (string)($_SESSION['billcraft_mysql_database'] ?? '');
        if ($database === '' || !accountAuthenticatedFor($database)) respond(401, ['ok'=>false,'error'=>'Sign in before recording supplier repayments.']);
        $input = $request['repayment'] ?? [];
        if (!is_array($input)) throw new InvalidArgumentException('Supplier repayment data is required.');
        $supplier = trim((string)($input['supplier'] ?? ''));
        $purchaseId = trim((string)($input['purchaseId'] ?? ''));
        $billKey = trim((string)($input['creditBillKey'] ?? '')) ?: $purchaseId;
        $amount = round((float)($input['amount'] ?? 0), 2);
        $interestPaid = round((float)($input['interestPaid'] ?? 0), 2);
        $date = (string)($input['date'] ?? '');
        $method = (string)($input['method'] ?? 'Bank Transfer');
        if ($supplier === '' || !is_finite($amount) || $amount <= 0 || strlen($billKey) > 190) {
            throw new InvalidArgumentException('Select a supplier and enter a positive repayment amount.');
        }
        if (!is_finite($interestPaid) || $interestPaid < 0) {
            throw new InvalidArgumentException('MSME interest must be a non-negative amount.');
        }
        if (!in_array($method, ['Bank Transfer','Cash','UPI','Cheque'], true)) throw new InvalidArgumentException('Select a valid payment method.');
        $paymentDate = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (!$paymentDate || $paymentDate->format('Y-m-d') !== $date) throw new InvalidArgumentException('Enter a valid supplier repayment date.');

        $pdo = databaseConnection($database, $config);
        createSchema($pdo);
        $lockName = 'bc:supplier-repay:' . substr(hash('sha256', $database . '|' . $financialYear), 0, 40);
        $lock = $pdo->prepare('SELECT GET_LOCK(?, 10)');
        $lock->execute([$lockName]);
        if ((int)$lock->fetchColumn() !== 1) throw new RuntimeException('Supplier payments are busy. Please retry.');
        try {
            $metrics = bcDeltaDashboard($pdo, $financialYear);
            $credit = null;
            foreach ($metrics['supplierCredits'] ?? [] as $row) {
                if (strcasecmp(trim((string)($row['supplier'] ?? '')), $supplier) === 0) {
                    $credit = $row;
                    break;
                }
            }
            if (!$credit || (float)$credit['amount'] <= 0.005) throw new InvalidArgumentException('This supplier has no outstanding credit.');
            if ($amount > (float)$credit['amount'] + 0.005) {
                throw new InvalidArgumentException('Repayment exceeds outstanding supplier credit of ' . number_format((float)$credit['amount'], 2, '.', '') . '.');
            }
            $supplierLedger = ($billKey !== '' || $interestPaid > 0 || !empty($input['msmeTracker']))
                ? BillCraftServerCalc::calculateSupplierLedger($pdo, $financialYear)
                : null;
            if ($billKey !== '') {
                $purchase = $supplierLedger['purchaseSettlements'][$billKey] ?? null;
                if (!$purchase || strcasecmp($purchase['paymentSupplier'], $supplier) !== 0) {
                    throw new InvalidArgumentException('This purchase bill does not belong to the selected supplier.');
                }
                if ($purchase['olderUnpaidBill'] !== null) {
                    $older = $purchase['olderUnpaidBill'];
                    $billLabel = trim($older['billNo'] . ' ' . $older['date']);
                    throw new InvalidArgumentException('पहले इसी सप्लायर का पुराना बकाया चुकाएँ। ' . $billLabel
                        . ' · ₹' . number_format($older['balance'], 2) . '। Supplier tab में Repay से पुराना बकाया भर सकते हैं।');
                }
                if ($amount > $purchase['balanceDue'] + 0.005) {
                    throw new InvalidArgumentException('Repayment exceeds the remaining amount on this bill. Refresh and check the balance.');
                }
                $purchaseId = (string)$purchase['purchaseId'];
                if ($date < (string)$purchase['billDate']) throw new InvalidArgumentException('Payment date must be on or after the bill date.');
            }
            $account = $method === 'Cash' ? 'cash' : 'bank';
            if ($interestPaid > 0 && $date > date('Y-m-d')) throw new InvalidArgumentException('Enter the actual interest payment date.');
            if ($date <= date('Y-m-d') && $amount + $interestPaid > (float)($metrics['accounts'][$account] ?? 0) + 0.005) {
                throw new InvalidArgumentException('Insufficient ' . $account . ' balance for the supplier repayment.');
            }
            $reference = trim((string)($input['note'] ?? ''));
            $note = 'Supplier balance settlement · Oldest dues first';
            $msmeBill = null;
            if ($billKey !== '') {
                $note = 'Supplier bill ' . ($purchase['billNo'] ?: $purchase['billDate'])
                    . ' · Principal paid ₹' . number_format($amount, 2);
                foreach ($supplierLedger['msmeAlertEntries'] as $entry) {
                    if ($entry['paymentKey'] !== $billKey || empty($entry['ruleVerified'])) continue;
                    $note = 'MSME · ' . $note . ' · Due ' . $entry['dueDate'];
                    $msmeBill = $entry;
                    break;
                }
            } elseif ($supplierLedger !== null) {
                $eligible = [];
                foreach ($supplierLedger['msmeAlertEntries'] as $entry) {
                    if (strcasecmp((string)($entry['supplier'] ?? ''), $supplier) !== 0) continue;
                    if (empty($entry['ruleVerified']) || !empty($entry['verificationPending'])) continue;
                    if ($date > (string)($entry['dueDate'] ?? '')) $eligible[] = $entry;
                }
                if ($eligible) {
                    usort($eligible, static fn(array $a, array $b): int => strcmp((string)$a['date'], (string)$b['date']));
                    $msmeBill = $eligible[0];
                    $note = 'MSME · ' . $note . ' · Principal paid ₹' . number_format($amount, 2);
                } elseif (!empty($input['msmeTracker'])) {
                    $note = 'MSME tracker · ' . $note . ' · Principal paid ₹' . number_format($amount, 2);
                }
            }
            $loan = ['id'=>bin2hex(random_bytes(12)),'type'=>'supplier-repayment','date'=>$date,'createdAt'=>date('c'),
                'amount'=>$amount,'method'=>$method,'lender'=>$supplier,'supplier'=>$supplier,
                'note'=>$note . ($reference !== '' ? ' · Reference: ' . $reference : '')];
            if ($purchaseId !== '') $loan['purchaseId'] = $purchaseId;
            if ($billKey !== '' && $purchaseId === '') $loan['creditBillKey'] = $billKey;
            $expense = null;
            if ($interestPaid > 0) {
                if (!$msmeBill || empty($msmeBill['ruleVerified']) || !empty($msmeBill['verificationPending']) || $date <= (string)$msmeBill['dueDate']) {
                    throw new InvalidArgumentException('Interest requires an active verified supplier MSME rule, a verified MSME bill, and a payment after its due date.');
                }
                $billRefLabel = $billKey !== ''
                    ? ($msmeBill['billNo'] ?: $purchase['billDate'])
                    : (($msmeBill['billNo'] ?: $msmeBill['date']) . ' (Supplier Repay)');
                $expense = ['id'=>$loan['id'],'date'=>$date,'createdAt'=>$loan['createdAt'],'party'=>$supplier,
                    'category'=>'MSME Late Payment Interest','financeCostType'=>'msme_interest','amount'=>$interestPaid,'cashAmount'=>$interestPaid,
                    'paidAmount'=>$interestPaid,'paymentStatus'=>'Paid','method'=>$method,'note'=>'MSME Act Section 16 · Bill ' . $billRefLabel];
                ensureRecordColumns($pdo, BILLCRAFT_TABLES['expenses'], $expense);
            }
            ensureRecordColumns($pdo, BILLCRAFT_TABLES['loans'], $loan);
            $pdo->beginTransaction();
            try {
                upsertRecord($pdo, BILLCRAFT_TABLES['loans'], $financialYear, $loan['id'], $loan);
                if ($expense !== null) upsertRecord($pdo, BILLCRAFT_TABLES['expenses'], $financialYear, $expense['id'], $expense);
                $pdo->commit();
            } catch (Throwable $error) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $error;
            }
        } finally {
            $pdo->prepare('DO RELEASE_LOCK(?)')->execute([$lockName]);
        }
        respond(200, ['ok'=>true,'loan'=>$loan,'expense'=>$expense,'message'=>$interestPaid > 0 ? 'Principal repayment & MSME interest expense saved by PHP backend.' : ($billKey !== '' ? 'Payment saved against this supplier bill.' : 'Supplier repayment saved.')]);
    }

    if ($action === 'save_tax_payment') {
        $financialYear=financialYearFrom($request);$database=(string)($_SESSION['billcraft_mysql_database']??'');if($database===''||!accountAuthenticatedFor($database))respond(401,['ok'=>false,'error'=>'Sign in before recording tax payments.']);$input=$request['payment']??[];if(!is_array($input))throw new InvalidArgumentException('Tax payment data is required.');$kind=(string)($input['kind']??'gst');$amount=round((float)($input['amount']??0),2);$date=(string)($input['date']??'');$method=(string)($input['method']??'Bank Transfer');if(!in_array($kind,['gst','incomeTax'],true)||!is_finite($amount)||$amount<=0)throw new InvalidArgumentException('Choose a tax type and enter a positive payment amount.');if(!preg_match('/\A\d{4}-\d{2}-\d{2}\z/',$date)||!checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4)))throw new InvalidArgumentException('Select a valid tax payment date.');$collection=$kind==='gst'?'gstPayments':'incomeTaxPayments';$payment=['id'=>bin2hex(random_bytes(12)),'date'=>$date,'createdAt'=>date('c'),'amount'=>$amount,'method'=>$method];if($kind==='gst')$payment['note']=trim((string)($input['reference']??''))?:'GST Challan PMT-06';else{$type=(string)($input['taxType']??'Self Assessment Tax (300)');if(!in_array($type,['Self Assessment Tax (300)','Advance Tax (100)','Tax on Regular Assessment (400)'],true))throw new InvalidArgumentException('Income tax payment type is invalid.');$bsr=trim((string)($input['bsr']??''));if($bsr!==''&&!preg_match('/\A\d{7}\z/',$bsr))throw new InvalidArgumentException('BSR code must contain seven digits.');$reference=trim((string)($input['reference']??''))?:'ITNS-280';$payment['type']=$type;$payment['note']=$bsr!==''?'BSR: '.$bsr.' · '.$reference:$reference;}if($date<=date('Y-m-d')){$pdo=databaseConnection($database,$config);createSchema($pdo);$metrics=bcDeltaDashboard($pdo,$financialYear);$account=(str_contains(strtolower($method),'bank')||str_contains(strtolower($method),'upi')||str_contains(strtolower($method),'cheque'))?'bank':'cash';$available=(float)($metrics['accounts'][$account]??0);if($amount>$available+0.005)throw new InvalidArgumentException('Insufficient '.$account.' balance for this tax payment.');}else{$pdo=databaseConnection($database,$config);createSchema($pdo);}$taxHead=strtoupper(trim((string)($input['taxHead']??'ALL')));if($kind==='gst'){if(!in_array($taxHead,['CGST','SGST','IGST','ALL'],true))throw new InvalidArgumentException('Choose CGST, SGST, IGST or aggregate GST payment.');$payment['taxHead']=$taxHead;$reference=trim((string)($input['reference']??''))?:'GST Challan PMT-06';$payment['note']=($taxHead==='ALL'?'GST aggregate':$taxHead.' payment').' · '.$reference;$gstSummary=BillCraftServerCalc::calculateGstSummary($pdo,$financialYear);$aggregateDue=(float)($gstSummary['netPayable']??0);if($amount>$aggregateDue+0.005)throw new InvalidArgumentException('Payment exceeds the remaining total GST liability of '.number_format($aggregateDue,2,'.','').'.');if($taxHead!=='ALL'){$head=strtolower($taxHead);$headDue=(float)($gstSummary['headWisePayable']['remainingByHead'][$head]??0);if($amount>$headDue+0.005)throw new InvalidArgumentException($taxHead.' payment exceeds the backend-calculated head-wise due of '.number_format($headDue,2,'.','').'.');}}
        ensureRecordColumns($pdo,BILLCRAFT_TABLES[$collection],$payment);upsertRecord($pdo,BILLCRAFT_TABLES[$collection],$financialYear,$payment['id'],$payment);respond(200,['ok'=>true,'payment'=>$payment,'message'=>$kind==='gst'?($taxHead==='ALL'?'GST challan payment saved by PHP backend.':$taxHead.' payment saved by PHP backend and added to passbook.'):'Income tax challan payment saved by PHP backend.']);
    }

    if ($action === 'save_tds_payment') {
        $financialYear=financialYearFrom($request);$database=(string)($_SESSION['billcraft_mysql_database']??'');if($database===''||!accountAuthenticatedFor($database))respond(401,['ok'=>false,'error'=>'Sign in before recording TDS payments.']);$input=$request['payment']??[];if(!is_array($input))throw new InvalidArgumentException('TDS payment data is required.');$amount=round((float)($input['amount']??0),2);$date=(string)($input['date']??'');$method=(string)($input['method']??'Bank Transfer');$ref=trim((string)($input['reference']??''))?:'ITNS-281';if(!is_finite($amount)||$amount<=0)throw new InvalidArgumentException('Enter a valid TDS payment amount.');if(!preg_match('/\A\d{4}-\d{2}-\d{2}\z/',$date)||!checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4)))throw new InvalidArgumentException('Select a valid TDS payment date.');$pdo=databaseConnection($database,$config);createSchema($pdo);$entries=loadRecordTable($pdo,BILLCRAFT_TABLES['tdsEntries'],$financialYear);$paidByEntry=[];foreach($entries as $entry)if(($entry['kind']??'')==='payment')foreach(($entry['allocations']??[]) as $allocation)$paidByEntry[(string)($allocation['entryId']??'')]=($paidByEntry[(string)($allocation['entryId']??'')]??0.0)+(float)($allocation['amount']??0);$outstanding=0.0;foreach($entries as $entry)if(($entry['kind']??'')==='payable')$outstanding+=max(0.0,round(((float)($entry['amount']??0)-($paidByEntry[(string)($entry['id']??'')]??0))*100)/100);if($amount>$outstanding+0.005)throw new InvalidArgumentException('Payment exceeds backend-calculated outstanding TDS of '.number_format($outstanding,2,'.','').'.');if($date<=date('Y-m-d')){$metrics=bcDeltaDashboard($pdo,$financialYear);$account=(str_contains(strtolower($method),'bank')||str_contains(strtolower($method),'upi')||str_contains(strtolower($method),'cheque'))?'bank':'cash';$available=(float)($metrics['accounts'][$account]??0);if($amount>$available+0.005)throw new InvalidArgumentException('Insufficient '.$account.' balance for this TDS payment.');}$remaining=$amount;$allocations=[];usort($entries,static fn($a,$b)=>strcmp((string)($a['date']??''),(string)($b['date']??'')));foreach($entries as $entry){if(($entry['kind']??'')!=='payable')continue;$entryId=(string)($entry['id']??'');$available=max(0.0,round(((float)($entry['amount']??0)-($paidByEntry[$entryId]??0))*100)/100);$applied=min($remaining,$available);if($applied>0){$allocations[]=['entryId'=>$entryId,'amount'=>round($applied,2)];$remaining=round($remaining-$applied,2);}if($remaining<=0.005)break;}if($remaining>0.005)throw new InvalidArgumentException('The full TDS payment could not be allocated to outstanding entries.');$payment=['id'=>bin2hex(random_bytes(12)),'date'=>$date,'createdAt'=>date('c'),'kind'=>'payment','section'=>'ITNS-281','party'=>'Income Tax Department','amount'=>$amount,'method'=>$method,'ref'=>$ref,'allocations'=>$allocations,'status'=>'Paid','incomeTaxCreditEligible'=>false];ensureRecordColumns($pdo,BILLCRAFT_TABLES['tdsEntries'],$payment);upsertRecord($pdo,BILLCRAFT_TABLES['tdsEntries'],$financialYear,$payment['id'],$payment);respond(200,['ok'=>true,'payment'=>$payment,'message'=>'TDS payment allocated and saved by PHP backend.']);
    }

    if ($action === 'save_payment') {
        $financialYear = financialYearFrom($request);
        $database = (string)($_SESSION['billcraft_mysql_database'] ?? '');
        if ($database === '' || !accountAuthenticatedFor($database)) respond(401, ['ok'=>false, 'error'=>'Sign in to this database before recording payments.']);
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $input = $request['payment'] ?? null;
        if (!is_array($input)) throw new InvalidArgumentException('Payment data is required.');
        $invoiceId = trim((string)($input['inv'] ?? ''));
        $fullPayment = ($input['fullPayment'] ?? false) === true;
        $amountValue = $input['amount'] ?? null;
        if ($invoiceId === '') throw new InvalidArgumentException('Choose an invoice.');
        if (!$fullPayment && (!is_numeric($amountValue) || !is_finite((float)$amountValue))) {
            throw new InvalidArgumentException('Enter a valid payment amount.');
        }
        $amount = $fullPayment ? 0.0 : round((float)$amountValue, 2);
        if (!$fullPayment && $amount <= 0) throw new InvalidArgumentException('Payment amount must be greater than zero.');
        $msmeInterest = round((float)($input['msmeInterest'] ?? 0), 2);
        if (!is_finite($msmeInterest) || $msmeInterest < 0) {
            throw new InvalidArgumentException('MSME interest amount must be non-negative.');
        }
        $date = (string)($input['date'] ?? date('Y-m-d'));
        if (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $date) || !checkdate((int)substr($date, 5, 2), (int)substr($date, 8, 2), (int)substr($date, 0, 4))) {
            throw new InvalidArgumentException('Enter a valid payment date.');
        }
        if (!preg_match('/\AFY (\d{4})-(\d{2})\z/', $financialYear, $fyMatch)) throw new InvalidArgumentException('Financial year is invalid.');
        $fyStart = (int)$fyMatch[1];
        if ($date < sprintf('%04d-04-01', $fyStart) || $date > sprintf('%04d-03-31', $fyStart + 1)) {
            throw new InvalidArgumentException('Payment date must fall within the active financial year.');
        }
        $pdo = databaseConnection($database, $config);
        createSchema($pdo);
        bcAssertAccountingPeriodOpen($pdo, $financialYear, $date, 'payment receipt');
        $settings = $msmeInterest > 0 ? (loadRecordTable($pdo, BILLCRAFT_TABLES['settings'], $financialYear)[0] ?? []) : [];
        $payment = [
            'id'=>bin2hex(random_bytes(12)), 'inv'=>$invoiceId, 'invoiceNo'=>'',
            'customerName'=>'', 'amount'=>$amount, 'date'=>$date,
            'createdAt'=>date('c'), 'method'=>(string)($input['method'] ?? 'UPI'), 'ref'=>trim((string)($input['ref'] ?? '')) ?: 'VNGP' . strtoupper(bin2hex(random_bytes(10))),
        ];
        if ($msmeInterest > 0) $payment['msmeInterestReceived'] = $msmeInterest;
        ensureRecordColumns($pdo, BILLCRAFT_TABLES['payments'], $payment);
        $msmeEarning = null;
        if ($msmeInterest > 0) {
            $msmeEarning = [
                'id'=>$payment['id'], 'date'=>$date, 'createdAt'=>$payment['createdAt'],
                'amount'=>$msmeInterest, 'method'=>$payment['method'],
                'category'=>'MSME Late Payment Interest Income',
                'invoiceId'=>$invoiceId, 'invoiceNo'=>'', 'party'=>'',
                'note'=>'MSME Late Payment Interest Received'
            ];
            ensureRecordColumns($pdo, BILLCRAFT_TABLES['otherEarnings'], $msmeEarning);
        }
        bcDeltaInitialize($pdo, $financialYear);
        $pdo->beginTransaction();
        try {
            // Lock in the same order as the delta writer before reading the balance.
            bcLockFinancialYearWrites($pdo,$financialYear);
            $invoice = bcPaymentHeader($pdo,$financialYear,$invoiceId,true);
            if (!$invoice) throw new InvalidArgumentException('The selected invoice was not found.');
            $invoiceId = $payment['inv'] = $invoice['id'];
            $isCash = str_contains(strtolower((string)$payment['method']), 'cash');
            $totals = bcReceiptTotals($pdo,$financialYear,[$invoiceId],$isCash)[$invoiceId] ?? ['paid'=>0.0,'cash'=>0.0];
            $alreadyPaid = $totals['paid'];
            $creditImpact = bcDeltaInvoiceCredit($pdo, $financialYear, ['id'=>$invoiceId, 'no'=>(string)($invoice['no'] ?? '')]);
            $outstanding = max(0.0, (float)($invoice['total'] ?? $invoice['grandTotal'] ?? 0) - (float)($invoice['tds194qAmount'] ?? 0) - $alreadyPaid - $creditImpact);
            if (round($outstanding, 2) <= 0) throw new InvalidArgumentException('This invoice has no outstanding balance.');
            if ($fullPayment) $amount = round($outstanding, 2);
            if ($amount > $outstanding + 0.005) {
                throw new InvalidArgumentException('Payment cannot exceed the backend-calculated outstanding amount of '.number_format($outstanding, 2, '.', '').'.');
            }
            if ($msmeInterest > 0) {
                $asOfPayDate = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone('Asia/Kolkata')) ?: null;
                $msmeCheck = BillCraftServerCalc::calculateInvoiceMsmeInterest(
                    $settings,
                    $invoice,
                    $outstanding,
                    (string)($invoice['due'] ?? ''),
                    $asOfPayDate
                );
                if (empty($msmeCheck['verified']) || empty($msmeCheck['agreementTicked']) || (int)($msmeCheck['overdueDays'] ?? 0) <= 0) {
                    throw new InvalidArgumentException('MSME interest receipt requires a verified Customer MSME rule, ticked invoice agreement, and a payment date after the due date.');
                }
                $msmeEarning['invoiceNo'] = (string)($invoice['no'] ?? '');
                $msmeEarning['party'] = (string)($invoice['customer'] ?? '');
                $msmeEarning['note'] = 'MSME Late Payment Interest Income · Invoice ' . ($msmeEarning['invoiceNo'] ?: $invoiceId)
                    . ($msmeEarning['party'] !== '' ? ' · ' . $msmeEarning['party'] : '');
                upsertRecord($pdo, BILLCRAFT_TABLES['otherEarnings'], $financialYear, $msmeEarning['id'], $msmeEarning);
            }
            $payment['amount'] = $amount;
            $payment['invoiceNo'] = (string)($invoice['no'] ?? '');
            $payment['customerName'] = (string)($invoice['customer'] ?? '');
            upsertRecord($pdo, BILLCRAFT_TABLES['payments'], $financialYear, $payment['id'], $payment, true, sourceInvoice: $invoice);
            recordAuditTrail($pdo,$financialYear,'INSERT','payments',$payment['id'],$payment['invoiceNo'],'Payment received for invoice '.$invoiceId);
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        $paymentWarnings = [];
        if ($isCash) {
            $cashSum = round($totals['cash'] + $amount,2);
            if ($cashSum >= 200000.0 || ((float)$payment['amount'] + $msmeInterest) >= 200000.0) {
                $paymentWarnings[] = 'Section 269ST Income Tax Act: Cash receipt of ₹2,00,000 or more for an invoice/transaction attracts 100% penalty u/s 271DA.';
            }
        }
        respond(200, ['ok'=>true, 'payment'=>$payment, 'invoiceBalance'=>[
            'id'=>$invoiceId, 'paid'=>round($alreadyPaid+$amount+(float)($invoice['tds194qAmount']??0),2),
            'amountDue'=>round(max(0.0,$outstanding-$amount),2), 'creditImpact'=>round($creditImpact,2)
        ], 'otherEarning'=>$msmeEarning, 'complianceWarnings'=>$paymentWarnings, 'message'=>$msmeInterest > 0 ? 'Principal payment & MSME interest income (added to Profit) saved by PHP backend.' : 'Payment validated and saved by the PHP backend.']);
    }


if ($action === 'save_invoice') {
        $financialYear = financialYearFrom($request);
        $database = (string)($_SESSION['billcraft_mysql_database'] ?? '');
        if ($database === '' || !accountAuthenticatedFor($database)) {
            respond(401, ['ok' => false, 'error' => 'Sign in to this database before saving invoices.']);
        }
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $invoice = $request['invoice'] ?? null;
        if (!is_array($invoice) || !is_array($invoice['items'] ?? null)) {
            throw new InvalidArgumentException('Invoice data and item rows are required.');
        }
        $sourceItems = is_array($invoice['draftItems'] ?? null)
            ? $invoice['draftItems']
            : (is_array($invoice['sourceItems'] ?? null) ? $invoice['sourceItems'] : $invoice['items']);
        if (!$sourceItems) throw new InvalidArgumentException('At least one invoice item is required.');
        $pdo = databaseConnection($database, $config);
        createSchema($pdo);
        bcEnsureInvoiceDraftsTable($pdo);
        $draftId = trim((string)($request['draftId'] ?? $invoice['draftId'] ?? ''));
        $recovery=$request['recovery']??null;
        if($recovery!==null){
            require_once dirname(__DIR__).'/MindKnowledge.php';
            if(!is_array($recovery) || !preg_match('/^draft_[a-zA-Z0-9-]{1,70}$/D',$draftId)
                || ($recovery['database']??null)!==$database || ($recovery['role']??null)!==$currentUserRole
                || ($recovery['account']??null)!==$currentUserEmail || $currentUserEmail===''
                || ($recovery['source']??null)!==MindKnowledge::revision()
                || !is_int($recovery['revision']??null) || $recovery['revision']<0
                || empty($recovery['currency']) || $recovery['currency']!==($request['expectedBookCurrency']??null)){
                respond(409,['ok'=>false,'error'=>'Invoice recovery context changed. Review the draft.']);
            }
        }
        if (strlen($draftId) > 80) $draftId = substr($draftId, 0, 80);
        // Fast idempotent retry return BEFORE running live FIFO or loading settings.
        if ($draftId !== '') {
            $draftLookup = $pdo->prepare('SELECT invoice_id FROM billcraft_invoice_drafts WHERE financial_year = ? AND draft_id = ? LIMIT 1');
            $draftLookup->execute([$financialYear, $draftId]);
            $savedInvoiceId = $draftLookup->fetchColumn();
            if (is_string($savedInvoiceId) && $savedInvoiceId !== '') {
                $savedRec = loadRecordById($pdo, BILLCRAFT_TABLES['invoices'], $financialYear, $savedInvoiceId);
                if (is_array($savedRec)) {
                    $savedRec = bcEnrichInvoiceRecord($pdo, $financialYear, $savedRec);
                    respond(200, ['ok' => true, 'invoice' => $savedRec, 'alreadySaved' => true, 'soldBarcodeIds' => [], 'complianceWarnings' => [], 'message' => 'Invoice already saved.']);
                }
            }
        }
        // Keep the user's editable rows, but always rebuild the saved FIFO allocation in PHP (live uncached).
        $invoice['sourceItems'] = array_values($sourceItems);
        $fifoMeta = [];
        $invoice['items'] = allocateInvoiceItemsByFifoServer($pdo, $financialYear, $sourceItems, (string)($invoice['id'] ?? ''), (string)($invoice['date'] ?? ''), false, $fifoMeta);
        $invoice['msmeAgreementApplied'] = !empty($invoice['msmeAgreementApplied']);
        unset($invoice['draftId'], $invoice['draftItems'], $invoice['allocateFifo'], $invoice['msmeInterest']);
        $settings = loadRecordTable($pdo, BILLCRAFT_TABLES['settings'], $financialYear)[0] ?? [];
        $company = is_array($settings['company'] ?? null) ? $settings['company'] : [];
        $id = trim((string)($invoice['id'] ?? ''));
        $number = trim((string)($invoice['no'] ?? ''));
        $date = trim((string)($invoice['date'] ?? ''));
        $customerName = trim((string)($invoice['customer'] ?? ''));
        $existingInvoice = loadRecordById($pdo, BILLCRAFT_TABLES['invoices'], $financialYear, $id);
        if ($isClientUser && $existingInvoice !== null) {
            respond(403, ['ok' => false, 'error' => 'क्लाइंट केवल नया बिल बना सकते हैं। पहले से सेव बिल में संपादन (Edit) की अनुमति नहीं है। यदि बिल में कोई त्रुटि है, तो कृपया सपोर्ट डेस्क में ओनर को विवरण भेजें।']);
        }
        if ($id === '' || $number === '' || $date === '' || $customerName === '' || count($invoice['items']) < 1) {
            throw new InvalidArgumentException('Invoice number, date, customer, and at least one item are required.');
        }
        if (($existingInvoice['documentStatus'] ?? '') === 'cancelled') {
            throw new InvalidArgumentException('A cancelled invoice cannot be edited.');
        }
        $isIssuedInvoice = ($invoice['invType'] ?? 'Tax Invoice') !== 'Proforma Invoice';
        $existingWasIssued = $existingInvoice !== null
            && ($existingInvoice['invType'] ?? 'Tax Invoice') !== 'Proforma Invoice';
        if ($existingWasIssued && !$isIssuedInvoice) {
            throw new InvalidArgumentException('An issued invoice cannot be converted to a proforma invoice.');
        }
        if ($existingWasIssued && strtoupper(trim((string)($existingInvoice['no'] ?? ''))) !== strtoupper($number)) {
            throw new InvalidArgumentException('An issued invoice number cannot be changed. Create a GST credit note to correct the invoice.');
        }
        if ($isIssuedInvoice && (strlen($number) > 16 || !preg_match('/\A[A-Za-z0-9\/-]*\d\z/', $number))) {
            throw new InvalidArgumentException('Issued invoice numbers must be at most 16 characters, use only letters, numbers, / or -, and end in a serial digit.');
        }
        $dateObj = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (!$dateObj || $dateObj->format('Y-m-d') !== $date) throw new InvalidArgumentException('Invoice date is invalid.');
        if (!preg_match('/\AFY (\d{4})-(\d{2})\z/', $financialYear, $fyMatch)) throw new InvalidArgumentException('Financial year is invalid.');
        $fyStart = (int)$fyMatch[1];
        $fyEnd = $fyStart + 1;
        if ($date < sprintf('%04d-04-01', $fyStart) || $date > sprintf('%04d-03-31', $fyEnd)) {
            throw new InvalidArgumentException('Invoice date must be within the active financial year.');
        }
        bcAssertAccountingPeriodOpen($pdo, $financialYear, $date, 'invoice');
        if ($existingInvoice !== null && !empty($existingInvoice['date'])) {
            bcAssertAccountingPeriodOpen($pdo, $financialYear, (string)$existingInvoice['date'], 'invoice');
        }
        $gstin = strtoupper(trim((string)($invoice['gstin'] ?? '')));
        if ($gstin !== '') {
            $gstStates = ['01','02','03','04','05','06','07','08','09','10','11','12','13','14','15','16','17','18','19','20','21','22','23','24','25','26','27','28','29','30','31','32','33','34','35','36','37','38','97','99'];
            if (!preg_match('/\A[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]\z/', $gstin) || !in_array(substr($gstin,0,2),$gstStates,true)) throw new InvalidArgumentException('Buyer GSTIN format or state code is invalid.');
            $chars='0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ'; $sum=0;
            for($n=0;$n<14;$n++){ $product=strpos($chars,$gstin[$n])*($n%2?2:1); $sum+=intdiv($product,36)+($product%36); }
            if ($chars[(36-($sum%36))%36] !== $gstin[14]) throw new InvalidArgumentException('Buyer GSTIN checksum is invalid.');
        }
        // Preserve legacy combined GST split on already-issued historical invoices so editing notes/metadata never fails immutability checks.
        if ($existingWasIssued && ($existingInvoice['gstSplitMode'] ?? '') !== 'equal_half') {
            $invoice['gstSplitMode'] = 'legacy_combined';
        } else {
            unset($invoice['gstSplitMode']);
        }
        $invoiceCalculation = calculateInvoiceServerPayload($invoice, $company);
        $invoiceCalculation['rateWarnings'] = invoiceGstRateWarnings($pdo, $financialYear, $invoiceCalculation['lines'], $date, $fifoMeta['products'] ?? []);
        $lines = $invoiceCalculation['lines'];
        $taxable = (float)$invoiceCalculation['taxable'];
        $transport = (float)$invoiceCalculation['transportTaxableAmount'];
        $total = (float)$invoiceCalculation['total'];
        $invoice = array_merge($invoice, $invoiceCalculation, [
            'id' => $id, 'no' => $number, 'date' => $date, 'customer' => $customerName,
            'items' => $lines, 'lines' => $lines,
        ]);
        $lineProductIds = [];
        $scannedCodes = [];
        foreach ($lines as $line) {
            if (!is_array($line)) continue;
            $pid = '';
            foreach (['pid', 'productId', 'product_id', 'productID', 'id'] as $key) {
                $candidate = trim((string)($line[$key] ?? ''));
                if ($candidate !== '') { $pid = $candidate; break; }
            }
            if ($pid !== '') {
                $lineProductIds[$pid] = true;
                foreach (($line['scannedBarcodes'] ?? []) as $scan) {
                    if (!is_array($scan) || !is_string($scan['code'] ?? null)) continue;
                    $raw = $scan['code'];
                    $normalized = strtoupper((string)preg_replace('/\s+/u', '', $raw));
                    if ($normalized !== '') {
                        $scannedCodes[] = $raw;
                        $scannedCodes[] = $normalized;
                    }
                }
            }
        }
        // Reuse products fetched by loadServerFifoContext(); only query any missing fallback IDs.
        $productMap = is_array($fifoMeta['products'] ?? null) ? $fifoMeta['products'] : [];
        $missingProductIds = array_values(array_diff(array_keys($lineProductIds), array_keys($productMap)));
        if ($missingProductIds) {
            foreach (loadRecordsByIds($pdo, BILLCRAFT_TABLES['products'], $financialYear, $missingProductIds) as $product) {
                $productId = (string)($product['id'] ?? '');
                if ($productId !== '') $productMap[$productId] = $product;
            }
        }
        $requestByProduct = [];
        foreach ($lines as $line) {
            $pid = trim((string)($line['productId'] ?? '')); if ($pid === '') $pid = trim((string)($line['pid'] ?? '')); if ($pid === '') $pid = trim((string)($line['id'] ?? ''));
            if ($pid !== '' && ($invoice['invType'] ?? '') !== 'Proforma Invoice') $requestByProduct[$pid] = ($requestByProduct[$pid] ?? 0.0) + (float)($line['net'] ?? 0);
        }
        // Reuse live available stock totals already computed during FIFO allocation; only query moves when editing (to delete old invoice moves) or for unallocated IDs.
        $stockByProduct = is_array($fifoMeta['stockByProduct'] ?? null) ? $fifoMeta['stockByProduct'] : [];
        $missingStockPids = array_values(array_diff(array_keys($requestByProduct), array_keys($stockByProduct)));
        $oldMoves = [];
        if ($existingInvoice !== null || $missingStockPids) {
            $moveCriteria = [];
            if ($existingInvoice !== null) {
                $moveCriteria['inv'] = [$id];
                $moveCriteria['invoiceId'] = [$id];
            }
            if ($missingStockPids) {
                foreach (['pid', 'productId', 'product_id', 'productID'] as $field) $moveCriteria[$field] = $missingStockPids;
            }
            $oldMoves = loadRecordsByFieldValues($pdo, BILLCRAFT_TABLES['moves'], $financialYear, $moveCriteria);
        }
        $unitTable = BILLCRAFT_TABLES['unitBarcodes'];
        $soldBarcodeIds = [];
        $soldBarcodeRows = [];
        $soldCodesByProduct = [];
        if ($isIssuedInvoice && $scannedCodes) {
            $scannedCodes = array_values(array_unique($scannedCodes));
            $unitRows = loadRecordsByFieldValues($pdo, $unitTable, $financialYear, ['normalized'=>$scannedCodes, 'code'=>$scannedCodes]);
            $available = [];
            foreach ($unitRows as $unit) {
                if (($unit['uniqueUnit'] ?? false) !== true || empty($unit['id'])) continue;
                $code = strtoupper((string)preg_replace('/\s+/u', '', (string)($unit['normalized'] ?? $unit['code'] ?? '')));
                $available[(string)$unit['productId']][$code] = $unit;
            }
            $priorUnits = [];
            if ($existingWasIssued) {
                foreach (($existingInvoice['items'] ?? []) as $line) {
                    foreach (($line['scannedBarcodes'] ?? []) as $scan) {
                        if (!empty($scan['unitBarcodeId'])) {
                            $priorUnits[(string)$scan['unitBarcodeId']] = (string)($line['pid'] ?? $line['productId'] ?? '');
                        }
                    }
                }
            }
            $remaining = [];
            foreach ($lines as $line) {
                $pid = (string)($line['pid'] ?? $line['productId'] ?? '');
                $remaining[$pid] = ($remaining[$pid] ?? 0) + max(0, (float)($line['net'] ?? 0));
            }
            $used = [];
            foreach ($lines as $line) {
                $pid = (string)($line['pid'] ?? $line['productId'] ?? '');
                foreach (($line['scannedBarcodes'] ?? []) as $scan) {
                    if (!is_array($scan) || !is_string($scan['code'] ?? null)) continue;
                    $code = strtoupper((string)preg_replace('/\s+/u', '', $scan['code']));
                    if ($code === '' || isset($used[$pid][$code])) continue;
                    $used[$pid][$code] = true;
                    $unit = $available[$pid][$code] ?? null;
                    $expectedId = (string)($scan['unitBarcodeId'] ?? '');
                    if ($expectedId !== '' && ($priorUnits[$expectedId] ?? null) === $pid) {
                        $remaining[$pid] -= 1;
                        continue;
                    }
                    if ($expectedId !== '' && (string)($unit['id'] ?? '') !== $expectedId) {
                        throw new InvalidArgumentException('A scanned unit barcode is no longer available. Refresh and scan an available unit.');
                    }
                    if ($unit === null) continue;
                    if ($remaining[$pid] < 0.999999) {
                        if ($expectedId !== '') throw new InvalidArgumentException('Sold quantity is less than the number of scanned unit barcodes.');
                        continue;
                    }
                    $barcodeId = (string)$unit['id'];
                    $soldBarcodeIds[] = $barcodeId;
                    $soldBarcodeRows[$barcodeId] = $unit;
                    $soldCodesByProduct[$pid][$code] = true;
                    $remaining[$pid] -= 1;
                }
            }
        }
        if ($missingStockPids) {
            $missingSet = array_flip($missingStockPids);
            foreach ($oldMoves as $move) {
                $linkedInvoiceId = trim((string)($move['inv'] ?? '')); if ($linkedInvoiceId === '') $linkedInvoiceId = trim((string)($move['invoiceId'] ?? ''));
                if ($linkedInvoiceId === $id) continue;
                $pid = trim((string)($move['pid'] ?? '')); if ($pid === '') $pid = trim((string)($move['productId'] ?? $move['product_id'] ?? $move['productID'] ?? ''));
                if ($pid !== '' && isset($missingSet[$pid])) $stockByProduct[$pid] = ($stockByProduct[$pid] ?? 0.0) + (float)($move['qty'] ?? 0);
            }
            foreach ($missingStockPids as $pid) {
                if (isset($productMap[$pid])) $stockByProduct[$pid] = ($stockByProduct[$pid] ?? 0.0) + (float)($productMap[$pid]['opening'] ?? 0);
            }
        }
        if (empty($settings['negative'])) foreach ($requestByProduct as $pid=>$qty) if (isset($productMap[$pid]) && (($stockByProduct[$pid]??0)-$qty)<-0.00001) throw new InvalidArgumentException('Insufficient stock for '.(string)($productMap[$pid]['name']??$pid).'. Available: '.round($stockByProduct[$pid]??0,2));
        $buyerPan = strtoupper(trim((string)($invoice['customerPan'] ?? '')));
        if ($buyerPan === '' && strlen($gstin) === 15) $buyerPan = substr($gstin, 2, 10);
        $existingCustomer = bcFindInvoiceCustomer($pdo, $financialYear, $buyerPan, $gstin, $customerName);
        $customer = bcInvoiceCustomerDetails($existingCustomer, $invoice, $buyerPan, $gstin, !$isClientUser);
        if ($buyerPan === '') $buyerPan = strtoupper(trim((string)($customer['pan'] ?? '')));
        $companyPan=strtoupper(trim((string)($company['pan']??(strlen((string)($company['gstin']??''))===15?substr((string)$company['gstin'],2,10):''))));
        $tdsAmount=0.0; $tdsBase=round(max(0.0,$taxable-$transport),2);
        $tdsError='';
        if (($customer['tds194qEligible']??false)===true && $tdsBase>0 && ($invoice['invType']??'')!=='Proforma Invoice') {
            if (!preg_match('/\A[A-Z]{5}[0-9]{4}[A-Z]\z/',$buyerPan)) $tdsError='ग्राहक के 194Q TDS के लिए वैध PAN दर्ज करें।';
            else {
                $priorBase=bcInvoicePrior194QBase($pdo,$financialYear,$buyerPan,sprintf('%04d-04-01',$fyStart),$date,$id);
                $chargeable=max(0.0,$priorBase+$tdsBase-5000000)-max(0.0,$priorBase-5000000);
                if($chargeable>0 && !preg_match('/\A[A-Z]{5}[0-9]{4}[A-Z]\z/',$companyPan)) $tdsError='194Q TDS लागू करने से पहले Company Settings में वैध PAN दर्ज करें।';
                else $tdsAmount=round($chargeable*0.001,2);
            }
        }
        $invoice['customerPan']=$buyerPan;
        if ($existingWasIssued) {
            foreach (['taxable','cgst','sgst','igst','total'] as $field) {
                if (abs((float)($invoice[$field] ?? 0) - (float)($existingInvoice[$field] ?? 0)) > 0.005) {
                    throw new InvalidArgumentException('जारी चालान की कर राशि या मूल्य बदलने के लिए चालान के जीएसटी सुधार से क्रेडिट या डेबिट नोट जारी करें।');
                }
            }
            foreach (['date','gstin','invType','rcm'] as $field) {
                if (strcasecmp(trim((string)($invoice[$field] ?? '')), trim((string)($existingInvoice[$field] ?? ''))) !== 0) {
                    throw new InvalidArgumentException('जारी चालान की तारीख, जीएसटीआईएन या कर प्रकार बदलने के लिए जीएसटी सुधार का उपयोग करें।');
                }
            }
        }
        $invoice['tds194qBase']=$tdsBase; $invoice['tds194qAmount']=$tdsAmount; $invoice['tds194qError']=$tdsError; $invoice['amountAfterTds']=round(max(0.0,(float)$total-$tdsAmount),2);
        $invoice['createdAt']=$invoice['createdAt']??date('c'); $invoice['updatedAt']=date('c');
        $paid = $existingInvoice !== null ? (bcReceiptTotals($pdo, $financialYear, [$id])[$id]['paid'] ?? 0.0) : 0.0;
        $creditImpact = $existingInvoice !== null ? bcDeltaInvoiceCredit($pdo, $financialYear, ['id' => $id, 'no' => $number]) : 0.0;
        $invoice['amountDue']=round(max(0.0,(float)$total-$tdsAmount-$paid-$creditImpact),2);
        $tdsEntry=['id'=>'sales-194q-'.$id,'date'=>$date,'createdAt'=>date('c'),'kind'=>'receivable','section'=>'194Q','party'=>$customerName,'pan'=>$buyerPan,'payeePan'=>$companyPan,'amount'=>$tdsAmount,'status'=>'Customer TDS on invoice','sourceType'=>'Sales Invoice TDS','sourceId'=>$id,'invoiceId'=>$id,'sourceRef'=>$number,'ruleId'=>'sales-194q-'.$fyStart.'-'.substr((string)($fyStart+1),-2),'incomeTaxCreditEligible'=>true,'ref'=>'Auto customer TDS - Invoice '.$number.' - 194Q - FY '.$fyStart.'-'.substr((string)($fyStart+1),-2)];
        $oldMoveIds=[];
        foreach($oldMoves as $oldMove){
            $linkedInvoice=(string)($oldMove['inv']??''); if($linkedInvoice==='')$linkedInvoice=(string)($oldMove['invoiceId']??'');
            if($linkedInvoice===$id&&!empty($oldMove['id']))$oldMoveIds[]=(string)$oldMove['id'];
        }
        $oldTdsIds=[];
        if ($existingInvoice !== null) {
            $oldTdsRows=loadRecordsByFieldValues($pdo,BILLCRAFT_TABLES['tdsEntries'],$financialYear,['invoiceId'=>[$id],'sourceId'=>[$id]]);
            foreach($oldTdsRows as $row){$linkedId=(string)($row['invoiceId']??'');if($linkedId==='')$linkedId=(string)($row['sourceId']??'');if(($row['sourceType']??'')==='Sales Invoice TDS'&&$linkedId===$id&&!empty($row['id']))$oldTdsIds[]=(string)$row['id'];}
        }
        $newMoves=[];
        if (($invoice['invType']??'') !== 'Proforma Invoice') foreach ($lines as $line) {
            $pid=(string)($line['pid']??$line['productId']??''); if ($pid==='') continue;
            $buy=(float)($line['buy']??$productMap[$pid]['buy']??0);
            $newMoves[]=['id'=>bin2hex(random_bytes(12)),'date'=>$date,'pid'=>$pid,'name'=>(string)($line['name']??''),'type'=>'Sale','qty'=>-(float)($line['net']??0),'cost'=>(float)($line['net']??0)*$buy,'buy'=>$buy,'rate'=>(float)($line['rate']??0),'gst'=>(float)($line['gst']??0),'batchId'=>$line['batchId']??null,'invoiceLineIndex'=>(int)($line['sourceIndex']??$line['invoiceLineIndex']??-1),'inv'=>$id,'no'=>$number];
        }
        $invoiceNumberLock = null;
        if ($isIssuedInvoice || $draftId !== '') {
            $invoiceNumberLock = 'bc:invoice-series:' . substr(hash('sha256', $database . '|' . $financialYear), 0, 41);
            $lock = $pdo->prepare('SELECT GET_LOCK(?, 10)');
            $lock->execute([$invoiceNumberLock]);
            if ((int)$lock->fetchColumn() !== 1) {
                throw new RuntimeException('Invoice number is being saved by another request. Please try again.');
            }
        }
        try {
            if ($draftId !== '') {
                $draftLookup = $pdo->prepare('SELECT invoice_id FROM billcraft_invoice_drafts WHERE financial_year = ? AND draft_id = ? LIMIT 1');
                $draftLookup->execute([$financialYear, $draftId]);
                $savedInvoiceId = $draftLookup->fetchColumn();
                if (is_string($savedInvoiceId) && $savedInvoiceId !== '') {
                    $savedRec = loadRecordById($pdo, BILLCRAFT_TABLES['invoices'], $financialYear, $savedInvoiceId);
                    if (is_array($savedRec)) {
                        $savedRec = bcEnrichInvoiceRecord($pdo, $financialYear, $savedRec, $settings);
                        respond(200, ['ok' => true, 'invoice' => $savedRec, 'alreadySaved' => true, 'soldBarcodeIds' => [], 'complianceWarnings' => [], 'message' => 'Invoice already saved.']);
                    }
                }
            }
            ensureRecordColumns($pdo, BILLCRAFT_TABLES['invoices'], ['no' => '', 'invType' => 'Tax Invoice']);
            if ($existingInvoice === null) {
                if ($isIssuedInvoice) {
                    $number = bcNextInvoiceNumberForSeries($pdo, $financialYear, (string)($invoice['invType'] ?? 'Tax Invoice'), $number);
                } elseif ($number === '' || preg_match('/\AINV-\d+\z/i', $number)) {
                    $number = bcNextInvoiceNumberForSeries($pdo, $financialYear, 'Proforma Invoice', 'PF-');
                }
                $invoice['no'] = $number;
                $creditImpact = bcDeltaInvoiceCredit($pdo, $financialYear, ['id' => $id, 'no' => $number]);
                $invoice['creditImpact'] = round($creditImpact, 2);
                $invoice['amountDue'] = round(max(0.0, (float)$total - $tdsAmount - $paid - $creditImpact), 2);
                $tdsEntry['sourceRef'] = $number;
                $tdsEntry['ref'] = 'Auto customer TDS - Invoice ' . $number . ' - 194Q - FY ' . $fyStart . '-' . substr((string)($fyStart + 1), -2);
                foreach ($newMoves as &$newMoveItem) {
                    $newMoveItem['no'] = $number;
                }
                unset($newMoveItem);
            }
            ensureRecordColumns($pdo, BILLCRAFT_TABLES['invoices'], $invoice);
            ensureRecordColumns($pdo, BILLCRAFT_TABLES['customers'], $customer);
            if ($newMoves) {
                $moveSchemaSample = [];
                foreach ($newMoves as $move) {
                    foreach ($move as $k => $v) {
                        if (!array_key_exists($k, $moveSchemaSample) || ($moveSchemaSample[$k] === null && $v !== null)) {
                            $moveSchemaSample[$k] = $v;
                        }
                    }
                }
                ensureRecordColumns($pdo, BILLCRAFT_TABLES['moves'], $moveSchemaSample);
            }
            if ($tdsAmount > 0) ensureRecordColumns($pdo, BILLCRAFT_TABLES['tdsEntries'], $tdsEntry);

            if ($isIssuedInvoice) {
                $numberColumn = quoteColumn(fieldColumnName('no'));
                $findNumber = $pdo->prepare(
                    'SELECT record_id FROM `' . BILLCRAFT_TABLES['invoices'] . '` '
                    . 'WHERE financial_year = ? AND UPPER(TRIM(COALESCE(' . $numberColumn . ", ''))) = ?"
                );
                $findNumber->execute([$financialYear, strtoupper($number)]);
                $matchingIds = array_values(array_filter(
                    $findNumber->fetchAll(PDO::FETCH_COLUMN),
                    static fn($recordId) => (string)$recordId !== $id
                ));
                foreach (loadRecordsByIds($pdo, BILLCRAFT_TABLES['invoices'], $financialYear, $matchingIds) as $existing) {
                    if (($existing['invType'] ?? 'Tax Invoice') !== 'Proforma Invoice'
                        && strtoupper(trim((string)($existing['no'] ?? ''))) === strtoupper($number)) {
                        throw new InvalidArgumentException('Duplicate invoice number already exists in this financial year.');
                    }
                }
            }
            $pdo->beginTransaction();
            try {
                if($recovery!==null){
                    bcLockFinancialYearWrites($pdo,$financialYear);
                    MindKnowledge::guardRecovery($pdo,$financialYear,$recovery['revision'],$existingInvoice!==null);
                }
                InvoiceMath::verifyBalance($invoice,$paid,$creditImpact);
                $deferredProjections = ['invoices'=>[], 'products'=>[]];
                upsertRecord($pdo,BILLCRAFT_TABLES['invoices'],$financialYear,$id,$invoice,$existingInvoice === null || $recovery !== null,$deferredProjections);
                if ($customer !== $existingCustomer) {
                    upsertRecord($pdo,BILLCRAFT_TABLES['customers'],$financialYear,(string)$customer['id'],$customer);
                }
                sort($soldBarcodeIds, SORT_STRING);
                foreach ($soldBarcodeIds as $barcodeId) {
                    $currentUnit = loadRecordById($pdo, $unitTable, $financialYear, $barcodeId, true);
                    if ($currentUnit !== $soldBarcodeRows[$barcodeId]) {
                        throw new InvalidArgumentException('A scanned unit barcode is no longer available. Refresh and scan an available unit.');
                    }
                    deleteRecord($pdo, $unitTable, $financialYear, $barcodeId);
                }
                foreach ($soldCodesByProduct as $pid => $codes) {
                    $productTable = BILLCRAFT_TABLES['products'];
                    $product = loadRecordById($pdo, $productTable, $financialYear, (string)$pid, true);
                    if (!is_array($product['barcodes'] ?? null)) continue;
                    $before = $product['barcodes'];
                    $product['barcodes'] = array_values(array_filter($before, static function ($entry) use ($codes) {
                        $raw = is_array($entry) ? ($entry['code'] ?? $entry['barcode'] ?? $entry['sku'] ?? '') : $entry;
                        $key = strtoupper((string)preg_replace('/\s+/u', '', (string)$raw));
                        return !isset($codes[$key]);
                    }));
                    if ($product['barcodes'] !== $before) upsertRecord($pdo, $productTable, $financialYear, (string)$pid, $product, false, $deferredProjections);
                }
                foreach($oldTdsIds as $oldId)deleteRecord($pdo,BILLCRAFT_TABLES['tdsEntries'],$financialYear,(string)$oldId);
                if($tdsAmount>0) upsertRecord($pdo,BILLCRAFT_TABLES['tdsEntries'],$financialYear,$tdsEntry['id'],$tdsEntry,true,$deferredProjections);
                foreach($oldMoveIds as $oldId) deleteRecord($pdo,BILLCRAFT_TABLES['moves'],$financialYear,(string)$oldId,$deferredProjections);
                foreach($newMoves as $move) upsertRecord($pdo,BILLCRAFT_TABLES['moves'],$financialYear,$move['id'],$move,true,$deferredProjections,$invoice);
                foreach (array_keys($deferredProjections['invoices']) as $invoiceId) {
                    bcSyncBelowCostInvoiceLines($pdo, $financialYear, (string)$invoiceId);
                }
                foreach (array_keys($deferredProjections['products']) as $productId) {
                    bcDeltaProductProjection($pdo, $financialYear, (string)$productId);
                }
                if ($draftId !== '') {
                    $draftSave = $pdo->prepare(
                        'INSERT INTO billcraft_invoice_drafts (financial_year, draft_id, invoice_id, invoice_no, status) '
                        . "VALUES (?, ?, ?, ?, 'saved') "
                        . 'ON DUPLICATE KEY UPDATE invoice_id = VALUES(invoice_id), invoice_no = VALUES(invoice_no), status = VALUES(status)'
                    );
                    $draftSave->execute([$financialYear, $draftId, $id, $number]);
                }
                recordAuditTrail($pdo, $financialYear, 'invoices', $id, 'UPSERT', $existingInvoice, $invoice, 'Invoice ' . ($invoice['no'] ?? ''));
                $pdo->commit();
            } catch (Throwable $error) { if($pdo->inTransaction())$pdo->rollBack(); throw $error; }
        } finally {
            if ($invoiceNumberLock !== null) {
                $releaseLock = $pdo->prepare('SELECT RELEASE_LOCK(?)');
                $releaseLock->execute([$invoiceNumberLock]);
            }
        }
        $invoiceWarnings = [];
        if ($isIssuedInvoice) {
            if ($total > 50000.0 && trim((string)($invoice['ewayBill'] ?? '')) === '') {
                $invoiceWarnings[] = 'Rule 138 CGST Rules: Invoice value exceeds ₹50,000; generate an E-Way Bill before movement of goods.';
            }
            $prevTurnover = is_numeric($settings['tdsPayerTurnover'] ?? null) ? (float)$settings['tdsPayerTurnover'] : 0.0;
            if ($prevTurnover > 50000000.0) {
                foreach ($lines as $line) {
                    $pidLine = (string)($line['pid'] ?? $line['productId'] ?? '');
                    $hsnDigits = preg_replace('/\D/', '', trim((string)($line['hsn'] ?? ($productMap[$pidLine]['hsn'] ?? ''))));
                    if (strlen((string)$hsnDigits) < 6) {
                        $invoiceWarnings[] = 'Notification 78/2020-CT (Turnover > ₹5 Cr): Mandatory 6-digit HSN/SAC is missing on one or more lines.';
                        break;
                    }
                }
            } elseif ($gstin !== '') {
                foreach ($lines as $line) {
                    $pidLine = (string)($line['pid'] ?? $line['productId'] ?? '');
                    $hsnDigits = preg_replace('/\D/', '', trim((string)($line['hsn'] ?? ($productMap[$pidLine]['hsn'] ?? ''))));
                    if (strlen((string)$hsnDigits) < 4) {
                        $invoiceWarnings[] = 'Notification 78/2020-CT: B2B invoice is missing mandatory 4-digit HSN/SAC on one or more lines.';
                        break;
                    }
                }
            }
        }
        // Reuse already-computed $paid, $tdsAmount and $creditImpact instead of re-querying payments and credit notes.
        $paidWithTds = $paid + $tdsAmount;
        $enrichedBalance = max(0.0, (float)($invoice['total'] ?? $invoice['grandTotal'] ?? 0) - $paidWithTds - $creditImpact);
        $invoice['paid'] = round($paidWithTds, 2);
        $invoice['creditImpact'] = round($creditImpact, 2);
        $invoice['amountDue'] = round($enrichedBalance, 2);
        $invoice['amountAfterTds'] = round(max(0.0, (float)($invoice['total'] ?? $invoice['grandTotal'] ?? 0) - $tdsAmount), 2);
        $invoice['msmeInterest'] = BillCraftServerCalc::calculateInvoiceMsmeInterest(
            $settings,
            $invoice,
            $enrichedBalance,
            (string)($invoice['due'] ?? '')
        );
        respond(200,['ok'=>true,'invoice'=>$invoice,'soldBarcodeIds'=>$soldBarcodeIds,'complianceWarnings'=>$invoiceWarnings,'message'=>'Invoice saved.']);
    }


    if ($action === 'delete_invoice') {
        $financialYear=financialYearFrom($request); $database=(string)($_SESSION['billcraft_mysql_database']??'');
        if($database===''||!accountAuthenticatedFor($database))respond(401,['ok'=>false,'error'=>'Sign in to this database before deleting invoices.']);
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $id=trim((string)($request['id']??$request['invoiceId']??$request['recordId']??$request['invoice']['id']??'')); if($id==='')throw new InvalidArgumentException('Invoice ID is required.');
        $pdo=databaseConnection($database,$config); createSchema($pdo);
        $invoice=loadRecordById($pdo,BILLCRAFT_TABLES['invoices'],$financialYear,$id);
        if(!$invoice)throw new InvalidArgumentException('Invoice was not found in the active financial year.');
        if (($invoice['invType'] ?? 'Tax Invoice') !== 'Proforma Invoice') {
            throw new InvalidArgumentException('Issued invoices cannot be deleted or cancelled. Create a GST credit note to correct an issued invoice.');
        }
        $invoiceDate = (string)($invoice['date'] ?? '');
        bcAssertAccountingPeriodOpen($pdo, $financialYear, $invoiceDate, 'invoice deletion');
        $linkedCreditNotes = loadRecordsByFieldValues($pdo, BILLCRAFT_TABLES['creditNotes'], $financialYear, [
            'origInvId' => [$id], 'origInv' => [(string)($invoice['no'] ?? '')],
        ]);
        foreach ($linkedCreditNotes as $linkedNote) {
            $linkedId = trim((string)($linkedNote['origInvId'] ?? ''));
            $linkedNo = trim((string)($linkedNote['origInv'] ?? ''));
            if ($linkedId === $id || ($linkedNo !== '' && strcasecmp($linkedNo, (string)($invoice['no'] ?? '')) === 0)) {
                throw new InvalidArgumentException('This invoice has a linked GST credit/debit note. Reverse or resolve that note before deleting the invoice, so the tax and receivable history is not orphaned.');
            }
        }
        $relatedRows=[
            'payments'=>loadRecordsByFieldValues($pdo,BILLCRAFT_TABLES['payments'],$financialYear,['inv'=>[$id]]),
            'moves'=>loadRecordsByFieldValues($pdo,BILLCRAFT_TABLES['moves'],$financialYear,['inv'=>[$id],'invoiceId'=>[$id]]),
            'tdsEntries'=>loadRecordsByFieldValues($pdo,BILLCRAFT_TABLES['tdsEntries'],$financialYear,['invoiceId'=>[$id],'sourceId'=>[$id]]),
        ];
        $related=[];
        foreach($relatedRows as $collection=>$rows){
            foreach($rows as $row){
                $linkedId=(string)($row['inv']??$row['invoiceId']??'');
                if($collection==='tdsEntries'&&$linkedId==='')$linkedId=(string)($row['sourceId']??'');
                if($collection==='moves'&&$linkedId==='')$linkedId=(string)($row['invoiceId']??'');
                if($linkedId===$id&&!empty($row['id']))$related[$collection][]=(string)$row['id'];
            }
        }
        $pdo->beginTransaction();
        try{
            foreach($related+['invoices'=>[$id]] as $collection=>$ids){
                if(!$ids)continue;
                foreach(array_unique($ids) as $recordId)if($recordId!=='')deleteRecord($pdo,BILLCRAFT_TABLES[$collection],$financialYear,(string)$recordId);
            }
            recordAuditTrail($pdo, $financialYear, 'invoices', $id, 'DELETE', $invoice, null, 'Deleted invoice ' . ($invoice['no'] ?? ''));
            $pdo->commit();
        }catch(Throwable $error){if($pdo->inTransaction())$pdo->rollBack();throw $error;}
        respond(200,['ok'=>true,'message'=>'Invoice and linked payment, stock and TDS records deleted.','number'=>(string)($invoice['no']??'')]);
    }

    if ($action === 'save_record') {
        $financialYear = financialYearFrom($request);
        $database = (string)($_SESSION['billcraft_mysql_database'] ?? '');
        if ($database === '') {
            throw new InvalidArgumentException('Link a MySQL database in the portal host settings.');
        }
        if (!accountAuthenticatedFor($database)) {
            respond(401, ['ok' => false, 'error' => 'Sign in to this database before saving business records.']);
        }
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        $collection = $request['collection'] ?? '';
        if (!is_string($collection) || !isset(BILLCRAFT_TABLES[$collection])) {
            throw new InvalidArgumentException("Unknown collection '{$collection}'.");
        }
        // The shipped frontend uses validated endpoints for record saves.
        $allowedCollections = [];
        if (!in_array($collection, $allowedCollections, true)) {
            throw new InvalidArgumentException('Use the validated save workflow for this collection.');
        }
        $record = $request['record'] ?? null;
        if (!is_array($record) || !isset($record['id'])) {
            throw new InvalidArgumentException("Record data and ID are required.");
        }
        $recordId = is_string($record['id']) || is_int($record['id']) ? (string)$record['id'] : '';
        if (!preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $recordId)) {
            throw new InvalidArgumentException("Record has an invalid ID.");
        }
        $pdo = databaseConnection($database, $config);
        createSchema($pdo);
        $table = BILLCRAFT_TABLES[$collection];
        ensureRecordColumns($pdo, $table, $record);
        $before = loadRecordById($pdo, $table, $financialYear, $recordId);
        if ($isClientUser && $before !== null) {
            respond(403, ['ok' => false, 'error' => 'क्लाइंट केवल नया रिकॉर्ड बना सकते हैं। पहले से सेव रिकॉर्ड में संपादन (Edit) की अनुमति नहीं है। सुधार के लिए कृपया सपोर्ट डेस्क में ओनर से संपर्क करें।']);
        }
        $pdo->beginTransaction();
        try {
            bcAssertAccountingPeriodOpen($pdo, $financialYear, bcDeltaDate($record), 'record');
            upsertRecord($pdo, $table, $financialYear, $recordId, $record);
            recordAuditTrail($pdo, $financialYear, $collection, $recordId, $before === null ? 'INSERT' : 'UPDATE', $before, $record, 'Saved ' . $collection);
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        $updateYear = $pdo->prepare('UPDATE billcraft_account SET financial_year = ? WHERE id = 1 AND (financial_year IS NULL OR financial_year < ?)');
        $updateYear->execute([$financialYear, $financialYear]);
        respond(200, ['ok' => true, 'id' => $recordId]);
    }

    if ($action === 'delete_record') {
        $financialYear = financialYearFrom($request);
        $database = (string)($_SESSION['billcraft_mysql_database'] ?? '');
        if ($database === '') {
            throw new InvalidArgumentException('Link a MySQL database in the portal host settings.');
        }
        if (!accountAuthenticatedFor($database)) {
            respond(401, ['ok' => false, 'error' => 'Sign in to this database before deleting business records.']);
        }
        $collection = $request['collection'] ?? '';
        if (!is_string($collection) || !isset(BILLCRAFT_TABLES[$collection])) {
            throw new InvalidArgumentException("Unknown collection '{$collection}'.");
        }
        if ($collection === 'invoices') {
            throw new InvalidArgumentException('Invoices cannot be deleted through the generic record API. Delete only a draft/proforma invoice.');
        }
        $recordId = (string)($request['recordId'] ?? ($request['id'] ?? ''));
        if ($recordId === '') {
            throw new InvalidArgumentException("Record ID is required.");
        }
        $pdo = databaseConnection($database, $config);
        $table = BILLCRAFT_TABLES[$collection];
        createSchema($pdo);
        bcDeltaInitialize($pdo, $financialYear);
        $pdo->beginTransaction();
        try {
            $before = loadRecordById($pdo, $table, $financialYear, $recordId, true);
            bcAssertRecordSettledForDeletion($pdo, $financialYear, $collection, $recordId, $before);
            deleteRecord($pdo, $table, $financialYear, $recordId);
            recordAuditTrail($pdo, $financialYear, $collection, $recordId, 'DELETE', $before, null, 'Deleted ' . $collection);
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }
        respond(200, ['ok' => true, 'id' => $recordId]);
    }

    

    if ($action === 'save_contra_entry') {
        $financialYear = financialYearFrom($request);
        $database = (string)($_SESSION['billcraft_mysql_database'] ?? '');
        if ($database === '' || !accountAuthenticatedFor($database)) respond(401, ['ok' => false, 'error' => 'Sign in first.']);
        $pdo = databaseConnection($database, $config);
        createSchema($pdo);
        $entry = $request['entry'] ?? null;
        if (!is_array($entry)) throw new InvalidArgumentException('Contra entry data required.');
        $id = trim((string)($entry['id'] ?? ''));
        if ($isClientUser && $id !== '') {
            $existingContra = loadRecordById($pdo, BILLCRAFT_TABLES['journalEntries'], $financialYear, $id);
            if ($existingContra !== null) {
                respond(403, ['ok' => false, 'error' => 'क्लाइंट केवल नया कंट्रा वाउचर जोड़ सकते हैं; पहले से दर्ज वाउचर में संपादन की अनुमति नहीं है।']);
            }
        }
        if ($id === '') $id = bin2hex(random_bytes(10));
        $entry['id'] = $id;
        $entry['voucherType'] = 'Contra';
        $entry['date'] = trim((string)($entry['date'] ?? date('Y-m-d')));
        if (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $entry['date']) || !checkdate((int)substr($entry['date'], 5, 2), (int)substr($entry['date'], 8, 2), (int)substr($entry['date'], 0, 4))) {
            throw new InvalidArgumentException('Enter a valid contra voucher date.');
        }
        bcAssertAccountingPeriodOpen($pdo, $financialYear, $entry['date'], 'contra voucher');
        $entry['amount'] = round((float)($entry['amount'] ?? 0), 2);
        if ($entry['amount'] <= 0) throw new InvalidArgumentException('Amount must be greater than zero.');
        $entry['fromAccount'] = trim((string)($entry['fromAccount'] ?? 'Cash'));
        $entry['toAccount'] = trim((string)($entry['toAccount'] ?? 'Bank'));
        if (strcasecmp($entry['fromAccount'], $entry['toAccount']) === 0) {
            throw new InvalidArgumentException('Source and destination accounts must be different for Contra transfer.');
        }
        $entry['narration'] = trim((string)($entry['narration'] ?? ''));
        ensureRecordColumns($pdo, BILLCRAFT_TABLES['journalEntries'], $entry);
        upsertRecord($pdo, BILLCRAFT_TABLES['journalEntries'], $financialYear, $id, $entry);
        recordAuditTrail($pdo, $financialYear, 'journalEntries', $id, 'INSERT', null, $entry, 'Contra Entry: ' . $entry['fromAccount'] . ' -> ' . $entry['toAccount']);
        respond(200, ['ok' => true, 'entry' => $entry, 'message' => 'Contra voucher saved.']);
    }

    if ($action === 'save_journal_entry') {
        $financialYear = financialYearFrom($request);
        $database = (string)($_SESSION['billcraft_mysql_database'] ?? '');
        if ($database === '' || !accountAuthenticatedFor($database)) respond(401, ['ok' => false, 'error' => 'Sign in first.']);
        $pdo = databaseConnection($database, $config);
        createSchema($pdo);
        $entry = $request['entry'] ?? null;
        if (!is_array($entry)) throw new InvalidArgumentException('Journal entry data required.');
        $id = trim((string)($entry['id'] ?? ''));
        if ($isClientUser && $id !== '') {
            $existingContra = loadRecordById($pdo, BILLCRAFT_TABLES['journalEntries'], $financialYear, $id);
            if ($existingContra !== null) {
                respond(403, ['ok' => false, 'error' => 'क्लाइंट केवल नया कंट्रा वाउचर जोड़ सकते हैं; पहले से दर्ज वाउचर में संपादन की अनुमति नहीं है।']);
            }
        }
        if ($id === '') $id = bin2hex(random_bytes(10));
        $entry['id'] = $id;
        $entry['voucherType'] = trim((string)($entry['voucherType'] ?? 'Journal'));
        $entry['date'] = trim((string)($entry['date'] ?? date('Y-m-d')));
        if (!preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $entry['date']) || !checkdate((int)substr($entry['date'], 5, 2), (int)substr($entry['date'], 8, 2), (int)substr($entry['date'], 0, 4))) {
            throw new InvalidArgumentException('Enter a valid journal voucher date.');
        }
        bcAssertAccountingPeriodOpen($pdo, $financialYear, $entry['date'], 'journal voucher');
        $entry['amount'] = round((float)($entry['amount'] ?? 0), 2);
        if ($entry['amount'] <= 0) throw new InvalidArgumentException('Amount must be greater than zero.');
        $entry['debitLedger'] = trim((string)($entry['debitLedger'] ?? ''));
        $entry['creditLedger'] = trim((string)($entry['creditLedger'] ?? ''));
        $entry['narration'] = trim((string)($entry['narration'] ?? ''));
        if ($entry['debitLedger'] === '' || $entry['creditLedger'] === '') {
            throw new InvalidArgumentException('Both Debit and Credit ledgers are required.');
        }
        if (strcasecmp($entry['debitLedger'], $entry['creditLedger']) === 0) {
            throw new InvalidArgumentException('Debit and Credit ledgers must be different.');
        }
        ensureRecordColumns($pdo, BILLCRAFT_TABLES['journalEntries'], $entry);
        upsertRecord($pdo, BILLCRAFT_TABLES['journalEntries'], $financialYear, $id, $entry);
        recordAuditTrail($pdo, $financialYear, 'journalEntries', $id, 'INSERT', null, $entry, 'Journal Entry: Dr ' . $entry['debitLedger'] . ' / Cr ' . $entry['creditLedger']);
        respond(200, ['ok' => true, 'entry' => $entry, 'message' => 'Journal voucher saved.']);
    }
