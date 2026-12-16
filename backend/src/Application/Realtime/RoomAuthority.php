<?php

declare(strict_types=1);

namespace MetPoker\Application\Realtime;

use MetPoker\Application\ApplicationError;
use MetPoker\Application\Identity\Principal;
use MetPoker\Application\Persistence\Clock;
use MetPoker\Application\Persistence\Store;
use MetPoker\Domain\Poker\Exception\InvariantViolation;

/** Synchronous room mailboxes owned by one event loop. No callbacks yield while a command is executing. */
final class RoomAuthority
{
    private const EVENT_LIMIT = 64;
    private const CONNECTION_LIMIT = 200;
    private const ROOM_LIMIT = 128;
    private const GAME_COMMANDS = ['game.action', 'room.pause', 'room.resume'];
    private const ROOM_COMMANDS = [
        'room.create', 'room.join', 'room.config', 'room.seat', 'room.leave', 'room.close',
        'room.bot.add', 'room.bot.remove', 'room.buy_in', 'room.ready', 'room.ws_ticket',
    ];

    private array $running = [];
    private array $connections = [];
    private array $disconnected = [];
    private array $connectionChanges = [];
    private array $events = [];
    private array $queueResults = [];
    private array $boundary = [];
    private array $pending = [];
    private array $retryAt = [];
    private int $nextSweep = 0;
    private int $nextCleanup = 0;
    private int $peakVersions = 0;
    private int $peakPending = 0;
    private bool $stopping = false;
    private ?\Closure $publisher = null;
    private readonly \Closure $monotonicMs;

    public function __construct(
        private readonly Store $store,
        private readonly Clock $clock,
        private readonly RealtimeIdentity $identity,
        private readonly RoomService $rooms,
        private readonly GameService $game,
        #[\SensitiveParameter] private readonly string $requestKey,
        private readonly \Closure $issueTicket,
        ?\Closure $monotonicMs = null,
        private readonly ?\Closure $testObserver = null,
    ) {
        $this->monotonicMs = $monotonicMs ?? static fn (): int => intdiv(hrtime(true), 1_000_000);
    }

    public function onChange(\Closure $publisher): void
    {
        $this->publisher = $publisher;
    }

