<?php

namespace App\Observers\FieldApi;

use App\Models\Customer;
use App\Models\Employee;
use App\Models\FieldWebhookEvent as E;
use App\Models\InstallmentPlan;
use App\Models\InstallmentSchedule;
use App\Models\InvoiceDebtWriteoff;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\ReturnOrder;
use App\Models\SalesInvoice;
use App\Services\FieldApi\FieldWebhookRecorder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Turns model events into field change notices (FieldWebhookRecorder). Registered by FieldApiServiceProvider
 * for the models below; every handler is read-only, returns at once when FIELD_WEBHOOK_ENABLED is off,
 * and swallows its own errors, so it can never change or break the ERP operation that fired it.
 * The notice itself is written only after the transaction commits.
 */
class FieldWebhookObserver
{
    /** Columns whose change alone is not news for the field system. */
    private const CUSTOMER_IGNORED = ['outstanding_balance', 'updated_at'];

    private const INVOICE_DONE_STATUSES = ['cancelled', 'returned'];

    public function __construct(private readonly FieldWebhookRecorder $recorder) {}

    public function created(Model $model): void
    {
        $this->guard(fn () => $this->handle($model, 'created'));
    }

    public function updated(Model $model): void
    {
        $this->guard(fn () => $this->handle($model, 'updated'));
    }

    public function deleted(Model $model): void
    {
        $this->guard(fn () => $this->handle($model, 'deleted'));
    }

    public function restored(Model $model): void
    {
        $this->guard(fn () => $this->handle($model, 'updated'));
    }

    private function guard(\Closure $fn): void
    {
        if (! FieldWebhookRecorder::enabled()) {
            return;
        }
        try {
            $fn();
        } catch (Throwable $e) {
            try {
                Log::warning('field-webhook: observer error: '.$e->getMessage());
            } catch (Throwable) {
            }
        }
    }

    private function handle(Model $model, string $event): void
    {
        match (true) {
            $model instanceof Customer => $this->customer($model, $event),
            $model instanceof Employee => $this->employee($model, $event),
            $model instanceof SalesInvoice => $this->invoice($model, $event),
            $model instanceof ReturnOrder => $this->returnOrder($model, $event),
            $model instanceof Payment => $this->payment($model, $event),
            $model instanceof PaymentAllocation => $this->allocation($model, $event),
            $model instanceof InstallmentSchedule => $this->schedule($model, $event),
            $model instanceof InstallmentPlan => $this->plan($model, $event),
            $model instanceof InvoiceDebtWriteoff => $this->debtWriteoff($model),
            default => null,
        };
    }

    /** @param list<string> $ignored */
    private static function changedBeyond(Model $model, array $ignored): bool
    {
        return array_diff(array_keys($model->getChanges()), $ignored) !== [];
    }

    private function customer(Customer $c, string $event): void
    {
        if ($event === 'updated' && ! self::changedBeyond($c, self::CUSTOMER_IGNORED)) {
            return;
        }
        $this->recorder->record($event === 'created' ? E::CUSTOMER_CREATED : E::CUSTOMER_UPDATED, [
            'customerId' => (int) $c->id,
            'branchId' => $c->branch_id ? (int) $c->branch_id : null,
        ]);
    }

    private function employee(Employee $e, string $event): void
    {
        if ($event === 'updated' && ! self::changedBeyond($e, ['updated_at'])) {
            return;
        }
        $this->recorder->record($event === 'created' ? E::EMPLOYEE_CREATED : E::EMPLOYEE_UPDATED, ['employeeId' => (int) $e->id]);
    }

    /** @return array<string, int|null> */
    private static function invoiceIds(SalesInvoice $i): array
    {
        return [
            'salesInvoiceId' => (int) $i->id,
            'customerId' => $i->customer_id ? (int) $i->customer_id : null,
            'branchId' => $i->branch_id ? (int) $i->branch_id : null,
        ];
    }

    private function invoice(SalesInvoice $i, string $event): void
    {
        $status = (string) $i->status;
        $type = null;

        if ($event === 'created') {
            $type = $status === 'draft' ? null : E::SALES_INVOICE_POSTED;
        } elseif ($event === 'deleted') {
            $type = $status === 'draft' ? null : E::SALES_INVOICE_CANCELLED;
        } elseif (self::changedBeyond($i, ['updated_at'])) {
            $before = (string) $i->getOriginal('status');
            if ($i->wasChanged('status') && $status === 'cancelled') {
                $type = E::SALES_INVOICE_CANCELLED;
            } elseif ($i->wasChanged('status') && $status === 'returned') {
                $type = E::SALES_INVOICE_RETURNED;
            } elseif ($i->wasChanged('status') && $before === 'draft' && ! in_array($status, self::INVOICE_DONE_STATUSES, true)) {
                $type = E::SALES_INVOICE_POSTED;
            } elseif ($status !== 'draft') {
                $type = E::SALES_INVOICE_UPDATED;
            }
        }

        if ($type !== null) {
            $this->recorder->record($type, self::invoiceIds($i));
        }
    }

