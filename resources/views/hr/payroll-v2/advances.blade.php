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
        @if ($canManage)<p class="mt-1 text-sm text-slate-600">Edit or cancel needs a reason; every change is kept below the advance. An advance already deducted in a finalized payroll is locked.</p>@endif
        <div class="mt-3 overflow-x-auto">
        <table class="min-w-full text-sm">
            <thead class="bg-slate-50 text-left text-xs font-semibold uppercase text-slate-600">
                <tr><th class="px-3 py-2">Date</th><th class="px-3 py-2">Employee</th><th class="px-3 py-2 text-right">Amount</th>
                    <th class="px-3 py-2 text-right">Monthly deduction</th><th class="px-3 py-2">Wallet</th><th class="px-3 py-2">By</th><th class="px-3 py-2">Notes</th>
                    <th class="px-3 py-2">Status</th>@if ($canManage)<th class="px-3 py-2">Actions</th>@endif</tr>
            </thead>
            <tbody>
                @forelse ($advances as $a)
                    <tr class="border-b border-slate-100 {{ $a->isCancelled() ? 'bg-slate-50 text-slate-400' : '' }}" data-advance="{{ $a->id }}">
                        <td class="px-3 py-2">{{ $a->advance_date->format('d M Y') }}</td><td class="px-3 py-2">{{ $a->employee?->displayLabel() }}</td>
                        <td class="px-3 py-2 text-right tabular-nums {{ $a->isCancelled() ? 'line-through' : '' }}">{{ $n($a->amount) }}</td>
                        <td class="px-3 py-2 text-right tabular-nums">{{ $a->planned_monthly_deduction !== null ? $n($a->planned_monthly_deduction) : 'all' }}</td>
                        <td class="px-3 py-2">{{ $a->wallet?->name }}</td><td class="px-3 py-2">{{ $a->creator?->name }}</td><td class="px-3 py-2">{{ $a->notes }}</td>
                        <td class="px-3 py-2">
                            @if ($a->isCancelled())
                                <span class="rounded-full bg-rose-100 px-2 py-0.5 text-xs font-semibold text-rose-700">Cancelled</span>
                            @elseif ($a->history->isNotEmpty())
                                <span class="rounded-full bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-700">Edited</span>
                            @else
                                <span class="rounded-full bg-emerald-100 px-2 py-0.5 text-xs font-semibold text-emerald-700">Active</span>
                            @endif
                        </td>
                        @if ($canManage)
                            <td class="px-3 py-2 whitespace-nowrap">
                                @unless ($a->isCancelled())
                                    <details class="inline-block align-top">
                                        <summary class="cursor-pointer rounded-lg border border-slate-300 px-2 py-1 text-xs">Edit</summary>
                                        <form method="post" action="{{ route('hr.payroll.advances.update', $a->id) }}" class="mt-2 grid w-72 gap-2 rounded-lg bg-white p-3 shadow ring-1 ring-slate-200">
                                            @csrf @method('PUT')
                                            <label class="text-xs text-slate-500">Date<input type="date" name="advance_date" value="{{ $a->advance_date->toDateString() }}" required class="{{ $field }}"></label>
                                            <label class="text-xs text-slate-500">Amount<input type="number" step="0.01" min="0.01" name="amount" value="{{ $a->amount }}" required class="{{ $field }}"></label>
                                            <label class="text-xs text-slate-500">Wallet<select name="wallet_id" class="{{ $field }}">@foreach ($wallets as $w)<option value="{{ $w->id }}" @selected($w->id === $a->wallet_id)>{{ $w->name }}</option>@endforeach</select></label>
                                            <label class="text-xs text-slate-500">Monthly deduction<input type="number" step="0.01" min="0.01" name="planned_monthly_deduction" value="{{ $a->planned_monthly_deduction }}" class="{{ $field }}"></label>
                                            <label class="text-xs text-slate-500">Notes<input type="text" name="notes" maxlength="255" value="{{ $a->notes }}" class="{{ $field }}"></label>
                                            <label class="text-xs font-semibold text-slate-700">Reason (required)<input type="text" name="reason" required minlength="3" maxlength="500" class="{{ $field }}"></label>
                                            <button class="rounded-lg bg-slate-900 px-3 py-1.5 text-sm text-white">Save changes</button>
                                        </form>
                                    </details>
                                    <details class="inline-block align-top">
                                        <summary class="cursor-pointer rounded-lg border border-rose-300 px-2 py-1 text-xs text-rose-700">Cancel</summary>
                                        <form method="post" action="{{ route('hr.payroll.advances.cancel', $a->id) }}" class="mt-2 grid w-64 gap-2 rounded-lg bg-white p-3 shadow ring-1 ring-slate-200"
                                              onsubmit="return confirm('Cancel advance #{{ $a->id }} ({{ $n($a->amount) }})? The journal entry is reversed.')">
                                            @csrf @method('DELETE')
                                            <label class="text-xs font-semibold text-slate-700">Reason (required)<input type="text" name="reason" required minlength="3" maxlength="500" class="{{ $field }}"></label>
                                            <button class="rounded-lg bg-rose-600 px-3 py-1.5 text-sm text-white">Cancel advance</button>
                                        </form>
                                    </details>
                                @endunless
                            </td>
                        @endif
                    </tr>
                    @if ($a->history->isNotEmpty())
                        <tr class="border-b border-slate-100 bg-slate-50/60"><td colspan="{{ $canManage ? 9 : 8 }}" class="px-3 py-2">
                            <p class="text-xs font-semibold uppercase text-slate-500">Change history</p>
                            <ul class="mt-1 space-y-1 text-xs text-slate-600">
                                @foreach ($a->history as $h)
                                    @php
                                        $diff = collect($h->after)->filter(fn ($v, $k) => ($h->before[$k] ?? null) !== $v)
                                            ->map(function ($v, $k) use ($h, $wallets_by_id) {
                                                $fmt = fn ($x) => $k === 'wallet_id' ? ($wallets_by_id->get($x)?->name ?? $x) : (is_bool($x) ? ($x ? 'yes' : 'no') : ($x ?? '—'));
                                                return str_replace('_', ' ', $k).': '.$fmt($h->before[$k] ?? null).' → '.$fmt($v);
                                            })->implode('; ');
                                    @endphp
                                    <li><span class="tabular-nums">{{ $h->created_at?->format('d M Y H:i') }}</span> · <strong>{{ $h->changed_by_name ?? '—' }}</strong>
                                        · <span class="uppercase">{{ $h->action }}</span> · {{ $diff }} · <em>Reason: {{ $h->reason }}</em></li>
                                @endforeach
                            </ul>
                        </td></tr>
                    @endif
                @empty
                    <tr><td colspan="9" class="px-3 py-4 text-center text-slate-500">No advances.</td></tr>
                @endforelse
            </tbody>
        </table>
        </div>
        <div class="mt-3">{{ $advances->links() }}</div>
    </section>
</div>
@endsection
