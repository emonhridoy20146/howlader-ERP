<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Payroll v2: salary paid to an employee from a wallet. */
class PayrollDisbursement extends Model
{
    protected $fillable = ['payroll_line_id', 'employee_id', 'amount', 'wallet_id', 'paid_on', 'notes', 'journal_entry_id', 'created_by'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'paid_on' => 'date'];
    }

    public function line(): BelongsTo
    {
        return $this->belongsTo(PayrollLine::class, 'payroll_line_id');
    }

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class);
    }
}
