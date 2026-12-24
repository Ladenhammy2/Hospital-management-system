<?php

return [

    /*
    |----------------------------------------------------------------------
    | Reporting hub catalog
    |----------------------------------------------------------------------
    | Drives GET /reports. Each entry links to a report route; `key` is the
    | permission page key gating that route — the hub lists only entries
    | the actor can `view` (underlying routes carry their own middleware).
    | `route` is an in-app uri without leading slash (pages pass it through
    | url()). `available` => false renders a "coming soon" tile for B14.x
    | reports that have not shipped yet.
    |----------------------------------------------------------------------
    */

    'groups' => [
        'Clinical',
        'Pharmacy & inventory',
        'Financial',
        'Oversight',
    ],

    'entries' => [

        // --- Clinical ---------------------------------------------------
        ['key' => 'B14.1', 'group' => 'Clinical', 'icon' => 'ClipboardList',
            'title' => 'Daily OPD statistics', 'route' => 'reports/daily-opd', 'available' => true,
            'description' => 'Attendances, new vs revisit, referral sources — the daily outpatient return.'],
        ['key' => 'B14.2', 'group' => 'Clinical', 'icon' => 'Bug',
            'title' => 'Morbidity report', 'route' => 'reports/morbidity', 'available' => false,
            'description' => 'Diagnosis counts by ICD-10 code, age band, and sex — the outpatient morbidity return.'],
        ['key' => 'B14.3', 'group' => 'Clinical', 'icon' => 'Users',
            'title' => 'Demographic reports', 'route' => 'reports/demographics', 'available' => true,
            'description' => 'Registrations and attendances by age band, sex, and catchment area.'],
        ['key' => 'B14.4', 'group' => 'Clinical', 'icon' => 'Stethoscope',
            'title' => 'Doctor performance', 'route' => 'reports/doctor-performance', 'available' => false,
            'description' => 'Patients seen, services billed, and utilisation per clinician.'],
        ['key' => 'B14.6', 'group' => 'Clinical', 'icon' => 'Timer',
            'title' => 'Lab workload & TAT', 'route' => 'reports/lab-workload', 'available' => false,
            'description' => 'Test volumes and turnaround time from order to verified result.'],
        ['key' => 'B6.7', 'group' => 'Clinical', 'icon' => 'FlaskConical',
            'title' => 'Lab result reports', 'route' => 'laboratory/reports', 'available' => true,
            'description' => 'Result registers, abnormal flags, and printable result reports.'],
        ['key' => 'B14.9', 'group' => 'Clinical', 'icon' => 'ShieldAlert',
            'title' => 'Notifiable disease', 'route' => 'reports/notifiable-diseases', 'available' => false,
            'description' => 'Surveillance counts for notifiable conditions, aggregated weekly.'],
        ['key' => 'B14.10', 'group' => 'Clinical', 'icon' => 'FileDown',
            'title' => 'MoH / DHIS2 export', 'route' => 'reports/dhis2', 'available' => false,
            'description' => 'Monthly aggregate export in the Ministry of Health DHIS2 format.'],

        // --- Pharmacy & inventory ---------------------------------------
        ['key' => 'B10.13', 'group' => 'Pharmacy & inventory', 'icon' => 'PackageSearch',
            'title' => 'Consumption reports', 'route' => 'reports/consumption', 'available' => true,
            'description' => 'Stock consumed vs lost, derived from the ledger at batch cost paid.'],
        ['key' => 'B14.7', 'group' => 'Pharmacy & inventory', 'icon' => 'Boxes',
            'title' => 'Stock valuation', 'route' => 'reports/stock-valuation', 'available' => false,
            'description' => 'On-hand quantities and value by store — at cost and at sale price.'],
        ['key' => 'B14.8', 'group' => 'Pharmacy & inventory', 'icon' => 'PackageX',
            'title' => 'Expiry & near-expiry', 'route' => 'reports/expiry', 'available' => false,
            'description' => 'Batches expired or nearing expiry, with the value at risk.'],

        // --- Financial ---------------------------------------------------
        ['key' => 'B14.5', 'group' => 'Financial', 'icon' => 'Banknote',
            'title' => 'Revenue reports', 'route' => 'reports/revenue', 'available' => false,
            'description' => 'Income by department, payer, and service line — the revenue rollup.'],
        ['key' => 'B9.9', 'group' => 'Financial', 'icon' => 'HandCoins',
            'title' => 'Daily collection', 'route' => 'billing/reports/daily-collection', 'available' => true,
            'description' => 'Receipts, refunds, and deposits reconciled by cashier, shift, and method.'],
        ['key' => 'B9.10', 'group' => 'Financial', 'icon' => 'ReceiptText',
            'title' => 'Debtors', 'route' => 'billing/reports/debtors', 'available' => true,
            'description' => 'Open invoice balances aged by raised date — patient and sponsor.'],
        ['key' => 'B12.2', 'group' => 'Financial', 'icon' => 'Scale',
            'title' => 'AR / AP aging', 'route' => 'finance/ar-ap', 'available' => true,
            'description' => 'Receivables and payables aging — patients, insurers, and suppliers.'],
        ['key' => 'B12.3', 'group' => 'Financial', 'icon' => 'Wallet',
            'title' => 'Supplier payments', 'route' => 'finance/supplier-payments', 'available' => true,
            'description' => 'Outgoing supplier payments, allocations, and reversals.'],
        ['key' => 'B12.5', 'group' => 'Financial', 'icon' => 'FileText',
            'title' => 'Financial statements', 'route' => 'finance/statements', 'available' => true,
            'description' => 'Trial balance, income statement, balance sheet, and ledger drilldowns.'],

        // --- Oversight ---------------------------------------------------
        ['key' => 'B14.11', 'group' => 'Oversight', 'icon' => 'LayoutDashboard',
            'title' => 'Management dashboard', 'route' => 'statistics', 'available' => false,
            'description' => 'Executive KPIs — census, revenue, and utilisation at a glance.'],
        ['key' => 'A1.7', 'group' => 'Oversight', 'icon' => 'ScrollText',
            'title' => 'Audit trail', 'route' => 'audit-trail', 'available' => true,
            'description' => 'Every create, update, void, and export with actor and old/new values.'],
        ['key' => 'A1.5', 'group' => 'Oversight', 'icon' => 'Activity',
            'title' => 'Login audit', 'route' => 'login-audit', 'available' => true,
            'description' => 'Authentication events — sign-ins, failures, and lockouts.'],
        ['key' => 'B14.12', 'group' => 'Oversight', 'icon' => 'FileSearch',
            'title' => 'Audit reports', 'route' => 'reports/audit', 'available' => false,
            'description' => 'Themed audit review — staff-as-patient access, voided documents, edits.'],
    ],
];
