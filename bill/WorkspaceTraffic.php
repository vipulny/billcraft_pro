<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' && !defined('BILLCRAFT_INTERNAL')) exit;
require_once __DIR__.'/McpAccounting.php';

// Operational totals are independent of sampled/optional AI training.
// Only fixed categories and integer counters leave the workspace.
final class WorkspaceTraffic
{
    private const TASKS = [
        'db.search'=>'search_suggestions', 'db.record'=>'load_record', 'db.paginate'=>'load_page',
        'db.report'=>'db.report', 'calc.split_summary'=>'calc.split_summary',
        'db.paginate_batch'=>'load_page', 'calc.recalc_micro_slice'=>'calculations',
        'data.manage'=>'writes', 'ai.plan'=>'other', 'ai.reconcile'=>'other',
        'reason.ask'=>'other', 'chat.ask'=>'other'
    ];

    public static function counts(string $action, int $status, array $body): array
    {
        $ok = $status === 200 && ($body['ok'] ?? false) === true;
        if (!$ok && !in_array($status,[500,502,503,504],true)) return [];
        if ($action === 'mcp_batch' || $action === 'mcp_call') {
            $counts = [];
            // Use only executed results. A bounded batch can return fewer tasks than requested.
            foreach ($action === 'mcp_batch' ? ($body['results'] ?? []) : [$body] as $result) {
                $task = self::TASKS[$result['tool'] ?? ''] ?? null;
                if (!$task) continue;
                $counts[$task] ??= [0,0,0];
                ++$counts[$task][1];
                if (($result['ok'] ?? false) !== true) ++$counts[$task][2];
            }
            ksort($counts);
            return $counts;
        }
        $task = match ($action) {
            'load_record','load_page','load_counts','search_suggestions','calculate_invoice' => $action,
            default => match (McpAccounting::category($action)) {
                'report'=>'db.report', 'persist'=>'writes', 'calculate'=>'calculations',
                default=>preg_match('/^(save|pay|delete|update|toggle)_/D',$action) ? 'writes' : null
            }
        };
        if (!$task) return [];
        $mcp = defined('BILLCRAFT_MCP_ACCOUNTING') || defined('BILLCRAFT_MCP_DATA');
        return [$task=>[(int)!$mcp,(int)$mcp,(int)!$ok]];
    }

    public static function record(PDO $db,array $counts): void
    {
        if (!$counts || $db->inTransaction()) return;
        $values = [];
        foreach ($counts as $task=>$numbers) array_push($values,$task,...$numbers);
        $sql = 'INSERT INTO billcraft_workspace_traffic (task,api,mcp,errors) VALUES '.
            implode(',',array_fill(0,count($counts),'(?,?,?,?)')).
            ' ON DUPLICATE KEY UPDATE api=api+VALUES(api),mcp=mcp+VALUES(mcp),errors=errors+VALUES(errors)';
        try {
            $db->prepare($sql)->execute($values);
        } catch (PDOException $e) {
            if ($e->getCode() !== '42S02') throw $e;
            $db->exec("CREATE TABLE IF NOT EXISTS billcraft_workspace_traffic (
                task VARCHAR(32) PRIMARY KEY, api BIGINT UNSIGNED NOT NULL, mcp BIGINT UNSIGNED NOT NULL,
                errors BIGINT UNSIGNED NOT NULL, started TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB");
            $db->prepare($sql)->execute($values);
        }
    }

    public static function defer(string $action,int $status,array $body): void
    {
        $counts = self::counts($action,$status,$body);
        if (!$counts) return;
        register_shutdown_function(static function () use ($counts) {
            if (session_status()===PHP_SESSION_ACTIVE) session_write_close();
            if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
            try {
                self::record(bcPortalStorageDb(),$counts);
            } catch (Throwable $e) {
                error_log('Workspace route counters unavailable: '.$e->getCode());
            }
        });
    }
}
