<?php

declare(strict_types=1);

namespace MetPoker\Tests\Integration;

use MetPoker\Application\ApplicationError;
use MetPoker\Infrastructure\Persistence\SqliteStore;
use MetPoker\Infrastructure\PhaseTwo\Services;
use MetPoker\Infrastructure\Realtime\BridgeClient;
use MetPoker\Infrastructure\Realtime\BridgeCodec;
use MetPoker\Tests\Support\WireHttpClient;
use MetPoker\Tests\Support\WireWebSocketClient;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RealtimeFaultTest extends TestCase
{
    private string $directory;
    private SqliteStore $store;
    private Services $services;
    private BridgeClient $bridge;
    private int $httpPort;
    private int $webSocketPort;
    private array $environment;
    private array $processes = [];
    private array $sockets = [];
    private int $startedProcesses = 0;
    private string $origin;
    private array $users;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'metpoker-fault-' . bin2hex(random_bytes(12));
        self::assertTrue(mkdir($this->directory, 0700));
        $this->store = SqliteStore::temporary($this->directory);
        $key = random_bytes(32);
        $keyPath = $this->directory . '/key';
        self::assertSame(64, file_put_contents($keyPath, bin2hex($key)));
        if (DIRECTORY_SEPARATOR === '/') {
            self::assertTrue(chmod($keyPath, 0600));
        }
        $this->services = new Services($this->store, $key);
        $this->services->migrations->migrate();
        $firstPassword = bin2hex(random_bytes(16));
        $secondPassword = bin2hex(random_bytes(16));
        $owner = $this->services->identity->bootstrapAdmin('fault_owner', 'Fault Owner', $firstPassword);
        $this->services->settings->update(['registration_open' => true], $owner['account_id']);
        $guest = ($this->services->identity->prepareRegistration('fault_peer', 'Fault Peer', $secondPassword))();
        $this->users = [
            [$owner['player_id'], 'fault_owner', $firstPassword], [$guest['player_id'], 'fault_peer', $secondPassword],
        ];
        [$this->httpPort, $this->webSocketPort, $bridgePort] = self::ports();
        $this->origin = 'http://127.0.0.1:' . $this->httpPort;
        $this->environment = [
            ...getenv(), 'METPOKER_ENV' => 'testing', 'METPOKER_TEST_LOOPBACK' => '1',
            'METPOKER_DB' => $this->store->path, 'METPOKER_KEY_FILE' => $keyPath,
            'METPOKER_ORIGIN' => $this->origin, 'METPOKER_WS_PORT' => (string) $this->webSocketPort,
            'METPOKER_IPC_PORT' => (string) $bridgePort, 'METPOKER_WS_CERT' => '', 'METPOKER_WS_PRIVATE_KEY' => '',
        ];
        $this->bridge = new BridgeClient('127.0.0.1:' . $bridgePort, new BridgeCodec($this->services->bridgeKey));
    }

    protected function tearDown(): void
    {
        foreach ($this->sockets as $socket) {
            $socket->close();
        }
        foreach (array_keys($this->processes) as $process) {
            $this->terminate($process);
        }
        $this->store->close();
        foreach (glob($this->directory . '/*') ?: [] as $entry) {
            self::assertTrue(unlink($entry));
        }
        self::assertTrue(rmdir($this->directory));
    }

    public static function windows(): iterable
    {
        yield 'checkpoint not committed' => ['before_start', null, null];
        yield 'STARTED committed' => ['after_start', 'STARTED', 'VOIDED'];
        yield 'SETTLED committed before broadcast' => ['after_settlement', 'SETTLED', 'SETTLED'];
    }

    #[DataProvider('windows')]
    public function testAbruptIndependentAuthorityExitAndRestart(string $fault, ?string $atFault, ?string $after): void
    {
        $http = $this->launchHttp();
        $first = $this->launchWorker($fault);
        $authority = $this->awaitAuthority();
        [$room, $clients] = $this->createReadyTable($http);
        if ($fault === 'after_settlement') {
            $hand = $this->awaitHand($room, reset($this->sockets));
            $actor = $this->sockets[$hand['acting_player_id']];
            $actor->send([
                'type' => 'game.action', 'request_id' => 'finish-fault', 'room_id' => $room,
                'hand_id' => $hand['hand_id'], 'turn_id' => $hand['turn_id'], 'payload' => ['action' => 'fold'],
            ]);
        }
        $marker = $this->awaitMarker();
        self::assertSame($authority['pid'], $marker['pid']);
        self::assertSame($fault, $marker['phase']);
        self::assertSame($room, $marker['room_id']);
        self::assertSame($atFault, $this->hand($room)['status'] ?? null);
        self::assertSame(0, $this->ledgerCount('LEAVE_RETURN'));
        self::assertSame($fault === 'after_settlement' ? 1 : 0, $this->ledgerCount('HAND_SETTLEMENT'));
        foreach ($this->sockets as $socket) {
            foreach ($socket->poll() as $frame) {
                self::assertNotSame('finish-fault', $frame['request_id'] ?? null);
                if (isset($frame['payload']['hand']['phase'])) {
                    self::assertNotSame($fault === 'after_settlement' ? 'SETTLED' : 'PREFLOP', $frame['payload']['hand']['phase']);
                }
            }
        }
        $settlement = $this->readSettlement($room);
        $this->terminate($first, $marker['pid']);

        $second = $this->launchWorker();
        $recovered = $this->awaitAuthority();
        self::assertNotSame($authority['pid'], $recovered['pid']);
        self::assertSame($after, $this->hand($room)['status'] ?? null);
        self::assertSame($settlement, $this->readSettlement($room));
        $this->assertClosedAndConserved($room);
        $summary = $clients[0]->request('GET', '/rooms/' . $room);
        self::assertSame(200, $summary['status']);
        self::assertSame('closed', $summary['data']['status']);
        if ($fault === 'after_settlement') {
            self::assertSame([99_950, 100_050], $this->wallets());
            foreach ($clients as $client) {
                $history = $client->request('GET', '/hands/' . $marker['hand_id']);
                self::assertSame(200, $history['status']);
            }
        } else {
            self::assertSame([100_000, 100_000], $this->wallets());
        }
        $version = $this->room($room)['version'];
        $this->terminate($second, $recovered['pid']);
        $this->launchWorker();
        $this->awaitAuthority();
        $this->assertClosedAndConserved($room);
        self::assertSame($version, $this->room($room)['version']);
        self::assertSame($settlement, $this->readSettlement($room));
    }

    public function testRestartAfterFirstRefundFinishesSecondAndRejectsDuplicateAuthority(): void
    {
        $http = $this->launchHttp();
        $first = $this->launchWorker('after_start');
        $authority = $this->awaitAuthority();
        $duplicate = $this->launchWorker();
        $exited = $this->await(static function () use ($duplicate): ?array {
            $status = proc_get_status($duplicate);
            return $status['running'] ? null : $status;
        }, 'second authority must exit');
        self::assertNotSame($authority['pid'], $exited['pid']);
        $log = file_get_contents($this->directory . '/process-3.log');
        $workermanPreflight = DIRECTORY_SEPARATOR === '/' && preg_match('/Workerman\[[^\r\n]+\] already running/', $log) === 1;
        self::assertTrue(str_contains($log, 'AUTHORITY_ALREADY_RUNNING') || $workermanPreflight,
            'The second process must identify the existing authority as the reason for exiting.');
        self::assertSame($authority['pid'], ((array) $this->bridge->control('authority.status'))['pid']);

        [$room] = $this->createReadyTable($http);
        $start = $this->awaitMarker();
        self::assertSame($authority['pid'], $start['pid']);
        $this->terminate($first, $start['pid']);
        unlink($this->directory . '/fault-marker.json');
        $duringReturn = $this->launchWorker('after_return');
        $refunded = $this->awaitMarker();
        self::assertSame($room, $refunded['room_id']);
        self::assertSame('after_return', $refunded['phase']);
        self::assertSame(1, $this->ledgerCount('LEAVE_RETURN'));
        self::assertSame(10_000, $this->services->funds->verifyAccounting()['escrow_total']);
        try {
            $this->bridge->control('authority.status');
            self::fail('Room bridge was ready before recovery completed.');
        } catch (ApplicationError $error) {
            self::assertSame('SERVICE_RECOVERING', $error->errorCode);
        }
        $this->terminate($duringReturn, $refunded['pid']);
        $this->launchWorker();
        $this->awaitAuthority();
        self::assertSame('VOIDED', $this->hand($room)['status']);
        $this->assertClosedAndConserved($room);
        self::assertSame([100_000, 100_000], $this->wallets());
    }

    public function testRestartRejectsAnUnappliedSeatReceiptWithoutGrantingSpectatorAccess(): void
    {
        $password = bin2hex(random_bytes(16));
        ($this->services->identity->prepareRegistration('fault_applicant', 'Fault Applicant', $password))();
        $http = $this->launchHttp();
        $first = $this->launchWorker();
        $authority = $this->awaitAuthority();
        [$room, $clients] = $this->createReadyTable($http, allowSpectators: false);
        $this->awaitHand($room, reset($this->sockets));
        $applicant = new WireHttpClient($this->httpPort, $this->origin);
        self::assertSame(200, $applicant->login('fault_applicant', $password)['status']);
        $path = '/rooms/' . $room;
        self::assertSame(200, $applicant->request('POST', $path . '/join', ['spectator' => false])['status']);
        self::assertSame(403, $applicant->request('GET', $path)['status']);
        $request = 'seat-before-recovery';
        $receipt = $path . '/seat-requests/' . $request;
        self::assertSame('queued', $applicant->request('POST', $path . '/seats/3/requests', ['amount' => 5_000], $request)['data']['outcome']);
        self::assertSame('queued', $applicant->request('GET', $receipt)['data']['outcome']);
        self::assertSame(404, $clients[0]->request('GET', $receipt)['status']);

        $this->terminate($first, $authority['pid']);
        $this->launchWorker();
        $this->awaitAuthority();
        $rejected = $applicant->request('GET', $receipt);
        self::assertSame(200, $rejected['status']);
        self::assertSame('rejected', $rejected['data']['outcome']);
        self::assertSame('ROOM_STATE_CONFLICT', $rejected['data']['code']);
        self::assertSame(['room_id', 'state_version', 'outcome', 'code'], array_keys($rejected['data']));
        self::assertSame($rejected['data'], $applicant->request('GET', $receipt)['data']);
        self::assertSame([100_000, 100_000, 100_000], $this->wallets());
        self::assertSame(0, $this->services->funds->verifyAccounting()['escrow_total']);
        self::assertSame('VOIDED', $this->hand($room)['status']);
    }

    public function testIndependentSqliteWriterDoesNotBlockHeartbeatOrReadBeforeTerminalRetry(): void
    {
        $http = $this->launchHttp();
        $this->launchWorker();
        $this->awaitAuthority();
        [$room, $clients] = $this->createReadyTable($http);
        $hand = $this->awaitHand($room, reset($this->sockets));
        $socket = $this->sockets[$hand['acting_player_id']];
        $action = [
            'type' => 'game.action', 'request_id' => 'locked-fold', 'room_id' => $room,
            'hand_id' => $hand['hand_id'], 'turn_id' => $hand['turn_id'], 'payload' => ['action' => 'fold'],
        ];
        $version = $this->room($room)['version'];
        $lock = new PDO('sqlite:' . $this->store->path, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $lock->exec('BEGIN IMMEDIATE');
        try {
            $start = hrtime(true);
            $socket->send($action);
            $busy = $socket->waitFor('command.rejected', 'locked-fold', 1.25);
            self::assertSame('DATABASE_BUSY', $busy['payload']['code']);
            self::assertLessThan(1_250, (hrtime(true) - $start) / 1_000_000);
            self::assertSame($version, $this->room($room)['version']);
            self::assertSame('STARTED', $this->hand($room)['status']);
            self::assertSame(0, $this->ledgerCount('HAND_SETTLEMENT'));
            self::assertSame(0, $this->ledgerCount('LEAVE_RETURN'));

            $start = hrtime(true);
            $summary = $clients[0]->request('GET', '/rooms/' . $room);
            self::assertSame(200, $summary['status']);
            self::assertLessThan(1_250, (hrtime(true) - $start) / 1_000_000);
            self::assertSame($version, $summary['data']['state_version']);
            self::assertSame($hand['turn_id'], $summary['data']['hand']['turn_id']);
            self::assertSame([], $summary['data']['hand']['pot_awards']);
            $ping = $socket->waitFor('connection.ping', timeout: 21.5);
            self::assertIsString($ping['payload']['ping_id']);
            self::assertNull($socket->closeCode());
            self::assertSame('STARTED', $this->hand($room)['status']);
            foreach ($this->sockets as $peer) {
                $peer->poll();
            }
        } finally {
            $lock->exec('ROLLBACK');
        }

        $this->await(fn () => $this->hand($room)['status'] === 'SETTLED' ? true : null, 'queued terminal result after unlocking');
        self::assertSame(1, $this->ledgerCount('HAND_SETTLEMENT'));
        $socket->send($action);
        $replay = $socket->waitFor('game.action.accepted', 'locked-fold');
        self::assertTrue($replay['payload']['settled']);
        self::assertSame($version + 1, $replay['payload']['state_version']);
        $this->await(fn () => $this->room($room)['version'] === $version + 2 ? true : null, 'separate readiness-reset batch');
        self::assertSame([0, 0], array_column($this->store->all('SELECT ready FROM room_seats WHERE room_id=? ORDER BY seat_no', [$room]), 'ready'));
        self::assertSame(1, $this->ledgerCount('HAND_SETTLEMENT'));
        self::assertSame(200_000, $this->services->funds->verifyAccounting()['issued_total']);
    }

    private function launchHttp(): int
    {
        $id = $this->launch([PHP_BINARY, '-S', '127.0.0.1:' . $this->httpPort, '-t', 'public', 'public/index.php']);
        $this->await(function (): ?bool {
            $socket = @stream_socket_client('tcp://127.0.0.1:' . $this->httpPort, timeout: 0.2);
            if ($socket === false) {
                return null;
            }
            fclose($socket);
            return true;
        }, 'HTTP entry point');
        return $id;
    }

    private function launchWorker(?string $mode = null): mixed
    {
        $args = [PHP_BINARY, $mode === null ? 'bin/realtime.php' : 'tests/Support/realtime-fault-worker.php', 'start'];
        $id = $this->launch($args, $mode === null ? [] : [
            'METPOKER_TEST_FAULT_WINDOW' => $mode, 'METPOKER_TEST_FAULT_MARKER' => $this->directory . '/fault-marker.json',
        ]);
        return $this->processes[$id];
    }

    private function launch(array $args, array $config = []): int
    {
        $id = ++$this->startedProcesses;
        $log = $this->directory . '/process-' . $id . '.log';
        $process = proc_open($args, [0 => ['pipe', 'r'], 1 => ['file', $log, 'ab'], 2 => ['file', $log, 'ab']],
            $pipes, dirname(__DIR__, 2), $config + $this->environment, ['bypass_shell' => true]);
        self::assertIsResource($process);
        fclose($pipes[0]);
        $this->processes[$id] = $process;
        return $id;
    }

    private function terminate(mixed $process, ?int $workerPid = null): void
    {
        $id = is_resource($process) ? array_search($process, $this->processes, true) : $process;
        if ($id === false || !isset($this->processes[$id])) {
            return;
        }
        $process = $this->processes[$id];
        $status = proc_get_status($process);
        if ($status['running']) {
            proc_terminate($process, 9);
        }
        if (DIRECTORY_SEPARATOR === '/' && $workerPid !== null && $workerPid !== $status['pid'] && function_exists('posix_kill')) {
            posix_kill($workerPid, SIGKILL);
        }
        $this->await(static fn (): ?bool => proc_get_status($process)['running'] ? null : true, 'terminated child');
        proc_close($process);
        unset($this->processes[$id]);
    }

    private function awaitAuthority(): array
    {
        return $this->await(function (): ?array {
            try {
                $status = (array) $this->bridge->control('authority.status');
                return $status['ready'] ? $status : null;
            } catch (ApplicationError $error) {
                if ($error->errorCode === 'SERVICE_RECOVERING') {
                    return null;
                }
                throw $error;
            }
        }, 'authority bridge');
    }

    private function awaitMarker(): array
    {
        return $this->await(function (): ?array {
            $marker = @file_get_contents($this->directory . '/fault-marker.json');
            return $marker === false ? null : json_decode($marker, true);
        }, 'independent process reached the fault checkpoint');
    }

    private function createReadyTable(int $http, bool $allowSpectators = true): array
    {
        self::assertTrue(proc_get_status($this->processes[$http])['running']);
        $clients = [];
        foreach ($this->users as [$player, $name, $password]) {
            $client = new WireHttpClient($this->httpPort, $this->origin);
            self::assertSame(200, $client->login($name, $password)['status']);
            $clients[] = $client;
        }
        $created = $clients[0]->request('POST', '/rooms', ['type' => 'normal', 'auto_next_hand' => false, 'allow_spectators' => $allowSpectators]);
        self::assertSame(201, $created['status']);
        $room = $created['data']['room_id'];
        self::assertSame(200, $clients[1]->request('POST', '/rooms/' . $room . '/join', [])['status']);
        foreach ($clients as $index => $client) {
            $seat = $index + 1;
            $bought = $client->request('POST', '/rooms/' . $room . '/buy-ins', ['amount' => 10_000, 'seat_no' => $seat]);
            self::assertSame(200, $bought['status']);
            $ticket = $client->request('POST', '/rooms/' . $room . '/ws-tickets', []);
            self::assertSame(201, $ticket['status']);
            $socket = new WireWebSocketClient($this->webSocketPort, $this->origin);
            $this->sockets[$this->users[$index][0]] = $socket;
            $socket->send([
                'type' => 'session.authenticate', 'room_id' => $room, 'request_id' => 'auth-' . $seat,
                'payload' => ['ticket' => $ticket['data']['ticket']],
            ]);
            $socket->waitFor('room.snapshot', 'auth-' . $seat);
        }
        foreach ($this->sockets as $index => $socket) {
            $socket->send(['type' => 'room.ready', 'room_id' => $room, 'request_id' => 'ready-' . $index,
                'payload' => ['ready' => true]]);
            $socket->waitFor('command.accepted', 'ready-' . $index);
        }
        return [$room, $clients];
    }

    private function awaitHand(string $room, WireWebSocketClient $socket): array
    {
        return $this->await(static function () use ($room, $socket): ?array {
            $id = 'sync-' . bin2hex(random_bytes(6));
            $socket->send(['type' => 'room.sync.request', 'room_id' => $room, 'request_id' => $id,
                'payload' => ['last_seen_version' => 1_000_000_000]]);
            $frame = $socket->waitFor('room.snapshot', $id);
            $hand = $frame['payload']['hand'];
            return ($hand['phase'] ?? null) === 'PREFLOP' ? $hand : null;
        }, 'a committed WebSocket hand');
    }

    private function await(callable $probe, string $expected): mixed
    {
        $deadline = hrtime(true) + 8_000_000_000;
        do {
            $result = $probe();
            if ($result !== null) {
                return $result;
            }
            usleep(35_000);
        } while (hrtime(true) < $deadline);
        self::fail('Timed out waiting for ' . $expected);
    }

    private function hand(string $room): ?array
    {
        return $this->store->one('SELECT id,status FROM hands WHERE room_id=?', [$room]);
    }

    private function room(string $room): array
    {
        return $this->store->one('SELECT status,version FROM rooms WHERE id=?', [$room]);
    }

    private function wallets(): array
    {
        return array_column($this->store->all('SELECT balance FROM wallets ORDER BY balance'), 'balance');
    }

    private function readSettlement(string $room): ?array
    {
        return $this->store->one('SELECT h.status,s.transaction_id,h.public_events_json FROM hands h JOIN hand_settlements s ON s.hand_id=h.id
            WHERE h.room_id=?', [$room]);
    }

    private function ledgerCount(string $type): int
    {
        return $this->store->one('SELECT count(*) AS total FROM ledger_transactions WHERE business_type=?', [$type])['total'];
    }

    private function assertClosedAndConserved(string $room): void
    {
        self::assertSame('closed', $this->room($room)['status']);
        self::assertSame(2, $this->ledgerCount('LEAVE_RETURN'));
        self::assertSame(0, $this->store->one("SELECT count(*) AS total FROM room_seats WHERE status<>'vacated'")['total']);
        $check = $this->services->funds->verifyAccounting();
        self::assertSame(200_000, $check['wallet_total']);
        self::assertSame(0, $check['escrow_total']);
        self::assertSame(200_000, $check['issued_total']);
    }

    private static function ports(): array
    {
        $listeners = $ports = [];
        for ($index = 0; $index < 3; ++$index) {
            $socket = @stream_socket_server('tcp://127.0.0.1:0');
            self::assertIsResource($socket, 'Loopback socket permission is needed for process-level verification.');
            $listeners[] = $socket;
            $address = stream_socket_get_name($socket, false);
            $ports[] = (int) substr($address, strrpos($address, ':') + 1);
        }
        foreach ($listeners as $socket) {
            fclose($socket);
        }
        return $ports;
    }
}
