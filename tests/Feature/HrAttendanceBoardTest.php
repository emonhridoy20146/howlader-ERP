<?php

namespace Tests\Feature;

use App\Models\AttendanceDay;
use App\Models\AttendanceDayCorrection;
use App\Models\AttendanceEvent;
use App\Models\Employee;
use App\Models\FieldWebhookEvent;
use App\Models\HrShift;
use App\Models\HrWeeklyOff;
use App\Models\Location;
use App\Models\PayrollRun;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Hr\AttendanceDayService;
use App\Services\PermissionSyncService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HrAttendanceBoardTest extends TestCase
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
        $this->branch = Location::create(['code' => 'BB1', 'name' => 'Board Branch', 'type' => 'branch', 'is_active' => true]);
        $this->emp = Employee::create(['employee_code' => 'EMP-B1', 'first_name' => 'Board', 'last_name' => 'Staff', 'joining_date' => '2025-01-01',
            'employment_status' => 'active', 'is_active' => true]);
        $this->emp->locations()->sync([$this->branch->id]);
        HrShift::create(['location_id' => $this->branch->id, 'start_time' => '10:00', 'end_time' => '19:00', 'grace_minutes' => 15]);
        HrWeeklyOff::create(['location_id' => $this->branch->id, 'weekdays' => ['fri']]);
        // Dhaka = UTC+6; app timezone stores the same wall clock as the existing v2 tests.
        AttendanceEvent::create(['employee_id' => $this->emp->id, 'type' => 'in', 'occurred_at' => '2026-11-23 10:00:00', 'source' => 'app']);
        AttendanceEvent::create(['employee_id' => $this->emp->id, 'type' => 'out', 'occurred_at' => '2026-11-23 19:00:00', 'source' => 'app']);
        AttendanceEvent::create(['employee_id' => $this->emp->id, 'type' => 'in', 'occurred_at' => '2026-11-24 10:40:00', 'source' => 'app']);
        AttendanceEvent::create(['employee_id' => $this->emp->id, 'type' => 'out', 'occurred_at' => '2026-11-24 19:00:00', 'source' => 'app']);
    }

    private function userWith(array $slugs): User
    {
        $role = Role::query()->create(['slug' => 'board-test-'.uniqid(), 'name' => 'Board test']);
        $role->permissions()->sync(Permission::query()->whereIn('slug', $slugs)->pluck('id'));
        $user = User::factory()->create(['role' => null, 'is_active' => true]);
        $user->roles()->sync([$role->id]);
        $user->accessibleLocations()->sync([$this->branch->id]);

        return $user;
    }

    public function test_board_shows_colour_grid_summary_and_filters(): void
    {
        $other = Employee::create(['employee_code' => 'EMP-B2', 'first_name' => 'Other', 'joining_date' => '2025-01-01', 'employment_status' => 'active', 'is_active' => true]);
        $other->locations()->sync([$this->branch->id]);

        $res = $this->actingAs($this->admin)->get(route('hr.attendance.v2.month', ['month' => '2026-11', 'location_id' => $this->branch->id]))->assertOk();
        $res->assertSee('November 2026')->assertSee('Board Staff')->assertSee('Other')
            ->assertSee('data-cell="2026-11-23" data-status="present"', false)
            ->assertSee('data-cell="2026-11-27" data-status="weekly_off"', false)
            ->assertSee('data-cell="2026-11-02" data-status="absent"', false);

        $this->actingAs($this->admin)->get(route('hr.attendance.v2.month', ['month' => '2026-11', 'employee_id' => $this->emp->id]))->assertOk()
            ->assertSee('Board Staff')->assertDontSee('data-employee-row="'.$other->id.'"', false)
            ->assertSee('data-total="late">1<', false);

        $this->actingAs($this->admin)->get(route('hr.attendance.index'))->assertOk()->assertSee('Monthly board');
    }

    public function test_board_needs_attendance_access_and_flag(): void
    {
        $nobody = $this->userWith([]);
        $this->actingAs($nobody)->get(route('hr.attendance.v2.month'))->assertForbidden();
        $viewer = $this->userWith(['attendance-record.view-any']);
        $this->actingAs($viewer)->get(route('hr.attendance.v2.month'))->assertOk();

        config(['hr_attendance.v2_enabled' => false]);
        $this->actingAs($this->admin)->get('/hr/attendance/v2/month')->assertNotFound();
    }

    public function test_mark_absent_with_reason_keeps_history_fires_webhook_and_manual_wins_over_field_sync(): void
    {
        $correct = route('hr.attendance.v2.day.correct', [$this->emp, '2026-11-23']);
        config(['field_api.webhook.enabled' => true]);

        $this->actingAs($this->admin)->put($correct, ['status' => 'absent', 'reason' => 'Left without permission'])->assertRedirect();
        $days = app(AttendanceDayService::class);
        $this->assertSame('absent', $days->day($this->emp, '2026-11-23')['status']);
        $h = AttendanceDayCorrection::query()->sole();
        $this->assertSame('present', $h->before['status']);
        $this->assertSame('absent', $h->after['status']);
        $notice = FieldWebhookEvent::query()->where('type', 'attendance.changed')->sole();
        // A web correction names the day and channel erp: field-api imports it as an ERP override.
        $this->assertSame('2026-11-23', $notice->toBody()['date']);
        $this->assertSame('erp', $notice->toBody()['channel']);
        $this->assertSame('erp', AttendanceDay::query()->where('employee_id', $this->emp->id)->whereDate('attendance_date', '2026-11-23')->value('correction_channel'));

        // A later field punch for the same day does not override the manual status.
        $days->recordEvents([['client_id' => 'field-late-1', 'employee_id' => $this->emp->id, 'type' => 'in',
            'at' => CarbonImmutable::parse('2026-11-23 11:00', 'Asia/Dhaka'), 'source' => 'app']], null);
        $day = $days->day($this->emp, '2026-11-23');
        $this->assertSame('absent', $day['status']);
        $this->assertSame('correction', $day['source']);

        // Change in/out times with a reason.
        $this->actingAs($this->admin)->put($correct, ['first_in' => '09:55', 'last_out' => '19:05', 'status' => 'auto', 'reason' => 'Card reader fault'])->assertRedirect();
        $this->assertSame('present', $days->day($this->emp, '2026-11-23')['status']);
        $this->actingAs($this->admin)->get(route('hr.attendance.v2.day', [$this->emp, '2026-11-23']))->assertOk()
            ->assertSee('Left without permission')->assertSee('Card reader fault')->assertSee('Mark absent')->assertSee('09:55');
        $this->assertSame(2, AttendanceDayCorrection::query()->count());
    }

    public function test_correction_reason_required_permission_and_lock(): void
    {
        $correct = route('hr.attendance.v2.day.correct', [$this->emp, '2026-11-23']);
        $this->actingAs($this->admin)->putJson($correct, ['status' => 'absent'])->assertStatus(422)->assertJsonValidationErrors('reason');

        $viewer = $this->userWith(['attendance-record.view-any']);
        $this->actingAs($viewer)->put($correct, ['status' => 'absent', 'reason' => 'no perm'])->assertForbidden();
        $this->assertSame(0, AttendanceDayCorrection::query()->count());

        PayrollRun::create(['period_year' => 2026, 'period_month' => 11, 'status' => PayrollRun::STATUS_FINALIZED, 'finalized_at' => now()]);
        $this->actingAs($this->admin)->put($correct, ['status' => 'absent', 'reason' => 'too late'])->assertSessionHasErrors('reason');
        $this->assertSame(0, AttendanceDayCorrection::query()->count());
        $this->actingAs($this->admin)->get(route('hr.attendance.v2.day', [$this->emp, '2026-11-23']))->assertOk()->assertDontSee('Mark absent');
        $this->actingAs($this->admin)->get(route('hr.attendance.v2.month', ['month' => '2026-11']))->assertOk()->assertSee('Payroll finalized · locked');
    }
}
