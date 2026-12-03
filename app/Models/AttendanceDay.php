<?php

namespace App\Models;

use App\Casts\DateOnly;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Computed attendance day (HR attendance v2). Written only by App\Services\Hr\AttendanceDayService. */
class AttendanceDay extends Model
{
    public const STATUS_PRESENT = 'present';

    public const STATUS_ABSENT = 'absent';

    public const STATUS_HALF_DAY = 'half_day';

    public const STATUS_HOLIDAY = 'holiday';

    public const STATUS_WEEKLY_OFF = 'weekly_off';

    public const STATUS_OFF_DAY_DUTY = 'off_day_duty';

    public const STATUS_PENDING = 'pending';

    public const STATUS_NOT_EMPLOYED = 'not_employed';

    /** Statuses a manual correction may force. */
    public const OVERRIDE_STATUSES = ['present', 'absent', 'half_day', 'holiday', 'weekly_off'];

    /** Where the latest correction was made (correction_channel). */
    public const CORRECTION_CHANNELS = ['erp', 'field_api'];

    protected $fillable = [
        'employee_id', 'attendance_date', 'status', 'day_kind', 'location_id', 'shift_start', 'shift_end',
        'first_in', 'last_out', 'late_min', 'late_kind', 'half_day', 'off_day_duty', 'overtime_min',
        'plan_choice', 'source', 'override_first_in', 'override_last_out', 'override_status',
        'corrected_by', 'corrected_by_name', 'corrected_at', 'correction_reason', 'correction_channel', 'locked_at',
    ];

    protected function casts(): array
    {
        return [
            'attendance_date' => DateOnly::class,
            'first_in' => 'datetime',
            'last_out' => 'datetime',
            'override_first_in' => 'datetime',
            'override_last_out' => 'datetime',
            'corrected_at' => 'datetime',
            'locked_at' => 'datetime',
            'late_min' => 'integer',
            'overtime_min' => 'integer',
            'half_day' => 'boolean',
            'off_day_duty' => 'boolean',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}
