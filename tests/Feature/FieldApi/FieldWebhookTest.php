<?php

namespace Tests\Feature\FieldApi;

use App\Models\Customer;
use App\Models\Employee;
use App\Models\FieldWebhookEvent;
use App\Models\InstallmentPlan;
use App\Models\InstallmentSchedule;
use App\Models\InvoiceDebtWriteoff;
use App\Models\LedgerAccount;
use App\Models\Location;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PaymentMethod;
use App\Models\PaymentMethodWalletMap;
use App\Models\Permission;
use App\Models\ReturnOrder;
use App\Models\Role;
use App\Models\SalesInvoice;
use App\Models\User;
use App\Models\Wallet;
use App\Services\FieldApi\FieldWebhookRecorder;
use App\Services\FieldApi\FieldWebhookSender;
use App\Services\PaymentService;
use App\Support\LedgerAccountCodes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Change webhooks to the field system (docs/field-api/README.md, "Change webhooks").
 * Same fixture as FieldApiTest; webhooks are switched on per test.
 */
class FieldWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'test-field-token-0123456789';

    private const URL = 'https://field.test/hooks/erp';

    private const SECRET = 'test-webhook-secret';

    private Location $branch;

    private User $integration;

    private Employee $collector;

    private Customer $customer;

    private SalesInvoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setTimezone('Asia/Dhaka')->setTime(11, 0));

        $this->branch = Location::create(['code' => 'FB1', 'name' => 'Field Branch', 'type' => 'branch', 'is_active' => true]);
        $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);

        $perm = Permission::query()->firstOrCreate(['slug' => 'payment.create'], ['name' => 'Payment Create']);
        $role = Role::query()->firstOrCreate(['slug' => 'field_integration'], ['name' => 'Field Integration']);
        $role->permissions()->sync([$perm->id]);
        $this->integration = User::factory()->create(['is_active' => true, 'role' => null]);
        $this->integration->roles()->sync([$role->id]);

        config([
            'field_api.enabled' => true,
            'field_api.token_sha256' => [hash('sha256', self::TOKEN)],
            'field_api.integration_user_id' => $this->integration->id,
        ]);

        foreach ([[LedgerAccountCodes::ACCOUNTS_RECEIVABLE, 'Accounts Receivable', 'asset'], [LedgerAccountCodes::SALES_REVENUE, 'Sales Revenue', 'revenue']] as [$code, $name, $type]) {
            LedgerAccount::query()->firstOrCreate(['code' => $code], ['name' => $name, 'type' => $type, 'is_system' => true, 'is_active' => true]);
        }
        $ledger = LedgerAccount::create(['code' => 'W-FB1', 'name' => 'Cash Wallet', 'type' => 'asset', 'is_system' => false, 'is_active' => true]);
        $wallet = Wallet::create(['ledger_account_id' => $ledger->id, 'code' => 'FB1-CASH', 'name' => 'Cash', 'kind' => 'cash', 'is_active' => true]);
        $wallet->locations()->sync([$this->branch->id]);
        $method = PaymentMethod::create(['location_id' => $this->branch->id, 'code' => 'FB1-CASH', 'name' => 'Branch Cash', 'type' => 'cash', 'is_active' => true, 'created_by' => $admin->id]);
        PaymentMethodWalletMap::create(['location_id' => $this->branch->id, 'payment_method_id' => $method->id, 'wallet_id' => $wallet->id]);

        $this->collector = Employee::create(['employee_code' => 'EMP-00001', 'first_name' => 'Test', 'last_name' => 'Collector', 'joining_date' => now()->subYear()->toDateString(), 'employment_status' => 'active', 'is_active' => true]);

        // Customer without branch_id: the API falls back to the latest invoice branch.
        $this->customer = Customer::create(['customer_code' => 'CUS-T1', 'name' => 'Test Buyer', 'phone' => '01700000001, 01800000002', 'phone_numbers' => ['01900000003'], 'is_active' => true, 'outstanding_balance' => 3000]);
        $this->invoice = SalesInvoice::create([
            'invoice_number' => 'INV-T1', 'branch_id' => $this->branch->id, 'customer_id' => $this->customer->id, 'invoice_date' => now()->subMonths(2)->toDateString(),
            'sale_type' => 'installment', 'status' => 'active', 'payment_status' => 'partial', 'subtotal' => 4000, 'discount_total' => 0, 'tax_total' => 0,
            'grand_total' => 4000, 'amount_paid' => 1000, 'amount_due' => 3000, 'installment_down_payment' => 1000, 'installment_frequency' => 'monthly',
            'guarantor_name' => 'Test Guarantor', 'guarantor_phone_numbers' => ['01500000004'], 'guarantor_nid_number' => '1234567890', 'created_by' => $admin->id,
        ]);
        $plan = InstallmentPlan::create([
            'sales_invoice_id' => $this->invoice->id, 'customer_id' => $this->customer->id, 'total_amount' => 4000, 'down_payment' => 1000, 'financed_amount' => 3000,
            'remaining_amount' => 3000, 'penalty_enabled' => false, 'penalty_rate' => 0, 'status' => 'active', 'created_by' => $admin->id,
        ]);
        foreach ([1 => -1, 2 => 0, 3 => 1] as $no => $monthOffset) {
            InstallmentSchedule::create(['installment_plan_id' => $plan->id, 'installment_no' => $no, 'due_date' => now()->addMonths($monthOffset)->toDateString(), 'due_amount' => 1000, 'paid_amount' => 0, 'status' => 'pending']);
        }
    }

    private function api(): self
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.self::TOKEN, 'Accept' => 'application/json']);
    }

    /** @return array<string, mixed> */
    private function paymentBody(array $over = []): array
    {
        return array_merge([
            'sales_invoice_id' => $this->invoice->id,
            'customer_id' => $this->customer->id,
            'amount' => '1500.00',
            'collected_at' => now()->toIso8601String(),
            'method_type' => 'cash',
            'collector_employee_id' => $this->collector->id,
            'field_receipt_no' => 'FB1-FS001-0001',
            'field_collection_id' => 'col-1',
        ], $over);
    }

    private function enableWebhooks(): void
    {
        config([
            'field_api.webhook.enabled' => true,
            'field_api.webhook.url' => self::URL,
            'field_api.webhook.secret' => self::SECRET,
        ]);
    }

    private function postPayment(string $key = 'k-1'): int
    {
        return (int) $this->api()->withHeaders(['Idempotency-Key' => $key])
            ->postJson('/api/field/v1/payments', $this->paymentBody())->assertCreated()->json('data.id');
    }

    private function event(string $type): ?FieldWebhookEvent
    {
        return FieldWebhookEvent::query()->where('type', $type)->orderByDesc('created_at')->first();
    }

    /** @return list<string> */
    private function types(): array
    {
        return FieldWebhookEvent::query()->orderBy('created_at')->pluck('type')->all();
    }

    public function test_nothing_is_recorded_or_sent_while_disabled(): void
    {
        Http::fake();

        $this->postPayment();
        $this->customer->update(['name' => 'Renamed']);
        Employee::create(['employee_code' => 'EMP-00002', 'first_name' => 'New', 'last_name' => 'Staff', 'joining_date' => now()->toDateString(), 'employment_status' => 'active', 'is_active' => true]);
        $this->artisan('field-webhook:dispatch')->assertSuccessful();

        $this->assertSame(0, FieldWebhookEvent::query()->count());
        Http::assertNothingSent();
    }

    public function test_field_payment_is_recorded_and_sent_signed_with_ids_only(): void
    {
        $this->enableWebhooks();
        Http::fake([self::URL => Http::response('', 204)]);

        $paymentId = $this->postPayment();

        $event = $this->event(FieldWebhookEvent::PAYMENT_CREATED);
        $this->assertNotNull($event);
        $this->assertNotNull($event->sent_at, 'sent right after the response');
        $this->assertSame([
            'id' => $event->id,
            'type' => 'payment.created',
            'occurredAt' => $event->payload['occurredAt'],
            'customerId' => $this->customer->id,
            'salesInvoiceId' => $this->invoice->id,
            'paymentId' => $paymentId,
            'branchId' => $this->branch->id,
        ], $event->toBody());
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/', $event->toBody()['occurredAt']);
        // The allocation made with the payment is part of payment.created, not a reallocation.
        $this->assertNull($this->event(FieldWebhookEvent::PAYMENT_REALLOCATED));

        Http::assertSent(function (HttpRequest $r) use ($event): bool {
            if ($r->header('X-Field-Event-Id')[0] !== $event->id) {
                return false;
            }
            $ts = $r->header('X-Field-Timestamp')[0];
            $expected = 'sha256='.hash_hmac('sha256', $ts.'.'.$r->body(), self::SECRET);
            $this->assertSame($expected, $r->header('X-Field-Signature')[0]);
            $this->assertEqualsWithDelta(now()->getTimestamp(), (int) $ts, 5);
            $this->assertSame('POST', $r->method());
            $this->assertStringNotContainsString('1500', $r->body());
            $this->assertStringNotContainsString('Test Buyer', $r->body());

            return true;
        });
    }

    public function test_signature_matches_the_documented_formula(): void
    {
        $this->enableWebhooks();
        $event = FieldWebhookEvent::query()->create([
            'type' => 'customer.updated', 'dedupe_key' => 'customer.updated|7', 'attempts' => 0, 'created_at' => now(),
            'payload' => ['occurredAt' => '2026-11-30T05:00:00.000Z', 'customerId' => 7],
        ]);

        [$raw, $headers] = app(FieldWebhookSender::class)->signedRequest($event, 1764478800);

        $this->assertSame('{"id":"'.$event->id.'","type":"customer.updated","occurredAt":"2026-11-30T05:00:00.000Z","customerId":7}', $raw);
        $this->assertSame('1764478800', $headers['X-Field-Timestamp']);
        $this->assertSame('sha256='.hash_hmac('sha256', '1764478800.'.$raw, self::SECRET), $headers['X-Field-Signature']);
    }

    public function test_a_failing_endpoint_never_breaks_the_request_and_is_retried_with_backoff(): void
    {
        $this->enableWebhooks();
        $answer = 'refuse';
        Http::fake(function () use (&$answer) {
            return $answer === 'refuse' ? Http::failedConnection('connection refused') : Http::response('nope', 500);
        });

        $paymentId = $this->postPayment();
        $this->assertDatabaseHas('payments', ['id' => $paymentId]);

        $event = $this->event(FieldWebhookEvent::PAYMENT_CREATED);
        $this->assertNull($event->sent_at);
        $this->assertSame(1, $event->attempts);
        $this->assertStringContainsString('connection refused', (string) $event->last_error);
        $this->assertEqualsWithDelta(now()->addMinute()->getTimestamp(), $event->next_attempt_at->getTimestamp(), 2);

        // Not due yet.
        $this->artisan('field-webhook:dispatch')->assertSuccessful();
        $this->assertSame(1, $event->fresh()->attempts);

        $this->travel(61)->seconds();
        $this->artisan('field-webhook:dispatch')->assertSuccessful();
        $event->refresh();
        $this->assertSame(2, $event->attempts);
        $this->assertEqualsWithDelta(now()->addMinutes(5)->getTimestamp(), $event->next_attempt_at->getTimestamp(), 2);

        // A non-2xx answer is a failure too.
        $answer = 'error';
        $this->travel(301)->seconds();
        $this->artisan('field-webhook:dispatch')->assertSuccessful();
        $this->assertSame(3, $event->fresh()->attempts);
        $this->assertNull($event->fresh()->sent_at);
        $this->assertSame('HTTP 500', $event->fresh()->last_error);
    }

    public function test_a_broken_outbox_never_breaks_a_payment_or_invoice_change(): void
    {
        $this->enableWebhooks();
        Http::fake([self::URL => Http::response('', 200)]);
        Schema::drop('field_webhook_events'); // e.g. enabled before `php artisan migrate`

        $paymentId = $this->postPayment();
        $this->assertDatabaseHas('payments', ['id' => $paymentId]);
        $this->invoice->update(['notes' => 'still saved']);
        $this->assertSame('still saved', $this->invoice->fresh()->notes);
        Http::assertNothingSent();
    }

    public function test_retry_succeeds_and_gives_up_after_a_day(): void
    {
        $this->enableWebhooks();
        $fail = true;
        Http::fake(function () use (&$fail) {
            return $fail ? Http::response('down', 503) : Http::response('', 200);
        });

        $this->customer->update(['phone' => '01700000009']);
        $this->app->terminate(); // end of the request: first try
        $event = $this->event(FieldWebhookEvent::CUSTOMER_UPDATED);
        $this->assertSame(1, $event->attempts);
        $this->assertSame('HTTP 503', $event->last_error);

        $fail = false;
        $this->travel(2)->minutes();
        $this->artisan('field-webhook:dispatch')->assertSuccessful();
        $this->assertNotNull($event->fresh()->sent_at);
        $this->assertNull($event->fresh()->last_error);

        $fail = true;
        $this->customer->update(['phone' => '01700000010']);
        $stale = $this->event(FieldWebhookEvent::CUSTOMER_UPDATED);
        $this->assertNotSame($event->id, $stale->id);
        $this->travel(25)->hours();
        $fail = false;
        $this->artisan('field-webhook:dispatch')->assertSuccessful();
        $this->assertNull($stale->fresh()->sent_at);
        $this->assertSame(0, $stale->fresh()->attempts, 'older than 24 h: not tried any more');
    }

    public function test_events_are_recorded_for_each_kind_of_change(): void
    {
        $this->enableWebhooks();
        config(['field_api.webhook.url' => '']); // record only
        $admin = User::query()->where('role', 'admin')->firstOrFail();

        $c = Customer::create(['customer_code' => 'CUS-T2', 'name' => 'Second', 'phone' => '01711111111', 'branch_id' => $this->branch->id, 'is_active' => true]);
        $this->assertEquals(['customerId' => $c->id, 'branchId' => $this->branch->id], array_diff_key($this->event('customer.created')->payload, ['occurredAt' => 1]));

        // Outstanding balance alone is not a customer change.
        $this->customer->update(['outstanding_balance' => 2500]);
        $this->assertNull($this->event('customer.updated'));
        $this->customer->update(['address' => 'New road 1', 'is_active' => false]);
        $this->assertSame($this->customer->id, $this->event('customer.updated')->payload['customerId']);

        $e = Employee::create(['employee_code' => 'EMP-00002', 'first_name' => 'New', 'last_name' => 'Staff', 'joining_date' => now()->toDateString(), 'employment_status' => 'active', 'is_active' => true]);
        $this->assertSame($e->id, $this->event('employee.created')->payload['employeeId']);
        $this->collector->update(['phone' => '01600000000']);
        $this->assertSame($this->collector->id, $this->event('employee.updated')->payload['employeeId']);

        $draft = SalesInvoice::create([
            'invoice_number' => 'INV-T2', 'branch_id' => $this->branch->id, 'customer_id' => $c->id, 'invoice_date' => now()->toDateString(),
            'sale_type' => 'cash', 'status' => 'draft', 'payment_status' => 'unpaid', 'subtotal' => 100, 'discount_total' => 0, 'tax_total' => 0,
            'grand_total' => 100, 'amount_paid' => 0, 'amount_due' => 100, 'created_by' => $admin->id,
        ]);
        $this->assertNull($this->event('sales_invoice.posted'), 'drafts are not sent');
        $draft->update(['status' => 'posted']);
        $this->assertSame($draft->id, $this->event('sales_invoice.posted')->payload['salesInvoiceId']);
        $draft->update(['status' => 'cancelled']);
        $this->assertSame($draft->id, $this->event('sales_invoice.cancelled')->payload['salesInvoiceId']);

        $this->invoice->update(['notes' => 'changed']);
        $this->assertEquals(['salesInvoiceId' => $this->invoice->id, 'customerId' => $this->customer->id, 'branchId' => $this->branch->id],
            array_diff_key($this->event('sales_invoice.updated')->payload, ['occurredAt' => 1]));

        ReturnOrder::create(['return_number' => 'RET-T1', 'sales_invoice_id' => $this->invoice->id, 'customer_id' => $this->customer->id, 'branch_id' => $this->branch->id,
            'status' => 'approved', 'return_date' => now()->toDateString(), 'created_by' => $admin->id]);
        $this->assertSame($this->invoice->id, $this->event('sales_invoice.returned')->payload['salesInvoiceId']);

        $schedule = $this->invoice->installmentPlan->schedules()->orderBy('installment_no')->first();
        $schedule->update(['due_date' => now()->addMonths(3)->toDateString()]);
        $this->assertSame($this->invoice->id, $this->event('installment_schedule.changed')->payload['salesInvoiceId']);

        InvoiceDebtWriteoff::create(['sales_invoice_id' => $this->invoice->id, 'amount' => 100, 'reason' => 'test', 'actor_user_id' => $admin->id]);
        $this->assertSame($this->invoice->id, $this->event('installment_schedule.written_off')->payload['salesInvoiceId']);
    }

    public function test_office_payment_removal_and_reallocation_are_recorded(): void
    {
        $this->enableWebhooks();
        Http::fake([self::URL => Http::response('', 200)]);
        $paymentId = $this->postPayment();

        $allocation = PaymentAllocation::query()->where('payment_id', $paymentId)->firstOrFail();
        app(PaymentService::class)->removeAllocationFromInvoice($this->invoice->fresh(), $allocation, $this->integration->id);

        $deleted = $this->event(FieldWebhookEvent::PAYMENT_DELETED);
        $this->assertNotNull($deleted);
        $this->assertSame($paymentId, $deleted->payload['paymentId']);
        $this->assertSame($this->invoice->id, $deleted->payload['salesInvoiceId']);

        // An allocation added to an existing payment is a reallocation.
        $payment = Payment::create(['payment_number' => 'PAY-X1', 'customer_id' => $this->customer->id, 'payment_date' => now()->toDateString(), 'payment_method' => 'cash', 'amount' => 10, 'direction' => 'inbound', 'recorded_by' => $this->integration->id]);
        $this->app->instance(FieldWebhookRecorder::class, new FieldWebhookRecorder); // a later request
        PaymentAllocation::create(['payment_id' => $payment->id, 'sales_invoice_id' => $this->invoice->id, 'allocated_amount' => 10]);
        $this->assertSame($payment->id, $this->event(FieldWebhookEvent::PAYMENT_REALLOCATED)->payload['paymentId']);
    }

    public function test_outbound_payments_are_ignored(): void
    {
        $this->enableWebhooks();
        config(['field_api.webhook.url' => '']);
        Payment::create(['payment_number' => 'PAY-OUT', 'customer_id' => $this->customer->id, 'payment_date' => now()->toDateString(), 'payment_method' => 'cash', 'amount' => 10, 'direction' => 'outbound', 'recorded_by' => $this->integration->id]);

        $this->assertSame(0, FieldWebhookEvent::query()->where('type', 'like', 'payment.%')->count());
    }

    public function test_repeated_changes_coalesce_until_first_send_and_rollback_records_nothing(): void
    {
        $this->enableWebhooks();
        config(['field_api.webhook.url' => '']);

        $this->customer->update(['name' => 'A']);
        $this->customer->update(['name' => 'B']);
        DB::transaction(function (): void {
            $this->customer->update(['name' => 'C']);
            $this->customer->update(['address' => 'D']);
        });
        $this->assertSame(1, FieldWebhookEvent::query()->where('type', 'customer.updated')->count());

        // Once attempted, a new change makes a new event.
        FieldWebhookEvent::query()->update(['attempts' => 1]);
        $this->customer->update(['name' => 'E']);
        $this->assertSame(2, FieldWebhookEvent::query()->where('type', 'customer.updated')->count());

        // After the window, a new event as well.
        $this->travel(11)->seconds();
        $this->customer->update(['name' => 'F']);
        $this->assertSame(3, FieldWebhookEvent::query()->where('type', 'customer.updated')->count());

        try {
            DB::transaction(function (): void {
                Employee::create(['employee_code' => 'EMP-00009', 'first_name' => 'Rolled', 'last_name' => 'Back', 'joining_date' => now()->toDateString(), 'employment_status' => 'active', 'is_active' => true]);
                throw new \RuntimeException('abort');
            });
        } catch (\RuntimeException) {
        }
        $this->assertNull($this->event('employee.created'));
    }

    public function test_attendance_corrections_carry_date_and_channel_and_keep_days_apart(): void
    {
        $this->enableWebhooks();
        config(['field_api.webhook.url' => '']);
        $recorder = app(FieldWebhookRecorder::class);
        $emp = $this->collector->id;

        $recorder->record('attendance.changed', ['employeeId' => $emp, 'date' => '2026-11-23', 'channel' => 'erp']);
        $recorder->record('attendance.changed', ['employeeId' => $emp, 'date' => '2026-11-24', 'channel' => 'field_api']);
        // A punch notice (no date) is its own event; a second correction of the same day coalesces.
        $recorder->record('attendance.changed', ['employeeId' => $emp]);
        $recorder->record('attendance.changed', ['employeeId' => $emp, 'date' => '2026-11-23', 'channel' => 'field_api']);
        // Anything of another shape is dropped.
        $recorder->record('attendance.changed', ['employeeId' => $emp + 1000, 'date' => '23/11/2026', 'channel' => 'phone', 'name' => 'x']);

        $bodies = FieldWebhookEvent::query()->where('type', 'attendance.changed')->get()->map->toBody();
        $this->assertCount(4, $bodies);
        $byDate = $bodies->keyBy(fn ($b) => ($b['employeeId'] ?? '').'|'.($b['date'] ?? ''));
        $this->assertSame('field_api', $byDate["$emp|2026-11-23"]['channel']);
        $this->assertSame('field_api', $byDate["$emp|2026-11-24"]['channel']);
        $this->assertArrayNotHasKey('channel', $byDate["$emp|"]);
        $odd = $byDate[($emp + 1000).'|'];
        $this->assertSame(['id', 'type', 'occurredAt', 'employeeId'], array_keys($odd));
    }

    public function test_changes_endpoint_lists_events_after_a_cursor(): void
    {
        $this->enableWebhooks();
        config(['field_api.webhook.url' => '']);

        $this->customer->update(['name' => 'A']);
        $this->travel(1)->seconds();
        $this->collector->update(['phone' => '01600000001']);
        $this->travel(1)->seconds();
        $this->invoice->update(['notes' => 'x']);

        $all = $this->api()->getJson('/api/field/v1/changes')->assertOk();
        $this->assertSame(['customer.updated', 'employee.updated', 'sales_invoice.updated'], array_column($all->json('data'), 'type'));
        $this->assertSame($this->collector->id, $all->json('data.1.employeeId'));
        $this->assertFalse($all->json('meta.has_more'));

        $first = $all->json('data.0.id');
        $after = $this->api()->getJson('/api/field/v1/changes?since='.$first.'&limit=1')->assertOk();
        $this->assertSame(['employee.updated'], array_column($after->json('data'), 'type'));
        $this->assertTrue($after->json('meta.has_more'));
        $this->assertSame($after->json('data.0.id'), $after->json('meta.next'));

        // occurredAt (UTC, ms) works as a time cursor too.
        $byTime = $this->api()->getJson('/api/field/v1/changes?since='.urlencode($all->json('data.1.occurredAt')))->assertOk();
        $this->assertSame(['sales_invoice.updated'], array_column($byTime->json('data'), 'type'));
        $this->api()->getJson('/api/field/v1/changes?since='.now()->getTimestamp())->assertOk()->assertJsonCount(0, 'data');

        $this->api()->getJson('/api/field/v1/changes?since=00000000-0000-0000-0000-000000000000')->assertStatus(410)->assertJsonPath('error.code', 'CURSOR_EXPIRED');
        $this->api()->getJson('/api/field/v1/changes?since=not-a-date')->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_FAILED');
        $this->flushHeaders()->getJson('/api/field/v1/changes')->assertStatus(401);

        $this->api()->getJson('/api/field/v1/changes?since='.now()->getTimestamp())->assertOk()->assertJsonPath('meta.next', null);
        config(['field_api.webhook.enabled' => false]);
        $this->api()->getJson('/api/field/v1/changes')->assertStatus(404);
    }

    public function test_sent_events_are_pruned_after_seven_days(): void
    {
        $this->enableWebhooks();
        Http::fake([self::URL => Http::response('', 200)]);

        $this->customer->update(['name' => 'Old']);
        $this->app->terminate();
        $this->assertNotNull($this->event('customer.updated')->sent_at);
        $this->travel(8)->days();
        $this->collector->update(['phone' => '01600000002']);

        $this->artisan('field-webhook:dispatch')->assertSuccessful();
        $this->assertSame(['employee.updated'], $this->types());
    }
}
