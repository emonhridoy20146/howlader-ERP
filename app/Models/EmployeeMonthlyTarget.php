<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Payroll v2: one monthly sales / collection target per employee (single total across branches). */
class EmployeeMonthlyTarget extends Model
{
    protected $fillable = ['employee_id', 'period_year', 'period_month', 'sales_target', 'collection_target', 'notes', 'updated_by'];

    protected function casts(): array
    {
        return ['period_year' => 'integer', 'period_month' => 'integer', 'sales_target' => 'decimal:2', 'collection_target' => 'decimal:2'];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function monthKey(): string
    {
        return sprintf('%04d-%02d', $this->period_year, $this->period_month);
    }
}
