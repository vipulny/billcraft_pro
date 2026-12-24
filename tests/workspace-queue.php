<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require __DIR__.'/../bill/WorkspaceQueue.php';
if (!getenv('BC_LOOKUP_DSN')) exit("Set BC_LOOKUP_DSN for the isolated database test.\n");
function bcPortalDbConfig(): array { return ['dbname'=>$GLOBALS['name']]; }
function respond(int $status,array $result): never { throw new RuntimeException($result['code'] ?? '',$status); }
function connectQueue(): PDO {
    return new PDO(getenv('BC_LOOKUP_DSN'),getenv('BC_LOOKUP_USER'),getenv('BC_LOOKUP_PASSWORD') ?: '',
        [PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
}
function waitForSave(PDO $db): void {
    try { WorkspaceQueue::enter($db,'save_invoice',[],'new'); }
    catch (RuntimeException $e) {
        if ($e->getCode()===202 && $e->getMessage()==='SAVE_WAITING') return;
        throw $e;
    }
    throw new RuntimeException('Save bypassed a lock or waiting ticket');
}
$name='queue_fixture_'.bin2hex(random_bytes(6));
$_SESSION=['billcraft_mysql_server_config'=>['host'=>'localhost','port'=>3306],'billcraft_mysql_database'=>$name];
$a=connectQueue();
$b=connectQueue();
$a->exec("CREATE DATABASE $name");
try {
    foreach ([$a,$b] as $db) $db->exec("USE $name");
    WorkspaceQueue::ensure($a);
    WorkspaceQueue::enter($a,'save_invoice',[],'new');
    foreach (['Com_insert','Com_delete'] as $counter) {
        if ((int)$a->query("SHOW SESSION STATUS LIKE '$counter'")->fetchColumn(1)!==0)
            throw new RuntimeException('Idle save wrote a ticket');
    }
    waitForSave($b);
    $a->query('SELECT RELEASE_ALL_LOCKS()')->fetchColumn();
    waitForSave($a);
    if ((int)$b->query('SELECT COUNT(*) FROM billcraft_save_queue')->fetchColumn()!==2)
        throw new RuntimeException('Expect two pending tickets');
    echo "Idle save has zero ticket writes. Lock and queue order respected.\n";
} finally {
    $a->exec("DROP DATABASE $name");
}
