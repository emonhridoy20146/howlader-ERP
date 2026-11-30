@extends('layouts.app')

@section('title', 'Attendance rules')
@section('page-title', 'HR · Shifts, weekly offs & holidays')

@section('content')
@php
    $input = 'rounded-lg border border-slate-300 px-2 py-1.5 text-sm';
    $card = 'rounded-2xl bg-white p-5 shadow-sm ring-1 ring-slate-200';
@endphp
<div class="space-y-5">
    @if (session('status'))<div class="rounded-lg bg-emerald-50 p-3 text-sm text-emerald-700">{{ session('status') }}</div>@endif
    @if ($errors->any())<div class="rounded-lg bg-rose-50 p-3 text-sm text-rose-700">{{ $errors->first() }}</div>@endif

    <div class="flex flex-wrap gap-2">
        <a href="{{ route('hr.attendance.index') }}" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm">Back to attendance</a>
    </div>

    <section class="{{ $card }}">
        <h2 class="text-lg font-semibold text-slate-900">Branch defaults</h2>
        <p class="mt-1 text-sm text-slate-600">Shift and weekly off for everyone in the branch. Without a branch shift: {{ $defaults['start'] }}–{{ $defaults['end'] }}, grace {{ $defaults['grace'] }} min. An employee's own schedule (profile check-in/out times) is used before the branch shift.</p>
        <div class="mt-4 overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="text-left text-[11px] font-semibold uppercase tracking-wide text-slate-600">
                    <tr><th class="py-2 pr-3">Branch</th><th class="py-2 pr-3">Shift start</th><th class="py-2 pr-3">Shift end</th><th class="py-2 pr-3">Grace</th><th class="py-2 pr-3">Weekly off</th><th></th></tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach ($branches as $branch)
                        @php $s = $branchShifts->get($branch->id); $o = $branchOffs->get($branch->id); $offDays = $o?->weekdayNames() ?? []; @endphp
                        <tr>
                            <td class="py-2 pr-3 font-medium">
                                {{ $branch->name }}
                                <form method="post" id="branch-rules-{{ $branch->id }}" action="{{ route('hr.attendance.v2.settings.branch', $branch) }}">@csrf @method('PUT')</form>
                            </td>
                            @php $f = 'branch-rules-'.$branch->id; @endphp
                            <td class="py-2 pr-3"><input form="{{ $f }}" type="time" name="start_time" value="{{ $s?->startHm() }}" class="{{ $input }}" @disabled(! $canManage)></td>
                            <td class="py-2 pr-3"><input form="{{ $f }}" type="time" name="end_time" value="{{ $s?->endHm() }}" class="{{ $input }}" @disabled(! $canManage)></td>
                            <td class="py-2 pr-3"><input form="{{ $f }}" type="number" min="0" max="240" name="grace_minutes" value="{{ $s?->grace_minutes ?? $defaults['grace'] }}" class="{{ $input }} w-20" @disabled(! $canManage)></td>
                            <td class="py-2 pr-3 whitespace-nowrap">
                                @foreach ($weekdays as $wd)
                                    <label class="mr-2 inline-flex items-center gap-1 text-xs uppercase"><input form="{{ $f }}" type="checkbox" name="weekdays[]" value="{{ $wd }}" @checked(in_array($wd, $offDays, true)) @disabled(! $canManage)>{{ $wd }}</label>
                                @endforeach
                            </td>
                            <td class="py-2 pr-3">@if ($canManage)<button form="{{ $f }}" class="rounded-lg bg-slate-900 px-3 py-1.5 text-xs text-white">Save</button>@endif</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    <section class="{{ $card }}">
        <h2 class="text-lg font-semibold text-slate-900">Employee overrides</h2>
        <p class="mt-1 text-sm text-slate-600">Leave shift times blank to use the branch rules. Off-day duty rate default: {{ number_format($defaults['rate'], 2) }}.</p>
        @if ($canManage)
            <form method="post" action="{{ route('hr.attendance.v2.settings.employee') }}" class="mt-4 grid gap-3 md:grid-cols-6">
                @csrf @method('PUT')
                <div class="md:col-span-2">
                    <label class="text-xs font-semibold uppercase text-slate-500">Employee</label>
                    <select name="employee_id" class="mt-1 w-full {{ $input }}" required>
                        @foreach ($employees as $e)<option value="{{ $e->id }}">{{ $e->displayLabel() }}</option>@endforeach
                    </select>
                </div>
                <div><label class="text-xs font-semibold uppercase text-slate-500">Start</label><input type="time" name="start_time" class="mt-1 w-full {{ $input }}"></div>
                <div><label class="text-xs font-semibold uppercase text-slate-500">End</label><input type="time" name="end_time" class="mt-1 w-full {{ $input }}"></div>
                <div><label class="text-xs font-semibold uppercase text-slate-500">Grace</label><input type="number" name="grace_minutes" min="0" max="240" class="mt-1 w-full {{ $input }}"></div>
                <div><label class="text-xs font-semibold uppercase text-slate-500">Duty rate</label><input type="number" step="0.01" min="0" name="off_day_duty_rate" class="mt-1 w-full {{ $input }}"></div>
                <div class="md:col-span-5">
                    <label class="text-xs font-semibold uppercase text-slate-500">Weekly off</label>
                    <div class="mt-1 flex flex-wrap items-center gap-2 text-xs uppercase">
                        <label><input type="radio" name="weekly_off_mode" value="inherit" checked> branch</label>
                        <label><input type="radio" name="weekly_off_mode" value="custom"> custom:</label>
                        @foreach ($weekdays as $wd)<label class="inline-flex items-center gap-1"><input type="checkbox" name="weekdays[]" value="{{ $wd }}">{{ $wd }}</label>@endforeach
                    </div>
                </div>
                <div class="flex items-end"><button class="w-full rounded-lg bg-slate-900 px-4 py-2 text-sm text-white">Save override</button></div>
            </form>
        @endif
        <div class="mt-4 overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="text-left text-[11px] font-semibold uppercase tracking-wide text-slate-600">
                    <tr><th class="py-2 pr-3">Employee</th><th class="py-2 pr-3">Shift</th><th class="py-2 pr-3">Weekly off</th><th class="py-2 pr-3">Off-day duty rate</th></tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach ($employees as $e)
                        @php $es = $employeeShifts->get($e->id); $eo = $employeeOffs->get($e->id); $er = $rules->get($e->id); @endphp
                        @continue(! $es && ! $eo && (! $er || $er->off_day_duty_rate === null))
                        <tr>
                            <td class="py-2 pr-3">{{ $e->displayLabel() }}</td>
                            <td class="py-2 pr-3 tabular-nums">{{ $es ? $es->startHm().'–'.$es->endHm().' (grace '.$es->grace_minutes.')' : 'branch' }}</td>
                            <td class="py-2 pr-3 uppercase">{{ $eo ? (implode(', ', $eo->weekdayNames()) ?: 'none') : 'branch' }}</td>
                            <td class="py-2 pr-3 tabular-nums">{{ $er && $er->off_day_duty_rate !== null ? number_format((float) $er->off_day_duty_rate, 2) : 'default' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    <section class="{{ $card }}">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="text-lg font-semibold text-slate-900">Holidays {{ $year }} (paid)</h2>
            <form method="get" class="flex gap-2"><input type="number" name="year" value="{{ $year }}" class="{{ $input }} w-24"><button class="rounded-lg border border-slate-300 px-3 py-1.5 text-sm">Show</button></form>
        </div>
        @if ($canManage)
            <form method="post" action="{{ route('hr.attendance.v2.settings.holidays.store') }}" class="mt-4 grid gap-3 md:grid-cols-6">
                @csrf
                <div><label class="text-xs font-semibold uppercase text-slate-500">Date</label><input type="date" name="holiday_date" class="mt-1 w-full {{ $input }}" required></div>
                <div class="md:col-span-2"><label class="text-xs font-semibold uppercase text-slate-500">Name</label><input type="text" name="name" maxlength="120" class="mt-1 w-full {{ $input }}" required></div>
                <div class="md:col-span-2">
                    <label class="text-xs font-semibold uppercase text-slate-500">Branches</label>
                    <div class="mt-1 flex flex-wrap gap-2 text-sm">
                        <label><input type="radio" name="scope" value="all" checked> All</label>
                        <label><input type="radio" name="scope" value="selected"> Selected:</label>
                        @foreach ($branches as $b)<label class="inline-flex items-center gap-1"><input type="checkbox" name="branch_ids[]" value="{{ $b->id }}">{{ $b->name }}</label>@endforeach
                    </div>
                </div>
                <div class="flex items-end"><button class="w-full rounded-lg bg-slate-900 px-4 py-2 text-sm text-white">Add holiday</button></div>
            </form>
        @endif
        <table class="mt-4 min-w-full text-sm">
            <tbody class="divide-y divide-slate-100">
                @forelse ($holidays as $h)
                    <tr>
                        <td class="py-2 pr-3 tabular-nums">{{ $h->holiday_date->format('D d M Y') }}</td>
                        <td class="py-2 pr-3 font-medium">{{ $h->name }}</td>
                        <td class="py-2 pr-3">{{ $h->appliesToAll() ? 'All branches' : $branches->whereIn('id', $h->location_ids)->pluck('name')->implode(', ') }}</td>
                        <td class="py-2 pr-3 text-right">
                            @if ($canManage)
                                <form method="post" action="{{ route('hr.attendance.v2.settings.holidays.destroy', $h) }}" onsubmit="return confirm('Remove this holiday?')">@csrf @method('DELETE')<button class="text-xs text-rose-700 hover:underline">Remove</button></form>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td class="py-4 text-slate-500">No holidays for {{ $year }}.</td></tr>
                @endforelse
            </tbody>
        </table>
    </section>
</div>
@endsection
