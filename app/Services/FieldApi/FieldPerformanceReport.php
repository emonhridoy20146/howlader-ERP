<?php

namespace App\Services\FieldApi;

use App\Models\Employee;
use App\Models\Location;
use App\Models\Payment;
use App\Models\SalesInvoice;
use App\Services\InstallmentAdvanceService;
use Illuminate\Support\Facades\DB;

/**
 * Sales and collections per branch and per employee for GET /api/field/v1/performance. Read-only.
 *
 * Sales: invoices counted as sales elsewhere (posted + active installment, {@see SalesInvoice::scopeCountedAsPostedSale()}),
 * minus fully returned ones, by invoice_date, credited to the invoice referrer (sales_invoices.referrer_id) and split by
 * sale type (cash = sale_type 'default').
 *
 * Collections: inbound payment allocations (cash part, payment_allocations.allocated_amount) by payment_date, on the
 * same set of invoices, credited to the collecting employee (payments.referrer_employee_id), in the invoice's branch.
 * Kind: down_payment (installment advance), at_sale (taken at posting), installment, due (credit / cash invoices).
 * Channel: field_app (recorded through the field API) or office (everything else).
 *
 * Without an employee filter, per branch: sum(employees) + unattributed = totals, and sum(branches) = totals.
 */
final class FieldPerformanceReport
{
    private const SALE_TYPES = ['cash', 'credit', 'installment'];

    private const COLLECTION_KINDS = ['down_payment', 'at_sale', 'installment', 'due'];

    private const CHANNELS = ['field_app', 'office'];

    /**
     * @return array<string, mixed>
     */
    public function build(string $from, string $to, ?int $branchId, ?int $employeeId): array
    {
        /** @var array<int, array{employees: array<int, array<string, mixed>>, unattributed: array<string, mixed>}> $branches */
        $branches = [];
        $knownEmployees = Employee::query()->pluck('id')->flip();
        // Ensures the branch (and person) bucket exists; returns [branch id, employee id or null for unattributed].
        $bucket = function ($branch, $employeeId) use (&$branches, $knownEmployees): array {
            $branch = (int) $branch;
            $employee = $employeeId !== null && $knownEmployees->has((int) $employeeId) ? (int) $employeeId : null;
            $branches[$branch] ??= ['employees' => [], 'unattributed' => $this->emptyMetrics()];
            if ($employee !== null) {
                $branches[$branch]['employees'][$employee] ??= $this->emptyMetrics();
            }

            return [$branch, $employee];
        };

        foreach ($this->salesRows($from, $to, $branchId, $employeeId) as $row) {
            [$b, $e] = $bucket($row->branch_id, $row->referrer_id);
            $type = match ($row->sale_type) {
                'credit' => 'credit',
                'installment' => 'installment',
                default => 'cash',
            };
            if ($e !== null) {
                $branches[$b]['employees'][$e]['sales'][$type]['count'] += (int) $row->invoice_count;
                $branches[$b]['employees'][$e]['sales'][$type]['amount'] += (float) $row->amount;
            } else {
                $branches[$b]['unattributed']['sales'][$type]['count'] += (int) $row->invoice_count;
                $branches[$b]['unattributed']['sales'][$type]['amount'] += (float) $row->amount;
            }
        }

        foreach ($this->collectionRows($from, $to, $branchId, $employeeId) as $row) {
            [$b, $e] = $bucket($row->branch_id, $row->employee_id);
            if ($e !== null) {
                $branches[$b]['employees'][$e]['collections'][$row->kind][$row->channel] += (float) $row->amount;
                $branches[$b]['employees'][$e]['collections'][$row->kind]['payment_count'] += (int) $row->payment_count;
            } else {
                $branches[$b]['unattributed']['collections'][$row->kind][$row->channel] += (float) $row->amount;
                $branches[$b]['unattributed']['collections'][$row->kind]['payment_count'] += (int) $row->payment_count;
            }
        }

        $employeeInfo = Employee::query()
            ->whereIn('id', collect($branches)->flatMap(fn ($b) => array_keys($b['employees']))->unique()->all())
            ->get()
            ->keyBy('id');
        $locations = Location::query()->whereIn('id', array_keys($branches))->get()->keyBy('id');

        $grand = $this->emptyMetrics();
        $outBranches = [];
        ksort($branches);
        foreach ($branches as $id => $branch) {
            $totals = $branch['unattributed'];
            $employees = [];
            ksort($branch['employees']);
            foreach ($branch['employees'] as $empId => $metrics) {
                $totals = $this->add($totals, $metrics);
                $e = $employeeInfo->get($empId);
                $employees[] = [
                    'employee_id' => (int) $empId,
                    'employee_code' => $e?->employee_code,
                    'name' => $e?->fullName(),
                    'user_id' => $e?->user_id !== null ? (int) $e->user_id : null,
                ] + $this->present($metrics);
            }
            $grand = $this->add($grand, $totals);
            $loc = $locations->get($id);
            $outBranches[] = [
                'branch_id' => (int) $id,
                'branch_code' => $loc?->code,
                'branch_name' => $loc?->name,
                'totals' => $this->present($totals),
                'unattributed' => $this->present($branch['unattributed']),
                'employees' => $employees,
            ];
        }

        return [
            'from' => $from,
            'to' => $to,
            'branch_id' => $branchId,
            'employee_id' => $employeeId,
            'currency' => 'BDT',
            'totals' => $this->present($grand),
            'branches' => $outBranches,
        ];
    }

