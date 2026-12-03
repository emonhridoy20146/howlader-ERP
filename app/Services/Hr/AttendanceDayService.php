<?php

namespace App\Services\Hr;

use App\Models\AttendanceDay;
use App\Models\AttendanceDayCorrection;
use App\Models\AttendanceEvent;
use App\Models\Employee;
use App\Models\HrEmployeeRule;
use App\Models\HrHoliday;
use App\Models\HrShift;
use App\Models\HrWeeklyOff;
use App\Models\Location;
use App\Models\OffDayPlan;
use App\Models\PayrollRun;
use App\Models\SalarySheet;
use App\Models\User;
use App\Services\FieldApi\FieldWebhookRecorder;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Carbon\CarbonPeriod;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * HR attendance v2: loads settings and punches, runs AttendanceRulesService and keeps
 * attendance_days in step. The ERP screens and the field API both read through here, so they
 * always show the same numbers. Days of a month whose salary sheet is finalized are locked:
 * they are frozen on first read after finalization and refuse corrections.
 */
class AttendanceDayService
{
    /** Fields of attendance_days that the rules compute. */
    private const COMPUTED = [
        'status', 'day_kind', 'location_id', 'shift_start', 'shift_end', 'first_in', 'last_out', 'late_min',
        'late_kind', 'half_day', 'off_day_duty', 'overtime_min', 'plan_choice', 'source',
    ];

    public function __construct(
        private readonly AttendanceRulesService $rules,
        private readonly FieldWebhookRecorder $webhooks,
    ) {}

    public static function enabled(): bool
    {
        return (bool) config('hr_attendance.v2_enabled', false);
    }

    public function rules(): AttendanceRulesService
    {
        return $this->rules;
    }

    public function today(): string
    {
        return now()->setTimezone($this->rules->timezone())->toDateString();
    }

    /** The branch whose rules apply: the employee's lowest-id branch, else lowest-id location. */
    public function branchIdFor(Employee $employee): ?int
    {
        $locations = $employee->relationLoaded('locations') ? $employee->locations : $employee->locations()->get();
        $sorted = $locations->sortBy('id');
        $branch = $sorted->firstWhere('type', 'branch') ?? $sorted->first();

        return $branch ? (int) $branch->id : null;
    }

    // ---------------------------------------------------------------- settings resolution

    /** @return array{shifts: Collection, offs: Collection, rules: Collection} */
    private function loadSettings(Collection $employees): array
    {
        $ids = $employees->pluck('id')->all();
        $branchIds = $employees->map(fn (Employee $e) => $this->branchIdFor($e))->filter()->unique()->values()->all();

        return [
            'shifts' => HrShift::query()->whereIn('employee_id', $ids)->orWhereIn('location_id', $branchIds)->get(),
            'offs' => HrWeeklyOff::query()->whereIn('employee_id', $ids)->orWhereIn('location_id', $branchIds)->get(),
            'rules' => HrEmployeeRule::query()->whereIn('employee_id', $ids)->get()->keyBy('employee_id'),
        ];
    }

    /** @return array{start: string, end: string, grace_minutes: int, from: string} */
    public function resolveShift(Employee $employee, ?int $branchId, ?Collection $shifts = null): array
    {
        $shifts ??= HrShift::query()->where('employee_id', $employee->id)->orWhere('location_id', $branchId)->get();
        $grace = (int) config('hr_attendance.grace_minutes', 15);

        $own = $shifts->firstWhere('employee_id', $employee->id);
        if ($own) {
            return ['start' => $own->startHm(), 'end' => $own->endHm(), 'grace_minutes' => (int) $own->grace_minutes, 'from' => 'employee'];
        }
        $branch = $branchId ? $shifts->first(fn (HrShift $s) => (int) $s->location_id === $branchId && $s->employee_id === null) : null;
        $branchGrace = $branch ? (int) $branch->grace_minutes : $grace;
        if ($employee->check_in_time && $employee->check_out_time) {
            return [
                'start' => substr((string) $employee->check_in_time, 0, 5),
                'end' => substr((string) $employee->check_out_time, 0, 5),
                'grace_minutes' => $branchGrace,
                'from' => 'employee_profile',
            ];
        }
        if ($branch) {
            return ['start' => $branch->startHm(), 'end' => $branch->endHm(), 'grace_minutes' => $branchGrace, 'from' => 'branch'];
        }

        return [
            'start' => (string) config('hr_attendance.default_shift.start', '10:00'),
            'end' => (string) config('hr_attendance.default_shift.end', '19:00'),
            'grace_minutes' => $grace,
            'from' => 'default',
        ];
    }

