<?php

declare(strict_types=1);

use MetPoker\Application\ApplicationError;
use MetPoker\Application\Funds\FundsService;
use MetPoker\Application\Persistence\Audit;
use MetPoker\Infrastructure\Persistence\SqliteStore;
use MetPoker\Infrastructure\PhaseTwo\RandomIds;
use MetPoker\Infrastructure\PhaseTwo\SystemClock;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

if (PHP_SAPI !== 'cli' || $argc !== 2 || !preg_match('/\Ametpoker-test-[a-f0-9]{32}\.sqlite\z/', basename($argv[1]))) {
    exit(2);
}

$store = SqliteStore::open($argv[1]);
$ids = new RandomIds();
$funds = new FundsService($store, $ids, new Audit($store, new SystemClock(), $ids));
fwrite(STDOUT, "ready\n");
fflush(STDOUT);
try {
    $funds->buyIn('room-two', '1001', 1, 10_000, 'second-race', 1, 1_800_000_000);
    fwrite(STDOUT, "UNEXPECTED_BUY_IN\n");
    exit(3);
} catch (ApplicationError $error) {
    fwrite(STDOUT, $error->errorCode . "\n");
}
