<?php

declare(strict_types=1);

namespace MetPoker\Domain\Poker\Table;

use MetPoker\Domain\Poker\Chip\ChipAmount;

final class Seat
{
    public function __construct(
        public readonly string $playerId,
        public readonly int $seatNumber,
        public readonly int $stack,
    ) {
        if ($playerId === '') {
            throw new \InvalidArgumentException('Player ID cannot be empty.');
        }
        if ($seatNumber < 0) {
            throw new \InvalidArgumentException('Seat number cannot be negative.');
        }
        ChipAmount::assert($stack, 'stack');
        if ($stack === 0) {
            throw new \InvalidArgumentException('A player needs a positive stack to start a hand.');
        }
    }
}
