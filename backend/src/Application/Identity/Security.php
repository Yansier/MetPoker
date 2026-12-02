<?php

declare(strict_types=1);

namespace MetPoker\Application\Identity;

use MetPoker\Application\ApplicationError;

final class Security
{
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
        if (!$this->acceptablePassword($password)) {
            throw new ApplicationError('INVALID_PASSWORD', 400);
        }
        return password_hash($password, $this->algorithm);
    }

    public function passwordMatches(
        #[\SensitiveParameter] string $password,
        #[\SensitiveParameter] ?string $storedHash,
    ): bool {
        if (!$this->acceptablePassword($password)) {
            return false;
        }
        if ($storedHash === null) {
            // A comparable KDF operation for unknown usernames avoids the fast no-account path.
            password_hash($password, $this->algorithm);
            return false;
        }
        return password_verify($password, $storedHash);
    }

    public function needsRehash(#[\SensitiveParameter] string $storedHash): bool
    {
        return password_needs_rehash($storedHash, $this->algorithm);
    }

    private function acceptablePassword(#[\SensitiveParameter] string $password): bool
    {
        // This upper bound remains safe when the platform only provides bcrypt.
        return strlen($password) >= 12 && strlen($password) <= 72
            && !str_contains($password, "\0") && preg_match('//u', $password) === 1;
    }
}
