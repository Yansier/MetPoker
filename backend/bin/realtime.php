<?php

declare(strict_types=1);

use MetPoker\Application\ApplicationError;
use MetPoker\Infrastructure\PhaseTwo\Services;
use MetPoker\Infrastructure\Realtime\BridgeClient;
use MetPoker\Infrastructure\Realtime\BridgeCodec;
use MetPoker\Infrastructure\Realtime\RealtimeConfig;
use MetPoker\Infrastructure\Realtime\ServerRuntime;

if (PHP_SAPI !== 'cli') {
    exit(1);
}
ini_set('display_errors', '0');
require dirname(__DIR__) . '/vendor/autoload.php';

try {
    $command = $argv[1] ?? '';
    if ($command === 'start' && count($argv) === 2) {
        ServerRuntime::run();
    } elseif (in_array($command, ['status', 'drain'], true) && count($argv) === 2) {
        $services = Services::fromEnvironment();
        $client = new BridgeClient(RealtimeConfig::bridgeAddress(), new BridgeCodec($services->bridgeKey));
        echo json_encode($client->control('authority.' . $command), JSON_THROW_ON_ERROR), PHP_EOL;
    } else {
        fwrite(STDERR, 'Usage: php bin/realtime.php start|status|drain' . PHP_EOL);
        exit(2);
    }
} catch (\Throwable $error) {
    fwrite(STDERR, ($error instanceof ApplicationError ? $error->errorCode : 'REALTIME_START_FAILED') . PHP_EOL);
    exit(1);
}
