<?php
declare(strict_types=1);
/* Copyright (c) 2026 BillCraft Pro. All Rights Reserved. */

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg' && !defined('BILLCRAFT_INTERNAL')) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    exit('{"ok":false,"error":"Forbidden"}');
}

/**
 * Technical Self-Awareness Registry (Requirement 10).
 * Lists exact technical capabilities, API/admin boundaries, and explicit non-consciousness framing.
 */
final class AutonomousTechnicalRegistry
{
    public static function capabilities(bool $isAdmin, string $role, bool $dbConnected, bool $defenceOnline): array
    {
        return [
            'systemType' => 'deterministic-and-statistical-software-subsystem',
            'humanLikeConsciousness' => false,
            'note' => 'Capabilities reflect verified PHP/JS code paths and session permissions only; no independent financial or security override authority.',
            'runtime' => [
                'role' => $role,
                'isAdmin' => $isAdmin,
                'dbConnected' => $dbConnected,
                'defenceStoreOnline' => $defenceOnline,
            ],
            'independent' => [
                'intent_classification',
                'line_math_preview',
                'goal_decomposition_and_planning',
                'multi_step_checkpoint_reasoning',
                'pre_execution_decision_verification',
                'error_classification_and_recovery_routing',
                'knowledge_freshness_and_source_verification',
                'temporal_fy_and_sequence_analysis',
                'structured_decision_explanation',
                'ai_internal_self_diagnosis',
                'adaptive_resource_budgeting',
                'training_sample_quality_filtering',
                'distillation_evaluation',
                'failure_isolation',
                'advisory_security_triage',
            ],
            'requiresPhpApi' => [
                'available' => $dbConnected,
                'operations' => [
                    'db.report', 'db.search', 'db.paginate', 'db.record',
                    'calc.split_summary', 'reason.ask', 'ai.reconcile',
                    'calculate_invoice', 'gst_summary', 'trial_balance', 'balance_sheet',
                    'chat_draft_staging',
                ],
            ],
            'requiresAdminAuth' => [
                'authorized' => $isAdmin,
                'operations' => [
                    'learn.record', 'learn.sample', 'optimize.auto_heal',
                    'calc.recalc_micro_slice', 'security_event_review',
                    'model_promotion_and_rollback', 'financial_record_correction',
                    'period_lock', 'backup_export_or_restore', 'client_privilege_change',
                ],
            ],
            'immutableBoundaries' => [
                'source_code',
                'financial_formulas',
                'security_guardian_policy',
                'database_permissions',
            ],
        ];
    }
}

/**
 * Temporal Intelligence (Requirement 8).
 * Validates FY bounds, tax rule effective windows, session/cache freshness, and event sequences.
 */
final class TemporalIntelligence
{
    public static function fyBounds(string $fy): ?array
    {
        if (!preg_match('/^(?:FY\s+)?(\d{4})-(\d{2})$/i', trim($fy), $m)) {
            return null;
        }
        $startYear = (int)$m[1];
        if ((($startYear + 1) % 100) !== (int)$m[2]) {
            return null;
        }
        return [
            'fy' => sprintf('%04d-%02d', $startYear, ($startYear + 1) % 100),
            'start' => sprintf('%04d-04-01', $startYear),
            'end' => sprintf('%04d-03-31', $startYear + 1),
        ];
    }

    public static function analyzeDateContext(
        string $fy,
        ?string $txDate = null,
        ?string $referenceDate = null,
        ?int $sessionIssuedAt = null,
        int $sessionTtlSec = 1800,
        ?int $cacheBuiltAt = null,
        int $cacheTtlSec = 300,
        ?int $now = null
    ): array {
        $now ??= time();
        $today = $referenceDate ?? gmdate('Y-m-d', $now);
        $bounds = self::fyBounds($fy);
        $txRelation = 'unknown';
        $txValid = false;
        if ($txDate !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $txDate)) {
            $d = DateTimeImmutable::createFromFormat('!Y-m-d', $txDate);
            $txValid = $d !== false && $d->format('Y-m-d') === $txDate;
            if ($txValid && $bounds) {
                if ($txDate < $bounds['start']) {
                    $txRelation = 'prior_fy_historical';
                } elseif ($txDate > $bounds['end']) {
                    $txRelation = 'post_fy_future';
                } elseif ($txDate > $today) {
                    $txRelation = 'in_fy_future_dated';
                } else {
                    $txRelation = 'in_active_fy';
                }
            }
        }
        $sessionAge = $sessionIssuedAt !== null ? max(0, $now - $sessionIssuedAt) : null;
        $sessionValid = $sessionAge === null ? null : ($sessionAge <= $sessionTtlSec);
        $cacheAge = $cacheBuiltAt !== null ? max(0, $now - $cacheBuiltAt) : null;
        $cacheFresh = $cacheAge === null ? null : ($cacheAge <= $cacheTtlSec);
        return [
            'financialYear' => $bounds['fy'] ?? $fy,
            'bounds' => $bounds,
            'referenceDate' => $today,
            'transactionDate' => $txDate,
            'transactionDateValid' => $txValid,
            'transactionPeriodRelation' => $txRelation,
            'session' => [
                'ageSec' => $sessionAge,
                'ttlSec' => $sessionTtlSec,
                'valid' => $sessionValid,
            ],
            'cache' => [
                'ageSec' => $cacheAge,
                'ttlSec' => $cacheTtlSec,
                'fresh' => $cacheFresh,
            ],
        ];
    }

    public static function partitionKnowledgeByDate(array $items, string $asOfDate): array
    {
        $out = ['current' => [], 'historical' => [], 'future' => []];
        foreach ($items as $key => $item) {
            if (!is_array($item)) {
                continue;
            }
            $from = isset($item['effectiveFrom']) && is_string($item['effectiveFrom']) ? $item['effectiveFrom'] : null;
            $to = isset($item['effectiveTo']) && is_string($item['effectiveTo']) ? $item['effectiveTo'] : null;
            if ($from !== null && $asOfDate < $from) {
                $out['future'][$key] = $item;
            } elseif ($to !== null && $asOfDate > $to) {
                $out['historical'][$key] = $item;
            } else {
                $out['current'][$key] = $item;
            }
        }
        return $out;
    }

    public static function analyzeEventSequence(array $events, int $windowSec = 600): array
    {
        $normalized = [];
        foreach ($events as $ev) {
            if (!is_array($ev)) {
                continue;
            }
            $ts = isset($ev['ts']) ? (int)$ev['ts'] : (isset($ev['at']) ? (int)strtotime((string)$ev['at']) : 0);
            $type = (string)($ev['type'] ?? $ev['signal_type'] ?? '');
            if ($type === '' || $ts <= 0) {
                continue;
            }
            $normalized[] = ['ts' => $ts, 'type' => $type, 'component' => (string)($ev['component'] ?? '')];
        }
        usort($normalized, static fn(array $a, array $b): int => $a['ts'] <=> $b['ts']);
        $chains = [];
        $intervals = [];
        $n = count($normalized);
        for ($i = 0; $i < $n; $i++) {
            if ($i > 0) {
                $intervals[] = $normalized[$i]['ts'] - $normalized[$i - 1]['ts'];
            }
            for ($j = $i + 1; $j < $n; $j++) {
                $delta = $normalized[$j]['ts'] - $normalized[$i]['ts'];
                if ($delta > $windowSec) {
                    break;
                }
                $a = $normalized[$i]['type'];
                $b = $normalized[$j]['type'];
                if (
                    ($a === 'client_save' && str_starts_with($b, 'backup_export')) ||
                    (str_contains($a, 'settings') && in_array($b, ['save_invoice', 'save_payment', 'save_contra_entry'], true)) ||
                    (str_contains($a, 'denied') && in_array($b, ['backup_export', 'backup_import', 'client_save'], true))
                ) {
                    $chains[] = ['from' => $a, 'to' => $b, 'deltaSec' => $delta];
                }
            }
        }
        return [
            'orderedCount' => $n,
            'windowSec' => $windowSec,
            'detectedChains' => $chains,
            'minIntervalSec' => $intervals ? min($intervals) : null,
            'rapidBurst' => count(array_filter($intervals, static fn(int $d): bool => $d <= 5)) >= 3,
        ];
    }
}

