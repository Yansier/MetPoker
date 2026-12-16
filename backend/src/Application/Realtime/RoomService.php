<?php

declare(strict_types=1);

namespace MetPoker\Application\Realtime;

use MetPoker\Application\Admin\BotAdminService;
use MetPoker\Application\ApplicationError;
use MetPoker\Application\Funds\FundsService;
use MetPoker\Application\Identity\IdentityRows;
use MetPoker\Application\Identity\Principal;
use MetPoker\Application\Persistence\Audit;
use MetPoker\Application\Persistence\Clock;
use MetPoker\Application\Persistence\Ids;
use MetPoker\Application\Persistence\Store;
use MetPoker\Domain\Poker\Chip\ChipAmount;

/** Persistent room commands. The authority owns the mailbox, real-time hand and notifications. */
final class RoomService
{
    private const QUEUED_ADMISSION = '_admission_intent';

    public function __construct(
        private readonly Store $store,
        private readonly FundsService $funds,
        private readonly Clock $clock,
        private readonly Ids $ids,
        private readonly ?BotAdminService $bots = null,
    ) {
    }

    /** Validates and computes password work/creation identifiers once, before the SQLite write. */
    public function prepare(string $type, ?string $roomId, array $payload): array
    {
        $this->assertFields($type, $payload);
        $prepared = [];
        if ($type === 'room.create') {
            $prepared['id'] = $this->ids->newId('room');
            $prepared['code'] = $this->ids->newId('join');
        }
        if (array_key_exists('password', $payload)) {
            $password = $payload['password'];
            if ($password !== null && (!is_string($password) || strlen($password) < 1 || strlen($password) > 72
                || preg_match('/[\p{C}]/u', $password) !== 0)) {
                throw new ApplicationError('VALIDATION_ERROR');
            }
            if ($type === 'room.create' || $type === 'room.config') {
                $prepared['password_hash'] = $password === null ? null : password_hash($password, PASSWORD_BCRYPT);
            }
        }
        if ($type === 'room.join' && $roomId !== null) {
            $row = $this->room($roomId);
            $hash = $row['password_hash'];
            $prepared['join_hash'] = $hash;
            $prepared['join_verified'] = $hash === null || (isset($payload['password']) && password_verify($payload['password'], $hash));
        }
        return $prepared;
    }

