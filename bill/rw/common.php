<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli' && !defined('BILLCRAFT_INTERNAL_RW')) {
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store, max-age=0');
    exit('<!doctype html><html lang="en"><head><meta charset="utf-8"><title>404 Not Found</title></head><body><h1>404 Not Found</h1></body></html>');
}

const BILLCRAFT_RW_READ_ACTIONS = [
    'search_suggestions',
    'lookup_barcode',
    'load_page',
    'load_record',
    'load_counts',
    'dashboard_metrics',
    'dashboard_chart_data',
    'get_pnl',
    'get_below_cost_sales',
    'export_balance_sheet',
    'get_stock_fifo',
    'get_stock_valuation',
    'get_stock_supplier_options',
    'preview_supplier_return',
    'get_customer_invoices',
    'get_customer_return_lines',
    'search_gst_note_invoices',
    'get_gst_note_invoice_lines',
    'preview_gst_note_return',
    'get_gst_note_invoice',
    'calculate_invoice',
    'next_invoice_number',
    'check_invoice_save_status',
    'get_compliance_summary',
    'get_bank_passbook',
    'export_bank_passbook',
    'get_gstr1_export',
    'get_gstr3b_summary',
    'get_gst_summary',
    'get_supplier_ledger',
    'get_tds_summary',
    'get_payroll_summary',
    'get_loan_summary',
    'get_expense_summary',
    'get_asset_register',
    'get_party_ledger',
    'get_tally_day_book',
    'get_tally_trial_balance',
    'get_tally_balance_sheet',
    'get_tally_aging_analysis',
    'get_tally_ratio_analysis',
    'export_tally_xml',
    'get_audit_trail',
];

const BILLCRAFT_RW_WRITE_ACTIONS = [
    'save_customer',
    'save_stock_movement',
    'save_purchase_entry',
    'save_raw_material_purchase',
    'delete_customer',
    'delete_product',
    'save_product',
    'save_expense',
    'toggle_expense_status',
    'pay_expense',
    'save_manual_tax_record',
    'save_entry',
    'save_tds_rule',
    'save_msme_rule',
    'employee_other_deduction',
    'save_employee_pf_payment',
    'delete_company_module_record',
    'save_app_settings',
    'save_advanced_compliance',
    'save_company_module_record',
    'save_fixed_asset',
    'save_loan_entry',
    'save_supplier_repayment',
    'save_tax_payment',
    'save_tds_payment',
    'save_payment',
    'save_invoice',
    'delete_invoice',
    'save_record',
    'delete_record',
    'save_contra_entry',
    'save_journal_entry',
];

function bcRwRouteHeader(string $lane): void
{
    if (!headers_sent()) {
        header('X-BillCraft-RW-Lane: ' . $lane);
    }
}

function bcEnsureInvoiceDraftsTable(PDO $pdo): void
{
    static $ready = [];
    $cid = spl_object_id($pdo);
    if (!empty($ready[$cid])) return;
    $baseKey = billcraftSchemaCacheKey($pdo);
    $draftsCacheKey = $baseKey !== null ? ($baseKey . ':drafts_ready') : null;
    if ($draftsCacheKey !== null && bcRuntimeCacheGet($draftsCacheKey) === '1') {
        $ready[$cid] = true;
        return;
    }
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS billcraft_invoice_drafts (
            financial_year VARCHAR(10) NOT NULL,
            draft_id VARCHAR(80) NOT NULL,
            invoice_id VARCHAR(190) NOT NULL,
            invoice_no VARCHAR(32) NOT NULL DEFAULT '',
            status VARCHAR(20) NOT NULL DEFAULT 'saved',
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (financial_year, draft_id),
            INDEX idx_invoice_id (financial_year, invoice_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $ready[$cid] = true;
    if ($draftsCacheKey !== null) {
        bcRuntimeCacheSet($draftsCacheKey, '1', 3600);
    }
}

function bcEnrichInvoiceRecord(PDO $pdo, string $financialYear, array $record, ?array $invSettings = null): array
{
    $recordId = (string)($record['id'] ?? '');
    if ($recordId === '') return $record;
    if ($invSettings === null) {
        $invSettings = loadRecordTable($pdo, BILLCRAFT_TABLES['settings'], $financialYear)[0] ?? [];
    }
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
    return $record;
}

function bcNextInvoiceNumberForSeries(PDO $pdo, string $financialYear, string $invType = 'Tax Invoice', string $requestedNumber = ''): string
{
    $isProforma = ($invType === 'Proforma Invoice');
    $prefix = $isProforma ? 'PF-' : 'INV-';
    $cleanRequested = strtoupper(trim($requestedNumber));
    if ($cleanRequested !== '' && preg_match('/\A([A-Za-z0-9\/-]*?)(\d+)\z/', $cleanRequested, $reqMatch)) {
        if ($reqMatch[1] !== '') {
            $prefix = $reqMatch[1];
        }
    }
    if (strlen($prefix) > 12) $prefix = $isProforma ? 'PF-' : 'INV-';
    $table = BILLCRAFT_TABLES['invoices'];
    $noCol = fieldColumnName('no');
    $typeCol = fieldColumnName('invType');
    $cols = bcTableColumns($pdo, $table);
    $maxNum = 0;
    $foundPad = 0;
    if (isset($cols[$noCol])) {
        $likePrefix = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $prefix) . '%';
        $sql = 'SELECT ' . quoteColumn($noCol) . (isset($cols[$typeCol]) ? ', ' . quoteColumn($typeCol) : '')
            . ' FROM `' . $table . '` WHERE financial_year = ? AND UPPER(TRIM(COALESCE(' . quoteColumn($noCol) . ", ''))) LIKE ?";
        $q = $pdo->prepare($sql);
        $q->execute([$financialYear, $likePrefix]);
        while ($row = $q->fetch(PDO::FETCH_NUM)) {
            $rowIsProforma = (($row[1] ?? 'Tax Invoice') === 'Proforma Invoice');
            if ($rowIsProforma !== $isProforma) continue;
            $storedNo = strtoupper(trim((string)($row[0] ?? '')));
            if (preg_match('/\A(.*?)(\d+)\z/', $storedNo, $m) && $m[1] === $prefix) {
                $n = (int)$m[2];
                $l = strlen($m[2]);
                if ($n > $maxNum) {
                    $maxNum = $n;
                    $foundPad = $l;
                } elseif ($n === $maxNum && $l > $foundPad) {
                    $foundPad = $l;
                }
            }
        }
    }
    $padLen = $foundPad > 0 ? $foundPad : 4;
    $nextDigits = (string)($maxNum + 1);
    $candidate = $prefix . str_pad($nextDigits, $padLen, '0', STR_PAD_LEFT);
    if (strlen($candidate) > 16) {
        $candidate = substr($prefix, 0, max(1, 16 - strlen($nextDigits))) . $nextDigits;
    }
    return $candidate;
}
