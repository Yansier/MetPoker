<?php

declare(strict_types=1);

namespace MetPoker\Domain\Poker\Settlement;

use MetPoker\Domain\Poker\Game\EndReason;

final class SettlementResult
{
    /**
     * @param list<string> $board
     * @param list<PotAward> $potAwards
     * @param array<string, PlayerSettlement> $players
     * @param array<string, list<string>> $revealedHoleCards
     * @param array<string, int> $uncalledReturns
     * @param list<string> $showdownOrder
     */
    public function __construct(
        public readonly string $handId,
        public readonly EndReason $endReason,
        public readonly array $board,
        public readonly array $potAwards,
        public readonly array $players,
        public readonly array $revealedHoleCards,
        public readonly array $uncalledReturns,
        public readonly array $showdownOrder,
    ) {
    }
}
