<?php

declare(strict_types=1);

namespace MetPoker\Tests\Support;

use MetPoker\Infrastructure\Persistence\SqliteStore;
use MetPoker\Infrastructure\PhaseTwo\Services;
use MetPoker\Infrastructure\Realtime\BridgeClient;
use MetPoker\Infrastructure\Realtime\BridgeCodec;

/** Owned real processes and temporary resources shared only inside one test. */
final class WireServerFixture
{
    public readonly int $http;
    public readonly int $secondHttp;
    public readonly int $ws;
    public readonly int $ipc;
    public readonly string $directory;
    public readonly string $origin;
    public readonly SqliteStore $store;
    public readonly Services $services;
    public readonly string $password;
    /** @var array<string, string> */
    private array $environment;
    private array $processes = [];
    private ?string $caFile = null;

    public function __construct()
    {
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'metpoker-wire-' . bin2hex(random_bytes(12));
        if (!mkdir($this->directory, 0700)) {
            throw new \RuntimeException('Could not create an isolated test directory.');
        }
        [$this->http, $this->secondHttp, $this->ws, $this->ipc] = self::ports();
        $this->origin = 'http://127.0.0.1:' . $this->http;
        $this->store = SqliteStore::temporary($this->directory);
        $key = random_bytes(32);
        $keyFile = $this->directory . '/database.key';
        file_put_contents($keyFile, bin2hex($key));
        chmod($keyFile, 0600);
        $this->services = new Services($this->store, $key);
        $this->services->migrations->migrate();
        $this->password = bin2hex(random_bytes(16));
        $admin = $this->services->identity->bootstrapAdmin('wire_owner', 'Owner', $this->password);
        $this->services->settings->update(['registration_open' => true], $admin['account_id']);
        ($this->services->identity->prepareRegistration('wire_player', 'Player', $this->password))();
        ($this->services->identity->prepareRegistration('wire_spectator', 'Spectator', $this->password))();
        $this->environment = [
            ...getenv(), 'METPOKER_DB' => $this->store->path, 'METPOKER_KEY_FILE' => $keyFile,
            'METPOKER_ORIGIN' => $this->origin, 'METPOKER_ENV' => 'testing', 'METPOKER_TEST_LOOPBACK' => '1',
            'METPOKER_WS_PORT' => (string) $this->ws, 'METPOKER_IPC_PORT' => (string) $this->ipc,
            'METPOKER_WS_TLS_TERMINATED' => '', 'METPOKER_WS_CERT' => '', 'METPOKER_WS_PRIVATE_KEY' => '',
        ];
    }

    public function start(bool $tls = false): void
    {
        if ($tls) {
            $this->configureTls();
        }
        $backend = dirname(__DIR__, 2);
        $this->process('authority', [PHP_BINARY, $backend . '/bin/realtime.php', 'start'], $this->ipc);
        foreach (['http' => $this->http, 'second-http' => $this->secondHttp] as $name => $port) {
            $this->process($name, [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $backend . '/public', $backend . '/public/index.php'], $port);
        }
    }

    public function bridge(): BridgeClient
    {
        return new BridgeClient('127.0.0.1:' . $this->ipc, new BridgeCodec($this->services->bridgeKey));
    }

    public function caFile(): ?string
    {
        return $this->caFile;
    }

    public function close(): void
    {
        foreach (array_reverse($this->processes) as $process) {
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
        }
        $this->processes = [];
        $this->store->close();
        foreach (scandir($this->directory) ?: [] as $name) {
            if ($name !== '.' && $name !== '..' && is_file($this->directory . '/' . $name)) {
                unlink($this->directory . '/' . $name);
            }
        }
        rmdir($this->directory);
    }

    private function process(string $name, array $command, int $port): void
    {
        $log = $this->directory . '/' . $name . '.log';
        $proc = proc_open($command, [['pipe', 'r'], ['file', $log, 'ab'], ['file', $log, 'ab']], $pipes,
            dirname(__DIR__, 2), $this->environment, ['bypass_shell' => true]);
        if (!is_resource($proc)) {
            throw new \RuntimeException('Could not start owned realtime test process.');
        }
        fclose($pipes[0]);
        $this->processes[] = $proc;
        $until = microtime(true) + 4.0;
        do {
            $stream = @stream_socket_client('tcp://127.0.0.1:' . $port, timeout: 0.05);
            if (is_resource($stream)) {
                fclose($stream);
                return;
            }
            if (!proc_get_status($proc)['running']) {
                $safeLog = preg_replace('/[^A-Z0-9_\s]/', '', (string) file_get_contents($log));
                throw new \RuntimeException('Owned realtime test process failed: ' . substr($safeLog, -500));
            }
            usleep(20_000);
        } while (microtime(true) < $until);
        throw new \RuntimeException('Owned ' . $name . ' process did not start its listener.');
    }

    /** @return list<int> */
    private static function ports(): array
    {
        $ports = $listeners = [];
        try {
            for ($i = 0; $i < 4; ++$i) {
                $socket = stream_socket_server('tcp://127.0.0.1:0');
                if (!is_resource($socket)) {
                    throw new \RuntimeException('No free loopback port for realtime test.');
                }
                $listeners[] = $socket;
                $ports[] = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
            }
            return $ports;
        } finally {
            foreach ($listeners as $socket) {
                fclose($socket);
            }
        }
    }

    private function configureTls(): void
    {
        $config = $this->directory . '/openssl.cnf';
        file_put_contents($config, <<<'CONF'
            [req]
            distinguished_name = subject
            [subject]
            [test_ca]
            basicConstraints = critical,CA:TRUE
            keyUsage = critical,keyCertSign,cRLSign
            subjectKeyIdentifier = hash
            [test_server]
            basicConstraints = critical,CA:FALSE
            keyUsage = critical,digitalSignature,keyEncipherment
            extendedKeyUsage = serverAuth
            subjectAltName = DNS:localhost,IP:127.0.0.1
            CONF);
        $options = ['config' => $config, 'private_key_bits' => 2048, 'digest_alg' => 'sha256'];
        $caKey = openssl_pkey_new($options);
        $serverKey = openssl_pkey_new($options);
        if ($caKey === false || $serverKey === false) {
            throw new \RuntimeException('Could not generate temporary TLS keys.');
        }
        $caCsr = openssl_csr_new(['commonName' => 'MetPoker temporary test CA'], $caKey, $options);
        $serverCsr = openssl_csr_new(['commonName' => 'localhost'], $serverKey, $options);
        if ($caCsr === false || $serverCsr === false) {
            throw new \RuntimeException('Could not generate temporary TLS CSRs.');
        }
        $ca = openssl_csr_sign($caCsr, null, $caKey, 1, $options + ['x509_extensions' => 'test_ca'], 1);
        $server = $ca === false ? false : openssl_csr_sign($serverCsr, $ca, $caKey, 1, $options + ['x509_extensions' => 'test_server'], 2);
        $this->caFile = $this->directory . '/test-ca.pem';
        $certificate = $this->directory . '/server.pem';
        $private = $this->directory . '/server.key';
        if ($ca === false || $server === false || !openssl_x509_export_to_file($ca, $this->caFile)
            || !openssl_x509_export_to_file($server, $certificate) || !openssl_pkey_export_to_file($serverKey, $private, null, $options)) {
            throw new \RuntimeException('Could not write temporary TLS files.');
        }
        chmod($private, 0600);
        $this->environment['METPOKER_WS_CERT'] = $certificate;
        $this->environment['METPOKER_WS_PRIVATE_KEY'] = $private;
    }
}
