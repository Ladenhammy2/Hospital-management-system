<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Default GL Account Codes for Automated Operational Postings
    |--------------------------------------------------------------------------
    |
    | These standard account codes anchor the automatic posting rules.
    | GlService::postFor() resolves each code into the company's active GL
    | account by stable code (M-3).
    |
    */
    'accounts' => [
        'cash' => '1100',
        'bank' => '1110',
        'ar_patients' => '1120',
        'ar_insurers' => '1130',
        'inventory' => '1140',
        'ap_suppliers' => '2100',
        'patient_deposits' => '2200',
        'tax_payable' => '2300',
        'retained_earnings' => '3100',
        'rev_consultation' => '4100',
        'rev_pharmacy' => '4200',
        'rev_lab' => '4300',
        'rev_radiology' => '4400',
        'rev_procedures' => '4500',
        'rev_nursing' => '4600',
        'rev_other' => '4900',
        'cogs_pharmacy' => '5100',
        'stock_writeoff' => '5200',
        'expense_general' => '5900',

        // B13.4 payroll postings
        'salaries_expense' => '5400',
        'statutory_payable' => '2300',
        'payroll_accrual' => '2400',
    ],
];
