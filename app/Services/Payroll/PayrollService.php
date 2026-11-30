<?php

namespace App\Services\Payroll;

use App\Models\Employee;
use App\Models\EmployeeSalaryStructure;
use App\Models\PayrollDisbursement;
use App\Models\PayrollLine;
use App\Models\PayrollLineEdit;
use App\Models\PayrollRun;
use App\Models\User;
use App\Models\Wallet;
use App\Services\AuditLogger;
use App\Services\Hr\AttendanceDayService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Payroll v2: one company-wide sheet per month, computed from salary components, HR attendance v2
 * month summaries, employee advances and targets. Owner rules (2026-11-30):
 *
 * - gross = basic + house rent + medical + transport + mobile + other; per-day rate = gross / 30 (any month length)
 * - deductions = (absent days + 0.5 × half days + floor(small lates / 3) + days not employed) × per-day
 * - additions = off-day duties × off-day rate + performance bonus (manual) + overtime bonus (manual)
 * - advance deduction: default = planned (or outstanding), at most outstanding; the rest carries over
 * - net = gross − deductions + additions − advance deduction, never negative (deductions are capped)
 *
 * Manual changes are kept in the line's `overrides` (re-applied on recalculation) and in payroll_line_edits.
 * Finalize posts the GL and locks the month's attendance. Old salary_sheets are never touched.
 */
class PayrollService
{
    /** Line values an admin may set by hand (with a reason). */
    public const EDITABLE = [
        'basic_salary', 'house_rent_allowance', 'medical_allowance', 'transport_allowance', 'mobile_allowance', 'other_allowance',
        'not_employed_days', 'absent_days', 'half_days', 'small_late_deduction_days', 'off_day_duties', 'off_day_rate',
        'performance_bonus', 'overtime_bonus', 'advance_deduction',
    ];

    public function __construct(
        private readonly AttendanceDayService $attendance,
        private readonly EmployeeAdvanceService $advances,
        private readonly EmployeeTargetService $targets,
        private readonly PayrollGlService $gl,
        private readonly AuditLogger $audit,
        private readonly PayrollNotifier $notifier,
    ) {}

    public static function enabled(): bool
    {
        return (bool) config('payroll_v2.enabled', false);
    }

    // ---------------------------------------------------------------- salary structure

    /**
     * The employee's components: their structure row, else their pay scale on $onDate (mobile 0), else zeros.
     *
     * @return array<string, float>
     */
    public function componentsFor(Employee $employee, ?string $onDate = null, ?EmployeeSalaryStructure $structure = null): array
    {
        $structure ??= EmployeeSalaryStructure::query()->where('employee_id', $employee->id)->first();
        $out = [];
        if ($structure) {
            foreach (array_keys(EmployeeSalaryStructure::COMPONENTS) as $c) {
                $out[$c] = round((float) $structure->{$c}, 2);
            }

            return $out;
        }
        $scale = $employee->currentPayScaleAssignment($onDate)?->payScale;
        foreach (array_keys(EmployeeSalaryStructure::COMPONENTS) as $c) {
            $out[$c] = $c === 'mobile_allowance' ? 0.0 : round((float) ($scale?->{$c} ?? 0), 2);
        }

        return $out;
    }

    /** @param array<string, mixed> $data */
    public function saveStructure(Employee $employee, array $data, ?User $user): EmployeeSalaryStructure
    {
        $values = [];
        foreach (array_keys(EmployeeSalaryStructure::COMPONENTS) as $c) {
            $v = round((float) ($data[$c] ?? 0), 2);
            if ($v < 0) {
                throw new PayrollException('VALIDATION_FAILED', 'Salary components cannot be negative.');
            }
            $values[$c] = $v;
        }
        $before = EmployeeSalaryStructure::query()->where('employee_id', $employee->id)->first()?->only(array_keys(EmployeeSalaryStructure::COMPONENTS));
        $row = EmployeeSalaryStructure::query()->updateOrCreate(['employee_id' => $employee->id],
            $values + ['notes' => $data['notes'] ?? null, 'updated_by' => $user?->id]);
        $this->audit->record('payroll.salary_structure.saved', $row, $before, $values);

        return $row;
    }

