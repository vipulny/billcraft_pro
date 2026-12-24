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

    foreach (['HOST'=>$host,'PORT'=>$port,'USER'=>$user,'PASS'=>$pass,'NAME'=>$portalDbName,'SSL'=>'0'] as $k=>$v) {
        putenv("BILLCRAFT_ACCOUNT_DB_{$k}={$v}");
    }
    require_once __DIR__.'/../bill/DefenceStore.php';
    $testDir=sys_get_temp_dir().'/bc-defence-test-'.bin2hex(random_bytes(12));
    $original=getenv('BILLCRAFT_DEFENCE_DIR');
    $external=getenv('BILLCRAFT_DEFENCE_RECOVERY_FILE');
    putenv('BILLCRAFT_DEFENCE_RECOVERY_FILE');
    $firstDir=$testDir;
    putenv('BILLCRAFT_DEFENCE_DIR='.$firstDir);
    mkdir($firstDir,0700);
    $audit=$firstDir.'/audit-'.gmdate('Y-m-d').'.jsonl';
    touch($audit);
    assertSeed(DefenceStore::readyForLearning($portalDb),'Empty audit file blocked provisioning');
    unlink($audit);
    $file=$firstDir.'/runtime.key';
    assertSeed(!file_exists($file),'Unexpected local key created');
    $probe=DefenceStore::mac('probe','test');
    $connect=static fn()=>new PDO("mysql:host=$host;port=$port;dbname=$portalDbName;charset=utf8mb4",$user,$pass,$opts);
    assertSeed(DefenceStore::readyForLearning($connect()) && DefenceStore::mac('probe','test')===$probe,'Reconnect lost signing key');
    $portalDb->exec("UPDATE billcraft_defence_keys SET fingerprint=REPEAT('0',64)");
    assertSeed(!DefenceStore::readyForLearning($connect()),'Damaged signing row accepted');
    $portalDb->exec("DROP TABLE billcraft_defence_keys");
    $auto=getenv('BILLCRAFT_AUTO_PROVISION');
    putenv('BILLCRAFT_AUTO_PROVISION=0');
    assertSeed(!DefenceStore::readyForLearning($connect()),'Disabled provisioning ran');
    putenv($auto===false?'BILLCRAFT_AUTO_PROVISION':'BILLCRAFT_AUTO_PROVISION='.$auto);
    file_put_contents($audit,"previous signed activity\n");
    assertSeed(!DefenceStore::readyForLearning($connect()),'Nonempty audit bypassed');
    unlink($audit);
    $legacy=random_bytes(32);
    file_put_contents($file,$legacy);
    $probe=hash_hmac('sha256',"probe\0test",$legacy);
    assertSeed(DefenceStore::readyForLearning($portalDb) && DefenceStore::mac('probe','test')===$probe,'Legacy migration failed');
    unlink($file);
    $portalDb->exec("DROP TABLE billcraft_defence_keys");
    $wrap=random_bytes(32);
    $nonce=random_bytes(12);
    $cipher=openssl_encrypt($legacy,'aes-256-gcm',$wrap,OPENSSL_RAW_DATA,$nonce,$tag,'billcraft-runtime-v1');
    $portalDb->exec("CREATE TABLE billcraft_defence_recovery(id INT PRIMARY KEY, fingerprint CHAR(64), envelope BINARY(60))");
    $portalDb->prepare("INSERT INTO billcraft_defence_recovery VALUES (1,?,?)")->execute([hash('sha256',$legacy),$nonce.$tag.$cipher]);
    assertSeed(!DefenceStore::readyForLearning($connect()),'Missing recovery secret ignored');
    file_put_contents($firstDir.'/runtime.recovery',$wrap);
    chmod($firstDir.'/runtime.recovery',0600);
    $stale=random_bytes(32);
    file_put_contents($file,$stale);
    assertSeed(DefenceStore::readyForLearning($connect()) && DefenceStore::mac('probe','test')===$probe,'Encrypted migration failed');
    assertSeed(file_get_contents($file)===$stale,'Existing local file overwritten');
    unlink($file);
    unlink($firstDir.'/runtime.recovery');
    $portalDb->exec("DROP TABLE billcraft_defence_recovery");
    rmdir($firstDir);
    assertSeed(AiMasterHub::ensureSeedExtractedToAdminDb($portalDb), 'Missing admin seed');
    $fy='FY 2026-27';
    foreach ([$scope1,$scope2] as $scope) {
        $_SESSION=$scope;
        assertSeed(bcAiInitializeProfile($fy),'First profile missing');
        assertSeed(!bcAiInitializeProfile($fy),'Existing profile overwritten');
        assertSeed(bcAiInitializeProfile('FY 2027-28'),'FY isolation failed');
    }
    assertSeed((int)$portalDb->query('SELECT COUNT(*) FROM billcraft_admin_ai_profiles')->fetchColumn()===4,'Isolated profiles missing');
    $store=bcAiStorage();
    $portalDb->exec('RENAME TABLE billcraft_defence_keys TO saved_keys');
    assertSeed(!DefenceStore::readyForLearning($connect()),'Signed database silently rekeyed');
    $portalDb->exec('RENAME TABLE saved_keys TO billcraft_defence_keys');
    $portalDb->exec('UPDATE billcraft_defence_keys SET id=7 WHERE id=1');
    assertSeed(DefenceStore::readyForLearning($connect()) && DefenceStore::recoveryNotice()==='' &&
        DefenceStore::mac('probe','test')===$probe,'Restored singleton key not recognized');
    $portalDb->exec('INSERT INTO billcraft_defence_keys(id,secret_bytes,fingerprint) SELECT 8,secret_bytes,fingerprint FROM billcraft_defence_keys WHERE id=7');
    assertSeed(!DefenceStore::readyForLearning($connect()),'Ambiguous signing records accepted');
    $portalDb->exec('DELETE FROM billcraft_defence_keys WHERE id=8');
    $portalDb->exec('UPDATE billcraft_defence_keys SET id=1 WHERE id=7');
    assertSeed(bcMicroAiLoadProfile($companyDb2,$fy)['defenceOnline'],'Database-only profile unavailable');
    assertSeed(DefenceStore::mac("probe","test")===$probe,"Profile did not restore original key");
    $opts=['businessLearning'=>true,'chatLearning'=>true,'learning'=>true,'adaptive'=>true];
    $model=['invoice'=>['base'=>'','data'=>'{"n":42}']];
    $saved=bcPersonalModels($fy,$opts,$model);
    assertSeed(bcPersonalModels($fy,$opts)===$saved && $saved['models']['invoice']['data']==='{"n":42}','Second device restore failed');
    $model['invoice']['data']='{"n":1}';
    assertSeed(bcPersonalModels($fy,$opts,$model)===$saved,'Stale device overwrote newer model');
    $beforeShare=BrowserLearning::read($store);
    $timing=json_encode(['v'=>1,'stats'=>['save'=>['n'=>3,'ms'=>245.3,'at'=>time()*1000]]]);
    bcPersonalModels($fy,$opts,['strategy'=>['base'=>'','data'=>$timing]]);
    $published=BrowserLearning::read($store);
    assertSeed(($published['strategy']['save']??0)!==($beforeShare['strategy']['save']??null),'Accepted timing did not contribute');
    assertSeed(bcPersonalModels($fy,$opts)['models']['strategy']['data']===$timing,'Timing restore failed');
    assertSeed(!isset(bcPersonalModels($fy,['learning'=>true])['models']['strategy']),'Adaptive opt-out ignored');
    foreach ([str_replace('save','privateName',$timing),str_replace('245.3','-1',$timing)] as $bad) {
        try {
            bcPersonalModels($fy,$opts,['strategy'=>['base'=>hash('sha256',$timing),'data'=>$bad]]);
            throw new RuntimeException('Invalid strategy accepted');
        } catch (InvalidArgumentException $expected) {}
    }
    bcPersonalModels($fy,$opts,['strategy'=>['base'=>'','data'=>str_replace('245.3','12.0',$timing)]]);
    assertSeed(BrowserLearning::read($store)===$published,'Stale tab changed shared scheduling');
    assertSeed(!bcPersonalModels('FY 2027-28',$opts)['models'],'FY leak');
    if (extension_loaded('mbstring')) {
        $reply=bcChatReply($companyDb2,'fixture',$fy,['question'=>'मेरी पोटली का मतलब खर्च है'],'admin','admin');
        assertSeed($reply['reviewRequested'] && !$reply['aliasSaved'],'Suggestion not queued');
        assertSeed(!bcChatLoadAliases($companyDb2,$fy),'Pending suggestion used');
        assertSeed(bcChatSuggestAlias($companyDb2,$fy,'test','profit','read')===null,'Read-only submission');
        $queue=ChatReview::review($store,'list',0,1);
        $reviewId=(int)$queue['rows'][0]['id'];
        ChatReview::review($store,'confirm',$reviewId,1);
    }
    $_SESSION=$scope2+['billcraft_account_user_type'=>'client','billcraft_account_client_id'=>7];
    assertSeed(!bcPersonalModels($fy,$opts)['models'] ,'Client leak');
    $client=bcPersonalModels($fy,$opts,[],true);
    assertSeed(($client['shared']['strategy']['save']??0)>0 && isset($client['shared']['brain']['epochs'],
        $client['shared']['digitalMind']['digest']), 'Client did not get shared inference');
    assertSeed(!isset($client['shared']['invoice']) && !isset($client['shared']['rules']) && !$client['models'],'Private model escaped');
    assertSeed(!bcPersonalModels($fy,['learning'=>true],[],true)['shared'],'Adaptive opt-out ignored');
    if (extension_loaded('mbstring')) {
        assertSeed(bcChatAliasNormalize($companyDb2,'FY 2027-28','मेरी पोटली')==='expenses','Global approval failed');
    }
    $_SESSION=$scope1;
    assertSeed(!bcPersonalModels($fy,$opts)['models'],'Database leak');
    assertSeed(bcPersonalModels($fy,$opts,[],true)['shared']===$client['shared'],'Second workspace missed shared learning');
    $_SESSION=$scope2;
    require_once __DIR__.'/../bill/AiDiagnostics.php';
    $empty=AiDiagnostics::read($companyDb1);
    assertSeed(!$empty['profiles'] && !$empty['live'],'Empty diagnostics failed');
    AiDiagnostics::mark($fy,'first','running',true);
    AiDiagnostics::mark($fy,'second','running',true);
    AiDiagnostics::mark($fy,'first','saved',false);
    $stats=AiDiagnostics::read($store);
    assertSeed($stats['running']===1 && $stats['profiles']===4,'Overlapping batch state lost');
    assertSeed($stats['models']['Invoice models']['count']===1,'Missing saved model');
    assertSeed(!str_contains(json_encode($stats,JSON_UNESCAPED_UNICODE),'पोटली'),'Private alias leaked');
    AiDiagnostics::mark($fy,'second','deferred',true);
    $store->exec("UPDATE billcraft_admin_ai_profiles SET memory_json=JSON_SET(memory_json,'$.liveChanges',JSON_OBJECT('more',1)) LIMIT 1");
    $store->exec("INSERT INTO billcraft_admin_ai_experience VALUES ('diag-test','calculate_invoice','live','{}',NOW())");
    $stats=AiDiagnostics::read($store);
    assertSeed($stats['pending']===1 && $stats['deferred']===1 && !$stats['running'],'Pending batch missing');
    assertSeed($stats['tasks']['Invoice calculations']['count']>0,'Task breakdown missing');
    $ref=substr(bcAiScope($fy),0,16);
    assertSeed(AiDiagnostics::details($store,$ref)['share']===null,'No calls should not imply 0%');
    $add=$store->prepare("INSERT INTO billcraft_admin_ai_experience VALUES (?,'load_counts','live',?,NOW())");
    foreach(['mcp','api','mcp'] as $n=>$route) {
        $add->execute(['diag-call-'.$n,json_encode(['route'=>$route,'verified'=>'signed_server_outcome','success'=>true])]);
    }
    bcPersonalModels($fy,$opts,['rules'=>['base'=>'','data'=>json_encode([
        ['private-formula',['rules'=>['secret'],'streak'=>5]],['another',['rules'=>[]]],['dashboard_chart_data/workflow',['paths'=>[['path'=>'SELECT → bcReportCacheGet → SELECT']],'correct'=>3,'tested'=>4]]
    ])]]);
    $counts=AiDiagnostics::read($store)['byAI'];
    assertSeed($counts['mcp']['saved']===2 && $counts['mcp']['today']===2,'MCP learning count failed');
    assertSeed($counts['digital']['saved']===3 && $counts['digital']['today']===3,'Unsigned example counted');
    assertSeed($counts['rules']['today']===3 && $counts['invoice']['saved']===1,'Model counts failed');
    if (extension_loaded('mbstring')) {
        bcChatSuggestAlias($companyDb2,$fy,'मेरी पोटली','expenses','admin');
        assertSeed(AiDiagnostics::read($store)['byAI']['chat']['today']===1,'Repeated alias counted twice');
        ChatReview::review($store,'delete',$reviewId,1);
        assertSeed(!bcChatLoadAliases($companyDb2,$fy),'Deleted alias still active');
        $_SESSION=$scope2+['billcraft_account_user_type'=>'client','billcraft_account_client_id'=>7];
        assertSeed(bcChatAliasNormalize($companyDb2,'FY 2027-28','मेरी पोटली')==='मेरी पोटली','Deleted meaning still applies to client');
        $_SESSION=$scope2;
        try {
            bcPersonalModels($fy,$opts,['phrases'=>['base'=>'','data'=>'[]']]);
            throw new RuntimeException('Unreviewed phrase sync accepted');
        } catch (InvalidArgumentException $expected) {}
    }
    $scopeKey=bcAiScope($fy);
    $store->beginTransaction();
    AiDiagnostics::countNew($store,$scopeKey,'micro',7);
    $store->rollBack();
    assertSeed(AiDiagnostics::read($store)['byAI']['micro']['saved']===0,'Rollback counted as saved');
    AiDiagnostics::countNew($store,$scopeKey,'micro',2);
    AiDiagnostics::countNew($store,$scopeKey,'micro',1);
    assertSeed(AiDiagnostics::read($store)['byAI']['micro']===['today'=>3,'saved'=>3],'Daily totals failed');
    $store->exec("UPDATE billcraft_admin_ai_snapshots SET updated_at=NOW()-INTERVAL 1 DAY WHERE module='learning_counts' AND mind_slot='micro'");
    AiDiagnostics::countNew($store,$scopeKey,'micro',1);
    assertSeed(AiDiagnostics::read($store)['byAI']['micro']===['today'=>1,'saved'=>4],'Day rollover failed');
    AiDiagnostics::recordHealth($fy,88);
    AiDiagnostics::workerEpoch($fy,201);
    $details=AiDiagnostics::details($store,$ref);
    assertSeed($details['share']===66.7 && $details['api']===1 && $details['mcp']===2,'MCP share calculation failed');
    assertSeed($details['profile']['rules']===['supported'=>1,'learning'=>0,'unresolved'=>1,'workflows'=>1] &&
        $details['profile']['invoice']['samples']===42 && !str_contains(json_encode($details),'private-formula'),'Rule diagnostics mismatch');
    assertSeed($details['profile']['health']===88 && $details['profile']['workflowRows']===
        [['dashboard_chart_data/workflow','SELECT → bcReportCacheGet → SELECT','Workflow','3 / 4']],'Health or workflow details missing');
    assertSeed($details['profile']['worker']===201,'Browser epoch missing');
    AiDiagnostics::workerEpoch($fy,202);
    $updated=AiDiagnostics::details($store,$ref);
    assertSeed($updated['profile']['worker']===202 && $updated['profile']['epoch']===$details['profile']['epoch'],'Epoch counters mixed');
    assertSeed(!str_contains(json_encode($updated,JSON_UNESCAPED_UNICODE),'पोटली'),'Private details leaked');
    $store->beginTransaction();
    LiveMind::persist($store,$fy,[],[],[],bcAiScope($fy));
    $store->commit();
    assertSeed((int)$portalDb->query('SELECT COUNT(*) FROM billcraft_admin_ai_snapshots')->fetchColumn()>0,'Central snapshots missing');
    foreach ([$companyDb1,$companyDb2] as $db) assertSeed(!$db->query('SHOW TABLES')->fetchAll(),'Unexpected company AI table');
    echo "PASS admin bootstrap, tenant and FY isolation, no workspace writes\n";
} finally {
    if (isset($firstDir)) {
        putenv($original===false?'BILLCRAFT_DEFENCE_DIR':'BILLCRAFT_DEFENCE_DIR='.$original);
        putenv($external===false?'BILLCRAFT_DEFENCE_RECOVERY_FILE':'BILLCRAFT_DEFENCE_RECOVERY_FILE='.$external);
        foreach (glob($firstDir.'/*') as $path) unlink($path);
        @rmdir($firstDir);
    }
    foreach ([$companyDb1Name, $companyDb2Name, $portalDbName] as $db) {
        try {
            $adminPdo->exec("DROP DATABASE IF EXISTS `$db`");
        } catch (Throwable) {
        }
    }
}
