<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' && !defined('BILLCRAFT_INTERNAL')) {
    http_response_code(403);
    exit;
}

/**
 * BillCraft MCP AI — Integration-Based (PI) Adaptive Server Load Controller.
 *
 * Mathematical model:
 *   e(t) = targetLoad - actualLoad
 *   I(t) = clamp(I(t-1) + e(t) * dt, -I_MAX, +I_MAX)   [anti-windup]
 *   u(t) = Kp * e(t) + Ki * I(t)
 *
 * Design guarantees:
 * - Zero external APIs or dependencies.
 * - Zero extra MySQL queries on normal fast requests (lightweight locked state file).
 * - Optional versioned persistence to MySQL (survives server restarts).
 * - Deterministic fallback if state file or DB is unavailable/corrupted.
 * - Stores ONLY aggregate numeric metrics (never passwords, PINs, tokens, or client data).
 * - Never bypasses authentication, workspace isolation, ACID transactions, or mysqlHostIsAllowed().
 * - Never claims autoscaling occurred when infrastructure is unavailable; emits recommendations only.
 */
final class McpAdaptiveController
{
    private const VERSION = 1;
    private const STATE_FILE = 'mcp-pi-controller.json';
    private static array $stateCache = [];

    // Safe deterministic fallback limits (used on cold start or failure).
    public const FALLBACK_READ_LIMIT = 32;
    public const FALLBACK_BG_LIMIT = 4;
    public const FALLBACK_CACHE_TTL = 15;

    // Hard safety bounds.
    private const MIN_READ_LIMIT = 4;
    private const MAX_READ_LIMIT = 256;
    private const MIN_BG_LIMIT = 1;
    private const MAX_BG_LIMIT = 32;
    private const MIN_CACHE_TTL = 5;
    private const MAX_CACHE_TTL = 120;

    // PI controller tuning parameters.
    private const TARGET_LOAD = 0.65;
    private const HYSTERESIS_BAND = 0.04;
    private const COOLDOWN_SEC = 5.0;
    private const INTEGRAL_MAX = 4.0;
    private const EMERGENCY_LOAD = 0.90;
    private const EMERGENCY_ERROR_RATE = 0.25;

    private const CRITICAL_ACTIONS = [
        'save_invoice', 'save_payment', 'save_purchase_entry', 'save_expense',
        'pay_expense', 'save_stock_movement', 'save_product', 'save_contra_entry',
        'save_journal_entry', 'ledger_post', 'ledger_reverse', 'save_tds_payment',
        'save_tax_payment', 'save_loan_entry', 'save_supplier_repayment',
        'save_employee_pf_payment', 'employee_other_deduction', 'save_payroll',
        'save_fixed_asset', 'save_manual_tax_record', 'save_company_module_record',
        'save_entry', 'save_delta', 'save_record', 'save_customer',
        'delete_invoice', 'delete_record', 'delete_customer', 'delete_product',
        'client_save', 'client_delete', 'ai_action_commit',
    ];

    private const BACKGROUND_ACTIONS = [
        'sync_heartbeat', 'support_bell_tickets', 'recalculate_totals_chunk',
        'ai_bootstrap_trained', 'ai_bootstrap_progress', 'search_index_migrate',
        'export_backup', 'export_sqlite_backup', 'ai_model_sync',
    ];

    public static function classify(string $action, array $request = []): string
    {
        if ($action === 'mcp_call') {
            $tool = (string)($request['tool'] ?? '');
            if (in_array($tool, ['db.record', 'db.search', 'db.paginate', 'db.report', 'calc.split_summary', 'learn.profile'], true)) {
                return 'read';
            }
            if (str_starts_with($tool, 'learn.') || str_starts_with($tool, 'optimize.')) {
                return 'background';
            }
        }
        if (in_array($action, self::CRITICAL_ACTIONS, true)) {
            return 'critical';
        }
        if (in_array($action, self::BACKGROUND_ACTIONS, true)) {
            return 'background';
        }
        return 'read';
    }

    public static function defaultPolicy(): array
    {
        return [
            'version' => 1,
            'readLimit' => self::FALLBACK_READ_LIMIT,
            'bgLimit' => self::FALLBACK_BG_LIMIT,
            'cacheTtlSec' => self::FALLBACK_CACHE_TTL,
            'kp' => 0.35,
            'ki' => 0.08,
            'validated' => true,
            'avgMs' => 0.0,
            'errorRate' => 0.0,
            'samples' => 0,
        ];
    }

