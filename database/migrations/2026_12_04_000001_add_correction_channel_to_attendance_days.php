<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * HR attendance v2: remember where a day's latest correction was made (erp | field_api), so field-api can import
     * ERP corrections and skip its own. Additive only: one nullable column; older corrections stay null.
     */
    public function up(): void
    {
        if (Schema::hasTable('attendance_days') && ! Schema::hasColumn('attendance_days', 'correction_channel')) {
            Schema::table('attendance_days', function (Blueprint $table) {
                $table->string('correction_channel', 20)->nullable()->after('correction_reason');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('attendance_days', 'correction_channel')) {
            Schema::table('attendance_days', function (Blueprint $table) {
                $table->dropColumn('correction_channel');
            });
        }
    }
};
