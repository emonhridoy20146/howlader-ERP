<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Payroll v2: audit row for a manual change to a payroll line value. */
class PayrollLineEdit extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['payroll_line_id', 'field', 'old_value', 'new_value', 'reason', 'user_id', 'actor_name', 'created_at'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
