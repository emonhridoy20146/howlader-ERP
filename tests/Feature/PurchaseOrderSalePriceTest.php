<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Location;
use App\Models\Permission;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PurchaseOrderSalePriceTest extends TestCase
{
    use RefreshDatabase;

    private Location $warehouse;

    private Supplier $supplier;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->warehouse = Location::create(['code' => 'WH-SP', 'name' => 'Main WH', 'type' => 'warehouse', 'is_active' => true]);
        $this->supplier = Supplier::create(['name' => 'Supplier SP', 'phone' => '01700000000']);
        $this->product = Product::create([
            'sku' => 'SP-P-1', 'brand_id' => Brand::create(['name' => 'SP Brand'])->id,
            'category_id' => Category::create(['name' => 'SP Category'])->id, 'name' => 'Sale Price Fan',
            'warranty_months' => 0, 'default_purchase_price' => 1350, 'default_sale_price' => 1850,
            'reorder_level' => 0, 'unit_of_measure' => 'unit', 'is_serialized' => false, 'is_active' => true,
        ]);
    }

    public function test_sale_price_typed_on_po_line_updates_product_and_is_audited(): void
    {
        $admin = User::factory()->admin()->create(['is_active' => true]);

        $this->actingAs($admin)->get(route('purchase-orders.create'))->assertOk()->assertSee('data-key="sale_price"', false);

        $this->actingAs($admin)->post(route('purchase-orders.store'), $this->payload('1999.50'))
            ->assertRedirect(route('purchase-orders.index'))
            ->assertSessionHasNoErrors();

        $this->assertSame(1, PurchaseOrder::query()->count());
        $this->assertEquals(1999.50, (float) $this->product->fresh()->default_sale_price);
        $this->assertTrue(AuditLog::query()->where('action', 'product.price_changed')->exists());
    }

    public function test_empty_or_unchanged_sale_price_leaves_product_alone(): void
    {
        $admin = User::factory()->admin()->create(['is_active' => true]);

        $this->actingAs($admin)->post(route('purchase-orders.store'), $this->payload(''))->assertSessionHasNoErrors();
        $this->actingAs($admin)->post(route('purchase-orders.store'), $this->payload('1850'))->assertSessionHasNoErrors();

        $this->assertEquals(1850, (float) $this->product->fresh()->default_sale_price);
        $this->assertFalse(AuditLog::query()->where('action', 'product.price_changed')->exists());
    }

    public function test_user_without_product_update_permission_cannot_change_sale_price(): void
    {
        $role = Role::create(['name' => 'Warehouse', 'slug' => 'wh-sp-'.random_int(1000, 99999)]);
        $role->permissions()->sync(Permission::query()->whereIn('slug', [
            'purchase-order.view-any', 'purchase-order.view', 'purchase-order.create',
        ])->pluck('id'));
        $user = User::factory()->create(['role' => 'sales', 'is_active' => true]);
        $user->roles()->sync([$role->id]);
        $user->accessibleLocations()->sync([$this->warehouse->id]);

        $this->actingAs($user)->get(route('purchase-orders.create'))->assertOk()->assertDontSee('data-key="sale_price"', false);

        $this->actingAs($user)->post(route('purchase-orders.store'), $this->payload('2500', '1500'))->assertSessionHasNoErrors();

        $this->assertSame(1, PurchaseOrder::query()->count());
        $this->assertEquals(1850, (float) $this->product->fresh()->default_sale_price);
        $this->assertEquals(1350, (float) $this->product->fresh()->default_purchase_price);
        $this->assertEquals(1500, (float) PurchaseOrder::query()->firstOrFail()->lines()->value('unit_cost'));
    }

    public function test_changed_unit_cost_updates_product_purchase_price(): void
    {
        $admin = User::factory()->admin()->create(['is_active' => true]);

        $this->actingAs($admin)->post(route('purchase-orders.store'), $this->payload('', '1400'))->assertSessionHasNoErrors();

        $fresh = $this->product->fresh();
        $this->assertEquals(1400, (float) $fresh->default_purchase_price);
        $this->assertEquals(1850, (float) $fresh->default_sale_price);
        $log = AuditLog::query()->where('action', 'product.price_changed')->firstOrFail();
        $this->assertEquals(1350, (float) $log->before_snapshot['default_purchase_price']);
        $this->assertEquals(1400, (float) $log->after_snapshot['default_purchase_price']);
    }

    public function test_editing_a_draft_po_updates_prices_only_when_the_user_changed_them(): void
    {
        $admin = User::factory()->admin()->create(['is_active' => true]);
        $this->actingAs($admin)->post(route('purchase-orders.store'), $this->payload('', '1400'))->assertSessionHasNoErrors();
        $po = PurchaseOrder::query()->with('lines')->firstOrFail();
        $lineId = $po->lines->first()->id;

        // Product price moves on elsewhere; saving the old draft untouched must not pull it back.
        $this->product->fresh()->update(['default_purchase_price' => 1500]);
        $this->actingAs($admin)->get(route('purchase-orders.edit', $po))->assertOk()->assertSee('data-key="sale_price"', false);
        $this->actingAs($admin)->put(route('purchase-orders.update', $po), $this->editPayload($lineId, '1400', '1850'))->assertSessionHasNoErrors();
        $this->assertEquals(1500, (float) $this->product->fresh()->default_purchase_price);

        // User edits cost and sale price on the draft: both reach the product.
        $this->actingAs($admin)->put(route('purchase-orders.update', $po), $this->editPayload($lineId, '1450', '2100'))->assertSessionHasNoErrors();
        $fresh = $this->product->fresh();
        $this->assertEquals(1450, (float) $fresh->default_purchase_price);
        $this->assertEquals(2100, (float) $fresh->default_sale_price);
        $this->assertEquals(1450, (float) $po->lines()->value('unit_cost'));
    }

    private function editPayload(int $lineId, string $unitCost, string $salePrice): array
    {
        return [
            'supplier_id' => $this->supplier->id,
            'destination_location_id' => $this->warehouse->id,
            'ordered_at' => now()->toDateString(),
            'lines' => [[
                'id' => $lineId,
                'product_id' => $this->product->id,
                'qty_ordered' => 2,
                'unit_cost' => $unitCost,
                'sale_price' => $salePrice,
            ]],
        ];
    }

    private function payload(string $salePrice, string $unitCost = '1350'): array
    {
        return [
            'supplier_id' => $this->supplier->id,
            'destination_location_id' => $this->warehouse->id,
            'ordered_at' => now()->toDateString(),
            'lines' => [[
                'product_id' => $this->product->id,
                'qty_ordered' => 2,
                'unit_cost' => $unitCost,
                'sale_price' => $salePrice,
            ]],
        ];
    }
}
