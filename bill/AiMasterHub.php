<?php
declare(strict_types=1);
/* Copyright (c) 2026 BillCraft Pro. All Rights Reserved. Proprietary License: Personal device use only; publishing, redistribution, or selling is prohibited (see ../LICENSE.txt). */

if (!defined('BILLCRAFT_INTERNAL') && PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
require_once __DIR__ . '/AiTransferVault.php';
require_once __DIR__ . '/BrowserLearning.php';

final class AiMasterHub
{
    private const ASSET_CHUNK_BYTES = 524288; // 512 KB chunks: safely under 1 MB MySQL max_allowed_packet

    public static function ensureSchema(PDO $portalDb): void
    {
        if ($portalDb->inTransaction()) {
            throw new LogicException('Admin AI schema initialization must precede transactions.');
        }
        BrowserLearning::ensure($portalDb);
        $portalDb->exec("CREATE TABLE IF NOT EXISTS billcraft_admin_ai_master (
            slot_key VARCHAR(64) NOT NULL PRIMARY KEY,
            payload MEDIUMBLOB NOT NULL,
            payload_sha256 CHAR(64) NOT NULL,
            meta_json TEXT NULL,
            updated_at DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $portalDb->exec("CREATE TABLE IF NOT EXISTS billcraft_admin_ai_experience (
            exp_id VARCHAR(64) NOT NULL PRIMARY KEY,
            task VARCHAR(64) NOT NULL DEFAULT '',
            source_kind VARCHAR(32) NOT NULL DEFAULT 'seed',
            payload_json MEDIUMTEXT NOT NULL,
            created_at DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $portalDb->exec("CREATE TABLE IF NOT EXISTS billcraft_admin_ai_assets (
            asset_path VARCHAR(190) NOT NULL PRIMARY KEY,
            raw_size BIGINT UNSIGNED NOT NULL,
            raw_sha256 CHAR(64) NOT NULL,
            compressed_size BIGINT UNSIGNED NOT NULL,
            compressed_sha256 CHAR(64) NOT NULL,
            chunk_count INT UNSIGNED NOT NULL,
            updated_at DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $portalDb->exec("CREATE TABLE IF NOT EXISTS billcraft_admin_ai_asset_chunks (
            asset_path VARCHAR(190) NOT NULL,
            chunk_index INT UNSIGNED NOT NULL,
            chunk_blob MEDIUMBLOB NOT NULL,
            PRIMARY KEY (asset_path, chunk_index)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    public static function status(PDO $portalDb): array
    {
        self::loadDependencies();
        self::ensureSchema($portalDb);
        $masterRow = $portalDb->query("SELECT payload, payload_sha256, meta_json, updated_at FROM billcraft_admin_ai_master WHERE slot_key='mind_bundle' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $statsRow = $portalDb->query("SELECT meta_json, updated_at FROM billcraft_admin_ai_master WHERE slot_key='sync_stats' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $syncStats = is_array($statsRow) && is_string($statsRow['meta_json'] ?? null)
            ? (json_decode($statsRow['meta_json'], true) ?: [])
            : [];

        $bundle = null;
        $bundleError = '';
        if ($masterRow) {
            try {
                $bundle = self::decodeBundle($masterRow);
            } catch (Throwable $e) {
                $bundleError = $e->getMessage();
            }
        }
        $memJson = is_array($bundle) ? ($bundle['tables']['billcraft_micro_ai_memory'][0]['memory_json'] ?? '') : '';
        $mem = is_string($memJson) && $memJson !== '' ? (json_decode($memJson, true) ?: []) : [];

        $assetSummary = $portalDb->query('SELECT COUNT(*) AS cnt, COALESCE(SUM(compressed_size),0) AS cbytes, COALESCE(SUM(raw_size),0) AS rbytes FROM billcraft_admin_ai_assets')->fetch(PDO::FETCH_ASSOC) ?: [];
        $expTotal = (int)$portalDb->query('SELECT COUNT(*) FROM billcraft_admin_ai_experience')->fetchColumn();
        $expLive = (int)$portalDb->query("SELECT COUNT(*) FROM billcraft_admin_ai_experience WHERE source_kind='live'")->fetchColumn();

        $secEdges = 0;
        $secAnchors = 0;
        $secSamples = 0;
        $secValid = false;
        $secError = '';
        try {
            SecurityLearning::schema($portalDb);
            SecurityLearning::ensureAutoProvisioned($portalDb);
            $sec = SecurityLearning::portableMind($portalDb, null, true, false);
            $secEdges = count($sec['knowledge']['application']['graph'] ?? []);
            $secAnchors = count($sec['learning_state']['current']['anchors'] ?? []);
            $secSamples = (int)($sec['learning_state']['current']['samples'] ?? 0);
            $secValid = true;
        } catch (Throwable $e) {
            $secError = $e->getMessage();
        }

        $seedPath = AiTransferVault::seedPath();
        $seedExists = AiTransferVault::hasSeedFile();
        $seedSize = $seedExists ? @filesize($seedPath) : 0;
        $seedMtime = $seedExists ? @filemtime($seedPath) : false;
        return [
            'initialized' => is_array($bundle),
            'bundleError' => $bundleError,
            'updatedAt' => (string)($masterRow['updated_at'] ?? ''),
            'assetsCount' => (int)($assetSummary['cnt'] ?? 0),
            'assetsCompressedBytes' => (int)($assetSummary['cbytes'] ?? 0),
            'assetsRawBytes' => (int)($assetSummary['rbytes'] ?? 0),
            'experienceCount' => $expTotal,
            'liveExperienceCount' => $expLive,
            'brainEpochs' => (int)($mem['brain']['epochs'] ?? 0),
            'episodesTrained' => (int)($mem['brain']['episodesTrained'] ?? 0),
            'digitalSamples' => (int)($mem['mind']['metrics']['samples'] ?? 0),
            'digitalVerified' => (int)($mem['mind']['metrics']['verified'] ?? 0),
            'securityEdges' => $secEdges,
            'securityAnchors' => $secAnchors,
            'securitySamples' => $secSamples,
            'securityValid' => $secValid,
            'securityError' => $secError,
            'seedExists' => $seedExists,
            'seedPath' => $seedPath,
            'seedBytes' => is_int($seedSize) ? $seedSize : 0,
            'seedModifiedAt' => is_int($seedMtime) ? date('Y-m-d H:i:s', $seedMtime) : '',
            'lastLiveSyncAt' => (string)($syncStats['lastLiveSyncAt'] ?? ''),
            'liveSyncCount' => (int)($syncStats['liveSyncCount'] ?? 0),
            'lastExportAt' => (string)($syncStats['lastExportAt'] ?? ''),
            'lastImportAt' => (string)($syncStats['lastImportAt'] ?? ''),
        ];
    }

    public static function profile(PDO $portalDb): ?array
    {
        self::ensureSeedExtractedToAdminDb($portalDb);
        $bundle = self::loadBundle($portalDb);
        return $bundle['tables']['billcraft_micro_ai_memory'][0] ?? null;
    }

    // Only the previous stock release is upgraded automatically. A custom
    // training set must remain under the administrator's control.
    private const PREVIOUS_WORKSPACE = [
        'bill/training/chat_5mb.jsonl'=>'7e57c7f941f93eedfaf702eaa33de922e4e230c3eacccb490bdf3c5b64360e59',
        'bill/billcraft-micro-ai.js'=>'71c38c9a22e44fdd6d3be58f48d6f775b82daafd007612539a0ede138ce72cef',
        'bill/billcraft-micro-pretrained.json'=>'c205c2b3aadcf113596e527041e7f690a83d107252ec628858c2e361ec8f2679',
        'bill/billcraft-micro-worker.js'=>'21610231528b118fa0f12d301c9e648c0e3083b38c3503c32cc852aef594e6a4',
    ];

    public static function ensureSeedExtractedToAdminDb(PDO $portalDb, ?callable $onProgress = null): bool
    {
        self::loadDependencies();
        self::ensureSchema($portalDb);
        $hasMaster = (bool)$portalDb->query("SELECT 1 FROM billcraft_admin_ai_master WHERE slot_key='mind_bundle' LIMIT 1")->fetchColumn();
        $chat = $portalDb->query("SELECT raw_sha256 FROM billcraft_admin_ai_assets WHERE asset_path='bill/training/chat_5mb.jsonl'")->fetchColumn();
        $upgrade = $hasMaster && $chat === self::PREVIOUS_WORKSPACE['bill/training/chat_5mb.jsonl'];
        if ($hasMaster && $chat && !$upgrade) return false;
        if ($upgrade && (getenv('BILLCRAFT_SEED_ARCHIVE') || !is_file(__DIR__.'/billcraft-micro-pretrained.json'))) return false;
        $seedPath = AiTransferVault::seedPath();
        if (!is_file($seedPath)) {
            return false;
        }
        // Automatic extraction must never replace a lost signing key.
        if (!DefenceStore::readyForLearning($portalDb)) {
            throw new DefenceStorageUnavailable(DefenceStore::recoveryNotice());
        }
        $result=self::importArchiveIntoAdminDb($portalDb, $seedPath, true, $onProgress, $upgrade);
        if ($upgrade) return !empty($result['importedAssets']);
        return true;
    }

    /**
     * Extract/import a .bcai archive into Admin Portal MySQL DB incrementally without duplicates.
     * Existing assets (matching compressed_sha256) and existing experience IDs are skipped cleanly.
     */
    public static function importArchiveIntoAdminDb(PDO $portalDb, string $filePath, bool $isSeedExtract = false, ?callable $onProgress = null, bool $upgrade = false): array
    {
        self::loadDependencies();
        if (!is_file($filePath)) {
            throw new InvalidArgumentException('AI backup archive file could not be found.');
        }
        DefenceStore::ensureForAuthenticatedRestore($portalDb);
        self::ensureSchema($portalDb);
        SecurityLearning::schema($portalDb);
        SecurityLearning::ensureAutoProvisioned($portalDb);

        $emit = static function (int $pct, string $stage) use ($onProgress): void {
            if ($onProgress !== null) {
                $onProgress($pct, $stage);
            }
        };

        $fp = fopen($filePath, 'rb');
        if ($fp === false) {
            throw new RuntimeException('Could not open AI backup file.');
        }

        $importedAssets = 0;
        $skippedAssets = 0;
        $addedExperiences = 0;
        $skippedExperiences = 0;
        $securityUpdated = false;

        // Keep the previous release intact if a later frame or the model fails.
        $portalDb->beginTransaction();
        try {
            $existingMaster = self::loadBundle($portalDb);
            $expected=[];
            if ($upgrade) {
                $raw=$portalDb->query('SELECT asset_path,raw_sha256 FROM billcraft_admin_ai_assets FOR UPDATE')->fetchAll(PDO::FETCH_KEY_PAIR);
                foreach (self::PREVIOUS_WORKSPACE as $name=>$hash) {
                    if (($raw[$name]??null)!==$hash) {
                        $portalDb->rollBack();
                        return ['importedAssets'=>0];
                    }
                }
                $profile=json_decode(file_get_contents(__DIR__.'/billcraft-micro-pretrained.json'),true,512,JSON_THROW_ON_ERROR);
                foreach (self::PREVIOUS_WORKSPACE as $name=>$_) {
                    $expected[$name]=str_ends_with($name,'.jsonl')?$profile['trainedOn']['textSha256']:hash_file('sha256',dirname(__DIR__).'/'.$name);
                }
            }
            $magicLen = strlen(AiTransferVault::PLAIN_MAGIC);
            $head = fread($fp, $magicLen);
            if (!is_string($head) || $head === '') {
                throw new InvalidArgumentException('AI backup file is empty.');
            }
            if ($head !== AiTransferVault::PLAIN_MAGIC) {
                if ($head[0] === '{' || ltrim($head)[0] === '{') {
                    rewind($fp);
                    $archive = json_decode((string)stream_get_contents($fp), true, 512, JSON_THROW_ON_ERROR);
                } else {
                    throw new InvalidArgumentException('Invalid or encrypted .bcai file. Only unencrypted BCAI-PLAIN-2 backups are supported.');
                }
            } else {
                $emit(76, 'Reading AI backup header...');
                $archive = json_decode(AiTransferVault::readPlainFrame($fp), true, 512, JSON_THROW_ON_ERROR);
                $fmt = (int)($archive['format'] ?? 0);
                if (!is_array($archive) || !in_array($fmt, [1, 2], true) || !is_array($archive['tables'] ?? null)
                    || !is_array($archive['security'] ?? null) || !is_array($archive['snapshot'] ?? null)) {
                    throw new InvalidArgumentException('Unsupported or incomplete AI backup structure.');
                }

                // Preload existing asset digests for O(1) duplicate skipping (no repeat writes!).
                $existingDigests = $portalDb->query('SELECT asset_path, compressed_sha256 FROM billcraft_admin_ai_assets')->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];

                $assetsSeen = 0;
                $totalAssets = 0;
                $checkAssetChunk = static function (string $name, int $rawSize, string $rawDigest, ?int $compTotal, ?string $compDigest, array $chunks) use (
                    $portalDb, &$existingDigests, &$importedAssets, &$skippedAssets, &$expected, $upgrade
                ): void {
                    if ($upgrade && !isset($expected[$name])) return;
                    $combined = implode('', $chunks);
                    $actualCompSha = hash('sha256', $combined);
                    $actualCompSize = strlen($combined);
                    if ($compTotal !== null && $compDigest !== null) {
                        if ($actualCompSize !== $compTotal || !hash_equals($compDigest, $actualCompSha)) {
                            throw new InvalidArgumentException('Corrupted compressed AI asset: ' . $name);
                        }
                    }
                    if ($upgrade) {
                        $raw=gzinflate($combined,8*1024*1024);
                        if ($raw===false || strlen($raw)!==$rawSize || $rawDigest!==$expected[$name]
                            || hash('sha256',$raw)!==$rawDigest) throw new RuntimeException('Workspace asset mismatch: '.$name);
                        unset($expected[$name]);
                    }
                    if (($existingDigests[$name] ?? '') === $actualCompSha) {
                        ++$skippedAssets;
                        return;
                    }
                    try {
                        $portalDb->prepare('DELETE FROM billcraft_admin_ai_asset_chunks WHERE asset_path = ?')->execute([$name]);
                        $chunkCount = 0;
                        $insChunk = $portalDb->prepare('INSERT INTO billcraft_admin_ai_asset_chunks (asset_path, chunk_index, chunk_blob) VALUES (?, ?, ?)');
                        for ($offset = 0; $offset < $actualCompSize; $offset += self::ASSET_CHUNK_BYTES) {
                            $insChunk->execute([$name, $chunkCount++, substr($combined, $offset, self::ASSET_CHUNK_BYTES)]);
                        }
                        $insMeta = $portalDb->prepare('INSERT INTO billcraft_admin_ai_assets (asset_path, raw_size, raw_sha256, compressed_size, compressed_sha256, chunk_count, updated_at)
                            VALUES (?, ?, ?, ?, ?, ?, NOW())
                            ON DUPLICATE KEY UPDATE raw_size=VALUES(raw_size), raw_sha256=VALUES(raw_sha256), compressed_size=VALUES(compressed_size), compressed_sha256=VALUES(compressed_sha256), chunk_count=VALUES(chunk_count), updated_at=NOW()');
                        $insMeta->execute([$name, $rawSize, $rawDigest, $actualCompSize, $actualCompSha, $chunkCount]);
                        $existingDigests[$name] = $actualCompSha;
                        ++$importedAssets;
                    } catch (Throwable $e) {
                        if ($portalDb->inTransaction()) {
                            $portalDb->rollBack();
                        }
                        throw $e;
                    }
                };

                while (($header = AiTransferVault::readPlainFrame($fp)) !== 'END') {
                    $meta = json_decode($header, true, 8, JSON_THROW_ON_ERROR);
                    if (!is_array($meta) || count($meta) < 3) {
                        throw new InvalidArgumentException('Invalid asset metadata frame.');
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
                        throw new InvalidArgumentException('Invalid asset header inside backup.');
                    }

                    $chunks = [];
                    if ($compTotal !== null && $compDigest !== null) {
                        $remaining = $compTotal;
                        while ($remaining > 0) {
                            $part = AiTransferVault::readRawFrame($fp);
                            $remaining -= strlen($part);
                            $chunks[] = $part;
                        }
                        if ($remaining !== 0) {
                            throw new InvalidArgumentException('Truncated asset stream: ' . $name);
                        }
                    } else {
                        $hash = hash_init('sha256');
                        $remaining = $size;
                        while ($remaining > 0) {
                            $rawPart = AiTransferVault::readPlainFrame($fp);
                            $remaining -= strlen($rawPart);
                            hash_update($hash, $rawPart);
                            $comp = gzdeflate($rawPart, 5);
                            if ($comp === false) {
                                throw new RuntimeException('Compression failed during import.');
                            }
                            $chunks[] = $comp;
                        }
                        if ($remaining !== 0 || !hash_equals($digest, hash_final($hash))) {
                            throw new InvalidArgumentException('Corrupted asset payload: ' . $name);
                        }
                    }

                    $checkAssetChunk($name, $size, $digest, $compTotal, $compDigest, $chunks);
                    ++$assetsSeen;
                    $pct = $totalAssets > 0 ? (int)min(90, 76 + round(($assetsSeen / $totalAssets) * 14)) : 84;
                    $emit($pct, "Syncing AI assets into Admin DB ({$assetsSeen}" . ($totalAssets > 0 ? "/{$totalAssets}" : '') . ')...');
                }
                if ($totalAssets && $assetsSeen !== $totalAssets) {
                    throw new InvalidArgumentException('Incomplete asset list.');
                }
                if (fread($fp, 1) !== '') {
                    throw new InvalidArgumentException('Trailing bytes after end of AI backup.');
                }
            }
            if ($upgrade) {
                if ($expected || !$existingMaster) throw new RuntimeException('Incomplete workspace upgrade');
                // Keep live checkpoints, security weights, signed experience and owner preferences.
                foreach (['ai_calculation_memory','ai_knowledge','billcraft_micro_ai_memory'] as $table) {
                    foreach ($existingMaster['tables'][$table] as &$row) {
                        $key=$table==='billcraft_micro_ai_memory'?'memory_json':'mind_payload';
                        $data=json_decode($row[$key],true,512,JSON_THROW_ON_ERROR);
                        if ($table==='ai_calculation_memory') {
                            $data['workspaceRules']=DigitalMind::WORKSPACE_RULES;
                            $data['dependencies']=DigitalMind::DEPENDENCIES;
                        } elseif ($table==='ai_knowledge') {
                            $data['initial']=$profile['trainedOn'];
                        } else {
                            $data['brain']['intentAccuracyPct']=$profile['brain']['intentAccuracyPct'];
                        }
                        $row[$key]=json_encode($data,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
                    }
                    unset($row);
                }
                $existingMaster['snapshot']['brain']['intentAccuracyPct']=$profile['brain']['intentAccuracyPct'];
                self::saveBundle($portalDb,$existingMaster);
                $portalDb->commit();
                return ['importedAssets'=>$importedAssets];
            }
            $incomingClean = AiTransferVault::sanitizeArchiveForSeed($archive);
            $emit(92, 'Merging verified learning...');
        } catch(Throwable $error) {
            if($portalDb->inTransaction())$portalDb->rollBack();
            throw $error;
        } finally {
            fclose($fp);
        }

        // Now merge Frame 0 (tables + experiences + snapshot + security) incrementally into Admin DB.
        $expRows = $archive['tables']['ai_experience'] ?? [];
        $expKind = $isSeedExtract ? 'seed' : 'imported';

        try {
            $insExp = $portalDb->prepare('INSERT IGNORE INTO billcraft_admin_ai_experience (exp_id, task, source_kind, payload_json, created_at) VALUES (?, ?, ?, ?, NOW())');
            foreach ($expRows as $row) {
                $payload = json_decode((string)($row['mind_payload'] ?? ''), true);
                $batch = is_array($payload['batch'] ?? null) ? $payload['batch'] : [];
                foreach ($batch as $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    $eid = trim((string)($item['id'] ?? ''));
                    if ($eid === '') {
                        $eid = substr(hash('sha256', json_encode($item, JSON_THROW_ON_ERROR)), 0, 32);
                    }
                    $task = substr((string)($item['task'] ?? ''), 0, 64);
                    $insExp->execute([$eid, $task, $expKind, json_encode($item, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]);
                    if ($insExp->rowCount() > 0) {
                        ++$addedExperiences;
                    } else {
                        ++$skippedExperiences;
                    }
                }
            }

            // Merge mind_bundle incrementally (keeping existing data and adding new improvements).
            $mergedBundle = $existingMaster === null
                ? $incomingClean
                : self::mergeBundles($existingMaster, $incomingClean);
            unset($mergedBundle['browserLearning']);
            self::saveBundle($portalDb, $mergedBundle);
            BrowserLearning::merge($portalDb,(array)($archive['browserLearning']??[]),true);

            // Merge Security AI cleanly without overwriting stronger live portal training,
            // while automatically repairing/re-signing stale signatures after server migration.
            $incomingSec = $archive['security'] ?? null;
            if (is_array($incomingSec) && ($incomingSec['learning_state']['current']['version'] ?? null) === SecurityNetwork::VERSION
                && SecurityNetwork::valid($incomingSec['neural_weights']['champion'] ?? null)
                && SecurityNetwork::valid($incomingSec['neural_weights']['shadow'] ?? null)) {
                $curSecState = $portalDb->query("SELECT payload FROM ai_security_learning_state WHERE id='current' LIMIT 1")->fetchColumn();
                $curSec = is_string($curSecState) ? json_decode((string)@gzinflate($curSecState), true) : null;
                $incSamples = (int)($incomingSec['learning_state']['current']['samples'] ?? 0);
                $curSamples = (int)($curSec['samples'] ?? 0);
                $secValid = SecurityLearning::hasValidState($portalDb);
                $hasFeedback = (bool)$portalDb->query('SELECT 1 FROM ai_security_feedback LIMIT 1')->fetchColumn();
                if (!$secValid || (!$hasFeedback && ($incSamples > $curSamples || ($existingMaster===null && !$curSamples && empty($curSec['steps']) && empty($curSec['validation']))))) {
                    SecurityLearning::portableMind($portalDb, $incomingSec, true, true);
                    $securityUpdated = true;
                }
            }

            self::updateSyncStats($portalDb, $isSeedExtract ? ['seedExtractedAt' => date('Y-m-d H:i:s')] : ['lastImportAt' => date('Y-m-d H:i:s')]);
            $portalDb->commit();
        } catch (Throwable $e) {
            if ($portalDb->inTransaction()) {
                $portalDb->rollBack();
            }
            throw $e;
        }

        $emit(100, 'Admin AI DB synced');
        return [
            'importedAssets' => $importedAssets,
            'skippedAssets' => $skippedAssets,
            'addedExperiences' => $addedExperiences,
            'skippedExperiences' => $skippedExperiences,
            'securityUpdated' => $securityUpdated,
        ];
    }

    /**
     * Build full ~20 MB .bcai directly from Admin's Portal MySQL DB (master mind + experiences + security + chunked assets).
     */
    public static function exportMasterArchiveToTempFile(PDO $portalDb, ?callable $onProgress = null): array
    {
        self::loadDependencies();
        self::ensureSchema($portalDb);
        self::ensureSeedExtractedToAdminDb($portalDb);

        $emit = static function (int $pct, string $stage) use ($onProgress): void {
            if ($onProgress !== null) {
                $onProgress($pct, $stage);
            }
        };
        $emit(15, 'Loading Master AI Mind from Admin DB...');

        $bundle = self::loadBundle($portalDb);
        if ($bundle === null) {
            throw new RuntimeException('Admin AI Master DB has no trained mind yet. Import a .bcai or place pretrained-all-ai.bcai first.');
        }

        // Rebuild ai_experience table rows cleanly from deduplicated billcraft_admin_ai_experience table.
        $fy = (string)($bundle['tables']['billcraft_micro_ai_memory'][0]['financial_year'] ?? 'FY 2026-27');
        $revision = MindKnowledge::revision();
        $expRows = $portalDb->query('SELECT payload_json FROM billcraft_admin_ai_experience ORDER BY created_at ASC, exp_id ASC')->fetchAll(PDO::FETCH_COLUMN);
        if ($expRows) {
            $batches = [];
            $slot = 0;
            foreach (array_chunk($expRows, 40) as $chunk) {
                $items = [];
                foreach ($chunk as $rawItem) {
                    $decoded = json_decode((string)$rawItem, true);
                    if (is_array($decoded)) {
                        $items[] = $decoded;
                    }
                }
                if ($items) {
                    $batches[] = [
                        'financial_year' => $fy,
                        'mind_slot' => (string)$slot,
                        'mind_payload' => json_encode(['revision' => $revision, 'batch' => $items], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                        'updated_at' => date('Y-m-d H:i:s'),
                    ];
                    ++$slot;
                }
            }
            if ($batches) {
                $bundle['tables']['ai_experience'] = $batches;
            }
        }

        // Refresh live Security AI state from Portal DB; if portal signatures belong to an older server key,
        // fall back to verified master/seed Security AI weights instead of crashing Admin export.
        DefenceStore::ensureForAuthenticatedRestore($portalDb);
        SecurityLearning::schema($portalDb);
        SecurityLearning::ensureAutoProvisioned($portalDb);
        $portalDb->beginTransaction();
        try {
            try {
                $bundle['security'] = SecurityLearning::portableMind($portalDb, null, true, false);
            } catch (UnexpectedValueException|RuntimeException $secErr) {
                $fallbackSec = $bundle['security'] ?? null;
                if (!is_array($fallbackSec)
                    || !SecurityNetwork::valid($fallbackSec['neural_weights']['champion'] ?? null)
                    || !SecurityNetwork::valid($fallbackSec['neural_weights']['shadow'] ?? null)) {
                    require_once __DIR__ . '/TrainingBundle.php';
                    if (AiTransferVault::hasSeedFile()) {
                        $fallbackSec = TrainingBundle::security();
                    }
                }
                if (!is_array($fallbackSec)
                    || !SecurityNetwork::valid($fallbackSec['neural_weights']['champion'] ?? null)
                    || !SecurityNetwork::valid($fallbackSec['neural_weights']['shadow'] ?? null)) {
                    throw $secErr;
                }
                $bundle['security'] = $fallbackSec;
            }
            $portalDb->commit();
        } catch (Throwable $e) {
            if ($portalDb->inTransaction()) {
                $portalDb->rollBack();
            }
            throw $e;
        }

        // Older installations may still have company-only metadata in their master.
        $bundle=AiTransferVault::sanitizeArchiveForSeed($bundle);
        $clean=json_decode($bundle['tables']['billcraft_micro_ai_memory'][0]['memory_json'],true,512,JSON_THROW_ON_ERROR);
        foreach(['brain','mind','collections','apiActions','apiTransitions'] as $part)
            if(!empty($clean[$part]))$bundle['snapshot'][$part]=$clean[$part];
        $bundle['browserLearning']=BrowserLearning::read($portalDb)+['workload'=>BrowserLearning::loadSeed()];
        $bundle['format'] = 2;
        $bundle['plain'] = true;
        $bundle['seed'] = true;
        $bundle['created'] = gmdate('c');

        $tmpPath = tempnam(sys_get_temp_dir(), 'bcai-master-');
        if ($tmpPath === false) {
            throw new RuntimeException('Could not allocate temporary file for Master AI export.');
        }
        $fp = fopen($tmpPath, 'wb');
        if ($fp === false) {
            @unlink($tmpPath);
            throw new RuntimeException('Could not open export stream.');
        }

        $assetsCount = 0;
        try {
            if (fwrite($fp, AiTransferVault::PLAIN_MAGIC) !== strlen(AiTransferVault::PLAIN_MAGIC)) {
                throw new RuntimeException('Failed writing AI backup header.');
            }
            AiTransferVault::writePlainFrame($fp, json_encode($bundle, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

            $assets = $portalDb->query('SELECT asset_path, raw_size, raw_sha256, compressed_size, compressed_sha256, chunk_count FROM billcraft_admin_ai_assets ORDER BY asset_path ASC')->fetchAll(PDO::FETCH_ASSOC);
            $totalAssets = count($assets);
            if(!$totalAssets)throw new RuntimeException('No training assets available for release.');
            $chunkStmt = $portalDb->prepare('SELECT chunk_blob FROM billcraft_admin_ai_asset_chunks WHERE asset_path = ? ORDER BY chunk_index ASC');

            foreach ($assets as $idx => $asset) {
                $name = (string)$asset['asset_path'];
                $rawSize = (int)$asset['raw_size'];
                $rawSha = (string)$asset['raw_sha256'];
                $compSize = (int)$asset['compressed_size'];
                $compSha = (string)$asset['compressed_sha256'];
                AiTransferVault::writePlainFrame(
                    $fp,
                    json_encode([$name, $rawSize, $rawSha, $compSize, $compSha, $totalAssets], JSON_THROW_ON_ERROR)
                );
                $chunkStmt->execute([$name]);
                $digest=hash_init('sha256');
                $length=0;
                while (($blob = $chunkStmt->fetchColumn()) !== false) {
                    if ($blob !== '') {
                        hash_update($digest,$blob);
                        $length+=strlen($blob);
                        AiTransferVault::writeRawFrame($fp, (string)$blob);
                    }
                }
                if($length!==$compSize || !hash_equals($compSha,hash_final($digest)))
                    throw new RuntimeException('Incomplete or damaged master asset: '.$name);
                ++$assetsCount;
                if ($onProgress !== null && ($assetsCount % 10 === 0 || $assetsCount === $totalAssets)) {
                    $emit(30 + (int)round(($assetsCount / max(1, $totalAssets)) * 65), "Compressing Master AI ({$assetsCount}/{$totalAssets})...");
                }
            }
            AiTransferVault::writePlainFrame($fp, 'END');
            fflush($fp);
        } catch (Throwable $e) {
            fclose($fp);
            @unlink($tmpPath);
            throw $e;
        }
        fclose($fp);
        clearstatcache(true, $tmpPath);

        $portalDb->beginTransaction();
        try {
            self::updateSyncStats($portalDb, ['lastExportAt' => date('Y-m-d H:i:s')]);
            $portalDb->commit();
        } catch (Throwable) {
            if ($portalDb->inTransaction()) {
                $portalDb->rollBack();
            }
        }
        $emit(100, 'Master AI export ready');

        return [
            'path' => $tmpPath,
            'size' => (int)filesize($tmpPath),
            'assetsCount' => $assetsCount,
            'experienceCount' => count($expRows),
            'securityEdges' => count($bundle['security']['knowledge']['application']['graph'] ?? []),
            'securityAnchors' => count($bundle['security']['learning_state']['current']['anchors'] ?? []),
        ];
    }

    public static function syncMasterToTrainingSeedFile(PDO $portalDb, ?callable $onProgress = null): array
    {
        // The disk release may contain receipts from a different server.
        // Merge its verified header first without replacing newer admin assets.
        self::ensureSeedExtractedToAdminDb($portalDb);
        $source = AiTransferVault::seedPath();
        if (is_file($source)) {
            $disk = AiTransferVault::readAndVerifyArchive($source);
            $header = $disk['archive'];
            unset($disk);
            $tmp = tmpfile();
            if (!$tmp) throw new RuntimeException('Cannot stage existing training data.');
            try {
                $json = json_encode($header, JSON_THROW_ON_ERROR);
                if (fwrite($tmp, $json) !== strlen($json) || !fflush($tmp)) throw new RuntimeException('Cannot stage training data.');
                unset($json, $header);
                self::importArchiveIntoAdminDb($portalDb, stream_get_meta_data($tmp)['uri'], true);
            } finally {
                fclose($tmp);
            }
        }
        $exported = self::exportMasterArchiveToTempFile($portalDb, $onProgress);
        $primary = AiTransferVault::SEED_ARCHIVE;
        $dir = dirname($primary);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $dest = (is_dir($dir) && is_writable($dir)) ? $primary : AiTransferVault::seedPath();
        $destDir = dirname($dest);
        if (!is_dir($destDir) && !@mkdir($destDir, 0755, true)) {
            @unlink($exported['path']);
            throw new RuntimeException('Training directory is not writable: ' . $destDir);
        }
        $tmpDest = $dest . '.tmp.' . bin2hex(random_bytes(4));
        if (!@rename($exported['path'], $tmpDest)) {
            if (!@copy($exported['path'], $tmpDest)) {
                @unlink($exported['path']);
                throw new RuntimeException('Failed writing updated seed archive.');
            }
            @unlink($exported['path']);
        }
        try{
            require_once __DIR__.'/TrainingBundle.php';
            $verified = AiTransferVault::readAndVerifyArchive($tmpDest);
            $count = 0;
            foreach ($verified['archive']['tables']['ai_experience'] ?? [] as $row) {
                $count += count(json_decode($row['mind_payload'], true, 512, JSON_THROW_ON_ERROR)['batch'] ?? []);
            }
            if ($count !== $exported['experienceCount']) throw new RuntimeException('Incomplete learning history.');
            unset($verified);
            if(count(TrainingBundle::verifyRelease($tmpDest))!==$exported['assetsCount'])throw new RuntimeException('Incomplete AI release.');
        }catch(Throwable $error){
            @unlink($tmpDest);
            throw $error;
        }
        if (!@rename($tmpDest, $dest)) {
            @unlink($tmpDest);
            throw new RuntimeException('Failed replacing bill/training/pretrained-all-ai.bcai.');
        }
        return [
            'path' => $dest,
            'size' => (int)filesize($dest),
            'assetsCount' => $exported['assetsCount'],
            'experienceCount' => $exported['experienceCount'],
        ];
    }

    // Only the server's signed outcome enters the central model. No company writes.
    public static function recordClientOutcome(PDO $company,string $fy,string $receipt,?PDO $testPortal=null):bool
    {
        if(empty($_SESSION['billcraft_account_authenticated'])||($_SESSION['billcraft_account_user_type']??'')!=='client'
            ||!in_array($_SESSION['billcraft_account_role']??'',['read','read_write'],true)
            ||getenv('BILLCRAFT_AUTO_PROVISION')==='0')return false;
        self::loadDependencies();
        require_once __DIR__.'/AiPreferences.php';
        $prefs=AiPreferences::central($testPortal??bcPortalStorageDb());
        if(($prefs['options']['learning']??true)!==true||($prefs['options']['businessLearning']??true)!==true)return false;
        $portal=$testPortal??bcPortalStorageDb();
        if($portal->inTransaction())return false;
        $portal->beginTransaction();
        try{
            $bundle=self::loadBundle($portal);
            if(!$bundle)return false;
            $profile=&$bundle['tables']['billcraft_micro_ai_memory'][0];
            $memory=json_decode($profile['memory_json'],true,512,JSON_THROW_ON_ERROR);
            $mind=$memory['mind'];
            if(($mind['version']??null)!==DigitalMind::VERSION||!DigitalMind::valid($mind['active']??null))return false;
            $mind['sourceRevision']=MindKnowledge::revision();
            unset($mind['last']); // No workflow transitions across accounts.
            $accepted=[];
            $next=DigitalMind::learn($mind,[$receipt],$fy,$accepted);
            if(count($accepted)!==1)return false;
            [, $at,$id,$task,$route,$units,$ms,$bytes,$queries,$ok,$fields,$status,$outputs]=$accepted[0];
            if(!$ok||$status!==200||!in_array($task,DigitalMind::TASKS,true))return false;
            $item=compact('id','at','task','units','ms','bytes','queries','status')+[
                'route'=>$route?'mcp':'api','parameters'=>$fields,'responseFields'=>$outputs,
                'expected'=>'ok','success'=>true,'verified'=>'signed_server_outcome','recovery'=>'none',
                'partition'=>hexdec(substr($id,0,4))%5===0?'validation':'train'];
            $insert=$portal->prepare("INSERT IGNORE INTO billcraft_admin_ai_experience
                (exp_id,task,source_kind,payload_json,created_at) VALUES (?,?,'live',?,NOW())");
            $insert->execute([$id,$task,json_encode($item,JSON_THROW_ON_ERROR)]);
            if(!$insert->rowCount())return false;
            unset($next['last']);
            $memory['mind']=$bundle['snapshot']['mind']=$next;
            $profile['memory_json']=json_encode($memory,JSON_THROW_ON_ERROR);
            $profile['experience_count']++;
            self::saveBundle($portal,$bundle);
            $portal->commit();
            return true;
        }finally{if($portal->inTransaction())$portal->rollBack();}
    }

    public static function recordVerifiedLiveLearning(
        PDO $companyDb,
        string $databaseName,
        string $financialYear,
        array $memory,
        array $acceptedReceipts,
        bool $learnBooks,
        array $scope,
        ?PDO $portalDbOverride = null
    ): array {
        if (!$acceptedReceipts && !$learnBooks) {
            return ['synced' => false, 'reason' => 'no_verified_delta'];
        }
        if (getenv('BILLCRAFT_AUTO_PROVISION') === '0' && $portalDbOverride === null) {
            return ['synced' => false, 'reason' => 'disabled'];
        }
        self::loadDependencies();

        // 1. Strict verification before trusting workspace learning for the central Admin DB:
        $mind = is_array($memory['mind'] ?? null) ? $memory['mind'] : [];
        if (!$mind) return ['synced'=>false,'reason'=>'missing_checkpoint'];
        if ($mind) {
            if (!hash_equals(DefenceStore::checkpoint($mind, $financialYear, $scope), (string)($memory['mindMac'] ?? ''))) {
                return ['synced' => false, 'reason' => 'checkpoint_mismatch'];
            }
            if (isset($mind['active']) && !DigitalMind::valid($mind['active'])) {
                return ['synced' => false, 'reason' => 'invalid_weights'];
            }
        }

        $portalDb = $portalDbOverride ?? bcPortalStorageDb();
        self::ensureSchema($portalDb);
        self::ensureSeedExtractedToAdminDb($portalDb);

        $revision = MindKnowledge::revision();
        $addedExp = 0;

        // Promote only the verified model and structural receipts. Per-workspace
        // snapshots contain private counters and must never enter the shared file.

        $portalDb->beginTransaction();
        try {
            $existing = self::loadBundle($portalDb);
            if ($acceptedReceipts) {
                $insExp = $portalDb->prepare('INSERT IGNORE INTO billcraft_admin_ai_experience (exp_id, task, source_kind, payload_json, created_at) VALUES (?, ?, ?, ?, NOW())');
                foreach ($acceptedReceipts as $row) {
                    if (!is_array($row) || count($row) < 13) {
                        continue;
                    }
                    [$v, $ts, $id, $task, $route, $units, $ms, $bytes, $queries, $ok, $fields, $status, $outputs] = $row;
                    $item = [
                        'id' => (string)$id,
                        'at' => (int)$ts,
                        'task' => (string)$task,
                        'route' => $route ? 'mcp' : 'api',
                        'units' => (int)$units,
                        'parameters' => is_array($fields) ? $fields : [],
                        'responseFields' => is_array($outputs) ? $outputs : [],
                        'ms' => (float)$ms,
                        'bytes' => (int)$bytes,
                        'queries' => (int)$queries,
                        'expected' => 'ok',
                        'status' => (int)$status,
                        'success' => (bool)$ok,
                        'verified' => 'signed_server_outcome',
                        'recovery' => $ok ? 'none' : ((int)$status === 429 ? 'backoff' : 'verify_before_retry'),
                        'partition' => !in_array((string)$task, DigitalMind::TASKS, true) ? 'context' : (hexdec(substr((string)$id, 0, 4)) % 5 === 0 ? 'validation' : 'train'),
                    ];
                    $insExp->execute([(string)$id, substr((string)$task, 0, 64), 'live', json_encode($item, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]);
                    if ($insExp->rowCount() > 0) {
                        ++$addedExp;
                    }
                }
            }

            if ($existing !== null && ($addedExp>0 || $learnBooks)) {
                $incMem = [
                    'avgMs' => (float)($memory['avgMs'] ?? 0),
                    'slowRate' => (float)($memory['slowRate'] ?? 0),
                    'pretrained' => true,
                    'brain' => is_array($memory['brain'] ?? null) ? $memory['brain'] : null,
                    'collections' => is_array($memory['collections'] ?? null) ? $memory['collections'] : [],
                    'apiActions' => is_array($memory['apiActions'] ?? null) ? $memory['apiActions'] : [],
                    'apiTransitions' => is_array($memory['apiTransitions'] ?? null) ? $memory['apiTransitions'] : [],
                    'mind' => $mind,
                ];
                $incomingStub = [
                    'format' => 2,
                    'plain' => true,
                    'tables' => [
                        'billcraft_micro_ai_memory' => [[
                            'financial_year' => (string)($existing['tables']['billcraft_micro_ai_memory'][0]['financial_year'] ?? $financialYear),
                            'scope_key' => 'global',
                            'experience_count' => (int)($memory['mind']['metrics']['samples'] ?? 0),
                            'capacity_tier' => 1,
                            'concurrency_limit' => 3,
                            'chunk_budget_ms' => 1500,
                            'prefetch_depth' => 1,
                            'memory_json' => json_encode($incMem, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                        ]],
                    ],
                    'security' => $existing['security'] ?? [],
                    'snapshot' => $existing['snapshot'] ?? [],
                ];
                $merged = self::mergeBundles($existing, $incomingStub);
                self::saveBundle($portalDb, $merged);
            }

            $statsRow = $portalDb->query("SELECT meta_json FROM billcraft_admin_ai_master WHERE slot_key='sync_stats' LIMIT 1")->fetchColumn();
            $prevStats = is_string($statsRow) ? (json_decode($statsRow, true) ?: []) : [];
            self::updateSyncStats($portalDb, [
                'lastLiveSyncAt' => date('Y-m-d H:i:s'),
                'liveSyncCount' => (int)($prevStats['liveSyncCount'] ?? 0) + 1,
            ]);
            $portalDb->commit();
        } catch (Throwable $e) {
            if ($portalDb->inTransaction()) {
                $portalDb->rollBack();
            }
            throw $e;
        }

        return ['synced' => true, 'addedExperiences' => $addedExp, 'revision' => $revision];
    }

    // Read-only diagnostics must not trigger seed extraction or key provisioning.
    public static function savedTraining(PDO $portalDb): ?array
    {
        $bundle = self::loadBundle($portalDb);
        $raw = $bundle['tables']['billcraft_micro_ai_memory'][0]['memory_json'] ?? '';
        $brain = json_decode($raw, true)['brain'] ?? null;
        if (!isset($brain['epochs'])) return null;
        return ['epoch'=>(int)$brain['epochs'],'episodes'=>(int)($brain['episodesTrained']??0)];
    }

    private static function loadBundle(PDO $portalDb): ?array
    {
        $lock=$portalDb->inTransaction()?' FOR UPDATE':'';
        $row=$portalDb->query("SELECT payload,payload_sha256 FROM billcraft_admin_ai_master WHERE slot_key='mind_bundle' LIMIT 1".$lock)->fetch(PDO::FETCH_ASSOC);
        return $row?self::decodeBundle($row):null;
    }

    private static function decodeBundle(array $row):array
    {
        if(!hash_equals($row['payload_sha256'],hash('sha256',$row['payload'])))
            throw new UnexpectedValueException('Master AI checksum mismatch.');
        $raw=@gzinflate($row['payload'],67108864);
        if(!is_string($raw))throw new UnexpectedValueException('Unreadable master AI.');
        return json_decode($raw,true,512,JSON_THROW_ON_ERROR);
    }

    private static function saveBundle(PDO $portalDb, array $bundle): void
    {
        $json = json_encode($bundle, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $compressed = gzdeflate($json, 5);
        if ($compressed === false) {
            throw new RuntimeException('Failed compressing master AI mind bundle.');
        }
        $sha = hash('sha256', $compressed);
        $stmt = $portalDb->prepare("INSERT INTO billcraft_admin_ai_master (slot_key, payload, payload_sha256, meta_json, updated_at)
            VALUES ('mind_bundle', ?, ?, NULL, NOW())
            ON DUPLICATE KEY UPDATE payload=VALUES(payload), payload_sha256=VALUES(payload_sha256), updated_at=NOW()");
        $stmt->execute([$compressed, $sha]);
        BrowserLearning::publish($portalDb,$bundle['tables']['billcraft_micro_ai_memory'][0]);
    }

    private static function updateSyncStats(PDO $portalDb, array $patch): void
    {
        $raw = $portalDb->query("SELECT meta_json FROM billcraft_admin_ai_master WHERE slot_key='sync_stats' LIMIT 1")->fetchColumn();
        $cur = is_string($raw) ? (json_decode($raw, true) ?: []) : [];
        $next = array_merge($cur, $patch);
        $json = json_encode($next, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $stmt = $portalDb->prepare("INSERT INTO billcraft_admin_ai_master (slot_key, payload, payload_sha256, meta_json, updated_at)
            VALUES ('sync_stats', '', '', ?, NOW())
            ON DUPLICATE KEY UPDATE meta_json=VALUES(meta_json), updated_at=NOW()");
        $stmt->execute([$json]);
    }

    private static function mergeBundles(array $base, array $incoming): array
    {
        $baseRow = $base['tables']['billcraft_micro_ai_memory'][0] ?? [];
        $incRow = $incoming['tables']['billcraft_micro_ai_memory'][0] ?? [];
        $baseMem = json_decode((string)($baseRow['memory_json'] ?? '{}'), true) ?: [];
        $incMem = json_decode((string)($incRow['memory_json'] ?? '{}'), true) ?: [];

        // 1. Merge brain cleanly (keep highest epochs / trained episodes).
        $bBrain = is_array($baseMem['brain'] ?? null) ? $baseMem['brain'] : [];
        $iBrain = is_array($incMem['brain'] ?? null) ? $incMem['brain'] : [];
        if ((int)($iBrain['epochs'] ?? 0) >= (int)($bBrain['epochs'] ?? 0) && $iBrain) {
            $baseMem['brain'] = array_merge($bBrain, $iBrain);
        }

        // 2. Merge collections, apiActions, apiTransitions additively.
        foreach (['collections', 'apiActions', 'apiTransitions'] as $k) {
            if (!empty($incMem[$k]) && is_array($incMem[$k])) {
                $baseMem[$k] = array_merge((array)($baseMem[$k] ?? []), $incMem[$k]);
            }
        }

        // 3. Merge DigitalMind weights only if incoming active weights are valid & equally/more experienced or base lacked them.
        $bMind = is_array($baseMem['mind'] ?? null) ? $baseMem['mind'] : [];
        $iMind = is_array($incMem['mind'] ?? null) ? $incMem['mind'] : [];
        if ($iMind) {
            $bCases = (array)($bMind['cases'] ?? []);
            $iCases = (array)($iMind['cases'] ?? []);
            $bGraph = (array)($bMind['graph'] ?? []);
            $iGraph = (array)($iMind['graph'] ?? []);
            $bVerified = (int)($bMind['metrics']['verified'] ?? 0);
            $iVerified = (int)($iMind['metrics']['verified'] ?? 0);
            $iPromoted = (($iMind['metrics']['decision'] ?? '') === 'promoted');
            if ((!isset($bMind['active']) && isset($iMind['active']) && DigitalMind::valid($iMind['active']))
                || (($iVerified > $bVerified || ($iPromoted && $iVerified === $bVerified && ($iMind['serial']??0)>($bMind['serial']??0))) && isset($iMind['active']) && DigitalMind::valid($iMind['active']))) {
                $bMind = array_merge($bMind, $iMind);
            }
            foreach($iCases as $key=>$case){
                if(!isset($bCases[$key])||($case['at']??0)>($bCases[$key]['at']??0))$bCases[$key]=$case;
            }
            foreach($iGraph as $edge=>$count){
                if(is_numeric($count))$bGraph[$edge]=max((int)($bGraph[$edge]??0),(int)$count);
            }
            $bMind['cases']=$bCases;
            $bMind['graph']=$bGraph;
            $bMind['serial'] = max((int)($bMind['serial'] ?? 0), (int)($iMind['serial'] ?? 0));
            $bMetrics = (array)($bMind['metrics'] ?? []);
            $iMetrics = (array)($iMind['metrics'] ?? []);
            foreach (['samples', 'batches', 'promotions', 'verified', 'queries'] as $mk) {
                $bMetrics[$mk] = max((int)($bMetrics[$mk] ?? 0), (int)($iMetrics[$mk] ?? 0));
            }
            $bMind['metrics'] = $bMetrics;
            $bMind['sourceRevision'] = MindKnowledge::revision();
            $baseMem['mind'] = $bMind;
        }
        unset($baseMem['mindMac'], $baseMem['enteredDatabase'], $baseMem['countCache']);
        if ($baseRow) {
            $baseRow['memory_json'] = json_encode($baseMem, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            $baseRow['experience_count'] = max((int)($baseRow['experience_count'] ?? 0), (int)($baseMem['mind']['metrics']['samples'] ?? 0));
            $base['tables']['billcraft_micro_ai_memory'] = [$baseRow];
        }

        // 4. Merge LiveMind structural tables across all financial years and slots (including global chat_aliases).
        foreach (['ai_knowledge', 'ai_command_memory', 'ai_workflow_memory', 'ai_calculation_memory'] as $tName) {
            $incRows = $incoming['tables'][$tName] ?? null;
            if (!is_array($incRows) || !$incRows) {
                continue;
            }
            $indexed = [];
            foreach ((array)($base['tables'][$tName] ?? []) as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $key = (string)($row['financial_year'] ?? '') . '|' . (string)($row['mind_slot'] ?? '');
                $indexed[$key] = $row;
            }
            foreach ($incRows as $incT) {
                if (!is_array($incT)) {
                    continue;
                }
                $key = (string)($incT['financial_year'] ?? '') . '|' . (string)($incT['mind_slot'] ?? '');
                $baseT = $indexed[$key] ?? null;
                if (!is_array($baseT)) {
                    $indexed[$key] = $incT;
                    continue;
                }
                $bPay = json_decode((string)($baseT['mind_payload'] ?? '{}'), true);
                $iPay = json_decode((string)($incT['mind_payload'] ?? '{}'), true);
                if (is_array($bPay) && is_array($iPay)) {
                    $mergedPay = self::mergeAssociativeDeep($bPay, $iPay);
                    $baseT['mind_payload'] = json_encode($mergedPay, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                    $indexed[$key] = $baseT;
                }
            }
            $base['tables'][$tName] = array_values($indexed);
        }
        foreach(['brain','mind','collections','apiActions','apiTransitions'] as $part)
            if(!empty($baseMem[$part]))$base['snapshot'][$part]=$baseMem[$part];
        return $base;
    }

    private static function mergeAssociativeDeep(array $base, array $incoming): array
    {
        foreach ($incoming as $k => $v) {
            if (is_array($v) && isset($base[$k]) && is_array($base[$k]) && !array_is_list($v) && !array_is_list($base[$k])) {
                $base[$k] = self::mergeAssociativeDeep($base[$k], $v);
            } else {
                $base[$k] = $v;
            }
        }
        return $base;
    }

    private static function loadDependencies(): void
    {
        require_once __DIR__ . '/SecurityMind.php';
        require_once __DIR__ . '/micro_ai_api.php';
        require_once __DIR__ . '/AiTransferVault.php';
    }
}
