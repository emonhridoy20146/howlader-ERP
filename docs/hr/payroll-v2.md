# Payroll v2

Added 2026-11-30. One company-wide salary sheet per month, built on HR attendance v2 (`docs/field-api/README.md`,
"HR attendance (v2)") and payment attribution (`docs/hr/payment-attribution.md`). **Off by default**
(`PAYROLL_V2_ENABLED=false`): every page and endpoint answers 404 and the menu does not show it.

Nothing existing is rewritten: `salary_sheets` / `salary_sheet_lines`, pay scales, employees and posted journals are
never changed. The old **Salary sheets** screen keeps working as before. Payroll v2 only adds tables, and journal entries
of its own when a month is finalized, an advance is given or a salary is paid.

## Owner rules (2026-11-30)

| Topic | Rule |
|---|---|
| Components | Per employee, editable: basic, house rent, medical, transport, **mobile** (new), other. Gross = sum. Employees with no saved components use their pay scale (mobile 0) until saved. |
| Per-day rate | **Gross ÷ 30**, whatever the month length. |
| Absent | Absent days × per-day. A working day with no check-in is absent (no leave balances). |
| Half day | Half days (big late, or a manual half day) × 0.5 × per-day. |
| Small lates | floor(small lates ÷ 3) × per-day (`PAYROLL_V2_SMALL_LATES_PER_DAY`, default 3). |
| Holidays | Issued by admin: paid. |
| Weekly off | Neither paid extra nor deducted. |
| Mid-month join / leave | Days before joining or after leaving × per-day are deducted. |
| Off-day duty | Off-day duties × the employee's off-day rate (default 300, editable per employee). |
| Performance / overtime bonus | Manual amounts per line. The sheet shows the month's target achievement, sales, collections, overtime days/hours/average beside them. |
| Advance | Recorded with date, amount, wallet (DR Employee advances / CR wallet) and an optional planned monthly deduction. The sheet shows the outstanding advance and deducts the planned amount (or everything outstanding without a plan), never more than outstanding; the admin can change it. What is not deducted carries to the next month. |
| Net | Gross − deductions + additions − advance deduction, **never negative**: deductions are capped at gross + additions (the line says "capped" and shows the uncapped total), then the advance deduction is limited to what is left. |

Late penalties come from `AttendanceDayService::monthSummary` (the same numbers the field app and attendance pages show).
Days still `pending` (the month is not over) are not deducted; the sheet warns, and finalizing needs a tick.

## Screens (HR menu, when on)

- **Payroll (v2)** `/hr/payroll`: list of months; *Calculate* a month (creates the draft or recalculates it).
- **Sheet** `/hr/payroll/{id}`: every employee, components → deductions → additions → advance → net, plus month stats.
  Filter box and checkboxes: *Print*, *PDF*, *Excel* export only the ticked employees (none ticked = everyone).
  *Recalculate* (draft), *Finalize*, and *Pay selected* (after finalizing).
- **Line** `/hr/payroll/lines/{id}`: all figures, edit form (tick the values you change, a reason is required; an empty
  ticked value goes back to the calculated one), history of every change and the payments made.
- **Salary components** `/hr/payroll/salary-structures`: the six components and the off-day rate per employee.
- **Employee advances** `/hr/payroll/advances`: give an advance; outstanding per employee. With `payroll.advances.manage`
  an advance can be **edited** or **cancelled** (soft delete: the row stays, marked cancelled) — both need a reason.
  A change to amount / date / wallet posts a reversal (source `employee_advance_reversal`) and a new entry; a cancel posts
  the reversal only. Every change is kept in `employee_advance_changes` (who, when, before → after, reason) and shown under
  the advance. Refused once any part of the advance was recovered on a finalized payroll (recoveries are matched to
  advances oldest first). Cancelled advances are left out of balances, sheets and the field API `/advances` list.
- **Employee targets** `/hr/payroll/targets?month=YYYY-MM`: one sales and/or collection target per employee and month
  (single total across branches) with achievement and the per-branch breakdown. Branch targets are separate and unchanged.

Recalculating a draft refreshes attendance, advances and targets but keeps every manual value (stored in the line's
`overrides`). A finalized month cannot be recalculated or edited.

## Finalize and pay (GL)

Finalize (per branch of the employee, the lowest-id branch they belong to; employees without a branch go to the
lowest-id branch), dated the last day of the month, source `payroll_v2`:

| Account | Debit | Credit |
|---|---|---|
| `6110-SALARY-EXPENSE` Salary expense | gross − deductions + additions | |
| `2160-SALARIES-PAYABLE` Salaries payable | | net |
| `1310-EMPLOYEE-ADVANCE` Employee advances | | advance deducted |

