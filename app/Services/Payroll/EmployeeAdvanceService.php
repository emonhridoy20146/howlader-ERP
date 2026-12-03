<?php

namespace App\Services\Payroll;

use App\Models\Employee;
use App\Models\EmployeeAdvance;
use App\Models\EmployeeAdvanceChange;
use App\Models\PayrollLine;
use App\Models\PayrollRun;
use App\Models\User;
use App\Models\Wallet;
use App\Services\AuditLogger;
use App\Services\Hr\AttendanceDayService;
use Illuminate\Support\Facades\DB;

/**
 * Employee advances. Recovered only through finalized payroll lines (advance_deduction), oldest advance first.
 * Outstanding = advances − recoveries; what a month does not deduct carries to the next sheet.
 */
class EmployeeAdvanceService
{
    public function __construct(
        private readonly PayrollGlService $gl,
        private readonly AttendanceDayService $attendance,
        private readonly AuditLogger $audit,
        private readonly PayrollNotifier $notifier,
    ) {}

    /** @param array{advance_date: string, amount: float|string, wallet_id: int, planned_monthly_deduction?: float|string|null, notes?: string|null} $data */
    public function record(Employee $employee, array $data, ?User $user): EmployeeAdvance
    {
        $amount = round((float) $data['amount'], 2);
        if ($amount <= 0) {
            throw new PayrollException('VALIDATION_FAILED', 'The amount must be more than zero.');
        }
        $planned = isset($data['planned_monthly_deduction']) && $data['planned_monthly_deduction'] !== '' && $data['planned_monthly_deduction'] !== null
            ? round((float) $data['planned_monthly_deduction'], 2) : null;
        if ($planned !== null && ($planned <= 0 || $planned > $amount)) {
            throw new PayrollException('VALIDATION_FAILED', 'The planned monthly deduction must be more than zero and at most the amount.');
        }
        $wallet = Wallet::query()->findOrFail((int) $data['wallet_id']);
        $walletAccount = $this->gl->walletAccountId($wallet);
        $branchId = $this->attendance->branchIdFor($employee) ?? $this->gl->fallbackBranchId();

        return DB::transaction(function () use ($employee, $data, $user, $amount, $planned, $wallet, $walletAccount, $branchId): EmployeeAdvance {
            $advance = EmployeeAdvance::create([
                'employee_id' => $employee->id,
                'advance_date' => $data['advance_date'],
                'amount' => $amount,
                'wallet_id' => $wallet->id,
                'branch_id' => $branchId,
                'planned_monthly_deduction' => $planned,
                'notes' => $data['notes'] ?? null,
                'created_by' => $user?->id,
            ]);
            $entry = $this->gl->post($branchId, (string) $data['advance_date'],
                'Employee advance — '.$employee->displayLabel(), 'employee_advance', [
                    ['ledger_account_id' => $this->gl->account('employee_advance')->id, 'debit' => $amount, 'credit' => 0, 'line_memo' => 'Employee advance'],
                    ['ledger_account_id' => $walletAccount, 'debit' => 0, 'credit' => $amount, 'line_memo' => $wallet->name],
                ], $user?->id, EmployeeAdvance::class, $advance->id);
            $advance->update(['journal_entry_id' => $entry->id]);
            $this->audit->record('payroll.advance.created', $advance, null, $advance->only(['employee_id', 'advance_date', 'amount', 'wallet_id', 'planned_monthly_deduction']));
            $this->notifier->employee($employee->id, $branchId);

            return $advance;
        });
    }

    /**
     * Outstanding and planned deduction per employee for a month's sheet: advances dated up to the month end,
     * minus deductions on finalized payroll lines (other than $excludeRunId).
     *
     * @param  list<int>  $employeeIds
     * @return array<int, array{outstanding: float, planned: float, advanced: float, recovered: float}>
     */
    public function balances(array $employeeIds, ?string $upToDate = null, ?int $excludeRunId = null): array
    {
        if ($employeeIds === []) {
            return [];
        }
        $advances = EmployeeAdvance::query()->active()->whereIn('employee_id', $employeeIds)
            ->when($upToDate, fn ($q) => $q->where('advance_date', '<=', $upToDate))
            ->orderBy('advance_date')->orderBy('id')->get()->groupBy('employee_id');
        $recovered = PayrollLine::query()
            ->join('payroll_runs', 'payroll_runs.id', '=', 'payroll_lines.payroll_run_id')
            ->where('payroll_runs.status', PayrollRun::STATUS_FINALIZED)
            ->when($excludeRunId, fn ($q) => $q->where('payroll_runs.id', '!=', $excludeRunId))
            ->whereIn('payroll_lines.employee_id', $employeeIds)
            ->groupBy('payroll_lines.employee_id')
            ->selectRaw('payroll_lines.employee_id as employee_id, SUM(payroll_lines.advance_deduction) as total')
            ->pluck('total', 'employee_id');

        $out = [];
        foreach ($employeeIds as $id) {
            $list = $advances->get($id) ?? collect();
            $advanced = round((float) $list->sum('amount'), 2);
            $left = $rec = round((float) ($recovered[$id] ?? 0), 2);
            $planned = 0.0;
            foreach ($list as $a) {
                $remaining = (float) $a->amount;
                $use = min($left, $remaining);
                $left -= $use;
                $remaining = round($remaining - $use, 2);
                if ($remaining > 0) {
                    $planned += $a->planned_monthly_deduction !== null ? min($remaining, (float) $a->planned_monthly_deduction) : $remaining;
                }
            }
            $outstanding = max(0.0, round($advanced - $rec, 2));
            $out[$id] = ['outstanding' => $outstanding, 'planned' => min($outstanding, round($planned, 2)), 'advanced' => $advanced, 'recovered' => $rec];
        }

        return $out;
    }

