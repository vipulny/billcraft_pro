<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

define('BILLCRAFT_INTERNAL', true);
require_once __DIR__ . '/../bill/portal_storage.php';
require_once __DIR__ . '/../bill/AiMasterHub.php';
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

    foreach ([$testCompanyDbName,$testPortalDbName] as $name) {
        $adminPdo->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4");
    }
    $source = new PDO("mysql:host=$host;port=$port;dbname=$testPortalDbName;charset=utf8mb4",$user,$pass,$opts);
    $fresh = new PDO("mysql:host=$host;port=$port;dbname=$testCompanyDbName;charset=utf8mb4",$user,$pass,$opts);
    AiMasterHub::ensureSeedExtractedToAdminDb($source);
    $insert=$source->prepare("INSERT INTO billcraft_admin_ai_experience VALUES (?, 'test', 'live', ?, NOW())");
    for ($i=0;$i<1300;$i++) $insert->execute(["extra-$i", json_encode(['id'=>"extra-$i",'task'=>'test'])]);
    $count=AiMasterHub::status($source)['experienceCount'];
    $exported=AiMasterHub::exportMasterArchiveToTempFile($source);
    $exportedPath=$exported['path'];
    testAssert($exported['experienceCount']===$count && $count>1300,'Old history was truncated');
    $tmpBad=tempnam(sys_get_temp_dir(),'bad-seed-');
    file_put_contents($tmpBad,random_bytes(60));
    try {
        AiTransferVault::readAndVerifyArchive($tmpBad);
        throw new RuntimeException('Corrupt file accepted');
    } catch (InvalidArgumentException) {}
    AiMasterHub::importArchiveIntoAdminDb($fresh,$exportedPath,true);
    $roundtrip=AiMasterHub::exportMasterArchiveToTempFile($fresh);
    $roundtripPath=$roundtrip['path'];
    testAssert($roundtrip['experienceCount']===$count && $roundtrip['assetsCount']===73,'Incomplete restore');
    echo "PASS fresh admin restore of $count experiences and 73 assets\n";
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
