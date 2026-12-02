<?php

declare(strict_types=1);

namespace MetPoker\Application\Identity;

use MetPoker\Application\ApplicationError;
use MetPoker\Application\Persistence\Clock;
use MetPoker\Application\Persistence\Store;

final class RateLimiter
{
    public function __construct(
        private readonly Store $store,
        private readonly Clock $clock,
        private readonly Security $security,
    ) {
    }

    public function consume(string $scope, #[\SensitiveParameter] string $key, int $limit, int $window): void
    {
        if ($scope === '' || $limit < 1 || $window < 1) {
            throw new \InvalidArgumentException('Invalid rate limit configuration.');
        }
        $keyHash = $this->security->digest('rate-limit:' . $scope, $key);
        $retry = $this->store->write(function () use ($scope, $keyHash, $limit, $window): ?int {
            $now = $this->clock->now();
            $this->store->execute('DELETE FROM rate_limits WHERE reset_at <= ?', [$now]);
            $row = $this->store->one('SELECT attempts, reset_at FROM rate_limits WHERE scope = ? AND key_hash = ?', [$scope, $keyHash]);
            if ($row === null) {
                $this->store->execute(
                    'INSERT INTO rate_limits(scope,key_hash,attempts,reset_at) VALUES(?,?,1,?)',
                    [$scope, $keyHash, $now + $window],
                );
            } elseif ($row['attempts'] >= $limit) {
                return $row['reset_at'] - $now;
            } else {
                $this->store->execute('UPDATE rate_limits SET attempts = attempts + 1 WHERE scope = ? AND key_hash = ?', [$scope, $keyHash]);
            }
            return null;
        });
        if ($retry !== null) {
            throw new ApplicationError('RATE_LIMITED', 429, ['retry_after' => $retry]);
        }
    }
}
