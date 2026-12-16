<?php

declare(strict_types=1);

namespace MetPoker\Tests\Unit;

use MetPoker\Application\Realtime\HandPresentation;
use MetPoker\Application\Realtime\SettledHandPresentation;
use MetPoker\Domain\Poker\Betting\ActionType as Act;
use MetPoker\Domain\Poker\Game\PokerHand;
use MetPoker\Domain\Poker\Table\Seat;
use MetPoker\Tests\Support\DeckFactory;
use MetPoker\Tests\Support\HandDriver;
use PHPUnit\Framework\TestCase;

final class SettledHandPresentationTest extends TestCase
{
    public function testUncontestedWinnerKeepsPrivateCardsAndBlindReturnSeparate(): void
    {
        $hand = $this->headsUp();
        HandDriver::act($hand, Act::Fold);
        $record = SettledHandPresentation::fromHand($hand, ['A' => 'Alice', 'B' => 'Bob'], []);
        $public = $record->detail(null);
        self::assertSame([], $public['board']);
        self::assertSame(['player_id' => 'B', 'name' => 'Bob', 'amount' => 100, 'revealed_cards' => [], 'hand_rank' => null], $public['winners'][0]);
        self::assertArrayNotHasKey('personal', $public);
        $loser = $record->detail('A')['personal'];
        self::assertSame(['AS', 'AD'], $loser['hole_cards']);
        self::assertSame('folded_reference', $loser['rank_basis']);
        self::assertNull($loser['hand_rank']);
        $winner = $record->detail('B')['personal'];
        self::assertSame([100, 50, 50, 100, 50], array_map(fn ($field) => $winner[$field],
            ['gross_committed', 'uncalled_returned', 'net_committed', 'pot_awarded', 'net_game_profit']));
        self::assertSame(100, $public['total_pot']);
        self::assertArrayNotHasKey('personal', SettledHandPresentation::fromHand($hand, [], ['B'])->detail('B'));
    }

    public function testShowdownProjectsTheEngineBestFiveAndKickers(): void
    {
        $hand = $this->headsUp();
        HandDriver::act($hand, Act::Call);
        for ($i = 0; $i < 6; ++$i) {
            HandDriver::act($hand, Act::Check);
        }
        HandDriver::act($hand, Act::Bet, 100);
        HandDriver::act($hand, Act::Call);
        $view = SettledHandPresentation::fromHand($hand, [], [])->detail('B');
        self::assertSame('showdown', $view['reason']);
        self::assertSame(['KC', 'QH', 'JS', '9D', '7H'], $view['board']);
        self::assertSame(['AS', 'AD'], $view['winners'][0]['revealed_cards']);
        $rank = $view['winners'][0]['hand_rank'];
        self::assertSame('OnePair', $rank['category']);
        self::assertSame([14, 13, 12, 11], $rank['tiebreak']);
        self::assertEqualsCanonicalizing(['AS', 'AD', 'KC', 'QH', 'JS'], $rank['best_five']);
        self::assertSame('showdown', $view['personal']['rank_basis']);
        self::assertSame(['2C', '3D'], $view['personal']['hole_cards']);
        self::assertSame(-200, $view['personal']['net_game_profit']);
    }

    public function testTiedBoardAndMultiplePotsUseActualAwardsAndOddChipOrder(): void
    {
        $hand = PokerHand::start('side', [new Seat('A', 1, 1_000), new Seat('B', 2, 1_001),
            new Seat('D', 3, 1_001), new Seat('C', 4, 301)], 1, 50, 100,
            DeckFactory::withTop(['2C', '3C', '4C', '5C', '2D', '3D', '4D', '5D', '6H', 'AS', 'KS', 'QS', '7H', 'JS', '8H', 'TS']));
        HandDriver::act($hand, Act::AllIn);
        HandDriver::act($hand, Act::Raise, 601);
        HandDriver::act($hand, Act::AllIn);
        HandDriver::act($hand, Act::AllIn);
        HandDriver::act($hand, Act::Fold);
        $view = SettledHandPresentation::fromHand($hand, [], [])->detail('A');
        self::assertSame([1204, 1700], array_column($view['pots'], 'amount'));
        self::assertSame(['B' => 402, 'D' => 401, 'C' => 401], array_column($view['pots'][0]['payouts'], 'amount', 'player_id'));
        self::assertSame(['B' => 850, 'D' => 850], array_column($view['pots'][1]['payouts'], 'amount', 'player_id'));
        foreach ($view['winners'] as $winner) {
            self::assertTrue($winner['hand_rank']['royal_flush']);
            self::assertSame($view['board'], $winner['hand_rank']['best_five']);
        }
        self::assertSame('folded_reference', $view['personal']['rank_basis']);
        self::assertSame(-601, $view['personal']['net_game_profit']);
        $events = new HandPresentation([]);
        $events->capture($hand, 'player');
        self::assertContains('full_raise', array_column($events->events(), 'all_in_category'));
        self::assertContains('full_call', array_column($events->events(), 'all_in_category'));
    }

    public function testFoldedPlayerCanReviewFiveKnownCardsWithoutInventingTurnAndRiver(): void
    {
        $hand = PokerHand::start('flop-fold', [new Seat('A', 1, 1000), new Seat('B', 2, 1000), new Seat('C', 3, 1000)],
            1, 50, 100, DeckFactory::withTop(['2C','3C','AS','2D','3D','AD','4C','KC','QH','JS']));
        foreach ([Act::Call, Act::Call, Act::Check, Act::Check, Act::Bet, Act::Fold, Act::Fold] as $act) {
            HandDriver::act($hand, $act, $act === Act::Bet ? 100 : null);
        }
        $view = SettledHandPresentation::fromHand($hand, [], [])->detail('A');
        self::assertSame(['KC', 'QH', 'JS'], $view['board']);
        self::assertSame([], $view['winners'][0]['revealed_cards']);
        self::assertSame('folded_reference', $view['personal']['rank_basis']);
        self::assertSame('OnePair', $view['personal']['hand_rank']['category']);
    }

    public function testThreeSeparatePotsCanHaveThreeDifferentWinners(): void
    {
        $hand = PokerHand::start('three-pots', [new Seat('A', 1, 2_000), new Seat('B', 2, 1_000),
            new Seat('C', 3, 600), new Seat('D', 4, 300)], 1, 50, 100,
            DeckFactory::withTop(['QS', 'KS', 'AS', 'JH', 'QD', 'KD', 'AD', 'JD', '3C', '2C', '4D', '7H', '5C', '9S', '6C', 'TC']));
        for ($i = 0; $i < 4; ++$i) {
            HandDriver::act($hand, Act::AllIn);
        }
        $view = SettledHandPresentation::fromHand($hand, [], [])->detail('A');
        self::assertSame([1200, 900, 800], array_column($view['pots'], 'amount'));
        self::assertSame(['D', 'C', 'B'], array_map(fn ($pot) => $pot['payouts'][0]['player_id'], $view['pots']));
        self::assertSame([2000, 1000, 1000, 0, -1000], array_map(fn ($field) => $view['personal'][$field],
            ['gross_committed', 'uncalled_returned', 'net_committed', 'pot_awarded', 'net_game_profit']));
    }

    private function headsUp(): PokerHand
    {
        return PokerHand::start('heads-up', [new Seat('A', 1, 1_000), new Seat('B', 2, 1_000)], 1, 50, 100,
            DeckFactory::withTop(['2C', 'AS', '3D', 'AD', '4C', 'KC', 'QH', 'JS', '5C', '9D', '6C', '7H']));
    }
}
