<?php

declare(strict_types=1);

namespace MetPoker\Domain\Poker\Card;

use MetPoker\Domain\Poker\Contracts\RandomSource;
use MetPoker\Domain\Poker\Exception\PokerException;

final class Deck
{
    /** @var list<Card> */
    private array $cards;
    private int $position = 0;

    /** @param list<Card> $cards */
    private function __construct(array $cards)
    {
        if (count($cards) !== 52) {
            throw new \InvalidArgumentException('A deck must contain exactly 52 cards.');
        }

        $codes = array_map(static fn (Card $card): string => $card->code(), $cards);
        if (count(array_unique($codes)) !== 52) {
            throw new \InvalidArgumentException('A deck cannot contain duplicate cards.');
        }

        $this->cards = array_values($cards);
    }

    public static function shuffled(RandomSource $random): self
    {
        $cards = self::standardCards();
        for ($index = count($cards) - 1; $index > 0; --$index) {
            $swap = $random->nextInt(0, $index);
            [$cards[$index], $cards[$swap]] = [$cards[$swap], $cards[$index]];
        }

        return new self($cards);
    }

    /**
     * Creates an explicitly ordered deck whose first element is dealt first.
     * This is intended for deterministic domain tests and must not be wired to production input.
     *
     * @param list<Card|string> $cards
     */
    public static function fromTop(array $cards): self
    {
        return new self(array_map(
            static fn (Card|string $card): Card => is_string($card) ? Card::fromString($card) : $card,
            $cards,
        ));
    }

    /** @return list<Card> */
    public static function standardCards(): array
    {
        $cards = [];
        foreach (Suit::cases() as $suit) {
            foreach (Rank::cases() as $rank) {
                $cards[] = new Card($rank, $suit);
            }
        }

        return $cards;
    }

    public function draw(): Card
    {
        if ($this->remaining() === 0) {
            throw new PokerException('The deck is exhausted.');
        }

        return $this->cards[$this->position++];
    }

    public function burn(): Card
    {
        return $this->draw();
    }

    public function remaining(): int
    {
        return count($this->cards) - $this->position;
    }

    /** @return list<string> */
    public function remainingCodes(): array
    {
        return array_map(
            static fn (Card $card): string => $card->code(),
            array_slice($this->cards, $this->position),
        );
    }
}
