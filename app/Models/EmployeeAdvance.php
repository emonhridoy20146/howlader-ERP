<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Schema;

/** Payroll v2: money advanced to an employee, recovered through finalized payroll lines. */
class EmployeeAdvance extends Model
{
    protected $fillable = ['employee_id', 'advance_date', 'amount', 'wallet_id', 'branch_id', 'planned_monthly_deduction',
        'notes', 'journal_entry_id', 'created_by', 'cancelled_at', 'cancelled_by', 'cancel_reason', 'updated_by'];

    protected function casts(): array
    {
        return ['advance_date' => 'date', 'amount' => 'decimal:2', 'planned_monthly_deduction' => 'decimal:2', 'cancelled_at' => 'datetime'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Advances that still count (not cancelled). Safe before the cancel migration has run. */
    public function scopeActive(Builder $query): Builder
    {
        static $hasColumn = null;
        $hasColumn ??= Schema::hasColumn($this->getTable(), 'cancelled_at');

        return $hasColumn ? $query->whereNull($this->qualifyColumn('cancelled_at')) : $query;
    }

    public function isCancelled(): bool
    {
        return $this->cancelled_at !== null;
    }

    public function history(): HasMany
    {
        return $this->hasMany(EmployeeAdvanceChange::class)->orderByDesc('id');
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }
}
