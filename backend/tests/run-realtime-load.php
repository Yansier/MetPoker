<?php

declare(strict_types=1);

use MetPoker\Application\ApplicationError;
use MetPoker\Domain\Bot\Profile\BotPersonality;
use MetPoker\Infrastructure\Persistence\SqliteStore;
use MetPoker\Infrastructure\PhaseTwo\Services;
use MetPoker\Infrastructure\Realtime\BridgeClient;
use MetPoker\Infrastructure\Realtime\BridgeCodec;
use MetPoker\Tests\Support\WireHttpClient;
use MetPoker\Tests\Support\WireWebSocketClient;

require dirname(__DIR__) . '/vendor/autoload.php';

final class RealtimeLoad
{
    private const BOT_DELAYS = [1_000, 3_000];
    private string $directory;
    private Services $services;
    private string $database;
    private array $children = [];
    private array $clients = [];
    private array $rooms = [];
    private array $latency = [];
    private array $timings = [];
    private array $sentTurns = [];
    private int $requestSequence = 0;
    private int $privacyErrors = 0;
    private int $rejections = 0;
    private int $illegalAccepted = 0;
    private int $unexpectedDisconnects = 0;
    private bool $readDetails = false;
    private ?string $caFile = null;
    private array $detailLatency = [];
    private int $detailBytes = 0;
    private int $nextDetailRead = 0;
    private array $exercise = ['spectator_sync' => false, 'invalid_rejected' => false, 'reconnected' => false, 'reconnect_restored' => false,
        'top_up_requested' => false, 'top_up_applied' => false, 'leave_requested' => false, 'leave_applied' => false, 'reseated' => false];