    /** @return iterable<object> */
    private function salesRows(string $from, string $to, ?int $branchId, ?int $employeeId): iterable
    {
        return SalesInvoice::query()
            ->countedAsPostedSale()
            ->excludingFullyReturned()
            ->whereDate('sales_invoices.invoice_date', '>=', $from)
            ->whereDate('sales_invoices.invoice_date', '<=', $to)
            ->when($branchId !== null, fn ($q) => $q->where('sales_invoices.branch_id', $branchId))
            ->when($employeeId !== null, fn ($q) => $q->where('sales_invoices.referrer_id', $employeeId))
            ->toBase()
            ->groupBy('sales_invoices.branch_id', 'sales_invoices.referrer_id', 'sales_invoices.sale_type')
            ->selectRaw('sales_invoices.branch_id, sales_invoices.referrer_id, sales_invoices.sale_type, COUNT(*) as invoice_count, COALESCE(SUM(sales_invoices.grand_total), 0) as amount')
            ->get();
    }

    /** @return iterable<object> */
    private function collectionRows(string $from, string $to, ?int $branchId, ?int $employeeId): iterable
    {
        $kind = "CASE WHEN payments.source = 'installment_advance' OR payments.reference_no = ? THEN 'down_payment'"
            ." WHEN payments.source = 'pos_posting' THEN 'at_sale'"
            ." WHEN sales_invoices.sale_type = 'installment' THEN 'installment' ELSE 'due' END";
        $channel = "CASE WHEN payments.source = 'field_app' OR (payments.source IS NULL AND payments.notes LIKE ?) THEN 'field_app' ELSE 'office' END";
        $bindings = [InstallmentAdvanceService::REFERENCE, Payment::FIELD_APP_NOTE_PREFIX.'%'];

        // The CASE labels are computed in a subquery and grouped outside it:
        // MySQL ONLY_FULL_GROUP_BY cannot match a GROUP BY CASE that carries
        // bound placeholders against the same CASE in the select list.
        $lines = SalesInvoice::query()
            ->countedAsPostedSale()
            ->excludingFullyReturned()
            ->join('payment_allocations', 'payment_allocations.sales_invoice_id', '=', 'sales_invoices.id')
            ->join('payments', 'payments.id', '=', 'payment_allocations.payment_id')
            ->where('payments.direction', 'inbound')
            ->whereDate('payments.payment_date', '>=', $from)
            ->whereDate('payments.payment_date', '<=', $to)
            ->when($branchId !== null, fn ($q) => $q->where('sales_invoices.branch_id', $branchId))
            ->when($employeeId !== null, fn ($q) => $q->where('payments.referrer_employee_id', $employeeId))
            ->toBase()
            ->selectRaw(
                "sales_invoices.branch_id as branch_id, payments.referrer_employee_id as employee_id, {$kind} as kind, {$channel} as channel,"
                .' payments.id as payment_id, payment_allocations.allocated_amount as allocated_amount',
                $bindings,
            );

        return DB::query()
            ->fromSub($lines, 'collection_lines')
            ->selectRaw('branch_id, employee_id, kind, channel, COUNT(DISTINCT payment_id) as payment_count, COALESCE(SUM(allocated_amount), 0) as amount')
            ->groupBy('branch_id', 'employee_id', 'kind', 'channel')
            ->get();
    }

    /** @return array<string, mixed> */
    private function emptyMetrics(): array
    {
        $sales = [];
        foreach (self::SALE_TYPES as $type) {
            $sales[$type] = ['count' => 0, 'amount' => 0.0];
        }
        $collections = [];
        foreach (self::COLLECTION_KINDS as $kind) {
            $collections[$kind] = ['field_app' => 0.0, 'office' => 0.0, 'payment_count' => 0];
        }

        return ['sales' => $sales, 'collections' => $collections];
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     * @return array<string, mixed>
     */
    private function add(array $a, array $b): array
    {
        foreach (self::SALE_TYPES as $type) {
            $a['sales'][$type]['count'] += $b['sales'][$type]['count'];
            $a['sales'][$type]['amount'] += $b['sales'][$type]['amount'];
        }
        foreach (self::COLLECTION_KINDS as $kind) {
            foreach ([...self::CHANNELS, 'payment_count'] as $k) {
                $a['collections'][$kind][$k] += $b['collections'][$kind][$k];
            }
        }

        return $a;
    }

    /**
     * Money as "0.00" strings (same as the rest of this API). Payment counts are per kind and channel group,
     * so a payment split over two invoices of different kinds counts once in each.
     *
     * @param  array<string, mixed>  $m
     * @return array<string, mixed>
     */
    private function present(array $m): array
    {
        $money = fn (float $v): string => FieldCustomerPresenter::money($v);

        $sales = ['count' => 0, 'amount' => 0.0];
        $salesOut = [];
        foreach (self::SALE_TYPES as $type) {
            $sales['count'] += $m['sales'][$type]['count'];
            $sales['amount'] += $m['sales'][$type]['amount'];
            $salesOut[$type] = ['count' => $m['sales'][$type]['count'], 'amount' => $money($m['sales'][$type]['amount'])];
        }

        $collectionsOut = [];
        $channelTotals = array_fill_keys(self::CHANNELS, 0.0);
        foreach (self::COLLECTION_KINDS as $kind) {
            $row = $m['collections'][$kind];
            $collectionsOut[$kind] = [
                'amount' => $money($row['field_app'] + $row['office']),
                'field_app' => $money($row['field_app']),
                'office' => $money($row['office']),
                'payment_count' => $row['payment_count'],
            ];
            foreach (self::CHANNELS as $c) {
                $channelTotals[$c] += $row[$c];
            }
        }

        return [
            'sales' => ['count' => $sales['count'], 'amount' => $money($sales['amount'])] + $salesOut,
            'collections' => [
                'amount' => $money($channelTotals['field_app'] + $channelTotals['office']),
                'field_app' => $money($channelTotals['field_app']),
                'office' => $money($channelTotals['office']),
            ] + $collectionsOut,
        ];
    }
}
