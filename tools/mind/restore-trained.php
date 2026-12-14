<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    exit;
}

define('BILLCRAFT_INTERNAL', true);
require_once __DIR__ . '/../../bill/DigitalMind.php';
require_once __DIR__ . '/../../bill/MindKnowledge.php';
require_once __DIR__ . '/../../bill/DefenceStore.php';
require_once __DIR__ . '/../../bill/micro_ai_api.php';

$dbName = $argv[1] ?? '';
$fy = $argv[2] ?? 'FY 2026-27';
if ($dbName === '') {
    fwrite(STDERR, "Usage: php tools/mind/restore-trained.php <database_name> [FY 2026-27]\n");
    exit(1);
}

require_once __DIR__.'/../../bill/TrainingBundle.php';
$pkg=TrainingBundle::snapshot();
$mind=$pkg['mind'];
if (isset($mind['active']) && !DigitalMind::valid($mind['active'])) {
    throw new UnexpectedValueException('Snapshot DigitalMind weights invalid.');
}
$mind['sourceRevision'] = MindKnowledge::revision();

$host = getenv('BILLCRAFT_MYSQL_HOST') ?: '127.0.0.1';
$port = (int)(getenv('BILLCRAFT_MYSQL_PORT') ?: 3306);
$user = getenv('BILLCRAFT_MYSQL_USER') ?: 'root';
$pass = (string)(getenv('BILLCRAFT_MYSQL_PASS') ?: '');
$portalId = getenv('BILLCRAFT_PORTAL_ACCOUNT_ID');
$portalId = ($portalId !== false && $portalId !== '') ? (int)$portalId : null;

$pdo = new PDO("mysql:host={$host};port={$port};dbname={$dbName};charset=utf8mb4", $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);
bcMicroAiEnsureSchema($pdo);

$sessionScope = [
    'bc_portal_account_id' => $portalId,
    'billcraft_mysql_server_config' => ['host' => $host, 'port' => $port],
    'billcraft_mysql_database' => $dbName,
];
$mindMac = DefenceStore::checkpoint($mind, $fy, $sessionScope);

$memory = [
    'collections' => $pkg['collections'] ?? [],
    'learningLog' => [['at' => date('Y-m-d H:i:s'), 'note' => 'Restored verified portable MCP AI trained snapshot']],
    'avgMs' => 0.0,
    'slowRate' => 0.0,
    'pretrained' => false,
    'brain' => $pkg['brain'] ?? null,
    'apiActions' => $pkg['apiActions'] ?? [],
    'apiTransitions' => $pkg['apiTransitions'] ?? [],
    'mind' => $mind,
    'mindMac' => $mindMac,
];

$cap = $pkg['capacity'] ?? [];
$json = json_encode($memory, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
$stmt = $pdo->prepare('INSERT INTO billcraft_micro_ai_memory (financial_year, scope_key, experience_count, capacity_tier, concurrency_limit, chunk_budget_ms, prefetch_depth, memory_json)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?)
    ON DUPLICATE KEY UPDATE experience_count=VALUES(experience_count), capacity_tier=VALUES(capacity_tier), concurrency_limit=VALUES(concurrency_limit), chunk_budget_ms=VALUES(chunk_budget_ms), prefetch_depth=VALUES(prefetch_depth), memory_json=VALUES(memory_json)');
$stmt->execute([
    $fy,
    'global',
    (int)($cap['experienceCount'] ?? 0),
    (int)($cap['capacityTier'] ?? 1),
    (int)($cap['concurrencyLimit'] ?? 4),
    (int)($cap['chunkBudgetMs'] ?? 350),
    (int)($cap['prefetchDepth'] ?? 1),
    $json,
]);

echo json_encode([
    'restored' => true,
    'database' => $dbName,
    'financialYear' => $fy,
    'brainEpochs' => $pkg['brain']['epochs'] ?? null,
    'digitalMindRevision' => $mind['active']['revision'] ?? null,
], JSON_PRETTY_PRINT) . PHP_EOL;
