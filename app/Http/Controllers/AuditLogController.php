<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

/**
 * Admin-only history of who did what, read from audit_logs.
 */
class AuditLogController extends Controller
{
    /**
     * Category => action prefixes / exact actions. Checked in order; the first
     * match wins, so the specific payment rules sit before generic "sales".
     */
    public const CATEGORIES = [
        'payments' => ['label' => 'Payments', 'like' => ['sales_invoice.payment%', 'sales_invoice.historical_payment%', 'sales_invoice.debt_writeoff%']],
        'sales' => ['label' => 'Sales & invoices', 'like' => ['sales_invoice.%']],
        'purchase' => ['label' => 'Purchase & receiving', 'like' => ['purchase_order.%', 'goods_receipt.%']],
        'stock' => ['label' => 'Stock transfers', 'like' => ['transfer.%']],
        'returns' => ['label' => 'Returns & complaints', 'like' => ['return_order.%', 'service_job.%']],
        'products' => ['label' => 'Products & prices', 'like' => ['product.%']],
        'access' => ['label' => 'Users & roles', 'like' => ['user.%', 'role.%']],
        'login' => ['label' => 'Login & logout', 'like' => ['auth.%']],
    ];

    public const PRESETS = [
        'today' => 'Today',
        'yesterday' => 'Yesterday',
        'this_week' => 'This week',
        'last_7' => 'Last 7 days',
        'this_month' => 'This month',
        'last_month' => 'Last month',
        'custom' => 'Custom range',
    ];

    public function index(Request $request): View
    {
        abort_unless($request->user()?->isAdmin(), 403);

        $filters = [
            'preset' => array_key_exists((string) $request->input('preset'), self::PRESETS) ? (string) $request->input('preset') : 'last_7',
            'from' => (string) $request->input('from', ''),
            'to' => (string) $request->input('to', ''),
            'category' => array_key_exists((string) $request->input('category'), self::CATEGORIES) ? (string) $request->input('category') : '',
            'user_id' => (int) $request->input('user_id', 0),
            'q' => trim((string) $request->input('q', '')),
        ];

        [$from, $to] = $this->range($filters);

        $logs = AuditLog::query()
            ->whereBetween('created_at', [$from, $to])
            ->when($filters['category'] !== '', function ($q) use ($filters): void {
                $patterns = self::CATEGORIES[$filters['category']]['like'];
                $q->where(function ($w) use ($patterns): void {
                    foreach ($patterns as $p) {
                        $w->orWhere('action', 'like', $p);
                    }
                });
                // Generic "sales" must not swallow the payment actions.
                if ($filters['category'] === 'sales') {
                    foreach (self::CATEGORIES['payments']['like'] as $p) {
                        $q->where('action', 'not like', $p);
                    }
                }
            })
            ->when($filters['user_id'] > 0, fn ($q) => $q->where('actor_user_id', $filters['user_id']))
            ->when($filters['q'] !== '', function ($q) use ($filters): void {
                $term = '%'.addcslashes($filters['q'], '%_\\').'%';
                $q->where(function ($w) use ($filters, $term): void {
                    $w->where('action', 'like', $term)
                        ->orWhere('after_snapshot', 'like', $term)
                        ->orWhere('before_snapshot', 'like', $term);
                    if (ctype_digit($filters['q'])) {
                        $w->orWhere('entity_id', (int) $filters['q']);
                    }
                });
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(50)
            ->withQueryString();

        $actorIds = $logs->getCollection()->pluck('actor_user_id')->filter()->unique();
        $impersonatorIds = $logs->getCollection()->map(fn ($l) => $l->after_snapshot['_impersonated_by'] ?? null)->filter()->unique();
        $people = User::query()->whereIn('id', $actorIds->merge($impersonatorIds)->unique()->all())->get()->keyBy('id');

        return view('audit-logs.index', [
            'logs' => $logs,
            'filters' => $filters,
            'from' => $from,
            'to' => $to,
            'people' => $people,
            'users' => User::query()->orderBy('name')->get(['id', 'name', 'full_name']),
            'categories' => self::CATEGORIES,
            'presets' => self::PRESETS,
        ]);
    }

    public static function categoryOf(string $action): string
    {
        foreach (self::CATEGORIES as $key => $def) {
            foreach ($def['like'] as $pattern) {
                if (str_starts_with($action, rtrim($pattern, '%'))) {
                    return $def['label'];
                }
            }
        }

        return 'Other';
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{0: Carbon, 1: Carbon}
     */
    private function range(array $filters): array
    {
        $now = now();

        return match ($filters['preset']) {
            'today' => [$now->copy()->startOfDay(), $now->copy()->endOfDay()],
            'yesterday' => [$now->copy()->subDay()->startOfDay(), $now->copy()->subDay()->endOfDay()],
            'this_week' => [$now->copy()->startOfWeek(), $now->copy()->endOfDay()],
            'this_month' => [$now->copy()->startOfMonth(), $now->copy()->endOfDay()],
            'last_month' => [$now->copy()->subMonthNoOverflow()->startOfMonth(), $now->copy()->subMonthNoOverflow()->endOfMonth()],
            'custom' => [
                $this->parseDate($filters['from'])?->startOfDay() ?? $now->copy()->subDays(6)->startOfDay(),
                $this->parseDate($filters['to'])?->endOfDay() ?? $now->copy()->endOfDay(),
            ],
            default => [$now->copy()->subDays(6)->startOfDay(), $now->copy()->endOfDay()],
        };
    }

    private function parseDate(string $value): ?Carbon
    {
        if ($value === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }
}
