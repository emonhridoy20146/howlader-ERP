@extends('layouts.app')

@section('title', 'Salary components')
@section('page-title', 'HR · Salary components (payroll v2)')

@section('content')
@php
    $card = 'rounded-2xl bg-white p-5 shadow-sm ring-1 ring-slate-200';
    $cols = \App\Models\EmployeeSalaryStructure::COMPONENTS;
    $in = 'w-24 rounded-lg border border-slate-300 px-2 py-1 text-right text-sm';
@endphp
<div class="space-y-5">
    @include('hr.payroll-v2._nav')
    <section class="{{ $card }}">
        <p class="text-sm text-slate-600">Gross = the six components. Per-day rate = gross ÷ 30. Employees without saved components use their pay scale (mobile 0) until saved here. Off-day rate pays each off-day duty (default {{ (int) config('hr_attendance.off_day_duty_rate_default') }}).</p>
        <div class="mt-3 overflow-x-auto">
            <table class="min-w-full whitespace-nowrap text-sm">
                <thead class="bg-slate-50 text-left text-xs font-semibold uppercase text-slate-600">
                    <tr><th class="px-2 py-2">Employee</th>@foreach ($cols as $label)<th class="px-2 py-2 text-right">{{ $label }}</th>@endforeach
                        <th class="px-2 py-2 text-right">Gross</th><th class="px-2 py-2 text-right">Off-day rate</th><th></th></tr>
                </thead>
                <tbody>
                    @foreach ($employees as $e)
                        @php $c = $components[$e->id]; @endphp
                        <tr class="border-b border-slate-100">
                            <td class="px-2 py-2"><p class="font-medium">{{ $e->fullName() }}</p>
                                <p class="text-xs text-slate-500">{{ $e->employee_code }}{{ $hasStructure->has($e->id) ? '' : ' · from pay scale' }}</p></td>
                            @if ($canEdit)
                                @foreach ($cols as $key => $label)
                                    <td class="px-2 py-2 text-right"><input form="structure-{{ $e->id }}" type="number" step="0.01" min="0" name="{{ $key }}" value="{{ $c[$key] }}" class="{{ $in }}" required></td>
                                @endforeach
                                <td class="px-2 py-2 text-right font-semibold tabular-nums">{{ number_format(array_sum($c), 2) }}</td>
                                <td class="px-2 py-2 text-right"><input form="structure-{{ $e->id }}" type="number" step="0.01" min="0" name="off_day_rate" value="{{ $rates[$e->id] }}" class="{{ $in }}"></td>
                                <td class="px-2 py-2">
                                    <form id="structure-{{ $e->id }}" method="post" action="{{ route('hr.payroll.structures.update', $e) }}">@csrf @method('PUT')
                                        <button class="rounded-lg border border-slate-300 px-2 py-1 text-xs">Save</button></form>
                                </td>
                            @else
                                @foreach ($cols as $key => $label)<td class="px-2 py-2 text-right tabular-nums">{{ number_format($c[$key], 2) }}</td>@endforeach
                                <td class="px-2 py-2 text-right font-semibold tabular-nums">{{ number_format(array_sum($c), 2) }}</td>
                                <td class="px-2 py-2 text-right tabular-nums">{{ number_format($rates[$e->id], 2) }}</td><td></td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
</div>
@endsection
