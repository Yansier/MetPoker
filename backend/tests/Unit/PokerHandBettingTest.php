<?php

declare(strict_types=1);

namespace MetPoker\Tests\Unit;

use MetPoker\Domain\Poker\Betting\ActionType;
use MetPoker\Domain\Poker\Betting\AllInCategory;
use MetPoker\Domain\Poker\Betting\PlayerAction;
use MetPoker\Domain\Poker\Exception\InvalidAction;
use MetPoker\Domain\Poker\Game\HandPhase;
use MetPoker\Domain\Poker\Game\PokerHand;
use MetPoker\Domain\Poker\Table\Seat;
use MetPoker\Tests\Support\DeckFactory;
use MetPoker\Tests\Support\HandDriver;
use PHPUnit\Framework\TestCase;

final class PokerHandBettingTest extends TestCase
{
    public function testSingleShortAllInDoesNotReopenRaiseRights(): void
    {
        $hand = PokerHand::start(
            'short-raise',
            [new Seat('A', 1, 1_000), new Seat('B', 2, 180), new Seat('C', 3, 1_000)],
            1,
            50,
            100,
            DeckFactory::withTop([]),
        );
        self::assertSame('A', $hand->currentPlayerId());
        HandDriver::act($hand, ActionType::Call);
        self::assertSame('B', $hand->currentPlayerId());
        self::assertSame(AllInCategory::ShortRaise, $hand->legalActions()->allInCategory);
        HandDriver::act($hand, ActionType::AllIn);
        HandDriver::act($hand, ActionType::Call);

        self::assertSame('A', $hand->currentPlayerId());
        self::assertFalse($hand->legalActions()->raiseReopened);
        self::assertFalse($hand->legalActions()->allows(ActionType::Raise));
        self::assertFalse($hand->legalActions()->allows(ActionType::AllIn));
        self::assertSame(80, $hand->legalActions()->actualCallAmount);
    }

    public function testCumulativeShortAllInsCanReopenForEarlierActor(): void
    {
        $hand = PokerHand::start(
            'cumulative',
            [
                new Seat('A', 1, 150),
                new Seat('B', 2, 200),
                new Seat('C', 3, 1_000),
                new Seat('D', 4, 1_000),
                new Seat('E', 5, 1_000),
            ],
            5,
            50,
            100,
            DeckFactory::withTop([]),
        );
        self::assertSame('C', $hand->currentPlayerId());
        HandDriver::act($hand, ActionType::Call);
        HandDriver::act($hand, ActionType::Call);
        HandDriver::act($hand, ActionType::Fold);
        HandDriver::act($hand, ActionType::AllIn);
        HandDriver::act($hand, ActionType::AllIn);

        self::assertSame('C', $hand->currentPlayerId());
        self::assertTrue($hand->legalActions()->raiseReopened);
        self::assertTrue($hand->legalActions()->allows(ActionType::Raise));
        self::assertSame(300, $hand->legalActions()->minimumRaiseTarget);
    }

    public function testInvalidStaleActionDoesNotMutateState(): void
    {
        $hand = PokerHand::start(
            'atomic',
            [new Seat('A', 1, 1_000), new Seat('B', 2, 1_000)],
            1,
            50,
            100,
            DeckFactory::withTop([]),
        );
        $before = [$hand->phase(), $hand->turnId(), $hand->remainingDeckCount(), $hand->playerState('A'), $hand->playerState('B')];
        try {
            $hand->act(new PlayerAction('atomic', 'stale-turn', 'A', ActionType::Call));
            self::fail('Expected an invalid action.');
        } catch (InvalidAction) {
            self::assertSame($before, [$hand->phase(), $hand->turnId(), $hand->remainingDeckCount(), $hand->playerState('A'), $hand->playerState('B')]);
        }
    }

    public function testUncalledExcessReturnsBeforeUncontestedSettlement(): void
    {
        $hand = PokerHand::start(
            'uncalled',
            [new Seat('A', 1, 1_000), new Seat('B', 2, 1_000)],
            1,
            50,
            100,
            DeckFactory::withTop([]),
        );
        HandDriver::act($hand, ActionType::Raise, 300);
        HandDriver::act($hand, ActionType::Fold);
        self::assertSame(HandPhase::Settled, $hand->phase());
        $a = $hand->settlement()?->players['A'];
        self::assertNotNull($a);
        self::assertSame(300, $a->grossCommitted);
        self::assertSame(200, $a->uncalledReturned);
        self::assertSame(100, $a->netCommitted);
        self::assertSame(1_100, $a->finalStack);
    }

