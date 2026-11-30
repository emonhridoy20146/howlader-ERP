<?php

namespace Tests\Feature\FieldApi;

use App\Models\Customer;
use App\Models\Employee;
use App\Models\InstallmentPlan;
use App\Models\InstallmentSchedule;
use App\Models\LedgerAccount;
use App\Models\Location;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PaymentMethod;
use App\Models\PaymentMethodWalletMap;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SalesInvoice;
use App\Models\User;
use App\Models\Wallet;
use App\Services\InstallmentAdvanceService;
use App\Support\LedgerAccountCodes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** GET /api/field/v1/performance, and payments.source / branch_id on field collections. */
class FieldPerformanceTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'test-field-token-0123456789';

    private Location $branchA;

    private Location $branchB;

    private User $admin;

    private User $integration;

    private PaymentMethod $method;

    private Employee $alice;

    private Employee $bob;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setTimezone('Asia/Dhaka')->setTime(11, 0));

        $this->branchA = Location::create(['code' => 'PA', 'name' => 'Branch A', 'type' => 'branch', 'is_active' => true]);
        $this->branchB = Location::create(['code' => 'PB', 'name' => 'Branch B', 'type' => 'branch', 'is_active' => true]);
        $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);

        $perm = Permission::query()->firstOrCreate(['slug' => 'payment.create'], ['name' => 'Payment Create']);
        $role = Role::query()->firstOrCreate(['slug' => 'field_integration'], ['name' => 'Field Integration']);
        $role->permissions()->sync([$perm->id]);
        $this->integration = User::factory()->create(['is_active' => true, 'role' => null]);
        $this->integration->roles()->sync([$role->id]);

        config([
            'field_api.enabled' => true,
            'field_api.token_sha256' => [hash('sha256', self::TOKEN)],
            'field_api.integration_user_id' => $this->integration->id,
        ]);

        foreach ([[LedgerAccountCodes::ACCOUNTS_RECEIVABLE, 'Accounts Receivable', 'asset'], [LedgerAccountCodes::SALES_REVENUE, 'Sales Revenue', 'revenue']] as [$code, $name, $type]) {
            LedgerAccount::query()->firstOrCreate(['code' => $code], ['name' => $name, 'type' => $type, 'is_system' => true, 'is_active' => true]);
        }
        $ledger = LedgerAccount::create(['code' => 'W-PA', 'name' => 'Cash Wallet', 'type' => 'asset', 'is_system' => false, 'is_active' => true]);
        $wallet = Wallet::create(['ledger_account_id' => $ledger->id, 'code' => 'PA-CASH', 'name' => 'Cash', 'kind' => 'cash', 'is_active' => true]);
        $wallet->locations()->sync([$this->branchA->id]);
        $this->method = PaymentMethod::create(['location_id' => $this->branchA->id, 'code' => 'PA-CASH', 'name' => 'Branch Cash', 'type' => 'cash', 'is_active' => true, 'created_by' => $this->admin->id]);
        PaymentMethodWalletMap::create(['location_id' => $this->branchA->id, 'payment_method_id' => $this->method->id, 'wallet_id' => $wallet->id]);

        $this->alice = Employee::create(['employee_code' => 'EMP-00001', 'first_name' => 'Alice', 'last_name' => 'Seller', 'user_id' => $this->admin->id, 'joining_date' => now()->subYear()->toDateString(), 'employment_status' => 'active', 'is_active' => true]);
        $this->bob = Employee::create(['employee_code' => 'EMP-00002', 'first_name' => 'Bob', 'last_name' => 'Collector', 'joining_date' => now()->subYear()->toDateString(), 'employment_status' => 'active', 'is_active' => true]);
        $this->customer = Customer::create(['customer_code' => 'CUS-P1', 'name' => 'Buyer', 'phone' => '01700000001', 'branch_id' => $this->branchA->id, 'is_active' => true, 'outstanding_balance' => 0]);
    }

    private function api(): self
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.self::TOKEN, 'Accept' => 'application/json']);
    }

    private function invoice(array $over = []): SalesInvoice
    {
        static $n = 0;
        $n++;

        return SalesInvoice::create(array_merge([
            'invoice_number' => 'INV-P'.$n, 'branch_id' => $this->branchA->id, 'customer_id' => $this->customer->id, 'invoice_date' => now()->toDateString(),
            'sale_type' => 'credit', 'status' => 'posted', 'payment_status' => 'unpaid', 'subtotal' => 1000, 'discount_total' => 0, 'tax_total' => 0,
            'grand_total' => 1000, 'amount_paid' => 0, 'amount_due' => 1000, 'credit_due_date' => now()->addMonth()->toDateString(),
            'referrer_id' => null, 'created_by' => $this->admin->id, 'posted_by' => $this->admin->id, 'posted_at' => now(),
        ], $over));
    }

    private function pay(SalesInvoice $invoice, float $amount, ?Employee $collector, ?string $source, array $over = []): Payment
    {
        static $n = 0;
        $n++;
        $payment = Payment::create(array_merge([
            'payment_number' => 'PAY-P'.$n, 'customer_id' => $invoice->customer_id, 'payment_date' => now()->toDateString(), 'payment_method' => 'cash',
            'payment_method_id' => $this->method->id, 'amount' => $amount, 'direction' => 'inbound', 'recorded_by' => $this->admin->id,
            'referrer_employee_id' => $collector?->id, 'source' => $source, 'branch_id' => $invoice->branch_id,
        ], $over));
        PaymentAllocation::create(['payment_id' => $payment->id, 'sales_invoice_id' => $invoice->id, 'allocated_amount' => $amount, 'settlement_discount' => 0]);

        return $payment;
    }

    private function seedPeriod(): void
    {
        // Cash sale by Alice, paid at posting.
        $cash = $this->invoice(['sale_type' => 'default', 'grand_total' => 500, 'amount_due' => 0, 'referrer_id' => $this->alice->id]);
        $this->pay($cash, 500, $this->alice, 'pos_posting');

        // Credit sale by Bob: 300 at the office by Bob, 200 in the field by Alice.
        $credit = $this->invoice(['grand_total' => 1000, 'referrer_id' => $this->bob->id]);
        $this->pay($credit, 300, $this->bob, 'office');
        $this->pay($credit, 200, $this->alice, 'field_app');

        // Installment sale with no referrer: advance 1000 (no collector), 500 in the field by Bob,
        // 250 by an old field payment that is not yet backfilled (source NULL, notes marker), 100 by nobody.
        $inst = $this->invoice(['sale_type' => 'installment', 'status' => 'active', 'grand_total' => 4000, 'installment_down_payment' => 1000]);
        $this->pay($inst, 1000, null, 'installment_advance', ['reference_no' => InstallmentAdvanceService::REFERENCE]);
        $this->pay($inst, 500, $this->bob, 'field_app');
        $this->pay($inst, 250, $this->bob, null, ['notes' => '[field_app] · Receipt R9']);
        $this->pay($inst, 100, null, 'office');

        // Branch B: credit sale by Alice, collected by Alice at the office.
        $b = $this->invoice(['branch_id' => $this->branchB->id, 'grand_total' => 800, 'referrer_id' => $this->alice->id]);
        $this->pay($b, 80, $this->alice, 'office');

        // Excluded: returned invoice (sale and its payment), a draft, an old sale and an old payment, a refund.
        $returned = $this->invoice(['status' => 'returned', 'grand_total' => 900, 'referrer_id' => $this->alice->id]);
        $this->pay($returned, 900, $this->alice, 'office');
        $this->invoice(['status' => 'draft', 'grand_total' => 999, 'referrer_id' => $this->alice->id]);
        $old = $this->invoice(['invoice_date' => now()->subMonths(3)->toDateString(), 'grand_total' => 600, 'referrer_id' => $this->alice->id]);
        $this->pay($old, 60, $this->alice, 'office', ['payment_date' => now()->subMonths(3)->toDateString()]);
        $this->pay($old, 40, $this->alice, 'office', ['direction' => 'outbound']);
    }

    private function period(string $extra = ''): string
    {
        return '/api/field/v1/performance?from='.now()->startOfMonth()->toDateString().'&to='.now()->toDateString().$extra;
    }

    public function test_performance_per_branch_and_employee_adds_up(): void
    {
        $this->seedPeriod();
        $data = $this->api()->getJson($this->period())->assertOk()->json('data');

        // Grand totals: sales 500 + 1000 + 4000 + 800; collections 500 + 300 + 200 + 1000 + 500 + 250 + 100 + 80.
        $this->assertSame(4, $data['totals']['sales']['count']);
        $this->assertSame('6300.00', $data['totals']['sales']['amount']);
        $this->assertSame('500.00', $data['totals']['sales']['cash']['amount']);
        $this->assertSame('1800.00', $data['totals']['sales']['credit']['amount']);
        $this->assertSame('4000.00', $data['totals']['sales']['installment']['amount']);
        $this->assertSame('2930.00', $data['totals']['collections']['amount']);
        $this->assertSame('950.00', $data['totals']['collections']['field_app']);
        $this->assertSame('1980.00', $data['totals']['collections']['office']);

        $this->assertSame([$this->branchA->id, $this->branchB->id], array_column($data['branches'], 'branch_id'));
        $a = $data['branches'][0];
        $this->assertSame('Branch A', $a['branch_name']);
        $people = collect($a['employees'])->keyBy('employee_id');

        $alice = $people[$this->alice->id];
        $this->assertSame('EMP-00001', $alice['employee_code']);
        $this->assertSame('Alice Seller', $alice['name']);
        $this->assertSame($this->admin->id, $alice['user_id']);
        $this->assertSame('500.00', $alice['sales']['amount']);
        $this->assertSame('500.00', $alice['collections']['at_sale']['amount']);
        $this->assertSame('200.00', $alice['collections']['due']['field_app']);
        $this->assertSame('200.00', $alice['collections']['field_app']);

        $bob = $people[$this->bob->id];
        $this->assertSame('1000.00', $bob['sales']['credit']['amount']);
        $this->assertSame('300.00', $bob['collections']['due']['office']);
        $this->assertSame('750.00', $bob['collections']['installment']['field_app']);
        $this->assertSame(2, $bob['collections']['installment']['payment_count']);

        $none = $a['unattributed'];
        $this->assertSame('4000.00', $none['sales']['installment']['amount']);
        $this->assertSame('1000.00', $none['collections']['down_payment']['office']);
        $this->assertSame('100.00', $none['collections']['installment']['office']);

        // Every money figure: persons + unattributed = branch totals; branches = grand totals.
        $flatten = function (array $m, string $prefix = '') use (&$flatten): array {
            $out = [];
            foreach ($m as $k => $v) {
                $out += is_array($v) ? $flatten($v, $prefix.$k.'.') : [$prefix.$k => (float) $v];
            }

            return $out;
        };
        $grand = [];
        foreach ($data['branches'] as $branch) {
            $sum = $flatten($branch['unattributed']);
            foreach ($branch['employees'] as $e) {
                foreach ($flatten(['sales' => $e['sales'], 'collections' => $e['collections']]) as $k => $v) {
                    $sum[$k] += $v;
                }
            }
            foreach ($flatten($branch['totals']) as $k => $v) {
                $this->assertEqualsWithDelta($v, $sum[$k], 0.001, "branch {$branch['branch_id']} {$k}");
                $grand[$k] = ($grand[$k] ?? 0) + $v;
            }
        }
        foreach ($flatten($data['totals']) as $k => $v) {
            $this->assertEqualsWithDelta($v, $grand[$k], 0.001, "grand {$k}");
        }
    }

    public function test_filters_and_validation(): void
    {
        $this->seedPeriod();

        $onlyB = $this->api()->getJson($this->period('&branch_id='.$this->branchB->id))->assertOk()->json('data');
        $this->assertCount(1, $onlyB['branches']);
        $this->assertSame('800.00', $onlyB['totals']['sales']['amount']);

        $bob = $this->api()->getJson($this->period('&employee_id='.$this->bob->id))->assertOk()->json('data');
        $this->assertSame('1000.00', $bob['totals']['sales']['amount']);
        $this->assertSame('1050.00', $bob['totals']['collections']['amount']);
        $this->assertSame([$this->bob->id], array_column($bob['branches'][0]['employees'], 'employee_id'));

        $this->api()->getJson('/api/field/v1/performance?to=2026-01-01')->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_FAILED');
        $this->api()->getJson('/api/field/v1/performance?from=2026-02-01&to=2026-01-01')->assertStatus(422);
        $this->api()->getJson('/api/field/v1/performance?from=2024-01-01&to=2026-01-01')->assertStatus(422)->assertJsonPath('error.details.to.0', 'The period may be at most 366 days.');
        $this->flushHeaders()->getJson($this->period())->assertStatus(401);

        $empty = $this->api()->getJson('/api/field/v1/performance?from=2020-01-01&to=2020-01-31')->assertOk()->json('data');
        $this->assertSame([], $empty['branches']);
        $this->assertSame('0.00', $empty['totals']['collections']['amount']);
    }

    public function test_field_collection_records_source_and_branch(): void
    {
        $invoice = $this->invoice(['sale_type' => 'installment', 'status' => 'active', 'grand_total' => 3000, 'amount_due' => 3000, 'invoice_date' => now()->subMonth()->toDateString()]);
        $plan = InstallmentPlan::create([
            'sales_invoice_id' => $invoice->id, 'customer_id' => $this->customer->id, 'total_amount' => 3000, 'down_payment' => 0, 'financed_amount' => 3000,
            'remaining_amount' => 3000, 'penalty_enabled' => false, 'penalty_rate' => 0, 'status' => 'active', 'created_by' => $this->admin->id,
        ]);
        InstallmentSchedule::create(['installment_plan_id' => $plan->id, 'installment_no' => 1, 'due_date' => now()->toDateString(), 'due_amount' => 3000, 'paid_amount' => 0, 'status' => 'pending']);

        $id = $this->api()->withHeaders(['Idempotency-Key' => 'perf-1'])->postJson('/api/field/v1/payments', [
            'sales_invoice_id' => $invoice->id, 'customer_id' => $this->customer->id, 'amount' => '700.00', 'collected_at' => now()->toIso8601String(),
            'method_type' => 'cash', 'collector_employee_id' => $this->bob->id, 'field_receipt_no' => 'PA-0001',
        ])->assertCreated()->json('data.id');

        $payment = Payment::query()->findOrFail($id);
        $this->assertSame(Payment::SOURCE_FIELD_APP, $payment->source);
        $this->assertSame($this->branchA->id, (int) $payment->branch_id);
        $this->assertSame($this->bob->id, (int) $payment->referrer_employee_id);
        $this->assertSame($this->integration->id, (int) $payment->recorded_by);

        $bob = $this->api()->getJson($this->period('&employee_id='.$this->bob->id))->assertOk()->json('data');
        $this->assertSame('700.00', $bob['totals']['collections']['field_app']);
    }
}
