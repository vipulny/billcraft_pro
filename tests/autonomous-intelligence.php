<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    exit;
}

define('BILLCRAFT_INTERNAL', true);
require_once __DIR__ . '/../bill/micro_ai_api.php';
require_once __DIR__ . '/../bill/SecurityMind.php';
require_once __DIR__ . '/../bill/SecurityGuardian.php';

function assertTrue(bool $cond, string $msg): void
{
    if (!$cond) {
        throw new RuntimeException('Assertion failed: ' . $msg);
    }
}

$fy = 'FY 2026-27';
$_SESSION = [
    'bc_mind_key' => bin2hex(random_bytes(32)),
    'billcraft_mysql_database' => 'test',
    'billcraft_account_role' => 'admin',
    'billcraft_account_user_type' => 'admin',
    'billcraft_account_authenticated' => true,
];

// 1. Goal-Oriented Intelligence
$plan = AutonomousPlanner::planGoal('diagnose ai and reconcile books and show gst pnl', [
    'isAdmin' => true,
    'dbConnected' => true,
    'fy' => $fy,
]);
assertTrue($plan['feasible'] === true && $plan['subtaskCount'] >= 4, 'Compound goal decomposition failed');
assertTrue(in_array('financial_reconciliation', $plan['detectedGoals'], true), 'Missing reconciliation goal');
assertTrue(in_array('autonomous_self_diagnosis', $plan['detectedGoals'], true), 'Missing self-diagnosis goal');
$ownerPlan = AutonomousPlanner::planGoal('heal database', ['isAdmin' => false, 'dbConnected' => true, 'fy' => $fy]);
assertTrue($ownerPlan['feasible'] === false && count($ownerPlan['blockedReasons']) > 0, 'Non-admin heal plan should be infeasible');

// 2. Multi-Step Reasoning + Checkpoint Resume
$calls = [];
$failOnce = true;
$firstRun = AutonomousPlanner::executePlan($plan, static function (array $step) use (&$calls, &$failOnce) {
    $calls[] = $step['id'];
    if ($step['id'] === 'step_reconcile' && $failOnce) {
        $failOnce = false;
        throw new RuntimeException('503 temporary timeout');
    }
    return ['ok' => true, 'step' => $step['id']];
});
assertTrue($firstRun['ok'] === false && $firstRun['failedStep'] === 'step_reconcile', 'Expected step_reconcile failure');
assertTrue($firstRun['error']['category'] === 'transient', 'Expected transient classification');
assertTrue(!empty($firstRun['checkpoint']['completed']['step_counts']), 'Step 1 checkpoint should be saved');
$resumed = AutonomousPlanner::executePlan($plan, static function (array $step) use (&$calls) {
    $calls[] = 'resume:' . $step['id'];
    return ['ok' => true, 'step' => $step['id']];
}, $firstRun['checkpoint']);
assertTrue($resumed['ok'] === true, 'Resumed plan should complete');
assertTrue(!in_array('resume:step_counts', $calls, true), 'Resumed plan must not re-run checkpointed step_counts');
assertTrue(in_array('resume:step_reconcile', $calls, true), 'Resumed plan must run failed step_reconcile');

// 3. Decision Verification Engine (fast path vs deep verification)
$fast = DecisionVerifier::verify(['tool' => 'db.search', 'purpose' => 'read', 'requiresDb' => true], [
    'role' => 'read', 'isAdmin' => false, 'authenticated' => true, 'dbConnected' => true,
]);
assertTrue($fast['approved'] === true && $fast['path'] === 'fast_path', 'Verified read should use fast_path');
$blockedWrite = DecisionVerifier::verify([
    'tool' => 'save_invoice', 'purpose' => 'transaction', 'mutates' => true, 'idempotencyChecked' => false,
], ['role' => 'admin', 'isAdmin' => true, 'authenticated' => true, 'dbConnected' => true]);
assertTrue($blockedWrite['approved'] === false && $blockedWrite['path'] === 'deep_verification', 'Unchecked financial tx must be blocked');
$protectedArg = DecisionVerifier::verify([
    'tool' => 'learn.record', 'args' => ['financialFormulas' => 'tamper'],
], ['role' => 'admin', 'isAdmin' => true, 'authenticated' => true, 'dbConnected' => true]);
assertTrue($protectedArg['approved'] === false, 'Protected field modification must be blocked');

