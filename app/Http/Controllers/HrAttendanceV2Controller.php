<?php

namespace App\Http\Controllers;

use App\Models\AttendanceDay;
use App\Models\AttendanceDayCorrection;
use App\Models\AttendanceEvent;
use App\Models\Employee;
use App\Models\HrEmployeeRule;
use App\Models\HrHoliday;
use App\Models\HrShift;
use App\Models\HrWeeklyOff;
use App\Models\Location;
use App\Models\User;
use App\Services\Hr\AttendanceDayService;
use App\Services\Hr\HrAttendanceException;
use App\Services\Hr\HrSettingsService;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * ERP screens for HR attendance v2: rule settings (shifts, weekly offs, holidays, duty rates)
 * and the per-day detail with manual correction. Routes 404 unless HR_ATTENDANCE_V2_ENABLED=true;
 * viewing needs attendance access, changing needs hr-attendance-settings.manage / attendance-record.correct.
 */
class HrAttendanceV2Controller extends Controller
{
    public function __construct(
        private readonly AttendanceDayService $days,
        private readonly HrSettingsService $settings,
    ) {}

    public function settings(Request $request): View
    {
        $branches = Location::query()->where('type', 'branch')->orderBy('name')->get();
        $shifts = HrShift::query()->get();
        $offs = HrWeeklyOff::query()->get();
        $employees = Employee::query()->with('locations')->where('is_active', true)->orderBy('employee_code')->get();
        $rules = HrEmployeeRule::query()->get()->keyBy('employee_id');
        $year = (int) $request->input('year', CarbonImmutable::parse($this->days->today())->year);
        $holidays = HrHoliday::query()->whereBetween('holiday_date', ["$year-01-01", "$year-12-31"])->orderBy('holiday_date')->get();

        return view('hr.attendance-v2.settings', [
            'branches' => $branches,
            'branchShifts' => $shifts->whereNotNull('location_id')->keyBy('location_id'),
            'branchOffs' => $offs->whereNotNull('location_id')->keyBy('location_id'),
            'employeeShifts' => $shifts->whereNotNull('employee_id')->keyBy('employee_id'),
            'employeeOffs' => $offs->whereNotNull('employee_id')->keyBy('employee_id'),
            'employees' => $employees,
            'rules' => $rules,
            'holidays' => $holidays,
            'year' => $year,
            'weekdays' => array_keys(HrWeeklyOff::WEEKDAYS),
            'canManage' => $this->can($request, 'hr-attendance-settings.manage'),
            'defaults' => ['start' => config('hr_attendance.default_shift.start'), 'end' => config('hr_attendance.default_shift.end'),
                'grace' => (int) config('hr_attendance.grace_minutes'), 'rate' => (float) config('hr_attendance.off_day_duty_rate_default')],
        ]);
    }

    public function updateBranch(Request $request, Location $location): RedirectResponse
    {
        $user = $this->authorizeManage($request);
        $data = $request->validate([
            'start_time' => ['nullable', 'date_format:H:i', 'required_with:end_time'],
            'end_time' => ['nullable', 'date_format:H:i', 'required_with:start_time'],
            'grace_minutes' => ['nullable', 'integer', 'min:0', 'max:240'],
            'weekdays' => ['nullable', 'array'],
            'weekdays.*' => ['in:'.implode(',', array_keys(HrWeeklyOff::WEEKDAYS))],
        ]);
        $this->settings->setShift($location->id, null, $data['start_time'] ?? null, $data['end_time'] ?? null, isset($data['grace_minutes']) ? (int) $data['grace_minutes'] : null, $user);
        $this->settings->setWeeklyOff($location->id, null, $data['weekdays'] ?? [], $user);

        return back()->with('status', "Rules saved for {$location->name}.");
    }

    public function updateEmployee(Request $request): RedirectResponse
    {
        $user = $this->authorizeManage($request);
        $data = $request->validate([
            'employee_id' => ['required', 'integer', 'exists:employees,id'],
            'start_time' => ['nullable', 'date_format:H:i', 'required_with:end_time'],
            'end_time' => ['nullable', 'date_format:H:i', 'required_with:start_time'],
            'grace_minutes' => ['nullable', 'integer', 'min:0', 'max:240'],
            'weekly_off_mode' => ['required', 'in:inherit,custom'],
            'weekdays' => ['nullable', 'array'],
            'weekdays.*' => ['in:'.implode(',', array_keys(HrWeeklyOff::WEEKDAYS))],
            'off_day_duty_rate' => ['nullable', 'numeric', 'min:0', 'max:100000'],
        ]);
        $id = (int) $data['employee_id'];
        $this->settings->setShift(null, $id, $data['start_time'] ?? null, $data['end_time'] ?? null, isset($data['grace_minutes']) ? (int) $data['grace_minutes'] : null, $user);
        $this->settings->setWeeklyOff(null, $id, $data['weekly_off_mode'] === 'custom' ? ($data['weekdays'] ?? []) : null, $user);
        $this->settings->setOffDayDutyRate($id, isset($data['off_day_duty_rate']) ? (float) $data['off_day_duty_rate'] : null, $user);

        return back()->with('status', 'Employee override saved.');
    }

