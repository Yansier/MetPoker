<?php

declare(strict_types=1);

namespace MetPoker\Tests\Unit;

use MetPoker\Domain\Poker\Card\Card;
use MetPoker\Domain\Poker\Card\Deck;
use MetPoker\Tests\Support\SeededRandomSource;
use PHPUnit\Framework\TestCase;

final class CardDeckTest extends TestCase
{
    public function testCardParsingAndCanonicalCode(): void
    {
        self::assertSame('AS', Card::fromString('as')->code());
        self::assertSame('TD', Card::fromString('td')->code());
        $this->expectException(\InvalidArgumentException::class);
        Card::fromString('10S');
    }

    public function testShuffledDeckHasExactlyFiftyTwoUniqueCardsAndIsReproducible(): void
    {
        $first = Deck::shuffled(new SeededRandomSource(42));
        $second = Deck::shuffled(new SeededRandomSource(42));
        $codes = [];
        while ($first->remaining() > 0) {
            $codes[] = $first->draw()->code();
        }
        self::assertCount(52, $codes);
        self::assertCount(52, array_unique($codes));
        self::assertSame($codes[0], $second->draw()->code());
        self::assertSame($codes[1], $second->draw()->code());
    }

    public function testDeckRejectsDuplicateCardsAndThrowsWhenExhausted(): void
    {
        $cards = Deck::standardCards();
        $cards[51] = $cards[0];
        try {
            Deck::fromTop($cards);
            self::fail('Duplicate deck should be rejected.');
        } catch (\InvalidArgumentException) {
            self::assertTrue(true);
        }

        $deck = Deck::fromTop(Deck::standardCards());
        for ($index = 0; $index < 52; ++$index) {
            $deck->draw();
        }
        $this->expectException(\RuntimeException::class);
        $deck->draw();
    }
}
