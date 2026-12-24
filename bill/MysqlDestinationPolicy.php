<?php
declare(strict_types=1);

function bcMysqlDestinationMatches(string $firstHost, int $firstPort, string $secondHost, int $secondPort): bool
{
    $normalizeHost = static fn(string $value): string =>
        strtolower(rtrim(trim($value, " \t\n\r\0\x0B[]"), '.'));
    return $firstPort === $secondPort
        && $normalizeHost($firstHost) !== ''
        && $normalizeHost($firstHost) === $normalizeHost($secondHost);
}

/**
 * Trusted public managed MySQL provider hostname suffixes.
 * Localhost/private IPs stay excluded here and require explicit admin approval
 * or BILLCRAFT_MYSQL_PRIVATE_DESTINATIONS to prevent SSRF on shared hosting.
 */
function bcMysqlHostIsTrustedProvider(string $host): bool
{
    $normalized = strtolower(rtrim(trim($host, " \t\n\r\0\x0B[]"), '.'));
    if ($normalized === '' || filter_var($normalized, FILTER_VALIDATE_IP) !== false) {
        return false;
    }
    $trustedSuffixes = [
        'aivencloud.com',           // Aiven for MySQL
        'rds.amazonaws.com',        // AWS RDS / Aurora MySQL
        'sql.goog',                 // Google Cloud SQL DNS / PSC
        'sql-psa.goog',             // Google Cloud SQL PSA endpoints
        'oraclecloud.com',          // Oracle Cloud / HeatWave MySQL
        'oraclevcn.com',            // Oracle Cloud VCN endpoints (still subject to public-IP check)
        'db.ondigitalocean.com',    // DigitalOcean Managed MySQL
        'mysql.database.azure.com', // Microsoft Azure Database for MySQL
        'tidbcloud.com',            // TiDB Cloud (MySQL-compatible)
        'psdb.cloud',               // PlanetScale (covers *.connect.psdb.cloud too)
        'proxy.rlwy.net',           // Railway public TCP Proxy (MySQL)
        'vultrdb.com',              // Vultr Managed MySQL
        'linodedb.net',             // Akamai / Linode Managed MySQL
        'database.cloud.ovh.net',   // OVHcloud Managed MySQL
        'upclouddb.com',            // UpCloud Managed MySQL
        'db.skysql.net',            // MariaDB Cloud / SkySQL
        'skysql.com',               // MariaDB Cloud / SkySQL
        'rds.aliyuncs.com',         // Alibaba Cloud ApsaraDB RDS / PolarDB
        'services.clever-cloud.com',// Clever Cloud Managed MySQL
        'jawsdb.com',               // JawsDB Managed MySQL
    ];
    foreach ($trustedSuffixes as $suffix) {
        $dotSuffix = '.' . $suffix;
        if (str_ends_with($normalized, $dotSuffix) && strlen($normalized) > strlen($dotSuffix)) {
            return true;
        }
    }
    // Hostinger Remote MySQL uses numbered server hostnames (e.g. srv123.hstgr.io).
    if (preg_match('/\Asrv[0-9]+\.hstgr\.io\z/', $normalized) === 1) {
        return true;
    }
    return false;
}

function bcMysqlPrivateDestinationIsAllowed(string $host, int $port): bool
{
    $configured = getenv('BILLCRAFT_MYSQL_PRIVATE_DESTINATIONS');
    if (!is_string($configured) || trim($configured) === '') {
        return false;
    }

    foreach (explode(',', $configured) as $entry) {
        $parts = explode('|', trim($entry), 2);
        if (count($parts) !== 2 || !ctype_digit(trim($parts[1]))) {
            continue;
        }
        $allowedPort = (int)trim($parts[1]);
        if ($allowedPort < 1 || $allowedPort > 65535) {
            continue;
        }
        if (bcMysqlDestinationMatches($parts[0], $allowedPort, $host, $port)) {
            return true;
        }
    }
    return false;
}

function bcMysqlAddressIsGloballyRoutable(string $address): bool
{
    $flags = FILTER_FLAG_GLOBAL_RANGE | FILTER_FLAG_NO_RES_RANGE;
    if (filter_var($address, FILTER_VALIDATE_IP, $flags) === false) {
        return false;
    }
    if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
        $firstOctet = (int)explode('.', $address, 2)[0];
        if ($firstOctet >= 224) {
            return false;
        }
    }
    return true;
}

function bcMysqlDestinationAddresses(string $host): array
{
    $host = trim($host, '[]');
    if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
        return [$host];
    }

    $addresses = [];
    if (function_exists('dns_get_record') && defined('DNS_A') && defined('DNS_AAAA')) {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $record) {
                if (($record['type'] ?? '') === 'A' && isset($record['ip'])) {
                    $addresses[] = (string)$record['ip'];
                } elseif (($record['type'] ?? '') === 'AAAA' && isset($record['ipv6'])) {
                    $addresses[] = (string)$record['ipv6'];
                }
                if (count($addresses) > 32) {
                    throw new InvalidArgumentException('The MySQL host returned too many addresses for destination validation.');
                }
            }
        }
    }
    if (!$addresses && function_exists('gethostbynamel')) {
        $ipv4 = @gethostbynamel($host);
        if (is_array($ipv4)) {
            $addresses = $ipv4;
        }
    }
    if (!$addresses && function_exists('gethostbyname')) {
        $ipv4 = @gethostbyname($host);
        if (is_string($ipv4) && $ipv4 !== $host && filter_var($ipv4, FILTER_VALIDATE_IP) !== false) {
            $addresses = [$ipv4];
        }
    }
    $addresses = array_values(array_unique($addresses));
    if (count($addresses) > 32) {
        throw new InvalidArgumentException('The MySQL host returned too many addresses for destination validation.');
    }
    return $addresses;
}

function bcAssertMysqlDestinationAllowed(string $host, int $port, bool $adminApproved = false): void
{
    if ($host === '' || $port < 1 || $port > 65535) {
        throw new InvalidArgumentException('MySQL destination is invalid.');
    }

    $privateDestinationAllowed = bcMysqlPrivateDestinationIsAllowed($host, $port);
    $addresses = bcMysqlDestinationAddresses($host);
    if (!$addresses && !$privateDestinationAllowed && !$adminApproved) {
        throw new InvalidArgumentException('The MySQL host could not be resolved for destination validation.');
    }
    foreach ($addresses as $address) {
        if (!bcMysqlAddressIsGloballyRoutable($address) && !$privateDestinationAllowed && !$adminApproved) {
            throw new InvalidArgumentException(
                'Connections to private, local, or reserved MySQL destinations are disabled. Configure BILLCRAFT_MYSQL_PRIVATE_DESTINATIONS only for a trusted host and port.'
            );
        }
    }
}
