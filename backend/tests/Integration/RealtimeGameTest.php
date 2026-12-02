<?php

declare(strict_types=1);

namespace MetPoker\Tests\Integration;

use MetPoker\Application\ApplicationError;
use MetPoker\Application\Identity\Principal;
use MetPoker\Application\Persistence\Clock;
use MetPoker\Application\Realtime\GameService;
use MetPoker\Application\Realtime\PreparedCommand;
use MetPoker\Application\Realtime\RoomService;
use MetPoker\Domain\Bot\Context\BotDecisionContext;
use MetPoker\Domain\Bot\Contracts\BotStrategy;
use MetPoker\Domain\Bot\Decision\BotDecision;
use MetPoker\Domain\Poker\Betting\ActionType;
use MetPoker\Domain\Poker\Contracts\RandomSource;
use MetPoker\Infrastructure\Persistence\SqliteStore;
use MetPoker\Infrastructure\PhaseTwo\Services;
use PHPUnit\Framework\TestCase;

final class RealtimeGameTest extends TestCase
{
    private string $directory;
    private SqliteStore $store;
    private Services $services;
    private GameService $game;
    private RoomService $rooms;
    private Clock $clock;
    private RandomSource $shuffle;
    private array $owner;
    private int $time = 10_000;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'metpoker-live-' . bin2hex(random_bytes(12));
        self::assertTrue(mkdir($this->directory, 0700));
        $this->store = SqliteStore::temporary($this->directory);
        $this->clock = new class implements Clock {
            public function now(): int { return 1_800_000_000; }
        };
        $this->services = new Services($this->store, random_bytes(32), $this->clock);
        $this->services->migrations->migrate();
        $this->owner = $this->services->identity->bootstrapAdmin('live_owner', 'Owner', bin2hex(random_bytes(16)));
        $this->services->settings->update(['registration_open' => true], $this->owner['account_id']);
        $this->rooms = new RoomService($this->store, $this->services->funds, $this->clock, $this->services->ids, $this->services->bots);
        $this->shuffle = new class implements RandomSource {
            public int $calls = 0;
            public function nextInt(int $minimum, int $maximum): int
            {
                ++$this->calls;
                return $minimum;
            }
        };
        $this->game = $this->newGame();
    }

    protected function tearDown(): void
    {
        $this->store->close();
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            self::assertTrue(unlink($file));
        }
        self::assertTrue(rmdir($this->directory));
    }

    public function testNormalStartAndTerminalRetryOnlyInstallAfterTheSameCandidateCommits(): void
    {
        $players = [$this->owner, $this->register('live_peer')];
        $connected = array_column($players, 'player_id');
        $this->room('formal', 'normal', $players);
        $version = $this->version('formal');
        $start = $this->game->prepareStart('formal', $connected);
        $this->forcedRollback($start);
        self::assertSame([], $this->game->projection('formal', $connected[0]));
        self::assertSame($version, $this->version('formal'));
        self::assertSame([], $this->store->all('SELECT id FROM hands'));
        self::assertSame(52, $this->shuffle->calls);
        ($start->onBusy)();
        self::assertSame($start, $this->game->prepareStart('formal', $connected));
        $started = $this->commit($start);
        self::assertSame($version + 1, $started['state_version']);
        self::assertSame('STARTED', $this->store->one('SELECT status FROM hands')['status']);
        self::assertSame(52, $this->shuffle->calls);

        $turn = $this->game->turnTask('formal');
        $original = $this->game->projection('formal', $connected[0]);
        $first = $this->action('formal', $players[0], 'all_in', $connected);
        $this->forcedRollback($first);
        self::assertEquals($original, $this->game->projection('formal', $connected[0]));
        self::assertSame($turn, $this->game->turnTask('formal'));
        self::assertSame($version + 1, $this->version('formal'));
        self::assertSame($version + 2, $this->commit($first)['state_version']);

        $secondTurn = $this->game->turnTask('formal');
        $second = $this->action('formal', $players[1], 'call', $connected);
        $firstAttempt = $this->forcedRollback($second);
        ($second->onBusy)();
        self::assertTrue($this->game->pendingSettlement('formal'));
        self::assertSame('STARTED', $this->store->one('SELECT status FROM hands')['status']);
        self::assertSame([], $this->store->all('SELECT * FROM hand_settlements'));
        self::assertSame([], $this->store->all('SELECT * FROM private_hole_cards_encrypted'));
        self::assertSame([], $this->game->projection('formal', null)['pot_awards']);
        self::assertSame([], $this->game->projection('formal', null)['board']);
        self::assertSame($secondTurn, $this->game->turnTask('formal'));
        self::assertSame($version + 2, $this->version('formal'));
        self::assertSame([10_000, 10_000], array_column($this->store->all('SELECT balance FROM table_escrows'), 'balance'));

        try {
            $this->action('formal', $players[1], 'fold', $connected);
            self::fail('The pending terminal action could be replaced.');
        } catch (ApplicationError $error) {
            self::assertSame('ROOM_STATE_CONFLICT', $error->errorCode);
        }
        self::assertNull($this->game->prepareStart('formal', $connected));
        self::assertSame($second, $this->game->prepareTick('formal', $connected));
        $settled = $this->commit($second);
        self::assertSame($firstAttempt, $settled);
        self::assertTrue($settled['settled']);
        self::assertSame($version + 3, $settled['state_version']);
        self::assertSame('SETTLED', $this->store->one('SELECT status FROM hands')['status']);
        self::assertFalse($this->game->pendingSettlement('formal'));
        self::assertSame(52, $this->shuffle->calls);
        self::assertSame(20_000, array_sum(array_column($this->store->all('SELECT balance FROM table_escrows'), 'balance')));
        self::assertSame(1, $this->services->funds->statistics($connected[0])['hands_played']);
        self::assertCount(2, $this->store->all('SELECT * FROM private_hole_cards_encrypted'));
    }

    public function testPracticeSettlementOnlyWritesTemporaryStacksAndProjectsOwnCards(): void
    {
        $players = [$this->owner, $this->register('practice_peer')];
        $connected = array_column($players, 'player_id');
        $this->room('practice', 'practice', $players);
        self::assertNull($this->game->prepareStart('practice', [$connected[0]]));
        $this->store->execute("UPDATE room_seats SET ready=0 WHERE room_id='practice' AND seat_no=2");
        self::assertNull($this->game->prepareStart('practice', $connected));
        $this->store->execute("UPDATE room_seats SET ready=1 WHERE room_id='practice' AND seat_no=2");
        $wallets = $this->store->all('SELECT * FROM wallets');
        $ledger = $this->store->all('SELECT * FROM ledger_transactions');
        $stats = $this->store->all('SELECT * FROM player_stats');

        $this->commit($this->game->prepareStart('practice', $connected));
        $first = $this->game->projection('practice', $connected[0]);
        $second = $this->game->projection('practice', $connected[1]);
        $spectator = $this->game->projection('practice', null);
        self::assertCount(2, $first['hole_cards']);
        self::assertCount(2, $second['hole_cards']);
        self::assertSame([], array_intersect($first['hole_cards'], $second['hole_cards']));
        self::assertArrayNotHasKey('hole_cards', $spectator);
        self::assertArrayNotHasKey('legal_actions', $spectator);
        self::assertSame([], get_object_vars($spectator['public_revealed_cards']));

        $this->commit($this->action('practice', $players[0], 'fold', $connected));
        self::assertSame('SETTLED', $this->game->projection('practice', null)['phase']);
        self::assertSame('between_hands', $this->rooms->room('practice')['status']);
        $stacks = array_column($this->rooms->seats('practice'), 'stack');
        self::assertSame([9_950, 10_050], $stacks);
        self::assertSame($wallets, $this->store->all('SELECT * FROM wallets'));
        self::assertSame($ledger, $this->store->all('SELECT * FROM ledger_transactions'));
        self::assertSame($stats, $this->store->all('SELECT * FROM player_stats'));
        self::assertSame([], $this->store->all('SELECT id FROM hands'));
    }

    public function testSingleHumanPauseKeepsBothCausesAndResumesWithoutOldTask(): void
    {
        $bot = $this->bot();
        $human = $this->owner['player_id'];
        $this->room('solo', 'practice', [$this->owner, $bot]);
        $this->commit($this->game->prepareStart('solo', [$human]));
        $original = $this->game->turnTask('solo');
        $this->time += 6_000;
        $this->commit($this->game->prepareCommand($this->principal($this->owner), 'room.pause', 'solo', [], 'pause', [$human]));
        self::assertSame(24_000, $this->game->projection('solo', $human)['remaining_ms']);
        self::assertNull($this->game->turnTask('solo'));
        $this->commit($this->game->connectionChanged('solo', []));
        self::assertSame(['manual', 'disconnect'], $this->game->projection('solo', null)['pause_reasons']);
        $this->time += 40_000;
        self::assertNull($this->game->prepareTick('solo', []));
        self::assertNull($this->game->prepareTurnTask('solo', $original));
        $this->commit($this->game->connectionChanged('solo', [$human]));
        self::assertSame(['manual'], $this->game->projection('solo', null)['pause_reasons']);
        self::assertSame(24_000, $this->game->projection('solo', $human)['remaining_ms']);
        $this->commit($this->game->prepareCommand($this->principal($this->owner), 'room.resume', 'solo', [], 'resume', [$human]));
        $resumed = $this->game->turnTask('solo');
        self::assertSame($this->time + 24_000, $resumed['deadline_ms']);
        self::assertSame($original['turn_id'], $resumed['turn_id']);
        self::assertGreaterThan($original['timer_generation'], $resumed['timer_generation']);
        self::assertNull($this->game->prepareTurnTask('solo', $original));
        $this->commit($this->action('solo', $this->owner, 'call', [$human]));
        self::assertSame(3_000, $this->game->projection('solo', null)['duration_ms']);
    }

    public function testSoloDisconnectExpiryDoesNotDisqualifyAnAllInPlayer(): void
    {
        $human = $this->owner['player_id'];
        $bot = $this->bot();
        $this->room('expiry', 'practice', [$this->owner, $bot]);
        $this->commit($this->game->prepareStart('expiry', [$human]));
        $this->commit($this->action('expiry', $this->owner, 'all_in', [$human]));
        self::assertTrue($this->game->projection('expiry', null)['players'][0]['all_in']);
        $this->commit($this->game->connectionChanged('expiry', []));
        $this->time += 119_999;
        self::assertNull($this->game->prepareTick('expiry', []));
        ++$this->time;
        $this->commit($this->game->connectionChanged('expiry', [$human]));
        self::assertSame('pending_leave', $this->rooms->seats('expiry')[0]['status']);
        self::assertFalse($this->game->projection('expiry', null)['paused']);
        $result = $this->commit($this->game->prepareTick('expiry', []));
        self::assertTrue($result['settled']);
        self::assertFalse($this->game->projection('expiry', null)['players'][0]['folded']);
        self::assertGreaterThan(0, $this->game->projection('expiry', null)['players'][0]['pot_awarded']);
        self::assertNull($this->game->prepareStart('expiry', []));
    }

    public function testBotDecisionIsNotRepeatedWhenItsDatabaseWriteRetries(): void
    {
        $strategy = new class implements BotStrategy {
            public int $calls = 0;

            public function decide(BotDecisionContext $context): BotDecision
            {
                ++$this->calls;
                return BotDecision::forContext($context, ActionType::Check);
            }
        };
        $this->game = $this->newGame($strategy);
        $human = $this->owner['player_id'];
        $this->room('bot-retry', 'practice', [$this->owner, $this->bot()]);
        $this->commit($this->game->prepareStart('bot-retry', [$human]));
        $this->commit($this->action('bot-retry', $this->owner, 'call', [$human]));
        $botTask = $this->game->turnTask('bot-retry');
        $this->time = $botTask['deadline_ms'];
        $botAction = $this->game->prepareTurnTask('bot-retry', $botTask);
        self::assertSame(1, $strategy->calls);
        $before = $this->game->projection('bot-retry', $human);
        $this->forcedRollback($botAction);
        ($botAction->onBusy)();
        self::assertEquals($before, $this->game->projection('bot-retry', $human));
        self::assertSame($botTask, $this->game->turnTask('bot-retry'));
        self::assertSame($botAction, $this->game->prepareTick('bot-retry', [$human]));
        self::assertSame(1, $strategy->calls);
        $this->commit($botAction);
        self::assertSame(1, $strategy->calls);
        self::assertCount(3, $this->game->projection('bot-retry', null)['board']);
        self::assertNull($this->game->prepareTurnTask('bot-retry', $botTask));
    }

    public function testFoldedDisconnectedHumanStillCountsForPauseAndOtherHumanTimesOut(): void
    {
        $other = $this->register('other_seated');
        $players = [$this->owner['player_id'], $other['player_id']];
        $this->room('multi', 'practice', [$this->owner, $other, $this->bot()]);
        $this->commit($this->game->prepareStart('multi', $players));
        $this->commit($this->action('multi', $this->owner, 'fold', $players));
        $oldTask = $this->game->turnTask('multi');
        self::assertTrue($this->game->projection('multi', null)['players'][0]['folded']);
        self::assertNull($this->game->connectionChanged('multi', [$other['player_id']]));
        self::assertSame($oldTask, $this->game->turnTask('multi'));
        try {
            $this->game->prepareCommand($this->principal($other), 'room.pause', 'multi', [], 'pause', [$other['player_id']]);
            self::fail('The only connected human was allowed to pause a multi-human table.');
        } catch (ApplicationError $error) {
            self::assertSame('FORBIDDEN', $error->errorCode);
        }
        $this->time = $oldTask['deadline_ms'];
        $timeout = $this->commit($this->game->prepareTick('multi', [$other['player_id']]));
        self::assertTrue($timeout['settled']);
        self::assertTrue($this->game->projection('multi', null)['players'][1]['folded']);
        self::assertNull($this->game->prepareTurnTask('multi', $oldTask));
    }

    private function newGame(?BotStrategy $strategy = null): GameService
    {
        $timer = new class implements RandomSource {
            public function nextInt(int $minimum, int $maximum): int { return $maximum; }
        };
        return new GameService($this->store, $this->rooms, $this->services->settlement, $this->services->bots,
            $this->clock, $this->services->ids, $this->shuffle, $timer, clone $timer, clone $timer, fn (): int => $this->time, $strategy);
    }

    private function forcedRollback(?PreparedCommand $command): array
    {
        self::assertInstanceOf(PreparedCommand::class, $command);
        $receipt = [];
        try {
            $this->store->write(function () use ($command, &$receipt): void {
                $receipt = ($command->persist)();
                throw new ApplicationError('DATABASE_BUSY', 503);
            });
            self::fail('Prepared command committed despite injected abort.');
        } catch (ApplicationError $error) {
            self::assertSame('DATABASE_BUSY', $error->errorCode);
        }
        return $receipt;
    }

    private function commit(?PreparedCommand $command): array
    {
        self::assertInstanceOf(PreparedCommand::class, $command);
        $result = $this->store->write($command->persist);
        ($command->install)($result);
        return $result;
    }

    private function action(string $room, array $player, string $action, array $connected): PreparedCommand
    {
        return $this->game->prepareCommand($this->principal($player), 'game.action', $room,
            [...$this->game->turnTask($room), 'action' => $action], 'action-id', $connected);
    }

    private function principal(array $player): Principal
    {
        return new Principal('authenticated', $player['account_id'] . '-session', $player['account_id'],
            $player['account_id'], $player['player_id'], $player['role'], '', null, $this->clock->now() + 3_600);
    }

    private function version(string $room): int
    {
        return $this->rooms->room($room)['version'];
    }

    private function room(string $id, string $type, array $participants): void
    {
        $now = $this->clock->now();
        $this->store->execute(
            "INSERT INTO rooms(id,code,type,owner_account_id,status,config_json,created_at) VALUES (?,?,?,?,'waiting','{}',?)",
            [$id, $id, $type, $this->owner['account_id'], $now],
        );
        foreach ($participants as $index => $participant) {
            $player = $participant['player_id'];
            $seat = $index + 1;
            if ($type === 'normal') {
                $this->services->funds->buyIn($id, $player, $seat, 10_000, 'buy-' . $seat, $seat, $now);
                $this->store->execute('UPDATE room_seats SET ready=1 WHERE room_id=? AND seat_no=?', [$id, $seat]);
            } else {
                $this->store->execute("INSERT INTO room_seats(room_id,seat_no,player_id,status,updated_at,ready) VALUES (?,?,?,'occupied',?,1)",
                    [$id, $seat, $player, $now]);
                $this->store->execute('INSERT INTO practice_stacks(room_id,participant_id,balance,updated_at) VALUES (?,?,10000,?)',
                    [$id, $player, $now]);
            }
        }
    }

    private function register(string $name): array
    {
        return ($this->services->identity->prepareRegistration($name, 'Test Player', bin2hex(random_bytes(16))))();
    }

    private function bot(): array
    {
        return $this->services->bots->create(
            ['display_name' => 'Game Bot', 'personality' => 'balanced', 'difficulty' => 'normal'], $this->owner['account_id'],
        );
    }
}