    private function returnOrder(ReturnOrder $r, string $event): void
    {
        $status = (string) $r->status;
        $approvedNow = in_array($status, ['approved', 'restocked', 'refunded'], true)
            && ($event === 'created' || ($r->wasChanged('status') && in_array((string) $r->getOriginal('status'), ['draft', 'rejected', ''], true)));
        $rolledBackNow = $event === 'updated' && $r->wasChanged('rolled_back_at') && $r->rolled_back_at !== null;

        if (! $approvedNow && ! $rolledBackNow) {
            return;
        }
        $this->recorder->record(E::SALES_INVOICE_RETURNED, [
            'salesInvoiceId' => (int) $r->sales_invoice_id,
            'customerId' => $r->customer_id ? (int) $r->customer_id : null,
            'branchId' => $r->branch_id ? (int) $r->branch_id : null,
        ]);
    }

    private function payment(Payment $p, string $event): void
    {
        if ((string) ($p->direction ?? 'inbound') !== 'inbound') {
            return;
        }
        $paymentId = (int) $p->id;
        $customerId = $p->customer_id ? (int) $p->customer_id : null;

        if ($event === 'created') {
            $this->recorder->markPaymentCreated($paymentId);
            $this->recorder->record(E::PAYMENT_CREATED, fn () => self::paymentIds($paymentId, $customerId));

            return;
        }
        if ($event === 'updated') {
            // Follow-up writes while the payment is being recorded are part of payment.created.
            if (! self::changedBeyond($p, ['updated_at']) || $this->recorder->paymentCreatedHere($paymentId)) {
                return;
            }
            $this->recorder->record(E::PAYMENT_UPDATED, fn () => self::paymentIds($paymentId, $customerId));

            return;
        }
        // Model delete: the allocation may still be there now, so read it before commit.
        $ids = self::paymentIds($paymentId, $customerId);
        $this->recorder->record(E::PAYMENT_DELETED, $ids);
    }

    private function allocation(PaymentAllocation $a, string $event): void
    {
        $paymentId = (int) $a->payment_id;
        $invoiceId = (int) $a->sales_invoice_id;
        if ($paymentId <= 0) {
            return;
        }
        if ($event === 'created' && $this->recorder->paymentCreatedHere($paymentId)) {
            return; // part of payment.created
        }

        $this->recorder->record(E::PAYMENT_REALLOCATED, function () use ($paymentId, $invoiceId, $event): ?array {
            $payment = Payment::query()->find($paymentId);
            $invoice = $invoiceId > 0 ? SalesInvoice::withTrashed()->find($invoiceId) : null;
            $ids = [
                'paymentId' => $paymentId,
                'salesInvoiceId' => $invoiceId ?: null,
                'customerId' => $invoice?->customer_id ?? $payment?->customer_id,
                'branchId' => $invoice?->branch_id,
            ];
            if ($payment !== null && (string) ($payment->direction ?? 'inbound') !== 'inbound') {
                return null;
            }
            if ($event === 'deleted' && $payment === null) {
                // The payment went with its allocation (office "remove payment").
                app(FieldWebhookRecorder::class)->record(E::PAYMENT_DELETED, $ids);

                return null;
            }

            return $ids;
        });
    }

    /** @return array<string, int|null> */
    private static function paymentIds(int $paymentId, ?int $customerId): array
    {
        $alloc = PaymentAllocation::query()->where('payment_id', $paymentId)->orderBy('id')->first();
        $invoice = $alloc ? SalesInvoice::withTrashed()->find($alloc->sales_invoice_id) : null;

        return [
            'paymentId' => $paymentId,
            'customerId' => $invoice?->customer_id ?? $customerId,
            'salesInvoiceId' => $invoice?->id,
            'branchId' => $invoice?->branch_id,
        ];
    }

    private function schedule(InstallmentSchedule $s, string $event): void
    {
        if ($event === 'updated') {
            // A payment only moves paid_amount (and with it status): payment.* already covers that.
            $other = array_diff(array_keys($s->getChanges()), ['updated_at', 'paid_amount', 'status']);
            if ($other === [] && ($s->wasChanged('paid_amount') || ! $s->wasChanged('status'))) {
                return;
            }
        }
        $this->recordForPlan((int) $s->installment_plan_id, E::INSTALLMENT_SCHEDULE_CHANGED);
    }

    private function plan(InstallmentPlan $p, string $event): void
    {
        if ($event === 'updated' && ! self::changedBeyond($p, ['updated_at', 'remaining_amount', 'status'])) {
            return;
        }
        if ($event !== 'updated') {
            return; // creation/removal come with the invoice's own event
        }
        $this->recordForPlan((int) $p->id, E::INSTALLMENT_SCHEDULE_CHANGED);
    }

    private function debtWriteoff(InvoiceDebtWriteoff $w): void
    {
        $invoiceId = (int) $w->sales_invoice_id;
        $this->recorder->record(E::INSTALLMENT_SCHEDULE_WRITTEN_OFF, function () use ($invoiceId): ?array {
            $invoice = SalesInvoice::withTrashed()->find($invoiceId);

            return $invoice ? self::invoiceIds($invoice) : ['salesInvoiceId' => $invoiceId];
        });
    }

    private function recordForPlan(int $planId, string $type): void
    {
        if ($planId <= 0) {
            return;
        }
        $this->recorder->record($type, function () use ($planId): ?array {
            $invoiceId = InstallmentPlan::query()->whereKey($planId)->value('sales_invoice_id');
            $invoice = $invoiceId ? SalesInvoice::withTrashed()->find($invoiceId) : null;

            return $invoice ? self::invoiceIds($invoice) : null;
        });
    }
}
