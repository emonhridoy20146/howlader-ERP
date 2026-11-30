<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Shift for a branch (location_id) or one employee (employee_id override). HR attendance v2. */
class HrShift extends Model
{
    protected $fillable = ['location_id', 'employee_id', 'start_time', 'end_time', 'grace_minutes', 'updated_by'];

    protected function casts(): array
    {
        return ['grace_minutes' => 'integer'];
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function startHm(): string
    {
        return substr((string) $this->start_time, 0, 5);
    }

    public function endHm(): string
    {
        return substr((string) $this->end_time, 0, 5);
    }
}
