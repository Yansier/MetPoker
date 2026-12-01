<?php

declare(strict_types=1);

namespace MetPoker\Domain\Poker\Settlement;

use MetPoker\Domain\Poker\Pot\SettlementPot;

final class PotAward implements \JsonSerializable
{
    /**
     * @param array<int|string, int> $amountsByPlayer
     * @param array<int|string, array{category: string, kickers: list<int>}> $winningRanks
     */
    public function __construct(
        public readonly SettlementPot $pot,
        public readonly array $amountsByPlayer,
        public readonly array $winningRanks,
    ) {
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            'pot' => $this->pot,
            'amountsByPlayer' => (object) $this->amountsByPlayer,
            'winningRanks' => (object) $this->winningRanks,
        ];
    }
}
