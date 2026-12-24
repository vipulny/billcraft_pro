<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
define('BILLCRAFT_INTERNAL', true);
require_once __DIR__.'/../../bill/portal_storage.php';
require_once __DIR__.'/../../bill/AiMasterHub.php';
if ($argc !== 1) {
    fwrite(STDERR, "Workspace restore is disabled. Run without arguments to initialize the configured admin database.\n");
    exit(1);
}
$created = AiMasterHub::ensureSeedExtractedToAdminDb(bcPortalStorageDb());
echo $created ? "Admin AI initialized.\n" : "No admin AI import needed or no seed available.\n";
