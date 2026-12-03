<?php

namespace App\Http\Controllers;

use App\Exports\PayrollSheetExport;
use App\Models\Employee;
use App\Models\EmployeeAdvance;
use App\Models\EmployeeMonthlyTarget;
use App\Models\EmployeeSalaryStructure;
use App\Models\HrEmployeeRule;
use App\Models\PayrollLine;
use App\Models\PayrollRun;
use App\Models\User;
use App\Models\Wallet;
use App\Services\Hr\AttendanceDayService;
use App\Services\Hr\HrSettingsService;
use App\Services\Payroll\EmployeeAdvanceService;
use App\Services\Payroll\EmployeeTargetService;
use App\Services\Payroll\PayrollException;
use App\Services\Payroll\PayrollService;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\Response;

/**
 * ERP screens for payroll v2 (404 unless PAYROLL_V2_ENABLED=true): monthly company-wide sheet, line edits with a
 * reason, finalize, disbursement, salary components, advances and employee targets. See docs/hr/payroll-v2.md.
 */
class PayrollV2Controller extends Controller
{
    public function __construct(
        private readonly PayrollService $payroll,
        private readonly EmployeeAdvanceService $advances,
        private readonly EmployeeTargetService $targets,
        private readonly AttendanceDayService $attendance,
    ) {}

    public function index(Request $request): View
    {
        $this->need($request, 'payroll.view');

        return view('hr.payroll-v2.index', [
            'runs' => PayrollRun::query()->orderByDesc('period_year')->orderByDesc('period_month')->paginate(24),
            'canEdit' => $this->can($request, 'payroll.edit'),
            'defaultMonth' => CarbonImmutable::parse($this->attendance->today())->subMonthNoOverflow()->format('Y-m'),
        ]);
    }

    public function generate(Request $request): RedirectResponse
    {
        $user = $this->need($request, 'payroll.edit');
        $data = $request->validate(['month' => ['required', 'date_format:Y-m']]);
        [$y, $m] = EmployeeTargetService::parseMonth($data['month']);
        $run = $this->payroll->generate($y, $m, $user);

        return redirect()->route('hr.payroll.show', $run)->with('status', $run->isDraft() ? 'Payroll calculated.' : 'This month is already finalized.');
    }

    public function show(Request $request, PayrollRun $run): View
    {
        $this->need($request, 'payroll.view');
        $lines = $run->lines()->with('employee.locations')->get();

        return view('hr.payroll-v2.show', [
            'run' => $run,
            'lines' => $lines,
            'wallets' => Wallet::query()->where('is_active', true)->orderBy('name')->get(),
            'canEdit' => $this->can($request, 'payroll.edit') && $run->isDraft(),
            'canFinalize' => $this->can($request, 'payroll.finalize') && $run->isDraft(),
            'canDisburse' => $this->can($request, 'payroll.disburse') && ! $run->isDraft(),
            'pending' => (int) $lines->sum('pending_days'),
        ]);
    }

    /** Print / PDF / Excel of the selected employees (ids[]; none = everyone). */
    public function export(Request $request, PayrollRun $run): Response|View
    {
        $this->need($request, 'payroll.view');
        $ids = array_filter(array_map('intval', (array) $request->input('ids', [])));
        $lines = $run->lines()->with('employee')->when($ids !== [], fn ($q) => $q->whereIn('employee_id', $ids))->get();
        $title = 'Payroll '.$run->periodLabel();
        $format = (string) $request->input('format', 'print');

        if ($format === 'xlsx') {
            return Excel::download(new PayrollSheetExport($lines, $title), 'payroll-'.$run->monthKey().'.xlsx');
        }
        $data = ['run' => $run, 'lines' => $lines, 'title' => $title, 'forPdf' => $format === 'pdf'];
        if ($format === 'pdf') {
            return Pdf::loadView('hr.payroll-v2.print', $data)->setPaper('a4', 'landscape')->download('payroll-'.$run->monthKey().'.pdf');
        }

        return view('hr.payroll-v2.print', $data);
    }

    public function editLine(Request $request, PayrollLine $line): View
    {
        $this->need($request, 'payroll.view');
        $line->load(['employee', 'run', 'edits.user', 'disbursements.wallet']);

        return view('hr.payroll-v2.line', [
            'line' => $line,
            'run' => $line->run,
            'editable' => PayrollService::EDITABLE,
            'canEdit' => $this->can($request, 'payroll.edit') && $line->run->isDraft(),
        ]);
    }

    public function updateLine(Request $request, PayrollLine $line): RedirectResponse
    {
        $user = $this->need($request, 'payroll.edit');
        $rules = ['reason' => ['required', 'string', 'max:500']];
        foreach (PayrollService::EDITABLE as $f) {
            $rules["values.$f"] = ['nullable', 'numeric', 'min:0'];
        }
        $data = $request->validate($rules);
        // Only fields the form marked as changed (or cleared with "auto").
        $values = [];
        foreach ((array) $request->input('changed', []) as $f) {
            if (in_array($f, PayrollService::EDITABLE, true)) {
                $values[$f] = $data['values'][$f] ?? null;
            }
        }
        if ($values === []) {
            return back()->withErrors(['values' => 'Nothing was changed.']);
        }
        try {
            $this->payroll->editLine($line, $values, $data['reason'], $user);
        } catch (PayrollException $e) {
            return back()->withInput()->withErrors(['values' => $e->getMessage()]);
        }

        return redirect()->route('hr.payroll.lines.edit', $line)->with('status', 'Line updated.');
    }

