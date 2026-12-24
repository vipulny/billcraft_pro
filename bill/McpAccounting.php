<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'&&!defined('BILLCRAFT_INTERNAL'))exit;

final class McpAccounting
{
    // Exact server handlers only. New handlers require an explicit classification.
    const COMMANDS=[
        'calculate'=>['calculate_invoice','preview_tds','preview_payroll','preview_employee_pf',
            'preview_gst_note_return','preview_supplier_return'],
        'report'=>['get_pnl','get_gst_summary','get_gstr3b_summary','get_gstr1_export','get_tds_summary',
            'get_stock_valuation','get_stock_fifo','get_asset_register','get_loan_summary','get_payroll_summary',
            'get_expense_summary','get_compliance_summary','get_tally_day_book','get_tally_ratio_analysis',
            'get_tally_aging_analysis','get_tally_balance_sheet','get_tally_trial_balance','ledger_trial_balance',
            'ledger_balance_sheet','get_party_ledger','get_supplier_ledger','get_below_cost_sales','get_customer_invoices',
            'get_customer_return_lines','get_gst_note_invoice','get_gst_note_invoice_lines','dashboard_chart_data',
            'dashboard_metrics','check_invoice_save_status','get_bank_passbook','get_tds_rules','get_verified_tds_rules',
            'get_stock_supplier_options','next_invoice_number','search_gst_note_invoices'],
        'persist'=>['save_invoice','save_purchase_entry','save_payment','save_tds_payment','save_tax_payment',
            'save_loan_entry','save_supplier_repayment','save_employee_pf_payment','employee_other_deduction',
            'save_manual_tax_record','save_payroll','save_fixed_asset','save_company_module_record','save_entry',
            'save_expense','pay_expense','save_stock_movement','save_contra_entry','save_journal_entry','ledger_post',
            'ledger_reverse','recalculate_totals_chunk','calculate_tax_workbench'],
        'record'=>['load_record']
    ];

    public static function category(string $action):?string
    {
        foreach(self::COMMANDS as $category=>$actions)if(in_array($action,$actions,true))return $category;
        return null;
    }

    public static function allowed(array $request):bool
    {
        $action=$request['action']??null;
        if(!is_string($action)||self::category($action)===null||!is_string($request['financialYear']??null))return false;
        if(array_intersect(['connection','sql','password','credentials','targetDatabase'],array_keys($request)))return false;
        if($action==='load_record'&&!in_array($request['collection']??null,BILLCRAFT_COLLECTIONS,true))return false;
        return true;
    }

    // Read through the normal decoder while the row is still transaction-locked.
    // Reject any missing or altered financial value, including nested invoice lines.
    public static function verifyStored(PDO $db,string $table,string $fy,string $id,array $expected):void
    {
        if(!$db->inTransaction()||!in_array($table,BILLCRAFT_TABLES,true))throw new LogicException('Invalid verification scope');
        $stored=loadRecordById($db,$table,$fy,$id);
        if(!$stored||!self::matches($expected,$stored))throw new RuntimeException('Financial record read-back failed. Save cancelled.');
    }

    private static function matches(array $expected,array $actual):bool
    {
        foreach($expected as $key=>$value){
            if($key==='createdBy')continue;
            if(!array_key_exists($key,$actual))return false;
            $saved=$actual[$key];
            if(is_array($value)){
                if(!is_array($saved)||count($value)!==count($saved)||!self::matches($value,$saved))return false;
            }elseif(is_float($value)){
                if(!(is_float($saved)||is_int($saved))||!is_finite($value)||abs($value-$saved)>1e-8)return false;
            }elseif($value!==$saved)return false;
        }
        return true;
    }
}
