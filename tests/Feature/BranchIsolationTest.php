<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Location;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SalesInvoice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BranchIsolationTest extends TestCase
{
    use RefreshDatabase;

    private Location $branchA;

    private Location $branchB;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branchA = Location::create(['code' => 'ISO-A', 'name' => 'Branch Alpha', 'type' => 'branch', 'is_active' => true]);
        $this->branchB = Location::create(['code' => 'ISO-B', 'name' => 'Branch Beta', 'type' => 'branch', 'is_active' => true]);
        $this->customer = Customer::create(['customer_code' => 'C-ISO-1', 'name' => 'Iso Customer', 'phone' => '01711112222', 'id_number' => '1234567890', 'is_active' => true]);
    }

    public function test_branch_user_cannot_open_another_branch_invoice(): void
    {
        $user = $this->branchUser([$this->branchA->id]);
        $other = $this->invoice($this->branchB, 'INV-ISO-B');

        $this->actingAs($user)->get(route('sales.invoices.show', $other))->assertForbidden();
        $this->actingAs($user)->get(route('sales.invoices.print', $other))->assertForbidden();
    }

    public function test_branch_user_can_open_own_branch_invoice(): void
    {
        $user = $this->branchUser([$this->branchA->id]);
        $own = $this->invoice($this->branchA, 'INV-ISO-A');

        $this->actingAs($user)->get(route('sales.invoices.show', $own))->assertOk();
    }

    public function test_invoice_list_only_shows_assigned_branches(): void
    {
        $user = $this->branchUser([$this->branchA->id]);
        $this->invoice($this->branchA, 'INV-ISO-A');
        $this->invoice($this->branchB, 'INV-ISO-B');

        $this->actingAs($user)->get(route('sales.invoices.index'))
            ->assertOk()
            ->assertSee('INV-ISO-A')
            ->assertDontSee('INV-ISO-B');
    }

    public function test_user_without_branch_sees_no_invoices(): void
    {
        $user = $this->branchUser([]);
        $this->invoice($this->branchA, 'INV-ISO-A');

        $this->actingAs($user)->get(route('sales.invoices.index'))
            ->assertOk()
            ->assertDontSee('INV-ISO-A');
    }

    public function test_accountant_sees_every_branch(): void
    {
        $role = Role::query()->firstOrCreate(['slug' => 'accountant'], ['name' => 'Accountant']);
        $role->permissions()->syncWithoutDetaching(Permission::query()->whereIn('slug', ['sales-invoice.view-any', 'sales-invoice.view'])->pluck('id'));
        $user = User::factory()->create(['role' => 'sales', 'is_active' => true]);
        $user->roles()->sync([$role->id]);
        $other = $this->invoice($this->branchB, 'INV-ISO-B');

        $this->actingAs($user)->get(route('sales.invoices.show', $other))->assertOk();
    }

    public function test_multi_select_filters(): void
    {
        $admin = User::factory()->admin()->create(['is_active' => true]);
        $this->invoice($this->branchA, 'INV-F-CREDIT', 'credit', 'partial');
        $this->invoice($this->branchA, 'INV-F-INST', 'installment', 'unpaid');
        $this->invoice($this->branchA, 'INV-F-CASH', 'default', 'paid');

        $this->actingAs($admin)
            ->get(route('sales.invoices.index', ['sale_type' => ['credit', 'installment'], 'payment_status' => ['partial', 'unpaid']]))
            ->assertOk()
            ->assertSee('INV-F-CREDIT')
            ->assertSee('INV-F-INST')
            ->assertDontSee('INV-F-CASH');

        // A single value (old links) still works.
        $this->actingAs($admin)
            ->get(route('sales.invoices.index', ['sale_type' => 'default']))
            ->assertOk()
            ->assertSee('INV-F-CASH')
            ->assertDontSee('INV-F-CREDIT');
    }

    public function test_customer_insight_shows_other_branch_totals_without_invoice_numbers(): void
    {
        $user = $this->branchUser([$this->branchA->id]);
        $this->invoice($this->branchB, 'INV-SECRET-B', 'credit', 'unpaid', 500, now()->subDays(3)->toDateString());

        $response = $this->actingAs($user)
            ->getJson(route('sales.invoices.customer-insight', ['phone' => '+8801711112222']))
            ->assertOk()
            ->assertJsonPath('matches.0.purchases.due', 500)
            ->assertJsonPath('matches.0.purchases.overdue', 500)
            ->assertJsonPath('matches.0.purchases.branches.0.branch', 'Branch Beta');

        $this->assertStringNotContainsString('INV-SECRET-B', $response->getContent());
    }

    public function test_customer_insight_needs_a_complete_number(): void
    {
        $user = $this->branchUser([$this->branchA->id]);

        $this->actingAs($user)
            ->getJson(route('sales.invoices.customer-insight', ['phone' => '0171111']))
            ->assertOk()
            ->assertJsonCount(0, 'matches');

        $this->actingAs($user)
            ->getJson(route('sales.invoices.customer-insight', ['nid' => '1234567890']))
            ->assertOk()
            ->assertJsonPath('matches.0.customer.name', 'Iso Customer');
    }

    public function test_guarantor_insight_lists_guaranteed_customers(): void
    {
        $user = $this->branchUser([$this->branchA->id]);
        $borrower = Customer::create(['customer_code' => 'C-ISO-2', 'name' => 'Borrower', 'phone' => '01799998888', 'is_active' => true]);
        $inv = $this->invoice($this->branchB, 'INV-G-1', 'credit', 'unpaid', 300, now()->subDay()->toDateString(), $borrower);
        $inv->update(['guarantor_id' => $this->customer->id]);

        $this->actingAs($user)
            ->getJson(route('sales.invoices.customer-insight', ['customer_id' => $this->customer->id]))
            ->assertOk()
            ->assertJsonPath('matches.0.guarantees.count', 1)
            ->assertJsonPath('matches.0.guarantees.overdue', 300)
            ->assertJsonPath('matches.0.guarantees.customers.0.name', 'Borrower');
    }

    /**
     * @param  list<int>  $branchIds
     */
    private function branchUser(array $branchIds): User
    {
        $role = Role::create(['name' => 'Branch sales', 'slug' => 'branch-sales-'.random_int(1000, 99999)]);
        $role->permissions()->sync(Permission::query()->whereIn('slug', [
            'sales-invoice.view-any', 'sales-invoice.view', 'sales-invoice.print', 'sales-invoice.create',
        ])->pluck('id'));

        $user = User::factory()->create(['role' => 'sales', 'is_active' => true, 'branch_id' => $branchIds[0] ?? null]);
        $user->roles()->sync([$role->id]);
        $user->accessibleLocations()->sync($branchIds);

        return $user->fresh();
    }

    private function invoice(Location $branch, string $number, string $saleType = 'default', string $paymentStatus = 'unpaid', float $due = 0, ?string $creditDue = null, ?Customer $customer = null): SalesInvoice
    {
        return SalesInvoice::query()->create([
            'invoice_number' => $number,
            'invoice_date' => now()->toDateString(),
            'branch_id' => $branch->id,
            'customer_id' => ($customer ?? $this->customer)->id,
            'sale_type' => $saleType,
            'status' => 'posted',
            'subtotal' => $due,
            'discount_total' => 0,
            'tax_total' => 0,
            'grand_total' => $due,
            'amount_paid' => 0,
            'amount_due' => $due,
            'payment_status' => $paymentStatus,
            'credit_due_date' => $creditDue,
            'created_by' => User::query()->value('id') ?? 1,
        ]);
    }
}
