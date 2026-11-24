<?php

declare(strict_types=1);

namespace MetPoker\Domain\Poker\HandEvaluation;

use MetPoker\Domain\Poker\Card\Card;

final class HandRank
{
    /**
     * @param list<int> $tieBreak
     * @param list<Card> $bestFive
     */
    public function __construct(
        public readonly HandCategory $category,
        public readonly array $tieBreak,
        public readonly array $bestFive,
    ) {
        if (count($bestFive) !== 5) {
            throw new \InvalidArgumentException('A hand rank requires five cards.');
        }
    }

    public function compareTo(self $other): int
    {
        $category = $this->category->value <=> $other->category->value;
        if ($category !== 0) {
            return $category;
        }

        $length = max(count($this->tieBreak), count($other->tieBreak));
        for ($index = 0; $index < $length; ++$index) {
            $comparison = ($this->tieBreak[$index] ?? 0) <=> ($other->tieBreak[$index] ?? 0);
            if ($comparison !== 0) {
                return $comparison;
            }
        }

        return 0;
    }

    /** @return list<int> */
    public function sortKey(): array
    {
        return [$this->category->value, ...$this->tieBreak];
    }

    public function isRoyalFlush(): bool
    {
        return $this->category === HandCategory::StraightFlush && $this->tieBreak === [14];
    }

    /** @return list<string> */
    public function cardCodes(): array
    {
        return array_map(static fn (Card $card): string => $card->code(), $this->bestFive);
    }
}
