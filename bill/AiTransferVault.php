<?php
declare(strict_types=1);
/* Copyright (c) 2026 BillCraft Pro. All Rights Reserved. Proprietary License: Personal device use only; publishing, redistribution, or selling is prohibited (see ../LICENSE.txt). */

if (!defined('BILLCRAFT_INTERNAL') && PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

final class AiTransferVault
{
    public const PLAIN_MAGIC = "BCAI-PLAIN-2\n";
    public const SEED_ARCHIVE = __DIR__ . '/training/pretrained-all-ai.bcai';

    /**
     * Locate pretrained-all-ai.bcai cleanly across primary and common deployment paths.
     */
    public static function seedPath(): string
    {
        $candidates = [];
        $env = getenv('BILLCRAFT_SEED_ARCHIVE');
        if (is_string($env) && trim($env) !== '') {
            $candidates[] = trim($env);
        }
        $candidates[] = self::SEED_ARCHIVE;
        $candidates[] = __DIR__ . '/Training/pretrained-all-ai.bcai';
        $candidates[] = dirname(__DIR__) . '/pretrained-all-ai.bcai';
        $candidates[] = dirname(__DIR__) . '/backup/pretrained-all-ai.bcai';
        $candidates[] = dirname(__DIR__) . '/bill-backup/pretrained-all-ai.bcai';
        if (!empty($_SERVER['DOCUMENT_ROOT']) && is_string($_SERVER['DOCUMENT_ROOT'])) {
            $docRoot = rtrim($_SERVER['DOCUMENT_ROOT'], "/\\");
            $candidates[] = $docRoot . '/bill/training/pretrained-all-ai.bcai';
            $candidates[] = $docRoot . '/pretrained-all-ai.bcai';
        }
        foreach ($candidates as $path) {
            clearstatcache(true, $path);
            if (!is_file($path)) {
                continue;
            }
            $sz = @filesize($path);
            if (is_int($sz) && $sz > 0) {
                $real = @realpath($path);
                return $real !== false ? $real : $path;
            }
            // Fallback for virtual filesystems where filesize() may return false
            if ($sz === false) {
                $fp = @fopen($path, 'rb');
                if ($fp) {
                    $magic = fread($fp, strlen(self::PLAIN_MAGIC));
                    fclose($fp);
                    if ($magic === self::PLAIN_MAGIC) {
                        $real = @realpath($path);
                        return $real !== false ? $real : $path;
                    }
                }
            }
        }
        return self::SEED_ARCHIVE;
    }

    public static function hasSeedFile(): bool
    {
        $path = self::seedPath();
        clearstatcache(true, $path);
        if (!is_file($path)) {
            return false;
        }
        $sz = @filesize($path);
        if (is_int($sz)) {
            return $sz > 0;
        }
        $fp = @fopen($path, 'rb');
        if (!$fp) {
            return false;
        }
        $magic = fread($fp, strlen(self::PLAIN_MAGIC));
        fclose($fp);
        return $magic === self::PLAIN_MAGIC;
    }

    public static function aiTables(): array
    {
        self::loadDependencies();
        return ['billcraft_micro_ai_memory', 'billcraft_micro_ai_events', 'billcraft_ai_preferences', ...LiveMind::TABLES];
    }

    public static function sanitizeArchiveForSeed(array $archive): array
    {
        $seed = $archive['snapshot'];
        unset($archive['tables']['billcraft_micro_ai_events'], $archive['tables']['billcraft_ai_preferences']);
        $globalRows = [];
        foreach ($archive['tables']['billcraft_micro_ai_memory'] as $row) {
            if (($row['scope_key'] ?? '') !== 'global') {
                continue;
            }
            $m = json_decode((string)$row['memory_json'], true, 512, JSON_THROW_ON_ERROR);
            unset($m['enteredDatabase'], $m['lastTotalRecords'], $m['countCache'], $m['mindMac'],
                $m['accounting'], $m['liveChanges'], $m['quarantine']);
            $m['learningLog'] = [['at' => gmdate('Y-m-d H:i:s'), 'note' => 'Pretrained BillCraft AI seed loaded cleanly']];
            $m['pretrained'] = true;
            if(!is_array($m['brain']??null)||($m['brain']['epochs']??0)<($seed['brain']['epochs']??0))
                $m['brain'] = $seed['brain'];
            foreach (['collections', 'apiActions', 'apiTransitions'] as $k) {
                $m[$k] = ($m[$k] ?? []) + ($seed[$k] ?? []);
            }
            $mind = is_array($m['mind'] ?? null) ? $m['mind'] : [];
            if (!isset($mind['active'])) {
                $mind += $seed['mind'];
                foreach (['cases', 'graph'] as $k) {
                    $mind[$k] = ($mind[$k] ?? []) + ($seed['mind'][$k] ?? []);
                }
                if (empty($mind['metrics']['samples'])) {
                    $mind['metrics'] = $seed['mind']['metrics'];
                }
                $mind['serial'] = max((int)($mind['serial'] ?? 0), (int)($seed['mind']['serial'] ?? 0));
            }
            $m['mind'] = $mind;
            $row['memory_json'] = json_encode($m, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $globalRows[] = $row;
            break;
        }
        if (!$globalRows) {
            throw new RuntimeException('Missing global scope in billcraft_micro_ai_memory.');
        }
        $archive['tables']['billcraft_micro_ai_memory'] = $globalRows;
        $archive['seed'] = true;
        $archive['trainedTables'] = array_keys($archive['tables']);
        return $archive;
    }

    public static function readAndVerifyArchive(string $filePath, ?callable $onProgress = null): array
    {
        if (!is_file($filePath)) {
            throw new InvalidArgumentException('Uploaded AI backup archive could not be found.');
        }
        $fp = fopen($filePath, 'rb');
        if ($fp === false) {
            throw new RuntimeException('Could not open uploaded AI backup archive.');
        }
        $report = static function (int $pct, string $stage) use ($onProgress): void {
            if ($onProgress !== null) {
                $onProgress($pct, $stage);
            }
        };
        try {
            $magicLen = strlen(self::PLAIN_MAGIC);
            $head = fread($fp, $magicLen);
            if (!is_string($head) || $head === '') {
                throw new InvalidArgumentException('Uploaded AI backup file is empty.');
            }
            if ($head === self::PLAIN_MAGIC) {
                $report(76, 'Reading AI backup header...');
                $archive = json_decode(self::readPlainFrame($fp), true, 512, JSON_THROW_ON_ERROR);
                $fmt = (int)($archive['format'] ?? 0);
                if (!is_array($archive) || !in_array($fmt, [1, 2], true) || !is_array($archive['tables'] ?? null)
                    || !is_array($archive['security'] ?? null) || !is_array($archive['snapshot'] ?? null)) {
                    throw new InvalidArgumentException('Unsupported or incomplete AI backup archive format.');
                }
                $assetsCount = 0;
                $totalAssets = 0;
                while (($header = self::readPlainFrame($fp)) !== 'END') {
                    $meta = json_decode($header, true, 8, JSON_THROW_ON_ERROR);
                    if (!is_array($meta) || count($meta) < 3) {
                        throw new InvalidArgumentException('Invalid asset metadata frame in AI backup.');
                    }
                    $name = $meta[0] ?? null;
                    $size = $meta[1] ?? null;
                    $digest = $meta[2] ?? null;
                    $compTotal = isset($meta[3]) && is_int($meta[3]) ? $meta[3] : null;
                    $compDigest = isset($meta[4]) && is_string($meta[4]) ? $meta[4] : null;
                    if (isset($meta[5]) && is_int($meta[5]) && $meta[5] > 0) {
                        $totalAssets = $meta[5];
                    }
                    if (!is_string($name) || !is_int($size) || !is_string($digest)
                        || preg_match('~^(bill|tools)/[a-zA-Z0-9_./-]+$~D', $name) !== 1 || str_contains($name, '..') || $size < 0) {
                        throw new InvalidArgumentException('Invalid asset header inside AI backup.');
                    }
                    if ($compTotal !== null && $compDigest !== null) {
                        $hash = hash_init('sha256');
                        $remaining = $compTotal;
                        while ($remaining > 0) {
                            $part = self::readRawFrame($fp);
                            $remaining -= strlen($part);
                            hash_update($hash, $part);
                        }
                        if ($remaining !== 0 || !hash_equals($compDigest, hash_final($hash))) {
                            throw new InvalidArgumentException('Corrupted AI backup asset payload: ' . $name);
                        }
                    } else {
                        $hash = hash_init('sha256');
                        $remaining = $size;
                        while ($remaining > 0) {
                            $part = self::readPlainFrame($fp);
                            $remaining -= strlen($part);
                            hash_update($hash, $part);
                        }
                        if ($remaining !== 0 || !hash_equals($digest, hash_final($hash))) {
                            throw new InvalidArgumentException('Corrupted AI backup asset payload: ' . $name);
                        }
                    }
                    ++$assetsCount;
                    $pct = $totalAssets > 0 ? (int)min(90, 76 + round(($assetsCount / $totalAssets) * 14)) : 84;
                    $report($pct, "Verified {$assetsCount}" . ($totalAssets > 0 ? "/{$totalAssets}" : '') . ' AI assets...');
                }
                if (fread($fp, 1) !== '') {
                    throw new InvalidArgumentException('Unexpected trailing data after end of AI backup archive.');
                }
                return [
                    'archive' => $archive,
                    'assetsVerified' => $assetsCount,
                    'tableRows' => array_sum(array_map('count', $archive['tables'])),
                ];
            }

            if ($head[0] === '{' || ltrim($head)[0] === '{') {
                $report(85, 'Reading JSON AI backup...');
                rewind($fp);
                $raw = stream_get_contents($fp);
                $archive = json_decode((string)$raw, true, 512, JSON_THROW_ON_ERROR);
                $fmt = (int)($archive['format'] ?? 0);
                if (!is_array($archive) || !in_array($fmt, [1, 2], true) || !is_array($archive['tables'] ?? null)
                    || !is_array($archive['security'] ?? null) || !is_array($archive['snapshot'] ?? null)) {
                    throw new InvalidArgumentException('Incomplete or unsupported AI backup file structure.');
                }
                return [
                    'archive' => $archive,
                    'assetsVerified' => 0,
                    'tableRows' => array_sum(array_map('count', $archive['tables'])),
                ];
            }

            throw new InvalidArgumentException('This .bcai file is key-encrypted or unsupported. Export an unencrypted ~20 MB backup without keys from Export Server AI (.bcai).');
        } finally {
            fclose($fp);
        }
    }

    public static function writeRawFrame($fp, string $payload): void
    {
        $frame = pack('N', strlen($payload)) . $payload;
        if (fwrite($fp, $frame) !== strlen($frame)) {
            throw new RuntimeException('Incomplete write while building AI backup archive.');
        }
    }

    public static function writePlainFrame($fp, string $plain): void
    {
        $compressed = gzdeflate($plain, 5);
        if ($compressed === false) {
            throw new RuntimeException('Archive frame compression failed.');
        }
        self::writeRawFrame($fp, $compressed);
    }

    public static function readRawFrame($fp): string
    {
        $header = fread($fp, 4);
        if (!is_string($header) || strlen($header) !== 4) {
            throw new InvalidArgumentException('Truncated AI backup archive.');
        }
        $len = unpack('N', $header)[1];
        if (!is_int($len) || $len <= 0 || $len >= 67108864) {
            throw new InvalidArgumentException('Invalid AI backup frame length.');
        }
        $payload = '';
        $remaining = $len;
        while ($remaining > 0) {
            $chunk = fread($fp, $remaining);
            if (!is_string($chunk) || $chunk === '') {
                break;
            }
            $payload .= $chunk;
            $remaining -= strlen($chunk);
        }
        if (strlen($payload) !== $len) {
            throw new InvalidArgumentException('Truncated AI backup frame payload.');
        }
        return $payload;
    }

    public static function readPlainFrame($fp): string
    {
        $inflated = gzinflate(self::readRawFrame($fp), 134217728);
        if ($inflated === false) {
            throw new InvalidArgumentException('Corrupted AI backup frame data.');
        }
        return $inflated;
    }


    private static function loadDependencies(): void
    {
        require_once __DIR__ . '/SecurityMind.php';
        require_once __DIR__ . '/micro_ai_api.php';
        require_once __DIR__ . '/AiPreferences.php';
    }
}