    public function run(int $warmup, int $seconds, int $minimum, int $seed, bool $example = false,
        bool $readDetails = false, bool $productionTopology = false): array
    {
        $this->readDetails = $readDetails;
        mt_srand($seed);
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'metpoker-load-' . bin2hex(random_bytes(10));
        if (!mkdir($this->directory, 0700)) {
            throw new RuntimeException('Could not create an isolated load directory.');
        }
        try {
            $store = SqliteStore::temporary($this->directory);
            $this->database = $store->path;
            $key = random_bytes(32);
            $this->services = new Services($store, $key);
            $this->services->migrations->migrate();
            $store->execute('CREATE TABLE load_queue_peak (depth INTEGER NOT NULL)');
            $store->execute('INSERT INTO load_queue_peak VALUES (0)');
            $store->execute('CREATE TRIGGER load_track_room_queue AFTER INSERT ON room_pending BEGIN
                UPDATE load_queue_peak SET depth = max(depth, (SELECT count(*) FROM room_pending)); END');
            $keyFile = $this->directory . '/app.key';
            SqliteStore::createExclusiveFile($keyFile);
            file_put_contents($keyFile, bin2hex($key));
            [$http, $otherHttp, $ws, $ipc] = $this->ports();
            $origin = ($productionTopology ? 'https://localhost:' : 'http://127.0.0.1:') . $http;
            $environment = array_replace(getenv(), [
                'METPOKER_DB' => $this->database, 'METPOKER_KEY_FILE' => $keyFile, 'METPOKER_ENV' => 'testing',
                'METPOKER_TEST_LOOPBACK' => '1', 'METPOKER_ORIGIN' => $origin, 'METPOKER_WS_PORT' => (string) $ws,
                'METPOKER_IPC_PORT' => (string) $ipc, 'METPOKER_LOAD_METRICS' => $this->directory . '/metrics.jsonl',
                'METPOKER_WS_CERT' => '', 'METPOKER_WS_PRIVATE_KEY' => '',
                'METPOKER_WS_TLS_TERMINATED' => $productionTopology ? '1' : '',
            ]);
            [$credentials, $bots] = $this->seedAccounts();
            $assetBaseline = $this->services->funds->verifyAccounting()['issued_total'];
            $this->start('authority', [PHP_BINARY, __DIR__ . '/Support/realtime-load-worker.php', 'start'], $environment);
            if ($productionTopology) {
                $this->start('nginx-fpm', ['bash', dirname(__DIR__, 2) . '/deploy/tests/load-front.sh',
                    $this->directory, (string) $http, (string) $otherHttp, (string) $ws], $environment);
                $this->caFile = $this->directory . '/load-ca.pem';
                $ws = $http;
            } else {
                foreach ([$http, $otherHttp] as $index => $port) {
                    $this->start('http-' . $index, [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', 'public', 'public/index.php'], $environment);
                }
            }
            $bridge = new BridgeClient('127.0.0.1:' . $ipc, new BridgeCodec($this->services->bridgeKey));
            $worker = $this->awaitWorker($bridge);
            foreach ([$http, $otherHttp] as $port) {
                $this->waitHttp($port);
            }
            $this->makeRooms($credentials, $bots, $http, $otherHttp, $ws, $origin, $example ? 1 : 4);
            $start = self::now();
            $measure = $start + 1_000 * $warmup;
            $end = $measure + 1_000 * $seconds;
            $operations = $seconds >= 60;
            $this->drive($measure, $end, $operations, $ws, $origin, $seed);
            $finish = self::now();
            $this->waitForOutstandingActions($measure);
            $settledDuringRun = $store->one("SELECT count(*) AS n FROM hands WHERE status='SETTLED'")['n'];
            $this->closeRooms($bridge);
            $this->waitForAuthorityStop();
            $accounting = $this->services->funds->verifyAccounting();
            $cleanup = $store->one("SELECT (SELECT count(*) FROM rooms WHERE status<>'closed') AS open_rooms,
                (SELECT count(*) FROM hands WHERE status='STARTED') AS started_hands,
                (SELECT count(*) FROM room_seats WHERE status<>'vacated') AS occupied_seats,
                (SELECT count(*) FROM room_pending) AS pending, (SELECT count(*) FROM practice_stacks) AS practice_stacks");
            $cleanup['remaining_escrow'] = $accounting['escrow_total'];
            $report = $this->report($worker, $seed, $warmup, $seconds, $minimum, $measure, $finish, $accounting, $cleanup, $assetBaseline);
            $report['settled_formal_hands_before_shutdown'] = $settledDuringRun;
            $report['transport'] = $productionTopology ? 'nginx-https-unix-http-gateway-fpm-wss' : 'loopback-http-ws';
            if ($productionTopology) {
                $report['linux_resources'] = json_decode((string) file_get_contents($this->directory . '/load-resources.json'),
                    true, flags: JSON_THROW_ON_ERROR);
                if (array_diff(['nginx', 'gateway', 'fpm', 'authority'], array_keys($report['linux_resources']['process_groups'])) !== []) {
                    throw new RuntimeException('Linux process resource samples are incomplete.');
                }
            }
            if ($readDetails) {
                $report['detail_latency_ms'] = self::percentiles($this->detailLatency);
                $report['detail_peak_bytes'] = $this->detailBytes;
            }
            $peaks = $report['queue_and_connection_peaks'];
            $report['passed'] = $report['actions'] >= $minimum && $report['command_latency_ms']['p95'] <= 250
                && $report['command_latency_ms']['p99'] <= 1_000 && $report['event_loop_lag_ms']['p99'] <= 100
                && $peaks['max_recent_hands'] <= 20 && $peaks['max_hand_events'] <= 96 && $peaks['peak_frame_bytes'] <= 131_058
                && (!$readDetails || count($this->detailLatency) > 0)
                && array_sum($report['errors']) === 0 && array_sum($cleanup) === 0
                && (!$operations || !in_array(false, $this->exercise, true)) && (!$example || $settledDuringRun > 0);
            if (!$report['passed']) {
                $this->printWorkerDiagnostics();
            }
            return $report;
        } catch (Throwable $error) {
            $this->printWorkerDiagnostics();
            throw $error;
        } finally {
            $this->cleanup();
        }
    }

    private function printWorkerDiagnostics(): void
    {
        $proxyLog = $this->directory . '/nginx-fpm.err';
        if (is_file($proxyLog)) {
            fwrite(STDERR, implode('', array_slice(file($proxyLog) ?: [], -20)));
        }
        $errorFile = $this->directory . '/authority.err';
        if (is_file($errorFile)) {
            $lines = array_filter(file($errorFile), static fn (string $line): bool => str_starts_with($line, 'LOAD_TEST_FAILURE '));
            foreach (array_slice(array_unique($lines), -20) as $line) {
                fwrite(STDERR, $line);
            }
        }
    }

    private function seedAccounts(): array
    {
        $credentials = [];
        $owner = $this->services->identity->bootstrapAdmin('load00', 'Load Owner', $password = bin2hex(random_bytes(16)));
        $credentials[] = ['load00', $password, $owner['player_id']];
        $this->services->settings->update(['registration_open' => true], $owner['account_id']);
        for ($index = 1; $index < 20; ++$index) {
            $name = sprintf('load%02d', $index);
            $password = bin2hex(random_bytes(16));
            $account = ($this->services->identity->prepareRegistration($name, 'Load ' . $index, $password))();
            $credentials[] = [$name, $password, $account['player_id']];
        }
        $mapping = [];
        $personalities = BotPersonality::cases();
        for ($index = 0; $index < 12; ++$index) {
            $mapping[sprintf('slot-%02d', $index + 1)] = $personalities[$index % count($personalities)]->value;
        }
        $this->services->bots->initializeTemplates($mapping);
        return [$credentials, array_column($this->services->bots->list(), 'player_id')];
    }

    private function makeRooms(#[\SensitiveParameter] array $credentials, array $bots, int $primary, int $secondary, int $ws, string $origin, int $count): void
    {
        for ($index = 0; $index < $count; ++$index) {
            $kind = $index < 2 ? 'normal' : 'practice';
            $http = new WireHttpClient($primary, $origin, $this->caFile);
            self::data($http->login($credentials[5 * $index][0], $credentials[5 * $index][1]), 'owner login');
            $room = self::data($http->request('POST', '/rooms', ['type' => $kind, 'pause_next_hand' => true]), 'create')['room_id'];
            for ($seat = 4; $seat <= 6; ++$seat) {
                self::data($http->request('POST', '/rooms/' . $room . '/bots', [
                    'player_id' => $bots[3 * $index + $seat - 4], 'seat_no' => $seat, 'amount' => 5_000,
                ]), 'bot sit');
            }
            $this->rooms[$room] = ['owner' => $http, 'index' => $index, 'kind' => $kind, 'state' => [], 'hand' => []];
            for ($i = 0; $i < 5; ++$i) {
                $identity = $credentials[5 * $index + $i];
                $member = $i === 0 ? $http : new WireHttpClient($i % 2 === 1 ? $secondary : $primary, $origin, $this->caFile);
                if ($i !== 0) {
                    self::data($member->login($identity[0], $identity[1]), 'member login');
                    self::data($member->request('POST', '/rooms/' . $room . '/join', ['spectator' => $i >= 3]), 'join');
                }
                if ($i < 3) {
                    self::data($member->request('POST', '/rooms/' . $room . '/seats/' . ($i + 1) . '/requests', ['amount' => 5_000]), 'human sit');
                }
                $this->clients[$identity[2]] = ['http' => $member, 'room' => $room, 'seat' => $i < 3 ? $i + 1 : null,
                    'socket' => $this->socket($member, $room, $ws, $origin)];
            }
        }
        foreach ($this->clients as $client) {
            if ($client['seat'] !== null) {
                self::data($client['http']->request('POST', '/rooms/' . $client['room'] . '/ready', ['ready' => true]), 'ready');
            }
        }
        foreach ($this->rooms as $roomId => $room) {
            self::data($room['owner']->request('PATCH', '/rooms/' . $roomId, ['pause_next_hand' => false]), 'start ready room');
        }
    }

    private function socket(WireHttpClient $http, string $room, int $port, string $origin): WireWebSocketClient
    {
        $ticket = self::data($http->request('POST', '/rooms/' . $room . '/ws-tickets', []), 'ticket')['ticket'];
        $socket = new WireWebSocketClient($port, $origin, $this->caFile);
        $socket->send(['type' => 'session.authenticate', 'room_id' => $room, 'payload' => ['ticket' => $ticket]]);
        $message = $socket->waitFor('room.snapshot');
        $this->rooms[$room]['state'] = $message['payload'];
        return $socket;
    }

    private function drive(int $measure, int $end, bool $operations, int $port, string $origin, int $seed): void
    {
        $nextProgress = $measure + 30_000;
        while (self::now() < $end) {
            $readable = [];
            foreach ($this->clients as $client) {
                if (is_resource($socket = $client['socket']->socket())) {
                    $readable[] = $socket;
                }
            }
            $write = $except = null;
            if ($readable !== []) {
                stream_select($readable, $write, $except, 0, 20_000);
            }
            foreach ($this->clients as $player => $client) {
                foreach ($client['socket']->poll() as $event) {
                    $this->receive($player, $client, $event, $measure);
                }
                if ($client['socket']->closeCode() !== null) {
                    ++$this->unexpectedDisconnects;
                    throw new RuntimeException('An unexpected load connection closed with ' . $client['socket']->closeCode());
                }
            }
            $elapsed = self::now() - $measure;
            if ($operations && self::now() >= $nextProgress) {
                fwrite(STDERR, 'LOAD_PROGRESS seconds=' . intdiv($elapsed, 1_000) . ' acknowledgements=' . count($this->latency) . PHP_EOL);
                $nextProgress += 30_000;
            }
            if ($operations && $elapsed > 3_000) {
                $this->exerciseRooms($elapsed, $port, $origin);
            }
            if ($this->readDetails && $elapsed >= $this->nextDetailRead) {
                $this->sampleDetails();
                $this->nextDetailRead = $elapsed + 1_000;
            }
            foreach ($this->rooms as $roomId => $room) {
                $hand = $room['hand'];
                $player = $hand['acting_player_id'] ?? null;
                if (!is_string($player) || !isset($this->clients[$player]) || !isset($room['legal'][$player]) || ($hand['paused'] ?? false)
                    || self::now() < ($room['action_opens'] ?? 0)
                    || !isset($hand['turn_id']) || ($this->sentTurns[$roomId] ?? null) === $hand['turn_id']) {
                    continue;
                }
                $choices = $room['legal'][$player]['types'];
                $action = in_array('check', $choices, true) ? 'check' : (in_array('call', $choices, true) && mt_rand(0, 3) > 0 ? 'call' : 'fold');
                $id = 'load-' . $seed . '-' . ++$this->requestSequence;
                $this->sentTurns[$roomId] = $hand['turn_id'];
                $this->timings[$id] = ['started' => self::now(), 'room' => $roomId, 'turn' => $hand['turn_id']];
                $this->clients[$player]['socket']->send(['type' => 'game.action', 'room_id' => $roomId, 'request_id' => $id,
                    'hand_id' => $hand['hand_id'], 'turn_id' => $hand['turn_id'], 'payload' => ['action' => $action]]);
            }
        }
    }

    private function waitForOutstandingActions(int $measure): void
    {
        $deadline = self::now() + 2_000;
        while ($this->timings !== [] && self::now() < $deadline) {
            foreach ($this->clients as $player => $client) {
                foreach ($client['socket']->poll() as $event) {
                    $this->receive($player, $client, $event, $measure);
                }
            }
            usleep(2_000);
        }
    }

    private function receive(string $player, array $client, array $event, int $measure): void
    {
        $id = $event['request_id'] ?? null;
        $type = $event['type'];
        if ($id === 'load-invalid') {
            if ($type === 'command.rejected') {
                $this->exercise['invalid_rejected'] = true;
            } elseif ($type === 'game.action.accepted') {
                ++$this->illegalAccepted;
            }
        }
        if (is_string($id) && isset($this->timings[$id])) {
            $timing = $this->timings[$id];
            if ($type === 'game.action.accepted') {
                if ($timing['started'] >= $measure) {
                    $this->latency[] = self::now() - $timing['started'];
                }
                unset($this->timings[$id]);
            } elseif ($type === 'command.rejected') {
                ++$this->rejections;
                unset($this->timings[$id]);
                throw new RuntimeException('A normal load action was rejected: ' . $event['payload']['code']);
            }
        }
        if ($type === 'room.events') {
            if (str_contains(json_encode($event), '"hole_cards"')) {
                ++$this->privacyErrors;
            }
            if ($id === 'load-sync') {
                $this->exercise['spectator_sync'] = true;
            }
        } elseif ($type === 'room.snapshot') {
            $payload = $event['payload'];
            $hand = $payload['hand'] ?? [];
            if (isset($hand['hole_cards']) && ($payload['viewer_role'] !== 'seated' || count($hand['hole_cards']) !== 2)) {
                ++$this->privacyErrors;
            }
            if ($id === 'load-sync') {
                $this->exercise['spectator_sync'] = true;
            }
            $roomId = $client['room'];
            $version = $payload['state_version'];
            if (($this->rooms[$roomId]['action_version'] ?? 0) < $version) {
                $this->rooms[$roomId]['action_version'] = $version;
                $this->rooms[$roomId]['legal'] = [];
                $this->rooms[$roomId]['hand'] = $hand;
                $this->rooms[$roomId]['action_opens'] = self::now() + ($hand['action_available_in_ms'] ?? 0);
                $this->rooms[$roomId]['state'] = $payload;
            }
            if ($this->rooms[$roomId]['action_version'] === $version && isset($hand['legal_actions'])) {
                $this->rooms[$roomId]['legal'][$player] = $hand['legal_actions'];
            }
            foreach ($payload['queued_results'] ?? [] as $resolution) {
                if ($resolution['request_id'] === 'load-topup' && $resolution['status'] === 'applied') {
                    $this->exercise['top_up_applied'] = true;
                }
            }
        }
    }

    private function exerciseRooms(int $elapsed, int $port, string $origin): void
    {
        foreach ($this->clients as $player => $client) {
            $room = $this->rooms[$client['room']];
            $path = '/rooms/' . $client['room'];
            if (!$this->exercise['spectator_sync'] && $room['index'] === 0 && $client['seat'] === null) {
                $client['socket']->send(['type' => 'room.sync.request', 'room_id' => $client['room'], 'request_id' => 'load-sync',
                    'payload' => ['last_seen_version' => max(0, ($room['state']['state_version'] ?? 1) - 1)]]);
                return;
            }
            if (!$this->exercise['invalid_rejected'] && $room['index'] === 0 && $client['seat'] === null
                && isset($room['hand']['turn_id'], $room['hand']['hand_id'])) {
                $client['socket']->send(['type' => 'game.action', 'room_id' => $client['room'], 'request_id' => 'load-invalid',
                    'hand_id' => $room['hand']['hand_id'], 'turn_id' => $room['hand']['turn_id'], 'payload' => ['action' => 'fold']]);
                return;
            }
            if (!$this->exercise['reconnected'] && $elapsed > 12_000 && $room['index'] === 1 && $client['seat'] === 2) {
                $client['socket']->close();
                $this->clients[$player]['socket'] = $this->socket($client['http'], $client['room'], $port, $origin);
                $this->exercise['reconnected'] = $this->exercise['reconnect_restored'] = true;
                return;
            }
            if (!$this->exercise['top_up_requested'] && $elapsed > 25_000 && $room['index'] === 0 && $client['seat'] === 1) {
                $response = self::data($client['http']->request('POST', $path . '/buy-ins', ['amount' => 500], 'load-topup'), 'top up');
                $this->exercise['top_up_requested'] = true;
                $this->exercise['top_up_applied'] = ($response['outcome'] ?? null) === 'applied';
                return;
            }
            if ($elapsed > 36_000 && $room['index'] === 2 && $client['seat'] === 3) {
                if (!$this->exercise['leave_requested']) {
                    self::data($client['http']->request('DELETE', $path . '/seats/3', null, 'load-leave'), 'leave');
                    $this->exercise['leave_requested'] = true;
                } elseif (!$this->exercise['leave_applied'] && !in_array($player, array_column($room['state']['seats'] ?? [], 'player_id'), true)) {
                    self::data($client['http']->request('POST', $path . '/seats/3/requests', ['amount' => 5_000]), 'sit again');
                    $this->exercise['leave_applied'] = true;
                } elseif ($this->exercise['leave_applied'] && !$this->exercise['reseated']
                    && in_array($player, array_column($room['state']['seats'] ?? [], 'player_id'), true)) {
                    self::data($client['http']->request('POST', $path . '/ready', ['ready' => true]), 'ready again');
                    $this->exercise['reseated'] = true;
                }
            }
        }
    }

    private function sampleDetails(): void
    {
        foreach ($this->rooms as $roomId => $room) {
            $summaries = $room['state']['recent_hands'] ?? [];
            if ($summaries === []) {
                continue;
            }
            $id = $summaries[array_key_last($summaries)]['hand_id'];
            $path = '/rooms/' . $roomId . '/hands/' . $id . '/presentation';
            foreach ($this->clients as $viewer) {
                if ($viewer['room'] !== $roomId || !in_array($viewer['seat'], [1, null], true)) {
                    continue;
                }
                $began = self::now();
                $detail = self::data($viewer['http']->request('GET', $path), 'settlement detail');
                $this->detailLatency[] = self::now() - $began;
                $this->detailBytes = max($this->detailBytes, strlen(json_encode($detail, JSON_THROW_ON_ERROR)));
                if ($id !== $detail['hand_id'] || ($viewer['seat'] === null && isset($detail['personal']))) {
                    ++$this->privacyErrors;
                }
                if ($viewer['seat'] === null) {
                    break;
                }
            }
        }
    }

    private function closeRooms(BridgeClient $bridge): void
    {
        foreach ($this->rooms as $id => $room) {
            self::data($room['owner']->request('POST', '/rooms/' . $id . '/close', []), 'close');
        }
        $bridge->control('authority.drain');
        $until = self::now() + 15_000;
        do {
            foreach ($this->clients as $client) {
                $client['socket']->poll();
            }
            if (!$this->services->store->one("SELECT 1 FROM rooms WHERE status<>'closed' LIMIT 1")) {
                return;
            }
            usleep(10_000);
        } while (self::now() < $until);
    }

    private function waitForAuthorityStop(): void
    {
        $until = self::now() + 5_000;
        do {
            if (!proc_get_status($this->children[0])['running']) {
                return;
            }
            foreach ($this->clients as $client) {
                $client['socket']->poll();
            }
            usleep(10_000);
        } while (self::now() < $until);
        throw new RuntimeException('The test authority did not stop after its rooms closed.');
    }

    private function report(array $worker, int $seed, int $warmup, int $seconds, int $minimum, int $measure, int $finish,
        array $accounting, array $cleanup, int $assets): array
    {
        $samples = [];
        $commits = 0;
        $peakMemory = 0;
        $peaks = [];
        foreach (file($this->directory . '/metrics.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $row = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            if ($row['time'] >= $measure && $row['time'] <= $finish) {
                array_push($samples, ...$row['lag_ms']);
            }
            foreach ($row['action_commits'] as $committedAt) {
                $commits += (int) ($committedAt >= $measure && $committedAt <= $finish);
            }
            $peakMemory = max($peakMemory, $row['memory_bytes']);
            foreach ([...$row['authority'], ...$row['sockets']] as $key => $value) {
                if (is_int($value)) {
                    $peaks[$key] = max($peaks[$key] ?? 0, $value);
                }
            }
        }
        $settled = $this->services->store->one("SELECT count(*) AS n FROM hands WHERE status='SETTLED'")['n'];
        $barriers = $this->services->store->one('SELECT count(*) AS n FROM hand_settlements')['n'];
        $peaks['durable_room_commands'] = $this->services->store->one('SELECT depth FROM load_queue_peak')['depth'];
        // The only seat rejoined in this workload is in a practice room.
        $repeatRefunds = $this->services->store->one("SELECT coalesce(sum(n - 1), 0) AS total FROM (
            SELECT count(*) AS n FROM ledger_entries e JOIN ledger_transactions t ON t.id=e.transaction_id
            WHERE t.business_type='LEAVE_RETURN' AND e.account_kind='escrow' GROUP BY e.room_id, e.player_id)")['total'];
        return ['seed' => $seed, 'warmup_seconds' => $warmup, 'seconds' => $seconds, 'minimum_actions' => $minimum,
            'rooms' => count($this->rooms), 'clients' => count($this->clients), 'bot_delay_ms' => self::BOT_DELAYS,
            'worker_pid' => $worker['pid'], 'event_loop' => $worker['event_loop'] ?? 'select',
            'php' => PHP_VERSION, 'sqlite' => \SQLite3::version()['versionString'], 'os' => PHP_OS_FAMILY,
            'cpu' => getenv('PROCESSOR_IDENTIFIER') ?: php_uname('m'), 'logical_processors' => getenv('NUMBER_OF_PROCESSORS') ?: null,
            'actions' => $commits, 'client_actions' => count($this->latency), 'settled_formal_hands' => $settled, 'exercise' => $this->exercise,
            'command_latency_ms' => self::percentiles($this->latency), 'event_loop_lag_ms' => self::percentiles($samples),
            'worker_peak_memory_bytes' => $peakMemory, 'queue_and_connection_peaks' => $peaks,
            'errors' => ['privacy' => $this->privacyErrors, 'invalid_accepted' => $this->illegalAccepted,
                'unexpected_disconnects' => $this->unexpectedDisconnects, 'rejected_valid_actions' => $this->rejections,
                'unacknowledged_actions' => count($this->timings),
                'chip_drift' => abs($accounting['issued_total'] - $assets)
                    + abs($accounting['wallet_total'] + $accounting['escrow_total'] - $accounting['issued_total']),
                'settlement_barrier_difference' => abs($settled - $barriers),
                 'repeat_formal_refunds' => $repeatRefunds,
                'heartbeat_timeouts' => $peaks['heartbeat_timeouts'] ?? 0],
            'accounting' => $accounting, 'cleanup' => $cleanup];
    }

    private function awaitWorker(BridgeClient $bridge): array
    {
        $end = self::now() + 10_000;
        do {
            try {
                return (array) $bridge->control('authority.status');
            } catch (ApplicationError) {
                usleep(40_000);
            }
        } while (self::now() < $end);
        throw new RuntimeException('The load authority could not start.');
    }

    private function waitHttp(int $port): void
    {
        $end = self::now() + 5_000;
        do {
            $stream = @stream_socket_client('tcp://127.0.0.1:' . $port, timeout: 0.1);
            if (is_resource($stream)) {
                fclose($stream);
                return;
            }
            usleep(20_000);
        } while (self::now() < $end);
        throw new RuntimeException('A test HTTP entry point could not start.');
    }

    private function start(string $name, array $command, array $environment): void
    {
        $result = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', $this->directory . '/' . $name . '.out', 'ab'],
            2 => ['file', $this->directory . '/' . $name . '.err', 'ab']], $pipes, dirname(__DIR__), $environment, ['bypass_shell' => true]);
        if (!is_resource($result)) {
            throw new RuntimeException('Could not start a local test process.');
        }
        fclose($pipes[0]);
        $this->children[] = $result;
    }

    private function ports(): array
    {
        $sockets = $ports = [];
        for ($i = 0; $i < 4; ++$i) {
            $socket = stream_socket_server('tcp://127.0.0.1:0');
            $sockets[] = $socket;
            $ports[] = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        }
        foreach ($sockets as $socket) {
            fclose($socket);
        }
        return $ports;
    }

    private function cleanup(): void
    {
        foreach ($this->clients as $client) {
            $client['socket']->close();
        }
        foreach (array_reverse($this->children) as $child) {
            if (proc_get_status($child)['running']) {
                proc_terminate($child);
                $deadline = self::now() + 5_000;
                while (proc_get_status($child)['running'] && self::now() < $deadline) {
                    usleep(20_000);
                }
                if (proc_get_status($child)['running']) {
                    proc_terminate($child, 9);
                }
            }
            proc_close($child);
        }
        if (isset($this->services)) {
            $this->services->store->close();
        }
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        rmdir($this->directory);
    }

    private static function data(array $response, string $step): array
    {
        if ($response['status'] >= 300) {
            throw new RuntimeException($step . ' failed: ' . ($response['error']['code'] ?? $response['status']));
        }
        return $response['data'];
    }

    private static function now(): int
    {
        return intdiv(hrtime(true), 1_000_000);
    }

    private static function percentiles(array $values): array
    {
        sort($values, SORT_NUMERIC);
        return ['samples' => count($values), 'p50' => self::percentile($values, 0.5),
            'p95' => self::percentile($values, 0.95), 'p99' => self::percentile($values, 0.99)];
    }

    private static function percentile(array $sorted, float $percentile): int
    {
        return $sorted[max(0, (int) ceil(count($sorted) * $percentile) - 1)] ?? PHP_INT_MAX;
    }
}

$options = getopt('', ['warmup:', 'seconds:', 'min-actions:', 'seed:', 'example', 'detail-reads', 'production-topology']);
$result = (new RealtimeLoad())->run((int) ($options['warmup'] ?? 30), (int) ($options['seconds'] ?? 360),
    (int) ($options['min-actions'] ?? 500), (int) ($options['seed'] ?? 20261202), isset($options['example']),
    isset($options['detail-reads']), isset($options['production-topology']));
fwrite(STDOUT, json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL);
exit($result['passed'] ? 0 : 1);