    /** @return array{weekdays: list<string>, from: string} */
    public function resolveWeeklyOff(Employee $employee, ?int $branchId, ?Collection $offs = null): array
    {
        $offs ??= HrWeeklyOff::query()->where('employee_id', $employee->id)->orWhere('location_id', $branchId)->get();
        $own = $offs->firstWhere('employee_id', $employee->id);
        if ($own) {
            return ['weekdays' => $own->weekdayNames(), 'from' => 'employee'];
        }
        $branch = $branchId ? $offs->first(fn (HrWeeklyOff $o) => (int) $o->location_id === $branchId && $o->employee_id === null) : null;

        return $branch ? ['weekdays' => $branch->weekdayNames(), 'from' => 'branch'] : ['weekdays' => [], 'from' => 'none'];
    }

    public function offDayDutyRate(Employee $employee, ?Collection $rules = null): float
    {
        $rule = $rules ? $rules->get($employee->id) : HrEmployeeRule::query()->where('employee_id', $employee->id)->first();
        if ($rule && $rule->off_day_duty_rate !== null) {
            return (float) $rule->off_day_duty_rate;
        }

        return (float) config('hr_attendance.off_day_duty_rate_default', 300);
    }

    public function isWeeklyOff(Employee $employee, string $date): bool
    {
        $off = $this->resolveWeeklyOff($employee, $this->branchIdFor($employee));
        $dow = CarbonImmutable::parse($date)->dayOfWeek;

        return in_array($dow, array_map(fn ($d) => HrWeeklyOff::WEEKDAYS[$d], $off['weekdays']), true);
    }

    public function holidayFor(?int $branchId, string $date, ?Collection $holidays = null): ?HrHoliday
    {
        $holidays ??= HrHoliday::query()->whereDate('holiday_date', $date)->get();

        return $holidays->first(fn (HrHoliday $h) => $h->holiday_date->toDateString() === $date && $h->appliesTo($branchId));
    }

    // ---------------------------------------------------------------- locking

    public function isMonthLocked(string $date): bool
    {
        $d = CarbonImmutable::parse($date);

        return SalarySheet::query()
            ->where('period_year', $d->year)->where('period_month', $d->month)
            ->where('status', SalarySheet::STATUS_FINALIZED)->exists()
            || (PayrollRun::tableReady() && PayrollRun::query()
                ->where('period_year', $d->year)->where('period_month', $d->month)
                ->where('status', PayrollRun::STATUS_FINALIZED)->exists());
    }

    /** @return array<string, string> "Y-m" => finalized_at */
    private function lockedMonths(string $from, string $to): array
    {
        $out = [];
        $start = CarbonImmutable::parse($from)->startOfMonth();
        $end = CarbonImmutable::parse($to)->startOfMonth();
        SalarySheet::query()->where('status', SalarySheet::STATUS_FINALIZED)
            ->where(fn ($q) => $q->where('period_year', '>', $start->year)->orWhere(fn ($q2) => $q2->where('period_year', $start->year)->where('period_month', '>=', $start->month)))
            ->where(fn ($q) => $q->where('period_year', '<', $end->year)->orWhere(fn ($q2) => $q2->where('period_year', $end->year)->where('period_month', '<=', $end->month)))
            ->get()
            ->each(function (SalarySheet $s) use (&$out): void {
                $out[sprintf('%04d-%02d', $s->period_year, $s->period_month)] = (string) ($s->finalized_at ?? now());
            });

        // Payroll v2: a finalized payroll run locks its month too.
        if (PayrollRun::tableReady()) {
            PayrollRun::query()->where('status', PayrollRun::STATUS_FINALIZED)
                ->where(fn ($q) => $q->where('period_year', '>', $start->year)->orWhere(fn ($q2) => $q2->where('period_year', $start->year)->where('period_month', '>=', $start->month)))
                ->where(fn ($q) => $q->where('period_year', '<', $end->year)->orWhere(fn ($q2) => $q2->where('period_year', $end->year)->where('period_month', '<=', $end->month)))
                ->get()
                ->each(function (PayrollRun $r) use (&$out): void {
                    $out[$r->monthKey()] ??= (string) ($r->finalized_at ?? now());
                });
        }

        return $out;
    }

