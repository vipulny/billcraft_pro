<?php
declare(strict_types=1);

namespace BillCraft\Reporting;

use PDO;

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg' && !defined('BILLCRAFT_INTERNAL')) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    exit('{"ok":false,"error":"Forbidden"}');
}

/**
 * Stable SQL names for legacy records. Views can be installed without moving
 * records or changing the BillCraft write paths.
 */
final class ReportingViews
{
    public static function install(PDO $pdo): array
    {
        $definitions = [
            'bc_report_invoices' => ['billcraft_invoices', [
                'invoice_no' => ['no', 'text'], 'invoice_date' => ['date', 'date'],
                'customer_id' => ['customerId', 'text'], 'customer_name' => ['customer', 'text'],
                'customer_gstin' => ['gstin', 'text'], 'place_of_supply' => ['supplyState', 'text'],
                'invoice_type' => ['invType', 'text'], 'taxable_amount' => ['taxable', 'money'],
                'cgst' => ['cgst', 'money'], 'sgst' => ['sgst', 'money'], 'igst' => ['igst', 'money'],
                'total' => ['total', 'money'],
            ]],
            'bc_report_payments' => ['billcraft_payments', [
                'invoice_id' => ['inv', 'text'], 'payment_date' => ['date', 'date'],
                'amount' => ['amount', 'money'], 'method' => ['method', 'text'],
            ]],
            'bc_report_purchases' => ['billcraft_purchases', [
                'purchase_date' => ['date', 'date'], 'bill_no' => ['billNo', 'text'],
                'supplier_id' => ['supplierId', 'text'], 'supplier_name' => ['supplierName', 'text'],
                'move_id' => ['moveId', 'text'], 'taxable_amount' => ['taxable', 'money'],
                'cgst' => ['cgst', 'money'], 'sgst' => ['sgst', 'money'], 'igst' => ['igst', 'money'],
                'total' => ['total', 'money'],
            ]],
            'bc_report_tds' => ['billcraft_tds_entries', [
                'entry_date' => ['date', 'date'], 'kind' => ['kind', 'text'],
                'party' => ['party', 'text'], 'section_code' => ['section', 'text'],
                'statutory_section' => ['statutorySection', 'text'],
                'base_amount' => ['baseAmount', 'money'], 'amount' => ['amount', 'money'],
                'source_id' => ['sourceId', 'text'],
            ]],
        ];

        foreach ($definitions as $view => [$table, $fields]) {
            $columns = \bcTableColumns($pdo, $table, true);
            $selection = ['financial_year', 'record_id', 'updated_at'];
            foreach ($fields as $alias => [$field, $type]) {
                $key = \fieldColumnName($field);
                $column = isset($columns[$key]) ? \quoteColumn($key) : 'NULL';
                $expression = match ($type) {
                    'money' => "CASE WHEN $column REGEXP '^-?[0-9]{1,24}([.][0-9]{1,6})?$' THEN CAST($column AS DECIMAL(30,6)) END",
                    'date' => "CAST(NULLIF($column, '') AS DATE)",
                    default => "NULLIF($column, '')",
                };
                $selection[] = $expression . ' AS ' . \quoteColumn($alias);
            }
            $pdo->exec('CREATE OR REPLACE SQL SECURITY INVOKER VIEW ' . \quoteColumn($view)
                . ' AS SELECT ' . implode(', ', $selection) . ' FROM ' . \quoteColumn($table));
        }
        return array_keys($definitions);
    }
}
