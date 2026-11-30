<?php

/*
| HR attendance v2: shifts, weekly offs, holidays, raw punches and computed attendance days.
| Additive module, off unless HR_ATTENDANCE_V2_ENABLED=true. It never writes attendance_records
| or salary data. See docs/field-api/README.md ("HR attendance").
*/

return [
    'v2_enabled' => (bool) env('HR_ATTENDANCE_V2_ENABLED', false),

    // All rule times are wall-clock times in this zone.
    'timezone' => 'Asia/Dhaka',

    // Used when neither the employee nor the branch has a shift.
    'default_shift' => ['start' => '10:00', 'end' => '19:00'],
    'grace_minutes' => 15,

    // Late of this many minutes or more (from shift start) is a "big" late = half duty that day.
    'big_late_minutes' => 120,
    // Every N small lates in a month = 1 absent day (floor).
    'small_lates_per_absent' => 3,

    // Off day: first check-in before this time counts as off-day duty.
    'off_day_duty_before' => '16:00',
    // Off day: overtime counts after this time.
    'off_day_overtime_after' => '21:00',
    'off_day_duty_rate_default' => 300,

    // Punches before this time belong to the previous day (an out after midnight closes yesterday).
    'day_starts_at' => '04:00',

    // Off-day plan window: from N days before the off day until this time on the day.
    'plan_days_before' => 2,
    'plan_deadline' => '12:00',

    'max_range_days' => 62,
    'max_events_per_batch' => 500,
];