    // ---------------------------------------------------------------- generate / recalculate

    /** Employees on the month's sheet: employed for at least one day of the month and active or leaving in it. */
    public function employeesFor(int $year, int $month): EloquentCollection
    {
        $start = CarbonImmutable::create($year, $month, 1)->toDateString();
        $end = CarbonImmutable::create($year, $month, 1)->endOfMonth()->toDateString();

        return Employee::query()
            ->with('locations')
            ->where(fn ($q) => $q->whereNull('joining_date')->orWhere('joining_date', '<=', $end))
            ->where(fn ($q) => $q->whereNull('termination_date')->orWhere('termination_date', '>=', $start))
            ->where(function ($q) use ($start, $end): void {
                $q->where(fn ($a) => $a->where('is_active', true)->where('employment_status', 'active'))
                    ->orWhereBetween('termination_date', [$start, $end]);
            })
            ->orderBy('employee_code')
            ->get();
    }

    /** Creates the month's draft (or recalculates it). A finalized run is returned unchanged. */
    public function generate(int $year, int $month, ?User $user): PayrollRun
    {
        if ($month < 1 || $month > 12 || $year < 2000 || $year > 2100) {
            throw new PayrollException('VALIDATION_FAILED', 'Invalid month.');
        }

        $run = DB::transaction(function () use ($year, $month, $user): PayrollRun {
            $run = PayrollRun::query()->firstOrCreate(
                ['period_year' => $year, 'period_month' => $month],
                ['status' => PayrollRun::STATUS_DRAFT],
            );
            $run = PayrollRun::query()->whereKey($run->id)->lockForUpdate()->firstOrFail();
            if (! $run->isDraft()) {
                return $run;
            }

            $employees = $this->employeesFor($year, $month);
            $month0 = CarbonImmutable::create($year, $month, 1);
            $monthKey = $month0->format('Y-m');
            $summaries = $this->attendance->monthSummaries($employees, $monthKey);
            $ids = $employees->pluck('id')->map(fn ($i) => (int) $i)->all();
            $balances = $this->advances->balances($ids, $month0->endOfMonth()->toDateString(), $run->id);
            $performance = $this->targets->performance($monthKey, null);
            $structures = EmployeeSalaryStructure::query()->whereIn('employee_id', $ids)->get()->keyBy('employee_id');
            $existing = $run->lines()->get()->keyBy('employee_id');

            // Employees no longer on the sheet (draft only).
            PayrollLine::query()->where('payroll_run_id', $run->id)->whereNotIn('employee_id', $ids ?: [0])->delete();

            foreach ($employees as $employee) {
                $line = $existing->get($employee->id) ?? new PayrollLine(['payroll_run_id' => $run->id, 'employee_id' => $employee->id]);
                $base = $this->baseValues($employee, $month0, $summaries[$employee->id] ?? [], $balances[$employee->id] ?? null,
                    $performance[$employee->id] ?? null, $structures->get($employee->id));
                $line->fill($base);
                $this->applyAndCompute($line);
                $line->save();
            }

            $run->fill(['generated_by' => $user?->id, 'generated_at' => now()]);
            $this->refreshTotals($run);

            return $run;
        });

        foreach ($run->lines()->get(['employee_id', 'branch_id']) as $l) {
            $this->notifier->employee((int) $l->employee_id, $l->branch_id ? (int) $l->branch_id : null);
        }

        return $run->fresh();
    }