    public function storeHoliday(Request $request): RedirectResponse
    {
        $user = $this->authorizeManage($request);
        $data = $request->validate([
            'holiday_date' => ['required', 'date_format:Y-m-d'],
            'name' => ['required', 'string', 'max:120'],
            'scope' => ['required', 'in:all,selected'],
            'branch_ids' => ['nullable', 'array', 'required_if:scope,selected'],
            'branch_ids.*' => ['integer', 'exists:locations,id'],
        ]);
        $this->settings->saveHoliday(null, $data['holiday_date'], $data['name'], $data['scope'] === 'all' ? null : $data['branch_ids'], $user);

        return back()->with('status', 'Holiday added.');
    }

    public function destroyHoliday(Request $request, HrHoliday $holiday): RedirectResponse
    {
        $this->authorizeManage($request);
        $this->settings->deleteHoliday($holiday);

        return back()->with('status', 'Holiday removed.');
    }

    public function day(Request $request, Employee $employee, string $date): View
    {
        $this->assertVisible($request, $employee);
        $date = CarbonImmutable::parse($date)->toDateString();
        $day = $this->days->day($employee->load('locations'), $date);
        [$from, $to] = $this->days->rules()->dayWindow($date);
        $appTz = (string) config('app.timezone');
        $events = AttendanceEvent::query()->with('createdByUser:id,name')->where('employee_id', $employee->id)
            ->where('occurred_at', '>=', $from->setTimezone($appTz)->format('Y-m-d H:i:s'))
            ->where('occurred_at', '<', $to->setTimezone($appTz)->format('Y-m-d H:i:s'))
            ->orderBy('occurred_at')->get();
        $history = AttendanceDayCorrection::query()->where('employee_id', $employee->id)->whereDate('attendance_date', $date)->orderByDesc('id')->get();

        return view('hr.attendance-v2.day', [
            'employee' => $employee,
            'date' => $date,
            'day' => $day,
            'events' => $events,
            'history' => $history,
            'locked' => $day['locked_at'] !== null || $this->days->isMonthLocked($date),
            'canCorrect' => $this->can($request, 'attendance-record.correct'),
            'statuses' => AttendanceDay::OVERRIDE_STATUSES,
        ]);
    }

    public function correct(Request $request, Employee $employee, string $date): RedirectResponse
    {
        $this->assertVisible($request, $employee);
        if (! $this->can($request, 'attendance-record.correct')) {
            abort(403);
        }
        $date = CarbonImmutable::parse($date)->toDateString();
        $data = $request->validate([
            'first_in' => ['nullable', 'date_format:H:i'],
            'last_out' => ['nullable', 'date_format:H:i'],
            'status' => ['required', 'in:auto,'.implode(',', AttendanceDay::OVERRIDE_STATUSES)],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);
        $tz = $this->days->rules()->timezone();
        [$dayStart] = $this->days->rules()->dayWindow($date);
        $time = function (?string $hm, bool $isOut) use ($date, $tz, $dayStart) {
            if ($hm === null || $hm === '') {
                return null;
            }
            $at = CarbonImmutable::parse("$date $hm", $tz);

            return $isOut && $at->lt($dayStart) ? $at->addDay() : $at;
        };

        try {
            $this->days->correct($employee->load('locations'), $date, [
                'first_in' => $time($data['first_in'] ?? null, false),
                'last_out' => $time($data['last_out'] ?? null, true),
                'status' => $data['status'],
                'reason' => $data['reason'],
            ], $request->user(), null, 'erp');
        } catch (HrAttendanceException $e) {
            return back()->withErrors(['reason' => $e->getMessage()]);
        }

        return redirect()->route('hr.attendance.v2.day', [$employee, $date])->with('status', 'Attendance corrected.');
    }

    private function can(Request $request, string $permission): bool
    {
        $user = $request->user();

        return $user instanceof User && $user->hasPermission($permission);
    }

    private function authorizeManage(Request $request): User
    {
        if (! $this->can($request, 'hr-attendance-settings.manage')) {
            abort(403);
        }

        return $request->user();
    }

    private function assertVisible(Request $request, Employee $employee): void
    {
        $visible = Employee::query()->whereKey($employee->id)->visibleToUser($request->user())->exists();
        if (! $visible) {
            abort(404);
        }
    }
}
