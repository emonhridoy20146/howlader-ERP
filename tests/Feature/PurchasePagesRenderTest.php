<?php

namespace Tests\Feature;

use App\Models\GoodsReceipt;
use App\Models\Location;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PurchasePagesRenderTest extends TestCase
{
    use RefreshDatabase;

    public function test_purchase_and_invoice_pages_render_for_admin(): void
    {
        $admin = User::factory()->admin()->create(['is_active' => true]);
        $wh = Location::create(['code' => 'WH-R', 'name' => 'WH R', 'type' => 'warehouse', 'is_active' => true]);
        Location::create(['code' => 'BR-R', 'name' => 'BR R', 'type' => 'branch', 'is_active' => true]);
        $supplier = Supplier::create(['name' => 'Sup R', 'phone' => '01700000001']);
        $po = PurchaseOrder::create([
            'po_number' => 'PO-R-1', 'supplier_id' => $supplier->id, 'destination_location_id' => $wh->id, 'status' => 'approved',
            'ordered_at' => now()->toDateString(), 'subtotal_amount' => 0, 'discount_amount' => 0, 'tax_amount' => 0, 'total_amount' => 0,
            'created_by' => $admin->id,
        ]);
        $grn = GoodsReceipt::create([
            'grn_number' => 'GRN-R-1', 'supplier_id' => $supplier->id, 'location_id' => $wh->id, 'status' => 'draft',
            'received_at' => now(), 'created_by' => $admin->id,
        ]);

        $this->actingAs($admin)->get(route('purchase-orders.show', $po))->assertOk()->assertSee('Cancel PO')->assertDontSee('Delete PO');
        $this->actingAs($admin)->get(route('purchase-orders.create'))->assertOk()->assertSee('Reorder Level')->assertSee('Max line discount (%)');
        $this->actingAs($admin)->get(route('purchase-orders.edit', $po))->assertOk()->assertSee('Use current price');
        $this->actingAs($admin)->get(route('goods-receipts.index'))->assertOk()->assertSee('Approve &amp; post', false);
        $this->actingAs($admin)->get(route('goods-receipts.show', $grn))->assertOk()->assertSee('Awaiting approval');
        $this->actingAs($admin)->get(route('sales.invoices.create'))->assertOk()->assertSee('customer-insight', false);
    }
}