    // ---------------------------------------------------------------- computing days

    /**
     * Computed days for employees over [from, to]. Persists changes to attendance_days
     * (for dates up to today, or rows that already exist) unless $persist is false.
     *
     * @param  Collection<int, Employee>  $employees
     * @return array<int, array<string, array<string, mixed>>> employee_id => date => day
     */
    public function days(Collection $employees, string $from, string $to, bool $persist = true): array
    {
        if ($employees->isEmpty()) {
            return [];
        }
        $employees = (new \Illuminate\Database\Eloquent\Collection($employees->all()))->loadMissing('locations');
        $tz = $this->rules->timezone();
        $today = $this->today();
        $ids = $employees->pluck('id')->all();
        $settings = $this->loadSettings($employees);

        [$winStart] = $this->rules->dayWindow($from);
        [, $winEnd] = $this->rules->dayWindow($to);
        $appTz = (string) config('app.timezone');
        $events = AttendanceEvent::query()
            ->whereIn('employee_id', $ids)
            ->where('occurred_at', '>=', $winStart->setTimezone($appTz)->format('Y-m-d H:i:s'))
            ->where('occurred_at', '<', $winEnd->setTimezone($appTz)->format('Y-m-d H:i:s'))
            ->orderBy('occurred_at')
            ->get()
            ->groupBy('employee_id');

        $existing = AttendanceDay::query()->whereIn('employee_id', $ids)
            ->whereBetween('attendance_date', [$from, $to])->get()
            ->groupBy('employee_id')
            ->map(fn (Collection $rows) => $rows->keyBy(fn (AttendanceDay $d) => $d->attendance_date->toDateString()));

        $plans = OffDayPlan::query()->whereIn('employee_id', $ids)->whereBetween('plan_date', [$from, $to])->get()
            ->groupBy('employee_id')
            ->map(fn (Collection $rows) => $rows->keyBy(fn (OffDayPlan $p) => $p->plan_date->toDateString()));

        $holidays = HrHoliday::query()->whereBetween('holiday_date', [$from, $to])->get();
        $locked = $this->lockedMonths($from, $to);
        $dates = collect(CarbonPeriod::create($from, $to))->map(fn ($d) => $d->toDateString())->all();

        $result = [];
        foreach ($employees as $employee) {
            $branchId = $this->branchIdFor($employee);
            $shift = $this->resolveShift($employee, $branchId, $settings['shifts']);
            $off = $this->resolveWeeklyOff($employee, $branchId, $settings['offs']);
            $offDows = array_map(fn ($d) => HrWeeklyOff::WEEKDAYS[$d], $off['weekdays']);
            $empEvents = ($events->get($employee->id) ?? collect())->map(fn (AttendanceEvent $e) => [
                'type' => $e->type, 'at' => $e->occurred_at, 'source' => $e->source,
            ])->all();
            $joined = $employee->joining_date?->toDateString();
            $left = $employee->termination_date?->toDateString();

            foreach ($dates as $date) {
                /** @var AttendanceDay|null $row */
                $row = $existing->get($employee->id)?->get($date);
                if ($row && $row->locked_at !== null) {
                    $result[$employee->id][$date] = $this->rowToArray($row);

                    continue;
                }

                $holiday = $this->holidayFor($branchId, $date, $holidays);
                $computed = $this->rules->computeDay([
                    'date' => $date,
                    'today' => $today,
                    'employed' => ($joined === null || $joined <= $date) && ($left === null || $left >= $date),
                    'shift_start' => $shift['start'],
                    'shift_end' => $shift['end'],
                    'grace_minutes' => $shift['grace_minutes'],
                    'is_weekly_off' => in_array(CarbonImmutable::parse($date, $tz)->dayOfWeek, $offDows, true),
                    'holiday' => $holiday?->name,
                    'plan_choice' => $plans->get($employee->id)?->get($date)?->choice,
                    'events' => $empEvents,
                    'override_first_in' => $row?->override_first_in,
                    'override_last_out' => $row?->override_last_out,
                    'override_status' => $row?->override_status,
                ]);
                $computed['location_id'] = $branchId;
                $computed['holiday_name'] = $holiday?->name;

                $monthLocked = isset($locked[substr($date, 0, 7)]);
                if ($persist && ($row !== null || $date <= $today)) {
                    $row = $this->persist($employee->id, $date, $computed, $row, $monthLocked ? $locked[substr($date, 0, 7)] : null);
                }

                $result[$employee->id][$date] = $row ? $this->rowToArray($row) + ['holiday_name' => $holiday?->name] : $computed + [
                    'employee_id' => (int) $employee->id, 'locked_at' => null, 'corrected_by' => null, 'corrected_by_name' => null,
                    'corrected_at' => null, 'correction_reason' => null, 'correction_channel' => null, 'override_status' => null,
                    'override_first_in' => null, 'override_last_out' => null,
                ];
            }
        }

        return $result;
    }

