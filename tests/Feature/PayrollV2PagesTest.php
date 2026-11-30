<?php

namespace Tests\Feature;

use App\Models\EmployeeAdvance;
use App\Models\EmployeeMonthlyTarget;
use App\Models\EmployeeSalaryStructure;
use App\Models\HrEmployeeRule;
use App\Models\PayrollDisbursement;
use App\Models\PayrollLine;
use App\Models\PayrollLineEdit;
use App\Models\PayrollRun;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\PermissionSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\SeedsPayrollScenario;
use Tests\TestCase;

class PayrollV2PagesTest extends TestCase
{
    use RefreshDatabase;
    use SeedsPayrollScenario;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionSyncService::class)->syncFromPolicies();
        $this->seedPayrollScenario();
        $this->admin = User::factory()->create(['role' => 'admin']);
    }

    private function userWith(array $slugs): User
    {
        $role = Role::query()->create(['slug' => 'payroll-test-'.count($slugs), 'name' => 'Payroll test']);
        $role->permissions()->sync(Permission::query()->whereIn('slug', $slugs)->pluck('id'));
        $user = User::factory()->create(['role' => null, 'is_active' => true]);
        $user->roles()->sync([$role->id]);

        return $user;
    }

    public function test_flag_off_answers_404_and_hides_the_menu(): void
    {
        config(['payroll_v2.enabled' => false]);
        $this->actingAs($this->admin)->get('/hr/payroll')->assertNotFound();
        $this->actingAs($this->admin)->post('/hr/payroll/generate', ['month' => '2026-11'])->assertNotFound();
        $this->actingAs($this->admin)->get(route('hr.salary-sheets.index'))->assertOk()->assertDontSee('Payroll (v2)');
        $this->assertSame(0, PayrollRun::query()->count());
    }

    public function test_admin_runs_the_month_end_to_end(): void
    {
        $this->actingAs($this->admin)->get(route('hr.payroll.index'))->assertOk()->assertSee('Calculate a month');
        $this->actingAs($this->admin)->post(route('hr.payroll.generate'), ['month' => '2026-11'])->assertRedirect();
        $run = PayrollRun::query()->sole();
        $line = PayrollLine::query()->where('employee_id', $this->emp->id)->sole();

        $this->actingAs($this->admin)->get(route('hr.payroll.show', $run))->assertOk()
            ->assertSee('November 2026')->assertSee('Rahim')->assertSee('16,200.00');

        // Edit with reason.
        $this->actingAs($this->admin)->put(route('hr.payroll.lines.update', $line), [
            'changed' => ['performance_bonus'], 'values' => ['performance_bonus' => 800], 'reason' => '',
        ])->assertSessionHasErrors('reason');
        $this->actingAs($this->admin)->put(route('hr.payroll.lines.update', $line), [
            'changed' => ['performance_bonus'], 'values' => ['performance_bonus' => 800], 'reason' => 'Target met',
        ])->assertRedirect(route('hr.payroll.lines.edit', $line));
        $this->assertSame('17000.00', (string) $line->fresh()->net_salary);
        $this->assertSame('Target met', PayrollLineEdit::query()->sole()->reason);
        $this->actingAs($this->admin)->get(route('hr.payroll.lines.edit', $line))->assertOk()->assertSee('Target met');

        // Print / Excel / PDF of the selected employee only.
        $this->actingAs($this->admin)->get(route('hr.payroll.export', ['run' => $run, 'ids' => [$this->emp->id], 'format' => 'print']))
            ->assertOk()->assertSee('Rahim')->assertDontSee('Karim');
        $this->actingAs($this->admin)->get(route('hr.payroll.export', ['run' => $run, 'ids' => [$this->joiner->id], 'format' => 'xlsx']))
            ->assertOk()->assertDownload('payroll-2026-11.xlsx');
        $this->actingAs($this->admin)->get(route('hr.payroll.export', ['run' => $run, 'format' => 'pdf']))
            ->assertOk()->assertDownload('payroll-2026-11.pdf');

        // Finalize, then pay both from one wallet.
        $this->actingAs($this->admin)->post(route('hr.payroll.finalize', $run))->assertRedirect();
        $this->assertSame(PayrollRun::STATUS_FINALIZED, $run->fresh()->status);
        $this->actingAs($this->admin)->put(route('hr.payroll.lines.update', $line), [
            'changed' => ['performance_bonus'], 'values' => ['performance_bonus' => 1], 'reason' => 'late',
        ])->assertSessionHasErrors('values');

        $this->actingAs($this->admin)->post(route('hr.payroll.disburse', $run), [
            'ids' => [$this->emp->id, $this->joiner->id], 'wallet_id' => $this->wallet->id, 'paid_on' => '2026-12-05',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(2, PayrollDisbursement::query()->count());
        $this->assertSame('17000.00', (string) $line->fresh()->paid_amount);
    }

    public function test_components_advances_and_targets_pages(): void
    {
        $this->actingAs($this->admin)->get(route('hr.payroll.structures'))->assertOk()->assertSee('Mobile')->assertSee('18,000.00');
        $this->actingAs($this->admin)->put(route('hr.payroll.structures.update', $this->joiner), [
            'basic_salary' => 8000, 'house_rent_allowance' => 2000, 'medical_allowance' => 0, 'transport_allowance' => 0,
            'mobile_allowance' => 300, 'other_allowance' => 0, 'off_day_rate' => 400,
        ])->assertRedirect();
        $this->assertSame(10300.0, EmployeeSalaryStructure::query()->where('employee_id', $this->joiner->id)->sole()->gross());
        $this->assertSame('400.00', (string) HrEmployeeRule::query()->where('employee_id', $this->joiner->id)->sole()->off_day_duty_rate);

        $this->actingAs($this->admin)->post(route('hr.payroll.advances.store'), [
            'employee_id' => $this->emp->id, 'advance_date' => '2026-11-10', 'amount' => 2000, 'wallet_id' => $this->wallet->id,
            'planned_monthly_deduction' => 3000,
        ])->assertSessionHasErrors('amount');
        $this->actingAs($this->admin)->post(route('hr.payroll.advances.store'), [
            'employee_id' => $this->emp->id, 'advance_date' => '2026-11-10', 'amount' => 2000, 'wallet_id' => $this->wallet->id,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(1, EmployeeAdvance::query()->count());
        $this->actingAs($this->admin)->get(route('hr.payroll.advances'))->assertOk()->assertSee('2,000.00');

        $this->actingAs($this->admin)->put(route('hr.payroll.targets.update'), [
            'month' => '2026-11', 'targets' => [$this->emp->id => ['sales_target' => 100000, 'collection_target' => ''],
                $this->joiner->id => ['sales_target' => '', 'collection_target' => '']],
        ])->assertRedirect(route('hr.payroll.targets', ['month' => '2026-11']));
        $this->assertSame(1, EmployeeMonthlyTarget::query()->count());
        $this->actingAs($this->admin)->get(route('hr.payroll.targets', ['month' => '2026-11']))->assertOk()->assertSee('100000');
    }

    public function test_permissions_are_enforced(): void
    {
        $viewer = $this->userWith(['payroll.view']);
        $this->actingAs($viewer)->get(route('hr.payroll.index'))->assertOk()->assertDontSee('Calculate a month');
        $this->actingAs($viewer)->post(route('hr.payroll.generate'), ['month' => '2026-11'])->assertForbidden();
        $this->actingAs($viewer)->post(route('hr.payroll.advances.store'), [])->assertForbidden();
        $this->actingAs($viewer)->put(route('hr.payroll.targets.update'), [])->assertForbidden();

        $nobody = User::factory()->create(['role' => null, 'is_active' => true]);
        $this->actingAs($nobody)->get(route('hr.payroll.index'))->assertForbidden();

        $preparer = $this->userWith(['payroll.view', 'payroll.edit']);
        $this->actingAs($preparer)->post(route('hr.payroll.generate'), ['month' => '2026-11'])->assertRedirect();
        $run = PayrollRun::query()->sole();
        $this->actingAs($preparer)->post(route('hr.payroll.finalize', $run))->assertForbidden();
        $this->assertTrue($run->fresh()->isDraft());
    }
}
