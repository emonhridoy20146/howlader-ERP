<!doctype html>
<html>
<head>
    <meta charset="utf-8">
    <title>{{ $title }}</title>
    <style>
        body { font-family: DejaVu Sans, Arial, sans-serif; font-size: 9px; color: #0f172a; margin: 12px; }
        h1 { font-size: 15px; margin: 0 0 2px; }
        p.meta { margin: 0 0 8px; color: #475569; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 1px solid #cbd5e1; padding: 3px 4px; }
        th { background: #f1f5f9; text-align: left; }
        td.n { text-align: right; white-space: nowrap; }
        tfoot td { font-weight: bold; }
        .sign { margin-top: 28px; display: flex; gap: 60px; }
        @media print { .noprint { display: none; } }
    </style>
</head>
<body>
@php $n = fn ($v) => number_format((float) $v, 2); $d = fn ($v) => rtrim(rtrim(number_format((float) $v, 1), '0'), '.'); @endphp
@unless ($forPdf)<button class="noprint" onclick="window.print()">Print</button>@endunless
<h1>{{ config('app.name') }} — {{ $title }}</h1>
<p class="meta">Status: {{ $run->status }} · {{ $lines->count() }} employee(s) · per-day rate = gross ÷ 30 · printed {{ now()->format('d M Y H:i') }}</p>
<table>
    <thead>
        <tr>
            <th>Code</th><th>Employee</th><th>Basic</th><th>House</th><th>Medical</th><th>Transport</th><th>Mobile</th><th>Other</th>
            <th>Gross</th><th>Per day</th><th>Absent</th><th>Half</th><th>Late days</th><th>Not empl.</th><th>Deductions</th>
            <th>Off-day pay</th><th>Perf. bonus</th><th>OT bonus</th><th>Advance out.</th><th>Advance ded.</th><th>Net</th><th>Signature</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($lines as $l)
            <tr>
                <td>{{ $l->employee?->employee_code }}</td><td>{{ $l->employee?->fullName() }}</td>
                <td class="n">{{ $n($l->basic_salary) }}</td><td class="n">{{ $n($l->house_rent_allowance) }}</td>
                <td class="n">{{ $n($l->medical_allowance) }}</td><td class="n">{{ $n($l->transport_allowance) }}</td>
                <td class="n">{{ $n($l->mobile_allowance) }}</td><td class="n">{{ $n($l->other_allowance) }}</td>
                <td class="n">{{ $n($l->gross_salary) }}</td><td class="n">{{ $n($l->per_day_rate) }}</td>
                <td class="n">{{ $d($l->absent_days) }}</td><td class="n">{{ $d($l->half_days) }}</td>
                <td class="n">{{ $d($l->small_late_deduction_days) }}</td><td class="n">{{ $d($l->not_employed_days) }}</td>
                <td class="n">{{ $n($l->deductions_applied) }}{{ $l->deductions_capped ? ' (capped)' : '' }}</td>
                <td class="n">{{ $n($l->off_day_pay) }}</td><td class="n">{{ $n($l->performance_bonus) }}</td><td class="n">{{ $n($l->overtime_bonus) }}</td>
                <td class="n">{{ $n($l->advance_outstanding) }}</td><td class="n">{{ $n($l->advance_deduction) }}</td>
                <td class="n"><strong>{{ $n($l->net_salary) }}</strong></td><td style="width: 60px"></td>
            </tr>
        @endforeach
    </tbody>
    <tfoot>
        <tr>
            <td colspan="8">Total</td>
            <td class="n">{{ $n($lines->sum('gross_salary')) }}</td><td colspan="5"></td>
            <td class="n">{{ $n($lines->sum('deductions_applied')) }}</td>
            <td class="n">{{ $n($lines->sum('off_day_pay')) }}</td><td class="n">{{ $n($lines->sum('performance_bonus')) }}</td>
            <td class="n">{{ $n($lines->sum('overtime_bonus')) }}</td><td></td>
            <td class="n">{{ $n($lines->sum('advance_deduction')) }}</td><td class="n">{{ $n($lines->sum('net_salary')) }}</td><td></td>
        </tr>
    </tfoot>
</table>
<div class="sign"><span>Prepared by ____________</span><span>Checked by ____________</span><span>Approved by ____________</span></div>
</body>
</html>
