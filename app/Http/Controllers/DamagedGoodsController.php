<?php

namespace App\Http\Controllers;

use App\Models\Location;
use App\Models\ReturnLine;
use App\Models\ReturnOrder;
use App\Models\SerialItem;
use App\Models\ServiceJob;
use App\Models\StockLedger;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

/**
 * Admin-only: where damaged goods sit, how they got there, and the full
 * journey of a single serial across branches.
 */
class DamagedGoodsController extends Controller
{
    public function index(Request $request): View|RedirectResponse
    {
        abort_unless($request->user()?->isAdmin(), 403);

        $serialQuery = trim((string) $request->input('serial', ''));
        if ($serialQuery !== '') {
            $serial = SerialItem::query()
                ->where('serial_number', $serialQuery)
                ->orWhere('manufacturer_serial', $serialQuery)
                ->first();

            return $serial
                ? redirect()->route('damaged-goods.serial', $serial)
                : back()->with('status', 'No unit found with serial '.$serialQuery.'.');
        }

        $locationId = (int) $request->input('location_id', 0);
        $from = $this->date($request->input('from')) ?? now()->subMonths(3)->startOfDay();
        $to = $this->date($request->input('to'))?->endOfDay() ?? now()->endOfDay();

        $onHand = SerialItem::query()
            ->with(['product:id,name,sku,model_number', 'currentLocation:id,name,type'])
            ->where('status', 'damaged')
            ->when($locationId > 0, fn ($q) => $q->where('current_location_id', $locationId))
            ->orderBy('current_location_id')
            ->get();

        $history = StockLedger::query()
            ->with(['product:id,name,sku', 'location:id,name,type', 'serialItem:id,serial_number,manufacturer_serial'])
            ->where('movement_type', 'damage_out')
            ->whereBetween('event_time', [$from, $to])
            ->when($locationId > 0, fn ($q) => $q->where('location_id', $locationId))
            ->orderByDesc('event_time')
            ->limit(500)
            ->get();

        $returnIds = $history->filter(fn ($r) => in_array($r->reference_type, ['ReturnOrder', ReturnOrder::class], true))
            ->pluck('reference_id')->unique()->all();
        $returns = ReturnOrder::query()
            ->with(['branch:id,name', 'intakeBranch:id,name', 'salesInvoice:id,invoice_number', 'customer:id,name'])
            ->whereIn('id', $returnIds)
            ->get()
            ->keyBy('id');
        $actors = User::query()->whereIn('id', $history->pluck('actor_user_id')->filter()->unique())->get()->keyBy('id');

        $complaints = ServiceJob::query()
            ->selectRaw('branch_id, status, COUNT(*) as c')
            ->whereBetween('intake_date', [$from->toDateString(), $to->toDateString()])
            ->when($locationId > 0, fn ($q) => $q->where('branch_id', $locationId))
            ->groupBy('branch_id', 'status')
            ->get();

        return view('damaged-goods.index', [
            'onHand' => $onHand,
            'history' => $history,
            'returns' => $returns,
            'actors' => $actors,
            'complaints' => $complaints,
            'locations' => Location::query()->orderBy('name')->get(['id', 'name', 'type']),
            'locationNames' => Location::query()->pluck('name', 'id'),
            'filters' => ['location_id' => $locationId, 'from' => $from->toDateString(), 'to' => $to->toDateString()],
        ]);
    }

    public function serial(Request $request, SerialItem $serial): View
    {
        abort_unless($request->user()?->isAdmin(), 403);

        $serial->load(['product:id,name,sku,model_number', 'currentLocation:id,name']);
        $locationNames = Location::query()->pluck('name', 'id');

        $events = collect();

        foreach (StockLedger::query()->where('serial_item_id', $serial->id)->orderBy('event_time')->orderBy('id')->get() as $row) {
            $events->push([
                'time' => $row->event_time,
                'kind' => str_replace('_', ' ', (string) $row->movement_type),
                'where' => $locationNames[$row->location_id] ?? '—',
                'detail' => class_basename((string) $row->reference_type).($row->reference_id ? ' #'.$row->reference_id : ''),
                'actor_id' => $row->actor_user_id,
                'tone' => (int) $row->quantity_delta >= 0 ? 'in' : 'out',
            ]);
        }

        foreach (ServiceJob::query()->where('serial_item_id', $serial->id)->get() as $job) {
            $events->push([
                'time' => Carbon::parse($job->intake_date ?? $job->created_at),
                'kind' => 'complaint / service',
                'where' => $locationNames[$job->branch_id] ?? '—',
                'detail' => $job->job_number.' · '.str_replace('_', ' ', (string) $job->status).' · '.\Illuminate\Support\Str::limit((string) $job->complaint, 60),
                'actor_id' => null,
                'tone' => 'info',
            ]);
        }

        foreach (ReturnLine::query()->with('returnOrder')->where('serial_item_id', $serial->id)->get() as $line) {
            $ret = $line->returnOrder;
            if (! $ret) {
                continue;
            }
            $events->push([
                'time' => Carbon::parse($ret->return_date ?? $ret->created_at),
                'kind' => $line->isDamaged() ? 'returned · damaged' : 'returned',
                'where' => $locationNames[$ret->intake_branch_id ?: $ret->branch_id] ?? '—',
                'detail' => $ret->return_number.' · '.$ret->status.($ret->intake_branch_id ? ' · sale branch '.($locationNames[$ret->branch_id] ?? '—') : '').($line->condition_notes ? ' · '.$line->condition_notes : ''),
                'actor_id' => $ret->created_by,
                'tone' => $line->isDamaged() ? 'out' : 'info',
            ]);
        }

        $events = $events->sortBy(fn ($e) => $e['time']?->timestamp ?? 0)->values();
        $actors = User::query()->whereIn('id', $events->pluck('actor_id')->filter()->unique())->get()->keyBy('id');

        return view('damaged-goods.serial', compact('serial', 'events', 'actors'));
    }

    private function date(mixed $value): ?Carbon
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }
}
