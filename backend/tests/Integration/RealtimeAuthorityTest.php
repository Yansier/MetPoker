<?php

declare(strict_types=1);

namespace MetPoker\Tests\Integration;

use MetPoker\Application\ApplicationError;
use MetPoker\Application\Identity\Principal;
use MetPoker\Application\Persistence\RequestDedup;
use MetPoker\Application\Realtime\GameService;
use MetPoker\Application\Realtime\RealtimeIdentity;
use MetPoker\Application\Realtime\RoomAuthority;
use MetPoker\Application\Realtime\RoomService;
use MetPoker\Application\Realtime\Tickets;
use MetPoker\Infrastructure\Persistence\SqliteStore;
use MetPoker\Infrastructure\PhaseTwo\Services;
use MetPoker\Tests\Support\SeededRandomSource;
use PHPUnit\Framework\TestCase;

final class RealtimeAuthorityTest extends TestCase
{
    private Services $services;
    private RoomAuthority $authority;
    private Tickets $tickets;
    private string $database;
    private Principal $owner;
    private Principal $guest;

    protected function setUp(): void
    {
        $store = SqliteStore::temporary(sys_get_temp_dir());
        $this->database = $store->path;
        $this->services = $services = new Services($store, random_bytes(32));
        $services->migrations->migrate();
        $password = bin2hex(random_bytes(16));
        $services->identity->bootstrapAdmin('authority_owner', 'Admin', $password);
        $this->owner = $services->auth->principal(($services->auth->prepareLogin('authority_owner', $password))()['token']);
        $this->guest = $this->guest('Guest');
        $identity = new RealtimeIdentity($store, $services->clock);
        $rooms = new RoomService($store, $services->funds, $services->clock, $services->ids, $services->bots);
        $this->tickets = new Tickets($store, $services->clock, $services->security, $identity, $rooms);
        $monotonic = static fn (): int => 10_000;
        $game = new GameService($store, $rooms, $services->settlement, $services->bots, $services->clock, $services->ids,
            new SeededRandomSource(1), new SeededRandomSource(4), new SeededRandomSource(5), new SeededRandomSource(6), $monotonic);
        $this->authority = new RoomAuthority($store, $services->clock, $identity, $rooms, $game, $services->requestKey,
            $this->tickets->prepare(...), $monotonic);
    }

    protected function tearDown(): void
    {
        $this->services->store->close();
        unset($this->authority, $this->tickets, $this->services);
        foreach (['-wal', '-shm', ''] as $suffix) {
            if (is_file($this->database . $suffix)) {
                unlink($this->database . $suffix);
            }
        }
    }

    public function testSharedDedupAndTicketAuthorization(): void
    {
        $http = new RequestDedup($this->services->store, $this->services->clock, $this->services->requestKey);
        $http->run($this->owner->principalId, 'old-http', 'PATCH', 'account.profile', [], false,
            static function (): void {}, static fn (): \Closure => static fn (): array => ['status' => 200, 'data' => []]);
        $payload = ['type' => 'practice'];
        $this->error('IDEMPOTENCY_KEY_REUSED', fn () => $this->authority->command($this->owner, 'room.create', null, $payload, 'old-http'));
        $created = $this->authority->command($this->owner, 'room.create', null, $payload, 'new-room');
        self::assertSame($created, $this->authority->command($this->owner, 'room.create', null, $payload, 'new-room'));
        $this->error('IDEMPOTENCY_KEY_REUSED', fn () => $http->run($this->owner->principalId, 'new-room', 'PATCH',
            'account.profile', [], false, static function (): void {}, static fn (): \Closure => static fn (): array => []));
        $id = $created['room_id'];
        $this->error('FORBIDDEN', fn () => $this->authority->command($this->guest, 'room.ws_ticket', $id, [], 'uninvited'));
        $this->authority->command($this->guest, 'room.join', $id, ['spectator' => true], 'join');
        $ticket = $this->authority->command($this->guest, 'room.ws_ticket', $id, [], 'ticket');
        self::assertSame(['operation_status' => 'completed'], $this->authority->command($this->guest, 'room.ws_ticket', $id, [], 'ticket'));
        self::assertStringNotContainsString($ticket['ticket'], json_encode($this->services->store->all('SELECT * FROM request_dedup')));
        $this->error('WS_TICKET_INVALID', fn () => $this->tickets->exchange($ticket['ticket'], $id . '-other'));
        self::assertSame($this->guest->playerId, $this->tickets->exchange($ticket['ticket'], $id)->playerId);
        $this->error('WS_TICKET_INVALID', fn () => $this->tickets->exchange($ticket['ticket'], $id));
        $this->authority->command($this->owner, 'room.close', $id, [], 'close');
        $this->authority->tick();
        $expires = $this->services->store->one('SELECT expires_at FROM request_dedup WHERE request_id=?', ['new-room'])['expires_at'];
        self::assertLessThanOrEqual(time() + 86_400, $expires);
        self::assertGreaterThan(time() + 86_390, $expires);
    }