    /**
     * Amount of this advance already recovered by finalized payroll lines. Recoveries are applied
     * oldest advance first (same order as balances()), so this mirrors how the sheet deducts.
     */
    public function recoveredOn(EmployeeAdvance $advance): float
    {
        $recovered = (float) PayrollLine::query()
            ->join('payroll_runs', 'payroll_runs.id', '=', 'payroll_lines.payroll_run_id')
            ->where('payroll_runs.status', PayrollRun::STATUS_FINALIZED)
            ->where('payroll_lines.employee_id', $advance->employee_id)
            ->sum('payroll_lines.advance_deduction');
        $left = round($recovered, 2);
        $list = EmployeeAdvance::query()->active()->where('employee_id', $advance->employee_id)
            ->orderBy('advance_date')->orderBy('id')->get();
        foreach ($list as $a) {
            $use = min($left, (float) $a->amount);
            if ((int) $a->id === (int) $advance->id) {
                return round($use, 2);
            }
            $left = round($left - $use, 2);
        }

        return 0.0;
    }

    private function assertChangeable(EmployeeAdvance $advance): void
    {
        if ($advance->isCancelled()) {
            throw new PayrollException('CANCELLED', 'This advance is already cancelled.', 409);
        }
        if ($this->recoveredOn($advance) > 0) {
            throw new PayrollException('LOCKED', 'This advance has already been deducted in a finalized payroll; it can no longer be edited or cancelled.', 409);
        }
    }

    /**
     * Edit an advance with a reason. Money/date/wallet changes reverse the old journal entry and post a new one.
     *
     * @param  array{advance_date: string, amount: float|string, wallet_id: int, planned_monthly_deduction?: float|string|null, notes?: string|null}  $data
     */
    public function update(EmployeeAdvance $advance, array $data, string $reason, ?User $user): EmployeeAdvance
    {
        $amount = round((float) $data['amount'], 2);
        if ($amount <= 0) {
            throw new PayrollException('VALIDATION_FAILED', 'The amount must be more than zero.');
        }
        $planned = isset($data['planned_monthly_deduction']) && $data['planned_monthly_deduction'] !== '' && $data['planned_monthly_deduction'] !== null
            ? round((float) $data['planned_monthly_deduction'], 2) : null;
        if ($planned !== null && ($planned <= 0 || $planned > $amount)) {
            throw new PayrollException('VALIDATION_FAILED', 'The planned monthly deduction must be more than zero and at most the amount.');
        }
        $wallet = Wallet::query()->findOrFail((int) $data['wallet_id']);

        return DB::transaction(function () use ($advance, $data, $reason, $user, $amount, $planned, $wallet): EmployeeAdvance {
            $advance = EmployeeAdvance::query()->lockForUpdate()->findOrFail($advance->id);
            $this->assertChangeable($advance);
            $before = $this->snapshot($advance);
            $moneyChanged = round((float) $advance->amount, 2) !== $amount
                || (int) $advance->wallet_id !== (int) $wallet->id
                || $advance->advance_date->toDateString() !== (string) $data['advance_date'];

            $advance->fill([
                'advance_date' => $data['advance_date'],
                'amount' => $amount,
                'wallet_id' => $wallet->id,
                'planned_monthly_deduction' => $planned,
                'notes' => $data['notes'] ?? null,
                'updated_by' => $user?->id,
            ]);
            $after = $this->snapshot($advance);
            if ($before === $after) {
                throw new PayrollException('NO_CHANGE', 'Nothing was changed.');
            }

            if ($moneyChanged) {
                $this->reverseJournal($advance, $before, $user, 'Employee advance edited');
                $employee = $advance->employee()->firstOrFail();
                $entry = $this->gl->post((int) $advance->branch_id ?: $this->gl->fallbackBranchId(), (string) $data['advance_date'],
                    'Employee advance (edited) — '.$employee->displayLabel(), 'employee_advance', [
                        ['ledger_account_id' => $this->gl->account('employee_advance')->id, 'debit' => $amount, 'credit' => 0, 'line_memo' => 'Employee advance'],
                        ['ledger_account_id' => $this->gl->walletAccountId($wallet), 'debit' => 0, 'credit' => $amount, 'line_memo' => $wallet->name],
                    ], $user?->id, EmployeeAdvance::class, $advance->id);
                $advance->journal_entry_id = $entry->id;
            }
            $advance->save();
            $this->logChange($advance, 'updated', $before, $after, $reason, $user);
            $this->audit->record('payroll.advance.updated', $advance, $before, $after + ['reason' => $reason]);
            $this->notifier->employee((int) $advance->employee_id, $advance->branch_id ? (int) $advance->branch_id : null);

            return $advance;
        });
    }

