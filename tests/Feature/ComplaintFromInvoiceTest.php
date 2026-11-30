<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SalesInvoiceLine;
use App\Models\SerialItem;
use App\Models\ServiceJob;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\SeedsReturnScenario;
use Tests\TestCase;

class ComplaintFromInvoiceTest extends TestCase
{
    use RefreshDatabase;
    use SeedsReturnScenario;

    private Location $intake;

    private User $staff;

    private SalesInvoiceLine $line;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedReturnScenario(200000);
        $this->line = SalesInvoiceLine::query()->firstOrFail();

        $this->intake = Location::create(['code' => 'LOC-C', 'name' => 'Complaint Branch', 'type' => 'branch', 'is_active' => true]);
        $role = Role::create(['name' => 'Service desk', 'slug' => 'service-desk-'.random_int(1000, 99999)]);
        $role->permissions()->sync(Permission::query()->whereIn('slug', [
            'service-job.view-any', 'service-job.view', 'service-job.create', 'service-job.update',
        ])->pluck('id'));
        $this->staff = User::factory()->create(['role' => 'sales', 'is_active' => true, 'branch_id' => $this->intake->id]);
        $this->staff->roles()->sync([$role->id]);
        $this->staff->accessibleLocations()->sync([$this->intake->id]);
    }

    public function test_other_branch_sale_is_found_only_by_full_mobile(): void
    {
        $this->actingAs($this->staff)->getJson(route('service-jobs.invoice-lookup', ['q' => 'Test Customer']))
            ->assertOk()->assertJsonCount(0, 'invoices');
        $this->actingAs($this->staff)->getJson(route('service-jobs.invoice-lookup', ['q' => '0170000']))
            ->assertOk()->assertJsonCount(0, 'invoices');

        $this->actingAs($this->staff)->getJson(route('service-jobs.invoice-lookup', ['q' => '01700000000']))
            ->assertOk()
            ->assertJsonPath('invoices.0.invoice_number', 'INV-1001')
            ->assertJsonPath('invoices.0.cross_branch', true)
            ->assertJsonPath('invoices.0.lookup_key', '01700000000')
            ->assertJsonPath('invoices.0.lines.0.serials.0.label', 'SN-001');
    }

    public function test_complaint_from_invoice_line_uses_its_serial(): void
    {
        $this->actingAs($this->staff)->post(route('service-jobs.store'), $this->payload(['lookup_key' => '01700000000']))
            ->assertRedirect();

        $job = ServiceJob::query()->firstOrFail();
        $this->assertSame((int) SerialItem::query()->where('serial_number', 'SN-001')->value('id'), (int) $job->serial_item_id);
        $this->assertSame($this->line->id, (int) $job->sales_invoice_line_id);
        $this->assertSame((int) $this->intake->id, (int) $job->branch_id);
        $this->assertNotNull($job->customer_id);
    }

    public function test_other_branch_line_without_key_is_refused(): void
    {
        $this->actingAs($this->staff)->post(route('service-jobs.store'), $this->payload([]))
            ->assertSessionHasErrors('sales_invoice_line_id');

        $this->assertSame(0, ServiceJob::query()->count());
    }

    public function test_quantity_only_product_gets_a_complaint_without_serial(): void
    {
        $this->line->saleLineSerials()->delete();

        $this->actingAs($this->staff)->post(route('service-jobs.store'), $this->payload(['lookup_key' => 'INV-1001']))
            ->assertRedirect();

        $job = ServiceJob::query()->firstOrFail();
        $this->assertNull($job->serial_item_id);
        $this->assertSame('Phone X', $job->productName());
        $this->actingAs($this->staff)->get(route('service-jobs.show', $job))->assertOk()->assertSee('INV-1001');
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function payload(array $extra): array
    {
        return array_merge([
            'sales_invoice_line_id' => $this->line->id,
            'branch_id' => $this->intake->id,
            'type' => 'warranty_repair',
            'status' => 'intake',
            'complaint' => 'Not charging',
            'intake_date' => now()->toDateString(),
        ], $extra);
    }
}
