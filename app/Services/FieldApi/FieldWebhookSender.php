<?php

namespace App\Services\FieldApi;

use App\Models\FieldWebhookEvent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends field_webhook_events to FIELD_WEBHOOK_URL.
 *
 * Body {id, type, occurredAt, ...ids}; headers X-Field-Event-Id, X-Field-Timestamp (unix seconds) and
 * X-Field-Signature: sha256=<hex HMAC-SHA256(secret, timestamp + "." + rawBody)>. 5 s timeout; any 2xx = sent.
 * Each attempt first claims the row (attempts + 1, next_attempt_at moved forward), so the immediate send and
 * the scheduler never send the same row at the same time. Never throws.
 */
final class FieldWebhookSender
{
    public function configured(): bool
    {
        return FieldWebhookRecorder::enabled()
            && trim((string) config('field_api.webhook.url')) !== ''
            && (string) config('field_api.webhook.secret') !== '';
    }

    /**
     * First try for events just recorded (after the response). Stops at the first failure so a down
     * endpoint costs at most one timeout per request; the scheduler retries the rest.
     *
     * @param  list<string>  $ids
     */
    public function sendIds(array $ids): void
    {
        foreach ($ids as $id) {
            if ($this->attempt((string) $id) === false) {
                return;
            }
        }
    }

    /**
     * Send every due event (oldest first).
     *
     * @return array{sent: int, failed: int}
     */
    public function dispatchDue(int $limit = 500): array
    {
        $result = ['sent' => 0, 'failed' => 0];
        if (! $this->configured()) {
            return $result;
        }

        $ids = FieldWebhookEvent::query()
            ->whereNull('sent_at')
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()->format('Y-m-d H:i:s.u')))
            ->where('created_at', '>=', $this->oldestRetried()->format('Y-m-d H:i:s.u'))
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit(max(1, $limit))
            ->pluck('id');

        foreach ($ids as $id) {
            $ok = $this->attempt((string) $id);
            if ($ok === true) {
                $result['sent']++;
            } elseif ($ok === false) {
                $result['failed']++;
            }
        }

        return $result;
    }

    /** Delete sent events, and unsent ones that were given up, older than the retention window. */
    public function prune(): int
    {
        $before = now()->subDays(max(1, (int) config('field_api.webhook.retention_days', 7)))->format('Y-m-d H:i:s.u');

        return FieldWebhookEvent::query()->whereNotNull('sent_at')->where('sent_at', '<', $before)->delete()
            + FieldWebhookEvent::query()->whereNull('sent_at')->where('created_at', '<', $before)->delete();
    }

    /** @return bool|null true = sent, false = failed (will be retried), null = not attempted */
    public function attempt(string $id): ?bool
    {
        try {
            if (! $this->configured()) {
                return null;
            }

            $event = FieldWebhookEvent::query()->find($id);
            if ($event === null || $event->sent_at !== null) {
                return null;
            }
            if ($event->next_attempt_at !== null && $event->next_attempt_at->isFuture()) {
                return null;
            }
            if ($event->created_at !== null && $event->created_at->lt($this->oldestRetried())) {
                return null;
            }

            $attempts = (int) $event->attempts;
            $backoff = array_values((array) config('field_api.webhook.backoff_seconds', [60, 300, 900, 3600]));
            $wait = (int) ($backoff[min($attempts, count($backoff) - 1)] ?? 3600);

            $claimed = FieldWebhookEvent::query()
                ->whereKey($event->id)
                ->whereNull('sent_at')
                ->where('attempts', $attempts)
                ->update([
                    'attempts' => $attempts + 1,
                    'next_attempt_at' => now()->addSeconds($wait)->format('Y-m-d H:i:s.u'),
                ]);
            if ($claimed !== 1) {
                return null;
            }

            $event->refresh();
            [$raw, $headers] = $this->signedRequest($event);

            $error = null;
            try {
                $timeout = (int) config('field_api.webhook.timeout_seconds', 5);
                $response = Http::timeout($timeout)
                    ->connectTimeout($timeout)
                    ->withHeaders($headers)
                    ->withBody($raw, 'application/json')
                    ->post((string) config('field_api.webhook.url'));

                if ($response->successful()) {
                    FieldWebhookEvent::query()->whereKey($event->id)->update([
                        'sent_at' => now()->format('Y-m-d H:i:s.u'),
                        'last_error' => null,
                    ]);

                    return true;
                }
                $error = 'HTTP '.$response->status();
            } catch (Throwable $e) {
                $error = class_basename($e).': '.$e->getMessage();
            }

            FieldWebhookEvent::query()->whereKey($event->id)->update(['last_error' => mb_substr($error, 0, 1000)]);

            return false;
        } catch (Throwable $e) {
            try {
                Log::warning('field-webhook: send failed for '.$id.': '.$e->getMessage());
            } catch (Throwable) {
            }

            return null;
        }
    }

    /**
     * @return array{0: string, 1: array<string, string>} raw JSON body and headers
     */
    public function signedRequest(FieldWebhookEvent $event, ?int $timestamp = null): array
    {
        $raw = (string) json_encode($event->toBody(), JSON_UNESCAPED_SLASHES);
        $ts = (string) ($timestamp ?? now()->getTimestamp());

        return [$raw, [
            'Content-Type' => 'application/json',
            'X-Field-Event-Id' => (string) $event->id,
            'X-Field-Timestamp' => $ts,
            'X-Field-Signature' => 'sha256='.self::signature((string) config('field_api.webhook.secret'), $ts, $raw),
        ]];
    }

    public static function signature(string $secret, string $timestamp, string $rawBody): string
    {
        return hash_hmac('sha256', $timestamp.'.'.$rawBody, $secret);
    }

    private function oldestRetried(): Carbon
    {
        return now()->subHours(max(1, (int) config('field_api.webhook.max_age_hours', 24)));
    }
}
