<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

// Verifies that an isolated deployment with ONLY bill/training/pretrained-all-ai.bcai
// (no advanced-v1/, advanced-v2/, billcraft_training_10mb.db, chat_5mb.jsonl, mcp-trained-snapshot.json, or tools/security-data/)
// bootstraps new accounts, extracts to Admin DB, syncs/replaces pretrained-all-ai.bcai, and runs CLI training tools.

$root = sys_get_temp_dir() . '/bc-single-' . bin2hex(random_bytes(4));
$portalDbName = 'bc_single_p_' . bin2hex(random_bytes(4));
$companyDbName = 'bc_single_c_' . bin2hex(random_bytes(4));
$host = getenv('BILLCRAFT_MYSQL_HOST') ?: '127.0.0.1';
$port = (int)(getenv('BILLCRAFT_MYSQL_PORT') ?: 3306);
$user = getenv('BILLCRAFT_MYSQL_USER') ?: 'root';
$pass = (string)getenv('BILLCRAFT_MYSQL_PASS');
$adminPdo = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

try {
    mkdir($root . '/bill/training', 0700, true);
    mkdir($root . '/tools', 0700, true);
    foreach (glob(__DIR__ . '/../bill/*.php') as $f) {
        copy($f, $root . '/bill/' . basename($f));
    }
    foreach (['measure.php', 'invoice-examples.php', 'training-chat.php'] as $t) {
        copy(__DIR__ . '/../tools/' . $t, $root . '/tools/' . $t);
    }
    copy(__DIR__ . '/../bill/training/pretrained-all-ai.bcai', $root . '/bill/training/pretrained-all-ai.bcai');

    $entries = array_values(array_diff(scandir($root . '/bill/training'), ['.', '..']));
    if ($entries !== ['pretrained-all-ai.bcai']) {
        throw new RuntimeException('Expected single file in bill/training, got: ' . json_encode($entries));
    }

    $adminPdo->exec("CREATE DATABASE `$portalDbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $adminPdo->exec("CREATE DATABASE `$companyDbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

    $probeCode = <<<'PHP'
<?php
define('BILLCRAFT_INTERNAL', true);
require __DIR__ . '/bill/portal_storage.php';
require __DIR__ . '/bill/AiMasterHub.php';
require __DIR__ . '/bill/TrainingBundle.php';
function billcraftSchemaCacheKey(PDO $db): ?string { return null; }

$host = getenv('BILLCRAFT_MYSQL_HOST') ?: '127.0.0.1';
$port = (int)(getenv('BILLCRAFT_MYSQL_PORT') ?: 3306);
$user = getenv('BILLCRAFT_MYSQL_USER') ?: 'root';
$pass = (string)getenv('BILLCRAFT_MYSQL_PASS');
$portalName = $argv[1];
$companyName = $argv[2];
$opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
$portalDb = new PDO("mysql:host=$host;port=$port;dbname=$portalName;charset=utf8mb4", $user, $pass, $opts);
$companyDb = new PDO("mysql:host=$host;port=$port;dbname=$companyName;charset=utf8mb4", $user, $pass, $opts);
$scope = ['bc_portal_account_id' => 1, 'billcraft_mysql_database' => $companyName, 'billcraft_mysql_server_config' => ['host' => $host, 'port' => $port]];

// 1. Initialize the admin DB, leaving the company DB untouched.
if (!AiMasterHub::ensureSeedExtractedToAdminDb($portalDb) || $companyDb->query('SHOW TABLES')->fetchAll()) {
    throw new RuntimeException('Admin bootstrap failed or wrote to the workspace');
}

$loaded = SecurityLearning::portableMind($portalDb);
$seedBrain = TrainingBundle::snapshot()['brain'];
$seedDigest = TrainingBundle::snapshot()['mind']['active']['digest'];
$seedNetwork = TrainingBundle::security()['neural_weights']['champion'];
$seedVectors = TrainingBundle::security()['learning_state']['current']['reviewVectors'] ?? [];
if ($seedVectors != SecurityReviewVectors::fit()) throw new RuntimeException('Missing release vectors');
if (($loaded["learning_state"]["current"]["reviewVectors"] ?? null) != SecurityReviewVectors::fit()
    || (TrainingBundle::snapshot()["brain"]["epochs"] ?? 0) < 197) throw new RuntimeException("Missing trained vectors or micro brain");
// 2. Extract into Admin DB, replace pretrained-all-ai.bcai via Admin sync, verify all 73 re-chunked assets
AiMasterHub::ensureSeedExtractedToAdminDb($portalDb);
$portalDb->beginTransaction();
BrowserLearning::merge($portalDb,['strategy'=>['page.products'=>43,'secret'=>23],
    'reports'=>['pnl,gst'=>540,'customer-name'=>12],'invoice'=>['private'=>5]]);
$portalDb->commit();
$expectedBrowser=BrowserLearning::read($portalDb);
if (isset($expectedBrowser['invoice']) || isset($expectedBrowser['strategy']['secret']) ||
    ($expectedBrowser['reports']??[])!==['pnl,gst'=>540])throw new RuntimeException('Unsafe shared browser model');
$synced = AiMasterHub::syncMasterToTrainingSeedFile($portalDb);
$verified = TrainingBundle::verifyRelease($synced['path']);
if ((TrainingBundle::security()['learning_state']['current']['reviewVectors'] ?? null) != $seedVectors
    || TrainingBundle::snapshot()['brain'] != $seedBrain
    || TrainingBundle::snapshot()['mind']['active']['digest'] !== $seedDigest
    || TrainingBundle::security()['neural_weights']['champion'] != $seedNetwork) throw new RuntimeException('Training lost after sync');
if (count($verified) !== 73) {
    throw new RuntimeException('Expected 73 verified assets after single-file seed sync');
}

$portalDb->exec("DELETE FROM billcraft_admin_ai_snapshots WHERE module='browser_learning'");
AiMasterHub::importArchiveIntoAdminDb($portalDb,$synced['path'],true);
if (BrowserLearning::read($portalDb)!=$expectedBrowser || $companyDb->query('SHOW TABLES')->fetchAll())
    throw new RuntimeException('Shared training did not survive extraction');
// 3. Extract SQLite, chat JSONL, and advanced-v2 directly from the Admin-synced .bcai
$tDir = TrainingBundle::training('billcraft_training_10mb.db', 'chat_5mb.jsonl', 'advanced-v2/manifest.json', 'advanced-v2/calculation_knowledge.jsonl');
$sq = new PDO('sqlite:' . $tDir . 'billcraft_training_10mb.db');
$invCnt = (int)$sq->query("SELECT COUNT(*) FROM billcraft_records WHERE domain='invoices'")->fetchColumn();
$sq = null;
if ($invCnt <= 0) {
    throw new RuntimeException('SQLite training read failed');
}

echo "PASS Isolated single-file mode (ONLY pretrained-all-ai.bcai: bootstrap=73 assets, Admin export/sync=73 assets, TrainingBundle SQLite invoices=$invCnt)\n";
PHP;

    $probeScript = $root . '/probe.php';
    file_put_contents($probeScript, $probeCode);

    // Run isolated measure.php and probe.php against $root (with ONLY pretrained-all-ai.bcai in bill/training/)
    $mOut = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tools/measure.php'));
    $mDecoded = json_decode((string)$mOut, true);
    if (!is_array($mDecoded) || empty($mDecoded['counts']['invoices'])) {
        throw new RuntimeException('Isolated tools/measure.php failed without disk .db file');
    }
    $exOut = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tools/invoice-examples.php'));
    if (!is_string($exOut) || !str_contains($exOut, '"taxable"') || !str_contains($exOut, '"total"')) {
        throw new RuntimeException('Isolated tools/invoice-examples.php failed without advanced-v2 disk folder');
    }
    $chOut = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/tools/training-chat.php'));
    if (!is_string($chOut) || strlen($chOut) < 1000000) {
        throw new RuntimeException('Isolated tools/training-chat.php failed without disk chat_5mb.jsonl');
    }

    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($probeScript) . ' ' . escapeshellarg($portalDbName) . ' ' . escapeshellarg($companyDbName);
    passthru($cmd, $rc);
    if ($rc !== 0) {
        throw new RuntimeException("Isolated single-file probe exited with code $rc");
    }
} finally {
    try {
        $adminPdo->exec("DROP DATABASE IF EXISTS `$portalDbName`");
    } catch (Throwable) {
    }
    try {
        $adminPdo->exec("DROP DATABASE IF EXISTS `$companyDbName`");
    } catch (Throwable) {
    }
    if (is_dir($root)) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($root);
    }
}
