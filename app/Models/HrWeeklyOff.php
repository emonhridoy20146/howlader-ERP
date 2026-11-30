<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Weekly off weekdays for a branch or one employee (override). weekdays: ["fri"], ["sat"], ... */
class HrWeeklyOff extends Model
{
    /** Carbon dayOfWeek (0 = Sunday) by short name. */
    public const WEEKDAYS = ['sun' => 0, 'mon' => 1, 'tue' => 2, 'wed' => 3, 'thu' => 4, 'fri' => 5, 'sat' => 6];

    protected $fillable = ['location_id', 'employee_id', 'weekdays', 'updated_by'];

    protected function casts(): array
    {
        return ['weekdays' => 'array'];
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** @return list<string> */
    public function weekdayNames(): array
    {
        return self::normalize((array) $this->weekdays);
    }

    /**
     * @param  array<int, mixed>  $values
     * @return list<string>
     */
    public static function normalize(array $values): array
    {
        $out = [];
        foreach ($values as $v) {
            $v = strtolower(substr(trim((string) $v), 0, 3));
            if (isset(self::WEEKDAYS[$v])) {
                $out[$v] = true;
            }
        }

        return array_values(array_filter(array_keys(self::WEEKDAYS), fn ($d) => isset($out[$d])));
    }
}
