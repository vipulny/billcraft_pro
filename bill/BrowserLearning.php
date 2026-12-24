<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli' && !defined('BILLCRAFT_INTERNAL'))exit;
require_once __DIR__.'/AiDiagnostics.php';

// The shared row contains bounded scheduling estimates and fixed candidate IDs. A browser cannot
// publish formulas, authorization decisions, histories or raw model snapshots.
final class BrowserLearning
{
    private const FORMULAS=[
        'preview_employee_pf.contribution'=>'salary × rate / 100',
        'preview_tds.gross'=>'taxable + GST',
        'preview_tds.netPayable'=>'gross - withholding',
    ];
    private const LINES=['net'=>'qty - ret','taxable'=>'(qty - ret) × rate × (1 - disc/100)',
        'tax'=>'base × GST/100','total'=>'base + GST'];

    private static function formulas():array
    {
        $rules=self::FORMULAS;
        foreach(['local','inter'] as $zone)foreach(self::LINES as $field=>$rule)
            $rules["calculate_invoice.input.$zone.$field"]=$rule;
        return $rules;
    }

    // Reconstruct candidates from server constants. Never transfer amounts,
    // learned matrices, arbitrary field names, readiness or verification counts.
    public static function candidates(string $slot,array $model):array
    {
        $out=[];
        $known=self::formulas();
        if($slot==='rules'){
            foreach($model as $pair){
                $id=$pair[0]??null;
                $r=$pair[1]??null;
                if(is_string($id) && isset($known[$id]) && ($r['rules']??[])===[$known[$id]]
                    && is_int($r['streak']??null) && $r['streak']>=5)$out[$id]=1;
            }
        }elseif($slot==='amount'){
            foreach(['preview_employee_pf.contribution'=>14,'preview_tds.gross'=>8,'preview_tds.netPayable'=>6] as $id=>$choice){
                $r=$model[$id]??null;
                if(($r['choice']??null)===$choice && is_int($r['streak']??null) && $r['streak']>=24)$out[$id]=1;
            }
        }elseif($slot==='invoice' && is_int($model['streak']??null) && $model['streak']>=24){
            foreach([[1,-1],[1,-1],[0,1],[1,1]] as $i=>[$a,$b]){
                $row=$model['rows'][$i]??null;
                if(!is_array($row)||!array_is_list($row)||count($row)!==5)return [];
                foreach($row as $v)if(!is_numeric($v)||abs((float)$v)>1e8)return [];
                [$aa,$ab,$bb,$ay,$by]=$row;
                $d=$aa*$bb-$ab*$ab;
                if($d<=1e-6 || abs(($ay*$bb-$by*$ab)/$d-$a)>.002 || abs(($by*$aa-$ay*$ab)/$d-$b)>.002)return [];
            }
            foreach(array_diff_key($known,self::FORMULAS) as $id=>$rule)$out[$id]=1;
        }
        return $out;
    }

    public static function hints(array $data):array
    {
        return array_intersect_key(self::formulas(),$data['candidates']??[]);
    }

    private const REPORT='/\A(?:cards|counts|pnl|gst|stock|receivables|payables|tds)(?:,(?:cards|counts|pnl|gst|stock|receivables|payables|tds)){0,7}\z/';
    private const ROW="scope_key='global' AND module='browser_learning' AND mind_slot='schedule'";

