<?php
declare(strict_types=1);
namespace BillCraft\Inventory;
use InvalidArgumentException;
use RuntimeException;

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg' && !defined('BILLCRAFT_INTERNAL')) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    exit('{"ok":false,"error":"Forbidden"}');
}

final class FifoCosting
{
    /**
     * Consume quantity from oldest receipt layers first.
     * Layers: [{quantity: float, unitCost: float, receivedAt: string, reference?: string}]
     * @return array{cost:float,consumed:array,remaining:array,shortage:float}
     */
    public static function consume(array $layers,float $quantity,bool $allowNegative=false): array
    {
        if(!is_finite($quantity)||$quantity<0) throw new InvalidArgumentException('Issue quantity valid और non-negative होनी चाहिए।');
        usort($layers,static fn($a,$b)=>strcmp((string)($a['receivedAt']??''),(string)($b['receivedAt']??'')));
        $remainingQty=$quantity; $cost=0.0; $consumed=[]; $remaining=[];
        foreach($layers as $layer){
            $available=(float)($layer['quantity']??0); $unit=(float)($layer['unitCost']??0);
            if($available<0||$unit<0) throw new InvalidArgumentException('FIFO layer में negative quantity/cost नहीं हो सकती।');
            $take=min($available,$remainingQty);
            if($take>0){$lineCost=round($take*$unit,2);$cost+=$lineCost;$consumed[]=['quantity'=>$take,'unitCost'=>$unit,'cost'=>$lineCost,'reference'=>$layer['reference']??null];$remainingQty=round($remainingQty-$take,6);}
            $left=round($available-$take,6); if($left>0){$layer['quantity']=$left;$remaining[]=$layer;}
        }
        if($remainingQty>0.000001&&!$allowNegative) throw new RuntimeException('Stock उपलब्ध नहीं है; FIFO issue रोक दिया गया।');
        return ['cost'=>round($cost,2),'consumed'=>$consumed,'remaining'=>$remaining,'shortage'=>max(0,$remainingQty)];
    }
}