// 4. Conflict Resolution Intelligence (Guardian non-overridable)
$cGuardian = ConflictResolver::resolve(
    ['action' => 'optimize.auto_heal', 'isOptimization' => true],
    ['mode' => 'normal', 'riskScore' => 10],
    ['decision' => 'deny']
);
assertTrue($cGuardian['winner'] === 'guardian' && $cGuardian['guardianOverridable'] === false, 'Guardian must win and never be overridable');
$cIntegrity = ConflictResolver::resolve(
    ['action' => 'learn.record', 'isOptimization' => true],
    ['mode' => 'normal', 'riskScore' => 5],
    ['decision' => 'continue'],
    ['financialIntegrityMismatch' => true]
);
assertTrue($cIntegrity['winner'] === 'financial_integrity', 'Financial integrity must override optimization');
$cContainment = ConflictResolver::resolve(
    ['action' => 'learn.record', 'isOptimization' => true],
    ['mode' => 'containment', 'riskScore' => 85],
    ['decision' => 'continue']
);
assertTrue($cContainment['winner'] === 'security_policy' && $cContainment['allowedOutcome'] === 'defer_optimization', 'Containment must defer optimization');

// 5. Autonomous Self-Diagnosis
$badNet = SecurityNetwork::initial();
$badNet['hidden'][0][0] = 999.0; // out of bounds
$diag = SelfDiagnosisEngine::diagnose(
    ['active' => ['width' => 4, 'revision' => 1, 'w' => [], 'v' => [], 'digest' => 'bad'], 'sourceRevision' => 'old-rev'],
    ['shadow' => $badNet, 'champion' => SecurityNetwork::initial(), 'drift' => true],
    ['sourceRevision' => MindKnowledge::revision(), 'defenceStoreOnline' => false, 'dbThreads' => 10, 'avgLatencyMs' => 600.0]
);
$domains = array_column($diag['issues'], 'domain');
assertTrue($diag['status'] === 'critical', 'Expected critical diagnosis');
assertTrue(in_array('corrupted_memory', $domains, true), 'Corrupted memory not detected');
assertTrue(in_array('outdated_knowledge', $domains, true), 'Outdated knowledge not detected');
assertTrue(in_array('prediction_errors', $domains, true), 'Prediction errors not detected');
assertTrue(in_array('inefficient_plans', $domains, true), 'Inefficient plans not detected');
assertTrue(in_array('dependency_failures', $domains, true), 'Dependency failures not detected');

// 6. Intelligent Error Recovery (5 categories + financial idempotency)
assertTrue(ErrorRecoveryEngine::classify(['status' => 503, 'message' => 'Service unavailable'])['category'] === 'transient', '503 transient');
assertTrue(ErrorRecoveryEngine::classify(['status' => 403, 'message' => 'Forbidden'])['category'] === 'permission', '403 permission');
assertTrue(ErrorRecoveryEngine::classify(['status' => 400, 'message' => 'Bad input'])['category'] === 'permanent', '400 permanent');
assertTrue(ErrorRecoveryEngine::classify(['status' => 409, 'message' => 'Digest mismatch'])['category'] === 'data', '409 data');
assertTrue(ErrorRecoveryEngine::classify(['status' => 500, 'message' => 'Memory budget exceeded'])['category'] === 'resource', 'resource error');
$finErr = ErrorRecoveryEngine::classify(['status' => 504, 'message' => 'Gateway timeout'], ['isFinancialWrite' => true, 'idempotencyVerified' => false]);
assertTrue($finErr['retryAllowed'] === false && $finErr['strategy'] === 'verify_transaction_status_and_idempotency_first', 'Financial write must verify idempotency before retry');

// 7. Knowledge Verification Intelligence
$rev = MindKnowledge::revision();
$store = [];
$resAuth = KnowledgeVerifier::mergeSafely($store, 'financial_formulas', ['source' => 'heuristic_inference', 'value' => 'bad'], $rev);
assertTrue($resAuth['accepted'] === false && $resAuth['reason'] === 'authoritative_key_protected', 'Authoritative key must be protected');
$resVer = KnowledgeVerifier::mergeSafely($store, 'gst_policy', ['source' => 'signed_server_receipt', 'verified' => true, 'version' => $rev, 'updatedAt' => time()], $rev);
assertTrue($resVer['accepted'] === true, 'Verified knowledge merge failed');
$store = $resVer['store'];
$resInf = KnowledgeVerifier::mergeSafely($store, 'gst_policy', ['source' => 'heuristic_inference', 'inferred' => true, 'version' => $rev, 'updatedAt' => time()], $rev);
assertTrue($resInf['accepted'] === false, 'Inferred knowledge must not overwrite verified knowledge');