/**
 * Knowledge Verification Intelligence (Requirement 7).
 * Categorizes memory entries and protects authoritative financial formulas and security policies.
 */
final class KnowledgeVerifier
{
    public const STATUSES = ['verified', 'inferred', 'outdated', 'unverified'];
    public const AUTHORITATIVE_KEYS = [
        'financial_formulas',
        'security_policies',
        'guardian_rules',
        'tax_statutory_slabs',
        'database_permissions',
        'source_code',
    ];
    public const VERIFIED_SOURCES = [
        'authoritative_php_formula',
        'signed_server_receipt',
        'host_admin_review',
        'security_guardian_policy',
        'mysql_schema_verified',
    ];

    public static function classify(
        array $entry,
        string $currentRevision,
        ?string $asOfDate = null,
        int $now = 0,
        int $defaultMaxAgeSec = 2592000
    ): array {
        $now = $now > 0 ? $now : time();
        $asOfDate ??= gmdate('Y-m-d', $now);
        $source = (string)($entry['source'] ?? '');
        $version = (string)($entry['version'] ?? '');
        $ts = (int)($entry['updatedAt'] ?? $entry['at'] ?? 0);
        $ttl = (int)($entry['ttlSec'] ?? $defaultMaxAgeSec);
        $effectiveTo = isset($entry['effectiveTo']) && is_string($entry['effectiveTo']) ? $entry['effectiveTo'] : null;
        $effectiveFrom = isset($entry['effectiveFrom']) && is_string($entry['effectiveFrom']) ? $entry['effectiveFrom'] : null;
        $verified = !empty($entry['verified']) && in_array($source, self::VERIFIED_SOURCES, true);
        $inferred = ($entry['inferred'] ?? false) === true || $source === 'heuristic_inference';

        $staleVersion = $version !== '' && $currentRevision !== '' && !hash_equals($currentRevision, $version)
            && !str_starts_with($source, 'authoritative_');
        $expiredTtl = $ts > 0 && ($now - $ts) > max(60, $ttl);
        $expiredEffective = ($effectiveTo !== null && $asOfDate > $effectiveTo)
            || ($effectiveFrom !== null && $asOfDate < $effectiveFrom);

        if ($staleVersion || $expiredTtl || $expiredEffective) {
            $status = 'outdated';
            $reliability = 0.25;
        } elseif ($verified) {
            $status = 'verified';
            $reliability = min(1.0, max(0.75, (float)($entry['reliability'] ?? 0.95)));
        } elseif ($inferred) {
            $status = 'inferred';
            $reliability = min(0.74, max(0.3, (float)($entry['reliability'] ?? 0.55)));
        } else {
            $status = 'unverified';
            $reliability = min(0.4, max(0.05, (float)($entry['reliability'] ?? 0.2)));
        }

        return [
            'status' => $status,
            'source' => $source ?: 'unknown',
            'version' => $version ?: null,
            'fresh' => !$staleVersion && !$expiredTtl && !$expiredEffective,
            'reliability' => round($reliability, 4),
        ];
    }

    public static function mergeSafely(
        array $store,
        string $key,
        array $candidate,
        string $currentRevision,
        ?string $asOfDate = null,
        int $now = 0
    ): array {
        if (in_array($key, self::AUTHORITATIVE_KEYS, true)) {
            return ['accepted' => false, 'reason' => 'authoritative_key_protected', 'store' => $store];
        }
        $candEval = self::classify($candidate, $currentRevision, $asOfDate, $now);
        if (isset($store[$key]) && is_array($store[$key])) {
            $existingEval = self::classify($store[$key], $currentRevision, $asOfDate, $now);
            if ($existingEval['status'] === 'verified' && $candEval['status'] !== 'verified') {
                return ['accepted' => false, 'reason' => 'cannot_overwrite_verified_with_' . $candEval['status'], 'store' => $store];
            }
        }
        $candidate['verification'] = $candEval;
        $store[$key] = $candidate;
        return ['accepted' => true, 'reason' => 'merged_' . $candEval['status'], 'store' => $store];
    }
}

/**
 * Explainable Decision Intelligence (Requirement 9).
 * Builds grounded decision records without fabricated evidence.
 */
final class ExplainableDecision
{
    public static function build(array $spec): array
    {
        $evidence = array_values(array_filter(
            is_array($spec['supportingEvidence'] ?? null) ? $spec['supportingEvidence'] : [],
            static fn($item): bool => $item !== null && $item !== ''
        ));
        $evidenceSufficient = count($evidence) > 0;
        $rawConf = $spec['confidence'] ?? null;
        $confidence = ($evidenceSufficient && is_numeric($rawConf) && is_finite((float)$rawConf))
            ? round(max(0.0, min(1.0, (float)$rawConf)), 4)
            : null;
        return [
            'id' => (string)($spec['id'] ?? bin2hex(random_bytes(8))),
            'at' => gmdate('c'),
            'actor' => (string)($spec['actor'] ?? 'mcp_ai'),
            'purpose' => (string)($spec['purpose'] ?? 'unspecified'),
            'supportingEvidence' => $evidence,
            'evidenceSufficient' => $evidenceSufficient,
            'selectedStrategy' => (string)($spec['selectedStrategy'] ?? 'none'),
            'rejectedAlternatives' => array_values((array)($spec['rejectedAlternatives'] ?? [])),
            'confidence' => $confidence,
            'policyVersion' => (string)($spec['policyVersion'] ?? 'unknown'),
            'actualOutcome' => (string)($spec['actualOutcome'] ?? 'pending'),
        ];
    }

    public static function recordOutcome(array $decision, string $outcome, array $details = []): array
    {
        $decision['actualOutcome'] = $outcome;
        $decision['outcomeRecordedAt'] = gmdate('c');
        if ($details !== []) {
            $decision['outcomeDetails'] = $details;
        }
        return $decision;
    }
}

/**
 * Decision Verification Engine (Requirement 3).
 * Pre-execution validation with fast path for simple verified reads and deep verification for high-risk decisions.
 */
