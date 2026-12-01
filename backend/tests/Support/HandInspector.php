<?php

declare(strict_types=1);

namespace MetPoker\Tests\Support;

use MetPoker\Domain\Poker\Card\Card;
use MetPoker\Domain\Poker\Game\PokerHand;

final class HandInspector
{
    /** @return list<string> */
    public static function remainingCodes(PokerHand $hand): array
    {
        $property = new \ReflectionProperty($hand, 'deck');
        return $property->getValue($hand)->remainingCodes();
    }

    /** @return list<string> */
    public static function burnedCodes(PokerHand $hand): array
    {
        $property = new \ReflectionProperty($hand, 'burned');
        /** @var list<Card> $cards */
        $cards = $property->getValue($hand);
        return array_map(static fn (Card $card): string => $card->code(), $cards);
    }
}
