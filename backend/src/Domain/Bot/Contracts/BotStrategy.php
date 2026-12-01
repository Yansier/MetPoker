<?php

declare(strict_types=1);

namespace MetPoker\Domain\Bot\Contracts;

use MetPoker\Domain\Bot\Context\BotDecisionContext;
use MetPoker\Domain\Bot\Decision\BotDecision;

interface BotStrategy
{
    public function decide(BotDecisionContext $context): BotDecision;
}
