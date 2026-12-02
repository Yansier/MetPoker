<?php

declare(strict_types=1);

namespace MetPoker\Tests\Unit;

use MetPoker\Domain\Poker\Betting\ActionType;
use MetPoker\Domain\Poker\Game\PokerHand;
use MetPoker\Domain\Poker\Table\Seat;
use MetPoker\Tests\Support\DeckFactory;
use MetPoker\Tests\Support\HandDriver;
use MetPoker\Tests\Support\HandInspector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HandOwnershipTest extends TestCase
{
    public function testRejectsPartiallyConsumedDeckWithoutConsumingMoreCards(): void
    {
        $deck = DeckFactory::withTop([]);
        $deck->burn();
        try {
            PokerHand::start('used', [new Seat('A', 1, 100), new Seat('B', 2, 100)], 1, 10, 20, $deck);
            self::fail('A partially consumed deck was accepted.');
        } catch (\InvalidArgumentException) {
            self::assertSame(51, $deck->remaining());
        }
    }

    public function testExternalDrawsDoNotAlterInProgressHand(): void
    {
        $deck = DeckFactory::withTop(['2C', '3C', '4C', '5C', '6C', '7C', '8C', '9C', 'TC', 'JC', 'QC', 'KC']);
        $hand = PokerHand::start('owned', [new Seat('A', 1, 100), new Seat('B', 2, 100)], 1, 10, 20, $deck);
        for ($i = 0; $i < 6; ++$i) {
            $deck->draw();
        }
        HandDriver::act($hand, ActionType::AllIn);
        HandDriver::act($hand, ActionType::Call);
        self::assertSame(['7C', '8C', '9C', 'JC', 'KC'], $hand->boardCodes());
        self::assertSame(['6C', 'TC', 'QC'], HandInspector::burnedCodes($hand));
        self::assertSame(46, $deck->remaining());
    }

    public function testHandsStartedFromSameUnconsumedFixtureHaveIndependentCursors(): void
    {
        $deck = DeckFactory::withTop([]);
        $seats = [new Seat('A', 1, 100), new Seat('B', 2, 100)];
        $first = PokerHand::start('first', $seats, 1, 10, 20, $deck);
        $second = PokerHand::start('second', $seats, 1, 10, 20, $deck);

        HandDriver::act($first, ActionType::AllIn);
        HandDriver::act($first, ActionType::Call);
        self::assertSame(48, $second->remainingDeckCount());
        self::assertSame([], $second->boardCodes());
        HandDriver::act($second, ActionType::AllIn);
        HandDriver::act($second, ActionType::Call);
        self::assertSame($first->boardCodes(), $second->boardCodes());
        self::assertSame(52, $deck->remaining());
    }

    public function testClonedCandidateOwnsPlayerStatesAndDeckCursor(): void
    {
        $hand = PokerHand::start('candidate', [new Seat('A', 1, 100), new Seat('B', 3, 100)], 1, 10, 20,
            DeckFactory::withTop(['2C', '3C', '4C', '5C', '6C', '7C', '8C', '9C', 'TC', 'JC', 'QC', 'KC']));
        $turn = $hand->turnId();
        $opening = [$hand->playerState('A'), $hand->playerState('B')];
        $events = $hand->publicEvents();
        $candidate = clone $hand;

        HandDriver::act($candidate, ActionType::AllIn);
        HandDriver::act($candidate, ActionType::Call);

        self::assertSame(['7C', '8C', '9C', 'JC', 'KC'], $candidate->boardCodes());
        self::assertNotNull($candidate->settlement());
        self::assertSame(48, $hand->remainingDeckCount());
        self::assertSame(0, $hand->burnedCardCount());
        self::assertSame($opening, [$hand->playerState('A'), $hand->playerState('B')]);
        self::assertSame($events, $hand->publicEvents());
        self::assertSame($turn, $hand->turnId());
        self::assertNull($hand->settlement());

        HandDriver::act($hand, ActionType::Fold);
        self::assertSame([], $hand->boardCodes());
        self::assertSame(40, $candidate->remainingDeckCount());
    }

    public static function playerIds(): iterable
    {
        yield 'dense numeric IDs' => ['0', '1'];
        yield 'numeric vs leading zero' => ['1001', '01001'];
        yield 'UUID and prefixed ID' => ['550e8400-e29b-41d4-a716-446655440000', 'player-1001'];
    }

    public function testInvalidPlayerIdsAreRejectedAtSeatCreation(): void
    {
        foreach (['', "A\0B", "\xFF"] as $id) {
            try {
                new Seat($id, 1, 100);
                self::fail('An invalid player ID was accepted.');
            } catch (\InvalidArgumentException $exception) {
                self::assertStringContainsString('Player ID', $exception->getMessage());
            }
        }
    }

    #[DataProvider('playerIds')]
    public function testPlayerIdentityStaysDistinctAndJsonMapsAreObjects(string $a, string $b): void
    {
        $hand = PokerHand::start('identity', [new Seat($a, 1, 100), new Seat($b, 2, 100)], 1, 10, 20,
            DeckFactory::withTop(['2C', '3C', '4C', '5C', '6C', 'AS', 'KS', 'QS', '7C', 'JS', '8C', 'TS']));
        self::assertSame($a, $hand->currentPlayerId());
        $privateDeals = array_filter($hand->eventsVisibleTo($a), static fn ($event): bool => $event->type === 'hole_card_dealt');
        self::assertSame([$a, $a], array_values(array_column($privateDeals, 'privateForPlayerId')));
        HandDriver::act($hand, ActionType::AllIn);
        self::assertSame($b, $hand->currentPlayerId());
        HandDriver::act($hand, ActionType::Call);

        $result = $hand->settlement();
        self::assertCount(2, $result->players);
        self::assertSame($a, $result->players[$a]->playerId);
        self::assertSame($b, $result->players[$b]->playerId);
        self::assertSame([$a, $b], $result->showdownOrder);
        $eligible = [$a, $b];
        sort($eligible, SORT_STRING);
        self::assertSame($eligible, $result->potAwards[0]->pot->eligiblePlayerIds);
        self::assertSame($eligible, $result->potAwards[0]->pot->layers[0]->contributors);
        $json = json_decode(json_encode($result, JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR);
        self::assertSame($a, $json->players->{$a}->playerId);
        self::assertSame($b, $json->players->{$b}->playerId);
        self::assertSame(100, $json->potAwards[0]->amountsByPlayer->{$a});
        self::assertIsObject($json->potAwards[0]->winningRanks);
        self::assertIsObject($json->revealedHoleCards);
        self::assertIsObject($json->uncalledReturns);
        $events = json_decode(json_encode($hand->publicEvents(), JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR);
        foreach ($events as $event) {
            if ($event->type === 'all_in_cards_revealed') {
                self::assertIsObject($event->payload->players);
                self::assertSame(['3C', '5C'], $event->payload->players->{$a});
            }
            if ($event->type === 'hand_settled') {
                self::assertIsObject($event->payload->revealed_hole_cards);
            }
        }
    }
}
