<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
define('BILLCRAFT_INTERNAL',true);
require __DIR__.'/digital-mind.php';
function billcraftSchemaCacheKey(PDO $db): ?string {return null;}
function bcPortalStorageDb(): PDO {global $store;return $store;}
$_SESSION += ['bc_portal_account_id'=>1,'billcraft_mysql_server_config'=>['host'=>'test']];
const BILLCRAFT_TABLES=['invoices'=>'fixture_invoices','payments'=>'fixture_payments',
    'customers'=>'fixture_customers','products'=>'fixture_products'];
function quoteColumn($name){return $name;}
function loadRecordById(PDO $pdo,string $table,string $financialYear,string $recordId,bool $forUpdate=false):?array{
    $q=$pdo->prepare("SELECT field_types FROM $table WHERE financial_year=? AND record_id=?");
    $q->execute([$financialYear,$recordId]);
    $raw=$q->fetchColumn();
    if(!is_string($raw))return null;
    $fields=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
    $record=[];
    foreach($fields as $field){
        $value=$field['inlineValue']??null;
        if(($field['type']??'')==='array')$value=json_decode((string)$value,true,32,JSON_THROW_ON_ERROR);
        $record[$field['field']]=$value;
    }
    return $record;
}
$dsn='mysql:host='.(getenv('BILLCRAFT_MYSQL_HOST')?:'127.0.0.1').';port='.(getenv('BILLCRAFT_MYSQL_PORT')?:3306).';charset=utf8mb4';
$connect=fn()=>new PDO($dsn,getenv('BILLCRAFT_MYSQL_USER')?:'root',(string)getenv('BILLCRAFT_MYSQL_PASS'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db=$connect();
$store=$connect();
$schema='bc_live_'.bin2hex(random_bytes(6));
$store->exec("CREATE DATABASE `$schema`");
register_shutdown_function(static fn()=>$store->exec("DROP DATABASE `$schema`"));
$store->exec("USE `$schema`");
$books=$schema.'_books';
$db->exec("CREATE DATABASE `$books`");
register_shutdown_function(static fn()=>$db->exec("DROP DATABASE `$books`"));
$db->exec("USE `$books`");
foreach(BILLCRAFT_TABLES as $table)$db->exec("CREATE TEMPORARY TABLE $table(financial_year VARCHAR(10),record_id VARCHAR(190),field_types LONGTEXT,PRIMARY KEY(financial_year,record_id))");
$invoiceFields=[
    'customer'=>['field'=>'customerId','type'=>'string','inlineValue'=>'cust-fixture'],
    'items'=>['field'=>'items','type'=>'array','inlineValue'=>json_encode([['pid'=>'prod-fixture']])]
];
$db->prepare('INSERT INTO fixture_invoices VALUES(?,?,?)')->execute([$fy,'invoice-fixture',json_encode($invoiceFields)]);
$db->prepare('INSERT INTO fixture_customers VALUES(?,?,?)')->execute([$fy,'cust-fixture','{}']);
$db->prepare('INSERT INTO fixture_products VALUES(?,?,?)')->execute([$fy,'prod-fixture','{}']);
$db->exec("CREATE TEMPORARY TABLE billcraft_audit_trail(id INT PRIMARY KEY,financial_year VARCHAR(10),action_type VARCHAR(20),collection_name VARCHAR(32),record_id VARCHAR(190))");
$db->exec("INSERT INTO billcraft_audit_trail VALUES(1,'$fy','INSERT','invoices','invoice-fixture'),(2,'$fy','UPSERT','payments','missing-fixture'),(3,'FY 2025-26','DELETE','invoices','invoice-fixture')");
$db->exec("CREATE TEMPORARY TABLE billcraft_collection_revision(financial_year VARCHAR(10),table_name VARCHAR(64),revision INT)");
$db->exec("INSERT INTO billcraft_collection_revision VALUES('$fy','fixture_invoices',1)");
$db->exec("CREATE TEMPORARY TABLE billcraft_delta_state(financial_year VARCHAR(10),revision INT,initialized INT,projection_version INT)");
putenv('BILLCRAFT_LEARN_EVENTS=1');
putenv('BILLCRAFT_LEARN_MS=1000');
putenv('BILLCRAFT_LEARN_CPU_MS=1000');
function savedMind($table){
    global $store,$fy;
    $stmt=$store->prepare("SELECT mind_payload FROM billcraft_admin_ai_snapshots WHERE scope_key=? AND module=? AND mind_slot='current'");
    $stmt->execute([bcAiScope($fy),$table]);
    return json_decode($stmt->fetchColumn(),true,128,JSON_THROW_ON_ERROR);
}
$question=['action'=>'mcp_call','tool'=>'chat.ask','args'=>['question'=>'total sales','learnPattern'=>true]];
$token=DigitalMind::receipt($question,$fy,200,true,12,80,1,['result'=>['verifiedTopic'=>'sales']]);
checkMind($token!==null,'Missing pattern');
$question['args']['learnPattern']=false;
checkMind(!DigitalMind::receipt($question,$fy,200,true,12,80,1,['result'=>['verifiedTopic'=>'sales']]),'Opt-out ignored');
for($i=0;$i<12;$i++){
    $res=bcMicroAiRecordLearning($db,$fy,[],[],null,true,$i===0?[$token,$token]:receipts($fy));
    checkMind(empty($res['learningDeferred']),'Unexpected deferral');
}
foreach(LiveMind::TABLES as $name)checkMind($store->query("SELECT COUNT(*) FROM billcraft_admin_ai_snapshots WHERE module='$name'")->fetchColumn()>0,$name);
$changes=savedMind('ai_learning_state')['changes'];
checkMind($changes['cursor']===2&&array_sum($changes['events'])===2&&$changes['invalidations']['gst']===1,'Checkpoint drift');
checkMind(savedMind('ai_calculation_memory')['workspaceRules']===DigitalMind::WORKSPACE_RULES,'Missing workspace rules');
$knowledge=savedMind('ai_knowledge');
checkMind($knowledge['liveRecords']['collections']['invoices']['fields']['customerId']===1,'Live field learning missing');
checkMind($knowledge['liveRecords']['relationships']['invoices.customerId>customers']['resolved']===1,'Customer relation validation missing');
checkMind($knowledge['liveRecords']['relationships']['invoices.items.pid>products']['resolved']===1,'Nested product relation validation missing');
checkMind(!str_contains(json_encode($knowledge),'cust-fixture')&&!str_contains(json_encode($knowledge),'prod-fixture')&&!str_contains(json_encode($knowledge),'invoice-fixture'),'Live learning persisted record identifiers');
$commands=savedMind('ai_command_memory');
checkMind(!str_contains(json_encode($commands),'total sales')&&$commands['commands']['report.sales']['calls']===1,'Pattern leak or duplicate');
$model=savedMind('ai_model_checkpoints')['current'];
checkMind(DigitalMind::receipt(['action'=>'mcp_call','tool'=>'learn.record'],$fy,200,true,1,1,1)===null,'Recursive training event');
$totals=['taxable'=>100,'gst'=>18,'cgst'=>9,'sgst'=>9,'igst'=>0,'rawTotal'=>118,'roundOff'=>0,'total'=>118];
$invoice=['action'=>'calculate_invoice','invoice'=>['items'=>[[]]]];
$good=DigitalMind::receipt($invoice,$fy,200,true,1,1,1,['totals'=>$totals]);
$totals['total']=119;
$badInvoice=DigitalMind::receipt($invoice,$fy,200,true,1,1,1,['totals'=>$totals]);
$prior=json_decode($store->query('SELECT memory_json FROM billcraft_admin_ai_profiles')->fetchColumn(),true)['mind'];
$validState=DigitalMind::learn($prior,[$good],$fy);
checkMind($validState['metrics']['samples']===$prior['metrics']['samples']+1,'Valid preview rejected');
$rolled=DigitalMind::learn($prior,[$badInvoice],$fy);
checkMind($rolled['metrics']['decision']==='invoice reconciliation rollback'&&empty($rolled['replay'])&&($rolled['active']??null)===($prior['previous']??null),'Calculation rollback failed');
checkMind(DigitalMind::valid($model)&&bcMicroAiLoadProfile($db,$fy)['digitalMind']['model']===$model,'Reload mismatch');
putenv('BILLCRAFT_LEARN_MEMORY_MB=1');
checkMind(!empty(bcMicroAiRecordLearning($db,$fy,[],[],null,true,receipts($fy))['learningDeferred']),'Budget ignored');
checkMind(savedMind('ai_model_checkpoints')['current']===$model,'Deferred write');
echo "PASS live training, privacy, checkpoints, replay and deferral\n";
