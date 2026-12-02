<?php

declare(strict_types=1);

namespace MetPoker\Infrastructure\Random;

use MetPoker\Application\Identity\SecretSource;

final class SecureSecretSource implements SecretSource
{
    public function bytes(int $length): string
    {
        return random_bytes($length);
    }
}
