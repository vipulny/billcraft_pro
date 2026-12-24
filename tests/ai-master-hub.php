<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

define('BILLCRAFT_INTERNAL', true);
require_once __DIR__ . '/../bill/portal_storage.php';
require_once __DIR__ . '/../bill/AiMasterHub.php';
require_once __DIR__ . '/../bill/TrainingBundle.php';
function billcraftSchemaCacheKey(PDO $db): ?string
{
    return null;
}

function hubAssert(bool $ok, string $msg): void
{
    if (!$ok) {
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
$portalDbName = 'bc_hub_portal_' . $suffix;
$companyDbName = 'bc_hub_company_' . $suffix;
$exportedTmp = null;
$modifiedTmp = null;

try {
    $adminPdo->exec("CREATE DATABASE `$portalDbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $adminPdo->exec("CREATE DATABASE `$companyDbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

    $opts = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
    $portalDb = new PDO("mysql:host=$host;port=$port;dbname=$portalDbName;charset=utf8mb4", $user, $pass, $opts);
    $companyDb = new PDO("mysql:host=$host;port=$port;dbname=$companyDbName;charset=utf8mb4", $user, $pass, $opts);

    $scope = ['bc_portal_account_id' => 77, 'billcraft_mysql_database' => $companyDbName, 'billcraft_mysql_server_config' => ['host' => $host, 'port' => $port]];

    // 1. Extract ~20 MB seed into Admin Portal DB (testing 512KB chunked MySQL compatibility under 1MB packet!)
    $extracted = AiMasterHub::ensureSeedExtractedToAdminDb($portalDb);
    hubAssert($extracted === true, 'First seed extraction into Admin DB should return true');
    $secondExtract = AiMasterHub::ensureSeedExtractedToAdminDb($portalDb);
    hubAssert($secondExtract === false, 'Second ensureSeedExtractedToAdminDb must be a no-op');

    $st1 = AiMasterHub::status($portalDb);
    hubAssert($st1['initialized'] === true && $st1['assetsCount'] === 73, 'Expected 73 extracted assets in Admin DB, got ' . $st1['assetsCount']);
    hubAssert($st1['experienceCount'] > 0 && $st1['brainEpochs'] === TrainingBundle::snapshot()['brain']['epochs'] && $st1['securityEdges'] >= 450, 'Admin Master status incomplete');

    // 2. The training profile belongs to the admin DB, never to a tenant.
    foreach (['HOST'=>$host,'PORT'=>$port,'USER'=>$user,'PASS'=>$pass,'NAME'=>$portalDbName,'SSL'=>'0'] as $k=>$v) {
        putenv("BILLCRAFT_ACCOUNT_DB_{$k}={$v}");
    }
    $_SESSION=$scope;
    hubAssert(bcAiInitializeProfile('FY 2026-27'), 'Missing admin profile');
    hubAssert(!bcAiInitializeProfile('FY 2026-27'), 'Duplicate profile');
    $row=AiMasterHub::profile($portalDb);
    hubAssert($companyDb->query('SHOW TABLES')->fetchAll()===[], 'AI created workspace tables');
    $mem = json_decode((string)$row['memory_json'], true, 512, JSON_THROW_ON_ERROR);
    $badMem = $mem;
    $badMem['mindMac'] = str_repeat('0', 64);
    $badSync = AiMasterHub::recordVerifiedLiveLearning(
        $companyDb, $companyDbName, 'FY 2026-27', $badMem,
        [[1, time(), 'bad_unverified_1', 'db.search', 1, 5, 10.0, 500, 1, true, ['collection'], 200, ['ok']]],
        false, $scope, $portalDb
    );
    hubAssert($badSync['synced'] === false && $badSync['reason'] === 'checkpoint_mismatch', 'Unverified live learning was not rejected');

    // Verified receipt with real mindMac must sync into Admin DB!
    $nextEpoch = $st1['brainEpochs'] + 2;
    $mem['brain']['epochs'] = $nextEpoch;
    $mem['mindMac'] = DefenceStore::checkpoint($mem['mind'], 'FY 2026-27', $scope);
    $goodReceipt = [1, time(), 'live_verified_exp_001', 'db.search', 1, 5, 11.2, 1024, 1, true, ['collection'], 200, ['rows']];
    $okSync = AiMasterHub::recordVerifiedLiveLearning(
        $companyDb, $companyDbName, 'FY 2026-27', $mem,
        [$goodReceipt], true, $scope, $portalDb
    );
    hubAssert($okSync['synced'] === true && $okSync['addedExperiences'] === 1, 'Verified live learning did not sync');

    // Repeating same live receipt must NOT duplicate it
    $dupSync = AiMasterHub::recordVerifiedLiveLearning(
        $companyDb, $companyDbName, 'FY 2026-27', $mem,
        [$goodReceipt], false, $scope, $portalDb
    );
    hubAssert($dupSync['synced'] === true && $dupSync['addedExperiences'] === 0, 'Duplicate live experience should be skipped');

    $st2 = AiMasterHub::status($portalDb);
    hubAssert($st2['brainEpochs'] === $nextEpoch && $st2['liveExperienceCount'] === 1 && $st2['experienceCount'] === $st1['experienceCount'] + 1, 'Admin DB did not update with verified live brain/experience');
    $_SESSION=$scope+['bc_mind_key'=>bin2hex(random_bytes(32)),'billcraft_account_authenticated'=>true,
        'billcraft_account_user_type'=>'client','billcraft_account_role'=>'read','billcraft_account_email'=>'private@example.invalid'];
    $fy='FY 2026-27';
    $outcome=static fn()=>DigitalMind::receipt(['action'=>'search_suggestions','query'=>'private text','limit'=>8],
        $fy,200,true,34,280,1,['ok'=>true,'records'=>[['name'=>'private customer']]]);
    $receipt=$outcome();
    hubAssert(!AiMasterHub::recordClientOutcome($companyDb,$fy,$receipt.'bad',$portalDb),'Altered outcome accepted');
    hubAssert(!AiMasterHub::recordClientOutcome($companyDb,'FY 2027-28',$receipt,$portalDb),'Wrong year accepted');
    hubAssert(AiMasterHub::recordClientOutcome($companyDb,$fy,$receipt,$portalDb),'Client receipt missed');
    hubAssert(!AiMasterHub::recordClientOutcome($companyDb,$fy,$receipt,$portalDb),'Duplicate client receipt accepted');
    $_SESSION['billcraft_account_role']='read_write';
    hubAssert(AiMasterHub::recordClientOutcome($companyDb,$fy,$outcome(),$portalDb),'Write client receipt missed');
    $opts=array_fill_keys(AiPreferences::FLAGS,false);
    AiPreferences::saveCentral($portalDb,['mode'=>'observe']);
    hubAssert(!AiMasterHub::recordClientOutcome($companyDb,$fy,$outcome(),$portalDb),'Ignored learning opt-out');
    hubAssert(AiMasterHub::status($portalDb)['liveExperienceCount']===3,'Incorrect client count');

    // 4. Export full ~20 MB .bcai directly from Admin Portal DB
    $exp = AiMasterHub::exportMasterArchiveToTempFile($portalDb);
    $exportedTmp = $exp['path'];
    hubAssert(is_file($exportedTmp) && $exp['size'] >= 15 * 1024 * 1024 && $exp['assetsCount'] === 73, 'Master DB export invalid');
    hubAssert(count(TrainingBundle::verifyRelease($exportedTmp))===73,'Repacked asset integrity failed');

    // Verify exported archive contains our new live_verified_exp_001!
    $opened = AiTransferVault::readAndVerifyArchive($exportedTmp);
    $expJsonDump = json_encode($opened['archive']['tables']['ai_experience'] ?? []);
    hubAssert(str_contains((string)$expJsonDump, 'live_verified_exp_001'), 'Exported Master .bcai missing synced live experience');
    hubAssert(!str_contains($expJsonDump,'private text')&&!str_contains($expJsonDump,'private customer')&&!str_contains($expJsonDump,'private@example.invalid'),'Client data exported');
    hubAssert($opened['archive']['snapshot']['brain']['epochs']===$nextEpoch,'Stale snapshot exported');

    // 5. Re-importing same archive into Admin DB must skip ALL 73 unchanged assets & ALL existing experiences (no repeat!)
    $reimp = AiMasterHub::importArchiveIntoAdminDb($portalDb, $exportedTmp, false);
    hubAssert($reimp['importedAssets'] === 0 && $reimp['skippedAssets'] === 73, 'Expected 0 imported & 73 skipped unchanged assets, got ' . json_encode($reimp));
    hubAssert($reimp['addedExperiences'] === 0 && $reimp['skippedExperiences'] > 0, 'Expected 0 added duplicate experiences, got ' . json_encode($reimp));

    // 6. Add ONE brand-new experience into a plain JSON import and ensure ONLY that 1 new record is added ("aage se import ho")
    $incArchive = $opened['archive'];
    $incArchive['tables']['ai_experience'] = [[
        'financial_year' => 'FY 2026-27',
        'mind_slot' => '0',
        'mind_payload' => json_encode([
            'revision' => 'test',
            'batch' => [
                ['id' => 'live_verified_exp_001', 'task' => 'db.search'], // already exists
                ['id' => 'incremental_exp_999', 'task' => 'invoice.print', 'verified' => 'signed_server_outcome'], // brand new
            ],
        ]),
    ]];
    $modifiedTmp = tempnam(sys_get_temp_dir(), 'bcai-inc-');
    file_put_contents($modifiedTmp, json_encode($incArchive, JSON_THROW_ON_ERROR));
    $incRes = AiMasterHub::importArchiveIntoAdminDb($portalDb, $modifiedTmp, false);
    hubAssert($incRes['addedExperiences'] === 1 && $incRes['skippedExperiences'] === 1, 'Incremental import mismatch: ' . json_encode($incRes));
    $before=AiMasterHub::status($portalDb);
    $fp=fopen($modifiedTmp,'wb');
    fwrite($fp,AiTransferVault::PLAIN_MAGIC);
    AiTransferVault::writePlainFrame($fp,json_encode($incArchive,JSON_THROW_ON_ERROR));
    $part=gzdeflate('fixture');
    AiTransferVault::writePlainFrame($fp,json_encode(['bill/test-only.json',7,hash('sha256','fixture'),strlen($part),hash('sha256',$part),2]));
    AiTransferVault::writeRawFrame($fp,$part);
    AiTransferVault::writePlainFrame($fp,'END');
    fclose($fp);
    try{
        AiMasterHub::importArchiveIntoAdminDb($portalDb,$modifiedTmp);
        throw new RuntimeException('Incomplete release accepted');
    }catch(InvalidArgumentException){}
    hubAssert(!$portalDb->inTransaction()&&AiMasterHub::status($portalDb)['assetsCount']===$before['assetsCount'],'Partial import persisted');
    $portalDb->exec('DELETE FROM billcraft_admin_ai_asset_chunks LIMIT 1');
    try{
        AiMasterHub::exportMasterArchiveToTempFile($portalDb);
        throw new LogicException('Incomplete model exported');
    }catch(RuntimeException $e){hubAssert(str_contains($e->getMessage(),'damaged master asset'),'Wrong failure');}
    $portalDb->exec("UPDATE billcraft_admin_ai_master SET payload_sha256=REPEAT('0',64) WHERE slot_key='mind_bundle'");
    try{
        AiMasterHub::exportMasterArchiveToTempFile($portalDb);
        throw new RuntimeException('Damaged master exported');
    }catch(UnexpectedValueException){}

    // 7. Tenant isolation checks: billcraft_pro.html must NOT load ai-browser-transfer.js
    $tenantHtml = (string)file_get_contents(__DIR__ . '/../billcraft_pro.html');
    hubAssert(!str_contains($tenantHtml, 'ai-browser-transfer.js'), 'billcraft_pro.html must NOT include ai-browser-transfer.js');

    echo "PASS Admin AI Master DB (chunked 73 assets, verified live sync, incremental non-repeating import, full ~20 MB DB export, tenant isolation)\n";
} finally {
    foreach ([$exportedTmp, $modifiedTmp] as $p) {
        if ($p !== null && is_file($p)) {
            @unlink($p);
        }
    }
    foreach ([$portalDbName, $companyDbName] as $db) {
        try {
            $adminPdo->exec("DROP DATABASE IF EXISTS `$db`");
        } catch (Throwable) {
        }
    }
}
