<?php

declare(strict_types=1);

namespace MetPoker\Tests\Integration;

use MetPoker\Application\ApplicationError;
use MetPoker\Application\Persistence\Clock;
use MetPoker\Application\Realtime\Recovery;
use MetPoker\Domain\Poker\Betting\ActionType;
use MetPoker\Domain\Poker\Game\PokerHand;
use MetPoker\Domain\Poker\Table\Seat;
use MetPoker\Infrastructure\Persistence\MigrationRunner;
use MetPoker\Infrastructure\Persistence\SqliteStore;
use MetPoker\Infrastructure\PhaseTwo\BackupService;
use MetPoker\Infrastructure\PhaseTwo\RandomIds;
use MetPoker\Infrastructure\PhaseTwo\Services;
use MetPoker\Infrastructure\PhaseTwo\SystemClock;
use MetPoker\Tests\Support\DeckFactory;
use MetPoker\Tests\Support\HandDriver;
use PDO;
use PHPUnit\Framework\TestCase;

final class PhaseTwoStorageTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'metpoker-storage-' . bin2hex(random_bytes(12));
        self::assertTrue(mkdir($this->directory, 0700));
    }

    protected function tearDown(): void
    {
        gc_collect_cycles();
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            self::assertTrue(@unlink($file));
        }
        self::assertTrue(rmdir($this->directory));
    }

    public function testVersionedInstallReapplyVerifyAndTestOnlyRollback(): void
    {
        $store = SqliteStore::temporary($this->directory);
        $services = new Services($store, random_bytes(32));
        $runner = $services->migrations;
        self::assertSame([false, false, false, false], array_column($runner->status(), 'applied'));
        $first = $runner->migrate();
        self::assertSame([true, true, true, true], array_column($first, 'applied'));
        $rows = $store->all('SELECT * FROM schema_migrations ORDER BY version');
        self::assertSame($first, $runner->migrate());
        self::assertSame($rows, $store->all('SELECT * FROM schema_migrations ORDER BY version'));
        $runner->verify();
        self::assertSame(['journal_mode' => 'wal'], $store->one('PRAGMA journal_mode'));
        self::assertSame(['foreign_keys' => 1], $store->one('PRAGMA foreign_keys'));
        self::assertSame(['synchronous' => 2], $store->one('PRAGMA synchronous'));
        self::assertSame(['timeout' => 5000], $store->one('PRAGMA busy_timeout'));
        self::assertSame([false, false, false, false], array_column($runner->rollbackForTests(), 'applied'));
        self::assertSame($first, $runner->migrate());
        $store->execute('UPDATE schema_migrations SET checksum=? WHERE version=1', [str_repeat('0', 64)]);
        $this->expectExceptionMessage('checksum mismatch');
        $runner->verify();
    }

    public function testMigrationFailureAndUnknownDatabaseLeaveExistingDataIntact(): void
    {
        $store = SqliteStore::temporary($this->directory);
        file_put_contents($this->directory . '/001_valid.sql', 'CREATE TABLE sample (value TEXT);');
        file_put_contents($this->directory . '/001_valid.down.sql', 'DROP TABLE sample;');
        file_put_contents($this->directory . '/002_invalid.sql', 'INSERT INTO absent VALUES (1);');
        file_put_contents($this->directory . '/002_invalid.down.sql', 'DROP TABLE absent;');
        $clock = new SystemClock();
        try {
            (new MigrationRunner($store, $this->directory, $clock))->migrate();
            self::fail('The second migration should fail.');
        } catch (\PDOException) {
            self::assertSame([], $store->all("SELECT name FROM sqlite_schema WHERE type='table'"));
        }
        $path = $this->directory . '/unknown.sqlite';
        $foreign = new PDO('sqlite:' . $path);
        $foreign->exec("CREATE TABLE owner_data (value TEXT); INSERT INTO owner_data VALUES ('retained');");
        unset($foreign);
        $unknown = SqliteStore::open($path);
        try {
            (new MigrationRunner($unknown, Services::migrationDirectory(), $clock))->migrate();
            self::fail('A foreign database should be rejected.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('unknown schema', $error->getMessage());
        }
        self::assertSame(['value' => 'retained'], $unknown->one('SELECT * FROM owner_data'));
        self::assertSame(['journal_mode' => 'delete'], $unknown->one('PRAGMA journal_mode'));
        foreach ([
            'CREATE VIEW external AS SELECT 1 AS value',
            'CREATE TABLE schema_migrations(version INTEGER,name TEXT,checksum TEXT)',
        ] as $index => $foreignSchema) {
            $foreignPath = $this->directory . '/foreign-' . $index . '.sqlite';
            $foreignFile = new PDO('sqlite:' . $foreignPath);
            $foreignFile->exec($foreignSchema);
            unset($foreignFile);
            $foreignStore = SqliteStore::open($foreignPath);
            try {
                (new MigrationRunner($foreignStore, Services::migrationDirectory(), $clock))->migrate();
                self::fail('A foreign SQLite definition must be untouched.');
            } catch (\RuntimeException $error) {
                self::assertStringContainsString('unknown schema', $error->getMessage());
            }
            self::assertSame(['journal_mode' => 'delete'], $foreignStore->one('PRAGMA journal_mode'));
        }
        unset($foreignStore);
        $this->expectException(\LogicException::class);
        (new MigrationRunner($unknown, Services::migrationDirectory(), $clock))->rollbackForTests();
    }

    public function testSlowInitializationBelongsToOfflineConnectionWithoutAnotherWriter(): void
    {
        $offline = SqliteStore::temporary($this->directory);
        $path = $offline->path;
        $offline->close();
        $clock = new class implements Clock {
            public function now(): int
            {
                usleep(120_000);
                return 1_850_000_000;
            }
        };
        $realtime = SqliteStore::open($path, realtime: true);
        try {
            (new MigrationRunner($realtime, Services::migrationDirectory(), $clock))->migrate();
            self::fail('The migration exceeds the realtime write deadline even without a second writer.');
        } catch (ApplicationError $error) {
            self::assertSame('DATABASE_BUSY', $error->errorCode);
        } finally {
            $realtime->close();
        }
        $offline = SqliteStore::open($path);
        $runner = new MigrationRunner($offline, Services::migrationDirectory(), $clock);
        self::assertNotContains(true, array_column($runner->status(), 'applied'));
        self::assertNotContains(false, array_column($runner->migrate(), 'applied'));
        $runner->verify();
        $offline->close();
        $realtime = SqliteStore::open($path, realtime: true);
        (new MigrationRunner($realtime, Services::migrationDirectory(), $clock))->verify();
        self::assertSame(['timeout' => 5], $realtime->one('PRAGMA busy_timeout'));
        $realtime->close();
    }

    public function testBusyBudgetIncludesNativeTimeoutAndAllowsRetry(): void
    {
        $store = SqliteStore::temporary($this->directory);
        $store->script('CREATE TABLE trial (value INTEGER) STRICT');
        $other = new PDO('sqlite:' . $store->path, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $other->exec('BEGIN IMMEDIATE');
        $start = hrtime(true);
        $entered = false;
        try {
            $store->write(function () use (&$entered): void { $entered = true; });
            self::fail('An independent writer is holding the database.');
        } catch (ApplicationError $error) {
            $elapsed = (hrtime(true) - $start) / 1_000_000_000;
            self::assertSame('DATABASE_BUSY', $error->errorCode);
            self::assertSame(503, $error->status);
            self::assertGreaterThan(9.0, $elapsed);
            self::assertLessThan(10.75, $elapsed);
            self::assertFalse($entered);
        } finally {
            $other->exec('ROLLBACK');
            unset($other);
        }
        $store->write(fn () => $store->execute('INSERT INTO trial VALUES (1)'));
        self::assertSame(['value' => 1], $store->one('SELECT * FROM trial'));
    }

    public function testEncryptedWalBackupRestoresSettledEngineHistoryAccountingAndReplay(): void
    {
        $key = random_bytes(32);
        $store = SqliteStore::temporary($this->directory);
        $services = new Services($store, $key);
        $services->migrations->migrate();
        $password = bin2hex(random_bytes(16));
        $admin = $services->identity->bootstrapAdmin('backup_owner', 'Backup Owner', $password);
        $login = ($services->auth->prepareLogin('backup_owner', $password))();
        $principal = $services->auth->principal($login['token']);
        self::assertNotNull($principal);
        $services->settings->update(['registration_open' => true], $admin['account_id']);
        $other = ($services->identity->prepareRegistration('backup_player', 'Backup Player', $password))();
        $player = $admin['player_id'];
        $opponent = $other['player_id'];
        $now = $services->clock->now();
        $store->execute(
            "INSERT INTO rooms(id,code,type,owner_account_id,status,config_json,created_at) VALUES ('r','r','normal',?,'lobby','{}',?)",
            [$admin['account_id'], $now],
        );
        $services->funds->buyIn('r', $player, 1, 10_000, 'buy-owner', 1, $now);
        $services->funds->buyIn('r', $opponent, 2, 10_000, 'buy-peer', 2, $now);
        $hand = PokerHand::start('backup-hand', [new Seat($player, 1, 10_000), new Seat($opponent, 2, 10_000)],
            1, 50, 100, DeckFactory::withTop(['8S', 'AS', '3C', 'KS', '4C', '9S', 'TS', 'JS', '5C', 'QS', '6C', '2D']));
        $checkpoint = $services->settlement->checkpoint('r', $hand, $now);
        $reset = $services->identity->issueReset($principal, $other['account_id'], 'Backup drill');
        $restricted = $services->auth->exchangeReset($reset['reset_credential']);
        HandDriver::act($hand, ActionType::Call);
        for ($check = 0; $check < 6; ++$check) {
            HandDriver::act($hand, ActionType::Check);
        }
        self::assertSame($checkpoint, $services->settlement->checkpoint('r', $hand, $now));
        HandDriver::act($hand, ActionType::Bet, 100);
        HandDriver::act($hand, ActionType::Call);
        $settlement = $services->settlement->settle('r', $hand, 'settlement-backup', $now);
        $new = PokerHand::start('reset-account-next-hand', [
            new Seat($player, 1, $services->funds->escrow('r', $player)['balance']),
            new Seat($opponent, 2, $services->funds->escrow('r', $opponent)['balance']),
        ], 1, 50, 100, DeckFactory::withTop([]));
        try {
            $services->settlement->checkpoint('r', $new, $now);
            self::fail('A seated account in U must not join a new hand.');
        } catch (ApplicationError $error) {
            self::assertSame('ROOM_STATE_CONFLICT', $error->errorCode);
        }
        $receipt = $services->funds->returnEscrow('r', $player, 'return-owner', $now);
        $wallet = $services->funds->wallet($player);
        $stats = $services->funds->statistics($player);
        $history = $services->history->handDetail($player, 'backup-hand');
        self::assertSame(['AS', 'KS'], $history['my_private_hole_cards']);
        self::assertEquals((object) [$player => ['AS', 'KS']], $history['public_revealed_cards']);
        self::assertEquals((object) ['royal_flush' => 1], $stats['hand_types']);
        self::assertEquals((object) [], $services->funds->statistics($opponent)['hand_types']);
        $invitation = $services->identity->issueInvitation($principal);
        $guest = $services->auth->createGuest('Backup Guest');
        $preauth = $services->auth->bootstrap();
        $backup = $this->directory . '/test.mpbk';
        self::assertGreaterThan(0, filesize($store->path . '-wal'));
        $created = $services->backups->create($store, $backup);
        self::assertStringNotContainsString('SQLite format 3', file_get_contents($backup));
        $target = $this->directory . '/restored.sqlite';
        $restored = $services->backups->restore($backup, $target);
        self::assertSame($created['accounting'], $restored['accounting']);
        self::assertTrue($restored['authorizations_revoked']);
        $clone = new Services(SqliteStore::open($target), $key);
        self::assertSame($wallet, $clone->funds->wallet($player));
        self::assertEquals($stats, $clone->funds->statistics($player));
        self::assertEquals($history, $clone->history->handDetail($player, 'backup-hand'));
        self::assertSame($settlement, $clone->settlement->settle('r', $hand, 'settlement-backup', $now));
        self::assertSame($receipt, $clone->funds->returnEscrow('r', $player, 'return-owner', $now));
        self::assertSame($created['accounting'], $clone->funds->verifyAccounting());
        self::assertNull($clone->auth->principal($login['token']));
        self::assertNull($clone->auth->principal($restricted['token']));
        self::assertNull($clone->auth->principal(guestToken: $guest['token']));
        self::assertNull($clone->auth->anonymous($preauth['token']));
        self::assertNotNull($clone->store->one('SELECT revoked_at FROM invitations WHERE id=?', [$invitation['id']])['revoked_at']);
        self::assertNotNull($clone->auth->principal(($clone->auth->prepareLogin('backup_owner', $password))()['token']));
        self::assertNotNull($services->auth->principal($login['token']));
        unset($clone);
        $this->expectExceptionMessage('already exists');
        $services->backups->restore($backup, $target);
    }

    public function testWrongKeyCorruptBackupAndUnknownMigratedVersionCannotBePublished(): void
    {
        $database = SqliteStore::temporary($this->directory);
        $services = new Services($database, random_bytes(32));
        $services->migrations->migrate();
        $backup = $this->directory . '/backup.mpbk';
        $target = $this->directory . '/target.sqlite';
        $services->backups->create($database, $backup);
        $wrong = new Services($database, random_bytes(32));
        try {
            $wrong->backups->restore($backup, $target);
            self::fail('Wrong key accepted.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('authentication failed', $error->getMessage());
        }
        self::assertFileDoesNotExist($target);
        $encrypted = file_get_contents($backup);
        foreach ([substr($encrypted, 0, -1), $encrypted . 'x'] as $invalid) {
            file_put_contents($backup, $invalid);
            try {
                $services->backups->restore($backup, $target);
                self::fail('Damaged backup accepted.');
            } catch (\RuntimeException) {
                self::assertFileDoesNotExist($target);
            }
        }
        $database->execute('UPDATE schema_migrations SET checksum=? WHERE version=3', [str_repeat('1', 64)]);
        $this->expectExceptionMessage('checksum mismatch');
        $services->backups->create($database, $target);
    }

    public function testRestoreRejectsAuthenticatedBackupsFromIncompatibleSchema(): void
    {
        $database = SqliteStore::temporary($this->directory);
        $clock = new SystemClock();
        $ids = new RandomIds();
        $key = random_bytes(32);
        foreach (glob(Services::migrationDirectory() . '/*.sql') ?: [] as $path) {
            self::assertTrue(copy($path, $this->directory . '/' . basename($path)));
        }
        file_put_contents($this->directory . '/005_test_future.sql', 'CREATE TABLE future (value INTEGER) STRICT;');
        file_put_contents($this->directory . '/005_test_future.down.sql', 'DROP TABLE future;');
        (new MigrationRunner($database, $this->directory, $clock))->migrate();
        $backup = $this->directory . '/future.mpbk';
        $target = $this->directory . '/target.sqlite';
        (new BackupService($this->directory, $clock, $ids, 'v1', $key))->create($database, $backup);
        try {
            (new BackupService(Services::migrationDirectory(), $clock, $ids, 'v1', $key))->restore($backup, $target);
            self::fail('A correctly authenticated backup with an unknown migration must be rejected.');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('checksum mismatch', $error->getMessage());
        }
        self::assertFileDoesNotExist($target);
        self::assertSame([], glob($this->directory . '/.metpoker-backup-*'));
    }

    public function testVersionThreeBackupUpgradesAndKeepsThePermanentFundsReceipt(): void
    {
        $source = SqliteStore::temporary($this->directory);
        $clock = new SystemClock();
        $ids = new RandomIds();
        foreach (glob(Services::migrationDirectory() . '/00[1-3]_*.sql') ?: [] as $migration) {
            self::assertTrue(copy($migration, $this->directory . '/' . basename($migration)));
        }
        $old = new MigrationRunner($source, $this->directory, $clock);
        self::assertCount(3, $old->migrate());
        $beforeChecksums = $source->all('SELECT version,name,checksum,applied_at FROM schema_migrations ORDER BY version');
        $services = new Services($source, random_bytes(32), $clock, $ids);
        $owner = $services->identity->bootstrapAdmin('old_owner', 'Old version', bin2hex(random_bytes(16)));
        $now = $clock->now();
        $source->execute("INSERT INTO rooms(id,code,type,owner_account_id,status,config_json,created_at) VALUES ('old','old','normal',?,'waiting','{}',?)",
            [$owner['account_id'], $now]);
        $receipt = $services->funds->buyIn('old', $owner['player_id'], 1, 10_000, 'old-buy', 1, $now);
        $key = random_bytes(32);
        $archive = $this->directory . '/v3.mpbk';
        $target = $this->directory . '/v4.sqlite';
        (new BackupService($this->directory, $clock, $ids, 'upgrade-fixture', $key))->create($source, $archive);
        (new BackupService(Services::migrationDirectory(), $clock, $ids, 'upgrade-fixture', $key))->restore($archive, $target);
        $store = SqliteStore::open($target);
        $updated = new Services($store, random_bytes(32), $clock, $ids);
        try {
            $updated->migrations->verify();
            self::assertCount(4, $updated->migrations->status());
            self::assertSame($beforeChecksums, $store->all('SELECT version,name,checksum,applied_at FROM schema_migrations WHERE version<=3 ORDER BY version'));
            self::assertSame($receipt, $updated->funds->buyIn('old', $owner['player_id'], 1, 10_000, 'old-buy', 1, $now));
            self::assertSame(10_000, $updated->funds->verifyAccounting()['escrow_total']);
            $recovery = new Recovery($store, $updated->settlement, $updated->funds, $clock, $updated->audit);
            self::assertSame(['closed' => 1, 'voided' => 0, 'returned' => 1, 'quarantined' => []], $recovery->run());
            self::assertSame(['closed' => 0, 'voided' => 0, 'returned' => 0, 'quarantined' => []], $recovery->run());
            self::assertSame(['wallet_total' => 100_000, 'escrow_total' => 0, 'issued_total' => 100_000, 'transaction_count' => 3],
                $updated->funds->verifyAccounting());
        } finally {
            $store->close();
            $source->close();
        }
    }
}
