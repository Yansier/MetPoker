<?php

declare(strict_types=1);

use MetPoker\Application\ApplicationError;
use MetPoker\Application\Persistence\RequestDedup;
use MetPoker\Http\Api;
use MetPoker\Http\Endpoints;
use MetPoker\Http\Request;
use MetPoker\Infrastructure\PhaseTwo\Services;
use MetPoker\Infrastructure\Realtime\BridgeClient;
use MetPoker\Infrastructure\Realtime\BridgeCodec;
use MetPoker\Infrastructure\Realtime\RealtimeConfig;

ini_set('display_errors', '0');
require dirname(__DIR__) . '/vendor/autoload.php';

$request = null;
$requestId = bin2hex(random_bytes(16));
try {
    $request = Request::fromGlobals();
    $requestId = $request->requestId($request->method !== 'GET');
    $services = Services::fromEnvironment();
    $services->migrations->verify();
    $environment = getenv('METPOKER_ENV') ?: 'production';
    $loopback = getenv('METPOKER_TEST_LOOPBACK') === '1' && in_array($environment, ['testing', 'development'], true);
    $api = new Api(
        new Endpoints($services->auth, $services->identity, $services->funds, $services->history,
            $services->settings, $services->bots, $services->audit, $services->clock, $services->adminRead),
        $services->auth,
        $services->rateLimiter,
        new RequestDedup($services->store, $services->clock, $services->requestKey),
        $services->audit,
        getenv('METPOKER_ORIGIN') ?: '',
        $loopback,
        new BridgeClient(RealtimeConfig::bridgeAddress(), new BridgeCodec($services->bridgeKey)),
    );
    $response = $api->handle($request);
} catch (ApplicationError $error) {
    $response = Api::failure($error, $requestId);
} catch (Throwable) {
    $response = Api::failure(new ApplicationError('SERVICE_RECOVERING', 503), $requestId);
}
$response->emit($response->payload['meta']['request_id'], $request?->https ?? false);
