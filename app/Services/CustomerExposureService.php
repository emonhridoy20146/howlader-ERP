<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Location;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Read-only money summary of a customer (and of the people they guarantee)
 * across branches. It deliberately returns only totals per branch, never
 * invoice ids or links, so staff of one branch can judge sales risk without
 * being able to open another branch's documents.
 */
class CustomerExposureService
{
    private const OPEN_STATUSES = ['posted', 'active'];

    /**
     * Normalise a Bangladeshi mobile number to 01XXXXXXXXX, or null when the
     * input is not a complete number.
     */
    public static function normalizePhone(?string $raw): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $raw) ?? '';
        if (str_starts_with($digits, '880') && strlen($digits) === 13) {
            $digits = '0'.substr($digits, 3);
        }

        return preg_match('/^01\d{9}$/', $digits) === 1 ? $digits : null;
    }

    /**
     * A complete NID is 10, 13 or 17 digits.
     */
    public static function normalizeNid(?string $raw): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $raw) ?? '';

        return in_array(strlen($digits), [10, 13, 17], true) ? $digits : null;
    }

    /**
     * Customers whose main phone, extra phones or NID match exactly.
     *
     * @return Collection<int, Customer>
     */
    public function findByIdentifier(?string $phone, ?string $nid): Collection
    {
        $phone = self::normalizePhone($phone);
        $nid = self::normalizeNid($nid);
        if ($phone === null && $nid === null) {
            return collect();
        }

        return Customer::query()
            ->where(function ($q) use ($phone, $nid): void {
                if ($phone !== null) {
                    $q->orWhere('phone', $phone)
                        ->orWhere('phone_numbers', 'like', '%"'.$phone.'"%');
                }
                if ($nid !== null) {
                    $q->orWhere('id_number', $nid);
                }
            })
            ->limit(10)
            ->get(['id', 'name', 'phone', 'customer_code', 'branch_id', 'id_number']);
    }

    /**
     * Due / overdue totals per customer, optionally limited to some branches.
     *
     * @param  list<int>  $customerIds
     * @param  list<int>|null  $branchIds  null = every branch
     * @return array<int, array{due: float, overdue: float, credit_due: float, installment_due: float, invoices: int}>
     */
    public function totalsForCustomers(array $customerIds, ?array $branchIds = null): array
    {
        $out = [];
        foreach ($this->branchRows($customerIds, $branchIds) as $row) {
            $id = (int) $row['customer_id'];
            $out[$id] ??= ['due' => 0.0, 'overdue' => 0.0, 'credit_due' => 0.0, 'installment_due' => 0.0, 'invoices' => 0];
            $out[$id]['due'] += $row['due'];
            $out[$id]['overdue'] += $row['overdue'];
            $out[$id]['credit_due'] += $row['credit_due'];
            $out[$id]['installment_due'] += $row['installment_due'];
            $out[$id]['invoices'] += $row['invoices'];
        }

        foreach ($out as &$t) {
            foreach (['due', 'overdue', 'credit_due', 'installment_due'] as $k) {
                $t[$k] = round($t[$k], 2);
            }
        }

        return $out;
    }

    /**
     * Full cross-branch insight for one customer: their own purchases plus
     * everyone they stand guarantor for.
     *
     * @return array<string, mixed>
     */
    public function insight(Customer $customer): array
    {
        $own = $this->branchRows([$customer->id], null);

        return [
            'customer' => [
                'id' => $customer->id,
                'name' => $customer->name,
                'phone' => $customer->phone,
                'customer_code' => $customer->customer_code,
            ],
            'purchases' => $this->summarise($own),
            'guarantees' => $this->guarantees($customer),
        ];
    }

    /**
     * Customers this person guarantees (by guarantor link, phone or NID), with
     * the guaranteed customers' outstanding money.
     *
     * @return array<string, mixed>
     */
    private function guarantees(Customer $guarantor): array
    {
        $phones = collect([$guarantor->phone])
            ->merge(is_array($guarantor->phone_numbers) ? $guarantor->phone_numbers : [])
            ->map(fn ($p) => self::normalizePhone(is_string($p) ? $p : null))
            ->filter()
            ->unique()
            ->values();
        $nid = self::normalizeNid($guarantor->id_number);

        $customerIds = DB::table('sales_invoices')
            ->whereNull('deleted_at')
            ->whereIn('status', self::OPEN_STATUSES)
            ->where('customer_id', '!=', $guarantor->id)
            ->where(function ($q) use ($guarantor, $phones, $nid): void {
                $q->where('guarantor_id', $guarantor->id);
                foreach ($phones as $phone) {
                    $q->orWhere('guarantor_phone_numbers', 'like', '%"'.$phone.'"%');
                }
                if ($nid !== null) {
                    $q->orWhere('guarantor_nid_number', $nid);
                }
            })
            ->distinct()
            ->limit(50)
            ->pluck('customer_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($customerIds === []) {
            return ['count' => 0, 'due' => 0.0, 'overdue' => 0.0, 'customers' => []];
        }

        $rows = $this->branchRows($customerIds, null);
        $names = Customer::query()->whereIn('id', $customerIds)->pluck('name', 'id');
        $branchNames = $this->branchNames(array_column($rows, 'branch_id'));

        $byCustomer = [];
        foreach ($rows as $row) {
            $id = (int) $row['customer_id'];
            $byCustomer[$id] ??= ['name' => (string) ($names[$id] ?? '—'), 'branches' => [], 'due' => 0.0, 'overdue' => 0.0];
            $byCustomer[$id]['due'] += $row['due'];
            $byCustomer[$id]['overdue'] += $row['overdue'];
            $byCustomer[$id]['branches'][] = $branchNames[(int) $row['branch_id']] ?? '—';
        }

        $list = collect($byCustomer)->map(fn ($c) => [
            'name' => $c['name'],
            'branches' => array_values(array_unique($c['branches'])),
            'due' => round($c['due'], 2),
            'overdue' => round($c['overdue'], 2),
        ])->sortByDesc('overdue')->values()->all();

        return [
            'count' => count($customerIds),
            'due' => round(array_sum(array_column($list, 'due')), 2),
            'overdue' => round(array_sum(array_column($list, 'overdue')), 2),
            'customers' => $list,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function summarise(array $rows): array
    {
        $branchNames = $this->branchNames(array_column($rows, 'branch_id'));
        $branches = array_map(fn ($r) => [
            'branch' => $branchNames[(int) $r['branch_id']] ?? '—',
            'invoices' => $r['invoices'],
            'due' => round($r['due'], 2),
            'overdue' => round($r['overdue'], 2),
            'last_purchase' => $r['last_purchase'],
        ], $rows);

        usort($branches, fn ($a, $b) => strcmp((string) $b['last_purchase'], (string) $a['last_purchase']));

        return [
            'invoices' => array_sum(array_column($rows, 'invoices')),
            'due' => round(array_sum(array_column($rows, 'due')), 2),
            'overdue' => round(array_sum(array_column($rows, 'overdue')), 2),
            'branches' => $branches,
        ];
    }

    /**
     * One row per (customer, branch) with open invoices.
     *
     * @param  list<int>  $customerIds
     * @param  list<int>|null  $branchIds
     * @return list<array{customer_id: int, branch_id: int, invoices: int, due: float, credit_due: float, installment_due: float, overdue: float, last_purchase: ?string}>
     */
    private function branchRows(array $customerIds, ?array $branchIds): array
    {
        if ($customerIds === [] || $branchIds === []) {
            return [];
        }

        $today = now()->toDateString();

        $invoiceRows = DB::table('sales_invoices')
            ->whereNull('deleted_at')
            ->whereIn('customer_id', $customerIds)
            ->whereIn('status', self::OPEN_STATUSES)
            ->when($branchIds !== null, fn ($q) => $q->whereIn('branch_id', $branchIds))
            ->groupBy('customer_id', 'branch_id')
            ->selectRaw('customer_id, branch_id, COUNT(*) as invoices, MAX(invoice_date) as last_purchase')
            ->selectRaw('SUM(CASE WHEN amount_due > 0 THEN amount_due ELSE 0 END) as due')
            ->selectRaw("SUM(CASE WHEN sale_type = 'credit' AND amount_due > 0 THEN amount_due ELSE 0 END) as credit_due")
            ->selectRaw("SUM(CASE WHEN sale_type = 'installment' AND amount_due > 0 THEN amount_due ELSE 0 END) as installment_due")
            ->selectRaw("SUM(CASE WHEN sale_type = 'credit' AND amount_due > 0 AND credit_due_date IS NOT NULL AND credit_due_date < ? THEN amount_due ELSE 0 END) as credit_overdue", [$today])
            ->get();

        $installmentOverdue = DB::table('installment_schedules as s')
            ->join('installment_plans as p', 'p.id', '=', 's.installment_plan_id')
            ->join('sales_invoices as i', 'i.id', '=', 'p.sales_invoice_id')
            ->whereNull('i.deleted_at')
            ->whereIn('i.customer_id', $customerIds)
            ->whereIn('i.status', self::OPEN_STATUSES)
            ->when($branchIds !== null, fn ($q) => $q->whereIn('i.branch_id', $branchIds))
            ->where('s.status', '!=', 'paid')
            ->where('s.due_date', '<', $today)
            ->groupBy('i.customer_id', 'i.branch_id')
            ->selectRaw('i.customer_id, i.branch_id, SUM(s.due_amount + COALESCE(s.late_fee_amount, 0) - COALESCE(s.paid_amount, 0)) as overdue')
            ->get()
            ->keyBy(fn ($r) => $r->customer_id.'-'.$r->branch_id);

        return $invoiceRows->map(function ($r) use ($installmentOverdue): array {
            $instOverdue = (float) ($installmentOverdue[$r->customer_id.'-'.$r->branch_id]->overdue ?? 0);

            return [
                'customer_id' => (int) $r->customer_id,
                'branch_id' => (int) $r->branch_id,
                'invoices' => (int) $r->invoices,
                'due' => (float) $r->due,
                'credit_due' => (float) $r->credit_due,
                'installment_due' => (float) $r->installment_due,
                'overdue' => (float) $r->credit_overdue + max(0.0, $instOverdue),
                'last_purchase' => $r->last_purchase ? substr((string) $r->last_purchase, 0, 10) : null,
            ];
        })->values()->all();
    }

    /**
     * @param  array<int, mixed>  $ids
     * @return array<int, string>
     */
    private function branchNames(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        if ($ids === []) {
            return [];
        }

        return Location::query()->whereIn('id', $ids)->pluck('name', 'id')->map(fn ($n) => (string) $n)->all();
    }
}
