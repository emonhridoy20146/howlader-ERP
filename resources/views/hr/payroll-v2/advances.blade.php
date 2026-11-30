@extends('layouts.app')

@section('title', 'Employee advances')
@section('page-title', 'HR · Employee advances (payroll v2)')

@section('content')
@php
    $card = 'rounded-2xl bg-white p-5 shadow-sm ring-1 ring-slate-200';
    $n = fn ($v) => number_format((float) $v, 2);
    $field = 'mt-1 w-full rounded-lg border border-slate-300 px-2 py-1.5 text-sm';
@endphp
<div class="space-y-5">
    @include('hr.payroll-v2._nav')

    @if ($canEdit)
        <section class="{{ $card }}">
            <h3 class="text-lg font-semibold text-slate-900">Give an advance</h3>
            <p class="mt-1 text-sm text-slate-600">Posts DR Employee advances / CR the wallet. The payroll deducts the planned amount each month (or everything outstanding when no plan is set); the sheet can change it.</p>
            <form method="post" action="{{ route('hr.payroll.advances.store') }}" class="mt-3 grid gap-3 md:grid-cols-6">
                @csrf
                <div class="md:col-span-2"><label class="text-xs font-semibold uppercase text-slate-500">Employee</label>
                    <select name="employee_id" required class="{{ $field }}">
                        @foreach ($employees as $e)<option value="{{ $e->id }}" @selected(old('employee_id') == $e->id)>{{ $e->displayLabel() }}</option>@endforeach
                    </select></div>
                <div><label class="text-xs font-semibold uppercase text-slate-500">Date</label><input type="date" name="advance_date" value="{{ old('advance_date', $today) }}" required class="{{ $field }}"></div>
                <div><label class="text-xs font-semibold uppercase text-slate-500">Amount</label><input type="number" step="0.01" min="0.01" name="amount" value="{{ old('amount') }}" required class="{{ $field }}"></div>
                <div><label class="text-xs font-semibold uppercase text-slate-500">Wallet</label>
                    <select name="wallet_id" required class="{{ $field }}">@foreach ($wallets as $w)<option value="{{ $w->id }}">{{ $w->name }}</option>@endforeach</select></div>
                <div><label class="text-xs font-semibold uppercase text-slate-500">Monthly deduction</label><input type="number" step="0.01" min="0.01" name="planned_monthly_deduction" value="{{ old('planned_monthly_deduction') }}" class="{{ $field }}" placeholder="optional"></div>
                <div class="md:col-span-5"><label class="text-xs font-semibold uppercase text-slate-500">Notes</label><input type="text" name="notes" maxlength="255" value="{{ old('notes') }}" class="{{ $field }}"></div>
                <div class="flex items-end"><button class="rounded-lg bg-slate-900 px-3 py-1.5 text-sm font-medium text-white">Record advance</button></div>
            </form>
        </section>
    @endif

    <section class="{{ $card }}">
        <h3 class="text-lg font-semibold text-slate-900">Outstanding</h3>
        <table class="mt-3 min-w-full text-sm">
            <thead class="bg-slate-50 text-left text-xs font-semibold uppercase text-slate-600">
                <tr><th class="px-3 py-2">Employee</th><th class="px-3 py-2 text-right">Advanced</th><th class="px-3 py-2 text-right">Recovered</th>
                    <th class="px-3 py-2 text-right">Outstanding</th><th class="px-3 py-2 text-right">Next planned deduction</th></tr>
            </thead>
            <tbody>
                @forelse ($balances as $id => $b)
                    <tr class="border-b border-slate-100"><td class="px-3 py-2">{{ $names->get($id)?->displayLabel() }}</td>
                        <td class="px-3 py-2 text-right tabular-nums">{{ $n($b['advanced']) }}</td><td class="px-3 py-2 text-right tabular-nums">{{ $n($b['recovered']) }}</td>
                        <td class="px-3 py-2 text-right font-semibold tabular-nums">{{ $n($b['outstanding']) }}</td><td class="px-3 py-2 text-right tabular-nums">{{ $n($b['planned']) }}</td></tr>
                @empty
                    <tr><td colspan="5" class="px-3 py-4 text-center text-slate-500">No advances.</td></tr>
                @endforelse
            </tbody>
        </table>
    </section>

    <section class="{{ $card }}">
        <h3 class="text-lg font-semibold text-slate-900">Advances given</h3>
        <table class="mt-3 min-w-full text-sm">
            <thead class="bg-slate-50 text-left text-xs font-semibold uppercase text-slate-600">
                <tr><th class="px-3 py-2">Date</th><th class="px-3 py-2">Employee</th><th class="px-3 py-2 text-right">Amount</th>
                    <th class="px-3 py-2 text-right">Monthly deduction</th><th class="px-3 py-2">Wallet</th><th class="px-3 py-2">By</th><th class="px-3 py-2">Notes</th></tr>
            </thead>
            <tbody>
                @forelse ($advances as $a)
                    <tr class="border-b border-slate-100"><td class="px-3 py-2">{{ $a->advance_date->format('d M Y') }}</td><td class="px-3 py-2">{{ $a->employee?->displayLabel() }}</td>
                        <td class="px-3 py-2 text-right tabular-nums">{{ $n($a->amount) }}</td>
                        <td class="px-3 py-2 text-right tabular-nums">{{ $a->planned_monthly_deduction !== null ? $n($a->planned_monthly_deduction) : 'all' }}</td>
                        <td class="px-3 py-2">{{ $a->wallet?->name }}</td><td class="px-3 py-2">{{ $a->creator?->name }}</td><td class="px-3 py-2">{{ $a->notes }}</td></tr>
                @empty
                    <tr><td colspan="7" class="px-3 py-4 text-center text-slate-500">No advances.</td></tr>
                @endforelse
            </tbody>
        </table>
        <div class="mt-3">{{ $advances->links() }}</div>
    </section>
</div>
@endsection
