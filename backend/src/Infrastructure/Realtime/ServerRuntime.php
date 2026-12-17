<?php

declare(strict_types=1);

namespace MetPoker\Infrastructure\Realtime;

use MetPoker\Application\ApplicationError;
use MetPoker\Application\Realtime\GameService;
use MetPoker\Application\Realtime\RealtimeIdentity;
use MetPoker\Application\Realtime\Recovery;
use MetPoker\Application\Realtime\RoomAuthority;
use MetPoker\Application\Realtime\RoomService;
use MetPoker\Application\Realtime\Tickets;
use MetPoker\Infrastructure\PhaseTwo\RuntimePaths;
use MetPoker\Infrastructure\PhaseTwo\Services;
use MetPoker\Infrastructure\Random\SecureRandomSource;
use Workerman\Timer;
use Workerman\Worker;

final class ServerRuntime
{
    /** The optional observers are supplied by a separate test entry point. */
    public static function run(?\Closure $observer = null, ?\Closure $returned = null, ?\Closure $pulse = null,
        ?\Closure $testFailure = null): void
    {
        $config = new RealtimeConfig();
        $database = RuntimePaths::outsidePublic(Services::requiredEnv('METPOKER_DB'));
        $runtimePath = realpath($database) ?: $database;
        Worker::$pidFile = $runtimePath . '.realtime.pid';
        $log = getenv('METPOKER_REALTIME_LOG');
        Worker::$logFile = $log === false || $log === '' ? $runtimePath . '.realtime.log' : RuntimePaths::outsidePublic($log);
        $worker = new Worker();
        $worker->name = 'metpoker-authority';
        $worker->count = 1;
        $worker->reloadable = false;
        $worker->onWorkerStart = static function () use ($config, $database, $observer, $returned, $pulse, $testFailure): void {
            try {
                $lock = AuthorityLock::acquire($database);
                $services = Services::fromEnvironment(realtime: true);
                $services->migrations->verify();
                $identity = new RealtimeIdentity($services->store, $services->clock);
                $rooms = new RoomService($services->store, $services->funds, $services->clock, $services->ids, $services->bots);
                $now = static fn (): int => intdiv(hrtime(true), 1_000_000);
                $game = new GameService($services->store, $rooms, $services->settlement, $services->bots, $services->clock, $services->ids,
                    new SecureRandomSource(), new SecureRandomSource(), new SecureRandomSource(), new SecureRandomSource(), $now);
                $tickets = new Tickets($services->store, $services->clock, $services->security, $identity, $rooms);
                $authority = new RoomAuthority($services->store, $services->clock, $identity, $rooms, $game, $services->requestKey,
                    $tickets->prepare(...), $now, $observer);
                $recovery = new Recovery($services->store, $services->settlement, $services->funds, $services->clock, $services->audit, $returned);
                self::completeRecovery($recovery, function () use ($lock, $config, $services, $identity, $authority, $tickets, $now, $pulse, $testFailure): void {
                    $socket = new WebSocketServer($config, $authority, $identity, $tickets, $services->clock, $services->ids, $pulse !== null, $testFailure);
                    $bridge = new BridgeServer(new BridgeCodec($services->bridgeKey), $services->auth, $authority);
                    $socket->listen();
                    $bridge->listen(RealtimeConfig::bridgeAddress());
                    self::tick($authority, $socket, $bridge, $tickets, $lock, $now, $pulse, $testFailure);
                }, $now() + 15_000, $now);
            } catch (\Throwable $error) {
                self::startupFailure($error);
            }
        };
        Worker::runAll();
    }

    private static function completeRecovery(Recovery $recovery, \Closure $listen, int $until, \Closure $now): void
    {
        try {
            $report = $recovery->run();
            if ($report['quarantined'] !== []) {
                fwrite(STDERR, 'AUTHORITY_RECOVERY_QUARANTINED_ROOMS ' . count($report['quarantined']) . PHP_EOL);
            }
            $listen();
        } catch (ApplicationError $error) {
            if ($error->errorCode !== 'DATABASE_BUSY' || $now() >= $until) {
                self::startupFailure($error);
                return;
            }
            Timer::delay(0.05, fn () => self::completeRecovery($recovery, $listen, $until, $now));
        } catch (\Throwable $error) {
            self::startupFailure($error);
        }
    }

    private static function tick(RoomAuthority $authority, WebSocketServer $socket, BridgeServer $bridge, Tickets $tickets,
        AuthorityLock $lock, \Closure $now, ?\Closure $pulse, ?\Closure $testFailure): void
    {
        $last = $now();
        $pruneAt = $last + 60_000;
        Timer::add(0.025, static function () use ($authority, $socket, $bridge, $tickets, $lock, $now, $pulse, $testFailure, &$last, &$pruneAt): void {
            // Capturing the lock keeps this authority's lifetime equal to the event loop's lifetime.
            $time = $now();
            if ($pulse !== null) {
                $pulse(max(0, $time - $last - 25), $authority->metrics(), $socket->metrics());
            }
            $last = $time;
            try {
                $authority->tick();
                $socket->poll();
                if ($time >= $pruneAt) {
                    $pruneAt = $time + 60_000;
                    $tickets->prune();
                }
                if ($bridge->isDraining() && $authority->drainComplete()) {
                    self::stop(0);
                }
            } catch (ApplicationError $error) {
                if ($error->errorCode !== 'DATABASE_BUSY') {
                    $testFailure?->__invoke($error);
                    fwrite(STDERR, 'REALTIME_TICK_FAILED' . PHP_EOL);
                }
            } catch (\Throwable $error) {
                $testFailure?->__invoke($error);
                fwrite(STDERR, 'REALTIME_TICK_FAILED' . PHP_EOL);
            }
        });
    }

    private static function startupFailure(\Throwable $error): void
    {
        fwrite(STDERR, ($error instanceof ApplicationError ? $error->errorCode : 'REALTIME_START_FAILED') . PHP_EOL);
        self::stop(1);
    }

    private static function stop(int $code): void
    {
        if (DIRECTORY_SEPARATOR === '/' && function_exists('posix_getppid')) {
            // Stop Workerman's own supervising parent too, so it cannot respawn a drained authority.
            posix_kill(posix_getppid(), SIGINT);
        }
        Worker::stopAll($code);
    }
}
