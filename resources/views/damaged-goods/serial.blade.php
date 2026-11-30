@extends('layouts.app')
@section('title', 'Unit timeline')
@section('page-title', 'Unit timeline')
@section('content')
	<div class="mb-4 flex flex-wrap items-center justify-between gap-2">
		<div>
			<p class="font-mono text-lg font-semibold text-slate-900">{{ $serial->serial_number ?: $serial->manufacturer_serial }}</p>
			<p class="text-sm text-slate-600">{{ $serial->product?->name ?? '—' }} @if($serial->product?->model_number)· {{ $serial->product->model_number }}@endif · now <strong>{{ str_replace('_', ' ', (string) $serial->status) }}</strong> at <strong>{{ $serial->currentLocation?->name ?? '—' }}</strong></p>
		</div>
		<a href="{{ route('damaged-goods.index') }}" class="rounded-lg border border-slate-300 px-3 py-1.5 text-sm text-slate-700 hover:bg-slate-50">Back</a>
	</div>

	<ol class="relative space-y-3 border-l border-slate-200 pl-5">
		@forelse ($events as $e)
			@php
				$dot = match ($e['tone']) { 'in' => 'bg-emerald-500', 'out' => 'bg-rose-500', default => 'bg-sky-500' };
				$who = $e['actor_id'] ? $actors->get((int) $e['actor_id']) : null;
			@endphp
			<li class="relative">
				<span class="absolute -left-[1.62rem] top-1.5 h-2.5 w-2.5 rounded-full {{ $dot }}"></span>
				<p class="text-xs text-slate-500">{{ $e['time']?->format('M j, Y g:i A') }}</p>
				<p class="text-sm"><span class="font-semibold capitalize text-slate-900">{{ $e['kind'] }}</span> · {{ $e['where'] }}</p>
				<p class="text-xs text-slate-600">{{ $e['detail'] }}@if ($who) · by {{ $who->full_name ?: $who->name }}@endif</p>
			</li>
		@empty
			<li class="text-sm text-slate-500">No recorded movements for this unit.</li>
		@endforelse
	</ol>
@endsection
