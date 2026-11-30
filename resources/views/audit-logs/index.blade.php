@extends('layouts.app')
@section('title', 'Audit log')
@section('page-title', 'Audit log')
@section('content')
	@php
		$entityLabel = function ($log) {
			$type = class_basename((string) $log->entity_type);
			return match ($type) {
				'SalesInvoice' => 'Invoice',
				'PurchaseOrder' => 'Purchase order',
				'GoodsReceipt' => 'Goods receipt',
				'StockTransfer' => 'Transfer',
				'ReturnOrder' => 'Return',
				default => \Illuminate\Support\Str::headline($type),
			};
		};
		$entityUrl = function ($log) {
			$type = class_basename((string) $log->entity_type);
			$id = (int) $log->entity_id;
			if ($id <= 0) {
				return null;
			}
			return match ($type) {
				'SalesInvoice' => route('sales.invoices.show', $id),
				'PurchaseOrder' => route('purchase-orders.show', $id),
				'GoodsReceipt' => route('goods-receipts.show', $id),
				'Product' => route('products.show', $id),
				default => null,
			};
		};
		$fmt = function ($v) {
			if (is_bool($v)) return $v ? 'yes' : 'no';
			if ($v === null || $v === '') return '—';
			if (is_array($v)) return \Illuminate\Support\Str::limit(json_encode($v, JSON_UNESCAPED_UNICODE), 80);
			return \Illuminate\Support\Str::limit((string) $v, 80);
		};
		$personName = fn ($u) => $u ? ($u->full_name ?: $u->name) : 'System';
	@endphp

	<form method="get" action="{{ route('audit-logs.index') }}" class="mb-4 rounded-xl border border-slate-200 bg-white p-4 shadow-sm" x-data="{ preset: @js($filters['preset']) }">
		<div class="flex flex-wrap gap-1.5">
			@foreach ($presets as $key => $label)
				<label class="cursor-pointer">
					<input type="radio" name="preset" value="{{ $key }}" x-model="preset" class="peer sr-only" @checked($filters['preset'] === $key) @if($key !== 'custom') onchange="this.form.submit()" @endif>
					<span class="inline-flex rounded-full border px-3 py-1 text-xs font-medium transition peer-checked:border-slate-900 peer-checked:bg-slate-900 peer-checked:text-white border-slate-300 text-slate-700 hover:bg-slate-50">{{ $label }}</span>
				</label>
			@endforeach
		</div>
		<div class="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
			<div x-show="preset === 'custom'" x-cloak class="lg:col-span-2 grid grid-cols-2 gap-2">
				<label class="text-xs font-medium text-slate-600">From
					<input type="date" name="from" value="{{ $filters['from'] }}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
				</label>
				<label class="text-xs font-medium text-slate-600">To
					<input type="date" name="to" value="{{ $filters['to'] }}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
				</label>
			</div>
			<label class="text-xs font-medium text-slate-600">Category
				<select name="category" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
					<option value="">All categories</option>
					@foreach ($categories as $key => $def)
						<option value="{{ $key }}" @selected($filters['category'] === $key)>{{ $def['label'] }}</option>
					@endforeach
				</select>
			</label>
			<label class="text-xs font-medium text-slate-600">Staff
				<select name="user_id" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
					<option value="0">Everyone</option>
					@foreach ($users as $u)
						<option value="{{ $u->id }}" @selected($filters['user_id'] === (int) $u->id)>{{ $u->full_name ?: $u->name }}</option>
					@endforeach
				</select>
			</label>
			<label class="text-xs font-medium text-slate-600">Search
				<input type="text" name="q" value="{{ $filters['q'] }}" placeholder="Invoice no., PO no., record id…" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm">
			</label>
		</div>
		<div class="mt-3 flex items-center justify-between gap-2">
			<p class="text-xs text-slate-500">{{ $from->format('M j, Y') }} – {{ $to->format('M j, Y') }} · {{ $logs->total() }} events</p>
			<div class="flex gap-2">
				<a href="{{ route('audit-logs.index') }}" class="rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-700 hover:bg-slate-50">Reset</a>
				<button type="submit" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800">Apply</button>
			</div>
		</div>
	</form>

	<x-index-table-shell title="Activity" :meta="$logs->total().' events'">
		<table class="index-data-table min-w-[56rem] sm:min-w-full">
			<thead class="bg-slate-50/80 text-left text-[11px] font-semibold uppercase tracking-wide text-slate-600">
				<tr>
					<th class="px-4 py-3 sm:px-6">When</th>
					<th class="px-4 py-3">Staff</th>
					<th class="px-4 py-3">Category</th>
					<th class="px-4 py-3">Action</th>
					<th class="px-4 py-3">Record</th>
					<th class="px-4 py-3">Changes</th>
				</tr>
			</thead>
			<tbody class="divide-y divide-slate-100 text-sm">
				@forelse ($logs as $log)
					@php
						$before = is_array($log->before_snapshot) ? $log->before_snapshot : [];
						$after = is_array($log->after_snapshot) ? $log->after_snapshot : [];
						$impersonator = isset($after['_impersonated_by']) ? $people->get((int) $after['_impersonated_by']) : null;
						unset($after['_impersonated_by']);
						$keys = array_values(array_unique(array_merge(array_keys($before), array_keys($after))));
						$url = $entityUrl($log);
					@endphp
					<tr class="align-top">
						<td class="whitespace-nowrap px-4 py-3 text-slate-600 sm:px-6">{{ $log->created_at?->format('M j, Y g:i A') }}</td>
						<td class="whitespace-nowrap px-4 py-3">
							<span class="font-medium text-slate-900">{{ $personName($people->get((int) $log->actor_user_id)) }}</span>
							@if ($impersonator)
								<span class="block text-[11px] text-rose-700">via {{ $personName($impersonator) }} (impersonating)</span>
							@endif
							@if ($log->ip_address)
								<span class="block text-[11px] text-slate-400">{{ $log->ip_address }}</span>
							@endif
						</td>
						<td class="whitespace-nowrap px-4 py-3 text-slate-600">{{ \App\Http\Controllers\AuditLogController::categoryOf((string) $log->action) }}</td>
						<td class="whitespace-nowrap px-4 py-3 font-medium text-slate-800">{{ \Illuminate\Support\Str::of((string) $log->action)->afterLast('.')->replace('_', ' ')->ucfirst() }}</td>
						<td class="whitespace-nowrap px-4 py-3">
							@if ($url)
								<a href="{{ $url }}" class="text-blue-600 hover:underline">{{ $entityLabel($log) }} #{{ $log->entity_id }}</a>
							@else
								<span class="text-slate-700">{{ $entityLabel($log) }}@if((int) $log->entity_id > 0) #{{ $log->entity_id }}@endif</span>
							@endif
						</td>
						<td class="px-4 py-3">
							@if ($keys === [])
								<span class="text-slate-400">—</span>
							@else
								<ul class="space-y-0.5 text-xs">
									@foreach (array_slice($keys, 0, 8) as $k)
										@php
											$b = array_key_exists($k, $before) ? $before[$k] : null;
											$a = array_key_exists($k, $after) ? $after[$k] : null;
										@endphp
										<li>
											<span class="text-slate-500">{{ \Illuminate\Support\Str::headline($k) }}:</span>
											@if (array_key_exists($k, $before) && array_key_exists($k, $after) && $b != $a)
												<span class="text-rose-700 line-through">{{ $fmt($b) }}</span> → <span class="font-medium text-emerald-700">{{ $fmt($a) }}</span>
											@else
												<span class="text-slate-800">{{ $fmt(array_key_exists($k, $after) ? $a : $b) }}</span>
											@endif
										</li>
									@endforeach
									@if (count($keys) > 8)
										<li class="text-slate-400">+{{ count($keys) - 8 }} more fields</li>
									@endif
								</ul>
							@endif
						</td>
					</tr>
				@empty
					<tr><td colspan="6" class="px-6 py-10 text-center text-sm text-slate-500">No activity in this period.</td></tr>
				@endforelse
			</tbody>
		</table>
	</x-index-table-shell>

	<div class="mt-4">{{ $logs->links() }}</div>
@endsection
