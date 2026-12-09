<?php
declare(strict_types=1);
namespace BillCraft\Accounting;
use InvalidArgumentException;

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg' && !defined('BILLCRAFT_INTERNAL')) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    exit('{"ok":false,"error":"Forbidden"}');
}

final class JournalValidator
{
    /** @return array{lines:array,debit:float,credit:float} */
    public static function validate(array $lines): array
    {
        if (count($lines) < 2) throw new InvalidArgumentException('कम-से-कम दो journal lines जरूरी हैं।');
        $normalized=[]; $debit=0.0; $credit=0.0;
        foreach ($lines as $line) {
            if (!is_array($line)) throw new InvalidArgumentException('Journal line format गलत है।');
            $id=filter_var($line['accountId']??null,FILTER_VALIDATE_INT);
            $d=self::amount($line['debit']??0); $c=self::amount($line['credit']??0);
            if (!$id || ($d>0 && $c>0) || ($d<=0 && $c<=0)) throw new InvalidArgumentException('हर line में सही ledger और केवल debit या credit amount दें।');
            $normalized[]=[(int)$id,trim((string)($line['narration']??'')),$d,$c]; $debit+=$d; $credit+=$c;
        }
        if (abs(round($debit-$credit,2))>0.009 || $debit<=0) throw new InvalidArgumentException('Journal असंतुलित है: कुल Debit और Credit बराबर होने चाहिए।');
        return ['lines'=>$normalized,'debit'=>round($debit,2),'credit'=>round($credit,2)];
    }
    private static function amount(mixed $v): float
    { if(!is_numeric($v)||!is_finite((float)$v))throw new InvalidArgumentException('Debit/Credit amount numeric होना चाहिए।');$n=round((float)$v,2);if($n<0)throw new InvalidArgumentException('Negative amount स्वीकार नहीं है।');return $n; }
}
