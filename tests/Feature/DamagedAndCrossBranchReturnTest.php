<?php

namespace Tests\Feature;

use App\Models\LedgerAccount;
use App\Models\Location;
use App\Models\Permission;
use App\Models\ReturnLine;
use App\Models\ReturnOrder;
use App\Models\Role;
use App\Models\SerialItem;
use App\Models\User;
use App\Support\LedgerAccountCodes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\SeedsReturnScenario;
use Tests\TestCase;

class DamagedAndCrossBranchReturnTest extends TestCase
{
    use RefreshDatabase;
    use SeedsReturnScenario;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([
            [LedgerAccountCodes::ACCOUNTS_RECEIVABLE, 'Accounts Receivable', 'asset'],
            [LedgerAccountCodes::SALES_REVENUE, 'Sales Revenue', 'revenue'],
        ] as [$code, $name, $type]) {
            LedgerAccount::query()->firstOrCreate(['code' => $code], ['name' => $name, 'type' => $type, 'is_system' => true, 'is_active' => true]);
        }
    }

    public function test_damaged_unit_is_kept_out_of_stock_and_rollback_still_works(): void
    {
        [$user, $returnOrder, , $serial] = $this->seedReturnScenario(200000);
        ReturnLine::query()->where('return_order_id', $returnOrder->id)->update(['resolution' => 'scrap', 'condition_notes' => 'Screen cracked']);

        $this->actingAs($user)->post(route('returns.resolve', $returnOrder), [
            'settlement_mode' => 'full',
            'refund_percentage' => 0,
            'pay_now_amount' => 0,
        ])->assertRedirect();

        $this->assertSame('damaged', $serial->fresh()->status);
        $this->assertDatabaseHas('stock_ledger', [
            'serial_item_id' => $serial->id, 'movement_type' => 'damage_out', 'quantity_delta' => -1,
            'reference_type' => 'ReturnOrder', 'reference_id' => $returnOrder->id,
        ]);

        $this->actingAs($user)->get(route('damaged-goods.index'))->assertOk()->assertSee('SN-001')->assertSee('RET-001');
        $this->actingAs($user)->get(route('damaged-goods.serial', $serial))->assertOk()->assertSee('returned · damaged');

        $this->actingAs($user)->post(route('returns.rollback', $returnOrder), ['rollback_notes' => 'Mistake'])
            ->assertRedirect(route('returns.show', $returnOrder));

        $this->assertSame('sold', $serial->fresh()->status);
        // No extra sale_issue: receive (+1) and damage (-1) already cancelled out.
        $this->assertDatabaseMissing('stock_ledger', [
            'serial_item_id' => $serial->id, 'movement_type' => 'sale_issue', 'reference_type' => ReturnOrder::class,
        ]);
    }

    public function test_condition_is_saved_from_the_item_form(): void
    {
        [$user, $returnOrder, , $serial] = $this->seedReturnScenario(200000);
        $lineId = (int) ReturnLine::query()->where('return_order_id', $returnOrder->id)->value('sales_invoice_line_id');

        $this->actingAs($user)->put(route('returns.items', $returnOrder), [
            'lines' => [$lineId => ['serials' => [$serial->id], 'damaged_serials' => [$serial->id], 'condition_note' => 'Dead on arrival']],
        ])->assertRedirect();

        $line = ReturnLine::query()->where('return_order_id', $returnOrder->id)->firstOrFail();
        $this->assertSame('scrap', $line->resolution);
        $this->assertSame('Dead on arrival', $line->condition_notes);
    }

    public function test_other_branch_takes_return_in_by_exact_invoice_number(): void
    {
        [, $existing, $wallet] = $this->seedReturnScenario(200000);
        $existing->returnLines()->delete();
        $existing->delete();
        $saleBranchId = (int) $existing->branch_id;
        $intake = Location::create(['code' => 'LOC-2', 'name' => 'Intake Branch', 'type' => 'branch', 'is_active' => true]);
        $staff = $this->returnStaff($intake);

        $lookup = $this->actingAs($staff)->getJson(route('returns.lookup.invoices', ['q' => 'INV-1001']))->assertOk();
        $this->assertTrue((bool) $lookup->json('invoices.0.cross_branch'));
        $this->assertSame('INV-1001', $lookup->json('invoices.0.lookup_key'));

        // Partial number: nothing from the other branch.
        $this->actingAs($staff)->getJson(route('returns.lookup.invoices', ['q' => 'INV-10']))->assertOk()->assertJsonCount(0, 'invoices');

        $invoiceId = (int) $lookup->json('invoices.0.id');
        $customerId = (int) $lookup->json('invoices.0.customer_id');

        // Without the lookup key it is refused.
        $this->actingAs($staff)->post(route('returns.store'), [
            'sales_invoice_id' => $invoiceId, 'customer_id' => $customerId, 'branch_id' => $intake->id, 'return_date' => now()->toDateString(),
        ])->assertSessionHasErrors('sales_invoice_id');

        $this->actingAs($staff)->post(route('returns.store'), [
            'sales_invoice_id' => $invoiceId, 'customer_id' => $customerId, 'branch_id' => $intake->id,
            'return_date' => now()->toDateString(), 'lookup_key' => 'INV-1001', 'reason' => 'Complaint',
        ])->assertRedirect();

        $return = ReturnOrder::query()->latest('id')->firstOrFail();
        $this->assertSame($saleBranchId, (int) $return->branch_id);
        $this->assertSame((int) $intake->id, (int) $return->intake_branch_id);

        $this->actingAs($staff)->get(route('returns.show', $return))->assertOk()->assertSee('Taken in at Intake Branch');
        $this->actingAs($staff)->get(route('returns.index'))->assertOk()->assertSee($return->return_number);

        // A refund from the sale branch's wallet is not allowed from the intake branch.
        $this->actingAs($staff)->post(route('returns.resolve', $return), [
            'settlement_mode' => 'full', 'refund_percentage' => 100, 'pay_now_amount' => 200000, 'wallet_id' => $wallet->id,
        ])->assertSessionHasErrors('refund_percentage');

        // "No refund" resolve is allowed, and the unit goes into the intake branch's stock.
        $this->actingAs($staff)->post(route('returns.resolve', $return), [
            'settlement_mode' => 'full', 'refund_percentage' => 0, 'pay_now_amount' => 0,
        ])->assertRedirect();

        $serial = SerialItem::query()->where('serial_number', 'SN-001')->firstOrFail();
        $this->assertSame('in_stock', $serial->status);
        $this->assertSame((int) $intake->id, (int) $serial->current_location_id);
    }

    private function returnStaff(Location $branch): User
    {
        $role = Role::create(['name' => 'Return desk', 'slug' => 'return-desk-'.random_int(1000, 99999)]);
        $role->permissions()->sync(Permission::query()->whereIn('slug', [
            'return-order.view-any', 'return-order.view', 'return-order.create', 'return-order.update', 'return-order.resolve',
        ])->pluck('id'));
        $user = User::factory()->create(['role' => 'sales', 'is_active' => true, 'branch_id' => $branch->id]);
        $user->roles()->sync([$role->id]);
        $user->accessibleLocations()->sync([$branch->id]);

        return $user->fresh();
    }
}
