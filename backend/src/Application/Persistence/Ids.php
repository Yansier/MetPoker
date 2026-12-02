<?php

declare(strict_types=1);

namespace MetPoker\Application\Persistence;

interface Ids
{
    public function newId(string $prefix): string;
}
