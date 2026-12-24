<?php
declare(strict_types=1);
/* Copyright (c) 2026 BillCraft Pro. All Rights Reserved. Proprietary License: Personal device use only; publishing, redistribution, or selling is prohibited (see ../LICENSE.txt). */

/**
 * Dedicated Backend Engine for BillCraft Pro Self-Learning Micro-AI & MCP Server.
 * Kept separate from api.php to keep core API lean and modular.
 */
if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg' && !defined('BILLCRAFT_INTERNAL')) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    exit('{"ok":false,"error":"Forbidden"}');
}

require_once __DIR__.'/mcp-query.php';
require_once __DIR__.'/DigitalMind.php';
require_once __DIR__.'/LiveMind.php';
require_once __DIR__.'/DefenceStore.php';
require_once __DIR__.'/AiDiagnostics.php';
require_once __DIR__.'/BrowserLearning.php';
require_once __DIR__.'/AutonomousIntelligence.php';

function bcMicroAiToolCatalog(bool $isAdmin): array
{
    $tools = [
        ['name'=>'db.report','category'=>'read','mutates'=>false,
         'description'=>'Current FY stored-row count, sum, avg, min or max. Choose collection, field, group, exact where filters and limit (1–50).'],
        [
            'name'=>'chat.ask', 'category'=>'chat', 'mutates'=>false,
            'description'=>'Single request only. Answer a question or stage an unsaved draft for review.'
        ],
        [
            'name' => 'db.paginate',
            'category' => 'pagination',
            'mutates' => false,
            'description' => 'Adaptive server-side pagination for any BillCraft collection with optional next-page prefetch.'
        ],
        [
            'name' => 'db.record',
            'category' => 'record',
            'mutates' => false,
            'description' => 'Fetch a single enriched record with live settlement/invoice status parity for load_record.'
        ],
        [
            'name' => 'db.paginate_batch',
            'category' => 'pagination',
            'mutates' => false,
            'description' => 'Split and fetch multiple collection pages concurrently in a single MySQL snapshot.'
        ],
        [
            'name' => 'db.search',
            'category' => 'search',
            'mutates' => false,
            'description' => 'Fast indexed lookup across customers, products, suppliers, and expenses.'
        ],
        [
            'name' => 'calc.split_summary',
            'category' => 'calculation',
            'mutates' => false,
            'description' => 'Run requested calculation slices (cards, pnl, gst, stock, receivables, payables, tds, counts) independently.'
        ],
        [
            'name' => 'queue.status',
            'category' => 'queue',
            'mutates' => false,
            'description' => 'Inspect delta state, recalculation progress, search index queue, and report cache health.'
        ],
        [
            'name' => 'optimize.diagnose',
            'category' => 'optimizer',
            'mutates' => false,
            'description' => 'Profile database row counts, index readiness, cache freshness, and adaptive page sizes.'
        ],
        [
            'name' => 'learn.profile',
            'category' => 'learning',
            'mutates' => false,
            'description' => 'Read the persistent self-learning AI memory, capacity tier, and per-collection tuned policies.'
        ],
        [
            'name' => 'api.migration_report',
            'category' => 'migration',
            'mutates' => false,
            'description' => 'Inspect API-to-MCP observation coverage, action readiness scores, and Markov transition patterns.'
        ],
        [
            'name' => 'reason.ask',
            'category' => 'reasoning',
            'mutates' => false,
            'description' => 'Analyze a business question in English/Hindi/Hinglish with multi-step database-grounded reasoning.'
        ],
        [
            'name' => 'data.manage',
            'category' => 'data_management',
            'mutates' => true,
            'description' => 'Actively manage connected DB data using reasoning: check deltas, search indexes, caches, low stock, overdue bills, and heal safely.'
        ],
        [
            'name' => 'ai.plan',
            'category' => 'reasoning',
            'mutates' => false,
            'description' => 'Decompose a complex goal into ordered subtasks with dependencies, permissions, validation conditions, and safe checkpoints.'
        ],
        [
            'name' => 'ai.reconcile',
            'category' => 'calculation',
            'mutates' => false,
            'description' => 'Read-only cross-module financial reconciliation across invoices, purchases, stock, bank/cash, GST, P&L, trial balance, and balance sheet.'
        ],
        [
            'name' => 'ai.diagnose_minds',
            'category' => 'optimizer',
            'mutates' => false,
            'description' => 'Run autonomous self-diagnosis across MCP AI and Security AI internals, resource budgets, and recovery options.'
        ],
        [
            'name' => 'ai.capabilities',
            'category' => 'learning',
            'mutates' => false,
            'description' => 'Inspect technical capabilities, API/admin boundaries, and explicit operational limitations.'
        ],
    ];
    if ($isAdmin) {
        $tools[] = [
            'name' => 'optimize.auto_heal',
            'category' => 'optimizer',
            'mutates' => true,
            'description' => 'Run bounded non-blocking DB optimization: repair rollups, prune stale cache, advance 1 search-index micro-batch, and warm dashboard cards.'
        ];
        $tools[] = [
            'name' => 'calc.recalc_micro_slice',
            'category' => 'calculation',
            'mutates' => true,
            'description' => 'Advance delta projection recalculation by one bounded micro-slice (~250ms budget).'
        ];
        $tools[] = [
            'name' => 'learn.sample',
            'category' => 'learning',
            'mutates' => false,
            'description' => 'Measure up to four tables for owner-initiated training.'
        ];
        $tools[] = [
            'name' => 'learn.record',
            'category' => 'learning',
            'mutates' => true,
            'description' => 'Persist telemetry observations into MySQL AI memory to evolve capacity tier and collection policies.'
        ];
    }
    foreach($tools as $i=>$row) $tools[$i]['contract']=MindKnowledge::contract($row['name']);
    return $tools;
}

function bcMicroAiCollectionCounts(PDO $pdo, string $financialYear): array
{
    $parts = [];
    foreach (BILLCRAFT_TABLES as $domain=>$table) {
        $parts[] = 'SELECT ' . $pdo->quote($domain) . ' AS domain, COUNT(*) AS n FROM ' .
            quoteColumn($table) . ' WHERE financial_year=' . $pdo->quote($financialYear);
    }
    $counts = array_map('intval', $pdo->query(implode(' UNION ALL ', $parts))->fetchAll(PDO::FETCH_KEY_PAIR));
    return $counts;
}

function bcMicroAiRecommendPageSize(int $rows): int
{
    if ($rows >= 250000) return 10;
    if ($rows >= 50000) return 15;
    if ($rows >= 5000) return 20;
    return 25;
}

require_once __DIR__.'/AiPreferences.php';
require_once __DIR__.'/ChatReview.php';

function bcAiScope(string $fy): string
{
    $host = $_SESSION['billcraft_mysql_server_config'] ?? [];
    $account = (int)($_SESSION['bc_portal_account_id'] ?? 0);
    $database = $_SESSION['billcraft_mysql_database'] ?? '';
    if (!$account || !$database || empty($host['host'])) throw new RuntimeException('Workspace identity required.');
    return hash('sha256', json_encode([$account, strtolower($host['host']), (int)($host['port'] ?? 3306),
        $host['user'] ?? '', $database, $fy], JSON_THROW_ON_ERROR));
}

