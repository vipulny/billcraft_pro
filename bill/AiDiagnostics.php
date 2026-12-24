<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' && !defined('BILLCRAFT_INTERNAL')) exit;

final class AiDiagnostics
{
    public static function strategyKey(string $key):bool
    {
        $pattern='/^(?:read|save|invoice|page\.(?:dashboard|accounting|tally|suppliers|reports|gst|profit|invoices|customers|products|expenses|payments|purchases)|preview\.(?:small|medium)\.(?:local|worker))$/D';
        return preg_match($pattern,$key)===1;
    }

    // Untrusted browser observations can only tune UI scheduling.
    public static function validStrategy(array $model): bool
    {
        if (count($model)!==2 || ($model['v']??null)!==1 || !is_array($model['stats']??null)
            || !$model['stats'] || count($model['stats'])>20) return false;
        foreach ($model['stats'] as $key=>$row) {
            if (!is_string($key) || !self::strategyKey($key) || !is_array($row) || count($row)!==3
                || !is_int($row['n']??null) || $row['n']<1 || $row['n']>1000000
                || !is_int($row['at']??null) || $row['at']<1 || $row['at']>(time()+301)*1000
                || !(is_int($row['ms']??null) || is_float($row['ms']??null))
                || $row['ms']<0 || $row['ms']>60000) return false;
        }
        return true;
    }

