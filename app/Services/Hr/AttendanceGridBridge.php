<?php

namespace App\Services\Hr;

use App\Models\AttendanceEvent;
use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Connects the existing ERP attendance grid (attendance_records) to HR attendance v2 without
 * changing how the grid stores its own rows. With v2 on, a saved grid row also becomes manual
 * punches (one "in", one "out", keyed erp-grid:{employee}:{date}:in|out), so office staff without
 * the app go through the same rules as app punches. Grid statuses other than present / half day
 * remove those grid punches (app punches are never touched).
 */
class AttendanceGridBridge
{
    public function __construct(private readonly AttendanceDayService $days) {}

    /**
     * @param  Collection<int, Employee>  $employees
     * @return array<int, array<string, mixed>> employee_id => computed day
     */
    public function dayColumns(Collection $employees, string $date): array
    {
        if (! AttendanceDayService::enabled() || $employees->isEmpty()) {
            return [];
        }

        return collect($this->days->days($employees, $date, $date))
            ->map(fn (array $byDate) => $byDate[$date])
            ->all();
    }

    /**
     * @param  list<array{employee_id: int|string, status: string, check_in?: ?string, check_out?: ?string}>  $rows  rows already allowed for the user
     */
    public function syncFromGrid(array $rows, string $date, ?User $user): void
    {
        if (! AttendanceDayService::enabled() || $rows === [] || $this->days->isMonthLocked($date)) {
            return;
        }

        $tz = $this->days->rules()->timezone();
        $appTz = (string) config('app.timezone');
        [$dayStart] = $this->days->rules()->dayWindow($date);
        $touched = [];

        DB::transaction(function () use ($rows, $date, $user, $tz, $appTz, $dayStart, &$touched): void {
            foreach ($rows as $row) {
                $employeeId = (int) $row['employee_id'];
                $works = in_array($row['status'], [AttendanceRecord::STATUS_PRESENT, AttendanceRecord::STATUS_HALF_DAY], true);
                foreach (['in' => $row['check_in'] ?? null, 'out' => $row['check_out'] ?? null] as $type => $time) {
                    $clientId = "erp-grid:{$employeeId}:{$date}:{$type}";
                    $existing = AttendanceEvent::query()->where('client_id', $clientId)->first();
                    if (! $works || $time === null || $time === '') {
                        if ($existing) {
                            $existing->delete();
                            $touched[$employeeId][$date] = true;
                        }

                        continue;
                    }

                    $at = CarbonImmutable::parse($date.' '.$time, $tz);
                    if ($type === 'out' && $at->lt($dayStart)) {
                        $at = $at->addDay(); // an out after midnight closes this day
                    }
                    $stored = $at->setTimezone($appTz)->format('Y-m-d H:i:s');
                    if ($existing && $existing->occurred_at->format('Y-m-d H:i:s') === $stored) {
                        continue;
                    }
                    AttendanceEvent::query()->updateOrCreate(['client_id' => $clientId], [
                        'employee_id' => $employeeId,
                        'type' => $type,
                        'occurred_at' => $stored,
                        'source' => 'manual',
                        'note' => 'ERP attendance grid',
                        'created_by' => $user?->id,
                    ]);
                    $touched[$employeeId][$date] = true;
                }
            }
        });

        $this->days->refresh($touched);
    }
}
