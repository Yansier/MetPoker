<?php

declare(strict_types=1);

namespace MetPoker\Tests\Integration;

use MetPoker\Application\ApplicationError;
use MetPoker\Application\Funds\FundsService;
use MetPoker\Application\Funds\HandSettlementService;
use MetPoker\Application\Funds\HistoryService;
use MetPoker\Application\Funds\HoleCardsCipher;
use MetPoker\Application\Funds\Ledger;
use MetPoker\Application\Persistence\Audit;
use MetPoker\Application\Persistence\Clock;
use MetPoker\Domain\Poker\Betting\ActionType;
use MetPoker\Domain\Poker\Exception\InvariantViolation;
use MetPoker\Domain\Poker\Game\PokerHand;
use MetPoker\Domain\Poker\Table\Seat;
use MetPoker\Infrastructure\Persistence\MigrationRunner;
use MetPoker\Infrastructure\Persistence\SqliteStore;
use MetPoker\Infrastructure\PhaseTwo\BackupService;
use MetPoker\Infrastructure\PhaseTwo\RandomIds;
use MetPoker\Infrastructure\PhaseTwo\Services;
use MetPoker\Tests\Support\DeckFactory;
use MetPoker\Tests\Support\HandDriver;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('database')]
final class FundsServiceTest extends TestCase
{
    private const NOW = 1_800_000_000;
    private SqliteStore $store;
    private FundsService $funds;
    private HandSettlementService $settlements;
    private HistoryService $history;
    private string $historyKey;
    private string $path;
    private Clock $clock;

    protected function setUp(): void
    {
        $this->store = SqliteStore::temporary(sys_get_temp_dir());
        $this->path = $this->store->path;
        $this->clock = new class implements Clock {
            public function now(): int
            {
                return 1_800_000_000;
            }
        };
        (new MigrationRunner($this->store, dirname(__DIR__, 3) . '/database/migrations', $this->clock))->migrate();
        $ids = new RandomIds();
        $audit = new Audit($this->store, $this->clock, $ids);
        $this->funds = new FundsService($this->store, $ids, $audit);
        $this->historyKey = random_bytes(32);
        $cipher = new HoleCardsCipher('fixture', $this->historyKey);
        $this->history = new HistoryService($this->store, $cipher);
        $this->settlements = new HandSettlementService($this->store, $this->funds, $cipher, $audit, $ids);
        $this->player('1001', 'account001', 'admin');
        $this->room('room-one');
    }

