<?php

namespace Tests\Feature;

use App\Models\AttendanceDay;
use App\Models\AttendanceEvent;
use App\Models\EmployeeAdvance;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\LedgerAccount;
use App\Models\PayrollLine;
use App\Models\PayrollLineEdit;
use App\Models\PayrollRun;
use App\Models\SalarySheet;
use App\Models\User;
use App\Services\Hr\AttendanceDayService;
use App\Services\Hr\HrAttendanceException;
use App\Services\Payroll\EmployeeAdvanceService;
use App\Services\Payroll\PayrollException;
use App\Services\Payroll\PayrollService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\SeedsPayrollScenario;
use Tests\TestCase;

class PayrollV2ServiceTest extends TestCase
{
    use RefreshDatabase;
    use SeedsPayrollScenario;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPayrollScenario();
        $this->admin = User::factory()->create(['role' => 'admin']);
    }

    private function svc(): PayrollService
    {
        return app(PayrollService::class);
    }

    private function line(PayrollRun $run, int $employeeId): PayrollLine
    {
        return PayrollLine::query()->where('payroll_run_id', $run->id)->where('employee_id', $employeeId)->sole();
    }

    private function balance(string $code): float
    {
        $id = LedgerAccount::query()->where('code', $code)->value('id');

        return round((float) JournalLine::query()->where('ledger_account_id', $id)->sum('debit') - (float) JournalLine::query()->where('ledger_account_id', $id)->sum('credit'), 2);
    }

    public function test_line_follows_the_owner_rules(): void
    {
        $run = $this->svc()->generate(2026, 11, $this->admin);
        $l = $this->line($run, $this->emp->id);

        $this->assertSame('18000.00', (string) $l->gross_salary);
        $this->assertSame('600.00', (string) $l->per_day_rate, 'gross / 30 for every month length');
        $this->assertSame(2.0, (float) $l->absent_days);
        $this->assertSame(1.0, (float) $l->half_days);
        $this->assertSame(4, $l->small_lates);
        $this->assertSame(1.0, (float) $l->small_late_deduction_days);
        $this->assertSame(1, $l->holidays, 'admin holiday is paid, not absent');
        $this->assertSame(0.0, (float) $l->not_employed_days);
        $this->assertSame('1200.00', (string) $l->absent_deduction);
        $this->assertSame('300.00', (string) $l->half_day_deduction);
        $this->assertSame('600.00', (string) $l->late_deduction);
        $this->assertSame('2100.00', (string) $l->deductions_applied);
        $this->assertSame(1.0, (float) $l->off_day_duties);
        $this->assertSame('300.00', (string) $l->off_day_pay, 'default off-day rate 300');
        $this->assertSame('16200.00', (string) $l->net_salary);
        $this->assertSame(0, $l->stats['overtime_days'] ?? null);
    }

    public function test_mid_month_joiner_loses_the_days_before_joining(): void
    {
        $run = $this->svc()->generate(2026, 11, $this->admin);
        $l = $this->line($run, $this->joiner->id);

        $this->assertSame('300.00', (string) $l->per_day_rate);
        $this->assertSame(15.0, (float) $l->not_employed_days);
        $this->assertSame('4500.00', (string) $l->not_employed_deduction);
        $this->assertSame(0.0, (float) $l->absent_days);
        $this->assertSame('4500.00', (string) $l->net_salary);
    }

    public function test_advance_is_deducted_as_planned_and_the_rest_carries_over(): void
    {
        $advance = app(EmployeeAdvanceService::class)->record($this->emp, ['advance_date' => '2026-11-10', 'amount' => 3000,
            'wallet_id' => $this->wallet->id, 'planned_monthly_deduction' => 1000], $this->admin);
        $this->assertNotNull($advance->journal_entry_id);
        $this->assertSame(3000.0, $this->balance('1310-EMPLOYEE-ADVANCE'));
        $this->assertSame(-3000.0, $this->balance('1010-CASH-PAYROLL'));

        $run = $this->svc()->generate(2026, 11, $this->admin);
        $l = $this->line($run, $this->emp->id);
        $this->assertSame('3000.00', (string) $l->advance_outstanding);
        $this->assertSame('1000.00', (string) $l->advance_deduction);
        $this->assertSame('15200.00', (string) $l->net_salary);

        // Deducting more than outstanding is refused; less is kept as a manual value.
        try {
            $this->svc()->editLine($l, ['advance_deduction' => 5000], 'too much', $this->admin);
            $this->fail('expected refusal');
        } catch (PayrollException $e) {
            $this->assertSame('VALIDATION_FAILED', $e->errorCode);
        }
        $l = $this->svc()->editLine($l, ['advance_deduction' => 500], 'staff asked', $this->admin);
        $this->assertSame('500.00', (string) $l->advance_deduction);
        $this->assertSame('15700.00', (string) $l->net_salary);

        $this->svc()->finalize($run, $this->admin);
        // December: 2 500 outstanding, planned 1 000.
        $this->travelTo(now()->addMonth());
        $dec = $this->svc()->generate(2026, 12, $this->admin);
        $d = $this->line($dec, $this->emp->id);
        $this->assertSame('2500.00', (string) $d->advance_outstanding);
        $this->assertSame('1000.00', (string) $d->advance_planned);
    }

    public function test_deductions_are_capped_so_net_is_never_negative(): void
    {
        $run = $this->svc()->generate(2026, 11, $this->admin);
        $l = $this->svc()->editLine($this->line($run, $this->joiner->id), ['absent_days' => 40], 'test cap', $this->admin);

        $this->assertTrue($l->deductions_capped);
        $this->assertSame('9000.00', (string) $l->deductions_applied);
        $this->assertSame('0.00', (string) $l->net_salary);
    }

    public function test_edits_need_a_reason_are_audited_and_survive_recalculation(): void
    {
        $run = $this->svc()->generate(2026, 11, $this->admin);
        $l = $this->line($run, $this->emp->id);
        try {
            $this->svc()->editLine($l, ['performance_bonus' => 1000], '  ', $this->admin);
            $this->fail('reason required');
        } catch (PayrollException) {
        }

        $this->svc()->editLine($l, ['performance_bonus' => 1000, 'overtime_bonus' => 250, 'absent_days' => 1], 'approved by owner', $this->admin);
        $this->assertSame(3, PayrollLineEdit::query()->count());
        $this->assertSame('approved by owner', PayrollLineEdit::query()->where('field', 'absent_days')->value('reason'));

        $run = $this->svc()->generate(2026, 11, $this->admin);
        $l = $this->line($run, $this->emp->id);
        $this->assertSame(1.0, (float) $l->absent_days, 'manual value kept on recalculation');
        $this->assertSame('1000.00', (string) $l->performance_bonus);
        // 18000 - (600 + 300 + 600) + (300 + 1000 + 250)
        $this->assertSame('18050.00', (string) $l->net_salary);

        // Back to the computed value.
        $l = $this->svc()->editLine($l, ['absent_days' => null], 'undo', $this->admin);
        $this->assertSame(2.0, (float) $l->absent_days);
        $this->assertSame('17450.00', (string) $l->net_salary);
    }

    public function test_finalize_posts_gl_locks_attendance_and_disbursement_clears_payable(): void
    {
        app(EmployeeAdvanceService::class)->record($this->emp, ['advance_date' => '2026-11-10', 'amount' => 3000,
            'wallet_id' => $this->wallet->id, 'planned_monthly_deduction' => 1000], $this->admin);
        $run = $this->svc()->generate(2026, 11, $this->admin);
        $run = $this->svc()->finalize($run, $this->admin);

        $this->assertSame(PayrollRun::STATUS_FINALIZED, $run->status);
        // Expense = 16200 + 4500; payable = 15200 + 4500; advance recovered 1000.
        $this->assertSame(20700.0, $this->balance('6110-SALARY-EXPENSE'));
        $this->assertSame(-19700.0, $this->balance('2160-SALARIES-PAYABLE'));
        $this->assertSame(2000.0, $this->balance('1310-EMPLOYEE-ADVANCE'));
        $this->assertSame(1, JournalEntry::query()->where('source', 'payroll_v2')->count());

        $days = app(AttendanceDayService::class);
        $this->assertTrue($days->isMonthLocked('2026-11-10'));
        $this->assertSame(0, AttendanceDay::query()->whereBetween('attendance_date', ['2026-11-01', '2026-11-30'])->whereNull('locked_at')->count());
        try {
            $days->correct($this->emp, '2026-11-02', ['status' => 'present', 'reason' => 'x'], $this->admin, null, 'erp');
            $this->fail('locked');
        } catch (HrAttendanceException $e) {
            $this->assertSame('LOCKED', $e->errorCode);
        }
        $this->assertSame(0, SalarySheet::query()->count(), 'old salary sheets are not touched');

        // Edits and regeneration are refused / no-ops after finalize.
        try {
            $this->svc()->editLine($this->line($run, $this->emp->id), ['performance_bonus' => 1], 'late', $this->admin);
            $this->fail('locked');
        } catch (PayrollException $e) {
            $this->assertSame('LOCKED', $e->errorCode);
        }
        $this->assertSame('15200.00', (string) $this->line($this->svc()->generate(2026, 11, $this->admin), $this->emp->id)->net_salary);

        $line = $this->line($run, $this->emp->id);
        $this->svc()->disburse($line, $this->wallet, '2026-12-05', 5000, $this->admin);
        $this->svc()->disburse($line, $this->wallet, '2026-12-05', null, $this->admin);
        $this->assertSame('15200.00', (string) $line->fresh()->paid_amount);
        try {
            $this->svc()->disburse($line, $this->wallet, '2026-12-05', 1, $this->admin);
            $this->fail('over-pay');
        } catch (PayrollException) {
        }
        $this->assertSame(-4500.0, $this->balance('2160-SALARIES-PAYABLE'));
        $this->assertSame(-3000.0 - 15200.0, $this->balance('1010-CASH-PAYROLL'));
    }

    public function test_disbursement_needs_a_finalized_payroll(): void
    {
        $run = $this->svc()->generate(2026, 11, $this->admin);
        $this->expectException(PayrollException::class);
        $this->svc()->disburse($this->line($run, $this->emp->id), $this->wallet, '2026-12-05', null, $this->admin);
    }

    public function test_finalize_refuses_pending_days_unless_confirmed(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-20 13:00', 'Asia/Dhaka'));
        AttendanceEvent::query()->where('occurred_at', '>=', '2026-11-21 00:00:00')->delete();
        $run = $this->svc()->generate(2026, 11, $this->admin);
        try {
            $this->svc()->finalize($run, $this->admin);
            $this->fail('pending');
        } catch (PayrollException $e) {
            $this->assertSame('PENDING_DAYS', $e->errorCode);
        }
        $this->assertSame(PayrollRun::STATUS_FINALIZED, $this->svc()->finalize($run, $this->admin, true)->status);
        $this->assertSame(0, EmployeeAdvance::query()->count());
    }
}
