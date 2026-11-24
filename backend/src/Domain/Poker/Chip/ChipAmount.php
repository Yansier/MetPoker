<?php

declare(strict_types=1);

namespace MetPoker\Domain\Poker\Chip;

use MetPoker\Domain\Poker\Exception\InvariantViolation;

final class ChipAmount
{
    public const MAXIMUM = 1_000_000_000_000;

    private function __construct()
    {
    }

    public static function assert(int $amount, string $name = 'amount'): int
    {
        if ($amount < 0 || $amount > self::MAXIMUM) {
            throw new \InvalidArgumentException("{$name} must be between 0 and " . self::MAXIMUM . '.');
        }

        return $amount;
    }

    public static function add(int $left, int $right): int
    {
        $result = $left + $right;
        if ($result < 0 || $result > self::MAXIMUM) {
            throw new InvariantViolation('Chip arithmetic exceeded the configured limit.');
        }

        return $result;
    }

    public static function multiply(int $left, int $right): int
    {
        if ($left < 0 || $right < 0 || ($left !== 0 && $right > intdiv(self::MAXIMUM, $left))) {
            throw new InvariantViolation('Chip multiplication exceeded the configured limit.');
        }

        return $left * $right;
    }
}
