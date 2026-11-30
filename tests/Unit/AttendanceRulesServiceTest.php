<?php

namespace Tests\Unit;

use App\Services\Hr\AttendanceRulesService;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class AttendanceRulesServiceTest extends TestCase
{
    private AttendanceRulesService $rules;

    protected function setUp(): void
    {
        parent::setUp();
        $this->rules = new AttendanceRulesService;
    }

    private function at(string $local): CarbonImmutable
    {
        return CarbonImmutable::parse($local, 'Asia/Dhaka');
    }

    /** @param list<array{0: string, 1: string}> $punches [type, local datetime] */
    private function day(string $date, array $punches, array $over = []): array
    {
        return $this->rules->computeDay(array_merge([
            'date' => $date,
            'today' => '2026-12-31',
            'employed' => true,
            'shift_start' => '10:00',
            'shift_end' => '19:00',
            'grace_minutes' => 15,
            'is_weekly_off' => false,
            'holiday' => null,
            'events' => array_map(fn ($p) => ['type' => $p[0], 'at' => $this->at($p[1]), 'source' => $p[2] ?? 'app'], $punches),
        ], $over));
    }

    public function test_within_grace_is_not_late(): void
    {
        $d = $this->day('2026-11-03', [['in', '2026-11-03 10:15'], ['out', '2026-11-03 19:00']]);
        $this->assertSame('present', $d['status']);
        $this->assertSame(15, $d['late_min']);
        $this->assertSame('none', $d['late_kind']);
        $this->assertSame(0, $d['overtime_min']);
    }

    public function test_small_and_big_late_boundaries(): void
    {
        $small = $this->day('2026-11-03', [['in', '2026-11-03 10:16']]);
        $this->assertSame('small', $small['late_kind']);
        $this->assertSame('present', $small['status']);

        $stillSmall = $this->day('2026-11-03', [['in', '2026-11-03 11:59']]);
        $this->assertSame('small', $stillSmall['late_kind']);

        $big = $this->day('2026-11-03', [['in', '2026-11-03 12:00']]);
        $this->assertSame('big', $big['late_kind']);
        $this->assertSame('half_day', $big['status']);
        $this->assertTrue($big['half_day']);
    }

    public function test_utc_punch_is_read_in_dhaka_time(): void
    {
        // 03:55Z = 09:55 Dhaka: on time.
        $d = $this->rules->computeDay([
            'date' => '2026-11-03', 'today' => '2026-12-31', 'employed' => true, 'shift_start' => '10:00', 'shift_end' => '19:00',
            'grace_minutes' => 15, 'is_weekly_off' => false, 'holiday' => null,
            'events' => [['type' => 'in', 'at' => CarbonImmutable::parse('2026-11-03T03:55:00Z'), 'source' => 'app']],
        ]);
        $this->assertSame('present', $d['status']);
        $this->assertSame(0, $d['late_min']);
        $this->assertSame('2026-11-03 09:55', $d['first_in']->format('Y-m-d H:i'));
    }

    public function test_overtime_after_shift_end_and_after_midnight(): void
    {
        $d = $this->day('2026-11-03', [['in', '2026-11-03 09:50'], ['out', '2026-11-03 20:30']]);
        $this->assertSame(90, $d['overtime_min']);

        // Out at 00:30 the next day still closes 3 Nov (punches before 04:00 belong to yesterday).
        $late = $this->day('2026-11-03', [['in', '2026-11-03 09:50'], ['out', '2026-11-04 00:30']]);
        $this->assertSame(330, $late['overtime_min']);
        $this->assertSame('2026-11-03', $this->rules->dateForPunch($this->at('2026-11-04 00:30')));
        $this->assertSame('2026-11-04', $this->rules->dateForPunch($this->at('2026-11-04 04:00')));

        // ... and is not part of 4 Nov.
        $next = $this->day('2026-11-04', [['out', '2026-11-04 00:30']]);
        $this->assertNull($next['last_out']);
        $this->assertSame('absent', $next['status']);
    }

    public function test_overnight_shift_end_rolls_to_next_day(): void
    {
        $d = $this->day('2026-11-03', [['in', '2026-11-03 20:00'], ['out', '2026-11-04 03:00']], ['shift_start' => '20:00', 'shift_end' => '02:00']);
        $this->assertSame('present', $d['status']);
        $this->assertSame(60, $d['overtime_min']);
    }

    public function test_no_punch_is_absent_in_the_past_and_pending_today(): void
    {
        $this->assertSame('absent', $this->day('2026-11-03', [])['status']);
        $this->assertSame('pending', $this->day('2026-11-03', [], ['today' => '2026-11-03'])['status']);
        $this->assertSame('pending', $this->day('2026-11-05', [], ['today' => '2026-11-03'])['status']);
        $this->assertSame('not_employed', $this->day('2026-11-03', [], ['employed' => false])['status']);
    }

    public function test_holiday_wins_over_weekly_off_and_absence(): void
    {
        $d = $this->day('2026-11-06', [], ['holiday' => 'Victory Day', 'is_weekly_off' => true]);
        $this->assertSame('holiday', $d['status']);
        $this->assertSame('holiday', $d['day_kind']);
    }

    public function test_off_day_duty_depends_on_first_check_in_before_four_pm(): void
    {
        $duty = $this->day('2026-11-06', [['in', '2026-11-06 15:59'], ['out', '2026-11-06 22:10']], ['is_weekly_off' => true]);
        $this->assertSame('off_day_duty', $duty['status']);
        $this->assertTrue($duty['off_day_duty']);
        $this->assertSame(70, $duty['overtime_min']);
        $this->assertSame('none', $duty['late_kind']);

        $tooLate = $this->day('2026-11-06', [['in', '2026-11-06 16:00'], ['out', '2026-11-06 21:30']], ['is_weekly_off' => true, 'plan_choice' => 'work']);
        $this->assertSame('weekly_off', $tooLate['status']);
        $this->assertFalse($tooLate['off_day_duty']);
        $this->assertSame(30, $tooLate['overtime_min'], 'Off-day overtime after 21:00 counts regardless of check-in.');
        $this->assertSame('work', $tooLate['plan_choice']);

        // Pre-selecting "off" does not stop the duty from counting.
        $plannedOff = $this->day('2026-11-06', [['in', '2026-11-06 10:00']], ['is_weekly_off' => true, 'plan_choice' => 'off']);
        $this->assertSame('off_day_duty', $plannedOff['status']);

        $rest = $this->day('2026-11-06', [], ['is_weekly_off' => true]);
        $this->assertSame('weekly_off', $rest['status']);
    }

    public function test_manual_correction_overrides(): void
    {
        $times = $this->day('2026-11-03', [['in', '2026-11-03 12:30']], ['override_first_in' => $this->at('2026-11-03 10:05')]);
        $this->assertSame('present', $times['status']);
        $this->assertSame('correction', $times['source']);

        $absent = $this->day('2026-11-03', [['in', '2026-11-03 10:00']], ['override_status' => 'absent']);
        $this->assertSame('absent', $absent['status']);

        $present = $this->day('2026-11-03', [['in', '2026-11-03 12:30']], ['override_status' => 'present']);
        $this->assertSame('present', $present['status']);
        $this->assertSame('none', $present['late_kind']);

        $half = $this->day('2026-11-03', [], ['override_status' => 'half_day']);
        $this->assertSame('half_day', $half['status']);
    }

    public function test_manual_and_app_sources(): void
    {
        $mixed = $this->day('2026-11-03', [['in', '2026-11-03 10:00', 'manual'], ['out', '2026-11-03 19:00', 'app']]);
        $this->assertSame('mixed', $mixed['source']);
        $this->assertSame('manual', $this->day('2026-11-03', [['in', '2026-11-03 10:00', 'manual']])['source']);
    }

    public function test_month_summary_late_deductions_and_overtime(): void
    {
        $days = [];
        // 7 small lates -> floor(7/3) = 2 days.
        for ($i = 1; $i <= 7; $i++) {
            $days[] = $this->day(sprintf('2026-11-%02d', $i), [['in', sprintf('2026-11-%02d 10:30', $i)], ['out', sprintf('2026-11-%02d 19:30', $i)]]);
        }
        // 2 big lates -> 1 day.
        $days[] = $this->day('2026-11-08', [['in', '2026-11-08 12:30']]);
        $days[] = $this->day('2026-11-09', [['in', '2026-11-09 13:00']]);
        $days[] = $this->day('2026-11-10', []); // absent
        $days[] = $this->day('2026-11-11', [], ['holiday' => 'H']);
        $days[] = $this->day('2026-11-13', [['in', '2026-11-13 11:00'], ['out', '2026-11-13 21:45']], ['is_weekly_off' => true]);
        $days[] = $this->day('2026-11-20', [], ['is_weekly_off' => true]);
        $days[] = $this->day('2026-11-21', [], ['override_status' => 'half_day']);

        $s = $this->rules->summarizeMonth($days, 300);

        $this->assertSame(7, $s['small_lates']);
        $this->assertSame(2, $s['big_lates']);
        $this->assertSame(3.0, $s['late_deduction_days']);
        $this->assertSame(1, $s['absent_days']);
        $this->assertSame(3, $s['half_days']);
        $this->assertSame(1, $s['manual_half_days']);
        $this->assertSame(1, $s['holidays']);
        $this->assertSame(2, $s['weekly_offs']);
        $this->assertSame(1, $s['off_day_duties']);
        $this->assertSame(300.0, $s['off_day_duty_pay']);
        $this->assertSame(7 * 30, $s['overtime_normal_min']);
        $this->assertSame(45, $s['overtime_off_day_min']);
        $this->assertSame(8, $s['overtime_days']);
        // Paid: 10 attended + 1 holiday + 2 off days = 13; minus 3 late days, minus 0.5 manual half day.
        $this->assertSame(9.5, $s['payable_days']);
    }
}
