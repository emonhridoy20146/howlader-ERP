@php
    $typeClass = match ($row['type']) {
        'credit' => 'bg-amber-100 text-amber-800',
        'installment' => 'bg-indigo-100 text-indigo-800',
        default => 'bg-slate-100 text-slate-700',
    };
    $stateClass = match ($row['state']) {
        'paid' => 'text-emerald-700',
        'overdue' => 'text-rose-700',
        'due' => 'text-amber-700',
        default => 'text-slate-500',
    };
@endphp
<span class="flex flex-wrap items-center gap-1.5">
    <span class="rounded px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide {{ $typeClass }}">{{ $row['type_label'] }}</span>
    @if ($showNumber ?? true)
        <span class="font-medium text-slate-800">{{ $row['number'] }}</span>
    @endif
    @if ($row['products'] !== '')
        <span class="text-slate-500">@if ($showNumber ?? true)· @endif{{ $row['products'] }}</span>
    @endif
</span>
<span class="mt-0.5 block font-medium {{ $stateClass }}">{{ $row['amounts'] }}</span>
