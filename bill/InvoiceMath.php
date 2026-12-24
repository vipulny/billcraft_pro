<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'&&!defined('BILLCRAFT_INTERNAL'))exit;

final class InvoiceMath
{
    private static function cents(mixed $v):int
    {
        if(!is_numeric($v)||!is_finite((float)$v)||abs((float)$v)>90071992547409.0)
            throw new InvalidArgumentException('Invalid invoice amount.');
        return (int)round((float)$v*100);
    }

    private static function check(array $row,array $amounts):void
    {
        foreach($amounts as $key=>$value){
            if(self::cents($row[$key]??null)!==$value||(float)$row[$key]!==$value/100.0)
                throw new RuntimeException('Invoice reconciliation failed for '.$key.'.');
        }
    }

    public static function splitTax(int $amount,float $rate,bool $inter,bool $inclusive=false,bool $legacyCombined=false):array
    {
        // Divide first to avoid overflowing the integer product on large invoices.
        $n=(int)round($rate*1000);
        if($n<=0||$amount<=0)return [0,0,0];
        if($inter){
            $d=100000+($inclusive?$n:0);
            $tax=intdiv($amount,$d)*$n+intdiv(($amount%$d)*$n+intdiv($d,2),$d);
            return [0,0,$tax];
        }
        if($legacyCombined){
            $d=100000+($inclusive?$n:0);
            $tax=intdiv($amount,$d)*$n+intdiv(($amount%$d)*$n+intdiv($d,2),$d);
            $half=intdiv($tax+1,2);
            return [$half,$tax-$half,0];
        }
        // Compute CGST and SGST independently at half rate (rate/2) using half-up paise rounding.
        $d2=2*(100000+($inclusive?$n:0));
        $half=intdiv($amount,$d2)*$n+intdiv(($amount%$d2)*$n+intdiv($d2,2),$d2);
        return [$half,$half,0];
    }

    private static function split(int $amount,float $rate,bool $inter,bool $inclusive=false,bool $legacyCombined=false):array
    {
        return self::splitTax($amount,$rate,$inter,$inclusive,$legacyCombined);
    }

    public static function verifyBalance(array $invoice,float $paid,float $credit):void
    {
        $after=self::cents($invoice['total'])-self::cents($invoice['tds194qAmount']);
        self::check($invoice,['amountAfterTds'=>max(0,$after),
            'amountDue'=>max(0,$after-self::cents($paid)-self::cents($credit))]);
    }

    private static function verifyWithMode(array $input,array $t,bool $legacyCombined):void
    {
        $inter=$t['supplierState']!==$t['supplyState'];
        $exempt=($input['invType']??'')==='Bill of Supply';
        $rcm=strcasecmp(trim((string)($input['rcm']??'')),'Yes')===0;
        if(count($input['items'])!==count($t['lines'])||$inter!==$t['isInter']||$rcm!==($t['rcm']==='Yes'))
            throw new RuntimeException('Invoice context mismatch.');
        $base=$c=$s=$i=$index=0;
        foreach($input['items'] as $item){
            $net=(float)$item['qty']-(float)($item['ret']??0);
            $amount=self::cents(round($net*(float)($item['rate']??0)*(1-(float)($item['disc']??0)/100),2));
            [$cg,$sg,$ig]=self::split($amount,$exempt?0:(float)($item['gst']??0),$inter,false,$legacyCombined);
            self::check($t['lines'][$index++],['taxable'=>$amount,'cgstAmount'=>$cg,'sgstAmount'=>$sg,
                'igstAmount'=>$ig,'tax'=>$cg+$sg+$ig,'total'=>$amount+$cg+$sg+$ig]);
            $base+=$amount;$c+=$cg;$s+=$sg;$i+=$ig;
        }
        self::check($t,['itemsTaxable'=>$base,'itemsCgst'=>$c,'itemsSgst'=>$s,'itemsIgst'=>$i,'itemsTotalInclGst'=>$base+$c+$s+$i]);
        $charge=($input['transportChargeApplied']??'')==='Yes'?self::cents(round((float)($input['transportChargeAmount']??0),2)):0;
        $inclusive=($input['transportAmountMode']??'')==='inclusive';
        [$tc,$ts,$ti]=self::split($charge,$exempt?0:(float)($input['transportGstRate']??0),$inter,$inclusive,$legacyCombined);
        $freight=$charge-($inclusive?$tc+$ts+$ti:0);
        $base+=$freight;$c+=$tc;$s+=$ts;$i+=$ti;
        $tax=$c+$s+$i;
        $raw=$base+($rcm?0:$tax);
        $total=intdiv($raw+50,100)*100;
        self::check($t,['transportChargeAmount'=>$charge,'transportTaxableAmount'=>$freight,'transportGstAmount'=>$tc+$ts+$ti,
            'transportCgst'=>$tc,'transportSgst'=>$ts,'transportIgst'=>$ti,'taxable'=>$base,'cgst'=>$c,'sgst'=>$s,'igst'=>$i,
            'gst'=>$tax,'rcmGst'=>$rcm?$tax:0,'rcmTaxable'=>$rcm?$base:0,'rawTotal'=>$raw,'roundOff'=>$total-$raw,'total'=>$total]);
    }

    public static function verify(array $input,array $t):void
    {
        $mode=(string)($t['gstSplitMode']??'');
        if($mode==='equal_half'){
            self::verifyWithMode($input,$t,false);
            return;
        }
        if($mode==='legacy_combined'){
            self::verifyWithMode($input,$t,true);
            return;
        }
        // Untagged historical saved invoices: accept equal-half first, fall back to legacy combined split.
        try{
            self::verifyWithMode($input,$t,false);
        }catch(RuntimeException $error){
            self::verifyWithMode($input,$t,true);
        }
    }
}