final class DecisionVerifier
{
    public static function verify(array $decision, array $context): array
    {
        $tool = (string)($decision['tool'] ?? $decision['action'] ?? '');
        $purpose = (string)($decision['purpose'] ?? 'read');
        $requiresOwner = !empty($decision['ownerOnly']) || in_array($tool, ['learn.record', 'learn.sample', 'optimize.auto_heal', 'calc.recalc_micro_slice'], true);
        $mutates = !empty($decision['mutates']) || $requiresOwner || in_array($purpose, ['transaction', 'maintenance', 'training', 'financial_correction', 'model_promotion'], true);
        $args = is_array($decision['args'] ?? null) ? $decision['args'] : [];
        $protectedKeys = array_intersect(['sql', 'password', 'credentials', 'sourceCode', 'weights', 'databasePermissions', 'financialFormulas', 'securityPolicies'], array_keys($args));
        $highRisk = $mutates || $protectedKeys !== [] || !empty($decision['highRisk']) || !empty($decision['bulk']);

        $role = (string)($context['role'] ?? 'read');
        $isAdmin = !empty($context['isAdmin']);
        $authenticated = !empty($context['authenticated']);
        $dbConnected = !empty($context['dbConnected']);
        $expectedRevision = (string)($context['expectedRevision'] ?? '');
        $actualRevision = (string)($context['actualRevision'] ?? '');

        $checks = [];
        $failures = [];

        $checks['authenticated'] = $authenticated;
        if (!$authenticated) {
            $failures[] = 'Authentication required.';
        }

        $permOk = $requiresOwner ? $isAdmin : ($mutates ? in_array($role, ['admin', 'read_write'], true) : in_array($role, ['admin', 'read', 'read_write'], true));
        $checks['permission'] = $permOk;
        if (!$permOk) {
            $failures[] = $requiresOwner ? 'Owner/admin authorization required.' : 'Insufficient write/read permission.';
        }

        $checks['feasibility'] = empty($decision['requiresDb']) || $dbConnected;
        if (!$checks['feasibility']) {
            $failures[] = 'Live database connection required.';
        }

        $revisionOk = $expectedRevision === '' || $actualRevision === '' || hash_equals($expectedRevision, $actualRevision);
        $checks['revisionFreshness'] = $revisionOk;
        if (!$revisionOk) {
            $failures[] = 'Source revision changed; refresh before executing.';
        }

        $path = (!$highRisk && $failures === []) ? 'fast_path' : 'deep_verification';

        if ($path === 'deep_verification') {
            $checks['noProtectedOverride'] = $protectedKeys === [];
            if (!$checks['noProtectedOverride']) {
                $failures[] = 'Protected parameters cannot be modified by AI.';
            }

            if ($purpose === 'financial_correction' && empty($decision['explicitAdminApproval'])) {
                $checks['financialAuthorization'] = false;
                $failures[] = 'Financial record corrections require explicit administrator authorization.';
            }
            if ($purpose === 'transaction' && empty($decision['idempotencyChecked'])) {
                $checks['idempotencyPrecheck'] = false;
                $failures[] = 'Financial transactions require idempotency/status verification before execution.';
            }
            if (!empty($context['guardianDenied'])) {
                $checks['guardianClear'] = false;
                $failures[] = 'Blocked by mandatory SecurityGuardian policy.';
            }
        }

        $approved = $failures === [];
        return [
            'approved' => $approved,
            'path' => $path,
            'risk' => $highRisk ? 'high' : 'low',
            'checks' => $checks,
            'failures' => $failures,
            'explanation' => ExplainableDecision::build([
                'actor' => 'decision_verifier',
                'purpose' => 'Pre-execution verification for ' . ($tool ?: $purpose),
                'supportingEvidence' => array_merge(
                    ['path=' . $path, 'role=' . $role, 'mutates=' . ($mutates ? 'true' : 'false')],
                    $failures ? ['failures=' . implode('; ', $failures)] : ['all_checks_passed']
                ),
                'selectedStrategy' => $approved ? ('approve_' . $path) : 'block_execution',
                'rejectedAlternatives' => $approved ? [] : [['strategy' => 'execute_directly', 'reason' => implode('; ', $failures)]],
                'confidence' => 1.0,
                'policyVersion' => (string)($context['policyVersion'] ?? 'verifier-v1'),
                'actualOutcome' => $approved ? 'approved' : 'blocked',
            ]),
        ];
    }
}

/**
 * Conflict Resolution Intelligence (Requirement 4).
 * Priority: Mandatory Guardian > Security Policy & Financial Integrity > Business Continuity > Performance Optimization.
 */
final class ConflictResolver
{
    public static function resolve(array $mcpDecision, array $securityDecision, array $guardianVerdict = [], array $context = []): array
    {
        $guardianAction = (string)($guardianVerdict['decision'] ?? 'continue');
        $securityMode = (string)($securityDecision['mode'] ?? 'normal');
        $securityRisk = (int)($securityDecision['riskScore'] ?? 0);
        $integrityViolation = !empty($context['financialIntegrityMismatch']);
        $mcpAction = (string)($mcpDecision['action'] ?? $mcpDecision['tool'] ?? 'optimize');
        $isPerformanceOpt = !empty($mcpDecision['isOptimization']) || str_starts_with($mcpAction, 'learn.') || str_starts_with($mcpAction, 'optimize.') || ($mcpDecision['purpose'] ?? '') === 'optimization';

        $evidence = [
            'guardian=' . $guardianAction,
            'securityMode=' . $securityMode,
            'securityRisk=' . $securityRisk,
            'financialIntegrityMismatch=' . ($integrityViolation ? 'true' : 'false'),
            'mcpProposal=' . $mcpAction,
        ];

        if (in_array($guardianAction, ['deny', 'challenge'], true)) {
            $winner = 'guardian';
            $allowed = $guardianAction;
            $overridden = 'mcp_and_security_ai';
            $reason = 'Mandatory SecurityGuardian decision cannot be overridden by MCP AI or Security AI.';
            $rejected = [['strategy' => $mcpAction, 'reason' => 'Guardian verdict ' . $guardianAction . ' is mandatory']];
        } elseif ($integrityViolation) {
            $winner = 'financial_integrity';
            $allowed = 'halt_and_review';
            $overridden = 'mcp_ai';
            $reason = 'Financial data integrity supersedes performance optimization.';
            $rejected = [['strategy' => $mcpAction, 'reason' => 'Financial reconciliation mismatch detected']];
        } elseif ($securityMode === 'containment' || $securityRisk >= 70 || !empty($securityDecision['block'])) {
            $winner = 'security_policy';
            $allowed = $isPerformanceOpt ? 'defer_optimization' : 'require_security_review';
            $overridden = 'mcp_ai';
            $reason = 'Active security policy/risk overrides MCP optimization or unverified automation.';
            $rejected = [['strategy' => $mcpAction, 'reason' => 'Security mode=' . $securityMode . ', risk=' . $securityRisk]];
        } elseif ($securityMode === 'elevated' && $isPerformanceOpt && !empty($mcpDecision['heavy'])) {
            $winner = 'security_throttle';
            $allowed = 'defer_heavy_optimization';
            $overridden = 'mcp_ai_background';
            $reason = 'Elevated security posture throttles heavy background AI tasks to protect critical ops.';
            $rejected = [['strategy' => $mcpAction, 'reason' => 'Deferred during elevated security posture']];
        } else {
            $winner = 'mcp_ai';
            $allowed = 'proceed';
            $overridden = 'none';
            $reason = 'No Guardian block, integrity anomaly, or high security risk; MCP decision permitted.';
            $rejected = [];
        }

        return [
            'winner' => $winner,
            'allowedOutcome' => $allowed,
            'overridden' => $overridden,
            'guardianOverridable' => false,
            'reason' => $reason,
            'explanation' => ExplainableDecision::build([
                'actor' => 'conflict_resolver',
                'purpose' => 'Resolve MCP AI vs Security AI vs Guardian decision',
                'supportingEvidence' => $evidence,
                'selectedStrategy' => $winner . ':' . $allowed,
                'rejectedAlternatives' => $rejected,
                'confidence' => 1.0,
                'policyVersion' => (string)($context['policyVersion'] ?? 'conflict-v1'),
                'actualOutcome' => $allowed,
            ]),
        ];
    }
}

/**
 * Intelligent Error Recovery (Requirement 6).
 * Classifies errors into 5 categories and enforces idempotency check before financial retries.
 */
final class ErrorRecoveryEngine
{
    public const CATEGORIES = ['transient', 'permanent', 'permission', 'resource', 'data'];

