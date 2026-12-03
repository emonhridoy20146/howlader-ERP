@extends('layouts.app')

@section('title', 'Attendance day')
@section('page-title', 'HR · Attendance day')

@section('content')
@php
    $tz = config('hr_attendance.timezone');
    $hm = fn ($v) => $v ? \Carbon\Carbon::parse($v)->setTimezone($tz)->format('H:i') : '';
    $card = 'rounded-2xl bg-white p-5 shadow-sm ring-1 ring-slate-200';
@endphp
<div class="space-y-5">
    @if (session('status'))<div class="rounded-lg bg-emerald-50 p-3 text-sm text-emerald-700">{{ session('status') }}</div>@endif
    @if ($errors->any())<div class="rounded-lg bg-rose-50 p-3 text-sm text-rose-700">{{ $errors->first() }}</div>@endif

    <section class="{{ $card }}">
        <p class="text-xs uppercase tracking-[0.2em] text-slate-500">{{ $employee->employee_code }}</p>
        <h2 class="mt-1 text-2xl font-semibold text-slate-900">{{ $employee->fullName() }} · {{ \Carbon\Carbon::parse($date)->format('D d M Y') }}</h2>
        <div class="mt-4 grid gap-3 text-sm sm:grid-cols-4 lg:grid-cols-8">
            @foreach ([
                'Status' => str_replace('_', ' ', $day['status']), 'Day' => str_replace('_', ' ', $day['day_kind']),
                'Shift' => substr((string) $day['shift_start'], 0, 5).'–'.substr((string) $day['shift_end'], 0, 5),
                'In / out' => ($hm($day['first_in']) ?: '—').' – '.($hm($day['last_out']) ?: '—'),
                'Late' => $day['late_min'].' min ('.$day['late_kind'].')', 'Overtime' => $day['overtime_min'].' min',
                'Off-day duty' => $day['off_day_duty'] ? 'yes' : 'no', 'Plan' => $day['plan_choice'] ?? '—',
            ] as $label => $value)
                <div class="rounded-lg bg-slate-50 p-3"><p class="text-xs text-slate-500">{{ $label }}</p><p class="mt-1 font-semibold capitalize">{{ $value }}</p></div>
            @endforeach
        </div>
        @if ($locked)<p class="mt-3 text-sm text-slate-500">This month's salary sheet is finalized: the day is locked.</p>@endif
        <div class="mt-4 flex flex-wrap gap-2">
            <a href="{{ route('hr.attendance.v2.month', ['month' => substr($date, 0, 7), 'employee_id' => $employee->id]) }}" class="inline-flex rounded-lg border border-slate-300 px-3 py-1.5 text-sm">Monthly board</a>
            <a href="{{ route('hr.attendance.index', ['date' => $date]) }}" class="inline-flex rounded-lg border border-slate-300 px-3 py-1.5 text-sm">Daily entry</a>
        </div>
        @if ($day['corrected_at'])<p class="mt-3 text-sm text-indigo-700">Manually corrected by {{ $day['corrected_by_name'] ?? '—' }} — manual values win over later app/field punches. Reason: {{ $day['correction_reason'] }}</p>@endif
    </section>

    @if ($canCorrect && ! $locked)
        <section class="{{ $card }}">
            <h3 class="text-lg font-semibold text-slate-900">Correct</h3>
            <p class="mt-1 text-sm text-slate-600">Blank times use the punches. "Auto" lets the rules decide the status. The reason is kept in the history.</p>
            <form method="post" action="{{ route('hr.attendance.v2.day.correct', [$employee, $date]) }}" class="mt-3 grid gap-3 md:grid-cols-5">
                @csrf @method('PUT')
                <div><label class="text-xs font-semibold uppercase text-slate-500">First in</label><input type="time" name="first_in" value="{{ $hm($day['override_first_in']) }}" class="mt-1 w-full rounded-lg border border-slate-300 px-2 py-1.5 text-sm"></div>
                <div><label class="text-xs font-semibold uppercase text-slate-500">Last out</label><input type="time" name="last_out" value="{{ $hm($day['override_last_out']) }}" class="mt-1 w-full rounded-lg border border-slate-300 px-2 py-1.5 text-sm"></div>
                <div>
                    <label class="text-xs font-semibold uppercase text-slate-500">Status</label>
                    <select name="status" class="mt-1 w-full rounded-lg border border-slate-300 px-2 py-1.5 text-sm">
                        <option value="auto">Auto</option>
                        @foreach ($statuses as $s)<option value="{{ $s }}" @selected($day['override_status'] === $s)>{{ str_replace('_', ' ', $s) }}</option>@endforeach
                    </select>
                </div>
                <div class="md:col-span-2"><label class="text-xs font-semibold uppercase text-slate-500">Reason</label><input type="text" name="reason" required minlength="3" maxlength="500" class="mt-1 w-full rounded-lg border border-slate-300 px-2 py-1.5 text-sm"></div>
                <div class="md:col-span-5"><button class="rounded-lg bg-slate-900 px-4 py-2 text-sm text-white">Save correction</button></div>
            </form>
            @if ($day['status'] !== 'absent')
                <form method="post" action="{{ route('hr.attendance.v2.day.correct', [$employee, $date]) }}" class="mt-4 flex flex-wrap items-end gap-2 border-t border-slate-100 pt-4">
                    @csrf @method('PUT')
                    <input type="hidden" name="status" value="absent">
                    <div class="grow"><label class="text-xs font-semibold uppercase text-slate-500">Reason for marking absent</label><input type="text" name="reason" required minlength="3" maxlength="500" class="mt-1 w-full rounded-lg border border-slate-300 px-2 py-1.5 text-sm"></div>
                    <button class="rounded-lg bg-rose-600 px-4 py-2 text-sm text-white">Mark absent</button>
                </form>
            @endif
        </section>
    @endif

    <section class="{{ $card }}">
        <h3 class="text-lg font-semibold text-slate-900">Punches</h3>
        <table class="mt-3 min-w-full text-sm">
            <tbody class="divide-y divide-slate-100">
                @forelse ($events as $e)
                    <tr>
                        <td class="py-2 pr-3 tabular-nums">{{ $e->occurred_at->setTimezone($tz)->format('d M H:i') }}</td>
                        <td class="py-2 pr-3 uppercase">{{ str_replace('_', ' ', $e->type) }}</td>
                        <td class="py-2 pr-3">{{ $e->source }}</td>
                        <td class="py-2 pr-3 text-slate-500">{{ $e->device }} {{ $e->lat !== null ? '· '.$e->lat.', '.$e->lng : '' }}</td>
                        <td class="py-2 pr-3 text-slate-500">{{ $e->createdByUser?->name }}</td>
                    </tr>
                @empty
                    <tr><td class="py-3 text-slate-500">No punches.</td></tr>
                @endforelse
            </tbody>
        </table>
    </section>

    <section class="{{ $card }}">
        <h3 class="text-lg font-semibold text-slate-900">Correction history</h3>
        <table class="mt-3 min-w-full text-sm">
            <tbody class="divide-y divide-slate-100">
                @forelse ($history as $h)
                    <tr>
                        <td class="py-2 pr-3 tabular-nums">{{ $h->created_at?->format('d M Y H:i') }}</td>
                        <td class="py-2 pr-3">{{ $h->corrected_by_name ?? '—' }} <span class="text-xs text-slate-400">({{ $h->channel }})</span></td>
                        <td class="py-2 pr-3">{{ str_replace('_', ' ', $h->before['status'] ?? '') }} → {{ str_replace('_', ' ', $h->after['status'] ?? '') }}
                            <div class="text-xs text-slate-500">In/out: {{ $hm($h->before['first_in'] ?? null) ?: '—' }}–{{ $hm($h->before['last_out'] ?? null) ?: '—' }} → {{ $hm($h->after['first_in'] ?? null) ?: '—' }}–{{ $hm($h->after['last_out'] ?? null) ?: '—' }}</div></td>
                        <td class="py-2 pr-3">{{ $h->reason }}</td>
                    </tr>
                @empty
                    <tr><td class="py-3 text-slate-500">No corrections.</td></tr>
                @endforelse
            </tbody>
        </table>
    </section>
</div>
@endsection