    public static function defaultState(): array
    {
        $policy = self::defaultPolicy();
        return [
            'schemaVersion' => self::VERSION,
            'integral' => 0.0,
            'lastEvalAt' => 0.0,
            'lastAdjustAt' => 0.0,
            'lastLoadScore' => 0.0,
            'lastError' => 0.0,
            'lastControl' => 0.0,
            'emaMs' => 45.0,
            'emaErrorRate' => 0.0,
            'emaDbThreads' => 1.0,
            'emaQueueDepth' => 0.0,
            'windowSamples' => 0,
            'windowErrors' => 0,
            'windowMsSum' => 0.0,
            'mode' => 'normal',
            'consecutiveFailures' => 0,
            'rollbacks' => 0,
            'promotions' => 0,
            'activePolicy' => $policy,
            'stablePolicy' => $policy,
            'history' => [],
        ];
    }

    private static function clamp(float $v, float $min, float $max): float
    {
        if (!is_finite($v)) return $min;
        return max($min, min($max, $v));
    }

    private static function statePath(string $dir): string
    {
        return rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . self::STATE_FILE;
    }

    public static function loadState(string $dir): array
    {
        if (isset(self::$stateCache[$dir])) {
            return self::$stateCache[$dir];
        }
        $path = self::statePath($dir);
        if ($dir === '' || !is_file($path)) {
            return self::$stateCache[$dir] = self::defaultState();
        }
        $raw = @file_get_contents($path);
        if (!is_string($raw) || $raw === '' || strlen($raw) > 262144) {
            return self::$stateCache[$dir] = self::defaultState();
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || ($decoded['schemaVersion'] ?? 0) !== self::VERSION) {
            return self::$stateCache[$dir] = self::defaultState();
        }
        return self::$stateCache[$dir] = self::sanitizeState($decoded);
    }

    private static function sanitizeState(array $s): array
    {
        $base = self::defaultState();
        foreach (['integral', 'lastEvalAt', 'lastAdjustAt', 'lastLoadScore', 'lastError', 'lastControl', 'emaMs', 'emaErrorRate', 'emaDbThreads', 'emaQueueDepth', 'windowMsSum'] as $k) {
            if (isset($s[$k]) && is_numeric($s[$k]) && is_finite((float)$s[$k])) {
                $base[$k] = (float)$s[$k];
            }
        }
        foreach (['windowSamples', 'windowErrors', 'consecutiveFailures', 'rollbacks', 'promotions'] as $k) {
            if (isset($s[$k]) && is_numeric($s[$k])) {
                $base[$k] = max(0, (int)$s[$k]);
            }
        }
        $base['integral'] = self::clamp($base['integral'], -self::INTEGRAL_MAX, self::INTEGRAL_MAX);
        $base['emaErrorRate'] = self::clamp($base['emaErrorRate'], 0.0, 1.0);
        $mode = (string)($s['mode'] ?? 'normal');
        $base['mode'] = in_array($mode, ['normal', 'throttled', 'backpressure', 'emergency', 'fallback'], true) ? $mode : 'normal';
        $base['activePolicy'] = self::sanitizePolicy(is_array($s['activePolicy'] ?? null) ? $s['activePolicy'] : $base['activePolicy']);
        $base['stablePolicy'] = self::sanitizePolicy(is_array($s['stablePolicy'] ?? null) ? $s['stablePolicy'] : $base['stablePolicy']);
        $base['history'] = is_array($s['history'] ?? null) ? array_slice(array_values($s['history']), -20) : [];
        return $base;
    }

    private static function sanitizePolicy(array $p): array
    {
        $d = self::defaultPolicy();
        return [
            'version' => max(1, (int)($p['version'] ?? $d['version'])),
            'readLimit' => (int)self::clamp((float)($p['readLimit'] ?? $d['readLimit']), self::MIN_READ_LIMIT, self::MAX_READ_LIMIT),
            'bgLimit' => (int)self::clamp((float)($p['bgLimit'] ?? $d['bgLimit']), self::MIN_BG_LIMIT, self::MAX_BG_LIMIT),
            'cacheTtlSec' => (int)self::clamp((float)($p['cacheTtlSec'] ?? $d['cacheTtlSec']), self::MIN_CACHE_TTL, self::MAX_CACHE_TTL),
            'kp' => self::clamp((float)($p['kp'] ?? $d['kp']), 0.05, 1.2),
            'ki' => self::clamp((float)($p['ki'] ?? $d['ki']), 0.01, 0.4),
            'validated' => (bool)($p['validated'] ?? false),
            'avgMs' => max(0.0, (float)($p['avgMs'] ?? 0.0)),
            'errorRate' => self::clamp((float)($p['errorRate'] ?? 0.0), 0.0, 1.0),
            'samples' => max(0, (int)($p['samples'] ?? 0)),
        ];
    }