    public function testAllInCallerTriggersAutomaticRunoutAndRevealsEveryEligibleHand(): void
    {
        $hand = PokerHand::start(
            'runout',
            [new Seat('deep', 1, 1_000), new Seat('short', 2, 100)],
            1,
            50,
            100,
            DeckFactory::withTop([]),
        );
        HandDriver::act($hand, ActionType::Call);
        self::assertSame(HandPhase::Settled, $hand->phase());
        self::assertCount(2, $hand->settlement()?->revealedHoleCards ?? []);
        self::assertSame(5, count($hand->boardCodes()));
        $types = array_map(static fn ($event): string => $event->type, $hand->publicEvents());
        self::assertLessThan(array_search('board_dealt', $types, true), array_search('all_in_cards_revealed', $types, true));
    }

    public function testRiverSettlementRevealsAllEligibleWhenOnePlayerWasAlreadyAllIn(): void
    {
        $hand = PokerHand::start(
            'river-all-in-reveal',
            [new Seat('A', 1, 100), new Seat('B', 2, 1_000), new Seat('C', 3, 1_000)],
            1,
            50,
            100,
            DeckFactory::withTop([]),
        );
        HandDriver::act($hand, ActionType::AllIn);
        HandDriver::act($hand, ActionType::Call);
        HandDriver::act($hand, ActionType::Check);
        while ($hand->phase() !== HandPhase::Settled) {
            HandDriver::act($hand, ActionType::Check);
        }
        self::assertCount(3, $hand->settlement()?->revealedHoleCards ?? []);
    }

    public function testShortBlindsUseNominalBigBlindButDoNotCreateFictitiousCall(): void
    {
        $hand = PokerHand::start(
            'short-blinds',
            [new Seat('deep', 1, 1_000), new Seat('short', 2, 60)],
            1,
            50,
            100,
            DeckFactory::withTop([]),
        );
        self::assertSame(100, $hand->currentBet());
        self::assertSame(10, $hand->legalActions()->actualCallAmount);
        HandDriver::act($hand, ActionType::Call);
        self::assertSame(HandPhase::Settled, $hand->phase());
        self::assertSame(60, $hand->settlement()?->players['deep']->netCommitted);
    }

    public function testTwoInsufficientAllInBlindsAutoRunAndReturnUnmatchedExcess(): void
    {
        $hand = PokerHand::start(
            'both-short-blinds',
            [new Seat('small', 1, 30), new Seat('big', 2, 60)],
            1,
            50,
            100,
            DeckFactory::withTop([]),
        );
        self::assertSame(HandPhase::Settled, $hand->phase());
        self::assertSame(['big' => 30], $hand->settlement()?->uncalledReturns);
        self::assertSame(60, $hand->settlement()?->potAwards[0]->pot->amount);
    }

    public function testBigBlindKeepsFreeOptionAndMinimumRaiseTarget(): void
    {
        $hand = PokerHand::start(
            'bb-option',
            [new Seat('A', 1, 1_000), new Seat('B', 2, 1_000), new Seat('C', 3, 1_000)],
            1,
            50,
            100,
            DeckFactory::withTop([]),
        );
        HandDriver::act($hand, ActionType::Call);
        HandDriver::act($hand, ActionType::Call);
        self::assertSame('C', $hand->currentPlayerId());
        self::assertTrue($hand->legalActions()->allows(ActionType::Check));
        self::assertTrue($hand->legalActions()->allows(ActionType::Raise));
        self::assertSame(200, $hand->legalActions()->minimumRaiseTarget);
    }

    public function testShortOpeningAllInIsClassifiedAndCannotBeEnteredAsOrdinaryBet(): void
    {
        $hand = PokerHand::start(
            'short-opening',
            [new Seat('short', 1, 150), new Seat('deep', 2, 1_000)],
            1,
            50,
            100,
            DeckFactory::withTop([]),
        );
        HandDriver::act($hand, ActionType::Call);
        HandDriver::act($hand, ActionType::Check);
        HandDriver::act($hand, ActionType::Check);
        self::assertSame('short', $hand->currentPlayerId());
        self::assertSame(AllInCategory::ShortOpeningBet, $hand->legalActions()->allInCategory);
        self::assertFalse($hand->legalActions()->allows(ActionType::Bet));
        self::assertTrue($hand->legalActions()->allows(ActionType::AllIn));
    }

