<?php

declare(strict_types=1);

namespace MetPoker\Domain\Bot\Evaluation;

use MetPoker\Domain\Poker\Card\Card;
use MetPoker\Domain\Poker\Card\Deck;
use MetPoker\Domain\Poker\Contracts\RandomSource;

/** Builds hypothetical deals using published cards and the bot's own hand. */
final class UnknownCardSampler
{
    /** @var list<Card> */
    private readonly array $standardCards;

    public function __construct()
    {
        $this->standardCards = Deck::standardCards();
    }

    /** @param list<Card> $known @return list<Card> */
    public function pool(array $known): array
    {
        $knownCodes = [];
        foreach ($known as $card) {
            $code = $card->code();
            if (isset($knownCodes[$code])) {
                throw new \InvalidArgumentException('Known cards must be distinct.');
            }
            $knownCodes[$code] = true;
        }
        return array_values(array_filter(
            $this->standardCards,
            static fn (Card $card): bool => !isset($knownCodes[$card->code()]),
        ));
    }

    /** @param list<Card> $pool @return list<Card> */
    public function sample(array $pool, int $count, RandomSource $random): array
    {
        if ($count < 0 || $count > count($pool)) {
            throw new \InvalidArgumentException('Invalid number of unknown cards to sample.');
        }

        $lastIndex = count($pool) - 1;
        for ($cursor = 0; $cursor < $count; ++$cursor) {
            $chosen = $random->nextInt($cursor, $lastIndex);
            if ($chosen < $cursor || $chosen > $lastIndex) {
                throw new \UnexpectedValueException('The sampling random source returned an out-of-range number.');
            }
            [$pool[$cursor], $pool[$chosen]] = [$pool[$chosen], $pool[$cursor]];
        }
        return array_slice($pool, 0, $count);
    }
}
