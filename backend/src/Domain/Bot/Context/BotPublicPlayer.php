<?php

declare(strict_types=1);

namespace MetPoker\Domain\Bot\Context;

use InvalidArgumentException;
use MetPoker\Domain\Poker\Chip\ChipAmount;

final readonly class BotPublicPlayer
{
    public function __construct(
        public string $playerId,
        public int $seatNumber,
        public int $stack,
        public int $roundCommitted,
        public int $netCommitted,
        public bool $folded,
        public bool $allIn,
    ) {
        if ($playerId === '' || $seatNumber < 0 || $roundCommitted > $netCommitted) {
            throw new InvalidArgumentException('Invalid public player snapshot.');
        }
        ChipAmount::assert($stack, 'stack');
        ChipAmount::assert($roundCommitted, 'round commitment');
        ChipAmount::assert($netCommitted, 'net commitment');
    }
}
