<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Per-employee HR rule values (off-day duty rate). */
class HrEmployeeRule extends Model
{
    protected $fillable = ['employee_id', 'off_day_duty_rate', 'updated_by'];

    protected function casts(): array
    {
        return ['off_day_duty_rate' => 'decimal:2'];
    }
}
