<?php

namespace App\Http\Controllers\Api\Field;

use App\Http\Controllers\Controller;
use App\Models\FieldWebhookEvent;
use App\Services\FieldApi\FieldApiError;
use App\Services\FieldApi\FieldWebhookRecorder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;

/**
 * GET /changes?since=<event id | ISO 8601 | unix seconds>&limit=: the change notices kept in
 * field_webhook_events (sent or not, oldest first), so field-api can catch up on missed webhooks.
 * Same body per event as the webhook. Events are kept 7 days. Answers 404 while FIELD_WEBHOOK_ENABLED is off.
 */
class FieldChangesController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        if (! FieldWebhookRecorder::enabled()) {
            return (new FieldApiError('NOT_FOUND', 'Not found.', 404))->toResponse();
        }

        $v = Validator::make($request->query(), [
            'since' => ['nullable', 'string', 'max:64'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:500'],
        ]);
        if ($v->fails()) {
            return (new FieldApiError('VALIDATION_FAILED', 'Invalid query.', 422, $v->errors()->toArray()))->toResponse();
        }
        $limit = (int) $request->query('limit', 200);
        $since = trim((string) $request->query('since', ''));

        $q = FieldWebhookEvent::query()->orderBy('created_at')->orderBy('id');

        if ($since !== '') {
            if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $since)) {
                $from = FieldWebhookEvent::query()->find(strtolower($since));
                if ($from === null) {
                    return (new FieldApiError('CURSOR_EXPIRED', 'That event is no longer kept; catch up with a timestamp or a delta sync.', 410))->toResponse();
                }
                $at = $from->created_at->format('Y-m-d H:i:s.u');
                $q->where(fn ($w) => $w->where('created_at', '>', $at)
                    ->orWhere(fn ($x) => $x->where('created_at', $at)->where('id', '>', $from->id)));
            } else {
                try {
                    $ts = ctype_digit($since) ? Carbon::createFromTimestamp((int) $since) : Carbon::parse($since);
                } catch (\Throwable) {
                    return (new FieldApiError('VALIDATION_FAILED', 'Invalid query.', 422, ['since' => ['since must be an event id, an ISO 8601 time or unix seconds.']]))->toResponse();
                }
                $q->where('created_at', '>', $ts->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s.u'));
            }
        }

        $rows = $q->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;
        $page = $rows->take($limit);

        return response()->json([
            'data' => $page->map(fn (FieldWebhookEvent $e) => $e->toBody())->values(),
            // next: pass as `since` for the following page / poll; null when this page is empty (keep your cursor).
            'meta' => [
                'next' => $page->isNotEmpty() ? (string) $page->last()->id : null,
                'has_more' => $hasMore,
            ],
        ]);
    }
}