    public static function ensure(PDO $db):void
    {
        $db->exec("CREATE TABLE IF NOT EXISTS billcraft_admin_ai_snapshots (
            scope_key CHAR(64) NOT NULL, module VARCHAR(48) NOT NULL, mind_slot VARCHAR(32) NOT NULL,
            mind_payload LONGTEXT NOT NULL, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY(scope_key,module,mind_slot)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    private static function validKey(string $slot,string $key):bool
    {
        if($slot==='reports')return preg_match(self::REPORT,$key)===1;
        return $slot==='strategy' && AiDiagnostics::strategyKey($key);
    }

    private static function validLoadModel(mixed $model):bool
    {
        if(!is_array($model) || ($model['v']??null)!==1 || !is_array($model['weights']??null)
            || array_keys($model['weights'])!==[0,1,2,3] || count($model)!==4)return false;
        foreach(['synthetic','live'] as $key)
            if(!is_int($model[$key]??null)||$model[$key]<0||$model[$key]>1000000000)return false;
        foreach($model['weights'] as $w)
            if((!is_int($w)&&!is_float($w))||!is_finite($w)||abs($w)>12)return false;
        return true;
    }

    public static function loadSeed():array
    {
        static $seed;
        if(isset($seed))return $seed;
        $file=__DIR__.'/workspace-load.json';
        if(is_readable($file)){
            $model=json_decode(file_get_contents($file),true,8,JSON_THROW_ON_ERROR);
        }else{
            require_once __DIR__.'/TrainingBundle.php';
            $model=TrainingBundle::workload();
        }
        if(!self::validLoadModel($model))throw new RuntimeException('Invalid workload seed');
        return $seed=$model;
    }

    // Predict the next slow read from the prior accepted snapshot of the same account.
    // Only the bounded gradient is retained. Never accept weights from browser requests.
    private static function learnLoad(array $model,string $old,int $next):array
    {
        $stats=json_decode($old,true,16)['stats']??[];
        $cutoff=time()*1000-604800000;
        if(($stats['read']['at']??0)<$cutoff || ($stats['read']['n']??0)<3)return $model;
        $read=(float)$stats['read']['ms'];
        $save=($stats['save']['at']??0)>=$cutoff ? (float)$stats['save']['ms'] : $read;
        $page=$read;
        $latest=$cutoff;
        foreach($stats as $key=>$row){
            if(str_starts_with((string)$key,'page.') && $row['at']>=$latest){
                $latest=$row['at'];
                $page=(float)$row['ms'];
            }
        }
        $x=[1,min(1,$read/1000),min(1,$save/1000),min(1,$page/1000)];
        $score=0;
        foreach($x as $i=>$value)$score+=$model['weights'][$i]*$value;
        $error=(int)($next>=550)-1/(1+exp(-$score));
        $seed=self::loadSeed();
        foreach($x as $i=>$value){
            $base=$seed['weights'][$i];
            $model['weights'][$i]=round(max($base-.65,min($base+.65,$model['weights'][$i]+.012*$error*$value)),6);
        }
        $model['live']=min(1000000000,$model['live']+1);
        return $model;
    }

    private static function clean(array $input):array
    {
        $out=[];
        if(self::validLoadModel($input['workload']??null))$out['workload']=$input['workload'];
        foreach(['strategy','reports'] as $slot){
            foreach(array_slice((array)($input[$slot]??[]),0,32,true) as $key=>$ms){
                if(is_string($key) && is_int($ms) && $ms>=1 && $ms<=3000 && self::validKey($slot,$key))
                    $out[$slot][$key]=$ms;
            }
        }
        foreach(self::formulas() as $id=>$rule)if(($input['candidates'][$id]??null)===1)$out['candidates'][$id]=1;
        return $out;
    }

    public static function read(PDO $db,bool $lock=false):array
    {
        $raw=$db->query('SELECT mind_payload FROM billcraft_admin_ai_snapshots WHERE '.self::ROW.($lock?' FOR UPDATE':''))->fetchColumn();
        return $raw ? self::clean(json_decode($raw,true,8,JSON_THROW_ON_ERROR)) : [];
    }

    // Only changed, recent measurements from accepted personal snapshots are eligible.
    public static function samples(string $slot,array $model,string $old):array
    {
        if(!in_array($slot,['strategy','reports'],true))return [];
        $key=$slot==='strategy'?'stats':'memory';
        $previous=json_decode($old,true,16)[$key]??[];
        $out=[];
        foreach(array_slice((array)($model[$key]??[]),0,32,true) as $id=>$row){
            if(!is_string($id)||!is_array($row)||!self::validKey($slot,$id))continue;
            $ms=$row['ms']??null;
            if((!is_int($ms)&&!is_float($ms))||$ms<=0||$ms>300000||!is_int($row['at']??null)
                ||$row['at']<time()*1000-604800000||$row['at']>time()*1000+300000
                ||$row['at']<=($previous[$id]['at']??0))continue;
            if($slot==='strategy' ? ($row['n']??0)<3 :
                (!is_numeric($row['confidence']??null)||$row['confidence']<.6||$row['confidence']>1))continue;
            $out[$id]=max(1,min(3000,(int)round($ms)));
        }
        return $out;
    }

    // Under pressure take a sample instead of serializing every user's save on one global row.
    public static function contribute(PDO $db,array $samples,string $old):void
    {
        $lock=null;
        try {
            $load=$GLOBALS['bc_request_load']??'unknown';
            if($load==='busy'||$load==='saturated'){
                $lock=$db->query("SELECT IF(GET_LOCK(CONCAT('bc-load-',MD5(DATABASE())),0)=1,1,0)")->fetchColumn();
                if(!$lock)return;
            }
            $db->beginTransaction();
            self::merge($db,$samples,false,$old);
            $db->commit();
        } catch(Throwable $e) {
            if($db->inTransaction())$db->rollBack();
            error_log('Shared workload sample skipped: '.get_class($e));
        } finally {
            if($lock){
                try{$db->query("SELECT RELEASE_LOCK(CONCAT('bc-load-',MD5(DATABASE())))")->fetchColumn();}
                catch(Throwable $e){error_log('Workload lock release failed');}
            }
        }
    }

    public static function merge(PDO $db,array $incoming,bool $restore=false,string $oldStrategy=''):void
    {
        $incoming=self::clean($incoming);
        if(!$incoming)return;
        if(!$db->inTransaction())throw new LogicException('Shared learning requires a transaction');
        $db->exec("INSERT IGNORE INTO billcraft_admin_ai_snapshots(scope_key,module,mind_slot,mind_payload)
            VALUES('global','browser_learning','schedule','{}')");
        $data=self::read($db,true);
        $before=$data;
        if($restore && isset($incoming['workload']) && (!isset($data['workload']) ||
            $incoming['workload']['live']>$data['workload']['live']))$data['workload']=$incoming['workload'];
        unset($incoming['workload']);
        if(!$restore && isset($incoming['strategy']['read']) && $oldStrategy!==''){
            $data['workload']=self::learnLoad($data['workload']??self::loadSeed(),$oldStrategy,$incoming['strategy']['read']);
        }
        foreach($incoming as $slot=>$rows)foreach($rows as $key=>$ms){
            $prior=$data[$slot][$key]??null;
            if(($restore && $prior!==null) || $prior===$ms)continue;
            // One accepted contribution has bounded influence regardless of its claimed sample count.
            if($prior!==null)$ms=(int)round(.8*$prior+.2*max($prior/2,min($prior*2,$ms)));
            unset($data[$slot][$key]);
            $data[$slot][$key]=$ms;
            $data[$slot]=array_slice($data[$slot],-32,null,true);
        }
        if($data===$before)return;
        $db->prepare('UPDATE billcraft_admin_ai_snapshots SET mind_payload=? WHERE '.self::ROW)
            ->execute([json_encode($data,JSON_THROW_ON_ERROR)]);
    }

    // Only validated numeric weights leave the master. No training rows, command history or user identifiers.
    public static function publish(PDO $db,array $row,bool $initial=false):array
    {
        $memory=json_decode($row['memory_json'],true,512,JSON_THROW_ON_ERROR);
        $out=[];
        $brain=$memory['brain']??[];
        foreach(['latencyWeights','pagePolicyWeights'] as $key){
            $w=$brain[$key]??null;
            if(!is_array($w)||!array_is_list($w)||count($w)!==4)break;
            foreach($w as $v)if((!is_float($v)&&!is_int($v))||!is_finite($v)||abs($v)>3)break 2;
            $out['brain'][$key]=$w;
        }
        if(count($out['brain']??[])===2){
            foreach(['epochs','episodesTrained'] as $key)$out['brain'][$key]=max(0,(int)($brain[$key]??0));
        }else unset($out['brain']);
        $model=$memory['mind']['active']??null;
        if(DigitalMind::valid($model)){
            $out['digitalMind']=array_intersect_key($model,array_flip(['width','revision','w','v','digest']));
        }
        $assignment=$initial?'mind_payload=mind_payload':'mind_payload=VALUES(mind_payload)';
        $db->prepare("INSERT INTO billcraft_admin_ai_snapshots(scope_key,module,mind_slot,mind_payload)
            VALUES('global','browser_learning','published',?) ON DUPLICATE KEY UPDATE $assignment")
            ->execute([json_encode($out,JSON_THROW_ON_ERROR)]);
        return $out;
    }

    public static function profile(PDO $db):array
    {
        $raw=$db->query("SELECT mind_payload FROM billcraft_admin_ai_snapshots
            WHERE scope_key='global' AND module='browser_learning' AND mind_slot='published'")->fetchColumn();
        if($raw!==false)return json_decode($raw,true,32,JSON_THROW_ON_ERROR);
        // Upgrade installations that extracted their seed before this cache existed.
        require_once __DIR__.'/AiMasterHub.php';
        $master=AiMasterHub::profile($db);
        return $master ? self::publish($db,$master,true) : [];
    }
}
