<?php

declare(strict_types=1);

namespace MetPoker\Domain\Poker\Card;

final class Card
{
    public function __construct(
        public readonly Rank $rank,
        public readonly Suit $suit,
    ) {
    }

    public static function fromString(string $value): self
    {
        $value = strtoupper(trim($value));
        if (strlen($value) !== 2) {
            throw new \InvalidArgumentException("Invalid card: {$value}");
        }

        $suit = Suit::tryFrom($value[1]);
        if ($suit === null) {
            throw new \InvalidArgumentException("Invalid card suit: {$value[1]}");
        }

        return new self(Rank::fromSymbol($value[0]), $suit);
    }

    public function code(): string
    {
        return $this->rank->symbol() . $this->suit->value;
    }

    public function __toString(): string
    {
        return $this->code();
    }
}
