<?php

declare(strict_types=1);

namespace MetPoker\Application\Bot;

use MetPoker\Domain\Bot\Decision\BotDecision;

final readonly class BotDecisionOutcome
{
    public function __construct(
        public BotDecision $decision,
        public ?BotFallbackReason $fallbackReason = null,
    ) {
    }
}
