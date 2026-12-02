<?php

declare(strict_types=1);

use MetPoker\Application\ApplicationError;
use MetPoker\Infrastructure\Persistence\MigrationRunner;
use MetPoker\Infrastructure\Persistence\SqliteStore;
use MetPoker\Infrastructure\PhaseTwo\RuntimePaths;
use MetPoker\Infrastructure\PhaseTwo\Services;
use MetPoker\Infrastructure\PhaseTwo\SystemClock;
use MetPoker\Infrastructure\Realtime\AuthorityLock;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}
require dirname(__DIR__) . '/vendor/autoload.php';
ini_set('display_errors', '0');

function readInput(int $limit): string
{
    $line = stream_get_contents(STDIN, $limit + 1);
    if ($line === false || strlen($line) > $limit) {
        throw new ApplicationError('INVALID_STDIN');
    }
    return $line;
}

function initializeKey(): array
{
    $path = RuntimePaths::outsidePublic(Services::requiredEnv('METPOKER_KEY_FILE'));
    SqliteStore::createExclusiveFile($path);
    if (file_put_contents($path, bin2hex(random_bytes(32)) . PHP_EOL, LOCK_EX) === false) {
        throw new RuntimeException('Could not write the application key file.');
    }
    return ['created' => true];
}

function testRollback(): array
{
    $database = SqliteStore::temporary(sys_get_temp_dir());
    $path = $database->path;
    try {
        $runner = new MigrationRunner($database, Services::migrationDirectory(), new SystemClock());
        $runner->migrate();
        $runner->verify();
        return $runner->rollbackForTests();
    } finally {
        unset($runner, $database);
        foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
            if (is_file($path . $suffix)) {
                unlink($path . $suffix);
            }
        }
    }
}

$commands = [
    'key:create' => 0, 'db:status' => 0, 'db:migrate' => 0, 'db:verify' => 0, 'db:test-rollback' => 0,
    'admin:create' => 2, 'admin:recover' => 2, 'bots:init' => 0, 'ledger:verify' => 0,
    'hand:void' => 2, 'backup:create' => 1, 'backup:restore' => 2,
];
$command = $argv[1] ?? '';
$args = array_slice($argv, 2);
if (!isset($commands[$command]) || count($args) !== $commands[$command]) {
    fwrite(STDERR, "Commands: key:create, db:status, db:migrate, db:verify, db:test-rollback,\n"
        . "  admin:create <username> <nickname> [password via stdin], admin:recover <username> <reason>,\n"
        . "  bots:init [private JSON via stdin], ledger:verify, hand:void <room> <hand>,\n"
        . "  backup:create <encrypted-file>, backup:restore <encrypted-file> <new-db>\n");
    exit(2);
}

try {
    $result = match ($command) {
        'key:create' => initializeKey(),
        'db:test-rollback' => testRollback(),
        'backup:restore' => Services::backupFromEnvironment()->restore($args[0], $args[1]),
        default => runDatabaseCommand($command, $args),
    };
    fwrite(STDOUT, json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . PHP_EOL);
} catch (ApplicationError $error) {
    fwrite(STDERR, $error->errorCode . PHP_EOL);
    exit(1);
} catch (Throwable $error) {
    fwrite(STDERR, ($error instanceof RuntimeException && !$error instanceof PDOException
        && $error::class === RuntimeException::class ? $error->getMessage() : 'COMMAND_FAILED') . PHP_EOL);
    exit(1);
}

function runDatabaseCommand(string $command, array $args): array
{
    $authorityLock = in_array($command, ['db:migrate', 'hand:void'], true)
        ? AuthorityLock::acquire(Services::requiredEnv('METPOKER_DB')) : null;
    $services = Services::fromEnvironment($command === 'db:migrate');
    if ($command === 'db:status') {
        return $services->migrations->status();
    }
    if ($command === 'db:migrate') {
        return $services->migrations->migrate();
    }
    $services->migrations->verify();
    return match ($command) {
        'db:verify' => $services->migrations->status(),
        'admin:create' => $services->identity->bootstrapAdmin($args[0], $args[1], rtrim(readInput(80), "\r\n")),
        'admin:recover' => $services->identity->recoverAccount($args[0], $args[1]),
        'bots:init' => $services->bots->initializeTemplates(json_decode(readInput(32_768), true, 16, JSON_THROW_ON_ERROR)),
        'ledger:verify' => $services->funds->verifyAccounting(),
        'hand:void' => $services->settlement->voidHand($args[0], $args[1], $services->clock->now()),
        'backup:create' => $services->backups->create($services->store, $args[0]),
        default => throw new LogicException('Unknown database command.'),
    };
}
