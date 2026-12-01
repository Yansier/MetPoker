<?php

declare(strict_types=1);

namespace MetPoker\Application\Bot;

enum BotFallbackReason: string
{
    case StrategyException = 'strategy_exception';
    case InvalidDecision = 'invalid_decision';
}
