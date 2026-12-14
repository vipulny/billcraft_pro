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

function testAssert(bool $cond, string $msg): void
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
$testCompanyDbName = 'bc_plain20_company_' . $suffix;
$testPortalDbName = 'bc_plain20_portal_' . $suffix;
$exportedPath = null;
$roundtripPath = null;
$tmpBad = null;

try {
    $opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];

    // 1. Export FULL ~20 MB unencrypted Server AI archive from live billcraft_pro2026 (no key, no encryption!)
    $srcCompanyDb = new PDO("mysql:host=$host;port=$port;dbname=billcraft_pro2026;charset=utf8mb4", $user, $pass, $opts);
    $srcPortalDb = bcPortalStorageDb();
    $srcScope = ['bc_portal_account_id' => 1, 'billcraft_mysql_database' => 'billcraft_pro2026', 'billcraft_mysql_server_config' => ['host' => $host, 'port' => $port]];

    $exported = AiTransferVault::exportPlainArchiveToTempFile($srcCompanyDb, $srcPortalDb, $srcScope);
    $exportedPath = $exported['path'];
    testAssert(is_file($exportedPath), 'Exported temp archive file missing');
    testAssert($exported['assetsCount'] >= 60, 'Expected full training/security assets (>=60), got ' . $exported['assetsCount']);
    testAssert($exported['size'] >= 15 * 1024 * 1024, 'Expected ~20 MB archive (>=15 MB), got ' . $exported['size'] . ' bytes');
    testAssert(str_starts_with((string)file_get_contents($exportedPath, false, null, 0, strlen(AiTransferVault::PLAIN_MAGIC)), AiTransferVault::PLAIN_MAGIC), 'Missing unencrypted magic header');

    // Verify encrypted/random payload gives clear guidance
    $tmpBad = tempnam(sys_get_temp_dir(), 'bcai-bad-');
    file_put_contents($tmpBad, random_bytes(64));
    $badRejected = false;
    try {
        AiTransferVault::readAndVerifyArchive($tmpBad);
    } catch (InvalidArgumentException) {
        $badRejected = true;
    }
    testAssert($badRejected, 'Encrypted/random payload should be rejected cleanly');

    // 2. Verify & restore into isolated new company + portal DB WITHOUT any key or decryption
    $adminPdo->exec("CREATE DATABASE `$testCompanyDbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $adminPdo->exec("CREATE DATABASE `$testPortalDbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $companyDb = new PDO("mysql:host=$host;port=$port;dbname=$testCompanyDbName;charset=utf8mb4", $user, $pass, $opts);
    $portalDb = new PDO("mysql:host=$host;port=$port;dbname=$testPortalDbName;charset=utf8mb4", $user, $pass, $opts);

    $parsed = AiTransferVault::readAndVerifyArchive($exportedPath);
    testAssert($parsed['assetsVerified'] === $exported['assetsCount'], 'Verified assets count mismatch');
    testAssert($parsed['tableRows'] === $exported['tableRows'], 'Read tableRows mismatch');

    $targetScope = ['bc_portal_account_id' => 99, 'billcraft_mysql_database' => $testCompanyDbName, 'billcraft_mysql_server_config' => ['host' => $host, 'port' => $port]];
    $prevAuto = getenv('BILLCRAFT_AUTO_PROVISION');
    putenv('BILLCRAFT_AUTO_PROVISION=0');
    try {
        $restored1 = AiTransferVault::restoreArchiveToDatabase($companyDb, $portalDb, $parsed['archive'], $targetScope, false);
    } finally {
        putenv($prevAuto === false ? 'BILLCRAFT_AUTO_PROVISION' : 'BILLCRAFT_AUTO_PROVISION=' . $prevAuto);
    }
    testAssert($restored1['restoredRows'] === $exported['tableRows'], 'Restored row count mismatch');
    testAssert($restored1['securityAnchors'] > 0 && $restored1['securityEdges'] > 0, 'Security AI state missing');

    // 3. Non-replace check triggers TARGET_HAS_DATA, and replaceExisting=true succeeds
    $conflictHit = false;
    try {
        AiTransferVault::restoreArchiveToDatabase($companyDb, $portalDb, $parsed['archive'], $targetScope, false);
    } catch (RuntimeException $e) {
        $conflictHit = str_starts_with($e->getMessage(), 'TARGET_HAS_DATA:');
    }
    testAssert($conflictHit, 'Non-replace restore should report TARGET_HAS_DATA');

    $restored2 = AiTransferVault::restoreArchiveToDatabase($companyDb, $portalDb, $parsed['archive'], $targetScope, true, null, 'FY 2027-28');
    testAssert($restored2['restoredRows'] >= $exported['tableRows'], 'Replace restore row count mismatch');

    // Verify cross-FY new-account import remapped rows into target FY 2027-28 cleanly
    $fyCheck = (int)$companyDb->query("SELECT COUNT(*) FROM billcraft_micro_ai_memory WHERE financial_year='FY 2027-28' AND scope_key='global'")->fetchColumn();
    testAssert($fyCheck === 1, 'Target FY 2027-28 memory row missing after cross-FY import');
    $prefCount = (int)$companyDb->query("SELECT COUNT(*) FROM billcraft_ai_preferences WHERE account_id=1")->fetchColumn();
    testAssert($prefCount >= 1, 'Preferences owner account_id=1 missing after import');

    // Verify real neural weights, brain epochs, and Security AI weights were actually restored in DB (not dummy!)
    $restoredMemRow = $companyDb->query("SELECT memory_json FROM billcraft_micro_ai_memory WHERE scope_key='global' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $restoredMem = json_decode((string)$restoredMemRow['memory_json'], true, 512, JSON_THROW_ON_ERROR);
    testAssert(DigitalMind::valid($restoredMem['mind']['active'] ?? null), 'Restored DigitalMind active weights invalid');
    testAssert((int)($restoredMem['mind']['metrics']['samples'] ?? 0) > 0, 'Restored DigitalMind samples missing');
    testAssert((int)($restoredMem['brain']['epochs'] ?? 0) > 0, 'Restored brain epochs missing');
    $secCheck = SecurityLearning::portableMind($portalDb, null, true, false);
    testAssert(SecurityNetwork::valid($secCheck['neural_weights']['champion'] ?? null), 'Restored Security AI champion weights invalid');
    testAssert(SecurityNetwork::valid($secCheck['neural_weights']['shadow'] ?? null), 'Restored Security AI shadow weights invalid');

    // 4. Roundtrip full export from restored DB without any key
    $roundtrip = AiTransferVault::exportPlainArchiveToTempFile($companyDb, $portalDb, $targetScope);
    $roundtripPath = $roundtrip['path'];
    testAssert($roundtrip['assetsCount'] === $exported['assetsCount'] && $roundtrip['tableRows'] === $restored2['restoredRows'], 'Roundtrip mismatch');

    $mb = round($exported['size'] / 1048576, 2);
    echo "PASS Full unencrypted key-free Server AI export/import/roundtrip ({$mb} MB, {$exported['assetsCount']} assets verified, {$exported['tableRows']} DB rows)\n";
} finally {
    foreach ([$exportedPath, $roundtripPath, $tmpBad] as $p) {
        if ($p !== null && is_file($p)) {
            @unlink($p);
        }
    }
    try {
        $adminPdo->exec("DROP DATABASE IF EXISTS `$testCompanyDbName`");
    } catch (Throwable) {
    }
    try {
        $adminPdo->exec("DROP DATABASE IF EXISTS `$testPortalDbName`");
    } catch (Throwable) {
    }
}
