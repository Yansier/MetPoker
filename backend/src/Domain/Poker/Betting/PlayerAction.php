<?php

declare(strict_types=1);

namespace MetPoker\Domain\Poker\Betting;

final class PlayerAction
{
    public function __construct(
        public readonly string $handId,
        public readonly string $turnId,
        public readonly string $playerId,
        public readonly ActionType $type,
        public readonly ?int $targetRoundTotal = null,
    ) {
    }
}