Finalizing also **locks that month's attendance** (HR v2 `attendance_days.locked_at`; corrections answer 409 `LOCKED`),
exactly as a finalized old salary sheet does.

Pay (one employee or the ticked ones, from one wallet; a part amount for one employee), source `payroll_disbursement`:
DR `2160-SALARIES-PAYABLE` / CR the wallet's ledger account. Payments cannot exceed what is unpaid on the line.

Advance (source `employee_advance`): DR `1310-EMPLOYEE-ADVANCE` / CR the wallet's ledger account.

The three accounts are created on first use if they do not exist (codes in `config/payroll_v2.php`).

## Permissions

| Slug | Allows |
|---|---|
| `payroll.view` | See the sheets, components, advances and targets |
| `payroll.edit` | Calculate / recalculate, edit line values (with reason), save salary components and off-day rates |
| `payroll.finalize` | Finalize a month (posts the GL, locks attendance) |
| `payroll.disburse` | Pay salaries |
| `payroll.advances` | Give advances |
| `payroll.advances.manage` | Edit / cancel advances (with reason) |
| `payroll.targets` | Set employee targets |

Admins have all of them. Field API: reads need the field token; `PUT /employee-targets` needs `field-api.hr-write`.

## Field API

See `docs/field-api/README.md`, "Payroll v2": `GET /payroll/{year}/{month}/lines`, `GET /advances`,
`GET|PUT /employee-targets`, `GET /employee-performance`, webhook `payroll.changed`.

## Audit

Every line change is a `payroll_line_edits` row (field, old → new, reason, user) and an `audit_logs` row
(`payroll.line.edited`). Salary components, targets, advances, finalize and payments are also written to `audit_logs`
(`payroll.salary_structure.saved`, `payroll.target.saved`, `payroll.advance.created`, `payroll.finalized`, `payroll.disbursed`).

## Tables (one migration, new tables only)

`database/migrations/2026_11_30_200001_create_payroll_v2_tables.php`: `employee_salary_structures`, `employee_advances`,
`employee_monthly_targets`, `payroll_runs`, `payroll_lines`, `payroll_line_edits`, `payroll_disbursements`.
`down()` drops only these (journal entries already posted stay; reverse them by hand if ever needed).

## Turn it on (production)

1. Back up the database, deploy, run `php artisan migrate` (creates only the tables above; nothing is backfilled).
2. Run the usual permission sync (`php artisan permissions:sync` or the role editor's sync) so the six `payroll.*`
   permissions exist; give them to the HR / accounts roles that need them.
3. HR attendance v2 should be on and its shifts, weekly offs and holidays set (payroll reads its month summaries).
4. `.env`: `PAYROLL_V2_ENABLED=true`, then `php artisan config:cache && php artisan route:cache`.
5. Enter salary components (**Salary components**) and off-day rates, record open advances, set targets.
6. Calculate the month, review, edit with reasons, finalize, pay.

To switch off, set it back to `false` and cache the config: pages and endpoints answer 404; the tables and posted
journals stay. A finalized payroll month stays locked for attendance while the tables exist.

## Files

New: `config/payroll_v2.php`, `app/Services/Payroll/{PayrollService, EmployeeAdvanceService, EmployeeTargetService,
PayrollGlService, PayrollNotifier, PayrollException}.php`, `app/Models/{EmployeeSalaryStructure, EmployeeAdvance,
EmployeeMonthlyTarget, PayrollRun, PayrollLine, PayrollLineEdit, PayrollDisbursement}.php`,
`app/Http/Controllers/PayrollV2Controller.php`, `app/Http/Controllers/Api/Field/FieldPayrollController.php`,
`app/Http/Middleware/EnsurePayrollV2Enabled.php`, `app/Exports/PayrollSheetExport.php`, `resources/views/hr/payroll-v2/*`,
tests `tests/Feature/PayrollV2ServiceTest.php`, `tests/Feature/PayrollV2PagesTest.php`,
`tests/Feature/FieldApi/FieldPayrollApiTest.php`, `tests/Support/SeedsPayrollScenario.php`.

Small additions to existing files: routes (`routes/web.php`, `routes/field-api.php`), six permissions in
`config/permissions.php`, four menu items in `app/Support/Navigation.php` (only while on), the `payroll.changed`
webhook type (`FieldWebhookEvent`, `FieldWebhookRecorder`), the attendance lock also honouring a finalized payroll run
(`AttendanceDayService::isMonthLocked` / `lockedMonths`), and `.env.example`.

## Tests

```bash
php artisan test tests/Feature/PayrollV2ServiceTest.php tests/Feature/PayrollV2PagesTest.php tests/Feature/FieldApi/FieldPayrollApiTest.php
```
