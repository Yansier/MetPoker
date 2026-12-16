<?php

declare(strict_types=1);

namespace MetPoker\Tests\Integration;

use Closure;
use MetPoker\Application\Identity\Principal;
use MetPoker\Application\Realtime\GameService;
use MetPoker\Application\Realtime\RealtimeIdentity;
use MetPoker\Application\Realtime\RoomAuthority;
use MetPoker\Application\Realtime\RoomService;
use MetPoker\Application\Realtime\Tickets;
use MetPoker\Domain\Bot\Context\BotDecisionContext;
use MetPoker\Domain\Bot\Contracts\BotStrategy;
use MetPoker\Domain\Bot\Decision\BotDecision;
use MetPoker\Domain\Poker\Betting\ActionType;
use MetPoker\Domain\Poker\Contracts\RandomSource;
use MetPoker\Infrastructure\Persistence\SqliteStore;
use MetPoker\Infrastructure\PhaseTwo\Services;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RealtimeContentionTest extends TestCase
{
    private string $directory;
    private Services $services;
    private RoomAuthority $authority;
    private GameService $game;
    private Principal $owner;
    private Principal $thirdSocket;
    private RandomSource $shuffle;
    private BotStrategy $strategy;
    private string $password;
    private int $now = 10_000;
    private int $requests = 0;
    private ?Closure $beforeStartWrite = null;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'metpoker-contention-' . bin2hex(random_bytes(12));
        self::assertTrue(mkdir($this->directory, 0700));
        $path = $this->directory . '/runtime.sqlite';
        $key = random_bytes(32);
        $this->services = new Services(SqliteStore::open($path, create: true), $key);
        $this->services->migrations->migrate();
        $this->password = bin2hex(random_bytes(16));
        $admin = $this->services->identity->bootstrapAdmin('contention_owner', 'Room Owner', $this->password);
        $this->services->settings->update(['registration_open' => true], $admin['account_id']);
        $this->services->store->close();
        $store = SqliteStore::open($path, realtime: true);
        $this->services = new Services($store, $key);
        $this->owner = $this->login('contention_owner');

        $s = $this->services;
        $rooms = new RoomService($store, $s->funds, $s->clock, $s->ids, $s->bots);
        $identity = new RealtimeIdentity($store, $s->clock);
        $tickets = new Tickets($store, $s->clock, $s->security, $identity, $rooms);
        $this->shuffle = new class implements RandomSource {
            public int $calls = 0;
            public function nextInt(int $minimum, int $maximum): int { ++$this->calls; return $minimum; }
        };
        $this->strategy = new class implements BotStrategy {
            public int $calls = 0;
            public bool $fold = false;
            public function decide(BotDecisionContext $context): BotDecision
            {
                ++$this->calls;
                $action = $context->legal->allows(ActionType::Call) ? ActionType::Call : ActionType::Check;
                return BotDecision::forContext($context, $this->fold ? ActionType::Fold : $action);
            }
        };
        $this->game = new GameService($store, $rooms, $s->settlement, $s->bots, $s->clock, $s->ids,
            $this->shuffle, clone $this->shuffle, clone $this->shuffle, clone $this->shuffle, fn (): int => $this->now, $this->strategy);
        $this->authority = new RoomAuthority($store, $s->clock, $identity, $rooms, $this->game, $s->requestKey,
            $tickets->prepare(...), fn (): int => $this->now, function (string $stage, string $kind): void {
                if ($stage === 'before_write' && $kind === 'hand.start') {
                    $this->beforeStartWrite?->__invoke();
                }
            });
    }

    protected function tearDown(): void
    {
        $this->services->store->close();
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            self::assertTrue(unlink($file));
        }
        self::assertTrue(rmdir($this->directory));
    }

    public static function roomKinds(): iterable
    {
        yield 'permanent' => ['normal'];
        yield 'practice' => ['practice'];
    }

    #[DataProvider('roomKinds')]
    public function testBotWriteRetryStillPausesUntilOriginalDisconnectDeadline(string $kind): void
    {
        $room = $this->soloRoom($kind);
        $task = $this->game->turnTask($room);
        $initialVersion = $this->state($room)['state_version'];
        $lock = $this->lock();
        try {
            $this->now = $task['deadline_ms'];
            $this->authority->tick();
            self::assertSame(1, $this->strategy->calls);
            self::assertSame($task, $this->game->turnTask($room));
            $disconnectedAt = $this->now += 20;
            $this->authority->disconnect('owner');
            $this->now = $disconnectedAt + 40_000;
            $this->authority->tick();
            self::assertSame($initialVersion, $this->state($room)['state_version']);
        } finally {
            $lock->exec('ROLLBACK');
        }
        $this->now += 80;
        $this->authority->tick();
        $afterCommit = $this->state($room);
        $this->now = $disconnectedAt + 119_999;
        $this->authority->tick();
        $beforeExpiry = $this->state($room);
        self::assertSame(
            [['disconnect'], ['disconnect'], 'PREFLOP', 1],
            [$afterCommit['hand']->pause_reasons ?? [], $beforeExpiry['hand']->pause_reasons ?? [],
                $beforeExpiry['hand']->phase ?? null, $this->strategy->calls],
        );
        self::assertSame($this->owner->playerId, $beforeExpiry['hand']->acting_player_id);
        self::assertNull($this->game->turnTask($room));
        self::assertSame('occupied', $this->ownerSeat($room)['status']);
        ++$this->now;
        $this->authority->tick();
        self::assertSame('pending_leave', $this->ownerSeat($room)['status']);
        $this->authority->tick();
        self::assertSame([], $this->state($room)['hand']->pause_reasons);
        self::assertSame(1, $this->strategy->calls);
    }

    #[DataProvider('roomKinds')]
    public function testBusyBotRetryHonorsLastConnectionAndTimelyReconnect(string $kind): void
    {
        $room = $this->soloRoom($kind);
        $this->authority->connect('backup', $this->owner, $room);
        $lock = $this->startBusyBotWrite($room);
        try {
            $this->authority->disconnect('owner');
            $firstClose = $this->now;
            $this->now += 30_000;
            $this->authority->tick();
            self::assertTrue($this->authority->isConnected('backup'));
            $this->authority->disconnect('backup');
            $this->now += 90_001;
            $this->authority->connect('reconnected', $this->owner, $room);
            $this->authority->disconnect('owner');
            $this->authority->disconnect('backup');
            self::assertGreaterThan($firstClose + 120_000, $this->now);
            $this->authority->tick();
        } finally {
            $lock->exec('ROLLBACK');
        }
        $this->now += 80;
        $this->authority->tick();
        $task = $this->game->turnTask($room);
        self::assertSame($this->owner->playerId, $task['acting_player_id']);
        self::assertSame($this->now + 2_000, $task['deadline_ms']);
        self::assertSame(1_000, $this->state($room)['hand']->action_available_in_ms);
        self::assertSame([], $this->state($room)['hand']->pause_reasons);
        self::assertSame('occupied', $this->ownerSeat($room)['status']);
        self::assertSame(1, $this->strategy->calls);
        $this->now = $task['deadline_ms'] - 1;
        $this->authority->tick();
        self::assertSame($task, $this->game->turnTask($room));
    }

    #[DataProvider('roomKinds')]
    public function testBusyBotRetryHonorsExactExpiryDespiteLateReconnect(string $kind): void
    {
        $room = $this->soloRoom($kind);
        $lock = $this->startBusyBotWrite($room);
        try {
            $this->authority->disconnect('owner');
            $this->now += 119_999;
            $this->authority->tick();
            self::assertSame('occupied', $this->ownerSeat($room)['status']);
        } finally {
            $lock->exec('ROLLBACK');
        }
        ++$this->now;
        $this->authority->connect('late', $this->owner, $room);
        $this->authority->disconnect('owner');
        $this->now += 80;
        $this->authority->tick();
        self::assertSame('pending_leave', $this->ownerSeat($room)['status']);
        self::assertSame([], $this->state($room)['hand']->pause_reasons);
        self::assertSame($this->now, $this->game->turnTask($room)['deadline_ms']);
        self::assertSame(1, $this->strategy->calls);
    }

    #[DataProvider('roomKinds')]
    public function testExplicitLeaveFinishesThePreparedBotActionBeforeSafeDefaults(string $kind): void
    {
        $room = $this->soloRoom($kind);
        $lock = $this->startBusyBotWrite($room);
        try {
            $this->authority->disconnect('owner');
            $this->now += 40_000;
            $this->authority->tick();
        } finally {
            $lock->exec('ROLLBACK');
        }
        $this->command($this->owner, 'room.leave', $room, []);
        self::assertSame('pending_leave', $this->ownerSeat($room)['status']);
        $this->now += 80;
        $this->authority->tick();
        $task = $this->game->turnTask($room);
        self::assertSame($this->now, $task['deadline_ms']);
        self::assertSame($this->owner->playerId, $task['acting_player_id']);
        self::assertSame([], $this->state($room)['hand']->pause_reasons);
        $this->authority->tick();
        self::assertSame('FLOP', $this->state($room)['hand']->phase);
        self::assertSame(1, $this->strategy->calls);
    }

    #[DataProvider('roomKinds')]
    public function testBusyTerminalBotActionCommitsOnceAfterDisconnect(string $kind): void
    {
        $this->strategy->fold = true;
        $room = $this->soloRoom($kind);
        $lock = $this->startBusyBotWrite($room);
        try {
            $this->authority->disconnect('owner');
            $this->now += 40_000;
            $this->authority->tick();
            self::assertTrue($this->game->pendingSettlement($room));
            self::assertSame('PREFLOP', $this->state($room)['hand']->phase);
        } finally {
            $lock->exec('ROLLBACK');
        }
        $this->now += 80;
        $this->authority->tick();
        $after = $this->state($room)['hand'];
        self::assertSame('SETTLED', $after->phase);
        self::assertSame(['disconnect'], $after->pause_reasons);
        self::assertSame(4_000, $after->settlement_remaining_ms);
        self::assertNull($this->game->turnTask($room));
        $this->authority->tick();
        self::assertSame($after->hand_id, $this->state($room)['hand']->hand_id);
        self::assertSame(1, $this->strategy->calls);
        $stack = $kind === 'normal' ? $this->services->funds->escrow($room, $this->owner->playerId)['balance']
            : $this->services->store->one('SELECT balance FROM practice_stacks WHERE room_id=? AND participant_id=?',
                [$room, $this->owner->playerId])['balance'];
        self::assertSame(5_050, $stack);
        self::assertSame($kind === 'normal' ? 1 : 0, $this->persistedHands($room));
    }

    public static function changesDuringStart(): iterable
    {
        foreach (['normal', 'practice'] as $kind) {
            foreach (['disconnect', 'logout', 'logout_before_write'] as $change) {
                yield "$kind $change" => [$kind, $change];
            }
        }
    }

    #[DataProvider('changesDuringStart')]
    public function testBusyStartChecksAttendeesAgainBeforeCheckpoint(string $kind, string $change): void
    {
        $room = $this->startRoom($kind, 3);
        $third = $this->login('contention_2');
        // A separate, still-valid login must not make a revoked socket online.
        $original = $this->thirdSocket;
        $lock = $this->lock();
        try {
            $this->authority->tick();
            self::assertSame(52, $this->shuffle->calls);
            self::assertFalse($this->game->hasActiveHand($room));
            self::assertSame(0, $this->persistedHands($room));
            if ($change === 'disconnect') {
                $this->authority->disconnect('peer-2');
            }
        } finally {
            $lock->exec('ROLLBACK');
        }
        if ($change === 'logout') {
            $this->services->auth->logout($original);
        }
        if ($change === 'logout_before_write') {
            $this->beforeStartWrite = function () use ($original): void {
                $this->beforeStartWrite = null;
                $this->services->auth->logout($original);
            };
            $this->now += 80;
            $this->authority->tick();
            self::assertFalse($this->game->hasActiveHand($room));
            self::assertSame(0, $this->persistedHands($room));
        }
        $this->now += 80;
        $this->authority->tick();
        $state = $this->state($room);
        if ($change !== 'disconnect') {
            self::assertTrue($this->authority->isConnected('peer-2'));
        }
        $entrants = array_column($state['hand']->players, 'player_id');
        $thirdView = $this->authority->snapshot($third, $room)['hand'];
        self::assertSame([2, false, false], [count($entrants), in_array($third->playerId, $entrants, true), isset($thirdView->hole_cards)]);
        self::assertSame(104, $this->shuffle->calls);
        self::assertSame(9_850, array_sum(array_column($state['hand']->players, 'stack')));
        if ($kind === 'normal') {
            self::assertSame(1, $this->persistedHands($room));
            self::assertNull($this->services->store->one('SELECT 1 FROM hand_participants WHERE player_id=?', [$third->playerId]));
            self::assertSame(5_000, $this->services->funds->escrow($room, $third->playerId)['balance']);
        } else {
            self::assertSame(0, $this->persistedHands($room));
            self::assertSame(['balance' => 5_000], $this->services->store->one(
                'SELECT balance FROM practice_stacks WHERE room_id=? AND participant_id=?', [$room, $third->playerId],
            ));
        }
    }

    #[DataProvider('roomKinds')]
    public function testBusyStartKeepsOneShuffleWithUnchangedAttendees(string $kind): void
    {
        $room = $this->startRoom($kind, 3);
        $lock = $this->lock();
        try {
            $this->authority->tick();
            $this->now += 80;
            $this->authority->tick();
            self::assertSame(52, $this->shuffle->calls);
            self::assertFalse($this->game->hasActiveHand($room));
        } finally {
            $lock->exec('ROLLBACK');
        }
        $this->now += 80;
        $this->authority->tick();
        self::assertSame(52, $this->shuffle->calls);
        self::assertCount(3, $this->state($room)['hand']->players);
    }

    private function startRoom(string $kind, int $humans): string
    {
        $room = $this->command($this->owner, 'room.create', null, ['type' => $kind])['room_id'];
        $this->seat($room, $this->owner, 'owner', 1);
        for ($index = 1; $index < $humans; ++$index) {
            $name = 'contention_' . $index;
            ($this->services->identity->prepareRegistration($name, 'Room Peer', $this->password))();
            $actor = $this->login($name);
            $this->command($actor, 'room.join', $room, []);
            $this->seat($room, $actor, 'peer-' . $index, $index + 1);
            if ($index === 2) {
                $this->thirdSocket = $actor;
            }
        }
        return $room;
    }

    private function soloRoom(string $kind): string
    {
        $room = $this->command($this->owner, 'room.create', null, ['type' => $kind, 'action_seconds' => 1])['room_id'];
        $this->seat($room, $this->owner, 'owner', 2);
        $bot = $this->services->bots->create([
            'display_name' => 'Fixture Bot', 'personality' => 'balanced', 'difficulty' => 'easy',
        ], $this->owner->accountId);
        $this->command($this->owner, 'room.bot.add', $room, ['player_id' => $bot['player_id'], 'seat_no' => 1, 'amount' => 5_000]);
        $this->authority->tick();
        self::assertSame($bot['player_id'], $this->game->turnTask($room)['acting_player_id']);
        return $room;
    }

    private function startBusyBotWrite(string $room): PDO
    {
        $lock = $this->lock();
        $turn = $this->game->turnTask($room);
        $this->now = $turn['deadline_ms'];
        $this->authority->tick();
        self::assertSame(1, $this->strategy->calls);
        self::assertSame($turn, $this->game->turnTask($room));
        return $lock;
    }

    private function seat(string $room, Principal $actor, string $connection, int $number): void
    {
        $this->command($actor, 'room.seat', $room, ['seat_no' => $number, 'amount' => 5_000]);
        $this->authority->connect($connection, $actor, $room);
        $this->command($actor, 'room.ready', $room, ['ready' => true]);
    }

    private function login(string $username): Principal
    {
        return $this->services->auth->principal(($this->services->auth->prepareLogin($username, $this->password))()['token']);
    }

    private function command(Principal $actor, string $type, ?string $room, array $payload): array
    {
        return $this->authority->command($actor, $type, $room, $payload, 'contention-' . ++$this->requests);
    }

    private function state(string $room): array
    {
        return $this->authority->snapshot($this->owner, $room);
    }

    private function ownerSeat(string $room): array
    {
        return $this->services->store->one('SELECT status FROM room_seats WHERE room_id=? AND player_id=?', [$room, $this->owner->playerId]);
    }

    private function persistedHands(string $room): int
    {
        return $this->services->store->one('SELECT count(*) AS total FROM hands WHERE room_id=?', [$room])['total'];
    }

    private function lock(): PDO
    {
        $connection = new PDO('sqlite:' . $this->services->store->path, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $connection->exec('BEGIN IMMEDIATE');
        return $connection;
    }
}
