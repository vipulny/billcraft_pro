<?php
declare(strict_types=1);
require_once __DIR__.'/DefenceTriage.php';
require_once __DIR__.'/DefenceStore.php';
require_once __DIR__.'/SecurityLearning.php';
require_once __DIR__.'/AutonomousIntelligence.php';

final class BillCraftSecurityMind
{
    private const POLICY_VERSION = 'security-mind-v6';
    private const SIGNALS = [
        'privilege_then_export'=>['data-export',75,'Privilege change followed by export challenge','review_only'],
        'settings_then_post'=>['financial-records',65,'Settings change followed by posting challenge','review_only'],
        'denial_then_sensitive'=>['access-policy',80,'Denied request followed by sensitive operation challenge','review_only'],
        'guardian_denied'=>['access-policy',75,'Guardian refused an operation','existing_access_control'],
        'neural_denied'=>['access-policy',95,'Neural risk check blocked a sensitive operation','existing_access_control'],
        'guardian_challenge'=>['human-verification',50,'Sensitive action requires verification','review_only'],
        'payment_review'=>['financial-records',65,'Similar payment submitted again','review_only'],
        'large_response'=>['data-export',55,'Large workspace response','review_only'],
        'model_quarantine'=>['learning',80,'Checkpoint failed integrity verification','review_only'],
        'decoy_access'=>['isolated-decoy',65,'Isolated decoy contacted','review_only'],
        'automation_challenge' => ['human-verification', 45, 'Repeat browser verification required', 'review_only'],
        'login_ip' => ['portal-authentication', 45, 'Portal login lockout', 'targeted_rate_limit'],
        'login_account' => ['portal-authentication', 65, 'Account-specific failed sign-in limit', 'targeted_rate_limit'],
        'register_ip' => ['registration', 35, 'Registration lockout', 'targeted_rate_limit'],
        'host_probe' => ['workspace-database', 55, 'Workspace database probe lockout', 'targeted_rate_limit'],
        'forgot_ip' => ['account-recovery', 60, 'Account recovery lockout', 'targeted_rate_limit'],
        'recovery_ip' => ['account-recovery', 70, 'Recovery verification lockout', 'targeted_rate_limit'],
        'admin_login' => ['admin-authentication', 75, 'Administrator login lockout', 'targeted_rate_limit'],
        'admin_forgot' => ['admin-recovery', 80, 'Administrator recovery lockout', 'targeted_rate_limit'],
        'attachment_rejected' => ['file-upload', 40, 'Rejected support attachment', 'review_only'],
        'backup_import' => ['backup-restore', 45, 'Backup import completed', 'review_only'],
        'backup_export' => ['data-export', 30, 'Accounting backup exported', 'review_only'],
        'mcp_denied' => ['mcp-tools', 60, 'MCP tool authorization denied', 'existing_access_control'],
        'session_revoked' => ['session-management', 35, 'Account session ended', 'existing_session_control'],
        'financial_delete' => ['financial-records', 50, 'Financial record deletion audited', 'existing_audit_trail'],
        'backup_integrity_failed' => ['backup-integrity', 70, 'Backup integrity check failed', 'review_only'],
    ];

    public static function catalog():array {return self::SIGNALS;}
    public static function policyVersion():string {return self::POLICY_VERSION;}

