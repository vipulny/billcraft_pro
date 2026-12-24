<?php
declare(strict_types=1);

// Classify review workload only. These vectors never authorize a request or label live training data.
final class SecurityReviewVectors
{
    private const LIMITS = ['session_revoked'=>6,'guardian_challenge'=>4,'automation_challenge'=>4];

    public static function fit(): array
    {
        require_once __DIR__.'/SecurityMind.php';
        $model=['version'=>1,'examples'=>0,'centres'=>[]];
        foreach(self::LIMITS as $type=>$limit){
            $severity=BillCraftSecurityMind::catalog()[$type][1];
            foreach(['routine'=>range(1,$limit),'burst'=>range($limit+1,10)] as $class=>$counts){
                $centre=array_fill(0,SecurityNetwork::INPUTS,0.0);
                foreach($counts as $count){
                    $x=SecurityNetwork::features(['severity'=>$severity,'count'=>$count,'relative'=>$count,
                        'chain'=>false,'denied'=>false,'sensitive'=>false,'group'=>'session']);
                    foreach($x as $i=>$v)$centre[$i]+=$v/count($counts);
                    $model['examples']++;
                }
                $model['centres'][$type][$class]=$centre;
            }
        }
        return $model;
    }

    public static function routine(array $model,string $type,int $count,array $prediction):bool
    {
        if(($model['version']??0)!==1 || $count<1 || $count>(self::LIMITS[$type]??0)
            || $prediction['threat']>=.1 || $prediction['risk']>=.55)return false;
        $distance=[];
        foreach(['routine','burst'] as $class){
            $centre=$model['centres'][$type][$class]??null;
            if(!is_array($centre)||count($centre)!==SecurityNetwork::INPUTS)return false;
            $distance[$class]=0;
            foreach($prediction['x'] as $i=>$v){
                if(!is_numeric($centre[$i]??null))return false;
                $distance[$class]+=($v-$centre[$i])**2;
            }
        }
        return $distance['routine']+.01<$distance['burst'];
    }
}