    /**
     * Computes a composite server load score in [0, 1] using multiple signals
     * (never CPU alone): memory, OS load, DB threads, latency, error rate, queue depth.
     */
    public static function measureLoad(array $state, array $signals = []): float
    {
        $memLimitMb = max(32.0, min(1024.0, (float)(getenv('BILLCRAFT_LEARN_MEMORY_MB') ?: 128)));
        $memRatio = self::clamp((memory_get_usage(true) / 1048576.0) / $memLimitMb, 0.0, 1.0);

        $cpuRatio = 0.0;
        if (function_exists('sys_getloadavg')) {
            $la = @sys_getloadavg();
            if (is_array($la) && isset($la[0]) && is_numeric($la[0])) {
                $cores = max(1, (int)(getenv('BILLCRAFT_CPU_CORES') ?: 4));
                $cpuRatio = self::clamp(((float)$la[0]) / $cores, 0.0, 1.0);
            }
        }

        $activeSlotRatio = isset($signals['slotRatio']) ? self::clamp((float)$signals['slotRatio'], 0.0, 1.0) : 0.0;
        $dbThreads = isset($signals['dbThreads']) ? (float)$signals['dbThreads'] : (float)($state['emaDbThreads'] ?? 1.0);
        $dbThreadLimit = max(4.0, (float)(getenv('BILLCRAFT_MAX_DB_THREADS') ?: 24));
        $dbRatio = self::clamp($dbThreads / $dbThreadLimit, 0.0, 1.0);

        $latencyMs = isset($signals['latencyMs']) ? (float)$signals['latencyMs'] : (float)($state['emaMs'] ?? 45.0);
        $latencyRatio = self::clamp($latencyMs / 800.0, 0.0, 1.0);

        $errRate = isset($signals['errorRate']) ? (float)$signals['errorRate'] : (float)($state['emaErrorRate'] ?? 0.0);
        $errRatio = self::clamp($errRate / 0.25, 0.0, 1.0);

        $queueDepth = isset($signals['queueDepth']) ? (float)$signals['queueDepth'] : (float)($state['emaQueueDepth'] ?? 0.0);
        $queueRatio = self::clamp($queueDepth / 64.0, 0.0, 1.0);

        // Weighted multi-signal load score.
        $score = (0.20 * $memRatio)
            + (0.12 * $cpuRatio)
            + (0.20 * $dbRatio)
            + (0.20 * $latencyRatio)
            + (0.14 * $errRatio)
            + (0.08 * $queueRatio)
            + (0.06 * $activeSlotRatio);

        return round(self::clamp($score, 0.0, 1.0), 4);
    }

