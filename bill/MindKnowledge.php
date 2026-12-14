<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli' && !defined('BILLCRAFT_INTERNAL')){http_response_code(403);exit;}

final class MindKnowledge {
    // File identity is a fast deployment check. Change the release marker for
    // deployments preserving timestamps and file lengths.
    const RELEASE='controller-1';
    public static function revision(): string {
        static $id;
        if(isset($id)) return $id;
        $parts=[self::RELEASE];
        foreach(['api.php','micro_ai_api.php','mcp-query.php','DigitalMind.php','MindKnowledge.php','LiveMind.php','AutonomousIntelligence.php','SecurityGuardian.php','DefenceStore.php',
            'billcraft-mind.js','billcraft-micro-ai.js','billcraft-micro-worker.js','billcraft.js',
            'billcraft-controller.js','billcraft-business-learning.js','billcraft-agent.js','billcraft-tax.js',
            'FifoCosting.php','TaxRateRepository.php','LedgerService.php','FinancialYear.php','ReportingViews.php'] as $file){
            $path=__DIR__.'/'.$file;
            if(is_file($path)) $parts[]=$file.':'.filemtime($path).':'.filesize($path);
        }
        return $id=substr(hash('sha256',implode('|',$parts)),0,24);
    }

    const CONTRACTS=[
        'db.paginate_batch'=>['read',['requests'],['pages'],['db.paginate']],
        'queue.status'=>['diagnostic',[],['delta','recalcActive'],['bcDeltaEnsureSchema','bcSearchIndexPendingCollections']],
        'optimize.diagnose'=>['diagnostic',[],['collectionCounts','totalRecords'],['bcMicroAiDiagnoseDatabase']],
        'optimize.auto_heal'=>['maintenance',[],['applied','diagnosis'],['bcMicroAiAutoHeal']],
        'calc.recalc_micro_slice'=>['maintenance',['collection'],['searchIndex'],['bcSearchIndexBackfillBatch']],
        'learn.sample'=>['diagnostic',[],['counts','observations','profile'],['bcMicroAiCollectionCounts']],
        'learn.profile'=>['diagnostic',[],['financialYear','digitalMind'],['bcMicroAiLoadProfile']],
        'learn.record'=>['training',['observations'],['financialYear','digitalMind'],['bcMicroAiRecordLearning','DigitalMind::learn']],
        'api.migration_report'=>['diagnostic',[],['blueprint','apiActions'],['bcMicroAiApiBlueprint']],
        'reason.ask'=>['reasoning',['question'],['answer'],['bcMicroAiReasonQuery']],
        'chat.ask'=>['draft',['question'],['answer'],['bcChatReply']],
        'data.manage'=>['maintenance',[],['diagnosis','managedActions'],['bcMicroAiManageData']],
        'ai.plan'=>['diagnostic',['goal'],['goal','steps','feasible'],['AutonomousPlanner::planGoal']],
        'ai.reconcile'=>['report',['financialYear'],['financialYear','status','checks','anomalies'],['FinancialReconciler::reconcile']],
        'ai.diagnose_minds'=>['diagnostic',[],['status','issues','budget'],['SelfDiagnosisEngine::diagnose']],
        'ai.capabilities'=>['diagnostic',[],['independent','requiresPhpApi','requiresAdminAuth'],['AutonomousTechnicalRegistry::capabilities']],
        'load_counts'=>['read',['financialYear'],['counts'],['BILLCRAFT_TABLES','COUNT']],
        'search_suggestions'=>['read',['financialYear','collection','query'],['collection','records'],['loadSuggestions']],
        'load_record'=>['read',['financialYear','collection','recordId'],['recordId','collection','record'],['decodeRecord']],
        'load_page'=>['read',['financialYear','collection'],['records','total','page','limit'],['loadPaginatedTable']],
        'calculate_invoice'=>['preview',['financialYear','invoice'],['totals'],['allocateInvoiceItemsByFifoServer','calculateInvoiceServerPayload','invoiceGstRateWarnings']],
        'save_invoice'=>['transaction',['financialYear','invoice'],['invoice'],['check_invoice_save_status','billcraft_invoice_drafts','upsertRecord','recordAuditTrail']],
        'check_invoice_save_status'=>['read',['financialYear'],['saved'],['billcraft_invoice_drafts']],
        'db.report'=>['report',['collection','metric'],['rows','answer'],['bcReportRead']],
        'calc.split_summary'=>['report',['slices'],['financialYear','slices'],['bcMicroAiSplitSummary','bcDeltaInitialize']],
        'db.search'=>['read',['collection','query'],['collection','records'],['loadSuggestions']],
        'db.paginate'=>['read',['collection'],['collection','records','pagination'],['loadPaginatedTable']],
        'db.record'=>['read',['collection','recordId'],['record','recordId','collection'],['decodeRecord']]
    ];
    public static function contract(string $name): array {
        [$purpose,$inputs,$outputs,$dependencies]=self::CONTRACTS[$name]??['unclassified',[],[],[]];
        $read=in_array($purpose,['read','report'],true);
        $owner=in_array($name,['learn.record','learn.sample','calc.recalc_micro_slice','optimize.auto_heal'],true);
        $schema=static function(array $fields): array {
            $props=[];
            foreach($fields as $field){
                $type=match($field){
                    'page','limit','total','totalRecords'=>'integer',
                    'saved','recalcActive'=>'boolean',
                    'observations','requests','slices','rows','records','managedActions'=>'array',
                    'draftId','invoiceId','financialYear','recordId','query','question','collection','metric','answer'=>'string',
                    default=>null
                };
                $props[$field]=$type?['type'=>$type]:(object)[];
            }
            return ['type'=>'object','properties'=>(object)$props];
        };
        return compact('purpose','inputs','outputs','dependencies')+[
            'inputSchema'=>$schema($inputs),'outputSchema'=>$schema($outputs),
            'source'=>str_contains($name,'.')?'micro_ai_api.php':'api.php',
            'permission'=>$owner?'owner':($purpose==='transaction'?'authenticated writer':'backend authorization required'),
            'sideEffects'=>match($purpose){'transaction'=>'financial write','draft'=>'session draft',
                'maintenance'=>'backend maintenance','training'=>'learning memory','read','report'=>'read',default=>'backend controlled'},
            'cacheEligible'=>$read && in_array($name,['load_counts','load_page','load_record','search_suggestions'],true),
            'retrySafe'=>$read,'idempotency'=>$name==='save_invoice'?'draftId + status + revision check':null
        ];
    }
    public static function registry(): array {
        $out=[];
        foreach(self::CONTRACTS as $key=>$_) $out[$key]=self::contract($key);
        return $out;
    }

    // The caller holds the invoice-series lock. Keep the revision row locked
    // through the original invoice transaction, including the draft marker.
    public static function guardRecovery(PDO $pdo,string $fy,int $expected,bool $exists):void {
        if(!$pdo->inTransaction()) throw new LogicException('Invoice recovery requires a transaction.');
        $st=$pdo->prepare('SELECT revision FROM billcraft_delta_state WHERE financial_year=? FOR UPDATE');
        $st->execute([$fy]);
        $version=$st->fetchColumn();
        $st->closeCursor();
        if($exists || $expected<0 || $version===false || (int)$version!==$expected){
            throw new InvalidArgumentException('The book changed while offline. Review the invoice before saving.');
        }
    }
}
