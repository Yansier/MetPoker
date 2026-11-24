<?php

declare(strict_types=1);

namespace MetPoker\Domain\Poker\Betting;

enum AllInCategory: string
{
    case ShortCall = 'short_call';
    case FullCall = 'full_call';
    case ShortOpeningBet = 'short_opening_bet';
    case FullOpeningBet = 'full_opening_bet';
    case ShortRaise = 'short_raise';
    case FullRaise = 'full_raise';
}
