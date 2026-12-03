@extends('layouts.app')

@section('title', 'Attendance board')
@section('page-title', 'HR · Attendance board')

@section('content')
@php
    $card = 'rounded-2xl bg-white p-5 shadow-sm ring-1 ring-slate-200';
    $field = 'mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm';
    $tz = config('hr_attendance.timezone');
    $hm = fn ($v) => $v ? \Carbon\Carbon::parse($v)->setTimezone($tz)->format('H:i') : '—';
    $legend = [
        'present' => ['P', 'Present', 'bg-emerald-100 text-emerald-800 ring-emerald-200'],
        'absent' => ['A', 'Absent', 'bg-rose-100 text-rose-800 ring-rose-200'],
        'half_day' => ['H', 'Half day', 'bg-amber-100 text-amber-800 ring-amber-200'],
        'leave' => ['L', 'Leave', 'bg-sky-100 text-sky-800 ring-sky-200'],
        'holiday' => ['Ho', 'Holiday', 'bg-violet-100 text-violet-800 ring-violet-200'],
        'weekly_off' => ['O', 'Weekly off', 'bg-slate-100 text-slate-600 ring-slate-200'],
        'off_day_duty' => ['D', 'Off-day duty', 'bg-teal-100 text-teal-800 ring-teal-200'],
        'pending' => ['·', 'Pending', 'bg-white text-slate-400 ring-slate-200'],
        'not_employed' => ['', 'Not employed', 'bg-transparent text-slate-300 ring-transparent'],
    ];
    $prev = $start->subMonth()->format('Y-m');
    $next = $start->addMonth()->format('Y-m');
    $q = fn ($m) => array_filter(['month' => $m, 'location_id' => $filters['location_id'], 'employee_id' => $filters['employee_id']]);
