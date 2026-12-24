<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require __DIR__.'/../bill/WorkspaceTraffic.php';
require __DIR__.'/../bill/AiDiagnostics.php';
function expectTraffic(bool $ok,string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
$api = WorkspaceTraffic::counts('load_page',200,['ok'=>true,'route'=>'mcp']);
expectTraffic($api===['load_page'=>[1,0,0]],'Client route ignored');
expectTraffic(!WorkspaceTraffic::counts('load_page',403,['ok'=>false]),'Denied request');
expectTraffic(!WorkspaceTraffic::counts('portal_login',200,['ok'=>true]),'Login excluded');
expectTraffic(!WorkspaceTraffic::counts('mcp_call',200,['ok'=>true,'tool'=>'learn.record']),'Learning loop excluded');
$call = WorkspaceTraffic::counts('mcp_call',200,['ok'=>true,'tool'=>'db.paginate']);
$batch = WorkspaceTraffic::counts('mcp_batch',200,['ok'=>true,'more'=>true,'results'=>[
    ['tool'=>'db.record','ok'=>true],['tool'=>'db.search','ok'=>false],['tool'=>'db.record','ok'=>true]
]]);
expectTraffic($batch===['load_record'=>[0,2,0],'search_suggestions'=>[0,1,1]],'Partial batch');
define('BILLCRAFT_MCP_DATA',true);
$native=WorkspaceTraffic::counts('load_page',200,['ok'=>true]);
expectTraffic($native===['load_page'=>[0,1,0]],'Native route');
echo "Route checks passed\n";
if (!getenv('BC_TRAFFIC_TEST_DSN')) exit;
$db=new PDO(getenv('BC_TRAFFIC_TEST_DSN'),getenv('BC_TRAFFIC_TEST_USER'),getenv('BC_TRAFFIC_TEST_PASSWORD') ?: '',
    [PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$name='traffic_fixture_'.bin2hex(random_bytes(6));
$db->exec("CREATE DATABASE `$name`");
try {
    $db->exec("USE `$name`");
    expectTraffic(AiDiagnostics::details($db,'')['share']===null,'Empty database');
    WorkspaceTraffic::record($db,$api);
    $initial=AiDiagnostics::details($db,'');
    expectTraffic($initial['share']===0.0 && $initial['api']===1,'API only');
    foreach ([$call,$native,$api,$batch] as $counts) WorkspaceTraffic::record($db,$counts);
    $db->exec('CREATE TABLE billcraft_admin_ai_experience (task VARCHAR(64),source_kind VARCHAR(32),payload_json TEXT)');
    $db->prepare('INSERT INTO billcraft_admin_ai_experience VALUES (?,?,?)')
        ->execute(['load_page','live',json_encode(['route'=>'api','verified'=>'signed_server_outcome'])]);
    $data=AiDiagnostics::details($db,'');
    expectTraffic($data['api']===2 && $data['mcp']===5 && $data['share']===71.4 && $data['errors']===1,'All workspaces');
    expectTraffic($data['routes']['Page loading']===['api'=>2,'mcp'=>2],'No duplicate training samples');
    echo "Database counters and dashboard passed\n";
} finally {
    $db->exec("DROP DATABASE `$name`");
}
