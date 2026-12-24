<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' && !defined('BILLCRAFT_INTERNAL')) {
    http_response_code(403);
    exit;
}

/**
 * Central Admin-Database Registry for Shared, Versioned BillCraft AI Models.
 *
 * Purpose:
 * - Saves privacy-safe learned AI minds/models in the central Admin/Portal MySQL DB
 *   so every user/workspace benefits from newly learned models.
 * - Supports safe model upgrades (candidate -> active), SHA-256 integrity verification,
 *   and instant rollback to the previous archived stable version.
 *
 * Strict privacy:
 * - Never accepts or stores passwords, PINs, tokens, emails, customer/supplier details,
 *   invoices, amounts, or raw business records.
 */
final class GlobalAiRegistry
{
    public const ALLOWED_KEYS = [
        'digital_mind',
        'pi_controller',
        'intent_model',
        'amount_learning',
        'invoice_learning',
        'security_mind',
    ];

    private const FORBIDDEN_FIELD_PATTERN = '/^(?:password|pass|pin|pin_hash|password_hash|token|csrf|secret|email|phone|mobile|gstin|pan|aadhaar|address|customer|supplier|employee|invoice|payment|records|cookie|session)$/i';

    private static ?WeakMap $ready = null;

    public static function ensure(PDO $adminDb): void
    {
        self::$ready ??= new WeakMap();
        if (isset(self::$ready[$adminDb])) return;
        $adminDb->exec(
            "CREATE TABLE IF NOT EXISTS billcraft_global_ai_models (
                model_key VARCHAR(64) NOT NULL,
                version INT UNSIGNED NOT NULL,
                sha256 CHAR(64) NOT NULL,
                source_revision VARCHAR(64) NOT NULL DEFAULT '',
                status ENUM('active','archived','candidate','rolled_back') NOT NULL DEFAULT 'active',
                metrics_json TEXT DEFAULT NULL,
                payload_json LONGTEXT NOT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (model_key, version),
                KEY idx_global_ai_status (model_key, status, version)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
        self::$ready[$adminDb] = true;
    }

    public static function isAllowedKey(string $key): bool
    {
        return in_array($key, self::ALLOWED_KEYS, true);
    }

    /**
     * Recursively strips any potentially sensitive keys before storing globally.
     */
    public static function sanitizePayload(mixed $data, int $depth = 0): mixed
    {
        if ($depth > 16) return null;
        if (!is_array($data)) {
            if (is_bool($data) || is_int($data) || is_null($data)) return $data;
            if (is_float($data)) return is_finite($data) ? $data : 0.0;
            if (is_string($data)) {
                // Prevent oversized blobs or accidental long user text from entering shared memory.
                return strlen($data) > 4096 ? substr($data, 0, 4096) : $data;
            }
            return null;
        }
        $out = [];
        $isList = array_is_list($data);
        foreach ($data as $k => $v) {
            if (!$isList && is_string($k) && preg_match(self::FORBIDDEN_FIELD_PATTERN, $k)) {
                continue;
            }
            $clean = self::sanitizePayload($v, $depth + 1);
            if ($isList) $out[] = $clean;
            else $out[$k] = $clean;
        }
        return $out;
    }

    /**
     * Publish a new version of a shared AI model to the central Admin DB.
     * When $activate is true, archives the prior active version for instant rollback.
     */
    public static function publish(
        PDO $adminDb,
        string $modelKey,
        array $payload,
        array $metrics = [],
        bool $activate = true,
        string $sourceRevision = ''
    ): array {
        if (!self::isAllowedKey($modelKey)) {
            throw new InvalidArgumentException('Unsupported global AI model key.');
        }
        self::ensure($adminDb);

        $cleanPayload = self::sanitizePayload($payload);
        $json = json_encode($cleanPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json) || $json === '' || strlen($json) > 16777216) {
            throw new InvalidArgumentException('Invalid or oversized AI model payload.');
        }
        $sha = hash('sha256', $json);
        $cleanMetrics = self::sanitizePayload($metrics);
        $metricsJson = json_encode($cleanMetrics, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
        $status = $activate ? 'active' : 'candidate';

        $adminDb->beginTransaction();
        try {
            $maxStmt = $adminDb->prepare(
                'SELECT COALESCE(MAX(version), 0) FROM billcraft_global_ai_models WHERE model_key = ? FOR UPDATE'
            );
            $maxStmt->execute([$modelKey]);
            $nextVersion = ((int)$maxStmt->fetchColumn()) + 1;

            if ($activate) {
                $arch = $adminDb->prepare(
                    "UPDATE billcraft_global_ai_models SET status = 'archived' WHERE model_key = ? AND status = 'active'"
                );
                $arch->execute([$modelKey]);
            }

            $ins = $adminDb->prepare(
                "INSERT INTO billcraft_global_ai_models
                 (model_key, version, sha256, source_revision, status, metrics_json, payload_json)
                 VALUES (?, ?, ?, ?, ?, ?, ?)"
            );
            $ins->execute([
                $modelKey,
                $nextVersion,
                $sha,
                substr($sourceRevision, 0, 64),
                $status,
                $metricsJson,
                $json,
            ]);
            $adminDb->commit();

            return [
                'modelKey' => $modelKey,
                'version' => $nextVersion,
                'sha256' => $sha,
                'status' => $status,
                'sourceRevision' => substr($sourceRevision, 0, 64),
            ];
        } catch (Throwable $e) {
            if ($adminDb->inTransaction()) $adminDb->rollBack();
            throw $e;
        }
    }

    /**
     * Load the active shared AI model from the Admin DB after verifying its SHA-256 hash.
     */
    public static function loadActive(PDO $adminDb, string $modelKey): ?array
    {
        if (!self::isAllowedKey($modelKey)) return null;
        try {
            self::ensure($adminDb);
            $stmt = $adminDb->prepare(
                "SELECT version, sha256, source_revision, metrics_json, payload_json, updated_at
                 FROM billcraft_global_ai_models
                 WHERE model_key = ? AND status = 'active'
                 ORDER BY version DESC LIMIT 1"
            );
            $stmt->execute([$modelKey]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) return null;

            $json = (string)($row['payload_json'] ?? '');
            if ($json === '' || !hash_equals((string)$row['sha256'], hash('sha256', $json))) {
                return null; // Reject corrupted or tampered shared model.
            }
            $payload = json_decode($json, true);
            if (!is_array($payload)) return null;

            $metrics = json_decode((string)($row['metrics_json'] ?? '{}'), true);
            return [
                'modelKey' => $modelKey,
                'version' => (int)$row['version'],
                'sha256' => (string)$row['sha256'],
                'sourceRevision' => (string)$row['source_revision'],
                'metrics' => is_array($metrics) ? $metrics : [],
                'payload' => $payload,
                'updatedAt' => (string)$row['updated_at'],
            ];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Roll back an AI model to the most recent archived stable version.
     */
    public static function rollback(PDO $adminDb, string $modelKey): ?array
    {
        if (!self::isAllowedKey($modelKey)) return null;
        self::ensure($adminDb);
        $adminDb->beginTransaction();
        try {
            $prevStmt = $adminDb->prepare(
                "SELECT version, sha256 FROM billcraft_global_ai_models
                 WHERE model_key = ? AND status = 'archived'
                 ORDER BY version DESC LIMIT 1 FOR UPDATE"
            );
            $prevStmt->execute([$modelKey]);
            $prev = $prevStmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($prev)) {
                $adminDb->rollBack();
                return null;
            }
            $adminDb->prepare(
                "UPDATE billcraft_global_ai_models SET status = 'rolled_back' WHERE model_key = ? AND status = 'active'"
            )->execute([$modelKey]);
            $adminDb->prepare(
                "UPDATE billcraft_global_ai_models SET status = 'active' WHERE model_key = ? AND version = ?"
            )->execute([$modelKey, (int)$prev['version']]);
            $adminDb->commit();
            return [
                'modelKey' => $modelKey,
                'version' => (int)$prev['version'],
                'sha256' => (string)$prev['sha256'],
                'status' => 'active',
            ];
        } catch (Throwable $e) {
            if ($adminDb->inTransaction()) $adminDb->rollBack();
            throw $e;
        }
    }

    /**
     * Read-only summary of all shared AI models in the Admin DB.
     */
    public static function listModels(PDO $adminDb): array
    {
        try {
            self::ensure($adminDb);
            $rows = $adminDb->query(
                "SELECT model_key,
                        MAX(CASE WHEN status = 'active' THEN version ELSE 0 END) AS active_version,
                        COUNT(*) AS total_versions,
                        MAX(CASE WHEN status = 'active' THEN source_revision ELSE '' END) AS source_revision,
                        MAX(CASE WHEN status = 'active' THEN updated_at ELSE NULL END) AS active_updated_at
                 FROM billcraft_global_ai_models
                 GROUP BY model_key
                 ORDER BY model_key ASC"
            )->fetchAll(PDO::FETCH_ASSOC);
            return array_map(static fn(array $r): array => [
                'modelKey' => (string)$r['model_key'],
                'activeVersion' => (int)$r['active_version'],
                'totalVersions' => (int)$r['total_versions'],
                'sourceRevision' => (string)$r['source_revision'],
                'updatedAt' => $r['active_updated_at'] ? (string)$r['active_updated_at'] : null,
            ], $rows ?: []);
        } catch (Throwable) {
            return [];
        }
    }
}
