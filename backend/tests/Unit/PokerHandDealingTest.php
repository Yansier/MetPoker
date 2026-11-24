<?php

declare(strict_types=1);

namespace MetPoker\Tests\Unit;

use MetPoker\Domain\Poker\Betting\ActionType;
use MetPoker\Domain\Poker\Card\Deck;
use MetPoker\Domain\Poker\Game\HandPhase;
use MetPoker\Domain\Poker\Game\PokerHand;
use MetPoker\Domain\Poker\Table\Seat;
use MetPoker\Tests\Support\DeckFactory;
use MetPoker\Tests\Support\HandDriver;
use MetPoker\Tests\Support\HandInspector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PokerHandDealingTest extends TestCase
{
    public function testHeadsUpPositionsDealOrderBurnCardsAndPublicPrivacy(): void
    {
        $hand = PokerHand::start(
            'deal-1',
            [new Seat('button', 1, 1_000), new Seat('other', 5, 1_000)],
            1,
            50,
            100,
            DeckFactory::withTop(['AS', 'KH', 'AD', 'KC', '2C', '3C', '4C', '5C', '6C', '7C', '8C', '9C']),
        );

        self::assertSame('button', $hand->currentPlayerId());
        self::assertSame(50, $hand->playerState('button')['round_committed']);
        self::assertSame(100, $hand->playerState('other')['round_committed']);
        self::assertEmpty(array_filter($hand->publicEvents(), static fn ($event): bool => $event->type === 'hole_card_dealt'));

        $buttonCards = array_values(array_filter(
            $hand->eventsVisibleTo('button'),
            static fn ($event): bool => $event->type === 'hole_card_dealt',
        ));
        self::assertSame(['KH', 'KC'], array_map(static fn ($event): string => $event->payload['card'], $buttonCards));

        HandDriver::act($hand, ActionType::Call);
        HandDriver::act($hand, ActionType::Check);
        while ($hand->phase() !== HandPhase::Settled) {
            HandDriver::act($hand, ActionType::Check);
        }

        self::assertSame(['3C', '4C', '5C', '7C', '9C'], $hand->boardCodes());
        self::assertSame(3, $hand->burnedCardCount());
        self::assertSame(40, $hand->remainingDeckCount());
        self::assertNotNull($hand->settlement());
    }

    public function testMultiwayFirstPreflopActorIsLeftOfBigBlind(): void
    {
        $hand = PokerHand::start(
            'deal-2',
            [new Seat('button', 1, 1_000), new Seat('sb', 3, 1_000), new Seat('bb', 6, 1_000), new Seat('utg', 8, 1_000)],
            1,
            50,
            100,
            DeckFactory::withTop([]),
        );
        self::assertSame('utg', $hand->currentPlayerId());
    }

    /** @return iterable<string, array{list<int>}> */
    public static function tableSizes(): iterable
    {
        yield 'heads-up' => [[1, 5]];
        yield 'three players' => [[1, 4, 9]];
        yield 'six players' => [[1, 3, 6, 10, 15, 21]];
        yield 'nine players' => [[1, 2, 4, 7, 11, 16, 22, 29, 37]];
    }

    #[DataProvider('tableSizes')]
    public function testFixedDealForTwoThreeSixAndNineSparseSeats(array $seatNumbers): void
    {
        $codes = array_map(static fn ($card): string => $card->code(), Deck::standardCards());
        $seats = [];
        foreach ($seatNumbers as $index => $seatNumber) {
            $seats[] = new Seat('P' . ($index + 1), $seatNumber, 10_000);
        }
        $hand = PokerHand::start('fixed-' . count($seats), $seats, $seatNumbers[0], 50, 100, DeckFactory::withTop([]));

        $dealOrder = [...array_slice($seats, 1), $seats[0]];
        foreach ($dealOrder as $index => $seat) {
            $events = array_values(array_filter(
                $hand->eventsVisibleTo($seat->playerId),
                static fn ($event): bool => $event->type === 'hole_card_dealt',
            ));
            self::assertSame([$codes[$index], $codes[$index + count($seats)]], array_map(static fn ($event): string => $event->payload['card'], $events));
        }

        while ($hand->phase() !== HandPhase::Settled) {
            $legal = $hand->legalActions();
            HandDriver::act($hand, $legal->allows(ActionType::Check) ? ActionType::Check : ActionType::Call);
        }
        $offset = count($seats) * 2;
        self::assertSame([$codes[$offset + 1], $codes[$offset + 2], $codes[$offset + 3], $codes[$offset + 5], $codes[$offset + 7]], $hand->boardCodes());
        self::assertSame([$codes[$offset], $codes[$offset + 4], $codes[$offset + 6]], HandInspector::burnedCodes($hand));
        self::assertSame(52 - ($offset + 8), $hand->remainingDeckCount());
    }

    public function testNormalShowdownStartsWithRiverAggressorAndHidesKnownLoser(): void
    {
        $hand = PokerHand::start(
            'showdown-order',
            [new Seat('button', 1, 1_000), new Seat('other', 2, 1_000)],
            1,
            50,
            100,
            DeckFactory::withTop(['2C', 'AS', '3D', 'AD', '4C', 'KC', 'QH', 'JS', '5C', '9D', '6C', '7H']),
        );
        HandDriver::act($hand, ActionType::Call);
        HandDriver::act($hand, ActionType::Check);
        for ($street = 0; $street < 2; ++$street) {
            HandDriver::act($hand, ActionType::Check);
            HandDriver::act($hand, ActionType::Check);
        }
        HandDriver::act($hand, ActionType::Check);
        HandDriver::act($hand, ActionType::Bet, 100);
        HandDriver::act($hand, ActionType::Call);

        $result = $hand->settlement();
        self::assertNotNull($result);
        self::assertSame(['button', 'other'], $result->showdownOrder);
        self::assertSame(['button'], array_keys($result->revealedHoleCards));
        $settledEvent = array_values(array_filter($hand->publicEvents(), static fn ($event): bool => $event->type === 'hand_settled'))[0];
        self::assertArrayNotHasKey('other', $settledEvent->payload['revealed_hole_cards']);
    }
}
