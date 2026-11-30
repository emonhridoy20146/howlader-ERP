<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

class Product extends Model
{
    use HasFactory;

    protected static function booted(): void
    {
        static::saving(function (Product $product): void {
            $m = $product->model_number;
            if ($m === null) {
                return;
            }
            $trimmed = trim((string) $m);
            $product->model_number = $trimmed === '' ? null : $trimmed;
        });

        // Audit trail for price changes, whichever screen made them.
        static::updated(function (Product $product): void {
            $fields = ['default_purchase_price', 'default_sale_price', 'maximum_deductible'];
            $changed = array_values(array_filter($fields, fn ($f) => $product->wasChanged($f)));
            if ($changed === [] || ! auth()->check()) {
                return;
            }

            $before = [];
            $after = ['product' => $product->sku.' · '.$product->name];
            foreach ($changed as $f) {
                $before[$f] = $product->getOriginal($f);
                $after[$f] = $product->getAttribute($f);
            }

            app(\App\Services\AuditLogger::class)->record('product.price_changed', $product, $before, $after);
        });
    }

    protected $fillable = [
        'dizicashier_uuid',
        'sku',
        'barcode',
        'brand_id',
        'category_id',
        'name',
        'model_number',
        'description',
        'warranty_months',
        'default_purchase_price',
        'default_sale_price',
        'maximum_deductible',
        'reorder_level',
        'unit_of_measure',
        'is_serialized',
        'is_active',
        'photo_path',
    ];

    protected function casts(): array
    {
        return [
            'is_serialized' => 'boolean',
            'is_active' => 'boolean',
            'maximum_deductible' => 'decimal:2',
        ];
    }

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function locationPrices(): HasMany
    {
        return $this->hasMany(LocationProductPrice::class);
    }

    public function inventoryBalances(): HasMany
    {
        return $this->hasMany(InventoryBalance::class);
    }

    public function photoUrl(): ?string
    {
        if ($this->photo_path === null || $this->photo_path === '') {
            return null;
        }

        return Storage::disk('public')->url($this->photo_path);
    }
}
