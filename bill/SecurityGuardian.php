<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'&&!defined('BILLCRAFT_INTERNAL'))exit;
require_once __DIR__.'/DefenceStore.php';

final class SecurityGuardian
{
    const OWNER_TOOLS=['learn.record','learn.sample','optimize.auto_heal','calc.recalc_micro_slice'];
    const OWNER=['export_backup','export_sqlite_backup','import_backup','import_sqlite_backup','delete_database',
        'client_save','client_delete','client_set_active','client_set_hours','save_app_settings','save_msme_rule',
        'ai_bootstrap_trained','ai_bootstrap_progress'];
    const SCOPED=['mcp_call','mcp_batch','mcp_discover','mcp_enter_db','ai_action_commit','ai_action_preview',
        'ai_chat','ai_model_sync','ledger_reverse','save_delta','save_payment','save_invoice','save_purchase_entry','save_contra_entry',
        'save_journal_entry','save_advanced_compliance','save_tax_payment','save_entry','save_record','delete_invoice',
        'delete_customer','delete_product','delete_record','delete_tds_rule','save_tds_rule','pay_expense','save_expense',
        'save_customer','save_product','save_stock_movement','save_tds_payment','save_supplier_repayment',
        'save_loan_entry','save_fixed_asset','save_payroll','save_company_module_record','delete_company_module_record',
        'save_employee_pf_payment','save_manual_tax_record','ledger_post','ledger_setup','ledger_lock_period',
        'tax_rate_add','close_accounting_month','toggle_expense_status'];
    private static array $audit=[];
    public static function publicResult(array $data,int $depth=0):array{
        if($depth>32)return [];
        foreach($data as $name=>$value){
            if(is_string($name)&&preg_match('/^(?:password|passwd|password_?hash|secret|credentials|host_?password_?enc|host_?ssl_?ca_?enc|access_?token|refresh_?token|api_?key|private_?key|security_?answer\d*|csrf_?token|bc_mind_key)$/iD',$name)){
                unset($data[$name]);
            }elseif(is_array($value))$data[$name]=self::publicResult($value,$depth+1);
        }
        return $data;
    }
    private static function verdict(string $decision,string $resource,array $signals):array{
        return compact('decision','resource','signals');
    }
    private static function hit(array &$state,string $key,int $now,int $window,int $limit):bool{
        $list=array_values(array_filter($state[$key]??[],fn($t)=>$t>$now-$window && $t<=$now));
        $list[]=$now;$state[$key]=array_slice($list,-$limit);
        return count($list)>$limit;
    }
    public static function inspect(array &$s,array $request,int $now):?array{
        $action=$request['action']??'';
        if(!in_array($action,[...self::SCOPED,...self::OWNER],true))return null;
        $db=$s['billcraft_mysql_database']??'';
        $role=$s['billcraft_account_role']??'';
        $owner=$role==='admin'&&($s['billcraft_account_user_type']??'')==='admin';
        $mcp=str_starts_with($action,'mcp_');
        $export=str_starts_with($action,'export_');
        $restore=str_starts_with($action,'import_');
        $priv=str_starts_with($action,'client_');
        $resource=match(true){$mcp=>'mcp',$export||$restore=>'backup',$priv=>'privileges',
            $action==='delete_database'=>'database',str_starts_with($action,'ai_')=>'assistant',default=>'accounting'};
        $deny=fn($why)=>self::verdict('deny',$resource,[$why]);
        // First-time SQLite provisioning checks the target has no account in its handler;
        // pre-login AI seed extraction runs only server-local additive seed modules for the host owner.
        $preLoginAiSeed=in_array($action,['ai_bootstrap_trained','ai_bootstrap_progress'],true)
            && empty($s['billcraft_account_authenticated'])
            && ($s['billcraft_account_user_type']??'')!=='client'
            && !empty($s['bc_portal_account_id']) && $db!=='';
        $setup=($action==='import_sqlite_backup'&&empty($s['billcraft_account_authenticated'])&&
            !empty($s['bc_portal_account_id'])&&$db!=='') || $preLoginAiSeed;
        if(!$setup && (($s['billcraft_account_authenticated']??false)!==true||!is_string($db)||$db===''||
            strcasecmp((string)($s['billcraft_account_database']??''),$db)!==0||
            !in_array($role,['admin','read','read_write'],true)||($role==='admin'&&!$owner)))
            return $deny('identity');
        if(!$owner&&!$setup&&in_array($action,self::OWNER,true))return $deny('owner_required');
        if(!$owner&&!$setup&&($role==='read'||str_starts_with($action,'delete_')||$action==='ledger_reverse')
            && !$mcp && $action!=='ai_chat')return $deny('write_scope');
        foreach(['database','targetDatabase'] as $key)if(isset($request[$key])&&$request[$key]!==$db)return $deny('scope_mismatch');
        $tenant=hash('sha256',serialize([$db,$s['billcraft_account_email']??'',$s['bc_portal_account_id']??0,
            $s['billcraft_mysql_server_config']['host']??'',$s['billcraft_mysql_server_config']['port']??0]));
        if(($s['bc_defence']['scope']??null)!==$tenant)$s['bc_defence']=['scope'=>$tenant];
        $state=&$s['bc_defence'];
        if(($state['pauseUntil']??0)>$now && ($export||$restore||$action==='delete_database'||str_starts_with($action,'delete_')))
            return $deny('session_cooldown');
        $signals=[];
        if($mcp){
            $tasks=$action==='mcp_batch'?($request['tasks']??null):($action==='mcp_call'?[$request]:[]);
            if(!is_array($tasks)||count($tasks)>8||($action==='mcp_batch'&&!$tasks))return $deny('batch_shape');
            foreach($tasks as $task){
                if(!is_array($task)||!is_string($task['tool']??null)||!is_array($task['args']??[]))return $deny('tool_shape');
                $tool=trim($task['tool']);$args=$task['args']??[];
                if(str_starts_with($tool,'learn.')&&($state['pauseUntil']??0)>$now)return $deny('pause_learning');
                if(!in_array($tool,array_column(bcMicroAiToolCatalog($owner),'name'),true)||
                    (!$owner&&in_array($tool,self::OWNER_TOOLS,true)))return $deny('tool_policy');
                if(array_intersect(['connection','password','credentials','sql','sourceCode','weights','checkpoint','filePath','role','userType'],array_keys($args)))
                    return $deny('protected_input');
                foreach(['database','targetDatabase','financialYear'] as $field)
                    if(isset($args[$field])&&$args[$field]!==($field==='financialYear'?($request[$field]??null):$db))return $deny('scope_mismatch');
                if($tool==='learn.record'&&(!is_array($args['receipts']??[])||count($args['receipts']??[])>30||
                    !is_array($args['observations']??[])||count($args['observations']??[])>40))return $deny('training_shape');
                if(in_array($tool,['db.paginate','db.record','db.search','db.report'],true)&&self::hit($state,'reads',$now,60,100))
                    $signals[]='read_burst';
            }
        }
        $deletes=0;
        if($action==='save_delta'){
            $items=$request['deltas']??null;
            if(!is_array($items)||count($items)>4096)return $deny('delta_shape');
            foreach($items as $item){
                if(!is_array($item))return $deny('delta_shape');
                if(($item['op']??null)==='delete')++$deletes;
                if(!$owner && ($deletes||in_array($item['collection']??null,['settings','openingBalances'],true)))return $deny('restricted_delta');
            }
            if($deletes && ($state['pauseUntil']??0)>$now)return $deny('session_cooldown');
            $recent=array_filter($state['deltaDeletes']??[],static fn($at)=>$at>$now-60 && $at<=$now);
            if($deletes && count($recent)+$deletes>100){
                $state['pauseUntil']=$now+120;
                unset($state['pending']);
                return $deny('mass_delete');
            }
            if($deletes>=10||count($items)>1000)$signals[]='bulk_change';
        }
        if(str_starts_with($action,'delete_')&&self::hit($state,'deletes',$now,60,12))return $deny('delete_limit');
        if($action==='save_invoice'){
            $invoice=$request['invoice']??null;
            if(!is_array($invoice)||!is_array($invoice['items']??null))return $deny('invoice_shape');
            $discounted=0;$returnLines=0;
            foreach($invoice['items'] as $line){
                if(!is_array($line))return $deny('invoice_shape');
                if(is_numeric($line['disc']??null)&&(float)$line['disc']>=90)++$discounted;
                if(is_numeric($line['ret']??null)&&(float)$line['ret']>0)++$returnLines;
            }
            if($discounted>=3 || $returnLines>=10)$signals[]='invoice_adjustment';
        }
        if($action==='save_payment'){
            $payment=$request['payment']??null;
            if(!is_array($payment)||!is_string($payment['inv']??null))return $deny('payment_shape');
            $amount=$payment['amount']??null;
            if(($payment['fullPayment']??false)!==true&&(!is_numeric($amount)||!is_finite((float)$amount)||(float)$amount<=0))return $deny('payment_shape');
            $fingerprint=hash_hmac('sha256',serialize([$request['financialYear']??'',$payment['inv'],round((float)$amount,2),
                $payment['fullPayment']??false,$payment['date']??'',$payment['method']??'']),$s['bc_csrf_token']??$tenant);
            if(($state['payments'][$fingerprint]??0)>$now-120)$signals[]='repeat_payment';
            $state['payments'][$fingerprint]=$now;
            $state['payments']=array_slice($state['payments'],-24,null,true);
        }
        if($priv)$state['privilegeAt']=$now;
        if($export && ($state['privilegeAt']??0)>$now-600)$signals[]='privilege_then_export';
        if($export && self::hit($state,'exports',$now,600,3))$signals[]='export_burst';
        if(in_array($action,['save_advanced_compliance','save_app_settings','save_tds_rule','tax_rate_add'],true))$state['settingsAt']=$now;
        if(in_array($action,['save_contra_entry','save_payment','save_invoice','save_tax_payment'],true)&&($state['settingsAt']??0)>$now-180)
            $signals[]='settings_then_post';
        if(($state['deniedAt']??0)>$now-300&&($export||$priv||$restore))$signals[]='denial_then_sensitive';
        if($signals){
            $proof=hash('sha256',serialize($request));
            $pending=$state['pending']??[];
            if(($pending['proof']??'')===$proof && ($pending['until']??0)>=$now&&
                ($s['bc_human_stamp']['nonce']??'')!==($pending['nonce']??'') && isset($s['bc_human_stamp']['nonce'])){
                unset($state['pending']);
                // Consume the verified sequence once. New bursts and duplicate payments still trigger review.
                if(in_array('read_burst',$signals,true))unset($state['reads']);
                if(in_array('settings_then_post',$signals,true))unset($state['settingsAt']);
                if($deletes)$state['deltaDeletes']=array_merge($recent,array_fill(0,$deletes,$now));
                return self::verdict('verified',$resource,array_unique($signals));
            }
            $state['pending']=['proof'=>$proof,'until'=>$now+150,'nonce'=>$s['bc_human_stamp']['nonce']??''];
            unset($s['bc_human_stamp']);
            return self::verdict('challenge',$resource,array_unique($signals));
        }
        if($deletes)$state['deltaDeletes']=array_merge($recent,array_fill(0,$deletes,$now));
        return self::verdict('continue',$resource,[]);
    }

