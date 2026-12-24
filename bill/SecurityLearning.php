<?php
declare(strict_types=1);
require_once __DIR__.'/SecurityNetwork.php';
require_once __DIR__.'/SecurityReviewVectors.php';
require_once __DIR__.'/DefenceStore.php';
require_once __DIR__.'/AutonomousIntelligence.php';

final class SecurityLearning
{
    private const TABLES=['knowledge','neural_weights','model_checkpoints','training_samples','experience',
        'reasoning','decisions','attack_patterns','behaviour_baselines','defence_strategies','learning_state',
        'feedback','performance','incidents'];

    public static function schema(PDO $db,bool $temporary=false):void
    {
        if($db->inTransaction())throw new LogicException('Schema requires separate connection');
        $kind=$temporary?'TEMPORARY ':'';
        foreach(self::TABLES as $table){
            $db->exec("CREATE {$kind}TABLE IF NOT EXISTS ai_security_$table (
                id VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
                payload MEDIUMBLOB NOT NULL, signature CHAR(64) NOT NULL,
                status VARCHAR(16) NOT NULL, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX queue(status,id)) ENGINE=InnoDB");
        }
    }

    private static function put(PDO $db,string $table,string $id,array $data,string $status='saved'):void
    {
        if(!in_array($table,self::TABLES,true))throw new LogicException();
        $raw=gzdeflate(json_encode($data,JSON_THROW_ON_ERROR),2);
        $mac=DefenceStore::mac("learning/$table/$id/$status",$raw);
        $db->prepare("INSERT INTO ai_security_$table(id,payload,signature,status) VALUES(?,?,?,?)
            ON DUPLICATE KEY UPDATE payload=VALUES(payload),signature=VALUES(signature),status=VALUES(status)")
            ->execute([$id,$raw,$mac,$status]);
    }

    private static function get(PDO $db,string $table,string $id,bool $lock=false):array
    {
        if(!in_array($table,self::TABLES,true))throw new LogicException();
        $q=$db->prepare("SELECT * FROM ai_security_$table WHERE id=?".($lock?' FOR UPDATE':''));
        $q->execute([$id]);
        $r=$q->fetch(PDO::FETCH_ASSOC);
        if(!$r)return [];
        $mac=DefenceStore::mac("learning/$table/$id/".$r['status'],$r['payload']);
        if(!hash_equals($mac,$r['signature']))throw new UnexpectedValueException('Invalid learning signature');
        return json_decode(gzinflate($r['payload'],4194304),true,64,JSON_THROW_ON_ERROR);
    }

    public static function enqueue(PDO $db,int $id,int $event,string $type,string $bucket,int $count,string $label,string $action,string $outcome):void
    {
        if(!$db->inTransaction()||$id<1)throw new LogicException();
        self::put($db,'feedback',sprintf('%020d',$id),compact('id','event','type','bucket','count','label','action','outcome'),'pending');
    }

    private static function package():array
    {
        $s=json_decode(file_get_contents(__DIR__.'/../tools/security-data/seed.json'),true,32,JSON_THROW_ON_ERROR);
        if(!hash_equals(DefenceStore::mac('security-seed',$s['payload']),$s['mac']))throw new UnexpectedValueException();
        $p=json_decode($s['payload'],true,64,JSON_THROW_ON_ERROR);
        if($p['version']!==SecurityNetwork::VERSION||!SecurityNetwork::valid($p['weights']))throw new UnexpectedValueException();
        return $p;
    }

    public static function refreshGraph(PDO $db):void
    {
        $p=self::package();
        if(!hash_equals($p['revision'],hash('sha256',json_encode(DefenceStore::files()))))throw new UnexpectedValueException();
        self::put($db,'knowledge','application',['graph'=>$p['graph'],'revision'=>$p['revision']]);
    }

    public static function stage(PDO $db):void
    {
        if(PHP_SAPI!=='cli')throw new LogicException();
        $p=self::package();
        $db->beginTransaction();
        try{
            $s=self::get($db,'learning_state','current',true);
            if(!$s||$s['steps']||$s['samples']||$s['validation'])throw new LogicException('Preserve live learning');
            $old=self::get($db,'neural_weights','shadow');
            if(!SecurityNetwork::valid($old))throw new UnexpectedValueException();
            if($old!==$p['weights'])self::put($db,'model_checkpoints','previous',$old);
            self::put($db,'neural_weights','shadow',$p['weights']);
            $s['anchors']=$p['replay'];
            $s['revision']=$p['revision'];
            self::put($db,'learning_state','current',$s);
            $db->commit();
        }catch(Throwable $e){
            if($db->inTransaction())$db->rollBack();
            throw $e;
        }
    }

    public static function exportPortablePackage(PDO $db,string $destPath):array
    {
        if(PHP_SAPI!=='cli')throw new LogicException();
        $state=self::get($db,'learning_state','current');
        $shadow=self::get($db,'neural_weights','shadow');
        $champion=self::get($db,'neural_weights','champion');
        $knowledge=self::get($db,'knowledge','application');
        if(!$state||!SecurityNetwork::valid($shadow)||!SecurityNetwork::valid($champion)){
            throw new UnexpectedValueException('Verified trained Security AI state not found in database.');
        }
        $body=[
            'version'=>1,
            'networkVersion'=>SecurityNetwork::VERSION,
            'exportedAt'=>gmdate('c'),
            'revision'=>(string)($knowledge['revision']??$state['revision']??''),
            'weights'=>$shadow,
            'champion'=>$champion,
            'graph'=>$knowledge['graph']??[],
            'replay'=>$state['anchors']??[],
            'state'=>[
                'samples'=>(int)($state['samples']??0),
                'steps'=>(int)($state['steps']??0),
                'rate'=>(float)($state['rate']??0.03),
                'baseline'=>$state['baseline']??[],
                'patterns'=>$state['patterns']??[],
                'rewards'=>$state['rewards']??[],
                'validation'=>$state['validation']??[],
                'memory'=>$state['memory']??[],
                'last'=>(int)($state['last']??0),
            ],
        ];
        $canonical=json_encode($body,JSON_THROW_ON_ERROR);
        $envelope=['payload'=>$canonical,'sha256'=>hash('sha256',$canonical)];
        $dir=dirname($destPath);
        if(!is_dir($dir))mkdir($dir,0755,true);
        $tmp=$destPath.'.tmp.'.bin2hex(random_bytes(4));
        $encoded=json_encode($envelope,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR);
        if(file_put_contents($tmp,$encoded)!==strlen($encoded)||!rename($tmp,$destPath)){
            throw new RuntimeException('Failed to write portable security package.');
        }
        return ['path'=>$destPath,'sha256'=>$envelope['sha256'],'bytes'=>strlen($encoded),'graphEdges'=>count($body['graph']),'replayAnchors'=>count($body['replay'])];
    }

    public static function importPortablePackage(PDO $db,string $packagePath,bool $overwriteExisting=false):array
    {
        if(PHP_SAPI!=='cli')throw new LogicException();
        return self::installPackageCore($db,$packagePath,$overwriteExisting,true);
    }

    private static function installPackageCore(PDO $db,string $packagePath,bool $overwriteExisting,bool $writeSeedFile):array
    {
        if(!is_file($packagePath))throw new RuntimeException('Trained security package not found: '.$packagePath);
        $envelope=json_decode((string)file_get_contents($packagePath),true,16,JSON_THROW_ON_ERROR);
        if(!is_array($envelope)||!is_string($envelope['payload']??null)||!is_string($envelope['sha256']??null)){
            throw new UnexpectedValueException('Invalid portable package format.');
        }
        if(!hash_equals(hash('sha256',$envelope['payload']),$envelope['sha256'])){
            throw new UnexpectedValueException('Portable package SHA-256 integrity mismatch.');
        }
        $pkg=json_decode($envelope['payload'],true,64,JSON_THROW_ON_ERROR);
        if(($pkg['networkVersion']??null)!==SecurityNetwork::VERSION
            ||!SecurityNetwork::valid($pkg['weights']??[])
            ||!SecurityNetwork::valid($pkg['champion']??[])){
            throw new UnexpectedValueException('Portable package weights failed SecurityNetwork validation.');
        }
        $graphRevision=hash('sha256',json_encode(DefenceStore::files()));
        $seedPayload=json_encode([
            'version'=>SecurityNetwork::VERSION,
            'weights'=>$pkg['weights'],
            'replay'=>$pkg['replay']??[],
            'graph'=>$pkg['graph']??[],
            'revision'=>$graphRevision,
            'source'=>'portable_trained_package',
        ],JSON_THROW_ON_ERROR);
        $seedPath=__DIR__.'/../tools/security-data/seed.json';
        if($writeSeedFile && is_writable(dirname($seedPath))){
            $seedBytes=json_encode(['payload'=>$seedPayload,'mac'=>DefenceStore::mac('security-seed',$seedPayload)],JSON_THROW_ON_ERROR);
            $tmpSeed=$seedPath.'.tmp.'.bin2hex(random_bytes(4));
            if(@file_put_contents($tmpSeed,$seedBytes)===strlen($seedBytes))@rename($tmpSeed,$seedPath);
            else @unlink($tmpSeed);
        }

        self::schema($db);
        $db->beginTransaction();
        try{
            $existing=self::get($db,'learning_state','current',true);
            if($existing && !$overwriteExisting && (($existing['samples']??0)>0 || ($existing['steps']??0)>0)){
                throw new LogicException('Target database already has live security learning; pass --force to overwrite.');
            }
            self::put($db,'knowledge','application',['graph'=>$pkg['graph']??[],'revision'=>$graphRevision]);
            self::put($db,'model_checkpoints','seed',$pkg['champion']);
            self::put($db,'neural_weights','champion',$pkg['champion']);
            self::put($db,'neural_weights','shadow',$pkg['weights']);
            $st=$pkg['state']??[];
            $state=[
                'version'=>SecurityNetwork::VERSION,
                'revision'=>$graphRevision,
                'anchors'=>$pkg['replay']??[],
                'samples'=>(int)($st['samples']??0),
                'steps'=>(int)($st['steps']??0),
                'rate'=>(float)($st['rate']??0.03),
                'validation'=>is_array($st['validation']??null)?$st['validation']:[],
                'memory'=>is_array($st['memory']??null)?$st['memory']:[],
                'baseline'=>is_array($st['baseline']??null)?$st['baseline']:[],
                'patterns'=>is_array($st['patterns']??null)?$st['patterns']:[],
                'rewards'=>is_array($st['rewards']??null)?$st['rewards']:[],
                'last'=>(int)($st['last']??0),
                'rejected'=>0,
                'rollbacks'=>0,
            ];
            self::put($db,'learning_state','current',$state);
            foreach($state['baseline'] as $type=>$mean){
                self::put($db,'behaviour_baselines',(string)$type,['mean'=>(float)$mean]);
            }
            foreach($state['patterns'] as $type=>$confirmed){
                self::put($db,'attack_patterns',(string)$type,['confirmed'=>(int)$confirmed]);
            }
            foreach($state['rewards'] as $type=>$rewards){
                self::put($db,'defence_strategies',(string)$type,(array)$rewards);
            }
            $db->commit();
        }catch(Throwable $e){
            if($db->inTransaction())$db->rollBack();
            throw $e;
        }
        return ['installed'=>true,'revision'=>$graphRevision,'samples'=>$state['samples'],'steps'=>$state['steps'],'graphEdges'=>count($pkg['graph']??[])];
    }

    public static function ensureAutoProvisioned(PDO $db):array
    {
        if(getenv('BILLCRAFT_AUTO_PROVISION')==='0')return ['provisioned'=>false,'reason'=>'disabled'];
        if($db->inTransaction())return ['provisioned'=>false,'reason'=>'in_transaction'];
        try{
            $exists=(int)$db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'ai_security_learning_state'")->fetchColumn();
            if($exists>0 && $db->query("SELECT 1 FROM ai_security_learning_state WHERE id='current' LIMIT 1")->fetchColumn()){
                return ['provisioned'=>false,'reason'=>'already_initialized'];
            }
        }catch(Throwable){}
        if(!DefenceStore::bootstrapFirstInstall($db))return ['provisioned'=>false,'reason'=>'defence_store_unavailable'];
        self::schema($db);
        require_once __DIR__.'/TrainingBundle.php';
        if(AiTransferVault::hasSeedFile()){
            $security=TrainingBundle::security();
            $db->beginTransaction();
            try{
                if(!self::get($db,'learning_state','current',true))self::portableMind($db,$security,true,false,true);
                $db->commit();
                return ['provisioned'=>true,'source'=>'pretrained-all-ai.bcai'];
            }catch(Throwable $e){
                if($db->inTransaction())$db->rollBack();
                throw $e;
            }
        }
        $pkgPath=__DIR__.'/../tools/security-data/trained-package.json';
        if(is_file($pkgPath)){
            return self::installPackageCore($db,$pkgPath,false,true)+['source'=>'trained-package'];
        }
        $db->beginTransaction();
        try{
            if(!self::get($db,'learning_state','current',true)){
                $s=self::seed($db);
                self::put($db,'learning_state','current',$s);
            }
            $db->commit();
            return ['provisioned'=>true,'source'=>'seed'];
        }catch(Throwable $e){
            if($db->inTransaction())$db->rollBack();
            throw $e;
        }
    }

    public static function scan(PDO $db,bool $includeBacklog=false):array
    {
        $state=self::get($db,'learning_state','current');
        $net=self::get($db,'neural_weights','shadow');
        if(!$state||!SecurityNetwork::valid($net))throw new UnexpectedValueException();
        $events=$db->query("SELECT id,signal_type,event_count,risk_score,bucket_start FROM billcraft_security_events
            WHERE review_status='pending'
            ORDER BY risk_score DESC,last_seen DESC LIMIT 64")->fetchAll(PDO::FETCH_ASSOC);
        // Revisit a bounded batch of older machine escalations. Never revisit a human label.
        $backlog=[];
        if($includeBacklog && count($events)<32){
            $after=(int)(self::get($db,'reasoning','vector_cursor_v1')['after']??0);
            $backlog=$db->query("SELECT id,signal_type,event_count,risk_score,bucket_start FROM billcraft_security_events
                WHERE id>$after AND review_status='owner_review' AND reviewed_count=0
                  AND signal_type IN ('session_revoked','guardian_challenge','automation_challenge')
                  AND event_count BETWEEN 3 AND 6 AND risk_score<55 ORDER BY id LIMIT 16")->fetchAll(PDO::FETCH_ASSOC);
            foreach($backlog as $row)$events[]=$row+['backlog'=>true];
            if(!$events)return ['scored'=>0,'closed'=>0,'escalated'=>0,'step'=>$state['steps']];
        }
        $vectors=$state['reviewVectors']??SecurityReviewVectors::fit();
        $veto=$db->prepare("SELECT 1 FROM billcraft_security_feedback WHERE signal_type=? AND label='confirmed' LIMIT 1");
        $incident=$db->prepare("SELECT 1 FROM billcraft_security_events WHERE bucket_start=?
            AND (risk_score>=60 OR action_key IN ('existing_access_control','targeted_rate_limit')) LIMIT 1");
        $update=$db->prepare("UPDATE billcraft_security_events SET review_status=?,
            reviewed_count=IF(?='ai_confirmed',event_count,reviewed_count)
            WHERE id=? AND signal_type=? AND event_count=? AND review_status=? AND bucket_start=? AND risk_score=?");
        $scores=[];
        $closed=$escalated=0;
        foreach($events as $e){
            $type=$e['signal_type'];
            $count=(int)$e['event_count'];
            $policy=BillCraftSecurityMind::catalog()[$type]??null;
            $p=$policy?self::predict($net,$state,$type,$count):null;
            $reason=match(true){
                !$policy||max((int)$e['risk_score'],$policy[1])>=65=>'High policy severity',
                in_array($type,['host_probe','mcp_denied','forgot_ip','backup_import','financial_delete'],true)=>'Sensitive access or data change',
                $count>=8=>'Repeated activity in one hour',
                $p['threat']>=.80||$p['risk']>=.75=>'Elevated model score',
                $p['anomaly']>=.8&&$count>=3=>'Unusual activity pattern',
                default=>null
            };
            $matched=false;
            if($reason==='Unusual activity pattern' && (int)$e['risk_score']<55
                && SecurityReviewVectors::routine($vectors,$type,$count,$p)){
                $veto->execute([$type]);
                $incident->execute([$e['bucket_start']]);
                if(!$veto->fetchColumn() && !$incident->fetchColumn()){
                    $matched=true;
                    $reason=null;
                }
            }
            $prior=empty($e['backlog'])?'pending':'owner_review';
            if($prior==='owner_review'){
                if(!$matched)continue;
                $old=self::get($db,'decisions','event-'.$e['id']);
                if(($old['reason']??'')!=='Unusual activity pattern'||($old['count']??0)!==$count
                    ||($old['bucket']??'')!==$e['bucket_start']||($old['type']??'')!==$type)continue;
            }
            $status=$reason===null?'ai_confirmed':'owner_review';
            $reason??=$matched?'Routine session pattern · nearest vector centre':'Routine activity within review limits';
            $evidence=[
                'signal='.$type,
                'count='.$count,
                'riskScore='.(int)$e['risk_score'],
                'policySeverity='.(int)($policy[1]??0),
            ];
            if($p){
                $evidence[]='threat='.round((float)$p['threat'],4);
                $evidence[]='anomaly='.round((float)$p['anomaly'],4);
                $evidence[]='risk='.round((float)$p['risk'],4);
            }
            $explanation=ExplainableDecision::build([
                'actor'=>'security_ai',
                'purpose'=>'Triage pending security event bucket '.$type,
                'supportingEvidence'=>$evidence,
                'selectedStrategy'=>$status,
                'rejectedAlternatives'=>[['strategy'=>$status==='ai_confirmed'?'owner_review':'ai_confirmed','reason'=>$reason]],
                'confidence'=>$p?max((float)$p['threat'],1.0-(float)$p['threat']):null,
                'policyVersion'=>BillCraftSecurityMind::policyVersion(),
                'actualOutcome'=>$status,
            ]);
            $decision=['type'=>$type,'count'=>$count,'bucket'=>$e['bucket_start'],'status'=>$status,'reason'=>$reason,
                'threat'=>$p['threat']??null,'risk'=>$p['risk']??null,'step'=>$state['steps'],'utc'=>gmdate('Y-m-d H:i:s'),
                'explanation'=>$explanation];
            $db->beginTransaction();
            try{
                $update->execute([$status,$status,$e['id'],$type,$count,$prior,$e['bucket_start'],$e['risk_score']]);
                if(!$update->rowCount()){$db->rollBack();continue;}
                self::put($db,'decisions','event-'.$e['id'],$decision);
                $db->commit();
            }catch(Throwable $error){
                if($db->inTransaction())$db->rollBack();
                throw $error;
            }
            $scores[$e['id']]=$decision;
            if($status==='ai_confirmed')$closed++;else $escalated++;
        }
        if($backlog)self::put($db,'reasoning','vector_cursor_v1',['after'=>(int)end($backlog)['id']]);
        $summary=['utc'=>gmdate('Y-m-d H:i:s'),'scored'=>count($scores),'step'=>$state['steps'],'closed'=>$closed,'escalated'=>$escalated];
        self::put($db,'reasoning','app_scan',$summary+['events'=>$scores]);
        return $summary;
    }

    private static function seed(PDO $db):array
    {
        $p=self::package();
        self::put($db,'knowledge','application',['graph'=>$p['graph'],'revision'=>$p['revision']]);
        self::put($db,'model_checkpoints','seed',$p['weights']);
        self::put($db,'neural_weights','champion',$p['weights']);
        self::put($db,'neural_weights','shadow',$p['weights']);
        return ['version'=>$p['version'],'revision'=>$p['revision'],'anchors'=>$p['replay'],'samples'=>0,'steps'=>0,
            'rate'=>.03,'validation'=>[],'memory'=>[],'baseline'=>[],'rewards'=>[],'last'=>0,'rejected'=>0,'rollbacks'=>0];
    }

    private static function predict(array $net,array $state,string $type,int $count):array
    {
        [$component,$severity,,$control]=BillCraftSecurityMind::catalog()[$type];
        $group=match($component){
            'financial-records'=>'financial','workspace-database'=>'workspace','data-export'=>'export',
            'file-upload','backup-integrity','backup-restore'=>'file','mcp-tools','learning'=>'model',
            'session-management','human-verification'=>'session','access-policy'=>'policy',default=>'identity'};
        $relative=$count/max(1,$state['baseline'][$type]??1);
        $chain=in_array($type,['privilege_then_export','settings_then_post','denial_then_sensitive'],true);
        $denied=in_array($control,['existing_access_control','targeted_rate_limit'],true);
        $sensitive=in_array($group,['financial','workspace','export','model'],true);
        $x=SecurityNetwork::features(compact('severity','count','relative','chain','denied','sensitive','group'));
        [, $scores]=SecurityNetwork::forward($net,$x);
        $choices=array_combine(SecurityNetwork::ACTIONS,array_slice($scores,3));
        foreach($state['rewards'][$type]??[] as $action=>[$sum,$n])$choices[$action]*=1+$sum/($n+5);
        arsort($choices);
        $proposal=array_key_first($choices);
        return ['x'=>$x,'threat'=>$scores[0],'anomaly'=>$scores[1],'risk'=>$scores[2],
            'proposal'=>$proposal,'component'=>$component,'relative'=>$relative];
    }

    // Enforcement never reads experimental weights or live feedback rewards.
    public static function criticalRisk(PDO $db,string $type,int $count):bool
    {
        if(!in_array($type,['privilege_then_export','settings_then_post','denial_then_sensitive'],true)||$count<4)return false;
        $net=self::get($db,'neural_weights','champion');
        if(!SecurityNetwork::valid($net))throw new UnexpectedValueException('Invalid security champion');
        $p=self::predict($net,[],$type,min(32,$count));
        return $p['threat']>=.90 && $p['anomaly']>=.95 && $p['risk']>=.75;
    }

    public static function dashboard(PDO $db,array &$events):string
    {
        try{
            $state=self::get($db,'learning_state','current');
            if(!$state)return 'Security network awaiting initialization';
            $net=self::get($db,'neural_weights','shadow');
            if(!SecurityNetwork::valid($net))throw new UnexpectedValueException();
            $assets=[];
            foreach(self::get($db,'knowledge','application')['graph']??[] as $edge){
                if($edge['relation']==='protects')$assets[$edge['from']]=$edge['to'];
            }
            foreach($events as &$e){
                if(in_array($e['review_status'],['owner_review','ai_confirmed'],true)){
                    $decision=self::get($db,'decisions','event-'.$e['id']);
                    if(($decision['count']??0)===(int)$e['event_count']&&$decision['bucket']===$e['bucket_start'])
                        $e['decision_reason']=$decision['reason'];
                }
                if(!$e['review_pending']||!isset(BillCraftSecurityMind::catalog()[$e['signal_type']]))continue;
                $p=self::predict($net,$state,$e['signal_type'],(int)$e['event_count']);
                $asset=$assets[$p['component']]??$p['component'];
                $e['guidance'].=sprintf(' | %s · shadow threat %.2f · anomaly %.2f · risk %.2f · review suggestion %s',
                    $asset,$p['threat'],$p['anomaly'],$p['risk'],$p['proposal']);
            }
            $scan=self::get($db,'reasoning','app_scan');
            $status=$scan?sprintf('Last app scan %s UTC · %d pending events scored · ',$scan['utc'],$scan['scored']):'';
            return $status.sprintf('AI review active · %d vector examples · Guardian and neural checks protect sensitive requests · %d verified training samples · %d held out · %d updates · %d rejected · %d resets',
                ($state['reviewVectors']??SecurityReviewVectors::fit())['examples'],$state['samples'],count($state['validation']),$state['steps'],$state['rejected'],$state['rollbacks']);
        }catch(Throwable){return 'Security network unavailable. Policy checks remain active.';}
    }

    private static function learn(PDO $db,array &$s,array $net,array $r,array &$batch):void
    {
        extract($r,EXTR_SKIP);
        $slot=(string)($id%512);
        $p=self::predict($net,$s,$type,$count);
        $truth=(int)($label==='confirmed');
        $success=in_array($outcome,['contained','recovered'],true);
        $sample=['x'=>$p['x'],'targets'=>[$truth,null,null],'strategy'=>$success?$action:null];
        $holdout=hexdec(substr(DefenceStore::mac('learning-split',"$bucket/$type"),0,4))%5===0;
        self::put($db,'incidents',$slot,$r);
        self::put($db,'reasoning',$slot,['id'=>$id,'prior'=>$p,'step'=>$s['steps']]);
        self::put($db,'decisions',$slot,['id'=>$id,'suggested'=>$p['proposal'],'mode'=>'review_only']);
        self::put($db,'experience',$slot,compact('id','truth','action','outcome','holdout'));
        self::put($db,'training_samples',$slot,compact('id','sample','holdout'));
        if($holdout){
            $s['validation']=array_slice([...$s['validation'],$sample],-64);
            return;
        }
        if(!$truth){
            $s['baseline'][$type]=.9*($s['baseline'][$type]??1)+.1*min(64,$count);
            self::put($db,'behaviour_baselines',$type,['mean'=>$s['baseline'][$type]]);
        }else{
            $s['patterns'][$type]=1+($s['patterns'][$type]??0);
            self::put($db,'attack_patterns',$type,['confirmed'=>$s['patterns'][$type]]);
        }
        if($outcome!=='unknown'){
            [$sum,$n]=$s['rewards'][$type][$action]??[0,0];
            $s['rewards'][$type][$action]=[$sum+($success?1:-1),$n+1];
            self::put($db,'defence_strategies',$type,$s['rewards'][$type]);
        }
        $batch[]=$sample;
        $s['samples']++;
    }

    public static function stateDiagnostics(PDO $db):array
    {
        return FailureIsolator::runIsolated('security_ai',static function()use($db):array{
            $state=self::get($db,'learning_state','current');
            $shadow=self::get($db,'neural_weights','shadow');
            $champion=self::get($db,'neural_weights','champion');
            return SelfDiagnosisEngine::diagnose([],['shadow'=>$shadow,'champion'=>$champion,'drift'=>!empty($state['rollbacks'])],['defenceStoreOnline'=>true]);
        },['status'=>'degraded','issues'=>[]])['value'];
    }

    // CLI migration carries model state only. Never transfer runtime keys, holds,
    // login sessions or review IDs from another portal's identity namespace.
    public static function portableMind(PDO $db,?array $restore=null,bool $allowWeb=false,bool $overwriteExisting=false,bool $firstInstall=false):array
    {
        if(!$allowWeb && PHP_SAPI!=='cli')throw new LogicException();
        $keys=['learning_state'=>['current','schedule'],'neural_weights'=>['champion','shadow'],
            'knowledge'=>['application'],'model_checkpoints'=>['seed','previous']];
        $data=[];
        foreach($keys as $table=>$ids)foreach($ids as $id){
            $value=$restore===null?self::get($db,$table,$id):($restore[$table][$id]??[]);
            if($value)$data[$table][$id]=$value;
        }
        $data['learning_state']['current']['reviewVectors']??=SecurityReviewVectors::fit();
        if(($data['learning_state']['current']['version']??null)!==SecurityNetwork::VERSION)
            throw new UnexpectedValueException('Security network version mismatch');
        foreach(['champion','shadow'] as $id)if(!SecurityNetwork::valid($data['neural_weights'][$id]??null))
            throw new UnexpectedValueException('Invalid security network');
        if($restore!==null){
            if(!$db->inTransaction())throw new LogicException('Transaction required');
            $staleSignature=false;
            try{
                $old=self::get($db,'learning_state','current',true);
            }catch(UnexpectedValueException|RuntimeException $e){
                if(!$overwriteExisting)throw $e;
                $old=[];
                $staleSignature=true;
            }
            // Reviews can arrive before first provisioning. Keep queued rows and start at cursor zero.
            $pendingOnly=$firstInstall && !$old
                && !$db->query("SELECT 1 FROM ai_security_neural_weights LIMIT 1")->fetchColumn()
                && !$db->query("SELECT 1 FROM ai_security_model_checkpoints LIMIT 1")->fetchColumn()
                && !$db->query("SELECT 1 FROM ai_security_feedback WHERE status<>'pending' LIMIT 1")->fetchColumn();
            $hasLive=!empty($old['samples'])||!empty($old['steps'])||!empty($old['validation'])||!empty($old['last'])
                ||(!$pendingOnly && $db->query('SELECT 1 FROM ai_security_feedback LIMIT 1')->fetchColumn());
            if($hasLive && !$overwriteExisting)
                throw new LogicException('Restore requires a fresh portal without live learning');
            $data['learning_state']['current']['last']=$overwriteExisting
                ?(int)$db->query('SELECT COALESCE(MAX(id),0) FROM ai_security_feedback')->fetchColumn()
                :0;
            foreach($data as $table=>$rows)foreach($rows as $id=>$value)self::put($db,$table,$id,$value);
            if($overwriteExisting || $staleSignature){
                foreach(['schedule','cycle'] as $metaId){
                    try{self::get($db,'learning_state',$metaId);}
                    catch(Throwable){
                        if($metaId==='schedule')self::put($db,'learning_state','schedule',['enabled'=>true,'minutes'=>5]);
                        else $db->prepare("DELETE FROM ai_security_learning_state WHERE id=?")->execute([$metaId]);
                    }
                }
            }
        }
        return $data;
    }

    public static function hasValidState(PDO $db):bool
    {
        try{
            $state=self::get($db,'learning_state','current');
            $champion=self::get($db,'neural_weights','champion');
            $shadow=self::get($db,'neural_weights','shadow');
            return is_array($state) && ($state['version']??null)===SecurityNetwork::VERSION
                && SecurityNetwork::valid($champion) && SecurityNetwork::valid($shadow);
        }catch(Throwable){
            return false;
        }
    }

    public static function restoreFromSeedArchive(PDO $db):array
    {
        DefenceStore::ensureForAuthenticatedRestore($db);
        self::schema($db);
        require_once __DIR__.'/TrainingBundle.php';
        require_once __DIR__.'/AiTransferVault.php';
        if(AiTransferVault::hasSeedFile()){
            $security=TrainingBundle::security();
        }else{
            $pkgPath=__DIR__.'/../tools/security-data/trained-package.json';
            if(is_file($pkgPath))return self::installPackageCore($db,$pkgPath,true,false);
            throw new RuntimeException('pretrained-all-ai.bcai could not be found.');
        }
        $db->beginTransaction();
        try{
            self::portableMind($db,$security,true,true);
            $db->commit();
            return ['restored'=>true,'source'=>basename(AiTransferVault::seedPath()),'samples'=>(int)($security['learning_state']['current']['samples']??0)];
        }catch(Throwable $e){
            if($db->inTransaction())$db->rollBack();
            throw $e;
        }
    }

    public const INTERVALS=[5,15,30,60];

    public static function configure(PDO $db,bool $enabled,int $minutes):void
    {
        if(!in_array($minutes,self::INTERVALS,true))throw new InvalidArgumentException('Invalid training interval.');
        self::put($db,'learning_state','schedule',compact('enabled','minutes'));
    }

    public static function schedule(PDO $db):array
    {
        $settings=self::get($db,'learning_state','schedule')?:['enabled'=>true,'minutes'=>5];
        $last=self::get($db,'learning_state','cycle');
        return $settings+['last'=>$last,'due'=>time()>=($last['at']??0)+60*$settings['minutes']];
    }

    public static function cycle(PDO $db,bool $manual=false):array
    {
        $lock='bc-security-'.substr(hash('sha256',(string)$db->query('SELECT DATABASE()')->fetchColumn()),0,32);
        if(!(int)$db->query("SELECT GET_LOCK('$lock',0)")->fetchColumn())return ['status'=>'Already running'];
        try{
            $schedule=self::schedule($db);
            if(!$manual&&!$schedule['enabled'])return ['status'=>'Paused'];
            if(!$manual&&!$schedule['due'])return ['status'=>'Waiting'];
            $locks=$db->query("SELECT SUM(event_count) FROM billcraft_security_events
                WHERE action_key='targeted_rate_limit' AND last_seen>=UTC_TIMESTAMP()-INTERVAL 1 HOUR")->fetchColumn();
            $mode=BillCraftSecurityMind::modeForSignalCount((int)$locks);
            if($mode==='containment')return ['status'=>'Deferred during containment','deferred'=>'containment'];
            $before=self::get($db,'learning_state','current');
            $result=self::tick($db,['securityMode'=>$mode]);
            if(isset($result['deferred']))return ['status'=>'Deferred by resource limits']+$result;
            $added=$result['samples']-($before['samples']??0);
            $status=$result['rollbacks']>($before['rollbacks']??0)?'Checkpoint restored':
                ($added>0?'Training updated':($result['holdout']>count($before['validation']??[])?'Validation updated':'No new training samples'));
            $run=['at'=>time(),'status'=>$status,'added'=>$added]+$result;
            self::put($db,'learning_state','cycle',$run);
            return $run;
        }finally{$db->query("SELECT RELEASE_LOCK('$lock')")->closeCursor();}
    }

    public static function tick(PDO $db,array $context=[]):array
    {
        $start=hrtime(true);
        $threads=$db->query("SHOW GLOBAL STATUS LIKE 'Threads_running'")->fetchColumn(1);
        $budget=AdaptiveResourceBudgeter::allocate([
            'securityMode'=>(string)($context['securityMode']??'normal'),
            'dbThreads'=>(int)($threads?:1),
        ]);
        if(!$budget['securityTraining']['allowed'])return ['deferred'=>true,'reason'=>$budget['securityTraining']['deferReason']];
        $limit=max(10,min(1500,(int)(getenv('BC_SECURITY_MS')?:350)));
        $ram=max(8,(int)(getenv('BC_SECURITY_MB')?:64))*1048576;
        $cpuLimit=max(5,min(1000,(int)(getenv('BC_SECURITY_CPU_MS')?:150)));
        $cpu=static function(){
            if(!function_exists('getrusage'))return hrtime(true)/1e6;
            $usage=getrusage();
            return 1000*($usage['ru_utime.tv_sec']+$usage['ru_stime.tv_sec'])+
                ($usage['ru_utime.tv_usec']+$usage['ru_stime.tv_usec'])/1000;
        };
        $initialCpu=$cpu();
        $busy=static fn()=>memory_get_usage(true)>$ram||(hrtime(true)-$start)>$limit*1000000||$cpu()-$initialCpu>$cpuLimit;
        if(!$threads||$threads>(int)(getenv('BC_SECURITY_THREADS')?:6)||$busy())return ['deferred'=>true];
        $db->beginTransaction();
        try{
            $s=self::get($db,'learning_state','current',true);
            if(!$s){
                if(self::get($db,'model_checkpoints','seed'))throw new UnexpectedValueException();
                $s=self::seed($db);
            }
            $s['reviewVectors']??=SecurityReviewVectors::fit();
            if($s['version']!==SecurityNetwork::VERSION)throw new UnexpectedValueException();
            $champion=self::get($db,'neural_weights','champion');
            if(!SecurityNetwork::valid($champion))throw new UnexpectedValueException();
            try{
                $net=self::get($db,'neural_weights','shadow');
                if(!SecurityNetwork::valid($net))throw new UnexpectedValueException();
            }catch(UnexpectedValueException){
                $net=self::get($db,'model_checkpoints','previous')?:$champion;
                if(!SecurityNetwork::valid($net))throw new UnexpectedValueException();
                $s['rollbacks']++;
                self::put($db,'neural_weights','shadow',$net);
            }
            $rows=$db->query("SELECT q.id,e.bucket_start>=DATE_FORMAT(UTC_TIMESTAMP(),'%Y-%m-%d %H:00:00') open_hour,f.id fid,f.event_id,f.label,f.signal_type,f.reviewed_occurrences,
                f.reviewer_role,e.bucket_start,e.event_count,e.review_status,e.reviewed_count,e.signal_type current_type
                FROM ai_security_feedback q LEFT JOIN billcraft_security_feedback f ON f.id=CAST(q.id AS UNSIGNED)
                LEFT JOIN billcraft_security_events e ON e.id=f.event_id
                WHERE q.status='pending'
                ORDER BY q.id LIMIT 8")->fetchAll(PDO::FETCH_ASSOC);
            $batch=[];
            foreach($rows as $row){
                if($busy()||$row['open_hour'])break;
                $key=$row['id'];
                try{$r=self::get($db,'feedback',$key);}
                catch(UnexpectedValueException){$r=[];}
                if(!$r||$r['id']<=$s['last']||$r['id']!==(int)$row['fid']||$r['event']!==(int)$row['event_id']
                    ||$row['reviewer_role']!=='host-admin'||$row['bucket_start']!==$r['bucket']
                    ||$row['signal_type']!==$r['type']||$row['current_type']!==$r['type']
                    ||$row['label']!==$r['label']||$row['review_status']!==$r['label']
                    ||$r['count']!==(int)$row['event_count']||$r['count']!==(int)$row['reviewed_count']
                    ||$r['count']!==(int)$row['reviewed_occurrences']){
                    $s['rejected']++;
                    $db->prepare("UPDATE ai_security_feedback SET status='rejected' WHERE id=?")->execute([$key]);
                    continue;
                }
                $s['last']=$r['id'];
                self::learn($db,$s,$net,$r,$batch);
                self::put($db,'feedback',$key,$r,'processed');
            }
            if($batch){
                $replay=[$s['anchors'][$s['steps']%count($s['anchors'])]];
                // Rehearse both confirmed incidents and false alarms when available.
                foreach([0,1] as $truth){
                    $pool=array_values(array_filter($s['memory'],static fn($row)=>(int)$row['targets'][0]===$truth));
                    if($pool)$replay[]=$pool[$s['steps']%count($pool)];
                }
                $candidate=SecurityNetwork::train($net,array_merge($batch,$replay),$s['rate']);
                if(!SecurityNetwork::valid($candidate))throw new UnexpectedValueException();
                $s['memory']=array_slice(array_merge($s['memory'],$batch),-32);
                self::put($db,'model_checkpoints','previous',$net);
                self::put($db,'neural_weights','shadow',$candidate);
                $s['steps']++;
            }
            if(isset($key)){
                $old=SecurityNetwork::score($champion,$s['validation']);
                $new=SecurityNetwork::score($candidate??$net,$s['validation']);
                $drift=$new['n']>=12&&$new['loss']>$old['loss']+.02;
                // A lower average loss can still mask newly missed incidents.
                $c=$old['confusion'];
                if($c['tp']+$c['fn']>=8 && $c['tn']+$c['fp']>=8){
                    $drift=$drift||$new['fnr']>$old['fnr']+.10||$new['fpr']>$old['fpr']+.10;
                }
                if($drift){
                    $s['rate']=max(.001,$s['rate']/2);
                    self::put($db,'neural_weights','shadow',$champion);
                    $s['rollbacks']++;
                }
                // Outcomes of human actions cannot establish autonomous containment safety.
                self::put($db,'performance',(string)($s['last']%128),['champion'=>$old,'shadow'=>$new,
                    'drift'=>$drift,'passesOffline'=>SecurityNetwork::improves($new,$old),'containment'=>null,
                    'disruption'=>null,'promoted'=>false,'elapsedMs'=>(hrtime(true)-$start)/1e6]);
            }
            self::put($db,'learning_state','current',$s);
            $db->commit();
            return array_intersect_key($s,array_flip(['samples','steps','rollbacks','rejected','rate']))+['holdout'=>count($s['validation'])];
        }catch(Throwable $e){
            if($db->inTransaction())$db->rollBack();
            throw $e;
        }
    }
}
