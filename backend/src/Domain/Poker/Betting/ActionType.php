<?php

declare(strict_types=1);

namespace MetPoker\Domain\Poker\Betting;

enum ActionType: string
{
    case Fold = 'fold';
    case Check = 'check';
    case Call = 'call';
    case Bet = 'bet';
    case Raise = 'raise';
    case AllIn = 'all_in';
}
