<?php

namespace App\Models;

use App\Casts\DateOnly;
use Illuminate\Database\Eloquent\Model;

/** Staff plan (work/off) for a weekly off day. Plan only: counting depends on check-in time. */
class OffDayPlan extends Model
{
    public const CHOICES = ['work', 'off'];

    protected $fillable = ['employee_id', 'plan_date', 'choice', 'chosen_at', 'source', 'created_by'];

    protected function casts(): array
    {
        return ['plan_date' => DateOnly::class, 'chosen_at' => 'datetime'];
    }
}
