<?php

declare(strict_types=1);

namespace MetPoker\Domain\Poker\Settlement;

use MetPoker\Domain\Poker\Pot\SettlementPot;

final class PotAward
{
    /** @param array<string, int> $amountsByPlayer @param array<string, array{category: string, kickers: list<int>}> $winningRanks */
    public function __construct(
        public readonly SettlementPot $pot,
        public readonly array $amountsByPlayer,
        public readonly array $winningRanks,
    ) {
    }
}
