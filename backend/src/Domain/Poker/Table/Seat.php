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
        if ($playerId === '' || preg_match('//u', $playerId) !== 1 || preg_match('/[\x00-\x1F\x7F]/', $playerId) === 1) {
            throw new \InvalidArgumentException('Player ID must be a nonempty UTF-8 string without ASCII control characters.');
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
