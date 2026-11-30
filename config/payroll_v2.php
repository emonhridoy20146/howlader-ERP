<?php

/*
| Payroll v2: company-wide monthly payroll on HR attendance v2, salary components per employee,
| employee advances, monthly employee targets, GL posting on finalize and disbursement.
| Additive module, off unless PAYROLL_V2_ENABLED=true. It never writes salary_sheets / salary_sheet_lines.
| See docs/hr/payroll-v2.md.
*/

return [
    'enabled' => (bool) env('PAYROLL_V2_ENABLED', false),

    // Per-day rate = gross / this, whatever the month length (owner rule).
    'days_per_month' => 30,

    // Small lates per deducted day (floor). Defaults to the attendance rule.
    'small_lates_per_day' => (int) env('PAYROLL_V2_SMALL_LATES_PER_DAY', 3),

    // Ledger accounts, created on first use when missing.
    'accounts' => [
        'salary_expense' => ['code' => '6110-SALARY-EXPENSE', 'name' => 'Salary expense', 'type' => 'expense'],
        'salaries_payable' => ['code' => '2160-SALARIES-PAYABLE', 'name' => 'Salaries payable', 'type' => 'liability'],
        'employee_advance' => ['code' => '1310-EMPLOYEE-ADVANCE', 'name' => 'Employee advances', 'type' => 'asset'],
    ],
];
