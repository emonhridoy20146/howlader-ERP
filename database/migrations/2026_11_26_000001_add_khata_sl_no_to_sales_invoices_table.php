<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Khata (paper ledger) serial number for credit and installment sales.
 * Nullable: invoices created before this feature keep no value. Uniqueness per
 * branch is enforced in validation (not a DB constraint) so branch changes and
 * soft-deleted invoices never fail at the database level.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_invoices', function (Blueprint $table) {
            $table->string('khata_sl_no', 50)->nullable()->after('sale_type');
            $table->index(['branch_id', 'khata_sl_no'], 'sales_invoices_branch_khata_sl_no_index');
        });
    }

    public function down(): void
    {
        Schema::table('sales_invoices', function (Blueprint $table) {
            $table->dropIndex('sales_invoices_branch_khata_sl_no_index');
            $table->dropColumn('khata_sl_no');
        });
    }
};
