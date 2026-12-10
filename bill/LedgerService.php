<?php
declare(strict_types=1);

namespace BillCraft\Accounting;

use DateTimeImmutable;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg' && !defined('BILLCRAFT_INTERNAL')) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    exit('{"ok":false,"error":"Forbidden"}');
}

final class LedgerService
{
    public function __construct(private readonly PDO $pdo) {}

    public function ensureSchema(): void
    {
        $ddl = [
            "CREATE TABLE IF NOT EXISTS bc_chart_of_accounts (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                financial_year VARCHAR(10) NOT NULL,
                code VARCHAR(32) NOT NULL,
                name VARCHAR(160) NOT NULL,
                account_group VARCHAR(80) NOT NULL,
                nature ENUM('ASSET','LIABILITY','EQUITY','INCOME','EXPENSE') NOT NULL,
                parent_id BIGINT UNSIGNED NULL,
                is_system TINYINT(1) NOT NULL DEFAULT 0,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_bc_coa_fy_code (financial_year, code),
                KEY ix_bc_coa_fy_nature (financial_year, nature),
                CONSTRAINT fk_bc_coa_parent FOREIGN KEY (parent_id) REFERENCES bc_chart_of_accounts(id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS bc_journal_entries (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                financial_year VARCHAR(10) NOT NULL,
                voucher_no VARCHAR(64) NOT NULL,
                entry_date DATE NOT NULL,
                narration VARCHAR(500) NOT NULL,
                source_type VARCHAR(48) NULL,
                source_id VARCHAR(96) NULL,
                status ENUM('POSTED','REVERSED') NOT NULL DEFAULT 'POSTED',
                reverses_entry_id BIGINT UNSIGNED NULL,
                created_by VARCHAR(190) NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_bc_journal_fy_voucher (financial_year, voucher_no),
                KEY ix_bc_journal_date (financial_year, entry_date),
                KEY ix_bc_journal_source (financial_year, source_type, source_id),
                CONSTRAINT fk_bc_journal_reversal FOREIGN KEY (reverses_entry_id) REFERENCES bc_journal_entries(id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS bc_journal_lines (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                journal_entry_id BIGINT UNSIGNED NOT NULL,
                account_id BIGINT UNSIGNED NOT NULL,
                line_narration VARCHAR(255) NULL,
                debit DECIMAL(15,2) NOT NULL DEFAULT 0.00,
                credit DECIMAL(15,2) NOT NULL DEFAULT 0.00,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY ix_bc_jline_account (account_id, journal_entry_id),
                CONSTRAINT fk_bc_jline_entry FOREIGN KEY (journal_entry_id) REFERENCES bc_journal_entries(id) ON DELETE RESTRICT,
                CONSTRAINT fk_bc_jline_account FOREIGN KEY (account_id) REFERENCES bc_chart_of_accounts(id) ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            "CREATE TABLE IF NOT EXISTS bc_accounting_period_locks (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                financial_year VARCHAR(10) NOT NULL,
                locked_through DATE NOT NULL,
                locked_by VARCHAR(190) NULL,
                reason VARCHAR(255) NOT NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_bc_period_lock_fy (financial_year)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            "CREATE TABLE IF NOT EXISTS bc_audit_chain (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                financial_year VARCHAR(10) NOT NULL,
                event_type VARCHAR(48) NOT NULL,
                entity_type VARCHAR(48) NOT NULL,
                entity_id VARCHAR(96) NOT NULL,
                payload_json LONGTEXT NOT NULL,
                previous_hash CHAR(64) NULL,
                event_hash CHAR(64) NOT NULL,
                actor VARCHAR(190) NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_bc_audit_hash (event_hash),
                KEY ix_bc_audit_entity (financial_year, entity_type, entity_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        ];
        foreach ($ddl as $sql) $this->pdo->exec($sql);
    }

    public function seedDefaultAccounts(string $fy): void
    {
        $accounts = [
            ['1000','Assets','Assets','ASSET'], ['1010','Cash in Hand','Cash & Bank','ASSET'],
            ['1020','Bank Accounts','Cash & Bank','ASSET'], ['1100','Trade Receivables','Current Assets','ASSET'],
            ['1200','Input GST Credit','Tax Assets','ASSET'], ['1300','Inventory','Current Assets','ASSET'],
            ['2000','Liabilities','Liabilities','LIABILITY'], ['2010','Trade Payables','Current Liabilities','LIABILITY'],
            ['2100','Output GST Payable','Tax Liabilities','LIABILITY'], ['2200','TDS Payable','Tax Liabilities','LIABILITY'],
            ['3000','Owner Equity','Equity','EQUITY'], ['3100','Retained Earnings','Equity','EQUITY'],
            ['4000','Sales','Operating Income','INCOME'], ['4100','Other Income','Other Income','INCOME'],
            ['5000','Cost of Goods Sold','Direct Expenses','EXPENSE'], ['5100','Purchase','Direct Expenses','EXPENSE'],
            ['6000','Salary Expense','Operating Expenses','EXPENSE'], ['6100','Rent Expense','Operating Expenses','EXPENSE'],
            ['6200','Office & Admin Expense','Operating Expenses','EXPENSE'], ['6300','Depreciation Expense','Operating Expenses','EXPENSE']
        ];
        $stmt = $this->pdo->prepare('INSERT IGNORE INTO bc_chart_of_accounts (financial_year,code,name,account_group,nature,is_system) VALUES (?,?,?,?,?,1)');
        foreach ($accounts as $a) $stmt->execute([$fy, ...$a]);
    }

    /** @param array{date:string,narration:string,lines:array,sourceType?:string,sourceId?:string,voucherNo?:string} $entry */
    public function post(string $fy, array $entry, ?string $actor = null): int
    {
        return $this->mutate($fy, fn() => $this->insertJournal($fy, $entry, $actor));
    }

    private function insertJournal(string $fy, array $entry, ?string $actor, ?int $reverses = null): int
    {
        $date = $this->postingDate($fy, (string)($entry['date'] ?? ''));
        $narration = trim((string)($entry['narration'] ?? ''));
        $lines = $entry['lines'] ?? null;
        if ($narration === '' || !is_array($lines) || count($lines) < 2) throw new InvalidArgumentException('Narration और कम-से-कम दो ledger lines जरूरी हैं।');
        $validated = JournalValidator::validate($lines);
        $normalized = $validated['lines'];
        $debit = $validated['debit']; $credit = $validated['credit'];
        $this->assertPeriodOpen($fy, $date);

        $ids = array_values(array_unique(array_column($normalized, 0)));
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $check = $this->pdo->prepare("SELECT id FROM bc_chart_of_accounts WHERE financial_year = ? AND is_active = 1 AND id IN ($marks)");
        $check->execute([$fy, ...$ids]);
        if (count($check->fetchAll(PDO::FETCH_COLUMN)) !== count($ids)) throw new InvalidArgumentException('एक या अधिक ledger इस financial year में उपलब्ध नहीं हैं।');
        $voucher = trim((string)($entry['voucherNo'] ?? '')) ?: $this->nextVoucher($fy);
        $head = $this->pdo->prepare("INSERT INTO bc_journal_entries (financial_year,voucher_no,entry_date,narration,source_type,source_id,created_by,reverses_entry_id) VALUES (?,?,?,?,?,?,?,?)");
        $head->execute([$fy,$voucher,$date,$narration,$entry['sourceType'] ?? null,$entry['sourceId'] ?? null,$actor,$reverses]);
        $id = (int)$this->pdo->lastInsertId();
        $lineStmt = $this->pdo->prepare('INSERT INTO bc_journal_lines (journal_entry_id,account_id,line_narration,debit,credit) VALUES (?,?,?,?,?)');
        foreach ($normalized as [$accountId,$lineNarration,$d,$c]) $lineStmt->execute([$id,$accountId,$lineNarration ?: null,number_format($d,2,'.',''),number_format($c,2,'.','')]);
        $this->appendAudit($fy, 'POST', 'JOURNAL', (string)$id, ['voucherNo'=>$voucher,'date'=>$date,'narration'=>$narration,'debit'=>round($debit,2),'credit'=>round($credit,2)], $actor);
        return $id;
    }

    public function trialBalance(string $fy): array
    {
        $sql = "SELECT a.id,a.code,a.name,a.account_group,a.nature,COALESCE(SUM(l.debit),0) debit,COALESCE(SUM(l.credit),0) credit
                FROM bc_chart_of_accounts a LEFT JOIN (bc_journal_lines l JOIN bc_journal_entries j ON j.id=l.journal_entry_id) ON l.account_id=a.id AND j.financial_year=a.financial_year
                WHERE a.financial_year=? GROUP BY a.id,a.code,a.name,a.account_group,a.nature ORDER BY a.code";
        $q=$this->pdo->prepare($sql); $q->execute([$fy]); $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        $td=0.0; $tc=0.0;
        foreach ($rows as &$r) { $r['debit']=round((float)$r['debit'],2); $r['credit']=round((float)$r['credit'],2); $r['balance']=round($r['debit']-$r['credit'],2); $td+=$r['debit']; $tc+=$r['credit']; } unset($r);
        return ['rows'=>$rows,'totalDebit'=>round($td,2),'totalCredit'=>round($tc,2),'isBalanced'=>abs($td-$tc)<0.01];
    }

    public function balanceSheet(string $fy, ?string $asOf = null): array
    {
        $asOf = $asOf ? $this->validDate($asOf) : null;
        $sql = "SELECT a.nature, SUM(l.debit-l.credit) net FROM bc_chart_of_accounts a
                JOIN bc_journal_lines l ON l.account_id=a.id JOIN bc_journal_entries j ON j.id=l.journal_entry_id
                WHERE a.financial_year=? AND j.financial_year=? " . ($asOf ? ' AND j.entry_date<=?' : '') . " GROUP BY a.nature";
        $q=$this->pdo->prepare($sql); $params=[$fy,$fy]; if($asOf)$params[]=$asOf; $q->execute($params);
        $values=['ASSET'=>0.0,'LIABILITY'=>0.0,'EQUITY'=>0.0,'INCOME'=>0.0,'EXPENSE'=>0.0];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r) $values[$r['nature']]=round((float)$r['net'],2);
        $assets=$values['ASSET']; $liabilities=-$values['LIABILITY']; $equity=-$values['EQUITY'];
        $currentProfit=-$values['INCOME']-$values['EXPENSE'];
        return ['asOf'=>$asOf,'assets'=>$assets,'liabilities'=>$liabilities,'equity'=>$equity,'currentYearProfit'=>$currentProfit,'liabilitiesAndEquity'=>round($liabilities+$equity+$currentProfit,2),'difference'=>round($assets-($liabilities+$equity+$currentProfit),2)];
    }

    public function reverse(string $fy, int $entryId, string $date, ?string $actor = null): int
    {
        return $this->mutate($fy, function () use ($fy, $entryId, $date, $actor): int {
            $q=$this->pdo->prepare("SELECT * FROM bc_journal_entries WHERE id=? AND financial_year=? AND status='POSTED' FOR UPDATE"); $q->execute([$entryId,$fy]); $head=$q->fetch(PDO::FETCH_ASSOC);
            if(!$head) throw new RuntimeException('Posted journal entry नहीं मिला या पहले ही reverse हो चुका है।');
            if ($date < $head['entry_date']) throw new InvalidArgumentException('Reversal date cannot precede the original posting.');
            $lines=$this->pdo->prepare('SELECT account_id,line_narration,debit,credit FROM bc_journal_lines WHERE journal_entry_id=?'); $lines->execute([$entryId]);
            $reverseLines=[]; foreach($lines->fetchAll(PDO::FETCH_ASSOC) as $l) $reverseLines[]=['accountId'=>(int)$l['account_id'],'narration'=>'Reversal: '.(string)$l['line_narration'],'debit'=>(float)$l['credit'],'credit'=>(float)$l['debit']];
            $reverseId=$this->insertJournal($fy,['date'=>$date,'narration'=>'Reversal of '.$head['voucher_no'].': '.$head['narration'],'sourceType'=>'REVERSAL','sourceId'=>(string)$entryId,'lines'=>$reverseLines],$actor,$entryId);
            $this->pdo->prepare("UPDATE bc_journal_entries SET status='REVERSED' WHERE id=? AND financial_year=?")->execute([$entryId,$fy]);
            $this->appendAudit($fy,'REVERSE','JOURNAL',(string)$entryId,['reversalEntryId'=>$reverseId],$actor);
            return $reverseId;
        });
    }

    public function lockPeriod(string $fy, string $through, string $reason, ?string $actor=null): void
    {
        $through=$this->postingDate($fy,$through); if(trim($reason)==='') throw new InvalidArgumentException('Lock का कारण देना जरूरी है।');
        $this->mutate($fy, function () use ($fy, $through, $reason, $actor): void {
            $q=$this->pdo->prepare('INSERT INTO bc_accounting_period_locks (financial_year,locked_through,locked_by,reason) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE locked_through=GREATEST(locked_through,VALUES(locked_through)),locked_by=VALUES(locked_by),reason=VALUES(reason)');
            $q->execute([$fy,$through,$actor,$reason]);
            $this->appendAudit($fy,'LOCK_PERIOD','PERIOD',$through,['reason'=>$reason],$actor);
        });
    }

    private function mutate(string $fy, callable $operation): mixed
    {
        $database = (string)$this->pdo->query('SELECT DATABASE()')->fetchColumn();
        $lockName = 'bc:journal:' . substr(hash('sha256', $database . '|' . $fy), 0, 48);
        $lock = $this->pdo->prepare('SELECT GET_LOCK(?, 10)');
        $lock->execute([$lockName]);
        if ((int)$lock->fetchColumn() !== 1) throw new RuntimeException('The ledger is busy. Retry the operation.');
        try {
            $this->pdo->beginTransaction();
            try {
                $result = $operation();
                $this->pdo->commit();
                return $result;
            } catch (Throwable $error) {
                if ($this->pdo->inTransaction()) $this->pdo->rollBack();
                throw $error;
            }
        } finally {
            $this->pdo->prepare('DO RELEASE_LOCK(?)')->execute([$lockName]);
        }
    }

    private function postingDate(string $fy, string $date): string
    {
        require_once __DIR__ . '/FinancialYear.php';
        $date = $this->validDate($date);
        $year = str_starts_with($fy, 'FY ') ? substr($fy, 3) : $fy;
        $bounds = \BillCraft\Support\FinancialYear::bounds($year);
        if ($date < $bounds['start'] || $date > $bounds['end']) {
            throw new InvalidArgumentException('Posting date must fall within the selected financial year.');
        }
        return $date;
    }

    private function assertPeriodOpen(string $fy,string $date): void
    { $q=$this->pdo->prepare('SELECT locked_through FROM bc_accounting_period_locks WHERE financial_year=? LIMIT 1'); $q->execute([$fy]); $locked=$q->fetchColumn(); if($locked && $date<=(string)$locked) throw new RuntimeException('यह accounting period '.$locked.' तक locked है; इस तारीख में posting नहीं हो सकती।'); }
    private function appendAudit(string $fy,string $type,string $entity,string $id,array $payload,?string $actor): void
    { $last=$this->pdo->prepare('SELECT event_hash FROM bc_audit_chain WHERE financial_year=? ORDER BY id DESC LIMIT 1 FOR UPDATE'); $last->execute([$fy]); $prev=$last->fetchColumn() ?: null; $json=json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR); $hash=hash('sha256',implode('|',[$fy,$type,$entity,$id,$json,(string)$prev,(string)$actor])); $ins=$this->pdo->prepare('INSERT INTO bc_audit_chain (financial_year,event_type,entity_type,entity_id,payload_json,previous_hash,event_hash,actor) VALUES (?,?,?,?,?,?,?,?)'); $ins->execute([$fy,$type,$entity,$id,$json,$prev,$hash,$actor]); }
    private function nextVoucher(string $fy): string { $q=$this->pdo->prepare("SELECT COALESCE(MAX(id),0)+1 FROM bc_journal_entries WHERE financial_year=?");$q->execute([$fy]);return 'JV-'.$fy.'-'.str_pad((string)$q->fetchColumn(),6,'0',STR_PAD_LEFT); }
    private function validDate(string $date): string { $d=DateTimeImmutable::createFromFormat('!Y-m-d',$date); if(!$d||$d->format('Y-m-d')!==$date)throw new InvalidArgumentException('Date YYYY-MM-DD format में दें।'); return $date; }
}
