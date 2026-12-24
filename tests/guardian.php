<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit;
require __DIR__.'/../tools/defence.php';
require_once __DIR__.'/../bill/HumanAccess.php';
$dir=sys_get_temp_dir().'/bc-defence-'.bin2hex(random_bytes(12));
mkdir($dir,0700);
putenv("BILLCRAFT_DEFENCE_DIR=$dir");
register_shutdown_function(static function()use($dir){
    foreach(glob($dir.'/*') as $file)if(is_file($file))unlink($file);
    rmdir($dir);
});
newFile($dir.'/runtime.key',random_bytes(32));
$s=['billcraft_account_authenticated'=>true,'billcraft_account_email'=>'fixture@example.invalid','billcraft_account_database'=>'fixture',
    'billcraft_mysql_database'=>'fixture','billcraft_account_role'=>'admin','billcraft_account_user_type'=>'admin','bc_csrf_token'=>'test-only'];
$t=time();HumanAccess::verified($s,'fixture',$t);
$original=$s;
$customer=$s;$customer['billcraft_account_user_type']='client';$customer['billcraft_account_role']='read_write';
$read=$customer;$read['billcraft_account_role']='read';
$cross=$s;$cross['billcraft_mysql_database']='different';
$payment=['action'=>'save_payment','payment'=>['amount'=>25,'inv'=>'private-invoice']];
$delete=['action'=>'save_delta','deltas'=>[['op'=>'delete','collection'=>'products']]];
$learn=['action'=>'mcp_call','tool'=>'learn.record','args'=>[]];
$cases=[
    [$s,["action"=>"export_sqlite_backup"],"continue"],[$customer,["action"=>"export_sqlite_backup"],"deny"],
    [$cross,["action"=>"export_sqlite_backup"],"deny"],[$read,["action"=>"export_sqlite_backup"],"deny"],
    [$customer,$learn,'deny'],[$customer,['action'=>'export_backup'],'deny'],[$customer,$delete,'deny'],
    [$cross,$payment,'deny'],[$read,$payment,'deny'],[$s,$payment,'continue'],[$s,$learn,'continue'],
    [$s,['action'=>'mcp_batch','tasks'=>[['tool'=>'db.search'],['tool'=>'unknown']]],'deny'],
    [$s,['action'=>'mcp_call','tool'=>'db.report','args'=>['database'=>'other']],'deny'],
    [$s,['action'=>'save_delta','deltas'=>array_fill(0,101,['op'=>'delete'])],'deny'],
    [$s,['action'=>'save_delta','deltas'=>array_fill(0,12,['op'=>'delete'])],'challenge'],
    [$s,['action'=>'save_delta','deltas'=>[['op'=>'upsert','collection'=>'products']]],'continue'],
    [$s,['action'=>'save_payment','payment'=>['inv'=>'test','amount'=>-1]],'deny'],
    [$s,['action'=>'mcp_call','tool'=>'learn.record','args'=>['weights'=>[1]]],'deny']
];
$start=hrtime(true);
insist(SecurityGuardian::publicResult(['rows'=>[['passwordHash'=>'hidden','amount'=>20,'api_key'=>'secret']]])===['rows'=>[['amount'=>20]]],'Response privacy');
insist(DefenceStore::integrity()['status']==='Awaiting owner approval','Baseline created without approval');
$release=hash('sha256',json_encode(DefenceStore::files(),JSON_THROW_ON_ERROR));
putenv('BILLCRAFT_RELEASE_SHA256='.$release);
insist(DefenceStore::integrity()['status']==='Matches trusted release','Release comparison');
putenv('BILLCRAFT_RELEASE_SHA256='.str_repeat('0',64));
insist(DefenceStore::integrity()['status']==='Release fingerprint mismatch','Bad release pin accepted');
putenv('BILLCRAFT_RELEASE_SHA256');
$scope=DefenceStore::scope($s);$expiry=time()+60;
$mac=DefenceStore::mac('hold',"$scope|backup|$expiry");
newFile($dir.'/hold-'.$scope.'-backup.json',json_encode(compact('mac','expiry')));
insist(DefenceStore::hold($scope,'backup')&&!DefenceStore::hold($scope,'accounting')&&!DefenceStore::hold(DefenceStore::scope($cross),'backup'),'Containment scope');
$start=hrtime(true);
for($j=0;$j<100;$j++)foreach($cases as [$state,$request,$expected]){
    $v=SecurityGuardian::inspect($state,$request,$t);
    insist($v['decision']===$expected,'Policy mismatch '.$request['action']);
}
$ms=(hrtime(true)-$start)/1e6;
$reads=$original;
$query=['action'=>'mcp_call','tool'=>'db.search','args'=>[]];
for($i=0;$i<100;$i++)insist(SecurityGuardian::inspect($reads,$query,$t)['decision']==='continue','Early read review');
insist(SecurityGuardian::inspect($reads,$query,$t)['decision']==='challenge','Burst missed');
HumanAccess::verified($reads,'fixture',$t+1);
insist(SecurityGuardian::inspect($reads,$query,$t+2)['decision']==='verified','Burst not verified');
insist(SecurityGuardian::inspect($reads,$query,$t+3)['decision']==='continue','Repeated burst prompt');
$split=$original;
$bulk=['action'=>'save_delta','deltas'=>array_fill(0,50,['op'=>'delete'])];
for($i=0;$i<2;$i++){
    insist(SecurityGuardian::inspect($split,$bulk,$t+$i*2)['decision']==='challenge','Bulk confirmation missing');
    HumanAccess::verified($split,'fixture',$t+$i*2+1);
    insist(SecurityGuardian::inspect($split,$bulk,$t+$i*2+1)['decision']==='verified','Retry counted twice');
}
insist(SecurityGuardian::inspect($split,$delete,$t+4)['signals']===['mass_delete'],'Combined delete limit missed');
insist(SecurityGuardian::inspect($split,$delete,$t+5)['signals']===['session_cooldown'],'Delta ignored pause');
insist(SecurityGuardian::inspect($split,['action'=>'save_delta','deltas'=>[['op'=>'upsert']]],$t+6)['decision']==='continue','Ordinary update paused');
insist(SecurityGuardian::inspect($split,$delete,$t+125)['decision']==='continue','Expired delete limit');
$paused=$original;
SecurityGuardian::inspect($paused,['action'=>'save_delta','deltas'=>array_fill(0,101,['op'=>'delete'])],$t);
insist(SecurityGuardian::inspect($paused,$learn,$t+1)['decision']==='deny','Learning active under pressure');
insist(SecurityGuardian::inspect($paused,$learn,$t+121)['decision']==='continue','Pause failed to expire');
SecurityGuardian::inspect($s,$payment,$t);
insist(SecurityGuardian::inspect($s,$payment,$t+1)['decision']==='challenge','Duplicate signal missing');
HumanAccess::verified($s,'fixture',$t+2);
insist(SecurityGuardian::inspect($s,$payment,$t+3)['decision']==='verified','Step-up failed');
insist(SecurityGuardian::inspect($s,$payment,$t+4)['decision']==='challenge','Reused proof');
SecurityGuardian::inspect($s,['action'=>'client_save'],$t);
$v=SecurityGuardian::inspect($s,['action'=>'export_backup'],$t+4);
insist(in_array('privilege_then_export',$v['signals'],true),'Sequence missing');
$mind=['sourceRevision'=>MindKnowledge::revision(),'metrics'=>['samples'=>3]];
$_SESSION=$original;
$mem=['mind'=>$mind,'mindMac'=>DefenceStore::checkpoint($mind,'FY 2026-27',$original)];
insist(isset(bcMindCurrentPolicy($mem,'FY 2026-27')['mind']),'Checkpoint lost');
insist(!isset(bcMindCurrentPolicy($mem,'FY 2027-28')['mind']),'Scope replay');
$mem['mind']['metrics']['samples']++;
insist(!isset(bcMindCurrentPolicy($mem,'FY 2026-27')['mind']),'Altered memory accepted');
$date=gmdate('Y-m-d');
for($i=0;$i<3;$i++)insist(DefenceStore::audit($original,'save_payment','accounting','accepted',['repeat_payment']),'Append failed');
$log=$dir.'/audit-'.$date.'.jsonl';
$anchor=DefenceStore::checkLog($date);
insist($anchor['events']===3&&!str_contains(file_get_contents($log),'fixture'),'Audit privacy');
file_put_contents($log,str_replace('accepted','modified',file_get_contents($log)));
try{DefenceStore::checkLog($date);throw new LogicException('Altered log accepted');}catch(RuntimeException){}
$key=random_bytes(32);
newFile($dir.'/source',random_bytes(1048673));
packVault($dir.'/source',$dir.'/vault',$key);
$start=hrtime(true);
unpackVault($dir.'/vault',$key,$dir.'/recovered');
$recovery=(hrtime(true)-$start)/1e6;
insist(hash_file('sha256',$dir.'/source')===hash_file('sha256',$dir.'/recovered'),'Recovery failed');
file_put_contents($dir.'/vault',substr(file_get_contents($dir.'/vault'),0,-1));
try{unpackVault($dir.'/vault',$key,$dir.'/invalid');throw new LogicException('Truncated vault accepted');}catch(RuntimeException){}
insist(!file_exists($dir.'/invalid'),'Unverified plaintext published');
echo json_encode(['passedCases'=>count($cases),'policyEvaluations'=>100*count($cases),'policyTotalMs'=>$ms,
    'recoveryBytes'=>1048673,'recoveryMs'=>$recovery,'fixture'=>'isolated PHP checks, no MySQL or network timing']).PHP_EOL;
