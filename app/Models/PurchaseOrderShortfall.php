<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PurchaseOrderShortfall extends Model
{
    protected $fillable = [
        'purchase_order_id', 'purchase_order_line_id', 'product_id', 'qty_ordered', 'qty_received', 'qty_short',
        'unit_cost', 'short_value', 'claim_status', 'note', 'closed_by', 'closed_at',
        'settled_by', 'settled_at', 'settled_note',
    ];

    protected function casts(): array
    {
        return [
            'closed_at' => 'datetime',
            'settled_at' => 'datetime',
            'unit_cost' => 'decimal:2',
            'short_value' => 'decimal:2',
        ];
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function closedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }
}
