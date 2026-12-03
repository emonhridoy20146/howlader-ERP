<?php

use App\Services\PermissionSyncService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Payroll v2: employee advances can be edited or cancelled (soft delete) with a mandatory reason.
     * Additive only: cancel columns on employee_advances + an append-only change history table.
     */
    public function up(): void
    {
        if (Schema::hasTable('employee_advances') && ! Schema::hasColumn('employee_advances', 'cancelled_at')) {
            Schema::table('employee_advances', function (Blueprint $table) {
                $table->timestamp('cancelled_at')->nullable();
                $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('cancel_reason', 500)->nullable();
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->index('cancelled_at');
            });
        }

        if (! Schema::hasTable('employee_advance_changes')) {
            Schema::create('employee_advance_changes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('employee_advance_id')->constrained('employee_advances')->cascadeOnDelete();
                $table->string('action', 20); // updated | cancelled
                $table->json('before');
                $table->json('after');
                $table->string('reason', 500);
                $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('changed_by_name', 120)->nullable();
                $table->timestamp('created_at')->nullable();

                $table->index('employee_advance_id');
            });
        }

        // Register the new permission (payroll.advances.manage) in the permissions table.
        app(PermissionSyncService::class)->syncFromPolicies();
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_advance_changes');
        if (Schema::hasColumn('employee_advances', 'cancelled_at')) {
            Schema::table('employee_advances', function (Blueprint $table) {
                $table->dropConstrainedForeignId('cancelled_by');
                $table->dropConstrainedForeignId('updated_by');
                $table->dropIndex(['cancelled_at']);
                $table->dropColumn(['cancelled_at', 'cancel_reason']);
            });
        }
    }
};
