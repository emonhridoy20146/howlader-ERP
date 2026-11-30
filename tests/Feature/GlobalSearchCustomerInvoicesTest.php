<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Customer;
use App\Models\InstallmentPlan;
use App\Models\InstallmentSchedule;
use App\Models\Location;
use App\Models\Product;
use App\Models\SalesInvoice;
use App\Models\SalesInvoiceLine;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GlobalSearchCustomerInvoicesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Location $branch;

    private Customer $customer;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Location::create(['code' => 'GS-BR', 'name' => 'Search Branch', 'type' => 'branch', 'is_active' => true]);
        $this->admin = User::factory()->admin()->create(['is_active' => true]);
        $this->customer = Customer::create(['customer_code' => 'GS-CODE-77', 'name' => 'Zebulon Searchman', 'phone' => '01711112222', 'is_active' => true]);
        $this->product = Product::create([
            'sku' => 'GS-P-1', 'brand_id' => Brand::create(['name' => 'GS Brand'])->id,
            'category_id' => Category::create(['name' => 'GS Category'])->id, 'name' => 'Glow Ceiling Fan',
            'warranty_months' => 0, 'default_purchase_price' => 100, 'default_sale_price' => 150,
            'reorder_level' => 0, 'unit_of_measure' => 'unit', 'is_serialized' => false, 'is_active' => true,
        ]);
    }

    public function test_live_search_lists_customer_invoices_with_type_amounts_and_no_code(): void
    {
        $this->invoice('GS-PAID', 'default', 1200, 0, now()->subDays(30));
        $this->invoice('GS-CREDIT', 'credit', 5000, 4000, now()->subDays(20), now()->subDays(5));
        $inst = $this->invoice('GS-INST', 'installment', 9000, 6000, now()->subDays(10));
        $plan = InstallmentPlan::create([
            'sales_invoice_id' => $inst->id, 'customer_id' => $this->customer->id, 'total_amount' => 9000,
            'down_payment' => 3000, 'financed_amount' => 6000, 'remaining_amount' => 6000, 'status' => 'active', 'created_by' => $this->admin->id,
        ]);
        InstallmentSchedule::create(['installment_plan_id' => $plan->id, 'installment_no' => 1, 'due_date' => now()->subDays(3), 'due_amount' => 2000, 'paid_amount' => 500, 'status' => 'partially_paid']);
        InstallmentSchedule::create(['installment_plan_id' => $plan->id, 'installment_no' => 2, 'due_date' => now()->addMonth(), 'due_amount' => 4000, 'paid_amount' => 0, 'status' => 'pending']);
        $this->invoice('GS-OLD', 'default', 800, 0, now()->subDays(60));

        $groups = $this->actingAs($this->admin)->getJson(route('search.live', ['q' => 'Zebulon']))->assertOk()->json('groups');
        $customer = collect(collect($groups)->firstWhere('label', 'Customers')['items'])->firstWhere('title', 'Zebulon Searchman');

        $this->assertStringNotContainsString('GS-CODE-77', $customer['subtitle']);
        $this->assertStringContainsString('01711112222', $customer['subtitle']);

        // Unpaid first (newest first), then paid; 3 shown, the rest counted.
        $this->assertSame(['GS-INST', 'GS-CREDIT', 'GS-PAID'], array_column($customer['invoices'], 'number'));
        $this->assertSame(1, $customer['moreInvoices']);

        [$installment, $credit, $paid] = $customer['invoices'];
        $this->assertSame('Installment', $installment['type_label']);
        $this->assertSame('Total 9,000.00 · Due 6,000.00 · Overdue 1,500.00', $installment['amounts']);
        $this->assertSame('Credit', $credit['type_label']);
        $this->assertSame('Total 5,000.00 · Due 4,000.00 · Overdue 4,000.00', $credit['amounts']);
        $this->assertSame('overdue', $credit['state']);
        $this->assertSame('Cash', $paid['type_label']);
        $this->assertSame('Total 1,200.00 · Paid', $paid['amounts']);
        $this->assertSame('Glow Ceiling Fan', $paid['products']);
    }

    public function test_full_search_page_lists_all_customer_invoices_and_hides_code(): void
    {
        foreach (['A', 'B', 'C', 'D'] as $i => $suffix) {
            $this->invoice('GS-FULL-'.$suffix, 'default', 1000, 0, now()->subDays($i + 1));
        }

        $this->actingAs($this->admin)->get(route('search', ['q' => 'Zebulon']))
            ->assertOk()
            ->assertSee('GS-FULL-A')->assertSee('GS-FULL-D')
            ->assertSee('Total 1,000.00 · Paid')
            ->assertSee('Glow Ceiling Fan')
            ->assertDontSee('GS-CODE-77');
    }

    private function invoice(string $number, string $type, float $total, float $due, $date, $creditDue = null): SalesInvoice
    {
        $invoice = SalesInvoice::query()->create([
            'invoice_number' => $number, 'invoice_date' => $date->toDateString(), 'branch_id' => $this->branch->id,
            'customer_id' => $this->customer->id, 'sale_type' => $type, 'status' => $type === 'installment' ? 'active' : 'posted',
            'subtotal' => $total, 'discount_total' => 0, 'tax_total' => 0, 'grand_total' => $total,
            'amount_paid' => $total - $due, 'amount_due' => $due, 'payment_status' => $due > 0 ? 'partial' : 'paid',
            'credit_due_date' => $creditDue?->toDateString(), 'created_by' => $this->admin->id,
        ]);
        SalesInvoiceLine::create(['sales_invoice_id' => $invoice->id, 'product_id' => $this->product->id, 'qty' => 1, 'unit_price' => $total, 'line_total' => $total, 'warranty_months_snapshot' => 0]);

        return $invoice;
    }
}