    /**
     * Core PI step: updates integral with anti-windup, applies hysteresis & cooldown,
     * and adjusts concurrency & cache TTL within safe bounds.
     */
    public static function step(array $state, array $signals = [], ?float $now = null): array
    {
        $now ??= microtime(true);
        $state = self::sanitizeState($state);
        $policy = $state['activePolicy'];

        $load = self::measureLoad($state, $signals);
        $error = self::TARGET_LOAD - $load;
        $dt = $state['lastEvalAt'] > 0 ? self::clamp($now - $state['lastEvalAt'], 0.1, 30.0) : 1.0;

        $state['lastEvalAt'] = $now;
        $state['lastLoadScore'] = $load;
        $state['lastError'] = round($error, 4);

        $emergency = ($load >= self::EMERGENCY_LOAD) || ($state['emaErrorRate'] >= self::EMERGENCY_ERROR_RATE);

        // Hysteresis deadband prevents limit flapping under minor noise.
        if (!$emergency && abs($error) < self::HYSTERESIS_BAND) {
            $state['lastControl'] = round($policy['ki'] * $state['integral'], 4);
            return $state;
        }

        // Anti-windup: only integrate when output is not saturated in the same direction.
        $atUpper = ($policy['readLimit'] >= self::MAX_READ_LIMIT && $error > 0);
        $atLower = ($policy['readLimit'] <= self::MIN_READ_LIMIT && $error < 0);
        if (!$atUpper && !$atLower) {
            $state['integral'] = self::clamp($state['integral'] + ($error * $dt), -self::INTEGRAL_MAX, self::INTEGRAL_MAX);
        } elseif ($emergency) {
            // Fast decay on emergency overload so recovery stays responsive.
            $state['integral'] = min($state['integral'], 0.0);
        }

        $u = ($policy['kp'] * $error) + ($policy['ki'] * $state['integral']);
        $state['lastControl'] = round($u, 4);

        $cooldownOk = ($now - $state['lastAdjustAt']) >= self::COOLDOWN_SEC;
        if (!$emergency && !$cooldownOk) {
            return $state;
        }

        $state['lastAdjustAt'] = $now;
        $prevRead = (int)$policy['readLimit'];
        $prevBg = (int)$policy['bgLimit'];

        if ($emergency) {
            $newRead = max(self::MIN_READ_LIMIT, (int)floor($prevRead * 0.6));
            $newBg = self::MIN_BG_LIMIT;
            $newCacheTtl = min(self::MAX_CACHE_TTL, max(30, $policy['cacheTtlSec'] + 15));
            $state['mode'] = 'emergency';
        } else {
            // Proportional-integral scaling step capped per interval for stability.
            $readDelta = (int)round(self::clamp($u * 12.0, -16.0, 12.0));
            $newRead = (int)self::clamp((float)($prevRead + $readDelta), self::MIN_READ_LIMIT, self::MAX_READ_LIMIT);

            $bgDelta = (int)round(self::clamp($u * 3.0, -4.0, 2.0));
            $newBg = (int)self::clamp((float)($prevBg + $bgDelta), self::MIN_BG_LIMIT, self::MAX_BG_LIMIT);

            $cacheDelta = $u < -0.08 ? 5 : ($u > 0.12 ? -3 : 0);
            $newCacheTtl = (int)self::clamp((float)($policy['cacheTtlSec'] + $cacheDelta), self::MIN_CACHE_TTL, self::MAX_CACHE_TTL);

            $state['mode'] = $load >= 0.80 ? 'backpressure' : ($load >= 0.70 ? 'throttled' : 'normal');
        }

        $policy['readLimit'] = $newRead;
        $policy['bgLimit'] = $newBg;
        $policy['cacheTtlSec'] = $newCacheTtl;
        $policy['validated'] = false;
        $state['activePolicy'] = $policy;

        $state['history'][] = [
            'at' => (int)round($now),
            'load' => $load,
            'error' => round($error, 4),
            'u' => round($u, 4),
            'readLimit' => $newRead,
            'bgLimit' => $newBg,
            'cacheTtlSec' => $newCacheTtl,
            'mode' => $state['mode'],
        ];
        if (count($state['history']) > 20) {
            $state['history'] = array_slice($state['history'], -20);
        }

        return $state;
    }

