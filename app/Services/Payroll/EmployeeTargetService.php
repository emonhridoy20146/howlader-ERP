<?php

namespace App\Services\Payroll;

use App\Models\Employee;
use App\Models\EmployeeMonthlyTarget;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\FieldApi\FieldPerformanceReport;
use App\Services\Hr\AttendanceDayService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Monthly employee targets (one sales and/or collection amount per employee and month, across all branches)
 * and their achievement from FieldPerformanceReport (sales credited to the invoice referrer, collections to the
 * collecting employee). Branch targets are separate and unchanged.
 */
class EmployeeTargetService
{
    public function __construct(
        private readonly FieldPerformanceReport $report,
        private readonly AuditLogger $audit,
        private readonly PayrollNotifier $notifier,
        private readonly AttendanceDayService $attendance,
    ) {}

    /** @return array{0: int, 1: int} */
    public static function parseMonth(string $month): array
    {
        if (! preg_match('/^(\d{4})-(\d{2})$/', $month, $m) || (int) $m[2] < 1 || (int) $m[2] > 12) {
            throw new PayrollException('VALIDATION_FAILED', 'month must be YYYY-MM.');
        }

        return [(int) $m[1], (int) $m[2]];
    }

    /** @param array{sales_target?: float|string|null, collection_target?: float|string|null, notes?: string|null} $data */
    public function set(Employee $employee, string $month, array $data, ?User $user): ?EmployeeMonthlyTarget
    {
        [$y, $m] = self::parseMonth($month);
        $norm = fn ($v) => ($v === null || $v === '') ? null : round((float) $v, 2);
        $sales = $norm($data['sales_target'] ?? null);
        $collection = $norm($data['collection_target'] ?? null);
        if (($sales !== null && $sales < 0) || ($collection !== null && $collection < 0)) {
            throw new PayrollException('VALIDATION_FAILED', 'Targets cannot be negative.');
        }

        return DB::transaction(function () use ($employee, $y, $m, $sales, $collection, $data, $user): ?EmployeeMonthlyTarget {
            $existing = EmployeeMonthlyTarget::query()->where('employee_id', $employee->id)
                ->where('period_year', $y)->where('period_month', $m)->first();
            $before = $existing?->only(['sales_target', 'collection_target']);
            if ($sales === null && $collection === null) {
                $existing?->delete();
                $target = null;
            } else {
                $target = EmployeeMonthlyTarget::query()->updateOrCreate(
                    ['employee_id' => $employee->id, 'period_year' => $y, 'period_month' => $m],
                    ['sales_target' => $sales, 'collection_target' => $collection, 'notes' => $data['notes'] ?? $existing?->notes, 'updated_by' => $user?->id],
                );
            }
            $this->audit->record('payroll.target.saved', $target ?? 'App\\Models\\EmployeeMonthlyTarget', $before,
                ['employee_id' => $employee->id, 'month' => sprintf('%04d-%02d', $y, $m), 'sales_target' => $sales, 'collection_target' => $collection],
                $target?->id ?? $existing?->id);
            $this->notifier->employee($employee->id, $this->attendance->branchIdFor($employee));

            return $target;
        });
    }

    /**
     * Target, achievement and per-branch breakdown per employee for a month.
     *
     * @param  list<int>|null  $employeeIds  null = every employee with a target or any figure
     * @return array<int, array<string, mixed>>
     */
    public function performance(string $month, ?array $employeeIds = null): array
    {
        [$y, $m] = self::parseMonth($month);
        $start = CarbonImmutable::create($y, $m, 1);
        $single = $employeeIds !== null && count($employeeIds) === 1 ? $employeeIds[0] : null;
        $data = $this->report->build($start->toDateString(), $start->endOfMonth()->toDateString(), null, $single);

        $per = [];
        foreach ($data['branches'] as $b) {
            foreach ($b['employees'] as $e) {
                $id = (int) $e['employee_id'];
                $per[$id]['branches'][] = [
                    'branch_id' => (int) $b['branch_id'],
                    'branch_name' => $b['branch_name'],
                    'sales' => $e['sales']['amount'],
                    'sales_count' => (int) $e['sales']['count'],
                    'collections' => $e['collections']['amount'],
                ];
                $per[$id]['sales'] = ($per[$id]['sales'] ?? 0) + (float) $e['sales']['amount'];
                $per[$id]['collections'] = ($per[$id]['collections'] ?? 0) + (float) $e['collections']['amount'];
            }
        }

        $targets = EmployeeMonthlyTarget::query()->where('period_year', $y)->where('period_month', $m)
            ->when($employeeIds !== null, fn ($q) => $q->whereIn('employee_id', $employeeIds))
            ->get()->keyBy('employee_id');
        $ids = $employeeIds ?? array_values(array_unique(array_merge(array_keys($per), $targets->keys()->map(fn ($k) => (int) $k)->all())));
        sort($ids);

        $money = fn (?float $v) => $v === null ? null : number_format($v, 2, '.', '');
        $pct = fn (float $done, ?float $target) => ($target !== null && $target > 0) ? round($done / $target * 100, 1) : null;
        $out = [];
        foreach ($ids as $id) {
            $t = $targets->get($id);
            $sales = round((float) ($per[$id]['sales'] ?? 0), 2);
            $coll = round((float) ($per[$id]['collections'] ?? 0), 2);
            $st = $t?->sales_target !== null ? (float) $t->sales_target : null;
            $ct = $t?->collection_target !== null ? (float) $t->collection_target : null;
            $out[$id] = [
                'employee_id' => (int) $id,
                'month' => $start->format('Y-m'),
                'sales_target' => $money($st),
                'collection_target' => $money($ct),
                'sales' => $money($sales),
                'collections' => $money($coll),
                'sales_achievement_pct' => $pct($sales, $st),
                'collection_achievement_pct' => $pct($coll, $ct),
                'branches' => $per[$id]['branches'] ?? [],
            ];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function present(EmployeeMonthlyTarget $t): array
    {
        return [
            'employee_id' => (int) $t->employee_id,
            'month' => $t->monthKey(),
            'sales_target' => $t->sales_target !== null ? number_format((float) $t->sales_target, 2, '.', '') : null,
            'collection_target' => $t->collection_target !== null ? number_format((float) $t->collection_target, 2, '.', '') : null,
            'notes' => $t->notes,
            'updated_at' => $t->updated_at?->toIso8601String(),
        ];
    }
}
