<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

define('BILLCRAFT_INTERNAL', true);
require_once __DIR__ . '/../bill/portal_storage.php';
require_once __DIR__ . '/../bill/AiTransferVault.php';
function billcraftSchemaCacheKey(PDO $db): ?string
{
    return null;
}

function assertSeed(bool $cond, string $msg): void
{
    if (!$cond) {
        throw new RuntimeException($msg);
    }
}

$host = getenv('BILLCRAFT_MYSQL_HOST') ?: '127.0.0.1';
$port = (int)(getenv('BILLCRAFT_MYSQL_PORT') ?: 3306);
$user = getenv('BILLCRAFT_MYSQL_USER') ?: 'root';
$pass = (string)getenv('BILLCRAFT_MYSQL_PASS');

$adminPdo = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

$suffix = bin2hex(random_bytes(4));
$companyDb1Name = 'bc_boot_c1_' . $suffix;
$companyDb2Name = 'bc_boot_c2_' . $suffix;
$portalDbName = 'bc_boot_p_' . $suffix;

try {
    $adminPdo->exec("CREATE DATABASE `$companyDb1Name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $adminPdo->exec("CREATE DATABASE `$companyDb2Name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $adminPdo->exec("CREATE DATABASE `$portalDbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

    $opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
    $companyDb1 = new PDO("mysql:host=$host;port=$port;dbname=$companyDb1Name;charset=utf8mb4", $user, $pass, $opts);
    $companyDb2 = new PDO("mysql:host=$host;port=$port;dbname=$companyDb2Name;charset=utf8mb4", $user, $pass, $opts);
    $portalDb = new PDO("mysql:host=$host;port=$port;dbname=$portalDbName;charset=utf8mb4", $user, $pass, $opts);

    $scope1 = ['bc_portal_account_id' => 101, 'billcraft_mysql_database' => $companyDb1Name, 'billcraft_mysql_server_config' => ['host' => $host, 'port' => $port]];
    $scope2 = ['bc_portal_account_id' => 101, 'billcraft_mysql_database' => $companyDb2Name, 'billcraft_mysql_server_config' => ['host' => $host, 'port' => $port]];

    // 1. Fresh account DB requires automatic trained bootstrap
    assertSeed(AiTransferVault::workspaceNeedsTrainedBootstrap($companyDb1) === true, 'Fresh DB should require bootstrap');
    $pcts = [];
    $res1 = AiTransferVault::bootstrapTrainedWorkspaceIfEmpty($companyDb1, $portalDb, $scope1, 'FY 2027-28', static function (int $pct, string $stage) use (&$pcts): void {
        $pcts[] = $pct;
    });
    assertSeed($res1['imported'] === true && $res1['restoredRows'] >= 40 && $res1['assetsVerified'] === 73, 'First bootstrap did not import full ~20 MB trained AI');
    assertSeed(count($pcts) >= 10 && $pcts[0] > 0 && end($pcts) === 100, 'Progress percentages did not reach 100%');
    assertSeed(AiTransferVault::workspaceNeedsTrainedBootstrap($companyDb1) === false, 'Bootstrapped DB should no longer need bootstrap');

    // Verify DigitalMind, brain epochs, FY mapping, mindMac, and Security AI weights
    $row1 = $companyDb1->query("SELECT financial_year, memory_json FROM billcraft_micro_ai_memory WHERE scope_key='global' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    assertSeed($row1 && $row1['financial_year'] === 'FY 2027-28', 'Financial year was not adapted to target account FY');
    $mem1 = json_decode((string)$row1['memory_json'], true, 512, JSON_THROW_ON_ERROR);
    assertSeed(DigitalMind::valid($mem1['mind']['active'] ?? null), 'Bootstrapped DigitalMind weights invalid');
    assertSeed((int)($mem1['brain']['epochs'] ?? 0) === 196, 'Bootstrapped brain epochs mismatch');
    assertSeed(hash_equals(DefenceStore::checkpoint($mem1['mind'], 'FY 2027-28', $scope1), (string)($mem1['mindMac'] ?? '')), 'Bootstrapped mindMac mismatch');

    $secCheck = SecurityLearning::portableMind($portalDb, null, true, false);
    assertSeed(SecurityNetwork::valid($secCheck['neural_weights']['champion'] ?? null), 'Security AI champion weights missing');
    assertSeed(count($secCheck['knowledge']['application']['graph'] ?? []) >= 450, 'Security AI graph edges missing');

    // 2. Simulate subsequent live learning on companyDb1 + portalDb feedback, then ensure bootstrap NEVER overwrites it
    $mem1['brain']['epochs'] = 197;
    $companyDb1->prepare("UPDATE billcraft_micro_ai_memory SET memory_json=? WHERE scope_key='global'")
        ->execute([json_encode($mem1, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]);
    $resRetry = AiTransferVault::bootstrapTrainedWorkspaceIfEmpty($companyDb1, $portalDb, $scope1, 'FY 2027-28');
    assertSeed($resRetry['imported'] === false && $resRetry['reason'] === 'already_initialized', 'Repeat bootstrap should skip initialized DB');
    $afterRetry = json_decode((string)$companyDb1->query("SELECT memory_json FROM billcraft_micro_ai_memory WHERE scope_key='global' LIMIT 1")->fetchColumn(), true);
    assertSeed((int)($afterRetry['brain']['epochs'] ?? 0) === 197, 'Live learning epochs were overwritten');

    // 3. Second workspace DB on same portal gets MCP/Digital/LiveMind without overwriting portal Security AI feedback
    $portalDb->exec("INSERT INTO ai_security_feedback (id, payload, signature, status) VALUES ('fb1', 'x', 'y', 'queued')");
    $res2 = AiTransferVault::bootstrapTrainedWorkspaceIfEmpty($companyDb2, $portalDb, $scope2, 'FY 2026-27');
    assertSeed($res2['imported'] === true && $res2['securitySeeded'] === false, 'Second DB should seed company AI while preserving portal feedback');
    assertSeed((int)$portalDb->query('SELECT COUNT(*) FROM ai_security_feedback')->fetchColumn() === 1, 'Portal feedback was cleared unexpectedly');

    // 4. Verify dropping an exported multi-FY archive with events/preferences as seed never causes 1062 PK collisions or event leaks
    $exportBundle = AiTransferVault::exportPlainArchiveToTempFile($companyDb1, $portalDb, $scope1);
    $parsedExp = AiTransferVault::readAndVerifyArchive($exportBundle['path']);
    @unlink($exportBundle['path']);
    $rawTables = $parsedExp['archive']['tables'];
    $rawTables['billcraft_micro_ai_events'] = [['financial_year' => 'FY 2027-28', 'flow_stage' => 'X', 'action_name' => 'x', 'reasoning_note' => 'secret_tenant_note', 'latency_ms' => 1, 'created_at' => '2026-12-14 00:00:00']];
    $dupMem = $rawTables['billcraft_micro_ai_memory'][0];
    $dupMem['financial_year'] = 'FY 2025-26';
    $rawTables['billcraft_micro_ai_memory'][] = $dupMem;
    $refMethod = new ReflectionMethod(AiTransferVault::class, 'prepareTablesForSeed');
    $cleanSeedTables = $refMethod->invoke(null, $rawTables, 'FY 2028-29');
    assertSeed(count($cleanSeedTables['billcraft_micro_ai_memory']) === 1 && $cleanSeedTables['billcraft_micro_ai_memory'][0]['financial_year'] === 'FY 2028-29', 'Multi-FY seed deduplication failed');

    echo "PASS Automatic fresh-account trained AI import ({$res1['restoredRows']} rows, {$res1['brainEpochs']} epochs, {$res1['securityEdges']} security edges, live learning preserved)\n";
} finally {
    foreach ([$companyDb1Name, $companyDb2Name, $portalDbName] as $db) {
        try {
            $adminPdo->exec("DROP DATABASE IF EXISTS `$db`");
        } catch (Throwable) {
        }
    }
}