    public static function neuralVerdict(array &$state,array $v,int $now,callable $score):array{
        if(!in_array($v['decision'],['challenge','verified'],true))return $v;
        // Only consider independently corroborated sequences from inspect().
        $pairs=[
            'privilege_then_export'=>['export_burst','denial_then_sensitive'],
            'settings_then_post'=>['invoice_adjustment','repeat_payment'],
            'denial_then_sensitive'=>['export_burst','privilege_then_export']
        ];
        foreach($pairs as $type=>$corroboration){
            if(!in_array($type,$v['signals'],true)||!array_intersect($corroboration,$v['signals']))continue;
            $key='risk_'.$type;
            // A retry after human verification belongs to the original request.
            if($v['decision']==='challenge')self::hit($state,$key,$now,300,32);
            $count=count(array_filter($state[$key]??[],static fn($t)=>$t>$now-300&&$t<=$now));
            if($count<4)continue;
            try{
                if(!$score($type,$count))continue;
            }catch(Throwable){
                error_log('Neural risk check unavailable. Guardian policy retained.');
                return $v;
            }
            unset($state['pending']);
            $state['deniedAt']=$now;
            $state['pauseUntil']=max($state['pauseUntil']??0,$now+120);
            return self::verdict('deny',$v['resource'],[...$v['signals'],'neural_denied']);
        }
        return $v;
    }