    // One bounded status per workspace and FY. A late completion cannot replace a newer run.
    public static function mark(string $fy, string $run, string $state, bool $books): void
    {
        try {
            $db = bcAiStorage();
            if ($db->inTransaction()) return;
            $data = json_encode(['run'=>$run,'state'=>$state,'books'=>$books], JSON_THROW_ON_ERROR);
            $key = bcAiScope($fy);
            if ($state === 'running') {
                $db->prepare("INSERT INTO billcraft_admin_ai_snapshots(scope_key,module,mind_slot,mind_payload)
                    VALUES (?,'diagnostics','batch',?) ON DUPLICATE KEY UPDATE mind_payload=VALUES(mind_payload)")
                    ->execute([$key,$data]);
            } else {
                $db->prepare("UPDATE billcraft_admin_ai_snapshots SET mind_payload=? WHERE scope_key=?
                    AND module='diagnostics' AND mind_slot='batch' AND JSON_UNQUOTE(JSON_EXTRACT(mind_payload,'$.run'))=?")
                    ->execute([$data,$key,$run]);
            }
        } catch (Throwable $e) { error_log('AI batch status unavailable'); }
    }

    // Browser counters are display-only. Never feed them into the signed model.
    public static function workerEpoch(string $fy, mixed $value): void
    {
        if (!is_int($value) || $value < 1 || $value > 2147483647) return;
        try {
            bcAiStorage()->prepare("INSERT INTO billcraft_admin_ai_snapshots(scope_key,module,mind_slot,mind_payload)
                VALUES (?,'diagnostics','epoch',?) ON DUPLICATE KEY UPDATE mind_payload=VALUES(mind_payload),updated_at=CURRENT_TIMESTAMP")
                ->execute([bcAiScope($fy),(string)$value]);
        } catch (Throwable) { error_log('AI epoch status unavailable'); }
    }

    public static function recordHealth(string $fy,int $score): void
    {
        try {
            bcAiStorage()->prepare("INSERT INTO billcraft_admin_ai_snapshots(scope_key,module,mind_slot,mind_payload)
                VALUES (?,'diagnostics','health',?) ON DUPLICATE KEY UPDATE mind_payload=VALUES(mind_payload),updated_at=CURRENT_TIMESTAMP")
                ->execute([bcAiScope($fy),(string)$score]);
        } catch (Throwable) { error_log('AI health snapshot unavailable'); }
    }

    public static function details(PDO $db,string $selected): array
    {
        $tables=$db->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME IN ('billcraft_admin_ai_profiles','billcraft_admin_ai_experience','billcraft_admin_ai_snapshots','billcraft_admin_ai_master','billcraft_workspace_traffic')")
            ->fetchAll(PDO::FETCH_COLUMN);
        $out=['profiles'=>[], 'routes'=>[], 'api'=>0, 'mcp'=>0, 'errors'=>0, 'share'=>null];
        if (in_array('billcraft_admin_ai_master',$tables,true)) {
            require_once __DIR__.'/AiMasterHub.php';
            try { $out['master']=AiMasterHub::savedTraining($db); }
            catch (UnexpectedValueException|JsonException) { $out['masterError']=true; }
        }
        $names=['load_counts'=>'Record counts','search_suggestions'=>'Search','load_record'=>'Record lookup',
            'load_page'=>'Page loading','calculate_invoice'=>'Invoice calculations','db.report'=>'Reports',
            'calc.split_summary'=>'Summaries','writes'=>'Record changes','calculations'=>'Other calculations'];
        // Do not add training samples to live counters: both may describe the same call.
        if (in_array('billcraft_workspace_traffic',$tables,true)) {
            foreach ($db->query('SELECT task,api,mcp,errors,started FROM billcraft_workspace_traffic ORDER BY started,task') as $row) {
                $out['trafficSince'] ??= $row['started'];
                $name=$names[$row['task']]??'Other tasks';
                $out['routes'][$name]??=['api'=>0,'mcp'=>0];
                foreach (['api','mcp'] as $via) {
                    $out['routes'][$name][$via]+=(int)$row[$via];
                    $out[$via]+=(int)$row[$via];
                }
                $out['errors']+=(int)$row['errors'];
            }
        }
        if (!$out['routes'] && in_array('billcraft_admin_ai_experience',$tables,true)) {
            // Count real signed outcomes only. Seed examples and synthetic timings are excluded.
            $rows=$db->query("SELECT task,JSON_UNQUOTE(JSON_EXTRACT(payload_json,'$.route')) AS channel,
                COUNT(*) AS n, SUM(JSON_UNQUOTE(JSON_EXTRACT(payload_json,'$.success')) IN ('false','0')) AS errors
                FROM billcraft_admin_ai_experience WHERE source_kind='live' AND JSON_VALID(payload_json)
                AND JSON_UNQUOTE(JSON_EXTRACT(payload_json,'$.verified'))='signed_server_outcome'
                GROUP BY task,channel");
            foreach ($rows as $row) {
                $via=$row['channel'];
                if (!in_array($via,['api','mcp'],true)) continue;
                $name=$names[$row['task']]??'Other tasks';
                $out['routes'][$name]??=['api'=>0,'mcp'=>0];
                $out['routes'][$name][$via]+=(int)$row['n'];
                $out[$via]+=(int)$row['n'];
                $out['errors']+=(int)$row['errors'];
            }
        }
        $total=$out['api']+$out['mcp'];
        if ($total) $out['share']=round(100*$out['mcp']/$total,1);
        if (!in_array('billcraft_admin_ai_profiles',$tables,true)) return $out;
        $profiles=$db->query('SELECT scope_key,financial_year FROM billcraft_admin_ai_profiles ORDER BY updated_at DESC,scope_key');
        $key=null;
        foreach ($profiles as $row) {
            $id=substr($row['scope_key'],0,16);
            $out['profiles'][]=['id'=>$id,'label'=>'#'.substr($id,0,8).' · '.$row['financial_year']];
            if ($key===null || $id===$selected) {
                $key=$row['scope_key'];
                $out['selected']=$id;
            }
        }
        if ($key===null) return $out;
        $stmt=$db->prepare('SELECT memory_json,capacity_tier,concurrency_limit,experience_count,updated_at
            FROM billcraft_admin_ai_profiles WHERE scope_key=? LIMIT 1');
        $stmt->execute([$key]);
        $row=$stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) return $out;
        $m=json_decode($row['memory_json'],true);
        $out['profile']=[
            'tier'=>(int)$row['capacity_tier'],'lanes'=>(int)$row['concurrency_limit'],
            'xp'=>(int)$row['experience_count'],'updated'=>$row['updated_at'],
            'epoch'=>isset($m['brain']['epochs'])?(int)$m['brain']['epochs']:null,
            'episodes'=>(int)($m['brain']['episodesTrained']??0),'more'=>!empty($m['liveChanges']['more']),
            'worker'=>null,'actions'=>[], 'ready'=>0, 'observed'=>0,'readiness'=>null
        ];
        $p=&$out['profile'];
        if (in_array('billcraft_admin_ai_snapshots',$tables,true)) {
            $stmt=$db->prepare("SELECT mind_slot,mind_payload,updated_at FROM billcraft_admin_ai_snapshots
                WHERE scope_key=? AND module='diagnostics' AND mind_slot IN ('epoch','health')");
            $stmt->execute([$key]);
            while ($worker=$stmt->fetch(PDO::FETCH_ASSOC)) {
                if ($worker['mind_slot']==='health') {
                    $p['health']=(int)$worker['mind_payload'];
                    $p['healthAt']=$worker['updated_at'];
                    continue;
                }
                $p['worker']=(int)$worker['mind_payload'];
                $p['workerAt']=$worker['updated_at'];
            }
        }
        $p['rules']=['supported'=>0,'learning'=>0,'unresolved'=>0,'workflows'=>0];
        $p['workflowRows']=[];
        $p['invoice']=null;
        foreach (['latencyWeights','pagePolicyWeights'] as $field) {
            $weights=$m['brain'][$field]??[];
            $p[$field]=is_array($weights) && count($weights)===4 && count(array_filter($weights,'is_numeric'))===4
                ? array_map(static fn($v)=>round((float)$v,5),array_values($weights)) : [];
        }
        $p['digital']=[
            'commands'=>count((array)($m['mind']['commands']??[])),
            'samples'=>(int)($m['mind']['metrics']['samples']??0),
            'held'=>count((array)($m['mind']['holdout']??[]))
        ];
        $p['history']=[];
        foreach (array_slice((array)($m['learningLog']??[]),0,12) as $event) {
            $note=$event['note']??null;
            if (!is_string($note) || !preg_match('/^(API action |Tuned |Boosted |Expanded |Paused |Scaled capacity |Pretrained BillCraft )/',$note)) continue;
            $p['history'][]=['at'=>substr((string)($event['at']??''),0,19),'note'=>mb_substr($note,0,160)];
        }
        $p['pages']=[];
        foreach (['invoices','customers','products','expenses','payments','suppliers','purchases','employees'] as $collection) {
            $c=$m['collections'][$collection]??[];
            if (empty($c['samples'])) continue;
            $p['pages'][]=['name'=>ucfirst($collection),'samples'=>(int)$c['samples'],
                'ms'=>round((float)($c['emaMs']??0),1),'size'=>(int)($c['optimalPageSize']??0),
                'rows'=>(int)($c['rows']??0),'prefetch'=>(int)($c['prefetchDepth']??0),
                'hits'=>(int)($c['cacheHits']??0)];
        }
        if (in_array('billcraft_admin_ai_snapshots',$tables,true)) {
            $stmt=$db->prepare("SELECT mind_slot,mind_payload FROM billcraft_admin_ai_snapshots
                WHERE scope_key=? AND module='personal_models' AND mind_slot IN ('rules','invoice','strategy')");
            $stmt->execute([$key]);
            foreach ($stmt as $record) {
                $model=json_decode($record['mind_payload'],true,16);
                if (!is_array($model)) continue;
                if ($record['mind_slot']==='strategy') {
                    if (self::validStrategy($model)) $p['timings']=$model['stats'];
                    continue;
                }
                if ($record['mind_slot']==='invoice') {
                    $p['invoice']=['samples'=>(int)($model['n']??0),'checks'=>(int)($model['checks']??0),
                        'errors'=>(int)($model['errors']??0)];
                    continue;
                }
                // Restrict workflow output to operation identifiers. Never emit formulas or parameter values.
                foreach ($model as $entry) {
                    $r=$entry[1]??null;
                    if (!is_array($r)) continue;
                    if (isset($r['paths'])) {
                        ++$p['rules']['workflows'];
                        $id=$entry[0]??'';
                        $path=$r['paths'][0]['path']??'';
                        if (count($p['workflowRows'])<40 && is_string($id) && is_string($path)
                            && preg_match('~^[a-zA-Z][a-zA-Z0-9_.]{0,95}/workflow$~D',$id)
                            && preg_match('~^(?:[A-Za-z_][A-Za-z0-9_.]{0,63})(?: → [A-Za-z_][A-Za-z0-9_.]{0,63}){0,39}$~D',$path)) {
                            $p['workflowRows'][]=[$id,$path,'Workflow',(int)($r['correct']??0).' / '.(int)($r['tested']??0)];
                        }
                        continue;
                    }
                    if (!is_array($r['rules']??null)) continue;
                    $size=count($r['rules']);
                    $stage=$size===1 && ($r['streak']??0)>=5?'supported':($size?'learning':'unresolved');
                    ++$p['rules'][$stage];
                }
            }
        }
        require_once __DIR__.'/micro_ai_api.php';
        $sum=0;
        foreach (bcMicroAiApiBlueprint() as $action=>$definition) {
            $a=$m['apiActions'][$action]??[];
            $calls=max(0,(int)($a['calls']??0));
            $score=max(0,min(100,(int)($a['readinessScore']??0)));
            if ($calls) {
                ++$p['observed'];
                $sum+=$score;
                if ($score>=75) ++$p['ready'];
            }
            $p['actions'][]=['name'=>$action,'tool'=>$definition['mcpTool'],'calls'=>$calls,
                'score'=>$score,'ms'=>round((float)($a['emaMs']??0),1),
                'errors'=>(int)($a['errorCount']??0),'cache'=>(int)($a['cacheHits']??0)];
        }
        if ($p['observed']) $p['readiness']=round($sum/$p['observed'],1);
        return $out;
    }

    // Updated in the same transaction as the learning write. Retain only
    // aggregate counts, never phrases, account data or feature values.
    public static function countNew(PDO $db,string $scope,string $slot,int $added): void
    {
        if ($added<=0) return;
        $db->prepare("INSERT INTO billcraft_admin_ai_snapshots(scope_key,module,mind_slot,mind_payload)
            VALUES (?,'learning_counts',?,JSON_OBJECT('today',CAST(? AS UNSIGNED),'total',CAST(? AS UNSIGNED)))
            ON DUPLICATE KEY UPDATE mind_payload=JSON_OBJECT(
              'today',IF(updated_at>=CURRENT_DATE,JSON_EXTRACT(mind_payload,'$.today'),0)+?,
              'total',JSON_EXTRACT(mind_payload,'$.total')+?), updated_at=NOW()")
            ->execute([$scope,$slot,$added,$added,$added,$added]);
    }

    public static function newEntries(string $slot,string $old,string $new): int
    {
        $keys=static function(string $raw) use ($slot): array {
            $out=[];
            foreach (json_decode($raw,true,16)?:[] as $row) {
                if (!is_array($row)) continue;
                $id=$slot==='rules'?($row[0]??null):($row['key']??null);
                if (!is_string($id) || $id==='') continue;
                $out[$id]=true;
            }
            return $out;
        };
        return count(array_diff_key($keys($new),$keys($old)));
    }

    private static function learning(PDO $db,array $tables): array
    {
        $counts=array_fill_keys(['mcp','security','chat','phrases','digital','micro','rules','invoice','amount','reports'],
            ['today'=>0,'saved'=>0]);
        if (in_array('ai_security_feedback',$tables,true)) {
            $r=$db->query("SELECT COUNT(*) AS n, SUM(updated_at>=CURRENT_DATE) AS recent
                FROM ai_security_feedback WHERE status='processed'")->fetch(PDO::FETCH_ASSOC);
            $counts['security']=['today'=>(int)$r['recent'],'saved'=>(int)$r['n']];
        }
        if (in_array('billcraft_admin_ai_snapshots',$tables,true)) {
            $rows=$db->query("SELECT mind_slot,
                SUM(IF(updated_at>=CURRENT_DATE,JSON_EXTRACT(mind_payload,'$.today'),0)) AS recent,
                SUM(JSON_EXTRACT(mind_payload,'$.total')) AS n FROM billcraft_admin_ai_snapshots
                WHERE module='learning_counts' GROUP BY mind_slot");
            foreach ($rows as $row) {
                $slot=$row['mind_slot'];
                if (!isset($counts[$slot])) continue;
                $counts[$slot]['today']=(int)$row['recent'];
                if ($slot==='micro') $counts[$slot]['saved']=(int)$row['n'];
            }
        }
        return $counts;
    }

    public static function read(PDO $db): array
    {
        $tables = $db->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME IN ('billcraft_admin_ai_experience','billcraft_admin_ai_profiles','billcraft_admin_ai_snapshots','ai_security_feedback','billcraft_chat_review')")
            ->fetchAll(PDO::FETCH_COLUMN);
        require_once __DIR__.'/AiReadiness.php';
        $readiness=new AiReadiness();
        $out = ['byAI'=>self::learning($db,$tables),'seed'=>0,'live'=>0,'profiles'=>0,'pending'=>0,'backlog'=>[],'tasks'=>[],'models'=>[],'batches'=>[],
            'running'=>0,'deferred'=>0,'failed'=>0,'stale'=>0,'checked'=>time()];
        if (in_array('billcraft_admin_ai_experience',$tables,true)) {
            $labels = ['load_counts'=>'Record counts','search_suggestions'=>'Search','load_record'=>'Record lookup',
                'load_page'=>'Page loading','calculate_invoice'=>'Invoice calculations','db.report'=>'Reports',
                'calc.split_summary'=>'Summary calculations'];
            require_once __DIR__.'/DigitalMind.php';
            $rows=$db->query("SELECT task,source_kind,COUNT(*) AS n,MAX(created_at) AS latest,
                SUM(created_at>=CURRENT_DATE) AS recent,
                CASE WHEN source_kind='live' AND JSON_VALID(payload_json)
                     AND JSON_UNQUOTE(JSON_EXTRACT(payload_json,'$.verified'))='signed_server_outcome'
                     THEN JSON_UNQUOTE(JSON_EXTRACT(payload_json,'$.route')) ELSE NULL END AS channel
                FROM billcraft_admin_ai_experience GROUP BY task,source_kind,channel ORDER BY latest DESC");
            foreach ($rows as $row) {
                $n=(int)$row['n'];
                if ($row['source_kind']!=='live') { $out['seed']+=$n; continue; }
                $out['live']+=$n;
                if ($row['channel']==='mcp') {
                    $out['byAI']['mcp']['saved']+=$n;
                    $out['byAI']['mcp']['today']+=(int)$row['recent'];
                }
                if (in_array($row['channel'],['api','mcp'],true) && in_array($row['task'],DigitalMind::TASKS,true)) {
                    $out['byAI']['digital']['saved']+=$n;
                    $out['byAI']['digital']['today']+=(int)$row['recent'];
                }
                $label=$labels[$row['task']]??'Other tasks';
                $out['tasks'][$label]??=['count'=>0,'last'=>$row['latest']];
                $out['tasks'][$label]['count']+=$n;
            }
        }
        if (in_array('billcraft_admin_ai_profiles',$tables,true)) {
            $rows=$db->query("SELECT LEFT(scope_key,8) AS ref, financial_year, updated_at,experience_count,
                IF(JSON_VALID(memory_json),JSON_EXTRACT(memory_json,'$.apiActions'),NULL) AS actions,
                IF(JSON_VALID(memory_json),JSON_EXTRACT(memory_json,'$.mind.active'),NULL) AS active_model,
                IF(JSON_VALID(memory_json),JSON_EXTRACT(memory_json,'$.mind.previous'),NULL) AS previous_model,
                IF(JSON_VALID(memory_json),JSON_UNQUOTE(JSON_EXTRACT(memory_json,'$.mind.sourceRevision')),NULL) AS revision,
                CASE WHEN JSON_VALID(memory_json) THEN JSON_UNQUOTE(JSON_EXTRACT(memory_json,'$.liveChanges.more'))
                    IN ('true','1') ELSE 0 END AS pending
                FROM billcraft_admin_ai_profiles ORDER BY updated_at DESC");
            foreach ($rows as $row) {
                ++$out['profiles'];
                $readiness->profile((int)$row['experience_count'],(array)json_decode($row['actions']??'[]',true),
                    $row['revision'] ? ['sourceRevision'=>$row['revision'],
                        'active'=>json_decode($row['active_model']??'null',true),
                        'previous'=>json_decode($row['previous_model']??'null',true)] : []);
                if (!$row['pending']) continue;
                ++$out['pending'];
                if (count($out['backlog'])<6) $out['backlog'][]=[
                    'profile'=>'#'.$row['ref'].' · '.$row['financial_year'],'last'=>$row['updated_at']];
            }
        }
        if (!in_array('billcraft_admin_ai_snapshots',$tables,true)) return $out+['readiness'=>$readiness->summary()];
        $rows=$db->query("SELECT mind_slot,mind_payload FROM billcraft_admin_ai_snapshots WHERE module='personal_models' AND mind_slot<>'phrases'");
        foreach ($rows as $row) {
            $model=json_decode($row['mind_payload'],true,16);
            if (is_array($model)) $readiness->snapshot($row['mind_slot'],$model);
        }
        $out['readiness']=$readiness->summary();
        if (in_array('billcraft_chat_review',$tables,true)) {
            $chat=$db->query("SELECT COUNT(*) AS saved, SUM(approved_at>=CURRENT_DATE) AS recent,MAX(approved_at) AS latest
                FROM billcraft_chat_review WHERE approved_at IS NOT NULL")->fetch(PDO::FETCH_ASSOC);
            $out['byAI']['chat']=['saved'=>(int)$chat['saved'],'today'=>(int)$chat['recent']];
            $out['models']['Approved meanings']=['count'=>(int)$chat['saved'],'last'=>$chat['latest']];
        }
        require_once __DIR__.'/BrowserLearning.php';
        $workload=BrowserLearning::read($db)['workload']??BrowserLearning::loadSeed();
        $out['models']['Workspace load · synthetic examples']=['count'=>$workload['synthetic'],'last'=>null];
        $out['models']['Workspace load · live updates']=['count'=>$workload['live'],'last'=>null];
        $names=['invoice'=>'Invoice models',
            'rules'=>'Business rules','reports'=>'Report models','amount'=>'Amount models'];
        $rows=$db->query("SELECT mind_slot, MAX(updated_at) AS latest, SUM(updated_at>=CURRENT_DATE AND JSON_VALID(mind_payload)) AS recent, SUM(CASE
            WHEN NOT JSON_VALID(mind_payload) THEN 0
            WHEN mind_slot='rules' THEN JSON_LENGTH(mind_payload)
            ELSE 1 END) AS n FROM billcraft_admin_ai_snapshots
            WHERE module='personal_models' AND mind_slot<>'phrases' GROUP BY mind_slot ORDER BY latest DESC");
        foreach ($rows as $row) {
            $slot=$row['mind_slot'];
            if (isset($names[$row['mind_slot']])) {
                $out['byAI'][$slot]['saved']=(int)$row['n'];
                if (in_array($slot,['reports','invoice','amount'],true)) $out['byAI'][$slot]['today']=(int)$row['recent'];
            }
            if (isset($names[$row['mind_slot']])) $out['models'][$names[$row['mind_slot']]]=[
                'count'=>(int)$row['n'],'last'=>$row['latest']];
        }
        $rows=$db->query("SELECT LEFT(scope_key,8) AS ref,mind_payload,updated_at,TIMESTAMPDIFF(SECOND,updated_at,NOW()) AS age
            FROM billcraft_admin_ai_snapshots WHERE module='diagnostics' AND mind_slot='batch' ORDER BY updated_at DESC");
        foreach ($rows as $row) {
            $status=json_decode($row['mind_payload'],true);
            $state=$status['state']??'';
            if ($state==='running' && (int)$row['age']>120) $state='stale';
            if (in_array($state,['running','deferred','failed','stale'],true)) ++$out[$state];
            elseif ($state!=='saved') continue;
            if (count($out['batches'])<6) $out['batches'][]=[
                'job'=>'#'.$row['ref'].' · '.(!empty($status['books'])?'Books + activity':'Activity learning'),
                'state'=>$state,'last'=>$row['updated_at']];
        }
        return $out;
    }
}