    /**
     * Records one completed request outcome (aggregate stats only) and runs
     * validation / promotion / automatic rollback when a window fills.
     */
    public static function recordOutcome(string $dir, float $ms, int $status, array $extra = []): void
    {
        if ($dir === '') return;
        $isErr = ($status >= 500 || $status === 429 || $status === 503);
        // Fast path: sample 1 in 4 fast healthy requests to cut disk I/O by ~75%.
        if (!$isErr && $ms < 180.0 && random_int(1, 4) !== 1) return;
        $path = self::statePath($dir);
        $fp = @fopen($path, 'c+');
        if (!$fp) return;
        if (!@flock($fp, LOCK_EX | LOCK_NB)) {
            fclose($fp);
            return; // Non-blocking: never stall a request waiting on telemetry.
        }
        try {
            $raw = stream_get_contents($fp);
            $decoded = (is_string($raw) && $raw !== '') ? json_decode($raw, true) : null;
            $state = (is_array($decoded) && ($decoded['schemaVersion'] ?? 0) === self::VERSION)
                ? self::sanitizeState($decoded)
                : self::defaultState();

            $isErr = ($status >= 500 || $status === 429 || $status === 503);
            $ms = self::clamp($ms, 0.1, 120000.0);

            $state['emaMs'] = round(0.85 * $state['emaMs'] + 0.15 * $ms, 3);
            $state['emaErrorRate'] = round(0.85 * $state['emaErrorRate'] + 0.15 * ($isErr ? 1.0 : 0.0), 4);
            if (isset($extra['dbThreads']) && is_numeric($extra['dbThreads'])) {
                $state['emaDbThreads'] = round(0.8 * $state['emaDbThreads'] + 0.2 * max(0.0, (float)$extra['dbThreads']), 3);
            }
            if (isset($extra['queueDepth']) && is_numeric($extra['queueDepth'])) {
                $state['emaQueueDepth'] = round(0.8 * $state['emaQueueDepth'] + 0.2 * max(0.0, (float)$extra['queueDepth']), 3);
            }

            $state['windowSamples']++;
            $state['windowMsSum'] += $ms;
            if ($isErr) {
                $state['windowErrors']++;
                $state['consecutiveFailures']++;
            } else {
                $state['consecutiveFailures'] = 0;
            }

            // Re-run PI step periodically or immediately on error burst.
            if ($state['windowSamples'] % 8 === 0 || $isErr) {
                $state = self::step($state, $extra);
            }

            // Validate / promote / rollback every 16 completed requests.
            if ($state['windowSamples'] >= 16) {
                $avgMs = $state['windowMsSum'] / max(1, $state['windowSamples']);
                $errRate = $state['windowErrors'] / max(1, $state['windowSamples']);
                $stable = $state['stablePolicy'];
                $active = $state['activePolicy'];

                $degraded = (
                    ($stable['samples'] >= 16 && $avgMs > max(120.0, $stable['avgMs'] * 1.35))
                    || ($errRate > max(0.10, $stable['errorRate'] + 0.08))
                );

                if ($degraded && !$active['validated']) {
                    // Automatic rollback to last known stable policy.
                    $state['activePolicy'] = $stable;
                    $state['integral'] *= 0.5;
                    $state['rollbacks']++;
                    $state['mode'] = 'backpressure';
                } elseif (!$degraded && $errRate <= ($stable['errorRate'] + 0.02)) {
                    // Promote validated policy.
                    $active['version'] = max(1, (int)$stable['version']) + 1;
                    $active['validated'] = true;
                    $active['avgMs'] = round($avgMs, 2);
                    $active['errorRate'] = round($errRate, 4);
                    $active['samples'] = $state['windowSamples'];
                    $state['stablePolicy'] = $active;
                    $state['activePolicy'] = $active;
                    $state['promotions']++;
                }

                $state['windowSamples'] = 0;
                $state['windowErrors'] = 0;
                $state['windowMsSum'] = 0.0;
            }

            $encoded = json_encode($state, JSON_UNESCAPED_SLASHES);
            if ($encoded !== false) {
                ftruncate($fp, 0);
                rewind($fp);
                fwrite($fp, $encoded);
                self::$stateCache[$dir] = $state;
            }
        } catch (Throwable) {
            // Never disrupt the primary request.
        } finally {
            @flock($fp, LOCK_UN);
            fclose($fp);
        }
    }

    /**
     * Lightweight read-only decision helper (zero DB queries, safe fallback).
     */
    public static function decide(string $dir, string $action, array $request = []): array
    {
        $category = self::classify($action, $request);
        try {
            $state = self::loadState($dir);
            $policy = $state['activePolicy'];
            $mode = $state['mode'];
        } catch (Throwable) {
            $state = self::defaultState();
            $policy = $state['activePolicy'];
            $mode = 'fallback';
        }

        $decision = 'allow';
        if ($category === 'critical') {
            // Critical financial operations always pass to ACID transaction + idempotency + locking.
            $decision = 'allow';
        } elseif ($category === 'background') {
            if ($mode === 'emergency') {
                $decision = 'backpressure';
            } elseif ($mode === 'backpressure') {
                $decision = 'queue_recommended';
            }
        } elseif ($category === 'read') {
            if ($mode === 'emergency') {
                $decision = 'allow_cached_hint';
            }
        }

        $recommendation = null;
        if ($mode === 'emergency') {
            $recommendation = 'High server load detected. Add read replicas, increase PHP-FPM/MySQL capacity, or reduce background workers. (Diagnostics only — no automatic cloud scaling performed.)';
        } elseif ($mode === 'backpressure') {
            $recommendation = 'Sustained load above target. Consider raising MySQL connection pool or offloading heavy reports to off-peak hours. (Diagnostics only.)';
        }

        return [
            'mode' => $mode,
            'category' => $category,
            'decision' => $decision,
            'readLimit' => (int)$policy['readLimit'],
            'bgLimit' => (int)$policy['bgLimit'],
            'cacheTtlSec' => (int)$policy['cacheTtlSec'],
            'policyVersion' => (int)$policy['version'],
            'loadScore' => (float)$state['lastLoadScore'],
            'error' => (float)$state['lastError'],
            'integral' => (float)$state['integral'],
            'controlSignal' => (float)$state['lastControl'],
            'scalingRecommendation' => $recommendation,
        ];
    }

