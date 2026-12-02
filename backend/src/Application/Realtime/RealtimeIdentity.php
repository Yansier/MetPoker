<?php

declare(strict_types=1);

namespace MetPoker\Application\Realtime;

use MetPoker\Application\ApplicationError;
use MetPoker\Application\Identity\IdentityRows;
use MetPoker\Application\Identity\Principal;
use MetPoker\Application\Persistence\Clock;
use MetPoker\Application\Persistence\Store;

final readonly class RealtimeIdentity
{
    public function __construct(private Store $store, private Clock $clock)
    {
    }

    public function refresh(Principal $actor): Principal
    {
        $fresh = $this->session($actor->kind, $actor->sessionId);
        if ($actor->principalId !== $fresh->principalId || $actor->playerId !== $fresh->playerId) {
            throw new ApplicationError('AUTH_REQUIRED', 401);
        }
        return $fresh;
    }

    /** Only the server may supply a session ID, for example after redeeming a bound ticket. */
    public function session(string $kind, string $sessionId): Principal
    {
        $now = $this->clock->now();
        if ($kind === 'authenticated') {
            $row = IdentityRows::liveSession($this->store, 'id', $sessionId, $now);
            if ($row !== null && $row['kind'] === 'P') {
                return new Principal($kind, $sessionId, 'account:' . $row['account_id'], $row['account_id'],
                    $row['player_id'], $row['role'], $row['csrf_hash'], $row['reauthenticated_at'], $row['expires_at']);
            }
        } elseif ($kind === 'guest' && IdentityRows::setting($this->store, 'guests_enabled', true) === true) {
            $row = $this->store->one(
                'SELECT s.csrf_hash,min(s.expires_at,p.expires_at) AS expires_at,p.id AS player_id
                 FROM guest_sessions s JOIN guest_players p ON p.guest_session_id=s.id
                 WHERE s.id=? AND s.revoked_at IS NULL AND s.expires_at>? AND p.expires_at>?',
                [$sessionId, $now, $now],
            );
            if ($row !== null) {
                return new Principal($kind, $sessionId, 'guest:' . $sessionId, null, $row['player_id'], null,
                    $row['csrf_hash'], null, $row['expires_at']);
            }
        } elseif ($kind === 'restricted') {
            throw new ApplicationError('PASSWORD_CHANGE_REQUIRED', 403);
        }
        throw new ApplicationError('AUTH_REQUIRED', 401);
    }
}
