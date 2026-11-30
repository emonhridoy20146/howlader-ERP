<?php

namespace Tests\Feature;

use App\Models\AttendanceDayCorrection;
use App\Models\AttendanceEvent;
use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\HrHoliday;
use App\Models\HrShift;
use App\Models\HrWeeklyOff;
use App\Models\Location;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Hr\AttendanceDayService;
use App\Services\PermissionSyncService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HrAttendanceV2Test extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Location $branch;

    private Employee $emp;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionSyncService::class)->syncFromPolicies();
        $this->travelTo(CarbonImmutable::parse('2026-11-30 13:00', 'Asia/Dhaka'));
        config(['hr_attendance.v2_enabled' => true]);

        $this->admin = User::factory()->create(['role' => 'admin']);
        $this->branch = Location::create(['code' => 'EB1', 'name' => 'ERP Branch', 'type' => 'branch', 'is_active' => true]);
        $this->emp = Employee::create(['employee_code' => 'EMP-V2', 'first_name' => 'Office', 'last_name' => 'Staff', 'joining_date' => '2025-01-01',
            'employment_status' => 'active', 'is_active' => true]);
        $this->emp->locations()->sync([$this->branch->id]);
        HrShift::create(['location_id' => $this->branch->id, 'start_time' => '10:00', 'end_time' => '19:00', 'grace_minutes' => 15]);
        HrWeeklyOff::create(['location_id' => $this->branch->id, 'weekdays' => ['fri']]);
    }

    private function gridSave(string $date, string $status, ?string $in, ?string $out): void
    {
        $this->actingAs($this->admin)->post(route('hr.attendance.store'), [
            'attendance_date' => $date,
            'records' => [['employee_id' => $this->emp->id, 'status' => $status, 'check_in' => $in, 'check_out' => $out]],
        ])->assertRedirect();
    }

    public function test_flag_off_keeps_the_grid_exactly_as_before(): void
    {
        config(['hr_attendance.v2_enabled' => false]);
        $this->gridSave('2026-11-23', 'present', '10:40', '19:00');

        $this->assertSame(1, AttendanceRecord::query()->count());
        $this->assertSame(0, AttendanceEvent::query()->count());
        $this->actingAs($this->admin)->get(route('hr.attendance.index', ['date' => '2026-11-23']))
            ->assertOk()->assertDontSee('Computed')->assertDontSee('Shifts, offs');
        $this->actingAs($this->admin)->get('/hr/attendance/v2/settings')->assertNotFound();
        $this->actingAs($this->admin)->get(route('hr.employees.show', $this->emp))->assertOk()->assertDontSee('attendance-v2-stats', false);
    }

    public function test_grid_entries_follow_the_same_rules_as_app_punches(): void
    {
        $this->gridSave('2026-11-23', 'present', '10:40', '19:45');

        $this->assertSame(1, AttendanceRecord::query()->count(), 'the grid keeps writing attendance_records');
        $this->assertSame(2, AttendanceEvent::query()->where('source', 'manual')->count());
        $day = app(AttendanceDayService::class)->day($this->emp, '2026-11-23');
        $this->assertSame('present', $day['status']);
        $this->assertSame('small', $day['late_kind']);
        $this->assertSame(45, $day['overtime_min']);
        $this->assertSame('manual', $day['source']);

        $this->actingAs($this->admin)->get(route('hr.attendance.index', ['date' => '2026-11-23']))
            ->assertOk()->assertSee('Computed')->assertSee('40 min (small)')->assertSee('45 min');

        // Re-saving with new times moves the same punches; marking absent removes them.
        // (The grid's own upsert of attendance_records only matches on MySQL date columns, so clear it for SQLite.)
        AttendanceRecord::query()->delete();
        $this->gridSave('2026-11-23', 'present', '09:55', '19:00');
        $this->assertSame(2, AttendanceEvent::query()->count());
        $this->assertSame('none', app(AttendanceDayService::class)->day($this->emp, '2026-11-23')['late_kind']);
        AttendanceRecord::query()->delete();
        $this->gridSave('2026-11-23', 'absent', '09:55', '19:00');
        $this->assertSame(0, AttendanceEvent::query()->count());
        $this->assertSame('absent', app(AttendanceDayService::class)->day($this->emp, '2026-11-23')['status']);
    }

    public function test_settings_pages_save_rules_and_need_the_manage_permission(): void
    {
        $this->actingAs($this->admin)->get(route('hr.attendance.v2.settings'))->assertOk()->assertSee('ERP Branch');

        $this->actingAs($this->admin)->put(route('hr.attendance.v2.settings.branch', $this->branch), [
            'start_time' => '09:30', 'end_time' => '18:30', 'grace_minutes' => 15, 'weekdays' => ['sat'],
        ])->assertRedirect();
        $this->assertSame('09:30', HrShift::query()->where('location_id', $this->branch->id)->sole()->startHm());
        $this->assertSame(['sat'], HrWeeklyOff::query()->where('location_id', $this->branch->id)->sole()->weekdayNames());

        $this->actingAs($this->admin)->put(route('hr.attendance.v2.settings.employee'), [
            'employee_id' => $this->emp->id, 'start_time' => '08:00', 'end_time' => '17:00', 'weekly_off_mode' => 'custom', 'weekdays' => ['fri'], 'off_day_duty_rate' => 400,
        ])->assertRedirect();
        $svc = app(AttendanceDayService::class);
        $this->assertSame('08:00', $svc->resolveShift($this->emp, $this->branch->id)['start']);
        $this->assertSame(['fri'], $svc->resolveWeeklyOff($this->emp, $this->branch->id)['weekdays']);
        $this->assertSame(400.0, $svc->offDayDutyRate($this->emp));

        $this->actingAs($this->admin)->post(route('hr.attendance.v2.settings.holidays.store'), [
            'holiday_date' => '2026-12-16', 'name' => 'Victory Day', 'scope' => 'all',
        ])->assertRedirect();
        $holiday = HrHoliday::query()->sole();
        $this->assertNull($holiday->location_ids);
        $this->actingAs($this->admin)->get(route('hr.attendance.v2.settings', ['year' => 2026]))->assertOk()->assertSee('Victory Day');
        $this->actingAs($this->admin)->delete(route('hr.attendance.v2.settings.holidays.destroy', $holiday))->assertRedirect();
        $this->assertSame(0, HrHoliday::query()->count());

        // A user who can open attendance but not manage rules can view, not change.
        $viewer = $this->userWith(['attendance-record.view-any']);
        $this->actingAs($viewer)->get(route('hr.attendance.v2.settings'))->assertOk()->assertDontSee('Add holiday');
        $this->actingAs($viewer)->post(route('hr.attendance.v2.settings.holidays.store'), [
            'holiday_date' => '2026-12-16', 'name' => 'X', 'scope' => 'all',
        ])->assertForbidden();
    }

    public function test_day_page_correction_keeps_history_and_profile_shows_overtime(): void
    {
        AttendanceEvent::create(['employee_id' => $this->emp->id, 'type' => 'in', 'occurred_at' => '2026-11-23 12:10:00', 'source' => 'app']);
        AttendanceEvent::create(['employee_id' => $this->emp->id, 'type' => 'out', 'occurred_at' => '2026-11-23 20:30:00', 'source' => 'app']);
        AttendanceEvent::create(['employee_id' => $this->emp->id, 'type' => 'in', 'occurred_at' => '2026-11-27 10:00:00', 'source' => 'app']);
        AttendanceEvent::create(['employee_id' => $this->emp->id, 'type' => 'out', 'occurred_at' => '2026-11-27 22:00:00', 'source' => 'app']);
        AttendanceEvent::create(['employee_id' => $this->emp->id, 'type' => 'in', 'occurred_at' => '2026-10-05 10:00:00', 'source' => 'app']);
        AttendanceEvent::create(['employee_id' => $this->emp->id, 'type' => 'out', 'occurred_at' => '2026-10-05 21:00:00', 'source' => 'app']);

        $url = route('hr.attendance.v2.day', [$this->emp, '2026-11-23']);
        $this->actingAs($this->admin)->get($url)->assertOk()->assertSee('half day');

        $viewer = $this->userWith(['attendance-record.view-any']);
        $this->actingAs($viewer)->put(route('hr.attendance.v2.day.correct', [$this->emp, '2026-11-23']), ['status' => 'present', 'reason' => 'ok'])->assertForbidden();

        $this->actingAs($this->admin)->put(route('hr.attendance.v2.day.correct', [$this->emp, '2026-11-23']), [
            'first_in' => '10:00', 'status' => 'auto', 'reason' => 'Traffic jam, approved by manager',
        ])->assertRedirect($url);
        $this->assertSame('present', app(AttendanceDayService::class)->day($this->emp, '2026-11-23')['status']);
        $history = AttendanceDayCorrection::query()->sole();
        $this->assertSame('erp', $history->channel);
        $this->assertSame($this->admin->id, $history->corrected_by);
        $this->actingAs($this->admin)->get($url)->assertOk()->assertSee('Traffic jam, approved by manager');

        // Profile: Nov = 90 normal + 60 off-day minutes, Oct = 120 normal; average over 7 months.
        $stats = app(AttendanceDayService::class)->overtimeStats($this->emp);
        $this->assertSame('2026-11', $stats['months'][0]['month']);
        $this->assertSame(90, $stats['months'][0]['overtime_normal_min']);
        $this->assertSame(60, $stats['months'][0]['overtime_off_day_min']);
        $this->assertSame(120, $stats['months'][1]['overtime_total_min']);
        $this->assertCount(7, $stats['months']);
        $this->assertSame(1, $stats['off_day_duties']);
        $this->assertSame((int) round(270 / 7), $stats['average_overtime_min']);

        $this->actingAs($this->admin)->get(route('hr.employees.show', $this->emp))->assertOk()
            ->assertSee('attendance-v2-stats', false)->assertSee('Overtime (this month and last 6 months)')->assertSee('2h 30m');
        $this->assertSame(0, AttendanceRecord::query()->count());
    }

    /** @param list<string> $slugs */
    private function userWith(array $slugs): User
    {
        $role = Role::query()->create(['slug' => 'v2-test-'.count($slugs).uniqid(), 'name' => 'V2 test']);
        $role->permissions()->sync(Permission::query()->whereIn('slug', $slugs)->pluck('id'));
        $user = User::factory()->create(['role' => null, 'is_active' => true]);
        $user->roles()->sync([$role->id]);
        $user->accessibleLocations()->sync([$this->branch->id]);

        return $user;
    }
}
