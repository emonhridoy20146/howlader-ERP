<?php

namespace Tests\Support;

use App\Models\AttendanceEvent;
use App\Models\Employee;
use App\Models\EmployeeSalaryStructure;
use App\Models\HrHoliday;
use App\Models\HrShift;
use App\Models\HrWeeklyOff;
use App\Models\LedgerAccount;
use App\Models\Location;
use App\Models\Wallet;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;

/**
 * November 2026 (30 days, Fridays 6/13/20/27 off, 16 Nov an all-branch holiday), clock on 5 Dec 2026.
 *
 * - $this->emp (gross 18 000, per day 600): absent 2 and 3 Nov, big late 4 Nov (half day), small lates on
 *   5, 9, 10, 11 Nov (4 → 1 day), off-day duty Fri 13 Nov.
 * - $this->joiner (gross 9 000, per day 300): joins 16 Nov, present every working day after.
 */
trait SeedsPayrollScenario
{
    protected Location $branch;

    protected Employee $emp;

    protected Employee $joiner;

    protected Wallet $wallet;

    protected function seedPayrollScenario(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-05 13:00', 'Asia/Dhaka'));
        config(['hr_attendance.v2_enabled' => true, 'payroll_v2.enabled' => true]);

        $this->branch = Location::create(['code' => 'PB1', 'name' => 'Payroll Branch', 'type' => 'branch', 'is_active' => true]);
        HrShift::create(['location_id' => $this->branch->id, 'start_time' => '10:00', 'end_time' => '19:00', 'grace_minutes' => 15]);
        HrWeeklyOff::create(['location_id' => $this->branch->id, 'weekdays' => ['fri']]);
        HrHoliday::create(['holiday_date' => '2026-11-16', 'name' => 'Test holiday', 'location_ids' => null]);

        $this->emp = Employee::create(['employee_code' => 'EMP-P1', 'first_name' => 'Rahim', 'joining_date' => '2025-01-01',
            'employment_status' => 'active', 'is_active' => true]);
        $this->emp->locations()->sync([$this->branch->id]);
        EmployeeSalaryStructure::create(['employee_id' => $this->emp->id, 'basic_salary' => 10000, 'house_rent_allowance' => 5000,
            'medical_allowance' => 1000, 'transport_allowance' => 1000, 'mobile_allowance' => 500, 'other_allowance' => 500]);

        $this->joiner = Employee::create(['employee_code' => 'EMP-P2', 'first_name' => 'Karim', 'joining_date' => '2026-11-16',
            'employment_status' => 'active', 'is_active' => true]);
        $this->joiner->locations()->sync([$this->branch->id]);
        EmployeeSalaryStructure::create(['employee_id' => $this->joiner->id, 'basic_salary' => 9000]);

        $special = [
            '2026-11-02' => null, '2026-11-03' => null, '2026-11-16' => null,
            '2026-11-04' => '12:30', '2026-11-05' => '10:30', '2026-11-09' => '10:30', '2026-11-10' => '10:30', '2026-11-11' => '10:30',
        ];
        foreach (CarbonPeriod::create('2026-11-01', '2026-11-30') as $d) {
            $date = $d->toDateString();
            $friday = $d->dayOfWeek === 5;
            if ($friday && $date !== '2026-11-13') {
                continue;
            }
            if (! $friday) {
                $in = array_key_exists($date, $special) ? $special[$date] : '10:00';
                if ($in !== null) {
                    $this->punch($this->emp, $date, $in, '19:00');
                }
                if ($date > '2026-11-16') {
                    $this->punch($this->joiner, $date, '10:00', '19:00');
                }
            } else {
                $this->punch($this->emp, $date, '11:00', '18:00');
            }
        }

        $cash = LedgerAccount::create(['code' => '1010-CASH-PAYROLL', 'name' => 'Cash payroll', 'type' => 'asset', 'is_system' => false, 'is_active' => true]);
        $this->wallet = Wallet::create(['ledger_account_id' => $cash->id, 'code' => 'W-CASH', 'name' => 'Cash box', 'kind' => 'cash', 'is_active' => true]);
    }

    protected function punch(Employee $e, string $date, string $in, string $out): void
    {
        foreach (['in' => $in, 'out' => $out] as $type => $time) {
            AttendanceEvent::create(['client_id' => "t-{$e->id}-{$date}-{$type}", 'employee_id' => $e->id, 'type' => $type,
                'occurred_at' => "{$date} {$time}:00", 'source' => 'app']);
        }
    }
}
