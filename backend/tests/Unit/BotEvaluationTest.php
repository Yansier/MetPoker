<?php

declare(strict_types=1);

namespace MetPoker\Tests\Unit;

use MetPoker\Domain\Bot\Context\BotDecisionContext;
use MetPoker\Domain\Bot\Context\BotPublicPlayer;
use MetPoker\Domain\Bot\Evaluation\EquityEstimator;
use MetPoker\Domain\Bot\Evaluation\PairPosition;
use MetPoker\Domain\Bot\Evaluation\PostflopEvaluator;
use MetPoker\Domain\Bot\Evaluation\PreflopEvaluator;
use MetPoker\Domain\Bot\Evaluation\UnknownCardSampler;
use MetPoker\Domain\Bot\Profile\BotDifficulty;
use MetPoker\Domain\Bot\Profile\BotPersonality;
use MetPoker\Domain\Bot\Profile\BotProfile;
use MetPoker\Domain\Poker\Betting\ActionType;
use MetPoker\Domain\Poker\Betting\AllInCategory;
use MetPoker\Domain\Poker\Betting\LegalActions;
use MetPoker\Domain\Poker\Card\Card;
use MetPoker\Domain\Poker\Contracts\RandomSource;
use MetPoker\Domain\Poker\Game\HandPhase;
use MetPoker\Domain\Poker\HandEvaluation\HandCategory;
use MetPoker\Tests\Support\SeededRandomSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BotEvaluationTest extends TestCase
{
    public function testPreflopScoresPairsSuitednessConnectivityAndHighCards(): void
    {
        $evaluator = new PreflopEvaluator();
        $score = fn (string $a, string $b): float => $evaluator->evaluate($this->context([$a, $b]));
        $aces = $score('AS', 'AH');
        $kings = $score('KS', 'KH');
        $sevens = $score('7S', '7H');
        $deuces = $score('2S', '2H');
        $weak = $score('7S', '2H');
        self::assertGreaterThan(0.9, $aces);
        self::assertGreaterThan($kings, $aces);
        self::assertGreaterThan($sevens, $kings);
        self::assertGreaterThan($deuces, $sevens);
        self::assertGreaterThan($weak, $deuces);
        self::assertGreaterThan($weak, $score('AS', 'KH'));
        self::assertGreaterThan($score('TS', '9H'), $score('TS', '9S'));
        self::assertGreaterThan($score('TS', '8S'), $score('TS', '9S'));
        self::assertGreaterThan($score('TS', '6S'), $score('TS', '8S'));
        self::assertLessThan(0.30, $weak);
        self::assertSame($score('TS', '9S'), $score('9S', 'TS'));
    }

    public function testPreflopSpeculationDiscountDependsOnStackAndOpponents(): void
    {
        $evaluator = new PreflopEvaluator();
        $hole = ['TS', '8S'];
        $singleDeep = $evaluator->evaluate($this->context($hole));
        $manyDeep = $evaluator->evaluate($this->context($hole, opponents: 5));
        $singleShallow = $evaluator->evaluate($this->context($hole, stack: 180));
        self::assertLessThan($singleDeep, $manyDeep);
        self::assertLessThan($singleDeep, $singleShallow);
    }

    public function testPostflopTracksMadePairsAndPrivateStrength(): void
    {
        $evaluator = new PostflopEvaluator();
        $board = ['KD', '9C', '4S'];
        $top = $evaluator->evaluate($this->context(['KS', '7H'], $board));
        $middle = $evaluator->evaluate($this->context(['9H', '7H'], $board));
        $low = $evaluator->evaluate($this->context(['4H', '7H'], $board));
        $over = $evaluator->evaluate($this->context(['AS', 'AD'], $board));
        $set = $evaluator->evaluate($this->context(['KS', 'KH'], $board));
        self::assertSame(HandCategory::OnePair, $top->rank->category);
        self::assertSame(HandCategory::ThreeOfAKind, $set->rank->category);
        self::assertSame(PairPosition::Top, $top->madePairPosition);
        self::assertSame(PairPosition::Middle, $middle->madePairPosition);
        self::assertSame(PairPosition::Low, $low->madePairPosition);
        self::assertSame(PairPosition::Overpair, $over->madePairPosition);
        self::assertTrue($top->improvesBoard);
        self::assertGreaterThan($low->strength, $middle->strength);
        self::assertGreaterThan($middle->strength, $top->strength);
        self::assertGreaterThan($top->strength, $over->strength);
        self::assertGreaterThan($over->strength, $set->strength);
        self::assertLessThan($top->strength, $evaluator->evaluate($this->context(['KS', '7H'], $board, 4))->strength);
    }

    public static function drawCases(): iterable
    {
        yield 'flush' => [['AS', 'QS'], ['8S', '2S', '7D'], true, false, false, 0];
        yield 'open ended' => [['8D', '9C'], ['TC', 'JS', '2H'], false, true, false, 2];
        yield 'wheel edge open at both ends' => [['2H', '3D'], ['4C', '5S', 'QD'], false, true, false, 2];
        yield 'gutshot' => [['8D', '9C'], ['JC', 'QS', '2H'], false, false, true, 1];
        yield 'broadway needs one rank' => [['AS', 'KC'], ['QC', 'JS', '3D'], false, false, true, 1];
        yield 'board-only flush draw' => [['AD', 'KH'], ['2S', '4S', '7S', 'TS'], false, false, false, 0];
        yield 'board-only straight draw' => [['AD', 'KH'], ['4C', '5D', '6H', '7S'], false, false, false, 0];
        yield 'river draw has no future cards' => [['8D', '9C'], ['TC', 'JS', '2H', '3D', '4C'], false, false, false, 0];
    }

    #[DataProvider('drawCases')]
    public function testDetectsOnlyLivePrivateDraws(
        array $hole,
        array $board,
        bool $flush,
        bool $openEnded,
        bool $gutshot,
        int $straightRanks,
    ): void {
        $value = (new PostflopEvaluator())->evaluate($this->context($hole, $board));
        self::assertSame($flush, $value->flushDraw);
        self::assertSame($openEnded, $value->openEnded);
        self::assertSame($gutshot, $value->gutshot);
        self::assertSame($straightRanks, $value->straightOutRanks);
        self::assertSame(5 - count($board), $value->remainingBoardCards);
    }

    public function testPostflopSeparatesPublicThreatsSharedStrengthAndKickerImprovements(): void
    {
        $evaluator = new PostflopEvaluator();
        $precursor = $evaluator->evaluate($this->context(['AC', 'QH'], ['7D', '7S', '9S', 'TS']));
        self::assertTrue($precursor->boardPaired);
        self::assertTrue($precursor->boardFlushThreat);
        self::assertTrue($precursor->boardStraightThreat);
        $board = ['7D', '7S', '7C', 'KH', '4D'];
        $sharedTrips = $evaluator->evaluate($this->context(['2C', '3H'], $board));
        $betterKicker = $evaluator->evaluate($this->context(['AS', '3H'], $board));
        $quads = $evaluator->evaluate($this->context(['7H', '3H'], $board));
        self::assertSame(HandCategory::ThreeOfAKind, $sharedTrips->rank->category);
        self::assertFalse($sharedTrips->improvesBoard);
        self::assertTrue($betterKicker->improvesBoard);
        self::assertLessThan(0.50, $betterKicker->strength);
        self::assertGreaterThan(0.90, $quads->strength);

        $publicFlush = $evaluator->evaluate($this->context(['2C', '7D'], ['AS', 'JS', '8S', '5S', '3S']));
        self::assertSame(HandCategory::Flush, $publicFlush->rank->category);
        self::assertFalse($publicFlush->improvesBoard);
        self::assertLessThan(0.50, $publicFlush->strength);
    }

    public function testUnknownPoolAndSampleExcludeOnlyKnownCardsAndNeverRepeat(): void
    {
        $sampler = new UnknownCardSampler();
        $known = ['AS', 'KH', '2S', '5S', '9D'];
        $pool = $sampler->pool(array_map(Card::fromString(...), $known));
        $poolCodes = array_map(static fn (Card $card): string => $card->code(), $pool);
        self::assertCount(47, $pool);
        self::assertSame([], array_intersect($poolCodes, $known));
        self::assertContains('AC', $poolCodes);
        $first = $sampler->sample($pool, 18, new SeededRandomSource(11));
        $second = $sampler->sample($pool, 18, new SeededRandomSource(11));
        $codes = array_map(static fn (Card $card): string => $card->code(), $first);
        self::assertCount(18, array_unique($codes));
        self::assertSame([], array_intersect($codes, $known));
        self::assertSame($first, $second);
    }

    public function testRiverDeterministicWinsAndSplitSharesInHeadsUpAndMultiwayTies(): void
    {
        $estimator = new EquityEstimator();
        $win = $estimator->estimate($this->context(['AS', 'KS'], ['QS', 'JS', 'TS', '2D', '3H'], 8), 8);
        self::assertSame(8, $win->wins);
        self::assertSame(1.0, $win->winRate);
        self::assertSame(1.0, $win->equity);

        $board = ['AS', 'KS', 'QS', 'JS', 'TS'];
        $headsUp = $estimator->estimate($this->context(['AD', 'KH'], $board), 8);
        $sixWay = $estimator->estimate($this->context(['AD', 'KH'], $board, 5), 8);
        self::assertSame(8, $headsUp->ties);
        self::assertSame(0, $headsUp->losses);
        self::assertSame(0.0, $headsUp->winRate);
        self::assertSame(0.50, $headsUp->equity);
        self::assertSame(8, $sixWay->ties);
        self::assertEqualsWithDelta(1 / 6, $sixWay->equity, 0.000001);
    }

    public function testEquityUsesOnlySamplingRandomWithStrictSampleAndCardBudget(): void
    {
        $sampling = new class implements RandomSource {
            public int $calls = 0;
            private SeededRandomSource $source;

            public function __construct()
            {
                $this->source = new SeededRandomSource(24);
            }

            public function nextInt(int $minimum, int $maximum): int
            {
                ++$this->calls;
                return $this->source->nextInt($minimum, $maximum);
            }
        };
        $decision = new class implements RandomSource {
            public function nextInt(int $minimum, int $maximum): int
            {
                throw new \LogicException('Equity must not consume the decision random source.');
            }
        };
        $estimator = new EquityEstimator();
        $hole = ['AD', 'KH'];
        $board = ['6D', 'JC', 'QC'];
        $result = $estimator->estimate($this->context($hole, $board, 8, sampling: $sampling, decision: $decision), 9);
        $equal = $estimator->estimate($this->context($hole, $board, 8, sampling: new SeededRandomSource(24)), 9);
        self::assertEquals($result, $equal);
        self::assertSame(9, $result->samples);
        self::assertSame(9 * (2 + 8 * 2), $sampling->calls);
        self::assertSame(9, $result->wins + $result->ties + $result->losses);
        self::assertGreaterThanOrEqual(0.0, $result->winRate);
        self::assertGreaterThanOrEqual($result->winRate, $result->equity);
        self::assertLessThanOrEqual(1.0, $result->equity);

        $this->expectException(\InvalidArgumentException::class);
        $estimator->estimate($this->context($hole, $board), EquityEstimator::MAX_SAMPLES + 1);
    }

    /** @param list<string> $hole @param list<string> $board */
    private function context(
        array $hole,
        array $board = [],
        int $opponents = 1,
        int $stack = 2_000,
        ?RandomSource $sampling = null,
        ?RandomSource $decision = null,
    ): BotDecisionContext {
        $phase = match (count($board)) {
            0 => HandPhase::Preflop,
            3 => HandPhase::Flop,
            4 => HandPhase::Turn,
            5 => HandPhase::River,
        };
        $preflop = $phase === HandPhase::Preflop;
        $players = [new BotPublicPlayer('hero', 1, $stack, $preflop ? 10 : 0, 20, false, false)];
        for ($other = 1; $other <= $opponents; ++$other) {
            $posted = $preflop && $other === 1 ? 20 : 0;
            $players[] = new BotPublicPlayer('opponent-' . $other, 3 * $other + 1, $stack, $posted, 20, false, false);
        }
        $legal = $preflop
            ? new LegalActions([ActionType::Fold, ActionType::Call, ActionType::Raise, ActionType::AllIn],
                10, 10, null, 40, $stack + 10, true, true, AllInCategory::FullRaise)
            : new LegalActions([ActionType::Check, ActionType::Bet, ActionType::AllIn],
                0, 0, 20, null, $stack, true, true, AllInCategory::FullOpeningBet);
        return new BotDecisionContext(
            'evaluation-hand', 'evaluation-turn', 'hero', array_map(Card::fromString(...), $hole),
            array_map(Card::fromString(...), $board), $phase, 1, 1, 10, 20, $players, 20 * count($players),
            $preflop ? 20 : 0, $legal, BotProfile::defaults(BotPersonality::Balanced, BotDifficulty::Normal),
            $decision ?? new SeededRandomSource(34), $sampling ?? new SeededRandomSource(73),
        );
    }
}
