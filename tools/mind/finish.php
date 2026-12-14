<?php
if(PHP_SAPI!=='cli')exit;
foreach($streams as $stream)ensure(fclose($stream),'Close failed');
$streams=[];
$view=[];
foreach(array_keys($axisCounts) as $axis){
    $view[]="SELECT '$axis' AS axis,g.$axis AS value,c.id,c.split FROM command_groups g JOIN command_knowledge c USING(id) JOIN holdouts h ON h.id='$axis:'||g.$axis AND h.split=c.split";
}
$db->exec('CREATE VIEW strict_holdouts AS '.implode(' UNION ALL ',$view));
$db->exec("CREATE VIEW dated_invoices AS SELECT c.id,c.split,h.id AS date_group FROM calculation_knowledge c JOIN holdouts h ON h.id='date:'||json_extract(c.payload,'$.input.input.date') AND c.split=h.split WHERE c.origin='original_inputs_current_php'");
ensure($db->query('SELECT count(*) FROM dated_invoices')->fetchColumn()==4372,'Invoice date leakage');
$qa['invoiceSplits']=$invoiceSplits;
foreach($db->query('SELECT axis,split,count(*) n FROM strict_holdouts GROUP BY axis,split') as $x)$qa['strict'][$x['axis']][$x['split']]=$x['n'];
foreach(array_keys($axisCounts) as $axis)ensure(count($qa['strict'][$axis])===3,"Empty strict partition $axis");
foreach(['template'=>'SELECT template FROM command_groups g JOIN command_knowledge c USING(id) GROUP BY template HAVING count(distinct split)>1',
'axis'=>'SELECT axis,value FROM strict_holdouts GROUP BY axis,value HAVING count(distinct split)>1',
'workflow'=>'SELECT id FROM workflows GROUP BY id HAVING count(distinct split)>1',
'duplicate'=>'SELECT json_extract(payload,"$.text") t FROM command_knowledge GROUP BY t HAVING count(*)>1']as $test=>$sql){
    ensure(!$db->query($sql)->fetch(),"Leakage $test");$qa['conflicts'][$test]=0;
}
$cursor=$db->query("SELECT payload FROM command_knowledge WHERE origin='original_synthetic' ORDER BY CAST(substr(id,6) AS INTEGER)");
foreach(commandsSource() as $i=>$original){
    $x=json_decode($cursor->fetchColumn(),true,16,JSON_THROW_ON_ERROR);
    ensure($x['source_line']===$i&&['lang'=>$x['lang'],'intent'=>$x['intent'],'text'=>$x['text'],'split'=>$x['legacy_split']]==$original,"Round trip $i");
}
ensure(!$cursor->fetch()&&$i===44753,'Count drift');
$qa['roundTrip']=$i;
$qa['apiContracts']=$db->query("SELECT count(*) FROM api_knowledge WHERE json_type(payload,'$.contract')='object'")->fetchColumn();
$qa['unconfirmedReferences']=$db->query("SELECT count(*) FROM api_knowledge WHERE json_extract(payload,'$.evidence') LIKE 'reference only%'")->fetchColumn();
$qa['invoiceRoundingDifferences']=$audit['roundingDifferences'];
$qa['literalResponses']=$db->query("SELECT count(*) FROM api_knowledge WHERE json_array_length(payload,'$.observedSchema.responseVariants')>0")->fetchColumn();
$qa['calculationCoverage']=$db->query("SELECT json_extract(payload,'$.rule') rule, count(*) records FROM calculation_knowledge GROUP BY rule")->fetchAll(PDO::FETCH_KEY_PAIR);
$qa['exactOriginalDuplicates']=0;
$purpose=['command_knowledge'=>'Intent and slot extraction','api_knowledge'=>'Tool and route lookup','functions'=>'Static dependency graph','rules'=>'Source-bound business rules','calculation_knowledge'=>'Deterministic PHP regression targets','workflows'=>'Ordered operations','reasoning_plans'=>'Conditional plan selection','decision_history'=>'Safe decisions and recovery','optimization'=>'Strategy constraints','performance_observations'=>'Local benchmark only','book_audit'=>'Original reconciliation','holdouts'=>'Independent group assignments','knowledge_versions'=>'Source and controller digests','training_feedback'=>'Verified controller evaluation metrics','experience_memory'=>'Verified route cases and graph','neural_weights'=>'Validated active parameters','model_checkpoints'=>'Current and prior sealed models'];
$manifest=['version'=>basename($target),'originals'=>HASHES,'revision'=>$revision,'format'=>'UTF-8 JSONL and SQLite, PRAGMA user_version 1','tableSchema'=>'id TEXT PK, origin TEXT, split TEXT, payload JSON text'];
foreach(TABLES as $t){
    $origins=$db->query("SELECT origin,count(*) FROM $t GROUP BY origin")->fetchAll(PDO::FETCH_KEY_PAIR);
    $manifest['tables'][$t]=['purpose'=>$purpose[$t],'sources'=>$origins,'rows'=>array_sum($origins)];
    if($t!=='command_knowledge')ensure(array_sum($origins)===($counts[$t]??0),"Count $t");
}
ensure($manifest['tables']['command_knowledge']['rows']===44753+count($flows),'Command count');
$db->commit();
ensure($db->query('PRAGMA integrity_check')->fetchColumn()==='ok'&&!$db->query('PRAGMA foreign_key_check')->fetch(),'SQLite integrity');
$cursor=$groupStmt=$db=null;$stm=[];
function saveData($name,$data){ensure(file_put_contents(OUT.$name,$data)===strlen($data),"Write $name");}
foreach($counts as $file=>$n){
    $t=preg_match('/^(commands|scenarios)_/',$file)?'command_knowledge':$file;
    $status=match($t){
        'command_knowledge'=>str_starts_with($file,'commands_')?'original round-trip; derived heuristic labels':'hand authored; operation references checked',
        'api_knowledge','functions'=>'static extraction only; partial contracts',
        'calculation_knowledge','rules'=>'executed local PHP or exact expression; projected fields',
        'book_audit'=>'reconciled','performance_observations'=>'local fixture measured',
        'holdouts'=>'group separation checked','knowledge_versions'=>'SHA-256',default=>'authored policy, not measured'};
    $manifest['datasets'][$file.'.jsonl']=['table'=>$t,'records'=>$n,'purpose'=>$purpose[$t],'validation'=>$status,
        'source'=>str_starts_with($file,'commands_')?CHAT:(str_starts_with($file,'scenarios_')?'new_synthetic':array_keys($manifest['tables'][$t]['sources'])),
        'use'=>match($t){'holdouts'=>'select independent view','functions','api_knowledge','knowledge_versions','rules'=>'lookup only','book_audit','performance_observations'=>'exclude from training',default=>'fit train only, tune validation, evaluate test once'}];
    foreach($schema[$file] as $field=>$types)$schema[$file][$field]=array_keys($types);
}
$schema['output_targets']=['answer_or_clarification'=>['answer'=>'verified result or null','question'=>'string or null'],'draft_or_clarification'=>['draft'=>'object or null','question'=>'string or null','committed'=>false],'search_results'=>['matches'=>'array','question'=>'string or null']];
saveData('schema.json',pretty($schema));saveData('quality.json',pretty($qa));
saveData('README.md',file_get_contents(__DIR__.'/guide.md'));
checkFiles();
foreach(glob(OUT.'*') as $path)$manifest['sha256'][basename($path)]=hash_file('sha256',$path);
saveData('manifest.json',pretty($manifest));
ensure(rename(rtrim(OUT,'/'),$target),'Publish failed');
echo $target.' '.js($counts).PHP_EOL;
