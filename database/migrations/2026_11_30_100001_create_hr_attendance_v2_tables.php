<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * HR attendance v2 (additive). Only creates new tables: attendance_records, employees and
 * salary tables are not touched. Safe to run on a live database; down() drops only these tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Shift per branch (location_id set) or per employee override (employee_id set).
        if (! Schema::hasTable('hr_shifts')) {
            Schema::create('hr_shifts', function (Blueprint $table) {
                $table->id();
                $table->foreignId('location_id')->nullable()->constrained('locations')->cascadeOnDelete();
                $table->foreignId('employee_id')->nullable()->constrained('employees')->cascadeOnDelete();
                $table->time('start_time');
                $table->time('end_time');
                $table->unsignedSmallInteger('grace_minutes')->default(15);
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique('location_id');
                $table->unique('employee_id');
            });
        }

        // Weekly off weekdays per branch or per employee override. weekdays = ["fri"] etc.
        if (! Schema::hasTable('hr_weekly_offs')) {
            Schema::create('hr_weekly_offs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('location_id')->nullable()->constrained('locations')->cascadeOnDelete();
                $table->foreignId('employee_id')->nullable()->constrained('employees')->cascadeOnDelete();
                $table->json('weekdays');
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique('location_id');
                $table->unique('employee_id');
            });
        }

        // Paid holidays. location_ids null = every branch.
        if (! Schema::hasTable('hr_holidays')) {
            Schema::create('hr_holidays', function (Blueprint $table) {
                $table->id();
                $table->date('holiday_date');
                $table->string('name', 120);
                $table->json('location_ids')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index('holiday_date');
            });
        }

        // Per-employee rule values (off-day duty rate).
        if (! Schema::hasTable('hr_employee_rules')) {
            Schema::create('hr_employee_rules', function (Blueprint $table) {
                $table->id();
                $table->foreignId('employee_id')->unique()->constrained('employees')->cascadeOnDelete();
                $table->decimal('off_day_duty_rate', 10, 2)->nullable();
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        // Staff plan for a weekly off day (work/off). Plan only: counting depends on check-in time.
        if (! Schema::hasTable('off_day_plans')) {
            Schema::create('off_day_plans', function (Blueprint $table) {
                $table->id();
                $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
                $table->date('plan_date');
                $table->string('choice', 10);
                $table->timestamp('chosen_at');
                $table->string('source', 20)->default('app');
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique(['employee_id', 'plan_date']);
            });
        }

        // Raw punches from the app, the ERP grid or the system.
        if (! Schema::hasTable('attendance_events')) {
            Schema::create('attendance_events', function (Blueprint $table) {
                $table->id();
                $table->string('client_id', 80)->nullable()->unique();
                $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
                $table->string('type', 20);
                $table->dateTime('occurred_at');
                $table->string('source', 20)->default('app');
                $table->decimal('lat', 10, 7)->nullable();
                $table->decimal('lng', 10, 7)->nullable();
                $table->decimal('accuracy_m', 8, 2)->nullable();
                $table->string('selfie_url', 500)->nullable();
                $table->string('device', 120)->nullable();
                $table->string('note', 300)->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['employee_id', 'occurred_at']);
            });
        }

        // Computed attendance day (v2). One row per employee and date.
        if (! Schema::hasTable('attendance_days')) {
            Schema::create('attendance_days', function (Blueprint $table) {
                $table->id();
                $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
                $table->date('attendance_date');
                $table->string('status', 20);
                $table->string('day_kind', 20)->default('working');
                $table->unsignedBigInteger('location_id')->nullable();
                $table->time('shift_start')->nullable();
                $table->time('shift_end')->nullable();
                $table->dateTime('first_in')->nullable();
                $table->dateTime('last_out')->nullable();
                $table->unsignedInteger('late_min')->default(0);
                $table->string('late_kind', 10)->default('none');
                $table->boolean('half_day')->default(false);
                $table->boolean('off_day_duty')->default(false);
                $table->unsignedInteger('overtime_min')->default(0);
                $table->string('plan_choice', 10)->nullable();
                $table->string('source', 20)->default('none');
                // Manual correction (kept on the day; full history in attendance_day_corrections).
                $table->dateTime('override_first_in')->nullable();
                $table->dateTime('override_last_out')->nullable();
                $table->string('override_status', 20)->nullable();
                $table->foreignId('corrected_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('corrected_by_name', 120)->nullable();
                $table->timestamp('corrected_at')->nullable();
                $table->string('correction_reason', 500)->nullable();
                $table->timestamp('locked_at')->nullable();
                $table->timestamps();

                $table->unique(['employee_id', 'attendance_date']);
                $table->index('attendance_date');
            });
        }

        if (! Schema::hasTable('attendance_day_corrections')) {
            Schema::create('attendance_day_corrections', function (Blueprint $table) {
                $table->id();
                $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
                $table->date('attendance_date');
                $table->json('before');
                $table->json('after');
                $table->string('reason', 500);
                $table->string('channel', 20)->default('erp');
                $table->foreignId('corrected_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('corrected_by_name', 120)->nullable();
                $table->timestamp('created_at')->nullable();

                $table->index(['employee_id', 'attendance_date']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_day_corrections');
        Schema::dropIfExists('attendance_days');
        Schema::dropIfExists('attendance_events');
        Schema::dropIfExists('off_day_plans');
        Schema::dropIfExists('hr_employee_rules');
        Schema::dropIfExists('hr_holidays');
        Schema::dropIfExists('hr_weekly_offs');
        Schema::dropIfExists('hr_shifts');
    }
};
