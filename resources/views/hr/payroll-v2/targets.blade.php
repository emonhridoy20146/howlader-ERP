@extends('layouts.app')

@section('title', 'Employee targets')
@section('page-title', 'HR · Employee targets (payroll v2)')

@section('content')
@php
    $card = 'rounded-2xl bg-white p-5 shadow-sm ring-1 ring-slate-200';
    $in = 'w-32 rounded-lg border border-slate-300 px-2 py-1 text-right text-sm';
    $n = fn ($v) => number_format((float) $v, 2);
@endphp
<div class="space-y-5">
    @include('hr.payroll-v2._nav')
    <section class="{{ $card }}">
        <form method="get" class="flex flex-wrap items-end gap-3">
            <div><label class="text-xs font-semibold uppercase text-slate-500">Month</label>
                <input type="month" name="month" value="{{ $month }}" class="mt-1 rounded-lg border border-slate-300 px-2 py-1.5 text-sm"></div>
            <button class="rounded-lg border border-slate-300 px-3 py-1.5 text-sm">Show</button>
        </form>
        <p class="mt-2 text-sm text-slate-600">One target per employee for the month, across all branches. Sales are credited to the invoice referrer, collections to the collecting employee. Branch targets are separate.</p>

        <form method="post" action="{{ route('hr.payroll.targets.update') }}" class="mt-3">
            @csrf @method('PUT')
            <input type="hidden" name="month" value="{{ $month }}">
            <div class="overflow-x-auto">
                <table class="min-w-full whitespace-nowrap text-sm">
                    <thead class="bg-slate-50 text-left text-xs font-semibold uppercase text-slate-600">
                        <tr><th class="px-2 py-2">Employee</th><th class="px-2 py-2 text-right">Sales target</th><th class="px-2 py-2 text-right">Sales</th><th class="px-2 py-2 text-right">%</th>
                            <th class="px-2 py-2 text-right">Collection target</th><th class="px-2 py-2 text-right">Collections</th><th class="px-2 py-2 text-right">%</th><th class="px-2 py-2">By branch</th></tr>
                    </thead>
                    <tbody>
                        @foreach ($employees as $e)
                            @php $t = $targets->get($e->id); $p = $performance[$e->id] ?? null; @endphp
                            <tr class="border-b border-slate-100">
                                <td class="px-2 py-2"><p class="font-medium">{{ $e->fullName() }}</p><p class="text-xs text-slate-500">{{ $e->employee_code }}</p></td>
                                <td class="px-2 py-2 text-right">
                                    @if ($canEdit)<input type="number" step="0.01" min="0" name="targets[{{ $e->id }}][sales_target]" value="{{ $t?->sales_target }}" class="{{ $in }}">
                                    @else {{ $t?->sales_target !== null ? $n($t->sales_target) : '—' }} @endif</td>
                                <td class="px-2 py-2 text-right tabular-nums">{{ $n($p['sales'] ?? 0) }}</td>
                                <td class="px-2 py-2 text-right tabular-nums">{{ $p['sales_achievement_pct'] ?? '—' }}</td>
                                <td class="px-2 py-2 text-right">
                                    @if ($canEdit)<input type="number" step="0.01" min="0" name="targets[{{ $e->id }}][collection_target]" value="{{ $t?->collection_target }}" class="{{ $in }}">
                                    @else {{ $t?->collection_target !== null ? $n($t->collection_target) : '—' }} @endif</td>
                                <td class="px-2 py-2 text-right tabular-nums">{{ $n($p['collections'] ?? 0) }}</td>
                                <td class="px-2 py-2 text-right tabular-nums">{{ $p['collection_achievement_pct'] ?? '—' }}</td>
                                <td class="px-2 py-2 text-xs text-slate-600">
                                    @foreach ($p['branches'] ?? [] as $b){{ $b['branch_name'] }}: {{ $n($b['sales']) }} / {{ $n($b['collections']) }}@if (! $loop->last)<br>@endif @endforeach</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($canEdit)<button class="mt-3 rounded-lg bg-slate-900 px-3 py-1.5 text-sm font-medium text-white">Save targets</button>@endif
        </form>
    </section>
</div>
@endsection
