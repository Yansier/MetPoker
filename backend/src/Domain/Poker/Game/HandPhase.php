<?php

declare(strict_types=1);

namespace MetPoker\Domain\Poker\Game;

enum HandPhase: string
{
    case PostingBlinds = 'POSTING_BLINDS';
    case Preflop = 'PREFLOP';
    case Flop = 'FLOP';
    case Turn = 'TURN';
    case River = 'RIVER';
    case Showdown = 'SHOWDOWN';
    case Settled = 'SETTLED';
}