// 8. Temporal Intelligence
$tCtx = TemporalIntelligence::analyzeDateContext('FY 2026-27', '2025-05-01', '2026-12-13', time() - 2000, 1800, time() - 10, 300);
assertTrue($tCtx['transactionPeriodRelation'] === 'prior_fy_historical', 'Prior FY detection failed');
assertTrue($tCtx['session']['valid'] === false && $tCtx['cache']['fresh'] === true, 'Session/cache temporal check failed');
$part = TemporalIntelligence::partitionKnowledgeByDate([
    'old_tax' => ['effectiveFrom' => '2020-04-01', 'effectiveTo' => '2025-03-31'],
    'cur_tax' => ['effectiveFrom' => '2025-04-01', 'effectiveTo' => '2027-03-31'],
    'next_tax' => ['effectiveFrom' => '2027-04-01'],
], '2026-12-13');
assertTrue(isset($part['historical']['old_tax'], $part['current']['cur_tax'], $part['future']['next_tax']), 'Temporal partitioning failed');
$seq = TemporalIntelligence::analyzeEventSequence([
    ['ts' => 1000, 'type' => 'client_save'],
    ['ts' => 1030, 'type' => 'backup_export'],
]);
assertTrue(count($seq['detectedChains']) === 1, 'Temporal attack sequence detection failed');

// 9. Explainable Decision Intelligence
$emptyExp = ExplainableDecision::build(['purpose' => 'test', 'supportingEvidence' => [], 'confidence' => 0.9]);
assertTrue($emptyExp['evidenceSufficient'] === false && $emptyExp['confidence'] === null, 'Empty evidence must not yield confident explanation');
$validExp = ExplainableDecision::recordOutcome(
    ExplainableDecision::build(['purpose' => 'route', 'supportingEvidence' => ['ms=12'], 'selectedStrategy' => 'mcp', 'confidence' => 0.88, 'policyVersion' => $rev]),
    'success'
);
assertTrue($validExp['actualOutcome'] === 'success' && $validExp['confidence'] === 0.88, 'Explainable outcome recording failed');

// 10. Technical Self-Awareness
$caps = AutonomousTechnicalRegistry::capabilities(false, 'read', true, true);
assertTrue($caps['humanLikeConsciousness'] === false, 'Must never claim human consciousness');
assertTrue($caps['requiresAdminAuth']['authorized'] === false && in_array('optimize.auto_heal', $caps['requiresAdminAuth']['operations'], true), 'Capabilities boundary check failed');

