<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Payroll v2: one employee's line on a month's payroll. */
class PayrollLine extends Model
{
    public const MONEY = ['basic_salary', 'house_rent_allowance', 'medical_allowance', 'transport_allowance', 'mobile_allowance',
        'other_allowance', 'gross_salary', 'per_day_rate', 'off_day_rate', 'absent_deduction', 'half_day_deduction', 'late_deduction',
        'not_employed_deduction', 'deductions_total', 'deductions_applied', 'off_day_pay', 'performance_bonus', 'overtime_bonus',
        'additions_total', 'advance_outstanding', 'advance_planned', 'advance_deduction', 'net_salary', 'paid_amount'];

    public const DAYS = ['not_employed_days', 'absent_days', 'half_days', 'small_late_deduction_days', 'off_day_duties'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return array_fill_keys(self::MONEY, 'decimal:2') + array_fill_keys(self::DAYS, 'decimal:1') + [
            'days_in_month' => 'integer', 'small_lates' => 'integer', 'holidays' => 'integer', 'weekly_offs' => 'integer',
            'pending_days' => 'integer', 'deductions_capped' => 'boolean', 'stats' => 'array', 'overrides' => 'array',
        ];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(PayrollRun::class, 'payroll_run_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function edits(): HasMany
    {
        return $this->hasMany(PayrollLineEdit::class)->orderByDesc('id');
    }

    public function disbursements(): HasMany
    {
        return $this->hasMany(PayrollDisbursement::class)->orderBy('id');
    }

    public function unpaid(): float
    {
        return max(0.0, round((float) $this->net_salary - (float) $this->paid_amount, 2));
    }
}
