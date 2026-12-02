<?php

declare(strict_types=1);

namespace MetPoker\Application\Realtime;

use MetPoker\Application\ApplicationError;
use MetPoker\Application\Identity\Principal;
use MetPoker\Application\Identity\Security;
use MetPoker\Application\Persistence\Clock;
use MetPoker\Application\Persistence\Store;

final class Tickets
{
    private const TTL_SECONDS = 30;

    public function __construct(
        private readonly Store $store,
        private readonly Clock $clock,
        private readonly Security $security,
        private readonly RealtimeIdentity $identity,
        private readonly RoomService $rooms,
    ) {
    }

    /** @return array{ticket:string,room_id:string,expires_at:int} */
    public function issue(Principal $actor, string $roomId): array
    {
        return ($this->prepare($actor, $roomId))();
    }

    /** @return \Closure():array{ticket:string,room_id:string,expires_at:int} */
    public function prepare(Principal $actor, string $roomId): \Closure
    {
        $ticket = $this->security->token();
        $digest = $this->security->digest('ws-ticket', $ticket);
        return fn (): array => $this->store->write(function () use ($actor, $roomId, $ticket, $digest): array {
            $actor = $this->identity->refresh($actor);
            $room = $this->openRoom($actor, $roomId);
            $roomId = $room['id'];
            $expires = min($this->clock->now() + self::TTL_SECONDS, $actor->expiresAt);
            $this->store->execute(
                'INSERT INTO ws_tickets(ticket_digest,room_id,kind,session_id,principal_id,auth_generation,expires_at) VALUES (?,?,?,?,?,?,?)',
                [$digest, $roomId, $actor->kind, $actor->sessionId, $actor->principalId, $this->generation($actor), $expires],
            );
            return ['ticket' => $ticket, 'room_id' => $roomId, 'expires_at' => $expires];
        });
    }

    public function exchange(#[\SensitiveParameter] string $ticket, string $roomId): Principal
    {
        if (!$this->security->isToken($ticket)) {
            throw self::invalid();
        }
        $digest = $this->security->digest('ws-ticket', $ticket);
        return $this->store->write(function () use ($digest, $roomId): Principal {
            $now = $this->clock->now();
            $ticketRow = $this->store->one(
                'SELECT kind,session_id,principal_id,auth_generation FROM ws_tickets'
                . ' WHERE ticket_digest=? AND room_id=? AND consumed_at IS NULL AND expires_at>?',
                [$digest, $roomId, $now],
            ) ?? throw self::invalid();
            try {
                $actor = $this->identity->session($ticketRow['kind'], $ticketRow['session_id']);
                if ($actor->principalId !== $ticketRow['principal_id'] || $this->generation($actor) !== $ticketRow['auth_generation']) {
                    throw self::invalid();
                }
                $this->openRoom($actor, $roomId);
            } catch (ApplicationError $error) {
                if ($error->status >= 500) {
                    throw $error;
                }
                throw self::invalid();
            }
            if ($this->store->execute(
                'UPDATE ws_tickets SET consumed_at=? WHERE ticket_digest=? AND consumed_at IS NULL AND expires_at>?',
                [$now, $digest, $now],
            ) !== 1) {
                throw self::invalid();
            }
            return $actor;
        });
    }

    public function prune(): void
    {
        $this->store->write(fn (): int => $this->store->execute(
            'DELETE FROM ws_tickets WHERE expires_at<=?', [$this->clock->now()],
        ));
    }

    private function generation(Principal $actor): ?int
    {
        return $actor->kind === 'guest' ? null : ($this->store->one(
            'SELECT auth_generation FROM sessions WHERE id=?', [$actor->sessionId],
        )['auth_generation'] ?? throw self::invalid());
    }

    private function openRoom(Principal $actor, string $roomId): array
    {
        $room = $this->rooms->assertAccess($actor, $roomId);
        if (in_array($room['status'], ['closed', 'quarantined'], true)) {
            throw new ApplicationError('ROOM_STATE_CONFLICT', 409);
        }
        return $room;
    }

    private static function invalid(): ApplicationError
    {
        return new ApplicationError('WS_TICKET_INVALID', 401);
    }
}
