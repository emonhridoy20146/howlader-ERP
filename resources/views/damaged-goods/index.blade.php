@extends('layouts.app')
@section('title', 'Damaged goods')
@section('page-title', 'Damaged goods & complaints')
@section('content')
	@if (session('status'))
		<div class="mb-4 rounded-lg bg-amber-50 p-3 text-sm text-amber-800">{{ session('status') }}</div>
	@endif

	<div class="mb-4 grid gap-3 lg:grid-cols-3">
		<form method="get" action="{{ route('damaged-goods.index') }}" class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm lg:col-span-2">
			<div class="grid gap-3 sm:grid-cols-4">
				<label class="text-xs font-medium text-slate-600 sm:col-span-2">Branch / warehouse
					<select name="location_id" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
						<option value="0">All locations</option>
						@foreach ($locations as $loc)
							<option value="{{ $loc->id }}" @selected($filters['location_id'] === (int) $loc->id)>{{ $loc->name }} ({{ $loc->type }})</option>
						@endforeach
					</select>
				</label>
				<label class="text-xs font-medium text-slate-600">From
					<input type="date" name="from" value="{{ $filters['from'] }}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
				</label>
				<label class="text-xs font-medium text-slate-600">To
					<input type="date" name="to" value="{{ $filters['to'] }}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
				</label>
			</div>
			<div class="mt-3 flex justify-end gap-2">
				<a href="{{ route('damaged-goods.index') }}" class="rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-700 hover:bg-slate-50">Reset</a>
				<button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800">Apply</button>
			</div>
		</form>
		<form method="get" action="{{ route('damaged-goods.index') }}" class="rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
			<label class="text-xs font-medium text-slate-600">Unit history by serial
				<input type="text" name="serial" placeholder="Exact serial / IMEI" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm" required>
			</label>
			<button type="submit" class="mt-3 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm font-medium hover:bg-slate-50">Open timeline</button>
		</form>
	</div>

	<x-index-table-shell title="Damaged units on hand" :meta="$onHand->count().' units'">
		<table class="index-data-table min-w-[44rem] sm:min-w-full">
			<thead class="bg-slate-50/80 text-left text-[11px] font-semibold uppercase tracking-wide text-slate-600">
				<tr>
					<th class="px-4 py-3 sm:px-6">Location</th>
					<th class="px-4 py-3">Product</th>
					<th class="px-4 py-3">Serial</th>
					<th class="px-4 py-3"></th>
				</tr>
			</thead>
			<tbody class="divide-y divide-slate-100 text-sm">
				@forelse ($onHand as $unit)
					<tr>
						<td class="px-4 py-3 sm:px-6">{{ $unit->currentLocation?->name ?? '—' }}</td>
						<td class="px-4 py-3">{{ $unit->product?->name ?? '—' }} @if($unit->product?->model_number)<span class="text-slate-500">· {{ $unit->product->model_number }}</span>@endif</td>
						<td class="px-4 py-3 font-mono text-xs">{{ $unit->serial_number ?: $unit->manufacturer_serial }}</td>
						<td class="px-4 py-3 text-right"><a href="{{ route('damaged-goods.serial', $unit) }}" class="text-blue-600 hover:underline">Timeline</a></td>
					</tr>
				@empty
					<tr><td colspan="4" class="px-6 py-8 text-center text-slate-500">No damaged serialized units on hand.</td></tr>
				@endforelse
			</tbody>
		</table>
	</x-index-table-shell>

	<div class="mt-6">
		<x-index-table-shell title="Damage history" :meta="$history->count().' entries · '.$filters['from'].' – '.$filters['to']">
			<table class="index-data-table min-w-[60rem] sm:min-w-full">
				<thead class="bg-slate-50/80 text-left text-[11px] font-semibold uppercase tracking-wide text-slate-600">
					<tr>
						<th class="px-4 py-3 sm:px-6">When</th>
						<th class="px-4 py-3">Taken in at</th>
						<th class="px-4 py-3">Product</th>
						<th class="px-4 py-3 text-right">Qty</th>
						<th class="px-4 py-3">Source</th>
						<th class="px-4 py-3">By</th>
					</tr>
				</thead>
				<tbody class="divide-y divide-slate-100 text-sm">
					@forelse ($history as $row)
						@php
							$ret = in_array($row->reference_type, ['ReturnOrder', \App\Models\ReturnOrder::class], true) ? $returns->get((int) $row->reference_id) : null;
							$who = $actors->get((int) $row->actor_user_id);
						@endphp
						<tr>
							<td class="whitespace-nowrap px-4 py-3 text-slate-600 sm:px-6">{{ \Illuminate\Support\Carbon::parse($row->event_time)->format('M j, Y') }}</td>
							<td class="px-4 py-3">{{ $row->location?->name ?? '—' }}</td>
							<td class="px-4 py-3">{{ $row->product?->name ?? '—' }}@if ($row->serialItem) <span class="block font-mono text-[11px] text-slate-500">{{ $row->serialItem->serial_number ?: $row->serialItem->manufacturer_serial }}</span>@endif</td>
							<td class="px-4 py-3 text-right tabular-nums">{{ abs((int) $row->quantity_delta) }}</td>
							<td class="px-4 py-3">
								@if ($ret)
									<a href="{{ route('returns.show', $ret) }}" class="text-blue-600 hover:underline">{{ $ret->return_number }}</a>
									<span class="block text-[11px] text-slate-500">{{ $ret->customer?->name ?? '—' }} · Invoice {{ $ret->salesInvoice?->invoice_number ?? '—' }} · sold at {{ $ret->branch?->name ?? '—' }}</span>
								@else
									{{ class_basename((string) $row->reference_type) ?: 'Manual' }} @if($row->reference_id)#{{ $row->reference_id }}@endif
								@endif
							</td>
							<td class="px-4 py-3 text-slate-600">{{ $who ? ($who->full_name ?: $who->name) : '—' }}</td>
						</tr>
					@empty
						<tr><td colspan="6" class="px-6 py-8 text-center text-slate-500">No damage recorded in this period.</td></tr>
					@endforelse
				</tbody>
			</table>
		</x-index-table-shell>
	</div>

	<div class="mt-6 rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
		<h2 class="text-sm font-semibold text-slate-900">Complaints / service jobs by branch</h2>
		@php $byBranch = $complaints->groupBy('branch_id'); @endphp
		@if ($byBranch->isEmpty())
			<p class="mt-2 text-sm text-slate-500">No complaints in this period.</p>
		@else
			<ul class="mt-2 grid gap-2 text-sm sm:grid-cols-2 lg:grid-cols-3">
				@foreach ($byBranch as $branchId => $rows)
					<li class="rounded-lg border border-slate-100 px-3 py-2">
						<span class="font-medium text-slate-900">{{ $locationNames[$branchId] ?? '—' }}</span>
						<span class="text-slate-500">· {{ $rows->sum('c') }} total</span>
						<span class="block text-xs text-slate-600">{{ $rows->map(fn ($r) => str_replace('_', ' ', $r->status).' '.$r->c)->implode(' · ') }}</span>
					</li>
				@endforeach
			</ul>
		@endif
	</div>
@endsection
