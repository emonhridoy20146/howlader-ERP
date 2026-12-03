<?php

namespace App\Http\Controllers\Api\Field;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\EmployeeAdvance;
use App\Models\EmployeeMonthlyTarget;
use App\Models\PayrollRun;
use App\Models\User;
use App\Services\FieldApi\FieldApiError;
use App\Services\Payroll\EmployeeAdvanceService;
use App\Services\Payroll\EmployeeTargetService;
use App\Services\Payroll\PayrollException;
use App\Services\Payroll\PayrollService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Payroll v2 over the field API (/api/field/v1). Off (404) unless PAYROLL_V2_ENABLED=true.
 * Reads need only the field token; PUT /employee-targets also needs `field-api.hr-write`.
 * See docs/field-api/README.md ("Payroll v2") and docs/hr/payroll-v2.md.
 */
class FieldPayrollController extends Controller
{
    public function __construct(
        private readonly PayrollService $payroll,
        private readonly EmployeeAdvanceService $advances,
        private readonly EmployeeTargetService $targets,
    ) {}

    /** GET /payroll/{year}/{month}/lines?employee_id= : the month's lines (payslips). */
    public function lines(Request $request, int $year, int $month): JsonResponse
    {
        try {
            $employeeId = $this->optionalId($request, 'employee_id');
            $run = PayrollRun::query()->where('period_year', $year)->where('period_month', $month)->first();
            if (! $run) {
                return (new FieldApiError('NOT_FOUND', 'No payroll for this month.', 404))->toResponse();
            }
            $lines = $run->lines()->with('employee')
                ->when($employeeId, fn ($q) => $q->where('employee_id', $employeeId))->get();

            return response()->json([
                'data' => $lines->map(fn ($l) => $this->payroll->presentLine($l, $run))->values(),
                'meta' => [
                    'month' => $run->monthKey(),
                    'status' => $run->status,
                    'finalized_at' => $run->finalized_at?->toIso8601String(),
                    'totals' => [
                        'gross' => (string) $run->total_gross, 'deductions' => (string) $run->total_deductions,
                        'additions' => (string) $run->total_additions, 'advance_deduction' => (string) $run->total_advance_deduction,
                        'net' => (string) $run->total_net,
                    ],
                ],
            ]);
        } catch (FieldApiError $e) {
            return $e->toResponse();
        }
    }

    /** GET /advances?employee_id= : advances with the current outstanding balance per employee. */
    public function advances(Request $request): JsonResponse
    {
        try {
            $employeeId = $this->optionalId($request, 'employee_id');
            $list = EmployeeAdvance::query()->active()->when($employeeId, fn ($q) => $q->where('employee_id', $employeeId))
                ->orderBy('employee_id')->orderBy('advance_date')->orderBy('id')->get();
            $ids = $employeeId ? [$employeeId] : $list->pluck('employee_id')->unique()->map(fn ($i) => (int) $i)->values()->all();
            $balances = $this->advances->balances($ids);
            $m = fn ($v) => number_format((float) $v, 2, '.', '');

            return response()->json([
                'data' => $list->map(fn ($a) => $this->advances->present($a))->values(),
                'balances' => collect($balances)->map(fn ($b, $id) => ['employee_id' => (int) $id, 'advanced' => $m($b['advanced']),
                    'recovered' => $m($b['recovered']), 'outstanding' => $m($b['outstanding']), 'planned_next_deduction' => $m($b['planned'])])->values(),
            ]);
        } catch (FieldApiError $e) {
            return $e->toResponse();
        }
    }

    /** GET /employee-targets?month=YYYY-MM&employee_id= */
    public function targets(Request $request): JsonResponse
    {
        try {
            [$y, $m] = $this->month($request);
            $employeeId = $this->optionalId($request, 'employee_id');
            $rows = EmployeeMonthlyTarget::query()->where('period_year', $y)->where('period_month', $m)
                ->when($employeeId, fn ($q) => $q->where('employee_id', $employeeId))->orderBy('employee_id')->get();

            return response()->json(['data' => $rows->map(fn ($t) => $this->targets->present($t))->values()]);
        } catch (FieldApiError $e) {
            return $e->toResponse();
        }
    }

    /** PUT /employee-targets {items:[{employee_id, month, sales_target?, collection_target?, notes?}]} (both null = remove). */
    public function updateTargets(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User || ! $user->hasPermission(FieldHrAttendanceController::WRITE_PERMISSION)) {
            return (new FieldApiError('FORBIDDEN', 'Integration user lacks '.FieldHrAttendanceController::WRITE_PERMISSION.'.', 403))->toResponse();
        }
        $v = Validator::make($request->all(), [
            'items' => ['required', 'array', 'min:1', 'max:500'],
            'items.*.employee_id' => ['required', 'integer', 'exists:employees,id'],
            'items.*.month' => ['required', 'date_format:Y-m'],
            'items.*.sales_target' => ['nullable', 'numeric', 'min:0'],
            'items.*.collection_target' => ['nullable', 'numeric', 'min:0'],
            'items.*.notes' => ['nullable', 'string', 'max:255'],
        ]);
        if ($v->fails()) {
            return (new FieldApiError('VALIDATION_FAILED', 'The request is not valid.', 422, $v->errors()->toArray()))->toResponse();
        }

        try {
            $out = DB::transaction(fn () => collect($v->validated()['items'])->map(function (array $i) use ($user) {
                $employee = Employee::query()->findOrFail($i['employee_id']);
                $t = $this->targets->set($employee, $i['month'], $i, $user);

                return $t ? $this->targets->present($t) : ['employee_id' => (int) $employee->id, 'month' => $i['month'], 'removed' => true];
            })->values());
        } catch (PayrollException $e) {
            return (new FieldApiError($e->errorCode, $e->getMessage(), $e->status))->toResponse();
        }

        return response()->json(['data' => $out]);
    }

    /** GET /employee-performance?month=YYYY-MM&employee_id= : target vs achievement, per-branch breakdown. */
    public function performance(Request $request): JsonResponse
    {
        try {
            [$y, $m] = $this->month($request);
            $employeeId = $this->optionalId($request, 'employee_id');
            $data = $this->targets->performance(sprintf('%04d-%02d', $y, $m), $employeeId ? [$employeeId] : null);

            return response()->json(['data' => array_values($data)]);
        } catch (FieldApiError $e) {
            return $e->toResponse();
        }
    }

    /** @return array{0: int, 1: int} */
    private function month(Request $request): array
    {
        try {
            return EmployeeTargetService::parseMonth((string) $request->query('month', now()->format('Y-m')));
        } catch (PayrollException $e) {
            throw new FieldApiError('VALIDATION_FAILED', $e->getMessage(), 422, ['month' => [$e->getMessage()]]);
        }
    }

    private function optionalId(Request $request, string $key): ?int
    {
        $v = $request->query($key);
        if ($v === null || $v === '') {
            return null;
        }
        if (! ctype_digit((string) $v) || (int) $v < 1) {
            throw new FieldApiError('VALIDATION_FAILED', "{$key} must be a positive integer.", 422, [$key => ['Must be a positive integer.']]);
        }

        return (int) $v;
    }
}
