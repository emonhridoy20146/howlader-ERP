<?php

namespace Tests\Feature;

use App\Models\EmployeeAdvance;
use App\Models\EmployeeAdvanceChange;
use App\Models\JournalEntry;
use App\Models\PayrollRun;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Payroll\EmployeeAdvanceService;
use App\Services\PermissionSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\SeedsPayrollScenario;
use Tests\TestCase;

class PayrollV2AdvanceEditTest extends TestCase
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
        $role = Role::query()->create(['slug' => 'adv-test-'.uniqid(), 'name' => 'Advance test']);
        $role->permissions()->sync(Permission::query()->whereIn('slug', $slugs)->pluck('id'));
        $user = User::factory()->create(['role' => null, 'is_active' => true]);
        $user->roles()->sync([$role->id]);

        return $user;
    }

    private function advance(string $date = '2026-11-10', float $amount = 2000): EmployeeAdvance
    {
        return app(EmployeeAdvanceService::class)->record($this->emp, [
            'advance_date' => $date, 'amount' => $amount, 'wallet_id' => $this->wallet->id,
        ], $this->admin);
    }

    private function payload(array $over = []): array
    {
        return array_merge(['advance_date' => '2026-11-10', 'amount' => 1500, 'wallet_id' => $this->wallet->id,
            'planned_monthly_deduction' => 500, 'notes' => 'fixed', 'reason' => 'Wrong amount typed'], $over);
    }

    public function test_edit_with_reason_reposts_gl_and_keeps_history(): void
    {
        $a = $this->advance();
        $oldEntry = $a->journal_entry_id;
        $this->actingAs($this->admin)->put(route('hr.payroll.advances.update', $a->id), $this->payload())
            ->assertRedirect(route('hr.payroll.advances'))->assertSessionHasNoErrors();

        $a->refresh();
        $this->assertSame('1500.00', (string) $a->amount);
        $this->assertNotSame($oldEntry, $a->journal_entry_id);
        $this->assertSame(1, JournalEntry::query()->where('source', 'employee_advance_reversal')->count());
        $change = EmployeeAdvanceChange::query()->sole();
        $this->assertSame('updated', $change->action);
        $this->assertSame('2000.00', $change->before['amount']);
        $this->assertSame('1500.00', $change->after['amount']);
        $this->assertSame($this->admin->id, $change->changed_by);
        $this->assertSame(1500.0, app(EmployeeAdvanceService::class)->balances([$this->emp->id])[$this->emp->id]['advanced']);

        $this->actingAs($this->admin)->get(route('hr.payroll.advances'))->assertOk()
            ->assertSee('Wrong amount typed')->assertSee('Change history')->assertSee('2000.00 → 1500.00');
    }

    public function test_cancel_is_a_soft_delete_with_reversal(): void
    {
        $a = $this->advance();
        $this->actingAs($this->admin)->delete(route('hr.payroll.advances.cancel', $a->id), ['reason' => 'Duplicate entry'])
            ->assertRedirect(route('hr.payroll.advances'))->assertSessionHasNoErrors();

        $a->refresh();
        $this->assertNotNull($a->cancelled_at);
        $this->assertSame('Duplicate entry', $a->cancel_reason);
        $this->assertSame(1, EmployeeAdvance::query()->count());
        $this->assertSame(0, EmployeeAdvance::query()->active()->count());
        $this->assertSame(0.0, app(EmployeeAdvanceService::class)->balances([$this->emp->id])[$this->emp->id]['advanced']);
        $this->assertSame('cancelled', EmployeeAdvanceChange::query()->sole()->action);
        $this->actingAs($this->admin)->get(route('hr.payroll.advances'))->assertOk()->assertSee('Cancelled')->assertSee('Duplicate entry');

        // Cancelling twice is refused.
        $this->actingAs($this->admin)->delete(route('hr.payroll.advances.cancel', $a->id), ['reason' => 'again'])->assertSessionHasErrors('advance');
    }

    public function test_reason_is_mandatory(): void
    {
        $a = $this->advance();
        $this->actingAs($this->admin)->putJson(route('hr.payroll.advances.update', $a->id), $this->payload(['reason' => '']))
            ->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->actingAs($this->admin)->deleteJson(route('hr.payroll.advances.cancel', $a->id), [])
            ->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->assertSame('2000.00', (string) $a->fresh()->amount);
        $this->assertNull($a->fresh()->cancelled_at);
        $this->assertSame(0, EmployeeAdvanceChange::query()->count());
    }

    public function test_locked_once_deducted_in_a_finalized_payroll(): void
    {
        $a = $this->advance();
        $this->actingAs($this->admin)->post(route('hr.payroll.generate'), ['month' => '2026-11'])->assertRedirect();
        $run = PayrollRun::query()->sole();
        $this->actingAs($this->admin)->post(route('hr.payroll.finalize', $run))->assertRedirect();
        $this->assertSame(PayrollRun::STATUS_FINALIZED, $run->fresh()->status);
        $this->assertGreaterThan(0, app(EmployeeAdvanceService::class)->recoveredOn($a));

        $this->actingAs($this->admin)->put(route('hr.payroll.advances.update', $a->id), $this->payload())
            ->assertSessionHasErrors(['advance' => 'This advance has already been deducted in a finalized payroll; it can no longer be edited or cancelled.']);
        $this->actingAs($this->admin)->delete(route('hr.payroll.advances.cancel', $a->id), ['reason' => 'try'])->assertSessionHasErrors('advance');
        $this->assertSame('2000.00', (string) $a->fresh()->amount);
        $this->assertNull($a->fresh()->cancelled_at);

        // A later advance (not yet recovered) is still editable.
        $later = $this->advance('2026-12-02', 1000);
        $this->actingAs($this->admin)->put(route('hr.payroll.advances.update', $later->id), $this->payload(['advance_date' => '2026-12-02', 'amount' => 900]))
            ->assertSessionHasNoErrors();
        $this->assertSame('900.00', (string) $later->fresh()->amount);
    }

    public function test_permission_is_required(): void
    {
        $a = $this->advance();
        $giver = $this->userWith(['payroll.view', 'payroll.advances']);
        $this->actingAs($giver)->put(route('hr.payroll.advances.update', $a->id), $this->payload())->assertForbidden();
        $this->actingAs($giver)->delete(route('hr.payroll.advances.cancel', $a->id), ['reason' => 'x y z'])->assertForbidden();
        $this->actingAs($giver)->get(route('hr.payroll.advances'))->assertOk()->assertDontSee('Cancel advance');

        $manager = $this->userWith(['payroll.view', 'payroll.advances.manage']);
        $this->actingAs($manager)->delete(route('hr.payroll.advances.cancel', $a->id), ['reason' => 'Paid back in cash'])->assertSessionHasNoErrors();
        $this->assertNotNull($a->fresh()->cancelled_at);
    }

    public function test_flag_off_answers_404(): void
    {
        $a = $this->advance();
        config(['payroll_v2.enabled' => false]);
        $this->actingAs($this->admin)->put(route('hr.payroll.advances.update', $a->id), $this->payload())->assertNotFound();
        $this->actingAs($this->admin)->delete(route('hr.payroll.advances.cancel', $a->id), ['reason' => 'abc'])->assertNotFound();
    }
}
