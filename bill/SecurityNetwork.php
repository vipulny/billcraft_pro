<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'&&!defined('BILLCRAFT_INTERNAL'))exit;

/** Independent multi-task classifier. The last column of each matrix is bias. */
final class SecurityNetwork {
    const VERSION=1,HIDDEN=10;
    const GROUPS=['identity','session','workspace','financial','export','file','model','policy'];
    const ACTIONS=['allow','monitor','verify','limit','reject','revoke','restrict','quarantine','isolate','read_only','notify','recover'];
    const INPUTS=14, OUTPUTS=15;
    public static function features(array $e):array{
        $x=[min(1,max(0,$e['severity']/100)),min(1,log1p(max(0,$e['count']))/log(65)),
            min(1,max(0,$e['relative']/6)),(int)$e['chain'],(int)$e['denied'],(int)$e['sensitive']];
        foreach(self::GROUPS as $g)$x[]=(int)($e['group']===$g);
        return $x;
    }
    public static function initial():array{
        $k=0;$net=[];
        foreach(['hidden'=>[self::HIDDEN,self::INPUTS],'output'=>[self::OUTPUTS,self::HIDDEN]] as $layer=>[$n,$d]){
            for($j=0;$j<$n;$j++){
                $row=[];
                for($i=0;$i<$d;$i++)$row[]=(hexdec(substr(hash('sha256','security-init-'.++$k),0,6))/8388608-1)*sqrt(6/($d+$n));
                $row[]=0.0;$net[$layer][]=$row;
            }
        }
        return $net;
    }
    public static function valid(array $net):bool{
        foreach(['hidden'=>[self::HIDDEN,self::INPUTS],'output'=>[self::OUTPUTS,self::HIDDEN]] as $layer=>[$n,$d]){
            $matrix=$net[$layer]??null;
            if(!is_array($matrix)||!array_is_list($matrix)||count($matrix)!==$n)return false;
            foreach($matrix as $row){
                if(!is_array($row)||!array_is_list($row)||count($row)!==$d+1)return false;
                foreach($row as $v)if(!is_numeric($v)||!is_finite((float)$v)||abs($v)>6)return false;
            }
        }
        return true;
    }
    private static function linear(array $w,array $x):array{
        $z=[];
        $bias=count($x);
        if($bias===self::INPUTS)$x=array_filter($x); // Sparse signal and group features.
        foreach($w as $row){
            $v=$row[$bias];
            foreach($x as $i=>$a)$v+=$row[$i]*$a;
            $z[]=$v;
        }
        return $z;
    }
    public static function forward(array $net,array $x):array{
        $h=array_map('tanh',self::linear($net['hidden'],$x));
        $y=self::linear($net['output'],$h);
        for($j=0;$j<3;$j++)$y[$j]=1/(1+exp(-$y[$j]));
        $max=max(array_slice($y,3));$sum=0.0;
        for($j=3;$j<self::OUTPUTS;$j++)$sum+=($y[$j]=exp($y[$j]-$max));
        for($j=3;$j<self::OUTPUTS;$j++)$y[$j]/=$sum;
        return [$h,$y];
    }
    public static function train(array $net,array $batch,float $rate):array{
        if(!$batch)return $net;
        $grad=[];
        foreach($net as $layer=>$matrix)foreach($matrix as $row)$grad[$layer][]=array_fill(0,count($row),0.0);
        foreach($batch as $r){
            $x=$r['x'];[$h,$y]=self::forward($net,$x);
            $dh=array_fill(0,self::HIDDEN,0.0);
            foreach($y as $j=>$p){
                $target=$j<3?($r['targets'][$j]??null):(!isset($r['strategy'])?null:(int)(self::ACTIONS[$j-3]===$r['strategy']));
                if($target===null)continue; // Unknown outcomes are masked.
                $delta=($p-$target)*($j<3?1:.45);
                foreach($h as $i=>$a){
                    $grad['output'][$j][$i]+=$delta*$a;
                    $dh[$i]+=$net['output'][$j][$i]*$delta;
                }
                $grad['output'][$j][self::HIDDEN]+=$delta;
            }
            foreach($dh as $j=>$err){
                $delta=$err*(1-$h[$j]**2);
                foreach([...$x,1] as $i=>$v)$grad['hidden'][$j][$i]+=$delta*$v;
            }
        }
        $step=max(.005,min(.2,$rate))/count($batch);
        foreach($grad as $layer=>$rows)foreach($rows as $j=>$row)foreach($row as $i=>$v)
            $net[$layer][$j][$i]=min(6,max(-6,$net[$layer][$j][$i]-$step*$v));
        if(!self::valid($net))throw new RuntimeException('Invalid security candidate');
        return $net;
    }
    public static function score(array $net,array $samples):array{
        $tp=$fp=$tn=$fn=$correct=$actions=0;$loss=$joint=0.;$start=hrtime(true);
        foreach($samples as $s){
            [, $y]=self::forward($net,$s['x']);$truth=$s['targets'][0];
            if($y[0]>=.5){if($truth)$tp++;else $fp++;}else{if($truth)$fn++;else $tn++;}
            $loss+=($truth-$y[0])**2;
            foreach($s['targets'] as $i=>$target)if($target!==null)$joint+=($target-$y[$i])**2;
            if(isset($s['strategy'])){
                $a=array_combine(self::ACTIONS,array_slice($y,3));$actions++;
                $correct+=(int)(array_search(max($a),$a,true)===$s['strategy']);
            }
        }
        $n=count($samples);$ratio=static fn($x,$d)=>$d?$x/$d:null;
        return ['n'=>$n,'loss'=>$ratio($loss,$n),'jointLoss'=>$ratio($joint,$n),'precision'=>$ratio($tp,$tp+$fp),
            'recall'=>$ratio($tp,$tp+$fn),'fpr'=>$ratio($fp,$fp+$tn),'fnr'=>$ratio($fn,$tp+$fn),
            'strategyAccuracy'=>$ratio($correct,$actions),'meanUs'=>$ratio((hrtime(true)-$start)/1000,$n),
            'confusion'=>compact('tp','fp','tn','fn')];
    }
    public static function improves(array $new,array $old):bool{
        if($new['n']<12||$new['n']!==$old['n']||$new['loss']>=$old['loss']*.99||$new['jointLoss']>$old['jointLoss'])return false;
        foreach(['precision','recall','fnr','fpr'] as $k)if($new[$k]===null)return false;
        return $new['precision']>=$old['precision']&&$new['recall']>=$old['recall']&&$new['fpr']<=$old['fpr']&&
            $new['fnr']<=$old['fnr']&&$new['strategyAccuracy']>=$old['strategyAccuracy']&&$new['meanUs']<=max(250,2*$old['meanUs']);
    }
}
