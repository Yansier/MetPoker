<?php

declare(strict_types=1);

namespace MetPoker\Tests\Support;

use MetPoker\Application\Funds\FundsService;
use MetPoker\Application\Identity\AuthService;
use MetPoker\Application\Identity\IdentityService;
use MetPoker\Application\Identity\RateLimiter;
use MetPoker\Application\Identity\Security;
use MetPoker\Application\Persistence\Audit;
use MetPoker\Application\Persistence\Clock;
use MetPoker\Infrastructure\Persistence\SqliteStore;
use MetPoker\Infrastructure\PhaseTwo\RandomIds;
use MetPoker\Infrastructure\Random\SecureSecretSource;

final class IdentityFixture
{
    public readonly AuthService $auth;
    public readonly IdentityService $identity;
    public readonly RateLimiter $rateLimiter;

    public function __construct(SqliteStore $store, Clock $clock)
    {
        $ids = new RandomIds();
        $audit = new Audit($store, $clock, $ids);
        // Test-only signing key. The application always receives its key through configuration.
        $security = new Security(hash('sha256', 'identity integration fixture', true), new SecureSecretSource());
        $this->auth = new AuthService($store, $clock, $ids, $security, $audit);
        $this->identity = new IdentityService($store, new FundsService($store, $ids, $audit), $audit, $clock, $ids, $security);
        $this->rateLimiter = new RateLimiter($store, $clock, $security);
    }
}
