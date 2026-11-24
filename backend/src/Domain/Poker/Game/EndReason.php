<?php

declare(strict_types=1);

namespace MetPoker\Domain\Poker\Game;

enum EndReason: string
{
    case Uncontested = 'uncontested';
    case Showdown = 'showdown';
}
