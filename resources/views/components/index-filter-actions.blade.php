@props([
	'resetUrl',
	'submitLabel' => 'Filter',
])

<div class="flex flex-wrap items-center justify-end gap-2 border-t border-slate-200 pt-3">
	{{-- Press effect, then a spinner and "Filtering…" until the filtered page loads. --}}
	<button
		type="submit"
		x-data="{ busy: false }"
		x-init="$el.form?.addEventListener('submit', () => { busy = true })"
		@pageshow.window="busy = false"
		:class="busy ? 'bg-slate-100 cursor-wait' : ''"
		class="inline-flex items-center justify-center gap-2 rounded-lg border border-slate-300 px-3 py-2 text-sm transition hover:border-slate-400 hover:bg-slate-50 active:scale-[0.98] active:bg-slate-100"
	>
		<svg x-show="busy" x-cloak class="h-4 w-4 animate-spin text-slate-500" fill="none" viewBox="0 0 24 24" aria-hidden="true">
			<circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
			<path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"></path>
		</svg>
		<span x-text="busy ? 'Filtering…' : @js($submitLabel)">{{ $submitLabel }}</span>
	</button>
	<a href="{{ $resetUrl }}" class="rounded-lg border border-slate-300 px-3 py-2 text-sm">Reset</a>
</div>
