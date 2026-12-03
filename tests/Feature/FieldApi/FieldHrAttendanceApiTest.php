<?php

namespace Tests\Feature\FieldApi;

use App\Models\AttendanceDay;
use App\Models\AttendanceDayCorrection;
use App\Models\AttendanceEvent;
use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\FieldWebhookEvent;
use App\Models\Location;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SalarySheet;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FieldHrAttendanceApiTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'test-field-token-hr-0123456789';

    private Location $branch;

    private Location $other;

    private User $integration;

    private Employee $emp;

    protected function setUp(): void
    {
        parent::setUp();
        // Monday 30 Nov 2026, 13:00 Dhaka.
        $this->travelTo(CarbonImmutable::parse('2026-11-30 13:00', 'Asia/Dhaka'));

        $this->branch = Location::create(['code' => 'HB1', 'name' => 'HR Branch', 'type' => 'branch', 'is_active' => true]);
        $this->other = Location::create(['code' => 'HB2', 'name' => 'Other Branch', 'type' => 'branch', 'is_active' => true]);

        $perm = Permission::query()->firstOrCreate(['slug' => 'field-api.hr-write'], ['name' => 'Field HR write']);
        $role = Role::query()->firstOrCreate(['slug' => 'field_integration'], ['name' => 'Field Integration']);
        $role->permissions()->sync([$perm->id]);
        $this->integration = User::factory()->create(['is_active' => true, 'role' => null]);
        $this->integration->roles()->sync([$role->id]);

        config([
            'field_api.enabled' => true,
            'field_api.token_sha256' => [hash('sha256', self::TOKEN)],
            'field_api.integration_user_id' => $this->integration->id,
            'field_api.webhook.enabled' => true,
            'field_api.webhook.url' => '',
            'hr_attendance.v2_enabled' => true,
        ]);

        $this->emp = Employee::create(['employee_code' => 'EMP-HR1', 'first_name' => 'Karim', 'joining_date' => '2025-01-01', 'employment_status' => 'active', 'is_active' => true]);
        $this->emp->locations()->sync([$this->branch->id]);
    }

    private function api(): self
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.self::TOKEN, 'Accept' => 'application/json']);
    }

    private function setBranchRules(): void
    {
        $this->api()->putJson('/api/field/v1/shifts', ['items' => [['branch_id' => $this->branch->id, 'start_time' => '10:00', 'end_time' => '19:00']]])->assertOk();
        $this->api()->putJson('/api/field/v1/weekly-offs', ['items' => [['branch_id' => $this->branch->id, 'weekdays' => ['fri']]]])->assertOk();
    }

    private function punch(string $clientId, string $type, string $at): array
    {
        return ['client_id' => $clientId, 'employee_id' => $this->emp->id, 'type' => $type, 'at' => $at, 'source' => 'app',
            'lat' => 23.81, 'lng' => 90.41, 'accuracy_m' => 12, 'device' => 'test-phone'];
    }

    private function day(string $date): array
    {
        $rows = $this->api()->getJson("/api/field/v1/attendance-days?employee_id={$this->emp->id}&from={$date}&to={$date}")->assertOk()->json('data');
        $this->assertCount(1, $rows);

        return $rows[0];
    }

    public function test_routes_answer_404_while_the_flag_is_off(): void
    {
        config(['hr_attendance.v2_enabled' => false]);
        $this->api()->getJson('/api/field/v1/shifts')->assertNotFound();
        $this->api()->postJson('/api/field/v1/attendance-events', ['events' => []])->assertNotFound();
    }

    public function test_writes_need_the_hr_write_permission(): void
    {
        $this->integration->roles()->sync([]);
        $this->api()->putJson('/api/field/v1/shifts', ['items' => [['branch_id' => $this->branch->id, 'start_time' => '10:00', 'end_time' => '19:00']]])
            ->assertForbidden()->assertJsonPath('error.code', 'FORBIDDEN');
        $this->api()->getJson('/api/field/v1/shifts')->assertOk();
    }

    public function test_settings_round_trip_and_emit_hr_settings_changed(): void
    {
        $this->setBranchRules();
        $this->api()->putJson('/api/field/v1/shifts', ['items' => [['employee_id' => $this->emp->id, 'start_time' => '09:00', 'end_time' => '18:00', 'grace_minutes' => 10]]])->assertOk();
        $this->api()->putJson('/api/field/v1/weekly-offs', ['items' => [['employee_id' => $this->emp->id, 'weekdays' => ['sat', 'fri']]]])->assertOk();

        $this->api()->getJson('/api/field/v1/shifts')->assertOk()
            ->assertJsonFragment(['scope' => 'branch', 'branch_id' => $this->branch->id, 'start_time' => '10:00', 'end_time' => '19:00', 'grace_minutes' => 15])
            ->assertJsonFragment(['scope' => 'employee', 'employee_id' => $this->emp->id, 'start_time' => '09:00', 'grace_minutes' => 10]);
        $this->api()->getJson('/api/field/v1/weekly-offs')->assertOk()
            ->assertJsonFragment(['employee_id' => $this->emp->id, 'weekdays' => ['fri', 'sat']]);

        $this->api()->putJson('/api/field/v1/hr-employee-rules', ['items' => [['employee_id' => $this->emp->id, 'off_day_duty_rate' => 450]]])->assertOk()
            ->assertJsonFragment(['employee_id' => $this->emp->id, 'off_day_duty_rate' => 450, 'is_default' => false]);

        $events = FieldWebhookEvent::query()->where('type', 'hr_settings.changed')->get();
        $this->assertTrue($events->contains(fn ($e) => ($e->payload['branchId'] ?? null) === $this->branch->id && ! isset($e->payload['employeeId'])));
        $this->assertTrue($events->contains(fn ($e) => ($e->payload['employeeId'] ?? null) === $this->emp->id));

        // Clearing the employee override falls back to the branch shift.
        $this->api()->putJson('/api/field/v1/shifts', ['items' => [['employee_id' => $this->emp->id, 'clear' => true]]])->assertOk()
            ->assertJsonPath('data.0.cleared', true);
        $this->assertSame('10:00', $this->day('2026-11-23')['shift_start']);
    }

    public function test_punches_are_idempotent_and_compute_late_and_overtime(): void
    {
        $this->setBranchRules();
        // Monday 23 Nov: in 10:30 Dhaka (sent as UTC), out 20:00.
        $batch = ['events' => [
            $this->punch('c-1', 'in', '2026-11-23T04:30:00Z'),
            $this->punch('c-2', 'out', '2026-11-23T20:00:00+06:00'),
        ]];
        $this->api()->postJson('/api/field/v1/attendance-events', $batch)->assertOk()
            ->assertJsonPath('data.0.status', 'created')->assertJsonPath('data.0.attendance_date', '2026-11-23');
        $this->api()->postJson('/api/field/v1/attendance-events', $batch)->assertOk()
            ->assertJsonPath('data.0.status', 'duplicate')->assertJsonPath('data.1.status', 'duplicate');
        $this->assertSame(2, AttendanceEvent::query()->count());

        $d = $this->day('2026-11-23');
        $this->assertSame('present', $d['status']);
        $this->assertSame(30, $d['late_min']);
        $this->assertSame('small', $d['late_kind']);
        $this->assertSame(60, $d['overtime_min']);
        $this->assertSame('2026-11-23T10:30:00+06:00', $d['first_in']);
        $this->assertSame('app', $d['source']);
        $this->assertSame($this->branch->id, $d['branch_id']);

        $this->assertTrue(FieldWebhookEvent::query()->where('type', 'attendance.changed')->get()
            ->contains(fn ($e) => $e->payload['employeeId'] === $this->emp->id && $e->payload['branchId'] === $this->branch->id));
        $this->assertSame(0, AttendanceRecord::query()->count(), 'v2 never writes attendance_records');
    }

    public function test_out_after_midnight_closes_the_previous_day(): void
    {
        $this->setBranchRules();
        $this->api()->postJson('/api/field/v1/attendance-events', ['events' => [
            $this->punch('m-1', 'in', '2026-11-24T10:00:00+06:00'),
            $this->punch('m-2', 'out', '2026-11-24T18:30:00Z'), // 00:30 on 25 Nov Dhaka
        ]])->assertOk()->assertJsonPath('data.1.attendance_date', '2026-11-24');

        $this->assertSame(330, $this->day('2026-11-24')['overtime_min']);
        $this->assertNull($this->day('2026-11-25')['last_out']);
    }

    public function test_future_punch_and_bad_batch_are_rejected(): void
    {
        $this->api()->postJson('/api/field/v1/attendance-events', ['events' => [$this->punch('f-1', 'in', '2026-12-01T10:00:00+06:00')]])
            ->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_FAILED');
        $this->api()->postJson('/api/field/v1/attendance-events', ['events' => [['client_id' => 'x', 'employee_id' => 999999, 'type' => 'in', 'at' => '2026-11-30T10:00:00+06:00']]])
            ->assertStatus(422);
        $this->assertSame(0, AttendanceEvent::query()->count());
    }

    public function test_off_day_duty_overtime_and_plan_window(): void
    {
        $this->setBranchRules();
        // Friday 27 Nov is the branch weekly off: in 15:00 -> off-day duty; out 21:40 -> 40 min off-day overtime.
        $this->api()->postJson('/api/field/v1/attendance-events', ['events' => [
            $this->punch('o-1', 'in', '2026-11-27T15:00:00+06:00'),
            $this->punch('o-2', 'out', '2026-11-27T21:40:00+06:00'),
        ]])->assertOk();
        $d = $this->day('2026-11-27');
        $this->assertSame('off_day_duty', $d['status']);
        $this->assertTrue($d['off_day_duty']);
        $this->assertSame(40, $d['overtime_min']);
        $this->assertSame('none', $d['late_kind']);

        // Plan for Friday 4 Dec: window opens Wed 2 Dec 00:00, closes Fri 4 Dec 12:00.
        $plan = ['employee_id' => $this->emp->id, 'date' => '2026-12-04', 'choice' => 'work'];
        $this->api()->putJson('/api/field/v1/off-day-plans', $plan)->assertStatus(422)->assertJsonPath('error.code', 'PLAN_WINDOW_CLOSED');
        $this->travelTo(CarbonImmutable::parse('2026-12-02 00:05', 'Asia/Dhaka'));
        $this->api()->putJson('/api/field/v1/off-day-plans', $plan)->assertOk()->assertJsonPath('data.choice', 'work');
        $this->travelTo(CarbonImmutable::parse('2026-12-04 11:59', 'Asia/Dhaka'));
        $this->api()->putJson('/api/field/v1/off-day-plans', ['choice' => 'off'] + $plan)->assertOk()->assertJsonPath('data.choice', 'off');
        $this->travelTo(CarbonImmutable::parse('2026-12-04 12:00', 'Asia/Dhaka'));
        $this->api()->putJson('/api/field/v1/off-day-plans', $plan)->assertStatus(422)->assertJsonPath('error.code', 'PLAN_WINDOW_CLOSED');
        $this->api()->putJson('/api/field/v1/off-day-plans', ['date' => '2026-12-03'] + $plan)->assertStatus(422)->assertJsonPath('error.code', 'NOT_OFF_DAY');

        $this->api()->getJson("/api/field/v1/off-day-plans?employee_id={$this->emp->id}&from=2026-12-01&to=2026-12-31")->assertOk()
            ->assertJsonPath('data.0.date', '2026-12-04')->assertJsonPath('data.0.choice', 'off');

        // Pre-selected "off" but checked in at 11:00: still off-day duty.
        $this->api()->postJson('/api/field/v1/attendance-events', ['events' => [$this->punch('o-3', 'in', '2026-12-04T11:00:00+06:00')]])->assertOk();
        $d = $this->day('2026-12-04');
        $this->assertSame('off_day_duty', $d['status']);
        $this->assertSame('off', $d['plan_choice']);
    }

    public function test_holidays_for_all_or_selected_branches(): void
    {
        $this->setBranchRules();
        $res = $this->api()->putJson('/api/field/v1/holidays', ['items' => [
            ['date' => '2026-11-24', 'name' => 'All-branch day'],
            ['date' => '2026-11-25', 'name' => 'Other only', 'branch_ids' => [$this->other->id]],
        ]])->assertOk();
        $this->assertNull($res->json('data.0.branch_ids'));

        $this->assertSame('holiday', $this->day('2026-11-24')['status']);
        $this->assertSame('All-branch day', $this->day('2026-11-24')['holiday_name']);
        $this->assertSame('absent', $this->day('2026-11-25')['status']);

        $this->api()->getJson('/api/field/v1/holidays?year=2026')->assertOk()->assertJsonCount(2, 'data');
        $this->assertTrue(FieldWebhookEvent::query()->where('type', 'hr_settings.changed')->get()
            ->contains(fn ($e) => ($e->payload['branchId'] ?? null) === $this->other->id));

        $id = $res->json('data.0.id');
        $this->api()->putJson('/api/field/v1/holidays', ['items' => [['id' => $id, 'delete' => true]]])->assertOk()->assertJsonPath('data.0.deleted', true);
        $this->assertSame('absent', $this->day('2026-11-24')['status']);
    }

    public function test_manual_correction_keeps_history_and_locks_after_salary_finalized(): void
    {
        $this->setBranchRules();
        $this->api()->postJson('/api/field/v1/attendance-events', ['events' => [$this->punch('k-1', 'in', '2026-11-23T12:30:00+06:00')]])->assertOk();
        $this->assertSame('half_day', $this->day('2026-11-23')['status']);

        $url = "/api/field/v1/attendance-days/{$this->emp->id}/2026-11-23";
        $this->api()->putJson($url, ['first_in' => '10:05'])->assertStatus(422);
        $this->api()->putJson($url, ['first_in' => '10:05', 'last_out' => '19:30', 'reason' => 'Phone was off', 'actor_name' => 'Admin Web: Rahim'])
            ->assertOk()
            ->assertJsonPath('data.status', 'present')
            ->assertJsonPath('data.late_kind', 'none')
            ->assertJsonPath('data.overtime_min', 30)
            ->assertJsonPath('data.source', 'correction')
            ->assertJsonPath('data.correction.reason', 'Phone was off')
            ->assertJsonPath('data.correction.by_name', 'Admin Web: Rahim')
            ->assertJsonPath('data.correction.channel', 'field_api');

        // The webhook names the day and the channel, so field-api can skip its own correction.
        $notice = FieldWebhookEvent::query()->where('type', 'attendance.changed')->get()
            ->first(fn ($e) => ($e->payload['date'] ?? null) === '2026-11-23');
        $this->assertNotNull($notice);
        $this->assertSame('field_api', $notice->toBody()['channel']);
        $this->assertSame('2026-11-23', $notice->toBody()['date']);
        $this->assertSame($this->emp->id, $notice->toBody()['employeeId']);

        $h = AttendanceDayCorrection::query()->sole();
        $this->assertSame('half_day', $h->before['status']);
        $this->assertSame('present', $h->after['status']);
        $this->assertSame('field_api', $h->channel);
        $this->assertSame($this->integration->id, $h->corrected_by);

        // Back to automatic.
        $this->api()->putJson($url, ['first_in' => null, 'last_out' => null, 'status' => 'auto', 'reason' => 'Undo'])->assertOk()
            ->assertJsonPath('data.status', 'half_day');

        $this->api()->putJson("/api/field/v1/attendance-days/{$this->emp->id}/2026-12-05", ['status' => 'present', 'reason' => 'x x x'])
            ->assertStatus(422)->assertJsonPath('error.code', 'FUTURE_DATE');

        // Finalizing November's salary sheet locks every day of the month.
        SalarySheet::query()->create(['period_year' => 2026, 'period_month' => 11, 'title' => 'Nov', 'status' => SalarySheet::STATUS_FINALIZED, 'finalized_at' => now()]);
        $this->api()->putJson($url, ['status' => 'present', 'reason' => 'Too late'])->assertStatus(409)->assertJsonPath('error.code', 'LOCKED');
        $this->assertTrue($this->day('2026-11-23')['locked']);

        // A late punch for a locked day is stored but does not change the frozen day.
        $this->api()->postJson('/api/field/v1/attendance-events', ['events' => [$this->punch('k-2', 'out', '2026-11-23T22:00:00+06:00')]])
            ->assertOk()->assertJsonPath('data.0.locked', true);
        $this->assertSame(0, $this->day('2026-11-23')['overtime_min']);
        $this->assertNotNull(AttendanceDay::query()->where('employee_id', $this->emp->id)->whereDate('attendance_date', '2026-11-23')->value('locked_at'));
    }

    public function test_month_summary(): void
    {
        $this->setBranchRules();
        $events = [];
        // Mon 2 .. Thu 5 Nov: three small lates and one big late.
        foreach (['02' => '10:20', '03' => '10:40', '04' => '11:00', '05' => '12:15'] as $dd => $t) {
            $events[] = $this->punch("s-$dd", 'in', "2026-11-{$dd}T{$t}:00+06:00");
        }
        $events[] = $this->punch('s-06', 'in', '2026-11-06T10:00:00+06:00'); // Friday: off-day duty
        $this->api()->postJson('/api/field/v1/attendance-events', ['events' => $events])->assertOk();

        $row = $this->api()->getJson("/api/field/v1/attendance-summary?month=2026-11&employee_id={$this->emp->id}")->assertOk()->json('data.0');
        $this->assertSame('2026-11', $row['month']);
        $this->assertSame(3, $row['small_lates']);
        $this->assertSame(1, $row['big_lates']);
        $this->assertEquals(1.5, $row['late_deduction_days']);
        $this->assertSame(1, $row['off_day_duties']);
        $this->assertEquals(300, $row['off_day_duty_pay']);
        $this->assertSame(4, $row['weekly_offs']); // Fridays 6, 13, 20, 27
        $this->assertSame(1, $row['pending_days']); // today (30 Nov) without a punch
        $this->assertSame(4, $row['present_days']);
        $this->assertSame(30 - 4 - 4 - 1, $row['absent_days']);
        $this->assertFalse($row['locked']);

        $branchRows = $this->api()->getJson("/api/field/v1/attendance-summary?month=2026-11&branch_id={$this->other->id}")->assertOk()->json('data');
        $this->assertSame([], $branchRows);
    }
}
