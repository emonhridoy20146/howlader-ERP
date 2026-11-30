<?php

namespace App\Models;

use App\Casts\DateOnly;
use Illuminate\Database\Eloquent\Model;

/** Paid holiday issued by admin. location_ids null = all branches. */
class HrHoliday extends Model
{
    protected $fillable = ['holiday_date', 'name', 'location_ids', 'created_by', 'updated_by'];

    protected function casts(): array
    {
        return ['holiday_date' => DateOnly::class, 'location_ids' => 'array'];
    }

    public function appliesToAll(): bool
    {
        return $this->location_ids === null;
    }

    public function appliesTo(?int $locationId): bool
    {
        if ($this->appliesToAll()) {
            return true;
        }

        return $locationId !== null && in_array($locationId, array_map('intval', (array) $this->location_ids), true);
    }
}
