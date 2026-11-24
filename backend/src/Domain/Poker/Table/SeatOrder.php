<?php

declare(strict_types=1);

namespace MetPoker\Domain\Poker\Table;

final class SeatOrder
{
    /** @param list<int> $seats @return list<int> */
    public static function clockwiseFrom(int $afterSeat, array $seats): array
    {
        $seats = array_values(array_unique($seats));
        sort($seats, SORT_NUMERIC);
        if ($seats === []) {
            return [];
        }

        $after = [];
        $before = [];
        foreach ($seats as $seat) {
            if ($seat > $afterSeat) {
                $after[] = $seat;
            } else {
                $before[] = $seat;
            }
        }

        return [...$after, ...$before];
    }

    /** @param list<int> $seats */
    public static function next(int $afterSeat, array $seats): int
    {
        return self::clockwiseFrom($afterSeat, $seats)[0]
            ?? throw new \InvalidArgumentException('Cannot select a seat from an empty table.');
    }

    /**
     * Returns the seat immediately preceding $seat in the supplied circular order.
     * This is useful when an algorithm selects "clockwise after" a cursor.
     *
     * @param list<int> $seats
     */
    public static function nextBefore(int $seat, array $seats): int
    {
        $seats = array_values(array_unique($seats));
        sort($seats, SORT_NUMERIC);
        $index = array_search($seat, $seats, true);
        if ($index === false) {
            throw new \InvalidArgumentException('The requested seat is not present.');
        }
        return $seats[($index - 1 + count($seats)) % count($seats)];
    }
}
