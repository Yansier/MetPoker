<?php

declare(strict_types=1);

namespace MetPoker\Tests\Unit;

use MetPoker\Domain\Poker\Exception\InvariantViolation;
use MetPoker\Domain\Poker\Pot\PotBuilder;
use PHPUnit\Framework\TestCase;

final class PotBuilderTest extends TestCase
{
    public function testAllInAndFoldedContributionsBuildMainAndSidePots(): void
    {
        $pots = (new PotBuilder())->build(
            ['A' => 100, 'B' => 200, 'C' => 200, 'D' => 200],
            ['A' => false, 'B' => false, 'C' => true, 'D' => false],
        );
        self::assertSame([400, 300], array_map(static fn ($pot): int => $pot->amount, $pots));
        self::assertSame([['A', 'B', 'D'], ['B', 'D']], array_map(static fn ($pot): array => $pot->eligiblePlayerIds, $pots));
    }

    public function testRejectsUnreturnedSingleContributorLayer(): void
    {
        $this->expectException(InvariantViolation::class);
        (new PotBuilder())->build(
            ['A' => 100, 'B' => 200, 'C' => 200, 'D' => 400],
            ['A' => false, 'B' => false, 'C' => true, 'D' => false],
        );
    }

    public function testRejectsLayerWithoutEligibleWinner(): void
    {
        $this->expectException(InvariantViolation::class);
        (new PotBuilder())->build(['A' => 5, 'B' => 5, 'C' => 2], ['A' => true, 'B' => true, 'C' => false]);
    }

    public function testAdjacentRawLayersWithSameEligibilityMerge(): void
    {
        $pots = (new PotBuilder())->build(
            ['A' => 5, 'B' => 5, 'C' => 1, 'D' => 2, 'E' => 3],
            ['A' => false, 'B' => false, 'C' => true, 'D' => true, 'E' => true],
        );
        self::assertCount(1, $pots);
        self::assertSame(16, $pots[0]->amount);
        self::assertSame(['A', 'B'], $pots[0]->eligiblePlayerIds);
        self::assertCount(4, $pots[0]->layers);
    }

    public function testThreeWayOneThousandSixHundredThreeHundredAfterUncalledReturn(): void
    {
        $pots = (new PotBuilder())->build(
            ['A' => 600, 'B' => 600, 'C' => 300],
            ['A' => false, 'B' => false, 'C' => false],
        );
        self::assertSame([900, 600], array_map(static fn ($pot): int => $pot->amount, $pots));
        self::assertSame([['A', 'B', 'C'], ['A', 'B']], array_map(static fn ($pot): array => $pot->eligiblePlayerIds, $pots));
    }
}