    public static function classify(Throwable|array $error, array $context = []): array
    {
        $status = (int)($context['status'] ?? (is_array($error) ? ($error['status'] ?? 0) : 0));
        $message = is_array($error) ? (string)($error['message'] ?? $error['error'] ?? '') : $error->getMessage();
        $code = is_array($error) ? (string)($error['code'] ?? '') : (string)$error->getCode();
        $lower = strtolower($message);

        if (in_array($status, [401, 403, 428], true) || $code === 'HUMAN_REQUIRED' || str_contains($lower, 'permission') || str_contains($lower, 'unauthorized') || str_contains($lower, 'read-only') || str_contains($lower, 'owner') || str_contains($lower, 'guardian')) {
            $category = 'permission';
        } elseif ($status === 409 || str_contains($lower, 'reconcil') || str_contains($lower, 'digest') || str_contains($lower, 'signature') || str_contains($lower, 'corrupt') || str_contains($lower, 'mismatch') || str_contains($lower, 'changed while offline') || str_contains($lower, 'invalid json')) {
            $category = 'data';
        } elseif (in_array($status, [408, 429, 502, 503, 504], true) || str_contains($lower, 'timeout') || str_contains($lower, 'deadlock') || str_contains($lower, 'lock wait') || str_contains($lower, 'gone away') || str_contains($lower, 'temporarily')) {
            $category = 'transient';
        } elseif (str_contains($lower, 'memory') || str_contains($lower, 'budget') || str_contains($lower, 'threads') || str_contains($lower, 'queue full') || str_contains($lower, 'deferred') || str_contains($lower, 'capacity')) {
            $category = 'resource';
        } elseif (in_array($status, [400, 404, 422], true) || $error instanceof InvalidArgumentException) {
            $category = 'permanent';
        } else {
            $category = 'permanent';
        }

        $isFinancialWrite = !empty($context['isFinancialWrite']);
        $idempotencyVerified = !empty($context['idempotencyVerified']);
        $hasCheckpoint = !empty($context['hasCheckpoint']);
        $hasAlternative = !empty($context['hasVerifiedAlternative']);

        if ($isFinancialWrite && $category === 'transient' && !$idempotencyVerified) {
            $strategy = 'verify_transaction_status_and_idempotency_first';
        } else {
            $strategy = match ($category) {
                'transient' => $hasCheckpoint ? 'checkpoint_recovery' : 'retry_with_backoff',
                'resource' => $hasAlternative ? 'alternative_verified_execution' : 'safe_queue_defer',
                'permission' => 'administrator_or_auth_review',
                'data' => 'rollback_and_administrator_review',
                default => $hasAlternative ? 'alternative_verified_execution' : 'fail_fast_no_retry',
            };
        }

        return [
            'category' => $category,
            'strategy' => $strategy,
            'retryAllowed' => $category === 'transient' && (!$isFinancialWrite || $idempotencyVerified),
            'requiresIdempotencyCheck' => $isFinancialWrite,
            'idempotencyVerified' => $idempotencyVerified,
            'status' => $status,
            'summary' => $message !== '' ? mb_substr($message, 0, 240) : $category . ' error',
        ];
    }
}

/**
 * Goal-Oriented Planner & Multi-Step Checkpointed Reasoning Engine (Requirements 1 & 2).
 */
final class AutonomousPlanner
{
    public static function planGoal(string $goal, array $context = []): array
    {
        $text = trim($goal);
        $lower = mb_strtolower($text, 'UTF-8');
        $isAdmin = !empty($context['isAdmin']);
        $dbConnected = !empty($context['dbConnected']);
        $fy = (string)($context['fy'] ?? '');

        $steps = [];
        $detectedGoals = [];

        if (preg_match('/\b(reconcil\w*|audit|consistency|mismatch|tally check|balance check)\b|मिलान|जांच/iu', $lower)) {
            $detectedGoals[] = 'financial_reconciliation';
            $steps[] = [
                'id' => 'step_counts',
                'title' => 'Verify collection baseline counts',
                'tool' => 'calc.split_summary',
                'input' => ['slices' => ['counts']],
                'expectedOutput' => 'Non-empty FY collection counts',
                'dependencies' => [],
                'validationCondition' => 'counts_present',
                'permission' => 'read',
                'estimatedMs' => 25,
            ];
            $steps[] = [
                'id' => 'step_reconcile',
                'title' => 'Run cross-module financial reconciliation',
                'tool' => 'ai.reconcile',
                'input' => ['financialYear' => $fy],
                'expectedOutput' => 'Structured reconciliation report across invoices, purchases, stock, bank/cash, GST, P&L, and balance sheet',
                'dependencies' => ['step_counts'],
                'validationCondition' => 'reconcile_report_complete',
                'permission' => 'read',
                'estimatedMs' => 180,
            ];
        }

        if (preg_match('/\b(diagnos\w*|self[- ]?check|health|model check|mind check|problem)\b/iu', $lower)) {
            $detectedGoals[] = 'autonomous_self_diagnosis';
            $steps[] = [
                'id' => 'step_diagnose_minds',
                'title' => 'Diagnose MCP & Security AI internals',
                'tool' => 'ai.diagnose_minds',
                'input' => ['financialYear' => $fy],
                'expectedOutput' => 'Internal health, memory integrity, and recovery options',
                'dependencies' => [],
                'validationCondition' => 'diagnosis_valid',
                'permission' => 'read',
                'estimatedMs' => 30,
            ];
            if ($dbConnected) {
                $steps[] = [
                    'id' => 'step_diagnose_db',
                    'title' => 'Diagnose database projections & caches',
                    'tool' => 'optimize.diagnose',
                    'input' => ['financialYear' => $fy],
                    'expectedOutput' => 'Database health score and findings',
                    'dependencies' => ['step_diagnose_minds'],
                    'validationCondition' => 'score_numeric',
                    'permission' => 'read',
                    'estimatedMs' => 60,
                ];
            }
        }

        if (preg_match('/\b(heal|repair|auto[- ]?optimize)\b/iu', $lower)) {
            $detectedGoals[] = 'safe_optimization';
            if (!in_array('autonomous_self_diagnosis', $detectedGoals, true)) {
                $steps[] = [
                    'id' => 'step_diagnose_db',
                    'title' => 'Diagnose database before optimization',
                    'tool' => 'optimize.diagnose',
                    'input' => ['financialYear' => $fy],
                    'expectedOutput' => 'Pre-heal diagnostic snapshot',
                    'dependencies' => [],
                    'validationCondition' => 'score_numeric',
                    'permission' => 'read',
                    'estimatedMs' => 60,
                ];
            }
            $steps[] = [
                'id' => 'step_auto_heal',
                'title' => 'Execute bounded database optimization',
                'tool' => 'optimize.auto_heal',
                'input' => ['financialYear' => $fy],
                'expectedOutput' => 'Repaired rollups and pruned stale cache',
                'dependencies' => ['step_diagnose_db'],
                'validationCondition' => 'heal_applied_or_clean',
                'permission' => 'owner',
                'estimatedMs' => 250,
            ];
        }

        $slices = [];
        if (preg_match('/\b(pnl|profit|loss|munafa)\b/iu', $lower)) $slices[] = 'pnl';
        if (preg_match('/\b(gst|tax|itc)\b/iu', $lower)) $slices[] = 'gst';
        if (preg_match('/\b(stock|inventory|maal)\b/iu', $lower)) $slices[] = 'stock';
        if (preg_match('/\b(receivable|due|baki|outstanding)\b/iu', $lower)) $slices[] = 'receivables';
        if (preg_match('/\b(payable|supplier|creditor)\b/iu', $lower)) $slices[] = 'payables';
        if (preg_match('/\b(tds)\b/iu', $lower)) $slices[] = 'tds';
        if ($slices !== []) {
            $detectedGoals[] = 'financial_summary';
            $steps[] = [
                'id' => 'step_split_summary',
                'title' => 'Compute verified summary slices (' . implode(', ', $slices) . ')',
                'tool' => 'calc.split_summary',
                'input' => ['slices' => array_values(array_unique($slices))],
                'expectedOutput' => 'Backend verified slice figures',
                'dependencies' => [],
                'validationCondition' => 'slices_present',
                'permission' => 'read',
                'estimatedMs' => 80,
            ];
        }

        if ($steps === []) {
            $detectedGoals[] = 'database_grounded_reasoning';
            $steps[] = [
                'id' => 'step_reason',
                'title' => 'Execute database-grounded query reasoning',
                'tool' => 'reason.ask',
                'input' => ['question' => $text, 'language' => (string)($context['language'] ?? 'en')],
                'expectedOutput' => 'Verified answer or explicit clarification',
                'dependencies' => [],
                'validationCondition' => 'answer_non_empty',
                'permission' => 'read',
                'estimatedMs' => 120,
            ];
        }

        $blockedSteps = [];
        foreach ($steps as $s) {
            if ($s['permission'] === 'owner' && !$isAdmin) {
                $blockedSteps[] = $s['id'] . ' (requires owner)';
            }
            if (!$dbConnected) {
                $blockedSteps[] = $s['id'] . ' (requires DB connection)';
            }
        }

        return [
            'goal' => $text,
            'detectedGoals' => $detectedGoals,
            'financialYear' => $fy,
            'subtaskCount' => count($steps),
            'steps' => $steps,
            'feasible' => $blockedSteps === [],
            'blockedReasons' => $blockedSteps,
            'estimatedTotalMs' => array_sum(array_column($steps, 'estimatedMs')),
        ];
    }

