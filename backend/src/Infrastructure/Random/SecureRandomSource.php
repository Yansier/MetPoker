<?php

declare(strict_types=1);

namespace MetPoker\Infrastructure\Random;

use MetPoker\Domain\Poker\Contracts\RandomSource;

final class SecureRandomSource implements RandomSource
{
    public function nextInt(int $minimum, int $maximum): int
    {
        return random_int($minimum, $maximum);
    }
}
