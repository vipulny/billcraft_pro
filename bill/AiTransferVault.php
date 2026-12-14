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

    public static function captureArchive(PDO $companyDb, PDO $portalDb, array $scope): array
    {
        self::loadDependencies();
        DefenceStore::ensureForAuthenticatedRestore();
        bcMicroAiEnsureSchema($companyDb);
        LiveMind::schema($companyDb);
        $companyDb->exec(AiPreferences::SCHEMA);
        SecurityLearning::schema($portalDb);
        SecurityLearning::ensureAutoProvisioned($portalDb);

        $companyDb->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $companyDb->beginTransaction();
        try {
            $tables = [];
            foreach (self::aiTables() as $name) {
                try {
                    $tables[$name] = $companyDb->query("SELECT * FROM `$name`")->fetchAll(PDO::FETCH_ASSOC);
                } catch (PDOException $e) {
                    if (($e->errorInfo[1] ?? 0) !== 1146) {
                        throw $e;
                    }
                }
            }
            if (empty($tables['billcraft_micro_ai_memory'])) {
                throw new RuntimeException('No workspace AI memory is initialized yet. Open AI Assistant once before exporting.');
            }
            foreach ($tables['billcraft_micro_ai_memory'] as $row) {
                $mem = json_decode((string)$row['memory_json'], true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($mem)) {
                    throw new RuntimeException('Corrupted AI memory record in database.');
                }
                if (isset($mem['mind']['active']) && !DigitalMind::valid($mem['mind']['active'])) {
                    throw new RuntimeException('Invalid Digital AI weights in workspace memory.');
                }
            }
            $companyDb->commit();
        } catch (Throwable $e) {
            if ($companyDb->inTransaction()) {
                $companyDb->rollBack();
            }
            throw $e;
        }

        $portalDb->beginTransaction();
        try {
            $security = SecurityLearning::portableMind($portalDb, null, true, false);
            $portalDb->commit();
        } catch (Throwable $e) {
            if ($portalDb->inTransaction()) {
                $portalDb->rollBack();
            }
            throw $e;
        }

        require_once __DIR__.'/TrainingBundle.php';
        $snapshot=TrainingBundle::snapshot();

        return [
            'format' => 2,
            'plain' => true,
            'created' => gmdate('c'),
            'tables' => $tables,
            'security' => $security,
            'snapshot' => $snapshot,
        ];
    }

    public static function exportPlainArchiveToTempFile(PDO $companyDb, PDO $portalDb, array $scope): array
    {
        $archive = self::captureArchive($companyDb, $portalDb, $scope);
        return self::writePlainArchiveBundleToTemp($archive);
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

    public static function buildSeedArchiveFile(PDO $companyDb, PDO $portalDb, array $scope, string $destPath = self::SEED_ARCHIVE): array
    {
        $rawArchive = self::captureArchive($companyDb, $portalDb, $scope);
        $archive = self::sanitizeArchiveForSeed($rawArchive);
        $bundle = self::writePlainArchiveBundleToTemp($archive);
        $dir = dirname($destPath);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $tmpDest = $destPath . '.tmp.' . bin2hex(random_bytes(4));
        if (!@rename($bundle['path'], $tmpDest)) {
            if (!@copy($bundle['path'], $tmpDest)) {
                @unlink($bundle['path']);
                throw new RuntimeException('Failed writing seed archive to ' . $destPath);
            }
            @unlink($bundle['path']);
        }
        if (!@rename($tmpDest, $destPath)) {
            @unlink($tmpDest);
            throw new RuntimeException('Failed finalizing seed archive ' . $destPath);
        }
        return [
            'path' => $destPath,
            'size' => $bundle['size'],
            'assetsCount' => $bundle['assetsCount'],
            'tableRows' => $bundle['tableRows'],
        ];
    }

    private static function writePlainArchiveBundleToTemp(array $archive): array
    {
        $tmpPath = tempnam(sys_get_temp_dir(), 'bcai-plain-');
        if ($tmpPath === false) {
            throw new RuntimeException('Could not allocate temporary file for AI export.');
        }
        $fp = fopen($tmpPath, 'wb');
        if ($fp === false) {
            @unlink($tmpPath);
            throw new RuntimeException('Could not open temporary export stream.');
        }
        $assetsCount = 0;
        try {
            if (fwrite($fp, self::PLAIN_MAGIC) !== strlen(self::PLAIN_MAGIC)) {
                throw new RuntimeException('Failed writing AI backup header.');
            }
            self::writePlainFrame($fp, json_encode($archive, JSON_THROW_ON_ERROR));
            require_once __DIR__.'/TrainingBundle.php';
            $assetsCount=TrainingBundle::copyAssets($fp);
            self::writePlainFrame($fp, 'END');
            fflush($fp);
        } catch (Throwable $e) {
            fclose($fp);
            @unlink($tmpPath);
            throw $e;
        }
        fclose($fp);
        clearstatcache(true, $tmpPath);
        return [
            'path' => $tmpPath,
            'size' => (int)filesize($tmpPath),
            'assetsCount' => $assetsCount,
            'tableRows' => array_sum(array_map('count', $archive['tables'])),
            'securityAnchors' => count($archive['security']['learning_state']['current']['anchors'] ?? []),
            'securityEdges' => count($archive['security']['knowledge']['application']['graph'] ?? []),
        ];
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

    public static function restoreArchiveToDatabase(PDO $companyDb, PDO $portalDb, array $archive, array $scope, bool $replaceExisting, ?callable $onProgress = null, ?string $targetFinancialYear = null): array
    {
        self::loadDependencies();
        DefenceStore::ensureForAuthenticatedRestore();
        if ($onProgress !== null) {
            $onProgress(92, 'Preparing database schema & Security AI...');
        }
        bcMicroAiEnsureSchema($companyDb);
        LiveMind::schema($companyDb);
        $companyDb->exec(AiPreferences::SCHEMA);
        SecurityLearning::schema($portalDb);
        SecurityLearning::ensureAutoProvisioned($portalDb);

        $tables = $archive['tables'] ?? null;
        $seed = $archive['snapshot'] ?? null;
        $security = $archive['security'] ?? null;
        if (!is_array($tables) || !is_array($seed) || !is_array($security) || empty($tables['billcraft_micro_ai_memory'])) {
            throw new InvalidArgumentException('Backup file does not contain restorable AI memory and security data.');
        }

        if ($targetFinancialYear !== null && $targetFinancialYear !== '') {
            $tables = self::remapMissingFinancialYear($tables, $targetFinancialYear);
        }
        if (!empty($tables['billcraft_ai_preferences']) && is_array($tables['billcraft_ai_preferences'])) {
            foreach ($tables['billcraft_ai_preferences'] as &$prefRow) {
                if (($prefRow['account_kind'] ?? '') === 'billcraft_account') {
                    $prefRow['account_id'] = 1;
                }
            }
            unset($prefRow);
        }

        if (($security['learning_state']['current']['version'] ?? null) !== SecurityNetwork::VERSION) {
            throw new InvalidArgumentException('Security AI model version mismatch.');
        }
        foreach (['champion', 'shadow'] as $netId) {
            if (!SecurityNetwork::valid($security['neural_weights'][$netId] ?? null)) {
                throw new InvalidArgumentException('Invalid Security AI neural weights in backup.');
            }
        }

        foreach ($tables['billcraft_micro_ai_memory'] as &$row) {
            $fy = (string)($row['financial_year'] ?? '');
            $m = json_decode((string)$row['memory_json'], true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($m)) {
                throw new InvalidArgumentException('Invalid workspace memory JSON inside backup.');
            }
            $mind = is_array($m['mind'] ?? null) ? $m['mind'] : [];
            if (($mind['version'] ?? DigitalMind::VERSION) !== DigitalMind::VERSION) {
                throw new InvalidArgumentException('Digital AI model version mismatch.');
            }
            if (!isset($mind['active']) && ($row['scope_key'] ?? '') === 'global') {
                if (($seed['mind']['version'] ?? null) !== DigitalMind::VERSION) {
                    throw new InvalidArgumentException('Incompatible MCP snapshot version.');
                }
                $mind += $seed['mind'];
                foreach (['cases', 'graph'] as $k) {
                    $mind[$k] = ($mind[$k] ?? []) + ($seed['mind'][$k] ?? []);
                }
                if (empty($mind['metrics']['samples'])) {
                    $mind['metrics'] = $seed['mind']['metrics'];
                }
                $mind['serial'] = max((int)($mind['serial'] ?? 0), (int)($seed['mind']['serial'] ?? 0));
            }
            if (isset($mind['active']) && !DigitalMind::valid($mind['active'])) {
                throw new InvalidArgumentException('Invalid Digital AI weights in backup.');
            }
            if (($row['scope_key'] ?? '') === 'global') {
                $m['brain'] ??= $seed['brain'];
                foreach (['collections', 'apiActions', 'apiTransitions'] as $k) {
                    $m[$k] = ($m[$k] ?? []) + ($seed[$k] ?? []);
                }
            }
            unset($m['countCache']);
            if ($mind) {
                $mind['sourceRevision'] = MindKnowledge::revision();
                $m['mind'] = $mind;
                $m['mindMac'] = DefenceStore::checkpoint($mind, $fy, $scope);
            }
            $row['memory_json'] = json_encode($m, JSON_THROW_ON_ERROR);
        }
        unset($row);

        $restoredRows = 0;
        $restoredTables = 0;
        $sameConnection = ($companyDb === $portalDb);

        $companyDb->beginTransaction();
        if (!$sameConnection) {
            $portalDb->beginTransaction();
        }
        try {
            foreach (self::aiTables() as $table) {
                if (empty($tables[$table]) || !is_array($tables[$table])) {
                    continue;
                }
                $hasData = (bool)$companyDb->query("SELECT 1 FROM `$table` LIMIT 1 FOR UPDATE")->fetchColumn();
                if ($hasData && !$replaceExisting) {
                    throw new RuntimeException('TARGET_HAS_DATA:' . $table);
                }
                if ($hasData) {
                    $companyDb->exec("DELETE FROM `$table`");
                }
                $columns = array_keys($tables[$table][0]);
                $allowed = $companyDb->query("SHOW COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_COLUMN);
                if (array_diff($columns, $allowed)) {
                    throw new InvalidArgumentException("Incompatible schema columns for table `$table`.");
                }
                $sql = "INSERT INTO `$table` (`" . implode('`,`', $columns) . '`) VALUES (' . implode(',', array_fill(0, count($columns), '?')) . ')';
                $insert = $companyDb->prepare($sql);
                foreach ($tables[$table] as $row) {
                    if (!is_array($row) || array_keys($row) !== $columns) {
                        throw new InvalidArgumentException("Inconsistent row structure in table `$table`.");
                    }
                    $insert->execute(array_values($row));
                }
                $count = (int)$companyDb->query("SELECT COUNT(*) FROM `$table`")->fetchColumn();
                if ($count !== count($tables[$table])) {
                    throw new RuntimeException("Restored row count mismatch for table `$table`.");
                }
                $restoredRows += $count;
                ++$restoredTables;
            }
            if ($onProgress !== null) {
                $onProgress(95, 'Restoring Security AI neural weights...');
            }

            foreach ($companyDb->query('SELECT financial_year, memory_json FROM billcraft_micro_ai_memory')->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $mem = json_decode((string)$row['memory_json'], true, 512, JSON_THROW_ON_ERROR);
                if (isset($mem['mind']) && is_array($mem['mind'])) {
                    $expected = DefenceStore::checkpoint($mem['mind'], (string)$row['financial_year'], $scope);
                    if (!hash_equals($expected, (string)($mem['mindMac'] ?? ''))) {
                        throw new RuntimeException('Restored AI checkpoint verification failed.');
                    }
                }
            }

            $restoredSecurity = SecurityLearning::portableMind($portalDb, $security, true, $replaceExisting);
            if ($onProgress !== null) {
                $onProgress(99, 'Committing restored AI state...');
            }

            if (!$sameConnection && $portalDb->inTransaction()) {
                $portalDb->commit();
            }
            if ($companyDb->inTransaction()) {
                $companyDb->commit();
            }
        } catch (Throwable $e) {
            if (!$sameConnection && $portalDb->inTransaction()) {
                $portalDb->rollBack();
            }
            if ($companyDb->inTransaction()) {
                $companyDb->rollBack();
            }
            throw $e;
        }

        return [
            'restoredTables' => $restoredTables,
            'restoredRows' => $restoredRows,
            'memoryScopes' => count($tables['billcraft_micro_ai_memory']),
            'securitySamples' => (int)($restoredSecurity['learning_state']['current']['samples'] ?? 0),
            'securitySteps' => (int)($restoredSecurity['learning_state']['current']['steps'] ?? 0),
            'securityAnchors' => count($restoredSecurity['learning_state']['current']['anchors'] ?? []),
            'securityEdges' => count($restoredSecurity['knowledge']['application']['graph'] ?? []),
        ];
    }

    public static function workspaceNeedsTrainedBootstrap(PDO $companyDb, ?array $scope = null, ?string $financialYear = null): bool
    {
        if (getenv('BILLCRAFT_AUTO_PROVISION') === '0' || !self::hasSeedFile()) {
            return false;
        }
        foreach (['billcraft_micro_ai_memory', 'ai_knowledge', 'ai_model_weights', 'ai_command_memory', 'ai_experience'] as $table) {
            try {
                if ($table === 'ai_experience') {
                    if ((int)$companyDb->query('SELECT COUNT(*) FROM ai_experience')->fetchColumn() < 32) {
                        return true;
                    }
                } elseif (!$companyDb->query("SELECT 1 FROM `$table` LIMIT 1")->fetchColumn()) {
                    return true;
                }
            } catch (PDOException $e) {
                if (($e->errorInfo[1] ?? 0) === 1146) {
                    return true;
                }
                throw $e;
            }
        }
        if ($scope !== null) {
            try {
                self::loadDependencies();
                $stmt = $financialYear !== null
                    ? $companyDb->prepare("SELECT financial_year, memory_json FROM billcraft_micro_ai_memory WHERE financial_year = ? AND scope_key = 'global' LIMIT 1")
                    : $companyDb->query("SELECT financial_year, memory_json FROM billcraft_micro_ai_memory WHERE scope_key = 'global' ORDER BY financial_year DESC LIMIT 1");
                if ($financialYear !== null) {
                    $stmt->execute([$financialYear]);
                }
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!is_array($row)) {
                    return true;
                }
                $mem = json_decode((string)($row['memory_json'] ?? ''), true);
                if (!is_array($mem['mind'] ?? null) || !DigitalMind::valid($mem['mind']['active'] ?? null)) {
                    return true;
                }
                if (($mem['mind']['sourceRevision'] ?? null) !== MindKnowledge::revision()) {
                    return true;
                }
                $expected = DefenceStore::checkpoint($mem['mind'], (string)$row['financial_year'], $scope);
                if (!hash_equals($expected, (string)($mem['mindMac'] ?? ''))) {
                    return true;
                }
            } catch (Throwable) {
                return true;
            }
        }
        return false;
    }

    public static function bootstrapTrainedWorkspaceIfEmpty(PDO $companyDb, PDO $portalDb, array $scope, string $financialYear, ?callable $onProgress = null): array
    {
        if (getenv('BILLCRAFT_AUTO_PROVISION') === '0' || !self::hasSeedFile()) {
            return ['imported' => false, 'reason' => 'unavailable'];
        }
        $emit = static function (int $pct, string $stage) use ($onProgress): void {
            if ($onProgress !== null) {
                $onProgress($pct, $stage);
            }
        };
        if (!self::workspaceNeedsTrainedBootstrap($companyDb, $scope, $financialYear)) {
            $emit(100, 'Workspace AI already initialized');
            return ['imported' => false, 'reason' => 'already_initialized'];
        }

        $emit(6, 'Preparing private security storage...');
        self::loadDependencies();
        DefenceStore::ensureForAuthenticatedRestore();
        bcMicroAiEnsureSchema($companyDb);
        LiveMind::schema($companyDb);
        $companyDb->exec(AiPreferences::SCHEMA);
        SecurityLearning::schema($portalDb);
        SecurityLearning::ensureAutoProvisioned($portalDb);

        $seedFile = self::seedPath();
        $emit(10, 'Loading pretrained-all-ai.bcai...');
        $parsed = self::readAndVerifyArchive($seedFile, static function (int $rawPct, string $stage) use ($emit): void {
            $emit(10 + (int)round(max(0, min(14, $rawPct - 76)) * (16 / 14)), $stage);
        });
        $archive = $parsed['archive'];
        $assetsVerified = (int)$parsed['assetsVerified'];
        $tables = $archive['tables'] ?? null;
        $seed = $archive['snapshot'] ?? null;
        $security = $archive['security'] ?? null;
        if (!is_array($tables) || !is_array($seed) || !is_array($security) || empty($tables['billcraft_micro_ai_memory'])) {
            throw new InvalidArgumentException('Invalid pretrained AI seed structure.');
        }

        $emit(28, 'Signing Digital AI & MCP weights for this database...');
        // Allow ANY UI-exported .bcai file to serve directly as bill/training/pretrained-all-ai.bcai:
        // drop tenant-specific event logs/preferences and map a single clean FY snapshot without PK collisions.
        unset($tables['billcraft_micro_ai_events'], $tables['billcraft_ai_preferences']);
        $tables = self::prepareTablesForSeed($tables, $financialYear);

        foreach ($tables['billcraft_micro_ai_memory'] as &$row) {
            $fy = (string)($row['financial_year'] ?? $financialYear);
            $m = json_decode((string)$row['memory_json'], true, 512, JSON_THROW_ON_ERROR);
            $mind = is_array($m['mind'] ?? null) ? $m['mind'] : [];
            if (!isset($mind['active']) && ($row['scope_key'] ?? '') === 'global') {
                $mind += $seed['mind'];
                foreach (['cases', 'graph'] as $k) {
                    $mind[$k] = ($mind[$k] ?? []) + ($seed['mind'][$k] ?? []);
                }
                if (empty($mind['metrics']['samples'])) {
                    $mind['metrics'] = $seed['mind']['metrics'];
                }
                $mind['serial'] = max((int)($mind['serial'] ?? 0), (int)($seed['mind']['serial'] ?? 0));
            }
            if (isset($mind['active']) && !DigitalMind::valid($mind['active'])) {
                throw new InvalidArgumentException('Invalid Digital AI weights in trained seed.');
            }
            if (($row['scope_key'] ?? '') === 'global') {
                $m['brain'] ??= $seed['brain'];
                foreach (['collections', 'apiActions', 'apiTransitions'] as $k) {
                    $m[$k] = ($m[$k] ?? []) + ($seed[$k] ?? []);
                }
                $m['enteredDatabase'] = (string)($scope['billcraft_mysql_database'] ?? '');
            }
            if ($mind) {
                $mind['sourceRevision'] = MindKnowledge::revision();
                $m['mind'] = $mind;
                $m['mindMac'] = DefenceStore::checkpoint($mind, $fy, $scope);
            }
            $row['memory_json'] = json_encode($m, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }
        unset($row);

        $restoredRows = 0;
        $skippedRows = 0;
        $restoredTables = 0;
        $skippedTables = 0;
        $securitySeeded = false;
        $sameConnection = ($companyDb === $portalDb);
        $activeTables = array_values(array_filter(self::aiTables(), static fn(string $t): bool => !empty($tables[$t]) && is_array($tables[$t])));
        $totalTables = max(1, count($activeTables));

        $companyDb->beginTransaction();
        if (!$sameConnection) {
            $portalDb->beginTransaction();
        }
        try {
            $needMem = false;
            $reSignExistingMem = null;
            $existingMemRow = $companyDb->prepare("SELECT memory_json FROM billcraft_micro_ai_memory WHERE financial_year = ? AND scope_key = 'global' LIMIT 1 FOR UPDATE");
            $existingMemRow->execute([$financialYear]);
            $existingMemJson = $existingMemRow->fetchColumn();
            if ($existingMemJson === false) {
                $needMem = true;
            } else {
                $existingMem = is_string($existingMemJson) ? json_decode($existingMemJson, true) : null;
                $seedEpochs = (int)($seed['brain']['epochs'] ?? 0);
                $existingEpochs = (int)($existingMem['brain']['epochs'] ?? 0);
                $existingMindValid = is_array($existingMem['mind'] ?? null) && DigitalMind::valid($existingMem['mind']['active'] ?? null);
                $macValid = false;
                if ($existingMindValid && ($existingMem['mind']['sourceRevision'] ?? null) === MindKnowledge::revision()) {
                    try {
                        $macValid = hash_equals(
                            DefenceStore::checkpoint($existingMem['mind'], $financialYear, $scope),
                            (string)($existingMem['mindMac'] ?? '')
                        );
                    } catch (Throwable) {
                        $macValid = false;
                    }
                }
                if (!$existingMindValid || $existingEpochs < $seedEpochs) {
                    $needMem = true;
                } elseif (!$macValid) {
                    // Valid higher live training from an earlier server/host: preserve weights and re-sign for this server.
                    $existingMem['mind']['sourceRevision'] = MindKnowledge::revision();
                    $existingMem['enteredDatabase'] = (string)($scope['billcraft_mysql_database'] ?? ($existingMem['enteredDatabase'] ?? ''));
                    unset($existingMem['quarantine']);
                    $existingMem['mindMac'] = DefenceStore::checkpoint($existingMem['mind'], $financialYear, $scope);
                    $reSignExistingMem = json_encode($existingMem, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                    $needMem = true;
                }
            }

            foreach ($activeTables as $idx => $table) {
                $allowed = $companyDb->query("SHOW COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_COLUMN);
                $columns = array_keys($tables[$table][0]);
                if (array_diff($columns, $allowed)) {
                    throw new InvalidArgumentException("Incompatible schema columns for table `$table`.");
                }
                $addedForTable = 0;
                $skippedForTable = 0;
                if ($table === 'billcraft_micro_ai_memory') {
                    if ($reSignExistingMem !== null) {
                        $companyDb->prepare("UPDATE billcraft_micro_ai_memory SET memory_json = ? WHERE financial_year = ? AND scope_key = 'global'")
                            ->execute([$reSignExistingMem, $financialYear]);
                        ++$addedForTable;
                    } elseif ($needMem) {
                        $companyDb->prepare('DELETE FROM billcraft_micro_ai_memory WHERE financial_year = ?')->execute([$financialYear]);
                        $sql = "INSERT INTO `$table` (`" . implode('`,`', $columns) . '`) VALUES (' . implode(',', array_fill(0, count($columns), '?')) . ')';
                        $insert = $companyDb->prepare($sql);
                        foreach ($tables[$table] as $row) {
                            $insert->execute(array_values($row));
                            ++$addedForTable;
                        }
                    } else {
                        $skippedForTable += count($tables[$table]);
                    }
                } elseif (array_key_exists('mind_slot', $tables[$table][0])) {
                    $slotStmt = $companyDb->prepare("SELECT mind_slot FROM `$table` WHERE financial_year = ? FOR UPDATE");
                    $slotStmt->execute([$financialYear]);
                    $haveSlots = array_flip($slotStmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
                    $sql = "INSERT INTO `$table` (`" . implode('`,`', $columns) . '`) VALUES (' . implode(',', array_fill(0, count($columns), '?')) . ')';
                    $insert = $companyDb->prepare($sql);
                    foreach ($tables[$table] as $row) {
                        $slotKey = (string)($row['mind_slot'] ?? '');
                        if ($slotKey !== '' && isset($haveSlots[$slotKey])) {
                            ++$skippedForTable;
                            continue;
                        }
                        $insert->execute(array_values($row));
                        ++$addedForTable;
                    }
                } else {
                    if ($companyDb->query("SELECT 1 FROM `$table` LIMIT 1 FOR UPDATE")->fetchColumn()) {
                        $skippedForTable += count($tables[$table]);
                    } else {
                        $sql = "INSERT INTO `$table` (`" . implode('`,`', $columns) . '`) VALUES (' . implode(',', array_fill(0, count($columns), '?')) . ')';
                        $insert = $companyDb->prepare($sql);
                        foreach ($tables[$table] as $row) {
                            $insert->execute(array_values($row));
                            ++$addedForTable;
                        }
                    }
                }
                $restoredRows += $addedForTable;
                $skippedRows += $skippedForTable;
                if ($addedForTable > 0) {
                    ++$restoredTables;
                } else {
                    ++$skippedTables;
                }
                $pct = (int)min(88, 30 + round((($idx + 1) / $totalTables) * 58));
                $emit($pct, "Extracting AI ({$restoredRows} new, {$skippedRows} present)...");
            }

            $emit(92, 'Checking Security AI neural network...');
            try {
                $secState = $portalDb->query("SELECT payload FROM ai_security_learning_state WHERE id='current' LIMIT 1")->fetchColumn();
                $secArr = is_string($secState) ? json_decode((string)@gzinflate($secState), true) : null;
                $hasPortalFeedback = (bool)$portalDb->query('SELECT 1 FROM ai_security_feedback LIMIT 1')->fetchColumn();
                $secValid = SecurityLearning::hasValidState($portalDb);
                if (!$hasPortalFeedback && (!$secValid || (empty($secArr['samples']) && empty($secArr['steps'])))) {
                    SecurityLearning::portableMind($portalDb, $security, true, true);
                    $securitySeeded = true;
                }
            } catch (Throwable $secErr) {
                if ($sameConnection) {
                    throw $secErr;
                }
                if ($portalDb->inTransaction()) {
                    $portalDb->rollBack();
                }
                error_log('BillCraft workspace bootstrap skipped portal security sync: ' . $secErr->getMessage());
            }

            if (!$sameConnection && $portalDb->inTransaction()) {
                $portalDb->commit();
            }
            if ($companyDb->inTransaction()) {
                $companyDb->commit();
            }
            $alreadyComplete = ($restoredRows === 0);
            $emit(100, $alreadyComplete
                ? "Already complete ({$skippedRows} rows verified, nothing overwritten)"
                : "Extracted {$restoredRows} rows ({$skippedRows} already present)");
        } catch (Throwable $e) {
            if (!$sameConnection && $portalDb->inTransaction()) {
                $portalDb->rollBack();
            }
            if ($companyDb->inTransaction()) {
                $companyDb->rollBack();
            }
            throw $e;
        }

        return [
            'imported' => $restoredRows > 0,
            'alreadyComplete' => ($restoredRows === 0),
            'reason' => ($restoredRows === 0) ? 'already_initialized' : 'imported',
            'assetsVerified' => $assetsVerified,
            'restoredTables' => $restoredTables,
            'skippedTables' => $skippedTables,
            'restoredRows' => $restoredRows,
            'skippedRows' => $skippedRows,
            'securitySeeded' => $securitySeeded,
            'brainEpochs' => (int)($seed['brain']['epochs'] ?? 0),
            'digitalSamples' => (int)($seed['mind']['metrics']['samples'] ?? 0),
            'securityAnchors' => count($security['learning_state']['current']['anchors'] ?? []),
            'securityEdges' => count($security['knowledge']['application']['graph'] ?? []),
        ];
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


    private static function pickLatestSourceYear(array $memoryRows): string
    {
        $years = [];
        foreach ($memoryRows as $row) {
            if (!empty($row['financial_year'])) {
                $years[(string)$row['financial_year']] = true;
            }
        }
        $list = array_keys($years);
        rsort($list, SORT_STRING);
        return $list[0] ?? '';
    }

    private static function prepareTablesForSeed(array $tables, string $targetFy): array
    {
        $sourceFy = self::pickLatestSourceYear($tables['billcraft_micro_ai_memory'] ?? []);
        $out = [];
        foreach ($tables as $tName => $rows) {
            if (!is_array($rows) || !$rows) {
                continue;
            }
            $filtered = [];
            $seen = [];
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $rowFy = (string)($row['financial_year'] ?? '');
                if ($sourceFy !== '' && $rowFy !== '' && $rowFy !== $sourceFy) {
                    continue;
                }
                if (array_key_exists('financial_year', $row)) {
                    $row['financial_year'] = $targetFy;
                }
                if ($tName === 'billcraft_micro_ai_memory') {
                    if (($row['scope_key'] ?? '') !== 'global') {
                        continue;
                    }
                    $k = $targetFy . '|global';
                } elseif (array_key_exists('mind_slot', $row)) {
                    $k = $targetFy . '|' . (string)$row['mind_slot'];
                } else {
                    $k = (string)count($filtered);
                }
                $seen[$k] = $row;
            }
            if (!$seen) {
                continue;
            }
            $out[$tName] = array_values($seen);
        }
        return $out;
    }

    private static function remapMissingFinancialYear(array $tables, string $targetFy): array
    {
        foreach ($tables['billcraft_micro_ai_memory'] ?? [] as $row) {
            if (($row['financial_year'] ?? '') === $targetFy && ($row['scope_key'] ?? '') === 'global') {
                return $tables;
            }
        }
        $sourceFy = self::pickLatestSourceYear($tables['billcraft_micro_ai_memory'] ?? []);
        if ($sourceFy === '') {
            return $tables;
        }
        foreach ($tables as $tName => &$rows) {
            if (!is_array($rows) || !$rows) {
                continue;
            }
            $added = [];
            foreach ($rows as $row) {
                if (!is_array($row) || ($row['financial_year'] ?? '') !== $sourceFy) {
                    continue;
                }
                if ($tName === 'billcraft_micro_ai_events' || $tName === 'billcraft_ai_preferences') {
                    continue;
                }
                $row['financial_year'] = $targetFy;
                $added[] = $row;
            }
            if ($added) {
                $rows = array_merge($rows, $added);
            }
        }
        unset($rows);
        return $tables;
    }

    private static function loadDependencies(): void
    {
        require_once __DIR__ . '/SecurityMind.php';
        require_once __DIR__ . '/micro_ai_api.php';
        require_once __DIR__ . '/AiPreferences.php';
    }
}
