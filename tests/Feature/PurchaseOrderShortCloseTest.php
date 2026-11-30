<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\GoodsReceipt;
use App\Models\Location;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\PurchaseOrderShortfall;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PurchaseOrderShortCloseTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private PurchaseOrder $po;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create(['is_active' => true]);
        $wh = Location::create(['code' => 'WH-SC', 'name' => 'WH SC', 'type' => 'warehouse', 'is_active' => true]);
        $supplier = Supplier::create(['name' => 'Short Supplier', 'phone' => '01700000002']);
        $brand = Brand::create(['name' => 'SC Brand']);
        $cat = Category::create(['name' => 'SC Cat']);
        $mk = fn (string $sku) => Product::create([
            'sku' => $sku, 'brand_id' => $brand->id, 'category_id' => $cat->id, 'name' => 'Product '.$sku,
            'warranty_months' => 0, 'default_purchase_price' => 100, 'default_sale_price' => 150,
            'reorder_level' => 0, 'unit_of_measure' => 'unit', 'is_serialized' => false, 'is_active' => true,
        ]);

        $this->po = PurchaseOrder::create([
            'po_number' => 'PO-SC-1', 'supplier_id' => $supplier->id, 'destination_location_id' => $wh->id,
            'status' => 'partially_received', 'ordered_at' => now()->toDateString(),
            'subtotal_amount' => 2000, 'discount_amount' => 200, 'tax_amount' => 0, 'additional_cost_amount' => 0, 'total_amount' => 1800,
            'created_by' => $this->admin->id,
        ]);
        PurchaseOrderLine::create(['purchase_order_id' => $this->po->id, 'product_id' => $mk('SC-A')->id, 'qty_ordered' => 10, 'qty_received' => 6, 'unit_cost' => 100, 'tax_amount' => 0, 'line_total' => 1000]);
        PurchaseOrderLine::create(['purchase_order_id' => $this->po->id, 'product_id' => $mk('SC-B')->id, 'qty_ordered' => 5, 'qty_received' => 0, 'unit_cost' => 200, 'tax_amount' => 0, 'line_total' => 1000]);
    }

    public function test_close_short_bills_only_received_items_and_records_claim(): void
    {
        $this->actingAs($this->admin)
            ->post(route('purchase-orders.close-short', $this->po), ['note' => 'Supplier out of stock'])
            ->assertRedirect();

        $po = $this->po->fresh(['lines', 'shortfalls']);
        $this->assertSame('received', $po->status);
        $this->assertEqualsWithDelta(600, (float) $po->subtotal_amount, 0.001);
        // Discount scales with what arrived: 200 × 600/2000 = 60.
        $this->assertEqualsWithDelta(60, (float) $po->discount_amount, 0.001);
        $this->assertEqualsWithDelta(540, (float) $po->total_amount, 0.001);
        $this->assertEqualsWithDelta(540, $po->amountDue(), 0.001);
        $this->assertCount(1, $po->lines);
        $this->assertSame(6, (int) $po->lines->first()->qty_ordered);

        $this->assertCount(2, $po->shortfalls);
        $this->assertEqualsWithDelta(1400, (float) $po->shortfalls->sum('short_value'), 0.001);
        $this->assertSame(['open'], $po->shortfalls->pluck('claim_status')->unique()->values()->all());
        $this->assertDatabaseHas('audit_logs', ['action' => 'purchase_order.closed_short', 'entity_id' => $po->id]);

        $this->actingAs($this->admin)->get(route('purchase-orders.show', $po))
            ->assertOk()
            ->assertSee('Short receipt · supplier claim');
    }

    public function test_claim_can_be_marked_settled(): void
    {
        $this->actingAs($this->admin)->post(route('purchase-orders.close-short', $this->po));
        $shortfall = PurchaseOrderShortfall::query()->firstOrFail();

        $this->actingAs($this->admin)
            ->patch(route('purchase-orders.shortfalls.update', [$this->po, $shortfall]), ['claim_status' => 'settled', 'settled_note' => 'Credit note 55'])
            ->assertRedirect();

        $this->assertSame('settled', $shortfall->fresh()->claim_status);
    }

    public function test_close_short_is_blocked_while_a_draft_receipt_exists(): void
    {
        GoodsReceipt::create([
            'grn_number' => 'GRN-SC-D', 'purchase_order_id' => $this->po->id, 'supplier_id' => $this->po->supplier_id,
            'location_id' => $this->po->destination_location_id, 'status' => 'draft', 'received_at' => now(), 'created_by' => $this->admin->id,
        ]);

        $this->actingAs($this->admin)->post(route('purchase-orders.close-short', $this->po))->assertRedirect();

        $this->assertSame('partially_received', $this->po->fresh()->status);
        $this->assertSame(0, PurchaseOrderShortfall::query()->count());
    }

    public function test_non_admin_cannot_close_short(): void
    {
        $user = User::factory()->create(['role' => 'sales', 'is_active' => true]);

        $this->actingAs($user)->post(route('purchase-orders.close-short', $this->po))->assertForbidden();
    }
}