// Company connections are only used for business queries. Never fall back to them.
function bcAiStorage(): PDO
{
    static $ready = false;
    $pdo = bcPortalStorageDb();
    if ($ready) return $pdo;
    if ($pdo->inTransaction()) throw new LogicException('Initialize AI storage before learning.');
    ChatReview::ensure($pdo);
    BrowserLearning::ensure($pdo);
    $pdo->exec("CREATE TABLE IF NOT EXISTS billcraft_admin_ai_profiles (
        financial_year VARCHAR(10) NOT NULL,
        scope_key VARCHAR(64) NOT NULL,
        experience_count BIGINT UNSIGNED NOT NULL DEFAULT 0,
        capacity_tier TINYINT UNSIGNED NOT NULL DEFAULT 1,
        concurrency_limit TINYINT UNSIGNED NOT NULL DEFAULT 4,
        chunk_budget_ms INT UNSIGNED NOT NULL DEFAULT 300,
        prefetch_depth TINYINT UNSIGNED NOT NULL DEFAULT 1,
        memory_json LONGTEXT NOT NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (financial_year, scope_key)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS billcraft_admin_ai_events (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        scope_key CHAR(64) NOT NULL,
        flow_stage VARCHAR(32) NOT NULL,
        action_name VARCHAR(64) NOT NULL,
        reasoning_note VARCHAR(500) NOT NULL,
        latency_ms DECIMAL(10,2) NOT NULL DEFAULT 0,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_fy_id (scope_key, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $ready = true;
    return $pdo;
}

function bcMicroAiLogEvent(PDO $pdo, string $financialYear, string $flowStage, string $actionName, string $note, float $ms = 0.0): void
{
    try {
        $pdo = bcAiStorage();
        $financialYear = bcAiScope($financialYear);
        $stage = mb_substr($flowStage, 0, 32, 'UTF-8');
        $act = mb_substr($actionName, 0, 64, 'UTF-8');
        $msg = mb_substr($note, 0, 500, 'UTF-8');
        $ins = $pdo->prepare('INSERT INTO billcraft_admin_ai_events (scope_key, flow_stage, action_name, reasoning_note, latency_ms) VALUES (?, ?, ?, ?, ?)');
        $ins->execute([$financialYear, $stage, $act, $msg, round(max(0.0, $ms), 2)]);

        $cutoffStmt = $pdo->prepare('SELECT id FROM billcraft_admin_ai_events WHERE scope_key = ? ORDER BY id DESC LIMIT 1 OFFSET 200');
        $cutoffStmt->execute([$financialYear]);
        $cutoffId = $cutoffStmt->fetchColumn();
        if ($cutoffId !== false && (int)$cutoffId > 0) {
            $del = $pdo->prepare('DELETE FROM billcraft_admin_ai_events WHERE scope_key = ? AND id <= ?');
            $del->execute([$financialYear, (int)$cutoffId]);
        }
    } catch (Throwable $ignored) {}
}

function bcMicroAiRecentEvents(PDO $pdo, string $financialYear, int $limit = 15): array
{
    try {
        $pdo = bcAiStorage();
        $financialYear = bcAiScope($financialYear);
        $lim = max(1, min(50, $limit));
        $stmt = $pdo->prepare("SELECT flow_stage AS stage, action_name AS action, reasoning_note AS note, latency_ms AS ms, DATE_FORMAT(created_at, '%H:%i:%s') AS at FROM billcraft_admin_ai_events WHERE scope_key = ? ORDER BY id DESC LIMIT {$lim}");
        $stmt->execute([$financialYear]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $ignored) {
        return [];
    }
}

function bcMicroAiComputeCapacity(int $totalRecords, float $avgMs, float $slowRate): array
{
    if ($totalRecords >= 500000) {
        $tier = 5; $label = 'Hyper-Scale'; $concurrency = 6; $budget = 650; $prefetch = 2; $maxBatch = 16;
    } elseif ($totalRecords >= 150000) {
        $tier = 4; $label = 'Enterprise'; $concurrency = 6; $budget = 550; $prefetch = 2; $maxBatch = 16;
    } elseif ($totalRecords >= 25000) {
        $tier = 3; $label = 'Scale'; $concurrency = 5; $budget = 450; $prefetch = 2; $maxBatch = 12;
    } elseif ($totalRecords >= 1000) {
        $tier = 2; $label = 'Growth'; $concurrency = 4; $budget = 350; $prefetch = 2; $maxBatch = 10;
    } else {
        $tier = 1; $label = 'Starter'; $concurrency = 3; $budget = 250; $prefetch = 1; $maxBatch = 8;
    }

    if ($slowRate > 0.15 || $avgMs > 650) {
        $concurrency = max(2, $concurrency - 2);
        $budget = max(200, (int)round($budget * 0.65));
        $prefetch = min($prefetch, 1);
    } elseif ($avgMs > 350) {
        $concurrency = max(3, $concurrency - 1);
    }

    return [
        'capacityTier' => $tier,
        'capacityLabel' => $label,
        'concurrencyLimit' => $concurrency,
        'chunkBudgetMs' => $budget,
        'prefetchDepth' => $prefetch,
        'maxBatchTasks' => $maxBatch,
    ];
}

function bcMicroAiMaturityLevel(int $experienceCount): array
{
    if ($experienceCount >= 800) return ['level' => 5, 'label' => 'Autonomous'];
    if ($experienceCount >= 250) return ['level' => 4, 'label' => 'Self-Optimizing'];
    if ($experienceCount >= 80) return ['level' => 3, 'label' => 'Tuned'];
    if ($experienceCount >= 20) return ['level' => 2, 'label' => 'Adapting'];
    return ['level' => 1, 'label' => 'Observing'];
}

function bcMicroAiPretrainedProfile(): ?array
{
    static $cached = false;
    if ($cached !== false) return $cached;
    $path = __DIR__ . '/billcraft-micro-pretrained.json';
    if (!is_file($path)) {
        $cached = null;
        return null;
    }
    $raw = @file_get_contents($path);
    $decoded = is_string($raw) ? json_decode($raw, true) : null;
    $cached = is_array($decoded) ? $decoded : null;
    return $cached;
}

function bcMicroAiApiBlueprint(): array
{
    return [
        'load_counts' => ['mcpTool' => 'calc.split_summary', 'category' => 'read', 'directShift' => true, 'minSamples' => 2],
        'search_suggestions' => ['mcpTool' => 'db.search', 'category' => 'read', 'directShift' => true, 'minSamples' => 2],
        'load_record' => ['mcpTool' => 'db.record', 'category' => 'read', 'directShift' => true, 'minSamples' => 2],
        'load_page' => ['mcpTool' => 'db.paginate', 'category' => 'read', 'directShift' => false, 'minSamples' => 3],
        'dashboard_metrics' => ['mcpTool' => 'calc.split_summary', 'category' => 'report', 'directShift' => false, 'minSamples' => 3],
        'get_pnl' => ['mcpTool' => 'calc.split_summary', 'category' => 'report', 'directShift' => false, 'minSamples' => 3],
        'get_gst_summary' => ['mcpTool' => 'calc.split_summary', 'category' => 'report', 'directShift' => false, 'minSamples' => 3],
        'get_stock_valuation' => ['mcpTool' => 'calc.split_summary', 'category' => 'report', 'directShift' => false, 'minSamples' => 3],
        'get_tds_summary' => ['mcpTool' => 'calc.split_summary', 'category' => 'report', 'directShift' => false, 'minSamples' => 3],
        'system_health' => ['mcpTool' => 'optimize.diagnose', 'category' => 'ops', 'directShift' => false, 'minSamples' => 2],
        'ai_chat' => ['mcpTool' => 'chat.ask', 'category' => 'ai', 'directShift' => false, 'minSamples' => 3],
    ];
}

function bcMicroAiMigrationSummary(array $memory): array
{
    $apiActions = is_array($memory['apiActions'] ?? null) ? $memory['apiActions'] : [];
    $observed = count($apiActions);
    $mapped = 0;
    $ready = 0;
    $routed = 0;
    $assisted = 0;
    $readinessSum = 0.0;
    foreach ($apiActions as $row) {
        if (!is_array($row)) continue;
        if (!empty($row['mcpTool'])) $mapped++;
        $score = (float)($row['readinessScore'] ?? 0);
        $readinessSum += $score;
        if ($score >= 75) $ready++;
        $routed += (int)($row['mcpRoutedCalls'] ?? 0);
        $assisted += (int)($row['assistedCalls'] ?? 0);
    }
    return [
        'observedActions' => $observed,
        'mcpMappedActions' => $mapped,
        'mcpReadyActions' => $ready,
        'mcpRoutedCalls' => $routed,
        'assistedCalls' => $assisted,
        'readinessPct' => $observed > 0 ? round($readinessSum / $observed, 1) : 0.0,
    ];
}

function bcMindCurrentPolicy(?array $memory,string $fy): ?array
{
    if(!$memory || !isset($memory['mind']))return $memory;
    if(($memory['mind']['sourceRevision']??null)===MindKnowledge::revision()){
        try{
            $valid=hash_equals(DefenceStore::checkpoint($memory['mind'],$fy,$_SESSION??[]),(string)($memory['mindMac']??''));
        }catch(Throwable){$valid=false;}
        if($valid)return $memory;
        $GLOBALS['bc_pending_security_signals'][]='model_quarantine';
        $memory['quarantine']=['at'=>time(),'cause'=>'unverified checkpoint'];
    }
    unset($memory['mind'],$memory['mindMac']);
    unset($memory['apiActions'],$memory['apiTransitions'],$memory['collections'],$memory['brain']);
    return $memory;
}

function bcMicroAiLoadProfile(PDO $pdo, string $financialYear, array $counts = []): array
{
    // Private checkpoints are optional for reads. Never sign or overwrite a
    // model while the installation key is unavailable.
    $row = false;
    $store = bcAiStorage();
    $ready = DefenceStore::readyForLearning($store);
    if ($ready) {
        try {
            bcAiInitializeProfile($financialYear);
            $stmt = $store->prepare('SELECT experience_count, capacity_tier, concurrency_limit, chunk_budget_ms, prefetch_depth, memory_json, updated_at FROM billcraft_admin_ai_profiles WHERE financial_year = ? AND scope_key = ? LIMIT 1');
            $stmt->execute([$financialYear, bcAiScope($financialYear)]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (DefenceStorageUnavailable) {
            $ready = false;
        }
    }
    $memory = is_array($row) ? json_decode((string)($row['memory_json'] ?? ''), true) : null;
    $pretrained = null;
    $memory=bcMindCurrentPolicy(is_array($memory)?$memory:null,$financialYear);
    if (!is_array($memory)) {
        $pretrained = bcMicroAiPretrainedProfile();
        $memory = [
            'collections' => is_array($pretrained['collections'] ?? null) ? $pretrained['collections'] : [],
            'learningLog' => is_array($pretrained['learningLog'] ?? null) ? $pretrained['learningLog'] : [],
            'avgMs' => (float)($pretrained['avgMs'] ?? 0.0),
            'slowRate' => 0.0,
            'pretrained' => $pretrained !== null,
            'trainedOn' => $pretrained['trainedOn'] ?? null,
            'brain' => $pretrained['brain'] ?? null,
        ];
    }
    // A new language classifier must not inherit a previous build's score.
    if (is_array($memory['brain'] ?? null)) {
        $memory['brain']['intentAccuracyPct'] = bcMicroAiPretrainedProfile()['brain']['intentAccuracyPct'] ?? null;
    }
    $memory['collections'] = is_array($memory['collections'] ?? null) ? $memory['collections'] : [];
    $memory['learningLog'] = is_array($memory['learningLog'] ?? null) ? $memory['learningLog'] : [];
    $memory['apiActions'] = is_array($memory['apiActions'] ?? null) ? $memory['apiActions'] : [];
    $memory['apiTransitions'] = is_array($memory['apiTransitions'] ?? null) ? $memory['apiTransitions'] : [];

    $totalRecords = $counts ? array_sum($counts) : (int)($memory['lastTotalRecords'] ?? 0);
    $cap = bcMicroAiComputeCapacity($totalRecords, (float)($memory['avgMs'] ?? 0.0), (float)($memory['slowRate'] ?? 0.0));
    $exp = is_array($row) ? (int)($row['experience_count'] ?? 0) : (int)($pretrained['experienceCount'] ?? 0);
    $maturity = bcMicroAiMaturityLevel($exp);

    $topCollections = [];
    foreach ($memory['collections'] as $col => $colStats) {
        if (!is_array($colStats)) continue;
        $topCollections[$col] = (int)($colStats['accessCount'] ?? 0);
    }
    arsort($topCollections);
    $mind=is_array($memory['mind']??null)?$memory['mind']:[];
    $mind['liveChanges']=$memory['liveChanges']??[];

    return [
        'defenceOnline' => $ready,
        'financialYear' => $financialYear,
        'accountingDays' => array_map(static fn($metric)=>$metric['active'], $memory['accounting']['metrics']??[]),
        'collectionCounts' => $counts,
        'experienceCount' => $exp,
        'learningLevel' => $maturity['level'],
        'learningLabel' => $maturity['label'],
        'capacityTier' => $cap['capacityTier'],
        'capacityLabel' => $cap['capacityLabel'],
        'concurrencyLimit' => $cap['concurrencyLimit'],
        'chunkBudgetMs' => $cap['chunkBudgetMs'],
        'prefetchDepth' => $cap['prefetchDepth'],
        'maxBatchTasks' => $cap['maxBatchTasks'],
        'avgMs' => round((float)($memory['avgMs'] ?? 0.0), 2),
        'collections' => $memory['collections'],
        'apiActions' => $memory['apiActions'],
        'apiTransitions' => $memory['apiTransitions'],
        'mcpMigration' => bcMicroAiMigrationSummary($memory),
        'digitalMind' => DigitalMind::view($mind),
        'brain' => $memory['brain'] ?? null,
        'topCollections' => array_keys(array_slice($topCollections, 0, 4, true)),
        'learningLog' => array_slice($memory['learningLog'], 0, 12),
        'updatedAt' => $row['updated_at'] ?? null,
    ];
}

function bcMicroAiStepPageSize(int $current, int $direction, int $rowCount): int
{
    $ladder = $rowCount >= 50000 ? [10, 15, 20, 25] : [10, 15, 20, 25, 35, 50];
    $idx = array_search($current, $ladder, true);
    if ($idx === false) {
        $idx = 0;
        foreach ($ladder as $i => $val) {
            if ($val <= $current) $idx = $i;
        }
    }
    $nextIdx = max(0, min(count($ladder) - 1, $idx + $direction));
    return $ladder[$nextIdx];
}

// Fit weekly levels from closed days only. Revision changes rebuild the small
// aggregate model so corrections and deletions never count twice.
function bcBookFit(array $daily, string $end): array
{
    $models = [];
    foreach ($daily as $name=>$series) {
        if (!$series) continue;
        ksort($series);
        $first = array_key_first($series);
        $days = (int)(new DateTimeImmutable($first))->diff(new DateTimeImmutable($end))->days + 1;
        $weeks = intdiv($days,7);
        $levels = [];
        $active = 0;
        foreach ($series as $date=>$value) {
            if ($value != 0) $active++;
        }
        $cursor = new DateTimeImmutable($end);
        for ($i=0;$i<$weeks;$i++) {
            $sum=0;
            for ($d=0;$d<7;$d++) {
                $sum += $series[$cursor->format('Y-m-d')] ?? 0;
                $cursor=$cursor->modify('-1 day');
            }
            $levels[]=round($sum,2);
        }
        // Exponential smoothing gives more weight to recent complete weeks.
        $level=null;
        foreach (array_reverse($levels) as $v) {
            $level=$level===null ? $v : 0.35*$v + 0.65*$level;
        }
        $models[$name]=['days'=>$days,'active'=>$active,'weeks'=>$weeks,
            'recent'=>$levels[0]??null,'previous'=>$levels[1]??null,
            'estimate'=>$weeks>=4 && $active>=7 ? round($level,2) : null];
    }
    return $models;
}

function bcBookLearn(PDO $pdo,string $fy,?array $old): ?array
{
    $year=(int)substr($fy,3,4);
    $start=sprintf('%04d-04-01',$year);
    $end=min(date('Y-m-d',strtotime('yesterday')),sprintf('%04d-03-31',$year+1));
    if ($start>$end) return null;
    $q=$pdo->prepare('SELECT revision,initialized,projection_version FROM billcraft_delta_state WHERE financial_year=?');
    $q->execute([$fy]);
    $state=$q->fetch(PDO::FETCH_ASSOC);
    if (!$state || !(int)$state['initialized'] || (int)$state['projection_version']<BILLCRAFT_DELTA_PROJECTION_VERSION) return null;
    $key='weekly-v1:'.$fy.':'.$end.':'.$state['revision'].':'.$state['projection_version'];
    if (($old['key']??null)===$key) return $old;
    $params=[$fy,$start,$end];
    foreach (['sales_total','operating_expense','purchase_cost','output_gst'] as $metric) {
        array_push($params,bcMasterGroupForMetric($metric),$metric);
    }
    $q=$pdo->prepare("SELECT metric_name,dimension_val,metric_value FROM billcraft_master_totals
        WHERE financial_year=? AND bucket_name='date' AND dimension_val BETWEEN ? AND ?
        AND (card_group,metric_name) IN ((?,?),(?,?),(?,?),(?,?))");
    $q->execute($params);
    $daily=[];
    while ($row=$q->fetch(PDO::FETCH_ASSOC)) {
        $day=$row['dimension_val'];
        if (!preg_match('/^\d{4}-\d\d-\d\d$/D',$day)) continue;
        $daily[$row['metric_name']][$day]=(float)$row['metric_value'];
    }
    return ['key'=>$key,'end'=>$end,'metrics'=>bcBookFit($daily,$end)];
}

function bcBookAnswer(PDO $pdo,string $fy,string $text): ?string
{
    if (!preg_match('/\b(?:trend|forecast|prediction|andaza|anumaan)\b|रुझान|अनुमान|ट्रेंड/iu',$text)) return null;
    $names=['sales_total'=>['बिक्री','sales?|bikri|बिक्री'],
        'operating_expense'=>['परिचालन खर्च','expenses?|kharch[a]?|खर्च'],
        'purchase_cost'=>['खरीद लागत','purchases?|kharid|खरीद'],
        'output_gst'=>['आउटपुट GST','gst|जीएसटी']];
    $requested=[];
    foreach ($names as $metric=>[$label,$pattern]) {
        if (preg_match('/'.$pattern.'/iu',$text)) $requested[$metric]=$label;
    }
    if (!$requested) return 'किसका रुझान चाहिए? बिक्री, खर्च, खरीद या आउटपुट GST लिखें।';
    $q=bcAiStorage()->prepare("SELECT memory_json FROM billcraft_admin_ai_profiles WHERE financial_year=? AND scope_key=?");
    $q->execute([$fy,bcAiScope($fy)]);
    $memory=json_decode((string)$q->fetchColumn(),true);
    $model=bcBookLearn($pdo,$fy,$memory['accounting']??null);
    if (!$model) return 'इस वित्त वर्ष के पूरे दिनों के टोटल उपलब्ध नहीं हैं।';
    $currency=(string)(loadRecordTable($pdo,BILLCRAFT_TABLES['settings'],$fy)[0]['currency']??'INR');
    $money=static fn($n)=>$currency.' '.number_format($n,2);
    $lines=[$fy.' · '.$model['end'].' तक के पूरे दिन'];
    foreach ($requested as $metric=>$label) {
        $m=$model['metrics'][$metric]??null;
        if (!$m || $m['weeks']<2) {
            $lines[]=$label.' — तुलना के लिए कम से कम 14 दिनों का इतिहास चाहिए।';
            continue;
        }
        $lines[]=$label.' — अंतिम 7 दिन '.$money($m['recent']).', उससे पहले के 7 दिन '.$money($m['previous']);
        if ($m['estimate']===null) {
            $lines[]='अनुमान के लिए 4 सप्ताह और कम से कम 7 दिनों की गतिविधि चाहिए।';
        } elseif ($model['end']===date('Y-m-d',strtotime('yesterday'))) {
            $lines[]='अगले 7 दिनों का अनुमान '.$money($m['estimate']).' ('.$m['weeks'].' सप्ताह के भारित औसत से)।';
        } else {
            $lines[]='साप्ताहिक भारित औसत '.$money($m['estimate']);
        }
    }
    return implode("\n",$lines);
}

function bcMicroAiRecordLearning(PDO $pdo, string $financialYear, array $observations, array $counts = [], ?array $brainUpdate = null, bool $learnBooks = false, array $receipts=[]): array
{
    $store = bcAiStorage();
    if (!DefenceStore::readyForLearning($store)) return ['learningDeferred'=>true,'reason'=>'defence_offline'];
    $options = AiPreferences::central($store)['options'];
    if (!$options['learning']) return ['learningDeferred'=>true];
    if (!$options['businessLearning']) $receipts = [];
    $learnBooks = $learnBooks && $options['bookLearning'];
    $obsList = array_slice($observations, 0, 40);
    if(LiveMind::busy($pdo))return ['learningDeferred'=>true];
    $secMode='normal';
    if(function_exists('bcPortalDb')){
        try{
            $portal=bcPortalDb(2);
            $lc=(int)$portal->query("SELECT COALESCE(SUM(event_count),0) FROM billcraft_security_events WHERE action_key='targeted_rate_limit' AND last_seen >= UTC_TIMESTAMP() - INTERVAL 1 HOUR")->fetchColumn();
            if($lc>=12)$secMode='containment';elseif($lc>=3)$secMode='elevated';
        }catch(Throwable){}
    }
    $budget=AdaptiveResourceBudgeter::allocate(['securityMode'=>$secMode]);
    if(!$budget['mcpTraining']['allowed'])return ['learningDeferred'=>true,'reason'=>$budget['mcpTraining']['deferReason']];

    bcAiInitializeProfile($financialYear);
    $started=hrtime(true);

    $store->beginTransaction();
    try {
        $stmt = bcAiStorage()->prepare('SELECT experience_count, capacity_tier, memory_json FROM billcraft_admin_ai_profiles WHERE financial_year = ? AND scope_key = ? FOR UPDATE');
        $stmt->execute([$financialYear, bcAiScope($financialYear)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $memory = is_array($row) ? json_decode((string)($row['memory_json'] ?? ''), true) : null;
        $memory=bcMindCurrentPolicy(is_array($memory)?$memory:null,$financialYear);
        if (!is_array($memory)) {
            $pretrained = bcMicroAiPretrainedProfile();
            $exp = (int)($pretrained['experienceCount'] ?? 0);
            $prevTier = (int)($pretrained['capacityTier'] ?? 1);
            $memory = [
                'collections' => is_array($pretrained['collections'] ?? null) ? $pretrained['collections'] : [],
                'learningLog' => is_array($pretrained['learningLog'] ?? null) ? $pretrained['learningLog'] : [],
                'avgMs' => (float)($pretrained['avgMs'] ?? 0.0),
                'slowRate' => 0.0,
                'pretrained' => $pretrained !== null,
                'brain' => $pretrained['brain'] ?? null,
            ];
        } else {
            $exp = (int)($row['experience_count'] ?? 0);
            $prevTier = (int)($row['capacity_tier'] ?? 1);
        }
        $startExp=$exp;
        $oldRevisions=$memory['liveChanges']['revisions']??[];
        if($learnBooks)$memory['liveChanges']=LiveMind::changes($pdo,$financialYear,$memory['liveChanges']??[]);
        $counts=$counts?:($memory['countCache']??[]);
        foreach($memory['liveChanges']['revisions']??[] as $name=>$revision){
            if(($oldRevisions[$name]??null)!==$revision)unset($counts[$name]);
        }
        // Only refresh one missing collection per idle batch, never a full UNION scan.
        if($learnBooks && LiveMind::budget($started)){
            foreach(BILLCRAFT_TABLES as $name=>$table){
                if(isset($counts[$name]))continue;
                $countQuery=$pdo->prepare('SELECT COUNT(*) FROM '.quoteColumn($table).' WHERE financial_year=?');
                $countQuery->execute([$financialYear]);
                $counts[$name]=(int)$countQuery->fetchColumn();
                break;
            }
        }
        $memory['countCache']=$counts;
        $totalRecords=count($counts)===count(BILLCRAFT_TABLES)?array_sum($counts):max(array_sum($counts),(int)($memory['lastTotalRecords']??0));
        $cols = is_array($memory['collections'] ?? null) ? $memory['collections'] : [];
        $logs = is_array($memory['learningLog'] ?? null) ? $memory['learningLog'] : [];
        $apiActions = is_array($memory['apiActions'] ?? null) ? $memory['apiActions'] : [];
        $apiTransitions = is_array($memory['apiTransitions'] ?? null) ? $memory['apiTransitions'] : [];
        $blueprint = bcMicroAiApiBlueprint();

        $addLog = static function (string $msg) use (&$logs): void {
            array_unshift($logs, ['at' => date('Y-m-d H:i:s'), 'note' => $msg]);
            if (count($logs) > 15) array_splice($logs, 15);
        };

        $totalObsMs = 0.0;
        $obsMsCount = 0;
        $obsErrors = 0;

        foreach ($obsList as $obs) {
            if (!is_array($obs)) continue;
            $actName = preg_replace('/[^A-Za-z0-9_.:-]/', '', (string)($obs['action'] ?? ''));
            if ($actName !== '' && strlen($actName) <= 64) {
                $bp = $blueprint[$actName] ?? null;
                $isWriteAct = str_starts_with($actName, 'save_') || str_starts_with($actName, 'delete_')
                    || str_starts_with($actName, 'restore_') || str_starts_with($actName, 'recalculate_')
                    || str_starts_with($actName, 'ledger_') || str_starts_with($actName, 'create_')
                    || str_starts_with($actName, 'close_') || str_starts_with($actName, 'import_')
                    || in_array($actName, ['ai_action_commit', 'client_save', 'client_delete'], true);
                $actCategory = $bp['category'] ?? ($isWriteAct ? 'write' : 'read');
                $actMs = max(0.0, min(60000.0, (float)($obs['elapsedMs'] ?? 0.0)));
                $actServerMs = max(0.0, min(60000.0, (float)($obs['serverMs'] ?? 0.0)));
                $actSqlMs = max(0.0, min(60000.0, (float)($obs['sqlMs'] ?? 0.0)));
                $actQueries = max(0.0, min(10000.0, (float)($obs['queries'] ?? 0.0)));
                $actBytes = max(0.0, min(50000000.0, (float)($obs['bytes'] ?? 0.0)));
                $actErr = !empty($obs['error']);
                $routedVia = (string)($obs['routedVia'] ?? 'api');

                $a = $apiActions[$actName] ?? [
                    'action' => $actName,
                    'category' => $actCategory,
                    'readOnly' => $actCategory !== 'write',
                    'mcpTool' => $bp['mcpTool'] ?? null,
                    'calls' => 0,
                    'emaMs' => $actMs,
                    'emaServerMs' => $actServerMs,
                    'emaSqlMs' => $actSqlMs,
                    'emaQueries' => $actQueries,
                    'emaBytes' => $actBytes,
                    'errorCount' => 0,
                    'slowCount' => 0,
                    'cacheHits' => 0,
                    'coalescedHits' => 0,
                    'mcpRoutedCalls' => 0,
                    'assistedCalls' => 0,
                    'readinessScore' => 0,
                ];
                $prevScore = (int)($a['readinessScore'] ?? 0);
                $a['calls'] = (int)($a['calls'] ?? 0) + 1;
                $blend = static fn(float $p, float $n): float => $n > 0 ? round($p > 0 ? $p * 0.7 + $n * 0.3 : $n, 2) : round($p, 2);
                if ($actMs > 0) $a['emaMs'] = $blend((float)($a['emaMs'] ?? 0), $actMs);
                if ($actServerMs > 0) $a['emaServerMs'] = $blend((float)($a['emaServerMs'] ?? 0), $actServerMs);
                if ($actSqlMs > 0) $a['emaSqlMs'] = $blend((float)($a['emaSqlMs'] ?? 0), $actSqlMs);
                if ($actQueries > 0) $a['emaQueries'] = $blend((float)($a['emaQueries'] ?? 0), $actQueries);
                if ($actBytes > 0) $a['emaBytes'] = $blend((float)($a['emaBytes'] ?? 0), $actBytes);
                if ($actErr) {
                    $a['errorCount'] = (int)($a['errorCount'] ?? 0) + 1;
                    $obsErrors++;
                }
                if ($actMs > 450 || $actServerMs > 450 || !empty($obs['slow'])) {
                    $a['slowCount'] = (int)($a['slowCount'] ?? 0) + 1;
                }
                if ($routedVia === 'mcp_cache' || !empty($obs['cacheHit'])) {
                    $a['cacheHits'] = (int)($a['cacheHits'] ?? 0) + 1;
                    $a['assistedCalls'] = (int)($a['assistedCalls'] ?? 0) + 1;
                } elseif ($routedVia === 'mcp_batch' || $routedVia === 'coalesced') {
                    $a['coalescedHits'] = (int)($a['coalescedHits'] ?? 0) + 1;
                    $a['mcpRoutedCalls'] = (int)($a['mcpRoutedCalls'] ?? 0) + 1;
                    $a['assistedCalls'] = (int)($a['assistedCalls'] ?? 0) + 1;
                } elseif ($routedVia === 'mcp_tool') {
                    $a['mcpRoutedCalls'] = (int)($a['mcpRoutedCalls'] ?? 0) + 1;
                    $a['assistedCalls'] = (int)($a['assistedCalls'] ?? 0) + 1;
                }
                $errRate = $a['calls'] > 0 ? ((int)$a['errorCount'] / $a['calls']) : 0.0;
                if ($actCategory === 'write') {
                    $a['readinessScore'] = (int)round(min(45, $a['calls'] * 5) * max(0.2, 1 - $errRate));
                } elseif ($bp) {
                    $minS = max(1, (int)($bp['minSamples'] ?? 2) + 2);
                    $samplePts = min(35, $a['calls'] * (35 / $minS));
                    $relPts = max(0, (1 - $errRate * 2) * 20);
                    $speedPts = ($a['emaMs'] > 0 && $a['emaMs'] < 350) ? 5 : 0;
                    $a['readinessScore'] = (int)max(0, min(100, round(40 + $samplePts + $relPts + $speedPts)));
                } else {
                    $shadowPts = min(45, $a['calls'] * 6) + max(0, (1 - $errRate * 2) * 20);
                    $a['readinessScore'] = (int)max(0, min(68, round($shadowPts)));
                }
                $apiActions[$actName] = $a;
                if ($prevScore < 75 && $a['readinessScore'] >= 75 && $bp) {
                    $addLog("API action '{$actName}' reached {$a['readinessScore']}% MCP readiness ({$bp['mcpTool']})");
                }
                $prevAct = preg_replace('/[^A-Za-z0-9_.:-]/', '', (string)($obs['prevAction'] ?? ''));
                if ($prevAct !== '' && $prevAct !== $actName && strlen($prevAct) <= 64) {
                    $targets = is_array($apiTransitions[$prevAct] ?? null) ? $apiTransitions[$prevAct] : [];
                    $targets[$actName] = (int)($targets[$actName] ?? 0) + 1;
                    arsort($targets);
                    if (count($targets) > 10) $targets = array_slice($targets, 0, 10, true);
                    $apiTransitions[$prevAct] = $targets;
                }
            }

            $col = preg_replace('/[^A-Za-z0-9_.-]/', '', (string)($obs['collection'] ?? 'general'));
            if (!isset(BILLCRAFT_TABLES[$col])) {
                if ($actName !== '') $exp++;
                continue;
            }
            $ms = max(0.0, min(60000.0, (float)($obs['elapsedMs'] ?? 0.0)));
            $isCacheHit = !empty($obs['cacheHit']);
            $isPrefetchHit = !empty($obs['prefetchHit']);
            $isPrefetchIssued = !empty($obs['prefetchIssued']);
            $isError = !empty($obs['error']);

            $rowCount = (int)($counts[$col] ?? $cols[$col]['rows'] ?? 0);
            $c = $cols[$col] ?? [
                'emaMs' => $ms,
                'samples' => 0,
                'accessCount' => 0,
                'errorCount' => 0,
                'cacheHits' => 0,
                'prefetchIssued' => 0,
                'prefetchHits' => 0,
                'optimalPageSize' => bcMicroAiRecommendPageSize($rowCount),
                'prefetchDepth' => 1,
            ];

            $c += ['samples'=>0,'accessCount'=>0,'errorCount'=>0,'cacheHits'=>0,'prefetchIssued'=>0,'prefetchHits'=>0];
            $c['rows'] = $rowCount;
            $c['samples'] = (int)$c['samples'] + 1;
            if (empty($obs['background'])) $c['accessCount'] = (int)$c['accessCount'] + 1;
            if ($isCacheHit) $c['cacheHits'] = (int)$c['cacheHits'] + 1;
            if ($isPrefetchIssued) $c['prefetchIssued'] = (int)$c['prefetchIssued'] + 1;
            if ($isPrefetchHit) $c['prefetchHits'] = (int)$c['prefetchHits'] + 1;
            if ($isError) {
                $c['errorCount'] = (int)$c['errorCount'] + 1;
                $obsErrors++;
            } elseif ($ms > 0) {
                $prevEma = (float)($c['emaMs'] ?? $ms);
                $c['emaMs'] = $prevEma > 0 ? round($prevEma * 0.7 + $ms * 0.3, 2) : round($ms, 2);
                $totalObsMs += $ms;
                $obsMsCount++;
            }

            if (isset($counts[$col]) && $c['samples'] >= 5 && ($c['samples'] % 5 === 0 || $isError || $ms > 450)) {
                $curSize = (int)($c['optimalPageSize'] ?? bcMicroAiRecommendPageSize($rowCount));
                $ema = (float)$c['emaMs'];
                if (($isError || $ema > 340) && $curSize > 10) {
                    $newSize = bcMicroAiStepPageSize($curSize, -1, $rowCount);
                    if ($newSize !== $curSize) {
                        $c['optimalPageSize'] = $newSize;
                        $addLog("Tuned {$col} pageSize {$curSize} -> {$newSize} (latency {$ema}ms)");
                    }
                } elseif (!$isError && $ema > 0 && $ema < 115 && $rowCount < 50000) {
                    $newSize = bcMicroAiStepPageSize($curSize, 1, $rowCount);
                    if ($newSize !== $curSize) {
                        $c['optimalPageSize'] = $newSize;
                        $addLog("Boosted {$col} pageSize {$curSize} -> {$newSize} (fast {$ema}ms)");
                    }
                }

                $pIssued = (int)$c['prefetchIssued'];
                $pHits = (int)$c['prefetchHits'];
                $curDepth = (int)($c['prefetchDepth'] ?? 1);
                if ($pIssued >= 6) {
                    $hitRate = $pHits / max(1, $pIssued);
                    if ($hitRate >= 0.35 && $curDepth < 2 && $ema < 300) {
                        $c['prefetchDepth'] = 2;
                        $addLog("Expanded {$col} prefetch depth 1 -> 2 (hit rate " . round($hitRate * 100) . '%)');
                    } elseif ($pIssued >= 10 && $hitRate < 0.08 && $curDepth > 0) {
                        $c['prefetchDepth'] = 0;
                        $addLog("Paused {$col} prefetch (low hit rate " . round($hitRate * 100) . '%)');
                    }
                }
            }

            $cols[$col] = $c;
            $exp++;
        }

        if ($obsMsCount > 0) {
            $batchAvg = $totalObsMs / $obsMsCount;
            $memory['avgMs'] = (float)($memory['avgMs'] ?? 0) > 0
                ? round((float)$memory['avgMs'] * 0.75 + $batchAvg * 0.25, 2)
                : round($batchAvg, 2);
        }
        $batchErrRate = count($obsList) > 0 ? ($obsErrors / count($obsList)) : 0.0;
        if ($obsList) $memory['slowRate'] = round(((float)($memory['slowRate'] ?? 0) * 0.8) + ($batchErrRate * 0.2), 4);
        if (count($apiActions) > 64) {
            uasort($apiActions, static fn($x, $y) => ((int)($y['calls'] ?? 0)) <=> ((int)($x['calls'] ?? 0)));
            $apiActions = array_slice($apiActions, 0, 64, true);
        }
        if (count($apiTransitions) > 36) {
            $apiTransitions = array_slice($apiTransitions, -36, 36, true);
        }
        $memory['lastTotalRecords'] = $totalRecords;
        $memory['collections'] = $cols;
        $memory['apiActions'] = $apiActions;
        $memory['apiTransitions'] = $apiTransitions;
        if (is_array($brainUpdate) && (int)($brainUpdate['epochs'] ?? 0) > (int)($memory['brain']['epochs'] ?? 0)) {
            $sanitizedLat = array_values(array_slice(array_map(static fn($v) => round(max(-5.0, min(5.0, (float)$v)), 5), (array)($brainUpdate['latencyWeights'] ?? [])), 0, 4));
            $sanitizedPage = array_values(array_slice(array_map(static fn($v) => round(max(-5.0, min(5.0, (float)$v)), 5), (array)($brainUpdate['pagePolicyWeights'] ?? [])), 0, 4));
            $prevBrain = is_array($memory['brain'] ?? null) ? $memory['brain'] : [];
            if (count($sanitizedLat) === 4) $prevBrain['latencyWeights'] = $sanitizedLat;
            if (count($sanitizedPage) === 4) $prevBrain['pagePolicyWeights'] = $sanitizedPage;
            $prevBrain['epochs'] = max((int)($prevBrain['epochs'] ?? 160), (int)($brainUpdate['epochs'] ?? 160));
            $prevBrain['episodesTrained'] = max((int)($prevBrain['episodesTrained'] ?? 324), (int)($brainUpdate['episodesTrained'] ?? 324));
            if (isset($brainUpdate['lastLoss'])) $prevBrain['lastLoss'] = round(max(0.0, (float)$brainUpdate['lastLoss']), 5);
            $memory['brain'] = $prevBrain;
        }
        $memory['learningLog'] = $logs;
        $accepted=[];
        if ($receipts) {
            $memory['mind']=DigitalMind::learn(is_array($memory['mind']??null)?$memory['mind']:[], $receipts, $financialYear,$accepted);
            if($accepted)$memory['mind']['batchSlot']=(($memory['mind']['batchSlot']??0)+1)%32;
        }
        if ($learnBooks) {
            $memory['accounting']=bcBookLearn($pdo,$financialYear,$memory['accounting']??null);
        }

        $cap = bcMicroAiComputeCapacity($totalRecords, (float)$memory['avgMs'], (float)$memory['slowRate']);
        if ($cap['capacityTier'] !== $prevTier && $prevTier > 0) {
            $addLog("Scaled capacity Tier {$prevTier} -> Tier {$cap['capacityTier']} ({$cap['capacityLabel']}, {$totalRecords} rows)");
            $memory['learningLog'] = $logs;
        }

        if(!LiveMind::budget($started)){
            $store->rollBack();
            return ['learningDeferred'=>true];
        }
        if(isset($memory['mind'])){
            try{$memory['mindMac']=DefenceStore::checkpoint($memory['mind'],$financialYear,$_SESSION??[]);}
            catch(Throwable){$store->rollBack();return ['learningDeferred'=>true];}
        }
        if($accepted||$learnBooks)LiveMind::persist($store,$financialYear,$memory['mind']??[],$memory['liveChanges']??[],$accepted,bcAiScope($financialYear));
        $json = json_encode($memory, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $save = $store->prepare('INSERT INTO billcraft_admin_ai_profiles (financial_year, scope_key, experience_count, capacity_tier, concurrency_limit, chunk_budget_ms, prefetch_depth, memory_json)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE experience_count=VALUES(experience_count), capacity_tier=VALUES(capacity_tier), concurrency_limit=VALUES(concurrency_limit), chunk_budget_ms=VALUES(chunk_budget_ms), prefetch_depth=VALUES(prefetch_depth), memory_json=VALUES(memory_json)');
        $save->execute([
            $financialYear, bcAiScope($financialYear), $exp,
            $cap['capacityTier'], $cap['concurrencyLimit'], $cap['chunkBudgetMs'], $cap['prefetchDepth'], $json
        ]);
        AiDiagnostics::countNew($store,bcAiScope($financialYear),'micro',$exp-$startExp);
        if(!LiveMind::budget($started)){
            $store->rollBack();
            return ['learningDeferred'=>true];
        }
        $store->commit();
    } catch (Throwable $e) {
        if ($store->inTransaction()) $store->rollBack();
        throw $e;
    }

    if ($accepted || $learnBooks) {
        try {
            if (is_file(__DIR__ . '/AiMasterHub.php') && function_exists('bcPortalStorageDb')) {
                require_once __DIR__ . '/AiMasterHub.php';
                $dbName = (string)($_SESSION['billcraft_mysql_database'] ?? $memory['enteredDatabase'] ?? '');
                AiMasterHub::recordVerifiedLiveLearning($pdo, $dbName, $financialYear, $memory, $accepted, $learnBooks, $_SESSION ?? []);
            }
        } catch (Throwable $ignored) { error_log("Admin AI merge failed: ".$ignored->getMessage()); }
    }

    return ['moreEvents'=>$learnBooks&&!empty($memory['liveChanges']['more'])]+
        bcMicroAiLoadProfile($pdo, $financialYear, count($counts)===count(BILLCRAFT_TABLES)?$counts:[]);
}

function bcMicroAiDiagnoseDatabase(PDO $pdo, string $financialYear, bool $isAdmin = false): array
{
    bcDeltaEnsureSchema($pdo);
    bcReportCacheEnsureSchema($pdo);
    bcSearchIndexEnsureSchema($pdo);

    $revision = 0;
    $initialized = 0;
    $initializedAt = null;
    try {
        $st = $pdo->prepare('SELECT initialized, revision, initialized_at FROM billcraft_delta_state WHERE financial_year = ? LIMIT 1');
        $st->execute([$financialYear]);
        $deltaRow = $st->fetch(PDO::FETCH_ASSOC);
        if (is_array($deltaRow)) {
            $initialized = (int)($deltaRow['initialized'] ?? 0);
            $revision = (int)($deltaRow['revision'] ?? 0);
            $initializedAt = $deltaRow['initialized_at'] ?? null;
        }
    } catch (Throwable $ignored) {}

    $cacheKey = 'micro_ai_diag_counts_v1';
    $counts = bcReportCacheGet($pdo, $financialYear, $cacheKey, $revision);
    if (!is_array($counts)) {
        $counts = bcMicroAiCollectionCounts($pdo, $financialYear);
        if ($revision > 0) {
            bcReportCachePut($pdo, $financialYear, $cacheKey, $revision, $counts);
        }
    }

    $pendingSearch = bcSearchIndexPendingCollections($pdo, $financialYear);
    $cacheTotal = 0;
    $cacheStale = 0;
    try {
        $cq = $pdo->prepare('SELECT COUNT(*) AS total, SUM(CASE WHEN source_revision <> ? OR built_at < NOW() - INTERVAL 45 DAY THEN 1 ELSE 0 END) AS stale FROM billcraft_report_cache WHERE financial_year = ?');
        $cq->execute([$revision, $financialYear]);
        $cr = $cq->fetch(PDO::FETCH_ASSOC) ?: [];
        $cacheTotal = (int)($cr['total'] ?? 0);
        $cacheStale = (int)($cr['stale'] ?? 0);
    } catch (Throwable $ignored) {}

    $recalcState = null;
    $healthSnapshot = null;
    try {
        $mq = $pdo->prepare("SELECT metric_key, meta_json FROM billcraft_master_totals WHERE financial_year = ? AND card_group = 'system' AND metric_key IN ('recalc_state','health_v1')");
        $mq->execute([$financialYear]);
        foreach ($mq->fetchAll(PDO::FETCH_ASSOC) as $mr) {
            $decoded = json_decode((string)($mr['meta_json'] ?? ''), true);
            if ($mr['metric_key'] === 'recalc_state' && is_array($decoded)) $recalcState = $decoded;
            if ($mr['metric_key'] === 'health_v1' && is_array($decoded)) $healthSnapshot = $decoded;
        }
    } catch (Throwable $ignored) {}

    $profile = bcMicroAiLoadProfile($pdo, $financialYear, $counts);
    $totalRecords = array_sum($counts);
    $recommendedPageSizes = [];
    $largeCollections = [];
    foreach ($counts as $collection => $cnt) {
        $learnedSize = (int)($profile['collections'][$collection]['optimalPageSize'] ?? 0);
        $recommendedPageSizes[$collection] = $learnedSize > 0 ? $learnedSize : bcMicroAiRecommendPageSize((int)$cnt);
        if ($cnt >= 10000) {
            $largeCollections[] = ['collection' => $collection, 'rows' => (int)$cnt, 'recommendedPageSize' => $recommendedPageSizes[$collection]];
        }
    }

    $score = 100;
    $findings = [];
    $actions = [];

    if ($initialized === 0 && $totalRecords > 0) {
        $score -= 22;
        $findings[] = ['severity' => 'warn', 'code' => 'DELTA_UNINITIALIZED', 'message' => 'Delta summary projections are not yet initialized for this FY.'];
        if ($isAdmin) $actions[] = ['tool' => 'optimize.auto_heal', 'reason' => 'Initialize delta projections safely'];
    } elseif ($initialized === 2) {
        $score -= 12;
        $findings[] = ['severity' => 'info', 'code' => 'RECALC_ACTIVE', 'message' => 'Totals recalculation is currently in progress.'];
    }

    if (count($pendingSearch) > 0) {
        $penalty = min(18, count($pendingSearch) * 2);
        $score -= $penalty;
        $findings[] = ['severity' => 'info', 'code' => 'SEARCH_INDEX_PENDING', 'message' => count($pendingSearch) . ' collections still need background search indexing.'];
        if ($isAdmin) $actions[] = ['tool' => 'optimize.auto_heal', 'reason' => 'Advance search index micro-batch'];
    }

    if ($cacheStale > 10) {
        $score -= min(12, (int)floor($cacheStale / 5));
        $findings[] = ['severity' => 'info', 'code' => 'STALE_REPORT_CACHE', 'message' => $cacheStale . ' outdated report cache entries can be pruned.'];
        if ($isAdmin) $actions[] = ['tool' => 'optimize.auto_heal', 'reason' => 'Prune expired report cache'];
    }

    if (is_array($healthSnapshot) && !empty($healthSnapshot['review'])) {
        $score -= 15;
        $findings[] = ['severity' => 'warn', 'code' => 'TOTALS_REVIEW_NEEDED', 'message' => 'Health check flagged rollups needing recalculation: ' . implode(', ', (array)$healthSnapshot['review'])];
    }

    if ($largeCollections !== []) {
        $findings[] = ['severity' => 'ok', 'code' => 'ADAPTIVE_PAGINATION_ACTIVE', 'message' => count($largeCollections) . ' large tables auto-tuned to smaller page sizes & keyset prefetching.'];
    }

    if ($isAdmin) {
        try {
            $guards=(int)$pdo->query("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()
                AND EVENT_OBJECT_TABLE='billcraft_audit_trail' AND TRIGGER_NAME IN ('bc_audit_no_update','bc_audit_no_delete')")->fetchColumn();
            if ($guards!==2) {
                $score-=10;
                $findings[]=['severity'=>'warn','code'=>'AUDIT_GUARDS','message'=>'Check append-only audit triggers and database grants.'];
            }
            $indexes=$pdo->query("SELECT DISTINCT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
                AND TABLE_NAME='billcraft_payments'")->fetchAll(PDO::FETCH_COLUMN);
            $columns=bcTableColumns($pdo,BILLCRAFT_TABLES['payments']);
            foreach (['inv'=>'idx_bc_fy_inv','ref'=>'idx_bc_fy_payment_ref'] as $field=>$index) {
                if (isset($columns[fieldColumnName($field)]) && !in_array($index,$indexes,true)) {
                    $score-=5;
                    $findings[]=['severity'=>'warn','code'=>'PAYMENT_INDEX','message'=>'Missing payment index '.$index];
                }
            }
        } catch (PDOException $error) {
            $findings[]=['severity'=>'warn','code'=>'DB_METADATA_UNAVAILABLE','message'=>'Could not inspect database protection and indexes.'];
        }
    }

    if ($findings === []) {
        $findings[] = ['severity' => 'ok', 'code' => 'OPTIMAL', 'message' => 'MySQL projections, search indexes, and report caches are healthy.'];
    }

    AiDiagnostics::recordHealth($financialYear,max(0,min(100,$score)));
    return [
        'financialYear' => $financialYear,
        'score' => max(0, min(100, $score)),
        'deltaState' => [
            'initialized' => $initialized,
            'revision' => $revision,
            'initializedAt' => $initializedAt,
        ],
        'totalRecords' => $totalRecords,
        'collectionCounts' => $counts,
        'recommendedPageSizes' => $recommendedPageSizes,
        'largeCollections' => $largeCollections,
        'searchIndexPending' => $pendingSearch,
        'reportCache' => ['total' => $cacheTotal, 'stale' => $cacheStale],
        'recalcActive' => !empty($recalcState['active']),
        'recalcProgress' => $recalcState ? [
            'processedCount' => (int)($recalcState['processedCount'] ?? 0),
            'totalCount' => (int)($recalcState['totalCount'] ?? 0),
        ] : null,
        'health' => $healthSnapshot,
        'findings' => $findings,
        'recommendedActions' => $actions,
        'aiProfile' => $profile,
    ];
}

function bcMicroAiManageData(PDO $pdo, string $financialYear, bool $isAdmin): array
{
    $started = hrtime(true);
    $diag = bcMicroAiDiagnoseDatabase($pdo, $financialYear, $isAdmin);
    $managedActions = [];
    $insights = [];

    $init = (int)($diag['deltaState']['initialized'] ?? 0);
    $totalRecords = (int)($diag['totalRecords'] ?? 0);
    $pendingSearch = is_array($diag['searchIndexPending'] ?? null) ? $diag['searchIndexPending'] : [];
    $staleCache = (int)($diag['reportCache']['stale'] ?? 0);
    $rev = (int)($diag['deltaState']['revision'] ?? 0);

    if ($isAdmin) {
        if ($init === 0 && $totalRecords > 0) {
            try {
                bcDeltaInitialize($pdo, $financialYear);
                $managedActions[] = 'Initialized delta projections from live DB rows';
            } catch (Throwable $ignored) {}
        }
        if ($pendingSearch !== [] && (hrtime(true) - $started) < 180000000) {
            try {
                $batch = bcSearchIndexBackfillBatch($pdo, $financialYear, (string)$pendingSearch[0], 100);
                if (!empty($batch['processed'])) {
                    $managedActions[] = 'Indexed ' . (int)$batch['processed'] . ' records in ' . $pendingSearch[0];
                } elseif (!empty($batch['done'])) {
                    $managedActions[] = 'Completed search index for ' . $pendingSearch[0];
                }
            } catch (Throwable $ignored) {}
        }
        if ($staleCache > 10 && $rev > 0) {
            try {
                $prune = $pdo->prepare('DELETE FROM billcraft_report_cache WHERE financial_year = ? AND source_revision < ? AND report_key <> ? LIMIT 50');
                $prune->execute([$financialYear, $rev, 'micro_ai_diag_counts_v1']);
                if ($prune->rowCount() > 0) {
                    $managedActions[] = 'Pruned ' . $prune->rowCount() . ' stale cache rows';
                }
            } catch (Throwable $ignored) {}
        }
    }

    // Reasoning insights over connected DB data (low stock & overdue invoices & summary)
    $lowStockCount = 0;
    $unpaidCount = 0;
    $receivablesPending = 0.0;
    try {
        bcDeltaInitialize($pdo, $financialYear);
        $lowStockCount = (int)round(bcMasterTotalGet($pdo, $financialYear, 'low_stock_count'));
        $unpaidCount = (int)round(bcDeltaTotal($pdo, $financialYear, 'unpaid_invoice_count'));
        $receivablesPending = round(bcDeltaTotal($pdo, $financialYear, 'receivables'), 2);
    } catch (Throwable $ignored) {}

    if ($lowStockCount > 0) {
        $insights[] = ['type' => 'low_stock', 'count' => $lowStockCount, 'message' => "{$lowStockCount} item(s) below minimum stock threshold."];
    }
    if ($unpaidCount > 0) {
        $insights[] = ['type' => 'receivables', 'count' => $unpaidCount, 'amount' => $receivablesPending, 'message' => bcMicroAiMoney($receivablesPending) . " pending across {$unpaidCount} unpaid bill(s)."];
    }
    if ($pendingSearch !== []) {
        $insights[] = ['type' => 'search_queue', 'count' => count($pendingSearch), 'message' => count($pendingSearch) . ' collection(s) queued for search index warmup.'];
    }
    if ($insights === []) {
        $insights[] = ['type' => 'optimal', 'count' => $totalRecords, 'message' => "Workspace ({$totalRecords} rows) is indexed and balanced."];
    }

    $elapsedMs = round((hrtime(true) - $started) / 1000000, 2);
    $note = $managedActions
        ? implode('; ', $managedActions) . ($insights ? ' | ' . $insights[0]['message'] : '')
        : ($insights[0]['message'] ?? 'Workspace reasoning check clean');
    bcMicroAiLogEvent($pdo, $financialYear, 'DATA_MANAGE', 'data.manage', $note, $elapsedMs);

    return [
        'financialYear' => $financialYear,
        'elapsedMs' => $elapsedMs,
        'managedActions' => $managedActions,
        'insights' => $insights,
        'diagnosis' => $diag,
        'recentEvents' => bcMicroAiRecentEvents($pdo, $financialYear, 12),
    ];
}

function bcAiInitializeProfile(string $financialYear): bool
{
    static $initialized = [];
    $store = bcAiStorage();
    $key = bcAiScope($financialYear);
    if (isset($initialized[$key])) return false;
    $check = $store->prepare('SELECT 1 FROM billcraft_admin_ai_profiles WHERE financial_year=? AND scope_key=?');
    $check->execute([$financialYear, $key]);
    if ($check->fetchColumn()) { $initialized[$key] = true; return false; }
    require_once __DIR__.'/AiMasterHub.php';
    $row = AiMasterHub::profile($store);
    if (!$row) return false;
    $memory = json_decode($row['memory_json'], true, 512, JSON_THROW_ON_ERROR);
    unset($memory['accounting'], $memory['liveChanges'], $memory['mindMac'], $memory['learningLog']);
    if (isset($memory['mind'])) {
        unset($memory['mind']['last']);
        $memory['mind']['sourceRevision'] = MindKnowledge::revision();
        $memory['mindMac'] = DefenceStore::checkpoint($memory['mind'], $financialYear, $_SESSION);
    }
    $insert = $store->prepare('INSERT IGNORE INTO billcraft_admin_ai_profiles
        (financial_year, scope_key, experience_count, capacity_tier, concurrency_limit, chunk_budget_ms, prefetch_depth, memory_json)
        VALUES (?,?,?,?,?,?,?,?)');
    $insert->execute([$financialYear,$key,$row['experience_count']??0,$row['capacity_tier']??1,
        $row['concurrency_limit']??4,$row['chunk_budget_ms']??300,$row['prefetch_depth']??1,
        json_encode($memory, JSON_THROW_ON_ERROR)]);
    $initialized[$key] = true;
    return $insert->rowCount() === 1;
}

function bcMicroAiEnterDatabase(PDO $pdo, string $database, string $financialYear, bool $isAdmin): array
{
    $started = hrtime(true);
    $counts = bcMicroAiCollectionCounts($pdo, $financialYear);
    $totalRecords = array_sum($counts);

    $seededNow = DefenceStore::readyForLearning(bcAiStorage()) && bcAiInitializeProfile($financialYear);

    $managed = bcMicroAiManageData($pdo, $financialYear, $isAdmin);
    $elapsedMs = round((hrtime(true) - $started) / 1000000, 2);
    bcMicroAiLogEvent(
        $pdo,
        $financialYear,
        'ENTER_DB',
        'mcp_enter_db',
        "Embedded Micro-AI into `{$database}` ({$totalRecords} rows, Tier {$managed['diagnosis']['aiProfile']['capacityTier']}, seeded=" . ($seededNow ? 'yes' : 'no') . ')',
        $elapsedMs
    );

    return [
        'embedded' => true,
        'seededNow' => $seededNow,
        'database' => $database,
        'financialYear' => $financialYear,
        'elapsedMs' => $elapsedMs,
        'profile' => $managed['diagnosis']['aiProfile'],
        'diagnosis' => $managed['diagnosis'],
        'managedActions' => $managed['managedActions'],
        'insights' => $managed['insights'],
        'recentEvents' => bcMicroAiRecentEvents($pdo, $financialYear, 15),
    ];
}

function bcMicroAiAutoHeal(PDO $pdo, string $financialYear): array
{
    $started = hrtime(true);
    $applied = [];

    createSchema($pdo);
    bcDeltaEnsureSchema($pdo);
    bcReportCacheEnsureSchema($pdo);
    bcSearchIndexEnsureSchema($pdo);

    $st = $pdo->prepare('SELECT initialized, revision FROM billcraft_delta_state WHERE financial_year = ? LIMIT 1');
    $st->execute([$financialYear]);
    $deltaState = $st->fetch(PDO::FETCH_ASSOC) ?: ['initialized' => 0, 'revision' => 0];

    if ((int)($deltaState['initialized'] ?? 0) === 0) {
        bcDeltaInitialize($pdo, $financialYear);
        $applied[] = 'Initialized delta projections for ' . $financialYear;
        $st->execute([$financialYear]);
        $deltaState = $st->fetch(PDO::FETCH_ASSOC) ?: $deltaState;
    }

    $health = bcHealthCheck($pdo, $financialYear);
    if (!empty($health['repaired'])) {
        $applied[] = 'Repaired rollup totals: ' . implode(', ', (array)$health['repaired']);
    }
    if (!empty($health['removed'])) {
        $applied[] = 'Pruned ' . (int)$health['removed'] . ' expired cache entries';
    }

    $rev = (int)($deltaState['revision'] ?? 0);
    if ($rev > 0) {
        try {
            $prune = $pdo->prepare('DELETE FROM billcraft_report_cache WHERE financial_year = ? AND source_revision < ? AND report_key <> ? LIMIT 100');
            $prune->execute([$financialYear, $rev, 'micro_ai_diag_counts_v1']);
            if ($prune->rowCount() > 0) {
                $applied[] = 'Cleaned ' . $prune->rowCount() . ' stale revision cache rows';
            }
        } catch (Throwable $ignored) {}
    }

    $pending = bcSearchIndexPendingCollections($pdo, $financialYear);
    if ($pending !== [] && (hrtime(true) - $started) < 250000000) {
        $batchResult = bcSearchIndexBackfillBatch($pdo, $financialYear, $pending[0], 250);
        if (!empty($batchResult['processed'])) {
            $applied[] = 'Indexed ' . (int)$batchResult['processed'] . ' records in ' . $pending[0];
        } elseif (!empty($batchResult['done'])) {
            $applied[] = 'Completed search index for ' . $pending[0];
        }
    }

    if ((int)($deltaState['initialized'] ?? 0) === 1 && $rev > 0 && (hrtime(true) - $started) < 350000000) {
        $cardsKey = 'dashboard_cards_v1_' . date('Y-m-d');
        if (bcReportCacheGet($pdo, $financialYear, $cardsKey, $rev) === null) {
            try {
                $metrics = bcDeltaDashboard($pdo, $financialYear, true);
                $fields = ['todaySales','monthSales','todayPnl','monthPnl','fyTurnover','accounts','totalBalance','gstDue','itcAvailable','supplierCount','supplierDue','outstanding','unpaidBillsCount','lowStockCount','companyCategory','profitRouting'];
                bcReportCachePut($pdo, $financialYear, $cardsKey, $rev, ['ok' => true, 'metrics' => array_intersect_key($metrics, array_flip($fields))]);
                $applied[] = 'Warmed dashboard card summary cache';
            } catch (Throwable $ignored) {}
        }
    }

    $diagnosis = bcMicroAiDiagnoseDatabase($pdo, $financialYear, true);
    $elapsedMs = round((hrtime(true) - $started) / 1000000, 2);
    return [
        'applied' => $applied,
        'elapsedMs' => $elapsedMs,
        'diagnosis' => $diagnosis,
    ];
}

function bcMicroAiSplitSummary(PDO $pdo, string $financialYear, array $slices): array
{
    bcDeltaInitialize($pdo, $financialYear);
    $allowed = ['cards', 'pnl', 'gst', 'stock', 'receivables', 'payables', 'tds', 'counts'];
    $requested = array_values(array_intersect($allowed, array_map('strval', $slices ?: ['cards', 'counts'])));
    if ($requested === []) $requested = ['cards'];

    $out = ['financialYear' => $financialYear, 'slices' => []];
    foreach ($requested as $slice) {
        if ($slice === 'cards') {
            $out['slices']['cards'] = bcDeltaDashboard($pdo, $financialYear, true);
        } elseif ($slice === 'pnl') {
            $out['slices']['pnl'] = bcDeltaPnL($pdo, $financialYear);
        } elseif ($slice === 'gst') {
            $output = bcMasterTotalGet($pdo, $financialYear, 'output_gst');
            $grossItc = bcMasterTotalGet($pdo, $financialYear, 'input_itc') + bcMasterTotalGet($pdo, $financialYear, 'opening_itc');
            $reversal = bcMasterTotalGet($pdo, $financialYear, 'gst_reversal') + bcMasterTotalGet($pdo, $financialYear, 'gst_compliance_reversal');
            $itc = max(0.0, $grossItc - $reversal);
            $paid = bcMasterTotalGet($pdo, $financialYear, 'gst_paid');
            $rcm = bcMasterTotalGet($pdo, $financialYear, 'rcm_payable') + bcMasterTotalGet($pdo, $financialYear, 'gst_compliance_rcm_payable');
            $cess = bcMasterTotalGet($pdo, $financialYear, 'gst_cess_payable');
            $out['slices']['gst'] = [
                'outputGst' => round($output, 2),
                'inputItc' => round($itc, 2),
                'rcmPayable' => round($rcm, 2),
                'cessPayable' => round($cess, 2),
                'gstPaid' => round($paid, 2),
            ];
        } elseif ($slice === 'stock') {
            $out['slices']['stock'] = [
                'inventoryValue' => round(bcMasterTotalGet($pdo, $financialYear, 'inventory_value'), 2),
                'retailInventoryValue' => round(bcMasterTotalGet($pdo, $financialYear, 'retail_inventory_value'), 2),
                'units' => round(bcMasterTotalGet($pdo, $financialYear, 'inventory_units'), 3),
                'lowStockCount' => (int)round(bcMasterTotalGet($pdo, $financialYear, 'low_stock_count')),
            ];
        } elseif ($slice === 'receivables') {
            $out['slices']['receivables'] = [
                'pending' => round(bcDeltaTotal($pdo, $financialYear, 'receivables'), 2),
                'unpaidInvoices' => (int)round(bcDeltaTotal($pdo, $financialYear, 'unpaid_invoice_count')),
                'invoiceValue' => round(bcDeltaTotal($pdo, $financialYear, 'invoice_value', null, null, 'all'), 2),
                'invoiceCount' => (int)round(bcDeltaTotal($pdo, $financialYear, 'invoice_count', null, null, 'all')),
            ];
        } elseif ($slice === 'payables') {
            $totals = bcDeltaGroup($pdo, $financialYear, 'supplier_total', 'supplier');
            $paid = bcDeltaGroup($pdo, $financialYear, 'supplier_paid', 'supplier');
            $repay = bcDeltaGroup($pdo, $financialYear, 'supplier_repayment', 'supplier');
            $opening = bcDeltaGroup($pdo, $financialYear, 'opening_supplier_by_name', 'supplier');
            $pending = bcDeltaTotal($pdo, $financialYear, 'opening_supplier_payable', null, null, 'all');
            foreach (array_unique(array_merge(array_keys($totals), array_keys($opening))) as $sName) {
                $gross = (float)($totals[$sName] ?? 0) + (float)($opening[$sName] ?? 0);
                $settled = min($gross, (float)($paid[$sName] ?? 0) + (float)($repay[$sName] ?? 0));
                $pending += max(0.0, $gross - $settled);
            }
            $out['slices']['payables'] = ['pending' => round($pending, 2)];
        } elseif ($slice === 'tds') {
            $out['slices']['tds'] = [
                'payable' => round(max(0.0, bcMasterTotalGet($pdo, $financialYear, 'opening_tds_payable') + bcMasterTotalGet($pdo, $financialYear, 'tds_payable')), 2),
                'receivable' => round(bcMasterTotalGet($pdo, $financialYear, 'tds_receivable'), 2),
            ];
        } elseif ($slice === 'counts') {
            $out['slices']['counts'] = bcMicroAiCollectionCounts($pdo, $financialYear);
        }
    }
    return $out;
}

// Only the single authenticated chat route can stage a draft. No SQL or tool names
// come from chat text. Preview and commit use the existing append-only checks.
// Compare Indian mobiles in national format without guessing missing or extra digits.
function bcChatMobile(string $raw): string
{
    $compact = preg_replace('/[\s().-]+/u', '', $raw);
    return preg_match('/^(?:\+?91|0)?([6-9][0-9]{9})$/D', $compact, $m) ? $m[1] : '';
}

function bcChatDraft(string $text): ?array
{
    $verb = '(?:add|create|craete|make|new|banao|banaye|बनाओ|बनाएं|जोड़ो|जोड़ें|नया)';
    $noun = '(customer|costomer|costome|custmer|grahak|ग्राहक|product|item|उत्पाद|प्रोडक्ट|invoice|invioce|bill|बिल|इनवॉइस|इनवाइस)';
    if (!preg_match("~^(?:please )?$verb\\s+(?:(?:a|new|ek)\\s+)?$noun(?=[\\s,:]|$)~iu",$text,$m)
        && !preg_match("~^$noun\\s+$verb(?=[\\s,:]|$)~iu",$text,$m)) return null;
    $type = strtolower($m[1]);
    $collection = preg_match('/^(invoice|invioce|bill|बिल|इनवॉइस|इनवाइस)$/u',$type) ? 'invoices'
        : (preg_match('/^(product|item|उत्पाद|प्रोडक्ट)$/u',$type) ? 'products' : 'customers');
    $body = trim(preg_replace('/^(?:for |karo |करो )|(?:^| )(?:karo|करो)$/iu','',trim(substr($text,strlen($m[0]))," ,:")));
    $examples = [
        'customers'=>'नाम और ज़रूरी जानकारी लिखें। जैसे Ravi, phone 9876543210, address Delhi',
        'products'=>'प्रोडक्ट का नाम और कीमत लिखें। जैसे Pen, sale 20, buy 12, gst 18, unit PCS',
        'invoices'=>'ग्राहक, प्रोडक्ट और मात्रा लिखें। जैसे Rohit, Biscuit *10, Oil *20, state Uttar Pradesh, mobile +919876543210'
    ];
    $help = ['answer'=>$examples[$collection],'continue'=>$collection];
    if ($body==='') return $help;
    if ($collection==='invoices') {
        $body=str_replace('\\*','*',$body);
        $body=preg_replace('/(?:^|(?<=[,;\s]))(?:satat|stat|राज्य)(?=[\s:=])/iu','state',$body);
    }
    $parts = preg_split('/\s*[,;\n]+\s*|\s+(?=(?:phone|mobile|email|address|gstin|state|sale|price|buy|gst|opening|unit|sku|hsn|date|product|item|फोन|पता)(?:\s|:|=))/iu',$body,-1,PREG_SPLIT_NO_EMPTY);
    $name = trim(preg_replace('/^(?:customer|name|नाम)\s*[:=]?\s+/iu','',array_shift($parts)??''));
    if ($name==='' || mb_strlen($name)>150 || str_contains($name,'?')) return $help;
    $record = [$collection==='invoices'?'customer':'name'=>$name];
    $aliases = ['mobile'=>'phone','फोन'=>'phone','पता'=>'address','price'=>'sale','stock'=>'opening','rate'=>'sale'];
    $allowed = ['customers'=>['phone','address','email','gstin','pan','state'],
        'products'=>['buy','sale','unit','opening','gst','sku','hsn','min','date'],
        'invoices'=>['state','phone','address','date','gstin']];
    foreach ($parts as $part) {
        if ($collection==='invoices' && preg_match('/^(\d+(?:\.\d+)?)\s+([^@]+)$/u',$part,$qtyFirst)) {
            $part=trim($qtyFirst[2]).' x '.$qtyFirst[1];
        }
        if ($collection==='invoices' && preg_match('/^(?:(?:product|item)\s*[:=]?\s*)?(.+?)(?:\s*[*×]|\s+(?:x|qty|quantity|मात्रा))\s*[:=]?\s*(\d+(?:\.\d+)?)(?:\s*(?:@|rate)\s*₹?(\d+(?:\.\d+)?))?$/iu',$part,$line)) {
            if ((float)$line[2]<=0 || count($record['items']??[])>=20) return $help;
            $item=['name'=>trim($line[1]),'qty'=>$line[2]];
            if (isset($line[3])) $item['rate']=$line[3];
            $record['items'][]=$item;
            continue;
        }
        if (!preg_match('/^([^\s:=]+)(?:\s*[:=]\s*|\s+)(.+)$/u',$part,$pair)) return $help;
        $key=strtolower($pair[1]);
        $key=$aliases[$key]??$key;
        if (!in_array($key,$allowed[$collection],true)) return $help;
        if ($key==='date' && $collection==='products') $key='purchaseDate';
        $value=trim($pair[2]);
        if (in_array($key,['sale','buy','gst','opening','min'],true)) {
            $value=preg_replace('/^₹|%$/u','',$value);
            if (!preg_match('/^\d+(?:\.\d+)?$/D',$value)) return $help;
        }
        if ($collection==='invoices' && $key==='phone') {
            $mobile=bcChatMobile($value);
            if ($mobile==='') { $needPhone=true; continue; }
            $value='+91'.$mobile;
        }
        if (isset($record[$key]) || $value==='') return $help;
        $record[$key]=$value;
    }
    if (!empty($needPhone)) {
        return ['answer'=>'मोबाइल नंबर जाँचें। अब सिर्फ 10 अंक या +91 के साथ नंबर भेजें।',
            'partial'=>$record,'needPhone'=>true];
    }
    if ($collection==='invoices' && empty($record['items'])) {
        return ['answer'=>$name.' के बिल में क्या जोड़ें? जैसे Oil *2, Biscuit *5','partial'=>$record];
    }
    return ['proposal'=>bcAiCleanProposal(compact('collection','record'))];
}

function bcAiIsPayFollowUp(string $text): bool
{
    return preg_match('/\A(?:pay|pay it|pay this|pay now|pay karo|pay kar do|pay the bill|pay this invoice|payment karo|भुगतान|भुगतान करो|भुगतान कर दें|इसका भुगतान करो|पेमेंट करो|पेमेंट कर दो)\z/iu',trim($text))===1;
}

function bcAiIsPrintFollowUp(string $text): bool
{
    return preg_match('/\A(?:print|print it|print this|print now|print karo|print kar do|print the bill|print this invoice|chapo|chhapo|प्रिंट|प्रिंट करो|प्रिंट कर दो|बिल प्रिंट करो|इसे प्रिंट करो|इसका प्रिंट निकालो)\z/iu',trim($text))===1;
}

function bcAiIsViewFollowUp(string $text): bool
{
    return preg_match('/\A(?:view|view it|view this|view karo|view the bill|view this invoice|open it|open this invoice|show invoice|dekho|kholo|देखो|खोलो|इसे देखो|इसे खोलो|बिल दिखाओ|बिल खोलो)\z/iu',trim($text))===1;
}

function bcAiResolveContextInvoice(PDO $pdo, string $fy, array $context): ?array
{
    $invoice=null;
    if(!empty($context['invoiceId']))$invoice=loadRecordById($pdo,BILLCRAFT_TABLES['invoices'],$fy,$context['invoiceId']);
    if(!$invoice&&!empty($context['invoiceNo']))$invoice=loadRecordByNormalizedField($pdo,BILLCRAFT_TABLES['invoices'],$fy,'no',$context['invoiceNo']);
    if($invoice&&!empty($context['invoiceNo'])
        &&strcasecmp(trim((string)($invoice['no']??'')),trim((string)$context['invoiceNo']))!==0)$invoice=null;
    return $invoice;
}

function bcAiPaymentModule(string $topic): ?string
{
    return [
        'due'=>'open_invoice','stock'=>'open_products','expenses'=>'open_expenses','suppliers'=>'open_suppliers',
        'purchases'=>'open_purchases','payroll'=>'open_payroll','assets'=>'open_assets',
        'products'=>'open_products','loans'=>'open_loans','tds'=>'open_tds'
    ][$topic]??null;
}

function bcAiPaymentTopicFromQuestion(string $question): ?string
{
    if(preg_match('/\b(salar(?:y|ies)|payroll|employee|वेतन|सैलरी|कर्मचारी)\b/iu',$question))return 'payroll';
    if(preg_match('/\b(fixed asset|assets?|अचल संपत्ति|फिक्स्ड एसेट)\b/iu',$question))return 'assets';
    if(preg_match('/\b(loans?|repayment|कर्ज|ऋण|लोन)\b/iu',$question))return 'loans';
    if(preg_match('/\b(suppliers?|vendors?|सप्लायर|आपूर्तिकर्ता)\b/iu',$question))return 'suppliers';
    if(preg_match('/\b(purchases?|procurement|खरीद)\b/iu',$question))return 'purchases';
    if(preg_match('/\b(products?|stock|inventory|उत्पाद|प्रोडक्ट|स्टॉक)\b/iu',$question))return 'products';
    if(preg_match('/\b(expenses?|expense|खर्च)\b/iu',$question))return 'expenses';
    if(preg_match('/\b(tds|tcs|withholding)\b/iu',$question))return 'tds';
    if(preg_match('/\b(invoice|bill|receivable|outstanding|बिल|इनवॉइस|बकाया)\b/iu',$question))return 'due';
    return null;
}

function bcChatConversationContext(array $args): array
{
    $clean=static function($context): array {
        if(!is_array($context))return [];
        $result=[];
        foreach(['invoiceId'=>100,'invoiceNo'=>100] as $key=>$max) {
            if(isset($context[$key])&&is_scalar($context[$key])) {
                $value=trim((string)$context[$key]);
                if($value!==''&&mb_strlen($value)<=$max)$result[$key]=$value;
            }
        }
        $topic=$context['verifiedTopic']??$context['topic']??null;
        if(is_string($topic)&&in_array($topic,['gst','tds','due','expenses','profit','payables','stock','sales','overview','payroll','assets','products','suppliers','purchases','loans'],true))$result['verifiedTopic']=$topic;
        return $result;
    };
    $context=$clean($args['context']??null);
    $history=$args['history']??null;
    if(is_array($history)) {
        foreach(array_reverse(array_slice($history,-10)) as $entry) {
            if(!is_array($entry)||($entry['role']??null)!=='assistant')continue;
            $context=$clean($entry['context']??null);
            break;
        }
    }
    return $context;
}

/**
 * Canonical target aliases allowed for user-taught chat vocabulary.
 */
function bcChatCanonicalTarget(string $rawTarget): ?string
{
    $key = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $rawTarget) ?? ''), 'UTF-8');
    $key = preg_replace('/^[\s?!.।"\']+|[\s?!.।"\']+$/u', '', $key) ?? $key;
    static $map = [
        'sales' => 'turnover', 'turnover' => 'turnover', 'bikri' => 'turnover', 'बिक्री' => 'turnover', 'कारोबार' => 'turnover',
        'profit' => 'profit', 'net profit' => 'profit', 'pnl' => 'profit', 'p&l' => 'profit',
        'munafa' => 'profit', 'fayda' => 'profit', 'loss' => 'profit',
        'मुनाफा' => 'profit', 'लाभ' => 'profit', 'प्रॉफिट' => 'profit', 'नुकसान' => 'profit',
        'gst' => 'gst', 'जीएसटी' => 'gst', 'tax' => 'gst',
        'stock' => 'stock', 'inventory' => 'stock', 'स्टॉक' => 'stock', 'माल' => 'stock',
        'expenses' => 'expenses', 'expense' => 'expenses', 'kharcha' => 'expenses', 'kharch' => 'expenses', 'खर्च' => 'expenses', 'व्यय' => 'expenses',
        'receivables' => 'receivables', 'due' => 'receivables', 'dues' => 'receivables', 'udhar' => 'receivables',
        'baki' => 'receivables', 'bakaya' => 'receivables', 'बकाया' => 'receivables', 'बाकी' => 'receivables', 'उधार' => 'receivables',
        'payables' => 'payables', 'suppliers' => 'payables', 'supplier due' => 'payables', 'dena' => 'payables',
        'business summary' => 'business summary', 'summary' => 'business summary', 'overview' => 'business summary', 'सारांश' => 'business summary',
        'gst turnover' => 'gst turnover', 'turnover gst' => 'gst turnover',
        'print' => 'print', 'प्रिंट' => 'print',
        'view' => 'view', 'देखो' => 'view',
    ];
    return $map[$key] ?? null;
}

// Personal model state is never included in the shared training archive.
function bcPersonalMindScope(string $fy): string
{
    $scope = bcAiScope($fy);
    if (($_SESSION['billcraft_account_user_type'] ?? 'admin') !== 'client') return $scope;
    $id = (int)($_SESSION['billcraft_account_client_id'] ?? 0);
    if ($id < 1) throw new RuntimeException('Client identity required.');
    return hash('sha256', $scope . ':client:' . $id);
}

function bcPersonalModels(string $fy, array $options, array $updates = [], bool $includeShared=false): array
{
    $scope = bcPersonalMindScope($fy);
    $store = bcAiStorage();
    $allowed = [];
    if (!empty($options['businessLearning'])) $allowed = ['amount','invoice','rules'];
    if (!empty($options['learning'])) $allowed[] = 'reports';
    if (!empty($options['learning']) && !empty($options['adaptive'])) $allowed[]='strategy';
    if ($updates) {
        if (count($updates)>6) throw new InvalidArgumentException('Too many models.');
        $samples=[];
        $store->beginTransaction();
        try {
            foreach ($updates as $slot=>$change) {
                $data = $change['data'] ?? null;
                $base = $change['base'] ?? null;
                if (!in_array($slot,$allowed,true) || !is_string($base) || !is_string($data)
                    || strlen($data)>98304 || !is_array($model=json_decode($data,true,16))
                    || ($slot==='strategy' && !AiDiagnostics::validStrategy($model))) {
                    throw new InvalidArgumentException('Invalid model.');
                }
                // Compare under lock so a stale tab cannot roll back newer learning.
                $args = [$scope,$slot];
                $store->prepare("INSERT INTO billcraft_admin_ai_snapshots(scope_key,module,mind_slot,mind_payload)
                    VALUES (?, 'personal_models', ?, '') ON DUPLICATE KEY UPDATE mind_slot=VALUES(mind_slot)")->execute($args);
                $read = $store->prepare("SELECT mind_payload FROM billcraft_admin_ai_snapshots WHERE scope_key=? AND module='personal_models' AND mind_slot=? FOR UPDATE");
                $read->execute($args);
                $old = $read->fetchColumn();
                if (($old === '' ? '' : hash('sha256',$old)) !== $base) continue;
                $store->prepare("UPDATE billcraft_admin_ai_snapshots SET mind_payload=? WHERE scope_key=? AND module='personal_models' AND mind_slot=?")
                    ->execute([$data,$scope,$slot]);
                if($slot==='strategy')$oldStrategy=$old;
                $samples[$slot]=BrowserLearning::samples($slot,$model,$old);
                $samples['candidates']=($samples['candidates']??[])+BrowserLearning::candidates($slot,$model);
                if ($slot==='rules') {
                    AiDiagnostics::countNew($store,$scope,$slot,AiDiagnostics::newEntries($slot,$old,$data));
                }
            }
            $store->commit();
        } catch (Throwable $e) {
            $store->rollBack();
            throw $e;
        }
        // Personal snapshots are durable before competing for the shared predictor.
        if(array_filter($samples))BrowserLearning::contribute($store,$samples,$oldStrategy??'');
    }
    $q = $store->prepare("SELECT mind_slot,mind_payload FROM billcraft_admin_ai_snapshots WHERE scope_key=? AND module='personal_models'");
    $q->execute([$scope]);
    $models = [];
    foreach ($q as $row) {
        if (!in_array($row['mind_slot'],$allowed,true) || $row['mind_payload']==='') continue;
        $models[$row['mind_slot']] = ['data'=>$row['mind_payload'],'base'=>hash('sha256',$row['mind_payload'])];
    }
    $shared=[];
    if($includeShared && !$updates){
        try {
            $adaptive=!empty($options['learning']) && !empty($options['adaptive']);
            if($adaptive)$shared=BrowserLearning::profile($store);
            $data=BrowserLearning::read($store);
            if($adaptive)$shared['workload']=$data['workload']??BrowserLearning::loadSeed();
            if($adaptive)$shared+=array_intersect_key($data,['reports'=>true,'strategy'=>true]);
            if(!empty($options['businessLearning']))$shared['hints']=BrowserLearning::hints($data);
        }
        catch(Throwable $e){ error_log('Shared browser model unavailable: '.get_class($e)); }
    }
    return ['binding'=>$scope,'models'=>$models,'shared'=>$shared];
}

function bcChatLoadAliases(PDO $pdo, string $fy): array
{
    try {
        $store=bcAiStorage();
        if (!AiPreferences::central($store)['options']['chatLearning']) return [];
        return $store->query("SELECT phrase,target FROM billcraft_chat_review WHERE approved_at IS NOT NULL")
            ->fetchAll(PDO::FETCH_KEY_PAIR);
    } catch (Throwable $e) { return []; }
}

function bcChatSuggestAlias(PDO $pdo, string $fy, string $phrase, string $rawTarget, string $role): ?string
{
    $canonical = bcChatCanonicalTarget($rawTarget);
    $clean = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $phrase) ?? ''), 'UTF-8');
    $clean = preg_replace('/^[\s?!.।"\']+|[\s?!.।"\']+$/u', '', $clean) ?? $clean;
    if ($canonical === null || $clean === '' || mb_strlen($clean, 'UTF-8') > 60) {
        return null;
    }
    if (preg_match('/\b(?:sales|gst|stock|turnover|expenses|receivables|profit|pnl|bikri|kharcha|bakaya|summary|due)\b|बिक्री|खर्च|बकाया|जीएसटी|स्टॉक/iu', $clean)) {
        return null;
    }
    if (!in_array($role, ['admin', 'read_write'], true)) {
        return null;
    }
    $store = bcAiStorage();
    if (!AiPreferences::central($store)['options']['chatLearning']) return null;
    if (!preg_match('/^[\p{L}\p{M}][\p{L}\p{M} ]*$/uD',$clean)) return null;
    return ChatReview::suggest($store,bcPersonalMindScope($fy),$clean,$canonical) ? $canonical : null;
}

function bcChatAliasNormalize(PDO $pdo, string $fy, string $question): string
{
    $aliases = bcChatLoadAliases($pdo, $fy);
    if (!$aliases) {
        return $question;
    }
    uksort($aliases, static fn(string $a, string $b): int => mb_strlen($b, 'UTF-8') <=> mb_strlen($a, 'UTF-8'));
    foreach ($aliases as $phrase => $target) {
        $escaped = preg_replace('/\s+/u', '\s+', preg_quote($phrase, '~')) ?? preg_quote($phrase, '~');
        $question = preg_replace('~(?<![\p{L}\p{M}\p{N}_])' . $escaped . '(?![\p{L}\p{M}\p{N}_])~iu', $target, $question) ?? $question;
    }
    return $question;
}

function bcChatParseInlineTeach(string $question): ?array
{
    $q = trim($question);
    if (preg_match('/^(?:remember|(?:ise\s+)?yaa?d\s+rakh(?:o|na|an)|(?:इसे\s+)?याद\s+रख(?:ो|ना))\s*:?\s*(.+?)\s*=\s*(.+)$/iu', $q, $m)) {
        return ['phrase' => $m[1], 'target' => $m[2]];
    }
    if (preg_match('/^(.+?)\s+(?:ka\s+matlab|का\s+मतलब|matlab|मतलब|means)\s+(.+?)(?:\s+(?:hai|h|hota hai|होता है|था|है))?[.।!]?$/iu', $q, $m)
        && !preg_match('/\b(?:kya|what|does|why|kyun|kaise|how)\b/iu', $m[2])) {
        return ['phrase' => $m[1], 'target' => $m[2]];
    }
    if (preg_match('/^([\p{L}\p{M}][\p{L}\p{M}\s]{0,40}?)\s*=\s*([\p{L}\p{M}][\p{L}\p{M}\s&]{0,40}?)[.।!]?$/iu', $q, $m)
        && !preg_match('/\b(?:qty|quantity|rate|price|gst|discount|date)\b/iu', $m[1])) {
        return ['phrase' => $m[1], 'target' => $m[2]];
    }
    return null;
}

function bcChatReply(PDO $pdo, string $db, string $fy, array $args, string $role, string $userType): array
{
    $text=trim((string)($args['question']??''));
    if ($text==='' || mb_strlen($text)>2000) throw new InvalidArgumentException('Enter up to 2000 characters.');
    $teach = is_array($args['teach'] ?? null) ? $args['teach'] : bcChatParseInlineTeach($text);
    if ($teach !== null) {
        $queued = ($args['learnPattern'] ?? true) !== false && is_string($teach['phrase']??null)
            && is_string($teach['target']??null)
            && bcChatSuggestAlias($pdo,$fy,$teach['phrase'],$teach['target'],$role)!==null;
        return ['aliasSaved'=>false,'reviewRequested'=>$queued,'understood'=>true,
            'answer'=>$queued ? 'सुझाव एडमिन समीक्षा के लिए भेजा गया है।' : 'यह सुझाव नहीं भेजा जा सका।'];
    }
    if (($args['learnPattern'] ?? true) !== false) {
        $text = bcChatAliasNormalize($pdo, $fy, $text);
    }
    // Accept the common customer-first wording as well as "create bill for …".
    $text=preg_replace('/^(.{1,100}?)\s+(?:ka|का)\s+(?:bill|invoice|बिल)\s+(?:banao|बनाओ|बनाएं)\s*[,;:]?\s*(.*)$/iu','create bill $1, $2',$text);
    $context=bcChatConversationContext($args);
    $draft=null;
    if(bcAiIsPayFollowUp($text)) {
        if(($context['verifiedTopic']??'')==='gst'&&!isset($context['invoiceId'])&&!isset($context['invoiceNo'])) {
            if(!in_array($role,['admin','read_write'],true))return ['answer'=>'GST challan payment ke liye read-only access par payment record nahi ki ja sakti.'];
            return ['answer'=>'Live GST balance refresh karke challan preview kholें। Payment sirf agle confirmation ke baad record hoga.',
                'verifiedTopic'=>'gst','actions'=>[['type'=>'pay_gst']]];
        }
        $moduleAction=bcAiPaymentModule((string)($context['verifiedTopic']??''));
        if($moduleAction&&!isset($context['invoiceId'])&&!isset($context['invoiceNo'])) {
            if(!in_array($role,['admin','read_write'],true))return ['answer'=>'इस खाते से भुगतान दर्ज नहीं किया जा सकता।'];
            return ['answer'=>'कृपया संबंधित मॉड्यूल में सही रिकॉर्ड, राशि और भुगतान माध्यम चुनें। कोई भुगतान अभी दर्ज नहीं हुआ है.',
                'verifiedTopic'=>$context['verifiedTopic'],'actions'=>[['type'=>$moduleAction]]];
        }
        $invoice=bcAiResolveContextInvoice($pdo,$fy,$context);
        if(!$invoice)return ['answer'=>'किस बिल का payment करना है? पहले बिल नंबर बताएं या बिल की जानकारी खोलें।'];
        if(($invoice['invType']??'Tax Invoice')==='Proforma Invoice')return ['answer'=>'Proforma invoice में payment receipt रिकॉर्ड नहीं हो सकती।'];
        $invoiceId=(string)($invoice['id']??'');
        $balance=bcInvoiceRecordedBalance($pdo,$fy,$invoice,$invoiceId);
        if($balance['amountDue']<=0.005)return ['answer'=>'इस बिल का कोई बकाया नहीं है।'];
        if(!in_array($role,['admin','read_write'],true))return ['answer'=>'इस खाते से रिकॉर्ड केवल देख सकते हैं।'];
        $draft=['proposal'=>bcAiCleanProposal(['collection'=>'payments','record'=>[
            'inv'=>$invoiceId,'invoiceNo'=>(string)($invoice['no']??''),
            'customerName'=>(string)($invoice['customer']??''),'fullPayment'=>true
        ]])];
    } elseif(bcAiIsPrintFollowUp($text) || bcAiIsViewFollowUp($text)) {
        $isPrint=bcAiIsPrintFollowUp($text);
        $invoice=bcAiResolveContextInvoice($pdo,$fy,$context);
        if(!$invoice)return ['answer'=>'किस बिल को ' . ($isPrint ? 'प्रिंट' : 'देखना') . ' है? पहले बिल नंबर लिखें (जैसे INV-0012)।','follow'=>'lookup'];
        $invId=(string)($invoice['id']??'');
        $invNo=(string)($invoice['no']??$invId);
        return [
            'understood'=>true,
            'intent'=>'invoice_lookup',
            'invoiceId'=>$invId,
            'invoiceNo'=>$invNo,
            'verifiedTopic'=>'invoice',
            'autoAction'=>$isPrint?'print_invoice':'view_invoice',
            'actions'=>[['type'=>'print_invoice'],['type'=>'view_invoice']],
            'answer'=>$isPrint
                ? "बिल {$invNo} प्रिंट के लिए खोला जा रहा है।"
                : "बिल {$invNo} प्रीव्यू के लिए खोला जा रहा है।",
        ];
    } else {
        $plan=bcReportQuestion($text);
        if ($plan!==null) return bcReportRead($pdo,$fy,$plan);
        $draft=bcChatDraft($text);
    }
    if ($draft===null) {
        $trend=bcBookAnswer($pdo,$fy,$text);
        if ($trend!==null) return ['answer'=>$trend];
        $args['question']=bcAiNormalizeBusinessQuestion(preg_replace('/\bnivoice\b/i','invoice',$text));
        $response=bcMicroAiExecuteTool($pdo,$fy,'reason.ask',$args,$role,$userType);
        $result=array_intersect_key($response,array_flip(['answer','rows','invoiceNo','invoiceId','verifiedTopic','intent','amountDue','understood']));
        $topic=$result['verifiedTopic']??null;
        if(!is_string($topic)||$topic==='') {
            $topic=bcAiPaymentTopicFromQuestion($text);
            if($topic!==null&&preg_match('/\b(pay|payment|paid|payable|payables|pending|due|outstanding|repayment)\b|भुगतान|पेमेंट|बकाया|बाकी|देना है/iu',$text))
                $result['verifiedTopic']=$topic;
            else $topic=null;
        }
        if(($result['intent']??'')==='invoice_lookup'&&!empty($result['invoiceId'])) {
            $invActions=[['type'=>'view_invoice'],['type'=>'print_invoice']];
            if(($result['amountDue']??0)>0.005&&in_array($role,['admin','read_write'],true))$invActions[]=['type'=>'pay_invoice'];
            $result['actions']=$invActions;
            if(preg_match('/\b(print|chapo|chhapo)\b|प्रिंट|छापो|छपा/iu',$text))$result['autoAction']='print_invoice';
            elseif(preg_match('/\b(view|open|preview|kholo)\b|खोलो/iu',$text))$result['autoAction']='view_invoice';
        }
        if(($result['verifiedTopic']??'')==='gst'&&in_array($role,['admin','read_write'],true))
            $result['actions']=[['type'=>'pay_gst']];
        elseif($topic!==null&&($moduleAction=bcAiPaymentModule($topic))&&in_array($role,['admin','read_write'],true))
            $result['actions']=[['type'=>$moduleAction]];
        return $result;
    }
    if (!in_array($role,['admin','read_write'],true)) return ['answer'=>'इस खाते से रिकॉर्ड केवल देख सकते हैं।'];
    if (!isset($draft['proposal'])) return $draft;
    $target=bcAiTarget($pdo);
    if (!in_array($target['role'],['admin','read_write'],true)) throw new RuntimeException('Read-only account.');
    $proposal=$draft['proposal'];
    $token=bin2hex(random_bytes(24));
    $pending=['token'=>$token,'policy'=>'append-only-v1','database'=>$db,'financialYear'=>$fy,
        'email'=>$target['email'],'role'=>$target['role'],'clientId'=>(int)($_SESSION['billcraft_account_client_id']??0),
        'proposal'=>$proposal,'createdAt'=>time(),'preview'=>null];
    if ($proposal['collection']==='invoices') {
        $matches=bcAiFindInvoiceCandidates($pdo,$fy,$proposal);
        foreach ($matches['items'] as $item) {
            if (!$item['matches']) return ['answer'=>'प्रोडक्ट नहीं मिला — '.$item['query'].'। पहले प्रोडक्ट जोड़ें या सही नाम लिखें।'];
        }
        $pick=static fn($r)=>array_intersect_key($r,array_flip(['id','name','phone','sale','buy']));
        $matches['customers']=array_map($pick,$matches['customers']);
        foreach ($matches['items'] as $i=>$item) $matches['items'][$i]['matches']=array_map($pick,$item['matches']);
        $proposal['candidates']=$matches;
    }
    if ($proposal['collection']==='payments') {
        $matches=bcAiFindPaymentCandidates($pdo,$fy,$proposal);
        if(!$matches['invoices'])return ['answer'=>'इस बिल में कोई शेष बकाया नहीं मिला।'];
        $proposal['candidates']=$matches;
    }
    if (session_status()!==PHP_SESSION_ACTIVE && !session_start()) throw new RuntimeException('Session expired.');
    if (!accountAuthenticatedFor($db) || (int)($_SESSION['billcraft_account_client_id']??0)!==$pending['clientId']) {
        session_write_close();
        throw new RuntimeException('Workspace changed.');
    }
    $_SESSION['billcraft_ai_pending_proposal']=$pending;
    session_write_close();
    return ['answer'=>'ड्राफ़्ट तैयार है। सेव करने से पहले प्रीव्यू जाँचें।','proposal'=>['token'=>$token]+$proposal];
}

function bcMicroAiExecuteTool(PDO $pdo, string $financialYear, string $tool, array $args, string $role, string $userType): array
{
    $isAdmin = ($role === 'admin' && $userType !== 'client');

    if ($tool === 'db.report') return bcReportRead($pdo,$financialYear,$args);

    if ($tool === 'db.paginate') {
        $collection = (string)($args['collection'] ?? '');
        if (!isset(BILLCRAFT_TABLES[$collection])) {
            throw new InvalidArgumentException("Unknown collection '{$collection}'.");
        }
        $table = BILLCRAFT_TABLES[$collection];
        $page = max(1, (int)($args['page'] ?? 1));
        $limit = max(1, min(200, (int)($args['limit'] ?? 25)));
        $search = (string)($args['search'] ?? '');
        $sort = (string)($args['sort'] ?? 'record_id');
        $dir = (string)($args['dir'] ?? 'DESC');
        $lowStock = !empty($args['lowStock']);
        $status = $collection === 'invoices' ? (string)($args['status'] ?? '') : '';
        $result = BillCraftServerCalc::loadPaginatedTable($pdo, $table, $financialYear, $page, $limit, $search, $sort, $dir, $lowStock, $status, $collection === 'suppliers');
        return [
            'collection' => $collection,
            'records' => $result['records'],
            'pagination' => $result['pagination'],
        ];
    }

    if ($tool === 'db.record') {
        $collection = (string)($args['collection'] ?? '');
        $allowedCollections = array_merge(BILLCRAFT_COLLECTIONS, ['settings', 'openingBalances']);
        if (!in_array($collection, $allowedCollections, true) || !isset(BILLCRAFT_TABLES[$collection])) {
            throw new InvalidArgumentException('Unknown record collection.');
        }
        $recordId = trim((string)($args['recordId'] ?? ''));
        if ($recordId === '' || strlen($recordId) > 190) {
            throw new InvalidArgumentException('A valid record ID is required.');
        }
        $table = BILLCRAFT_TABLES[$collection];
        if ($collection === 'invoices' && !empty($args['registerOnly'])) {
            $record = bcPaymentHeader($pdo,$financialYear,$recordId);
            if (!$record) throw new InvalidArgumentException('Requested invoice was not found.');
        } else {
            $statement = $pdo->prepare('SELECT * FROM `' . $table . '` WHERE financial_year = ? AND record_id = ? LIMIT 1');
            $statement->execute([$financialYear, $recordId]);
            $row = $statement->fetch();
            if (!$row) {
                throw new InvalidArgumentException('Requested record was not found.');
            }
            $record = decodeRecord($pdo, $row);
        }
        if ($collection === 'purchases' && !empty($args['registerOnly'])) {
            $rows = [$record];
            BillCraftServerCalc::purchaseRegisterStatuses($pdo, $financialYear, $rows);
            $record = $rows[0];
        } elseif ($collection === 'purchases') {
            $settlements = BillCraftServerCalc::calculateSupplierLedger($pdo, $financialYear)['purchaseSettlements'];
            $record = array_replace($record, $settlements[$recordId] ?? []);
        } elseif ($collection === 'invoices') {
            $invSettings = loadRecordTable($pdo, BILLCRAFT_TABLES['settings'], $financialYear)[0] ?? [];
            $paidAmount = (bcReceiptTotals($pdo,$financialYear,[$recordId])[$recordId]['paid'] ?? 0.0)
                + (float)($record['tds194qAmount'] ?? 0);
            $creditImpact = bcDeltaInvoiceCredit($pdo, $financialYear, ['id' => $recordId, 'no' => (string)($record['no'] ?? '')]);
            $balance = max(0.0, (float)($record['total'] ?? $record['grandTotal'] ?? 0) - $paidAmount - $creditImpact);
            $record['paid'] = round($paidAmount, 2);
            $record['creditImpact'] = round($creditImpact, 2);
            $record['amountDue'] = round($balance, 2);
            $record['amountAfterTds'] = round(max(0.0, (float)($record['total'] ?? $record['grandTotal'] ?? 0) - (float)($record['tds194qAmount'] ?? 0)), 2);
            $record['msmeInterest'] = BillCraftServerCalc::calculateInvoiceMsmeInterest(
                $invSettings,
                $record,
                $balance,
                (string)($record['due'] ?? '')
            );
        }
        return [
            'collection' => $collection,
            'recordId' => $recordId,
            'record' => $record,
        ];
    }

    if ($tool === 'db.paginate_batch') {
        $requests = $args['requests'] ?? [];
        if (!is_array($requests) || count($requests) === 0 || count($requests) > 6) {
            throw new InvalidArgumentException('Provide 1 to 6 pagination slices.');
        }
        $pages = [];
        foreach ($requests as $idx => $item) {
            if (!is_array($item)) continue;
            $key = is_string($item['key'] ?? null) ? $item['key'] : (string)$idx;
            $pages[$key] = bcMicroAiExecuteTool($pdo, $financialYear, 'db.paginate', $item, $role, $userType);
        }
        return ['pages' => $pages];
    }

    if ($tool === 'db.search') {
        $collection = (string)($args['collection'] ?? 'products');
        if (!in_array($collection, ['customers', 'products', 'suppliers', 'expenses'], true)) {
            throw new InvalidArgumentException('Search collection must be customers, products, suppliers, or expenses.');
        }
        $query = trim((string)($args['query'] ?? ''));
        if (($query === '' && $collection !== 'products') || mb_strlen($query) > 128) {
            throw new InvalidArgumentException('Search query must be 1 to 128 characters.');
        }
        $limit = max(1, min(15, (int)($args['limit'] ?? 8)));
        $supplierType = $collection === 'suppliers' ? ((string)($args['supplierType'] ?? 'regular')) : '';
        if ($collection === 'suppliers' && !in_array($supplierType, ['regular', 'expense'], true)) {
            $supplierType = 'regular';
        }
        $records = BillCraftServerCalc::loadSuggestions($pdo, $collection, $financialYear, $query, $limit, $supplierType, !empty($args['invoiceLookup']), true);
        if ($collection === 'products') {
            enrichProductsWithCurrentStock($pdo, $financialYear, $records, false, !empty($args['invoiceLookup']));
        }
        return ['collection' => $collection, 'records' => $records];
    }

    if ($tool === 'calc.split_summary') {
        $slices = is_array($args['slices'] ?? null) ? $args['slices'] : ['cards', 'counts'];
        return bcMicroAiSplitSummary($pdo, $financialYear, $slices);
    }

    if ($tool === 'queue.status') {
        bcDeltaEnsureSchema($pdo);
        bcReportCacheEnsureSchema($pdo);
        bcSearchIndexEnsureSchema($pdo);
        $st = $pdo->prepare('SELECT initialized, revision, initialized_at FROM billcraft_delta_state WHERE financial_year = ? LIMIT 1');
        $st->execute([$financialYear]);
        $delta = $st->fetch(PDO::FETCH_ASSOC) ?: ['initialized' => 0, 'revision' => 0, 'initialized_at' => null];
        $recalc = null;
        $rq = $pdo->prepare("SELECT meta_json FROM billcraft_master_totals WHERE financial_year = ? AND card_group = 'system' AND metric_key = 'recalc_state' LIMIT 1");
        $rq->execute([$financialYear]);
        $rawRecalc = $rq->fetchColumn();
        if (is_string($rawRecalc)) $recalc = json_decode($rawRecalc, true);
        return [
            'financialYear' => $financialYear,
            'delta' => $delta,
            'searchIndexPending' => bcSearchIndexPendingCollections($pdo, $financialYear),
            'recalcActive' => is_array($recalc) && !empty($recalc['active']),
            'recalcState' => is_array($recalc) ? [
                'processedCount' => (int)($recalc['processedCount'] ?? 0),
                'totalCount' => (int)($recalc['totalCount'] ?? 0),
                'collectionIndex' => (int)($recalc['collectionIndex'] ?? 0),
            ] : null,
        ];
    }

    if ($tool === 'optimize.diagnose') {
        return bcMicroAiDiagnoseDatabase($pdo, $financialYear, $isAdmin);
    }

    if ($tool === 'optimize.auto_heal') {
        if (!$isAdmin) {
            throw new RuntimeException('Only the workspace owner can run automatic database optimization repairs.');
        }
        return bcMicroAiAutoHeal($pdo, $financialYear);
    }

    if ($tool === 'calc.recalc_micro_slice') {
        if (!$isAdmin) {
            throw new RuntimeException('Only the workspace owner can run recalculation micro-slices.');
        }
        $collection = (string)($args['collection'] ?? '');
        if (!isset(BILLCRAFT_TABLES[$collection])) {
            throw new InvalidArgumentException('Valid collection required for recalculation micro-slice.');
        }
        $batchResult = bcSearchIndexBackfillBatch($pdo, $financialYear, $collection, max(50, min(250, (int)($args['limit'] ?? 150))));
        return ['collection' => $collection, 'searchIndex' => $batchResult];
    }

    if ($tool === 'learn.sample') {
        if (!$isAdmin) throw new RuntimeException('Only the owner can start training.');
        $counts = bcMicroAiCollectionCounts($pdo, $financialYear);
        arsort($counts);
        $observations = [];
        foreach ($counts as $domain=>$count) {
            if (!$count || in_array($domain,['settings','openingBalances'],true)) continue;
            $start = hrtime(true);
            $rows = $pdo->query('SELECT record_id FROM ' . quoteColumn(BILLCRAFT_TABLES[$domain]) .
                ' WHERE financial_year=' . $pdo->quote($financialYear) . ' ORDER BY record_id DESC LIMIT 10')->fetchAll(PDO::FETCH_COLUMN);
            if ($rows) $observations[] = ['collection'=>$domain,'elapsedMs'=>(hrtime(true)-$start)/1e6,'pageSize'=>10];
            if (count($observations) >= 4) break;
        }
        return ['counts'=>$counts,'observations'=>$observations,'profile'=>bcMicroAiLoadProfile($pdo,$financialYear,$counts)];
    }

    if ($tool === 'learn.profile') {
        return bcMicroAiLoadProfile($pdo, $financialYear);
    }

    if ($tool === 'api.migration_report') {
        $profile = bcMicroAiLoadProfile($pdo, $financialYear);
        return [
            'financialYear' => $financialYear,
            'mcpMigration' => $profile['mcpMigration'] ?? [],
            'blueprint' => bcMicroAiApiBlueprint(),
            'apiActions' => $profile['apiActions'] ?? [],
            'apiTransitions' => $profile['apiTransitions'] ?? [],
            'learningLog' => $profile['learningLog'] ?? [],
        ];
    }

    if ($tool === 'learn.record') {
        if (!$isAdmin) {
            throw new RuntimeException('Only the workspace owner can persist Micro-AI learning to MySQL.');
        }
        $observations = is_array($args['observations'] ?? null) ? $args['observations'] : [];
        // Keep browser challengers local. Server training uses verified receipts.
        $brainUpdate = null;
        require_once __DIR__.'/AiDiagnostics.php';
        $books = ($args['learnBooks']??false)===true;
        $run = bin2hex(random_bytes(8));
        AiDiagnostics::mark($financialYear,$run,'running',$books);
        AiDiagnostics::workerEpoch($financialYear,$args['brain']['epochs']??null);
        try {
            $result = bcMicroAiRecordLearning($pdo,$financialYear,$observations,[],$brainUpdate,$books,
                is_array($args['receipts']??null)?$args['receipts']:[]);
            AiDiagnostics::mark($financialYear,$run,empty($result['learningDeferred'])?'saved':'deferred',$books);
            return $result;
        } catch (DefenceStorageUnavailable) {
            AiDiagnostics::mark($financialYear,$run,'deferred',$books);
            return ['learningDeferred'=>true,'reason'=>'defence_offline'];
        } catch (Throwable $e) {
            AiDiagnostics::mark($financialYear,$run,'failed',$books);
            throw $e;
        }
    }

    if ($tool === 'reason.ask') {
        $question = trim((string)($args['question'] ?? ''));
        $language = ($args['language'] ?? 'en') === 'hi' ? 'hi' : 'en';
        if ($question === '' || mb_strlen($question) > 2000) {
            throw new InvalidArgumentException('Enter a question up to 2000 characters.');
        }
        if (preg_match('/^(?:hi+|hello|hey|नमस्ते|namaste|help)[!.?]*$/iu',$question)) {
            return ['answer'=>'नमस्ते! आप बिल का नंबर पूछ सकते हैं या नया बिल, ग्राहक या प्रोडक्ट जोड़ सकते हैं।'];
        }
        $verifiedTopic=null;
        $answer = bcLocalReport($pdo,$financialYear,$question,$language,$verifiedTopic);
        if ($answer === null) $answer = bcAiInvoiceBalanceAnswer($pdo,$financialYear,$question,$language);
        if ($answer !== null) {
            return ['understood'=>true,'intent'=>'report','verifiedTopic'=>$verifiedTopic,'title'=>$financialYear,'answer'=>$answer,
                'followUps'=>['Total sales','Stock value','Pending receivables','GST summary']];
        }
        // Questions can contain customer identifiers. Keep them out of shared event logs.
        $ans = bcMicroAiReasonQuery($pdo,$financialYear,$question,$language,$role,$userType);
        return $ans;
    }

    if ($tool === 'data.manage') {
        return bcMicroAiManageData($pdo, $financialYear, $isAdmin);
    }

    if ($tool === 'ai.plan') {
        $goal = trim((string)($args['goal'] ?? $args['question'] ?? ''));
        if ($goal === '' || mb_strlen($goal) > 2000) {
            throw new InvalidArgumentException('Provide a goal up to 2000 characters.');
        }
        $plan = AutonomousPlanner::planGoal($goal, [
            'isAdmin' => $isAdmin,
            'dbConnected' => true,
            'fy' => $financialYear,
            'language' => ($args['language'] ?? 'en') === 'hi' ? 'hi' : 'en',
        ]);
        if (!empty($args['execute']) && $plan['feasible']) {
            $checkpoint = is_array($args['checkpoint'] ?? null) ? $args['checkpoint'] : [];
            $exec = AutonomousPlanner::executePlan($plan, static function (array $step) use ($pdo, $financialYear, $role, $userType) {
                $t = (string)$step['tool'];
                if ($t === 'optimize.auto_heal' || ($step['permission'] ?? '') === 'owner') {
                    throw new RuntimeException('Mutating owner step requires direct confirmed call.');
                }
                return bcMicroAiExecuteTool($pdo, $financialYear, $t, (array)($step['input'] ?? []), $role, $userType);
            }, $checkpoint);
            return $plan + ['execution' => $exec];
        }
        return $plan;
    }

    if ($tool === 'ai.reconcile') {
        return FinancialReconciler::reconcile($pdo, $financialYear);
    }

    if ($tool === 'ai.diagnose_minds') {
        $stmt = bcAiStorage()->prepare('SELECT memory_json FROM billcraft_admin_ai_profiles WHERE financial_year = ? AND scope_key = ? LIMIT 1');
        $stmt->execute([$financialYear, bcAiScope($financialYear)]);
        $rawMem = $stmt->fetchColumn();
        $decoded = is_string($rawMem) ? json_decode($rawMem, true) : null;
        $mindState = is_array($decoded['mind'] ?? null) ? $decoded['mind'] : [];
        $defenceOnline = DefenceStore::readyForLearning(bcAiStorage());
        $secMode = 'normal';
        $secDiagState = [];
        if (function_exists('bcPortalDb')) {
            try {
                $portal = bcPortalDb(2);
                $lc = (int)$portal->query("SELECT COALESCE(SUM(event_count),0) FROM billcraft_security_events WHERE action_key='targeted_rate_limit' AND last_seen >= UTC_TIMESTAMP() - INTERVAL 1 HOUR")->fetchColumn();
                $secMode = $lc >= 12 ? 'containment' : ($lc >= 3 ? 'elevated' : 'normal');
            } catch (Throwable) {}
        }
        $diag = SelfDiagnosisEngine::diagnose($mindState, $secDiagState, [
            'sourceRevision' => MindKnowledge::revision(),
            'defenceStoreOnline' => $defenceOnline,
            'avgLatencyMs' => (float)($decoded['avgMs'] ?? 0.0),
        ]);
        $budget = AdaptiveResourceBudgeter::allocate([
            'securityMode' => $secMode,
            'avgRequestMs' => (float)($decoded['avgMs'] ?? 15.0),
        ]);
        return $diag + ['budget' => $budget, 'securityMode' => $secMode];
    }

    if ($tool === 'ai.capabilities') {
        $defenceOnline = DefenceStore::readyForLearning(bcAiStorage());
        return AutonomousTechnicalRegistry::capabilities($isAdmin, $role, true, $defenceOnline);
    }

    throw new InvalidArgumentException("Unknown MCP tool '{$tool}'.");
}

function bcMicroAiMoney(float $v): string
{
    return '₹' . number_format($v, 2);
}

/**
 * Multi-step, database-grounded reasoning engine for BillCraft Micro-AI.
 */
function bcMicroAiReasonQuery(PDO $pdo, string $financialYear, string $rawQuestion, string $language, string $role, string $userType): array
{
    $question = function_exists('bcAiNormalizeBusinessQuestion')
        ? bcAiNormalizeBusinessQuestion($rawQuestion)
        : trim($rawQuestion);
    $qLower = mb_strtolower($question, 'UTF-8');
    $isAdmin = ($role === 'admin' && $userType !== 'client');
    $hi = ($language === 'hi') || preg_match('/\b(kya|kitna|kitne|kitni|kaun|kaise|kyun|kyon|kahan|kab|batao|bataiye|dikhao|dikhaiye|munafa|fayda|nuksan|bikri|kharcha|kharche|baki|bakaya|udhar|paisa|paise|dukan|kam|zyada|jyada|sahi|karo|hua|hui|hai|hain|mera|meri|mere|aaj|kal|mahina|mahine|saal|hafta|hisaab|hisab|grahak|vyapar|saman|maal|bhugtan|chahiye|milega|shukriya|dhanyawad|namaste)\b|[\x{0900}-\x{097F}]/iu', $question) === 1;

    $reasoning = [];
    $metrics = [];
    $rows = [];
    $followUps = [];

    // 1. Greeting / Capability Check
    if (preg_match('/\A\s*(hi+|hello|hey|namaste|namaskar|good morning|good afternoon|good evening|kya kar sakte ho|aap kya karte ho|kaise ho|kya haal|who are you|help|madad|shukriya|dhanyawad|thanks|thank you|नमस्ते|हेलो|मदद)\s*[!?.]*\z/iu', $question)) {
        $counts = bcMicroAiCollectionCounts($pdo, $financialYear);
        $reasoning[] = "1. Checked active workspace {$financialYear} table counts.";
        $reasoning[] = '2. Identified user greeting/help request; prepared grounded workspace overview.';
        $metrics = [
            ['Invoices', number_format((int)($counts['invoices'] ?? 0))],
            ['Customers', number_format((int)($counts['customers'] ?? 0))],
            ['Products', number_format((int)($counts['products'] ?? 0))],
            ['Suppliers', number_format((int)($counts['suppliers'] ?? 0))],
        ];
        $answer = $hi
            ? "Namaste! Main aapke {$financialYear} database se seedha judkar hisaab, reason aur calculations karta hoon (Invoices: {$counts['invoices']}, Customers: {$counts['customers']}, Products: {$counts['products']}). Aap pooch sakte hain: munafa kyun kam/zyada hai, aaj ki bikri, GST payable, sabse zyada baki customer, low stock reorder, ya kisi bill (jaise INV-10001) ka status."
            : "Hello! I analyze your live {$financialYear} database ({$counts['invoices']} invoices, {$counts['customers']} customers, {$counts['products']} products). Ask me about today's sales, profit drivers, GST net payable, top unpaid customers, low-stock reorder needs, or any specific invoice number.";
        return [
            'understood' => true,
            'intent' => 'greeting',
            'title' => "Micro-AI Reasoning ({$financialYear})",
            'answer' => $answer,
            'reasoning' => $reasoning,
            'metrics' => $metrics,
            'rows' => [],
            'followUps' => ['Aaj ki bikri aur munafa batao', 'Profit margin aur top kharcha kya hai?', 'GST kitna bharna hai?', 'Kaun sa stock kam hai?'],
        ];
    }

    // 2. App How-To / Navigation Help
    if (preg_match('/\b(kaise|how to|where is|kahan hai|create|banao|banaye|add|import|backup|export|guide|step)\b/iu', $question)
        && preg_match('/\b(invoice|bill|customer|grahak|product|stock|maal|gst|gstr|tds|tax|backup|sqlite|recalculate|ledger|expense|kharcha|payment|bhugtan|client|user|pin|login)\b/iu', $question)
        && !preg_match('/\b(kitna|kitne|how much|due|balance|baki|bakaya|total|count|profit|munafa)\b/iu', $question)) {
        $reasoning[] = '1. Detected BillCraft Pro workflow/navigation question.';
        if (preg_match('/client|sub-?user|pin\b|login/iu', $qLower)) {
            $answer = $hi
                ? 'Naya Client banane ke liye Owner account se "Clients" -> "Create Client" par click karein -> Client Name aur 6-Digit PIN set karein -> "Create Client" dabayein. Client apna naam dropdown se chun kar 6-Digit PIN se turant Workspace mein enter kar sakta hai.'
                : 'To create a client: open Clients (Owner only) -> Create Client -> enter Client Name and a 6-Digit PIN -> click Create Client. Clients select/search their name from the login dropdown and enter with their 6-Digit PIN.';
        } elseif (preg_match('/invoice|bill/iu', $qLower)) {
            $answer = $hi
                ? 'Naya Bill/Invoice banane ke liye left menu mein "Invoices" kholein -> "New Invoice" par click karein -> Customer aur Place of Supply chunein -> Products add karein (GST aur FIFO stock apne-aap calculate hota hai) -> "Save Invoice" dabayein.'
                : 'To create an invoice: open Invoices -> New Invoice -> select Customer & Place of Supply -> add Products (GST & FIFO stock auto-calculate) -> click Save Invoice.';
        } elseif (preg_match('/expense|kharcha|payment|bhugtan/iu', $qLower)) {
            $answer = $hi
                ? 'Kharcha ya payment record karne ke liye left menu mein "Expenses" ya "Payments" kholein -> date, amount, payment mode (Cash/Bank/UPI) aur party/category bhar kar Save karein. Ledger aur Cash/Bank balance apne-aap update ho jaate hain.'
                : 'To record an expense or payment, open Expenses or Payments in the left menu -> enter date, amount, payment mode (Cash/Bank/UPI), and party/category -> Save. Ledger and balances update automatically.';
        } elseif (preg_match('/gst|gstr|tds|tax/iu', $qLower)) {
            $answer = $hi
                ? 'GST ya TDS dekhne ke liye left menu mein "GST / Compliance" kholein — yahan output GST, input credit (ITC), net payable, GSTR reports aur TDS summary ek jagah milte hain.'
                : 'Open GST / Compliance in the left menu to review output GST, input tax credit (ITC), net payable, GSTR reports, and TDS summaries.';
        } elseif (preg_match('/product|stock|maal/iu', $qLower)) {
            $answer = $hi
                ? 'Stock ya Product manage karne ke liye "Products" kholein -> naya product, opening stock, GST rate aur low-stock alert set karein. Bikri/kharid par FIFO costing apne-aap chalti hai.'
                : 'Open Products to add items, opening stock, GST rates, and low-stock thresholds. FIFO costing updates automatically on purchases and sales.';
        } elseif (preg_match('/backup|sqlite|import/iu', $qLower)) {
            $answer = $hi
                ? 'Backup lene ke liye top-right Profile Menu -> "🗄️ SQLite Backup" par click karein. Aap Settings se JSON/SQLite backup import bhi kar sakte hain.'
                : 'To back up your data, open the top-right Profile Menu -> "🗄️ SQLite Backup". You can also restore from Settings -> Import Backup.';
        } elseif (preg_match('/recalculate/iu', $qLower)) {
            $answer = $hi
                ? 'Agar dashboard ya report totals match nahi kar rahe, to Profile Menu -> "🔄 Recalculate" par click karein; Micro-AI use parallel chunks mein rebuild kar dega.'
                : 'To rebuild summary projections, click Profile Menu -> "🔄 Recalculate"; Micro-AI splits the report warmups in parallel.';
        } else {
            $answer = $hi
                ? 'BillCraft Pro mein sabhi modules left navigation bar mein hain: Dashboard, Invoices, Products (Stock/FIFO), Customers, Suppliers, Purchases, Expenses, Banking, GST/Compliance, Clients, aur Reports.'
                : 'All modules are in the left navigation bar: Dashboard, Invoices, Products (Stock/FIFO), Customers, Suppliers, Purchases, Expenses, Banking, GST/Compliance, Clients, and Reports.';
        }
        return [
            'understood' => true,
            'intent' => 'how_to',
            'title' => 'BillCraft Pro Workflow Guide',
            'answer' => $answer,
            'reasoning' => $reasoning,
            'metrics' => [],
            'rows' => [],
            'followUps' => ['Aaj ki bikri batao', 'DB health check karo'],
        ];
    }

    // 3. Specific Customer Contact or Customer Invoices or Specific Invoice Balance
    if (function_exists('bcAiCustomerContactRequest') && ($contactReq = bcAiCustomerContactRequest($question)) !== null && ($contactReq['name'] ?? '') !== '') {
        $reasoning[] = '1. Parsed customer contact request for "' . $contactReq['name'] . '".';
        $reasoning[] = '2. Queried billcraft_customers table in ' . $financialYear . '.';
        $ans = bcAiCustomerContactAnswer($pdo, $financialYear, $contactReq, $hi ? 'hi' : 'en');
        return [
            'understood' => true,
            'intent' => 'customer_contact',
            'title' => 'Customer Contact Lookup',
            'answer' => $ans,
            'reasoning' => $reasoning,
            'metrics' => [],
            'rows' => [],
            'followUps' => ['Inke invoices dikhao', 'Top unpaid customers kaun hain?'],
        ];
    }

    if (function_exists('bcAiCustomerInvoiceName') && ($custInvName = bcAiCustomerInvoiceName($question)) !== null) {
        $reasoning[] = '1. Identified customer invoice history lookup for "' . $custInvName . '".';
        $reasoning[] = '2. Calculated invoice totals, payments, credit notes, and due balances from MySQL.';
        $ans = bcAiCustomerInvoiceAnswer($pdo, $financialYear, $custInvName, $hi ? 'hi' : 'en');
        return [
            'understood' => true,
            'intent' => 'customer_invoices',
            'title' => "Customer Invoices — {$custInvName}",
            'answer' => $ans,
            'reasoning' => $reasoning,
            'metrics' => [],
            'rows' => [],
            'followUps' => ['Total receivables kitna hai?', 'Aaj ki bikri batao'],
        ];
    }

    // Check explicit Invoice Number (INV-xxx, BILL-xxx, or "invoice 1005")
    $invRef = '';
    if (preg_match('/\b(?:INV|BILL|AI)[A-Z0-9._\/-]*\d[A-Z0-9._\/-]*/i', $question, $m)) {
        $invRef = strtoupper(rtrim($m[0], '.'));
    } elseif (preg_match('/(?:\b(?:invoice|bill)\b|इनवॉइस|बिल)\s*(?:(?:no\.?|number|#)\s*)?[:#]?\s*([A-Z0-9._\/-]*\d[A-Z0-9._\/-]*)/iu', $question, $m)) {
        $invRef = strtoupper(rtrim($m[1], '.'));
    }
    if ($invRef !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $invRef)) {
        $reasoning[] = "1. Extracted invoice reference '{$invRef}'.";
        $table = BILLCRAFT_TABLES['invoices'];
        $column = fieldColumnName('no');
        $inv = null;
        if (isset(bcTableColumns($pdo,$table)[$column])) {
            $refs = ctype_digit($invRef) ? [$invRef,'INV-'.$invRef] : [$invRef];
            $stmt = $pdo->prepare('SELECT * FROM '.quoteColumn($table).' WHERE financial_year=? AND UPPER(TRIM('.
                quoteColumn($column).')) IN ('.implode(',',array_fill(0,count($refs),'?')).') LIMIT 2');
            $stmt->execute([$financialYear,...$refs]);
            $found = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if (count($found)>1) return ['answer'=>'Multiple matching invoices. Check the exact number in the invoice register.'];
            if ($found) {
                $inv = decodeRecord($pdo,$found[0]);
                $inv['id'] = $found[0]['record_id'];
            }
        }
        if ($inv) {
            $invId = (string)($inv['id'] ?? '');
            $bal = bcInvoiceRecordedBalance($pdo, $financialYear, $inv, $invId);
            $invNo = (string)($inv['no'] ?? $invRef);
            $cust = (string)($inv['customer'] ?? $inv['customerName'] ?? 'Walk-in');
            $date = (string)($inv['date'] ?? '');
            $due = (float)$bal['amountDue'];
            $paid = (float)$bal['paidAmount'];
            $total = (float)$bal['total'];
            $status = ($inv['invType'] ?? '') === 'Proforma Invoice'
                ? 'Proforma'
                : ($due <= 0.005 ? 'Paid' : ($paid > 0.005 ? 'Partially Paid' : 'Unpaid'));
            $currency=(string)(loadRecordTable($pdo,BILLCRAFT_TABLES['settings'],$financialYear)[0]['currency']??'INR');
            $money=static fn($n)=>$currency.' '.number_format((float)$n,2);
            $lines=["{$invNo} · {$date} · {$financialYear}",($hi?'ग्राहक — ':'Customer — ').$cust];
            foreach ((($inv['items']??[]) ?: ($inv['lines']??[])) as $item) {
                if (!is_array($item)) continue;
                $line=(string)($item['name']??$item['productName']??'Item').' · '.($item['qty']??$item['quantity']??'—');
                if (isset($item['rate'])) $line.=' × '.$money($item['rate']);
                if (isset($item['gst'])) $line.=' · GST '.$item['gst'].'%';
                $lines[]=$line;
            }
            if (is_numeric($inv['gst']??null)) $lines[]='GST — '.$money($inv['gst']);
            $lines[]=($hi?'कुल — ':'Total — ').$money($total).' · '.$status;
            if ($status!=='Proforma') {
                $lines[]=($hi?'प्राप्त — ':'Received — ').$money($paid);
                if ($bal['tds194qAmount']) $lines[]='TDS — '.$money($bal['tds194qAmount']);
                if ($bal['creditImpact']) $lines[]='Credit/debit notes — '.$money($bal['creditImpact']);
                $lines[]=($hi?'बकाया — ':'Due — ').$money($due);
            }
            $answer=implode("\n",$lines);
            return [
                'understood' => true,
                'intent' => 'invoice_lookup',
                'invoiceNo' => $invNo,
                'invoiceId' => (string)($inv['id']??''),
                'amountDue' => $due,
                'title' => "Invoice Analysis — {$invNo}",
                'answer' => $answer,
                'reasoning' => $reasoning,
                'metrics' => $metrics,
                'rows' => [],
                'followUps' => ["{$cust} ka total balance batao", 'Sabse zyada baki kis par hai?'],
            ];
        }
        $reasoning[] = "2. No invoice matched '{$invRef}' in {$financialYear}.";
        return [
            'understood' => true,
            'intent' => 'invoice_not_found',
            'title' => "Invoice Not Found ({$invRef})",
            'answer' => $hi
                ? "{$financialYear} mein invoice number '{$invRef}' nahi mila. Kripya sahi invoice number check karein."
                : "Invoice '{$invRef}' was not found in {$financialYear}. Please check the invoice number in the Invoices register.",
            'reasoning' => $reasoning,
            'metrics' => [],
            'rows' => [],
            'followUps' => ['Aaj ki bikri batao', 'Top unpaid customers dikhao'],
        ];
    }

    // 4. Multi-Facet Financial & Operational Reasoning
    bcDeltaInitialize($pdo, $financialYear);

    $wantsSales = preg_match('/\b(sales?|turnover|revenue|aaj|today|yesterday|kal|month|mahine|bikri|becha|earning|kitni sale|overview|summary|snapshot)\b|आज|कल|बिक्री|महीने/iu', $question) === 1;
    $wantsProfit = preg_match('/\b(profit|loss|pnl|p&l|margin|munafa|fayda|nuksan|overview|summary|snapshot)\b|मुनाफा|लाभ|नुकसान/iu', $question) === 1;
    $wantsExpense = preg_match('/\b(expense|expenses|kharcha|kyun kam|why low)\b|खर्च/iu', $question) === 1;
    $wantsPnl = $wantsProfit || $wantsExpense;
    $wantsGst = preg_match('/\b(gst|gstr|itc|input tax|output tax|rcm|cess|tax payable|tax)\b|जीएसटी|टैक्स/iu', $question) === 1;
    $wantsReceivables = preg_match('/\b(receivable|receivables|outstanding|unpaid|overdue|dues?|debtor|udhar|baki|pending|aana hai|kis par)\b|बकाया|बाकी|उधार/iu', $question) === 1;
    $wantsPayables = preg_match('/\b(payable|payables|supplier|vendor|dena hai|creditors?)\b|सप्लायर/iu', $question) === 1;
    $wantsStock = preg_match('/\b(stock|inventory|low stock|reorder|order|maal|item|product|kam hai|valuation|fifo)\b|स्टॉक|माल/iu', $question) === 1;
    $wantsOptimize = preg_match('/\b(health|diagnose|slow|optimize|improve|speed|fast|score|capacity|brain|learn|learning|memory|tier|status)\b/iu', $question) === 1;

    $answerParts = [];

    if ($wantsSales || $wantsPnl) {
        // Avoid loading unrelated dashboard cards or recomputing expense categories.
        $pnl = $wantsPnl ? bcDeltaPnL($pdo,$financialYear) : [];
        $cats = $pnl['expenseCategories'] ?? [];
        $turnover = (float)($pnl['turnover'] ?? bcDeltaTotal($pdo,$financialYear,'turnover'));
        if ($wantsSales) {
            $today=date('Y-m-d');
            $start=date('Y-m-01');
            $todaySales=bcDeltaTotal($pdo,$financialYear,'sales_total',$today,$today);
            $monthSales=bcDeltaTotal($pdo,$financialYear,'sales_total',$start,$today);
            $todayPnl=bcDeltaPnL($pdo,$financialYear,$today,$today,true)['netProfit'];
            $monthPnl=bcDeltaPnL($pdo,$financialYear,$start,$today,true)['netProfit'];
        }
        $cogs = (float)($pnl['cogs'] ?? 0);
        $gross = round($turnover - $cogs, 2);
        $opExp = (float)($pnl['operatingExpense'] ?? $pnl['operatingExpenses'] ?? 0);
        $depr = (float)($pnl['depreciation'] ?? 0);
        $otherInc = (float)($pnl['otherIncome'] ?? 0);
        $losses = (float)($pnl['losses'] ?? 0);
        $net = (float)($pnl['netProfit'] ?? 0);

        $grossMargin = $turnover > 0 ? round(($gross / $turnover) * 100, 1) : 0.0;
        $netMargin = $turnover > 0 ? round(($net / $turnover) * 100, 1) : 0.0;
        $cogsShare = $turnover > 0 ? round(($cogs / $turnover) * 100, 1) : 0.0;

        $topCatName = '';
        $topCatVal = 0.0;
        if ($cats) {
            $topCatName = (string)array_key_first($cats);
            $topCatVal = (float)reset($cats);
        }

        if ($wantsSales) {
            $reasoning[] = "1. Read live daily/monthly delta totals for {$financialYear}.";
            $metrics[] = ['Today Sales', bcMicroAiMoney($todaySales)];
            $metrics[] = ['Month Sales', bcMicroAiMoney($monthSales)];
            $metrics[] = ['FY Turnover', bcMicroAiMoney($turnover)];
            $answerParts[] = $financialYear.' · Turnover '.bcMicroAiMoney($turnover);
            $answerParts[] = $hi
                ? "Aaj ki bikri " . bcMicroAiMoney($todaySales) . " (Today P&L: " . bcMicroAiMoney($todayPnl) . ") aur is mahine ki kul bikri " . bcMicroAiMoney($monthSales) . " (Month P&L: " . bcMicroAiMoney($monthPnl) . ") hai."
                : "Today's sales stand at " . bcMicroAiMoney($todaySales) . " (Today P&L: " . bcMicroAiMoney($todayPnl) . "), and this month's sales are " . bcMicroAiMoney($monthSales) . " (Month P&L: " . bcMicroAiMoney($monthPnl) . ").";
        }

        if ($wantsPnl) {
            $reasoning[] = "2. Decomposed FY P&L: Turnover " . bcMicroAiMoney($turnover) . " - COGS " . bcMicroAiMoney($cogs) . " ({$cogsShare}%) - Expenses " . bcMicroAiMoney($opExp + $depr) . ".";
            if ($topCatName !== '') {
                $reasoning[] = "3. Identified top expense driver: '{$topCatName}' (" . bcMicroAiMoney($topCatVal) . ").";
            }
            $metrics[] = ['Gross Profit', bcMicroAiMoney($gross) . " ({$grossMargin}%)"];
            $metrics[] = ['Net Profit', bcMicroAiMoney($net) . " ({$netMargin}%)"];
            $metrics[] = ['Operating Exp', bcMicroAiMoney($opExp)];

            $why = '';
            if ($turnover <= 0) {
                $why = $hi ? 'Abhi tak is FY mein taxable turnover record nahi hua hai.' : 'No taxable turnover has been recorded in this FY yet.';
            } elseif ($net < 0) {
                $driver = $cogs > $turnover ? ($hi ? 'COGS/khareed cost bikri se zyada hai' : 'COGS exceeds turnover') : ($hi ? "operating expenses (" . bcMicroAiMoney($opExp) . ") margin se zyada hain" : "operating expenses (" . bcMicroAiMoney($opExp) . ") outweigh gross profit");
                $why = $hi ? "Net loss ki mukhya wajah yeh hai ki {$driver}" . ($topCatName !== '' ? " (sabse bada kharcha: {$topCatName} " . bcMicroAiMoney($topCatVal) . ")" : '') . "." : "Net loss occurs because {$driver}" . ($topCatName !== '' ? " (largest expense: {$topCatName} at " . bcMicroAiMoney($topCatVal) . ")" : '') . ".";
            } else {
                $why = $hi
                    ? "COGS turnover ka {$cogsShare}% hai, jisse Gross Margin {$grossMargin}% banta hai. Kharchon" . ($topCatName !== '' ? " (sabse zyada '{$topCatName}': " . bcMicroAiMoney($topCatVal) . ")" : '') . " ke baad Net Margin {$netMargin}% bachta hai."
                    : "COGS accounts for {$cogsShare}% of turnover (Gross Margin {$grossMargin}%). After expenses" . ($topCatName !== '' ? " led by '{$topCatName}' (" . bcMicroAiMoney($topCatVal) . ")" : '') . ", Net Margin is {$netMargin}%.";
            }
            $answerParts[] = ($hi ? "FY Net Profit: " . bcMicroAiMoney($net) . ". " : "FY Net Profit: " . bcMicroAiMoney($net) . ". ") . $why;
        }
        $followUps[] = 'GST kitna bharna hai?';
        $followUps[] = 'Sabse zyada baki kis customer par hai?';
    }

    if ($wantsGst) {
        $gst = BillCraftServerCalc::calculateGstSummary($pdo, $financialYear);
        $outGst = (float)($gst['netOutputGst'] ?? 0);
        $inItc = (float)($gst['totalInputGst'] ?? 0);
        $paidGst = (float)($gst['totalGstPaid'] ?? 0);
        $netPayable = (float)($gst['netPayable'] ?? 0);
        $excessCredit = (float)($gst['excessCredit'] ?? 0);
        $reasoning[] = "Computed GST position: Output " . bcMicroAiMoney($outGst) . " vs Input ITC " . bcMicroAiMoney($inItc) . " and Challans Paid " . bcMicroAiMoney($paidGst) . ".";
        $metrics[] = ['Output GST', bcMicroAiMoney($outGst)];
        $metrics[] = ['Input ITC', bcMicroAiMoney($inItc)];
        $metrics[] = [$netPayable > 0 ? 'Net GST Due' : 'Excess ITC', bcMicroAiMoney($netPayable > 0 ? $netPayable : $excessCredit)];
        $answerParts[] = $netPayable > 0
            ? ($hi
                ? "Output GST " . bcMicroAiMoney($outGst) . " mein se Input ITC " . bcMicroAiMoney($inItc) . " aur Paid GST " . bcMicroAiMoney($paidGst) . " ghatane ke baad Net GST Payable " . bcMicroAiMoney($netPayable) . " bachta hai."
                : "After offsetting Input ITC (" . bcMicroAiMoney($inItc) . ") and GST paid (" . bcMicroAiMoney($paidGst) . ") against Output GST (" . bcMicroAiMoney($outGst) . "), Net GST Payable is " . bcMicroAiMoney($netPayable) . ".")
            : ($hi
                ? "Aapka Input ITC (" . bcMicroAiMoney($inItc) . ") Output GST (" . bcMicroAiMoney($outGst) . ") ko cover kar raha hai—abhi " . bcMicroAiMoney($excessCredit) . " Excess ITC credit available hai (cash GST due ₹0.00)."
                : "Your Input ITC (" . bcMicroAiMoney($inItc) . ") covers Output GST (" . bcMicroAiMoney($outGst) . "), leaving " . bcMicroAiMoney($excessCredit) . " in excess ITC credit (cash GST due ₹0.00).");
        $followUps[] = 'Turnover aur Net Profit batao';
    }

    if ($wantsReceivables) {
        $recPending = round(bcDeltaTotal($pdo, $financialYear, 'receivables'), 2);
        $unpaidCnt = (int)round(bcDeltaTotal($pdo, $financialYear, 'unpaid_invoice_count'));
        $reasoning[] = "Checked FY receivables total (" . bcMicroAiMoney($recPending) . " across {$unpaidCnt} unpaid bills).";
        $metrics[] = ['Receivables', bcMicroAiMoney($recPending)];
        $metrics[] = ['Unpaid Bills', number_format($unpaidCnt)];

        // Aggregate top pending customers from recent invoices safely (bounded scan)
        $invPage = BillCraftServerCalc::loadPaginatedTable($pdo, BILLCRAFT_TABLES['invoices'], $financialYear, 1, 60, '', 'record_id', 'DESC', false, 'Unpaid');
        $overPage = BillCraftServerCalc::loadPaginatedTable($pdo, BILLCRAFT_TABLES['invoices'], $financialYear, 1, 60, '', 'record_id', 'DESC', false, 'Overdue');
        $byCust = [];
        foreach (array_merge($overPage['records'] ?? [], $invPage['records'] ?? []) as $invRow) {
            $cName = trim((string)($invRow['customer'] ?? $invRow['customerName'] ?? 'Customer'));
            $amt = (float)($invRow['total'] ?? $invRow['grandTotal'] ?? 0);
            if ($cName !== '' && $amt > 0) {
                $byCust[$cName] = ($byCust[$cName] ?? 0.0) + $amt;
            }
        }
        arsort($byCust);
        $topCustList = [];
        foreach (array_slice($byCust, 0, 5, true) as $cName => $amt) {
            $topCustList[] = ['customer' => $cName, 'pendingSample' => bcMicroAiMoney($amt)];
            $rows[] = [$cName, bcMicroAiMoney($amt)];
        }
        $topNames = $topCustList ? implode(', ', array_map(static fn($x) => "{$x['customer']} ({$x['pendingSample']})", array_slice($topCustList, 0, 3))) : '';
        $reasoning[] = $topNames !== '' ? "Ranked top unpaid/overdue customers from recent bills: {$topNames}." : 'No recent unpaid/overdue invoice rows found.';
        $answerParts[] = $hi
            ? "Kul pending receivables " . bcMicroAiMoney($recPending) . " ({$unpaidCnt} unpaid bills) hai." . ($topNames !== '' ? " Recent unpaid/overdue mein sabse aage: {$topNames}." : '')
            : "Total receivables stand at " . bcMicroAiMoney($recPending) . " across {$unpaidCnt} unpaid invoices." . ($topNames !== '' ? " Top recent pending customers: {$topNames}." : '');
        $followUps[] = 'Supplier ko kitna dena hai?';
    }

    if ($wantsPayables) {
        $totals = bcDeltaGroup($pdo, $financialYear, 'supplier_total', 'supplier');
        $paid = bcDeltaGroup($pdo, $financialYear, 'supplier_paid', 'supplier');
        $repay = bcDeltaGroup($pdo, $financialYear, 'supplier_repayment', 'supplier');
        $opening = bcDeltaGroup($pdo, $financialYear, 'opening_supplier_by_name', 'supplier');
        $supDueList = [];
        $totalPayable = bcDeltaTotal($pdo, $financialYear, 'opening_supplier_payable', null, null, 'all');
        foreach (array_unique(array_merge(array_keys($totals), array_keys($opening))) as $sName) {
            $gross = (float)($totals[$sName] ?? 0) + (float)($opening[$sName] ?? 0);
            $settled = min($gross, (float)($paid[$sName] ?? 0) + (float)($repay[$sName] ?? 0));
            $due = max(0.0, $gross - $settled);
            if ($due > 0.005) {
                $supDueList[$sName] = $due;
                $totalPayable += $due;
            }
        }
        arsort($supDueList);
        $reasoning[] = 'Computed supplier-wise gross purchases minus repayments across delta ledger.';
        $metrics[] = ['Payables Due', bcMicroAiMoney($totalPayable)];
        $topSupText = [];
        foreach (array_slice($supDueList, 0, 4, true) as $sName => $due) {
            $topSupText[] = "{$sName} (" . bcMicroAiMoney($due) . ")";
            $rows[] = [$sName, bcMicroAiMoney($due)];
        }
        $answerParts[] = $hi
            ? "Suppliers ko kul " . bcMicroAiMoney($totalPayable) . " dena baki hai." . ($topSupText ? ' Mukhya suppliers: ' . implode(', ', $topSupText) . '.' : '')
            : "Total supplier payables stand at " . bcMicroAiMoney($totalPayable) . "." . ($topSupText ? ' Top suppliers owed: ' . implode(', ', $topSupText) . '.' : '');
    }

    if ($wantsStock) {
        $invVal = round(bcMasterTotalGet($pdo, $financialYear, 'inventory_value'), 2);
        $units = round(bcMasterTotalGet($pdo, $financialYear, 'inventory_units'), 2);
        $lowCnt = (int)round(bcMasterTotalGet($pdo, $financialYear, 'low_stock_count'));
        $reasoning[] = "Checked stock valuation (" . bcMicroAiMoney($invVal) . ", {$units} units) and low-stock threshold count ({$lowCnt}).";
        $metrics[] = ['Stock Value', bcMicroAiMoney($invVal)];
        $metrics[] = ['Units', number_format($units)];
        $metrics[] = ['Low Stock', number_format($lowCnt)];

        $lowPage = BillCraftServerCalc::loadPaginatedTable($pdo, BILLCRAFT_TABLES['products'], $financialYear, 1, 8, '', 'record_id', 'DESC', true);
        if (!empty($lowPage['records'])) {
            enrichProductsWithCurrentStock($pdo, $financialYear, $lowPage['records'], false, false);
            $reorderCost = 0.0;
            $lowNames = [];
            foreach ($lowPage['records'] as $p) {
                $cur = (float)($p['currentStock'] ?? $p['stock'] ?? $p['opening'] ?? 0);
                $min = (float)($p['min'] ?? 5);
                $buy = (float)($p['buy'] ?? 0);
                $shortfall = max(1.0, ceil(($min * 2) - $cur));
                $reorderCost += $shortfall * $buy;
                $lowNames[] = ($p['name'] ?? 'Item') . " (qty {$cur}/min {$min})";
                $rows[] = [(string)($p['name'] ?? 'Product'), "Stock: {$cur} / Min: {$min} · Order ~{$shortfall}"];
            }
            $reasoning[] = "Computed recommended 2x-safety reorder quantity for low-stock items (est. cost " . bcMicroAiMoney($reorderCost) . ").";
            $answerParts[] = $hi
                ? "Kul stock value " . bcMicroAiMoney($invVal) . " hai aur {$lowCnt} products low stock mein hain: " . implode(', ', array_slice($lowNames, 0, 4)) . ". Safety stock maintain karne ke liye lagbhag " . bcMicroAiMoney($reorderCost) . " ka reorder lag sakta hai."
                : "Inventory value is " . bcMicroAiMoney($invVal) . " with {$lowCnt} low-stock item(s): " . implode(', ', array_slice($lowNames, 0, 4)) . ". Estimated restock cost for 2x safety buffer is " . bcMicroAiMoney($reorderCost) . ".";
        } else {
            $answerParts[] = $hi
                ? "Kul stock value " . bcMicroAiMoney($invVal) . " ({$units} units) hai aur koi product low stock mein nahi hai."
                : "Total inventory value is " . bcMicroAiMoney($invVal) . " ({$units} units) and no products are currently below minimum stock.";
        }
    }

    if ($wantsOptimize && !$answerParts) {
        $diag = bcMicroAiDiagnoseDatabase($pdo, $financialYear, $isAdmin);
        $prof = $diag['aiProfile'] ?? [];
        $reasoning[] = "Inspected {$diag['totalRecords']} records, delta state (init=" . ($diag['deltaState']['initialized'] ?? 0) . "), search index queue (" . count($diag['searchIndexPending'] ?? []) . " pending), and stale cache (" . ($diag['reportCache']['stale'] ?? 0) . ").";
        $metrics[] = ['DB Score', ($diag['score'] ?? 100) . '/100'];
        $metrics[] = ['Capacity', 'Tier ' . ($prof['capacityTier'] ?? 1) . ' (' . ($prof['capacityLabel'] ?? 'Starter') . ')'];
        $metrics[] = ['SGD Epoch', '#' . ($prof['brain']['epochs'] ?? 160)];
        $findingMsg = implode(' ', array_map(static fn($f) => $f['message'], array_slice($diag['findings'] ?? [], 0, 2)));
        $answerParts[] = $hi
            ? "Database Health Score {$diag['score']}/100 hai (" . number_format((int)$diag['totalRecords']) . " records, Capacity Tier " . ($prof['capacityTier'] ?? 1) . "). Analysis: {$findingMsg}"
            : "Database Health Score is {$diag['score']}/100 (" . number_format((int)$diag['totalRecords']) . " records, Capacity Tier " . ($prof['capacityTier'] ?? 1) . "). Analysis: {$findingMsg}";
    }

    if ($answerParts) {
        return [
            'understood' => true,
            'intent' => 'reasoned_analysis',
            'verifiedTopic' => $wantsGst ? 'gst' : ($wantsReceivables ? 'due' : ($wantsPayables ? 'suppliers' : ($wantsStock ? 'stock' : ($wantsSales ? 'sales' : ($wantsProfit ? 'profit' : ($wantsExpense ? 'expenses' : '')))))),
            'title' => "Micro-AI Reasoned Analysis ({$financialYear})",
            'answer' => implode("\n\n", $answerParts),
            'reasoning' => $reasoning,
            'metrics' => array_slice($metrics, 0, 6),
            'rows' => array_slice($rows, 0, 6),
            'followUps' => array_values(array_unique($followUps)),
        ];
    }

    // 5. Smart Entity Search Fallback (before ever giving up!)
    $cleanSearch = preg_replace('/\b(find|search|lookup|show|tell|give|details?|about|who|what|is|the|my|me|ka|ke|ki|ko|se|mein|hai|hain|batao|dikhao|do|dijiye|kya|kitna|kitne|kitni|kaun)\b/iu', ' ', $question) ?? '';
    $cleanSearch = trim(preg_replace('/[^\p{L}\p{N}@._\/-]+/u', ' ', $cleanSearch) ?? '');
    if (mb_strlen($cleanSearch, 'UTF-8') >= 2) {
        $reasoning[] = "1. Extracted entity term '{$cleanSearch}' and searched products, customers, and suppliers.";
        $prodMatches = BillCraftServerCalc::loadSuggestions($pdo, 'products', $financialYear, $cleanSearch, 4, '', false, true);
        $custMatches = BillCraftServerCalc::loadSuggestions($pdo, 'customers', $financialYear, $cleanSearch, 4, '', false, true);
        $supMatches = BillCraftServerCalc::loadSuggestions($pdo, 'suppliers', $financialYear, $cleanSearch, 4);
        if ($prodMatches || $custMatches || $supMatches) {
            if ($prodMatches) enrichProductsWithCurrentStock($pdo, $financialYear, $prodMatches, false, false);
            foreach ($custMatches as $c) $rows[] = ['Customer: ' . ($c['name'] ?? ''), (string)($c['phone'] ?? $c['gstin'] ?? 'Matched')];
            foreach ($prodMatches as $p) $rows[] = ['Product: ' . ($p['name'] ?? ''), 'Sale ₹' . number_format((float)($p['sale'] ?? 0), 2) . ' · Stock ' . ($p['currentStock'] ?? $p['opening'] ?? 0)];
            foreach ($supMatches as $s) $rows[] = ['Supplier: ' . ($s['name'] ?? ''), (string)($s['phone'] ?? $s['gstin'] ?? 'Matched')];
            $totalFound = count($custMatches) + count($prodMatches) + count($supMatches);
            $reasoning[] = "2. Found {$totalFound} matching record(s) across MySQL.";
            return [
                'understood' => true,
                'intent' => 'entity_search',
                'title' => "Matched Records for \"{$cleanSearch}\"",
                'answer' => $hi
                    ? "Database mein '{$cleanSearch}' ke liye {$totalFound} record mile hain (neeche list dekhein)."
                    : "Found {$totalFound} matching record(s) for '{$cleanSearch}' in {$financialYear}.",
                'reasoning' => $reasoning,
                'metrics' => [['Customers', (string)count($custMatches)], ['Products', (string)count($prodMatches)], ['Suppliers', (string)count($supMatches)]],
                'rows' => array_slice($rows, 0, 8),
                'followUps' => ['Aaj ki bikri batao', 'Total receivables kitna hai?'],
            ];
        }
    }

    // 6. Honest Clarification (Never hallucinate or dump unrelated DB diagnosis!)
    $reasoning[] = '1. Analyzed query tokens; no matching metric, invoice number, or entity found in ' . $financialYear . '.';
    $reasoning[] = '2. Refused to guess; returning guided examples grounded in BillCraft modules.';
    return [
        'understood' => false,
        'intent' => 'clarify',
        'title' => 'Need a Clearer Question',
        'answer' => $hi
            ? "Mujhe aapka sawaal '{$rawQuestion}' clearly samajh nahi aaya — main galat andaza nahi lagaunga. Aap exact topic pooch sakte hain jaise: aaj ki bikri, net profit kyun kam/zyada hai, GST payable, kis customer par baki hai, low stock items, ya kisi invoice (e.g. INV-10001) ka status."
            : "I could not match '{$rawQuestion}' to a specific calculation or record in {$financialYear}, and I will not guess. Try asking about today's sales, net profit & top expenses, GST payable, unpaid customers, low stock reorder, or an invoice number like INV-10001.",
        'reasoning' => $reasoning,
        'metrics' => [],
        'rows' => [],
        'followUps' => ['Aaj ki bikri aur munafa batao', 'Sabse zyada baki kis customer par hai?', 'GST kitna bharna hai?', 'Kaun sa stock kam hai?'],
    ];
}

function bcMicroAiDispatchAction(string $action, array $request, array $config, string $currentUserRole, string $currentUserType): void
{
    $database = (string)($_SESSION['billcraft_mysql_database'] ?? '');
    if ($database === '' || !accountAuthenticatedFor($database)) {
        respond(401, ['ok' => false, 'error' => 'Sign in to this database first.']);
    }
    $financialYear = financialYearFrom($request);
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    $pdo = databaseConnection($database, $config);
    $isAdmin = ($currentUserRole === 'admin' && $currentUserType !== 'client');

    if ($action === 'mcp_enter_db') {
        respond(200, array_merge(['ok' => true, 'protocol' => 'billcraft-mcp/1.0'], bcMicroAiEnterDatabase($pdo, $database, $financialYear, $isAdmin)));
    }

    if ($action === 'mcp_discover') {
        $entered = bcMicroAiEnterDatabase($pdo, $database, $financialYear, $isAdmin);
        respond(200, [
            'ok' => true,
            'protocol' => 'billcraft-mcp/1.0',
            'role' => $currentUserRole,
            'tools' => bcMicroAiToolCatalog($isAdmin),
            'diagnosis' => $entered['diagnosis'],
            'managedActions' => $entered['managedActions'],
            'insights' => $entered['insights'],
            'recentEvents' => $entered['recentEvents'],
        ]);
    }

    if ($action === 'mcp_call') {
        $tool = trim((string)($request['tool'] ?? ''));
        $args = is_array($request['args'] ?? null) ? $request['args'] : [];
        if ($tool === '') {
            throw new InvalidArgumentException('MCP tool name is required.');
        }
        $availableTools = array_column(bcMicroAiToolCatalog($isAdmin), 'name');
        if (!in_array($tool, $availableTools, true)) {
            bcSecurityRecordOperationalSignal('mcp_denied');
            throw new InvalidArgumentException('MCP tool is not available for this account.');
        }
        $contract = MindKnowledge::contract($tool);
        $verification = DecisionVerifier::verify([
            'tool' => $tool,
            'purpose' => $contract['purpose'] ?? 'read',
            'mutates' => !in_array($contract['purpose'] ?? 'read', ['read', 'report', 'diagnostic', 'reasoning', 'draft', 'preview'], true),
            'requiresDb' => true,
            'args' => $args,
        ], [
            'role' => $currentUserRole,
            'isAdmin' => $isAdmin,
            'authenticated' => true,
            'dbConnected' => true,
            'policyVersion' => MindKnowledge::revision(),
        ]);
        if (!$verification['approved']) {
            respond(403, [
                'ok' => false,
                'tool' => $tool,
                'error' => implode(' ', $verification['failures']),
                'verification' => $verification,
                'errorClassification' => ErrorRecoveryEngine::classify(['status' => 403, 'message' => implode(' ', $verification['failures'])]),
            ]);
        }
        $started = hrtime(true);
        $isolated = FailureIsolator::runIsolated('mcp_ai', static function () use ($tool, $pdo, $database, $financialYear, $args, $currentUserRole, $currentUserType) {
            return $tool === 'chat.ask'
                ? bcChatReply($pdo,$database,$financialYear,$args,$currentUserRole,$currentUserType)
                : bcMicroAiExecuteTool($pdo, $financialYear, $tool, $args, $currentUserRole, $currentUserType);
        });
        if (!$isolated['ok']) {
            respond(500, [
                'ok' => false,
                'tool' => $tool,
                'isolated' => true,
                'error' => $isolated['error']['summary'] ?? 'MCP AI execution failed safely.',
                'errorClassification' => $isolated['error'],
            ]);
        }
        $result = $isolated['value'];
        respond(200, [
            'ok' => true,
            'tool' => $tool,
            'elapsedMs' => round((hrtime(true) - $started) / 1000000, 2),
            'verificationPath' => $verification['path'],
            'result' => $result,
        ]);
    }

    if ($action === 'mcp_batch') {
        $tasks = $request['tasks'] ?? null;
        if (!is_array($tasks) || count($tasks) === 0 || count($tasks) > 8) {
            throw new InvalidArgumentException('mcp_batch requires 1 to 8 tasks.');
        }
        $bounded = ($request['boundedReads'] ?? false) === true;
        foreach ($tasks as $candidate) {
            if (!is_array($candidate) || !in_array($candidate['tool'] ?? '', ['db.paginate','db.search','db.record','calc.split_summary','api.migration_report'], true)) {
                $bounded = false;
                break;
            }
        }
        $budgetBytes = 0;
        $batchStarted = hrtime(true);
        $results = [];
        $availableTools = array_column(bcMicroAiToolCatalog($isAdmin), 'name');
        foreach ($tasks as $idx => $task) {
            if (!is_array($task)) continue;
            $taskId = (string)($task['id'] ?? $idx);
            $tool = trim((string)($task['tool'] ?? ''));
            $args = is_array($task['args'] ?? null) ? $task['args'] : [];
            $taskStarted = hrtime(true);
            try {
                if ($tool === '') throw new InvalidArgumentException('Task missing tool name.');
                if (!in_array($tool, $availableTools, true)) {
                    bcSecurityRecordOperationalSignal('mcp_denied');
                    throw new InvalidArgumentException('MCP tool is not available for this account.');
                }
                $out = bcMicroAiExecuteTool($pdo, $financialYear, $tool, $args, $currentUserRole, $currentUserType);
                $results[] = [
                    'id' => $taskId,
                    'tool' => $tool,
                    'ok' => true,
                    'elapsedMs' => round((hrtime(true) - $taskStarted) / 1000000, 2),
                    'result' => $out,
                ];
            } catch (Throwable $taskError) {
                $results[] = [
                    'id' => $taskId,
                    'tool' => $tool,
                    'ok' => false,
                    'elapsedMs' => round((hrtime(true) - $taskStarted) / 1000000, 2),
                    'error' => $taskError->getMessage(),
                ];
            }
            if ($bounded && count($results) < count($tasks)) {
                $budgetBytes += strlen((string)json_encode($results[array_key_last($results)], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
                if ($budgetBytes >= 393216 || hrtime(true) - $batchStarted >= 900000000) break;
            }
        }
        respond(200, [
            'ok' => true,
            'more' => $bounded && count($results) < count($tasks),
            'elapsedMs' => round((hrtime(true) - $batchStarted) / 1000000, 2),
            'results' => $results,
        ]);
    }
}
