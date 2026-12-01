<?php

declare(strict_types=1);

namespace MetPoker\Domain\Poker\Game;

use MetPoker\Domain\Poker\Card\Card;
use MetPoker\Domain\Poker\Chip\ChipAmount;
use MetPoker\Domain\Poker\Exception\InvariantViolation;

final class PlayerState
{
    public int $stack;
    public int $roundCommitted = 0;
    public int $grossCommitted = 0;
    public int $uncalledReturned = 0;
    public int $potAwarded = 0;
    public bool $folded = false;
    public bool $allIn = false;
    public bool $acted = false;
    public int $lastFacedBet = 0;
    public int $lastActionFullRaiseSize = 0;
    public bool $revealed = false;
    private bool $settled = false;

    /** @var list<Card> */
    private array $holeCards = [];

    public function __construct(
        public readonly string $playerId,
        public readonly int $seatNumber,
        public readonly int $openingStack,
    ) {
        $this->stack = ChipAmount::assert($openingStack, 'opening stack');
    }

    public function receive(Card $card): void
    {
        if (count($this->holeCards) >= 2) {
            throw new \LogicException('A player cannot receive more than two hole cards.');
        }
        $this->holeCards[] = $card;
    }

    /** @return list<Card> */
    public function holeCards(): array
    {
        return $this->holeCards;
    }

    public function commit(int $amount): void
    {
        ChipAmount::assert($amount);
        if ($amount > $this->stack) {
            throw new \InvalidArgumentException('A player cannot commit more chips than remain in the stack.');
        }
        $this->stack -= $amount;
        $this->roundCommitted = ChipAmount::add($this->roundCommitted, $amount);
        $this->grossCommitted = ChipAmount::add($this->grossCommitted, $amount);
        $this->allIn = $this->stack === 0;
    }

    public function returnUncalled(int $amount): void
    {
        if ($amount < 0 || $amount > $this->roundCommitted || $amount > $this->netCommitted()) {
            throw new \InvalidArgumentException('Invalid uncalled return.');
        }
        $this->roundCommitted -= $amount;
        $this->stack = ChipAmount::add($this->stack, $amount);
        $this->uncalledReturned = ChipAmount::add($this->uncalledReturned, $amount);
        $this->allIn = $this->stack === 0;
    }

    public function isSettled(): bool
    {
        return $this->settled;
    }

    /** Applies the validated award for this hand once, including a zero award. */
    public function applySettlement(int $amount, bool $revealed): void
    {
        if ($this->settled) {
            throw new InvariantViolation('Player state has already been settled.');
        }
        $finalStack = ChipAmount::add($this->stack, ChipAmount::assert($amount, 'award'));
        $this->stack = $finalStack;
        $this->potAwarded = $amount;
        $this->revealed = $revealed;
        if ($amount > 0) {
            $this->allIn = false;
        }
        $this->settled = true;
    }

    public function netCommitted(): int
    {
        return $this->grossCommitted - $this->uncalledReturned;
    }

    public function netGameProfit(): int
    {
        return $this->potAwarded - $this->netCommitted();
    }
}
