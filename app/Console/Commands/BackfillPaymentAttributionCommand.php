<?php

namespace App\Console\Commands;

use App\Models\Payment;
use App\Services\InstallmentAdvanceService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Fills payments.branch_id and payments.source on rows recorded before those columns existed.
 *
 * Safe on the live database: works in small id-ordered chunks (short UPDATE ... WHERE id IN (...) statements,
 * one chunk per transaction), only writes columns that are still NULL, never touches amounts, allocations,
 * postings or updated_at, and fires no model events. Running it again changes nothing.
 *
 * Source rules (first match wins):
 *   1. a field_payment_requests row points at the payment, or notes start with "[field_app]" → field_app
 *   2. notes start with "[historical_payment]" or "[no_wallet_gl]"                          → historical
 *   3. notes contain "[backfill]"                                                            → backfill
 *   4. reference_no is "Installment advance payment"                                        → installment_advance
 *   5. created within the posting window of the invoice it is allocated to, by the user who posted it → pos_posting
 *   6. anything else                                                                         → office
 *
 * Branch: the branch of the first invoice the payment is allocated to; for refunds, the return order's branch.
 */
class BackfillPaymentAttributionCommand extends Command
{
    protected $signature = 'payments:backfill-attribution
        {--dry-run : Count what would change without writing}
        {--chunk=500 : Payments per chunk}
        {--sleep=0 : Milliseconds to pause between chunks (eases load on a busy server)}
        {--posting-window=600 : Seconds after the invoice was posted in which a payment by the posting user counts as taken at posting}
        {--fill-posting-referrer : Also set referrer_employee_id = invoice referrer on pos_posting payments that have none}';

    protected $description = 'Fill payments.branch_id / payments.source on old rows (chunked, idempotent, only NULL columns)';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $chunk = max(50, min(5000, (int) $this->option('chunk')));
        $sleepMs = max(0, (int) $this->option('sleep'));
        $window = max(0, (int) $this->option('posting-window'));

        $pending = DB::table('payments')->where(fn ($q) => $q->whereNull('source')->orWhereNull('branch_id'));
        $this->info('Payments missing source or branch: '.(clone $pending)->count().($dryRun ? ' (dry run)' : ''));

        $sourceCounts = array_fill_keys(Payment::SOURCES, 0);
        $branchFilled = 0;

        $pending->select(['id', 'direction', 'reference_no', 'notes', 'recorded_by', 'created_at', 'source', 'branch_id'])
            ->orderBy('id')
            ->chunkById($chunk, function (Collection $rows) use ($dryRun, $window, $sleepMs, &$sourceCounts, &$branchFilled): void {
                $ids = $rows->pluck('id')->all();
                $fieldIds = DB::table('field_payment_requests')->whereIn('payment_id', $ids)->pluck('payment_id')->flip();
                $invoices = $this->firstInvoiceByPayment($ids);
                $refundBranches = $this->refundBranchByPayment($ids);

                $sourceUpdates = [];
                $branchUpdates = [];
                foreach ($rows as $row) {
                    $invoice = $invoices->get($row->id);
                    if ($row->source === null) {
                        $sourceUpdates[$this->classify($row, $fieldIds->has($row->id), $invoice, $window)][] = $row->id;
                    }
                    $branch = $invoice->branch_id ?? $refundBranches->get($row->id);
                    if ($row->branch_id === null && $branch !== null) {
                        $branchUpdates[(int) $branch][] = $row->id;
                    }
                }

                foreach ($sourceUpdates as $source => $sourceIds) {
                    $sourceCounts[$source] += count($sourceIds);
                }
                $branchFilled += array_sum(array_map('count', $branchUpdates));

                if (! $dryRun) {
                    DB::transaction(function () use ($sourceUpdates, $branchUpdates): void {
                        foreach ($sourceUpdates as $source => $sourceIds) {
                            DB::table('payments')->whereIn('id', $sourceIds)->whereNull('source')->update(['source' => $source]);
                        }
                        foreach ($branchUpdates as $branch => $branchIds) {
                            DB::table('payments')->whereIn('id', $branchIds)->whereNull('branch_id')->update(['branch_id' => $branch]);
                        }
                    });
                }

                if ($sleepMs > 0) {
                    usleep($sleepMs * 1000);
                }
            }, 'id');

        foreach ($sourceCounts as $source => $count) {
            $this->line(sprintf('  source %-20s %d', $source, $count));
        }
        $this->line('  branch filled          '.$branchFilled);

        if ($this->option('fill-posting-referrer')) {
            $this->line('  referrer filled        '.$this->fillPostingReferrers($dryRun, $chunk, $sleepMs));
        }

