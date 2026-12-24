<?php
declare(strict_types=1);
// A separate HTTP route with the same session, FY, permissions and CSRF checks.
// The gate in api.php runs before any action handler.
define('BILLCRAFT_MCP_DATA', true);
require __DIR__.'/api.php';
