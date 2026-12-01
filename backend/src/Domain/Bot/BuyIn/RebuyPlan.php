<?php

declare(strict_types=1);

namespace MetPoker\Domain\Bot\BuyIn;

use MetPoker\Domain\Poker\Chip\ChipAmount;

final readonly class RebuyPlan
{
    private function __construct(public RebuyOutcome $outcome, public int $chips = 0)
    {
    }

    /** The caller supplies balances between hands and owns future wallet transactions. */
    public static function ordinary(
        int $tableStack,
        int $walletBalance,
        int $minimumBuyIn,
        int $defaultBuyIn,
        int $maximumBuyIn,
    ): self {
        ChipAmount::assert($tableStack);
        ChipAmount::assert($walletBalance);
        ChipAmount::assert($maximumBuyIn);
        if ($minimumBuyIn <= 0 || $minimumBuyIn > $defaultBuyIn || $defaultBuyIn > $maximumBuyIn) {
            throw new \InvalidArgumentException('Buy-in limits must satisfy 0 < minimum <= default <= maximum.');
        }
        if ($tableStack > 0) {
            return new self(RebuyOutcome::KeepStack);
        }
        if ($walletBalance < $minimumBuyIn) {
            return new self(RebuyOutcome::Leave);
        }
        return new self(RebuyOutcome::WalletBuyIn, min($walletBalance, $defaultBuyIn));
    }

    /** The practice planner has no wallet-balance input. */
    public static function practice(int $tableStack, int $refill): self
    {
        ChipAmount::assert($tableStack);
        if (ChipAmount::assert($refill) === 0) {
            throw new \InvalidArgumentException('The temporary refill must be positive.');
        }
        return $tableStack > 0 ? new self(RebuyOutcome::KeepStack) : new self(RebuyOutcome::TemporaryRefill, $refill);
    }
}