    /** @return array<string, mixed> */
    public function day(Employee $employee, string $date): array
    {
        return $this->days(collect([$employee]), $date, $date)[$employee->id][$date];
    }

    /** @param array<string, mixed> $computed */
    private function persist(int $employeeId, string $date, array $computed, ?AttendanceDay $row, ?string $lockAt): AttendanceDay
    {
        $values = [];
        foreach (self::COMPUTED as $f) {
            $v = $computed[$f] ?? null;
            $values[$f] = $v instanceof CarbonInterface ? $v->setTimezone((string) config('app.timezone'))->format('Y-m-d H:i:s') : $v;
        }
        if ($lockAt !== null) {
            $values['locked_at'] = $lockAt;
        }

        if ($row === null) {
            return AttendanceDay::query()->firstOrCreate(['employee_id' => $employeeId, 'attendance_date' => $date], $values);
        }

        $row->fill($values);
        if ($row->isDirty()) {
            $row->save();
        }

        return $row;
    }

    /** @return array<string, mixed> */
    public function rowToArray(AttendanceDay $row): array
    {
        $out = ['employee_id' => (int) $row->employee_id, 'attendance_date' => $row->attendance_date->toDateString()];
        foreach (array_merge(self::COMPUTED, ['override_first_in', 'override_last_out', 'override_status', 'corrected_by',
            'corrected_by_name', 'corrected_at', 'correction_reason', 'correction_channel', 'locked_at']) as $f) {
            $out[$f] = $row->{$f};
        }

        return $out;
    }

    // ---------------------------------------------------------------- summaries

    /** @return array<string, int|float> */
    public function monthSummary(Employee $employee, string $month, ?array $days = null): array
    {
        $start = CarbonImmutable::parse($month.'-01');
        $days ??= $this->days(collect([$employee]), $start->toDateString(), $start->endOfMonth()->toDateString())[$employee->id] ?? [];

        return ['month' => $start->format('Y-m')] + $this->rules->summarizeMonth($days, $this->offDayDutyRate($employee));
    }

    /**
     * @param  Collection<int, Employee>  $employees
     * @return array<int, array<string, int|float|string>>
     */
    public function monthSummaries(Collection $employees, string $month): array
    {
        $start = CarbonImmutable::parse($month.'-01');
        $all = $this->days($employees, $start->toDateString(), $start->endOfMonth()->toDateString());
        $rules = HrEmployeeRule::query()->whereIn('employee_id', $employees->pluck('id'))->get()->keyBy('employee_id');
        $out = [];
        foreach ($employees as $e) {
            $out[$e->id] = ['month' => $start->format('Y-m')] + $this->rules->summarizeMonth($all[$e->id] ?? [], $this->offDayDutyRate($e, $rules));
        }

        return $out;
    }

