<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Schema;

/** Payroll v2: the company-wide payroll of one month. */
class PayrollRun extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_FINALIZED = 'finalized';

    private static ?bool $tableReady = null;

    protected $fillable = ['period_year', 'period_month', 'status', 'total_gross', 'total_deductions', 'total_additions',
        'total_advance_deduction', 'total_net', 'generated_by', 'generated_at', 'finalized_by', 'finalized_at', 'notes'];

    protected function casts(): array
    {
        return [
            'period_year' => 'integer', 'period_month' => 'integer',
            'total_gross' => 'decimal:2', 'total_deductions' => 'decimal:2', 'total_additions' => 'decimal:2',
            'total_advance_deduction' => 'decimal:2', 'total_net' => 'decimal:2',
            'generated_at' => 'datetime', 'finalized_at' => 'datetime',
        ];
    }

    /** True once the payroll tables exist (code may be deployed before `migrate`). */
    public static function tableReady(): bool
    {
        if (self::$tableReady !== true) {
            try {
                self::$tableReady = Schema::hasTable('payroll_runs');
            } catch (\Throwable) {
                return false;
            }
        }

        return self::$tableReady;
    }

    public static function forgetTableReady(): void
    {
        self::$tableReady = null;
    }

    public function lines(): HasMany
    {
        return $this->hasMany(PayrollLine::class)->orderBy('id');
    }

    public function generatedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'generated_by');
    }

    public function finalizedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'finalized_by');
    }

    public function isDraft(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    public function monthKey(): string
    {
        return sprintf('%04d-%02d', $this->period_year, $this->period_month);
    }

    public function periodLabel(): string
    {
        return CarbonImmutable::create($this->period_year, $this->period_month, 1)->format('F Y');
    }
}
