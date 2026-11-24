<?php

declare(strict_types=1);

namespace MetPoker\Tests\Unit;

use MetPoker\Domain\Poker\Table\ButtonSelector;
use MetPoker\Domain\Poker\Table\SeatOrder;
use MetPoker\Tests\Support\SeededRandomSource;
use PHPUnit\Framework\TestCase;

final class TablePositionTest extends TestCase
{
    public function testSparseSeatsRotateClockwiseAndSkipVacancies(): void
    {
        self::assertSame([3, 7, 1], SeatOrder::clockwiseFrom(1, [7, 1, 3]));
        self::assertSame(7, ButtonSelector::next(3, [1, 3, 7]));
        self::assertContains(ButtonSelector::initial([1, 4, 8], new SeededRandomSource(7)), [1, 4, 8]);
    }

    public function testInitialButtonRejectsDuplicateSeatListThatHasOnlyOneUniqueSeat(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ButtonSelector::initial([4, 4], new SeededRandomSource(7));
    }
}
