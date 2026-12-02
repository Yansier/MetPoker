<?php

declare(strict_types=1);

use MetPoker\Application\ApplicationError;
use MetPoker\Application\Funds\FundsService;
use MetPoker\Application\Identity\IdentityRows;
use MetPoker\Application\Identity\Principal;
use MetPoker\Application\Persistence\Audit;
use MetPoker\Application\Realtime\RoomService;
use MetPoker\Infrastructure\Persistence\SqliteStore;
use MetPoker\Infrastructure\PhaseTwo\RandomIds;
use MetPoker\Tests\Support\IdentityClock;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

if (PHP_SAPI !== 'cli' || $argc !== 4 || preg_match('/\Ametpoker-test-[a-f0-9]{32}\.sqlite\z/', basename($argv[1])) !== 1) {
    exit(2);
}

[, $path, $roomId, $sessionId] = $argv;
$store = SqliteStore::open($path);
$clock = new IdentityClock();
$ids = new RandomIds();
$room = new RoomService($store, new FundsService($store, $ids, new Audit($store, $clock, $ids)), $clock, $ids);
$session = IdentityRows::liveSession($store, 'id', $sessionId, $clock->now());
if ($session === null || $room->seats($roomId) !== []) {
    exit(2);
}
$actor = new Principal('authenticated', $sessionId, 'account:' . $session['account_id'], $session['account_id'],
    $session['player_id'], $session['role'], $session['csrf_hash'], $session['reauthenticated_at'], $session['expires_at']);
fwrite(STDOUT, "ready\n");
fflush(STDOUT);
try {
    $room->command($actor, 'room.seat', $roomId, ['seat_no' => 1, 'amount' => 5_000], 'parallel-practice');
    fwrite(STDOUT, "UNEXPECTED_SEAT\n");
    exit(3);
} catch (ApplicationError $error) {
    fwrite(STDOUT, $error->errorCode . "\n");
} finally {
    $store->close();
}
