<?php

namespace App\Http\Controllers\Api\Field;

use App\Http\Controllers\Controller;
use App\Models\AttendanceDay;
use App\Models\AttendanceEvent;
use App\Models\Employee;
use App\Models\HrEmployeeRule;
use App\Models\HrHoliday;
use App\Models\HrShift;
use App\Models\HrWeeklyOff;
use App\Models\OffDayPlan;
use App\Models\User;
use App\Services\FieldApi\FieldApiError;
use App\Services\Hr\AttendanceDayService;
use App\Services\Hr\HrAttendanceException;
use App\Services\Hr\HrSettingsService;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * HR attendance v2 over the field API (/api/field/v1). Off (404) unless HR_ATTENDANCE_V2_ENABLED=true.
 * Reads need only the field token; every write also needs the integration user to hold
 * `field-api.hr-write`. See docs/field-api/README.md ("HR attendance").
 */
class FieldHrAttendanceController extends Controller
{
    public const WRITE_PERMISSION = 'field-api.hr-write';

    public function __construct(
        private readonly AttendanceDayService $days,
        private readonly HrSettingsService $settings,
    ) {}

    // ---------------------------------------------------------------- settings

    public function shifts(): JsonResponse
    {
        return response()->json([
            'data' => HrShift::query()->orderBy('id')->get()->map(fn ($s) => $this->settings->presentShift($s))->values(),
            'defaults' => [
                'start_time' => config('hr_attendance.default_shift.start'),
                'end_time' => config('hr_attendance.default_shift.end'),
                'grace_minutes' => (int) config('hr_attendance.grace_minutes'),
            ],
        ]);
    }

    public function updateShifts(Request $request): JsonResponse
    {
        return $this->write($request, function (User $user) use ($request): JsonResponse {
            $v = Validator::make($request->all(), [
                'items' => ['required', 'array', 'min:1', 'max:200'],
                'items.*.branch_id' => ['nullable', 'integer', 'exists:locations,id', 'required_without:items.*.employee_id'],
                'items.*.employee_id' => ['nullable', 'integer', 'exists:employees,id'],
                'items.*.clear' => ['sometimes', 'boolean'],
                'items.*.start_time' => ['nullable', 'date_format:H:i', 'required_unless:items.*.clear,true'],
                'items.*.end_time' => ['nullable', 'date_format:H:i', 'required_unless:items.*.clear,true'],
                'items.*.grace_minutes' => ['nullable', 'integer', 'min:0', 'max:240'],
            ]);
            $this->failIf($v);

            $out = DB::transaction(fn () => collect($v->validated()['items'])->map(function (array $i) use ($user) {
                $employeeId = $i['employee_id'] ?? null;
                $branchId = $employeeId === null ? ($i['branch_id'] ?? null) : null;
                $clear = (bool) ($i['clear'] ?? false);
                $shift = $this->settings->setShift($branchId, $employeeId, $clear ? null : $i['start_time'], $clear ? null : $i['end_time'], $i['grace_minutes'] ?? null, $user);

                return $shift ? $this->settings->presentShift($shift) : ['scope' => $employeeId ? 'employee' : 'branch', 'branch_id' => $branchId, 'employee_id' => $employeeId, 'cleared' => true];
            })->values());

            return response()->json(['data' => $out]);
        });
    }

    public function weeklyOffs(): JsonResponse
    {
        return response()->json([
            'data' => HrWeeklyOff::query()->orderBy('id')->get()->map(fn ($o) => $this->settings->presentWeeklyOff($o))->values(),
        ]);
    }

