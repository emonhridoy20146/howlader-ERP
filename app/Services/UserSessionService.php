<?php

namespace App\Services;

use App\Models\User;
use App\Support\UserAgentSummary;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Reads and ends a user's browser sessions. Only works with the "database"
 * session driver; with any other driver the list is empty and "log out
 * everywhere" falls back to the current device (plus the remember-token cycle).
 *
 * Raw session IDs are bearer secrets, so they never leave this class.
 */
class UserSessionService
{
    /** How long a "you were signed out from another device" notice waits for its device. */
    private const NOTICE_TTL_HOURS = 24;

    private const NOTICE_KEY_PREFIX = 'remote-logout-notice:';

    public function supported(): bool
    {
        return config('session.driver') === 'database';
    }

    /**
     * Active sessions for the user, current device first, then most recent.
     *
     * @return list<array{browser: string, platform: string, device: string, ip_address: ?string, last_active: string, is_current: bool}>
     */
    public function activeSessions(User $user, string $currentSessionId): array
    {
        if (! $this->supported()) {
            return [];
        }

        $since = now()->subMinutes((int) config('session.lifetime'))->getTimestamp();

        return $this->table()
            ->where('user_id', $user->getAuthIdentifier())
            ->where('last_activity', '>=', $since)
            ->orderByDesc('last_activity')
            ->get(['id', 'ip_address', 'user_agent', 'last_activity'])
            ->map(function (object $row) use ($currentSessionId): array {
                $isCurrent = hash_equals((string) $row->id, $currentSessionId);

                return UserAgentSummary::parse($row->user_agent) + [
                    'ip_address' => $row->ip_address,
                    'last_active' => $isCurrent
                        ? 'Active now'
                        : 'Active '.Carbon::createFromTimestamp((int) $row->last_activity)->diffForHumans(),
                    'is_current' => $isCurrent,
                ];
            })
            ->sortByDesc('is_current')
            ->values()
            ->all();
    }

    /**
     * Deletes every session row the user owns (all devices) and leaves a
     * one-time notice for the other devices' login page.
     */
    public function endAllSessions(User $user, string $currentSessionId): void
    {
        if (! $this->supported()) {
            return;
        }

        $query = $this->table()->where('user_id', $user->getAuthIdentifier());

        $otherIds = (clone $query)->where('id', '!=', $currentSessionId)->pluck('id');
        foreach ($otherIds as $id) {
            Cache::put($this->noticeKey((string) $id), true, now()->addHours(self::NOTICE_TTL_HOURS));
        }

        $query->delete();
    }

    /**
     * True once for a device whose session was ended from another device.
     */
    public function pullRemoteLogoutNotice(string $sessionId): bool
    {
        if ($sessionId === '') {
            return false;
        }

        return (bool) Cache::pull($this->noticeKey($sessionId), false);
    }

    private function noticeKey(string $sessionId): string
    {
        return self::NOTICE_KEY_PREFIX.hash('sha256', $sessionId);
    }

    private function table(): \Illuminate\Database\Query\Builder
    {
        /** @var ConnectionInterface $connection */
        $connection = DB::connection(config('session.connection'));

        return $connection->table(config('session.table', 'sessions'));
    }
}