    /**
     * Computed (not manual) values for a line.
     *
     * @param  array<string, mixed>  $summary
     * @param  array<string, float>|null  $balance
     * @param  array<string, mixed>|null  $perf
     * @return array<string, mixed>
     */
    private function baseValues(Employee $employee, CarbonImmutable $month0, array $summary, ?array $balance, ?array $perf, ?EmployeeSalaryStructure $structure): array
    {
        $daysInMonth = $month0->daysInMonth;
        $employedDays = (int) ($summary['days'] ?? $daysInMonth);
        $perLate = max(1, (int) config('payroll_v2.small_lates_per_day', 3));
        $smallLates = (int) ($summary['small_lates'] ?? 0);
        $normalMin = (int) ($summary['overtime_normal_min'] ?? 0);
        $offMin = (int) ($summary['overtime_off_day_min'] ?? 0);
        $otDays = (int) ($summary['overtime_days'] ?? 0);

        return $this->componentsFor($employee, $month0->endOfMonth()->toDateString(), $structure) + [
            'branch_id' => $this->attendance->branchIdFor($employee),
            'days_in_month' => $daysInMonth,
            'not_employed_days' => max(0, $daysInMonth - $employedDays),
            'absent_days' => (float) ($summary['absent_days'] ?? 0),
            'half_days' => (float) ($summary['half_days'] ?? 0),
            'small_lates' => $smallLates,
            'small_late_deduction_days' => (float) intdiv($smallLates, $perLate),
            'holidays' => (int) ($summary['holidays'] ?? 0),
            'weekly_offs' => (int) ($summary['weekly_offs'] ?? 0),
            'pending_days' => (int) ($summary['pending_days'] ?? 0),
            'off_day_duties' => (float) ($summary['off_day_duties'] ?? 0),
            'off_day_rate' => (float) ($summary['off_day_duty_rate'] ?? $this->attendance->offDayDutyRate($employee)),
            'performance_bonus' => 0,
            'overtime_bonus' => 0,
            'advance_outstanding' => $balance['outstanding'] ?? 0,
            'advance_planned' => $balance['planned'] ?? 0,
            'advance_deduction' => null,
            'stats' => [
                'present_days' => (int) ($summary['present_days'] ?? 0),
                'big_lates' => (int) ($summary['big_lates'] ?? 0),
                'manual_half_days' => (int) ($summary['manual_half_days'] ?? 0),
                'overtime_days' => $otDays,
                'overtime_normal_min' => $normalMin,
                'overtime_off_day_min' => $offMin,
                'overtime_hours' => round(($normalMin + $offMin) / 60, 2),
                'overtime_avg_min_per_day' => $otDays > 0 ? (int) round(($normalMin + $offMin) / $otDays) : 0,
                'sales_target' => $perf['sales_target'] ?? null,
                'collection_target' => $perf['collection_target'] ?? null,
                'sales' => $perf['sales'] ?? '0.00',
                'collections' => $perf['collections'] ?? '0.00',
                'sales_achievement_pct' => $perf['sales_achievement_pct'] ?? null,
                'collection_achievement_pct' => $perf['collection_achievement_pct'] ?? null,
                'branches' => $perf['branches'] ?? [],
            ],
        ];
    }

