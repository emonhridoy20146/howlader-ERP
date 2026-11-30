<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Payroll v2 (additive). Only creates new tables: salary_sheets, salary_sheet_lines, employees, pay scales,
 * attendance and journal tables are not altered. Safe to run on a live database; down() drops only these tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Salary components per employee (one row per employee; gross = sum of the six).
        if (! Schema::hasTable('employee_salary_structures')) {
            Schema::create('employee_salary_structures', function (Blueprint $table) {
                $table->id();
                $table->foreignId('employee_id')->unique()->constrained('employees')->cascadeOnDelete();
                foreach (['basic_salary', 'house_rent_allowance', 'medical_allowance', 'transport_allowance', 'mobile_allowance', 'other_allowance'] as $col) {
                    $table->decimal($col, 14, 2)->default(0);
                }
                $table->string('notes', 255)->nullable();
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        // Money advanced to an employee (GL: DR Employee advance / CR wallet).
        if (! Schema::hasTable('employee_advances')) {
            Schema::create('employee_advances', function (Blueprint $table) {
                $table->id();
                $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
                $table->date('advance_date');
                $table->decimal('amount', 14, 2);
                $table->foreignId('wallet_id')->constrained('wallets');
                $table->foreignId('branch_id')->nullable()->constrained('locations')->nullOnDelete();
                $table->decimal('planned_monthly_deduction', 14, 2)->nullable();
                $table->string('notes', 255)->nullable();
                $table->unsignedBigInteger('journal_entry_id')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['employee_id', 'advance_date']);
            });
        }

        // One monthly target per employee (single total across branches).
        if (! Schema::hasTable('employee_monthly_targets')) {
            Schema::create('employee_monthly_targets', function (Blueprint $table) {
                $table->id();
                $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
                $table->unsignedSmallInteger('period_year');
                $table->unsignedTinyInteger('period_month');
                $table->decimal('sales_target', 14, 2)->nullable();
                $table->decimal('collection_target', 14, 2)->nullable();
                $table->string('notes', 255)->nullable();
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique(['employee_id', 'period_year', 'period_month'], 'emp_monthly_targets_unique');
                $table->index(['period_year', 'period_month']);
            });
        }

        // Company-wide payroll per month.
        if (! Schema::hasTable('payroll_runs')) {
            Schema::create('payroll_runs', function (Blueprint $table) {
                $table->id();
                $table->unsignedSmallInteger('period_year');
                $table->unsignedTinyInteger('period_month');
                $table->string('status', 20)->default('draft');
                $table->decimal('total_gross', 14, 2)->default(0);
                $table->decimal('total_deductions', 14, 2)->default(0);
                $table->decimal('total_additions', 14, 2)->default(0);
                $table->decimal('total_advance_deduction', 14, 2)->default(0);
                $table->decimal('total_net', 14, 2)->default(0);
                $table->foreignId('generated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('generated_at')->nullable();
                $table->foreignId('finalized_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('finalized_at')->nullable();
                $table->string('notes', 500)->nullable();
                $table->timestamps();

                $table->unique(['period_year', 'period_month']);
            });
        }

        if (! Schema::hasTable('payroll_lines')) {
            Schema::create('payroll_lines', function (Blueprint $table) {
                $table->id();
                $table->foreignId('payroll_run_id')->constrained('payroll_runs')->cascadeOnDelete();
                $table->foreignId('employee_id')->constrained('employees');
                $table->unsignedBigInteger('branch_id')->nullable();
                // Components (copied from the employee's structure; editable on the line).
                foreach (['basic_salary', 'house_rent_allowance', 'medical_allowance', 'transport_allowance', 'mobile_allowance', 'other_allowance', 'gross_salary', 'per_day_rate'] as $col) {
                    $table->decimal($col, 14, 2)->default(0);
                }
                // Attendance figures.
                $table->unsignedTinyInteger('days_in_month')->default(30);
                $table->decimal('not_employed_days', 6, 1)->default(0);
                $table->decimal('absent_days', 6, 1)->default(0);
                $table->decimal('half_days', 6, 1)->default(0);
                $table->unsignedSmallInteger('small_lates')->default(0);
                $table->decimal('small_late_deduction_days', 6, 1)->default(0);
                $table->unsignedSmallInteger('holidays')->default(0);
                $table->unsignedSmallInteger('weekly_offs')->default(0);
                $table->unsignedSmallInteger('pending_days')->default(0);
                $table->decimal('off_day_duties', 6, 1)->default(0);
                $table->decimal('off_day_rate', 14, 2)->default(0);
                // Money.
                foreach (['absent_deduction', 'half_day_deduction', 'late_deduction', 'not_employed_deduction', 'deductions_total',
                    'deductions_applied', 'off_day_pay', 'performance_bonus', 'overtime_bonus', 'additions_total',
                    'advance_outstanding', 'advance_planned', 'advance_deduction', 'net_salary', 'paid_amount'] as $col) {
                    $table->decimal($col, 14, 2)->default(0);
                }
                $table->boolean('deductions_capped')->default(false);
                $table->json('stats')->nullable();
                $table->json('overrides')->nullable();
                $table->string('notes', 500)->nullable();
                $table->timestamps();

                $table->unique(['payroll_run_id', 'employee_id']);
                $table->index('employee_id');
            });
        }

        // Every manual change to a line value (who, when, why, before/after).
        if (! Schema::hasTable('payroll_line_edits')) {
            Schema::create('payroll_line_edits', function (Blueprint $table) {
                $table->id();
                $table->foreignId('payroll_line_id')->constrained('payroll_lines')->cascadeOnDelete();
                $table->string('field', 60);
                $table->string('old_value', 60)->nullable();
                $table->string('new_value', 60)->nullable();
                $table->string('reason', 500);
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('actor_name', 120)->nullable();
                $table->timestamp('created_at')->nullable();
            });
        }

        // Salary paid out (GL: DR Salaries payable / CR wallet).
        if (! Schema::hasTable('payroll_disbursements')) {
            Schema::create('payroll_disbursements', function (Blueprint $table) {
                $table->id();
                $table->foreignId('payroll_line_id')->constrained('payroll_lines');
                $table->foreignId('employee_id')->constrained('employees');
                $table->decimal('amount', 14, 2);
                $table->foreignId('wallet_id')->constrained('wallets');
                $table->date('paid_on');
                $table->string('notes', 255)->nullable();
                $table->unsignedBigInteger('journal_entry_id')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        foreach (['payroll_disbursements', 'payroll_line_edits', 'payroll_lines', 'payroll_runs',
            'employee_monthly_targets', 'employee_advances', 'employee_salary_structures'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
