<?php

declare(strict_types=1);

namespace MetPoker\Domain\Bot\Profile;

enum BotPersonality: string
{
    case TightPassive = 'tight_passive';
    case TightAggressive = 'tight_aggressive';
    case LoosePassive = 'loose_passive';
    case LooseAggressive = 'loose_aggressive';
    case Bluffer = 'bluffer';
    case Balanced = 'balanced';
}
