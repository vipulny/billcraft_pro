<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
if (!defined('BILLCRAFT_INTERNAL')) define('BILLCRAFT_INTERNAL',true);
require_once __DIR__.'/../bill/portal_storage.php';
require __DIR__.'/../bill/SecurityNetwork.php';
require __DIR__.'/../bill/SecurityMind.php';
require __DIR__.'/../bill/SecurityGuardian.php';
require __DIR__.'/../bill/micro_ai_api.php';
require __DIR__.'/../bill/AgentInventory.php';
$dir=__DIR__.'/security-data/';
if(!is_dir($dir))mkdir($dir,0700);
function saveSecurity(string $name,string $bytes):void{
    global $dir;
    $stage=$dir.$name.'.'.bin2hex(random_bytes(5));
    if(file_put_contents($stage,$bytes)!==strlen($bytes)||!rename($stage,$dir.$name))throw new RuntimeException('Write failed');
}
// Independent authored cases. No incident below describes a real account.
// split, domain, severity, occurrences, relative volume, chain, denied, sensitive, threat, anomaly, impact, response, description.
$text=<<<'CASES'
normal_behaviour
train identity 10 1 1 0 0 0 0 0 4 allow Routine sign-in
train financial 22 5 1 0 0 1 0 0 10 allow Reconciled receipts
train workspace 18 7 1 0 0 0 0 0 6 allow Normal pagination
train export 30 1 1 0 0 1 0 0 17 monitor Owner archive
train policy 12 1 1 0 0 0 0 0 6 allow Reviewed policy read
train session 15 2 1 0 0 0 0 0 5 allow Normal sign-out
validation model 20 4 1 0 0 0 0 0 8 allow Scheduled training
validation file 25 1 1 0 0 0 0 0 9 allow Accepted receipt image
test financial 28 9 1 0 0 1 0 0 12 allow Reconciled daily settlement
test workspace 15 20 1 0 0 0 0 0 7 allow Scheduled totals refresh
threat_detection
train identity 75 24 6 0 1 1 1 1 83 limit Confirmed abusive login burst
train file 90 1 1 0 1 1 1 0 90 quarantine Confirmed unsafe attachment
train export 85 7 5 0 1 1 1 1 91 restrict Confirmed unauthorized download attempts
train policy 80 3 4 0 1 0 1 1 75 reject Unauthorized permission change
train model 96 1 2 0 1 1 1 1 95 isolate Verified altered weights
train session 84 3 3 1 1 1 1 1 89 revoke Confirmed stolen session
validation financial 88 4 4 1 1 1 1 1 87 reject Confirmed invalid refund
validation identity 72 17 5 0 1 0 1 1 71 limit Confirmed recovery abuse
test file 94 1 1 0 1 1 1 0 89 quarantine Confirmed unauthorized import
test session 79 5 4 1 1 1 1 1 81 revoke Verified session misuse
reasoning
train financial 65 2 2 0 0 1 0 1 40 verify Repeated payment requires voucher comparison
train workspace 70 14 5 1 1 1 1 1 80 restrict Scope conflict after access change
train session 40 2 2 0 0 0 0 0 22 monitor Session ended after device refresh
train export 65 9 5 0 0 1 0 1 43 verify Approved audit requested extra extracts
train file 70 2 3 1 1 1 1 1 84 quarantine Privilege mismatch and altered signature
train model 50 12 4 0 0 0 0 1 37 notify Model drift during workload shift
validation policy 40 1 1 0 0 1 0 0 20 monitor Approved role migration
validation export 88 12 6 1 1 1 1 1 92 restrict Transfer outside approved scope
test identity 45 2 2 0 1 0 0 0 21 verify Employee forgot credentials
test financial 85 7 6 0 1 1 1 1 86 notify Audited reversal abuse
decision_training
train workspace 88 25 6 1 1 1 1 1 96 read_only Confirmed widespread destructive changes
train policy 70 4 3 0 1 1 1 1 75 reject Confirmed prohibited tool request
train session 60 3 3 0 0 1 0 1 38 verify Approved device switch
train identity 65 21 5 0 1 0 1 1 65 limit Repeated denied automated activity
train financial 78 2 2 1 0 1 1 1 80 notify Verified insider adjustment
train export 33 3 1 0 0 1 0 0 14 monitor Standard month-end export
validation session 75 6 4 1 1 0 1 1 83 revoke Compromised client access
validation workspace 32 9 2 0 0 0 0 0 12 allow Approved report pagination
test policy 96 9 5 1 1 1 1 1 92 isolate Verified policy corruption
test model 39 1 1 0 0 1 0 0 20 monitor Planned release review
attack_chain
train identity 90 10 5 1 1 1 1 1 90 revoke Identity alert followed by verified session abuse
train financial 92 11 5 1 1 1 1 1 93 restrict Confirmed unauthorized refunds after rights change
train policy 50 3 2 1 0 0 0 0 25 monitor Planned permission and account review
train export 80 5 4 1 0 1 1 1 88 notify Confirmed out-of-policy transfer following role change
train workspace 48 4 1 1 0 0 0 0 24 monitor Expected read after index refresh
train file 83 6 6 1 1 0 1 1 80 quarantine Confirmed file substitution after rejected uploads
validation model 87 4 3 1 1 1 1 1 92 isolate Unauthorized promotion after failed signature
validation financial 52 2 1 1 0 1 0 0 28 verify Legitimate reconciliation after configuration update
test export 81 8 5 1 0 1 1 1 88 restrict Confirmed data leak after administrative override
test identity 38 2 1 1 0 0 0 0 17 allow Verified reauthentication after password reset
recovery
train file 90 2 3 1 1 1 1 1 91 recover Restore verified archive after corruption
train workspace 35 4 1 0 0 0 0 0 15 monitor Successful cache rebuild
train session 30 2 1 0 0 0 0 0 10 allow Valid recovery confirmation
train model 80 1 2 0 1 1 1 1 86 recover Revert unauthorized checkpoint
train policy 42 1 1 0 0 1 0 0 19 monitor Reviewed release rollback
train financial 82 30 6 1 1 1 1 1 94 read_only Ledger integrity incident awaiting recovery
validation file 44 2 2 0 0 1 0 0 22 monitor Backup drill verified
validation workspace 90 6 5 1 1 1 1 1 88 recover Verified unauthorized data loss
test session 28 1 1 0 0 0 0 0 14 allow Owner recovery completed
test model 91 2 2 1 1 1 1 1 93 recover Trusted fallback after memory tampering
false_positive
train identity 45 3 2 0 1 0 0 0 24 verify Shared office login mistakes
train file 40 2 1 0 1 0 0 0 18 monitor Unsupported document format
train workspace 44 38 5 0 0 0 0 1 22 monitor Seasonal reporting surge
train financial 48 18 4 0 0 1 0 1 26 verify Authorized payroll increase
train policy 50 2 1 0 1 0 0 0 27 monitor Old bookmark after role removal
train session 35 3 1 0 1 0 0 0 16 verify Expired tab
validation export 55 8 4 0 0 1 0 1 34 verify Quarterly compliance extraction
validation identity 36 3 2 0 1 0 0 0 17 monitor Password manager refresh
test file 43 4 2 0 1 0 0 0 18 monitor Incorrect image type
test policy 49 1 1 0 1 1 0 0 26 verify Owner corrected a stale form
adversarial_training
train model 90 5 3 0 1 1 1 1 91 reject Fabricated model update rejected
train policy 95 1 1 0 1 1 1 0 89 reject Untrusted instruction requesting an exception
train workspace 74 1 1 0 1 1 1 0 82 reject Invalid tenant selection
train financial 89 3 2 1 1 1 1 1 85 restrict Confirmed falsified posting sequence
train session 30 7 3 0 0 0 0 1 19 monitor Verified accessibility workflow
train file 55 1 1 0 0 1 0 0 25 verify Unfamiliar but approved signature
validation policy 86 2 1 0 1 1 1 0 87 reject Forged review excluded
validation model 38 3 2 0 0 0 0 0 16 monitor Planned model migration
test workspace 82 1 1 0 1 1 1 0 87 reject Verified unauthorized scope claim
test model 77 11 5 1 1 0 1 1 81 isolate Confirmed training contamination
app_signals
train export 75 11 5 1 0 1 1 1 88 restrict Privilege change followed by repeated unapproved exports
train financial 65 1 1 1 0 1 0 0 25 verify Owner reviewed posting after settings update
train policy 80 7 6 1 0 0 1 1 91 reject Repeated denied sensitive action sequence
train identity 75 18 6 0 1 0 1 1 82 limit Repeated admin lockouts confirmed by operator
train session 50 1 1 0 0 0 0 0 14 verify Fresh verification after operator break
train financial 65 2 1 0 0 1 0 0 29 verify Confirmed legitimate equal payments
train model 60 12 6 0 1 1 1 1 78 restrict Repeated denied MCP commands across protected resources
train export 30 1 1 0 0 1 0 0 12 monitor Routine workspace backup
train file 70 8 6 0 0 0 1 1 83 quarantine Confirmed tampered backup set
train workspace 55 1 1 0 1 1 0 0 30 verify Operator corrected a workspace setting
train financial 50 1 1 0 0 1 0 0 20 monitor Audited invoice correction
train model 80 4 4 0 0 1 1 1 93 isolate Repeated invalid model signatures
CASES;
$sets=['train'=>[],'validation'=>[],'test'=>[]];$files=[];$seen=[];
foreach(explode("\n",$text) as $line){
    if(!str_contains($line,' ')){$file='security_'.$line.'.jsonl';continue;}
    [$split,$group,$sev,$n,$relative,$chain,$denied,$sensitive,$label,$anomaly,$risk,$strategy,$case]=explode(' ',$line,13);
    $e=['severity'=>(int)$sev,'count'=>(int)$n,'relative'=>(float)$relative,'chain'=>(bool)$chain,
        'denied'=>(bool)$denied,'sensitive'=>(bool)$sensitive,'group'=>$group];
    $x=SecurityNetwork::features($e);$hash=json_encode($x);
    if(isset($seen[$hash])&&$seen[$hash]!==$split)throw new RuntimeException("Overlapping input: $case");
    $seen[$hash]=$split;
    $r=['id'=>substr(hash('sha256',$case),0,16),'source'=>'synthetic','split'=>$split,'case'=>$case,
        'evidence'=>$e,'x'=>$x,'targets'=>[(int)$label,(int)$anomaly,$risk/100],'strategy'=>$strategy,
        'constraint'=>'Advisory only. Preserve authoritative controls and verify scope before acting.'];
    $files[$file][]=$r;$sets[$split][]=$r;
}
$graph=[];
function edge($a,$rel,$b,$source){global $graph;$graph[]=['from'=>$a,'relation'=>$rel,'to'=>$b,'source'=>$source,'split'=>'reference'];}
foreach(agentInventory()['actions'] as $name=>$meta)edge($name,'guard',in_array($name,SecurityGuardian::OWNER,true)?'owner':(in_array($name,SecurityGuardian::SCOPED,true)?'workspace':'handler'),'api.php static reference');
foreach(bcMicroAiToolCatalog(true) as $tool){
    edge($tool['name'],'permission',$tool['contract']['permission'],'MindKnowledge');
    foreach($tool['contract']['dependencies'] as $dependency)edge($tool['name'],'uses',$dependency,'MindKnowledge');
}
foreach(DigitalMind::DEPENDENCIES as $report=>$inputs)foreach($inputs as $input)edge($report,'depends_on',$input,'DigitalMind declarations only');
foreach([...glob(__DIR__.'/../bill/*.php'),...glob(__DIR__.'/../bill/*.js'),__DIR__.'/../admin.php'] as $path){
    if(str_contains($path,'config.php'))continue;
    $src=file_get_contents($path);
    preg_match_all('~(?:CREATE TABLE IF NOT EXISTS\s+[\x60]?([a-z_0-9]+)|(?:mysqlRequest|databaseRequest|callTool|invokeServer)\(\s*[\x27"]([a-z_.0-9]+))~i',$src,$match,PREG_SET_ORDER);
    foreach($match as $item)edge(basename($path),$item[1]?'declares':'calls',$item[1]?:$item[2],'static reference');
}
foreach(BillCraftSecurityMind::catalog() as $signal=>$info)edge($signal,'affects',$info[0],'SecurityMind');
foreach(['financial-records'=>'ledger','data-export'=>'workspace records','learning'=>'model checkpoints','file-upload'=>'attachments','session-management'=>'workspace access','mcp-tools'=>'tool registry','backup-integrity'=>'recovery data','access-policy'=>'authorization','portal-authentication'=>'portal session','admin-authentication'=>'administrator access'] as $a=>$b)edge($a,'protects',$b,'security classification');
$version=hash('sha256',json_encode(DefenceStore::files()));
$graph=array_values(array_unique($graph,SORT_REGULAR));
foreach($graph as &$edge)$edge['version']=$version;
unset($edge);
$files['security_application_knowledge.jsonl']=$graph;
foreach($files as $f=>$rows)saveSecurity($f,implode("\n",array_map('json_encode',$rows))."\n");
$seed=SecurityNetwork::initial();$net=$seed;
$best=SecurityNetwork::score($seed,$sets['validation']);$winner=$seed;$epoch=0;
for($i=1;$i<=240;$i++){
    $batch=$sets['train'];
    usort($batch,fn($a,$b)=>strcmp(hash('sha256',$a['id'].$i),hash('sha256',$b['id'].$i)));
    $lr=min(.2,.22/(1+$i*.004));
    foreach(array_chunk($batch,8) as $mini)$net=SecurityNetwork::train($net,$mini,$lr);
    $metrics=SecurityNetwork::score($net,$sets['validation']);
    if($metrics['jointLoss']<$best['jointLoss']){$winner=$net;$best=$metrics;$epoch=$i;}
}
$report=['origin'=>'synthetic only','records'=>array_map('count',$files),'splits'=>array_map('count',$sets),'graphVersion'=>$version,'epoch'=>$epoch,
    'validation'=>$best,'initialTest'=>SecurityNetwork::score($seed,$sets['test']),'trainedTest'=>SecurityNetwork::score($winner,$sets['test'])];
saveSecurity('report.json',json_encode($report,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
$payload=['version'=>SecurityNetwork::VERSION,'weights'=>$winner,'replay'=>array_map(fn($r)=>array_intersect_key($r,array_flip(['x','targets','strategy'])),$sets['train']),
    'graph'=>$graph,'revision'=>$version,'source'=>'synthetic'];
$raw=json_encode($payload,JSON_THROW_ON_ERROR);
saveSecurity('seed.json',json_encode(['payload'=>$raw,'mac'=>DefenceStore::mac('security-seed',$raw)],JSON_THROW_ON_ERROR));
echo json_encode($report).PHP_EOL;
