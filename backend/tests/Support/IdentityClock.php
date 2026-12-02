<?php

declare(strict_types=1);

namespace MetPoker\Tests\Support;

use MetPoker\Application\Persistence\Clock;

final class IdentityClock implements Clock
{
    public function __construct(public int $seconds = 1_793_628_000)
    {
    }

    public function now(): int
    {
        return $this->seconds;
    }
}
