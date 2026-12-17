<?php

declare(strict_types=1);

namespace MetPoker\Application\Identity;

use MetPoker\Application\ApplicationError;

final class Security
{
    private const MINIMUM_PASSWORD_CHARACTERS = 6;
    private const MAXIMUM_PASSWORD_BYTES = 72;

    private readonly string $algorithm;

    public function __construct(
        #[\SensitiveParameter] private readonly string $key,
        private readonly SecretSource $secrets,
    ) {
        if (strlen($key) !== 32) {
            throw new \InvalidArgumentException('The identity key must be exactly 32 bytes.');
        }
        $this->algorithm = in_array('argon2id', password_algos(), true) ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
    }

    public function token(): string
    {
        $bytes = $this->secrets->bytes(32);
        if (strlen($bytes) !== 32) {
            throw new \UnexpectedValueException('The secret source returned an invalid byte count.');
        }
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public function isToken(#[\SensitiveParameter] ?string $token): bool
    {
        return $token !== null && preg_match('/\A[A-Za-z0-9_-]{43}\z/D', $token) === 1;
    }

    public function digest(string $purpose, #[\SensitiveParameter] string $value): string
    {
        return hash_hmac('sha256', $purpose . "\0" . $value, $this->key);
    }

    public function csrfForToken(#[\SensitiveParameter] string $token): string
    {
        return $this->digest('csrf-token', $token);
    }

    public function passwordHash(#[\SensitiveParameter] string $password): string
    {
        if (!$this->acceptableCredential($password) || mb_strlen($password, 'UTF-8') < self::MINIMUM_PASSWORD_CHARACTERS) {
            throw new ApplicationError('INVALID_PASSWORD', 400);
        }
        return password_hash($password, $this->algorithm);
    }

    public function passwordMatches(
        #[\SensitiveParameter] string $password,
        #[\SensitiveParameter] ?string $storedHash,
    ): bool {
        if (!$this->acceptableCredential($password)) {
            return false;
        }
        if ($storedHash === null) {
            // A comparable KDF operation for unknown usernames avoids the fast no-account path.
            password_hash($password, $this->algorithm);
            return false;
        }
        return password_verify($password, $storedHash);
    }

    /** Rehashes a credential after verification without applying the rules for choosing a new password. */
    public function rehashVerifiedPassword(
        #[\SensitiveParameter] string $password,
        #[\SensitiveParameter] string $storedHash,
    ): ?string {
        return password_needs_rehash($storedHash, $this->algorithm) ? password_hash($password, $this->algorithm) : null;
    }

    private function acceptableCredential(#[\SensitiveParameter] string $password): bool
    {
        // All previously accepted credentials and all valid new passwords fit these byte bounds.
        $bytes = strlen($password);
        return $bytes >= self::MINIMUM_PASSWORD_CHARACTERS && $bytes <= self::MAXIMUM_PASSWORD_BYTES
            && !str_contains($password, "\0") && preg_match('//u', $password) === 1;
    }
}
