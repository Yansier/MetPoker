<?php

declare(strict_types=1);

namespace MetPoker\Infrastructure\PhaseTwo;

use MetPoker\Application\Persistence\Ids;

final class RandomIds implements Ids
{
    public function newId(string $prefix): string
    {
        return $prefix . '_' . bin2hex(random_bytes(16));
    }
}
