<?php
if(PHP_SAPI!=='cli')exit;
$argv=['security-learning','--mysql'];
require __DIR__.'/security-mind.php';
putenv('BC_SECURITY_MS=1500');
putenv('BC_SECURITY_CPU_MS=1000');
$queued=$pdo->query("SELECT id,signature FROM ai_security_feedback ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
SecurityLearning::ensureAutoProvisioned($pdo);
checkSecurityMind(count($queued)===2 && $queued===$pdo->query("SELECT id,signature FROM ai_security_feedback ORDER BY id")->fetchAll(PDO::FETCH_ASSOC),'Pending reviews lost during provisioning');
$first=SecurityLearning::tick($pdo);
checkSecurityMind($first['steps']===0,'Open hour trained');

checkSecurityMind(SecurityLearning::scan($pdo)['scored']===1,'Pending app signal not scored');
checkSecurityMind(str_contains(BillCraftSecurityMind::dashboard($pdo)['network'],'Last app scan'),'Dashboard connection failed');
$signature=fn()=>$pdo->query("SELECT signature FROM ai_security_neural_weights WHERE id='shadow'")->fetchColumn();
$before=$signature();
$pdo->exec("UPDATE ai_security_feedback SET payload='changed' WHERE status='pending' ORDER BY id LIMIT 1");
$pdo->exec("UPDATE billcraft_security_events SET bucket_start=UTC_TIMESTAMP()-INTERVAL 2 DAY");
for($i=3;$i<29;$i++){
    $pdo->exec("INSERT INTO billcraft_security_events
        (bucket_start,signal_type,component,event_count,risk_score,action_key,review_status,reviewed_count,first_seen,last_seen)
        VALUES (UTC_TIMESTAMP()-INTERVAL $i DAY,'admin_login','admin-authentication',$i,75,'targeted_rate_limit','pending',0,UTC_TIMESTAMP(),UTC_TIMESTAMP())");
    BillCraftSecurityMind::review($pdo,(int)$pdo->lastInsertId(),$i%2?'confirmed':'false_positive',$i,'limit',$i%2?'contained':'disrupted');
}
for($i=0;$i<4;$i++)$result=SecurityLearning::tick($pdo);
checkSecurityMind($result['rejected']===$first['rejected']+count($queued)&&$result['samples']+$result['holdout']===26,'Rejected or skipped feedback');
checkSecurityMind($result['steps']>0&&$before!==$signature(),'No gradient update');
checkSecurityMind(SecurityLearning::tick($pdo)===$result,'Duplicate learning');
$pdo->exec("UPDATE ai_security_neural_weights SET payload='invalid' WHERE id='shadow'");
checkSecurityMind(SecurityLearning::tick($pdo)['rollbacks']===$result['rollbacks']+1,'Recovery failed');
SecurityLearning::configure($pdo,false,15);
checkSecurityMind(SecurityLearning::cycle($pdo)['status']==='Paused','Paused training ran');
try{SecurityLearning::configure($pdo,true,1);throw new Exception('Invalid schedule accepted');}
catch(InvalidArgumentException){}
checkSecurityMind(SecurityLearning::cycle($pdo,true)['deferred']==='containment','Manual cycle ignored containment');
$pdo->exec("UPDATE billcraft_security_events SET last_seen=UTC_TIMESTAMP()-INTERVAL 2 DAY");
$run=SecurityLearning::cycle($pdo,true);
checkSecurityMind(isset($run['at'])&&$run['added']===0,'Manual cycle duplicated samples');
SecurityLearning::configure($pdo,true,30);
checkSecurityMind(SecurityLearning::schedule($pdo)['minutes']===30,'Settings persistence failed');
checkSecurityMind(SecurityLearning::cycle($pdo)['status']==='Waiting','Interval ignored');
echo "Temporary neural training, isolation and rollback passed\n";
