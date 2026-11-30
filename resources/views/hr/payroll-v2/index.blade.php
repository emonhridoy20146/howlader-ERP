@extends('layouts.app')

@section('title', 'Payroll (v2)')
@section('page-title', 'HR · Payroll (v2)')

@section('content')
@php $card = 'rounded-2xl bg-white p-5 shadow-sm ring-1 ring-slate-200'; @endphp
<div class="space-y-5">
    @include('hr.payroll-v2._nav')

    @if ($canEdit)
        <section class="{{ $card }}">
            <h3 class="text-lg font-semibold text-slate-900">Calculate a month</h3>
            <p class="mt-1 text-sm text-slate-600">One sheet for all employees. Recalculating a draft refreshes attendance, advances and targets and keeps manual values.</p>
            <form method="post" action="{{ route('hr.payroll.generate') }}" class="mt-3 flex flex-wrap items-end gap-3">
                @csrf
                <div><label class="text-xs font-semibold uppercase text-slate-500">Month</label>
                    <input type="month" name="month" value="{{ old('month', $defaultMonth) }}" class="mt-1 rounded-lg border border-slate-300 px-2 py-1.5 text-sm" required></div>
                <button class="rounded-lg bg-slate-900 px-3 py-1.5 text-sm font-medium text-white">Calculate</button>
            </form>
        </section>
    @endif

    <section class="{{ $card }}">
        <table class="min-w-full text-sm">
            <thead class="bg-slate-50 text-left text-xs font-semibold uppercase text-slate-600">
                <tr><th class="px-3 py-2">Month</th><th class="px-3 py-2">Status</th><th class="px-3 py-2 text-right">Gross</th>
                    <th class="px-3 py-2 text-right">Deductions</th><th class="px-3 py-2 text-right">Additions</th>
                    <th class="px-3 py-2 text-right">Advance</th><th class="px-3 py-2 text-right">Net</th><th></th></tr>
            </thead>
            <tbody>
                @forelse ($runs as $run)
                    <tr class="border-b border-slate-100">
                        <td class="px-3 py-2 font-medium">{{ $run->periodLabel() }}</td>
                        <td class="px-3 py-2 capitalize">{{ $run->status }}</td>
                        <td class="px-3 py-2 text-right tabular-nums">{{ number_format($run->total_gross, 2) }}</td>
                        <td class="px-3 py-2 text-right tabular-nums">{{ number_format($run->total_deductions, 2) }}</td>
                        <td class="px-3 py-2 text-right tabular-nums">{{ number_format($run->total_additions, 2) }}</td>
                        <td class="px-3 py-2 text-right tabular-nums">{{ number_format($run->total_advance_deduction, 2) }}</td>
                        <td class="px-3 py-2 text-right tabular-nums font-semibold">{{ number_format($run->total_net, 2) }}</td>
                        <td class="px-3 py-2 text-right"><a class="text-sky-700" href="{{ route('hr.payroll.show', $run) }}">Open</a></td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="px-3 py-8 text-center text-slate-500">No payroll yet.</td></tr>
                @endforelse
            </tbody>
        </table>
        <div class="mt-3">{{ $runs->links() }}</div>
    </section>
</div>
@endsection
