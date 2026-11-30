<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PurchaseOrderQuickProductTest extends TestCase
{
    use RefreshDatabase;

    public function test_po_new_product_modal_has_the_product_drawer_fields(): void
    {
        $admin = User::factory()->admin()->create(['is_active' => true]);
        Brand::create(['name' => 'QP Brand']);
        Category::create(['name' => 'QP Category']);

        $html = $this->actingAs($admin)->get(route('purchase-orders.create'))->assertOk()->getContent();
        $modal = substr($html, strpos($html, 'id="quick-product-modal"'));

        foreach (['name="sku"', 'name="barcode"', 'name="name"', 'name="model_number"', 'name="brand_id"', 'name="category_id"',
            'name="default_purchase_price"', 'name="default_sale_price"', 'name="maximum_deductible"', 'name="warranty_months"',
            'name="reorder_level"', 'name="unit_of_measure"', 'name="photo"', 'name="is_active"', 'name="description"',
            'Markup (on cost)', 'Margin (on sale)', 'Generate'] as $needle) {
            $this->assertStringContainsString($needle, $modal, "PO modal is missing {$needle}");
        }
    }

    public function test_po_edit_page_has_the_same_new_product_modal(): void
    {
        $admin = User::factory()->admin()->create(['is_active' => true]);
        $warehouse = \App\Models\Location::create(['code' => 'WH-QP', 'name' => 'QP WH', 'type' => 'warehouse', 'is_active' => true]);
        $po = \App\Models\PurchaseOrder::create([
            'po_number' => 'PO-QP-1', 'supplier_id' => \App\Models\Supplier::create(['name' => 'QP Supplier', 'phone' => '01700000000'])->id,
            'destination_location_id' => $warehouse->id, 'ordered_at' => now()->toDateString(), 'status' => 'draft',
            'subtotal_amount' => 0, 'discount_amount' => 0, 'tax_amount' => 0, 'additional_cost_amount' => 0,
            'additional_costs' => [], 'total_amount' => 0, 'created_by' => $admin->id,
        ]);

        $html = $this->actingAs($admin)->get(route('purchase-orders.edit', $po))->assertOk()->getContent();
        $this->assertStringContainsString('id="open-quick-product"', $html);
        $modal = substr($html, strpos($html, 'id="quick-product-modal"'));
        foreach (['name="sku"', 'name="maximum_deductible"', 'name="photo"', 'name="is_active"', 'name="description"', 'Markup (on cost)', 'Save &amp; add row'] as $needle) {
            $this->assertStringContainsString($needle, $modal, "PO edit modal is missing {$needle}");
        }
    }

    public function test_quick_store_saves_the_same_fields_as_the_drawer(): void
    {
        $admin = User::factory()->admin()->create(['is_active' => true]);

        $response = $this->actingAs($admin)->postJson(route('products.quick-store'), [
            'sku' => 'QP-1', 'barcode' => '', 'name' => 'Quick Fan', 'model_number' => 'QF-9',
            'brand_id' => Brand::create(['name' => 'QP Brand'])->id, 'category_id' => Category::create(['name' => 'QP Category'])->id,
            'default_purchase_price' => 1000, 'default_sale_price' => 1400, 'maximum_deductible' => 7.5,
            'warranty_months' => 12, 'reorder_level' => 3, 'unit_of_measure' => 'unit', 'is_active' => 1,
            'description' => 'Ceiling fan',
        ])->assertCreated()->assertJsonPath('product.maximum_deductible', 7.5);

        $product = Product::query()->findOrFail($response->json('product.id'));
        $this->assertSame('Ceiling fan', $product->description);
        $this->assertEquals(7.5, (float) $product->maximum_deductible);
        $this->assertSame(12, (int) $product->warranty_months);
        $this->assertSame(3, (int) $product->reorder_level);
        $this->assertTrue((bool) $product->is_serialized);
        $this->assertTrue((bool) $product->is_active);
        $this->assertNotEmpty($product->barcode);
    }

    public function test_quick_store_requires_the_same_fields_as_the_drawer(): void
    {
        $admin = User::factory()->admin()->create(['is_active' => true]);

        $this->actingAs($admin)->postJson(route('products.quick-store'), ['sku' => 'QP-2', 'name' => 'X'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['brand_id', 'category_id', 'default_purchase_price', 'default_sale_price', 'warranty_months', 'reorder_level', 'unit_of_measure']);
    }
}