    public function command(Principal $actor, string $type, ?string $roomId, array $payload, string $requestId): array
    {
        if (preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/D', $requestId) !== 1
            || !in_array($type, [...self::ROOM_COMMANDS, ...self::GAME_COMMANDS], true)
            || (($type === 'room.create') !== ($roomId === null))) {
            throw new ApplicationError('VALIDATION_ERROR');
        }
        $actor = $this->identity->refresh($actor);
        $roomId = $roomId === null ? null : $this->rooms->room($roomId)['id'];
        $mailbox = $roomId ?? '@create';
        return $this->mailbox($mailbox, function () use ($actor, $type, $roomId, $payload, $requestId): array {
            $prepared = $type === 'room.join' ? $this->rooms->prepare($type, $roomId, $payload) : null;
            $this->authorize($actor, $type, $roomId, $payload, $prepared);
            $fingerprint = $this->fingerprint($type, $roomId, $payload);
            if (($receipt = $this->receipt($actor, $requestId, $fingerprint)) !== null) {
                if (!in_array($type, ['room.close', 'room.seat'], true)) {
                    $this->rooms->assertAccess($actor, $receipt['room_id']);
                }
                $this->identity->recordActivity($actor);
                return $receipt['data'];
            }
            if (($this->stopping && !in_array($type, ['game.action', 'room.resume', 'room.leave'], true))
                || ($roomId !== null && isset($this->pending[$roomId]))) {
                throw new ApplicationError('SERVICE_RECOVERING', 503);
            }
            if ($type === 'room.create' && $this->store->one(
                "SELECT count(*) AS count FROM rooms WHERE status NOT IN ('closed','quarantined')",
            )['count'] >= self::ROOM_LIMIT) {
                throw new ApplicationError('ROOM_LIMIT_REACHED', 409);
            }
            $connected = $roomId === null ? [] : $this->online($roomId);
            if (in_array($type, self::GAME_COMMANDS, true)) {
                $this->updateConnections($roomId, deferBusy: false);
                $plan = $this->game->prepareCommand($actor, $type, $roomId, $payload, $requestId, $connected);
            } elseif ($type === 'room.ws_ticket') {
                $plan = new PreparedCommand(($this->issueTicket)($actor, $roomId), static function (): void {});
            } else {
                $prepared ??= $this->rooms->prepare($type, $roomId, $payload);
                $plan = new PreparedCommand(
                    fn (): array => $this->rooms->command($actor, $type, $roomId, $payload, $requestId, $connected, $prepared),
                    static function (): void {},
                );
            }
            $write = function () use ($actor, $type, $roomId, $payload, $requestId, $fingerprint, $plan, $prepared): array {
                return $this->store->write(function () use ($actor, $type, $roomId, $payload, $requestId, $fingerprint, $plan, $prepared): array {
                    $this->authorize($this->identity->refresh($actor), $type, $roomId, $payload, $prepared);
                    if (($previous = $this->receipt($actor, $requestId, $fingerprint)) !== null) {
                        $this->identity->recordActivity($actor);
                        return ['data' => $previous['data'], 'replayed' => true, 'room_id' => $previous['room_id']];
                    }
                    $result = ($plan->persist)();
                    $target = $roomId ?? $result['room_id'];
                    $closed = $this->store->one('SELECT closed_at FROM rooms WHERE id=?', [$target])['closed_at'];
                    $safe = $type === 'room.ws_ticket' ? ['operation_status' => 'completed'] : $result;
                    if ($type === 'room.seat') {
                        $safe['seat_request'] = true;
                    }
                    $this->store->execute(
                        'INSERT INTO request_dedup(principal_id,request_id,fingerprint,result_code,response_json,expires_at,room_id)
                         VALUES (?,?,?,200,?,?,?) ON CONFLICT(principal_id,request_id) DO UPDATE SET
                         fingerprint=excluded.fingerprint,result_code=excluded.result_code,response_json=excluded.response_json,
                         expires_at=excluded.expires_at,room_id=excluded.room_id',
                        [$actor->principalId, $requestId, $fingerprint, json_encode($safe, JSON_THROW_ON_ERROR),
                            $closed === null ? PHP_INT_MAX : $closed + 86_400, $target],
                    );
                    $this->limitClosedReceipts($target, $closed);
                    $this->identity->recordActivity($actor);
                    return ['data' => $result, 'replayed' => false, 'room_id' => $target];
                });
            };

            try {
                $this->observe('before_write', $plan, $roomId);
                $receipt = $write();
            } catch (ApplicationError $error) {
                if ($error->errorCode === 'DATABASE_BUSY' && $roomId !== null && $plan->onBusy !== null) {
                    ($plan->onBusy)();
                    $this->pending[$roomId] = [$plan, $write];
                    $this->peakPending = max($this->peakPending, count($this->pending));
                    $this->retryAt[$roomId] = ($this->monotonicMs)() + 25;
                }
                throw $error;
            } catch (InvariantViolation $error) {
                if ($roomId !== null) {
                    $this->isolate($roomId);
                }
                throw $error;
            }
            if (!$receipt['replayed']) {
                $this->observe('after_commit', $plan, $receipt['room_id'], $receipt['data']);
                if (in_array($type, ['room.leave', 'room.close'], true)) {
                    $this->connectionChanges[$receipt['room_id']] = true;
                }
                $this->installed($receipt['room_id'], $plan, $receipt['data']);
            }
            return $receipt['data'];
        });
    }

    public function snapshot(Principal $actor, string $roomId): array
    {
        return $this->projection($actor, $roomId, true);
    }

    public function summary(Principal $actor, string $roomId): array
    {
        $summary = $this->projection($actor, $roomId, false);
        $this->identity->recordActivity($actor);
        return $summary;
    }