// 11. Financial Reconciliation Intelligence (MySQL temporary tables + read-only check)
$pdo = new PDO('mysql:host=127.0.0.1;dbname=test;charset=utf8mb4', 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TEMPORARY TABLE billcraft_delta_state (financial_year VARCHAR(10) PRIMARY KEY, initialized TINYINT, revision BIGINT, projection_version INT, initialized_at DATETIME NULL)');
$pdo->exec('CREATE TEMPORARY TABLE billcraft_master_totals (financial_year VARCHAR(10), card_group VARCHAR(32), metric_key VARCHAR(64), metric_name VARCHAR(64), bucket_name VARCHAR(16), dimension_val VARCHAR(16), metric_value DECIMAL(20,4), meta_json LONGTEXT, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(financial_year, card_group, metric_key))');
$pdo->prepare('INSERT INTO billcraft_delta_state VALUES (?, 1, 1, 12, NOW())')->execute([$fy]);
$pdo->prepare("INSERT INTO billcraft_master_totals (financial_year, card_group, metric_key, metric_name, bucket_name, dimension_val, metric_value) VALUES (?, 'dashboard', 'receivables', 'receivables', 'all', 'all', -250.00)")->execute([$fy]);
// Mock minimal bcDeltaInitialize / bcDeltaTotal behavior only if not already loaded from api.php
if (!function_exists('bcDeltaInitialize')) {
    function bcDeltaInitialize(PDO $pdo, string $fy): void {}
    function bcDeltaTotal(PDO $pdo, string $fy, string $metric): float {
        $q = $pdo->prepare("SELECT metric_value FROM billcraft_master_totals WHERE financial_year=? AND metric_key=?");
        $q->execute([$fy, $metric]);
        return (float)$q->fetchColumn();
    }
}
$recon = FinancialReconciler::reconcile($pdo, $fy);
assertTrue($recon['readOnlyEnforced'] === true && $recon['autoModifiedRecords'] === 0, 'Reconciler must be strictly read-only');
assertTrue($recon['status'] === 'discrepancies_found' && !empty($recon['anomalies']), 'Negative receivables anomaly should be flagged');

// 12. Intelligent Knowledge Distillation
$mindState = [];
for ($batch = 0; $batch < 22; $batch++) {
    $tokens = [];
    for ($j = 0; $j < 20; $j++) {
        $isSlow = ($j % 2 === 0);
        $req = $isSlow ? ['action' => 'load_counts'] : ['action' => 'mcp_call', 'tool' => 'calc.split_summary', 'args' => ['slices' => ['counts']]];
        $tokens[] = DigitalMind::receipt($req, $fy, 200, true, $isSlow ? 650.0 : 40.0, $isSlow ? 4096 : 256, 2);
    }
    $mindState = DigitalMind::learn($mindState, $tokens, $fy);
}
$teacher = $mindState['active'] ?? null;
if ($teacher && !empty($mindState['replay'])) {
    $valRows = array_slice($mindState['replay'], 0, 12);
    $distilled = ModelEvolutionManager::distillDigitalMindSlowStudent($teacher, $mindState['replay'], $valRows);
    assertTrue($distilled['eligible'] === true, 'Distillation should be eligible');
    assertTrue($distilled['metrics']['studentAccuracy'] >= 0.85, 'Distilled student accuracy unexpectedly low');
}

// 13. Adaptive Resource Budgeting
$bNormal = AdaptiveResourceBudgeter::allocate(['securityMode' => 'normal', 'dbThreads' => 2, 'avgRequestMs' => 25]);
$bContainment = AdaptiveResourceBudgeter::allocate(['securityMode' => 'containment', 'dbThreads' => 2, 'avgRequestMs' => 25]);
assertTrue($bNormal['mcpTraining']['allowed'] === true, 'Normal mode should allow MCP training');
assertTrue($bContainment['mcpTraining']['allowed'] === false && $bContainment['securityInference']['priority'] === 'critical', 'Containment must suspend training and prioritize Security AI');

// 14. Learning Quality Intelligence
$badRow = [1, time() - 900, 'old1', 'load_counts', 0, 1, 100, 100, 1, 1, [], 200, []];
$goodRow1 = [1, time(), 'g1', 'load_counts', 0, 1, 100, 100, 1, 1, [], 200, []];
$goodRow2 = [1, time(), 'g2', 'load_counts', 0, 1, 100, 100, 1, 1, [], 200, []];
$rareRow = [1, time(), 'r1', 'load_record', 1, 1, 150, 200, 1, 1, [], 200, []];
$contraRow = [1, time(), 'c1', 'load_counts', 0, 1, 100, 100, 1, 0, [], 200, []];
$qRes = LearningQualityFilter::assessMcpReceipts([$badRow, $goodRow1, $goodRow1, $goodRow2, $rareRow, $contraRow]);
assertTrue($qRes['rejected']['outdated'] === 1 && $qRes['rejected']['duplicate'] === 1 && $qRes['rejected']['contradictory'] === 1, 'Learning quality filter missed bad samples');

// 15. Safe Model Evolution Immutability Guard
$immutableBlocked = false;
try {
    ModelEvolutionManager::assertImmutableArtifacts(['financial_formulas']);
} catch (InvalidArgumentException) {
    $immutableBlocked = true;
}
assertTrue($immutableBlocked, 'Model evolution must reject immutable artifacts');

// 16. Failure Isolation & mysqlHostIsAllowed() untouched
$iso = FailureIsolator::runIsolated('mcp_ai', static function (): void {
    throw new RuntimeException('Simulated AI failure');
}, ['fallback' => true]);
assertTrue($iso['ok'] === false && $iso['isolated'] === true && $iso['value'] === ['fallback' => true], 'Failure isolation failed');
$apiSrc = file_get_contents(__DIR__ . '/../bill/api.php');
assertTrue(str_contains($apiSrc, "function mysqlHostIsAllowed(string \$host): bool\r\n{\r\n    // Allow all hosts: localhost, local network, public IP, cloud hosts (Aiven, AWS RDS, GCP, etc.)\r\n    return true;\r\n}") || str_contains($apiSrc, "function mysqlHostIsAllowed(string \$host): bool\n{\n    // Allow all hosts: localhost, local network, public IP, cloud hosts (Aiven, AWS RDS, GCP, etc.)\n    return true;\n}"), 'mysqlHostIsAllowed() was unexpectedly modified');

// 17. Print / View Invoice Follow-up & Intent Parsing
assertTrue(bcAiIsPrintFollowUp('print karo') && bcAiIsPrintFollowUp('प्रिंट करो') && !bcAiIsPrintFollowUp('delete it'), 'Print follow-up detection failed');
assertTrue(bcAiIsViewFollowUp('view karo') && bcAiIsViewFollowUp('बिल दिखाओ') && !bcAiIsViewFollowUp('print karo'), 'View follow-up detection failed');

echo json_encode([
    'ok' => true,
    'checks' => 17,
    'distillation' => $distilled['metrics'] ?? null,
    'diagnosisStatus' => $diag['status'],
    'reconcileStatus' => $recon['status'],
], JSON_PRETTY_PRINT) . PHP_EOL;