@endphp
<div class="space-y-5">
    @if (session('status'))<div class="rounded-lg bg-emerald-50 p-3 text-sm text-emerald-700">{{ session('status') }}</div>@endif

    <div class="flex flex-wrap items-center justify-between gap-2">
        <div class="flex items-center gap-2">
            <a href="{{ route('hr.attendance.v2.month', $q($prev)) }}" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm" aria-label="Previous month">&larr;</a>
            <h2 class="text-xl font-semibold text-slate-900">{{ $start->format('F Y') }}</h2>
            <a href="{{ route('hr.attendance.v2.month', $q($next)) }}" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm" aria-label="Next month">&rarr;</a>
            @if ($locked)<span class="rounded-full bg-slate-900 px-2 py-0.5 text-xs font-semibold text-white">Payroll finalized · locked</span>@endif
        </div>
        <div class="flex flex-wrap gap-2">
            <a href="{{ route('hr.attendance.index') }}" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">Daily entry</a>
            <a href="{{ route('hr.attendance.v2.settings') }}" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">Shifts, offs &amp; holidays</a>
        </div>
    </div>

    <form method="get" class="grid gap-3 rounded-2xl bg-white p-4 shadow-sm ring-1 ring-slate-200 md:grid-cols-4">
        <div><label class="text-xs font-semibold uppercase text-slate-500">Month</label><input type="month" name="month" value="{{ $month }}" class="{{ $field }}"></div>
        <div><label class="text-xs font-semibold uppercase text-slate-500">Branch</label>
            <select name="location_id" class="{{ $field }}"><option value="">All accessible</option>
                @foreach ($branches as $b)<option value="{{ $b->id }}" @selected($filters['location_id'] === $b->id)>{{ $b->name }}</option>@endforeach
            </select></div>
        <div><label class="text-xs font-semibold uppercase text-slate-500">Employee</label>
            <select name="employee_id" class="{{ $field }}"><option value="">All</option>
                @foreach ($employeesForFilter as $e)<option value="{{ $e->id }}" @selected($filters['employee_id'] === $e->id)>{{ $e->displayLabel() }}</option>@endforeach
            </select></div>
        <div class="flex items-end"><button class="w-full rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white">Apply</button></div>
    </form>

    <section class="grid gap-3 sm:grid-cols-3 lg:grid-cols-6" data-attendance-totals>
        @foreach ([
            'present' => ['Present', 'text-emerald-700'], 'absent' => ['Absent', 'text-rose-700'], 'late' => ['Late', 'text-amber-700'],
            'leave' => ['Leave', 'text-sky-700'], 'off' => ['Off / holiday', 'text-slate-700'], 'corrected' => ['Corrected', 'text-indigo-700'],
        ] as $k => [$label, $color])
            <div class="rounded-2xl bg-white p-4 shadow-sm ring-1 ring-slate-200">
                <p class="text-xs font-semibold uppercase text-slate-500">{{ $label }}</p>
                <p class="mt-1 text-2xl font-semibold tabular-nums {{ $color }}" data-total="{{ $k }}">{{ $totals[$k] }}</p>
            </div>
        @endforeach
    </section>

    <section class="{{ $card }}">
        <div class="flex flex-wrap gap-2 text-xs">
            @foreach ($legend as $k => [$code, $label, $cls])
                @continue($k === 'not_employed')
                <span class="inline-flex items-center gap-1"><span class="inline-flex h-5 min-w-5 items-center justify-center rounded px-1 font-semibold ring-1 {{ $cls }}">{{ $code }}</span>{{ $label }}</span>
            @endforeach
            <span class="inline-flex items-center gap-1"><span class="h-2 w-2 rounded-full bg-amber-500"></span>Late</span>
            <span class="inline-flex items-center gap-1"><span class="h-2 w-2 rounded-full bg-indigo-500"></span>Corrected</span>
        </div>

        <div class="mt-4 overflow-x-auto">
            <table class="min-w-full border-separate border-spacing-0 text-xs">
                <thead>
                    <tr>
                        <th class="sticky left-0 z-10 bg-slate-50 px-3 py-2 text-left font-semibold uppercase text-slate-600">Employee</th>
                        @foreach ($dates as $date)
                            @php $dd = \Carbon\CarbonImmutable::parse($date); @endphp
                            <th class="bg-slate-50 px-0.5 py-1 text-center font-medium {{ $date === $today ? 'text-sky-700' : 'text-slate-500' }}">
                                <div>{{ $dd->day }}</div><div class="text-[10px] font-normal">{{ substr($dd->format('D'), 0, 2) }}</div>
                            </th>
                        @endforeach
                        @foreach (['P' => 'present', 'A' => 'absent', 'Lt' => 'late', 'L' => 'leave', 'O' => 'off'] as $h => $k)
                            <th class="bg-slate-50 px-2 py-2 text-center font-semibold text-slate-600" title="{{ ucfirst($k) }}">{{ $h }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @forelse ($rows as $row)
                        @php $emp = $row['employee']; @endphp
                        <tr class="hover:bg-slate-50/60" data-employee-row="{{ $emp->id }}">
                            <td class="sticky left-0 z-10 whitespace-nowrap border-b border-slate-100 bg-white px-3 py-2">
                                <div class="font-semibold text-slate-900">{{ $emp->fullName() }}</div>
                                <div class="text-[11px] text-slate-500">{{ $emp->employee_code }} · {{ $emp->locations->pluck('name')->implode(', ') }}</div>
                            </td>
                            @foreach ($dates as $date)
                                @php
                                    $c = $row['cells'][$date] ?? null;
                                    [$code, $label, $cls] = $legend[$c['key'] ?? 'not_employed'] ?? ['?', $c['key'] ?? '', 'bg-white ring-slate-200'];
                                    $title = \Carbon\Carbon::parse($date)->format('D d M').' · '.$label.($c ? ' · '.$hm($c['first_in']).'–'.$hm($c['last_out']) : '').(($c['corrected'] ?? false) ? ' · corrected' : '');
                                @endphp
                                <td class="border-b border-slate-100 px-0.5 py-1 text-center">
                                    @if ($c && $c['key'] !== 'not_employed')
                                        <a href="{{ route('hr.attendance.v2.day', [$emp, $date]) }}" title="{{ $title }}" data-cell="{{ $date }}" data-status="{{ $c['key'] }}"
                                           class="relative inline-flex h-7 w-7 items-center justify-center rounded-md font-semibold ring-1 hover:ring-2 hover:ring-slate-400 {{ $cls }}">
                                            {{ $code }}
                                            @if ($c['late'])<span class="absolute -right-0.5 -top-0.5 h-2 w-2 rounded-full bg-amber-500"></span>@endif
                                            @if ($c['corrected'])<span class="absolute -bottom-0.5 -right-0.5 h-2 w-2 rounded-full bg-indigo-500"></span>@endif
                                        </a>
                                    @endif
                                </td>
                            @endforeach
                            @foreach (['present' => 'text-emerald-700', 'absent' => 'text-rose-700', 'late' => 'text-amber-700', 'leave' => 'text-sky-700', 'off' => 'text-slate-600'] as $k => $color)
                                <td class="border-b border-slate-100 px-2 py-2 text-center font-semibold tabular-nums {{ $color }}">{{ $row['counts'][$k] }}</td>
                            @endforeach
                        </tr>
                    @empty
                        <tr><td colspan="{{ count($dates) + 6 }}" class="px-3 py-6 text-center text-slate-500">No employees match these filters.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <p class="mt-3 text-xs text-slate-500">Click a day to see punches, correct times / status (reason required) and its change history.@if ($locked) This month's payroll is finalized, so days are locked.@endif</p>
    </section>
</div>
@endsection
