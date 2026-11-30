<?php

namespace App\Services;

use App\Exceptions\InvalidStateException;
use App\Models\GoodsReceipt;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderShortfall;
use Illuminate\Support\Facades\DB;

/**
 * "Close short": the supplier delivered less than ordered and nothing more is
 * coming on this PO. The bill drops to what actually arrived and the missing
 * part is kept as a claim against the supplier.
 *
 * The PO's own totals are rewritten to the received value, so every existing
 * due / payable figure (PO page, supplier page, payment register, payables
 * report) follows automatically. The original order is preserved in
 * purchase_order_shortfalls.
 */
class PurchaseOrderShortCloseService
{
    public function __construct(
        private readonly PurchaseOrderChangeLogService $changeLog,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Value of what has not arrived yet, for the confirmation screen.
     */
    public function pendingShortValue(PurchaseOrder $po): float
    {
        return round((float) $po->lines->sum(
            fn ($line) => max(0, (int) $line->qty_ordered - (int) $line->qty_received) * (float) $line->unit_cost
        ), 2);
    }

    public function close(PurchaseOrder $purchaseOrder, ?string $note, int $actorId): PurchaseOrder
    {
        return DB::transaction(function () use ($purchaseOrder, $note, $actorId): PurchaseOrder {
            $po = PurchaseOrder::query()->with('lines.product')->lockForUpdate()->findOrFail($purchaseOrder->id);

            if (! in_array($po->status, ['approved', 'partially_received'], true)) {
                throw new InvalidStateException('Only approved or partially received purchase orders can be closed short.');
            }

            $receivedQty = (int) $po->lines->sum('qty_received');
            if ($receivedQty <= 0) {
                throw new InvalidStateException('Nothing has been received on this purchase order. Cancel it instead.');
            }

            $shortLines = $po->lines->filter(fn ($l) => (int) $l->qty_received < (int) $l->qty_ordered);
            if ($shortLines->isEmpty()) {
                throw new InvalidStateException('Every line is fully received; there is nothing to close short.');
            }

            if (GoodsReceipt::query()->where('purchase_order_id', $po->id)->where('status', 'draft')->exists()) {
                throw new InvalidStateException('This purchase order has a draft goods receipt. Post or delete it before closing short.');
            }

            $before = $this->changeLog->snapshot($po);
            $oldSubtotal = round((float) $po->subtotal_amount, 2);
            $oldTotal = round((float) $po->total_amount, 2);

            foreach ($shortLines as $line) {
                $short = (int) $line->qty_ordered - (int) $line->qty_received;
                PurchaseOrderShortfall::create([
                    'purchase_order_id' => $po->id,
                    'purchase_order_line_id' => (int) $line->qty_received > 0 ? $line->id : null,
                    'product_id' => $line->product_id,
                    'qty_ordered' => (int) $line->qty_ordered,
                    'qty_received' => (int) $line->qty_received,
                    'qty_short' => $short,
                    'unit_cost' => (float) $line->unit_cost,
                    'short_value' => round($short * (float) $line->unit_cost, 2),
                    'claim_status' => 'open',
                    'note' => $note,
                    'closed_by' => $actorId,
                    'closed_at' => now(),
                ]);

                if ((int) $line->qty_received === 0) {
                    // Nothing of this product arrived: the line leaves the bill.
                    $line->delete();
                } else {
                    $line->update([
                        'qty_ordered' => (int) $line->qty_received,
                        'line_total' => round((int) $line->qty_received * (float) $line->unit_cost, 2),
                    ]);
                }
            }

            $po->load('lines');
            $newSubtotal = round((float) $po->lines->sum('line_total'), 2);
            $ratio = $oldSubtotal > 0.009 ? $newSubtotal / $oldSubtotal : 0.0;
            // Discount and tax follow the merchandise that actually arrived; freight and
            // other additional costs were really spent, so they stay in full.
            $discount = round(min($newSubtotal, (float) $po->discount_amount * $ratio), 2);
            $tax = round((float) $po->tax_amount * $ratio, 2);
            $additional = round((float) $po->additional_cost_amount, 2);
            $newTotal = round(max(0, $newSubtotal - $discount + $tax + $additional), 2);

            $po->update([
                'subtotal_amount' => $newSubtotal,
                'discount_amount' => $discount,
                'tax_amount' => $tax,
                'total_amount' => $newTotal,
                'status' => 'received',
            ]);

            $po->refresh();
            $this->changeLog->recordUpdateIfChanged($po, $before, $this->changeLog->snapshot($po), $actorId);
            $this->audit->record('purchase_order.closed_short', $po, ['total_amount' => $oldTotal], [
                'po_number' => $po->po_number,
                'total_amount' => $newTotal,
                'claim_value' => round($oldTotal - $newTotal, 2),
                'note' => $note,
            ]);

            return $po;
        });
    }

    public function settleClaim(PurchaseOrderShortfall $shortfall, string $status, ?string $note, int $actorId): void
    {
        if (! in_array($status, ['settled', 'waived', 'open'], true)) {
            throw new InvalidStateException('Unknown claim status.');
        }

        $before = $shortfall->claim_status;
        $shortfall->update([
            'claim_status' => $status,
            'settled_by' => $status === 'open' ? null : $actorId,
            'settled_at' => $status === 'open' ? null : now(),
            'settled_note' => $note,
        ]);

        $this->audit->record('purchase_order.claim_'.$status, $shortfall->purchaseOrder ?? 'PurchaseOrder', ['claim_status' => $before], [
            'claim_status' => $status,
            'shortfall_id' => $shortfall->id,
            'value' => (float) $shortfall->short_value,
            'note' => $note,
        ], (int) $shortfall->purchase_order_id);
    }
}
