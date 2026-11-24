<?php

declare(strict_types=1);

namespace MetPoker\Domain\Poker\Pot;

final class SettlementPot
{
    /** @param list<string> $eligiblePlayerIds @param list<ContributionLayer> $layers */
    public function __construct(
        public readonly int $amount,
        public readonly array $eligiblePlayerIds,
        public readonly array $layers,
    ) {
    }
}
