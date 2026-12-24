<?php
declare(strict_types=1);
/* Copyright (c) 2026 BillCraft Pro. All Rights Reserved. Proprietary License: Personal device use only; publishing, redistribution, or selling is prohibited (see ../LICENSE.txt). */

if (!defined('BILLCRAFT_INTERNAL')) {
    http_response_code(404);
    exit;
}

function bcPortalStorageEnv(string $name): string
{
    $v = getenv($name);
    if ($v !== false && $v !== '') {
        return $v;
    }
    foreach ([$_SERVER[$name] ?? null, $_ENV[$name] ?? null] as $cand) {
        if (is_string($cand) && $cand !== '') {
            return $cand;
        }
    }
    return '';
}

function bcPortalStorageDb(?string &$dbKey = null): PDO
{
    static $pdo = null, $connectionKey = null;
    if ($pdo instanceof PDO) {
        $dbKey = $connectionKey;
        return $pdo;
    }

    $fileConfig = [];
    $cfgFile = __DIR__ . '/account_db_config.php';
    if (is_file($cfgFile)) {
        $loaded = require $cfgFile;
        if (is_array($loaded)) {
            $fileConfig = $loaded;
        }
    }

    $uri = trim((string)(bcPortalStorageEnv('BILLCRAFT_ACCOUNT_DB_URI') ?: ($fileConfig['uri'] ?? '')));
    $fields = $uri !== '' ? (@parse_url($uri) ?: []) : [];
    $host = trim((string)(bcPortalStorageEnv('BILLCRAFT_ACCOUNT_DB_HOST') ?: ($fileConfig['host'] ?? ($fields['host'] ?? ''))));
    $uriMatchesHost = !empty($fields['host']) && strcasecmp($host, (string)$fields['host']) === 0;

    $envPort = bcPortalStorageEnv('BILLCRAFT_ACCOUNT_DB_PORT');
    $cfgPort = array_key_exists('port', $fileConfig) ? (int)$fileConfig['port'] : 0;
    $port = ($envPort !== '' && (int)$envPort > 0)
        ? (int)$envPort
        : ($cfgPort > 0 ? $cfgPort : ($uriMatchesHost && !empty($fields['port']) ? (int)$fields['port'] : 3306));

    $dbname = bcPortalStorageEnv('BILLCRAFT_ACCOUNT_DB_NAME');
    if ($dbname === '') $dbname = (string)($fileConfig['dbname'] ?? '');
    if ($dbname === '' && $uriMatchesHost && !empty($fields['path'])) {
        $dbname = rawurldecode(ltrim((string)$fields['path'], '/'));
    }
    if ($dbname === '') {
        $dbname = 'defaultdb';
    }
    $envUser = trim((string)bcPortalStorageEnv('BILLCRAFT_ACCOUNT_DB_USER'));
    $cfgUser = trim((string)($fileConfig['user'] ?? ''));
    $user = $envUser !== ''
        ? $envUser
        : ($cfgUser !== '' ? $cfgUser : ($uriMatchesHost ? trim((string)($fields['user'] ?? '')) : ''));
    if ($user === '') {
        $user = 'avnadmin';
    }
    $pass = (string)(bcPortalStorageEnv('BILLCRAFT_ACCOUNT_DB_PASS') ?: ($fileConfig['pass'] ?? ''));
    if ($pass === '' && $uriMatchesHost && !empty($fields['pass']) && $fields['pass'] !== '<redacted>') {
        $pass = rawurldecode((string)$fields['pass']);
    }

    $envCa = bcPortalStorageEnv('BILLCRAFT_ACCOUNT_DB_CA');
    $hasExplicitCa = $envCa !== '' || array_key_exists('ssl_ca', $fileConfig);
    $caPath = trim((string)($envCa !== '' ? $envCa : ($fileConfig['ssl_ca'] ?? '')));

    $sslMode = 'preferred';
    $sslEnv = bcPortalStorageEnv('BILLCRAFT_ACCOUNT_DB_SSL');
    $cfgSslFlag = array_key_exists('ssl_required', $fileConfig)
        ? filter_var($fileConfig['ssl_required'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
        : (array_key_exists('ssl', $fileConfig)
            ? filter_var($fileConfig['ssl'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
            : null);

    $uriSslMode = null;
    if ($uriMatchesHost && !empty($fields['query'])) {
        $uriQuery = [];
        parse_str((string)$fields['query'], $uriQuery);
        $rawUriSsl = strtolower(trim((string)($uriQuery['ssl-mode'] ?? $uriQuery['ssl_mode'] ?? $uriQuery['ssl'] ?? '')));
        if ($rawUriSsl !== '') {
            $uriSslMode = $rawUriSsl;
        }
    }

    if ($sslEnv !== '') {
        $parsedEnvSsl = filter_var($sslEnv, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($parsedEnvSsl === true) {
            $sslMode = 'required';
        } elseif ($parsedEnvSsl === false) {
            $sslMode = 'disabled';
        }
    } elseif ($cfgSslFlag === true) {
        $sslMode = 'required';
    } elseif ($uriSslMode !== null && in_array($uriSslMode, ['disabled', 'disable', 'none', 'off', 'false', '0'], true)) {
        $sslMode = 'disabled';
    } elseif ($cfgSslFlag === false) {
        $sslMode = 'preferred';
    } elseif ($uriSslMode !== null && in_array($uriSslMode, ['required', 'require', 'verify_ca', 'verify_identity', 'on', 'true', '1'], true)) {
        $sslMode = 'required';
    }

    if ($sslMode !== 'disabled' && $caPath === '' && !$hasExplicitCa && is_file(__DIR__ . '/ca.pem')) {
        $caPath = __DIR__ . '/ca.pem';
    }

    if ($host === '' || $user === '' || $port < 1 || $port > 65535) {
        throw new RuntimeException('Central portal database configuration is incomplete.');
    }
    if ($pass === '<redacted>' || $pass === 'REPLACE_WITH_YOUR_AIVEN_PASSWORD') {
        throw new RuntimeException('Central portal database credentials are not configured.');
    }
    $hasValidCa = $caPath !== '' && is_file($caPath);
    $systemCa = null;
    foreach (['/etc/ssl/certs/ca-certificates.crt', '/etc/pki/tls/certs/ca-bundle.crt', '/etc/ssl/cert.pem', '/usr/local/share/certs/ca-root-nss.crt'] as $sysCaCandidate) {
        if (@is_file($sysCaCandidate) && @is_readable($sysCaCandidate)) {
            $systemCa = $sysCaCandidate;
            break;
        }
    }

    $baseOptions = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => 15,
    ];
    $sslCaAttr = defined('Pdo\\Mysql::ATTR_SSL_CA')
        ? constant('Pdo\\Mysql::ATTR_SSL_CA')
        : (defined('PDO::MYSQL_ATTR_SSL_CA') ? constant('PDO::MYSQL_ATTR_SSL_CA') : null);
    $sslVerifyAttr = defined('Pdo\\Mysql::ATTR_SSL_VERIFY_SERVER_CERT')
        ? constant('Pdo\\Mysql::ATTR_SSL_VERIFY_SERVER_CERT')
        : (defined('PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT') ? constant('PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT') : null);

    $buildSslOpts = static function (string $certPath) use ($baseOptions, $sslCaAttr, $sslVerifyAttr): array {
        $opts = $baseOptions;
        if ($sslCaAttr !== null && $certPath !== '') {
            $opts[$sslCaAttr] = $certPath;
        }
        if ($sslVerifyAttr !== null) {
            $opts[$sslVerifyAttr] = true;
        }
        return $opts;
    };

    $optionCandidates = [];
    if ($sslMode === 'disabled') {
        $optionCandidates[] = $baseOptions;
    } elseif ($sslMode === 'required') {
        $requiredCa = $hasValidCa ? $caPath : ($caPath === '' ? ($systemCa ?? '') : '');
        if ($requiredCa === '' || $sslCaAttr === null) {
            throw new RuntimeException('SSL CA certificate is missing on the server.');
        }
        $optionCandidates[] = $buildSslOpts($requiredCa);
    } else {
        $cleanCfgHost = strtolower(trim((string)$host, '[]'));
        $isLoopbackHost = in_array($cleanCfgHost, ['localhost', '127.0.0.1', '::1', 'localhost.localdomain'], true);
        if ($isLoopbackHost) {
            $optionCandidates[] = $baseOptions;
        }
        if ($hasValidCa && $sslCaAttr !== null) {
            $optionCandidates[] = $buildSslOpts($caPath);
        }
        if ($systemCa !== null && $sslCaAttr !== null && $systemCa !== $caPath) {
            $optionCandidates[] = $buildSslOpts($systemCa);
        }
        if (!$isLoopbackHost) {
            $optionCandidates[] = $baseOptions;
        }
    }

    require_once __DIR__.'/NamedDatabase.php';
    $dsnNoDb = sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $host, $port);
    $pdo = null;
    $lastException = null;
    set_error_handler(static fn(): bool => true);
    try {
        foreach ($optionCandidates as $idx => $opts) {
            $hasMore = $idx < (count($optionCandidates) - 1);
            $usingSslThisAttempt = $sslCaAttr !== null && !empty($opts[$sslCaAttr]);
            $tlsVerified = false;
            try {
                $connection = new PDO($dsnNoDb, $user, $pass, $opts);
                if ($sslMode==='required' || $usingSslThisAttempt) NamedDatabase::verifyTls($connection);
                $tlsVerified = true;
                NamedDatabase::open($connection, $dbname, true);
                $pdo = $connection;
                break;
            } catch (PDOException $e) {
                $lastException = $e;
                $errCode = (int)($e->errorInfo[1] ?? $e->getCode());
                $errMsg = $e->getMessage();
                $isSslFailure = $errCode === 2026
                    || $errCode === 3159
                    || stripos($errMsg, 'SSL') !== false
                    || stripos($errMsg, 'TLS') !== false
                    || stripos($errMsg, 'certificate') !== false
                    || stripos($errMsg, 'handshake') !== false
                    || stripos($errMsg, 'insecure transport') !== false
                    || ($usingSslThisAttempt && (
                        in_array($errCode, [2006, 2013], true)
                        || stripos($errMsg, 'gone away') !== false
                        || stripos($errMsg, 'Lost connection') !== false
                        || stripos($errMsg, 'Packets out of order') !== false
                        || stripos($errMsg, 'reading greeting') !== false
                    ));
                if ($hasMore && $isSslFailure) {
                    continue;
                }
                throw $e;
            } catch (RuntimeException $e) {
                $lastException = $e;
                // In auto mode, fall through to the next CA / non-SSL option only if verifyTls() failed.
                if (!$tlsVerified && $sslMode !== 'required' && $hasMore && $usingSslThisAttempt) {
                    continue;
                }
                throw $e;
            }
        }
    } finally {
        restore_error_handler();
    }
    if (!$pdo instanceof PDO) {
        throw ($lastException instanceof Throwable ? $lastException : new RuntimeException('Unable to connect to portal database.'));
    }

    $dbKey = $connectionKey = hash('sha256', $host . ':' . $port . '/' . $dbname);
    return $pdo;
}

function bcContactEnsureInbox(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS billcraft_contact_inbox (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        sender_name VARCHAR(120) NOT NULL,
        sender_email VARCHAR(254) NOT NULL,
        subject VARCHAR(200) NOT NULL,
        message TEXT NOT NULL,
        rate_key CHAR(64) NOT NULL,
        avatar_key CHAR(32) UNIQUE,
        avatar_jpeg BLOB,
        public_review TINYINT(1) NOT NULL DEFAULT 0,
        message_kind VARCHAR(32) NOT NULL DEFAULT 'contact',
        account_id INT UNSIGNED NULL,
        host_name VARCHAR(253) NULL,
        host_port INT UNSIGNED NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_public_review (public_review, created_at),
        KEY idx_contact_rate (rate_key, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $columns = [];
    foreach ($pdo->query('SHOW COLUMNS FROM billcraft_contact_inbox')->fetchAll(PDO::FETCH_ASSOC) as $column) {
        $columns[(string)$column['Field']] = true;
    }
    $migrations = [
        'avatar_key' => 'ALTER TABLE billcraft_contact_inbox ADD COLUMN avatar_key CHAR(32) UNIQUE, ADD COLUMN avatar_jpeg BLOB',
        'public_review' => 'ALTER TABLE billcraft_contact_inbox ADD COLUMN public_review TINYINT(1) NOT NULL DEFAULT 0, ADD INDEX idx_public_review (public_review, created_at)',
        'message_kind' => 'ALTER TABLE billcraft_contact_inbox ADD COLUMN message_kind VARCHAR(32) NOT NULL DEFAULT \'contact\' AFTER rate_key',
        'account_id' => 'ALTER TABLE billcraft_contact_inbox ADD COLUMN account_id INT UNSIGNED NULL AFTER message_kind',
        'host_name' => 'ALTER TABLE billcraft_contact_inbox ADD COLUMN host_name VARCHAR(253) NULL AFTER account_id',
        'host_port' => 'ALTER TABLE billcraft_contact_inbox ADD COLUMN host_port INT UNSIGNED NULL AFTER host_name',
    ];
    foreach ($migrations as $column => $sql) {
        if (!isset($columns[$column])) {
            $pdo->exec($sql);
        }
    }
}