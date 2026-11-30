<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuditLogPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_sees_audit_log_with_filters(): void
    {
        $admin = User::factory()->admin()->create(['is_active' => true]);
        AuditLog::create(['actor_user_id' => $admin->id, 'action' => 'purchase_order.approved', 'entity_type' => 'App\\Models\\PurchaseOrder', 'entity_id' => 7, 'after_snapshot' => ['po_number' => 'PO-AUD-7'], 'created_at' => now()]);
        AuditLog::create(['actor_user_id' => $admin->id, 'action' => 'transfer.approved', 'entity_type' => 'StockTransfer', 'entity_id' => 8, 'after_snapshot' => ['note' => 'TRF-AUD-8'], 'created_at' => now()->subMonths(3)]);

        $this->actingAs($admin)->get(route('audit-logs.index', ['preset' => 'today', 'category' => 'purchase']))
            ->assertOk()
            ->assertSee('PO-AUD-7')
            ->assertDontSee('TRF-AUD-8');
    }

    public function test_non_admin_is_refused(): void
    {
        $user = User::factory()->create(['role' => 'sales', 'is_active' => true]);

        $this->actingAs($user)->get(route('audit-logs.index'))->assertForbidden();
    }

    public function test_login_and_price_change_are_logged(): void
    {
        $admin = User::factory()->admin()->create(['is_active' => true, 'email' => 'audit@example.test']);

        $this->post(route('login'), ['email' => 'audit@example.test', 'password' => 'password'])->assertRedirect();
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.login', 'actor_user_id' => $admin->id]);

        $product = Product::create([
            'sku' => 'AUD-P', 'brand_id' => Brand::create(['name' => 'B'])->id, 'category_id' => Category::create(['name' => 'C'])->id,
            'name' => 'Audit product', 'warranty_months' => 0, 'default_purchase_price' => 100, 'default_sale_price' => 150,
            'reorder_level' => 0, 'unit_of_measure' => 'unit', 'is_serialized' => false, 'is_active' => true,
        ]);
        $product->update(['default_sale_price' => 175]);

        $log = AuditLog::query()->where('action', 'product.price_changed')->first();
        $this->assertNotNull($log);
        $this->assertEquals(150, $log->before_snapshot['default_sale_price']);
        $this->assertEquals(175, $log->after_snapshot['default_sale_price']);
    }
}