        $this->info($dryRun ? 'Dry run: nothing written.' : 'Done.');

        return self::SUCCESS;
    }

    private function classify(object $row, bool $hasFieldRequest, ?object $invoice, int $window): string
    {
        $notes = (string) ($row->notes ?? '');

        if ($hasFieldRequest || str_starts_with($notes, Payment::FIELD_APP_NOTE_PREFIX)) {
            return Payment::SOURCE_FIELD_APP;
        }
        if (str_starts_with($notes, Payment::HISTORICAL_PAYMENT_NOTE_PREFIX) || str_starts_with($notes, Payment::SKIP_WALLET_GL_NOTE_PREFIX)) {
            return Payment::SOURCE_HISTORICAL;
        }
        if (str_contains($notes, Payment::BACKFILL_NOTE_MARKER)) {
            return Payment::SOURCE_BACKFILL;
        }
        if (InstallmentAdvanceService::isAdvanceReference($row->reference_no)) {
            return Payment::SOURCE_INSTALLMENT_ADVANCE;
        }
        if ($row->direction === 'inbound' && $this->takenAtPosting($row, $invoice, $window)) {
            return Payment::SOURCE_POS_POSTING;
        }

        return Payment::SOURCE_OFFICE;
    }

    private function takenAtPosting(object $row, ?object $invoice, int $window): bool
    {
        if ($invoice === null || $invoice->posted_at === null || $row->created_at === null) {
            return false;
        }
        if ($invoice->posted_by !== null && $row->recorded_by !== null && (int) $invoice->posted_by !== (int) $row->recorded_by) {
            return false;
        }

        $seconds = Carbon::parse($row->created_at)->getTimestamp() - Carbon::parse($invoice->posted_at)->getTimestamp();

        return $seconds >= -60 && $seconds <= $window;
    }

    /**
     * Branch, posting time/user and referrer of the first invoice (lowest allocation id) each payment went to.
     *
     * @param  list<int>  $paymentIds
     * @return Collection<int, object>
     */
    private function firstInvoiceByPayment(array $paymentIds): Collection
    {
        return DB::table('payment_allocations as pa')
            ->join('sales_invoices as si', 'si.id', '=', 'pa.sales_invoice_id')
            ->whereIn('pa.payment_id', $paymentIds)
            ->orderBy('pa.id')
            ->get(['pa.payment_id', 'si.id as invoice_id', 'si.branch_id', 'si.posted_at', 'si.posted_by', 'si.referrer_id'])
            ->unique('payment_id')
            ->keyBy('payment_id');
    }

    /**
     * @param  list<int>  $paymentIds
     * @return Collection<int, int>
     */
    private function refundBranchByPayment(array $paymentIds): Collection
    {
        return DB::table('return_refund_allocations as rra')
            ->join('return_refunds as rr', 'rr.id', '=', 'rra.return_refund_id')
            ->join('return_orders as ro', 'ro.id', '=', 'rr.return_order_id')
            ->whereIn('rra.payment_id', $paymentIds)
            ->orderBy('rra.id')
            ->get(['rra.payment_id', 'ro.branch_id'])
            ->unique('payment_id')
            ->mapWithKeys(fn ($r) => [(int) $r->payment_id => (int) $r->branch_id]);
    }

    private function fillPostingReferrers(bool $dryRun, int $chunk, int $sleepMs): int
    {
        $filled = 0;
        DB::table('payments')
            ->where('source', Payment::SOURCE_POS_POSTING)
            ->where('direction', 'inbound')
            ->whereNull('referrer_employee_id')
            ->select(['id'])
            ->orderBy('id')
            ->chunkById($chunk, function (Collection $rows) use ($dryRun, $sleepMs, &$filled): void {
                $byReferrer = [];
                foreach ($this->firstInvoiceByPayment($rows->pluck('id')->all()) as $paymentId => $invoice) {
                    if ($invoice->referrer_id !== null) {
                        $byReferrer[(int) $invoice->referrer_id][] = (int) $paymentId;
                    }
                }
                $filled += array_sum(array_map('count', $byReferrer));

                if (! $dryRun) {
                    DB::transaction(function () use ($byReferrer): void {
                        foreach ($byReferrer as $referrer => $ids) {
                            DB::table('payments')->whereIn('id', $ids)->whereNull('referrer_employee_id')->update(['referrer_employee_id' => $referrer]);
                        }
                    });
                }

                if ($sleepMs > 0) {
                    usleep($sleepMs * 1000);
                }
            }, 'id');

        return $filled;
    }
}
