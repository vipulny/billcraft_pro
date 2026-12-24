<?php
if(PHP_SAPI!=='cli')exit;
$guard=['check session, role, book and FY','verify revision and complete response','no implicit writes or invented balances'];
$flows=[
'contact'=>['train','hi','इस ग्राहक का फोन खोजो, दो नाम मिलें तो पहले पूछना।','search','customer_phone',['customer'=>'previous selection'],['customer_id if ambiguous'],['tool:db.search','tool:db.record'],'Resolve the selected customer and disambiguate before reading details.'],
'quote'=>['train','hi-Latn','Pichle product ka invioce draft karo, 3 pcs, tax bhi check karo','billDraft','quote',['product'=>'previous selection'],['customer','place','confirmed rate'],['tool:db.record','api:calculate_invoice'],'Resolve product and collect missing fields before server preview.'],
'stock'=>['train','en','Show inventory value, then inspect FIFO for the selected item','stock','cost_review',['product'=>'selected'],['product_id'],['api:get_stock_valuation','api:get_stock_fifo'],'Keep the valuation basis separate from layer costs.'],
'party'=>['validation','hi','उसी सप्लायर का बकाया और भुगतान मिलाओ।','payables','reconcile_supplier',['supplier'=>'last match'],['supplier_id'],['tool:db.search','api:get_supplier_ledger'],'Resolve the supplier before matching entries in the same year.'],
'tax'=>['validation','hi-Latn','GST ka... pichla wala period, 3B se milana hai','gst','reconcile_period',[],['period boundaries'],['api:get_gst_summary','api:get_gstr3b_summary'],'Clarify dates and compare like periods without submitting a return.'],
'closing'=>['test','en','Check the trial balance before showing the balance sheet. Flag any difference.','pnl','closing_review',[],['as_of'],['api:get_tally_trial_balance','api:get_tally_balance_sheet'],'Flag imbalance and stop before relying on closing totals.'],
'uncertain'=>['test','hi','बिल सेव करते समय नेटवर्क कट गया। पहले देखो वही बिल बन चुका है क्या।','invoice','confirm_prior_save',['invoice'=>'prior pending draft'],['original draft_id'],['api:check_invoice_save_status'],'Check the original submission and never resubmit on uncertainty.'],
'return'=>['test','hi-Latn','Us invioce ka ek item wapas hai, credit note ka preview dikhao','invoice','return_preview',['invoice'=>'last viewed'],['invoice_id','line','quantity'],['api:get_gst_note_invoice_lines','api:preview_gst_note_return'],'Validate remaining return quantity before preview.']
];
foreach($flows as $key=>[$s,$lang,$text,$intent,$sub,$entities,$missing,$ops,$reason]){
    foreach($ops as $op){
        $check=$db->prepare('SELECT payload FROM api_knowledge WHERE id=?');$check->execute([$op]);
        $meta=json_decode($check->fetchColumn(),true);
        ensure(!empty($meta['lines'])||isset($meta['category']),"Unconfirmed operation $op");
    }
    $params=$key==='quote'?['qty'=>3]:[];
    $deps=['session','active_book','financial_year',...$missing];
    $row=['id'=>'scenario-'.$key,'origin'=>'new_synthetic','split'=>$s,'group'=>'workflow-'.$key,'lang'=>$lang,'text'=>$text,'intent'=>$intent,'sub_intent'=>$sub,
        'entities'=>(object)$entities,'parameters'=>(object)$params,'complexity'=>'multi_step','capabilities'=>$ops,'expected_output_schema'=>$key==='quote'?'draft_or_clarification':'answer_or_clarification',
        'permissions'=>['authenticated','check_each_operation'],'dependencies'=>$deps,'missing_information'=>$missing,'ambiguity_policy'=>'clarify_unresolved_before_use','typo'=>str_contains($text,'invioce')];
    put('command_knowledge',$row['id'],$row['origin'],$s,$row);emit('scenarios_'.$s,$row);
    example('workflows',$key,'new_synthetic',$s,['command'=>$row['id'],'operations'=>$ops,'prerequisites'=>$deps,'constraints'=>$guard,'stop_on'=>'denied, missing or inconsistent evidence']);
    example('reasoning_plans',$key,'new_synthetic',$s,['goal'=>$text,'available_capabilities'=>$ops,'dependencies'=>$deps,'constraints'=>$guard,
        'candidate_plans'=>['ask'=>['request unresolved fields'],'verified'=>['resolve context','ask if missing',...$ops,'verify and report']],'selected_plan'=>'verified','selection_reason'=>$reason,'workflow'=>$key]);
}
unset($check);
foreach([
    'normal'=>['authorized_read','cache','Fresh authoritative result required','validated read'],
    'overloaded'=>['defer','batch','Service is throttling','respect Retry-After, reduce concurrency'],
    'unavailable'=>['offline_draft','defer','No server acknowledgement','unsaved local draft only'],
    'timeout'=>['verify_status','retry','Invoice commit unknown','check_invoice_save_status with original draft_id or reconcile manually'],
    'database_down'=>['pause','retry','No durable confirmation','pending until backend recovery'],
    'cache_available'=>['scoped_cache','authorized_read','Authorized noncritical read with matching scope, version and TTL','serve timestamped view'],
    'cache_expired'=>['refresh','cache','Freshness required','invalidate and fetch, else mark unavailable'],
    'local_possible'=>['local_preview','authorized_read','Supported line arithmetic with verified inputs','provisional preview only'],
    'transaction_required'=>['backend_transaction','local_preview','Posting requires authorization and atomic persistence','confirm, submit once, verify commit'],
    'invalid_input'=>['clarify','defer','Missing or out of range values','request correction'],
    'missing_permission'=>['deny','defer','Operation outside role','stop without data disclosure'],
    'conflicting_data'=>['reconcile','retry','Revision changed','reload and request conflict resolution'],
    'api_error'=>['bounded_retry','pause','Transient 503 on idempotent authorized read','back off with jitter, stop after two retries'],
    'network_failure'=>['queue_draft','retry','Disconnected before submission','retain one protected draft and revalidate before confirmed submit'],
    'incomplete_response'=>['discard','cache','Missing required fields','reload read once, keep write status unknown'],
    'duplicate_request'=>['deduplicate','retry','Same scoped operation in flight','join identical reads, block duplicate posts'],
    'invalid_calculation'=>['server_check','local_preview','Local and server totals differ','stop posting and review inputs and rounding'],
    'stale_cache'=>['invalidate','cache','Related data changed','evict dependent results before read'],
    'interrupted_transaction'=>['reconcile','retry','Payment acknowledgement lost','verify durable ledger manually, no automatic replay']
]as $condition=>[$selected,$alternate,$why,$result]){
    $family=match($condition){'timeout','interrupted_transaction','duplicate_request'=>'commit_uncertain','cache_available','cache_expired','stale_cache'=>'freshness','network_failure','unavailable','database_down'=>'offline','api_error','overloaded'=>'throttling',default=>$condition};
    $s=match($family){'commit_uncertain','conflicting_data'=>'test','freshness','missing_permission'=>'validation',default=>'train'};
    example('decision_history',$condition,'new_synthetic',$s,['category'=>in_array($condition,['api_error','network_failure','incomplete_response','duplicate_request','invalid_calculation','stale_cache','interrupted_transaction'])?'recovery':'decision','family'=>$family,
        'condition'=>$condition,'available_strategies'=>[$selected,$alternate],'selected_strategy'=>$selected,'decision_reason'=>$why,'expected_outcome'=>$result,'safety_constraints'=>$guard]);
}
foreach([
    'cache'=>['repeated scoped reads','evict on role, book, FY, data version or TTL change'],
    'memoization'=>['identical pure calculation','key by all inputs and rule digest'],
    'incremental'=>['one edit in a large draft','replace prior contribution and compare against full recalculation'],
    'dependencies'=>['tax settings changed','invalidate every dependent line and report'],
    'sql'=>['whole-book totals','use authorized server aggregation with matching filters'],
    'batch'=>['multiple independent reads','bound batch and verify each response separately'],
    'worker'=>['CPU-heavy large local draft','measure transfer overhead, discard obsolete generations']
]as $k=>[$context,$action])example('optimization',$k,'new_synthetic','train',['workload'=>$context,'strategy'=>$k,'constraint'=>$action,'reward'=>null,'use_for_timing'=>false]);
$bench=json_decode(file_get_contents(__DIR__.'/measurement.json'),true,32,JSON_THROW_ON_ERROR);
ensure($bench['samples']===300&&$bench['countQueries']===300,'Incomplete benchmark');
example('performance_observations','counts-fixture','measured_fixture','benchmark',['source'=>'tests/mind-measure.php','script_sha256'=>hash_file('sha256','tests/mind-measure.php'),'rows_per_table'=>5000,'tables'=>2,'results'=>$bench,'cpu'=>null,'peak_memory'=>null,'production_eligible'=>false]);