    public function testFourWayFoldedContributorCreatesThreeLegalPots(): void
    {
        $hand = PokerHand::start(
            'four-way-pots',
            [new Seat('A', 1, 1_000), new Seat('B', 2, 1_000), new Seat('D', 3, 1_000), new Seat('C', 4, 300)],
            1,
            50,
            100,
            DeckFactory::withTop(['2C', '3C', '4C', '5C', '2D', '3D', '4D', '5D', '6H', 'AS', 'KS', 'QS', '7H', 'JS', '8H', 'TS']),
        );
        HandDriver::act($hand, ActionType::AllIn);
        HandDriver::act($hand, ActionType::Raise, 600);
        HandDriver::act($hand, ActionType::AllIn);
        HandDriver::act($hand, ActionType::Call);
        HandDriver::act($hand, ActionType::Fold);

        $result = $hand->settlement();
        self::assertNotNull($result);
        self::assertSame([1_200, 1_700], array_map(static fn ($award): int => $award->pot->amount, $result->potAwards));
        self::assertCount(2, $result->potAwards[1]->pot->layers);
        self::assertSame([400, 1_250, 1_250, 400], [
            $result->players['A']->finalStack,
            $result->players['B']->finalStack,
            $result->players['D']->finalStack,
            $result->players['C']->finalStack,
        ]);
    }

    public function testMinimumRaiseTargetTracksLastCompleteRaise(): void
    {
        $hand = PokerHand::start(
            'minimum-raise',
            [new Seat('A', 1, 2_000), new Seat('B', 2, 2_000), new Seat('C', 3, 2_000), new Seat('D', 4, 2_000)],
            4,
            50,
            100,
            DeckFactory::withTop([]),
        );
        HandDriver::act($hand, ActionType::Raise, 300);
        HandDriver::act($hand, ActionType::Raise, 700);
        self::assertSame(1_100, $hand->legalActions()->minimumRaiseTarget);
        self::assertSame(400, $hand->lastFullRaiseSize());
    }

    public function testReopenedRightsStillCannotRaiseWhenNobodyCanRespond(): void
    {
        $hand = PokerHand::start(
            'no-responder',
            [new Seat('A', 1, 1_000), new Seat('B', 2, 380), new Seat('C', 3, 500)],
            1,
            50,
            100,
            DeckFactory::withTop([]),
        );
        HandDriver::act($hand, ActionType::Raise, 300);
        HandDriver::act($hand, ActionType::AllIn);
        HandDriver::act($hand, ActionType::AllIn);
        self::assertSame('A', $hand->currentPlayerId());
        self::assertTrue($hand->legalActions()->raiseReopened);
        self::assertFalse($hand->legalActions()->hasRespondingOpponent);
        self::assertFalse($hand->legalActions()->allows(ActionType::Raise));
        self::assertFalse($hand->legalActions()->allows(ActionType::AllIn));
    }

    public function testRaiseRightsAreTrackedPerPlayerAfterCumulativeShortAllIns(): void
    {
        $hand = PokerHand::start(
            'per-player-rights',
            [
                new Seat('E', 1, 1_000),
                new Seat('X', 2, 1_000),
                new Seat('Y', 3, 1_000),
                new Seat('A', 4, 1_000),
                new Seat('B', 5, 125),
                new Seat('C', 6, 1_000),
                new Seat('D', 7, 200),
            ],
            1,
            50,
            100,
            DeckFactory::withTop([]),
        );
        HandDriver::act($hand, ActionType::Call);
        HandDriver::act($hand, ActionType::AllIn);
        HandDriver::act($hand, ActionType::Call);
        HandDriver::act($hand, ActionType::AllIn);
        HandDriver::act($hand, ActionType::Call);
        HandDriver::act($hand, ActionType::Fold);
        HandDriver::act($hand, ActionType::Fold);
        self::assertSame('A', $hand->currentPlayerId());
        self::assertTrue($hand->legalActions()->raiseReopened);
        HandDriver::act($hand, ActionType::Call);
        self::assertSame('C', $hand->currentPlayerId());
        self::assertFalse($hand->legalActions()->raiseReopened);
        self::assertSame(75, $hand->legalActions()->actualCallAmount);
    }
}
