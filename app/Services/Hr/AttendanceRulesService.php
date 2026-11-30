<?php

namespace App\Services\Hr;

use App\Models\AttendanceDay;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Pure HR attendance rules (owner rules 2026-11-30). No database access: callers pass the day's
 * context (shift, weekly off, holiday, punches, manual override) and get the computed day back.
 * All wall-clock times are Asia/Dhaka (config hr_attendance.timezone).
 *
 * Day rules:
 * - Holiday (all or the employee's branch) = paid holiday.
 * - Weekly off: first check-in before 16:00 = off-day duty (half duty pay); overtime counts after 21:00.
 * - Working day: no check-in = absent (pending while the day is not over).
 *   Late from shift start: ≤ grace (15) = not late; > grace and < 120 min = small; ≥ 120 min = big (half duty).
 *   Overtime = minutes after shift end.
 * - Punches before day_starts_at (04:00) belong to the previous day, so an out after midnight closes yesterday.
 *
 * Month rules: late deduction days = floor(small lates / 3) + 0.5 × big lates.
 */
class AttendanceRulesService
{
    public function timezone(): string
    {
        return (string) config('hr_attendance.timezone', 'Asia/Dhaka');
    }

    /** Start and end (exclusive) of the punch window that belongs to $date. */
    public function dayWindow(string $date): array
    {
        $startsAt = (string) config('hr_attendance.day_starts_at', '04:00');
        $start = CarbonImmutable::parse($date.' '.$startsAt, $this->timezone());

        return [$start, $start->addDay()];
    }

    /** The attendance date (Y-m-d) a punch at $at belongs to. */
    public function dateForPunch(CarbonInterface $at): string
    {
        $local = CarbonImmutable::instance($at)->setTimezone($this->timezone());
        [$start] = $this->dayWindow($local->toDateString());

        return $local->lt($start) ? $local->subDay()->toDateString() : $local->toDateString();
    }

    /**
     * @param  array{
     *     date: string,
     *     today: string,
     *     employed: bool,
     *     shift_start: string,
     *     shift_end: string,
     *     grace_minutes: int,
     *     is_weekly_off: bool,
     *     holiday: ?string,
     *     plan_choice?: ?string,
     *     events: list<array{type: string, at: CarbonInterface, source: string}>,
     *     override_first_in?: ?CarbonInterface,
     *     override_last_out?: ?CarbonInterface,
     *     override_status?: ?string,
     * }  $ctx
     * @return array<string, mixed>
     */
    public function computeDay(array $ctx): array
    {
        $tz = $this->timezone();
        $date = $ctx['date'];
        $dayKind = $ctx['holiday'] !== null ? 'holiday' : ($ctx['is_weekly_off'] ? 'weekly_off' : 'working');

        [$winStart, $winEnd] = $this->dayWindow($date);
        $ins = [];
        $outs = [];
        $sources = [];
        foreach ($ctx['events'] as $e) {
            $at = CarbonImmutable::instance($e['at'])->setTimezone($tz);
            if ($at->lt($winStart) || $at->gte($winEnd)) {
                continue;
            }
            $sources[$e['source']] = true;
            if ($e['type'] === 'in') {
                $ins[] = $at;
            } elseif ($e['type'] === 'out') {
                $outs[] = $at;
            }
        }

        $firstIn = $ins === [] ? null : min($ins);
        $lastOut = null;
        foreach ($outs as $o) {
            if (($firstIn === null || $o->gt($firstIn)) && ($lastOut === null || $o->gt($lastOut))) {
                $lastOut = $o;
            }
        }

        $source = match (true) {
            $sources === [] => 'none',
            count($sources) > 1 => 'mixed',
            default => (string) array_key_first($sources),
        };

        $overrideStatus = $ctx['override_status'] ?? null;
        if (! empty($ctx['override_first_in'])) {
            $firstIn = CarbonImmutable::instance($ctx['override_first_in'])->setTimezone($tz);
            $source = 'correction';
        }
        if (! empty($ctx['override_last_out'])) {
            $lastOut = CarbonImmutable::instance($ctx['override_last_out'])->setTimezone($tz);
            $source = 'correction';
        }
        if ($overrideStatus !== null) {
            $source = 'correction';
        }

        [$shiftStart, $shiftEnd] = $this->shiftBounds($date, $ctx['shift_start'], $ctx['shift_end']);

        $day = [
            'attendance_date' => $date,
            'status' => AttendanceDay::STATUS_ABSENT,
            'day_kind' => $dayKind,
            'shift_start' => $this->hms($ctx['shift_start']),
            'shift_end' => $this->hms($ctx['shift_end']),
            'first_in' => $firstIn,
            'last_out' => $lastOut,
            'late_min' => 0,
            'late_kind' => 'none',
            'half_day' => false,
            'off_day_duty' => false,
            'overtime_min' => 0,
            'plan_choice' => $ctx['plan_choice'] ?? null,
            'source' => $source,
        ];

        if (! $ctx['employed']) {
            $day['status'] = AttendanceDay::STATUS_NOT_EMPLOYED;

            return $day;
        }

        // A forced status from a manual correction wins over the computed one.
        if ($overrideStatus === AttendanceDay::STATUS_ABSENT) {
            return ['status' => AttendanceDay::STATUS_ABSENT] + $day;
        }
        if ($overrideStatus === AttendanceDay::STATUS_HOLIDAY) {
            return ['status' => AttendanceDay::STATUS_HOLIDAY] + $day;
        }
        if ($overrideStatus === AttendanceDay::STATUS_WEEKLY_OFF) {
            return ['status' => AttendanceDay::STATUS_WEEKLY_OFF] + $day;
        }

        $isFuture = $date > $ctx['today'];
        $isToday = $date === $ctx['today'];

        if ($dayKind === 'holiday' && $overrideStatus === null) {
            $day['status'] = AttendanceDay::STATUS_HOLIDAY;

            return $day;
        }

        if ($dayKind === 'weekly_off' && $overrideStatus === null) {
            $day['status'] = AttendanceDay::STATUS_WEEKLY_OFF;
            if ($firstIn !== null) {
                $dutyBefore = CarbonImmutable::parse($date.' '.config('hr_attendance.off_day_duty_before', '16:00'), $tz);
                if ($firstIn->lt($dutyBefore)) {
                    $day['status'] = AttendanceDay::STATUS_OFF_DAY_DUTY;
                    $day['off_day_duty'] = true;
                }
            }
            if ($lastOut !== null) {
                $otAfter = CarbonImmutable::parse($date.' '.config('hr_attendance.off_day_overtime_after', '21:00'), $tz);
                $day['overtime_min'] = $this->minutesAfter($otAfter, $lastOut);
            }

            return $day;
        }

        // Working day (or a non-working day forced to present / half_day by a correction).
        if ($firstIn === null) {
            if ($overrideStatus === AttendanceDay::STATUS_PRESENT) {
                $day['status'] = AttendanceDay::STATUS_PRESENT;
            } elseif ($overrideStatus === AttendanceDay::STATUS_HALF_DAY) {
                $day['status'] = AttendanceDay::STATUS_HALF_DAY;
                $day['half_day'] = true;
            } else {
                $day['status'] = ($isFuture || $isToday) ? AttendanceDay::STATUS_PENDING : AttendanceDay::STATUS_ABSENT;
            }

            return $day;
        }

        $lateMin = $this->minutesAfter($shiftStart, $firstIn);
        $grace = max(0, (int) $ctx['grace_minutes']);
        $big = (int) config('hr_attendance.big_late_minutes', 120);
        $lateKind = match (true) {
            $lateMin <= $grace => 'none',
            $lateMin >= $big => 'big',
            default => 'small',
        };

        $day['late_min'] = $lateMin;
        $day['late_kind'] = $lateKind;
        $day['status'] = AttendanceDay::STATUS_PRESENT;
        if ($lateKind === 'big') {
            $day['status'] = AttendanceDay::STATUS_HALF_DAY;
            $day['half_day'] = true;
        }
        if ($overrideStatus === AttendanceDay::STATUS_HALF_DAY) {
            // A manual half day replaces the late penalty for that day (never counted twice).
            $day['status'] = AttendanceDay::STATUS_HALF_DAY;
            $day['half_day'] = true;
            $day['late_kind'] = 'none';
        } elseif ($overrideStatus === AttendanceDay::STATUS_PRESENT) {
            // A manual "present" waives the late penalty for that day (late_min stays for information).
            $day['status'] = AttendanceDay::STATUS_PRESENT;
            $day['half_day'] = false;
            $day['late_kind'] = 'none';
        }

        if ($lastOut !== null) {
            $day['overtime_min'] = $this->minutesAfter($shiftEnd, $lastOut);
        }

        return $day;
    }

    /**
     * @param  iterable<array<string, mixed>>  $days  computed days of one employee in one month
     * @return array<string, int|float>
     */
    public function summarizeMonth(iterable $days, float $offDayDutyRate): array
    {
        $s = [
            'days' => 0, 'present_days' => 0, 'absent_days' => 0, 'half_days' => 0, 'manual_half_days' => 0,
            'holidays' => 0, 'weekly_offs' => 0, 'off_day_duties' => 0, 'pending_days' => 0,
            'small_lates' => 0, 'big_lates' => 0, 'late_deduction_days' => 0.0,
            'overtime_normal_min' => 0, 'overtime_off_day_min' => 0, 'overtime_days' => 0,
            'payable_days' => 0.0, 'off_day_duty_rate' => round($offDayDutyRate, 2), 'off_day_duty_pay' => 0.0,
        ];

        $paid = 0.0;
        foreach ($days as $d) {
            $status = (string) $d['status'];
            if ($status === AttendanceDay::STATUS_NOT_EMPLOYED) {
                continue;
            }
            $s['days']++;
            switch ($status) {
                case AttendanceDay::STATUS_PRESENT:
                    $s['present_days']++;
                    $paid += 1;
                    break;
                case AttendanceDay::STATUS_HALF_DAY:
                    $s['present_days']++;
                    $s['half_days']++;
                    $paid += 1;
                    if (($d['late_kind'] ?? 'none') !== 'big') {
                        $s['manual_half_days']++;
                    }
                    break;
                case AttendanceDay::STATUS_ABSENT:
                    $s['absent_days']++;
                    break;
                case AttendanceDay::STATUS_HOLIDAY:
                    $s['holidays']++;
                    $paid += 1;
                    break;
                case AttendanceDay::STATUS_WEEKLY_OFF:
                    $s['weekly_offs']++;
                    $paid += 1;
                    break;
                case AttendanceDay::STATUS_OFF_DAY_DUTY:
                    $s['weekly_offs']++;
                    $s['off_day_duties']++;
                    $paid += 1;
                    break;
                case AttendanceDay::STATUS_PENDING:
                    $s['pending_days']++;
                    break;
            }

            $kind = $d['late_kind'] ?? 'none';
            if ($kind === 'small') {
                $s['small_lates']++;
            } elseif ($kind === 'big') {
                $s['big_lates']++;
            }

            $ot = (int) ($d['overtime_min'] ?? 0);
            if ($ot > 0) {
                $s['overtime_days']++;
                if (in_array($status, [AttendanceDay::STATUS_WEEKLY_OFF, AttendanceDay::STATUS_OFF_DAY_DUTY], true)) {
                    $s['overtime_off_day_min'] += $ot;
                } else {
                    $s['overtime_normal_min'] += $ot;
                }
            }
        }

        $per = max(1, (int) config('hr_attendance.small_lates_per_absent', 3));
        $s['late_deduction_days'] = (float) (intdiv($s['small_lates'], $per) + 0.5 * $s['big_lates']);
        $s['payable_days'] = max(0.0, $paid - $s['late_deduction_days'] - 0.5 * $s['manual_half_days']);
        $s['off_day_duty_pay'] = round($s['off_day_duties'] * $offDayDutyRate, 2);

        return $s;
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    public function shiftBounds(string $date, string $start, string $end): array
    {
        $tz = $this->timezone();
        $s = CarbonImmutable::parse($date.' '.$this->hms($start), $tz);
        $e = CarbonImmutable::parse($date.' '.$this->hms($end), $tz);
        if ($e->lte($s)) {
            $e = $e->addDay();
        }

        return [$s, $e];
    }

    private function minutesAfter(CarbonImmutable $from, CarbonImmutable $to): int
    {
        if ($to->lte($from)) {
            return 0;
        }

        return intdiv($to->getTimestamp() - $from->getTimestamp(), 60);
    }

    private function hms(string $time): string
    {
        $time = trim($time);

        return strlen($time) === 5 ? $time.':00' : substr($time, 0, 8);
    }
}
