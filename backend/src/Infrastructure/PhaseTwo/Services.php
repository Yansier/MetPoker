<?php

declare(strict_types=1);

namespace MetPoker\Infrastructure\PhaseTwo;

use MetPoker\Application\Admin\AdminReadService;
use MetPoker\Application\Admin\BotAdminService;
use MetPoker\Application\Admin\SettingsService;
use MetPoker\Application\Funds\FundsService;
use MetPoker\Application\Funds\HandSettlementService;
use MetPoker\Application\Funds\HistoryService;
use MetPoker\Application\Funds\HoleCardsCipher;
use MetPoker\Application\Identity\AuthService;
use MetPoker\Application\Identity\IdentityService;
use MetPoker\Application\Identity\RateLimiter;
use MetPoker\Application\Identity\Security;
use MetPoker\Application\Persistence\Audit;
use MetPoker\Application\Persistence\Clock;
use MetPoker\Application\Persistence\Ids;
use MetPoker\Infrastructure\Persistence\MigrationRunner;
use MetPoker\Infrastructure\Persistence\SqliteStore;
use MetPoker\Infrastructure\Random\SecureSecretSource;

final class Services
{
    public readonly Audit $audit;
    public readonly MigrationRunner $migrations;
    public readonly Security $security;
    public readonly RateLimiter $rateLimiter;
    public readonly IdentityService $identity;
    public readonly AuthService $auth;
    public readonly FundsService $funds;
    public readonly HistoryService $history;
    public readonly HandSettlementService $settlement;
    public readonly SettingsService $settings;
    public readonly BotAdminService $bots;
    public readonly AdminReadService $adminRead;
    public readonly BackupService $backups;
    public readonly string $requestKey;
    public readonly string $bridgeKey;

    public function __construct(
        public readonly SqliteStore $store,
        string $masterKey,
        public readonly Clock $clock = new SystemClock(),
        public readonly Ids $ids = new RandomIds(),
        string $keyId = 'v1',
    ) {
        if (strlen($masterKey) !== 32 || preg_match('/^[a-zA-Z0-9_-]{1,32}$/D', $keyId) !== 1) {
            throw new \InvalidArgumentException('Invalid application key configuration.');
        }
        $this->audit = new Audit($store, $clock, $ids);
        $this->migrations = new MigrationRunner($store, self::migrationDirectory(), $clock);
        $this->requestKey = self::derive($masterKey, 'request-fingerprint');
        $this->bridgeKey = self::derive($masterKey, 'realtime-bridge');
        $this->security = new Security(self::derive($masterKey, 'identity'), new SecureSecretSource());
        $this->rateLimiter = new RateLimiter($store, $clock, $this->security);
        $this->funds = new FundsService($store, $ids, $this->audit);
        $cipher = new HoleCardsCipher($keyId, self::derive($masterKey, 'private-history'));
        $this->history = new HistoryService($store, $cipher);
        $this->settlement = new HandSettlementService($store, $this->funds, $cipher, $this->audit, $ids);
        $this->identity = new IdentityService($store, $this->funds, $this->audit, $clock, $ids, $this->security);
        $this->auth = new AuthService($store, $clock, $ids, $this->security, $this->audit);
        $this->settings = new SettingsService($store, $this->audit, $clock);
        $this->bots = new BotAdminService($store, $this->funds, $this->audit, $clock, $ids);
        $this->adminRead = new AdminReadService($store);
        $this->backups = new BackupService(
            self::migrationDirectory(), $clock, $ids, $keyId, self::derive($masterKey, 'backup'),
        );
    }

    public static function fromEnvironment(bool $createDatabase = false, bool $realtime = false): self
    {
        $path = RuntimePaths::outsidePublic(self::requiredEnv('METPOKER_DB'));
        $keyFile = RuntimePaths::outsidePublic(self::requiredEnv('METPOKER_KEY_FILE'));
        $masterKey = self::readKey($keyFile);
        try {
            return new self(SqliteStore::open($path, $createDatabase, $realtime), $masterKey, keyId: getenv('METPOKER_KEY_ID') ?: 'v1');
        } finally {
            sodium_memzero($masterKey);
        }
    }

    public static function backupFromEnvironment(): BackupService
    {
        $keyFile = RuntimePaths::outsidePublic(self::requiredEnv('METPOKER_KEY_FILE'));
        $masterKey = self::readKey($keyFile);
        try {
            return new BackupService(
                self::migrationDirectory(), new SystemClock(), new RandomIds(),
                getenv('METPOKER_KEY_ID') ?: 'v1', self::derive($masterKey, 'backup'),
            );
        } finally {
            sodium_memzero($masterKey);
        }
    }

    public static function migrationDirectory(): string
    {
        return dirname(__DIR__, 4) . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations';
    }

    public static function requiredEnv(string $name): string
    {
        $value = getenv($name);
        if ($value === false || $value === '') {
            throw new \RuntimeException('Required runtime configuration is missing.');
        }
        return $value;
    }

    private static function readKey(string $path): string
    {
        if (!is_file($path) || (DIRECTORY_SEPARATOR !== '\\' && ((fileperms($path) ?: 0777) & 0077) !== 0)) {
            throw new \RuntimeException('The application key file is unavailable or has unsafe permissions.');
        }
        $encoded = file_get_contents($path, length: 80);
        if ($encoded === false || filesize($path) > 80 || preg_match('/^[0-9a-f]{64}$/Di', trim($encoded)) !== 1) {
            throw new \RuntimeException('The application key must be 32 bytes encoded as hexadecimal.');
        }
        return hex2bin(trim($encoded));
    }

    private static function derive(string $master, string $purpose): string
    {
        return hash_hkdf('sha256', $master, 32, 'metpoker:phase2a:' . $purpose);
    }
}
