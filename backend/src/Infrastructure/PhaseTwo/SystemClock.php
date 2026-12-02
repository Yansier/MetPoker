<?php

declare(strict_types=1);

namespace MetPoker\Infrastructure\PhaseTwo;

use MetPoker\Application\Persistence\Clock;

final class SystemClock implements Clock
{
    public function now(): int
    {
        return time();
    }
}
