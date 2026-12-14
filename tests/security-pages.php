<?php
if(PHP_SAPI!=='cli')exit;
$argv=['pages','--mysql'];
require __DIR__.'/security-mind.php';
$insert=$pdo->prepare("INSERT INTO billcraft_security_events
 (bucket_start,signal_type,component,event_count,risk_score,action_key,first_seen,last_seen)
 VALUES (DATE_SUB(UTC_TIMESTAMP(),INTERVAL ? HOUR),?,?,1,?,'review_only',UTC_TIMESTAMP(),UTC_TIMESTAMP())");
$catalog=BillCraftSecurityMind::catalog();
$types=array_values(array_diff(array_keys($catalog),['admin_login','backup_export']));
for($i=1;$i<=105;$i++){
    $type=$types[min($i,13)-1];
    $insert->execute([$i,$type,$catalog[$type][0],$catalog[$type][1]]);
    if($i<=21)BillCraftSecurityMind::review($pdo,(int)$pdo->lastInsertId(),'false_positive',1);
}
$seen=[];
for($page=1;$page<=11;$page++){
    $data=BillCraftSecurityMind::dashboard($pdo,$page,2);
    checkSecurityMind(count($data['events'])===($page===11?7:10),'Page length');
    checkSecurityMind(count($data['reviewedModels'])===4,'Independent feedback page');
    foreach($data['events'] as $row){
        checkSecurityMind(!isset($seen[$row['id']]),'Duplicate event');
        $seen[$row['id']]=true;
    }
}
$first=BillCraftSecurityMind::dashboard($pdo,-1,1);
checkSecurityMind(count($first['reviewedModels'])===10&&!array_intersect_key($first['reviewedModels'],$data['reviewedModels']),'Feedback overlap');
checkSecurityMind($first['signalPaging']['current']===1&&count($seen)===107,'Missing events');
$last=BillCraftSecurityMind::dashboard($pdo,999,999);
checkSecurityMind($last['signalPaging']['current']===11&&$last['feedbackPaging']['current']===2,'Invalid page bounds');
echo "PASS 107 events, 14 summaries, independent pages, no duplicates and bounded navigation\n";