    public function finalize(Request $request, PayrollRun $run): RedirectResponse
    {
        $user = $this->need($request, 'payroll.finalize');
        try {
            $this->payroll->finalize($run, $user, $request->boolean('allow_pending'));
        } catch (PayrollException $e) {
            return back()->withErrors(['finalize' => $e->getMessage()]);
        }

        return back()->with('status', 'Payroll finalized: journal posted and attendance locked.');
    }

    public function disburse(Request $request, PayrollRun $run): RedirectResponse
    {
        $user = $this->need($request, 'payroll.disburse');
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer'],
            'wallet_id' => ['required', 'integer', 'exists:wallets,id'],
            'paid_on' => ['required', 'date'],
            'amount' => ['nullable', 'numeric', 'min:0.01'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);
        $lines = $run->lines()->whereIn('employee_id', $data['ids'])->get()->filter(fn ($l) => $l->unpaid() > 0);
        if ($lines->isEmpty()) {
            return back()->withErrors(['disburse' => 'Nothing left to pay for the selected employees.']);
        }
        if (isset($data['amount']) && $lines->count() > 1) {
            return back()->withErrors(['disburse' => 'A part amount can be paid to one employee at a time.']);
        }
        $wallet = Wallet::query()->findOrFail($data['wallet_id']);
        try {
            DB::transaction(function () use ($lines, $wallet, $data, $user): void {
                foreach ($lines as $line) {
                    $this->payroll->disburse($line, $wallet, CarbonImmutable::parse($data['paid_on'])->toDateString(),
                        isset($data['amount']) ? (float) $data['amount'] : null, $user, $data['notes'] ?? null);
                }
            });
        } catch (PayrollException $e) {
            return back()->withErrors(['disburse' => $e->getMessage()]);
        }

        return back()->with('status', 'Salary paid to '.$lines->count().' employee(s).');
    }

    // ---------------------------------------------------------------- salary components

    public function structures(Request $request): View
    {
        $this->need($request, 'payroll.view');
        $employees = Employee::query()->where('is_active', true)->orderBy('employee_code')->get();
        $structures = EmployeeSalaryStructure::query()->get()->keyBy('employee_id');
        $rules = HrEmployeeRule::query()->get()->keyBy('employee_id');

        return view('hr.payroll-v2.structures', [
            'employees' => $employees,
            'components' => $employees->mapWithKeys(fn ($e) => [$e->id => $this->payroll->componentsFor($e, null, $structures->get($e->id))]),
            'hasStructure' => $structures,
            'rates' => $employees->mapWithKeys(fn ($e) => [$e->id => $this->attendance->offDayDutyRate($e, $rules)]),
            'canEdit' => $this->can($request, 'payroll.edit'),
        ]);
    }

    public function updateStructure(Request $request, Employee $employee): RedirectResponse
    {
        $user = $this->need($request, 'payroll.edit');
        $rules = ['off_day_rate' => ['nullable', 'numeric', 'min:0'], 'notes' => ['nullable', 'string', 'max:255']];
        foreach (array_keys(EmployeeSalaryStructure::COMPONENTS) as $c) {
            $rules[$c] = ['required', 'numeric', 'min:0'];
        }
        $data = $request->validate($rules);
        $this->payroll->saveStructure($employee, $data, $user);
        $rate = $data['off_day_rate'] ?? null;
        $current = $this->attendance->offDayDutyRate($employee);
        if ($rate !== null && round((float) $rate, 2) !== round($current, 2)) {
            app(HrSettingsService::class)->setOffDayDutyRate($employee->id, (float) $rate, $user);
        }

        return back()->with('status', 'Salary saved for '.$employee->displayLabel().'.');
    }

    // ---------------------------------------------------------------- advances

    public function advancesIndex(Request $request): View
    {
        $this->need($request, 'payroll.view');
        $list = EmployeeAdvance::query()->with(['employee', 'wallet', 'creator', 'canceller', 'history'])->orderByDesc('advance_date')->orderByDesc('id')->paginate(50);
        $employees = Employee::query()->where('is_active', true)->orderBy('employee_code')->get();
        $withAdvances = EmployeeAdvance::query()->active()->distinct()->pluck('employee_id')->map(fn ($i) => (int) $i)->all();

        return view('hr.payroll-v2.advances', [
            'advances' => $list,
            'employees' => $employees,
            'balances' => $this->advances->balances($withAdvances),
            'names' => Employee::query()->whereIn('id', $withAdvances)->get()->keyBy('id'),
            'wallets' => Wallet::query()->where('is_active', true)->orderBy('name')->get(),
            'canEdit' => $this->can($request, 'payroll.advances'),
            'canManage' => $this->can($request, 'payroll.advances.manage'),
            'wallets_by_id' => Wallet::query()->get(['id', 'name'])->keyBy('id'),
            'today' => $this->attendance->today(),
        ]);
    }

