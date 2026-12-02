<?php

declare(strict_types=1);

namespace MetPoker\Application\Funds;

use MetPoker\Application\ApplicationError;
use MetPoker\Domain\Poker\Card\Card;

final class HoleCardsCipher
{
    private readonly array $keys;

    /** @param array<string, string> $olderKeys Raw 32-byte keys by version. */
    public function __construct(public readonly string $keyId, string $key, array $olderKeys = [])
    {
        if (array_key_exists($keyId, $olderKeys)) {
            throw new \InvalidArgumentException('Active key version has already been configured.');
        }
        $keys = [$keyId => $key] + $olderKeys;
        foreach ($keys as $id => $value) {
            if (preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/', (string) $id) !== 1
                || !is_string($value) || strlen($value) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES) {
                throw new \InvalidArgumentException('Invalid private-history key configuration.');
            }
        }
        $this->keys = $keys;
    }

    /** @param list<string> $cards @return array{key_id:string,nonce:string,ciphertext:string} */
    public function encrypt(string $handId, string $playerId, array $cards): array
    {
        self::checkCards($cards);
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
            Ledger::json($cards),
            $this->associatedData($handId, $playerId, $this->keyId),
            $nonce,
            $this->subkey($this->keyId, 'metpoker-private-hole-cards-key-v1'),
        );
        return ['key_id' => $this->keyId, 'nonce' => base64_encode($nonce), 'ciphertext' => base64_encode($ciphertext)];
    }

    /** @return list<string> */
    public function decrypt(string $handId, string $playerId, string $keyId, string $nonceText, string $ciphertextText): array
    {
        $nonce = base64_decode($nonceText, true);
        $ciphertext = base64_decode($ciphertextText, true);
        if ($nonce === false || $ciphertext === false
            || strlen($nonce) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES) {
            throw new ApplicationError('PRIVATE_HISTORY_UNAVAILABLE', 503);
        }
        $plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            $ciphertext,
            $this->associatedData($handId, $playerId, $keyId),
            $nonce,
            $this->subkey($keyId, 'metpoker-private-hole-cards-key-v1'),
        );
        if ($plaintext === false) {
            throw new ApplicationError('PRIVATE_HISTORY_UNAVAILABLE', 503);
        }
        try {
            $cards = json_decode($plaintext, true, flags: JSON_THROW_ON_ERROR);
            self::checkCards($cards);
        } catch (\InvalidArgumentException|\JsonException|\TypeError) {
            throw new ApplicationError('PRIVATE_HISTORY_UNAVAILABLE', 503);
        }
        return $cards;
    }

    /** The keyed comparison protects small private-card spaces against enumeration from database contents. */
    public function settlementFingerprint(string $keyId, array $semanticSettlement): string
    {
        $key = $this->subkey($keyId, 'metpoker-settlement-fingerprint-key-v1');
        return bin2hex(sodium_crypto_generichash(
            Ledger::json(['metpoker/settlement/v1', $keyId, $semanticSettlement]),
            $key,
            32,
        ));
    }

    public static function checkCards(array $cards): void
    {
        if (!array_is_list($cards) || count($cards) !== 2 || $cards[0] === $cards[1]) {
            throw new \InvalidArgumentException('Invalid private card pair.');
        }
        foreach ($cards as $card) {
            if (!is_string($card) || preg_match('/\A[2-9TJQKA][CDHS]\z/', $card) !== 1 || Card::fromString($card)->code() !== $card) {
                throw new \InvalidArgumentException('Invalid private card encoding.');
            }
        }
    }

    private function associatedData(string $handId, string $playerId, string $keyId): string
    {
        return Ledger::json(['metpoker/private-hole-cards/v1', $keyId, $handId, $playerId]);
    }

    private function subkey(string $keyId, string $purpose): string
    {
        $key = $this->keys[$keyId] ?? throw new ApplicationError('PRIVATE_HISTORY_UNAVAILABLE', 503);
        return sodium_crypto_generichash($purpose, $key, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES);
    }
}