    public static function enforce(array $request):void{
        $action=$request['action']??'';
        if(in_array($action,['mcp_batch','mcp_call'],true))require_once __DIR__.'/micro_ai_api.php';
        $v=self::inspect($_SESSION,$request,time());
        if(!$v)return;
        if ($action === 'export_sqlite_backup' && empty($_SESSION['billcraft_account_authenticated'])) {
            respond(401, ['ok'=>false, 'code'=>'WORKSPACE_SESSION_EXPIRED', 'error'=>'Sign in to export a backup.']);
        }
        try{
            try {
                $scope = DefenceStore::scope($_SESSION);
            } catch (RuntimeException $error) {
                // An owner can export before the first AI job provisions the private store.
                // Never replace an existing key or ignore a hold.
                if ($action !== 'export_sqlite_backup' || $v['decision'] === 'deny'
                    || !DefenceStore::bootstrapFirstInstall(bcPortalDb())) throw $error;
                $scope = DefenceStore::scope($_SESSION);
            }
            if(DefenceStore::hold($scope,$v['resource']))
                $v=self::verdict('deny',$v['resource'],['operator_hold']);
        }catch(Throwable){
            // Preserve read availability when the external evidence store is offline.
            if(in_array($v['resource'],['database','backup','privileges'],true))
                $v=self::verdict('deny',$v['resource'],['evidence_offline']);
        }
        if(in_array($v['decision'],['challenge','verified'],true)){
            $v=self::neuralVerdict($_SESSION['bc_defence'],$v,time(),
                static fn($type,$count)=>SecurityLearning::criticalRisk(bcPortalDb(2),$type,$count));
        }
        self::$audit=[$action,$v];
        if($v['decision']==='deny'){
            if(in_array('neural_denied',$v['signals'],true)){
                if(!HumanAccess::limited($_SESSION,'neural_alert',4,60,time()))
                    $GLOBALS['bc_pending_security_signals'][]='neural_denied';
                respond(403,['ok'=>false,'code'=>'SECURITY_BLOCKED','error'=>'Security checks blocked this operation. Contact the administrator.']);
            }
            $_SESSION['bc_defence']['deniedAt']=time();
            if(!HumanAccess::limited($_SESSION,'denied_alert',4,60,time()))$GLOBALS['bc_pending_security_signals'][]='guardian_denied';
            if ($action === 'export_sqlite_backup') {
                $reason = $v['signals'][0] ?? '';
                $message = match ($reason) {
                    'owner_required' => 'Only the workspace owner can export a backup.',
                    'session_cooldown' => 'Backup temporarily paused. Try again in two minutes.',
                    'evidence_offline' => 'Private backup security storage is unavailable. Contact the server administrator.',
                    'operator_hold' => 'Backups are paused by the administrator.',
                    default => 'Check the selected workspace and sign in as its owner.'
                };
                respond(403, ['ok'=>false, 'code'=>'SECURITY_BLOCKED', 'error'=>$message]);
            }
            respond(403,['ok'=>false,'error'=>'Operation rejected by workspace policy. Check the account, scope and request.']);
        }
        if($v['decision']==='challenge'){
            foreach(array_intersect(['privilege_then_export','settings_then_post','denial_then_sensitive'],$v['signals']) as $chain){
                if(!HumanAccess::limited($_SESSION,'chain_alert',4,60,time()))$GLOBALS['bc_pending_security_signals'][]=$chain;
            }
            $GLOBALS['bc_pending_security_signals'][]=in_array('repeat_payment',$v['signals'],true)?'payment_review':'guardian_challenge';
            header('X-BillCraft-Human: required');
            if(in_array('repeat_payment',$v['signals'],true))header('X-BillCraft-Review: repeat-payment');
            if(in_array('bulk_change',$v['signals'],true))header('X-BillCraft-Review: bulk-change');
            header('Cache-Control: no-store');
            respond(428,['ok'=>false,'code'=>'HUMAN_REQUIRED','error'=>'Additional confirmation required before processing.']);
        }
        if(in_array($v['resource'],['database','backup','privileges'],true)&&
            !DefenceStore::audit($_SESSION,$action,$v['resource'],'pending_authorization',$v['signals'])){
            respond(503,['ok'=>false,'error'=>'Protected operation paused. Contact the administrator.']);
        }
    }
    public static function result(int $status,bool $ok,int $bytes):void{
        if(!self::$audit)return;
        [$action,$v]=self::$audit;self::$audit=[];
        if($bytes>8388608&&!str_starts_with($action,'export_')){
            $v['signals'][]='large_response';$GLOBALS['bc_pending_security_signals'][]='large_response';
        }
        if($ok&&$v['resource']==='mcp'&&!$v['signals']&&($GLOBALS['request']['tool']??'')!=='learn.record')return;
        DefenceStore::audit($_SESSION,$action,$v['resource'],$ok?'accepted':"http_$status",$v['signals'],$bytes);
    }
}
