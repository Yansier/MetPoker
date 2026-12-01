<?php

declare(strict_types=1);

namespace MetPoker\Domain\Poker\Settlement;

use MetPoker\Domain\Poker\Game\EndReason;

final class SettlementResult implements \JsonSerializable
{
    /**
     * @param list<string> $board
     * @param list<PotAward> $potAwards
     * @param array<int|string, PlayerSettlement> $players
     * @param array<int|string, list<string>> $revealedHoleCards
     * @param array<int|string, int> $uncalledReturns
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

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            ...get_object_vars($this),
            'players' => (object) $this->players,
            'revealedHoleCards' => (object) $this->revealedHoleCards,
            'uncalledReturns' => (object) $this->uncalledReturns,
        ];
    }
}
