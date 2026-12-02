<?php

declare(strict_types=1);

namespace MetPoker\Application\Identity;

interface SecretSource
{
    public function bytes(int $length): string;
}