    public function updateWeeklyOffs(Request $request): JsonResponse
    {
        return $this->write($request, function (User $user) use ($request): JsonResponse {
            $v = Validator::make($request->all(), [
                'items' => ['required', 'array', 'min:1', 'max:200'],
                'items.*.branch_id' => ['nullable', 'integer', 'exists:locations,id', 'required_without:items.*.employee_id'],
                'items.*.employee_id' => ['nullable', 'integer', 'exists:employees,id'],
                'items.*.clear' => ['sometimes', 'boolean'],
                'items.*.weekdays' => ['nullable', 'array', 'max:7', 'required_unless:items.*.clear,true'],
                'items.*.weekdays.*' => ['string', 'in:'.implode(',', array_keys(HrWeeklyOff::WEEKDAYS))],
            ]);
            $this->failIf($v);

            $out = DB::transaction(fn () => collect($v->validated()['items'])->map(function (array $i) use ($user) {
                $employeeId = $i['employee_id'] ?? null;
                $branchId = $employeeId === null ? ($i['branch_id'] ?? null) : null;
                $clear = (bool) ($i['clear'] ?? false);
                $off = $this->settings->setWeeklyOff($branchId, $employeeId, $clear ? null : ($i['weekdays'] ?? []), $user);

                return $off ? $this->settings->presentWeeklyOff($off) : ['scope' => $employeeId ? 'employee' : 'branch', 'branch_id' => $branchId, 'employee_id' => $employeeId, 'cleared' => true];
            })->values());

            return response()->json(['data' => $out]);
        });
    }

    public function holidays(Request $request): JsonResponse
    {
        $q = HrHoliday::query()->orderBy('holiday_date')->orderBy('id');
        if ($request->filled('from')) {
            $q->where('holiday_date', '>=', CarbonImmutable::parse((string) $request->query('from'))->toDateString());
        }
        if ($request->filled('to')) {
            $q->where('holiday_date', '<=', CarbonImmutable::parse((string) $request->query('to'))->toDateString());
        }
        if ($request->filled('year')) {
            $q->whereBetween('holiday_date', [((int) $request->query('year')).'-01-01', ((int) $request->query('year')).'-12-31']);
        }

        return response()->json(['data' => $q->get()->map(fn ($h) => $this->settings->presentHoliday($h))->values()]);
    }

    public function updateHolidays(Request $request): JsonResponse
    {
        return $this->write($request, function (User $user) use ($request): JsonResponse {
            $v = Validator::make($request->all(), [
                'items' => ['required', 'array', 'min:1', 'max:200'],
                'items.*.id' => ['nullable', 'integer', 'exists:hr_holidays,id'],
                'items.*.delete' => ['sometimes', 'boolean'],
                'items.*.date' => ['nullable', 'date_format:Y-m-d', 'required_unless:items.*.delete,true'],
                'items.*.name' => ['nullable', 'string', 'max:120', 'required_unless:items.*.delete,true'],
                'items.*.branch_ids' => ['nullable', 'array'],
                'items.*.branch_ids.*' => ['integer', 'exists:locations,id'],
            ]);
            $this->failIf($v);

            $out = DB::transaction(fn () => collect($v->validated()['items'])->map(function (array $i) use ($user) {
                if (($i['delete'] ?? false) === true) {
                    if (empty($i['id'])) {
                        throw new FieldApiError('VALIDATION_FAILED', 'delete needs an id.');
                    }
                    $this->settings->deleteHoliday(HrHoliday::query()->findOrFail($i['id']));

                    return ['id' => (int) $i['id'], 'deleted' => true];
                }
                $branchIds = array_key_exists('branch_ids', $i) && is_array($i['branch_ids']) && $i['branch_ids'] !== [] ? $i['branch_ids'] : null;

                return $this->settings->presentHoliday($this->settings->saveHoliday($i['id'] ?? null, $i['date'], $i['name'], $branchIds, $user));
            })->values());

            return response()->json(['data' => $out]);
        });
    }

    public function employeeRules(): JsonResponse
    {
        $rules = HrEmployeeRule::query()->get()->keyBy('employee_id');
        $default = (float) config('hr_attendance.off_day_duty_rate_default', 300);
        $rows = Employee::query()->orderBy('id')->get(['id'])->map(fn ($e) => [
            'employee_id' => (int) $e->id,
            'off_day_duty_rate' => $rules->get($e->id)?->off_day_duty_rate !== null ? (float) $rules->get($e->id)->off_day_duty_rate : $default,
            'is_default' => $rules->get($e->id)?->off_day_duty_rate === null,
        ]);

        return response()->json(['data' => $rows->values(), 'default_off_day_duty_rate' => $default]);
    }

