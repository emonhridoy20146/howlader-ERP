<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\SalesInvoice;
use App\Models\User;
use App\Support\BranchAccess;
use Illuminate\Support\Collection;

/**
 * Finds the sale a complaint is about.
 *
 *  - Own branches: partial invoice number, customer name or phone.
 *  - Any branch: only an exact invoice number, or the customer's complete
 *    phone (11 digits) / NID (10, 13, 17 digits). That key is returned with
 *    the result and must come back with the form, so another branch's
 *    invoice can only be used by someone who really had the number.
 */
class ComplaintInvoiceLookup
{
    /**
     * @return list<array<string, mixed>>
     */
    public function search(string $q, ?User $user): array
    {
        $q = trim($q);
        if (mb_strlen($q) < 2) {
            return [];
        }

        $allowed = BranchAccess::allowedIds($user);
        $like = '%'.addcslashes($q, '%_\\').'%';

        $own = $this->base()
            ->when($allowed !== null, fn ($b) => $b->whereIn('branch_id', $allowed === [] ? [0] : $allowed))
            ->where(function ($w) use ($like): void {
                $w->where('invoice_number', 'like', $like)
                    ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', $like)->orWhere('phone', 'like', $like));
            })
            ->limit(15)
            ->get();

        [$key, $cross] = $this->crossBranch($q);

        $rows = [];
        foreach ($own as $inv) {
            $rows[$inv->id] = $this->toArray($inv, null);
        }
        foreach ($cross as $inv) {
            if (! isset($rows[$inv->id])) {
                $rows[$inv->id] = $this->toArray($inv, BranchAccess::canAccess($user, (int) $inv->branch_id) ? null : $key);
            }
        }

        return array_values($rows);
    }

    /**
     * May this user file a complaint on this invoice? Own branch always; another
     * branch only with the exact key the cross-branch search handed out.
     */
    public function mayUse(SalesInvoice $invoice, ?User $user, ?string $key): bool
    {
        if (BranchAccess::canAccess($user, (int) $invoice->branch_id)) {
            return true;
        }

        $key = trim((string) $key);
        if ($key === '') {
            return false;
        }
        if ($key === (string) $invoice->invoice_number) {
            return true;
        }

        $customer = $invoice->customer;

        return $customer !== null && $this->customerMatches($customer, $key);
    }

    /**
     * @return array{0: ?string, 1: Collection<int, SalesInvoice>}
     */
    private function crossBranch(string $q): array
    {
        $exact = $this->base()->where('invoice_number', $q)->limit(5)->get();
        if ($exact->isNotEmpty()) {
            return [$q, $exact];
        }

        $phone = CustomerExposureService::normalizePhone($q);
        $nid = CustomerExposureService::normalizeNid($q);
        $key = $phone ?? $nid;
        if ($key === null) {
            return [null, collect()];
        }

        $customerIds = app(CustomerExposureService::class)->findByIdentifier($phone, $nid)->pluck('id');

        return [$key, $customerIds->isEmpty() ? collect() : $this->base()->whereIn('customer_id', $customerIds)->limit(20)->get()];
    }

    private function customerMatches(Customer $customer, string $key): bool
    {
        if (CustomerExposureService::normalizeNid($key) !== null && $key === (string) $customer->id_number) {
            return true;
        }

        $phones = array_merge([(string) $customer->phone], is_array($customer->phone_numbers) ? $customer->phone_numbers : []);
        foreach ($phones as $phone) {
            if (CustomerExposureService::normalizePhone(is_string($phone) ? $phone : null) === CustomerExposureService::normalizePhone($key)
                && CustomerExposureService::normalizePhone($key) !== null) {
                return true;
            }
        }

        return false;
    }

    private function base()
    {
        return SalesInvoice::query()
            ->whereIn('status', ['posted', 'active', 'returned'])
            ->with([
                'customer:id,name,phone',
                'branch:id,name',
                'lines' => fn ($q) => $q->orderBy('id')->with([
                    'product:id,name,model_number,is_serialized',
                    'saleLineSerials.serialItem:id,serial_number,manufacturer_serial,status',
                ]),
            ])
            ->latest('invoice_date');
    }

    /**
     * @return array<string, mixed>
     */
    private function toArray(SalesInvoice $inv, ?string $crossKey): array
    {
        return [
            'id' => $inv->id,
            'invoice_number' => $inv->invoice_number,
            'invoice_date' => $inv->invoice_date?->toDateString(),
            'customer_id' => $inv->customer_id,
            'customer_name' => $inv->customer?->name,
            'branch_name' => $inv->branch?->name,
            'cross_branch' => $crossKey !== null,
            'lookup_key' => $crossKey,
            'lines' => $inv->lines->map(fn ($line) => [
                'id' => $line->id,
                'product_name' => trim(($line->product?->name ?? 'Item').($line->product?->model_number ? ' · '.$line->product->model_number : '')),
                'qty' => (int) $line->qty,
                'serials' => $line->saleLineSerials
                    ->filter(fn ($s) => $s->serialItem !== null)
                    ->map(fn ($s) => [
                        'id' => $s->serialItem->id,
                        'label' => $s->serialItem->serial_number ?: $s->serialItem->manufacturer_serial,
                    ])->values()->all(),
            ])->values()->all(),
        ];
    }
}