    public function room(string $id): array
    {
        $row = $this->store->one('SELECT id,code,type,owner_account_id,owner_guest_session_id,status,config_json,version,
                password_hash,next_config_json,closing_requested,created_at,last_activity_at,closed_at,boundary_hand_id
            FROM rooms WHERE id=:id OR code=:id', ['id' => $id]);
        if ($row === null) {
            throw new ApplicationError('RESOURCE_NOT_FOUND', 404);
        }
        $row['config'] = RoomConfig::stored($row['config_json']);
        return $row;
    }

    /** A principal can view a room through a seat, the owner binding, or a valid spectator membership. */
    public function assertAccess(Principal $actor, string $roomId): array
    {
        self::assertActor($actor);
        $room = $this->room($roomId);
        $this->requireMembership($actor, $room);
        if (in_array($room['status'], ['closed', 'quarantined'], true) || $room['config']['allow_spectators']
            || $this->isOwner($actor, $room) || $this->seatForPlayer($room['id'], $actor->playerId) !== null) {
            return $room;
        }
        throw new ApplicationError('FORBIDDEN', 403);
    }

    /** @return list<array{seat_no:int,player_id:string,kind:string,ready:bool,eligible:bool,stack:int,status:string,occupied_order:?int,display_name:string,difficulty:?string}> */
    public function seats(string $roomId): array
    {
        $now = $this->clock->now();
        $rows = $this->store->all("SELECT s.seat_no,COALESCE(s.player_id,s.guest_id) AS player_id,
                COALESCE(p.kind,'guest') AS kind,s.ready,s.status,s.occupied_order,
                COALESCE(p.display_name,g.display_name) AS display_name,json_extract(b.profile_json,'$.difficulty') AS difficulty,
                CASE WHEN r.type='normal' THEN COALESCE(e.balance,0) ELSE COALESCE(t.balance,0) END AS stack,
                CASE WHEN p.kind='human' THEN p.enabled=1 AND a.status='active' AND a.must_change_password=0
                     WHEN p.kind='bot' THEN p.enabled=1 AND b.enabled=1
                     ELSE g.expires_at>:now AND gs.expires_at>:now AND gs.revoked_at IS NULL END AS eligible
            FROM room_seats s JOIN rooms r ON r.id=s.room_id
            LEFT JOIN players p ON p.id=s.player_id LEFT JOIN accounts a ON a.id=p.account_id
            LEFT JOIN bot_profiles b ON b.player_id=s.player_id
            LEFT JOIN guest_players g ON g.id=s.guest_id LEFT JOIN guest_sessions gs ON gs.id=g.guest_session_id
            LEFT JOIN table_escrows e ON e.room_id=s.room_id AND e.player_id=s.player_id
            LEFT JOIN practice_stacks t ON t.room_id=s.room_id AND t.participant_id=COALESCE(s.player_id,s.guest_id)
            WHERE s.room_id=:room AND s.status IN ('occupied','pending_leave') ORDER BY s.seat_no",
            ['room' => $roomId, 'now' => $now]);
        $guestEnabled = IdentityRows::setting($this->store, 'guests_enabled', true) === true;
        return array_map(static fn (array $row): array => [
            ...$row,
            'ready' => (bool) $row['ready'],
            'eligible' => (bool) $row['eligible'] && ($row['kind'] !== 'guest' || $guestEnabled),
        ], $rows);
    }

    public function snapshot(Principal $actor, string $roomId): array
    {
        $room = $this->assertAccess($actor, $roomId);
        $public = $this->publicProjection($room);
        $seat = $this->seatForPlayer($room['id'], $actor->playerId);
        return [...$public, 'viewer_role' => $seat === null ? 'spectator' : 'seated',
            'viewer_is_owner' => $this->isOwner($actor, $room), 'seat_generation' => $seat['occupied_order'] ?? null];
    }

    /** Public fields shared by authorized snapshots and replay batches. */
    public function publicProjection(array $room): array
    {
        return [
            ...$this->receipt($room, $room['status']),
            'code' => $room['code'], 'type' => $room['type'], 'status' => $room['status'],
            'config' => $room['config'], 'has_password' => $room['password_hash'] !== null,
            'closing' => (bool) $room['closing_requested'],
            'owner_player_id' => $this->ownerPlayer($room),
            'seats' => array_map(static fn (array $seat): array => [
                'seat_no' => $seat['seat_no'], 'player_id' => $seat['player_id'], 'kind' => $seat['kind'],
                'display_name' => $seat['display_name'], 'difficulty' => $seat['difficulty'],
                'ready' => $seat['ready'], 'status' => $seat['status'],
                'stack' => $room['status'] === 'active' ? null : $seat['stack'],
            ], $this->seats($room['id'])),
        ];
    }

    public function listForAdmin(Principal $actor): array
    {
        IdentityRows::requireAdmin($this->store, $actor, $this->clock->now());
        $rows = $this->store->all("SELECT id AS room_id,code,type,status,version AS state_version,closing_requested
            FROM rooms WHERE status NOT IN ('closed','quarantined') ORDER BY created_at,id LIMIT 256");
        return array_map(static fn (array $row): array => [
            'room_id' => $row['room_id'], 'code' => $row['code'], 'type' => $row['type'], 'status' => $row['status'],
            'state_version' => $row['state_version'], 'closing' => (bool) $row['closing_requested'],
        ], $rows);
    }

    public function botDirectory(Principal $actor, string $roomId): array
    {
        $room = $this->assertAccess($actor, $roomId);
        if (!$this->isOwner($actor, $room)) {
            throw new ApplicationError('FORBIDDEN', 403);
        }
        if (in_array($room['status'], ['closed', 'quarantined'], true) || $room['closing_requested']) {
            throw new ApplicationError('ROOM_STATE_CONFLICT', 409);
        }
        $minimum = $room['type'] === 'normal' ? $room['config']['min_buy_in'] : 0;
        $rows = $this->store->all("SELECT p.id AS player_id,p.display_name,p.avatar,
            json_extract(b.profile_json,'$.difficulty') AS difficulty,
            COALESCE(w.balance,0)>=? AND NOT EXISTS (
                SELECT 1 FROM room_seats s WHERE s.player_id=p.id AND s.status IN ('occupied','pending_leave')
            ) AS available
            FROM players p JOIN bot_profiles b ON b.player_id=p.id LEFT JOIN wallets w ON w.player_id=p.id
            WHERE p.kind='bot' AND p.enabled=1 AND b.enabled=1
            ORDER BY p.display_name,p.id LIMIT 100", [$minimum]);
        return array_map(static fn (array $bot): array => [...$bot, 'available' => (bool) $bot['available']], $rows);
    }

    public function authorizeCommand(Principal $actor, string $type, ?string $roomId, array $payload, ?array $prepared = null): void
    {
        self::assertActor($actor);
        if ($type === 'room.create') {
            $kind = $payload['type'] ?? null;
            if (!in_array($kind, ['normal', 'practice'], true)) {
                throw new ApplicationError('VALIDATION_ERROR');
            }
            if ($kind === 'normal' && $actor->kind === 'guest') {
                throw new ApplicationError('FORBIDDEN', 403);
            }
            return;
        }
        $room = $this->room($roomId ?? '');
        if ($room['type'] === 'normal' && $actor->kind === 'guest') {
            throw new ApplicationError('FORBIDDEN', 403);
        }
        if ($type === 'room.join') {
            if (in_array($room['status'], ['closed', 'quarantined'], true) || $room['closing_requested']) {
                throw new ApplicationError('ROOM_STATE_CONFLICT', 409);
            }
            if (($payload['spectator'] ?? false) === true && !$room['config']['allow_spectators']
                && !$this->isOwner($actor, $room) && $this->seatForPlayer($room['id'], $actor->playerId) === null) {
                throw new ApplicationError('FORBIDDEN', 403);
            }
            if (!$this->isOwner($actor, $room) && !$this->hasMembership($actor, $room['id'])) {
                $prepared ??= $this->prepare($type, $room['id'], $payload);
                if ($room['password_hash'] !== ($prepared['join_hash'] ?? null) || !($prepared['join_verified'] ?? false)) {
                    throw new ApplicationError('FORBIDDEN', 403);
                }
            }
            return;
        }
        if ($type === 'room.close' && (isset($payload['reason']) || !$this->isOwner($actor, $room))) {
            IdentityRows::requireAdmin($this->store, $actor, $this->clock->now());
            return;
        }
        if (in_array($type, ['room.config', 'room.bot.add', 'room.bot.remove'], true) && !$this->isOwner($actor, $room)) {
            throw new ApplicationError('FORBIDDEN', 403);
        }
        if (in_array($type, ['room.get', 'room.ws_ticket', 'room.sync.request', 'game.action', 'room.pause', 'room.resume'], true)) {
            $this->assertAccess($actor, $room['id']);
            if ($type === 'room.ws_ticket' && in_array($room['status'], ['closed', 'quarantined'], true)) {
                throw new ApplicationError('ROOM_STATE_CONFLICT', 409);
            }
            return;
        }

        $this->requireMembership($actor, $room);
        if ($type === 'room.leave' && isset($payload['seat_no']) && !$this->isOwner($actor, $room)) {
            $seat = $this->store->one('SELECT COALESCE(player_id,guest_id) AS player_id FROM room_seats WHERE room_id=? AND seat_no=?',
                [$room['id'], $payload['seat_no']]);
            if (($seat['player_id'] ?? null) !== $actor->playerId) {
                throw new ApplicationError('FORBIDDEN', 403);
            }
        }
    }

    public function command(
        Principal $actor,
        string $type,
        ?string $roomId,
        array $payload,
        string $requestId,
        array $connectedPlayerIds = [],
        ?array $prepared = null,
    ): array {
        $prepared ??= $this->prepare($type, $roomId, $payload);
        return $this->store->write(function () use ($actor, $type, $roomId, $payload, $requestId, $connectedPlayerIds, $prepared): array {
            $this->authorizeCommand($actor, $type, $roomId, $payload, $prepared);
            if ($type === 'room.create') {
                return $this->create($actor, $payload, $prepared);
            }
            $room = $this->room($roomId ?? '');
            $expectedVersion = $payload['expected_version'] ?? $payload['expected_room_version'] ?? null;
            if ($expectedVersion !== null && $room['version'] !== $expectedVersion) {
                throw new ApplicationError('VERSION_CONFLICT', 409, ['current_version' => $room['version']]);
            }
            if ($room['status'] === 'closed' && $type === 'room.close') {
                return $this->receipt($room, 'closed');
            }
            if (in_array($room['status'], ['closed', 'quarantined'], true)
                || ($room['closing_requested'] && !in_array($type, ['room.close', 'room.leave', 'room.bot.remove'], true))) {
                throw new ApplicationError('ROOM_STATE_CONFLICT', 409);
            }
            return match ($type) {
                'room.join' => $this->join($actor, $room),
                'room.config' => $this->configure($room, $payload, $prepared),
                'room.seat', 'room.buy_in', 'room.bot.add' => $this->buy($actor, $room, $type, $payload, $requestId),
                'room.leave', 'room.bot.remove' => $this->leave($actor, $room, $type, $payload, $connectedPlayerIds),
                'room.close' => $this->closeAs($actor, $room, $payload, $requestId),
                'room.ready' => $this->ready($actor, $room, $payload['ready']),
                default => throw new ApplicationError('VALIDATION_ERROR'),
            };
        });
    }

    private function create(Principal $actor, array $payload, array $prepared): array
    {
        $now = $this->clock->now();
        $config = RoomConfig::merge([], array_intersect_key($payload, array_flip(RoomConfig::keys())));
        $roomId = $prepared['id'];
        $this->store->execute("INSERT INTO rooms
            (id,code,type,owner_account_id,owner_guest_session_id,status,config_json,created_at,password_hash,last_activity_at)
            VALUES (?,?,?,?,?,'waiting',?,?,?,?)", [
            $roomId, $prepared['code'], $payload['type'], $actor->accountId,
            $actor->kind === 'guest' ? $actor->sessionId : null, RoomConfig::encode($config), $now,
            $prepared['password_hash'] ?? null, $now,
        ]);
        $room = $this->room($roomId);
        $this->insertMember($actor, $roomId);
        return $this->receipt($room, 'created', ['code' => $room['code']]);
    }

    private function join(Principal $actor, array $room): array
    {
        if ($this->insertMember($actor, $room['id'])) {
            $room = $this->bump($room['id']);
        }
        return $this->receipt($room);
    }

    private function insertMember(Principal $actor, string $roomId): bool
    {
        if ($this->hasMembership($actor, $roomId)) {
            return false;
        }
        $count = $this->store->one('SELECT COUNT(*) AS total FROM room_members WHERE room_id=?', [$roomId])['total'];
        if ($count >= 256) {
            throw new ApplicationError('ROOM_STATE_CONFLICT', 409);
        }
        return $this->store->execute('INSERT INTO room_members (room_id,principal_id,player_id,account_id,guest_player_id,joined_at)
            VALUES (?,?,?,?,?,?) ON CONFLICT(room_id,principal_id) DO NOTHING', [
            $roomId, $actor->principalId, $actor->kind === 'authenticated' ? $actor->playerId : null,
            $actor->accountId, $actor->kind === 'guest' ? $actor->playerId : null, $this->clock->now(),
        ]) === 1;
    }

    private function configure(array $room, array $payload, array $prepared): array
    {
        $changes = array_intersect_key($payload, array_flip(RoomConfig::keys()));
        $boundary = array_intersect_key($changes, array_flip(RoomConfig::BOUNDARY));
        $immediate = array_intersect_key($changes, array_flip(RoomConfig::IMMEDIATE));
        if ($room['status'] === 'active' && array_diff_key($changes, $immediate, $boundary) !== []) {
            throw new ApplicationError('ROOM_STATE_CONFLICT', 409);
        }
        $pending = $room['next_config_json'] === null ? [] : json_decode($room['next_config_json'], true, 8, JSON_THROW_ON_ERROR);
        if ($room['status'] === 'active') {
            $pending = $boundary + $pending;
            $changes = $immediate;
        } else {
            $changes += $pending;
            $pending = [];
        }
        // Validate pending settings while the current hand retains its earlier configuration.
        RoomConfig::merge($room['config'], $pending);
        $config = RoomConfig::merge($room['config'], $changes);
        if ($this->store->one("SELECT 1 FROM room_seats WHERE room_id=? AND seat_no>? AND status <> 'vacated' LIMIT 1",
            [$room['id'], $config['max_seats']]) !== null) {
            throw new ApplicationError('ROOM_STATE_CONFLICT', 409);
        }
        $hash = array_key_exists('password_hash', $prepared) ? $prepared['password_hash'] : $room['password_hash'];
        $nextJson = $pending === [] ? null : RoomConfig::encode($pending);
        if ($room['config'] !== $config || $room['password_hash'] !== $hash || $room['next_config_json'] !== $nextJson) {
            $this->store->execute('UPDATE rooms SET config_json=?,password_hash=?,next_config_json=? WHERE id=?',
                [RoomConfig::encode($config), $hash, $nextJson, $room['id']]);
            $room = $this->bump($room['id']);
        }
        return $this->receipt($room, $boundary !== [] && $room['status'] === 'active' ? 'effective_next_hand' : 'effective_immediately', [
            'effective_immediately' => $immediate !== [] || array_key_exists('password', $payload) || $room['status'] !== 'active',
            'effective_next_hand' => $boundary !== [] && $room['status'] === 'active',
        ]);
    }

    private function ready(Principal $actor, array $room, bool $ready): array
    {
        $seat = $this->seatForPlayer($room['id'], $actor->playerId);
        if ($seat === null || $seat['status'] !== 'occupied') {
            throw new ApplicationError('ROOM_STATE_CONFLICT', 409);
        }
        if ($seat['ready'] !== (int) $ready) {
            $this->store->execute('UPDATE room_seats SET ready=? WHERE room_id=? AND seat_no=?', [(int) $ready, $room['id'], $seat['seat_no']]);
            $room = $this->bump($room['id']);
        }
        return $this->receipt($room, 'applied', ['ready' => $ready]);
    }

    private function buy(Principal $actor, array $room, string $type, array $payload, string $requestId, ?string $queuedOperation = null): array
    {
        $isBot = $type === 'room.bot.add';
        $playerId = $isBot ? $payload['player_id'] : $actor->playerId;
        $own = $this->seatForPlayer($room['id'], $playerId);
        if (isset($payload['expected_seat_generation']) && ($own === null || $own['status'] !== 'occupied'
            || $own['occupied_order'] !== $payload['expected_seat_generation'])) {
            throw new ApplicationError('SEAT_ADMISSION_CHANGED', 409);
        }
        $isTopup = $queuedOperation === null ? $type === 'room.buy_in' && $own !== null : $queuedOperation === 'top_up';
        $available = $this->seats($room['id']);
        $seatNo = $isTopup ? $own['seat_no'] : ($payload['seat_no'] ?? $this->firstFreeSeat($room, $available));
        if (!is_int($seatNo) || $seatNo < 1 || $seatNo > $room['config']['max_seats']) {
            throw new ApplicationError('ROOM_STATE_CONFLICT', 409);
        }
        if ($own !== null && (!$isTopup || $own['status'] !== 'occupied' || (isset($payload['seat_no']) && $seatNo !== $payload['seat_no']))) {
            throw new ApplicationError('ROOM_STATE_CONFLICT', 409);
        }
        if ($isBot && $this->store->one("SELECT 1 FROM players p JOIN bot_profiles b ON b.player_id=p.id
            WHERE p.id=? AND p.kind='bot' AND p.enabled=1 AND b.enabled=1", [$playerId]) === null) {
            throw new ApplicationError('FORBIDDEN', 403);
        }
        $kind = $room['type'] === 'normal' ? 'permanent' : 'temporary';
        if (array_key_exists('kind', $payload) && $kind !== $payload['kind']) {
            throw new ApplicationError('VALIDATION_ERROR');
        }
        $amount = $payload['amount'] ?? $room['config']['default_buy_in'];
        if (!$isTopup) {
            RoomConfig::integer($amount, $room['config']['min_buy_in'], $room['config']['max_buy_in']);
            $occupied = $this->store->one("SELECT room_id FROM room_seats WHERE COALESCE(player_id,guest_id)=?
                AND status IN ('occupied','pending_leave') LIMIT 1", [$playerId]);
            if ($occupied !== null) {
                throw new ApplicationError('ROOM_STATE_CONFLICT', 409);
            }
            if ($room['type'] === 'normal' && $this->funds->wallet($playerId)['balance'] < $amount) {
                throw new ApplicationError('INSUFFICIENT_WALLET_BALANCE', 409);
            }
            $target = $this->findSeat($available, $seatNo);
            if ($target !== null && ($type !== 'room.seat' || !($payload['replace_bot'] ?? false) || $target['kind'] !== 'bot')) {
                throw new ApplicationError('ROOM_STATE_CONFLICT', 409);
            }
            if ($target !== null) {
                $this->markPending($room['id'], $target['seat_no']);
                return $this->queue($actor, $room, $type, [...$payload, 'seat_no' => $seatNo], $requestId);
            }
        }
        if ($room['status'] === 'active') {
            return $this->queue($actor, $room, $type, [...$payload, 'seat_no' => $seatNo], $requestId, $isTopup ? $own : null);
        }

        $now = $this->clock->now();
        if ($room['type'] === 'normal') {
            $operation = 'room:' . hash('sha256', json_encode([$actor->principalId, $requestId], JSON_THROW_ON_ERROR));
            $result = $isTopup
                ? $this->funds->topUp($room['id'], $playerId, $amount, $operation, $room['version'], $now)
                : $this->funds->buyIn($room['id'], $playerId, $seatNo, $amount, $operation, $room['version'], $now);
            if (!$isTopup) {
                $this->insertSeatMetadata($room['id'], $seatNo, $isBot);
            }
            $this->touch($room['id']);
            $stack = $result['escrow_balance'];
        } else {
            if (!$isTopup) {
                $this->store->execute("INSERT INTO room_seats(room_id,seat_no,player_id,guest_id,status,updated_at)
                    VALUES (?,?,?,?,'occupied',?) ON CONFLICT(room_id,seat_no) DO UPDATE SET player_id=excluded.player_id,
                    guest_id=excluded.guest_id,status='occupied',updated_at=excluded.updated_at WHERE room_seats.status='vacated'", [
                    $room['id'], $seatNo, $actor->kind === 'guest' && !$isBot ? null : $playerId,
                    $actor->kind === 'guest' && !$isBot ? $playerId : null, $now,
                ]);
                $this->insertSeatMetadata($room['id'], $seatNo, $isBot);
            }
            $opening = $isTopup ? $this->practiceStack($room['id'], $playerId) : 0;
            $stack = ChipAmount::add($opening, $amount);
            if ($stack < $room['config']['min_buy_in'] || $stack > $room['config']['max_buy_in']) {
                throw new ApplicationError('INVALID_BUY_IN', 422);
            }
            $this->writePracticeStack($room['id'], $playerId, $stack);
            $this->bump($room['id']);
        }
        return $this->receipt($this->room($room['id']), 'applied', ['seat_no' => $seatNo, 'stack' => $stack]);
    }

    private function firstFreeSeat(array $room, array $seats): ?int
    {
        $occupied = array_column($seats, 'seat_no');
        for ($seat = 1; $seat <= $room['config']['max_seats']; ++$seat) {
            if (!in_array($seat, $occupied, true)) {
                return $seat;
            }
        }
        return null;
    }

    private function findSeat(array $seats, int $seatNo): ?array
    {
        foreach ($seats as $seat) {
            if ($seat['seat_no'] === $seatNo) {
                return $seat;
            }
        }
        return null;
    }

    private function insertSeatMetadata(string $roomId, int $seatNo, bool $isBot): void
    {
        $this->store->execute('UPDATE room_seats SET ready=?,occupied_order=(SELECT COALESCE(MAX(occupied_order),0)+1 FROM room_seats)
            WHERE room_id=? AND seat_no=?', [(int) $isBot, $roomId, $seatNo]);
    }

    private function practiceStack(string $roomId, string $playerId): int
    {
        return $this->store->one('SELECT balance FROM practice_stacks WHERE room_id=? AND participant_id=?', [$roomId, $playerId])['balance'] ?? 0;
    }

    private function writePracticeStack(string $roomId, string $playerId, int $balance): void
    {
        $this->store->execute('INSERT INTO practice_stacks(room_id,participant_id,balance,updated_at) VALUES (?,?,?,?)
            ON CONFLICT(room_id,participant_id) DO UPDATE SET balance=excluded.balance,version=practice_stacks.version+1,
            updated_at=excluded.updated_at', [$roomId, $playerId, $balance, $this->clock->now()]);
    }

    private function queue(Principal $actor, array $room, string $type, array $payload, string $requestId, ?array $admission = null): array
    {
        if ($this->store->one('SELECT COUNT(*) AS total FROM room_pending WHERE room_id=?', [$room['id']])['total'] >= 64) {
            throw new ApplicationError('ROOM_QUEUE_FULL', 409);
        }
        unset($payload['expected_version'], $payload['expected_room_version']);
        if ($type === 'room.buy_in') {
            if ($admission !== null && !is_int($admission['occupied_order'])) {
                throw new ApplicationError('SEAT_ADMISSION_CHANGED', 409);
            }
            $payload[self::QUEUED_ADMISSION] = $admission === null
                ? ['operation' => 'buy_in']
                : ['operation' => 'top_up', 'occupied_order' => $admission['occupied_order']];
        }
        $this->store->execute('INSERT INTO room_pending(room_id,principal_id,session_id,command,payload_json,request_id)
            VALUES (?,?,?,?,?,?)', [$room['id'], $actor->principalId, $actor->sessionId, $type, RoomConfig::encode($payload), $requestId]);
        return $this->receipt($this->bump($room['id']), 'queued');
    }

    private function leave(Principal $actor, array $room, string $type, array $payload, array $connected): array
    {
        $seats = $this->seats($room['id']);
        $seat = isset($payload['seat_no']) ? $this->findSeat($seats, $payload['seat_no']) : null;
        $playerId = $type === 'room.bot.remove' ? $payload['player_id'] : $actor->playerId;
        if (!isset($payload['seat_no'])) {
            foreach ($seats as $candidate) {
                if ($candidate['player_id'] === $playerId) {
                    $seat = $candidate;
                    break;
                }
            }
        }
        if ($type === 'room.bot.remove' && ($seat === null || $seat['kind'] !== 'bot')) {
            throw new ApplicationError('RESOURCE_NOT_FOUND', 404);
        }
        if (isset($payload['seat_no']) && $seat === null) {
            return $this->receipt($room);
        }
        $target = $seat['player_id'] ?? $actor->playerId;
        $memberRemoved = false;
        if ($seat === null || $target !== $actor->playerId || ($payload['leave_room'] ?? false)) {
            $memberRemoved = $this->store->execute('DELETE FROM room_members WHERE room_id=? AND COALESCE(player_id,guest_player_id)=?',
                [$room['id'], $target]) > 0;
        }
        $changed = $memberRemoved;
        if ($seat !== null && $seat['status'] !== 'pending_leave') {
            $this->markPending($room['id'], $seat['seat_no']);
            $changed = true;
        }
        if (!$room['closing_requested'] && $target === $this->ownerPlayer($room)) {
            $this->transferOwner($room, $target, $connected);
            $changed = true;
        }
        if ($changed) {
            $room = $this->bump($room['id']);
        }
        return $this->receipt($room, $seat !== null || $room['closing_requested'] ? 'queued' : 'applied');
    }

    private function markPending(string $roomId, int $seatNo): void
    {
        $this->store->execute("UPDATE room_seats SET status='pending_leave',ready=0,updated_at=?
            WHERE room_id=? AND seat_no=? AND status='occupied'", [$this->clock->now(), $roomId, $seatNo]);
    }

    private function transferOwner(array $room, string $departing, array $connected): void
    {
        $candidates = array_values(array_filter($this->seats($room['id']), static fn (array $seat): bool => $seat['kind'] === 'human'
            && $seat['player_id'] !== $departing && $seat['status'] === 'occupied' && $seat['eligible']
            && in_array($seat['player_id'], $connected, true)));
        usort($candidates, static fn (array $a, array $b): int => [$a['occupied_order'] ?? PHP_INT_MAX, $a['seat_no']]
            <=> [$b['occupied_order'] ?? PHP_INT_MAX, $b['seat_no']]);
        $winner = $candidates[0]['player_id'] ?? null;
        if ($winner === null) {
            $this->store->execute('UPDATE rooms SET closing_requested=1 WHERE id=?', [$room['id']]);
            return;
        }
        $accountId = $this->store->one('SELECT account_id FROM players WHERE id=?', [$winner])['account_id'];
        $this->store->execute('UPDATE rooms SET owner_account_id=?,owner_guest_session_id=NULL WHERE id=?', [$accountId, $room['id']]);
    }

    private function closeRoom(array $room): array
    {
        if (!$room['closing_requested']) {
            $this->store->execute('UPDATE rooms SET closing_requested=1 WHERE id=?', [$room['id']]);
            $room = $this->bump($room['id']);
        }
        return $this->receipt($room, 'queued');
    }

    private function closeAs(Principal $actor, array $room, array $payload, string $requestId): array
    {
        $administrative = isset($payload['reason']) || !$this->isOwner($actor, $room);
        $reason = $payload['reason'] ?? null;
        if ($administrative && (!is_string($reason) || trim($reason) === '')) {
            throw new ApplicationError('VALIDATION_ERROR', 400, ['field' => 'reason']);
        }
        $result = $this->closeRoom($room);
        if (!$room['closing_requested'] && $administrative) {
            (new Audit($this->store, $this->clock, $this->ids))->record('account', $actor->accountId, 'room.close_requested',
                'room', $room['id'], ['reason' => $reason], $requestId);
        }
        return $result;
    }

    private function bump(string $roomId): array
    {
        $this->store->execute('UPDATE rooms SET version=version+1,last_activity_at=? WHERE id=?', [$this->clock->now(), $roomId]);
        return $this->room($roomId);
    }

    private function touch(string $roomId): void
    {
        $this->store->execute('UPDATE rooms SET last_activity_at=? WHERE id=?', [$this->clock->now(), $roomId]);
    }

    /** Idle departures and configuration can require a boundary even before the first hand. */
    public function needsBoundary(string $roomId): bool
    {
        return $this->store->one("SELECT 1 FROM rooms r WHERE r.id=:room AND r.status IN ('lobby','waiting','between_hands')
            AND (r.closing_requested=1 OR r.next_config_json IS NOT NULL OR EXISTS(
                SELECT 1 FROM room_pending q WHERE q.room_id=r.id
            ) OR EXISTS (
                SELECT 1 FROM room_seats s LEFT JOIN players p ON p.id=s.player_id
                LEFT JOIN bot_profiles b ON b.player_id=p.id LEFT JOIN accounts a ON a.id=p.account_id
                LEFT JOIN guest_players g ON g.id=s.guest_id LEFT JOIN guest_sessions gs ON gs.id=g.guest_session_id
                WHERE s.room_id=r.id AND (s.status='pending_leave' OR (s.status='occupied' AND (
                    (p.kind='human' AND (p.enabled=0 OR a.status<>'active' OR a.must_change_password<>0))
                    OR (p.kind='bot' AND (p.enabled=0 OR COALESCE(b.enabled,0)=0 OR b.pending_version IS NOT NULL))
                    OR (s.guest_id IS NOT NULL AND (g.expires_at<=:now OR gs.expires_at<=:now OR gs.revoked_at IS NOT NULL
                        OR EXISTS (SELECT 1 FROM system_settings x WHERE x.key='guests_enabled' AND x.value_json='false')))
                )))
            ))", ['room' => $roomId, 'now' => $this->clock->now()]) !== null;
    }

    /** Processes one durable hand-end batch so each applied effect has its own room version. */
    public function boundary(string $roomId, string $handId, array $connectedPlayerIds): array
    {
        return $this->store->write(function () use ($roomId, $handId, $connectedPlayerIds): array {
            $room = $this->room($roomId);
            $roomId = $room['id'];
            if (in_array($room['status'], ['active', 'closed', 'quarantined'], true)) {
                return [...$this->receipt($room, 'unchanged'), 'more' => false];
            }

            $seats = $this->seats($roomId);
            foreach ($seats as $seat) {
                if ($room['closing_requested'] || $seat['status'] === 'pending_leave') {
                    $this->release($room, $seat);
                    return [...$this->receipt($this->room($roomId), 'seat.vacated', ['seat_no' => $seat['seat_no']]), 'more' => true];
                }
            }
            if ($room['closing_requested']) {
                $this->store->execute('DELETE FROM practice_stacks WHERE room_id=?', [$roomId]);
                $this->store->execute("UPDATE rooms SET status='closed',closed_at=?,next_config_json=NULL WHERE id=?",
                    [$this->clock->now(), $roomId]);
                $closed = $this->bump($roomId);
                self::discardPending($this->store, $roomId, $closed['version']);
                return [...$this->receipt($closed, 'closed'), 'more' => false];
            }

            if ($this->applyBoundaryConfiguration($room, $handId)) {
                return [...$this->receipt($this->bump($roomId), 'room.config_applied'), 'more' => true];
            }
            if ($this->activateBoundaryBot($roomId)) {
                return [...$this->receipt($this->bump($roomId), 'room.bot_changed'), 'more' => true];
            }
            foreach ($seats as $seat) {
                if (!$seat['eligible']) {
                    $this->expire($roomId, $seat['player_id'], $connectedPlayerIds);
                    return [...$this->receipt($this->room($roomId), 'seat.pending_leave'), 'more' => true];
                }
            }

            $pending = $this->store->one('SELECT seq,principal_id,session_id,command,payload_json,request_id
                FROM room_pending WHERE room_id=? ORDER BY seq LIMIT 1', [$roomId]);
            if ($pending !== null) {
                return $this->applyQueued($room, $pending);
            }
            foreach ($seats as $seat) {
                if ($seat['kind'] === 'bot' && $seat['stack'] === 0) {
                    return $this->rebuyAtBoundary($room, $seat, $handId);
                }
            }
            return [...$this->receipt($room, 'unchanged'), 'more' => false];
        });
    }

    private function release(array $room, array $seat): void
    {
        if ($room['type'] === 'normal') {
            $operationId = 'leave:' . $seat['seat_no'] . ':' . ($seat['occupied_order'] ?? $room['version']);
            $this->funds->returnEscrow($room['id'], $seat['player_id'], $operationId, $this->clock->now());
            $this->touch($room['id']);
            return;
        }
        $this->store->execute("UPDATE room_seats SET status='vacated',ready=0,updated_at=? WHERE room_id=? AND seat_no=?",
            [$this->clock->now(), $room['id'], $seat['seat_no']]);
        $this->store->execute('DELETE FROM practice_stacks WHERE room_id=? AND participant_id=?', [$room['id'], $seat['player_id']]);
        $this->bump($room['id']);
    }

    private function applyBoundaryConfiguration(array $room, string $handId): bool
    {
        $pending = $room['next_config_json'];
        $config = $room['config'];
        if ($pending !== null) {
            $config = RoomConfig::merge($config, json_decode($pending, true, 8, JSON_THROW_ON_ERROR));
            $this->store->execute('UPDATE rooms SET config_json=?,next_config_json=NULL WHERE id=?', [RoomConfig::encode($config), $room['id']]);
        }
        $reset = false;
        if ($handId !== '' && $room['boundary_hand_id'] !== $handId) {
            $this->store->execute('UPDATE rooms SET boundary_hand_id=? WHERE id=?', [$handId, $room['id']]);
            if (!$config['auto_next_hand']) {
                $reset = $this->store->execute("UPDATE room_seats SET ready=0 WHERE room_id=? AND status='occupied' AND ready=1
                    AND (guest_id IS NOT NULL OR player_id IN(SELECT id FROM players WHERE kind='human'))", [$room['id']]) > 0;
            }
        }
        return $pending !== null || $reset;
    }

    private function activateBoundaryBot(string $roomId): bool
    {
        if ($this->bots === null) {
            return false;
        }
        $bot = $this->store->one("SELECT b.player_id FROM room_seats prior JOIN bot_profiles b ON b.player_id=prior.player_id
            WHERE prior.room_id=? AND b.pending_version IS NOT NULL AND NOT EXISTS (
                SELECT 1 FROM room_seats s JOIN rooms r ON r.id=s.room_id WHERE s.player_id=b.player_id
                AND s.status IN ('occupied','pending_leave') AND r.status='active'
            ) ORDER BY prior.seat_no LIMIT 1", [$roomId]);
        if ($bot === null) {
            return false;
        }
        $this->bots->activatePending($bot['player_id']);
        return true;
    }

    private function applyQueued(array $room, array $pending): array
    {
        try {
            $result = $this->store->write(function () use ($room, $pending): array {
                $actor = $this->queuedActor($pending['principal_id'], $pending['session_id']);
                if ($actor === null) {
                    throw new ApplicationError('AUTH_REQUIRED', 401);
                }
                $payload = json_decode($pending['payload_json'], true, 8, JSON_THROW_ON_ERROR);
                $operation = $pending['command'] === 'room.buy_in'
                    ? $this->queuedTableOperation($room['id'], $actor->playerId, $payload) : null;
                unset($payload[self::QUEUED_ADMISSION], $payload['replace_bot']);
                $this->authorizeCommand($actor, $pending['command'], $room['id'], $payload);
                return $this->buy($actor, $room, $pending['command'], $payload, $pending['request_id'], $operation);
            });
            $resolution = ['status' => 'applied', 'seat_no' => $result['seat_no']];
        } catch (ApplicationError $error) {
            if ($error->status >= 500) {
                throw $error;
            }
            $resolution = ['status' => 'rejected', 'code' => $error->errorCode];
            $this->bump($room['id']);
        }
        $room = $this->room($room['id']);
        if (in_array($pending['command'], ['room.buy_in', 'room.seat'], true)) {
            $this->store->execute("UPDATE request_dedup SET response_json=?
                WHERE room_id=? AND principal_id=? AND request_id=? AND json_extract(response_json,'$.outcome')='queued'", [
                RoomConfig::encode($this->receipt($room, $resolution['status'], [
                    ...array_diff_key($resolution, ['status' => true]),
                    ...($pending['command'] === 'room.seat' ? ['seat_request' => true] : []),
                ])),
                $room['id'], $pending['principal_id'], $pending['request_id'],
            ]);
        }
        $this->store->execute('DELETE FROM room_pending WHERE seq=?', [$pending['seq']]);
        return [...$this->receipt($room, 'room.queue_resolved'), 'more' => true, 'queued_result' => [
            'principal_id' => $pending['principal_id'], 'request_id' => $pending['request_id'], ...$resolution,
        ]];
    }

    private function queuedTableOperation(string $roomId, string $playerId, array $payload): string
    {
        $operation = $payload[self::QUEUED_ADMISSION]['operation'] ?? null;
        $seat = $this->seatForPlayer($roomId, $playerId);
        if ($operation === 'buy_in' && $seat === null) {
            return $operation;
        }
        $order = $payload[self::QUEUED_ADMISSION]['occupied_order'] ?? null;
        if ($operation === 'top_up' && is_int($order) && $seat !== null && $seat['status'] === 'occupied'
            && $seat['seat_no'] === ($payload['seat_no'] ?? null) && $seat['occupied_order'] === $order) {
            return $operation;
        }
        // v4 queue rows did not retain the admitted operation or its seat, so no safe inference is possible.
        throw new ApplicationError('SEAT_ADMISSION_CHANGED', 409);
    }

    /** Called in the room-closing transaction after its final version has been assigned. */
    public static function discardPending(Store $store, string $roomId, int $version): void
    {
        $store->execute("UPDATE request_dedup SET response_json=json_set(?, '$.seat_request',
            CASE WHEN EXISTS (SELECT 1 FROM room_pending p WHERE p.room_id=request_dedup.room_id
                AND p.principal_id=request_dedup.principal_id AND p.request_id=request_dedup.request_id AND p.command='room.seat')
            THEN 1 ELSE 0 END) WHERE room_id=?
            AND json_extract(response_json,'$.outcome')='queued' AND EXISTS (
                SELECT 1 FROM room_pending p WHERE p.room_id=request_dedup.room_id AND p.principal_id=request_dedup.principal_id
                AND p.request_id=request_dedup.request_id AND p.command IN ('room.buy_in','room.seat')
            )", [RoomConfig::encode(['room_id' => $roomId, 'state_version' => $version, 'outcome' => 'rejected',
                'code' => 'ROOM_STATE_CONFLICT']), $roomId]);
        $store->execute('DELETE FROM room_pending WHERE room_id=?', [$roomId]);
    }

    private function queuedActor(string $principalId, string $sessionId): ?Principal
    {
        $now = $this->clock->now();
        if (str_starts_with($principalId, 'account:')) {
            $row = IdentityRows::liveSession($this->store, 'id', $sessionId, $now);
            if ($row === null || $row['kind'] !== 'P' || $principalId !== 'account:' . $row['account_id']) {
                return null;
            }
            return new Principal('authenticated', $sessionId, $principalId, $row['account_id'], $row['player_id'],
                $row['role'], $row['csrf_hash'], $row['reauthenticated_at'], $row['expires_at']);
        }
        if ($principalId !== 'guest:' . $sessionId || IdentityRows::setting($this->store, 'guests_enabled', true) !== true) {
            return null;
        }
        $row = $this->store->one('SELECT s.csrf_hash,s.expires_at,g.id AS player_id FROM guest_sessions s
            JOIN guest_players g ON g.guest_session_id=s.id WHERE s.id=? AND s.revoked_at IS NULL AND s.expires_at>? AND g.expires_at>?',
            [$sessionId, $now, $now]);
        return $row === null ? null : new Principal('guest', $sessionId, $principalId, null, $row['player_id'], null,
            $row['csrf_hash'], null, $row['expires_at']);
    }

    private function rebuyAtBoundary(array $room, array $seat, string $handId): array
    {
        $roomId = $room['id'];
        if ($room['type'] === 'normal') {
            $id = 'rebuy:' . hash('sha256', json_encode([$handId, $seat['occupied_order'], $room['version']], JSON_THROW_ON_ERROR));
            $result = $this->funds->autoRebuyBot($roomId, $seat['player_id'], $id, $room['version'], $this->clock->now());
            if ($result['outcome'] === 'leave') {
                $this->markPending($roomId, $seat['seat_no']);
                $this->bump($roomId);
            } else {
                $this->touch($roomId);
            }
        } else {
            $this->writePracticeStack($roomId, $seat['player_id'], $room['config']['default_buy_in']);
            $this->bump($roomId);
        }
        return [...$this->receipt($this->room($roomId), 'room.bot_rebuy', ['seat_no' => $seat['seat_no']]), 'more' => true];
    }

    /** The authority has already checked its live connection set and elapsed disconnect deadline. */
    public function expire(string $roomId, string $playerId, array $connectedPlayerIds): void
    {
        $this->store->write(function () use ($roomId, $playerId, $connectedPlayerIds): void {
            $room = $this->room($roomId);
            if (in_array($room['status'], ['closed', 'quarantined'], true)) {
                return;
            }
            $seat = $this->seatForPlayer($room['id'], $playerId);
            $changed = $this->store->execute('DELETE FROM room_members WHERE room_id=? AND COALESCE(player_id,guest_player_id)=?',
                [$room['id'], $playerId]) === 1;
            if ($seat !== null && $seat['status'] === 'occupied') {
                $this->markPending($room['id'], $seat['seat_no']);
                $changed = true;
            }
            if (!$room['closing_requested'] && $this->ownerPlayer($room) === $playerId) {
                $this->transferOwner($room, $playerId, $connectedPlayerIds);
                $changed = true;
            }
            if ($changed) {
                $this->bump($room['id']);
            }
        });
    }

    public function maintenance(string $roomId, array $connectedPlayerIds): void
    {
        $room = $this->room($roomId);
        if (in_array($room['status'], ['closed', 'quarantined'], true) || $room['closing_requested']) {
            return;
        }
        $now = $this->clock->now();
        if ($room['owner_guest_session_id'] !== null && (IdentityRows::setting($this->store, 'guests_enabled', true) !== true
            || $this->store->one('SELECT 1 FROM guest_sessions WHERE id=? AND revoked_at IS NULL AND expires_at>?',
                [$room['owner_guest_session_id'], $now]) === null)) {
            $ownerPlayer = $this->ownerPlayer($room);
            if ($ownerPlayer !== null) {
                $this->expire($room['id'], $ownerPlayer, $connectedPlayerIds);
            }
            return;
        }
        if ($room['status'] !== 'active' && $this->seats($room['id']) === []) {
            $threshold = $room['config'][$connectedPlayerIds === [] ? 'empty_seconds' : 'spectator_seconds'];
            if ($now - max($room['last_activity_at'], $room['created_at']) >= $threshold) {
                $this->store->write(fn (): array => $this->closeRoom($this->room($room['id'])));
            }
        }
    }

    /** Runs a small retention sweep from the authority, outside room command execution. */
    public function pruneExpired(array $connectedRoomIds = []): array
    {
        return (new RoomCleanup($this->store, $this->clock))->run($connectedRoomIds);
    }

    private function assertFields(string $type, array $payload): void
    {
        $versions = ['expected_version', 'expected_room_version'];
        $allowed = match ($type) {
            'room.create' => ['type', 'password', ...RoomConfig::keys()],
            'room.config' => ['password', ...RoomConfig::keys(), ...$versions],
            'room.join' => ['password', 'spectator'],
            'room.seat' => ['seat_no', 'amount', 'replace_bot', ...$versions],
            'room.buy_in' => ['seat_no', 'amount', 'kind', 'expected_seat_generation', ...$versions],
            'room.leave' => ['seat_no', 'leave_room', ...$versions],
            'room.bot.add' => ['player_id', 'seat_no', 'amount', ...$versions],
            'room.bot.remove' => ['player_id', ...$versions],
            'room.close' => ['reason', ...$versions],
            'room.ready' => ['ready', ...$versions],
            'room.get', 'room.ws_ticket' => [],
            default => throw new ApplicationError('VALIDATION_ERROR'),
        };
        if (array_diff(array_keys($payload), $allowed) !== []) {
            throw new ApplicationError('VALIDATION_ERROR');
        }
        $required = match ($type) {
            'room.create' => ['type'],
            'room.seat' => ['seat_no'],
            'room.buy_in' => ['amount'],
            'room.bot.add' => ['player_id', 'seat_no'],
            'room.bot.remove' => ['player_id'],
            'room.ready' => ['ready'],
            default => [],
        };
        if (array_diff($required, array_keys($payload)) !== []) {
            throw new ApplicationError('VALIDATION_ERROR');
        }
        foreach (['spectator', 'replace_bot', 'leave_room', 'ready'] as $flag) {
            if (array_key_exists($flag, $payload) && !is_bool($payload[$flag])) {
                throw new ApplicationError('VALIDATION_ERROR');
            }
        }
        foreach ($versions as $version) {
            if (array_key_exists($version, $payload)) {
                RoomConfig::integer($payload[$version], 1, PHP_INT_MAX);
            }
        }
        if (isset($payload['expected_version'], $payload['expected_room_version'])
            && $payload['expected_version'] !== $payload['expected_room_version']) {
            throw new ApplicationError('VALIDATION_ERROR');
        }
        if (array_key_exists('seat_no', $payload)) {
            RoomConfig::integer($payload['seat_no'], 1, 9);
        }
        if (array_key_exists('amount', $payload)) {
            RoomConfig::integer($payload['amount'], 1, ChipAmount::MAXIMUM);
        }
        if (array_key_exists('expected_seat_generation', $payload)) {
            RoomConfig::integer($payload['expected_seat_generation'], 1, ChipAmount::MAXIMUM);
        }
        if (array_key_exists('player_id', $payload) && (!is_string($payload['player_id']) || strlen($payload['player_id']) < 1
            || strlen($payload['player_id']) > 128 || preg_match('/[\p{C}]/u', $payload['player_id']) !== 0)) {
            throw new ApplicationError('VALIDATION_ERROR');
        }
        if (array_key_exists('reason', $payload) && (!is_string($payload['reason']) || strlen($payload['reason']) > 400
            || preg_match('/[\p{C}]/u', $payload['reason']) !== 0)) {
            throw new ApplicationError('VALIDATION_ERROR');
        }
    }

    private static function assertActor(Principal $actor): void
    {
        if ($actor->kind === 'restricted') {
            throw new ApplicationError('PASSWORD_CHANGE_REQUIRED', 403);
        }
        if (!in_array($actor->kind, ['authenticated', 'guest'], true) || $actor->playerId === null) {
            throw new ApplicationError('AUTH_REQUIRED', 401);
        }
    }

    private function requireMembership(Principal $actor, array $room): void
    {
        if (($room['type'] === 'normal' && $actor->kind === 'guest') || (!$this->isOwner($actor, $room)
            && !$this->hasMembership($actor, $room['id']) && $this->seatForPlayer($room['id'], $actor->playerId) === null)) {
            throw new ApplicationError('FORBIDDEN', 403);
        }
    }

    private function hasMembership(Principal $actor, string $roomId): bool
    {
        return $this->store->one('SELECT 1 FROM room_members WHERE room_id=? AND principal_id=?', [$roomId, $actor->principalId]) !== null;
    }

    private function isOwner(Principal $actor, array $room): bool
    {
        return $actor->kind === 'guest' ? $room['owner_guest_session_id'] === $actor->sessionId : $room['owner_account_id'] === $actor->accountId;
    }

    private function ownerPlayer(array $room): ?string
    {
        if ($room['owner_account_id'] !== null) {
            return $this->store->one('SELECT id FROM players WHERE account_id=?', [$room['owner_account_id']])['id'] ?? null;
        }
        return $this->store->one('SELECT id FROM guest_players WHERE guest_session_id=?', [$room['owner_guest_session_id']])['id'] ?? null;
    }

    private function seatForPlayer(string $roomId, ?string $playerId): ?array
    {
        if ($playerId === null) {
            return null;
        }
        return $this->store->one("SELECT * FROM room_seats WHERE room_id=? AND COALESCE(player_id,guest_id)=?
            AND status IN ('occupied','pending_leave')", [$roomId, $playerId]);
    }

    private function receipt(array $room, string $status = 'applied', array $extra = []): array
    {
        return ['room_id' => $room['id'], 'state_version' => $room['version'], 'outcome' => $status, ...$extra];
    }
}
