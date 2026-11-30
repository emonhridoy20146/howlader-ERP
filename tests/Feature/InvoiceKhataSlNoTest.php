<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Location;
use App\Models\Product;
use App\Models\SalesInvoice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InvoiceKhataSlNoTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Location $branch;

    private Customer $customer;

    private Employee $referrer;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Location::create(['code' => 'KH-BR-1', 'name' => 'Khata Branch', 'type' => 'branch', 'is_active' => true]);
        $this->admin = User::factory()->admin()->create(['is_active' => true, 'branch_id' => $this->branch->id]);
        $this->customer = Customer::create(['customer_code' => 'C-KH-1', 'name' => 'Khata Customer', 'phone' => '01700001111', 'is_active' => true]);
        $this->referrer = Employee::create([
            'employee_code' => 'EMP-KH-1', 'first_name' => 'Ref', 'last_name' => 'Erer',
            'joining_date' => now()->subYear()->toDateString(), 'employment_status' => 'active', 'is_active' => true,
        ]);
        $this->product = Product::create([
            'sku' => 'KH-P-1', 'brand_id' => Brand::create(['name' => 'KH Brand'])->id,
            'category_id' => Category::create(['name' => 'KH Category'])->id, 'name' => 'Khata Product',
            'warranty_months' => 0, 'default_purchase_price' => 100, 'default_sale_price' => 150,
            'reorder_level' => 0, 'unit_of_measure' => 'unit', 'is_serialized' => false, 'is_active' => true,
        ]);
    }

    public function test_credit_sale_requires_khata_sl_no(): void
    {
        $this->actingAs($this->admin)
            ->post(route('sales.invoices.store'), $this->payload('credit', ''))
            ->assertSessionHasErrors('khata_sl_no');
    }

    public function test_installment_sale_requires_khata_sl_no(): void
    {
        $this->actingAs($this->admin)
            ->post(route('sales.invoices.store'), $this->payload('installment', '   '))
            ->assertSessionHasErrors('khata_sl_no');
    }

    public function test_cash_sale_does_not_need_khata_sl_no(): void
    {
        $this->actingAs($this->admin)
            ->post(route('sales.invoices.store'), $this->payload('default', ''))
            ->assertSessionDoesntHaveErrors('khata_sl_no');
    }

    public function test_khata_sl_no_must_be_unique_within_a_branch(): void
    {
        $this->makeInvoice($this->branch, 'credit', 'K-100');

        $this->actingAs($this->admin)
            ->post(route('sales.invoices.store'), $this->payload('credit', ' K-100 '))
            ->assertSessionHasErrors('khata_sl_no');
    }

    public function test_same_khata_sl_no_is_allowed_on_another_branch(): void
    {
        $other = Location::create(['code' => 'KH-BR-2', 'name' => 'Other Branch', 'type' => 'branch', 'is_active' => true]);
        $this->makeInvoice($other, 'credit', 'K-100');

        $this->actingAs($this->admin)
            ->post(route('sales.invoices.store'), $this->payload('credit', 'K-100'))
            ->assertSessionDoesntHaveErrors('khata_sl_no');
    }

    public function test_soft_deleted_invoice_does_not_block_reuse(): void
    {
        $this->makeInvoice($this->branch, 'credit', 'K-200')->delete();

        $this->actingAs($this->admin)
            ->post(route('sales.invoices.store'), $this->payload('credit', 'K-200'))
            ->assertSessionDoesntHaveErrors('khata_sl_no');
    }

    public function test_khata_sl_no_longer_than_50_characters_is_rejected(): void
    {
        $this->actingAs($this->admin)
            ->post(route('sales.invoices.store'), $this->payload('credit', str_repeat('9', 51)))
            ->assertSessionHasErrors('khata_sl_no');
    }

    public function test_index_search_finds_invoice_by_khata_sl_no_and_shows_it(): void
    {
        $this->makeInvoice($this->branch, 'installment', 'KH-7788');
        $this->makeInvoice($this->branch, 'credit', 'KH-1234');

        $this->actingAs($this->admin)
            ->get(route('sales.invoices.index', ['q' => 'KH-7788']))
            ->assertOk()
            ->assertSee('KH-7788')
            ->assertDontSee('KH-1234');
    }

    public function test_show_page_displays_khata_sl_no(): void
    {
        $invoice = $this->makeInvoice($this->branch, 'credit', 'KH-5555');

        $this->actingAs($this->admin)
            ->get(route('sales.invoices.show', $invoice))
            ->assertOk()
            ->assertSee('Khata SL No.')
            ->assertSee('KH-5555');
    }

    public function test_branch_staff_can_edit_khata_on_installment_invoice_and_it_is_audited(): void
    {
        $invoice = $this->makeInvoice($this->branch, 'installment', 'K-OLD');
        $invoice->update(['status' => 'active']);
        $staff = $this->branchStaff($this->branch);

        $this->actingAs($staff)->get(route('sales.invoices.show', $invoice))->assertOk()->assertSee('khata-sl-no-edit', false);

        $this->actingAs($staff)
            ->patch(route('sales.invoices.khata-sl-no', $invoice), ['khata_sl_no' => ' K-NEW '])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame('K-NEW', $invoice->fresh()->khata_sl_no);
        $log = \App\Models\AuditLog::query()->where('action', 'sales_invoice.khata_sl_no_changed')->firstOrFail();
        $this->assertSame('K-OLD', $log->before_snapshot['khata_sl_no']);
        $this->assertSame('K-NEW', $log->after_snapshot['khata_sl_no']);
        $this->assertSame($staff->id, (int) $log->actor_user_id);
    }

    public function test_khata_edit_rejects_duplicates_and_non_installment_and_other_branch(): void
    {
        $this->makeInvoice($this->branch, 'installment', 'K-TAKEN');
        $invoice = $this->makeInvoice($this->branch, 'installment', 'K-MINE');
        $cash = $this->makeInvoice($this->branch, 'default', 'K-CASH');
        $staff = $this->branchStaff($this->branch);

        $this->actingAs($staff)->patch(route('sales.invoices.khata-sl-no', $invoice), ['khata_sl_no' => 'K-TAKEN'])
            ->assertSessionHasErrors('khata_sl_no');
        $this->actingAs($staff)->patch(route('sales.invoices.khata-sl-no', $cash), ['khata_sl_no' => 'K-X'])
            ->assertSessionHasErrors('khata_sl_no');
        $this->assertSame('K-CASH', $cash->fresh()->khata_sl_no);
        $this->assertSame('K-MINE', $invoice->fresh()->khata_sl_no);

        $other = Location::create(['code' => 'KH-BR-3', 'name' => 'Far Branch', 'type' => 'branch', 'is_active' => true]);
        $this->actingAs($this->branchStaff($other))->patch(route('sales.invoices.khata-sl-no', $invoice), ['khata_sl_no' => 'K-Z'])
            ->assertForbidden();
        $this->assertSame('K-MINE', $invoice->fresh()->khata_sl_no);
    }

    public function test_staff_can_edit_khata_only_once_but_admin_any_time(): void
    {
        $invoice = $this->makeInvoice($this->branch, 'installment', 'K-1');
        $staff = $this->branchStaff($this->branch);

        $this->actingAs($staff)->patch(route('sales.invoices.khata-sl-no', $invoice), ['khata_sl_no' => 'K-2'])->assertSessionHasNoErrors();
        $this->actingAs($staff)->patch(route('sales.invoices.khata-sl-no', $invoice), ['khata_sl_no' => 'K-3'])->assertSessionHasErrors('khata_sl_no');
        $this->assertSame('K-2', $invoice->fresh()->khata_sl_no);

        $this->actingAs($staff)->get(route('sales.invoices.show', $invoice))->assertOk()
            ->assertSee('Edited once · admin only')->assertDontSee('khata-sl-no-edit', false);

        $this->actingAs($this->admin)->patch(route('sales.invoices.khata-sl-no', $invoice), ['khata_sl_no' => 'K-4'])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->patch(route('sales.invoices.khata-sl-no', $invoice), ['khata_sl_no' => 'K-5'])->assertSessionHasNoErrors();
        $this->assertSame('K-5', $invoice->fresh()->khata_sl_no);
    }

    public function test_staff_can_edit_khata_on_credit_invoice_once(): void
    {
        $credit = $this->makeInvoice($this->branch, 'credit', 'C-OLD');
        $this->makeInvoice($this->branch, 'installment', 'C-TAKEN');
        $staff = $this->branchStaff($this->branch);

        $this->actingAs($staff)->get(route('sales.invoices.show', $credit))->assertOk()->assertSee('khata-sl-no-edit', false);
        $this->actingAs($staff)->patch(route('sales.invoices.khata-sl-no', $credit), ['khata_sl_no' => 'C-TAKEN'])
            ->assertSessionHasErrors('khata_sl_no');
        $this->actingAs($staff)->patch(route('sales.invoices.khata-sl-no', $credit), ['khata_sl_no' => 'C-NEW'])
            ->assertSessionHasNoErrors();
        $this->assertSame('C-NEW', $credit->fresh()->khata_sl_no);

        $this->actingAs($staff)->patch(route('sales.invoices.khata-sl-no', $credit), ['khata_sl_no' => 'C-AGAIN'])
            ->assertSessionHasErrors('khata_sl_no');
        $this->actingAs($staff)->get(route('sales.invoices.show', $credit))->assertSee('Edited once · admin only');
        $this->assertSame(1, \App\Models\AuditLog::query()->where('action', 'sales_invoice.khata_sl_no_changed')->count());
    }

    public function test_print_page_title_has_invoice_number_and_customer_name_for_pdf_file_name(): void
    {
        $invoice = $this->makeInvoice($this->branch, 'credit', 'K-PRINT');
        $invoice->forceFill(['invoice_number' => 'INV-PRINT-1'])->save();
        $this->customer->update(['name' => 'Rahim / Store']);

        $this->actingAs($this->admin)->get(route('sales.invoices.print', $invoice))
            ->assertOk()
            ->assertSee('<title>Invoice INV-PRINT-1 - Rahim Store</title>', false);
    }

    private function branchStaff(Location $branch): User
    {
        $role = \App\Models\Role::create(['name' => 'Branch staff', 'slug' => 'kh-staff-'.random_int(1000, 99999)]);
        $role->permissions()->sync(\App\Models\Permission::query()->whereIn('slug', ['sales-invoice.view-any', 'sales-invoice.view'])->pluck('id'));
        $user = User::factory()->create(['role' => 'sales', 'is_active' => true, 'branch_id' => $branch->id]);
        $user->roles()->sync([$role->id]);
        $user->accessibleLocations()->sync([$branch->id]);

        return $user->fresh();
    }

    private function payload(string $saleType, string $khata): array
    {
        return [
            'invoice_date' => now()->toDateString(),
            'branch_id' => $this->branch->id,
            'customer_id' => $this->customer->id,
            'referrer_id' => $this->referrer->id,
            'sale_type' => $saleType,
            'khata_sl_no' => $khata,
            'credit_due_date' => now()->addDays(10)->toDateString(),
            'installment_down_payment' => 100,
            'installment_count' => 3,
            'installment_first_due_date' => now()->addMonth()->toDateString(),
            'installment_frequency' => 'monthly',
            'lines' => [['product_id' => $this->product->id, 'qty' => 1, 'unit_price' => 150]],
        ];
    }

    private function makeInvoice(Location $branch, string $saleType, string $khata): SalesInvoice
    {
        return SalesInvoice::query()->create([
            'invoice_date' => now()->toDateString(),
            'branch_id' => $branch->id,
            'customer_id' => $this->customer->id,
            'sale_type' => $saleType,
            'khata_sl_no' => $khata,
            'status' => 'draft',
            'subtotal' => 0,
            'discount_total' => 0,
            'tax_total' => 0,
            'grand_total' => 0,
            'amount_paid' => 0,
            'amount_due' => 0,
            'payment_status' => 'unpaid',
            'created_by' => $this->admin->id,
        ]);
    }
}
