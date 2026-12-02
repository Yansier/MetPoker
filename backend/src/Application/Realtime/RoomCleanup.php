<?php

declare(strict_types=1);

namespace MetPoker\Application\Realtime;

use MetPoker\Application\Persistence\Clock;
use MetPoker\Application\Persistence\Store;

/** Drops only disposable room data after its authority and replay windows have ended. */
final class RoomCleanup
{
    private const RETENTION_SECONDS = 86_400;
    private const ROOM_BATCH = 4;
    private const GUEST_BATCH = 16;
    private const RECEIPT_BATCH = 128;

    public function __construct(private readonly Store $store, private readonly Clock $clock)
    {
    }

    /** @param list<string> $connectedRoomIds The authority's connected room IDs, including terminal viewers. */
    public function run(array $connectedRoomIds): array
    {
        $now = $this->clock->now();
        if ($this->practiceCandidates($now, $connectedRoomIds) === [] && $this->guestCandidates($now) === []) {
            return ['practice_rooms' => 0, 'guest_sessions' => 0];
        }
        return $this->store->write(function () use ($now, $connectedRoomIds): array {
            $rooms = 0;
            $guests = 0;
            foreach ($this->practiceCandidates($now, $connectedRoomIds) as $room) {
                $rooms += (int) $this->prunePractice($room['id'], $now);
            }
            foreach ($this->guestCandidates($now) as $guest) {
                $this->store->execute('DELETE FROM guest_players WHERE guest_session_id=?', [$guest['id']]);
                $guests += $this->store->execute('DELETE FROM guest_sessions WHERE id=?', [$guest['id']]);
            }
            return ['practice_rooms' => $rooms, 'guest_sessions' => $guests];
        });
    }

    private function practiceCandidates(int $now, array $connected): array
    {
        $sql = "SELECT r.id FROM rooms r WHERE r.type='practice' AND r.status='closed' AND r.closed_at<=?
            AND NOT EXISTS(SELECT 1 FROM request_dedup d WHERE d.room_id=r.id AND d.expires_at>?)
            AND NOT EXISTS(SELECT 1 FROM ws_tickets t WHERE t.room_id=r.id AND t.expires_at>?)
            AND NOT EXISTS(SELECT 1 FROM table_escrows e WHERE e.room_id=r.id)
            AND NOT EXISTS(SELECT 1 FROM hands h WHERE h.room_id=r.id)
            AND NOT EXISTS(SELECT 1 FROM ledger_entries l WHERE l.room_id=r.id)
            AND NOT EXISTS(SELECT 1 FROM recovery_runs rr WHERE rr.room_id=r.id)";
        $connected = array_values(array_unique($connected));
        if ($connected !== []) {
            $sql .= ' AND r.id NOT IN (' . implode(',', array_fill(0, count($connected), '?')) . ')';
        }
        return $this->store->all($sql . ' ORDER BY r.closed_at,r.id LIMIT ' . self::ROOM_BATCH,
            [$now - self::RETENTION_SECONDS, $now, $now, ...$connected]);
    }

    private function prunePractice(string $roomId, int $now): bool
    {
        foreach (['request_dedup', 'ws_tickets'] as $table) {
            $this->store->execute("DELETE FROM {$table} WHERE rowid IN (
                SELECT rowid FROM {$table} WHERE room_id=? AND expires_at<=? ORDER BY rowid LIMIT " . self::RECEIPT_BATCH . ')',
                [$roomId, $now]);
            if ($this->store->one("SELECT 1 FROM {$table} WHERE room_id=? LIMIT 1", [$roomId]) !== null) {
                return false;
            }
        }
        foreach (['room_pending', 'room_members', 'room_seats', 'practice_stacks'] as $table) {
            $this->store->execute("DELETE FROM {$table} WHERE room_id=?", [$roomId]);
        }
        return $this->store->execute('DELETE FROM rooms WHERE id=?', [$roomId]) === 1;
    }

    private function guestCandidates(int $now): array
    {
        return $this->store->all("SELECT s.id FROM guest_sessions s LEFT JOIN guest_players p ON p.guest_session_id=s.id
            WHERE (s.expires_at<=? OR s.revoked_at IS NOT NULL)
            AND NOT EXISTS(SELECT 1 FROM rooms r WHERE r.owner_guest_session_id=s.id)
            AND NOT EXISTS(SELECT 1 FROM room_members m WHERE m.guest_player_id=p.id)
            AND NOT EXISTS(SELECT 1 FROM room_seats t WHERE t.guest_id=p.id)
            AND NOT EXISTS(SELECT 1 FROM practice_stacks t WHERE t.participant_id=p.id)
            AND NOT EXISTS(SELECT 1 FROM room_pending q WHERE q.principal_id='guest:'||s.id AND q.session_id=s.id)
            ORDER BY s.expires_at,s.id LIMIT " . self::GUEST_BATCH, [$now]);
    }
}
