<?php
declare(strict_types=1);

/** Read-only checks. Never infer a historic purchase price from today's product rate. */
final class StatementChecks
{
    public static function salary(array $summary, float $posted, array $pnl): array
    {
        $register = $summary['register'] ?? [];
        $scheduled = round((float)($summary['unpaidSalaryTotal'] ?? array_sum(array_column($register, 'salaryDue'))), 2);
        // Salary cycles subtract gross payroll, while explicit dues relate to booked payroll.
        // Show the schedule separately so an estimate cannot create a ledger entry.
        // Older summaries can carry a single accrued payroll total without a register.
        // Only recognize it when a corresponding salary expense is present.
        if (!$register && $posted == 0.0 && $scheduled > 0) {
            $expense = 0.0;
            foreach ($pnl['expenseBreakdown'] ?? [] as $row) {
                if (preg_match('/^(salary|salary & wages|payroll|wages|salaries)$/i', trim((string)($row['name'] ?? '')))) {
                    $expense += (float)($row['amount'] ?? 0);
                }
            }
            $posted = min($scheduled, max(0.0, $expense - (float)($summary['totalGrossPay'] ?? 0)));
        }
        return ['payable'=>round($posted, 2), 'scheduled'=>$scheduled];
    }

    public static function invoices(PDO $pdo, string $fy, string $date): array
    {
        $revision = bcLedgerProjectionRevision($pdo, $fy, false);
        $key = 'invoice-check-v2:' . $date;
        $cached = bcReportCacheGet($pdo, $fy, $key, $revision);
        if ($cached !== null) return $cached;
        $report = ['count'=>0, 'rows'=>[]];
        $batch = [];
        $numbers = [];
        $fields = ['id','date','no','invType','documentStatus','openingBalance','items','total'];
        foreach (loadRecordTableChunks($pdo, BILLCRAFT_TABLES['invoices'], $fy, BILLCRAFT_DB_BATCH_SIZE, $fields, null, $date) as $invoice) {
            if (!empty($invoice['openingBalance']) || ($invoice['invType'] ?? '') === 'Proforma Invoice'
                || strtolower((string)($invoice['documentStatus'] ?? '')) === 'cancelled') continue;
            if (!is_array($invoice['items'] ?? null)) $invoice['items'] = [];
            $number = strtoupper(trim((string)($invoice['no'] ?? '')));
            if ($number === '') $invoice['numberIssue'] = 'Missing invoice number';
            elseif (isset($numbers[$number])) $invoice['numberIssue'] = 'Duplicate invoice number';
            $numbers[$number] = true;
            $batch[] = $invoice;
            if (count($batch) >= 200) {
                self::checkBatch($pdo, $fy, $date, $batch, $report);
                $batch = [];
            }
        }
        if ($batch) self::checkBatch($pdo, $fy, $date, $batch, $report);
        bcReportCachePut($pdo, $fy, $key, $revision, $report);
        return $report;
    }

    private static function checkBatch(PDO $pdo, string $fy, string $date, array $batch, array &$report): void
    {
        $ids = array_column($batch, 'id');
        $products = [];
        foreach ($batch as $bill) {
            foreach (($bill['items'] ?? []) as $line) {
                if (is_array($line)) $products[bcDeltaRelatedProductId($line)] = true;
            }
        }
        $known = array_column(loadRecordsByIds($pdo, BILLCRAFT_TABLES['products'], $fy, array_keys($products)), null, 'id');
        $moves = loadRecordsByFieldValues($pdo, BILLCRAFT_TABLES['moves'], $fy, ['inv'=>$ids,'invoiceId'=>$ids]);
        $sales = [];
        foreach ($moves as $move) {
            if (($move['type'] ?? '') !== 'Sale' || ($move['date'] ?? '') > $date) continue;
            $id = trim((string)($move['inv'] ?? '')) ?: trim((string)($move['invoiceId'] ?? ''));
            $pid = bcDeltaRelatedProductId($move);
            if ($pid !== '') $sales[$id][$pid][] = $move;
        }
        foreach ($batch as $bill) {
            $id = $bill['id'] ?? '';
            foreach (self::issues($bill, $known, $sales[$id] ?? []) as $issue) {
                ++$report['count'];
                if (count($report['rows']) < 100) {
                    $report['rows'][] = ['id'=>$id,'no'=>$bill['no'] ?? '', 'date'=>$bill['date'] ?? ''] + $issue;
                }
            }
        }
    }

    public static function issues(array $bill, array $known, array $sales): array
    {
        $issues = [];
        if (isset($bill['numberIssue']) || empty($bill['items'])) {
            $issues[] = ['name'=>'—','amount'=>$bill['total'] ?? null,'reason'=>$bill['numberIssue'] ?? 'Missing invoice items'];
        }
        // Compare net quantities by product. FIFO can split one item across several rates.
        $groups = [];
        foreach (($bill['items'] ?? []) as $line) {
            if (!is_array($line)) continue;
            $pid = bcDeltaRelatedProductId($line);
            $qty = (float)($line['net'] ?? ((float)($line['qty'] ?? 0) - (float)($line['ret'] ?? 0)));
            if ($qty <= 0) continue;
            $name = (string)($line['name'] ?? '');
            $amount = (float)($line['total'] ?? ($qty * (float)($line['rate'] ?? 0)));
            if ($pid === '') {
                $issues[] = compact('name','amount') + ['reason'=>'No product linked to invoice item'];
                continue;
            }
            $groups[$pid] ??= ['name'=>$name,'qty'=>0,'amount'=>0];
            $groups[$pid]['qty'] += $qty;
            $groups[$pid]['amount'] += $amount;
        }
        foreach (array_unique(array_merge(array_keys($groups), array_keys($sales))) as $pid) {
            $row = $groups[$pid] ?? ['name'=>$known[$pid]['name'] ?? $pid,'qty'=>0,'amount'=>null];
            $reasons = [];
            if (!isset($known[$pid])) $reasons[] = 'Product missing from register';
            $deducted = 0;
            foreach (($sales[$pid] ?? []) as $move) {
                $deducted -= (float)($move['qty'] ?? 0);
                $cost = $move['cost'] ?? $move['amount'] ?? (abs((float)($move['qty'] ?? 0)) * (float)($move['buy'] ?? 0));
                if ((float)$cost <= 0) $reasons[] = 'Check zero or missing sale cost';
                if (empty($move['date'])) $reasons[] = 'Missing stock entry date';
                if (!empty($move['no']) && trim((string)$move['no']) !== trim((string)($bill['no'] ?? ''))) {
                    $reasons[] = 'Stock entry invoice number differs';
                }
            }
            if (abs($deducted - $row['qty']) > 0.000001) {
                $reasons[] = 'Billed ' . $row['qty'] . ', stock deducted ' . $deducted;
            }
            if ($reasons) $issues[] = $row + ['reason'=>implode(' · ',array_unique($reasons))];
        }
        return $issues;
    }
}
