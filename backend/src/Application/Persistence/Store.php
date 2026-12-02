<?php

declare(strict_types=1);

namespace MetPoker\Application\Persistence;

interface Store
{
    /** @return array<string, mixed>|null */
    public function one(string $sql, array $params = []): ?array;

    /** @return list<array<string, mixed>> */
    public function all(string $sql, array $params = []): array;

    public function execute(string $sql, array $params = []): int;

    /**
     * Reuses an open write transaction through a savepoint or starts an immediate transaction.
     * Callbacks must keep their side effects within the database.
     */
    public function write(callable $work): mixed;
}
