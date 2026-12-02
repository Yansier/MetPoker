<?php

declare(strict_types=1);

namespace MetPoker\Infrastructure\Realtime;

use MetPoker\Infrastructure\PhaseTwo\RuntimePaths;
use Workerman\Worker;

final readonly class RealtimeConfig
{
    public string $origin;
    public string $webSocketAddress;
    public bool $nativeTls;
    /** @var array<string, array<string, mixed>> */
    public array $socketContext;

    public function __construct()
    {
        $environment = getenv('METPOKER_ENV') ?: 'production';
        $origin = getenv('METPOKER_ORIGIN') ?: '';
        $parts = parse_url($origin);
        $development = in_array($environment, ['development', 'testing'], true)
            && getenv('METPOKER_TEST_LOOPBACK') === '1';
        if (!$parts || !isset($parts['scheme'], $parts['host']) || isset($parts['path']) || isset($parts['user'])
            || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || preg_match('/[\x00-\x20\x7f]/', $origin) === 1
            || ($parts['scheme'] !== 'https' && (!$development || $parts['scheme'] !== 'http'
                || !in_array($parts['host'], ['127.0.0.1', '[::1]'], true)))) {
            throw new \InvalidArgumentException('A single explicit realtime Origin is required.');
        }
        $this->origin = $origin;
        $this->webSocketAddress = '127.0.0.1:' . self::port('METPOKER_WS_PORT', 8790);
        if ($this->webSocketAddress === self::bridgeAddress()) {
            throw new \InvalidArgumentException('Select distinct realtime ports.');
        }
        $certificate = getenv('METPOKER_WS_CERT') ?: '';
        $privateKey = getenv('METPOKER_WS_PRIVATE_KEY') ?: '';
        $this->nativeTls = $certificate !== '' && $privateKey !== '';
        if (($certificate === '') !== ($privateKey === '')) {
            throw new \InvalidArgumentException('Both realtime TLS files must be configured.');
        }
        if (!$development && !$this->nativeTls && getenv('METPOKER_WS_TLS_TERMINATED') !== '1') {
            throw new \InvalidArgumentException('Production realtime requires native TLS or explicit loopback TLS termination.');
        }
        $this->socketContext = $this->nativeTls ? ['ssl' => [
            'local_cert' => RuntimePaths::outsidePublic($certificate),
            'local_pk' => RuntimePaths::outsidePublic($privateKey),
            'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER,
            'disable_compression' => true,
        ]] : [];
        foreach ($this->socketContext['ssl'] ?? [] as $key => $option) {
            if (in_array($key, ['local_cert', 'local_pk'], true) && !is_readable($option)) {
                throw new \InvalidArgumentException('Realtime TLS files are unavailable.');
            }
        }
    }

    public static function bridgeAddress(): string
    {
        return '127.0.0.1:' . self::port('METPOKER_IPC_PORT', 8791);
    }

    public function webSocketWorker(): Worker
    {
        $worker = new Worker('websocket://' . $this->webSocketAddress, $this->socketContext);
        if ($this->nativeTls) {
            $worker->transport = 'ssl';
        }
        return $worker;
    }

    private static function port(string $variable, int $default): int
    {
        $value = getenv($variable);
        if ($value === false || $value === '') {
            return $default;
        }
        if (preg_match('/^[0-9]{1,5}$/D', $value) !== 1 || (int) $value < 1024 || (int) $value > 65_535) {
            throw new \InvalidArgumentException('Realtime ports must be unprivileged TCP ports.');
        }
        return (int) $value;
    }
}