    /** Applies manual overrides and computes money. $line holds base values. */
    private function applyAndCompute(PayrollLine $line): void
    {
        $overrides = (array) ($line->overrides ?? []);
        foreach ($overrides as $field => $value) {
            if (in_array($field, self::EDITABLE, true)) {
                $line->{$field} = $value;
            }
        }
        $r = fn ($v) => round((float) $v, 2);

        $gross = $r(array_sum(array_map(fn ($c) => (float) $line->{$c}, array_keys(EmployeeSalaryStructure::COMPONENTS))));
        $perDayExact = $gross / max(1, (int) config('payroll_v2.days_per_month', 30));
        $line->gross_salary = $gross;
        $line->per_day_rate = $r($perDayExact);
        $line->absent_deduction = $r((float) $line->absent_days * $perDayExact);
        $line->half_day_deduction = $r((float) $line->half_days * 0.5 * $perDayExact);
        $line->late_deduction = $r((float) $line->small_late_deduction_days * $perDayExact);
        $line->not_employed_deduction = $r((float) $line->not_employed_days * $perDayExact);
        $deductions = $r((float) $line->absent_deduction + (float) $line->half_day_deduction + (float) $line->late_deduction + (float) $line->not_employed_deduction);
        $line->deductions_total = $deductions;

        $line->off_day_pay = $r((float) $line->off_day_duties * (float) $line->off_day_rate);
        $additions = $r((float) $line->off_day_pay + (float) $line->performance_bonus + (float) $line->overtime_bonus);
        $line->additions_total = $additions;

        $earnings = $r($gross + $additions);
        $applied = min($deductions, $earnings);
        $line->deductions_applied = $r($applied);
        $line->deductions_capped = $deductions > $earnings + 0.001;
        $available = $r($earnings - $applied);

        $outstanding = $r($line->advance_outstanding);
        $requested = array_key_exists('advance_deduction', $overrides) ? $r($overrides['advance_deduction']) : $r($line->advance_planned);
        $advance = max(0.0, min($requested, $outstanding, $available));
        $line->advance_deduction = $r($advance);
        $line->net_salary = $r(max(0.0, $available - $advance));
    }

    private function refreshTotals(PayrollRun $run): void
    {
        $lines = PayrollLine::query()->where('payroll_run_id', $run->id);
        $run->fill([
            'total_gross' => round((float) (clone $lines)->sum('gross_salary'), 2),
            'total_deductions' => round((float) (clone $lines)->sum('deductions_applied'), 2),
            'total_additions' => round((float) (clone $lines)->sum('additions_total'), 2),
            'total_advance_deduction' => round((float) (clone $lines)->sum('advance_deduction'), 2),
            'total_net' => round((float) (clone $lines)->sum('net_salary'), 2),
        ])->save();
    }

    // ---------------------------------------------------------------- manual edits

