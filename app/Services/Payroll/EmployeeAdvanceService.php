<?php

namespace App\Services\Payroll;

use App\Models\Employee;
use App\Models\EmployeeAdvance;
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
        $advances = EmployeeAdvance::query()->whereIn('employee_id', $employeeIds)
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
        ];
    }
}
