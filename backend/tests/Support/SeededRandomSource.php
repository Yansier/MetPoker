<?php

declare(strict_types=1);

namespace MetPoker\Tests\Support;

use MetPoker\Domain\Poker\Contracts\RandomSource;

final class SeededRandomSource implements RandomSource
{
    public function __construct(private int $state)
    {
        $this->state &= 0x7fffffff;
    }

    public function nextInt(int $minimum, int $maximum): int
    {
        if ($minimum > $maximum) {
            throw new \InvalidArgumentException('Minimum cannot exceed maximum.');
        }
        $this->state = (int) (($this->state * 1_103_515_245 + 12_345) & 0x7fffffff);
        return $minimum + ($this->state % ($maximum - $minimum + 1));
    }
}
