<?php

declare(strict_types=1);

namespace MetPoker\Domain\Poker\Betting;

final class LegalActions
{
    /** @param list<ActionType> $types */
    public function __construct(
        public readonly array $types,
        public readonly int $callAmount,
        public readonly int $actualCallAmount,
        public readonly ?int $minimumBetTarget,
        public readonly ?int $minimumRaiseTarget,
        public readonly int $maximumTarget,
        public readonly bool $raiseReopened,
        public readonly bool $hasRespondingOpponent,
        public readonly ?AllInCategory $allInCategory,
    ) {
    }

    public function allows(ActionType $type): bool
    {
        return in_array($type, $this->types, true);
    }
}