    /**
     * Overtime and off-day duty for this month and the previous ($months - 1) months.
     *
     * @return array{months: list<array<string, mixed>>, average_overtime_min: int, total_overtime_min: int, off_day_duties: int}
     */
    public function overtimeStats(Employee $employee, int $months = 7): array
    {
        $current = CarbonImmutable::parse($this->today())->startOfMonth();
        $first = $current->subMonths($months - 1);
        $all = $this->days(collect([$employee]), $first->toDateString(), $current->endOfMonth()->toDateString())[$employee->id] ?? [];

        $rows = [];
        for ($m = $current; $m->gte($first); $m = $m->subMonth()) {
            $key = $m->format('Y-m');
            $monthDays = array_filter($all, fn ($d, $date) => str_starts_with($date, $key), ARRAY_FILTER_USE_BOTH);
            $s = $this->rules->summarizeMonth($monthDays, $this->offDayDutyRate($employee));
            $rows[] = [
                'month' => $key,
                'overtime_days' => $s['overtime_days'],
                'overtime_normal_min' => $s['overtime_normal_min'],
                'overtime_off_day_min' => $s['overtime_off_day_min'],
                'overtime_total_min' => $s['overtime_normal_min'] + $s['overtime_off_day_min'],
                'off_day_duties' => $s['off_day_duties'],
            ];
        }
        $total = array_sum(array_column($rows, 'overtime_total_min'));

        return [
            'months' => $rows,
            'total_overtime_min' => $total,
            'average_overtime_min' => (int) round($total / max(1, count($rows))),
            'off_day_duties' => array_sum(array_column($rows, 'off_day_duties')),
        ];
    }

    // ---------------------------------------------------------------- writes

    /**
     * Manual correction (ERP or admin-web). Keeps history; refused once the month is locked.
     *
     * @param  array{first_in?: ?CarbonInterface, last_out?: ?CarbonInterface, status?: ?string, reason: string}  $input
     *                                                                                                                    keys present = change; null = clear
     */
    public function correct(Employee $employee, string $date, array $input, ?User $user, ?string $actorName, string $channel): array
    {
        if ($date > $this->today()) {
            throw new HrAttendanceException('FUTURE_DATE', 'A future day cannot be corrected.', 422);
        }
        if ($this->isMonthLocked($date)) {
            throw new HrAttendanceException('LOCKED', 'This month\'s salary sheet is finalized; attendance is locked.', 409);
        }

        DB::transaction(function () use ($employee, $date, $input, $user, $actorName, $channel): void {
            $before = $this->day($employee, $date);
            $row = AttendanceDay::query()->where('employee_id', $employee->id)->whereDate('attendance_date', $date)->lockForUpdate()->firstOrFail();
            if ($row->locked_at !== null) {
                throw new HrAttendanceException('LOCKED', 'This attendance day is locked.', 409);
            }
            $appTz = (string) config('app.timezone');
            if (array_key_exists('first_in', $input)) {
                $row->override_first_in = $input['first_in']?->setTimezone($appTz)->format('Y-m-d H:i:s');
            }
            if (array_key_exists('last_out', $input)) {
                $row->override_last_out = $input['last_out']?->setTimezone($appTz)->format('Y-m-d H:i:s');
            }
            if (array_key_exists('status', $input)) {
                $row->override_status = ($input['status'] === 'auto') ? null : $input['status'];
            }
            $row->corrected_by = $user?->id;
            $row->corrected_by_name = $actorName ?? $user?->name;
            $row->corrected_at = now();
            $row->correction_reason = $input['reason'];
            // Who made the latest correction: the ERP (web page) or field-api (FOS admin). field-api skips its own echo.
            $row->correction_channel = $channel === 'field_api' ? 'field_api' : 'erp';
            $row->save();

            $after = $this->day($employee, $date);
            AttendanceDayCorrection::query()->create([
                'employee_id' => $employee->id,
                'attendance_date' => $date,
                'before' => $this->snapshot($before),
                'after' => $this->snapshot($after),
                'reason' => $input['reason'],
                'channel' => $channel,
                'corrected_by' => $user?->id,
                'corrected_by_name' => $actorName ?? $user?->name,
                'created_at' => now(),
            ]);
            $this->notifyAttendance($employee, $date, $channel === 'field_api' ? 'field_api' : 'erp');
        });

        return $this->day($employee, $date);
    }

    /** @param array<string, mixed> $day */
    private function snapshot(array $day): array
    {
        $keys = ['status', 'first_in', 'last_out', 'late_min', 'late_kind', 'half_day', 'off_day_duty', 'overtime_min', 'override_status'];
        $out = [];
        foreach ($keys as $k) {
            $v = $day[$k] ?? null;
            $out[$k] = $v instanceof CarbonInterface ? $v->toIso8601String() : $v;
        }

        return $out;
    }

