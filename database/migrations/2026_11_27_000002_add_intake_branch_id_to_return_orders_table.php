<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Branch that physically took the return in, when it differs from the branch
 * that made the sale (return_orders.branch_id). Null for every existing row,
 * which keeps old returns behaving exactly as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('return_orders', function (Blueprint $table) {
            $table->foreignId('intake_branch_id')->nullable()->after('branch_id')->constrained('locations')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('return_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('intake_branch_id');
        });
    }
};
