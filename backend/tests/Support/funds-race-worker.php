<?php

declare(strict_types=1);

use MetPoker\Application\ApplicationError;
use MetPoker\Application\Funds\FundsService;
use MetPoker\Application\Persistence\Audit;
use MetPoker\Infrastructure\Persistence\SqliteStore;
use MetPoker\Infrastructure\PhaseTwo\RandomIds;
use MetPoker\Infrastructure\PhaseTwo\SystemClock;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

if (PHP_SAPI !== 'cli' || !in_array($argc, [2, 3], true) || !preg_match('/\Ametpoker-test-[a-f0-9]{32}\.sqlite\z/', basename($argv[1]))
    || ($argc === 3 && $argv[2] !== 'shared-operation')) {
    exit(2);
}

$store = SqliteStore::open($argv[1]);
$ids = new RandomIds();
$funds = new FundsService($store, $ids, new Audit($store, new SystemClock(), $ids));
$version = $argc === 3 ? $store->one("SELECT version FROM rooms WHERE id='room-one'")['version'] : null;
fwrite(STDOUT, $version === null ? "ready\n" : "ready version=$version\n");
fflush(STDOUT);
try {
    $result = $argc === 2
        ? $funds->buyIn('room-two', '1001', 1, 10_000, 'second-race', 1, 1_800_000_000)
        : $funds->topUp('room-one', '1001', 1_000, 'shared-operation', 2, 1_800_000_000);
    fwrite(STDOUT, sprintf("UNEXPECTED_TRANSFER wallet=%d escrow=%d\n", $result['wallet_balance'], $result['escrow_balance']));
    exit(3);
} catch (ApplicationError $error) {
    fwrite(STDOUT, $error->errorCode . "\n");
}
