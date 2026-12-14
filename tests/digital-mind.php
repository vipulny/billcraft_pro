<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli') exit;
require_once __DIR__.'/../bill/micro_ai_api.php';
function checkMind(bool $condition,string $message):void{if(!$condition) throw new RuntimeException($message);}
$_SESSION=['bc_mind_key'=>bin2hex(random_bytes(32)),'billcraft_mysql_database'=>'fixture'];
$fy='FY 2026-27';
function receipts(string $fy,int $n=30): array{
    $batch=[];
    for($j=0;$j<$n;$j++){
        $req=$j%2?['action'=>'load_counts']:['action'=>'mcp_call','tool'=>'calc.split_summary','args'=>['slices'=>['counts']]];
        // Fix the train/test proportions in this fixture, without changing production partitioning.
        do {
            $token=DigitalMind::receipt($req,$fy,200,true,$j%2?120:30,256,2);
            $id=json_decode(base64_decode(explode('.',$token)[0]),true)[2];
        } while ((hexdec(substr($id,0,4))%5===0)!==($j>=24));
        $batch[]=$token;
    }
    return $batch;
}
$batch=receipts($fy);
$first=$batch[0];
$s=DigitalMind::learn([],[$first,$first,$first.'invalid'],$fy);
checkMind($s['metrics']['samples']===1,'Duplicate or invalid receipt accepted');
checkMind(DigitalMind::learn([],[$first],'FY 2025-26')['metrics']['samples']===0,'Year isolation failed');
$_SESSION['billcraft_account_email']='other';
checkMind(DigitalMind::learn([],[$first],$fy)['metrics']['samples']===0,'Account isolation failed');
unset($_SESSION['billcraft_account_email']);
checkMind(DigitalMind::receipt(['action'=>'load_record'],$fy,403,false,1,100,0)===null,'Access denial trained');
$failure=DigitalMind::receipt(['action'=>'load_record'],$fy,503,false,1200,100,0);
$negative=DigitalMind::learn([],[$failure],$fy);
checkMind($negative['metrics']['errors']===1 && !$negative['graph'],'Failure promoted to verified edge');
checkMind(!DigitalMind::view($s)['model'],'Premature activation');
checkMind(DigitalMind::receipt(['action'=>'save_invoice'],$fy,200,true,1,100,1)===null,'Mutation sampled');
$write=DigitalMind::receipt(['action'=>'save_invoice','draftId'=>'fake','invoice'=>['customer'=>'private']],$fy,200,true,1,100,1);
$log=DigitalMind::learn([],[$write],$fy);
checkMind($log['commands']['save_invoice']['calls']===1 && $log['metrics']['samples']===0 && !$log['replay'] && !str_contains(json_encode($log),'"private"'),'Command privacy or gradient isolation failed');
$diagnostic=DigitalMind::receipt(['action'=>'mcp_call','tool'=>'queue.status','args'=>[]],$fy,200,true,8,64,1,['result'=>['delta'=>[]]]);
$context=DigitalMind::learn([],[$diagnostic],$fy);
checkMind($context['commands']['queue.status']['calls']===1&&$context['metrics']['samples']===0,'Contracted MCP operation was not learned as context');
$log['liveChanges']['recordSignals']=['events'=>['invoices.INSERT'=>1]];
$log['sourceRevision']='obsolete';
checkMind(DigitalMind::view($log)['commandCount']===0&&DigitalMind::view($log)['liveRecords']===[],'Obsolete knowledge reused');
for($i=0;$i<22;$i++) $s=DigitalMind::learn($s,receipts($fy),$fy);
$m=$s['metrics'];
checkMind($m['promotions']>=2 && $m['verified']>=8,'No verified checkpoints');
checkMind($m['promotions']+$m['rejected']+$m['rollbacks']<=intdiv($m['verified'],8),'Validation reuse');
checkMind(count($s['replay'])<=72&&count($s['holdout'])<=24,'Unbounded memory');
checkMind(count(array_intersect(array_column($s['holdout'],2),array_column($s['replay'],2)))===0,'Replay leakage');
checkMind(DigitalMind::valid(json_decode(json_encode($s['active']),true)),'Digest failed after JSON reload');
$bad=$s;
$bad['active']['v'][0][1]+=1;
checkMind(DigitalMind::view($bad)['model']===$s['previous'],'Corrupted weights served');
$bad=DigitalMind::learn($bad,[],$fy);
checkMind($bad['metrics']['rollbacks']>$m['rollbacks'],'Rollback missing');
if(in_array('--mysql',$argv,true)){
    // Temporary table shadows any existing name, only for this connection.
    $pdo=new PDO('mysql:host=127.0.0.1;dbname=test;charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("CREATE TEMPORARY TABLE billcraft_micro_ai_memory (
        financial_year VARCHAR(10),scope_key VARCHAR(64),experience_count BIGINT,capacity_tier INT,
        concurrency_limit INT,chunk_budget_ms INT,prefetch_depth INT,memory_json LONGTEXT,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY(financial_year,scope_key)) ENGINE=InnoDB");
    $GLOBALS['bc_micro_ai_schema_ready'][spl_object_id($pdo)]=true;
    for($i=0;$i<8;$i++) $profile=bcMicroAiRecordLearning($pdo,$fy,[],['products'=>1],null,false,receipts($fy));
    $read=bcMicroAiLoadProfile($pdo,$fy,['products'=>1]);
    checkMind($read['digitalMind']['metrics']['samples']===240 && !empty($read['digitalMind']['model']),'DB persistence failed');
    checkMind($profile['digitalMind']===$read['digitalMind'],'Reload mismatch');
    checkMind(empty(bcMicroAiLoadProfile($pdo,'FY 2025-26')['digitalMind']['model']),'Cross-book leak');
    echo "Temporary MySQL table passed\n";
    $pdo->exec('CREATE TEMPORARY TABLE billcraft_delta_state (financial_year VARCHAR(10) PRIMARY KEY, revision BIGINT) ENGINE=InnoDB');
    $pdo->prepare('INSERT INTO billcraft_delta_state VALUES (?, 12)')->execute([$fy]);
    $pdo->beginTransaction();
    MindKnowledge::guardRecovery($pdo,$fy,12,false);
    foreach([[$fy,11,false],[$fy,12,true],['FY 2025-26',12,false]] as $args){
        try {MindKnowledge::guardRecovery($pdo,...$args);throw new RuntimeException('Unsafe replay allowed');}
        catch(InvalidArgumentException){}
    }
    $pdo->rollBack();
    echo "Recovery transaction checks passed\n";
}
if(in_array('--fixture',$argv,true)){
    $model=$s['active'];
    $x=DigitalMind::features('load_counts',0,1);
    $row=[1,time(),'1000000000000001','load_counts',0,1,120,1024,2,1];
    echo json_encode(['profile'=>DigitalMind::view($s),'x'=>$x,'out'=>DigitalMind::forward($model,$x)[1],
        'after'=>DigitalMind::train($model,[$row],.2),'y'=>[log(121)/log(120001),log(1025)/log(16777217),0,1]]);
    return;
}
echo "Digital Mind checks passed\n";