    public function storeAdvance(Request $request): RedirectResponse
    {
        $user = $this->need($request, 'payroll.advances');
        $data = $request->validate([
            'employee_id' => ['required', 'integer', 'exists:employees,id'],
            'advance_date' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'wallet_id' => ['required', 'integer', 'exists:wallets,id'],
            'planned_monthly_deduction' => ['nullable', 'numeric', 'min:0.01'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);
        $data['advance_date'] = CarbonImmutable::parse($data['advance_date'])->toDateString();
        try {
            $this->advances->record(Employee::query()->findOrFail($data['employee_id']), $data, $user);
        } catch (PayrollException $e) {
            return back()->withInput()->withErrors(['amount' => $e->getMessage()]);
        }

        return back()->with('status', 'Advance recorded.');
    }

    public function updateAdvance(Request $request, EmployeeAdvance $advance): RedirectResponse
    {
        $user = $this->need($request, 'payroll.advances.manage');
        $data = $request->validate([
            'advance_date' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'wallet_id' => ['required', 'integer', 'exists:wallets,id'],
            'planned_monthly_deduction' => ['nullable', 'numeric', 'min:0.01'],
            'notes' => ['nullable', 'string', 'max:255'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);
        $data['advance_date'] = CarbonImmutable::parse($data['advance_date'])->toDateString();
        try {
            $this->advances->update($advance, $data, $data['reason'], $user);
        } catch (PayrollException $e) {
            return back()->withInput()->withErrors(['advance' => $e->getMessage()]);
        }

        return redirect()->route('hr.payroll.advances')->with('status', 'Advance #'.$advance->id.' updated.');
    }

    public function cancelAdvance(Request $request, EmployeeAdvance $advance): RedirectResponse
    {
        $user = $this->need($request, 'payroll.advances.manage');
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);
        try {
            $this->advances->cancel($advance, $data['reason'], $user);
        } catch (PayrollException $e) {
            return back()->withErrors(['advance' => $e->getMessage()]);
        }

        return redirect()->route('hr.payroll.advances')->with('status', 'Advance #'.$advance->id.' cancelled.');
    }

    // ---------------------------------------------------------------- targets

    public function targetsIndex(Request $request): View
    {
        $this->need($request, 'payroll.view');
        $month = (string) $request->input('month', CarbonImmutable::parse($this->attendance->today())->format('Y-m'));
        try {
            [$y, $m] = EmployeeTargetService::parseMonth($month);
        } catch (PayrollException) {
            abort(422, 'month must be YYYY-MM');
        }
        $employees = Employee::query()->where('is_active', true)->orderBy('employee_code')->get();

        return view('hr.payroll-v2.targets', [
            'month' => $month,
            'employees' => $employees,
            'targets' => EmployeeMonthlyTarget::query()->where('period_year', $y)->where('period_month', $m)->get()->keyBy('employee_id'),
            'performance' => $this->targets->performance($month, null),
            'canEdit' => $this->can($request, 'payroll.targets'),
        ]);
    }

    public function updateTargets(Request $request): RedirectResponse
    {
        $user = $this->need($request, 'payroll.targets');
        $data = $request->validate([
            'month' => ['required', 'date_format:Y-m'],
            'targets' => ['required', 'array'],
            'targets.*.sales_target' => ['nullable', 'numeric', 'min:0'],
            'targets.*.collection_target' => ['nullable', 'numeric', 'min:0'],
        ]);
        [$y, $m] = EmployeeTargetService::parseMonth($data['month']);
        $existing = EmployeeMonthlyTarget::query()->where('period_year', $y)->where('period_month', $m)->get()->keyBy('employee_id');
        $saved = 0;
        DB::transaction(function () use ($data, $existing, $user, &$saved): void {
            foreach ($data['targets'] as $employeeId => $t) {
                $old = $existing->get((int) $employeeId);
                $norm = fn ($v) => ($v === null || $v === '') ? null : round((float) $v, 2);
                $same = $norm($t['sales_target'] ?? null) === ($old?->sales_target !== null ? round((float) $old->sales_target, 2) : null)
                    && $norm($t['collection_target'] ?? null) === ($old?->collection_target !== null ? round((float) $old->collection_target, 2) : null);
                if ($same) {
                    continue;
                }
                $employee = Employee::query()->find((int) $employeeId);
                if ($employee) {
                    $this->targets->set($employee, $data['month'], $t, $user);
                    $saved++;
                }
            }
        });

        return redirect()->route('hr.payroll.targets', ['month' => $data['month']])->with('status', "Targets saved ({$saved} changed).");
    }

    // ---------------------------------------------------------------- helpers

    private function can(Request $request, string $permission): bool
    {
        $user = $request->user();

        return $user instanceof User && $user->hasPermission($permission);
    }

    private function need(Request $request, string $permission): User
    {
        if (! $this->can($request, $permission)) {
            abort(403);
        }

        return $request->user();
    }
}
