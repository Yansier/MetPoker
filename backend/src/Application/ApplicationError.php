<?php

declare(strict_types=1);

namespace MetPoker\Application;

final class ApplicationError extends \RuntimeException
{
    /** @param array<string, mixed> $details Only client-safe details. */
    public function __construct(public readonly string $errorCode, public readonly int $status = 400, public readonly array $details = [])
    {
        parent::__construct($errorCode);
    }
}
