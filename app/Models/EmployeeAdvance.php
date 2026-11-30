<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Payroll v2: money advanced to an employee, recovered through finalized payroll lines. */
class EmployeeAdvance extends Model
{
    protected $fillable = ['employee_id', 'advance_date', 'amount', 'wallet_id', 'branch_id', 'planned_monthly_deduction',
        'notes', 'journal_entry_id', 'created_by'];

    protected function casts(): array
    {
        return ['advance_date' => 'date', 'amount' => 'decimal:2', 'planned_monthly_deduction' => 'decimal:2'];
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
}
