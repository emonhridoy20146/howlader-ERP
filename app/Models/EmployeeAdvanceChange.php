<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Append-only history of edits / cancellations of an employee advance (who, when, before → after, why). */
class EmployeeAdvanceChange extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['employee_advance_id', 'action', 'before', 'after', 'reason', 'changed_by', 'changed_by_name', 'created_at'];

    protected function casts(): array
    {
        return ['before' => 'array', 'after' => 'array', 'created_at' => 'datetime'];
    }
}
