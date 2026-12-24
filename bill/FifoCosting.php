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
        $maxSafeMoney = 90071992547409.0; // Largest INR amount whose paise remain exactly representable as a float.
        if(!is_finite($quantity)||$quantity<0) throw new InvalidArgumentException('Issue quantity valid और non-negative होनी चाहिए।');

        foreach($layers as $layer){
            if(!is_array($layer)
                || !array_key_exists('quantity',$layer)
                || !array_key_exists('unitCost',$layer)
                || !is_numeric($layer['quantity'])
                || !is_numeric($layer['unitCost'])
                || !is_finite((float)$layer['quantity'])
                || !is_finite((float)$layer['unitCost'])
                || (float)$layer['quantity']<0
                || (float)$layer['unitCost']<0){
                throw new InvalidArgumentException('FIFO layer में valid finite quantity और non-negative unit cost होना चाहिए।');
            }
            if(!isset($layer['receivedAt'])||!is_string($layer['receivedAt'])||trim($layer['receivedAt'])===''){
                throw new InvalidArgumentException('FIFO layer की receipt date आवश्यक है।');
            }
        }

        usort($layers,static fn($a,$b)=>strcmp((string)$a['receivedAt'],(string)$b['receivedAt']));
        $remainingQty=$quantity; $cost=0.0; $consumed=[]; $remaining=[];
        foreach($layers as $layer){
            $available=(float)$layer['quantity']; $unit=(float)$layer['unitCost'];
            $take=min($available,$remainingQty);
            if($take>0){
                $unroundedCost=$take*$unit;
                if(!is_finite($unroundedCost)||$unroundedCost>$maxSafeMoney){
                    throw new InvalidArgumentException('FIFO layer cost is too large to calculate safely.');
                }
                $lineCost=round($unroundedCost,2);
                $nextCost=$cost+$lineCost;
                if(!is_finite($nextCost)||$nextCost>$maxSafeMoney){
                    throw new InvalidArgumentException('Total FIFO cost is too large to calculate safely.');
                }
                $cost=$nextCost;
                $consumed[]=['quantity'=>$take,'unitCost'=>$unit,'cost'=>$lineCost,'reference'=>$layer['reference']??null];
                $remainingQty=round($remainingQty-$take,6);
            }
            $left=round($available-$take,6);
            if($left>0){$layer['quantity']=$left;$remaining[]=$layer;}
        }
        if($remainingQty>0.000001&&!$allowNegative) throw new RuntimeException('Stock उपलब्ध नहीं है; FIFO issue रोक दिया गया।');
        return ['cost'=>round($cost,2),'consumed'=>$consumed,'remaining'=>$remaining,'shortage'=>max(0,$remainingQty)];
    }
}