    public static function ensureSchema(PDO $pdo): void
    {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS billcraft_security_events (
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS billcraft_security_feedback (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                event_id BIGINT UNSIGNED NOT NULL,
                signal_type VARCHAR(48) NOT NULL,
                reviewed_occurrences INT UNSIGNED NOT NULL,
                label VARCHAR(20) NOT NULL,
                reviewer_role VARCHAR(24) NOT NULL DEFAULT \'host-admin\',
                reviewed_at DATETIME NOT NULL,
                INDEX idx_security_feedback_event (event_id, id),
                INDEX idx_security_feedback_time (reviewed_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    }

    public static function recordRateLimit(PDO $pdo, string $scope): void
    {
        if (!isset(self::SIGNALS[$scope]) || self::SIGNALS[$scope][3] !== 'targeted_rate_limit') {
            throw new InvalidArgumentException('Unrecognized security rate-limit signal scope.');
        }
        self::record($pdo, $scope);
    }

    public static function recordSignal(PDO $pdo, string $signal): void
    {
        if (!isset(self::SIGNALS[$signal]) || self::SIGNALS[$signal][3] === 'targeted_rate_limit') {
            throw new InvalidArgumentException('Unrecognized operational security signal.');
        }
        self::record($pdo, $signal);
    }

    private static function record(PDO $pdo, string $signal): void
    {
        [$component, $riskScore, , $actionKey] = self::SIGNALS[$signal];
        $bucketStart = gmdate('Y-m-d H:00:00', intdiv(time(), 3600) * 3600);
        $stmt = $pdo->prepare(
            'INSERT INTO billcraft_security_events
                (bucket_start, signal_type, component, event_count, risk_score, action_key, review_status, reviewed_count, first_seen, last_seen)
             VALUES (?, ?, ?, 1, ?, ?, \'pending\', 0, UTC_TIMESTAMP(), UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE
                event_count = LEAST(event_count + 1, 1000000),
                risk_score = GREATEST(risk_score, VALUES(risk_score)),
                action_key = VALUES(action_key),
                review_status = \'pending\',
                last_seen = UTC_TIMESTAMP()'
        );
        $stmt->execute([$bucketStart, $signal, $component, $riskScore, $actionKey]);
        $pdo->exec('DELETE FROM billcraft_security_events WHERE bucket_start < UTC_TIMESTAMP() - INTERVAL 90 DAY LIMIT 1000');
        $pdo->exec('DELETE FROM billcraft_security_feedback WHERE reviewed_at < UTC_TIMESTAMP() - INTERVAL 90 DAY LIMIT 1000');
    }

    public static function modeForSignalCount(int $signalCount): string
    {
        if ($signalCount >= 12) {
            return 'containment';
        }
        if ($signalCount >= 3) {
            return 'elevated';
        }
        return 'normal';
    }

    public static function reviewedSignalEstimate(int $confirmed, int $falsePositive): array
    {
        $confirmed = max(0, $confirmed);
        $falsePositive = max(0, $falsePositive);
        $samples = $confirmed + $falsePositive;
        return [
            'samples' => $samples,
            'confirmed' => $confirmed,
            'falsePositive' => $falsePositive,
            'confirmedShare' => ($confirmed + 1) / ($samples + 2),
        ];
    }

    private static function page(int $requested,int $total):array
    {
        $pages=max(1,(int)ceil($total/10));
        $current=max(1,min($pages,$requested));
        $offset=($current-1)*10;
        return compact('total','pages','current','offset');
    }

    public static function dashboard(PDO $pdo,int $signalPage=1,int $feedbackPage=1,string $queue='all'): array
    {
        $summary = $pdo->query(
            'SELECT COALESCE(SUM(event_count), 0) AS signal_count,
                    COALESCE(MAX(risk_score), 0) AS highest_risk,
                    COALESCE(SUM(CASE WHEN action_key = \'targeted_rate_limit\' THEN event_count ELSE 0 END), 0) AS lockout_count
             FROM billcraft_security_events
             WHERE last_seen >= UTC_TIMESTAMP() - INTERVAL 1 HOUR'
        )->fetch(PDO::FETCH_ASSOC) ?: [];
        $signalCount = (int)($summary['signal_count'] ?? 0);
        $lockoutCount = (int)($summary['lockout_count'] ?? 0);

        $totals=$pdo->query("SELECT COUNT(*) AS total,SUM(review_status='owner_review') AS owner_count,
            SUM(review_status='ai_confirmed') AS ai_count,SUM(review_status='pending') AS waiting
            FROM billcraft_security_events")->fetch(PDO::FETCH_ASSOC);
        $queueCounts=['owner'=>(int)$totals['owner_count'],'ai'=>(int)$totals['ai_count'],'all'=>(int)$totals['total']];
        $filter=match($queue){
            'owner'=>"review_status='owner_review'",
            'ai'=>"review_status='ai_confirmed'",
            default=>'1=1'
        };
        if(!isset($queueCounts[$queue]))$queue='all';
        $pendingReviews=$queueCounts['owner']+(int)$totals['waiting'];
        $signalPaging=self::page($signalPage,$queueCounts[$queue]);
        $feedback = $pdo->query(
            'SELECT latest.signal_type, latest.label, latest.reviewed_occurrences
             FROM billcraft_security_feedback AS latest
             INNER JOIN (
                SELECT event_id, MAX(id) AS latest_id
                FROM billcraft_security_feedback
                GROUP BY event_id
             ) AS newest ON newest.latest_id = latest.id
             INNER JOIN billcraft_security_events AS reviewed
               ON reviewed.id = latest.event_id AND reviewed.signal_type = latest.signal_type
              AND reviewed.reviewed_count = reviewed.event_count
              AND reviewed.review_status = latest.label
              AND latest.reviewed_occurrences = reviewed.event_count
             WHERE latest.reviewed_at >= UTC_TIMESTAMP() - INTERVAL 90 DAY
             ORDER BY latest.reviewed_at, latest.id'
        )->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $models = $counts = [];
        foreach ($feedback as $row) {
            $key=$row['signal_type'];
            $counts[$key]??=['confirmed'=>0,'false_positive'=>0];
            if(isset($counts[$key][$row['label']]))$counts[$key][$row['label']]++;
        }
        foreach($counts as $key=>$values)$models[$key]=self::reviewedSignalEstimate($values['confirmed'],$values['false_positive']);
        ksort($models);
        $feedbackPaging=self::page($feedbackPage,count($models));
        $models=array_slice($models,$feedbackPaging['offset'],10,true);
        $triage=DefenceTriage::fit(array_slice($feedback,-512));
        $hour=gmdate('Y-m-d H:00:00');
        $history=[];
        $past=$pdo->prepare('SELECT signal_type,event_count FROM billcraft_security_events
            WHERE bucket_start >= DATE_SUB(?, INTERVAL 14 DAY) AND bucket_start < ?
            AND review_status = \'false_positive\' AND reviewed_count=event_count');
        $past->execute([$hour,$hour]);
        while($r=$past->fetch(PDO::FETCH_ASSOC))$history[$r['signal_type']][]=(int)$r['event_count'];
        $fields='id,bucket_start,signal_type,component,event_count,risk_score,action_key,review_status,reviewed_count,last_seen';
        $pending="(review_status IN ('pending','owner_review') OR reviewed_count<event_count)";
        $offset=$signalPaging['offset'];
        $events=[];
        $limits=DefenceTriage::limits($history);
        if($queue!=='ai'&&$offset<$pendingReviews && ($triage['mode']==='Active'||$limits)){
            // Preserve global priority even when learned boosts move a row across pages.
            // Keep only IDs per priority in descending timestamp order.
            $rows=$pdo->query("SELECT id,bucket_start,signal_type,component,event_count,risk_score,last_seen
                FROM billcraft_security_events WHERE $filter AND $pending ORDER BY last_seen DESC,id DESC");
            $bins=[];
            while($row=$rows->fetch(PDO::FETCH_ASSOC)){
                $priority=DefenceTriage::priority($row+['review_pending'=>true],$triage,$limits,$hour);
                $bins[$priority['review_priority']][]=$row['id'];
            }
            krsort($bins);
            $ids=[];
            foreach($bins as $group){
                $ids=array_merge($ids,array_slice($group,$offset,10-count($ids)));
                $offset=max(0,$offset-count($group));
                if(count($ids)===10)break;
            }
            if($ids){
                $marks=implode(',',array_fill(0,count($ids),'?'));
                $query=$pdo->prepare("SELECT $fields FROM billcraft_security_events WHERE id IN ($marks)");
                $query->execute($ids);
                $events=$query->fetchAll(PDO::FETCH_ASSOC);
            }
            $remaining=10-count($events);
            if($remaining)$events=array_merge($events,$pdo->query("SELECT $fields FROM billcraft_security_events
                WHERE $filter AND NOT $pending ORDER BY risk_score DESC,last_seen DESC,id DESC LIMIT $remaining")->fetchAll(PDO::FETCH_ASSOC));
        }else{
            $events=$pdo->query("SELECT $fields FROM billcraft_security_events WHERE $filter
                ORDER BY $pending DESC,risk_score DESC,last_seen DESC,id DESC LIMIT 10 OFFSET $offset")->fetchAll(PDO::FETCH_ASSOC);
        }
        foreach ($events as &$event) {
            $event['signal_label'] = self::SIGNALS[(string)$event['signal_type']][2] ?? 'Security signal';
            $event['review_pending'] = in_array($event['review_status'],['pending','owner_review'],true)
                || (int)$event['reviewed_count'] < (int)$event['event_count'];
        }
        unset($event);
        $events=DefenceTriage::rank($events,$triage,$history,$hour);
        unset($triage['weights'],$triage['support']);

        $mode = self::modeForSignalCount($lockoutCount);
        $integrity = DefenceStore::integrity();
        $temporal = FailureIsolator::runIsolated('security_ai', static function () use ($events): array {
            $seq = array_map(static fn(array $ev): array => [
                'ts' => strtotime((string)($ev['last_seen'] ?? '') . ' UTC') ?: time(),
                'type' => (string)($ev['signal_type'] ?? ''),
                'component' => (string)($ev['component'] ?? ''),
            ], $events);
            return TemporalIntelligence::analyzeEventSequence($seq);
        }, ['orderedCount' => 0, 'detectedChains' => [], 'rapidBurst' => false]);
        $budget = AdaptiveResourceBudgeter::allocate(['securityMode' => $mode]);
        $diag = FailureIsolator::runIsolated('security_ai', static fn(): array =>
            SelfDiagnosisEngine::diagnose([], [], [
                'defenceStoreOnline' => !str_contains((string)($integrity['status'] ?? ''), 'unavailable'),
            ]), ['status' => 'degraded', 'issues' => []]);

        return [
            'policyVersion' => self::POLICY_VERSION,
            'network'=>SecurityLearning::dashboard($pdo,$events),
            'integrity'=>$integrity,
            'lastCanary'=>DefenceStore::lastCanary(),
            'mode' => $mode,
            'signalsLastHour' => $signalCount,
            'lockoutsLastHour' => $lockoutCount,
            'highestRisk' => (int)($summary['highest_risk'] ?? 0),
            'pendingReviews' => $pendingReviews,
            'queue'=>$queue,'queueCounts'=>$queueCounts,'waiting'=>(int)$totals['waiting'],
            'events' => $events,
            'signalPaging'=>$signalPaging,
            'feedbackPaging'=>$feedbackPaging,
            'reviewedModels' => $models,
            'triage'=>$triage,
            'temporalAnalysis' => $temporal['value'],
            'resourceBudget' => $budget,
            'selfDiagnosis' => $diag['value'],
            'enforcement' => 'Existing targeted rate limits remain authoritative; mode changes do not disable business operations.',
        ];
    }

    public static function review(PDO $pdo, int $eventId, string $label, int $displayedCount,string $action='',string $outcome='unknown'): void
    {
        if(!in_array($outcome,['unknown','contained','recovered','ineffective','disrupted'],true)
            ||(($action!==''||$outcome!=='unknown')&&!in_array($action,SecurityNetwork::ACTIONS,true))){
            throw new InvalidArgumentException('Select the actual response for a known outcome.');
        }
        if ($eventId < 1 || !in_array($label, ['confirmed', 'false_positive'], true)) {
            throw new InvalidArgumentException('Choose a valid security event and review label.');
        }
        $pdo->beginTransaction();
        try {
            $select = $pdo->prepare(
                'SELECT signal_type, bucket_start, event_count, reviewed_count, review_status
                 FROM billcraft_security_events
                 WHERE id = ?
                 FOR UPDATE'
            );
            $select->execute([$eventId]);
            $event = $select->fetch(PDO::FETCH_ASSOC);
            if (!is_array($event)) {
                throw new InvalidArgumentException('Security event no longer exists.');
            }
            $occurrences = (int)$event['event_count'];
            if ($occurrences !== $displayedCount || !isset(self::SIGNALS[$event['signal_type']])) {
                throw new InvalidArgumentException('The security signal changed. Review the latest occurrences before submitting.');
            }
            if ($occurrences < 1 || ($event['review_status']!=='ai_confirmed' && $occurrences <= (int)$event['reviewed_count'])) {
                throw new InvalidArgumentException('This event bucket has already been reviewed.');
            }
            $update = $pdo->prepare(
                'UPDATE billcraft_security_events
                 SET review_status = ?, reviewed_count = ?, reviewed_at = UTC_TIMESTAMP()
                 WHERE id = ?'
            );
            $update->execute([$label, $occurrences, $eventId]);
            $insert = $pdo->prepare(
                'INSERT INTO billcraft_security_feedback
                    (event_id, signal_type, reviewed_occurrences, label, reviewer_role, reviewed_at)
                 VALUES (?, ?, ?, ?, \'host-admin\', UTC_TIMESTAMP())'
            );
            $insert->execute([$eventId, (string)$event['signal_type'], $occurrences, $label]);
            try{
                SecurityLearning::enqueue($pdo,(int)$pdo->lastInsertId(),$eventId,$event['signal_type'],$event['bucket_start'],$occurrences,$label,$action,$outcome);
            }catch(Throwable){error_log('Security review excluded from neural queue');}
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
    }
}
