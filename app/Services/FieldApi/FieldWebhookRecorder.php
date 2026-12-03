<?php

namespace App\Services\FieldApi;

use App\Models\FieldWebhookEvent;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Records change notices for the field system into field_webhook_events.
 *
 * - Does nothing unless FIELD_WEBHOOK_ENABLED=true.
 * - Stores only after the surrounding DB transaction commits (nothing on rollback).
 * - Coalesces repeated changes to the same record (type + main id) into one unsent row.
 * - Tries to send the stored rows once the response has gone out (terminating callback);
 *   `field-webhook:dispatch` retries the rest.
 * - Never throws: a problem here is logged and the ERP request carries on unchanged.
 */
final class FieldWebhookRecorder
{
    /** @var array<string, true> event ids to try right after the response */
    private array $toSend = [];

    private bool $terminatingRegistered = false;

    /** @var array<int, true> inbound payment ids created in this process (their first allocations are not "reallocations") */
    private array $createdPaymentIds = [];

    public static function enabled(): bool
    {
        return (bool) config('field_api.webhook.enabled', false);
    }

    /**
     * Ids, plus the allowed string fields of FieldWebhookEvent::STRING_FIELDS (`date`, `channel`), or a closure run
     * after commit that returns them (null = skip).
     *
     * @param  array<string, int|string|null>|Closure(): (array<string, int|string|null>|null)  $ids
     */
    public function record(string $type, array|Closure $ids): void
    {
        if (! self::enabled()) {
            return;
        }

        try {
            DB::afterCommit(function () use ($type, $ids): void {
                try {
                    $resolved = $ids instanceof Closure ? $ids() : $ids;
                    if (is_array($resolved)) {
                        $this->store($type, $resolved);
                    }
                } catch (Throwable $e) {
                    $this->logFailure($type, $e);
                }
            });
        } catch (Throwable $e) {
            $this->logFailure($type, $e);
        }
    }

    public function markPaymentCreated(int $paymentId): void
    {
        $this->createdPaymentIds[$paymentId] = true;
    }

    public function paymentCreatedHere(int $paymentId): bool
    {
        return isset($this->createdPaymentIds[$paymentId]);
    }

    /** @param array<string, int|string|null> $ids */
    private function store(string $type, array $ids): void
    {
        if (! self::enabled()) {
            return;
        }

        $clean = [];
        foreach (FieldWebhookEvent::ID_FIELDS as $field) {
            if (isset($ids[$field]) && (int) $ids[$field] > 0) {
                $clean[$field] = (int) $ids[$field];
            }
        }

        $mainField = self::mainIdFieldFor($type, $clean);
        $mainId = $clean[$mainField] ?? null;
        if ($mainId === null) {
            return;
        }

        // hr_settings.changed is keyed by branch or by employee; keep the two apart.
        $dedupeKey = $type.'|'.($mainField === self::mainIdField($type) ? '' : $mainField.':').$mainId;
        $strings = FieldWebhookEvent::cleanStrings($ids);
        // A correction names its day: corrections of different days are not merged into one notice.
        if (isset($strings['date'])) {
            $dedupeKey .= '|'.$strings['date'];
        }
        $clean += $strings;
        $now = now();
        $payload = ['occurredAt' => $now->copy()->utc()->format('Y-m-d\TH:i:s.v\Z')] + $clean;
        $window = max(0, (int) config('field_api.webhook.coalesce_seconds', 10));

        if ($window > 0) {
            $existing = FieldWebhookEvent::query()
                ->where('dedupe_key', $dedupeKey)
                ->whereNull('sent_at')
                ->where('attempts', 0)
                ->where('created_at', '>=', $now->copy()->subSeconds($window))
                ->orderByDesc('created_at')
                ->first();

            if ($existing !== null) {
                // Keep ids already known (e.g. branch), add new ones; move it to "now" so /changes lists it again.
                $merged = ['occurredAt' => $payload['occurredAt']] + $clean + array_diff_key((array) $existing->payload, ['occurredAt' => true]);
                $updated = FieldWebhookEvent::query()
                    ->whereKey($existing->id)
                    ->whereNull('sent_at')
                    ->where('attempts', 0)
                    ->update([
                        'payload' => json_encode($merged, JSON_UNESCAPED_SLASHES),
                        'created_at' => $now->format('Y-m-d H:i:s.u'),
                        'next_attempt_at' => $now->format('Y-m-d H:i:s.u'),
                    ]);
                if ($updated === 1) {
                    $this->queueSend((string) $existing->id);

                    return;
                }
            }
        }

        $event = FieldWebhookEvent::query()->create([
            'type' => $type,
            'dedupe_key' => $dedupeKey,
            'payload' => $payload,
            'attempts' => 0,
            'next_attempt_at' => $now,
            'created_at' => $now,
        ]);

        $this->queueSend((string) $event->id);
    }

    public static function mainIdField(string $type): string
    {
        return match (strstr($type, '.', true)) {
            'customer' => 'customerId',
            'payment' => 'paymentId',
            'employee', 'attendance', 'payroll' => 'employeeId',
            'hr_settings' => 'branchId',
            default => 'salesInvoiceId',
        };
    }

    /**
     * hr_settings.changed for one employee's override is keyed by employeeId (its branchId is context only).
     *
     * @param  array<string, int>  $ids
     */
    public static function mainIdFieldFor(string $type, array $ids): string
    {
        if ($type === 'hr_settings.changed' && isset($ids['employeeId'])) {
            return 'employeeId';
        }

        return self::mainIdField($type);
    }

    private function queueSend(string $eventId): void
    {
        $this->toSend[$eventId] = true;

        if ($this->terminatingRegistered) {
            return;
        }
        $this->terminatingRegistered = true;
        app()->terminating(function (): void {
            $this->flush();
        });
    }

    /** Try every event stored by this process once (called after the response). Never throws. */
    public function flush(): void
    {
        $ids = array_keys($this->toSend);
        $this->toSend = [];
        if ($ids === []) {
            return;
        }

        try {
            app(FieldWebhookSender::class)->sendIds($ids);
        } catch (Throwable $e) {
            $this->logFailure('flush', $e);
        }
    }

    private function logFailure(string $type, Throwable $e): void
    {
        try {
            Log::warning('field-webhook: could not record '.$type.': '.$e->getMessage());
        } catch (Throwable) {
            // nothing more to do
        }
    }
}
