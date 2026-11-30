{{-- HR attendance v2 computed cells for one grid row. --}}
@php
    $fmt = fn ($v) => $v ? \Carbon\Carbon::parse($v)->setTimezone(config('hr_attendance.timezone'))->format('H:i') : '—';
    $labels = ['present' => 'Present', 'absent' => 'Absent', 'half_day' => 'Half day', 'holiday' => 'Holiday', 'weekly_off' => 'Weekly off', 'off_day_duty' => 'Off-day duty', 'pending' => 'Pending', 'not_employed' => '—'];
@endphp
@if ($v2Day)
    <td class="px-4 py-3" data-v2-status="{{ $v2Day['status'] }}">
        <span class="rounded-full bg-slate-100 px-2 py-0.5 text-xs font-semibold text-slate-700">{{ $labels[$v2Day['status']] ?? $v2Day['status'] }}</span>
        @if ($v2Day['locked_at'])<span class="ml-1 text-[11px] text-slate-400">locked</span>@endif
        @if ($v2Day['corrected_at'])<span class="ml-1 text-[11px] text-amber-600">corrected</span>@endif
    </td>
    <td class="px-4 py-3 tabular-nums text-sm">{{ $fmt($v2Day['first_in']) }} – {{ $fmt($v2Day['last_out']) }}</td>
    <td class="px-4 py-3 text-sm">
        @if ($v2Day['late_kind'] !== 'none')
            <span class="{{ $v2Day['late_kind'] === 'big' ? 'text-rose-700' : 'text-amber-700' }}">{{ $v2Day['late_min'] }} min ({{ $v2Day['late_kind'] }})</span>
        @else
            —
        @endif
    </td>
    <td class="px-4 py-3 tabular-nums text-sm">{{ $v2Day['overtime_min'] > 0 ? $v2Day['overtime_min'].' min' : '—' }}</td>
    <td class="px-4 py-3 text-sm"><a href="{{ route('hr.attendance.v2.day', [$employee, $date]) }}" class="text-sky-700 hover:underline">Details</a></td>
@else
    <td class="px-4 py-3" colspan="5">—</td>
@endif
