<?php

declare(strict_types=1);

namespace MetPoker\Domain\Poker\Settlement;

final class PlayerSettlement
{
    public function __construct(
        public readonly string $playerId,
        public readonly int $seatNumber,
        public readonly int $openingStack,
        public readonly int $grossCommitted,
        public readonly int $uncalledReturned,
        public readonly int $netCommitted,
        public readonly int $potAwarded,
        public readonly int $finalStack,
        public readonly int $netGameProfit,
        public readonly bool $folded,
    ) {
    }
}
