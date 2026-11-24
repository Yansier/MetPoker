<?php

declare(strict_types=1);

namespace MetPoker\Tests\Unit;

use MetPoker\Domain\Poker\Card\Card;
use MetPoker\Domain\Poker\HandEvaluation\HandCategory;
use MetPoker\Domain\Poker\HandEvaluation\HandEvaluator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HandEvaluatorTest extends TestCase
{
    /** @return iterable<string, array{list<string>, HandCategory, list<int>}> */
    public static function categories(): iterable
    {
        yield 'high card' => [['AS', 'KD', '9C', '6H', '3S', '2D', '4C'], HandCategory::HighCard, [14, 13, 9, 6, 4]];
        yield 'one pair' => [['AS', 'AD', 'KC', 'QH', '9S', '3D', '2C'], HandCategory::OnePair, [14, 13, 12, 9]];
        yield 'two pair' => [['AS', 'AD', 'KC', 'KH', '9S', '3D', '2C'], HandCategory::TwoPair, [14, 13, 9]];
        yield 'trips' => [['AS', 'AD', 'AC', 'KH', '9S', '3D', '2C'], HandCategory::ThreeOfAKind, [14, 13, 9]];
        yield 'straight wheel' => [['AS', '2D', '3C', '4H', '5S', 'KD', 'QC'], HandCategory::Straight, [5]];
        yield 'flush' => [['AS', 'JS', '9S', '5S', '2S', 'KD', 'QC'], HandCategory::Flush, [14, 11, 9, 5, 2]];
        yield 'full house' => [['AS', 'AD', 'AC', 'KH', 'KS', '3D', '2C'], HandCategory::FullHouse, [14, 13]];
        yield 'quads' => [['AS', 'AD', 'AC', 'AH', 'KS', '3D', '2C'], HandCategory::FourOfAKind, [14, 13]];
        yield 'straight flush' => [['9S', 'TS', 'JS', 'QS', 'KS', '3D', '2C'], HandCategory::StraightFlush, [13]];
        yield 'royal flush' => [['AS', 'KS', 'QS', 'JS', 'TS', '3D', '2C'], HandCategory::StraightFlush, [14]];
    }

    #[DataProvider('categories')]
    public function testEvaluatesAllHandCategories(array $codes, HandCategory $category, array $tieBreak): void
    {
        $rank = (new HandEvaluator())->evaluate(array_map(Card::fromString(...), $codes));
        self::assertSame($category, $rank->category);
        self::assertSame($tieBreak, $rank->tieBreak);
    }

    public function testBestFiveAndKickersDecideWinnerWithoutSuitRanking(): void
    {
        $evaluator = new HandEvaluator();
        $aceKicker = $evaluator->evaluate(array_map(Card::fromString(...), ['9S', '9D', 'AS', 'KC', 'QH', '3D', '2C']));
        $jackKicker = $evaluator->evaluate(array_map(Card::fromString(...), ['9H', '9C', 'JS', 'KC', 'QH', '3S', '2D']));
        self::assertGreaterThan(0, $aceKicker->compareTo($jackKicker));

        $sameRanksDifferentSuits = $evaluator->evaluate(array_map(Card::fromString(...), ['9H', '9C', 'AH', 'KD', 'QS', '3C', '2H']));
        self::assertSame(0, $aceKicker->compareTo($sameRanksDifferentSuits));
    }

    public function testSelectsBestFullHouseFromTwoTripsAndBestTwoPairsFromThreePairs(): void
    {
        $evaluator = new HandEvaluator();
        $fullHouse = $evaluator->evaluate(array_map(Card::fromString(...), ['AS', 'AD', 'AC', 'KS', 'KD', 'KC', '2C']));
        self::assertSame([14, 13], $fullHouse->tieBreak);
        $twoPair = $evaluator->evaluate(array_map(Card::fromString(...), ['AS', 'AD', 'KS', 'KD', 'QS', 'QD', 'JC']));
        self::assertSame([14, 13, 12], $twoPair->tieBreak);
    }

    public function testSixHighStraightBeatsWheelFlushesCompareLexicographicallyAndInputOrderIsStable(): void
    {
        $evaluator = new HandEvaluator();
        $wheelCodes = ['AS', '2D', '3C', '4H', '5S', 'KD', 'QC'];
        $sixHigh = $evaluator->evaluate(array_map(Card::fromString(...), ['2S', '3D', '4C', '5H', '6S', 'KD', 'QC']));
        $wheel = $evaluator->evaluate(array_map(Card::fromString(...), $wheelCodes));
        self::assertGreaterThan(0, $sixHigh->compareTo($wheel));
        $betterFlush = $evaluator->evaluate(array_map(Card::fromString(...), ['AS', 'JS', '9S', '5S', '3S', 'KD', 'QC']));
        $worseFlush = $evaluator->evaluate(array_map(Card::fromString(...), ['AS', 'TS', '9S', '5S', '3S', 'KD', 'QC']));
        self::assertGreaterThan(0, $betterFlush->compareTo($worseFlush));
        self::assertSame($wheel->sortKey(), $evaluator->evaluate(array_map(Card::fromString(...), array_reverse($wheelCodes)))->sortKey());
    }

    public function testRejectsDuplicateCards(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new HandEvaluator())->evaluate(array_map(Card::fromString(...), ['AS', 'AS', '3C', '4H', '5S']));
    }
}
