<?php
declare(strict_types=1);
require __DIR__.'/../bill/MysqlDestinationPolicy.php';

function checkDestinationPolicy(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function destinationPolicyRejects(string $host, int $port): bool
{
    try {
        bcAssertMysqlDestinationAllowed($host, $port);
        return false;
    } catch (InvalidArgumentException) {
        return true;
    }
}

$previousAllowlist = getenv('BILLCRAFT_MYSQL_PRIVATE_DESTINATIONS');
putenv('BILLCRAFT_MYSQL_PRIVATE_DESTINATIONS');
try {
    checkDestinationPolicy(bcMysqlDestinationMatches('DB.Internal.', 3306, 'db.internal', 3306), 'Host comparison did not normalize DNS case and trailing dots.');
    checkDestinationPolicy(!bcMysqlDestinationMatches('db.internal', 3306, 'db.internal', 3307), 'Host comparison ignored the port.');
    checkDestinationPolicy(bcMysqlAddressIsGloballyRoutable('8.8.8.8'), 'Public IPv4 was rejected.');
    checkDestinationPolicy(bcMysqlAddressIsGloballyRoutable('2001:4860:4860::8888'), 'Public IPv6 was rejected.');
    foreach (['10.0.0.1', '127.0.0.1', '169.254.169.254', '100.64.0.1', '192.0.2.1', '224.0.0.1', '::1', 'fc00::1', 'fe80::1'] as $address) {
        checkDestinationPolicy(!bcMysqlAddressIsGloballyRoutable($address), 'Non-public address was accepted: '.$address);
        checkDestinationPolicy(destinationPolicyRejects($address, 3306), 'Non-public destination was not blocked: '.$address);
    }
    checkDestinationPolicy(
        count(array_filter(bcMysqlDestinationAddresses('localhost'), static fn(string $address): bool => !bcMysqlAddressIsGloballyRoutable($address))) > 0,
        'The localhost hostname was not resolved to its local address.'
    );
    checkDestinationPolicy(bcMysqlHostIsTrustedProvider('mysql-demo.f.aivencloud.com'), 'Aiven host should be trusted.');
    checkDestinationPolicy(bcMysqlHostIsTrustedProvider('mydb.abc.us-east-1.rds.amazonaws.com'), 'AWS RDS host should be trusted.');
    checkDestinationPolicy(bcMysqlHostIsTrustedProvider('inst.proj.asia-south1.sql.goog'), 'Google Cloud SQL host should be trusted.');
    checkDestinationPolicy(bcMysqlHostIsTrustedProvider('inst.global.sql-psa.goog'), 'Google Cloud SQL PSA host should be trusted.');
    checkDestinationPolicy(bcMysqlHostIsTrustedProvider('db.example.oraclecloud.com'), 'Oracle Cloud host should be trusted.');
    checkDestinationPolicy(bcMysqlHostIsTrustedProvider('db.sub.vcn.oraclevcn.com'), 'Oracle VCN host should be trusted.');
    checkDestinationPolicy(bcMysqlHostIsTrustedProvider('cluster-123.db.ondigitalocean.com'), 'DigitalOcean Managed MySQL host should be trusted.');
    foreach (['aivencloud.com', 'evil-aivencloud.com', 'rds.amazonaws.com.evil.com', 'my.ondigitalocean.com', 'sql.goog', 'localhost', '127.0.0.1'] as $untrusted) {
        checkDestinationPolicy(!bcMysqlHostIsTrustedProvider($untrusted), 'Host must not be auto-trusted: '.$untrusted);
    }
    checkDestinationPolicy(destinationPolicyRejects('localhost', 3306), 'The localhost hostname was not blocked.');
    bcAssertMysqlDestinationAllowed('localhost', 3306, true);
    bcAssertMysqlDestinationAllowed('8.8.8.8', 3306);

    putenv('BILLCRAFT_MYSQL_PRIVATE_DESTINATIONS=10.0.0.5|3307');
    bcAssertMysqlDestinationAllowed('10.0.0.5', 3307);
    checkDestinationPolicy(destinationPolicyRejects('10.0.0.5', 3306), 'Private host was allowed on an unlisted port.');
    checkDestinationPolicy(destinationPolicyRejects('10.0.0.6', 3307), 'Unlisted private host was allowed.');
} finally {
    if ($previousAllowlist === false) {
        putenv('BILLCRAFT_MYSQL_PRIVATE_DESTINATIONS');
    } else {
        putenv('BILLCRAFT_MYSQL_PRIVATE_DESTINATIONS='.$previousAllowlist);
    }
}

echo "Workspace MySQL destination policy checks passed\n";
