<?php

declare(strict_types=1);

namespace MetPoker\Tests\Simulation;

use MetPoker\Domain\Poker\Betting\ActionType;
use MetPoker\Domain\Poker\Betting\PlayerAction;
use MetPoker\Domain\Poker\Card\Deck;
use MetPoker\Domain\Poker\Exception\InvalidAction;
use MetPoker\Domain\Poker\Game\HandPhase;
use MetPoker\Domain\Poker\Game\PokerHand;
use MetPoker\Domain\Poker\Table\Seat;
use MetPoker\Tests\Support\SeededRandomSource;
use MetPoker\Tests\Support\SimulationAudit;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('simulation')]
final class TenThousandHandsTest extends TestCase
{
    private const SEED = 20_261_124;
    private const HANDS = 10_000;
    private const ACTION_LIMIT = 500;

    public function testTenThousandSeededRandomLegalHandsPreserveCoreInvariants(): void
    {
        $random = new SeededRandomSource(self::SEED);
        $started = microtime(true);
        $audit = new SimulationAudit(self::SEED);
        $coverage = array_fill_keys([
            'fold', 'check', 'call', 'bet', 'raise', 'all_in',
            'short_all_in', 'multiway_all_in', 'side_pot', 'tie', 'early_settlement',
        ], 0);
        $invalidAccepted = 0;

        for ($handNumber = 1; $handNumber <= self::HANDS; ++$handNumber) {
            $count = $random->nextInt(2, 9);
            $bigBlind = [20, 50, 100][$random->nextInt(0, 2)];
            $smallBlind = intdiv($bigBlind, 2);
            $seats = [];
            $openingByPlayer = [];
            $openingTotal = 0;
            $seatNumber = $random->nextInt(1, 3);
            for ($index = 1; $index <= $count; ++$index) {
                $stack = $random->nextInt(1, 25) * $bigBlind;
                $playerId = "P{$index}";
                $openingByPlayer[$playerId] = $stack;
                $openingTotal += $stack;
                $seats[] = new Seat($playerId, $seatNumber, $stack);
                $seatNumber += $random->nextInt(1, 3);
            }
            $buttonIndex = $random->nextInt(0, $count - 1);
            $button = $seats[$buttonIndex]->seatNumber;
            $handId = "sim-{$handNumber}";
            $commands = [];
            $allInsThisHand = 0;

            try {
                $hand = PokerHand::start(
                    $handId,
                    $seats,
                    $button,
                    $smallBlind,
                    $bigBlind,
                    Deck::shuffled($random),
                );

                for ($actionNumber = 0; $hand->phase() !== HandPhase::Settled; ++$actionNumber) {
                    $audit->verifyActionLimit($actionNumber);
                    $audit->verifyTurn($hand, $seats, $bigBlind, $commands);
                    self::assertLessThan(self::ACTION_LIMIT, $actionNumber, $this->context($handNumber, $seats, $commands));
                    $legal = $hand->legalActions();
                    self::assertNotEmpty($legal->types, $this->context($handNumber, $seats, $commands));
                    $type = $legal->types[$random->nextInt(0, count($legal->types) - 1)];
                    $target = match ($type) {
                        ActionType::Bet => $random->nextInt($legal->minimumBetTarget ?? throw new \LogicException(), $legal->maximumTarget - 1),
                        ActionType::Raise => $random->nextInt($legal->minimumRaiseTarget ?? throw new \LogicException(), $legal->maximumTarget - 1),
                        default => null,
                    };
                    $actor = $hand->currentPlayerId() ?? throw new \LogicException('Missing actor.');
                    $commands[] = [$actor, $type->value, $target];
                    $coverage[$type->value]++;
                    if ($type === ActionType::AllIn) {
                        ++$allInsThisHand;
                        if (str_starts_with($legal->allInCategory?->value ?? '', 'short_')) {
                            ++$coverage['short_all_in'];
                        }
                    }
                    $hand->act(new PlayerAction($handId, $hand->turnId() ?? '', $actor, $type, $target));
                    $this->assertInFlightAccounting($hand, $openingByPlayer, $openingTotal, $handNumber, $seats, $commands);
                    $this->assertNoDuplicateVisibleCards($hand, array_keys($openingByPlayer), $handNumber, $seats, $commands);
                }

                $result = $hand->settlement() ?? throw new \LogicException('Missing settlement.');
                $finalTotal = array_sum(array_map(static fn ($player): int => $player->finalStack, $result->players));
                self::assertSame($openingTotal, $finalTotal, $this->context($handNumber, $seats, $commands));
                self::assertSame(0, array_sum(array_map(static fn ($player): int => $player->netGameProfit, $result->players)));
                self::assertSame(
                    array_sum(array_map(static fn ($player): int => $player->netCommitted, $result->players)),
                    array_sum(array_map(static fn ($player): int => $player->potAwarded, $result->players)),
                );
                foreach ($result->players as $player) {
                    self::assertSame($player->grossCommitted - $player->uncalledReturned, $player->netCommitted);
                    self::assertSame($player->openingStack - $player->netCommitted + $player->potAwarded, $player->finalStack);
                    self::assertGreaterThanOrEqual(0, $player->finalStack);
                    self::assertSame($player->finalStack - $player->openingStack, $player->netGameProfit);
                }
                self::assertSame($result, $hand->settlement(), 'Settlement accessor must be idempotent.');

                if ($allInsThisHand >= 2) { ++$coverage['multiway_all_in']; }
                if (count($result->potAwards) > 1) { ++$coverage['side_pot']; }
                if (array_filter($result->potAwards, static fn ($award): bool => count($award->amountsByPlayer) > 1) !== []) { ++$coverage['tie']; }
                if (count($result->board) < 5) { ++$coverage['early_settlement']; }

                $before = [$hand->remainingDeckCount(), $result];
                try {
                    $hand->act(new PlayerAction($handId, 'settled', $seats[0]->playerId, ActionType::Check));
                    ++$invalidAccepted;
                } catch (InvalidAction) {
                    self::assertSame($before, [$hand->remainingDeckCount(), $hand->settlement()]);
                }
                $audit->verifySettlement($hand, $seats, $smallBlind, $bigBlind);
            } catch (\Throwable $exception) {
                self::fail($exception::class . ': ' . $exception->getMessage()
                    . "\nButton={$button}, blinds={$smallBlind}/{$bigBlind}\n" . $this->context($handNumber, $seats, $commands));
            }
        }

        self::assertSame(0, $invalidAccepted);
        foreach ($coverage as $name => $count) {
            self::assertGreaterThan(0, $count, "Random simulation did not cover {$name}; seed=" . self::SEED);
        }
        $audit->finish('original', self::SEED, self::HANDS, $started);
    }

