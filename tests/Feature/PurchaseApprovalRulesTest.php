<?php

namespace Tests\Feature;

use App\Models\GoodsReceipt;
use App\Models\Location;
use App\Models\Permission;
use App\Models\PurchaseOrder;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PurchaseApprovalRulesTest extends TestCase
{
    use RefreshDatabase;

    private Location $warehouse;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->warehouse = Location::create(['code' => 'WH-PA', 'name' => 'Main WH', 'type' => 'warehouse', 'is_active' => true]);
        $this->supplier = Supplier::create(['name' => 'Supplier PA', 'phone' => '01700000000']);
    }

    public function test_staff_cannot_edit_an_approved_purchase_order(): void
    {
        $staff = $this->staff(['purchase-order.view-any', 'purchase-order.view', 'purchase-order.update']);

        $this->actingAs($staff)->get(route('purchase-orders.edit', $this->po('draft')))->assertOk();
        $this->actingAs($staff)->get(route('purchase-orders.edit', $this->po('approved')))->assertForbidden();
    }

    public function test_admin_can_edit_an_approved_purchase_order(): void
    {
        $admin = User::factory()->admin()->create(['is_active' => true]);

        $this->actingAs($admin)->get(route('purchase-orders.edit', $this->po('approved')))->assertOk();
    }

    public function test_approved_purchase_order_cannot_be_deleted_even_by_admin(): void
    {
        $admin = User::factory()->admin()->create(['is_active' => true]);
        $po = $this->po('approved');

        $this->actingAs($admin)->delete(route('purchase-orders.destroy', $po))->assertRedirect();
        $this->assertDatabaseHas('purchase_orders', ['id' => $po->id, 'status' => 'approved']);
    }

    public function test_draft_purchase_order_can_still_be_deleted(): void
    {
        $admin = User::factory()->admin()->create(['is_active' => true]);
        $po = $this->po('draft');

        $this->actingAs($admin)->delete(route('purchase-orders.destroy', $po))->assertRedirect(route('purchase-orders.index'));
        $this->assertDatabaseMissing('purchase_orders', ['id' => $po->id]);
    }

    public function test_admin_can_cancel_an_untouched_approved_purchase_order(): void
    {
        $admin = User::factory()->admin()->create(['is_active' => true]);
        $po = $this->po('approved');

        $this->actingAs($admin)->post(route('purchase-orders.cancel', $po))->assertRedirect();
        $this->assertSame('cancelled', $po->fresh()->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'purchase_order.cancelled', 'entity_id' => $po->id]);
    }

    public function test_staff_cannot_cancel_a_purchase_order(): void
    {
        $staff = $this->staff(['purchase-order.view-any', 'purchase-order.view', 'purchase-order.update', 'purchase-order.delete']);
        $po = $this->po('approved');

        $this->actingAs($staff)->post(route('purchase-orders.cancel', $po))->assertForbidden();
        $this->assertSame('approved', $po->fresh()->status);
    }

    public function test_staff_without_post_permission_cannot_post_goods_receipt(): void
    {
        $staff = $this->staff(['goods-receipt.view-any', 'goods-receipt.view', 'goods-receipt.update']);
        $grn = GoodsReceipt::create([
            'grn_number' => 'GRN-PA-1',
            'supplier_id' => $this->supplier->id,
            'location_id' => $this->warehouse->id,
            'status' => 'draft',
            'received_at' => now(),
            'created_by' => $staff->id,
        ]);

        $this->actingAs($staff)->post(route('goods-receipts.post', $grn))->assertForbidden();
        $this->assertSame('draft', $grn->fresh()->status);
    }

    /**
     * @param  list<string>  $permissions
     */
    private function staff(array $permissions): User
    {
        $role = Role::create(['name' => 'Purchase staff', 'slug' => 'purchase-staff-'.random_int(1000, 99999)]);
        $role->permissions()->sync(Permission::query()->whereIn('slug', $permissions)->pluck('id'));
        $user = User::factory()->create(['role' => 'sales', 'is_active' => true]);
        $user->roles()->sync([$role->id]);
        $user->accessibleLocations()->sync([$this->warehouse->id]);

        return $user->fresh();
    }

    private function po(string $status): PurchaseOrder
    {
        return PurchaseOrder::create([
            'po_number' => 'PO-PA-'.random_int(1000, 99999),
            'supplier_id' => $this->supplier->id,
            'destination_location_id' => $this->warehouse->id,
            'status' => $status,
            'ordered_at' => now()->toDateString(),
            'subtotal_amount' => 0,
            'discount_amount' => 0,
            'tax_amount' => 0,
            'total_amount' => 0,
            'created_by' => User::query()->value('id') ?? 1,
        ]);
    }
}
