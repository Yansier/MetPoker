<?php

declare(strict_types=1);

namespace MetPoker\Application\Persistence;

interface Clock
{
    public function now(): int;
}
