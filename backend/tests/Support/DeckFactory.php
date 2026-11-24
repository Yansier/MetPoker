<?php

declare(strict_types=1);

namespace MetPoker\Tests\Support;

use MetPoker\Domain\Poker\Card\Card;
use MetPoker\Domain\Poker\Card\Deck;

final class DeckFactory
{
    /** @param list<string> $top */
    public static function withTop(array $top): Deck
    {
        $topCards = array_map(Card::fromString(...), $top);
        $used = array_fill_keys($top, true);
        $rest = array_values(array_filter(
            Deck::standardCards(),
            static fn (Card $card): bool => !isset($used[$card->code()]),
        ));
        return Deck::fromTop([...$topCards, ...$rest]);
    }
}
