<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli' && !defined('BILLCRAFT_INTERNAL')) { http_response_code(403); exit; }
require_once __DIR__.'/MindKnowledge.php';
require_once __DIR__.'/AutonomousIntelligence.php';

// No record values, user text, SQL or monetary labels cross this boundary.
final class DigitalMind {
    const TASKS=['load_counts','search_suggestions','load_record','load_page','calculate_invoice','db.report','calc.split_summary'];
    const MAP=['db.search'=>'search_suggestions','db.record'=>'load_record','db.paginate'=>'load_page'];
    const INPUTS=10, OUTPUTS=4, VERSION=1;
    private static function reconciles(array $t,bool $rcm):bool {
        foreach(['taxable','cgst','sgst','igst','gst','rawTotal','roundOff','total'] as $k){
            if(!is_numeric($t[$k]??null)||!is_finite((float)$t[$k]))return false;
        }
        return abs($t['gst']-round($t['cgst']+$t['sgst']+$t['igst'],2))<.005 &&
            abs($t['rawTotal']-round($t['taxable']+($rcm?0:$t['gst']),2))<.005 &&
            round($t['rawTotal'])===$t['total']*1.0 &&
            abs($t['roundOff']-round($t['total']-$t['rawTotal'],2))<.005;
    }
    private static function secret(string $fy): string {
        $key=$_SESSION['bc_mind_key']??'';
        return $key===''?'':hash_hmac('sha256',json_encode([$_SESSION['billcraft_mysql_database']??'',$fy,
            $_SESSION['billcraft_account_email']??'',$_SESSION['billcraft_account_role']??'',MindKnowledge::revision()]),$key);
    }
    public static function receipt(array $request,string $fy,int $status,bool $ok,float $ms,int $bytes,int $queries,array $response=[]): ?string {
        $key=self::secret($fy);
        if(!$key || !$fy || !in_array($status,[200,429,500,502,503,504],true) || ($status===200&&!$ok)) return null;
        $action=$request['action']??'';
        $mcp=$action==='mcp_call';
        $args=$mcp?($request['args']??[]):$request;
        $tool=$mcp?($request['tool']??''):$action;
        if(!is_string($tool)||!is_array($args)) return null;
        // A learning flush must never enqueue another flush of its own.
        if($mcp && str_starts_with($tool,'learn.'))return null;
        $task=$mcp?(self::MAP[$tool]??$tool):$tool;
        if($task==='calc.split_summary' && ($args['slices']??null)===['counts']) $task='load_counts';
        if ($tool==='chat.ask' && (isset($args['teach']) || isset($response['result']['reviewRequested']))) return null;
        $topic=$response['result']['verifiedTopic']??null;
        $report=$mcp && ($args['learnPattern']??false)===true && in_array($tool,['reason.ask','chat.ask'],true) && $ok && $status===200 &&
            in_array($topic,['combined','sales','due','stock','expenses','gst','overview'],true);
        if($mcp&&in_array($tool,['reason.ask','chat.ask'],true)&&($args['learnPattern']??false)!==true)return null;
        $neural=in_array($task,self::TASKS,true);
        $contracted=$mcp&&isset(MindKnowledge::CONTRACTS[$tool]);
        // A stock-only acknowledgement has no invoice totals to reconcile.
        if($task==='calculate_invoice' && ($args['invoice']['checkStockOnly']??false)===true) return null;
        if($ok && $status===200 && $task==='calculate_invoice' &&
            !self::reconciles((array)($response['totals']??[]),strcasecmp(trim((string)($args['invoice']['rcm']??'')),'Yes')===0)){
            $task='invoice_inconsistent';
            $ok=false;
        }
        if($ok && $response && $tool==='calc.split_summary'){
            foreach($args['slices']??['cards','counts'] as $name)
                if(!is_string($name)||!isset($response['result']['slices'][$name]))return null;
        }
        if($task==='save_invoice' && (!is_array($args['invoice']??null)||empty($args['draftId']))) return null;
        if(!$neural && !$report && !$contracted && ($mcp || !is_string($action) || !preg_match('/^(?:save|delete|get|load|calculate|check|pay|ledger|dashboard|recalculate)_[a-z0-9_]{1,44}$/D',$action))) return null;
        $fields=array_keys(array_intersect_key(array_flip(['collection','limit','recordId','query','invoice','items','slices','metric','page','filters','draftId','financialYear']),$args));
        if($report){
            // Only server-recognized report phrases, no free text or identifiers.
            $phrase=mb_strtolower(trim((string)($args['question']??'')));
            if($phrase==='')return null;
            $fields=['question','pattern:'.substr(hash('sha256',$phrase),0,20)];
            $task='report.'.$topic;
        }
        if($task==='calc.split_summary')foreach((array)($args['slices']??[]) as $slice)
            if(in_array($slice,['pnl','gst','stock','receivables','payables','tds','cards','counts'],true)&&!in_array($slice,$fields,true))$fields[]=$slice;
        $units=match($task){
            'calculate_invoice'=>count((array)($args['invoice']['items']??[])),
            'calc.split_summary'=>count((array)($args['slices']??[])),
            'load_page','search_suggestions'=>(int)($args['limit']??($task==='load_page'?25:8)),
            default=>1
        };
        // Native MCP endpoints keep the original action name. Trust only server route markers.
        $viaMcp=$mcp || defined('BILLCRAFT_MCP_ACCOUNTING') || defined('BILLCRAFT_MCP_DATA');
        $data=[self::VERSION,time(),bin2hex(random_bytes(8)),$task,(int)$viaMcp,max(1,min(1000,$units)),
            min(120000,max(.01,round($ms,2))),min(16777216,max(0,$bytes)),min(10000,max(0,$queries)),(int)($status===200&&$ok),$fields,$status,
            array_values(array_intersect(['ok','records','counts','invoice','totals','slices','verifiedTopic','pagination','error'],array_keys($response+(array)($response['result']??[]))))];
        $token=base64_encode(json_encode($data,JSON_THROW_ON_ERROR));
        return $token.'.'.hash_hmac('sha256',$token,$key);
    }
    private static function sample(mixed $token,string $fy): ?array {
        if(!is_string($token)||strlen($token)>640||!($key=self::secret($fy))) return null;
        [$payload,$mac]=array_pad(explode('.',$token,2),2,'');
        if(!hash_equals(hash_hmac('sha256',$payload,$key),$mac)) return null;
        $row=json_decode((string)base64_decode($payload,true),true);
        if(!is_array($row)||count($row)!==13||$row[0]!==self::VERSION||$row[1]>time()||time()-$row[1]>600) return null;
        return $row;
    }
    public static function features(string $task,int $route,int $units): array {
        $x=array_fill(0,7,0);
        $x[array_search($task,self::TASKS,true)]=1;
        return [...$x,$route,log(1+$units)/log(1001),$units>=10?1:0];
    }
    private static function pair(array $row): array {
        [,,,$task,$route,$units,$ms,$bytes,,$ok]=$row;
        return [self::features($task,$route,$units),[log(1+$ms)/log(120001),log(1+$bytes)/log(16777217),(int)($ms>=450),$ok]];
    }
    private static function initial(int $width): array {
        $net=['width'=>$width,'revision'=>0,'w'=>[],'v'=>[]];
        foreach(['w'=>[$width,self::INPUTS],'v'=>[self::OUTPUTS,$width]] as $layer=>[$n,$inputs]){
            for($i=0;$i<$n;$i++){
                $weights=[];
                for($j=0;$j<$inputs;$j++){
                    $u=hexdec(substr(hash('sha256',"$layer/$i/$j"),0,8))/4294967296;
                    $weights[]=(2*$u-1)*sqrt(6/($n+$inputs));
                }
                $net[$layer][]=[...$weights,0];
            }
        }
        return $net;
    }
    private static function layer(array $matrix,array $x,bool $output): array {
        $y=[];
        $bias=count($x);
        if(!$output)$x=array_filter($x); // Keep original feature indices, skip zero inputs.
        foreach($matrix as $weights){
            $z=$weights[$bias];
            foreach($x as $i=>$value) $z+=$weights[$i]*$value;
            $y[]=$output?1/(1+exp(-$z)):tanh($z);
        }
        return $y;
    }
    public static function forward(array $model,array $x): array {
        $h=self::layer($model['w'],$x,false);
        return [$h,self::layer($model['v'],$h,true)];
    }
    // Batch gradient for half squared error with L2 regularization & gradient clipping.
    // Bias is the last column (not decayed).
    public static function train(array $net,array $batch,float $rate): array {
        $next=$net;
        $nBatch=count($batch);
        if($nBatch===0) return $next;
        $decay=0.0001*$rate;
        foreach($batch as $row){
            [$x,$target]=self::pair($row);
            [$h,$y]=self::forward($net,$x);
            $back=array_fill(0,count($h),0);
            foreach($y as $k=>$p){
                $rawDelta=($p-$target[$k])*$p*(1-$p)*$rate/$nBatch;
                $delta=max(-2.0,min(2.0,$rawDelta));
                foreach($h as $j=>$value){
                    $back[$j]+=$delta*$net['v'][$k][$j];
                    $next['v'][$k][$j]-=$delta*$value;
                }
                $next['v'][$k][count($h)]-=$delta;
            }
            foreach($back as $j=>$gradient){
                $delta=max(-2.0,min(2.0,$gradient*(1-$h[$j]*$h[$j])));
                foreach([...$x,1] as $i=>$value) $next['w'][$j][$i]-=$delta*$value;
            }
        }
        foreach($next['v'] as $k=>&$weights){
            $biasIdx=count($weights)-1;
            for($j=0;$j<$biasIdx;$j++) $weights[$j]=max(-7.9,min(7.9,$weights[$j]*(1-$decay)));
        }
        unset($weights);
        foreach($next['w'] as $j=>&$weights){
            $biasIdx=count($weights)-1;
            for($i=0;$i<$biasIdx;$i++) $weights[$i]=max(-7.9,min(7.9,$weights[$i]*(1-$decay)));
        }
        unset($weights);
        return $next;
    }
    private static function score(array $model,array $rows): array {
        $loss=$mae=$correct=$resource=$outcome=0;
        foreach($rows as $row){
            [$x,$target]=self::pair($row);
            [, $y]=self::forward($model,$x);
            foreach($y as $k=>$p) $loss+=($p-$target[$k])**2/4;
            $mae+=abs(expm1($y[0]*log(120001))-$row[6]);
            $resource+=abs(expm1($y[1]*log(16777217))-$row[7]);
            $correct+=(int)(($y[2]>=.5)===(bool)$target[2]);
            $outcome+=($y[3]-$target[3])**2;
        }
        $n=count($rows);
        return ['loss'=>$loss/$n,'maeMs'=>$mae/$n,'bytesMae'=>$resource/$n,'classAccuracy'=>$correct/$n,'outcomeLoss'=>$outcome/$n,'n'=>$n];
    }
    // Intercept correction in logit space avoids slow convergence near zero
    // for small queries. Only training rows enter the correction.
    private static function calibrate(array $net,array $batch): array {
        $errors=[0.,0.];
        $logit=static fn(float $p):float=>log($p/(1-$p));
        foreach($batch as $row){
            [$x,$target]=self::pair($row);
            [, $y]=self::forward($net,$x);
            foreach([0,1] as $k){
                $errors[$k]+=$logit(max(.002,min(.998,$target[$k])))-$logit(max(.002,min(.998,$y[$k])));
            }
        }
        foreach($errors as $k=>$err){
            $b=$net['v'][$k][$net['width']];
            $net['v'][$k][$net['width']]=min(7,max(-7,$b+.45*$err/count($batch)));
        }
        return $net;
    }
    private static function seal(array $model): array {
        unset($model['digest']);
        $model['digest']=hash('sha256',json_encode($model,JSON_THROW_ON_ERROR));
        return $model;
    }
    public static function valid(mixed $model): bool {
        if(!is_array($model)||!isset($model['digest'])||!in_array($model['width']??0,[4,8],true)||
            !is_int($model['revision']??null)||$model['revision']<1) return false;
        foreach(['w'=>[$model['width'],11],'v'=>[4,$model['width']+1]] as $layer=>[$n,$d]){
            if(!is_array($model[$layer]??null)||!array_is_list($model[$layer])||count($model[$layer])!==$n) return false;
            foreach($model[$layer] as $weights){
                if(!is_array($weights)||!array_is_list($weights)||count($weights)!==$d) return false;
                foreach($weights as $value) if(!is_numeric($value)||!is_finite((float)$value)||abs($value)>8) return false;
            }
        }
        return self::seal($model)['digest']===$model['digest'];
    }
    private static function better(array $a,array $b): bool {
        return $a['loss']<$b['loss']*.995 && $a['maeMs']<=$b['maeMs'] &&
            $a['bytesMae']<=$b['bytesMae'] && $a['classAccuracy']>=$b['classAccuracy'] && $a['outcomeLoss']<=$b['outcomeLoss'];
    }
    public static function view(array $s): array {
        if(($s['sourceRevision']??null)!==MindKnowledge::revision()) $s=[];
        $active=self::valid($s['active']??null)?$s['active']:(self::valid($s['previous']??null)?$s['previous']:null);
        return ['version'=>self::VERSION,'sourceRevision'=>MindKnowledge::revision(),'model'=>$active,'cases'=>$s['cases']??[],'graph'=>$s['graph']??[],
            'commandCount'=>count($s['commands']??[]),
            'metrics'=>$s['metrics']??[],'rate'=>$s['rate']??.35,'rollback'=>isset($s['active'])&&$active!==$s['active'],
            'liveRecords'=>$s['liveChanges']['recordSignals']??[],
            'sliceCost'=>$s['sliceCost']??[],'dependencies'=>self::DEPENDENCIES,
            'quality'=>$s['quality']??null,'distillation'=>$s['distillation']??null,'lastExplanation'=>$s['lastExplanation']??null];
    }
    public static function diagnose(array $s): array {
        return SelfDiagnosisEngine::diagnose($s, [], ['sourceRevision'=>MindKnowledge::revision()]);
    }
    // Structural rules only. Never persist transaction values in model memory.
    const WORKSPACE_RULES=[
        'scope'=>['financial_year','record_id'],
        'lookup'=>['table'=>'billcraft_search_lookup','match'=>'prefix','page'=>25,'fetch'=>'record_id'],
        'payments'=>['invoiceKey'=>'inv','fallbackIfEmpty'=>'invoiceId','aggregate'=>'SUM(amount)',
            'cash'=>'method','balance'=>'max(0,total-tds194qAmount-paid-creditImpact)',
            'creditKey'=>'origInvId','verify'=>'locked_invoice','labels'=>['invoiceNo'=>'no','customerName'=>'customer']],
        'moves'=>['productKey'=>'pid','invoiceKey'=>'inv','allocation'=>'FIFO','merge'=>'equal_sale_rate','rejectShortStock'=>true],
        'invoices'=>['items'=>'canonical','lines'=>'alias_if_identical','preserve'=>['rate','gst','qty']],
    ];
    const DEPENDENCIES=[
        'pnl'=>['ledger','purchases','expenses'],'gst'=>['invoices','purchases','taxRules'],
        'stock'=>['invoices','purchases','products','moves'],'receivables'=>['invoices','payments','creditNotes'],
        'payables'=>['purchases','payments'],'tds'=>['payments','taxRules'],
        'counts'=>['registers'],'cards'=>['ledger','registers'],'ledger'=>['invoices','payments'],
        'registers'=>['invoices','purchases','payments','expenses','products']
    ];
    public static function learn(array $s,array $tokens,string $fy,?array &$accepted=null): array {
        if(($s['version']??null)!==self::VERSION || ($s['sourceRevision']??null)!==MindKnowledge::revision()){
            $s=['version'=>self::VERSION,'sourceRevision'=>MindKnowledge::revision(),'registry'=>MindKnowledge::registry(),
                'priorSummary'=>['revision'=>$s['sourceRevision']??null,'samples'=>(int)($s['metrics']['samples']??0)]];
            if(function_exists('bcMicroAiApiBlueprint')){
                require_once __DIR__.'/AgentInventory.php';
                $source=agentInventory();
                $s['inventory']=['sha256'=>$source['sha256'],'actions'=>array_keys($source['actions']),
                    'functions'=>array_keys($source['functionParameters'])];
            }
        }
        $s+=['seen'=>[],'cases'=>[],'graph'=>[],'replay'=>[],'holdout'=>[],'pending'=>[],'rate'=>.35,'metrics'=>[],'serial'=>0];
        $s['dependencies']=self::DEPENDENCIES;
        $s['recent']??=[];
        $m=&$s['metrics'];
        $m+=['samples'=>0,'batches'=>0,'promotions'=>0,'rejected'=>0,'rollbacks'=>0,'errors'=>0,'verified'=>0,
            'serverMs'=>0,'bytes'=>0,'queries'=>0,'calculationMs'=>0,'calculations'=>0,'trainingMs'=>0];
        $active=self::view($s)['model'];
        if(isset($s['active']) && $active!==$s['active']){
            $s['active']=$active; unset($s['previous'],$s['candidate']); $m['rollbacks']++; $m['decision']='integrity rollback';
        }
        $s['seen']=array_filter($s['seen'],fn($at)=>$at>=time()-600);
        $batchRows=[];
        foreach(array_slice($tokens,0,48) as $token){
            $row=self::sample($token,$fy);
            if(!$row || isset($s['seen'][$row[2]]) || count($s['seen'])>=1024) continue;
            $batchRows[]=$row;
            [, $at,$id,$task,$route,$units,$ms,$bytes,$queries,$ok]=$row;
            $s['seen'][$id]=$at;
            if(!isset($s['commands'][$task]) && count($s['commands']??[])>=160) continue;
            $cmd=$s['commands'][$task]??['calls'=>0,'success'=>0,'fields'=>[],'failures'=>[]];
            $cmd['calls']++; $cmd['success']+=$ok;
            $cmd['fields']=array_values(array_unique([...$cmd['fields'],...$row[10]]));
            $cmd['meanMs']=round((($cmd['meanMs']??0)*($cmd['calls']-1)+$ms)/$cmd['calls'],3);
            $cmd['last']=$at;
            if(!$ok) $cmd['failures'][$row[11]]=1+($cmd['failures'][$row[11]]??0);
            $s['commands'][$task]=$cmd;
            if($accepted!==null)$accepted[]=$row;
            if($task==='invoice_inconsistent')$inconsistent=true;
            if($ok && str_starts_with($task,'report.')){
                $key=$row[10][1];
                $counts=$s['patterns'][$key]??[];
                $counts[$task]=1+($counts[$task]??0);
                $s['patterns'][$key]=$counts;
                $s['patterns']=array_slice($s['patterns'],-128,null,true);
            }
            if($ok && $task==='calc.split_summary' && $units===1){
                foreach(array_intersect($row[10],['pnl','gst','stock','receivables','payables','tds','cards']) as $slice){
                    $c=$s['sliceCost'][$slice]??['ms'=>$ms,'n'=>0];
                    $s['sliceCost'][$slice]=['ms'=>round(.8*$c['ms']+.2*$ms,3),'n'=>$c['n']+1];
                }
            }
            if(!in_array($task,self::TASKS,true)) continue;
            $m['samples']++;
            $m['errors']+=1-$ok;
            $m['serverMs']+=$ms; $m['bytes']+=$bytes; $m['queries']+=$queries;
            $s['recent'][]=$ok;
            if(count($s['recent'])>64) array_shift($s['recent']);
            if(count($s['recent'])===64){
                $m['recentSuccess']=array_sum(array_slice($s['recent'],32))/32;
                $m['priorSuccess']=array_sum(array_slice($s['recent'],0,32))/32;
            }
            if($ok && in_array($task,['calculate_invoice','calc.split_summary'],true)){
                $m['calculationMs']+=$ms;
                $m['calculations']++;
            }
            $key=$task.':'.$route.':'.($units>=10?'large':'small');
            $c=$s['cases'][$key]??['n'=>0,'wins'=>0,'ms'=>$ms,'bytes'=>$bytes,'queries'=>$queries];
            $prevMs=(float)$c['ms'];
            $c['n']++; $c['wins']+=$ok;
            foreach(['ms'=>$ms,'bytes'=>$bytes,'queries'=>$queries] as $field=>$v) $c[$field]=round(.8*$c[$field]+.2*$v,3);
            $c['msTrend']=$c['n']<3?'learning':($c['ms']<$prevMs*0.95?'faster':($c['ms']>$prevMs*1.12?'slower':'stable'));
            $c['confidence']=($c['wins']+1)/($c['n']+2);
            $c['at']=$at;
            $s['cases'][$key]=$c;
            if($ok){
                $edge=$task.'>'.($route?'mcp':'api');
                $s['graph'][$edge]=1+($s['graph'][$edge]??0);
                $last=$s['last']??null;
                if($last && $last[0]<$at && $at-$last[0]<=30 && $last[1]!==$task){
                    $flow=$last[1].'~'.$task;
                    $s['graph'][$flow]=1+($s['graph'][$flow]??0);
                }
                $s['last']=[$at,$task];
            }
            // Random server nonce assigns a permanent partition. Never replay a holdout.
            if(hexdec(substr($id,0,4))%5===0) $s['holdout'][]=$row;
            else $s['pending'][]=$row;
        }
        $s['holdout']=array_slice($s['holdout'],-24);
        if($batchRows){
            $qReport=LearningQualityFilter::assessMcpReceipts($batchRows);
            $prevQ=$s['quality']??['evaluated'=>0,'accepted'=>0,'rejected'=>['unverified'=>0,'duplicate'=>0,'outdated'=>0,'contradictory'=>0],'rareSamples'=>0];
            $prevQ['evaluated']+=$qReport['totalInput'];
            $prevQ['accepted']+=count($qReport['accepted']);
            foreach($qReport['rejected'] as $k=>$cnt) $prevQ['rejected'][$k]=($prevQ['rejected'][$k]??0)+$cnt;
            $prevQ['rareSamples']+=count(array_filter($qReport['accepted'],static fn(array $a):bool=>!empty($a['rareBoost'])));
            $s['quality']=$prevQ;
        }
        if(!empty($inconsistent)){
            if(self::valid($s['previous']??null))$s['active']=$s['previous'];
            else unset($s['active']);
            unset($s['previous'],$s['candidate']);
            $s['pending']=$s['replay']=$s['holdout']=[];
            $m['rollbacks']++;$m['decision']='invoice reconciliation rollback';
            $s['lastExplanation']=ExplainableDecision::build([
                'actor'=>'mcp_ai','purpose'=>'Protect model integrity on invoice reconciliation mismatch',
                'supportingEvidence'=>['invoice_inconsistent_receipt_detected'],
                'selectedStrategy'=>'rollback_and_clear_buffers','confidence'=>1.0,
                'policyVersion'=>MindKnowledge::revision(),'actualOutcome'=>'rolled_back'
            ]);
            return $s;
        }
        $s['pending']=array_slice($s['pending'],-96);
        $size=$m['samples']>128?12:6;
        $width=$m['samples']>=256 && memory_get_usage(true)<33554432?8:4;
        $base=$active??self::initial($width);
        $candidate=$s['candidate']??$base;
        if(!self::valid($candidate)) $candidate=$base;
        if($candidate['width']<$width){
            $expanded=self::initial($width);
            foreach($candidate['w'] as $i=>$weights) $expanded['w'][$i]=$weights;
            foreach($candidate['v'] as $i=>$weights){
                $bias=array_pop($weights);
                $expanded['v'][$i]=[...array_pad($weights,$width,0),$bias];
            }
            $candidate=$expanded;
        }
        $trained=false; $started=hrtime(true);
        for($i=0;$i<6 && count($s['pending'])>=$size;$i++){
            $fresh=array_splice($s['pending'],0,$size);
            $batch=$fresh;
            if($s['replay']){
                $n=count($s['replay']);
                for($j=0;$j<min(6,$n);$j++) $batch[]=$s['replay'][($m['batches']*5+$j)%$n];
            }
            $candidate=self::calibrate(self::train($candidate,$batch,$s['rate']),$batch);
            $s['replay']=array_slice([...$s['replay'],...$fresh],-min(72,$size*8));
            $m['batches']++;
            $trained=true;
        }
        if(!$trained) return $s;
        $m['trainingMs']+=round((hrtime(true)-$started)/1e6,4);
        $candidate['revision']=$s['serial']+1;
        $candidate=self::seal($candidate);
        if(!self::valid($candidate)){unset($s['candidate']);return $s;}
        $s['candidate']=$candidate;
        if(count($s['holdout'])<8) return $s;
        $test=$s['holdout']; $s['holdout']=[];
        $before=self::score($base,$test);
        $after=self::score($candidate,$test);
        $m['verified']+=count($test);
        $m['baseline']=$before; $m['candidate']=$after;
        $prior=$s['previous']??null;
        if(self::valid($prior) && self::better(self::score($prior,$test),$before)){
            $s['active']=$prior; unset($s['previous'],$s['candidate']);
            $m['rollbacks']++; $m['decision']='rollback';
        }elseif(self::better($after,$before)){
            if($active) $s['previous']=$active;
            $s['active']=$candidate; $s['serial']++;
            $m['promotions']++; $m['decision']='promoted';
            $s['rate']=min(.65,$s['rate']*1.06);
        }else{
            $m['rejected']++; $m['decision']='shadow';
            $s['rate']=max(.04,$s['rate']*.8);
            if($after['loss']>$before['loss']*1.1) unset($s['candidate']);
        }
        $s['lastExplanation']=ExplainableDecision::build([
            'actor'=>'mcp_ai','purpose'=>'Holdout validation gate for model evolution',
            'supportingEvidence'=>[
                'holdoutN='.count($test),
                'beforeLoss='.round($before['loss'],6),
                'afterLoss='.round($after['loss'],6),
                'beforeMaeMs='.round($before['maeMs'],4),
                'afterMaeMs='.round($after['maeMs'],4),
            ],
            'selectedStrategy'=>$m['decision'],
            'rejectedAlternatives'=>$m['decision']==='promoted'?[['strategy'=>'keep_baseline','reason'=>'candidate improved holdout loss and metrics']]:[['strategy'=>'promote_candidate','reason'=>'candidate did not beat verified baseline across all metrics']],
            'confidence'=>min(1.0,count($test)/24),
            'policyVersion'=>MindKnowledge::revision(),
            'actualOutcome'=>$m['decision'],
        ]);
        if(!empty($s['active']) && ($s['active']['width']??0)===8 && count($s['replay'])>=16){
            $distill=FailureIsolator::runIsolated('training',static fn()=>ModelEvolutionManager::distillDigitalMindSlowStudent($s['active'],$s['replay'],$test));
            if($distill['ok'] && is_array($distill['value']??null)) $s['distillation']=$distill['value'];
        }
        return $s;
    }
}
