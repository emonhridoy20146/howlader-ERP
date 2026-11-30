<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per purchase order line that was closed short: what was ordered,
 * what arrived, and the value still claimed from the supplier.
 * New table only; no existing table is changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_order_shortfalls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_order_id')->constrained('purchase_orders')->cascadeOnDelete();
            $table->foreignId('purchase_order_line_id')->nullable()->constrained('purchase_order_lines')->nullOnDelete();
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->unsignedInteger('qty_ordered');
            $table->unsignedInteger('qty_received');
            $table->unsignedInteger('qty_short');
            $table->decimal('unit_cost', 12, 2)->default(0);
            $table->decimal('short_value', 14, 2)->default(0);
            // open = still owed by supplier; settled = supplier made it good; waived = written off.
            $table->string('claim_status', 20)->default('open');
            $table->text('note')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('settled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('settled_at')->nullable();
            $table->text('settled_note')->nullable();
            $table->timestamps();

            $table->index(['purchase_order_id', 'claim_status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_order_shortfalls');
    }
};
