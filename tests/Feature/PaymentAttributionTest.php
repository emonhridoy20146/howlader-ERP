<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Employee;
use App\Models\LedgerAccount;
use App\Models\Location;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PaymentMethod;
use App\Models\PaymentMethodWalletMap;
use App\Models\SalesInvoice;
use App\Models\User;
use App\Models\Wallet;
use App\Services\InstallmentAdvanceService;
use App\Services\PaymentService;
use App\Services\PermissionSyncService;
use App\Services\ReportDataService;
use App\Services\Reports\SalesReportService;
use App\Services\SalesPostingService;
use App\Support\LedgerAccountCodes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** payments.branch_id / payments.source, the backfill command, employee collection totals, employee ↔ user link. */
class PaymentAttributionTest extends TestCase
{
    use RefreshDatabase;

    private Location $branch;

    private User $admin;

    private PaymentMethod $method;

    private Employee $seller;

    private Employee $collector;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->branch = Location::create(['code' => 'AB1', 'name' => 'Attribution Branch', 'type' => 'branch', 'is_active' => true]);
        $this->admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);

        foreach ([[LedgerAccountCodes::ACCOUNTS_RECEIVABLE, 'Accounts Receivable', 'asset'], [LedgerAccountCodes::SALES_REVENUE, 'Sales Revenue', 'revenue']] as [$code, $name, $type]) {
            LedgerAccount::query()->firstOrCreate(['code' => $code], ['name' => $name, 'type' => $type, 'is_system' => true, 'is_active' => true]);
        }
        $ledger = LedgerAccount::create(['code' => 'W-AB1', 'name' => 'Cash Wallet', 'type' => 'asset', 'is_system' => false, 'is_active' => true]);
        $wallet = Wallet::create(['ledger_account_id' => $ledger->id, 'code' => 'AB1-CASH', 'name' => 'Cash', 'kind' => 'cash', 'is_active' => true]);
        $wallet->locations()->sync([$this->branch->id]);
        $this->method = PaymentMethod::create(['location_id' => $this->branch->id, 'code' => 'AB1-CASH', 'name' => 'Branch Cash', 'type' => 'cash', 'is_active' => true, 'created_by' => $this->admin->id]);
        PaymentMethodWalletMap::create(['location_id' => $this->branch->id, 'payment_method_id' => $this->method->id, 'wallet_id' => $wallet->id]);

        $this->seller = $this->employee('EMP-00001', 'Sales', 'Person');
        $this->collector = $this->employee('EMP-00002', 'Field', 'Collector');
        $this->customer = Customer::create(['customer_code' => 'CUS-A1', 'name' => 'Buyer', 'phone' => '01700000001', 'branch_id' => $this->branch->id, 'is_active' => true, 'outstanding_balance' => 0]);
    }

    private function employee(string $code, string $first, string $last): Employee
    {
        return Employee::create(['employee_code' => $code, 'first_name' => $first, 'last_name' => $last, 'joining_date' => now()->subYear()->toDateString(), 'employment_status' => 'active', 'is_active' => true]);
    }

    private function invoice(array $over = []): SalesInvoice
    {
        static $n = 0;
        $n++;

        return SalesInvoice::create(array_merge([
            'invoice_number' => 'INV-A'.$n, 'branch_id' => $this->branch->id, 'customer_id' => $this->customer->id, 'invoice_date' => now()->toDateString(),
            'sale_type' => 'credit', 'status' => 'posted', 'payment_status' => 'unpaid', 'subtotal' => 1000, 'discount_total' => 0, 'tax_total' => 0,
            'grand_total' => 1000, 'amount_paid' => 0, 'amount_due' => 1000, 'credit_due_date' => now()->addMonth()->toDateString(),
            'referrer_id' => $this->seller->id, 'created_by' => $this->admin->id, 'posted_by' => $this->admin->id, 'posted_at' => now(),
        ], $over));
    }

    /** A bare payment row allocated to the invoice, as old data looks (no source, no branch). */
    private function legacyPayment(SalesInvoice $invoice, array $over = [], ?string $createdAt = null): Payment
    {
        static $n = 0;
        $n++;
        $payment = Payment::create(array_merge([
            'payment_number' => 'PAY-L'.$n, 'customer_id' => $invoice->customer_id, 'payment_date' => now()->toDateString(), 'payment_method' => 'cash',
            'payment_method_id' => $this->method->id, 'amount' => 100, 'direction' => 'inbound', 'recorded_by' => $this->admin->id,
        ], $over));
        PaymentAllocation::create(['payment_id' => $payment->id, 'sales_invoice_id' => $invoice->id, 'allocated_amount' => $payment->amount, 'settlement_discount' => 0]);
        if ($createdAt !== null) {
            DB::table('payments')->where('id', $payment->id)->update(['created_at' => $createdAt]);
        }

        return $payment->fresh();
    }

    public function test_office_payment_records_branch_and_source(): void
    {
        $this->actingAs($this->admin);
        $invoice = $this->invoice(['amount_due' => 1000]);

        $payment = app(PaymentService::class)->recordAndAllocate($invoice, [
            'amount' => 300, 'payment_method_id' => $this->method->id, 'referrer_employee_id' => $this->collector->id,
        ], $this->admin->id);

        $this->assertSame($this->branch->id, (int) $payment->fresh()->branch_id);
        $this->assertSame(Payment::SOURCE_OFFICE, $payment->fresh()->source);
        $this->assertSame($this->collector->id, (int) $payment->referrer_employee_id);
        $this->assertSame(700.0, (float) $invoice->fresh()->amount_due);
    }

    public function test_source_resolution_rules(): void
    {
        $this->assertSame('office', PaymentService::resolveSource([]));
        $this->assertSame('field_app', PaymentService::resolveSource(['source' => 'field_app']));
        $this->assertSame('office', PaymentService::resolveSource(['source' => 'not-a-source']));
        $this->assertSame('historical', PaymentService::resolveSource(['historical_payment' => true, 'backfill_only' => true], false, true));
        $this->assertSame('historical', PaymentService::resolveSource([], true, false));
        $this->assertSame('backfill', PaymentService::resolveSource(['backfill_only' => true]));
        $this->assertSame('installment_advance', PaymentService::resolveSource(['reference' => InstallmentAdvanceService::REFERENCE]));
        $this->assertSame('installment_advance', PaymentService::resolveSource(['installment_target' => 'advance']));
    }

    public function test_posting_payments_are_labelled_and_credited_to_the_invoice_referrer(): void
    {
        $invoice = $this->invoice(['sale_type' => 'default']);

        $data = SalesPostingService::postingPaymentData($invoice, ['amount' => 1000, 'payment_method_id' => $this->method->id]);
        $this->assertSame('pos_posting', $data['source']);
        $this->assertSame($this->seller->id, $data['referrer_employee_id']);

        // A collector the caller named wins; an invoice without referrer leaves it empty.
        $named = SalesPostingService::postingPaymentData($invoice, ['referrer_employee_id' => $this->collector->id]);
        $this->assertSame($this->collector->id, $named['referrer_employee_id']);
        $none = SalesPostingService::postingPaymentData($this->invoice(['referrer_id' => null]), []);
        $this->assertArrayNotHasKey('referrer_employee_id', $none);
    }

    public function test_backfill_classifies_old_rows_only_where_empty_and_is_idempotent(): void
    {
        $postedAt = now()->subDays(3)->startOfHour();
        $invoice = $this->invoice(['posted_at' => $postedAt]);

        $field = $this->legacyPayment($invoice, ['notes' => '[field_app] · Receipt R1']);
        $fieldByRequest = $this->legacyPayment($invoice, ['notes' => 'no marker']);
        DB::table('field_payment_requests')->insert([
            'idempotency_key' => 'k1', 'request_hash' => str_repeat('a', 64), 'payment_id' => $fieldByRequest->id, 'sales_invoice_id' => $invoice->id,
            'customer_id' => $invoice->customer_id, 'response' => '{}', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $historical = $this->legacyPayment($invoice, ['notes' => Payment::formatHistoricalPaymentNotes(null, true)]);
        $noWallet = $this->legacyPayment($invoice, ['notes' => Payment::formatSkipWalletGlNotes(null, true)]);
        $backfill = $this->legacyPayment($invoice, ['notes' => 'imported '.Payment::BACKFILL_NOTE_MARKER]);
        $advance = $this->legacyPayment($invoice, ['reference_no' => InstallmentAdvanceService::REFERENCE]);
        $atPosting = $this->legacyPayment($invoice, [], $postedAt->copy()->addSeconds(2)->toDateTimeString());
        $otherUser = $this->legacyPayment($invoice, ['recorded_by' => User::factory()->create()->id], $postedAt->copy()->addSeconds(2)->toDateTimeString());
        $later = $this->legacyPayment($invoice, [], $postedAt->copy()->addDay()->toDateTimeString());
        $labelled = $this->legacyPayment($invoice, ['source' => 'field_app']);

        $this->artisan('payments:backfill-attribution', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(10, Payment::query()->whereNull('branch_id')->count());

        $this->artisan('payments:backfill-attribution', ['--chunk' => 50])->assertSuccessful();

        $expect = [
            [$field, 'field_app'], [$fieldByRequest, 'field_app'], [$historical, 'historical'], [$noWallet, 'historical'],
            [$backfill, 'backfill'], [$advance, 'installment_advance'], [$atPosting, 'pos_posting'], [$otherUser, 'office'],
            [$later, 'office'], [$labelled, 'field_app'],
        ];
        foreach ($expect as [$payment, $source]) {
            $row = $payment->fresh();
            $this->assertSame($source, $row->source, 'payment '.$payment->payment_number);
            $this->assertSame($this->branch->id, (int) $row->branch_id);
            $this->assertSame((float) $payment->amount, (float) $row->amount);
            $this->assertNull($row->referrer_employee_id);
        }

        $updatedAt = DB::table('payments')->pluck('updated_at', 'id')->all();
        $this->artisan('payments:backfill-attribution')->assertSuccessful();
        $this->assertSame($updatedAt, DB::table('payments')->pluck('updated_at', 'id')->all());

        // Opt-in: pos_posting payments without a collector get the invoice referrer.
        $this->artisan('payments:backfill-attribution', ['--fill-posting-referrer' => true])->assertSuccessful();
        $this->assertSame($this->seller->id, (int) $atPosting->fresh()->referrer_employee_id);
        $this->assertNull($later->fresh()->referrer_employee_id);
    }

    public function test_reports_add_totals_by_collecting_employee(): void
    {
        $this->actingAs($this->admin);
        $invoice = $this->invoice();
        // Both keyed by the same user (as every field-app payment is), collected by different employees.
        $this->legacyPayment($invoice, ['amount' => 100, 'referrer_employee_id' => $this->collector->id]);
        $this->legacyPayment($invoice, ['amount' => 250, 'referrer_employee_id' => $this->seller->id]);
        $this->legacyPayment($invoice, ['amount' => 50]);

        $reports = app(ReportDataService::class);
        $filters = ['date_from' => now()->toDateString(), 'date_to' => now()->toDateString(), 'branch_id' => '', 'collector_id' => ''];
        $byUser = $reports->customerPaymentByBranchCollectorTotals($filters);
        $byEmployee = collect($reports->customerPaymentByBranchEmployeeTotals($filters))->keyBy('employee_id');

        $this->assertCount(1, $byUser);
        $this->assertSame(400.0, $byUser[0]['amount']);
        $this->assertSame(250.0, $byEmployee[$this->seller->id]['amount']);
        $this->assertSame(100.0, $byEmployee[$this->collector->id]['amount']);
        $this->assertSame('EMP-00002 · Field Collector', $byEmployee[$this->collector->id]['collector']);
        $this->assertSame(50.0, $byEmployee['']['amount']);
        $this->assertSame('No employee', $byEmployee['']['collector']);
        $this->assertSame(400.0, $byEmployee->sum('amount'));

        $this->get(route('reports.customer-payment-by-branch', ['date_from' => now()->toDateString(), 'date_to' => now()->toDateString()]))
            ->assertOk()
            ->assertSee('By collector')
            ->assertSee('By collecting employee')
            ->assertSee('Collected by (employee)');

        $monthly = collect($reports->monthlyCollectionEmployeeTotals($filters, collect([$invoice->id])))->keyBy('employee_id');
        $this->assertSame(250.0, $monthly[$this->seller->id]['amount']);
        $this->assertSame(400.0, $monthly->sum('amount'));
        $this->assertSame(400.0, collect($reports->monthlyCollectionCollectorTotals($filters, collect([$invoice->id])))->sum('amount'));
        $this->get(route('reports.monthly-collection'))->assertOk();
    }

    public function test_representative_wise_sales_can_include_active_installment_invoices(): void
    {
        $this->actingAs($this->admin);
        $this->invoice(['grand_total' => 1000]);
        $this->invoice(['sale_type' => 'installment', 'status' => 'active', 'grand_total' => 4000, 'amount_due' => 4000]);
        $this->invoice(['status' => 'returned', 'grand_total' => 700]);

        $service = app(SalesReportService::class);
        $filters = ['q' => '', 'date_from' => '', 'date_to' => '', 'branch_id' => (string) $this->branch->id, 'representative_id' => ''];

        $this->assertSame(1000.0, (float) $service->representativeWiseSalesBaseQuery($filters)->get()->sum('total_revenue'));
        $this->assertCount(1, $service->representativeWiseSalesInvoiceDetailsQuery($filters)->get());

        config(['reports.representative_sales_include_active_installments' => true]);
        $this->assertSame(5000.0, (float) $service->representativeWiseSalesBaseQuery($filters)->get()->sum('total_revenue'));
        $this->assertCount(2, $service->representativeWiseSalesInvoiceDetailsQuery($filters)->get());
    }

    public function test_employee_can_be_linked_to_one_login(): void
    {
        app(PermissionSyncService::class)->syncFromPolicies();
        $login = User::factory()->create(['is_active' => true]);
        $form = fn (array $over = []) => array_merge([
            'first_name' => 'Rahim', 'joining_date' => now()->subMonth()->toDateString(), 'employment_status' => 'active', 'is_active' => 1,
        ], $over);

        $this->actingAs($this->admin)->put(route('hr.employees.update', $this->seller), $form(['user_id' => $login->id]))
            ->assertRedirect(route('hr.employees.index'));
        $this->assertSame($login->id, (int) $this->seller->fresh()->user_id);
        $this->assertTrue($login->fresh()->employee->is($this->seller));

        // Saving the same employee again keeps its own login.
        $this->actingAs($this->admin)->put(route('hr.employees.update', $this->seller), $form(['user_id' => $login->id]))
            ->assertSessionHasNoErrors();

        // Another employee cannot take the same login.
        $this->actingAs($this->admin)->post(route('hr.employees.store'), $form(['first_name' => 'Karim', 'user_id' => $login->id]))
            ->assertSessionHasErrors('user_id');
        $this->actingAs($this->admin)->put(route('hr.employees.update', $this->collector), $form(['user_id' => $login->id]))
            ->assertSessionHasErrors('user_id');
        $this->assertNull($this->collector->fresh()->user_id);

        $this->actingAs($this->admin)->get(route('hr.employees.index', ['drawer' => 'edit', 'edit' => $this->collector->id]))
            ->assertOk()
            ->assertSee('linked to EMP-00001');
    }
}
