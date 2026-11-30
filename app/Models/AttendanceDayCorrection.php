<?php

namespace App\Models;

use App\Casts\DateOnly;
use Illuminate\Database\Eloquent\Model;

/** History of manual corrections to an attendance day (who / when / why, before and after). */
class AttendanceDayCorrection extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'employee_id', 'attendance_date', 'before', 'after', 'reason', 'channel', 'corrected_by', 'corrected_by_name', 'created_at',
    ];

    protected function casts(): array
    {
        return ['attendance_date' => DateOnly::class, 'before' => 'array', 'after' => 'array', 'created_at' => 'datetime'];
    }
}