    /**
     * Persist validated controller memory to MySQL so learning survives restarts.
     */
    public static function saveToDb(PDO $pdo, string $financialYear, string $dir): bool
    {
        try {
            $state = self::loadState($dir);
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS billcraft_mcp_controller_memory (
                    financial_year VARCHAR(16) NOT NULL PRIMARY KEY,
                    policy_version INT UNSIGNED NOT NULL DEFAULT 1,
                    memory_json MEDIUMTEXT NOT NULL,
                    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );
            $json = json_encode($state, JSON_UNESCAPED_SLASHES);
            if ($json === false) return false;
            $stmt = $pdo->prepare(
                "INSERT INTO billcraft_mcp_controller_memory (financial_year, policy_version, memory_json)
                 VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE policy_version = VALUES(policy_version), memory_json = VALUES(memory_json)"
            );
            $stmt->execute([$financialYear, (int)$state['stablePolicy']['version'], $json]);
            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Hydrate validated controller memory from MySQL after a server restart.
     */
    public static function loadFromDb(PDO $pdo, string $financialYear, string $dir): ?array
    {
        try {
            $stmt = $pdo->prepare(
                "SELECT memory_json FROM billcraft_mcp_controller_memory WHERE financial_year = ? LIMIT 1"
            );
            $stmt->execute([$financialYear]);
            $raw = $stmt->fetchColumn();
            if (!is_string($raw) || $raw === '') return null;
            $decoded = json_decode($raw, true);
            if (!is_array($decoded) || ($decoded['schemaVersion'] ?? 0) !== self::VERSION) return null;
            $state = self::sanitizeState($decoded);
            if ($dir !== '') {
                @file_put_contents(self::statePath($dir), json_encode($state, JSON_UNESCAPED_SLASHES), LOCK_EX);
            }
            return $state;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Publish validated controller memory to the central Admin DB so all users share it.
     */
    public static function publishToAdminDb(PDO $adminDb, string $dir, string $sourceRevision = ''): ?array
    {
        try {
            require_once __DIR__ . '/GlobalAiRegistry.php';
            $state = self::loadState($dir);
            $metrics = [
                'emaMs' => $state['emaMs'],
                'emaErrorRate' => $state['emaErrorRate'],
                'promotions' => $state['promotions'],
                'rollbacks' => $state['rollbacks'],
                'mode' => $state['mode'],
            ];
            return GlobalAiRegistry::publish($adminDb, 'pi_controller', $state, $metrics, true, $sourceRevision);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Hydrate validated controller memory from the central Admin DB (shared across users).
     */
    public static function loadFromAdminDb(PDO $adminDb, string $dir): ?array
    {
        try {
            require_once __DIR__ . '/GlobalAiRegistry.php';
            $entry = GlobalAiRegistry::loadActive($adminDb, 'pi_controller');
            if (!$entry || !is_array($entry['payload'] ?? null)) return null;
            $state = self::sanitizeState($entry['payload']);
            if ($dir !== '') {
                @file_put_contents(self::statePath($dir), json_encode($state, JSON_UNESCAPED_SLASHES), LOCK_EX);
            }
            return $state;
        } catch (Throwable) {
            return null;
        }
    }

    public static function diagnostics(string $dir): array
    {
        $state = self::loadState($dir);
        return [
            'version' => self::VERSION,
            'mode' => $state['mode'],
            'targetLoad' => self::TARGET_LOAD,
            'lastLoadScore' => $state['lastLoadScore'],
            'lastError' => $state['lastError'],
            'integral' => $state['integral'],
            'lastControl' => $state['lastControl'],
            'emaMs' => $state['emaMs'],
            'emaErrorRate' => $state['emaErrorRate'],
            'emaDbThreads' => $state['emaDbThreads'],
            'promotions' => $state['promotions'],
            'rollbacks' => $state['rollbacks'],
            'activePolicy' => $state['activePolicy'],
            'stablePolicy' => $state['stablePolicy'],
            'recentHistory' => array_slice($state['history'], -10),
        ];
    }
}