    /**
     * Execute a multi-step plan with checkpointing so failures resume from last verified step.
     */
    public static function executePlan(array $plan, callable $runner, array $checkpoint = []): array
    {
        $completed = is_array($checkpoint['completed'] ?? null) ? $checkpoint['completed'] : [];
        $outputs = is_array($checkpoint['outputs'] ?? null) ? $checkpoint['outputs'] : [];
        $trace = [];

        foreach ($plan['steps'] ?? [] as $step) {
            $id = (string)$step['id'];
            if (isset($completed[$id]) && $completed[$id] === true) {
                $trace[] = ['id' => $id, 'status' => 'resumed_from_checkpoint'];
                continue;
            }
            foreach ($step['dependencies'] ?? [] as $dep) {
                if (empty($completed[$dep])) {
                    return [
                        'ok' => false,
                        'failedStep' => $id,
                        'reason' => "Unmet dependency '{$dep}'",
                        'checkpoint' => ['completed' => $completed, 'outputs' => $outputs],
                        'trace' => $trace,
                    ];
                }
            }
            try {
                $res = $runner($step, $outputs);
                $outputs[$id] = $res;
                $completed[$id] = true;
                $trace[] = ['id' => $id, 'status' => 'verified', 'condition' => $step['validationCondition']];
            } catch (Throwable $e) {
                $classified = ErrorRecoveryEngine::classify($e, ['hasCheckpoint' => count($completed) > 0]);
                return [
                    'ok' => false,
                    'failedStep' => $id,
                    'error' => $classified,
                    'checkpoint' => ['completed' => $completed, 'outputs' => $outputs],
                    'trace' => $trace,
                ];
            }
        }

        return [
            'ok' => true,
            'checkpoint' => ['completed' => $completed, 'outputs' => $outputs],
            'outputs' => $outputs,
            'trace' => $trace,
        ];
    }
}

/**
 * Autonomous Self-Diagnosis (Requirement 5).
 * Inspects internal operational problems across MCP AI and Security AI and provides verified recovery options.
 */
final class SelfDiagnosisEngine
{
    public static function diagnose(array $mcpState, array $securityState, array $env = []): array
    {
        $issues = [];
        $now = (int)($env['now'] ?? time());
        $currentRev = (string)($env['sourceRevision'] ?? '');

        // 1. MCP Model loading & corrupted memory checks
        $activeModel = $mcpState['active'] ?? $mcpState['model'] ?? null;
        $prevModel = $mcpState['previous'] ?? null;
        if (isset($mcpState['active']) && !DigitalMind::valid($mcpState['active'])) {
            $issues[] = [
                'domain' => 'corrupted_memory',
                'component' => 'mcp_ai',
                'severity' => 'high',
                'probableCause' => 'Active DigitalMind weights failed bounds or SHA-256 digest verification.',
                'recoveryOptions' => DigitalMind::valid($prevModel)
                    ? ['rollback_to_previous_verified_model', 'clear_shadow_candidate']
                    : ['reinitialize_from_fixed_seed', 'quarantine_corrupted_memory'],
            ];
        } elseif ($activeModel === null && (int)($mcpState['metrics']['samples'] ?? 0) >= 32) {
            $issues[] = [
                'domain' => 'model_loading',
                'component' => 'mcp_ai',
                'severity' => 'medium',
                'probableCause' => 'Sufficient samples collected without an active promoted model.',
                'recoveryOptions' => ['continue_validation_holdout_evaluation', 'use_statistical_case_fallback'],
            ];
        }

        // 2. Outdated knowledge check
        if ($currentRev !== '' && isset($mcpState['sourceRevision']) && !hash_equals($currentRev, (string)$mcpState['sourceRevision'])) {
            $issues[] = [
                'domain' => 'outdated_knowledge',
                'component' => 'mcp_ai',
                'severity' => 'medium',
                'probableCause' => 'Stored AI sourceRevision differs from active application deployment.',
                'recoveryOptions' => ['invalidate_stale_revision_cache', 'reseed_command_contracts'],
            ];
        }

        // 3. Prediction error / regression check
        $baselineLoss = (float)($mcpState['metrics']['baseline']['loss'] ?? 0.0);
        $candLoss = (float)($mcpState['metrics']['candidate']['loss'] ?? 0.0);
        $rollbacks = (int)($mcpState['metrics']['rollbacks'] ?? 0);
        if ($baselineLoss > 0 && $candLoss > $baselineLoss * 1.15) {
            $issues[] = [
                'domain' => 'prediction_errors',
                'component' => 'mcp_ai',
                'severity' => 'medium',
                'probableCause' => 'Candidate model validation loss exceeded baseline by >15%.',
                'recoveryOptions' => ['keep_active_model', 'reduce_learning_rate', 'discard_candidate'],
            ];
        }
        if ($rollbacks >= 3) {
            $issues[] = [
                'domain' => 'prediction_errors',
                'component' => 'mcp_ai',
                'severity' => 'medium',
                'probableCause' => "Repeated model rollbacks ({$rollbacks}) indicate noisy or shifting workload.",
                'recoveryOptions' => ['apply_quality_filter', 'lower_step_size', 'use_deterministic_routing'],
            ];
        }

        // 4. Inefficient execution plans check
        $avgMs = (float)($env['avgLatencyMs'] ?? 0.0);
        $fallbackRate = (float)($env['fallbackRate'] ?? 0.0);
        if ($avgMs > 450.0 || $fallbackRate > 0.25) {
            $issues[] = [
                'domain' => 'inefficient_plans',
                'component' => 'mcp_ai',
                'severity' => 'medium',
                'probableCause' => sprintf('Elevated latency (%.1f ms) or MCP fallback rate (%.1f%%).', $avgMs, $fallbackRate * 100),
                'recoveryOptions' => ['reduce_page_size_to_10', 'pause_prefetch', 'route_via_verified_api_fast_path'],
            ];
        }

        // 5. Security AI model & memory checks
        $secWeights = $securityState['shadow'] ?? null;
        $champWeights = $securityState['champion'] ?? null;
        if ($secWeights !== null && !SecurityNetwork::valid($secWeights)) {
            $issues[] = [
                'domain' => 'corrupted_memory',
                'component' => 'security_ai',
                'severity' => 'high',
                'probableCause' => 'Security shadow neural weights failed dimension or value bounds.',
                'recoveryOptions' => ($champWeights && SecurityNetwork::valid($champWeights))
                    ? ['restore_shadow_from_verified_champion', 'keep_guardian_enforcing']
                    : ['keep_guardian_deterministic_fallback', 'reseed_security_network_offline'],
            ];
        }
        if (!empty($securityState['drift'])) {
            $issues[] = [
                'domain' => 'prediction_errors',
                'component' => 'security_ai',
                'severity' => 'medium',
                'probableCause' => 'Security shadow model loss drifted above champion validation baseline.',
                'recoveryOptions' => ['rollback_shadow_to_champion', 'halve_security_learning_rate'],
            ];
        }

        // 6. Dependency checks
        if (array_key_exists('defenceStoreOnline', $env) && !$env['defenceStoreOnline']) {
            $issues[] = [
                'domain' => 'dependency_failures',
                'component' => 'security_ai',
                'severity' => 'high',
                'probableCause' => 'Admin signing storage is unavailable.',
                'recoveryOptions' => ['fail_closed_for_destructive_admin_ops', 'keep_read_availability', 'verify_admin_signing_storage'],
            ];
        }
        if (array_key_exists('dbThreads', $env) && (int)$env['dbThreads'] > 6) {
            $issues[] = [
                'domain' => 'dependency_failures',
                'component' => 'shared_runtime',
                'severity' => 'medium',
                'probableCause' => 'Database running threads (' . (int)$env['dbThreads'] . ') exceed cooperative threshold.',
                'recoveryOptions' => ['defer_background_training', 'shed_low_priority_prefetch'],
            ];
        }

        $hasHigh = (bool)array_filter($issues, static fn(array $i): bool => $i['severity'] === 'high');
        $status = $issues === [] ? 'healthy' : ($hasHigh ? 'critical' : 'degraded');

        return [
            'status' => $status,
            'checkedAt' => gmdate('c', $now),
            'issueCount' => count($issues),
            'issues' => $issues,
            'explainableSummary' => ExplainableDecision::build([
                'actor' => 'self_diagnosis',
                'purpose' => 'Autonomous internal health check of MCP AI and Security AI',
                'supportingEvidence' => $issues
                    ? array_map(static fn(array $i): string => $i['component'] . ':' . $i['domain'] . ' -> ' . $i['probableCause'], $issues)
                    : ['all_models_valid', 'revisions_current', 'dependencies_healthy'],
                'selectedStrategy' => $status === 'healthy' ? 'normal_operation' : 'apply_verified_recovery_options',
                'confidence' => 1.0,
                'policyVersion' => $currentRev ?: 'diag-v1',
                'actualOutcome' => $status,
            ]),
        ];
    }
}

