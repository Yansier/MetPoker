<?php

declare(strict_types=1);

namespace MetPoker\Tests\Integration;

use MetPoker\Application\ApplicationError;
use MetPoker\Application\Identity\Principal;
use MetPoker\Application\Realtime\RoomCleanup;
use MetPoker\Application\Realtime\GameService;
use MetPoker\Application\Realtime\RealtimeIdentity;
use MetPoker\Application\Realtime\Recovery;
use MetPoker\Application\Realtime\RoomAuthority;
use MetPoker\Application\Realtime\RoomService;
use MetPoker\Application\Realtime\Tickets;
use MetPoker\Domain\Poker\Betting\ActionType;
use MetPoker\Domain\Poker\Game\PokerHand;
use MetPoker\Domain\Poker\Table\Seat;
use MetPoker\Infrastructure\Persistence\SqliteStore;
use MetPoker\Infrastructure\PhaseTwo\Services;
use MetPoker\Tests\Support\IdentityClock;
use MetPoker\Tests\Support\DeckFactory;
use MetPoker\Tests\Support\HandDriver;
use MetPoker\Tests\Support\SeededRandomSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RoomServiceTest extends TestCase
{
    private SqliteStore $store;
    private IdentityClock $clock;
    private Services $services;
    private RoomService $rooms;
    private Principal $owner;
    private int $request = 0;

    protected function setUp(): void
    {
        $this->store = SqliteStore::temporary(sys_get_temp_dir());
        $this->clock = new IdentityClock();
        $this->services = new Services($this->store, random_bytes(32), $this->clock);
        $this->services->migrations->migrate();
        $password = bin2hex(random_bytes(16));
        $this->services->identity->bootstrapAdmin('table_owner', 'Table Owner', $password);
        $login = ($this->services->auth->prepareLogin('table_owner', $password))();
        $this->owner = $this->services->auth->principal($login['token']);
        $this->services->settings->update(['registration_open' => true], $this->owner->accountId);
        $this->rooms = new RoomService($this->store, $this->services->funds, $this->clock, $this->services->ids, $this->services->bots);
    }

    protected function tearDown(): void
    {
        $path = $this->store->path;
        $this->store->close();
        foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
            if (is_file($path . $suffix)) {
                self::assertTrue(unlink($path . $suffix));
            }
        }
    }

    public function testPasswordAndSpectatorMembershipPermitSeatingWithoutGrantingOwnership(): void
    {
        $player = $this->player('public_spectator');
        $guest = $this->guest();
        $password = bin2hex(random_bytes(8));
        $result = $this->call($this->owner, 'room.create', null, ['type' => 'normal', 'password' => $password]);
        $room = $result['room_id'];
        $this->reject('FORBIDDEN', fn () => $this->rooms->snapshot($player, $room));
        $this->reject('FORBIDDEN', fn () => $this->call($player, 'room.join', $room, ['password' => 'wrong']));
        $this->reject('FORBIDDEN', fn () => $this->call($guest, 'room.join', $room, ['password' => $password]));
        $this->call($player, 'room.join', $result['code'], ['password' => $password, 'spectator' => true]);
        $snapshot = $this->rooms->snapshot($player, $room);
        self::assertSame('spectator', $snapshot['viewer_role']);
        self::assertFalse($snapshot['viewer_is_owner']);
        self::assertTrue($snapshot['has_password']);
        self::assertArrayNotHasKey('password_hash', $snapshot);
        $this->reject('FORBIDDEN', fn () => $this->call($player, 'room.config', $room, ['auto_next_hand' => false]));
        $bought = $this->call($player, 'room.seat', $room, ['seat_no' => 1, 'amount' => 5_000]);
        self::assertSame(5_000, $bought['stack']);
        self::assertSame('seated', $this->rooms->snapshot($player, $room)['viewer_role']);
        self::assertFalse($this->rooms->seats($room)[0]['ready']);
        self::assertSame(95_000, $this->services->funds->wallet($player->playerId)['balance']);
    }

    public function testRestrictedPrincipalCannotJoinAndAdminCanCloseWithoutGainingRoomView(): void
    {
        $owner = $this->player('ordinary_owner');
        $other = $this->player('restricted_test');
        $room = $this->create($owner, 'normal');
        $this->call($owner, 'room.seat', $room, ['seat_no' => 1]);
        $reset = $this->services->identity->issueReset($this->owner, $other->accountId, 'Room fixture');
        $limited = $this->services->auth->exchangeReset($reset['reset_credential']);
        $restricted = $this->services->auth->principal($limited['token']);
        $this->reject('PASSWORD_CHANGE_REQUIRED', fn () => $this->call($restricted, 'room.join', $room));
        $this->reject('FORBIDDEN', fn () => $this->rooms->snapshot($this->owner, $room));
        $this->reject('FORBIDDEN', fn () => $this->call($this->owner, 'room.config', $room, ['action_seconds' => 3]));
        $this->reject('FORBIDDEN', fn () => $this->call($owner, 'room.bot.add', $room,
            ['player_id' => $other->playerId, 'seat_no' => 2]));
        $this->reject('VALIDATION_ERROR', fn () => $this->call($this->owner, 'room.close', $room));
        self::assertFalse($this->rooms->snapshot($owner, $room)['closing']);
        $close = $this->call($this->owner, 'room.close', $room, ['reason' => 'Room fixture']);
        self::assertSame('queued', $close['outcome']);
        $audit = $this->store->one("SELECT actor_account_id FROM admin_audit_logs WHERE action='room.close_requested' AND target_id=?", [$room]);
        self::assertSame($this->owner->accountId, $audit['actor_account_id']);
        $this->endBoundary($room);
        self::assertSame('closed', $this->rooms->snapshot($owner, $room)['status']);
        self::assertSame(100_000, $this->services->funds->wallet($owner->playerId)['balance']);
    }

    public function testAdministrativeCloseOfOwnRoomAuditsReasonAndRequiresCurrentReauthentication(): void
    {
        $managed = $this->create($this->owner, 'normal');
        self::assertSame('queued', $this->call($this->owner, 'room.close', $managed, ['reason' => 'Review own room'])['outcome']);
        $audit = $this->store->one("SELECT summary_json FROM admin_audit_logs WHERE action='room.close_requested' AND target_id=?", [$managed]);
        self::assertSame('Review own room', json_decode($audit['summary_json'], true, flags: JSON_THROW_ON_ERROR)['reason']);
        $room = $this->create($this->owner, 'normal');
        $this->clock->seconds += 900;
        $this->reject('REAUTHENTICATION_REQUIRED', fn () => $this->call($this->owner, 'room.close', $room, ['reason' => 'Review own room']));
        self::assertFalse($this->rooms->snapshot($this->owner, $room)['closing']);
        self::assertSame('queued', $this->call($this->owner, 'room.close', $room)['outcome']);
        self::assertNull($this->store->one("SELECT id FROM admin_audit_logs WHERE action='room.close_requested' AND target_id=?", [$room]));
    }

    public function testPracticeWalletIsolationAndGlobalPermanentSeat(): void
    {
        $bot = $this->bot();
        $guest = $this->guest();
        $room = $this->create($guest, 'practice');
        $normal = $this->create($this->owner, 'normal');
        $this->call($this->owner, 'room.join', $room);
        $before = $this->services->funds->verifyAccounting();
        $this->call($this->owner, 'room.seat', $room, ['seat_no' => 1, 'amount' => 5_000]);
        $this->call($guest, 'room.seat', $room, ['seat_no' => 2, 'amount' => 4_000]);
        $this->call($guest, 'room.bot.add', $room, ['player_id' => $bot, 'seat_no' => 3]);
        $this->reject('ROOM_STATE_CONFLICT', fn () => $this->call($this->owner, 'room.seat', $normal, ['seat_no' => 1]));
        $this->reject('ROOM_STATE_CONFLICT', fn () => $this->call($this->owner, 'room.bot.add', $normal, ['player_id' => $bot, 'seat_no' => 2]));
        $this->call($guest, 'room.buy_in', $room, ['amount' => 2_000, 'kind' => 'temporary']);
        self::assertSame([5_000, 6_000, 10_000], array_column($this->rooms->seats($room), 'stack'));
        self::assertSame([false, false, true], array_column($this->rooms->seats($room), 'ready'));
        $this->call($guest, 'room.close', $room);
        $this->endBoundary($room);
        self::assertSame('closed', $this->rooms->room($room)['status']);
        self::assertSame([], $this->rooms->seats($room));
        self::assertSame(['total' => 0], $this->store->one('SELECT COUNT(*) AS total FROM practice_stacks'));
        self::assertSame($before, $this->services->funds->verifyAccounting());
        self::assertSame(0, $this->services->funds->statistics($bot)['hands_played']);
    }

    public function testQueuedRequestsRecheckSessionAndUseLiveRoomVersionAtBoundary(): void
    {
        $retired = $this->player('leaving_before_queue');
        $room = $this->create($this->owner, 'normal');
        $this->call($retired, 'room.join', $room);
        $this->call($this->owner, 'room.seat', $room, ['seat_no' => 1, 'amount' => 5_000]);
        $this->store->execute("UPDATE rooms SET status='active' WHERE id=?", [$room]);
        $queued = $this->call($this->owner, 'room.buy_in', $room, ['amount' => 1_000]);
        $this->call($retired, 'room.seat', $room, ['seat_no' => 2]);
        self::assertSame('queued', $queued['outcome']);
        self::assertNull($this->rooms->snapshot($this->owner, $room)['seats'][0]['stack']);
        self::assertSame(95_000, $this->services->funds->wallet($this->owner->playerId)['balance']);
        $this->services->auth->logout($retired);
        $this->store->execute("UPDATE rooms SET status='between_hands' WHERE id=?", [$room]);
        $applied = $this->rooms->boundary($room, 'finished', [$this->owner->playerId]);
        $rejected = $this->rooms->boundary($room, 'finished', [$this->owner->playerId]);
        self::assertSame('applied', $applied['queued_result']['status']);
        self::assertSame('AUTH_REQUIRED', $rejected['queued_result']['code']);
        self::assertSame($applied['state_version'] + 1, $rejected['state_version']);
        self::assertSame(94_000, $this->services->funds->wallet($this->owner->playerId)['balance']);
        self::assertSame(100_000, $this->services->funds->wallet($retired->playerId)['balance']);
        self::assertCount(1, $this->rooms->seats($room));
    }

    public static function changedAdmissions(): array
    {
        return ['leave seat' => ['seat'], 'leave room' => ['room'], 'owner kick' => ['kick'],
            'seat occupied by another' => ['another'], 'same player reseats' => ['reseat']];
    }

    #[DataProvider('changedAdmissions')]
    public function testQueuedTopUpCannotChangeTheOriginalAdmission(string $change): void
    {
        [$room, $player, $hand, $authority] = $this->queuedTopUpFixture();
        $oldAdmission = $this->rooms->seats($room)[1]['occupied_order'];
        $this->call($change === 'kick' ? $this->owner : $player, 'room.leave', $room,
            ['seat_no' => 2, 'leave_room' => $change === 'room']);
        $this->completeTopUpFixtureHand($room, $hand);
        self::assertSame('seat.vacated', $this->rooms->boundary($room, $hand->handId(), [])['outcome']);
        self::assertSame(99_950, $this->services->funds->wallet($player->playerId)['balance']);

        if ($change === 'another' || $change === 'reseat') {
            $next = $player;
            if ($change === 'another') {
                $next = $this->player('other_occupant');
                $this->call($next, 'room.join', $room);
            }
            $this->call($next, 'room.seat', $room, ['seat_no' => 2, 'amount' => 5_000]);
            self::assertNotSame($oldAdmission, $this->rooms->seats($room)[1]['occupied_order']);
        }

        $before = $this->topUpState($room, $player);
        $result = $this->rooms->boundary($room, $hand->handId(), []);
        self::assertSame($before, $this->topUpState($room, $player), 'The queued top-up must not affect a vacated or new admission.');
        self::assertSame('rejected', $result['queued_result']['status']);
        self::assertSame('SEAT_ADMISSION_CHANGED', $result['queued_result']['code']);
        self::assertFalse($this->rooms->boundary($room, $hand->handId(), [])['more']);

        if ($change === 'room' || $change === 'kick') {
            $this->reject('FORBIDDEN', fn () => $authority->command($player, 'room.buy_in', $room, ['amount' => 2_000], 'old-top-up'));
        } else {
            $replayed = $authority->command($player, 'room.buy_in', $room, ['amount' => 2_000], 'old-top-up');
            self::assertSame('rejected', $replayed['outcome']);
            self::assertSame('SEAT_ADMISSION_CHANGED', $replayed['code']);
        }
        self::assertSame($before, $this->topUpState($room, $player));
    }

    public function testQueuedTopUpWithUnchangedAdmissionReplaysItsTerminalReceipt(): void
    {
        [$room, $player, $hand, $authority] = $this->queuedTopUpFixture();
        $before = $this->store->one("SELECT fingerprint,expires_at FROM request_dedup WHERE request_id='old-top-up'");
        $this->completeTopUpFixtureHand($room, $hand);
        $result = $this->rooms->boundary($room, $hand->handId(), []);
        self::assertSame('applied', $result['queued_result']['status']);
        $state = $this->topUpState($room, $player);
        self::assertSame([93_000, 6_950, 1], [$state['wallet'], $state['escrow'], $state['topups']]);
        $replayed = $authority->command($player, 'room.buy_in', $room, ['amount' => 2_000], 'old-top-up');
        self::assertSame('applied', $replayed['outcome']);
        self::assertSame($result['state_version'], $replayed['state_version']);
        self::assertSame($before, $this->store->one("SELECT fingerprint,expires_at FROM request_dedup WHERE request_id='old-top-up'"));
        $this->reject('IDEMPOTENCY_KEY_REUSED', fn () => $authority->command($player, 'room.buy_in', $room, ['amount' => 2_001], 'old-top-up'));
        self::assertSame($state, $this->topUpState($room, $player));
    }

    public static function deferredBuyIns(): array
    {
        return ['open seat' => [false], 'already seated through a different command' => [true]];
    }

    #[DataProvider('deferredBuyIns')]
    public function testQueuedBuyInNeverBecomesATopUp(bool $alreadySeated): void
    {
        [$room, , $hand, $authority] = $this->queuedTopUpFixture();
        $arriving = $this->player('queued_buy_in');
        $this->call($arriving, 'room.join', $room);
        $payload = ['seat_no' => 3, 'amount' => 5_000];
        self::assertSame('queued', $authority->command($arriving, 'room.buy_in', $room, $payload, 'pending-buy-in')['outcome']);
        $this->completeTopUpFixtureHand($room, $hand);
        $this->rooms->boundary($room, $hand->handId(), []);
        if ($alreadySeated) {
            $this->call($arriving, 'room.seat', $room, ['seat_no' => 3, 'amount' => 5_000]);
        }
        $resolution = $this->rooms->boundary($room, $hand->handId(), [])['queued_result'];
        self::assertSame($alreadySeated ? 'rejected' : 'applied', $resolution['status']);
        if ($alreadySeated) {
            self::assertSame('SEAT_ADMISSION_CHANGED', $resolution['code']);
        }
        $state = $this->topUpState($room, $arriving);
        self::assertSame([95_000, 5_000, 3, 1], [$state['wallet'], $state['escrow'], $state['buyins'], $state['topups']]);
        self::assertSame($resolution['status'], $authority->command($arriving, 'room.buy_in', $room, $payload, 'pending-buy-in')['outcome']);
        self::assertSame($state, $this->topUpState($room, $arriving));
    }

    public function testQueuedTopUpWithoutRecordedAdmissionFailsClosed(): void
    {
        [$room, $player, $hand, $authority] = $this->queuedTopUpFixture();
        $this->store->execute("UPDATE room_pending SET payload_json=json_remove(payload_json,'$._admission_intent') WHERE room_id=?", [$room]);
        $this->completeTopUpFixtureHand($room, $hand);
        $before = $this->topUpState($room, $player);
        $result = $this->rooms->boundary($room, $hand->handId(), []);
        self::assertSame('rejected', $result['queued_result']['status']);
        self::assertSame('SEAT_ADMISSION_CHANGED', $result['queued_result']['code']);
        self::assertSame('rejected', $authority->command($player, 'room.buy_in', $room, ['amount' => 2_000], 'old-top-up')['outcome']);
        self::assertSame($before, $this->topUpState($room, $player));
    }

    public function testQueuedTopUpDoesNotAcceptClientSelectedAdmissionOrOperation(): void
    {
        [$room, $player, , $authority] = $this->queuedTopUpFixture();
        $expected = $this->store->all('SELECT payload_json FROM room_pending WHERE room_id=?', [$room]);
        $this->reject('ROOM_STATE_CONFLICT', fn () => $authority->command($player, 'room.buy_in', $room,
            ['amount' => 2_000, 'seat_no' => 1], 'wrong-admission'));
        $this->reject('VALIDATION_ERROR', fn () => $authority->command($player, 'room.buy_in', $room,
            ['amount' => 2_000, 'kind' => 'temporary'], 'wrong-kind'));
        $this->reject('VALIDATION_ERROR', fn () => $authority->command($player, 'room.buy_in', $room,
            ['amount' => 2_000, '_admission_intent' => ['operation' => 'buy_in']], 'claimed-operation'));
        self::assertSame($expected, $this->store->all('SELECT payload_json FROM room_pending WHERE room_id=?', [$room]));
        $bound = json_decode($expected[0]['payload_json'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(2, $bound['seat_no']);
        self::assertSame(['operation' => 'top_up', 'occupied_order' => $this->rooms->seats($room)[1]['occupied_order']],
            $bound['_admission_intent']);
    }

    public function testClosingRoomTerminatesQueuedTopUpBeforeRetainedReceiptCanBeReplayed(): void
    {
        [$room, $player, $hand, $authority] = $this->queuedTopUpFixture();
        $this->call($this->owner, 'room.close', $room);
        $this->completeTopUpFixtureHand($room, $hand);
        $this->endBoundary($room, $hand->handId());
        $before = $this->topUpState($room, $player);
        self::assertSame([99_950, 0, 0], [$before['wallet'], $before['escrow'], $before['topups']]);
        self::assertSame('closed', $this->rooms->room($room)['status']);
        $replayed = $authority->command($player, 'room.buy_in', $room, ['amount' => 2_000], 'old-top-up');
        self::assertSame('rejected', $replayed['outcome']);
        self::assertSame('ROOM_STATE_CONFLICT', $replayed['code']);
        self::assertSame($before, $this->topUpState($room, $player));
    }

    public function testRecoveryRejectsQueuedTopUpAndPreservesOriginalFunds(): void
    {
        [$room, $player, $hand, $authority] = $this->queuedTopUpFixture();
        $recover = new Recovery($this->store, $this->services->settlement, $this->services->funds, $this->clock, $this->services->audit);
        self::assertSame(['closed' => 1, 'voided' => 1, 'returned' => 2, 'quarantined' => []], $recover->run());
        self::assertSame('VOIDED', $this->store->one('SELECT status FROM hands WHERE id=?', [$hand->handId()])['status']);
        $before = $this->topUpState($room, $player);
        self::assertSame([100_000, 0, 0], [$before['wallet'], $before['escrow'], $before['topups']]);
        $replay = $authority->command($player, 'room.buy_in', $room, ['amount' => 2_000], 'old-top-up');
        self::assertSame(['rejected', 'ROOM_STATE_CONFLICT'], [$replay['outcome'], $replay['code']]);
        self::assertSame(['closed' => 0, 'voided' => 0, 'returned' => 0, 'quarantined' => []], $recover->run());
        self::assertSame($before, $this->topUpState($room, $player));
    }

    public function testConcurrentNormalAndPracticeAdmissionAllowsOnePermanentSeat(): void
    {
        $normal = $this->create($this->owner, 'normal');
        $practice = $this->create($this->owner, 'practice');
        $process = null;
        $pipes = [];
        try {
            $this->store->write(function () use ($practice, $normal, &$process, &$pipes): void {
                $process = proc_open([PHP_BINARY, dirname(__DIR__) . '/Support/room-seat-race-worker.php', $this->store->path,
                    $practice, $this->owner->sessionId], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes,
                    options: ['bypass_shell' => true]);
                self::assertIsResource($process);
                fclose($pipes[0]);
                self::assertSame('ready', trim((string) fgets($pipes[1])));
                $this->call($this->owner, 'room.seat', $normal, ['seat_no' => 1, 'amount' => 5_000]);
            });
            self::assertSame('ROOM_STATE_CONFLICT', trim((string) stream_get_contents($pipes[1])));
            self::assertSame('', trim((string) stream_get_contents($pipes[2])));
        } finally {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            if (is_resource($process)) {
                $exit = proc_close($process);
            }
        }
        self::assertSame(0, $exit);
        self::assertSame([], $this->rooms->seats($practice));
        self::assertSame([$this->owner->playerId], array_column($this->rooms->seats($normal), 'player_id'));
        self::assertSame(5_000, $this->services->funds->verifyAccounting()['escrow_total']);
    }

    public function testOwnerTransferUsesAdmissionOrderAndPendingLeavePreventsASecondSeat(): void
    {
        $first = $this->player('joined_first');
        $second = $this->player('joined_second');
        $room = $this->create($this->owner, 'normal');
        $other = $this->create($this->owner, 'practice');
        $this->call($this->owner, 'room.seat', $room, ['seat_no' => 1]);
        $this->call($first, 'room.join', $room);
        $this->call($first, 'room.seat', $room, ['seat_no' => 4]);
        $this->call($second, 'room.join', $room);
        $this->call($second, 'room.seat', $room, ['seat_no' => 2]);
        $this->store->execute("UPDATE rooms SET status='active' WHERE id=?", [$room]);
        $this->call($this->owner, 'room.leave', $room, ['seat_no' => 1], [$first->playerId, $second->playerId]);
        self::assertSame('pending_leave', $this->rooms->seats($room)[0]['status']);
        self::assertSame($first->accountId, $this->rooms->room($room)['owner_account_id']);
        self::assertSame(90_000, $this->services->funds->wallet($this->owner->playerId)['balance']);
        $this->reject('ROOM_STATE_CONFLICT', fn () => $this->call($this->owner, 'room.seat', $other, ['seat_no' => 1]));
        $this->store->execute("UPDATE rooms SET status='between_hands' WHERE id=?", [$room]);
        $this->endBoundary($room, 'finished');
        $this->endBoundary($room, 'finished');
        self::assertSame(100_000, $this->services->funds->wallet($this->owner->playerId)['balance']);
        self::assertSame(['total' => 1], $this->store->one("SELECT COUNT(*) AS total FROM ledger_transactions WHERE business_type='LEAVE_RETURN'"));
        self::assertSame(10_000, $this->call($this->owner, 'room.seat', $other, ['seat_no' => 1])['stack']);
    }

    public function testPracticeBotConfigAndReadinessApplyOnlyAtHandBoundary(): void
    {
        $bot = $this->bot();
        $room = $this->create($this->owner, 'practice');
        $this->call($this->owner, 'room.seat', $room, ['seat_no' => 1]);
        $this->call($this->owner, 'room.ready', $room, ['ready' => true]);
        $this->call($this->owner, 'room.bot.add', $room, ['player_id' => $bot, 'seat_no' => 2]);
        $this->store->execute("UPDATE rooms SET status='active' WHERE id=?", [$room]);
        $changed = $this->call($this->owner, 'room.config', $room, ['auto_next_hand' => false, 'allow_spectators' => false]);
        self::assertTrue($changed['effective_immediately']);
        self::assertTrue($changed['effective_next_hand']);
        self::assertTrue($this->rooms->room($room)['config']['auto_next_hand']);
        self::assertFalse($this->rooms->room($room)['config']['allow_spectators']);
        $this->reject('ROOM_STATE_CONFLICT', fn () => $this->call($this->owner, 'room.config', $room, ['big_blind' => 200]));
        $change = $this->services->bots->update($bot, ['difficulty' => 'hard', 'expected_version' => 1], $this->owner->accountId);
        self::assertSame('normal', $this->services->bots->snapshot($bot)['profile']['difficulty']);
        self::assertSame(2, $change['pending']['version']);
        $this->store->execute("UPDATE rooms SET status='between_hands' WHERE id=?", [$room]);
        $this->endBoundary($room, 'finished');
        self::assertSame([false, true], array_column($this->rooms->seats($room), 'ready'));
        self::assertFalse($this->rooms->room($room)['config']['auto_next_hand']);
        self::assertSame('hard', $this->services->bots->snapshot($bot)['profile']['difficulty']);
        $this->call($this->owner, 'room.ready', $room, ['ready' => true]);
        $this->endBoundary($room, 'finished');
        self::assertTrue($this->rooms->seats($room)[0]['ready']);
    }

    public function testIdleSpectatorsAndGuestOwnerExpiryUseControlledTime(): void
    {
        $empty = $this->create($this->owner, 'practice');
        $watch = $this->create($this->owner, 'practice');
        $guest = $this->guest();
        $guestRoom = $this->create($guest, 'practice');
        $this->clock->seconds += 900;
        $this->rooms->maintenance($empty, []);
        $this->rooms->maintenance($watch, [$this->owner->playerId]);
        self::assertSame(0, $this->rooms->room($empty)['closing_requested']);
        self::assertSame(1, $this->rooms->room($watch)['closing_requested']);
        self::assertTrue($this->rooms->needsBoundary($watch));
        $this->clock->seconds += 900;
        $this->rooms->maintenance($empty, []);
        self::assertSame(1, $this->rooms->room($empty)['closing_requested']);
        $this->store->execute('UPDATE guest_sessions SET revoked_at=? WHERE id=?', [$this->clock->now(), $guest->sessionId]);
        $this->rooms->maintenance($guestRoom, []);
        $this->endBoundary($guestRoom);
        self::assertSame('closed', $this->rooms->room($guestRoom)['status']);
        self::assertSame($this->clock->now(), $this->rooms->room($guestRoom)['closed_at']);
        self::assertFalse($this->rooms->needsBoundary($guestRoom));
    }

    public function testPostRetentionCleanupPreservesLiveReceiptsConnectionsAndReferencedGuests(): void
    {
        $guest = $this->guest();
        $practice = $this->create($guest, 'practice');
        $this->call($guest, 'room.seat', $practice, ['seat_no' => 1]);
        $this->call($guest, 'room.close', $practice);
        $this->endBoundary($practice);
        $normal = $this->create($this->owner, 'normal');
        $this->call($this->owner, 'room.seat', $normal, ['seat_no' => 1]);
        $this->call($this->owner, 'room.close', $normal);
        $this->endBoundary($normal);
        $attached = $this->guest();
        $open = $this->create($this->owner, 'practice');
        $this->call($attached, 'room.join', $open);
        $this->call($attached, 'room.seat', $open, ['seat_no' => 1]);
        $orphan = $this->guest();
        $this->store->execute('UPDATE guest_sessions SET revoked_at=? WHERE id=?', [$this->clock->now(), $orphan->sessionId]);
        self::assertSame(['practice_rooms' => 0, 'guest_sessions' => 1], $this->rooms->pruneExpired());
        self::assertNull($this->store->one('SELECT id FROM guest_sessions WHERE id=?', [$orphan->sessionId]));

        $this->clock->seconds += 60;
        $young = $this->create($this->owner, 'practice');
        $this->call($this->owner, 'room.close', $young);
        $this->endBoundary($young);
        $this->clock->seconds += 86_340;
        $now = $this->clock->now();
        $fp = hash('sha256', 'retention fixture');
        $this->store->execute("WITH RECURSIVE cnt(n) AS (SELECT 1 UNION ALL SELECT n+1 FROM cnt WHERE n<130)
            INSERT INTO request_dedup(principal_id,request_id,fingerprint,result_code,response_json,expires_at,room_id)
            SELECT ?, 'retention:'||n, ?, 200, '{}', ?, ? FROM cnt", [$guest->principalId, $fp, $now, $practice]);
        $this->store->execute("INSERT INTO request_dedup(principal_id,request_id,fingerprint,result_code,response_json,expires_at,room_id)
            VALUES (?,'retention:live',?,200,'{}',?,?)", [$guest->principalId, $fp, $now + 1, $practice]);
        $this->store->execute("INSERT INTO ws_tickets(ticket_digest,room_id,kind,session_id,principal_id,expires_at)
            VALUES (?,?,'guest',?,?,?)", [$fp, $practice, $guest->sessionId, $guest->principalId, $now]);
        $before = $this->services->funds->verifyAccounting();
        self::assertSame(['practice_rooms' => 0, 'guest_sessions' => 0], $this->rooms->pruneExpired());
        $this->store->execute("UPDATE request_dedup SET expires_at=? WHERE room_id=? AND request_id='retention:live'", [$now, $practice]);
        self::assertSame(['practice_rooms' => 0, 'guest_sessions' => 0], $this->rooms->pruneExpired([$practice]));
        self::assertSame(['practice_rooms' => 0, 'guest_sessions' => 0], $this->rooms->pruneExpired());
        self::assertSame(3, $this->store->one('SELECT COUNT(*) AS total FROM request_dedup WHERE room_id=?', [$practice])['total']);
        self::assertSame(['practice_rooms' => 1, 'guest_sessions' => 1], $this->rooms->pruneExpired());
        self::assertSame(['practice_rooms' => 0, 'guest_sessions' => 0], $this->rooms->pruneExpired());
        self::assertNull($this->store->one('SELECT id FROM rooms WHERE id=?', [$practice]));
        self::assertNull($this->store->one('SELECT id FROM guest_sessions WHERE id=?', [$guest->sessionId]));
        self::assertNotNull($this->store->one('SELECT id FROM guest_sessions WHERE id=?', [$attached->sessionId]));
        self::assertSame('closed', $this->rooms->room($normal)['status']);
        self::assertSame('closed', $this->rooms->room($young)['status']);
        self::assertSame($before, $this->services->funds->verifyAccounting());
        self::assertSame([], $this->store->all('PRAGMA foreign_key_check'));
    }

    public function testCleanupUsesBoundedRealtimeWriteAndCanRetryAfterBusy(): void
    {
        $orphan = $this->guest();
        $this->store->execute('UPDATE guest_sessions SET revoked_at=? WHERE id=?', [$this->clock->now(), $orphan->sessionId]);
        $contender = SqliteStore::open($this->store->path, realtime: true);
        try {
            $cleanup = new RoomCleanup($contender, $this->clock);
            $start = hrtime(true);
            $this->store->write(function () use ($cleanup, $orphan): void {
                $this->reject('DATABASE_BUSY', fn () => $cleanup->run([]));
                self::assertNotNull($this->store->one('SELECT id FROM guest_sessions WHERE id=?', [$orphan->sessionId]));
            });
            self::assertLessThan(1_000_000_000, hrtime(true) - $start);
            self::assertSame(['practice_rooms' => 0, 'guest_sessions' => 1], $cleanup->run([]));
        } finally {
            $contender->close();
        }
    }

    private function create(Principal $actor, string $type): string
    {
        return $this->call($actor, 'room.create', null, ['type' => $type])['room_id'];
    }

    private function queuedTopUpFixture(): array
    {
        $player = $this->player('queued_top_up');
        $room = $this->create($this->owner, 'normal');
        $this->call($player, 'room.join', $room);
        $this->call($this->owner, 'room.seat', $room, ['seat_no' => 1, 'amount' => 5_000]);
        $this->call($player, 'room.seat', $room, ['seat_no' => 2, 'amount' => 5_000]);
        $hand = PokerHand::start('phase-2b1-queued-top-up', [new Seat($this->owner->playerId, 1, 5_000), new Seat($player->playerId, 2, 5_000)],
            2, 50, 100, DeckFactory::withTop([]));
        $this->services->settlement->checkpoint($room, $hand, $this->clock->now());
        $identity = new RealtimeIdentity($this->store, $this->clock);
        $tickets = new Tickets($this->store, $this->clock, $this->services->security, $identity, $this->rooms);
        $monotonic = static fn (): int => 10_000;
        $game = new GameService($this->store, $this->rooms, $this->services->settlement, $this->services->bots, $this->clock,
            $this->services->ids, new SeededRandomSource(1), new SeededRandomSource(2), new SeededRandomSource(3), new SeededRandomSource(4), $monotonic);
        $authority = new RoomAuthority($this->store, $this->clock, $identity, $this->rooms, $game, $this->services->requestKey, $tickets->prepare(...), $monotonic);
        $queued = $authority->command($player, 'room.buy_in', $room, ['amount' => 2_000], 'old-top-up');
        self::assertSame('queued', $queued['outcome']);
        self::assertSame(95_000, $this->services->funds->wallet($player->playerId)['balance']);
        return [$room, $player, $hand, $authority];
    }

    private function completeTopUpFixtureHand(string $room, PokerHand $hand): void
    {
        HandDriver::act($hand, ActionType::Fold);
        $this->services->settlement->settle($room, $hand, 'phase-2b1-queued-settlement', $this->clock->now());
    }

    private function topUpState(string $room, Principal $player): array
    {
        return [
            'wallet' => $this->services->funds->wallet($player->playerId)['balance'],
            'escrow' => $this->services->funds->escrow($room, $player->playerId)['balance'],
            'buyins' => $this->store->one("SELECT COUNT(*) AS n FROM ledger_transactions WHERE business_type='BUY_IN'")['n'],
            'topups' => $this->store->one("SELECT COUNT(*) AS n FROM ledger_transactions WHERE business_type='TOP_UP'")['n'],
            'seats' => $this->rooms->seats($room),
        ];
    }

    private function player(string $username): Principal
    {
        $password = bin2hex(random_bytes(16));
        ($this->services->identity->prepareRegistration($username, $username, $password))();
        $issued = ($this->services->auth->prepareLogin($username, $password))();
        return $this->services->auth->principal($issued['token']);
    }

    private function guest(): Principal
    {
        $credentials = $this->services->auth->createGuest('Room Guest');
        return $this->services->auth->principal(guestToken: $credentials['token']);
    }

    private function bot(): string
    {
        return $this->services->bots->create(['display_name' => 'Room Bot', 'personality' => 'balanced', 'difficulty' => 'normal'],
            $this->owner->accountId)['player_id'];
    }

    private function call(Principal $actor, string $type, ?string $roomId, array $payload = [], array $connected = []): array
    {
        return $this->rooms->command($actor, $type, $roomId, $payload, 'room-test-' . ++$this->request, $connected);
    }

    private function endBoundary(string $roomId, string $handId = ''): void
    {
        for ($step = 0; $step < 20; ++$step) {
            if (!$this->rooms->boundary($roomId, $handId, [])['more']) {
                return;
            }
        }
        self::fail('Room boundary did not finish.');
    }

    private function reject(string $code, callable $attempt): void
    {
        try {
            $attempt();
        } catch (ApplicationError $error) {
            self::assertSame($code, $error->errorCode);
            return;
        }
        self::fail('Expected room error ' . $code);
    }
}