    public function settlementPresentation(Principal $actor, string $roomId, string $handId): array
    {
        $actor = $this->identity->refresh($actor);
        $room = $this->rooms->assertAccess($actor, $roomId);
        $id = $room['id'];
        $viewer = $this->isSeated($id, $actor->playerId, includePending: false) ? $actor->playerId : null;
        $detail = $this->game->settlementPresentation($id, $handId, $viewer);
        $this->identity->recordActivity($actor);
        return ['room_id' => $id, ...$detail];
    }

    public function listRooms(Principal $actor): array
    {
        $items = array_map(fn (array $room): array => [
            ...$room, 'connected_members' => count($this->online($room['room_id'])),
        ], $this->rooms->listForAdmin($this->identity->refresh($actor)));
        $this->identity->recordActivity($actor);
        return ['items' => $items];
    }

    public function botDirectory(Principal $actor, string $roomId): array
    {
        $items = $this->rooms->botDirectory($this->identity->refresh($actor), $roomId);
        $this->identity->recordActivity($actor);
        return ['items' => $items];
    }

    public function seatReceipt(Principal $actor, string $roomId, string $requestId): array
    {
        $actor = $this->identity->refresh($actor);
        $room = $this->rooms->room($roomId)['id'];
        $row = $this->store->one("SELECT response_json FROM request_dedup
            WHERE room_id=? AND principal_id=? AND request_id=? AND expires_at>?
            AND (json_extract(response_json,'$.seat_request')=1 OR EXISTS (
                SELECT 1 FROM room_pending p WHERE p.room_id=request_dedup.room_id
                AND p.principal_id=request_dedup.principal_id AND p.request_id=request_dedup.request_id AND p.command='room.seat'
            ))", [$room, $actor->principalId, $requestId, $this->clock->now()]);
        if ($row === null) {
            throw new ApplicationError('RESOURCE_NOT_FOUND', 404);
        }
        $this->identity->recordActivity($actor);
        $receipt = json_decode($row['response_json'], true, flags: JSON_THROW_ON_ERROR);
        return array_intersect_key($receipt, array_flip(['room_id', 'state_version', 'outcome', 'seat_no', 'code']));
    }

    public function connect(string $connectionId, Principal $actor, string $roomId): array
    {
        $actor = $this->identity->refresh($actor);
        $room = $this->rooms->assertAccess($actor, $roomId);
        $roomId = $room['id'];
        if ($this->stopping || count($this->connections) >= self::CONNECTION_LIMIT || isset($this->connections[$connectionId])) {
            throw new ApplicationError('SERVICE_RECOVERING', 503);
        }
        $this->connections[$connectionId] = ['actor' => $actor, 'room' => $roomId,
            'joined' => $room['version'], 'spectator' => !$this->isSeated($roomId, $actor->playerId)];
        if (($this->disconnected[$roomId][$actor->playerId] ?? PHP_INT_MAX) > ($this->monotonicMs)()) {
            unset($this->disconnected[$roomId][$actor->playerId]);
        }
        $this->connectionChanges[$roomId] = true;
        if (!isset($this->pending[$roomId])) {
            $this->updateConnections($roomId);
        }
        try {
            return $this->snapshot($actor, $roomId);
        } catch (\Throwable $error) {
            $this->disconnect($connectionId);
            throw $error;
        }
    }

    public function disconnect(string $connectionId): void
    {
        $connection = $this->connections[$connectionId] ?? null;
        if ($connection === null) {
            return;
        }
        unset($this->connections[$connectionId]);
        $room = $connection['room'];
        $player = $connection['actor']->playerId;
        if (!in_array($player, $this->online($room), true)) {
            $row = $this->rooms->room($room);
            if (!in_array($row['status'], ['closed', 'quarantined'], true)
                && ($this->isSeated($room, $player) || ($connection['actor']->accountId !== null
                    ? $row['owner_account_id'] === $connection['actor']->accountId
                    : $row['owner_guest_session_id'] === $connection['actor']->sessionId))) {
                $this->disconnected[$room][$player] ??= ($this->monotonicMs)() + 1_000 * ($row['config']['disconnect_seconds'] ?? 120);
                $this->connectionChanges[$room] = true;
            }
        }
    }

    public function isConnected(string $connectionId): bool
    {
        return isset($this->connections[$connectionId]);
    }

    public function sync(string $connectionId, int $lastVersion, bool $clientRequest = false): array
    {
        $connection = $this->connections[$connectionId] ?? throw new ApplicationError('AUTH_REQUIRED', 401);
        $room = $connection['room'];
        $snapshot = $this->snapshot($connection['actor'], $room);
        if ($clientRequest) {
            $this->identity->recordActivity($connection['actor']);
        }
        $version = $snapshot['state_version'];
        $isSpectator = !$this->isSeated($room, $connection['actor']->playerId);
        if ($isSpectator !== $connection['spectator']) {
            $this->connections[$connectionId]['spectator'] = $isSpectator;
            $this->connections[$connectionId]['joined'] = $version;
        } elseif ($isSpectator && $lastVersion >= $connection['joined'] && $lastVersion < $version
            && $version - $lastVersion <= self::EVENT_LIMIT) {
            foreach ($snapshot['queued_results'] as $resolution) {
                if ($resolution['state_version'] > $lastVersion) {
                    return ['type' => 'room.snapshot', 'payload' => $snapshot];
                }
            }
            $batches = [];
            for ($next = $lastVersion + 1; $next <= $version; ++$next) {
                if (!isset($this->events[$room][$next])) {
                    break;
                }
                $batch = $this->events[$room][$next];
                if (($batch['type'] ?? null) !== 'projection.advanced') {
                    $batch['viewer_role'] = 'spectator';
                    $batch['viewer_is_owner'] = isset($batch['owner_player_id'])
                        && $batch['owner_player_id'] === $connection['actor']->playerId;
                }
                $batches[] = $batch;
            }
            if (count($batches) === $version - $lastVersion) {
                return ['type' => 'room.events', 'payload' => ['room_id' => $room, 'state_version' => $version, 'batches' => $batches,
                    ...array_intersect_key($snapshot, array_flip(['hand_events', 'hand_names', 'recent_hands']))]];
            }
        }
        return ['type' => 'room.snapshot', 'payload' => $snapshot];
    }

    public function tick(): void
    {
        $now = ($this->monotonicMs)();
        $sweep = $now >= $this->nextSweep;
        if ($sweep) {
            $this->sweepConnections($now);
            $this->nextSweep = $now + 1_000;
        }
        if ($now >= $this->nextCleanup) {
            $this->nextCleanup = $now + 60_000;
            try {
                $this->rooms->pruneExpired(array_values(array_unique(array_column($this->connections, 'room'))));
            } catch (ApplicationError $error) {
                if ($error->errorCode !== 'DATABASE_BUSY') {
                    throw $error;
                }
            }
        }
        foreach ($this->store->all("SELECT id FROM rooms WHERE status NOT IN('closed','quarantined') ORDER BY id LIMIT 128") as $room) {
            $id = $room['id'];
            if (($this->retryAt[$id] ?? 0) > $now) {
                continue;
            }
            try {
                $this->mailbox($id, fn () => $this->advance($id, $now, $sweep));
                unset($this->retryAt[$id]);
            } catch (ApplicationError $error) {
                if (!in_array($error->errorCode, ['DATABASE_BUSY', 'VERSION_CONFLICT'], true)) {
                    throw $error;
                }
                $this->retryAt[$id] = $now + 40;
            } catch (InvariantViolation) {
                $this->isolate($id);
            }
        }
    }

    public function stopAccepting(): void
    {
        $this->stopping = true;
    }

    public function drainComplete(): bool
    {
        if (!$this->stopping || $this->pending !== [] || $this->boundary !== []) {
            return false;
        }
        if ($this->store->one("SELECT 1 FROM rooms WHERE closing_requested=1 AND status NOT IN ('closed','quarantined') LIMIT 1") !== null) {
            return false;
        }
        foreach ($this->store->all("SELECT id FROM rooms WHERE status='active'") as $row) {
            if ($this->game->hasActiveHand($row['id'])) {
                return false;
            }
        }
        return true;
    }

    public function metrics(): array
    {
        return ['connections' => count($this->connections), 'cached_rooms' => count($this->events),
            'max_cached_versions_per_room' => $this->peakVersions, 'max_pending' => $this->peakPending, ...$this->game->presentationPeaks()];
    }

    private function advance(string $room, int $now, bool $sweep): void
    {
        if (isset($this->pending[$room])) {
            [$plan, $write] = $this->pending[$room];
            try {
                $result = $write();
            } catch (ApplicationError $error) {
                if (!in_array($error->errorCode, ['AUTH_REQUIRED', 'FORBIDDEN', 'PASSWORD_CHANGE_REQUIRED'], true)) {
                    throw $error;
                }
                unset($this->pending[$room]);
                $plan->onFailure?->__invoke($error);
                return;
            }
            unset($this->pending[$room]);
            if (!$result['replayed']) {
                $this->observe('after_commit', $plan, $room, $result['data']);
                $this->installed($room, $plan, $result['data']);
            }
            return;
        }
        $online = $this->online($room);
        if ($this->game->hasPendingAction($room)) {
            $action = $this->game->prepareTick($room, $online);
            $this->runPlan($room, $action);
            return;
        }
        $this->updateConnections($room, deferBusy: false);
        $active = $this->game->hasActiveHand($room);
        foreach ($this->disconnected[$room] ?? [] as $player => $until) {
            if ($until <= $now && (!$active || count(array_filter($this->rooms->seats($room),
                static fn (array $seat): bool => $seat['kind'] !== 'bot')) > 1)) {
                $this->mutateRoom($room, fn () => $this->rooms->expire($room, (string) $player, $online));
                unset($this->disconnected[$room][$player]);
                $this->connectionChanges[$room] = true;
                return;
            }
        }
        if (isset($this->boundary[$room]) || (!$active && $this->rooms->needsBoundary($room))) {
            $step = $this->mutateRoom($room, fn (): array => $this->rooms->boundary($room, $this->boundary[$room] ?? '', $online));
            if (!($step['more'] ?? false)) {
                unset($this->boundary[$room]);
            }
            return;
        }
        $plan = $this->stopping ? $this->game->prepareDrain($room) : null;
        $plan ??= $this->game->prepareTick($room, $online);
        if ($plan === null && !$this->stopping && !$active) {
            $fresh = $this->online($room, refresh: true);
            if (($start = $this->game->prepareStart($room, $fresh, fn (): array => $this->online($room, refresh: true))) !== null) {
                $this->runPlan($room, $start);
                return;
            }
        }
        if ($plan !== null) {
            $this->runPlan($room, $plan);
        } elseif ($sweep) {
            $this->mutateRoom($room, fn () => $this->rooms->maintenance($room, $online));
        }
    }

    private function updateConnections(string $room, bool $deferBusy = true): void
    {
        if (!isset($this->connectionChanges[$room]) || isset($this->pending[$room]) || $this->game->hasPendingAction($room)) {
            return;
        }
        try {
            $plan = $this->game->connectionChanged($room, $this->online($room), $this->disconnected[$room] ?? []);
            if ($plan !== null) {
                $this->runPlan($room, $plan);
            }
            unset($this->connectionChanges[$room]);
        } catch (ApplicationError $error) {
            if (!$deferBusy || $error->errorCode !== 'DATABASE_BUSY') {
                throw $error;
            }
        }
    }

    private function runPlan(string $room, PreparedCommand $plan): void
    {
        try {
            $this->observe('before_write', $plan, $room);
            $result = $this->store->write($plan->persist);
        } catch (\Throwable $error) {
            if ($error instanceof ApplicationError && $error->errorCode === 'DATABASE_BUSY') {
                if ($plan->onBusy !== null) {
                    ($plan->onBusy)();
                }
            } elseif ($plan->onFailure !== null) {
                ($plan->onFailure)($error);
            }
            throw $error;
        }
        $this->observe('after_commit', $plan, $room, $result);
        $this->installed($room, $plan, $result);
    }

    private function observe(string $step, PreparedCommand $plan, ?string $room, array $receipt = []): void
    {
        if ($this->testObserver !== null && $plan->kind !== null) {
            ($this->testObserver)($step, $plan->kind, $room, $receipt);
        }
    }

    private function mutateRoom(string $room, callable $write): mixed
    {
        $result = $this->store->write(function () use ($room, $write): mixed {
            $result = $write();
            $this->limitClosedReceipts($room, $this->store->one('SELECT closed_at FROM rooms WHERE id=?', [$room])['closed_at']);
            return $result;
        });
        if (is_array($result) && isset($result['queued_result'])) {
            $resolution = $result['queued_result'];
            $principal = $resolution['principal_id'];
            unset($resolution['principal_id']);
            $resolution['state_version'] = $result['state_version'];
            $this->queueResults[$room][] = [$principal, $resolution];
            $this->queueResults[$room] = array_slice($this->queueResults[$room], -self::EVENT_LIMIT);
        }
        if ($this->rooms->room($room)['closing_requested'] || in_array($result['outcome'] ?? null, ['seat.vacated', 'seat.pending_leave'], true)
            || ($result['queued_result']['status'] ?? null) === 'applied') {
            $this->connectionChanges[$room] = true;
        }
        $this->publish($room, ($result['queued_result']['status'] ?? null) === 'rejected');
        return $result;
    }

    private function installed(string $room, PreparedCommand $plan, array $result): void
    {
        ($plan->install)($result);
        if (($result['outcome'] ?? null) === 'applied' && isset($result['seat_no'])) {
            $this->connectionChanges[$room] = true;
        }
        if (in_array($plan->kind, ['hand.start', 'game.action'], true) && ($result['settled'] ?? false) && isset($result['hand_id'])) {
            $this->boundary[$room] = $result['hand_id'];
        }
        $this->publish($room);
        if ($plan->kind === 'game.action') {
            $this->updateConnections($room);
        }
    }

    private function publish(string $id, bool $privateOnly = false): void
    {
        $room = $this->rooms->room($id);
        $version = $room['version'];
        if (isset($this->events[$id][$version])) {
            return;
        }
        $this->events[$id][$version] = $privateOnly ? [
            'type' => 'projection.advanced', 'room_id' => $id, 'state_version' => $version,
        ] : [...$this->rooms->publicProjection($room), 'hand' => (object) $this->game->projection($id, null)];
        $this->events[$id] = array_slice($this->events[$id], -self::EVENT_LIMIT, preserve_keys: true);
        $this->peakVersions = max($this->peakVersions, count($this->events[$id]));
        if ($this->publisher !== null) {
            ($this->publisher)($id);
        }
        if ($room['status'] === 'closed') {
            unset($this->events[$id], $this->queueResults[$id], $this->boundary[$id], $this->disconnected[$id], $this->connectionChanges[$id]);
            $this->game->forget($id);
        }
    }

    private function projection(Principal $actor, string $roomId, bool $includePrivate): array
    {
        $actor = $this->identity->refresh($actor);
        $room = $this->rooms->assertAccess($actor, $roomId);
        $id = $room['id'];
        $viewer = $includePrivate && $this->isSeated($id, $actor->playerId) ? $actor->playerId : null;
        $results = [];
        foreach ($this->queueResults[$id] ?? [] as [$principal, $resolution]) {
            if ($principal === $actor->principalId) {
                $results[] = $resolution;
            }
        }
        return [...$this->rooms->snapshot($actor, $id), 'room_id' => $id, 'state_version' => $room['version'],
            'hand' => (object) $this->game->projection($id, $viewer), 'queued_results' => $results,
            ...$this->game->records($id, $includePrivate ? $viewer : null)];
    }

    private function authorize(Principal $actor, string $type, ?string $room, array $payload, ?array $prepared): void
    {
        $this->rooms->authorizeCommand($actor, $type, $room, $payload, $prepared);
    }

    private function isSeated(string $room, ?string $player, bool $includePending = true): bool
    {
        if ($player === null) {
            return false;
        }
        return $this->store->one(
            "SELECT 1 FROM room_seats WHERE room_id=? AND coalesce(player_id,guest_id)=?
             AND (status='occupied' OR (? AND status='pending_leave'))",
            [$room, $player, $includePending],
        ) !== null;
    }

    private function sweepConnections(int $now): void
    {
        foreach ($this->connections as $id => $connection) {
            try {
                $this->rooms->assertAccess($this->identity->refresh($connection['actor']), $connection['room']);
            } catch (ApplicationError) {
                $this->disconnect($id);
                $player = $connection['actor']->playerId;
                if (isset($this->disconnected[$connection['room']][$player])) {
                    $this->disconnected[$connection['room']][$player] = $now;
                }
            }
        }
    }

    private function online(string $room, bool $refresh = false): array
    {
        $players = [];
        foreach ($this->connections as $connection) {
            if ($connection['room'] === $room) {
                if ($refresh) {
                    try {
                        $this->identity->refresh($connection['actor']);
                    } catch (ApplicationError) {
                        continue;
                    }
                }
                $players[] = $connection['actor']->playerId;
            }
        }
        return array_values(array_unique($players));
    }

    private function mailbox(string $room, callable $command): mixed
    {
        if (isset($this->running[$room])) {
            throw new ApplicationError('ROOM_BUSY', 503);
        }
        $this->running[$room] = true;
        try {
            return $command();
        } finally {
            unset($this->running[$room]);
        }
    }

    private function fingerprint(string $type, ?string $room, array $payload): string
    {
        return hash_hmac('sha256', json_encode(['realtime', $type, $room, self::normalized($payload)],
            JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), $this->requestKey);
    }

    private static function normalized(array $payload): array
    {
        if (!array_is_list($payload)) {
            ksort($payload, SORT_STRING);
        }
        return array_map(static fn (mixed $value): mixed => is_array($value) ? self::normalized($value) : $value, $payload);
    }

    private function receipt(Principal $actor, string $request, string $fingerprint): ?array
    {
        $row = $this->store->one(
            'SELECT fingerprint,response_json,room_id FROM request_dedup WHERE principal_id=? AND request_id=? AND expires_at>?',
            [$actor->principalId, $request, $this->clock->now()],
        );
        if ($row === null) {
            return null;
        }
        if ($row['room_id'] === null || !hash_equals($row['fingerprint'], $fingerprint)) {
            throw new ApplicationError('IDEMPOTENCY_KEY_REUSED', 409);
        }
        $data = json_decode($row['response_json'], true, flags: JSON_THROW_ON_ERROR);
        unset($data['seat_request']);
        return ['room_id' => $row['room_id'], 'data' => $data];
    }

    private function limitClosedReceipts(string $room, ?int $closed): void
    {
        if ($closed !== null) {
            $this->store->execute('UPDATE request_dedup SET expires_at=? WHERE room_id=? AND expires_at>?', [$closed + 86_400, $room, $closed + 86_400]);
        }
    }

    private function isolate(string $room): void
    {
        $this->store->write(fn () => $this->store->execute("UPDATE rooms SET status='quarantined',version=version+1 WHERE id=?", [$room]));
        unset($this->pending[$room], $this->boundary[$room]);
        $this->publish($room);
        $this->game->forget($room);
    }
}