    /**
     * Store punches idempotently by client_id and refresh the affected days.
     *
     * @param  list<array<string, mixed>>  $items  validated: client_id, employee_id, type, at (Carbon), source, ...
     * @return list<array<string, mixed>> per item: client_id, status created|duplicate, id, attendance_date, locked
     */
    public function recordEvents(array $items, ?User $user): array
    {
        $results = [];
        $touched = [];
        $appTz = (string) config('app.timezone');

        foreach ($items as $item) {
            $existing = AttendanceEvent::query()->where('client_id', $item['client_id'])->first();
            $date = $this->rules->dateForPunch($item['at']);
            if ($existing) {
                $results[] = ['client_id' => $item['client_id'], 'status' => 'duplicate', 'id' => (int) $existing->id,
                    'attendance_date' => $this->rules->dateForPunch($existing->occurred_at), 'locked' => false];

                continue;
            }

            try {
                $event = AttendanceEvent::query()->create([
                    'client_id' => $item['client_id'],
                    'employee_id' => $item['employee_id'],
                    'type' => $item['type'],
                    'occurred_at' => CarbonImmutable::instance($item['at'])->setTimezone($appTz)->format('Y-m-d H:i:s'),
                    'source' => $item['source'] ?? 'app',
                    'lat' => $item['lat'] ?? null,
                    'lng' => $item['lng'] ?? null,
                    'accuracy_m' => $item['accuracy_m'] ?? null,
                    'selfie_url' => $item['selfie_url'] ?? null,
                    'device' => $item['device'] ?? null,
                    'note' => $item['note'] ?? null,
                    'created_by' => $user?->id,
                ]);
            } catch (UniqueConstraintViolationException) {
                $dup = AttendanceEvent::query()->where('client_id', $item['client_id'])->firstOrFail();
                $results[] = ['client_id' => $item['client_id'], 'status' => 'duplicate', 'id' => (int) $dup->id,
                    'attendance_date' => $date, 'locked' => false];

                continue;
            }

            $touched[(int) $item['employee_id']][$date] = true;
            $results[] = ['client_id' => $item['client_id'], 'status' => 'created', 'id' => (int) $event->id,
                'attendance_date' => $date, 'locked' => $this->isMonthLocked($date)];
        }

        $this->refresh($touched);

        return $results;
    }

    /**
     * Recompute the given days and notify the field system.
     *
     * @param  array<int, array<string, true>>  $touched  employee_id => [date => true]
     */
    public function refresh(array $touched): void
    {
        if ($touched === []) {
            return;
        }
        $employees = Employee::query()->with('locations')->whereIn('id', array_keys($touched))->get()->keyBy('id');
        foreach ($touched as $employeeId => $dates) {
            $employee = $employees->get($employeeId);
            if (! $employee) {
                continue;
            }
            $sorted = array_keys($dates);
            sort($sorted);
            $this->days(collect([$employee]), $sorted[0], end($sorted));
            $this->notifyAttendance($employee);
        }
    }

    /**
     * attendance.changed for this employee. A correction also names the day (`date`, Y-m-d) and who made it
     * (`channel`: erp | field_api), so field-api can import ERP corrections and ignore its own.
     */
    public function notifyAttendance(Employee $employee, ?string $date = null, ?string $channel = null): void
    {
        $payload = ['employeeId' => (int) $employee->id, 'branchId' => $this->branchIdFor($employee)];
        if ($date !== null) {
            $payload['date'] = $date;
        }
        if ($channel !== null) {
            $payload['channel'] = $channel;
        }
        $this->webhooks->record('attendance.changed', $payload);
    }

    /** One hr_settings.changed per branch (all active branches when $branchId is null) or for one employee. */
    public function notifySettings(?int $branchId = null, ?int $employeeId = null, bool $allBranches = false): void
    {
        if ($employeeId !== null) {
            $employee = Employee::query()->with('locations')->find($employeeId);
            $this->webhooks->record('hr_settings.changed', ['employeeId' => $employeeId, 'branchId' => $employee ? $this->branchIdFor($employee) : null]);

            return;
        }
        $branches = $allBranches
            ? Location::query()->where('type', 'branch')->where('is_active', true)->pluck('id')->all()
            : [$branchId];
        foreach (array_filter($branches) as $id) {
            $this->webhooks->record('hr_settings.changed', ['branchId' => (int) $id]);
        }
    }
}
