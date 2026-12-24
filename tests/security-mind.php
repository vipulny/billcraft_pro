<?php
declare(strict_types=1);
require __DIR__.'/../bill/SecurityMind.php';

function checkSecurityMind(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

checkSecurityMind(BillCraftSecurityMind::modeForSignalCount(0) === 'normal', 'Normal monitoring mode was not selected.');
checkSecurityMind(BillCraftSecurityMind::modeForSignalCount(2) === 'normal', 'Low signal volume escalated monitoring.');
checkSecurityMind(BillCraftSecurityMind::modeForSignalCount(3) === 'elevated', 'Elevated monitoring mode was not selected.');
checkSecurityMind(BillCraftSecurityMind::modeForSignalCount(12) === 'containment', 'Containment monitoring mode was not selected.');

$unreviewed = BillCraftSecurityMind::reviewedSignalEstimate(0, 0);
checkSecurityMind($unreviewed['samples'] === 0 && $unreviewed['confirmedShare'] === 0.5, 'Unreviewed signals produced a trained result.');
$reviewed = BillCraftSecurityMind::reviewedSignalEstimate(3, 1);
checkSecurityMind($reviewed['samples'] === 4 && abs($reviewed['confirmedShare'] - (4 / 6)) < 1e-12, 'Reviewed signal feedback was not summarized correctly.');

$training=[];
for($i=0;$i<100;$i++){
    $training[]=['signal_type'=>$i%2?'admin_login':'backup_export','reviewed_occurrences'=>1,
        'label'=>$i%2?'confirmed':'false_positive'];
}
$trained=DefenceTriage::fit($training);
checkSecurityMind($trained['mode']==='Active' && $trained['loss']<$trained['reference'],'No improvement on separable fixture');
checkSecurityMind(DefenceTriage::fit(array_slice($training,0,15))['mode']==='Collecting reviews','Activated too early');
$hour='2026-12-13 10:00:00';
$testEvent=['signal_type'=>'admin_login','event_count'=>8,'component'=>'admin-authentication',
    'risk_score'=>75,'review_pending'=>true,'bucket_start'=>$hour,'last_seen'=>$hour,'id'=>1];
$ranked=DefenceTriage::rank([$testEvent],$trained,['admin_login'=>array_fill(0,10,1)],$hour)[0];
checkSecurityMind($ranked['unusual_volume'] && $ranked['review_priority']>90 && $ranked['risk_score']===75,'Priority or policy changed unexpectedly');
for($i=0;$i<64;$i++)$training[]=['signal_type'=>'admin_login','reviewed_occurrences'=>1,'label'=>$i%2?'confirmed':'false_positive'];
checkSecurityMind(DefenceTriage::fit($training)['mode']==='Policy fallback','No fallback after loss of predictive value');

if (in_array('--mysql', $argv, true)) {
    $pdo = new PDO(
        getenv('BC_TEST_DSN') ?: 'mysql:host=127.0.0.1;dbname=test;charset=utf8mb4',
        getenv('BC_TEST_USER') ?: 'root',
        '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    $pdo->exec(
        'CREATE TEMPORARY TABLE billcraft_security_events (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            bucket_start DATETIME NOT NULL,
            signal_type VARCHAR(48) NOT NULL,
            component VARCHAR(32) NOT NULL,
            event_count INT UNSIGNED NOT NULL DEFAULT 0,
            risk_score TINYINT UNSIGNED NOT NULL DEFAULT 0,
            action_key VARCHAR(48) NOT NULL,
            review_status VARCHAR(16) NOT NULL DEFAULT \'pending\',
            reviewed_count INT UNSIGNED NOT NULL DEFAULT 0,
            first_seen DATETIME NOT NULL,
            last_seen DATETIME NOT NULL,
            reviewed_at DATETIME NULL,
            UNIQUE KEY uq_security_event_bucket (bucket_start, signal_type, component),
            INDEX idx_security_events_recent (last_seen),
            INDEX idx_security_events_review (review_status, last_seen)
        ) ENGINE=InnoDB'
    );
    $pdo->exec(
        'CREATE TEMPORARY TABLE billcraft_security_feedback (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            event_id BIGINT UNSIGNED NOT NULL,
            signal_type VARCHAR(48) NOT NULL,
            reviewed_occurrences INT UNSIGNED NOT NULL,
            label VARCHAR(20) NOT NULL,
            reviewer_role VARCHAR(24) NOT NULL DEFAULT \'host-admin\',
            reviewed_at DATETIME NOT NULL,
            INDEX idx_security_feedback_event (event_id, id),
            INDEX idx_security_feedback_time (reviewed_at)
        ) ENGINE=InnoDB'
    );
    for ($i = 0; $i < 12; $i++) {
        BillCraftSecurityMind::recordRateLimit($pdo, 'admin_login');
    }
    BillCraftSecurityMind::recordSignal($pdo, 'backup_export');
    $dashboard = BillCraftSecurityMind::dashboard($pdo);
    checkSecurityMind($dashboard['signalsLastHour'] === 13 && $dashboard['lockoutsLastHour'] === 12 && $dashboard['mode'] === 'containment', 'Operational signals affected lockout-based mode selection.');
    checkSecurityMind(count($dashboard['events']) === 2 && $dashboard['pendingReviews'] === 2, 'Hourly event bucketing failed.');
    $lockoutEvent = array_values(array_filter($dashboard['events'], static fn(array $event): bool => $event['signal_type'] === 'admin_login'))[0] ?? null;
    checkSecurityMind(is_array($lockoutEvent), 'Rate-limit event was not retained separately from operational signals.');
    SecurityLearning::schema($pdo,true);
    BillCraftSecurityMind::review($pdo, (int)$lockoutEvent['id'], 'confirmed',12);
    $reviewedDashboard = BillCraftSecurityMind::dashboard($pdo);
    $reviewedLockout = array_values(array_filter($reviewedDashboard['events'], static fn(array $event): bool => $event['signal_type'] === 'admin_login'))[0] ?? null;
    checkSecurityMind(is_array($reviewedLockout) && !$reviewedLockout['review_pending'], 'Administrator review was not persisted.');
    checkSecurityMind($reviewedDashboard['reviewedModels']['admin_login']['samples'] === 1, 'Reviewed feedback did not update the model summary.');
    BillCraftSecurityMind::recordRateLimit($pdo, 'admin_login');
    checkSecurityMind(BillCraftSecurityMind::dashboard($pdo)['pendingReviews'] === 2, 'New evidence did not invalidate a prior review.');
    checkSecurityMind(!isset(BillCraftSecurityMind::dashboard($pdo)['reviewedModels']['admin_login']), 'Unreviewed evidence counted');
    checkSecurityMind(BillCraftSecurityMind::dashboard($pdo)['triage']['n']===0,'Reopened sample retained in learned weights');
    try {
        BillCraftSecurityMind::review($pdo,(int)$lockoutEvent['id'],'confirmed',12);
        throw new RuntimeException('Stale review accepted');
    } catch (InvalidArgumentException $expected) {
        checkSecurityMind(!$pdo->inTransaction(),'Review lock retained');
    }
    BillCraftSecurityMind::review($pdo,(int)$lockoutEvent['id'],'false_positive',13);
    $model=BillCraftSecurityMind::dashboard($pdo)['reviewedModels']['admin_login'];
    checkSecurityMind($model['samples']===1 && $model['falsePositive']===1,'Superseded review counted');
    echo "Temporary MySQL Security Mind persistence checks passed\n";
}

echo "Security Mind policy and reviewed-feedback checks passed\n";
