<?php
declare(strict_types=1);
/* Copyright (c) 2026 BillCraft Pro. All Rights Reserved. Proprietary License: Personal device use only; publishing, redistribution, or selling is prohibited (see ../LICENSE.txt). */

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg' && !defined('BILLCRAFT_INTERNAL')) {
    http_response_code(404);
    exit;
}

/**
 * Central portal MySQL configuration for BillCraft Pro.
 *
 * Read all connection details strictly from server environment variables.
 * Do not commit hostnames, usernames, ports, databases, SSL flags, or passwords.
 *
 * Environment variables:
 *   BILLCRAFT_ACCOUNT_DB_URI   (optional full mysql:// URI)
 *   BILLCRAFT_ACCOUNT_DB_HOST
 *   BILLCRAFT_ACCOUNT_DB_PORT
 *   BILLCRAFT_ACCOUNT_DB_NAME
 *   BILLCRAFT_ACCOUNT_DB_USER
 *   BILLCRAFT_ACCOUNT_DB_PASS  (defaults to '')
 *   BILLCRAFT_ACCOUNT_DB_SSL   ('true' = SSL + cert check only, 'false' = no SSL, unset = auto)
 *   BILLCRAFT_ACCOUNT_DB_CA    (optional CA PEM file path)
 */
$sslEnv = getenv('BILLCRAFT_ACCOUNT_DB_SSL');
$sslRequired = ($sslEnv !== false && trim((string)$sslEnv) !== '')
    ? filter_var($sslEnv, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
    : null;

$config = [
    'uri' => (string)(getenv('BILLCRAFT_ACCOUNT_DB_URI') ?: ''),
    'host' => (string)(getenv('BILLCRAFT_ACCOUNT_DB_HOST') ?: ''),
    'port' => (int)(getenv('BILLCRAFT_ACCOUNT_DB_PORT') ?: 0),
    'dbname' => (string)(getenv('BILLCRAFT_ACCOUNT_DB_NAME') ?: ''),
    'user' => (string)(getenv('BILLCRAFT_ACCOUNT_DB_USER') ?: ''),
    'pass' => (string)(getenv('BILLCRAFT_ACCOUNT_DB_PASS') ?: ''),
    'ssl_required' => $sslRequired,
];

$caEnv = getenv('BILLCRAFT_ACCOUNT_DB_CA');
if ($caEnv !== false && trim((string)$caEnv) !== '') {
    $config['ssl_ca'] = trim((string)$caEnv);
}

return $config;
