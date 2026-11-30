<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Complaints can now be taken from the sale invoice:
 *  - sales_invoice_line_id: the invoice line the complaint is about (nullable).
 *  - serial_item_id becomes nullable so quantity-only products can get a job.
 * Existing rows keep their serial and get a null line id; nothing is rewritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_jobs', function (Blueprint $table) {
            $table->unsignedBigInteger('serial_item_id')->nullable()->change();
            $table->foreignId('sales_invoice_line_id')->nullable()->after('serial_item_id')->constrained('sales_invoice_lines')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('service_jobs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sales_invoice_line_id');
        });
        // serial_item_id is left nullable on rollback: jobs without a serial may
        // exist by then, and forcing NOT NULL would fail.
    }
};
