<?php
declare(strict_types=1);

/** Pure advisory model. No database writes or access-control capabilities. */
final class DefenceTriage
{
    private static function features(string $signal, int $count): array
    {
        return ['bias'=>1.0,'type:'.$signal=>1.0,'volume'=>min(1.0,log(max(1,$count))/log(32))];
    }

    private static function predict(array $weights,array $x):float
    {
        $z=0.0;
        foreach($x as $k=>$v)$z+=($weights[$k]??0)*$v;
        return 1.0/(1.0+exp(-$z));
    }

    // Replay the latest valid label per bucket in review order. Reopening or
    // expiring a review therefore also removes its gradient on the next read.
    public static function fit(array $reviews):array
    {
        $weights=$losses=$support=[];
        $n=$positive=0;
        foreach($reviews as $row){
            $signal=$row['signal_type'];
            if(!in_array($row['label'],['confirmed','false_positive'],true))continue;
            $y=(int)($row['label']==='confirmed');
            $x=self::features($signal,(int)$row['reviewed_occurrences']);
            $p=self::predict($weights,$x);
            $baseline=($positive+1)/($n+2);
            // Evaluate before updating. Never train on the current row first.
            if($n>=12)$losses[$n%64]=[($y-$p)**2,($y-$baseline)**2,$y,(int)($p>=.5)];
            foreach($x as $k=>$v){
                $weights[$k]=max(-5.0,min(5.0,0.998*($weights[$k]??0)+0.22*($y-$p)*$v));
            }
            $support[$signal]=1+($support[$signal]??0);
            $positive+=$y;
            ++$n;
        }
        $checked=count($losses);
        $yes=array_sum(array_column($losses,2));
        $loss=$checked?array_sum(array_column($losses,0))/$checked:null;
        $reference=$checked?array_sum(array_column($losses,1))/$checked:null;
        $ready=$checked>=24 && min($yes,$checked-$yes)>=4;
        $mode=!$ready?'Collecting reviews':($loss<$reference*.95?'Active':'Policy fallback');
        $tp=$fp=$fn=$tn=0;
        foreach($losses as [,,$y,$predicted]){
            if($predicted){if($y)$tp++;else $fp++;}
            else{if($y)$fn++;else $tn++;}
        }
        $metrics=['precision'=>$tp+$fp?$tp/($tp+$fp):null,'recall'=>$tp+$fn?$tp/($tp+$fn):null,
            'falsePositiveRate'=>$fp+$tn?$fp/($fp+$tn):null,'falseNegativeRate'=>$fn+$tp?$fn/($fn+$tp):null];
        return compact('weights','support','n','checked','loss','reference','mode','metrics');
    }

    private static function median(array $values):float
    {
        sort($values,SORT_NUMERIC);
        $mid=intdiv(count($values),2);
        return ($values[$mid]+$values[$mid-(count($values)%2===0?1:0)])/2;
    }

    public static function limits(array $history):array
    {
        $limits=[];
        foreach($history as $signal=>$counts){
            if(count($counts)<8)continue;
            $center=self::median($counts);
            $mad=self::median(array_map(static fn($x)=>abs($x-$center),$counts));
            $limits[$signal]=min(20,$center+max(3,4.5*$mad));
        }
        return $limits;
    }

    public static function priority(array $event,array $model,array $limits,string $hour):array
    {
            $signal=$event['signal_type'];
            $count=(int)$event['event_count'];
            $pending=$event['review_pending'];
            $spike=$pending && $event['bucket_start']===$hour && isset($limits[$signal]) && $count>=$limits[$signal];
            $boost=0;
            if($pending && $model['mode']==='Active' && ($model['support'][$signal]??0)>=5){
                $p=self::predict($model['weights'],self::features($signal,$count));
                $boost=(int)round(max(0,$p-.5)*20);
            }
            $event['unusual_volume']=$spike;
            $event['review_priority']=min(100,(int)$event['risk_score']+($spike?15:0)+$boost);
            $event['review_basis']=$spike?'Unusual hourly volume':($boost?'Reviewed pattern':'Policy');
            return $event;
    }

    public static function rank(array $events,array $model,array $history,string $hour):array
    {
        $limits=self::limits($history);
        foreach($events as &$event){
            $event=self::priority($event,$model,$limits,$hour);
            $event['guidance']=match($event['component']){
                'access-policy'=>'Check the requested workspace and role before granting any additional permission.',
                'learning'=>'Check the deployed release and certificate or key history. Keep suspect weights offline.',
                'isolated-decoy'=>'Review the isolated interaction alongside other evidence. Never attribute it to an account by timing alone.',
                'human-verification'=>'Check whether a browser change or a burst of work explains the verification request.',
                'backup-integrity','backup-restore'=>'Check the backup source and integrity before restoring.',
                'data-export'=>'Confirm that an authorized operator requested the export.',
                'financial-records'=>'Compare the change or repeated payment with its voucher and approval before posting again.',
                'file-upload'=>'Review the rejection reason before accepting another upload.',
                'mcp-tools'=>'Check the requested tool against the assigned role.',
                'workspace-database'=>'Verify the requested host with the workspace owner.',
                'session-management'=>'Confirm the expected sign-out or revocation.',
                default=>'Review recent sign-in and recovery activity with the account owner.'
            };
        }
        unset($event);
        usort($events,static fn($a,$b)=>
            [$b['review_pending'],$b['review_priority'],$b['last_seen'],$b['id']] <=>
            [$a['review_pending'],$a['review_priority'],$a['last_seen'],$a['id']]);
        return $events;
    }
}