    /**
     * Sets line values by hand (draft only). $values: field => number, or null to go back to the computed value.
     *
     * @param  array<string, float|int|string|null>  $values
     */
    public function editLine(PayrollLine $line, array $values, string $reason, ?User $user, ?string $actorName = null): PayrollLine
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new PayrollException('VALIDATION_FAILED', 'A reason is required.');
        }
        foreach ($values as $field => $v) {
            if (! in_array($field, self::EDITABLE, true)) {
                throw new PayrollException('VALIDATION_FAILED', "{$field} cannot be edited.");
            }
            if ($v !== null && $v !== '' && (! is_numeric($v) || (float) $v < 0)) {
                throw new PayrollException('VALIDATION_FAILED', "{$field} must be a number ≥ 0.");
            }
        }

        $line = DB::transaction(function () use ($line, $values, $reason, $user, $actorName): PayrollLine {
            $run = PayrollRun::query()->whereKey($line->payroll_run_id)->lockForUpdate()->firstOrFail();
            if (! $run->isDraft()) {
                throw new PayrollException('LOCKED', 'This payroll is finalized.', 409);
            }
            $line = PayrollLine::query()->whereKey($line->id)->lockForUpdate()->firstOrFail();
            if (array_key_exists('advance_deduction', $values) && $values['advance_deduction'] !== null && $values['advance_deduction'] !== ''
                && round((float) $values['advance_deduction'], 2) > round((float) $line->advance_outstanding, 2)) {
                throw new PayrollException('VALIDATION_FAILED', 'The advance deduction cannot be more than the outstanding advance.');
            }

            $overrides = (array) ($line->overrides ?? []);
            $before = $line->only(array_merge(array_keys($values), ['net_salary']));
            $changed = [];
            foreach ($values as $field => $v) {
                $old = array_key_exists($field, $overrides) ? $overrides[$field] : (string) $line->{$field};
                if ($v === null || $v === '') {
                    if (! array_key_exists($field, $overrides)) {
                        continue;
                    }
                    unset($overrides[$field]);
                    $new = null;
                } else {
                    $new = round((float) $v, in_array($field, PayrollLine::DAYS, true) ? 1 : 2);
                    if (array_key_exists($field, $overrides) && (float) $overrides[$field] === $new) {
                        continue;
                    }
                    if (! array_key_exists($field, $overrides) && round((float) $line->{$field}, 2) === round($new, 2) && $field !== 'advance_deduction') {
                        continue;
                    }
                    $overrides[$field] = $new;
                }
                $changed[] = ['field' => $field, 'old' => $old === null ? null : (string) $old, 'new' => $new === null ? 'auto' : (string) $new];
            }
            if ($changed === []) {
                return $line;
            }

            $line->overrides = $overrides === [] ? null : $overrides;
            // Restore computed values for fields that went back to auto, then recompute.
            $this->recomputeLine($line, $run);
            $line->save();
            foreach ($changed as $c) {
                PayrollLineEdit::create(['payroll_line_id' => $line->id, 'field' => $c['field'], 'old_value' => $c['old'],
                    'new_value' => $c['new'], 'reason' => $reason, 'user_id' => $user?->id, 'actor_name' => $actorName, 'created_at' => now()]);
            }
            $this->audit->record('payroll.line.edited', $line, $before, $line->only(array_merge(array_keys($values), ['net_salary'])) + ['_reason' => $reason]);
            $this->refreshTotals($run);

            return $line;
        });
        $this->notifier->employee((int) $line->employee_id, $line->branch_id ? (int) $line->branch_id : null);

        return $line->fresh();
    }

    /** Rebuilds a line's computed base for its employee and month, then applies overrides. */
    private function recomputeLine(PayrollLine $line, PayrollRun $run): void
    {
        $employee = Employee::query()->with('locations')->findOrFail($line->employee_id);
        $month0 = CarbonImmutable::create($run->period_year, $run->period_month, 1);
        $summary = $this->attendance->monthSummary($employee, $month0->format('Y-m'));
        $balance = $this->advances->balances([(int) $employee->id], $month0->endOfMonth()->toDateString(), $run->id)[$employee->id] ?? null;
        $overrides = $line->overrides;
        $stats = $line->stats;
        $line->fill($this->baseValues($employee, $month0, $summary, $balance, null, null));
        $line->stats = array_merge((array) $stats, array_intersect_key((array) $line->stats, array_flip(['present_days', 'big_lates',
            'manual_half_days', 'overtime_days', 'overtime_normal_min', 'overtime_off_day_min', 'overtime_hours', 'overtime_avg_min_per_day'])));
        $line->overrides = $overrides;
        $this->applyAndCompute($line);
    }

    // ---------------------------------------------------------------- finalize / disburse

    public function finalize(PayrollRun $run, User $user, bool $allowPending = false): PayrollRun
    {
        $run = DB::transaction(function () use ($run, $user, $allowPending): PayrollRun {
            $run = PayrollRun::query()->whereKey($run->id)->lockForUpdate()->firstOrFail();
            if (! $run->isDraft()) {
                throw new PayrollException('ALREADY_FINALIZED', 'This payroll is already finalized.', 409);
            }
            $lines = $run->lines()->with('employee')->get();
            if ($lines->isEmpty()) {
                throw new PayrollException('EMPTY', 'The payroll has no lines.');
            }
            if (! $allowPending && $lines->sum('pending_days') > 0) {
                throw new PayrollException('PENDING_DAYS', 'Some attendance days are still pending (the month is not over). Confirm to finalize anyway.');
            }

            $expense = $this->gl->account('salary_expense')->id;
            $payable = $this->gl->account('salaries_payable')->id;
            $advance = $this->gl->account('employee_advance')->id;
            $fallback = null;
            $date = CarbonImmutable::create($run->period_year, $run->period_month, 1)->endOfMonth()->toDateString();

            /** @var Collection<int, Collection<int, PayrollLine>> $byBranch */
            $byBranch = $lines->groupBy(fn (PayrollLine $l) => $l->branch_id ?? ($fallback ??= $this->gl->fallbackBranchId()));
            foreach ($byBranch as $branchId => $group) {
                $earned = round((float) $group->sum(fn ($l) => (float) $l->gross_salary + (float) $l->additions_total - (float) $l->deductions_applied), 2);
                $net = round((float) $group->sum('net_salary'), 2);
                $recovered = round((float) $group->sum('advance_deduction'), 2);
                if ($earned <= 0) {
                    continue;
                }
                $this->gl->post((int) $branchId, $date, 'Payroll '.$run->periodLabel(), 'payroll_v2', [
                    ['ledger_account_id' => $expense, 'debit' => $earned, 'credit' => 0, 'line_memo' => 'Salary expense'],
                    ['ledger_account_id' => $payable, 'debit' => 0, 'credit' => $net, 'line_memo' => 'Salaries payable'],
                    ['ledger_account_id' => $advance, 'debit' => 0, 'credit' => $recovered, 'line_memo' => 'Advance recovery'],
                ], $user->id, PayrollRun::class, $run->id);
            }

            $run->update(['status' => PayrollRun::STATUS_FINALIZED, 'finalized_by' => $user->id, 'finalized_at' => now()]);
            $this->audit->record('payroll.finalized', $run, null, ['month' => $run->monthKey(), 'total_net' => (string) $run->total_net]);

            return $run;
        });

        // Freeze the month's attendance days (locked_at) now that the payroll is final.
        $employees = Employee::query()->whereIn('id', $run->lines()->pluck('employee_id'))->get();
        $start = CarbonImmutable::create($run->period_year, $run->period_month, 1);
        $last = min($start->endOfMonth()->toDateString(), $this->attendance->today());
        if ($employees->isNotEmpty() && $last >= $start->toDateString()) {
            $this->attendance->days($employees, $start->toDateString(), $last);
        }
        foreach ($run->lines()->get(['employee_id', 'branch_id']) as $l) {
            $this->notifier->employee((int) $l->employee_id, $l->branch_id ? (int) $l->branch_id : null);
        }

        return $run->fresh();
    }

    /**
     * Pays salary from a wallet. $amount null = what is still unpaid on the line.
     */
    public function disburse(PayrollLine $line, Wallet $wallet, string $paidOn, ?float $amount, ?User $user, ?string $notes = null): PayrollDisbursement
    {
        $walletAccount = $this->gl->walletAccountId($wallet);

        $d = DB::transaction(function () use ($line, $wallet, $walletAccount, $paidOn, $amount, $user, $notes): PayrollDisbursement {
            $line = PayrollLine::query()->whereKey($line->id)->lockForUpdate()->firstOrFail();
            $run = PayrollRun::query()->findOrFail($line->payroll_run_id);
            if ($run->isDraft()) {
                throw new PayrollException('NOT_FINALIZED', 'Finalize the payroll before paying salaries.', 409);
            }
            $unpaid = $line->unpaid();
            $amount = round($amount ?? $unpaid, 2);
            if ($amount <= 0 || $amount > $unpaid + 0.001) {
                throw new PayrollException('VALIDATION_FAILED', 'The amount must be more than zero and at most the unpaid salary ('.number_format($unpaid, 2).').');
            }
            $employee = Employee::query()->findOrFail($line->employee_id);
            $branchId = $line->branch_id ?? $this->gl->fallbackBranchId();
            $d = PayrollDisbursement::create(['payroll_line_id' => $line->id, 'employee_id' => $line->employee_id, 'amount' => $amount,
                'wallet_id' => $wallet->id, 'paid_on' => $paidOn, 'notes' => $notes, 'created_by' => $user?->id]);
            $entry = $this->gl->post((int) $branchId, $paidOn, 'Salary '.$run->periodLabel().' — '.$employee->displayLabel(), 'payroll_disbursement', [
                ['ledger_account_id' => $this->gl->account('salaries_payable')->id, 'debit' => $amount, 'credit' => 0, 'line_memo' => 'Salaries payable'],
                ['ledger_account_id' => $walletAccount, 'debit' => 0, 'credit' => $amount, 'line_memo' => $wallet->name],
            ], $user?->id, PayrollDisbursement::class, $d->id);
            $d->update(['journal_entry_id' => $entry->id]);
            $line->update(['paid_amount' => round((float) $line->paid_amount + $amount, 2)]);
            $this->audit->record('payroll.disbursed', $d, null, ['line_id' => $line->id, 'amount' => $amount, 'wallet_id' => $wallet->id]);

            return $d;
        });
        $this->notifier->employee((int) $line->employee_id, $line->branch_id ? (int) $line->branch_id : null);

        return $d;
    }

    // ---------------------------------------------------------------- presenting

    /** @return array<string, mixed> */
    public function presentLine(PayrollLine $l, PayrollRun $run): array
    {
        $m = fn ($v) => number_format((float) $v, 2, '.', '');
        $e = $l->employee;
        $out = [
            'id' => (int) $l->id,
            'month' => $run->monthKey(),
            'status' => $run->status,
            'finalized_at' => $run->finalized_at?->toIso8601String(),
            'employee_id' => (int) $l->employee_id,
            'employee_code' => $e?->employee_code,
            'name' => $e?->fullName(),
            'branch_id' => $l->branch_id ? (int) $l->branch_id : null,
            'components' => [],
            'gross' => $m($l->gross_salary),
            'per_day_rate' => $m($l->per_day_rate),
            'attendance' => [
                'days_in_month' => (int) $l->days_in_month,
                'not_employed_days' => (float) $l->not_employed_days,
                'absent_days' => (float) $l->absent_days,
                'half_days' => (float) $l->half_days,
                'small_lates' => (int) $l->small_lates,
                'small_late_deduction_days' => (float) $l->small_late_deduction_days,
                'holidays' => (int) $l->holidays,
                'weekly_offs' => (int) $l->weekly_offs,
                'off_day_duties' => (float) $l->off_day_duties,
                'pending_days' => (int) $l->pending_days,
            ],
            'deductions' => [
                'absent' => $m($l->absent_deduction),
                'half_day' => $m($l->half_day_deduction),
                'late' => $m($l->late_deduction),
                'not_employed' => $m($l->not_employed_deduction),
                'total' => $m($l->deductions_total),
                'applied' => $m($l->deductions_applied),
                'capped' => (bool) $l->deductions_capped,
            ],
            'additions' => [
                'off_day_rate' => $m($l->off_day_rate),
                'off_day_pay' => $m($l->off_day_pay),
                'performance_bonus' => $m($l->performance_bonus),
                'overtime_bonus' => $m($l->overtime_bonus),
                'total' => $m($l->additions_total),
            ],
            'advance' => [
                'outstanding' => $m($l->advance_outstanding),
                'planned' => $m($l->advance_planned),
                'deduction' => $m($l->advance_deduction),
                'carried_forward' => $m(max(0, (float) $l->advance_outstanding - (float) $l->advance_deduction)),
            ],
            'net' => $m($l->net_salary),
            'paid' => $m($l->paid_amount),
            'unpaid' => $m($l->unpaid()),
            'stats' => $l->stats ?? (object) [],
            'manual' => array_keys((array) ($l->overrides ?? [])),
            'updated_at' => $l->updated_at?->toIso8601String(),
        ];
        foreach (array_keys(EmployeeSalaryStructure::COMPONENTS) as $c) {
            $out['components'][$c] = $m($l->{$c});
        }

        return $out;
    }
}
