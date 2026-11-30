<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Support\UserImpersonation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Writes one audit_logs row. A logging failure is reported to the app log and
 * never stops the business action that triggered it.
 */
class AuditLogger
{
    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public function record(string $action, Model|string $entity, ?array $before = null, ?array $after = null, ?int $entityId = null): void
    {
        try {
            $after = $after ?? [];
            $impersonatorId = $this->impersonatorId();
            if ($impersonatorId !== null) {
                $after['_impersonated_by'] = $impersonatorId;
            }

            AuditLog::create([
                'actor_user_id' => auth()->id(),
                'action' => $action,
                'entity_type' => $entity instanceof Model ? $entity::class : $entity,
                'entity_id' => $entity instanceof Model ? (int) $entity->getKey() : (int) ($entityId ?? 0),
                'before_snapshot' => $before,
                'after_snapshot' => $after === [] ? null : $after,
                'ip_address' => request()?->ip(),
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            Log::warning('Audit log write failed', ['action' => $action, 'error' => $e->getMessage()]);
        }
    }

    private function impersonatorId(): ?int
    {
        try {
            return UserImpersonation::impersonatorId();
        } catch (Throwable) {
            return null;
        }
    }
}