    public function updateEmployeeRules(Request $request): JsonResponse
    {
        return $this->write($request, function (User $user) use ($request): JsonResponse {
            $v = Validator::make($request->all(), [
                'items' => ['required', 'array', 'min:1', 'max:500'],
                'items.*.employee_id' => ['required', 'integer', 'exists:employees,id'],
                'items.*.off_day_duty_rate' => ['present', 'nullable', 'numeric', 'min:0', 'max:100000'],
            ]);
            $this->failIf($v);
            DB::transaction(function () use ($v, $user): void {
                foreach ($v->validated()['items'] as $i) {
                    $this->settings->setOffDayDutyRate((int) $i['employee_id'], $i['off_day_duty_rate'] !== null ? (float) $i['off_day_duty_rate'] : null, $user);
                }
            });

            return $this->employeeRules();
        });
    }

    // ---------------------------------------------------------------- punches

    public function storeEvents(Request $request): JsonResponse
    {
        return $this->write($request, function (User $user) use ($request): JsonResponse {
            $max = (int) config('hr_attendance.max_events_per_batch', 500);
            $v = Validator::make($request->all(), [
                'events' => ['required', 'array', 'min:1', 'max:'.$max],
                'events.*.client_id' => ['required', 'string', 'max:80', 'regex:/^[A-Za-z0-9._:-]+$/', 'distinct'],
                'events.*.employee_id' => ['required', 'integer', 'exists:employees,id'],
                'events.*.type' => ['required', 'in:'.implode(',', AttendanceEvent::TYPES)],
                'events.*.at' => ['required', 'date'],
                'events.*.source' => ['nullable', 'in:'.implode(',', AttendanceEvent::SOURCES)],
                'events.*.lat' => ['nullable', 'numeric', 'between:-90,90'],
                'events.*.lng' => ['nullable', 'numeric', 'between:-180,180'],
                'events.*.accuracy_m' => ['nullable', 'numeric', 'min:0', 'max:100000'],
                'events.*.selfie_url' => ['nullable', 'string', 'max:500'],
                'events.*.device' => ['nullable', 'string', 'max:120'],
                'events.*.note' => ['nullable', 'string', 'max:300'],
            ]);
            $this->failIf($v);

            $tz = $this->days->rules()->timezone();
            $limit = CarbonImmutable::now($tz)->addMinutes(10);
            $items = [];
            foreach ($v->validated()['events'] as $idx => $e) {
                $at = CarbonImmutable::parse($e['at'], $tz);
                if ($at->gt($limit)) {
                    throw new FieldApiError('VALIDATION_FAILED', 'A punch cannot be in the future.', 422, ["events.$idx.at" => ['Future time.']]);
                }
                $items[] = ['at' => $at] + $e;
            }

            $results = $this->days->recordEvents($items, $user);

            return response()->json(['data' => $results]);
        });
    }

    // ---------------------------------------------------------------- days

    public function attendanceDays(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);
        $employees = $this->employeesFor($request);
        $all = $this->days->days($employees, $from, $to);

        $rows = [];
        foreach ($employees as $e) {
            foreach ($all[$e->id] ?? [] as $day) {
                $rows[] = $this->presentDay($day);
            }
        }

