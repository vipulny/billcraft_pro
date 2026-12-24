<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    exit;
}

define('BILLCRAFT_INTERNAL', true);
require_once __DIR__ . '/../../bill/DigitalMind.php';
require_once __DIR__ . '/../../bill/MindKnowledge.php';

$dbName = $argv[1] ?? 'billcraft_pro2026';
$fy = $argv[2] ?? 'FY 2026-27';
$host = getenv('BILLCRAFT_MYSQL_HOST') ?: '127.0.0.1';
$port = (int)(getenv('BILLCRAFT_MYSQL_PORT') ?: 3306);
$user = getenv('BILLCRAFT_MYSQL_USER') ?: 'root';
$pass = (string)(getenv('BILLCRAFT_MYSQL_PASS') ?: '');

$pdo = new PDO("mysql:host={$host};port={$port};dbname={$dbName};charset=utf8mb4", $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

$stmt = $pdo->prepare('SELECT experience_count, capacity_tier, concurrency_limit, chunk_budget_ms, prefetch_depth, memory_json FROM billcraft_micro_ai_memory WHERE financial_year = ? AND scope_key = ? LIMIT 1');
$stmt->execute([$fy, 'global']);
$row = $stmt->fetch();
if (!is_array($row)) {
    fwrite(STDERR, "No Micro-AI memory found in {$dbName} for {$fy}.\n");
    exit(1);
}

$mem = json_decode((string)$row['memory_json'], true, 512, JSON_THROW_ON_ERROR);
$mind = is_array($mem['mind'] ?? null) ? $mem['mind'] : [];
if (isset($mind['active']) && !DigitalMind::valid($mind['active'])) {
    throw new UnexpectedValueException('Active DigitalMind weights failed validation.');
}

// Export strictly non-PII model weights, route statistics, and structural knowledge.
$body = [
    'version' => 1,
    'exportedAt' => gmdate('c'),
    'sourceRevision' => MindKnowledge::revision(),
    'capacity' => [
        'experienceCount' => (int)$row['experience_count'],
        'capacityTier' => (int)$row['capacity_tier'],
        'concurrencyLimit' => (int)$row['concurrency_limit'],
        'chunkBudgetMs' => (int)$row['chunk_budget_ms'],
        'prefetchDepth' => (int)$row['prefetch_depth'],
    ],
    'brain' => is_array($mem['brain'] ?? null) ? $mem['brain'] : null,
    'collections' => is_array($mem['collections'] ?? null) ? $mem['collections'] : [],
    'apiActions' => is_array($mem['apiActions'] ?? null) ? $mem['apiActions'] : [],
    'apiTransitions' => is_array($mem['apiTransitions'] ?? null) ? $mem['apiTransitions'] : [],
    'mind' => [
        'version' => DigitalMind::VERSION,
        'sourceRevision' => MindKnowledge::revision(),
        'active' => $mind['active'] ?? null,
        'previous' => (isset($mind['previous']) && DigitalMind::valid($mind['previous'])) ? $mind['previous'] : null,
        'cases' => $mind['cases'] ?? [],
        'graph' => $mind['graph'] ?? [],
        'rate' => $mind['rate'] ?? 0.35,
        'serial' => (int)($mind['serial'] ?? 0),
        'metrics' => $mind['metrics'] ?? [],
        'sliceCost' => $mind['sliceCost'] ?? [],
        'dependencies' => DigitalMind::DEPENDENCIES,
        'lastExplanation' => $mind['lastExplanation'] ?? null,
        'distillation' => $mind['distillation'] ?? null,
    ],
];

$canonical = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$envelope = ['payload' => $canonical, 'sha256' => hash('sha256', $canonical)];
require_once __DIR__.'/../../bill/TrainingBundle.php';
$dest = TrainingBundle::output().'mcp-trained-snapshot.json';
$tmp = $dest . '.tmp.' . bin2hex(random_bytes(4));
$encoded = json_encode($envelope, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
if (file_put_contents($tmp, $encoded) !== strlen($encoded) || !rename($tmp, $dest)) {
    throw new RuntimeException('Failed to write MCP trained snapshot.');
}

echo json_encode([
    'path' => $dest,
    'bytes' => strlen($encoded),
    'sha256' => $envelope['sha256'],
    'experienceCount' => $body['capacity']['experienceCount'],
    'brainEpochs' => $body['brain']['epochs'] ?? null,
    'digitalMindSamples' => $body['mind']['metrics']['samples'] ?? 0,
    'activeRevision' => $body['mind']['active']['revision'] ?? null,
], JSON_PRETTY_PRINT) . PHP_EOL;
