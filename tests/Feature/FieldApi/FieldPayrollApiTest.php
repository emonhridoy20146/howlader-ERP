<?php

namespace Tests\Feature\FieldApi;

use App\Models\Customer;
use App\Models\EmployeeMonthlyTarget;
use App\Models\FieldWebhookEvent;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SalesInvoice;
use App\Models\User;
use App\Services\Payroll\EmployeeAdvanceService;
use App\Services\Payroll\PayrollService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\SeedsPayrollScenario;
use Tests\TestCase;

class FieldPayrollApiTest extends TestCase
{
    use RefreshDatabase;
    use SeedsPayrollScenario;

    private const TOKEN = 'test-field-token-payroll-0123456789';

    private User $integration;

    private Role $role;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPayrollScenario();
        $this->role = Role::query()->firstOrCreate(['slug' => 'field_integration'], ['name' => 'Field Integration']);
        $this->integration = User::factory()->create(['is_active' => true, 'role' => null]);
        $this->integration->roles()->sync([$this->role->id]);

        config([
            'field_api.enabled' => true,
            'field_api.token_sha256' => [hash('sha256', self::TOKEN)],
            'field_api.integration_user_id' => $this->integration->id,
            'field_api.webhook.enabled' => true,
            'field_api.webhook.url' => '',
        ]);
    }

    private function api(): self
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.self::TOKEN, 'Accept' => 'application/json']);
    }

    private function grantWrite(): void
    {
        $perm = Permission::query()->firstOrCreate(['slug' => 'field-api.hr-write'], ['name' => 'Field HR write']);
        $this->role->permissions()->sync([$perm->id]);
        $this->integration->forgetPermissionCache();
    }

    public function test_routes_answer_404_while_the_flag_is_off(): void
    {
        config(['payroll_v2.enabled' => false]);
        $this->api()->getJson('/api/field/v1/payroll/2026/11/lines')->assertNotFound()->assertJsonPath('error.code', 'NOT_FOUND');
        $this->api()->getJson('/api/field/v1/advances')->assertNotFound();
        $this->api()->getJson('/api/field/v1/employee-targets')->assertNotFound();
        $this->api()->putJson('/api/field/v1/employee-targets', ['items' => []])->assertNotFound();
        $this->api()->getJson('/api/field/v1/employee-performance')->assertNotFound();
    }

    public function test_payslip_lines_and_advances(): void
    {
        $this->api()->getJson('/api/field/v1/payroll/2026/11/lines')->assertNotFound();

        $admin = User::factory()->create(['role' => 'admin']);
        app(EmployeeAdvanceService::class)->record($this->emp, ['advance_date' => '2026-11-10', 'amount' => 3000,
            'wallet_id' => $this->wallet->id, 'planned_monthly_deduction' => 1000], $admin);
        app(PayrollService::class)->generate(2026, 11, $admin);

        $res = $this->api()->getJson("/api/field/v1/payroll/2026/11/lines?employee_id={$this->emp->id}")->assertOk();
        $res->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.status', 'draft')
            ->assertJsonPath('data.0.gross', '18000.00')
            ->assertJsonPath('data.0.per_day_rate', '600.00')
            ->assertJsonPath('data.0.components.mobile_allowance', '500.00')
            ->assertJsonPath('data.0.attendance.absent_days', 2)
            ->assertJsonPath('data.0.deductions.applied', '2100.00')
            ->assertJsonPath('data.0.additions.off_day_pay', '300.00')
            ->assertJsonPath('data.0.advance.deduction', '1000.00')
            ->assertJsonPath('data.0.advance.carried_forward', '2000.00')
            ->assertJsonPath('data.0.net', '15200.00');
        $this->api()->getJson('/api/field/v1/payroll/2026/11/lines')->assertOk()->assertJsonCount(2, 'data');
        $this->api()->getJson('/api/field/v1/payroll/2026/11/lines?employee_id=abc')->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_FAILED');

        $this->api()->getJson("/api/field/v1/advances?employee_id={$this->emp->id}")->assertOk()
            ->assertJsonPath('data.0.amount', '3000.00')
            ->assertJsonPath('data.0.planned_monthly_deduction', '1000.00')
            ->assertJsonPath('balances.0.outstanding', '3000.00')
            ->assertJsonPath('balances.0.planned_next_deduction', '1000.00');

        $this->assertTrue(FieldWebhookEvent::query()->where('type', 'payroll.changed')
            ->where('dedupe_key', 'payroll.changed|'.$this->emp->id)->exists());
    }

    public function test_targets_need_write_permission_and_feed_performance(): void
    {
        $body = ['items' => [['employee_id' => $this->emp->id, 'month' => '2026-11', 'sales_target' => 50000, 'collection_target' => 20000]]];
        $this->api()->putJson('/api/field/v1/employee-targets', $body)->assertForbidden()->assertJsonPath('error.code', 'FORBIDDEN');

        $this->grantWrite();
        $this->api()->putJson('/api/field/v1/employee-targets', ['items' => [['employee_id' => 999999, 'month' => '2026-11']]])
            ->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_FAILED');
        $this->api()->putJson('/api/field/v1/employee-targets', $body)->assertOk()
            ->assertJsonPath('data.0.sales_target', '50000.00')->assertJsonPath('data.0.collection_target', '20000.00');
        $this->assertSame(1, EmployeeMonthlyTarget::query()->count());

        $this->api()->getJson('/api/field/v1/employee-targets?month=2026-11')->assertOk()->assertJsonPath('data.0.employee_id', $this->emp->id);
        $this->api()->getJson('/api/field/v1/employee-targets?month=2026-13')->assertStatus(422);

        // A posted cash sale by the employee in November: 12 500 of 50 000 = 25 %.
        $admin = User::factory()->create(['role' => 'admin']);
        $customer = Customer::create(['customer_code' => 'CUS-PR1', 'name' => 'Buyer', 'phone' => '01700000009', 'branch_id' => $this->branch->id,
            'is_active' => true, 'outstanding_balance' => 0]);
        SalesInvoice::create([
            'invoice_number' => 'INV-PR1', 'branch_id' => $this->branch->id, 'customer_id' => $customer->id, 'invoice_date' => '2026-11-12',
            'sale_type' => 'credit', 'status' => 'posted', 'payment_status' => 'unpaid', 'subtotal' => 12500, 'discount_total' => 0, 'tax_total' => 0,
            'grand_total' => 12500, 'amount_paid' => 0, 'amount_due' => 12500, 'credit_due_date' => '2026-12-12',
            'referrer_id' => $this->emp->id, 'created_by' => $admin->id, 'posted_by' => $admin->id, 'posted_at' => '2026-11-12 12:00:00',
        ]);

        $this->api()->getJson("/api/field/v1/employee-performance?month=2026-11&employee_id={$this->emp->id}")->assertOk()
            ->assertJsonPath('data.0.sales_target', '50000.00')
            ->assertJsonPath('data.0.sales', '12500.00')
            ->assertJsonPath('data.0.sales_achievement_pct', 25)
            ->assertJsonPath('data.0.collection_achievement_pct', 0)
            ->assertJsonPath('data.0.branches.0.branch_id', $this->branch->id);

        // The payroll line shows the same achievement beside the bonus fields.
        app(PayrollService::class)->generate(2026, 11, $admin);
        $this->api()->getJson("/api/field/v1/payroll/2026/11/lines?employee_id={$this->emp->id}")->assertOk()
            ->assertJsonPath('data.0.stats.sales', '12500.00')
            ->assertJsonPath('data.0.stats.sales_achievement_pct', 25);

        // Both empty removes the target.
        $this->api()->putJson('/api/field/v1/employee-targets', ['items' => [['employee_id' => $this->emp->id, 'month' => '2026-11', 'sales_target' => null, 'collection_target' => null]]])
            ->assertOk()->assertJsonPath('data.0.removed', true);
        $this->assertSame(0, EmployeeMonthlyTarget::query()->count());
    }
}
