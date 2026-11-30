@props([
    'name',
    'label',
    'options' => [],
    'selected' => [],
    'allLabel' => 'All',
])
@php
    $selectedValues = array_values(array_map('strval', (array) $selected));
@endphp
{{-- Multi-select as a dropdown list of checkboxes. The checkboxes are real
     inputs named "{name}[]", so the form submits exactly as before. --}}
<div
    class="relative"
    x-data="{
        open: false,
        labels: @js(array_map('strval', $options)),
        picked: @js($selectedValues),
        get summary() {
            if (this.picked.length === 0) return @js($allLabel);
            if (this.picked.length <= 2) return this.picked.map((v) => this.labels[v] ?? v).join(', ');
            return this.picked.length + ' selected';
        },
    }"
    @click.outside="open = false"
    @keydown.escape="open = false"
>
    <span class="text-xs font-semibold uppercase tracking-wide text-slate-500">{{ $label }}</span>
    <button type="button" @click="open = !open" class="mt-1 flex w-full items-center justify-between rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm focus:border-emerald-500 focus:outline-none focus:ring-1 focus:ring-emerald-500" :class="open ? 'ring-1 ring-emerald-500 border-emerald-500' : ''" :aria-expanded="open ? 'true' : 'false'">
        <span class="truncate" :class="picked.length ? 'text-slate-800' : 'text-slate-500'" x-text="summary"></span>
        <svg class="h-4 w-4 shrink-0 text-slate-400 transition-transform" :class="open ? 'rotate-180' : ''" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
        </svg>
    </button>
    <div x-show="open" x-cloak x-transition.opacity.duration.100ms class="absolute z-50 mt-1 max-h-60 w-full overflow-auto rounded-lg border border-slate-200 bg-white py-1 shadow-lg overscroll-contain">
        @foreach ($options as $value => $text)
            {{-- "!" undoes the filter drawer's blanket input/label styles (full-width, padded, block). --}}
            <label class="!mb-0 !flex cursor-pointer items-center gap-2.5 px-3 py-2 !text-sm !font-normal text-slate-800 hover:bg-slate-50">
                <input type="checkbox" name="{{ $name }}[]" value="{{ $value }}" x-model="picked" @checked(in_array((string) $value, $selectedValues, true)) class="!m-0 !h-4 !w-4 shrink-0 !rounded !border-slate-300 !bg-white !p-0 text-indigo-600 focus:ring-indigo-500">
                <span>{{ $text }}</span>
            </label>
        @endforeach
        <div class="mt-1 border-t border-slate-100 px-3 pt-1.5 pb-1" x-show="picked.length">
            <button type="button" class="inline-flex items-center gap-1 rounded px-1 py-0.5 text-xs font-medium text-rose-600 hover:bg-rose-50 hover:text-rose-700" @click="picked = []">
                <svg class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
                </svg>
                Clear
            </button>
        </div>
    </div>
</div>
