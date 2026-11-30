<?php

namespace App\Services\Hr;

use App\Models\Employee;
use App\Models\HrEmployeeRule;
use App\Models\HrHoliday;
use App\Models\HrShift;
use App\Models\HrWeeklyOff;
use App\Models\Location;
use App\Models\OffDayPlan;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Writes HR attendance v2 settings (shifts, weekly offs, holidays, duty rates, off-day plans).
 * Shared by the ERP settings pages and the field API so both apply the same checks and
 * both emit hr_settings.changed.
 */
class HrSettingsService
{
    public function __construct(private readonly AttendanceDayService $days) {}

    /** @return array<string, mixed> */
    public function presentShift(HrShift $s): array
    {
        return [
            'id' => (int) $s->id,
            'scope' => $s->employee_id !== null ? 'employee' : 'branch',
            'branch_id' => $s->location_id !== null ? (int) $s->location_id : null,
            'employee_id' => $s->employee_id !== null ? (int) $s->employee_id : null,
            'start_time' => $s->startHm(),
            'end_time' => $s->endHm(),
            'grace_minutes' => (int) $s->grace_minutes,
            'updated_at' => $s->updated_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function presentWeeklyOff(HrWeeklyOff $o): array
    {
        return [
            'id' => (int) $o->id,
            'scope' => $o->employee_id !== null ? 'employee' : 'branch',
            'branch_id' => $o->location_id !== null ? (int) $o->location_id : null,
            'employee_id' => $o->employee_id !== null ? (int) $o->employee_id : null,
            'weekdays' => $o->weekdayNames(),
            'updated_at' => $o->updated_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function presentHoliday(HrHoliday $h): array
    {
        return [
            'id' => (int) $h->id,
            'date' => $h->holiday_date->toDateString(),
            'name' => $h->name,
            'branch_ids' => $h->location_ids === null ? null : array_values(array_map('intval', $h->location_ids)),
            'updated_at' => $h->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Set or clear (null start) a branch default or an employee override.
     */
    public function setShift(?int $branchId, ?int $employeeId, ?string $start, ?string $end, ?int $grace, ?User $user): ?HrShift
    {
        $key = $employeeId !== null ? ['employee_id' => $employeeId] : ['location_id' => $branchId];

        return DB::transaction(function () use ($key, $start, $end, $grace, $user, $branchId, $employeeId): ?HrShift {
            if ($start === null) {
                HrShift::query()->where($key)->delete();
                $shift = null;
            } else {
                $shift = HrShift::query()->updateOrCreate($key, [
                    'start_time' => $start,
                    'end_time' => $end,
                    'grace_minutes' => $grace ?? (int) config('hr_attendance.grace_minutes', 15),
                    'updated_by' => $user?->id,
                ]);
            }
            $this->days->notifySettings($branchId, $employeeId);

            return $shift;
        });
    }

    /** @param list<string>|null $weekdays null = clear */
    public function setWeeklyOff(?int $branchId, ?int $employeeId, ?array $weekdays, ?User $user): ?HrWeeklyOff
    {
        $key = $employeeId !== null ? ['employee_id' => $employeeId] : ['location_id' => $branchId];

        return DB::transaction(function () use ($key, $weekdays, $user, $branchId, $employeeId): ?HrWeeklyOff {
            if ($weekdays === null) {
                HrWeeklyOff::query()->where($key)->delete();
                $off = null;
            } else {
                $off = HrWeeklyOff::query()->updateOrCreate($key, [
                    'weekdays' => HrWeeklyOff::normalize($weekdays),
                    'updated_by' => $user?->id,
                ]);
            }
            $this->days->notifySettings($branchId, $employeeId);

            return $off;
        });
    }

    /** @param list<int>|null $branchIds null = all branches */
    public function saveHoliday(?int $id, string $date, string $name, ?array $branchIds, ?User $user): HrHoliday
    {
        return DB::transaction(function () use ($id, $date, $name, $branchIds, $user): HrHoliday {
            $holiday = $id !== null ? HrHoliday::query()->findOrFail($id) : new HrHoliday(['created_by' => $user?->id]);
            $previous = $holiday->exists ? $holiday->location_ids : [];
            $holiday->fill([
                'holiday_date' => $date,
                'name' => $name,
                'location_ids' => $branchIds === null ? null : array_values(array_unique(array_map('intval', $branchIds))),
                'updated_by' => $user?->id,
            ])->save();
            $this->notifyHoliday($previous, $holiday->location_ids);

            return $holiday;
        });
    }

    public function deleteHoliday(HrHoliday $holiday): void
    {
        DB::transaction(function () use ($holiday): void {
            $ids = $holiday->location_ids;
            $holiday->delete();
            $this->notifyHoliday($ids, []);
        });
    }

    /** @param list<int>|null $a  @param list<int>|null $b */
    private function notifyHoliday(?array $a, ?array $b): void
    {
        if ($a === null || $b === null) {
            $this->days->notifySettings(allBranches: true);

            return;
        }
        foreach (array_unique(array_merge($a, $b)) as $branchId) {
            $this->days->notifySettings((int) $branchId);
        }
    }

    public function setOffDayDutyRate(int $employeeId, ?float $rate, ?User $user): void
    {
        DB::transaction(function () use ($employeeId, $rate, $user): void {
            HrEmployeeRule::query()->updateOrCreate(['employee_id' => $employeeId], [
                'off_day_duty_rate' => $rate,
                'updated_by' => $user?->id,
            ]);
            $this->days->notifySettings(employeeId: $employeeId);
        });
    }

    /**
     * Staff plan for a weekly off day: allowed from N days before until the deadline (12:00) that day.
     */
    public function setPlan(Employee $employee, string $date, string $choice, string $source, ?User $user, bool $ignoreWindow = false): OffDayPlan
    {
        if (! in_array($choice, OffDayPlan::CHOICES, true)) {
            throw new HrAttendanceException('VALIDATION_FAILED', 'choice must be work or off.');
        }
        if (! $this->days->isWeeklyOff($employee, $date)) {
            throw new HrAttendanceException('NOT_OFF_DAY', 'This date is not a weekly off day for the employee.');
        }
        if (! $ignoreWindow) {
            $tz = $this->days->rules()->timezone();
            $now = CarbonImmutable::now($tz);
            $opens = CarbonImmutable::parse($date, $tz)->subDays((int) config('hr_attendance.plan_days_before', 2))->startOfDay();
            $closes = CarbonImmutable::parse($date.' '.config('hr_attendance.plan_deadline', '12:00'), $tz);
            if ($now->lt($opens) || $now->gte($closes)) {
                throw new HrAttendanceException('PLAN_WINDOW_CLOSED', sprintf(
                    'Plans for %s can be set from %s until %s.', $date, $opens->format('Y-m-d H:i'), $closes->format('Y-m-d H:i')
                ));
            }
        }

        return DB::transaction(function () use ($employee, $date, $choice, $source, $user): OffDayPlan {
            $plan = OffDayPlan::query()->updateOrCreate(
                ['employee_id' => $employee->id, 'plan_date' => $date],
                ['choice' => $choice, 'chosen_at' => now(), 'source' => $source, 'created_by' => $user?->id],
            );
            $this->days->notifyAttendance($employee);

            return $plan;
        });
    }

    /** @return array<string, mixed> */
    public function presentPlan(OffDayPlan $p): array
    {
        return [
            'employee_id' => (int) $p->employee_id,
            'date' => $p->plan_date->toDateString(),
            'choice' => $p->choice,
            'chosen_at' => $p->chosen_at?->toIso8601String(),
            'source' => $p->source,
        ];
    }

    public function branchExists(int $id): bool
    {
        return Location::query()->whereKey($id)->exists();
    }
}
