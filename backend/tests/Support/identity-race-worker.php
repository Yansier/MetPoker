<?php

declare(strict_types=1);

use MetPoker\Application\ApplicationError;
use MetPoker\Infrastructure\Persistence\SqliteStore;
use MetPoker\Tests\Support\IdentityClock;
use MetPoker\Tests\Support\IdentityFixture;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

try {
    $input = json_decode((string) fgets(STDIN), true, 16, JSON_THROW_ON_ERROR);
    $fixture = new IdentityFixture(SqliteStore::open($input['path']), new IdentityClock($input['time']));
    $actor = $input['operation'] === 'disable' ? $fixture->auth->principal($input['secret']) : null;
    $work = match ($input['operation']) {
        'register' => $fixture->identity->prepareRegistration($input['username'], $input['username'], $input['password'], $input['secret']),
        'exchange' => static fn (): array => $fixture->auth->exchangeReset($input['secret']),
        'change' => $fixture->auth->prepareChangePassword(
            $fixture->auth->principal($input['secret']) ?? throw new ApplicationError('AUTH_REQUIRED', 401),
            null,
            $input['password'],
        ),
        'disable' => static fn (): array => $fixture->identity->setAccountStatus(
            $actor ?? throw new ApplicationError('AUTH_REQUIRED', 401), $input['target'], 'disabled', 'Concurrent disable',
        ),
    };
    fwrite(STDOUT, 'ready' . PHP_EOL);
    if (trim((string) fgets(STDIN)) !== 'continue') {
        throw new RuntimeException('Missing test synchronization signal.');
    }
    $work();
    fwrite(STDOUT, 'ok' . PHP_EOL);
} catch (ApplicationError $error) {
    fwrite(STDOUT, $error->errorCode . PHP_EOL);
} catch (Throwable $error) {
    fwrite(STDOUT, 'worker_failed:' . $error::class . PHP_EOL);
    exit(1);
}
