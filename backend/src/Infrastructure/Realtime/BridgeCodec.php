<?php

declare(strict_types=1);

namespace MetPoker\Infrastructure\Realtime;

/** Authenticated, confidential, single-message loopback framing. */
final class BridgeCodec
{
    public const MAX_FRAME = 65_536;

    public function __construct(#[\SensitiveParameter] private readonly string $key)
    {
        if (strlen($key) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES) {
            throw new \InvalidArgumentException('Invalid realtime bridge key.');
        }
    }

    public function seal(string $direction, #[\SensitiveParameter] array $data): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $payload = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $frame = base64_encode($nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
            $payload, 'metpoker-room-ipc-v1:' . $direction, $nonce, $this->key,
        ));
        if (strlen($frame) >= self::MAX_FRAME) {
            throw new \LengthException('Realtime bridge frame exceeds its size limit.');
        }
        return $frame;
    }

    public function open(string $direction, #[\SensitiveParameter] string $frame): array
    {
        $nonceLength = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        if (strlen($frame) >= self::MAX_FRAME || ($packet = base64_decode($frame, true)) === false
            || strlen($packet) <= $nonceLength + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES) {
            throw new \UnexpectedValueException('Invalid realtime bridge frame.');
        }
        $plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            substr($packet, $nonceLength), 'metpoker-room-ipc-v1:' . $direction, substr($packet, 0, $nonceLength), $this->key,
        );
        if ($plaintext === false) {
            throw new \UnexpectedValueException('Invalid realtime bridge frame.');
        }
        $object = json_decode($plaintext, false, 20, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        if (!$object instanceof \stdClass) {
            throw new \UnexpectedValueException('Invalid realtime bridge message.');
        }
        return (array) $object;
    }
}
