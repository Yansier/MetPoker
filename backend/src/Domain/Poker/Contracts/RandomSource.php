<?php

declare(strict_types=1);

namespace MetPoker\Domain\Poker\Contracts;

interface RandomSource
{
    public function nextInt(int $minimum, int $maximum): int;
}