/**
 * Adaptive Resource Budgeting (Requirement 13).
 * Separates budgets for inference, reasoning, and training, and prioritizes Security AI during incidents.
 */
final class AdaptiveResourceBudgeter
{
    public static function allocate(array $telemetry): array
    {
        $securityMode = (string)($telemetry['securityMode'] ?? 'normal');
        $dbThreads = max(1, (int)($telemetry['dbThreads'] ?? 1));
        $memoryMb = max(1.0, (float)($telemetry['memoryMb'] ?? (memory_get_usage(true) / 1048576)));
        $memoryLimitMb = max(32.0, (float)($telemetry['memoryLimitMb'] ?? 96.0));
        $avgMs = max(0.0, (float)($telemetry['avgRequestMs'] ?? 15.0));

        $incidentActive = in_array($securityMode, ['elevated', 'containment'], true);
        $memPressure = $memoryMb / $memoryLimitMb;
        $dbBusy = $dbThreads > 6 || $avgMs > 450.0;

        $mcpConcurrency = $securityMode === 'containment' ? 1 : ($dbBusy || $memPressure > 0.75 ? 2 : ($avgMs < 80.0 ? 5 : 3));
        $trainingAllowed = !$incidentActive && !$dbBusy && $memPressure < 0.75;
        $deferReason = $incidentActive ? 'security_incident_priority' : ($dbBusy ? 'high_application_workload' : ($memPressure >= 0.75 ? 'memory_pressure' : null));

        return [
            'securityMode' => $securityMode,
            'incidentPriorityActive' => $incidentActive,
            'workload' => ['dbThreads' => $dbThreads, 'memoryMb' => round($memoryMb, 2), 'avgRequestMs' => round($avgMs, 2)],
            'mcpInference' => [
                'allowed' => true,
                'maxMs' => $incidentActive ? 60 : 150,
                'maxConcurrency' => $mcpConcurrency,
                'priority' => $incidentActive ? 'low' : 'normal',
            ],
            'mcpReasoning' => [
                'allowed' => true,
                'maxMs' => $incidentActive ? 150 : 400,
                'maxSteps' => $dbBusy ? 3 : 8,
            ],
            'mcpTraining' => [
                'allowed' => $trainingAllowed,
                'deferReason' => $deferReason,
                'maxMs' => $trainingAllowed ? ($avgMs > 200 ? 100 : 250) : 0,
                'maxCpuMs' => $trainingAllowed ? ($avgMs > 200 ? 80 : 200) : 0,
                'maxBatchRows' => $trainingAllowed ? ($memPressure > 0.5 ? 12 : 30) : 0,
                'maxMemoryMb' => (int)min(96, $memoryLimitMb),
            ],
            'securityInference' => [
                'allowed' => true,
                'maxMs' => $incidentActive ? 500 : 200,
                'maxEvents' => $incidentActive ? 128 : 64,
                'priority' => $incidentActive ? 'critical' : 'high',
            ],
            'securityTraining' => [
                'allowed' => $securityMode !== 'containment' && !$dbBusy && $memPressure < 0.75,
                'deferReason' => $securityMode === 'containment' ? 'containment_priority' : $deferReason,
                'maxMs' => $securityMode === 'containment' ? 0 : 300,
                'maxCpuMs' => $securityMode === 'containment' ? 0 : 150,
                'maxRows' => $securityMode === 'containment' ? 0 : 8,
            ],
        ];
    }
}

/**
 * Learning Quality Intelligence (Requirement 14).
 * Evaluates sample quality, rejects unverified/duplicate/outdated/contradictory samples, and boosts rare verified cases.
 */
final class LearningQualityFilter
{
    public static function assessMcpReceipts(array $rows, array $seenFingerprints = [], ?int $now = null): array
    {
        $now ??= time();
        $accepted = [];
        $rejected = ['unverified' => 0, 'duplicate' => 0, 'outdated' => 0, 'contradictory' => 0];
        $taskCounts = [];
        $featureOutcomes = [];

        foreach ($rows as $row) {
            if (!is_array($row) || count($row) < 12) {
                $rejected['unverified']++;
                continue;
            }
            [$v, $ts, $id, $task, $route, $units, $ms, $bytes, $queries, $ok] = $row;
            if ($v !== 1 || !is_string($id) || !is_string($task) || !is_numeric($ms) || !is_finite((float)$ms)) {
                $rejected['unverified']++;
                continue;
            }
            if ($ts > $now || ($now - $ts) > 600) {
                $rejected['outdated']++;
                continue;
            }
            $sig = $task . '|' . (int)$route . '|' . ($units >= 10 ? 'L' : 'S');
            $fp = $sig . '|' . (int)$ok . '|' . round((float)$ms, -1);
            if (isset($seenFingerprints[$id]) || (($seenFingerprints[$fp] ?? 0) >= 3)) {
                $rejected['duplicate']++;
                continue;
            }
            if (isset($featureOutcomes[$sig]) && $featureOutcomes[$sig] !== (int)$ok && (int)$row[11] === 200) {
                $rejected['contradictory']++;
                continue;
            }
            $featureOutcomes[$sig] = (int)$ok;
            $seenFingerprints[$id] = $ts;
            $seenFingerprints[$fp] = 1 + ($seenFingerprints[$fp] ?? 0);
            $taskCounts[$sig] = 1 + ($taskCounts[$sig] ?? 0);
            $accepted[] = ['row' => $row, 'sig' => $sig];
        }

        $counts = array_values($taskCounts);
        sort($counts);
        $median = $counts ? $counts[intdiv(count($counts), 2)] : 1;
        $scored = [];
        foreach ($accepted as $item) {
            $rarity = min(2.5, max(1.0, sqrt(max(1, $median) / max(1, $taskCounts[$item['sig']]))));
            $scored[] = [
                'row' => $item['row'],
                'weight' => round($rarity, 3),
                'rareBoost' => $rarity > 1.25,
            ];
        }
        return ['accepted' => $scored, 'rejected' => $rejected, 'totalInput' => count($rows)];
    }