        return response()->json(['data' => $rows, 'from' => $from, 'to' => $to]);
    }

    public function correctDay(Request $request, int $employeeId, string $date): JsonResponse
    {
        return $this->write($request, function (User $user) use ($request, $employeeId, $date): JsonResponse {
            $employee = Employee::query()->with('locations')->find($employeeId);
            if (! $employee) {
                throw new FieldApiError('NOT_FOUND', 'No such employee.', 404);
            }
            $v = Validator::make($request->all() + ['date' => $date], [
                'date' => ['required', 'date_format:Y-m-d'],
                'first_in' => ['sometimes', 'nullable', 'string'],
                'last_out' => ['sometimes', 'nullable', 'string'],
                'status' => ['sometimes', 'nullable', 'in:auto,'.implode(',', AttendanceDay::OVERRIDE_STATUSES)],
                'reason' => ['required', 'string', 'min:3', 'max:500'],
                'actor_name' => ['nullable', 'string', 'max:120'],
            ]);
            $this->failIf($v);
            $data = $v->validated();

            $input = ['reason' => $data['reason']];
            foreach (['first_in', 'last_out'] as $k) {
                if (array_key_exists($k, $data)) {
                    $input[$k] = $this->parseDayTime($date, $data[$k], $k === 'last_out');
                }
            }
            if (array_key_exists('status', $data)) {
                $input['status'] = $data['status'] ?? 'auto';
            }

            $day = $this->days->correct($employee, $date, $input, $user, $data['actor_name'] ?? null, 'field_api');

            return response()->json(['data' => $this->presentDay($day)]);
        });
    }

    public function summary(Request $request): JsonResponse
    {
        $month = (string) $request->query('month', CarbonImmutable::parse($this->days->today())->format('Y-m'));
        if (! preg_match('/^\d{4}-\d{2}$/', $month)) {
            return (new FieldApiError('VALIDATION_FAILED', 'month must be YYYY-MM.'))->toResponse();
        }
        $employees = $this->employeesFor($request);
        $summaries = $this->days->monthSummaries($employees, $month);

        $rows = [];
        foreach ($employees as $e) {
            $rows[] = ['employee_id' => (int) $e->id, 'branch_id' => $this->days->branchIdFor($e), 'locked' => $this->days->isMonthLocked($month.'-01')] + $summaries[$e->id];
        }

        return response()->json(['data' => $rows, 'month' => $month]);
    }

    // ---------------------------------------------------------------- off-day plans

    public function plans(Request $request): JsonResponse
    {
        [$from, $to] = $this->range($request);
        $employees = $this->employeesFor($request);
        $rows = OffDayPlan::query()->whereIn('employee_id', $employees->pluck('id'))
            ->whereBetween('plan_date', [$from, $to])->orderBy('plan_date')->orderBy('employee_id')->get()
            ->map(fn ($p) => $this->settings->presentPlan($p));

        return response()->json(['data' => $rows->values(), 'from' => $from, 'to' => $to]);
    }

    public function updatePlan(Request $request): JsonResponse
    {
        return $this->write($request, function (User $user) use ($request): JsonResponse {
            $v = Validator::make($request->all(), [
                'employee_id' => ['required', 'integer', 'exists:employees,id'],
                'date' => ['required', 'date_format:Y-m-d'],
                'choice' => ['required', 'in:'.implode(',', OffDayPlan::CHOICES)],
            ]);
            $this->failIf($v);
            $data = $v->validated();
            $employee = Employee::query()->with('locations')->findOrFail($data['employee_id']);
            $plan = $this->settings->setPlan($employee, $data['date'], $data['choice'], 'app', $user);

            return response()->json(['data' => $this->settings->presentPlan($plan)]);
        });
    }

    // ---------------------------------------------------------------- helpers

    /** Runs a write after the permission check, mapping business errors to the field error shape. */
    private function write(Request $request, \Closure $fn): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User || ! $user->hasPermission(self::WRITE_PERMISSION)) {
            return (new FieldApiError('FORBIDDEN', 'Integration user lacks '.self::WRITE_PERMISSION.'.', 403))->toResponse();
        }

        try {
            return $fn($user);
        } catch (FieldApiError $e) {
            return $e->toResponse();
        } catch (HrAttendanceException $e) {
            return (new FieldApiError($e->errorCode, $e->getMessage(), $e->status))->toResponse();
        }
    }

    private function failIf(\Illuminate\Validation\Validator $v): void
    {
        if ($v->fails()) {
            throw new FieldApiError('VALIDATION_FAILED', 'The request is not valid.', 422, $v->errors()->toArray());
        }
    }

    /** @return array{0: string, 1: string} */
    private function range(Request $request): array
    {
        $today = $this->days->today();
        try {
            $from = CarbonImmutable::parse((string) $request->query('from', $today))->toDateString();
            $to = CarbonImmutable::parse((string) $request->query('to', $from))->toDateString();
        } catch (\Throwable) {
            throw new FieldApiError('VALIDATION_FAILED', 'from/to must be dates (YYYY-MM-DD).');
        }
        $max = (int) config('hr_attendance.max_range_days', 62);
        if ($to < $from || CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) >= $max) {
            throw new FieldApiError('VALIDATION_FAILED', "from..to must be ascending and at most {$max} days.");
        }

        return [$from, $to];
    }

    /** @return Collection<int, Employee> */
    private function employeesFor(Request $request): Collection
    {
        $q = Employee::query()->with('locations')->orderBy('id');
        if ($request->filled('employee_id')) {
            $q->whereKey((int) $request->query('employee_id'));
        } elseif ($request->filled('branch_id')) {
            $branchId = (int) $request->query('branch_id');
            $q->whereHas('locations', fn (Builder $l) => $l->where('locations.id', $branchId))
                ->where('is_active', true)->where('employment_status', 'active');
        } else {
            $q->where('is_active', true)->where('employment_status', 'active');
        }

        return $q->get();
    }

    private function parseDayTime(string $date, ?string $value, bool $isOut): ?CarbonInterface
    {
        if ($value === null || $value === '') {
            return null;
        }
        $tz = $this->days->rules()->timezone();
        if (preg_match('/^\d{2}:\d{2}$/', $value)) {
            $at = CarbonImmutable::parse($date.' '.$value, $tz);
            [$start] = $this->days->rules()->dayWindow($date);

            // "00:30" as an out time means after midnight (it belongs to $date).
            return ($isOut && $at->lt($start)) ? $at->addDay() : $at;
        }
        try {
            return CarbonImmutable::parse($value, $tz);
        } catch (\Throwable) {
            throw new FieldApiError('VALIDATION_FAILED', 'Times must be HH:MM or ISO-8601.');
        }
    }

    /** @param array<string, mixed> $d */
    public static function presentDay(array $d): array
    {
        $iso = fn ($v) => $v instanceof CarbonInterface ? CarbonImmutable::instance($v)->setTimezone((string) config('hr_attendance.timezone'))->toIso8601String() : null;

        return [
            'employee_id' => (int) $d['employee_id'],
            'date' => (string) $d['attendance_date'],
            'status' => $d['status'],
            'day_kind' => $d['day_kind'],
            'branch_id' => $d['location_id'] !== null ? (int) $d['location_id'] : null,
            'holiday_name' => $d['holiday_name'] ?? null,
            'shift_start' => $d['shift_start'] ? substr((string) $d['shift_start'], 0, 5) : null,
            'shift_end' => $d['shift_end'] ? substr((string) $d['shift_end'], 0, 5) : null,
            'first_in' => $iso($d['first_in']),
            'last_out' => $iso($d['last_out']),
            'late_min' => (int) $d['late_min'],
            'late_kind' => $d['late_kind'],
            'half_day' => (bool) $d['half_day'],
            'off_day_duty' => (bool) $d['off_day_duty'],
            'overtime_min' => (int) $d['overtime_min'],
            'plan_choice' => $d['plan_choice'],
            'source' => $d['source'],
            'correction' => $d['corrected_at'] ? [
                'status' => $d['override_status'],
                'first_in' => $iso($d['override_first_in']),
                'last_out' => $iso($d['override_last_out']),
                'reason' => $d['correction_reason'],
                'by_user_id' => $d['corrected_by'] !== null ? (int) $d['corrected_by'] : null,
                'by_name' => $d['corrected_by_name'],
                'at' => $iso($d['corrected_at']),
                // erp | field_api; null for corrections made before the column existed.
                'channel' => $d['correction_channel'] ?? null,
            ] : null,
            'locked' => $d['locked_at'] !== null,
        ];
    }
}