    /** Cancel (soft delete) an advance with a reason; reverses its journal entry. The row is kept for audit. */
    public function cancel(EmployeeAdvance $advance, string $reason, ?User $user): EmployeeAdvance
    {
        return DB::transaction(function () use ($advance, $reason, $user): EmployeeAdvance {
            $advance = EmployeeAdvance::query()->lockForUpdate()->findOrFail($advance->id);
            $this->assertChangeable($advance);
            $before = $this->snapshot($advance);
            $this->reverseJournal($advance, $before, $user, 'Employee advance cancelled');
            $advance->fill(['cancelled_at' => now(), 'cancelled_by' => $user?->id, 'cancel_reason' => $reason, 'updated_by' => $user?->id])->save();
            $after = $this->snapshot($advance);
            $this->logChange($advance, 'cancelled', $before, $after, $reason, $user);
            $this->audit->record('payroll.advance.cancelled', $advance, $before, $after + ['reason' => $reason]);
            $this->notifier->employee((int) $advance->employee_id, $advance->branch_id ? (int) $advance->branch_id : null);

            return $advance;
        });
    }

    /** @param array<string, mixed> $before */
    private function reverseJournal(EmployeeAdvance $advance, array $before, ?User $user, string $why): void
    {
        $oldWallet = Wallet::query()->find((int) $before['wallet_id']);
        if (! $oldWallet || $advance->journal_entry_id === null) {
            return;
        }
        $amount = (float) $before['amount'];
        $this->gl->post((int) $advance->branch_id ?: $this->gl->fallbackBranchId(), $this->attendance->today(),
            $why.' — reversal of advance #'.$advance->id, 'employee_advance_reversal', [
                ['ledger_account_id' => $this->gl->walletAccountId($oldWallet), 'debit' => $amount, 'credit' => 0, 'line_memo' => $oldWallet->name],
                ['ledger_account_id' => $this->gl->account('employee_advance')->id, 'debit' => 0, 'credit' => $amount, 'line_memo' => 'Employee advance reversal'],
            ], $user?->id, EmployeeAdvance::class, $advance->id);
    }

    /** @return array<string, mixed> */
    private function snapshot(EmployeeAdvance $a): array
    {
        return [
            'advance_date' => $a->advance_date instanceof \DateTimeInterface ? $a->advance_date->format('Y-m-d') : (string) $a->advance_date,
            'amount' => number_format((float) $a->amount, 2, '.', ''),
            'wallet_id' => (int) $a->wallet_id,
            'planned_monthly_deduction' => $a->planned_monthly_deduction !== null ? number_format((float) $a->planned_monthly_deduction, 2, '.', '') : null,
            'notes' => $a->notes,
            'cancelled' => $a->cancelled_at !== null,
        ];
    }

    /** @param array<string, mixed> $before @param array<string, mixed> $after */
    private function logChange(EmployeeAdvance $advance, string $action, array $before, array $after, string $reason, ?User $user): void
    {
        EmployeeAdvanceChange::query()->create([
            'employee_advance_id' => $advance->id,
            'action' => $action,
            'before' => $before,
            'after' => $after,
            'reason' => $reason,
            'changed_by' => $user?->id,
            'changed_by_name' => $user?->name,
            'created_at' => now(),
        ]);
    }

    /** @return array<string, mixed> */
    public function present(EmployeeAdvance $a): array
    {
        return [
            'id' => (int) $a->id,
            'employee_id' => (int) $a->employee_id,
            'date' => $a->advance_date->toDateString(),
            'amount' => number_format((float) $a->amount, 2, '.', ''),
            'planned_monthly_deduction' => $a->planned_monthly_deduction !== null ? number_format((float) $a->planned_monthly_deduction, 2, '.', '') : null,
            'wallet_id' => (int) $a->wallet_id,
            'notes' => $a->notes,
            'created_at' => $a->created_at?->toIso8601String(),
            'cancelled' => $a->cancelled_at !== null,
            'cancelled_at' => $a->cancelled_at?->toIso8601String(),
            'cancel_reason' => $a->cancel_reason,
        ];
    }
}
