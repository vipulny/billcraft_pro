<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'&&!defined('BILLCRAFT_INTERNAL'))exit;

// Owner-only writer. All mutable snapshots share the profile row lock and transaction.
final class LiveMind {
    private static ?WeakMap $ready=null;
    const TABLES=['ai_knowledge','ai_command_memory','ai_calculation_memory','ai_workflow_memory',
        'ai_experience','ai_decisions','ai_training_samples','ai_model_weights','ai_model_checkpoints',
        'ai_learning_state','ai_performance_metrics'];
    const RELATIONS=[
        'customerId'=>'customers','supplierId'=>'suppliers','employeeId'=>'employees',
        'pid'=>'products','productId'=>'products','product_id'=>'products','productID'=>'products',
        'inv'=>'invoices','invoiceId'=>'invoices','origInvId'=>'invoices','paymentId'=>'payments',
        'purchaseId'=>'purchases','loanId'=>'loans','assetId'=>'fixedAssets'
    ];
    const STRUCTURAL_FIELDS=[
        'date','type','category','status','invType','method','items','qty','rate','discount',
        'taxable','gst','cgst','sgst','igst','total','amount','paid','due','balance',
        'customerId','supplierId','employeeId','pid','productId','inv','invoiceId','paymentId',
        'purchaseId','loanId','assetId'
    ];
    private static function limit(string $key,int $default,int $cap):int{
        return max(1,min($cap,(int)(getenv('BILLCRAFT_LEARN_'.$key)?:$default)));
    }
    public static function busy(PDO $db):bool{
        if(memory_get_usage(true)>self::limit('MEMORY_MB',96,512)*1048576)return true;
        if(function_exists('sys_getloadavg') && (sys_getloadavg()[0]??0)>self::limit('LOAD',4,128))return true;
        $status=$db->query("SHOW GLOBAL STATUS LIKE 'Threads_running'")->fetch(PDO::FETCH_NUM);
        return !$status || (int)$status[1]>self::limit('DB_THREADS',6,100);
    }
    public static function schema(PDO $db,bool $fixture=false):void{
        self::$ready??=new WeakMap();
        if(isset(self::$ready[$db]))return;
        if($fixture && PHP_SAPI!=='cli')throw new LogicException('CLI fixtures only');
        if($db->inTransaction())throw new LogicException('DDL must precede learning transaction');
        $kind=$fixture?'TEMPORARY ':'';
        if(!$fixture){
            $q=$db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN ('".implode("','",self::TABLES)."')");
            if((int)$q->fetchColumn()===count(self::TABLES)){self::$ready[$db]=true;return;}
        }
        foreach(self::TABLES as $name)$db->exec("CREATE {$kind}TABLE IF NOT EXISTS $name (
            financial_year VARCHAR(10) NOT NULL, mind_slot VARCHAR(32) NOT NULL,
            mind_payload LONGTEXT NOT NULL, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY(financial_year,mind_slot)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        self::$ready[$db]=true;
    }
    public static function budget(int $start):bool{
        // Wall time bounds single-thread PHP CPU time even on Windows without getrusage.
        return hrtime(true)-$start<min(self::limit('MS',250,2000),self::limit('CPU_MS',250,2000))*1000000 &&
            memory_get_usage(true)<=self::limit('MEMORY_MB',96,512)*1048576;
    }
    private static function relationRefs(array $record):array{
        $refs=[];
        foreach(self::RELATIONS as $field=>$target){
            if($field==='invoiceId' && trim((string)($record['inv']??''))!=='')continue;
            $value=$record[$field]??null;
            if(is_scalar($value)&&trim((string)$value)!=='')
                $refs[]=[$field,$target,trim((string)$value)];
        }
        if(!isset($record['items']) && isset($record['lines']))$record['items']=$record['lines'];
        foreach(['items','entries','payments','allocations','pfPayments'] as $section){
            if(!is_array($record[$section]??null))continue;
            foreach(array_slice($record[$section],0,20) as $row){
                if(!is_array($row))continue;
                foreach(self::RELATIONS as $field=>$target){
                    $value=$row[$field]??null;
                    if(is_scalar($value)&&trim((string)$value)!=='')
                        $refs[]=[$section.'.'.$field,$target,trim((string)$value)];
                }
            }
        }
        return $refs;
    }
    public static function changes(PDO $db,string $fy,array $state):array{
        $n=self::limit('EVENTS',64,256);
        $cursor=(int)($state['cursor']??0);
        $q=$db->prepare("SELECT id,action_type,collection_name,record_id FROM billcraft_audit_trail
            WHERE financial_year=? AND id>? ORDER BY id LIMIT $n");
        $q->execute([$fy,$cursor]);
        $read=0;
        $refs=[];
        $refCount=0;
        $maxRefs=self::limit('RELATIONS',256,1024);
        $excluded=['customers','suppliers','employees','settings','openingBalances','unitBarcodes','metaIndex'];
        $events=$q->fetchAll(PDO::FETCH_ASSOC);
        $records=[];
        $batch=function_exists('loadRecordsByIds');
        if($batch){
            $ids=[];
            foreach($events as $r){
                $name=$r['collection_name'];
                $id=trim((string)$r['record_id']);
                if($id===''||!isset(BILLCRAFT_TABLES[$name])||in_array($name,$excluded,true)
                    ||!in_array(strtoupper($r['action_type']),['INSERT','UPDATE','UPSERT'],true))continue;
                $ids[$name][$id]=true;
            }
            foreach($ids as $name=>$keys){
                foreach(loadRecordsByIds($db,BILLCRAFT_TABLES[$name],$fy,array_keys($keys)) as $record){
                    if(isset($record['id']))$records[$name][$record['id']]=$record;
                }
            }
        }
        foreach($events as $r){
            ++$read;
            $state['cursor']=(int)$r['id'];
            $name=$r['collection_name'];
            if(!isset(BILLCRAFT_TABLES[$name]))continue;
            $op=strtoupper($r['action_type']);
            if($op==='UPSERT')$op='UPDATE';
            if(!in_array($op,['INSERT','UPDATE','DELETE'],true))continue;
            $event=$name.'.'.$op;
            $state['events'][$event]=1+($state['events'][$event]??0);
            if(isset($state['last'])){
                $edge=$state['last'].'>'.$name;
                $state['transitions'][$edge]=1+($state['transitions'][$edge]??0);
            }
            $state['last']=$name;
            $state['recordSignals']['events'][$event]=1+($state['recordSignals']['events'][$event]??0);
            $recordId=trim((string)($r['record_id']??''));
            if($op==='DELETE'||$recordId===''||in_array($name,$excluded,true)||!function_exists('loadRecordById'))continue;
            $record=$batch?($records[$name][$recordId]??null):loadRecordById($db,BILLCRAFT_TABLES[$name],$fy,$recordId);
            if($record===null)continue;
            $profile=&$state['recordSignals']['collections'][$name];
            $profile['records']=1+($profile['records']??0);
            foreach(self::STRUCTURAL_FIELDS as $field){
                if(!array_key_exists($field,$record))continue;
                $profile['fields'][$field]=1+($profile['fields'][$field]??0);
            }
            $items=$record['items']??$record['lines']??null;
            if(is_array($items)){
                $bucket=count($items)===0?'0':(count($items)<=3?'1-3':(count($items)<=10?'4-10':'11+'));
                $profile['itemCountBuckets'][$bucket]=1+($profile['itemCountBuckets'][$bucket]??0);
            }
            unset($profile);
            foreach(self::relationRefs($record) as [$field,$target,$relatedId]){
                if($refCount>=$maxRefs)break;
                $relation=$name.'.'.$field.'>'.$target;
                $state['recordSignals']['relationships'][$relation]['observed']=
                    1+($state['recordSignals']['relationships'][$relation]['observed']??0);
                $refs[$target][$relatedId][$relation]=1+($refs[$target][$relatedId][$relation]??0);
                ++$refCount;
            }
        }
        foreach($refs as $target=>$related){
            $table=quoteColumn(BILLCRAFT_TABLES[$target]);
            foreach(array_chunk(array_keys($related),100) as $ids){
                $marks=implode(',',array_fill(0,count($ids),'?'));
                $check=$db->prepare("SELECT record_id FROM $table WHERE financial_year=? AND record_id IN ($marks)");
                $check->execute(array_merge([$fy],$ids));
                while(($matched=$check->fetchColumn())!==false){
                    foreach($related[(string)$matched]??[] as $relation=>$observed)
                        $state['recordSignals']['relationships'][$relation]['resolved']=
                            $observed+($state['recordSignals']['relationships'][$relation]['resolved']??0);
                }
            }
        }
        $state['more']=$read===$n;
        // Revisions also cover bulk edits with no individual audit event.
        $q=$db->prepare('SELECT table_name,revision FROM billcraft_collection_revision WHERE financial_year=?');
        $q->execute([$fy]);
        $map=array_flip(BILLCRAFT_TABLES);
        foreach($q->fetchAll(PDO::FETCH_KEY_PAIR) as $table=>$rev){
            $name=$map[$table]??null;
            if(!$name || ($state['revisions'][$name]??null)===(int)$rev)continue;
            $state['revisions'][$name]=(int)$rev;
            foreach(DigitalMind::DEPENDENCIES as $report=>$inputs)if(in_array($name,$inputs,true))
                $state['invalidations'][$report]=1+($state['invalidations'][$report]??0);
        }
        return $state;
    }
    public static function persist(PDO $db,string $fy,array $s,array $changes,array $rows,?string $scope=null):void{
        if(!$db->inTransaction())throw new LogicException('Learning transaction required');
        $write=static function($table,$value,$slot='current')use($db,$fy,$scope){
            if ($scope !== null) {
                $db->prepare("INSERT INTO billcraft_admin_ai_snapshots (scope_key,module,mind_slot,mind_payload)
                    VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE mind_payload=VALUES(mind_payload)")
                    ->execute([$scope,$table,$slot,json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);
                return;
            }
            $q=$db->prepare("INSERT INTO $table (financial_year,mind_slot,mind_payload) VALUES(?,?,?)
                ON DUPLICATE KEY UPDATE mind_payload=VALUES(mind_payload)");
            $q->execute([$fy,$slot,json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);
        };
        $revision=MindKnowledge::revision();
        $m=$s['metrics']??[];
        if($rows){
            $batch=[];
            foreach($rows as [$v,$ts,$id,$task,$route,$units,$ms,$bytes,$queries,$ok,$fields,$status,$outputs]){
                $batch[]=['id'=>$id,'at'=>$ts,'task'=>$task,'route'=>$route?'mcp':'api','units'=>$units,
                    'parameters'=>$fields,'responseFields'=>$outputs,'ms'=>$ms,'bytes'=>$bytes,'queries'=>$queries,'expected'=>'ok',
                    'status'=>$status,'success'=>(bool)$ok,'verified'=>'signed_server_outcome',
                    'recovery'=>$ok?'none':($status===429?'backoff':'verify_before_retry'),
                    'partition'=>!in_array($task,DigitalMind::TASKS,true)?'context':(hexdec(substr($id,0,4))%5===0?'validation':'train')];
            }
            $write('ai_experience',['revision'=>$revision,'batch'=>$batch],(string)(($s['batchSlot']??0)%32));
            $write('ai_command_memory',['commands'=>$s['commands'],'patterns'=>$s['patterns']??[]]);
            $write('ai_training_samples',['replay'=>$s['replay'],'pending'=>$s['pending'],'holdout'=>$s['holdout']]);
            $write('ai_performance_metrics',['metrics'=>$m,'routes'=>$s['cases']]);
            $write('ai_decisions',['decision'=>$m['decision']??'pending','verified'=>$m['verified'],'serial'=>$s['serial']]);
            $write('ai_model_weights',['active'=>$s['active']??null,'candidate'=>$s['candidate']??null]);
            $write('ai_model_checkpoints',['revision'=>$revision,'current'=>$s['active']??null,'previous'=>$s['previous']??null]);
        }
        $write('ai_workflow_memory',['successfulEdges'=>$s['graph']??[],'auditSequence'=>$changes['transitions']??[]]);
        $write('ai_calculation_memory',['workspaceRules'=>DigitalMind::WORKSPACE_RULES,'dependencies'=>DigitalMind::DEPENDENCIES,'changes'=>$changes['invalidations']??[],'sliceCost'=>$s['sliceCost']??[]]);
        $write('ai_learning_state',['revision'=>$revision,'changes'=>$changes,'samples'=>$m['samples']??0]);
        $write('ai_knowledge',['revision'=>$revision,'contracts'=>MindKnowledge::CONTRACTS,'source'=>$s['inventory']??[],
            'initial'=>bcMicroAiPretrainedProfile()['trainedOn']??[],
            'liveRecords'=>$changes['recordSignals']??[]]);
    }
}