    /** @param array<string, int> $openingByPlayer @param list<Seat> $seats @param list<array{string,string,?int}> $commands */
    private function assertInFlightAccounting(PokerHand $hand, array $openingByPlayer, int $openingTotal, int $number, array $seats, array $commands): void
    {
        if ($hand->phase() === HandPhase::Settled) {
            return;
        }
        $accounted = 0;
        foreach ($openingByPlayer as $playerId => $opening) {
            $state = $hand->playerState($playerId);
            foreach (['stack', 'round_committed', 'gross_committed', 'uncalled_returned', 'net_committed'] as $field) {
                self::assertGreaterThanOrEqual(0, $state[$field], $this->context($number, $seats, $commands));
            }
            self::assertSame($state['gross_committed'] - $state['uncalled_returned'], $state['net_committed']);
            self::assertSame($opening, $state['stack'] + $state['net_committed']);
            $accounted += $state['stack'] + $state['net_committed'];
        }
        self::assertSame($openingTotal, $accounted, $this->context($number, $seats, $commands));
    }

    /** @param list<string> $playerIds @param list<Seat> $seats @param list<array{string,string,?int}> $commands */
    private function assertNoDuplicateVisibleCards(PokerHand $hand, array $playerIds, int $number, array $seats, array $commands): void
    {
        $cards = $hand->boardCodes();
        foreach ($playerIds as $playerId) {
            foreach ($hand->eventsVisibleTo($playerId) as $event) {
                if ($event->type === 'hole_card_dealt') {
                    $cards[] = $event->payload['card'];
                }
            }
        }
        self::assertCount(count($cards), array_unique($cards), $this->context($number, $seats, $commands));
    }

    /** @param list<Seat> $seats @param list<array{string,string,?int}> $commands */
    private function context(int $handNumber, array $seats, array $commands): string
    {
        return json_encode([
            'seed' => self::SEED,
            'hand' => $handNumber,
            'seats' => array_map(static fn (Seat $seat): array => [$seat->playerId, $seat->seatNumber, $seat->stack], $seats),
            'commands' => $commands,
        ], JSON_THROW_ON_ERROR);
    }
}