    public static function assessSecuritySamples(array $samples): array
    {
        $accepted = [];
        $rejected = ['unverified' => 0, 'duplicate' => 0, 'contradictory' => 0];
        $seenBucketSignal = [];
        $signalFreq = [];

        foreach ($samples as $s) {
            if (!is_array($s) || empty($s['verifiedHostAdmin']) || !isset($s['type'], $s['bucket'], $s['label'])) {
                $rejected['unverified']++;
                continue;
            }
            if (!in_array($s['label'], ['confirmed', 'false_positive'], true)) {
                $rejected['unverified']++;
                continue;
            }
            $key = $s['bucket'] . '|' . $s['type'];
            if (isset($seenBucketSignal[$key])) {
                if ($seenBucketSignal[$key] !== $s['label']) {
                    $rejected['contradictory']++;
                } else {
                    $rejected['duplicate']++;
                }
                continue;
            }
            $seenBucketSignal[$key] = $s['label'];
            $signalFreq[$s['type']] = 1 + ($signalFreq[$s['type']] ?? 0);
            $accepted[] = $s;
        }

        $maxFreq = $signalFreq ? max($signalFreq) : 1;
        foreach ($accepted as &$s) {
            $freq = $signalFreq[$s['type']] ?? 1;
            $s['priorityWeight'] = round(min(2.5, max(1.0, sqrt($maxFreq / $freq))), 3);
        }
        unset($s);
        return ['accepted' => $accepted, 'rejected' => $rejected];
    }
}

/**
 * Intelligent Knowledge Distillation & Safe Model Evolution (Requirements 12 & 15).
 */
final class ModelEvolutionManager
{
    /**
     * Distill a compact logistic/linear student from validated teacher predictions and verify accuracy & latency benefit.
     */
    public static function distillDigitalMindSlowStudent(array $teacherModel, array $trainRows, array $valRows): array
    {
        if (!DigitalMind::valid($teacherModel) || count($trainRows) < 16 || count($valRows) < 8) {
            return ['eligible' => false, 'activated' => false, 'reason' => 'insufficient_validated_samples'];
        }
        $weights = array_fill(0, DigitalMind::INPUTS + 1, 0.0);
        $rate = 1.2;
        $nTrain = count($trainRows);
        for ($epoch = 0; $epoch < 40; $epoch++) {
            foreach ($trainRows as $row) {
                [,,, $task, $route, $units, $ms] = $row;
                $x = DigitalMind::features($task, (int)$route, (int)$units);
                [, $ty] = DigitalMind::forward($teacherModel, $x);
                $label = (float)($ms >= 450);
                // Distilled soft target blends verified outcome and teacher slow probability.
                $target = 0.5 * $label + 0.5 * $ty[2];
                $z = $weights[DigitalMind::INPUTS];
                foreach ($x as $i => $v) {
                    $z += $weights[$i] * $v;
                }
                $p = 1.0 / (1.0 + exp(-$z));
                $err = ($p - $target) * $rate / $nTrain;
                foreach ($x as $i => $v) {
                    $weights[$i] = max(-6.0, min(6.0, $weights[$i] - $err * $v));
                }
                $weights[DigitalMind::INPUTS] = max(-6.0, min(6.0, $weights[DigitalMind::INPUTS] - $err));
            }
        }

        $prepared = [];
        foreach ($valRows as $row) {
            [,,, $task, $route, $units, $ms] = $row;
            $prepared[] = [DigitalMind::features($task, (int)$route, (int)$units), $ms >= 450];
        }
        $n = count($prepared);

        $tStart = hrtime(true);
        $tCorrect = 0;
        $teacherPreds = [];
        foreach ($prepared as [$x, $isSlow]) {
            [, $ty] = DigitalMind::forward($teacherModel, $x);
            $tPred = $ty[2] >= 0.5;
            $teacherPreds[] = $tPred;
            if ($tPred === $isSlow) {
                $tCorrect++;
            }
        }
        $teacherUs = (hrtime(true) - $tStart) / 1000 / $n;

        $sStart = hrtime(true);
        $sCorrect = 0;
        $sAgree = 0;
        foreach ($prepared as $idx => [$x, $isSlow]) {
            $z = $weights[DigitalMind::INPUTS];
            foreach ($x as $i => $v) {
                $z += $weights[$i] * $v;
            }
            $sp = 1.0 / (1.0 + exp(-$z));
            $pred = $sp >= 0.5;
            if ($pred === $isSlow) {
                $sCorrect++;
            }
            if ($pred === $teacherPreds[$idx]) {
                $sAgree++;
            }
        }
        $studentUs = (hrtime(true) - $sStart) / 1000 / $n;
        $teacherAcc = $tCorrect / $n;
        $studentAcc = $sCorrect / $n;
        $agreement = $sAgree / $n;

        // Only activate if accuracy holds within 2% of teacher and measured inference is actually faster.
        $activated = $studentAcc >= ($teacherAcc - 0.02) && $studentUs < $teacherUs;

        return [
            'eligible' => true,
            'activated' => $activated,
            'weights' => $activated ? array_map(static fn(float $w): float => round($w, 6), $weights) : null,
            'metrics' => [
                'validationN' => $n,
                'teacherAccuracy' => round($teacherAcc, 4),
                'studentAccuracy' => round($studentAcc, 4),
                'teacherAgreement' => round($agreement, 4),
                'teacherMeanUs' => round($teacherUs, 3),
                'studentMeanUs' => round($studentUs, 3),
            ],
            'reason' => $activated ? 'verified_accuracy_and_speed_gain' : 'kept_teacher_model',
        ];
    }

    public static function assertImmutableArtifacts(array $requestedTargets): void
    {
        $forbidden = ['source_code', 'financial_formulas', 'security_policies', 'database_permissions', 'mysqlHostIsAllowed'];
        $hit = array_intersect($forbidden, $requestedTargets);
        if ($hit !== []) {
            throw new InvalidArgumentException('AI evolution cannot modify immutable artifacts: ' . implode(', ', $hit));
        }
    }
}

/**
 * Financial Reconciliation Intelligence (Requirement 11).
 * Strictly read-only cross-module accounting consistency verification.
 */
