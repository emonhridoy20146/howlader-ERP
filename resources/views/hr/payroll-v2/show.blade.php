@extends('layouts.app')

@section('title', 'Payroll '.$run->periodLabel())
@section('page-title', 'HR · Payroll (v2)')

@section('content')
@php
    $card = 'rounded-2xl bg-white p-5 shadow-sm ring-1 ring-slate-200';
    $n = fn ($v, $d = 2) => number_format((float) $v, $d);
    $days = fn ($v) => rtrim(rtrim(number_format((float) $v, 1), '0'), '.');
@endphp
<div class="space-y-5">
    @include('hr.payroll-v2._nav')

    <section class="{{ $card }}">
        <div class="flex flex-wrap items-start justify-between gap-3">
            <div>
                <p class="text-xs uppercase tracking-[0.2em] text-slate-500">Payroll (v2) · all employees</p>
                <h2 class="mt-1 text-2xl font-semibold text-slate-900">{{ $run->periodLabel() }}</h2>
                <p class="mt-2 text-sm capitalize text-slate-600">Status: {{ $run->status }}
                    @if ($run->finalized_at) · finalized {{ $run->finalized_at->format('d M Y H:i') }} by {{ $run->finalizedByUser?->name }} @endif</p>
                <p class="mt-1 text-xs text-slate-500">Per-day rate = gross ÷ 30. Deductions: absent days, half days × 0.5, floor(small lates ÷ 3), days not employed. Net never goes below zero.</p>
                @if ($pending > 0)<p class="mt-2 text-sm text-amber-700">{{ $pending }} attendance day(s) are still pending (the month is not over); they are not deducted.</p>@endif
            </div>
            <div class="text-right text-sm text-slate-600">
                <p>Gross: <span class="font-semibold">{{ $n($run->total_gross) }}</span></p>
                <p>Deductions: <span class="font-semibold text-rose-700">{{ $n($run->total_deductions) }}</span></p>
                <p>Additions: <span class="font-semibold">{{ $n($run->total_additions) }}</span></p>
                <p>Advance recovered: <span class="font-semibold">{{ $n($run->total_advance_deduction) }}</span></p>
                <p>Net pay: <span class="font-semibold text-emerald-700">{{ $n($run->total_net) }}</span></p>
            </div>
        </div>
        <div class="mt-4 flex flex-wrap items-center gap-2">
            @if ($canEdit)
                <form method="post" action="{{ route('hr.payroll.generate') }}">@csrf
                    <input type="hidden" name="month" value="{{ $run->monthKey() }}">
                    <button class="rounded-lg border border-slate-300 px-3 py-1.5 text-sm">Recalculate</button></form>
            @endif
            @if ($canFinalize)
                <form method="post" action="{{ route('hr.payroll.finalize', $run) }}" class="flex items-center gap-2"
                      data-confirm="Finalize {{ $run->periodLabel() }}? The salary journal is posted, the month's attendance is locked and lines can no longer be edited.">
                    @csrf
                    @if ($pending > 0)<label class="text-xs text-amber-700"><input type="checkbox" name="allow_pending" value="1"> finalize with pending days</label>@endif
                    <button class="rounded-lg bg-emerald-700 px-3 py-1.5 text-sm font-medium text-white">Finalize</button>
                </form>
            @endif
        </div>
    </section>

    <section class="{{ $card }}">
        <div class="flex flex-wrap items-end justify-between gap-3">
            <div class="flex flex-wrap items-center gap-3 text-sm">
                <input type="search" id="payroll-filter" placeholder="Filter by name / code / branch" class="rounded-lg border border-slate-300 px-2 py-1.5 text-sm">
                <label><input type="checkbox" id="payroll-select-all"> Select all shown</label>
                <span class="text-slate-500"><span id="payroll-selected-count">0</span> selected (none = everyone)</span>
            </div>
            <form method="get" action="{{ route('hr.payroll.export', $run) }}" target="_blank" class="flex flex-wrap gap-2" data-uses-selection>
                <button name="format" value="print" class="rounded-lg border border-slate-300 px-3 py-1.5 text-sm">Print</button>
                <button name="format" value="pdf" class="rounded-lg border border-slate-300 px-3 py-1.5 text-sm">PDF</button>
                <button name="format" value="xlsx" class="rounded-lg border border-slate-300 px-3 py-1.5 text-sm">Excel</button>
            </form>
        </div>

        <div class="mt-3 overflow-x-auto">
            <table class="min-w-full whitespace-nowrap text-sm">
                <thead class="bg-slate-50 text-left text-xs font-semibold uppercase text-slate-600">
                    <tr>
                        <th class="px-2 py-2"></th>
                        <th class="px-2 py-2">Employee</th>
                        <th class="px-2 py-2 text-right">Gross</th>
                        <th class="px-2 py-2 text-right">Per day</th>
                        <th class="px-2 py-2 text-right" title="absent / half / late-days / not employed">Abs · Half · Late · N/E</th>
                        <th class="px-2 py-2 text-right">Deductions</th>
                        <th class="px-2 py-2 text-right">Off-day</th>
                        <th class="px-2 py-2 text-right">Perf. bonus</th>
                        <th class="px-2 py-2 text-right">OT bonus</th>
                        <th class="px-2 py-2">Month stats</th>
                        <th class="px-2 py-2 text-right">Advance (out / deduct)</th>
                        <th class="px-2 py-2 text-right">Net</th>
                        <th class="px-2 py-2 text-right">Paid</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($lines as $line)
                        @php $s = $line->stats ?? []; $manual = array_keys($line->overrides ?? []); @endphp
                        <tr class="border-b border-slate-100 align-top" data-payroll-row
                            data-search="{{ strtolower(($line->employee?->employee_code ?? '').' '.($line->employee?->fullName() ?? '').' '.($line->employee?->branchNames() ?? '')) }}">
                            <td class="px-2 py-2"><input type="checkbox" class="payroll-pick" value="{{ $line->employee_id }}"></td>
                            <td class="px-2 py-2">
                                <p class="font-medium">{{ $line->employee?->fullName() }}</p>
                                <p class="text-xs text-slate-500">{{ $line->employee?->employee_code }} · {{ $line->employee?->branchNames() }}</p>
                                @if ($manual)<p class="text-xs text-amber-700">manual: {{ implode(', ', $manual) }}</p>@endif
                            </td>
                            <td class="px-2 py-2 text-right tabular-nums">{{ $n($line->gross_salary) }}</td>
                            <td class="px-2 py-2 text-right tabular-nums">{{ $n($line->per_day_rate) }}</td>
                            <td class="px-2 py-2 text-right tabular-nums">{{ $days($line->absent_days) }} · {{ $days($line->half_days) }} · {{ $days($line->small_late_deduction_days) }} <span class="text-xs text-slate-500">({{ $line->small_lates }})</span> · {{ $days($line->not_employed_days) }}</td>
                            <td class="px-2 py-2 text-right tabular-nums text-rose-700">{{ $n($line->deductions_applied) }}
                                @if ($line->deductions_capped)<p class="text-xs text-amber-700">capped (of {{ $n($line->deductions_total) }})</p>@endif</td>
                            <td class="px-2 py-2 text-right tabular-nums">{{ $n($line->off_day_pay) }}<p class="text-xs text-slate-500">{{ $days($line->off_day_duties) }} × {{ $n($line->off_day_rate, 0) }}</p></td>
                            <td class="px-2 py-2 text-right tabular-nums">{{ $n($line->performance_bonus) }}</td>
                            <td class="px-2 py-2 text-right tabular-nums">{{ $n($line->overtime_bonus) }}</td>
                            <td class="px-2 py-2 text-xs text-slate-600">
                                <p>Target: sales {{ $s['sales_achievement_pct'] ?? '—' }}{{ isset($s['sales_achievement_pct']) ? '%' : '' }} · coll. {{ $s['collection_achievement_pct'] ?? '—' }}{{ isset($s['collection_achievement_pct']) ? '%' : '' }}</p>
                                <p>Sales {{ $n($s['sales'] ?? 0, 0) }} · Collections {{ $n($s['collections'] ?? 0, 0) }}</p>
                                <p>OT {{ $s['overtime_days'] ?? 0 }} d · {{ $s['overtime_hours'] ?? 0 }} h · avg {{ $s['overtime_avg_min_per_day'] ?? 0 }} min/d</p>
                            </td>
                            <td class="px-2 py-2 text-right tabular-nums">{{ $n($line->advance_outstanding) }} / {{ $n($line->advance_deduction) }}</td>
                            <td class="px-2 py-2 text-right tabular-nums font-semibold">{{ $n($line->net_salary) }}</td>
                            <td class="px-2 py-2 text-right tabular-nums">{{ $n($line->paid_amount) }}</td>
                            <td class="px-2 py-2 text-right"><a class="text-sky-700" href="{{ route('hr.payroll.lines.edit', $line) }}">{{ $canEdit ? 'Edit' : 'View' }}</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="14" class="px-3 py-8 text-center text-slate-500">No employees on this payroll.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    @if ($canDisburse)
        <section class="{{ $card }}">
            <h3 class="text-lg font-semibold text-slate-900">Pay salaries</h3>
            <p class="mt-1 text-sm text-slate-600">Pays what is still unpaid to the selected employees from one wallet (DR Salaries payable / CR wallet). An amount pays part of one employee's salary.</p>
            <form method="post" action="{{ route('hr.payroll.disburse', $run) }}" class="mt-3 grid gap-3 md:grid-cols-5" data-uses-selection data-require-selection>
                @csrf
                <div><label class="text-xs font-semibold uppercase text-slate-500">Wallet</label>
                    <select name="wallet_id" required class="mt-1 w-full rounded-lg border border-slate-300 px-2 py-1.5 text-sm">
                        @foreach ($wallets as $w)<option value="{{ $w->id }}">{{ $w->name }}</option>@endforeach
                    </select></div>
                <div><label class="text-xs font-semibold uppercase text-slate-500">Date</label>
                    <input type="date" name="paid_on" value="{{ now()->toDateString() }}" required class="mt-1 w-full rounded-lg border border-slate-300 px-2 py-1.5 text-sm"></div>
                <div><label class="text-xs font-semibold uppercase text-slate-500">Amount (optional)</label>
                    <input type="number" step="0.01" min="0.01" name="amount" class="mt-1 w-full rounded-lg border border-slate-300 px-2 py-1.5 text-sm"></div>
                <div><label class="text-xs font-semibold uppercase text-slate-500">Notes</label>
                    <input type="text" name="notes" maxlength="255" class="mt-1 w-full rounded-lg border border-slate-300 px-2 py-1.5 text-sm"></div>
                <div class="flex items-end"><button class="rounded-lg bg-slate-900 px-3 py-1.5 text-sm font-medium text-white">Pay selected</button></div>
            </form>
        </section>
    @endif
