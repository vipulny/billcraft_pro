<?php
if(PHP_SAPI!=='cli')exit;
$argv=['routing','--mysql'];
require __DIR__.'/security-mind.php';
putenv('BC_SECURITY_MS=1500');
putenv('BC_SECURITY_CPU_MS=1000');
SecurityLearning::ensureAutoProvisioned($pdo);
SecurityLearning::tick($pdo);
BillCraftSecurityMind::recordSignal($pdo,'model_quarantine');
$before=$pdo->query('SELECT COUNT(*) FROM billcraft_security_feedback')->fetchColumn();
$result=SecurityLearning::scan($pdo);
checkSecurityMind($result['closed']===1&&$result['escalated']===1,'Incorrect AI classification');
checkSecurityMind(SecurityLearning::scan($pdo)['scored']===0,'Repeated decision');
$ai=BillCraftSecurityMind::dashboard($pdo,1,1,'ai');
$owner=BillCraftSecurityMind::dashboard($pdo,1,1,'owner');
checkSecurityMind(count($ai['events'])===1&&$ai['events'][0]['signal_type']==='backup_export','AI view');
checkSecurityMind(count($owner['events'])===1&&$owner['events'][0]['signal_type']==='model_quarantine','Owner view');
checkSecurityMind($pdo->query('SELECT COUNT(*) FROM billcraft_security_feedback')->fetchColumn()===$before,'Self labeling');
checkSecurityMind(!empty($ai['events'][0]['decision_reason']),'Missing decision reason');
for($i=0;$i<7;$i++)BillCraftSecurityMind::recordSignal($pdo,'backup_export');
checkSecurityMind(SecurityLearning::scan($pdo)['escalated']===1,'New volume did not reopen');
BillCraftSecurityMind::recordSignal($pdo,'session_revoked');
checkSecurityMind(SecurityLearning::scan($pdo)['closed']===1,'Routine session');
$row=BillCraftSecurityMind::dashboard($pdo,1,1,'ai')['events'][0];
BillCraftSecurityMind::review($pdo,(int)$row['id'],'false_positive',1);
checkSecurityMind(BillCraftSecurityMind::dashboard($pdo,1,1,'ai')['events']===[],'Owner override');
echo "PASS AI closure, owner escalation, recheck, signed reason, correction and feedback isolation\n";
require_once __DIR__.'/../bill/SecurityGuardian.php';
$score=static fn($type,$n)=>SecurityLearning::criticalRisk($pdo,$type,$n);
$state=[];
$challenge=['decision'=>'challenge','resource'=>'backup','signals'=>['privilege_then_export','export_burst']];
for($i=1;$i<=8;$i++){
    $verdict=SecurityGuardian::neuralVerdict($state,$challenge,100+$i,$score);
    if($i===1)checkSecurityMind($verdict===$challenge,'Early block');
}
checkSecurityMind($verdict['decision']==='deny'&&in_array('neural_denied',$verdict['signals'],true),'Champion did not block');
checkSecurityMind($state['pauseUntil']===228 && $state['deniedAt']===108,'Critical verdict did not pause sensitive operations');
$verified=['decision'=>'verified']+$challenge;
checkSecurityMind(SecurityGuardian::neuralVerdict($state,$verified,109,$score)['decision']==='deny','Critical retry accepted');
checkSecurityMind(count($state['risk_privilege_then_export'])===8,'Retry counted twice');
foreach(['deny','continue'] as $decision){
    $input=['decision'=>$decision]+$challenge;
    checkSecurityMind(SecurityGuardian::neuralVerdict($state,$input,110,$score)===$input,'Policy overridden');
}
$single=['signals'=>['privilege_then_export']]+$challenge;
checkSecurityMind(SecurityGuardian::neuralVerdict($state,$single,111,$score)===$single,'Uncorroborated block');
checkSecurityMind(SecurityGuardian::neuralVerdict($state,$challenge,500,$score)===$challenge,'Stale history');
BillCraftSecurityMind::recordSignal($pdo,'neural_denied');
checkSecurityMind(SecurityLearning::scan($pdo)['escalated']===1,'Blocked operation missing from owner review');
// Exercise the actual portable model in isolation from the incident fixtures above.
$pdo->exec('DELETE FROM billcraft_security_events');
foreach(['guardian_challenge','automation_challenge'] as $signal){
    for($i=0;$i<3;$i++)BillCraftSecurityMind::recordSignal($pdo,$signal);
}
checkSecurityMind(SecurityLearning::scan($pdo,true)['closed']===2,'Routine verification vectors did not close');
$first=$pdo->query("SELECT id FROM billcraft_security_events WHERE signal_type='guardian_challenge'")->fetchColumn();
BillCraftSecurityMind::review($pdo,(int)$first,'confirmed',3);
BillCraftSecurityMind::recordSignal($pdo,'guardian_challenge');
checkSecurityMind(SecurityLearning::scan($pdo)['escalated']===1,'Confirmed owner feedback ignored');
BillCraftSecurityMind::recordSignal($pdo,'automation_challenge');
BillCraftSecurityMind::recordSignal($pdo,'model_quarantine');
checkSecurityMind(SecurityLearning::scan($pdo)['escalated']===2,'Co-occurring severe signal ignored');
checkSecurityMind(SecurityLearning::scan($pdo,true)['closed']===0,'Backlog ignored veto');
echo "PASS routine review vectors, owner veto and correlated incident\n";

// Simulate a previously flagged burst of session ends, then remove the synthetic incident.
for($i=0;$i<4;$i++)BillCraftSecurityMind::recordSignal($pdo,'session_revoked');
checkSecurityMind(SecurityLearning::scan($pdo)['escalated']===1,'Incident did not veto session vector');
$pdo->exec("DELETE FROM billcraft_security_events WHERE signal_type='model_quarantine'");
checkSecurityMind(SecurityLearning::scan($pdo,true)['closed']===1,'Routine backlog was not revisited');
checkSecurityMind(SecurityLearning::scan($pdo,true)['scored']===0,'Backlog was repeated');
echo "PASS bounded review of signed backlog decisions\n";
$pdo->exec("UPDATE ai_security_neural_weights SET payload='invalid' WHERE id='champion'");
for($i=0;$i<3;$i++)$fallback=SecurityGuardian::neuralVerdict($state,$challenge,501+$i,$score);
checkSecurityMind($fallback===$challenge,'Invalid model disabled verification');
echo "PASS live neural verdict, expiry, review and invalid model fallback\n";
