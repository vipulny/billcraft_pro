<?php
declare(strict_types=1);

// Keep database names out of PDO connection strings. USE needs no CREATE grant
// on hosts that provide one existing schema per customer.
final class NamedDatabase
{
    public static function verifyTls(PDO $connection): void
    {
        $cipher=$connection->query("SHOW SESSION STATUS LIKE 'Ssl_cipher'")->fetchColumn(1);
        if (!is_string($cipher) || trim($cipher)==='') {
            throw new RuntimeException('A verified MySQL TLS connection is required.');
        }
    }

    public static function name(mixed $name): string
    {
        if (!is_string($name) || !preg_match('/\A[\x{1}-\x{FFFF}]{1,64}\z/u', $name)
            || strpbrk($name, "/\\.") !== false || str_ends_with($name, ' ')) {
            throw new InvalidArgumentException('Enter a valid MySQL database name (1–64 characters, no slash, dot or trailing space).');
        }
        if (in_array(strtolower($name), ['mysql','information_schema','performance_schema','sys'], true)) {
            throw new InvalidArgumentException('System databases cannot be used for BillCraft.');
        }
        return $name;
    }

    public static function open(PDO $pdo, string $name, bool $create = false): void
    {
        $id = '`'.str_replace('`','``',self::name($name)).'`';
        try {
            $pdo->exec("USE $id");
        } catch (PDOException $error) {
            if (!$create || (int)($error->errorInfo[1] ?? 0) !== 1049) throw $error;
            $pdo->exec("CREATE DATABASE IF NOT EXISTS $id CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            $pdo->exec("USE $id");
        }
    }

    public static function openWorkspace(PDO $pdo, string $name): void
    {
        self::open($pdo, $name, true);
        if ($pdo->query("SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='billcraft_portal_accounts' LIMIT 1")->fetchColumn()) {
            throw new RuntimeException('The admin database cannot be used for workspace data.');
        }
    }
}
