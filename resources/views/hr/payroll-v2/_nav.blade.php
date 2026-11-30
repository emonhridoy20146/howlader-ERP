@php $tab = 'rounded-lg border border-slate-300 px-3 py-1.5 text-sm'; @endphp
<div class="flex flex-wrap gap-2">
    <a href="{{ route('hr.payroll.index') }}" class="{{ $tab }}">Payroll sheets</a>
    <a href="{{ route('hr.payroll.structures') }}" class="{{ $tab }}">Salary components</a>
    <a href="{{ route('hr.payroll.advances') }}" class="{{ $tab }}">Advances</a>
    <a href="{{ route('hr.payroll.targets') }}" class="{{ $tab }}">Employee targets</a>
</div>
@if (session('status'))<div class="rounded-lg bg-emerald-50 p-3 text-sm text-emerald-700">{{ session('status') }}</div>@endif
@if ($errors->any())<div class="rounded-lg bg-rose-50 p-3 text-sm text-rose-700">{{ $errors->first() }}</div>@endif
