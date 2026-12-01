<?php

declare(strict_types=1);

namespace MetPoker\Tests\Unit;

use MetPoker\Domain\Poker\Betting\ActionType;
use MetPoker\Domain\Poker\Betting\AllInCategory;
use MetPoker\Domain\Poker\Exception\InvalidAction;
use MetPoker\Domain\Poker\Game\EndReason;
use MetPoker\Domain\Poker\Game\HandPhase;
use MetPoker\Domain\Poker\Game\PokerHand;
use MetPoker\Domain\Poker\Table\Seat;
use MetPoker\Tests\Support\DeckFactory;
use MetPoker\Tests\Support\HandDriver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HandBoundaryTest extends TestCase
{
    public function testFoldLeavesMatchedBigBlindWithoutExtraTurn(): void
    {
        $hand = PokerHand::start('matched', [
            new Seat('A', 1, 1_000), new Seat('B', 2, 50), new Seat('C', 3, 1_000),
        ], 1, 50, 100, DeckFactory::withTop([]));
        self::assertSame('A', $hand->currentPlayerId());
        HandDriver::act($hand, ActionType::Fold);

        self::assertSame(HandPhase::Settled, $hand->phase());
        self::assertNull($hand->currentPlayerId());
        self::assertNull($hand->turnId());
        $turns = array_filter($hand->publicEvents(), static fn ($event): bool => $event->type === 'turn_started');
        self::assertCount(1, $turns);
        self::assertCount(5, $hand->boardCodes());
        self::assertSame(3, $hand->burnedCardCount());
        $result = $hand->settlement();
        self::assertSame(EndReason::Showdown, $result->endReason);
        self::assertSame(['C' => 50], $result->uncalledReturns);
        self::assertSame(100, $result->potAwards[0]->pot->amount);
        self::assertSame(2_050, array_sum(array_column($result->players, 'finalStack')));
    }

    public function testShortBlindCannotTurnUnmatchableExcessIntoAllInCall(): void
    {
        $hand = PokerHand::start('short', [new Seat('A', 1, 80), new Seat('B', 2, 60)],
            1, 50, 100, DeckFactory::withTop(['2C', 'AS', '3D', 'AD', '4C', 'KC', 'QH', 'JS', '5C', '9D', '6C', '7H']));
        $legal = $hand->legalActions();
        self::assertSame(50, $legal->callAmount);
        self::assertSame(10, $legal->actualCallAmount);
        $before = [$hand->phase(), $hand->turnId(), $hand->currentPlayerId(), $hand->playerState('A'),
            $hand->playerState('B'), $hand->boardCodes(), $hand->remainingDeckCount(), $hand->eventsVisibleTo('A')];
        try {
            HandDriver::act($hand, ActionType::AllIn);
            self::fail('All-in above the matchable amount was accepted.');
        } catch (InvalidAction) {
            self::assertSame($before, [$hand->phase(), $hand->turnId(), $hand->currentPlayerId(), $hand->playerState('A'),
                $hand->playerState('B'), $hand->boardCodes(), $hand->remainingDeckCount(), $hand->eventsVisibleTo('A')]);
        }

        self::assertSame([ActionType::Fold, ActionType::Call], $legal->types);
        self::assertNull($legal->allInCategory);
        self::assertSame([], $hand->boardCodes());
        HandDriver::act($hand, ActionType::Call);
        $result = $hand->settlement();
        self::assertSame(120, $result->potAwards[0]->pot->amount);
        self::assertSame([], $result->uncalledReturns);
        self::assertSame(60, $result->players['A']->grossCommitted);
        self::assertSame(20, $result->players['A']->finalStack - $result->players['A']->potAwarded);
    }

    public static function matchableStacks(): iterable
    {
        yield 'below required' => [55, AllInCategory::ShortCall, 55, ['B' => 5]];
        yield 'exactly required' => [60, AllInCategory::FullCall, 60, []];
    }

    #[DataProvider('matchableStacks')]
    public function testAllInCallWithinMatchableAmount(int $stack, AllInCategory $category, int $matched, array $refund): void
    {
        $hand = PokerHand::start('match', [new Seat('A', 1, $stack), new Seat('B', 2, 60)],
            1, 50, 100, DeckFactory::withTop([]));
        self::assertSame(HandPhase::Preflop, $hand->phase());
        self::assertSame([], $hand->boardCodes());
        self::assertSame($category, $hand->legalActions()->allInCategory);
        HandDriver::act($hand, ActionType::AllIn);
        self::assertSame(2 * $matched, $hand->settlement()->potAwards[0]->pot->amount);
        self::assertSame($refund, $hand->settlement()->uncalledReturns);
    }

    public function testRespondingPlayersKeepNominalCallAndWaitForBothActions(): void
    {
        $hand = PokerHand::start('responders', [
            new Seat('A', 1, 80), new Seat('B', 2, 1_000), new Seat('C', 3, 60),
        ], 1, 50, 100, DeckFactory::withTop([]));
        self::assertSame(100, $hand->legalActions()->callAmount);
        self::assertSame(80, $hand->legalActions()->actualCallAmount);
        self::assertSame(AllInCategory::ShortCall, $hand->legalActions()->allInCategory);
        HandDriver::act($hand, ActionType::AllIn);
        self::assertSame('B', $hand->currentPlayerId());
        self::assertSame([], $hand->boardCodes());
        self::assertSame(50, $hand->legalActions()->callAmount);
        self::assertSame(30, $hand->legalActions()->actualCallAmount);
        HandDriver::act($hand, ActionType::Call);
        self::assertSame([180, 40], array_map(static fn ($award): int => $award->pot->amount, $hand->settlement()->potAwards));
    }

    public function testUncontestedHandDoesNotRunOutAndSettlementReadIsStable(): void
    {
        $hand = PokerHand::start('fold', [new Seat('A', 1, 1_000), new Seat('B', 2, 1_000)],
            1, 50, 100, DeckFactory::withTop([]));
        HandDriver::act($hand, ActionType::Fold);
        $result = $hand->settlement();
        self::assertSame(EndReason::Uncontested, $result->endReason);
        self::assertSame([], $result->board);
        self::assertSame(0, $hand->burnedCardCount());
        $before = [$hand->playerState('A'), $hand->playerState('B'), $hand->publicEvents()];
        self::assertSame($result, $hand->settlement());
        self::assertSame($before, [$hand->playerState('A'), $hand->playerState('B'), $hand->publicEvents()]);
    }

    public function testThreeWayAllInRefundPrecedesSettlementAndOnlyMatchedPotsPay(): void
    {
        $hand = PokerHand::start('three-way-refund', [
            new Seat('A', 1, 1_000), new Seat('B', 2, 600), new Seat('C', 3, 300),
        ], 1, 50, 100, DeckFactory::withTop([]));
        HandDriver::act($hand, ActionType::AllIn);
        HandDriver::act($hand, ActionType::Call);
        HandDriver::act($hand, ActionType::Call);
        $result = $hand->settlement();
        self::assertSame(['A' => 400], $result->uncalledReturns);
        self::assertSame([900, 600], array_map(static fn ($award): int => $award->pot->amount, $result->potAwards));
        self::assertSame(600, $result->players['A']->netCommitted);
        self::assertSame(1_900, array_sum(array_column($result->players, 'finalStack')));
        $types = array_column($hand->publicEvents(), 'type');
        self::assertLessThan(array_search('hand_settled', $types, true), array_search('uncalled_returned', $types, true));
    }
}
