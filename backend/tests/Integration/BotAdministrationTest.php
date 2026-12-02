<?php

declare(strict_types=1);

namespace MetPoker\Tests\Integration;

use MetPoker\Application\ApplicationError;
use MetPoker\Domain\Bot\Profile\BotPersonality;
use MetPoker\Domain\Bot\Profile\BotTemplateCatalog;
use MetPoker\Domain\Poker\Betting\ActionType;
use MetPoker\Domain\Poker\Game\PokerHand;
use MetPoker\Domain\Poker\Table\Seat;
use MetPoker\Infrastructure\Persistence\SqliteStore;
use MetPoker\Infrastructure\PhaseTwo\Services;
use MetPoker\Tests\Support\DeckFactory;
use MetPoker\Tests\Support\HandDriver;
use PHPUnit\Framework\TestCase;

final class BotAdministrationTest extends TestCase
{
    public function testTemplateInitializationAndConfigurationSnapshotAcrossHand(): void
    {
        $store = SqliteStore::temporary(sys_get_temp_dir());
        $path = $store->path;
        try {
            $services = new Services($store, random_bytes(32));
            $services->migrations->migrate();
            $cases = BotPersonality::cases();
            $slots = array_keys(BotTemplateCatalog::displayTemplates());
            $mapping = [];
            foreach ($slots as $index => $slot) {
                $mapping[$slot] = $cases[$index % count($cases)]->value;
            }
            self::assertSame(['created' => 12, 'existing' => 0], $services->bots->initializeTemplates($mapping));
            self::assertSame(['created' => 0, 'existing' => 12], $services->bots->initializeTemplates($mapping));
            self::assertSame([], $store->all('SELECT id FROM accounts'));
            $bots = $services->bots->list();
            $counts = array_count_values(array_map(static fn (array $bot): string => $bot['profile']['personality'], $bots));
            self::assertCount(6, $counts);
            self::assertSame(array_fill(0, 6, 2), array_values($counts));
            self::assertSame([
                'wallet_total' => 1_200_000, 'escrow_total' => 0, 'issued_total' => 1_200_000, 'transaction_count' => 12,
            ], $services->funds->verifyAccounting());

            $bot = $bots[0]['player_id'];
            $admin = $services->identity->bootstrapAdmin('bot_tester', 'Bot Tester', bin2hex(random_bytes(16)));
            $human = $admin['player_id'];
            $now = $services->clock->now();
            $store->execute(
                "INSERT INTO rooms(id,code,type,owner_account_id,status,config_json,created_at) VALUES ('r','r','normal',?,'lobby','{}',?)",
                [$admin['account_id'], $now],
            );
            $services->funds->buyIn('r', $human, 1, 10_000, 'buy-human', 1, $now);
            $services->funds->buyIn('r', $bot, 2, 10_000, 'buy-bot', 2, $now);
            $hand = PokerHand::start('configured-hand', [new Seat($human, 1, 10_000), new Seat($bot, 2, 10_000)],
                1, 50, 100, DeckFactory::withTop([]));
            $active = $services->bots->snapshot($bot);
            $services->settlement->checkpoint('r', $hand, $now);
            $select = "SELECT config_snapshot FROM hands WHERE id='configured-hand'";
            $checkpoint = $store->one($select)['config_snapshot'];
            $newDifficulty = $active['profile']['difficulty'] === 'hard' ? 'easy' : 'hard';
            $updated = $services->bots->update($bot, ['expected_version' => 1, 'difficulty' => $newDifficulty, 'enabled' => false], $admin['account_id']);
            self::assertSame(1, $updated['version']);
            self::assertSame(2, $updated['pending']['version']);
            self::assertSame($active, $services->bots->snapshot($bot));
            try {
                $services->bots->activatePending($bot);
                self::fail('A started hand blocks configuration activation.');
            } catch (ApplicationError $error) {
                self::assertSame('ROOM_STATE_CONFLICT', $error->errorCode);
            }
            HandDriver::act($hand, ActionType::Fold);
            $services->settlement->settle('r', $hand, 'configured-result', $now);
            $next = $services->bots->activatePending($bot);
            self::assertSame(2, $next['version']);
            self::assertFalse($next['enabled']);
            self::assertSame($newDifficulty, $next['profile']['difficulty']);
            self::assertSame($checkpoint, $store->one($select)['config_snapshot']);
        } finally {
            $store->close();
            unset($services, $store);
            gc_collect_cycles();
            clearstatcache();
            foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
                if (is_file($path . $suffix)) {
                    self::assertTrue(@unlink($path . $suffix), 'Remove the owned SQLite file ' . $suffix);
                }
            }
        }
    }
}
