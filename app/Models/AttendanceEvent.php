<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Raw punch (in/out/break) from the app, a manual entry or the system. Times in app timezone (Asia/Dhaka). */
class AttendanceEvent extends Model
{
    public const TYPES = ['in', 'out', 'break_start', 'break_end'];

    public const SOURCES = ['app', 'manual', 'system'];

    protected $fillable = [
        'client_id', 'employee_id', 'type', 'occurred_at', 'source', 'lat', 'lng', 'accuracy_m',
        'selfie_url', 'device', 'note', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
            'lat' => 'float',
            'lng' => 'float',
            'accuracy_m' => 'float',
        ];
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function createdByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