    public function testPracticeHandUsesLiveStacksAndSafeSpectatorReplay(): void
    {
        $money = $this->services->funds->verifyAccounting();
        $id = $this->authority->command($this->owner, 'room.create', null,
            ['type' => 'practice', 'auto_next_hand' => false], 'create')['room_id'];
        $spectator = $this->guest('Spectator');
        foreach ([$this->guest, $spectator] as $index => $viewer) {
            $this->authority->command($viewer, 'room.join', $id, ['spectator' => true], 'join');
            $this->authority->connect('guest-' . $index, $viewer, $id);
        }
        $this->authority->connect('owner', $this->owner, $id);
        $resumeVersion = $this->authority->snapshot($spectator, $id)['state_version'];
        foreach ([$this->owner, $this->guest] as $index => $actor) {
            $this->authority->command($actor, 'room.seat', $id, ['seat_no' => $index + 1, 'amount' => 10_000], 'seat');
            $this->authority->command($actor, 'room.ready', $id, ['ready' => true], 'ready');
        }
        $this->authority->tick();
        $public = $this->authority->snapshot($spectator, $id);
        self::assertSame('PREFLOP', $public['hand']->phase);
        self::assertObjectNotHasProperty('hole_cards', $public['hand']);
        self::assertObjectNotHasProperty('hole_cards', $this->authority->summary($this->owner, $id)['hand']);
        self::assertCount(2, $this->authority->snapshot($this->owner, $id)['hand']->hole_cards);
        self::assertCount(2, $this->authority->snapshot($this->guest, $id)['hand']->hole_cards);
        self::assertSame([null, null], array_column($public['seats'], 'stack'));
        self::assertSame(19_850, array_sum(array_column($public['hand']->players, 'stack')));
        $sync = $this->authority->sync('guest-1', $resumeVersion);
        self::assertSame('room.events', $sync['type']);
        self::assertStringNotContainsString('hole_cards', json_encode($sync));
        $actor = $public['hand']->acting_player_id === $this->owner->playerId ? $this->owner : $this->guest;
        $action = ['hand_id' => $public['hand']->hand_id, 'turn_id' => $public['hand']->turn_id, 'action' => 'fold'];
        $result = $this->authority->command($actor, 'game.action', $id, $action, 'fold');
        self::assertTrue($result['settled']);
        self::assertSame($result, $this->authority->command($actor, 'game.action', $id, $action, 'fold'));
        self::assertSame($money, $this->services->funds->verifyAccounting());
        self::assertSame(0, $this->services->store->one('SELECT count(*) AS count FROM hands')['count']);
    }

    public function testRevokedConnectionCannotOpenANewHandBeforeTheNextConnectionSweep(): void
    {
        $id = $this->authority->command($this->owner, 'room.create', null, ['type' => 'normal'], 'create')['room_id'];
        $bot = $this->services->bots->create([
            'display_name' => 'Watchdog fixture', 'personality' => 'balanced', 'difficulty' => 'easy',
        ], $this->owner->accountId)['player_id'];
        $this->authority->connect('owner', $this->owner, $id);
        $this->authority->command($this->owner, 'room.seat', $id, ['seat_no' => 1, 'amount' => 5_000], 'human');
        $this->authority->command($this->owner, 'room.bot.add', $id, ['player_id' => $bot, 'seat_no' => 2, 'amount' => 5_000], 'bot');
        $this->authority->tick();
        $this->authority->command($this->owner, 'room.ready', $id, ['ready' => true], 'ready');
        $this->services->auth->logout($this->owner);
        $this->authority->tick();
        self::assertTrue($this->authority->isConnected('owner'));
        self::assertSame(0, $this->services->store->one('SELECT count(*) AS count FROM hands')['count']);
        $this->error('AUTH_REQUIRED', fn () => $this->authority->sync('owner', 0));
    }

    private function guest(string $name): Principal
    {
        return $this->services->auth->principal(guestToken: $this->services->auth->createGuest($name)['token']);
    }

    private function error(string $code, callable $attempt): void
    {
        try {
            $attempt();
            self::fail('Expected application failure.');
        } catch (ApplicationError $error) {
            self::assertSame($code, $error->errorCode);
        }
    }
}
