@extends('layouts.app')

@section('title', 'Payroll line')
@section('page-title', 'HR · Payroll (v2) line')

@section('content')
@php
    $card = 'rounded-2xl bg-white p-5 shadow-sm ring-1 ring-slate-200';
    $n = fn ($v, $d = 2) => number_format((float) $v, $d);
    $s = $line->stats ?? [];
    $manual = $line->overrides ?? [];
    $labels = [
        'basic_salary' => 'Basic', 'house_rent_allowance' => 'House rent', 'medical_allowance' => 'Medical', 'transport_allowance' => 'Transport',
        'mobile_allowance' => 'Mobile', 'other_allowance' => 'Other', 'not_employed_days' => 'Days not employed', 'absent_days' => 'Absent days',
        'half_days' => 'Half days', 'small_late_deduction_days' => 'Late deduction days', 'off_day_duties' => 'Off-day duties',
        'off_day_rate' => 'Off-day rate', 'performance_bonus' => 'Performance bonus', 'overtime_bonus' => 'Overtime bonus',
        'advance_deduction' => 'Advance deduction (≤ outstanding)',
    ];
@endphp
<div class="space-y-5">
    @include('hr.payroll-v2._nav')

    <section class="{{ $card }}">
        <p class="text-xs uppercase tracking-[0.2em] text-slate-500">{{ $line->employee?->employee_code }} · {{ $run->periodLabel() }} · {{ $run->status }}</p>
        <h2 class="mt-1 text-2xl font-semibold text-slate-900">{{ $line->employee?->fullName() }}</h2>
        <div class="mt-4 grid gap-3 text-sm sm:grid-cols-3 lg:grid-cols-6">
            @foreach ([
                'Gross' => $n($line->gross_salary), 'Per day' => $n($line->per_day_rate),
                'Deductions' => $n($line->deductions_applied).($line->deductions_capped ? ' (capped of '.$n($line->deductions_total).')' : ''),
                'Additions' => $n($line->additions_total), 'Advance deducted' => $n($line->advance_deduction).' of '.$n($line->advance_outstanding),
                'Net' => $n($line->net_salary), 'Paid' => $n($line->paid_amount),
                'Absent ded.' => $n($line->absent_deduction), 'Half-day ded.' => $n($line->half_day_deduction),
                'Late ded.' => $n($line->late_deduction).' ('.$line->small_lates.' small lates)', 'Not-employed ded.' => $n($line->not_employed_deduction),
                'Off-day pay' => $n($line->off_day_pay), 'Holidays / weekly offs' => $line->holidays.' / '.$line->weekly_offs,
                'Target (sales / coll.)' => ($s['sales_target'] ?? '—').' / '.($s['collection_target'] ?? '—'),
                'Achieved' => ($s['sales'] ?? '0').' ('.($s['sales_achievement_pct'] ?? '—').'%) / '.($s['collections'] ?? '0').' ('.($s['collection_achievement_pct'] ?? '—').'%)',
                'Overtime' => ($s['overtime_days'] ?? 0).' days · '.($s['overtime_hours'] ?? 0).' h · avg '.($s['overtime_avg_min_per_day'] ?? 0).' min/day',
            ] as $label => $value)
                <div class="rounded-lg bg-slate-50 p-3"><p class="text-xs text-slate-500">{{ $label }}</p><p class="mt-1 font-semibold">{{ $value }}</p></div>
            @endforeach
        </div>
        @if (! empty($s['branches']))
            <p class="mt-3 text-xs text-slate-500">By branch:
                @foreach ($s['branches'] as $b) {{ $b['branch_name'] }} — sales {{ $b['sales'] }}, collections {{ $b['collections'] }}@if (! $loop->last); @endif @endforeach</p>
        @endif
        <a href="{{ route('hr.payroll.show', $run) }}" class="mt-4 inline-flex rounded-lg border border-slate-300 px-3 py-1.5 text-sm">Back to sheet</a>
    </section>

    @if ($canEdit)
        <section class="{{ $card }}">
            <h3 class="text-lg font-semibold text-slate-900">Edit values</h3>
            <p class="mt-1 text-sm text-slate-600">Tick the values you change. Leave a ticked value empty to go back to the calculated one. A reason is required and kept in the history.</p>
            <form method="post" action="{{ route('hr.payroll.lines.update', $line) }}" class="mt-3 space-y-3">
                @csrf @method('PUT')
                <div class="grid gap-3 md:grid-cols-3 lg:grid-cols-5">
                    @foreach ($editable as $f)
                        <div>
                            <label class="flex items-center gap-1 text-xs font-semibold uppercase text-slate-500">
                                <input type="checkbox" name="changed[]" value="{{ $f }}"> {{ $labels[$f] ?? $f }}
                                @if (array_key_exists($f, $manual))<span class="text-amber-700">(manual)</span>@endif
                            </label>
                            <input type="number" step="0.01" min="0" name="values[{{ $f }}]" value="{{ old('values.'.$f, (float) $line->{$f}) }}"
                                   class="mt-1 w-full rounded-lg border border-slate-300 px-2 py-1.5 text-sm"
                                   oninput="this.previousElementSibling.querySelector('input').checked = true">
                        </div>
                    @endforeach
                </div>
                <div><label class="text-xs font-semibold uppercase text-slate-500">Reason</label>
                    <input type="text" name="reason" required maxlength="500" class="mt-1 w-full rounded-lg border border-slate-300 px-2 py-1.5 text-sm"></div>
                <button class="rounded-lg bg-slate-900 px-3 py-1.5 text-sm font-medium text-white">Save</button>
            </form>
        </section>
    @endif

    <section class="{{ $card }}">
        <h3 class="text-lg font-semibold text-slate-900">History</h3>
        <table class="mt-3 min-w-full text-sm">
            <thead class="bg-slate-50 text-left text-xs font-semibold uppercase text-slate-600">
                <tr><th class="px-3 py-2">When</th><th class="px-3 py-2">Who</th><th class="px-3 py-2">Value</th><th class="px-3 py-2">From → to</th><th class="px-3 py-2">Reason</th></tr>
            </thead>
            <tbody>
                @forelse ($line->edits as $e)
                    <tr class="border-b border-slate-100"><td class="px-3 py-2">{{ $e->created_at?->format('d M Y H:i') }}</td>
                        <td class="px-3 py-2">{{ $e->user?->name ?? $e->actor_name }}</td><td class="px-3 py-2">{{ $labels[$e->field] ?? $e->field }}</td>
                        <td class="px-3 py-2">{{ $e->old_value ?? '—' }} → {{ $e->new_value }}</td><td class="px-3 py-2">{{ $e->reason }}</td></tr>
                @empty
                    <tr><td colspan="5" class="px-3 py-4 text-center text-slate-500">No manual changes.</td></tr>
                @endforelse
            </tbody>
        </table>
        @if ($line->disbursements->isNotEmpty())
            <h4 class="mt-4 text-sm font-semibold text-slate-900">Payments</h4>
            <ul class="mt-1 text-sm text-slate-600">
                @foreach ($line->disbursements as $d)<li>{{ $d->paid_on->format('d M Y') }} — {{ $n($d->amount) }} from {{ $d->wallet?->name }}{{ $d->notes ? ' ('.$d->notes.')' : '' }}</li>@endforeach
            </ul>
        @endif
    </section>
</div>
@endsection