final class FinancialReconciler
{
    public static function reconcile(PDO $pdo, string $financialYear): array
    {
        $checks = [];
        $anomalies = [];
        $tolerance = 1.00;

        // 1. P&L arithmetic identity check
        if (class_exists('BillCraftServerCalc')) {
            $pnl = BillCraftServerCalc::calculatePnL($pdo, $financialYear);
            $turnover = (float)($pnl['turnover'] ?? 0.0);
            $cogs = (float)($pnl['cogs'] ?? 0.0);
            $opExp = (float)($pnl['operatingExpense'] ?? $pnl['operatingExpenses'] ?? 0.0);
            $depr = (float)($pnl['depreciation'] ?? 0.0);
            $other = (float)($pnl['otherIncome'] ?? 0.0);
            $losses = (float)($pnl['losses'] ?? 0.0);
            $reportedNet = (float)($pnl['netProfit'] ?? 0.0);
            $recomputedNet = round($turnover - $cogs - $opExp - $depr + $other - $losses, 2);
            $diffPnl = round(abs($recomputedNet - $reportedNet), 2);
            $checks['pnl_identity'] = ['ok' => $diffPnl <= $tolerance, 'recomputedNet' => $recomputedNet, 'reportedNet' => $reportedNet, 'diff' => $diffPnl];
            if ($diffPnl > $tolerance) {
                $anomalies[] = [
                    'area' => 'profit_and_loss',
                    'difference' => $diffPnl,
                    'severity' => 'high',
                    'probableCauses' => ['Unreconciled delta rollup vs direct P&L lines', 'Missing depreciation or loss adjustment'],
                    'requiresAdminReview' => true,
                ];
            }

            // 2. GST summary consistency check
            $gst = BillCraftServerCalc::calculateGstSummary($pdo, $financialYear);
            $outGst = (float)($gst['netOutputGst'] ?? 0.0);
            $inItc = (float)($gst['totalInputGst'] ?? 0.0);
            $paidGst = (float)($gst['totalGstPaid'] ?? 0.0);
            $netPayable = (float)($gst['netPayable'] ?? 0.0);
            $excessCredit = (float)($gst['excessCredit'] ?? 0.0);
            $expectedPos = round($outGst - $inItc - $paidGst, 2);
            $reportedPos = $netPayable > 0 ? $netPayable : -$excessCredit;
            $diffGst = round(abs($expectedPos - $reportedPos), 2);
            $checks['gst_position'] = ['ok' => $diffGst <= $tolerance, 'expectedNetPosition' => $expectedPos, 'reportedNetPosition' => round($reportedPos, 2), 'diff' => $diffGst];
            if ($diffGst > $tolerance) {
                $anomalies[] = [
                    'area' => 'gst_records',
                    'difference' => $diffGst,
                    'severity' => 'high',
                    'probableCauses' => ['RCM or Cess liability component separate from regular offset', 'ITC reversal or opening ITC mismatch'],
                    'requiresAdminReview' => true,
                ];
            }

            // 3. Stock valuation & negative stock check
            $stock = BillCraftServerCalc::calculateStockValuation($pdo, $financialYear);
            $stockVal = (float)($stock['totalValue'] ?? $stock['inventoryValue'] ?? 0.0);
            $negItems = 0;
            foreach ((array)($stock['items'] ?? []) as $item) {
                if (is_array($item) && (float)($item['qty'] ?? $item['stock'] ?? 0) < -0.001) {
                    $negItems++;
                }
            }
            $checks['inventory'] = ['ok' => $negItems === 0 && $stockVal >= -0.01, 'valuation' => round($stockVal, 2), 'negativeStockItems' => $negItems];
            if ($negItems > 0) {
                $anomalies[] = [
                    'area' => 'inventory',
                    'difference' => $negItems,
                    'severity' => 'medium',
                    'probableCauses' => ["{$negItems} item(s) show negative stock due to sales recorded before purchase/opening entry"],
                    'requiresAdminReview' => true,
                ];
            }

            // 4. Bank book & cash book check
            if (method_exists('BillCraftServerCalc', 'calculateBankPassbook')) {
                $bank = BillCraftServerCalc::calculateBankPassbook($pdo, $financialYear);
                $bankBal = (float)($bank['closingBalance'] ?? $bank['balance'] ?? 0.0);
                $checks['bank_book'] = ['ok' => is_finite($bankBal), 'closingBalance' => round($bankBal, 2)];
            }

            // 5. Trial Balance check
            if (method_exists('BillCraftServerCalc', 'calculateTrialBalance')) {
                $tb = BillCraftServerCalc::calculateTrialBalance($pdo, $financialYear);
                $dr = (float)($tb['totalDebit'] ?? 0.0);
                $cr = (float)($tb['totalCredit'] ?? 0.0);
                $diffTb = round(abs($dr - $cr), 2);
                $checks['trial_balance'] = ['ok' => $diffTb == 0.0, 'totalDebit' => round($dr, 2), 'totalCredit' => round($cr, 2), 'diff' => $diffTb];
                if ($diffTb != 0.0) {
                    $anomalies[] = [
                        'area' => 'trial_balance',
                        'difference' => $diffTb,
                        'severity' => 'high',
                        'probableCauses' => ['Unbalanced opening balance or one-sided adjustment entry', 'Suspense/difference in opening ledger'],
                        'requiresAdminReview' => true,
                    ];
                }
            }

            // 6. Balance Sheet equation check
            if (method_exists('BillCraftServerCalc', 'calculateTallyBalanceSheet')) {
                $bs = BillCraftServerCalc::calculateTallyBalanceSheet($pdo, $financialYear);
                $assets = (float)($bs['totalAssets'] ?? 0.0);
                $liab = $bs['totalLiabilities'] ?? null;
                $diffBs = $liab === null ? null : round(abs($assets - $liab), 2);
                $checks['balance_sheet'] = ['ok' => $diffBs === 0.0, 'totalAssets' => round($assets, 2), 'totalLiabilitiesAndEquity' => $liab === null ? null : round($liab, 2), 'diff' => $diffBs];
                if ($diffBs !== 0.0) {
                    $anomalies[] = [
                        'area' => 'balance_sheet',
                        'difference' => $diffBs,
                        'severity' => 'high',
                        'probableCauses' => $diffBs === null ? ['Income tax provision unavailable'] : ['Profit/loss transfer or inventory closing mismatch between Balance Sheet and Trial Balance', 'Opening equity vs asset difference'],
                        'requiresAdminReview' => true,
                    ];
                }
            }
        }

        // 7. Invoices vs Delta Receivables consistency check
        if (function_exists('bcDeltaInitialize') && function_exists('bcDeltaTotal')) {
            bcDeltaInitialize($pdo, $financialYear);
            $deltaRec = round((float)bcDeltaTotal($pdo, $financialYear, 'receivables'), 2);
            $checks['receivables_projection'] = ['ok' => $deltaRec >= -0.01, 'deltaReceivables' => $deltaRec];
            if ($deltaRec < -0.01) {
                $anomalies[] = [
                    'area' => 'invoices_vs_payments',
                    'difference' => abs($deltaRec),
                    'severity' => 'medium',
                    'probableCauses' => ['Over-applied payment or credit note exceeding invoice total'],
                    'requiresAdminReview' => true,
                ];
            }
        }

        // 8. Double-entry LedgerService check if ledger tables exist
        try {
            $hasLedger = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'bc_journal_entries'")->fetchColumn();
            if ($hasLedger > 0 && class_exists('\BillCraft\Accounting\LedgerService')) {
                $ledger = new \BillCraft\Accounting\LedgerService($pdo);
                $ltb = $ledger->trialBalance($financialYear);
                $ldr = (float)($ltb['totalDebit'] ?? 0.0);
                $lcr = (float)($ltb['totalCredit'] ?? 0.0);
                $ldiff = round(abs($ldr - $lcr), 2);
                $checks['double_entry_ledger'] = ['ok' => $ldiff <= 0.01, 'totalDebit' => round($ldr, 2), 'totalCredit' => round($lcr, 2), 'diff' => $ldiff];
            }
        } catch (Throwable) {
            // Optional double-entry schema not initialized; skip cleanly.
        }

        return [
            'financialYear' => $financialYear,
            'status' => $anomalies === [] ? 'reconciled' : 'discrepancies_found',
            'readOnlyEnforced' => true,
            'autoModifiedRecords' => 0,
            'checks' => $checks,
            'anomalies' => $anomalies,
            'checkedAt' => gmdate('c'),
        ];
    }
}

/**
 * Intelligent Failure Isolation (Requirement 16).
 * Isolates MCP AI, Security AI, and Training failures so core API & SecurityGuardian never crash.
 */
final class FailureIsolator
{
    public static function runIsolated(string $plane, callable $fn, mixed $fallback = null): array
    {
        try {
            return ['ok' => true, 'plane' => $plane, 'isolated' => false, 'value' => $fn()];
        } catch (Throwable $e) {
            error_log('BillCraft FailureIsolator [' . $plane . ']: ' . $e->getMessage());
            return [
                'ok' => false,
                'plane' => $plane,
                'isolated' => true,
                'error' => ErrorRecoveryEngine::classify($e),
                'value' => $fallback,
            ];
        }
    }
}
