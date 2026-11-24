<?php

declare(strict_types=1);

namespace MetPoker\Domain\Poker\Table;

use MetPoker\Domain\Poker\Contracts\RandomSource;

final class ButtonSelector
{
    /** @param list<int> $seats */
    public static function initial(array $seats, RandomSource $random): int
    {
        $seats = array_values(array_unique($seats));
        if (count($seats) < 2 || count($seats) > 9) {
            throw new \InvalidArgumentException('A table must have between two and nine unique occupied seats.');
        }
        sort($seats, SORT_NUMERIC);

        return $seats[$random->nextInt(0, count($seats) - 1)];
    }

    /** @param list<int> $eligibleSeats */
    public static function next(int $currentButton, array $eligibleSeats): int
    {
        return SeatOrder::next($currentButton, $eligibleSeats);
    }
}
