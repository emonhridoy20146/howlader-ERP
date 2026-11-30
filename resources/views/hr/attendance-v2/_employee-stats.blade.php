{{-- HR attendance v2: overtime and off-day duty on the employee profile. --}}
@php
    $v2Service = app(\App\Services\Hr\AttendanceDayService::class);
    $v2Stats = $v2Service->overtimeStats($employee->loadMissing('locations'));
    $v2Month = $v2Service->monthSummary($employee, now()->setTimezone(config('hr_attendance.timezone'))->format('Y-m'));
    $hm = fn (int $m) => intdiv($m, 60).'h '.str_pad((string) ($m % 60), 2, '0', STR_PAD_LEFT).'m';
@endphp
<section class="rounded-2xl bg-white p-5 shadow-sm ring-1 ring-slate-200" id="attendance-v2-stats">
    <h3 class="text-lg font-semibold text-slate-900">Attendance this month</h3>
    <div class="mt-3 grid gap-3 sm:grid-cols-4 lg:grid-cols-8 text-sm">
        @foreach ([
            'Present' => $v2Month['present_days'], 'Absent' => $v2Month['absent_days'], 'Half days' => $v2Month['half_days'],
            'Small lates' => $v2Month['small_lates'], 'Big lates' => $v2Month['big_lates'], 'Late deduction (days)' => $v2Month['late_deduction_days'],
            'Holidays' => $v2Month['holidays'], 'Off-day duties' => $v2Month['off_day_duties'],
        ] as $label => $value)
            <div class="rounded-lg bg-slate-50 p-3"><p class="text-xs text-slate-500">{{ $label }}</p><p class="mt-1 font-semibold tabular-nums">{{ $value }}</p></div>
        @endforeach
    </div>
    <p class="mt-2 text-xs text-slate-500">Off-day duty rate {{ number_format($v2Month['off_day_duty_rate'], 2) }} · this month {{ number_format($v2Month['off_day_duty_pay'], 2) }}. Overtime is paid manually.</p>

    <h3 class="mt-5 text-lg font-semibold text-slate-900">Overtime (this month and last 6 months)</h3>
    <div class="mt-3 overflow-x-auto">
        <table class="min-w-full text-sm">
            <thead class="text-left text-[11px] font-semibold uppercase tracking-wide text-slate-600">
                <tr><th class="py-2 pr-4">Month</th><th class="py-2 pr-4">OT days</th><th class="py-2 pr-4">Normal OT</th><th class="py-2 pr-4">Off-day OT</th><th class="py-2 pr-4">Total</th><th class="py-2 pr-4">Off-day duties</th></tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                @foreach ($v2Stats['months'] as $row)
                    <tr>
                        <td class="py-2 pr-4">{{ \Carbon\Carbon::parse($row['month'].'-01')->format('M Y') }}</td>
                        <td class="py-2 pr-4 tabular-nums">{{ $row['overtime_days'] }}</td>
                        <td class="py-2 pr-4 tabular-nums">{{ $hm($row['overtime_normal_min']) }}</td>
                        <td class="py-2 pr-4 tabular-nums">{{ $hm($row['overtime_off_day_min']) }}</td>
                        <td class="py-2 pr-4 tabular-nums font-semibold">{{ $hm($row['overtime_total_min']) }}</td>
                        <td class="py-2 pr-4 tabular-nums">{{ $row['off_day_duties'] }}</td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot class="font-semibold">
                <tr><td class="py-2 pr-4">Monthly average</td><td></td><td></td><td></td><td class="py-2 pr-4 tabular-nums" data-ot-average>{{ $hm($v2Stats['average_overtime_min']) }}</td><td class="py-2 pr-4 tabular-nums">{{ $v2Stats['off_day_duties'] }}</td></tr>
            </tfoot>
        </table>
    </div>
</section>
