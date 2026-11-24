<?php

declare(strict_types=1);

namespace MetPoker\Domain\Poker\Card;

enum Suit: string
{
    case Clubs = 'C';
    case Diamonds = 'D';
    case Hearts = 'H';
    case Spades = 'S';
}
