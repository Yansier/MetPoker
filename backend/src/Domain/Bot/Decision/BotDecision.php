<?php

declare(strict_types=1);

namespace MetPoker\Domain\Bot\Decision;

use MetPoker\Domain\Bot\Context\BotDecisionContext;
use MetPoker\Domain\Poker\Betting\ActionType;

final readonly class BotDecision
{
    public function __construct(
        public string $handId,
        public string $turnId,
        public string $playerId,
        public ActionType $type,
        public ?int $targetRoundTotal = null,
        public int $sampleCount = 0,
        public ?string $intent = null,
    ) {
    }

    public static function forContext(
        BotDecisionContext $context,
        ActionType $type,
        ?int $targetRoundTotal = null,
        int $sampleCount = 0,
        ?string $intent = null,
    ): self {
        return new self($context->handId, $context->turnId, $context->playerId, $type, $targetRoundTotal, $sampleCount, $intent);
    }
}