</div>

<script>
(() => {
    const rows = [...document.querySelectorAll('[data-payroll-row]')];
    const picks = () => [...document.querySelectorAll('.payroll-pick')];
    const count = document.getElementById('payroll-selected-count');
    const refresh = () => { count.textContent = picks().filter(p => p.checked).length; };
    document.getElementById('payroll-filter')?.addEventListener('input', (e) => {
        const q = e.target.value.trim().toLowerCase();
        rows.forEach(r => { r.style.display = !q || r.dataset.search.includes(q) ? '' : 'none'; });
    });
    document.getElementById('payroll-select-all')?.addEventListener('change', (e) => {
        rows.forEach(r => { if (r.style.display !== 'none') r.querySelector('.payroll-pick').checked = e.target.checked; });
        refresh();
    });
    picks().forEach(p => p.addEventListener('change', refresh));
    document.querySelectorAll('form[data-uses-selection]').forEach(form => form.addEventListener('submit', (e) => {
        form.querySelectorAll('input[data-picked]').forEach(i => i.remove());
        const ids = picks().filter(p => p.checked).map(p => p.value);
        if (form.hasAttribute('data-require-selection') && ids.length === 0) { e.preventDefault(); alert('Select employees first.'); return; }
        ids.forEach(id => { const i = document.createElement('input'); i.type = 'hidden'; i.name = 'ids[]'; i.value = id; i.dataset.picked = '1'; form.appendChild(i); });
    }));
})();
</script>
@endsection
