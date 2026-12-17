<?php

declare(strict_types=1);

namespace MetPoker\Tests\Integration;

use MetPoker\Application\ApplicationError;
use MetPoker\Application\Identity\AuthService;
use MetPoker\Application\Identity\IdentityRows;
use MetPoker\Application\Identity\Principal;
use MetPoker\Application\Realtime\GameService;
use MetPoker\Application\Realtime\RealtimeIdentity;
use MetPoker\Application\Realtime\RoomAuthority;
use MetPoker\Application\Realtime\RoomService;
use MetPoker\Application\Realtime\Tickets;
use MetPoker\Infrastructure\Persistence\SqliteStore;
use MetPoker\Infrastructure\Persistence\MigrationRunner;
use MetPoker\Infrastructure\PhaseTwo\Services;
use MetPoker\Tests\Support\IdentityClock;
use MetPoker\Tests\Support\SeededRandomSource;
use MetPoker\Tests\Support\WireHttpClient;
use MetPoker\Tests\Support\WireServerFixture;
use MetPoker\Tests\Support\WireWebSocketClient;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RealtimeSessionActivityTest extends TestCase
{
    private string $database;
    private SqliteStore $store;
    private IdentityClock $clock;
    private Services $services;
    private RoomAuthority $authority;
    private Principal $owner;
    private string $room;
    private string $password;

    protected function setUp(): void
    {
        $this->store = $fixture = SqliteStore::temporary(sys_get_temp_dir());
        $this->database = $fixture->path;
        $this->clock = new IdentityClock();
        // Deployment migrates offline before opening the authority's 100 ms transaction connection.
        (new MigrationRunner($fixture, Services::migrationDirectory(), $this->clock))->migrate();
        $fixture->close();
        $this->store = $store = SqliteStore::open($this->database, realtime: true);
        $this->services = $services = new Services($store, random_bytes(32), $this->clock);
        $this->password = bin2hex(random_bytes(16));
        $services->identity->bootstrapAdmin('activity_owner', 'Owner', $this->password);
        $this->owner = $this->login();
        $identity = new RealtimeIdentity($store, $this->clock);
        $rooms = new RoomService($store, $services->funds, $this->clock, $services->ids, $services->bots);
        $tickets = new Tickets($store, $this->clock, $services->security, $identity, $rooms);
        $monotonic = static fn (): int => 10_000;
        $game = new GameService($store, $rooms, $services->settlement, $services->bots, $this->clock, $services->ids,
            new SeededRandomSource(1), new SeededRandomSource(4), new SeededRandomSource(5), new SeededRandomSource(6), $monotonic);
        $this->authority = new RoomAuthority($store, $this->clock, $identity, $rooms, $game, $services->requestKey,
            $tickets->prepare(...), $monotonic);
        $this->room = $this->authority->command($this->owner, 'room.create', null, ['type' => 'practice'], 'create')['room_id'];
    }

    protected function tearDown(): void
    {
        $this->store->close();
        foreach (['-wal', '-shm', ''] as $suffix) {
            if (is_file($this->database . $suffix)) {
                unlink($this->database . $suffix);
            }
        }
    }

    public function testHourlyRoomTrafficCrossesIdleBoundaryWithoutExtendingAbsoluteExpiry(): void
    {
        $issued = $this->clock->seconds;
        for ($hour = 1; $hour < 7 * 24; ++$hour) {
            $this->clock->seconds = $issued + $hour * 3_600;
            self::assertSame($this->room, $this->authority->summary($this->owner, $this->room)['room_id']);
        }
        self::assertSame($issued + AuthService::SESSION_TTL - 3_600, $this->lastSeen($this->owner));
        $this->clock->seconds = $issued + AuthService::SESSION_TTL;
        $this->expectAuthRequired(fn () => $this->authority->summary($this->owner, $this->room));
        self::assertSame($issued + AuthService::SESSION_TTL - 3_600, $this->lastSeen($this->owner));
    }

    public function testOnlyExplicitSyncRefreshesAndIsThrottled(): void
    {
        $this->authority->connect('owner', $this->owner, $this->room);
        $issued = $this->clock->seconds;
        $this->clock->seconds += 120;
        $this->authority->sync('owner', 0); // Used by broadcasts, which cannot keep a session alive.
        self::assertSame($issued, $this->lastSeen($this->owner));
        $this->authority->sync('owner', 0, true);
        self::assertSame($issued + 120, $this->lastSeen($this->owner));
        $this->clock->seconds += 30;
        $this->authority->summary($this->owner, $this->room);
        self::assertSame($issued + 120, $this->lastSeen($this->owner));
    }

    public function testSuccessfulGameActionAndAuthorizedReplayRefreshButRejectedActionDoesNot(): void
    {
        $guest = $this->services->auth->principal(guestToken: $this->services->auth->createGuest('Guest')['token']);
        self::assertInstanceOf(Principal::class, $guest);
        $this->authority->command($guest, 'room.join', $this->room, [], 'join-guest');
        foreach (['owner' => $this->owner, 'guest' => $guest] as $connection => $actor) {
            $this->authority->connect($connection, $actor, $this->room);
            $this->authority->command($actor, 'room.seat', $this->room,
                ['seat_no' => $actor === $guest ? 2 : 1, 'amount' => 5_000], 'seat');
            $this->authority->command($actor, 'room.ready', $this->room, ['ready' => true], 'ready');
        }
        $this->authority->tick();
        $issued = $this->clock->seconds;
        $this->clock->seconds += 120;
        try {
            $this->authority->command($this->owner, 'game.action', $this->room,
                ['hand_id' => 'stale', 'turn_id' => 'stale', 'action' => 'fold'], 'stale-action');
            self::fail('Expected a stale hand to be rejected.');
        } catch (ApplicationError $error) {
            self::assertSame(409, $error->status);
        }
        self::assertSame($issued, $this->lastSeen($this->owner));
        $hand = $this->authority->snapshot($this->owner, $this->room)['hand'];
        if ($hand->acting_player_id !== $this->owner->playerId) {
            $this->authority->command($guest, 'game.action', $this->room,
                ['hand_id' => $hand->hand_id, 'turn_id' => $hand->turn_id, 'action' => 'call'], 'guest-call');
            $hand = $this->authority->snapshot($this->owner, $this->room)['hand'];
        }
        self::assertSame($this->owner->playerId, $hand->acting_player_id);
        $action = ['hand_id' => $hand->hand_id, 'turn_id' => $hand->turn_id, 'action' => 'fold'];
        $receipt = $this->authority->command($this->owner, 'game.action', $this->room, $action, 'live-action');
        self::assertTrue($receipt['settled']);
        self::assertSame($issued + 120, $this->lastSeen($this->owner));
        $this->clock->seconds += 120;
        self::assertSame($receipt, $this->authority->command($this->owner, 'game.action', $this->room, $action, 'live-action'));
        self::assertSame($issued + 240, $this->lastSeen($this->owner));
    }

    public function testBusyRoomReadRemainsResponsiveAndNextLiveRequestRefreshes(): void
    {
        $issued = $this->clock->seconds;
        $this->clock->seconds += IdentityRows::IDLE - 60;
        $writer = new PDO('sqlite:' . $this->database);
        $writer->exec('BEGIN IMMEDIATE');
        try {
            $started = hrtime(true);
            self::assertSame($this->room, $this->authority->summary($this->owner, $this->room)['room_id']);
            self::assertLessThan(500, (hrtime(true) - $started) / 1_000_000);
            self::assertSame($issued, $this->lastSeen($this->owner));
        } finally {
            $writer->exec('ROLLBACK');
        }
        $this->authority->summary($this->owner, $this->room);
        self::assertSame($this->clock->seconds, $this->lastSeen($this->owner));
        $this->clock->seconds = $issued + IdentityRows::IDLE;
        self::assertSame($this->room, $this->authority->summary($this->owner, $this->room)['room_id']);
    }

    public function testIdleSessionCannotBeRevivedAfterABusyActivityWrite(): void
    {
        $issued = $this->clock->seconds;
        $this->clock->seconds += IdentityRows::IDLE - 1;
        $writer = new PDO('sqlite:' . $this->database);
        $writer->exec('BEGIN IMMEDIATE');
        try {
            $this->authority->summary($this->owner, $this->room);
            $this->clock->seconds = $issued + IdentityRows::IDLE;
        } finally {
            $writer->exec('ROLLBACK');
        }
        $this->expectAuthRequired(fn () => $this->authority->summary($this->owner, $this->room));
        self::assertSame($issued, $this->lastSeen($this->owner));
    }

    #[DataProvider('revocations')]
    public function testInvalidatedSessionCannotRefreshThroughOldConnection(string $kind): void
    {
        $this->authority->connect('owner', $this->owner, $this->room);
        $issued = $this->clock->seconds;
        $this->clock->seconds += 120;
        match ($kind) {
            'logout' => $this->services->auth->logout($this->owner),
            'revoke' => $this->services->auth->revokeSession($this->login(), $this->owner->sessionId),
            'password' => ($this->services->auth->prepareChangePassword($this->owner, $this->password, bin2hex(random_bytes(16))))(),
        };
        $this->expectAuthRequired(fn () => $this->authority->sync('owner', 0, true));
        $this->expectAuthRequired(fn () => $this->authority->summary($this->owner, $this->room));
        self::assertSame($issued, $this->lastSeen($this->owner));
    }

    public static function revocations(): array
    {
        return [['logout'], ['revoke'], ['password']];
    }

    #[DataProvider('roomTransports')]
    public function testAuthorizedHttpReadAndWebSocketSyncRefreshThroughRealWorkers(string $transport): void
    {
        $server = new WireServerFixture();
        $socket = null;
        try {
            $server->start();
            $http = new WireHttpClient($server->http);
            $login = $http->login('wire_owner', $server->password);
            self::assertSame(200, $login['status']);
            $session = $server->store->one('SELECT id FROM sessions WHERE account_id=?', [$login['data']['account']['account_id']])['id'];
            $created = $http->request('POST', '/rooms', ['type' => 'practice']);
            self::assertSame(201, $created['status']);
            $room = $created['data']['room_id'];
            if ($transport === 'ws') {
                $issued = $http->request('POST', '/rooms/' . $room . '/ws-tickets', []);
                self::assertSame(201, $issued['status']);
                $socket = new WireWebSocketClient($server->ws, $server->origin);
                $socket->send(['type' => 'session.authenticate', 'room_id' => $room, 'payload' => ['ticket' => $issued['data']['ticket']]]);
                $socket->waitFor('room.snapshot');
            }
            $old = time() - 3_600;
            $server->store->write(fn () => $server->store->execute('UPDATE sessions SET last_seen_at=? WHERE id=?', [$old, $session]));
            if ($socket !== null) {
                $socket->send(['type' => 'room.sync.request', 'room_id' => $room, 'request_id' => 'activity-sync',
                    'payload' => ['last_seen_version' => 0]]);
                $socket->waitFor('room.snapshot', 'activity-sync');
            } else {
                self::assertSame(200, $http->request('GET', '/rooms/' . $room)['status']);
            }
            self::assertGreaterThan($old, $server->store->one('SELECT last_seen_at FROM sessions WHERE id=?', [$session])['last_seen_at']);
        } finally {
            $socket?->close();
            $server->close();
        }
    }

    public static function roomTransports(): array
    {
        return [['http'], ['ws']];
    }

    private function login(): Principal
    {
        $issued = ($this->services->auth->prepareLogin('activity_owner', $this->password))();
        return $this->services->auth->principal($issued['token'], touchSession: false);
    }

    private function lastSeen(Principal $actor): int
    {
        return $this->store->one('SELECT last_seen_at FROM sessions WHERE id=?', [$actor->sessionId])['last_seen_at'];
    }

    private function expectAuthRequired(callable $request): void
    {
        try {
            $request();
            self::fail('Expected the old session to be rejected.');
        } catch (ApplicationError $error) {
            self::assertSame('AUTH_REQUIRED', $error->errorCode);
        }
    }
}
