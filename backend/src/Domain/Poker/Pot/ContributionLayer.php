<?php

declare(strict_types=1);

namespace MetPoker\Domain\Poker\Pot;

final class ContributionLayer
{
    /**
     * @param list<string> $contributors
     * @param list<string> $eligiblePlayerIds
     */
    public function __construct(
        public readonly int $lowerBound,
        public readonly int $upperBound,
        public readonly int $amount,
        public readonly array $contributors,
        public readonly array $eligiblePlayerIds,
    ) {
    }
}