    protected function tearDown(): void
    {
        $this->store->close();
        unset($this->store, $this->funds, $this->settlements, $this->history);
        foreach ([$this->path . '-wal', $this->path . '-shm', $this->path] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    public function testFormalFundsLifecycleActualEngineProfitAndWalletOnlyAdjustment(): void
    {
        $this->player('bot', null);
        $grant = $this->funds->initialGrant('1001', 100_000, self::NOW);
        self::assertSame($grant, $this->funds->initialGrant('1001', 100_000, self::NOW + 1));
        $this->error('IDEMPOTENCY_KEY_REUSED', fn () => $this->funds->initialGrant('1001', 100_001, self::NOW));
        $buy = $this->funds->buyIn('room-one', '1001', 1, 10_000, 'buy-first', 1, self::NOW);
        self::assertSame([90_000, 10_000], [$buy['wallet_balance'], $buy['escrow_balance']]);
        self::assertSame($buy, $this->funds->buyIn('room-one', '1001', 1, 10_000, 'buy-first', 1, self::NOW + 1));
        $this->funds->buyIn('room-one', 'bot', 5, 10_000, 'buy-bot', 2, self::NOW);
        $hand = $this->hand('formal-profit', ['1001' => 10_000, 'bot' => 10_000], [1, 5]);
        $started = $this->settlements->checkpoint('room-one', $hand, self::NOW);
        self::assertSame($started, $this->settlements->checkpoint('room-one', $hand, self::NOW + 1));
        $this->error('ROOM_STATE_CONFLICT', fn () => $this->funds->returnEscrow('room-one', '1001', 'too-early', self::NOW));
        $this->finishWin($hand);
        self::assertSame(10_000, $this->funds->escrow('room-one', '1001')['balance']);
        $settled = $this->settlements->settle('room-one', $hand, 'settle-profit', self::NOW + 1);
        self::assertSame($settled, $this->settlements->settle('room-one', $hand, 'settle-profit', self::NOW + 2));
        $this->error('IDEMPOTENCY_KEY_REUSED', fn () => $this->settlements->settle('room-one', $hand, 'another-key', self::NOW + 2));
        self::assertSame(12_500, $this->funds->escrow('room-one', '1001')['balance']);
        $this->error('INSUFFICIENT_WALLET_BALANCE', fn () => $this->funds->adminAdjust(
            'account001', '1001', -90_001, 'fixture deduction', 'deduct-excess', self::NOW,
        ));
        self::assertSame(12_500, $this->funds->escrow('room-one', '1001')['balance']);
        $released = $this->funds->returnEscrow('room-one', '1001', 'leave-first', self::NOW + 2);
        self::assertSame(102_500, $released['wallet_balance']);
        self::assertSame($released, $this->funds->returnEscrow('room-one', '1001', 'leave-first', self::NOW + 3));
        $adjusted = $this->funds->adminAdjust('account001', '1001', 5_000, 'fixture grant', 'adjust-first', self::NOW + 3);
        self::assertSame(107_500, $adjusted['balance']);
        self::assertSame($adjusted, $this->funds->adminAdjust(
            'account001', '1001', 5_000, 'fixture grant', 'adjust-first', self::NOW + 4,
        ));
        $stats = $this->funds->statistics('1001');
        self::assertSame([1, 1, 0, 2_500, 2_500, 5_000, 107_500], [
            $stats['hands_played'], $stats['hands_won'], $stats['split_pot_hands'],
            $stats['net_game_profit'], $stats['max_win'], $stats['admin_grants'], $stats['peak_assets'],
        ]);
        self::assertEquals((object) [], $stats['hand_types']);
        self::assertSame(5, count($this->funds->walletLedger('1001')));
        self::assertSame(1, $this->countRows('admin_audit_logs', "action='wallet.adjust'"));
        self::assertSame(1, $this->countRows('hand_settlements'));
        self::assertSame(1, $this->countRows('private_hole_cards_encrypted'));
        self::assertSame(0, $this->countRows('public_revealed_cards'));
        $history = $this->history->handDetail('1001', 'formal-profit');
        self::assertSame(['AS', 'AD'], $history['my_private_hole_cards']);
        self::assertEquals((object) [], $history['public_revealed_cards']);
        self::assertNull($this->history->handDetail('bot', 'formal-profit'));
        self::assertSame([
            'wallet_total' => 197_500, 'escrow_total' => 7_500, 'issued_total' => 205_000, 'transaction_count' => 7,
        ], $this->funds->verifyAccounting());
    }

    public function testMultiLayerSplitRefundAndNumericIdsPersistExactly(): void
    {
        $this->player('0', 'account002');
        $this->player('1', 'account003');
        $this->player('01001', 'account004');
        $this->funds->buyIn('room-one', '0', 1, 1_000, 'buy-a', 1, self::NOW);
        $this->funds->buyIn('room-one', '1', 3, 600, 'buy-b', 2, self::NOW);
        $this->funds->buyIn('room-one', '01001', 5, 300, 'buy-c', 3, self::NOW);
        $hand = $this->hand('split-layers', ['0' => 1_000, '1' => 600, '01001' => 300], [1, 3, 5], [
            '2C', '3C', '4C', '5C', '6C', '7C', '8C', 'AS', 'KS', 'QS', '9C', 'JS', 'TC', 'TS',
        ]);
        $this->settlements->checkpoint('room-one', $hand, self::NOW);
        HandDriver::act($hand, ActionType::AllIn);
        HandDriver::act($hand, ActionType::Call);
        HandDriver::act($hand, ActionType::Call);
        $this->settlements->settle('room-one', $hand, 'settle-split', self::NOW + 1);
        self::assertSame([900, 600], array_column($this->store->all('SELECT amount FROM pots ORDER BY pot_no'), 'amount'));
        $row = $this->store->one("SELECT gross_committed,uncalled_returned,net_committed,pot_awarded,net_game_profit
           FROM hand_participants WHERE hand_id='split-layers' AND player_id='0'");
        self::assertSame([1_000, 400, 600, 600, 0], array_values($row));
        self::assertSame(5, $this->countRows('pot_awards'));
        self::assertSame(1, $this->funds->statistics('0')['split_pot_hands']);
        self::assertSame(1, $this->funds->statistics('1')['split_pot_hands']);
        self::assertSame(1, $this->funds->statistics('01001')['split_pot_hands']);
        self::assertEquals((object) ['royal_flush' => 1], $this->funds->statistics('01001')['hand_types']);
        $view = $this->history->handDetail('0', 'split-layers');
        self::assertIsObject($view['public_revealed_cards']);
        self::assertSame(3, count(get_object_vars($view['public_revealed_cards'])));
        self::assertSame(['4C', '7C'], $view['my_private_hole_cards']);
        self::assertNull($this->history->handDetail('1001', 'split-layers'));
        self::assertSame(400_000, $this->funds->verifyAccounting()['issued_total']);
    }

    public function testSettlementFailureRollsBackEveryEffectAndReplayRejectsDifferentTrustedResult(): void
    {
        $this->player('opponent', 'account002');
        $this->buyPair();
        $hand = $this->hand('fault-injected', ['1001' => 10_000, 'opponent' => 10_000], [1, 5]);
        $this->settlements->checkpoint('room-one', $hand, self::NOW);
        $this->finishWin($hand);
        $this->store->script("CREATE TEMP TRIGGER fail_last_settlement BEFORE INSERT ON hand_settlements
            BEGIN SELECT RAISE(ABORT,'fixture failure before settlement barrier'); END");
        try {
            $this->settlements->settle('room-one', $hand, 'fault-key', self::NOW + 1);
            self::fail('Injected barrier exception was not raised.');
        } catch (PDOException) {
            self::assertSame('STARTED', $this->store->one("SELECT status FROM hands WHERE id='fault-injected'")['status']);
            self::assertSame(10_000, $this->funds->escrow('room-one', '1001')['balance']);
            self::assertSame(0, $this->funds->statistics('1001')['hands_played']);
            self::assertSame(0, $this->countRows('pots'));
            self::assertSame(0, $this->countRows('private_hole_cards_encrypted'));
            self::assertSame(0, $this->countRows('ledger_transactions', "business_type='HAND_SETTLEMENT'"));
        } finally {
            $this->store->script('DROP TRIGGER fail_last_settlement');
        }
        $accepted = $this->settlements->settle('room-one', $hand, 'fault-key', self::NOW + 1);
        $otherEngine = $this->hand('fault-injected', ['1001' => 10_000, 'opponent' => 10_000], [1, 5], [
            '2C', 'KS', '3C', 'KD', '4C', '5D', '7H', '9S', '6C', 'TH', '8C', 'JH',
        ]);
        $this->finishWin($otherEngine);
        self::assertSame($hand->settlement()->players['1001']->netGameProfit, $otherEngine->settlement()->players['1001']->netGameProfit);
        self::assertSame($hand->boardCodes(), $otherEngine->boardCodes());
        $this->error('IDEMPOTENCY_KEY_REUSED', fn () => $this->settlements->settle('room-one', $otherEngine, 'fault-key', self::NOW + 2));
        self::assertSame($accepted, $this->settlements->settle('room-one', $hand, 'fault-key', self::NOW + 2));
        self::assertSame(['hand_id' => 'fault-injected', 'status' => 'SETTLED'], $this->settlements->voidHand(
            'room-one', 'fault-injected', self::NOW + 3,
        ));
        self::assertSame(1, $this->funds->statistics('1001')['hands_played']);
        self::assertSame(200_000, $this->funds->verifyAccounting()['issued_total']);
    }

    public static function ofAKindShowdowns(): iterable
    {
        yield 'three of a kind' => ['9D', 'three_of_a_kind'];
        yield 'four of a kind' => ['AC', 'four_of_a_kind'];
    }

    #[DataProvider('ofAKindShowdowns')]
    public function testOfAKindShowdownPersistsCanonicalStatisticsName(string $turnCard, string $category): void
    {
        $this->player('opponent', 'account002');
        $this->buyPair();
        $hand = $this->hand('ranks-at-showdown', ['1001' => 10_000, 'opponent' => 10_000], [1, 5], [
            '2C', 'AS', '3D', 'AH', '4D', 'AD', '5H', '7C', '6H', $turnCard, '8S', 'JC',
        ]);
        $this->settlements->checkpoint('room-one', $hand, self::NOW);
        HandDriver::act($hand, ActionType::AllIn);
        HandDriver::act($hand, ActionType::Call);

        $receipt = $this->settlements->settle('room-one', $hand, 'showdown-category', self::NOW + 1);
        self::assertSame('SETTLED', $receipt['status']);
        self::assertSame(20_000, $this->funds->escrow('room-one', '1001')['balance']);
        self::assertSame(1, $this->funds->statistics('1001')['hand_types']->{$category});
        self::assertSame($receipt, $this->settlements->settle('room-one', $hand, 'showdown-category', self::NOW + 2));
        self::assertSame(1, $this->funds->statistics('1001')['hand_types']->{$category});
    }

    public function testVoidVerifiesCheckpointAndLedgerWithoutInventingChips(): void
    {
        $this->player('opponent', 'account002');
        $this->buyPair();
        $hand = $this->hand('interrupted', ['1001' => 10_000, 'opponent' => 10_000], [1, 5]);
        $this->settlements->checkpoint('room-one', $hand, self::NOW);
        $this->constraint("UPDATE hand_checkpoints SET checksum='tampered' WHERE hand_id='interrupted'");
        $this->constraint("INSERT OR REPLACE INTO hand_checkpoints
            SELECT hand_id,participant_stacks_json,'tampered',created_at FROM hand_checkpoints WHERE hand_id='interrupted'");
        $this->store->execute("UPDATE table_escrows SET balance=10001 WHERE room_id='room-one' AND player_id='1001'");
        try {
            $this->settlements->voidHand('room-one', 'interrupted', self::NOW + 1);
            self::fail('Tampered balance was accepted.');
        } catch (InvariantViolation) {
            self::assertSame('STARTED', $this->store->one("SELECT status FROM hands WHERE id='interrupted'")['status']);
            self::assertSame(10_001, $this->funds->escrow('room-one', '1001')['balance']);
            self::assertSame(0, $this->countRows('recovery_runs'));
        }
        $this->error('ROOM_STATE_CONFLICT', fn () => $this->funds->returnEscrow('room-one', '1001', 'blocked', self::NOW));
        $this->store->execute("UPDATE table_escrows SET balance=10000 WHERE room_id='room-one' AND player_id='1001'");
        $void = $this->settlements->voidHand('room-one', 'interrupted', self::NOW + 1);
        self::assertSame('VOIDED', $void['status']);
        self::assertSame($void, $this->settlements->voidHand('room-one', 'interrupted', self::NOW + 2));
        self::assertSame(1, $this->countRows('recovery_runs'));
        self::assertSame(1, $this->countRows('admin_audit_logs', "action='hand.recover'"));
        $this->finishWin($hand);
        $this->error('ROOM_STATE_CONFLICT', fn () => $this->settlements->settle('room-one', $hand, 'too-late', self::NOW + 3));
        self::assertNull($this->history->handDetail('1001', 'interrupted'));
        self::assertSame(0, $this->countRows('private_hole_cards_encrypted'));
        self::assertSame(0, $this->funds->statistics('1001')['hands_played']);
        self::assertSame(10_000, $this->funds->returnEscrow('room-one', '1001', 'recover-leave', self::NOW + 4)['amount']);
    }

    public function testPrivateHistoryRejectsMisboundCiphertextCorruptionAndMissingKeys(): void
    {
        $this->player('opponent', 'account002');
        $this->player('other-admin', 'account003', 'admin');
        $this->buyPair();
        $hand = $this->hand('protected', ['1001' => 10_000, 'opponent' => 10_000], [1, 5]);
        $this->settlements->checkpoint('room-one', $hand, self::NOW);
        $this->finishWin($hand);
        $this->settlements->settle('room-one', $hand, 'protected-key', self::NOW + 1);
        self::assertSame(['AS', 'AD'], $this->history->handDetail('1001', 'protected')['my_private_hole_cards']);
        self::assertSame(['2C', '3C'], $this->history->handDetail('opponent', 'protected')['my_private_hole_cards']);
        self::assertNull($this->history->handDetail('other-admin', 'protected'));
        self::assertSame([], $this->history->listHands('other-admin')['items']);
        $this->error('VALIDATION_ERROR', fn () => $this->history->listHands('other-admin', 1, 'protected'));
        $wrong = new HistoryService($this->store, new HoleCardsCipher('fixture', random_bytes(32)));
        $this->error('PRIVATE_HISTORY_UNAVAILABLE', fn () => $wrong->handDetail('1001', 'protected'));
        $wrongVersion = new HistoryService($this->store, new HoleCardsCipher('not-configured', random_bytes(32)));
        $this->error('PRIVATE_HISTORY_UNAVAILABLE', fn () => $wrongVersion->handDetail('1001', 'protected'));
        $saved = $this->store->one("SELECT key_id,nonce,ciphertext FROM private_hole_cards_encrypted WHERE player_id='1001'");
        self::assertStringNotContainsString('["AS","AD"]', $saved['ciphertext']);
        $this->error('PRIVATE_HISTORY_UNAVAILABLE', fn () => (new HoleCardsCipher('fixture', $this->historyKey))->decrypt(
            'different-hand', '1001', $saved['key_id'], $saved['nonce'], $saved['ciphertext'],
        ));
        $this->store->execute(
            "UPDATE private_hole_cards_encrypted SET key_id=:key_id,nonce=:nonce,ciphertext=:ciphertext WHERE player_id='opponent'",
            $saved,
        );
        $this->error('PRIVATE_HISTORY_UNAVAILABLE', fn () => $this->history->handDetail('opponent', 'protected'));
        $this->store->execute("UPDATE private_hole_cards_encrypted SET ciphertext='%%%' WHERE player_id='1001'");
        $this->error('PRIVATE_HISTORY_UNAVAILABLE', fn () => $this->history->handDetail('1001', 'protected'));
    }

    public function testDatabaseStrictMoneyGuestAndPracticeBoundariesAndPendingSeatBlocksCrossRoom(): void
    {
        $this->room('room-two');
        $this->room('practice', 'practice');
        $this->funds->buyIn('room-one', '1001', 1, 10_000, 'one-seat', 1, self::NOW);
        $this->store->execute("UPDATE room_seats SET status='pending_leave' WHERE player_id='1001'");
        $this->error('ROOM_STATE_CONFLICT', fn () => $this->funds->buyIn('room-two', '1001', 1, 10_000, 'other-seat', 1, self::NOW));
        $this->constraint("INSERT INTO room_seats (room_id,seat_no,player_id,guest_id,status,updated_at)
            VALUES ('room-two',1,'1001',NULL,'occupied',1800000000)");
        $this->constraint("INSERT INTO table_escrows(room_id,player_id,balance,updated_at) VALUES ('practice','1001',1,1800000000)");
        $this->constraint("UPDATE wallets SET balance='10' WHERE player_id='1001'");
        $this->constraint("UPDATE wallets SET balance=10.0 WHERE player_id='1001'");
        $this->constraint("UPDATE wallets SET balance=1000000000001 WHERE player_id='1001'");
        $this->store->execute("INSERT INTO guest_sessions(id,token_hash,csrf_hash,created_at,expires_at) VALUES('g',?,?,0,1)",
            [str_repeat('a', 64), str_repeat('b', 64)]);
        $this->store->execute("INSERT INTO guest_players(id,guest_session_id,display_name,expires_at) VALUES('gp','g','Guest Fixture',1)");
        $this->constraint("INSERT INTO wallets(player_id,balance,updated_at) VALUES('gp',1,0)");
        $this->constraint("INSERT INTO room_seats (room_id,seat_no,player_id,guest_id,status,updated_at)
            VALUES ('room-two',2,NULL,'gp','occupied',1800000000)");
        $before = $this->funds->verifyAccounting();
        $this->store->execute("INSERT INTO practice_stacks(room_id,participant_id,balance,updated_at) VALUES ('practice','gp',50000,1800000000)");
        $this->error('ROOM_STATE_CONFLICT', fn () => $this->funds->buyIn('practice', '1001', 2, 10_000, 'never-formal', 1, self::NOW));
        self::assertSame(0, $this->funds->statistics('1001')['hands_played']);
        self::assertSame($before, $this->funds->verifyAccounting());
        self::assertSame(90_000, $this->funds->wallet('1001')['balance']);
    }

    public function testTopUpAndZeroStackRobotRebuyUseWalletTransactions(): void
    {
        $this->player('bot', null);
        $this->funds->buyIn('room-one', '1001', 0, 4_000, 'buy-first', 1, self::NOW);
        $this->error('VERSION_CONFLICT', fn () => $this->funds->topUp('room-one', '1001', 6_000, 'top-up', 1, self::NOW));
        $topUp = $this->funds->topUp('room-one', '1001', 6_000, 'top-up', 2, self::NOW);
        self::assertSame([90_000, 10_000], [$topUp['wallet_balance'], $topUp['escrow_balance']]);
        self::assertSame($topUp, $this->funds->topUp('room-one', '1001', 6_000, 'top-up', 2, self::NOW + 1));
        $this->funds->buyIn('room-one', 'bot', 20, 10_000, 'buy-robot', 3, self::NOW);
        self::assertSame(['outcome' => 'keep_stack', 'amount' => 0],
            $this->funds->autoRebuyBot('room-one', 'bot', 'positive-stack', 4, self::NOW));
        $hand = $this->hand('zero-robot', ['1001' => 10_000, 'bot' => 10_000], [0, 20]);
        $this->settlements->checkpoint('room-one', $hand, self::NOW);
        $this->error('ROOM_STATE_CONFLICT', fn () => $this->funds->autoRebuyBot('room-one', 'bot', 'in-hand', 5, self::NOW));
        HandDriver::act($hand, ActionType::AllIn);
        HandDriver::act($hand, ActionType::Call);
        $this->settlements->settle('room-one', $hand, 'settle-robot', self::NOW + 1);
        self::assertSame(0, $this->funds->escrow('room-one', 'bot')['balance']);
        self::assertSame(['outcome' => 'keep_stack', 'amount' => 0],
            $this->funds->autoRebuyBot('room-one', 'bot', 'positive-stack', 4, self::NOW + 1));
        $this->error('IDEMPOTENCY_KEY_REUSED', fn () => $this->funds->autoRebuyBot('room-one', 'bot', 'positive-stack', 6, self::NOW));
        $rebuy = $this->funds->autoRebuyBot('room-one', 'bot', 'rebuy-robot', 6, self::NOW + 1);
        self::assertSame(['wallet_buy_in', 80_000, 10_000], [$rebuy['outcome'], $rebuy['wallet_balance'], $rebuy['escrow_balance']]);
        self::assertSame($rebuy, $this->funds->autoRebuyBot('room-one', 'bot', 'rebuy-robot', 6, self::NOW + 2));
        $this->error('IDEMPOTENCY_KEY_REUSED', fn () => $this->funds->topUp('room-one', 'bot', 10_000, 'rebuy-robot', 6, self::NOW));
        self::assertSame(2, $this->countRows('ledger_transactions', "business_type='TOP_UP'"));
        self::assertSame(200_000, $this->funds->verifyAccounting()['issued_total']);
    }

    public function testRebuyLeaveReplayAfterAdministratorFundsWalletNeverDebitsIt(): void
    {
        $this->player('bot', null);
        $this->funds->buyIn('room-one', '1001', 1, 10_000, 'rebuy-test-human', 1, self::NOW);
        $this->funds->buyIn('room-one', 'bot', 5, 10_000, 'rebuy-test-bot', 2, self::NOW);
        $hand = $this->hand('rebuy-test-bust', ['1001' => 10_000, 'bot' => 10_000], [1, 5]);
        $this->settlements->checkpoint('room-one', $hand, self::NOW);
        HandDriver::act($hand, ActionType::AllIn);
        HandDriver::act($hand, ActionType::Call);
        $this->settlements->settle('room-one', $hand, 'rebuy-test-settle', self::NOW + 1);
        self::assertSame(0, $this->funds->escrow('room-one', 'bot')['balance']);

        $this->funds->adminAdjust('account001', 'bot', -89_901, 'fixture trims wallet below table minimum', 'rebuy-test-short', self::NOW + 2);
        $first = $this->funds->autoRebuyBot('room-one', 'bot', 'rebuy-test-intent', 5, self::NOW + 2);
        self::assertSame(['outcome' => 'leave', 'amount' => 0], $first);
        $this->funds->adminAdjust('account001', 'bot', 12_000, 'fixture funds a future buy-in', 'rebuy-test-restock', self::NOW + 3);
        $before = $this->funds->verifyAccounting();
        $ids = new RandomIds();
        $connection = SqliteStore::open($this->path);
        $fresh = new FundsService($connection, $ids, new Audit($connection, $this->clock, $ids));
        self::assertSame($first, $fresh->autoRebuyBot('room-one', 'bot', 'rebuy-test-intent', 5, self::NOW + 3));
        self::assertSame(12_099, $fresh->wallet('bot')['balance']);
        self::assertSame(0, $fresh->escrow('room-one', 'bot')['balance']);
        self::assertSame($before, $fresh->verifyAccounting());
        self::assertSame(0, $this->countRows('ledger_transactions', "business_type='TOP_UP'"));
        $this->error('IDEMPOTENCY_KEY_REUSED', fn () => $fresh->topUp('room-one', 'bot', 10_000, 'rebuy-test-intent', 5, self::NOW + 3));

        $next = $fresh->autoRebuyBot('room-one', 'bot', 'rebuy-test-distinct', 5, self::NOW + 3);
        self::assertSame(['wallet_buy_in', 2_099, 10_000], [$next['outcome'], $next['wallet_balance'], $next['escrow_balance']]);
        self::assertSame(1, $this->countRows('ledger_transactions', "business_type='TOP_UP'"));
    }

    public function testBuyInBlocksTopUpWithSamePermanentOperationWithoutHttpDedup(): void
    {
        $buy = $this->funds->buyIn('room-one', '1001', 1, 5_000, 'shared-operation', 1, self::NOW);
        self::assertSame($buy, $this->funds->buyIn('room-one', '1001', 1, 5_000, 'shared-operation', 1, self::NOW + 1));
        $this->tableMoveConflict(fn () => $this->funds->buyIn('room-one', '1001', 2, 5_000, 'shared-operation', 1, self::NOW));
        self::assertSame(0, $this->countRows('request_dedup'));
        $before = $this->tableMoveState();
        $this->tableMoveConflict(fn () => $this->funds->topUp('room-one', '1001', 1_000, 'shared-operation', 2, self::NOW));
        self::assertSame($before, $this->tableMoveState());

        $topUp = $this->funds->topUp('room-one', '1001', 1_000, 'new-operation', 2, self::NOW);
        self::assertSame([94_000, 6_000], [$topUp['wallet_balance'], $topUp['escrow_balance']]);
        self::assertSame($topUp, $this->funds->topUp('room-one', '1001', 1_000, 'new-operation', 2, self::NOW + 1));
        $this->tableMoveConflict(fn () => $this->funds->topUp('room-one', '1001', 2_000, 'new-operation', 2, self::NOW));
        $this->tableMoveConflict(fn () => $this->funds->topUp('room-one', '1001', 1_000, 'new-operation', 3, self::NOW));
    }

    public function testTopUpBlocksBuyInWithSamePermanentOperationAfterVacatingSeat(): void
    {
        $this->funds->buyIn('room-one', '1001', 1, 5_000, 'initial-seat', 1, self::NOW);
        $this->funds->topUp('room-one', '1001', 1_000, 'shared-operation', 2, self::NOW);
        $this->funds->returnEscrow('room-one', '1001', 'return-funds', self::NOW);
        $before = $this->tableMoveState();
        $this->tableMoveConflict(fn () => $this->funds->buyIn('room-one', '1001', 1, 3_000, 'shared-operation', 4, self::NOW));
        self::assertSame($before, $this->tableMoveState());
    }

    public function testRobotBuyInAndNoTransferDecisionShareTheOperationKey(): void
    {
        $this->player('bot', null);
        $this->funds->buyIn('room-one', 'bot', 1, 5_000, 'bot-initial-seat', 1, self::NOW);
        $before = $this->tableMoveState('bot');
        $this->error('IDEMPOTENCY_KEY_REUSED', fn () => $this->funds->autoRebuyBot('room-one', 'bot', 'bot-initial-seat', 2, self::NOW));
        self::assertSame($before, $this->tableMoveState('bot'));
        self::assertSame(0, $this->countRows('bot_rebuy_decisions'));

        $keep = ['outcome' => 'keep_stack', 'amount' => 0];
        self::assertSame($keep, $this->funds->autoRebuyBot('room-one', 'bot', 'bot-keep', 2, self::NOW));
        $this->funds->returnEscrow('room-one', 'bot', 'bot-return', self::NOW);
        $before = $this->tableMoveState('bot');
        $this->tableMoveConflict(fn () => $this->funds->buyIn('room-one', 'bot', 1, 5_000, 'bot-keep', 3, self::NOW));
        self::assertSame($before, $this->tableMoveState('bot'));
        self::assertSame($keep, $this->funds->autoRebuyBot('room-one', 'bot', 'bot-keep', 2, self::NOW + 1));
    }

    public function testLegacyTableMoveReceiptsStillReplayAfterOpeningAndBackupRestore(): void
    {
        $legacyBuy = $this->writeLegacyTableMove('BUY_IN', 'shared-history', 5_000, 1);
        $legacyTopUp = $this->writeLegacyTableMove('TOP_UP', 'shared-history', 1_000, 2);
        $legacyTopUpOnly = $this->writeLegacyTableMove('TOP_UP', 'top-up-history', 1_000, 3);
        $this->player('bot', null);
        $legacyBotBuy = $this->writeLegacyTableMove('BUY_IN', 'shared-history', 2_000, 4, 'bot');
        $this->store->execute(
            "INSERT INTO bot_rebuy_decisions VALUES ('room-one','bot','shared-history',5,'keep_stack',?)",
            [self::NOW],
        );
        $legacyTransactions = $this->store->all('SELECT * FROM ledger_transactions ORDER BY id');
        $legacyEntries = $this->store->all('SELECT * FROM ledger_entries ORDER BY id');
        $migrationState = $this->store->all('SELECT * FROM schema_migrations ORDER BY version');
        $legacyDecisions = $this->store->all('SELECT * FROM bot_rebuy_decisions');

        $ids = new RandomIds();
        $backups = new BackupService(Services::migrationDirectory(), $this->clock, $ids, 'legacy-fixture', random_bytes(32));
        $archive = $this->path . '.backup';
        $restoredFile = $this->path . '.restored';
        $restored = null;
        try {
            $backups->create($this->store, $archive);
            $backups->restore($archive, $restoredFile);
            $restored = SqliteStore::open($restoredFile);
            foreach ([$this->store, $restored] as $connection) {
                (new MigrationRunner($connection, Services::migrationDirectory(), $this->clock))->verify();
                $funds = new FundsService($connection, $ids, new Audit($connection, $this->clock, $ids));
                self::assertSame($legacyBuy, $funds->buyIn('room-one', '1001', 1, 5_000, 'shared-history', 1, self::NOW + 1));
                self::assertSame($legacyTopUp, $funds->topUp('room-one', '1001', 1_000, 'shared-history', 2, self::NOW + 1));
                self::assertSame($legacyTopUpOnly, $funds->topUp('room-one', '1001', 1_000, 'top-up-history', 3, self::NOW + 1));
                self::assertSame($legacyBotBuy, $funds->buyIn('room-one', 'bot', 2, 2_000, 'shared-history', 4, self::NOW + 1));
                self::assertSame(['outcome' => 'keep_stack', 'amount' => 0],
                    $funds->autoRebuyBot('room-one', 'bot', 'shared-history', 5, self::NOW + 1));
                $this->tableMoveConflict(fn () => $funds->buyIn('room-one', '1001', 2, 5_000, 'shared-history', 1, self::NOW));
                $this->tableMoveConflict(fn () => $funds->buyIn('room-one', '1001', 1, 5_000, 'top-up-history', 5, self::NOW));
                $this->tableMoveConflict(fn () => $funds->topUp('room-one', '1001', 3_000, 'shared-history', 2, self::NOW));
                $this->tableMoveConflict(fn () => $funds->topUp('room-one', 'bot', 1_000, 'shared-history', 5, self::NOW));
                self::assertSame($legacyTransactions, $connection->all('SELECT * FROM ledger_transactions ORDER BY id'));
                self::assertSame($legacyEntries, $connection->all('SELECT * FROM ledger_entries ORDER BY id'));
                self::assertSame($migrationState, $connection->all('SELECT * FROM schema_migrations ORDER BY version'));
                self::assertSame($legacyDecisions, $connection->all('SELECT * FROM bot_rebuy_decisions'));
                self::assertSame([191_000, 9_000, 200_000, 6], array_values($funds->verifyAccounting()));
                self::assertSame(['version' => 5], $connection->one("SELECT version FROM rooms WHERE id='room-one'"));
            }
        } finally {
            $restored?->close();
            foreach ([$archive, $restoredFile . '-wal', $restoredFile . '-shm', $restoredFile] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }

    /** Builds v3 financial rows with the written keys and fingerprints of Phase 2A. */
    private function writeLegacyTableMove(string $type, string $operationId, int $amount, int $roomVersion, string $player = '1001'): array
    {
        return $this->store->write(function () use ($type, $operationId, $amount, $roomVersion, $player): array {
            $seat = $type === 'BUY_IN' ? ($player === 'bot' ? 2 : 1) : null;
            $scope = ['room-one', $player, $operationId];
            if ($seat !== null) {
                $this->store->execute("INSERT INTO room_seats (room_id,seat_no,player_id,guest_id,status,updated_at)
                    VALUES ('room-one',?,?,NULL,'occupied',?)", [$seat, $player, self::NOW]);
                $this->store->execute("INSERT INTO table_escrows(room_id,player_id,balance,updated_at) VALUES ('room-one',?,0,?)", [$player, self::NOW]);
            }
            $wallet = $this->funds->wallet($player)['balance'] - $amount;
            $escrow = $this->funds->escrow('room-one', $player)['balance'] + $amount;
            $this->store->execute('UPDATE wallets SET balance=?,version=version+1 WHERE player_id=?', [$wallet, $player]);
            $this->store->execute("UPDATE table_escrows SET balance=?,version=version+1 WHERE room_id='room-one' AND player_id=?", [$escrow, $player]);
            $this->store->execute("UPDATE rooms SET version=version+1 WHERE id='room-one'");
            $receipt = (new Ledger($this->store, new RandomIds()))->record(
                $type, $scope, [$seat, $amount, $roomVersion],
                ['wallet_balance' => $wallet, 'escrow_balance' => $escrow, 'room_version' => $roomVersion + 1, 'amount' => $amount],
                [Ledger::entry('wallet', $player, null, -$amount, $wallet), Ledger::entry('escrow', $player, 'room-one', $amount, $escrow)],
                self::NOW, 'system',
            );
            $stored = $this->store->one('SELECT business_key,fingerprint FROM ledger_transactions WHERE id=?', [$receipt['transaction_id']]);
            self::assertSame([
                'business_key' => hash('sha256', json_encode([$type, ...$scope], JSON_THROW_ON_ERROR)),
                'fingerprint' => hash('sha256', json_encode([$seat, $amount, $roomVersion], JSON_THROW_ON_ERROR)),
            ], $stored);
            return $receipt;
        });
    }

    public function testConcurrentBuyInAndTopUpWithSameOperationCommitOnlyOneTransfer(): void
    {
        $process = null;
        $pipes = [];
        try {
            $this->store->write(function () use (&$process, &$pipes): void {
                $process = proc_open(
                    [PHP_BINARY, dirname(__DIR__) . '/Support/funds-race-worker.php', $this->path, 'shared-operation'],
                    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                    $pipes,
                    options: ['bypass_shell' => true],
                );
                self::assertIsResource($process);
                fclose($pipes[0]);
                self::assertSame("ready version=1\n", str_replace("\r", '', (string) fgets($pipes[1])));
                $this->funds->buyIn('room-one', '1001', 1, 5_000, 'shared-operation', 1, self::NOW);
                // Give the other connection time to attempt its write while this one holds BEGIN IMMEDIATE.
                usleep(70_000);
            });
            self::assertSame('IDEMPOTENCY_KEY_REUSED', trim((string) stream_get_contents($pipes[1])));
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
        self::assertSame(1, $this->countRows('ledger_transactions', "business_type IN ('BUY_IN', 'TOP_UP')"));
        self::assertSame(1, $this->countRows('room_seats', "status='occupied'"));
        self::assertSame(5_000, $this->funds->verifyAccounting()['escrow_total']);
    }

    private function tableMoveState(string $player = '1001'): array
    {
        return [
            'wallet' => $this->funds->wallet($player),
            'escrow' => $this->funds->escrow('room-one', $player),
            'seats' => $this->store->all('SELECT * FROM room_seats ORDER BY room_id,seat_no'),
            'room' => $this->store->one("SELECT * FROM rooms WHERE id='room-one'"),
            'transactions' => $this->store->all('SELECT * FROM ledger_transactions ORDER BY id'),
            'entries' => $this->store->all('SELECT * FROM ledger_entries ORDER BY id'),
        ];
    }

    private function tableMoveConflict(callable $attempt): void
    {
        try {
            $receipt = $attempt();
        } catch (ApplicationError $error) {
            self::assertSame('IDEMPOTENCY_KEY_REUSED', $error->errorCode);
            self::assertSame(409, $error->status);
            return;
        }
        self::fail('Conflicting transfer committed: ' . json_encode($receipt, JSON_THROW_ON_ERROR));
    }

    public function testConcurrentWalletBuyInsFromTwoProcessesCannotOverspend(): void
    {
        $this->room('room-two');
        $this->funds->adminAdjust('account001', '1001', -90_000, 'fixture single buy-in funding', 'reserve-race-stack', self::NOW);
        $process = null;
        $pipes = [];
        try {
            $result = $this->store->write(function () use (&$process, &$pipes): array {
                $first = $this->funds->buyIn('room-one', '1001', 1, 10_000, 'first-race', 1, self::NOW);
                $process = proc_open(
                    [PHP_BINARY, dirname(__DIR__) . '/Support/funds-race-worker.php', $this->path],
                    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                    $pipes,
                    options: ['bypass_shell' => true],
                );
                self::assertIsResource($process);
                fclose($pipes[0]);
                self::assertSame("ready\n", str_replace("\r", '', (string) fgets($pipes[1])));
                // The independent worker attempts BEGIN IMMEDIATE before this transaction commits.
                usleep(70_000);
                return $first;
            });
            self::assertSame(0, $result['wallet_balance']);
            self::assertSame('INSUFFICIENT_WALLET_BALANCE', trim((string) stream_get_contents($pipes[1])));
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
        self::assertSame(1, $this->countRows('ledger_transactions', "business_type='BUY_IN'"));
        self::assertSame(1, $this->countRows('room_seats', "status='occupied'"));
        self::assertSame(10_000, $this->funds->verifyAccounting()['escrow_total']);
    }

    private function player(string $id, ?string $account, string $role = 'player'): void
    {
        if ($account !== null) {
            $password = password_hash(bin2hex(random_bytes(12)), PASSWORD_DEFAULT);
            $this->store->execute(
                'INSERT INTO accounts(id,username,password_hash,role,created_at,updated_at) VALUES(?,?,?,?,?,?)',
                [$account, $account, $password, $role, self::NOW, self::NOW],
            );
        }
        $this->store->execute(
            'INSERT INTO players(id,kind,account_id,display_name,created_at,updated_at) VALUES(?,?,?,?,?,?)',
            [$id, $account !== null ? 'human' : 'bot', $account, $id, self::NOW, self::NOW],
        );
        if ($account === null) {
            $this->store->execute(
                'INSERT INTO bot_profiles(player_id,version,profile_json,enabled,updated_at) VALUES (?,1,?,1,?)',
                [$id, '{"difficulty":"normal","personality":"balanced"}', self::NOW],
            );
        }
        $this->funds->initialGrant($id, 100_000, self::NOW);
    }

    private function room(string $id, string $type = 'normal'): void
    {
        $this->store->execute(
            "INSERT INTO rooms(id,code,type,owner_account_id,status,config_json,created_at) VALUES(?,?,?,'account001','waiting',?,?)",
            [$id, $id, $type, '{"min_buy_in":100,"default_buy_in":10000,"max_buy_in":10000}', self::NOW],
        );
    }

    private function buyPair(): void
    {
        $this->funds->buyIn('room-one', '1001', 1, 10_000, 'buy-first', 1, self::NOW);
        $this->funds->buyIn('room-one', 'opponent', 5, 10_000, 'buy-second', 2, self::NOW);
    }

    private function hand(string $id, array $participants, array $seatNumbers, ?array $cards = null): PokerHand
    {
        $seats = [];
        foreach ($participants as $player => $stack) {
            $seats[] = new Seat((string) $player, $seatNumbers[count($seats)], $stack);
        }
        $cards ??= ['2C', 'AS', '3C', 'AD', '4C', '5D', '7H', '9S', '6C', 'TH', '8C', 'JH'];
        return PokerHand::start($id, $seats, $seatNumbers[0], 50, 100, DeckFactory::withTop($cards));
    }

    private function finishWin(PokerHand $hand): void
    {
        HandDriver::act($hand, ActionType::Call);
        HandDriver::act($hand, ActionType::Check);
        HandDriver::act($hand, ActionType::Check);
        HandDriver::act($hand, ActionType::Bet, 2_400);
        HandDriver::act($hand, ActionType::Call);
        HandDriver::act($hand, ActionType::Check);
        HandDriver::act($hand, ActionType::Bet, 100);
        HandDriver::act($hand, ActionType::Fold);
    }

    private function countRows(string $table, ?string $where = null): int
    {
        return $this->store->one('SELECT COUNT(*) AS n FROM ' . $table . ($where === null ? '' : ' WHERE ' . $where))['n'];
    }

    private function constraint(string $sql): void
    {
        try {
            $this->store->script($sql);
            self::fail('Database constraint did not reject the operation.');
        } catch (PDOException $error) {
            self::assertSame('23000', $error->getCode());
        }
    }

    private function error(string $code, callable $call): void
    {
        try {
            $call();
            self::fail('Operation did not reject invalid input.');
        } catch (ApplicationError $error) {
            self::assertSame($code, $error->errorCode);
        }
    }
}
