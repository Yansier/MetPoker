<?php

declare(strict_types=1);

namespace MetPoker\Tests\Integration;

use MetPoker\Application\ApplicationError;
use MetPoker\Application\Identity\Principal;
use MetPoker\Application\Realtime\RoomCleanup;
use MetPoker\Application\Realtime\RoomService;
use MetPoker\Infrastructure\Persistence\SqliteStore;
use MetPoker\Infrastructure\PhaseTwo\Services;
use MetPoker\Tests\Support\IdentityClock;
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
        $close = $this->call($this->owner, 'room.close', $room, ['reason' => 'Room fixture']);
        self::assertSame('queued', $close['outcome']);
        $audit = $this->store->one("SELECT actor_account_id FROM admin_audit_logs WHERE action='room.close_requested' AND target_id=?", [$room]);
        self::assertSame($this->owner->accountId, $audit['actor_account_id']);
        $this->endBoundary($room);
        self::assertSame('closed', $this->rooms->snapshot($owner, $room)['status']);
        self::assertSame(100_000, $this->services->funds->wallet($owner->playerId)['balance']);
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
